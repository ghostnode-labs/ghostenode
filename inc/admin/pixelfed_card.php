<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „📸 Pixelfed“ – Stand des Dienstes (Adresse, Version/Commit, PHP, Speicher, Anmeldung, Föderation, Not-Aus/Wartung),
 * wer Zugang hat (Rollen mit pixelfed.access) und zwei Server-Aufträge: „Update einspielen“ und „Backup jetzt“. Die Knöpfe kommen aus
 * admin_server_view ($btn: prüft RootAdmin bzw. system.manage + Server-Code/Freigabe, legt den Auftrag für den Agent ab) – ohne $btn nur Anzeige.
 * Daten: status.json → „pixelfed“ (der Agent liest /var/lib/ghostnode/pixelfed.json, das ghostnode-root.sh ohne Geheimnisse schreibt, und
 * ergänzt die Dienste). Sichtbar nur mit system.manage – das prüft die Karte selbst (zusätzlich zu admin.php).
 */
require_once __DIR__ . '/../modules/oidc.php';

/** feste Aufträge dieser Karte (Agent: ACTIONS „pixelfed_update“/„pixelfed_backup“ → ghostnode pixelfed update|backup) */
const SV_PXF_ACTIONS = ['pixelfed_update' => 'Pixelfed-Update einspielen', 'pixelfed_backup' => 'Pixelfed-Backup jetzt'];
const PXF_CARD_SERVICES = ['horizon' => 'Horizon (Warteschlange)', 'kv' => 'Valkey (Cache/Warteschlange)', 'wache' => 'Not-Aus-Wache (1 min)', 'sync' => 'Zugangs-Abgleich (10 min)'];

/** Rollen mit dem Recht pixelfed.access (+ Systemrollen, die alle Rechte haben) → [['id','name','icon','members','system'], …] */
function sv_pxf_access_roles(): array {
    $db = site_db();
    $ids = [];
    $st = $db->prepare('SELECT role_id FROM role_permissions WHERE permission = ?'); $st->execute(['pixelfed.access']);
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

function sv_pixelfed_card(?array $d, ?callable $btn, ?array $u): string {
    if (!$u || !empty($u['preview']) || !in_array('system.manage', (array)($u['permissions'] ?? []), true)) return '';
    if (!$d || empty($d['installed'])) return '';
    $url = is_string($d['url'] ?? null) && preg_match('#^https://([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$#', $d['url']) ? $d['url'] : '';
    $ver = fn($v) => is_string($v) && preg_match('/^v?[0-9]{1,3}(\.[0-9]{1,3}){1,3}$/', $v) ? $v : '?';
    $hash = fn($v) => is_string($v) && preg_match('/^[0-9a-f]{7,40}$/', $v) ? substr($v, 0, 12) : '';
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $on = fn($v) => $v === null ? ['–', ''] : ($v ? ['● läuft', 'sv-ok'] : ['● aus', 'sv-bad']);
    $bytes = isset($d['storage_bytes']) && is_int($d['storage_bytes']) && $d['storage_bytes'] >= 0 ? $d['storage_bytes'] : null;
    $size = $bytes === null ? '?' : ($bytes >= 1073741824 ? number_format($bytes / 1073741824, 1, ',', '.') . ' GB' : number_format($bytes / 1048576, 0, ',', '.') . ' MB');
    $v = $ver($d['version'] ?? null); $pin = $ver($d['pinned'] ?? null);
    $c = $hash($d['commit'] ?? null); $pc = $hash($d['pinned_commit'] ?? null);
    $panik = !empty($d['panik']); $down = !empty($d['down']); $sso = !empty($d['sso']);
    $h = '<div class="panel sv-pixelfed sz-m"><div class="panel-title"><span>// ' . gn_img('ghostpictures', 22) . ' GhostPictures (Pixelfed)</span></div>'
        . $row('Adresse', $url !== '' ? e(substr($url, 8)) : '?')
        . $row('Version', e($v) . ($c !== '' ? ' <span class="muted small">· <code>' . e($c) . '</code></span>' : '')
            . ($pin !== '?' && ($pin !== $v || ($pc !== '' && $c !== '' && $pc !== $c)) ? ' <span class="sv-warn small">(fest eingetragen: ' . e($pin) . ' – wartet auf „Update einspielen“)</span>' : ''))
        . $row('PHP', e(is_string($d['php'] ?? null) && preg_match('/^8\.[0-9]$/', $d['php']) ? $d['php'] : '?') . ' (eigener Pool)')
        . $row('Medien-Speicher', e($size))
        . $row('Upload-Grenze', isset($d['upload_mb']) && is_int($d['upload_mb']) ? e((string)$d['upload_mb']) . ' MB je Datei' : '?')
        . $row('Zustand', $panik ? 'Not-Aus – gesperrt (nginx 503, PHP aus), Föderation pausiert' : (!empty($d['rollback_failed']) ? 'Wartung – Rücknahme eines Updates gescheitert' : ($down ? 'Wartungsmodus' : 'erreichbar')), $panik || $down || !empty($d['rollback_failed']) ? 'sv-bad' : 'sv-ok');
    $svc = is_array($d['services'] ?? null) ? $d['services'] : null;
    foreach (PXF_CARD_SERVICES as $k => $label) { [$t, $cl] = $svc === null || !array_key_exists($k, $svc) ? ['–', ''] : $on((bool)$svc[$k]); $h .= $row($label, $t, $cl); }
    $h .= $row('Anmeldung', $sso ? 'nur „Mit GhostID anmelden“' : 'aus (nur Notfall-Konto)', $sso ? 'sv-ok' : 'sv-warn')
        . $row('Eigene Registrierung', 'aus')
        . $row('Föderation (ActivityPub)', !empty($d['federation']) ? 'an – mit IFTAS-Sperrliste' . (isset($d['iftas_domains']) && is_int($d['iftas_domains']) ? ' (' . e((string)$d['iftas_domains']) . ' Domains)' : '') : 'aus (Standard – nur bewusst: ghostnode pixelfed install --foederation=an)', !empty($d['federation']) ? 'sv-warn' : '')
        . $row('Backup', 'täglich: Datenbank + Medien + .env');
    $over = isset($d['sync_over']) && is_int($d['sync_over']) ? $d['sync_over'] : 0;
    if ($over > 0) $h .= '<p class="sv-bad small" style="margin:8px 0">' . gn_ui('warnung') . ' Zugangs-Abgleich: ' . e((string)$over) . ' Konten ohne Recht auf einmal – mehr als 25, darum NICHT gesperrt (gesperrte/gebannte Konten schon). Rollen prüfen, dann sperrt der nächste Abgleich (10 min).</p>';
    elseif (!empty($d['sync_time']) && is_int($d['sync_time'])) $h .= $row('Zugangs-Abgleich', 'zuletzt ' . e(date('d.m.Y H:i', $d['sync_time'])));
    $roles = [];
    try { $roles = sv_pxf_access_roles(); } catch (Throwable $e) { $roles = []; }
    $h .= '<p class="muted small" style="margin:10px 0 4px">Zugang (Recht „pixelfed.access“ – vergibt die Besitzerin unter Rollen; Kennung in Pixelfed = feste Konto-Nummer; '
        . 'gesperrte, gebannte und abgelaufene Konten kommen nie hinein und werden dort deaktiviert; nie Admin über die Anmeldung):</p>';
    if (!$roles) $h .= '<p class="muted small">keine Rolle – niemand kann sich mit GhostID anmelden.</p>';
    else {
        $h .= '<ul class="sv-pxf-roles" style="margin:0;padding-left:18px">';
        foreach ($roles as $r) $h .= '<li>' . gn_sym((string)$r['icon']) . ' ' . e($r['name']) . ' <span class="muted small">· ' . ($r['system'] ? 'Systemrolle (alle Rechte)' : e((string)$r['members']) . ' Mitglied' . ($r['members'] === 1 ? '' : 'er')) . '</span></li>';
        $h .= '</ul>';
    }
    if ($x = uperm_extra_label('pixelfed.access')) $h .= '<p class="muted small">' . e($x) . '</p>';
    $h .= '<p class="muted small">Jugendfrei: keine 18+-Inhalte (Regeln der Instanz); bei Not-Aus der Webseite geht Pixelfed innerhalb einer Minute in Wartung.</p>';
    if ($btn) {
        $h .= '<p style="margin:10px 0 6px">'
            . $btn('pixelfed_update', SV_PXF_ACTIONS['pixelfed_update'], 'Den fest eingetragenen Pixelfed-Stand einspielen? Vorher: Backup + Sicherungspunkt; schlägt etwas fehl, wird zurückgenommen. Pixelfed ist dabei kurz in Wartung.')
            . ' ' . $btn('pixelfed_backup', SV_PXF_ACTIONS['pixelfed_backup']) . '</p>';
    }
    if (!empty($d['updated']) && is_int($d['updated'])) $h .= '<p class="muted small">Stand: ' . e(date('d.m.Y H:i', $d['updated'])) . ' · auf dem Server: <code>ghostnode pixelfed status|update|backup</code></p>';
    if ($url !== '') $h .= '<p style="margin:10px 0 0"><a class="btn btn-sm" href="' . e($url . '/') . '" target="_blank" rel="noopener noreferrer">Pixelfed öffnen ↗</a></p>';
    return $h . '</div>';
}
