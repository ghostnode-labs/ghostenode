<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Testhilfe für ghostsky_browser.js: Wegwerf-Datenbank, Besitzerin mit einem verbundenen Attrappen-Konto, eingebauter PHP-Server.
 * Gibt eine Zeile JSON aus und läuft, bis die Eingabe endet. Kein Netz, nur ausgedachte Inhalte.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$tmp = sys_get_temp_dir() . '/gnskyb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers'); touch(SV_SUPERUSERS_FILE);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site-test.de';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostsky_web.php';
$GLOBALS['FAKE_FILE'] = $tmp . '/fake.json';
require __DIR__ . '/lib/atpc_fake.php';
set_setting('site_url', 'https://site-test.de');
$uid = auth_owner_id() ?: auth_create('betrieb', 'Test-Passwort-123!', 1, 'Test');
$write = ($argv[1] ?? '') === 'schreiben';
atpc_start($uid, AF_HANDLE, 's', $write);
atpc_finish($uid, ['state' => af_state()['par']['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'], 's');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . ');'
    . ' if (preg_match("#^/assets/[A-Za-z0-9_./-]+$#", $u) && !str_contains($u, "..") && is_file("." . $u)) { $t = ["js" => "text/javascript", "css" => "text/css", "svg" => "image/svg+xml", "json" => "application/json", "webp" => "image/webp", "png" => "image/png"]; header("Content-Type: " . ($t[pathinfo($u, PATHINFO_EXTENSION)] ?? "application/octet-stream")); readfile("." . $u); exit; }'
    . ' define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); $GLOBALS["FAKE_FILE"] = ' . var_export($GLOBALS['FAKE_FILE'], true) . '; require "tools/tests/lib/atpc_fake.php";'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (in_array($u, ["/ghostsky.php", "/session.php", "/datenschutz.php"], true)) { $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1); exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
echo json_encode(['base' => 'http://127.0.0.1:' . $port, 'owner' => $uid, 'log' => $tmp . '/srv.log']), "\n";
while (fgets(STDIN) !== false) {}
proc_terminate($proc);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
