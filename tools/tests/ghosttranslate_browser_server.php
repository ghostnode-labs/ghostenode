<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Testhilfe für ghosttranslate_browser.js: Wegwerf-Datenbank, Mitglied, eingebauter PHP-Server, beide Übersetzer als Attrappe. Gibt eine JSON-Zeile aus. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngtb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
auth_owner_id() ?: auth_create('betrieb', 'Test-Passwort-123!', 1, 'Test');
$mem = (int)site_db()->query("SELECT id FROM roles WHERE name = 'Mitglied'")->fetchColumn();
$anna = auth_create('anna', 'Test-Passwort-123!', $mem, 'Anna');
set_setting('site_url', 'https://example.org');
set_setting('ghosttranslate_deepl', '1');
set_setting('ghosttranslate_cache', '0');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . ');'
    . ' if (preg_match("#^/assets/[A-Za-z0-9_./-]+$#", $u) && !str_contains($u, "..") && is_file("." . $u)) { $t = ["js" => "text/javascript", "css" => "text/css", "svg" => "image/svg+xml", "webp" => "image/webp", "png" => "image/png"]; header("Content-Type: " . ($t[pathinfo($u, PATHINFO_EXTENSION)] ?? "application/octet-stream")); readfile("." . $u); exit; }'
    . ' define("DATA_DIR", ' . var_export(DATA_DIR, true) . ');'
    . ' $GLOBALS["__gt_env"] = ["GN_LIBRETRANSLATE_URL" => "http://127.0.0.1:5000", "GN_DEEPL_KEY" => "central-0000-1111-2222-333344445555"];'
    . ' $GLOBALS["__tr_http"] = function ($url, $h, $body) { file_put_contents(' . var_export($tmp . '/calls.log', true) . ', (str_contains($url, "127.0.0.1") ? "L" : "D") . "\n", FILE_APPEND); $j = json_decode((string)$body, true); return [200, json_encode(isset($j["q"]) ? ["translatedText" => "LT(" . $j["q"] . ")"] : ["translations" => [["text" => "DL(" . $j["text"][0] . ")"]]])]; };'
    . ' if ($u === "/__testlogin") { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; auth_session(); test_2fa_login(' . $anna . '); site_db()->exec("DELETE FROM gt_usage"); echo "ok"; exit; }'
    . ' if (in_array($u, ["/uebersetzer.php", "/session.php", "/datenschutz.php"], true)) { $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1); exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
echo json_encode(['base' => 'http://127.0.0.1:' . $port, 'log' => $tmp . '/srv.log', 'calls' => $tmp . '/calls.log']), "\n";
while (fgets(STDIN) !== false) {}
proc_terminate($proc);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
