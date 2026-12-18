<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Attrappe für TMDB und den Bild-Host (nur Tests, keine echten Abrufe): liefert Fixtures aus tools/tests/fixtures/movie nach Pfad.
 * Benutzung: $GLOBALS['__net_http'] = mv_fake_http(__DIR__ . '/fixtures/movie');   Aufrufe stehen in $GLOBALS['__mv_calls'].
 * Schalter: $GLOBALS['__mv_fail'] (callable(url): ?array) kann eine Antwort erzwingen.
 */
const MV_FAKE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
function mv_fake_http(string $fx): callable {
    return function ($method, $url, $ip, $headers, $body) use ($fx) {
        $GLOBALS['__mv_calls'][] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        if (!empty($GLOBALS['__mv_fail']) && ($o = ($GLOBALS['__mv_fail'])($url)) !== null) return $o + ['headers' => [], 'body' => '', 'error' => ''];
        $u = parse_url($url);
        parse_str((string)($u['query'] ?? ''), $q);
        $path = (string)($u['path'] ?? '');
        $ok = fn(string $b, array $h = ['content-type' => 'application/json']) => ['code' => 200, 'headers' => $h, 'body' => $b, 'error' => ''];
        $nf = ['code' => 404, 'headers' => [], 'body' => '{"status_code":34}', 'error' => ''];
        $f = fn(string $n) => (string)file_get_contents($fx . '/' . $n);
        if (($u['host'] ?? '') === 'image.tmdb.org') {
            $file = basename($path);
            if (str_starts_with($file, 'missing')) return $nf;
            if (str_starts_with($file, 'badmime')) return $ok(base64_decode(MV_FAKE_PNG), ['content-type' => 'text/html']);
            if (str_starts_with($file, 'notimage')) return $ok('<html>kein Bild</html>', ['content-type' => 'image/png']);
            if (str_starts_with($file, 'hugefile')) return $ok(base64_decode(MV_FAKE_PNG) . str_repeat('A', 3 * 1048576), ['content-type' => 'image/png']);
            return $ok(base64_decode(MV_FAKE_PNG), ['content-type' => 'image/png']);
        }
        $en = ($q['language'] ?? '') === 'en-US';
        return match (true) {
            $path === '/3/authentication' => $ok('{"success":true}'),
            $path === '/3/genre/movie/list' => $ok($f('cat_genres_movie.json')),
            $path === '/3/genre/tv/list' => $ok($f('cat_genres_tv.json')),
            $path === '/3/discover/movie', $path === '/3/movie/now_playing', $path === '/3/search/movie' => $ok($f('cat_discover_movie.json')),
            $path === '/3/discover/tv', $path === '/3/tv/on_the_air', $path === '/3/search/tv' => $ok($f('cat_discover_tv.json')),
            $path === '/3/trending/all/week' => $ok($f('cat_trending.json')),
            $path === '/3/search/multi' => $ok($f('cat_search_multi.json')),
            $path === '/3/movie/353486' => $ok($f('cat_movie_full.json')),
            $path === '/3/tv/82684' => $ok($f('cat_tv_full.json')),
            $path === '/3/tv/82684/season/1' => $ok($f('cat_season_1.json')),
            $path === '/3/tv/77001' => $ok($f($en ? 'cat_tv_77001_en.json' : 'cat_tv_77001.json')),
            $path === '/3/movie/999001' => $ok($f('movie_adult_999001.json')),
            $path === '/3/movie/777' => $ok($f('xss_movie.json')),
            default => $nf,
        };
    };
}
