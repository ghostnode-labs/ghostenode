<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 🔐 Login-IP auf der Webseiten-Seite (auth_login_ip_gate() in inc/core/auth.php, Einbindung in admin.php).
 * nginx setzt auf der Login-IP „X-GN-Login-IP: 1“ (Root-Script, Block „gn-loginip“, Tests: tools/tests/loginip_root_test.sh).
 * Dort gilt: nur Anmeldung + weitere Faktoren für eine App-Anmeldung (next = oauth.php?…), nie Zentrale/Registrierung/Einladung/Einrichtung.
 *   php tools/tests/loginip_test.php                 (SQLite)
 *   php my.php tools/tests/loginip_test.php          (gleiche Tests gegen ein lokales Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnlip-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();   // Schema wie auf der Webseite (beide Datenbanken)

$app = 'oauth.php?r=authorize&response_type=code&client_id=gn-vrcnexus&redirect_uri=http%3A%2F%2F127.0.0.1%3A49152%2Fcallback&state=abc&code_challenge=x-_y';
$L = ['HTTP_X_GN_LOGIN_IP' => '1'];
$g = fn(array $s, string $next, bool $conf = true, bool $in = false, bool $reg = false) => auth_login_ip_gate($s, $next, $conf, $in, $reg);

// ---- Haupt-Adresse (kein Kopf): nichts ändert sich
t($g([], 'admin.php') === '' && $g([], $app, true, true) === '' && $g([], 'admin.php', false) === '' && $g([], 'admin.php', true, false, true) === '', "Haupt-Adresse: alles wie bisher ($engine)");
t($g(['HTTP_X_GN_LOGIN_IP' => ''], 'admin.php', true, true) === '', 'leerer Kopf zählt nicht');

// ---- Login-IP
t($g($L, $app) === '', 'Login-IP: Anmeldeformular für eine App-Anmeldung');
t($g($L, $app, true, true) === 'redirect', 'Login-IP: schon angemeldet → zurück zur App-Anmeldung (nie die Zentrale)');
t($g($L, 'admin.php', true, true) === 'deny' && $g($L, 'admin.php') === 'deny', 'Login-IP: Zentrale (next = admin.php) → 404, angemeldet oder nicht');
t($g($L, 'dashboard.php', true, true) === 'deny' && $g($L, 'oauth.php', true, true) === 'deny' && $g($L, 'xoauth.php?r=1') === 'deny', 'Login-IP: andere Ziele / oauth.php ohne Anfrage → 404');
t($g($L, $app, true, false, true) === 'deny', 'Login-IP: Registrierung/Einladung → 404');
t($g($L, $app, false) === 'deny', 'Login-IP: Ersteinrichtung → 404');
t($g(['HTTP_X_GN_LOGIN_IP' => 'irgendwas'], 'admin.php', true, true) === 'deny', 'jeder nicht leere Kopf schränkt ein (gefälscht auf der Haupt-Adresse: nur weniger, nie mehr)');

// ---- Einbindung in admin.php: vor dem ersten Formular-/Login-Zweig, mit exit
$adm = (string)file_get_contents(dirname(__DIR__, 2) . '/admin.php');
$p = strpos($adm, 'switch (auth_login_ip_gate($_SERVER, $next, $configured, is_logged_in(),');
t($p !== false && $p < strpos($adm, 'if (!$configured) {') && $p > strpos($adm, '$next = safe_next('), 'admin.php: Prüfung nach safe_next, vor Einrichtung/Login/Registrierung');
$blk = substr($adm, (int)$p, 600);
t(strpos($blk, "case 'redirect': header('Cache-Control: no-store'); header('Location: ' . \$next); exit;") !== false && strpos($blk, "case 'deny': http_response_code(404);") !== false && substr_count($blk, 'exit') >= 2, 'admin.php: Weiterleitung bzw. 404 beenden die Seite');
t(strpos($blk, "isset(\$_GET['signup']) || isset(\$_POST['signup']) || isset(\$_GET['invite']) || isset(\$_POST['invite'])") !== false, 'admin.php: Registrierung und Einladung (GET + POST) erkannt');


// ---- Weiterleitungen ohne Rücksprung (Abbrechen, zu viele Codes, Bann)
$u = fn(array $s, string $url, string $next) => auth_login_ip_url($s, $url, $next);
t($u([], 'admin.php', $app) === 'admin.php' && $u([], 'bann.php', $app) === 'bann.php', 'Haupt-Adresse: Weiterleitungen unverändert');
t($u($L, 'admin.php', $app) === 'admin.php?next=' . urlencode($app), 'Login-IP: Abbrechen behält next=oauth.php…');
t($u($L, 'admin.php?error=Zu+viele', $app) === 'admin.php?error=Zu+viele&next=' . urlencode($app), 'Login-IP: zu viele Codes behält next (an vorhandene Anfrage angehängt)');
t($u($L, 'admin.php?next=x.php', $app) === 'admin.php?next=x.php', 'Login-IP: vorhandenes next bleibt (admin.php prüft dann selbst)');
t($u($L, 'bann.php', $app) === '' && $u($L, 'dashboard.php', $app) === '', 'Login-IP: bann.php u. a. → kurze Seite „Fenster schließen“');
t($u($L, 'admin.php', 'admin.php') === '', 'Login-IP ohne App-Anmeldung → kurze Seite');
t(substr_count($adm, "\$lip_go('admin.php')") === 1 && substr_count($adm, "\$lip_go('admin.php?error=") === 1 && substr_count($adm, "\$lip_go('bann.php')") === 1
    && strpos($adm, "header('Location: bann.php')") === false && strpos($adm, 'Bitte dieses Fenster schließen und die Anmeldung in der App neu starten.') !== false, 'admin.php: Abbrechen, zu viele Codes und Bann über $lip_go');

// ---- webauthn.php: zweite Absicherung
$wa = (string)file_get_contents(dirname(__DIR__, 2) . '/webauthn.php');
$q = strpos($wa, "if ((string)(\$_SERVER['HTTP_X_GN_LOGIN_IP'] ?? '') !== '' && !in_array(\$a, ['login_options', 'login_finish'], true)) wn_out(");
t($q !== false && $q > strpos($wa, "\$a = (string)(\$_GET['a'] ?? '');") && $q < strpos($wa, "if (in_array(\$a, ['reg_options'"), 'webauthn.php: auf der Login-IP nur login_options/login_finish (vor allen Aktionen)');

foreach (array_reverse(glob($tmp . '/{,*/}{,.}*', GLOB_BRACE) ?: []) as $f) { if (basename($f) === '.' || basename($f) === '..') continue; is_dir($f) ? @rmdir($f) : @unlink($f); }
@rmdir($tmp . '/data'); @rmdir($tmp);
echo "\n$n Prüfungen, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
