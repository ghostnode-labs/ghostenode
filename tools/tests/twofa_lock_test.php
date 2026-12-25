<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 🔒 Sperre nach Leerlauf (inc/core/twofa_lock.php, sperre.php, assets/js/lock.js; Besitzerin 2026-12-13 „Nach 60 Min Sperre,
 * kein Logout.“): wer gesperrt wird, Sperre nach Leerlauf (Standard 60 Minuten) ohne Abmelden, Anfragen gesperrt (423/Sperrseite),
 * Not-Aus + Abmelden bleiben erreichbar, Entsperren je Stufe (Passkey mit UV; Passwort + Code nur unterhalb „passkey“), Bremse + Audit,
 * Bereich (Zentrale / ganze Seite). Nur Testkonten, Test-Authenticator, kein Netz.
 *   php tools/tests/twofa_lock_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/twofa_lock_test.php (MySQL/MariaDB-Testdatenbank)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnlk-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require_once __DIR__ . '/lib/wa_testauth.php';
require_once __DIR__ . '/_csrf.php';
ob_start();
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
$tag = bin2hex(random_bytes(3));
$pw = 'Test-Passwort-123!';
$SEC = 'JBSWY3DPEHPK3PXP';
foreach (['twofa_roles', 'twofa_perms', 'twofa_owner_nologin', 'twofa_owner_passkey', 'twofa_pk_idle', 'twofa_lock_site', 'webauthn_rp_id', 'pw_admin_2fa', 'discord_nsfw_off'] as $k) set_setting($k, '');
$O = 'http://localhost';
$audits = fn(string $action) => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE action = ' . $db->quote($action))->fetchColumn();
$tfa = function (int $uid) use ($db, $SEC) { $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([crypto_encrypt('totp', $SEC), $uid]); };
$code = function (int $uid, int $d = 0) use ($SEC) { set_setting('totp_last_' . $uid, '0'); return totp_code($SEC, intdiv(time(), 30) + $d); };
$login = function (int $uid, array $factors) { $x = user_load($uid); $_SESSION = ['auth' => ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false), 'factors' => $factors]]; return current_user(true); };
$reg = function (array $u, WatAuth $a) use ($O) { $opt = webauthn_reg_options($u); return webauthn_reg_finish($u, $a->reg($opt['rp']['id'], pk_b64u_dec($opt['challenge']), $O), 'Test'); };
$age = function (int $min) { $_SESSION['gn_lock']['last'] = time() - $min * 60; };
$clear = function (string $name) { auth_clear_fails(); auth_account_clear($name); };

// ---------- Konten
$owner = auth_account();
if (!$owner) { auth_create('tlown' . $tag, $pw, 1, 'Besitzerin'); $owner = auth_account(); }
$OWN = (int)$owner['id']; $ownName = (string)$owner['username']; $tfa($OWN);
$db->prepare('INSERT INTO roles (name, kind, position) VALUES (?, ?, ?)')->execute(['TlA' . $tag, 'normal', 30]); $RA = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$RA, 'admin.access']);
$db->prepare('INSERT INTO roles (name, kind, position) VALUES (?, ?, ?)')->execute(['TlM' . $tag, 'normal', 31]); $RM = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$RM, 'budget.access']);
$A = auth_create('tla' . $tag, $pw, $RA);                 // Admin ohne 2FA
$M = auth_create('tlm' . $tag, $pw, $RM); $tfa($M);       // Mitglied ohne Admin-Zugang
t($OWN > 0, 'Testaufbau (' . $engine . ')');

// ---------- 1. Für wen
t(twofa_lock_applies(user_load($OWN)) && twofa_lock_applies(user_load($A)) && !twofa_lock_applies(user_load($M)), 'gilt für Besitzerin und Admin-Zugang, nicht für normale Mitglieder');
t(twofa_lock_in_scope('admin.php') && twofa_lock_in_scope('pma.php') && !twofa_lock_in_scope('dashboard.php') && !twofa_lock_in_scope('sperre.php'), 'Bereich: Admin-Zentrale immer, sonst nur mit Einstellung; sperre.php nie');
set_setting('twofa_lock_site', '1');
t(twofa_lock_in_scope('dashboard.php') && !twofa_lock_in_scope('session.php'), 'Einstellung „ganze Seite“: alle Seiten außer Entsperren/Sitzungs-Wächter');
set_setting('twofa_lock_site', '');

// ---------- 2. Sperre nach Leerlauf, kein Abmelden
$mO = $login($OWN, ['password', 'totp']);
$st = twofa_lock_eval($mO);
t($st['applies'] && !$st['locked'] && $st['idle'] === 60 && $st['left'] > 3590, 'frische Sitzung: offen, Standard 60 Minuten');
$age(59); $st = twofa_lock_eval($mO, true);
t(!$st['locked'] && $st['left'] > 3590, 'Aktivität vor Ablauf verlängert');
$a0 = $audits('Sitzung gesperrt (Leerlauf)');
$age(61); $st = twofa_lock_eval($mO, true);
t($st['locked'] && $audits('Sitzung gesperrt (Leerlauf)') === $a0 + 1, 'nach 60 Minuten ohne Aktivität: gesperrt, protokolliert');
t((int)($_SESSION['auth']['uid'] ?? 0) === $OWN && current_user(true) && (int)current_user()['id'] === $OWN, 'kein Abmelden: die Anmeldung bleibt bestehen');
t(twofa_lock_eval($mO, true)['locked'] && $audits('Sitzung gesperrt (Leerlauf)') === $a0 + 1, 'Aktivität hebt die Sperre nicht auf (nur einmal protokolliert)');

// ---------- 3. Entsperren je Stufe
$m = twofa_lock_methods(user_load($OWN));
t($m['password'] && $m['totp'] && !$m['passkey'], 'ohne Passkey, mit Code: Passwort + Code');
$f0 = $audits('Entsperren fehlgeschlagen');
t(throws(fn() => twofa_lock_unlock_password($mO, $pw, '000000'), '/falsch/') && twofa_lock_eval($mO)['locked'], 'Passwort ohne gültigen Code: bleibt gesperrt');
t(throws(fn() => twofa_lock_unlock_password($mO, 'falsch', $code($OWN)), '/falsch/') && $audits('Entsperren fehlgeschlagen') === $f0 + 2, 'falsches Passwort: bleibt gesperrt, Fehlversuche protokolliert');
$clear($ownName);
twofa_lock_unlock_password($mO, $pw, $code($OWN));
t(!twofa_lock_eval($mO)['locked'] && $audits('Sitzung entsperrt') >= 1, 'Passwort + Code: entsperrt, protokolliert');
// Bremse je Sperre
twofa_lock_now($mO);
$_SESSION['gn_lock']['tries'] = TWOFA_LOCK_MAX_TRIES; $_SESSION['gn_lock']['try_at'] = time();
t(throws(fn() => twofa_lock_unlock_password($mO, $pw, $code($OWN)), '/Zu viele/') && twofa_lock_eval($mO)['locked'], 'nach ' . TWOFA_LOCK_MAX_TRIES . ' Fehlversuchen: Pause, auch das richtige Passwort wirkt nicht');
$_SESSION['gn_lock']['tries'] = 0; $clear($ownName);
// Admin ohne 2FA: Passwort allein (wie die Anmeldung)
$mA = $login($A, ['password']); twofa_lock_eval($mA); $age(61); twofa_lock_eval($mA);
$mm = twofa_lock_methods(user_load($A));
t($mm['password'] && !$mm['totp'] && twofa_lock_eval($mA)['locked'], 'Konto ohne zweiten Faktor: gesperrt, Entsperren mit Passwort');
twofa_lock_unlock_password($mA, $pw, '');
t(!twofa_lock_eval($mA)['locked'], '… entsperrt');
// Stufe „passkey“: nur Passkey mit UV
$KA = new WatAuth(); $mO = $login($OWN, ['password', 'totp']); $reg(user_load($OWN), $KA);
set_setting('twofa_owner_passkey', (string)$OWN);
$m = twofa_lock_methods(user_load($OWN));
t($m['passkey'] && !$m['password'] && !$m['totp'], 'Stufe „passkey“: nur Passkey');
twofa_lock_now($mO); $clear($ownName);
t(throws(fn() => twofa_lock_unlock_password($mO, $pw, $code($OWN)), '/nur mit Passkey/') && twofa_lock_eval($mO)['locked'], 'Stufe „passkey“: Passwort + Code abgelehnt');
$clear($ownName);
$opt = webauthn_login_options('uvstep', $OWN);
t(($opt['userVerification'] ?? '') === 'required', 'Entsperren mit Passkey fordert userVerification = required');
t(throws(fn() => webauthn_login_finish('uvstep', $KA->get($opt['rpId'], pk_b64u_dec($opt['challenge']), $O, false), $OWN), '/Prüfung am Gerät/') && twofa_lock_eval($mO)['locked'], 'Passkey ohne UV-Flag: bleibt gesperrt');
$clear($ownName);
$opt = webauthn_login_options('uvstep', $OWN);
[$uu, $row] = webauthn_login_finish('uvstep', $KA->get($opt['rpId'], pk_b64u_dec($opt['challenge']), $O, true), $OWN);
twofa_lock_unlock_passkey($uu, $row);
t(!twofa_lock_eval($mO)['locked'] && twofa_pk_gate_ok($mO), 'Passkey mit UV: entsperrt, Tor der Zentrale gleich mit offen');
set_setting('twofa_owner_passkey', '');

// ---------- 4. Bereich ändern: nur Besitzerin, Senken mit Geräte-Freigabe
$mO = $login($OWN, ['password', 'totp']); test_2fa_session((int)($OWN));
twofa_request($mO, 'sperre seite');
t(twofa_lock_site(), 'Besitzerin: Sperre für die ganze Seite (Schutz steigt → sofort)');
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'approvers' => ['state' => 'an', 'count' => 1, 'fps' => [str_repeat('a', 64)]]]));
$r = twofa_request($mO, 'sperre zentrale');
t(twofa_lock_site() && str_contains($r, 'Admin-App'), '… zurück auf „nur Zentrale“ (Schutz sinkt): nur über Geräte-Freigabe');
@unlink(SV_DIR . '/status.json');
$mA = $login($A, ['password']); test_2fa_session((int)($A));
t(throws(fn() => twofa_request($mA, 'sperre zentrale'), '/nur die Besitzerin/'), 'Admin: kann den Bereich nicht ändern');
set_setting('twofa_lock_site', '');

// ---------- 5. HTTP: gesperrte Anfragen, Not-Aus, Abmelden, kein Logout
$cfg = $tmp . '/cfg.json'; file_put_contents($cfg, json_encode($GLOBALS['__db_cfg'] ?? null));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($cfg, true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($u, 13))); $_SESSION["auth"]["factors"] = ["password", "totp"]; echo "ok"; exit; }'
    . ' if (strpos($u, "/__age/") === 0) { require "inc/core/pages.php"; auth_session(); $_SESSION["gn_lock"]["last"] = time() - (int)substr($u, 7) * 60; echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["admin.php", "sperre.php", "discord.php", "session.php", "dashboard.php", "me.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$HO = 'http://localhost:' . $port;
$req = function (string $path, string $jar, $post = null, array $hdr = []) use ($HO, $port): array {
    $hdr = array_merge(['Origin: ' . $HO], $hdr, test_csrf_hdr($jar));
    $ch = curl_init($HO . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1'],
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $c, 'head' => urldecode(substr($r, 0, $hs)), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
};
$NAV = ['Sec-Fetch-Mode: navigate', 'Sec-Fetch-Dest: document', 'Accept: text/html'];
$FETCH = ['Sec-Fetch-Mode: cors', 'Sec-Fetch-Dest: empty', 'Accept: application/json'];
try {
    $jar = $tmp . '/jar_own'; @unlink($jar); $req('/__testlogin/' . $OWN, $jar);
    $r = $req('/admin.php?tab=overview', $jar, null, $NAV);
    t($r['code'] === 200 && str_contains($r['body'], 'data-gn-lock') && str_contains($r['body'], 'data-locked="0"'), 'HTTP: Zentrale offen, Sperr-Skript eingebunden (data-Attribute, kein Inline-Skript)');
    $req('/__age/61', $jar);
    $r = $req('/admin.php?tab=overview', $jar, null, $NAV);
    t($r['code'] === 423 && str_contains($r['body'], 'data-locked="1"') && !str_contains($r['body'], 'announce_save'), 'HTTP: nach 60 Minuten Leerlauf Sperrseite (423), nichts aus der Zentrale');
    $r = $req('/admin.php?sv_procs=1', $jar, null, $FETCH);
    t($r['code'] === 423 && !empty($r['json']['locked']), 'HTTP: Hintergrund-Abfrage → 423 JSON {locked}');
    $r = $req('/admin.php', $jar, ['tab' => 'overview', 'action' => 'announce_save', 'text' => 'TL ' . $tag, 'level' => 'info']);
    t($r['code'] === 423 && !str_contains((string)setting_db('announcement'), 'TL ' . $tag), 'HTTP: Aktion während der Sperre abgelehnt, nichts gespeichert');
    $r = $req('/admin.php', $jar, ['tab' => 'overview', 'action' => 'announce_save', 'text' => 'TL ' . $tag . ' nav', 'level' => 'info'], $NAV);
    t($r['code'] === 423 && str_contains($r['body'], 'data-locked="1"') && $r['json'] === null && !str_contains((string)setting_db('announcement'), 'TL ' . $tag), 'HTTP: abgeschicktes HTML-Formular (Navigation, POST) während der Sperre → Sperrseite statt JSON, nichts gespeichert');
    $r = $req('/admin.php', $jar, ['tab' => 'overview', 'action' => 'announce_save', 'text' => 'TL ' . $tag, 'level' => 'info'], ['Sec-Fetch-Mode: cors', 'Sec-Fetch-Dest: empty', 'Accept: text/html']);
    t($r['code'] === 423 && !empty($r['json']['locked']), 'HTTP: fetch-POST (cors) bekommt weiter JSON {locked}');
    $r = $req('/admin.php', $jar, ['tab' => 'overview', 'action' => 'announce_save', 'text' => 'TL ' . $tag, 'level' => 'info'], ['Accept: text/html,application/xhtml+xml']);
    t($r['code'] === 423 && str_contains($r['body'], 'data-locked="1"') && !str_contains((string)setting_db('announcement'), 'TL ' . $tag), 'HTTP: älterer Browser (Accept text/html, ohne Sec-Fetch) → Sperrseite');
    $r = $req('/admin.php?tab=overview&api=x', $jar, null, array_merge($NAV, ['X-Requested-With: com.android.chrome']));
    t($r['code'] === 423 && str_contains($r['body'], 'data-locked="1"') && $r['json'] === null, 'HTTP: Navigation mit ?api= und App-Browser-Kopfzeile (X-Requested-With: Paketname) → Sperrseite statt rohem JSON');
    $r = $req('/admin.php?sv_procs=1', $jar, null, ['X-Requested-With: XMLHttpRequest']);
    t($r['code'] === 423 && !empty($r['json']['locked']), 'HTTP: XMLHttpRequest ohne Sec-Fetch → weiter JSON {locked}');
    $r = $req('/session.php?a=check', $jar);
    t(!empty($r['json']['in']), 'HTTP: Sitzungs-Wächter meldet weiter „angemeldet“ (kein Logout)');
    $r = $req('/sperre.php?a=state', $jar);
    t(!empty($r['json']['locked']), 'HTTP: sperre.php meldet die Sperre');
    $r = $req('/discord.php', $jar, ['act' => 'nsfw_off'], ['Accept: application/json']);
    t($r['code'] !== 423 && setting_db('discord_nsfw_off') === '1', 'HTTP: Not-Aus (nsfw_off) bleibt während der Sperre erreichbar und wirkt');
    set_setting('discord_nsfw_off', '');
    $r = $req('/sperre.php?a=pw', $jar, json_encode(['password' => $pw, 'code' => '000000']), ['Content-Type: application/json']);
    $r2 = $req('/sperre.php?a=state', $jar);
    t($r['code'] === 403 && !empty($r2['json']['locked']), 'HTTP: Entsperren mit falschem Code abgelehnt');
    auth_clear_fails(); auth_account_clear($ownName);
    $r = $req('/sperre.php?a=pw', $jar, json_encode(['password' => $pw, 'code' => $code($OWN)]), ['Content-Type: application/json']);
    $r2 = $req('/admin.php?tab=overview', $jar, null, $NAV);
    t(!empty($r['json']['ok']) && $r2['code'] === 200 && str_contains($r2['body'], 'announce_save'), 'HTTP: Passwort + Code → entsperrt, Zentrale wieder da');
    // ganze Seite
    set_setting('twofa_lock_site', '1');
    $req('/__age/61', $jar);
    $r = $req('/dashboard.php', $jar, null, $NAV);
    t($r['code'] === 423 && str_contains($r['body'], 'data-locked="1"'), 'HTTP: Einstellung „ganze Seite“ → auch das Dashboard gesperrt');
    $r = $req('/discord.php', $jar, ['act' => 'status'], ['Accept: application/json']);
    t($r['code'] === 423, 'HTTP: „ganze Seite“: andere Aktionen auf discord.php gesperrt');
    $r = $req('/discord.php', $jar, ['act' => 'nsfw_off'], ['Accept: application/json']);
    t($r['code'] !== 423 && setting_db('discord_nsfw_off') === '1', 'HTTP: „ganze Seite“: Not-Aus trotzdem erreichbar');
    set_setting('discord_nsfw_off', ''); set_setting('twofa_lock_site', '');
    $r = $req('/dashboard.php', $jar, null, $NAV);
    t($r['code'] !== 423, 'HTTP: nur Zentrale → Dashboard bleibt offen (Sperre gilt dort nicht)');
    // Abmelden geht gesperrt
    $r = $req('/admin.php', $jar, ['action' => 'logout']);
    $r2 = $req('/session.php?a=check', $jar);
    t($r['code'] === 302 && empty($r2['json']['in']), 'HTTP: Abmelden geht auch gesperrt');
    // Stufe „passkey“ über sperre.php: Passwort + Code abgelehnt, Passkey ohne UV abgelehnt, mit UV entsperrt
    set_setting('twofa_owner_passkey', (string)$OWN);
    $jar = $tmp . '/jar_own2'; @unlink($jar); $req('/__testlogin/' . $OWN, $jar); $req('/sperre.php?a=state', $jar); $req('/__age/61', $jar);
    auth_clear_fails(); auth_account_clear($ownName);
    $r = $req('/sperre.php?a=pw', $jar, json_encode(['password' => $pw, 'code' => $code($OWN)]), ['Content-Type: application/json']);
    t($r['code'] === 403 && str_contains((string)($r['json']['error'] ?? ''), 'nur mit Passkey'), 'HTTP: Stufe „passkey“ – Passwort + Code entsperren nicht');
    auth_clear_fails(); auth_account_clear($ownName);
    $j = ['Content-Type: application/json'];
    $o = $req('/sperre.php?a=pk_options', $jar, '{}', $j)['json']['options'] ?? [];
    $r = $req('/sperre.php?a=pk_finish', $jar, json_encode(['credential' => $KA->get('localhost', (string)pk_b64u_dec($o['challenge'] ?? ''), $HO, false)]), $j);
    t(($o['userVerification'] ?? '') === 'required' && !empty($r['json']['error']) && !empty($req('/sperre.php?a=state', $jar)['json']['locked']), 'HTTP: Passkey ohne Prüfung am Gerät entsperrt nicht');
    auth_clear_fails(); auth_account_clear($ownName);
    $o = $req('/sperre.php?a=pk_options', $jar, '{}', $j)['json']['options'] ?? [];
    $r = $req('/sperre.php?a=pk_finish', $jar, json_encode(['credential' => $KA->get('localhost', (string)pk_b64u_dec($o['challenge'] ?? ''), $HO, true)]), $j);
    $r2 = $req('/admin.php?tab=overview', $jar, null, $NAV);
    t(!empty($r['json']['ok']) && $r2['code'] === 200 && str_contains($r2['body'], 'announce_save'), 'HTTP: Passkey mit PIN/Biometrie → entsperrt, Zentrale offen (ohne zweites Tor)');
    set_setting('twofa_owner_passkey', '');
    // normales Mitglied: nie gesperrt
    $jar2 = $tmp . '/jar_m'; @unlink($jar2); $req('/__testlogin/' . $M, $jar2); $req('/__age/600', $jar2);
    set_setting('twofa_lock_site', '1');
    $r = $req('/dashboard.php', $jar2, null, $NAV);
    t($r['code'] !== 423 && !str_contains($r['body'], 'data-gn-lock'), 'HTTP: normales Mitglied wird nie gesperrt (kein Sperr-Skript)');
    set_setting('twofa_lock_site', '');
} finally {
    proc_terminate($proc);
}
if ($fails) echo @file_get_contents($tmp . '/srv.log');
$js = (string)file_get_contents($root . '/assets/js/lock.js');
t(str_contains($js, 'BroadcastChannel') && str_contains($js, "'storage'") && str_contains($js, 'prefers-reduced-transparency') && str_contains($js, 'backdrop-filter') && str_contains($js, 'inert'),
    'lock.js: Tabs teilen die Sperre, Unschärfe nur auf der Ebene mit Ersatz bei „Transparenz reduzieren“, Seite darunter inert (Eingaben bleiben)');

// ---------- Code gilt nur mit brauchbarem Geheimnis
$st = intdiv(time(), 30);
t(totp_verify($SEC, totp_code($SEC, $st)) > 0 && totp_verify('', totp_code('', $st)) === 0 && totp_verify('ABCD', totp_code('ABCD', $st)) === 0, 'Code-Prüfung: leeres oder zu kurzes Geheimnis gilt nie');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['gcm:' . base64_encode(random_bytes(60)), $M]); set_setting('totp_last_' . $M, '0'); $GLOBALS['__user_cache'] = [];
t(totp_check_login(user_load($M), totp_code('', $st)) === '', 'nicht lesbares Geheimnis: Anmeldung mit Code abgelehnt');

echo ($fails ? "✖ $fails von $n fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);

function setting_db(string $k): string { $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$k]); return (string)$st->fetchColumn(); }
