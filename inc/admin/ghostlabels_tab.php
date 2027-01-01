<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – „GhostLabels“ (inc/modules/ghostlabels.php): Stand und Pause, Vergaben (immer als Einladung), Entziehen, Sperren,
 * Protokoll und – nur die echte Besitzerin – eigene Abzeichen. Alles nur mit Zwei-Faktor-Anmeldung, nie in „Ansicht als Rolle“.
 */
require_once __DIR__ . '/../modules/ghostlabels.php';

const LBL_ADMIN_TABS = ['ghostlabels' => ['🏷', 'GhostLabels', ['labels.manage', 'labels.flausch']]];
const LBL_ADMIN_ACTIONS = ['lbl_pause', 'lbl_invite', 'lbl_revoke', 'lbl_revoke_all', 'lbl_block', 'lbl_unblock', 'lbl_def_new', 'lbl_def_save', 'lbl_def_reset'];

function admin_lbl_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    if (empty($me['id']) || !empty($me['preview'])) throw new LblError('Nicht während „Ansicht als Rolle“.');
    if (!twofa_session_2fa($me)) throw new LblError('GhostLabels verwalten geht nur mit einer Anmeldung mit Zwei-Faktor.');
    $str = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    switch ($act) {
        case 'lbl_pause': return lbl_pause_set($me, $str('on') === '1');
        case 'lbl_invite': return lbl_invite($me, $str('who'), $str('val'));
        case 'lbl_revoke': return lbl_revoke($me, $str('did'), $str('val'));
        case 'lbl_revoke_all':
            if ($str('sure') !== '1') throw new LblError('Bitte zuerst das Häkchen zur Bestätigung setzen.');
            return lbl_revoke_all($me, $str('val')) . ' Abzeichen zurückgezogen.';
        case 'lbl_block': return lbl_block($me, $str('who'), $str('reason'), $str('remove') === '1');
        case 'lbl_unblock': return lbl_unblock($me, $str('did'));
        case 'lbl_def_new': return lbl_def_save($me, $in, true);
        case 'lbl_def_reset': return lbl_def_reset($me, $str('val'));
        case 'lbl_def_save':
            $msg = lbl_def_save($me, $in, false);
            if ($str('remove') === '1' && $str('zustand') === 'stillgelegt') $msg .= ' ' . lbl_revoke_all($me, trim($str('val'))) . ' Abzeichen zurückgezogen.';
            return $msg;
    }
    throw new LblError('Unbekannte Aktion.');
}

function admin_lbl_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $me = current_user() ?? [];
    $owner = lbl_is_owner($me); $manage = lbl_may_manage($me);
    $conf = lbl_conf(); $defs = lbl_defs();
    $form = fn(string $act) => '<form method="POST" action="admin.php?tab=ghostlabels" class="lba-f"><input type="hidden" name="tab" value="ghostlabels"><input type="hidden" name="action" value="' . $act . '">';
    $profile = fn(string $did) => '<a href="https://bsky.app/profile/' . $h($did) . '" rel="noopener noreferrer" target="_blank" data-no-i18n>' . $h($did) . '</a>';
    $name = fn(string $val) => '<span data-no-i18n>' . $h($defs[$val]['name_de'] ?? $val) . '</span>';
    $grant = array_filter($defs, fn($d) => $d['art'] === 'vergabe' && $d['zustand'] === 'aktiv' && lbl_may_grant($me, $d['val']));
    echo '<style>.lba-f{margin:0 0 8px;display:flex;flex-wrap:wrap;gap:8px;align-items:center}.lba-f label{display:block;min-width:0}.lba-f input[type=text]{min-height:32px;max-width:100%}.lba-f textarea{width:100%}'
        . '.lba-row{padding:10px 0;border-bottom:1px solid var(--border-color);overflow-wrap:anywhere}.lba-row p{margin:0 0 6px}.lba-wide{width:100%}.lba-wide input[type=text]{width:100%;box-sizing:border-box}'
        . '@media (pointer:coarse){.lba-f .btn,.lba-f input[type=text],.lba-f select{min-height:44px}}</style><div class="grid">';

    // Stand
    $last = (int)setting('lbl_last_sync', '0'); $paused = setting('lbl_pause', '0') === '1';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Stand</span></div>';
    if (!$conf) echo '<p>Noch nicht eingerichtet – auf dem Server: <code>ghostnode labels install</code></p>';
    else echo '<p>Labeler: <span data-no-i18n>@' . $h($conf['host']) . '</span></p><p>Letzter Abgleich: ' . ($last ? '<span data-no-i18n>' . date('d.m.Y H:i', $last) . '</span>' : 'noch keiner') . '</p>'
        . '<p>Neue und geänderte Abzeichen veröffentlicht der Server selbsttätig (alle 5 Minuten). Falls nicht: <code>ghostnode labels werte</code></p>';
    $c = site_db()->query("SELECT state, COUNT(*) AS n FROM lbl_badge GROUP BY state")->fetchAll(PDO::FETCH_KEY_PAIR);
    echo '<p>Angezeigt: ' . (int)($c['on'] ?? 0) . ' · Eingeladen: ' . (int)($c['invited'] ?? 0) . ($paused ? ' · <b>Pause ist an</b>' : '') . '</p>';
    if ($manage) echo $form('lbl_pause') . '<input type="hidden" name="on" value="' . ($paused ? '0' : '1') . '"><button class="btn">' . ($paused ? 'Pause beenden' : 'Pause einschalten') . '</button></form>';
    echo '</div>';

    // Vergeben
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Abzeichen vergeben</span></div>';
    if (!$grant) echo '<p>Für dich gibt es gerade kein Vergabe-Abzeichen.</p>';
    else {
        echo $form('lbl_invite') . '<label>Handle oder Kennung (DID)<br><input type="text" name="who" required maxlength="253" placeholder="name.bsky.social" data-no-i18n></label><label>Abzeichen<br><select name="val">';
        foreach ($grant as $val => $d) echo '<option value="' . $h($val) . '" data-no-i18n>' . $h($d['name_de']) . '</option>';
        echo '</select></label><button class="btn">Einladen</button></form><p>Die Person muss zustimmen. Ohne Antwort verfällt die Einladung nach 30 Tagen.</p>';
    }
    echo '</div>';

    // Vergaben
    $rows = lbl_all("SELECT did, val, state, source, changed_at, invite_expires FROM lbl_badge WHERE state <> 'off' ORDER BY (source = 'grant') DESC, changed_at DESC LIMIT 200");
    $rows = array_values(array_filter($rows, fn($r) => $manage || lbl_may_grant($me, (string)$r['val'])));
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Abzeichen und Einladungen</span></div>';
    if (!$rows) echo '<p>Noch keine.</p>';
    foreach ($rows as $r) echo '<div class="lba-row"><p>' . $name((string)$r['val']) . ' · ' . $profile((string)$r['did']) . ' · ' . ($r['state'] === 'on' ? 'angezeigt' : 'eingeladen') . ' · <span data-no-i18n>' . date('d.m.Y', (int)$r['changed_at']) . '</span></p>'
        . $form('lbl_revoke') . '<input type="hidden" name="did" value="' . $h($r['did']) . '"><input type="hidden" name="val" value="' . $h($r['val']) . '"><button class="btn btn-sm">' . ($r['state'] === 'on' ? 'Entziehen' : 'Zurücknehmen') . '</button></form></div>';
    echo '</div>';

    if ($manage) {
        echo '<div class="panel sz-m"><div class="panel-title"><span>// Sperren (keine neuen Abzeichen)</span></div>'
            . $form('lbl_block') . '<label>Handle oder Kennung (DID)<br><input type="text" name="who" required maxlength="253" data-no-i18n></label><label>Grund<br><input type="text" name="reason" maxlength="200"></label>'
            . '<label><input type="checkbox" name="remove" value="1" checked> Vorhandene Abzeichen entziehen</label><button class="btn">Sperren</button></form>';
        foreach (lbl_all('SELECT did, reason, at FROM lbl_block ORDER BY at DESC LIMIT 100') as $b)
            echo '<div class="lba-row"><p>' . $profile((string)$b['did']) . ' · <span data-no-i18n>' . date('d.m.Y', (int)$b['at']) . ' ' . $h($b['reason']) . '</span></p>'
                . $form('lbl_unblock') . '<input type="hidden" name="did" value="' . $h($b['did']) . '"><button class="btn btn-sm">Sperre aufheben</button></form></div>';
        echo '</div>';
    }
    if ($manage || $owner) {
        echo '<div class="panel sz-m"><div class="panel-title"><span>// Ein Abzeichen ganz zurückziehen</span></div>' . $form('lbl_revoke_all') . '<label>Abzeichen<br><select name="val">';
        foreach ($defs as $val => $d) echo '<option value="' . $h($val) . '" data-no-i18n>' . $h($d['name_de']) . '</option>';
        echo '</select></label><label><input type="checkbox" name="sure" value="1" required> Ja, bei allen Konten</label><button class="btn btn-danger">Zurückziehen</button></form></div>';
    }

    // feste und eigene Abzeichen bearbeiten – nur die echte Besitzerin
    if ($owner) {
        $fields = function (array $d) use ($h): string {
            $o = '';
            foreach (['name_de' => ['Name (Deutsch)', 64], 'name_en' => ['Name (Englisch)', 64], 'text_de' => ['Beschreibung (Deutsch)', 300], 'text_en' => ['Beschreibung (Englisch)', 300]] as $k => [$l, $max])
                $o .= '<label class="lba-wide">' . $l . '<br><input type="text" name="' . $k . '" required maxlength="' . $max . '" value="' . $h($d[$k] ?? '') . '" data-no-i18n></label>';
            return $o;
        };
        $edit = function (array $d, bool $base) use ($h, $form, $fields): string {
            $state = fn(string $z) => '<option value="' . $z . '"' . ($d['zustand'] === $z ? ' selected' : '') . '>' . $z . '</option>';
            return '<div class="lba-row"><p><b data-no-i18n>' . $h($d['name_de']) . '</b> · <code data-no-i18n>' . $h($d['val']) . '</code> · ' . ($d['art'] === 'selbst' ? 'selbst wählbar' : 'wird vergeben') . ($d['zustand'] === 'stillgelegt' ? ' · stillgelegt' : '') . ($base && $d['eigen'] ? ' · geändert' : '') . '</p>'
                . '<details><summary>Bearbeiten</summary><p>Eine neue Bedeutung braucht ein neues Abzeichen – Name und Beschreibung nur berichtigen.</p>' . $form('lbl_def_save') . '<input type="hidden" name="val" value="' . $h($d['val']) . '">' . $fields($d)
                . '<label>Zustand<br><select name="zustand">' . $state('aktiv') . $state('stillgelegt') . '</select></label>'
                . '<label><input type="checkbox" name="remove" value="1"> Beim Stilllegen auch bestehende Abzeichen entfernen</label><button class="btn">Speichern</button></form>'
                . ($base && $d['eigen'] ? $form('lbl_def_reset') . '<input type="hidden" name="val" value="' . $h($d['val']) . '"><button class="btn btn-sm">Ursprünglichen Text wiederherstellen</button></form>' : '') . '</details></div>';
        };
        echo '<div class="panel sz-l"><div class="panel-title"><span>// Feste Abzeichen (' . count(LBL_BASE) . ')</span></div><p>Kürzel und Art bleiben, Name, Beschreibung und Zustand kannst du ändern.</p>';
        foreach (array_intersect_key($defs, LBL_BASE) as $d) echo $edit($d, true);
        $custom = lbl_own();
        echo '</div><div class="panel sz-l"><div class="panel-title"><span>// Eigene Abzeichen (' . count($custom) . '/' . LBL_MAX_CUSTOM . ')</span></div>';
        if (!$custom) echo '<p>Noch keine eigenen Abzeichen.</p>';
        foreach ($custom as $d) echo $edit($d, false);
        echo '</div><div class="panel sz-s"><div class="panel-title"><span>// Neues Abzeichen</span></div>' . $form('lbl_def_new')
            . '<label class="lba-wide">Kürzel (a–z und „-“, bleibt für immer)<br><input type="text" name="val" required minlength="3" maxlength="32" pattern="[a-z][a-z\-]{1,30}[a-z]" data-no-i18n></label>'
            . '<label>Art (bleibt)<br><select name="art"><option value="selbst">selbst wählbar</option><option value="vergabe">wird vergeben</option></select></label>' . $fields([])
            . '<p>Keine 18+-Abzeichen. Die Darstellung bei Bluesky ist immer nur ein Hinweis.</p><button class="btn">Anlegen</button></form></div>';
    }

    if ($manage) {
        echo '<div class="panel sz-xl"><div class="panel-title"><span>// Protokoll (letzte 50)</span></div>';
        $log = lbl_all('SELECT at, actor, did, val, action FROM lbl_log ORDER BY id DESC LIMIT 50');
        if (!$log) echo '<p>Noch keine Einträge im Protokoll.</p>';
        foreach ($log as $l) echo '<div class="lba-row" data-no-i18n>' . $h(implode(' · ', array_filter([date('d.m.Y H:i', (int)$l['at']), $l['action'], $l['val'], lbl_kurz((string)$l['did']), $l['actor'] === 'self' ? 'selbst' : $l['actor']], 'strlen'))) . '</div>';
        echo '</div>';
    }
    echo '</div>';
}
