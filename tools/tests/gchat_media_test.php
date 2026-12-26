<?php
// SPDX-License-Identifier: AGPL-3.0-only
/*
 * GhostCommunity E5-B9 – bindet die Node-Prüfungen von Bildern, Sprache, Tippen und Gruppen in den PHP-Testlauf ein: php tools/tests/gchat_media_test.php
 * Ohne Datenbank; ohne Node übersprungen. Die Läufe gegen die App (GCHAT_APP_BACKEND), den Server (gchat_media_server.php) und im Browser (gchat_media_browser.js) laufen von Hand.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') { echo "--   Node fehlt – tools/tests/gchat_media_test.js übersprungen\n"; exit(0); }
passthru(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/gchat_media_test.js') . ' 2>&1', $rc);
exit($rc === 0 ? 0 : 1);
