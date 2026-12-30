<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „🔄 Updates“ – nur Anzeige, keine Aktionen. Daten: status.json → „available_updates“ + „versions_checked“
 * (der Root-Agent ruft einmal am Tag „ghostnode versionen pruefen“ auf – das prüft nur die offiziellen Quellen, installiert nie etwas).
 * Aktualisiert wird ausschließlich auf dem Server im Terminal: „ghostnode versionen update WERKZEUG“ (Prüfdaten, „ja“, Backup vorher).
 * Werkzeug-Namen, Befehle und Links baut die Karte selbst aus der festen Liste – aus status.json kommen nur geprüfte Versionsangaben.
 * Außerdem: ver_log_security() für tools/versionen.php (Sicherheitsupdate → Ereignis-Log, Stufe warn).
 */
const VER_CARD_TOOLS = [
    'mastodon' => ['Mastodon', 'https://github.com/mastodon/mastodon/releases/tag/'],
    'mailcow' => ['Mailcow', 'https://github.com/mailcow/mailcow-dockerized/releases/tag/'],
    'pelican-panel' => ['Pelican-Panel', 'https://github.com/pelican-dev/panel/releases/tag/'],
    'pelican-wings' => ['Pelican-Wings', 'https://github.com/pelican-dev/wings/releases/tag/'],
    'composer' => ['Composer (Panel)', 'https://github.com/composer/composer/releases/tag/'],
    'phpmyadmin' => ['phpMyAdmin', 'https://www.phpmyadmin.net/files/'],
    'roundcube' => ['Roundcube (Webmail)', 'https://github.com/roundcube/roundcubemail/releases/tag/'],
    'rclone' => ['rclone (Cloud-Kopie)', 'https://github.com/rclone/rclone/releases/tag/'],
    'ntfy' => ['ntfy (GhostPush)', 'https://github.com/binwiederhier/ntfy/releases/tag/v'],
    'ghostsky' => ['Bluesky-PDS (GhostSky)', 'https://github.com/bluesky-social/pds/releases/tag/v'],
];
const VER_CARD_RE = '/^[A-Za-z0-9._-]{1,40}$/';
const VER_CARD_STALE = 3 * 86400;   // tägliche Prüfung älter als 3 Tage → Hinweis

/** Ein Eintrag aus status.json säubern → null, wenn Werkzeug oder Versionen nicht passen. */
function sv_ver_item($t): ?array {
    if (!is_array($t)) return null;
    $tool = (string)($t['tool'] ?? '');
    if (!isset(VER_CARD_TOOLS[$tool])) return null;
    $v = fn(string $k) => preg_match(VER_CARD_RE, (string)($t[$k] ?? '')) ? (string)$t[$k] : '';
    $new = $v('newest');
    if ($new === '') return null;
    return ['tool' => $tool, 'name' => VER_CARD_TOOLS[$tool][0], 'installed' => $v('installed'), 'pinned' => $v('pinned'), 'newest' => $new,
        'security' => in_array($t['security'] ?? '', ['ja', 'nein', 'unbekannt'], true) ? $t['security'] : 'unbekannt',
        'major' => ($t['major'] ?? false) === true, 'present' => ($t['present'] ?? false) === true,
        'notes' => VER_CARD_TOOLS[$tool][1] . rawurlencode($new) . ($tool === 'phpmyadmin' ? '/' : '')];
}

function sv_versionen_card(?array $items, ?int $checked, ?int $now = null): string {
    if ($items === null && !$checked) return '';   // alter Agent ohne Versionsprüfung
    $now = $now ?? time();
    $list = [];
    foreach (array_slice($items ?? [], 0, 20) as $t) if ($x = sv_ver_item($t)) $list[] = $x;
    usort($list, fn($a, $b) => [$b['security'] === 'ja', $b['present']] <=> [$a['security'] === 'ja', $a['present']]);   // Sicherheit + eingerichtet zuerst
    $sec = count(array_filter($list, fn($x) => $x['security'] === 'ja' && $x['present']));
    $h = '<style>.sv-ver{grid-column:span 2;min-width:0}@media (max-width:760px){.sv-ver{grid-column:auto}}'
        . '.sv-ver .sv-t th{text-align:left;color:var(--text-muted);font-size:.78rem;padding:4px}</style>'
        . '<div class="panel sv-ver sz-m"><div class="panel-title"><span>// ' . gn_img('update', 22) . ' Updates</span>';
    if (!$list) $h .= '<span class="sv-ok">aktuell</span>';
    elseif ($sec) $h .= '<span class="sv-bad">' . gn_ui('warnung') . ' ' . $sec . ' Sicherheitsupdate' . ($sec > 1 ? 's' : '') . '</span>';
    else $h .= '<span class="sv-warn">' . count($list) . ' verfügbar</span>';
    $h .= '</div>';
    $when = $checked ? e(date('d.m.Y H:i', $checked)) : 'noch nie';
    if ($checked && $now - $checked > VER_CARD_STALE) $h .= '<p class="sv-warn small" role="alert">' . gn_ui('warnung') . ' Letzte Prüfung ist älter als 3 Tage: ' . $when . ' – läuft der Agent? Auf dem Server: <code>ghostnode versionen</code></p>';
    if (!$list) {
        return $h . '<p class="muted">Alle fest eingetragenen Werkzeuge sind auf der neuesten stabilen Version.</p>'
            . '<p class="muted small">Zuletzt geprüft: ' . $when . ' · täglich, nur prüfen – installiert wird nie automatisch.</p></div>';
    }
    $h .= '<div class="sv-p-scroll"><table class="sv-t sv-ver-t"><thead><tr><th scope="col">Werkzeug</th><th scope="col">Installiert</th>'
        . '<th scope="col">Neu</th><th scope="col">Hinweis</th></tr></thead><tbody>';
    foreach ($list as $x) {
        $tags = [];
        if ($x['security'] === 'ja') $tags[] = '<span class="sv-bad">Sicherheitsupdate</span>';
        elseif ($x['security'] === 'unbekannt') $tags[] = '<span class="muted small">Sicherheit: unbekannt</span>';
        if ($x['major']) $tags[] = '<span class="sv-warn">Hauptversion – Upgrade-Hinweise lesen</span>';
        if (!$x['present']) $tags[] = '<span class="muted small">hier nicht eingerichtet</span>';
        $h .= '<tr><td><b>' . e($x['name']) . '</b></td>'
            . '<td>' . ($x['installed'] !== '' ? e($x['installed']) : '–') . ($x['pinned'] !== '' && $x['pinned'] !== $x['installed'] ? '<br><span class="muted small">festgelegt ' . e($x['pinned']) . '</span>' : '') . '</td>'
            . '<td><a href="' . e($x['notes']) . '" target="_blank" rel="noopener noreferrer">' . e($x['newest']) . '</a></td>'
            . '<td>' . ($tags ? implode('<br>', $tags) . '<br>' : '') . '<code class="small">ghostnode versionen update ' . e($x['tool']) . '</code></td></tr>';
    }
    $h .= '</tbody></table></div>';
    return $h . '<p class="muted small">Auf dem Server im Terminal ausführen: prüft Version und Prüfdaten aus der offiziellen Quelle, fragt nach „ja“ und macht vorher ein Backup. '
        . 'Alle auf einmal, ohne Hauptversionen: <code>ghostnode versionen update alle</code> · Zuletzt geprüft: ' . $when . '</p></div>';
}

/** tools/versionen.php ereignis: Sicherheitsupdate ins Ereignis-Log (Bereich System, Stufe warn) → Ereignis-ID (0 = abgelehnt/keine Tabelle). */
function ver_log_security(string $tool, string $new, string $old = ''): int {
    if (!isset(VER_CARD_TOOLS[$tool]) || !preg_match(VER_CARD_RE, $new) || ($old !== '' && !preg_match(VER_CARD_RE, $old))) return 0;
    require_once __DIR__ . '/../core/logs.php';
    try { require_once __DIR__ . '/../modules/ghostpush.php'; gpush_melden('update_da'); } catch (Throwable $e) { /* optional */ }
    return log_event('system', 'Sicherheitsupdate verfügbar: ' . VER_CARD_TOOLS[$tool][0] . ' ' . $new, [
        'actor' => 'ghostnode-root', 'target' => $tool, 'level' => 'warn', 'result' => 'ok',
        'detail' => ($old !== '' ? 'festgelegt ' . $old . ' → ' : '') . $new . ' · auf dem Server: ghostnode versionen update ' . $tool,
    ]);
}
