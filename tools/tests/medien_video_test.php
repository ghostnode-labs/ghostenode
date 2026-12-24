<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Vorspulen über den eigenen Server: Teilabrufe des Bild-Proxys (nsfw_proxy_answer) – nur Mocks ($GLOBALS['__net_http'], '__net_resolve'), kein Netz.
 *   php tools/tests/medien_video_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$tmp = sys_get_temp_dir() . '/gnmv-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nsfw.php';
require_once __DIR__ . '/../../inc/modules/medien.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
site_db();
$film = ''; for ($i = 0; $i < 9 * 1024; $i++) $film .= str_pad((string)$i, 1024, '.');   // 9 MB, jede Stelle erkennbar
$mode = 'range'; $calls = []; $mime = 'video/mp4'; $total = null;
$GLOBALS['__net_resolve'] = fn(string $h): array => [$h === 'boese.e621.net' ? '10.0.0.5' : '93.184.216.34'];
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $h) use (&$crv, &$crl, &$film, &$mode, &$calls, &$mime, &$total): array {
    $r = array_values(preg_grep('/^Range:/', $h))[0] ?? ''; $calls[] = [$url, $r];
    if ($mode === 'umleiten') return ['code' => 302, 'headers' => ['location' => 'https://example.org/x.mp4'], 'body' => ''];
    if ($mode === 'fehler') return ['code' => 503, 'headers' => [], 'body' => ''];
    if ($mode === 'cr') return ['code' => 206, 'headers' => ['content-type' => 'video/mp4', 'content-range' => $crv], 'body' => str_repeat('x', $crl)];
    if ($mode === 'zuviel') return ['code' => 206, 'headers' => ['content-type' => 'video/mp4', 'content-range' => 'bytes 0-' . (NSFW_RANGE_CHUNK) . '/' . strlen($film)], 'body' => substr($film, 0, NSFW_RANGE_CHUNK + 1)];
    if ($mode === 'luege') return ['code' => 206, 'headers' => ['content-type' => 'text/html', 'content-range' => 'bytes 0-4/5'], 'body' => 'hallo'];
    if ($r !== '' && $mode === 'range') {
        preg_match('/=(\d+)-(\d+)/', $r, $x); $size = $total ?? strlen($film); $d = substr($film, (int)$x[1], (int)$x[2] - (int)$x[1] + 1);
        if ($d === '') return ['code' => 416, 'headers' => [], 'body' => ''];
        return ['code' => 206, 'headers' => ['content-type' => $mime, 'content-range' => 'bytes ' . $x[1] . '-' . ((int)$x[1] + strlen($d) - 1) . '/' . $size], 'body' => $d];
    }
    return ['code' => 200, 'headers' => ['content-type' => $mime], 'body' => $film];
};
$U = 'https://static1.e621.net/data/a.mp4';
$head = fn(array $a, string $k) => preg_match('/^' . $k . ': (.*)$/mi', implode("\n", $a[1]), $m) ? $m[1] : null;

t(nsfw_range_parse('bytes=0-') === [0, null] && nsfw_range_parse('bytes=5-9') === [5, 9] && nsfw_range_parse('bytes=9-5') === null && nsfw_range_parse('bytes=-5') === null && nsfw_range_parse('bytes=0-1,5-6') === null
    && nsfw_range_parse("bytes=0-\r\nX: 1") === null && nsfw_range_parse('') === null, 'Bereich: nur eine klare Form');
$a = nsfw_proxy_answer($U, false, 'bytes=0-');
t($a[0] === 206 && strlen($a[2]) === NSFW_RANGE_CHUNK && $head($a, 'Content-Range') === 'bytes 0-' . (NSFW_RANGE_CHUNK - 1) . '/' . strlen($film) && $head($a, 'Content-Length') === (string)strlen($a[2]), 'Anfang: 206, höchstens 4 MB, Gesamtgröße genannt');
$at = 8 * 1024 * 1024 + 100; $calls = [];
$a = nsfw_proxy_answer($U, false, 'bytes=' . $at . '-');
t($a[0] === 206 && $a[2] === substr($film, $at) && count($calls) === 1 && $calls[0][1] === 'Range: bytes=' . $at . '-' . ($at + NSFW_RANGE_CHUNK - 1), 'Sprung nach hinten: genau dieses Stück, nur ein Abruf');
$a = nsfw_proxy_answer($U, false, 'bytes=10-19'); t($a[2] === substr($film, 10, 10), 'fester Bereich');
t(str_contains(implode("\n", $a[1]), 'nosniff') && str_contains(implode("\n", $a[1]), "default-src 'none'; sandbox") && $head($a, 'Cache-Control') === 'private, max-age=86400', 'Teilantwort trägt dieselben Schutz-Kopfzeilen');
$total = NSFW_RANGE_MAX + 1; $calls = []; $a = nsfw_proxy_answer($U, false, 'bytes=0-'); t($a[0] === 502 && count($calls) === 1, 'über 500 MB: abgelehnt, kein zweiter Abruf'); $total = NSFW_RANGE_MAX; t(nsfw_proxy_answer($U, false, 'bytes=0-')[0] === 206, '… genau 500 MB geht'); $total = null;
$calls = []; $a = nsfw_proxy_answer($U, false, 'bytes=999999999-'); t($a[0] === 416 && $a[2] === '' && count($calls) === 1, 'hinter dem Ende: 416 ohne ganzen Abruf');
$mode = 'fehler'; $calls = []; $a = nsfw_proxy_answer($U, false, 'bytes=0-'); t($a[0] === 502 && count($calls) === 1, 'Seite meldet 503: nur einmal gefragt'); $mode = 'range';
foreach (['falscher Anfang' => ['bytes 5-14/100', 10], 'falsches Ende' => ['bytes 0-99999999/999999999', 10], 'Gesamtgröße kleiner als das Stück' => ['bytes 0-9/5', 10], 'Länge passt nicht' => ['bytes 0-9/100', 7], 'falscher Anfang, passende Länge' => ['bytes 5-9/100', 10], 'Stück länger als gefragt' => ['bytes 0-19/100', 20], 'rückwärts' => ['bytes 0-0/0', 0], 'ohne Angabe' => ['', 10]] as $w => [$cr, $len]) {
    $mode = 'cr'; $crv = $cr; $crl = $len; t(nsfw_fetch_range($U, 0, 9, NSFW_RANGE_MAX, 'nsfw_host_allowed') === null, 'Teilantwort verworfen: ' . $w);
}
$crv = 'bytes 10-9/100'; $crl = 0; t(nsfw_fetch_range($U, 10, 19, NSFW_RANGE_MAX, 'nsfw_host_allowed') === null, 'Teilantwort verworfen: leer');
$mode = 'range'; $big = $film; $calls = []; $mode = 'zuviel'; t(nsfw_fetch_range($U, 0, null, NSFW_RANGE_MAX, 'nsfw_host_allowed') === null, 'mehr als 4 MB auf eine Teilanfrage: verworfen'); $mode = 'range';
$mode = 'ganz'; $a = nsfw_proxy_answer($U, false, 'bytes=1000-1999');
t($a[0] === 206 && $a[2] === substr($film, 1000, 1000) && $head($a, 'Content-Range') === 'bytes 1000-1999/' . strlen($film), 'Seite ohne Teilabrufe: Stück aus der ganzen Datei');
t(nsfw_proxy_answer($U, false, 'bytes=99999999-')[0] === 416, 'hinter dem Ende: 416');
$a = nsfw_proxy_answer($U, false); t($a[0] === 200 && $a[2] === $film && $head($a, 'Accept-Ranges') === 'bytes', 'ohne Bereich: ganze Datei wie bisher');
$mime = 'image/png'; $a = nsfw_proxy_answer('https://static1.e621.net/a.png', false, 'bytes=0-9'); t($a[0] === 200 && $head($a, 'Accept-Ranges') === null, 'Bilder bleiben ganz'); $mime = 'video/mp4';
$mode = 'luege'; t(nsfw_fetch_range($U, 0, 4, NSFW_RANGE_MAX, 'nsfw_host_allowed') === null && nsfw_proxy_answer($U, false, 'bytes=0-4')[0] === 502, 'kein Video (HTML): nie durchgereicht');
$mode = 'umleiten'; $calls = []; $a = nsfw_proxy_answer($U, false, 'bytes=0-9');
t($a[0] === 502 && !array_filter($calls, fn($c) => str_contains($c[0], 'example.org')), 'Weiterleitung zu fremdem Rechner: nie abgerufen');
$mode = 'range'; $calls = []; $a = nsfw_proxy_answer('https://boese.e621.net/a.mp4', false, 'bytes=0-9'); t($a[0] === 502 && $calls === [], 'interne Adresse: nie abgerufen');
$calls = []; $a = nsfw_proxy_answer('https://api-cdn.rule34.xxx/images/1/a.mp4', true, 'bytes=0-9'); t($a[0] === 502 && $calls === [], 'SFW-Modus: 18+-Rechner auch als Teilabruf gesperrt');
$S = 'https://static1.e926.net/data/a.mp4';
if (medien_sfw_host_ok('static1.e926.net')) {
    t(nsfw_proxy_answer($S, true, 'bytes=0-9')[0] === 206, 'SFW-Modus: erlaubter Rechner geht');
    $total = 16 * 1024 * 1024; $calls = []; t(nsfw_proxy_answer($S, true, 'bytes=0-9')[0] === 502 && count($calls) === 1, 'SFW-Modus: über 15 MB abgelehnt, ohne zweiten Abruf'); $total = 15 * 1024 * 1024; t(nsfw_proxy_answer($S, true, 'bytes=0-9')[0] === 206, '… genau 15 MB geht'); $total = null;
    $mode = 'ganz'; $kurz = $film; $film = str_repeat('v', 15 * 1024 * 1024 + 1); t(nsfw_proxy_answer($S, true)[0] === 502 && nsfw_proxy_answer($U, false)[0] === 200, 'ganzer Abruf: 15 MB im SFW-Modus, 18+ mehr'); $film = $kurz; $mode = 'range';
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
