<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → 💾 Backup & Speicher, Abschnitt „🗄 Zusatzspeicher“ (ghostnode speicher, Block „gn-speicher“ im Root-Script).
 * Daten: status.json → „speicher“ (der Root-Agent liest /var/lib/ghostnode/speicher.json – ohne Schlüssel, ohne rclone.conf).
 * Aufträge an den Root-Agent (wie alle Server-Aufträge über sv_request):
 *   speicher_test     Verbindung prüfen – RootAdmin, normale Admins mit Server-Code
 *   speicher_bereich  „NAME an|aus“ / „alle an“ – Daten ziehen um: NUR RootAdmins (Webseite: sv_superuser_only, Agent: SUPERUSER_ONLY),
 *                     zusätzlich immer Passwort + 2FA; „alle“ nur mit eingetipptem ALLE. Der Agent startet den Umzug im Hintergrund.
 * Einrichten (Zugang, SSH-Schlüssel) nur im Terminal: ghostnode speicher einrichten --host=… --user=…
 * 📥 Umzug aus einer Cloud (ghostnode speicher import, Block „gn-speicherimport“): status.json → „speicher_import“ – nur Anzeige,
 *    keine Aufträge (Einrichten mit Token nur im Terminal).
 * Eigene Umsetzung für GhostNode.
 */
const SV_SPEICHER_ACTIONS = ['speicher_test', 'speicher_bereich'];
/** Bereiche, die das Root-Script kennt (gleiche Liste: SP_BEREICHE im Root-Script, special_action im Agent) */
const SP_CARD_BEREICHE = ['fdroid', 'mastodon-medien', 'pelican-backups'];
const SP_CARD_STALE = 900;   // Stand älter als 15 min (Wächter läuft alle 5 min) → Hinweis
/** Phasen eines Umzugs (gleich wie sp_phase_text im Root-Script) */
const SP_CARD_PHASES = ['messen' => 'Größe messen', 'probe' => 'Einhängen testen', 'vorab' => 'Vorab-Kopie (Dienste laufen)', 'pruefen' => 'Prüfen',
    'abgleich' => 'Letzter Abgleich (Dienste angehalten)', 'umschalten' => 'Umschalten'];

/** Argument eines Zusatzspeicher-Auftrags prüfen (wie im Agent) */
function sv_speicher_arg_ok(string $action, string $arg): bool {
    if ($action === 'speicher_test') return $arg === '';
    if ($action !== 'speicher_bereich') return false;
    if (!preg_match('/^([a-z][a-z0-9-]{1,30}) (an|aus)$/D', $arg, $m)) return false;
    return in_array($m[1], SP_CARD_BEREICHE, true) || $m[1] === 'alle';
}
/** „speicher“ aus status.json säubern (nur bekannte Felder, Zahlen als int) oder null (alter Agent) */
function sv_speicher_info(?array $s): ?array {
    $sp = $s['speicher'] ?? null;
    if (!is_array($sp)) return null;
    if (empty($sp['configured'])) return ['configured' => false];
    $int = fn($v) => is_int($v) && $v >= 0 ? $v : null;
    $txt = fn($v, string $rx) => is_string($v) && preg_match($rx, $v) ? $v : '';
    $out = ['configured' => true, 'on' => ($sp['on'] ?? false) === true, 'mounted' => ($sp['mounted'] ?? false) === true, 'time' => $int($sp['time'] ?? null) ?? 0,
        'host' => $txt($sp['host'] ?? null, '/^[A-Za-z0-9.-]{1,253}$/'), 'user' => $txt($sp['user'] ?? null, '/^[A-Za-z0-9._-]{1,64}$/'), 'port' => $int($sp['port'] ?? null),
        'dir' => $txt($sp['dir'] ?? null, '#^[A-Za-z0-9_./-]{1,120}$#'), 'cache' => $txt($sp['cache'] ?? null, '/^(writes|full)$/'),
        'total' => $int($sp['total'] ?? null), 'used' => $int($sp['used'] ?? null), 'free' => $int($sp['free'] ?? null), 'warn_pct' => $int($sp['warn_pct'] ?? null) ?: 90, 'bereiche' => []];
    foreach (array_slice((array)($sp['bereiche'] ?? []), 0, 20) as $b) {
        if (!is_array($b) || !in_array($b['name'] ?? '', SP_CARD_BEREICHE, true)) continue;
        $out['bereiche'][] = ['name' => $b['name'], 'label' => mb_substr((string)($b['label'] ?? ''), 0, 120), 'path' => $txt($b['path'] ?? null, '#^/[A-Za-z0-9._/-]{1,250}$#'),
            'installed' => ($b['installed'] ?? false) === true, 'active' => ($b['active'] ?? false) === true, 'mounted' => ($b['mounted'] ?? false) === true,
            'size' => $int($b['size'] ?? null), 'since' => $int($b['since'] ?? null) ?? 0];
    }
    $j = is_array($sp['job'] ?? null) ? $sp['job'] : [];
    $pct = $int($j['pct'] ?? null);
    $out['job'] = ['time' => $int($j['time'] ?? null) ?? 0, 'state' => in_array($j['state'] ?? '', ['läuft', 'ok', 'Fehler'], true) ? $j['state'] : '', 'msg' => mb_substr((string)($j['msg'] ?? ''), 0, 200),
        'phase' => isset(SP_CARD_PHASES[$j['phase'] ?? '']) ? $j['phase'] : '', 'pct' => $pct !== null && $pct <= 100 ? $pct : null,
        'done' => $txt($j['done'] ?? null, '/^[0-9.]{1,12} ?[A-Za-z]{0,6}$/'), 'total' => $txt($j['total'] ?? null, '/^[0-9.]{1,12} ?[A-Za-z]{0,6}$/'),
        'speed' => $txt($j['speed'] ?? null, '#^[0-9.]{1,12} ?[A-Za-z]{0,6}/s$#'), 'eta' => $txt($j['eta'] ?? null, '/^[0-9a-z.-]{1,20}$/')];
    return $out;
}

/** Anbieter des Imports (gleiche Liste: SPI_ANBIETER_LISTE im Root-Script, speicher_import_info im Agent) */
const SPI_CARD_ANBIETER = ['onedrive' => 'OneDrive (Microsoft)', 'google' => 'Google Drive', 'dropbox' => 'Dropbox', 'pcloud' => 'pCloud', 'box' => 'Box', 'icloud' => 'iCloud Drive (Apple)'];
/** Was je Anbieter NICHT mitkommt (gleich wie spi_missing im Root-Script) */
const SPI_CARD_MISSING = [
    'onedrive' => 'Persönlicher Tresor (Personal Vault – vorher in einen normalen Ordner verschieben), „Für mich freigegeben“, OneNote-Notizbücher (vorher exportieren), Versionsverlauf, Papierkorb',
    'google' => '„Für mich freigegeben“ (nur eigene Ablage; Verknüpfungen werden übersprungen), geteilte Ablagen, Google Formulare/Sites/My Maps, Versionsverlauf, Papierkorb; Docs/Tabellen/Präsentationen kommen als docx/xlsx/pptx',
    'dropbox' => 'Für mich freigegebene Ordner, die nicht „hinzugefügt“ sind, Versionsverlauf, gelöschte Dateien; Paper-Dokumente kommen als HTML/Markdown',
    'pcloud' => 'pCloud Crypto-Ordner (vorher entschlüsseln), Papierkorb/Rewind, Freigaben anderer',
    'box' => 'Für mich freigegebene Ordner anderer, Box Notes nur als .boxnote-Datei, Versionsverlauf, Papierkorb',
    'icloud' => 'iCloud-Fotos (eigener Export), Ordner anderer, Papierkorb; mit „Erweiterter Datenschutz“ geht es nicht'];

/** „speicher_import“ aus status.json säubern (nur bekannte Felder) oder null (alter Agent) */
function sv_speicher_import_info(?array $s): ?array {
    $si = $s['speicher_import'] ?? null;
    if (!is_array($si)) return null;
    if (empty($si['configured'])) return ['configured' => false];
    $int = fn($v) => is_int($v) && $v >= 0 ? $v : null;
    $txt = fn($v, string $rx) => is_string($v) && preg_match($rx, $v) ? $v : '';
    $j = is_array($si['job'] ?? null) ? $si['job'] : [];
    $c = is_array($si['check'] ?? null) ? $si['check'] : [];
    $pct = $int($j['pct'] ?? null);
    $out = ['configured' => true, 'time' => $int($si['time'] ?? null) ?? 0, 'anbieter' => isset(SPI_CARD_ANBIETER[$si['anbieter'] ?? '']) ? $si['anbieter'] : '',
        'us' => ($si['us'] ?? false) === true, 'host' => $txt($si['host'] ?? null, '/^[A-Za-z0-9.-]{1,253}$/'), 'user' => $txt($si['user'] ?? null, '/^[A-Za-z0-9._-]{1,64}$/'),
        'port' => $int($si['port'] ?? null), 'ziel' => $txt($si['ziel'] ?? null, '#^[A-Za-z0-9_./-]{1,120}$#'), 'auth' => $txt($si['auth'] ?? null, '/^(passwort|schluessel)$/'),
        'bwlimit' => $txt($si['bwlimit'] ?? null, '/^[0-9.]{1,8}[KMG]?$/'), 'ready' => ($si['ready'] ?? false) === true, 'running' => ($si['running'] ?? false) === true,
        'complete' => ($si['complete'] ?? false) === true,
        'safety_warn' => $txt($si['safety_warn'] ?? null, '/^(Not-Aus|Wartung)( und Wartung)?$/u'),
        'job' => ['time' => $int($j['time'] ?? null) ?? 0, 'state' => in_array($j['state'] ?? '', ['läuft', 'ok', 'Fehler', 'gestoppt'], true) ? $j['state'] : '',
            'msg' => mb_substr((string)($j['msg'] ?? ''), 0, 200), 'phase' => in_array($j['phase'] ?? '', ['kopieren', 'pruefen'], true) ? $j['phase'] : '',
            'pct' => $pct !== null && $pct <= 100 ? $pct : null, 'done' => $txt($j['done'] ?? null, '/^[0-9.]{1,12} ?[A-Za-z]{0,6}$/'),
            'total' => $txt($j['total'] ?? null, '/^[0-9.]{1,12} ?[A-Za-z]{0,6}$/'), 'speed' => $txt($j['speed'] ?? null, '#^[0-9.]{1,12} ?[A-Za-z]{0,6}/s$#'),
            'eta' => $txt($j['eta'] ?? null, '/^[0-9a-z.-]{1,20}$/'), 'errors' => $int($j['errors'] ?? null)],
        'check' => []];
    foreach (['time', 'rc', 'ok', 'missing', 'differ', 'errors', 'src_count', 'src_bytes', 'dst_count', 'dst_bytes'] as $k) $out['check'][$k] = $int($c[$k] ?? null);
    return $out;
}

/** Karte „📥 Umzug aus einer Cloud“ (sz-xl, nur Anzeige) – leer bei altem Agent */
function bk_speicher_import_card(?array $s, int $now): string {
    $si = sv_speicher_import_info($s);
    if ($si === null) return '';
    $h = '<div class="panel sz-xl" id="cloud-import"><div class="panel-title"><span>// ' . gn_img('eingang', 22) . ' Umzug aus einer Cloud</span>';
    if (empty($si['configured'])) {
        return $h . '<span class="muted">● nicht eingerichtet</span></div>'
            . '<p>Einmaliger Umzug aus OneDrive, Google Drive, Dropbox, pCloud, Box oder iCloud Drive auf die Storage Box – mit einem <b>eigenen</b> Sub-Account. Es wird nur kopiert, nie gelöscht.</p>'
            . '<p class="muted small">US-Anbieter unterliegen dem US CLOUD Act und FISA 702 – der Import holt die Daten von dort weg in die EU. Einrichten nur im Terminal (Token verdeckt): <code>ghostnode speicher import einrichten onedrive</code> (server/ROOTSERVER.md → Umzug aus OneDrive).</p></div>';
    }
    $j = $si['job'];
    $label = SPI_CARD_ANBIETER[$si['anbieter']] ?? 'Cloud';
    [$cls, $sym, $txt] = $si['complete'] ? ['sv-ok', '✔', 'vollständig']
        : ($j['state'] === 'läuft' ? ['sv-warn', '⏳', $j['phase'] === 'pruefen' ? 'prüft' : 'kopiert']
        : ($j['state'] === 'Fehler' ? ['sv-bad', '✖', 'Fehler'] : ($j['state'] === 'gestoppt' ? ['muted', '■', 'angehalten']
        : ($j['state'] === 'ok' ? ['sv-ok', '✔', 'kopiert – Prüfung fehlt'] : ['muted', '●', $si['ready'] ? 'bereit' : 'Einrichtung unvollständig']))));
    $h .= '<span class="' . $cls . '" role="status"><span aria-hidden="true">' . gn_sym((string)$sym) . '</span> ' . e($txt) . '</span></div>'
        . '<div class="sv-k"><span>Quelle</span><b>' . e($label) . ($si['us'] ? ' <span class="sv-warn small">US-Anbieter (CLOUD Act)</span>' : '') . '</b></div>'
        . '<div class="sv-k"><span>Ziel</span><b><code>' . e($si['user'] . '@' . $si['host'] . ($si['port'] ? ':' . $si['port'] : '') . ' → ' . $si['ziel']) . '</code></b></div>';
    if ($si['bwlimit'] !== '') $h .= '<div class="sv-k"><span>Bandbreite</span><b>höchstens ' . e($si['bwlimit']) . '/s</b></div>';
    if ($j['state'] !== '') {
        $h .= '<div class="sv-k"><span>Auftrag</span><b>' . e($j['state']) . ($j['time'] ? ' · ' . bk_when($j['time']) : '') . '</b></div>'
            . ($j['msg'] !== '' ? '<p class="muted small">' . e($j['msg']) . '</p>' : '');
        if ($j['state'] === 'läuft' && $j['phase'] === 'kopieren') {
            $bits = array_filter([$j['pct'] !== null ? $j['pct'] . ' %' : '', $j['done'] !== '' ? $j['done'] . ($j['total'] !== '' ? ' von ' . $j['total'] : '') : '',
                $j['speed'], $j['eta'] !== '' && $j['eta'] !== '-' ? 'noch ' . $j['eta'] : '', ($j['errors'] ?? 0) . ' Fehler'], fn($x) => $x !== '');
            $h .= '<p class="small" role="status">' . e(implode(' · ', $bits)) . '</p>'
                . ($j['pct'] !== null ? '<div class="sv-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $j['pct'] . '" aria-label="Fortschritt des Imports"><i style="width:' . $j['pct'] . '%;background:var(--accent-cyan)"></i></div>' : '');
        } elseif ($j['errors']) $h .= '<p class="sv-warn small">▲ ' . (int)$j['errors'] . ' Fehler im letzten Lauf – erneut starten kopiert nur Fehlendes.</p>';
    }
    $c = $si['check'];
    if ($c['time']) {
        $h .= '<div class="sv-k"><span>Prüfung</span><b class="' . ($c['ok'] === 1 ? 'sv-ok' : 'sv-bad') . '">'
            . ($c['ok'] === 1 ? 'vollständig – 0 Unterschiede' : (int)$c['missing'] . ' fehlen, ' . (int)$c['differ'] . ' abweichend, ' . (int)$c['errors'] . ' Fehler') . ' · ' . bk_when($c['time']) . '</b></div>';
        if ($c['src_count'] !== null && $c['dst_count'] !== null)
            $h .= '<p class="muted small">Quelle ' . (int)$c['src_count'] . ' Dateien / ' . e(sv_bytes((float)$c['src_bytes'])) . ' · Box ' . (int)$c['dst_count'] . ' Dateien / ' . e(sv_bytes((float)$c['dst_bytes'])) . '</p>';
        if ($c['ok'] === 1) $h .= '<p class="small">Jetzt den Zugang löschen: <code>ghostnode speicher import entfernen</code> – und die App-Freigabe beim Anbieter widerrufen.</p>';
    } else $h .= '<div class="sv-k"><span>Prüfung</span><b class="muted">noch keine</b></div>';
    if ($j['state'] === 'läuft' && $si['safety_warn'] !== '') $h .= '<p class="sv-warn small" role="alert">▲ ' . e($si['safety_warn']) . ' der Webseite ist an – der Import läuft trotzdem weiter. Anhalten auf dem Server: <code>ghostnode speicher import stoppen</code></p>';
    if ($si['time'] > 0 && $now - $si['time'] > SP_CARD_STALE && $j['state'] === 'läuft') $h .= '<p class="sv-warn small">▲ Stand von ' . bk_when($si['time']) . ' – läuft der Import noch?</p>';
    if (isset(SPI_CARD_MISSING[$si['anbieter']])) $h .= '<p class="muted small"><b>Kommt nicht mit:</b> ' . e(SPI_CARD_MISSING[$si['anbieter']]) . '.</p>';
    $h .= '<p class="muted small">Weder der Import-Zugang (Token) noch die importierten Dateien sind im täglichen Backup – die Dateien liegen nur auf der Storage Box. '
        . 'Auf dem Server: <code>ghostnode speicher import status|start|pruefen|stoppen|entfernen</code></p>';
    return $h . '</div>';
}

/** POST bk_speicher (do = test | an | aus | alle) → sv_request; Rechte, Server-Code und Agent-Ordner prüft sv_request, der Agent noch einmal selbst */
function bk_speicher_post(array $in, string $otp): string {
    $sp = sv_speicher_info(sv_status());
    if (!$sp || empty($sp['configured'])) throw new InvalidArgumentException('Der Zusatzspeicher ist auf dem Server nicht eingerichtet (ghostnode speicher einrichten).');
    $do = (string)($in['do'] ?? '');
    if ($do === 'test') return sv_request('speicher_test', '', $otp);
    if (!in_array($do, ['an', 'aus', 'alle'], true)) throw new InvalidArgumentException('Unbekannter Auftrag.');
    if (!sv_is_superuser()) throw new InvalidArgumentException('Bereiche auslagern oder zurückholen dürfen nur RootAdmins – auch mit Server-Code nicht (als root: ghostnode rootadmin @name).');
    if (($sp['job']['state'] ?? '') === 'läuft') throw new InvalidArgumentException('Es läuft schon ein Umzug – bitte warten, bis er fertig ist.');
    if (!sv_stepup_ok()) throw new InvalidArgumentException(twofa_admin_reason(current_user()));
    if ($do === 'alle') {
        if ((string)($in['confirm'] ?? '') !== 'ALLE') throw new InvalidArgumentException('Zum Bestätigen ALLE eintippen.');
        if (!$sp['on'] || !$sp['mounted']) throw new InvalidArgumentException('Der Zusatzspeicher ist nicht eingehängt – zuerst auf dem Server: ghostnode speicher an');
        $msg = sv_request('speicher_bereich', 'alle an', $otp);
        audit('Zusatzspeicher: alle Bereiche auslagern', '', 'security');
        return $msg;
    }
    $name = (string)($in['bereich'] ?? '');
    $b = null;
    foreach ($sp['bereiche'] as $x) if ($x['name'] === $name) $b = $x;
    if (!$b) { audit('Zusatzspeicher: Auftrag abgelehnt', 'unbekannter Bereich ' . mb_substr($name, 0, 40), 'security'); throw new InvalidArgumentException('Diesen Bereich gibt es nicht.'); }
    if ($do === 'an' && $b['active']) return 'Bereich „' . $name . '“ ist schon ausgelagert.';
    if ($do === 'an' && !$b['installed']) throw new InvalidArgumentException('Bereich „' . $name . '“ gibt es auf diesem Server nicht.');
    if ($do === 'an' && (!$sp['on'] || !$sp['mounted'])) throw new InvalidArgumentException('Der Zusatzspeicher ist nicht eingehängt – zuerst auf dem Server: ghostnode speicher an');
    if ($do === 'aus' && !$b['active']) return 'Bereich „' . $name . '“ ist nicht ausgelagert.';
    $msg = sv_request('speicher_bereich', $name . ' ' . $do, $otp);
    audit('Zusatzspeicher: Bereich ' . ($do === 'an' ? 'auslagern' : 'zurückholen'), $name, 'security');
    return $msg;
}

/** Abschnitt „🗄 Zusatzspeicher“ (zwei Karten sz-m: Zustand + Bereiche) */
function bk_speicher_section(?array $s, int $now): string {
    $sp = sv_speicher_info($s);
    $h = '<h2 class="bk-sec" id="zusatzspeicher">' . gn_img('speicher', 22) . ' Zusatzspeicher</h2><div class="gna-grid nx-masonry">';
    if (!$sp || empty($sp['configured'])) {
        return $h . '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('speicher', 22) . ' Zusatzspeicher</span><span class="muted">● nicht eingerichtet</span></div>'
            . '<p>Große, wiederherstellbare Daten (F-Droid-Downloads, Mastodon-Medien, Spielserver-Backups) können auf eine Storage Box ausgelagert werden – mit einem <b>eigenen</b> Sub-Account, nie mit dem Zugang der Backups.</p>'
            . '<p class="muted small">Auf dem Server: <code>ghostnode speicher einrichten --host=uNNNNN-sub2.your-storagebox.de --user=uNNNNN-sub2</code>, dann <code>ghostnode speicher test</code> und <code>ghostnode speicher an</code> (server/ROOTSERVER.md → Zusatzspeicher).</p></div>' . bk_speicher_import_card($s, $now) . '</div>';
    }
    [$act] = bk_can_act();
    $su = sv_is_superuser() && $act;
    $busy = ($sp['job']['state'] ?? '') === 'läuft';
    $form = fn(string $do, string $label, string $extra = '', string $confirm = '') => '<form method="POST" class="bk-inline"' . ($confirm !== '' ? ' onsubmit="return confirm(' . e(json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"' : '') . '>'
        . '<input type="hidden" name="tab" value="speicher"><input type="hidden" name="action" value="bk_speicher"><input type="hidden" name="do" value="' . e($do) . '">' . $extra
        . bk_otp_field($do === 'test' ? 'speicher_test' : 'speicher_bereich') . '<button class="btn btn-sm"' . ($busy && $do !== 'test' ? ' disabled' : '') . '>' . e($label) . '</button></form>';
    // Karte 1: Zustand
    $stale = $sp['time'] > 0 && $now - $sp['time'] > SP_CARD_STALE;
    [$cls, $sym, $txt] = !$sp['on'] ? ['muted', '●', 'aus'] : ($sp['mounted'] ? ['sv-ok', '✔', 'eingehängt'] : ['sv-bad', '✖', 'nicht erreichbar']);
    $h .= '<div class="panel sz-m"><div class="panel-title"><span>// Zustand</span><span class="' . $cls . '" role="status"><span aria-hidden="true">' . gn_sym((string)$sym) . '</span> ' . $txt . '</span></div>'
        . '<div class="sv-k"><span>Zugang</span><b><code>' . e($sp['user'] . '@' . $sp['host'] . ($sp['port'] ? ':' . $sp['port'] : '')) . '</code></b></div>'
        . '<div class="sv-k"><span>Ordner auf der Box</span><b><code>' . e($sp['dir']) . '</code></b></div>'
        . '<div class="sv-k"><span>Cache</span><b>' . e($sp['cache'] === 'full' ? 'voll (Lesen + Schreiben, lokal begrenzt)' : 'nur Schreiben') . '</b></div>';
    if ($sp['total']) {
        $pct = $sp['used'] !== null ? $sp['used'] / max(1, $sp['total']) * 100 : 0;
        $h .= '<div class="sv-k"><span>Platz</span><b>' . e(sv_bytes((float)$sp['used'])) . ' von ' . e(sv_bytes((float)$sp['total'])) . ' belegt · ' . e(sv_bytes((float)$sp['free'])) . ' frei</b></div>' . sv_bar($pct);
        if ($pct >= $sp['warn_pct']) $h .= '<p class="sv-warn small" role="alert">▲ Die Storage Box ist zu ' . (int)$pct . ' % belegt – vergrößern oder Bereiche zurückholen.</p>';
    } else $h .= '<div class="sv-k"><span>Platz</span><b>unbekannt</b></div>';
    if ($sp['on'] && !$sp['mounted']) $h .= '<p class="sv-bad small" role="alert">Die Box ist nicht eingehängt. Ausgelagerte Ordner sind dann leer und schreibgeschützt (es landet nichts versehentlich auf der lokalen Platte); der Wächter verbindet alle 5 Minuten neu. Auf dem Server: <code>ghostnode speicher status</code></p>';
    if ($stale) $h .= '<p class="sv-warn small">▲ Stand von ' . bk_when($sp['time']) . ' – läuft der Wächter?</p>';
    if ($sp['job']['state'] !== '') {
        $jc = ['läuft' => ['sv-warn', '⏳'], 'ok' => ['sv-ok', '✔'], 'Fehler' => ['sv-bad', '✖']][$sp['job']['state']];
        $jb = $sp['job'];
        $h .= '<div class="sv-k"><span>' . ($busy ? 'Umzug' : 'Letzter Umzug') . '</span><b class="' . $jc[0] . '">' . $jc[1] . ' ' . e($jb['state']) . ' · ' . bk_when($jb['time']) . '</b></div>'
            . ($jb['msg'] !== '' ? '<p class="muted small">' . e($jb['msg']) . '</p>' : '');
        if ($busy && $jb['phase'] !== '') {   // Fortschritt (rclone): Phase, Prozent, übertragen/gesamt, Tempo, Restzeit
            $bits = array_filter([$jb['pct'] !== null ? $jb['pct'] . ' %' : '', $jb['done'] !== '' ? $jb['done'] . ($jb['total'] !== '' ? ' von ' . $jb['total'] : '') : '',
                $jb['speed'], $jb['eta'] !== '' && $jb['eta'] !== '-' ? 'noch ' . $jb['eta'] : ''], fn($x) => $x !== '');
            $h .= '<div class="sv-k"><span>Phase</span><b>' . e(SP_CARD_PHASES[$jb['phase']]) . '</b></div>'
                . ($bits ? '<p class="small" role="status">' . e(implode(' · ', $bits)) . '</p>' : '')
                . ($jb['pct'] !== null ? '<div class="sv-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $jb['pct'] . '" aria-label="Fortschritt des Umzugs"><i style="width:' . $jb['pct'] . '%;background:var(--accent-cyan)"></i></div>' : '');
        }
    }
    $h .= '<p class="muted small">Inhalte der Bereiche sind <b>nicht</b> im täglichen Backup (groß, wiederherstellbar) – nur Einstellungen und die Liste der Bereiche. Nie ausgelagert: Datenbanken, Mail, Backups.</p>';
    if ($act) $h .= '<div class="bk-row">' . $form('test', 'Verbindung testen') . '</div>';
    $h .= '</div>';
    // Karte 2: Bereiche
    $h .= '<div class="panel sz-m"><div class="panel-title"><span>// Bereiche</span><span class="muted small">' . count(array_filter($sp['bereiche'], fn($b) => $b['active'])) . ' ausgelagert</span></div>'
        . '<div class="sv-p-scroll"><table class="sv-t bk-t"><thead><tr><th scope="col">Bereich</th><th scope="col">Zustand</th><th scope="col">Größe</th>' . ($su ? '<th scope="col">Aktion</th>' : '') . '</tr></thead><tbody>';
    $local = 0;
    foreach ($sp['bereiche'] as $b) {
        if (!$b['installed'] && !$b['active']) { $st = ['muted', '– nicht vorhanden']; }
        elseif ($b['active']) $st = $b['mounted'] ? ['sv-ok', 'ausgelagert'] : ['sv-bad', 'nicht erreichbar'];
        else { $st = ['', '● lokal']; $local++; }
        $btn = '';
        if ($su && $b['active']) $btn = $form('aus', 'Zurückholen', '<input type="hidden" name="bereich" value="' . e($b['name']) . '">', 'Bereich „' . $b['name'] . '“ zurück auf die lokale Platte holen? Der Dienst hält dabei kurz an.');
        elseif ($su && $b['installed']) $btn = $form('an', 'Auslagern', '<input type="hidden" name="bereich" value="' . e($b['name']) . '">', 'Bereich „' . $b['name'] . '“ auf die Storage Box auslagern? Erst eine Kopie bei laufendem Dienst, danach hält er nur für den letzten Abgleich und die Prüfung an; die lokale Kopie wird nach der Prüfung gelöscht.');
        $h .= '<tr><td><b>' . e($b['label'] !== '' ? $b['label'] : $b['name']) . '</b><br><code class="small">' . e($b['path']) . '</code></td>'
            . '<td class="' . $st[0] . '">' . $st[1] . ($b['active'] && $b['since'] ? '<br><span class="muted small">seit ' . bk_when($b['since']) . '</span>' : '') . '</td>'
            . '<td>' . ($b['size'] !== null ? e(sv_bytes((float)$b['size'])) : '–') . '</td>' . ($su ? '<td class="bk-acts">' . $btn . '</td>' : '') . '</tr>';
    }
    $h .= '</tbody></table></div>';
    if ($busy) $h .= '<p class="sv-warn small" role="status">Ein Umzug läuft gerade im Hintergrund – die Seite aktualisiert sich.</p>';
    if ($su && $local > 0) {
        $h .= '<details class="bk-ed bk-danger"><summary>Alle Bereiche auslagern (' . $local . ')</summary>'
            . '<p class="muted small">Alle lokalen Bereiche, einer nach dem anderen: Probe, Kopie bei laufenden Diensten, kurz anhalten für Abgleich und Prüfung, umschalten. Beim ersten Fehler hält der Server an und meldet, welche fertig sind. </p>'
            . '<form method="POST" class="bk-row"><input type="hidden" name="tab" value="speicher"><input type="hidden" name="action" value="bk_speicher"><input type="hidden" name="do" value="alle">'
            . '<label class="bk-f">Zum Bestätigen ALLE eintippen<input name="confirm" required pattern="ALLE" autocomplete="off" aria-label="Zum Bestätigen ALLE eintippen"></label>'
            . '<button class="btn btn-sm"' . ($busy ? ' disabled' : '') . '>Alle Bereiche auslagern</button></form></details>';
    } elseif (!$su) {
        $h .= '<p class="muted small">Auslagern und Zurückholen dürfen nur RootAdmins (Passwort + 2FA). Auf dem Server: <code>ghostnode speicher bereich an|aus NAME|alle</code></p>';
    }
    return $h . '</div>' . bk_speicher_import_card($s, $now) . '</div>';
}
