<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für „☕ Tip Us“, Hoster-Fußzeile/Affiliate-Kennzeichnung und infrastruktur.php (inc/core/support.php) – nur Testdaten, kein Netz:
 *   – Knopf + Fußzeile auf öffentlichen Seiten, NICHT in Zentrale, 18+-Seiten und Seiten mit Seitenleiste
 *   – Schalter, Ko-fi-Name, Adressen (ungültig → Standard), Admin-Speichern (Recht, Herkunft)
 *   – rel-Attribute (Spende: noopener noreferrer; Affiliate: noopener sponsored), Kennzeichnung, Menü-Eintrag, Seite lädt (200)
 *   – keine fremden script/img/iframe/link, Kontrast ≥ 4,5:1, Schrift ≥ 12 px
 *   php tools/tests/support_links_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/support_links_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsup-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function lum(string $hex): float { $hex = ltrim($hex, '#'); $o = 0; foreach ([0, 2, 4] as $i => $p) { $c = hexdec(substr($hex, $p, 2)) / 255; $c = $c <= .03928 ? $c / 12.92 : (($c + .055) / 1.055) ** 2.4; $o += $c * [.2126, .7152, .0722][$i]; } return $o; }
function contrast(string $a, string $b): float { $x = lum($a); $y = lum($b); return (max($x, $y) + .05) / (min($x, $y) + .05); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$KEYS = ['support_tip_on', 'support_kofi_name', 'support_donate_url', 'support_aff_on', 'support_aff_url'];
$reset = function () use ($KEYS) { foreach ($KEYS as $k) set_setting($k, ''); };
$reset();

// ---------- Modul ----------
$c = support_cfg();
t($c['tip'] && $c['aff'] && $c['kofi'] === 'https://ko-fi.com/ghostnodelabs' && $c['donate'] === 'https://mc-host24.de/donate/ghostnode' && $c['aff_url'] === 'https://mc-host24.de/cmp/195074', 'Standard: an, ghostnodelabs, Spenden- und Affiliate-Adresse (' . $engine . ')');
t(support_url_ok('https://example.org/a/b?x=1') && !support_url_ok('http://example.org/') && !support_url_ok('javascript:alert(1)') && !support_url_ok('https://example.org/"onclick="x') && !support_url_ok('https://exa mple.org/') && !support_url_ok("https://example.org/\n"), 'Adressen: nur https ohne Anführungszeichen/Leerzeichen/Zeilenumbruch');
t(support_kofi_name_ok('ghostnodelabs') && !support_kofi_name_ok('a/b') && !support_kofi_name_ok('x') && !support_kofi_name_ok('a"b'), 'Ko-fi-Name: nur Buchstaben, Ziffern, _ . -');
support_save(['support_kofi_name' => 'a/../b', 'support_donate_url' => 'http://x.example/', 'support_aff_url' => 'javascript:1']);
$c = support_cfg();
t($c['kofi'] === 'https://ko-fi.com/ghostnodelabs' && $c['donate'] === SUPPORT_DEFAULT_DONATE && $c['aff_url'] === SUPPORT_DEFAULT_AFF && !$c['tip'] && !$c['aff'], 'Speichern: ungültige Werte → Standard; Haken fehlen → aus');
support_save(['support_tip_on' => '1', 'support_aff_on' => '1', 'support_kofi_name' => 'meinname', 'support_donate_url' => 'https://spende.example/x', 'support_aff_url' => 'https://aff.example/y']);
$c = support_cfg();
t($c['tip'] && $c['aff'] && $c['kofi'] === 'https://ko-fi.com/meinname' && $c['donate'] === 'https://spende.example/x' && $c['aff_url'] === 'https://aff.example/y', 'Speichern: eigene Werte übernommen');
$reset();

// ---------- Kontrast, Schrift ----------
$css = (string)file_get_contents($root . '/assets/css/support.css');
t(contrast('#ffffff', '#323842') >= 4.5 && contrast('#d3dae4', '#323842') >= 4.5, 'Kontrast: Text #fff und Kleintext #d3dae4 auf #323842 ≥ 4,5:1 (' . round(contrast('#ffffff', '#323842'), 1) . ' / ' . round(contrast('#d3dae4', '#323842'), 1) . ')');
$small = false;
if (preg_match_all('/font(?:-size)?:[^;}]*?(\d*\.?\d+)(rem|px)/', $css, $m, PREG_SET_ORDER)) foreach ($m as $x) { $px = $x[2] === 'rem' ? (float)$x[1] * 16 : (float)$x[1]; if ($px < 12) $small = true; }
t(!$small && str_contains($css, '#323842') && str_contains($css, 'focus-visible') && str_contains($css, 'prefers-reduced-motion') && str_contains($css, 'min-height: 44px'), 'CSS: Schrift ≥ 12 px, Hintergrund #323842, Fokus, weniger Bewegung, Touch 44 px');
$js = (string)file_get_contents($root . '/assets/js/support.js');
t(!preg_match('#https?://#', $js . $css) && !str_contains($js, 'fetch(') && !str_contains($js, 'XMLHttpRequest'), 'JS/CSS: keine Fremd-Adresse, keine Netzzugriffe');

// ---------- Seitenregister / Menü ----------
t(isset(PAGE_DEFAULTS['infrastruktur.php']) && PAGE_DEFAULTS['infrastruktur.php'][4] === 'public' && is_file($root . '/infrastruktur.php'), 'Seitenregister: infrastruktur.php öffentlich');
t(in_array('infrastruktur.php', SITENAV_GROUPS['help'][3], true) && isset(SITENAV_SHORT['infrastruktur.php']), 'Menü: unter „Hilfe & Infos“ mit Kurztext');
pages_sync();
$_SERVER['SCRIPT_NAME'] = '/status.php';
$mdl = sitenav_model(null); $found = false;
foreach ($mdl['groups'] as [, , , $items]) foreach ($items as $i) if ($i['key'] === 'infrastruktur.php') $found = true;
t($found, 'Menü: Gast sieht „Infrastruktur“ in „Mehr“');
$seiten = ['downloads.php', 'status.php', 'infrastruktur.php', 'datenschutz.php', 'changelog.php', 'Roadmap.php', 'market.php'];
$never = ['admin.php', 'nsfw.php', 'daten18.php', 'regeln18.php', 'medien.php', 'nexus.php', 'calendar.php', 'furhub.php', 'd2nexus.php', 'upload.php', 'feed.php'];
$ok1 = true; foreach (['admin.php', 'pma.php', 'nsfw.php', 'daten18.php', 'regeln18.php', 'medien.php', 'nexus.php'] as $p) if (support_page_ok($p)) $ok1 = false;
t($ok1 && support_page_ok('downloads.php') && support_page_ok('index.php') && !support_page_ok('calendar.php'), 'support_page_ok: Zentrale/18+/Seitenleisten nie, öffentliche Seiten ja');
$allSup = array_merge(SUPPORT_PAGES);
t(!array_intersect(SUPPORT_PAGES, SUPPORT_NEVER), 'Liste „erlaubt“ und „nie“ überschneiden sich nicht');

// ---------- HTTP ----------
$sdb = site_db();
$mkrole = function (array $perms) use ($sdb) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['SupT' . bin2hex(random_bytes(3))]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$UA = ['sys' => auth_create('sys' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'system.manage']), 'Sys'), 'adm' => auth_create('adm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access']), 'Adm')];
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $p = basename((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH));'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' if (preg_match("/^[A-Za-z0-9_-]+\\\\.php$/", $p) && is_file($p)) { $_SERVER["SCRIPT_NAME"] = "/" . $p; require $p; exit; } return false;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($UA, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $UA[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
$tip = fn(string $b) => str_contains($b, 'class="gn-tip"');
$foot = fn(string $b) => str_contains($b, 'class="gn-sfoot');
$ext = fn(string $b) => (bool)preg_match('#<(?:script|img|iframe|embed|object|video|audio|source)\b[^>]*\b(?:src|data)\s*=\s*["\']?(?:https?:)?//#i', $b) || (bool)preg_match('#<link\b[^>]*\bhref\s*=\s*["\']?https?://#i', $b) || (bool)preg_match('#url\(\s*["\']?https?://#i', $b);
try {
    // Standard: alles an
    foreach ($seiten as $p) {
        $r = req('/' . $p);
        t($r['code'] === 200 && $tip($r['body']) && $foot($r['body']), $p . ': 200, Knopf und Fußzeile vorhanden');
    }
    $r = req('/downloads.php'); $b = $r['body'];
    t(str_contains($b, 'href="https://ko-fi.com/ghostnodelabs" target="_blank" rel="noopener noreferrer"'), 'Knopf: Ko-fi, neuer Tab, rel=noopener noreferrer');
    t(str_contains($b, 'href="https://mc-host24.de/donate/ghostnode" target="_blank" rel="noopener noreferrer"') && str_contains($b, 'Geht direkt als Guthaben an unseren Server bei MC-HOST24') && str_contains($b, 'US-Anbieter Stripe/PayPal'), 'Menü: Serverkosten-Link + Kleintext (Guthaben, keine Supporter-Vorteile, US-Anbieter)');
    t(str_contains($b, 'keine Supporter-Vorteile') && str_contains($b, 'aria-expanded="false"') && str_contains($b, 'aria-controls="gn-tip-menu"'), 'Menü: Pfeil als Knopf mit aria-expanded/-controls');
    t(str_contains($b, 'href="infrastruktur.php">Gehostet bei MC-HOST24</a>') && str_contains($b, 'href="https://mc-host24.de/cmp/195074" target="_blank" rel="noopener sponsored"') && str_contains($b, '>Affiliate-Link</a>'), 'Fußzeile: Hoster → infrastruktur.php, Affiliate-Link gekennzeichnet (sponsored)');
    t(str_contains($b, 'Wir erhalten eine Provision, wenn du über diesen Link bestellst – für dich ändert sich am Preis nichts.') && substr_count($b, 'title="Wir erhalten eine Provision') === 1, 'Fußzeile: Kleintext + Tooltip zur Provision');
    t(str_contains($b, 'assets/css/support.css') && str_contains($b, 'assets/js/support.js') && substr_count($b, 'class="gn-tip"') === 1 && !preg_match('#<script(?![^>]*\bsrc=)[^>]*>[^<]*gn-tip#', $b), 'Einbindung: CSS + JS nur als Datei, einmal');
    foreach ([['downloads.php', $b], ['status.php', req('/status.php')['body']], ['infrastruktur.php', req('/infrastruktur.php')['body']], ['datenschutz.php', req('/datenschutz.php')['body']]] as [$p, $body]) t(!$ext($body), $p . ': keine fremden script/img/iframe/link/url()');
    // Nie
    foreach ($never as $p) { $r = req('/' . $p); t(!$tip($r['body']) && !$foot($r['body']), $p . ': kein Knopf, keine Fußzeile (HTTP ' . $r['code'] . ')'); }
    $jsys = $login('sys'); $r = req('/admin.php?tab=system&k=einstellungen', $jsys);
    t($r['code'] === 200 && !$tip($r['body']) && !$foot($r['body']) && str_contains($r['body'], 'name="support_aff_url"'), 'Zentrale (angemeldet): kein Knopf; Einstellungs-Karte vorhanden');
    // Karte „Unser Hoster“ + Infrastruktur
    $r = req('/status.php'); $b = $r['body'];
    t(str_contains($b, 'class="st-card sz-s"') && str_contains($b, 'Unser Hoster') && str_contains($b, 'href="infrastruktur.php"') && str_contains($b, 'rel="noopener sponsored"') && str_contains($b, '(gekennzeichnet)') && str_contains($b, 'Serverkosten direkt unterstützen'), 'status.php: Karte „Unser Hoster“ (sz-s) mit Affiliate gekennzeichnet + Spende');
    $r = req('/infrastruktur.php'); $b = $r['body'];
    t(str_contains($b, 'Gericke KG') && str_contains($b, 'Hetzner Online GmbH') && str_contains($b, 'Gunzenhausen') && str_contains($b, '27001') && str_contains($b, 'CLOUD Act') && str_contains($b, 'FISA') && str_contains($b, 'Ko-fi') && str_contains($b, 'GitHub') && str_contains($b, 'nur freiwillig'), 'infrastruktur.php: Grundsatz, MC-HOST24, Hetzner, optionale US-Dienste');
    t(substr_count($b, 'if-card sz-') >= 4 && str_contains($b, 'rel="noopener sponsored"') && str_contains($b, 'datenschutz.php#affiliate') && str_contains($b, 'id="main"'), 'infrastruktur.php: Karten im Raster, Affiliate gekennzeichnet, Link zum Datenschutz');
    $r = req('/datenschutz.php');
    t(str_contains($r['body'], 'id="affiliate"') && str_contains($r['body'], 'Affiliate-Link'), 'datenschutz.php: Abschnitt Affiliate-Link & Spenden-Links');
    // Schalter über das Admin-Formular
    $form = ['tab' => 'system', 'action' => 'support_save', 'support_tip_on' => '1', 'support_aff_on' => '1', 'support_kofi_name' => 'testname', 'support_donate_url' => 'https://spende.example/abc', 'support_aff_url' => 'https://aff.example/xyz'];
    $r = req('/admin.php', '', $form, $same);
    $fs = function (string $k) { $c = &setting_cache(); $c = null; return setting($k, ''); };
    t($fs('support_kofi_name') === '', 'ohne Anmeldung: nichts gespeichert');
    $r = req('/admin.php', $login('adm'), $form, $same);
    t($r['code'] === 403 && $fs('support_kofi_name') === '', 'ohne system.manage: 403');
    $r = req('/admin.php', $jsys, $form, ['Origin: https://boese.example']);
    t($r['code'] === 403 && $fs('support_kofi_name') === '', 'fremde Herkunft: 403');
    $r = req('/admin.php', $jsys, $form, $same);
    t($r['code'] === 302 && $fs('support_kofi_name') === 'testname', 'mit system.manage: gespeichert');
    $b = req('/downloads.php')['body'];
    t(str_contains($b, 'href="https://ko-fi.com/testname"') && str_contains($b, 'href="https://spende.example/abc"') && str_contains($b, 'href="https://aff.example/xyz"') && !str_contains($b, 'mc-host24.de/cmp/195074'), 'eigene Ko-fi-Name und Adressen wirken auf der Seite');
    $r = req('/admin.php?tab=system&k=einstellungen', $jsys);
    t(str_contains($r['body'], 'value="testname"') && str_contains($r['body'], 'value="https://aff.example/xyz"'), 'Zentrale: gespeicherte Werte im Formular');
    $r = req('/admin.php', $jsys, ['support_donate_url' => 'javascript:alert(1)', 'support_aff_url' => 'http://x.example'] + $form, $same);
    $b = req('/downloads.php')['body'];
    t(!str_contains($b, 'javascript:') && str_contains($b, 'https://mc-host24.de/donate/ghostnode') && str_contains($b, 'https://mc-host24.de/cmp/195074'), 'ungültige Adressen im Formular → Standard');
    // Knopf aus, Fußzeile an
    $r = req('/admin.php', $jsys, ['support_tip_on' => '0'] + $form, $same);
    unset($form['support_tip_on']);
    $r = req('/admin.php', $jsys, $form, $same);
    $b = req('/downloads.php')['body'];
    t(!$tip($b) && $foot($b) && !str_contains($b, 'support.js') && !str_contains($b, 'has-tip'), 'Knopf aus: kein Knopf/Skript, Fußzeile bleibt');
    $b = req('/status.php')['body'];
    t(!str_contains($b, 'Serverkosten direkt unterstützen') && str_contains($b, 'Affiliate-Link'), 'Knopf aus: status.php ohne Spenden-Link, mit Affiliate');
    // Fußzeile aus, Knopf an
    unset($form['support_aff_on']); $form['support_tip_on'] = '1';
    $r = req('/admin.php', $jsys, $form, $same);
    $b = req('/downloads.php')['body'];
    t($tip($b) && !$foot($b), 'Hoster-Hinweis aus: Knopf bleibt, keine Fußzeile');
    $b = req('/infrastruktur.php')['body'];
    t($b !== '' && !str_contains($b, 'rel="noopener sponsored"') && str_contains($b, 'Serverkosten direkt unterstützen'), 'Hoster-Hinweis aus: infrastruktur.php ohne Affiliate-Link, lädt trotzdem');
    $b = req('/status.php')['body'];
    t(!str_contains($b, 'rel="noopener sponsored"') && str_contains($b, 'Gehostet bei MC-HOST24'), 'Hoster-Hinweis aus: status.php-Karte ohne Affiliate');
    // beides aus
    unset($form['support_tip_on']);
    $r = req('/admin.php', $jsys, $form, $same);
    $b = req('/downloads.php')['body'];
    t(!$tip($b) && !$foot($b) && !str_contains($b, 'support.css'), 'beides aus: nichts eingefügt');
    $r = req('/infrastruktur.php');
    t($r['code'] === 200 && str_contains($r['body'], 'MC-HOST24'), 'beides aus: infrastruktur.php lädt (200)');
} finally {
    proc_terminate($proc);
    $reset();
    rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
