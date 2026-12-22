<?php
// SPDX-License-Identifier: AGPL-3.0-only
/*
 * GhostCommunity E5-B3 – bindet die Node-Prüfungen von Speicher und Schlüsselableitung in den PHP-Testlauf ein: php tools/tests/gchat_store_test.php
 * Ohne Datenbank; ohne Node übersprungen. Die Browser-Prüfungen (tools/tests/gchat_store_browser.js) laufen von Hand.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') { echo "--   Node fehlt – tools/tests/gchat_store_test.js übersprungen\n"; exit(0); }
passthru(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/gchat_store_test.js') . ' 2>&1', $rc);
exit($rc === 0 ? 0 : 1);
