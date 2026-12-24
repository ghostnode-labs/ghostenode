<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Testhilfe für medien_box_browser.js: Wegwerf-Datenbank, Besitzerin mit verbundener Box (lokaler sftp-server, nur lesen, Farbflächen),
 * zweites Konto ohne das Recht, eingebauter PHP-Server. Gibt eine Zeile JSON aus (Adresse, Sitzungs-Cookie) und läuft, bis die Eingabe endet. Kein Netz, keine Konten.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnbxb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/medien_box_bild.php';
$uid = auth_owner_id() ?: auth_create('betrieb', 'Test-Passwort-123!', 1, 'Test');
$vid = 'usr_00000000-1111-2222-3333-444444444444';
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $vid, 'T', '', time()]);
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'T', ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, time(), time(), time(), time() + 86400]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
set_setting('nsfw_age_' . $uid, date('c'));
$box = $tmp . '/box';
$jpg = function (string $p, int $w, int $h, array $c) { if (!is_dir(dirname($p))) mkdir(dirname($p), 0755, true); $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, ...$c)); imagejpeg($im, $p, 85); imagedestroy($im); };
for ($i = 1; $i <= 14; $i++) $jpg($box . '/' . ($i % 2 ? 'Urlaub' : 'Muster/Farben') . "/Farbfläche $i.jpg", 900, 700, [30 + $i * 14, 80 + $i * 7, 200 - $i * 9]);
$gif = imagecreatetruecolor(200, 160); imagefill($gif, 0, 0, imagecolorallocate($gif, 60, 140, 90)); imagegif($gif, $box . '/Muster/kurz.gif'); imagedestroy($gif);
$atom = fn(string $t, string $d) => pack('N', strlen($d) + 8) . $t . $d;
file_put_contents($box . '/film.mp4', $atom('ftyp', "isom\0\0\2\0isomiso2avc1mp41") . $atom('moov', $atom('mvhd', 'x')) . $atom('mdat', str_repeat('V', 4000)));
if (is_file((string)getenv('GN_TEST_FILM'))) copy((string)getenv('GN_TEST_FILM'), $box . '/probefilm.webm');   // medien_player_browser.js
mbx_cfg_store(['uid' => roles_owner_id(), 'host' => 'u1-sub2.your-storagebox.de', 'user' => 'u1-sub2', 'pw' => crypto_encrypt('medien_box', 'attrappe'), 'known' => 'x', 'ok' => 1, 'msg' => '', 'cap_mb' => 500]);
$server = is_executable('/usr/lib/openssh/sftp-server') ? '/usr/lib/openssh/sftp-server' : '/usr/libexec/openssh/sftp-server';
$GLOBALS['__ma_sftp_direct'] = $server . ' -R'; $GLOBALS['__ma_sftp_cwd'] = $box;
mbx_index();
site_db()->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Ohne']); $r = (int)site_db()->lastInsertId();
foreach (['nsfw.browse', 'media.browse'] as $p) site_db()->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]);
$other = auth_create('ohne', 'Test-Passwort-123!', $r, 'Ohne');
$vid2 = 'usr_99999999-1111-2222-3333-444444444444';
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$other, $vid2, 'O', '', time()]);
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'O', ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid2, time(), time(), time(), time() + 86400]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid2]);
set_setting('nsfw_age_' . $other, date('c'));
file_put_contents($tmp . '/mock.php', '<?php $GLOBALS["__ma_sftp_direct"] = ' . var_export($server . ' -R', true) . '; $GLOBALS["__ma_sftp_cwd"] = ' . var_export($box, true) . ';');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . ');'
    . ' if (preg_match("#^/assets/[A-Za-z0-9_./-]+$#", $u) && !str_contains($u, "..") && is_file("." . $u)) { $t = ["js" => "text/javascript", "css" => "text/css", "svg" => "image/svg+xml", "json" => "application/json", "webp" => "image/webp", "png" => "image/png"]; header("Content-Type: " . ($t[pathinfo($u, PATHINFO_EXTENSION)] ?? "application/octet-stream")); readfile("." . $u); exit; }'
    . ' define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); require ' . var_export($tmp . '/mock.php', true) . ';'
    . ' if ($u === "/__testlogin") { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login(isset($_GET["o"]) ? ' . $other . ' : ' . $uid . '); echo "ok"; exit; }'
    . ' if ($u === "/index.php") { echo "start"; exit; }'
    . ' if (in_array($u, ["/medien.php", "/session.php"], true)) { $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1); exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
echo json_encode(['base' => 'http://127.0.0.1:' . $port, 'dir' => $tmp]), "\n";
ini_set('default_socket_timeout', '-1');   // die Eingabe ist ein Socket: ohne das endet der Server nach 60 s
stream_set_timeout(STDIN, 3600);
while (fgets(STDIN) !== false) {}
proc_terminate($proc);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
