<?php
/**
 * 9.9 Nachrichten an VRChat-Nutzer ohne Nexus („Abruf nach Registrierung“) – Server-Teil für nexuschat.php (a=wait_*, block*, blob_del).
 * <title>Nexus-Chat: Warte-Nachrichten</title>
 *
 * Entscheidung (Datenschutz/E2E): Ohne Gerät gibt es keinen öffentlichen Schlüssel des Empfängers – also KEIN Inhalt beim Server.
 *   - Die Nachricht bleibt verschlüsselt auf dem Gerät des Absenders (App, lokal verschlüsselte Einstellungen).
 *   - Der Server speichert nur den Eintrag „A wartet auf B“ (VRChat-IDs, Zeitpunkte, Zustand) – höchstens 30 Tage.
 *   - B sieht die Anfrage erst, wenn das Nexus-Konto über GhostID verbunden ist (Geräte-Token mit gn_uid > 0, 9.7 „Mit GhostNode
 *     verbinden“ = VRChat-Besitz nachgewiesen). Annehmen bindet die Freigabe an DIESE GhostID (acc_gn).
 *   - „bereit“ meldet der Server dem Absender nur, solange genau diese GhostID die VRChat-ID noch hält (gleiche Regel wie
 *     nx_gn_device_ok) und B ein Chat-Gerät hat; erst dann schickt die App die Nachrichten ganz normal Ende-zu-Ende.
 *     Hängt die VRChat-ID inzwischen an einer anderen GhostID (übernommene Verknüpfung), verfällt der Eintrag – nichts wird zugestellt.
 *   - Ablehnen/Blockieren verrät dem Absender nichts: er sieht weiter „wartet“, bis der Eintrag nach 30 Tagen abläuft.
 *   - Anti-Spam: je Absender höchstens CW_SENDER_OPEN offene Einträge und CW_SENDER_DAY neue je 24 h, je Empfänger höchstens CW_TO_OPEN offene
 *     Anfragen; je Paar nur ein Eintrag. Blockieren gilt auch für normale Chat-Nachrichten (werden stillschweigend verworfen).
 *   - Keine VRChat-Nachrichten: die Webseite kontaktiert niemanden über VRChat.
 * Nachprüfung (Lead, 9.9):
 *   - Abgelehnte/blockierte Einträge bleiben als Grabstein (state 'no') bis zum Ablauf – Zurückziehen (cw_drop) löscht nur wait/ok und markiert
 *     Grabsteine mit sender_dropped = 1. Für den Absender sieht beides gleich aus: Eintrag weg (wait_status, Zählung, Export), ein neuer wait_put
 *     läuft durch dieselben Prüfungen und Zähler, bekommt neues created/expires – der Grabstein bleibt aber „no“ (keine neue Anfrage beim Empfänger).
 *     Das Tageslimit zählt in chat_wait_rate, unabhängig vom Löschen.
 *   - Volles Empfänger-Limit und Blockierung sehen für den Absender genauso aus wie „wartet“ (kein Orakel).
 *   - Melden nur mit einer (auch abgelehnten) Anfrage dieser Person an mich und höchstens CW_REPORT_DAY Meldungen je Tag.
 *   - Zugestellt wird nur an Chat-Geräte, die über die annehmende GhostID angemeldet wurden (chat_devices.gn_uid = acc_gn).
 * Tabellen chat_wait / chat_blocks / chat_wait_rate, Spalte chat_devices.gn_uid (Migration 26 in inc/modules/vrchat.php).
 */
require_once __DIR__ . '/nexusacct.php';

const CW_TTL = 30 * 86400;
const CW_SENDER_OPEN = 30;
const CW_SENDER_DAY = 10;
const CW_TO_OPEN = 50;
const CW_REPORT_DAY = 10;

/** GhostID, über das das aktuelle Geräte-Token verbunden wurde (0 = altes Token ohne GhostNode-Nachweis) */
function cw_gn_uid(array $acc): int {
    $st = nx_db()->prepare('SELECT gn_uid FROM nexus_devices WHERE token_hash = ?');
    $st->execute([(string)($acc['_token_hash'] ?? '')]);
    $v = (int)$st->fetchColumn(); $st->closeCursor();
    return $v;
}
/** Anfragen sehen/beantworten nur mit nachgewiesener Verknüpfung (über GhostNode) – sonst Fehler mit Hinweis */
function cw_require_gn(array $acc): int {
    $gn = cw_gn_uid($acc);
    if ($gn <= 0 || !nx_gn_device_ok($gn, strtolower((string)$acc['vrc_id'])))
        throw new NxError('Nachrichten-Anfragen siehst du erst, wenn dein Nexus-Konto über GhostID verbunden ist (Einstellungen → Nexus-Konto → „Mit GhostID verbinden“).');
    return $gn;
}
function cw_blocked(string $owner, string $who): bool {
    $st = nx_db()->prepare('SELECT 1 FROM chat_blocks WHERE owner = ? AND blocked = ?');
    $st->execute([strtolower($owner), strtolower($who)]);
    $v = (bool)$st->fetchColumn(); $st->closeCursor();
    return $v;
}
/** Gilt die Annahme noch? Die annehmende GhostID muss aktiv sein und die VRChat-ID weiter halten (kein anderes Konto daran) */
function cw_accept_valid(array $row): bool {
    $gn = (int)($row['acc_gn'] ?? 0); $to = strtolower((string)$row['to_uid']);
    if ($gn <= 0 || !nx_gn_device_ok($gn, $to)) return false;
    $users = vrc_users_for($to);   // strenger als nx_gn_device_ok: auch Altbestand mit mehreren Konten an derselben ID zählt nicht
    return !$users || $users === [$gn];
}
function cw_cleanup(PDO $db): void { $db->prepare('DELETE FROM chat_wait WHERE expires < ?')->execute([time()]); }
/** Tageszähler (bleibt bestehen, auch wenn Einträge gelöscht werden) → true, wenn über $max */
function cw_day_over(PDO $db, string $k, int $max): bool {
    $day = intdiv(time(), 86400);
    // atomar ohne Lesen-dann-Schreiben: Zeile sicherstellen, dann bedingt hochzählen – zählt nur, wenn noch Platz ist (0 geänderte Zeilen = über dem Limit).
    // n steht im SET vor day: MySQL wertet die Zuweisungen von links nach rechts mit den neuen Werten aus.
    $db->prepare('INSERT OR IGNORE INTO chat_wait_rate (k, day, n) VALUES (?, ?, 0)')->execute([$k, $day]);
    $st = $db->prepare('UPDATE chat_wait_rate SET n = CASE WHEN day = ? THEN n + 1 ELSE 1 END, day = ? WHERE k = ? AND (day <> ? OR n < ?)');
    $st->execute([$day, $day, $k, $day, $max]);
    $ok = $st->rowCount() > 0;
    if (random_int(1, 200) === 1) $db->prepare('DELETE FROM chat_wait_rate WHERE day < ?')->execute([$day - 2]);
    return !$ok;
}
/** GhostID, an das die gültige Annahme von $from → $to gebunden ist (0 = keine gültige Annahme) */
function cw_accept_gn(PDO $db, string $from, string $to): int {
    $r = cw_row($db, strtolower($from), strtolower($to));
    return $r && $r['state'] === 'ok' && cw_accept_valid($r) ? (int)$r['acc_gn'] : 0;
}
function cw_count(PDO $db, string $sql, array $p): int { $st = $db->prepare($sql); $st->execute($p); $v = (int)$st->fetchColumn(); $st->closeCursor(); return $v; }
function cw_row(PDO $db, string $from, string $to): ?array {
    $st = $db->prepare('SELECT * FROM chat_wait WHERE from_uid = ? AND to_uid = ? AND expires > ?');
    $st->execute([$from, $to, time()]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}

/** Absender: „ich warte auf $to“ eintragen (ohne Inhalt). $hasDevices = Empfänger hat schon ein Chat-Gerät → normal senden. */
function cw_put(PDO $db, array $acc, string $to, bool $hasDevices): array {
    $me = strtolower((string)$acc['vrc_id']); $to = strtolower($to);
    if (!nx_uid_ok($to)) throw new NxError('Ungültige VRChat-User-ID.');
    if ($to === $me) throw new NxError('An dich selbst geht nicht.');
    if ($hasDevices) return ['ready' => true];
    cw_cleanup($db);
    $row = cw_row($db, $me, $to);
    // je Paar nur ein Eintrag (auch ein Grabstein nach Ablehnen/Blockieren zählt) – Ablauf ab dem ersten, gleiche Antwort für alle Zustände
    if ($row && !(int)$row['sender_dropped']) return ['ok' => true, 'expires' => (int)$row['expires']];
    if (cw_count($db, 'SELECT COUNT(*) FROM chat_wait WHERE from_uid = ? AND expires > ? AND sender_dropped = 0', [$me, time()]) >= CW_SENDER_OPEN)
        throw new NxError('Du wartest schon auf ' . CW_SENDER_OPEN . ' Personen ohne Nexus – erst wenn welche antworten oder Einträge ablaufen, geht es weiter.');
    if (cw_day_over($db, 'cw|' . $me, CW_SENDER_DAY))
        throw new NxError('Höchstens ' . CW_SENDER_DAY . ' neue Nachrichten an Personen ohne Nexus pro Tag.');
    $exp = time() + CW_TTL;
    if ($row) {   // zurückgezogener Grabstein: für den Absender wie neu angelegt (gleiche Prüfungen, neuer Ablauf), bleibt aber abgelehnt
        $db->prepare('UPDATE chat_wait SET created = ?, expires = ?, sender_dropped = 0 WHERE id = ?')->execute([time(), $exp, (int)$row['id']]);
        return ['ok' => true, 'expires' => $exp];
    }
    // blockiert ODER Empfänger hat schon zu viele offene Anfragen → still als Grabstein „no“: für den Absender sieht es aus wie „wartet“, zugestellt wird nie
    $silent = cw_blocked($to, $me) || cw_count($db, "SELECT COUNT(*) FROM chat_wait WHERE to_uid = ? AND state = 'wait' AND expires > ?", [$to, time()]) >= CW_TO_OPEN;
    $db->prepare('INSERT INTO chat_wait (from_uid, to_uid, state, acc_gn, created, expires, decided) VALUES (?, ?, ?, 0, ?, ?, 0)')->execute([$me, $to, $silent ? 'no' : 'wait', time(), $exp]);
    return ['ok' => true, 'expires' => $exp];
}
/** Absender: Stand der eigenen Einträge. ready = angenommen + Annahme gültig + Empfänger hat ein Chat-Gerät des annehmenden Kontos. Fehlende Einträge = abgelaufen.
 *  $devCount(to, gn) zählt die Chat-Geräte von „to“, die über GhostID gn angemeldet wurden. */
function cw_status(PDO $db, array $acc, callable $devCount): array {
    $me = strtolower((string)$acc['vrc_id']);
    cw_cleanup($db);
    $st = $db->prepare('SELECT * FROM chat_wait WHERE from_uid = ? AND expires > ? AND sender_dropped = 0 ORDER BY created');
    $st->execute([$me, time()]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $state = 'wait';
        if ($r['state'] === 'ok') {
            if (!cw_accept_valid($r)) {   // Verknüpfung inzwischen bei einem anderen Konto → verfällt, nichts wird zugestellt
                $db->prepare('DELETE FROM chat_wait WHERE id = ?')->execute([(int)$r['id']]);
                nw_log($me, 'Warte-Nachricht verfallen (Verknüpfung geändert)', (string)$r['to_uid'], '');
                continue;
            }
            if ($devCount((string)$r['to_uid'], (int)$r['acc_gn']) > 0) $state = 'ready';
        }
        $out[] = ['to' => (string)$r['to_uid'], 'state' => $state, 'created' => (int)$r['created'], 'expires' => (int)$r['expires']];
    }
    return ['items' => $out];
}
/** Empfänger: offene Anfragen an mich (nur mit GhostNode-Nachweis) */
function cw_inbox(PDO $db, array $acc): array {
    cw_require_gn($acc);
    $me = strtolower((string)$acc['vrc_id']);
    cw_cleanup($db);
    $st = $db->prepare("SELECT w.from_uid, w.created, w.expires, a.display_name FROM chat_wait w LEFT JOIN nexus_accounts a ON a.vrc_id = w.from_uid WHERE w.to_uid = ? AND w.state = 'wait' AND w.expires > ? ORDER BY w.created DESC LIMIT 100");
    $st->execute([$me, time()]);
    return ['items' => array_map(fn($r) => ['from' => (string)$r['from_uid'], 'name' => (string)($r['display_name'] ?? ''), 'created' => (int)$r['created'], 'expires' => (int)$r['expires']], $st->fetchAll(PDO::FETCH_ASSOC))];
}
/** Empfänger: annehmen / ablehnen / blockieren / melden (melden blockiert immer mit) */
function cw_answer(PDO $db, array $acc, string $from, string $answer, string $note = ''): array {
    $gn = cw_require_gn($acc);
    $me = strtolower((string)$acc['vrc_id']); $from = strtolower($from);
    if (!nx_uid_ok($from) || $from === $me) throw new NxError('Ungültige VRChat-User-ID.');
    if (!in_array($answer, ['accept', 'decline', 'block', 'report'], true)) throw new NxError('Unbekannte Antwort.');
    $row = cw_row($db, $from, $me);
    if ($answer === 'report') {   // nur mit echtem Bezug (Anfrage dieser Person an mich, auch abgelehnt) und begrenzt – keine Meldungen ins Blaue
        if (!$row) throw new NxError('Melden geht nur bei einer Anfrage dieser Person an dich.');
        if (cw_day_over($db, 'cwr|' . $me, CW_REPORT_DAY)) throw new NxError('Höchstens ' . CW_REPORT_DAY . ' Meldungen pro Tag.');
    }
    if ($answer === 'accept') {
        if (!$row || $row['state'] !== 'wait') throw new NxError('Anfrage nicht gefunden oder abgelaufen.');
        $db->prepare("UPDATE chat_wait SET state = 'ok', acc_gn = ?, decided = ? WHERE id = ?")->execute([$gn, time(), (int)$row['id']]);
        return ['ok' => true, 'msg' => 'Angenommen – die Nachrichten kommen verschlüsselt, sobald das Gerät der Person online ist.'];
    }
    if ($row) $db->prepare("UPDATE chat_wait SET state = 'no', acc_gn = 0, decided = ? WHERE id = ?")->execute([time(), (int)$row['id']]);
    if ($answer === 'decline') return ['ok' => true, 'msg' => 'Abgelehnt.'];
    $db->prepare('DELETE FROM chat_blocks WHERE owner = ? AND blocked = ?')->execute([$me, $from]);
    $db->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, ?, ?)')->execute([$me, $from, $answer === 'report' ? 1 : 0, time()]);
    require_once __DIR__ . '/gchooks.php'; gch_fire('block', $me, $from, true);
    if ($answer === 'report') {
        // Meldung ans Team: nur wer wen gemeldet hat + kurze Notiz der meldenden Person – der Server hat keinen Nachrichteninhalt
        nw_log($me, 'Chat-Anfrage gemeldet', $from, mb_substr(trim(preg_replace('/\s+/u', ' ', $note)), 0, 300));
        return ['ok' => true, 'msg' => 'Gemeldet und blockiert.'];
    }
    nw_log($me, 'Chat: Person blockiert', $from, '');
    return ['ok' => true, 'msg' => 'Blockiert – diese Person kann dir keine Nachrichten mehr schicken.'];
}
function cw_blocks(PDO $db, array $acc): array {
    $st = $db->prepare('SELECT b.blocked, b.reported, b.created, a.display_name FROM chat_blocks b LEFT JOIN nexus_accounts a ON a.vrc_id = b.blocked WHERE b.owner = ? ORDER BY b.created DESC LIMIT 500');
    $st->execute([strtolower((string)$acc['vrc_id'])]);
    return ['items' => array_map(fn($r) => ['uid' => (string)$r['blocked'], 'name' => (string)($r['display_name'] ?? ''), 'reported' => (bool)(int)$r['reported'], 'created' => (int)$r['created']], $st->fetchAll(PDO::FETCH_ASSOC))];
}
function cw_block(PDO $db, array $acc, string $uid, bool $on): array {
    $me = strtolower((string)$acc['vrc_id']); $uid = nx_cid_norm($uid);
    if (!nx_cid_ok($uid) || $uid === $me) throw new NxError('Ungültige Kennung.');   // GhostCommunity: auch GhostID-Konten (gn_…) blockierbar
    $db->prepare('DELETE FROM chat_blocks WHERE owner = ? AND blocked = ?')->execute([$me, $uid]);
    if ($on) {
        $db->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute([$me, $uid, time()]);
        $db->prepare("UPDATE chat_wait SET state = 'no', acc_gn = 0 WHERE from_uid = ? AND to_uid = ?")->execute([$uid, $me]);
    }
    require_once __DIR__ . '/gchooks.php'; gch_fire('block', $me, $uid, $on);   // App und GhostCommunity laufen beide hier durch (Anfrage blockieren: cw_answer oben)
    return cw_blocks($db, $acc);
}
/** Absender: Eintrag zurückziehen (abgebrochen) oder erledigt (zugestellt). Grabsteine (abgelehnt/blockiert) bleiben bis zum Ablauf. */
function cw_drop(PDO $db, array $acc, string $to): array {
    $p = [strtolower((string)$acc['vrc_id']), strtolower($to)];
    $db->prepare("DELETE FROM chat_wait WHERE from_uid = ? AND to_uid = ? AND state IN ('wait', 'ok')")->execute($p);
    $db->prepare("UPDATE chat_wait SET sender_dropped = 1 WHERE from_uid = ? AND to_uid = ? AND state = 'no'")->execute($p);   // für den Absender wie gelöscht
    return ['ok' => true];
}
/** Aufräumen (eigene Aufgabe „nexuschat“ in inc/core/tasks.php, zusätzlich zum Zufalls-Aufräumen in nexuschat.php): → Anzahl entfernter Einträge */
function cw_cron(): int {
    $db = nx_db(); $n = 0; $cut = time() - CW_TTL;
    $st = $db->prepare('DELETE FROM chat_wait WHERE expires < ?'); $st->execute([time()]); $n += $st->rowCount();
    $st = $db->prepare('DELETE FROM chat_inbox WHERE created < ?'); $st->execute([$cut]); $n += $st->rowCount();
    $old = $db->prepare('SELECT id FROM chat_blobs WHERE created < ?'); $old->execute([$cut]);
    foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (preg_match('/^[0-9a-f]{32}$/', (string)$id)) @unlink(DATA_DIR . '/chatblobs/' . $id . '.bin');
        $db->prepare('DELETE FROM chat_blobs WHERE id = ?')->execute([$id]); $n++;
    }
    return $n;
}
/** Datenschutz-Export (me.php): eigene Warte-Einträge (beide Richtungen, ohne Inhalt – den gibt es hier nicht) und eigene Blockliste */
function cw_export(string $vid): array {
    $vid = strtolower($vid); $db = nx_db();
    $q = function (string $sql, array $p) use ($db) { $st = $db->prepare($sql); $st->execute($p); return $st->fetchAll(PDO::FETCH_ASSOC); };
    // Absender-Sicht wie in wait_status: abgelehnt/blockiert erscheint als „wait“, zurückgezogene Grabsteine gar nicht (kein Orakel über den Export)
    $sent = array_map(fn($r) => ['state' => $r['state'] === 'no' ? 'wait' : $r['state']] + $r, $q('SELECT to_uid, state, created, expires FROM chat_wait WHERE from_uid = ? AND sender_dropped = 0', [$vid]));
    return ['waiting_sent' => $sent,
        'waiting_received' => $q('SELECT from_uid, state, created, expires FROM chat_wait WHERE to_uid = ?', [$vid]),
        'blocked' => $q('SELECT blocked, reported, created FROM chat_blocks WHERE owner = ?', [$vid]),
        // Chat-Paket 1: Erwähnungs-Hinweise (ohne Inhalt) – höchstens 7 Tage gespeichert
        'mentions_received' => $q('SELECT from_uid, created, sent FROM chat_mentions WHERE to_uid = ?', [$vid])];
}
/** Konto gelöscht (me.php): eigene Warte-Einträge (beide Richtungen) und eigene Blockliste entfernen. Blockierungen anderer gegen diese ID bleiben (deren Daten). */
function cw_delete_vrc(string $vid): void {
    $vid = strtolower($vid); $db = nx_db();
    $db->prepare('DELETE FROM chat_wait WHERE from_uid = ? OR to_uid = ?')->execute([$vid, $vid]);
    $db->prepare('DELETE FROM chat_blocks WHERE owner = ?')->execute([$vid]);
    $db->prepare('DELETE FROM chat_mentions WHERE from_uid = ? OR to_uid = ?')->execute([$vid, $vid]);   // Chat-Paket 1
}
