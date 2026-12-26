<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien-Quelle „Storagebox“: Rechte (jede Aktion einzeln), Tor während des Abrufs, Zugang (getrennt, nur lesen, ans Konto gebunden),
 * Einlesen über einen lokalen sftp-server (ohne Netz), Sperrbegriffe, Pfade, Verknüpfungen, unvollständiger Lauf, Zugang während des Laufs
 * entfernt, Vorschauen (EXIF weg, Bild-Bombe, kaputte Dateien), Range, Zwischenspeicher, Melden/Ausblenden, 50 000 Einträge.
 *   php tools/tests/medien_box_test.php   ·   php tools/ci/my.php tools/tests/medien_box_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnbx-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/medien_box_bild.php';
require_once $root . '/inc/modules/medien_nsfw.php';
require_once $root . '/inc/modules/gwfmod.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp . '/data'); ob_start();   // Ausgabe erst am Ende: die Sitzung wird zwischendurch neu geöffnet
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = $d . '/' . $f; is_dir($p) && !is_link($p) ? rmrf($p) : @unlink($p); } @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (NsfwError $e) { return $e->getMessage() ?: 'Fehler'; } }
$server = '';
foreach (['/usr/lib/openssh/sftp-server', '/usr/libexec/openssh/sftp-server'] as $s) if (is_executable($s)) $server = $s;
$db = site_db();
$tag = bin2hex(random_bytes(3));
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 32 && in_array('medien_box', db_tables($db), true) && in_array('medien_box_hidden', db_tables($db), true), 'Migration 32 (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');

// ---- Konten
$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('bxo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$mk = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]);
    return auth_create(strtolower($name) . $tag, 'Test-Passwort-123!', $r, $name);
};
$V = $mk('Ver', ['nsfw.browse', 'media.browse']);                               // Verified ohne Recht
$P = $mk('Perm', ['nsfw.browse', 'media.browse', MBX_PERM]);                    // mit Recht
$N = $mk('Unver', ['nsfw.browse', 'media.browse', MBX_PERM]);                   // Recht, aber nicht Verified
$M = $mk('Mem', ['media.browse']);                                              // Mitglied
$verify = function (int $uid) {
    $vid = 'usr_' . substr(md5('k' . $uid), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $vid, 'VR', '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$vid]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, 'VR', time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
    set_setting('nsfw_age_' . $uid, date('c'));
    set_setting('media_mode_' . $uid, 'nsfw');
};
foreach ([$oid, $V, $P] as $id) $verify($id);
foreach ([$N, $M] as $id) { set_setting('nsfw_age_' . $id, date('c')); set_setting('media_mode_' . $id, 'nsfw'); }
set_setting('discord_nsfw_off', '');
$G = fn(?array $u) => medien_gate($u);
$uO = user_load($oid); $uV = user_load($V); $uP = user_load($P); $uN = user_load($N); $uM = user_load($M);

// ---- Recht
t(isset(PERMISSIONS[MBX_PERM], PERMISSION_META[MBX_PERM]) && PERMISSION_META[MBX_PERM][0] === 'adult', 'Recht in der Kategorie 18+');
t(in_array(MBX_PERM, ROLE_ROOT_GRANT_PERMS, true) && in_array(MBX_PERM, ROLE_NSFW_PERMS, true) && roles_guest_hard_stop(MBX_PERM), 'nur RootAdmin vergibt, nie Gast, nie „Verified 18+“-Rolle');
t(!roles_can_grant($uP, MBX_PERM) && !roles_can_grant($uV, MBX_PERM) && roles_can_grant($uO, MBX_PERM), 'vergeben: nicht mit dem Recht selbst, nur Besitzerin/RootAdmin');
$st = $db->prepare('SELECT COUNT(*) FROM role_permissions WHERE permission = ?'); $st->execute([MBX_PERM]);
t((int)$st->fetchColumn() === 2, 'keine Standardrolle bekommt das Recht (nur die beiden Testrollen)');
t(mbx_has_perm($uO) && mbx_has_perm($uP) && !mbx_has_perm($uV) && !mbx_has_perm($uM) && !mbx_has_perm(null), 'Besitzerin und Rolle mit Recht; sonst niemand');
$pv = $uO; $pv['preview'] = ['role' => 'Mitglied'];
t(!mbx_has_perm($pv) && !mbx_may($pv, $G($uO)), '„Ansicht als Rolle“: nie');
t(mbx_may($uO, $G($uO)) && mbx_may($uP, $G($uP)) && !mbx_may($uV, $G($uV)) && !mbx_may($uN, $G($uN)) && !mbx_may($uM, $G($uM)) && !mbx_may(null, $G($uV)), 'Tor + Recht: Besitzerin/mit Recht ja; Verified ohne Recht, Recht ohne Verified, Mitglied, Gast nein');
set_setting('media_mode_' . $P, 'sfw');
t(!mbx_may($uP, $G($uP)), 'SFW-Modus: nein');
set_setting('media_mode_' . $P, 'nsfw');
set_setting('discord_nsfw_off', '1');
t(!mbx_may($uP, $G($uP)) && !mbx_may($uO, $G($uO)), 'Not-Aus: auch Besitzerin nicht');
set_setting('discord_nsfw_off', '');
$vid = 'usr_' . substr(md5('k' . $P), 0, 8) . '-1111-2222-3333-444444444444';
set_setting('nx_priv_' . $vid, '{"on":true}');
t(!mbx_may($uP, $G($uP)), 'Ein-Klick-Privat: nein');
set_setting('nx_priv_' . $vid, '');
t(mbx_may($uP, $G($uP)), 'wieder offen');

// ---- Zugang: eigener Sub-Account, Verschlüsselung, beide Richtungen, ans Konto gebunden
$GLOBALS['__ma_belegt'] = $tmp . '/belegt.json';
file_put_contents($tmp . '/belegt.json', json_encode(['users' => ['u111111-sub9' => 'Backup-Kopie']]));
$cfg = ['host' => 'u111111-sub2.your-storagebox.de', 'user' => 'u111111-sub2', 'password' => 'Geheim-' . $tag, 'cap_mb' => 500];
foreach ([['user' => 'u111111', 'host' => 'u111111.your-storagebox.de'], ['host' => 'evil.example'], ['password' => ''], ['cap_mb' => 5], ['cap_mb' => 999999], ['user' => 'u111111-sub9', 'host' => 'u111111-sub9.your-storagebox.de']] as $bad)
    t(err(fn() => mbx_cfg_save($bad + $cfg)) !== '', 'Zugang abgelehnt: ' . json_encode($bad));
ma_cfg_save(['host' => 'u111111-sub1.your-storagebox.de', 'user' => 'u111111-sub1', 'password' => 'x']);
t(str_contains(err(fn() => mbx_cfg_save(['host' => 'u111111-sub1.your-storagebox.de', 'user' => 'u111111-sub1'] + $cfg)), 'Mein Speicher'), 'nicht derselbe Sub-Account wie die Ablage');
mbx_cfg_save($cfg);
$other = err(fn() => ma_cfg_save(['host' => $cfg['host'], 'user' => $cfg['user'], 'password' => 'x']));
t($other !== '' && !preg_match('/Galerie|18|nsfw/i', $other), 'und umgekehrt: die Ablage nimmt den Lese-Zugang nicht an, ohne ihn zu nennen (Karte auch in SFW)');
$raw = mbx_cfg_raw();
t(!str_contains($raw, $cfg['password']) && str_contains($raw, 'gcm:') && glob(DATA_DIR . '/keys/.medien_box_key_*.php') !== [], 'Passwort verschlüsselt, eigener Schlüssel');
t(!mbx_connected() && mbx_source($uO, $G($uO)) === null, 'noch nicht getestet: Quelle erscheint nicht');
$j = json_decode($raw, true); $j['uid'] = $oid + 999; set_setting(MBX_SETTING, json_encode($j));
t(mbx_cfg() === [], 'Zugang eines anderen Kontos gilt nicht (Besitzwechsel)');
set_setting(MBX_SETTING, $raw);

if ($server === '') { echo "SKIP: kein lokaler sftp-server\n"; rmrf($tmp); echo "medien_box_test: $n Tests, $fails Fehler\n"; exit($fails ? 1 : 0); }

// ---- Box (Wegwerf-Ordner) und Schreibtest
$box = $tmp . '/box'; mkdir($box);
$GLOBALS['__ma_sftp_cwd'] = $box;
$c = mbx_cfg(); $c['known'] = '[' . $cfg['host'] . ']:23 ssh-ed25519 AAAA'; mbx_cfg_store($c);
$GLOBALS['__ma_sftp_direct'] = $server;
$r = mbx_test();
t(!$r['ok'] && str_contains($r['msg'], 'SCHREIBEN') && !mbx_connected() && glob($box . '/.gnmbx*') === [], 'Schreiben möglich: nicht aktiviert, Prüfdatei entfernt');
$GLOBALS['__ma_sftp_direct'] = $server . ' -R';
$r = mbx_test();
t($r['ok'] && mbx_connected() && setting(MBX_FLAG, '') === '1', 'nur lesen: aktiviert, Einlesen vorgemerkt');

// ---- Dateien auf der „Box“
$jpg = function (string $path, int $w = 800, int $h = 600, array $rgb = [40, 120, 200]) {
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0755, true);
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, ...$rgb)); imagejpeg($im, $path, 85); imagedestroy($im);
};
$jpg($box . '/a.jpg', 3200, 2000);
$exif = "Exif\0\0II*\0\x08\0\0\0\x00\x00\x00\x00\x00\x00GEHEIME-GPS-DATEN";
$d = file_get_contents($box . '/a.jpg');
file_put_contents($box . '/a.jpg', substr($d, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($d, 2));
$jpg($box . "/Über uns/Set [1] *x/ü bild 🦊 (2).jpg");
$jpg($box . '/q"uo/b.jpg');
foreach (['loli/x.jpg', 'ok/young/y.jpg', 'ok/l0li.jpg', 'ok/ＬＯＬＩ.jpg', 'ok/lоli.jpg', 'ok/14-jährig.jpg', 'schoolboy/z.jpg', 'ok/ロリ.jpg', 'ショタ/s.jpg'] as $f) $jpg($box . '/' . $f);
$jpg($box . '/.versteckt/h.jpg'); $jpg($box . '/$RECYCLE.BIN/r.jpg'); $jpg($box . '/System Volume Information/s.jpg'); file_put_contents($box . '/Thumbs.db', 'x'); file_put_contents($box . '/notes.txt', 'x');
$jpg($box . '/d1/d2/d3/d4/d5/d6/d7/d8/d9/tief.jpg'); $jpg($box . '/d1/d2/d3/d4/d5/d6/d7/d8/d9/d10/zutief.jpg');
$jpg($tmp . '/draussen/geheim.jpg'); symlink($tmp . '/draussen', $box . '/link'); symlink($tmp . '/draussen/geheim.jpg', $box . '/linkdatei.jpg');
file_put_contents($box . "/kaputt\xff.jpg", 'x');
$gif = imagecreatetruecolor(100, 80); ob_start(); imagegif($gif); $gifClean = ob_get_clean(); imagedestroy($gif);
$magic = "\x01"; for ($i = 0xff; $i >= 0; $i--) $magic .= chr($i);   // XMP-Endstück laut Adobe: führt jede Länge zum Ende
$pos = 13 + 3 * (2 << (ord($gifClean[10]) & 7));
file_put_contents($box . '/anim.gif', substr($gifClean, 0, $pos) . "\x21\xfe\x08KOMMENTR\x00" . "\x21\xff\x0bXMP DataXMP<x>GEHEIMER-ORT</x>" . $magic . "\x00" . substr($gifClean, $pos));
$atom = fn(string $t, string $d = '') => pack('N', strlen($d) + 8) . $t . $d;
file_put_contents($box . '/film.mp4', $atom('ftyp', "isom\0\0\2\0isomiso2avc1mp41") . $atom('moov', $atom('mvhd', str_repeat("\1", 100)) . $atom('trak', $atom('udta', 'GERAET-XY') . $atom('tkhd', 'TK')) . $atom('udta', "\0\0\0\x20\xa9xyz+52.5200+013.4050/")) . $atom('uuid', 'XMP-ORT') . $atom('mdat', str_repeat('V', 5000)));
file_put_contents($box . '/getarnt.jpg', '<html><script>alert(1)</script></html>');
$bomb = imagecreatetruecolor(10, 10); ob_start(); imagepng($bomb); $png = ob_get_clean(); imagedestroy($bomb);
file_put_contents($box . '/bombe.png', substr_replace($png, pack('NN', 20000, 20000), 16, 8));

$x = mbx_index();
t(!$x['ok'] && str_contains($x['limit'], 'Ebenen'), 'Lauf: Ebenen-Grenze gemeldet ' . json_encode($x, JSON_UNESCAPED_UNICODE));
$paths = $db->query('SELECT path FROM medien_box ORDER BY path')->fetchAll(PDO::FETCH_COLUMN);
t(in_array('a.jpg', $paths, true) && in_array('Über uns/Set [1] *x/ü bild 🦊 (2).jpg', $paths, true) && in_array('q"uo/b.jpg', $paths, true) && in_array('film.mp4', $paths, true) && in_array('anim.gif', $paths, true), 'Sonderzeichen, Umlaute, Emoji, Klammern, Anführungszeichen');
t(!array_filter($paths, fn($p) => preg_match('/loli|young|l0li|ＬＯＬＩ|lоli|jährig|schoolboy|ロリ|ショタ/u', $p)), 'Sperrbegriffe in Datei- und Ordnernamen (auch Ziffern, Vollbreite, fremde Buchstaben, japanisch)');
t(!array_filter($paths, fn($p) => str_contains($p, 'versteckt') || str_contains($p, 'RECYCLE') || str_contains($p, 'System Volume') || str_contains($p, 'Thumbs') || str_contains($p, '.txt')), 'System-, versteckte und andere Dateien nicht');
t(!array_filter($paths, fn($p) => str_contains($p, 'link') || str_contains($p, 'geheim')), 'keine Verknüpfungen (Datei und Ordner)');
t(!array_filter($paths, fn($p) => str_contains($p, 'kaputt')), 'kaputter UTF-8-Name wird übersprungen');
t(in_array('d1/d2/d3/d4/d5/d6/d7/d8/d9/tief.jpg', $paths, true) && !in_array('d1/d2/d3/d4/d5/d6/d7/d8/d9/d10/zutief.jpg', $paths, true), 'höchstens 10 Ebenen');
t(mbx_q('a"b\\c [1]') === '"a\\"b\\\\c [1]"' && (function () { try { mbx_q("a\nrm x"); return false; } catch (RuntimeException $e) { return true; } })(), 'Stapel-Zeilen: maskiert, Zeilenumbruch nie');
rmrf($box . '/d1');
$x = mbx_index();
t($x['ok'] && $x['msg'] === '', 'vollständiger Lauf');
$paths = $db->query('SELECT path FROM medien_box ORDER BY path')->fetchAll(PDO::FETCH_COLUMN);

// ---- Suche und Quelle
$S = mbx_search('', 'name', '', 1, 48);
$json = json_encode($S, JSON_UNESCAPED_SLASHES);
t(count($S['posts']) === count($paths) && !str_contains($json, 'your-storagebox') && !str_contains($json, 'u111111') && !str_contains($json, $box), 'Suche: kein Rechner, Benutzer oder Basispfad im Ergebnis');
t(count(mbx_search('BILD', 'new', '', 1, 48)['posts']) === 1 && count(mbx_search('set', 'new', '', 1, 48)['posts']) === 1 && count(mbx_search('uns -bild', 'new', '', 1, 48)['posts']) === 0, 'Suche in Datei- und Ordnernamen, Ausschluss');
t(count(mbx_search('%', 'new', '', 1, 48)['posts']) === 0 && count(mbx_search('_', 'new', '', 1, 48)['posts']) === 0, 'Platzhalter werden wörtlich gesucht');
t(count(mbx_search('', 'new', 'Über uns', 1, 48)['posts']) === 1 && in_array('Über uns', mbx_folders(), true), 'Ordner als Auswahl (mit Unterordnern)');
$p1 = mbx_search('', 'random', '', 1, 3); $p2 = mbx_search('', 'random', '', 2, 3, $p1['cursor']);
t($p1['more'] && !array_intersect(array_column($p1['posts'], 'id'), array_column($p2['posts'], 'id')), 'Zufall: Seiten passen zusammen');
foreach (['new', 'old', 'name', 'random', 'x; DROP'] as $o) t(count(mbx_search('', $o, '', 1, 48)['posts']) > 0, 'Sortierung ' . $o);

// ---- jede Aktion einzeln, jede Rolle
$idOf = function (string $path) use ($db) { $st = $db->prepare('SELECT id FROM medien_box WHERE path = ?'); $st->execute([$path]); $v = (string)$st->fetchColumn(); $st->closeCursor(); return $v; };
$A = $idOf('a.jpg'); $B = $idOf('q"uo/b.jpg'); $Vid = $idOf('film.mp4'); $Gif = $idOf('anim.gif');
$actions = ['box_report', 'box_hide', 'box_unhide', 'box_cfg', 'box_test', 'box_reindex'];
foreach ([['Gast', null], ['Mitglied', $uM], ['Verified ohne Recht', $uV], ['Recht ohne Verified', $uN], ['Vorschau', $pv]] as [$who, $u]) {
    $g = $G($u);
    foreach ($actions as $a) t(mbx_api($u, $g, $a, ['id' => $A, 'reason' => 'other']) === null, "$who: $a wie unbekannt");
    t(mbx_search_api($u, $g, []) === null && mbx_source($u, $g) === null && mbx_serve($u, $g, $A, 't')['status'] === 404 && mbx_serve($u, $g, $A, 'v')['status'] === 404, "$who: Quelle, Suche, Abruf zu");
}
foreach (['box_hide', 'box_unhide', 'box_cfg', 'box_test', 'box_reindex'] as $a) t(mbx_api($uP, $G($uP), $a, ['id' => $A]) === null, "mit Recht (nicht Besitzerin/Moderation): $a wie unbekannt");
t(mbx_source($uP, $G($uP))['name'] === 'Storagebox' && mbx_search_api($uP, $G($uP), [])['mod'] === false && mbx_search_api($uO, $G($uO), [])['mod'] === true, 'mit Recht: Quelle und Suche; Ausblenden nur Besitzerin/Moderation');
$msg = function (array $u, string $prov) use ($G): string { try { medien_nsfw_api($G($u), 'search', ['provider' => $prov]); return ''; } catch (NsfwError $e) { return $e->getMessage(); } };
t($msg($uV, MBX_ID) === $msg($uV, 'gibtsnicht') && $msg($uV, MBX_ID) !== '', 'Suche ohne Recht antwortet wie bei unbekannter Quelle');
t(str_contains(err(fn() => medien_nsfw_api($G($uO), 'saved_add', ['provider' => MBX_ID, 'q' => 'x'])), 'Unbekannt'), 'nie als gespeicherte Suche');
t(err(fn() => medien_nsfw_api($G($uO), 'fav_toggle', ['post' => json_encode(mbx_post(mbx_item($A)))])) !== '', 'keine Favoriten');

// ---- Auslieferung
$s = mbx_serve($uP, $G($uP), $A, 't');
t($s['status'] === 200 && is_file($s['file']) && getimagesize($s['file'])[0] === 480, 'Vorschau 480 px');
t(in_array('Content-Type: image/webp', $s['headers'], true) && in_array('X-Content-Type-Options: nosniff', $s['headers'], true) && in_array('Cache-Control: private, no-store', $s['headers'], true) && in_array("Content-Security-Policy: default-src 'none'; sandbox", $s['headers'], true), 'Kopfzeilen');
t(str_starts_with($s['file'], DATA_DIR . '/medien-box/cache/'), 'Zwischenspeicher im geschützten data/');
$s = mbx_serve($uP, $G($uP), $A, 'v');
t($s['status'] === 200 && getimagesize($s['file'])[0] === 2560, 'Ansicht höchstens 2560 px');
t(!str_contains(file_get_contents($s['file']), 'GEHEIME-GPS') && !str_contains(file_get_contents($s['file']), 'Exif') && !str_contains(file_get_contents(mbx_serve($uP, $G($uP), $A, 't')['file']), 'GEHEIME') && str_contains(file_get_contents($box . '/a.jpg'), 'GEHEIME-GPS'), 'keine EXIF/GPS-Daten (Original auf der Box unverändert)');
t(mbx_serve($uP, $G($uP), $idOf('bombe.png'), 't')['status'] === 404 && mbx_serve($uP, $G($uP), $idOf('bombe.png'), 'v')['status'] === 404, 'Bild-Bombe wird nicht dekodiert');
t(mbx_serve($uP, $G($uP), $idOf('getarnt.jpg'), 'v')['status'] === 404, 'Inhalt wird geprüft (HTML als .jpg)');
$s = mbx_serve($uP, $G($uP), $Gif, 'v');
t($s['status'] === 200 && in_array('Content-Type: image/gif', $s['headers'], true) && file_get_contents($s['file']) === $gifClean, 'GIF: Bild unverändert, Kommentar und XMP weg');
$s = mbx_serve($uP, $G($uP), $Vid, 'v');
t($s['status'] === 200 && $s['len'] === filesize($box . '/film.mp4') && in_array('Accept-Ranges: bytes', $s['headers'], true) && in_array('Content-Type: video/mp4', $s['headers'], true), 'Video in Originalqualität');
$vb = file_get_contents($s['file']);
t(!preg_match('/GERAET|52\.52|XMP-ORT|udta|uuid/', $vb) && str_contains($vb, 'mvhd') && str_contains($vb, str_repeat('V', 5000)) && str_contains(file_get_contents($box . '/film.mp4'), '52.52'), 'Video: Aufnahmeort, Gerät und XMP entfernt (Original unverändert)');
$s = mbx_serve($uP, $G($uP), $Vid, 'v', 'bytes=10-19');
ob_start(); $fh = fopen($s['file'], 'rb'); fseek($fh, $s['from']); echo fread($fh, $s['len']); fclose($fh); $part = ob_get_clean();
t($s['status'] === 206 && $s['len'] === 10 && $part === substr(file_get_contents($box . '/film.mp4'), 10, 10) && in_array('Content-Range: bytes 10-19/' . filesize($box . '/film.mp4'), $s['headers'], true), 'Range');
t(mbx_serve($uP, $G($uP), $Vid, 'v', 'bytes=999999-')['status'] === 416 && mbx_serve($uP, $G($uP), $Vid, 'v', 'bytes=-5')['len'] === 5, 'Range außerhalb / Ende');
t(mbx_serve($uP, $G($uP), $Vid, 't')['status'] === 404, 'Video hat keine erzeugte Vorschau');
foreach (['../../etc/passwd', str_repeat('a', 24), '', $A . "\n"] as $bad) t(mbx_serve($uP, $G($uP), $bad, 't')['status'] === 404, 'unbekannte Kennung: ' . json_encode($bad));
t(mbx_serve($uP, $G($uP), $A, 'o')['status'] === 404, 'unbekannte Fassung');
mbx_cache_wipe(); $GLOBALS['__mbx_free'] = 1000;
t(mbx_serve($uP, $G($uP), $A, 'v')['status'] === 503, 'zu wenig Platz auf dem Server: nichts holen');
unset($GLOBALS['__mbx_free']);

// ---- Teilstücke und laufende Übertragung
$big = $box . '/gross.mp4'; $bh = fopen($big, 'wb'); fwrite($bh, $atom('ftyp', 'isom') . $atom('moov', $atom('mvhd', 'x')) . pack('N', 20 * 1048576 + 8) . 'mdat'); ftruncate($bh, ftell($bh) + 20 * 1048576); fclose($bh); mbx_index();
$s = mbx_serve($uP, $G($uP), $idOf('gross.mp4'), 'v', 'bytes=0-');
t($s['status'] === 206 && $s['len'] === MBX_CHUNK && in_array('Content-Range: bytes 0-' . (MBX_CHUNK - 1) . '/' . filesize($big), $s['headers'], true), 'Video höchstens in 8-MB-Stücken – jedes geht neu durchs Tor');
$full = mbx_serve($uP, $G($uP), $idOf('gross.mp4'), 'v');
$sent = 0; $asked = 0;
ob_start(function ($b) use (&$sent) { $sent += strlen($b); usleep(60000); return ''; }, 1);
@mbx_emit($full, true, function () use (&$asked) { $asked++; return false; });
ob_end_clean();
t($asked === 1 && $sent > 0 && $sent < filesize($big), 'laufende Übertragung bricht ab, sobald das Tor zu ist');
unlink($big); mbx_index();

// ---- Tor zu während des Abrufs / danach
t(mbx_still_may($P), 'offen');
$db->prepare('UPDATE settings SET value = ? WHERE key = ?')->execute(['sfw', 'media_mode_' . $P]);   // „anderer Prozess“
t(!mbx_still_may($P), 'Tor wird nach dem Holen frisch geprüft (SFW)');
$db->prepare('UPDATE settings SET value = ? WHERE key = ?')->execute(['nsfw', 'media_mode_' . $P]);
$db->prepare("UPDATE settings SET value = '1' WHERE key = 'discord_nsfw_off'")->execute();
t(!mbx_still_may($P), 'Not-Aus während des Holens');
$db->prepare("UPDATE settings SET value = '' WHERE key = 'discord_nsfw_off'")->execute();
t(mbx_still_may($P), 'wieder offen');
set_setting('discord_nsfw_off', '1');
t(mbx_serve($uP, $G($uP), $A, 't')['status'] === 404, 'Not-Aus: kein Abruf');
mbx_run();
t(glob(DATA_DIR . '/medien-box/cache/*') === [] && (int)$db->query('SELECT COUNT(*) FROM medien_box')->fetchColumn() > 0, 'Not-Aus leert den Zwischenspeicher');
set_setting('discord_nsfw_off', '');

// ---- Zwischenspeicher-Grenze (100 MB ist das Minimum – Dateien künstlich groß)
$c = mbx_cfg(); $c['cap_mb'] = 100; mbx_cfg_store($c);
$dir = mbx_dir('cache');
foreach (['alt' => 1000, 'mittel' => 2000, 'neu' => 3000] as $k => $t0) { $f = fopen("$dir/x-$k.t", 'w'); ftruncate($f, 40 * 1048576); fclose($f); touch("$dir/x-$k.t", $t0); }
mbx_cache_trim(0);
t(!is_file("$dir/x-alt.t") && is_file("$dir/x-mittel.t") && is_file("$dir/x-neu.t"), 'Grenze: älteste zuerst gelöscht');
mbx_cache_wipe();

// ---- Vorab erzeugen (neueste zuerst, gebündelt), kaputte Dateien blockieren nie
$db->exec('UPDATE medien_box SET thumb = 0');
$made = mbx_prefetch(60);
$todo = fn() => (int)$db->query("SELECT COUNT(*) FROM medien_box WHERE thumb <= 0 AND thumb > -3 AND kind <> 'video'")->fetchColumn();
t($made >= 4 && $todo() === 0 && (int)$db->query('SELECT COUNT(*) FROM medien_box WHERE thumb = -3')->fetchColumn() >= 2, 'Vorschauen vorab, kaputte aufgegeben');
$db->exec('UPDATE medien_box SET thumb = 0'); mbx_cache_wipe();
$GLOBALS['__ma_sftp'] = fn() => ['rc' => 124, 'out' => '', 'err' => ''];   // Zeitgrenze (z. B. eine Datei, die hängt)
for ($i = 0; $i < 3; $i++) mbx_prefetch(2);
t((int)$db->query('SELECT MIN(thumb) FROM medien_box')->fetchColumn() >= -3 && (int)$db->query('SELECT COUNT(*) FROM medien_box WHERE thumb = -3')->fetchColumn() > 0, 'Zeitüberschreitung zählt: nach 3 Versuchen Schluss');
$db->exec('UPDATE medien_box SET thumb = 0');
$GLOBALS['__ma_sftp'] = fn() => ['rc' => 255, 'out' => '', 'err' => 'Connection refused'];
mbx_prefetch(2);
t((int)$db->query('SELECT COUNT(*) FROM medien_box WHERE thumb <> 0')->fetchColumn() === 0, 'Netzfehler zählt nicht');
unset($GLOBALS['__ma_sftp']);
$s1 = mbx_slot(0); $s2 = mbx_slot(0); $s3 = mbx_slot(0);
t($s1 && $s2 && $s3 && mbx_slot(0) === null, 'höchstens 3 Verbindungen');
mbx_cache_wipe();
$t0 = microtime(true); $r = mbx_serve($uP, $G($uP), $A, 't');
t(microtime(true) - $t0 < 1, 'Kacheln warten nie auf eine freie Verbindung');
t($r['status'] === 503 && in_array('Retry-After: 3', $r['headers'], true) && is_file(DATA_DIR . '/medien-box/want/' . $A), 'alle belegt: „gleich noch einmal“ + Wunschliste');
$t0 = microtime(true); $st = mbx_serve($uP, $G($uP), $A, 'v')['status']; $dt = microtime(true) - $t0;
t($st === 503 && $dt > 6 && $dt < 11, sprintf('Großansicht wartet höchstens 8 s auf einen Platz (%.1f s)', $dt));
fclose($s1); fclose($s2); fclose($s3);

// ---- Platz-Reserve: ein Platz ist immer für die Großansicht frei
$s1 = mbx_slot(0, 2); $s2 = mbx_slot(0, 2);
t($s1 && $s2 && mbx_slot(0, 2) === null, 'Vorschauen/Vorab höchstens 2 Plätze');
mbx_cache_wipe();
t(mbx_serve($uP, $G($uP), $A, 't')['status'] === 503, 'beide Vorschau-Plätze belegt: Kachel wartet');
t(mbx_serve($uP, $G($uP), $Vid, 'v')['status'] === 503, 'Video nur Platz 0: beide belegt');
$calls = 0; $GLOBALS['__ma_sftp'] = function () use (&$calls) { $calls++; return ['rc' => 255, 'out' => '', 'err' => 'x']; };
mbx_prefetch(1); unset($GLOBALS['__ma_sftp']);
t($calls === 0, 'der Vorab-Lauf nimmt den dritten Platz nicht');
$t0 = microtime(true); $st = mbx_serve($uP, $G($uP), $A, 'v')['status'];
t($st === 200 && microtime(true) - $t0 < 5, 'Großansicht bekommt den freien Platz sofort');
fclose($s1); fclose($s2);
$big = mbx_slot(0, 3); $s1 = mbx_slot(0, 2); $s2 = mbx_slot(0, 2);
t($big && $s1 && $s2, 'eine Großansicht nimmt den Vorschauen keinen Platz weg');
fclose($big); fclose($s1); fclose($s2);
mbx_cache_wipe();
$lk = fopen(mbx_dir('tmp') . '/' . $A . '-t.lock', 'c'); flock($lk, LOCK_EX);
t(mbx_serve($uP, $G($uP), $A, 'v')['status'] === 200, 'eine laufende Vorschau hält die Großansicht derselben Datei nicht auf');
fclose($lk);
mbx_cache_wipe();
$s1 = mbx_slot(0); $s2 = mbx_slot(0); $s3 = mbx_slot(0);
fclose($s2); t(mbx_serve($uP, $G($uP), $Vid, 'v')['status'] === 503, 'Videos lassen einen Platz für Vorschauen frei');
t(mbx_serve($uP, $G($uP), $A, 't')['status'] === 200, '… die Vorschau bekommt ihn');
fclose($s1); fclose($s3);
// Video und Vorschau wirklich gleichzeitig: während das Video geholt wird, gehen Vorschau und Großansicht
$real = function ($cmds, $c, $to) { $h = $GLOBALS['__ma_sftp']; unset($GLOBALS['__ma_sftp']); $r = mbx_sftp($cmds, $c, $to); $GLOBALS['__ma_sftp'] = $h; return $r; };
mbx_cache_wipe(); $mid = null;
$GLOBALS['__ma_sftp'] = function ($cmds, $c, $to) use ($real, &$mid, $uP, $G, $A) {
    if ($mid === null) { $mid = []; $mid = [mbx_serve($uP, $G($uP), $A, 't')['status'], mbx_serve($uP, $G($uP), $A, 'v')['status']]; }
    return $real($cmds, $c, $to);
};
t(mbx_serve($uP, $G($uP), $Vid, 'v')['status'] === 200 && $mid === [200, 200], 'Video + Vorschau + Großansicht gleichzeitig');
unset($GLOBALS['__ma_sftp']);
// höchstens 3 Wartende: alle weiteren bekommen sofort 503
mbx_cache_wipe();
$s = [mbx_slot(0), mbx_slot(0), mbx_slot(0)];
$w = [mbx_ticket(), mbx_ticket(), mbx_ticket()];
$t0 = microtime(true); $st = mbx_serve($uP, $G($uP), $A, 'v')['status'];
t($w[0] && $w[2] && mbx_ticket() === null && $st === 503 && microtime(true) - $t0 < 1, 'drei warten schon: der nächste bekommt sofort 503');
fclose($w[1]); $t0 = microtime(true); mbx_serve($uP, $G($uP), $A, 'v');
t(microtime(true) - $t0 > 6, 'mit freiem Warteplatz wird gewartet');
foreach ([$w[0], $w[2], ...$s] as $h) fclose($h);
// die Sperrdatei bleibt liegen (sonst könnten Wartende und Neue gleichzeitig holen)
mbx_cache_wipe(); mbx_serve($uP, $G($uP), $A, 'v');
t(is_file(mbx_dir('tmp') . '/' . $A . '-v.lock'), 'Sperrdatei wird nicht gelöscht');
// Ausblenden während des Holens
mbx_cache_wipe();
$GLOBALS['__ma_sftp'] = function ($cmds, $c, $to) use ($real, $db, $A) { $r = $real($cmds, $c, $to); $db->prepare('UPDATE medien_box SET hidden = 1 WHERE id = ?')->execute([$A]); return $r; };
t(mbx_serve($uP, $G($uP), $A, 'v')['status'] === 404 && glob(DATA_DIR . '/medien-box/cache/' . $A . '-*') === [], 'während des Holens ausgeblendet: 404, nichts bleibt im Zwischenspeicher');
unset($GLOBALS['__ma_sftp']); $db->prepare('UPDATE medien_box SET hidden = 0 WHERE id = ?')->execute([$A]);
// letzter Vorschau-Versuch läuft: parallele Anfrage bekommt kein „gibt es nicht“
mbx_cache_wipe(); $db->exec('UPDATE medien_box SET thumb = 0'); $db->prepare('UPDATE medien_box SET thumb = -2 WHERE id = ?')->execute([$A]);
$mid = null;
$GLOBALS['__ma_sftp'] = function ($cmds, $c, $to) use ($real, &$mid, $uP, $G, $A) {
    $mid = [mbx_serve($uP, $G($uP), $A, 't')['status'], mbx_serve($uP, $G($uP), $A, 't', '', true)['status']];
    return $real($cmds, $c, $to);
};
t(mbx_serve($uP, $G($uP), $A, 't')['status'] === 200 && $mid === [503, 503], 'dritter Versuch unterwegs: parallel 503 statt 404 ' . json_encode($mid));
unset($GLOBALS['__ma_sftp']);
t(glob(mbx_dir('tmp') . '/*.run*') === [], 'Lauf-Merker sind danach weg');
mbx_cache_wipe(); $db->prepare('UPDATE medien_box SET thumb = -3 WHERE id = ?')->execute([$A]);
$run = mbx_dir('tmp') . '/' . $A . '.run-alt'; touch($run, time() - 1000);
t(mbx_serve($uP, $G($uP), $A, 't')['status'] === 404, 'alter Lauf-Merker zählt nicht');
unlink($run); $db->exec('UPDATE medien_box SET thumb = 0'); mbx_cache_wipe();
// Einlese-Wunsch übersteht „alle Verbindungen belegt“
$s1 = mbx_slot(0, 2); $s2 = mbx_slot(0, 2); $GLOBALS['__mbx_wait'] = 0; set_setting(MBX_FLAG, '');
$x = mbx_index(); unset($GLOBALS['__mbx_wait']);
t(!$x['ok'] && str_contains($x['msg'], 'belegt') && setting(MBX_FLAG, '') === '1', 'kein Platz frei: Einlesen bleibt vorgemerkt');
fclose($s1); fclose($s2); set_setting(MBX_FLAG, '');
mbx_cache_wipe(); $s1 = mbx_slot(0); $s2 = mbx_slot(0); $s3 = mbx_slot(0); mbx_serve($uP, $G($uP), $A, 't'); fclose($s1); fclose($s2); fclose($s3);   // A steht auf der Wunschliste
t(mbx_serve($uP, $G($uP), $B, 't')['status'] === 200 && is_file(mbx_cache_file(mbx_item($A), 't')), 'eine Sitzung erledigt die Wunschliste mit');
$calls = [];
$GLOBALS['__ma_sftp'] = function ($cmds, $c, $to) use (&$calls) { $calls[] = $cmds; return ['rc' => 255, 'out' => '', 'err' => 'x']; };
mbx_fetch([mbx_item($A), mbx_item($B)]);
t(count($calls) === 1 && count(preg_grep('/^-get /', $calls[0])) === 2, 'eine Anmeldung für Ansehen und Holen mehrerer Dateien');
unset($GLOBALS['__ma_sftp']);

// ---- Stand abfragen (HEAD): holt nie etwas von der Box
mbx_cache_wipe();
$calls = 0; $GLOBALS['__ma_sftp'] = function () use (&$calls) { $calls++; return ['rc' => 255, 'out' => '', 'err' => 'x']; };
t(mbx_serve($uP, $G($uP), $A, 't', '', true)['status'] === 503 && mbx_serve($uP, $G($uP), $A, 'v', '', true)['status'] === 503 && $calls === 0 && glob(DATA_DIR . '/medien-box/want/*') === [], 'HEAD: „kommt noch“, ohne Abruf und ohne Wunschliste');
t(mbx_serve($uP, $G($uP), str_repeat('a', 24), 't', '', true)['status'] === 404, 'HEAD: Unbekanntes 404');
// Netzfehler: nie „gibt es nicht“
$db->exec('UPDATE medien_box SET thumb = 0'); set_setting(MBX_FLAG, ''); set_setting(MBX_GONE_AT, '');
$GLOBALS['__ma_sftp'] = fn() => ['rc' => 255, 'out' => '', 'err' => 'Connection refused'];
$thumbOf = function (string $id) use ($db): int { $st = $db->prepare('SELECT thumb FROM medien_box WHERE id = ?'); $st->execute([$id]); $v = (int)$st->fetchColumn(); $st->closeCursor(); return $v; };
t(mbx_serve($uP, $G($uP), $A, 't')['status'] === 503 && mbx_serve($uP, $G($uP), $A, 'v')['status'] === 503 && $thumbOf($A) === 0 && setting(MBX_FLAG, '') === '', 'Box nicht erreichbar: 503, nichts gezählt, kein Einlesen');
unset($GLOBALS['__ma_sftp']);
t(mbx_serve($uP, $G($uP), $A, 'v')['status'] === 200 && mbx_serve($uP, $G($uP), $A, 'v', '', true)['status'] === 200, 'HEAD: fertig = 200');

// ---- Datei fehlt trotz Verbindung: neu einlesen (höchstens alle 5 Minuten), Vorschau nicht herunterzählen
mbx_cache_wipe(); $db->exec('UPDATE medien_box SET thumb = 0');
rename($box . '/a.jpg', $tmp . '/a.weg'); rename($box . '/anim.gif', $tmp . '/anim.weg');
set_setting(MBX_FLAG, ''); set_setting(MBX_GONE_AT, '');
$r = mbx_serve($uP, $G($uP), $A, 't');
t($r['status'] === 404 && $thumbOf($A) === 0, 'fehlende Datei: 404, Vorschau-Zähler bleibt');
t(setting(MBX_FLAG, '') === '1', 'fehlende Datei: Einlesen vorgemerkt');
$calls = 0; $GLOBALS['__ma_sftp'] = function () use (&$calls) { $calls++; return ['rc' => 255, 'out' => '', 'err' => 'x']; };
t(mbx_serve($uP, $G($uP), $A, 't', '', true)['status'] === 404 && mbx_serve($uP, $G($uP), $A, 't')['status'] === 404 && $calls === 0, 'danach 404 ohne neuen Abruf');
unset($GLOBALS['__ma_sftp']);
set_setting(MBX_FLAG, '');
t(mbx_serve($uP, $G($uP), $Gif, 'v')['status'] === 404 && setting(MBX_FLAG, '') === '', 'Großansicht: 404; zweites Fehlen innerhalb von 5 Minuten stößt nichts an');
set_setting(MBX_GONE_AT, (string)(time() - MBX_GONE_WAIT - 1)); mbx_cache_wipe();
mbx_serve($uP, $G($uP), $Gif, 'v');
t(setting(MBX_FLAG, '') === '1', '… nach 5 Minuten wieder');
// Unberechtigte: fehlend, vorhanden und unbekannt sehen gleich aus (GET wie HEAD)
$same = true;
foreach ([null, $uM, $uV, $uN] as $u) foreach ([false, true] as $probe) {
    $want = mbx_serve($u, $G($u), str_repeat('a', 24), 't', '', $probe);
    foreach ([[$A, 't'], [$Gif, 'v'], [$B, 't'], [$Vid, 'v']] as [$id, $k]) $same = $same && mbx_serve($u, $G($u), $id, $k, '', $probe) === $want && $want['status'] === 404;
}
t($same, 'ohne Recht: kein Unterschied zwischen fehlend, vorhanden und unbekannt');
// Vorab-Lauf kommt an fehlenden Dateien vorbei
mbx_cache_wipe(); $db->exec('UPDATE medien_box SET thumb = 0');
$db->prepare('UPDATE medien_box SET mtime = ? WHERE id IN (?, ?)')->execute([time() + 100, $A, $Gif]);
$made = mbx_prefetch(60);
t($made === 2 && $thumbOf($A) === 0 && is_file(mbx_cache_file(mbx_item($B), 't')), 'Vorab-Lauf: fehlende zählen nicht und halten die anderen nicht auf');
// Datei auf der Box ausgetauscht (andere Größe): ebenso
$jpg($box . '/a.jpg', 40, 40); mbx_cache_wipe(); set_setting(MBX_GONE_AT, ''); set_setting(MBX_FLAG, '');
t(mbx_serve($uP, $G($uP), $A, 'v')['status'] === 404 && setting(MBX_FLAG, '') === '1', 'ausgetauschte Datei: neu einlesen');
mbx_index();
t(mbx_serve($uP, $G($uP), $A, 'v')['status'] === 200, 'nach dem Einlesen geht es sofort wieder');
rename($tmp . '/a.weg', $box . '/a.jpg'); rename($tmp . '/anim.weg', $box . '/anim.gif'); mbx_index();
$A = $idOf('a.jpg'); $Gif = $idOf('anim.gif');
// Basisordner geändert: alles fehlt, nichts wird aufgegeben
mbx_cache_wipe(); $db->exec('UPDATE medien_box SET thumb = 0'); mkdir($tmp . '/leer'); $GLOBALS['__ma_sftp_cwd'] = $tmp . '/leer';
for ($i = 0; $i < 4; $i++) { mbx_cache_wipe(); mbx_prefetch(5); mbx_serve($uP, $G($uP), $B, 't'); }
t((int)$db->query('SELECT COUNT(*) FROM medien_box WHERE thumb <> 0')->fetchColumn() === 0, 'anderer Basisordner: keine Vorschau wird heruntergezählt');
$GLOBALS['__ma_sftp_cwd'] = $box; mbx_cache_wipe();
// da, aber nicht lesbar: endgültig, ohne ihn immer neu zu holen
t(mbx_serve($uP, $G($uP), $idOf('getarnt.jpg'), 'v')['status'] === 404, 'nicht lesbar: 404');
$calls = 0; $GLOBALS['__ma_sftp'] = function () use (&$calls) { $calls++; return ['rc' => 255, 'out' => '', 'err' => 'x']; };
t(mbx_serve($uP, $G($uP), $idOf('getarnt.jpg'), 'v', '', true)['status'] === 404 && mbx_serve($uP, $G($uP), $idOf('getarnt.jpg'), 'v')['status'] === 404 && $calls === 0, '… und bleibt 404 ohne neuen Abruf');
unset($GLOBALS['__ma_sftp']);

// ---- gelistet, aber nicht zu holen: endgültig statt endlos 503
mbx_index(); $A = $idOf('a.jpg');
$noGet = fn(string $err) => function ($cmds, $c, $to) use ($real, $err) {
    $r = $real($cmds, $c, $to);
    foreach ($cmds as $cmd) if (preg_match('#^-get "\./a\.jpg" "(.*)"$#', $cmd, $m)) @unlink($m[1]);
    $r['err'] .= $err; return $r;
};
$calls = 0; $count = function () use (&$calls) { $calls++; return ['rc' => 255, 'out' => '', 'err' => 'x']; };
$mark = fn(string $v) => mbx_gone_file(mbx_item($A), $v);
mbx_cache_wipe(); $db->exec('UPDATE medien_box SET thumb = 0'); set_setting(MBX_FLAG, ''); set_setting(MBX_GONE_AT, '');
$GLOBALS['__ma_sftp'] = $noGet("remote open: Failure\n");
t(mbx_serve($uP, $G($uP), $A, 'v')['status'] === 404 && setting(MBX_FLAG, '') === '', 'gelistet, aber -get scheitert: 404 ohne Einlesen');
$GLOBALS['__ma_sftp'] = $count;
t(mbx_serve($uP, $G($uP), $A, 'v', '', true)['status'] === 404 && mbx_serve($uP, $G($uP), $A, 'v')['status'] === 404 && $calls === 0, '… und kein neuer Abruf');
// abgebrochener Versuch (Speicher/Zeit): der nächste sieht den .try-Zettel
mbx_cache_wipe(); touch(mbx_gone_file(mbx_item($A), 'v') . '.try');
t(mbx_serve($uP, $G($uP), $A, 'v')['status'] === 404 && $calls === 0 && is_file($mark('v')), 'abgebrochener Versuch: Merker statt erneutem Absturz');
unset($GLOBALS['__ma_sftp']); mbx_cache_wipe();
t(mbx_serve($uP, $G($uP), $A, 'v')['status'] === 200 && glob(DATA_DIR . '/medien-box/gone/*.try') === [], 'gelungener Versuch räumt den .try-Zettel weg');
// Ordner kurz nicht lesbar: Merker nur 60 Sekunden
mbx_cache_wipe();
$GLOBALS['__ma_sftp'] = $noGet("remote readdir(\"./x\"): Permission denied\n");
mbx_serve($uP, $G($uP), $A, 'v'); unset($GLOBALS['__ma_sftp']); clearstatcache();
$age = is_file($mark('v')) ? time() - filemtime($mark('v')) : -1;
t($age >= MBX_GONE_WAIT - MBX_GONE_SHORT - 2 && $age < MBX_GONE_WAIT, 'Ordner nicht lesbar: Merker gilt nur kurz (' . $age . ' s alt angelegt)');

// ---- dauerhaft nicht lesbarer Ordner
for ($i = 0; $i < 30; $i++) $jpg($box . "/Zu/z$i.jpg", 20, 20);
for ($i = 0; $i < 4; $i++) $jpg($box . "/Alt/alt$i.jpg", 20, 20);
mbx_index();
$db->prepare("UPDATE medien_box SET mtime = ? WHERE folder = 'Zu'")->execute([time() + 500]);
$db->prepare("UPDATE medien_box SET mtime = 1000 WHERE folder = 'Alt'")->execute();
$locked = function ($cmds, $c, $to) use ($real, &$calls) {
    $calls++;
    $r = $real($cmds, $c, $to);
    foreach ($cmds as $cmd) if (preg_match('#^-get "\./Zu/.*" "(.*)"$#', $cmd, $m)) @unlink($m[1]);
    $r['out'] = implode("\n", preg_grep('#\./Zu/#', explode("\n", (string)$r['out']), PREG_GREP_INVERT));
    if (preg_grep('#\./Zu#', $cmds)) $r['err'] .= "remote readdir(\"./Zu\"): Permission denied\n";
    return $r;
};
$GLOBALS['__ma_sftp'] = $locked;
$x = mbx_index();
mbx_cache_wipe(); $db->exec('UPDATE medien_box SET thumb = 0'); set_setting(MBX_FLAG, ''); set_setting(MBX_GONE_AT, '');
$calls = 0; mbx_prefetch(60);
$q = fn(string $w) => (int)$db->query('SELECT COUNT(*) FROM medien_box WHERE ' . $w)->fetchColumn();
$all = $q("kind <> 'video'");
t(!$x['ok'] && $q("folder = 'Zu'") === 30 && $q("folder = 'Alt' AND thumb = 1") === 4, 'gesperrter Ordner (30 Dateien): ältere Vorschauen werden trotzdem fertig');
t($q("folder = 'Zu' AND thumb = -1") === 30 && $calls <= intdiv($all, 8) + 2, 'jeder Versuch zählt, keine Zusatz-Läufe (' . $calls . ' Anmeldungen)');
t(setting(MBX_FLAG, '') === '' && setting(MBX_GONE_AT, '') === '', 'kein Neu-Einlesen deswegen');
mbx_prefetch(60); mbx_prefetch(60); $calls = 0; mbx_prefetch(60);
t($q("folder = 'Zu' AND thumb = -3") === 30 && $calls === 0, 'nach 3 Läufen ist Ruhe');
unset($GLOBALS['__ma_sftp']);
mbx_index(); $db->exec("UPDATE medien_box SET thumb = -3 WHERE folder = 'Zu'");   // echte Dateizeiten im Index: nur der Neuversuch darf den Zähler zurücksetzen
$GLOBALS['__ma_sftp'] = $locked; mbx_index(); unset($GLOBALS['__ma_sftp']);
$x = mbx_index(); t($x['ok'] && $q("folder = 'Zu' AND thumb = 0") === 30 && $q("folder = 'Alt' AND thumb = 1") === 4, 'Ordner wieder lesbar: aufgegebene Vorschauen bekommen neue Versuche, fertige bleiben');
$db->exec("UPDATE medien_box SET thumb = -3 WHERE folder = 'Zu'"); mbx_index(); t($q("folder = 'Zu' AND thumb = -3") === 30, 'ohne vorheriges Problem: kein ewiges Neuversuchen');
$jpg($box . '/Alt/neu.jpg', 20, 20); $GLOBALS['__mbx_limit'] = 1; $x = mbx_index(); unset($GLOBALS['__mbx_limit']);
t(!$x['ok'] && $x['limit'] !== '' && !empty(json_decode(setting(MBX_STATE, ''), true)['read']), 'Obergrenze erreicht: Lauf gilt trotzdem als gelesen');
rmrf($box . '/Zu'); rmrf($box . '/Alt'); mbx_index(); mbx_cache_wipe(); $db->exec('UPDATE medien_box SET thumb = 0');
$A = $idOf('a.jpg'); $Gif = $idOf('anim.gif');

// ---- unvollständiger Lauf löscht nichts
unlink($box . '/q"uo/b.jpg');
$GLOBALS['__ma_sftp'] = fn() => ['rc' => 255, 'out' => '', 'err' => 'Connection closed'];
$x = mbx_index(); unset($GLOBALS['__ma_sftp']);
t(!$x['ok'] && $idOf('q"uo/b.jpg') === $B, 'Verbindungsfehler: nichts entfernt');
$GLOBALS['__ma_sftp'] = fn($cmds, $c, $to) => ['rc' => 0, 'out' => "Remote working directory: /x\n", 'err' => 'remote readdir("/x"): Permission denied'];
$x = mbx_index(); unset($GLOBALS['__ma_sftp']);
t(!$x['ok'] && $idOf('q"uo/b.jpg') === $B, 'unlesbarer Ordner: nichts entfernt');
$x = mbx_index();
t($x['ok'] && $idOf('q"uo/b.jpg') === '' && glob(DATA_DIR . '/medien-box/cache/' . $B . '-*') === [] && $idOf('a.jpg') === $A, 'vollständiger Lauf entfernt Verschwundenes (auch aus dem Zwischenspeicher), Kennungen bleiben');
$jpg($box . '/dazu.jpg', 20, 20); $jpg($box . '/weg.jpg', 20, 20); mbx_index(); unlink($box . '/weg.jpg'); $jpg($box . '/zuviel.jpg', 20, 20);
$GLOBALS['__mbx_limit'] = 2; $x = mbx_index(); unset($GLOBALS['__mbx_limit']);
t(!$x['ok'] && str_contains($x['msg'], 'Mehr als') && $idOf('zuviel.jpg') === '' && $idOf('weg.jpg') === '' && $idOf('a.jpg') === $A && $idOf('dazu.jpg') !== '', 'Obergrenze: gemeldet, nur Neues bleibt draußen, Gelöschtes verschwindet trotzdem');
$jpg($box . '/e1/e2/e3/x.jpg', 20, 20); $jpg($box . '/weg.jpg', 20, 20); mbx_index(); unlink($box . '/weg.jpg');
$GLOBALS['__mbx_depth'] = 2; $x = mbx_index(); unset($GLOBALS['__mbx_depth']);
t(!$x['ok'] && $idOf('weg.jpg') === '', 'zu tiefe Ordner verhindern das Entfernen nicht');
rmrf($box . '/e1'); unlink($box . '/dazu.jpg'); unlink($box . '/zuviel.jpg'); mbx_index();
// neue Begriffe in den Listen: schon Eingelesenes und Zwischengespeichertes
mbx_serve($uP, $G($uP), $A, 't');
$db->prepare("UPDATE medien_box SET path = 'ok/14 years old.jpg', phash = ?, folder = 'ok/14 years old', chk = 0 WHERE id = ?")->execute([mbx_phash('ok/14 years old.jpg'), $A]);
t(mbx_item($A) === null && !in_array($A, array_column(mbx_search('', 'new', '', 1, 48)['posts'], 'id'), true) && !in_array('ok/14 years old', mbx_folders(), true), 'neu gesperrter Name: sofort weg (Abruf, Liste, Ordner)');
mbx_cache_sweep();
t(glob(DATA_DIR . '/medien-box/cache/' . $A . '-*') === [], '… auch aus dem Zwischenspeicher');
$db->prepare("UPDATE medien_box SET path = 'a.jpg', phash = ?, folder = '', chk = 0 WHERE id = ?")->execute([mbx_phash('a.jpg'), $A]);
mbx_index();
$st = $db->prepare('SELECT chk FROM medien_box WHERE id = ?'); $st->execute([$A]); t((int)$st->fetchColumn() === mbx_rules(), 'geänderte Listen: der nächste Lauf prüft jeden Eintrag neu'); $st->closeCursor();
foreach (['15 years old.jpg', '15yearsold/x.jpg', 'aged 14.jpg', 'teen18.jpg', 'youngteen.jpg', 'childporn.jpg', 'cubporn.jpg', 'лоли.jpg', 'школьница.jpg', '로리.jpg', '萝莉/x.jpg', 'niña.jpg', "te\u{200b}en.jpg", 'Kind.jpg'] as $f) t(mbx_blocked($f), 'gesperrt: ' . $f);
foreach (['Neuer Ordner/IMG_2017.jpg', 'eighteen.jpg', 'Dragon Age 2.jpg', 'Cuban girl.jpg', '18 years old.jpg', '25 years old.jpg', 'babysitter.jpg', 'Seite 12.jpg', 'kidnap.jpg'] as $f) t(!mbx_blocked($f), 'nicht gesperrt: ' . $f);

// ---- Zugang bzw. Not-Aus ändern sich während eines Laufs
$jpg($box . '/neu-im-lauf.jpg', 20, 20);
$save = mbx_cfg_raw();
$GLOBALS['__ma_sftp'] = function ($cmds, $c, $to) use ($db) {
    $db->prepare("UPDATE settings SET value = '' WHERE key = ?")->execute([MBX_SETTING]);   // „anderer Prozess“ entfernt den Zugang
    return ['rc' => 0, 'out' => "-rw-r--r--    ? u u 10 Jan 01 10:00 ./neu-im-lauf.jpg\nRemote working directory: /x\n", 'err' => ''];
};
$x = mbx_index(); unset($GLOBALS['__ma_sftp']);
t($x['msg'] === 'gestoppt' && $idOf('neu-im-lauf.jpg') === '' && mbx_cfg_raw() === '', 'entfernter Zugang: Lauf hört auf, schreibt nichts, Zugang bleibt entfernt');
t(!mbx_cfg_patch(json_decode($save, true), ['ok' => 0]) && mbx_cfg_raw() === '', 'entfernter Zugang wird nie zurückgeschrieben');
set_setting(MBX_SETTING, $save);
$GLOBALS['__ma_sftp'] = function ($cmds, $c, $to) use ($db) {
    $db->prepare("UPDATE settings SET value = '1' WHERE key = 'discord_nsfw_off'")->execute();
    return ['rc' => 0, 'out' => "Remote working directory: /x\n", 'err' => ''];
};
$x = mbx_index(); unset($GLOBALS['__ma_sftp']);
t($x['msg'] === 'gestoppt' && $idOf('a.jpg') === $A, 'Not-Aus während des Laufs: hört auf (frisch gelesen)');
set_setting('discord_nsfw_off', '');
$GLOBALS['__ma_sftp'] = fn() => ['rc' => 255, 'out' => '', 'err' => 'Permission denied, please try again.'];
mbx_index(); unset($GLOBALS['__ma_sftp']);
t(!mbx_connected(), 'Anmeldung abgelehnt: nicht weiter anklopfen');
set_setting(MBX_SETTING, $save);

// ---- Melden und Ausblenden
$rep = fn($u, $id, $reason) => mbx_api($u, $G($u), 'box_report', ['id' => $id, 'reason' => $reason, 'note' => 'n']);
$count = fn(string $w = '') => (int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE src = 'box'" . $w)->fetchColumn();
gwf_schema();
t($rep($uP, str_repeat('0', 24), 'other')['msg'] === GWF_REPORT_THANKS && $count() === 0, 'Unbekanntes: gleiche Antwort, nichts gespeichert');
$rep($uP, $A, 'other');
t(mbx_item($A) !== null && $count(" AND status = 'open'") === 1, 'normale Meldung: bleibt sichtbar, wartet');
for ($i = 0; $i < 7; $i++) $jpg($box . "/m$i.jpg", 20, 20);
mbx_index();
for ($i = 0; $i < 7; $i++) $rep($uP, $idOf("m$i.jpg"), 'minor');
t(!array_filter(range(0, 6), fn($i) => mbx_item($idOf("m$i.jpg")) !== null), '„minderjährig“: auch die 6. und 7. sofort ausgeblendet (keine Tagesgrenze)');
t($count(' AND instant = 1') === 7, 'dringend vermerkt');
t((int)$db->query('SELECT COUNT(*) FROM gwf_evidence')->fetchColumn() === 0 && gwf_minor_open(), 'eigene Dateien: keine Frist, keine Prüfsumme – aber täglicher Hinweis');
t(mbx_serve($uP, $G($uP), $idOf('m0.jpg'), 'v')['status'] === 404, 'gemeldet: kein Abruf mehr');
mbx_index();
t(mbx_item($idOf('m0.jpg')) === null && $idOf('m0.jpg') !== '', 'bleibt über neue Läufe ausgeblendet');
$old = $idOf('m1.jpg'); $db->exec("DELETE FROM medien_box WHERE path = 'm1.jpg'"); mbx_index();
t($idOf('m1.jpg') !== $old && mbx_item($idOf('m1.jpg')) === null, '… auch mit neuer Kennung (Pfad + Größe)');
$st = $db->prepare('SELECT ref FROM medien_box_hidden WHERE name = ?'); $st->execute(['m2.jpg']); $ref2 = (string)$st->fetchColumn(); $st->closeCursor();
mbx_decided($ref2, 'show', $oid);
t(mbx_item($idOf('m2.jpg')) !== null, 'Moderation „wieder zeigen“ hebt auf');
$p = gwf_mod_post('box', $A, $uO);
t($p['exists'] && $p['media'] === [$A] && $p['text'] === 'a.jpg', 'Meldung in der Zentrale: Name und Bild');
t(mbx_mod_bytes($uV, $A) === null && (mbx_mod_bytes($uO, $A)[0] ?? '') === 'image/webp', 'Bild zur Meldung nur mit eigenem Recht');
t(mbx_api($uO, $G($uO), 'box_hide', ['id' => $Gif])['msg'] === 'Ausgeblendet.' && mbx_item($Gif) === null, 'Ausblenden (Besitzerin)');
mbx_api($uO, $G($uO), 'box_unhide', []);
t(mbx_item($Gif) !== null && mbx_item($idOf('m0.jpg')) === null, '„selbst Ausgeblendetes wieder zeigen“ lässt Gemeldetes zu');

// ---- Karte, Entfernen
$card = mbx_card_html('panel');
t(!str_contains($card, $cfg['password']) && str_contains($card, 'nichts Privates') && !str_contains($card, 'style="'), 'Karte ohne Passwort, mit Hinweis');
t(str_contains(mbx_card_state()['info'], 'gesperrt (Namensprüfung)'), 'Stand nennt gesperrte Einträge');

// ---- 18+-Moderation ohne das Recht: Dateiname statt Pfad, kein Bild, ausblenden ja, „wieder zeigen“ nein
$jpg($box . '/Privater Ordner/bild-x.jpg', 20, 20); mbx_index(); $X = $idOf('Privater Ordner/bild-x.jpg');
$uMod = $uV; $uMod['permissions'][] = 'adult.moderate';
$p = gwf_mod_post('box', $X, $uMod);
t($p['exists'] && $p['text'] === 'bild-x.jpg' && $p['media'] === [] && gwf_mod_post('box', $X, $uO)['text'] === 'Privater Ordner/bild-x.jpg', 'Moderation ohne das Recht: nur der Dateiname');
t(!gwf_mod_may_show($uMod, 'box') && gwf_mod_may_show($uO, 'box') && gwf_mod_may_show($uMod, 'comm'), '„wieder zeigen“ nur mit eigenem Zugriff');

// ---- dasselbe über die echte Zentrale (Anmeldung mit 2FA)
require_once $root . '/inc/admin/server_tab.php'; require_once $root . '/inc/admin/meld18_tab.php'; require_once $root . '/inc/admin/roles_tab.php';
$rep($uP, $X, 'minor');
$rid = (int)$db->query("SELECT MAX(id) FROM gwf_reports WHERE src = 'box'")->fetchColumn();
$D = $mk('Mod', ['nsfw.browse', 'media.browse', 'adult.moderate', 'roles.manage', 'admin.access']); $verify($D);
test_2fa_login($D); $uD = user_load($D); $html = admin_gwf_html($uD);
t(str_contains($html, 'Original liegt noch in der Storage Box – dort selbst löschen oder Behörde verständigen') && str_contains($html, 'Nicht umbenennen oder verschieben'), 'Karte sagt, dass nichts automatisch gelöscht wird');
t(str_contains($html, 'bild-x.jpg') && !str_contains($html, 'Privater Ordner') && !str_contains($html, 'gwf_img=' . $X) && !preg_match('/storagebox/i', $html), 'Zentrale ohne das Recht: Meldung mit Dateiname, ohne Ordner, Bild und Name der Quelle');
$no = ''; try { gwf_decide($uD, $rid, 'show'); } catch (GwfError $e) { $no = $e->getMessage(); }
t($no !== '' && mbx_item($X) === null && gwf_mod_media($uD, $rid, $X) === null, 'ungesehen „wieder zeigen“ geht nicht, Bild gibt es nicht');
t(gwf_decide($uD, $rid, 'hide') === 'Dauerhaft ausgeblendet.' && mbx_item($X) === null, 'ausblenden geht');
ob_start(); $_GET = ['role' => (string)$uP['role_id'], 'rt' => 'perms']; admin_roles_view($uD); $rh = ob_get_clean();
t(str_contains($rh, 'roles.manage') && !preg_match('/storagebox/i', $rh), 'Rollen-Verwaltung ohne das Recht: nennt es nicht');
test_2fa_login($oid); $uO = user_load($oid);
t(gwf_decide($uO, $rid, 'show') === 'Wird wieder gezeigt.' && mbx_item($X) !== null, 'Besitzerin: Entscheidung zurücknehmen');
ob_start(); admin_roles_view($uO); $rh = ob_get_clean(); $_GET = [];
t(str_contains($rh, MBX_PERM), 'Besitzerin sieht und vergibt es');

// ---- Einzelrecht: nur mit Zwei-Faktor, Ablauf und Entzug wirken sofort auf Abrufe
t(uperm_needs_2fa(MBX_PERM), 'als Einzelrecht nur mit Zwei-Faktor');
$W = $mk('Einz', ['nsfw.browse', 'media.browse']); $verify($W);
$give = function (?int $exp) use ($db, $W, $oid) { $db->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$W]); if ($exp !== null) $db->prepare("INSERT INTO user_permissions (user_id, permission, granted_by, note, created, expires) VALUES (?, ?, ?, '', ?, ?)")->execute([$W, MBX_PERM, $oid, time(), $exp]); };
$give(time() + 60); t(!mbx_still_may($W), 'ohne Zwei-Faktor: wirkt nicht');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['JBSWY3DPEHPK3PXP', $W]);
t(mbx_still_may($W), 'mit Zwei-Faktor: wirkt');
$give(time() - 1); t(!mbx_still_may($W), 'abgelaufen: Abruf sofort zu');
$give(time() + 60); $give(null); t(!mbx_still_may($W), 'entzogen: Abruf sofort zu');
$give(time() + 60); $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$W]); t(!mbx_still_may($W), 'gesperrtes Konto: zu');
$no = 0; foreach ([$uP, $uD, $uV] as $x) { try { uperm_grant($x, $V, MBX_PERM, null, '', ['via' => 'web']); } catch (RoleDenied $e) { $no++; } }
t($no === 3, 'weitergeben kann es niemand außer Besitzerin/RootAdmin – auch nicht, wer es hat');

// ---- niemand sonst erfährt davon: Rechte-Listen, öffentliche Dateien, Protokoll
t(!uperm_visible($uV, MBX_PERM) && uperm_visible($uP, MBX_PERM) && uperm_visible($uO, MBX_PERM), 'Recht nur für Personen genannt, die es haben oder vergeben');
$src = (string)file_get_contents($root . '/admin.php') . file_get_contents($root . '/inc/admin/roles_tab.php');
t(substr_count($src, 'uperm_visible($me, $') >= 5, 'alle Rechte-Listen (Konto, Rollen, 2FA-Liste, Einzelrechte) filtern 18+-Rechte');
foreach (['assets/js/medien-box.js', 'assets/js/nsfw.js', 'assets/css/medien-box.css', 'assets/js/site-dict.js', 'assets/img/box-none.svg', 'assets/img/box-wait.svg', 'assets/img/box-video.svg'] as $f)
    t(!preg_match(str_contains($f, 'site-dict') ? '/Storagebox|medien\.storage/' : '/storage ?-?box|medien\.storage|minderj.hrig|Einverst.ndnis\/heimlich/iu', (string)file_get_contents($root . '/' . $f)), 'öffentliche Datei neutral: ' . $f);
t(str_contains(mbx_assets_html($G($uO), $uO), '"minor"'), 'Meldegründe kommen vom Server hinter dem Tor');
$st = $db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE '%Storagebox%' OR detail LIKE '%Storagebox%'"); t((int)$st->fetchColumn() === 0, 'allgemeines Protokoll nennt die Quelle nicht'); $st->closeCursor();

// ---- 50 000 Einträge
$db->beginTransaction();
$ins = $db->prepare("INSERT INTO medien_box (id, path, phash, folder, name, search, size, mtime, kind, seen, rnd, chk) VALUES (?, ?, ?, ?, ?, ?, 100, ?, 'bild', 1, ?, " . mbx_rules() . ")");
for ($i = 0; $i < 50000; $i++) { $p = 'o' . ($i % 200) . "/bild-$i.jpg"; $ins->execute([substr(hash('sha256', "i$i"), 0, 24), $p, hash('sha256', $p), 'o' . ($i % 200), "bild-$i.jpg", $p, 1000000 + $i, $i * 7 % 999999999]); }
$db->commit();
foreach ([['', 'new', ''], ['bild-49999', 'new', ''], ['', 'name', ''], ['', 'random', ''], ['', 'new', 'o7'], ['', 'old', '']] as [$q, $o, $f]) {
    // Bester von drei Läufen. MariaDB braucht schon ohne Last rund 280 ms (ganze Tabelle sortieren) – die Grenze soll echte Ausreißer finden, nicht Last.
    $max = db_is_mysql() ? 900 : 300;
    $ms = INF;
    for ($i = 0; $i < 3 && $ms >= $max; $i++) { $t0 = microtime(true); mbx_search($q, $o, $f, 3, 40); $ms = min($ms, (microtime(true) - $t0) * 1000); }
    t($ms < $max, sprintf('50 000: „%s“ %s %s in %.0f ms', $q, $o, $f, $ms));
}
$t0 = microtime(true); mbx_folders(); t(($ms = (microtime(true) - $t0) * 1000) < 1500, sprintf('Ordnerliste %.0f ms', $ms));

mbx_cfg_remove();
t(!mbx_connected() && (int)$db->query('SELECT COUNT(*) FROM medien_box')->fetchColumn() === 0 && glob(DATA_DIR . '/medien-box/cache/*') === [] && (int)$db->query('SELECT COUNT(*) FROM medien_box_hidden')->fetchColumn() > 0, 'Entfernen: Index und Zwischenspeicher leer, Ausgeblendetes bleibt gemerkt');
rmrf($tmp);
echo "medien_box_test: $n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
