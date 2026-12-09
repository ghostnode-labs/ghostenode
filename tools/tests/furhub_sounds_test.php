<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die echten Tierlaute und den lebendigen Avatar im Furry Hub:
 * jede Art in assets/sounds/tiere/sources.json hat .opus und .mp3, nur CC0 / gemeinfrei / CC BY, Einträge in QUELLEN.md
 * und docs/third-party.md stimmen, die Seite liefert den Sounds-Bereich, die Skripte und die Clips (HTTP 200, eigener Server).
 * Nur Testdaten (Wegwerf-Ordner, Mock-Server php -S) – keine echten Konten.
 *   php tools/tests/furhub_sounds_test.php            (SQLite)
 *   php my.php tools/tests/furhub_sounds_test.php     (gegen ein lokales Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnfs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/furhub.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
pages_sync();
if (!auth_account()) auth_create('own' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');

// ---------- Clips und Quellen ----------
$dir = $root . '/assets/sounds/tiere';
$list = json_decode((string)@file_get_contents($dir . '/sources.json'), true);
t(is_array($list) && count($list) === 23, 'sources.json: 23 Clips');
$quellen = (string)@file_get_contents($dir . '/QUELLEN.md');
$third = (string)@file_get_contents($root . '/docs/third-party.md');
t(str_contains($third, 'assets/sounds/tiere/') && str_contains($third, 'QUELLEN.md'), 'docs/third-party.md verweist auf assets/sounds/tiere/ und QUELLEN.md');
$slugs = []; $bad = []; $lic = ['cc0' => 0, 'pd' => 0, 'by' => 0];
foreach ((array)$list as $c) {
    $s = (string)($c['slug'] ?? '');
    if (!preg_match('/^[a-z0-9-]+$/', $s) || isset($slugs[$s])) { $bad[] = "slug $s"; continue; }
    $slugs[$s] = 1;
    foreach (['file_opus' => $s . '.opus', 'file_mp3' => $s . '.mp3'] as $k => $want) {
        if (($c[$k] ?? '') !== $want || !is_file($dir . '/' . $want) || filesize($dir . '/' . $want) < 1000) $bad[] = "$s: $k";
    }
    foreach (['label_de', 'emoji', 'title', 'author', 'licence', 'licence_url', 'source_url'] as $k) if (trim((string)($c[$k] ?? '')) === '') $bad[] = "$s: $k leer";
    $l = (string)($c['licence'] ?? '');
    if (preg_match('/^CC0\b/', $l)) $lic['cc0']++;
    elseif (preg_match('/^Public Domain\b/i', $l)) $lic['pd']++;
    elseif (preg_match('/^CC BY (2\.0|2\.5|3\.0|4\.0)$/', $l)) $lic['by']++;
    else $bad[] = "$s: Lizenz „$l“ nicht erlaubt";
    if (preg_match('/\b(NC|ND|SA)\b/', $l)) $bad[] = "$s: NC/ND/SA";
    foreach (['licence_url', 'source_url'] as $k) if (!preg_match('~^https://[^\s"\'<>]+$~', (string)($c[$k] ?? ''))) $bad[] = "$s: $k kein https-Link";
    if (!str_contains($quellen, '(`' . $s . '`)')) $bad[] = "$s: fehlt in QUELLEN.md";
    if (!str_contains($quellen, (string)($c['source_url'] ?? "\0"))) $bad[] = "$s: Quell-Link fehlt in QUELLEN.md";
}
t(!$bad, 'jeder Clip: .opus + .mp3 vorhanden, Pflichtfelder, https-Links, Eintrag in QUELLEN.md' . ($bad ? ' – ' . implode('; ', $bad) : ''));
t($lic['cc0'] + $lic['pd'] + $lic['by'] === 23 && $lic['by'] > 0, 'Lizenzen nur CC0 / gemeinfrei / CC BY (' . json_encode($lic) . ')');
$extra = array_diff(array_map('basename', glob($dir . '/*.{opus,mp3}', GLOB_BRACE) ?: []), array_merge(array_map(fn($s) => $s . '.opus', array_keys($slugs)), array_map(fn($s) => $s . '.mp3', array_keys($slugs))));
t(!$extra, 'keine Audiodatei ohne Eintrag in sources.json' . ($extra ? ' – ' . implode(', ', $extra) : ''));
t(array_sum(array_map(fn($f) => filesize($f), glob($dir . '/*') ?: [])) < 3 * 1024 * 1024, 'Clips zusammen unter 3 MB');

// ---------- Quelltext ----------
$php = (string)file_get_contents($root . '/furhub.php');
t(str_contains($php, 'id="sounds"') && str_contains($php, 'id="sfxs"') && str_contains($php, 'id="sndSrcBody"') && str_contains($php, 'Quellen &amp; Lizenzen'), 'furhub.php: Sounds-Bereich mit Tierlauten, Effekten und „Quellen & Lizenzen“');
t(str_contains($php, "'furhub-anim'") && str_contains($php, 'id="sonaSvgAnim"') && str_contains($php, 'data-fh-anim="full"'), 'furhub.php: Animations-Skript, „SVG (animiert)“ und lebendige Avatar-Fläche');
$js = (string)file_get_contents($root . '/assets/js/furhub.js');
$an = (string)file_get_contents($root . '/assets/js/furhub-anim.js');
$gm = (string)file_get_contents($root . '/assets/js/furhub-games.js');
t(!preg_match('~(?:src|href|url)\s*[=(:]\s*[\'"`]?https?://[^\'"`)\s]*\.(?:opus|mp3|ogg|wav)~i', $js . $an . $gm), 'Tierlaute kommen nur vom eigenen Server (keine externen Audio-Adressen)');
t(str_contains($js, 'assets/sounds/tiere/') && str_contains($js, 'preload = \'none\'') && str_contains($js, 'file_opus') && str_contains($js, 'file_mp3'), 'furhub.js: Clips aus sources.json, preload none, Opus zuerst, MP3 als Rückfall');
t(str_contains($gm, 'K.animals()') && str_contains($gm, 'slice(0, 10)') && str_contains($gm, 'slice(0, 3)'), 'furhub-games.js: Tierlaute raten mit echten Clips (10 Runden, 4 Antworten)');
t(str_contains($an, 'prefers-reduced-motion') && str_contains($an, 'IntersectionObserver') && str_contains($an, 'visibilitychange') && !preg_match('~<script|onload=|javascript:~i', $an), 'furhub-anim.js: weniger Bewegung, außerhalb des Bildes/Tab versteckt pausiert, keine Skripte im Export');
t(str_contains((string)file_get_contents($root . '/assets/css/furhub.css'), '.fh-sona *, .fh-hop .fh-sona, .fh-pop .fh-sona { animation: none !important'), 'furhub.css: bei weniger Bewegung keine Animation');
t(str_contains($js, 'class="fh-fig"') && str_contains($js, 'fh-eye') && str_contains($js, 'fh-ear-l') && str_contains($js, 'fh-look') && str_contains($js, 'fh-charm') && str_contains($js, 'fh-blush'), 'sonaSVG: Gruppen für Atmen, Blinzeln, Ohren, Pupillen, Anhänger, Wangen');

// ---------- HTTP über Mock-Server ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if ($f === "furhub.php") { $_SERVER["SCRIPT_NAME"] = "/furhub.php"; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' if (preg_match("~^assets/(sounds/tiere|js)/[A-Za-z0-9._-]+$~", $f) && is_file($f)) { $e = pathinfo($f, PATHINFO_EXTENSION); header("Content-Type: " . ["opus" => "audio/ogg", "mp3" => "audio/mpeg", "json" => "application/json", "js" => "application/javascript"][$e]); readfile($f); exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $path) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return [$code, substr($r, 0, $hs), substr($r, $hs)];
};
[$c, , $body] = $http('/furhub.php');
t($c === 200 && str_contains($body, 'data-panel="sounds"') && str_contains($body, 'id="sounds"') && str_contains($body, 'furhub-anim.js'), 'furhub.php (HTTP): Sounds-Bereich und Animations-Skript ausgeliefert');
t(!str_contains($body, 'alle Laute werden live im Browser erzeugt'), 'furhub.php: alter Hinweistext „live im Browser erzeugt“ ist weg');
$ok = 0; $tot = 0;
foreach (['hund-bellen', 'zebra', 'elch', 'schwein'] as $s) foreach (['opus', 'mp3'] as $e) { $tot++; [$cc, , $b] = $http("/assets/sounds/tiere/$s.$e"); if ($cc === 200 && strlen($b) > 1000) $ok++; }
t($ok === $tot, "Clips über HTTP: $ok/$tot mit 200 und Inhalt");
[$cj, , $bj] = $http('/assets/sounds/tiere/sources.json');
t($cj === 200 && count((array)json_decode($bj, true)) === 23, 'sources.json über HTTP');

if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
