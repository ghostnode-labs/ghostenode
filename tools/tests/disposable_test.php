<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 9.6 „Wegwerf-E-Mail-Sperre“ (inc/modules/disposable.php, Haken in acc_register/acc_create_from_discord, inc/admin/dsp_tab.php) – nur Testdaten.
 *   php tools/tests/disposable_test.php          (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/disposable_test.php   (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * DNS wird nie abgefragt (MX über einen Mock-Callback). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndsp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
file_put_contents($tmp . '/list.txt', "# Test\nwegwerf.test\n\nMAIL.Spam.example\nbad domain\n");
define('DSP_LIST_FILE', $tmp . '/list.txt');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/disposable.php';
require_once __DIR__ . '/../../inc/core/accounts.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "== Wegwerf-Mails ($engine)\n";
acc_schema();

// Liste und Normalisierung
t(array_keys(dsp_builtin()) === ['wegwerf.test', 'mail.spam.example'], 'Liste: Kommentare, Leerzeilen, ungültige Zeilen ignoriert, klein geschrieben');
t(dsp_norm_domain(' @Foo.Example. ') === 'foo.example' && dsp_norm_domain('a b.de') === '' && dsp_norm_domain('x') === '' && dsp_norm_domain('a/b.de') === '', 'Domain normalisieren');
t(dsp_email_domain('Jo@Wegwerf.TEST') === 'wegwerf.test' && dsp_email_domain('keine-adresse') === '', 'Domain der Adresse');
$real = (function () { $f = __DIR__ . '/../../inc/data/disposable-domains.txt'; return is_file($f) && count(array_filter(file($f), fn($l) => trim($l) !== '' && $l[0] !== '#')) > 1000; })();
t($real, 'mitgelieferte Liste vorhanden (> 1000 Domains)');

// Sperre ohne MX
$no = fn(string $d) => [];
t(dsp_check_email('a@wegwerf.test', false) === DSP_MSG, 'gelistete Domain gesperrt');
t(dsp_check_email('a@sub.wegwerf.test', false) === DSP_MSG, 'Subdomain einer gelisteten Domain gesperrt');
t(dsp_check_email('a@gmail.com', false) === '' && dsp_check_email('', false) === '' && dsp_check_email('ohne', false) === '', 'normale/leere Adresse erlaubt');
// Eigene Listen
dsp_save_custom("eigen.example\nEIGEN2.example, x y", "wegwerf.test", true, true);
t(dsp_check_email('a@eigen.example', false) === DSP_MSG && dsp_check_email('a@eigen2.example', false) === DSP_MSG, 'eigene Sperrliste');
t(dsp_check_email('a@wegwerf.test', false) === '', 'Ausnahme schlägt mitgelieferte Liste');
t(array_keys(dsp_custom()['deny']) === ['eigen.example', 'eigen2.example'], 'ungültige Einträge nicht gespeichert');
// MX
$mxBad = fn(string $d) => ['mx1.mail.spam.example'];
$mxOk = fn(string $d) => ['mx.gmail.com'];
t(dsp_check_email('a@harmlos.example', $mxBad) === DSP_MSG, 'MX-Rechner auf der Liste → gesperrt');
t(dsp_check_email('a@harmlos.example', $mxOk) === '', 'MX unauffällig → erlaubt');
dsp_save_custom('', '', true, false);
t(dsp_check_email('a@harmlos.example', $mxBad) === '', 'MX-Prüfung abgeschaltet');
dsp_save_custom('', '', true, true);
t(dsp_check_email('a@harmlos.example', fn($d) => throw new RuntimeException('dns')) === '', 'DNS-Fehler → nicht sperren');
// Schalter aus
dsp_save_custom('', '', false, true);
t(dsp_check_email('a@wegwerf.test', false) === '' && !dsp_email_listed('a@wegwerf.test'), 'Sperre aus → nichts gesperrt');
dsp_save_custom('', '', true, true);
t(dsp_email_listed('a@wegwerf.test') && !dsp_email_listed('a@gmail.com'), 'dsp_email_listed (ohne DNS)');

// Haken in der Registrierung (ohne DNS: MX aus)
dsp_save_custom('', '', true, false);
$tag = bin2hex(random_bytes(3));
$db = site_db();
$db->prepare('INSERT INTO roles (name, color) VALUES (?, ?)')->execute(['DspT' . $tag, '#ff8800']); $role = (int)$db->lastInsertId();
set_setting('reg_mode', 'open'); set_setting('reg_role', (string)$role);
$in = fn(string $name, string $mail) => ['username' => $name, 'password' => 'Test-Passwort-123!x', 'password2' => 'Test-Passwort-123!x', 'accept' => 1, 'email' => $mail, 't' => time() - 10, 'website' => ''];
$r1 = acc_register($in('dsp1' . $tag, 'x@wegwerf.test'));
t($r1 === DSP_MSG, 'Registrierung mit Wegwerf-Adresse abgelehnt');
$st = $db->prepare('SELECT COUNT(*) FROM users WHERE username = ?'); $st->execute(['dsp1' . $tag]);
t((int)$st->fetchColumn() === 0, 'dabei kein Konto angelegt');
$r2 = acc_register($in('dsp2' . $tag, 'x@gmail.com'));
t(is_array($r2) && $r2['email'] === 'x@gmail.com', 'Registrierung mit normaler Adresse klappt');
dsp_save_custom('', 'wegwerf.test', true, false);
$r3 = acc_register($in('dsp3' . $tag, 'y@wegwerf.test'));
t(is_array($r3), 'Registrierung mit Wegwerf-Adresse auf der Ausnahmeliste klappt');
dsp_save_custom('', '', true, false);
// bestehendes Konto bleibt unberührt, wird aber in der Liste erkannt
t(dsp_email_listed((string)user_load((int)$r3['id'])['email']) && (int)user_load((int)$r3['id'])['active'] === 1, 'bestehendes Konto bleibt aktiv, Hinweis „gelistet“');
// Discord: Wegwerf-Adresse wird nicht übernommen, Konto trotzdem angelegt
$d = acc_create_from_discord(['id' => '123' . random_int(1000, 9999), 'username' => 'dspdisc' . $tag, 'verified' => true, 'email' => 'q@wegwerf.test']);
t(is_array($d) && (string)user_load((int)$d['id'])['email'] === '', 'Discord-Anmeldung: Wegwerf-Adresse nicht übernommen, Konto angelegt');

// Verwaltung: Rechte und Anzeige
require __DIR__ . '/../../inc/admin/dsp_tab.php';
t(DSP_ADMIN_TABS['disposable'][2] === 'users.manage' && DSP_ADMIN_ACTIONS['dsp_save'] === 'users.manage', 'Admin-Tab/Aktion verlangen users.manage');
$msg = admin_dsp_post('dsp_save', ['deny' => "neu.example\nUNGÜLTIG ding", 'allow' => '', 'on' => '1']);
t($msg === 'Gespeichert.' && isset(dsp_custom()['deny']['neu.example']) && !dsp_mx_enabled(), 'Admin speichern (MX-Haken nicht gesetzt → aus)');
$caught = false; try { admin_dsp_post('xx', []); } catch (InvalidArgumentException $e) { $caught = true; }
t($caught, 'unbekannte Aktion abgelehnt');
$_GET['probe'] = 'x@wegwerf.test';
ob_start(); admin_dsp_view(); $html = ob_get_clean();
t(strpos($html, 'Gesperrt') !== false && strpos($html, '<script') === false, 'Ansicht zeigt Prüfung, keine Inline-Skripte');

echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
