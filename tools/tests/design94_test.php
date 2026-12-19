<?php
/**
 * Tests für 9.4 Design-System + gemeinsames Widget-Layout (nur Testdaten, kein echtes Konto, kein Netz):
 *   – tokens.css ist aktuell (aus assets/design/tokens.json), components.css passt zur Prüfsumme in tokens.json
 *   – Kontrast ≥ 4,5:1 für alle Paare in jedem Thema (GhostNode, Hell, Warm)
 *   – tokens.css + components.css werden auf jeder Seite vor hig.css eingebunden; HUD-Variablen zeigen auf die Tokens (mit Rückfallwert)
 *   – Widget-Layout-Format: Beispiel-Dateien (gleich im App-Repo) gültig/ungültig, Umwandlung Webseite ⇄ Datei, keine Inhalte
 *   – HTTP: design.php öffentlich, layout_export / layout_import (Anmeldung, CSRF, strenge Prüfung)
 *   php tools/tests/design94_test.php              (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/design94_test.php       (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnd94-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data/cache', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/widgets.php';
require_once $root . '/inc/core/design.php';
require_once $root . '/inc/core/widgetlayout.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';

// ---------- Tokens ----------
$tok = design_tokens();
t((string)@file_get_contents(DESIGN_TOKENS_CSS) === design_tokens_css_expected(), 'assets/css/tokens.css ist aktuell (sonst: php tools/build-tokens.php)');
t(($tok['components_sha256'] ?? '') === hash_file('sha256', DESIGN_COMPONENTS_CSS), 'components.css passt zur Prüfsumme in tokens.json (gleiche Datei wie im App-Repo)');
t(array_keys($tok['themes']) === ['ghostnode', 'light', 'warm'], 'Themen: GhostNode (Standard), Hell, Warm');
$rep = design_contrast_report($tok);
$badc = array_values(array_filter($rep, fn($r) => !$r[4]));
t(count($rep) >= 50 && !$badc, 'Kontrast ≥ 4,5:1 in jedem Thema (' . count($rep) . ' Paare)' . ($badc ? ' ' . json_encode($badc) : ''));
t(abs(design_contrast('#000000', '#ffffff') - 21.0) < 0.01 && abs(design_contrast('#777777', '#ffffff') - 4.48) < 0.01, 'Kontrast-Formel (21:1, #777 auf Weiß 4,48:1)');
t(design_contrast('rgba(0,0,0,.5)', '#fff') === 0.0, 'Kontrast: nur Hex-Farben');
$all = true;
foreach ($tok['text'] as $v) { $px = str_ends_with($v, 'rem') ? (float)$v * 16 : (float)$v; if ($px < 12) $all = false; }
t($all, 'Schriftgrößen ≥ 12 px');
t((float)$tok['hit']['desktop'] >= 28 && (float)$tok['hit']['touch'] >= 44, 'Klickflächen 28 px / Touch 44 px');
$css = (string)file_get_contents(DESIGN_TOKENS_CSS);
t(str_contains($css, ':root[data-site-theme="warm"] {') && str_contains($css, 'prefers-reduced-motion') && str_contains($css, '--gn-accent-rgb: 56, 213, 230;'), 'tokens.css: Warm-Selektor, weniger Bewegung, RGB-Werte');
$hud = (string)file_get_contents($root . '/assets/css/hud.css');
t(str_contains($hud, '--accent-cyan: var(--gn-accent, #38d5e6);') && str_contains($hud, '--bg-color: var(--gn-bg, #040609);'), 'hud.css: Variablen zeigen auf Tokens, Rückfall = bisheriger Wert (Standard-Look unverändert)');
$comp = (string)file_get_contents(DESIGN_COMPONENTS_CSS);
$cls = ['.gn-card', '.gn-btn-primary', '.gn-btn-secondary', '.gn-btn-danger', '.gn-chip', '.gn-toggle', '.gn-input', '.gn-tabs', '.gn-tab', '.gn-badge', '.gn-empty', '.gn-toast', 'focus-visible', 'prefers-reduced-motion', 'forced-colors'];
t(!array_filter($cls, fn($c) => !str_contains($comp, $c)), 'components.css: alle Bausteine + Fokus + Systemeinstellungen');
t(!preg_match('/#[0-9a-f]{3,6}\b/i', preg_replace('~/\*.*?\*/~s', '', $comp)), 'components.css: keine festen Farben (nur Tokens)');
// a11y_fix bindet tokens.css vor </head> ein (vor hig.css am Ende)
require_once $root . '/inc/core/sitenav.php';
$html = a11y_fix('<!doctype html><html><head><title>x</title></head><body><main>Hallo</main></body></html>');
$pt = strpos($html, 'assets/css/tokens.css'); $pc = strpos($html, 'assets/css/components.css'); $ph = strpos($html, 'assets/css/hig.css'); $pw = strpos($html, 'theme-warm.css');
t($pt !== false && $pc !== false && $ph !== false && $pt < $ph && $pc < $ph && $pt < $pw && $pt < strpos($html, '</head>'), 'jede Seite: tokens.css + components.css im Kopf, vor hig.css und Warm');
t(substr_count(a11y_fix($html), 'assets/css/tokens.css') === 1, 'kein doppeltes Einbinden');

// ---------- Widget-Layout-Format ----------
$fx = __DIR__ . '/fixtures/widget-layout';
$files = glob($fx . '/*.json');
t(count($files) >= 15, 'Beispiel-Dateien vorhanden (' . count($files) . ')');
foreach ($files as $f) {
    $b = basename($f);
    if (str_starts_with($b, 'valid-')) t(!throws(fn() => wl_parse((string)file_get_contents($f))), 'gültig: ' . $b);
    else t(throws(fn() => wl_parse((string)file_get_contents($f)), '/abgelehnt|ungültige|zu groß/'), 'abgelehnt: ' . $b);
}
$full = wl_parse((string)file_get_contents($fx . '/valid-full.json'));
t($full['items'][1] === ['id' => 'friends', 'size' => 'm', 'hidden' => false] && $full['page'] === 'home:overview', 'hidden ist optional (Standard false), page bleibt');
t(throws(fn() => wl_parse(str_repeat(' ', 16385) . '{}'), '/zu groß/'), 'mehr als 16 KB → abgelehnt');
t(throws(fn() => wl_parse('{nope'), '/JSON/'), 'kaputtes JSON → abgelehnt');

$avail = ['clock' => ['size' => 's'], 'vrchat' => ['size' => 's'], 'feed' => ['size' => 'm'], 'weather' => ['size' => 's'], 'notes' => ['size' => 's'], 'rss' => ['size' => 'm'], 'broken' => ['size' => 's', 'error' => 'x']];
$r = wl_to_web($full, $avail);
t(array_column($r['layout'], 'type') === ['clock', 'vrchat', 'feed', 'weather', 'notes'] && $r['skipped'] === 1, 'Import: gemeinsame Kennungen → Webseiten-Widgets, App-Widget übersprungen');
t(array_column($r['layout'], 'size') === ['s', 'm', 'l', 's', 'xl'] && count($r['hidden']) === 1 && $r['hidden'][0] === $r['layout'][2]['uid'], 'Import: Größen und „ausgeblendet“ übernommen');
t(!array_filter($r['layout'], fn($w) => $w['cfg'] !== [] || !preg_match('/^[0-9a-f]{10}$/', $w['uid'])), 'Import: frische IDs, keine Einstellungen');
$r2 = wl_to_web(wl_validate(['format' => WL_FORMAT, 'version' => 1, 'columns' => 4, 'items' => [['id' => 'web:broken', 'size' => 's'], ['id' => 'web:nope', 'size' => 's'], ['id' => 'web:clock', 'size' => 'm'], ['id' => 'clock', 'size' => 's']]]), $avail);
t(count($r2['layout']) === 1 && $r2['layout'][0]['size'] === 'm' && $r2['skipped'] === 3, 'Import: defekte/unbekannte Widgets und doppelte Typen übersprungen');
$lay = [['uid' => 'a1', 'type' => 'clock', 'size' => 's', 'cfg' => ['_title' => 'Privat', 'city' => 'Berlin']], ['uid' => 'b2', 'type' => 'rss', 'size' => 'm', 'cfg' => ['url' => 'https://secret.example/feed']],
    ['uid' => 'c3', 'type' => 'rss', 'size' => 'l', 'cfg' => []], ['uid' => 'd4', 'type' => 'vrchat', 'size' => 'bogus', 'cfg' => []]];
$ex = wl_from_web($lay, ['b2']);
$exj = json_encode($ex);
t($ex['items'] === [['id' => 'clock', 'size' => 's', 'hidden' => false], ['id' => 'web:rss', 'size' => 'm', 'hidden' => true], ['id' => 'friends', 'size' => 'm', 'hidden' => false]], 'Export: Kennungen, Größen, ausgeblendet; doppelte Typen einmal');
t(!str_contains($exj, 'Berlin') && !str_contains($exj, 'secret') && !str_contains($exj, 'Privat') && !str_contains($exj, 'a1'), 'Export: keine Inhalte, Titel oder IDs');
t(wl_validate(json_decode($exj, true)) === $ex, 'Export besteht die eigene strenge Prüfung');

// ---------- HTTP ----------
$db = site_db();
$tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['D94' . $tag]); $rid = (int)$db->lastInsertId();
$uid = auth_create('dsg' . $tag, 'Test-Passwort-123!', $rid, 'Dsg ' . $tag);
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["design.php", "widgets.php", "dashboard.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = [], bool $csrf = true): array {
    global $port;
    if ($post !== null && $csrf) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    $r = req('/design.php');
    t($r['code'] === 200 && str_contains($r['body'], 'class="ds-grid nx-masonry"') && preg_match('/class="gn-card sz-(s|m|l|xl)/', $r['body']) && str_contains($r['body'], 'gn-btn-primary')
        && str_contains($r['body'], 'assets/css/tokens.css') && str_contains($r['body'], 'assets/css/components.css'), 'design.php: öffentlich, 4er-Raster, Bausteine, Tokens geladen');
    t(substr_count($r['body'], 'gn-btn-primary"') === 1 && !str_contains($r['body'], '✗'), 'design.php: eine Hauptaktion, keine Kontrast-Fehler');
    $r = req('/widgets.php?act=layout_export');
    t($r['code'] === 400 && str_contains($r['body'], 'anmelden'), 'Export ohne Anmeldung → abgelehnt');
    $jar = $tmp . '/jar'; req('/__testlogin/' . $uid, $jar);
    $data = (string)file_get_contents($fx . '/valid-full.json');
    $r = req('/widgets.php', $jar, ['act' => 'layout_import', 'data' => $data], $same, false);
    t($r['code'] >= 400 && !str_contains($r['body'], '"widgets"'), 'Import ohne CSRF-Token → abgelehnt');
    $r = req('/widgets.php', $jar, ['act' => 'layout_import', 'data' => $data], $same);
    $j = json_decode($r['body'], true);
    t($r['code'] === 200 && ($j['ok'] ?? false) && ($j['widgets'] ?? 0) >= 3, 'Import mit Anmeldung + CSRF: eigenes Dashboard angelegt (' . ($j['widgets'] ?? '?') . ' Widgets, ' . ($j['skipped'] ?? '?') . ' übersprungen)');
    $r = req('/widgets.php', $jar, ['act' => 'prefs_import', 'data' => $data], $same);
    t($r['code'] === 200 && (json_decode($r['body'], true)['widgets'] ?? 0) >= 3, 'bisheriger Import-Knopf erkennt das Layout-Format');
    $r = req('/widgets.php', $jar, ['act' => 'layout_import', 'data' => (string)file_get_contents($fx . '/bad-item-extra-key.json')], $same);
    t($r['code'] === 400 && str_contains($r['body'], 'abgelehnt'), 'Import: ungültige Datei → abgelehnt');
    $r = req('/widgets.php?act=layout_export', $jar);
    $e = json_decode($r['body'], true);
    t($r['code'] === 200 && str_contains($r['head'], 'ghostnode-widget-layout_') && is_array($e) && !throws(fn() => wl_validate($e)) && ($e['page'] ?? '') === 'dashboard', 'Export: gültige Datei zum Herunterladen');
    $ids = array_column($e['items'] ?? [], 'id');
    t(in_array('clock', $ids, true) && in_array('friends', $ids, true) && !in_array('app:chat', $ids, true), 'Export nach Import: gleiche gemeinsame Widgets (' . implode(',', $ids) . ')');
    $hid = array_values(array_filter($e['items'] ?? [], fn($x) => $x['hidden']));
    t(count($hid) === 1 && $hid[0]['id'] === 'news', '„ausgeblendet“ übersteht den Rundweg');
    $r = req('/dashboard.php', $jar);
    t($r['code'] === 200 && str_contains($r['body'], 'act=layout_export'), 'Dashboard: Knopf „Layout für VRC Nexus“');
} finally {
    proc_terminate($proc);
    if (getenv('KEEP_TMP')) echo "tmp: $tmp\n"; else rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok ($engine)\n";
exit($fails ? 1 : 0);
