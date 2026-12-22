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
/** Person nicht anzeigen: gesperrt (Nexus oder Community) oder Konto deaktiviert */
function gf_hidden(string $id): bool {
    if (nc_person_banned($id) || !empty(nc_sanction($id)['banned'])) return true;
    require_once __DIR__ . '/ghostid.php';
    require_once __DIR__ . '/vrchat.php';
    $uids = ($u = gid_uid_of($id)) ? [$u] : vrc_users_for($id);
    if (!$uids) return false;
    $st = site_db()->prepare('SELECT COUNT(*) FROM users WHERE active <> 0 AND id IN (' . implode(', ', array_fill(0, count($uids), '?')) . ')');
    $st->execute($uids); $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n === 0;
}

/** Fristen und Obergrenze einer Person anwenden; $since = Beginn der geltenden Einwilligung. Rückgabe: gelöschte Zeilen */
function gf_prune(string $id, int $days, int $since): int {
    $n = gf_run('DELETE FROM gc_friendlog WHERE vrc_id = ? AND at < ?', [$id, max($since, time() - $days * 86400)])->rowCount();
    $over = gf_run("SELECT id FROM gc_friendlog WHERE vrc_id = ? AND kind <> 'clear' ORDER BY at DESC, id DESC LIMIT 100000 OFFSET " . GF_MAX, [$id])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($over as $x) $n += gf_run('DELETE FROM gc_friendlog WHERE id = ?', [(int)$x])->rowCount();
    return $n;
}
/** Eintrag schreiben – nur aufrufen, wenn die Einwilligungen geprüft sind ($c = die der Besitzerperson) */
function gf_add(string $id, array $c, string $kind, string $other, int $at, int $ref = 0): void {
    gf_run('INSERT INTO gc_friendlog (vrc_id, at, kind, other, ref) VALUES (?, ?, ?, ?, ?)', [$id, $at, $kind, $other, $ref]);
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

/** „meet“ für Events, die in den letzten 48 h endeten (nur gelistete, jugendfreie Clubs); Wiederholung erkennt ref + other */
function gf_meet(): int {
    require_once __DIR__ . '/clubs.php';
    $db = cl_db(); $now = time(); $n = 0;
    $st = $db->prepare("SELECT e.id, e.ends FROM club_events e JOIN clubs c ON c.id = e.club_id WHERE e.status = 'active' AND c.status = 'active' AND c.listed = 1 AND c.adult = 0 AND e.ends < ? AND e.ends >= ?");
    $st->execute([$now, $now - GF_MEET_WINDOW]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ev) {
        $end = (int)$ev['ends']; $ref = (int)$ev['id'];
        $q = $db->prepare("SELECT vrc_id FROM club_rsvp WHERE event_id = ? AND status = 'going'"); $q->execute([$ref]);
        $going = array_map(fn($x) => strtolower((string)$x), $q->fetchAll(PDO::FETCH_COLUMN));
        $c = array_filter(gf_consents($going), fn($x) => isset($x['meet_on']) && $end >= $x['meet_on'][0]);
        if (count($c) < 2) continue;
        foreach ($c as $me => $mine) {
            $me = (string)$me;
            if (!isset($mine['log_on']) || $end < $mine['log_on'][0] || $end < time() - $mine['days'] * 86400) continue;
            $m = gf_run("SELECT COUNT(*) FROM gc_friendlog WHERE vrc_id = ? AND kind = 'clear' AND at >= ?", [$me, $end]); $cleared = (int)$m->fetchColumn() > 0; $m->closeCursor();
            if ($cleared) continue;
            // befreundet zum Event-Ende: beide Folgen-Richtungen bestanden da schon
            $f = nc_db()->prepare('SELECT f.target FROM comm_follows f JOIN comm_follows g ON g.vrc_id = f.target AND g.target = f.vrc_id WHERE f.vrc_id = ? AND f.created <= ? AND g.created <= ?');
            $f->execute([$me, $end, $end]);
            foreach ($f->fetchAll(PDO::FETCH_COLUMN) as $other) {
                $other = strtolower((string)$other);
                if ($other === $me || !isset($c[$other]) || gch_blocked($me, $other) || gf_hidden($other)) continue;
                $h = gf_run("SELECT COUNT(*) FROM gc_friendlog WHERE vrc_id = ? AND kind = 'meet' AND ref = ? AND other = ?", [$me, $ref, $other]); $has = (int)$h->fetchColumn() > 0; $h->closeCursor();
                if ($has) continue;
                gf_add($me, $mine, 'meet', $other, $end, $ref); $n++;
            }
        }
    }
    return $n;
}
function gf_care(): int {
    gf_schema();
    $n = 0;
    $ids = gf_run('SELECT DISTINCT vrc_id FROM gc_friendlog')->fetchAll(PDO::FETCH_COLUMN);
    $others = gf_run("SELECT DISTINCT other FROM gc_friendlog WHERE other <> ''")->fetchAll(PDO::FETCH_COLUMN);
    $c = gf_consents(array_merge($ids, $others));
    foreach ($ids as $id) {   // ohne gültiges log_on alles weg, sonst Fristen und Obergrenze
        $x = $c[strtolower((string)$id)] ?? [];
        if (!isset($x['log_on'])) $n += gf_run('DELETE FROM gc_friendlog WHERE vrc_id = ?', [$id])->rowCount();
        else $n += gf_prune((string)$id, $x['days'], $x['log_on'][0]);
    }
    $blocked = [];
    foreach (gf_run("SELECT id, vrc_id, at, kind, other FROM gc_friendlog WHERE kind <> 'clear'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $me = strtolower((string)$r['vrc_id']); $o = strtolower((string)$r['other']);
        $pair = $me . '|' . $o;
        $blocked[$pair] ??= $me === $o || gch_blocked($me, $o);
        if ($blocked[$pair] || !gf_allowed($r, $c[$me] ?? [], $c[$o] ?? [])) $n += gf_run('DELETE FROM gc_friendlog WHERE id = ?', [(int)$r['id']])->rowCount();
    }
    $n += gf_run("DELETE FROM gc_friendlog WHERE kind = 'clear' AND at < ?", [time() - GF_MEET_WINDOW - 86400])->rowCount();
    return $n + gf_meet();
}

// ---------------------------------------------------------------- Lesen

/** Sichtbare Einträge einer Kennung, neueste zuerst; $uid: nur, wenn die Einwilligung diesem Konto gehört */
function gf_visible(string $id, int $uid): array {
    $id = strtolower($id);
    if (!gf_exists()) return [];
    $mine = gf_consents([$id])[$id];
    if (!isset($mine['log_on']) || $mine['log_on'][1] !== $uid) return [];
    $rows = gf_run("SELECT at, kind, other, ref FROM gc_friendlog WHERE vrc_id = ? AND at >= ? AND kind <> 'clear' ORDER BY at DESC, id DESC LIMIT " . GF_MAX,
        [$id, max($mine['log_on'][0], time() - $mine['days'] * 86400)])->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return [];
    require_once __DIR__ . '/ghostid.php';
    $c = gf_consents(array_column($rows, 'other'));
    $block = gid_block_set($id); $hidden = []; $events = [];
    $refs = array_values(array_unique(array_map(fn($r) => (int)$r['ref'], array_filter($rows, fn($r) => $r['kind'] === 'meet'))));
    if ($refs) {   // nur, solange das Event nicht abgesagt und der Club gelistet und jugendfrei ist
        require_once __DIR__ . '/clubs.php';
        $st = cl_db()->prepare("SELECT e.id, e.title FROM club_events e JOIN clubs c ON c.id = e.club_id WHERE e.status = 'active' AND c.status = 'active' AND c.listed = 1 AND c.adult = 0 AND e.id IN (" . implode(', ', array_fill(0, count($refs), '?')) . ')');
        $st->execute($refs);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) $events[(int)$e['id']] = (string)$e['title'];
    }
    $out = [];
    foreach ($rows as $r) {
        $o = strtolower((string)$r['other']);
        if ($o === '' || $o === $id || isset($block[$o]) || !gf_allowed($r, $mine, $c[$o] ?? [])) continue;
        if ($hidden[$o] ??= gf_hidden($o)) continue;
        $e = ['at' => (int)$r['at'], 'kind' => (string)$r['kind'], 'other' => $o];
        if ($r['kind'] === 'meet') { if (!isset($events[(int)$r['ref']])) continue; $e['event'] = $events[(int)$r['ref']]; }
        $out[] = $e;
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
    if ($sub === 'set') {
        gch_need_real($user);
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
