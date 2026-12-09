<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 📤 GhostNode Upload (upload.php, inc/modules/upload.php, Admin → 📤 Upload) – nur Testdaten und selbst erzeugte Bilder
 * in einem Wegwerf-Ordner (UPL_DIR, DATA_DIR), kein Netz, keine echten Konten.
 *   php tools/tests/upload_test.php              (SQLite)
 *   php my.php tools/tests/upload_test.php       (MariaDB/MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port) für die Seiten-Tests (CSRF, Herkunft, Melden ohne Anmeldung).
 * Die Auslieferung über nginx (451/410, Köpfe, kein PHP) prüft tools/tests/upload_root_test.sh.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnupl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('UPL_DIR', $tmp . '/upload');
mkdir(UPL_DIR, 0755, true);
file_put_contents(UPL_DIR . '/upload.conf', "host=up.gn.example.test\nsite=https://gn.example.test\n");
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/upload.php';
require_once $root . '/inc/admin/upload_tab.php';
require_once $root . '/inc/core/tasks.php';
require_once $root . '/inc/core/sitenav.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = '', int $code = 0): bool { try { $f(); } catch (Throwable $e) { return ($rx === '' || (bool)preg_match($rx, $e->getMessage())) && (!$code || ($e instanceof UplError && $e->http === $code)); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function rl_reset(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo 'Datenbank: ' . $engine . "\n";
$db = site_db();
upl_schema();
if (db_is_mysql()) foreach (['upload_files', 'upload_reports', 'upload_bans'] as $tb) $db->exec('DELETE FROM ' . $tb);
foreach (UPL_DEFAULTS as $k => $v) set_setting($k, $v);
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
$tag = bin2hex(random_bytes(3));
$mkrole = function (array $perms, string $slug = '') use ($db, $tag) {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Up' . $tag . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId();
    if ($slug !== '') $db->prepare('UPDATE roles SET slug = ? WHERE id = ?')->execute([$slug, $id]);
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rPlain = $mkrole([]); $rMod = $mkrole(['admin.access', 'upload.moderate']); $rSys = $mkrole(['admin.access', 'system.manage']);
$U = [];
foreach (['ann' => $rPlain, 'ben' => $rPlain, 'cat' => $rPlain, 'dan' => $rPlain, 'eve' => $rPlain, 'fay' => $rPlain, 'mod' => $rMod, 'sys' => $rSys] as $k => $r) $U[$k] = auth_create($k . $tag, 'Test-Passwort-123!', $r, ucfirst($k) . ' Test');
$u = fn(string $k) => user_load($U[$k]);

// ---------- Testbilder (selbst erzeugt) ----------
function gd_png(int $w = 40, int $h = 30, bool $noise = false): string {
    $im = imagecreatetruecolor($w, $h); imagealphablending($im, false); imagesavealpha($im, true);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($im, 56, 213, 230, 20));
    if ($noise) for ($y = 0; $y < $h; $y++) for ($x = 0; $x < $w; $x++) imagesetpixel($im, $x, $y, random_int(0, 0xFFFFFF));
    ob_start(); imagepng($im); return (string)ob_get_clean();
}
function gd_jpg(int $w = 60, int $h = 40): string { $im = imagecreatetruecolor($w, $h); imagefilledrectangle($im, 0, 0, $w / 2, $h - 1, imagecolorallocate($im, 255, 0, 0)); ob_start(); imagejpeg($im, null, 90); return (string)ob_get_clean(); }
function gd_webp(): string { $im = imagecreatetruecolor(50, 20); ob_start(); imagewebp($im, null, 80); return (string)ob_get_clean(); }
function gd_gif(int $c): string { $im = imagecreate(16, 12); imagecolorallocate($im, $c, 255 - $c, 80); imagecolorallocate($im, 0, 0, 0); imagerectangle($im, 2, 2, 10, 8, 1); ob_start(); imagegif($im); return (string)ob_get_clean(); }
function png_chunk(string $type, string $data): string { return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data)); }
/** JPEG mit EXIF: Ausrichtung 6 (90° im Uhrzeigersinn), Kamera „GPSSECRET-CAM“ und ein GPS-Block */
function jpg_exif(): string {
    $e = fn(int $tag, int $type, int $cnt, string $val) => pack('nnN', $tag, $type, $cnt) . str_pad($val, 4, "\0");
    $ifd0 = pack('n', 3) . $e(0x010F, 2, 14, pack('N', 50)) . $e(0x0112, 3, 1, pack('n', 6)) . $e(0x8825, 4, 1, pack('N', 64)) . pack('N', 0);
    $tiff = "MM\0\x2A" . pack('N', 8) . $ifd0 . "GPSSECRET-CAM\0" . pack('n', 1) . $e(0x0001, 2, 2, "N\0") . pack('N', 0);
    $app1 = "Exif\0\0" . $tiff;
    $j = gd_jpg();
    return substr($j, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($j, 2);
}
/** animierte GIF aus zwei GD-Einzelbildern (je eigene Palette) + Kommentar, XMP-artiger Block und Daten nach dem Ende */
function gif_anim(): string {
    $parts = [];
    foreach ([gd_gif(10), gd_gif(200)] as $g) {
        $pk = ord($g[10]); $gctLen = 3 * (1 << (($pk & 7) + 1)); $gct = substr($g, 13, $gctLen);
        $p = 13 + $gctLen;
        while ($g[$p] === "\x21") { $p += 2; while (($l = ord($g[$p])) > 0) $p += 1 + $l; $p++; }   // Erweiterungen von GD überspringen
        $desc = substr($g, $p, 10); $desc[9] = chr(ord($desc[9]) | 0x80 | ($pk & 7));
        $data = substr($g, $p + 10, strrpos($g, "\x3B") - $p - 10);
        $parts[] = ['lsd' => substr($g, 6, 7), 'gct' => $gct, 'frame' => $desc . $gct . $data];
    }
    $lsd = $parts[0]['lsd']; $lsd[4] = chr(ord($lsd[4]) & 0x70);   // ohne globale Palette
    $gce = "\x21\xF9\x04\x04\x0A\x00\x00\x00";
    return 'GIF89a' . $lsd . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00" . "\x21\xFE\x0DCOMMENTSECRET\x00" . "\x21\xFF\x0BXMP DataXMP\x09<x:xmp/>\x00\x00"
        . $gce . $parts[0]['frame'] . $gce . $parts[1]['frame'] . "\x3B" . '<script>alert(1)</script>';
}
$PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

// ---------- Erkennen, Prüfen, neu kodieren ----------
t(upl_sniff(gd_png()) === 'png' && upl_sniff(gd_jpg()) === 'jpg' && upl_sniff(gd_webp()) === 'webp' && upl_sniff(gd_gif(1)) === 'gif' && upl_sniff($PDF) === 'pdf' && upl_sniff('<svg/>') === '', 'Art an den ersten Bytes erkannt');
$p = upl_process(gd_png(40, 30));
t($p['ext'] === 'png' && $p['mime'] === 'image/png' && $p['w'] === 40 && $p['h'] === 30 && $p['thumb'] && imagecreatefromstring($p['bytes']) !== false, 'PNG angenommen, neu kodiert, Vorschau erzeugt');
$p = upl_process(gd_webp());
t($p['ext'] === 'webp' && $p['w'] === 50 && $p['h'] === 20 && upl_sniff($p['bytes']) === 'webp', 'WebP angenommen und neu kodiert');
$ex = jpg_exif();
t(str_contains($ex, 'GPSSECRET') && upl_jpeg_orientation($ex) === 6, 'Testbild hat EXIF (GPS, Kamera, Ausrichtung 6)');
$p = upl_process($ex);
t($p['ext'] === 'jpg' && !str_contains($p['bytes'], 'Exif') && !str_contains($p['bytes'], 'GPSSECRET'), 'EXIF/GPS nach dem neu Kodieren entfernt');
t($p['w'] === 40 && $p['h'] === 60, 'Ausrichtung aus EXIF angewendet (60×40 → 40×60)');
$ga = gif_anim();
$p = upl_process($ga);
t($p['ext'] === 'gif' && $p['frames'] === 2 && str_contains($p['bytes'], 'NETSCAPE2.0') && imagecreatefromstring($p['bytes']) !== false, 'animierte GIF: Animation bleibt (2 Bilder, Wiederholung)');
t(!str_contains($p['bytes'], 'COMMENTSECRET') && !str_contains($p['bytes'], 'XMP') && !str_contains($p['bytes'], '<script') && substr($p['bytes'], -1) === "\x3B", 'GIF: Kommentar, fremder Block und Daten nach dem Ende entfernt');
t(throws(fn() => upl_gif_clean(substr($ga, 0, 60)), '/unvollständig|beschädigt/'), 'abgeschnittene GIF abgelehnt');
$poly = gd_png(32, 32);
$poly = substr($poly, 0, -12) . png_chunk('tEXt', "Comment\0<script>alert(1)</script>") . substr($poly, -12) . '<html><body><script>alert(2)</script></body></html>';
$p = upl_process($poly);
t($p['ext'] === 'png' && !str_contains($p['bytes'], '<script') && !str_contains($p['bytes'], '<html'), 'Polyglott (HTML in PNG-Text und nach dem Ende): Inhalt entfernt');
t(throws(fn() => upl_process('<html><script>alert(1)</script></html>'), '/HTML/', 415), 'HTML-Datei abgelehnt (415)');
t(throws(fn() => upl_process('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), '/SVG/', 415), 'SVG abgelehnt (415)');
t(throws(fn() => upl_process("\x89PNG\r\n\x1a\n" . str_repeat('kaputt', 40)), '/passt nicht|beschädigt|Pixel/'), 'falsche/kaputte Daten hinter PNG-Kennung abgelehnt (vor dem Dekodieren)');
t(throws(fn() => upl_process("\xFF\xD8\xFF" . gd_png()), '', 415), 'JPEG-Kennung mit anderem Inhalt abgelehnt');
t(throws(fn() => upl_process('MZ' . str_repeat("\0", 100)), '/nicht erlaubt/', 415), 'Programmdatei abgelehnt');
t(throws(fn() => upl_process(''), '/Leere/'), 'leere Datei abgelehnt');
$bomb = "\x89PNG\r\n\x1a\n" . png_chunk('IHDR', pack('NNCCCCC', 20000, 20000, 8, 6, 0, 0, 0)) . png_chunk('IDAT', gzcompress('')) . png_chunk('IEND', '');
t(throws(fn() => upl_process($bomb), '/zu viele Pixel/', 413), 'Dekompressionsbombe (20000×20000) vor dem Dekodieren abgelehnt');
$vp8x = 'VP8X' . pack('V', 10) . "\x02\0\0\0" . substr(pack('V', 99), 0, 3) . substr(pack('V', 99), 0, 3);
$awebp = 'RIFF' . pack('V', 4 + strlen($vp8x)) . 'WEBP' . $vp8x;
t(throws(fn() => upl_process($awebp), '/Animierte WebP/', 415), 'animierte WebP abgelehnt (Hinweis auf GIF)');
t(throws(fn() => upl_process($PDF), '/PDF/', 415), 'PDF ohne Einstellung abgelehnt');
t(upl_process($PDF, true)['ext'] === 'pdf', 'PDF mit Einstellung angenommen (unverändert)');
t(throws(fn() => upl_process(str_replace('/Type /Catalog', '/Type /Catalog /OpenAction << /S /JavaScript /JS (app.alert(1)) >>', $PDF), true), '/aktiven Inhalten/'), 'PDF mit JavaScript abgelehnt');
t(throws(fn() => upl_process(str_replace('/Type /Catalog', '/Type /Catalog /Names << /J#61vaScript 2 0 R >>', $PDF), true), '/aktiven Inhalten/'), 'PDF mit verstecktem /J#61vaScript abgelehnt');

// ---------- Speichern, Adressen, Ansichtsseite ----------
rl_reset();
$res = upl_store($u('ann'), gd_png(80, 60), 'Mein Bild <b>.png', '7d', '203.0.113.7');
$r = $res['row']; $id = $r['id'];
t(upl_valid_id($id) && strlen($id) === 12 && preg_match('/^[0-9A-Za-z]+$/', $id), 'ID: 12 Zeichen Base62');
t(is_file(upl_path('f', $id, 'png')) && is_file(upl_path('t', $id, $r['thumb_ext'])) && is_file(upl_path('v', $id)) && str_contains(upl_path('f', $id, 'png'), '/pub/f/' . substr($id, 0, 2) . '/'), 'Datei, Vorschau und Ansichtsseite im verteilten Ordner (pub/f/<ab>/)');
t((fileperms(upl_path('f', $id, 'png')) & 0777) === 0644, 'Datei 0644 (nginx liest, nichts ausführbar)');
t($r['expires'] - $r['created'] === 7 * 86400 && $r['status'] === 'active' && $r['orig_name'] === 'Mein Bild b.png' && (int)$r['user_id'] === $U['ann'], 'Zeile: Ablauf 7 Tage, aktiv, Name gesäubert, Konto');
t($r['ip_hash'] !== '' && $r['ip_hash'] !== '203.0.113.7' && strlen($r['ip_hash']) === 32 && $r['ip_hash'] === upl_ip_hash('203.0.113.7'), 'Upload-IP nur als HMAC gespeichert');
$dump = json_encode($db->query('SELECT * FROM upload_files')->fetchAll());
t(!str_contains($dump, '203.0.113.7'), 'Klar-IP steht nirgends in der Tabelle');
$l = $res['links'];
t($l['direct'] === 'https://up.gn.example.test/' . $id . '.png' && $l['viewer'] === 'https://up.gn.example.test/v/' . $id && $l['thumb'] === 'https://up.gn.example.test/t/' . $id . '.' . $r['thumb_ext'], 'Adressen auf up.<Domain>: /<id>.png, /v/<id>, /t/<id>');
t($l['bbcode'] === '[img]' . $l['direct'] . '[/img]' && $l['bbthumb'] === '[url=' . $l['viewer'] . '][img]' . $l['thumb'] . '[/img][/url]' && str_contains($l['html'], '<img src="' . $l['direct'] . '"') && str_starts_with($l['md'], '[![Bild ' . $id . ']('), 'BBCode, BBCode mit Vorschau, HTML, Markdown');
t(preg_match('#^https://gn\.example\.test/upload\.php\?del=' . $id . '&t=[0-9A-Za-z]{32}$#', $l['delete']) === 1 && $r['del_hash'] === hash('sha256', $res['token']), 'Lösch-Link einmalig, nur Prüfsumme gespeichert');
$v = (string)file_get_contents(upl_path('v', $id));
t(!preg_match('/<script|\son\w+=|javascript:/i', $v) && str_contains($v, '/assets/up.css') && str_contains($v, 'https://gn.example.test/upload.php?melden=' . $id) && str_contains($v, 'datenschutz.php#verantwortlicher'), 'Ansichtsseite: ohne Skript, mit Melden-, Kontakt- und Datenschutz-Link');
t(!str_contains($v, 'Mein Bild') && !str_contains($v, 'Ann Test'), 'Ansichtsseite ohne Dateiname und ohne Konto (nur mit Link sichtbar)');
t(is_file(UPL_DIR . '/pub/assets/up.css') && str_contains((string)file_get_contents(UPL_DIR . '/pub/assets/451.html'), 'https://gn.example.test/datenschutz.php'), 'statische Teile (Stil, Fehlerseiten mit Link zur Webseite) angelegt');
$res2 = upl_store($u('ann'), gif_anim(), 'anim.gif', 'never', '203.0.113.7');
t($res2['row']['frames'] === 2 && $res2['row']['expires'] === 0 && is_file(upl_path('f', $res2['row']['id'], 'gif')), 'animierte GIF gespeichert, läuft nie ab');
t(upl_store($u('ann'), $ex, 'foto.jpg', 'quatsch', '203.0.113.7')['row']['expires'] - time() > 29 * 86400, 'unbekannte Ablauf-Angabe → 30 Tage');
t(throws(fn() => upl_store($u('ann'), $PDF, 'a.pdf', '1d', '203.0.113.7'), '/PDF/'), 'PDF aus (Standard)');
set_setting('upl_pdf', '1');
$rp = upl_store($u('ann'), $PDF, 'a.pdf', '1d', '203.0.113.7');
t($rp['row']['ext'] === 'pdf' && $rp['row']['thumb_ext'] === '' && str_contains($rp['links']['bbcode'], '[url=') && str_contains((string)file_get_contents(upl_path('v', $rp['row']['id'])), 'download'), 'PDF mit Einstellung: gespeichert, Ansicht mit Download, BBCode als Link');
set_setting('upl_pdf', '0');
t(throws(fn() => upl_store($u('ann'), '<svg/>', 'x.svg', '1d', '203.0.113.7'), '/SVG/', 415) && (int)$db->query("SELECT COUNT(*) FROM upload_files WHERE user_id = " . $U['ann'])->fetchColumn() === 4, 'abgelehnte Datei hinterlässt keine Zeile');

// ---------- Grenzen: Größe, Kontingent je Rolle, Tagesgrenze, Bremse ----------
rl_reset();
set_setting('upl_max_mb', '1');
t(throws(fn() => upl_store($u('ben'), str_repeat('A', 1048577), 'gross.png', '1d', '198.51.100.1'), '/zu groß/', 413), 'zu große Datei (über Einstellung) abgelehnt (413)');
set_setting('upl_max_mb', '10');
set_setting('upl_quota_mb', '0');
t(throws(fn() => upl_store($u('ben'), gd_png(), 'a.png', '1d', '198.51.100.1'), '/Speicher voll/', 413), 'Kontingent 0 MB → Speicher voll');
set_setting('upl_quota_roles', json_encode([(string)$rPlain => 1]));
t(upl_quota($U['ben']) === 1048576, 'Kontingent je Rolle (1 MB) gilt');
$big = gd_png(420, 420, true);
t(strlen($big) > 500000, 'Testbild mit Rauschen > 500 KB');
upl_store($u('ben'), $big, 'gross1.png', '1d', '198.51.100.1');
t(throws(fn() => upl_store($u('ben'), $big, 'gross2.png', '1d', '198.51.100.1'), '/Speicher voll/'), 'zweites großes Bild sprengt 1 MB → abgelehnt');
$rSup = $mkrole([], 'supporter');
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$U['ben'], $rSup]);
t(upl_quota($U['ben']) === UPL_QUOTA_SUPPORTER_MB * 1048576, 'Supporter-Rolle: größeres Kontingent (Standard 2 GB, größter Wert zählt)');
t(upl_store($u('ben'), $big, 'gross2.png', '1d', '198.51.100.1')['row']['status'] === 'active', 'mit Supporter-Rolle passt es wieder');
set_setting('upl_quota_roles', '{}'); set_setting('upl_quota_mb', '500');
set_setting('upl_day_limit', '2');
upl_store($u('cat'), gd_png(), '1.png', '1d', '198.51.100.2'); upl_store($u('cat'), gd_png(), '2.png', '1d', '198.51.100.2');
t(throws(fn() => upl_store($u('cat'), gd_png(), '3.png', '1d', '198.51.100.2'), '/Tagesgrenze/', 429), 'Tagesgrenze je Konto (429)');
set_setting('upl_day_limit', '100');
rl_reset();
$hit = false; for ($i = 0; $i < 22 && !$hit; $i++) $hit = throws(fn() => upl_store($u('dan'), 'kein Bild', 'x.png', '1d', '198.51.100.3'), '/Zu viele/', 429);
t($hit && $i <= 21, 'Bremse je Konto: höchstens 20 Versuche je Minute');
rl_reset();

// ---------- Sperren: Not-Aus, Wartung, Pause, nicht eingerichtet, Ausschluss, Gast ----------
set_setting('discord_nsfw_off', '1');
t(throws(fn() => upl_store($u('eve'), gd_png(), 'a.png', '1d', '198.51.100.4'), '/Not-Aus/', 403) && is_file(upl_path('f', $id, 'png')), 'Not-Aus sperrt neue Uploads – vorhandene Dateien bleiben');
set_setting('discord_nsfw_off', '');
set_setting('maintenance', '1');
t(throws(fn() => upl_store($u('eve'), gd_png(), 'a.png', '1d', '198.51.100.4'), '/Wartung/', 403), 'Wartung sperrt Uploads');
set_setting('maintenance', '0');
set_setting('upl_paused', '1');
t(throws(fn() => upl_store($u('eve'), gd_png(), 'a.png', '1d', '198.51.100.4'), '/pausiert/', 403), 'Pause sperrt Uploads');
set_setting('upl_paused', '0');
rename(UPL_DIR . '/upload.conf', UPL_DIR . '/upload.conf.x'); upl_conf(true);
t(!upl_configured() && throws(fn() => upl_store($u('eve'), gd_png(), 'a.png', '1d', '198.51.100.4'), '/nicht eingerichtet/'), 'ohne upload.conf (Subdomain nicht eingerichtet) keine Uploads');
rename(UPL_DIR . '/upload.conf.x', UPL_DIR . '/upload.conf'); upl_conf(true);
t(upl_block_reason(null) !== '' && upl_block_reason($u('eve')) === '', 'Gast darf nicht, angemeldet darf');

// ---------- Löschen: eigenes, fremdes, Lösch-Link ----------
rl_reset();
$e1 = upl_store($u('eve'), gd_png(), 'e1.png', '30d', '198.51.100.4');
$eid = $e1['row']['id'];
t(throws(fn() => upl_delete_own($u('fay'), $eid), '/nicht gefunden/', 404) && upl_row($eid)['status'] === 'active', 'fremdes Konto kann nicht löschen');
t(throws(fn() => upl_delete_token($eid, str_repeat('A', 32), '198.51.100.5'), '/ungültig/', 404) && upl_row($eid)['status'] === 'active', 'falscher Lösch-Schlüssel → nichts gelöscht');
t(throws(fn() => upl_delete_token($eid, 'kurz', '198.51.100.5'), '/ungültig/'), 'kaputter Lösch-Schlüssel abgelehnt');
upl_delete_token($eid, $e1['token'], '198.51.100.5');
t(upl_row($eid)['status'] === 'deleted' && !is_file(upl_path('f', $eid, 'png')) && !is_file(upl_path('v', $eid)) && is_file(upl_path('g', $eid)) && upl_row($eid)['del_hash'] === '', 'Lösch-Link: Dateien weg, 410-Marke gesetzt, Schlüssel verbraucht');
t(throws(fn() => upl_delete_token($eid, $e1['token'], '198.51.100.5'), '/schon gelöscht/'), 'Lösch-Link nur einmal');
$e2 = upl_store($u('eve'), gd_png(), 'e2.png', '30d', '198.51.100.4');
upl_delete_own($u('eve'), $e2['row']['id']);
t(upl_row($e2['row']['id'])['status'] === 'deleted' && is_file(upl_path('g', $e2['row']['id'])), '„Meine Uploads“: eigenes Löschen → 410');

// ---------- Melden (ohne Anmeldung) + Moderation ----------
rl_reset();
$m1 = upl_store($u('fay'), gd_png(64, 64), 'm1.png', '30d', '198.51.100.6'); $mid = $m1['row']['id'];
$now = time();
$form = fn(int $ts, array $x = []) => $x + ['reason' => 'nsfw', 'note' => 'nicht jugendfrei', 'ts' => $ts, 'sig' => upl_form_sig($mid, $ts), 'website' => ''];
$cnt = fn() => (int)$db->query("SELECT COUNT(*) FROM upload_reports WHERE file_id = '" . $mid . "'")->fetchColumn();
t(str_contains(upl_report($mid, $form($now - 10, ['website' => 'http://spam.example']), '192.0.2.1', null, $now), 'Danke') && $cnt() === 0, 'Honigtopf ausgefüllt → freundliche Antwort, nichts gespeichert');
t(str_contains(upl_report($mid, $form($now - 1), '192.0.2.1', null, $now), 'Danke') && $cnt() === 0, 'zu schnell abgeschickt (Zeitprüfung) → nichts gespeichert');
t(throws(fn() => upl_report($mid, ['sig' => 'falsch'] + $form($now - 10), '192.0.2.1', null, $now), '/abgelaufen/') && $cnt() === 0, 'falsches Siegel abgelehnt');
t(throws(fn() => upl_report($mid, $form($now - 8000), '192.0.2.1', null, $now), '/abgelaufen/'), 'zu altes Formular abgelehnt');
t(throws(fn() => upl_report($mid, $form($now - 10, ['reason' => 'egal']), '192.0.2.1', null, $now), '/Grund/'), 'unbekannter Grund abgelehnt');
upl_report($mid, $form($now - 10), '192.0.2.1', null, $now);
t($cnt() === 1 && upl_row($mid)['status'] === 'active', 'gültige Meldung (Gast) gespeichert');
t(str_contains(upl_report($mid, $form($now - 10), '192.0.2.1', null, $now), 'schon gemeldet') && $cnt() === 1, 'gleiche IP meldet nicht doppelt');
$rrow = $db->query("SELECT * FROM upload_reports WHERE file_id = '" . $mid . "'")->fetch();
t($rrow['ip_hash'] === upl_ip_hash('192.0.2.1') && !str_contains(json_encode($rrow), '192.0.2.1'), 'Melde-IP nur als HMAC');
upl_report($mid, $form($now - 10), '192.0.2.2', $u('dan'), $now);
t(upl_row($mid)['status'] === 'active', 'zwei Meldungen: noch nicht gesperrt (Schwelle 3)');
upl_report($mid, $form($now - 10, ['reason' => 'illegal']), '192.0.2.3', null, $now);
$mr = upl_row($mid);
t($mr['status'] === 'blocked' && is_file(upl_path('b', $mid)) && !is_file(upl_path('f', $mid, 'png')) && !is_file(upl_path('v', $mid)) && is_file(upl_quarantine_paths($mr)[0]), 'dritte Meldung: automatisch gesperrt → 451-Marke, Datei in Quarantäne, Ansicht weg');
t(!str_starts_with(upl_quarantine_paths($mr)[0], UPL_DIR . '/pub/'), 'Quarantäne liegt außerhalb des ausgelieferten Ordners');
$open = upl_reports_open();
t(count($open) === 1 && $open[0]['id'] === $mid && count($open[0]['reports']) === 3 && upl_open_count() === 1, 'Warteschlange: eine Datei mit drei Meldungen');
// Rechte
t(throws(fn() => admin_upl_post('upl_unblock', ['id' => $mid], $u('ann')), '/Recht/') && upl_row($mid)['status'] === 'blocked', 'ohne upload.moderate: keine Moderation');
t(throws(fn() => admin_upl_post('upl_settings', ['max_mb' => 50], $u('mod')), '/system.manage/'), 'Einstellungen nur mit System-Recht');
t(UPL_ADMIN_ACTIONS['upl_block'] === 'upload.moderate' && UPL_ADMIN_ACTIONS['upl_settings'] === 'system.manage' && UPL_ADMIN_TABS['uploads'][2] === ['upload.moderate', 'system.manage'], 'Aktionen/Bereich mit den richtigen Rechten');
admin_upl_post('upl_unblock', ['id' => 'https://up.gn.example.test/v/' . $mid], $u('mod'));
t(upl_row($mid)['status'] === 'active' && !is_file(upl_path('b', $mid)) && is_file(upl_path('f', $mid, 'png')) && is_file(upl_path('v', $mid)) && upl_open_count() === 0, 'Freigeben (per Adresse): Datei zurück, Marke weg, Ansicht neu, Meldungen erledigt');
admin_upl_post('upl_block', ['id' => $mid . '.png', 'reason' => 'Test'], $u('mod'));
t(upl_row($mid)['status'] === 'blocked' && upl_row($mid)['mod_reason'] === 'Test' && is_file(upl_path('b', $mid)), 'Moderation sperrt von Hand → 451');
admin_upl_post('upl_delete', ['id' => $mid, 'reason' => 'rechtswidrig'], $u('mod'));
t(upl_row($mid)['status'] === 'deleted' && !is_file(upl_path('b', $mid)) && is_file(upl_path('g', $mid)) && !is_file(upl_quarantine_paths($mr)[0]), 'Moderation löscht → 410, Quarantäne geleert');
t(throws(fn() => upl_report($mid, $form($now - 10), '192.0.2.9', null, $now), '/nicht \(mehr\)/', 404), 'gelöschte Datei kann nicht mehr gemeldet werden');
admin_upl_post('upl_ban', ['uid' => $U['fay'], 'reason' => 'Missbrauch'], $u('mod'));
t(throws(fn() => upl_store($u('fay'), gd_png(), 'x.png', '1d', '198.51.100.6'), '/ausgeschlossen/', 403) && count(upl_bans()) === 1, 'Konto vom Hochladen ausgeschlossen');
t(throws(fn() => admin_upl_post('upl_ban', ['uid' => $U['mod']], $u('mod')), '/eigene/'), 'eigenes Konto nicht ausschließbar');
admin_upl_post('upl_unban', ['uid' => $U['fay']], $u('mod'));
t(upl_block_reason($u('fay')) === '', 'Ausschluss aufgehoben');
admin_upl_post('upl_settings', ['paused' => '1', 'pdf' => '1', 'max_mb' => '999', 'quota_mb' => '-5', 'day_limit' => '7', 'auto_block' => '2', 'role_quota' => [$rPlain => '50', 'x' => '9', $rMod => '']], $u('sys'));
$st = upl_settings();
t($st['paused'] && $st['pdf'] && $st['max_mb'] === 100 && $st['quota_mb'] === 0 && $st['day_limit'] === 7 && $st['auto_block'] === 2 && $st['quota_roles'] === [(string)$rPlain => 50], 'Einstellungen gespeichert und begrenzt');
foreach (UPL_DEFAULTS as $k => $vv) set_setting($k, $vv);
t(upl_admin_id('https://up.gn.example.test/t/' . $id . '.webp') === $id && upl_admin_id($id) === $id && upl_admin_id('../../etc/passwd') === '', 'ID aus Adresse lesen, Unsinn abgelehnt');
$audit = json_encode($db->query("SELECT action, detail FROM audit_log WHERE action LIKE 'Upload%' ORDER BY id")->fetchAll());
foreach (['Upload hochgeladen', 'Upload gelöscht', 'Upload gemeldet', 'Upload automatisch gesperrt (451)', 'Upload freigegeben', 'Upload gesperrt (451)', 'Upload: Konto vom Hochladen ausgeschlossen', 'Upload: Ausschluss aufgehoben', 'Upload: Einstellungen geändert'] as $a)
    t(str_contains($audit, json_encode($a, JSON_UNESCAPED_UNICODE)) || str_contains($audit, $a) || str_contains($audit, trim(json_encode($a), '"')), 'Protokoll: ' . $a);

// ---------- Statistik, Datenschutz-Center, Seitenregister ----------
$sx = upl_stats();
t($sx['files'] >= 5 && $sx['bytes'] > 0 && $sx['users'] >= 3 && $sx['deleted'] >= 1, 'Statistik: Dateien, Speicher, Konten, gelöscht');
$exp = upl_export_user($U['ann']);
t(count($exp) === 4 && !str_contains(json_encode($exp), 'ip') && str_starts_with($exp[0]['file'], 'https://up.gn.example.test/'), 'Export: eigene Uploads mit Links, ohne IP');
upl_delete_user($U['ann']);
t(upl_list_user($U['ann']) === [] && is_file(upl_path('g', $id)) && !is_file(upl_path('f', $id, 'png')) && (int)$db->query('SELECT COUNT(*) FROM upload_files WHERE user_id = ' . $U['ann'])->fetchColumn() === 0, 'Kontolöschung: alle Dateien weg (410), Zeilen vom Konto gelöst');
// ---------- Ablauf und Aufräumen ----------
rl_reset();
$x1 = upl_store($u('dan'), gd_png(), 'x1.png', '1d', '198.51.100.8')['row']['id'];
$x2 = upl_store($u('dan'), gd_png(), 'x2.png', 'never', '198.51.100.8')['row']['id'];
$out = upl_cleanup(time() + 2 * 86400);
t(upl_row($x1)['status'] === 'deleted' && !is_file(upl_path('f', $x1, 'png')) && is_file(upl_path('g', $x1)) && upl_row($x2)['status'] === 'active' && str_contains($out, 'abgelaufen'), 'Aufgabe: abgelaufene Datei gelöscht (410), „nie“ bleibt');
upl_cleanup(time() + 31 * 86400);
t(upl_row($x2)['ip_hash'] === '', 'Upload-IP-Prüfsumme nach 30 Tagen geleert');
upl_cleanup(time() + 200 * 86400);
t(upl_row($x1) === null && !is_file(upl_path('g', $x1)), 'nach 90 Tagen: Eintrag + 410-Marke weg (dann 404)');
t(isset(TASKS['upload']) && str_contains(task_run('upload'), 'abgelaufen'), 'Aufgabe „upload“ im Aufgabenplaner');

t(isset(PERMISSIONS['upload.moderate'], ROLE_PERM_TITLES['upload.moderate']) && in_array('upload.moderate', role_permissions(1, true), true), 'Recht upload.moderate (mit Kurztitel), Systemrolle hat es');
t(isset(PAGE_DEFAULTS['upload.php']) && PAGE_DEFAULTS['upload.php'][4] === 'users' && in_array('upload.php', SITENAV_GROUPS['tools'][3], true) && isset(SITENAV_SHORT['upload.php']), 'Seite im Register und im Menü (Werkzeuge)');
$src = '';
foreach (['upload.php', 'inc/modules/upload.php', 'inc/admin/upload_tab.php', 'assets/js/upload.js'] as $f) $src .= file_get_contents($root . '/' . $f);
t(!preg_match('/\son(click|submit|load|change|error)\s*=/i', $src), 'keine Inline-Ereignisse (CSP)');
t(!preg_match('/18\+-Inhalte? (sind )?erlaubt|nsfw\.php/i', $src) && str_contains($src, 'jugendfrei'), 'nur jugendfrei (Hinweis), keine Verbindung zum 18+-Bereich');

// ---------- HTTP (eingebauter PHP-Server, gleiche Datenbank) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("UPL_DIR", ' . var_export(UPL_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($u, 13))); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["upload.php", "admin.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-d', 'upload_max_filesize=20M', '-d', 'post_max_size=25M', '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = true): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; if ($csrf) $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) && array_filter($post, fn($v) => $v instanceof CURLFile) ? $post : http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
file_put_contents($tmp . '/a.png', gd_png(50, 40)); file_put_contents($tmp . '/evil.png', '<html><script>alert(1)</script></html>');
$file = fn(string $f) => new CURLFile($tmp . '/' . $f, 'image/png', $f);
$total = fn() => (int)site_db()->query('SELECT COUNT(*) FROM upload_files')->fetchColumn();
try {
    rl_reset();
    $r = req('/upload.php');
    t($r['code'] === 200 && str_contains($r['body'], 'Anmelden zum Hochladen') && !str_contains($r['body'], 'id="up-form"'), 'Gast: Hinweis zum Anmelden, kein Formular');
    $before = $total();
    $r = req('/upload.php', '', ['action' => 'upload', 'ajax' => '1', 'terms' => '1', 'expiry' => '1d', 'file' => $file('a.png')], array_merge($same, ['Accept: application/json']));
    t($r['code'] === 401 && $total() === $before, 'Gast kann nicht hochladen (401)');
    $jc = $login('cat');
    $r = req('/upload.php', $jc);
    t($r['code'] === 200 && str_contains($r['body'], 'id="up-form"') && str_contains($r['body'], 'class="up-grid nx-masonry"') && preg_match_all('/class="up-card sz-(s|m|l|xl)/', $r['body']) >= 3, 'angemeldet: Formular im 4er-Raster mit sz-Karten');
    t(str_contains($r['body'], 'assets/js/upload.js') && !preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', (string)file_get_contents($root . '/upload.php')) && str_contains($r['body'], 'jugendfreie'), 'upload.php: Skript nur als Datei (keine eigenen Inline-Skripte), Hinweis „jugendfrei“');
    $r = req('/upload.php', $jc, ['action' => 'upload', 'ajax' => '1', 'terms' => '1', 'expiry' => '1d', 'file' => $file('a.png')], array_merge($same, ['Accept: application/json']), false);
    t($r['code'] === 403 && $total() === $before, 'ohne CSRF-Token: 403, nichts gespeichert');
    $r = req('/upload.php', $jc, ['action' => 'upload', 'ajax' => '1', 'terms' => '1', 'expiry' => '1d', 'file' => $file('a.png')], ['Origin: https://boese.example', 'Accept: application/json']);
    t($r['code'] === 403 && $total() === $before, 'fremde Herkunft: 403');
    $r = req('/upload.php', $jc, ['action' => 'upload', 'ajax' => '1', 'expiry' => '1d', 'file' => $file('a.png')], array_merge($same, ['Accept: application/json']));
    t($r['code'] === 400 && str_contains($r['body'], 'jugendfreie') && $total() === $before, 'ohne Bestätigung der Regeln: abgelehnt');
    $r = req('/upload.php', $jc, ['action' => 'upload', 'ajax' => '1', 'terms' => '1', 'expiry' => '7d', 'file' => $file('a.png')], array_merge($same, ['Accept: application/json']));
    $j = json_decode($r['body'], true);
    t($r['code'] === 200 && ($j['ok'] ?? false) && upl_valid_id($j['id']) && str_starts_with($j['links']['direct'], 'https://up.gn.example.test/') && isset($j['links']['delete']) && str_contains($r['head'], 'application/json'), 'Upload über die Seite (JSON): Adressen + Lösch-Link');
    $r = req('/upload.php', $jc, ['action' => 'upload', 'ajax' => '1', 'terms' => '1', 'expiry' => '7d', 'file' => $file('evil.png')], array_merge($same, ['Accept: application/json']));
    t($r['code'] === 415 && str_contains($r['body'], 'HTML'), 'HTML als .png über die Seite: 415');
    $r = req('/upload.php', $jc, ['action' => 'upload', 'terms' => '1', 'expiry' => '1d', 'files[0]' => $file('a.png'), 'files[1]' => $file('evil.png')], $same);
    t($r['code'] === 302, 'ohne Skript: mehrere Dateien per Formular, danach Weiterleitung');
    $r = req('/upload.php', $jc);
    t(str_contains($r['body'], 'Lösch-Link – wird nur jetzt angezeigt') && str_contains($r['body'], 'up-res-err'), 'Ergebnis ohne Skript: Links und Fehlerkarte');
    t(str_contains($r['body'], 'Meine Uploads (' . count(upl_list_user($U['cat'])) . ')') && count(upl_list_user($U['cat'])) >= 2, '„Meine Uploads“ zählt die eigenen Dateien');
    $r = req('/upload.php', $jc);
    t(!str_contains($r['body'], 'Lösch-Link – wird nur jetzt angezeigt'), 'Lösch-Link wird nur einmal angezeigt');
    // Melden ohne Anmeldung
    $r = req('/upload.php?melden=' . $j['id']);
    preg_match('/name="ts" value="(\d+)"/', $r['body'], $mts); preg_match('/name="sig" value="([0-9a-f]+)"/', $r['body'], $msig);
    t($r['code'] === 200 && str_contains($r['body'], 'name="website"') && $mts && $msig, 'Meldeformular für Gäste mit Honigtopf und Zeit-Siegel');
    t(req('/upload.php?melden=AAAAAAAAAAAA')['code'] === 404, 'unbekannte Datei melden → 404');
    $rf = ['action' => 'report', 'id' => $j['id'], 'reason' => 'spam', 'note' => 'Test', 'ts' => (int)($mts[1] ?? 0) - 10, 'sig' => upl_form_sig($j['id'], (int)($mts[1] ?? 0) - 10), 'website' => ''];
    $r = req('/upload.php', '', $rf, ['Origin: https://boese.example']);
    t($r['code'] === 403, 'Melden von fremder Seite: 403');
    $r = req('/upload.php', '', $rf, $same);
    t($r['code'] === 200 && str_contains($r['body'], 'Meldung gesendet') && (int)site_db()->query("SELECT COUNT(*) FROM upload_reports WHERE file_id = '" . $j['id'] . "'")->fetchColumn() === 1, 'Melden ohne Anmeldung (gleiche Herkunft) gespeichert');
    // Lösch-Link über die Seite
    $tok = (string)substr(strrchr($j['links']['delete'], '='), 1);
    $r = req('/upload.php?del=' . $j['id'] . '&t=' . $tok);
    t($r['code'] === 200 && str_contains($r['body'], 'Endgültig löschen') && str_contains($r['body'], 'data-confirm'), 'Lösch-Link: Bestätigungsseite');
    $r = req('/upload.php', '', ['action' => 'deltoken', 'id' => $j['id'], 't' => $tok], $same);
    t($r['code'] === 200 && str_contains($r['body'], 'Gelöscht') && upl_row($j['id'])['status'] === 'deleted', 'Lösch-Link über die Seite: gelöscht');
    // Admin-Bereich
    $jm = $login('mod');
    $r = req('/admin.php?tab=uploads', $jm);
    t($r['code'] === 200 && str_contains($r['body'], 'Gemeldete Dateien') && str_contains($r['body'], 'Vom Hochladen ausgeschlossen') && !str_contains($r['body'], 'name="max_mb"'), 'Admin → Upload mit upload.moderate (Warteschlange, ohne Einstellungen)');
    $js = $login('sys');
    $r = req('/admin.php?tab=uploads', $js);
    t($r['code'] === 200 && str_contains($r['body'], 'name="max_mb"') && !str_contains($r['body'], 'Gemeldete Dateien'), 'Admin → Upload mit System-Recht: Einstellungen, keine Warteschlange');
    $r = req('/admin.php', $jc, ['tab' => 'uploads', 'action' => 'upl_block', 'id' => $id], $same);
    t($r['code'] === 403, 'Moderation ohne Recht über admin.php → 403');
} finally {
    proc_terminate($proc);
    foreach (UPL_DEFAULTS as $k => $vv) set_setting($k, $vv);
    rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
