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

kl_protokoll_schreiben(77, '2020-01-01 00:00:00', time() - 30 * 86400);
[$rc, $out] = $run('abgleich --tage=21', '');
t(!str_contains($out, "77\t") && !glob(kl_protokoll_dir() . '/77-*'), 'nach Ablauf der Frist entfernt');
t(!kl_protokoll_schreiben(5, 'kein Datum') && !kl_protokoll_schreiben(0, '2020-01-01 00:00:00'), 'ungültige Angaben abgelehnt');

exec('rm -rf ' . escapeshellarg($tmp));
ob_end_flush();
echo "\n" . ($fails ? "$fails von $n fehlgeschlagen" : "$n Prüfungen, alle bestanden") . "\n";
exit($fails ? 1 : 0);
