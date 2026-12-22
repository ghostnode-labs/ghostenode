<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für GhostCommunity E5 „verschlüsselter Chat im Browser“ – Server (gchatapi.php, inc/modules/gcchat.php, nexuschat_core.php).
 * Nur Testkonten und Zufallsbytes als „Chiffretext“; kein Netz außer 127.0.0.1 (eingebauter PHP-Server mit mehreren Arbeitern).
 *   php tools/tests/gcchat_test.php        (SQLite)      php tools/ci/my.php tools/tests/gcchat_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngcc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/gcchat.php';
require_once $root . '/inc/modules/gchooks.php';
require_once $root . '/inc/modules/konto_loeschen.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db(); $nc = nx_db(); $tag = bin2hex(random_bytes(3));
$q = function (string $sql, array $p = []) use ($nc) { $st = $nc->prepare($sql); $st->execute($p); $v = $st->fetchColumn(); $st->closeCursor(); return $v; };

// ---------- Migration ----------
t((int)$nc->query('PRAGMA user_version')->fetchColumn() >= 29, 'Migration: Schema ≥ 29');
t(count(array_intersect(['kind', 'inst', 'seq', 'shared', 'cert_by', 'cert_sig', 'cert_at'], db_columns($nc, 'chat_devices'))) === 7, 'Migration: neue Spalten');
t(count(array_intersect(['chat_dev_gone', 'gcc_backup', 'gcc_pair'], db_tables($nc))) === 3, 'Migration: neue Tabellen');
$nc->exec('PRAGMA user_version = 28'); vrc_migrate($nc);
t((int)$nc->query('PRAGMA user_version')->fetchColumn() === 29, 'Migration ist wiederholbar');

// ---------- Testkonten ----------
$mkRole = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $mkRole('GccUse', ['community.use']); $rNone = $mkRole('GccNone', []);
$U = []; $V = []; $TOK = [];
foreach (['ann' => 'a', 'bob' => 'b', 'cat' => 'c', 'nob' => 'd', 'gnn' => ''] as $k => $c) {
    $U[$k] = auth_create('gcc' . $k . $tag, 'Test-Passwort-123!', $k === 'nob' ? $rNone : $rUse, 'GCC ' . $k);
    if ($c === '') continue;
    $V[$k] = 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(md5($c . $tag), 0, 12);
    vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, '', ?)")->execute([$U[$k], $V[$k], 'GCC ' . $k, time()]);
    nx_account_ensure($V[$k], 'GCC ' . $k, 'Test');
    $TOK[$k] = bin2hex(random_bytes(32));
    $nc->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, ?)')->execute([hash('sha256', $TOK[$k]), $V[$k], 'App', time(), time(), $U[$k]]);
}

// ---------- zwei Server: „tor“ (Test-Einlass wie später B10) und „pur“ (nur die echte Sitzung) ----------
$free = function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int)explode(':', stream_socket_get_name($s, false))[1]; fclose($s); return $p; };
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$boot = '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath($root), true) . '); $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if (!in_array($p, ["/gchatapi.php", "/nexuschat.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $p; ';
$hook = 'if (isset($_SERVER["HTTP_X_TEST_USER"])) { function gcc_tor_session(): array { $u = user_load((int)$_SERVER["HTTP_X_TEST_USER"]); if ($u && !empty($_SERVER["HTTP_X_TEST_PREVIEW"])) $u["preview"] = ["role" => 1]; return ["user" => $u, "csrf" => "tok-" . (int)$_SERVER["HTTP_X_TEST_USER"]]; } } ';
file_put_contents($tmp . '/tor.php', $boot . $hook . 'require "." . $p;');
file_put_contents($tmp . '/pur.php', $boot . 'require "." . $p;');
$PORT = []; $procs = [];
foreach (['tor', 'pur'] as $s) {
    $PORT[$s] = $free();
    $procs[] = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $PORT[$s], $tmp . '/' . $s . '.php'], [1 => ['file', $tmp . '/' . $s . '.log', 'a'], 2 => ['file', $tmp . '/' . $s . '.log', 'a']], $pipes, null,
        getenv() + ['PHP_CLI_SERVER_WORKERS' => '6', 'GN_GCHAT_HOST' => '127.0.0.1:' . $PORT[$s]]);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $PORT[$s]); $i++) usleep(100000);
}
function curl_of(string $port, string $path, ?string $body, array $head) {
    $ch = curl_init('http://127.0.0.1:' . $port . '/' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $head, CURLOPT_TIMEOUT => 30] + ($body === null ? [] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]));
    return $ch;
}
function dec(string $r, int $code): array { $d = json_decode($r, true); return is_array($d) ? $d + ['_code' => $code] : ['_code' => $code, '_raw' => $r]; }
/** Kopfzeilen des Browsers für Konto $k (null = Wert weglassen) */
function webhead(string $k, array $o = []): array {
    global $U, $PORT;
    $h = ['Content-Type' => 'application/json', 'Origin' => 'http://127.0.0.1:' . $PORT['tor'], 'X-CSRF-Token' => 'tok-' . $U[$k], 'X-Test-User' => (string)$U[$k]];
    foreach ($o as $key => $v) if ($v === null) unset($h[$key]); else $h[$key] = $v;
    return array_map(fn($k2, $v) => "$k2: $v", array_keys($h), $h);
}
function web(string $k, string $a, array $body = [], array $head = [], string $server = 'tor'): array {
    global $PORT;
    $ch = curl_of((string)$PORT[$server], 'gchatapi.php?a=' . $a, json_encode((object)$body), webhead($k, $head));
    $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return dec($r, $c);
}
function app(string $k, string $a, array $body = []): array {
    global $PORT, $TOK;
    $ch = curl_of((string)$PORT['tor'], 'nexuschat.php?a=' . $a, json_encode(['token' => $TOK[$k]] + $body), ['Content-Type: application/json']);
    $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return dec($r, $c);
}
function keys(): array { $s = sodium_crypto_sign_keypair(); $pk = sodium_crypto_sign_publickey($s); return ['sk' => sodium_crypto_sign_secretkey($s), 'iks' => $pk, 'ikd' => random_bytes(32), 'spk' => random_bytes(32), 'dev' => substr(hash('sha256', $pk), 0, 16)]; }
function pubb(array $k, int $opks = 2, int $from = 1): array {
    $o = [];
    for ($i = 0; $i < $opks; $i++) $o[] = ['id' => $from + $i, 'pub' => base64_encode(random_bytes(32))];
    return ['ik_dh' => base64_encode($k['ikd']), 'ik_sig' => base64_encode($k['iks']), 'spk' => ['id' => 7, 'pub' => base64_encode($k['spk']), 'sig' => base64_encode(sodium_crypto_sign_detached('spk' . $k['spk'] . $k['ikd'], $k['sk']))], 'opks' => $o];
}
$inst = fn() => bin2hex(random_bytes(24));
$seqNo = 0;
$msg = fn(string $to, string $dev) => ['to' => $to, 'dev' => $dev, 'body' => '{"c":"' . base64_encode(random_bytes(30)) . '"}'];

try {
    // ---------- Einlass: Schalter, Adresse, Herkunft, Anmeldung ----------
    $r = web('ann', 'state');
    t($r['_code'] === 503 && $r['code'] === 'off', 'Schalter Standard AUS → 503 off');
    $kApp = keys();
    $r = app('ann', 'publish', pubb($kApp));
    t(($r['device'] ?? '') === $kApp['dev'] && $r['_code'] === 200, 'App arbeitet unabhängig vom Schalter');
    $r = app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => bin2hex(random_bytes(16))]);
    t($r['_code'] === 503 && $r['code'] === 'off', 'Kopplung bei abgeschaltetem Dienst → off');
    set_setting(GCC_SETTING, '1');
    t(web('ann', 'state')['_code'] === 200, 'eingeschaltet → state');
    t(web('ann', 'state', [], ['Host' => 'localhost:1'])['_code'] === 404, 'andere Adresse → 404');
    t(web('ann', 'state', [], ['Origin' => null])['code'] === 'csrf', 'ohne Origin → abgelehnt');
    t(web('ann', 'state', [], ['Origin' => 'https://boese.example'])['code'] === 'csrf', 'fremde Origin → abgelehnt');
    t(web('ann', 'state', [], ['Sec-Fetch-Site' => 'same-site'])['code'] === 'csrf', 'Sec-Fetch-Site same-site → abgelehnt');
    t(web('ann', 'state', [], ['X-CSRF-Token' => null])['code'] === 'csrf' && web('ann', 'state', [], ['X-CSRF-Token' => 'tok-0'])['code'] === 'csrf', 'CSRF-Token fehlt/falsch → abgelehnt');
    $ch = curl_of((string)$PORT['tor'], 'gchatapi.php?a=state', null, webhead('ann')); curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    t($c === 405, 'GET → 405');
    $r = web('ann', 'state', [], ['Origin' => 'http://127.0.0.1:' . $PORT['pur']], 'pur');
    t($r['_code'] === 401 && $r['code'] === 'locked' && !empty($r['retry']), 'ohne Sitzung (echter Weg, Test-Kopf wirkt dort nicht) → 401, wiederholbar');
    t(web('nob', 'state')['_code'] === 403, 'ohne Recht community.use → 403');
    t(web('gnn', 'state')['code'] === 'need_vrc', 'ohne verbundenes VRChat → need_vrc');
    $nc->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$V['cat']]);
    $r = web('cat', 'state');
    t($r['_code'] === 403 && $r['code'] === 'locked', 'gesperrtes Konto → 403 locked');
    $nc->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$V['cat']]);
    set_setting('maintenance', '1');
    t(web('ann', 'state')['code'] === 'maintenance', 'Wartung → 503 maintenance');
    set_setting('maintenance', '0');

    // ---------- Gerät anmelden ----------
    $kW = keys(); $iA = $inst();
    t(web('ann', 'publish', pubb($kW))['code'] === 'inst', 'Browser ohne Instanz-Kennung → abgelehnt');
    $r = web('ann', 'publish', ['inst' => $iA, 'protos' => ['nexus-v1', 'nexus-ses2', 'signal-v1'], 'sig' => ['reg' => 1]] + pubb($kW));
    t(($r['device'] ?? '') === $kW['dev'] && $r['opks'] === 2 && $r['protos'] === ['nexus-v1', 'nexus-ses2'], 'Browser angemeldet, nie signal-v1');
    t((string)$q('SELECT kind FROM chat_devices WHERE device_id = ?', [$kW['dev']]) === 'web' && (int)$q('SELECT gn_uid FROM chat_devices WHERE device_id = ?', [$kW['dev']]) === $U['ann']
        && (string)$q('SELECT inst FROM chat_devices WHERE device_id = ?', [$kW['dev']]) === hash('sha256', $iA), 'gespeichert: web, Konto, nur Prüfsumme der Instanz');
    $list = app('bob', 'devices', ['uid' => $V['ann']])['devices'];
    $by = array_column($list, null, 'device');
    t(array_keys($by[$kApp['dev']]) === ['device', 'ik_dh', 'ik_sig', 'spk', 'created', 'protos'], 'App-Gerät in der Antwort unverändert (keine neuen Felder)');
    t(($by[$kW['dev']]['kind'] ?? '') === 'web' && $by[$kW['dev']]['spk']['id'] === 7 && !isset($by[$kW['dev']]['cert']), 'Browser-Gerät: kind web, spk.id Ganzzahl');
    t(web('ann', 'publish', ['inst' => $iA] + pubb($kApp))['code'] === 'foreign', 'Browser kann kein App-Gerät übernehmen');
    $r = app('ann', 'publish', pubb($kW));
    t($r['_code'] === 403 && $r['code'] === 'foreign', 'App kann kein Browser-Gerät übernehmen');
    t(web('bob', 'publish', ['inst' => $iA] + pubb($kW))['error'] === 'Gerät gehört zu einem anderen Konto.', 'fremdes Gerät → abgelehnt');
    t(web('ann', 'publish', ['inst' => $inst()] + pubb($kW))['code'] === 'anderswo', 'andere Instanz ohne reset → 409 anderswo');
    foreach (['fetch', 'ack'] as $a) {
        t(web('ann', $a, ['device' => $kApp['dev'], 'inst' => $iA])['code'] === 'foreign', "Browser: $a auf App-Gerät → nie");
        t(app('ann', $a, ['device' => $kW['dev']])['error'] === 'Gerät nicht registriert.', "App: $a auf Browser-Gerät → nie");
        t(web('ann', $a, ['device' => $kW['dev'], 'inst' => $inst()])['code'] === 'anderswo', "$a mit falscher Instanz → anderswo");
        t(web('bob', $a, ['device' => $kW['dev'], 'inst' => $iA])['error'] === 'Gerät nicht registriert.', "$a eines fremden Kontos → abgelehnt");
    }

    // ---------- Zertifikat ----------
    $kC = keys(); $at = 1766000000000; $uid = $V['ann'];
    $sign = fn(array $iss, array $new, int $at) => base64_encode(sodium_crypto_sign_detached("nexus-devcert-v1\0" . chr(strlen($uid)) . $uid . $iss['iks'] . $new['iks'] . $new['ikd'] . pack('J', $at), $iss['sk']));
    $iC = $inst();
    t(web('ann', 'publish', ['inst' => $iC, 'cert' => ['by' => $kApp['dev'], 'sig' => $sign($kApp, $kC, $at + 1), 'at' => $at]] + pubb($kC))['code'] === 'cert', 'falsche Signatur → abgelehnt');
    t(web('ann', 'publish', ['inst' => $iC, 'cert' => ['by' => str_repeat('0', 16), 'sig' => $sign($kApp, $kC, $at), 'at' => $at]] + pubb($kC))['code'] === 'cert', 'unbekannter Aussteller → abgelehnt');
    t((int)$q('SELECT COUNT(*) FROM chat_devices WHERE device_id = ?', [$kC['dev']]) === 0, 'ungültiges Zertifikat legt kein Gerät an');
    t(isset(web('ann', 'publish', ['inst' => $iC, 'cert' => ['by' => $kApp['dev'], 'sig' => $sign($kApp, $kC, $at), 'at' => $at]] + pubb($kC))['device']), 'gültiges Zertifikat');
    $c = array_column(web('bob', 'devices', ['uid' => $V['ann']])['devices'], null, 'device')[$kC['dev']]['cert'] ?? [];
    t($c === ['by' => $kApp['dev'], 'sig' => $sign($kApp, $kC, $at), 'at' => $at], 'devices liefert cert {by, sig, at}');

    // ---------- Grenzen für Geräte ----------
    foreach ([1, 2] as $i) web('ann', 'publish', ['inst' => $inst()] + pubb(keys()));
    $r = web('ann', 'publish', ['inst' => $inst()] + pubb(keys()));
    t($r['code'] === 'limit', 'höchstens 4 Browser');
    for ($i = 1, $ok = 0; $i < 10; $i++) $ok += isset(app('ann', 'publish', pubb(keys()))['device']) ? 1 : 0;
    t($ok === 9 && app('ann', 'publish', pubb(keys()))['error'] === 'Höchstens 10 Geräte – erst ein altes entfernen.', 'App behält 10 eigene Plätze (Browser zählen nicht mit)');
    $gone = [];
    foreach (web('ann', 'state')['devices'] as $d) if ($d['kind'] === 'web' && $d['device'] !== $kW['dev']) { web('ann', 'remove', ['device' => $d['device']]); $gone[] = $d['device']; }
    t(count($gone) === 3, 'Browser entfernt Browser');
    $new = 0; foreach ([1, 2, 3] as $i) $new += isset(web('ann', 'publish', ['inst' => $inst()] + pubb(keys()))['device']) ? 1 : 0;
    $r = web('ann', 'publish', ['inst' => $inst()] + pubb(keys()));
    t($new === 1 && $r['_code'] === 429 && !empty($r['retry']), '5 neue Browser je Tag, dann 429 (' . $new . ')');

    // ---------- Einmal-Schlüssel: nie zweimal ----------
    $kB = keys(); app('bob', 'publish', pubb($kB, 30, 100));
    $mh = curl_multi_init(); $hs = [];
    for ($i = 0; $i < 40; $i++) { $hs[$i] = curl_of((string)$PORT['tor'], 'nexuschat.php?a=bundles', json_encode(['token' => $TOK[$i % 2 ? 'ann' : 'cat'], 'uid' => $V['bob']]), ['Content-Type: application/json']); curl_multi_add_handle($mh, $hs[$i]); }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.1); } while ($run > 0);
    $ids = []; $none = 0; $bad = 0;
    foreach ($hs as $h) { $d = json_decode((string)curl_multi_getcontent($h), true); if (!isset($d['bundles'][0])) $bad++; elseif ($d['bundles'][0]['opk'] === null) $none++; else $ids[] = $d['bundles'][0]['opk']['id']; curl_multi_remove_handle($mh, $h); }
    t($bad === 0 && count($ids) === 30 && count(array_unique($ids)) === 30 && $none === 10 && is_int($ids[0]), 'gleichzeitige Abrufe: 30 Schlüssel genau einmal, Ganzzahlen (' . count($ids) . '/' . count(array_unique($ids)) . '/' . $none . '/' . $bad . ')');
    app('bob', 'publish', pubb($kB, 100, 200)); app('bob', 'publish', pubb($kB, 100, 300)); $r = app('bob', 'publish', pubb($kB, 100, 400));
    t($r['opks'] === CH_OPK_MAX, 'gespeicherte Einmal-Schlüssel je Gerät begrenzt');
    $r = web('ann', 'bundles', ['uid' => $V['bob']]);
    t(is_int($r['bundles'][0]['opk']['id']) && is_int($r['bundles'][0]['spk']['id']), 'Browser: Paket mit Ganzzahl-IDs');
    for ($i = 0; $i < CH_WEB_BUNDLES_PER_HOUR + 2; $i++) { $r = web('ann', 'bundles', ['uid' => $V['bob'], 'skip' => [$kB['dev']]]); if ($r['_code'] === 429) break; }
    t($r['_code'] === 429 && $i === CH_WEB_BUNDLES_PER_HOUR - 1, 'Browser: höchstens 60 Paket-Abrufe je Stunde und Zielperson (' . $i . ')');
    t(web('ann', 'bundles', ['uid' => 'usr_eeeeeeee-1111-2222-3333-444444444444'])['code'] === 'NODEV' && web('ann', 'devices', ['uid' => $V['cat']])['code'] === 'NODEV', 'kein Gerät/kein Konto → NODEV');

    // ---------- Senden, Abholen, Bestätigen ----------
    $send = fn(array $x = []) => web('ann', 'send', $x + ['device' => $kW['dev'], 'inst' => $iA, 'msgs' => [$msg($V['bob'], $kB['dev'])]]);
    t($send()['code'] === 'seq', 'Browser: Sendezähler Pflicht');
    t(($send(['seq' => 5])['ok'] ?? 0) === 1, 'gesendet');
    foreach ([5, 4] as $s) { $r = $send(['seq' => $s]); t($r['_code'] === 409 && $r['code'] === 'rueckgespult', "seq $s → 409 rueckgespult"); }
    t((int)$q('SELECT COUNT(*) FROM chat_inbox WHERE to_device = ?', [$kB['dev']]) === 1, 'veralteter Stand stellt nichts zu');
    $mh = curl_multi_init(); $hs = [];
    for ($i = 0; $i < 12; $i++) { $hs[$i] = curl_of((string)$PORT['tor'], 'gchatapi.php?a=send', json_encode(['device' => $kW['dev'], 'inst' => $iA, 'seq' => 6, 'msgs' => [$msg($V['bob'], $kB['dev'])]]), webhead('ann')); curl_multi_add_handle($mh, $hs[$i]); }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.1); } while ($run > 0);
    $okN = 0; foreach ($hs as $h) { $okN += (json_decode((string)curl_multi_getcontent($h), true)['ok'] ?? 0); curl_multi_remove_handle($mh, $h); }
    t($okN === 1, 'gleicher Zähler gleichzeitig: genau einmal angenommen (' . $okN . ')');
    $r = app('bob', 'fetch', ['device' => $kB['dev']]);
    t(count($r['msgs']) === 2 && $r['msgs'][0]['from_dev'] === $kW['dev'], 'App holt vom Browser');
    $r = app('bob', 'send', ['device' => $kB['dev'], 'msgs' => [$msg($V['ann'], $kW['dev'])]]);
    t(($r['ok'] ?? 0) === 1, 'App sendet ohne Zähler an den Browser');
    $r = web('ann', 'fetch', ['device' => $kW['dev'], 'inst' => $iA]);
    t(count($r['msgs']) === 1 && is_int($r['msgs'][0]['id']), 'Browser holt');
    web('ann', 'ack', ['device' => $kW['dev'], 'inst' => $iA, 'ids' => [$r['msgs'][0]['id']]]);
    t(count(web('ann', 'fetch', ['device' => $kW['dev'], 'inst' => $iA])['msgs']) === 0, 'bestätigt = gelöscht');

    // ---------- Wiederherstellen ----------
    $iA2 = $inst();
    $r = web('ann', 'publish', ['inst' => $iA2, 'reset' => 1] + pubb($kW, 3, 5000));
    t(($r['reset'] ?? false) === true && $r['opks'] === 3 && (int)$q('SELECT seq FROM chat_devices WHERE device_id = ?', [$kW['dev']]) === 0, 'Wiederherstellen: neue Instanz, alte Einmal-Schlüssel weg, Zähler neu');
    t(web('ann', 'fetch', ['device' => $kW['dev'], 'inst' => $iA])['code'] === 'anderswo' && web('ann', 'publish', ['inst' => $iA] + pubb($kW))['code'] === 'anderswo', 'alter Browser → anderswo');
    $iA = $iA2;

    // ---------- „Ansicht als Rolle“ ----------
    $pv = ['X-Test-Preview' => '1'];
    t(web('ann', 'state', [], $pv)['preview'] === true && isset(web('ann', 'devices', ['uid' => $V['bob']], $pv)['devices']) && web('ann', 'blocks', [], $pv)['_code'] === 200, 'Vorschau: Stände lesen');
    $before = (int)$q('SELECT COUNT(*) FROM chat_opks');
    foreach (['publish', 'bundles', 'send', 'fetch', 'ack', 'remove', 'blob_put', 'blob_get', 'blob_del', 'block', 'pair_put', 'pair_get', 'backup_put', 'backup_get', 'backup_del'] as $a) {
        $r = web('ann', $a, ['device' => $kW['dev'], 'inst' => $iA, 'uid' => $V['bob'], 'seq' => 99], $pv);
        t($r['_code'] === 403 && $r['code'] === 'preview', "Vorschau: $a → abgelehnt");
    }
    t((int)$q('SELECT COUNT(*) FROM chat_opks') === $before, 'Vorschau verbraucht nichts');
    t(web('ann', 'turn')['_code'] === 400 && web('ann', 'wait_put')['_code'] === 400 && web('ann', 'pair_open')['_code'] === 400, 'App-Aktionen gibt es im Browser nicht');

    // ---------- Not-Aus, Bilder, Blockieren ----------
    $id = web('ann', 'blob_put', ['data' => base64_encode(random_bytes(100)), 'allow' => [$V['bob']]])['id'] ?? '';
    $ch = curl_of((string)$PORT['tor'], 'gchatapi.php?a=blob_get', json_encode(['id' => $id]), webhead('ann')); $bin = (string)curl_exec($ch); curl_close($ch);
    t(strlen($id) === 32 && strlen($bin) === 100, 'Bild hoch und zurück (Binärantwort)');
    set_setting('discord_nsfw_off', '1');
    t(web('ann', 'blob_get', ['id' => $id])['code'] === 'panic' && web('ann', 'blob_put', ['data' => ''])['code'] === 'panic' && web('ann', 'state')['panic'] === true, 'Not-Aus: Bilder gesperrt, state meldet es');
    t(web('ann', 'fetch', ['device' => $kW['dev'], 'inst' => $iA])['_code'] === 200, 'Not-Aus: Text-Chat bleibt');
    set_setting('discord_nsfw_off', '0');
    t(web('ann', 'blob_del', ['id' => $id])['ok'] === true, 'eigenes Bild löschen');
    web('ann', 'block', ['uid' => $V['cat'], 'on' => true]);
    t((web('ann', 'blocks')['items'][0]['uid'] ?? '') === $V['cat'], 'blockieren');
    web('ann', 'block', ['uid' => $V['cat'], 'on' => false]);

    // ---------- Entfernen: nie von selbst zurück ----------
    $kX = keys(); app('bob', 'publish', pubb($kX));
    app('bob', 'remove', ['device' => $kX['dev']]);
    $r = app('bob', 'publish', pubb($kX));
    t($r['_code'] === 410 && $r['code'] === 'removed', 'entferntes App-Gerät meldet sich nicht selbst neu an');
    web('ann', 'remove', ['device' => $kW['dev']]);
    $r = web('ann', 'fetch', ['device' => $kW['dev'], 'inst' => $iA]);
    t($r['_code'] === 410 && $r['code'] === 'removed' && web('ann', 'publish', ['inst' => $iA, 'reset' => 1] + pubb($kW))['_code'] === 410, 'entfernter Browser → 410, auch mit reset');
    for ($i = 0, $hit = false; $i < CH_REMOVE_PER_HOUR && !$hit; $i++) { $k = keys(); app('bob', 'publish', pubb($k)); $hit = (app('bob', 'remove', ['device' => $k['dev']])['_code'] === 429); }
    t($hit, 'höchstens 20 Entfernungen je Stunde');

    // ---------- Sicherung ----------
    $dev = bin2hex(random_bytes(8));
    $blk = fn(string $dev, int $logN = 17, int $len = 300) => base64_encode('GCB1' . chr($logN) . chr(8) . chr(1) . chr(2) . chr(0) . random_bytes(16) . hex2bin($dev) . pack('J', time()) . random_bytes($len));
    foreach (['zu schwach' => $blk($dev, 14), 'anderes Gerät' => $blk(bin2hex(random_bytes(8))), 'zu groß' => $blk($dev, 17, GCC_BACKUP_MAX), 'kein GCB1' => base64_encode(random_bytes(100))] as $why => $bad)
        t(web('ann', 'backup_put', ['device' => $dev, 'base' => 0, 'data' => $bad])['code'] === 'format', "Sicherung $why → abgelehnt");
    $d1 = $blk($dev);
    t(web('ann', 'backup_put', ['device' => $dev, 'base' => 0, 'data' => $d1])['ver'] === 1, 'Sicherung angelegt');
    $r = web('ann', 'backup_put', ['device' => $dev, 'base' => 0, 'data' => $blk($dev)]);
    t($r['_code'] === 409 && $r['code'] === 'conflict' && $r['ver'] === 1, 'veraltete Version → 409 conflict');
    t(web('ann', 'backup_put', ['device' => $dev, 'base' => 1, 'data' => $d1])['ver'] === 2, 'neue Version');
    $l = web('ann', 'backup_list')['items'];
    t(count($l) === 1 && array_keys($l[0]) === ['device', 'ver', 'created', 'updated', 'size'], 'Liste ohne Inhalt');
    t(web('bob', 'backup_get', ['device' => $dev])['code'] === 'missing' && web('bob', 'backup_put', ['device' => $dev, 'base' => 2, 'data' => $blk($dev)])['code'] === 'foreign' && web('bob', 'backup_del', ['device' => $dev])['deleted'] === 0, 'fremde Sicherung: weder lesen noch ändern noch löschen');
    $r = web('ann', 'backup_get', ['device' => $dev]);
    t($r['data'] === $d1 && $r['ver'] === 2, 'Abruf');
    t((int)$q("SELECT COUNT(*) FROM warn_log WHERE action = 'Chat-Sicherung abgerufen' AND actor = ?", [$V['ann']]) === 1, 'Abruf protokolliert');
    for ($i = 1; $i < GCC_BACKUP_GET_PER_DAY; $i++) web('ann', 'backup_get', ['device' => $dev]);
    t(web('ann', 'backup_get', ['device' => $dev])['_code'] === 429, 'höchstens 10 Abrufe je Tag');
    for ($i = 0; $i < 3; $i++) { $d = bin2hex(random_bytes(8)); web('ann', 'backup_put', ['device' => $d, 'base' => 0, 'data' => $blk($d)]); }
    $d = bin2hex(random_bytes(8));
    t(web('ann', 'backup_put', ['device' => $d, 'base' => 0, 'data' => $blk($d)])['code'] === 'limit', 'höchstens 4 Sicherungen');
    set_setting(GCC_SETTING, '0');
    t(web('ann', 'backup_del', ['device' => $dev])['deleted'] === 1, 'Löschen geht auch bei abgeschaltetem Dienst');
    $nc->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$V['ann']]);
    t(web('ann', 'backup_del', ['all' => 1])['deleted'] === 3, 'Löschen geht auch bei Sperre');
    $nc->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$V['ann']]);
    t(web('ann', 'backup_del', ['all' => 1], ['Origin' => 'https://boese.example'])['code'] === 'csrf', 'Löschen nie von fremder Herkunft');
    set_setting(GCC_SETTING, '1');

    // ---------- Kopplung ----------
    $pid = bin2hex(random_bytes(16));
    t(app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => $pid])['ok'] === true, 'pair_open');
    t(web('bob', 'pair_get', ['pid' => $pid])['code'] === 'gone' && web('bob', 'pair_put', ['pid' => $pid, 'step' => 1, 'msg' => 'x'])['code'] === 'gone', 'fremdes Konto sieht den Code nicht');
    t(web('ann', 'pair_put', ['pid' => $pid, 'step' => 2, 'msg' => 'x'])['code'] === 'side' && app('ann', 'pair_put', ['pid' => $pid, 'step' => 1, 'msg' => 'x', 'device' => $kApp['dev']])['code'] === 'side', 'jede Seite nur ihre Schritte');
    t(app('ann', 'pair_put', ['pid' => $pid, 'step' => 2, 'msg' => 'x', 'device' => $kApp['dev']])['code'] === 'used', 'Schritt 2 erst nach Schritt 1');
    t(web('ann', 'pair_put', ['pid' => $pid, 'step' => 1, 'msg' => str_repeat('x', GCC_PAIR_MSG_MAX + 1)])['code'] === 'msg', 'zu groß → abgelehnt');
    t(web('ann', 'pair_put', ['pid' => $pid, 'step' => 1, 'msg' => 'm1'])['ok'] === true && web('ann', 'pair_put', ['pid' => $pid, 'step' => 1, 'msg' => 'm1b'])['code'] === 'used', 'nur eine m1 je Code');
    app('ann', 'pair_put', ['pid' => $pid, 'step' => 2, 'msg' => 'm2', 'device' => $kApp['dev']]);
    web('ann', 'pair_put', ['pid' => $pid, 'step' => 3, 'msg' => 'm3']);
    $m4 = str_repeat('y', GCC_PAIR_M4_MAX);
    t(app('ann', 'pair_put', ['pid' => $pid, 'step' => 4, 'msg' => $m4, 'device' => $kApp['dev']])['ok'] === true, 'm4 bis 512 KB (auch auf MySQL ungekürzt)');
    t(web('ann', 'pair_get', ['pid' => $pid])['msgs']['4'] === $m4, 'Browser liest m4');
    web('ann', 'pair_put', ['pid' => $pid, 'step' => 5, 'msg' => 'm5']);
    $r = app('ann', 'pair_get', ['pid' => $pid, 'device' => $kApp['dev']]);
    t($r['state'] === 5 && $r['msgs']['5'] === 'm5' && (int)$q('SELECT COUNT(*) FROM gcc_pair') === 0, 'App liest m5, Zeile gelöscht');
    $p1 = bin2hex(random_bytes(16)); $p2 = bin2hex(random_bytes(16));
    app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => $p1]); app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => $p2]);
    t(web('ann', 'pair_get', ['pid' => $p1])['code'] === 'gone' && (int)$q('SELECT COUNT(*) FROM gcc_pair WHERE vrc_id = ?', [$V['ann']]) === 1, 'ein offener Code je Konto');
    $nc->prepare('UPDATE gcc_pair SET expires = ? WHERE pid = ?')->execute([time() - 1, $p2]);
    t(web('ann', 'pair_put', ['pid' => $p2, 'step' => 1, 'msg' => 'x'])['_code'] === 410, 'abgelaufen → 410');
    app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => $p1]);
    t(app('ann', 'pair_cancel', ['pid' => $p1])['ok'] === true && (int)$q('SELECT COUNT(*) FROM gcc_pair') === 0, 'pair_cancel');
    for ($i = 0; $i < 12; $i++) { $r = app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => bin2hex(random_bytes(16))]); if ($r['_code'] === 429) break; }
    t($r['_code'] === 429, 'höchstens 10 Kopplungen je Stunde');

    // ---------- verschlüsselte Räume/Alben über dieselbe Adresse ----------
    $r = web('ann', 'album_list');
    t($r['_code'] === 200 && !isset($r['error']), 'album_list über gchatapi.php ' . json_encode($r));
    t(web('ann', 'enc_members', ['room' => 999999])['_code'] === 400, 'enc_members: Regeln der Kanäle');
    t(web('ann', 'album_create', [], $pv)['_code'] >= 400, 'Alben: in „Ansicht als Rolle“ kein Anlegen');
    t(web('ann', 'room_list')['_code'] === 400, 'andere community.php-Aktionen nicht hier');

    // ---------- abgelaufene VRChat-Sitzung: vorhandenes Browser-Gerät zählt weiter ----------
    $kC2 = keys(); $i2 = $inst();
    web('cat', 'publish', ['inst' => $i2] + pubb($kC2));
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$U['cat']]);
    $nc->prepare('DELETE FROM nexus_devices WHERE gn_uid = ?')->execute([$U['cat']]);
    t(web('cat', 'fetch', ['device' => $kC2['dev'], 'inst' => $i2])['_code'] === 200, 'Webseiten-VRChat-Sitzung weg → Browser-Gerät arbeitet weiter');
    t(web('cat', 'album_list')['code'] === 'need_vrc', 'Räume/Alben dann erst nach neuer VRChat-Anmeldung');
    vrc_nexus_revoke_gn($U['cat'], $V['cat']);
    t(web('cat', 'state')['code'] === 'need_vrc' && (int)$q('SELECT COUNT(*) FROM chat_devices WHERE device_id = ?', [$kC2['dev']]) === 0, 'Trennen/Bann (revoke) entfernt das Browser-Gerät');

    // ---------- Aufräumen ----------
    $mk = function (string $kind, int $created, int $seen, int $shared) use ($nc, $V): string {
        $d = bin2hex(random_bytes(8));
        $nc->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen, kind, shared) VALUES (?, ?, 'x', 'x', 1, 'x', 'x', ?, ?, ?, ?)")->execute([$d, $V['bob'], $created, $seen, $kind, $shared]);
        return $d;
    };
    $now = time();
    $old = $mk('web', $now - 90 * 86400, $now - 61 * 86400, 0); $sh = $mk('web', $now - 90000, $now, 1); $keep = $mk('web', $now, $now, 1); $appOld = $mk('', $now - 90 * 86400, $now - 70 * 86400, 0);
    $nc->prepare('INSERT INTO chat_dev_gone (device_id, vrc_id, at) VALUES (?, ?, ?)')->execute(['00000000000000aa', $V['bob'], $now - 401 * 86400]);
    t(!in_array($sh, array_column(app('ann', 'devices', ['uid' => $V['bob']])['devices'], 'device'), true), 'abgelaufenes geteiltes Gerät wird sofort nicht mehr beliefert');
    ch_web_cleanup();
    $has = fn(string $d) => (int)$q('SELECT COUNT(*) FROM chat_devices WHERE device_id = ?', [$d]);
    t($has($old) === 0 && $has($sh) === 0 && $has($keep) === 1 && $has($appOld) === 1, 'Aufgabe: Browser nach 60 Tagen / geteilt nach 24 h weg, App unberührt');
    t((int)$q("SELECT COUNT(*) FROM chat_dev_gone WHERE device_id = '00000000000000aa'") === 0, 'alte Entfern-Vermerke weg');
    t((int)$q('SELECT COUNT(*) FROM chat_dev_gone WHERE device_id = ?', [$sh]) === 1, 'abgelaufenes geteiltes Gerät ist vermerkt');
    $kS = keys(); $iS = $inst();
    web('bob', 'publish', ['inst' => $iS, 'shared' => 1] + pubb($kS));
    $nc->prepare('UPDATE chat_devices SET created = ? WHERE device_id = ?')->execute([time() - 90000, $kS['dev']]);
    t(web('bob', 'publish', ['inst' => $iS, 'shared' => 1] + pubb($kS))['_code'] === 410 && web('bob', 'publish', ['inst' => $iS] + pubb($kS))['_code'] === 410, 'geteiltes Gerät nach 24 h: 410, kein Wiederanmelden');

    require_once $root . '/inc/core/tasks.php';
    t(str_contains(task_run('nexuschat'), 'Einträge entfernt'), 'Aufgabe „nexuschat“ läuft');

    // ---------- Konto löschen ----------
    $kD = keys(); $iD = $inst(); web('bob', 'publish', ['inst' => $iD] + pubb($kD));
    $d = bin2hex(random_bytes(8)); web('bob', 'backup_put', ['device' => $d, 'base' => 0, 'data' => $blk($d)]);
    app('bob', 'pair_open', ['device' => $kB['dev'], 'pid' => bin2hex(random_bytes(16))]);
    $count = fn() => (int)$q('SELECT COUNT(*) FROM gcc_backup WHERE vrc_id = ?', [$V['bob']]) + (int)$q('SELECT COUNT(*) FROM gcc_pair WHERE vrc_id = ?', [$V['bob']]) + (int)$q('SELECT COUNT(*) FROM chat_dev_gone WHERE vrc_id = ?', [$V['bob']]) + (int)$q('SELECT COUNT(*) FROM chat_devices WHERE vrc_id = ?', [$V['bob']]);
    t($count() > 3, 'vor dem Löschen vorhanden');
    konto_loeschen(user_load($U['bob']));
    t($count() === 0, 'Konto löschen: Sicherungen, Kopplungen, Vermerke und Geräte weg (' . $count() . ')');

    // ---------- Protokolle ohne Inhalte ----------
    $log = (string)@file_get_contents($tmp . '/tor.log');
    t(!preg_match('/Warning|Fatal|Deprecated|gchatapi:|nexuschat:/', $log), 'Server-Protokoll ohne Fehler ' . substr(implode("\n", preg_grep('/Warning|Fatal|Deprecated|gchatapi:|nexuschat:/', explode("\n", $log))), 0, 600));
} finally {
    foreach ($procs as $p) { proc_terminate($p); proc_close($p); }
    exec('rm -rf ' . escapeshellarg($tmp));
}
echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
