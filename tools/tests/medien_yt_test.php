<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia YouTube (inc/modules/medien_yt.php): Rechte/Gäste/Vorschau, CSRF, Trennung zwischen Konten, Grenzen, Import, Altersfreigabe je
 * Betrachter samt Zwischenspeicher, Sperrliste, Shorts, SponsorBlock, Kontolöschung. Nur Attrappen (GhostSocial API und SponsorBlock werden
 * gestellt, kein Netz), Wegwerf-Ordner bzw. -Datenbank.
 *   php tools/tests/medien_yt_test.php      (SQLite)      php tools/ci/my.php tools/tests/medien_yt_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$tmp = sys_get_temp_dir() . '/gnyt-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/medien.php';
require_once $root . '/inc/modules/medien_yt.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/me.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); } catch (NsfwError $e) { return $e->getMessage(); } return ''; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
touch($tmp . '/superusers');
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 39 && !array_diff(['yt_subs', 'yt_blocks', 'yt_channels'], db_tables($db)), 'Migration 39: Tabellen da');

// ---------- Konten
$tag = bin2hex(random_bytes(3));
$mk = function (array $perms) use ($db, $tag) { static $i = 0; $i++; $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['YT' . $i . $tag]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]); return $r; };
$rM = $mk(['media.browse']); $rX = $mk([]);
$O = (int)auth_owner_id() ?: (int)auth_create('yto' . $tag, 'Test-Passwort-123!', 1, 'Olga');   // Besitzerin = ältestes Konto mit Rolle 1
$A = auth_create('yta' . $tag, 'Test-Passwort-123!', $rM, 'Anna');
$B = auth_create('ytb' . $tag, 'Test-Passwort-123!', $rM, 'Ben');
$X = auth_create('ytx' . $tag, 'Test-Passwort-123!', $rX, 'Xaver');
t($O > 0 && $O === (int)auth_owner_id() && $A !== $O, 'Testaufbau: Besitzer-Konto getrennt');

// ---------- Attrappen: GhostSocial API und SponsorBlock
$C = fn(string $c) => 'UC' . str_repeat($c, 22);
$vid = fn(string $c, int $i) => str_repeat($c, 10) . $i;
$item = function (string $id, string $ch, array $x = []) {
    return ['id' => $id, 'title' => $x['title'] ?? 'Video ' . $id, 'author' => ['id' => $ch, 'name' => $x['author'] ?? 'Kanal ' . $ch[2]], 'created_at' => $x['at'] ?? '2026-12-01T10:00:00.000Z',
        'platform' => array_filter(['nsfw_known' => $x['known'] ?? true, 'short' => $x['short'] ?? null], fn($v) => $v !== null), 'media' => [['preview' => $x['thumb'] ?? 'https://i.ytimg.com/vi/' . $id . '/hq.jpg']]]
        + (array_key_exists('nsfw', $x) ? ($x['nsfw'] === null ? [] : ['nsfw' => $x['nsfw']]) : ['nsfw' => false]);
};
$feeds = [
    $C('a') => [$item($vid('a', 1), $C('a'), ['at' => '2026-12-05T10:00:00.000Z', 'title' => 'Katzen Backen leicht gemacht']),
        $item($vid('a', 2), $C('a'), ['known' => false, 'title' => 'Ungeprüftes Video', 'thumb' => 'https://i4.ytimg.com/vi/aaaaaaaaaa2/hq.jpg', 'at' => '2026-12-04T10:00:00.000Z']),
        $item($vid('a', 3), $C('a'), ['nsfw' => true]), $item($vid('a', 4), $C('a'), ['title' => 'loli tanz']),
        $item($vid('a', 5), $C('a'), ['short' => true, 'title' => 'Kurz', 'at' => '2026-12-03T10:00:00.000Z']),
        $item($vid('a', 6), $C('a'), ['nsfw' => null, 'title' => 'ohne Angabe', 'at' => '2026-12-02T10:00:00.000Z']),
        $item($vid('a', 7), $C('a'), ['thumb' => 'https://evil.example/x.jpg'])],
    $C('b') => [$item($vid('b', 1), $C('b'), ['at' => '2026-12-06T10:00:00.000Z', 'title' => 'Hunde im Schnee', 'short' => false])],
];
file_put_contents($tmp . '/feeds.json', json_encode($feeds));
file_put_contents($tmp . '/sa.env', "GN_SOCIALAPI_URL='http://127.0.0.1:9999'\nGN_SOCIALAPI_KEY='" . str_repeat('k', 48) . "'\n");
file_put_contents($tmp . '/mock.php', '<?php putenv("GN_SOCIALAPI_ENV=' . $tmp . '/sa.env"); putenv("GN_SOCIALAPI_URL"); putenv("GN_SOCIALAPI_KEY");'
    . ' $GLOBALS["__sa_transport"] = function ($url, $h, $b) { $d = ' . var_export($tmp, true) . '; file_put_contents($d . "/sa.log", $url . "\n", FILE_APPEND);'
    . ' $p = rawurldecode((string)parse_url($url, PHP_URL_PATH)); $f = json_decode(file_get_contents($d . "/feeds.json"), true); $mode = (string)@file_get_contents($d . "/sa.mode");'
    . ' if ($mode === "bremse") return [429, json_encode(["error" => ["code" => "rate_limited"]])];'
    . ' if ($mode === "tag") return [429, json_encode(["error" => ["code" => "budget_exhausted"]])];'
    . ' if (ctype_digit($mode)) return [(int)$mode, "{}"];'
    . ' if ($mode === "jede7") { $c = (int)@file_get_contents($d . "/sa.n") + 1; file_put_contents($d . "/sa.n", (string)$c); if ($c % 7 === 0) return [429, json_encode(["error" => ["code" => "upstream_budget"]])]; return [200, json_encode(["ok" => true, "items" => []])]; }'
    . ' if (preg_match("#^/v1/youtube/feed/(.+)$#", $p, $m)) return isset($f[$m[1]]) ? [200, json_encode(["ok" => true, "items" => $f[$m[1]]])] : [404, "{}"];'
    . ' if ($p === "/v1/youtube/search") return [200, json_encode(["ok" => true, "items" => array_merge(...array_values($f))])];'
    . ' if ($p === "/v1/youtube/user/@kanal") return $mode === "feed" ? [501, "{}"] : [200, json_encode(["ok" => true, "item" => ["id" => "' . $C('h') . '", "name" => "Handle-Kanal"]])];'
    . ' return [404, "{}"]; };'
    . ' $GLOBALS["__net_resolve"] = fn($h) => ["93.184.216.34"];'
    . ' $GLOBALS["__net_http"] = function ($m, $url, $ip, $hd, $b) { $d = ' . var_export($tmp, true) . '; file_put_contents($d . "/net.log", $url . "\n", FILE_APPEND);'
    . ' $s = json_decode((string)@file_get_contents($d . "/sb.json"), true) ?: ["code" => 404, "body" => "Not Found"]; return ["code" => $s["code"], "headers" => ["content-type" => "application/json"], "body" => $s["body"], "error" => ""]; };');
require $tmp . '/mock.php';
require_once $root . '/inc/modules/socialapi.php'; sa_cfg(true);
set_setting('media_youtube_on', '1');
$log = fn(string $f) => (string)@file_get_contents($tmp . '/' . $f);
$age = fn(string $sql) => $db->exec($sql);
$user = fn(int $id) => ['id' => $id, 'active' => 1, 'permissions' => ['media.browse']] + (user_load($id) ?: []);
$ua = user_load($A); $ub = user_load($B); $uo = user_load($O);
$ids = fn(array $r) => array_column($r['posts'], 'id');

// ---------- Abos, Grenzen, Eingaben, Trennung
t(yt_sub_add($A, $C('a'), 'Kanal A') === 'neu' && yt_sub_add($A, $C('a')) === 'da' && yt_sub_add($A, $C('b')) === 'neu', 'Abonnieren: neu / schon da');
t(err(fn() => yt_sub_add($A, 'UCkurz')) !== '' && err(fn() => yt_sub_add($A, $C('a') . "\n")) !== '', 'ungültige Kanal-Kennungen abgelehnt');
t(yt_subs_list($B) === [] && count(yt_subs_list($A)) === 2, 'Trennung: Konto B sieht keine Abos von A');
yt_sub_del($B, $C('a'));
t(count(yt_subs_list($A)) === 2, 'Trennung: B kann Abos von A nicht entfernen');
t(yt_resolve($C('z'))[0] === $C('z') && yt_resolve('https://www.youtube.com/channel/' . $C('z') . '/videos')[0] === $C('z') && yt_resolve('@kanal')[0] === $C('h') && yt_resolve('youtube.com/@kanal?si=x')[0] === $C('h'), 'Eingabe: Kennung, Kanal-Adresse, @handle');
t(err(fn() => yt_resolve('https://evil.example/channel/' . $C('z'))) !== '' && err(fn() => yt_resolve('https://www.youtube.com/c/name')) !== '', 'fremde Adresse und /c/-Adresse abgelehnt');
file_put_contents($tmp . '/sa.mode', 'feed');
t(str_contains(err(fn() => yt_resolve('@kanal')), 'Kanal-Kennung (UC…)'), '@handle ohne API-Schlüssel: klare Meldung');
@unlink($tmp . '/sa.mode');
for ($i = 0, $fill = []; $i < 201; $i++) $fill[] = 'UC' . str_pad((string)$i, 22, 'q', STR_PAD_LEFT);
$r = []; foreach ($fill as $c) $r[] = yt_sub_add($B, $c);
t(count(array_keys($r, 'neu')) === 200 && end($r) === 'voll' && yt_count('yt_subs', $B) === 200, 'höchstens 200 Abos je Konto');
yt_sub_clear($B);
t(yt_count('yt_subs', $B) === 0 && yt_count('yt_subs', $A) === 2, 'Alle löschen trifft nur das eigene Konto');

// ---------- Import / Export
$csv = "Kanal-ID,Kanal-URL,Kanaltitel\r\n" . $C('c') . ",http://www.youtube.com/channel/" . $C('c') . ",\"Name, mit Komma\"\r\n" . $C('c') . ",x,doppelt\r\nkaputt,x,y\r\n\r\n";
$r = yt_import($B, "\xEF\xBB\xBF" . $csv);
t($r === ['neu' => 1, 'da' => 1, 'ungueltig' => 1, 'voll' => 0] && yt_subs_list($B)[0]['name'] === 'Name, mit Komma', 'Takeout-CSV: Kopfzeile, BOM, Komma im Titel; x neu, y schon da, z ungültig');
$opml = '<?xml version="1.0"?><opml version="1.1"><body><outline text="Ordner"><outline title="D &amp; E" type="rss" xmlUrl="https://www.youtube.com/feeds/videos.xml?channel_id=' . $C('d') . '"/>'
    . '<outline xmlUrl="https://example.org/feed"/></outline></body></opml>';
$r = yt_import($B, $opml);
t($r['neu'] === 1 && $r['ungueltig'] === 1 && in_array('D & E', array_column(yt_subs_list($B), 'name'), true), 'OPML: Ordner übersprungen, fremder Feed ungültig');
$xxe = '<?xml version="1.0"?><!DOCTYPE o [<!ENTITY x SYSTEM "file:///etc/passwd">]><opml><body><outline title="&x;" xmlUrl="https://www.youtube.com/feeds/videos.xml?channel_id=' . $C('e') . '"/></body></opml>';
t(err(fn() => yt_import($B, $xxe)) !== '' && err(fn() => yt_import($B, mb_convert_encoding($xxe, 'UTF-16', 'UTF-8'))) !== '' && !in_array($C('e'), array_column(yt_subs_list($B), 'id'), true), 'XXE/DTD (auch als UTF-16) abgelehnt');
t(err(fn() => yt_import($B, str_repeat('a', YT_IMPORT_MAX + 1))) !== '' && err(fn() => yt_import($B, '')) !== '' && err(fn() => yt_import($B, "nur,eine,kopfzeile\n")) !== '' && err(fn() => yt_import($B, "\x89PNG\0\0")) !== '' && err(fn() => yt_import($B, '<html></html>')) !== '', 'zu groß, leer, ohne Kanäle, binär, HTML: abgelehnt');
$start = microtime(true); err(fn() => yt_import($B, '<opml><body><outline ' . str_repeat('a="', 100000) . "\n</body></opml>"));
foreach ([str_repeat('<outline ', 110000), '<outline ' . str_repeat('a', 1000000) . '>', str_repeat('<outline a="', 80000)] as $muell) err(fn() => yt_import($B, '<opml><body>' . $muell));
t(microtime(true) - $start < 5, 'kaputtes OPML: keine Hänger');
$o = yt_opml($B);
yt_sub_clear($B);
t(str_contains($o, 'D &amp; E') && yt_import($B, $o)['neu'] === 2, 'Export als OPML und wieder einlesbar');
yt_sub_clear($B);

// ---------- Abo-Ansicht: Altersfreigabe je Betrachter, Zwischenspeicher, Shorts, Sperrliste
$f = yt_feed($ua, '', 40);
t($ids($f) === [$vid('b', 1), $vid('a', 1)] && $f['offen'] === 0 && $f['hidden'] === 1 && $f['total'] === 2, 'Mitglied: nur bekannte, jugendfreie Videos, nach Datum gemischt; Short ausgeblendet');
t($f['posts'][1]['channel'] === $C('a') && str_starts_with($f['posts'][1]['x_preview'], 'medien.php?img=') && $f['posts'][1]['v_preview'] === $f['posts'][1]['x_preview'], 'Kanal = abgefragter Kanal; Vorschau nur über den eigenen Server');
$cache = (string)$db->query("SELECT items FROM yt_channels WHERE channel_id = '" . $C('a') . "'")->fetchColumn();
t(str_contains($cache, $vid('a', 2)) && str_contains($cache, '"known":false') && !str_contains($cache, $vid('a', 3)) && !str_contains($cache, $vid('a', 4)) && !str_contains($cache, 'evil.example'), 'Zwischenspeicher: Freigabe je Eintrag mitgespeichert; 18+, Sperrwort und fremdes Bild nie');
{
    yt_sub_add($O, $C('a'));
    $uo = user_load($O);
    $fo = yt_feed($uo, '', 40);
    t($ids($fo) === [$vid('a', 1), $vid('a', 2), $vid('a', 6)] && !empty($fo['posts'][1]['unrated']) && empty($fo['posts'][0]['unrated']), 'echte Besitzerin: zusätzlich unbekannte Freigabe, nie 18+ und nie Sperrwörter');
    t(yt_unknown_ok($uo) && !yt_unknown_ok(['preview' => 2] + $uo) && !yt_unknown_ok($ua) && !yt_unknown_ok(null), 'Ausnahme nur echtes Konto, nie „Ansicht als Rolle“, nie andere');
    set_setting('media_owner_filter_' . $O, '1'); $x = yt_feed($uo, '', 40); set_setting('media_owner_filter_' . $O, '0');
    set_setting('discord_nsfw_off', '1'); $y = yt_feed($uo, '', 40); set_setting('discord_nsfw_off', '');
    t($ids($x) === [$vid('a', 1)] && $ids($y) === [$vid('a', 1)], 'Ausnahme aus bei eigenem Inhaltsfilter und bei Not-Aus');
    t($ids(yt_feed($ua, '', 40)) === [$vid('b', 1), $vid('a', 1)], 'danach für Mitglieder unverändert (nichts Ungeprüftes aus dem gemeinsamen Speicher)');
    t($ids(medien_sfw_search($O, 'youtube', $C('a'), 'new', 1, 40)) === [$vid('a', 1), $vid('a', 5)] && !in_array($vid('a', 2), $ids(medien_sfw_search($A, 'youtube', 'katzen', 'new', 1, 40)), true), 'Suche: keine Ausnahme, auch nicht für die Besitzerin');
    yt_sub_clear($O);
}
t(err(fn() => yt_feed($ub, $C('a'), 40)) !== '' && yt_feed($ub, '', 40)['posts'] === [], 'Trennung: B kann die Abo-Ansicht von A nicht über den Kanal-Filter lesen');
t($ids(yt_feed($ua, $C('a'), 40)) === [$vid('a', 1)], 'Filter je Kanal');
t($ids(yt_feed($ua, '', 1)) === [$vid('b', 1)] && yt_feed($ua, '', 1)['more'] === true, '„Mehr laden“');
yt_prefs_save($A, ['shorts' => '0']);
t(in_array($vid('a', 5), $ids(yt_feed($ua, '', 40)), true) && yt_prefs($B)['shorts'] === true, 'Shorts wieder sichtbar; Vorgabe an, je Konto');
yt_prefs_save($A, ['shorts' => '1']);
yt_block_add($A, 'word', '  Katzen   BACKEN ');
$f = yt_feed($ua, '', 40);
t($ids($f) === [$vid('b', 1)] && $f['hidden'] === 2, 'Stichwort (Wortfolge, ohne Groß/Klein) wirkt auf Abos, Zahl der Ausgeblendeten');
yt_block_add($A, 'word', 'Hund');
t($ids(yt_feed($ua, '', 40)) === [$vid('b', 1)], 'nur ganze Wörter („Hund“ trifft „Hunde“ nicht)');
yt_block_add($A, 'word', '.*'  . 'x');
yt_block_add($A, 'channel', $C('b'), 'Kanal B');
t(yt_feed($ua, '', 40)['posts'] === [], 'gesperrter Kanal verschwindet; Regex-Zeichen sind harmlos');
[$p, $w] = yt_hide(medien_sfw_search($A, 'youtube', 'irgendwas', 'new', 1, 40)['posts'], $A);
t($p === [] || !in_array($vid('b', 1), array_column($p, 'id'), true), 'Sperrliste wirkt auf die Suche');
t(yt_blocks($B) === [], 'Trennung: Sperrliste je Konto');
yt_block_del($B, yt_blocks($A)[0]['id']);
t(count(yt_blocks($A)) === 4, 'Trennung: B kann Sperren von A nicht löschen');
t(err(fn() => yt_block_add($A, 'word', 'a')) !== '' && err(fn() => yt_block_add($A, 'word', str_repeat('a', 61))) !== '' && err(fn() => yt_block_add($A, 'word', '!!!')) !== '' && err(fn() => yt_block_add($A, 'channel', 'x')) !== '' && err(fn() => yt_block_add($A, 'regex', 'abc')) !== '', 'Grenzen: 2–60 Zeichen, Kanal-Kennung, Art');
for ($i = 0; $i < 196; $i++) yt_block_add($B, 'word', 'wort' . $i);
for ($i = 196; $i < 200; $i++) yt_block_add($B, 'word', 'wort' . $i);
t(err(fn() => yt_block_add($B, 'word', 'zuviel')) !== '' && yt_count('yt_blocks', $B) === 200, 'höchstens 200 Sperren');
foreach (yt_blocks($A) as $b) yt_block_del($A, $b['id']);

// 3 Stunden gültig, je Anfrage höchstens 6, Fehler stoppt nicht, 10 Minuten Pause, Bremse, Aufräumen
@unlink($tmp . '/sa.log'); yt_feed($ua, '', 40);
t($log('sa.log') === '', 'frischer Zwischenspeicher: kein Abruf (3 h)');
for ($i = 0; $i < 8; $i++) yt_sub_add($B, 'UC' . str_pad((string)$i, 22, 'n', STR_PAD_LEFT));
yt_sub_add($B, $C('b'));
$db->exec("UPDATE yt_channels SET fetched_at = 1 WHERE channel_id = '" . $C('b') . "'");
@unlink($tmp . '/sa.log'); $f = yt_feed($ub, '', 40);
t(substr_count($log('sa.log'), '/v1/youtube/feed/') === 6 && $f['offen'] === 3, 'höchstens 6 Kanäle je Anfrage, Rest als „offen“');
@unlink($tmp . '/sa.log'); $f = yt_feed($ub, '', 40);
t(substr_count($log('sa.log'), '/v1/youtube/feed/') === 3 && $f['offen'] === 0 && $ids($f) !== [] && count(array_filter($f['channels'], fn($c) => $c['fail'])) === 8, 'Fehler einzelner Kanäle stoppt den Rest nicht');
@unlink($tmp . '/sa.log'); yt_feed($ub, '', 40);
t($log('sa.log') === '', 'defekte Kanäle: 10 Minuten Pause');
$db->exec('UPDATE yt_channels SET fail_at = 1, fetched_at = 0'); file_put_contents($tmp . '/sa.mode', 'bremse');
$f = yt_feed($ub, '', 40); @unlink($tmp . '/sa.mode');
t($f['bremse'] === 'kurz' && $f['offen'] === 9 && (int)$db->query('SELECT COUNT(*) FROM yt_channels WHERE fail_at > 1')->fetchColumn() === 0, 'Dienst bremst: Kanäle nicht als defekt markiert');
@unlink($tmp . '/sa.log'); $f = yt_feed($ua, '', 40, false);
t($log('sa.log') === '' && $f['offen'] === 0, 'Vorschau: nur Zwischenspeicher, kein Nachladen');
yt_sub_clear($B);
$db->exec('UPDATE yt_channels SET fail_at = 0, fetched_at = ' . (time() - 8 * 86400));
yt_sweep();
t((int)$db->query('SELECT COUNT(*) FROM yt_channels')->fetchColumn() === 2, 'verwaiste Kanäle (ohne Abo, > 7 Tage) aufgeräumt, abonnierte bleiben');

// ---------- Favoriten behalten den Kanal nur geprüft
$p = yt_feed($ua, '', 40)['posts'][0];
$q = medien_sfw_post_from_input(json_encode($p));
t($q['channel'] === $p['channel'] && !isset(medien_sfw_post_from_input(json_encode(['channel' => '<b>'] + $p))['channel']), 'Favorit: Kanal nur mit gültiger Kennung');

// ---------- SponsorBlock
$v = 'dQw4w9WgXcQ';
$seg = fn(array $s, string $cat = 'sponsor') => ['segment' => $s, 'category' => $cat, 'actionType' => 'skip', 'UUID' => 'u'];
$sb = fn(int $code, $body) => file_put_contents($tmp . '/sb.json', json_encode(['code' => $code, 'body' => is_string($body) ? $body : json_encode($body)]));
$flush = function () use ($tmp) { foreach (glob($tmp . '/data/medien/c_*') ?: [] as $f) unlink($f); };
$sb(200, [['videoID' => 'fremdfremdf', 'segments' => [$seg([1, 2])]], ['videoID' => $v, 'segments' => [$seg([30, 40.5]), $seg([5, 10], 'intro'), $seg([10, 5]), $seg([-1, 5]), $seg(['1', 5]), $seg([1, 999999]), $seg([3]), $seg([50, 60], 'poi_highlight'), ['segment' => 'x', 'category' => 'sponsor']]]]);
@unlink($tmp . '/net.log'); $flush();
$s = yt_segments($v);
t($s === [[5.0, 10.0, 'intro'], [30.0, 40.5, 'sponsor']], 'nur die passende videoID, nur gültige Zahlen und bekannte Kategorien');
$url = trim($log('net.log'));
t(str_starts_with($url, 'https://sponsor.ajay.app/api/skipSegments/' . substr(hash('sha256', $v), 0, 5) . '?categories=') && !str_contains($url, $v) && str_contains(rawurldecode($url), 'actionTypes=["skip"]') && str_contains(rawurldecode($url), '"filler"'), 'Abruf: nur 5 Zeichen der Prüfsumme, nie die Video-Nummer');
yt_segments($v);
t(substr_count($log('net.log'), "\n") === 1, 'zwischengespeichert');
$sb(404, 'Not Found'); $flush(); @unlink($tmp . '/net.log');
t(yt_segments($v) === [] && yt_segments($v) === [] && substr_count($log('net.log'), "\n") === 1, '404 = nichts, auch leer zwischengespeichert');
$sb(500, 'kaputt'); $flush(); $a = yt_segments($v); $sb(200, '{kein json'); $flush(); $b = yt_segments($v); $sb(200, str_repeat(' ', 3 * 1048576)); $flush(); $c = yt_segments($v);
t($a === [] && $b === [] && $c === [], 'Ausfall, kaputte oder zu große Antwort: leer (Video läuft normal)');
$sb(200, [['videoID' => $v, 'segments' => array_map(fn($i) => $seg([$i, $i + 0.5]), range(1, 150))]]); $flush();
t(count(yt_segments($v)) === 100, 'höchstens 100 Stück');
t(yt_segments('../x') === [], 'ungültige Video-Nummer: kein Abruf');
$G = medien_gate($ua); @unlink($tmp . '/net.log'); $flush();
t(yt_api($ua, $G, 'yt_segmente', ['id' => $v])['segments'] === [] && $log('net.log') === '', 'SponsorBlock aus (Vorgabe): kein Abruf');
$sb(200, [['videoID' => $v, 'segments' => [$seg([1, 2]), $seg([3, 4], 'intro')]]]);
yt_prefs_save($A, ['sponsor' => '1']);
t(yt_api($ua, $G, 'yt_segmente', ['id' => $v])['segments'] === [[1.0, 2.0, 'sponsor']], 'an: nur die gewählten Kategorien (Vorgabe Sponsor + Eigenwerbung)');
yt_prefs_save($A, ['cats' => 'intro,quatsch']);
t(yt_prefs($A)['cats'] === ['intro'] && yt_api($ua, $G, 'yt_segmente', ['id' => $v])['segments'] === [[3.0, 4.0, 'intro']], 'Kategorien je Konto');

// ---------- B1: „unbekannte Altersfreigabe“ ist mitsigniert und nur für die Besitzerin
$flush();
file_put_contents($tmp . '/feeds.json', json_encode($feeds));
$db->exec('DELETE FROM yt_channels');
yt_sub_add($O, $C('a')); yt_sub_add($A, $C('a'));
$uo = user_load($O); $ua = user_load($A);
$un = array_values(array_filter(yt_feed($uo, '', 40)['posts'], fn($p) => !empty($p['unrated'])))[0];
$rated = yt_feed($ua, '', 40)['posts'][0];
$js = json_encode($un);
$q = medien_sfw_post_from_input($js);
$strip = $un; unset($strip['unrated']);
t($q['unrated'] === true && err(fn() => medien_sfw_post_from_input(json_encode($strip))) !== '' && err(fn() => medien_sfw_post_from_input(json_encode(['unrated' => true] + $rated))) !== '', 'B1 Signatur: Merkmal weder wegzulassen noch anzuhängen');
t(err(fn() => medien_sfw_fav_toggle($A, $q, $ua)) !== '' && err(fn() => medien_sfw_fav_toggle($A, $q)) !== '' && err(fn() => medien_sfw_fav_toggle($O, $q, ['preview' => 2] + $uo)) !== '', 'B1 merken: nie andere Konten (auch mit fremdem JSON), nie „Ansicht als Rolle“');
t(medien_sfw_fav_toggle($O, $q, $uo) === true && array_column(medien_sfw_favs($O, $uo), 'id') === [$un['id']], 'B1: die Besitzerin darf merken und sieht es');
t(medien_sfw_favs($O) === [] && medien_sfw_favs($O, ['preview' => 2] + $uo) === [], 'B1 Ausgabe: ohne Konto-Angabe und in der Vorschau nie');
set_setting('discord_nsfw_off', '1'); $x = medien_sfw_favs($O, $uo); set_setting('discord_nsfw_off', '');
set_setting('media_owner_filter_' . $O, '1'); $y = medien_sfw_favs($O, $uo); set_setting('media_owner_filter_' . $O, '0');
t($x === [] && $y === [], 'B1 Ausgabe: nie bei Not-Aus oder eigenem Filter');
require_once $root . '/inc/modules/medien_nsfw.php';
t(medien_nsfw_api(['uid' => $O, 'mode' => 'nsfw'], 'favs', [])['posts'] === [], 'B1: auch die Favoriten-Liste im anderen Modus zeigt es ohne Besitzerin-Sitzung nicht');
set_setting('nsfw_favs_' . $A, json_encode([medien_sfw_post_from_input(json_encode($rated)) + ['added' => 1]]));
t(count(medien_sfw_favs($A)) === 1, 'B1: bestehende Favoriten ohne Merkmal unverändert');
t(str_contains((string)file_get_contents($root . '/assets/js/medien-yt.js'), 'if (!histOn() || p.unrated) return;'), 'B1: Browser-Verlauf merkt „unrated“ nie');
yt_sub_clear($O);

// ---------- B2: Kanal-/Streamer-Name ungekürzt gegen die Sperrliste
$long = str_repeat('nett ', 20) . 'loli';
$bad = ['id' => $vid('z', 1), 'title' => 'ok', 'author' => ['id' => $C('z'), 'name' => $long], 'nsfw' => false, 'platform' => ['nsfw_known' => true], 'media' => [['preview' => 'https://i.ytimg.com/vi/x/hq.jpg']]];
t(medien_youtube_raw($bad) === null && medien_youtube_items([$bad]) === [] && medien_youtube_raw(['author' => ['name' => 'Nett']] + $bad) !== null && yt_name($long) === '', 'B2 Suche/Abos: gesperrter Name (hinter Zeichen 80) verwirft den Beitrag');
t(err(fn() => medien_video_post_from_input(['provider' => 'youtube', 'id' => $vid('z', 1), 'url' => 'https://i.ytimg.com/vi/x/hq.jpg', 'title' => 'ok', 'artists' => [$long]])) !== '', 'B2 Eingabe: medien_video_post_from_input');
t(medien_sfw_ok($rated) && !medien_sfw_ok(['artists' => ['loli kanal']] + $rated), 'B2 Endprüfung medien_sfw_ok');
$tw = ['user_login' => 'nett', 'user_name' => 'Nett', 'type' => 'live', 'is_mature' => false, 'title' => 'x', 'thumbnail_url' => 'https://static-cdn.jtvnw.net/a-{width}x{height}.jpg'];
t(count(medien_twitch_items([$tw])) === 1 && medien_twitch_items([['user_name' => 'Loli Fan'] + $tw]) === [] && medien_twitch_items([['user_login' => 'loli_fan'] + $tw]) === [], 'B2 Twitch: Streamer-Name');
$db->prepare("UPDATE yt_channels SET items = ? WHERE channel_id = ?")->execute([json_encode([['id' => $vid('a', 9), 'title' => 'ok', 'thumb' => 'https://i.ytimg.com/vi/x/hq.jpg', 'author' => 'loli kanal', 'channel' => $C('a'), 'created' => '', 'live' => false, 'short' => false, 'nsfw' => false, 'known' => true]]), $C('a')]);
t(!in_array($vid('a', 9), $ids(yt_feed($ua, '', 40)), true), 'B2: auch aus altem Zwischenspeicher nicht');
t(err(fn() => yt_resolve('@loli-fan')) !== '' && err(fn() => medien_youtube_search('@loli-fan')) !== '', 'B2: gesperrtes @handle weder abonnierbar noch suchbar');
$db->prepare("UPDATE yt_subs SET name = 'loli' WHERE user_id = ?")->execute([$A]);
t(yt_subs_list($A)[0]['name'] !== 'loli' && !str_contains(yt_opml($A), 'title="loli"'), 'B2: gespeicherter Name mit Sperrwort wird nie angezeigt/exportiert');

// ---------- B3: Tagesgrenzen, Bremsen, 15 je Kanal, 200 Abos laden durch
yt_sub_clear($A); $db->exec('DELETE FROM yt_channels'); $flush();
yt_sub_add($A, $C('a')); @unlink($tmp . '/sa.log'); yt_feed($ua, '', 40);
t(str_contains($log('sa.log'), 'limit=15'), 'B3: Abos fragen mit limit 15');
$quota = fn(array $u, int $all) => file_put_contents($tmp . '/data/medien/yt_quota.json', json_encode(['d' => date('Y-m-d'), 'all' => $all, 'u' => $u]));
$db->exec('UPDATE yt_channels SET fetched_at = ' . (time() - 4 * 3600));
$quota([$A => YT_LADEN_KONTO], 600); @unlink($tmp . '/sa.log'); $f = yt_feed($ua, '', 40);
t($f['limit'] === 'konto' && $log('sa.log') === '' && $f['posts'] !== [] && str_contains($f['hinweis'], 'deine Nachladungen'), 'B3: Tagesgrenze je Konto – alte Liste und klare Meldung');
$quota([], YT_LADEN_GESAMT); $f = yt_feed($ua, '', 40);
t($f['limit'] === 'gesamt' && $log('sa.log') === '' && str_contains($f['hinweis'], 'gemeinsame Grenze'), 'B3: Gesamtgrenze');
$quota([], 0); file_put_contents($tmp . '/sa.mode', 'tag'); $f = yt_feed($ua, '', 40);
$g = err(fn() => medien_youtube_search('katzen'));
file_put_contents($tmp . '/sa.mode', 'bremse'); $f2 = yt_feed($ua, '', 40); $g2 = err(fn() => medien_youtube_search('katzen')); @unlink($tmp . '/sa.mode');
t($f['bremse'] === 'tag' && str_contains($f['hinweis'], 'Tageskontingent') && $f2['bremse'] === 'kurz' && str_contains($f2['hinweis'], 'kurz') && str_contains($g, 'Tageskontingent') && str_contains($g2, 'Minute'), 'B3: Meldungen unterscheiden kurz gebremst / Tageskontingent');
t((int)json_decode((string)file_get_contents($tmp . '/data/medien/yt_quota.json'), true)['all'] === 0, 'B3: gebremste Abrufe zählen nicht');
// Kanal-Kennung im Suchfeld: gleicher Zähler, Gäste teilen sich eine Grenze, Wiederholung aus dem Zwischenspeicher
$flush(); $quota([], 0); @unlink($tmp . '/sa.log');
$k1 = medien_youtube_search($C('a')); $k2 = medien_youtube_search($C('a')); $k3 = medien_youtube_search($C('b'), $A);
$qd = json_decode((string)file_get_contents($tmp . '/data/medien/yt_quota.json'), true);
t($k1 !== [] && $k1 === $k2 && substr_count($log('sa.log'), 'limit=15') === 2 && !str_contains($log('sa.log'), 'limit=25') && $qd['all'] === 2 && $qd['u'][0] === 1 && $qd['u'][$A] === 1, 'R1: Kanal im Suchfeld zählt mit, limit 15, Wiederholung ohne Abruf');
$flush(); $quota([0 => YT_LADEN_KONTO], 600); @unlink($tmp . '/sa.log'); $g = err(fn() => medien_youtube_search('@irgendwer'));
t(str_contains($g, 'gemeinsame Grenze') && $log('sa.log') === '' && err(fn() => medien_youtube_search($C('a'), $A)) === '', 'R1: Gäste-Grenze stoppt nur Gäste');
$flush(); $quota([], YT_LADEN_GESAMT); @unlink($tmp . '/sa.log');
t(err(fn() => medien_youtube_search($C('a'), $A)) !== '' && $log('sa.log') === '', 'R1: Gesamtgrenze gilt auch im Suchfeld');
$quota([], 0);
yt_sub_clear($A); $db->exec('DELETE FROM yt_channels'); $flush();
for ($i = 0; $i < 200; $i++) yt_sub_add($A, 'UC' . str_pad((string)$i, 22, 'm', STR_PAD_LEFT));
file_put_contents($tmp . '/sa.mode', 'jede7'); @unlink($tmp . '/sa.n');
for ($i = 0, $offen = 1, $brakes = 0; $i < 80 && $offen; $i++) { $f = yt_feed($ua, '', 40); $offen = $f['offen']; if ($f['bremse'] !== '') $brakes++; }
@unlink($tmp . '/sa.mode');
t($offen === 0 && $brakes > 6 && (int)$db->query('SELECT COUNT(*) FROM yt_channels WHERE fetched_at > 0')->fetchColumn() === 200, 'B3: 200 Abos laden trotz Bremsen komplett durch');

// ---------- N4: Störung des eigenen Dienstes markiert keinen Kanal
yt_sub_clear($A); $db->exec('DELETE FROM yt_channels'); $flush(); yt_sub_add($A, $C('a')); yt_sub_add($A, $C('b'));
$ok = true;
foreach (['0', '502', '503', '504'] as $code) {
    file_put_contents($tmp . '/sa.mode', $code); @unlink($tmp . '/sa.log'); $f = yt_feed($ua, '', 40);
    $ok = $ok && substr_count($log('sa.log'), '/v1/youtube/feed/') === 1 && $f['offen'] === 2 && $f['bremse'] === ($code === '503' ? 'kurz' : 'dienst') && (int)$db->query('SELECT COUNT(*) FROM yt_channels')->fetchColumn() === 0;
}
@unlink($tmp . '/sa.mode');
t($ok, 'N4: 0/502/503/504 – Schleife abgebrochen, kein Kanal als defekt markiert');
$flush(); file_put_contents($tmp . '/sa.mode', '502'); @unlink($tmp . '/sa.log'); yt_feed($ua, '', 40); yt_feed($ua, '', 40); @unlink($tmp . '/sa.mode');
t(str_contains($log('sa.log'), $C('a')) && str_contains($log('sa.log'), $C('b')), 'N4: ein hängender Kanal blockiert die anderen nicht');

// ---------- N1: nichts Älteres als 24 h, Aufräumen über cron
$flush(); $db->exec('DELETE FROM yt_channels'); yt_feed($ua, '', 40);
$db->exec('UPDATE yt_channels SET fetched_at = ' . (time() - 90000)); $f = yt_feed($ua, '', 40, false);
t($f['posts'] === [] && count(array_filter($f['channels'], fn($c) => $c['alt'])) === 2, 'N1: älter als 24 h wird nicht ausgegeben, Kanal „nicht aktuell“');
require_once $root . '/inc/core/tasks.php';
$db->exec('UPDATE yt_channels SET fetched_at = ' . (time() - 31 * 86400));
$db->prepare('INSERT INTO yt_channels (channel_id, fail_at) VALUES (?, ?)')->execute([$C('q'), time() - 8 * 86400]);
set_setting('media_youtube_on', '0'); tasks_cleanup(); set_setting('media_youtube_on', '1');
t((int)$db->query('SELECT COUNT(*) FROM yt_channels')->fetchColumn() === 0, 'N1: cron räumt auf (auch bei abgeschalteter Quelle); > 30 Tage immer, auch abonnierte');

// ---------- N3: Import in einem Zug
yt_sub_clear($A);
$rows = "Kanal-ID,x,y\n"; for ($i = 0; $i < 5000; $i++) $rows .= 'UC' . str_pad((string)$i, 22, 'i', STR_PAD_LEFT) . ",x,n\n";
$start = microtime(true); $r = yt_import($A, $rows . $rows);
t($r['neu'] === 200 && $r['voll'] === 4800 && $r['da'] === 5001 - 1 + 0 && $r['ungueltig'] === 1 && microtime(true) - $start < 5, 'N3: eindeutig gesammelt, bei „voll“ Schluss, schnell (' . json_encode($r) . ')');
$G = medien_gate($ua); $m = '';
for ($i = 0; $i < 6 && $m === ''; $i++) $m = err(fn() => yt_api($ua, $G, 'yt_import', ['text' => "h\n" . $C('a') . "\n"]));
t($i === 6 && str_contains($m, 'Importe je Minute'), 'N3: höchstens 5 Importe je Minute und Konto');
yt_sub_clear($A);

// ---------- N5 / N6: SponsorBlock
t(yt_segments_merge([[1.0, 5.0, 'sponsor'], [4.0, 8.0, 'intro'], [8.0, 9.0, 'sponsor'], [12.0, 13.0, 'intro'], [12.2, 12.5, 'sponsor']]) === [[1.0, 9.0, 'sponsor'], [12.0, 13.0, 'intro']], 'N5: überlappende und aneinanderstoßende Stellen zusammengefasst');
$flush(); $sb(200, [['videoID' => $v, 'segments' => [$seg([10, 20]), $seg([20, 30], 'selfpromo')]]]); yt_prefs_save($A, ['sponsor' => '1', 'cats' => 'sponsor,selfpromo']);
@unlink($tmp . '/net.log');
t(yt_api(['preview' => 2] + $ua, $G, 'yt_segmente', ['id' => $v])['segments'] === [] && $log('net.log') === '', 'N6: „Ansicht als Rolle“ löst keinen Abruf aus');
t(yt_api($ua, $G, 'yt_segmente', ['id' => $v])['segments'] === [[10.0, 30.0, 'sponsor']] && yt_api(['preview' => 2] + $ua, $G, 'yt_segmente', ['id' => $v])['segments'] !== [], 'N6: in der Vorschau aus dem Zwischenspeicher; Antwort zusammengefasst');
t(is_file($tmp . '/data/medien/c_' . hash('sha256', 'sbp|' . substr(hash('sha256', $v), 0, 5)) . '.json'), 'N6: Zwischenspeicher nach Prüfsummen-Anfang');
foreach ([429, 500] as $code) {
    $flush(); $sb($code, 'x'); @unlink($tmp . '/net.log'); $a = yt_segments($v); $sb(200, []); $b = yt_segments('aaaaaaaaaaa'); 
    t($a === [] && $b === [] && substr_count($log('net.log'), "\n") === 1, "N6: $code ⇒ 5 Minuten gemeinsame Pause");
}
$flush(); foreach (glob($tmp . '/data/nexuswarn/rate_*') ?: [] as $x) unlink($x);
$sb(404, ''); @unlink($tmp . '/net.log');
for ($i = 0; $i < 40; $i++) yt_segments('v' . str_pad((string)$i, 10, '0', STR_PAD_LEFT), $B);
$n1 = substr_count($log('net.log'), "\n");
yt_segments('w0000000000', $A);
t($n1 <= 30 && $n1 >= 29 && substr_count($log('net.log'), "\n") === $n1 + 1, 'N6: höchstens 30 Abrufe je Minute und Konto');

// ---------- N8
$x = $tmp . '/err.log'; $old = ini_set('error_log', $x);
require_once $root . '/inc/modules/gwfeed.php';
gwf_delete_user($B);
ini_set('error_log', (string)$old);
t(!str_contains((string)@file_get_contents($x), 'PDOException'), 'N8: Löschen ohne GhostStrip-Tabelle ohne Fehlermeldung');
file_put_contents($tmp . '/feeds.json', json_encode($feeds));
$db->exec('DELETE FROM yt_channels'); $flush(); foreach (glob($tmp . '/data/nexuswarn/rate_*') ?: [] as $x) unlink($x);
set_setting('nsfw_favs_' . $A, '[]'); set_setting('nsfw_favs_' . $O, '[]');
yt_prefs_save($A, ['shorts' => '1', 'sponsor' => '0']);
yt_sub_add($A, $C('a')); yt_sub_add($A, $C('b')); yt_sub_add($O, $C('a'));

// ---------- Rechte
t(yt_api($ua, ['mode' => 'nsfw'] + $G, 'yt_list', []) === null, 'im NSFW-Modus gibt es die Aktionen nicht');
t(err(fn() => yt_api(user_load($X), medien_gate(user_load($X)), 'yt_list', [])) !== '', 'ohne media.browse abgelehnt');
set_setting('media_youtube_on', '0');
t(yt_api($ua, $G, 'yt_list', []) === null && !yt_may($G), 'Quelle aus: keine Aktion');
set_setting('media_youtube_on', '1');
require_once $root . '/inc/core/viewonly.php';
$vo = fn(string $a) => vo_allowed('medien.php', $a, ['act' => $a], []);
t($vo('yt_feed') && $vo('yt_list') && $vo('yt_export') && $vo('yt_segmente') && !$vo('yt_sub_add') && !$vo('yt_sub_del') && !$vo('yt_sub_clear') && !$vo('yt_import') && !$vo('yt_block_add') && !$vo('yt_block_del') && !$vo('yt_prefs'), '„Ansicht als Rolle“: nur Lese-Aktionen');

// ---------- Webseite: Gäste, CSRF, HTML
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export($tmp . '/superusers', true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' require ' . var_export($tmp . '/mock.php', true) . ';'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if ($u !== "/medien.php") { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, bool $csrf = true): array {
    global $port;
    $hdr = ['Origin: http://127.0.0.1:' . $port, 'Accept: application/json, text/html'];
    if ($post !== null && $csrf) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '']);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $r, 'json' => (array)json_decode($r, true)];
}
$login = function (int $u) use ($tmp) { $jar = $tmp . '/jar_' . $u; req('/__testlogin/' . $u, $jar); return $jar; };
try {
    $jA = $login($A); $jB = $login($B); $jX = $login($X);
    $YTW = '/ytsubs|ythist|medien-yt|SponsorBlock|yt_|ytSub|Sperrliste|"yt"/';
    $g = req('/medien.php');
    t($g['code'] === 200 && !preg_match($YTW, $g['body']), 'Gast: nichts von den YouTube-Zusätzen im HTML/JS');
    $all = true; foreach (['yt_list', 'yt_feed', 'yt_sub_add', 'yt_import', 'yt_export', 'yt_block_add', 'yt_prefs', 'yt_segmente', 'yt_sub_clear'] as $a) $all = $all && req('/medien.php', '', ['act' => $a, 'channel' => $C('a'), 'confirm' => 1])['code'] === 401;
    t($all, 'Gast: alle Aktionen 401');
    $x = req('/medien.php', $jX);
    t($x['code'] === 200 && !preg_match($YTW, $x['body']) && req('/medien.php', $jX, ['act' => 'yt_list'])['code'] === 400, 'ohne media.browse: nichts im HTML, Aktionen abgelehnt');
    $h = req('/medien.php', $jA)['body'];
    t(str_contains($h, 'data-tab="ytsubs"') && str_contains($h, 'data-tab="ythist"') && str_contains($h, 'assets/js/medien-yt.js') && str_contains($h, 'CC BY-NC-SA 4.0') && !preg_match('/<iframe|youtube-nocookie\.com\/embed/', $h), 'Mitglied: Reiter Abos/Verlauf, Einstellungskarte mit Quellennennung, noch kein Rahmen');
    $x = req('/medien.php', $jA, ['act' => 'yt_sub_add', 'input' => $C('z')], false);
    t($x['code'] === 403 && !in_array($C('z'), array_column(yt_subs_list($A), 'id'), true), 'ohne CSRF abgelehnt');
    $x = req('/medien.php', $jA, ['act' => 'yt_sub_add', 'input' => $C('z')]);
    t($x['code'] === 200 && in_array($C('z'), array_column($x['json']['subs'], 'id'), true), 'mit CSRF: abonniert');
    t(req('/medien.php', $jB, ['act' => 'yt_list'])['json']['subs'] === [], 'Konto B sieht nichts davon');
    $ownerJson = json_encode(array_values(array_filter(req('/medien.php', $login($O), ['act' => 'yt_feed'])['json']['posts'] ?? [], fn($p) => !empty($p['unrated'])))[0] ?? []);
    $x = req('/medien.php', $jA, ['act' => 'fav_toggle', 'post' => $ownerJson]);
    t(str_contains($ownerJson, '"unrated":true') && $x['code'] === 400, 'B1 über die Seite: fremdes „unrated“-JSON lässt sich nicht merken');
    $jO = $login($O);
    t(req('/medien.php', $jO, ['act' => 'fav_toggle', 'post' => $ownerJson])['json']['fav'] === true && count(req('/medien.php', $jO, ['act' => 'favs'])['json']['posts']) === 1
        && str_contains(req('/medien.php', $jO)['body'], 'Du hast 1 Bild gemerkt'), 'B1 über die Seite: Besitzerin merkt, Liste und Startseite zählen es');
    set_setting('media_owner_filter_' . $O, '1');
    t(req('/medien.php', $jO, ['act' => 'favs'])['json']['posts'] === [] && !str_contains(req('/medien.php', $jO)['body'], 'Du hast 1 Bild gemerkt'), 'B1: mit eigenem Filter weder Liste noch Zählung');
    set_setting('media_owner_filter_' . $O, '0');
    file_put_contents($tmp . '/superusers', strtolower((string)user_load($A)['username']) . "
");
    $jR = $login($A);
    $r = req('/medien.php', $jR, ['act' => 'yt_feed']);
    t($r['code'] === 200 && $r['json']['posts'] !== [] && !array_filter($r['json']['posts'], fn($p) => !empty($p['unrated'])), 'N2: RootAdmin sieht nichts mit unbekannter Freigabe – nur das echte Besitzerinnen-Konto');
    file_put_contents($tmp . '/superusers', '');
    $x = req('/medien.php', $jA, ['act' => 'yt_sub_clear']);
    t($x['code'] === 400 && yt_count('yt_subs', $A) === 3, '„Alle löschen“ nur mit Bestätigung');
    $x = req('/medien.php', $jA, ['act' => 'yt_import', 'text' => $csv]);
    t($x['code'] === 200 && str_contains($x['json']['msg'], '1 neu, 1 schon da, 1 ungültig'), 'Import über die Seite');
    $x = req('/medien.php', $jA, ['act' => 'search', 'provider' => 'youtube', 'q' => 'katzen']);
    t($x['code'] === 200 && !in_array($vid('a', 5), array_column($x['json']['posts'], 'id'), true) && $x['json']['hidden'] >= 1, 'Suche: Shorts ausgeblendet, Zahl genannt');
    $x = req('/medien.php', $jA, ['act' => 'yt_feed']);
    t($x['code'] === 200 && isset($x['json']['posts'], $x['json']['offen'], $x['json']['channels']), 'Abo-Ansicht über die Seite');
    $db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$rX, $B]);
    t(req('/medien.php', $jB, ['act' => 'yt_list'])['code'] === 400, 'Recht entzogen: sofort gesperrt');
    $db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$rM, $B]);
} finally { proc_terminate($proc); proc_close($proc); }

// ---------- Datenauskunft + Kontolöschung
yt_block_add($A, 'word', 'geheim');
$e = yt_export_user($A);
t(!empty($e['abos']) && !empty($e['sperrliste']) && !empty($e['einstellungen']) && yt_export_user($X) === [] && str_contains((string)file_get_contents($root . '/inc/modules/me.php'), "\$out['youtube']"), 'Datenauskunft: Abos, Sperrliste, Einstellungen');
yt_sub_add($B, $C('a'));
konto_loeschen(user_load($A));
$cnt = fn(string $t, int $u) => (int)$db->query("SELECT COUNT(*) FROM $t WHERE user_id = $u")->fetchColumn();
$st = $db->prepare('SELECT COUNT(*) FROM settings WHERE key = ?'); $st->execute(['yt_prefs_' . $A]);
t($cnt('yt_subs', $A) === 0 && $cnt('yt_blocks', $A) === 0 && (int)$st->fetchColumn() === 0 && $cnt('yt_subs', $B) === 1, 'Kontolöschung: Abos, Sperrliste, Einstellungen weg; anderes Konto unberührt');

rmrf($tmp);
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
