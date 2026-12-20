<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Öffentliche Seite „Quellen & Lizenzen“: Gast-Ansicht, Liste gleich mit docs/third-party.md, keine 18+-Wörter für Gäste.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gn-lizenzen-' . bin2hex(random_bytes(5));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test';
$_SERVER['HTTPS'] = 'on';
$_SERVER['SCRIPT_NAME'] = '/lizenzen.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$root = dirname(__DIR__, 2);
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/lizenzen.php';
session_save_path($tmp);
session_start();
if (!auth_configured()) auth_create('testowner', bin2hex(random_bytes(16)), 1, 'Test');
pages_sync();
function fail(string $m): void { throw new RuntimeException($m); }

// 1. JSON gültig, Pflichtfelder, Arten
$raw = file_get_contents($root . '/inc/data/third-party.json');
$json = json_decode((string)$raw, true);
if (!is_array($json) || json_last_error() !== JSON_ERROR_NONE) fail('JSON ungültig');
foreach ($json as $i => $e) {
    foreach (['kind', 'name', 'licence', 'where'] as $k) if (!isset($e[$k]) || $e[$k] === '') fail("Eintrag $i ohne $k");
    if (!isset(LZ_KINDS[$e['kind']])) fail("Eintrag $i: unbekannte Art " . $e['kind']);
    if (!empty($e['source_url']) && lz_url($e['source_url']) === '') fail("Eintrag $i: Quelle nicht https");
}

// 2. docs/third-party.md ↔ JSON (Zeilen der Tabellen „Webseite“, „Root-Server“, „Nur gelesen“; Name = Anfang der ersten Zelle)
$rows = [];
$sec = ''; 
foreach (explode("\n", (string)file_get_contents($root . '/docs/third-party.md')) as $l) {
    if (str_starts_with($l, '## ')) $sec = substr($l, 3);
    if (!str_starts_with($l, '| ') || str_starts_with($l, '| Was') || str_starts_with($l, '|---')) continue;
    if ($sec !== '' && !str_starts_with($sec, 'Programme') && !str_starts_with($sec, 'Nur gelesen')) continue;
    $cells = preg_split('/(?<!\\\\)\|/', trim($l, "| \t"));
    // ein „|“ im Text (auch in `…`) muss als „\|“ stehen, sonst verrutschen die Spalten (Was | Wo | Quelle | Lizenz | Stand)
    if (!str_starts_with($sec, 'Nur gelesen') && count($cells) !== 5) fail('md-Zeile mit ' . count($cells) . ' statt 5 Spalten: ' . mb_substr($l, 0, 60));
    $rows[] = str_replace(['`', '**'], '', trim($cells[0]));
}
if (count($rows) !== count($json)) fail('Zeilen md ' . count($rows) . ' ≠ Einträge JSON ' . count($json));
foreach ($rows as $i => $cell) {
    if (!str_starts_with($cell, (string)$json[$i]['name'])) fail("Zeile $i: „" . substr($cell, 0, 50) . "“ ≠ JSON „" . $json[$i]['name'] . '“');
}

// 3. Gast: Seite rendern
function render(): string {
    global $root;
    ob_start();
    require $root . '/lizenzen.php';
    return (string)ob_get_clean();
}
$page = render();
if (preg_match('~<script\b(?![^>]*\bsrc=)~i', $page)) fail('Inline-Skript');
$html = sitenav_inject($page);
foreach (['Quellen &amp; Lizenzen', 'AGPL-3.0-only', 'hls.js 1.7.4', 'Leaflet 1.9.4', 'Apache-2.0', 'BSD-2-Clause', 'Übernommener Code',
          'Mastodon und Pixelfed', 'href="lizenzen.php"', 'assets/js/lizenzen.js', 'id="lz-q"', 'Nitter', 'FediFetcher'] as $need) {
    if (!str_contains($html, $need)) fail('Fehlt: ' . $need);
}
// kein 18+-Wort im sichtbaren HTML (ohne die gemeinsame Navigation, die eigene Texte hat)
$body = preg_replace('~<nav\b.*?</nav>~is', '', $page);
if (preg_match(LZ_ADULT_RE, (string)$body, $m)) fail('18+-Wort für Gäste: ' . $m[0]);
// Alle Einträge ohne adult-Kennzeichen müssen für Gäste sichtbar bleiben (nichts wird heimlich vom Wörterfilter geschluckt)
$vis = lz_visible($json, false);
$expect = count(array_filter($json, fn($e) => empty($e['adult'])));
if (count($vis) !== $expect) fail('Wörterfilter blendet öffentliche Einträge aus: ' . count($vis) . ' von ' . $expect);
// Mit Tor: adult_where ersetzt where, adult-Einträge erscheinen
$all = lz_visible($json, true);
if (count($all) !== count($json)) fail('Mit Tor fehlen Einträge');
foreach ($all as $e) if (isset($e['adult_where'])) fail('adult_where nicht entfernt');
// Externe Links: noopener
if (preg_match_all('~<a\b[^>]*target="_blank"[^>]*>~i', $page, $mm)) foreach ($mm[0] as $a) if (!str_contains($a, 'noopener')) fail('Link ohne noopener');
if (!is_file($root . '/assets/js/lizenzen.js')) fail('JS fehlt');
echo 'OK Lizenzseite (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ', ' . count($json) . " Einträge)\n";
