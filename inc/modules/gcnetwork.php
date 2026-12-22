<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity: Gemeinsames Netzwerk (E7-2). Wer von meinen Freunden (gegenseitiges Folgen) kennt wen? Einhängepunkt: gchooks.php (net_get).
 * Nur berechnet, nie gespeichert – kein Schema, keine eigene Tabelle. Die Antwort gibt es nur an die angemeldete Person selbst: nie in API,
 * Föderation, Suche oder Bot (tools/tests/gcnetwork_test.php hält das fest).
 *
 * Regeln:
 *  - Knoten: meine Freunde ohne Blockierte (beide Richtungen), Gesperrte und deaktivierte Konten; höchstens GN_MAX.
 *  - Kante B–C: nur bei gegenseitigem Folgen, net_on (gcprivacy.php) bei B UND C und ohne Blockierung zwischen den beiden.
 *  - Club-Gruppen: nur Clubs, in denen ich und die Person aktiv Mitglied sind, nur Personen mit net_on; nie 18+, nie nicht gelistet, nie mit
 *    queerem oder anderem sensiblen Bezug (Art. 9 DSGVO, gnet_sensitive).
 *  - Die Antwort sagt nichts darüber, wer net_on aus hat (keine Zahl verborgener Einträge).
 *  - Fail closed: Lässt sich eine Sperre oder Blockierung nicht prüfen, gibt es einen Fehler statt eines Netzes.
 * Abfragen sind gebündelt (ihre Zahl wächst nicht mit der Zahl der Freunde, nur je 500 Kennungen eine Runde). Bremse: GC_RATE (10/min).
 */
require_once __DIR__ . '/nexuscomm.php';
require_once __DIR__ . '/gcprivacy.php';
require_once __DIR__ . '/gchooks.php';

const GN_MAX = 200;
/** Clubs, deren Name, Adresse oder Beschreibung darauf passt, bilden nie eine Gruppe (lieber eine Gruppe zu wenig als eine Angabe zu viel). */
const GN_SENSITIVE_RE = '/queer|lgbt|lsbt|schwul|lesb|\bgay\b|\bbi\b|bisex|pansex|asex|aromant|\btrans\b|trans[\s\-*]?(gender|ident|sex|mann|frau|person)|non[\s\-]?binar|non[\s\-]?binär|nichtbinär|\benby\b|\binter\*|intersex|\bpride\b|regenbogen|rainbow|🏳️‍🌈|🏳️‍⚧️'
    . '|selbsthilfe|therap|depress|psych|autis|\badhs\b|neurodiver|sucht|mental\s?health|\bhiv\b|behinder|disabilit'
    . '|\bchrist(en|lich|ian|ians|ianity)?\b|kirche|church|muslim|islam|jüdisch|jewish|buddhis|\bpartei\b|politi|gewerkschaft/iu';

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
        foreach (gnet_in(site_db(), 'SELECT id, active FROM users WHERE id IN (?)', $allUids) as [$u, $a]) $alive[(int)$u] = (int)$a !== 0;
    }
    // Gelöschte Konten: ihre Zuordnung steht mit user_id = 0 unter der alten gn_-Kennung
    $goneOf = $old = [];
    if ($vr) foreach (gnet_in($db, 'SELECT vrc_id, gn_id FROM gid_merges WHERE user_id = 0 AND LOWER(vrc_id) IN (?)', $vr) as [$v, $g]) if (gid_uid_of($low($g))) $goneOf[$low($v)][$low($g)] = true;
    $gids = array_keys($gn);
    foreach ($goneOf as $set) $gids = array_merge($gids, array_keys($set));
    if ($gids) foreach (gnet_in($db, 'SELECT gn_id, vrc_id FROM gid_merges WHERE user_id = 0 AND gn_id IN (?)', array_unique($gids)) as [$g, $v]) $old[$low($g)][] = $low($v);
    $extra = array_values(array_diff(array_map('gid_uid_of', array_unique($gids)), array_keys($alive)));
    if ($extra) foreach (gnet_in(site_db(), 'SELECT id, active FROM users WHERE id IN (?)', $extra) as [$u, $a]) $alive[(int)$u] = (int)$a !== 0;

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

/** Nicht anzeigen (gesperrt an irgendeiner Kennung der Person, Konto deaktiviert oder gelöscht): [Kennung => true]. Lesefehler werfen. */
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

/** Hat der Club einen Bezug, der besondere Daten (Art. 9 DSGVO) verraten könnte? $c = Zeile aus clubs */
function gnet_sensitive(array $c): bool {
    return !empty($c['safe_space']) || preg_match(GN_SENSITIVE_RE, $c['name'] . "\n" . str_replace('-', ' ', (string)$c['slug']) . "\n" . $c['descr']) !== 0;   // Fehler (false) zählt als sensibel
}

/**
 * Gemeinsame Clubs: [[name, members => [Kennung, …]], …] für die Personen in $on (alle mit net_on).
 * Nur aktive, gelistete, jugendfreie Clubs ohne sensiblen Bezug, in denen $me selbst aktiv ist.
 */
function gnet_clubs(string $me, array $on): array {
    if (!$on) return [];
    require_once __DIR__ . '/clubs.php';
    $db = cl_db();
    $st = $db->prepare("SELECT c.id, c.name, c.slug, c.descr, c.safe_space FROM club_members mine JOIN clubs c ON c.id = mine.club_id
        WHERE mine.vrc_id = ? AND mine.status = 'active' AND c.status = 'active' AND c.listed = 1 AND c.adult = 0 AND c.safe_space = 0
        AND NOT EXISTS (SELECT 1 FROM club_events e WHERE e.club_id = c.id AND e.pride = 1) ORDER BY c.name, c.id");
    $st->execute([$me]);
    $clubs = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) if (!gnet_sensitive($c)) $clubs[(int)$c['id']] = ['name' => (string)$c['name'], 'members' => []];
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
    $hidden = gnet_hidden(array_map('strval', array_keys($friends)));
    $friends = array_diff_key($friends, $hidden);
    $capped = count($friends) > GN_MAX;
    $friends = array_slice($friends, 0, GN_MAX, true);
    $ids = array_map('strval', array_keys($friends));

    $on = array_map('strval', array_keys(gp_on_many($ids, 'net_on')));
    $edges = []; $clubs = [];
    if ($on) {
        $in = implode(', ', array_fill(0, count($on), '?'));
        $db = nc_db();
        $blocked = [];
        $st = $db->prepare("SELECT owner, blocked FROM chat_blocks WHERE owner IN ($in) AND blocked IN ($in)"); $st->execute(array_merge($on, $on));
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$a, $b]) { $a = strtolower((string)$a); $b = strtolower((string)$b); $blocked["$a|$b"] = $blocked["$b|$a"] = true; }
        $st = $db->prepare("SELECT f.vrc_id, f.target FROM comm_follows f JOIN comm_follows g ON g.vrc_id = f.target AND g.target = f.vrc_id
            WHERE f.vrc_id IN ($in) AND f.target IN ($in) AND f.vrc_id < f.target"); $st->execute(array_merge($on, $on));
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$a, $b]) {
            $a = strtolower((string)$a); $b = strtolower((string)$b);
            if (!isset($blocked["$a|$b"])) $edges[] = [$a, $b];
        }
        $clubs = gnet_clubs($me, $on);
    }
    $pub = [];
    foreach ($ids as $id) $pub[$id] = nx_cid_out($id);
    $nodes = [];
    foreach ($friends as $id => $name) $nodes[] = ['id' => $pub[$id], 'name' => (string)$name];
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
