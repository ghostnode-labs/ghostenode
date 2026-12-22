<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostVoice: Meldung des Sprachdienstes (POST voice/sync {op:"live"}, Signatur und Größe prüft voice.php).
 *
 * Eingang  {ts, users?: [{session, uid, ch, client, mute, deaf}], done?: [{id, ok, err?}]}
 *          ts = signierte Zeit, uid = Konto-Nummer, ch = Mumble-Kanal-ID (gespeichert wird voice_channels.id, unbekannt = 0),
 *          client = app|web|mumble. Ohne „users“ bleibt die Anwesenheit, eine leere Liste heißt „niemand da“.
 * Ausgang  {ok, cmds: [{id, action, uid, session, ch?, text}]}; ch = Mumble-Kanal-ID (nur move). ok = false: Meldung nicht
 *          neuer als die zuletzt angenommene, nichts gespeichert, nichts ausgegeben.
 *
 * Befehle (voice_commands, angelegt mit state „new“): new → sent → done | failed; new → expired nach GV_COMMAND_TTL.
 * Bei „sent“ steht in done_at der Zeitpunkt der Ausgabe. session = 0 meint jede Sitzung des Kontos, channel_id = voice_channels.id.
 */
require_once __DIR__ . '/gcvoice.php';

const GV_CLIENTS = ['app', 'web', 'mumble'];
const GV_ACTIONS = ['kick', 'mute', 'unmute', 'move', 'text'];
const GV_RESULTS = ['gone', 'web', 'denied', 'channel', 'empty', 'unknown', 'error'];   // Fehlerkürzel des Dienstes
const GV_BATCH = 50;                    // Befehle je Antwort

function gv_live(array $in): array {
    $ts = $in['ts'] ?? 0;
    if (!is_int($ts) || $ts <= 0) return ['ok' => false, 'cmds' => []];
    $db = gv_db();
    $db->prepare("INSERT OR IGNORE INTO voice_settings (k, v) VALUES ('live_ts', ''), ('live_at', '')")->execute();
    $now = time();
    $db->beginTransaction();
    try {
        // Erste Anweisung der Transaktion: sperrt die Zeile, gleichzeitige Meldungen warten und prüfen dann gegen den neuen Stand.
        // „v > jetzt + Fenster“ kann nur nach einer zurückgestellten Uhr vorkommen.
        $st = $db->prepare("UPDATE voice_settings SET v = ? WHERE k = 'live_ts' AND (v < ? OR v > ?)");
        $new = sprintf('%012d', $ts);
        $st->execute([$new, $new, sprintf('%012d', $now + VO_SYNC_WINDOW)]);
        if ($st->rowCount() !== 1) { $db->rollBack(); return ['ok' => false, 'cmds' => []]; }
        // Eigene Uhr, nur für „kommt der Dienst noch durch?“ (gv_live_fresh): die Reihenfolge der Meldungen entscheidet allein die signierte Zeit oben
        $db->prepare("UPDATE voice_settings SET v = ? WHERE k = 'live_at'")->execute([sprintf('%012d', $now)]);
        if (is_array($in['users'] ?? null)) gv_live_presence($db, $in['users'], $now);
        if (is_array($in['done'] ?? null)) gv_live_done($db, $in['done'], $now);
        gv_commands_expire($now);
        $cmds = gv_live_take($db, $now);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return ['ok' => true, 'cmds' => $cmds];
}

/** Ein Eintrag aus „users“ → [uid, session, ch, client, muted, deaf] oder null */
function gv_live_user($u): ?array {
    if (!is_array($u)) return null;
    foreach (['session' => [1, 4294967295], 'uid' => [1, 2147483647], 'ch' => [0, 2147483647]] as $k => [$min, $max])
        if (!is_int($u[$k] ?? null) || $u[$k] < $min || $u[$k] > $max) return null;
    if (!in_array($u['client'] ?? null, GV_CLIENTS, true) || !is_bool($u['mute'] ?? null) || !is_bool($u['deaf'] ?? null)) return null;
    return [$u['uid'], $u['session'], $u['ch'], $u['client'], (int)$u['mute'], (int)$u['deaf']];
}

/** Anwesenheit ersetzen: je Konto eine Zeile (beim Wechsel die neueste Sitzung), „since“ bleibt, solange die Sitzung dieselbe ist */
function gv_live_presence(PDO $db, array $users, int $now): void {
    $rows = [];
    foreach ($users as $u) {
        if (($r = gv_live_user($u)) && (!isset($rows[$r[0]]) || $rows[$r[0]][1] < $r[1])) $rows[$r[0]] = $r;
    }
    $since = [];
    foreach ($db->query('SELECT user_id, session, since FROM voice_presence')->fetchAll(PDO::FETCH_ASSOC) as $p) $since[(int)$p['user_id'] . ':' . (int)$p['session']] = (int)$p['since'];
    $chan = [];
    foreach ($db->query('SELECT id, mumble_id FROM voice_channels WHERE mumble_id > 0 ORDER BY archived DESC, id')->fetchAll(PDO::FETCH_ASSOC) as $c) $chan[(int)$c['mumble_id']] = (int)$c['id'];
    $db->exec('DELETE FROM voice_presence');
    $ins = $db->prepare('INSERT INTO voice_presence (user_id, session, channel_id, client, muted, deaf, since, seen) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($rows as [$uid, $session, $ch, $client, $muted, $deaf]) $ins->execute([$uid, $session, $chan[$ch] ?? 0, $client, $muted, $deaf, $since[$uid . ':' . $session] ?? $now, $now]);
}

/** Bestätigungen: nur ausgegebene Befehle, Ergebnis nur als bekanntes Kürzel */
function gv_live_done(PDO $db, array $done, int $now): void {
    $st = $db->prepare("UPDATE voice_commands SET state = ?, result = ?, done_at = ? WHERE id = ? AND state = 'sent'");
    foreach ($done as $d) {
        if (!is_array($d) || !is_int($d['id'] ?? null) || $d['id'] <= 0 || !is_bool($d['ok'] ?? null)) continue;
        $err = $d['ok'] ? '' : (in_array($d['err'] ?? null, GV_RESULTS, true) ? $d['err'] : 'error');
        $st->execute([$d['ok'] ? 'done' : 'failed', $err, $now, $d['id']]);
    }
}

/** Offene Befehle ausgeben – jeder genau einmal (geht die Antwort verloren, wird er „failed“, nie erneut gesendet) */
function gv_live_take(PDO $db, int $now): array {
    $rows = $db->query("SELECT id, action, user_id, session, channel_id, reason FROM voice_commands WHERE state = 'new' ORDER BY id LIMIT " . GV_BATCH)->fetchAll(PDO::FETCH_ASSOC);
    $take = $db->prepare("UPDATE voice_commands SET state = 'sent', done_at = ? WHERE id = ? AND state = 'new'");
    $fail = $db->prepare("UPDATE voice_commands SET state = 'failed', result = ?, done_at = ? WHERE id = ? AND state = 'new'");
    $chan = $db->prepare('SELECT mumble_id FROM voice_channels WHERE id = ? AND archived = 0');
    $out = [];
    foreach ($rows as $r) {
        $c = ['id' => (int)$r['id'], 'action' => (string)$r['action'], 'uid' => (int)$r['user_id'], 'session' => max(0, (int)$r['session']), 'text' => mb_substr((string)$r['reason'], 0, 200)];
        if (!in_array($c['action'], GV_ACTIONS, true) || $c['uid'] <= 0) { $fail->execute(['unknown', $now, $c['id']]); continue; }
        if ($c['action'] === 'move') {
            $chan->execute([(int)$r['channel_id']]); $mid = (int)$chan->fetchColumn(); $chan->closeCursor();
            if ($mid <= 0) { $fail->execute(['channel', $now, $c['id']]); continue; }
            $c['ch'] = $mid;
        }
        $take->execute([$now, $c['id']]);
        if ($take->rowCount() === 1) $out[] = $c;
    }
    return $out;
}
