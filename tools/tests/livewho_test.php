<?php
/**
 * Tests für nexusacct.php?a=live_who (9.2: Prüfweg für Push-Verbindungen von GhostNode Live) – nur Testdaten, keine echten Konten.
 *   php tools/tests/livewho_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/livewho_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet dafür kurz eingebaute PHP-Server (127.0.0.1, freier Port) mit einem Test-Schlüssel in GN_LIVE_SECRET.
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnlive-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nexusacct.php';
require __DIR__ . '/../../inc/modules/toybox.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

$db = nx_db();
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
if (db_is_mysql()) foreach (['nexus_accounts', 'nexus_devices'] as $tb) $db->exec('DELETE FROM ' . $tb);
$u = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-444444444444';
$users = ['plain' => $u('a'), 'adult' => $u('b'), 'banned' => $u('c')];
$tok = [];
foreach ($users as $k => $uid) {
    $age = $k === 'adult' ? time() + 86400 : 0;
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, ?, ?, ?)")
        ->execute([$uid, 'Test ' . $k, time(), time(), $age, $k === 'adult' ? 1 : 0, $k === 'banned' ? 1 : 0]);
        $db->exec("UPDATE nexus_accounts SET age_src = 'web' WHERE age_until > 0");   // 9.4: nur über das Profil bestätigte Freigaben zählen
    $tok[$k] = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen) VALUES (?, ?, ?, ?, ?)')->execute([hash('sha256', $tok[$k]), $uid, 'Test', time(), time()]);
}

$SECRET = bin2hex(random_bytes(24));   // 48 Zeichen, nur für diesen Lauf
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$procs = [];
function serve(string $secret): int {
    global $tmp, $procs;
    $router = $tmp . '/router.php';
    file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . '); $f = ltrim(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if (!in_array($f, ["nexusacct.php", "toyrelay.php"], true)) { http_response_code(404); exit; } require $f;');
    $sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
    $env = array_merge(getenv(), ['GN_LIVE_SECRET' => $secret]);
    $procs[] = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $env);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    return $port;
}
function call(int $port, string $path, array $body, ?string $hdr): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $h = ['Content-Type: application/json'];
    if ($hdr !== null) $h[] = 'X-GhostNode-Live: ' . $hdr;
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $d = json_decode($r, true);
    return (is_array($d) ? $d : ['error' => 'kein JSON: ' . substr($r, 0, 200)]) + ['_code' => $code, '_raw' => $r];
}
$W = '/nexusacct.php?a=live_who';

try {
    $p = serve($SECRET);
    // genau das, was apps/nexus-live/live.js schickt: {"token","scope":"push"} + X-GhostNode-Live
    $r = call($p, $W, ['token' => $tok['plain'], 'scope' => 'push'], $SECRET);
    t($r['_code'] === 200 && ($r['box'] ?? '') === tb_hash($users['plain']), 'live_who: gültiges Konto ohne 18+ → Briefkasten ' . $r['_raw']);
    t((bool)preg_match('/^[0-9a-f]{64}$/', (string)($r['box'] ?? '')), 'live_who: Briefkasten passt zur Prüfung in live.js (64 hex)');
    unset($r['_code'], $r['_raw']);
    t(array_keys($r) === ['box'], 'live_who: Antwort enthält nur „box“');
    $raw = call($p, $W, ['token' => $tok['plain'], 'scope' => 'push'], $SECRET)['_raw'];
    t(stripos($raw, 'usr_') === false && stripos($raw, 'Test plain') === false && stripos($raw, 'verified') === false, 'live_who: keine VRChat-ID, kein Name, kein 18+-Status in der Antwort');
    $r = call($p, $W, ['token' => $tok['adult'], 'scope' => 'push'], $SECRET);
    t($r['_code'] === 200 && ($r['box'] ?? '') === tb_hash($users['adult']), 'live_who: Konto mit 18+ ebenso (gleiche Antwortform)');
    t(($r['box'] ?? '') === call($p, '/toyrelay.php?a=who', ['token' => $tok['adult'], 'to' => str_repeat('0', 64)], $SECRET)['box'], 'live_who: gleicher Briefkasten wie toyrelay.php?a=who (für /notify)');

    // Schlüssel
    t(call($p, $W, ['token' => $tok['plain'], 'scope' => 'push'], null)['_code'] === 403, 'live_who: ohne Schlüssel → 403');
    $r = call($p, $W, ['token' => $tok['plain'], 'scope' => 'push'], $SECRET . 'x');
    t($r['_code'] === 403 && !isset($r['box']), 'live_who: falscher Schlüssel → 403, kein Briefkasten');
    t(call($p, $W, ['token' => $tok['plain'], 'scope' => 'push'], substr($SECRET, 0, -1))['_code'] === 403, 'live_who: Schlüssel ohne letztes Zeichen → 403');
    t(call($p, $W, ['token' => $tok['plain'], 'scope' => 'push'], '')['_code'] === 403, 'live_who: leerer Schlüssel → 403');

    // Konto-Token
    t(call($p, $W, ['token' => 'quatsch', 'scope' => 'push'], $SECRET)['_code'] === 401, 'live_who: ungültiges Token → 401');
    t(call($p, $W, ['token' => bin2hex(random_bytes(32)), 'scope' => 'push'], $SECRET)['_code'] === 401, 'live_who: unbekanntes Token → 401');
    t(call($p, $W, ['scope' => 'push'], $SECRET)['_code'] === 401, 'live_who: ohne Token → 401');
    $r = call($p, $W, ['token' => $tok['banned'], 'scope' => 'push'], $SECRET);
    t($r['_code'] === 401 && !isset($r['box']), 'live_who: gesperrtes Konto → 401');
    t(call($p, $W, ['token' => $tok['plain']], $SECRET)['_code'] === 400, 'live_who: ohne scope „push“ → 400');
    t(call($p, $W, ['token' => $tok['plain'], 'scope' => 'toy'], $SECRET)['_code'] === 400, 'live_who: anderer scope → 400');
    // Abmelden wirkt sofort (Neuprüfung alle 10 min in live.js)
    $db->prepare('DELETE FROM nexus_devices WHERE token_hash = ?')->execute([hash('sha256', $tok['adult'])]);
    t(call($p, $W, ['token' => $tok['adult'], 'scope' => 'push'], $SECRET)['_code'] === 401, 'live_who: abgemeldetes Gerät → 401');

    // 18+-Weg bleibt unverändert streng
    t(call($p, '/toyrelay.php?a=who', ['token' => $tok['plain'], 'to' => str_repeat('0', 64)], $SECRET)['_code'] === 403, 'toyrelay who: ohne Verified 18+ weiterhin 403');

    // Server ohne bzw. mit zu kurzem Schlüssel: Weg ist zu
    $p2 = serve('kurz');
    t(call($p2, $W, ['token' => $tok['plain'], 'scope' => 'push'], 'kurz')['_code'] === 403, 'live_who: Server-Schlüssel < 32 Zeichen → immer 403');
    $p3 = serve('');
    t(call($p3, $W, ['token' => $tok['plain'], 'scope' => 'push'], '')['_code'] === 403, 'live_who: ohne GN_LIVE_SECRET → 403');
    // Bremse: mit Schlüssel keine IP-Bremse (viele Push-Verbindungen über denselben Dienst), ohne Schlüssel schon
    $all = true;
    for ($i = 0; $i < 70; $i++) $all = $all && call($p, $W, ['token' => $tok['plain'], 'scope' => 'push'], $SECRET)['_code'] === 200;
    t($all, 'live_who: 70 Prüfungen pro Minute mit Schlüssel ohne 429');
    $got429 = false;   // Zähler je Kalenderminute (60): 130 Versuche, damit ein Minutenwechsel mittendrin den Test nicht kippt
    for ($i = 0; $i < 130 && !$got429; $i++) $got429 = call($p, $W, ['token' => $tok['plain'], 'scope' => 'push'], 'falsch' . $i)['_code'] === 429;
    t($got429, 'live_who: Rateversuche ohne Schlüssel laufen in die Bremse (429)');

} finally {
    foreach ($procs as $pr) proc_terminate($pr);
    if ($fails) echo "--- Server-Log (Fehler) ---\n" . implode("\n", preg_grep('/Accepted|Closing|speculative|started/', explode("\n", (string)@file_get_contents($tmp . '/srv.log')), PREG_GREP_INVERT)) . "\n";
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
