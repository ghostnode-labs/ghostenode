<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 18+-Auszeit (Kinderschutz bei Inaktivität; inc/modules/auszeit18.php, auszeit18.php, assets/js/auszeit18.js, Einhängepunkte
 * v18_allowed / g18_gate_base / current_user). Standard 30 min AN ohne 2FA, AUS mit 2FA (freiwillig an); Einstellung 30–300 min, AUS nur mit
 * Bestätigung + 18+-Protokoll; nach Ablauf: kein 18+ (v18_allowed, Tor), Seite → Startseite, API → 403; Neuladen öffnet nie; nur das
 * Passwort öffnet, Fehlversuche zählen in die Login-Bremse; „Ich bin aktiv“ nur POST + CSRF + gedrosselt; Not-Aus bleibt vorrangig.
 * Nur Testkonten, Zeit simuliert, kein Netz außer dem lokalen Test-Server.
 *   php tools/tests/g18auszeit_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/g18auszeit_test.php (MySQL/MariaDB-Testdatenbank)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnaz-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['SCRIPT_NAME'] = '/regeln18.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/webauthn.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/ghost18.php';
require_once $root . '/inc/modules/auszeit18.php';
require_once $root . '/inc/modules/nexuscomm.php';
require_once __DIR__ . '/_csrf.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db(); acc_schema();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');

// ---------- Konten (alle mit Verified 18+ und NSFW an)
$PW = 'Test-Passwort-123!'; $TOTP = 'JBSWY3DPEHPK3PXP';   // nur Testwerte
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('azown' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['AZT' . $tag]); $R = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$R, 'vrcx.access']);
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$R, 'community.use']);   // Community (nexus.php) im HTTP-Teil
foreach ([G18_PERM, 'nsfw.browse'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$R, $p]);
$mkv = function (int $uid) use ($tag) {
    $va = 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")
        ->execute([$va, 'VR' . $uid, time(), time(), time(), time() + 86400 * 30]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
    return $va;
};
$W = auth_create('azw' . $tag, $PW, $R, 'Wim');   $mkv($W);   // ohne 2FA
$A = auth_create('aza' . $tag, $PW, $R, 'Anna');  $mkv($A);   // mit 2FA
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $A]);
$uW = user_load($W); $uA = user_load($A);
$now = time(); $GLOBALS['__az18_now'] = $now;
$as = function (int $uid, array $factors, int $since) { unset($_SESSION['az18']); $_SESSION['auth'] = ['uid' => $uid, 'factors' => $factors, 'sid' => 'sid' . $uid . '-' . $since, 'since' => $since]; };
$at = function (int $sec) use ($now) { $GLOBALS['__az18_now'] = $now + $sec; };
$evlog = fn(string $like) => (int)$db->query("SELECT COUNT(*) FROM event_log WHERE area = 'nsfw' AND nsfw = 1 AND action LIKE " . $db->quote('18+-Auszeit: ' . $like . '%'))->fetchColumn();

// ---------- 1. Standard: ohne 2FA AN (30 min), mit 2FA AUS
$as($W, ['password'], $now); $at(0);
t(az18_stored($W) === null && az18_minutes($uW) === 30, 'ohne 2FA: Standard AN, 30 Minuten');
$as($A, ['password', 'totp'], $now);
t(az18_minutes($uA) === 0, 'mit 2FA dieser Anmeldung: Standard AUS');
$as($A, ['password'], $now);
t(az18_minutes($uA) === 30, 'Konto mit 2FA, aber diese Anmeldung ohne zweiten Faktor: Standard AN (Schutz)');

// ---------- 2. Einstellung: 30–300, AUS nur mit Bestätigung, 18+-Protokoll
foreach (['29', '301', '0030x', '', '-5', '1000'] as $bad) t(throws(fn() => az18_parse($bad), '/30 Minuten bis 5 Stunden/'), 'Einstellung „' . $bad . '“ abgelehnt');
t(az18_parse('30') === 30 && az18_parse('300') === 300 && az18_parse('aus') === 0, 'Einstellung 30, 300 und „aus“ angenommen');
$as($W, ['password'], $now);
$a0 = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE '%Auszeit%'")->fetchColumn();
t(throws(fn() => az18_set($uW, 'aus', false), '/selbst verantwortlich, wenn ein Kind an deinen PC geht\. Standard ist: an\./') && az18_minutes($uW) === 30, 'AUS ohne Bestätigung abgelehnt (Warnungstext), bleibt an');
$e0 = $evlog('ausgeschaltet');
t(az18_set($uW, 'aus', true) === 0 && az18_minutes($uW) === 0 && $evlog('ausgeschaltet') === $e0 + 1, 'AUS mit Bestätigung → aus, im 18+-Protokoll');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE '%Auszeit%'")->fetchColumn() === $a0, 'allgemeines Audit ohne 18+-Text (nur „🔞 ***“)');
$e1 = $evlog('eingestellt');
t(az18_set($uW, '60', false) === 60 && az18_minutes($uW) === 60 && $evlog('eingestellt') === $e1 + 1, 'Ändern auf 60 min protokolliert');
az18_set($uW, '30', false);
$as($A, ['password', 'totp'], $now);
t(az18_set($uA, '45', false) === 45 && az18_minutes($uA) === 45, 'mit 2FA: freiwillig einschaltbar (45 min)');
set_setting(az18_key($A), '');

// ---------- 3. Ablauf (Zeit simuliert): 18+ zu, Neuladen öffnet nicht
$as($W, ['password'], $now); $at(0);
t(v18_allowed($uW) && botsso_verified18($uW) && !az18_blocked($W), 'frisch angemeldet: 18+ offen');
$at(29 * 60);
t(v18_allowed($uW) && !az18_blocked($W), 'nach 29 min ohne Aktivität: noch offen');
az18_eval($uW, true);   // Seitenaufruf einer 18+-Seite
$at(29 * 60 + 29 * 60);
t(v18_allowed($uW), 'Aktivität verlängert: 29 min nach dem letzten Aufruf noch offen');
$at(29 * 60 + 31 * 60);
$l0 = $evlog('gesperrt');
t(!v18_allowed($uW) && !botsso_verified18($uW) && az18_blocked($W) && !empty($_SESSION['az18']['lock']) && $evlog('gesperrt') === $l0 + 1, 'nach 31 min ohne Aktivität: gesperrt (v18_allowed/botsso_verified18 nein, 18+-Protokoll)');
t(g18_gate_base($uW) === 'auszeit' && str_contains(g18_reason_text('auszeit'), 'Passwort'), 'Ghost18-Tor: Grund „auszeit“');
$at(0);
t(az18_blocked($W) && !v18_allowed($uW), 'Neuladen/Zeit zurück öffnet nicht – Sperre bleibt in der Sitzung');
t(az18_eval($uW, true)['locked'] && az18_blocked($W), 'Aktivität (Seitenaufruf) öffnet nicht');
$keepW = $_SESSION;
$as($A, ['password', 'totp'], $now);
t(v18_allowed($uA) && v18_allowed($uW), 'andere Sitzung/anderes Konto unbeeinflusst');
$_SESSION = $keepW;
t(v18_allowed($uA), 'Sperre gilt nur für das Konto der Sitzung');
// Konto mit 2FA (Standard aus): läuft nie ab
$as($A, ['password', 'totp'], $now); $at(5 * 3600);
t(!az18_blocked($A) && v18_allowed($uA), 'mit 2FA (aus): auch nach 5 h nicht gesperrt');
// Startuhr = Anmeldung: lange angemeldet, nie auf 18+ → zu
$as($W, ['password'], $now - 3 * 3600); $at(0);
t(az18_blocked($W), 'Anmeldung vor 3 h, seither keine 18+-Aktivität → gesperrt (Uhr beginnt mit der Anmeldung)');
// 5 Stunden
az18_set($uW, '300', false);
$as($W, ['password'], $now); $at(299 * 60); t(!az18_blocked($W), '300 min: nach 299 min offen');
$at(301 * 60); t(az18_blocked($W), '300 min: nach 301 min gesperrt');
az18_set($uW, '30', false);

// ---------- 4. Wieder öffnen nur mit Passwort, Bremse
$as($W, ['password'], $now); $at(31 * 60); az18_blocked($W);
auth_clear_fails(); auth_account_clear($uW['username']);
$ipFails = function () use ($db) { $s = $db->prepare('SELECT count FROM login_attempts WHERE ip = ?'); $s->execute([client_ip()]); return (int)$s->fetchColumn(); };
$accFails = function () use ($db, $uW) { $s = $db->prepare('SELECT count FROM login_attempts WHERE ip = ?'); $s->execute([auth_acc_key($uW['username'])]); return (int)$s->fetchColumn(); };
$f0 = $evlog('Wieder öffnen fehlgeschlagen');
t(throws(fn() => az18_reopen($uW, 'falsch'), '/Passwort falsch/') && az18_blocked($W) && $ipFails() === 1 && $accFails() === 1 && $evlog('Wieder öffnen fehlgeschlagen') === $f0 + 1,
  'falsches Passwort: bleibt zu, zählt in die Login-Bremse (IP + Konto), 18+-Protokoll');
t(throws(fn() => az18_reopen($uW, ''), '/Passwort falsch/') && az18_blocked($W), 'leeres Passwort: bleibt zu');
$sidBefore = session_id(); $authBefore = $_SESSION['auth'];
az18_reopen($uW, $PW);
t(!az18_blocked($W) && v18_allowed($uW) && $accFails() === 0, 'richtiges Passwort: wieder offen, Konto-Bremse zurückgesetzt');
t(session_id() !== $sidBefore && session_id() !== '' && $_SESSION['auth'] === $authBefore && empty($_SESSION['az18']['lock']) && az18_session_uid() === $W,
  'Wiederöffnen: neue Sitzungs-ID (Session-Fixation), weiter angemeldet (gleiche Anmeldedaten), Sperr-Flag weg');
$at(31 * 60 + 29 * 60); t(!az18_blocked($W), 'nach dem Öffnen läuft die Uhr neu');
$at(31 * 60 + 31 * 60); t(az18_blocked($W), '… und sperrt wieder nach 30 min');
auth_clear_fails();
for ($i = 0; $i < AZ18_MAX_TRIES; $i++) { try { az18_reopen($uW, 'falsch' . $i); } catch (InvalidArgumentException $e) { /* erwartet */ } auth_clear_fails(); auth_account_clear($uW['username']); }
t(throws(fn() => az18_reopen($uW, $PW), '/Zu viele Fehlversuche/') && az18_blocked($W), 'nach ' . AZ18_MAX_TRIES . ' Fehlversuchen: auch das richtige Passwort wartet 15 min');
$_SESSION['az18']['try_at'] = az18_now() - AZ18_TRY_PAUSE - 1;
for ($i = 0; $i < 12; $i++) auth_register_fail();
t(throws(fn() => az18_reopen($uW, $PW), '/Zu viele Fehlversuche/') && az18_blocked($W), 'Login-Bremse der IP gilt auch hier');
auth_clear_fails(); auth_account_clear($uW['username']);
az18_reopen($uW, $PW); t(!az18_blocked($W), 'nach der Pause: Passwort öffnet');

// ---------- 5. Not-Aus bleibt vorrangig
$as($W, ['password'], $now); $at(31 * 60); az18_blocked($W);
set_setting('discord_nsfw_off', '1');
t(g18_gate_base($uW) === 'panik', 'gesperrt + Not-Aus: Grund „panik“ (vorrangig)');
az18_reopen($uW, $PW);
t(!az18_blocked($W) && !v18_allowed($uW) && g18_gate_base($uW) === 'panik', 'wieder geöffnet, aber Not-Aus an: 18+ bleibt zu');
set_setting('discord_nsfw_off', '');
t(v18_allowed($uW), 'Not-Aus aus: wieder offen');

// ---------- 6. „Ich bin aktiv“: gedrosselt, verlängert nur offen
$as($W, ['password'], $now); $at(10 * 60);
[$c1, $j1] = az18_ping($uW);
[$c2, $j2] = az18_ping($uW);
t($c1 === 200 && !empty($j1['ok']) && $j1['left'] === 30 * 60 && $c2 === 429 && !empty($j2['throttled']), 'Ping: erster zählt, zweiter innerhalb 1 min → 429 (zählt nicht)');
$at(10 * 60 + 61); [$c3] = az18_ping($uW);
t($c3 === 200 && (int)$_SESSION['az18']['t'] === $now + 10 * 60 + 61, 'Ping nach 61 s: zählt wieder');
$at(10 * 60 + 61 + 31 * 60); [$c4, $j4] = az18_ping($uW);
t($c4 === 403 && !empty($j4['locked']) && az18_blocked($W), 'Ping nach Ablauf: verlängert nicht, 403 gesperrt');
az18_reopen($uW, $PW);

// ---------- 7. Durchsetzen (current_user-Haken), Testmodus statt exit
$GLOBALS['__az18_test'] = 1;
$enf = function (string $script, array $server = [], ?array $post = null, array $get = []) use ($uW) {
    $keep = $_SERVER; $_SERVER['SCRIPT_NAME'] = '/' . $script; $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    foreach (['HTTP_SEC_FETCH_MODE', 'HTTP_SEC_FETCH_DEST', 'HTTP_SEC_FETCH_USER', 'HTTP_ACCEPT', 'CONTENT_TYPE', 'HTTP_X_REQUESTED_WITH'] as $k) unset($_SERVER[$k]);
    $_SERVER = $server + $_SERVER; $_POST = $post ?? []; $_GET = $get; $GLOBALS['__az18_out'] = null; unset($GLOBALS['__az18_page']);
    try { az18_enforce($uW); $r = null; } catch (Az18Exit $e) { $r = $GLOBALS['__az18_out']; }
    $_SERVER = $keep; $_POST = []; $_GET = [];
    return $r;
};
$NAV = ['HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'document', 'HTTP_SEC_FETCH_USER' => '?1', 'HTTP_ACCEPT' => 'text/html'];
$FETCH = ['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_ACCEPT' => 'application/json'];
$as($W, ['password'], $now); $at(20 * 60);
t($enf('regeln18.php', $NAV) === null && (int)$_SESSION['az18']['t'] === $now + 20 * 60, 'offen: 18+-Seitenaufruf läuft durch und zählt als Aktivität');
$at(21 * 60); $enf('g18api.php', $FETCH);
t((int)$_SESSION['az18']['t'] === $now + 20 * 60, 'Hintergrund-Abfrage (fetch) zählt nicht als Aktivität');
$at(20 * 60 + 31 * 60);
foreach (['regeln18.php', 'g18.php', 'strip.php', 'chat18.php', 'daten18.php', 'darkroom-gate.php'] as $s) {
    $r = $enf($s, $NAV);
    t(is_array($r) && $r['code'] === 303 && $r['location'] === 'index.php' && $r['body'] === '', 'gesperrt: ' . $s . ' → 303 Startseite, kein Inhalt');
}
$r = $enf('g18api.php', $FETCH);
t(is_array($r) && $r['code'] === 403 && (json_decode($r['body'], true)['why'] ?? '') === 'auszeit', 'gesperrt: g18api.php (fetch) → 403 JSON why=auszeit');
$r = $enf('g18api.php', ['HTTP_SEC_FETCH_MODE' => 'cors', 'HTTP_ACCEPT' => 'text/html'], ['act' => 'x']);
t(is_array($r) && $r['code'] === 403, 'gesperrt: fetch-POST → 403');
$r = $enf('antrag.php', $NAV, null, ['kat' => 'pp']);
t(is_array($r) && $r['code'] === 303, 'gesperrt: antrag.php?kat=pp (18++) → Startseite');
t($enf('antrag.php', $NAV, null, ['kat' => 'allgemein']) === null && $enf('index.php', $NAV) === null && $enf('me.php', $NAV) === null, 'gesperrt: normale Seiten bleiben erreichbar');
t($enf('daten18.php', $NAV, ['action' => A94_PRIVATE_ON_ACT]) === null, 'gesperrt: Ein-Klick-Privat (schaltet nur ab) geht weiter');
t($enf('strip.php', $NAV, ['act' => 'strip_optout']) === null && $enf('daten18.php', $NAV, ['action' => 'g18f_revoke']) === null
    && is_array($enf('strip.php', $NAV, ['act' => 'optin'])) && is_array($enf('g18.php', $NAV, ['act' => 'g18f_revoke'])) && is_array($enf('strip.php', $NAV, null, ['act' => 'strip_optout'])), 'gesperrt: eigene Freigaben zurücknehmen geht weiter, Erteilen nicht');
t(is_array($enf('daten18.php', $NAV, ['action' => 'export', 'pass' => 'x'])), 'gesperrt: Export auf daten18.php abgelehnt');
t(is_array($enf('daten18.php', $NAV, ['action' => 'az18_set', 'az18_min' => 'aus', 'az18_ok' => '1'])) && az18_minutes($uW) === 30, 'gesperrt: Auszeit ausschalten geht nicht (erst wieder öffnen)');
$GLOBALS['__az18_page'] = true;
t(az18_script_tag() === '', 'Skript-Tag ohne angemeldete Sitzung leer (CLI)');
unset($GLOBALS['__az18_test']);
t($enf('regeln18.php', $NAV) === null, 'CLI ohne Testmodus: kein Eingriff (Cron, Root-Skript)');

// ---------- 8. Browser-Skript: keine Inline-Skripte, data-Attribute, nur bei Interaktion
$js = (string)file_get_contents($root . '/assets/js/auszeit18.js');
t(str_contains($js, "location.replace('index.php')") && str_contains($js, 'G18Tresor.lock') && str_contains($js, 'g18v_locked') && str_contains($js, 'X-CSRF-Token'), 'JS: Startseite (replace), Tresor sperren, CSRF-Kopf');
t((bool)preg_match("/\\['pointerdown', 'keydown', 'wheel', 'touchstart'\\]/", $js) && !preg_match('/setInterval\s*\(\s*ping/', $js), 'JS: Ping nur aus Interaktions-Ereignissen');
t(str_contains($js, 'ev.isTrusted === false') && str_contains($js, 'document.hidden) return') && !preg_match("/'scroll'|'input'/", $js), 'JS: nur echte Eingaben (isTrusted), sichtbarer Tab, kein scroll/input (feuern ohne Menschen)');
$src = (string)file_get_contents($root . '/inc/modules/auszeit18.php') . (string)file_get_contents($root . '/auszeit18.php');
t(!preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $src) && !preg_match('/\son[a-z]+\s*=\s*"/i', $src), 'PHP: keine Inline-Skripte/Handler');
foreach (glob($root . '/assets/i18n/*.tsv') ?: [] as $f) t(!str_contains((string)file_get_contents($f), '18+-Auszeit') && !str_contains((string)file_get_contents($f), 'Kinderschutz'), basename($f) . ': keine Texte der 18+-Auszeit');

// ---------- 8b. Prüfung (2026-12-19): Uhr vor dem ersten 18+-Aufruf, Sec-Fetch-User, Not-Aus aufheben, Nexus-Konto, Darkroom, Protokoll
$GLOBALS['__az18_test'] = 1;
// a) vor dem ersten 18+-Aufruf zählt jeder Seitenaufruf (gesamte Inaktivität); danach nur noch 18+
$as($W, ['password'], $now - 3 * 3600); $at(0);
$enf('index.php', $NAV);
t(az18_blocked($W), 'Anmeldung vor 3 h und seither wirklich keine Seite: erster Aufruf → gesperrt');
$as($W, ['password'], $now - 3 * 3600); $GLOBALS['__auth_prev_last'] = $now - 120;
t($enf('index.php', $NAV) === null && !az18_blocked($W) && (int)$_SESSION['az18']['t'] === $now, 'Sitzung ohne Zustand (älter als die Funktion): Start = letzter Aufruf, nicht Anmeldezeit');
$as($W, ['password'], $now - 3 * 3600); $GLOBALS['__auth_prev_last'] = $now - 120;
session_write_close();
$closed = az18_blocked($W);
session_start();
t($closed, 'geschlossene Sitzung ohne gespeicherten Zustand: es zählt die Anmeldezeit');
unset($GLOBALS['__auth_prev_last']);
$as($W, ['password'], $now - 3 * 3600);
for ($m = 0; $m <= 180; $m += 20) { $at($m * 60 - 3 * 3600); $enf('me.php', $NAV); }
$at(0); $enf('index.php', $NAV);
t(!az18_blocked($W) && $enf('regeln18.php', $NAV) === null && !empty($_SESSION['az18']['a18']), 'seit 3 h angemeldet, ständig auf normalen Seiten: erster 18+-Aufruf offen (Inaktivität, nicht Anmeldezeit)');
$at(20 * 60); $enf('index.php', $NAV); $at(31 * 60); $enf('me.php', $NAV);
t(az18_blocked($W) && is_array($enf('regeln18.php', $NAV)), 'nach dem ersten 18+-Aufruf zählen normale Seiten nicht mehr – 31 min ohne 18+ → gesperrt');
$as($W, ['password'], $now); $at(0); $enf('index.php', $NAV);
$at(31 * 60); $enf('me.php', $NAV);
t(az18_blocked($W) && $evlog('gesperrt') > 0, 'vor dem ersten 18+-Aufruf: 31 min gar keine Seite → gesperrt (auch wenn danach eine normale Seite kommt)');
$as($W, ['password'], $now); $at(0); $enf('index.php', $NAV);
$at(20 * 60); $enf('index.php', $FETCH); $enf('index.php', ['HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'iframe', 'HTTP_SEC_FETCH_USER' => '?1']);
t((int)$_SESSION['az18']['t'] === $now, 'Hintergrund-Abfrage und iframe zählen nicht als Seitenaufruf');
// Sec-Fetch-User: nur vom Menschen ausgelöste Navigation zählt
$as($W, ['password'], $now); $at(0); $enf('regeln18.php', $NAV);
$at(20 * 60); $enf('regeln18.php', ['HTTP_SEC_FETCH_MODE' => 'navigate', 'HTTP_SEC_FETCH_DEST' => 'document', 'HTTP_ACCEPT' => 'text/html']);
t((int)$_SESSION['az18']['t'] === $now, '18+-Seite ohne Sec-Fetch-User (Skript-Weiterleitung/Meta-Refresh) zählt nicht als Aktivität');
$enf('regeln18.php', ['HTTP_ACCEPT' => 'text/html']);
t((int)$_SESSION['az18']['t'] === $now + 20 * 60, 'alter Browser ohne Sec-Fetch-Köpfe: Seitenaufruf zählt');
// c) Not-Aus aufheben / Verwaltung trotz eigener Auszeit
$as($W, ['password'], $now); $at(31 * 60); az18_blocked($W);
t(az18_blocked($W) && !v18_allowed($uW) && !botsso_nsfw18($uW) && botsso_nsfw18($uW, true) && v18_allowed($uW, true), 'gesperrt: 18+-Inhalt nein, aber „Not-Aus aufheben“-Prüfung (ignorePanic) bleibt möglich');
foreach (['discord.php', 'admin.php', 'pma.php'] as $s) t($enf($s, $NAV) === null, 'gesperrt: ' . $s . ' (Verwaltung/Not-Aus) nicht blockiert');
// Nexus-Konto der Sitzung (Nexus Web, Community, Clubs …) – nur das eigene
$vW = strtolower((string)vrc_account($W)['vrc_id']); $vA = strtolower((string)vrc_account($A)['vrc_id']);
$aW = nx_account($vW); $aA = nx_account($vA);
t(!nx_nsfw_allowed($aW) && nx_nsfw_allowed($aW, true) && nx_nsfw_allowed($aA), 'gesperrt: nx_nsfw_allowed für das eigene Nexus-Konto nein (Verwaltungsprüfung ja), fremdes Konto unbeeinflusst');
$gW = ['vrc_id' => 'gn_' . $W] + $aW;
t(az18_nexus_blocked('gn_' . $W) && !az18_nexus_blocked('gn_' . $A), 'GhostID-Konto gn_<uid> der Sitzung ebenfalls gesperrt');
az18_reopen($uW, $PW);
t(nx_nsfw_allowed($aW) && !az18_nexus_blocked($vW), 'wieder geöffnet: Nexus-Konto wieder frei');
// Darkroom: Tor-Sitzungen dieser Anmeldung enden mit der Sperre
require_once $root . '/inc/modules/darkroom.php';
dr_schema(); set_setting('darkroom_schema', '1');
$as($W, ['password'], $now); $at(0);
$sidW = (string)$_SESSION['auth']['sid'];
$dr1 = dr_session_create($W, $sidW, (int)$uW['session_version'], $now);
$dr2 = dr_session_create($W, 'andere-sitzung', (int)$uW['session_version'], $now);
$cnt = function (string $ws) use ($db) { $q = $db->prepare('SELECT COUNT(*) FROM dr_sessions WHERE wsid = ?'); $q->execute([$ws]); return (int)$q->fetchColumn(); };
$at(31 * 60); az18_blocked($W);
t($cnt($sidW) === 0 && $cnt('andere-sitzung') === 1, 'Sperre beendet die Darkroom-Tor-Sitzungen dieser Anmeldung (andere bleiben)');
$db->prepare('DELETE FROM dr_sessions WHERE user_id = ?')->execute([$W]);
az18_reopen($uW, $PW);
unset($GLOBALS['__az18_test']);
// 4) Nebenbefunde
t(in_array('g18live.php', PAGE_IGNORE, true), 'g18live.php nicht in Menü/Suche (PAGE_IGNORE)');
$d18 = (string)file_get_contents($root . '/daten18.php');
t(!preg_match("/\\baudit\\(\\s*'18\\+/", $d18) && substr_count($d18, 'd18_log(') >= 4 && str_contains($d18, 'log_record_nsfw('), 'daten18.php: kein 18+-Klartext im allgemeinen Audit (nur 18+-Protokoll)');

// ---------- 9. HTTP (lokaler Test-Server): Seite, Ping, Wieder öffnen
$GLOBALS['__az18_now'] = null; unset($GLOBALS['__az18_now']);
set_setting(az18_key($W), '');
$cfg = $tmp . '/cfg.json'; file_put_contents($cfg, json_encode($GLOBALS['__db_cfg'] ?? null));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); define("VPN_JSON", ' . var_export(VPN_JSON, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($cfg, true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($u, 13))); $_SESSION["auth"]["factors"] = ["password"]; echo "ok"; exit; }'
    . ' if (strpos($u, "/__age/") === 0) { require "inc/core/pages.php"; auth_session(); $_SESSION["az18"]["t"] = time() - (int)substr($u, 7) * 60; $_SESSION["az18"]["p"] = 0; echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["regeln18.php", "auszeit18.php", "g18api.php", "index.php", "me.php", "daten18.php", "nexus.php", "community.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$HO = 'http://localhost:' . $port;
$req = function (string $path, string $jar, $post = null, array $hdr = [], bool $csrf = true) use ($HO, $port): array {
    $hdr = array_merge(['Origin: ' . $HO], $hdr, $csrf ? test_csrf_hdr($jar) : []);
    $ch = curl_init($HO . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1'],
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $c, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
};
$sidCookie = function (string $jar): string { foreach (@file($jar) ?: [] as $l) { $f = explode("\t", trim($l)); if (count($f) >= 7 && stripos($f[5], 'GHOSTNODE') !== false) return $f[6]; } return ''; };
$NAVH = ['Sec-Fetch-Mode: navigate', 'Sec-Fetch-Dest: document', 'Sec-Fetch-User: ?1', 'Accept: text/html'];
$FETCHH = ['Sec-Fetch-Mode: cors', 'Sec-Fetch-Dest: empty', 'Accept: application/json'];
try {
    $jar = $tmp . '/jar_w'; @unlink($jar); $req('/__testlogin/' . $W, $jar);
    $r = $req('/regeln18.php', $jar, null, $NAVH);
    t($r['code'] === 200 && str_contains($r['body'], 'data-az18') && str_contains($r['body'], 'data-min="30"') && str_contains($r['body'], 'assets/js/auszeit18.js'), 'HTTP: Regeln 18+ offen, Timer-Skript eingebunden (data-Attribute)');
    $mark = '18+';
    $nsfwOf = function (array $r) { $j = $r['json']; return $j['me']['nsfw'] ?? $j['nsfw'] ?? null; };
    $r = $req('/nexus.php', $jar, ['act' => 'nw_me'], $FETCHH);
    t($r['code'] === 200 && $nsfwOf($r) === true, 'HTTP: Gegenprobe – nexus.php vor der Auszeit mit 18+ (' . $r['code'] . ' ' . substr($r['body'], 0, 160) . ')');
    $media = [];
    foreach (['sfw', 'nsfw'] as $mr) {   // je ein Community-Bild des eigenen Kontos
        $mid = bin2hex(random_bytes(12)); $media[$mr] = $mid;
        nc_db()->prepare("INSERT INTO comm_media (id, owner, mime, size, rating, status, created) VALUES (?, ?, 'image/png', 3, ?, 'visible', ?)")->execute([$mid, $vW, $mr, time()]);
        file_put_contents(nc_dir() . '/' . $mid . '.bin', 'png');
    }
    $r = $req('/nexus.php?cmedia=' . $media['nsfw'], $jar);
    t($r['code'] === 200 && preg_match('/^Cache-Control: private, no-store\r?$/mi', $r['head']) === 1, 'HTTP: 18+-Bild wird nie zwischengespeichert');
    $r = $req('/nexus.php?cmedia=' . $media['sfw'], $jar);
    t($r['code'] === 200 && preg_match('/^Cache-Control: private, no-cache\r?$/mi', $r['head']) === 1, 'HTTP: jugendfreies Bild nur nach Rückfrage aus dem Zwischenspeicher');
    $r = $req('/nexus.php?cmedia=' . $media['sfw'], $jar, null, ['If-None-Match: "' . $media['sfw'] . '"']);
    t($r['code'] === 304 && $r['body'] === '', 'HTTP: … unverändert: 304 ohne Inhalt');
    nc_db()->prepare("UPDATE comm_media SET status = 'rejected' WHERE id = ?")->execute([$media['sfw']]);
    $r = $req('/nexus.php?cmedia=' . $media['sfw'], $jar, null, ['If-None-Match: "' . $media['sfw'] . '"']);
    t($r['code'] === 404 && $r['body'] === '', 'HTTP: … inzwischen gesperrt: 404, auch mit Rückfrage');
    $r = $req('/community.php', $jar, null, $NAVH);
    t($r['code'] === 200 && !str_contains($r['body'], 'auszeit18.php'), 'HTTP: GhostCommunity offen: kein Hinweis (' . $r['code'] . ')');
    $req('/__age/31', $jar);
    $r = $req('/community.php', $jar, null, $NAVH);
    t($r['code'] === 200 && str_contains($r['body'], 'href="auszeit18.php"') && str_contains($r['body'], 'Nach Inaktivität gesperrt'), 'HTTP: GhostCommunity in der Auszeit: Hinweis mit Link für Berechtigte');
    $r = $req('/nexus.php', $jar, ['act' => 'nw_me'], $FETCHH);
    t(($r['json']['az18'] ?? false) === true, 'HTTP: Nexus Web meldet die Auszeit für Berechtigte');
    $r = $req('/nexus.php', $jar, null, $NAVH);
    t($r['code'] === 200 && str_contains($r['body'], 'href="auszeit18.php"'), 'HTTP: Nexus-Seite in der Auszeit: Hinweis mit Link für Berechtigte');
    $r = $req('/nexus.php', $jar, ['act' => 'nxp_toy_status'], $FETCHH);
    t(str_contains((string)($r['json']['error'] ?? ''), 'auszeit18.php'), 'HTTP: Meldung nennt das Wieder-Öffnen statt „nicht freigegeben“ (' . substr($r['body'], 0, 120) . ')');
    nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vW]);   // ohne NSFW-Schalter: nichts Neues
    $r = $req('/community.php', $jar, null, $NAVH);
    $r2 = $req('/nexus.php', $jar, ['act' => 'nw_me'], $FETCHH);
    $r3 = $req('/nexus.php', $jar, ['act' => 'nxp_toy_status'], $FETCHH);
    $r4 = $req('/nexus.php', $jar, null, $NAVH);
    t($r4['code'] === 200 && !str_contains($r4['body'], 'auszeit18.php') && $r['code'] === 200 && !str_contains($r['body'], 'auszeit18.php') && !isset($r2['json']['az18']) && ($r3['json']['error'] ?? '') === 'NSFW ist für dieses Konto nicht freigegeben (Verified 18+ und NSFW-Schalter nötig).',
      'HTTP: ohne Berechtigung in der Auszeit kein Hinweis, Meldung wie bisher');
    nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vW]);
    $r = $req('/regeln18.php', $jar, null, $NAVH);
    t($r['code'] === 303 && preg_match('/^Location: index\.php\r?$/mi', $r['head']) === 1 && trim($r['body']) === '', 'HTTP: nach 31 min → 303 Startseite, kein HTML');
    $r = $req('/regeln18.php', $jar, null, $NAVH);
    t($r['code'] === 303, 'HTTP: Neuladen öffnet nicht');
    $r = $req('/g18api.php?a=status', $jar, null, $FETCHH);
    t($r['code'] === 403 && ($r['json']['why'] ?? '') === 'auszeit', 'HTTP: API → 403 {why: auszeit}');
    // Community (nexus.php) schließt die Sitzung früh – die Sperre muss dort genauso gelten
    $r = $req('/nexus.php', $jar, ['act' => 'nw_me'], $FETCHH);
    t($r['code'] === 200 && $nsfwOf($r) === false, 'HTTP: nexus.php in der Auszeit ohne 18+ (' . $r['code'] . ' ' . substr($r['body'], 0, 120) . ')');
    $r = $req('/nexus.php', $jar, ['act' => 'nxp_toy_status'], $FETCHH);
    t($r['code'] !== 200 || !empty($r['json']['error']), 'HTTP: nexus.php zeigt in der Auszeit keine Partner-Links');
    foreach (['stop' => ['target' => 'self'], 'pause' => ['id' => str_repeat('ab', 10)], 'end' => ['id' => str_repeat('ab', 10)]] as $do => $x) {
        $r = $req('/g18api.php', $jar, ['act' => 'r_app_do', 'do' => $do] + $x, $FETCHH);
        t(($r['json']['why'] ?? '') !== 'auszeit' && !str_contains($r['body'], 'safeword'), 'HTTP: ' . $do . ' kommt in der Auszeit durch (' . $r['code'] . ' ' . substr($r['body'], 0, 120) . ')');
    }
    $r = $req('/g18api.php', $jar, ['act' => 'r_app_do', 'do' => 'resume', 'id' => str_repeat('ab', 10)], $FETCHH);
    t($r['code'] === 403 && ($r['json']['why'] ?? '') === 'auszeit', 'HTTP: Fortsetzen bleibt in der Auszeit gesperrt');
    $r = $req('/daten18.php', $jar, null, $NAVH);
    t($r['code'] === 303, 'HTTP: daten18.php gesperrt → Startseite');
    $r = $req('/index.php', $jar, null, $NAVH);
    t($r['code'] === 200 && !str_contains($r['body'], 'data-az18'), 'HTTP: Startseite erreichbar, ohne Timer');
    $r = $req('/me.php', $jar, null, $NAVH);
    t($r['code'] === 200 && str_contains($r['body'], 'auszeit18.php'), 'HTTP: „Mein Bereich“ zeigt „Wieder öffnen“');
    $r = $req('/auszeit18.php?a=ping', $jar);
    t($r['code'] === 405, 'HTTP: Ping per GET → 405');
    $r = $req('/auszeit18.php?a=ping', $jar, '', $FETCHH, false);
    t($r['code'] === 403 && empty($r['json']['ok']), 'HTTP: Ping ohne CSRF-Token → 403');
    $r = $req('/auszeit18.php?a=ping', $jar, '', $FETCHH);
    t($r['code'] === 403 && !empty($r['json']['locked']), 'HTTP: Ping gesperrt → 403 {locked}, öffnet nicht');
    $r = $req('/auszeit18.php', $jar, null, $NAVH);
    t($r['code'] === 200 && str_contains($r['body'], 'type="password"') && !str_contains($r['body'], 'data-az18') && !preg_match('/regeln18|strip\.php|chat18|Kink|NSFW|🔞/i', $r['body']), 'HTTP: Wieder-öffnen-Seite neutral mit Passwort-Feld');
    $r = $req('/auszeit18.php', $jar, ['action' => 'open', 'pass' => 'falsch', 'next' => 'regeln18.php'], $NAVH);
    t($r['code'] === 200 && str_contains($r['body'], 'Passwort falsch'), 'HTTP: falsches Passwort → bleibt zu');
    $r = $req('/auszeit18.php', $jar, ['action' => 'open', 'pass' => $PW, 'next' => 'regeln18.php'], $NAVH, false);
    t($r['code'] === 403, 'HTTP: Wieder öffnen ohne CSRF-Token → abgelehnt');
    auth_clear_fails(); auth_account_clear($uW['username']);
    $sidOld = $sidCookie($jar);
    $r = $req('/auszeit18.php', $jar, ['action' => 'open', 'pass' => $PW, 'next' => 'https://evil.example/'], $NAVH);
    t($r['code'] === 303 && $sidCookie($jar) !== '' && $sidCookie($jar) !== $sidOld && preg_match('/^Location: daten18\.php#auszeit\r?$/mi', $r['head']) === 1, 'HTTP: Passwort → offen; neue Sitzungs-ID im Cookie; fremdes Ziel wird ignoriert');
    $r = $req('/regeln18.php', $jar, null, $NAVH);
    t($r['code'] === 200 && str_contains($r['body'], 'data-az18'), 'HTTP: danach Regeln 18+ wieder offen');
    $r = $req('/auszeit18.php?a=ping', $jar, '', $FETCHH);
    $r2 = $req('/auszeit18.php?a=ping', $jar, '', $FETCHH);
    t($r['code'] === 200 && !empty($r['json']['ok']) && $r2['code'] === 429, 'HTTP: Ping POST + CSRF zählt, zweiter sofort → 429');
    $r = $req('/auszeit18.php?a=lock', $jar, '', $FETCHH);
    $r2 = $req('/regeln18.php', $jar, null, $NAVH);
    t(!empty($r['json']['locked']) && $r2['code'] === 303, 'HTTP: Browser-Timer meldet Ablauf → Sitzung sofort gesperrt');
    $r = $req('/daten18.php', $jar, ['action' => 'export', 'pass' => 'xxxxxxxxxxxx'], $NAVH);
    t($r['code'] === 303 && !str_contains($r['head'], 'octet-stream'), 'HTTP: Export während der Sperre abgelehnt');
} finally {
    proc_terminate($proc); proc_close($proc);
}

// ---------- Aufräumen
foreach ([$W, $A] as $u) set_setting(az18_key($u), '');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$R]);
exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($n - $fails) . " von $n ok ($engine)\n";
exit($fails ? 1 : 0);
