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

// ---------------------------------------------------------------- „Wer ist da?“ (Plan 5.5)

/**
 * Kommt der Sprachdienst noch durch? live_at = Empfangszeit (Uhr der Webseite) der letzten angenommenen Meldung (gcvoicelive.php), nicht deren
 * signierte Zeit: Eine Uhr des Dienstes, die nachgeht, soll nicht dauerhaft „keine Angabe“ bedeuten.
 */
function gv_live_fresh(): bool {
    $st = gv_db()->query("SELECT v FROM voice_settings WHERE k = 'live_at'");
    $v = (int)$st->fetchColumn(); $st->closeCursor();
    return abs(time() - $v) <= GV_STALE;   // auch „zu weit voraus“ (Uhr zurückgestellt) zählt nicht
}

/**
 * Kanäle, die diese Person betreten darf – geschützte (18+) Arten nie, auch nicht mit Freigabe (kein Name, keine Zahl).
 * „Ansicht als Rolle“ zeigt nur, was die simulierte Rolle sieht (keine eigenen Rollen, Clubs oder Gruppen).
 */
function gv_channels(array $user): array {
    if (empty($user['preview'])) $list = vo_channels_for($user, 'self')['channels'];
    else { vo_auto_maybe(); $list = vo_visible(['gn_user', 'gn_role_' . (int)$user['role_id']], false); }
    $list = array_filter($list, fn($c) => empty($c['adult']));
    // Sammelkanal „Events“ ohne sichtbaren Raum darunter weglassen: er verriete, dass gerade ein geschützter offen ist
    $all = vo_channels_all(false); $kids = array_flip(array_column($list, 'parent'));
    return array_values(array_filter($list, fn($c) => $c['kind'] !== 'event' || ($all[$c['id']]['ref'] ?? '') !== 'root' || isset($kids[$c['id']])));
}

/**
 * Wer von $cand [Konto-Nummer => Kennung] ist mit $me blockiert (beide Richtungen) oder gesperrt? Geprüft über alle Kennungen der Person: Nexus- und
 * Community-Sperre, GhostNode-Bann (Konto und VRChat-ID), abgelaufenes Konto. Gebündelt (feste Zahl von Abfragen). Lesefehler werfen.
 */
function gv_hidden(string $me, array $cand): array {
    $al = nc_person_ids_many(array_merge([$me], $cand));
    $mine = array_merge([$me], $al[$me] ?? []); $db = nc_db(); $bad = [];
    foreach (['SELECT blocked FROM chat_blocks WHERE owner IN (?)', 'SELECT owner FROM chat_blocks WHERE blocked IN (?)'] as $sql)
        foreach (nc_rows_in($db, $sql, $mine) as [$x]) $bad[strtolower((string)$x)] = true;
    $ids = array_merge([], ...array_map(fn($id) => $al[$id], array_values($cand)));
    foreach (['SELECT vrc_id FROM nexus_accounts WHERE banned <> 0 AND vrc_id IN (?)', 'SELECT vrc_id FROM comm_sanctions WHERE banned <> 0 AND vrc_id IN (?)'] as $sql)
        foreach (nc_rows_in($db, $sql, $ids) as [$x]) $bad[strtolower((string)$x)] = true;
    $acc = $vrc = [];
    foreach ($ids as $x) if ($u = gid_uid_of($x)) $acc[] = (string)$u; else $vrc[] = $x;
    $sql = "SELECT l.value FROM ban_links l JOIN bans b ON b.id = l.ban_id WHERE b.state = 'active' AND l.kind IN ";
    foreach (nc_rows_in(site_db(), $sql . "('user', 'alt') AND l.value IN (?)", array_merge($acc, array_map('strval', array_keys($cand)))) as [$x]) $bad['gn_' . $x] = true;
    foreach (nc_rows_in(site_db(), $sql . "('vrc') AND l.value IN (?)", $vrc) as [$x]) $bad[strtolower((string)$x)] = true;
    foreach (nc_rows_in(site_db(), 'SELECT id, expires_at FROM users WHERE id IN (?)', array_keys($cand)) as [$u, $x]) if (user_expired(['expires_at' => $x])) $bad['gn_' . $u] = true;
    return array_filter($cand, fn($id, $u) => isset($bad['gn_' . $u]) || array_intersect_key(array_flip($al[$id]), $bad), ARRAY_FILTER_USE_BOTH);
}

/**
 * Wessen Name darf dieser Person gezeigt werden? [Konto-Nummer => Name] für die Anwesenden $uids außer ihr selbst.
 * Nur mit eigener Wahl (voice_show „friends“ bei gegenseitigem Folgen oder „channel“), an Konto UND heutiger Kennung gebunden.
 * Blockiert (beide Richtungen, alle Kennungen der Person) und gesperrt → kein Name: sieht genau aus wie „niemand“ (Standard),
 * damit sich daraus weder Person noch Grund ablesen lässt. Nicht prüfbar → kein Name.
 */
function gv_names(array $who, array $uids): array {
    require_once __DIR__ . '/gcprivacy.php';
    require_once __DIR__ . '/ghostid.php';
    require_once __DIR__ . '/../core/security.php';
    $me = strtolower((string)$who['vrc_id']);
    $uids = array_values(array_diff(array_unique(array_map('intval', $uids)), [(int)$who['_gid']]));
    if (!$uids) return [];
    $marks = fn(array $a) => implode(', ', array_fill(0, count($a), '?'));
    try {
        [$ver] = GP_FIELDS['voice_show'];
        $st = gp_db()->prepare("SELECT uid, vrc_id, v FROM gc_privacy WHERE k = 'voice_show' AND ver = ? AND v IN ('friends', 'channel') AND uid IN (" . $marks($uids) . ')');
        $st->execute(array_merge([$ver], $uids));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return [];
        $ident = gp_idents(array_column($rows, 'uid'));
        $cand = [];
        foreach ($rows as $r) {
            $u = (int)$r['uid']; $id = strtolower((string)$r['vrc_id']);
            if (($ident[$u] ?? '') === $id && $id !== $me) $cand[$u] = [$id, (string)$r['v']];
        }
        $ask = array_values(array_column(array_filter($cand, fn($c) => $c[1] === 'friends'), 0));
        $friend = [];
        if ($ask) {
            $st = nc_db()->prepare('SELECT f.target FROM comm_follows f JOIN comm_follows g ON g.vrc_id = f.target AND g.target = f.vrc_id WHERE f.vrc_id = ? AND f.target IN (' . $marks($ask) . ')');
            $st->execute(array_merge([$me], $ask));
            $friend = array_flip(array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN)));
        }
        $cand = array_filter($cand, fn($c) => $c[1] === 'channel' || isset($friend[$c[0]]));
        if (!$cand) return [];
        $ok = array_diff_key(array_map(fn($c) => $c[0], $cand), gv_hidden($me, array_map(fn($c) => $c[0], $cand)));
        if (!$ok) return [];
        $st = nx_db()->prepare('SELECT vrc_id, display_name FROM nexus_accounts WHERE vrc_id IN (' . $marks($ok) . ')');
        $st->execute(array_values($ok));
        $name = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $name[strtolower((string)$r['vrc_id'])] = vo_name_clean((string)$r['display_name'], 60);
        $out = [];
        foreach ($ok as $u => $id) if (($name[$id] ?? '') !== '') $out[$u] = $name[$id];
        return $out;
    } catch (Throwable $e) {
        error_log('gv_names: ' . get_class($e) . ' ' . $e->getMessage());
        return [];
    }
}

/** Darf diese Person gerade in den Sprachraum im Browser? (Nur dann „Hier beitreten“.) */
function gv_can_join(array $user): bool {
    if (!empty($user['preview'])) return false;
    try { require_once __DIR__ . '/voiceweb.php'; return vw_ready() && vw_blocked($user) === ''; }
    catch (Throwable $e) { error_log('gv_can_join: ' . get_class($e)); return false; }
}

/**
 * Stand für eine Person ($who aus gid_who(), $user = current_user()):
 * state „ok“ | „stale“ (keine Angabe: nichts wird gezählt) | „off“ (Sprachräume aus: keine Kanäle),
 * channels = [id, parent, kind, ref, name, n (Zahl aller Anwesenden), me, names, join]. n hängt nie davon ab, wer fragt.
 * $mitNamen = false: nur Zahlen (Zeile in Club-/Event-Ansichten).
 */
function gv_who(array $who, array $user, bool $mitNamen = true): array {
    if (!vo_on('enabled')) return ['state' => 'off', 'channels' => []];
    $mine = gv_channels($user);
    $all = vo_channels_all(false);   // gv_channels kann automatische Kanäle angelegt haben
    $fresh = gv_live_fresh();
    $in = []; $seen = [];
    foreach ($mine as $c) $seen[$c['id']] = true;
    if ($fresh) foreach (gv_presence() as $uid => $p) if (isset($seen[$p['channel_id']])) $in[$p['channel_id']][] = $uid;
    $uid = (int)$who['_gid'];
    $names = $mitNamen && $in && empty($user['preview']) ? gv_names($who, array_merge(...array_values($in))) : [];
    $join = $mine && gv_can_join($user);
    $out = [];
    foreach ($mine as $c) {
        $here = $in[$c['id']] ?? [];
        $list = [];
        foreach ($here as $u) if (isset($names[$u])) $list[] = $names[$u];
        natcasesort($list);
        $out[] = ['id' => $c['id'], 'parent' => isset($seen[$c['parent']]) ? $c['parent'] : 0, 'kind' => $c['kind'], 'ref' => (string)($all[$c['id']]['ref'] ?? ''),
            'name' => $c['name'], 'n' => count($here), 'me' => in_array($uid, $here, true), 'names' => array_values($list), 'join' => $join && $c['mumble_id'] >= 0];
    }
    return ['state' => $fresh ? 'ok' : 'stale', 'channels' => $out];
}

/**
 * Schnittstelle für Club- und Event-Ansichten: „🎙 n im Sprachraum – beitreten“. $kind „club“ (ref = Club-Nummer, Unterräume zählen mit)
 * oder „event“ (ref = Event-Nummer). null = keine Zeile (kein Zugang, kein Raum, Sprachräume aus). n = null: keine Angabe.
 * url führt in die Ansicht „Sprachräume“ und wählt den Kanal dort nur vor (verbindet nicht).
 */
function gv_room_line(array $who, array $user, string $kind, string $ref): ?array {
    if (!in_array($kind, ['club', 'event'], true) || !preg_match('/^[1-9][0-9]{0,9}$/D', $ref)) return null;
    $d = gv_who($who, $user, false);
    $rooms = array_values(array_filter($d['channels'], fn($c) => $c['kind'] === $kind && ($c['ref'] === $ref || ($kind === 'club' && strncmp($c['ref'], $ref . ':', strlen($ref) + 1) === 0))));
    if (!$rooms) return null;
    $main = $rooms[0];
    foreach ($rooms as $c) if ($c['ref'] === $ref) $main = $c;
    return ['n' => $d['state'] === 'ok' ? array_sum(array_column($rooms, 'n')) : null, 'ch' => $main['id'], 'join' => $main['join'],
        'url' => 'community.php?v=voice' . ($main['join'] ? '&join=' . $main['id'] . '#voiceweb' : '')];
}

/** voice_who · voice_line (kind, ref) – nur lesen; die Wahl voice_show setzt priv_set (gcprivacy.php) */
function gv_action(array $who, string $sub, array $in, array $user): array {
    require_once __DIR__ . '/ghostid.php';
    if ($sub === 'who') {
        require_once __DIR__ . '/gcprivacy.php';
        $d = nc_person_cached(fn() => gv_who($who, $user));
        foreach ($d['channels'] as &$c) unset($c['kind'], $c['ref']);
        unset($c);
        return $d + ['show' => gp_value((string)$who['vrc_id'], 'voice_show'), 'preview' => !empty($user['preview'])];
    }
    if ($sub === 'line') return ['line' => nc_person_cached(fn() => gv_room_line($who, $user, is_string($in['kind'] ?? null) ? $in['kind'] : '', is_string($in['ref'] ?? null) ? $in['ref'] : ''))];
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
