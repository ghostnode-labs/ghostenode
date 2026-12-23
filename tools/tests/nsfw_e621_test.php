<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die e621-Quelle der 18+-Galerie: neuer Antwort-Aufbau (2026-12, Liste mit „files“/„stats“, flache Tags) und alter Aufbau („posts“).
 * Nur Mocks ($GLOBALS['__net_resolve'] / $GLOBALS['__net_http']), kein Netz, keine Konten.
 *   php tools/tests/nsfw_e621_test.php · php my.php tools/tests/nsfw_e621_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gne6-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nsfw.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();

$body = ''; $calls = [];
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $hd, string $b) use (&$calls, &$body) {
    $calls[] = $url;
    return ['code' => 200, 'headers' => ['content-type: application/json'], 'body' => $body, 'error' => ''];
};
$S = 'https://static1.e621.net/data/';
$new = [
    ['id' => 11, 'created_at' => '2026-12-01T10:00:00Z', 'rating' => 'e', 'tags' => ['wolf', 'solo'], 'sources' => ['https://example.test/a'], 'flags' => ['deleted' => false],
     'stats' => ['score' => ['total' => 42], 'fav_count' => 7],
     'files' => ['meta' => ['ext' => 'png'], 'original' => ['url' => $S . 'aa/bb/1.png', 'width' => 800, 'height' => 600],
                 'sample' => ['jpg' => $S . 'sample/aa/bb/1.jpg'], 'preview' => ['jpg' => $S . 'preview/aa/bb/1.jpg'], 'video' => ['has' => false]]],
    ['id' => 12, 'rating' => 'q', 'tags' => ['dance'], 'flags' => ['deleted' => false], 'stats' => ['score' => ['total' => 5], 'fav_count' => 1],
     'files' => ['meta' => ['ext' => 'webm'], 'original' => ['url' => $S . 'cc/dd/2.webm', 'width' => 640, 'height' => 480],
                 'sample' => ['jpg' => $S . 'sample/cc/dd/2.jpg'], 'preview' => ['jpg' => $S . 'preview/cc/dd/2.jpg'],
                 'video' => ['has' => true, 'variants' => ['mp4' => ['url' => $S . 'sample/cc/dd/2_alt.mp4']]]]],
    ['id' => 13, 'rating' => 'e', 'tags' => ['solo'], 'flags' => ['deleted' => true], 'stats' => [], 'files' => ['original' => ['url' => $S . 'x/3.png']]],
    ['id' => 14, 'rating' => 'e', 'tags' => ['young', 'wolf'], 'flags' => ['deleted' => false], 'stats' => [], 'files' => ['meta' => ['ext' => 'png'], 'original' => ['url' => $S . 'x/4.png']]],
];
$body = json_encode($new);
$r = nsfw_search('e621', 'wolf', 'nsfw', 'score', 1, 10);
$ids = array_column($r['posts'], 'id');
t(in_array('11', $ids, true) && in_array('12', $ids, true), 'neuer Aufbau: Beiträge werden gelesen');
t(!in_array('13', $ids, true), 'neuer Aufbau: gelöschte Beiträge weggelassen');
t(!in_array('14', $ids, true), 'feste Sperrliste gilt auch im neuen Aufbau');
$p11 = $r['posts'][array_search('11', $ids, true)] ?? [];
t(($p11['url'] ?? '') === $S . 'aa/bb/1.png' && ($p11['sample'] ?? '') === $S . 'sample/aa/bb/1.jpg' && ($p11['preview'] ?? '') === $S . 'preview/aa/bb/1.jpg'
  && ($p11['score'] ?? 0) === 42 && ($p11['favs'] ?? 0) === 7 && ($p11['w'] ?? 0) === 800 && in_array('wolf', $p11['tags'] ?? [], true), 'neuer Aufbau: Adressen, Größe, Wertung, Tags');
$p12 = $r['posts'][array_search('12', $ids, true)] ?? [];
t(!empty($p12['video']) && ($p12['url'] ?? '') === $S . 'sample/cc/dd/2_alt.mp4' && ($p12['ext'] ?? '') === 'mp4', 'neuer Aufbau: webm-Video → mp4-Fassung (spielt auch auf iOS)');
t(str_contains($calls[0] ?? '', 'posts.json') && str_contains(urldecode($calls[0] ?? ''), '-young'), 'Anfrage an posts.json mit Sperr-Tags');

$body = json_encode(['posts' => [['id' => 21, 'rating' => 'e', 'file' => ['url' => $S . 'old/21.jpg', 'ext' => 'jpg', 'width' => 10, 'height' => 20],
    'sample' => ['url' => $S . 'old/s21.jpg'], 'preview' => ['url' => $S . 'old/p21.jpg'], 'score' => ['total' => 3], 'fav_count' => 2,
    'tags' => ['general' => ['fox'], 'artist' => ['maler']], 'sources' => []]]]);
$r = nsfw_search('e621', 'fox', 'nsfw', 'score', 1, 10);
$o = $r['posts'][0] ?? [];
t(($o['id'] ?? '') === '21' && ($o['score'] ?? 0) === 3 && in_array('maler', $o['artists'] ?? [], true), 'alter Aufbau wird weiter gelesen (mit Künstler)');
$body = json_encode([]);
t(nsfw_search('e621', 'fox', 'nsfw', 'score', 1, 10)['posts'] === [], 'leere Liste → keine Beiträge, kein Fehler');

// ---- neue e621-Schlagwörter statt „loli“/„young“
$mk = fn(string $tag) => ['tags' => [$tag, 'solo'], 'rating' => 'e', 'title' => ''];
foreach (['young_female', 'young_male', 'young_anthro', 'young_human', 'young_feral', 'cute_young_female', 'oppai_loli', 'lolidonk'] as $tag) t(!nsfw_allowed($mk($tag), 'all'), 'Beitrag gesperrt: ' . $tag);
foreach (['young_adult', 'adult', 'mature_female', 'petite'] as $tag) t(nsfw_allowed($mk($tag), 'all'), 'Beitrag nicht gesperrt: ' . $tag);

echo "\n" . ($fails ? "✖ $fails von $n fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
exit($fails ? 1 : 0);
