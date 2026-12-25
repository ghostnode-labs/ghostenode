<?php
/**
 * Tests für nexuschat.php 8.3 (Protokoll-Aushandlung nexus-v1 / signal-v1, Kyber-Pre-Keys, Registrierungs-ID) – nur Testdaten.
 *   php tools/tests/nexuschat_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nexuschat_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet dafür kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnchat-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nexusacct.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

// ---------- MySQL: Testtabellen dieses Laufs vorher leeren ----------
$db = nx_db();
if (db_is_mysql()) foreach (['chat_devices', 'chat_opks', 'chat_sig_opks', 'chat_kyber_keys', 'chat_inbox', 'nexus_accounts', 'nexus_devices'] as $tb) $db->exec('DELETE FROM ' . $tb);
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 21, 'Migration: Schema-Version ≥ 21 (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');
$cols = db_columns($db, 'chat_devices');
t(count(array_intersect(['protos', 'reg_id', 'sig_ik', 'sig_bind', 'sig_spk', 'sig_kyber'], $cols)) === 6, 'Migration: neue Spalten in chat_devices');
t(in_array('chat_kyber_keys', db_tables($db), true) && in_array('chat_sig_opks', db_tables($db), true), 'Migration: Tabellen chat_kyber_keys + chat_sig_opks');

// ---------- Testkonten ----------
$users = ['a' => 'usr_aaaaaaaa-1111-2222-3333-444444444444', 'b' => 'usr_bbbbbbbb-1111-2222-3333-444444444444', 'c' => 'usr_cccccccc-1111-2222-3333-444444444444'];
$tok = [];
foreach ($users as $k => $uid) {
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$uid, 'Test ' . $k, time(), time()]);
    $tok[$k] = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen) VALUES (?, ?, ?, ?, ?)')->execute([hash('sha256', $tok[$k]), $uid, 'Test', time(), time()]);
}

// ---------- eingebauter PHP-Server mit derselben Datenbank ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . '); require "nexuschat.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '6'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function call(string $a, array $body): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . '/nexuschat.php?a=' . $a);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 20]);
    $r = (string)curl_exec($ch); curl_close($ch);
    $d = json_decode($r, true);
    return is_array($d) ? $d : ['error' => 'kein JSON: ' . substr($r, 0, 200)];
}

// ---------- Schlüssel (Testwerte; libsignal-Signaturen prüft der Server nicht, nur die Bindung an ik_sig) ----------
function nexus_keys(): array {
    $sig = sodium_crypto_sign_keypair(); $ikd = random_bytes(32); $spk = random_bytes(32);
    return ['sk' => sodium_crypto_sign_secretkey($sig), 'iks' => sodium_crypto_sign_publickey($sig), 'ikd' => $ikd, 'spk' => $spk];
}
function nexus_publish(array $k, array $extra = []): array {
    return ['ik_dh' => base64_encode($k['ikd']), 'ik_sig' => base64_encode($k['iks']),
        'spk' => ['id' => 1, 'pub' => base64_encode($k['spk']), 'sig' => base64_encode(sodium_crypto_sign_detached('spk' . $k['spk'] . $k['ikd'], $k['sk']))],
        'opks' => [['id' => 1, 'pub' => base64_encode(random_bytes(32))], ['id' => 2, 'pub' => base64_encode(random_bytes(32))]]] + $extra;
}
function sig_part(array $k, bool $badBind = false): array {
    $ik = "\x05" . random_bytes(32);
    $kp = fn(int $id) => ['id' => $id, 'pub' => base64_encode("\x08" . random_bytes(1568)), 'sig' => base64_encode(random_bytes(64))];
    return ['reg' => 4242, 'ik' => base64_encode($ik), 'bind' => base64_encode($badBind ? random_bytes(64) : sodium_crypto_sign_detached('nexus-signal-v1' . $ik, $k['sk'])),
        'spk' => ['id' => 1, 'pub' => base64_encode("\x05" . random_bytes(32)), 'sig' => base64_encode(random_bytes(64))], 'kyber' => $kp(1),
        'opks' => [['id' => 1, 'pub' => base64_encode("\x05" . random_bytes(32))], ['id' => 2, 'pub' => base64_encode("\x05" . random_bytes(32))]], 'kybers' => [$kp(2), $kp(3)]];
}

try {
    // 1) alter Client (ohne Protokoll-Liste) – unverändert nexus-v1
    $ka = nexus_keys();
    $r = call('publish', ['token' => $tok['a']] + nexus_publish($ka));
    t(isset($r['device']) && $r['protos'] === ['nexus-v1'] && $r['opks'] === 2, 'alter Client: Anmeldung, nur nexus-v1 ' . json_encode($r));
    $devA = $r['device'];
    // 2) neuer Desktop-Client mit signal-v1
    $kb = nexus_keys(); $sb = sig_part($kb);
    $r = call('publish', ['token' => $tok['b'], 'protos' => ['nexus-v1', 'signal-v1', 'quatsch-v9'], 'sig' => $sb] + nexus_publish($kb));
    t(($r['protos'] ?? null) === ['nexus-v1', 'signal-v1'] && $r['sig_opks'] === 2 && $r['sig_kybers'] === 2, 'neuer Client: signal-v1 angenommen, Einmal-Schlüssel gezählt ' . json_encode($r));
    $devB = $r['device'];
    // 3) falsche Bindung → Gerät trotzdem angemeldet, aber ohne signal-v1
    $kc = nexus_keys();
    $r = call('publish', ['token' => $tok['c'], 'protos' => ['nexus-v1', 'signal-v1'], 'sig' => sig_part($kc, true)] + nexus_publish($kc));
    t(isset($r['device']) && $r['protos'] === ['nexus-v1'] && strpos((string)($r['sig_error'] ?? ''), 'gebunden') !== false, 'falsche Bindung: nur nexus-v1, Fehler gemeldet');
    $devC = $r['device'];
    // 4) devices: Protokoll-Liste + Signal-Identität nur bei gültigem signal-v1
    $r = call('devices', ['token' => $tok['a'], 'uid' => $users['b']]);
    $d = $r['devices'][0] ?? [];
    t($d['protos'] === ['nexus-v1', 'signal-v1'] && $d['sig_ik'] === $sb['ik'] && $d['sig_bind'] === $sb['bind'] && $d['reg'] === 4242, 'devices: protos, sig_ik, sig_bind, reg');
    $r = call('devices', ['token' => $tok['b'], 'uid' => $users['a']]);
    t($r['devices'][0]['protos'] === ['nexus-v1'] && !isset($r['devices'][0]['sig_ik']), 'devices: altes Gerät nur nexus-v1');
    $r = call('devices', ['token' => $tok['b'], 'uid' => $users['c']]);
    t($r['devices'][0]['protos'] === ['nexus-v1'], 'devices: Gerät mit falscher Bindung nur nexus-v1');
    // 4b) devices liefert den signierten Pre-Key mit: die Signatur verbindet ik_dh mit ik_sig; bisherige Felder bleiben
    foreach (['a' => [$ka, $devA], 'b' => [$kb, $devB]] as $k => [$keys, $dv]) {
        $d = call('devices', ['token' => $tok['c'], 'uid' => $users[$k]])['devices'][0] ?? [];
        $spk = (array)($d['spk'] ?? []);
        t($d['device'] === $dv && $d['ik_dh'] === base64_encode($keys['ikd']) && $d['ik_sig'] === base64_encode($keys['iks']) && is_int($d['created']) && !isset($d['last_seen']), "devices ($k): bisherige Felder unverändert");
        t(($spk['id'] ?? 0) === 1 && ($spk['pub'] ?? '') === base64_encode($keys['spk'])
            && sodium_crypto_sign_verify_detached((string)base64_decode((string)($spk['sig'] ?? '')), 'spk' . base64_decode((string)$spk['pub']) . base64_decode((string)$d['ik_dh']), (string)base64_decode((string)$d['ik_sig'])), "devices ($k): spk mit gültiger Signatur");
    }
    t(isset(call('devices', ['token' => $tok['a'], 'uid' => $users['a']])['devices'][0]['last_seen']), 'devices (eigene): last_seen bleibt');
    // 5) bundles ohne sig (alter Client) → wie bisher, nexus-Einmal-Schlüssel verbraucht, kein sig-Teil
    $r = call('bundles', ['token' => $tok['a'], 'uid' => $users['b']]);
    $b = $r['bundles'][0] ?? [];
    t(($b['opk']['id'] ?? 0) === 1 && !isset($b['sig']) && $b['protos'] === ['nexus-v1', 'signal-v1'], 'bundles (alt): nexus-Paket mit Einmal-Pre-Key');
    // 6) bundles mit sig=1 → libsignal-Paket, Einmal-Kyber verbraucht, nexus-Einmal-Schlüssel bleibt
    $r = call('bundles', ['token' => $tok['a'], 'uid' => $users['b'], 'sig' => 1]);
    $b = $r['bundles'][0] ?? [];
    t($b['opk'] === null && ($b['sig']['kyber']['id'] ?? 0) === 2 && ($b['sig']['opk']['id'] ?? 0) === 1 && $b['sig']['reg'] === 4242 && $b['sig']['spk']['id'] === 1 && $b['sig']['ik'] === $sb['ik'], 'bundles (signal): Einmal-Kyber + Einmal-EC');
    call('bundles', ['token' => $tok['a'], 'uid' => $users['b'], 'sig' => 1]);
    $r = call('bundles', ['token' => $tok['a'], 'uid' => $users['b'], 'sig' => 1]);
    $b = $r['bundles'][0] ?? [];
    t(($b['sig']['kyber']['id'] ?? 0) === 1 && $b['sig']['opk'] === null, 'bundles (signal): Einmal-Schlüssel leer → Kyber-Last-Resort, ohne EC-Einmal-Schlüssel');
    $r = call('bundles', ['token' => $tok['b'], 'uid' => $users['a'], 'sig' => 1]);
    t(!isset($r['bundles'][0]['sig']) && ($r['bundles'][0]['opk']['id'] ?? 0) === 1, 'bundles (signal-Abfrager → altes Gerät): nexus-v1-Paket');
    // 7) fetch zählt, Nachrichten unverändert
    $r = call('send', ['token' => $tok['a'], 'device' => $devA, 'msgs' => [['to' => $users['b'], 'dev' => $devB, 'body' => '{"p":"signal-v1","t":3,"m":"AAAA"}']]]);
    t(($r['ok'] ?? 0) === 1, 'send: signal-v1-Umschlag angenommen');
    $r = call('fetch', ['token' => $tok['b'], 'device' => $devB]);
    t(count($r['msgs']) === 1 && $r['msgs'][0]['body'] === '{"p":"signal-v1","t":3,"m":"AAAA"}' && $r['sig_opks'] === 0 && $r['sig_kybers'] === 0 && $r['opks'] === 1, 'fetch: Zähler für Nachlegen');
    // 8) Nachlegen + erneute Anmeldung ohne sig lässt signal-v1 nicht stillschweigend weg, wenn protos fehlt
    $more = sig_part($kb); $more['ik'] = $sb['ik']; $more['bind'] = $sb['bind']; $more['kybers'] = [['id' => 7, 'pub' => base64_encode("\x08" . random_bytes(1568)), 'sig' => base64_encode(random_bytes(64))]]; $more['opks'] = [['id' => 9, 'pub' => base64_encode("\x05" . random_bytes(32))]];
    $r = call('publish', ['token' => $tok['b'], 'protos' => ['nexus-v1', 'signal-v1'], 'sig' => $more] + nexus_publish($kb));
    t($r['sig_kybers'] === 1 && $r['sig_opks'] === 1, 'publish: Einmal-Schlüssel nachgelegt');
    $r = call('publish', ['token' => $tok['b']] + nexus_publish($kb));
    t($r['protos'] === ['nexus-v1', 'signal-v1'], 'publish ohne protos (z. B. älteres Backend): bestehende Angaben bleiben');
    // 8b) nexus-ses2 (Hinweis eines nexus-v1-Geräts): gespeichert und ausgeliefert, auch ohne signal-v1; alte Prüfungen bleiben eindeutig
    $r = call('publish', ['token' => $tok['a'], 'protos' => ['nexus-v1', 'nexus-ses2']] + nexus_publish($ka));
    t($r['protos'] === ['nexus-v1', 'nexus-ses2'] && !isset($r['sig_error']) && !isset($r['reset']), 'publish: nexus-ses2 ohne signal-v1');
    $d = call('devices', ['token' => $tok['b'], 'uid' => $users['a']])['devices'][0];
    t($d['protos'] === ['nexus-v1', 'nexus-ses2'] && !isset($d['sig_ik']), 'devices: nexus-ses2 sichtbar, kein signal-v1');
    $r = call('publish', ['token' => $tok['b'], 'protos' => ['nexus-v1', 'signal-v1', 'nexus-ses2'], 'sig' => $more] + nexus_publish($kb));
    t($r['protos'] === ['nexus-v1', 'signal-v1', 'nexus-ses2'], 'publish: signal-v1 und nexus-ses2 zusammen');
    // 8c) reset: alte Einmal-Schlüssel dieses Geräts weg, nur die neuen bleiben; andere Geräte unberührt
    $cnt = fn(string $t, string $dv) => (function () use ($t, $db, $dv) { $s = $db->prepare('SELECT COUNT(*) FROM ' . $t . ' WHERE device_id = ?'); $s->execute([$dv]); return (int)$s->fetchColumn(); })();
    $aOpk = $cnt('chat_opks', $devA);
    $np = nexus_publish($kb); $np['opks'] = [['id' => 900001, 'pub' => base64_encode(random_bytes(32))]];
    $sn = sig_part($kb); $sn['opks'] = [['id' => 800001, 'pub' => base64_encode("\x05" . random_bytes(32))]]; $sn['kybers'] = [];
    $r = call('publish', ['token' => $tok['b'], 'reset' => 1, 'protos' => ['nexus-v1', 'signal-v1'], 'sig' => $sn] + $np);
    t(($r['reset'] ?? false) === true && $r['opks'] === 1 && $r['sig_opks'] === 1 && $r['sig_kybers'] === 0, 'publish reset: nur neue Einmal-Schlüssel ' . json_encode($r));
    t($aOpk > 0 && $cnt('chat_opks', $devA) === $aOpk, 'publish reset: anderes Gerät unberührt');
    t((call('bundles', ['token' => $tok['a'], 'uid' => $users['b']])['bundles'][0]['opk']['id'] ?? 0) === 900001, 'publish reset: bundles gibt nur neue Schlüssel aus');
    $r = call('publish', ['token' => $tok['a'], 'reset' => 1] + nexus_publish($kb));
    t(isset($r['error']) && !isset($r['reset']) && $cnt('chat_sig_opks', $devB) === 1, 'publish reset: Gerät eines anderen Kontos bleibt unberührt');
    // 9) fremdes Gerät kann nichts überschreiben; zu große Schlüssel abgelehnt
    $r = call('publish', ['token' => $tok['a'], 'protos' => ['nexus-v1', 'signal-v1'], 'sig' => sig_part($kb)] + nexus_publish($kb));
    t(strpos((string)($r['error'] ?? ''), 'anderen Konto') !== false, 'publish: Gerät eines anderen Kontos abgelehnt');
    $bad = sig_part($kb); $bad['kyber']['pub'] = base64_encode(random_bytes(5000));
    $r = call('publish', ['token' => $tok['b'], 'protos' => ['nexus-v1', 'signal-v1'], 'sig' => $bad] + nexus_publish($kb));
    t(isset($r['sig_error']) && $r['protos'] === ['nexus-v1'], 'publish: ungültiger Kyber-Schlüssel → sig_error, Rückfall');
    // gleichzeitige Anfragen: jeder Einmal-Schlüssel genau einmal, kein „database is locked“
    $kc = nexus_keys(); $pc = nexus_publish($kc);
    $pc['opks'] = array_map(fn($i) => ['id' => 5000 + $i, 'pub' => base64_encode(random_bytes(32))], range(1, 40));
    $devC2 = call('publish', ['token' => $tok['c']] + $pc)['device'];
    $devA2 = call('publish', ['token' => $tok['a']] + nexus_publish(nexus_keys()))['device'];
    $mh = curl_multi_init(); $hs = [];
    for ($i = 0; $i < 48; $i++) {
        [$act, $bd] = $i % 2 ? ['bundles', ['token' => $tok['a'], 'uid' => $users['c']]] : ['send', ['token' => $tok['a'], 'device' => $devA2, 'msgs' => [['to' => $users['c'], 'dev' => $devC2, 'body' => 'x' . $i]]]];
        $h = curl_init('http://127.0.0.1:' . $port . '/nexuschat.php?a=' . $act);
        curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($bd), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]); curl_multi_add_handle($mh, $h); $hs[] = [$act, $h];
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.2); } while ($run > 0);
    $got = []; $bad = 0;
    foreach ($hs as [$act, $h]) { $r = json_decode((string)curl_multi_getcontent($h), true); if (!is_array($r) || isset($r['error'])) $bad++; elseif ($act === 'bundles') foreach ($r['bundles'] as $x) if ($x['device'] === $devC2) $got[] = $x['opk']['id'] ?? 0; }
    t($bad === 0 && count($got) === 24 && count(array_unique($got)) === 24 && !in_array(0, $got, true), 'gleichzeitig: jeder Einmal-Schlüssel genau einmal, keine Fehler (' . $bad . ' Fehler, ' . count(array_unique($got)) . '/' . count($got) . ')');
    // 10) entfernen löscht auch die neuen Tabellen
    call('publish', ['token' => $tok['b'], 'protos' => ['nexus-v1', 'signal-v1'], 'sig' => sig_part($kb) + []] + nexus_publish($kb));
    $q = fn(string $t) => (function () use ($t, $db, $devB) { $s = $db->prepare('SELECT COUNT(*) FROM ' . $t . ' WHERE device_id = ?'); $s->execute([$devB]); return (int)$s->fetchColumn(); })();
    t($q('chat_kyber_keys') > 0, 'vor dem Entfernen: Kyber-Schlüssel gespeichert');
    $r = call('remove', ['token' => $tok['b'], 'device' => $devB]);
    t(($r['ok'] ?? false) === true && $q('chat_kyber_keys') === 0 && $q('chat_sig_opks') === 0 && $q('chat_devices') === 0, 'remove: Gerät inkl. signal-v1-Schlüssel gelöscht');
    // 11) öffentliche Schlüssel kleiner Ordnung (lauter Nullen, Eins): damit könnte niemand verschlüsseln – abgelehnt; echte App-Anmeldungen wie bisher
    $nul = base64_encode(str_repeat("\0", 32)); $one = base64_encode("\1" . str_repeat("\0", 31));
    $refused = 0;
    foreach ([$nul, $one] as $weak) {
        $k = nexus_keys(); $k['ikd'] = base64_decode($weak);
        $k2 = nexus_keys(); $k2['spk'] = base64_decode($weak);
        foreach ([$k, $k2] as $x) $refused += isset(call('publish', ['token' => $tok['a']] + nexus_publish($x))['device']) ? 0 : 1;
    }
    t($refused === 4, 'publish: Geräte- oder Pre-Key kleiner Ordnung abgelehnt (' . $refused . '/4)');
    $pw = nexus_publish(nexus_keys()); $pw['opks'] = [['id' => 1, 'pub' => base64_encode(random_bytes(32))], ['id' => 2, 'pub' => $nul]];
    $r = call('publish', ['token' => $tok['a']] + $pw);
    t(isset($r['device']) && $r['opks'] === 1, 'publish (App): unbrauchbarer Einmal-Schlüssel wird nicht gespeichert, das Gerät ist angemeldet ' . json_encode($r));
    unset($devC);
} finally {
    proc_terminate($proc); proc_close($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log') . "\n";
    if (db_is_mysql()) foreach (['chat_devices', 'chat_opks', 'chat_sig_opks', 'chat_kyber_keys', 'chat_inbox', 'nexus_accounts', 'nexus_devices'] as $tb) $db->exec('DELETE FROM ' . $tb);
}
echo ($fails ? "FEHLER: $fails von $n\n" : "Alle $n Tests bestanden\n");
exit($fails ? 1 : 0);
