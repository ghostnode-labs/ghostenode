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
const SKYS_LOG = 'skys_log';
const SKYS_LOG_MAX = 200;

function skys_owner(?array $me): bool {
    return $me !== null && !empty($me['id']) && empty($me['preview']) && empty($GLOBALS['__log_admin_ctx']) && empty($GLOBALS['__vg_via_api']) && roles_is_real_owner($me);
}
function skys_may(?array $me): bool { return skys_owner($me) && twofa_admin_ok($me); }

/** eigene Liste (nur in der Karte sichtbar); im allgemeinen Protokoll steht nur ein neutraler Eintrag */
function skys_log(string $was, array $me): void {
    try {
        $l = skys_log_list();
        array_unshift($l, ['at' => skys_now(), 'was' => $was]);
        set_setting(SKYS_LOG, (string)json_encode(array_slice($l, 0, SKYS_LOG_MAX), JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) { error_log('skys_log: ' . get_class($e)); }
    audit('Persönliche Einstellung geändert', '', 'security', $me);
}
function skys_log_list(): array { $j = json_decode(setting(SKYS_LOG, '[]'), true); return is_array($j) ? $j : []; }

/** Übersetzungen nur hier (inc/data/sky_sicherung.tsv), nicht im öffentlichen Wörterbuch – die ganze Datei, auch die Meldungen außerhalb der Karte */
function skys_assets_html(): string {
    $out = ['en' => [], 'fr' => [], 'ja' => []];
    foreach (@file(APP_ROOT . '/inc/data/sky_sicherung.tsv', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || str_starts_with($line, '//')) continue;
        $c = array_map('trim', explode("\t", $line));
        if (count($c) === 4) { $out['en'][$c[0]] = $c[1]; $out['fr'][$c[0]] = $c[2]; $out['ja'][$c[0]] = $c[3]; }
    }
    return '<script type="application/json" class="gn-dict-extra">' . json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
        . '</script><script src="assets/js/dict-extra.js"></script>';
}

/** Herunterladen → [Kopfzeilen, Ausgabe(callable $out)] */
function skys_download(string $what): array {
    $n = skys_ready() ? skys_newest() : null;
    if (!$n || !in_array($what, ['car', 'json'], true)) throw new InvalidArgumentException('Noch keine Sicherung vorhanden.');
    $day = substr((string)$n['zeit'], 0, 8);
    // Dateiname mit dem Handle (nur harmlose Zeichen), sonst mit der Kennung – damit die Konten auseinanderzuhalten sind
    $wer = strtolower((string)skys_cfg()['handle']);
    if (!preg_match('/^[a-z0-9][a-z0-9.-]{0,199}$/D', $wer) || $wer === 'handle.invalid' || skys_cfg()['did'] !== $n['did']) $wer = skys_id((string)$n['did']);
    $head = fn(string $type, string $name) => ['Content-Type: ' . $type, 'Content-Disposition: attachment; filename="' . $name . '"', 'X-Content-Type-Options: nosniff', 'Cache-Control: private, no-store', 'X-Accel-Buffering: no'];
    if ($what === 'car') {
        $file = $n['base'] . '.car';
        $h = @fopen($file, 'rb');
        if (!$h) throw new InvalidArgumentException('Die Sicherungsdatei ist nicht lesbar.');
        return [array_merge($head('application/vnd.ipld.car', "bluesky-sicherung-$wer-$day.car"), ['Content-Length: ' . (int)fstat($h)['size']]),
            function (callable $out) use ($h) { while (!feof($h) && ($d = fread($h, 65536)) !== false && $d !== '') $out($d); fclose($h); }];
    }
    try { $car = new SkysCar($n['base'] . '.car', (string)$n['did']); }   // alle Blöcke werden dabei erneut geprüft
    catch (SkysError $e) { throw new InvalidArgumentException($e->getMessage()); }
    return [$head('application/json; charset=utf-8', "beitraege-$wer-$day.json"), fn(callable $out) => skys_posts_json($car, (string)$n['did'], $out)];
}

function skys_gb(string $g): int {
    if (!preg_match('/^[1-9][0-9]{0,3}$/D', $g) || (int)$g > SKYS_LIMIT_MAX) throw new InvalidArgumentException('Die Grenze muss zwischen 1 und 2000 GB liegen.');
    return (int)$g;
}

/** POST skys_do → Meldung. konto_id: leer = „Mein Konto“, sonst Kennung eines weiteren Kontos */
function admin_skys_post(array $in): string {
    $me = current_user();
    if (!skys_may($me)) return '';   // nichts verraten – auch kein Protokoll-Eintrag (wie bei einer unbekannten Aktion)
    if (!skys_ready()) throw new InvalidArgumentException('Der Server-Teil der Sicherung fehlt – auf dem Server „ghostnode update“ ausführen.');
    $s = fn(string $k) => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    // konto_id nie zurechtbiegen: alles außer „fehlt/leer“ muss genau eine bekannte Kennung sein, sonst träfe die Aktion „Mein Konto“
    $cmd = $s('befehl'); $id = array_key_exists('konto_id', $in) ? $in['konto_id'] : '';
    if (!is_string($id)) throw new InvalidArgumentException('Dieses Konto gibt es nicht.');
    if ($id !== '' && (!in_array($id, skys_extra_ids(), true) || in_array($cmd, ['pruefen', 'uebernehmen', 'w_pruefen', 'w_uebernehmen', 'alles_loeschen'], true)))
        throw new InvalidArgumentException('Dieses Konto gibt es nicht.');
    try {
        return skys_with($id, fn() => skys_post_account($cmd, $s, $me));
    } catch (SkysError $e) {
        throw new InvalidArgumentException($e->getMessage());
    }
}
/** eine Aktion im gewählten Konto */
function skys_post_account(string $cmd, Closure $s, array $me): string {
        $c = skys_cfg();
        $set = (string)$c['did'] !== '';
        $extra = skys_current() !== '';
        switch ($cmd) {
            case 'w_pruefen':
                skys_extra_check($s('konto'));
                return 'Konto gefunden – bitte unten bestätigen.';
            case 'w_uebernehmen':
                skys_request('knopf', 0, [skys_extra_add($s('did'), $s('notiz'), $s('bilder') === '1', SKYS_VORSCHLAG_TTL)]);
                skys_log('Weiteres Konto hinzugefügt', $me);
                return 'Hinzugefügt – die erste Sicherung beginnt in Kürze.';
            case 'alles_loeschen':
                if ($s('ja') !== '1') throw new InvalidArgumentException('Bitte zuerst das Häkchen zum Löschen setzen.');
                $now = skys_delete_all();
                skys_log('Alles gelöscht', $me);
                return $now ? 'Sicherung gelöscht.' : 'Gerade läuft eine Sicherung – sie wird abgebrochen und alles gelöscht.';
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
                skys_log('Eingeschaltet', $me);
                return 'Eingeschaltet – die erste Sicherung beginnt in Kürze.';
            case 'an': case 'aus':
                if (!$set) throw new InvalidArgumentException('Zuerst ein Konto eintragen.');
                skys_cfg_save(['an' => $cmd === 'an', 'an_seit' => $cmd === 'an' ? skys_now() : 0] + $c);
                if ($cmd === 'an') skys_request();
                skys_log($cmd === 'an' ? 'Eingeschaltet' : 'Ausgeschaltet', $me);
                return $cmd === 'an' ? 'Eingeschaltet.' : 'Ausgeschaltet – die vorhandene Sicherung bleibt.';
            case 'jetzt':
                if (!$set || !$c['an']) throw new InvalidArgumentException('Die Sicherung ist aus.');
                skys_request();
                return 'Auftrag angenommen – der Server beginnt in etwa einer Minute.';
            case 'grenze':
                skys_cfg_save(['limit_gb' => skys_gb($s('limit_gb'))] + $c);
                return 'Grenze gespeichert.';
            case 'klein_ok':
                $n = skys_newest();
                if (!$n || $s('stand') !== $n['zeit'] || array_filter(array_keys(skys_defect_stands()), fn($z) => strcmp((string)$z, $n['zeit']) > 0)) throw new InvalidArgumentException('Inzwischen gibt es einen neueren Stand – bitte die Seite neu laden und noch einmal prüfen.');
                skys_cfg_save(['klein_stand' => $n['zeit']] + $c);
                skys_request();
                skys_log('Kleineren Stand bestätigt', $me);
                return 'Bestätigt – der kleinere Stand gilt ab dem nächsten Lauf als normal.';
            case 'loeschen':
                if ($s('ja') !== '1') throw new InvalidArgumentException('Bitte zuerst das Häkchen zum Löschen setzen.');
                $now = skys_delete();
                skys_log('Gelöscht', $me);
                return $now ? 'Sicherung gelöscht.' : 'Gerade läuft eine Sicherung – sie wird abgebrochen und alles gelöscht.';
            case 'laden_car': case 'laden_json':
                [$head, $emit] = skys_download(substr($cmd, 6));
                skys_log(substr($cmd, 6) === 'car' ? 'Heruntergeladen: CAR' : 'Heruntergeladen: lesbare Fassung', $me);
                if (PHP_SAPI === 'cli') return '';   // Tests rufen skys_download direkt auf
                session_write_close();
                @set_time_limit(0);
                while (ob_get_level() > 0) ob_end_clean();
                foreach ($head as $l) header($l);
                $emit(function (string $d) { echo $d; flush(); });
                exit;
            case 'optionen':
                if (!$extra) throw new InvalidArgumentException('Unbekannte Aufgabe.');
                skys_cfg_save(['notiz' => mb_substr($s('notiz'), 0, 60), 'bilder' => $s('bilder') === '1', 'limit_gb' => skys_gb($s('limit_gb'))] + $c);
                return 'Gespeichert.';
            default:
                throw new InvalidArgumentException('Unbekannte Aufgabe.');
        }
}

// ---------------------------------------------------------------- Darstellung
function skys_form(string $cmd, string $confirm = ''): string {
    return '<form method="POST" action="admin.php?tab=ghostsky" class="gsky-f"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field()
        . '<input type="hidden" name="tab" value="ghostsky"><input type="hidden" name="action" value="skys_do"><input type="hidden" name="befehl" value="' . e($cmd) . '">'
        . (skys_current() !== '' ? '<input type="hidden" name="konto_id" value="' . e(skys_current()) . '">' : '');
}
function skys_size(int $b): string {
    if ($b >= 1073741824) return number_format($b / 1073741824, 1, ',', '.') . ' GB';
    if ($b >= 1048576) return number_format($b / 1048576, 1, ',', '.') . ' MB';
    return number_format($b / 1024, 0, ',', '.') . ' KB';
}
function skys_time(int $t): string { return (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i'); }

/** Stand des gewählten Kontos: Zahlen, Hinweise, Fehler */
function skys_status_html(array $c, array $st, ?array $n, string $dis): string {
    $h = '<p><span>Letzte gute Sicherung:</span> <b data-no-i18n>' . ($st['letzter_ok'] ? e(skys_time((int)$st['letzter_ok'])) : '–') . '</b></p>';
    if ($n) {
        foreach (['Beiträge' => 'posts', 'Likes' => 'likes', 'Follows' => 'follows'] as $l => $k) $h .= '<p><span>' . $l . ':</span> <b data-no-i18n>' . (int)$n[$k] . '</b></p>';
        $h .= '<p><span>Gesicherte Bilder und Videos:</span> <b data-no-i18n>' . (int)$st['blobs_n'] . '</b></p>'
            . '<p><span>Größe:</span> <b data-no-i18n>' . e(skys_size(skys_used())) . '</b></p>';
        if (($n['gesperrt'] ?? 0) > 0) $h .= '<p class="muted small"><span>Wegen Minderjährigenschutz nicht geladen:</span> <b data-no-i18n>' . (int)$n['gesperrt'] . '</b></p>';
    }
    if ($st['zeit_tage'] >= SKYS_STUCK_DAYS) $h .= '<p class="sv-warn small" role="status">' . gn_ui('warnung') . ' Die Prüfung dieses Kontos wird in der Zeit je Lauf nicht fertig – seit mehreren Tagen ohne Fortschritt. So wird es nicht gesichert.</p>';
    if ($st['offen'] > 0) $h .= '<p class="muted small"><span>Noch offene Dateien:</span> <b data-no-i18n>' . (int)$st['offen'] . '</b></p>';
    if ($st['defekt'] > 0) $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' <span>Beim Server defekt, nicht gesichert:</span> <b data-no-i18n>' . (int)$st['defekt'] . '</b></p>';
    $aside = count(skys_defect_stands());
    if ($aside) $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' <span>Beschädigt und beiseitegelegt:</span> <b data-no-i18n>' . $aside . '</b></p>';
    if ($st['fehlend'] > 0) $h .= '<p class="muted small"><span>Beim Server nicht mehr vorhanden:</span> <b data-no-i18n>' . (int)$st['fehlend'] . '</b></p>';
    if ($st['zu_gross'] > 0) $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' <span>Über 200 MB, nicht gesichert:</span> <b data-no-i18n>' . (int)$st['zu_gross'] . '</b></p>';
    if ($st['fehler'] !== '') $h .= '<p class="sv-bad" role="status">' . gn_ui('fehler') . ' <span>' . e($st['fehler']) . '</span> <span class="small" data-no-i18n>(' . e(skys_time((int)$st['fehler_zeit'])) . ')</span></p>';
    if ($st['geschrumpft']) {
        $h .= '<p class="sv-warn" role="status">' . gn_ui('warnung') . ' Die neue Sicherung ist leer oder nicht einmal halb so groß wie vorher. Ältere Stände werden deshalb nicht gelöscht.</p>'
            . '<div class="gsky-acts" style="margin-bottom:8px">' . skys_form('klein_ok', 'Den kleineren Stand als normal übernehmen? Alte Stände werden dann wieder nach Plan gelöscht.') . '<input type="hidden" name="stand" value="' . e($n['zeit'] ?? '') . '"><button class="btn btn-sm"' . $dis . '>Das war Absicht</button></form></div>';
    }
    return $h;
}
/** An/Aus, jetzt sichern und Herunterladen des gewählten Kontos */
function skys_buttons_html(array $c, ?array $n, string $dis): string {
    $main = skys_current() === '' ? 'btn btn-gold' : 'btn btn-sm';
    $h = '<div class="gsky-acts">';
    if ($c['an']) $h .= skys_form('jetzt') . '<button class="' . $main . '"' . $dis . '>Jetzt sichern</button></form>' . skys_form('aus', 'Regelmäßige Sicherung ausschalten?') . '<button class="btn btn-sm"' . $dis . '>Aus</button></form>';
    else $h .= skys_form('an') . '<button class="' . $main . '"' . $dis . '>Einschalten</button></form>';
    $h .= '</div>';
    if ($n) $h .= '<p class="muted small">Herunterladen:</p><div class="gsky-acts">' . skys_form('laden_car') . '<button class="btn btn-sm"' . $dis . '>' . gn_ui('herunterladen') . ' Neuestes CAR</button></form>'
        . skys_form('laden_json') . '<button class="btn btn-sm"' . $dis . '>' . gn_ui('herunterladen') . ' Lesbare Fassung</button></form></div>';
    return $h;
}
function skys_limit_form(array $c, string $dis): string {
    return skys_form('grenze') . skys_limit_field($c, 'Speichergrenze in GB (alle Konten zusammen)', $dis) . '<button class="btn btn-sm"' . $dis . '>Speichern</button></form>';
}
function skys_limit_field(array $c, string $label, string $dis): string {
    return '<label class="gsky-l"><span>' . $label . '</span><input type="number" name="limit_gb" min="1" max="2000" value="' . (int)$c['limit_gb'] . '" required' . $dis . '></label>';
}
function skys_delete_form(string $cmd, string $titel, string $text, string $dis): string {
    return '<details><summary>' . e($titel) . '</summary>' . skys_form($cmd, $titel . '?')
        . '<p class="small sv-warn">' . gn_ui('warnung') . ' <span>' . e($text) . '</span></p>'
        . '<label class="gsky-c"><input type="checkbox" name="ja" value="1" required' . $dis . '> <span>Ja, alles löschen</span></label><button class="btn btn-sm btn-danger"' . $dis . '>' . e($titel) . '</button></form></details>';
}
/** ein weiteres Konto, ausklappbar (im gewählten Konto aufrufen) */
function skys_extra_row(string $dis): string {
    $c = skys_cfg(); $st = skys_stand(); $n = skys_newest();
    [$cls, $ui, $status] = $st['abgelehnt'] ? ['sv-bad', 'stopp', 'Abgelehnt'] : (!$c['an'] ? ['sv-warn', 'pause', 'Ausgeschaltet']
        : ($st['fehler'] !== '' ? ['sv-bad', 'fehler', 'Fehler'] : ($st['zeit_tage'] >= SKYS_STUCK_DAYS ? ['sv-warn', 'warnung', 'Zu groß'] : ($st['geschrumpft'] ? ['sv-warn', 'warnung', 'Bitte prüfen'] : ($st['letzter_ok'] ? ['sv-ok', 'haken', 'Gesichert'] : ['muted', 'sanduhr', 'Wartet'])))));
    $h = '<div class="gsky-row"><details><summary><b data-no-i18n>' . e($c['notiz'] !== '' ? $c['notiz'] : '@' . $c['handle']) . '</b> · <span class="' . $cls . '">' . gn_ui($ui) . ' <span>' . $status . '</span></span></summary>'
        . '<p><span data-no-i18n>@' . e($c['handle']) . '</span><br><code class="small" data-no-i18n>' . e($c['did']) . '</code></p>';
    if ($c['versteckt']) $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' Dieses Konto bittet darum, nicht ohne Anmeldung gezeigt zu werden.</p>';
    $h .= skys_status_html($c, $st, $n, $dis);
    if (!$st['abgelehnt']) $h .= skys_buttons_html($c, $n, $dis);
    $h .= skys_form('optionen') . '<label class="gsky-l"><span>Notizname</span><input type="text" name="notiz" maxlength="60" autocomplete="off" value="' . e($c['notiz']) . '"' . $dis . '></label>'
        . '<label class="gsky-c"><input type="checkbox" name="bilder" value="1"' . ($c['bilder'] ? ' checked' : '') . $dis . '> <span>Auch Bilder und Videos sichern</span></label>'
        . skys_limit_field($c, 'Speichergrenze dieses Kontos in GB', $dis) . '<button class="btn btn-sm"' . $dis . '>Speichern</button></form>'
        . skys_delete_form('loeschen', 'Konto entfernen', 'Löscht die Sicherung dieses Kontos und nimmt es aus der Liste. Das lässt sich nicht rückgängig machen.', $dis);
    return $h . '</details></div>';
}
/** Karte „Weitere Konten“ */
function skys_extra_card(string $dis): string {
    $ids = skys_extra_ids();
    $h = '<div class="panel sz-m skys-kk"><style>.skys-kk details>.gsky-f{margin:14px 0}.skys-kk details>.gsky-acts{margin:8px 0}</style><div class="panel-title"><span>// Sicherung: weitere Konten</span></div>'
        . '<p class="sv-warn small">Nur für dich – nicht weitergeben. Angezeigt werden nur Zahlen.</p>'
        . '<p class="muted small">Nur öffentliche Daten, nicht im Server-Backup. „Mein Konto“ kommt immer zuerst.</p>';
    foreach ($ids as $id) $h .= skys_with($id, fn() => skys_extra_row($dis));
    if (!$ids) $h .= '<p class="muted small">Noch keine weiteren Konten.</p>';
    if (count($ids) < SKYS_EXTRA_MAX) {
        $h .= skys_form('w_pruefen') . '<label class="gsky-l"><span>Handle oder DID</span><input type="text" name="konto" required maxlength="300" autocomplete="off" spellcheck="false" placeholder="name.example.org"' . $dis . '></label>'
            . '<button class="btn btn-sm"' . $dis . '>Konto prüfen</button></form>';
        $v = skys_read(skys_base() . '/vorschlag.json');
        if ($v && skys_now() - (int)($v['zeit'] ?? 0) <= SKYS_VORSCHLAG_TTL) {
            $h .= '<div class="gsky-row"><p><span>Gefunden:</span> <b data-no-i18n>' . e(($v['name'] ?? '') !== '' ? $v['name'] : '–') . '</b><br><span data-no-i18n>@' . e($v['handle'] ?? '') . '</span><br><code class="small" data-no-i18n>' . e($v['did'] ?? '') . '</code></p>';
            if (!empty($v['versteckt'])) $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' Dieses Konto bittet darum, nicht ohne Anmeldung gezeigt zu werden.</p>';
            $h .= skys_form('w_uebernehmen') . '<input type="hidden" name="did" value="' . e($v['did'] ?? '') . '"><label class="gsky-l"><span>Notizname</span><input type="text" name="notiz" maxlength="60" autocomplete="off"' . $dis . '></label>'
                . '<label class="gsky-c"><input type="checkbox" name="bilder" value="1"' . $dis . '> <span>Auch Bilder und Videos sichern</span></label><button class="btn btn-sm"' . $dis . '>Hinzufügen</button></form></div>';
        }
    } else $h .= '<p class="muted small">Höchstens 10 Konten.</p>';
    return $h . skys_delete_form('alles_loeschen', 'Alles löschen (alle Konten)', 'Löscht alle Stände, Bilder, Videos und alle eingetragenen Konten. Das lässt sich nicht rückgängig machen.', $dis) . '</div>';
}

/** Karten für das Raster des GhostSky-Reiters ('' für alle außer der Besitzerin) */
function skys_cards(?array $me): string {
    if (!skys_owner($me)) return '';
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// Bluesky-Sicherung</span></div>';
    $about = '<p class="muted small">Gesichert wird nur, was öffentlich ist: Beiträge, Profil, Likes, Follows, Listen, Bilder und Videos. Direktnachrichten und private Einstellungen sind nicht dabei. Es wird kein Passwort gebraucht.</p>'
        . '<p class="muted small">Ins tägliche Server-Backup geht nur „Mein Konto“: die neuesten Datensätze, nicht die Bilder und Videos.</p>';
    if (!skys_ready()) return $h . '<p class="sv-warn">' . gn_ui('warnung') . ' Der Server-Teil der Sicherung fehlt – auf dem Server „ghostnode update“ ausführen.</p>' . $about . skys_assets_html() . '</div>';
    $dis = twofa_admin_ok($me) ? '' : ' disabled';
    $c = skys_cfg(); $st = skys_stand(); $n = skys_newest(); $set = (string)$c['did'] !== '';
    if ($dis !== '') $h .= '<p class="sv-warn small" role="status">' . gn_ui('schloss') . ' ' . e(twofa_admin_reason($me)) . '</p>';
    if ($set) {
        $run = skys_running();
        $h .= '<p class="' . ($c['an'] ? 'sv-ok' : 'sv-warn') . '">' . gn_ui($run ? 'sanduhr' : ($c['an'] ? 'haken' : 'pause')) . ' ' . ($run ? 'Läuft gerade' : ($c['an'] ? 'Eingeschaltet' : 'Ausgeschaltet')) . '</p>';
        if (!$run && $c['an'] && skys_request_pending()) $h .= '<p class="muted small">Ein Lauf ist vorgemerkt.</p>';
        $h .= skys_status_html($c, $st, $n, $dis);
        if (skys_backup_short()) $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' <span>Nicht alle neuesten Stände passen ins Server-Backup (Grenze 2 GB).</span></p>';
        $h .= skys_buttons_html($c, $n, $dis);
    }
    $h .= $about . skys_assets_html() . '</div>';

    // Konto und Einstellungen
    $h .= '<div class="panel sz-m"><div class="panel-title"><span>// Sicherung: Mein Konto</span></div>';
    if ($set) $h .= '<p><b data-no-i18n>' . e($c['name'] !== '' ? $c['name'] : '@' . $c['handle']) . '</b><br><span data-no-i18n>@' . e($c['handle']) . '</span><br><code class="small" data-no-i18n>' . e($c['did']) . '</code></p>';
    $h .= skys_form('pruefen') . '<label class="gsky-l"><span>Handle oder DID</span><input type="text" name="konto" required maxlength="300" autocomplete="off" spellcheck="false" placeholder="name.example.org"' . $dis . '></label>'
        . '<button class="btn btn-sm"' . $dis . '>Konto prüfen</button></form>';
    $v = $c['vorschlag'];
    if (is_array($v) && skys_now() - (int)($v['zeit'] ?? 0) <= SKYS_VORSCHLAG_TTL) {
        $h .= '<div class="gsky-row"><p><span>Gefunden:</span> <b data-no-i18n>' . e($v['name'] !== '' ? $v['name'] : '–') . '</b><br><span data-no-i18n>@' . e($v['handle']) . '</span><br><code class="small" data-no-i18n>' . e($v['did']) . '</code></p>'
            . skys_form('uebernehmen') . '<input type="hidden" name="did" value="' . e($v['did']) . '"><button class="btn btn-sm"' . $dis . '>Dieses Konto sichern</button></form></div>';
    }
    if ($set) {
        $h .= skys_limit_form($c, $dis)
            . skys_delete_form('loeschen', 'Sicherung löschen', 'Löscht alle Stände, Bilder, Videos und das eingetragene Konto. Das lässt sich nicht rückgängig machen.', $dis);
    }
    $log = array_slice(skys_log_list(), 0, 10);
    if ($log) {
        $h .= '<details><summary>Letzte Aktionen</summary>';
        foreach ($log as $x) $h .= '<p class="small"><span data-no-i18n>' . e(skys_time((int)($x['at'] ?? 0))) . '</span> · <span>' . e((string)($x['was'] ?? '')) . '</span></p>';
        $h .= '</details>';
    }
    $h .= '</div>';
    if ($set || skys_extra_ids()) $h .= skys_extra_card($dis);
    return $h;
}
