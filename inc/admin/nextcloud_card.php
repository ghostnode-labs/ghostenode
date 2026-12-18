<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „☁️ Nextcloud“ – nur Anzeige: Stand des Dienstes, Adresse, Version, Anmeldung (SSO an/aus), Mail, externer Speicher,
 * Hauptspeicher (lokal/Storage Box, eingehängt), Backup-Umfang und wer Zugang hat (Rollen mit cloud.access). Daten: status.json → „nextcloud“ (der Agent liest /var/lib/ghostnode/nextcloud.json,
 * das ghostnode-root.sh schreibt – ohne Geheimnisse – und ergänzt Dienst, Timer und Container). Sichtbar nur mit system.manage – das prüft die
 * Karte selbst (zusätzlich zu admin.php). Änderungen gehen ausschließlich über „ghostnode nextcloud …“ auf dem Server.
 */
require_once __DIR__ . '/../modules/oidc.php';

const NC_CARD_SERVICES = ['app' => 'Nextcloud (Apache + PHP)', 'redis' => 'Valkey (Cache)'];

/** Rollen mit dem Recht cloud.access (+ Systemrollen, die alle Rechte haben) → [['id','name','icon','members','system'], …] */
function sv_nc_access_roles(): array {
    $db = site_db();
    $ids = [];
    $st = $db->prepare('SELECT role_id FROM role_permissions WHERE permission = ?'); $st->execute(['cloud.access']);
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

function sv_nextcloud_card(?array $d, ?array $u): string {
    if (!$u || !empty($u['preview']) || !in_array('system.manage', (array)($u['permissions'] ?? []), true)) return '';
    if (!$d || empty($d['installed'])) return '';
    $url = is_string($d['url'] ?? null) && preg_match('#^https://([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$#', $d['url']) ? $d['url'] : '';
    $ver = fn($v) => is_string($v) && preg_match('/^[0-9]{1,3}(\.[0-9]{1,3}){1,3}$/', $v) ? $v : '?';
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $on = fn($v) => $v === null ? ['–', ''] : ($v ? ['● läuft', 'sv-ok'] : ['● aus', 'sv-bad']);
    [$st, $sc] = $on(array_key_exists('unit', $d) ? $d['unit'] : null);
    $sso = !empty($d['sso']); $auto = !empty($d['sso_auto']);
    $h = '<div class="panel sv-nextcloud sz-m"><div class="panel-title"><span>// ☁️ GhostCloud (Nextcloud)</span></div>'
        . $row('Adresse', $url !== '' ? e(substr($url, 8)) : '?')
        . $row('Version', e($ver($d['version'] ?? null)) . ($ver($d['pinned'] ?? null) !== '?' && $ver($d['pinned'] ?? null) !== $ver($d['version'] ?? null) ? ' <span class="muted small">(fest: ' . e($ver($d['pinned'])) . ')</span>' : ''))
        . $row('Dienst', $st, $sc);
    $c = is_array($d['containers'] ?? null) ? $d['containers'] : null;
    foreach (NC_CARD_SERVICES as $k => $label) { [$t, $cl] = $c === null ? ['–', ''] : $on(!empty($c[$k])); $h .= $row($label, $t, $cl); }
    if (array_key_exists('cron', $d) && $d['cron'] !== null) $h .= $row('Hintergrundjobs (Cron, alle 5 min)', $d['cron'] ? 'Timer aktiv' : 'Timer aus', $d['cron'] ? 'sv-ok' : 'sv-bad');
    $h .= $row('Anmeldung mit GhostID', $sso ? ($auto ? 'an – nur GhostID (automatisch)' : 'an – Knopf + lokale Konten') : 'aus', $sso ? 'sv-ok' : 'sv-warn')
        . (isset($d['gesperrt']) && is_int($d['gesperrt']) ? $row('Ohne Recht deaktiviert (Abgleich alle 10 min)', e((string)$d['gesperrt'])) : '')
        . $row('Mail', ($d['mail'] ?? '') === 'mailcow' ? 'über Mailcow' : 'aus', ($d['mail'] ?? '') === 'mailcow' ? '' : 'sv-warn')
        . $row('Externer Speicher (Storage Box)', !empty($d['speicher']) ? 'an (eigener Sub-Account)' : 'aus');
    // Hauptspeicher (Datenordner): lokal oder Storage Box (SMB, eigener Sub-Account) – eingehängt meldet der Agent live
    $box = ($d['hauptspeicher'] ?? 'lokal') === 'storagebox';
    if ($box) {
        $mnt = $d['hauptspeicher_eingehaengt'] ?? null;
        $h .= $row('Hauptspeicher (Dateien)', 'Storage Box · ' . ($mnt === true ? 'eingehängt' : ($mnt === false ? 'NICHT eingehängt' : '?')), $mnt === true ? 'sv-ok' : 'sv-bad')
            . $row('Backup', 'Datenbank + config – Dateien nur durch Snapshots der Storage Box', 'sv-warn');
        if (!empty($d['hauptspeicher_alte_kopie'])) $h .= $row('Alte lokale Kopie', 'noch vorhanden (löschen nach Prüfung)', 'sv-warn');
    } else {
        $h .= $row('Hauptspeicher (Dateien)', 'lokal')
            . $row('Backup', !empty($d['data_backup']) ? 'Datenbank + config + Dateien' : 'Datenbank + config (Dateien nicht)', !empty($d['data_backup']) ? '' : 'sv-warn');
    }
    $roles = [];
    try { $roles = sv_nc_access_roles(); } catch (Throwable $e) { $roles = []; }
    $h .= '<p class="muted small" style="margin:10px 0 4px">Zugang (Recht „cloud.access“ – Kennung in Nextcloud = feste Konto-Nummer, angezeigt wird der GhostNode-Name; nie Admin über die Anmeldung; ohne Recht wird das Konto deaktiviert):</p>';
    if (!$roles) $h .= '<p class="muted small">keine Rolle – niemand kann sich mit GhostID anmelden.</p>';
    else {
        $h .= '<ul class="sv-nc-roles" style="margin:0;padding-left:18px">';
        foreach ($roles as $r) $h .= '<li>' . e(trim($r['icon'] . ' ' . $r['name'])) . ' <span class="muted small">· ' . ($r['system'] ? 'Systemrolle (alle Rechte)' : e((string)$r['members']) . ' Mitglied' . ($r['members'] === 1 ? '' : 'er')) . '</span></li>';
        $h .= '</ul>';
    }
    if (!empty($d['updated'])) $h .= '<p class="muted small">Stand: ' . e(date('d.m.Y H:i', (int)$d['updated'])) . ' · Updates mit <code>ghostnode update</code> (feste Version, Backup + Sicherungspunkt, Rücknahme bei Fehlern)</p>';
    $h .= '<p class="muted small">Anmeldung schalten: <code>ghostnode nextcloud sso an|aus</code> · Speicher: <code>ghostnode nextcloud speicher an --host=… --user=…</code> · Notzugang: <code>/login?direct=1</code> (Notfall-Admin, nur root kennt das Passwort)</p>';
    if ($box) $h .= '<p class="muted small">Die Dateien liegen auf der Storage Box und sind <b>nicht</b> im täglichen Backup – automatische Snapshots in der Hetzner Console einschalten. Stand: <code>ghostnode nextcloud hauptspeicher status</code>'
        . (!empty($d['hauptspeicher_alte_kopie']) ? ' · alte Kopie löschen: <code>ghostnode nextcloud hauptspeicher alte-kopie-loeschen</code>' : '') . '</p>';
    else $h .= '<p class="muted small">Dateien auf eine Storage Box legen (eigener Sub-Account, SMB): <code>ghostnode nextcloud hauptspeicher storagebox --host=… --user=…</code></p>';
    if ($url !== '') $h .= '<p style="margin:10px 0 0"><a class="btn btn-sm" href="' . e($url . '/') . '" target="_blank" rel="noopener noreferrer">Nextcloud öffnen ↗</a></p>';
    return $h . '</div>';
}
