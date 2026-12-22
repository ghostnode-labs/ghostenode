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
 * Alle Konto-Nummern derselben Person, für viele Konten mit fester Abfragezahl: [Konto => [Konto-Nummern]] – das eigene und jede GhostID
 * derselben VRChat-ID (nc_person_ids_many), auch gelöschte Konten mit behaltener Zuordnung (gid_merges). Wirft bei Lesefehlern.
 */
function gv_person_uids_many(array $uids): array {
    require_once __DIR__ . '/nexuscomm.php';
    $uids = array_values(array_unique(array_map('intval', $uids)));
    $first = nc_person_ids_many(array_map(fn($u) => 'gn_' . $u, $uids));
    $vrc = array_values(array_unique(array_filter(array_merge([], ...array_values($first)), fn($x) => strpos($x, 'gn_') !== 0)));
    $second = $vrc ? nc_person_ids_many($vrc) : [];
    $out = [];
    foreach ($uids as $uid) {
        $ids = $first['gn_' . $uid] ?? [];
        foreach ($ids as $x) if (strpos($x, 'gn_') !== 0) $ids = array_merge($ids, $second[$x] ?? []);
        $set = [$uid => true];
        foreach ($ids as $x) if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $x, $m)) $set[(int)$m[1]] = true;
        $out[$uid] = array_keys($set);
    }
    return $out;
}

/** Wie gv_person_uids_many für ein Konto; in einer Liste vorher mit gv_person_prime() geladen. Wirft bei Lesefehlern. */
function gv_person_uids(int $uid): array {
    return $GLOBALS['__gv_person'][$uid] ?? gv_person_uids_many([$uid])[$uid];
}
/** Nur zum ANZEIGEN langer Listen (danach gv_person_forget): vor einer Aktion wird immer frisch gelesen. Geht es nicht, liest jede Zeile selbst. */
function gv_person_prime(array $uids): void {
    try { $GLOBALS['__gv_person'] = gv_person_uids_many($uids); }
    catch (Throwable $e) { error_log('voice: Personen nicht gebündelt lesbar (' . get_class($e) . ')'); gv_person_forget(); }
}
function gv_person_forget(): void { unset($GLOBALS['__gv_person'], $GLOBALS['__gv_users']); }

/**
 * Aktive Sprach-Sperren, strengste zuerst: [user_id, until, reason, gone, …]. gone = 1 (Konto gelöscht) zählt nur, solange es die Nummer nicht
 * wieder gibt – ein neues Konto mit derselben Nummer ist eine andere Person. Wirft bei Lesefehlern.
 */
function gv_active_locks(): array {
    $st = gv_db()->prepare('SELECT l.*, u.id AS konto, u.username, u.display_name FROM voice_locks l LEFT JOIN users u ON u.id = l.user_id
        WHERE l.until = 0 OR l.until > ? ORDER BY CASE WHEN l.until = 0 THEN 0 ELSE 1 END, l.until DESC, l.user_id');
    $st->execute([time()]);
    return array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($l) => !(int)$l['gone'] || $l['konto'] === null));
}

/**
 * Prüfung bei jeder NEUEN Verbindung (vo_issue, vw_blocked): null = keine Sprach-Sperre. Eine Sperre gilt für die ganze Person (gv_person_uids),
 * die strengste gewinnt. Die Besitzerin ist nie gesperrt. Nicht prüfbar → 'unreadable': neu abgelehnt, bestehende Verbindungen bleiben.
 * Eine Sprach-Sperre sperrt nur die Sprache, sonst nichts (gid_keep_link in ghostid.php).
 */
function gv_blocking_lock(int $uid): ?array {
    if ($uid <= 0) return null;
    try {
        if ($uid === auth_owner_id()) return null;
        $locks = gv_active_locks();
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

/**
 * Wer wird getrennt (vo_sync_export, für BESTEHENDE Verbindungen)? [Konto-Nummer => true] für alle Konten gesperrter Personen.
 * Lesefehler trennen niemanden: Ist die Person nicht ermittelbar, zählt nur das direkt gesperrte Konto.
 */
function gv_locked_uids(): array {
    try { $locks = gv_active_locks(); $owner = auth_owner_id(); }
    catch (Throwable $e) { error_log('voice: Sprach-Sperren nicht lesbar (' . get_class($e) . ')'); return []; }
    $out = [];
    foreach ($locks as $l) $out[(int)$l['user_id']] = true;
    try { foreach ($locks ? gv_person_uids_many(array_keys($out)) : [] as $person) foreach ($person as $p) $out[$p] = true; }
    catch (Throwable $e) { error_log('voice: Personen zu den Sprach-Sperren nicht ermittelbar (' . get_class($e) . ')'); }
    unset($out[$owner]);
    return $out;
}

/** Meldung an die gesperrte Person: Dauer und Grund (Teile mit „ · “ getrennt, damit die Seite sie übersetzen kann) */
function gv_lock_message(array $l): string {
    if (!empty($l['unreadable'])) return 'Die Sprach-Sperren sind gerade nicht prüfbar – bitte gleich noch einmal.';
    return GV_LOCK_PREFIX . ($l['until'] > 0 ? 'bis ' . date('d.m.Y H:i', $l['until']) : 'bis zur Aufhebung') . ' · Grund · ' . $l['reason'];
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
 * Zeilen für Club- und Event-Ansichten aus EINEM Stand (gv_who): $want = [Schlüssel => [kind, ref]] → [Schlüssel => Zeile] (nur vorhandene).
 * kind „club“ (ref = Club-Nummer, Unterräume zählen mit) oder „event“ (ref = Event-Nummer). Zeile: n (null: keine Angabe), ch, join, url.
 * url führt in die Ansicht „Sprachräume“ und wählt den Kanal dort nur vor (verbindet nicht).
 */
function gv_room_lines(array $who, array $user, array $want): array {
    $want = array_filter($want, fn($w) => in_array($w[0], ['club', 'event'], true) && preg_match('/^[1-9][0-9]{0,9}$/D', (string)$w[1]));
    if (!$want) return [];
    $d = gv_who($who, $user, false);
    $out = [];
    foreach ($want as $key => [$kind, $ref]) {
        $ref = (string)$ref;
        $rooms = array_values(array_filter($d['channels'], fn($c) => $c['kind'] === $kind && ($c['ref'] === $ref || ($kind === 'club' && strncmp($c['ref'], $ref . ':', strlen($ref) + 1) === 0))));
        if (!$rooms) continue;
        $main = $rooms[0];
        foreach ($rooms as $c) if ($c['ref'] === $ref) $main = $c;
        $out[$key] = ['n' => $d['state'] === 'ok' ? array_sum(array_column($rooms, 'n')) : null, 'ch' => $main['id'], 'join' => $main['join'],
            'url' => 'community.php?v=voice' . ($main['join'] ? '&join=' . $main['id'] . '#voiceweb' : '')];
    }
    return $out;
}
/** Eine Zeile (voice_line): null = kein Zugang, kein Raum, Sprachräume aus */
function gv_room_line(array $who, array $user, string $kind, string $ref): ?array {
    return gv_room_lines($who, $user, [[$kind, $ref]])[0] ?? null;
}
/**
 * Antworten von club_list / club_calendar (GhostCommunity) um „voice_line“ ergänzen: Clubs, in denen ich Mitglied bin, und Events mit Sprachraum.
 * Die Sprache darf die Club-Liste nie stören.
 */
function gv_club_lines(array $who, array $user, string $act, array $res): array {
    if (empty($res['items']) || !is_array($res['items'])) return $res;
    try {
        $want = [];
        foreach ($res['items'] as $i => $x) {
            if ($act === 'list' && in_array($x['my_role'] ?? '', ['owner', 'mod', 'member'], true)) $want[$i] = ['club', (string)$x['id']];
            if ($act === 'calendar' && !empty($x['voice']) && ($x['voice_until'] ?? 0) > time()) $want[$i] = ['event', (string)$x['id']];
        }
        if ($want) foreach (nc_person_cached(fn() => gv_room_lines($who, $user, $want)) as $i => $line) $res['items'][$i]['voice_line'] = $line;
    } catch (Throwable $e) { error_log('gv_club_lines: ' . get_class($e) . ' ' . $e->getMessage()); }
    return $res;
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
    $n += $st->rowCount();
    // gelöschte Konten: eine Sperre bleibt nur, solange sie gilt und die Person wiedererkennbar ist
    foreach (gv_db()->query('SELECT l.user_id, l.until, l.gone, u.id FROM voice_locks l LEFT JOIN users u ON u.id = l.user_id WHERE u.id IS NULL OR l.gone = 1')->fetchAll(PDO::FETCH_NUM) as [$uid, $until, $gone, $alive]) {
        if ($alive === null && ((int)$until === 0 || (int)$until > time()) && gv_link_kept((int)$uid)) continue;
        $st = gv_db()->prepare('DELETE FROM voice_locks WHERE user_id = ? AND gone = ?'); $st->execute([$uid, $gone]);
        $n += $st->rowCount();
    }
    return $n;
}

/** Gibt es zu einem gelöschten Konto noch eine VRChat-Zuordnung (gid_forget_user), über die sich die Person wiedererkennen lässt? Lesefehler werfen. */
function gv_link_kept(int $uid): bool {
    require_once __DIR__ . '/nexuscomm.php';
    nc_gid_merges_schema();
    $st = nc_db()->prepare('SELECT COUNT(*) FROM gid_merges WHERE user_id = 0 AND gn_id = ?'); $st->execute(['gn_' . $uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}
/**
 * Konto löschen (kl_schritte, nach „ghostid“): Eine aktive Sperre bleibt nur, wenn die VRChat-Zuordnung geblieben ist (sonst hebt Löschen +
 * Neuanlegen sie auf). Ohne VRChat ließe sich die Person nie wiedererkennen – dann geht die Zeile samt Grund mit. „Von wem“ entfällt immer.
 */
function gv_forget_locks(int $uid): void {
    $db = gv_db();
    $db->prepare('UPDATE voice_locks SET by_id = 0 WHERE by_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM voice_locks WHERE user_id = ? AND until > 0 AND until <= ?')->execute([$uid, time()]);
    $db->prepare(gv_link_kept($uid) ? 'UPDATE voice_locks SET gone = 1 WHERE user_id = ?' : 'DELETE FROM voice_locks WHERE user_id = ?')->execute([$uid]);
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
