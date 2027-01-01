<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → GhostSky → „Bluesky-Sicherung“ (nur das echte Konto der Besitzerin, Anmeldung mit 2FA; nie RootAdmin, nie „Ansicht als Rolle“,
 * nie Admin-App). Für alle anderen entsteht kein HTML, Aktionen werden still verworfen. Logik: inc/modules/sky_sicherung.php.
 * Aktion „skys_do“: CSRF/Anmeldung prüft admin.php (guard_post).
 */
require_once __DIR__ . '/../modules/sky_sicherung.php';

const SKYS_ADMIN_ACTIONS = ['skys_do' => null];
const SKYS_VORSCHLAG_TTL = 3600;

function skys_owner(?array $me): bool {
    return $me !== null && !empty($me['id']) && empty($me['preview']) && empty($GLOBALS['__log_admin_ctx']) && empty($GLOBALS['__vg_via_api']) && roles_is_real_owner($me);
}
function skys_may(?array $me): bool { return skys_owner($me) && twofa_admin_ok($me); }

/** Herunterladen → [Kopfzeilen, Ausgabe(callable $out)] */
function skys_download(string $what): array {
    $n = skys_ready() ? skys_newest() : null;
    if (!$n || !in_array($what, ['car', 'json'], true)) throw new InvalidArgumentException('Noch keine Sicherung vorhanden.');
    $day = substr((string)$n['zeit'], 0, 8);
    $head = fn(string $type, string $name) => ['Content-Type: ' . $type, 'Content-Disposition: attachment; filename="' . $name . '"', 'X-Content-Type-Options: nosniff', 'Cache-Control: private, no-store', 'X-Accel-Buffering: no'];
    if ($what === 'car') {
        $file = $n['base'] . '.car';
        $h = @fopen($file, 'rb');
        if (!$h) throw new InvalidArgumentException('Die Sicherungsdatei ist nicht lesbar.');
        return [array_merge($head('application/vnd.ipld.car', "bluesky-sicherung-$day.car"), ['Content-Length: ' . (int)fstat($h)['size']]),
            function (callable $out) use ($h) { while (!feof($h) && ($d = fread($h, 65536)) !== false && $d !== '') $out($d); fclose($h); }];
    }
    try { $car = new SkysCar($n['base'] . '.car', (string)$n['did']); }   // alle Blöcke werden dabei erneut geprüft
    catch (SkysError $e) { throw new InvalidArgumentException($e->getMessage()); }
    return [$head('application/json; charset=utf-8', "beitraege-$day.json"), fn(callable $out) => skys_posts_json($car, (string)$n['did'], $out)];
}

/** POST skys_do → Meldung */
function admin_skys_post(array $in): string {
    $me = current_user();
    if (!skys_may($me)) { audit('Aktion verweigert', 'skys_do', 'security', $me); return ''; }   // nichts verraten
    if (!skys_ready()) throw new InvalidArgumentException('Der Server-Teil der Sicherung fehlt – auf dem Server „ghostnode update“ ausführen.');
    $s = fn(string $k) => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $cmd = $s('befehl');
    try {
        $c = skys_cfg();
        $set = (string)$c['did'] !== '';
        switch ($cmd) {
            case 'pruefen':
                $v = skys_resolve($s('konto'));
                if (skys_other_account($v['did'])) throw new InvalidArgumentException('Es liegt schon die Sicherung eines anderen Kontos hier – zuerst herunterladen und löschen.');
                skys_cfg_save(['vorschlag' => $v + ['zeit' => skys_now()]] + $c);
                return 'Konto gefunden – bitte unten bestätigen.';
            case 'uebernehmen':
                $v = $c['vorschlag'];
                if (!is_array($v) || !hash_equals((string)($v['did'] ?? ''), $s('did')) || skys_now() - (int)($v['zeit'] ?? 0) > SKYS_VORSCHLAG_TTL) throw new InvalidArgumentException('Bitte das Konto noch einmal prüfen.');
                if (skys_other_account((string)$v['did'])) throw new InvalidArgumentException('Es liegt schon die Sicherung eines anderen Kontos hier – zuerst herunterladen und löschen.');
                skys_cfg_save(['did' => $v['did'], 'handle' => $v['handle'], 'name' => $v['name'], 'an' => true, 'an_seit' => skys_now(), 'vorschlag' => null] + $c);
                skys_request();
                audit('Bluesky-Sicherung eingeschaltet', '', 'security', $me);
                return 'Eingeschaltet – die erste Sicherung beginnt in Kürze.';
            case 'an': case 'aus':
                if (!$set) throw new InvalidArgumentException('Zuerst ein Konto eintragen.');
                skys_cfg_save(['an' => $cmd === 'an', 'an_seit' => $cmd === 'an' ? skys_now() : 0] + $c);
                if ($cmd === 'an') skys_request();
                audit($cmd === 'an' ? 'Bluesky-Sicherung eingeschaltet' : 'Bluesky-Sicherung ausgeschaltet', '', 'security', $me);
                return $cmd === 'an' ? 'Eingeschaltet.' : 'Ausgeschaltet – die vorhandene Sicherung bleibt.';
            case 'jetzt':
                if (!$set || !$c['an']) throw new InvalidArgumentException('Die Sicherung ist aus.');
                skys_request();
                return 'Auftrag angenommen – der Server beginnt in etwa einer Minute.';
            case 'grenze':
                $g = $s('limit_gb');
                if (!preg_match('/^[1-9][0-9]{0,3}$/D', $g) || (int)$g > SKYS_LIMIT_MAX) throw new InvalidArgumentException('Die Grenze muss zwischen 1 und 2000 GB liegen.');
                skys_cfg_save(['limit_gb' => (int)$g] + $c);
                return 'Grenze gespeichert.';
            case 'klein_ok':
                skys_cfg_save(['klein_ok' => skys_now()] + $c);
                skys_request();
                return 'Bestätigt – der kleinere Stand gilt ab dem nächsten Lauf als normal.';
            case 'loeschen':
                if ($s('ja') !== '1') throw new InvalidArgumentException('Bitte zuerst das Häkchen zum Löschen setzen.');
                $now = skys_delete();
                audit('Bluesky-Sicherung gelöscht', '', 'security', $me);
                return $now ? 'Sicherung gelöscht.' : 'Gerade läuft eine Sicherung – sie wird abgebrochen und alles gelöscht.';
            case 'laden_car': case 'laden_json':
                [$head, $emit] = skys_download(substr($cmd, 6));
                audit('Bluesky-Sicherung heruntergeladen', substr($cmd, 6) === 'car' ? 'CAR' : 'lesbare Fassung', 'security', $me);
                if (PHP_SAPI === 'cli') return '';   // Tests rufen skys_download direkt auf
                session_write_close();
                @set_time_limit(0);
                while (ob_get_level() > 0) ob_end_clean();
                foreach ($head as $l) header($l);
                $emit(function (string $d) { echo $d; flush(); });
                exit;
            default:
                throw new InvalidArgumentException('Unbekannte Aufgabe.');
        }
    } catch (SkysError $e) {
        throw new InvalidArgumentException($e->getMessage());
    }
}

// ---------------------------------------------------------------- Darstellung
function skys_form(string $cmd, string $confirm = ''): string {
    return '<form method="POST" action="admin.php?tab=ghostsky" class="gsky-f"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field()
        . '<input type="hidden" name="tab" value="ghostsky"><input type="hidden" name="action" value="skys_do"><input type="hidden" name="befehl" value="' . e($cmd) . '">';
}
function skys_size(int $b): string {
    if ($b >= 1073741824) return number_format($b / 1073741824, 1, ',', '.') . ' GB';
    if ($b >= 1048576) return number_format($b / 1048576, 1, ',', '.') . ' MB';
    return number_format($b / 1024, 0, ',', '.') . ' KB';
}
function skys_time(int $t): string { return (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i'); }

/** Karten für das Raster des GhostSky-Reiters ('' für alle außer der Besitzerin) */
function skys_cards(?array $me): string {
    if (!skys_owner($me)) return '';
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// Bluesky-Sicherung</span></div>';
    $about = '<p class="muted small">Gesichert wird nur, was öffentlich ist: Beiträge, Profil, Likes, Follows, Listen, Bilder und Videos. Direktnachrichten und private Einstellungen sind nicht dabei. Es wird kein Passwort gebraucht.</p>'
        . '<p class="muted small">Im täglichen Server-Backup liegen nur die Datensätze, nicht die Bilder und Videos.</p>';
    if (!skys_ready()) return $h . '<p class="sv-warn">' . gn_ui('warnung') . ' Der Server-Teil der Sicherung fehlt – auf dem Server „ghostnode update“ ausführen.</p>' . $about . '</div>';
    $dis = twofa_admin_ok($me) ? '' : ' disabled';
    $c = skys_cfg(); $st = skys_stand(); $n = skys_newest(); $set = (string)$c['did'] !== '';
    if ($dis !== '') $h .= '<p class="sv-warn small" role="status">' . gn_ui('schloss') . ' ' . e(twofa_admin_reason($me)) . '</p>';
    if ($set) {
        $run = skys_running();
        $h .= '<p class="' . ($c['an'] ? 'sv-ok' : 'sv-warn') . '">' . gn_ui($run ? 'sanduhr' : ($c['an'] ? 'haken' : 'pause')) . ' ' . ($run ? 'Läuft gerade' : ($c['an'] ? 'Eingeschaltet' : 'Ausgeschaltet')) . '</p>';
        if (!$run && $c['an'] && skys_request_pending()) $h .= '<p class="muted small">Ein Lauf ist vorgemerkt.</p>';
        $h .= '<p><span>Letzte gute Sicherung:</span> <b data-no-i18n>' . ($st['letzter_ok'] ? e(skys_time((int)$st['letzter_ok'])) : '–') . '</b></p>';
    }
    if ($n) {
        foreach (['Beiträge' => 'posts', 'Likes' => 'likes', 'Follows' => 'follows'] as $l => $k) $h .= '<p><span>' . $l . ':</span> <b data-no-i18n>' . (int)$n[$k] . '</b></p>';
        $h .= '<p><span>Gesicherte Bilder und Videos:</span> <b data-no-i18n>' . (int)$st['blobs_n'] . '</b></p>'
            . '<p><span>Größe:</span> <b data-no-i18n>' . e(skys_size(skys_used())) . '</b></p>';
    }
    if ($st['offen'] > 0) $h .= '<p class="muted small"><span>Noch offene Dateien:</span> <b data-no-i18n>' . (int)$st['offen'] . '</b></p>';
    if ($st['fehlend'] > 0) $h .= '<p class="muted small"><span>Beim Server nicht mehr vorhanden:</span> <b data-no-i18n>' . (int)$st['fehlend'] . '</b></p>';
    if ($st['zu_gross'] > 0) $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' <span>Über 200 MB, nicht gesichert:</span> <b data-no-i18n>' . (int)$st['zu_gross'] . '</b></p>';
    if ($st['fehler'] !== '') $h .= '<p class="sv-bad" role="status">' . gn_ui('fehler') . ' <span>' . e($st['fehler']) . '</span> <span class="small" data-no-i18n>(' . e(skys_time((int)$st['fehler_zeit'])) . ')</span></p>';
    if ($st['geschrumpft']) {
        $h .= '<p class="sv-warn" role="status">' . gn_ui('warnung') . ' Die neue Sicherung ist leer oder nicht einmal halb so groß wie vorher. Ältere Stände werden deshalb nicht gelöscht.</p>'
            . '<div class="gsky-acts" style="margin-bottom:8px">' . skys_form('klein_ok', 'Den kleineren Stand als normal übernehmen? Alte Stände werden dann wieder nach Plan gelöscht.') . '<button class="btn btn-sm"' . $dis . '>Das war Absicht</button></form></div>';
    }
    if ($set) {
        $h .= '<div class="gsky-acts">';
        if ($c['an']) $h .= skys_form('jetzt') . '<button class="btn btn-gold"' . $dis . '>Jetzt sichern</button></form>' . skys_form('aus', 'Regelmäßige Sicherung ausschalten?') . '<button class="btn btn-sm"' . $dis . '>Aus</button></form>';
        else $h .= skys_form('an') . '<button class="btn btn-gold"' . $dis . '>Einschalten</button></form>';
        $h .= '</div>';
        if ($n) $h .= '<p class="muted small">Herunterladen:</p><div class="gsky-acts">' . skys_form('laden_car') . '<button class="btn btn-sm"' . $dis . '>' . gn_ui('herunterladen') . ' Neuestes CAR</button></form>'
            . skys_form('laden_json') . '<button class="btn btn-sm"' . $dis . '>' . gn_ui('herunterladen') . ' Lesbare Fassung</button></form></div>';
    }
    $h .= $about . '</div>';

    // Konto und Einstellungen
    $h .= '<div class="panel sz-m"><div class="panel-title"><span>// Sicherung: Konto</span></div>';
    if ($set) $h .= '<p><b data-no-i18n>' . e($c['name'] !== '' ? $c['name'] : '@' . $c['handle']) . '</b><br><span data-no-i18n>@' . e($c['handle']) . '</span><br><code class="small" data-no-i18n>' . e($c['did']) . '</code></p>';
    $h .= skys_form('pruefen') . '<label class="gsky-l"><span>Handle oder DID</span><input type="text" name="konto" required maxlength="300" autocomplete="off" spellcheck="false" placeholder="name.example.org"' . $dis . '></label>'
        . '<button class="btn btn-sm"' . $dis . '>Konto prüfen</button></form>';
    $v = $c['vorschlag'];
    if (is_array($v) && skys_now() - (int)($v['zeit'] ?? 0) <= SKYS_VORSCHLAG_TTL) {
        $h .= '<div class="gsky-row"><p><span>Gefunden:</span> <b data-no-i18n>' . e($v['name'] !== '' ? $v['name'] : '–') . '</b><br><span data-no-i18n>@' . e($v['handle']) . '</span><br><code class="small" data-no-i18n>' . e($v['did']) . '</code></p>'
            . skys_form('uebernehmen') . '<input type="hidden" name="did" value="' . e($v['did']) . '"><button class="btn btn-sm"' . $dis . '>Dieses Konto sichern</button></form></div>';
    }
    if ($set) {
        $h .= skys_form('grenze') . '<label class="gsky-l"><span>Speichergrenze in GB</span><input type="number" name="limit_gb" min="1" max="2000" value="' . (int)$c['limit_gb'] . '" required' . $dis . '></label>'
            . '<button class="btn btn-sm"' . $dis . '>Speichern</button></form>'
            . '<details><summary>Sicherung löschen</summary>' . skys_form('loeschen', 'Wirklich die ganze Sicherung löschen?')
            . '<p class="small sv-warn">' . gn_ui('warnung') . ' Löscht alle Stände, Bilder, Videos und das eingetragene Konto. Das lässt sich nicht rückgängig machen.</p>'
            . '<label class="gsky-c"><input type="checkbox" name="ja" value="1" required' . $dis . '> <span>Ja, alles löschen</span></label><button class="btn btn-sm btn-danger"' . $dis . '>Sicherung löschen</button></form></details>';
    }
    return $h . '</div>';
}
