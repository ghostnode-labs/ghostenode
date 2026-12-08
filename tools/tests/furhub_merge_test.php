<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Fusion „Furry Community Hub“ (furry.php) → „Furry Hub“ (furhub.php, Bereich Community):
 * 301 von furry.php nach furhub.php#community (Abfrage bleibt), genau ein Eintrag in der Leiste, alte Hub-Zuordnung (furry.php)
 * bleibt für Link-Check/Suche/Dashboard, 18+-Einträge erscheinen auf der Seite nie, Seitenleiste statt Reiterleiste.
 * Nur Testdaten (Wegwerf-Ordner, Mock-Server php -S) – keine echten Konten.
 *   php tools/tests/furhub_merge_test.php            (SQLite)
 *   php my.php tools/tests/furhub_merge_test.php     (gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnfm-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/events.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/hub.php';
require $root . '/inc/modules/linkcheck.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
pages_sync();
if (!auth_account()) auth_create('own' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');

// ---------- Leiste: genau ein Eintrag ----------
$m = sitenav_model(null);
$keys = []; foreach ($m['groups'] as $g => [, , , $items]) foreach ($items as $i) $keys[] = $i['key'];
t(count(array_keys($keys, 'furhub.php', true)) === 1, 'Leiste (Gast): genau ein Eintrag furhub.php');
t(!in_array('furry.php', $keys, true), 'Leiste (Gast): kein Eintrag furry.php mehr');
$src = (string)file_get_contents($root . '/inc/core/sitenav.php');
t(str_contains($src, "'furhub.php' => 'Fursona, Spiele, Cons, Stammtische, Shops'") && !str_contains($src, "'furry.php'"), 'sitenav.php: Untertitel „Fursona, Spiele, Cons, Stammtische, Shops“, furry.php entfernt');

// ---------- Seitenregister ----------
$row = $db->query("SELECT * FROM pages WHERE slug = 'furry.php'")->fetch(PDO::FETCH_ASSOC);
t($row && page_href($row) === 'furhub.php#community', 'Register: furry.php zeigt auf furhub.php#community');
t($row && page_is_merged($row) && !page_visible_in_index($row, false) && !page_visible_in_index($row, true), 'Register: furry.php in keinem Index/Menü (auch nicht im Bearbeiten-Modus)');
$fh = $db->query("SELECT * FROM pages WHERE slug = 'furhub.php'")->fetch(PDO::FETCH_ASSOC);
t($fh && page_visible_in_index($fh, false) && page_href($fh) === 'furhub.php', 'Register: furhub.php bleibt sichtbar');

// ---------- Hub-Daten: Zuordnung furry.php bleibt, 18+ getrennt ----------
$cats = [
    'Cons & Treffen' => [['title' => 'Test-Con', 'url' => 'https://con.example/', 'desc' => 'Eine Con', 'icon' => '🎪']],
    'Shops' => [['title' => 'Test-Shop', 'url' => 'https://shop.example/', 'desc' => 'Ein Shop', 'icon' => '🛒'], ['title' => 'Markierter Link', 'url' => 'https://nsfw-flag.example/', 'desc' => 'x', 'icon' => '🔞', 'nsfw' => true]],
    '18+ Bereich' => [['title' => 'Kategorie-Link', 'url' => 'https://nsfw-cat.example/', 'desc' => 'y', 'icon' => '🔞']],
];
save_json(hub_data_file($root . '/furry.php'), $cats);
$all = collect_hub_links();
t(isset($all['https://con.example/']) && in_array('furry.php', $all['https://con.example/']['hubs'], true), 'collect_hub_links: Links der Furry-Sammlung weiter mit Hub furry.php');
t(!empty($all['https://nsfw-flag.example/']['nsfw']) && !empty($all['https://nsfw-cat.example/']['nsfw']), 'collect_hub_links: 18+-Einträge weiter als NSFW markiert');

// ---------- HTTP über Mock-Server ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if (in_array($f, ["furry.php", "furhub.php"], true)) { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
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
[$c1, $h1] = $http('/furry.php');
t($c1 === 301 && preg_match('/^Location: furhub\.php#community\s*$/mi', $h1) === 1, 'furry.php → 301 nach furhub.php#community');
[$c2, $h2] = $http('/furry.php?msg=Gespeichert');
t($c2 === 301 && preg_match('/^Location: furhub\.php\?msg=Gespeichert#community\s*$/mi', $h2) === 1, 'furry.php?msg=… → 301, Abfrage bleibt erhalten');
[$c3, , $b3] = $http('/furhub.php');
t($c3 === 200 && str_contains($b3, 'class="fh-side"') && str_contains($b3, 'id="fhTabs"') && str_contains($b3, 'id="fhSideToggle"'), 'furhub.php: Seitenleiste mit Knopf für schmale Anzeige');
t(str_contains($b3, 'data-tab="community"') && str_contains($b3, 'data-panel="community"') && str_contains($b3, 'data-tab="gallery"') && str_contains($b3, 'data-tab="overview"'), 'furhub.php: Bereiche Community (Links) und Galerie vorhanden');
t(!str_contains($b3, 'role="tablist"'), 'furhub.php: keine Reiterleiste mehr');
t(str_contains($b3, 'Test-Con') && str_contains($b3, 'Test-Shop'), 'furhub.php: Cons/Shops der früheren furry.php sichtbar (gespeicherte Daten)');
t(!str_contains($b3, 'Markierter Link') && !str_contains($b3, 'nsfw-flag.example') && !str_contains($b3, 'Kategorie-Link') && !str_contains($b3, 'nsfw-cat.example') && !str_contains($b3, '18+ Bereich'), 'furhub.php: 18+-Einträge (Markierung und 18+-Kategorie) werden nie angezeigt');
// Besucher sehen keine Bearbeiten-Knöpfe
t(!str_contains($b3, 'data-hub-open') && !str_contains($b3, 'hubLinkModal'), 'furhub.php: ohne Recht links.edit keine Bearbeiten-Knöpfe/Dialoge');
t(substr_count($b3, 'id="searchInput"') === 1 && substr_count($b3, 'class="auth-corner') <= 1, 'furhub.php: Suche einmal, Anmelde-Leiste höchstens einmal');

// ---------- Quelltext-Regeln ----------
$php = (string)file_get_contents($root . '/furhub.php');
t(str_contains($php, "hub_handle_post(__DIR__ . '/furry.php'"), 'furhub.php: Bearbeiten geht über hub_handle_post (Recht links.edit) auf die bisherige Datei links_furry.json');
$fy = (string)file_get_contents($root . '/furry.php');
t(str_contains($fy, "if (defined('LINKS_ONLY')) return \$categories;") && !str_contains($fy, 'display_errors'), 'furry.php: Hub-Marker bleibt, keine Fehleranzeige mehr');

if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
