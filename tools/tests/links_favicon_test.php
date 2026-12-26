<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔗 GhostLinks – Symbol der Ziel-Webseite (inc/modules/gl_favicon.php): nur Startadresse, SSRF und Weiterleitungen, Bildprüfung und
 * Neukodierung (ICO/PNG, nie SVG), kein Abruf bei Altersprüfung/Passwort/Begrenzung, Zwischenspeicher, Drosselung, Ausliefern. Nur Attrappen.
 *   php tools/tests/links_favicon_test.php          (SQLite)
 *   php tools/ci/my.php tools/tests/links_favicon_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnfav-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.90';
putenv('GN_LINKS_SITE=https://site-test.de');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/gl_favicon.php';
require_once $root . '/inc/core/tasks.php';
ob_start();
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$db = site_db();
$mem = (int)$db->query("SELECT id FROM roles WHERE name = 'Mitglied'")->fetchColumn();
auth_create('besitzerin', 'Test-Passwort-123!', 1, 'Besitzerin');
$uid = auth_create('anna', 'Test-Passwort-123!', $mem, 'Anna');
$db->exec("UPDATE users SET created_at = '2020-01-01 00:00:00'");
$db->prepare('INSERT INTO user_permissions (user_id, permission, granted_by, note, created, expires) VALUES (?, ?, NULL, ?, ?, NULL)')->execute([$uid, 'ghostlinks.create', '', time()]);
set_setting('ghostlinks_day', '1000');
$make = function (string $target, array $more = []) use ($uid): array { $r = gl_create(user_load($uid), ['target' => $target] + $more); return gl_find($r['code']); };
$reset = function (): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) unlink($f); foreach (glob(gl_fav_dir() . '/*') ?: [] as $f) unlink($f); };

// ---------- Bilder ----------
$png = function (int $w, int $h): string { $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 30)); ob_start(); imagepng($im); return (string)ob_get_clean(); };
$ico = function (string $entry, int $w, int $bpp = 32): string { return "\0\0\1\0" . pack('v', 1) . pack('CCCCvvVV', $w, $w, 0, 0, 1, $bpp, strlen($entry), 22) . $entry; };
$dib = pack('VVVvvVVVVVV', 40, 2, 4, 1, 32, 0, 0, 0, 0, 0, 0) . str_repeat("\x00\x00\xff\xff", 4) . str_repeat("\0", 8);
$pal = pack('VVVvvVVVVVV', 40, 8, 16, 1, 1, 0, 0, 0, 0, 0, 0) . "\0\0\0\0\0\xff\0\0" . str_repeat("\xff\0\0\0", 8) . str_repeat("\0\0\0\0", 8);
$size = fn(?string $p) => $p === null ? null : array_slice(getimagesizefromstring($p), 0, 3);
t($size(gl_fav_convert($png(200, 100))) === [64, 32, IMAGETYPE_PNG], 'PNG: verkleinert auf höchstens 64, als PNG neu kodiert');
t($size(gl_fav_convert($png(16, 16))) === [16, 16, IMAGETYPE_PNG] && gl_fav_convert($png(16, 16) . '<script>') !== null && !str_contains((string)gl_fav_convert($png(16, 16) . '<script>'), '<script>'), 'kleines Bild bleibt klein, Anhängsel fallen weg');
$p = gl_fav_convert($ico($dib, 2)); $im = $p ? imagecreatefromstring($p) : null;
t($im && imagesx($im) === 2 && (imagecolorat($im, 0, 0) & 0xffffff) === 0xff0000, 'ICO mit 32-Bit-Bitmap');
t($size(gl_fav_convert($ico($pal, 8, 1))) === [8, 8, IMAGETYPE_PNG], 'ICO mit Farbtabelle (1 Bit) und Maske');
t($size(gl_fav_convert($ico($png(48, 48), 48))) === [48, 48, IMAGETYPE_PNG], 'ICO mit PNG-Eintrag');
foreach (['SVG' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'HTML' => '<!doctype html>', 'leer' => '', 'kaputtes PNG' => "\x89PNG\r\n\x1a\nxxxx", 'abgeschnittenes ICO' => substr($ico($dib, 2), 0, 40),
    'ICO mit falschem Versatz' => "\0\0\1\0" . pack('v', 1) . pack('CCCCvvVV', 2, 2, 0, 0, 1, 32, 100, 99999), 'ICO mit 60000 Einträgen' => "\0\0\1\0" . pack('v', 60000) . str_repeat("\0", 40),
    'BMP' => 'BM' . str_repeat("\0", 60), 'riesiges PNG' => $png(1100, 10), 'zu groß' => $png(4, 4) . str_repeat('x', GL_FAV_IMG_MAX)] as $name => $bytes)
    t(@gl_fav_convert($bytes) === null, 'abgelehnt: ' . $name);
mt_srand(7); $bad = 0;
for ($i = 0; $i < 400; $i++) { $b = $ico($i % 2 ? $dib : $pal, 2); for ($k = 0; $k < 6; $k++) $b[mt_rand(6, strlen($b) - 1)] = chr(mt_rand(0, 255)); try { gl_fav_convert($b); } catch (Throwable $e) { $bad++; } }
t($bad === 0, 'verfälschte ICO-Dateien: nie ein Fehler nach außen');

// ---------- Abruf ----------
$calls = []; $pages = [];
$GLOBALS['__net_resolve'] = fn(string $h): array => str_starts_with($h, 'intern') ? ['10.0.0.7'] : ['93.184.216.34'];
$GLOBALS['__net_http'] = function (string $m, string $url) use (&$calls, &$pages): array { $calls[] = $url; return ($pages[$url] ?? []) + ['code' => 404, 'headers' => [], 'body' => '']; };
$ok = fn(string $body, string $type = 'image/png') => ['code' => 200, 'headers' => ['content-type' => $type], 'body' => $body];
$to = fn(string $loc) => ['code' => 302, 'headers' => ['location' => $loc], 'body' => ''];

$pages = ['https://eins.de/favicon.ico' => $ok($png(32, 32))];
$a = $make('https://eins.de/geheim/pfad?token=abc');
t(gl_fav_update($a) && $calls === ['https://eins.de/favicon.ico'], 'nur /favicon.ico des Hosts – nie Pfad oder Parameter des Links');
[$type, $body] = gl_fav_response($a['code']);
t($type === 'image/png' && $size($body) === [32, 32, IMAGETYPE_PNG] && count($calls) === 1, 'ausgeliefert aus dem Zwischenspeicher, ohne Abruf');
t(!gl_fav_update($make('https://eins.de/anderes')) && count($calls) === 1, 'gleicher Host: kein zweiter Abruf');
t(gl_fav_update($a, time() + 31 * 86400) && count($calls) === 2, 'nach 30 Tagen neu');
$names = array_map('basename', glob(gl_fav_dir() . '/*.png') ?: []);
t($names === [hash('sha256', 'eins.de') . '.png'], 'gespeichert je Host, ohne Konto- oder Link-Bezug');

$calls = []; $pages = ['https://zwei.de/' => $ok('<html><head><link rel="stylesheet" href="x.css"><link rel="icon" type="image/svg+xml" href="/a.svg"><link href="//cdn.zwei.de/i.png" rel="shortcut icon"></head>', 'text/html; charset=utf-8'),
    'https://cdn.zwei.de/i.png' => $ok($png(16, 16))];
$b = $make('https://zwei.de/x'); gl_fav_update($b);
t($calls === ['https://zwei.de/favicon.ico', 'https://zwei.de/', 'https://cdn.zwei.de/i.png'] && gl_fav_response($b['code'])[0] === 'image/png', 'sonst Startseite und deren Symbol-Angabe, SVG übergangen');

foreach (['http://127.0.0.1/x', 'https://intern.beispiel.de/x', 'http://169.254.169.254/latest', 'ftp://drei.de/x', 'https://drei.de:8443/x', 'file:///etc/passwd', 'https://localhost/x'] as $i => $loc) {
    $reset(); $calls = []; $host = "r$i.de"; $pages = ["https://$host/favicon.ico" => $to($loc), "https://$host/" => $to($loc), $loc => $ok($png(16, 16))];
    $l = $make("https://$host/x"); gl_fav_update($l);
    t(!in_array($loc, $calls, true) && gl_fav_response($l['code'])[0] === 'image/svg+xml', 'Weiterleitung nach innen/außer der Reihe nicht verfolgt: ' . $loc);
}
$reset(); $calls = []; $pages = ['https://vier.de/favicon.ico' => $to('https://bilder.vier.de/f.ico'), 'https://bilder.vier.de/f.ico' => $ok($ico($dib, 2))];
$l = $make('https://vier.de/'); gl_fav_update($l);
t(count($calls) === 2 && gl_fav_response($l['code'])[0] === 'image/png', 'öffentliche Weiterleitung geht');
$reset(); $calls = []; $pages = ['https://fuenf.de/' => $ok('<link rel="icon" href="http://10.0.0.1/i.png"><link rel="icon" href="data:image/png;base64,AAAA">', 'text/html'), 'http://10.0.0.1/i.png' => $ok($png(16, 16))];
gl_fav_update($make('https://fuenf.de/'));
t($calls === ['https://fuenf.de/favicon.ico', 'https://fuenf.de/'], 'Symbol-Angabe auf interne Adresse: kein Abruf');
$reset(); $calls = []; $pages = [];
$l = $make('https://intern.sechs.de/'); gl_fav_update($l);
t($calls === [], 'Host löst auf interne Adresse auf: gar kein Abruf');
$reset(); $calls = []; $pages = ['https://svg.de/favicon.ico' => $ok('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>', 'image/svg+xml'), 'https://svg.de/' => $ok('<html>', 'text/html')];
$l = $make('https://svg.de/'); gl_fav_update($l);
[$type, $body] = gl_fav_response($l['code']);
t($type === 'image/svg+xml' && $body === GL_FAV_NEUTRAL && !glob(gl_fav_dir() . '/*.png'), 'fremdes SVG: nie gespeichert oder ausgeliefert, neutrales Zeichen');
t(!gl_fav_update($l) && count($calls) === 2, 'Fehlschlag gemerkt');
t(gl_fav_update($l, time() + 86401) && count($calls) === 4, '… einen Tag lang');

// ---------- kein Abruf, keine Anzeige ----------
$reset(); $calls = []; $pages = ['https://still.de/favicon.ico' => $ok($png(16, 16))];
file_put_contents(gl_fav_dir() . '/' . hash('sha256', 'still.de') . '.png', $png(16, 16));   // Symbol läge vor (anderer Link)
$pw = $make('https://still.de/a', ['password' => 'geheim-123']); $lim = $make('https://still.de/b', ['max_hits' => '3']);
$ad = $make('https://still.de/c'); $db->exec('UPDATE gl_links SET adult = 1 WHERE id = ' . (int)$ad['id']); $ad = gl_find($ad['code']);
$off = $make('https://still.de/d'); $db->exec('UPDATE gl_links SET blocked = 1 WHERE id = ' . (int)$off['id']);
$rep = $make('https://still.de/e'); gl_report($rep['code'], 'phishing', '', '203.0.113.5');
$db->prepare('INSERT INTO gl_links (code, user_id, target, active, approved) VALUES (?, ?, ?, 1, 1)')->execute(['nackte-ip', $uid, 'https://93.184.216.34/x']);
$db->prepare('INSERT INTO gl_links (code, user_id, target, active, approved) VALUES (?, ?, ?, 1, 1)')->execute(['puny', $uid, 'https://xn--bcher-kva.de/']);
$db->prepare('INSERT INTO gl_links (code, user_id, target, active, approved) VALUES (?, ?, ?, 1, 1)')->execute(['port', $uid, 'https://still.de:8443/']);
foreach (['Passwort' => $pw['code'], 'begrenzt' => $lim['code'], 'Altersprüfung' => $ad['code'], 'gesperrt' => $off['code'], 'nackte IP' => 'nackte-ip', 'Punycode' => 'puny', 'Port' => 'port', 'unbekannt' => 'gibtsnicht'] as $name => $c)
    t(gl_fav_target(gl_find($c)) === null && !gl_fav_update(gl_find($c)) && gl_fav_response($c)[1] === GL_FAV_NEUTRAL, 'kein Abruf, keine Anzeige: ' . $name);
t($calls === [], 'dabei nie ein Abruf');
t(gl_fav_response($rep['code'])[0] === 'image/png', 'offene Meldung: am Symbol nicht erkennbar (für niemanden, der den Link sieht)');
$db->exec('UPDATE gl_links SET blocked = 1 WHERE id = ' . (int)$rep['id']);
t(gl_fav_response($rep['code'])[1] === GL_FAV_NEUTRAL, '… erst das Sperren entfernt es');
$db->exec("UPDATE users SET created_at = '" . date('Y-m-d H:i:s') . "' WHERE id = " . $uid);
$new = $make('https://neu-konto.de/');
t(!gl_fav_update($new) && $calls === [], 'neues Konto, nicht freigegebenes Ziel: kein Symbol');
$db->exec("UPDATE users SET created_at = '2020-01-01 00:00:00' WHERE id = " . $uid);
set_setting('ghostlinks_blocklist', 'gesperrt-host.de');
$pages = ['https://acht.de/favicon.ico' => $to('https://gesperrt-host.de/f.png'), 'https://gesperrt-host.de/f.png' => $ok($png(16, 16))];
$reset(); $calls = []; gl_fav_update($make('https://acht.de/'));
t(!in_array('https://gesperrt-host.de/f.png', $calls, true), 'Sperrliste gilt auch für Weiterleitungen');
set_setting('ghostlinks_blocklist', '');

// ---------- Drosselung, Takt, Abschalten, Begrenzung ----------
$reset(); $calls = []; $pages = [];
for ($i = 0; $i < 15; $i++) $make("https://takt$i.de/");
$db->exec('UPDATE gl_links SET approved = 1');
$done = gl_fav_task();
t($done >= 1 && $done <= GL_FAV_USER_MIN, 'Takt: je Konto und Minute gebremst (' . $done . ')');
$reset(); $calls = [];
$q = 0; for ($i = 0; $i < GL_FAV_USER_DAY + 5; $i++) if (gl_fav_quota($uid, time())) $q++;
t($q === GL_FAV_USER_DAY && gl_fav_quota($uid, time() + 86400), 'Tagesgrenze je Konto');
$reset(); $calls = [];
t(str_contains(task_run('glfavicon'), 'Symbol') || task_run('glfavicon') === 'Nichts zu tun.', 'Aufgabe „glfavicon“ läuft');
set_setting('ghostlinks_favicon', '0'); $reset(); $calls = [];
t(gl_fav_task() === 0 && !gl_fav_update($a) && gl_fav_response($a['code'])[1] === GL_FAV_NEUTRAL && $calls === [], 'abgeschaltet: nichts holen, nichts zeigen');
set_setting('ghostlinks_favicon', '1');
for ($i = 0; $i < 6; $i++) { $f = gl_fav_file("t$i.de"); file_put_contents($f, 'x'); touch($f, time() - $i * 100); }
file_put_contents(gl_fav_file('alt.de'), 'x'); touch(gl_fav_file('alt.de'), time() - GL_FAV_OK - 10);
gl_fav_trim(null, 3);
t(count(glob(gl_fav_dir() . '/*.png') ?: []) === 3 && is_file(gl_fav_file('t0.de')) && !is_file(gl_fav_file('alt.de')), 'aufgeräumt und begrenzt, Neuestes bleibt');

// ---------- Zeitbudget je Lauf: keine neue Namensauflösung mehr, wenn die Zeit um ist ----------
$reset(); $calls = []; $pages = []; $lookups = 0;
$keep = $GLOBALS['__net_resolve'];
$GLOBALS['__net_resolve'] = function (string $h) use (&$lookups): array { $lookups++; usleep(800000); return ['93.184.216.34']; };
$t0 = microtime(true); gl_fav_task(null, 1.5); $took = microtime(true) - $t0;
t($lookups === 1 && $took < 3.0, 'Zeitbudget: nach ' . $lookups . ' Namensauflösung(en), ' . round($took, 1) . ' s');
$GLOBALS['__net_resolve'] = $keep;
t(GL_FAV_BUDGET === 20.0, 'Gesamtbudget je Lauf 20 s');

// ---------- Fristen auch bei abgeschaltetem Abruf ----------
set_setting('ghostlinks_favicon', '0');
file_put_contents(gl_fav_file('uralt.de'), 'x'); touch(gl_fav_file('uralt.de'), time() - GL_FAV_OK - 10);
file_put_contents(gl_fav_dir() . '/quota.json', '{}'); touch(gl_fav_dir() . '/quota.json', time() - 90000);
gl_fav_task();
t(!is_file(gl_fav_file('uralt.de')) && !is_file(gl_fav_dir() . '/quota.json'), 'abgeschaltet: Abgelaufenes wird trotzdem gelöscht');
set_setting('ghostlinks_favicon', '1');

// ---------- Aufruf eines Kurzlinks holt nie etwas ----------
$src = (string)file_get_contents($root . '/l.php');
t(!str_contains($src, 'gl_fav_update') && !str_contains($src, 'gl_fav_fetch') && !str_contains($src, 'gl_fav_later'), 'l.php: kein Abruf beim Aufruf');

echo "\n" . ($n - $fails) . " ok, $fails Fehler (" . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
exec('rm -rf ' . escapeshellarg($tmp));
ob_end_flush();
exit($fails ? 1 : 0);
