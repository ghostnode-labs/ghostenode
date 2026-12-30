<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Testhilfe für medien_tg_browser.js: Wegwerf-Datenbank, Besitzerin mit Verified 18+, Lese-Dienst mit Attrappen-Client
 * (tools/tests/tgmedien/attrappe.py – nie Telegram), eingebauter PHP-Server. Gibt eine Zeile JSON aus und läuft, bis die Eingabe endet.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gntgb-' . bin2hex(random_bytes(3));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
$uid = auth_owner_id() ?: auth_create('betrieb', 'Test-Passwort-123!', 1, 'Test');
$vid = 'usr_00000000-1111-2222-3333-444444444444';
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $vid, 'T', '', time()]);
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'T', ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, time(), time(), time(), time() + 86400]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
set_setting('nsfw_age_' . $uid, date('c'));
$sock = $tmp . '/s';
file_put_contents($tmp . '/c', '');
file_put_contents($tmp . '/l', '');
$py = proc_open(['python3', __DIR__ . '/tgmedien/attrappe.py', $sock, $tmp . '/c', $tmp . '/l'], [1 => ['pipe', 'w']], $pp);
if (!$py || trim((string)fgets($pp[1])) !== 'bereit') { fwrite(STDERR, "Attrappen-Dienst startet nicht\n"); exit(1); }
$router = $tmp . '/router.php';
file_put_contents($router, '<?php $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . ');'
    . ' if (preg_match("#^/assets/[A-Za-z0-9_./-]+$#", $u) && !str_contains($u, "..") && is_file("." . $u)) { $t = ["js" => "text/javascript", "css" => "text/css", "svg" => "image/svg+xml", "json" => "application/json", "webp" => "image/webp", "png" => "image/png"]; header("Content-Type: " . ($t[pathinfo($u, PATHINFO_EXTENSION)] ?? "application/octet-stream")); readfile("." . $u); exit; }'
    . ' define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $GLOBALS["__mtg_socket"] = ' . var_export($sock, true) . ';'
    . ' if ($u === "/__testlogin") { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login(' . $uid . '); echo "ok"; exit; }'
    . ' if (in_array($u, ["/medien.php", "/session.php"], true)) { $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1); exit; } http_response_code(404);');
$s = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($s, false))[1]; fclose($s);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4', 'PATH' => (string)getenv('PATH')]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
echo json_encode(['base' => 'http://127.0.0.1:' . $port]), "\n";
ini_set('default_socket_timeout', '-1');   // die Eingabe ist ein Socket: ohne das endet der Server nach 60 s
stream_set_timeout(STDIN, 3600);
while (fgets(STDIN) !== false) {}
proc_terminate($proc);
proc_terminate($py);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
