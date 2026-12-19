<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „💬 GhostChat (Matrix)“ – Stand des Dienstes (Homeserver, Web-Client, Version, Konten, Räume, Anmeldung,
 * Föderation, Not-Aus), wer Zugang hat (Rollen mit chat.access) und zwei Server-Aufträge: „Update einspielen“ und „Backup jetzt“.
 * Die Knöpfe kommen aus admin_server_view ($btn: prüft RootAdmin bzw. system.manage + Server-Code/Freigabe, legt den Auftrag für den
 * Agent ab) – ohne $btn nur Anzeige. Daten: status.json → „matrix“ (der Agent liest /var/lib/ghostnode/matrix.json, das ghostnode-root.sh
 * ohne Geheimnisse schreibt, und ergänzt Container/Timer). Sichtbar nur mit system.manage – das prüft die Karte selbst (zusätzlich zu admin.php).
 */

/** feste Aufträge dieser Karte (Agent: ACTIONS „matrix_update“/„matrix_backup“ → ghostnode matrix update|backup) */
const SV_MX_ACTIONS = ['matrix_update' => '⬆ GhostChat-Update einspielen', 'matrix_backup' => '💾 GhostChat-Backup jetzt'];
const MX_CARD_SERVICES = ['synapse' => 'Synapse (Homeserver)', 'db' => 'PostgreSQL', 'wache' => 'Not-Aus-Wache (1 min)', 'sync' => 'Zugangs-Abgleich (5 min)'];

/** Rollen mit dem Recht chat.access (+ Systemrollen, die alle Rechte haben) → [['id','name','icon','members','system'], …] */
function sv_mx_access_roles(): array {
    $db = site_db();
    $ids = [];
    $st = $db->prepare('SELECT role_id FROM role_permissions WHERE permission = ?'); $st->execute(['chat.access']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(int)$id] = false;
    foreach ($db->query('SELECT id FROM roles WHERE is_system = 1')->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(int)$id] = true;
    $counts = [];
    try { foreach ($db->query('SELECT role_id, COUNT(*) AS n FROM user_roles GROUP BY role_id')->fetchAll(PDO::FETCH_ASSOC) as $r) $counts[(int)$r['role_id']] = (int)$r['n']; }
    catch (Throwable $e) { /* ältere Datenbank ohne user_roles */ }
    $out = [];
    foreach ($ids as $id => $sys) {
        $r = $db->prepare('SELECT id, name, icon FROM roles WHERE id = ?'); $r->execute([$id]); $row = $r->fetch(PDO::FETCH_ASSOC); $r->closeCursor();
        if ($row) $out[] = ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'icon' => (string)($row['icon'] ?? ''), 'members' => $counts[$id] ?? 0, 'system' => $sys];
    }
    usort($out, fn($a, $b) => $a['id'] <=> $b['id']);
    return $out;
}

/** 📞 Zeilen „Anrufe“ (Stand vom Root-Script, Block gn-matrix: mx_calls_state_json) – ohne Stand nur „–“ */
function sv_mx_calls_rows(?array $c, callable $row): string {
    if ($c === null) return $row('Anrufe 1:1', '–');
    $host = is_string($c['turn_host'] ?? null) && preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $c['turn_host']) ? $c['turn_host'] : '';
    $turn = in_array($c['turn'] ?? null, ['bereit', 'fehlt', 'ungueltig'], true) ? $c['turn'] : 'fehlt';
    if (!empty($c['one_to_one'])) $h = $row('Anrufe 1:1', 'an – Sprache + Video nur über den eigenen TURN-Server (Relais, keine IP an die Gegenseite)', 'sv-ok');
    elseif (empty($c['wanted'])) $h = $row('Anrufe 1:1', 'aus (von Hand) – <code>ghostnode matrix anrufe an</code>');
    else $h = $row('Anrufe 1:1', $turn === 'fehlt' ? 'aus – kein eigener TURN-Server (coturn) auf diesem Server' : 'aus – TURN-Einstellung unbrauchbar (<code>ghostnode matrix anrufe status</code>)', 'sv-warn');
    if ($turn === 'bereit') {
        $reach = $c['turn_reachable'] ?? null;
        $h .= $row('TURN-Server', ($host !== '' ? e($host) . ' ' : '') . ($reach === true ? '● erreichbar' : ($reach === false ? '● nicht erreichbar' : '–'))
            . (!empty($c['turn_tls']) ? ' <span class="muted small">(auch TLS 5349)</span>' : ''), $reach === true ? 'sv-ok' : ($reach === false ? 'sv-bad' : ''));
    }
    return $h . $row('Gruppenanrufe', !empty($c['groups']) ? 'an' : 'aus <span class="muted small">(noch nicht – kein Jitsi, kein fremder Dienst)</span>');
}

/** Karte (HTML) oder '' – $d = Stand vom Agent, $btn = Auftrags-Knopf (oder null), $u = angemeldete Person */
function sv_matrix_card(?array $d, ?callable $btn, ?array $u): string {
    if (!$u || !empty($u['preview']) || !in_array('system.manage', (array)($u['permissions'] ?? []), true)) return '';
    if (!$d || empty($d['installed'])) return '';
    $okUrl = fn($v) => is_string($v) && preg_match('#^https://([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$#', $v) ? $v : '';
    $url = $okUrl($d['url'] ?? null); $web = $okUrl($d['web_url'] ?? null);
    $server = is_string($d['server_name'] ?? null) && preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $d['server_name']) ? $d['server_name'] : '';
    $ver = fn($v) => is_string($v) && preg_match('/^v?[0-9]{1,3}(\.[0-9]{1,3}){1,3}$/', $v) ? $v : '?';
    $num = fn($k) => isset($d[$k]) && is_int($d[$k]) && $d[$k] >= 0 ? number_format($d[$k], 0, ',', '.') : '?';
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $on = fn($v) => $v === null ? ['–', ''] : ($v ? ['● läuft', 'sv-ok'] : ['● aus', 'sv-bad']);
    $v = $ver($d['version'] ?? null); $pin = $ver($d['pinned'] ?? null);
    $ev = $ver($d['element'] ?? null); $epin = $ver($d['element_pinned'] ?? null);
    $panik = !empty($d['panik']); $sso = !empty($d['sso']); $fed = !empty($d['federation']);
    $allow = []; foreach ((array)($d['federation_allow'] ?? []) as $a) if (is_string($a) && preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $a)) $allow[] = $a;
    $h = '<div class="panel sv-matrix sz-m"><div class="panel-title"><span>// 💬 GhostChat (Matrix)</span></div>'
        . $row('Web-Client', $web !== '' ? e(substr($web, 8)) . ' <span class="muted small">(Element Web ' . e($ev) . ')</span>' : '?')
        . $row('Homeserver', $url !== '' ? e(substr($url, 8)) : '?')
        . $row('Konten-Namen', $server !== '' ? '<code>@name:' . e($server) . '</code>' : '?')
        . $row('Version', 'Synapse ' . e($v)
            . ($pin !== '?' && $pin !== $v ? ' <span class="sv-warn small">(fest eingetragen: ' . e($pin) . ' – wartet auf „Update einspielen“)</span>' : '')
            . ($epin !== '?' && $epin !== $ev ? ' <span class="sv-warn small">(Element fest: ' . e($epin) . ')</span>' : ''))
        . $row('Konten', $num('users') . ' <span class="muted small">(davon gesperrt: ' . $num('users_locked') . ')</span>')
        . $row('Räume', $num('rooms'))
        . $row('Zustand', $panik ? 'Not-Aus – gesperrt (nginx 503), nichts geht hinaus' : 'erreichbar', $panik ? 'sv-bad' : 'sv-ok');
    $svc = is_array($d['services'] ?? null) ? $d['services'] : null;
    foreach (MX_CARD_SERVICES as $k => $label) { [$t, $cl] = $svc === null || !array_key_exists($k, $svc) ? ['–', ''] : $on($svc[$k] === null ? null : (bool)$svc[$k]); $h .= $row($label, $t, $cl); }
    $h .= $row('Anmeldung', $sso ? 'nur „Mit GhostID anmelden“' : 'aus (noch kein HTTPS oder Webseite nicht hier)', $sso ? 'sv-ok' : 'sv-warn')
        . $row('Eigene Registrierung / Passwörter', 'aus')
        . $row('Föderation', $fed ? 'an' . ($allow ? ' – nur: ' . e(implode(', ', array_slice($allow, 0, 8))) . (count($allow) > 8 ? ' …' : '') : ' – mit allen Servern') : 'aus (Standard – nur dieser Server)', $fed ? 'sv-warn' : '')
        . sv_mx_calls_rows(is_array($d['calls'] ?? null) ? $d['calls'] : null, $row)
        . $row('Integrations-Manager', !empty($d['integrations']) ? 'Scalar – externer Dienst (Element), Raum-/Kontodaten gehen dorthin <span class="muted small">(Hosting AWS – CLOUD Act; keine Widgets in 🔞-Räumen, den Manager sperrt Element dort aber nicht; zurück: <code>ghostnode matrix erweiterungen ghostextensions</code>)</span>'
            : ((($d['extensions'] ?? '') === 'aus') ? 'aus – keine Widgets <span class="muted small">(an: <code>ghostnode matrix erweiterungen ghostextensions</code>)</span>'
            : (isset($d['extensions']) ? '🧩 GhostExtensions – eigener Matrix-Erweiterungsdienst (Standard) <span class="muted small">(keine Daten an Dritte, nichts in 🔞-Räumen)</span>' : 'aus')), !empty($d['integrations']) ? 'sv-warn' : '')
        . $row('Verschlüsselung', (($d['e2e'] ?? 'privat') === 'alle'
            ? 'Ende-zu-Ende in JEDEM neuen Raum <span class="muted small">(Brücken nur in bewusst unverschlüsselt angelegten Räumen)</span>'
            : 'Ende-zu-Ende in privaten Räumen und Direktnachrichten (Standard)')
            . ' <span class="muted small">· ändern nur auf dem Server: <code>ghostnode matrix update --verschluesselung=alle|privat</code> (bestehende Räume bleiben; abschalten geht in einem Raum nie)</span>')
        . $row('Backup', 'täglich: Datenbank + Signaturschlüssel + Medien + Einstellungen');
    $over = isset($d['sync_over']) && is_int($d['sync_over']) ? $d['sync_over'] : 0;
    if ($over > 0) $h .= '<p class="sv-bad small" style="margin:8px 0">⚠ Zugangs-Abgleich: ' . e((string)$over) . ' Konten ohne Recht auf einmal – mehr als 25, darum NICHT gesperrt (gesperrte/gebannte Konten schon). Rollen prüfen, dann sperrt der nächste Abgleich (5 min).</p>';
    elseif (!empty($d['sync_time']) && is_int($d['sync_time'])) $h .= $row('Zugangs-Abgleich', 'zuletzt ' . e(date('d.m.Y H:i', $d['sync_time'])));
    $roles = [];
    try { $roles = sv_mx_access_roles(); } catch (Throwable $e) { $roles = []; }
    $h .= '<p class="muted small" style="margin:10px 0 4px">Zugang (Recht „chat.access“ – vergibt die Besitzerin unter Rollen; Kennung im Chat = feste Konto-Nummer; '
        . 'gesperrte, gebannte und abgelaufene Konten kommen nie hinein und werden dort gesperrt; Admin nur für RootAdmin):</p>';
    if (!$roles) $h .= '<p class="muted small">keine Rolle – niemand kann sich mit GhostID anmelden.</p>';
    else {
        $h .= '<ul class="sv-mx-roles" style="margin:0;padding-left:18px">';
        foreach ($roles as $r) $h .= '<li>' . e(trim($r['icon'] . ' ' . $r['name'])) . ' <span class="muted small">· ' . ($r['system'] ? 'Systemrolle (alle Rechte)' : e((string)$r['members']) . ' Mitglied' . ($r['members'] === 1 ? '' : 'er')) . '</span></li>';
        $h .= '</ul>';
    }
    $h .= '<p class="muted small">💬 Räume und Spaces anlegen: nur Konten mit dem Recht „chat.create“ (Rollen → 🔑 Zugang; schaltet nur die Besitzerin, kommt nie automatisch – auch nicht über Admin oder RootAdmin). Direktnachrichten gehen für alle (höchstens 2 Personen; ohne Recht lässt sich eine DM nicht zum Gruppenraum ausbauen). Durchgesetzt im Chat-Server (Modul gn_raumrechte, Liste alle 5 min; ohne gültige Liste nur System und Brücken).</p>';
    $h .= '<p class="muted small">Jugendfrei: keine 18+-Räume; öffentliche Raumliste nur durch Admins. Bei Not-Aus der Webseite ist GhostChat innerhalb einer Minute gesperrt.</p>';
    if ($btn) {
        $h .= '<p style="margin:10px 0 6px">'
            . $btn('matrix_update', SV_MX_ACTIONS['matrix_update'], 'Den fest eingetragenen Stand (Synapse + Element Web) einspielen? Vorher läuft ein Backup; GhostChat ist dabei kurz nicht erreichbar.')
            . ' ' . $btn('matrix_backup', SV_MX_ACTIONS['matrix_backup']) . '</p>';
    }
    if (!empty($d['updated']) && is_int($d['updated'])) $h .= '<p class="muted small">Stand: ' . e(date('d.m.Y H:i', $d['updated'])) . ' · auf dem Server: <code>ghostnode matrix status|update|backup</code></p>';
    if ($web !== '') $h .= '<p style="margin:10px 0 0"><a class="btn btn-sm" href="' . e($web . '/') . '" target="_blank" rel="noopener noreferrer">GhostChat öffnen ↗</a></p>';
    return $h . sv_matrix_admin_box($u) . '</div>';
}

/**
 * 🛠 GhostChat-Admin (Synapse Admin auf chat.<domain>/admin/, inc/modules/chatadmin.php): nur für RootAdmins (Superuser-Liste) und die
 * Besitzerin, nur wenn „ghostnode matrix admin an“. Ohne frische Bestätigung (Passwort + 2FA bzw. Passkey, 5 min) erst das Formular.
 */
function sv_matrix_admin_box(?array $u): string {
    try {
        require_once dirname(__DIR__) . '/modules/chatadmin.php';
        if (!mxa_is_rootadmin($u)) return '';
        $url = mxa_url();
        if ($url === '') return '<p class="muted small" id="sv-matrix-admin" style="margin:10px 0 0">🛠 GhostChat-Admin (Synapse Admin) ist aus – einschalten als root: <code>ghostnode matrix admin an</code></p>';
        $h = '<div id="sv-matrix-admin" style="margin:12px 0 0"><p class="muted small" style="margin:0 0 6px">🛠 GhostChat-Admin: Konten, Räume, Meldungen und Medien in Synapse verwalten – nur RootAdmins, '
            . 'nur nach frischer Bestätigung, jeder Aufruf im Audit-Log; 🔞-Räume sind dort gesperrt. Anmeldung dort mit „Mit GhostID anmelden“ (dein Matrix-Konto ist Synapse-Admin über den Abgleich).</p>';
        $sr = mxa_synapse_reason(user_load((int)($u['id'] ?? 0)) ?: (array)$u);   // gleiche Bedingung wie der Abgleich („A“) – sonst gleich hier sagen, warum
        if ($sr !== '') return $h . '<p class="sv-warn small">' . e(mxa_reason_text($sr)) . '</p></div>';
        if (twofa_fresh_ok($u)) return $h . '<a class="btn btn-sm btn-gold" href="' . e($url) . '" target="_blank" rel="noopener noreferrer">🛠 GhostChat-Admin ↗</a></div>';
        if (!function_exists('sv_stepup_fields')) return $h . '<p class="sv-warn small">Bitte zuerst unter Server mit Passwort und 2FA bestätigen.</p></div>';
        return $h . '<form method="POST" class="sv-k" style="flex-wrap:wrap;justify-content:flex-start;gap:8px">' . (function_exists('csrf_field') ? csrf_field() : '')
            . '<input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_reauth">' . sv_stepup_fields($u)
            . ' <button class="btn btn-sm">Bestätigen, dann öffnen</button><span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span></form></div>';
    } catch (Throwable $e) {
        error_log('matrix_card: GhostChat-Admin – ' . $e->getMessage());
        return '';
    }
}
