<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite), Block „gn-sky“ (server/module/90-sky.sh).
 *   php tools/ghostsky.php mail TICKET NAME   → die E-Mail-Adresse eines neuen Kontos auf stdout, genau einmal (der Eintrag wird gelöscht)
 * Die Adresse steht nie in den Argumenten, im Auftrag oder im Protokoll.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/ghostsky.php';

if (realpath($argv[0] ?? '') === __FILE__) {
    try {
        if (($argv[1] ?? '') !== 'mail' || count($argv) !== 4) { fwrite(STDERR, "Aufruf: php tools/ghostsky.php mail TICKET NAME\n"); exit(2); }
        gsky_mail_purge();
        $m = gsky_mail_take((string)$argv[2], (string)$argv[3]);
        if ($m === '') exit(1);
        echo $m, "\n"; exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, 'ghostsky: ' . get_class($e) . "\n");
        exit(1);
    }
}
