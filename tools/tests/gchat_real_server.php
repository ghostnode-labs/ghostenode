<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5: Rundlauf mit der ECHTEN Chat-Seite – gchat.php, Einlass (gchat-gate.php/gchat-einlass.php), gchatapi.php, nexuschat.php
 * und die echte Chat-Klasse der App (mit Kopplung). Zwei Adressen wie im Betrieb: Hauptseite https://localhost:<P>, Chat https://127.0.0.1:<P>
 * (selbst ausgestelltes Test-Zertifikat, nur 127.0.0.1). Nur Testkonten. Von Hand (Playwright, openssl, App-Quellen):
 *   GCHAT_APP_BACKEND=<App>/backend php tools/tests/gchat_real_server.php [chromium|firefox|webkit]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
if (!is_file(getenv('GCHAT_APP_BACKEND') . '/chatpair.js')) { echo "--   GCHAT_APP_BACKEND (mit chatpair.js) fehlt – übersprungen\n"; exit(0); }
$tmp = sys_get_temp_dir() . '/gngcr-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('SV_SUPERUSERS_FILE', $tmp . '/superuser');
$cfg = $GLOBALS['__db_cfg'] ?? null;
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/gcchat.php';
require_once $root . '/inc/modules/gchat_tor.php';
$db = site_db(); $nc = nx_db(); $tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GcrUse' . $tag]); $role = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$role, 'community.use']);
$people = [];
foreach (['ann' => 'a', 'bob' => 'b'] as $k => $c) {
    $u = auth_create('gcr' . $k . $tag, 'Test-Passwort-123!', $role, 'GCR ' . $k);
    $v = 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(md5($c . $tag), 0, 12);
    vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, '', ?)")->execute([$u, $v, 'GCR ' . $k, time()]);
    nx_account_ensure($v, 'GCR ' . $k, 'Test');
    $tok = bin2hex(random_bytes(32));
    $nc->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, ?)')->execute([hash('sha256', $tok), $v, 'App', time(), time(), $u]);
    $people[$k] = ['user' => $u, 'vrc' => $v, 'token' => $tok];
}
$free = function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int)explode(':', stream_socket_get_name($s, false))[1]; fclose($s); return $p; };
$https = $free(); $plain = $free();
set_setting('site_url', 'https://localhost:' . $https);
set_setting(GCC_SETTING, '1');
exec('openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost -addext "subjectAltName=DNS:localhost,IP:127.0.0.1" -keyout ' . escapeshellarg($tmp . '/key.pem') . ' -out ' . escapeshellarg($tmp . '/cert.pem') . ' 2>/dev/null', $o, $rc);
if ($rc !== 0) { echo "--   openssl fehlt – übersprungen\n"; exit(0); }
$files = gct_files();
$static = array_merge($files['js'], $files['css']);
foreach (file($root . '/inc/data/gchat-files.txt', FILE_IGNORE_NEW_LINES) as $line) if (preg_match('/^img (\S+)$/', $line, $m)) $static[] = $m[1];
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$x = fn($v) => var_export($v, true);
file_put_contents($tmp . '/router.php', '<?php define("DATA_DIR", ' . $x(DATA_DIR) . '); define("SV_SUPERUSERS_FILE", ' . $x($tmp . '/superuser') . '); $c = json_decode(file_get_contents(' . $x($tmp . '/cfg.json') . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;
$root = ' . $x(realpath($root)) . '; chdir($root); $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $_SERVER["SCRIPT_NAME"] = $p; $_SERVER["HTTPS"] = "on";
if (strpos($p, "/__") === 0) { require $root . "/inc/core/pages.php"; require_once $root . "/inc/core/security.php"; require_once $root . "/inc/modules/gchat_tor.php"; auth_session();
    if ($p === "/__login") auth_finish_login(user_load((int)$_GET["u"]), false, "", ["password"]);
    if ($p === "/__panic") set_setting("discord_nsfw_off", empty($_GET["on"]) ? "0" : "1");
    if ($p === "/__kill") { gct_schema(); site_db()->exec("DELETE FROM gct_sessions"); }
    echo "ok"; exit; }
$f = ltrim($p, "/");
if (in_array($f, ' . $x($static) . ', true)) { if (!is_file($root . "/" . $f)) { http_response_code(404); exit; }
    header("Content-Type: " . ["js" => "text/javascript; charset=utf-8", "css" => "text/css; charset=utf-8", "svg" => "image/svg+xml", "png" => "image/png"][pathinfo($f, PATHINFO_EXTENSION)]); readfile($root . "/" . $f); exit; }
if (!in_array($p, ["/gchat.php", "/gchat-gate.php", "/gchat-einlass.php", "/gchatapi.php", "/nexuschat.php"], true)) { http_response_code(404); exit; }
require $root . $p;');
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $plain, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null,
    getenv() + ['PHP_CLI_SERVER_WORKERS' => '4', 'GN_GCHAT_HOST' => '127.0.0.1:' . $https]);
$rc = 1;
try {
    for ($i = 0; $i < 80 && !@fsockopen('127.0.0.1', $plain); $i++) usleep(100000);
    echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n"; ob_end_flush(); flush();
    $node = proc_open(['node', __DIR__ . '/gchat_real_server.js', (string)($argv[1] ?? 'chromium')], [1 => STDOUT, 2 => STDERR], $pipes, null,
        getenv() + ['GCR' => json_encode(['https' => $https, 'plain' => $plain, 'key' => $tmp . '/key.pem', 'cert' => $tmp . '/cert.pem', 'people' => $people])]);
    $rc = proc_close($node);
    // die Meldung aus dem Rundlauf: Sitzung = meldende Person, nicht bestätigt, nur die gewählte Nachricht
    require_once $root . '/inc/modules/encreport.php';
    $r = er_db()->query("SELECT author, reporter, verified, content FROM comm_team_reports WHERE kind = 'dm'")->fetchAll(PDO::FETCH_ASSOC);
    $ok = count($r) === 1 && $r[0]['reporter'] === $people['ann']['vrc'] && $r[0]['author'] === $people['bob']['vrc'] && (int)$r[0]['verified'] === 0 && array_column((array)json_decode($r[0]['content'], true), 'text') === ['zum Melden'];
    echo ($ok ? 'ok   ' : 'FAIL ') . "Meldung in der Datenbank\n";
    if (!$ok) $rc = 1;
    $log = implode("\n", preg_grep('/Warning|Fatal|Deprecated|gchatapi:|nexuschat:|gchat-tor:/', explode("\n", (string)@file_get_contents($tmp . '/srv.log'))));
    if ($log !== '') { echo 'FAIL Server-Protokoll: ' . substr($log, 0, 800) . "\n"; $rc = 1; }
} finally { proc_terminate($srv); proc_close($srv); exec('rm -rf ' . escapeshellarg($tmp)); }
exit($rc);
