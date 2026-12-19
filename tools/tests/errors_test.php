<?php
require_once __DIR__ . '/lib/rootsrc.php';
/**
 * Tests für die Fehlerseiten (9.3: inc/core/errors.php, errors.php, go.php, statische errors/*.html) – nur Mocks, ohne Netz, ohne echte Datenbank.
 *   php tools/tests/errors_test.php            (startet kurz einen eingebauten PHP-Server auf einer Testkopie; SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/errors_test.php     (dieselben Tests mit Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen; die Fehlerseiten selbst fassen die Datenbank nicht an)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('GN_NO_ERROR_PAGES', 1);
$root = dirname(__DIR__, 2);
define('APP_ROOT', $root);
require $root . '/inc/core/errors.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }

// ---- reines HTML ----
$codes = array_keys(ERROR_PAGES);
t($codes === [400, 401, 403, 404, 405, 408, 410, 413, 429, 500, 502, 503, 504], 'alle 13 Codes vorhanden');
$bad = ['/var/www', 'Stack trace', 'PDOException', 'SELECT ', '.php on line', 'Warning:', 'Fatal error', 'mysql', 'sqlite'];
foreach ($codes as $c) {
    $h = error_page_html($c, ['id' => 'GN-0A1B2C3D']);
    $leak = false; foreach ($bad as $b) if (stripos($h, $b) !== false) $leak = true;
    t(strpos($h, '<title>' . $c . ' · ') !== false && strpos($h, 'noindex') !== false && !$leak, "$c: Titel, noindex, keine Interna");
    t(preg_match('/<h1[^>]*>[^<]+<\/h1>/', $h) === 1 && substr_count($h, 'class="ge-btn pri"') === 1, "$c: genau eine hervorgehobene Aktion und eine Überschrift");
    t(strpos($h, 'http://') === false && strpos($h, 'https://') === false || preg_match('~(src|href)="https?://~', $h) === 0, "$c: keine externen Ressourcen");
}
t(strpos(error_page_html(403), 'is-403') !== false && strpos(error_css(), 'prefers-reduced-motion') !== false, '403: eigener Stil + reduzierte Bewegung berücksichtigt');
t(strpos(error_page_html(500), 'data-no-sitenav') !== false && strpos(error_page_html(404), 'data-no-sitenav') === false, '5xx ohne Menü (Datenbank könnte fehlen), 4xx mit Menü');
t(strpos(error_page_html(401, ['login' => true, 'next' => 'a.php?x=1&y=<b>']), 'admin.php?next=a.php%3Fx%3D1%26y%3D%3Cb%3E') !== false, '401: Anmelden mit codiertem Rücksprung');
t(strpos(error_page_html(403, ['login' => false]), '>Anmelden<') === false, '403 angemeldet: kein Anmelden');
// Maintenance: eigener Text des Admins bleibt, wird maskiert
$m = error_page_html(503, ['maintenance' => true, 'text' => 'Zurück um <b>18:00</b> & "bald"', 'retry' => 300]);
t(strpos($m, 'Wartungsarbeiten') !== false && strpos($m, 'Zurück um &lt;b&gt;18:00&lt;/b&gt; &amp; &quot;bald&quot;') !== false && strpos($m, '<b>18:00') === false, '503 Wartung: Nachricht des Admins angezeigt und maskiert');
// Pfad maskieren
$p = error_clean_path("/x/<script>alert(1)</script>\x00\n?q=geheim");
$h = error_page_html(404, ['path' => $p]);
t(strpos($h, '<script>alert') === false && strpos($h, '&lt;script&gt;alert(1)&lt;/script&gt;') !== false && strpos($h, 'geheim') === false, '404: Pfad maskiert, Query nie angezeigt');
t(mb_strlen(error_clean_path('/' . str_repeat('a', 500))) <= 121, 'Pfad gekürzt');
t(strpos(error_page_html(403, ['path' => '/geheim']), '/geheim') === false, 'Pfad nur bei 404/410');
// Fehler-ID
$ids = []; for ($i = 0; $i < 50; $i++) $ids[] = error_request_id();
t(count(array_filter($ids, fn($x) => preg_match('/^GN-[0-9A-F]{8}$/', $x))) === 50 && count(array_unique($ids)) > 45, 'Fehler-ID: Format GN-XXXXXXXX, zufällig');
t(strpos(error_page_html(500, ['id' => 'GN-0A1B2C3D']), 'GN-0A1B2C3D') !== false && strpos(error_page_html(404), 'Fehler-ID') === false, 'ID nur auf Seiten mit ID');
// statische Dateien: aktuell, ohne PHP
foreach ([400, 401, 403, 404, 408, 413, 429, 500, 502, 503, 504] as $c) {
    $f = $root . '/errors/' . $c . '.html';
    $s = is_file($f) ? file_get_contents($f) : '';
    t($s !== '' && strpos($s, '<?') === false && $s === error_page_html($c, ['static' => true, 'login' => $c === 401]), "errors/$c.html vorhanden, ohne PHP, aktuell (php tools/build-static-errors.php)");
}
// Wörterbuch
$dict = file_get_contents($root . '/assets/js/site-dict.js');
$miss = []; foreach ($codes as $c) { if (stripos($dict, json_encode(ERROR_PAGES[$c][0], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) $miss[] = $c; }
t(!$miss, 'alle Titel im Wörterbuch (en/fr/ja)' . ($miss ? ' – fehlt: ' . implode(',', $miss) : ''));

// ---- über HTTP (Testkopie + eingebauter Server) ----
$tmp = sys_get_temp_dir() . '/gnerr-' . bin2hex(random_bytes(4)); mkdir($tmp, 0700, true);
exec('cp -a ' . escapeshellarg($root) . ' ' . escapeshellarg($tmp . '/site') . ' 2>&1 && rm -rf ' . escapeshellarg($tmp . '/site/.git') . ' ' . escapeshellarg($tmp . '/site/data') . ' ' . escapeshellarg($tmp . '/site/.claude'));
// Auslöser für eine unbehandelte Ausnahme (nur in der Testkopie)
file_put_contents($tmp . '/site/boom.php', "<?php\nrequire __DIR__ . '/inc/core/common.php';\nthrow new RuntimeException('GEHEIM-SQL SELECT * FROM users /srv/x.php');\n");
file_put_contents($tmp . '/site/boomjson.php', "<?php\nrequire __DIR__ . '/inc/core/common.php';\nheader('Content-Type: application/json');\nthrow new RuntimeException('GEHEIM');\n");
file_put_contents($tmp . '/site/denied.php', "<?php\nrequire __DIR__ . '/inc/core/common.php';\nrequire_once __DIR__ . '/inc/core/auth.php';\nrender_notice_page(403, '⛔', 'Kein Zugriff', 'Dafür fehlt deiner Rolle das Recht „<i>x</i>“.');\n");
$port = 18000 + random_int(100, 900);
$log = $tmp . '/php.log';
$proc = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-S', "127.0.0.1:$port", '-t', $tmp . '/site'], [1 => ['file', $tmp . '/out', 'w'], 2 => ['file', $tmp . '/err', 'w']], $pipes);
for ($i = 0; $i < 30; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }
function get(string $path, array $hdr = []): array {
    global $port;
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10, 'header' => implode("\r\n", $hdr)]]);
    $b = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $st = 0; $h = [];
    foreach ($http_response_header ?? [] as $l) { if (preg_match('~^HTTP/\S+ (\d+)~', $l, $m)) $st = (int)$m[1]; elseif (strpos($l, ':') !== false) { [$k, $v] = explode(':', $l, 2); $h[strtolower(trim($k))] = trim($v); } }
    return [$st, $h, (string)$b];
}
foreach ($codes as $c) {
    [$st, $h, $b] = get('/errors.php?c=' . $c);
    t($st === $c && strpos($h['x-robots-tag'] ?? '', 'noindex') !== false && strpos($h['cache-control'] ?? '', 'no-store') !== false, "errors.php?c=$c → Status $c, noindex, no-store");
}
t(get('/errors.php?c=999')[0] === 404 && get('/errors.php?c=abc')[0] === 404 && get('/errors.php')[0] === 404, 'unbekannter Code → 404');
t((get('/errors.php?c=429')[1]['retry-after'] ?? '') === '60', '429: Retry-After 60');
t((int)(get('/errors.php?c=503')[1]['retry-after'] ?? 0) >= 60, '503: Retry-After');
t(strpos(get('/errors.php?c=405')[1]['allow'] ?? '', 'GET') !== false, '405: Allow');
[$st, $h, $b] = get('/errors.php?c=404&x=<script>');
t(strpos($b, '<script>alert') === false && preg_match('/class="ge-path"/', $b) === 0, 'Vorschau 404 ohne Pfadanzeige');
[$st, $h, $b] = get('/boom.php');
preg_match('/GN-[0-9A-F]{8}/', $b, $mm); $rid = $mm[0] ?? '';
t($st === 500 && $rid !== '' && stripos($b, 'GEHEIM') === false && stripos($b, 'boom.php') === false && strpos($b, 'SELECT') === false && stripos($b, 'RuntimeException') === false, 'unbehandelte Ausnahme → 500, Fehler-ID, keine Interna');
$lg = is_file($log) ? file_get_contents($log) : '';
t($rid !== '' && strpos($lg, $rid) !== false && strpos($lg, 'GEHEIM') !== false, 'Fehler-ID steht mit Einzelheiten im PHP-Fehlerprotokoll');
[$st, $h, $b] = get('/boomjson.php');
$j = json_decode($b, true);
t($st === 500 && is_array($j) && ($j['code'] ?? 0) === 500 && preg_match('/^GN-[0-9A-F]{8}$/', $j['id'] ?? '') && stripos($b, 'GEHEIM') === false, 'JSON-Aufrufer bekommen JSON ohne Interna');
[$st, $h, $b] = get('/boom.php', ['Accept: application/json']);
t($st === 500 && json_decode($b, true)['code'] === 500, 'Accept: application/json → JSON');
[$st, $h, $b] = get('/denied.php');
t($st === 403 && strpos($b, 'Zutritt verweigert') !== false && strpos($b, '<i>x</i>') === false && strpos($b, '&lt;i&gt;x&lt;/i&gt;') !== false, 'render_notice_page(403): neue Seite, Text maskiert');
// go.php (404-Rückfall) mit bösem Pfad
[$st, $h, $b] = get('/go.php', []);
t($st === 404 && strpos($b, 'Seite nicht gefunden') !== false, 'go.php → 404-Seite');
foreach (['inc/core/auth.php' => 'render_error_page(503', 'go.php' => 'render_error_page(404'] as $f => $needle) t(strpos(file_get_contents($root . '/' . $f), $needle) !== false, "$f nutzt den gemeinsamen Renderer");
$ht = file_get_contents($root . '/.htaccess');
foreach ([400, 401, 403, 405, 408, 410, 413, 429] as $c) t(strpos($ht, "ErrorDocument $c /errors.php?c=$c") !== false, ".htaccess ErrorDocument $c");
foreach ([500, 502, 503, 504] as $c) t(strpos($ht, "ErrorDocument $c /errors/$c.html") !== false, ".htaccess ErrorDocument $c statisch");
t(strpos(root_src($root), 'error_page 502 /__gn_err/502.html') !== false, 'nginx: error_page für 502 (Root-Script)');

proc_terminate($proc); proc_close($proc); rmrf($tmp);
echo "\n$n Prüfungen, $fails Fehler\n";
exit($fails ? 1 : 0);
