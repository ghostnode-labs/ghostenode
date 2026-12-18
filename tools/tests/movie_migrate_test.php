<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Modul-Migrationen von 🎬 GhostMovie (v1 … v4): frische Datenbank und Aufstieg von v1 (P1a) – SQLite und MySQL/MariaDB.
 *   php tools/tests/movie_migrate_test.php            (SQLite)
 *   php tools/ci/my.php tools/tests/movie_migrate_test.php   (MySQL/MariaDB: GN_TEST_MYSQL_*)
 * Jede Etappe legt nur eigene Tabellen mit CREATE … IF NOT EXISTS an; Daten aus v1 bleiben beim Aufstieg erhalten.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmvm-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostmovie_lib.php';
ini_set('error_log', $tmp . '/php-error.log');
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = mv_db();
$ver = fn() => (int)$db->query('PRAGMA user_version')->fetchColumn();
$V1 = ['cache', 'api_stats', 'sync_jobs'];
$V2 = ['media', 'class_override', 'providers', 'availability', 'rate_hits'];
$V3 = ['release_events'];
$V4 = ['watchlist', 'progress', 'user_prefs', 'feed_tokens'];
$has = fn(array $want) => count(array_intersect($want, db_tables($db))) === count($want);

t($ver() === 4, 'frische Datenbank: Endversion 4 (' . $engine . ')');
t($has($V1) && $has($V2) && $has($V3) && $has($V4), 'frische Datenbank: Tabellen aller Etappen (v1–v4)');
mv_migrate($db); mv_migrate($db);
t($ver() === 4 && $has($V4), 'erneutes Migrieren ist folgenlos (idempotent)');

// Aufstieg: Zustand nach P1a (nur v1) mit vorhandenen Daten
$st = $db->prepare("INSERT INTO cache (k, kind, mtype, scope, body, fetched, expires, stale_until, size) VALUES (?, 'detail', 'movie', 'sfw', '{}', ?, ?, ?, 2)");
$st->execute([str_repeat('b', 64), time(), time() + 100, time() + 200]);
foreach (array_merge($V2, $V3, $V4) as $tb) $db->exec('DROP TABLE IF EXISTS ' . $tb);
$db->exec('PRAGMA user_version = 1');
t($ver() === 1 && !$has($V3) && !$has($V4), 'Ausgangszustand v1 hergestellt');
mv_migrate($db);
t($ver() === 4 && $has($V2) && $has($V3) && $has($V4), 'Aufstieg v1 → v4: alle neuen Tabellen da, Version 4');
t((int)$db->query("SELECT COUNT(*) FROM cache WHERE k = '" . str_repeat('b', 64) . "'")->fetchColumn() === 1, 'Aufstieg: vorhandene Daten (v1) bleiben erhalten');
// Aufstieg: nur v3-Tabelle fehlt, v2 vorhanden (Etappen sind unabhängig voneinander)
$db->exec('DROP TABLE IF EXISTS release_events'); $db->exec('PRAGMA user_version = 2');
mv_migrate($db);
t($ver() === 4 && $has($V3), 'Aufstieg v2 → v4 ergänzt Kalender- und Konto-Tabellen');
$rows = (int)$db->query('SELECT COUNT(*) FROM release_events')->fetchColumn();
t($rows === 0, 'Kalender-Tabelle benutzbar');

$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (in_array(basename($f), ['.', '..'], true)) continue; is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f); } @rmdir($d); };
$rm($tmp);
echo "\n" . ($n - $fails) . ' von ' . $n . " Tests ok (" . $engine . ")\n";
if ($fails) { echo $fails . " FEHLGESCHLAGEN\n"; exit(1); }
