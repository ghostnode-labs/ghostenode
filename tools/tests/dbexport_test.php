<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für „php tools/db.php export-sqlite ORDNER“ (db_export_sqlite in inc/core/database.php): SQLite-Kopie der ganzen
 * Webseiten-Datenbank für das Server-Backup (ersetzt den Spiegel in die alte MySQL, Besitzerin 2026-12-08).
 * Geprüft: vollständige Kopie (alle Module, Zeilen je Tabelle, unbekannte Tabellen/Spalten, JSON-Dokumente), integrity_check,
 * Datei direkt von der Webseite im SQLite-Modus nutzbar, nie überschreiben, Bau-Ordner + Umbenennen (Abbruch hinterlässt nichts),
 * schaltet nie um (data/config.php und Treiber bleiben), Rechte 0700/0600, Kommandozeile mit Rückgabecodes.
 *   php tools/tests/dbexport_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/dbexport_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndbx-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/out', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
db_load_modules();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$mysql = db_is_mysql();
echo 'Datenbank: ' . ($mysql ? 'MySQL' : 'SQLite') . "\n";
$leftovers = function () use ($tmp) { return glob($tmp . '/out/.*.tmp-*') ?: []; };

// ---------- Testdaten in allen Modulen ----------
$site = site_db();
$roleId = (int)$site->query('SELECT MIN(id) FROM roles')->fetchColumn();
$ins = $site->prepare('INSERT INTO users (username, display_name, password_hash, role_id) VALUES (?, ?, ?, ?)');
foreach (['anna', 'bert', 'cleo'] as $u) $ins->execute([$u, ucfirst($u) . ' „Ä“ 🦊', password_hash('x', PASSWORD_DEFAULT), $roleId]);
set_setting('zz_export', "Zeile1\nZeile2 'quote' \"dq\"");
$cal = db_get('calendar');
foreach (db_tables($cal) as $tbl) if ($tbl === 'categories') { $cal->prepare('INSERT INTO categories (name) VALUES (?)')->execute(['Export-Test']); }
save_json(DATA_DIR . '/json/zz_export.json', ['a' => 1, 'ü' => 'ß']);
save_json(DATA_DIR . '/archive/zz/alt.json', ['alt' => true]);
// Tabelle und Spalte, die kein Schema kennt (alter Rest) – darf nicht verloren gehen
if ($mysql) {
    $site->rawExec('CREATE TABLE `' . $site->globalPrefix . 'zz_rest` (a INT, b VARCHAR(40)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $site->rawExec('INSERT INTO `' . $site->globalPrefix . "zz_rest` VALUES (1, 'eins'), (2, NULL)");
    $site->rawExec('ALTER TABLE `' . $site->globalPrefix . 'settings` ADD COLUMN zz_extra VARCHAR(20) NULL');
    $site->rawExec('UPDATE `' . $site->globalPrefix . "settings` SET zz_extra = 'mehr' WHERE `key` = 'zz_export'");
} else {
    $site->exec("CREATE TABLE zz_rest (a INTEGER, b TEXT); INSERT INTO zz_rest VALUES (1, 'eins'), (2, NULL); ALTER TABLE settings ADD COLUMN zz_extra TEXT");
    $site->exec("UPDATE settings SET zz_extra = 'mehr' WHERE key = 'zz_export'");
}
// Quelle zählen (unabhängig von der zu prüfenden Funktion)
$srcCounts = [];
foreach (array_keys(DB_MODULES) as $m) {
    $db = db_get($m);
    foreach (db_tables($db) as $tbl) {
        if (in_array($tbl, ['schema_versions', 'documents'], true)) continue;
        $srcCounts[$m][$tbl] = (int)($db->mysql ? $db->rawQuery('SELECT COUNT(*) FROM `' . $db->prefix . $tbl . '`') : $db->query('SELECT COUNT(*) FROM "' . $tbl . '"'))->fetchColumn();
    }
}
$cfgFile = DATA_DIR . '/config.php';
$cfgBefore = is_file($cfgFile) ? hash_file('sha256', $cfgFile) : 'fehlt';
$drvBefore = db_driver();

// ---------- Export ----------
$out = $tmp . '/out/webseite';
$lines = [];
$sum = db_export_sqlite($out, function ($s) use (&$lines) { $lines[] = $s; });
t(is_dir($out) && $sum['files'] === count(DB_MODULES) && $sum['source'] === ($mysql ? 'mysql' : 'sqlite'), 'Export: Ordner angelegt, je Modul eine Datei, Quelle ' . $sum['source']);
t(!$leftovers(), 'Export: kein Bau-Ordner übrig (Bau unter .NAME.tmp-…, dann umbenannt)');
t((fileperms($out) & 0777) === 0700 && (fileperms($out . '/db') & 0777) === 0700, 'Export: Ordner 0700');
$files = glob($out . '/db/*.sqlite') ?: [];
$okNames = count($files) === count(DB_MODULES);
foreach (DB_MODULES as $m => $def) $okNames = $okNames && count(preg_grep('#/' . preg_quote($def['file'], '#') . '_[0-9a-f]{24}\.sqlite$#', $files)) === 1;
t($okNames, 'Export: Dateinamen wie die Webseite (modul_<zufall>.sqlite), nicht erratbar');
t(array_reduce($files, fn($c, $f) => $c && (fileperms($f) & 0777) === 0600, true) && !glob($out . '/db/*-wal') && !glob($out . '/db/*-journal'), 'Export: Dateien 0600, kein WAL/Journal übrig (eine Datei je Modul)');
$allOk = true; $countOk = true; $why = '';
foreach (DB_MODULES as $m => $def) {
    $f = preg_grep('#/' . preg_quote($def['file'], '#') . '_#', $files);
    $p = new PDO('sqlite:' . reset($f), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $allOk = $allOk && $p->query('PRAGMA integrity_check')->fetchColumn() === 'ok';
    foreach ($srcCounts[$m] ?? [] as $tbl => $cnt) {
        $got = (int)$p->query('SELECT COUNT(*) FROM "' . $tbl . '"')->fetchColumn();
        if ($got !== $cnt) { $countOk = false; $why .= " $m/$tbl $got≠$cnt"; }
    }
    if ($m === 'site') {
        $siteFile = reset($f);
        $uv = (int)$p->query('PRAGMA user_version')->fetchColumn();
        $users = $p->query('SELECT username, display_name FROM users ORDER BY username')->fetchAll(PDO::FETCH_KEY_PAIR);
        $setRow = $p->query("SELECT value, zz_extra FROM settings WHERE key = 'zz_export'")->fetch(PDO::FETCH_ASSOC);
        $rest = $p->query('SELECT a, b FROM zz_rest ORDER BY a')->fetchAll(PDO::FETCH_NUM);
    }
    $p = null;
}
t($allOk, 'Export: PRAGMA integrity_check = ok in jeder Datei');
t($countOk && $sum['rows'] === array_sum(array_map('array_sum', $srcCounts)), 'Export: Zeilen je Tabelle gleich der Quelle' . $why);
t($uv === SITE_SCHEMA_VERSION, 'Export: Schema-Version (user_version) der Webseite gesetzt');
t(($users['anna'] ?? '') === 'Anna „Ä“ 🦊' && count($users) >= 3, 'Export: Inhalte unverändert (Umlaute, Emoji)');
t(($setRow['value'] ?? '') === "Zeile1\nZeile2 'quote' \"dq\"" && ($setRow['zz_extra'] ?? '') === 'mehr', 'Export: unbekannte Spalte samt Wert übernommen');
t(($rest ?? []) == [[1, 'eins'], [2, null]], 'Export: unbekannte Tabelle samt Zeilen übernommen (NULL bleibt NULL)');
t(json_decode((string)@file_get_contents($out . '/json/zz_export.json'), true) === ['a' => 1, 'ü' => 'ß'] && is_file($out . '/archive/zz/alt.json') && $sum['docs'] >= 2,
  'Export: JSON-Dokumente (json/, archive/) dabei');
t(is_file($out . '/LIESMICH.txt') && str_contains((string)file_get_contents($out . '/LIESMICH.txt'), 'php tools/db.php use sqlite'), 'Export: LIESMICH mit Notfall-Anleitung');
t((is_file($cfgFile) ? hash_file('sha256', $cfgFile) : 'fehlt') === $cfgBefore && db_driver() === $drvBefore, 'Export: schaltet nicht um (data/config.php und Treiber unverändert)');
t((int)$site->query('SELECT COUNT(*) FROM users')->fetchColumn() === $srcCounts['site']['users'] && setting('zz_export') !== '', 'Export: laufende Datenbank unverändert nutzbar');
if ($mysql) t(!$site->inTransaction() && (int)$site->rawQuery('SELECT @@in_transaction')->fetchColumn() === 0, 'Export: fester Lesestand (Snapshot) wieder beendet');

// ---------- nie überschreiben ----------
$liesBefore = hash_file('sha256', $out . '/LIESMICH.txt');
t(throws(fn() => db_export_sqlite($out), '/existiert schon/') && hash_file('sha256', $out . '/LIESMICH.txt') === $liesBefore && !$leftovers(), 'vorhandenes Ziel → Abbruch, nichts überschrieben');
file_put_contents($tmp . '/out/datei', 'x'); symlink($tmp . '/nirgends', $tmp . '/out/link');
t(throws(fn() => db_export_sqlite($tmp . '/out/datei'), '/existiert schon/') && file_get_contents($tmp . '/out/datei') === 'x', 'vorhandene Datei → Abbruch');
t(throws(fn() => db_export_sqlite($tmp . '/out/link'), '/existiert schon/') && !file_exists($tmp . '/nirgends'), 'Link (auch ins Leere) → Abbruch, Ziel des Links nicht angelegt');
t(throws(fn() => db_export_sqlite($tmp . '/fehlt/x'), '/fehlt/') && throws(fn() => db_export_sqlite(''), '/Zielordner/'), 'fehlender Elternordner / leerer Name → Abbruch');

// ---------- Abbruch mitten im Export hinterlässt nichts ----------
$k = 0;
t(throws(function () use ($tmp, &$k) { db_export_sqlite($tmp . '/out/abbruch', function ($s) use (&$k) { if (str_starts_with($s, '✔') && ++$k === 2) throw new RuntimeException('Testabbruch'); }); }, '/Testabbruch/')
  && !file_exists($tmp . '/out/abbruch') && !$leftovers(), 'Abbruch mittendrin → kein Ziel, Bau-Ordner gelöscht');
if ($mysql) t((int)db_get('calendar')->rawQuery('SELECT @@in_transaction')->fetchColumn() === 0, 'Abbruch: Snapshot der Quelle trotzdem beendet');

// ---------- Kopie ist direkt von der Webseite im SQLite-Modus nutzbar ----------
$boot = function (string $dataDir, array $cfg, string $body) use ($tmp, $root): string {
    $f = $tmp . '/boot-' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($f, "<?php\ndefine('DATA_DIR', " . var_export($dataDir, true) . ");\n\$GLOBALS['__db_cfg'] = " . var_export($cfg, true) . ";\n\$_SERVER['REMOTE_ADDR'] = '127.0.0.1';\n\$root = " . var_export($root, true) . ";\n" . $body);
    chmod($f, 0600);
    return $f;
};
$sqliteCfg = ['driver' => 'sqlite', 'host' => '127.0.0.1', 'port' => 3306, 'name' => '', 'user' => '', 'pass' => '', 'prefix' => '', 'socket' => ''];
$f = $boot($out, $sqliteCfg, 'require $root . "/inc/core/pages.php"; echo json_encode([db_driver(), (int)site_db()->query("SELECT COUNT(*) FROM users")->fetchColumn(), setting("zz_export"), load_json(DATA_DIR . "/json/zz_export.json", null), basename(site_db_file()), db_check(site_db())]);');
exec('php ' . escapeshellarg($f) . ' 2>&1', $o, $rc);
$r = json_decode(implode("\n", $o), true);
t($rc === 0 && is_array($r) && $r[0] === 'sqlite' && $r[1] === $srcCounts['site']['users'] && $r[2] === "Zeile1\nZeile2 'quote' \"dq\"" && $r[3] === ['a' => 1, 'ü' => 'ß']
  && $r[4] === basename($siteFile) && $r[5] === [], 'Webseite startet im SQLite-Modus aus der Kopie (Benutzer, Einstellung, Dokument, gleiche Datei, db_check ok)' . ($rc ? ' – ' . implode(' ', $o) : ''));
t(count(glob($out . '/db/*.sqlite') ?: []) === count(DB_MODULES), 'Webseite legt beim Start keine zweite Datei an (findet die Kopie)');

// ---------- Kommandozeile ----------
$cli = function (string ...$a) use ($boot, $root): array {
    $f = $boot(DATA_DIR, db_config(), '$argv = ' . var_export(array_merge(['db.php'], $a), true) . '; $argc = count($argv); require $root . "/tools/db.php";');
    $o = []; exec('php ' . escapeshellarg($f) . ' 2>&1', $o, $rc); @unlink($f);
    return [$rc, implode("\n", $o)];
};
[$rc, $o] = $cli('export-sqlite', $tmp . '/out/cli');
t($rc === 0 && str_contains($o, 'Fertig: ' . count(DB_MODULES) . ' SQLite-Dateien') && is_dir($tmp . '/out/cli/db'), 'CLI export-sqlite: Rückgabe 0, Zusammenfassung');
[$rc, $o] = $cli('export-sqlite', $tmp . '/out/cli');
t($rc !== 0 && str_contains($o, 'existiert schon'), 'CLI: vorhandenes Ziel → Rückgabe ≠ 0');
[$rc, $o] = $cli('export-sqlite');
t($rc !== 0 && str_contains($o, 'Aufruf:'), 'CLI: ohne Ordner → Rückgabe ≠ 0 mit Hinweis');
t((is_file($cfgFile) ? hash_file('sha256', $cfgFile) : 'fehlt') === $cfgBefore, 'CLI: data/config.php unverändert');

// ---------- aufräumen ----------
if ($mysql) { $site->rawExec('DROP TABLE IF EXISTS `' . $site->globalPrefix . 'zz_rest`'); }
foreach (glob($tmp . '/boot-*.php') ?: [] as $f) unlink($f);
@unlink($tmp . '/out/link');
db_export_rmtree($tmp);
echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
