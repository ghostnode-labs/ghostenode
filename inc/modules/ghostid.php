<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostID-Zugang zur Community (Besitzerin 2026-12-18: „GhostID = Nexus-Konto“) – Entscheidungsnotiz: docs/ghostid-zugang.md.
 *
 * Ein angemeldetes Webseiten-Konto (GhostID) nutzt GhostCommunity (community.php) OHNE VRChat-Anmeldung und ohne „vrcx.access“,
 * nur mit dem Recht „community.use“. Wer bin ich in der Community (gid_ident):
 *   1. VRChat auf der Webseite verbunden (vrc_account, genau diese GhostID an der ID) → diese VRChat-ID (wie nxweb_who in nexus.php),
 *   2. sonst über „Mit GhostID verbinden“ verknüpfte App-Geräte (nexus_devices.gn_uid, noch gültig laut nx_gn_device_ok) → deren VRChat-ID,
 *   3. sonst die eigene, feste Kennung „gn_<Konto-Nummer>“ (kollidiert nie mit usr_…/Alt-IDs, siehe nx_cid_ok in nexusacct.php).
 * Die Kennung kommt NUR aus der Sitzung – nie aus einem Parameter. Verknüpft die Person später VRChat/App, führt gid_merge() alle
 * Community-Daten von gn_<uid> auf die VRChat-ID zusammen (Regeln unten); vorher wird alles als Sicherung in gid_merges abgelegt.
 *
 * Sicherheit: gid_who() setzt _nsfw IMMER auf false und _mod auf false – über diesen Weg geht nichts 18+ (kein NSFW-Feed, kein 18+-Profilteil,
 * keine 18+-Clubs, keine Anfragen/Sessions/Paare/Einlass) und keine globale Moderation. Erlaubt ist nur die Liste in gid_action().
 * VRChat-Funktionen (Freunde, Orte, Instanzen, Welten, Gruppen) gibt es hier nicht – sie werden mit einem klaren Hinweis abgelehnt.
 * Blockieren (chat_blocks) wirkt in beide Richtungen: Profil, Folgen, Feed und Antworten zwischen den beiden sind gesperrt bzw. ausgeblendet.
 */
require_once __DIR__ . '/nexuscomm.php';
require_once __DIR__ . '/chatwait.php';

class GidError extends NcError {}

/** Feste Community-Kennung eines Kontos ohne VRChat */
function gid_cid(int $uid): string { return 'gn_' . $uid; }
/** Konto-Nummer zu „gn_<uid>“ (0 = keine GhostID-Kennung) */
function gid_uid_of(string $cid): int { return preg_match('/^gn_([1-9][0-9]{0,9})$/', $cid, $m) ? (int)$m[1] : 0; }

/**
 * Mit welcher VRChat-ID ist diese GhostID verknüpft? '' = keine. Mehrdeutiger Altbestand (dieselbe VRChat-ID an mehreren GhostIDs) → Fehler
 * statt raten (das Team löst es, wie bei „Mit GhostID verbinden“).
 */
function gid_linked_vid(int $uid): string {
    $acc = vrc_account($uid);
    $vid = strtolower(trim((string)($acc['vrc_id'] ?? '')));
    if ($acc && nx_uid_ok($vid)) {
        $users = vrc_users_for($vid);
        if ($users === [$uid]) return $vid;
        if (count($users) > 1) throw new GidError('Dein VRChat-Konto ist auf der Webseite mit mehreren GhostIDs verbunden – bitte wende dich an das Team.');
    }
    // App über „Mit GhostID verbinden“ verknüpft (Geräte-Token mit gn_uid); neueste gültige Verbindung zählt
    $st = nx_db()->prepare('SELECT vrc_id, MAX(last_seen) AS ls FROM nexus_devices WHERE gn_uid = ? GROUP BY vrc_id ORDER BY ls DESC');
    $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $v = strtolower((string)$r['vrc_id']);
        if (nx_uid_ok($v) && nx_gn_device_ok($uid, $v)) return $v;
    }
    return '';
}
/** Community-Kennung dieser GhostID: [Kennung, verknüpft?] */
function gid_ident(int $uid): array {
    $vid = gid_linked_vid($uid);
    return $vid !== '' ? [$vid, true] : [gid_cid($uid), false];
}

/** Anzeigename eines Kontos (für gn_-Konten) */
function gid_name(array $user): string {
    $n = trim((string)($user['display_name'] ?? ''));
    return mb_substr($n !== '' ? $n : (string)($user['username'] ?? ''), 0, 60);
}

/**
 * „Wer fragt?“ für GhostCommunity – nur mit angemeldetem, aktivem Konto (current_user()) und Recht community.use.
 * Rückgabe wie nc_who(): Zeile aus nexus_accounts + _mod/_nsfw (beide immer false) + _gid (Konto-Nummer) + _linked.
 */
function gid_who(?array $user): array {
    gid_need_person($user);
    $uid = (int)$user['id'];
    [$id, $linked] = gid_ident($uid);
    $ro = !empty($user['preview']);   // „Ansicht als Rolle“: nur lesen – kein Konto anlegen, nicht zusammenführen, kein last_seen
    if ($ro) {
        if ($linked && !nx_account($id) && nx_account(gid_cid($uid))) $id = gid_cid($uid);
    } elseif ($linked) {
        if (!nx_account($id)) {   // wie nxweb_who: die Verbindung auf der Webseite bzw. „Mit GhostID verbinden“ ist der Nachweis
            $acc = vrc_account($uid);
            nx_account_ensure($id, (string)($acc['me']['displayName'] ?? $acc['display_name'] ?? ''), 'GhostCommunity #' . $uid);
        }
        if (nx_account(gid_cid($uid))) gid_merge($uid, $id);
    } elseif (!nx_account($id)) {
        nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, \'\', 0, 0, 0, 0)')
            ->execute([$id, gid_name($user), nx_now(), nx_now()]);
        nw_log($id, 'GhostCommunity-Konto angelegt', $id, 'GhostID #' . $uid);
    } elseif (gid_name($user) !== '') {
        nx_db()->prepare('UPDATE nexus_accounts SET display_name = ? WHERE vrc_id = ?')->execute([gid_name($user), $id]);
    }
    $a = nx_account($id);
    if (!$a && $ro) $a = ['vrc_id' => $id, 'display_name' => gid_name($user), 'created' => 0, 'last_seen' => 0, 'age_status' => '', 'age_checked' => 0, 'age_until' => 0, 'nsfw_on' => 0, 'banned' => 0];
    if (!$a) throw new GidError('Konto nicht gefunden.');
    // Sperre an irgendeiner Kennung der Person (früher verbundene VRChat-ID ↔ gn_<Konto>) – sonst wäre VRChat trennen eine Bann-Umgehung; Lesefehler → abgelehnt
    if (!empty($a['banned']) || nc_person_banned($id)) throw new GidError('Dieses Konto ist gesperrt.');
    if (!$ro) nx_db()->prepare('UPDATE nexus_accounts SET last_seen = ? WHERE vrc_id = ?')->execute([nx_now(), $id]);
    $a['_mod'] = false;      // globale Community-Moderation bleibt in VRC Nexus Web (nexus.community)
    $a['_nsfw'] = false;     // NIE 18+ über diesen Weg – unabhängig von Verified 18+ / NSFW-Schalter
    $a['_docs'] = in_array('docs.access', (array)($user['permissions'] ?? []), true);
    $a['_gid'] = $uid;
    $a['_linked'] = $linked;
    return $a;
}

/**
 * Gemeinsame Vorprüfung: angemeldet, aktiv, Recht community.use, kein Dienst-/Bot-Konto (users.service_account, Migration 17 – Dienst-Konten
 * sind keine Personen; das VRChat-Dienstkonto der 18+-Prüfung soll nie als Community-Identität auftreten). Fail closed.
 */
function gid_need_person(?array $user): void {
    if (!$user || empty($user['id']) || empty($user['active'])) throw new GidError('Bitte anmelden.');
    if (!in_array('community.use', (array)($user['permissions'] ?? []), true)) throw new GidError('Dafür fehlt dir das Recht „GhostCommunity“.');
    $svc = array_key_exists('service_account', $user) ? (int)$user['service_account'] === 1 : (function_exists('acc18_service_flag') ? acc18_service_flag((int)$user['id']) : false);
    if ($svc) throw new GidError('Dienst-Konten nutzen GhostCommunity nicht.');
}
/**
 * Nur lesen (Bilder über community.php?cmedia=): gleiche Prüfung wie gid_who, aber OHNE Nebenwirkungen bei GET – kein Konto anlegen,
 * kein Zusammenführen, kein last_seen. Nie 18+, keine Moderation. Gesperrte Konten bekommen nichts.
 */
function gid_viewer(?array $user): array {
    gid_need_person($user);
    [$id] = gid_ident((int)$user['id']);
    $a = nx_account($id);
    if (($a && !empty($a['banned'])) || nc_person_banned($id)) throw new GidError('Dieses Konto ist gesperrt.');
    return ['vrc_id' => $id, '_mod' => false, '_nsfw' => false];
}

/** Fehlertexte der gemeinsamen Funktionen für GhostCommunity: „GhostID“ statt „Nexus-Konto“, „Kennung“ statt „VRChat-User-ID“ */
function gid_msg(string $m): string {
    return strtr($m, ['kein Nexus-Konto' => 'keine GhostID', 'Nexus-Konto' => 'GhostID', 'VRChat-User-ID' => 'Kennung', 'VRChat-ID' => 'Kennung']);
}

// ---------------------------------------------------------------- Blockieren (beidseitig)

/** Hat einer der beiden den anderen blockiert? */
function gid_blocked_either(string $a, string $b): bool {
    $a = strtolower($a); $b = strtolower($b);
    if ($a === '' || $b === '' || $a === $b) return false;
    $st = nx_db()->prepare('SELECT 1 FROM chat_blocks WHERE (owner = ? AND blocked = ?) OR (owner = ? AND blocked = ?) LIMIT 1');
    $st->execute([$a, $b, $b, $a]);
    $v = (bool)$st->fetchColumn(); $st->closeCursor();
    return $v;
}
/** Alle Kennungen, die ich blockiert habe ODER die mich blockiert haben */
function gid_block_set(string $me): array {
    $me = strtolower($me);
    $st = nx_db()->prepare('SELECT blocked AS x FROM chat_blocks WHERE owner = ? UNION SELECT owner AS x FROM chat_blocks WHERE blocked = ?');
    $st->execute([$me, $me]);
    return array_flip(array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN)));
}
/** Beiträge von bzw. an blockierte Personen ausblenden */
function gid_filter_posts(array $who, array $items): array {
    $bl = gid_block_set((string)$who['vrc_id']);
    if (!$bl) return $items;
    return array_values(array_filter($items, fn($p) => !isset($bl[strtolower((string)($p['author'] ?? ''))])));
}
function gid_need_not_blocked(array $who, string $other): void {
    if (gid_blocked_either((string)$who['vrc_id'], $other)) throw new GidError('Nicht verfügbar.');
}
/** Blockieren an/aus – beim Blockieren enden Folgen in BEIDE Richtungen */
function gid_block(array $who, string $target, bool $on): array {
    $me = strtolower((string)$who['vrc_id']); $t = nx_cid_norm($target);
    if (!nx_cid_ok($t) || $t === $me) throw new GidError('Ungültige Person.');
    if ($on && nw_is_owner($t)) throw new GidError('Die Besitzerin lässt sich nicht blockieren – melde Probleme bitte an das Team.');
    $r = cw_block(nx_db(), $who, $t, $on);
    if ($on) nc_db()->prepare('DELETE FROM comm_follows WHERE (vrc_id = ? AND target = ?) OR (vrc_id = ? AND target = ?)')->execute([$me, $t, $t, $me]);
    return $r + ['msg' => $on ? 'Blockiert.' : 'Nicht mehr blockiert.'];
}

// ---------------------------------------------------------------- Freunde (ohne VRChat): gegenseitiges Folgen

function gid_friends(array $who): array {
    $me = (string)$who['vrc_id'];
    $st = nc_db()->prepare('SELECT f.target AS id, a.display_name AS name, f.created FROM comm_follows f JOIN comm_follows g ON g.vrc_id = f.target AND g.target = f.vrc_id
        LEFT JOIN nexus_accounts a ON a.vrc_id = f.target WHERE f.vrc_id = ? ORDER BY a.display_name LIMIT 1000');
    $st->execute([$me]);
    $bl = gid_block_set($me);
    $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($r) => !isset($bl[strtolower((string)$r['id'])])));
    return ['items' => array_map(fn($r) => ['id' => (string)$r['id'], 'name' => (string)($r['name'] ?? ''), 'since' => (int)$r['created']], $rows)];
}

// ---------------------------------------------------------------- Aktionen (nur diese Liste)

/** SFW-Teile eines Profils (alles 18+ und das Altersmerkmal fallen weg) */
function gid_profile_out(array $p): array {
    foreach (['nsfw_bio', 'nsfw_facts', 'link18', 'verified18'] as $k) unset($p[$k]);
    $p['ghostid'] = nx_gn_ok((string)($p['vrc_id'] ?? ''));
    return $p;
}
/** Club-Aktionen ohne 18+ (Einlass, Paare, Vorlagen fehlen bewusst) */
const GID_CLUB_ACTS = ['list', 'view', 'create', 'update', 'join', 'leave', 'manage', 'post', 'post_mod', 'gallery_add', 'gallery_del', 'event_save',
    'event_cancel', 'event_plan', 'rsvp', 'calendar', 'ban', 'unban', 'appeal', 'appeal_decide', 'queue', 'queue_decide', 'wordfilter', 'ticket_new',
    'tickets', 'ticket_view', 'ticket_reply', 'partners', 'partner_request', 'partner_answer', 'invite_new', 'invites', 'invite_delete', 'stats',
    'moddash', 'mod_role', 'mod_ban', 'mod_unban', 'task_list', 'task_add', 'task_set', 'task_delete', 'goals', 'goal_save', 'goal_delete',
    'attend', 'attend_set', 'event_ics', 'voice_info', 'voice_set', 'voice_room', 'voice_room_del', 'event_voice'];
/** Aktionen, die VRChat brauchen – gibt es in GhostCommunity nicht (klare Ablehnung statt „unbekannt“) */
const GID_VRC_ACTS = ['vrc_friends', 'friends_vrc', 'locations', 'location', 'instance', 'instances', 'invite_vrc', 'world', 'world_note', 'groups', 'group', 'pulse'];

/** 18+-Beiträge (auch eigene eines verknüpften Verified-18+-Kontos) lassen sich über diesen Weg weder ändern noch löschen – nur in der App */
function gid_need_sfw_post(int $id): void {
    $p = nc_post_row($id);
    if ($p && (string)$p['rating'] !== 'sfw') throw new GidError('Beitrag nicht gefunden.');
}

/** Öffentliche Einstiege: alle Kennungen in der Antwort erscheinen als öffentliche GhostID-Kennung (nx_out_public); Eingaben nehmen beide Formen */
function gid_action(?array $user, string $act, array $in): array {
    require_once __DIR__ . '/gchooks.php';
    $r = gid_action_raw($user, $act, $in);
    return isset($r['__bin']) && gch_prefix($act) !== '' ? $r : nx_out_public($r);   // Binärantwort der Pakete unverändert durchreichen
}
function gid_action_raw(?array $user, string $act, array $in): array {
    if (in_array($act, GID_VRC_ACTS, true)) throw new GidError('Das gehört zu VRChat und gibt es in GhostCommunity nicht – dafür ist VRC Nexus da.');
    $who = gid_who($user);
    $J = function (string $k) use ($in) { $v = $in[$k] ?? ''; if (is_array($v)) return $v; $v = json_decode((string)$v, true); return is_array($v) ? $v : []; };
    $on = fn() => in_array((string)($in['on'] ?? ''), ['1', 'true'], true) || ($in['on'] ?? null) === true;
    $id = nx_cid_norm((string)($in['id'] ?? ''));   // öffentliche GhostID-Kennung → gn_<Konto> (sonst unverändert, klein geschrieben)
    if (strpos($act, 'room_') === 0) {   // Etappe 2: Chaträume im Web (inc/modules/community_rooms.php) – Text-Kanäle (🔒 nur anlegen; Inhalt: enc_), nie 18+
        require_once __DIR__ . '/community_rooms.php';
        return nw_room_action($who + ['_preview' => !empty($user['preview'])], $act, $in);
    }
    require_once __DIR__ . '/gchooks.php';
    if (gch_prefix($act) !== '') return gch_route($who, $act, $in, (array)$user);   // enc_, album_, priv_, flog_, net_, voice_ (inc/modules/gchooks.php)
    if (strpos($act, 'fursona') === 0 || strpos($act, 'furry_') === 0) {   // GhostCommunity Furry (inc/modules/furry.php): Fursona, Suche, Cons, Furry-Clubs – nie 18+
        require_once __DIR__ . '/furry.php';
        return fy_action($who, $act, $in, (array)$user);
    }
    if (strpos($act, 'club_') === 0) {
        $sub = substr($act, 5);
        if (!in_array($sub, GID_CLUB_ACTS, true)) throw new GidError('Diese Club-Funktion gibt es in GhostCommunity nicht.');
        $data = $J('data');
        unset($data['adult']);   // 18+-Clubs nie über diesen Weg (ad_club_flag würde ohnehin ablehnen)
        require_once __DIR__ . '/clubs.php';
        if (clv_writes($sub, $data)) gch_need_real((array)$user);   // Sprachräume ändern: nicht in „Ansicht als Rolle“
        $res = cl_action($who, $sub, $data);
        if ($sub !== 'list' && $sub !== 'calendar') return $res;
        require_once __DIR__ . '/gcvoice.php';
        return gv_club_lines($who, (array)$user, $sub, $res);   // „🎙 n im Sprachraum“ je eigenem Club bzw. Event
    }
    switch ($act) {
        case 'me':
            return ['account' => ['id' => (string)$who['vrc_id'], 'name' => (string)$who['display_name'], 'linked' => (bool)$who['_linked'], 'ghostid' => !$who['_linked'],
                'created' => (int)$who['created']], 'sanction' => nc_sanction((string)$who['vrc_id']), 'reactions' => NC_REACTIONS];
        case 'profile': {
            $target = $id !== '' ? $id : (string)$who['vrc_id'];
            if ($target !== $who['vrc_id']) gid_need_not_blocked($who, $target);
            return ['profile' => gid_profile_out(nc_profile($who, $target))];
        }
        case 'profile_save': {
            $p = $J('profile');
            $keep = array_intersect_key($p, array_flip(['bio', 'pronouns', 'languages', 'interests', 'links', 'theme', 'avatar', 'banner', 'facts']));
            return ['profile' => gid_profile_out(nc_profile_save($who, $keep)), 'msg' => 'Profil gespeichert.'];
        }
        case 'feed': {
            $mode = (string)($in['mode'] ?? '');
            $author = nx_cid_norm((string)($in['author'] ?? ''));   // öffentliche Kennung → gn_<Konto>, sonst greift die Blockier-Prüfung nicht
            if ($author !== '') gid_need_not_blocked($who, $author);
            $items = nc_feed($who, 'sfw', (int)($in['before'] ?? 0), $author, ['q' => (string)($in['q'] ?? ''), 'tag' => (string)($in['tag'] ?? ''), 'mode' => in_array($mode, ['following', 'saved'], true) ? $mode : '']);
            return ['items' => gid_filter_posts($who, $items)];
        }
        case 'thread': {
            $r = nc_thread($who, (int)($in['id'] ?? 0));
            gid_need_not_blocked($who, (string)$r['post']['author']);
            $r['replies'] = gid_filter_posts($who, $r['replies']);
            return $r;
        }
        case 'post': {
            $parent = (int)($in['parent'] ?? 0);
            if ($parent > 0 && ($pp = nc_post_row($parent))) gid_need_not_blocked($who, (string)$pp['author']);
            return nc_create($who, ['text' => (string)($in['text'] ?? ''), 'rating' => 'sfw', 'parent' => $parent, 'media' => $J('media')]);
        }
        case 'edit': gid_need_sfw_post((int)($in['id'] ?? 0)); return nc_edit($who, (int)($in['id'] ?? 0), (string)($in['text'] ?? ''));
        case 'delete': gid_need_sfw_post((int)($in['id'] ?? 0)); return nc_delete($who, (int)($in['id'] ?? 0));
        case 'react': {
            $p = nc_post_row((int)($in['id'] ?? 0));
            if ($p) gid_need_not_blocked($who, (string)$p['author']);
            return nc_react($who, (int)($in['id'] ?? 0), (string)($in['emoji'] ?? ''));
        }
        case 'report': return nc_report($who, (int)($in['id'] ?? 0), (string)($in['reason'] ?? ''), (string)($in['category'] ?? ''));
        case 'queer_get': require_once __DIR__ . '/gcqueer.php'; return ['queer' => gq_own($who)];   // 🏳️‍🌈 eigene freiwillige Angaben (nur die eigenen)
        case 'queer_consent':   // Art.-9-Einwilligung nur in der echten Sitzung der Person; in „Ansicht als Rolle“ geht nur der Widerruf
            if (!empty($user['preview']) && $on()) throw new GidError('Nicht während „Ansicht als Rolle“.');
            require_once __DIR__ . '/gcqueer.php'; return gq_consent($who, $on());
        case 'queer_save':
            if (!empty($user['preview'])) throw new GidError('Nicht während „Ansicht als Rolle“.');
            require_once __DIR__ . '/gcqueer.php'; return gq_save($who, $J('queer'));
        case 'queer_view':   // fremde Angaben: nur freigegebene Felder, nie bei Blockierung
            require_once __DIR__ . '/gcqueer.php';
            if ($id !== '' && $id !== $who['vrc_id']) gid_need_not_blocked($who, $id);
            return ['queer' => gq_view($who, $id)];
        case 'upload': return nc_upload($who, ['data' => (string)($in['data'] ?? ''), 'rating' => 'sfw']);
        case 'save': return nc_save($who, (int)($in['id'] ?? 0), $on());
        case 'follow':
            if ($on()) gid_need_not_blocked($who, $id);
            return nc_follow($who, $id, $on());
        case 'follows': {
            $bl = gid_block_set((string)$who['vrc_id']);
            $r = nc_follows($who);
            $r['items'] = array_values(array_filter($r['items'], fn($x) => !isset($bl[strtolower((string)$x['vrc_id'])])));
            return $r;
        }
        case 'friends': return gid_friends($who);
        case 'trends': {
            $r = nc_trends($who, 'sfw');
            $r['top'] = gid_filter_posts($who, $r['top']);
            return $r;
        }
        case 'inbox': {
            $r = nc_inbox($who, $on() || ($in['seen'] ?? '') === '1');
            $r['items'] = gid_filter_posts($who, $r['items']);
            return $r;
        }
        case 'blocks': return cw_blocks(nx_db(), $who);
        case 'block': return gid_block($who, $id, $on());
    }
    throw new GidError('Unbekannte Aktion.');
}

// ---------------------------------------------------------------- Zusammenführen gn_<uid> → VRChat-ID

/**
 * Tabellen und Spalten mit Community-Kennungen (nur SFW-Community, Clubs, Blocks, Räume, Steckbriefe). 18+-Tabellen (comm_requests,
 * comm_sessions, toy_*, comm_world_notes) fehlen bewusst: ein gn_-Konto kann dort nichts haben (der Weg öffnet kein 18+).
 * Sonderregeln (Profil, Sanktionen, Lesestand, Club-Rolle, Club-Bann) stehen in gid_merge().
 */
const GID_MERGE_COLS = [
    'comm_posts' => ['author'], 'comm_reactions' => ['vrc_id'], 'comm_media' => ['owner'], 'comm_reports' => ['reporter', 'resolver'],
    'comm_saves' => ['vrc_id'], 'comm_follows' => ['vrc_id', 'target'], 'chat_blocks' => ['owner', 'blocked'], 'nexus_contacts' => ['a', 'b'],
    'club_posts' => ['author'], 'club_gallery' => ['author'], 'club_rsvp' => ['vrc_id'], 'club_tickets' => ['author'], 'club_ticket_msgs' => ['author'],
    'club_invites' => ['created_by'], 'club_modlog' => ['actor', 'target'], 'club_checkins' => ['vrc_id', 'by_id'], 'club_attend_opt' => ['vrc_id'],
    'club_points' => ['vrc_id'], 'club_stage' => ['vrc_id'], 'club_stage_state' => ['opened_by'], 'club_chat_link' => ['set_by'],
    'club_tasks' => ['assignee', 'done_by', 'created_by'], 'club_goals' => ['created_by'], 'club_events' => ['created_by'], 'clubs' => ['owner'],
    'comm_role_members' => ['vrc_id'], 'comm_srv_sanctions' => ['vrc_id'], 'comm_room_seen' => ['vrc_id'], 'comm_pins' => ['by_id'],
    'comm_audit' => ['actor', 'target'], 'comm_overwrites' => ['target'], 'sb_reviews' => ['vrc_id'], 'sb_tags' => ['vrc_id'],
    'album_albums' => ['owner'], 'album_members' => ['vrc_id'], 'album_photos' => ['author'], 'album_reports' => ['reporter', 'author', 'resolver'],
    // kommen mit den Ausbaustufen (fehlende Tabellen werden übergangen); comm_room_enc behält bewusst die alte Kennung (Schlüssel hängen daran)
    'gc_friendlog' => ['vrc_id', 'other'], 'club_voice_rooms' => ['created_by'],
];
/** Daten mit eigener kurzer Frist bzw. sofortigem Löschen bei Widerruf: nie in die dauerhafte Sicherung gid_merges */
const GID_MERGE_NOSNAP = ['gc_friendlog'];
const GID_CLUB_RANK = ['member' => 1, 'mod' => 2, 'owner' => 3];   // wie CL3_RANK (clubs3.php)

function gid_merge_schema(): void { nc_gid_merges_schema(); }

/**
 * Datenschutz beim Löschen eines Kontos (Datensparsamkeit, Sperre bleibt wirksam):
 *  - gid_merges des Kontos: snapshot (personenbezogene Sicherung) wird geleert, vrc_last_<Konto> entfällt.
 *  - Besteht für eine Kennung der Person eine aktive Sperre/Auszeit (nexus_accounts.banned, comm_sanctions, comm_srv_sanctions, GhostNode-Bann
 *    aus bans.php über ban_links „user“/„alt“/„vrc“), bleibt nur die Zuordnung alte gn_<Konto> ↔ VRChat-ID + Zeitpunkt (berechtigtes Interesse:
 *    Bann-Umgehung durch Löschen + Neuanlegen verhindern); sonst wird auch sie gelöscht.
 *  - Review 2026-12-19: behaltene Zeilen bekommen user_id = 0 (gn_id behält die alte Nummer). Sonst würde eine neu vergebene Konto-Nummer
 *    (MySQL/MariaDB AUTO_INCREMENT nach Neustart älterer Versionen, Umzug SQLite → MySQL) die Zuordnung – und damit die Sperre – erben.
 *    nc_person_ids wertet user_id = 0 nur über die VRChat-ID bzw. gn_<K> aus, solange es Konto K nicht gibt; me_export sieht sie nie.
 *  - Aufräumen der Zuordnung nach Ablauf: gid_orphans_cron() (Aufgabe „nexusage“). Nur Zeilen des gelöschten Kontos, Backups bleiben unberührt.
 * Aufruf VOR dem Entfernen der VRChat-Verbindung/Geräte. Lesefehler → vorsichtig: Zuordnung bleibt (wird später vom Aufräumen geprüft), snapshot leer.
 */
function gid_ids_sanctioned(array $al): bool {
    $al = array_values(array_unique(array_filter(array_map(fn($x) => strtolower(trim((string)$x)), $al), fn($x) => $x !== '' && nx_cid_ok($x))));
    if (!$al) return false;
    $in = implode(',', array_fill(0, count($al), '?')); $db = nc_db(); $now = time();
    foreach ([['SELECT COUNT(*) FROM nexus_accounts WHERE banned <> 0 AND vrc_id IN (' . $in . ')', []],
              ['SELECT COUNT(*) FROM comm_sanctions WHERE (banned <> 0 OR mute_until > ?) AND vrc_id IN (' . $in . ')', [$now]],
              ['SELECT COUNT(*) FROM comm_srv_sanctions WHERE (banned <> 0 OR mute_until > ?) AND vrc_id IN (' . $in . ')', [$now]]] as [$sql, $pre]) {
        $st = $db->prepare($sql); $st->execute(array_merge($pre, $al)); $n = (int)$st->fetchColumn(); $st->closeCursor();
        if ($n > 0) return true;
    }
    // GhostNode-Bann (bans.php): Konto (user/alt) oder VRChat-ID (vrc) – Lesefehler werfen (Aufrufer behalten dann die Zuordnung)
    require_once __DIR__ . '/bans.php';
    foreach ($al as $x) {
        if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $x, $m)) { if (ban_active_for('user', (string)(int)$m[1])) return true; }
        elseif (ban_active_for('vrc', $x)) return true;
    }
    return false;
}
function gid_person_sanctioned(string $gn): bool {
    return gid_ids_sanctioned(nc_person_ids($gn));   // nc_person_ids wirft NcError, wenn sich Sperren nicht prüfen lassen (fail closed)
}
/**
 * Muss die Zuordnung GhostID ↔ VRChat eines gelöschten Kontos bleiben? Ja bei jeder Sanktion und zusätzlich bei einer aktiven Sprach-Sperre
 * (voice_locks, hängt an der Konto-Nummer): sonst höbe Löschen + Neuanlegen sie auf. Nur dafür – eine Sprach-Sperre sperrt allein die Sprache und
 * zählt deshalb NICHT in gid_ids_sanctioned() (Fursona, freiwillige Angaben …). Lesefehler werfen.
 */
function gid_keep_link(array $al): bool {
    if (gid_ids_sanctioned($al)) return true;
    require_once __DIR__ . '/gcvoice.php';
    foreach (gv_active_locks() as $l) if (in_array('gn_' . (int)$l['user_id'], $al, true)) return true;
    require_once __DIR__ . '/gwfeed.php';
    if (gwf_has_strikes($al)) return true;
    return false;
}
function gid_forget_user(int $uid): void {
    if ($uid <= 0) return;
    try { require_once __DIR__ . '/gcqueer.php'; gq_delete_user($uid); } catch (Throwable $e) { error_log('gid_forget_user (queer): ' . $e->getMessage()); }   // 🏳️‍🌈 Art.-9-Angaben + Einwilligungsprotokoll weg (vor dem Trennen der VRChat-Verbindung)
    // Furry (inc/modules/furry.php): Ref-Sheet bei GhostDrop und Fursona-Zeile des Furry Hubs weg – gilt für alle Löschwege (me.php, admin.php), die hier zusammenlaufen
    try { require_once __DIR__ . '/furry.php'; fy_forget_account($uid); } catch (Throwable $e) { error_log('gid_forget_user (furry): ' . $e->getMessage()); }
    // öffentliche Kennung zuerst und unabhängig löschen (Datenschutz; eine neu vergebene Konto-Nummer darf sie nie erben). Sperren bleiben unter gn_<Nummer>.
    try { site_db()->prepare('DELETE FROM gid_public WHERE user_id = ?')->execute([$uid]); unset($GLOBALS['__gid_pub'][$uid]); } catch (Throwable $e) { error_log('gid_forget_user (gid_public): ' . $e->getMessage()); }
    $keep = true;
    try {
        nc_gid_merges_schema();
        $db = nc_db();
        $gn = 'gn_' . $uid;
        try {
            $keep = gid_keep_link(nc_person_ids($gn));
        } catch (Throwable $e) { error_log('gid_forget_user: ' . $e->getMessage()); $keep = true; }
        if ($keep) {
            // Zuordnung aus den direkten Quellen sichern, bevor Konto/Geräte/vrc_last wegfallen (auch wenn die Sperrenprüfung gescheitert ist)
            $v = [strtolower(trim(setting('vrc_last_' . $uid)))];
            foreach (['SELECT vrc_id FROM accounts WHERE user_id = ?', 'SELECT DISTINCT vrc_id FROM nexus_devices WHERE gn_uid = ?'] as $sql) {
                try { $st = $db->prepare($sql); $st->execute([$uid]); foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $v[] = strtolower(trim((string)$x)); $st->closeCursor(); } catch (Throwable $e) { error_log('gid_forget_user: ' . $e->getMessage()); }
            }
            foreach (array_unique($v) as $x) if ($x !== '' && nx_uid_ok($x)) vrc_link_history_note($uid, $x);
            $db->prepare('UPDATE gid_merges SET snapshot = ?, user_id = 0, gn_id = ? WHERE user_id = ?')->execute(['{"verbindung":"frueher"}', $gn, $uid]);
        } else $db->prepare('DELETE FROM gid_merges WHERE user_id = ?')->execute([$uid]);
        site_db()->prepare('DELETE FROM settings WHERE key = ?')->execute(['vrc_last_' . $uid]);
        $c = &setting_cache(); unset($c['vrc_last_' . $uid]);
    } catch (Throwable $e) { error_log('gid_forget_user: ' . $e->getMessage()); }
}
/**
 * Zuordnungen gelöschter Konten entfernen, sobald für die Person keine Sperre/Auszeit mehr besteht (idempotent); gibt die Zahl entfernter Konten zurück.
 * Auch Altbestand: Zeilen mit user_id eines nicht (mehr) vorhandenen Kontos werden wie bei gid_forget_user behandelt (behalten → user_id = 0).
 * Lesefehler → nichts löschen.
 */
function gid_orphans_cron(): int {
    $n = 0;
    try {
        nc_gid_merges_schema();
        $db = nc_db();
        $st = site_db()->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
        $alive = function (int $u) use ($st): bool { $st->execute([$u]); $x = (int)$st->fetchColumn() > 0; $st->closeCursor(); return $x; };
        foreach ($db->query('SELECT DISTINCT user_id FROM gid_merges WHERE user_id > 0')->fetchAll(PDO::FETCH_COLUMN) as $u) {   // Altbestand
            $u = (int)$u; if ($u <= 0 || $alive($u)) continue;
            try { $keep = gid_keep_link(nc_person_ids('gn_' . $u)); } catch (Throwable $e) { continue; }
            if ($keep) $db->prepare('UPDATE gid_merges SET snapshot = ?, user_id = 0, gn_id = ? WHERE user_id = ?')->execute(['{"verbindung":"frueher"}', 'gn_' . $u, $u]);
            else { $db->prepare('DELETE FROM gid_merges WHERE user_id = ?')->execute([$u]); $n++; }
        }
        foreach ($db->query('SELECT DISTINCT gn_id FROM gid_merges WHERE user_id = 0')->fetchAll(PDO::FETCH_COLUMN) as $g) {
            $g = strtolower((string)$g);
            if (!preg_match('/^gn_([1-9][0-9]{0,9})$/', $g, $m)) continue;
            try {
                $q = $db->prepare('SELECT DISTINCT vrc_id FROM gid_merges WHERE user_id = 0 AND gn_id = ?'); $q->execute([$g]); $vs = $q->fetchAll(PDO::FETCH_COLUMN); $q->closeCursor();
                // gibt es die Nummer wieder (neues Konto), zählt nur die gelöschte Person: ihre VRChat-IDs samt deren echten Verbindungen, nie gn_<K> selbst
                $al = $alive((int)$m[1]) ? array_merge(...array_map(fn($v) => nc_person_ids((string)$v), $vs ?: [])) : nc_person_ids($g);
                if (gid_keep_link($al)) continue;
            } catch (Throwable $e) { continue; }
            $db->prepare('DELETE FROM gid_merges WHERE user_id = 0 AND gn_id = ?')->execute([$g]);
            $n++;
        }
    } catch (Throwable $e) { error_log('gid_orphans_cron: ' . $e->getMessage()); }
    return $n;
}

/**
 * Daten von gn_<uid> auf die verknüpfte VRChat-ID übertragen (Besitzerin 2026-12-18: „nie Daten verlieren“). Regeln:
 *  - Vorher: vollständige Sicherung aller betroffenen gn_-Zeilen als JSON in gid_merges (bleibt stehen).
 *  - Profil: Felder der VRChat-ID gewinnen; leere Felder werden aus dem GhostID-Profil ergänzt.
 *  - Sanktionen (global und je Raum/Server): das Strengere gewinnt (Sperre bleibt, längere Stummschaltung, Notizen zusammen).
 *  - Lesestand: der höhere. Club-Mitgliedschaft: die höhere Rolle, aktiv vor anderem Status. Club-Bann: der längere (0 = dauerhaft).
 *  - Listen (Folgen, Gemerkt, Blockiert, Reaktionen, Zusagen …): vereinigt; doppelte Einträge fallen zusammen, „mir selbst folgen/blockieren“ fällt weg.
 *  - Beiträge, Bilder, Meldungen, Club-Beiträge, Tickets …: Autor wird umgeschrieben.
 *  - Zum Schluss wird das gn_-Konto (nexus_accounts) entfernt – fällt die Verknüpfung später weg, entsteht ein neues, leeres gn_-Konto.
 * Läuft in einer Transaktion; Fehler → nichts geändert. Rückgabe: Zahl der übertragenen Zeilen.
 */
function gid_merge(int $uid, string $vid): int {
    $gn = gid_cid($uid); $vid = strtolower($vid);
    if ($uid <= 0 || !nx_uid_ok($vid) || !nx_account($gn)) return 0;
    gid_merge_schema();
    try { require_once __DIR__ . '/gcprivacy.php'; gp_schema(); } catch (Throwable $e) { error_log('gid_merge (privacy schema): ' . get_class($e)); }
    try { require_once __DIR__ . '/gcqueer.php'; gq_schema(); } catch (Throwable $e) { error_log('gid_merge (queer schema): ' . get_class($e)); }   // DDL VOR der Transaktion (MySQL: CREATE/ALTER beendet sie sonst still)
    $db = nx_db();
    $tables = array_flip(db_tables($db));
    $snap = []; $ended = [];
    $own = $db->inTransaction() ? false : $db->beginTransaction();
    try {
        $gacc = nx_account($gn);
        $snap['nexus_accounts'] = [$gacc, nx_account($vid)];
        $moved = 0;
        // Nexus-Sperre: das Strengere gewinnt – ein gesperrtes gn_-Konto sperrt die VRChat-ID mit (sonst wäre Verknüpfen eine Bann-Umgehung)
        if (!empty($gacc['banned'])) $db->prepare('UPDATE nexus_accounts SET banned = 1, nsfw_on = 0 WHERE vrc_id = ?')->execute([$vid]);
        $rows = function (string $t, string $c) use ($db, $gn): array { $s = $db->prepare("SELECT * FROM $t WHERE $c = ?"); $s->execute([$gn]); return $s->fetchAll(PDO::FETCH_ASSOC); };
        // --- Sonderregeln ---
        if (isset($tables['comm_profiles']) && ($g = $rows('comm_profiles', 'vrc_id'))) {
            $snap['comm_profiles'] = $g; $g = $g[0];
            $v = $db->prepare('SELECT * FROM comm_profiles WHERE vrc_id = ?'); $v->execute([$vid]); $v = $v->fetch(PDO::FETCH_ASSOC);
            if (!$v) $db->prepare('UPDATE comm_profiles SET vrc_id = ? WHERE vrc_id = ?')->execute([$vid, $gn]);
            else {
                $set = []; $args = [];
                foreach (['bio', 'pronouns', 'languages', 'interests', 'links', 'theme', 'avatar', 'banner', 'facts'] as $k) {
                    if (!array_key_exists($k, $v)) continue;
                    $empty = trim((string)$v[$k]) === '' || in_array(trim((string)$v[$k]), ['[]', '{}'], true);
                    if ($empty && trim((string)$g[$k]) !== '' && !in_array(trim((string)$g[$k]), ['[]', '{}'], true)) { $set[] = "$k = ?"; $args[] = $g[$k]; }
                }
                if ($set) $db->prepare('UPDATE comm_profiles SET ' . implode(', ', $set) . ' WHERE vrc_id = ?')->execute(array_merge($args, [$vid]));
                $db->prepare('DELETE FROM comm_profiles WHERE vrc_id = ?')->execute([$gn]);
            }
            $moved++;
        }
        try { require_once __DIR__ . '/gcqueer.php'; gq_merge($gn, $vid); } catch (Throwable $e) { error_log('gid_merge (queer): ' . $e->getMessage()); }   // 🏳️‍🌈 freiwillige Angaben folgen der Person (Ziel hat schon welche → Ziel gewinnt)
        // Einwilligungen (gcprivacy.php): galten für die Kennung gn_… und enden hier – unter der VRChat-ID wird neu gefragt (nie Zustimmung übernehmen, auch
        // nicht, wenn dort noch nie gefragt wurde). Scheitert das, wirken sie trotzdem nicht mehr (gp_bound).
        try { require_once __DIR__ . '/gcprivacy.php'; $ended = gp_settle($uid, $vid); } catch (Throwable $e) { error_log('gid_merge (privacy): ' . $e->getMessage()); }
        if (isset($tables['comm_sanctions']) && ($g = $rows('comm_sanctions', 'vrc_id'))) {
            $snap['comm_sanctions'] = $g; $g = $g[0]; $v = $db->prepare('SELECT * FROM comm_sanctions WHERE vrc_id = ?'); $v->execute([$vid]); $v = $v->fetch(PDO::FETCH_ASSOC) ?: [];   // nur die Zeile der VRChat-ID (nc_sanction fasst schon alle Kennungen zusammen → Notiz doppelt)
            $note = trim(trim((string)($v['note'] ?? '')) . ' ' . trim((string)$g['note']));
            $db->prepare('DELETE FROM comm_sanctions WHERE vrc_id IN (?, ?)')->execute([$gn, $vid]);
            $cols = array_keys($g); $vals = $g; $vals['vrc_id'] = $vid;
            $vals['banned'] = max((int)$g['banned'], (int)($v['banned'] ?? 0)); $vals['mute_until'] = max((int)$g['mute_until'], (int)($v['mute_until'] ?? 0)); $vals['note'] = mb_substr($note, 0, 500);
            $db->prepare('INSERT INTO comm_sanctions (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute(array_values(array_map(fn($c) => $vals[$c], $cols)));
            $moved++;
        }
        // Raum-Sperren/Auszeiten je Server: das Strengere gewinnt (früher allgemein mit „INSERT OR IGNORE“ – eine Sperre des gn_-Kontos fiel weg,
        // wenn die VRChat-ID auf demselben Server schon eine Zeile hatte, z. B. eine Auszeit)
        if (isset($tables['comm_srv_sanctions']) && ($g = $rows('comm_srv_sanctions', 'vrc_id'))) {
            $snap['comm_srv_sanctions'] = $g;
            foreach ($g as $r) {
                $v = $db->prepare('SELECT * FROM comm_srv_sanctions WHERE server_id = ? AND vrc_id = ?'); $v->execute([(int)$r['server_id'], $vid]); $v = $v->fetch(PDO::FETCH_ASSOC);
                if (!$v) $db->prepare('UPDATE comm_srv_sanctions SET vrc_id = ? WHERE server_id = ? AND vrc_id = ?')->execute([$vid, (int)$r['server_id'], $gn]);
                else {
                    $snap['comm_srv_sanctions_vrc'][] = $v;
                    $note = mb_substr(trim(trim((string)$v['note']) . ' ' . trim((string)$r['note'])), 0, 500);
                    $db->prepare('UPDATE comm_srv_sanctions SET banned = ?, mute_until = ?, note = ? WHERE server_id = ? AND vrc_id = ?')
                        ->execute([max((int)$v['banned'], (int)$r['banned']), max((int)$v['mute_until'], (int)$r['mute_until']), $note, (int)$r['server_id'], $vid]);
                    $db->prepare('DELETE FROM comm_srv_sanctions WHERE server_id = ? AND vrc_id = ?')->execute([(int)$r['server_id'], $gn]);
                }
                $moved++;
            }
        }
        if (isset($tables['comm_seen']) && ($g = $rows('comm_seen', 'vrc_id'))) {
            $snap['comm_seen'] = $g;
            $db->prepare('INSERT INTO comm_seen (vrc_id, replies_seen) VALUES (?, ?) ON CONFLICT(vrc_id) DO UPDATE SET replies_seen = MAX(replies_seen, excluded.replies_seen)')->execute([$vid, (int)$g[0]['replies_seen']]);
            $db->prepare('DELETE FROM comm_seen WHERE vrc_id = ?')->execute([$gn]);
            $moved++;
        }
        if (isset($tables['club_members']) && ($g = $rows('club_members', 'vrc_id'))) {
            $snap['club_members'] = $g;
            foreach ($g as $r) {
                $v = $db->prepare('SELECT * FROM club_members WHERE club_id = ? AND vrc_id = ?'); $v->execute([(int)$r['club_id'], $vid]); $v = $v->fetch(PDO::FETCH_ASSOC);
                if (!$v) { $db->prepare('UPDATE club_members SET vrc_id = ? WHERE club_id = ? AND vrc_id = ?')->execute([$vid, (int)$r['club_id'], $gn]); $moved++; continue; }
                $snap['club_members_vrc'][] = $v;
                // Ausschluss (status banned) gewinnt immer (außer bei der Besitzer:in); sonst aktiv vor anderem Status, dann die höhere Rolle
                $better = $v['role'] !== 'owner' && $v['status'] !== 'banned' && ($r['status'] === 'banned'
                    || (($r['status'] === 'active') && $v['status'] !== 'active') || ($r['status'] === $v['status'] && (GID_CLUB_RANK[$r['role']] ?? 0) > (GID_CLUB_RANK[$v['role']] ?? 0)));
                if ($better) $db->prepare('UPDATE club_members SET role = ?, status = ? WHERE club_id = ? AND vrc_id = ?')->execute([$r['role'], $r['status'], (int)$r['club_id'], $vid]);
                $db->prepare('DELETE FROM club_members WHERE club_id = ? AND vrc_id = ?')->execute([(int)$r['club_id'], $gn]);
                $moved++;
            }
        }
        if (isset($tables['club_bans']) && ($g = $rows('club_bans', 'vrc_id'))) {
            $snap['club_bans'] = $g;
            foreach ($g as $r) {
                $v = $db->prepare('SELECT until FROM club_bans WHERE club_id = ? AND vrc_id = ?'); $v->execute([(int)$r['club_id'], $vid]); $u = $v->fetchColumn(); $v->closeCursor();
                if ($u === false) $db->prepare('UPDATE club_bans SET vrc_id = ? WHERE club_id = ? AND vrc_id = ?')->execute([$vid, (int)$r['club_id'], $gn]);
                else {
                    $until = ((int)$u === 0 || (int)$r['until'] === 0) ? 0 : max((int)$u, (int)$r['until']);
                    $db->prepare('UPDATE club_bans SET until = ? WHERE club_id = ? AND vrc_id = ?')->execute([$until, (int)$r['club_id'], $vid]);
                    $db->prepare('DELETE FROM club_bans WHERE club_id = ? AND vrc_id = ?')->execute([(int)$r['club_id'], $gn]);
                }
                // Sperre gewinnt: eine (noch) aktive Club-Sperre beendet eine Mitgliedschaft der VRChat-ID in diesem Club (nicht die Besitzer:in)
                $b = $db->prepare('SELECT until FROM club_bans WHERE club_id = ? AND vrc_id = ?'); $b->execute([(int)$r['club_id'], $vid]); $bu = $b->fetchColumn(); $b->closeCursor();
                if ($bu !== false && ((int)$bu === 0 || (int)$bu > time())) {
                    $m = $db->prepare("SELECT * FROM club_members WHERE club_id = ? AND vrc_id = ? AND role <> 'owner'"); $m->execute([(int)$r['club_id'], $vid]);
                    if ($mr = $m->fetch(PDO::FETCH_ASSOC)) {
                        $snap['club_members_vrc'][] = $mr;
                        $db->prepare("DELETE FROM club_members WHERE club_id = ? AND vrc_id = ? AND role <> 'owner'")->execute([(int)$r['club_id'], $vid]);
                    }
                }
                $moved++;
            }
            // Spalte by_id (wer gebannt hat) wird unten allgemein umgeschrieben
        }
        // --- allgemein: Spalten umschreiben (Tabellen mit id: direkt; ohne id: Zeile neu einfügen, doppelte fallen zusammen) ---
        $gen = GID_MERGE_COLS + ['club_bans' => ['by_id']];
        unset($gen['comm_srv_sanctions']);   // Sonderregel oben
        foreach ($gen as $t => $cols) {
            if (!isset($tables[$t])) continue;
            $have = db_columns($db, $t);
            $cols = array_values(array_intersect($cols, $have));
            if (!$cols) continue;
            $where = implode(' OR ', array_map(fn($c) => "$c = ?", $cols));
            $s = $db->prepare("SELECT * FROM $t WHERE $where"); $s->execute(array_fill(0, count($cols), $gn));
            $list = $s->fetchAll(PDO::FETCH_ASSOC);
            if (!$list) continue;
            if (!in_array($t, GID_MERGE_NOSNAP, true)) $snap[$t] = $list;
            if (in_array('id', $have, true) || $t === 'comm_media') {   // eigener Schlüssel (id) – Umschreiben kann nicht kollidieren
                foreach ($cols as $c) $db->prepare("UPDATE $t SET $c = ? WHERE $c = ?")->execute([$vid, $gn]);
                $moved += count($list);
                continue;
            }
            foreach ($list as $r) {
                $n = $r;
                foreach ($cols as $c) if ((string)$n[$c] === $gn) $n[$c] = $vid;
                // NULL-sicher vergleichen („c = NULL“ trifft nie – die alte Zeile bliebe sonst stehen)
                $match = implode(' AND ', array_map(fn($c) => $r[$c] === null ? "$c IS NULL" : "$c = ?", array_keys($r)));
                $db->prepare("DELETE FROM $t WHERE $match")->execute(array_values(array_filter($r, fn($x) => $x !== null)));
                $self = count($cols) === 2 && (string)$n[$cols[0]] === (string)$n[$cols[1]];   // mir selbst folgen/blockieren → weg
                if (!$self) $db->prepare("INSERT OR IGNORE INTO $t (" . implode(', ', array_keys($n)) . ') VALUES (' . implode(', ', array_fill(0, count($n), '?')) . ')')->execute(array_values($n));
                $moved++;
            }
        }
        $db->prepare('INSERT INTO gid_merges (user_id, gn_id, vrc_id, at, snapshot) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $gn, $vid, time(), json_encode($snap, JSON_UNESCAPED_UNICODE)]);
        $db->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$gn]);
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        error_log('gid_merge: ' . $e->getMessage());
        throw new GidError('Zusammenführen fehlgeschlagen – nichts wurde geändert. Bitte später erneut versuchen.');
    }
    if ($ended) gp_fire_ended(array_map(fn($x) => [$x[0] === $gn ? $vid : $x[0], $x[1], $x[2]], $ended));   // die Daten von gn_… liegen jetzt unter der VRChat-ID
    nw_log($vid, 'GhostCommunity zusammengeführt', $vid, $gn . ' · ' . $moved . ' Einträge');
    if (function_exists('audit')) audit('GhostCommunity: Daten zusammengeführt', $gn . ' → ' . $vid . ' · ' . $moved . ' Einträge', 'info');
    return $moved;
}
