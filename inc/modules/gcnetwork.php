<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity: Gemeinsames Netzwerk (E7-2). Wer von meinen Freunden (gegenseitiges Folgen) kennt wen? Einhängepunkt: gchooks.php (net_get).
 * Nur berechnet, nie gespeichert – kein Schema, keine eigene Tabelle. Die Antwort gibt es nur an die angemeldete Person selbst: nie in API,
 * Föderation, Suche oder Bot (tools/tests/gcnetwork_test.php hält das fest).
 *
 * Regeln:
 *  - Knoten: genau meine Freundesliste (gid_friends: ohne Blockierte in beide Richtungen), die ersten GN_MAX nach Name.
 *  - Gesperrte, deaktivierte und abgelaufene Konten zählen wie net_on aus: keine Linie, kein Club. Sie fehlen NICHT, denn in der Freundesliste stehen
 *    sie auch – ein Unterschied zwischen beiden Listen würde die Sperre verraten.
 *  - Kante B–C: nur bei gegenseitigem Folgen, net_on (gcprivacy.php) bei B UND C und ohne Blockierung zwischen den beiden.
 *  - Club-Gruppen: nur Clubs, in denen ich und die Person aktiv Mitglied sind, nur Personen mit net_on; nie 18+, nie nicht gelistet, nie mit
 *    queerem oder anderem sensiblen Bezug (Art. 9 DSGVO; eine Erkennung für alles: gq_club_sensitive und der Merker nolog in gcqueer.php).
 *  - Die Antwort sagt nichts darüber, wer net_on aus hat oder gesperrt ist (keine Zahl verborgener Einträge, beides sieht gleich aus).
 *  - Fail closed: Lässt sich eine Sperre oder Blockierung nicht prüfen, gibt es einen Fehler statt eines Netzes.
 * Abfragen sind gebündelt (je 500 Kennungen eine Runde); nur die öffentliche Kennung wird je Person gelesen und beim allerersten Mal angelegt.
 * Bremse: GC_RATE (10/min).
 */
require_once __DIR__ . '/nexuscomm.php';
require_once __DIR__ . '/gcprivacy.php';
require_once __DIR__ . '/gchooks.php';

const GN_MAX = 200;

/** Ergebnis einer Abfrage mit „(?)“-Listen (je Platzhalter eine Liste), in Teilen zu 500 */
function gnet_in(PDO $db, string $sql, array $ids, array $pre = []): array {
    $out = [];
    foreach (array_chunk(array_values($ids), 500) as $part) {
        $st = $db->prepare(str_replace('(?)', '(' . implode(', ', array_fill(0, count($part), '?')) . ')', $sql));
        $st->execute(array_merge($pre, $part));
        foreach ($st->fetchAll(PDO::FETCH_NUM) as $r) $out[] = $r;
    }
    return $out;
}

/** Vorhandene Konten: [uid => benutzbar?] (aktiv und nicht abgelaufen – nur dann kann die Person selbst widerrufen) */
function gnet_alive(array $uids): array {
    require_once __DIR__ . '/../core/security.php';
    $out = [];
    foreach (gnet_in(site_db(), 'SELECT id, active, expires_at FROM users WHERE id IN (?)', $uids) as [$u, $a, $x]) $out[(int)$u] = (int)$a !== 0 && !user_expired(['expires_at' => $x]);
    return $out;
}
/**
 * Alle Kennungen je Person, gebündelt – dasselbe Ergebnis wie nc_person_ids() (nexuscomm.php) für jede einzeln.
 * Rückgabe: [$alias (Kennung => Liste), $now (Kennung => Konten, die sie heute tragen)]. Lesefehler werfen.
 */
function gnet_aliases(array $ids): array {
    require_once __DIR__ . '/ghostid.php';
    nc_gid_merges_schema();
    $db = nc_db(); $low = fn($v) => strtolower(trim((string)$v));
    $gn = $vr = [];
    foreach ($ids as $id) if ($u = gid_uid_of($id)) $gn[$id] = $u; else $vr[] = $id;

    $uids = $now = [];   // VRChat-ID => [uid => true] (mit Geschichte / nur heute)
    if ($vr) {
        foreach (['SELECT vrc_id, user_id FROM accounts WHERE LOWER(vrc_id) IN (?)', 'SELECT vrc_id, gn_uid FROM nexus_devices WHERE gn_uid > 0 AND LOWER(vrc_id) IN (?)'] as $sql)
            foreach (gnet_in($db, $sql, $vr) as [$v, $u]) if ((int)$u > 0) { $uids[$low($v)][(int)$u] = true; $now[$low($v)][(int)$u] = true; }
        foreach (gnet_in($db, 'SELECT vrc_id, user_id FROM gid_merges WHERE user_id > 0 AND LOWER(vrc_id) IN (?)', $vr) as [$v, $u]) $uids[$low($v)][(int)$u] = true;
    }
    $last = [];   // uid => zuletzt verbundene VRChat-ID
    foreach (setting_cache() as $k => $v) if (strncmp((string)$k, 'vrc_last_', 9) === 0 && preg_match('/^[1-9][0-9]{0,9}$/', substr((string)$k, 9))) $last[(int)substr((string)$k, 9)] = $low($v);
    $want = array_flip($vr);
    foreach ($last as $u => $v) if (isset($want[$v])) $uids[$v][$u] = true;

    $allUids = array_values($gn);
    foreach ($uids as $set) $allUids = array_merge($allUids, array_keys($set));
    $allUids = array_values(array_unique($allUids));
    $vids = []; $alive = [];
    if ($allUids) {
        foreach (['SELECT user_id, vrc_id FROM accounts WHERE user_id IN (?)', 'SELECT gn_uid, vrc_id FROM nexus_devices WHERE gn_uid IN (?)', 'SELECT user_id, vrc_id FROM gid_merges WHERE user_id IN (?)'] as $sql)
            foreach (gnet_in($db, $sql, $allUids) as [$u, $v]) $vids[(int)$u][] = $low($v);
        foreach ($allUids as $u) if (isset($last[$u])) $vids[$u][] = $last[$u];
        $alive = gnet_alive($allUids);
    }
    // Gelöschte Konten: ihre Zuordnung steht mit user_id = 0 unter der alten gn_-Kennung
    $goneOf = $old = [];
    if ($vr) foreach (gnet_in($db, 'SELECT vrc_id, gn_id FROM gid_merges WHERE user_id = 0 AND LOWER(vrc_id) IN (?)', $vr) as [$v, $g]) if (gid_uid_of($low($g))) $goneOf[$low($v)][$low($g)] = true;
    $gids = array_keys($gn);
    foreach ($goneOf as $set) $gids = array_merge($gids, array_keys($set));
    if ($gids) foreach (gnet_in($db, 'SELECT gn_id, vrc_id FROM gid_merges WHERE user_id = 0 AND gn_id IN (?)', array_unique($gids)) as [$g, $v]) $old[$low($g)][] = $low($v);
    $extra = array_values(array_diff(array_map('gid_uid_of', array_unique($gids)), array_keys($alive)));
    if ($extra) $alive += gnet_alive($extra);

    $alias = $cur = [];
    foreach ($ids as $id) {
        $al = [$id];
        if (isset($gn[$id])) {
            $u = $gn[$id];
            $al = array_merge($al, $vids[$u] ?? []);
            if (!isset($alive[$u])) $al = array_merge($al, $old[$id] ?? []);
            $cur[$id] = [$u];
        } else {
            foreach (array_keys($goneOf[$id] ?? []) as $g) {
                if (!isset($alive[gid_uid_of($g)])) $al[] = $g;
                $al = array_merge($al, $old[$g] ?? []);
            }
            foreach (array_keys($uids[$id] ?? []) as $u) { $al[] = 'gn_' . $u; $al = array_merge($al, $vids[$u] ?? []); }
            $cur[$id] = array_keys($now[$id] ?? []);
        }
        $alias[$id] = array_values(array_unique(array_filter($al, fn($x) => $x !== '' && nx_cid_ok($x))));
    }
    return [$alias, ['uids' => $cur, 'active' => $alive]];
}

/** Verbindungen nicht zeigen (gesperrt an irgendeiner Kennung der Person, Konto deaktiviert, abgelaufen oder gelöscht): [Kennung => true]. Lesefehler werfen. */
function gnet_hidden(array $ids): array {
    if (!$ids) return [];
    [$alias, $now] = gnet_aliases($ids);
    $all = array_values(array_unique(array_merge(...array_values($alias))));
    $db = nc_db(); $bad = [];
    foreach (gnet_in($db, 'SELECT vrc_id FROM nexus_accounts WHERE banned <> 0 AND vrc_id IN (?)', $all) as [$v]) $bad[strtolower((string)$v)] = true;
    foreach (gnet_in($db, 'SELECT vrc_id FROM comm_sanctions WHERE banned <> 0 AND vrc_id IN (?)', $all) as [$v]) $bad[strtolower((string)$v)] = true;
    // GhostNode-Bann (bans.php): Konto (user/alt) oder VRChat-ID (vrc)
    $users = $vrc = [];
    foreach ($all as $x) if ($u = gid_uid_of($x)) $users[] = (string)$u; else $vrc[] = $x;
    $sql = "SELECT l.value FROM ban_links l JOIN bans b ON b.id = l.ban_id WHERE b.state = 'active' AND l.kind IN ";
    if ($users) foreach (gnet_in(site_db(), $sql . "('user', 'alt') AND l.value IN (?)", $users) as [$v]) $bad['gn_' . $v] = true;
    if ($vrc) foreach (gnet_in(site_db(), $sql . "('vrc') AND l.value IN (?)", $vrc) as [$v]) $bad[strtolower((string)$v)] = true;
    $out = [];
    foreach ($ids as $id) {
        $mine = $now['uids'][$id];
        $off = gid_uid_of($id) ? empty($now['active'][$mine[0]]) : ($mine && !array_filter($mine, fn($u) => !empty($now['active'][$u])));
        if ($off || array_intersect_key(array_flip($alias[$id]), $bad)) $out[$id] = true;
    }
    return $out;
}

/**
 * Gemeinsame Clubs: [[name, members => [Kennung, …]], …] für die Personen in $on (alle mit net_on).
 * Nur aktive, gelistete, jugendfreie Clubs ohne sensiblen Bezug, in denen $me selbst aktiv ist. Ein Pride-Event oder ein dauerhaft gesperrtes
 * Event (club_events.nolog: war einmal sensibel, 18+ oder nicht gelistet) genügt, damit der Club wegbleibt.
 */
function gnet_clubs(string $me, array $on): array {
    if (!$on) return [];
    require_once __DIR__ . '/clubs.php';
    $db = cl_db();
    $st = $db->prepare("SELECT c.id, c.name, c.slug, c.descr, c.safe_space FROM club_members mine JOIN clubs c ON c.id = mine.club_id
        WHERE mine.vrc_id = ? AND mine.status = 'active' AND c.status = 'active' AND c.listed = 1 AND c.adult = 0 AND c.safe_space = 0
        AND NOT EXISTS (SELECT 1 FROM club_events e WHERE e.club_id = c.id AND (e.pride = 1 OR e.nolog = 1)) ORDER BY c.name, c.id");
    $st->execute([$me]);
    $clubs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) if (!gq_club_sensitive($c)) $clubs[(int)$c['id']] = ['name' => (string)$c['name'], 'members' => []];
    if (!$clubs) return [];
    foreach (gnet_in($db, "SELECT club_id, vrc_id FROM club_members WHERE status = 'active' AND club_id IN (" . implode(', ', array_keys($clubs)) . ') AND vrc_id IN (?)', $on) as [$c, $v]) {
        $clubs[(int)$c]['members'][] = strtolower((string)$v);
    }
    return array_values(array_filter($clubs, fn($c) => (bool)$c['members']));
}

/** Das Netz für $who (aus gid_who): nodes [{id,name}], edges [[a,b]], clubs [{name,members}], capped; Kennungen öffentlich */
function gnet_build(array $who): array {
    require_once __DIR__ . '/ghostid.php';
    $me = strtolower((string)$who['vrc_id']);
    $friends = [];
    foreach (gid_friends($who)['items'] as $f) { $id = strtolower($f['id']); if ($id !== $me && nx_cid_ok($id)) $friends[$id] = $f['name']; }
    $capped = count($friends) > GN_MAX;
    $friends = array_slice($friends, 0, GN_MAX, true);
    $ids = array_map('strval', array_keys($friends));

    $hidden = gnet_hidden($ids);   // immer für alle prüfen: ein Fehler hier darf nicht davon abhängen, wer zugestimmt hat
    $on = array_map('strval', array_keys(array_diff_key(gp_on_many($ids, 'net_on'), $hidden)));
    $edges = []; $clubs = [];
    if ($on) {
        $in = implode(', ', array_fill(0, count($on), '?'));
        $db = nc_db();
        $blocked = [];
        $st = $db->prepare("SELECT owner, blocked FROM chat_blocks WHERE owner IN ($in) AND blocked IN ($in)"); $st->execute(array_merge($on, $on));
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$a, $b]) { $a = strtolower((string)$a); $b = strtolower((string)$b); $blocked["$a|$b"] = $blocked["$b|$a"] = true; }
        $st = $db->prepare("SELECT f.vrc_id, f.target FROM comm_follows f JOIN comm_follows g ON g.vrc_id = f.target AND g.target = f.vrc_id
            WHERE f.vrc_id IN ($in) AND f.target IN ($in) AND f.vrc_id < f.target"); $st->execute(array_merge($on, $on));
        $pos = array_flip($ids);   // Reihenfolge wie in der Knotenliste (nach Name) – sonst zeigt sie, welches Konto die kleinere interne Nummer hat
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$a, $b]) {
            $a = strtolower((string)$a); $b = strtolower((string)$b);
            if (!isset($blocked["$a|$b"])) $edges[] = $pos[$a] < $pos[$b] ? [$a, $b] : [$b, $a];
        }
        usort($edges, fn($x, $y) => [$pos[$x[0]], $pos[$x[1]]] <=> [$pos[$y[0]], $pos[$y[1]]]);
        $clubs = gnet_clubs($me, $on);
    }
    $pub = [];
    foreach ($ids as $id) $pub[$id] = nx_cid_out($id);
    $nodes = [];
    foreach ($friends as $id => $name) if ($pub[$id] !== NX_GN_GONE) $nodes[] = ['id' => $pub[$id], 'name' => (string)$name];
    foreach ($clubs as &$c) {   // Reihenfolge wie in der Knotenliste (nach Name)
        $c['members'] = array_values(array_map(fn($v) => $pub[$v], array_intersect($ids, $c['members'])));
    }
    unset($c);
    return ['nodes' => $nodes, 'edges' => array_map(fn($e) => [$pub[$e[0]], $pub[$e[1]]], $edges), 'clubs' => $clubs, 'capped' => $capped];
}

/** net_get (ändern: priv_set net_on, gcprivacy.php) */
function gnet_action(array $who, string $sub, array $in, array $user): array {
    require_once __DIR__ . '/ghostid.php';
    if ($sub !== 'get') throw new GidError('Unbekannte Aktion.');
    $set = gp_own($who, $user);
    return gnet_build($who) + ['on' => !empty($set['net_on']), 'preview' => !empty($user['preview'])];
}
