<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests Chat-Paket 1 (inc/modules/chatevents.php, docs/chat-events.md): flüchtige Ereignisse („schreibt gerade …“), Erwähnungs-Hinweise ohne Inhalt,
 * Live-Anstupser ohne Inhalt, Selbst-Chat (Fehler „An dich selbst geht nicht.“) – nur Testdaten.
 *   php tools/tests/chatevents_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/chatevents_test.php (gegen ein lokales Test-MySQL/MariaDB)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port) mit nexuschat.php. NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnchev-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/auth.php';
require $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/chatwait.php';
require_once $root . '/inc/modules/chatevents.php';
require_once $root . '/inc/modules/nexus_push.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = nx_db(); $vdb = vrc_db();
$TB = ['chat_devices', 'chat_opks', 'chat_sig_opks', 'chat_kyber_keys', 'chat_inbox', 'chat_blobs', 'chat_wait', 'chat_blocks', 'chat_wait_rate', 'chat_eph', 'chat_mentions', 'nexus_accounts', 'nexus_devices'];
if (db_is_mysql()) { foreach ($TB as $tb) $db->exec('DELETE FROM ' . $tb); $vdb->exec('DELETE FROM accounts'); }
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 27, 'Migration: Schema-Version ≥ 27 (' . $engine . ')');
t(in_array('chat_eph', db_tables($db), true) && in_array('chat_mentions', db_tables($db), true), 'Migration: Tabellen chat_eph + chat_mentions');
t(!array_intersect(['text', 'conv', 'group_id', 'room'], db_columns($db, 'chat_mentions')), 'chat_mentions hat keine Inhalts-/Gruppen-Spalte');
t(in_array('expires', db_columns($db, 'chat_eph'), true), 'chat_eph läuft ab (expires)');

// ---------- Testkonten ----------
$tag = bin2hex(random_bytes(3));
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, 0, 12);
$V = ['a' => $vid('a'), 'b' => $vid('b'), 'c' => $vid('c'), 'd' => $vid('d')];
$tok = [];
foreach ($V as $k => $id) {
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$id, 'Test ' . $k, time(), time()]);
    $tok[$k] = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, 0)')->execute([hash('sha256', $tok[$k]), $id, 'Test', time(), time()]);
}

file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$live = $tmp . '/live.json';
$router = $tmp . '/router.php';
// Live-Anstupser im Testserver mitschreiben (statt an den Live-Dienst)
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' $GLOBALS["__ch_live_log"] = []; register_shutdown_function(function () { if ($GLOBALS["__ch_live_log"]) file_put_contents(' . var_export($live, true) . ', json_encode($GLOBALS["__ch_live_log"]) . "\n", FILE_APPEND | LOCK_EX); });'
    . ' chdir(' . var_export($root, true) . '); require "nexuschat.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function call(string $a, array $body) {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . '/nexuschat.php?a=' . $a);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 20]);
    $r = (string)curl_exec($ch); curl_close($ch);
    $d = json_decode($r, true);
    return is_array($d) ? $d : ['error' => 'kein JSON: ' . substr($r, 0, 200)];
}
function keys(): array { $sig = sodium_crypto_sign_keypair(); return ['sk' => sodium_crypto_sign_secretkey($sig), 'iks' => sodium_crypto_sign_publickey($sig), 'ikd' => random_bytes(32), 'spk' => random_bytes(32)]; }
function pub(array $k): array {
    return ['ik_dh' => base64_encode($k['ikd']), 'ik_sig' => base64_encode($k['iks']),
        'spk' => ['id' => 1, 'pub' => base64_encode($k['spk']), 'sig' => base64_encode(sodium_crypto_sign_detached('spk' . $k['spk'] . $k['ikd'], $k['sk']))], 'opks' => [['id' => 1, 'pub' => base64_encode(random_bytes(32))]]];
}
$liveLog = function () use ($live) { $o = []; foreach (file_exists($live) ? file($live, FILE_IGNORE_NEW_LINES) : [] as $l) $o = array_merge($o, (array)json_decode($l, true)); @unlink($live); return $o; };
$q1 = fn(string $sql, array $p) => (function () use ($db, $sql, $p) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; })();

try {
    $dev = [];
    foreach (['a', 'b', 'c', 'd'] as $k) $dev[$k] = call('publish', ['token' => $tok[$k]] + pub(keys()))['device'] ?? '';
    t(!in_array('', $dev, true), 'Chat-Geräte angemeldet');
    $liveLog();

    // 0) Selbst-Chat (Fehler „An dich selbst geht nicht.“): auch in anderer Schreibweise abgelehnt – der Server legt keinen Eintrag an
    foreach ([$V['a'], strtoupper($V['a'])] as $self) t(strpos((string)(call('wait_put', ['token' => $tok['a'], 'device' => $dev['a'], 'to' => $self])['error'] ?? ''), 'selbst') !== false, 'wait_put an die eigene ID (' . ($self === $V['a'] ? 'klein' : 'GROSS') . ') abgelehnt');
    t((int)$q1('SELECT COUNT(*) FROM chat_wait WHERE from_uid = ?', [$V['a']]) === 0, 'kein Warte-Eintrag an sich selbst');

    // 1) normale Nachricht: Briefkasten wie bisher, Live-Anstupser nur mit Art (kein Inhalt), fetch liefert eph = []
    $r = call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['b'], 'dev' => $dev['b'], 'body' => 'CT-normal']]]);
    t(($r['ok'] ?? 0) === 1, 'send normal: ok');
    $ll = $liveLog();
    t(count($ll) === 1 && $ll[0]['kind'] === 'chat' && $ll[0]['box'] === tb_hash($V['b']) && strpos(json_encode($ll), 'CT-normal') === false, 'Live-Dienst: nur Briefkasten + Art „chat“, kein Inhalt');
    $f = call('fetch', ['token' => $tok['b'], 'device' => $dev['b']]);
    t(count($f['msgs'] ?? []) === 1 && ($f['eph'] ?? null) === [], 'fetch: Nachricht + leere eph-Liste (alte Clients ignorieren das Feld)');
    call('ack', ['token' => $tok['b'], 'device' => $dev['b'], 'ids' => array_column($f['msgs'], 'id')]);

    // 2) flüchtig: nicht im Briefkasten, einmal ausgeliefert, danach weg
    $r = call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['b'], 'dev' => $dev['b'], 'body' => 'CT-typing', 'eph' => 1]]]);
    t(($r['ok'] ?? 0) === 1, 'send eph: ok');
    t((int)$q1('SELECT COUNT(*) FROM chat_inbox WHERE body = ?', ['CT-typing']) === 0, 'eph: nie im 30-Tage-Briefkasten');
    t((int)$q1('SELECT expires - created FROM chat_eph WHERE to_device = ?', [$dev['b']]) === CH_EPH_TTL, 'eph: läuft nach ' . CH_EPH_TTL . ' s ab');
    $ll = $liveLog();
    t(count($ll) === 1 && $ll[0]['kind'] === 'chat_typing', 'Live-Dienst: Art „chat_typing“');
    $f = call('fetch', ['token' => $tok['b'], 'device' => $dev['b']]);
    t(($f['msgs'] ?? null) === [] && count($f['eph'] ?? []) === 1 && $f['eph'][0]['body'] === 'CT-typing' && $f['eph'][0]['from'] === $V['a'] && $f['eph'][0]['from_dev'] === $dev['a'], 'fetch: eph mit Absender, kein Eintrag in msgs');
    t((call('fetch', ['token' => $tok['b'], 'device' => $dev['b']])['eph'] ?? null) === [], 'eph: nur einmal ausgeliefert (danach gelöscht, kein ack nötig)');
    // nur an Online-Teilnehmer: Gerät von C lange nicht abgeholt → still verworfen (Antwort trotzdem ok)
    $db->prepare('UPDATE chat_devices SET last_seen = ? WHERE device_id = ?')->execute([time() - CH_EPH_ONLINE - 30, $dev['c']]);
    $r = call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['c'], 'dev' => $dev['c'], 'body' => 'CT-off', 'eph' => 1]]]);
    t(($r['ok'] ?? 0) === 1 && (int)$q1('SELECT COUNT(*) FROM chat_eph WHERE body = ?', ['CT-off']) === 0, 'eph an Offline-Gerät: still verworfen');
    t($liveLog() === [], 'kein Live-Anstupser für verworfene eph');
    // zu groß → verworfen; abgelaufen → nicht mehr ausgeliefert
    call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['b'], 'dev' => $dev['b'], 'body' => str_repeat('x', CH_EPH_MAX_BODY + 1), 'eph' => 1]]]);
    t((int)$q1('SELECT COUNT(*) FROM chat_eph WHERE to_device = ?', [$dev['b']]) === 0, 'eph > ' . CH_EPH_MAX_BODY . ' Byte: verworfen');
    call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['b'], 'dev' => $dev['b'], 'body' => 'CT-alt', 'eph' => 1]]]);
    $db->prepare('UPDATE chat_eph SET expires = ? WHERE body = ?')->execute([time() - 1, 'CT-alt']);
    t((call('fetch', ['token' => $tok['b'], 'device' => $dev['b']])['eph'] ?? null) === [], 'abgelaufenes eph wird nicht mehr ausgeliefert');
    ch_events_cleanup($db);
    t((int)$q1('SELECT COUNT(*) FROM chat_eph WHERE body = ?', ['CT-alt']) === 0, 'Aufräumen: abgelaufene eph gelöscht');
    // erfundenes Gerät → nichts
    $r = call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['b'], 'dev' => 'erfunden', 'body' => 'CT-x', 'eph' => 1]]]);
    t(($r['ok'] ?? -1) === 0, 'eph an erfundenes Gerät: nicht gezählt');
    $liveLog();

    // 3) Blockierung gilt auch für eph und Erwähnungen (still)
    call('block', ['token' => $tok['d'], 'uid' => $V['a'], 'on' => 1]);
    $r = call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['d'], 'dev' => $dev['d'], 'body' => 'CT-blk', 'eph' => 1], ['to' => $V['d'], 'dev' => $dev['d'], 'body' => 'CT-blk2', 'mention' => 1]]]);
    t(($r['ok'] ?? 0) === 2 && (int)$q1('SELECT COUNT(*) FROM chat_eph WHERE to_device = ?', [$dev['d']]) === 0 && (int)$q1('SELECT COUNT(*) FROM chat_mentions WHERE to_uid = ?', [$V['d']]) === 0, 'blockiert: eph und Erwähnung still verworfen (Antwort wie zugestellt)');
    t($liveLog() === [], 'blockiert: kein Live-Anstupser');

    // 4) Erwähnungen: nur Empfänger dieser Nachricht, ohne Inhalt, je Paar einmal in 10 min, nie an sich selbst
    $r = call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [
        ['to' => $V['b'], 'dev' => $dev['b'], 'body' => 'CT-grp-b', 'mention' => 1],
        ['to' => $V['c'], 'dev' => $dev['c'], 'body' => 'CT-grp-c'],
        ['to' => $V['a'], 'dev' => $dev['a'], 'body' => 'CT-sync', 'mention' => 1],   // eigene Kopie (Abgleich) – nie ein Hinweis an mich
    ]]);
    t(($r['ok'] ?? 0) === 3, 'Gruppen-Nachricht an B und C + eigene Kopie: zugestellt');
    t((int)$q1('SELECT COUNT(*) FROM chat_mentions WHERE to_uid = ? AND from_uid = ?', [$V['b'], $V['a']]) === 1, 'Erwähnung von B vorgemerkt');
    t((int)$q1('SELECT COUNT(*) FROM chat_mentions WHERE to_uid IN (?, ?)', [$V['c'], $V['a']]) === 0, 'keine Erwähnung für C (nicht erwähnt) und nie an sich selbst');
    call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['b'], 'dev' => $dev['b'], 'body' => 'CT-grp-b2', 'mention' => 1]]]);
    t((int)$q1('SELECT COUNT(*) FROM chat_mentions WHERE to_uid = ?', [$V['b']]) === 1, 'gleiches Paar innerhalb 10 min: nur ein Hinweis');
    call('send', ['token' => $tok['c'], 'device' => $dev['c'], 'msgs' => [['to' => $V['b'], 'dev' => 'erfunden', 'body' => 'CT-fake', 'mention' => 1]]]);
    t((int)$q1('SELECT COUNT(*) FROM chat_mentions WHERE from_uid = ?', [$V['c']]) === 0, 'Erwähnung ohne echte Zustellung (erfundenes Gerät): kein Hinweis');
    $ll = $liveLog();
    t(!array_filter($ll, fn($x) => $x['uid'] === $V['a']) && count(array_filter($ll, fn($x) => $x['kind'] === 'chat')) === 3, 'Live-Anstupser nur an Empfänger, nie an mich selbst');
    // Push-Meldung: ohne Inhalt, ohne Gruppe, einmal
    $pm = ch_mention_push($db, strtoupper($V['b']));
    t(count($pm) === 1 && strpos($pm[0]['body'], 'Test a') !== false && strpos(json_encode($pm, JSON_UNESCAPED_UNICODE), 'CT-') === false && $pm[0]['url'] === 'nexus.php', 'Push: „Test a hat dich … erwähnt“ – ohne Inhalt');
    t(ch_mention_push($db, $V['b']) === [], 'Push: jede Erwähnung nur einmal');
    // inzwischen blockiert → keine Meldung
    $db->prepare('UPDATE chat_mentions SET created = created - 700')->execute();
    call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['b'], 'dev' => $dev['b'], 'body' => 'CT-grp-b3', 'mention' => 1]]]);
    call('block', ['token' => $tok['b'], 'uid' => $V['a'], 'on' => 1]);
    t(ch_mention_push($db, $V['b']) === [], 'Push: Absender inzwischen blockiert → keine Meldung');
    call('block', ['token' => $tok['b'], 'uid' => $V['a'], 'on' => 0]);

    // 5) Push-Einstellung „@Erwähnungen“: Standard an, abschaltbar
    t(NX_PUSH_DEFAULTS['mentions'] === true, 'Push-Einstellung „mentions“ standardmäßig an');
    $p = nx_push_save_prefs(999999, ['watch' => 1, 'mentions' => '']);
    t($p['mentions'] === false && nx_push_prefs(999999)['mentions'] === false, 'Push-Einstellung „mentions“ abschaltbar');
    set_setting('push_prefs_999999', '');

    // 6) Export + Löschen + Aufräumen
    $ex = cw_export($V['b']);
    t(isset($ex['mentions_received']) && count($ex['mentions_received']) >= 1 && strpos(json_encode($ex), 'CT-') === false, 'Export: Erwähnungs-Hinweise (ohne Inhalt)');
    $db->prepare('UPDATE chat_mentions SET created = ? WHERE to_uid = ?')->execute([time() - CH_MENTION_KEEP - 5, $V['b']]);
    ch_events_cleanup($db);
    t((int)$q1('SELECT COUNT(*) FROM chat_mentions WHERE to_uid = ?', [$V['b']]) === 0, 'Aufräumen: Erwähnungs-Hinweise nach 7 Tagen weg');
    ch_mention_note($db, $V['c'], $V['a']);
    cw_delete_vrc($V['a']);
    t((int)$q1('SELECT COUNT(*) FROM chat_mentions WHERE from_uid = ? OR to_uid = ?', [$V['a'], $V['a']]) === 0, 'Konto-Löschung: Erwähnungs-Hinweise weg');
    // Gerät entfernen löscht wartende eph
    call('send', ['token' => $tok['a'], 'device' => $dev['a'], 'msgs' => [['to' => $V['b'], 'dev' => $dev['b'], 'body' => 'CT-rm', 'eph' => 1]]]);
    call('remove', ['token' => $tok['b'], 'device' => $dev['b']]);
    t((int)$q1('SELECT COUNT(*) FROM chat_eph WHERE to_device = ?', [$dev['b']]) === 0, 'Gerät entfernt: wartende eph weg');

    // 7) Grenze für flüchtige Ereignisse (still): je Minute höchstens CH_EPH_RATE Aufrufe (je Aufruf ohnehin ≤ 50 Einträge)
    $dev['b'] = call('publish', ['token' => $tok['b']] + pub(keys()))['device'] ?? '';
    call('send', ['token' => $tok['c'], 'device' => $dev['c'], 'msgs' => array_fill(0, 50, ['to' => $V['b'], 'dev' => $dev['b'], 'body' => 'CT-flood', 'eph' => 1])]);
    t((int)$q1('SELECT COUNT(*) FROM chat_eph WHERE body = ?', ['CT-flood']) === 50, 'eph: 50 in einem Aufruf (Gruppe) gehen durch');
    // Die Bremse (nw_rate_over) zählt je Uhr-Minute: wechselt die Minute mitten in der Reihe, gehen bis zu CH_EPH_RATE + 3 durch → mit leerem Zähler wiederholen
    do {
        foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f);
        $db->prepare('DELETE FROM chat_eph WHERE body = ?')->execute(['CT-flood2']);
        $minute = intdiv(time(), 60);
        for ($i = 0; $i < CH_EPH_RATE + 3; $i++) call('send', ['token' => $tok['c'], 'device' => $dev['c'], 'msgs' => [['to' => $V['b'], 'dev' => $dev['b'], 'body' => 'CT-flood2', 'eph' => 1]]]);
    } while (intdiv(time(), 60) !== $minute);
    t((int)$q1('SELECT COUNT(*) FROM chat_eph WHERE body = ?', ['CT-flood2']) <= CH_EPH_RATE, 'eph: höchstens ' . CH_EPH_RATE . ' Aufrufe je Minute');
} finally {
    proc_terminate($proc); proc_close($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log') . "\n";
    if (db_is_mysql()) { foreach ($TB as $tb) $db->exec('DELETE FROM ' . $tb); $vdb->exec('DELETE FROM accounts'); }
}
echo ($fails ? "FEHLER: $fails von $n\n" : "Alle $n Tests bestanden\n");
exit($fails ? 1 : 0);
