<?php
// SPDX-License-Identifier: AGPL-3.0-only
/*
 * Übersetzung der Webseite – bindet die Node-Prüfung von tr() in den PHP-Testlauf ein: php tools/tests/site_i18n_test.php
 * Ohne Datenbank; ohne Node übersprungen. Die Browser-Prüfung (tools/tests/site_i18n_browser.js) läuft von Hand.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') { echo "--   Node fehlt – tools/tests/site_i18n_test.js übersprungen\n"; exit(0); }
passthru(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/site_i18n_test.js') . ' 2>&1', $rc);
exit($rc === 0 ? 0 : 1);
