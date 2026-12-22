<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity ↔ GhostVoice: Einhängepunkte aus inc/modules/gchooks.php (Aktionen voice_*, Aufräumen, Export, Privatsphäre)
 * und die gemeinsamen Lesewege für Anwesenheit und Sprach-Sperren. Tabellen: vo_schema() (voice.php).
 * Anwesenheit ist nur der Jetzt-Zustand: älter als GV_STALE gilt als leer, nie ein Verlauf.
 * Löschen: KL_REGELN (konto_loeschen.php); aktive Sprach-Sperren bleiben (Schritt „sprachsperren“, gv_forget_locks).
 */
require_once __DIR__ . '/voice.php';

const GV_STALE = 90;                    // Sekunden, die eine Meldung des Sprachdienstes gilt
const GV_COMMAND_KEEP = 90 * 86400;     // Befehle (wie voice_audit)
const GV_COMMAND_TTL = 60;              // nicht abgeholte Befehle verfallen (ein altes „trennen“ soll nicht Stunden später wirken)
const GV_CONFIRM = 30;                  // ausgegebene Befehle ohne Bestätigung gelten dann als gescheitert
const GV_LOCK_KEEP = 90 * 86400;        // abgelaufene Sperren
const GV_LOCK_PREFIX = 'Sprach-Sperre · ';   // Anfang der Meldung an Gesperrte; vo_audit() behält davon nie den Grund

function gv_db(): PDO { vo_schema(); return vo_db(); }

/** Aktuelle Anwesenheit: Konto-Nummer => Zeile; $uid = nur dieses Konto (0/unbekannt → leer), null = alle. Ungefiltert – wer was sehen darf, entscheidet der Aufrufer. */
function gv_presence(?int $uid = null): array {
    $st = gv_db()->prepare('SELECT user_id, session, channel_id, client, muted, deaf, since, seen FROM voice_presence WHERE seen >= ?' . ($uid !== null ? ' AND user_id = ?' : '') . ' ORDER BY user_id');
    $st->execute($uid !== null ? [time() - GV_STALE, $uid] : [time() - GV_STALE]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        foreach (['user_id', 'session', 'channel_id', 'muted', 'deaf', 'since', 'seen'] as $k) $r[$k] = (int)$r[$k];
        $out[$r['user_id']] = $r;
    }
    return $out;
}
/** Veraltete Anwesenheit entfernen (Aufgaben „voice“ und „gccare“) */
function gv_presence_purge(): int {
    $st = gv_db()->prepare('DELETE FROM voice_presence WHERE seen < ?'); $st->execute([time() - GV_STALE]);
    return $st->rowCount();
}

/** Sprach-Sperre eines Kontos (auch abgelaufen) mit 'active'; until = 0 gilt bis zur Aufhebung. null = keine */
function gv_lock(int $uid): ?array {
    $st = gv_db()->prepare('SELECT until, reason, created FROM voice_locks WHERE user_id = ?'); $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r) return null;
    $until = (int)$r['until'];
    return ['until' => $until, 'reason' => (string)$r['reason'], 'created' => (int)$r['created'], 'active' => $until === 0 || $until > time()];
}

/**
 * Alle Konto-Nummern derselben Person: das eigene und jede GhostID derselben VRChat-ID (nc_person_ids), auch gelöschte Konten
 * mit behaltener Zuordnung (gid_merges). Wirft bei Lesefehlern.
 */
function gv_person_uids(int $uid): array {
    require_once __DIR__ . '/nexuscomm.php';
    $out = [$uid => true];
    $ids = nc_person_ids('gn_' . $uid);
    foreach ($ids as $x) if (strpos($x, 'gn_') !== 0) $ids = array_merge($ids, nc_person_ids($x));
    foreach ($ids as $x) if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $x, $m)) $out[(int)$m[1]] = true;
    return array_keys($out);
}

/**
 * DIE Prüfung „darf diese Person in den Sprachraum?“ (vo_issue, vw_blocked, vo_sync_export): null = keine Sprach-Sperre.
 * Eine Sperre gilt für die ganze Person (gv_person_uids), die strengste gewinnt. Die Besitzerin ist nie gesperrt.
 * Lesefehler → gesperrt ('unreadable').
 */
function gv_blocking_lock(int $uid): ?array {
    if ($uid <= 0) return null;
    try {
        if ($uid === auth_owner_id()) return null;
        $st = gv_db()->prepare('SELECT user_id, until, reason FROM voice_locks WHERE until = 0 OR until > ? ORDER BY CASE WHEN until = 0 THEN 0 ELSE 1 END, until DESC, user_id');
        $st->execute([time()]);
        $locks = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$locks) return null;   // ohne aktive Sperre wird die Community-DB nicht gebraucht
        $hit = fn(array $uids) => current(array_filter($locks, fn($l) => in_array((int)$l['user_id'], $uids, true))) ?: null;
        $own = $hit([$uid]);
        try { $l = $hit(gv_person_uids($uid)); } catch (Throwable $e) { if (!$own) throw $e; $l = $own; }
        return $l ? ['until' => (int)$l['until'], 'reason' => (string)$l['reason'], 'unreadable' => false] : null;
    } catch (Throwable $e) {
        error_log('voice: Sprach-Sperre nicht prüfbar (' . get_class($e) . ')');
        return ['until' => 0, 'reason' => '', 'unreadable' => true];
    }
}

/** Meldung an die gesperrte Person: Dauer und Grund (Teile mit „ · “ getrennt, damit die Seite sie übersetzen kann) */
function gv_lock_message(array $l): string {
    if (!empty($l['unreadable'])) return 'Die Sprach-Sperren sind gerade nicht prüfbar – bitte später noch einmal.';
    return GV_LOCK_PREFIX . ($l['until'] > 0 ? 'bis ' . date('d.m.Y H:i', $l['until']) : 'bis zur Aufhebung') . ' · Grund · ' . $l['reason'];
}

/** voice_* (community.php): noch keine Aktion */
function gv_action(array $who, string $sub, array $in, array $user): array {
    require_once __DIR__ . '/ghostid.php';
    throw new GidError('Unbekannte Aktion.');
}

/** Offene Befehle abschließen: nie abgeholt → „expired“, nie bestätigt → „failed“ (bei „sent“ ist done_at die Ausgabezeit) */
function gv_commands_expire(?int $now = null): void {
    $now = $now ?? time(); $db = gv_db();
    $db->prepare("UPDATE voice_commands SET state = 'expired', done_at = ? WHERE state = 'new' AND created < ?")->execute([$now, $now - GV_COMMAND_TTL]);
    $db->prepare("UPDATE voice_commands SET state = 'failed', result = 'no_confirm', done_at = ? WHERE state = 'sent' AND done_at < ?")->execute([$now, $now - GV_CONFIRM]);
}

/** Aufgabe „gccare“: veraltete Anwesenheit, alte Befehle, lange abgelaufene Sperren (until = 0 bleibt) */
function gv_care(): int {
    $n = gv_presence_purge();
    $st = gv_db()->prepare('DELETE FROM voice_commands WHERE created < ?'); $st->execute([time() - GV_COMMAND_KEEP]);
    $n += $st->rowCount();
    gv_commands_expire();   // auch wenn der Sprachdienst steht, bleibt nichts als „offen“ stehen
    $st = gv_db()->prepare('DELETE FROM voice_locks WHERE until > 0 AND until < ?'); $st->execute([time() - GV_LOCK_KEEP]);
    $n += $st->rowCount();
    // gelöschte Konten: eine Sperre bleibt nur, solange sie gilt
    $st = gv_db()->prepare('DELETE FROM voice_locks WHERE until > 0 AND until <= ? AND user_id NOT IN (SELECT id FROM users)'); $st->execute([time()]);
    return $n + $st->rowCount();
}

/** Konto löschen (kl_schritte): aktive Sperren bleiben (sonst hebt Löschen + Neuanlegen sie auf), abgelaufene gehen; „von wem“ entfällt */
function gv_forget_locks(int $uid): void {
    $db = gv_db();
    $db->prepare('DELETE FROM voice_locks WHERE user_id = ? AND until > 0 AND until <= ?')->execute([$uid, time()]);
    $db->prepare('UPDATE voice_locks SET by_id = 0 WHERE by_id = ?')->execute([$uid]);
}

/** Datenexport: nur die eigene Anwesenheit, die eigene Sperre mit Grund und die Befehle gegen die Person – ohne „von wem“, nichts von anderen */
function gv_export(array $ids, int $uid): array {
    $p = $uid > 0 ? (gv_presence($uid)[$uid] ?? null) : null;
    if ($p) unset($p['user_id'], $p['session']);
    $cmds = [];
    if ($uid > 0) {
        $st = gv_db()->prepare('SELECT action, created, reason FROM voice_commands WHERE user_id = ? ORDER BY id'); $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $cmds[] = ['action' => (string)$r['action'], 'created' => (int)$r['created'], 'reason' => (string)$r['reason']];
    }
    return ['presence' => $p, 'lock' => $uid > 0 ? gv_lock($uid) : null, 'commands' => $cmds];
}

/**
 * Ereignis „privacy“ (gp_set). Für voice_show ist nichts nachzuziehen: es wird nichts Abgeleitetes gespeichert, „Wer ist da?“
 * fragt die Einstellung bei jedem Lesen (gp_value / gp_on_many) – ein Widerruf wirkt damit sofort.
 */
function gv_on_privacy(string $id, string $field, string $old, string $new): void {}
