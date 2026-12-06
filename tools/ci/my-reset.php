<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Leert die Wegwerf-Testdatenbank (alle Tabellen löschen), damit jeder Test mit leerer Datenbank startet. Nur CI – Umgebung wie tools/ci/my.php.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$db = (string)getenv('GN_TEST_MYSQL_DB');
if ($db === '' || !preg_match('/^[A-Za-z0-9_]+$/', $db) || stripos($db, 'test') === false) { fwrite(STDERR, "Datenbankname muss 'test' enthalten (Schutz vor echten Datenbanken)\n"); exit(2); }
$p = new PDO('mysql:host=' . (getenv('GN_TEST_MYSQL_HOST') ?: '127.0.0.1') . ';port=' . (getenv('GN_TEST_MYSQL_PORT') ?: 3306) . ';dbname=' . $db . ';charset=utf8mb4',
    (string)getenv('GN_TEST_MYSQL_USER'), (string)getenv('GN_TEST_MYSQL_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$p->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($p->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $r) $p->exec('DROP ' . ($r[1] === 'VIEW' ? 'VIEW' : 'TABLE') . ' IF EXISTS `' . $r[0] . '`');
$p->exec('SET FOREIGN_KEY_CHECKS=1');
