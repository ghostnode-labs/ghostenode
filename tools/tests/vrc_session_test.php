<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: abgelaufene VRChat-Sitzung (inc/modules/vrchat.php vrc_session_ok/vrc_session_expire): Cookies weg, Zuordnung GhostID ↔ VRChat-ID
 * bleibt; ohne Sitzung keine Abfrage bei VRChat; Trennen und Wechsel wie bisher. Nur Testkonten, VRChat ist eine lokale Attrappe.
 *   php tools/tests/vrc_session_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/vrc_session_test.php (MySQL/MariaDB-Testdatenbank)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['SCRIPT_NAME'] = '/nexus.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/webauthn.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/nexus_push.php';
require_once $root . '/inc/modules/marktverkauf.php';
require_once $root . '/inc/modules/voice.php';
require_once __DIR__ . '/_csrf.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db(); acc_schema(); $vdb = vrc_db();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');

// ---------- VRChat-Attrappe: antwortet je nach Datei mode (ok | 401 | 403 | leer), zählt jeden Aufruf
$mode = $tmp . '/mode'; $log = $tmp . '/calls'; file_put_contents($mode, 'ok'); file_put_contents($log, '');
file_put_contents($tmp . '/vrcmock.php', '<?php $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); file_put_contents(' . var_export($log, true) . ', $_SERVER["REQUEST_METHOD"] . " " . $p . "\n", FILE_APPEND);'
    . ' $m = trim(file_get_contents(' . var_export($mode, true) . ')); header("Content-Type: application/json");'
    . ' if ($m === "401") { http_response_code(401); echo "{}"; exit; } if ($m === "403" && $p !== "/auth/user") { http_response_code(401); echo "{}"; exit; }'
    . ' echo $m === "leer" ? "{}" : json_encode(["id" => "usr_x", "ok" => 1]);');
$free = function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int)explode(':', stream_socket_get_name($s, false))[1]; fclose($s); return $p; };
$mp = $free();
$mock = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $mp, $tmp . '/vrcmock.php'], [1 => ['file', $tmp . '/mock.log', 'a'], 2 => ['file', $tmp . '/mock.log', 'a']], $p1);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $mp); $i++) usleep(100000);
set_setting('vrc_api_base', 'http://127.0.0.1:' . $mp);
$calls = fn() => substr_count((string)file_get_contents($log), "\n");
$srv = null;
try {
    $PW = 'Test-Passwort-123!';
    $owner = roles_owner_id(); if ($owner <= 0) auth_create('vsown' . $tag, $PW, 1, 'Besitzerin');
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['VST' . $tag]); $R = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$R, 'vrcx.access']);
    $U = auth_create('vsa' . $tag, $PW, $R, 'Ada'); $O = auth_create('vsb' . $tag, $PW, $R, 'Ben');
    $vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, -12);
    $V = $vid('a'); $V2 = $vid('b');
    vrc_save_account($U, ['id' => $V, 'displayName' => 'Ada'], ['auth' => 'alt']);
    nx_account_ensure($V, 'Ada', 'Test');
    $vdb->prepare("INSERT INTO friends (user_id, vrc_id, display_name, state) VALUES (?, ?, 'Freund', 'online')")->execute([$U, $vid('f')]);

    // ---------- 1. 401 verwirft nur die Sitzung
    file_put_contents($mode, '403');   // anderer Pfad 401, /auth/user ok → Sitzung bleibt
    $a = vrc_account($U);
    t(throws(fn() => vrc_call($a, 'GET', '/worlds/x')) && vrc_session_ok(vrc_account($U)), '401 auf anderem Pfad bei gültiger Sitzung: Sitzung bleibt');
    file_put_contents($mode, '401');
    $a = vrc_account($U);
    t(throws(function () use (&$a) { vrc_call($a, 'GET', '/auth/user'); }, '/neu anmelden/'), '401: VrcAuthError mit Hinweis „neu anmelden“');
    $x = vrc_account($U);
    t($x !== null && $x['vrc_id'] === $V && !vrc_session_ok($x) && $x['cookies'] === '', 'Zuordnung bleibt, Cookies sind weg');
    t((int)$vdb->query('SELECT COUNT(*) FROM friends WHERE user_id = ' . (int)$U)->fetchColumn() === 1 && vrc_users_for($V) === [$U], 'Freunde und Zuordnung unverändert');

    // ---------- 2. abgelaufen: keine Abfragen mehr
    $c = $calls();
    t(throws(fn() => vrc_call($a, 'GET', '/users/y'), '/neu anmelden/') && throws(fn() => vrc_call($x, 'GET', '/auth/user'), '/neu anmelden/'), 'vrc_call ohne Sitzung: sofort abgelehnt');
    t(throws(fn() => vrc_sync($U, true), '/neu anmelden/'), 'vrc_sync ohne Sitzung: abgelehnt');
    t(nx_push_check($U) === 0, 'Push-Prüfung ohne Sitzung: nichts');
    t(vrc_live_info($U) === 'Bitte bei VRChat neu anmelden', 'Kachel: Hinweis');
    vo_vrcgroups_refresh($U);
    t($calls() === $c, 'keine einzige Abfrage bei VRChat');
    t(throws(fn() => nx_web_verify18($U), '/neu bei VRChat|VRChat neu anmelden/') && !nx_verified18(nx_account($V)), '18+ bestätigen: mit abgelaufener Sitzung nichts (auch nicht über das Dienst-Konto)');
    t(throws(fn() => nx_gn_live_check($U, vrc_account($U), strtolower($V)), '/nicht mehr gültig/'), '„Mit GhostID verbinden“ braucht weiter eine gültige Sitzung');
    msl_record_for_vrc($V, ['badges' => [['badgeId' => 'x', 'badgeName' => 'Creator Economy Seller']]]);
    t(!msl_role_state($U), 'Verkaufsrecht kommt ohne Sitzung nicht zurück');
    t($calls() === $c, 'weiterhin keine Abfrage');

    // ---------- 3. neu angemeldet, während eine alte Anfrage noch läuft
    file_put_contents($mode, 'ok');
    vrc_save_account($U, ['id' => $V, 'displayName' => 'Ada'], ['auth' => 'neu']);
    t(vrc_session_ok(vrc_account($U)) && vrc_users_for($V) === [$U], 'Neuanmeldung mit derselben ID: Sitzung wieder da');
    $old = vrc_account($U); $old['cookie_jar'] = ['auth' => 'alt'];
    vrc_session_expire($old);
    t(vrc_session_ok(vrc_account($U)), 'eine alte Anfrage verwirft die neue Sitzung nicht');
    file_put_contents($mode, 'leer');
    $vdb->prepare('UPDATE accounts SET last_sync = 0 WHERE user_id = ?')->execute([$U]);
    t(throws(fn() => vrc_sync($U, true), '/neu anmelden/') && vrc_account($U) !== null && !vrc_session_ok(vrc_account($U)), 'vrc_sync: 200 ohne Benutzer → nur die Sitzung weg');

    // ---------- 4. geteilte ID, Wechsel, Trennen
    t(throws(fn() => vrc_save_account($O, ['id' => $V, 'displayName' => 'Ben'], ['auth' => 'z']), '/anderen GhostID/'), 'abgelaufene Zuordnung bleibt belegt: andere GhostID abgelehnt');
    $vdb->prepare("UPDATE accounts SET my_location = 'wrld_a:1', fav_groups = '{\"a\":1}', last_sync = 5, last_offline = 5 WHERE user_id = ?")->execute([$U]);
    vrc_save_account($U, ['id' => $V2, 'displayName' => 'Ada2'], ['auth' => 'n2']);
    $x = vrc_account($U);
    t($x['vrc_id'] === $V2 && $x['my_location'] === '' && $x['fav_groups'] === '{}' && (int)$x['last_sync'] === 0 && vrc_users_for($V) === [], 'Wechsel nach Ablauf: alte Zuordnung ersetzt');
    t((int)$vdb->query('SELECT COUNT(*) FROM friends WHERE user_id = ' . (int)$U)->fetchColumn() === 0 && setting('vrc_last_' . $U) === $V2, 'Wechsel: alte Freunde weg, Verlauf der Verbindung gemerkt');
    $q = $vdb->prepare('SELECT COUNT(*) FROM gid_merges WHERE user_id = ? AND LOWER(vrc_id) = ?'); $q->execute([$U, strtolower($V)]);
    t((int)$q->fetchColumn() === 1, 'Wechsel: frühere VRChat-ID bleibt für Sperren zugeordnet'); $q->closeCursor();
    file_put_contents($mode, '401'); $a = vrc_account($U); throws(fn() => vrc_call($a, 'GET', '/auth/user'));
    $c = $calls(); vrc_disconnect($U, true);
    t(vrc_account($U) === null && $calls() === $c, 'Trennen nach Ablauf: Zeile ganz weg, kein Aufruf bei VRChat');

    // ---------- 5. Webseite (lokaler Test-Server)
    vrc_save_account($U, ['id' => $V, 'displayName' => 'Ada'], ['auth' => 'alt']);
    $cfg = $tmp . '/cfg.json'; file_put_contents($cfg, json_encode($GLOBALS['__db_cfg'] ?? null));
    $router = $tmp . '/router.php';
    file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); define("VPN_JSON", ' . var_export(VPN_JSON, true) . ');'
        . ' $c = json_decode(file_get_contents(' . var_export($cfg, true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
        . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
        . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($u, 13))); $_SESSION["auth"]["factors"] = ["password"]; echo "ok"; exit; }'
        . ' if ($u !== "/nexus.php") { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/nexus.php"; require "nexus.php";');
    $port = $free();
    $srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $p2, null, getenv());
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    $jar = $tmp . '/jar';
    $req = function (string $path, $post = null) use ($port, $jar): array {
        $ch = curl_init('http://localhost:' . $port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => array_merge(['Origin: http://localhost:' . $port], test_csrf_hdr($jar)),
            CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1'], CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
        if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
        $body = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return ['code' => $code, 'body' => $body, 'json' => json_decode($body, true) ?: []];
    };
    $req('/__testlogin/' . $U);
    $r = $req('/nexus.php');
    t($r['code'] === 200 && str_contains($r['body'], 'connected: true'), 'Seite mit gültiger Sitzung: verbunden (' . $r['code'] . ')');
    $r = $req('/nexus.php', ['act' => 'state', 'refresh' => 1, 'force' => 1]);
    t($r['code'] === 401 && !empty($r['json']['auth']), 'state bei abgelaufener Sitzung: 401 auth');
    $c = $calls();
    $r = $req('/nexus.php');
    t($r['code'] === 200 && str_contains($r['body'], 'connected: false') && str_contains($r['body'], 'bitte bei VRChat neu anmelden') && str_contains($r['body'], 'id="vrcForget"'), 'Seite danach: Anmeldeformular mit Hinweis (kein Neulade-Kreis)');
    $r = $req('/nexus.php', ['act' => 'favorites']);
    t($r['code'] === 401 && $calls() === $c, 'VRChat-Aktionen abgelehnt, ohne Abfrage');
    $r = $req('/nexus.php', ['act' => 'nw_me']);
    t($r['code'] === 200 && empty($r['json']['error']), 'Community bleibt über die Zuordnung nutzbar (' . substr($r['body'], 0, 100) . ')');
    $r = $req('/nexus.php', ['act' => 'logout']);
    t($r['code'] === 200 && vrc_account($U) === null, 'Trennen geht auch mit abgelaufener Sitzung');
} finally {
    proc_terminate($mock); proc_close($mock);
    if ($srv) { proc_terminate($srv); proc_close($srv); }
}
exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($n - $fails) . " von $n ok ($engine)\n";
exit($fails ? 1 : 0);
