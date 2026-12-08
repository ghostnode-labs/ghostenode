<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Fusion „Hüter-Zentrale“ (3hueter-Zentrale.php) → „D2 Nexus“ (d2nexus.php, Bereich Tools & Guides):
 * 301 von 3hueter-Zentrale.php nach d2nexus.php#tools (Abfrage bleibt), genau ein Eintrag in der Leiste, Seitenregister,
 * Seitenleiste links (hubside.css/js, Furry Hub nutzt dieselbe), alle Link-Kategorien und -Links gerendert (Fremdlinks mit
 * rel="noopener noreferrer"), Hub-Datei bleibt für Link-Check/Suche/Dashboard, Bearbeiten nur mit Recht links.edit.
 * Nur Testdaten (Wegwerf-Ordner, Mock-Server php -S, vorbefüllter Cache statt Bungie/GitHub) – keine echten Konten.
 *   php tools/tests/d2merge_test.php            (SQLite)
 *   php my.php tools/tests/d2merge_test.php     (gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnd2m-' . bin2hex(random_bytes(4));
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
t(count(array_keys($keys, 'd2nexus.php', true)) === 1, 'Leiste (Gast): genau ein Eintrag d2nexus.php');
t(!in_array('3hueter-Zentrale.php', $keys, true), 'Leiste (Gast): kein Eintrag 3hueter-Zentrale.php mehr');
$src = (string)file_get_contents($root . '/inc/core/sitenav.php');
t(str_contains($src, "'d2nexus.php' => 'Destiny 2: Reset, Xûr, App, Builds, Guides'") && !str_contains($src, "'3hueter-Zentrale.php'"), 'sitenav.php: Untertitel „Destiny 2: Reset, Xûr, App, Builds, Guides“, 3hueter-Zentrale.php entfernt');

// ---------- Seitenregister ----------
$row = $db->query("SELECT * FROM pages WHERE slug = '3hueter-Zentrale.php'")->fetch(PDO::FETCH_ASSOC);
t($row && page_href($row) === 'd2nexus.php#tools', 'Register: 3hueter-Zentrale.php zeigt auf d2nexus.php#tools');
t($row && page_is_merged($row) && !page_visible_in_index($row, false) && !page_visible_in_index($row, true), 'Register: 3hueter-Zentrale.php in keinem Index/Menü (auch nicht im Bearbeiten-Modus)');
t($row && page_merged_label($row) === 'D2 Nexus', 'Register: Anzeigename der Zielseite „D2 Nexus“ (Suche/Dashboard)');
$d2 = $db->query("SELECT * FROM pages WHERE slug = 'd2nexus.php'")->fetch(PDO::FETCH_ASSOC);
t($d2 && page_visible_in_index($d2, false) && page_href($d2) === 'd2nexus.php', 'Register: d2nexus.php bleibt sichtbar');
$fu = $db->query("SELECT * FROM pages WHERE slug = 'furry.php'")->fetch(PDO::FETCH_ASSOC);
t($fu && page_is_merged($fu) && page_merged_label($fu) === 'Furry Hub', 'Register: Furry-Fusion unverändert (Furry Hub)');

// ---------- Hub-Datei: Marker, Daten ----------
define('LINKS_ONLY', true);
$cats = include $root . '/3hueter-Zentrale.php';
$total = 0; foreach ($cats as $c => $tools) $total += count($tools);
t(is_array($cats) && count($cats) >= 5 && $total >= 20, 'Hub-Datei liefert mit LINKS_ONLY die Kategorien (' . count($cats) . ') und Links (' . $total . ')');
$fy = (string)file_get_contents($root . '/3hueter-Zentrale.php');
t(str_contains($fy, "if (defined('LINKS_ONLY')) return \$categories;") && !str_contains($fy, 'display_errors'), '3hueter-Zentrale.php: Hub-Marker bleibt (Link-Check, Suche, Dashboard)');
t(in_array('3hueter-Zentrale.php', array_map('basename', hub_files_for_test($root)), true), 'Link-Check findet die Hub-Datei weiterhin');
function hub_files_for_test(string $root): array { $o = []; foreach (glob($root . '/*.php') as $f) if (str_contains((string)file_get_contents($f), "if (defined('LINKS_ONLY')) return \$categories;")) $o[] = $f; return $o; }

// ---------- Vorbefüllter Cache (kein Bungie/GitHub im Test) ----------
$cd = DATA_DIR . '/cache/d2'; @mkdir($cd, 0755, true);
file_put_contents($cd . '/release.json', json_encode(['v' => '9.9.9', 'date' => '2026-12-01T10:00:00Z', 'url' => 'https://example.test/rel', 'assets' => [['name' => 'D2-Nexus-9.9.9-Setup.exe', 'url' => 'https://example.test/setup.exe', 'size' => 5242880]]]));
file_put_contents($cd . '/overview.json', json_encode(['at' => time(), 'milestones' => [['name' => 'Testmeilenstein', 'image' => '/img/x.jpg', 'desc' => 'Beschreibung', 'activities' => ['Aktivität Eins']]],
    'xur' => ['items' => [['name' => 'Testexot', 'icon' => '/i.png', 'type' => 'Rüstung', 'exotic' => true, 'costs' => ['3 Splitter']]]],
    'news' => [['title' => 'Testnews', 'link' => 'https://news.example/1', 'image' => '/n.jpg', 'date' => '2026-12-01', 'desc' => 'Text']]]));

// ---------- HTTP über Mock-Server ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if (in_array($f, ["3hueter-Zentrale.php", "d2nexus.php"], true)) { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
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
[$c1, $h1] = $http('/3hueter-Zentrale.php');
t($c1 === 301 && preg_match('/^Location: d2nexus\.php#tools\s*$/mi', $h1) === 1, '3hueter-Zentrale.php → 301 nach d2nexus.php#tools');
[$c2, $h2] = $http('/3hueter-Zentrale.php?msg=Gespeichert');
t($c2 === 301 && preg_match('/^Location: d2nexus\.php\?msg=Gespeichert#tools\s*$/mi', $h2) === 1, '3hueter-Zentrale.php?msg=… → 301, Abfrage bleibt erhalten');

[$c3, , $b3] = $http('/d2nexus.php');
t($c3 === 200, 'd2nexus.php: 200');
t(str_contains($b3, 'class="hs-side"') && str_contains($b3, 'id="hsTabs"') && str_contains($b3, 'id="hsToggle"') && str_contains($b3, 'aria-controls="hsTabs"') && str_contains($b3, 'assets/css/hubside.css') && str_contains($b3, 'assets/js/hubside.js'), 'd2nexus.php: Seitenleiste mit Knopf für schmale Anzeige (hubside.css/js)');
foreach (['top', 'download', 'overview', 'xur', 'week', 'news', 'tools'] as $id)
    t(str_contains($b3, 'href="#' . $id . '"') && preg_match('/id="' . $id . '"/', $b3) === 1, 'd2nexus.php: Eintrag und Ziel „' . $id . '“ vorhanden');
t(str_contains($b3, 'Hüter-Zentrale') && str_contains($b3, 'Alle Tools') && str_contains($b3, 'D2 Nexus'), 'd2nexus.php: Gruppen „D2 Nexus“ und „Hüter-Zentrale“ in der Leiste');
// Alle Kategorien und Links der Hub-Datei erscheinen: Leisteneintrag je Kategorie + Karte je Link
$ci = 0; $missing = [];
foreach ($cats as $cn => $tools) {
    if (!str_contains($b3, 'href="#tools-' . $ci . '"') || !str_contains($b3, 'id="tools-' . $ci . '"') || !str_contains($b3, htmlspecialchars($cn, ENT_QUOTES))) $missing[] = $cn;
    $ci++;
    foreach ($tools as $tl) if (!str_contains($b3, htmlspecialchars($tl['url'], ENT_QUOTES))) $missing[] = $tl['title'];
}
t(!$missing, 'd2nexus.php: alle ' . count($cats) . ' Kategorien (Leiste + Abschnitt) und alle ' . $total . ' Links gerendert' . ($missing ? ' – fehlt: ' . implode(', ', $missing) : ''));
t(preg_match_all('/class="card-wrap sz-(s|m|xl)"/', $b3) === $total, 'd2nexus.php: jede Link-Karte ist eine Kachel im Raster (' . $total . ')');
t(substr_count($b3, 'class="card-wrap sz-xl"') + substr_count($b3, 'class="card-wrap sz-m"') > 0, 'd2nexus.php: letzte Reihe je Kategorie wird gefüllt (M/XL)');
preg_match_all('/<a href="https?:\/\/(?!site\.test)[^"]*" class="card"[^>]*>/', $b3, $mm);
t(count($mm[0]) === $total && !array_filter($mm[0], fn($a) => !str_contains($a, 'target="_blank"') || !str_contains($a, 'rel="noopener noreferrer"')), 'd2nexus.php: Link-Karten mit target="_blank" rel="noopener noreferrer"');
t(str_contains($b3, 'Testexot') && str_contains($b3, 'Testmeilenstein') && str_contains($b3, 'Testnews') && str_contains($b3, 'Windows-Installer'), 'd2nexus.php: bisherige Funktionen (Xûr, Woche, News, Download) bleiben');
t(!preg_match('/<script(?![^>]*\bsrc=)/', (string)file_get_contents($root . '/d2nexus.php')) && str_contains($b3, 'assets/js/hubside.js'), 'd2nexus.php: Seite selbst ohne Inline-Skripte (nur assets/js/*.js)');
t(!str_contains($b3, 'data-hub-open') && !str_contains($b3, 'hubLinkModal'), 'd2nexus.php: ohne Recht links.edit keine Bearbeiten-Knöpfe/Dialoge');
t(substr_count($b3, 'id="searchInput"') === 1 && substr_count($b3, 'class="auth-corner') <= 1, 'd2nexus.php: Suche einmal, Anmelde-Leiste höchstens einmal');
t(!str_contains($b3, 'id="admin"') && !str_contains($b3, 'd2_oauth'), 'd2nexus.php: Verwaltung nur mit Recht system.manage');

// ohne Live-Daten (kein Bungie-Key): Hinweis, kein Xûr/Woche/News in der Leiste
@unlink($cd . '/overview.json');
[$c4, , $b4] = $http('/d2nexus.php');
t($c4 === 200 && !str_contains($b4, 'href="#week"') && !str_contains($b4, 'href="#news"') && !str_contains($b4, 'href="#xur"') && str_contains($b4, 'href="#tools"') && str_contains($b4, 'Live-Daten'), 'd2nexus.php ohne Key: Leiste ohne Woche/News/Xûr, Tools bleiben');

// ---------- Quelltext-Regeln ----------
$php = (string)file_get_contents($root . '/d2nexus.php');
t(str_contains($php, "hub_handle_post(__DIR__ . '/3hueter-Zentrale.php'"), 'd2nexus.php: Bearbeiten geht über hub_handle_post (Recht links.edit) auf die bisherige Datei links_3hueter-Zentrale.json');
t(strpos($php, 'hub_handle_post(') < strpos($php, "guard_post('system.manage')"), 'd2nexus.php: Hub-Beiträge werden vor dem Admin-Handler behandelt');
t(!str_contains($php, 'd2auth') || !preg_match('/d2auth\.php[\'"]\s*\)/', $php), 'd2nexus.php: Bungie-OAuth-Broker unberührt');
$css = (string)file_get_contents($root . '/assets/css/hubside.css'); $fcss = (string)file_get_contents($root . '/assets/css/furhub.css');
t(str_contains($css, 'position: sticky') && str_contains($css, 'max-width: 700px') && str_contains($css, 'min-height: 36px') && str_contains($css, 'min-height: 44px') && str_contains($css, 'focus-visible') && str_contains($css, 'aria-current'), 'hubside.css: sticky, Handy-Knopf ≤ 700 px, Einträge ≥ 36/44 px, Fokusring, aria-current');
t(str_contains((string)file_get_contents($root . '/furhub.php'), 'assets/css/hubside.css') && !str_contains($fcss, '.fh-side') && !str_contains($fcss, '.fh-tabs'), 'furhub: nutzt dieselbe hubside.css, eigene Leisten-Regeln entfernt');

if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
