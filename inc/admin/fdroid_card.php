<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „📦 F-Droid-Paketquelle“ – nur Anzeige (Stand, Versionen, Fingerabdruck), keine Aktionen.
 * Daten: fdroid/status.json + fdroid/repo/index-v2.json, öffentlich und ohne Geheimnisse (inc/modules/fdroid.php).
 * Einrichten und Aktualisieren nur auf dem Server: „ghostnode fdroid init|update|status|aus“ (Schlüssel bleiben dort, nur root).
 * Sichtbar nur im Bereich Server (Recht system.manage, prüft admin.php).
 */
require_once APP_ROOT . '/inc/modules/fdroid.php';
const FD_CARD_MAX_AGE = 172800;   // wie „ghostnode check“: Warnung, wenn älter als 2 Tage

function sv_fdroid_card(?array $fd = null, ?int $now = null): string {
    $fd = $fd ?? fd_info();
    $now = $now ?? time();
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $h = '<div class="panel sv-fdroid sz-m"><div class="panel-title"><span>// ' . gn_img('assets', 22) . ' F-Droid-Paketquelle</span>';
    if (empty($fd['published'])) {
        return $h . '<span class="sv-bad">● aus</span></div><p class="muted">Nicht veröffentlicht.</p>'
            . '<p class="muted small">Eigene F-Droid-Paketquelle für die Android-Apps (signiert nur auf dem Server) – auf dem Server: <code>ghostnode fdroid init</code>, danach <code>ghostnode fdroid update</code></p></div>';
    }
    $stale = $now - (int)$fd['updated'] > FD_CARD_MAX_AGE;
    $h .= '<span class="sv-ok">● an</span></div>'
        . $row('Adresse', '<a href="fdroid.php">' . e($fd['repo_url']) . '</a>')
        . $row('Letztes Update', e(date('d.m.Y H:i', (int)$fd['updated'])), $stale ? 'sv-warn' : '')
        . $row('fdroidserver', e($fd['tool'] !== '' ? $fd['tool'] : '?'))
        . '<div class="sv-k"><span>Fingerabdruck</span><code style="font-size:.75rem;word-break:break-all">' . e(fd_fp_pretty($fd['fingerprint'])) . '</code></div>';
    foreach ($fd['apps'] as $a) $h .= $row($a['name'], 'v' . e($a['version']) . ' <span class="muted small">(' . (int)$a['versions'] . ' Version' . ($a['versions'] === 1 ? '' : 'en') . ')</span>');
    if (!$fd['apps']) $h .= '<p class="sv-warn small">Noch keine Apps im Index.</p>';
    if ($stale) $h .= '<p class="sv-warn small" role="alert">' . gn_ui('warnung') . ' Seit mehr als 2 Tagen nicht aktualisiert – auf dem Server: <code>ghostnode fdroid status</code></p>';
    $h .= '<p class="muted small">Nur Anzeige. Ändern nur auf dem Server: <code>ghostnode fdroid status|update|aus</code></p>';
    return $h . '</div>';
}
