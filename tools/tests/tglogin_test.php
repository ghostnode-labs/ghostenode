<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Anmeldung mit Telegram (inc/modules/tglogin.php, auth-telegram.php, admin.php „Mein Konto“, Migration 26).
 * Prüfung nach core.telegram.org/widgets/login (HMAC, auth_date), Replay, Felder, Verknüpfen (eindeutig), Login nur verknüpft,
 * 2FA-Schritt, gesperrt, keine Neuanmeldung, ghostid_by_telegram für den GhostBot, Token nie im HTML, HTTP-Ablauf mit Sitzungs-Kennung.
 * Nur Attrappen (ausgedachtes Token, keine Verbindung zu Telegram).
 *   php tools/tests/tglogin_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/tglogin_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gntgl-' . bin2hex(random_bytes(4));
@mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$TOKEN = '123456789:AAEtestTOKENnurFuerTests_abcdefghijklmn';   // ausgedacht
$OTHER = '123456789:AAEanderesTOKEN_____nurFuerTests_xyzabc';
putenv('GN_TELEGRAM_LOGIN_TOKEN=' . $TOKEN);
$_SERVER['REMOTE_ADDR'] = '203.0.113.71';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/auth-telegram.php';
$root = realpath(__DIR__ . '/../..');
$cfg = $GLOBALS['__db_cfg'] ?? null;
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/modules/tglogin.php';
require_once __DIR__ . '/_csrf.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
/** signierter Datensatz wie von Telegram */
function tg_sign(array $d, string $token): array {
    ksort($d, SORT_STRING); $l = []; foreach ($d as $k => $v) $l[] = $k . '=' . $v;
    $d['hash'] = hash_hmac('sha256', implode("\n", $l), hash('sha256', $token, true));
    return $d;
}
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema();
$tag = bin2hex(random_bytes(3));
$db->exec('DELETE FROM login_attempts'); $db->exec('DELETE FROM tg_links'); $db->exec('DELETE FROM tg_replay');

// ---------- Migration ----------
t(SITE_SCHEMA_VERSION >= 26 && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 26 && in_array('tg_links', db_tables($db), true) && in_array('tg_replay', db_tables($db), true), 'Migration 26: tg_links, tg_replay (' . $engine . ')');
t(!array_diff(['tg_id', 'user_id', 'username', 'name', 'linked'], db_columns($db, 'tg_links')) && !in_array('photo_url', db_columns($db, 'tg_links'), true), 'tg_links: ID, Benutzername, Name – keine Spalte fürs Profilbild');

// ---------- Token / Einstellungen ----------
t(tgl_ready() && tgl_bot_id() === '123456789', 'Token aus der Umgebung, bot_id = Teil vor dem Doppelpunkt');
putenv('GN_TELEGRAM_LOGIN_TOKEN='); t(!tgl_ready() && tgl_bot_id() === '', 'Token leer → Telegram-Anmeldung aus');
putenv('GN_TELEGRAM_LOGIN_TOKEN=kaputt'); t(!tgl_ready(), 'Token im falschen Format → aus');
putenv('GN_TELEGRAM_LOGIN_TOKEN=' . $TOKEN);
$url = tgl_start('login', 'dashboard.php');
parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
t(strpos($url, 'https://oauth.telegram.org/auth?') === 0 && $q['bot_id'] === '123456789' && $q['origin'] === 'https://site.test' && $q['request_access'] === 'write'
    && preg_match('#^https://site\.test/auth-telegram\.php\?s=[a-f0-9]{32}$#', $q['return_to']) && strpos($url, 'AAEtest') === false, 'Start: Weiterleitung zu oauth.telegram.org mit bot_id, origin, return_to + Sitzungs-Kennung – nie das Token');
$s = substr($q['return_to'], -32);
t(tgl_take_state(($s[0] === '0' ? '1' : '0') . substr($s, 1)) === null && tgl_take_state($s) === null, 'Kennung falsch → abgelehnt und verbraucht (zweiter Versuch mit richtiger Kennung geht nicht mehr)');
tgl_start('register'); t(($_SESSION['tglogin']['intent'] ?? '') === 'login', 'go=register wird zu login (keine Neuanmeldung über Telegram)');
$s2 = $_SESSION['tglogin']['state']; $_SESSION['tglogin']['t'] = time() - 700;
t(tgl_take_state($s2) === null, 'Kennung älter als 10 Minuten → abgelehnt');

// ---------- Prüfung (HMAC, Zeit, Felder) ----------
$now = time();
$good = tg_sign(['id' => '777000111', 'first_name' => 'Ghost', 'last_name' => 'Test', 'username' => 'ghost_test', 'photo_url' => 'https://t.me/i/userpic/320/x.jpg', 'auth_date' => (string)$now], $TOKEN);
t(is_array(tgl_verify($good, $now)), 'gültiger Datensatz wird angenommen');
$bad = $good; $bad['first_name'] = 'Evil'; t(throws(fn() => tgl_verify($bad, $now), '/nicht echt/'), 'verändertes Feld → HMAC falsch');
t(throws(fn() => tgl_verify(tg_sign(['id' => '777000111', 'auth_date' => (string)$now], $OTHER), $now), '/nicht echt/'), 'mit anderem Token signiert → abgelehnt');
$h = $good; $h['hash'] = str_repeat('0', 64); t(throws(fn() => tgl_verify($h, $now), '/nicht echt/'), 'falscher Hash → abgelehnt');
t(throws(fn() => tgl_verify(tg_sign(['id' => '777000111', 'auth_date' => (string)($now - 301)], $TOKEN), $now), '/abgelaufen/'), 'auth_date älter als 5 Minuten → abgelaufen');
t(is_array(tgl_verify(tg_sign(['id' => '777000111', 'auth_date' => (string)($now - 299)], $TOKEN), $now)), 'auth_date knapp 5 Minuten alt → noch gültig');
t(throws(fn() => tgl_verify(tg_sign(['id' => '777000111', 'auth_date' => (string)($now + 120)], $TOKEN), $now), '/ungültige Zeit/'), 'auth_date in der Zukunft → abgelehnt');
t(throws(fn() => tgl_verify(tg_sign(['first_name' => 'X', 'auth_date' => (string)$now], $TOKEN), $now)) && throws(fn() => tgl_verify(tg_sign(['id' => '1'], $TOKEN), $now)) && throws(fn() => tgl_verify(['id' => '1', 'auth_date' => (string)$now], $now)), 'fehlende Felder (id, auth_date, hash) → abgelehnt');
$extra = tgl_verify(tg_sign(['id' => '777000111', 'auth_date' => (string)$now, 'allows_write_to_pm' => 'true'], $TOKEN), $now);
t(!isset($extra['allows_write_to_pm']) && $extra['id'] === '777000111', 'zusätzliches, korrekt signiertes Feld → angenommen, aber nicht zurückgegeben');
$forged = tg_sign(['id' => '777000111', 'auth_date' => (string)$now], $TOKEN); $forged['is_admin'] = '1';
t(throws(fn() => tgl_verify($forged, $now), '/nicht echt/'), 'nachträglich angehängtes Feld (nicht signiert) → abgelehnt');
t(throws(fn() => tgl_verify(tg_sign(['id' => '777000111', 'auth_date' => (string)$now, 'Bad-Key' => '1'], $TOKEN), $now), '/Ungültige/'), 'Feldname mit ungültigen Zeichen → abgelehnt');
t(throws(fn() => tgl_verify(tg_sign(['id' => 'abc', 'auth_date' => (string)$now], $TOKEN), $now)) && throws(fn() => tgl_verify(['id' => ['1'], 'auth_date' => (string)$now, 'hash' => str_repeat('a', 64)], $now)), 'ID keine Zahl / Liste statt Text → abgelehnt');
t(throws(fn() => tgl_verify($good, $now, ''), '/nicht eingerichtet/'), 'ohne Token keine Prüfung');
$enc = rtrim(strtr(base64_encode(json_encode(['id' => 777000111, 'first_name' => 'Ghost', 'auth_date' => $now, 'hash' => str_repeat('a', 64)])), '+/', '-_'), '=');
$dec = tgl_decode_result($enc);
t(is_array($dec) && $dec['id'] === '777000111' && $dec['auth_date'] === (string)$now, 'Fragment (base64url-JSON) → Felder als Text');
t(tgl_decode_result('false') === null && tgl_decode_result(base64_encode('{"id":{"x":1}}')) === null && tgl_decode_result(base64_encode('{"id":1.5}')) === null && tgl_decode_result('<x>') === null, 'unlesbares/verschachteltes Fragment → null');

// ---------- Replay ----------
t(tgl_replay_mark($good) === true && tgl_replay_mark($good) === false, 'derselbe Datensatz nur einmal (Replay)');

// ---------- Konten ----------
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['TGL' . $tag]); $R = (int)$db->lastInsertId();
$mk = function (string $name) use ($R) { return user_load(auth_create($name, 'Test-Passwort-123!', $R, $name)); };
$alice = $mk('tgla' . $tag); $bob = $mk('tglb' . $tag); $carl = $mk('tglc' . $tag); $dora = $mk('tgld' . $tag);
$GLOBALS['__tgseq'] = 0; $T0 = time();   // jeder Datensatz eine andere auth_date (sonst gleicher Hash = Replay); feste Basis, sonst gleicht ein Sekundenwechsel den Zähler aus
$d = function (string $id, int $at = 0, array $x = []) use ($TOKEN, $T0) { $at = $at ?: $T0 - (($GLOBALS['__tgseq']++) % 250); return tg_sign(['id' => $id, 'first_name' => 'N' . $id, 'username' => 'u' . $id, 'photo_url' => 'https://t.me/i/' . $id . '.jpg', 'auth_date' => (string)$at] + $x, $TOKEN); };
$fin = function (array $data, string $intent = 'login', string $next = '') { return tgl_finish(['intent' => $intent, 'next' => $next, 't' => time()], $data); };
$logout = function () { unset($_SESSION['auth'], $_SESSION['auth_pending']); current_user(true); };
$clear = function () use ($db) { $db->exec('DELETE FROM login_attempts'); };

// verknüpfen
$logout(); auth_finish_login($alice, false, '', ['password', 'totp']);
[$to, $msg, $err] = $fin($d('1001'), 'link');
$lk = tgl_link_of((int)$alice['id']);
t(!$err && strpos($to, 'tab=account') !== false && $lk && $lk['tg_id'] === '1001' && $lk['username'] === 'u1001' && $lk['name'] === 'N1001', 'Mein Konto: Telegram verknüpft (ID, Benutzername, Name)');
$row = $db->query("SELECT * FROM tg_links WHERE tg_id = '1001'")->fetch();
t(strpos(json_encode($row), 't.me/i') === false, 'Profilbild-Adresse wird nicht gespeichert');
[$to, $msg, $err] = $fin($d('1002'), 'link');
t($err && strpos($msg, 'anderen Telegram') !== false && tgl_link_of((int)$alice['id'])['tg_id'] === '1001', 'zweites Telegram-Konto an derselben GhostID → abgelehnt (erst trennen)');
$logout(); auth_finish_login($bob, false, '', ['password', 'totp']);
[$to, $msg, $err] = $fin($d('1001'), 'link');
t($err && strpos($msg, 'anderen GhostID') !== false && tgl_link_of((int)$bob['id']) === null, 'dasselbe Telegram-Konto an einer zweiten GhostID → abgelehnt');
$clear();

// Login
$logout();
[$to, $msg, $err] = $fin($d('1001'), 'login', 'dashboard.php');
t(!$err && $to === 'dashboard.php' && (int)($_SESSION['auth']['uid'] ?? 0) === (int)$alice['id'] && ($_SESSION['auth']['factors'] ?? []) === ['telegram'], 'verknüpft → angemeldet (Faktoren nur „telegram“)');
$sidBefore = session_id(); $logout();
[$to, $msg, $err] = $fin($d('1001'), 'login');
t(session_id() !== $sidBefore, 'Sitzungs-ID wird beim Login erneuert');
$logout();
[$to, $msg, $err] = $fin($d('9999'));
t($err && empty($_SESSION['auth']['uid']) && strpos($msg, 'keine GhostID verknüpft') !== false, 'nicht verknüpft → kein Login');
set_setting('reg_mode', 'open'); set_setting('reg_role', (string)$R);
$cnt = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
[$to, $msg, $err] = $fin($d('9998'));
t($err && empty($_SESSION['auth']['uid']) && (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === $cnt, 'auch bei offener Registrierung: über Telegram entsteht kein neues Konto');
set_setting('reg_mode', 'invite');
$same = $d('1001');
$fin($same); $logout();
[$to, $msg, $err] = $fin($same);
t($err && strpos($msg, 'schon benutzt') !== false && empty($_SESSION['auth']['uid']), 'Replay: derselbe Datensatz meldet nicht zweimal an');
$logout();
[$to, $msg, $err] = $fin($d('1001', time() - 400));
t($err && empty($_SESSION['auth']['uid']), 'abgelaufener Datensatz → kein Login');
$f = $d('1001'); $f['first_name'] = 'X';
[$to, $msg, $err] = $fin($f);
t($err && empty($_SESSION['auth']['uid']), 'gefälschter Datensatz → kein Login');
$clear();

// 2FA
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['JBSWY3DPEHPK3PXP', (int)$carl['id']]);   // nur Testwert
$logout(); auth_finish_login($carl, false, '', ['password', 'totp']); $fin($d('2001'), 'link'); $logout();
[$to, $msg, $err] = $fin($d('2001'), 'login', 'dashboard.php');
$p = auth_pending();
t(!$err && empty($_SESSION['auth']['uid']) && $p && (int)$p['uid'] === (int)$carl['id'] && $p['done'] === ['telegram'] && strpos($to, 'admin.php?next=') === 0, '2FA-Konto: nach Telegram kommt der zweite Faktor (noch nicht angemeldet)');
t(!sec_satisfied(sec_required(user_load((int)$carl['id'])), ['telegram']), 'Telegram zählt nicht als zweiter Faktor');
$logout();
// 2FA-Pflicht ohne eingerichteten Faktor → mit Passwort anmelden und 2FA einrichten
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['TGLZ' . $tag]); $RZ = (int)$db->lastInsertId();
set_setting('twofa_roles', json_encode([(string)$RZ => 'login']));
$dz = $mk('tglz' . $tag); $db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$RZ, (int)$dz['id']]);
try { roles_set_user_roles((int)$dz['id'], [$RZ]); } catch (Throwable $e) { /* ältere Rollen-API */ }
$dz = user_load((int)$dz['id']);
if (twofa_must_have($dz)) {
    tgl_link((int)$dz['id'], $d('2501'));
    [$to, $msg, $err] = $fin($d('2501'));
    t($err && empty($_SESSION['auth']['uid']) && !auth_pending() && strpos($msg, 'Zwei-Faktor') !== false, 'Konto mit 2FA-Pflicht ohne Faktor → kein Telegram-Login');
} else t(false, 'Konto mit 2FA-Pflicht: Rolle „login“ greift nicht');
set_setting('twofa_roles', '');
$clear();

// gesperrt / abgelaufen
$logout(); auth_finish_login($dora, false, '', ['password', 'totp']); $fin($d('3001'), 'link'); $logout();
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([(int)$dora['id']]);
[$to, $msg, $err] = $fin($d('3001'));
t($err && empty($_SESSION['auth']['uid']) && !auth_pending() && strpos($msg, 'gesperrt') !== false, 'gesperrtes/gebanntes Konto → nie');
t(ghostid_by_telegram(3001) === null, 'ghostid_by_telegram: gesperrtes Konto → null');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([(int)$dora['id']]);
$clear();

// Login-Bremse
$logout();
for ($i = 0; $i < AUTH_MAX_FAILS; $i++) { $x = $d('1001'); $x['hash'] = str_repeat('b', 64); $fin($x); }
[$to, $msg, $err] = $fin($d('1001'));
t($err && strpos($msg, 'Fehlversuche') !== false && empty($_SESSION['auth']['uid']), 'Login-Bremse je IP greift auch für Telegram');
$clear();
for ($i = 0; $i < AUTH_ACC_FREE + 1; $i++) auth_account_fail((string)$alice['username']);
[$to, $msg, $err] = $fin($d('1001'));
t($err && empty($_SESSION['auth']['uid']), 'Bremse je Konto greift auch für Telegram');
auth_account_clear((string)$alice['username']); $clear();

// GhostBot-Funktion
$g = ghostid_by_telegram(1001);
t($g && (int)$g['id'] === (int)$alice['id'] && ghostid_by_telegram(424242) === null && ghostid_by_telegram(0) === null && ghostid_by_telegram(-5) === null, 'ghostid_by_telegram(int): verknüpft → Konto, sonst null');
$rf = new ReflectionFunction('ghostid_by_telegram');
t((string)$rf->getParameters()[0]->getType() === 'int' && (string)$rf->getReturnType() === '?array', 'Signatur ghostid_by_telegram(int $tgId): ?array');

// trennen
$nopw = $mk('tgln' . $tag); $db->prepare('UPDATE users SET pw_set = 0 WHERE id = ?')->execute([(int)$nopw['id']]); tgl_link((int)$nopw['id'], $d('4001'));
t(throws(fn() => tgl_unlink(user_load((int)$nopw['id'])), '/Passwort/') && tgl_link_of((int)$nopw['id']) !== null, 'Trennen ohne Passwort (und ohne Discord) → abgelehnt');
tgl_unlink(user_load((int)$alice['id']));
t(tgl_link_of((int)$alice['id']) === null && ghostid_by_telegram(1001) === null, 'Trennen: Verknüpfung weg, ghostid_by_telegram → null');
$logout();
[$to, $msg, $err] = $fin($d('1001'));
t($err && empty($_SESSION['auth']['uid']), 'nach dem Trennen kein Login mehr');
$db->prepare('DELETE FROM users WHERE id = ?')->execute([(int)$nopw['id']]);
$db->exec('DELETE FROM tg_links WHERE user_id = ' . (int)$nopw['id']);   // (MySQL-Übersetzung ohne Fremdschlüssel: me_delete löscht ausdrücklich)
t(ghostid_by_telegram(4001) === null, 'Konto gelöscht → keine Zuordnung mehr');

// ---------- Quelltext-Regeln ----------
$src = file_get_contents($root . '/auth-telegram.php') . file_get_contents($root . '/inc/modules/tglogin.php') . file_get_contents($root . '/assets/js/tglogin.js');
t(strpos($src, 'telegram-widget.js"') === false && strpos($src, '<script src="https://') === false && !preg_match('/<script>(?!\s*<\/script>)/', file_get_contents($root . '/auth-telegram.php')), 'kein fremdes Skript, kein Inline-Skript');
t(strpos(file_get_contents($root . '/inc/modules/tglogin.php'), 'core.telegram.org/widgets/login') !== false, 'Quelle der Prüfung im Kommentar genannt');
t(!preg_match('/error_log\([^)]*(token|tgl_token)/i', $src) && !preg_match('/audit\([^;]*tgl_token/', $src), 'Token nie im Log');

// ---------- HTTP: Knopf, Token nie im HTML, Ablauf mit Fragment-Brücke ----------
$tglU = $mk('tglh' . $tag); tgl_link((int)$tglU['id'], $d('5001'));
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if (!in_array($f, ["admin.php", "auth-telegram.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$srv = function (string $token) use ($router, $tmp) {
    $sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
    $env = ['GN_TELEGRAM_LOGIN_TOKEN' => $token] + getenv();
    $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $env);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    return [$proc, $port];
};
$req = function (int $port, string $path, string $jar, $post = null) {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $hdr = ['Origin: http://127.0.0.1:' . $port];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $r = (string)curl_exec($ch); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $head = substr($r, 0, $hs); preg_match('/^Location:\s*(\S+)/mi', $head, $m);
    return ['code' => $code, 'head' => $head, 'body' => substr($r, $hs), 'loc' => $m[1] ?? ''];
};
$secretPart = substr($TOKEN, strpos($TOKEN, ':') + 1);
try {
    [$proc, $port] = $srv('');
    $jar = $tmp . '/jar0';
    $r = $req($port, '/admin.php', $jar);
    t($r['code'] === 200 && strpos($r['body'], 'Mit Telegram anmelden') === false && strpos($r['body'], 'auth-telegram.php') === false, 'HTTP: Token leer → kein Telegram-Knopf auf der Anmeldeseite');
    $r = $req($port, '/auth-telegram.php?go=login', $jar);
    t(strpos($r['loc'], 'admin.php') === 0 && strpos($r['loc'], 'oauth.telegram.org') === false, 'HTTP: Token leer → auth-telegram.php leitet nicht zu Telegram');
    proc_terminate($proc); proc_close($proc);

    [$proc, $port] = $srv($TOKEN);
    $jar = $tmp . '/jar1'; @unlink($jar);
    $r = $req($port, '/admin.php', $jar);
    t($r['code'] === 200 && strpos($r['body'], 'Mit Telegram anmelden') !== false && strpos($r['body'], $secretPart) === false && strpos($r['body'], $TOKEN) === false, 'HTTP: Token gesetzt → Knopf sichtbar, Token nie im HTML');
    t(strpos($r['body'], 'CLOUD') === false || strpos(substr($r['body'], max(0, strpos($r['body'], 'Mit Telegram anmelden') - 300), 600), 'CLOUD') === false, 'HTTP: Telegram-Knopf ohne CLOUD-Act-Hinweis (neutral)');
    $r = $req($port, '/auth-telegram.php?go=login&next=dashboard.php', $jar);
    parse_str((string)parse_url($r['loc'], PHP_URL_QUERY), $q);
    t(strpos($r['loc'], 'https://oauth.telegram.org/auth?') === 0 && ($q['bot_id'] ?? '') === '123456789' && strpos($r['loc'], $secretPart) === false, 'HTTP: go=login → oauth.telegram.org, nur bot_id (nie das Token)');
    $s = substr((string)($q['return_to'] ?? ''), -32);
    $r = $req($port, '/auth-telegram.php?s=' . $s, $jar);
    t($r['code'] === 200 && strpos($r['body'], 'assets/js/tglogin.js') !== false && strpos($r['body'], 'name="_csrf"') !== false && strpos($r['body'], $secretPart) === false, 'HTTP: Brücke mit eigenem Skript + CSRF-Feld, ohne Token');
    $data = $d('5001');
    $enc = rtrim(strtr(base64_encode(json_encode(['id' => 5001] + array_diff_key($data, ['id' => 1]))), '+/', '-_'), '=');
    $r = $req($port, '/auth-telegram.php', $jar, ['s' => $s, 'r' => $enc]);
    t($r['code'] === 403 || strpos($r['loc'], 'error=') !== false, 'HTTP: POST ohne CSRF-Token → abgelehnt');
    $sid = ''; foreach ((array)@file($jar) as $l) { $p = explode("\t", trim((string)$l)); if (count($p) >= 7 && in_array($p[5], ['GHOSTNODE', '__Host-GHOSTNODE'], true)) $sid = $p[6]; }
    $r = $req($port, '/auth-telegram.php?go=login&next=dashboard.php', $jar); parse_str((string)parse_url($r['loc'], PHP_URL_QUERY), $q); $s = substr((string)$q['return_to'], -32);
    $sid = ''; foreach ((array)@file($jar) as $l) { $p = explode("\t", trim((string)$l)); if (count($p) >= 7 && in_array($p[5], ['GHOSTNODE', '__Host-GHOSTNODE'], true)) $sid = $p[6]; }
    $r = $req($port, '/auth-telegram.php', $jar, ['s' => str_repeat('a', 32), 'r' => $enc, '_csrf' => csrf_token_for($sid)]);
    t(strpos($r['loc'], 'error=') !== false && strpos($r['loc'], 'dashboard.php') !== 0, 'HTTP: fremde Kennung (Login-CSRF) → abgelehnt');
    $r = $req($port, '/auth-telegram.php?go=login&next=dashboard.php', $jar); parse_str((string)parse_url($r['loc'], PHP_URL_QUERY), $q); $s = substr((string)$q['return_to'], -32);
    $sid = ''; foreach ((array)@file($jar) as $l) { $p = explode("\t", trim((string)$l)); if (count($p) >= 7 && in_array($p[5], ['GHOSTNODE', '__Host-GHOSTNODE'], true)) $sid = $p[6]; }
    $data = $d('5001');
    $enc = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
    $r = $req($port, '/auth-telegram.php', $jar, ['s' => $s, 'r' => $enc, '_csrf' => csrf_token_for($sid)]);
    t($r['loc'] === 'dashboard.php', 'HTTP: Fragment-Antwort per POST mit Kennung + CSRF → angemeldet, weiter zu next');
    $r = $req($port, '/auth-telegram.php?go=link', $jar); parse_str((string)parse_url($r['loc'], PHP_URL_QUERY), $q); $s = substr((string)($q['return_to'] ?? ''), -32);
    $sid = ''; foreach ((array)@file($jar) as $l) { $p = explode("\t", trim((string)$l)); if (count($p) >= 7 && in_array($p[5], ['GHOSTNODE', '__Host-GHOSTNODE'], true)) $sid = $p[6]; }
    $enc = rtrim(strtr(base64_encode(json_encode($d('5001'))), '+/', '-_'), '=');
    $r = $req($port, '/auth-telegram.php', $jar, ['s' => $s, 'r' => $enc, '_csrf' => csrf_token_for($sid)]);
    t(preg_match('/^admin\.php\?tab=account&k=verknuepfungen&msg=[^#]+#tglink$/', $r['loc']) === 1, 'HTTP: Verknüpfen → Meldung vor dem Anker (#tglink), nicht im Fragment');
    $r = $req($port, '/auth-telegram.php?go=login', $jar . 'x');
    parse_str((string)parse_url($r['loc'], PHP_URL_QUERY), $q); $s = substr((string)$q['return_to'], -32);
    $data = $d('5001', time() - 1);
    $r = $req($port, '/auth-telegram.php?s=' . $s . '&' . http_build_query($data), $jar . 'x');
    t($r['loc'] === 'dashboard.php', 'HTTP: Antwort als Parameter (wie data-auth-url) → angemeldet');
    $r = $req($port, '/auth-telegram.php?s=' . $s . '&' . http_build_query($data), $jar . 'x');
    t(strpos($r['loc'], 'error=') !== false, 'HTTP: Parameter-Antwort ein zweites Mal → abgelehnt');
    proc_terminate($proc); proc_close($proc);
} catch (Throwable $e) { t(false, 'HTTP: ' . $e->getMessage()); }
t(strpos((string)@file_get_contents($tmp . '/srv.log'), $secretPart) === false, 'Token nicht im Server-Log');

exec('rm -rf ' . escapeshellarg($tmp));
echo "\ntglogin_test ($engine): $n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
