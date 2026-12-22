<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5-B5 – Rundlauf echter Browser (Chromium, httpNet mit fetch) ↔ echte gchatapi.php/nexuschat.php ↔ echte Chat-Klasse der App.
 * Von Hand (braucht Playwright, die App-Quellen und die Server-Dateien aus B4):
 *   GCHAT_APP_BACKEND=<App>/backend php tools/tests/gchat_core_server.php [Wurzel der Webseite]
 * Eigene Datenbank in einem Temp-Ordner, nur Testkonten, kein Netz außer 127.0.0.1. Der Einlass (B10) ist hier nur eine Attrappe: Cookie = Konto.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$here = dirname(__DIR__, 2);
$root = realpath($argv[1] ?? $here);
if (!is_file($root . '/gchatapi.php')) { echo "--   gchatapi.php fehlt in $root – übersprungen\n"; exit(0); }
if (!is_file(getenv('GCHAT_APP_BACKEND') . '/chat.js')) { echo "--   GCHAT_APP_BACKEND fehlt – übersprungen\n"; exit(0); }
$tmp = sys_get_temp_dir() . '/gngcs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('SV_SUPERUSERS_FILE', $tmp . '/superuser');
$cfg = $GLOBALS['__db_cfg'] ?? null;
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/gcchat.php';
$db = site_db(); $nc = nx_db(); $tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GcsUse' . $tag]); $role = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$role, 'community.use']);
$people = [];
foreach (['ann' => 'a', 'bob' => 'b', 'cat' => 'c'] as $k => $c) {
    $u = auth_create('gcs' . $k . $tag, 'Test-Passwort-123!', $role, 'GCS ' . $k);
    $v = 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(md5($c . $tag), 0, 12);
    vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, '', ?)")->execute([$u, $v, 'GCS ' . $k, time()]);
    nx_account_ensure($v, 'GCS ' . $k, 'Test');
    $tok = bin2hex(random_bytes(32));
    $nc->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, ?)')->execute([hash('sha256', $tok), $v, 'App', time(), time(), $u]);
    $people[$k] = ['user' => $u, 'vrc' => $v, 'token' => $tok];
}
set_setting(GCC_SETTING, '1');
$s = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($s, false))[1]; fclose($s);
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$x = fn($v) => var_export($v, true);
file_put_contents($tmp . '/router.php', '<?php define("DATA_DIR", ' . $x(DATA_DIR) . '); $c = json_decode(file_get_contents(' . $x($tmp . '/cfg.json') . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
' . (defined('GCS_ROUTER') ? GCS_ROUTER : '') . '
if ($p === "/") { header("Content-Type: text/html; charset=utf-8"); header("Content-Security-Policy: default-src \'none\'; script-src \'self\'; worker-src \'self\'; connect-src \'self\'; require-trusted-types-for \'script\'");
    echo "<!doctype html><meta charset=utf-8><title>t</title>"; foreach (["gc-e2ecore", "gchat-proto", "gchat-store", "gchat-trust", "gchat-core", "gn-scrypt", "gchat-backup", "gchat-pair"] as $f) echo "<script src=/assets/js/$f.js></script>"; exit; }
if ($p === "/reset") { require ' . $x($root . '/inc/core/pages.php') . '; require_once ' . $x($root . '/inc/modules/nexuschat_core.php') . '; ch_db()->exec("DELETE FROM chat_wait_rate"); exit; }   // nur Prüfung: Stunden-Grenzen zurücksetzen
if (preg_match("#^/assets/js/g[a-z0-9-]+\.js$#D", $p)) { header("Content-Type: text/javascript; charset=utf-8"); readfile(' . $x($here) . ' . $p); exit; }
if (!in_array($p, ["/gchatapi.php", "/nexuschat.php"], true)) { http_response_code(404); echo "<html>404"; exit; }
chdir(' . $x($root) . '); $_SERVER["SCRIPT_NAME"] = $p;
function gcc_tor_session(): array { $n = (int)($_COOKIE["gcstest"] ?? 0); $u = $n ? user_load($n) : null; if ($u && !empty($_COOKIE["gcsview"])) $u["preview"] = ["role" => 1]; return ["user" => $u, "csrf" => "tok-" . $n, "fresh" => 0]; }
require "." . $p;');
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null,
    getenv() + ['PHP_CLI_SERVER_WORKERS' => '4', 'GN_GCHAT_HOST' => '127.0.0.1:' . $port]);
$rc = 1;
try {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n"; ob_end_flush(); flush();
    $node = proc_open(['node', __DIR__ . '/' . (defined('GCS_PART') ? GCS_PART : 'gchat_core_server.js')], [1 => STDOUT, 2 => STDERR], $pipes, null, getenv() + ['GCS' => json_encode(['base' => 'http://127.0.0.1:' . $port, 'people' => $people])]);
    $rc = proc_close($node);
    $log = implode("\n", preg_grep('/Warning|Fatal|Deprecated|gchatapi:|nexuschat:/', explode("\n", (string)@file_get_contents($tmp . '/srv.log'))));
    if ($log !== '') { echo 'FAIL Server-Protokoll: ' . substr($log, 0, 600) . "\n"; $rc = 1; }
    $n = $nc->query('SELECT COUNT(*) FROM chat_inbox')->fetchColumn();
    echo "Briefkasten am Ende: $n\n";
} finally { proc_terminate($srv); proc_close($srv); exec('rm -rf ' . escapeshellarg($tmp)); }
exit($rc);
