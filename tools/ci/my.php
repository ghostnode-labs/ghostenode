<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Wrapper für die Tests gegen MySQL/MariaDB: setzt $GLOBALS['__db_cfg'] (liest db_config() zuerst) aus der Umgebung
 * und lädt dann den Test, als wäre er direkt gestartet worden.
 *   GN_TEST_MYSQL_HOST (127.0.0.1)  GN_TEST_MYSQL_PORT (3306)  GN_TEST_MYSQL_DB  GN_TEST_MYSQL_USER  GN_TEST_MYSQL_PASS
 * Aufruf: php tools/ci/my.php tools/tests/roles_test.php   (nur Wegwerf-Datenbank, nie eine echte!)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$test = $argv[1] ?? '';
if ($test === '' || !is_file($test)) { fwrite(STDERR, "Aufruf: php tools/ci/my.php <test.php>\n"); exit(2); }
$name = (string)getenv('GN_TEST_MYSQL_DB');
if ($name === '') { fwrite(STDERR, "GN_TEST_MYSQL_DB fehlt\n"); exit(2); }
$GLOBALS['__db_cfg'] = ['driver' => 'mysql', 'host' => getenv('GN_TEST_MYSQL_HOST') ?: '127.0.0.1', 'port' => (int)(getenv('GN_TEST_MYSQL_PORT') ?: 3306),
    'name' => $name, 'user' => (string)getenv('GN_TEST_MYSQL_USER'), 'pass' => (string)getenv('GN_TEST_MYSQL_PASS'), 'prefix' => '', 'socket' => ''];
$_SERVER['argv'] = $argv = array_slice($argv, 1); $_SERVER['argc'] = $argc = count($argv);
require $test;
