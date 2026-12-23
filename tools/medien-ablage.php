<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien-Ablage im Hintergrund (systemd-Timer ghostnode-medien-ablage, als Webseiten-Benutzer):
 *   php tools/medien-ablage.php lauf      offene Aufträge holen und auf die Storage Box legen (ohne Zugang sofort fertig)
 *   php tools/medien-ablage.php status    Zustand ohne Geheimnisse
 *   php tools/medien-ablage.php konto     nur der eingetragene Sub-Account oder „-“ (Vergleich im Root-Script)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
chdir(__DIR__ . '/..');
require __DIR__ . '/../inc/core/pages.php';
require __DIR__ . '/../inc/modules/medien_ablage.php';

$cmd = $argv[1] ?? 'status';
if ($cmd === 'lauf') {
    set_time_limit(0);
    $line = ma_run();
    if ($line !== '') echo $line, "\n";
    exit(0);
}
if ($cmd === 'konto') {
    $k = (string)(ma_cfg()['user'] ?? '');
    echo $k !== '' ? $k : '-', "\n";
    exit(0);
}
if ($cmd === 'status') {
    $c = ma_cfg();
    echo '  Zugang:      ', ma_connected($c) ? 'verbunden (' . $c['user'] . ')' : (empty($c['pw']) ? 'nicht eingetragen (Medien → Einstellungen)' : 'nicht verbunden' . ($c['msg'] !== '' ? ' – ' . $c['msg'] : '')), "\n";
    $q = site_db()->query('SELECT status, COUNT(*) AS n FROM medien_ablage GROUP BY status')->fetchAll(PDO::FETCH_ASSOC);
    echo '  Aufträge:    ', $q ? implode(' · ', array_map(fn($r) => $r['status'] . ' ' . $r['n'], $q)) : 'keine', "\n";
    if (($c['wait'] ?? '') !== '') echo '  Wartet:      ', $c['wait'], "\n";
    exit(0);
}
fwrite(STDERR, "Aufruf: php tools/medien-ablage.php lauf|status|konto\n");
exit(2);
