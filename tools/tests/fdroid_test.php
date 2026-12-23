<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die F-Droid-Paketquelle auf der Webseite (fdroid.php, inc/modules/fdroid.php, Karte in den Hauptdownloads, Admin-Karte) –
 * nur Fixtures in einem Wegwerf-Ordner (status.json + index-v2.json wie von „ghostnode fdroid update“), kein Netz, keine echten Schlüssel.
 *   php tools/tests/fdroid_test.php              (SQLite)
 *   php my.php tools/tests/fdroid_test.php       (MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnfd-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data/cache', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('FDROID_DIR', $tmp . '/fdroid');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/fdroid.php';
require_once __DIR__ . '/../../inc/modules/mkstart.php';
require_once __DIR__ . '/../../inc/admin/fdroid_card.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
site_db();   // Schema auf dem gewählten Treiber
$db = site_db();
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Fd' . bin2hex(random_bytes(3))]);
auth_create('fdu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', (int)$db->lastInsertId(), 'Fd U');   // eingerichtete Seite (sonst Weiterleitung zur Einrichtung)
// Release-Zwischenspeicher leer und frisch → kein Abruf bei GitHub
foreach (['vrc', 'd2', 'bot'] as $id) file_put_contents(DATA_DIR . '/cache/releases_' . $id . '.json', '[]');

$FP = hash('sha256', 'test-zertifikat');
$ver = fn(string $name, int $code, int $size, array $af = []) => ['added' => 1796000000000, 'file' => ['name' => '/' . $name, 'sha256' => hash('sha256', $name), 'size' => $size],
    'manifest' => ['versionName' => preg_replace('/^.*-(\d+\.\d+\.\d+).*$/', '$1', $name), 'versionCode' => $code], 'antiFeatures' => array_fill_keys($af, new stdClass())];
$index = ['repo' => ['name' => ['en-US' => 'GhostNode'], 'timestamp' => 1796000000000], 'packages' => [
    'de.ghostnode.vrcnexus' => ['metadata' => ['name' => ['en-US' => 'VRC Nexus'], 'summary' => ['en-US' => 'Companion for VRChat', 'de-DE' => 'Begleiter für VRChat'], 'antiFeatures' => ['NSFW' => new stdClass()]],
        'versions' => [hash('sha256', 'a') => $ver('VRC-Nexus-9.6.0-android.apk', 90600, 30 * 1048576, ['NSFW', 'NonFreeNet']), hash('sha256', 'b') => $ver('VRC-Nexus-9.5.0-android.apk', 90500, 29 * 1048576, ['NSFW', 'NonFreeNet'])]],
    'dev.ghostnode.nexuspet' => ['metadata' => ['name' => ['en-US' => 'Nexus Pet'], 'summary' => ['de-DE' => 'Virtuelles Haustier']], 'versions' => [hash('sha256', 'c') => $ver('Nexus-Pet-1.5.0.apk', 10500, 5 * 1048576)]],
    'bad id!' => ['versions' => [hash('sha256', 'd') => $ver('x-1.0.0.apk', 1, 1)]],
    'dev.ghostnode.x' => ['metadata' => ['name' => '<script>alert(1)</script>'], 'versions' => [hash('sha256', 'e') => ['manifest' => ['versionName' => '1"><b', 'versionCode' => 3]]]],
]];
$publish = function () use ($tmp, $FP, $index) {
    @mkdir($tmp . '/fdroid/repo', 0755, true);
    file_put_contents($tmp . '/fdroid/status.json', json_encode(['fingerprint' => $FP, 'repo_url' => 'https://gn.example.test/fdroid/repo', 'updated' => time() - 600, 'tool' => '2.2.1', 'keep' => 3]));
    file_put_contents($tmp . '/fdroid/repo/index-v2.json', json_encode($index));
};
$unpublish = function () use ($tmp) { @unlink($tmp . '/fdroid/status.json'); @unlink($tmp . '/fdroid/repo/index-v2.json'); };

// ---------- Modul ----------
$info = fd_info($tmp . '/nichts');
t(!$info['published'] && $info['apps'] === [] && $info['add_url'] === '', 'ohne Veröffentlichung: nicht veröffentlicht, keine Apps');
$publish();
$info = fd_info($tmp . '/fdroid');
t($info['published'] && $info['fingerprint'] === $FP && $info['repo_url'] === 'https://gn.example.test/fdroid/repo', 'veröffentlicht: Fingerabdruck + Adresse aus status.json');
t($info['add_url'] === 'https://gn.example.test/fdroid/repo?fingerprint=' . strtoupper($FP), 'Adresse für F-Droid/QR mit ?fingerprint= (groß)');
$ids = array_column($info['apps'], 'id');
t($ids === ['dev.ghostnode.nexuspet', 'de.ghostnode.vrcnexus'], 'Apps aus index-v2.json, ungültige IDs/Versionen verworfen (sortiert nach Name)');
$vrc = $info['apps'][1];
t($vrc['version'] === '9.6.0' && $vrc['versions'] === 2 && $vrc['name'] === 'VRC Nexus' && $vrc['summary'] === 'Begleiter für VRChat', 'neueste Version je App, Anzahl Versionen, deutscher Text bevorzugt');
t(in_array('NSFW', $vrc['anti'], true) && in_array('NonFreeNet', $vrc['anti'], true) && fd_anti_labels($vrc['anti']) === ['18+ ***', 'nicht freier Netzdienst'], 'Anti-Features → deutsche Hinweise, 🔞 nur „***“');
t(fd_fp_pretty('ab12cd34') === 'AB12 CD34', 'Fingerabdruck in Viererblöcken');
// manipulierte status.json: kein https / fremder Pfad / kein Hex
foreach ([['fingerprint' => 'xyz', 'repo_url' => 'https://gn.example.test/fdroid/repo'], ['fingerprint' => $FP, 'repo_url' => 'http://gn.example.test/fdroid/repo'],
          ['fingerprint' => $FP, 'repo_url' => 'https://gn.example.test/evil"><script>'], ['fingerprint' => $FP, 'repo_url' => 'javascript:alert(1)//fdroid/repo']] as $i => $bad) {
    $d = $tmp . '/bad' . $i; @mkdir($d . '/repo', 0755, true);
    file_put_contents($d . '/status.json', json_encode($bad)); file_put_contents($d . '/repo/index-v2.json', json_encode($index));
    t(!fd_info($d)['published'], 'ungültige status.json wird nicht veröffentlicht (' . $i . ')');
}
@mkdir($tmp . '/big/repo', 0755, true); copy($tmp . '/fdroid/status.json', $tmp . '/big/status.json'); file_put_contents($tmp . '/big/repo/index-v2.json', str_repeat(' ', FD_INDEX_MAX + 1));
t(!fd_info($tmp . '/big')['published'], 'zu großer Index wird nicht gelesen');

// ---------- Hauptdownloads + Admin-Karte ----------
$card = mks_fdroid_card($info);
t($card && $card['key'] === 'fdroid' && $card['title'] === 'F-Droid-Paketquelle' && $card['files'][0]['url'] === 'fdroid.php' && str_contains($card['desc'], '2 Apps'), 'Karte „F-Droid-Paketquelle“ mit Link auf fdroid.php');
t(mks_fdroid_card(fd_info($tmp . '/nichts')) === null, 'ohne Veröffentlichung keine Karte');
t(!mkt_adult_hit($card['title'], $card['desc']), 'Karte ohne 18+-Treffer (Filter der Hauptdownloads)');
$keys = array_column(mks_cards(false, ['vrc' => ['v' => '', 'assets' => []], 'd2' => ['v' => '', 'assets' => []], 'bot' => ['v' => '', 'assets' => []]]), 'key');
t(in_array('fdroid', $keys, true), 'mks_cards: F-Droid-Karte in „⭐ Start / Hauptdownloads“');
$h = sv_fdroid_card($info);
t(str_contains($h, '● an') && str_contains($h, fd_fp_pretty($FP)) && str_contains($h, 'VRC Nexus') && str_contains($h, 'v9.6.0') && str_contains($h, '2.2.1') && !str_contains($h, '<form') && !str_contains($h, '<button'), 'Admin-Karte: Stand, Versionen, Fingerabdruck – nur Anzeige');
t(str_contains($h, 'sz-m') && substr_count($h, '<div') === substr_count($h, '</div>'), 'Admin-Karte: Größenklasse, Tags geschlossen');
t(str_contains(sv_fdroid_card($info, time() + 3 * 86400), 'Seit mehr als 2 Tagen'), 'Admin-Karte: Warnung bei altem Stand');
$h0 = sv_fdroid_card(fd_info($tmp . '/nichts'));
t(str_contains($h0, 'Nicht veröffentlicht.') && str_contains($h0, '<code>ghostnode fdroid init</code>'), 'Admin-Karte ohne Quelle: Hinweis auf ghostnode fdroid init');

// ---------- HTTP: fdroid.php, market.php, downloads.php ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("FDROID_DIR", ' . var_export(FDROID_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' $f = basename(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH)); if (!in_array($f, ["fdroid.php", "market.php", "downloads.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $r];
}
try {
    $r = req('/fdroid.php');
    $add = 'https://gn.example.test/fdroid/repo?fingerprint=' . strtoupper($FP);
    t($r['code'] === 200 && str_contains($r['body'], 'data-qr="' . htmlspecialchars($add, ENT_QUOTES) . '"') && str_contains($r['body'], 'assets/js/qr.js'), 'fdroid.php: QR-Code (qr.js, data-qr) mit Adresse + Fingerabdruck');
    t(str_contains($r['body'], fd_fp_pretty($FP)) && str_contains($r['body'], 'Einstellungen → Paketquellen →') && str_contains($r['body'], 'data-fd-copy='), 'fdroid.php: Fingerabdruck, Schritte, Kopier-Knopf');
    t(str_contains($r['body'], 'data-app="de.ghostnode.vrcnexus"') && str_contains($r['body'], '>9.6.0<') && str_contains($r['body'], 'data-app="dev.ghostnode.nexuspet"') && str_contains($r['body'], '1.5.0'), 'fdroid.php: Apps mit aktueller Version aus index-v2.json');
    t(!str_contains($r['body'], '<script>alert(1)') && !str_contains($r['body'], '1"><b'), 'fdroid.php: nichts Ungeprüftes aus dem Index');
    t(!preg_match('/<script(?![^>]*\bsrc=)[^>]*>|\son[a-z]+="/i', (string)file_get_contents(__DIR__ . '/../../fdroid.php')), 'fdroid.php: keine Inline-Skripte oder on…-Attribute');
    preg_match_all('/class="panel ([^"]*)"/', $r['body'], $m);
    t($m[1] && !array_filter($m[1], fn($c) => !preg_match('/(^|\s)sz-(s|m|l|xl)(\s|$)/', $c)), 'fdroid.php: jede Karte mit Größenklasse (4er-Raster)');
    t(str_contains($r['body'], 'assets/css/hig.css') && str_contains($r['body'], 'assets/js/masonry.js'), 'fdroid.php: HIG-Grundlagen und Mauerwerk eingebunden');
    t(str_contains($r['body'], '18+ ***') && !preg_match('/toy|lovense|vibrat/i', $r['body']), 'fdroid.php: 🔞 nur als „***“');
    $rm = req('/market.php');
    t($rm['code'] === 200 && str_contains($rm['body'], 'data-card="fdroid"') && str_contains($rm['body'], 'F-Droid-Paketquelle') && str_contains($rm['body'], 'href="fdroid.php"'), 'market.php: Karte „F-Droid-Paketquelle“ in den Hauptdownloads');
    $rd = req('/downloads.php');
    t($rd['code'] === 200 && str_contains($rd['body'], 'id="fdroid"') && str_contains($rd['body'], 'href="fdroid.php"'), 'downloads.php: Verweis auf die F-Droid-Paketquelle');

    $unpublish();
    $r0 = req('/fdroid.php');
    t($r0['code'] === 200 && str_contains($r0['body'], 'id="fdEmpty"') && !str_contains($r0['body'], 'data-qr=') && str_contains($r0['body'], 'href="downloads.php"'), 'fdroid.php ohne Index: Hinweis, kein QR-Code, Link zu den Downloads');
    t(!str_contains(req('/market.php')['body'], 'data-card="fdroid"'), 'market.php ohne Index: keine F-Droid-Karte');
} finally { proc_terminate($proc); }

// aufräumen
$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f); @rmdir($d); };
$rm($tmp);
echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
