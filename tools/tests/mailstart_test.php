<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Startseite einer zweiten Mail-Domain (mailstart.php, inc/modules/mailstart.php) und Vorauswahl der Domain bei „Postfach anlegen“
 * (me.php, inc/admin/mailreg_tab.php). Nur Attrappen: Wegwerf-Ordner, erfundene Konten, keine Mailcow-API.
 *   php tools/tests/mailstart_test.php                  (SQLite)
 *   php tools/ci/my.php tools/tests/mailstart_test.php  (MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmst-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('INBOX_SUPERUSERS_FILE', $tmp . '/superusers');
define('SV_SUPERUSERS_FILE', $tmp . '/sv-superusers');
define('MCOW_ENV_FILE', $tmp . '/mailcow.env');
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/me.php';
require __DIR__ . '/_2fa.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/core/accounts.php';
require __DIR__ . '/../../inc/modules/bans.php';
require __DIR__ . '/../../inc/admin/mailreg_tab.php';
require __DIR__ . '/../../inc/modules/mailstart.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$root = dirname(__DIR__, 2);
acc_schema();
$srv = ['GN_MAILSTART_DOMAIN' => 'zweit.example', 'GN_MAILSTART_SITE' => 'https://example.org'];

// ---------- Aufruf nur über den nginx-Block ----------
t(mst_request($srv) === ['zweit.example', 'https://example.org'], 'Werte aus dem nginx-Block');
t(mst_request([]) === null && mst_request(['HTTP_GN_MAILSTART_DOMAIN' => 'zweit.example', 'HTTP_HOST' => 'zweit.example']) === null, 'ohne FastCGI-Werte (auch mit Kopfzeilen) → 404');
t(mst_request(['GN_MAILSTART_DOMAIN' => '"><b>', 'GN_MAILSTART_SITE' => 'https://example.org']) === null && mst_request(['GN_MAILSTART_DOMAIN' => 'zweit.example', 'GN_MAILSTART_SITE' => 'javascript:1']) === null, 'ungültige Werte → 404');

// ---------- ohne Mailcow ----------
$html = mst_html('zweit.example', 'https://example.org');
t(!str_contains($html, '>Anmelden<') && !str_contains($html, 'Postfach anlegen') && str_contains($html, '>zweit.example</h1>'), 'ohne Mailcow: nur Verweise, keine Knöpfe');

set_setting('inbox_domain', 'post.example.org'); set_setting('mail_domain', 'example.org');
$KEY = 'k-' . bin2hex(random_bytes(16));
file_put_contents(MCOW_ENV_FILE, "MCOW_API_URL='http://127.0.0.1:18097'\nMCOW_API_KEY='$KEY'\nMCOW_HOST='mail.example.org'\n"); mcow_env(true);

// ---------- Domain nicht freigegeben / freigegeben / aus ----------
$html = mst_html('zweit.example', 'https://example.org');
t(str_contains($html, '<a class="btn main" href="https://mail.example.org/SOGo/">Anmelden</a>') && !str_contains($html, 'Postfach anlegen'), 'Domain nicht freigegeben: Anmelden bleibt, „Postfach anlegen“ fehlt');
set_setting('mailreg_domains', 'example.org, zweit.example');
$html = mst_html('zweit.example', 'https://example.org');
t(str_contains($html, 'href="https://example.org/me.php?tab=ghostmail&amp;domain=zweit.example">Postfach anlegen</a>'), 'freigegeben: „Postfach anlegen“ auf der Hauptseite, Domain vorausgewählt');
foreach (['href="https://example.org/me.php?tab=ghostmail">Mail-Programm einrichten<', 'href="https://example.org/impressum.php"', 'href="https://example.org/datenschutz.php"'] as $x) t(str_contains($html, $x), 'Verweis: ' . $x);
t(!preg_match('/<(script|form|input|iframe)\b|\bon[a-z]+=|style=/i', $html), 'keine Eingaben, kein Skript, kein Inline-Stil');
preg_match_all('/(?:src|<link[^>]*href)="([^"]*)"/', $html, $m);
t($m[1] !== [] && !array_filter($m[1], fn($u) => !preg_match('#^/(start\.css|bild\.svg)$#', $u)), 'geladene Dateien nur die eigenen festen');
t(!str_contains($html, $KEY), 'kein Schlüssel in der Seite');
set_setting('mailreg_enabled', '0');
$html = mst_html('zweit.example', 'https://example.org');
t(!str_contains($html, 'Postfach anlegen') && str_contains($html, '>Anmelden<') && str_contains($html, 'Mail-Programm einrichten'), 'Registrierung aus: „Postfach anlegen“ fehlt, Rest bleibt');
set_setting('mailreg_enabled', '1');

$src = file_get_contents($root . '/mailstart.php');
t(str_contains($src, "default-src 'none'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'") && str_contains($src, 'nosniff')
    && !preg_match('/session_start|auth_session|current_user|setcookie/', $src . file_get_contents($root . '/inc/modules/mailstart.php')), 'strenge CSP, keine Sitzung, keine Cookies');
$css = file_get_contents($root . '/assets/css/mailstart.css');
t(str_contains($css, 'min-height: 44px') && !preg_match('/font-size:\s*\.[0-6]/', $css), 'Knöpfe 44 px, Text ≥ 12 px');

// ---------- Vorauswahl ----------
$uid = auth_create('anna' . bin2hex(random_bytes(2)), 'Test-Passwort-123!', 1, 'Anna');
test_2fa_account($uid);
$u = user_load($uid);
$sel = fn(string $d) => preg_match_all('/<option value="([^"]+)" selected/', mrg_me_html($u, null, $d), $mm) ? $mm[1] : [];
t($sel('zweit.example') === ['zweit.example'] && $sel('ZWEIT.example') === ['zweit.example'], 'freigegebene Domain vorausgewählt');
t($sel('fremd.example') === [] && $sel('"><script>') === [] && !str_contains(mrg_me_html($u, null, 'fremd.example'), 'fremd.example'), 'nicht freigegebene Domain: keine Vorauswahl, nie ausgegeben');

// ---------- Rücksprung nach dem Login ----------
$me = file_get_contents($root . '/me.php');
t(str_contains($me, "'?tab=ghostmail'") && str_contains($me, 'rawurlencode($next)') && str_contains($me, 'mrg_me_html($me, null,'), 'me.php: Rücksprung auf die Registrierung samt Domain');
preg_match('/function safe_next\(.*?\n}/s', file_get_contents($root . '/admin.php'), $f); eval($f[0]);
t(safe_next('me.php?tab=ghostmail&domain=zweit-x.example') === 'me.php?tab=ghostmail&domain=zweit-x.example', 'Login nimmt den Rücksprung an');
t(safe_next('https://boese.example/') === 'admin.php' && safe_next('//boese.example') === 'admin.php' && safe_next('me.php/../x') === 'admin.php', 'nur interne Rücksprungziele');

echo "\n" . ($n - $fails) . "/$n bestanden (" . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
exit($fails ? 1 : 0);
