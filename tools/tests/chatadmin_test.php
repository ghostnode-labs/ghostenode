<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für den 🛠 GhostChat-Admin (inc/modules/chatadmin.php, chatadmin-gate.php, tools/chatadmin-tor.php, Karte inc/admin/matrix_card.php):
 * Einstellung (fail closed), Entscheidung (nur RootAdmins + Besitzerin, frische Bestätigung, nie aus Anmeldungen ohne 2FA, Not-Aus, Vorschau),
 * Ticket + Tor-Sitzung (Bindung, einmalig, Generation, Leerlauf, Not-Aus → 503), Schnittstellen-Filter (feste Liste, Token gehört zum
 * Konto, Login nur m.login.token, SSO-Rücksprung, System-Konto unantastbar, Admin-Recht nie über die Oberfläche, keine neuen Konten,
 * 🔞-Räume aus Listen gefiltert und als Ziel abgelehnt, Liste nicht lesbar → Raum-Funktionen gesperrt, Besitzerin mit Darkroom-Tor sieht sie),
 * Audit (jeder Aufruf, 🔞-IDs maskiert). Nur Testdaten – Synapse ist eine Attrappe (kein Netz), keine echten Konten.
 *   php tools/tests/chatadmin_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/chatadmin_test.php (MySQL/MariaDB-Testdatenbank)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmxa-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/chatadmin-gate.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/oidc.php';
require_once $root . '/inc/modules/chat18.php';
require_once $root . '/inc/modules/chatadmin.php';
require_once $root . '/inc/admin/server_tab.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function hdr(array $h, string $name): string { foreach ($h as $x) if (stripos($x, $name . ':') === 0) return trim(substr($x, strlen($name) + 1)); return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('darkroom_sperre', 'weich');
ch18_schema(); $db->exec('DELETE FROM chat18_rooms');

// ---------- Einstellung (Schlüssel nur zur Laufzeit gebaut, Datei 0640) ----------
$KEY = str_repeat('Kq7', 22);
$GEN = bin2hex(random_bytes(16));
$conf = $tmp . '/matrix-admin.env';
$excl = $tmp . '/matrix-ausschluss.json';
putenv('GN_MXADMIN_CONF=' . $conf);
$body = fn(array $o = []) => implode("\n", array_map(fn($k, $v) => "$k='$v'", array_keys($o + $GLOBALS['CONFV']), $o + $GLOBALS['CONFV'])) . "\n";
$CONFV = ['MXA_HOST' => 'chat.site.test', 'MXA_HS' => 'matrix.site.test', 'MXA_SN' => 'site.test', 'MXA_SITE' => 'https://site.test', 'MXA_API' => 'http://127.0.0.1:18130',
    'MXA_BOT' => '@gnsystem:site.test', 'MXA_IDP' => 'oidc-ghostnode', 'MXA_EXCLUDE' => $excl, 'MXA_GEN' => $GEN, 'MXA_KEY' => $KEY];
$writeConf = function (string $b, int $mode = 0640) use ($conf) { file_put_contents($conf, $b); chmod($conf, $mode); mxa_conf(true); };
$writeConf($body());
$C = mxa_conf(true);
t($C !== null && $C['host'] === 'chat.site.test' && $C['hs'] === 'matrix.site.test' && $C['bot'] === '@gnsystem:site.test', 'Einstellung gelesen (' . $engine . ')');
$writeConf($body(), 0644); t(mxa_conf() === null, 'fail closed: Einstellung für Andere lesbar → zu');
$writeConf($body(['MXA_API' => 'http://10.0.0.5:18130'])); t(mxa_conf() === null, 'fail closed: Schnittstelle nicht 127.0.0.1 → zu');
$writeConf($body(['MXA_HOST' => 'matrix.site.test'])); t(mxa_conf() === null, 'fail closed: Admin-Host = Homeserver-Host → zu');
$writeConf($body(['MXA_KEY' => 'kurz'])); t(mxa_conf() === null, 'fail closed: zu kurzer Schlüssel → zu');
$writeConf($body(['MXA_EXCLUDE' => $tmp . '/../x.json'])); t(mxa_conf() === null, 'fail closed: Ausschluss-Pfad mit .. → zu');
unlink($conf); mxa_conf(true);
[$code] = mxa_tor('pruefen', ['HTTP_HOST' => 'chat.site.test'], [], []);
[$code2] = mxa_tor('api', ['HTTP_HOST' => 'chat.site.test', 'REQUEST_URI' => '/admin-api/_synapse/admin/v2/users'], [], []);
t($code === 403 && $code2 === 503 && mxa_url() === '', 'aus (keine Einstellung): Tor lässt niemanden durch, kein Link');
$writeConf($body());
file_put_contents($excl, json_encode(['v' => 1, 'rooms' => ['!adult1:site.test']]));

// ---------- Konten ----------
$TOTP = str_repeat('A', 16);   // nur Testwert (Base32)
$mkv = function (int $uid) use ($tag) {
    $va = 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")
        ->execute([$va, 'VR' . $uid, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
};
auth_create('mxaown' . $tag, 'Test-Passwort-123!', 1, 'Besitzerin');
$OWN = auth_owner_id();
$R = auth_create('mxaroot' . $tag, 'Test-Passwort-123!', 1, 'Root');      // Superuser-Liste
$A = auth_create('mxaadm' . $tag, 'Test-Passwort-123!', 1, 'Admin');      // Administrator, aber kein RootAdmin
foreach ([$OWN, $R, $A] as $id) $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $id]);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\nmxaroot$tag\n");
t(mxa_is_rootadmin(user_load($R)) && mxa_is_rootadmin(user_load($OWN)) && !mxa_is_rootadmin(user_load($A)), 'RootAdmin: Superuser-Liste + Besitzerin; Administrator-Rolle allein nicht');
$p = user_load($R); $p['preview'] = 1; t(!mxa_is_rootadmin($p) && mxa_deny_reason($p) === 'vorschau', 'nie während „Ansicht als Rolle“');

$sess = function (int $uid, array $factors = ['password', 'totp'], bool $stepup = true, bool $no2fa = false) use ($db) {
    $wsid = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute([$wsid, $uid, '127.0.0.1', 'test']);
    $_SESSION = ['auth' => ['uid' => $uid, 'sid' => $wsid, 'version' => 1, 'last' => time(), 'factors' => $factors, 'rec' => false] + ($no2fa ? ['no2fa' => 1] : [])];
    // 2026-12-19: keine frische Bestätigung mehr – $stepup bleibt als Parameter, die Faktoren der Anmeldung entscheiden
    current_user(true);
    return $wsid;
};

// ---------- Entscheidung beim Einlass ----------
$why = fn(int $id) => mxa_issue_reason(user_load($id));
// Besitzerin 2026-12-13 „A“: Synapse-Admin (und damit dieses Tor) nur, wer selbst durchs 🔞-Tor käme – sonst klare Meldung statt Fehler nach der Anmeldung
$sess($R); t($why($R) === 'synapse_18' && str_contains(mxa_reason_text('synapse_18'), 'Verified 18+'), 'RootAdmin ohne Verified 18+ → nein (kein Synapse-Admin nach „A“), klare Meldung');
$mkv($R);
$sess($R); t($why($R) === '', 'RootAdmin + Verified 18+ + Zwei-Faktor-Anmeldung + frische Bestätigung → Einlass');
$sess($A); t($why($A) === 'recht', 'Administrator ohne Superuser-Eintrag → nein');
$sess($R, ['password', 'totp'], false); t($why($R) === '', '2026-12-19: 2FA-Anmeldung genügt – keine erneute Bestätigung (Passwort + 2FA)');
$sess($R, ['password'], true, true); t($why($R) === 'no2fa', 'Anmeldung ohne zweiten Faktor (Schalter der Besitzerin) → nie');
$sess($R, ['password'], true); t($why($R) === 'zweifaktor_anmeldung', 'diese Anmeldung ohne zweiten Faktor → nein');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['', $R]);
$sess($R); t($why($R) === 'zweifaktor', 'Konto ohne Zwei-Faktor → nein');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $R]);
set_setting('discord_nsfw_off', '1'); $sess($R); t($why($R) === 'panik', 'Not-Aus → nein'); set_setting('discord_nsfw_off', '');
$sess($OWN); t($why($OWN) === 'synapse_liste' && str_contains(mxa_reason_text('synapse_liste'), 'ghostnode rootadmin add'),
    'Besitzerin ohne Eintrag auf der RootAdmin-Liste → Hinweis (der Abgleich macht nur Namen der Liste zu Synapse-Admins)');
$mkv($OWN); file_put_contents(SV_SUPERUSERS_FILE, "mxaroot$tag\nmxaown$tag\n");
$sess($OWN); t($why($OWN) === '', 'Besitzerin auf der Liste + Verified 18+ + frische Bestätigung → Einlass');
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$OWN]); file_put_contents(SV_SUPERUSERS_FILE, "mxaroot$tag\n");
file_put_contents(SV_SUPERUSERS_FILE, ''); $sess($R); t($why($R) === 'recht', 'Superuser-Liste leer → niemand außer der Besitzerin (fail closed)');
file_put_contents(SV_SUPERUSERS_FILE, "mxaroot$tag\n");

// ---------- Tor: start → Ticket → einlass → pruefen ----------
$srv = fn(string $m = 'GET', string $uri = '/admin/') => ['HTTP_HOST' => 'chat.site.test', 'REQUEST_METHOD' => $m, 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '127.0.0.' . random_int(2, 250)];
[$c1, $h1] = mxa_tor('start', $srv('GET', '/admin/#/users'), [], []);
$loc = hdr($h1, 'Location'); $sc = hdr($h1, 'Set-Cookie');
t($c1 === 302 && str_starts_with($loc, 'https://site.test/chatadmin-gate.php?r=%2Fadmin%2F') && preg_match('/[?&]b=[A-Za-z0-9_-]{43}$/', $loc) && str_contains($sc, MXA_BIND_COOKIE) && str_contains($sc, 'HttpOnly') && str_contains($sc, 'Secure'),
    'ohne Sitzung: 302 zur Webseite mit Rücksprung + Browser-Bindung (Cookie HttpOnly/Secure)');
[$c1, $h1] = mxa_tor('start', $srv('GET', '/admin/../../etc'), [], []); t(str_contains(hdr($h1, 'Location'), 'r=%2Fadmin%2F&'), 'Rücksprung nur auf /admin/…');
[$c1, $h1] = mxa_tor('start', $srv('GET', '/admin/?loginToken=lt123geheim'), [], []); t(str_contains(hdr($h1, 'Location'), 'r=%2Fadmin%2F&') && !str_contains(hdr($h1, 'Location'), 'lt123'), 'Rücksprung ohne Anfrage-Teil: SSO-Anmelde-Token wandert nie über die Webseite');
t(mxa_clean_return('/admin/?x=1#/rooms') === '/admin/#/rooms', 'Rücksprung behält den #-Teil (Ansichten von Synapse Admin)');
[$c1, $h1] = mxa_tor('start', $srv('POST', '/admin-api/x'), [], []); t($c1 === 401 && str_contains($h1[array_key_last($h1)], 'json'), 'POST ohne Sitzung → 401 (keine Weiterleitung)');
[$c1] = mxa_tor('pruefen', ['HTTP_HOST' => 'evil.test'], [], []); t($c1 === 403, 'fremder Host → 403');
$bindRaw = dr_b64u(random_bytes(32)); $BC = [MXA_BIND_COOKIE => $bindRaw];
$wsR = $sess($R);
$tok = mxa_ticket_issue(user_load($R), $wsR, '/admin/#/rooms', $C, mxa_bind_hash($bindRaw));
[$c1] = mxa_tor('einlass', $srv(), [MXA_BIND_COOKIE => dr_b64u(random_bytes(32))], ['t' => $tok]); t($c1 === 403, 'Einlass mit fremdem Browser (andere Bindung) → 403');
[$c1, $h1] = mxa_tor('einlass', $srv(), $BC, ['t' => $tok]);
$cookie = '';
foreach ($h1 as $x) if (preg_match('/^Set-Cookie: ' . preg_quote(MXA_COOKIE, '/') . '=([A-Za-z0-9_-]{43});/', $x, $m)) $cookie = $m[1];
t($c1 === 303 && hdr($h1, 'Location') === '/admin/#/rooms' && $cookie !== '', 'Einlass: Cookie + 303 auf den Rücksprung');
[$c1] = mxa_tor('einlass', $srv(), $BC, ['t' => $tok]); t($c1 === 403, 'Ticket zweimal → 403');
[$c1] = mxa_tor('pruefen', $srv(), [MXA_COOKIE => $cookie], []); t($c1 === 204, 'pruefen mit Sitzung → 204');
$tokA = mxa_ticket_issue(user_load($A), $sess($A), '/admin/', $C, mxa_bind_hash($bindRaw));
[$c1] = mxa_tor('einlass', $srv(), $BC, ['t' => $tokA]); t($c1 === 403, 'Ticket für Nicht-RootAdmin wird beim Einlass erneut geprüft → 403');
$ev = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostChat-Admin: Einlass verweigert'")->fetchColumn();
t($ev >= 1, 'verweigerter Einlass im Audit-Log');
// Generation (neues „admin an“) beendet alte Sitzungen
$writeConf($body(['MXA_GEN' => bin2hex(random_bytes(16))]));
[$c1] = mxa_tor('pruefen', $srv(), [MXA_COOKIE => $cookie], []); t($c1 === 401, 'neue Generation (admin aus/an) → alte Sitzung ungültig');
$writeConf($body()); $C = mxa_conf(true);
$newSession = function (int $uid) use ($C, $sess) { $ws = $sess($uid); return mxa_session_create($uid, $ws, (int)user_load($uid)['session_version'], $C); };
$cookie = $newSession($R);
[$c1] = mxa_tor('pruefen', $srv(), [MXA_COOKIE => $cookie], [], '', time() + MXA_IDLE + 5); t($c1 === 401, 'Leerlauf > 15 min → neu über die Webseite');
$cookie = $newSession($R);
set_setting('discord_nsfw_off', '1');
[$c1, $h1] = mxa_tor('pruefen', $srv(), [MXA_COOKIE => $cookie], []);
t($c1 === 403 && hdr($h1, 'X-Gn-Why') === 'panik' && (int)$db->query('SELECT COUNT(*) FROM mxa_sessions')->fetchColumn() === 0, 'Not-Aus: pruefen → 403 + X-Gn-Why: panik (nginx → 503), alle Sitzungen weg');
[$c1] = mxa_tor('api', $srv('GET', '/admin-api/_synapse/admin/v2/users'), [MXA_COOKIE => $cookie], []); t($c1 === 503, 'Not-Aus: Schnittstelle → 503');
set_setting('discord_nsfw_off', '');
$cookie = $newSession($R);
file_put_contents(SV_SUPERUSERS_FILE, '');
[$c1] = mxa_tor('pruefen', $srv(), [MXA_COOKIE => $cookie], [], '', time() + MXA_RECHECK + 1); t($c1 === 401, 'Superuser-Eintrag entfernt → Sitzung endet bei der nächsten Prüfung (≤ 1 min)');
file_put_contents(SV_SUPERUSERS_FILE, "mxaroot$tag\n");
$cookie = $newSession($R);
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$R]);
[$c1] = mxa_tor('pruefen', $srv(), [MXA_COOKIE => $cookie], [], '', time() + MXA_RECHECK + 1); t($c1 === 401, 'Verified 18+ weg → Sitzung endet bei der nächsten Prüfung (gleiche Bedingung wie der Abgleich)');
$mkv($R);

// ---------- Attrappe von Synapse ----------
$T = ['R' => 'tst' . bin2hex(random_bytes(12)), 'X' => 'tst' . bin2hex(random_bytes(12)), 'N' => 'tst' . bin2hex(random_bytes(12)), 'O' => 'tst' . bin2hex(random_bytes(12))];
$SYN = ['tokens' => [$T['R'] => '@rooty:site.test', $T['X'] => '@bob:site.test', $T['N'] => '@noadm:site.test', $T['O'] => '@own:site.test'],
    'users' => ['@rooty:site.test' => ['admin' => true, 'sub' => (string)$R], '@bob:site.test' => ['admin' => true, 'sub' => (string)$A], '@noadm:site.test' => ['admin' => false, 'sub' => (string)$R],
        '@own:site.test' => ['admin' => true, 'sub' => (string)$OWN], '@gnsystem:site.test' => ['admin' => true, 'sub' => ''], '@carl:site.test' => ['admin' => false, 'sub' => '77'],
        '@ghost:site.test' => ['admin' => false, 'sub' => '999999', 'locked' => true], '@okay:site.test' => ['admin' => false, 'sub' => (string)$A, 'locked' => true]],
    'rooms' => ['!pub:site.test' => ['creator' => '@carl:site.test', 'flag' => false], '!adult1:site.test' => ['creator' => '@gnsystem:site.test', 'flag' => true],
        '!adult2:site.test' => ['creator' => '@gnsystem:site.test', 'flag' => true], '!flag:site.test' => ['creator' => '@gnsystem:site.test', 'flag' => true],
        '!botok:site.test' => ['creator' => '@gnsystem:site.test', 'flag' => false],
        '!sneak:site.test' => ['creator' => '@carl:site.test', 'flag' => true, 'flagby' => '@carl:site.test']],   // Markierung selbst gesetzt (kein 🔞-Raum)
    'reports' => [1 => '!pub:site.test', 2 => '!adult1:site.test'], 'calls' => [], 'down' => false];
$GLOBALS['mxa_transport'] = function (string $method, string $path, ?string $token, ?string $body) use (&$SYN) {
    $SYN['calls'][] = [$method, $path, $token, $body];
    if ($SYN['down']) return [0, ''];
    $j = fn($d) => json_encode($d);
    $p = parse_url($path, PHP_URL_PATH); $seg = array_map('rawurldecode', explode('/', ltrim($p, '/')));
    $me = $token !== null ? ($SYN['tokens'][$token] ?? null) : null;
    if (preg_match('#^/_matrix/client/(r0|v3)/login$#', $p)) {
        if ($method === 'GET') return [200, $j(['flows' => [['type' => 'm.login.sso']]])];
        $b = json_decode((string)$body, true);
        $t = $SYN['login'][$b['token'] ?? ''] ?? null;
        return $t ? [200, $j(['user_id' => $SYN['tokens'][$t], 'access_token' => $t, 'home_server' => 'site.test', 'device_id' => 'DEV1'])] : [403, $j(['errcode' => 'M_FORBIDDEN'])];
    }
    if ($p === '/_matrix/client/versions') return [200, $j(['versions' => ['v1.11']])];
    if (!$me) return [401, $j(['errcode' => 'M_UNKNOWN_TOKEN'])];
    if (preg_match('#^/_matrix/client/(r0|v3)/logout$#', $p)) { $SYN['loggedout'][] = $token; return [200, '{}']; }
    if ($p === '/_matrix/client/v3/account/whoami') return [200, $j(['user_id' => $me])];
    if (str_starts_with($p, '/_synapse/admin/') && empty($SYN['users'][$me]['admin'])) return [403, $j(['errcode' => 'M_FORBIDDEN', 'error' => 'You are not a server admin'])];
    if ($seg[2] === 'v2' && $seg[3] === 'users' && isset($seg[4]) && count($seg) === 5) {
        $u = $SYN['users'][$seg[4]] ?? null;
        if (!$u) return [404, $j(['errcode' => 'M_NOT_FOUND'])];
        if ($method === 'PUT') { $SYN['put'] = json_decode((string)$body, true); return [200, $j(['name' => $seg[4]])]; }
        return [200, $j(['name' => $seg[4], 'admin' => $u['admin'], 'locked' => $u['locked'] ?? false, 'deactivated' => false, 'external_ids' => $u['sub'] !== '' ? [['auth_provider' => 'oidc-ghostnode', 'external_id' => $u['sub']]] : []])];
    }
    if ($p === '/_synapse/admin/v1/rooms') {
        $rs = []; foreach ($SYN['rooms'] as $id => $r) $rs[] = ['room_id' => $id, 'creator' => $r['creator'], 'name' => 'Raum ' . $id];
        return [200, $j(['rooms' => $rs, 'total_rooms' => count($rs), 'offset' => 0])];
    }
    if ($seg[2] === 'v1' && $seg[3] === 'rooms' && isset($seg[4])) {
        $r = $SYN['rooms'][$seg[4]] ?? null;
        if (!$r) return [404, $j(['errcode' => 'M_NOT_FOUND'])];
        if (($seg[5] ?? '') === 'state') return [200, $j(['state' => array_merge([['type' => 'm.room.create', 'state_key' => '', 'sender' => $r['creator']]], $r['flag'] ? [['type' => 'dev.ghostnode-labs.adult', 'state_key' => '', 'sender' => $r['flagby'] ?? $r['creator']]] : [])])];
        return [200, $j(['room_id' => $seg[4], 'name' => 'Raum'])];
    }
    if ($seg[2] === 'v2' && $seg[3] === 'rooms') return [200, $j(['delete_id' => 'del1'])];
    if ($p === '/_synapse/admin/v1/event_reports') {
        $l = []; foreach ($SYN['reports'] as $id => $rid) $l[] = ['id' => $id, 'room_id' => $rid];
        return [200, $j(['event_reports' => $l, 'total' => count($l)])];
    }
    if ($seg[3] === 'event_reports' && isset($seg[4])) return isset($SYN['reports'][(int)$seg[4]]) ? [200, $j(['id' => (int)$seg[4], 'room_id' => $SYN['reports'][(int)$seg[4]], 'event_json' => ['content' => ['body' => 'geheim']]])] : [404, '{}'];
    if (preg_match('#^/_synapse/admin/v1/users/[^/]+/joined_rooms$#', $p)) return [200, $j(['joined_rooms' => array_keys($SYN['rooms']), 'total' => count($SYN['rooms'])])];
    if (preg_match('#^/_matrix/client/(r0|v3)/publicRooms$#', $p)) return [200, $j(['chunk' => [['room_id' => '!pub:site.test'], ['room_id' => '!adult1:site.test']], 'total_room_count_estimate' => 2])];
    if (preg_match('#^/_matrix/client/(r0|v3)/directory/list/room/#', $p)) return [200, '{}'];
    return [200, $j(['ok' => true, 'path' => $p])];
};
// Zentrale: dieselben Konten, dieselbe Synapse-Attrappe, keine echten Zugänge.
require_once $root . '/inc/admin/ghostchat_tab.php';
$personal = $conf . '.' . $R . '.token';
$reject = static function (callable $fn): bool {
    try { $fn(); } catch (RuntimeException|InvalidArgumentException) { return true; }
    return false;
};
$sess($R);
$actor = user_load($R);
t($reject(fn()=>new GhostChatAdmin($actor)), 'Zentrale ohne persönlichen Zugang geschlossen');
file_put_contents($personal, $T['X']); chmod($personal, 0600);
t($reject(fn()=>new GhostChatAdmin($actor)), 'Fremder Matrix-Zugang abgelehnt');
file_put_contents($personal, $T['R']);
$sess($R, ['password','totp'], false);
t(gc_read_reason($actor) === '' && mxa_issue_reason($actor) === '', 'Zentrale: mit 2FA-Anmeldung Ansehen und Ändern ohne erneute Bestätigung (2026-12-19)');
$sess($R, ['password'], true, true);
t($reject(fn()=>new GhostChatAdmin($actor)) && gc_read_reason($actor) === 'no2fa', 'Zentrale: Anmeldung ohne zweiten Faktor → auch Ansehen nie');
$sess($R, ['password','totp'], false);
$oldTransport = $GLOBALS['mxa_transport'];
$GLOBALS['mxa_transport'] = function ($method, $path, $token, $body) use ($oldTransport) {
    $p = rawurldecode(explode('?', $path)[0]);
    if ($method === 'GET') {
        $fake = [
            '/_synapse/admin/v1/server_version'=>['server_version'=>'1.0'],
            '/_synapse/admin/v2/users'=>['users'=>[['name'=>'@carl:site.test','displayname'=>'<img>']], 'total'=>5, 'next_token'=>'20'],
            '/_synapse/admin/v1/statistics/users/media'=>['users'=>[['user_id'=>'@carl:site.test','media_count'=>1,'media_length'=>123]], 'total'=>1],
            '/_synapse/admin/v1/users/@carl:site.test/media'=>['media'=>[['media_id'=>'file','media_length'=>123]]],
            '/_synapse/admin/v1/whois/@carl:site.test'=>['devices'=>[['sessions'=>[['connections'=>[['last_seen'=>123456789]]]]]]],
            '/_synapse/admin/v1/rooms/!pub:site.test/members'=>['members'=>['@carl:site.test']],
            '/_synapse/admin/v1/federation/destinations'=>['destinations'=>[['destination'=>'remote.test','retry_interval'=>50]]],
        ];
        if (isset($fake[$p])) return [200, json_encode($fake[$p])];
    }
    if (str_ends_with($p, '/hierarchy')) return [200, json_encode(['rooms'=>[
        ['room_id'=>'!pub:site.test'], ['room_id'=>'!flag:site.test'], ['room_id'=>'!unknown:site.test'],
        ['room_id'=>'!botok:site.test','name'=>'<img>','children_state'=>[['state_key'=>'!adult1:site.test']]]]])];
    if (str_ends_with($p, '/devices')) return [200, '{"devices":[{"device_id":"ABC"}]}'];
    if ($method === 'GET' && $p === '/_synapse/admin/v1/media/site.test/file') return [200, '{"media_info":{"user_id":"@carl:site.test","media_id":"file"}}'];
    return $oldTransport($method, $path, $token, $body);
};
$client = new GhostChatAdmin($actor);
foreach (['home'=>'','users'=>'','rooms'=>'','profile'=>'@carl:site.test','room'=>'!pub:site.test','tree'=>'!pub:site.test',
          'reports'=>'','report'=>'1','media'=>'','uploads'=>'@carl:site.test','servers'=>'','notice'=>'','new'=>'','strip'=>''] as $area=>$target) {
    ob_start();
    gc_view($actor, ['gc'=>$area,'target'=>$target]);
    $view = ob_get_clean();
    t(str_contains($view, 'sz-xl') && !str_contains($view, 'Ansicht nicht verfügbar')
        && !str_contains($view, $T['R']) && !preg_match('/adult1|adult2|!flag|<img>|<script/i', $view), 'Zentrale: gefilterte Ansicht ' . $area);
}
t($client->profile('@carl:site.test')['sessions'] === [123456789], 'Sitzungen ohne IP oder User-Agent');
$mkv($OWN); file_put_contents(SV_SUPERUSERS_FILE, "mxaroot$tag\nmxaown$tag\n");
$sess($OWN);
$ownerFile = $conf . '.' . $OWN . '.token';
file_put_contents($ownerFile, $T['O']); chmod($ownerFile, 0600);
$ownerClient = new GhostChatAdmin(user_load($OWN));
t(count($ownerClient->listing('rooms','','','')[0]) === 3, 'Auch die Besitzerin sieht in der Zentrale nur normale Räume');
unlink($ownerFile);
vrc_db()->prepare("DELETE FROM accounts WHERE user_id = ?")->execute([$OWN]); file_put_contents(SV_SUPERUSERS_FILE, "mxaroot$tag\n");
$sess($R);
[$rs] = $client->listing('rooms','','','');
t(count($rs) === 3, 'Zentrale filtert Liste und System-Markierung');
t(count($client->profile('@carl:site.test')['rooms']) === 3, 'Kontodetail filtert Räume');
$html = gc_content($client, 'tree', ['target'=>'!pub:site.test']);
t(str_contains($html, '&lt;img&gt;') && !preg_match('/adult1|flag:|unknown|<img>/', $html), 'Space: nur geprüfte Kinder, kein Rohzustand, HTML escaped');
t(count($client->listing('reports','','','')[0]) === 1 && $reject(fn()=>$client->report('2')), 'Meldungen nur sichtbarer Räume');
foreach (['@gnsystem:site.test','@own:site.test','@unknown:site.test'] as $target) {   // @bob (anderer Synapse-Admin): RootAdmin darf (Hauptregel 2026-12-19), Test unten
    t($reject(fn()=>$client->change('lock',$target,'')), 'Geschütztes oder fehlendes Ziel gesperrt: ' . $target);
}
t($reject(fn()=>$client->change('unlock','@ghost:site.test','')), 'Kein Entsperren ohne Chat-Recht');
t($reject(fn()=>$client->change('remove','@okay:site.test','file')), 'Fremdes Medium nicht unterschieben');
t($reject(fn()=>$client->change('reset','../users','')), 'Kein fremder API-Pfad');
t($reject(fn()=>$client->change('resolve','2','')), 'Verborgene Meldung nicht löschen');
foreach (['delete','promote','publish','block'] as $op) {
    t($reject(fn()=>$client->change($op,'!flag:site.test','')), 'Kein Zugriff auf ausgeschlossenen Raum: ' . $op);
}
t(mxa_route('POST', ['_matrix','client','v3','createRoom']) === null, 'Browser-Proxy bleibt geschlossen');
foreach (['lock','device','disable','notice','create','space','promote','block','delete','publish','resolve','quarantine','remove','reset'] as $op) {
    $target = match($op) {
        'promote','block','delete','publish'=>'!pub:site.test', 'resolve'=>'1', 'reset'=>'remote.test', default=>'@carl:site.test',
    };
    $client->change($op, $target, 'file');
    [$method,$path,, $sent] = end($SYN['calls']);
    t($method !== 'GET', 'Änderung über Attrappe: ' . $op);
    if ($op === 'space') t(json_decode($sent,true)['creation_content']['type'] === 'm.space', 'Kategorie als Space');
    if ($op === 'promote') t(json_decode($sent,true)['user_id'] === '@rooty:site.test', 'Nur eigenes Konto zum Raum-Admin');
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$input = ['gc_op'=>'lock','gc_id'=>'@carl:site.test','gc_confirm'=>'yes'];
t($reject(fn()=>gc_post($actor, $input)), 'Ohne CSRF kein Schreiben');
$_POST['_csrf'] = csrf_token();
t($reject(fn()=>gc_post($actor, ['gc_confirm'=>''] + $input)), 'Ohne Dialogbestätigung kein Schreiben');
t(gc_post($actor, $input) !== '' && $SYN['put'] === ['locked'=>true], 'Bestätigte Änderung mit CSRF, nur Sperrfeld');
unset($_POST['_csrf']);
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start(); gc_view($actor, ['gc'=>'strip']); $html = ob_get_clean();
t(str_contains($html,'wird separat gebaut') && !str_contains($html, '<form') && !str_contains($html, $T['R']), 'Platzhalter ohne Aktionen oder Zugangsdaten');
$sess($R, ['password'], false);
ob_start(); gc_view($actor, ['gc'=>'profile','target'=>'@carl:site.test']); $html = ob_get_clean();
t(!str_contains($html, 'gc-change') && !str_contains($html, 'name="password"') && !str_contains($html, $T['R']), 'Zentrale ohne 2FA-Anmeldung: keine Knöpfe, kein Passwort-Formular (2026-12-19)');
$sess($R);
ob_start(); gc_view($actor, ['gc'=>'../../etc']); $html = ob_get_clean();
t(str_contains($html, 'Gesundheit und Statistik'), 'Zentrale: unbekannter Bereich → Übersicht');
$GLOBALS['mxa_transport'] = $oldTransport;
unlink($personal);

$cookie = $newSession($R);
$api = function (string $m, string $uri, ?string $tok = null, string $body = '', array $extra = [], ?string $ck = null) use (&$cookie) {
    $s = ['HTTP_HOST' => 'chat.site.test', 'REQUEST_METHOD' => $m, 'REQUEST_URI' => $uri, 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'https://chat.site.test']
        + ($tok !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $tok] : []);
    [$c, $h, $b] = mxa_tor('api', array_merge($s, $extra), [MXA_COOKIE => $ck ?? $cookie], [], $body);
    return [$c, json_decode($b, true), $h, $b];
};
$audLast = fn() => (string)$db->query("SELECT action || ' | ' || detail FROM audit_log WHERE action LIKE 'GhostChat-Admin: %' ORDER BY id DESC LIMIT 1")->fetchColumn();
if (db_is_mysql()) $audLast = fn() => (string)$db->query("SELECT CONCAT(action, ' | ', detail) FROM audit_log WHERE action LIKE 'GhostChat-Admin: %' ORDER BY id DESC LIMIT 1")->fetchColumn();

// ---------- Schnittstelle: Liste, Herkunft, Anmeldung ----------
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/users/@carl:site.test/login', $T['R']); t($c1 === 403, 'nicht freigegebener Pfad (Anmelden als Konto) → 403');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/%23alias:site.test', $T['R']); t($c1 === 403, 'Raum-Alias statt ID → 403 (nur Raum-IDs)');
[$c1] = $api('POST', '/admin-api/_synapse/admin/v1/register', null, '{}'); t($c1 === 403, 'Registrierung über die Admin-Schnittstelle → 403');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/..%2F..%2Fx', $T['R']); t($c1 === 403, 'Pfad mit ../ (kodiert) → 403');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v2/users?access%5Ftoken=' . $T['X'], $T['R']); [$c2] = $api('GET', '/admin-api/_synapse/admin/v2/users?limit=1&access_token=x', $T['R']);
t($c1 === 403 && $c2 === 403, 'access_token als Anfrage-Parameter (auch kodiert) → 403');
[$c1] = $api('GET', '/admin-api//_synapse/admin/v2/users', $T['R']); [$c2] = $api('GET', '/admin-api/_Synapse/admin/v2/users', $T['R']); [$c3] = $api('HEAD', '/admin-api/_synapse/admin/v2/users', $T['R']);
[$c4] = $api('GET', '/admin-api/_synapse%2Fadmin/v2/users', $T['R']); [$c5] = $api('GET', '/admin/../admin-api/_synapse/admin/v2/users', $T['R']);
t($c1 === 403 && $c2 === 403 && $c3 === 403 && $c4 === 403 && $c5 === 403, 'Umgehungen: //, Groß/Klein, HEAD, %2F im Teil, /admin/../ → 403');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v2/users', $T['R'], '', ['HTTP_ORIGIN' => 'https://evil.test']); t($c1 === 403, 'fremde Herkunft (Origin) → 403');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v2/users', $T['R'], '', ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => '']); t($c1 === 403, 'fremde Herkunft (Sec-Fetch-Site) → 403');
[$c1, $j] = $api('GET', '/admin-api/_synapse/admin/v2/users'); t($c1 === 401 && ($j['errcode'] ?? '') === 'M_MISSING_TOKEN', 'ohne Matrix-Token → 401');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v2/users', $T['R'], '', [], ($cookie[0] === 'x' ? 'y' : 'x') . substr($cookie, 1)); t($c1 === 401, 'ohne gültige Tor-Sitzung → 401');
[$c1, $j] = $api('GET', '/admin-api/_matrix/client/r0/login'); t($c1 === 200 && ($j['flows'][0]['type'] ?? '') === 'm.login.sso', 'Anmeldearten ohne Token (Tor-Sitzung genügt)');
[$c1, , $h1] = $api('GET', '/admin-api/_matrix/client/r0/login/sso/redirect?redirectUrl=' . rawurlencode('https://chat.site.test/admin/#/login'));
t($c1 === 302 && hdr($h1, 'Location') === 'https://matrix.site.test/_matrix/client/v3/login/sso/redirect?redirectUrl=' . rawurlencode('https://chat.site.test/admin/#/login'), 'SSO: Weiterleitung zum Homeserver (Cookie von Synapse gilt dort)');
[$c1] = $api('GET', '/admin-api/_matrix/client/r0/login/sso/redirect?redirectUrl=' . rawurlencode('https://evil.test/admin/')); t($c1 === 403, 'SSO: fremder Rücksprung → 403');
[$c1] = $api('POST', '/admin-api/_matrix/client/r0/login', null, json_encode(['type' => 'm.login.password', 'user' => 'x', 'password' => 'y'])); t($c1 === 403, 'Anmeldung mit Passwort → 403 (nur m.login.token)');
$LT = 'lt' . bin2hex(random_bytes(6)); $SYN['login'] = [$LT => $T['X']];
[$c1] = $api('POST', '/admin-api/_matrix/client/r0/login', null, json_encode(['type' => 'm.login.token', 'token' => $LT]));
t($c1 === 403 && in_array($T['X'], $SYN['loggedout'] ?? [], true), 'SSO-Anmeldung mit FREMDEM Matrix-Konto → 403, Token sofort abgemeldet');
$SYN['login'] = [$LT => $T['N']];
[$c1] = $api('POST', '/admin-api/_matrix/client/r0/login', null, json_encode(['type' => 'm.login.token', 'token' => $LT])); t($c1 === 403, 'eigenes Matrix-Konto ohne Synapse-Admin → 403');
$SYN['login'] = [$LT => $T['R']];
[$c1, $j] = $api('POST', '/admin-api/_matrix/client/r0/login', null, json_encode(['type' => 'm.login.token', 'token' => $LT]));
t($c1 === 200 && ($j['user_id'] ?? '') === '@rooty:site.test', 'SSO-Anmeldung mit eigenem Matrix-Konto (OIDC-Kennung = Konto-Nummer) → ok');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v2/users', $T['X']); t($c1 === 403, 'Token eines anderen Kontos in meiner Tor-Sitzung → 403');
[$c1, $j] = $api('GET', '/admin-api/_synapse/admin/v2/users', $T['R']); t($c1 === 200, 'eigenes Token → Admin-Schnittstelle erreichbar');
t(str_contains($audLast(), 'GET /_synapse/admin/v2/users') && str_contains($audLast(), '→ 200'), 'Audit: Methode + Pfad + Ergebnis');

// ---------- Konten ----------
[$c1] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@gnsystem:site.test'), $T['R'], '{"locked":true}'); t($c1 === 403, 'System-Konto sperren → 403');
[$c1] = $api('POST', '/admin-api/_synapse/admin/v1/deactivate/' . rawurlencode('@gnsystem:site.test'), $T['R'], '{"erase":true}'); t($c1 === 403, 'System-Konto deaktivieren → 403');
[$c1] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@neu:site.test'), $T['R'], '{"displayname":"Neu","password":"x"}'); t($c1 === 403, 'neues Konto anlegen → 403 (nur über „Mit GhostID anmelden“)');
[$c1] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@carl:site.test'), $T['R'], '{"admin":true}'); t($c1 === 403, 'Synapse-Admin vergeben → 403 (nur der Abgleich)');
$SYN['put'] = null;
[$c1] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@carl:site.test'), $T['R'], json_encode(['displayname' => 'Carl', 'locked' => true, 'admin' => false,
    'external_ids' => [['auth_provider' => 'oidc-ghostnode', 'external_id' => (string)$R]], 'password' => 'x', 'threepids' => []]));
t($c1 === 200 && $SYN['put'] === ['displayname' => 'Carl', 'locked' => true], 'Bearbeiten: nur Anzeigename/Sperre/… – Anmelde-Kennungen, Passwort, 3PIDs nie weitergereicht');
// Besitzerin-Schutz + andere Synapse-Admins + Entsperren nur mit Recht auf der Webseite
[$c1] = $api('POST', '/admin-api/_synapse/admin/v1/deactivate/' . rawurlencode('@own:site.test'), $T['R'], '{"erase":true}'); [$c2] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@own:site.test'), $T['R'], '{"locked":true}');
t($c1 === 403 && $c2 === 403, 'Matrix-Konto der Besitzerin deaktivieren/sperren (RootAdmin) → 403');
[$c1] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@bob:site.test'), $T['R'], '{"locked":true}'); [$c2] = $api('DELETE', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@bob:site.test') . '/devices/DEV9', $T['R']);
t($c1 === 200 && $c2 === 200, '👑 Hauptregel 2026-12-19: anderen Synapse-Admin sperren / Gerät löschen (RootAdmin in eigener 2FA-Sitzung) → ok');
$api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@bob:site.test'), $T['R'], '{"locked":false}');
[$c1] = $api('DELETE', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@rooty:site.test') . '/devices/DEV1', $T['R']); t($c1 === 200, 'eigene Geräte abmelden → ok');
[$c1] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@ghost:site.test'), $T['R'], '{"locked":false}'); t($c1 === 403, 'Konto ohne GhostID/Recht entsperren → 403 (Bann nicht aushebeln)');
$SYN['put'] = null;
[$c1] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@okay:site.test'), $T['R'], '{"locked":false}'); t($c1 === 200 && $SYN['put'] === ['locked' => false], 'Konto mit Recht auf der Webseite entsperren → ok');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]);
[$c1] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@okay:site.test'), $T['R'], '{"locked":false}'); t($c1 === 403, 'GhostID gesperrt → entsperren → 403');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]);

// ---------- 🔞-Räume ----------
// RootAdmin mit ausgeschaltetem eigenem NSFW-Schalter: kommt nicht durchs Darkroom-Tor → sieht 🔞 nicht (Ausblenden wird hier geprüft)
$nsfwR = function (int $on) use ($R) { foreach (vrc_db()->query('SELECT vrc_id FROM accounts WHERE user_id = ' . (int)$R)->fetchAll(PDO::FETCH_COLUMN) as $v) nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = ? WHERE vrc_id = ?')->execute([$on, $v]); };
$nsfwR(0);
t(!mxa_adult_ok(user_load($R)), 'Testaufbau: RootAdmin mit eigenem NSFW-Schalter aus → kein 🔞');
$db->prepare("INSERT INTO chat18_rooms (rkey, kind, name, room_id, status, created, updated) VALUES ('w00000001', 'room', 'X', '!adult2:site.test', 'aktiv', 1, 1)")->execute();
[$c1, $j] = $api('GET', '/admin-api/_synapse/admin/v1/rooms?from=0&limit=10', $T['R']);
$ids = array_column($j['rooms'] ?? [], 'room_id');
t($c1 === 200 && $ids === ['!pub:site.test', '!botok:site.test', '!sneak:site.test'] && ($j['total_rooms'] ?? 0) === 3, 'Raumliste: 🔞-Räume (Liste des Servers, Webseite, Zustand bei Räumen des System-Kontos) ausgeblendet');
t(str_contains($audLast(), '3 18+ ausgeblendet') && !str_contains($audLast(), 'adult'), 'Audit: Zahl ausgeblendeter Räume, keine 🔞-Raum-IDs');
foreach (['!adult1:site.test' => 'Liste des Servers', '!adult2:site.test' => 'Webseite (chat18_rooms)', '!flag:site.test' => 'Zustand dev.ghostnode-labs.adult'] as $rid => $src) {
    [$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/' . rawurlencode($rid) . '/members', $T['R']);
    t($c1 === 403, '🔞-Raum als Ziel (' . $src . ') → 403');
}
[$c1] = $api('DELETE', '/admin-api/_synapse/admin/v2/rooms/!adult1:site.test', $T['R'], '{"block":false}'); t($c1 === 403, '🔞-Raum löschen (roh im Pfad) → 403');
$al = $audLast(); t(str_contains($al, '🔞***') && !str_contains($al, 'adult1'), 'Audit: 🔞-Raum-ID maskiert („🔞***“)');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/!pub:site.test/state', $T['R']); t($c1 === 200, 'normaler Raum → erreichbar');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/!sneak:site.test/members', $T['R']); [$c2] = $api('DELETE', '/admin-api/_synapse/admin/v2/rooms/!sneak:site.test', $T['R'], '{"block":true}');
t($c1 === 200 && $c2 === 200, '🔞-Markierung, die ein Konto selbst in seinen Raum setzt, versteckt den Raum nicht vor der Moderation (nur die von gnsystem zählt)');
[$c1, $j] = $api('GET', '/admin-api/_synapse/admin/v1/users/' . rawurlencode('@carl:site.test') . '/joined_rooms', $T['R']);
t($c1 === 200 && $j['joined_rooms'] === ['!pub:site.test', '!botok:site.test', '!sneak:site.test'] && $j['total'] === 3, 'Räume eines Kontos: 🔞 ausgeblendet');
[$c1, $j] = $api('GET', '/admin-api/_synapse/admin/v1/event_reports', $T['R']); t($c1 === 200 && array_column($j['event_reports'], 'id') === [1] && $j['total'] === 1, 'Meldungen: aus 🔞-Räumen ausgeblendet');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/event_reports/2', $T['R']); t($c1 === 403, 'Meldung aus 🔞-Raum direkt → 403');
[$c1] = $api('DELETE', '/admin-api/_synapse/admin/v1/event_reports/2', $T['R']); t($c1 === 403, 'Meldung aus 🔞-Raum löschen → 403');
[$c1, $j] = $api('GET', '/admin-api/_synapse/admin/v1/event_reports/1', $T['R']); t($c1 === 200 && $j['id'] === 1, 'Meldung aus normalem Raum → sichtbar');
[$c1, $j] = $api('GET', '/admin-api/_matrix/client/r0/publicRooms', $T['R']); t($c1 === 200 && array_column($j['chunk'], 'room_id') === ['!pub:site.test'], 'öffentliche Raumliste: 🔞 ausgeblendet');
[$c1] = $api('GET', '/admin-api/_matrix/client/r0/publicRooms?server=evil.test', $T['R']); t($c1 === 403, 'öffentliche Raumliste eines fremden Servers (server=) → 403');
// Liste nicht lesbar → Raum-Funktionen ganz gesperrt
rename($excl, $excl . '.weg');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms', $T['R']); [$c2] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/!pub:site.test', $T['R']);
[$c3] = $api('GET', '/admin-api/_synapse/admin/v2/users', $T['R']);
t($c1 === 503 && $c2 === 503 && $c3 === 200, 'Ausschluss-Liste fehlt → Raum-Funktionen gesperrt (503), Konten weiter erreichbar');
file_put_contents($excl, '{"v":1,"rooms":"kaputt"}'); [$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms', $T['R']); t($c1 === 503, 'Ausschluss-Liste ungültig → gesperrt');
rename($excl . '.weg', $excl);
$SYN['down'] = true; [$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/!pub:site.test', $T['R']); t($c1 === 503, 'Zustand eines Raums nicht prüfbar → 503 (fail closed)'); $SYN['down'] = false;
// 👑 Besitzerin 2026-12-20: auch RootAdmin (eigene 2FA-Sitzung) sieht 🔞 – nur mit eigenem gültigem Verified 18+, durchs Darkroom-Tor, ohne Not-Aus
$nsfwR(1);
[$c1, $j] = $api('GET', '/admin-api/_synapse/admin/v1/rooms', $T['R']); t($c1 === 200 && count($j['rooms'] ?? []) === 6, 'RootAdmin mit eigenem Verified 18+ und Darkroom-Tor: alle Räume sichtbar');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/!adult1:site.test/members', $T['R']); t($c1 === 200, 'RootAdmin mit Verified 18+: 🔞-Raum erreichbar');
set_setting('discord_nsfw_off', '1'); t(!mxa_adult_ok(user_load($R)), 'Not-Aus → RootAdmin sieht 🔞 nicht'); set_setting('discord_nsfw_off', '');
$GLOBALS['__log_admin_ctx'] = true; t(!mxa_adult_ok(user_load($R)), 'über die Admin-App → nie'); unset($GLOBALS['__log_admin_ctx']);
$nsfwR(0);
// Besitzerin: sieht 🔞 nur mit Darkroom-Tor
$cookieO = $newSession($OWN);
$SYN['login'] = [$LT => $T['O']]; $api('POST', '/admin-api/_matrix/client/r0/login', null, json_encode(['type' => 'm.login.token', 'token' => $LT]), [], $cookieO);
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/!adult1:site.test/members', $T['O'], '', [], $cookieO); t($c1 === 403, 'Besitzerin ohne Darkroom-Zugang (kein Verified 18+) → 🔞-Raum 403');
$mkv($OWN);
t(dr_deny_reason(user_load($OWN)) === '', 'Testaufbau: Besitzerin käme durchs Darkroom-Tor');
[$c1, $j] = $api('GET', '/admin-api/_synapse/admin/v1/rooms', $T['O'], '', [], $cookieO); t($c1 === 200 && count($j['rooms']) === 6, 'Besitzerin mit Darkroom-Tor: alle Räume sichtbar');
[$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/!adult1:site.test/members', $T['O'], '', [], $cookieO); t($c1 === 200, 'Besitzerin mit Darkroom-Tor: 🔞-Raum erreichbar');
$al = $audLast(); t(str_contains($al, '🔞***') && !str_contains($al, 'adult1'), 'Audit auch bei der Besitzerin maskiert');
$ev = (int)$db->query("SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND action LIKE '%GhostChat-Admin%'")->fetchColumn(); t($ev >= 1, 'volle Angabe nur im 18+-Protokoll');
[$c1] = $api('PUT', '/admin-api/_synapse/admin/v2/users/' . rawurlencode('@bob:site.test'), $T['O'], '{"locked":true}', [], $cookieO); t($c1 === 200, 'Besitzerin darf andere Synapse-Admins sperren');
[$c1] = $api('PUT', '/admin-api/_matrix/client/r0/directory/list/room/!adult1:site.test', $T['O'], '{"visibility":"public"}', [], $cookieO); t($c1 === 403, '🔞-Raum ins öffentliche Verzeichnis → nie (auch nicht die Besitzerin)');
set_setting('maintenance', '1'); [$c1] = $api('GET', '/admin-api/_synapse/admin/v1/rooms/!adult1:site.test', $T['O'], '', [], $cookieO); t($c1 === 403, 'Darkroom-Tor zu (Wartung) → auch für die Besitzerin wieder 403'); set_setting('maintenance', '0');

$nsfwR(1);
// ---------- Karte ----------
require_once $root . '/inc/admin/matrix_card.php';
test_2fa_session((int)($R));
$uR = user_load($R); $uR['permissions'] = array_values(array_unique(array_merge((array)$uR['permissions'], ['system.manage'])));
$st = ['installed' => true, 'url' => 'https://matrix.site.test', 'web_url' => 'https://chat.site.test', 'server_name' => 'site.test'];
$sess($R); $html = sv_matrix_card($st, null, $uR);
t(str_contains($html, 'href="https://chat.site.test/admin/"') && str_contains($html, '>GhostChat-Admin'), 'Karte: Link „🛠 GhostChat-Admin“ für RootAdmins (frisch bestätigt)');
$sess($R, ['password'], false); $html = sv_matrix_card($st, null, $uR);
t(!str_contains($html, 'href="https://chat.site.test/admin/"') && !str_contains($html, 'name="password"'), 'Karte: ohne 2FA-Anmeldung kein Link und kein Passwort-Formular');
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$R]); $sess($R); $html = sv_matrix_card($st, null, $uR);
t(!str_contains($html, 'href="https://chat.site.test/admin/"') && str_contains($html, 'Verified 18+'), 'Karte: RootAdmin ohne Verified 18+ → Hinweis statt Link'); $mkv($R);
$uA = user_load($A); $uA['permissions'] = array_values(array_unique(array_merge((array)$uA['permissions'], ['system.manage'])));
$sess($A); t(!str_contains(sv_matrix_card($st, null, $uA), 'GhostChat-Admin'), 'Karte: kein Link für Administratoren ohne Superuser-Eintrag');
unlink($conf); mxa_conf(true); $sess($R); t(str_contains(sv_matrix_card($st, null, $uR), 'ghostnode matrix admin an') && !str_contains(sv_matrix_card($st, null, $uR), '/admin/"'), 'Karte: aus → Hinweis auf „ghostnode matrix admin an“');

// ---------- Dateien ----------
$tor = file_get_contents($root . '/tools/chatadmin-tor.php'); $gate = file_get_contents($root . '/chatadmin-gate.php');
t(str_contains($tor, "PHP_SAPI === 'cli'") && str_contains($tor, "http_response_code(404)") && str_contains($tor, "'pruefen' ? 403 : 503"), 'Tor-Script: nur über nginx, sonst 404; Fehler → zu');
t(str_contains($gate, 'mxa_issue_reason($me)') && str_contains($gate, 'guard_post()') && str_contains($gate, 'HTTP_SEC_FETCH_SITE'), 'Einlass-Seite: Prüfung, Formular-Schutz, fremde Herkunft erst bestätigen');
t(in_array('chatadmin-gate.php', PAGE_IGNORE, true), 'chatadmin-gate.php erscheint in keinem Menü/Index');

// Synapse Admin nimmt nur einen Ursprung ohne Pfad: /_matrix/client/ und /_synapse/admin/ auf chat.<domain> → derselbe Filter wie /admin-api/
t(mxa_api_uri('/_synapse/admin/v2/users?from=0') === '/admin-api/_synapse/admin/v2/users?from=0' && mxa_api_uri('/_matrix/client/r0/login') === '/admin-api/_matrix/client/r0/login'
  && mxa_api_uri('/admin-api/_matrix/client/r0/login') === '/admin-api/_matrix/client/r0/login' && mxa_api_uri('/_synapse%2Fadmin/v2/users') === '/_synapse%2Fadmin/v2/users'
  && mxa_api_uri('//_synapse/admin/v2/users') === '//_synapse/admin/v2/users' && mxa_api_uri('/_matrix/federation/v1/version') === '/_matrix/federation/v1/version',
  'Ursprung ohne Pfad: nur /_matrix/client/ und /_synapse/admin/ werden auf /admin-api/ abgebildet, alles andere bleibt (→ 403)');
session_write_close();
rmrf($tmp);
echo "\nchatadmin_test ($engine): $n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
