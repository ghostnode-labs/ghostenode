<?php
/**
 * Admin-Zentrale – Bereich „🔑 Lizenzen & Tags“ (Recht licenses.manage, Administratoren haben es immer):
 * alle NXK1-Schlüssel (aus der App gemeldet + auf der Webseite ausgestellt) suchen/filtern, ausstellen, verlängern,
 * Tags ändern (je Schlüssel oder je VRChat-Person), sperren/entsperren, Notizen, Protokoll, CSV-Export.
 * Logik: inc/modules/nexuslic.php. Unterschrieben wird mit dem Server-Schlüssel (nie Moderator, nie das Besitzer-Konto).
 * Tags sind nur Abzeichen – Rechte kommen allein aus Rollen, und kein Schlüssel ersetzt Verified 18+.
 */
require_once __DIR__ . '/../modules/nexuslic.php';

const LIC_ADMIN_TABS = ['nx_lic' => ['🔑', 'Lizenzen & Tags', 'licenses.manage']];
const LIC_ADMIN_ACTIONS = ['lic_issue', 'lic_extend', 'lic_tags', 'lic_user_tags', 'lic_revoke', 'lic_note'];

function lic_actor(): string { return 'web:' . user_label(); }
/** Tags aus dem Formular (Checkboxen tags[]) */
function lic_in_tags(array $in): array { return array_map('strval', is_array($in['tags'] ?? null) ? $in['tags'] : []); }

/** POST-Aktionen „lic_…“ → Meldung (Fehler als InvalidArgumentException wie in admin.php) */
function admin_lic_post(string $act, array $in): string {
    nl_schema();
    $actor = lic_actor();
    try {
        switch ($act) {
            case 'lic_issue': {
                $r = nl_issue((string)($in['uid'] ?? ''), lic_in_tags($in), (int)($in['days'] ?? 0), (string)($in['name'] ?? ''), (string)($in['note'] ?? ''), $actor);
                $_SESSION['lic_new'] = ['id' => $r['id'], 'token' => $r['token']];
                audit('Nexus-Lizenz ausgestellt', $r['id'] . ' · ' . implode(', ', lic_in_tags($in)), 'security');
                return 'Schlüssel ' . $r['id'] . ' ausgestellt – wird automatisch über das Nexus-Konto der Person zugestellt.';
            }
            case 'lic_user_tags': {
                $r = nl_user_tags((string)($in['uid'] ?? ''), lic_in_tags($in), (int)($in['days'] ?? 0), (string)($in['name'] ?? ''), (string)($in['note'] ?? ''), $actor);
                $_SESSION['lic_new'] = ['id' => $r['id'], 'token' => $r['token']];
                audit('Nexus-Tags je Person gesetzt', $r['id'] . ' · ' . implode(', ', lic_in_tags($in)), 'security');
                return $r['changed'] ? 'Tags geändert – neuer Schlüssel ' . $r['id'] . ', der alte ist gesperrt.' : 'Noch kein gültiger Schlüssel – neuer Schlüssel ' . $r['id'] . ' ausgestellt.';
            }
            case 'lic_tags': {
                $r = nl_set_tags((string)($in['id'] ?? ''), lic_in_tags($in), $actor);
                $_SESSION['lic_new'] = ['id' => $r['id'], 'token' => $r['token']];
                audit('Nexus-Tags geändert', (string)($in['id'] ?? '') . ' → ' . $r['id'], 'security');
                return 'Tags geändert – neuer Schlüssel ' . $r['id'] . ', der alte ist gesperrt.';
            }
            case 'lic_extend': {
                $r = nl_extend((string)($in['id'] ?? ''), (int)($in['days'] ?? 0), $actor);
                audit('Nexus-Lizenz verlängert', $r['id'] . ' · ' . ($r['exp'] ? date('d.m.Y', $r['exp']) : 'unbegrenzt'), 'security');
                return 'Verlängert ' . ($r['exp'] ? 'bis ' . date('d.m.Y', $r['exp']) : '(unbegrenzt)') . ' – der neue Schlüssel wird automatisch zugestellt.';
            }
            case 'lic_revoke': {
                $on = ($in['on'] ?? '1') !== '0';
                nl_admin_revoke((string)($in['id'] ?? ''), $on, $actor);
                nw_log($actor, $on ? 'Admin: Schlüssel gesperrt' : 'Admin: Schlüssel entsperrt', (string)($in['id'] ?? ''));
                audit($on ? 'Nexus-Lizenz gesperrt' : 'Nexus-Lizenz entsperrt', (string)($in['id'] ?? ''), 'security');
                return $on ? 'Schlüssel gesperrt – sofort für Warnliste & Community, alle Geräte entzogen, in allen Apps beim nächsten Abgleich (spätestens 6 h).' : 'Schlüssel entsperrt – durch die Sperre entzogene Geräte sind wieder zugelassen.';
            }
            case 'lic_note': {
                nl_set_note((string)($in['id'] ?? ''), (string)($in['name'] ?? ''), (string)($in['note'] ?? ''), $actor);
                audit('Nexus-Lizenz: Notiz geändert', (string)($in['id'] ?? ''));
                return 'Gespeichert.';
            }
        }
    } catch (NwError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function lic_form(string $action, array $hidden = [], string $attr = ''): string {
    $h = '<form method="POST"' . $attr . '><input type="hidden" name="tab" value="nx_lic"><input type="hidden" name="action" value="' . e($action) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return $h;
}
function lic_badge(string $t): string {
    if ($t === 'owner') { $m = NL_OWNER_TAG; } elseif (isset(NL_TAGS[$t])) { $m = NL_TAGS[$t]; } else { return '<span class="lic-tag">' . e($t) . '</span>'; }
    return '<span class="lic-tag" style="--tc:' . e($m[2]) . '" title="' . (in_array($t, NL_ROLES, true) ? 'Rolle' : 'Optisches Tag – keine Rechte') . '">' . e($m[1]) . '</span>';
}
function lic_status_chip(string $st): string {
    $m = NL_STATUS[$st] ?? ['?', $st];
    return '<span class="lic-st lic-st-' . e($st) . '">' . e($m[1]) . '</span>';
}
/** Checkboxen für Tags (Moderator nie – den stellt nur die Besitzerin in der App aus) */
function lic_tag_checks(string $name, array $checked = []): string {
    $h = '';
    foreach (['Rollen' => array_values(array_diff(NL_ROLES, NL_WEB_DENY)), 'Optische Tags (ohne Rechte)' => array_values(array_diff(array_keys(NL_TAGS), NL_ROLES))] as $grp => $keys) {
        $h .= '<fieldset class="lic-checks"><legend>' . e($grp) . '</legend>';
        foreach ($keys as $k) $h .= '<label class="lic-check" style="--tc:' . e(NL_TAGS[$k][2]) . '"><input type="checkbox" name="' . e($name) . '[]" value="' . e($k) . '"' . (in_array($k, $checked, true) ? ' checked' : '') . '> ' . e(NL_TAGS[$k][0] . ' ' . NL_TAGS[$k][1]) . '</label>';
        $h .= '</fieldset>';
    }
    return $h;
}
function lic_days_select(string $name = 'days', string $sel = '365', bool $extend = false): string {
    $opts = $extend ? ['30' => '+30 Tage', '90' => '+90 Tage', '365' => '+1 Jahr', '0' => 'unbegrenzt'] : ['30' => '30 Tage', '90' => '90 Tage', '365' => '1 Jahr', '0' => 'unbegrenzt'];
    $h = '<select name="' . e($name) . '">';
    foreach ($opts as $v => $l) $h .= '<option value="' . $v . '"' . ($v === $sel ? ' selected' : '') . '>' . e($l) . '</option>';
    return $h . '</select>';
}

/** CSV-Export (GET admin.php?tab=nx_lic&export=csv) – aus admin.php aufgerufen, Recht ist dort schon geprüft */
function admin_lic_export(): void {
    $rows = nl_admin_list($_GET);
    audit('Nexus-Lizenzen exportiert', count($rows) . ' Schlüssel');
    nl_log(lic_actor(), 'CSV-Export', '', '', count($rows) . ' Schlüssel');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="nexus-lizenzen_' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo nl_csv($rows);
}

function admin_lic_view(): void {
    nl_schema();
    $f = ['q' => mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80), 'status' => (string)($_GET['status'] ?? ''), 'tag' => (string)($_GET['tag'] ?? ''), 'src' => (string)($_GET['src'] ?? '')];
    if (!isset(NL_STATUS[$f['status']])) $f['status'] = '';
    if (!isset(NL_TAGS[$f['tag']])) $f['tag'] = '';
    if (!in_array($f['src'], ['app', 'web'], true)) $f['src'] = '';
    $all = nl_admin_list();
    $rows = array_filter($f) ? nl_admin_list($f) : $all;
    $cnt = array_count_values(array_column($all, 'status'));
    $sign = nl_can_sign();
    $pub = nw_server_pub();
    $new = $_SESSION['lic_new'] ?? null; unset($_SESSION['lic_new']);
    // 9.9: aktive Geräte je Schlüssel (Sperren entzieht sie, Liste/Entfernen im Konto der Person und in der App)
    $devCount = [];
    foreach (nl_db()->query('SELECT kid, COUNT(*) AS n FROM lic_devices WHERE removed = 0 GROUP BY kid')->fetchAll(PDO::FETCH_ASSOC) as $dc) $devCount[(string)$dc['kid']] = (int)$dc['n'];

    echo '<div class="kpis lic-kpis"><div class="kpi"><span class="k">Schlüssel</span><span class="v">' . count($all) . '</span></div>'
        . '<div class="kpi"><span class="k">Gültig</span><span class="v">' . (int)($cnt['valid'] ?? 0) . '</span></div>'
        . '<div class="kpi"><span class="k">Laufen in 14 Tagen ab</span><span class="v"' . (($cnt['expiring'] ?? 0) ? ' style="color:var(--accent-gold)"' : '') . '>' . (int)($cnt['expiring'] ?? 0) . '</span></div>'
        . '<div class="kpi"><span class="k">Gesperrt · abgelaufen</span><span class="v">' . (int)($cnt['revoked'] ?? 0) . ' · ' . (int)($cnt['expired'] ?? 0) . '</span></div></div>';

    if ($new) echo '<div class="flash ok lic-new"><b>Neuer Schlüssel ' . e($new['id']) . '</b> – nur für diese Person, an ihre VRChat-ID gebunden. Er wird automatisch über ihr Nexus-Konto zugestellt; ohne Nexus-Konto bitte selbst weitergeben:'
        . '<div class="lic-tok"><code id="licNewTok">' . e($new['token']) . '</code><button type="button" class="btn btn-sm" data-copy-text="' . e($new['token']) . '">⧉ Kopieren</button></div></div>';

    echo '<div class="grid lic-grid">';
    // ---------- Server-Schlüssel ----------
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('sicherheit', 22) . ' Server-Schlüssel</span></div>';
    if (!$sign) {
        echo '<p class="flash warn lic-hint">⚠ <b>Kein Server-Schlüssel eingerichtet – Ausstellen, Verlängern und Tags ändern sind aus.</b> Liste, Sperren und Notizen funktionieren weiter.</p>'
            . '<p class="muted small">Eigener Server: <code>ghostnode update</code> legt den Schlüssel automatisch in <code>/etc/ghostnode/nexus-lic.key</code> an (nur für root und den Webseiten-Dienst lesbar). '
            . 'Plesk/anderes Hosting: Umgebungsvariable <code>GN_NEXUS_LIC_KEY</code> mit 32 zufälligen Bytes (base64) setzen – nie ins Git, nie in die Datenbank.</p>';
    } else {
        $cs = nl_cert_status();
        $chip = $cs['state'] === 'ok' ? '<span class="lic-st lic-st-valid">von der Besitzerin bestätigt bis ' . e(date('d.m.Y', $cs['exp'])) . '</span>'
            : (nl_server_pinned() ? '<span class="lic-st lic-st-valid">in der App angeheftet</span>'
            : '<span class="lic-st lic-st-expiring">' . gn_ui('warnung') . ' ' . e($cs['state'] === 'other' ? 'Zertifikat gilt für einen anderen Schlüssel' : ($cs['state'] === 'none' ? 'noch nicht bestätigt' : $cs['reason'])) . '</span>');
        echo '<p class="small">' . $chip . '</p><p class="small">Öffentlicher Schlüssel (darf jeder sehen), Fingerabdruck <code>' . e(nl_fingerprint($pub)) . '</code>:</p>'
            . '<div class="lic-tok"><code id="licPub">' . e($pub) . '</code><button type="button" class="btn btn-sm" data-copy-text="' . e($pub) . '" aria-label="Öffentlichen Schlüssel kopieren">⧉</button></div>'
            . '<p class="muted small">Apps nehmen Schlüssel von der Webseite an, sobald die Besitzerin diesen Schlüssel in ihrer App bestätigt hat (Admin → „Server-Schlüssel bestätigen“, Fingerabdruck vergleichen). '
            . 'Das Zertifikat ist mit dem Besitzer-Schlüssel unterschrieben, gilt 2 Jahre und wird von jeder App selbst geprüft. Zusätzlich möglich: fest in der App angeheftet (<code>SERVER_TRUSTED</code>). '
            . 'Schlüsselwechsel: neuen Server-Schlüssel erzeugen → Besitzerin bestätigt ihn in der App (ersetzt das alte Zertifikat) → alte Schlüssel neu ausstellen. Zurückziehen in der App: Apps vertrauen dem Webseiten-Schlüssel nach dem nächsten Abgleich (≤ 6 h) nicht mehr.</p>';
    }
    echo '<p class="muted small">Der Server-Schlüssel stellt nie „Moderator“ und nie Schlüssel für das Besitzer-Konto aus. Tags sind Abzeichen ohne Rechte; 18+ gibt es nur über Verified 18+.</p></div>';

    // ---------- Ausstellen ----------
    $dis = $sign ? '' : ' disabled';
    echo lic_form('lic_issue', [], ' class="panel sz-m lic-form"') . '<div class="panel-title"><span>// ＋ Schlüssel ausstellen</span></div>'
        . '<fieldset' . $dis . ' class="lic-fs"><label class="field">VRChat-User-ID oder Profil-Link *</label><input type="text" name="uid" required maxlength="200" placeholder="usr_…" value="' . e(preg_match(NW_UID, $f['q']) ? $f['q'] : '') . '">'
        . '<div class="f2"><div><label class="field">Name</label><input type="text" name="name" maxlength="60"></div><div><label class="field">Laufzeit</label>' . lic_days_select() . '</div></div>'
        . lic_tag_checks('tags', ['supporter'])
        . '<label class="field">Notiz (steht im Schlüssel, z. B. Discord-Name)</label><input type="text" name="note" maxlength="80">'
        . '<div class="lic-actions"><button class="btn btn-gold">＋ Ausstellen</button></div></fieldset></form>';

    // ---------- Tags je Person ----------
    echo lic_form('lic_user_tags', [], ' class="panel sz-m lic-form"') . '<div class="panel-title"><span>// ' . gn_img('etikett', 22) . ' Tags je Person</span></div>'
        . '<p class="muted small">Setzt die Tags einer VRChat-Person: Hat sie einen gültigen Schlüssel, wird er mit den neuen Tags neu ausgestellt (der alte wird gesperrt, Ablauf bleibt). Sonst entsteht ein neuer Schlüssel.</p>'
        . '<fieldset' . $dis . ' class="lic-fs"><label class="field">VRChat-User-ID oder Profil-Link *</label><input type="text" name="uid" required maxlength="200" placeholder="usr_…">'
        . lic_tag_checks('tags')
        . '<div class="f2"><div><label class="field">Laufzeit (nur bei neuem Schlüssel)</label>' . lic_days_select() . '</div><div><label class="field">Name (nur neu)</label><input type="text" name="name" maxlength="60"></div></div>'
        . '<div class="lic-actions"><button class="btn btn-gold">Tags setzen</button></div></fieldset></form>';

    // ---------- Tag-Übersicht ----------
    $holders = [];
    foreach ($all as $r) if (in_array($r['status'], ['valid', 'expiring'], true)) foreach ($r['tags'] as $t) $holders[$t][strtolower($r['uid'])] = 1;
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('vip', 22) . ' Tags</span></div><p class="muted small">Personen mit gültigem Schlüssel je Tag – anklicken filtert die Liste. Rollen (Supporter, Moderator, Creator, Beta-Tester) geben in der App Rechte, alle anderen sind nur Abzeichen.</p><div class="lic-tagcloud">';
    foreach (NL_TAGS as $k => $m) echo '<a class="lic-tag' . ($f['tag'] === $k ? ' on' : '') . '" style="--tc:' . e($m[2]) . '" href="admin.php?tab=nx_lic&amp;tag=' . e($k) . '">' . e($m[1]) . ' <b>' . count($holders[$k] ?? []) . '</b></a>';
    echo '</div></div>';

    // ---------- Liste ----------
    $qs = http_build_query(array_filter($f) + ['tab' => 'nx_lic', 'export' => 'csv']);
    echo '<div class="panel sz-xl lic-list"><div class="panel-title"><span>// ' . gn_img('auftraege', 22) . ' Schlüssel (' . count($rows) . ($rows !== $all ? ' von ' . count($all) : '') . ')</span><a class="btn btn-sm" href="admin.php?' . e($qs) . '">⤓ CSV</a></div>'
        . '<form method="GET" class="lic-filter"><input type="hidden" name="tab" value="nx_lic"><input type="search" name="q" value="' . e($f['q']) . '" placeholder="Name, VRChat-ID, Schlüssel-ID, Notiz …" aria-label="Suchen">'
        . '<select name="status" aria-label="Status"><option value="">alle Status</option>';
    foreach (NL_STATUS as $k => $m) echo '<option value="' . $k . '"' . ($f['status'] === $k ? ' selected' : '') . '>' . e($m[1]) . '</option>';
    echo '</select><select name="tag" aria-label="Tag"><option value="">alle Tags</option>';
    foreach (NL_TAGS as $k => $m) echo '<option value="' . $k . '"' . ($f['tag'] === $k ? ' selected' : '') . '>' . e($m[1]) . '</option>';
    echo '</select><select name="src" aria-label="Quelle"><option value="">App &amp; Webseite</option><option value="app"' . ($f['src'] === 'app' ? ' selected' : '') . '>aus der App</option><option value="web"' . ($f['src'] === 'web' ? ' selected' : '') . '>von der Webseite</option></select>'
        . '<button class="btn btn-sm">Filtern</button>' . (array_filter($f) ? '<a class="btn btn-sm" href="admin.php?tab=nx_lic">✕ zurücksetzen</a>' : '') . '</form>'
        . '<div class="tbl-wrap"><table class="tbl lic-tbl"><thead><tr><th>Person</th><th>Rollen &amp; Tags</th><th>Status</th><th>Gültig bis</th><th>Ausgestellt</th><th>Zuletzt geprüft</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $id = (string)$r['id'];
        $mod = in_array('mod', $r['tags'], true);
        $live = in_array($r['status'], ['valid', 'expiring'], true);
        $web = ($r['src'] ?? 'app') === 'web';
        echo '<tr class="lic-' . e($r['status']) . '"><td><b>' . e($r['name'] ?: '–') . '</b> <a class="lic-who" href="admin.php?tab=nx_lic&amp;q=' . e(rawurlencode((string)$r['uid'])) . '" title="Alle Schlüssel dieser Person" aria-label="Alle Schlüssel dieser Person">' . gn_ui('person') . '</a><br><code class="small">' . e($r['uid']) . '</code>'
            . ($r['note'] !== '' ? '<br><small class="muted">' . e($r['note']) . '</small>' : '') . '</td>'
            . '<td>' . implode(' ', array_map('lic_badge', $r['tags'])) . '</td>'
            . '<td>' . lic_status_chip($r['status']) . ($r['status'] === 'revoked' && $r['revoked_src'] ? '<br><small class="muted">' . ($r['revoked_src'] === 'web' ? 'auf der Webseite' : 'in der App') . '</small>' : '')
            . (($r['replaced_by'] ?? '') !== '' ? '<br><small class="muted">ersetzt durch <code>' . e($r['replaced_by']) . '</code></small>' : '')
            . ($live && !empty($r['delivered']) ? '<br><small class="muted">automatisch zugestellt</small>' : '') . '</td>'
            . '<td>' . ($r['exp'] ? e(date('d.m.Y', (int)$r['exp'])) : '∞') . ((int)($r['ext'] ?? 0) ? '<br><small class="muted">' . (int)$r['ext'] . '× verlängert</small>' : '') . '</td>'
            . '<td>' . e(nx_adm_when($r['iat'])) . '<br><small class="muted">' . ($web ? e($r['issued_by'] ?: 'Webseite') : 'App der Besitzerin') . ' · <code>' . e($id) . '</code></small></td>'
            . '<td>' . e(nx_adm_when($r['last_check'])) . ($r['last_version'] ? '<br><small class="muted">v' . e($r['last_version']) . ' · ' . (int)$r['checks'] . '×</small>' : '')
            . (($dn = (int)($devCount[$id] ?? 0)) ? '<br><small class="muted">' . gn_ui('monitor') . ' ' . $dn . ' Gerät' . ($dn === 1 ? '' : 'e') . '</small>' : '') . '</td><td class="lic-act">'
            . lic_form('lic_revoke', ['id' => $id, 'on' => $r['revoked'] ? '0' : '1'], $r['revoked'] ? '' : ' onsubmit="return confirm(\'Schlüssel sperren? Das gilt in jeder App.\')"')
            . '<button class="btn btn-sm' . ($r['revoked'] ? '' : ' btn-danger') . '">' . ($r['revoked'] ? 'Entsperren' : 'Sperren') . '</button></form>'
            . '<details class="lic-more"><summary class="btn btn-sm">' . gn_img('ghostpad', 22) . ' Bearbeiten</summary><div class="lic-pop">'
            . lic_form('lic_note', ['id' => $id], ' class="lic-row"') . '<input type="text" name="name" value="' . e($r['name']) . '" maxlength="60" placeholder="Name" aria-label="Name"><input type="text" name="note" value="' . e($r['note']) . '" maxlength="80" placeholder="Notiz (intern)" aria-label="Notiz"><button class="btn btn-sm" title="Speichern" aria-label="Speichern">' . gn_ui('speichern') . '</button></form>'
            . (!$web ? '<p class="muted small">Name/Notiz bei App-Schlüsseln überschreibt der nächste Abgleich der Besitzer-App.</p>' : '');
        if ($mod) echo '<p class="muted small">Moderator-Schlüssel: verlängern und Tags ändern nur in der App der Besitzerin.</p>';
        elseif (!$sign) echo '<p class="muted small">Ohne Server-Schlüssel nur Sperren und Notizen.</p>';
        elseif ($live) echo lic_form('lic_extend', ['id' => $id], ' class="lic-row"') . '<label class="small">Verlängern ' . lic_days_select('days', '90', true) . '</label><button class="btn btn-sm btn-gold">OK</button></form>'
            . lic_form('lic_tags', ['id' => $id], ' class="lic-tagedit"') . lic_tag_checks('tags', $r['tags']) . '<button class="btn btn-sm btn-gold">Tags ändern (neu ausstellen)</button></form>';
        echo '</div></details></td></tr>';
    }
    if (!$rows) echo '<tr><td colspan="7" class="muted">' . ($all ? 'Keine Treffer für diesen Filter.' : 'Noch keine Schlüssel – oben ausstellen oder in der App der Besitzerin „Mit der Webseite abgleichen“.') . '</td></tr>';
    echo '</tbody></table></div></div>';

    // ---------- Protokoll ----------
    $log = nl_log_list(200);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('changelog', 22) . ' Protokoll der Lizenz-Verwaltung</span></div><div class="nx-log lic-log">';
    foreach ($log as $l) echo '<div>' . e(nx_adm_when($l['ts'])) . ' · <b>' . e($l['action']) . '</b> ' . ($l['kid'] !== '' ? '<code>' . e($l['kid']) . '</code> ' : '') . ($l['uid'] !== '' ? '<code>' . e($l['uid']) . '</code> ' : '') . '<span class="muted">' . e($l['actor']) . ' ' . e($l['detail']) . '</span></div>';
    if (!$log) echo '<p class="muted">Noch keine Einträge.</p>';
    echo '</div></div></div>';
}
