<?php
/**
 * Admin → 🖥 Server: Karte „🎮 Gameserver-Panel (Pelican)“ – nur Anzeige + Link, kein Autologin (das Panel hat eigene Anmeldung + 2FA
 * bzw. „Mit GhostNode anmelden“). Daten: status.json → „pelican“ (Agent liest /var/lib/ghostnode/pelican.json + Dienststatus).
 * Sichtbar nur im Bereich Server (Recht system.manage, prüft admin.php).
 */
function sv_pelican_card(?array $p): string {
    if (!$p || empty($p['installed'])) return '';
    $url = (string)($p['url'] ?? '');
    if (!preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $url)) $url = '';
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $svc = function ($on, string $off = 'aus') { return $on === null ? ['–', ''] : ($on ? ['● läuft', 'sv-ok'] : ['● ' . $off, 'sv-bad']); };
    [$q, $qc] = $svc($p['queue'] ?? null);
    [$wg, $wc] = $svc($p['wings'] ?? null, empty($p['wings_config']) ? 'wartet auf Node-Konfiguration' : 'aus');
    [$fp, $fc] = $svc($p['fpm'] ?? null);
    $h = '<div class="panel sv-pelican"><div class="panel-title"><span>// 🎮 Gameserver-Panel (Pelican)</span></div>'
        . $row('Panel', e((string)($p['panel_version'] ?? '?')))
        . $row('Wings', e((string)($p['wings_version'] ?? '?')))
        . $row('PHP für das Panel', e((string)($p['php'] ?? '?')) . ' · ' . $fp, $fc)
        . $row('Warteschlange (Queue)', $q, $qc)
        . $row('Wings-Dienst', $wg, $wc)
        . $row('Datenbank', e((string)($p['db'] ?? '?')))
        . $row('Anmeldung mit GhostNode', !empty($p['sso']) ? 'eingerichtet (Recht „panel.access“)' : 'aus', !empty($p['sso']) ? 'sv-ok' : 'sv-warn');
    if (!empty($p['updated'])) $h .= '<p class="muted small">Stand: ' . e(date('d.m.Y H:i', (int)$p['updated'])) . ' · Updates mit <code>ghostnode update</code> (fest eingestellte Versionen, Backup vorher)</p>';
    if ($url !== '') $h .= '<p style="margin:10px 0 0"><a class="btn btn-sm btn-gold" href="' . e($url) . '" target="_blank" rel="noopener">Panel öffnen ↗</a></p>';
    $h .= '<p class="muted small">Eigene Anmeldung des Panels (mit 2FA). Spielserver-Daten sichert das Panel selbst (Server → Backups) – nicht im täglichen Server-Backup.</p>';
    return $h . '</div>';
}
