<?php
/**
 * Tests 9.9 Nexus-Chat: Warte-Nachrichten an VRChat-Nutzer ohne Nexus, Blockieren/Melden, blob_del – nur Testdaten.
 *   php tools/tests/chatwait_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/chatwait_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port) mit nexuschat.php. NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnwait-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/auth.php';
require $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/chatwait.php';
require_once $root . '/inc/core/tasks.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = nx_db(); $vdb = vrc_db();
$TB = ['chat_devices', 'chat_opks', 'chat_sig_opks', 'chat_kyber_keys', 'chat_inbox', 'chat_blobs', 'chat_wait', 'chat_blocks', 'chat_wait_rate', 'nexus_accounts', 'nexus_devices'];
if (db_is_mysql()) { foreach ($TB as $tb) $db->exec('DELETE FROM ' . $tb); $vdb->exec('DELETE FROM accounts'); }
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 26, 'Migration: Schema-Version ≥ 26 (' . $engine . ')');
t(in_array('chat_wait', db_tables($db), true) && in_array('chat_blocks', db_tables($db), true) && in_array('chat_wait_rate', db_tables($db), true), 'Migration: Tabellen chat_wait + chat_blocks + chat_wait_rate');
t(in_array('gn_uid', db_columns($db, 'chat_devices'), true), 'Migration: chat_devices.gn_uid');
t(!in_array('body', db_columns($db, 'chat_wait'), true) && !in_array('text', db_columns($db, 'chat_wait'), true), 'chat_wait hat keine Inhalts-Spalte');

// ---------- Testkonten ----------
$tag = bin2hex(random_bytes(3));
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, 0, 12);
$V = ['a' => $vid('a'), 'b' => $vid('b'), 'c' => $vid('c'), 'm' => $vid('d'), 'old' => $vid('e')];
$roleU = (int)site_db()->query('SELECT id FROM roles WHERE is_system = 0 ORDER BY id LIMIT 1')->fetchColumn() ?: 2;
$G = [];
foreach (['b', 'c', 'thief'] as $k) $G[$k] = auth_create('cw' . $k . $tag, 'Test-Passwort-123!', $roleU);
$tok = [];
/** Konto + Geräte-Token anlegen ($gn = GhostNode-Konto des Tokens, 0 = altes Token ohne Nachweis) */
$mkacc = function (string $k, int $gn) use (&$tok, $db, $V) {
    if (!nx_account($V[$k])) $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$V[$k], 'Test ' . $k, time(), time()]);
    $tok[$k] = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, ?)')->execute([hash('sha256', $tok[$k]), $V[$k], 'Test', time(), time(), $gn]);
};
$mkacc('a', 0); $mkacc('m', 0); $mkacc('old', 0);   // Absender dürfen alte Tokens haben – nur Empfänger brauchen den GhostNode-Nachweis

file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . '); require "nexuschat.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function call(string $a, array $body, bool $raw = false) {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . '/nexuschat.php?a=' . $a);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 20]);
    $r = (string)curl_exec($ch); curl_close($ch);
    if ($raw) return $r;
    $d = json_decode($r, true);
    return is_array($d) ? $d : ['error' => 'kein JSON: ' . substr($r, 0, 200)];
}
function keys(): array { $sig = sodium_crypto_sign_keypair(); return ['sk' => sodium_crypto_sign_secretkey($sig), 'iks' => sodium_crypto_sign_publickey($sig), 'ikd' => random_bytes(32), 'spk' => random_bytes(32)]; }
function pub(array $k): array {
    return ['ik_dh' => base64_encode($k['ikd']), 'ik_sig' => base64_encode($k['iks']),
        'spk' => ['id' => 1, 'pub' => base64_encode($k['spk']), 'sig' => base64_encode(sodium_crypto_sign_detached('spk' . $k['spk'] . $k['ikd'], $k['sk']))], 'opks' => [['id' => 1, 'pub' => base64_encode(random_bytes(32))]]];
}
$state = function (string $who, string $to) use (&$tok) { foreach ((array)(call('wait_status', ['token' => $tok[$who]])['items'] ?? []) as $x) if ($x['to'] === $to) return $x['state']; return 'gone'; };

try {
    $devA = call('publish', ['token' => $tok['a']] + pub(keys()))['device'] ?? '';
    $devM = call('publish', ['token' => $tok['m']] + pub(keys()))['device'] ?? '';
    t($devA !== '' && $devM !== '', 'Absender-Geräte angemeldet');

    // 1) Eintrag ohne Inhalt; ohne eigenes Chat-Gerät geht es nicht
    $r = call('wait_put', ['token' => $tok['old'], 'device' => 'x', 'to' => $V['b']]);
    t(strpos((string)($r['error'] ?? ''), 'Gerät') !== false, 'wait_put: nur mit eigenem Chat-Gerät');
    $r = call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => $V['b'], 'text' => 'GEHEIM-Inhalt']);
    t(!empty($r['ok']) && (int)$r['expires'] > time() + 29 * 86400 && (int)$r['expires'] <= time() + 30 * 86400 + 5, 'wait_put: Eintrag, Ablauf 30 Tage');
    $raw = json_encode($db->query('SELECT * FROM chat_wait')->fetchAll(PDO::FETCH_ASSOC));
    t(strpos($raw, 'GEHEIM') === false, 'Server speichert keinen Inhalt (mitgeschicktes Feld verworfen)');
    $r2 = call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => $V['b']]);
    t((int)$r2['expires'] === (int)$r['expires'] && (int)$db->query('SELECT COUNT(*) FROM chat_wait')->fetchColumn() === 1, 'je Paar nur ein Eintrag, Ablauf verlängert sich nicht');
    t(strpos((string)(call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => $V['a']])['error'] ?? ''), 'selbst') !== false, 'nicht an sich selbst');
    t(strpos((string)(call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => 'quatsch'])['error'] ?? ''), 'Ungültige') !== false, 'ungültige VRChat-ID abgelehnt');
    t($state('a', $V['b']) === 'wait', 'wait_status: wartet');

    // 2) Empfänger ohne GhostNode-Nachweis sieht nichts; falsche VRChat-ID sieht nichts
    $mkacc('b', 0);
    t(strpos((string)(call('wait_inbox', ['token' => $tok['b']])['error'] ?? ''), 'GhostNode') !== false, 'altes Token (ohne GhostNode) sieht keine Anfragen');
    t(strpos((string)(call('wait_answer', ['token' => $tok['b'], 'from' => $V['a'], 'answer' => 'accept'])['error'] ?? ''), 'GhostNode') !== false, 'altes Token kann nicht annehmen');
    vrc_save_account($G['c'], ['id' => $V['c'], 'displayName' => 'C'], ['auth' => 'x']); $mkacc('c', $G['c']);
    $r = call('wait_inbox', ['token' => $tok['c']]);
    t(isset($r['items']) && $r['items'] === [], 'andere (falsche) VRChat-ID: keine Anfragen');
    t(strpos((string)(call('wait_answer', ['token' => $tok['c'], 'from' => $V['a'], 'answer' => 'accept'])['error'] ?? ''), 'nicht gefunden') !== false, 'andere ID kann fremde Anfrage nicht annehmen');

    // 3) B verbindet über GhostNode → sieht Anfrage, nimmt an; bereit erst mit Chat-Gerät
    vrc_save_account($G['b'], ['id' => $V['b'], 'displayName' => 'B'], ['auth' => 'x']); $mkacc('b', $G['b']);
    $r = call('wait_inbox', ['token' => $tok['b']]);
    t(count($r['items'] ?? []) === 1 && $r['items'][0]['from'] === $V['a'] && $r['items'][0]['name'] === 'Test a' && !isset($r['items'][0]['text']), 'Empfänger (über GhostNode) sieht Anfrage – nur wer, kein Inhalt');
    $r = call('wait_answer', ['token' => $tok['b'], 'from' => $V['a'], 'answer' => 'accept']);
    t(!empty($r['ok']), 'annehmen');
    t($state('a', $V['b']) === 'wait', 'angenommen, aber noch kein Chat-Gerät → wartet weiter');
    $devB = call('publish', ['token' => $tok['b']] + pub(keys()))['device'] ?? '';
    t($state('a', $V['b']) === 'ready', 'mit Chat-Gerät → bereit (App sendet jetzt Ende-zu-Ende)');
    t(call('wait_inbox', ['token' => $tok['b']])['items'] === [], 'angenommene Anfrage verschwindet aus der Liste');
    t(!empty(call('wait_put', ['token' => $tok['m'], 'device' => $devM, 'to' => $V['b']])['ready']), 'Empfänger mit Gerät: wait_put sagt „normal senden“');
    // 4) übernommene Verknüpfung: VRChat-ID jetzt an einem anderen GhostNode-Konto → verfällt
    $vdb->prepare('UPDATE accounts SET user_id = ? WHERE user_id = ?')->execute([$G['thief'], $G['b']]);   // VRChat-ID hängt jetzt an einem anderen GhostNode-Konto
    t($state('a', $V['b']) === 'gone' && (int)$db->query('SELECT COUNT(*) FROM chat_wait')->fetchColumn() === 0, 'übernommene Verknüpfung: Annahme ungültig, Eintrag verfällt, nichts wird zugestellt');
    $vdb->prepare('UPDATE accounts SET user_id = ? WHERE user_id = ?')->execute([$G['b'], $G['thief']]);
    // Altbestand: dieselbe ID an zwei GhostNode-Konten → nicht eindeutig → auch nicht „bereit“
    $db->prepare("INSERT INTO chat_wait (from_uid, to_uid, state, acc_gn, created, expires, decided) VALUES (?, ?, 'ok', ?, ?, ?, ?)")->execute([$V['a'], $V['b'], $G['b'], time(), time() + 86400, time()]);
    t($state('a', $V['b']) === 'ready', 'Verknüpfung wieder beim richtigen Konto → bereit');
    $vdb->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$G['thief'], strtoupper($V['b']), 'Dieb', '', time()]);
    t($state('a', $V['b']) === 'gone', 'zweites Konto an derselben VRChat-ID → verfällt');
    $vdb->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$G['thief']]);
    call('wait_done', ['token' => $tok['a'], 'to' => $V['b']]);

    // 5) ablehnen / blockieren / melden: Absender sieht weiter „wartet“
    $db->exec('DELETE FROM chat_devices WHERE device_id = ' . $db->quote($devB));
    call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => $V['b']]);
    call('wait_answer', ['token' => $tok['b'], 'from' => $V['a'], 'answer' => 'decline']);
    t($state('a', $V['b']) === 'wait', 'abgelehnt → Absender sieht weiter „wartet“ (verrät nichts)');
    t(call('wait_inbox', ['token' => $tok['b']])['items'] === [], 'abgelehnt → nicht mehr in der Liste');
    t(strpos((string)(call('wait_answer', ['token' => $tok['b'], 'from' => $V['a'], 'answer' => 'accept'])['error'] ?? ''), 'nicht gefunden') !== false, 'abgelehnt: später annehmen geht nicht');
    call('wait_put', ['token' => $tok['m'], 'device' => $devM, 'to' => $V['b']]);
    $r = call('wait_answer', ['token' => $tok['b'], 'from' => $V['m'], 'answer' => 'report', 'note' => "Spam\nimmer wieder"]);
    t(!empty($r['ok']) && cw_blocked($V['b'], $V['m']), 'melden blockiert mit');
    $log = $db->query("SELECT detail FROM warn_log WHERE action = 'Chat-Anfrage gemeldet' ORDER BY id DESC LIMIT 1");
    $logd = $log !== false ? (string)$log->fetchColumn() : ''; if ($log) $log->closeCursor();
    t(strpos($logd, 'Spam immer wieder') !== false, 'Meldung protokolliert (nur Notiz, kein Inhalt)');
    $bl = call('blocks', ['token' => $tok['b']]);
    t(count($bl['items']) === 1 && $bl['items'][0]['uid'] === $V['m'] && $bl['items'][0]['reported'] === true, 'Blockliste');
    call('wait_cancel', ['token' => $tok['m'], 'to' => $V['b']]);
    $r = call('wait_put', ['token' => $tok['m'], 'device' => $devM, 'to' => $V['b']]);
    t(!empty($r['ok']) && $state('m', $V['b']) === 'wait' && call('wait_inbox', ['token' => $tok['b']])['items'] === [], 'blockiert: neuer Eintrag still als abgelehnt, Empfänger sieht nichts');
    $cnt = fn(string $f, string $to) => (int)(function () use ($db, $f, $to) { $s = $db->prepare('SELECT COUNT(*) FROM chat_wait WHERE from_uid = ? AND to_uid = ? AND state = ?'); $s->execute([$f, $to, 'no']); $v = $s->fetchColumn(); $s->closeCursor(); return $v; })();
    t($cnt($V['m'], $V['b']) === 1, 'Grabstein bleibt nach Zurückziehen (zurückziehen + neu anfragen umgeht das Ablehnen nicht)');
    // M2: Ablehnen hält auch ohne Blockieren
    call('block', ['token' => $tok['b'], 'uid' => $V['m'], 'on' => false]);
    call('wait_cancel', ['token' => $tok['m'], 'to' => $V['b']]);
    $r = call('wait_put', ['token' => $tok['m'], 'device' => $devM, 'to' => $V['b']]);
    t(!empty($r['ok']) && call('wait_inbox', ['token' => $tok['b']])['items'] === [] && $cnt($V['m'], $V['b']) === 1, 'abgelehnt + zurückgezogen + neu: keine neue Anfrage, gleiche Antwort');
    call('block', ['token' => $tok['b'], 'uid' => $V['m'], 'on' => true]);
    // M5: Melden nur mit Bezug, höchstens 10 je Tag
    t(strpos((string)(call('wait_answer', ['token' => $tok['b'], 'from' => $V['c'], 'answer' => 'report'])['error'] ?? ''), 'nur bei einer Anfrage') !== false, 'melden ohne Anfrage dieser Person abgelehnt');
    $db->prepare('DELETE FROM chat_wait_rate WHERE k = ?')->execute(['cwr|' . $V['b']]);
    $rerr = '';
    for ($i = 0; $i < CW_REPORT_DAY + 1; $i++) { $r = call('wait_answer', ['token' => $tok['b'], 'from' => $V['m'], 'answer' => 'report']); if (isset($r['error'])) $rerr = $r['error']; }
    t(strpos($rerr, 'Meldungen pro Tag') !== false, 'Melden: Tageslimit');
    // Blockieren gilt auch für normale Nachrichten
    $devB = call('publish', ['token' => $tok['b']] + pub(keys()))['device'] ?? '';
    $r = call('send', ['token' => $tok['m'], 'device' => $devM, 'msgs' => [['to' => $V['b'], 'dev' => $devB, 'body' => '{"x":1}']]]);
    $f = call('fetch', ['token' => $tok['b'], 'device' => $devB]);
    t(($r['ok'] ?? 0) === 1 && $f['msgs'] === [], 'send von Blockierten: still verworfen');
    $fake = ['token' => $tok['m'], 'device' => $devM, 'msgs' => [['to' => $V['b'], 'dev' => 'ffffffffffffffff', 'body' => '{"x":9}']]];
    $r1 = call('send', $fake);
    call('block', ['token' => $tok['b'], 'uid' => $V['m'], 'on' => false]);
    $r2 = call('send', $fake);
    $r3 = call('send', ['token' => $tok['m'], 'device' => $devM, 'msgs' => [['to' => $V['b'], 'dev' => $devB, 'body' => '{"x":3}']]]);
    call('fetch', ['token' => $tok['b'], 'device' => $devB]); call('ack', ['token' => $tok['b'], 'device' => $devB, 'ids' => array_column(call('fetch', ['token' => $tok['b'], 'device' => $devB])['msgs'], 'id')]);
    call('block', ['token' => $tok['b'], 'uid' => $V['m'], 'on' => true]);
    t($r1 === $r2 && ($r1['ok'] ?? -1) === 0 && $r3 === $r, 'erfundene Geräte-ID: Antwort gleich, ob blockiert oder nicht; echtes Gerät: blockiert = nicht blockiert');
    $r = call('send', ['token' => $tok['a'], 'device' => $devA, 'msgs' => [['to' => $V['b'], 'dev' => $devB, 'body' => '{"x":2}']]]);
    t(count(call('fetch', ['token' => $tok['b'], 'device' => $devB])['msgs']) === 1, 'nicht Blockierte: zugestellt');
    $bl = call('block', ['token' => $tok['b'], 'uid' => $V['m'], 'on' => false]);
    t($bl['items'] === [] && !cw_blocked($V['b'], $V['m']), 'Blockierung aufheben');

    // 6) Limits: je Absender CW_SENDER_DAY neue je Tag, je Empfänger CW_TO_OPEN offene Anfragen
    $db->exec('DELETE FROM chat_wait'); $db->exec('DELETE FROM chat_wait_rate');
    $err = '';
    for ($i = 0; $i <= CW_SENDER_DAY; $i++) { $r = call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => 'usr_' . sprintf('%08x', $i) . '-9999-2222-3333-' . substr($tag . '000000000000', 0, 12)]); if (isset($r['error'])) $err = $r['error']; }
    t(strpos($err, 'pro Tag') !== false && (int)$db->query('SELECT COUNT(*) FROM chat_wait')->fetchColumn() === CW_SENDER_DAY, 'Limit je Absender und Tag');
    $db->exec('DELETE FROM chat_wait');   // z. B. alles zurückgezogen/abgelaufen – der Tageszähler bleibt
    t(strpos((string)(call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => $V['c']])['error'] ?? ''), 'pro Tag') !== false, 'Tageslimit unabhängig vom Löschen der Einträge');
    $db->exec('DELETE FROM chat_wait_rate');
    $db->exec('DELETE FROM chat_wait');
    $ins = $db->prepare("INSERT INTO chat_wait (from_uid, to_uid, state, acc_gn, created, expires, decided) VALUES (?, ?, 'wait', 0, ?, ?, 0)");
    for ($i = 0; $i < CW_TO_OPEN; $i++) $ins->execute(['usr_' . sprintf('%08x', $i) . '-8888-2222-3333-444444444444', $V['c'], time() - 2 * 86400, time() + 86400]);
    $r = call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => $V['c']]);
    t(!empty($r['ok']) && !isset($r['error']) && $state('a', $V['c']) === 'wait' && count(call('wait_inbox', ['token' => $tok['c']])['items']) === CW_TO_OPEN, 'Limit je Empfänger: still wie „wartet“ (kein Orakel), Empfänger bekommt nichts Neues');
    // 7) Ablauf: abgelaufene Einträge verschwinden (Absender sieht „gone“)
    $db->exec('DELETE FROM chat_wait');
    $ins->execute([$V['a'], $V['c'], time() - 31 * 86400, time() - 86400]);
    t($state('a', $V['c']) === 'gone' && (int)$db->query('SELECT COUNT(*) FROM chat_wait')->fetchColumn() === 0, 'Ablauf nach 30 Tagen: Eintrag gelöscht');

    // 8) blob_del: nur Besitzer löscht den Chiffretext sofort
    $id = call('blob_put', ['token' => $tok['a'], 'data' => base64_encode(random_bytes(200)), 'allow' => [$V['b']]])['id'] ?? '';
    t(strpos((string)(call('blob_del', ['token' => $tok['b'], 'id' => $id])['error'] ?? ''), 'nicht gefunden') !== false, 'blob_del: Empfänger darf nicht löschen');
    t(strlen(call('blob_get', ['token' => $tok['b'], 'id' => $id], true)) === 200, 'Empfänger lädt Chiffretext');
    t(!empty(call('blob_del', ['token' => $tok['a'], 'id' => $id])['ok']) && !is_file(DATA_DIR . '/chatblobs/' . $id . '.bin'), 'blob_del: Absender löscht sofort');
    t(strpos((string)(call('blob_get', ['token' => $tok['b'], 'id' => $id])['error'] ?? ''), 'nicht gefunden') !== false, 'danach nicht mehr abrufbar');
    // 9) M4: Warte-Zustellung nur an Geräte des annehmenden GhostNode-Kontos
    $db->exec('DELETE FROM chat_wait'); $db->exec('DELETE FROM chat_wait_rate');
    $q1 = fn(string $sql, array $p) => (function () use ($db, $sql, $p) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; })();
    t((int)$q1('SELECT gn_uid FROM chat_devices WHERE device_id = ?', [$devB]) === $G['b'], 'Chat-Gerät merkt das GhostNode-Konto des Tokens');
    $oldTok = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, 0)')->execute([hash('sha256', $oldTok), $V['b'], 'Alt', time(), time()]);
    $devB0 = call('publish', ['token' => $oldTok] + pub(keys()))['device'] ?? '';
    t((int)$q1('SELECT gn_uid FROM chat_devices WHERE device_id = ?', [$devB0]) === 0, 'Gerät über altes Token: gn_uid 0');
    t(count(call('devices', ['token' => $tok['a'], 'uid' => $V['b']])['devices']) === 2, 'normaler Chat: alle Geräte');
    t(call('devices', ['token' => $tok['a'], 'uid' => $V['b'], 'wait' => 1])['devices'] === [] && call('bundles', ['token' => $tok['a'], 'uid' => $V['b'], 'wait' => 1])['bundles'] === [], 'wait=1 ohne Annahme: keine Geräte, keine Einmal-Schlüssel');
    $db->prepare("INSERT INTO chat_wait (from_uid, to_uid, state, acc_gn, created, expires, decided) VALUES (?, ?, 'ok', ?, ?, ?, ?)")->execute([$V['a'], $V['b'], $G['b'], time(), time() + 86400, time()]);
    $wd = call('devices', ['token' => $tok['a'], 'uid' => $V['b'], 'wait' => 1])['devices'];
    $wb = call('bundles', ['token' => $tok['a'], 'uid' => $V['b'], 'wait' => 1])['bundles'];
    t(array_column($wd, 'device') === [$devB] && array_column($wb, 'device') === [$devB], 'wait=1: nur das Gerät des annehmenden Kontos');
    $db->exec('DELETE FROM chat_devices WHERE device_id = ' . $db->quote($devB));
    t($state('a', $V['b']) === 'wait', 'nur altes Gerät übrig → nicht „bereit“');
    $devB = call('publish', ['token' => $tok['b']] + pub(keys()))['device'] ?? '';
    t($state('a', $V['b']) === 'ready', 'Gerät des annehmenden Kontos → bereit');
    vrc_nexus_revoke_gn($G['b'], $V['b']);
    t((int)$q1('SELECT COUNT(*) FROM chat_devices WHERE device_id = ?', [$devB]) === 0 && (int)$q1('SELECT COUNT(*) FROM chat_devices WHERE device_id = ?', [$devB0]) === 1, 'Widerruf der GhostNode-Verbindung entfernt dessen Chat-Geräte (alte bleiben)');
    // 10) N1: Chiffretext nach 30 Tagen nie mehr ausgeliefert; Aufräumen per Aufgabe (abgelaufene Daten direkt angelegt, Wirkung geprüft)
    $id = call('blob_put', ['token' => $tok['a'], 'data' => base64_encode(random_bytes(100)), 'allow' => [$V['c']]])['id'] ?? '';
    $db->prepare('UPDATE chat_blobs SET created = ? WHERE id = ?')->execute([time() - 31 * 86400, $id]);
    t(strpos((string)(call('blob_get', ['token' => $tok['c'], 'id' => $id])['error'] ?? ''), 'nicht gefunden') !== false, 'blob_get: älter als 30 Tage → nicht mehr ausgeliefert');
    @mkdir(DATA_DIR . '/chatblobs', 0700, true);
    $old = bin2hex(random_bytes(16)); $new = bin2hex(random_bytes(16));
    foreach ([[$old, time() - 31 * 86400], [$new, time()]] as [$bid, $at]) {
        file_put_contents(DATA_DIR . '/chatblobs/' . $bid . '.bin', 'x');
        $db->prepare('INSERT INTO chat_blobs (id, owner, allow, size, created) VALUES (?, ?, ?, 1, ?)')->execute([$bid, $V['a'], $V['a'], $at]);
    }
    $db->prepare("INSERT INTO chat_wait (from_uid, to_uid, state, acc_gn, created, expires, decided) VALUES (?, ?, 'wait', 0, ?, ?, 0)")->execute([$V['m'], $V['c'], time() - 40 * 86400, time() - 10]);
    cw_cron();
    t(!is_file(DATA_DIR . '/chatblobs/' . $old . '.bin') && (int)$q1('SELECT COUNT(*) FROM chat_blobs WHERE id = ?', [$old]) === 0
        && is_file(DATA_DIR . '/chatblobs/' . $new . '.bin') && (int)$q1('SELECT COUNT(*) FROM chat_blobs WHERE id = ?', [$new]) === 1
        && (int)$q1('SELECT COUNT(*) FROM chat_wait WHERE expires < ?', [time()]) === 0, 'Aufgabe „nexuschat“ räumt Abgelaufenes auf, Neues bleibt');
    t(isset(TASKS['nexuschat']) && strpos(TASKS['nexuschat'][2], '18+') === false, 'eigene Aufgabe (nicht in der 18+-Aufgabe)');
    // Tageszähler atomar: genau $max mal frei, dann gesperrt
    $db->exec('DELETE FROM chat_wait_rate');
    $hits = []; for ($i = 0; $i < 4; $i++) $hits[] = cw_day_over($db, 'test|x', 3);
    t($hits === [false, false, false, true] && (int)$q1('SELECT n FROM chat_wait_rate WHERE k = ?', ['test|x']) === 3, 'cw_day_over: zählt bis zum Limit, dann gesperrt');
    $db->prepare('UPDATE chat_wait_rate SET day = day - 1 WHERE k = ?')->execute(['test|x']);
    t(cw_day_over($db, 'test|x', 3) === false && (int)$q1('SELECT n FROM chat_wait_rate WHERE k = ?', ['test|x']) === 1, 'cw_day_over: neuer Tag beginnt bei 1');

    // 10b) O1: Zurückziehen sieht für den Absender gleich aus – offener Eintrag und Grabstein (abgelehnt)
    $db->exec('DELETE FROM chat_wait'); $db->exec('DELETE FROM chat_wait_rate');
    $X = 'usr_' . 'f0f0f0f0' . '-1111-2222-3333-' . substr($tag . '000000000000', 0, 12);   // ohne Nexus, reagiert nie
    $rate = fn() => (int)$q1('SELECT n FROM chat_wait_rate WHERE k = ?', ['cw|' . $V['a']]);
    $open = fn() => (int)$q1('SELECT COUNT(*) FROM chat_wait WHERE from_uid = ? AND expires > ? AND sender_dropped = 0', [$V['a'], time()]);
    call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => $X]);
    call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => $V['c']]);
    call('wait_answer', ['token' => $tok['c'], 'from' => $V['a'], 'answer' => 'decline']);
    $ex = cw_export($V['a']);
    $sent = array_column($ex['waiting_sent'], 'state', 'to_uid'); ksort($sent); $want = [$X => 'wait', $V['c'] => 'wait']; ksort($want);
    t($sent === $want, 'O2 Export: abgelehnt erscheint als „wait“');
    $db->prepare('UPDATE chat_wait SET created = created - 100, expires = expires - 100 WHERE from_uid = ?')->execute([$V['a']]);   // alter Ablauf, damit „neu gesetzt“ sichtbar ist
    $res = [];
    foreach (['wait' => $X, 'no' => $V['c']] as $k => $to) {
        $o0 = $open();
        $c = call('wait_cancel', ['token' => $tok['a'], 'to' => $to]);
        $st = $state('a', $to); $o1 = $open(); $r0 = $rate();
        $p = call('wait_put', ['token' => $tok['a'], 'device' => $devA, 'to' => $to]);
        $res[$k] = ['cancel' => $c, 'status' => $st, 'open_drop' => $o0 - $o1, 'keys' => array_keys($p), 'exp_new' => abs((int)($p['expires'] ?? 0) - (time() + CW_TTL)) <= 5, 'rate' => $rate() - $r0, 'open_back' => $open() - $o1];
    }
    t($res['wait'] === $res['no'], 'O1: zurückziehen → Stand → neu anfragen: identisch für offenen Eintrag und Grabstein ' . json_encode($res));
    t($res['no']['status'] === 'gone' && $res['no']['exp_new'] && $res['no']['rate'] === 1, 'O1: Grabstein nach Zurückziehen „weg“, neuer Ablauf, Tageskontingent verbraucht');
    t((string)$q1('SELECT state FROM chat_wait WHERE from_uid = ? AND to_uid = ?', [$V['a'], $V['c']]) === 'no' && call('wait_inbox', ['token' => $tok['c']])['items'] === [], 'O1: Grabstein bleibt abgelehnt – keine neue Anfrage beim Empfänger');
    call('wait_cancel', ['token' => $tok['a'], 'to' => $V['c']]);
    t(!in_array($V['c'], array_column(cw_export($V['a'])['waiting_sent'], 'to_uid'), true) && count(cw_export($V['c'])['waiting_received']) === 1, 'O2 Export: zurückgezogener Grabstein fehlt beim Absender, Empfänger-Sicht unverändert');
    // 11) N5: Export + Löschen
    $ex = cw_export($V['a']);
    t(isset($ex['waiting_sent'], $ex['waiting_received'], $ex['blocked']) && count($ex['waiting_sent']) >= 1 && strpos(json_encode($ex), 'body') === false, 'Export: Warte-Einträge (ohne Inhalt) + Blockliste');
    cw_delete_vrc($V['b']);
    t((int)$q1('SELECT COUNT(*) FROM chat_wait WHERE from_uid = ? OR to_uid = ?', [$V['b'], $V['b']]) === 0 && (int)$q1('SELECT COUNT(*) FROM chat_blocks WHERE owner = ?', [$V['b']]) === 0, 'Konto-Löschung: Warte-Einträge + eigene Blockliste weg');
} finally {
    proc_terminate($proc); proc_close($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log') . "\n";
    if (db_is_mysql()) { foreach ($TB as $tb) $db->exec('DELETE FROM ' . $tb); $vdb->exec('DELETE FROM accounts'); }
}
echo ($fails ? "FEHLER: $fails von $n\n" : "Alle $n Tests bestanden\n");
exit($fails ? 1 : 0);
