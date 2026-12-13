<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Panel-Grenzen je Rolle – nur für ghostnode-root.sh (Kommandozeile, als Benutzer der Webseite), Block „gn-pellimits“.
 *   php tools/pel-limits.php export < superusers   → Soll-Stand (JSON, siehe plim_export in inc/modules/pellimits.php)
 *   php tools/pel-limits.php log < ergebnis.json     → Änderungen des Abgleichs ins Protokoll (Admin → Protokoll)
 * Welche Namen RootAdmins sind, bestimmt allein root (/etc/ghostnode/superusers, Eingabe über stdin).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require_once __DIR__ . '/../inc/core/pages.php';
require_once __DIR__ . '/../inc/modules/oauth.php';
require_once __DIR__ . '/../inc/modules/pellimits.php';

if (realpath($argv[0] ?? '') === __FILE__) {
    $cmd = $argv[1] ?? '';
    try {
        if ($cmd === 'export') { echo json_encode(plim_export((string)stream_get_contents(STDIN)), JSON_UNESCAPED_SLASHES), "\n"; exit(0); }
        if ($cmd === 'log') { echo json_encode(['logged' => plim_log(json_decode((string)stream_get_contents(STDIN), true) ?: [])]), "\n"; exit(0); }
        fwrite(STDERR, "Aufruf: php tools/pel-limits.php export|log\n");
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, '✖ ' . $e->getMessage() . "\n");
        exit(1);
    }
}
