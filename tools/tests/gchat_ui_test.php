<?php
// SPDX-License-Identifier: AGPL-3.0-only
/*
 * GhostCommunity E5-B7 – bindet die Node-Prüfungen der Oberfläche in den PHP-Testlauf ein: php tools/tests/gchat_ui_test.php
 * Ohne Datenbank; ohne Node übersprungen. Die Browser-Prüfungen (gchat_ui_browser.js, gchat_ui_server.php) laufen von Hand.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') { echo "--   Node fehlt – tools/tests/gchat_ui_test.js übersprungen\n"; exit(0); }
passthru(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/gchat_ui_test.js') . ' 2>&1', $rc);
exit($rc === 0 ? 0 : 1);
