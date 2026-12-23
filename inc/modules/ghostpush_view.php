<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPush in „Mein Bereich“ (nur Besitzerin/RootAdmin, inc/modules/ghostpush.php): Gerät hinzufügen (QR + einmal gezeigte Zugangsdaten
 * für die ntfy-App), Geräte, Testmeldung, Kategorien, Ruhezeit. Änderungen nur mit Zwei-Faktor-Anmeldung. Keine Inline-Skripte.
 */
require_once __DIR__ . '/ghostpush.php';

/** Aktion aus me.php (POST, CSRF dort geprüft) → ['msg' => …, 'neu' => Zugangsdaten|null]. Fremde Geräte-Nummern sind wirkungslos. */
function gpush_me_action(array $me, array $in): array {
    if (!gpush_may($me)) throw new RuntimeException('Keine Berechtigung.');
    require_once __DIR__ . '/../core/twofa.php';
    if (!twofa_session_2fa($me)) throw new RuntimeException('Bitte melde dich mit Zwei-Faktor an, um GhostPush zu ändern.');
    $uid = (int)$me['id'];
    switch ((string)($in['do'] ?? '')) {
        case 'add':
            return ['msg' => 'Gerät angelegt. Die Zugangsdaten stehen unten – nur jetzt.', 'neu' => gpush_device_add($uid, (string)($in['name'] ?? ''))];
        case 'remove':
            return ['msg' => gpush_device_remove($uid, (int)($in['id'] ?? 0)) ? 'Gerät entfernt – der Zugang ist sofort weg.' : 'Dieses Gerät gibt es nicht.', 'neu' => null];
        case 'test':
            $n = gpush_melden('test', '', $uid);
            $s = $n ? gpush_flush(20) : 0;
            return ['msg' => $n === 0 ? 'Keine Testmeldung: noch kein Gerät oder gerade eben schon getestet.' : ($s ? 'Testmeldung verschickt.' : 'Testmeldung liegt in der Warteschlange – der Dienst antwortet gerade nicht.'), 'neu' => null];
        case 'prefs':
            gpush_prefs_save($uid, $in);
            return ['msg' => 'Gespeichert.', 'neu' => null];
    }
    throw new RuntimeException('Unbekannte Aktion.');
}

function gpush_me_view(array $me, ?array $neu): void {
    if (!gpush_may($me)) return;
    $uid = (int)$me['id'];
    $conf = gpush_conf();
    echo '<style>.gp-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;align-items:start}.gp-grid>.me-card{margin:0;min-width:0}#gp-neu{position:relative;z-index:2}'
       . '@media(max-width:700px){.gp-grid{grid-template-columns:minmax(0,1fr)}}.gp-grid dt{color:var(--text-muted);font-size:.85rem;margin-top:8px}.gp-grid dd{margin:0;display:flex;gap:8px;align-items:center;flex-wrap:wrap}'
       . '.gp-grid dd code{overflow-wrap:anywhere;min-width:0}.gp-grid .btn{min-height:44px}.gp-grid label.check{display:flex;gap:8px;align-items:center;min-height:44px}'
       . '.gp-grid input[type=time],.gp-grid input[type=text]{min-height:44px;box-sizing:border-box}.gp-grid canvas{background:#fff;padding:12px;width:100%;max-width:220px;height:auto}'
       . '.gp-grid ol{margin:6px 0;padding-left:20px}.gp-grid li{margin:4px 0}.gp-dev{display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center;justify-content:space-between;border-bottom:1px solid var(--border-color);padding:6px 0}</style>';
    if (!$conf) {
        echo '<div class="me-card"><h3>' . gn_img('ghostpush', 22) . ' GhostPush</h3><p>Auf diesem Server noch nicht eingerichtet.</p>'
           . '<p class="muted">Als root auf dem Server: <code data-no-i18n>ghostnode push install</code> (braucht den Namen <code data-no-i18n>push.&lt;deine Domain&gt;</code>). Danach hier ein Gerät hinzufügen.</p></div>';
        return;
    }
    require_once __DIR__ . '/../core/twofa.php';
    $can = twofa_session_2fa($me);
    $form = fn(string $do) => '<form method="POST"><input type="hidden" name="tab" value="push"><input type="hidden" name="action" value="ghostpush"><input type="hidden" name="do" value="' . $do . '">';
    if (!$can) echo '<div class="me-card bad">' . gn_ui('warnung') . ' Änderungen gehen nur mit einer Anmeldung mit Zwei-Faktor (<a href="admin.php?tab=account">Mein Konto</a>).</div>';
    echo '<div class="grid2 gp-grid">';
    if ($neu) {
        echo '<section class="me-card sz-xl" id="gp-neu" aria-labelledby="gp-neu-h"><h3 id="gp-neu-h">' . gn_img('ghostpush', 22) . ' Neues Gerät „<span data-no-i18n>' . e($neu['name']) . '</span>“</h3>'
           . '<p><b>Diese Angaben zeigen wir nur jetzt.</b> Danach lässt sich das Passwort nicht mehr anzeigen – dann einfach das Gerät entfernen und neu anlegen.</p>'
           . '<canvas data-qr="' . e($neu['link']) . '" role="img" aria-label="QR-Code mit Server und Thema für die ntfy-App"></canvas>'
           . '<p class="muted">Der QR-Code enthält nur Server und Thema, nicht das Passwort.</p><dl>';
        foreach (['Server' => $neu['server'], 'Thema' => $neu['topic'], 'Benutzername' => $neu['user'], 'Passwort' => $neu['pass']] as $l => $v)
            echo '<dt>' . $l . '</dt><dd><code data-no-i18n>' . e($v) . '</code><button type="button" class="btn btn-sm" data-gp-copy="' . e($v) . '" aria-label="' . $l . ' kopieren">Kopieren</button></dd>';
        echo '</dl></section>';
    }
    echo '<section class="me-card sz-l"><h3>' . gn_img('plus', 22) . ' Gerät hinzufügen</h3><ol>'
       . '<li>Auf dem Android-Handy die offizielle ntfy-App installieren (am besten aus F-Droid).</li>'
       . '<li>Hier den Namen eintragen und „Gerät hinzufügen“ drücken.</li>'
       . '<li>In der App ein Thema abonnieren: „Anderen Server verwenden“ mit der Server-Adresse, dann Thema, Benutzername und Passwort.</li>'
       . '<li>Die Akku-Ausnahme erlauben, damit Meldungen sofort ankommen.</li></ol>'
       . $form('add') . '<div class="me-row"><label for="gp-name">Name des Geräts</label><input type="text" id="gp-name" name="name" maxlength="40" value="Handy"></div>'
       . '<button class="btn btn-gold"' . ($can ? '' : ' disabled') . '>Gerät hinzufügen</button></form></section>';

    $dev = gpush_devices($uid);
    echo '<section class="me-card sz-m"><h3>' . gn_img('geraete', 22) . ' Meine Geräte</h3>';
    if (!$dev) echo '<p class="muted">Noch kein Gerät.</p>';
    foreach ($dev as $d) {
        echo '<div class="gp-dev"><span><b data-no-i18n>' . e($d['name']) . '</b><br><small class="muted">seit ' . e(date('d.m.Y', (int)$d['created'])) . ((int)$d['last_ok'] ? ' · zuletzt zugestellt ' . e(date('d.m.Y H:i', (int)$d['last_ok'])) : ' · noch nichts zugestellt') . '</small></span>'
           . $form('remove') . '<input type="hidden" name="id" value="' . (int)$d['id'] . '"><button class="btn btn-sm btn-danger" data-gp-confirm="Gerät entfernen? Der Zugang ist sofort weg."' . ($can ? '' : ' disabled') . '>Entfernen</button></form></div>';
    }
    if ($dev) echo $form('test') . '<button class="btn"' . ($can ? '' : ' disabled') . '>Testmeldung senden</button></form>';
    echo '</section>';

    $p = gpush_prefs($uid);
    echo '<section class="me-card sz-m"><h3>' . gn_img('regler', 22) . ' Was gemeldet wird</h3>' . $form('prefs');
    foreach (GPUSH_CATS as $k => $l) echo '<label class="check"><input type="checkbox" name="cat_' . $k . '" value="1"' . ($p['cats'][$k] ? ' checked' : '') . '> ' . e($l) . '</label>';
    echo '<div class="me-row"><label for="gp-from">Ruhezeit von</label><input type="time" id="gp-from" name="quiet_from" value="' . e($p['quiet_from']) . '"></div>'
       . '<div class="me-row"><label for="gp-to">bis</label><input type="time" id="gp-to" name="quiet_to" value="' . e($p['quiet_to']) . '"></div>'
       . '<p class="muted">Dringende Warnungen (Ausfall, fehlgeschlagenes Backup, volle Platte, falsche Codes bei der Anmeldung) kommen auch in der Ruhezeit. Alles andere wartet bis danach.</p>'
       . '<button class="btn"' . ($can ? '' : ' disabled') . '>Speichern</button></form></section>';

    echo '<section class="me-card sz-s"><h3>' . gn_img('statistik', 22) . ' Heute</h3>';
    $st = site_db()->prepare('SELECT gesendet, fehler, gedrosselt FROM gp_daily WHERE day = ?');
    $st->execute([date('Y-m-d')]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['gesendet' => 0, 'fehler' => 0, 'gedrosselt' => 0];
    echo '<p>' . (int)$r['gesendet'] . ' zugestellt<br>' . (int)$r['fehler'] . ' aufgegeben<br>' . (int)$r['gedrosselt'] . ' gebremst</p>'
       . '<p class="muted">Meldungen sind neutral formuliert – keine Inhalte, keine Namen, keine Geheimnisse.</p></section></div>';
}
