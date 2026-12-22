<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostVoice Anwesenheit und Befehle (inc/modules/gcvoicelive.php) und der Abgleich mit allen Anwesenden.
 * Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten, Test-Schlüssel.
 *   php tools/tests/gcvoicelive_test.php      (SQLite)      php tools/ci/my.php tools/tests/gcvoicelive_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnvl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
foreach (['GN_VOICE_AUTH_SECRET' => 'test-auth-' . bin2hex(random_bytes(24)), 'GN_VOICE_HOST' => 'voice.test.invalid', 'GN_VOICE_KEYS_FILE' => $tmp . '/none.json'] as $k => $v) putenv("$k=$v");
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/voice.php';
require_once $root . '/inc/modules/gcvoicelive.php';
ob_end_flush();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
vo_schema();
$db = site_db();
$rows = fn(string $sql) => $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$ts = time() - 100;
$live = function (array $in = []) use (&$ts): array { return vo_sync_post(['op' => 'live'] + $in, ++$ts); };
$u = fn(int $uid, int $session, array $more = []) => $more + ['session' => $session, 'uid' => $uid, 'ch' => 0, 'client' => 'app', 'mute' => false, 'deaf' => false];
$chan = function (string $name, int $mid, int $archived = 0) use ($db): int {
    $db->prepare("INSERT INTO voice_channels (name, kind, mumble_id, archived) VALUES (?, 'manual', ?, ?)")->execute([$name, $mid, $archived]);
    return (int)$db->lastInsertId();
};
$lobby = $chan('Lobby', 3); $old = $chan('Alt', 4, 1);

// ---------- Anwesenheit ----------
$r = $live(['users' => [$u(11, 5, ['ch' => 3, 'client' => 'web', 'mute' => true]), $u(12, 6, ['ch' => 99, 'client' => 'mumble', 'deaf' => true])]]);
$p = gv_presence();
t($r === ['ok' => true, 'cmds' => []] && array_keys($p) === [11, 12], 'Meldung angenommen, zwei Anwesende (' . $engine . ')');
t($p[11]['channel_id'] === $lobby && $p[11]['client'] === 'web' && $p[11]['muted'] === 1 && $p[12]['channel_id'] === 0 && $p[12]['deaf'] === 1, 'Mumble-Kanal → voice_channels.id, unbekannt → 0');
$db->exec('UPDATE voice_presence SET since = since - 500, seen = seen - 20');
$since = gv_presence()[11]['since'];
$live();
t(gv_presence()[11]['since'] === $since && gv_presence()[11]['seen'] < time() - 10, 'ohne „users“: unverändert');
$live(['users' => [$u(11, 5, ['ch' => 3]), $u(12, 9)]]);
$p = gv_presence();
t($p[11]['since'] === $since && $p[11]['seen'] >= time() - 5 && $p[12]['session'] === 9 && $p[12]['since'] >= time() - 5, 'gleiche Sitzung behält „since“, neue Sitzung beginnt neu');
$live(['users' => [$u(11, 20, ['client' => 'mumble']), $u(11, 5), $u(12, 9)]]);
t(count($rows('SELECT * FROM voice_presence')) === 2 && gv_presence()[11]['session'] === 20, 'Sitzungswechsel in einer Meldung: eine Zeile, die neueste Sitzung');
$bad = ['x', 1, null, [], $u(0, 1), $u(5, 0), $u(5, 1, ['ch' => -1]), $u(5, 1, ['ch' => '3']), ['uid' => '5'] + $u(5, 1), $u(5, 1, ['client' => 'bot']), $u(5, 1, ['mute' => 1]),
    $u(5, 1, ['deaf' => null]), $u(2147483648, 1), $u(5, 4294967296), ['session' => 1, 'uid' => 5]];
$r = $live(['users' => array_merge($bad, [$u(13, 1)])]);
t($r['ok'] && array_keys(gv_presence()) === [13], 'Müll wird einzeln verworfen, der gültige Eintrag bleibt');
$live(['users' => []]);
t($rows('SELECT * FROM voice_presence') === [], 'leere Liste: niemand da');

// ---------- Reihenfolge und Wiederholung ----------
$live(['users' => [$u(11, 1)]]);
$cmd = function (string $action, int $uid, int $session = 0, int $ch = 0, string $reason = 'Grund', ?int $created = null) use ($db): int {
    $db->prepare('INSERT INTO voice_commands (created, by_id, action, user_id, session, channel_id, reason) VALUES (?, 1, ?, ?, ?, ?, ?)')->execute([$created ?? time(), $action, $uid, $session, $ch, $reason]);
    return (int)$db->lastInsertId();
};
$state = function (int $id) use ($db): string { $st = $db->prepare('SELECT state, result FROM voice_commands WHERE id = ?'); $st->execute([$id]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); return $r['state'] . ($r['result'] !== '' ? ':' . $r['result'] : ''); };
$k = $cmd('kick', 11, 1);
foreach ([$ts, $ts - 30, 0, -5] as $stale) {
    $r = vo_sync_post(['op' => 'live', 'users' => [$u(99, 1)]], $stale);
    t($r === ['ok' => false, 'cmds' => []] && array_keys(gv_presence()) === [11] && $state($k) === 'new', 'nicht neuer (' . ($stale - $ts) . '): nichts gespeichert, kein Befehl verbraucht');
}
$db->prepare("UPDATE voice_settings SET v = ? WHERE k = 'live_ts'")->execute([sprintf('%012d', time() + 5000)]);
$ts = time() - 50;
t($live()['ok'] === true, 'gespeicherte Zeit weit in der Zukunft (Uhr zurückgestellt) blockiert nicht');

// ---------- Befehle ----------
$db->exec('DELETE FROM voice_commands');
$k = $cmd('kick', 11, 1, 0, 'Zu laut'); $m = $cmd('move', 11, 0, $lobby); $x = $cmd('mute', 12, 4);
$gone = $cmd('move', 11, 0, $old); $junk = $cmd('format', 11); $nobody = $cmd('kick', 0); $late = $cmd('kick', 11, 0, 0, 'x', time() - GV_COMMAND_TTL - 5);
$r = $live();
t($r['cmds'] === [['id' => $k, 'action' => 'kick', 'uid' => 11, 'session' => 1, 'text' => 'Zu laut'],
    ['id' => $m, 'action' => 'move', 'uid' => 11, 'session' => 0, 'text' => 'Grund', 'ch' => 3],
    ['id' => $x, 'action' => 'mute', 'uid' => 12, 'session' => 4, 'text' => 'Grund']], 'Ausgabe in Reihenfolge, move mit Mumble-Kanal-ID');
t($state($gone) === 'failed:channel' && $state($junk) === 'failed:unknown' && $state($nobody) === 'failed:unknown' && $state($late) === 'expired', 'archivierter Zielkanal, unbekannte Aktion, ohne Konto, abgelaufen: nie ausgegeben');
t($live()['cmds'] === [] && $state($k) === 'sent', 'jeder Befehl nur einmal');
$live(['done' => [['id' => $k, 'ok' => true], ['id' => $m, 'ok' => false, 'err' => 'web'], ['id' => $x, 'ok' => false, 'err' => 'Name <b>'], ['id' => $late, 'ok' => true], 'x', ['id' => '1', 'ok' => true]]]);
t($state($k) === 'done' && $state($m) === 'failed:web' && $state($x) === 'failed:error' && $state($late) === 'expired', 'Bestätigungen: nur ausgegebene Befehle, Ergebnis nur als bekanntes Kürzel');
$live(['done' => [['id' => $k, 'ok' => false, 'err' => 'gone']]]);
t($state($k) === 'done', 'wiederholte Bestätigung ändert nichts');
$a = $cmd('kick', 11); $b = $cmd('kick', 11); $live();
$db->prepare('UPDATE voice_commands SET done_at = done_at - ? WHERE id IN (?, ?)')->execute([GV_CONFIRM + 5, $a, $b]);
$r = $live(['done' => [['id' => $a, 'ok' => true]]]);
t($state($a) === 'done' && $state($b) === 'failed:no_confirm' && $r['cmds'] === [], 'ohne Bestätigung nach 30 s „failed“, nie erneut gesendet; rechtzeitig gemeldet zählt');
$db->exec('DELETE FROM voice_commands');
for ($i = 0; $i < GV_BATCH + 3; $i++) $cmd('mute', 11);
t(count($live()['cmds']) === GV_BATCH && count($live()['cmds']) === 3, 'höchstens ' . GV_BATCH . ' je Antwort, Rest folgt');
$db->exec('DELETE FROM voice_commands');
$o = $cmd('kick', 11, 0, 0, 'x', time() - GV_COMMAND_TTL - 5); gv_care();
t($state($o) === 'expired', 'Aufräumen schließt offene Befehle auch ohne Sprachdienst');

// ---------- gleichzeitige Meldungen ----------
$boot = '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); ' . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . '; ' : '')
    . '$_SERVER["REMOTE_ADDR"] = "127.0.0.1"; chdir(' . var_export($root, true) . '); ';
file_put_contents($tmp . '/race.php', $boot . 'require "inc/core/pages.php"; require_once "inc/modules/gcvoicelive.php"; gv_db();'
    . ' while (microtime(true) < (float)$argv[1]) usleep(50);'
    . ' try { $r = gv_live(["op" => "live", "ts" => (int)$argv[2], "users" => [["session" => (int)$argv[3], "uid" => 11, "ch" => 0, "client" => "app", "mute" => false, "deaf" => false],'
    . ' ["session" => (int)$argv[3], "uid" => 100 + (int)$argv[3], "ch" => 0, "client" => "app", "mute" => false, "deaf" => false]]]);'
    . ' echo json_encode([$r["ok"], array_column($r["cmds"], "id")]); } catch (Throwable $e) { echo $e->getMessage(); }');
$race = function (array $stamps) use ($tmp): array {
    $at = (string)(microtime(true) + 1); $ps = [];
    foreach ($stamps as $i => $stamp) $ps[$i] = [proc_open([PHP_BINARY, $tmp . '/race.php', $at, (string)$stamp, (string)($i + 1)], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pp), $pp[1]];
    return array_map(function ($p) { $o = stream_get_contents($p[1]); fclose($p[1]); proc_close($p[0]); return json_decode($o, true) ?? $o; }, $ps);
};
$ids = []; for ($i = 0; $i < 20; $i++) $ids[] = $cmd('mute', 11);
$res = $race(array_fill(0, 8, $ts += 10));
$won = array_keys(array_filter($res, fn($r) => is_array($r) && $r[0] === true));
t(count($won) === 1 && count(array_filter($res, 'is_array')) === 8 && $res[$won[0]][1] === $ids, 'acht gleichzeitige Meldungen mit gleicher Zeit: genau eine zählt, Befehle einmal' . (count($won) === 1 ? '' : ': ' . json_encode($res)));
t(count($rows('SELECT * FROM voice_presence')) === 2 && isset(gv_presence()[101 + $won[0]]), 'gespeichert ist genau deren Stand');
$db->exec('DELETE FROM voice_commands');
$ids = []; for ($i = 0; $i < 20; $i++) $ids[] = $cmd('mute', 11);
$res = $race(range($ts + 1, $ts + 8)); $ts += 8;
$got = array_merge(...array_map(fn($r) => is_array($r) ? $r[1] : [], array_values($res)));
t(count(array_filter($res, 'is_array')) === 8 && $got === $ids && isset(gv_presence()[108]) && count(gv_presence()) === 2, 'verschiedene Zeiten durcheinander: neueste Meldung bleibt, kein Befehl doppelt' . (isset(gv_presence()[108]) ? '' : ': ' . json_encode($res)));

// ---------- Abgleich: alle Anwesenden ----------
auth_create('vlowner' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Owner');
$long = auth_create('vll' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Lang');
$banned = auth_create('vlb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Bann');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$banned]);
$token = fn(int $uid, int $created) => $db->prepare('INSERT INTO voice_tokens (jti_hash, user_id, created, expires) VALUES (?, ?, ?, ?)')->execute([bin2hex(random_bytes(16)), $uid, $created, $created + 120]);
$token($long, time() - 90000); $token($banned, time() - 90000);
$sync = fn(): array => array_column(vo_sync_export()['users'], 'active', 'uid');
$live(['users' => []]);
t($sync() === [], 'niemand verbunden, Token älter als 24 h: nicht im Abgleich');
$live(['users' => [$u($long, 1), $u($banned, 2), $u(987654, 3)]]);
t($sync() === [$long => true, $banned => false, 987654 => false], 'Verbundene bleiben im Abgleich; gesperrt und gelöscht = inaktiv');
$token($long, time());
t(count(vo_sync_export()['users']) === 3, 'keine Person doppelt');
$db->exec('UPDATE voice_presence SET seen = seen - ' . (GV_STALE + 5));
t($sync() === [$long => true], 'veraltete Anwesenheit zählt nicht');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
