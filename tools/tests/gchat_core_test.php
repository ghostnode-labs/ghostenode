<?php
// SPDX-License-Identifier: AGPL-3.0-only
/*
 * GhostCommunity E5-B5 – bindet die Node-Prüfungen von Vertrauen und Chat-Ablauf in den PHP-Testlauf ein: php tools/tests/gchat_core_test.php
 * Ohne Datenbank; ohne Node übersprungen. Die Läufe gegen die App (gchat_core_chat.js) und im Browser (gchat_core_browser.js) laufen von Hand.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') { echo "--   Node fehlt – tools/tests/gchat_core_test.js übersprungen\n"; exit(0); }
passthru(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/gchat_core_test.js') . ' 2>&1', $rc);
exit($rc === 0 ? 0 : 1);
