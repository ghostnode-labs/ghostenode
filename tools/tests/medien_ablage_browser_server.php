<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Testhilfe für medien_ablage_browser.js: Wegwerf-Datenbank, Besitzerin mit (nachgestellt) verbundenem Speicher, gemockte Bilder-Quellen,
 * eingebauter PHP-Server. Gibt eine Zeile JSON aus (Adresse, Sitzungs-Cookie) und läuft, bis die Eingabe endet. Kein Netz, keine Konten.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmab-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/medien_ablage.php';
$uid = auth_owner_id() ?: auth_create('betrieb', 'Test-Passwort-123!', 1, 'Test');
$vid = 'usr_00000000-1111-2222-3333-444444444444';
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $vid, 'T', '', time()]);
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'T', ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, time(), time(), time(), time() + 86400]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
set_setting('nsfw_age_' . $uid, date('c'));
ma_cfg_store(['uid' => roles_owner_id(), 'host' => 'u1-sub1.your-storagebox.de', 'user' => 'u1-sub1', 'pw' => crypto_encrypt('medien_ablage', 'attrappe'), 'known' => 'x', 'ok' => 1, 'msg' => '', 'wait' => '']);
file_put_contents($tmp . '/mock.php', <<<'MOCK'
<?php
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$GLOBALS['__ma_sftp'] = fn(array $c) => ['rc' => 0, 'out' => "drwxr-xr-x    2 0        0        0 Jan  1 00:00 Vorhanden\n-rw-r--r--    1 0        0        5 Jan  1 00:00 datei.png\n", 'err' => ''];
$GLOBALS['__net_http'] = function (string $m, string $url) {
    $S = 'https://static1.e621.net/data/'; $posts = [];
    $r = str_contains($url, 'e926') ? 's' : 'e';
    for ($i = 1; $i <= 12; $i++) $posts[] = ['id' => $i, 'rating' => $r, 'tags' => ['wolf', 'platzhalter'], 'flags' => ['deleted' => false], 'stats' => ['score' => ['total' => $i], 'fav_count' => 0],
        'files' => ['meta' => ['ext' => 'png'], 'original' => ['url' => $S . $i . '.png', 'width' => 400, 'height' => 400], 'sample' => ['jpg' => $S . 's' . $i . '.png'], 'preview' => ['jpg' => $S . 'p' . $i . '.png'], 'video' => ['has' => false]]];
    return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode($posts), 'error' => ''];
};
MOCK);
$router = $tmp . '/router.php';
file_put_contents($router, '<?php $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . ');'
    . ' if (preg_match("#^/assets/[A-Za-z0-9_./-]+$#", $u) && !str_contains($u, "..") && is_file("." . $u)) { $t = ["js" => "text/javascript", "css" => "text/css", "svg" => "image/svg+xml", "json" => "application/json", "webp" => "image/webp", "png" => "image/png"]; header("Content-Type: " . ($t[pathinfo($u, PATHINFO_EXTENSION)] ?? "application/octet-stream")); readfile("." . $u); exit; }'
    . ' define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); require ' . var_export($tmp . '/mock.php', true) . ';'
    . ' if ($u === "/__testlogin") { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login(' . $uid . '); echo "ok"; exit; }'
    . ' if (in_array($u, ["/medien.php", "/session.php"], true)) { $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1); exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
echo json_encode(['base' => 'http://127.0.0.1:' . $port, 'dir' => $tmp]), "\n";
while (($line = fgets(STDIN)) !== false) {   // „getrennt“: Speicher als nicht verbunden stellen
    if (trim($line) === 'getrennt') { $c = ma_cfg(); $c['ok'] = 0; ma_cfg_store($c); echo "ok\n"; }
}
proc_terminate($proc);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
