<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Testhilfe für links_browser.js: Wegwerf-Datenbank, Konto mit GhostLinks-Recht, eingebauter PHP-Server. Gibt eine JSON-Zeile aus und läuft, bis die Eingabe endet. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnlnkb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/ghostlinks.php';
auth_owner_id() ?: auth_create('betrieb', 'Test-Passwort-123!', 1, 'Test');
$mem = (int)site_db()->query("SELECT id FROM roles WHERE name = 'Mitglied'")->fetchColumn();
$anna = auth_create('anna', 'Test-Passwort-123!', $mem, 'Anna');
site_db()->prepare('INSERT INTO user_permissions (user_id, permission, granted_by, note, created, expires) VALUES (?, ?, NULL, ?, ?, NULL)')->execute([$anna, 'ghostlinks.create', '', time()]);
$router = $tmp . '/router.php';
file_put_contents($router, '<?php $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . ');'
    . ' if (preg_match("#^/assets/[A-Za-z0-9_./-]+$#", $u) && !str_contains($u, "..") && is_file("." . $u)) { $t = ["js" => "text/javascript", "css" => "text/css", "svg" => "image/svg+xml", "json" => "application/json", "webp" => "image/webp", "png" => "image/png", "wasm" => "application/wasm"]; header("Content-Type: " . ($t[pathinfo($u, PATHINFO_EXTENSION)] ?? "application/octet-stream")); readfile("." . $u); exit; }'
    . ' define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $_SERVER["GN_LINKS_SITE"] = "https://ghostnode-labs.dev"; require "tools/tests/_gl_art_fake.php";'
    . ' if ($u === "/__testlogin") { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; auth_session(); test_2fa_login(' . $anna . '); echo "ok"; exit; }'
    . ' if (in_array($u, ["/links.php", "/l.php", "/session.php"], true)) { $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1); exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
echo json_encode(['base' => 'http://127.0.0.1:' . $port, 'log' => $tmp . '/srv.log']), "\n";
while (fgets(STDIN) !== false) {}
proc_terminate($proc);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
