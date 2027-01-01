<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Geschützte Downloads im Marktplatz (inc/modules/admindl.php): Rechte, Sichtbarkeit, gleiche 404, Pfadtricks, Range, beschädigte Liste,
 * Protokoll und „keine Spur in öffentlichen Ausgaben“. Echter PHP-Webserver mit Wegwerf-Daten; der Server-Ordner ist eine Attrappe.
 *   php tools/tests/admindl_test.php   ·   php tools/ci/my.php tools/tests/admindl_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnadl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/adl/dateien/windows-1.2.0-ab', 0750, true); mkdir($tmp . '/adl/dateien/x-1-cd', 0750, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
touch(SV_SUPERUSERS_FILE);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/admindl.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp);
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (RoleDenied $e) { return $e->getMessage() ?: 'Fehler'; } }
$GLOBALS['__adl_dir'] = $tmp . '/adl';
$db = site_db();
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$tag = bin2hex(random_bytes(3));

// ---------- Konten
$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('ado' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$member = (int)($db->query("SELECT id FROM roles WHERE name = 'Mitglied'")->fetchColumn() ?: 3);
$M = auth_create('adm' . $tag, 'Test-Passwort-123!', $member, 'Mira');          // Mitglied
$A = auth_create('ada' . $tag, 'Test-Passwort-123!', 1, 'Anton');               // Admin ohne das Recht
$F = auth_create('adf' . $tag, 'Test-Passwort-123!', $member, 'Frieda');        // bekommt downloads.admin
$X = auth_create('adx' . $tag, 'Test-Passwort-123!', $member, 'Xaver');         // bekommt downloads.extra
$SU = auth_create('adsu' . $tag, 'Test-Passwort-123!', 1, 'Root');
file_put_contents(SV_SUPERUSERS_FILE, "adsu$tag\n");
foreach ([$oid, $M, $A, $F, $X, $SU] as $id) test_2fa_account($id);
$web = ['via' => 'web'];
$as = function (int $id): array { test_2fa_session($id); return user_load($id); };

// ---------- Rechte-Listen
t(isset(PERMISSIONS['downloads.admin'], PERMISSIONS['downloads.extra'], PERMISSION_META['downloads.admin'], ROLE_PERM_TITLES['downloads.extra'])
    && !array_diff(['downloads.admin', 'downloads.extra'], ROLE_SINGLE_ONLY_PERMS, ROLE_OWNER_GRANT_PERMS)
    && !in_array('downloads.admin', ROLE_GREY_PERMS, true) && in_array('downloads.extra', ROLE_GREY_PERMS, true)
    && !in_array('downloads.admin', UPERM_PLAIN, true), 'Rechte in den Listen (nur einzeln; „extra“ Grauzone, „admin“ verlangt 2FA) – ' . $engine);
t(!array_intersect(['downloads.admin', 'downloads.extra'], role_permissions(1, true)), 'keine Rolle trägt sie, auch nicht Admin');

// ---------- Vergeben und Sichtbarkeit
$o = $as($oid);
t(adl_areas($o) === ['admin', 'extra'], 'Besitzerin: beide Bereiche');
$su = $as($SU);
t(adl_areas($su) === ['admin'] && !in_array('downloads.extra', $su['permissions'], true) && roles_can_grant($su, 'downloads.admin') && !roles_can_grant($su, 'downloads.extra') && !uperm_visible($su, 'downloads.extra'), 'RootAdmin: Admin-Werkzeuge von selbst, weitere nicht (weder sehen noch vergeben)');
$a = $as($A);
t(adl_areas($a) === [] && !roles_can_grant($a, 'downloads.admin') && !uperm_visible($a, 'downloads.admin') && !uperm_visible($a, 'downloads.extra'), 'Admin ohne Recht: nichts, nicht einmal in Listen');
t(adl_areas($as($M)) === [] && adl_areas(null) === [], 'Mitglied und Gast: nichts');
t(err(fn() => uperm_grant($as($A), $F, 'downloads.admin', null, '', $web)) === 'Dieses Recht gibt es nicht.', 'Admin mit Rollenverwaltung kann nicht vergeben und erfährt nichts');
uperm_grant($as($oid), $F, 'downloads.admin', null, 'Test', $web);
uperm_grant($as($oid), $X, 'grauzone.gruppe', null, '', $web);   // Grauzone: für andere nur mit Grauzonen-Gruppe
uperm_grant($as($oid), $X, 'downloads.extra', null, 'Test', $web);
$af = adl_areas($as($F)); $ax = adl_areas($as($X));
t($af === ['admin'] && $ax === ['extra'], 'Einzelfreigabe: genau der Bereich');
test_2fa_off();
t(adl_areas(user_load($X)) === [], 'ohne 2FA-Anmeldung: nichts');
$o2 = $as($oid); test_2fa_off();
t(adl_areas($o2) === [], 'auch die Besitzerin nur mit 2FA-Anmeldung');
foreach ([$oid, $F, $SU] as $id) { $pv = $as($id); $pv['preview'] = ['role' => 'Mitglied']; t(adl_areas($pv) === [], '„Ansicht als Rolle“: nie (' . $id . ')'); }
$a = $as($A);
t(!isset(uperm_counts($a)[$F]) && !isset(uperm_counts($a)[$X]) && (uperm_counts($as($oid))[$F] ?? 0) === 1, 'Zähler „+N einzeln“ verrät nichts');
$gen = array_column($db->query("SELECT detail FROM audit_log WHERE action LIKE 'Einzelrecht%'")->fetchAll(PDO::FETCH_ASSOC), 'detail');
t(!str_contains(implode('|', $gen), 'downloads.') && str_contains(json_encode(uperm_grey_log()), 'downloads.admin'), 'allgemeines Protokoll ohne Recht-Namen, eigene Liste mit');
$rid = roles_create($as($oid), ['name' => 'Werkzeugtest ' . $tag]);
roles_set_perms($as($oid), $rid, ['downloads.admin', 'community.use']);
t(!in_array('downloads.admin', role_permissions($rid), true), 'Rolle: Recht wird still weggelassen');

// ---------- Liste
$content = str_repeat('0123456789', 1000);
file_put_contents($tmp . '/adl/dateien/windows-1.2.0-ab/GhostNode-Admin-Windows-1.2.0-Setup.exe', $content);
file_put_contents($tmp . '/adl/dateien/x-1-cd/zusatz-1.bin', 'geheim');
$idA = str_repeat('a', 24); $idX = str_repeat('b', 24);
$list = ['format' => 1, 'stand' => time(), 'reihen' => [
    ['reihe' => 'windows', 'bereich' => 'admin', 'ordner' => 'windows-1.2.0-ab', 'version' => '1.2.0', 'datum' => 1760000000,
        'dateien' => [['id' => $idA, 'name' => 'GhostNode-Admin-Windows-1.2.0-Setup.exe', 'size' => strlen($content), 'sha256' => hash('sha256', $content)]]],
    ['reihe' => 'zusatz', 'bereich' => 'extra', 'ordner' => 'x-1-cd', 'version' => '1', 'datum' => 1, 'name' => 'Zusatz <b>Ding</b>', 'desc' => 'Beschreibung Zusatz',
        'dateien' => [['id' => $idX, 'name' => 'zusatz-1.bin', 'size' => 6, 'sha256' => hash('sha256', 'geheim')]]],
]];
$put = fn($l) => file_put_contents($tmp . '/adl/liste.json', is_string($l) ? $l : json_encode($l));
$put($list);
t(count(adl_rows()) === 2 && adl_rows()[0]['name'] === 'Admin-App für Windows' && adl_rows()[1]['name'] === 'Zusatz <b>Ding</b>', 'Liste gelesen');
t(adl_file(['admin'], $idA) !== null && adl_file(['admin'], $idX) === null && adl_file(['extra'], $idA) === null && adl_file([], $idA) === null, 'Datei nur im erlaubten Bereich');
foreach (['', 'liste.json', '../liste.json', $idA . '/..', str_repeat('c', 24), strtoupper($idA)] as $bad) t(adl_file(['admin', 'extra'], $bad) === null, 'Kennung abgelehnt: ' . json_encode($bad));
$mut = function (callable $f) use ($list, $put): void { $l = $list; $f($l['reihen'][0]); $put($l); };
foreach ([
    'Ordner mit ..' => fn(&$r) => $r['ordner'] = '..',
    'Ordner mit /' => fn(&$r) => $r['ordner'] = 'a/b',
    'Name mit Pfad' => fn(&$r) => $r['dateien'][0]['name'] = '../../liste.json',
    'Name mit Anführungszeichen' => fn(&$r) => $r['dateien'][0]['name'] = 'a"b',
    'Name mit Zeilenumbruch' => fn(&$r) => $r['dateien'][0]['name'] = "a\nb",
    'Größe als Text' => fn(&$r) => $r['dateien'][0]['size'] = '10000',
    'falsche Größe' => fn(&$r) => $r['dateien'][0]['size'] = 9,
    'kaputte Prüfsumme' => fn(&$r) => $r['dateien'][0]['sha256'] = 'x',
    'fremde Reihe im Admin-Bereich' => fn(&$r) => $r['reihe'] = 'fremd',
    'fremder Bereich' => fn(&$r) => $r['bereich'] = 'alle',
] as $name => $f) { $mut($f); t(adl_file(['admin'], $idA) === null, 'beschädigte Liste: ' . $name); }
foreach (['', '{', '[]', '{"format":2,"reihen":[]}', '{"format":1,"reihen":"x"}', str_repeat(' ', 300000)] as $bad) { $put($bad); t(adl_rows() === null, 'unlesbar: ' . substr(json_encode($bad), 0, 30)); }
$put($list);
symlink($tmp . '/adl/liste.json', $tmp . '/adl/dateien/x-1-cd/link.bin');
$l = $list; $l['reihen'][1]['dateien'][0] = ['id' => $idX, 'name' => 'link.bin', 'size' => filesize($tmp . '/adl/liste.json'), 'sha256' => str_repeat('0', 64)]; $put($l);
t(adl_file(['extra'], $idX) === null, 'Verweis (Symlink) wird nie ausgeliefert');
$put($list);

// ---------- Ausliefern (direkt)
$o = $as($oid);
$r = adl_serve($o, $idA);
t($r['code'] === 200 && $r['len'] === 10000 && in_array('Cache-Control: private, no-store', $r['headers'], true) && in_array('X-Content-Type-Options: nosniff', $r['headers'], true)
    && in_array('Content-Disposition: attachment; filename="GhostNode-Admin-Windows-1.2.0-Setup.exe"', $r['headers'], true), 'Kopfzeilen');
$got = function (array $r): string { $s = ''; $GLOBALS['__adl_sink'] = function ($d) use (&$s) { $s .= $d; }; adl_emit($r, false); unset($GLOBALS['__adl_sink']); return $s; };
t($got($r) === $content, 'ganze Datei');
$r = adl_serve($o, $idA, 'bytes=9990-'); t($r['code'] === 206 && $got($r) === '0123456789' && in_array('Content-Range: bytes 9990-9999/10000', $r['headers'], true), 'Range: Rest');
$r = adl_serve($o, $idA, 'bytes=-5'); t($r['code'] === 206 && $got($r) === '56789', 'Range: letzte 5');
$r = adl_serve($o, $idA, 'bytes=10-14'); t($got($r) === '01234' && $r['len'] === 5, 'Range: Mitte');
t(adl_serve($o, $idA, 'bytes=20000-')['code'] === 416 && adl_serve($o, $idA, 'bytes=0-1,3-4')['code'] === 200 && adl_serve($o, $idA, 'bytes=0-4', '"alt"')['code'] === 200
    && adl_serve($o, $idA, 'bytes=0-4', '"' . hash('sha256', $content) . '"')['code'] === 206, 'Range: 416, Mehrfachbereich = ganz, If-Range');

// ---------- HTTP
$router = $tmp . '/router.php';
$cfg = var_export($GLOBALS['__db_cfg'] ?? null, true);
file_put_contents($router, '<?php
$c = ' . $cfg . '; if ($c) $GLOBALS["__db_cfg"] = $c;
define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');
$GLOBALS["__adl_dir"] = ' . var_export($tmp . '/adl', true) . ';
chdir(' . var_export($root, true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (strpos($p, "/assets/") === 0 && strpos($p, "..") === false && is_file("." . $p)) { header("Content-Type: " . (substr($p, -4) === ".css" ? "text/css" : "application/javascript")); readfile("." . $p); exit; }
if ($p === "/_login") {
    require_once ' . var_export($root . '/inc/core/pages.php', true) . '; require_once ' . var_export($root . '/tools/tests/_2fa.php', true) . ';
    auth_session(); test_2fa_login((int)$_GET["u"]); echo "ok"; exit;
}
if (isset($_GET["mitte"])) { $GLOBALS["__adl_recheck"] = 0; $GLOBALS["__adl_sink"] = function ($d) { static $n = 0; if (!$n++) require ' . var_export($tmp . '/mitte.php', true) . '; while (ob_get_level() > 0) ob_end_clean(); echo $d; flush(); }; }
$f = ltrim($p, "/") ?: "index.php"; if (!preg_match("/^[a-z0-9-]+\.php$/", $f) || !is_file($f)) { http_response_code(404); exit; }
$_SERVER["SCRIPT_NAME"] = "/" . $f; require ' . var_export($root . '/', true) . ' . $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
session_write_close();
$proc = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $tmp, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 100 && !($s = @fsockopen('127.0.0.1', $port)); $i++) usleep(100000);
$req = function (string $path, string $jar, array $extra = [], string $method = 'GET') use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_PROXY => '',
        CURLOPT_HTTPHEADER => array_merge(['User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'], $extra), CURLOPT_NOBODY => $method === 'HEAD']);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch); unset($ch);
    return ['code' => $code, 'head' => strtolower(substr($r, 0, $hs)), 'body' => substr($r, $hs)];
};
$jar = ['gast' => $tmp . '/j-gast'];
foreach (['mitglied' => $M, 'admin' => $A, 'frei' => $F, 'extra' => $X, 'root' => $SU, 'owner' => $oid] as $k => $id) { $jar[$k] = $tmp . '/j-' . $k; $req('/_login?u=' . $id, $jar[$k]); }
$norm = fn(array $r) => $r['code'] . '|' . preg_replace(['/^(date|set-cookie|x-request-id|host|expires|last-modified):.*$/m', '/\r/'], '', $r['head']) . '|' . $r['body'];

foreach (['gast', 'mitglied', 'admin'] as $k) {
    $known = $req('/market.php?adl=' . $idA, $jar[$k]); $unknown = $req('/market.php?adl=' . str_repeat('c', 24), $jar[$k]); $kx = $req('/market.php?adl=' . $idX, $jar[$k]);
    $weird = $req('/market.php?adl[]=1', $jar[$k]); $trick = $req('/market.php?adl=..%2F..%2Fliste.json', $jar[$k]);
    t($known['code'] === 404 && $norm($known) === $norm($unknown) && $norm($kx) === $norm($unknown) && $norm($weird) === $norm($unknown) && $norm($trick) === $norm($unknown)
        && $norm($req('/market.php?adl=' . $idA, $jar[$k], ['Range: bytes=0-4'])) === $norm($unknown) && $req('/market.php?adl=' . $idA, $jar[$k], [], 'HEAD')['code'] === 404, $k . ': überall dieselbe 404');
}
t($req('/market.php?adl=' . $idX, $jar['frei'])['code'] === 404 && $req('/market.php?adl=' . $idA, $jar['extra'])['code'] === 404 && $req('/market.php?adl=' . $idX, $jar['root'])['code'] === 404, 'Bereiche getrennt (auch RootAdmin ohne „weitere“)');
foreach (['frei', 'root', 'owner'] as $k) {
    $d = $req('/market.php?adl=' . $idA, $jar[$k]);
    t($d['code'] === 200 && $d['body'] === $content && str_contains($d['head'], 'content-disposition: attachment') && str_contains($d['head'], 'cache-control: private, no-store') && str_contains($d['head'], 'x-content-type-options: nosniff'), $k . ': lädt die Datei');
}
$d = $req('/market.php?adl=' . $idA, $jar['frei'], ['Range: bytes=9995-']);
t($d['code'] === 206 && $d['body'] === '56789' && str_contains($d['head'], 'content-range: bytes 9995-9999/10000'), 'HTTP: Fortsetzen');
$h = $req('/market.php?adl=' . $idA, $jar['frei'], [], 'HEAD');
t($h['code'] === 200 && str_contains($h['head'], 'content-length: 10000') && $h['body'] === '', 'HTTP: HEAD');
t($req('/market.php?adl=' . $idX, $jar['extra'])['body'] === 'geheim' && $req('/market.php?adl=' . $idX, $jar['owner'])['body'] === 'geheim', 'weitere Werkzeuge: Freigabe und Besitzerin');

// ---------- keine Spur
$marks = ['Admin-Werkzeuge', 'Weitere Werkzeuge', 'data-type="werkzeuge"', 'data-tab="werkzeuge"', 'adl=', 'admindl', 'Xeneon-Edge-Display', 'GhostNode-Admin-', 'zusatz-1', 'Zusatz &lt;b', 'Admin-App für', 'downloads.admin', 'downloads.extra', 'gn-dict-extra'];
$clean = function (string $body, array $skip = []) use ($marks): string { foreach ($marks as $m) if (!in_array($m, $skip, true) && stripos($body, $m) !== false) return $m; return ''; };
foreach (['gast', 'mitglied', 'admin'] as $k) {
    foreach (['/market.php', '/market.php?type=werkzeuge', '/market.php?q=admin', '/market.php?type=alle', '/search.php?q=Admin-App', '/search.php?q=Xeneon', '/downloads.php', '/feed.php', '/index.php', '/api.php', '/market.php?api=index', '/market.php?api=packages'] as $url) {
        $p = $req($url, $jar[$k]);
        $hit = $clean($p['body'], str_contains($url, 'search.php') ? ['Admin-App für', 'Xeneon-Edge-Display'] : []);
        t($hit === '', $k . ': keine Spur in ' . $url . ($hit !== '' ? ' (gefunden: ' . $hit . ')' : ''));
    }
}
$strip = fn(string $b) => preg_replace(['/name="_csrf" value="[^"]*"/', '/data-csrf="[^"]*"/', '/\?v=\d+/', '/nonce="[^"]*"/'], '', $b);
foreach (['gast', 'mitglied', 'admin'] as $k) t($strip($req('/market.php?type=werkzeuge', $jar[$k])['body']) === $strip($req('/market.php?type=gibtsnicht', $jar[$k])['body']), $k . ': ?type=werkzeuge wie ein unbekannter Wert');
foreach (['/admin.php', '/admin.php?tab=users', '/admin.php?tab=users&user=' . $F, '/admin.php?tab=users&user=' . $X, '/admin.php?tab=roles', '/admin.php?tab=audit', '/admin.php?tab=debug'] as $url) {
    $p = $req($url, $jar['admin']);
    t($clean($p['body']) === '', 'Zentrale (Admin ohne Recht): keine Spur in ' . $url . ($clean($p['body']) !== '' ? ' (' . $clean($p['body']) . ')' : ''));
}
foreach (['assets/i18n/site.tsv', 'assets/js/site-dict.js', 'assets/js/dict-extra.js'] as $file) {
    $b = (string)@file_get_contents($root . '/' . $file);
    t($b !== '' && !preg_match('/Admin-Werkzeug|Weitere Werkzeuge|Xeneon|GhostNode-Admin|admindl|downloads\.(admin|extra)/i', $b), 'öffentliche Datei ohne Spur: ' . $file);
}

// ---------- Ansicht mit Recht
$p = $req('/market.php', $jar['frei'])['body'];
t(str_contains($p, 'data-type="werkzeuge"') && str_contains($p, 'Admin-App für Windows') && str_contains($p, hash('sha256', $content)) && str_contains($p, 'market.php?adl=' . $idA) && str_contains($p, 'gn-dict-extra')
    && !str_contains($p, $idX) && !str_contains($p, 'Beschreibung Zusatz') && !str_contains($p, 'Letzte Downloads') && !str_contains($p, 'ghostnode admindl') && !str_contains($p, 'Weitere Werkzeuge'), 'mit Recht: Reiter, Karten, Prüfsumme – ohne weitere Werkzeuge und Server-Hinweise');
$p = $req('/market.php?type=werkzeuge', $jar['owner']);
t(str_contains($p['body'], 'Beschreibung Zusatz') && str_contains($p['body'], 'Zusatz &lt;b&gt;Ding') && str_contains($p['body'], 'Letzte Downloads') && str_contains($p['head'], 'no-store'), 'Besitzerin: alles, maskiert, Download-Liste, no-store');
$p = $req('/market.php', $jar['root'])['body'];
t(str_contains($p, 'Admin-App für Windows') && !str_contains($p, $idX) && !str_contains($p, 'zusatz-1'), 'RootAdmin: keine weiteren Werkzeuge, auch nicht in der Download-Liste');
$p = $req('/market.php', $jar['extra'])['body'];
t(str_contains($p, $idX) && !str_contains($p, $idA) && !str_contains($p, 'Admin-Werkzeuge'), 'nur „weitere“: nur diese');
unlink($tmp . '/adl/liste.json');
file_put_contents($tmp . '/adl/status.json', json_encode(['fehler' => 'Schlüssel <abgelaufen>', 'fehler_extra' => 'Zusatzmeldung-42']));
t(!str_contains($req('/market.php', $jar['root'])['body'], 'Zusatzmeldung-42') && str_contains($req('/market.php', $jar['owner'])['body'], 'Zusatzmeldung-42'), 'Zusatz-Meldungen nur für die Besitzerin');
$p = $req('/market.php', $jar['owner'])['body'];
t(str_contains($p, '>ghostnode admindl schluessel<') && !str_contains($p, 'sudo ghostnode') && str_contains($p, 'Schlüssel &lt;abgelaufen&gt;'), 'nicht eingerichtet: Besitzerin sieht Befehl und Meldung');
$p = $req('/market.php', $jar['frei'])['body'];
t(!str_contains($p, 'ghostnode admindl') && !str_contains($p, 'abgelaufen') && str_contains($p, 'Noch keine Dateien vorhanden'), 'mit Recht: nur „noch keine Dateien“');
$put($list);
// neue Ausgabe während des Abrufs: läuft mit der geöffneten Datei zu Ende; Entzug bricht weiterhin ab
$big = str_repeat('abcdefgh', 200000);
mkdir($tmp . '/adl/dateien/windows-2-ef', 0750);
$lb = $list; $lb['reihen'][0] = array_merge($lb['reihen'][0], ['ordner' => 'windows-2-ef', 'dateien' => [['id' => str_repeat('d', 24), 'name' => 'gross.bin', 'size' => strlen($big), 'sha256' => hash('sha256', $big)]]]);
$neu = function () use ($tmp, $big, $lb, $put) { if (!is_dir($tmp . '/adl/dateien/windows-2-ef')) mkdir($tmp . '/adl/dateien/windows-2-ef', 0750); file_put_contents($tmp . '/adl/dateien/windows-2-ef/gross.bin', $big); $put($lb); };
$neu();
file_put_contents($tmp . '/mitte.php', '<?php unlink(' . var_export($tmp . '/adl/dateien/windows-2-ef/gross.bin', true) . '); file_put_contents(' . var_export($tmp . '/adl/liste.json', true) . ', ' . var_export(json_encode($list), true) . ');');
$d = $req('/market.php?adl=' . str_repeat('d', 24) . '&mitte=1', $jar['frei']);
t($d['code'] === 200 && strlen($d['body']) === strlen($big) && $d['body'] === $big, 'neue Ausgabe während des Abrufs: läuft zu Ende (' . strlen($d['body']) . ')');
$neu();
file_put_contents($tmp . '/mitte.php', '<?php site_db()->prepare("DELETE FROM user_permissions WHERE user_id = ? AND permission = ?")->execute([' . $F . ', "downloads.admin"]);');
$d = $req('/market.php?adl=' . str_repeat('d', 24) . '&mitte=1', $jar['frei']);
t(strlen($d['body']) < strlen($big), 'Entzug während des Abrufs: bricht ab');
uperm_grant($as($oid), $F, 'downloads.admin', null, 'Test', $web);
// Grauzonen-Gruppe während des Abrufs entzogen (weitere Werkzeuge): das Recht bleibt gespeichert, der Abruf bricht ab
$lx = $list; $lx['reihen'][1] = array_merge($lx['reihen'][1], ['ordner' => 'x-2-gh', 'dateien' => [['id' => str_repeat('e', 24), 'name' => 'gross.bin', 'size' => strlen($big), 'sha256' => hash('sha256', $big)]]]);
mkdir($tmp . '/adl/dateien/x-2-gh', 0750); file_put_contents($tmp . '/adl/dateien/x-2-gh/gross.bin', $big); $put($lx);
file_put_contents($tmp . '/mitte.php', '<?php /* nichts */');
$d = $req('/market.php?adl=' . str_repeat('e', 24) . '&mitte=1', $jar['extra']);
t($d['code'] === 200 && $d['body'] === $big, 'weitere Werkzeuge mit Gruppe: ganze Datei (' . strlen($d['body']) . ')');
file_put_contents($tmp . '/mitte.php', '<?php site_db()->prepare("DELETE FROM user_permissions WHERE user_id = ? AND permission = ?")->execute([' . $X . ', "grauzone.gruppe"]);');
$d = $req('/market.php?adl=' . str_repeat('e', 24) . '&mitte=1', $jar['extra']);
t(strlen($d['body']) < strlen($big) && in_array('downloads.extra', uperm_active($X), true), 'Gruppe während des Abrufs entzogen: bricht ab');
uperm_grant($as($oid), $X, 'grauzone.gruppe', null, '', $web);
$put($list);
// Entzug wirkt sofort
uperm_revoke($as($oid), $F, 'downloads.admin', $web);
t($req('/market.php?adl=' . $idA, $jar['frei'])['code'] === 404, 'Entzug: sofort 404');

// ---------- Protokoll und Löschung
$l = json_decode((string)$db->query("SELECT value FROM settings WHERE key = 'admindl_log'")->fetchColumn(), true) ?: [];
t(count(array_filter($l, fn($e) => $e['uid'] === $F && $e['id'] === $idA)) === 1, 'eigene Liste: ein Eintrag je Konto und Datei (Fortsetzen zählt nicht neu)');
$gen = $db->query("SELECT detail FROM audit_log WHERE action = 'Datei abgerufen'")->fetchAll(PDO::FETCH_COLUMN);
t(count($gen) === 0, 'allgemeines Protokoll: kein Eintrag je Download');
set_setting(ADL_LOG, (string)json_encode($l));
adl_forget($F);
t(!array_filter(adl_log(), fn($e) => $e['uid'] === $F), 'Konto gelöscht: Einträge weg');
// Datenexport und Reste der Bremse
require_once $root . '/inc/modules/me.php';
set_setting(ADL_LOG, (string)json_encode($l));
$exp = me_export(user_load($F));
t(isset($exp['abgerufene_dateien']) && in_array('GhostNode-Admin-Windows-1.2.0-Setup.exe', array_column($exp['abgerufene_dateien'], 'datei'), true) && !in_array('zusatz-1.bin', array_column($exp['abgerufene_dateien'], 'datei'), true) && !isset($exp['abgerufene_dateien'][0]['uid']), 'Datenexport: eigene Downloads');
t(!isset(me_export(user_load($M))['abgerufene_dateien']), 'Datenexport ohne Downloads: nichts');
$h = adl_slot($F); if ($h) fclose($h);
t(count(glob(DATA_DIR . '/admindl/' . $F . '{.,-}*', GLOB_BRACE)) > 0, 'Bremsen-Dateien vorhanden');
adl_forget($F);
t(count(glob(DATA_DIR . '/admindl/' . $F . '{.,-}*', GLOB_BRACE)) === 0, 'Konto gelöscht: Bremsen-Dateien weg');
// Bremse
$hold = [adl_slot(999999), adl_slot(999999), adl_slot(999999)];
t($hold[2] !== null && adl_slot(999999) === null, 'Bremse: höchstens drei gleichzeitige Abrufe');
foreach ($hold as $h) if ($h) fclose($h);
if (time() % 60 > 50) sleep(61 - time() % 60);   // nicht über einen Minutenwechsel zählen
for ($i = 0; $i < ADL_PER_MIN; $i++) { $h = adl_slot(999998); if ($h) fclose($h); }
t(adl_slot(999998) === null, 'Bremse: je Minute begrenzt');

proc_terminate($proc); proc_close($proc);
rmrf($tmp);
echo "\n" . ($n - $fails) . "/$n bestanden\n";
exit($fails ? 1 : 0);
