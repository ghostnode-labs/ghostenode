<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 GhostGames – Datenabruf für die Kommandozeile (nicht über den Browser erreichbar). Aufgerufen von „ghostnode gamehub …“ (server/module/67-gamehub.sh).
 *
 *   php tools/gamehub-import.php status                  Stand: Anzahl Spiele, letzter Import, News-Feeds, Gratis-Spiele
 *   php tools/gamehub-import.php import [--limit=N] [--force]   Wikidata → Spiele-Datenbank (Upsert; --limit = Probelauf mit den ersten N Spielen; --force = alles neu laden)
 *   php tools/gamehub-import.php news                    News-Feeds abrufen, Spielen zuordnen, aufräumen; Gratis-Spiele-Cache auffrischen
 *   php tools/gamehub-import.php pending                 nur laufen, wenn in der Zentrale „Import starten“ gedrückt wurde (alle 5 Minuten per Cron)
 *   php tools/gamehub-import.php request [--wenn-leer]   Import anfordern (der 5-Minuten-Lauf startet ihn); --wenn-leer: nur, wenn es noch nie einen erfolgreichen Import gab
 * Rückgabe 0 = in Ordnung, 1 = Fehler/teilweise, 2 = falscher Aufruf. Arbeitet nur im eigenen Datenordner; Zugangsdaten werden nicht gebraucht.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
@ini_set('memory_limit', '768M');
require_once __DIR__ . '/../inc/core/common.php';
require_once __DIR__ . '/../inc/modules/gamehub_data.php';

$args = array_slice($argv, 1);
$cmd = array_shift($args) ?? 'status';
$opt = [];
foreach ($args as $a) if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) $opt[$m[1]] = $m[2] ?? '1';
$say = function (string $s) { fwrite(STDOUT, $s . "\n"); };

$news = function () use ($say): int {
    $rc = 0;
    $r = gh_news_refresh();
    foreach (gh_feeds_all() as $f) {
        if (!$f['enabled'] || !isset($r['feeds'][$f['key']])) continue;
        $x = $r['feeds'][$f['key']];
        $say(sprintf('  %-16s %s', $f['name'], $x['ok'] ? 'ok, ' . $x['n'] . ' neu' : 'FEHLER: ' . $x['error']));
        if (!$x['ok']) $rc = 1;
    }
    $say('News: ' . $r['new'] . ' neue Einträge');
    if (gh_giveaways_on()) { $g = gh_giveaways('', true); $say('Gratis-Spiele: ' . count($g['items']) . ' Angebote' . ($g['error'] !== '' ? ' (Fehler: ' . $g['error'] . ')' : '')); if ($g['error'] !== '') $rc = 1; }
    return $rc;
};

try {
    switch ($cmd) {
        case 'status':
            $s = gh_import_status();
            $say('Spiele:      ' . $s['stats']['games'] . ' (entfernt markiert: ' . $s['stats']['deleted'] . '), Begriffe: ' . $s['stats']['terms']);
            $say('News:        ' . $s['stats']['news'] . ' · Cheats freigegeben: ' . $s['stats']['cheats'] . ' · in Prüfung: ' . $s['stats']['pending']);
            $l = $s['last']; $o = $s['last_ok'];
            $say('Letzter Lauf: ' . ($l ? date('d.m.Y H:i', (int)$l['started']) . ' · ' . $l['status'] . ' · ' . $l['n_games'] . ' Spiele · ' . $l['note'] : 'noch keiner'));
            $say('Letzter erfolgreicher Import: ' . ($o ? date('d.m.Y H:i', (int)$o['finished']) : 'noch keiner'));
            $st = json_decode(setting('gh_feed_state', ''), true) ?: [];
            foreach (gh_feeds_all() as $f) { $x = $st[$f['key']] ?? null; $say(sprintf('Feed %-14s %s', $f['name'], !$f['enabled'] ? 'aus' : ($x ? ($x['ok'] ? 'ok (' . date('d.m. H:i', (int)$x['at']) . ')' : 'FEHLER: ' . $x['error']) : 'noch nie abgerufen'))); }
            $say('Steam-Titelbilder: ' . (gh_covers_on() ? 'an (Server holt Bilder bei Valve, US-Anbieter)' : 'aus') . ' · GOG-Titelbilder: ' . (gh_gog_covers_on() ? 'an (CD PROJEKT, EU)' : 'aus') . ' · Commons-Bilder: ' . (gh_commons_covers_on() ? 'an (Wikimedia, US-Stiftung)' : 'aus') . ' · Gratis-Spiele: ' . (gh_giveaways_on() ? 'an' : 'aus'));
            $say('Import angefordert: ' . (setting('gh_import_req', '') !== '' ? 'ja' : 'nein') . ($s['last'] && $s['last']['status'] === 'running' ? ' · läuft gerade' : ''));
            exit(0);
        case 'import':
            $r = gh_import_run(['limit' => (int)($opt['limit'] ?? 0), 'force' => isset($opt['force']), 'progress' => $say]);
            $say('Import: ' . $r['status'] . ' – ' . $r['games'] . ' Spiele geschrieben, ' . $r['blocks'] . ' Blöcke, ' . $r['note']);
            exit($r['status'] === 'ok' ? 0 : 1);
        case 'news':
            exit($news());
        case 'pending':
            if (setting('gh_import_req', '') === '') exit(0);
            $say('Import wurde in der Zentrale angefordert …');
            set_setting('gh_import_req', '');   // Wunsch ist angenommen – schlägt der Lauf fehl, wiederholt ihn der Wochenlauf, nicht dieser 5-Minuten-Takt
            $r = gh_import_run(['progress' => $say]);
            $say('Import: ' . $r['status'] . ' – ' . $r['note']);
            if ($r['status'] === 'error' && str_contains($r['note'], 'läuft schon')) exit(0);
            exit($r['status'] === 'ok' ? 0 : 1);
        case 'request':
            if (isset($opt['wenn-leer']) && gh_import_status()['last_ok']) { $say('Es gibt schon einen erfolgreichen Import – nichts angefordert.'); exit(0); }
            if (setting('gh_import_req', '') === '') set_setting('gh_import_req', (string)time());
            $say('Import angefordert – der Server startet ihn innerhalb von 5 Minuten.');
            exit(0);
        default:
            fwrite(STDERR, "Aufruf: php tools/gamehub-import.php status|import [--limit=N] [--force]|news|pending|request [--wenn-leer]\n");
            exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Fehler: ' . $e->getMessage() . "\n");
    exit(1);
}
