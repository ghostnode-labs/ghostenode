<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostVoice-Grundlage (V0) – Schema 1 → 2, gcvoice.php (Aufräumen, Export, Sperre), Weiterleitung von voice/sync „live“.
 * Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten, Test-Schlüssel, eingebauter PHP-Server.
 *   php tools/tests/gcvoice_test.php      (SQLite)      php tools/ci/my.php tools/tests/gcvoice_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngv-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
mkdir($tmp . '/mod');
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$AUTH = 'test-auth-' . bin2hex(random_bytes(24));
$SYNC = 'test-sync-' . bin2hex(random_bytes(24));
foreach (['GN_VOICE_AUTH_SECRET' => $AUTH, 'GN_VOICE_SYNC_SECRET' => $SYNC, 'GN_VOICE_HOST' => 'voice.test.invalid', 'GN_VOICE_KEYS_FILE' => $tmp . '/none.json'] as $k => $v) putenv("$k=$v");
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/tasks.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/voice.php';
require_once $root . '/inc/modules/gchooks.php';
require_once $root . '/inc/modules/konto_loeschen.php';
ob_end_flush();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); } catch (Throwable $e) { return $e->getMessage() ?: '!'; } return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
$count = function (PDO $d, string $sql, array $a = []): int { $st = $d->prepare($sql); $st->execute($a); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n; };

// ---------- 1. Stand Version 1 nachbauen, dann migrieren ----------
$db->exec("CREATE TABLE IF NOT EXISTS voice_settings (k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT '')");
$db->exec("CREATE TABLE IF NOT EXISTS voice_channels (id INTEGER PRIMARY KEY AUTOINCREMENT, mumble_id INTEGER NOT NULL DEFAULT -1, parent INTEGER NOT NULL DEFAULT 0,
    name TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'manual', ref TEXT NOT NULL DEFAULT '', auto INTEGER NOT NULL DEFAULT 0, custom INTEGER NOT NULL DEFAULT 0,
    see TEXT NOT NULL DEFAULT '[]', speak TEXT NOT NULL DEFAULT '[]', moderate TEXT NOT NULL DEFAULT '[]', adult INTEGER NOT NULL DEFAULT 0,
    position INTEGER NOT NULL DEFAULT 0, descr TEXT NOT NULL DEFAULT '', archived INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
$db->exec("CREATE TABLE IF NOT EXISTS voice_tokens (jti_hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, host TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0,
    expires INTEGER NOT NULL, used INTEGER NOT NULL DEFAULT 0, used_at INTEGER NOT NULL DEFAULT 0)");
$db->prepare("INSERT INTO voice_channels (name, kind, mumble_id) VALUES ('Alt', 'manual', 4)")->execute();
$oldCh = (int)$db->lastInsertId();
$db->prepare("INSERT INTO voice_tokens (jti_hash, user_id, expires) VALUES ('alt', 5, ?)")->execute([time() + 100]);
set_setting('voice_schema', '1');
cl_schema();
nc_db()->prepare("INSERT INTO club_events (club_id, title, starts, ends, created_by, created) VALUES (1, 'Alt', 1, 2, 'gn_1', 1)")->execute();

vo_schema();
t(VO_SCHEMA === '3' && setting('voice_schema') === '3', 'VO_SCHEMA 3 gemerkt (' . $engine . ')');
t(!array_diff(['src_channel', 'adult'], db_columns($db, 'voice_commands')) && !array_diff(['adult', 'gone'], db_columns($db, 'voice_locks')), 'Migration 3: Zusatzspalten der Sprach-Moderation');
t(!array_diff(['user_id', 'session', 'channel_id', 'client', 'muted', 'deaf', 'since', 'seen'], db_columns($db, 'voice_presence')), 'voice_presence');
t(!array_diff(['id', 'created', 'by_id', 'action', 'user_id', 'session', 'channel_id', 'reason', 'state', 'result', 'done_at'], db_columns($db, 'voice_commands')), 'voice_commands');
t(!array_diff(['user_id', 'until', 'reason', 'by_id', 'created'], db_columns($db, 'voice_locks')), 'voice_locks');
cl_db();   // Community-Teil legt clubs.php selbst an, nicht vo_schema()
t(!array_diff(['club_id', 'enabled', 'updated'], db_columns(nc_db(), 'club_voice'))
    && !array_diff(['id', 'club_id', 'name', 'speak', 'sort', 'created_by', 'created'], db_columns(nc_db(), 'club_voice_rooms')), 'club_voice, club_voice_rooms (Community-DB)');
t($count(nc_db(), "SELECT voice FROM club_events WHERE title = 'Alt'") === 0, 'club_events.voice, vorhandenes Event bleibt (0)');
t((vo_channel($oldCh)['name'] ?? '') === 'Alt' && vo_channel($oldCh)['mumble_id'] === 4 && $count($db, "SELECT COUNT(*) FROM voice_tokens WHERE jti_hash = 'alt'") === 1, 'vorhandene Kanäle und Sitzungen bleiben');

// zweiter Lauf in neuem Prozess (static $done) mit zurückgesetzten Merkern
set_setting('voice_schema', '1'); set_setting('clubs_voice', '0');
$boot = '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); ' . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . '; ' : '')
    . '$_SERVER["REMOTE_ADDR"] = "127.0.0.1"; chdir(' . var_export($root, true) . '); ';
file_put_contents($tmp . '/again.php', $boot . 'require "inc/core/pages.php"; require "inc/modules/voice.php"; vo_schema(); echo function_exists("cl_db") ? "clubs|" : ""; require_once "inc/modules/clubs.php"; cl_db(); echo setting("voice_schema"), "|", setting("clubs_voice");');
$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/again.php') . ' 2>&1');
t($out === '3|1', 'Migration wiederholbar, vo_schema() fasst die Community-DB nicht an' . ($out === '3|1' ? '' : ': ' . $out));
t($count($db, 'SELECT COUNT(*) FROM voice_channels') === 1 && $count(nc_db(), 'SELECT COUNT(*) FROM club_events') === 1, 'nach Wiederholung nichts doppelt/verloren');

// gleichzeitiger Umzug: mehrere Anfragen treffen auf Schema 1 ohne Community-Teil
set_setting('voice_schema', '1'); set_setting('clubs_voice', '0');
nc_db()->exec('ALTER TABLE club_events DROP COLUMN voice');
file_put_contents($tmp . '/race.php', $boot . 'require "inc/core/pages.php"; require_once "inc/modules/clubs.php"; require_once "inc/modules/voice.php"; site_db(); nc_db();'
    . ' while (microtime(true) < (float)$argv[1]) usleep(50); try { vo_schema(); cl_db(); echo "ok"; } catch (Throwable $e) { echo $e->getMessage(); }');
$at = (string)(microtime(true) + 1); $ps = [];
for ($i = 0; $i < 8; $i++) { $ps[$i] = [proc_open([PHP_BINARY, $tmp . '/race.php', $at], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pp), $pp[1]]; }
$res = array_map(function ($p) { $o = stream_get_contents($p[1]); fclose($p[1]); proc_close($p[0]); return $o; }, $ps);
t(array_unique($res) === ['ok'] && in_array('voice', db_columns(nc_db(), 'club_events'), true), 'acht gleichzeitige Umzüge ohne Fehler' . (array_unique($res) === ['ok'] ? '' : ': ' . implode(' | ', array_unique($res))));

// Community-DB gestört, Umzug steht noch aus: Sprach-Anmeldung und Abgleich laufen weiter (nur ohne Club-Rechte; im Abgleich
// steht das Konto dann als „stale“, damit eine Störung niemanden trennt)
if (!db_is_mysql()) {
    mkdir($tmp . '/kaputt/db', 0700, true);
    file_put_contents($tmp . '/kaputt.php', '<?php define("DATA_DIR", ' . var_export($tmp . '/kaputt', true) . '); $_SERVER["REMOTE_ADDR"] = "127.0.0.1"; chdir(' . var_export($root, true) . '); ini_set("error_log", "/dev/null");'
        . ' require "inc/core/pages.php"; require "inc/modules/voice.php"; $id = auth_create("kaputt", "Test-Passwort-123!", 1, "K"); set_setting("voice_schema", "1");'
        . ' file_put_contents(db_sqlite_file("vrchat"), str_repeat("keine Datenbank ", 400));'
        . ' $r = vo_issue(user_load($id)); echo substr($r["password"], 0, 5), "|", setting("voice_schema"), "|", count(vo_sync_export()["users"]);');
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/kaputt.php') . ' 2>&1');
    t($out === 'gnv1.|3|1', 'Community-DB gestört: Sprach-Zugang und Abgleich gehen weiter' . ($out === 'gnv1.|3|1' ? '' : ': ' . $out));
}

// ---------- 2. Anwesenheit, Sperre, Aufräumen ----------
auth_create('gvowner' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Owner');
$a = auth_create('gva' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'A');
$b = auth_create('gvb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'B');
$mod = auth_create('gvm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Mod');
require_once $root . '/inc/modules/gcvoice.php';
$pres = fn(int $u, int $seen) => $db->prepare("INSERT INTO voice_presence (user_id, session, channel_id, client, muted, deaf, since, seen) VALUES (?, 9, ?, 'web', 1, 0, ?, ?)")->execute([$u, $oldCh, $seen - 10, $seen]);
$lock = fn(int $u, int $until, string $reason) => $db->prepare('INSERT INTO voice_locks (user_id, until, reason, by_id, created) VALUES (?, ?, ?, ?, ?)')->execute([$u, $until, $reason, $mod, time()]);
$cmd = fn(int $u, int $by, int $created) => $db->prepare("INSERT INTO voice_commands (created, by_id, action, user_id, reason) VALUES (?, ?, 'kick', ?, 'Grund')")->execute([$created, $by, $u]);

$pres($a, time()); $pres($b, time() - GV_STALE - 5);
t(array_keys(gv_presence()) === [$a] && gv_presence($b) === [] && gv_presence($a)[$a]['muted'] === 1, 'Anwesenheit älter als 90 s gilt als leer');
t(gv_presence(0) === [], 'Konto-Nummer 0 (nicht angemeldet) liefert nie die ganze Liste');
$lock($a, 0, 'Störung A'); $lock($b, time() - 10, 'Alt B');
t(gv_lock($a)['active'] === true && gv_lock($b)['active'] === false && gv_lock($mod) === null, 'Sperre: dauerhaft aktiv, abgelaufen inaktiv, sonst keine');

$xa = gv_export(['gn_' . $a], $a); $xb = gv_export(['gn_' . $b], $b);
t($xa['presence']['client'] === 'web' && $xa['lock']['reason'] === 'Störung A' && !isset($xa['lock']['by_id'], $xa['presence']['user_id']), 'Export: eigene Anwesenheit und Sperre mit Grund, ohne „von wem“');
t($xb['presence'] === null && $xb['lock']['reason'] === 'Alt B' && !str_contains(json_encode($xb, JSON_UNESCAPED_UNICODE), 'Störung A'), 'Export: veraltete Anwesenheit leer, nichts von anderen');
t((gch_export($a)['voice']['lock']['reason'] ?? '') === 'Störung A', 'Abschnitt „voice“ im Datenexport (gch_export)');
t(err(fn() => gv_action([], 'x', [], [])) === 'Unbekannte Aktion.', 'voice_*: unbekannte Teilaktion abgelehnt');

$cmd($a, $mod, time()); $cmd($a, $mod, time() - GV_COMMAND_KEEP - 100);
$db->prepare('UPDATE voice_locks SET until = ? WHERE user_id = ?')->execute([time() - GV_LOCK_KEEP - 100, $b]);
t(gv_care() === 3, 'Aufräumen: veraltete Anwesenheit, alter Befehl, lange abgelaufene Sperre');
t(gv_care() === 0 && $count($db, 'SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$a]) === 1 && $count($db, 'SELECT COUNT(*) FROM voice_commands') === 1
    && $count($db, 'SELECT COUNT(*) FROM voice_presence') === 1, 'wiederholbar; dauerhafte Sperre, neuer Befehl, frische Anwesenheit bleiben');
$pres($b, time() - 200); task_run('voice');
t($count($db, 'SELECT COUNT(*) FROM voice_presence') === 1, 'Aufgabe „voice“ entfernt veraltete Anwesenheit');

// ---------- 3. Konto löschen ----------
$lock($mod, 0, 'Sperre Mod'); $pres($mod, time()); $cmd($mod, $a, time());
nc_db()->prepare("INSERT INTO club_voice_rooms (club_id, name, created_by) VALUES (1, 'Ecke', ?)")->execute(['gn_' . $a]);
t(konto_loeschen(user_load($a)) === [], 'Konto gelöscht');
t($count($db, 'SELECT COUNT(*) FROM voice_presence WHERE user_id = ?', [$a]) === 0 && $count($db, 'SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$a]) === 0
    && $count($db, 'SELECT COUNT(*) FROM voice_commands WHERE user_id = ? OR by_id = ?', [$a, $a]) === 0, 'Anwesenheit, Befehle und (ohne VRChat-Verbindung) die Sperre der Person weg');
t($count($db, 'SELECT COUNT(*) FROM voice_commands WHERE user_id = ? AND by_id = 0', [$mod]) === 1 && $count($db, 'SELECT COUNT(*) FROM voice_locks WHERE user_id = ?', [$mod]) === 1, 'Befehl gegen andere bleibt ohne „von wem“, fremde Sperre bleibt');
t($count(nc_db(), "SELECT COUNT(*) FROM club_voice_rooms WHERE name = 'Ecke' AND created_by = ''") === 1, 'Unterraum bleibt, Anlegende/r entfernt');

// ---------- 4. voice/sync „live“ ----------
t(str_contains(err(fn() => vo_sync_post(['op' => 'live'])), 'Unbekannte Aktion') || is_file($root . '/inc/modules/gcvoicelive.php'), 'ohne gcvoicelive.php: unbekannte Aktion');
file_put_contents($tmp . '/mod/gcvoicelive.php', '<?php function gv_live(array $in): array { file_put_contents(' . var_export($tmp . '/seen.json', true) . ', json_encode($in)); return ["ok" => true, "cmds" => []]; }');

file_put_contents($tmp . '/router.php', $boot . '$GLOBALS["__gc_dir"] = ' . var_export($tmp . '/mod', true) . '; require "api.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$post = function (string $body, ?string $secret, ?int $ts = null) use ($port): array {
    $ts = (string)($ts ?? time());
    $h = ['Content-Type: application/json', 'Expect:'];
    if ($secret !== null) array_push($h, 'X-GN-Voice-Time: ' . $ts, 'X-GN-Voice-Signature: ' . vo_sync_sign($secret, $ts, 'POST', 'voice/sync', $body));
    $ch = curl_init('http://127.0.0.1:' . $port . '/api.php?r=voice/sync');
    curl_setopt_array($ch, [CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30]);
    $raw = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, json_decode($raw, true) ?: []];
};
$seen = function () use ($tmp) { $r = is_file($tmp . '/seen.json') ? json_decode(file_get_contents($tmp . '/seen.json'), true) : null; @unlink($tmp . '/seen.json'); return $r; };
try {
    $body = json_encode(['op' => 'live', 'users' => [['session' => 1, 'uid' => $b]], 'done' => [], 'extra' => 'x']);
    [$c, $r] = $post($body, $SYNC, $ts = time() - 5);
    t($c === 200 && $r === ['ok' => true, 'cmds' => []] && $seen() === ['op' => 'live', 'ts' => $ts, 'users' => [['session' => 1, 'uid' => $b]], 'done' => []], 'signiert: weitergeleitet (nur op, users, done und die signierte Zeit)' . ($c === 200 ? '' : " ($c)"));
    [$c] = $post('{"op":"live"}', $SYNC, $ts);
    t($c === 200 && $seen() === ['op' => 'live', 'ts' => $ts], 'ohne users: „unverändert“ bleibt erkennbar');
    [$c] = $post($body, null);
    t($c === 401 && $seen() === null, 'ohne Signatur: 401, nichts kommt an');
    [$c] = $post($body, $AUTH);
    t($c === 401 && $seen() === null, 'falscher Schlüssel: 401');
    [$c] = $post($body, $SYNC, time() - VO_SYNC_WINDOW - 60);
    t($c === 401 && $seen() === null, 'alte Zeit: 401');
    [$c] = $post(json_encode(['op' => 'live', 'users' => 'x']), $SYNC);
    t($c === 400 && $seen() === null, 'users keine Liste: 400');
    [$c] = $post(json_encode(['op' => 'live', 'done' => array_fill(0, VO_LIVE_MAX_DONE + 1, 1)]), $SYNC);
    t($c === 400 && $seen() === null, 'zu viele Bestätigungen: 400');
    $one = ['session' => 4294967295, 'uid' => 2147483647, 'ch' => 2147483647, 'client' => 'mumble', 'mute' => false, 'deaf' => false];
    [$c] = $post(json_encode(['op' => 'live', 'users' => array_fill(0, VO_LIVE_MAX_USERS, $one)]), $SYNC);
    t($c === 200 && count($seen()['users'] ?? []) === VO_LIVE_MAX_USERS, 'volle Liste (' . VO_LIVE_MAX_USERS . ' Personen) passt in die Größengrenze' . ($c === 200 ? '' : " ($c)"));
    [$c] = $post(json_encode(['op' => 'live', 'users' => array_fill(0, VO_LIVE_MAX_USERS + 1, 1)]), $SYNC);
    t($c === 400 && $seen() === null, 'eine Person zu viel: 400');
    [$c] = $post('{"op":"live","x":"' . str_repeat('a', VO_SYNC_MAX_BODY) . '"}', $SYNC);
    t($c === 413 && $seen() === null, 'zu große Anfrage: 413');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
