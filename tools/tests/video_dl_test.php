<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Video-Downloader (inc/modules/video_dl.php): Adressen, Einzelrechte, YouTube-Regel, Besitzerin frei, Lauf, Grenzen, Dateien, Speicher-Ziel,
 * Löschung, Seite. Nur Attrappen: yt-dlp = Wegwerf-Skript (nie YouTube/Twitch), Storage Box = Ordner am lokalen sftp-server (ohne Netz).
 *   php tools/tests/video_dl_test.php   ·   php tools/ci/my.php tools/tests/video_dl_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvd-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/stub'); mkdir($tmp . '/box');
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
touch(SV_SUPERUSERS_FILE);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/video_dl.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp);
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (NsfwError | RoleDenied $e) { return $e->getMessage() ?: 'Fehler'; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 38 && in_array('video_dl', db_tables($db), true), 'Migration 38: Tabelle video_dl (' . $engine . ')');

// ---------- Konten: O Besitzerin, F/G Freunde, SU RootAdmin
$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('vdo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$member = (int)($db->query("SELECT id FROM roles WHERE name = 'Mitglied'")->fetchColumn() ?: 3);
$F = auth_create('vdf' . $tag, 'Test-Passwort-123!', $member, 'Frieda');
$G = auth_create('vdg' . $tag, 'Test-Passwort-123!', $member, 'Gerd');
$SU = auth_create('vdsu' . $tag, 'Test-Passwort-123!', 1, 'Root');
file_put_contents(SV_SUPERUSERS_FILE, "vdsu$tag\n");
test_2fa_account($oid); test_2fa_account($SU);
$web = ['via' => 'web'];
$u = fn(int $id) => user_load($id);

// ---------- Rechte
foreach (VD_PERMS as $p) {
    t(isset(PERMISSIONS[$p]) && in_array($p, ROLE_SINGLE_ONLY_PERMS, true) && in_array($p, ROLE_GREY_PERMS, true) && in_array($p, ROLE_OWNER_GRANT_PERMS, true) && in_array($p, UPERM_PLAIN, true) && isset(ROLE_PERM_TITLES[$p], PERMISSION_META[$p]), $p . ': in allen Listen');
    t((int)$db->query("SELECT COUNT(*) FROM role_permissions WHERE permission = '$p'")->fetchColumn() === 0 && !in_array($p, role_permissions(1, true), true), $p . ': keine Rolle, auch nicht Admin');
    t(!in_array($p, $u($SU)['permissions'], true) && !roles_can_grant($u($SU), $p) && !uperm_visible($u($SU), $p), $p . ': RootAdmin hat, sieht und vergibt es nicht');
    t(err(fn() => uperm_grant($u($SU), $F, $p, null, '', $web)) !== '', $p . ': RootAdmin kann nicht freigeben');
}
t(vd_sources($u($oid)) === ['twitch', 'youtube'] && vd_is_owner($u($oid)), 'Besitzerin: beide Quellen');
t(vd_sources($u($SU)) === [] && vd_sources($u($F)) === [] && vd_sources(null) === [], 'RootAdmin, Freund ohne Recht, Gast: nichts');
foreach ([$F, $G, $SU] as $x) uperm_grant($u($oid), $x, 'grauzone.gruppe', null, '', $web);   // Grauzone: für andere nur mit Grauzonen-Gruppe
uperm_grant($u($oid), $F, 'media.dl_youtube', null, 'Test', $web);
uperm_grant($u($oid), $G, 'media.dl_twitch', null, 'Test', $web);
uperm_grant($u($oid), $SU, 'media.dl_youtube', null, 'Test', $web);
t(vd_sources($u($F)) === ['youtube'] && vd_sources($u($G)) === ['twitch'] && !vd_is_owner($u($SU)) && vd_sources($u($SU)) === ['youtube'], 'einzeln vergeben: genau diese Quelle; RootAdmin wird nie Besitzerin');
$pv = $u($oid); $pv['preview'] = ['role' => 'Mitglied'];
$pf = $u($F); $pf['preview'] = ['role' => 'Mitglied'];
t(vd_sources($pv) === [] && vd_sources($pf) === [] && !vd_is_owner($pv), '„Ansicht als Rolle“: nie');

// ---------- Adressen
$all = ['youtube', 'twitch'];
$good = [
    'https://www.youtube.com/watch?v=dQw4w9WgXcQ' => ['youtube', 'video', 'dQw4w9WgXcQ'],
    'youtube.com/watch?v=dQw4w9WgXcQ&list=PL1234567890ab&t=5' => ['youtube', 'video', 'dQw4w9WgXcQ'],
    'https://youtu.be/-_abcdefgh1?si=xyz' => ['youtube', 'video', '-_abcdefgh1'],
    'https://m.youtube.com/shorts/dQw4w9WgXcQ' => ['youtube', 'video', 'dQw4w9WgXcQ'],
    'https://www.twitch.tv/videos/123456789' => ['twitch', 'video', '123456789'],
    'https://clips.twitch.tv/FunnyClipName-abc_123' => ['twitch', 'clip', 'FunnyClipName-abc_123'],
    'https://www.twitch.tv/some_name/clip/FunnyClipName' => ['twitch', 'clip', 'FunnyClipName'],
];
$ok = true;
foreach ($good as $in => [$q, $a, $v]) { $r = vd_parse($in, $all); $ok = $ok && $r === ['quelle' => $q, 'art' => $a, 'vid' => $v]; }
t($ok, 'gültige Adressen (watch, youtu.be, shorts, VOD, Clip) – Playlist-Zusatz fällt weg');
foreach (['', 'https://evil.example/watch?v=dQw4w9WgXcQ', 'https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ', 'https://user@youtube.com/watch?v=dQw4w9WgXcQ', 'https://youtube.com:8443/watch?v=dQw4w9WgXcQ',
    'file:///etc/passwd', 'ftp://youtube.com/watch?v=dQw4w9WgXcQ', '--exec=id', 'https://www.youtube.com/@kanal', 'https://www.youtube.com/channel/UCxxxxxxxxxxxxxxxxxxxxxx', 'https://www.youtube.com/live/dQw4w9WgXcQ',
    'https://www.youtube.com/playlist?list=PL1234567890ab', 'https://youtu.be/kurz', 'https://www.youtube.com/watch?v[]=dQw4w9WgXcQ', 'https://www.youtube.com/watch?v=dQw4w9WgXcQx', "https://youtu.be/dQw4w9WgXcQ\n--exec",
    'https://www.twitch.tv/some_name', 'https://www.twitch.tv/videos/abc', 'https://www.twitch.tv/some_name/clips', 'https://clips.twitch.tv/-abcd', 'https://localhost/videos/1'] as $bad)
    t(err(fn() => vd_parse($bad, $all)) !== '', 'Adresse abgelehnt: ' . json_encode($bad));
t(vd_parse('https://www.youtube.com/playlist?list=PL1234567890ab', $all, true)['art'] === 'liste', 'Playlist nur, wenn erlaubt (Besitzerin)');
$m = err(fn() => vd_parse('https://youtu.be/dQw4w9WgXcQ', ['twitch']));
t($m !== '' && !str_contains($m, 'YouTube'), 'nur Twitch-Recht: YouTube wird nicht einmal erwähnt');
t(vd_url('youtube', 'video', 'abc') === 'https://www.youtube.com/watch?v=abc' && vd_name('twitch', '../a b', 'exe') === 'twitch__a_b.bin' && vd_name('youtube', 'dQw4w9WgXcQ', 'mp4') === 'youtube_dQw4w9WgXcQ.mp4', 'Adresse neu gebaut, Dateiname <quelle>_<ID>');

// ---------- Attrappe von yt-dlp
$stub = $tmp . '/stub';
file_put_contents($stub . '/boot.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ($cfg ? ' $GLOBALS["__db_cfg"] = ' . var_export($cfg, true) . ';' : '') . ' chdir(' . var_export($root, true) . '); require "inc/core/pages.php"; require_once "inc/modules/video_dl.php";');
file_put_contents($stub . '/yt.php', <<<'PHP'
<?php
$dir = __DIR__;
$args = array_slice($argv, 1);
file_put_contents("$dir/log", json_encode($args) . "\n", FILE_APPEND);
$url = (string)end($args);
$e = [];
foreach (json_decode((string)@file_get_contents("$dir/cfg.json"), true) ?: [] as $key => $v) if (str_contains($url, (string)$key)) $e = $v;
if (isset($e['err'])) { fwrite(STDERR, $e['err']); exit(1); }
if (in_array('--flat-playlist', $args, true)) { echo json_encode(['id' => substr($url, strpos($url, 'list=') + 5), '_type' => 'playlist', 'entries' => array_map(fn($i) => ['id' => $i], $e['entries'])]); exit(0); }
$yid = preg_match('/[?&]v=([A-Za-z0-9_-]{11})/', $url, $m) ? $m[1] : (preg_match('#/videos/(\d+)#', $url, $m) ? 'v' . $m[1] : basename($url));
if (in_array('-J', $args, true)) {
    echo json_encode(($e['meta'] ?? []) + ['id' => $yid, '_type' => 'video', 'availability' => 'public', 'live_status' => 'not_live', 'age_limit' => 0, 'channel_id' => 'UCzzzzzzzzzzzzzzzzzzzzzz', 'license' => 'Standard YouTube License']);
    exit(0);
}
$home = ''; foreach ($args as $a) if (str_starts_with($a, 'home:')) $home = substr($a, 5);
file_put_contents("$dir/downloaded", $url . "\n", FILE_APPEND);
file_put_contents("$dir/env", json_encode(getenv()));
echo "GNVD 100 4000 NA\n"; flush();
if (isset($e['hook'])) { require "$dir/boot.php"; eval($e['hook']); }
if (isset($e['sleep'])) sleep($e['sleep']);
$want = in_array('-x', $args, true) ? $args[array_search('--audio-format', $args, true) + 1] : '';
$kind = $e['file'] ?? ($want === 'mp3' ? 'mp3' : ($want === 'best' ? 'm4a' : 'mp4'));
$head = ['mp4' => "\0\0\0\x18ftypmp42\0\0\0\0mp42isom", 'm4a' => "\0\0\0\x18ftypM4A \0\0\0\0M4A isom", 'html' => '<!DOCTYPE html><html><body>x</body></html>',
    'mp3' => "ID3\x03\0\0\0\0\0\0" . str_repeat("\xff\xfb\x90\x64" . str_repeat("\0", 413), 4), 'opus' => "OggS\0\x02" . str_repeat("\0", 20) . "\x01\x13OpusHead\x01\x02"][$kind];
file_put_contents($home . '/v.' . ($kind === 'html' ? 'mp4' : $kind), $head . str_repeat("\0", $e['size'] ?? 4000));
echo "GNVD 4000 4000 NA\n";
PHP);
$GLOBALS['__vd_ytdlp'] = [PHP_BINARY, $stub . '/yt.php'];
$pauses = [];
$GLOBALS['__vd_sleep'] = function (int $s) use (&$pauses) { $pauses[] = $s; };
$rules = function (array $r) use ($stub) { file_put_contents($stub . '/cfg.json', json_encode($r ?: new stdClass())); @unlink($stub . '/log'); @unlink($stub . '/downloaded'); };
$rules([]);
$row = function (int $id) use ($db) { $q = $db->prepare('SELECT * FROM video_dl WHERE id = ?'); $q->execute([$id]); $r = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor(); return $r ?: null; };
$last = fn() => (int)$db->query('SELECT MAX(id) FROM video_dl')->fetchColumn();
$add = function (int $uid, string $url, array $x = []) use ($u, $last) { vd_add($u($uid), ['url' => $url] + $x); return $last(); };
$wipe = function () use ($db) { $db->exec('DELETE FROM video_dl'); };
$downloads = fn() => (string)@file_get_contents($stub . '/downloaded');
$yt = fn(string $id) => 'https://youtu.be/' . $id;

// ---------- Einreihen
t(err(fn() => vd_add($u($SU + 0 === 0 ? 0 : $F), ['url' => 'https://www.twitch.tv/videos/1'])) !== '', 'Freund nur mit YouTube: Twitch abgelehnt');
t(err(fn() => vd_add($u($F), ['url' => $yt('aaaaaaaaaaa'), 'qual' => 'uhd'])) !== '' && err(fn() => vd_add($u($F), ['url' => $yt('aaaaaaaaaaa'), 'ziel' => 'speicher'])) !== ''
    && err(fn() => vd_add($u($F), ['url' => 'https://www.youtube.com/playlist?list=PL1234567890ab'])) !== '', 'Freund: weder 4K noch Speicher noch Playlist');
$g = $u($G); unset($g['permissions']);
t(err(fn() => vd_add(['id' => $G, 'active' => 0] , ['url' => 'https://www.twitch.tv/videos/1'])) === 'Unbekannte Aktion.', 'inaktives Konto: wie unbekannte Aktion');
$a = vd_add($u($F), ['url' => $yt('aaaaaaaaaaa')]); $b = vd_add($u($F), ['url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa']);
t($a['neu'] && !$b['neu'], 'dieselbe Anfrage nur einmal');

// ---------- YouTube-Regel und Aufruf
$wipe();
$rules(['ccccccccccc' => ['meta' => ['license' => 'Creative Commons Attribution license (reuse allowed)']], 'kkkkkkkkkkk' => ['meta' => ['channel_id' => 'UCabcdefghijklmnopqrstuv']]]);
$i1 = $add($F, $yt('ccccccccccc'));
$i2 = $add($F, $yt('nnnnnnnnnnn'));
$i3 = $add($F, $yt('kkkkkkkkkkk'));
$i4 = $add($SU, $yt('nnnnnnnnnnn'));
vd_run();
t($row($i1)['status'] === 'fertig' && str_ends_with($row($i1)['datei'], '.mp4') && (int)$row($i1)['bytes'] > 4000, 'Creative Commons: geladen');
t($row($i2)['status'] === 'fehler' && $row($i2)['fehler'] === VD_NOT_FREE && $row($i3)['fehler'] === VD_NOT_FREE, 'Freund: ohne Lizenz und ohne Liste abgelehnt');
t($row($i4)['status'] === 'fehler' && $row($i4)['fehler'] === VD_NOT_FREE, 'RootAdmin mit Einzelrecht: ebenso abgelehnt');
t(substr_count($downloads(), 'nnnnnnnnnnn') === 0 && substr_count($downloads(), 'kkkkkkkkkkk') === 0, 'abgelehnte Videos werden nie geladen');
$log = array_map(fn($l) => json_decode($l, true), file($stub . '/log', FILE_IGNORE_NEW_LINES));
$ok = true;
foreach ($log as $args) {
    foreach (['--ignore-config', '--no-plugin-dirs', '--no-exec', '--no-playlist', '--no-cookies', '--no-cookies-from-browser'] as $f) $ok = $ok && in_array($f, $args, true);
    $ok = $ok && $args[count($args) - 2] === '--' && preg_match('#^https://www\.youtube\.com/watch\?v=[A-Za-z0-9_-]{11}$#', end($args)) && $args[array_search('--use-extractors', $args, true) + 1] === VD_EXTRACTORS;
    $ok = $ok && !preg_grep('/^--(exec|cookies|username|netrc)$/', $args);
}
$dl = array_values(array_filter($log, fn($x) => !in_array('-J', $x, true)))[0];
t($ok && $dl[array_search('--max-filesize', $dl, true) + 1] === (string)VD_MAX_BYTES && in_array('--newline', $dl, true), 'yt-dlp: feste Schutz-Argumente, „--“ vor der neu gebauten Adresse');
$env = json_decode((string)file_get_contents($stub . '/env'), true);
t(($env['YTDLP_NO_PLUGINS'] ?? '') === '1' && str_starts_with((string)$env['HOME'], DATA_DIR . '/video-dl/tmp/') && !isset($env['USER']) && (glob(DATA_DIR . '/video-dl/tmp/*') ?: []) === [], 'eigene Umgebung im Wegwerf-Ordner, danach entfernt');
// Liste pflegen
t(err(fn() => vd_channel_add($u($SU), 'UCabcdefghijklmnopqrstuv', 'x')) !== '' && err(fn() => vd_channel_add($u($F), 'UCabcdefghijklmnopqrstuv', 'x')) !== '' && vd_channels() === [], 'Liste pflegt nur die Besitzerin');
t(err(fn() => vd_channel_add($u($oid), '@kanal', 'x')) !== '' && err(fn() => vd_channel_add($u($oid), 'UCabcdefghijklmnopqrstuv', '')) !== '', 'nur Kanal-ID, mit Notiz');
$l = vd_channel_add($u($oid), 'https://www.youtube.com/channel/UCabcdefghijklmnopqrstuv', 'Freundin, hat zugestimmt');
t(count($l) === 1 && $l[0]['id'] === 'UCabcdefghijklmnopqrstuv' && $l[0]['at'] > 0 && vd_channel_log()[0]['was'] === 'eingetragen', 'Eintrag mit Datum und Notiz, in der eigenen Änderungsliste');
$wipe(); $i3 = $add($F, $yt('kkkkkkkkkkk')); vd_run();
t($row($i3)['status'] === 'fertig', 'Kanal auf der Liste: geladen');
vd_channel_del($u($oid), 'UCabcdefghijklmnopqrstuv');
t(vd_channels() === [] && vd_channel_log()[0]['was'] === 'entfernt', 'Eintrag entfernt, ebenfalls festgehalten');
$wipe(); $rules([]);
$i = $add($oid, $yt('nnnnnnnnnnn')); vd_run();
t($row($i)['status'] === 'fertig', 'Besitzerin: ohne Lizenz und ohne Liste geladen');
// für alle gleich: Alter, Live, nicht öffentlich, Anmeldung
$wipe();
$rules(['age11111111' => ['meta' => ['age_limit' => 18]], 'live1111111' => ['meta' => ['live_status' => 'is_live', 'is_live' => true]], 'priv1111111' => ['meta' => ['availability' => 'subscriber_only']],
    '999' => ['err' => 'ERROR: [twitch:vod] 999: You must be logged into an account that has access to this subscriber-only content <script>'], '888' => ['err' => 'ERROR: irgendwas /etc/passwd <b>']]);
$ids = [$add($oid, $yt('age11111111')), $add($oid, $yt('live1111111')), $add($oid, $yt('priv1111111')), $add($G, 'https://www.twitch.tv/videos/999'), $add($G, 'https://www.twitch.tv/videos/888')];
vd_run();
t(str_contains($row($ids[0])['fehler'], 'Altersbeschränkt') && str_contains($row($ids[1])['fehler'], 'Live') && str_contains($row($ids[2])['fehler'], 'nicht öffentlich'), 'auch für die Besitzerin: keine Altersschranke, kein Live, nur öffentlich');
t($row($ids[3])['fehler'] === 'Nur für Abonnenten – das lässt sich nicht laden.' && $row($ids[4])['fehler'] === 'Laden fehlgeschlagen.' && $downloads() === '', 'Fehler von yt-dlp werden übersetzt, nie weitergereicht');
// Ton, Twitch, echter Inhalt
$wipe(); $rules(['777' => ['file' => 'html']]);
$i = $add($G, 'https://clips.twitch.tv/TonClip', ['qual' => 'ton']); $j = $add($G, 'https://www.twitch.tv/videos/777'); vd_run();
t($row($i)['status'] === 'fertig' && str_ends_with($row($i)['datei'], '.mp3'), 'Nur Ton: MP3');
t($row($j)['status'] === 'fehler' && $row($j)['fehler'] === 'Keine Video- oder Tondatei.', 'echter Inhaltstyp wird geprüft');

// ---------- Nur Ton: MP3 mit Titel und Kanal, Original ohne Umwandlung, Dateiname mit Titel
t(vd_title_name('Über „alles“: <Lied> / Teil*2? [HD]', 'youtube', 'dQw4w9WgXcQ', 'mp3') === 'Über alles Lied Teil 2 HD [dQw4w9WgXcQ].mp3', 'Titel bereinigt (Umlaute bleiben)');
$fall = 'youtube_dQw4w9WgXcQ.mp3';
t(vd_title_name('', 'youtube', 'dQw4w9WgXcQ', 'mp3') === $fall && vd_title_name('🔥🔥 ///', 'youtube', 'dQw4w9WgXcQ', 'mp3') === $fall && vd_title_name(str_repeat('a', 101), 'youtube', 'dQw4w9WgXcQ', 'mp3') === $fall
    && vd_title_name('CON', 'youtube', 'dQw4w9WgXcQ', 'mp3') === $fall && vd_title_name("\xff\xfe", 'youtube', 'dQw4w9WgXcQ', 'mp3') === $fall && vd_title_name(str_repeat('a', 100), 'youtube', 'dQw4w9WgXcQ', 'mp3') !== $fall, 'leer, nur Zeichen, zu lang, reserviert, kaputt: Rückfall auf <quelle>_<ID>');
t(!preg_match('#[/\\\\]|^\.#', vd_title_name('../../etc/passwd', 'youtube', 'dQw4w9WgXcQ', 'mp3')), 'nie ein Pfad');
$wipe(); $rules(['mp300000001' => ['meta' => ['title' => 'Mein Lied: "Füchse" & mehr']], 'mp300000002' => ['file' => 'opus', 'meta' => ['title' => 'Original']], 'mp300000003' => ['file' => 'm4a']]);
$i = $add($oid, $yt('mp300000001'), ['qual' => 'ton']); $j = $add($oid, $yt('mp300000002'), ['qual' => 'tonorig']); $k = $add($oid, $yt('mp300000003'), ['qual' => 'ton']);
$v = $add($oid, $yt('mp300000001'), ['qual' => 'best']);
vd_run();
t($row($i)['name'] === 'Mein Lied Füchse mehr [mp300000001].mp3' && str_ends_with($row($i)['datei'], '.mp3'), 'MP3 heißt „Titel [ID].mp3“');
t($row($j)['status'] === 'fertig' && $row($j)['name'] === 'Original [mp300000002].opus', 'Original: Opus bleibt Opus');
t($row($k)['status'] === 'fehler' && $row($k)['fehler'] === 'Umwandeln fehlgeschlagen (ffmpeg).', 'keine MP3 herausgekommen: Fehler statt falscher Datei');
t($row($v)['name'] === 'youtube_mp300000001.mp4', 'Videos ohne Titel im Namen');
$h = implode("\n", vd_serve($u($oid), $i)['headers']);
t(str_contains($h, 'filename="youtube_mp300000001.mp3"') && str_contains($h, "filename*=UTF-8''" . rawurlencode('Mein Lied Füchse mehr [mp300000001].mp3')) && str_contains($h, 'audio/mpeg'), 'Abruf: Titel als UTF-8-Name, ASCII-Rückfall');
$log = array_values(array_filter(array_map(fn($l) => json_decode($l, true), file($stub . '/log', FILE_IGNORE_NEW_LINES)), fn($a) => !in_array('-J', $a, true)));
$mp3 = $log[0]; $orig = $log[1];
t($mp3[array_search('--audio-format', $mp3, true) + 1] === 'mp3' && $mp3[array_search('--audio-quality', $mp3, true) + 1] === '0' && in_array('--embed-metadata', $mp3, true) && in_array('-x', $mp3, true), 'MP3: beste VBR-Qualität, ID3-Angaben');
t($orig[array_search('--audio-format', $orig, true) + 1] === 'best' && !in_array('--embed-metadata', $orig, true), 'Original: ohne Umwandlung');

// ---------- Recht während des Laufs
$wipe(); $rules([]);
$i = $add($G, 'https://www.twitch.tv/videos/1');
uperm_revoke($u($oid), $G, 'media.dl_twitch', $web);
vd_run();
t($row($i)['status'] === 'fehler' && $row($i)['fehler'] === VD_DENIED && $downloads() === '', 'vor dem Laden entzogen: nichts geladen');
uperm_grant($u($oid), $G, 'media.dl_twitch', null, '', $web);
$wipe(); $rules(['555' => ['hook' => 'site_db()->exec("DELETE FROM user_permissions WHERE permission = \'media.dl_twitch\'");', 'sleep' => 1]]);
$i = $add($G, 'https://www.twitch.tv/videos/555'); vd_run();
t($row($i)['status'] === 'fehler' && $row($i)['fehler'] === VD_DENIED && $row($i)['datei'] === '' && (glob(DATA_DIR . '/video-dl/dateien/*') ?: []) !== null, 'während des Ladens entzogen: nichts bereitgelegt');
uperm_grant($u($oid), $G, 'media.dl_twitch', null, '', $web);
$wipe(); $rules(['444' => ['hook' => 'site_db()->exec("UPDATE video_dl SET status = \'weg\'");', 'sleep' => 30]]);
$i = $add($G, 'https://www.twitch.tv/videos/444'); $z = microtime(true); vd_run();
t($row($i)['status'] === 'weg' && microtime(true) - $z < 20, 'Abbrechen beendet den laufenden Prozess');

// ---------- Größe, Platz, ohne Programm
$wipe(); $rules(['333' => ['size' => 5000]]);
$GLOBALS['__vd_max'] = 3000;
$i = $add($G, 'https://www.twitch.tv/videos/333'); vd_run();
t($row($i)['status'] === 'fehler' && str_contains($row($i)['fehler'], 'größer'), 'zu große Datei abgelehnt');
$wipe(); $rules(['333' => ['meta' => ['filesize' => 999999]]]);
$i = $add($G, 'https://www.twitch.tv/videos/333'); vd_run();
t($row($i)['status'] === 'fehler' && $downloads() === '', 'laut Angaben zu groß: gar nicht erst geladen');
unset($GLOBALS['__vd_max']);
t(vd_max(false) === 2147483648 && vd_max(true) === 21474836480, '2 GB je Datei, Besitzerin 20 GB');
$wipe(); $rules([]); $GLOBALS['__vd_free'] = 500000000;
$i = $add($G, 'https://www.twitch.tv/videos/1'); vd_run();
t($row($i)['status'] === 'neu' && str_contains($row($i)['fehler'], 'wenig Platz') && $downloads() === '', 'zu wenig Platz: wartet');
unset($GLOBALS['__vd_free']);
$GLOBALS['__vd_ytdlp'] = [$tmp . '/gibt-es-nicht'];
vd_run(); t($row($i)['status'] === 'neu' && $row($i)['fehler'] === VD_NOT_READY, 'ohne yt-dlp: ruhiger Hinweis, Auftrag bleibt');
t(str_contains(vd_side_html($u($G)), 'noch nicht eingerichtet'), 'Kasten sagt es auch');
$GLOBALS['__vd_ytdlp'] = [PHP_BINARY, $stub . '/yt.php'];
$db->prepare("UPDATE video_dl SET status = 'laedt' WHERE id = ?")->execute([$i]); vd_run();
t($row($i)['status'] === 'fertig', 'abgebrochener Lauf wird wiederholt');

// ---------- Grenzen
$wipe(); uperm_grant($u($oid), $F, 'media.dl_youtube', null, '', $web);
for ($k = 0; $k < 5; $k++) $add($F, $yt('lim0000000' . $k));
t(str_contains(err(fn() => vd_add($u($F), ['url' => $yt('lim00000009')])), '5 offene'), 'höchstens 5 offene');
for ($k = 0; $k < 8; $k++) $add($oid, $yt('own0000000' . $k));
t((int)$db->query("SELECT COUNT(*) FROM video_dl WHERE user_id = $oid")->fetchColumn() === 8, 'Besitzerin: ohne Mengengrenze');
$db->exec("UPDATE video_dl SET status = 'weg' WHERE user_id = $F");
for ($k = 0; $k < 15; $k++) { $x = $add($F, $yt('tag000000' . str_pad((string)$k, 2, '0'))); vd_delete($F, $x); }
t(str_contains(err(fn() => vd_add($u($F), ['url' => $yt('lim00000009')])), '20 Downloads'), 'höchstens 20 je Tag (Löschen setzt nichts zurück)');
$wipe();
$db->prepare("INSERT INTO video_dl (user_id, quelle, vid, status, datei, bytes, created, done) VALUES (?, 'youtube', 'x', 'fertig', '1-0000000000000000.mp4', ?, ?, ?)")->execute([$F, VD_MAX_LYING, time() - 90000, time()]);
t(str_contains(err(fn() => vd_add($u($F), ['url' => $yt('lim00000009')])), 'liegen schon'), 'höchstens 10 GB liegend');

// ---------- Dateien ausliefern
$wipe(); $rules([]);
$i = $add($F, $yt('ccccccccccc')); $rules(['ccccccccccc' => ['meta' => ['license' => 'Creative Commons']]]); vd_run();
$s = vd_serve($u($F), $i);
$h = implode("\n", $s['headers'] ?? []);
t($s !== null && $s['code'] === 200 && str_contains($h, 'attachment; filename="youtube_ccccccccccc.mp4"') && str_contains($h, 'nosniff') && str_contains($h, 'Content-Type: video/mp4') && $s['len'] === filesize($s['file']), 'eigene Datei: attachment, nosniff');
t(str_starts_with($s['file'], DATA_DIR . '/video-dl/dateien/') && is_file(DATA_DIR . '/video-dl/.htaccess'), 'liegt unter data/ (nie direkt abrufbar)');
$r = vd_serve($u($F), $i, 'bytes=10-19');
t($r['code'] === 206 && $r['start'] === 10 && $r['len'] === 10 && vd_serve($u($F), $i, 'bytes=999999-')['code'] === 416 && vd_serve($u($F), $i, 'bytes=-5')['len'] === 5, 'Range: 206, 416, Ende');
t(vd_serve($u($G), $i) === null && vd_serve($u($oid), $i) === null && vd_serve($u($SU), $i) === null && vd_serve(null, $i) === null, 'fremde Datei: niemand, auch nicht Besitzerin oder RootAdmin');
t(vd_delete($G, $i) === false && vd_serve($u($F), $i) !== null, 'fremdes Löschen wirkt nicht');
$live = vd_live($u($F))['live'][0];
t($live['name'] === 'youtube_ccccccccccc.mp4' && $live['holen'] === 'medien.php?vdl=' . $i && !str_contains(json_encode($live), 'dateien'), 'Live-Zeile mit Abruf-Adresse, ohne internen Namen');
uperm_revoke($u($oid), $F, 'media.dl_youtube', $web);
t(vd_serve($u($F), $i) === null && vd_live($u($F)) === ['live' => [], 'offen' => 0], 'Recht entzogen: weder Datei noch Zeilen');
uperm_grant($u($oid), $F, 'media.dl_youtube', null, '', $web);
$f = vd_serve($u($F), $i)['file'];
$db->prepare('UPDATE video_dl SET done = ? WHERE id = ?')->execute([time() - VD_FILE_TTL - 5, $i]);
t(vd_serve($u($F), $i) === null, 'nach 24 Stunden nicht mehr abrufbar');
vd_cleanup();
t(!is_file($f) && $row($i)['status'] === 'weg', '… und gelöscht');
$i = $add($F, $yt('ccccccccccc')); vd_run(); $f = vd_serve($u($F), $i)['file'];
t(vd_delete($F, $i) && !is_file($f) && vd_serve($u($F), $i) === null, 'Knopf „Löschen“');

// ---------- Playlist (nur Besitzerin)
$wipe(); $rules(['PLabcdefgh12' => ['entries' => ['pl000000001', 'pl000000002', 'pl000000001', '../x', 'pl000000003']]]);
vd_add($u($oid), ['url' => 'https://www.youtube.com/playlist?list=PLabcdefgh12', 'qual' => 'uhd']);
vd_run();
$rows = $db->query("SELECT vid, art, qual, status FROM video_dl ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
t(count($rows) === 3 && array_column($rows, 'art') === ['video', 'video', 'video'] && array_column($rows, 'status') === ['fertig', 'fertig', 'fertig'] && $rows[0]['qual'] === 'uhd', 'Playlist: einzelne Einträge, ungültige und doppelte fallen weg');
$log = (string)file_get_contents($stub . '/log');
t(str_contains($log, '"--playlist-end","200"') && str_contains($log, 'height<=?2160'), 'höchstens 200 je Auftrag, 4K-Auswahl');

// ---------- Speicher-Ziel (nur Besitzerin)
$srv = '/usr/lib/openssh/sftp-server';
if (is_executable($srv)) {
    $wipe(); $rules([]); $box = $tmp . '/box';
    $GLOBALS['__ma_sftp_direct'] = $srv; $GLOBALS['__ma_sftp_cwd'] = $box;
    t(err(fn() => vd_add($u($oid), ['url' => $yt('box00000001'), 'ziel' => 'speicher'])) !== '', 'ohne verbundenen Speicher abgelehnt');
    ma_cfg_store(['uid' => $oid, 'host' => 'u1-sub1.your-storagebox.de', 'user' => 'u1-sub1', 'pw' => crypto_encrypt('medien_ablage', 'x'), 'known' => 'x', 'ok' => 1, 'msg' => '', 'wait' => '', 'at' => time()]);
    $i = $add($oid, $yt('box00000001'), ['ziel' => 'speicher']);
    $j = $add($oid, $yt('box00000002'), ['ziel' => 'speicher', 'ordner' => 'Füchse']);
    $k = $add($oid, $yt('box00000002'), ['ziel' => 'speicher', 'ordner' => 'Fuchse']);
    t($k !== $j, '„Füchse“ und „Fuchse“ sind zwei Ordner (auch auf MariaDB)');
    file_put_contents($box . '/.gnvd-999.teil', 'Rest');
    vd_run();
    t($row($i)['status'] === 'fertig' && is_file($box . '/youtube_box00000001.mp4') && is_file($box . '/Füchse/youtube_box00000002.mp4') && is_file($box . '/Fuchse/youtube_box00000002.mp4') && !glob($box . '/{,.}*.teil', GLOB_BRACE), 'auf die Box gelegt (Haupt- und Unterordner), Reste entfernt');
    t($row($i)['datei'] === '' || vd_serve($u($oid), $i) === null, 'Speicher-Ziel bietet keinen Abruf an');
    $wipe(); $rules(['box00000009' => ['meta' => ['title' => 'Füchse singen']]]);
    $i = $add($oid, $yt('box00000009'), ['ziel' => 'speicher', 'qual' => 'ton']); vd_run();
    t($row($i)['status'] === 'fertig' && is_file($box . '/Füchse singen [box00000009].mp3') && !glob($box . '/{,.}*.teil', GLOB_BRACE), 'MP3 mit Titel auf die Box (eckige Klammern, Umlaute)');
    $wipe(); $rules(['box00000009' => ['meta' => ['title' => 'Neuer Titel']]]);
    $i = $add($oid, $yt('box00000009'), ['ziel' => 'speicher', 'qual' => 'ton']); vd_run();
    t($row($i)['status'] === 'da' && $downloads() === '', 'MP3 schon da (auch unter anderem Titel): nicht noch einmal');
    $wipe(); $rules([]);
    $i = $add($oid, $yt('box00000001'), ['ziel' => 'speicher']); vd_run();
    t($row($i)['status'] === 'da' && $downloads() === '', 'liegt schon dort: nicht noch einmal geladen, nie überschrieben');
    $db->prepare("INSERT INTO video_dl (user_id, quelle, vid, ziel, status, created) VALUES (?, 'youtube', 'box00000003', 'speicher', 'neu', ?)")->execute([$F, time()]);
    $i = $last(); vd_run();
    t($row($i)['status'] === 'fehler' && !is_file($box . '/youtube_box00000003.mp4') && $downloads() === '', 'fremdes Konto kommt nie an die Box (auch bei manipulierter Zeile)');
    ma_cfg_store([]);
    unset($GLOBALS['__ma_sftp_direct'], $GLOBALS['__ma_sftp_cwd']);
}

// ---------- Seite über den eingebauten Server
$wipe(); $rules([]);
$gi = $add($G, 'https://www.twitch.tv/videos/1'); vd_run();
$H = auth_create('vdh' . $tag, 'Test-Passwort-123!', $member, 'Hans');
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if ($u !== "/medien.php") { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3']);
for ($k = 0; $k < 50 && !@fsockopen('127.0.0.1', $port); $k++) usleep(100000);
function req(string $path, string $jar = '', $post = null): array {
    global $port;
    $hdr = ['Origin: http://127.0.0.1:' . $port, 'Accept: application/json, text/html'];
    if ($post !== null) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '']);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch);
    if ($post === null && $r === '') { fwrite(STDERR, 'Verbindung ' . $path . ': ' . curl_error($ch) . "\n"); $r = (string)curl_exec($ch); }   // Testserver hat die Verbindung verloren: einmal wiederholen
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (int $id) use ($tmp) { $jar = $tmp . '/jar_' . $id; req('/__testlogin/' . $id, $jar); return $jar; };
$marks = '/vdl|video-dl|Video-Downloader|media\.dl_/i';
try {
    $jO = $login($oid); $jG = $login($G); $jH = $login($H);
    set_setting('media_mode_' . $G, 'sfw'); set_setting('media_mode_' . $oid, 'sfw');
    $o = req('/medien.php', $jO)['body'];
    t(str_contains($o, 'id="vdlBox"') && str_contains($o, 'Nur für dich privat') && str_contains($o, 'id="vdlChannels"') && str_contains($o, 'value="uhd"') && str_contains($o, 'value="speicher"') && str_contains($o, 'US-Anbieter'), 'Besitzerin: Kasten mit Hinweis, 4K, Speicher-Ziel, Kanal-Karte');
    $f = req('/medien.php', $jG)['body'];
    $box = preg_match('#<section[^>]+id="vdlBox".*?</section>#s', $f, $m) ? $m[0] : '';
    t($box !== '' && !str_contains($box, 'YouTube') && !str_contains($box, 'speicher') && !str_contains($box, 'uhd') && !str_contains($box, 'privat') && !str_contains($f, 'vdlChannels') && !str_contains($f, 'mdaBar'), 'Freund mit Twitch: nur Twitch, kein Speicher, keine Kanal-Liste');
    foreach ([['ohne Recht', $jH], ['Gast', '']] as [$who, $jar]) {
        $r = req('/medien.php', $jar);
        $h = (string)preg_replace('/[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/', '', $r['body']);   // zufälliges Formular-Token (43 Zeichen) kann „vdl“ enthalten
        t($r['code'] === 200 && str_contains($h, 'id="mdTitle"'), "$who: Seite vollständig geladen (Code {$r['code']}, " . strlen($h) . ' Zeichen)');
        t(!preg_match($marks, $h, $hit), "$who: nichts davon im HTML" . (isset($hit[0]) ? ' – gefunden: ' . $hit[0] : ''));
        foreach (['vdl_add', 'vdl_status', 'vdl_delete', 'vdl_channel_add'] as $act) {
            $x = req('/medien.php', $jar, ['act' => $act, 'url' => 'https://www.twitch.tv/videos/1', 'id' => $gi]); $y = req('/medien.php', $jar, ['act' => 'gibt_es_nicht']);
            t($x['code'] === $y['code'] && $x['body'] === $y['body'], "$who: $act wie eine unbekannte Aktion");
        }
        $x = req('/medien.php?vdl=' . $gi, $jar);
        t(!str_contains(strtolower($x['head']), 'content-disposition') && !str_contains($x['body'], 'ftyp'), "$who: keine fremde Datei");
    }
    $x = req('/medien.php', $jG, ['act' => 'vdl_channel_add', 'kanal' => 'UCabcdefghijklmnopqrstuv', 'notiz' => 'x']);
    t(str_contains($x['body'], 'Unbekannte Aktion.') && vd_channels() === [], 'Freund kann die Kanal-Liste nicht ändern');
    $x = req('/medien.php?vdl=' . $gi, $jG);
    t($x['code'] === 200 && stripos($x['head'], 'Content-Disposition: attachment; filename="twitch_1.mp4"') !== false && stripos($x['head'], 'nosniff') !== false && str_contains($x['body'], 'ftyp'), 'eigene Datei über die Seite');
    $x = json_decode(req('/medien.php', $jG, ['act' => 'vdl_add', 'url' => 'https://www.twitch.tv/videos/2'])['body'], true);
    t(($x['neu'] ?? false) === true && $x['stand']['offen'] === 1, 'einreihen über die Seite');
    // NSFW-Modus: nichts, auch nicht für die Besitzerin
    require_once $root . '/inc/modules/vrchat.php'; require_once $root . '/inc/modules/nexusacct.php';
    $vid = 'usr_' . substr(md5('o' . $oid), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$oid, $vid, 'O', '', time()]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, 'O', time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
    set_setting('discord_nsfw_off', '');
    set_setting('nsfw_age_' . $oid, date('c')); set_setting('media_mode_' . $oid, 'nsfw');
    $o = (string)preg_replace('/[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/', '', req('/medien.php', $jO)['body']);
    $x = req('/medien.php', $jO, ['act' => 'vdl_status'])['body']; $y = req('/medien.php', $jO, ['act' => 'gibt_es_nicht'])['body'];
    t($o !== '' && !preg_match($marks, $o, $hit), 'zweiter Modus: nichts davon im HTML' . (isset($hit[0]) ? ' – gefunden: ' . substr($o, max(0, strpos($o, $hit[0]) - 60), 130) : ' (' . strlen($o) . ')'));
    t($x === $y, 'zweiter Modus: Aktion wie unbekannt' . ($x === $y ? '' : ' – ' . substr($x, 0, 150) . ' / ' . substr($y, 0, 150)));
    set_setting('media_mode_' . $oid, 'sfw');
} finally {
    proc_terminate($proc);
}
require_once $root . '/inc/core/viewonly.php';
$w = true; foreach (['vdl_add', 'vdl_delete', 'vdl_status', 'vdl_channel_add', 'vdl_channel_del'] as $act) $w = $w && !vo_allowed('medien.php', $act, ['act' => $act], []);
t($w, '„Ansicht als Rolle“: alle Aktionen gesperrt');

// ====================================================== Nachbesserungen der Prüfung
$logs = function () use ($db) {   // alle Protokoll-Tabellen als Text
    $out = '';
    foreach (db_tables($db) as $tb) if (preg_match('/log|audit|event/i', $tb)) $out .= json_encode($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
    return $out;
};
$secret = '/media\.dl_|Video-Downloader|video_dl|GhostSearch|search\.use|UCabcdefghij|dQw4w9WgXcQ|logtest0001/i';

// 1a Wörterbuch, 1b Lizenzseite
t(!preg_match('/Video-Downloader|YouTube-Recht|media\.dl_/', (string)file_get_contents($root . '/assets/js/site-dict.js')), 'site-dict.js verrät nichts');
$i18n = vd_i18n();
t(($i18n['en']['Kanäle mit Erlaubnis'] ?? '') !== '' && str_contains(vd_assets_html($u($oid)), '"i18n"') && vd_assets_html($u($H = auth_create('vdx' . $tag, 'Test-Passwort-123!', $member, 'X'))) === '', 'Übersetzungen nur im Datenblock hinter dem Recht');
$tp = (string)file_get_contents($root . '/inc/data/third-party.json');
t(!preg_match('/video_dl|Video-Downloader|GhostMedia \(Video|Video-Downloader/i', $tp) && str_contains($tp, 'Deno 2.9.10'), 'Lizenzliste nennt nur den Bot-Ausweichweg');

// 1c Protokolle
$wipe(); $rules([]);
$before = $logs();
$add($oid, $yt('logtest0001')); vd_run();
t($logs() === $before, 'Aufträge stehen in keinem Protokoll');
$_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['SCRIPT_NAME'] = '/admin.php'; $_POST = ['action' => 'up_add', 'tab' => 'users'];
uperm_grant($u($oid), $H, 'grauzone.gruppe', null, '', $web);   // Grauzone: für andere nur mit Grauzonen-Gruppe
uperm_grant($u($oid), $H, 'media.dl_youtube', null, '', $web);
uperm_revoke($u($oid), $H, 'media.dl_youtube', $web);
uperm_grant($u($oid), $H, 'search.use', null, '', $web);
err(fn() => uperm_grant($u($SU), $H, 'media.dl_twitch', null, '', $web));
unset($_SERVER['REQUEST_METHOD']); $_SERVER['SCRIPT_NAME'] = '/x.php'; $_POST = [];
vd_channel_add($u($oid), 'UCabcdefghijklmnopqrstuv', 'geheim'); vd_channel_del($u($oid), 'UCabcdefghijklmnopqrstuv');
$all = $logs();
t(!preg_match($secret, $all, $m) && str_contains($all, 'Einzelrecht ge'), 'Grauzonen-Rechte und Kanal-Liste: im allgemeinen Protokoll nur „Einzelrecht geändert“');
$gl = json_encode(uperm_grey_log(), JSON_UNESCAPED_UNICODE);
t(str_contains($gl, 'media.dl_youtube') && str_contains($gl, 'search.use') && str_contains($gl, '@vdx' . $tag), 'Einzelheiten in der eigenen Liste der Besitzerin');

// 1c/1d Zentrale: andere sehen nichts davon
require_once $root . '/inc/admin/roles_tab.php';
require_once $root . '/inc/admin/debug_tab.php';
uperm_grant($u($oid), $H, 'media.dl_youtube', null, '', $web);
test_2fa_session($SU);
$sS = admin_uperm_section(current_user(), $u($H));
test_2fa_session($oid);
$sO = admin_uperm_section(current_user(), $u($H));
t(str_contains($sS, 'id="einzelrechte"') && !preg_match('/media\.dl_|Video-Downloader|GhostSearch|search\.use|Verlauf \(nur/', $sS) && str_contains($sS, 'Einzelne Rechte (0)'), 'Zentrale, andere: weder Recht noch Anzahl noch Verlauf sichtbar');
t(str_contains($sO, 'Video-Downloader YouTube') && str_contains($sO, 'Verlauf (nur für dich)'), 'Zentrale, Besitzerin: Rechte und eigener Verlauf');
$dbg = function (int $me) use ($u) { $_GET['why'] = 'media.dl_youtube'; ob_start(); admin_debug_view($u($me)); $h = (string)ob_get_clean(); unset($_GET['why']); return $h; };
$dO = $dbg($oid); $dS = $dbg($SU);
t(str_contains($dO, 'media.dl_youtube') && str_contains($dS, 'id="dbg-why"') && !preg_match('/media\.dl_|search\.use|Video-Downloader|GhostSearch/', $dS), 'Debug „Warum?“: unsichtbare Rechte fehlen (auch GhostSearch)');

// 2 Storage Box
$wipe(); $rules([]);
ma_cfg_store(['uid' => $oid, 'host' => 'u1-sub1.your-storagebox.de', 'user' => 'u1-sub1', 'pw' => crypto_encrypt('medien_ablage', 'x'), 'known' => 'x', 'ok' => 1, 'msg' => '', 'wait' => '', 'at' => time()]);
$calls = 0; $mux = [];
$GLOBALS['__ma_sftp'] = function (array $cmds, array $cfg) use (&$calls, &$mux) { $calls++; $mux[] = $cfg['mux'] ?? ''; return ['rc' => 255, 'out' => '', 'err' => 'Permission denied']; };
for ($k = 0; $k < 50; $k++) $add($oid, $yt(sprintf('box%08d', $k)), ['ziel' => 'speicher']);
$fj = $add($G, 'https://www.twitch.tv/videos/42');
vd_run();
$n50 = (int)$db->query("SELECT COUNT(*) FROM video_dl WHERE ziel = 'speicher' AND status = 'neu'")->fetchColumn();
t($calls === 1 && $n50 === 50, '50 Speicher-Aufträge mit „Permission denied“: genau 1 Versuch, alle warten (' . $calls . '/' . $n50 . ')');
t($row($fj)['status'] === 'fertig', 'Auftrag eines Freundes läuft im selben Lauf trotzdem');
t(!ma_connected(ma_cfg()), 'Anmeldefehler: Zugang gilt wie bei der Medien-Ablage als getrennt');
vd_run(); t($calls === 1, 'nächster Lauf: kein weiterer Anmeldeversuch, bis neu getestet');
t($mux === ['video'], '10: eigene wiederverwendbare Verbindung („video“)');
unset($GLOBALS['__ma_sftp']);
file_put_contents($tmp . '/sftpfake', "#!/bin/sh\nprintf '%s\\n' \"\$@\" >> $tmp/argv\n"); chmod($tmp . '/sftpfake', 0755);
$GLOBALS['__ma_sftp_bin'] = $tmp . '/sftpfake';
$l = ['host' => 'u1-sub1.your-storagebox.de', 'user' => 'u1-sub1', 'pass' => 'x', 'known' => 'x'];
ma_sftp(['ls'], $l + ['mux' => true], 10); ma_sftp(['ls'], $l + ['mux' => 'video'], 10);
preg_match_all('/^ControlPath=(.*)$/m', (string)file_get_contents($tmp . '/argv'), $cp);
t(count($cp[1]) === 2 && $cp[1][0] !== $cp[1][1] && str_starts_with(basename($cp[1][1]), 'v-'), '10: ControlPath getrennt von ma_run');
unset($GLOBALS['__ma_sftp_bin']); ma_cfg_store([]);

// 5 Auslieferung, 11 Entzug, 12 gleichzeitige Abrufe
$wipe(); $rules(['big11111111' => ['size' => 2000000]]);
$i = $add($oid, $yt('big11111111')); vd_run();
$s = vd_serve($u($oid), $i); $h = implode("\n", $s['headers']);
preg_match('/^ETag: (.+)$/m', $h, $m); $etag = $m[1] ?? '';
t(str_contains($h, 'X-Accel-Buffering: no') && $etag !== '' && str_contains(implode("\n", vd_serve($u($oid), $i)['headers']), 'ETag: ' . $etag), '5: X-Accel-Buffering: no und fester ETag');
t(vd_serve($u($oid), $i, 'bytes=5-9', $etag)['code'] === 206 && vd_serve($u($oid), $i, 'bytes=5-9', '"alt"')['code'] === 200 && vd_serve($u($oid), $i, 'bytes=5-9', 'Wed, 01 Jan 2020 00:00:00 GMT')['code'] === 200, '5: If-Range wird beachtet');
$got = 0; $GLOBALS['__vd_recheck'] = 0;
$GLOBALS['__vd_sink'] = function (string $d) use (&$got, $db, $i) { $got += strlen($d); $db->prepare("UPDATE video_dl SET status = 'weg' WHERE id = ?")->execute([$i]); };
vd_emit($s, false, fn() => vd_may_still($oid, $i));
t($got > 0 && $got < $s['len'], '11: Entzug bricht den laufenden Abruf ab (' . $got . ' von ' . $s['len'] . ')');
unset($GLOBALS['__vd_sink'], $GLOBALS['__vd_recheck']);
$a1 = vd_slot($F); $a2 = vd_slot($F); $a3 = vd_slot($F);
t($a1 && $a2 && $a3 && vd_slot($F) === null && ($o1 = vd_slot($G)) !== null, '12: höchstens 3 gleichzeitige Abrufe je Konto');
fclose($a1); t(($a4 = vd_slot($F)) !== null, '12: nach dem Ende wieder frei');
foreach ([$a2, $a3, $a4, $o1] as $x) fclose($x);

// 6, 8, 9
$wipe(); $rules(['ccccccccccc' => ['meta' => ['license' => 'Creative Commons Attribution license (reuse allowed)']], 'kkkkkkkkkkk' => ['meta' => ['channel_id' => 'UCabcdefghijklmnopqrstuv']], 'idfalsch111' => ['meta' => ['id' => 'ANDERESVIDE']], '31337' => ['meta' => ['id' => 'v1']]]);
vd_channel_add($u($oid), 'UCabcdefghijklmnopqrstuv', 'x');
$j1 = $add($F, $yt('ccccccccccc')); $j2 = $add($F, $yt('kkkkkkkkkkk')); $j3 = $add($oid, $yt('idfalsch111')); $j4 = $add($G, 'https://www.twitch.tv/videos/31337');
vd_run();
$calls6 = array_values(array_filter(array_map(fn($l) => json_decode($l, true), file($stub . '/log', FILE_IGNORE_NEW_LINES)), fn($a) => !in_array('-J', $a, true)));
$filter = []; foreach ($calls6 as $a) $filter[substr(end($a), -11)] = $a[array_search('--match-filters', $a, true) + 1];
t(count($calls6) === 2 && in_array('--abort-on-unavailable-fragments', $calls6[0], true), '6: --abort-on-unavailable-fragments');
t($filter['ccccccccccc'] === "!is_live & license *= 'Creative Commons'" && $filter['kkkkkkkkkkk'] === "!is_live & channel_id = 'UCabcdefghijklmnopqrstuv'", '9: die Regel wird beim Laden mit --match-filters wiederholt');
t($row($j3)['status'] === 'fehler' && str_contains($row($j3)['fehler'], 'anderes Video') && $row($j4)['status'] === 'fehler' && str_contains($row($j4)['fehler'], 'anderes Video'), '8: Antwort muss zur angefragten ID passen');
vd_channel_del($u($oid), 'UCabcdefghijklmnopqrstuv');
$wipe(); $rules([]); $add($oid, $yt('nnnnnnnnnnn')); vd_run();
t(str_contains((string)file_get_contents($stub . '/log'), '"--match-filters","!is_live"'), '9: Besitzerin ohne Lizenzbedingung');

// 7 Platz vor der Abfrage, Bremse, Pause
$wipe(); $rules([]); $GLOBALS['__vd_free'] = 500000000;
$i = $add($oid, $yt('platz111111')); vd_run();
t($row($i)['status'] === 'neu' && !is_file($stub . '/log'), '7: ohne Grundreserve wird die Quelle gar nicht erst gefragt');
unset($GLOBALS['__vd_free']);
$wipe(); set_setting(VD_SETTING_PAUSE, '{}'); $rules(['youtube' => ['err' => 'ERROR: [youtube] x: HTTP Error 429: Too Many Requests']]);
$y = [$add($oid, $yt('r1111111111')), $add($oid, $yt('r2222222222')), $add($oid, $yt('r3333333333'))];
$tw = $add($G, 'https://www.twitch.tv/videos/5');
vd_run();
$asked = fn() => substr_count((string)@file_get_contents($stub . '/log'), 'watch?v=');
$p = fn() => json_decode(setting(VD_SETTING_PAUSE, '{}'), true)['youtube'] ?? null;
t($asked() === 1 && $row($tw)['status'] === 'fertig', '7: bei 429 ruht nur diese Quelle für den Lauf');
t(array_map(fn($x) => $row($x)['status'], $y) === ['neu', 'neu', 'neu'] && (int)$row($y[0])['versuche'] === 0 && str_contains($row($y[2])['fehler'], 'YouTube bremst gerade – neuer Versuch ab'), '7: Aufträge bleiben „neu“, mit klarem Hinweis');
t(str_contains(vd_live($u($oid))['live'][0]['grund'], 'bremst'), '7: Hinweis steht in der Leiste');
vd_run(); t($asked() === 1, '7: während der Wartezeit keine Anfrage');
$steps = [$p()['bis'] - time()];
for ($k = 0; $k < 7; $k++) { $x = $p(); $x['bis'] = time() - 1; set_setting(VD_SETTING_PAUSE, json_encode(['youtube' => $x])); vd_run(); $steps[] = $p()['bis'] - time(); }
t(abs($steps[0] - 300) < 30 && abs($steps[1] - 900) < 30 && abs($steps[2] - 2700) < 30 && max($steps) <= 21600 && abs(end($steps) - 21600) < 30, '7: Wartezeit wächst, höchstens 6 Stunden (' . implode(',', $steps) . ')');
$x = $p(); $x['bis'] = time() - 1; set_setting(VD_SETTING_PAUSE, json_encode(['youtube' => $x]));
$rules(['youtube' => ['err' => 'ERROR: [youtube] x: Sign in to confirm you’re not a bot.']]); vd_run();
t($p() !== null && $row($y[0])['status'] === 'neu', '7: Bot-Sperre zählt ebenso');
$x = $p(); $x['bis'] = time() - 1; set_setting(VD_SETTING_PAUSE, json_encode(['youtube' => $x])); $rules([]); $pauses = []; vd_run();
t($p() === null && $row($y[2])['status'] === 'fertig', '7: nach Erfolg ist die Bremse zurückgesetzt');
t(count($pauses) === 2 && min($pauses) >= 4 && max($pauses) <= 5, '7: 5 s Pause zwischen zwei Videos derselben Quelle (' . implode(',', $pauses) . ')');
$wipe(); $pauses = []; $add($oid, $yt('s1111111111')); $add($G, 'https://www.twitch.tv/videos/6'); vd_run();
t($pauses === [], '7: verschiedene Quellen ohne Pause');

// 13 Aufräumen zwischen zwei Aufträgen
$wipe(); $rules([]);
$old = $add($G, 'https://www.twitch.tv/videos/7'); vd_run(); $file = vd_serve($u($G), $old)['file'];
$rules(['first111111' => ['hook' => 'site_db()->exec("UPDATE video_dl SET done = 1 WHERE id = ' . $old . '");'], 'second11111' => ['hook' => 'file_put_contents(__DIR__ . "/da", is_file(' . var_export($file, true) . ') ? "ja" : "nein");']]);
$add($oid, $yt('first111111')); $add($oid, $yt('second11111')); vd_run();
t(file_get_contents($stub . '/da') === 'nein', '13: abgelaufene Datei ist schon vor dem nächsten Auftrag weg');

// 15 reihum je Konto
$wipe(); $rules([]); set_setting(VD_SETTING_TURN, '{}');
foreach (['o1111111111', 'o2222222222', 'o3333333333'] as $v) $add($oid, $yt($v));
$add($F, $yt('f1111111111')); $rules(['youtube' => ['meta' => ['license' => 'Creative Commons']]]); vd_run();
preg_match_all('/v=(\w{11})/', $downloads(), $m);
t($m[1] === ['o1111111111', 'f1111111111', 'o2222222222', 'o3333333333'], '15: reihum je Konto, eine Playlist hält niemanden auf (' . implode(' ', $m[1]) . ')');
$wipe(); set_setting(VD_SETTING_TURN, json_encode([$oid => 9, $F => 1]));
$a = $add($oid, $yt('o4444444444')); $b = $add($F, $yt('f2222222222')); $rules(['youtube' => ['meta' => ['license' => 'Creative Commons']]]); vd_run();
preg_match_all('/v=(\w{11})/', $downloads(), $m);
t($m[1] === ['f2222222222', 'o4444444444'], '15: auch über Läufe hinweg ist zuerst dran, wer länger wartete');

// ====================================================== zweite Nachprüfung
// A: Zahl der Einzelrechte
$K = auth_create('vdk' . $tag, 'Test-Passwort-123!', $member, 'Kim');
uperm_grant($u($oid), $K, 'grauzone.gruppe', null, '', $web);   // Grauzone: für andere nur mit Grauzonen-Gruppe
uperm_grant($u($oid), $K, 'media.dl_youtube', null, '', $web); uperm_grant($u($oid), $K, 'search.use', null, '', $web);
$cS = uperm_counts($u($SU)); $cO = uperm_counts($u($oid));
t(($cS[$K] ?? 0) === 0 && ($cO[$K] ?? 0) === 3 && (uperm_counts()[$K] ?? 0) === 0, 'A: RootAdmin sieht 0, Besitzerin 3 (Gruppe + 2 Werkzeuge; ebenso der Filter „einzeln“)');
t(str_contains((string)file_get_contents($root . '/admin.php'), 'uperm_counts($me)'), 'A: die Benutzerliste zählt für die ansehende Person');
// F: unbekannt und unsichtbar gleich
$m1 = err(fn() => uperm_grant($u($SU), $K, 'media.dl_twitch', null, '', $web)); $m2 = err(fn() => uperm_grant($u($SU), $K, 'gibt.es.nicht', null, '', $web));
t($m1 === 'Dieses Recht gibt es nicht.' && $m1 === $m2, 'F: unbekanntes und unsichtbares Recht werden gleich beantwortet');
// D: Konto-Löschung räumt die eigene Liste auf
uperm_grey_logged('Einzelrecht verweigert', '@vdg' . $tag, '+media.dl_youtube', 'vdk' . $tag, 'abgelehnt');
t(str_contains(json_encode(uperm_grey_log()), '@vdk' . $tag), 'D: Einträge vorhanden');
me_delete($u($K), 'vdk' . $tag, 'Test-Passwort-123!');
$gl = uperm_grey_log(); $j = json_encode($gl, JSON_UNESCAPED_UNICODE);
t($u($K) === null && !str_contains($j, 'vdk' . $tag) && str_contains($j, 'geloeschte-' . $K) && str_contains($j, '@vdg' . $tag), 'D: Einträge des Kontos weg, als Auslöser ersetzt, fremde bleiben');

// B: ein Auftrag mit dauerndem 429 blockiert die Quelle nicht
$wipe(); set_setting(VD_SETTING_PAUSE, '{}'); set_setting(VD_SETTING_SPACE, '{}');
$rules(['bbbbbbbbbb1' => ['err' => "ERROR: [youtube] x: HTTP Error 429: Too Many Requests"]]);
$b1 = $add($oid, $yt('bbbbbbbbbb1')); $b2 = $add($oid, $yt('bbbbbbbbbb2'));
$expire = function () { $p = json_decode(setting(VD_SETTING_PAUSE, '{}'), true); foreach ($p as &$x) $x['bis'] = time() - 1; set_setting(VD_SETTING_PAUSE, (string)json_encode((object)$p)); };
for ($k = 0; $k < 8 && $row($b1)['status'] === 'neu'; $k++) { vd_run(); $expire(); }
t($row($b2)['status'] === 'fertig', 'B: der gute Auftrag danach wird fertig');
t($row($b1)['status'] === 'fehler' && (int)$row($b1)['gebremst'] === VD_BRAKE_MAX && str_contains($row($b1)['fehler'], '5-mal gebremst'), 'B: nach 5 Bremsungen gescheitert mit klarem Text');
t(!vd_busy("WARNING: [youtube] HTTP Error 429: Too Many Requests. Retrying (1/3)...\nERROR: [youtube] x: Video unavailable") && vd_busy("WARNING: x\nERROR: [youtube] x: HTTP Error 429"), 'B: nur die ERROR-Zeile zählt');
$wipe(); set_setting(VD_SETTING_PAUSE, '{}'); $rules(['bbbbbbbbbb3' => ['err' => "WARNING: HTTP Error 429. Retrying\nERROR: [youtube] x: Video unavailable"]]);
$b3 = $add($oid, $yt('bbbbbbbbbb3')); vd_run();
t($row($b3)['status'] === 'fehler' && str_contains($row($b3)['fehler'], 'nicht gefunden') && !vd_paused('youtube'), 'B: Warnung mit 429 und anderer Fehler ist kein „bremst“');
t(str_contains(vd_error("ERROR: fragment 5 not found, unable to continue (HTTP Error 404)", 1), 'unvollständig geladen') && str_contains(vd_error("ERROR: unable to download video data: HTTP Error 404", 1), 'nicht gefunden'), 'F: fehlendes Stück heißt „unvollständig geladen“');
// F: Hinweis auch für Aufträge, die während einer Pause dazukommen
set_setting(VD_SETTING_PAUSE, (string)json_encode(['youtube' => ['bis' => time() + 600, 'stufe' => 1]]));
$r = vd_add($u($oid), ['url' => $yt('bbbbbbbbbb4')]);
t(str_contains($row($last())['fehler'], 'bremst gerade') && str_contains($r['msg'], 'bremst gerade'), 'F: neuer Auftrag während der Pause trägt den Hinweis');
set_setting(VD_SETTING_PAUSE, '{}');

// E: Platz zwischen Grundreserve und benötigter Größe
$wipe(); $rules([]); set_setting(VD_SETTING_SPACE, '{}');
$GLOBALS['__vd_free'] = MA_LOCAL_RESERVE + 104857600;
for ($k = 1; $k <= 5; $k++) $add($oid, $yt('eeeeeeeeee' . $k));
vd_run(); vd_run();
$queries = fn() => substr_count((string)@file_get_contents($stub . '/log'), 'watch?v=');
t($queries() === 1 && $downloads() === '', 'E: 5 Aufträge, 2 Läufe: nur 1 Abfrage (' . $queries() . ')');
$w = json_decode(setting(VD_SETTING_SPACE, '{}'), true);
t(abs($w['bis'] - time() - 300) < 30 && str_contains($row($last())['fehler'], 'zu wenig Platz – neuer Versuch ab'), 'E: Wartezeit mit Hinweis an allen wartenden');
$steps = [];
for ($k = 0; $k < 5; $k++) { $w = json_decode(setting(VD_SETTING_SPACE, '{}'), true); set_setting(VD_SETTING_SPACE, (string)json_encode(['bis' => time() - 1] + $w)); vd_run(); $steps[] = json_decode(setting(VD_SETTING_SPACE, '{}'), true)['bis'] - time(); }
t($steps[0] > 550 && $steps[1] > $steps[0] && max($steps) <= VD_SPACE_MAX && end($steps) > 3500 && $queries() === 6, 'E: wachsend bis höchstens 1 h, je Versuch eine Abfrage (' . implode(',', $steps) . ')');
unset($GLOBALS['__vd_free']);
$w = json_decode(setting(VD_SETTING_SPACE, '{}'), true); set_setting(VD_SETTING_SPACE, (string)json_encode(['bis' => time() - 1] + $w)); vd_run();
t((int)$db->query("SELECT COUNT(*) FROM video_dl WHERE status = 'fertig'")->fetchColumn() === 5 && !vd_space_until() && json_decode(setting(VD_SETTING_SPACE, '{}'), true) === [], 'E: mit Platz läuft alles, Wartezeit zurückgesetzt');

// ---------- Export und Konto-Löschung
$wipe(); $rules([]);
$gi = $add($G, 'https://www.twitch.tv/videos/1'); vd_run();
$f = vd_serve($u($G), $gi)['file'];
$ex = vd_export($G);
t(count($ex) === 1 && $ex[0]['vid'] === '1' && !isset($ex[0]['datei']) && str_contains(json_encode(me_export($u($G))), 'video_downloads'), 'Export: eigene Aufträge ohne interne Namen');
kl_inhalte(['uid' => $G]);
t(!is_file($f) && (int)$db->query("SELECT COUNT(*) FROM video_dl WHERE user_id = $G")->fetchColumn() === 0, 'Konto-Löschung: Dateien und Einträge weg');

rmrf($tmp);
echo $fails ? "\n$fails von $n Prüfungen fehlgeschlagen ($engine)\n" : "\n✔ $n Prüfungen bestanden ($engine)\n";
exit($fails ? 1 : 0);
