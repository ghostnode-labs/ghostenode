<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPush in „Mein Bereich“ (inc/modules/ghostpush.php): für alle Mitglieder mit dem Recht „push.use“ Browser-Benachrichtigungen und
 * ntfy-App (QR + einmal gezeigte Zugangsdaten), Geräte, Testmeldung, Kategorien, Kanäle, Ruhezeit; für Besitzerin/RootAdmin zusätzlich die
 * Server-Warnungen (Änderungen nur mit Zwei-Faktor-Anmeldung). „Ansicht als Rolle“ ist nur lesend. Keine Inline-Skripte.
 */
require_once __DIR__ . '/ghostpush.php';

const GPUSH_ADDS_PER_DAY = 20;   // neue Geräte je Mitglied und Tag (jedes legt einen Benutzer im Meldedienst an); nicht für Besitzerin/RootAdmin

/** Aktion aus me.php (POST, CSRF dort geprüft) → ['msg' => …, 'neu' => Zugangsdaten|null]. Fremde Geräte-Nummern sind wirkungslos. */
function gpush_me_action(array $me, array $in): array {
    if (!empty($me['preview'])) throw new RuntimeException('In „Ansicht als Rolle“ lässt sich hier nichts ändern.');
    if (!gpush_view_ok($me)) throw new RuntimeException('Keine Berechtigung.');
    $admin = gpush_may($me);
    if ($admin) {
        require_once __DIR__ . '/../core/twofa.php';
        if (!twofa_session_2fa($me)) throw new RuntimeException('Bitte melde dich mit Zwei-Faktor an, um GhostPush zu ändern.');
    }
    $uid = (int)$me['id'];
    $ok = fn(string $msg, ?array $neu = null): array => ['msg' => $msg, 'neu' => $neu];
    switch ((string)($in['do'] ?? '')) {
        case 'add':
            if (!$admin && !gpush_day_cap($uid, false, gpush_now(), 'add', GPUSH_ADDS_PER_DAY)) throw new RuntimeException('Heute wurden schon sehr viele Geräte angelegt – bitte morgen wieder.');
            return $ok('Gerät angelegt. Die Zugangsdaten stehen unten – nur jetzt.', gpush_device_add($uid, (string)($in['name'] ?? '')));
        case 'remove':
            return $ok(gpush_device_remove($uid, (int)($in['id'] ?? 0)) ? 'Gerät entfernt – der Zugang ist sofort weg.' : 'Dieses Gerät gibt es nicht.');
        case 'webadd':
            webpush_save($uid, (array)json_decode((string)($in['sub'] ?? ''), true), (string)($in['ua'] ?? ''), 'gp');
            return $ok('Dieser Browser ist angemeldet.');
        case 'webdel':
            $id = (int)($in['id'] ?? 0);   // nur eigene Nummern
            $gp = array_filter(webpush_list($uid, 'gp'), fn($s) => (int)$s['id'] === $id);
            webpush_delete($uid, '', $id, $gp ? 'gp' : null);   // nur GhostPush abmelden; ein reines VRC-Nexus-Abo wird ganz entfernt
            return $ok('Browser abgemeldet.');
        case 'test':
            if (!gpush_device_count($uid)) return $ok('Keine Testmeldung: noch kein Gerät.');
            if ($admin) {   // Besitzerin/RootAdmin prüfen den Weg der Server-Warnungen (und dazu ihre Browser)
                $web = gpush_send($uid, 'probe', false);
                if (!array_filter(gpush_devices($uid), fn($d) => (int)$d['warn'] === 1)) return $ok('Keine Test-Warnung: kein Gerät bekommt Server-Warnungen – bitte ein ntfy-Gerät (neu) hinzufügen.' . ($web ? ' Der Browser-Test ist unterwegs.' : ''));
                $n = gpush_melden('test', '', $uid);
                return $ok($n || $web ? 'Testmeldung ist unterwegs.' : 'Keine Testmeldung: gerade eben schon getestet.');
            }
            return $ok(gpush_send($uid, 'probe') ? 'Testmeldung ist unterwegs.' : 'Keine Testmeldung: gerade eben schon getestet oder beide Kanäle aus.');
        case 'mprefs':
            gpush_member_prefs_save($uid, $in);
            return $ok('Gespeichert.');
        case 'prefs':
            if (!$admin) throw new RuntimeException('Keine Berechtigung.');
            $p = gpush_prefs($uid);
            gpush_prefs_save($uid, $in + ['quiet_from' => $p['quiet_from'], 'quiet_to' => $p['quiet_to']]);   // Ruhezeit steht in der anderen Karte
            return $ok('Gespeichert.');
    }
    throw new RuntimeException('Unbekannte Aktion.');
}

/** Anbieter eines Browser-Push-Dienstes (alle US-Unternehmen) – nur zur Kennzeichnung */
function gpush_provider(string $endpoint): string {
    $h = strtolower((string)parse_url($endpoint, PHP_URL_HOST));
    foreach (['.googleapis.com' => 'Google', '.mozilla.com' => 'Mozilla', '.mozaws.net' => 'Mozilla', '.windows.com' => 'Microsoft', '.apple.com' => 'Apple'] as $end => $name)
        if (str_ends_with('.' . $h, $end)) return $name;
    return '';
}

function gpush_me_view(array $me, ?array $neu): void {
    if (!gpush_view_ok($me)) return;
    $uid = (int)$me['id'];
    $admin = gpush_may($me);
    $conf = gpush_conf();
    require_once __DIR__ . '/../core/twofa.php';
    $preview = !empty($me['preview']);
    $can = !$preview && (!$admin || twofa_session_2fa($me));
    $off = $can ? '' : ' disabled';
    $form = fn(string $do, string $attr = '') => '<form method="POST"' . $attr . '><input type="hidden" name="tab" value="push"><input type="hidden" name="action" value="ghostpush"><input type="hidden" name="do" value="' . $do . '">';
    echo '<style>.gp-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;align-items:start}.gp-grid>.me-card{margin:0;min-width:0}#gp-neu{position:relative;z-index:2}'
       . '@media(max-width:700px){.gp-grid{grid-template-columns:minmax(0,1fr)}}.gp-grid dt{color:var(--text-muted);font-size:.85rem;margin-top:8px}.gp-grid dd{margin:0;display:flex;gap:8px;align-items:center;flex-wrap:wrap}'
       . '.gp-grid dd code{overflow-wrap:anywhere;min-width:0}.gp-grid .btn{min-height:44px}.gp-grid label.check{display:flex;gap:8px;align-items:center;min-height:44px}'
       . '.gp-grid input[type=time],.gp-grid input[type=text]{min-height:44px;box-sizing:border-box}.gp-grid canvas{background:#fff;padding:12px;width:100%;max-width:220px;height:auto}'
       . '.gp-grid ol{margin:6px 0;padding-left:20px}.gp-grid li{margin:4px 0}.gp-dev{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center;justify-content:space-between;border-bottom:1px solid var(--border-color);padding:6px 0}</style>';
    if ($preview) echo '<div class="me-card">' . gn_ui('warnung') . ' „Ansicht als Rolle“: hier nur lesen.</div>';
    elseif (!$can) echo '<div class="me-card bad">' . gn_ui('warnung') . ' Änderungen gehen nur mit einer Anmeldung mit Zwei-Faktor (<a href="admin.php?tab=account">Mein Konto</a>).</div>';
    echo '<div class="grid2 gp-grid">';
    if ($neu) {
        echo '<section class="me-card sz-xl" id="gp-neu" aria-labelledby="gp-neu-h"><h3 id="gp-neu-h">' . gn_img('ghostpush', 22) . ' Neues Gerät „<span data-no-i18n>' . e($neu['name']) . '</span>“</h3>'
           . '<p><b>Diese Angaben zeigen wir nur jetzt.</b> Danach lässt sich das Passwort nicht mehr anzeigen – dann einfach das Gerät entfernen und neu anlegen.</p>'
           . '<canvas data-qr="' . e($neu['link']) . '" role="img" aria-label="QR-Code mit Server und Thema für die ntfy-App"></canvas>'
           . '<p class="muted">Der QR-Code enthält nur Server und Thema, nicht das Passwort.</p><dl>';
        foreach (['Server' => $neu['server'], 'ntfy-Thema' => $neu['topic'], 'Benutzername' => $neu['user'], 'Passwort' => $neu['pass']] as $l => $v)
            echo '<dt>' . $l . '</dt><dd><code data-no-i18n>' . e($v) . '</code><button type="button" class="btn btn-sm" data-gp-copy="' . e($v) . '" aria-label="' . $l . ' kopieren">Kopieren</button></dd>';
        echo '</dl></section>';
    }
    $dev = gpush_devices($uid);
    $subs = webpush_list($uid);
    $max = webpush_max($uid);
    $full = count($dev) + count($subs) >= $max;
    if ($admin && $conf && !array_filter($dev, fn($d) => (int)$d['warn'] === 1))
        echo '<div class="me-card bad sz-xl" role="alert">' . gn_ui('warnung') . ' <b>Kein Gerät bekommt gerade Server-Warnungen.</b> Dafür unten ein ntfy-Gerät hinzufügen (ein älteres ohne Warnungen neu anlegen).</div>';

    // Browser
    echo '<section class="me-card sz-m"><h3>' . gn_img('glocke-pers', 22) . ' Dieser Browser</h3>'
       . '<p>Meldungen direkt im Browser, ohne zusätzliche App.</p>'
       . '<p>Der Knopf schaltet die GhostPush-Meldungen (z. B. Postfach) für diesen Browser ein. Meldungen aus VRC Nexus schaltest du dort extra ein – beides geht im selben Browser.</p>'
       . '<p class="muted">Der Versand läuft über den Push-Dienst deines Browser-Herstellers: Google (Chrome), Microsoft (Edge), Mozilla (Firefox) oder Apple (Safari). Das sind US-Anbieter (CLOUD Act). Der Inhalt ist bis zum Browser verschlüsselt, der Anbieter sieht Zeitpunkt und Gerät. Erst dein Klick schaltet das ein.</p>'
       . '<p class="muted">iPhone und iPad: die Seite zuerst zum Home-Bildschirm hinzufügen und von dort öffnen.</p>'
       . $form('webadd', ' data-gp-web="' . e(webpush_public_key()) . '"') . '<input type="hidden" name="sub"><input type="hidden" name="ua">'
       . '<button type="button" class="btn btn-gold" data-gp-webon' . ($can && !$full ? '' : ' disabled') . '>Benachrichtigungen aktivieren</button></form>'
       . '<p class="muted" data-gp-webmsg role="status"></p></section>';

    // ntfy-App
    if ($conf) {
        echo '<section class="me-card sz-m"><h3>' . gn_img('plus', 22) . ' ntfy-App (Android)</h3><p class="muted">Eigener Meldedienst, ohne Google.</p><ol>'
           . '<li>Auf dem Android-Handy die offizielle ntfy-App installieren (am besten aus F-Droid).</li>'
           . '<li>Hier den Namen eintragen und „Gerät hinzufügen“ drücken.</li>'
           . '<li>In der App ein Thema abonnieren: „Anderen Server verwenden“ mit der Server-Adresse, dann Thema, Benutzername und Passwort.</li>'
           . '<li>Die Akku-Ausnahme erlauben, damit Meldungen sofort ankommen.</li></ol>'
           . $form('add') . '<div class="me-row"><label for="gp-name">Name des Geräts</label><input type="text" id="gp-name" name="name" maxlength="40" value="Handy"></div>'
           . '<button class="btn"' . ($can && !$full ? '' : ' disabled') . '>Gerät hinzufügen</button></form></section>';
    } elseif ($admin) {
        echo '<section class="me-card sz-m"><h3>' . gn_img('ghostpush', 22) . ' ntfy-App</h3><p>Auf diesem Server noch nicht eingerichtet.</p>'
           . '<p class="muted">Als root auf dem Server: <code data-no-i18n>ghostnode push install</code> (braucht den Namen <code data-no-i18n>push.&lt;deine Domain&gt;</code>). Danach hier ein Gerät hinzufügen.</p></section>';
    }

    // Geräte
    echo '<section class="me-card sz-m"><h3>' . gn_img('geraete', 22) . ' Meine Geräte</h3><p class="muted">Höchstens ' . $max . ' je Konto.</p>';
    if (!$dev && !$subs) echo '<p class="muted">Noch kein Gerät.</p>';
    foreach ($dev as $d) {
        echo '<div class="gp-dev"><span><b data-no-i18n>' . e($d['name']) . '</b> <small class="muted">ntfy-App</small><br><small class="muted">seit ' . e(date('d.m.Y', (int)$d['created'])) . ((int)$d['last_ok'] ? ' · zuletzt zugestellt ' . e(date('d.m.Y H:i', (int)$d['last_ok'])) : ' · noch nichts zugestellt') . ($admin && !(int)$d['warn'] ? ' · ohne Server-Warnungen (dafür neu hinzufügen)' : '') . '</small></span>'
           . $form('remove') . '<input type="hidden" name="id" value="' . (int)$d['id'] . '"><button class="btn btn-sm btn-danger" data-gp-confirm="Gerät entfernen? Der Zugang ist sofort weg."' . $off . '>Entfernen</button></form></div>';
    }
    foreach ($subs as $s) {
        $pr = gpush_provider((string)(webpush_endpoint($uid, (int)$s['id'])));
        echo '<div class="gp-dev"><span><b data-no-i18n>' . e($s['ua'] !== '' ? $s['ua'] : 'Browser') . '</b> <small class="muted">Browser · ' . e(implode(' + ', array_filter([(int)$s['gp'] ? 'GhostPush' : '', (int)$s['nexus'] ? 'VRC Nexus' : '']))) . ($pr !== '' ? ' · über ' . e($pr) . ' (US-Anbieter)' : '') . '</small><br><small class="muted">seit ' . e(date('d.m.Y', (int)$s['created'])) . ((int)$s['last_ok'] ? ' · zuletzt zugestellt ' . e(date('d.m.Y H:i', (int)$s['last_ok'])) : ' · noch nichts zugestellt') . '</small></span>'
           . $form('webdel') . '<input type="hidden" name="id" value="' . (int)$s['id'] . '"><button class="btn btn-sm btn-danger" data-gp-confirm="Browser abmelden?"' . $off . '>Abmelden</button></form></div>';
    }
    if ($dev || $subs) echo $form('test', ' style="margin-top:12px"') . '<button class="btn"' . $off . '>Testmeldung senden</button></form>';
    echo '</section>';

    // Meine Benachrichtigungen
    $p = gpush_prefs($uid);
    $box = fn(string $n, bool $on, string $l) => '<label class="check"><input type="checkbox" name="' . $n . '" value="1"' . ($on ? ' checked' : '') . '> ' . e($l) . '</label>';
    echo '<section class="me-card sz-m"><h3>' . gn_img('regler', 22) . ' Meine Benachrichtigungen</h3>' . $form('mprefs');
    foreach (GPUSH_MEMBER_CATS as $k => $l) echo $box('m_' . $k, $p['member'][$k], $l);
    echo '<p class="muted">Die Meldung sagt nur, dass es etwas Neues gibt – nie Absender, Betreff oder Inhalt.</p>'
       . $box('ch_web', $p['web'], 'Über den Browser') . $box('ch_app', $p['app'], 'Über die ntfy-App')
       . '<div class="me-row"><label for="gp-from">Ruhezeit von</label><input type="time" id="gp-from" name="quiet_from" value="' . e($p['quiet_from']) . '"></div>'
       . '<div class="me-row"><label for="gp-to">bis</label><input type="time" id="gp-to" name="quiet_to" value="' . e($p['quiet_to']) . '"></div>'
       . '<p class="muted">In der Ruhezeit wartet die Meldung bis danach (Zeit in Deutschland). Die Meldungen aus VRC Nexus stellst du dort ein.</p>'
       . '<button class="btn"' . $off . '>Speichern</button></form></section>';

    if ($admin) {
        echo '<section class="me-card sz-m"><h3>' . gn_img('regler', 22) . ' Server-Warnungen</h3>' . $form('prefs');
        foreach (GPUSH_CATS as $k => $l) echo $box('cat_' . $k, $p['cats'][$k], $l);
        echo '<p class="muted">Nur über die ntfy-App. Dringende Warnungen (Ausfall, fehlgeschlagenes Backup, volle Platte, falsche Codes bei der Anmeldung) kommen auch in der Ruhezeit. Alles andere wartet bis danach.</p>'
           . '<button class="btn"' . $off . '>Speichern</button></form></section>';

        echo '<section class="me-card sz-s"><h3>' . gn_img('statistik', 22) . ' Heute</h3>';
        $st = site_db()->prepare('SELECT gesendet, fehler, gedrosselt FROM gp_daily WHERE day = ?');
        $st->execute([date('Y-m-d')]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['gesendet' => 0, 'fehler' => 0, 'gedrosselt' => 0];
        echo '<p>' . (int)$r['gesendet'] . ' zugestellt<br>' . (int)$r['fehler'] . ' aufgegeben<br>' . (int)$r['gedrosselt'] . ' gebremst</p>'
           . '<p class="muted">Meldungen sind neutral formuliert – keine Inhalte, keine Namen, keine Geheimnisse.</p></section>';
    }
    echo '</div>';
}
