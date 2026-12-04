<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 9.6 „Profilbilder überall“ (inc/modules/avatar.php, avatar.php, OIDC-Claim „picture“, tools/avatar-sync.php) – nur Testdaten.
 *   php tools/tests/avatar_test.php              (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/avatar_test.php       (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Discord/VRChat werden nie angefragt (Transport über $GLOBALS['__av_fetch'] ersetzt). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnav-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/avatar.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require_once __DIR__ . '/../../inc/core/accounts.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "== Profilbilder ($engine)\n";
$db = site_db();
av_schema(); oa_schema(); oidc_schema();
$tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name, color) VALUES (?, ?)')->execute(['AvT' . $tag, '#ff8800']); $role = (int)$db->lastInsertId();
$db->prepare('INSERT INTO roles (name, color) VALUES (?, ?)')->execute(['AvMod' . $tag, '#38d5e6']); $modRole = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$modRole, 'avatars.moderate']);
$A = auth_create('ava' . $tag, 'Test-Passwort-123!', $role, 'Anna Bild');
$B = auth_create('avb' . $tag, 'Test-Passwort-123!', $role, 'Bea Bild');
$M = auth_create('avm' . $tag, 'Test-Passwort-123!', $modRole, 'Mod Bild');
$ua = user_load($A); $ub = user_load($B); $um = user_load($M);
av_rows(true);

/** Testbild (PNG/JPEG/GIF/WebP) w × h mit Farbverlauf */
function img(int $w, int $h, string $fmt = 'png'): string {
    $im = imagecreatetruecolor($w, $h);
    for ($x = 0; $x < $w; $x += max(1, intdiv($w, 16))) imagefilledrectangle($im, $x, 0, $x + intdiv($w, 16), $h, imagecolorallocate($im, ($x * 7) % 256, 90, 200));
    ob_start(); match ($fmt) { 'jpeg' => imagejpeg($im, null, 90), 'gif' => imagegif($im), 'webp' => imagewebp($im), 'bmp' => imagebmp($im), default => imagepng($im) }; imagedestroy($im);
    return (string)ob_get_clean();
}
/** PNG, dessen Kopf eine riesige Fläche behauptet (Dekompressionsbombe) – gültige CRC, kaum Daten */
function png_bomb(int $w, int $h): string {
    $chunk = fn(string $t, string $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress(str_repeat("\0", 64))) . $chunk('IEND', '');
}

// ---------- Helfer + Standardbild ----------
$s0 = av_state($A);
t($s0['source'] === 'default' && $s0['file'] === '' && $s0['v'] === 'gff8800', 'ohne Bild: Geistling in der Rollenfarbe (Version = Farbe) ' . json_encode($s0));
$url = user_avatar_url($A, 100);
t((bool)preg_match('#^avatar\.php\?u=' . $A . '&s=128&v=gff8800&k=[0-9a-f]{16}$#', $url), 'user_avatar_url: Größe auf 128 gerundet, Version + Signatur ' . $url);
t(strpos(user_avatar_url($A, 512, true, 'png'), 'https://') === 0 && substr(user_avatar_url($A, 512, true, 'png'), -6) === '&f=png', 'absolute Adresse (https) mit Format');
t(av_sig($A) !== av_sig($B) && strlen(av_sig($A)) === 16, 'Signatur je Konto verschieden');
t(av_state(999999)['source'] === 'default', 'unbekanntes Konto → Geistling (kein Fehler)');
t(strpos(user_avatar_img($A, 32, 'x', 'Anna'), 'width="32"') !== false && strpos(user_avatar_img($A, 32), 's=64') !== false, 'user_avatar_img: feste Größe, doppelte Auflösung');
[$gb, $gm] = av_bytes($A, 128, 'png');
$gi = getimagesizefromstring($gb);
t($gm === 'image/png' && $gi[0] === 128 && $gi[1] === 128, 'Geistling als PNG 128 × 128');
[$gw, $gwm] = av_bytes($A, 64, 'webp');
t($gwm === 'image/webp' && getimagesizefromstring($gw)[0] === 64, 'Geistling als WebP 64 × 64');
$gimg = imagecreatefromstring($gb); $c = imagecolorat($gimg, 64, 50);
t((($c >> 16) & 255) > 200 && (($c >> 8) & 255) > 100 && ($c & 255) < 80, 'Geistling in Rollenfarbe gezeichnet (Orange in der Mitte)');

// ---------- Prüfung der Uploads ----------
t(err(fn() => av_check_bytes('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')) !== '' , 'SVG wird als Upload abgelehnt');
t(str_contains(err(fn() => av_check_bytes('<svg width="10" height="10"></svg>')), 'SVG'), 'SVG ohne XML-Kopf: abgelehnt mit Hinweis');
t(str_contains(err(fn() => av_check_bytes(img(64, 64, 'bmp'))), 'Nur PNG'), 'falscher Typ (BMP) abgelehnt');
t(err(fn() => av_check_bytes('GIF89a kaputt')) !== '' && err(fn() => av_check_bytes(random_bytes(400))) !== '', 'kaputte Datei / Zufallsdaten abgelehnt');
t(str_contains(err(fn() => av_check_bytes(str_repeat('A', AV_MAX_BYTES + 1))), '5 MB'), 'zu groß (> 5 MB) abgelehnt');
t(str_contains(err(fn() => av_check_bytes(png_bomb(30000, 30000))), 'zu viele Pixel'), 'Dekompressionsbombe (30000 × 30000 laut Kopf) abgelehnt, bevor dekodiert wird');
t(str_contains(err(fn() => av_check_bytes(png_bomb(4096, 4097))), 'zu viele Pixel'), 'knapp über der Grenze abgelehnt');
t(str_contains(err(fn() => av_check_bytes(img(20, 200))), 'zu klein'), 'zu klein abgelehnt');
t(av_check_bytes(img(300, 200, 'jpeg'))[2] === 'image/jpeg' && av_check_bytes(img(64, 64, 'gif'))[2] === 'image/gif' && av_check_bytes(img(64, 64, 'webp'))[2] === 'image/webp', 'JPEG, GIF, WebP angenommen');
t(str_contains(err(fn() => av_upload($A, ['error' => UPLOAD_ERR_OK, 'tmp_name' => __FILE__, 'size' => 10], [], $ua)), 'Upload fehlgeschlagen'), 'av_upload nimmt nur echte Uploads (is_uploaded_file)');
t(str_contains(err(fn() => av_upload($A, ['error' => UPLOAD_ERR_INI_SIZE], [], $ua)), '5 MB'), 'av_upload: zu groß laut PHP → deutscher Hinweis');

// ---------- Neu kodieren, Zuschnitt ----------
t(av_crop_rect(400, 200, null) === [100, 0, 200], 'ohne Zuschnitt: mittiges Quadrat');
t(av_crop_rect(400, 200, ['x' => 350, 'y' => -5, 'size' => 150]) === [250, 0, 150], 'Zuschnitt wird ins Bild geschoben');
t(av_crop_rect(400, 200, ['x' => 0, 'y' => 0, 'size' => 9999]) === [0, 0, 200], 'Zuschnitt höchstens so groß wie die kurze Seite');
$jpg = img(640, 480, 'jpeg');
$app1 = "Exif\0\0GPS-GEHEIM-1234"; $jpg = substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', 2 + strlen($app1)) . $app1 . substr($jpg, 2);   // APP1 mit „Metadaten“
t(getimagesizefromstring($jpg) !== false, 'Test-JPEG mit Metadaten ist gültig');
$st = av_set_bytes($A, $jpg, 'upload', ['x' => 10, 'y' => 20, 'size' => 300], $ua);
t($st['source'] === 'upload' && preg_match('/^[0-9a-f]{32}$/', $st['file']) && $st['v'] === substr($st['file'], 0, 12), 'Upload gespeichert, Version = Anfang des Dateinamens');
$ok = true; $meta = false;
foreach (AV_SIZES as $px) foreach (['png', 'webp'] as $ext) {
    $f = av_dir() . '/' . $st['file'] . '_' . $px . '.' . $ext;
    $i = @getimagesize($f);
    if (!$i || $i[0] !== $px || $i[1] !== $px) $ok = false;
    if (str_contains((string)@file_get_contents($f), 'GPS-GEHEIM')) $meta = true;
}
t($ok, 'neu kodiert: 512/128/64 als PNG und WebP, alle quadratisch');
t(!$meta, 'Metadaten (EXIF) sind nach dem Neu-Kodieren weg');
t(strpos(realpath(av_dir()), realpath(DATA_DIR)) === 0, 'Ablage im gesperrten Datenordner (nicht im Webroot)');
$old = $st['file'];
$st2 = av_set_bytes($A, img(256, 256), 'upload', null, $ua);
t($st2['file'] !== $old && !is_file(av_dir() . '/' . $old . '_512.png'), 'neues Bild: altes wird gelöscht');
t(user_avatar_url($A) !== $url, 'Adresse ändert sich mit dem Bild (Zwischenspeicher)');

// ---------- Wechsel-Grenze ----------
$db->prepare('DELETE FROM avatar_log WHERE user_id = ?')->execute([$B]);
for ($i = 0; $i < AV_DAY_LIMIT; $i++) av_set_bytes($B, img(64, 64), 'upload', null, $ub);
t(av_changes_left($B) === 0, 'nach ' . AV_DAY_LIMIT . ' Wechseln ist die Grenze erreicht');
t(str_contains(err(fn() => av_set_bytes($B, img(64, 64), 'upload', null, $ub)), 'heute schon'), 'sechster Wechsel in 24 h abgelehnt');
av_reset($B, $ub);
t(av_state($B)['source'] === 'default', 'zurück auf den Geistling geht trotzdem (zählt nicht)');
$db->prepare('UPDATE avatar_log SET ts = ? WHERE user_id = ?')->execute([time() - 90000, $B]);
t(av_changes_left($B) === AV_DAY_LIMIT, 'nach 24 Stunden wieder volle Grenze');

// ---------- Andere Quellen (gemockt) ----------
$calls = [];
$GLOBALS['__av_fetch'] = function (string $u, array $h) use (&$calls) { $calls[] = [$u, $h]; return img(128, 128); };
t(str_contains(err(fn() => av_use_source($B, 'discord', $ub)), 'Discord'), 'Discord ohne Verknüpfung → Hinweis');
acc_schema();
$db->prepare('UPDATE users SET discord_avatar = ? WHERE id = ?')->execute(['https://cdn.discordapp.com/avatars/123456789012345678/a_0123456789abcdef0123456789abcdef.png?size=128', $B]);
t(av_discord_url($B) === 'https://cdn.discordapp.com/avatars/123456789012345678/a_0123456789abcdef0123456789abcdef.png?size=512', 'Discord-Bild in 512 px (nur cdn.discordapp.com)');
av_use_source($B, 'discord', $ub);
t(av_state($B)['source'] === 'discord' && ($calls[0][0] ?? '') === av_discord_url($B), 'Discord-Bild übernommen (Transport gemockt)');
$db->prepare('UPDATE users SET discord_avatar = ? WHERE id = ?')->execute(['https://evil.example/x.png', $B]);
t(av_discord_url($B) === '', 'fremder Host als Discord-Bild → ignoriert');
$GLOBALS['__av_fetch'] = fn() => '<svg></svg>';
t(str_contains(err(fn() => av_set_bytes($B, (string)($GLOBALS['__av_fetch'])(), 'vrchat', null, $ub)), 'SVG'), 'geholtes Bild wird genauso geprüft (SVG abgelehnt)');
t(str_contains(err(fn() => av_use_source($B, 'vrchat', $ub)), 'VRChat'), 'VRChat ohne Verbindung → Hinweis, keine Anfrage');
t(str_contains(err(fn() => av_use_source($B, 'gravatar', $ub)), 'Unbekannte'), 'unbekannte Quelle abgelehnt');
unset($GLOBALS['__av_fetch']);

// ---------- Melden + Moderation ----------
$db->prepare('DELETE FROM avatar_log WHERE user_id = ?')->execute([$B]);
av_reset($B, $ub);
t(str_contains(err(fn() => av_report($B, $ua, 'nsfw')), 'Standardbild'), 'Geistling kann man nicht melden');
t(str_contains(err(fn() => av_report($A, $ua, 'nsfw')), 'eigene'), 'eigenes Bild nicht meldbar');
t(str_contains(err(fn() => av_report($A, $ub, 'quatsch')), 'Grund'), 'Meldung braucht einen bekannten Grund');
t(str_contains(av_report($A, $ub, 'nsfw', 'unpassend'), 'Danke'), 'Meldung angenommen');
t(str_contains(av_report($A, $ub, 'abuse'), 'Schon gemeldet'), 'doppelte Meldung derselben Person → nur Hinweis');
t(av_open_count() >= 1 && count(array_filter(av_reports_open(), fn($r) => $r['user_id'] === $A)) === 1, 'offene Meldungen je Bild zusammengefasst');
t(str_contains(err(fn() => av_mod_remove($A, $ub, 'nein')), 'Recht'), 'ohne Recht avatars.moderate kein Entfernen');
t(str_contains(err(fn() => av_mod_remove($A, $um, '  ')), 'Grund'), 'Entfernen braucht einen Grund');
$fileA = av_state($A)['file'];
t(str_contains(av_mod_remove($A, $um, 'nicht jugendfrei'), 'entfernt'), 'Moderation entfernt das Bild');
t(av_state($A)['source'] === 'default' && !is_file(av_dir() . '/' . $fileA . '_128.png'), 'danach Geistling, Dateien gelöscht');
$rn = av_removed_notice($A);
t($rn !== null && $rn['reason'] === 'nicht jugendfrei', 'Person sieht Grund der Entfernung');
t(count(array_filter(av_reports_open(), fn($r) => $r['user_id'] === $A)) === 0, 'Meldungen zum Bild erledigt');
$au = $db->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'Profilbild entfernt (Moderation)' AND detail LIKE ?"); $au->execute(['%#' . $A . '%']);
t((int)$au->fetchColumn() === 1, 'Entfernen steht im Protokoll');
av_set_bytes($A, img(64, 64), 'upload', null, $ua);
t(av_removed_notice($A) === null, 'neues Bild → Hinweis verschwindet');
av_report($A, $ub, 'other');
t(str_contains(av_mod_dismiss($A, $um), 'bleibt'), 'Meldungen abweisen: Bild bleibt');
av_report($A, $um, 'other');
av_set_bytes($A, img(80, 80), 'upload', null, $ua);
t(count(array_filter(av_reports_open(), fn($r) => $r['user_id'] === $A)) === 0, 'Meldung zu einem alten Bild erledigt sich von selbst');

// ---------- OIDC „picture“ ----------
$_SERVER['HTTPS'] = 'on'; $_SERVER['HTTP_HOST'] = 'gn.example'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
$app = ['client_id' => 'gnc_' . str_repeat('a', 24)];
$tokP = oidc_id_token($app, $ua, ['s' => ['openid', 'profile'], 'n' => '']);
$cl = json_decode(base64_decode(strtr(explode('.', $tokP)[1], '-_', '+/')), true);
t(($cl['picture'] ?? '') === 'https://gn.example/' . user_avatar_url($A, 512, false, 'png'), 'id_token (profile): picture = absolute https-Adresse mit Version ' . ($cl['picture'] ?? '-'));
t(str_contains((string)$cl['picture'], '&v=' . av_state($A)['v']), 'picture enthält die aktuelle Version (Cache-Busting)');
$tokN = oidc_id_token($app, $ua, ['s' => ['openid'], 'n' => '']);
t(!isset(json_decode(base64_decode(strtr(explode('.', $tokN)[1], '-_', '+/')), true)['picture']), 'ohne Scope profile kein picture');
t(in_array('picture', oidc_discovery()['claims_supported'], true), 'Discovery nennt den Claim picture');
$_SERVER['HTTPS'] = 'off';
t(oidc_picture($ua) === '', 'ohne https keine picture-Adresse');
$_SERVER['HTTPS'] = 'on';

// ---------- Abgleich-Liste ----------
$list = av_sync_list();
t(isset($list[(string)$A]) && $list[(string)$A]['v'] === av_state($A)['v'] && strpos($list[(string)$A]['path'], '/avatar.php?u=' . $A . '&') === 0, 'Abgleich-Liste: sub → Version + Pfad');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$B]);
t(!isset(av_sync_list()[(string)$B]), 'gesperrte Konten fehlen in der Liste');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$B]);
$cli = function (array $a, string $in = '') use ($tmp, $cfg) {
    file_put_contents($tmp . '/cli.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = ' . var_export($cfg, true) . '; if ($c) $GLOBALS["__db_cfg"] = $c; $argv = ' . var_export(array_merge(['avatar-sync.php'], $a), true) . '; require ' . var_export(realpath(__DIR__ . '/../avatar-sync.php'), true) . ';');
    $p = proc_open([PHP_BINARY, $tmp . '/cli.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    fwrite($pp[0], $in); fclose($pp[0]);
    $o = stream_get_contents($pp[1]); $e = stream_get_contents($pp[2]); fclose($pp[1]); fclose($pp[2]);
    return [proc_close($p), $o, $e];
};
[$rc, $o] = $cli(['list', '--base=https://gn.example']);
$j = json_decode($o, true);
t($rc === 0 && ($j['base'] ?? '') === 'https://gn.example' && ($j['users'][(string)$A]['v'] ?? '') === av_state($A)['v'], 'tools/avatar-sync.php list');
[$rc, $o] = $cli(['png', '--sub=' . $A, '--size=512']);
$pi = @getimagesizefromstring($o);
t($rc === 0 && $pi && $pi[0] === 512 && $pi[2] === IMAGETYPE_PNG, 'tools/avatar-sync.php png → 512 px PNG');
[$rc] = $cli(['png', '--sub=1; rm -rf /']);
t($rc === 2, 'png: ungültiges sub abgelehnt');
[$rc] = $cli(['list', '--base=http://unsicher.example']);
t($rc === 2, 'list: nur https-Basis');

// ---------- avatar.php über den eingebauten Server ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');
$f = ltrim(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if ($f !== "avatar.php") { http_response_code(404); exit; }
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, array $hdr = [], string $method = 'GET', array $post = []): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . '/' . ltrim($path, '/'));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $hdr, CURLOPT_CUSTOMREQUEST => $method];
    if ($post) $o[CURLOPT_POSTFIELDS] = http_build_query($post);
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
try {
    av_rows(true);
    $u = user_avatar_url($A, 128);
    $r = req($u, ['Accept: image/webp,image/*']);
    t($r['code'] === 200 && stripos($r['head'], 'Content-Type: image/webp') !== false && getimagesizefromstring($r['body'])[0] === 128, 'avatar.php: WebP für Browser, die es können');
    t(stripos($r['head'], 'max-age=31536000, immutable') !== false && stripos($r['head'], 'nosniff') !== false && stripos($r['head'], "default-src 'none'") !== false, 'aktuelle Version: ein Jahr zwischenspeicherbar, nosniff, CSP');
    preg_match('/ETag: ("[^"]+")/i', $r['head'], $m);
    $r2 = req($u, ['Accept: image/webp', 'If-None-Match: ' . ($m[1] ?? 'x')]);
    t($r2['code'] === 304 && $r2['body'] === '', 'If-None-Match → 304');
    $r = req($u . '&f=png');
    t($r['code'] === 200 && stripos($r['head'], 'Content-Type: image/png') !== false, 'f=png → PNG');
    $r = req(preg_replace('/&v=[^&]+/', '&v=alt', $u));
    t($r['code'] === 200 && stripos($r['head'], 'max-age=60') !== false && stripos($r['head'], 'immutable') === false, 'alte Version: aktuelles Bild, nur kurz zwischenspeichern');
    $r = req(preg_replace('/&k=[0-9a-f]+/', '&k=0000000000000000', $u));
    t($r['code'] === 404 && $r['body'] === '', 'falsche Signatur → 404 (keine Aufzählung)');
    t(req('avatar.php?u=' . $B . '&s=64')['code'] === 404, 'ohne Signatur → 404');
    $r = req(user_avatar_url($B, 64, false, 'png'));
    t($r['code'] === 200 && getimagesizefromstring($r['body'])[0] === 64, 'Geistling über avatar.php (64 px)');
    $r = req('avatar.php?do=report', [], 'POST', ['u' => $A, 'reason' => 'nsfw']);
    t($r['code'] === 403 || $r['code'] === 302, 'Melden ohne Anmeldung → abgelehnt');
} finally { proc_terminate($proc); }

// ---------- Konto löschen ----------
$fileA = av_state($A)['file'];
av_delete_user($A);
t(av_state($A)['source'] === 'default' && !is_file(av_dir() . '/' . $fileA . '_64.png'), 'Konto gelöscht → Bild + Zeilen weg');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
