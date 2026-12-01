<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 18+-Galerie-Quelle „Iwara“ (9.6) – nur Mocks ($GLOBALS['__net_resolve'] / $GLOBALS['__net_http']), kein Netz, keine Konten.
 *   php tools/tests/nsfw_iwara_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nsfw_iwara_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gniw-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nsfw.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();

$fid = '0f1e2d3c-4b5a-6978-8a9b-acbdcedfe0f1';
$vid = function (string $id, array $o = []) use ($fid) {
    return $o + ['id' => $id, 'slug' => 'tanz', 'title' => 'MMD Tanz ' . $id, 'body' => null, 'status' => 'active', 'rating' => 'ecchi', 'private' => false,
        'unlisted' => false, 'thumbnail' => 4, 'embedUrl' => null, 'numLikes' => 12, 'numViews' => 340, 'numComments' => 1,
        'file' => ['id' => $fid, 'width' => 1920, 'height' => 1080, 'duration' => 125], 'user' => ['username' => 'kuenstlerin', 'name' => 'K'],
        'tags' => [['id' => 'mmd', 'type' => 'general', 'sensitive' => false], ['id' => 'dance', 'type' => 'general', 'sensitive' => false]], 'createdAt' => '2026-11-30T10:00:00.000Z'];
};
$calls = [];
$results = [];
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $hd, string $b) use (&$calls, &$results) {
    $calls[] = $url;
    return ['code' => 200, 'headers' => ['content-type: application/json'], 'body' => json_encode(['count' => count($results), 'limit' => 32, 'page' => 0, 'results' => $results]), 'error' => ''];
};

$off = ''; try { nsfw_search('iwara', '', 'nsfw'); } catch (NsfwError $e) { $off = $e->getMessage(); }
t($off === 'Unbekannte Bilder-Quelle.' && !nsfw_provider_on('iwara') && $calls === [], 'Iwara ohne Erlaubnis AUS (Nutzungsbedingungen) – keine Anfrage');
$e2 = ''; try { nsfw_iwara_sources('aaaa1111', true); } catch (NsfwError $e) { $e2 = $e->getMessage(); }
t($e2 === 'Unbekannte Bilder-Quelle.' && $calls === [], 'Abspielen ohne Erlaubnis AUS');
$GLOBALS['__nsfw_superuser'] = true;
t(nsfw_provider_on('iwara'), 'ohne Erlaubnis: für Superuser an');
$GLOBALS['__nsfw_superuser'] = false;
t(!nsfw_provider_on('iwara') && nsfw_provider_on('e621'), 'ohne Erlaubnis: für alle anderen aus, andere Quellen unberührt');
unset($GLOBALS['__nsfw_superuser']);
t(!nsfw_provider_on('iwara'), 'ohne Anmeldung (CLI/Bot): aus');
set_setting('nsfw_iwara_erlaubt', '1');
t(isset(NSFW_PROVIDERS['iwara']) && NSFW_PROVIDERS['iwara'][3] === 'iwara', 'Quelle „Iwara“ vorhanden');
t(nsfw_host_allowed('i.iwara.tv') && nsfw_host_allowed('files.iwara.tv') && !nsfw_host_allowed('iwara.tv.evil.example'), 'Bild-Proxy: nur *.iwara.tv');

$results = [$vid('aaaa1111'), $vid('bbbb2222', ['private' => true]), $vid('cccc3333', ['status' => 'deleted']), $vid('dddd4444', ['title' => 'Loli tanzt']),
    $vid('eeee5555', ['tags' => [['id' => 'shota', 'type' => 'general', 'sensitive' => true]]]), $vid('ffff6666', ['rating' => 'general']),
    $vid('gggg7777', ['embedUrl' => 'https://youtu.be/x', 'file' => null]), $vid('../evil', [])];
$r = nsfw_search('iwara', 'mmd dance', 'nsfw', 'score', 2, 40);
$u = parse_url(end($calls)); parse_str($u['query'] ?? '', $q);
t($u['host'] === 'api.iwara.tv' && $u['path'] === '/videos', 'Anfrage an api.iwara.tv/videos');
t(($q['rating'] ?? '') === 'ecchi' && ($q['sort'] ?? '') === 'popularity' && ($q['page'] ?? '') === '1' && ($q['tags'] ?? '') === 'mmd,dance', 'Bewertung ecchi, Sortierung, Seite ab 0, Tags mit Komma');
$ids = array_column($r['posts'], 'id');
t($ids === ['aaaa1111'], 'nur öffentliche, aktive, erlaubte 18+-Videos (privat/gelöscht/Sperrwort im Titel/Sperr-Tag/jugendfrei bei „nur NSFW“/ohne Datei/ungültige Kennung weg) – ' . implode(',', $ids));
$p = $r['posts'][0] ?? [];
t(($p['preview'] ?? '') === 'https://i.iwara.tv/image/thumbnail/' . $fid . '/thumbnail-04.jpg', 'Vorschaubild aus Datei-Kennung + Nummer');
t(($p['page'] ?? '') === 'https://www.iwara.tv/video/aaaa1111/tanz' && ($p['url'] ?? '') === $p['page'], 'Link zum Video auf iwara.tv (kein Video-Download)');
t(($p['rating'] ?? '') === 'e' && ($p['video'] ?? true) === false && ($p['duration'] ?? 0) === 125 && ($p['title'] ?? '') === 'MMD Tanz aaaa1111', 'Bewertung, Länge, Titel');
t(($p['artists'] ?? []) === ['kuenstlerin'], 'Künstlerin = Benutzername');

nsfw_search('iwara', '', 'safe', 'new', 1, 40);
parse_str(parse_url(end($calls), PHP_URL_QUERY) ?: '', $q);
t(($q['rating'] ?? '') === 'general' && ($q['sort'] ?? '') === 'date' && !isset($q['tags']), 'jugendfrei → general, neueste, ohne Tags');
$results = [$vid('hhhh8888', ['rating' => 'general'])];
$r = nsfw_search('iwara', '', 'safe', 'random', 1, 40);
parse_str(parse_url(end($calls), PHP_URL_QUERY) ?: '', $q);
t(array_column($r['posts'], 'id') === ['hhhh8888'] && ($q['sort'] ?? '') === 'trending', 'jugendfrei: general-Video sichtbar, „Zufall“ = trending');

$in = nsfw_post_from_input(json_encode(['provider' => 'iwara', 'id' => 'aaaa1111', 'url' => 'https://www.iwara.tv/video/aaaa1111', 'title' => str_repeat('x', 500), 'duration' => -5, 'rating' => 'e', 'score' => 0, 'tags' => ['mmd']]));
t(mb_strlen($in['title']) === 200 && $in['duration'] === 0, 'Favorit aus dem Browser: Titel gekürzt, Länge geprüft');
$threw = false; try { nsfw_post_from_input(json_encode(['provider' => 'iwara', 'id' => 'x', 'url' => 'https://www.iwara.tv/video/x', 'tags' => ['loli']])); } catch (NsfwError $e) { $threw = true; }
t($threw, 'Favorit mit Sperr-Tag wird abgelehnt');
$pl = nsfw_discord_payload($in);
t(($pl['embeds'][0]['url'] ?? '') === 'https://www.iwara.tv/video/aaaa1111' && !isset($pl['content']), 'Discord: Link + Vorschaubild, kein Video-Upload');

// ---- Abspielen (Detail → fileUrl → Qualitäten); der Browser lädt das Video direkt von Iwara
$detail = []; $files = [];
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $hd, string $b) use (&$calls, &$detail, &$files) {
    $calls[] = $url;
    $body = strpos($url, 'https://api.iwara.tv/video/') === 0 ? $detail : (strpos($url, 'https://files.iwara.tv/file/') === 0 ? $files : ['message' => 'nope']);
    return ['code' => 200, 'headers' => ['content-type: application/json'], 'body' => json_encode($body), 'error' => ''];
};
$detail = $vid('pppp1111') + ['fileUrl' => 'https://files.iwara.tv/file/' . $fid . '?expires=1&hash=abc'];
$files = [['name' => 'preview', 'src' => ['view' => '//phoebe.iwara.tv/view?f=p.mp4']], ['name' => '360', 'src' => ['view' => '//phoebe.iwara.tv/view?f=360.mp4']],
          ['name' => 'Source', 'src' => ['view' => '//phoebe.iwara.tv/view?f=src.mp4']], ['name' => '540', 'src' => ['view' => '//phoebe.iwara.tv/view?f=540.mp4']],
          ['name' => '720', 'src' => ['view' => 'https://evil.example/x.mp4']], ['name' => '480"><x', 'src' => ['view' => '//phoebe.iwara.tv/v']]];
$r = nsfw_iwara_sources('pppp1111', true);
t(array_column($r['sources'], 'q') === ['Source', '540', '360'], 'Qualitäten: beste zuerst, fremde Hosts/kaputte Namen weg, Vorschau nur als Notlösung – ' . implode(',', array_column($r['sources'], 'q')));
t($r['sources'][1]['src'] === 'https://phoebe.iwara.tv/view?f=540.mp4' && $r['rating'] === 'e', '„//…“ wird zu https://, Bewertung mitgeliefert');
$files = [['name' => 'preview', 'src' => ['view' => '//phoebe.iwara.tv/view?f=p.mp4']]];
t(array_column(nsfw_iwara_sources('pppp1111', true)['sources'], 'q') === ['Vorschau'], 'nur Vorschau vorhanden → Vorschau');
$err = function (callable $f) { try { $f(); } catch (NsfwError $e) { return $e->getMessage(); } return ''; };
t($err(fn() => nsfw_iwara_sources('pppp1111', false)) !== '', '18+-Video ohne Freigabe → abgelehnt');
t($err(fn() => nsfw_iwara_sources('../x', true)) === 'Ungültiges Video.', 'ungültige Kennung → abgelehnt (keine Anfrage)');
$detail = $vid('pppp1111', ['tags' => [['id' => 'loli']]]) + ['fileUrl' => 'https://files.iwara.tv/file/x'];
t($err(fn() => nsfw_iwara_sources('pppp1111', true)) === 'Dieses Video ist gesperrt.', 'Sperr-Tag → gesperrt');
$detail = $vid('pppp1111', ['private' => true]) + ['fileUrl' => 'https://files.iwara.tv/file/x'];
t($err(fn() => nsfw_iwara_sources('pppp1111', true)) === 'Dieses Video ist nicht öffentlich.', 'privat → abgelehnt');
$detail = $vid('pppp1111') + ['fileUrl' => 'https://evil.example/file/x'];
t(strpos($err(fn() => nsfw_iwara_sources('pppp1111', true)), 'keine Datei') !== false, 'fileUrl auf fremdem Host → abgelehnt (keine Anfrage dorthin)');
t(!array_filter($calls, fn($u) => strpos($u, 'evil.example') !== false), 'nie eine Anfrage an fremde Hosts');
t(!nsfw_iwara_url_ok('https://iwara.tv.evil.example/x') && !nsfw_iwara_url_ok('http://files.iwara.tv/x') && nsfw_iwara_url_ok('https://files.iwara.tv/file/x?a=1'), 'Adressprüfung: nur https://*.iwara.tv');
t(!nsfw_iwara_url_ok('https://files.iwara.tv/x"onerror=1') && !nsfw_iwara_url_ok('https://files.iwara.tv/a b') && !nsfw_iwara_url_ok('https://files.iwara.tv/a\\b'), 'Adressprüfung: keine Anführungszeichen, Leerzeichen, Backslashes');

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
