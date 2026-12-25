<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Testhilfe für video_dl_browser.js: Wegwerf-Datenbank, Besitzerin mit (nachgestellt) verbundenem Speicher und ein Freund mit einzelnem
 * Twitch-Recht, Attrappe statt yt-dlp, eingebauter PHP-Server. Gibt eine Zeile JSON aus und läuft, bis die Eingabe endet. Kein Netz, keine Konten.
 * Befehle über die Eingabe: „lauf“ (Aufträge mit der Attrappe abarbeiten), „stand“ (ein laufender Auftrag mit halbem Fortschritt).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvdb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers'); touch(SV_SUPERUSERS_FILE);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/video_dl.php';
require_once __DIR__ . '/_2fa.php';
$uid = auth_owner_id() ?: auth_create('betrieb', 'Test-Passwort-123!', 1, 'Test');
$friend = auth_create('freund', 'Test-Passwort-123!', 3, 'Freund');
test_2fa_account($uid);
uperm_grant(user_load($uid), $friend, 'media.dl_twitch', null, 'Test', ['via' => 'web']);
ma_cfg_store(['uid' => roles_owner_id(), 'host' => 'u1-sub1.your-storagebox.de', 'user' => 'u1-sub1', 'pw' => crypto_encrypt('medien_ablage', 'attrappe'), 'known' => 'x', 'ok' => 1, 'msg' => '', 'wait' => '']);
file_put_contents($tmp . '/yt.php', <<<'STUB'
<?php
$args = array_slice($argv, 1);
if (in_array('-J', $args, true)) { preg_match('/v=([A-Za-z0-9_-]{11})/', (string)end($args), $m); echo json_encode(['id' => $m[1] ?? '', '_type' => 'video', 'title' => 'Beispiel', 'availability' => 'public', 'license' => 'Creative Commons', 'channel_id' => 'UCzzzzzzzzzzzzzzzzzzzzzz']); exit; }
foreach ($args as $a) if (str_starts_with($a, 'home:')) file_put_contents(substr($a, 5) . '/v.mp4', "\0\0\0\x18ftypmp42\0\0\0\0mp42isom" . str_repeat("\0", 3000000));
STUB);
$GLOBALS['__vd_ytdlp'] = [PHP_BINARY, $tmp . '/yt.php'];
$mock = $tmp . '/mock.php';
file_put_contents($mock, '<?php $GLOBALS["__vd_ytdlp"] = [PHP_BINARY, ' . var_export($tmp . '/yt.php', true) . ']; $GLOBALS["__ma_sftp"] = fn(array $c) => ["rc" => 0, "out" => "drwxr-xr-x    2 0        0        0 Jan  1 00:00 Vorhanden\n", "err" => ""];');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . ');'
    . ' if (preg_match("#^/assets/[A-Za-z0-9_./-]+$#", $u) && !str_contains($u, "..") && is_file("." . $u)) { $t = ["js" => "text/javascript", "css" => "text/css", "svg" => "image/svg+xml", "json" => "application/json", "webp" => "image/webp", "png" => "image/png"]; header("Content-Type: " . ($t[pathinfo($u, PATHINFO_EXTENSION)] ?? "application/octet-stream")); readfile("." . $u); exit; }'
    . ' define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); require ' . var_export($mock, true) . ';'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (in_array($u, ["/medien.php", "/session.php"], true)) { $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1); exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
echo json_encode(['base' => 'http://127.0.0.1:' . $port, 'owner' => $uid, 'friend' => $friend]), "\n";
require $mock;   // dieselbe Attrappe auch für „lauf“
while (($line = fgets(STDIN)) !== false) {
    if (trim($line) === 'lauf') { ma_refresh(); vd_run(); echo "ok\n"; }
    if (trim($line) === 'stand') {
        site_db()->prepare("INSERT INTO video_dl (user_id, quelle, art, vid, ziel, status, created) VALUES (?, 'youtube', 'video', 'dQw4w9WgXcQ', 'geraet', 'laedt', ?)")->execute([$uid, time()]);
        vd_progress((int)site_db()->query('SELECT MAX(id) FROM video_dl')->fetchColumn(), 'holen', 87 * 1048576, 193 * 1048576, true);
        echo "ok\n";
    }
}
proc_terminate($proc);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
