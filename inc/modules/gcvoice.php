<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity ↔ GhostVoice: Einhängepunkte aus inc/modules/gchooks.php (Aktionen voice_*, Aufräumen, Export, Privatsphäre)
 * und die gemeinsamen Lesewege für Anwesenheit und Sprach-Sperren. Tabellen: vo_schema() (voice.php).
 * Anwesenheit ist nur der Jetzt-Zustand: älter als GV_STALE gilt als leer, nie ein Verlauf.
 * Löschen: KL_REGELN (konto_loeschen.php).
 */
require_once __DIR__ . '/voice.php';

const GV_STALE = 90;                    // Sekunden, die eine Meldung des Sprachdienstes gilt
const GV_COMMAND_KEEP = 90 * 86400;     // Befehle (wie voice_audit)
const GV_COMMAND_TTL = 60;              // nicht abgeholte Befehle verfallen (ein altes „trennen“ soll nicht Stunden später wirken)
const GV_CONFIRM = 30;                  // ausgegebene Befehle ohne Bestätigung gelten dann als gescheitert
const GV_LOCK_KEEP = 90 * 86400;        // abgelaufene Sperren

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
    return $n + $st->rowCount();
}

/** Datenexport: nur die eigene Anwesenheit und die eigene Sperre mit Grund – ohne „von wem“, nichts von anderen */
function gv_export(array $ids, int $uid): array {
    $p = $uid > 0 ? (gv_presence($uid)[$uid] ?? null) : null;
    if ($p) unset($p['user_id'], $p['session']);
    return ['presence' => $p, 'lock' => $uid > 0 ? gv_lock($uid) : null];
}

/**
 * Ereignis „privacy“ (gp_set). Für voice_show ist nichts nachzuziehen: es wird nichts Abgeleitetes gespeichert, „Wer ist da?“
 * fragt die Einstellung bei jedem Lesen (gp_value / gp_on_many) – ein Widerruf wirkt damit sofort.
 */
function gv_on_privacy(string $id, string $field, string $old, string $new): void {}
