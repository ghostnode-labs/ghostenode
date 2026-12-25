<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Video-Downloader im Hintergrund (systemd-Timer ghostnode-video-dl, als Webseiten-Benutzer):
 *   php tools/video-dl.php lauf      offene Aufträge laden, abgelaufene Dateien löschen (ohne Aufträge sofort fertig)
 *   php tools/video-dl.php status    Zustand ohne Geheimnisse
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
chdir(__DIR__ . '/..');
require __DIR__ . '/../inc/core/pages.php';
require __DIR__ . '/../inc/modules/video_dl.php';

$cmd = $argv[1] ?? 'status';
if ($cmd === 'lauf') {
    set_time_limit(0);
    $line = vd_run();
    if ($line !== '') echo $line, "\n";
    exit(0);
}
if ($cmd === 'status') {
    echo '  Programme:   ', vd_ready() ? 'yt-dlp und ffmpeg vorhanden' : 'yt-dlp oder ffmpeg fehlt', "\n";
    $q = site_db()->query('SELECT status, COUNT(*) AS n FROM video_dl GROUP BY status')->fetchAll(PDO::FETCH_ASSOC);
    echo '  Aufträge:    ', $q ? implode(' · ', array_map(fn($r) => $r['status'] . ' ' . $r['n'], $q)) : 'keine', "\n";
    exit(0);
}
fwrite(STDERR, "Aufruf: php tools/video-dl.php lauf|status\n");
exit(2);
