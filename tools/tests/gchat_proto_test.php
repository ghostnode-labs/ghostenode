<?php
// SPDX-License-Identifier: AGPL-3.0-only
/*
 * GhostCommunity E5-B2 – bindet den Protokollkern-Test (Node) in den normalen PHP-Testlauf ein: php tools/tests/gchat_proto_test.php
 * Ohne Datenbank; ohne Node übersprungen. Mit GCHAT_APP_BACKEND läuft der Zufallslauf gegen den App-Code.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') { echo "--   Node fehlt – tools/tests/gchat_proto_test.js übersprungen\n"; exit(0); }
passthru(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/gchat_proto_test.js') . ' 2>&1', $rc);
exit($rc === 0 ? 0 : 1);
