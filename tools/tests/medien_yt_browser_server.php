<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Testhilfe für medien_yt_browser.js: Wegwerf-Datenbank, ein Mitglied, Quelle YouTube an, GhostSocial API und SponsorBlock als Attrappen,
 * eingebauter PHP-Server. Gibt eine Zeile JSON aus und läuft, bis die Eingabe endet. Kein Netz, keine Konten.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnytb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers'); touch(SV_SUPERUSERS_FILE);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/medien.php';
$db = site_db();
auth_owner_id() ?: auth_create('betrieb', 'Test-Passwort-123!', 1, 'Test');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['YTB']); $role = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$role, 'media.browse']);
$uid = auth_create('mitglied', 'Test-Passwort-123!', $role, 'Mia');
set_setting('media_youtube_on', '1');
$feeds = [];
foreach (['a', 'b'] as $c) {
    $ch = 'UC' . str_repeat($c, 22);
    for ($i = 1; $i <= 3; $i++) {
        $id = str_repeat($c, 10) . $i;
        $feeds[$ch][] = ['id' => $id, 'title' => 'Beispielvideo ' . strtoupper($c) . $i . ' mit einem etwas längeren Titel', 'nsfw' => false, 'author' => ['id' => $ch, 'name' => 'Kanal ' . strtoupper($c)],
            'created_at' => '2026-12-0' . ($c === 'a' ? 7 - $i : 4 - $i) . 'T10:00:00.000Z', 'platform' => ['nsfw_known' => true, 'short' => false], 'media' => [['preview' => 'https://i.ytimg.com/vi/' . $id . '/hq.jpg']]];
    }
}
file_put_contents($tmp . '/feeds.json', json_encode($feeds));
file_put_contents($tmp . '/sa.env', "GN_SOCIALAPI_URL='http://127.0.0.1:9999'\nGN_SOCIALAPI_KEY='" . str_repeat('k', 48) . "'\n");
$mock = $tmp . '/mock.php';
file_put_contents($mock, '<?php putenv("GN_SOCIALAPI_ENV=' . $tmp . '/sa.env"); putenv("GN_SOCIALAPI_URL"); putenv("GN_SOCIALAPI_KEY");'
    . ' $GLOBALS["__sa_transport"] = function ($url, $h, $b) { $p = rawurldecode((string)parse_url($url, PHP_URL_PATH)); $f = json_decode(file_get_contents(' . var_export($tmp . '/feeds.json', true) . '), true);'
    . ' if (str_starts_with($p, "/v1/youtube/feed/UCm")) { $c = (int)@file_get_contents(' . var_export($tmp . '/n', true) . ') + 1; file_put_contents(' . var_export($tmp . '/n', true) . ', (string)$c); return $c % 20 === 0 ? [429, json_encode(["error" => ["code" => "upstream_budget"]])] : [200, json_encode(["ok" => true, "items" => []])]; }'
    . ' if (preg_match("#^/v1/youtube/feed/(.+)$#", $p, $m)) return isset($f[$m[1]]) ? [200, json_encode(["ok" => true, "items" => $f[$m[1]]])] : [502, "{}"]; return [404, "{}"]; };'
    . ' $GLOBALS["__net_resolve"] = fn($h) => ["93.184.216.34"];'
    . ' $GLOBALS["__net_http"] = function ($m, $url, $ip, $hd, $b) {'
    . ' if (str_starts_with($url, "https://sponsor.ajay.app/")) { $out = []; foreach (["a", "b"] as $c) for ($i = 1; $i <= 3; $i++) { $id = str_repeat($c, 10) . $i; if (str_contains($url, "/" . substr(hash("sha256", $id), 0, 5) . "?")) $out[] = ["videoID" => $id, "segments" => [["segment" => [10, 20], "category" => "sponsor", "actionType" => "skip"]]]; }'
    . '   return ["code" => $out ? 200 : 404, "headers" => ["content-type" => "application/json"], "body" => json_encode($out), "error" => ""]; }'
    . ' return ["code" => 200, "headers" => ["content-type" => "image/png"], "body" => base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkaPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=="), "error" => ""]; };');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . ');'
    . ' if (preg_match("#^/assets/[A-Za-z0-9_./-]+$#", $u) && !str_contains($u, "..") && is_file("." . $u)) { $t = ["js" => "text/javascript", "css" => "text/css", "svg" => "image/svg+xml", "json" => "application/json", "webp" => "image/webp", "png" => "image/png"]; header("Content-Type: " . ($t[pathinfo($u, PATHINFO_EXTENSION)] ?? "application/octet-stream")); readfile("." . $u); exit; }'
    . ' define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); require ' . var_export($mock, true) . ';'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (in_array($u, ["/medien.php", "/session.php"], true)) { $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1); exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
echo json_encode(['base' => 'http://127.0.0.1:' . $port, 'member' => $uid]), "\n";
while (fgets(STDIN) !== false) {}
proc_terminate($proc);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
