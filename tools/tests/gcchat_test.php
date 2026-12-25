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
define('SV_SUPERUSERS_FILE', $tmp . '/superuser');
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
t(count(array_intersect(['kind', 'inst', 'seq', 'shared', 'cert_by', 'cert_sig', 'cert_at', 'sent', 'opk_top', 'gone'], db_columns($nc, 'chat_devices'))) === 10, 'Migration: neue Spalten');
t(count(array_intersect(['chat_dev_gone', 'gcc_backup', 'gcc_pair'], db_tables($nc))) === 3, 'Migration: neue Tabellen');
$nc->exec('PRAGMA user_version = 28'); vrc_migrate($nc);
t((int)$nc->query('PRAGMA user_version')->fetchColumn() === 30 && in_array('size', db_columns($nc, 'gcc_backup'), true), 'Migration ist wiederholbar, Größen-Spalte da');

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
$hook = 'if (isset($_SERVER["HTTP_X_TEST_USER"])) { function gcc_tor_session(): array { $u = user_load((int)$_SERVER["HTTP_X_TEST_USER"]); if ($u && !empty($_SERVER["HTTP_X_TEST_PREVIEW"])) $u["preview"] = ["role" => 1]; return ["user" => $u, "csrf" => "tok-" . (int)$_SERVER["HTTP_X_TEST_USER"], "fresh" => (int)($_SERVER["HTTP_X_TEST_FRESH"] ?? 0)]; } } ';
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
/** viele Aufrufe in wenigen Sekunden: Minuten-Bremse (240 je Adresse/Konto) zwischendurch leeren – die eigenen Grenzen stehen in der Datenbank */
function calm(): void { static $n = 0; if (++$n % 100 === 0) array_map('unlink', glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: []); }
/** mehrere Browser-Anfragen gleichzeitig: [[Konto, Aktion, Felder], …] → Antworten in derselben Reihenfolge ('app:ann' = App) */
function multi(array $calls): array {
    global $PORT, $TOK;
    $mh = curl_multi_init(); $hs = []; $out = [];
    foreach ($calls as $i => [$k, $a, $b]) {
        $app = strncmp($k, 'app:', 4) === 0;
        $hs[$i] = $app ? curl_of((string)$PORT['tor'], 'nexuschat.php?a=' . $a, json_encode(['token' => $TOK[substr($k, 4)]] + $b), ['Content-Type: application/json'])
            : curl_of((string)$PORT['tor'], 'gchatapi.php?a=' . $a, json_encode((object)$b), webhead($k));
        curl_multi_add_handle($mh, $hs[$i]);
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.1); } while ($run > 0);
    foreach ($hs as $i => $h) { $out[$i] = dec((string)curl_multi_getcontent($h), (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE)); curl_multi_remove_handle($mh, $h); }
    return $out;
}
/** Kopfzeilen des Browsers für Konto $k (null = Wert weglassen) */
function webhead(string $k, array $o = []): array {
    global $U, $PORT;
    $h = ['Content-Type' => 'application/json', 'Origin' => 'http://127.0.0.1:' . $PORT['tor'], 'X-CSRF-Token' => 'tok-' . $U[$k], 'X-Test-User' => (string)$U[$k]];
    foreach ($o as $key => $v) if ($v === null) unset($h[$key]); else $h[$key] = $v;
    return array_map(fn($k2, $v) => "$k2: $v", array_keys($h), $h);
}
function web(string $k, string $a, array $body = [], array $head = [], string $server = 'tor'): array {
    global $PORT; calm();
    $ch = curl_of((string)$PORT[$server], 'gchatapi.php?a=' . $a, json_encode((object)$body), webhead($k, $head));
    $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return dec($r, $c);
}
function app(string $k, string $a, array $body = []): array {
    global $PORT, $TOK; calm();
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

    // ohne Einlass (B10) kommt niemand hinein, und nie auf der Hauptadresse – auch nicht durch eine falsche Einstellung
    t(gcc_session() === ['user' => null, 'csrf' => '', 'fresh' => 0], 'ohne gcc_tor_session(): keine Anmeldung');
    t(!preg_match('/current_user\(\)[^|,]*;|csrf_token\(/', (string)file_get_contents($root . '/inc/modules/gcchat.php')), 'Sitzung der Hauptseite wird nie benutzt');
    set_setting('site_url', 'https://www.beispiel.example/'); putenv('GN_GCHAT_HOST');
    $h = [gcc_host()]; foreach (['beispiel.example', 'WWW.beispiel.example', 'beispiel.example:8443', 'dm.beispiel.example', 'chat.beispiel.example'] as $x) { putenv('GN_GCHAT_HOST=' . $x); $h[] = gcc_host(); }
    set_setting('site_url', ''); putenv('GN_GCHAT_HOST'); $h[] = gcc_host();
    t($h === ['dm.beispiel.example', '', '', '', 'dm.beispiel.example', 'chat.beispiel.example', ''], 'Chat-Adresse: dm.<Domain>, nie die Hauptadresse, ohne Angabe keine');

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
    // App: nach 60 Paketen je Stunde und Zielperson geht es ohne Einmal-Schlüssel weiter (kein Fehler, nichts wird leergezogen); eigene Geräte zählen nie
    app('bob', 'publish', pubb($kB, 100, 1000)); $nc->prepare("DELETE FROM chat_wait_rate WHERE k LIKE 'gcc3600|%'")->execute();
    $with = $err = 0; for ($i = 0; $i < 75; $i++) { $r = app('cat', 'bundles', ['uid' => $V['bob']]); $err += isset($r['bundles'][0]['spk']) ? 0 : 1; $with += isset($r['bundles'][0]['opk']['id']) ? 1 : 0; }
    t($with === CH_BUNDLES_PER_HOUR && $err === 0 && (int)$q('SELECT COUNT(*) FROM chat_opks WHERE device_id = ?', [$kB['dev']]) === 40, "App: höchstens 60 Einmal-Schlüssel je Zielperson und Stunde, danach Pakete ohne ($with/$err)");
    t(isset(app('ann', 'bundles', ['uid' => $V['bob']])['bundles'][0]['opk']['id']), '… andere Personen unberührt');
    for ($i = $err = 0; $i < 70; $i++) $err += app('bob', 'bundles', ['uid' => $V['bob']])['_code'] === 200 ? 0 : 1;
    t($err === 0 && (int)$q("SELECT COUNT(*) FROM chat_wait_rate WHERE k LIKE 'gcc3600|%'") === 2, 'eigene Geräte: kein Zähler');
    app('bob', 'publish', pubb($kB, 100, 200)); app('bob', 'publish', pubb($kB, 100, 300)); $r = app('bob', 'publish', pubb($kB, 100, 400));
    t($r['opks'] === CH_OPK_MAX, 'gespeicherte Einmal-Schlüssel je Gerät begrenzt');
    $r = web('ann', 'bundles', ['uid' => $V['bob']]);
    t(is_int($r['bundles'][0]['opk']['id']) && is_int($r['bundles'][0]['spk']['id']), 'Browser: Paket mit Ganzzahl-IDs');
    for ($i = 0; $i < CH_BUNDLES_PER_HOUR + 2; $i++) { $r = web('ann', 'bundles', ['uid' => $V['bob'], 'skip' => [$kB['dev']]]); if ($r['_code'] === 429) break; }
    t($r['_code'] === 429 && $i === CH_BUNDLES_PER_HOUR - 1, 'Browser: höchstens 60 Paket-Abrufe je Stunde und Zielperson (' . $i . ')');
    t(($r['limit'] ?? '') === 'bundles' && ($r['code'] ?? '') === 'rate', 'Browser: die Paketgrenze ist als solche erkennbar (limit=bundles)');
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
    // „schreibt gerade“: nur flüchtige Einträge brauchen und verbrauchen keine seq; gemischt bleibt sie Pflicht
    app('bob', 'fetch', ['device' => $kB['dev']]);
    $eph = $msg($V['bob'], $kB['dev']) + ['eph' => 1];
    $seqOf = fn() => (int)$q('SELECT seq FROM chat_devices WHERE device_id = ?', [$kW['dev']]);
    $before = $seqOf(); $had = (int)$q('SELECT COUNT(*) FROM chat_inbox WHERE to_device = ?', [$kB['dev']]); $r = $send(['msgs' => [$eph]]);
    t(($r['ok'] ?? 0) === 1 && $seqOf() === $before && count(app('bob', 'fetch', ['device' => $kB['dev']])['eph'] ?? []) === 1 && (int)$q('SELECT COUNT(*) FROM chat_inbox WHERE to_device = ?', [$kB['dev']]) === $had, 'flüchtig: ohne seq, nur in chat_eph, nie im Briefkasten');
    t($send(['msgs' => [$eph, $msg($V['bob'], $kB['dev'])]])['code'] === 'seq', 'mit einem normalen Eintrag bleibt die seq Pflicht');

    // ---------- Antwort verloren: Wiederholung, nie verloren, nie doppelt, nie festhängen ----------
    $inbox = fn(string $d) => (int)$q('SELECT COUNT(*) FROM chat_inbox WHERE to_device = ?', [$d]);
    app('bob', 'ack', ['device' => $kB['dev'], 'ids' => array_column(app('bob', 'fetch', ['device' => $kB['dev']])['msgs'], 'id')]);
    $m1 = [$msg($V['bob'], $kB['dev']), $msg($V['ann'], $kApp['dev']), $msg($V['ann'], str_repeat('0', 16))];
    $a1 = $send(['seq' => 10, 'msgs' => $m1]); $a2 = $send(['seq' => 10, 'msgs' => $m1]);
    t($a1['ok'] === 2 && $a1['miss'] === [str_repeat('0', 16)] && $a2['miss'] === $a1['miss'] && !isset($a1['again']) && $a2['ok'] === 2 && $a2['again'] === true && $inbox($kB['dev']) === 1, 'gleiche Sendung noch einmal → wie beim ersten Mal ok, nur einmal zugestellt');
    t($send(['seq' => 10])['code'] === 'rueckgespult' && $send(['seq' => 9, 'msgs' => $m1])['code'] === 'rueckgespult' && $inbox($kB['dev']) === 1, 'andere Nachricht unter derselben oder älteren Nummer → rueckgespult');
    $mh = curl_multi_init(); $hs = []; $m2 = [$msg($V['bob'], $kB['dev'])];
    for ($i = 0; $i < 12; $i++) { $hs[$i] = curl_of((string)$PORT['tor'], 'gchatapi.php?a=send', json_encode(['device' => $kW['dev'], 'inst' => $iA, 'seq' => 11, 'msgs' => $m2]), webhead('ann')); curl_multi_add_handle($mh, $hs[$i]); }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.1); } while ($run > 0);
    $okN = $again = 0; foreach ($hs as $h) { $d = json_decode((string)curl_multi_getcontent($h), true); $okN += $d['ok'] ?? 0; $again += !empty($d['again']) ? 1 : 0; curl_multi_remove_handle($mh, $h); }
    t($okN === 12 && $again === 11 && $inbox($kB['dev']) === 2, "dieselbe Sendung 12× gleichzeitig: alle ok, einmal zugestellt ($okN/$again/" . $inbox($kB['dev']) . ')');
    // Zähler und Nachrichten hängen zusammen: Fehler beim Einfügen (nach dem Zähler) macht beides rückgängig
    if (db_is_mysql()) $nc->rawExec("CREATE TRIGGER gcc_t_boom BEFORE INSERT ON `" . $nc->prefix . "chat_inbox` FOR EACH ROW BEGIN IF NEW.body LIKE '%boom%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'boom'; END IF; END");
    else $nc->exec("CREATE TRIGGER gcc_t_boom BEFORE INSERT ON chat_inbox WHEN NEW.body LIKE '%boom%' BEGIN SELECT RAISE(ABORT, 'boom'); END");
    $r = $send(['seq' => 12, 'msgs' => [$m2[0], ['body' => 'boom'] + $m2[0]]]);
    if (db_is_mysql()) $nc->rawExec('DROP TRIGGER gcc_t_boom'); else $nc->exec('DROP TRIGGER gcc_t_boom');
    t($r['_code'] === 500 && !empty($r['retry']) && (int)$q('SELECT seq FROM chat_devices WHERE device_id = ?', [$kW['dev']]) === 11 && $inbox($kB['dev']) === 2, 'Abbruch mitten in der Sendung → weder Zähler noch halbe Zustellung');
    t($send(['seq' => 12])['ok'] === 1, '… danach geht dieselbe Nummer');

    // gleiche Sendung an mehrere Geräte zweimal gleichzeitig (Client gibt auf und wiederholt, während die erste noch läuft)
    $n0 = $inbox($kB['dev']); $n9 = $inbox($kApp['dev']); $bad = 0;
    for ($i = 0; $i < 15; $i++) {
        $mm = [$msg($V['bob'], $kB['dev']), $msg($V['ann'], $kApp['dev']), $msg($V['bob'], $kB['dev'])];
        $rs = multi(array_fill(0, 2, ['ann', 'send', ['device' => $kW['dev'], 'inst' => $iA, 'seq' => 14 + $i * 2, 'msgs' => $mm]]));
        if (array_column($rs, 'ok') !== [3, 3] || count(array_filter($rs, fn($r) => !empty($r['again']))) !== 1) $bad++;
    }
    t($bad === 0 && $inbox($kB['dev']) === $n0 + 30 && $inbox($kApp['dev']) === $n9 + 15, '15× dieselbe Sendung an drei Geräte doppelt gleichzeitig: beide ok, jedes Gerät genau einmal');
    $r = $send(['seq' => 42, 'msgs' => [$mm[0]]]); t($r['code'] === 'rueckgespult' && $send(['seq' => 42, 'msgs' => array_reverse($mm)])['code'] === 'rueckgespult', 'gleiche Nummer mit nur einem Teil oder anderer Reihenfolge = anderer Inhalt');
    // Lücken, dieselbe Nachricht unter neuer Nummer, alter Stand
    $n0 = $inbox($kB['dev']); $m3 = [$msg($V['bob'], $kB['dev'])];
    $x = [$send(['seq' => 50, 'msgs' => $m3]), $send(['seq' => 51, 'msgs' => $m3]), $send(['seq' => 500, 'msgs' => $m3])];
    t(array_column($x, 'ok') === [1, 1, 1] && $inbox($kB['dev']) === $n0 + 1 && (int)$q('SELECT seq FROM chat_devices WHERE device_id = ?', [$kW['dev']]) === 500, 'derselbe Body unter neuer Nummer und mit Lücke: angenommen, einmal zugestellt');
    t($send(['seq' => 600])['ok'] === 1 && ($r = $send(['seq' => 601, 'msgs' => $m3]))['ok'] === 1 && !isset($r['again']) && $inbox($kB['dev']) === $n0 + 3, 'älterer Body noch einmal: wird angenommen (der Empfänger verwirft Doppelte)');
    $rs = multi(array_map(fn($i) => ['ann', 'send', ['device' => $kW['dev'], 'inst' => $iA, 'seq' => 700 + $i, 'msgs' => $m3]], range(0, 9)));
    t(!array_diff(array_column($rs, '_code'), [200, 409]) && in_array(200, array_column($rs, '_code'), true), 'zehn Versuche gleichzeitig: nur 200 oder 409');
    $r = $send(['seq' => 58]); $n1 = $inbox($kB['dev']);
    t($r['code'] === 'rueckgespult' && $r['seq'] === 709 && $send(['seq' => 59])['code'] === 'rueckgespult' && $inbox($kB['dev']) === $n1, 'alter Stand: 409 nennt den verbrauchten Zähler, nichts zugestellt, auch nicht beim nächsten Versuch');
    t($send(['seq' => $r['seq'] + 1])['ok'] === 1 && isset(web('ann', 'fetch', ['device' => $kW['dev'], 'inst' => $iA])['msgs']) && $inbox($kB['dev']) === $n1 + 1, '… danach geht es ohne neues Anmelden weiter');
    $long = fn(int $n) => ['body' => str_repeat('x', $n)] + $m3[0];
    t($send(['seq' => 720, 'msgs' => [$long(30000)]])['ok'] === 1, 'Body mit 30 000 Zeichen geht');
    $r = $send(['seq' => 721, 'msgs' => [$m3[0], $long(30001)]]);
    t($r['_code'] === 400 && $r['code'] === 'long' && empty($r['retry']) && (int)$q('SELECT seq FROM chat_devices WHERE device_id = ?', [$kW['dev']]) === 720 && $inbox($kB['dev']) === $n1 + 2, 'ein Zeichen mehr → „long“, nichts zugestellt, Zähler unverändert');
    app('bob', 'ack', ['device' => $kB['dev'], 'ids' => array_column(app('bob', 'fetch', ['device' => $kB['dev']])['msgs'], 'id')]);
    // Zufallslauf wie der Client: (gchat-core.js flushOnce): Antwort verloren → gleiche Nummer, gleicher Body; eindeutiger Fehler → neue Nummer, dazwischen alter Stand und Wiederherstellen → jede Nachricht kommt an
    mt_srand(7); $sq = 720; $want = $have = []; $lost = $rew = $res = $steps = 0; $opk = 10000;
    for ($i = 0; $i < 60; $i++) {
        if ($i % 20 === 13) { $sq = max(0, $sq - 30); $rew++; }                                                                    // alter Stand eingespielt
        if ($i % 25 === 17) { $iA = $inst(); $sq = 0; $res++; $bd = ['inst' => $iA, 'reset' => 1] + pubb($kW, 3, $opk += 10); web('ann', 'publish', $bd); if (web('ann', 'publish', $bd)['seq'] !== 0) break; }   // Antwort auf den ersten Versuch verloren
        $body = 'n' . $i; $want[] = $i;
        $sq++;
        for ($try = 0; $try < 12; $try++) {
            $steps++; $r = $send(['seq' => $sq, 'inst' => $iA, 'msgs' => [['body' => $body . '.' . str_repeat('z', 5)] + $m3[0]]]);
            if (($r['code'] ?? '') === 'rueckgespult') { $sq = max($sq, $r['seq']) + 1; $body .= '+'; continue; }                        // neu verschlüsselt
            if (mt_rand(1, 100) <= 40) { $lost++; continue; }                                                                       // Antwort verloren
            break;
        }
    }
    $st = $nc->prepare('SELECT body FROM chat_inbox WHERE to_device = ? ORDER BY id'); $st->execute([$kB['dev']]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $b) $have[] = $b;
    $nums = array_map(fn($b) => (int)substr($b, 1), $have);
    t(array_values(array_unique($nums)) === $want && count($have) === count(array_unique($have)), "Zufallslauf: 60 Nachrichten, $steps Versuche, $lost Antworten verloren, {$rew}× alter Stand, {$res}× wiederhergestellt – alle da, in Reihenfolge, keine doppelt (" . count($have) . ')');
    app('bob', 'ack', ['device' => $kB['dev'], 'ids' => array_column(app('bob', 'fetch', ['device' => $kB['dev']])['msgs'], 'id')]);

    // ---------- Wiederherstellen ----------
    $iA2 = $inst();
    $r = web('ann', 'publish', ['inst' => $iA2, 'reset' => 1] + pubb($kW, 3, 5000));
    t(($r['reset'] ?? false) === true && $r['opks'] === 3 && (int)$q('SELECT seq FROM chat_devices WHERE device_id = ?', [$kW['dev']]) === 0, 'Wiederherstellen: neue Instanz, alte Einmal-Schlüssel weg, Zähler neu');
    t(web('ann', 'fetch', ['device' => $kW['dev'], 'inst' => $iA])['code'] === 'anderswo' && web('ann', 'publish', ['inst' => $iA] + pubb($kW))['code'] === 'anderswo', 'alter Browser → anderswo');
    $iA = $iA2;
    // Wiederherstellen noch einmal (Antwort verloren): nichts wird zurückgesetzt, ein schon vergebener Einmal-Schlüssel kommt nicht wieder
    $body = ['inst' => $iA, 'reset' => 1] + pubb($kW, 3, 6000);
    $r = web('ann', 'publish', $body);
    t($r['reset'] === true && $r['opks'] === 6 && $r['seq'] === 0, 'gleiche Instanz + reset = Wiederholung: Einmal-Schlüssel bleiben');
    t($send(['seq' => 1, 'inst' => $iA])['ok'] === 1, 'neuer Zähler ab 1');
    $got = []; for ($i = 0; $i < 6; $i++) $got[] = app('bob', 'bundles', ['uid' => $V['ann'], 'skip' => [$kApp['dev']]])['bundles'];
    $got = array_map(fn($b) => array_column($b, null, 'device')[$kW['dev']]['opk']['id'], $got);
    $r = web('ann', 'publish', $body);
    t($got === [5000, 5001, 5002, 6000, 6001, 6002] && $r['opks'] === 0 && $r['seq'] === 1, 'Wiederholung bringt vergebene Einmal-Schlüssel nicht zurück, Zähler bleibt (' . implode(',', $got) . '/' . $r['opks'] . ')');
    t(web('ann', 'publish', ['inst' => $iA] + pubb($kW, 2, 6001))['opks'] === 0 && web('ann', 'publish', ['inst' => $iA] + pubb($kW, 3, 6002))['opks'] === 2, 'nur höhere Nummern zählen');
    foreach ([['opks' => [['id' => 0, 'pub' => base64_encode(random_bytes(32))]]], ['opks' => [['id' => '7', 'pub' => base64_encode(random_bytes(32))]]]] as $bad) t(web('ann', 'publish', $bad + ['inst' => $iA] + pubb($kW))['code'] === 'opks', 'Einmal-Schlüssel-Nummer muss eine Ganzzahl > 0 sein');
    // kopierter Stand: beide Browser haben dieselbe Instanz; der eine stellt wieder her, der andere ist damit raus
    $iK = $inst(); $kK = keys(); web('cat', 'publish', ['inst' => $iK] + pubb($kK));
    $sK = fn(array $x) => web('cat', 'send', $x + ['device' => $kK['dev'], 'msgs' => [$msg($V['bob'], $kB['dev'])]]);
    t($sK(['inst' => $iK, 'seq' => 1])['ok'] === 1 && $sK(['inst' => $iK, 'seq' => 1])['code'] === 'rueckgespult', 'Kopie sendet unter derselben Nummer → rueckgespult');
    $iK2 = $inst(); web('cat', 'publish', ['inst' => $iK2, 'reset' => 1] + pubb($kK, 2, 900));
    t($sK(['inst' => $iK2, 'seq' => 1])['ok'] === 1 && $sK(['inst' => $iK, 'seq' => 2])['code'] === 'anderswo' && $sK(['inst' => $iK, 'seq' => 99])['code'] === 'anderswo', 'nach dem Neuaufbau geht es weiter, die Kopie nie wieder');
    web('cat', 'remove', ['device' => $kK['dev']]);
    // ausgelaufen/widerrufen (kein Vermerk): klarer Code zum neu Anmelden
    $kU = keys();
    t(web('ann', 'fetch', ['device' => $kU['dev'], 'inst' => $iA])['code'] === 'unreg', 'unbekanntes eigenes Gerät → unreg');

    // ---------- „Ansicht als Rolle“ ----------
    $pv = ['X-Test-Preview' => '1'];
    t(web('ann', 'state', [], $pv)['preview'] === true && isset(web('ann', 'devices', ['uid' => $V['bob']], $pv)['devices']) && web('ann', 'blocks', [], $pv)['_code'] === 200, 'Vorschau: Stände lesen');
    $before = (int)$q('SELECT COUNT(*) FROM chat_opks');
    foreach (['publish', 'bundles', 'send', 'fetch', 'ack', 'remove', 'blob_put', 'blob_get', 'blob_del', 'block', 'pair_put', 'pair_get', 'backup_put', 'backup_get', 'backup_del', 'report'] as $a) {
        $r = web('ann', $a, ['device' => $kW['dev'], 'inst' => $iA, 'uid' => $V['bob'], 'seq' => 99], $pv);
        t($r['_code'] === 403 && $r['code'] === 'preview', "Vorschau: $a → abgelehnt");
    }
    t((int)$q('SELECT COUNT(*) FROM chat_opks') === $before, 'Vorschau verbraucht nichts');
    t(web('ann', 'turn')['_code'] === 400 && web('ann', 'wait_put')['_code'] === 400 && web('ann', 'pair_open')['_code'] === 400, 'App-Aktionen gibt es im Browser nicht');

    // ---------- Melden aus dem Einzelchat (ausgewählte Nachrichten, unverschlüsselt ans Team) ----------
    $m1 = ['at' => 1700000000000, 'from' => 'them', 'text' => "Zeile eins\u{202E}\nZeile zwei"];
    $rep = ['uid' => $V['bob'], 'reason' => 'harass', 'note' => 'bitte ansehen', 'msgs' => [$m1, ['at' => 1700000001000, 'from' => 'me', 'text' => 'meine Antwort']]];
    $rows = function () use ($nc): array { return $nc->query("SELECT * FROM comm_team_reports WHERE kind = 'dm' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC); };
    t(web('ann', 'report', $rep, ['X-CSRF-Token' => null])['code'] === 'csrf' && web('ann', 'report', $rep, ['Origin' => 'https://boese.example'])['code'] === 'csrf' && web('ann', 'report', $rep, ['X-Test-User' => null])['_code'] === 401, 'Melden: nur angemeldet, mit CSRF und eigener Herkunft');
    $bad = [['uid' => $V['ann']] + $rep, ['uid' => 'system'] + $rep, ['uid' => 'usr_99999999-1111-2222-3333-444444444444'] + $rep, ['reason' => 'quatsch'] + $rep, ['reason' => ['minor']] + $rep,
        ['note' => str_repeat('x', 301)] + $rep, ['msgs' => []] + $rep, ['msgs' => array_fill(0, 21, $m1)] + $rep, ['msgs' => [['text' => str_repeat('ä', 4001)] + $m1]] + $rep,
        ['msgs' => [['from' => 'andere'] + $m1]] + $rep, ['msgs' => [['text' => ['x']] + $m1]] + $rep, ['msgs' => [['at' => 'jetzt'] + $m1]] + $rep, ['msgs' => [['text' => " \u{200E} "] + $m1]] + $rep,
        ['msgs' => [['from' => 'me'] + $m1]] + $rep, ['msgs' => ['a' => $m1]] + $rep];
    $codes = array_map(fn($b) => web('ann', 'report', $b)['_code'], $bad);
    t(!array_filter($codes, fn($c) => $c !== 400 && $c !== 404) && $codes[2] === 404, 'Melden: nur gegen eine echte andere Kennung, mit Grund, 1–20 Nachrichten, Längengrenzen ' . json_encode($codes));
    $r = web('ann', 'report', ['reporter' => $V['cat'], 'author' => $V['cat']] + $rep);
    $x = $rows(); $c = json_decode((string)($x[0]['content'] ?? ''), true);
    t($r['_code'] === 200 && $r === ['ok' => true, '_code' => 200] && count($x) === 1 && $x[0]['reporter'] === $V['ann'] && $x[0]['author'] === $V['bob'] && (int)$x[0]['verified'] === 0 && (int)$x[0]['urgent'] === 0 && $x[0]['status'] === 'open'
        && $x[0]['reason'] === 'Belästigung oder Drohung – bitte ansehen' && $c === [['at' => 1700000000000, 'from' => 'them', 'text' => "Zeile eins\nZeile zwei"], ['at' => 1700000001000, 'from' => 'me', 'text' => 'meine Antwort']],
        'Melden: meldende Person ist die Sitzung, „nicht bestätigt“, nicht dringend, Text ohne Richtungszeichen ' . json_encode($r));
    web('ann', 'report', $rep);
    t(count($rows()) === 1, 'dieselbe Meldung noch einmal (Antwort verloren): nur eine');
    $nc->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute([$V['ann'], $V['bob'], time()]);
    t(web('ann', 'report', ['reason' => 'minor', 'note' => ''] + $rep)['_code'] === 200 && (int)$rows()[1]['urgent'] === 1, 'Melden trotz Blockierung; Verdacht auf Minderjährige ist dringend');
    $nc->prepare('DELETE FROM chat_blocks WHERE owner = ? AND blocked = ?')->execute([$V['ann'], $V['bob']]);
    $send = fn(string $reason, string $note) => web('ann', 'report', ['reason' => $reason, 'note' => $note] + $rep)['_code'];
    $codes = []; for ($i = 0; $i < 5; $i++) $codes[] = $send('other', 'Nummer ' . $i);
    t($codes === [200, 200, 200, 200, 429] && count($rows()) === 6, 'allgemein höchstens 5 in 24 Stunden, der Verdacht auf Minderjährige zählt nicht mit ' . json_encode($codes));
    $codes = []; for ($i = 0; $i < 10; $i++) $codes[] = $send('minor', 'Verdacht ' . $i);
    t($codes === array_merge(array_fill(0, 9, 200), [429]) && count($rows()) === 15, 'Verdacht auf Minderjährige geht auch bei voller Grenze; eigene Grenze 10 in 24 Stunden ' . json_encode($codes));
    t($send('other', 'Kind') === 429 && $rows()[1]['code'] === 'minor' && $rows()[0]['code'] === 'harass', 'gewählter Grund als eigenes Feld; „Kind“ im freien Text zählt zur allgemeinen Grenze');
    $ex = gcc_export($U['ann'])['reports'] ?? [];
    t(count($ex) === 15 && $ex[0]['messages'][1]['text'] === 'meine Antwort' && !str_contains((string)json_encode($ex), $V['bob']) && !isset(gcc_export($U['bob'])['reports'][0]), 'Datenexport: eigene Meldungen; die gemeldete Person erfährt nichts');
    // Bilder und Sprachnachrichten: fester Platzhalter und der geschriebene Text dazu; nie Bild, Aufnahme oder Schlüssel
    $md = er_dm_messages([['at' => 1700000000000, 'from' => 'them', 'kind' => 'img', 'text' => "schau mal\u{202E}", 'img' => ['k' => 'GEHEIM']], ['at' => 1700000000001, 'from' => 'them', 'kind' => 'voice', 'text' => '', 'voice' => ['k' => 'GEHEIM'], 'group' => true]]);
    t($md === [['at' => 1700000000000, 'from' => 'them', 'text' => ER_DM_MEDIA['img'] . "\n" . ER_DM_CAPTION . 'schau mal', 'kind' => 'img'], ['at' => 1700000000001, 'from' => 'them', 'text' => ER_DM_MEDIA['voice'], 'kind' => 'voice', 'group' => true]] && !str_contains((string)json_encode($md), 'GEHEIM'), 'Melden: Medien als Platzhalter mit Bildbeschreibung/Text, mit „in Gruppe“');
    $long = 0; try { er_dm_messages([['at' => 1, 'from' => 'them', 'kind' => 'img', 'text' => str_repeat('a', ER_DM_TEXT + 1)]]); } catch (CcError $e) { $long = 1; }
    t($long === 1, 'Melden: zu lange Bildbeschreibung abgelehnt');
    $badKind = 0; foreach (['video', ['img'], 1] as $k) { try { er_dm_messages([['at' => 1, 'from' => 'them', 'kind' => $k, 'text' => 'x']]); } catch (CcError $e) { $badKind++; } }
    t($badKind === 3, 'Melden: unbekannte Art abgelehnt');
    $seen = json_encode([web('bob', 'state'), web('bob', 'blocks'), web('bob', 'devices', ['uid' => $V['ann']])]);
    t(!str_contains((string)$seen, 'Zeile') && !str_contains((string)$seen, 'Belästigung'), 'die gemeldete Person sieht davon nichts');
    $log = $tmp . '/tor.log';
    t(!str_contains((string)@file_get_contents($log), 'meine Antwort'), 'kein Inhalt im Server-Protokoll');

    // ---------- Not-Aus, Bilder, Blockieren ----------
    $id = web('ann', 'blob_put', ['data' => base64_encode(random_bytes(100)), 'allow' => [$V['bob']]])['id'] ?? '';
    $ch = curl_of((string)$PORT['tor'], 'gchatapi.php?a=blob_get', json_encode(['id' => $id]), webhead('ann')); $bin = (string)curl_exec($ch); curl_close($ch);
    t(strlen($id) === 32 && strlen($bin) === 100, 'Bild hoch und zurück (Binärantwort)');
    ch_over(ch_db(), 'blob_web', $V['ann'], GCC_BLOB_PER_HOUR, 3600, GCC_BLOB_PER_HOUR - 1);   // eine Datei lief oben schon
    $r = web('ann', 'blob_put', ['data' => base64_encode(random_bytes(100)), 'allow' => [$V['bob']]]);
    t($r['_code'] === 429 && $r['code'] === 'rate', 'Browser: höchstens ' . GCC_BLOB_PER_HOUR . ' Anhänge je Stunde und Konto');
    set_setting('discord_nsfw_off', '1');
    $r = web('ann', 'album_get', ['album' => 1, 'photo' => 1]); t($r['_code'] === 503 && $r['code'] === 'panic', 'Not-Aus: Album-Bilder wie blob_get gesperrt');
    t(web('ann', 'backup_list')['_code'] === 200 && (web('ann', 'album_photos', ['album' => 999999])['code'] ?? '') !== 'panic', 'Not-Aus: Sicherung und übriges bleiben offen');
    t(web('ann', 'blob_get', ['id' => $id])['code'] === 'panic' && web('ann', 'blob_put', ['data' => ''])['code'] === 'panic' && web('ann', 'state')['panic'] === true, 'Not-Aus: Bilder gesperrt, state meldet es');
    t(web('ann', 'fetch', ['device' => $kW['dev'], 'inst' => $iA])['_code'] === 200, 'Not-Aus: Text-Chat bleibt');
    set_setting('discord_nsfw_off', '0');
    t(web('ann', 'blob_del', ['id' => $id])['ok'] === true, 'eigenes Bild löschen');
    $nc->prepare('INSERT INTO comm_follows (vrc_id, target, created) VALUES (?, ?, ?)')->execute([$V['cat'], $V['ann'], time()]);
    web('ann', 'block', ['uid' => $V['cat'], 'on' => true]);
    t((int)$q('SELECT COUNT(*) FROM comm_follows WHERE target = ?', [$V['ann']]) === 0, 'Blockieren beendet Folgen wie in GhostCommunity');
    t((web('ann', 'blocks')['items'][0]['uid'] ?? '') === $V['cat'], 'blockieren');
    web('ann', 'block', ['uid' => $V['cat'], 'on' => false]);

    // ---------- Entfernen: nie von selbst zurück ----------
    $kX = keys(); app('bob', 'publish', pubb($kX));
    app('bob', 'remove', ['device' => $kX['dev']]);
    $r = app('bob', 'fetch', ['device' => $kX['dev']]);
    t($r['_code'] === 400 && $r === ['error' => 'Gerät nicht registriert.', '_code' => 400] && (int)$q('SELECT COUNT(*) FROM chat_dev_gone WHERE device_id = ?', [$kX['dev']]) === 0, 'App ohne „gone“: entfernt wie bisher (400, kein Vermerk)');
    t(app('bob', 'publish', pubb($kX))['device'] === $kX['dev'], '… und meldet sich wie bisher wieder an');
    app('bob', 'publish', ['gone' => 1] + pubb($kX));
    app('bob', 'remove', ['device' => $kX['dev']]);
    foreach (['publish' => ['gone' => 1] + pubb($kX), 'fetch' => ['device' => $kX['dev']], 'send' => ['device' => $kX['dev'], 'msgs' => [$msg($V['ann'], $kApp['dev'])]]] as $a => $b) {
        $r = app('bob', $a, $b);
        t($r['_code'] === 410 && $r['code'] === 'removed', "App mit „gone“: $a nach dem Entfernen → 410 removed");
    }
    t(app('bob', 'publish', pubb($kX))['device'] === $kX['dev'] && (int)$q('SELECT COUNT(*) FROM chat_dev_gone WHERE device_id = ?', [$kX['dev']]) === 0, 'ältere App-Version auf demselben Gerät: kein totes Gerät');
    // App-Gerät aus dem Browser entfernen: nur kurz nach einer echten Anmeldung (RootAdmin: gcc_who setzt fresh immer)
    $kY = keys(); app('ann', 'remove', ['device' => array_values(array_filter(web('ann', 'state')['devices'], fn($d) => $d['kind'] === '' && $d['device'] !== $kApp['dev']))[0]['device']]);
    app('ann', 'publish', ['gone' => 1] + pubb($kY));
    foreach (['ohne' => [], 'alte' => ['X-Test-Fresh' => (string)(time() - GCC_FRESH - 5)], 'in der Zukunft liegende' => ['X-Test-Fresh' => (string)(time() + 3600)]] as $why => $h) {
        $r = web('ann', 'remove', ['device' => $kY['dev']], $h);
        t($r['_code'] === 403 && $r['code'] === 'confirm' && (int)$q('SELECT COUNT(*) FROM chat_devices WHERE device_id = ?', [$kY['dev']]) === 1, "App-Gerät aus dem Browser: $why Bestätigung → abgelehnt");
    }
    $r = web('ann', 'remove', ['device' => $kY['dev']], ['X-Test-Fresh' => (string)(time() - 30)]);
    t($r['ok'] === true && $r['gone'] === true && app('ann', 'publish', ['gone' => 1] + pubb($kY))['_code'] === 410, 'frisch angemeldet: entfernt, bleibt weg');
    app('ann', 'publish', pubb($kY = keys()));
    t(web('ann', 'remove', ['device' => $kY['dev']], ['X-Test-Fresh' => (string)time()])['gone'] === false, 'ältere App: Antwort sagt, dass sie wiederkommen kann');
    $me = user_load($U['ann']); $f0 = gcc_who($me)['_web']['fresh'];
    file_put_contents(SV_SUPERUSERS_FILE, $me['username'] . "\n"); $f1 = gcc_who($me)['_web']['fresh']; $f2 = gcc_who(['preview' => ['role' => 1]] + $me, time() - 9999)['_web']['fresh']; unlink(SV_SUPERUSERS_FILE);
    t([$f0, $f1, $f2] === [false, true, false], 'RootAdmin braucht keine zusätzliche Bestätigung, „Ansicht als Rolle“ zählt nicht');
    t(web('bob', 'remove', ['device' => $kApp['dev']], ['X-Test-Fresh' => (string)time()])['code'] === 'missing', 'fremdes Gerät entfernen → nie');
    web('ann', 'remove', ['device' => $kW['dev']]);
    $r = web('ann', 'fetch', ['device' => $kW['dev'], 'inst' => $iA]);
    t($r['_code'] === 410 && $r['code'] === 'removed' && web('ann', 'publish', ['inst' => $iA, 'reset' => 1] + pubb($kW))['_code'] === 410, 'entfernter Browser → 410, auch mit reset');
    t(app('ann', 'publish', pubb($kW))['_code'] === 410 && web('ann', 'publish', ['inst' => $iA] + pubb($kW))['_code'] === 410, 'eine App hebt den Vermerk eines Browsers nicht auf');
    for ($i = 0, $hit = false; $i < CH_REMOVE_PER_HOUR && !$hit; $i++) { $k = keys(); app('bob', 'publish', pubb($k)); $hit = (app('bob', 'remove', ['device' => $k['dev']])['_code'] === 429); }
    t($hit, 'höchstens 20 Entfernungen je Stunde');

    // ---------- viele Personen auf einmal ----------
    $usrX = 'usr_eeeeeeee-1111-2222-3333-444444444444'; $gnX = 'gn_abcdefghijkl';
    $m = web('ann', 'devices_many', ['uids' => [$V['bob'], strtoupper($V['bob']), $V['ann'], $V['cat'], $usrX, $gnX]]);
    $one = fn(string $k, string $u) => web($k, 'devices', ['uid' => $u])['devices'] ?? [];
    t($m['_code'] === 200 && count($m['items']) === 5 && $m['items'][$V['bob']] === $one('ann', $V['bob']) && $m['items'][$V['ann']] === $one('ann', $V['ann']) && $m['items'][$V['bob']] !== [],
        'devices_many: je Person genau wie devices ' . $m['_code']);
    t($m['items'][$usrX] === [] && $m['items'][$gnX] === [] && $m['items'][$V['cat']] === $one('ann', $V['cat']), 'devices_many: unbekannt / ohne Gerät / GhostID ohne VRChat → leer');
    t(isset($m['items'][$V['ann']][0]['last_seen']) && !isset($m['items'][$V['bob']][0]['last_seen']), 'devices_many: „zuletzt aktiv“ nur für die eigenen');
    t(app('ann', 'devices_many', ['uids' => [$V['bob']]])['items'][$V['bob']] === app('ann', 'devices', ['uid' => $V['bob']])['devices'], 'devices_many geht auch für die App');
    // ---------- Anzeigenamen (nur Browser-Chat) ----------
    $nc->prepare('UPDATE nexus_accounts SET display_name = ? WHERE vrc_id = ?')->execute(["Bo\u{202E}b\u{200B}\tder  Bär " . str_repeat('x', 60), $V['bob']]);
    $name = ch_name_clean("Bo\u{202E}b\u{200B}\tder  Bär " . str_repeat('x', 60));
    t($name === 'Bob der Bär ' . str_repeat('x', 28) && mb_strlen($name) === 40, 'Name: ohne Richtungs- und unsichtbare Zeichen, eine Zeile, höchstens 40');
    $d = web('ann', 'devices', ['uid' => $V['bob']]); $mm = web('ann', 'devices_many', ['uids' => [$V['bob'], $V['ann'], $V['cat']]]);
    t(($d['name'] ?? '') === $name && $mm['names'] === [$V['bob'] => $name], 'Name kommt mit devices und devices_many – nur bei Personen mit Chat-Gerät, nicht für mich selbst');
    t(!isset(web('ann', 'devices', ['uid' => $V['cat']])['name']) && !isset(web('ann', 'devices', ['uid' => $V['ann']])['name']), 'ohne Gerät bzw. eigene Abfrage: kein Name');
    $ad = app('ann', 'devices', ['uid' => $V['bob']]); $am = app('ann', 'devices_many', ['uids' => [$V['bob']]]);
    t(!isset($ad['name']) && !isset($am['names']), 'die App bekommt kein neues Feld');
    t(web('ann', 'state')['name'] === ch_name_clean((string)(nx_account($V['ann'])['display_name'] ?? '')) && web('ann', 'state')['name'] !== '', 'state: eigener Name');
    $nc->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute([$V['bob'], $V['ann'], time()]);
    t((web('ann', 'devices', ['uid' => $V['bob']])['name'] ?? '') === $name && web('ann', 'devices_many', ['uids' => [$V['bob']]])['names'] === [$V['bob'] => $name], 'auch wer mich blockiert hat: Name wie sonst (ein fehlender Name verriete die Blockierung)');
    $nc->prepare('DELETE FROM chat_blocks WHERE owner = ? AND blocked = ?')->execute([$V['bob'], $V['ann']]);
    $many = fn(int $n) => array_map(fn($i) => sprintf('usr_%08d-1111-2222-3333-444444444444', $i), range(1, $n));
    t(count(web('ann', 'devices_many', ['uids' => $many(50)])['items']) === 50, 'devices_many: 50 Personen');
    foreach (['51 Personen' => $many(51), 'keine' => [], 'ungültige Kennung' => [$V['bob'], 'x'], 'keine Liste' => 'x'] as $why => $bad)
        t(web('ann', 'devices_many', ['uids' => $bad])['_code'] === 400, "devices_many: $why → 400");
    t(web('nob', 'devices_many', ['uids' => [$V['bob']]])['_code'] === 403 && web('gnn', 'devices_many', ['uids' => [$V['bob']]])['code'] === 'need_vrc', 'devices_many: gleiche Zugangsprüfungen');

    // ---------- Bremse: Personen zählen, nicht Anfragen (Web und App gemeinsam) ----------
    $reset = fn() => $nc->exec("DELETE FROM chat_wait_rate WHERE k LIKE 'gcc60|%'");
    $fill = function () use ($nc, $reset, $many) { $reset(); for ($i = 0; $i < 29; $i++) web('ann', 'devices_many', ['uids' => $many(50)]); };   // 1450 Personen
    while ((int)date('s') > 35) sleep(1);   // alles in EINER Minute
    $fill();
    t(web('ann', 'devices_many', ['uids' => $many(40)])['_code'] === 200, 'Bremse: 1490 Personen je Minute gehen');
    $r = web('ann', 'devices_many', ['uids' => $many(11)]);
    t($r['_code'] === 429 && $r['code'] === 'rate' && !isset($r['items']), 'Bremse: was nicht ganz passt → 429, nichts teilweise');
    t(web('ann', 'devices_many', ['uids' => $many(9)])['_code'] === 200, 'Bremse: der abgelehnte Aufruf zählte nicht');
    t(web('ann', 'devices', ['uid' => $V['bob']])['_code'] === 200 && web('ann', 'devices', ['uid' => $V['bob']])['_code'] === 429, 'Bremse: devices zählt als eine Person (1500 ist die Grenze)');
    $r = app('ann', 'devices', ['uid' => $V['bob']]); t($r['_code'] === 429 && app('ann', 'devices_many', ['uids' => [$V['bob']]])['_code'] === 429, 'Bremse: App und Web zählen gemeinsam');
    t(web('bob', 'devices', ['uid' => $V['ann']])['_code'] === 200, 'Bremse: je Konto');
    $reset();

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
    $dBig = bin2hex(random_bytes(8)); $big = $blk($dBig, 17, GCC_BACKUP_MAX - 41);   // Kopf 41 Byte → genau 2 MB
    t(GCC_BACKUP_MAX === 2097152 && web('bob', 'backup_put', ['device' => $dBig, 'base' => 0, 'data' => $big])['ver'] === 1 && web('bob', 'backup_get', ['device' => $dBig])['data'] === $big, 'Sicherung mit genau 2 MB geht und kommt vollständig zurück');
    $st = web('bob', 'state'); $lb = array_column(web('bob', 'backup_list')['items'], null, 'device');
    t(!str_contains(json_encode([$st, $lb]), substr($big, 100, 60)) && abs($lb[$dBig]['size'] - GCC_BACKUP_MAX) <= 3 && $st['limits']['backup_bytes'] === GCC_BACKUP_MAX, 'state und backup_list: nur Größe, nie der Block');
    if (db_is_mysql()) t((string)$q("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '%gcc_backup' AND COLUMN_NAME = 'data'") === 'mediumtext', 'MySQL: Spalte fasst 2 MB (mediumtext)');
    web('bob', 'backup_del', ['device' => $dBig]);
    $dOld = bin2hex(random_bytes(8)); $old = $blk($dOld);
    web('bob', 'backup_put', ['device' => $dOld, 'base' => 0, 'data' => $old]);
    $nc->prepare('UPDATE gcc_backup SET size = 0 WHERE device_id = ?')->execute([$dOld]);   // Altbestand vor Migration 30
    t(web('bob', 'backup_list')['items'][0]['size'] === strlen(base64_decode($old)) && (int)$q('SELECT size FROM gcc_backup WHERE device_id = ?', [$dOld]) === strlen(base64_decode($old)), 'Größe: exakt, Altbestand beim ersten Gebrauch nachgetragen');
    t(!str_contains((string)file_get_contents($root . '/inc/modules/gcchat.php'), 'LENGTH(data)'), 'state/backup_list rechnen nie über den Block');
    web('bob', 'backup_del', ['device' => $dOld]);
    $l = web('ann', 'backup_list')['items'];
    t(count($l) === 1 && array_keys($l[0]) === ['device', 'ver', 'created', 'updated', 'size'], 'Liste ohne Inhalt');
    t(web('bob', 'backup_get', ['device' => $dev])['code'] === 'missing' && web('bob', 'backup_put', ['device' => $dev, 'base' => 2, 'data' => $blk($dev)])['ver'] === 0 && web('bob', 'backup_del', ['device' => $dev])['deleted'] === 0, 'fremde Sicherung: weder lesen noch ändern noch löschen');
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

    // Geräte-Kennungen sind öffentlich: niemand kann mit einer fremden Kennung deren Ablage besetzen
    $dv = bin2hex(random_bytes(8));
    t(web('bob', 'backup_put', ['device' => $dv, 'base' => 0, 'data' => $blk($dv)])['ver'] === 1 && web('ann', 'backup_put', ['device' => $dv, 'base' => 0, 'data' => $d1a = $blk($dv)])['ver'] === 1, 'gleiche Geräte-Kennung in zwei Konten: getrennte Ablagen');
    t(web('ann', 'backup_get', ['device' => $dv])['_code'] === 429 && web('bob', 'backup_del', ['device' => $dv])['deleted'] === 1 && count(web('ann', 'backup_list')['items']) === 1, '… Löschen trifft nur die eigene');
    t(web('ann', 'backup_put', ['device' => $dv, 'base' => 0, 'data' => $d1a])['ver'] === 1 && web('ann', 'backup_put', ['device' => $dv, 'base' => 0, 'data' => $blk($dv)])['code'] === 'conflict', 'Wiederholung nach verlorener Antwort → dieselbe Version, anderer Inhalt → conflict');
    $rs = multi(array_map(fn($i) => ['ann', 'backup_put', ['device' => $dv, 'base' => 1, 'data' => $blk($dv)]], range(1, 10)));
    $c = array_count_values(array_column($rs, '_code'));
    t(($c[200] ?? 0) === 1 && ($c[409] ?? 0) === 9 && web('ann', 'backup_list')['items'][0]['ver'] === 2, 'gleichzeitig ändern: genau eine gewinnt ' . json_encode($c));
    $ids = array_map(fn() => bin2hex(random_bytes(8)), range(1, 10));
    $c = array_count_values(array_column(multi(array_map(fn($d) => ['ann', 'backup_put', ['device' => $d, 'base' => 0, 'data' => $blk($d)]], $ids)), '_code'));
    t(($c[200] ?? 0) === 3 && (int)$q('SELECT COUNT(*) FROM gcc_backup WHERE user_id = ?', [$U['ann']]) === 4, 'gleichzeitig anlegen: nie mehr als 4 ' . json_encode($c));
    $nc->prepare('UPDATE gcc_backup SET vrc_id = ? WHERE user_id = ? AND device_id = ?')->execute([$V['cat'], $U['ann'], $dv]);
    $l = array_column(web('ann', 'backup_list')['items'], null, 'device');
    t(count($l) === 4 && ($l[$dv]['other'] ?? false) === true && web('ann', 'backup_put', ['device' => $dv, 'base' => 2, 'data' => $blk($dv)])['code'] === 'foreign' && web('ann', 'backup_del', ['device' => $dv])['deleted'] === 1, 'Sicherung eines früheren VRChat-Kontos: sichtbar und löschbar, nicht änderbar');
    web('ann', 'backup_del', ['all' => 1]);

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
    t($r['state'] === 5 && $r['msgs']['5'] === 'm5' && app('ann', 'pair_get', ['pid' => $pid, 'device' => $kApp['dev']])['msgs']['5'] === 'm5', 'App liest m5, auch noch einmal nach verlorener Antwort');
    t(web('ann', 'pair_put', ['pid' => $pid, 'step' => 5, 'msg' => 'm5'])['ok'] === true && app('ann', 'pair_put', ['pid' => $pid, 'step' => 2, 'msg' => 'm2', 'device' => $kApp['dev']])['ok'] === true, 'gleiche Nachricht wiederholt → ok');
    t(web('ann', 'pair_put', ['pid' => $pid, 'step' => 5, 'msg' => 'M5'])['code'] === 'used' && web('ann', 'pair_put', ['pid' => $pid, 'step' => 1, 'msg' => 'x'])['code'] === 'used', 'andere Nachricht für einen benutzten Schritt → used');
    app('ann', 'pair_cancel', ['pid' => $pid]);
    t((int)$q('SELECT COUNT(*) FROM gcc_pair') === 0 && (int)$q("SELECT COUNT(*) FROM warn_log WHERE action = 'Chat-Kopplung abgebrochen' AND actor = ?", [$V['ann']]) === 0, 'fertige Kopplung weggeräumt, nicht als Abbruch protokolliert');
    $px = bin2hex(random_bytes(16)); app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => $px]);
    $c = array_count_values(array_column(multi(array_map(fn($i) => ['ann', 'pair_put', ['pid' => $px, 'step' => 1, 'msg' => 'm1-' . $i]], range(1, 10))), '_code'));
    t(($c[200] ?? 0) === 1 && ($c[409] ?? 0) === 9, 'zehn Browser mit demselben Code gleichzeitig: genau einer ' . json_encode($c));
    t(app('bob', 'pair_open', ['device' => $kB['dev'], 'pid' => $px])['code'] === 'used' && (string)$q('SELECT vrc_id FROM gcc_pair WHERE pid = ?', [$px]) === $V['ann'], 'fremde Kennung lässt sich nicht übernehmen');
    $kZ = array_values(array_filter(web('ann', 'state')['devices'], fn($d) => $d['kind'] === '' && $d['device'] !== $kApp['dev']))[0]['device'];
    t(app('ann', 'pair_put', ['pid' => $px, 'step' => 2, 'msg' => 'x', 'device' => $kZ])['code'] === 'side' && app('ann', 'pair_put', ['pid' => $px, 'step' => 2, 'msg' => 'x'])['code'] === 'side', 'nur das App-Gerät, das den Code zeigt');
    $p1 = bin2hex(random_bytes(16)); $p2 = bin2hex(random_bytes(16));
    app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => $p1]); app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => $p2]);
    t(web('ann', 'pair_get', ['pid' => $p1])['code'] === 'gone' && (int)$q('SELECT COUNT(*) FROM gcc_pair WHERE vrc_id = ?', [$V['ann']]) === 1, 'ein offener Code je Konto');
    $nc->prepare('UPDATE gcc_pair SET expires = ? WHERE pid = ?')->execute([time() - 1, $p2]);
    t(in_array(web('ann', 'pair_put', ['pid' => $p2, 'step' => 1, 'msg' => 'x'])['_code'], [410, 404], true), 'abgelaufen → 410 (oder schon aufgeräumt: 404)');
    app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => $p1]);
    t(app('ann', 'pair_cancel', ['pid' => $p1])['ok'] === true && (int)$q('SELECT COUNT(*) FROM gcc_pair') === 0, 'pair_cancel');
    for ($i = 0; $i < 12; $i++) { $r = app('ann', 'pair_open', ['device' => $kApp['dev'], 'pid' => bin2hex(random_bytes(16))]); if ($r['_code'] === 429) break; }
    t($r['_code'] === 429, 'höchstens 10 Kopplungen je Stunde');

    // ---------- Anmelden gleichzeitig ----------
    $nc->prepare("DELETE FROM chat_wait_rate WHERE k LIKE 'gccd|%'")->execute();
    $kP = keys(); $iP = $inst(); $bP = ['inst' => $iP] + pubb($kP, 50, 10);
    $rs = multi(array_fill(0, 10, ['cat', 'publish', $bP]));
    t(array_unique(array_column($rs, '_code')) === [200] && (int)$q('SELECT COUNT(*) FROM chat_opks WHERE device_id = ?', [$kP['dev']]) === 50, 'dasselbe Gerät 10× gleichzeitig: ein Gerät, 50 Einmal-Schlüssel');
    $rs = multi(array_map(fn($i) => ['cat', 'publish', ['inst' => $inst()] + pubb(keys())], range(1, 10)));
    $c = array_count_values(array_column($rs, '_code'));
    t(($c[200] ?? 0) === CH_WEB_DEVICES - 1 && (int)$q("SELECT COUNT(*) FROM chat_devices WHERE vrc_id = ? AND kind = 'web'", [$V['cat']]) === CH_WEB_DEVICES, 'zehn neue Browser gleichzeitig: nie mehr als 4 ' . json_encode($c));
    $calls = []; for ($i = 0; $i < 12; $i++) $calls[] = $i === 5 ? ['cat', 'remove', ['device' => $kP['dev']]] : ['cat', 'publish', ['inst' => $iP] + pubb($kP, 5, 100 + 10 * $i)];
    $rs = multi($calls);
    t($rs[5]['ok'] === true && !array_diff(array_column($rs, '_code'), [200, 410]) && web('cat', 'publish', $bP)['code'] === 'removed'
        && (int)$q('SELECT COUNT(*) FROM chat_devices WHERE device_id = ?', [$kP['dev']]) + (int)$q('SELECT COUNT(*) FROM chat_opks WHERE device_id = ?', [$kP['dev']]) === 0, 'Entfernen während Anmelden: bleibt weg, keine Reste');
    foreach (web('cat', 'state')['devices'] as $d) if ($d['mine']) web('cat', 'remove', ['device' => $d['device']]);
    $nc->prepare("DELETE FROM chat_wait_rate WHERE k LIKE 'gcc%'")->execute();

    // ---------- verschlüsselte Räume/Alben über dieselbe Adresse ----------
    $r = web('ann', 'album_list');
    t($r['_code'] === 200 && !isset($r['error']), 'album_list über gchatapi.php ' . json_encode($r));
    t(web('ann', 'enc_members', ['room' => 999999])['_code'] === 400, 'enc_members: Regeln der Kanäle');
    t(web('ann', 'album_create', [], $pv)['_code'] >= 400, 'Alben: in „Ansicht als Rolle“ kein Anlegen');
    $r = web('ann', 'album_report', ['album' => 999999, 'photo' => 1, 'plain' => base64_encode(random_bytes(3 * 1048576))]);
    t($r['_code'] === 400 && ($r['code'] ?? '') !== 'format', 'gemeldetes Bild (4 MB JSON) kommt an ' . json_encode($r));
    t(web('ann', 'room_send')['_code'] === 400 && web('ann', 'feed')['_code'] === 400, 'andere community.php-Aktionen nicht hier');
    t(isset(web('ann', 'room_list', ['e2e' => 1])['servers']), 'Kanal-Liste lesend (für die 🔒-Ansichten)');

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
    t((int)$q("SELECT COUNT(*) FROM comm_team_reports WHERE kind = 'dm' AND author <> ''") === 0 && (int)$q("SELECT COUNT(*) FROM comm_team_reports WHERE kind = 'dm' AND status = 'open'") === 15, 'Konto löschen (gemeldete Person): offene Meldungen ohne Kennung');

    // ---------- Protokolle ohne Inhalte ----------
    $log = (string)@file_get_contents($tmp . '/tor.log');
    $log = preg_replace('/^.*gchatapi: PDOException .*$\n?/m', '', $log, 1, $boom);
    t($boom === 1, 'der absichtliche Datenbank-Fehler: nur Art und Stelle, kein Inhalt');
    t(!preg_match('/Warning|Fatal|Deprecated|gchatapi:|nexuschat:/', $log), 'Server-Protokoll ohne Fehler ' . substr(implode("\n", preg_grep('/Warning|Fatal|Deprecated|gchatapi:|nexuschat:/', explode("\n", $log))), 0, 600));
} finally {
    foreach ($procs as $p) { proc_terminate($p); proc_close($p); }
    exec('rm -rf ' . escapeshellarg($tmp));
}
echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
