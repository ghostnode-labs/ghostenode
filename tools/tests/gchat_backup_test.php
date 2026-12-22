<?php
// SPDX-License-Identifier: AGPL-3.0-only
/*
 * GhostCommunity E5-B6 – bindet die Node-Prüfungen der Sicherung (GCB1) in den PHP-Testlauf ein: php tools/tests/gchat_backup_test.php
 * Ohne Datenbank; ohne Node übersprungen. Die Browser-Prüfungen (tools/tests/gchat_backup_browser.js) laufen von Hand.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') { echo "--   Node fehlt – tools/tests/gchat_backup_test.js übersprungen\n"; exit(0); }
passthru(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/gchat_backup_test.js') . ' 2>&1', $rc);
exit($rc === 0 ? 0 : 1);
