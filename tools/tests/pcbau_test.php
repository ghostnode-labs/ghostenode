<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostBuild (pcbau.php): Generator und Teile-Daten, Prüflogik (über Node), Server-Speicherung, Teilen, Rechte, Auskunft und Löschen.
 *   php tools/tests/pcbau_test.php                  (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/pcbau_test.php  (lokales Test-MySQL/MariaDB)
 * Reproduzierbarkeit gegen die Quelle nur, wenn PCTEILE_QUELLE auf einen Checkout des festen Stands zeigt.
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmp = sys_get_temp_dir() . '/gnpc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/pcbau.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/pcbau_daten.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function sh(array $cmd, ?string &$out = null): int {
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return proc_close($p);
}

// ---------- Generator: falscher Stand wird abgelehnt ----------
$gen = $root . '/tools/build-pcteile.php';
mkdir($tmp . '/fremd/open-db/CPU', 0700, true);
file_put_contents($tmp . '/fremd/LICENSE.txt', "ODC Attribution License\n");
file_put_contents($tmp . '/fremd/open-db/CPU/00000000-0000-4000-8000-000000000001.json', '{"metadata":{"name":"X"}}');
$rc = sh([PHP_BINARY, $gen, '--quelle=' . $tmp . '/fremd', '--ziel=' . $tmp . '/aus'], $o);
t($rc !== 0 && str_contains($o, 'kein Git-Checkout') && !is_dir($tmp . '/aus'), 'Generator: Ordner ohne Git wird abgelehnt');
$g = ['git', '-C', $tmp . '/fremd', '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null'];
sh(['git', 'init', '-q', $tmp . '/fremd']); sh(array_merge($g, ['add', '-A'])); sh(array_merge($g, ['commit', '-qm', 'neuer Stand']));
$rc = sh([PHP_BINARY, $gen, '--quelle=' . $tmp . '/fremd', '--ziel=' . $tmp . '/aus'], $o);
t($rc !== 0 && str_contains($o, 'Falscher Stand') && !is_dir($tmp . '/aus'), 'Generator: falscher Commit wird abgelehnt');
t(PCT_COMMIT === 'ef7e601b78875a931a4ad9fa1ccce7000f3e5ecf', 'Fester Stand ist der letzte unter ODC-By');

// ---------- Teile-Daten ----------
$index = json_decode((string)file_get_contents(PCT_DIR . '/index.json'), true);
t(($index['commit'] ?? '') === PCT_COMMIT && array_keys($index['kat']) === array_keys(PCT_KATS), 'index.json: Stand und alle Kategorien');
t(str_contains((string)file_get_contents(PCT_DIR . '/LICENSE.txt'), 'ODC Attribution License'), 'Lizenztext liegt neben den Daten');
$erlaubt = array_flip(explode(' ', 'i n h y f r s ma co th bt tdp ppt ig rt rm k ff cs sl m2 sa cp wl gb q m sp cl so ecc reg ht len sw ew pc o st if w ef md eps p8 hp mb gl ch pf pl b2 b3 ps rad fl sz pwm cn in rx ry hz pa dpi wg mi re'));
$big = []; $stale = []; $bad = []; $sum = 0; $dupl = [];
foreach (PCT_KATS as $k => $_) {
    $raw = (string)file_get_contents(PCT_DIR . "/$k.json");
    if (strlen((string)gzencode($raw, 9)) >= 400 * 1024) $big[] = $k;
    if (substr(hash('sha256', $raw), 0, 12) !== ($index['kat'][$k]['stempel'] ?? '')) $stale[] = $k;
    if (preg_match('~retailer|source_product_id|amazon|newegg|identifiers|https?://|"upc"|"ean"~i', $raw, $m)) {
        // Produktnamen dürfen Händlermarken enthalten (z. B. Amazon Basics) – Kennungen und Adressen nie
        if (!in_array(strtolower($m[0]), ['amazon', 'newegg'], true)) $bad[] = "$k: $m[0]";
    }
    $d = json_decode($raw, true); $ids = [];
    foreach ($d['teile'] as $x) {
        $sum++;
        if (array_diff_key($x, $erlaubt)) $bad[] = "$k: " . implode(',', array_keys(array_diff_key($x, $erlaubt)));
        if (isset($ids[$x['i']])) $dupl[] = $x['i']; $ids[$x['i']] = 1;
        if (isset($x['y']) && ($x['y'] < 1995 || $x['y'] > 2027)) $bad[] = "$k: Jahr " . $x['y'];
        foreach (['ch', 'gl', 'ht', 'len', 'w'] as $f) if (isset($x[$f]) && $k !== 'cooler' && $x[$f] === 0) $bad[] = "$k: 0 bei $f";
        if (isset($x['rad']) && ($x['w'] ?? null) !== 1) $bad[] = "$k: Radiator ohne Wasserkühlung";
    }
    if (count($d['teile']) !== $index['kat'][$k]['anzahl']) $stale[] = "$k (Anzahl)";
}
t(!$big, 'jede Datei gzip unter 400 KB ' . implode(' ', $big));
t(!$stale, 'Stempel und Anzahl passen zu den Dateien ' . implode(' ', $stale));
t(!$bad, 'nur erlaubte Felder, keine Händler-Kennungen/Adressen, keine unsinnigen Werte ' . implode(' | ', array_slice($bad, 0, 5)));
t(!$dupl && $sum > 30000, "Kennungen je Kategorie eindeutig, $sum Teile");

$quelle = (string)getenv('PCTEILE_QUELLE');
if ($quelle !== '') {
    $rc = sh([PHP_BINARY, $gen, '--quelle=' . $quelle, '--ziel=' . $tmp . '/neu'], $o);
    $diff = [];
    foreach (array_merge(array_keys(PCT_KATS), ['index']) as $k) if (@file_get_contents($tmp . "/neu/$k.json") !== file_get_contents(PCT_DIR . "/$k.json")) $diff[] = $k;
    t($rc === 0 && !$diff, 'reproduzierbar: neuer Lauf ergibt dieselben Dateien ' . implode(' ', $diff));
} else echo "--   Reproduzierbarkeit übersprungen (PCTEILE_QUELLE nicht gesetzt)\n";

// ---------- Prüflogik (dieselbe Datei wie im Browser) ----------
$rc = sh(['node', $root . '/tools/tests/pcbau_check_test.js'], $o);
if (preg_match_all('/^FAIL .*$/m', $o, $m)) echo implode("\n", $m[0]) . "\n";
preg_match('/(\d+) Prüfungen, (\d+) fehlgeschlagen/', $o, $m);
t($rc === 0 && ($m[2] ?? '') === '0', 'Prüfregeln (Node): ' . ($m[0] ?? trim(substr($o, -300))));

// ---------- Server: Prüfung des Setups, Speichern, Grenzen, Teilen ----------
require $root . '/inc/modules/pcbau.php';
require $root . '/inc/modules/konto_loeschen.php';
require $root . '/inc/modules/me.php';
$PW = 'Test-' . bin2hex(random_bytes(12));
$OWNER = auth_configured() ? 0 : auth_create('owner' . bin2hex(random_bytes(3)), $PW, 1, 'Besitzerin');
$NAME = 'bau' . bin2hex(random_bytes(3));
$A = auth_create($NAME, $PW, 2, 'A'); $B = auth_create('bau2' . bin2hex(random_bytes(3)), $PW, 2, 'B');
pages_sync();
$db = site_db();
t(SITE_SCHEMA_VERSION >= 45 && in_array('pcbau_setups', db_tables($db), true) && in_array('pcbau_bremse', db_tables($db), true), 'Migration 45 (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');
$st = $db->prepare("SELECT access FROM pages WHERE slug = 'pcbau.php'"); $st->execute();
t($st->fetchColumn() === 'public', 'Seite ist für alle im Seitenverzeichnis');

$erstes = fn(string $k) => (string)array_key_first(pb_teile($k));
$gut = ['v' => 1, 'name' => " Mein <b>Bau</b>\n", 'budget' => 150000, 'marke' => 'Corsair', 'fremd' => 1, 'teile' => [
    ['k' => 'cpu', 'i' => $erstes('cpu'), 'q' => 1, 'p' => 44990, 'x' => '<script>'],
    ['k' => 'ssd', 'i' => $erstes('ssd'), 'q' => 2, 'p' => null],
    ['k' => 'case', 'q' => 1, 'own' => ['n' => 'Eigenes <img src=x onerror=alert(1)>', 'gl' => 300, 'mb' => ['ATX', 'Quatsch'], 'boese' => 'x']],
]];
$c = pb_pruefe_setup(json_encode($gut));
t($c['name'] === 'Mein <b>Bau</b>' && !isset($c['fremd']) && !isset($c['teile'][0]['x']) && !isset($c['teile'][2]['own']['boese']) && $c['teile'][2]['own']['mb'] === ['ATX'] && $c['teile'][1]['q'] === 2, 'Setup: nur bekannte Felder und Werte bleiben');
$schlecht = [
    'kein JSON' => '{', 'falsche Version' => ['v' => 2, 'teile' => []], 'unbekannte Kategorie' => ['v' => 1, 'teile' => [['k' => 'x', 'i' => 'a']]],
    'Kennung nicht in den Daten' => ['v' => 1, 'teile' => [['k' => 'cpu', 'i' => '000000000000']]], 'Einzel-Platz doppelt' => ['v' => 1, 'teile' => [['k' => 'cpu', 'i' => $erstes('cpu')], ['k' => 'cpu', 'i' => $erstes('cpu')]]],
    'Menge 99' => ['v' => 1, 'teile' => [['k' => 'ssd', 'i' => $erstes('ssd'), 'q' => 99]]], 'eigenes Teil ohne Namen' => ['v' => 1, 'teile' => [['k' => 'cpu', 'own' => ['s' => 'AM5']]]],
    'eigener Wert außerhalb' => ['v' => 1, 'teile' => [['k' => 'case', 'own' => ['n' => 'x', 'gl' => 99999]]]], 'zu viele Teile' => ['v' => 1, 'teile' => array_fill(0, PB_MAX_TEILE + 1, ['k' => 'acc', 'i' => $erstes('acc')])],
    'zu groß' => str_repeat(' ', PB_MAX_BYTES + 1),
];
$durch = [];
foreach ($schlecht as $was => $roh) { try { pb_pruefe_setup(is_array($roh) ? json_encode($roh) : $roh); $durch[] = $was; } catch (InvalidArgumentException $e) {} }
t(!$durch, 'Setup: ' . count($schlecht) . ' ungültige Eingaben abgelehnt ' . implode(', ', $durch));

$wirft = function (callable $f): bool { try { $f(); return false; } catch (InvalidArgumentException $e) { return true; } };
$id = pb_speichern($A, 0, json_encode($gut));
t($id > 0 && count(pb_liste($A)) === 1 && pb_liste($B) === [], 'Speichern: nur das eigene Konto sieht es');
t($wirft(fn() => pb_speichern($B, $id, json_encode($gut))) && $wirft(fn() => pb_loeschen($B, $id)) && $wirft(fn() => pb_umbenennen($B, $id, 'x')) && $wirft(fn() => pb_kopieren($B, $id)) && $wirft(fn() => pb_teilen($B, $id)) && $wirft(fn() => pb_teilen_aus($B, $id)), 'fremde Setups: kein Ändern, Löschen, Kopieren, Teilen');
pb_umbenennen($A, $id, 'Neuer Name'); $k = pb_kopieren($A, $id);
$namen = array_column(pb_liste($A), 'name');
t(in_array('Neuer Name', $namen, true) && in_array('Neuer Name (Kopie)', $namen, true), 'Umbenennen und Kopieren');
$token = pb_teilen($A, $id);
$st = $db->prepare('SELECT share FROM pcbau_setups WHERE id = ?'); $st->execute([$id]);
t(preg_match('/^[0-9a-f]{32}$/', $token) === 1 && $st->fetchColumn() === hash('sha256', $token) && (pb_geteilt($token)['name'] ?? '') === 'Neuer Name', 'Teilen: Zufallslink, gespeichert nur als Prüfsumme');
$t2 = pb_teilen($A, $id);
t(pb_geteilt($token) === null && pb_geteilt($t2) !== null && pb_geteilt('x') === null && pb_geteilt(str_repeat('0', 32)) === null, 'neuer Link ersetzt den alten; unbekannte Links zeigen nichts');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]);
t(pb_geteilt($t2) === null, 'gesperrtes Konto: Link zeigt nichts');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]);

$ex = pb_export_user($A);
t(count($ex) === 2 && !str_contains((string)json_encode($ex), hash('sha256', $t2)) && !str_contains((string)json_encode($ex), $t2), 'Auskunft: Setups ohne Link-Prüfsumme');
$st = user_load($A); $aus = me_export($st);
t(count($aus['ghostbuild'] ?? []) === 2, 'Auskunft in „Mein Bereich“ enthält die Setups');

$db->prepare('DELETE FROM pcbau_bremse')->execute();
$gebremst = false;
for ($i = 0; $i <= PB_PRO_MINUTE + 1; $i++) if ($wirft(fn() => pb_umbenennen($A, $id, 'n' . $i))) { $gebremst = true; break; }
t($gebremst && $i >= PB_PRO_MINUTE - 1, 'Bremse je Konto und Minute');
$db->prepare('DELETE FROM pcbau_bremse')->execute();
while (pb_count($A) < PB_MAX_SETUPS) $db->prepare('INSERT INTO pcbau_setups (user_id, name, data) VALUES (?, ?, ?)')->execute([$A, 'x', '{"v":1,"teile":[]}']);
t($wirft(fn() => pb_speichern($A, 0, json_encode($gut))) && $wirft(fn() => pb_kopieren($A, $id)) && pb_speichern($A, $id, json_encode($gut)) === $id, 'höchstens ' . PB_MAX_SETUPS . ' Setups; Überschreiben geht weiter');
$token = pb_teilen($A, $id);

// ---------- Seite über den eingebauten Server ----------
$dbCfg = isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '';
file_put_contents($tmp . '/router.php', '<?php ' . $dbCfg . 'define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); chdir(' . var_export($root, true) . ');
$f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/");
if ($f === "__login") { require ' . var_export("$root/inc/core/pages.php", true) . '; require ' . var_export("$root/tools/tests/_2fa.php", true) . '; auth_session(); test_2fa_login((int)$_GET["u"]); echo csrf_token(); exit; }
if (!preg_match("/^[A-Za-z0-9_-]+\.php$/", $f) || !is_file($f)) return false;
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$srv = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $tmp, '-S', '127.0.0.1:' . $port, '-t', $root, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$web = function (string $path, ?array $post = null, array $kopf = [], string $jar = 'gast') use ($port, $tmp): array {
    $ch = curl_init("http://127.0.0.1:$port/$path"); $h = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => "$tmp/$jar.jar", CURLOPT_COOKIEJAR => "$tmp/$jar.jar", CURLOPT_HTTPHEADER => $kopf,
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$h) { $p = explode(':', $l, 2); if (isset($p[1])) $h[strtolower($p[0])] = trim($p[1]); return strlen($l); }]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    $body = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); unset($ch);
    return [$code, $body, $h];
};
[$code, $html] = $web('pcbau.php');
t($code === 200 && str_contains($html, 'id="pb-conf"') && str_contains($html, 'ODC-By') && !preg_match('~<(script|link|img)\b[^>]*(src|href)="https?://~i', $html), 'Gast: Seite lädt, Lizenzhinweis, nichts von fremden Servern');
[$code, $body, $h] = $web('pcbau.php?daten=cpu', null, ['Accept-Encoding: gzip']);
t($code === 200 && ($h['content-encoding'] ?? '') === 'gzip' && str_contains((string)gzdecode($body), '"kat":"cpu"'), 'Teile-Daten werden gepackt ausgeliefert');
t($web('pcbau.php?daten=..%2Fconfig')[0] === 404 && $web('pcbau.php?daten=lizenz')[0] === 200, 'nur bekannte Kategorien');
t($web('pcbau.php', ['action' => 'save', 'setup' => json_encode($gut)])[0] === 403, 'Gast: Speichern abgelehnt');
[$code, $html, $h] = $web('pcbau.php?teilen=' . $token);
t($code === 200 && str_contains($h['x-robots-tag'] ?? '', 'noindex') && str_contains($html, 'name="robots" content="noindex') && str_contains($html, '&lt;img src=x onerror=alert(1)&gt;') && !str_contains($html, '<img src=x') && !str_contains($html, $NAME), 'geteilte Ansicht: noindex, maskiert, ohne Kontonamen');
pb_teilen_aus($A, $id);
t($web('pcbau.php?teilen=' . $token)[0] === 404, 'widerrufener Link: 404');
$csrf = trim($web('__login?u=' . $B, null, [], 'b')[1]);
$save = ['action' => 'save', 'id' => 0, 'setup' => json_encode($gut)];
t($web('pcbau.php', $save, [], 'b')[0] === 403, 'angemeldet ohne CSRF-Token: abgelehnt');
t($web('pcbau.php', $save, ['X-CSRF-Token: ' . $csrf, 'Origin: https://boese.example'], 'b')[0] === 403, 'fremde Herkunft: abgelehnt');
[$code, $body] = $web('pcbau.php', $save, ['X-CSRF-Token: ' . $csrf], 'b');
t($code === 200 && ($j = json_decode($body, true)) && !empty($j['ok']) && count(pb_liste($B)) === 1, 'angemeldet mit Token: gespeichert');
proc_terminate($srv); proc_close($srv);

konto_loeschen(user_load($A));
$rest = 0;
foreach (['pcbau_setups', 'pcbau_bremse'] as $tab) { $st = $db->prepare("SELECT COUNT(*) FROM $tab WHERE user_id = ?"); $st->execute([$A]); $rest += (int)$st->fetchColumn(); }
t($rest === 0 && count(pb_liste($B)) === 1, 'Kontolöschung nimmt die eigenen Setups mit, fremde bleiben');
if (db_is_mysql()) { konto_loeschen(user_load($B)); }

// ---------- Aufräumen ----------
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
echo "\n$n Prüfungen, $fails fehlgeschlagen\n";
exit($fails ? 1 : 0);
