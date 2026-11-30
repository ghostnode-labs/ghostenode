<?php
/**
 * Admin → 🖥 Server: Karte „☁ Cloud-Kopie der Backups“ – nur Anzeige, keine Aktionen. Daten: status.json → „cloud“
 * (der Root-Agent liest /etc/ghostnode/cloud.conf – ohne Geheimnisse – und /var/lib/ghostnode/cloud.status; rclone.conf liest er nie).
 * Einrichten und Ändern gehen ausschließlich über „ghostnode cloud …“ auf dem Server (Zugang mit Tokens bleibt dort, nur root).
 * Sichtbar nur im Bereich Server (Recht system.manage, prüft admin.php).
 */
const CLOUD_CARD_TYPES = ['drive' => 'Google Drive', 'onedrive' => 'OneDrive', 'dropbox' => 'Dropbox', 's3' => 'S3-kompatibel',
    'b2' => 'Backblaze B2', 'sftp' => 'SFTP (z. B. Hetzner Storage Box)', 'webdav' => 'WebDAV', 'pcloud' => 'pCloud', 'box' => 'Box'];
const CLOUD_CARD_MAX_AGE = 172800;   // wie „ghostnode check“: Warnung, wenn der letzte Erfolg älter als 2 Tage ist

function sv_cloud_card(?array $c, ?int $now = null): string {
    if (!$c) return '';   // alter Agent ohne Cloud-Angaben
    $now = $now ?? time();
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $when = fn($t) => is_int($t) && $t > 0 ? e(date('d.m.Y H:i', $t)) : 'noch nie';
    $h = '<div class="panel sv-cloud sz-s"><div class="panel-title"><span>// ☁ Cloud-Kopie der Backups</span>';
    if (empty($c['configured'])) {
        return $h . '</div><p class="muted">Nicht eingerichtet.</p>'
            . '<p class="muted small">Zweite, verschlüsselte Kopie der täglichen Backups in Google Drive, OneDrive, Dropbox, S3/B2 oder eine Storage Box – auf dem Server: <code>ghostnode cloud einrichten</code></p></div>';
    }
    $on = !empty($c['enabled']);
    $h .= '<span class="' . ($on ? 'sv-ok' : 'sv-bad') . '">' . ($on ? '● an' : '● aus') . '</span></div>';
    $type = (string)($c['type'] ?? '');
    $typeLabel = CLOUD_CARD_TYPES[$type] ?? (preg_match('/^[a-z0-9_-]{1,32}$/', $type) ? $type : '?');
    $remote = (string)($c['remote'] ?? ''); $dir = (string)($c['dir'] ?? '');
    $h .= $row('Anbieter', e($typeLabel))
        . $row('Ziel', '<code>' . e($remote . ':' . $dir) . '</code>')
        . $row('Aufbewahren', e((string)(int)($c['keep'] ?? 0)) . ' Backups');
    $last = is_array($c['last'] ?? null) ? $c['last'] : null;
    $ok = is_int($c['ok_time'] ?? null) ? (int)$c['ok_time'] : 0;
    if ($last) {
        $rc = $last['rc'] ?? null;
        $st = $rc === 0 ? ['✔ ok', 'sv-ok'] : ($rc === 2 ? ['✖ abgelehnt', 'sv-bad'] : ['✖ Fehler', 'sv-bad']);
        $h .= $row('Letzter Lauf', $when($last['time'] ?? 0) . ' · ' . $st[0], $st[1]);
        if (!empty($last['file'])) $h .= $row('Datei', '<code>' . e((string)$last['file']) . '</code>' . (!empty($last['size']) ? ' · ' . e(sv_bytes((float)$last['size'])) : ''));
        if ($rc !== 0 && !empty($last['msg'])) $h .= '<p class="sv-warn small">' . e((string)$last['msg']) . '</p>';
    } else {
        $h .= $row('Letzter Lauf', 'noch keiner');
    }
    $stale = $on && ($ok === 0 || $now - $ok > CLOUD_CARD_MAX_AGE);
    $h .= $row('Letzter Erfolg', $when($ok), $stale ? 'sv-warn' : '');
    if (isset($c['count']) && is_int($c['count'])) $h .= $row('In der Cloud', e((string)$c['count']) . ' Backups');
    if ($on && empty($c['rclone'])) $h .= '<p class="sv-warn small" role="alert">⚠ rclone fehlt auf dem Server – <code>ghostnode update</code></p>';
    if ($stale) $h .= '<p class="sv-warn small" role="alert">⚠ Seit mehr als 2 Tagen keine erfolgreiche Cloud-Kopie – auf dem Server prüfen: <code>ghostnode cloud test</code></p>';
    $h .= '<p class="muted small">Nur verschlüsselte Backups (.tar.age) verlassen den Server. Ändern nur auf dem Server: <code>ghostnode cloud status|test|jetzt|liste|aus</code></p>';
    return $h . '</div>';
}
