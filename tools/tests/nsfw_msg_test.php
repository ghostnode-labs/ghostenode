<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für verständliche Meldungen der 18+-Galerie: Fehler nennen die Quelle („e621 meldet Fehler 500“),
 * Rule34/Gelbooru ohne Schlüssel sagen „Schlüssel nötig“ statt stumm „nichts gefunden“.
 * Nur Mocks ($GLOBALS['__net_resolve'] / $GLOBALS['__net_http']), kein Netz, keine Konten.
 *   php tools/tests/nsfw_msg_test.php · php my.php tools/tests/nsfw_msg_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmsg-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nsfw.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();

$code = 200; $body = '';
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $hd, string $b) use (&$code, &$body) {
    return ['code' => $code, 'headers' => ['content-type: application/json'], 'body' => $body, 'error' => ''];
};
function msg(callable $f): string { try { $f(); return ''; } catch (NsfwError $e) { return $e->getMessage(); } }

// Quelle wird genannt
$code = 500; $body = '<html>oops</html>';
$m = msg(fn() => nsfw_search('e621', 'wolf', 'nsfw', 'new', 1, 10));
t(strpos($m, 'e621 meldet Fehler 500') === 0, "500 nennt die Quelle: $m");
$code = 429;
t(strpos(msg(fn() => nsfw_search('danbooru', 'cat', 'nsfw', 'new', 1, 10)), 'Danbooru bremst') === 0, '429 nennt Danbooru');
$code = 404;
t(msg(fn() => nsfw_search('yandere', 'x', 'nsfw', 'new', 1, 10)) === 'Yande.re meldet Fehler 404.', '404 mit Quelle');

// Rule34 ohne Schlüssel: JSON-Text mit HTTP 200
$code = 200; $body = '"Missing authentication. Go to api.rule34.xxx for more information"';
$m = msg(fn() => nsfw_search('rule34', 'wolf', 'nsfw', 'new', 1, 10));
t(strpos($m, 'Rule34 verlangt einen API-Schlüssel') === 0 && strpos($m, 'Konten & API-Schlüssel') !== false, "Rule34 ohne Schlüssel klar: $m");
// Gelbooru 401
$code = 401; $body = '';
$m = msg(fn() => nsfw_search('gelbooru', 'cat', 'nsfw', 'new', 1, 10));
t(strpos($m, 'Gelbooru: Zugriff verweigert (HTTP 401)') === 0, "Gelbooru 401: $m");
// Unbekannter JSON-Text → nicht stumm leer
$code = 200; $body = '"Something odd"';
t(strpos(msg(fn() => nsfw_search('rule34', 'wolf', 'nsfw', 'new', 1, 10)), 'Unerwartete Antwort von Rule34') === 0, 'unbekannter Text → Meldung');
// Normale leere Antwort bleibt leer (kein Fehler)
$code = 200; $body = '[]';
$r = null; $m = msg(function () use (&$r) { $r = nsfw_search('rule34', 'wolf', 'nsfw', 'new', 1, 10); });
t($m === '' && is_array($r) && $r['posts'] === [], 'leere Liste = keine Treffer, kein Fehler');
$body = '';
t(msg(fn() => nsfw_search('rule34', 'wolf', 'nsfw', 'new', 1, 10)) === '', 'leere Antwort (Gelbooru-Art) = keine Treffer');
// Quellenname aus der Adresse
t(nsfw_source_name('https://static1.e621.net/x.json') === 'e621', 'Unterdomain → e621');
t(nsfw_source_name('https://evil.example/x') === 'evil.example', 'fremder Host → Hostname');

// Selbsttest des Jugendschutz-Filters
t(nsfw_filter_selftest() === '' && nsfw_filter_note(true) === '', 'Selbsttest: in Ordnung, keine Meldung');
require_once __DIR__ . '/../../inc/modules/medien.php'; require_once __DIR__ . '/../../inc/modules/medien_nsfw.php';
$code = 200; $body = '[]'; $G0 = ['mode' => 'nsfw', 'uid' => 1, 'free' => false, 'owner' => false];
$in = ['provider' => 'rule34', 'q' => 'wolf']; $s = fn(array $g) => medien_nsfw_api($g + $G0, 'search', $in);
t($s([])['notes'] === [], 'Suche ohne Meldung');
ini_set('error_log', $tmp . '/fehler.log');
$GLOBALS['__nsfw_selftest'] = 'streng';
$a = $s(['owner' => true])['notes'][0] ?? ''; $b = $s([])['notes'][0] ?? '';
t(str_contains($a, 'systemctl restart php') && str_contains($a, 'blendet zu viel aus'), 'sperrt zu viel: Besitzerin sieht den Befehl');
t($b !== '' && !str_contains($b, 'systemctl') && !str_contains($b, 'php'), 'andere ohne Server-Angaben');
t(substr_count((string)file_get_contents($tmp . '/fehler.log'), 'Selbsttest des Filters fehlgeschlagen') === 1, 'Protokoll höchstens alle 10 Minuten');
$GLOBALS['__nsfw_selftest'] = 'offen';
t(str_contains(msg(fn() => $s(['owner' => true])), 'nicht richtig'), 'lässt der Filter Eindeutiges durch, gibt es gar keine Treffer – auch nicht für die Besitzerin');
t(!nsfw_allowed(['tags' => ['wolf'], 'rating' => 'e', 'title' => ''], 'all'), 'defekter Filter: auch Favoriten, Startseite, Versand und SFW zeigen nichts');
unset($GLOBALS['__nsfw_selftest']);
t(nsfw_allowed(['tags' => ['wolf'], 'rating' => 'e', 'title' => ''], 'all'), 'danach wieder normal');

echo "\n$engine: $n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
