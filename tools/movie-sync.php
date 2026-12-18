<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – Werkzeug für die Kommandozeile (nicht über den Browser erreichbar). Aufgerufen von „ghostnode movie …“ (server/module/73-movie.sh).
 *
 *   php tools/movie-sync.php status     Stand: Schlüssel vorhanden (ja/nein, nie der Wert), Zwischenspeicher, Abrufe der letzten 24 Stunden, letzte Läufe
 *   php tools/movie-sync.php check      Schlüssel prüfen: GET /authentication – gibt nur „gültig“ oder „ungültig (HTTP …)“ aus, nie den Schlüssel
 *   php tools/movie-sync.php purge      Zwischenspeicher bereinigen (älter als 150 Tage, alte Suchanfragen, abgelaufene Reste) und alte Kalendertermine
 *   php tools/movie-sync.php anfrage    Wunsch aus der Admin-Karte abarbeiten (alle 5 Minuten per Cron; ohne Wunsch passiert nichts)
 *   php tools/movie-sync.php kalender [schnell|fenster]   Release-Kalender abgleichen (P1c): schnell = stündlich (bald im Kino, laufende Serien), fenster = täglich (−14 … +180 Tage)
 * Rückgabe 0 = in Ordnung, 1 = Fehler/ungültig/nicht eingerichtet, 2 = falscher Aufruf. Arbeitet nur im eigenen Datenordner (läuft als Web-Benutzer);
 * der Schlüssel wird nur aus /etc/ghostnode/tmdb.env gelesen und nie ausgegeben. Kalender-/Katalog-Läufe folgen in P1b/P1c.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../inc/core/common.php';
require_once __DIR__ . '/../inc/modules/ghostmovie_tmdb.php';
require_once __DIR__ . '/../inc/modules/ghostmovie_cal.php';

$args = array_slice($argv, 1);
$cmd = array_shift($args) ?? 'status';
$say = function (string $s) { fwrite(STDOUT, $s . "\n"); };
$sub = $cmd === 'kalender' ? (array_shift($args) ?? 'fenster') : '';
if ($args || ($cmd === 'kalender' && !in_array($sub, ['schnell', 'fenster'], true))) { fwrite(STDERR, "Aufruf: php tools/movie-sync.php [status|check|purge|anfrage|kalender [schnell|fenster]]\n"); exit(2); }

try {
    switch ($cmd) {
        case 'status':
            $state = mv_conf_state(true);
            $say('Schlüssel vorhanden: ' . ($state === 'ok' ? 'ja' : ($state === 'fehlt' ? 'nein' : 'vorhanden, aber unsicher (Rechte/Format)')));
            $c = mv_cache_stats(); $a = mv_api_stats_24h();
            $say('Zwischenspeicher: ' . $c['entries'] . ' Einträge, ' . number_format($c['bytes'] / 1048576, 1, '.', '') . ' MB' . ($c['oldest'] > 0 ? ', ältester ' . (int)floor((time() - $c['oldest']) / 86400) . ' Tage' : ''));
            $say('Abrufe 24 Std.: ' . $a['req'] . ' (ok ' . $a['ok'] . ', Fehler ' . $a['err'] . ', 429: ' . $a['r429'] . ', aus Zwischenspeicher ' . $a['hits'] . ')');
            $say('Seite: ' . (mv_enabled() ? 'an' : 'aus') . ' · 18+: gesperrt (feste Sperre)');
            $b = (int)setting('movie_backoff_until', '0');
            if ($b > time()) $say('Pause von TMDB erbeten bis ' . date('H:i:s', $b));
            $say('Kalender: ' . (int)mv_db()->query('SELECT COUNT(*) FROM release_events')->fetchColumn() . ' Termine' . (mv_cal_last_run() > 0 ? ', letzter Abgleich ' . date('d.m. H:i', mv_cal_last_run()) : ', noch kein Abgleich'));
            foreach (mv_last_jobs(3) as $j) $say('Lauf ' . date('d.m. H:i', (int)$j['started']) . ' · ' . $j['kind'] . ' · ' . $j['status'] . ' · ' . (int)$j['n_items'] . ' Einträge');
            exit($state === 'ok' ? 0 : 1);
        case 'check':
            $r = mv_tmdb_check();
            $say('TMDB-Schlüssel: ' . $r['msg']);
            exit($r['ok'] ? 0 : 1);
        case 'purge':
            $id = mv_job_start('purge');
            $n = mv_purge() + mv_cal_prune();
            mv_job_end($id, 'ok', $n, 'Bereinigung');
            $say('Bereinigt: ' . $n . ' Einträge');
            exit(0);
        case 'anfrage':   // alle 5 Minuten: Wunsch aus der Admin-Karte („Kalender jetzt aktualisieren“, Einstellung movie_sync_req) → ein Lauf „schnell“
            if (setting('movie_sync_req', '') === '' || (int)setting('movie_sync_req', '0') === 0) exit(0);
            set_setting('movie_sync_req', '');   // angenommen – schlägt der Lauf fehl, wiederholt ihn der Stundenlauf
            if (!mv_enabled() || mv_conf_state(true) !== 'ok') { $say('Anfrage verworfen (Seite aus oder kein gültiger Schlüssel).'); exit(1); }
            $r = mv_cal_run('schnell');
            $say('Kalender (angefordert): ' . $r['items'] . ' Termine, ' . $r['note']);
            exit($r['ok'] ? 0 : 1);
        case 'kalender':
            if (mv_conf_state(true) !== 'ok') { $say('Kalender: kein gültiger Schlüssel eingetragen (ghostnode movie zugang) – nichts abgeglichen.'); exit(1); }
            $r = mv_cal_run($sub);
            $say('Kalender (' . $sub . '): ' . $r['items'] . ' Termine, ' . $r['note']);
            exit($r['ok'] ? 0 : 1);
        default:
            fwrite(STDERR, "Aufruf: php tools/movie-sync.php [status|check|purge|anfrage|kalender [schnell|fenster]]\n");
            exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FEHLER: ' . get_class($e) . "\n");   // keine Meldungstexte (könnten Pfade enthalten)
    exit(1);
}
