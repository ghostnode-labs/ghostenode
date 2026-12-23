<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity: Freundes-Log (E7-1). Eigener Verlauf neuer Freundschaften, Folgen und gemeinsam zugesagter Events. Einhängepunkte: gchooks.php.
 * Standard aus. Nichts wird ohne gültige Einwilligung (gcprivacy.php) gespeichert oder gezeigt; geprüft wird beim Schreiben, beim Lesen und
 * täglich (gf_care – Sicherheitsnetz, weil Ereignis-Fehler nur protokolliert werden). Nichts wird nachgetragen: Ein Eintrag zählt nur, wenn er
 * nicht älter ist als jede Zustimmung, auf der er beruht (gilt auch, wenn eine VRChat-Kennung an ein anderes Konto übergeht).
 * Nie: entfolgt/blockiert durch andere, online, Orte. Keine Namen gespeichert (kommen live).
 *
 * gc_friendlog.kind: follow_out, unfollow_out (nur ich) · friend · follow_in (die andere Person hat follow_visible an) · meet (beide meet_on, befreundet)
 *   · clear (Marke „Alles löschen“, nie sichtbar: verhindert, dass gf_care gelöschte Events der letzten 48 h neu anlegt).
 */
require_once __DIR__ . '/nexuscomm.php';
require_once __DIR__ . '/gcprivacy.php';
require_once __DIR__ . '/gchooks.php';

const GF_MAX = 500;                  // Einträge je Person
const GF_MEET_WINDOW = 48 * 3600;    // so lange nach Event-Ende legt gf_care „meet“ an
const GF_FIELDS = ['log_on', 'log_days', 'follow_visible', 'meet_on'];

function gf_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('gcfriendlog_schema', '0') === '1') return;
    nc_db()->exec("
        CREATE TABLE IF NOT EXISTS gc_friendlog (id INTEGER PRIMARY KEY AUTOINCREMENT, vrc_id TEXT NOT NULL, at INTEGER NOT NULL DEFAULT 0, kind TEXT NOT NULL DEFAULT '', other TEXT NOT NULL DEFAULT '', ref INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_gc_friendlog ON gc_friendlog(vrc_id, id);
        CREATE INDEX IF NOT EXISTS idx_gc_friendlog_other ON gc_friendlog(other);
    ");
    set_setting('gcfriendlog_schema', '1');
}
function gf_db(): PDO { gf_schema(); return nc_db(); }
/** Gibt es schon etwas zu löschen? (Widerruf und Blockieren legen keine Tabelle an) */
function gf_exists(): bool { return setting('gcfriendlog_schema', '0') === '1' || isset(array_flip(db_tables(nc_db()))['gc_friendlog']); }
function gf_run(string $sql, array $args = []): PDOStatement { $st = gf_db()->prepare($sql); $st->execute($args); return $st; }

/**
 * Wirksame Einwilligungen vieler Kennungen: [Kennung => [Zweck => [Zeitpunkt, Konto], 'days' => Aufbewahrung]]. Fehlender Zweck = aus.
 * Lesefehler werfen (gf_care löscht dann nichts, die Ansicht zeigt nichts).
 */
function gf_consents(array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map(fn($x) => strtolower((string)$x), $ids), 'strlen')));
    $out = [];
    foreach ($ids as $id) $out[$id] = ['days' => (int)GP_FIELDS['log_days'][2]];
    $db = gp_db();
    foreach (array_chunk($ids, 500) as $part) {
        $st = $db->prepare('SELECT uid, vrc_id, k, v, ver, at FROM gc_privacy WHERE vrc_id IN (' . implode(', ', array_fill(0, count($part), '?')) . ')');
        $st->execute($part);
        foreach (gp_bound($st->fetchAll(PDO::FETCH_ASSOC)) as $r) {
            $k = (string)$r['k']; $id = strtolower((string)$r['vrc_id']);
            if (!isset(GP_FIELDS[$k])) continue;
            $v = gp_effective($k, $r);
            if ($k === 'log_days') $out[$id]['days'] = (int)$v;
            elseif ($v === '1') $out[$id][$k] = [(int)$r['at'], (int)$r['uid']];
        }
    }
    return $out;
}
/** Darf dieser Eintrag (Besitzer $c, andere Person $o laut gf_consents) gespeichert und gezeigt werden? */
function gf_allowed(array $row, array $c, array $o): bool {
    $at = (int)$row['at']; $since = fn(array $x, string $f) => isset($x[$f]) && $at >= $x[$f][0];
    if (!$since($c, 'log_on')) return false;
    return match ((string)$row['kind']) {
        'follow_out', 'unfollow_out', 'friend', 'clear' => true,
        'follow_in' => $since($o, 'follow_visible'),
        'meet' => $since($c, 'meet_on') && $since($o, 'meet_on'),
        default => false,
    };
}
/** Person nicht anzeigen: gesperrt (Nexus oder Community) oder kein aktives Konto mehr. Mehrfach je Person aufrufen vermeiden (mehrere Abfragen) */
function gf_hidden(string $id): bool {
    $own = !is_array($GLOBALS['__nc_person_cache'] ?? null);
    if ($own) $GLOBALS['__nc_person_cache'] = [];   // alle Kennungen der Person nur einmal ermitteln
    try {
        if (nc_person_banned($id) || !empty(nc_sanction($id)['banned'])) return true;
        require_once __DIR__ . '/vrchat.php';
        $uids = nc_site_uids($id);   // auch nur über die App verknüpfte Konten
    } finally { if ($own) unset($GLOBALS['__nc_person_cache']); }
    if (!$uids) return false;   // Person nur aus der App, ohne GhostID
    $st = site_db()->prepare('SELECT COUNT(*) FROM users WHERE active <> 0 AND id IN (' . implode(', ', array_fill(0, count($uids), '?')) . ')');
    $st->execute($uids); $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n === 0;
}
/**
 * „meet“-Einträge einer Kennung, die noch stimmen: [Zeilen-Nummer => Event-Titel]. Weg fallen: Event gelöscht, abgesagt oder in die Zukunft verlegt,
 * Club gelöscht/nicht gelistet/18+, sensibles Event, Zusage einer der beiden Personen nicht mehr da.
 */
function gf_meets(string $id): array {
    require_once __DIR__ . '/clubs.php';
    cl_db();
    $out = [];
    foreach (gf_run('SELECT ' . GQ_LOG_COLS . ", l.id AS row_id FROM gc_friendlog l JOIN club_events e ON e.id = l.ref JOIN clubs c ON c.id = e.club_id
        JOIN club_rsvp a ON a.event_id = e.id AND a.vrc_id = l.vrc_id AND a.status = 'going' JOIN club_rsvp b ON b.event_id = e.id AND b.vrc_id = l.other AND b.status = 'going'
        WHERE l.vrc_id = ? AND l.kind = 'meet' AND e.status = 'active' AND c.status = 'active' AND e.ends < ?", [$id, time()])->fetchAll(PDO::FETCH_ASSOC) as $e)
        if (gq_loggable($e)) $out[(int)$e['row_id']] = (string)$e['title'];
    return $out;
}

/** Fristen und Obergrenze einer Person anwenden; $since = Beginn der geltenden Einwilligung. Rückgabe: gelöschte Zeilen */
function gf_prune(string $id, int $days, int $since): int {
    $n = gf_run('DELETE FROM gc_friendlog WHERE vrc_id = ? AND at < ?', [$id, max($since, time() - $days * 86400)])->rowCount();
    $over = gf_run("SELECT id FROM gc_friendlog WHERE vrc_id = ? AND kind <> 'clear' ORDER BY at DESC, id DESC LIMIT 100000 OFFSET " . GF_MAX, [$id])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($over as $x) $n += gf_run('DELETE FROM gc_friendlog WHERE id = ?', [(int)$x])->rowCount();
    return $n;
}
/** Eintrag schreiben – nur aufrufen, wenn die Einwilligungen geprüft sind ($c = die der Besitzerperson) */
function gf_add(string $id, array $c, string $kind, string $other, int $at): void {
    gf_run('INSERT INTO gc_friendlog (vrc_id, at, kind, other) VALUES (?, ?, ?, ?)', [$id, $at, $kind, $other]);
    gf_prune($id, $c['days'], $c['log_on'][0]);
}
function gf_has(string $id, string $other, array $kinds): bool {
    $st = gf_run('SELECT COUNT(*) FROM gc_friendlog WHERE vrc_id = ? AND other = ? AND kind IN (' . implode(', ', array_fill(0, count($kinds), '?')) . ')', array_merge([$id, $other], $kinds));
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}

// ---------------------------------------------------------------- Ereignisse

/**
 * Folgen/Entfolgen. Die ANDERE Person bekommt nie etwas über ein Entfolgen – auch nicht indirekt: Steht sie schon mit mir im Log, entsteht bei
 * erneutem Folgen dort kein zweiter Eintrag.
 */
function gf_on_follow(string $me, string $target, bool $on, bool $changed): void {
    $me = strtolower($me); $target = strtolower($target);
    if (!$changed || $me === '' || $target === '' || $me === $target) return;
    $c = gf_consents([$me, $target]); $a = $c[$me]; $b = $c[$target]; $now = time();
    if (!$on) { if (isset($a['log_on'])) gf_add($me, $a, 'unfollow_out', $target, $now); return; }
    if (!isset($a['log_on']) && !isset($b['log_on'])) return;
    $st = nc_db()->prepare('SELECT COUNT(*) FROM comm_follows WHERE vrc_id = ? AND target = ?'); $st->execute([$target, $me]);
    $friend = (int)$st->fetchColumn() > 0; $st->closeCursor();
    if (isset($a['log_on'])) { gf_add($me, $a, 'follow_out', $target, $now); if ($friend) gf_add($me, $a, 'friend', $target, $now); }
    if (!isset($b['log_on'])) return;
    if (isset($a['follow_visible']) && !gf_has($target, $me, ['follow_in', 'friend'])) gf_add($target, $b, 'follow_in', $me, $now);
    if ($friend && !gf_has($target, $me, ['friend'])) gf_add($target, $b, 'friend', $me, $now);
}
/** Blockieren löscht die Einträge beider Seiten übereinander */
function gf_on_block(string $me, string $target, bool $on): void {
    if (!$on || !gf_exists()) return;
    $me = strtolower($me); $target = strtolower($target);
    gf_run('DELETE FROM gc_friendlog WHERE (vrc_id = ? AND other = ?) OR (vrc_id = ? AND other = ?)', [$me, $target, $target, $me]);
}
/** Schalter geändert oder Einwilligung von selbst beendet: abhängige Einträge sofort löschen (auch beim Gegenüber) */
function gf_on_privacy(string $id, string $field, string $old, string $new): void {
    if (!in_array($field, GF_FIELDS, true) || !gf_exists()) return;
    $id = strtolower($id);
    if ($field === 'log_on') {
        // beim Einschalten alles (kein Nachtragen); beim Ende alles, was nicht zu einer inzwischen neu gegebenen Einwilligung gehört
        $since = $new === '1' ? null : (gf_consents([$id])[$id]['log_on'][0] ?? null);
        if ($since === null) gf_run('DELETE FROM gc_friendlog WHERE vrc_id = ?', [$id]);
        else gf_run('DELETE FROM gc_friendlog WHERE vrc_id = ? AND at < ?', [$id, $since]);
    } elseif ($field === 'follow_visible' && $new !== '1') gf_run("DELETE FROM gc_friendlog WHERE other = ? AND kind = 'follow_in'", [$id]);
    elseif ($field === 'meet_on' && $new !== '1') gf_run("DELETE FROM gc_friendlog WHERE (vrc_id = ? OR other = ?) AND kind = 'meet'", [$id, $id]);
    elseif ($field === 'log_days') {
        $c = gf_consents([$id])[$id];
        if (isset($c['log_on'])) gf_prune($id, $c['days'], $c['log_on'][0]);
    }
}

// ---------------------------------------------------------------- Aufräumen (täglich, „gccare“)

/** „meet“ für Events, die in den letzten 48 h endeten (nur gq_loggable); Wiederholung erkennt ref + other. Läuft nie doppelt (Sperre in tasks_run) */
function gf_meet(): int {
    require_once __DIR__ . '/clubs.php';
    $db = cl_db(); $now = time(); $n = 0; $hidden = $block = $clear = $touched = [];
    $st = $db->prepare('SELECT ' . GQ_LOG_COLS . " FROM club_events e JOIN clubs c ON c.id = e.club_id WHERE e.status = 'active' AND c.status = 'active' AND c.listed = 1 AND c.adult = 0 AND e.ends < ? AND e.ends >= ?");
    $st->execute([$now, $now - GF_MEET_WINDOW]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ev) {
        if (!gq_loggable($ev)) continue;
        $end = (int)$ev['ends']; $ref = (int)$ev['id'];
        $q = $db->prepare("SELECT vrc_id FROM club_rsvp WHERE event_id = ? AND status = 'going'"); $q->execute([$ref]);
        $c = array_filter(gf_consents($q->fetchAll(PDO::FETCH_COLUMN)), fn($x) => isset($x['meet_on']) && $end >= $x['meet_on'][0]);
        if (count($c) < 2) continue;
        foreach ($c as $me => $mine) {
            $me = (string)$me;
            if (!isset($mine['log_on']) || $end < $mine['log_on'][0] || $end < $now - $mine['days'] * 86400) continue;
            $clear[$me] ??= (int)gf_run("SELECT COALESCE(MAX(at), 0) FROM gc_friendlog WHERE vrc_id = ? AND kind = 'clear'", [$me])->fetchAll(PDO::FETCH_COLUMN)[0];
            if ($clear[$me] >= $end) continue;
            // befreundet zum Event-Ende: beide Folgen-Richtungen bestanden da schon
            $f = nc_db()->prepare('SELECT f.target FROM comm_follows f JOIN comm_follows g ON g.vrc_id = f.target AND g.target = f.vrc_id WHERE f.vrc_id = ? AND f.created <= ? AND g.created <= ?');
            $f->execute([$me, $end, $end]);
            $new = array_filter(array_map('strtolower', $f->fetchAll(PDO::FETCH_COLUMN)), fn($o) => $o !== $me && isset($c[$o]));
            if (!$new) continue;
            $new = array_diff($new, gf_run("SELECT other FROM gc_friendlog WHERE vrc_id = ? AND kind = 'meet' AND ref = ?", [$me, $ref])->fetchAll(PDO::FETCH_COLUMN));
            $block[$me] ??= gid_block_set($me);
            foreach ($new as $other) {
                if (isset($block[$me][$other]) || ($hidden[$other] ??= gf_hidden($other))) continue;
                gf_run('INSERT INTO gc_friendlog (vrc_id, at, kind, other, ref) VALUES (?, ?, ?, ?, ?)', [$me, $end, 'meet', $other, $ref]);
                $touched[$me] = $mine; $n++;
            }
        }
    }
    foreach ($touched as $me => $mine) gf_prune((string)$me, $mine['days'], $mine['log_on'][0]);
    return $n;
}
/** In Gruppen von 50 Logs (je höchstens 500 Einträge), damit Speicher und Abfragen auch bei vielen Mitgliedern klein bleiben */
function gf_care(): int {
    gf_schema();
    require_once __DIR__ . '/ghostid.php';
    $n = 0; $now = time();
    foreach (array_chunk(gf_run('SELECT DISTINCT vrc_id FROM gc_friendlog')->fetchAll(PDO::FETCH_COLUMN), 50) as $ids) {
        // erst die Einträge, dann die Einwilligungen lesen: ein Widerruf dazwischen kann so nie übersehen werden
        $logs = [];
        foreach (gf_run('SELECT id, vrc_id, at, kind, other FROM gc_friendlog WHERE vrc_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY at DESC, id DESC', $ids)->fetchAll(PDO::FETCH_ASSOC) as $r) $logs[(string)$r['vrc_id']][] = $r;
        $c = gf_consents(array_merge($ids, ...array_map(fn($x) => array_column($x, 'other'), array_values($logs))));
        foreach ($logs as $id => $rows) {
            $id = (string)$id; $me = strtolower($id); $mine = $c[$me] ?? []; $gone = []; $keep = 0;
            $block = gid_block_set($me);
            $meets = in_array('meet', array_column($rows, 'kind'), true) ? gf_meets($id) : [];
            foreach ($rows as $r) {
                $o = strtolower((string)$r['other']); $at = (int)$r['at']; $kind = (string)$r['kind'];
                $ok = gf_allowed($r, $mine, $c[$o] ?? []) && $at >= $now - $mine['days'] * 86400;
                if ($kind === 'clear') $ok = $ok && $at >= $now - GF_MEET_WINDOW - 86400;
                else $ok = $ok && $o !== '' && $o !== $me && !isset($block[$o]) && ($kind !== 'meet' || isset($meets[(int)$r['id']])) && ++$keep <= GF_MAX;
                if (!$ok) $gone[] = (int)$r['id'];
            }
            foreach (array_chunk($gone, 500) as $part) $n += gf_run('DELETE FROM gc_friendlog WHERE id IN (' . implode(', ', array_fill(0, count($part), '?')) . ')', $part)->rowCount();
        }
    }
    return $n + gf_meet();
}

// ---------------------------------------------------------------- Lesen

/** Sichtbare Einträge einer Kennung, neueste zuerst; $uid: nur, wenn die Einwilligung diesem Konto gehört */
function gf_visible(string $id, int $uid): array {
    $id = strtolower($id);
    if (!gf_exists()) return [];
    $mine = gf_consents([$id])[$id];
    if (!isset($mine['log_on']) || $mine['log_on'][1] !== $uid) return [];
    $rows = gf_run("SELECT id, at, kind, other FROM gc_friendlog WHERE vrc_id = ? AND at >= ? AND kind <> 'clear' ORDER BY at DESC, id DESC LIMIT " . GF_MAX,
        [$id, max($mine['log_on'][0], time() - $mine['days'] * 86400)])->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    require_once __DIR__ . '/ghostid.php';
    $c = gf_consents(array_column($rows, 'other'));
    $block = gid_block_set($id); $hidden = $seen = [];
    $events = in_array('meet', array_column($rows, 'kind'), true) ? gf_meets($id) : [];
    $out = [];
    foreach ($rows as $r) {
        $o = strtolower((string)$r['other']); $kind = (string)$r['kind'];
        if ($o === '' || $o === $id || isset($block[$o]) || !gf_allowed($r, $mine, $c[$o] ?? [])) continue;
        if ($kind === 'meet' && !isset($events[(int)$r['id']])) continue;
        if ($hidden[$o] ??= gf_hidden($o)) continue;
        $e = ['at' => (int)$r['at'], 'kind' => $kind, 'other' => $o] + ($kind === 'meet' ? ['event' => $events[(int)$r['id']]] : []);
        if (isset($seen[$key = implode('|', $e)])) continue;   // beide folgen sich im selben Moment → nur einmal zeigen
        $seen[$key] = true; $out[] = $e;
    }
    return $out;
}
/** Ansicht: Schalter + Verlauf mit Namen (live) */
function gf_get(array $who, array $user): array {
    $set = array_intersect_key(gp_own($who, $user), array_flip(GF_FIELDS));
    $items = gf_visible((string)$who['vrc_id'], (int)($who['_gid'] ?? 0));
    $names = [];
    foreach (array_chunk(array_values(array_unique(array_column($items, 'other'))), 500) as $part) {
        $st = nc_db()->prepare('SELECT vrc_id, display_name FROM nexus_accounts WHERE vrc_id IN (' . implode(', ', array_fill(0, count($part), '?')) . ')'); $st->execute($part);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $names[strtolower((string)$r['vrc_id'])] = (string)$r['display_name'];
    }
    foreach ($items as &$i) { $i['name'] = $names[$i['other']] ?? ''; $i['other'] = nx_cid_out($i['other']); }
    unset($i);
    return ['settings' => $set, 'items' => $items, 'preview' => !empty($user['preview'])];
}

/** flog_get · flog_set (k, v) · flog_clear */
function gf_action(array $who, string $sub, array $in, array $user): array {
    require_once __DIR__ . '/ghostid.php';
    if ($sub === 'get') return gf_get($who, $user);
    if ($sub === 'set') {   // „Ansicht als Rolle“: gp_set lässt nur den Widerruf durch
        $k = is_string($in['k'] ?? null) ? $in['k'] : '';
        if (!in_array($k, GF_FIELDS, true)) throw new GidError('Unbekannte Einstellung.');
        gp_set($who, $k, $in['v'] ?? null, $user);
        return gf_get($who, $user) + ['msg' => 'Gespeichert.'];
    }
    if ($sub === 'clear') {
        gch_need_real($user);
        $id = strtolower((string)$who['vrc_id']);
        if (gf_exists()) {
            gf_run('DELETE FROM gc_friendlog WHERE vrc_id = ?', [$id]);
            if (gp_on($id, 'log_on')) gf_run("INSERT INTO gc_friendlog (vrc_id, at, kind) VALUES (?, ?, 'clear')", [$id, time()]);
        }
        return gf_get($who, $user) + ['msg' => 'Verlauf gelöscht.'];
    }
    throw new GidError('Unbekannte Aktion.');
}

/** Datenexport: nur die eigenen, auch in der Ansicht sichtbaren Einträge; andere Personen als öffentliche Kennung */
function gf_export(array $ids, int $uid): array {
    $out = [];
    foreach ($ids as $id) foreach (gf_visible((string)$id, $uid) as $e) { $e['other'] = nx_cid_out($e['other']); $out[] = ['vrc_id' => (string)$id] + $e; }
    return ['entries' => $out];
}
