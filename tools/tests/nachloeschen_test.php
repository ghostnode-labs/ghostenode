<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Lösch-Protokoll / Nachlöschlauf: nach einer Rückspielung wird ein gelöschtes Konto erneut gelöscht, ein neues mit derselben Nummer nie.
 *   php tools/tests/nachloeschen_test.php        (SQLite)      php tools/ci/my.php tools/tests/nachloeschen_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnnl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/konto_loeschen.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";

auth_create('chefin', 'Sehr-Langes-Passwort-1!', 1, 'Chefin');
site_db()->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['NL']); $role = (int)site_db()->lastInsertId();
$uid = auth_create('weg', 'Sehr-Langes-Passwort-1!', $role, 'Weg');
$other = auth_create('bleibt', 'Sehr-Langes-Passwort-1!', $role, 'Bleibt');
$seit = (string)user_load($uid)['created_at'];
$row = site_db()->query('SELECT * FROM users WHERE id = ' . (int)$uid)->fetch(PDO::FETCH_ASSOC);
konto_loeschen(user_load($uid));
t(user_load($uid) === null, 'Konto gelöscht');
$e = kl_protokoll_lesen();
t(count($e) === 1 && $e[0]['uid'] === $uid && $e[0]['seit'] === $seit, 'Löschung steht im Protokoll');
$files = glob(kl_protokoll_dir() . '/*');
t(!str_contains(implode(' ', $files) . file_get_contents($files[0]), 'weg'), 'nur Nummer und Zeitpunkte');
t(kl_nachloeschen()['gefunden'] === [], 'nichts zurückgekommen → nichts zu tun');

/** „Rückspielung“: die alte Zeile wieder einfügen */
$einspielen = function (array $r) {
    $cols = array_keys($r);
    site_db()->prepare('INSERT INTO users (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($r));
};
$einspielen($row);
$p = kl_nachloeschen(true);
t($p['gefunden'] === [$uid] && $p['geloescht'] === [] && user_load($uid) !== null, 'Prüflauf meldet nur');
$r = kl_nachloeschen();
t($r['geloescht'] === [$uid] && $r['offen'] === [] && user_load($uid) === null, 'wieder aufgetauchtes Konto erneut gelöscht');
t(user_load($other) !== null, 'anderes Konto unberührt');

$neu = $row; $neu['username'] = 'jemandneues'; $neu['created_at'] = '2031-01-01 00:00:00';
$einspielen($neu);
t(kl_nachloeschen()['gefunden'] === [] && user_load($uid) !== null, 'neues Konto mit derselben Nummer bleibt');
t(auth_users_hwm() >= $uid, 'Nummern bleiben vergeben');
site_db()->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);

// Kommandozeile: Kopie außerhalb der Webseite zurückholen (data/ wurde beim Zurückspielen ersetzt)
$zeilen = implode('', array_map(fn($x) => "{$x['uid']}\t{$x['zeit']}\t{$x['seit']}\n", kl_protokoll_lesen()));
foreach (glob(kl_protokoll_dir() . '/*') as $f) unlink($f);
t(kl_protokoll_lesen() === [], 'Protokoll in data/ weg');
$run = function (string $args, string $in) use ($root, $tmp) {
    $code = (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . ';' : '') . 'define("DATA_DIR", ' . var_export($tmp . '/data', true) . '); $argv = array_merge(["x"], ' . var_export(explode(' ', $args), true) . '); require ' . var_export($root . '/tools/loeschprotokoll.php', true) . ';';
    $p = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $io);
    fwrite($io[0], $in); fclose($io[0]); $out = stream_get_contents($io[1]); $err = stream_get_contents($io[2]); $rc = proc_close($p);
    return [$rc, $out, $err];
};
$einspielen($row);
[$rc, $out, $err] = $run('abgleich --tage=21', $zeilen . "1;rm\tx\ty\n");
t($rc === 0 && $out === $zeilen && count(kl_protokoll_lesen()) >= 1, 'abgleich übernimmt die Kopie, Unsinn nicht ' . $err);
[$rc, $out, $err] = $run('anwenden', '');
t($rc === 0 && str_contains($out, 'erneut gelöscht: 1') && user_load($uid) === null, 'anwenden über die Kommandozeile: ' . trim($out . $err));

// Frist: Server/Cloud-Tage + eigene Backups der Webseite + 7, mindestens 100 Tage
$leer = function () { foreach (glob(kl_protokoll_dir() . '/*') ?: [] as $f) unlink($f); };
t(kl_protokoll_frist(14) === 100 && kl_protokoll_frist(200) === 200 + 7 + 7, 'Frist: mindestens 100, sonst Server + Webseite + 7');
set_setting('backup_keep', '60'); set_setting('task_backup_every', '10080');
t(kl_protokoll_frist(14) === 14 + 420 + 7, 'wöchentliche Webseiten-Backups verlängern die Frist');
set_setting('backup_keep', '7'); set_setting('task_backup_every', '1440');
@mkdir(DATA_DIR . '/backups', 0700, true); $altzip = DATA_DIR . '/backups/auto_alt_probe.zip'; file_put_contents($altzip, 'x'); touch($altzip, time() - 300 * 86400 + 60);
t(kl_protokoll_frist(14) === 14 + 300 + 7, 'ein altes vorhandenes Webseiten-Backup verlängert die Frist'); unlink($altzip);
$altzip = DATA_DIR . '/backups/auto_' . date('Y-m-d', time() - 300 * 86400) . '_0300.zip'; file_put_contents($altzip, 'x');
t(kl_protokoll_frist(14) >= 14 + 300 + 7, '… auch wenn die Datei frisch kopiert wurde (Datum im Namen)'); unlink($altzip);
$leer(); kl_protokoll_schreiben(77, '2020-01-01 00:00:00', time() - 99 * 86400); kl_protokoll_schreiben(78, '2020-01-01 00:00:00', time() - 101 * 86400);
[$rc, $out] = $run('abgleich --tage=21', '');
t(preg_match('/^77\t/m', $out) && !preg_match('/^78\t/m', $out) && !glob(kl_protokoll_dir() . '/78-*'), '22 Tage alt bleibt, erst nach 100 Tagen weg: ' . trim($out));

// unplausible Angaben
$leer(); $j = time();
foreach ([[9999999999, '2020-01-01 00:00:00', $j], [2147483648, '2020-01-01 00:00:00', $j], [5, '2024-01-01 00:00:00', strtotime('2023-12-01')],
    [5, '2020-01-01 00:00:00', $j + 3 * 86400], [5, '', $j], [5, '2024-01-01', $j], [5, '2024-99-99 00:00:00', $j]] as [$u, $s, $z]) t(!kl_protokoll_schreiben($u, $s, $z), "abgelehnt: #$u $s $z");
t(kl_protokoll_lesen() === [], 'nichts davon gespeichert');
kl_protokoll_schreiben(5, '2024-01-01 00:00:00'); $f = glob(kl_protokoll_dir() . '/5-*')[0];
clearstatcache(); t((fileperms($f) & 0777) === 0600 && (fileperms(dirname($f)) & 0777) === 0700, 'Rechte 0600 / 0700');

// data/loeschprotokoll nicht beschreibbar (hier: eine Datei an der Stelle des Ordners): Code 1, aber die Vereinigung kommt heraus
$leer(); rmdir(kl_protokoll_dir()); touch(kl_protokoll_dir());
$z2 = "5\t$j\t2023-01-01 00:00:00\n6\t$j\t2023-02-01 00:00:00\n";
[$rc, $out, $err] = $run('abgleich --tage=21', $z2);
t($rc === 1 && $out === $z2 && str_contains($err, 'nicht beschreibbar'), 'nicht beschreibbar: Code 1, alle Zeilen ausgegeben');
// anwenden nimmt die Kopie von außen, auch wenn data/ nichts hat
$einspielen($row);
[$rc, $out, $err] = $run('anwenden', "$uid\t$j\t{$row['created_at']}\n");
t($rc === 1 && user_load($uid) !== null && str_contains($out, 'noch offen: 1 (#' . $uid . ')'), 'nicht beschreibbar: Konto bleibt und wird als noch offen gemeldet');
unlink(kl_protokoll_dir());
[$rc, $out, $err] = $run('anwenden', "$uid\t$j\t{$row['created_at']}\n");
t($rc === 0 && user_load($uid) === null, 'anwenden mit Zeilen der Kopie: ' . trim($out . $err));
$leer(); rmdir(kl_protokoll_dir());
t(!kl_protokoll_schreiben(5, 'kein Datum') && !kl_protokoll_schreiben(0, '2020-01-01 00:00:00'), 'ungültige Angaben abgelehnt');

exec('rm -rf ' . escapeshellarg($tmp));
ob_end_flush();
echo "\n" . ($fails ? "$fails von $n fehlgeschlagen" : "$n Prüfungen, alle bestanden") . "\n";
exit($fails ? 1 : 0);
