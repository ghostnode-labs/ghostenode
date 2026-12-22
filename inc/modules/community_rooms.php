<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity Etappe 2 „Chaträume im Web“ (Plan: docs/ghostcommunity-plan.md, Abschnitt 5) – Brücke zwischen community.php und den
 * vorhandenen Chatraum-Funktionen in rooms.php (rm_*, Server → Kategorien → Kanäle, Rollen, Moderation) und spaces.php (cs_*, Community-Räume).
 *
 * Es gibt hier KEINE neuen Rechte und keine eigene Rechte-Logik: jede Funktion ruft die vorhandene Prüfung auf (rm_need / rm_need_srv /
 * rm_need_above / rm_perms in rooms.php, cs_* in spaces.php) mit der Identität aus der Sitzung (gid_who, ghostid.php – _mod und _nsfw immer false,
 * Parameter wie vrc_id/uid bezeichnen nur das ZIEL einer Aktion, nie den Handelnden). Erreichbar nur über community.php (POST, CSRF, Recht
 * community.use) und gid_action() mit act=room_….
 *
 * Was das Web zusätzlich verweigert (Regeln dieser Etappe, nur Einschränkungen):
 *  - 🔒 Ende-zu-Ende-Kanäle: über die room_-Aktionen nie lesen, schreiben, anheften, moderieren, melden – dafür gibt es die enc_-Aktionen
 *    (community_enc.php, nur Chiffretext). Anlegen nur mit angemeldetem Chat-Gerät. room_list zeigt Rechte und Zähler nur mit `e2e: 1`.
 *  - nie 18+: Beitrags-Einstufung wird auf „sfw“ erzwungen (Kanäle sind ohnehin nie 18+, rooms.php).
 *  - Moderations-Aktionen nur die Liste NW_ROOM_MOD; Bilder/Anhänge werden im Web nicht gesendet (nur Text).
 *  - Beitritt zu Community-Räumen nur über Einladungscode oder aus der öffentlichen Liste (nicht gelistete Räume nie per Raum-Nummer).
 */
require_once __DIR__ . '/ghostid.php';
require_once __DIR__ . '/rooms.php';
require_once __DIR__ . '/spaces.php';
require_once __DIR__ . '/gchooks.php';

/** Moderations-Aktionen, die das Web an rm_mod() weiterreicht (report_done gehört zu 🔒-Meldungen und fehlt bewusst) */
const NW_ROOM_MOD = ['queue', 'delete', 'approve', 'hide', 'timeout', 'ban', 'unban', 'kick', 'pin', 'unpin', 'slow'];
const NW_ROOM_ACTS = ['room_list', 'room_discover', 'room_join', 'room_leave', 'room_server_create', 'room_feed', 'room_send', 'room_delete', 'room_members',
    'room_pins', 'room_mod', 'room_audit', 'room_info', 'room_category_save', 'room_category_delete', 'room_channel_save', 'room_channel_delete',
    'room_role_save', 'room_role_delete', 'room_role_assign', 'room_overwrite', 'room_invite'];
/** nur lesen; alles andere (auch die Moderation samt Warteschlange) nie in „Ansicht als Rolle“ */
const NW_ROOM_READ = ['room_list', 'room_discover', 'room_feed', 'room_members', 'room_pins', 'room_audit', 'room_info'];
const NW_ROOM_ENC = '🔒 nur in der App';

/** JSON-Feld (aus POST als Text) → Liste */
function nw_room_arr(array $in, string $k): array { $v = $in[$k] ?? []; if (is_array($v)) return $v; $d = json_decode((string)$v, true); return is_array($d) ? $d : []; }

/** Textkanal zum Lesen holen: 🔒 → klare Ablehnung, sonst die vorhandene Leseprüfung (Mitglied, Sperre, Kanal-Ausnahmen) */
function nw_room_text(array $who, int $roomId, string $need = 'read'): array {
    $r = rm_get($roomId);
    if ($r['enc']) throw new GidError(NW_ROOM_ENC . '.');
    rm_need($who, $r, $need);
    return $r;
}
/** Kanal-Kopf für die Anzeige */
function nw_room_head(array $r): array { return ['id' => $r['id'], 'server' => $r['server'], 'name' => $r['name'], 'topic' => $r['topic'], 'type' => $r['ctype'], 'slow' => $r['slow']]; }
/** Zugriff für die Anzeige (Rechte kommen aus rm_access – das Web zeigt nur an, der Server prüft bei jeder Aktion neu) */
function nw_room_access(array $a): array { return ['write' => $a['write'], 'mod' => $a['mod'], 'why' => $a['why'], 'perms' => rm_bitnames((int)$a['perms'])]; }

/** Übersicht: Server → Kategorien → Kanäle (rm_list). 🔒-Kanäle erscheinen nur als Name mit Schloss; mit `e2e: 1` (Ansicht mit Browser-Krypto) wie die anderen */
function nw_room_list(array $who, array $in): array {
    $seen = [];
    foreach (nw_room_arr($in, 'seen') as $k => $v) if (count($seen) < 300) $seen[(string)(int)$k] = max(0, (int)$v);
    $L = rm_list($who, $seen);
    $e2e = in_array((string)($in['e2e'] ?? ''), ['1', 'true'], true);
    $cut = function (array $c) use ($e2e): array {
        if (!$c['enc'] || $e2e) return $c;
        return ['id' => $c['id'], 'server' => $c['server'], 'name' => $c['name'], 'topic' => '', 'type' => $c['type'], 'enc' => true, 'category' => $c['category'], 'position' => $c['position'],
            'can_write' => false, 'mod' => false, 'unread' => 0, 'mention' => false, 'perms' => []];
    };
    foreach ($L['servers'] as &$s) $s['channels'] = array_map($cut, $s['channels']);
    unset($s);
    $L['rooms'] = array_map($cut, $L['rooms']);
    if (!$e2e) unset($L['limits']['enc_members']);
    return $L + ['me' => (string)$who['vrc_id']];
}

/** Öffentliche Community-Räume zum Beitreten (nur öffentlich gelistet, aktiv) */
function nw_room_discover(array $who, array $in): array {
    $uid = (int)$who['_gid']; $out = [];
    foreach (cs_list_public(cs_line((string)($in['q'] ?? ''), 60), 40) as $s) {
        $m = cs_member((int)$s['id'], $uid);
        $out[] = ['id' => (int)$s['id'], 'name' => (string)$s['name'], 'descr' => mb_substr((string)$s['descr'], 0, 240), 'join_mode' => (string)$s['join_mode'], 'members' => cs_member_count($s),
            'mine' => (int)$s['owner_id'] === $uid ? 'owner' : ($m ? (string)$m['status'] : ''), 'question' => (string)$s['apply_question']];
    }
    return ['items' => $out];
}

/** Beitreten: mit Einladungscode (rm_join → cs_invite_accept) oder zu einem öffentlich gelisteten Raum (cs_join: offen/Anfrage, Quoten, Sperren) */
function nw_room_join(array $who, array $in): array {
    $code = strtolower(trim((string)($in['code'] ?? '')));
    if ($code !== '') return rm_join($who, $code);
    $sid = (int)($in['space'] ?? 0);
    $s = $sid > 0 ? cs_space_by_id($sid) : null;
    if (!$s || $s['status'] !== 'active' || $s['visibility'] !== 'public') throw new GidError('Raum nicht gefunden – nicht gelistete Räume brauchen einen Einladungscode.');
    return ['ok' => true, 'msg' => cs_join((int)$who['_gid'], $s, (string)($in['application'] ?? '')), 'server' => $sid];
}
function nw_room_leave(array $who, array $in): array {
    $sid = (int)($in['server'] ?? 0);
    $s = $sid > 0 ? cs_space_by_id($sid) : null;
    if (!$s) throw new GidError('Server nicht gefunden – der GhostNode-Server lässt sich nicht verlassen.');
    return ['ok' => true, 'msg' => cs_leave((int)$who['_gid'], $s)];
}
/** Neuen Community-Raum (Server) anlegen – alle Grenzen und Bedingungen prüft cs_create (Dienst eingeschaltet, Kontoalter, Anzahl, 1 je 24 h, Bedingungen) */
function nw_room_server_create(array $who, array $in): array {
    $keep = array_intersect_key($in, array_flip(['name', 'slug', 'descr', 'join_mode', 'visibility', 'terms']));
    $id = cs_create((int)$who['_gid'], $keep);
    rm_seed_space($id);
    return ['ok' => true, 'server' => $id, 'msg' => 'Raum angelegt.'];
}

/** Nachrichten eines Textkanals (neueste zuerst); blockierte Personen sind ausgeblendet */
function nw_room_feed(array $who, array $in): array {
    $r = nw_room_text($who, (int)($in['room'] ?? 0));
    $items = nc_feed($who, 'sfw', (int)($in['before'] ?? 0), '', ['room' => $r['id'], 'quiet' => !empty($in['quiet'])]);
    return ['room' => nw_room_head($r), 'access' => nw_room_access(rm_access($who, $r)), 'items' => gid_filter_posts($who, $items)];
}
/** Nachricht senden: nur Text, nie 18+; Rechte, Links, Langsam-Modus, Raten, Auto-Moderation prüft nc_create → rm_before_post */
function nw_room_send(array $who, array $in): array {
    $r = nw_room_text($who, (int)($in['room'] ?? 0));
    return nc_create($who, ['text' => (string)($in['text'] ?? ''), 'rating' => 'sfw', 'room' => $r['id'], 'parent' => 0, 'media' => []]);
}
/** Eigene Nachricht löschen (nc_delete: nur Autor:in) bzw. fremde mit Moderations-Recht (rm_mod delete: „Nachrichten verwalten“, Rangfolge, Protokoll) */
function nw_room_delete(array $who, array $in): array {
    $p = nc_post_row((int)($in['id'] ?? 0));
    $r = $p ? rm_of_post($p) : null;
    if (!$p || !$r || $r['enc'] || (string)$p['rating'] !== 'sfw') throw new GidError('Nachricht nicht gefunden.');
    if ((string)$p['author'] === (string)$who['vrc_id']) return nc_delete($who, (int)$p['id']);
    return rm_mod($who, $r['id'], 'delete', ['id' => (int)$p['id'], 'note' => (string)($in['note'] ?? '')]);
}
function nw_room_members(array $who, array $in): array { $r = nw_room_text($who, (int)($in['room'] ?? 0)); return rm_members($who, $r['id']); }
/** Angeheftete Nachrichten – nur SFW (der alte Feed = #allgemein des GhostNode-Servers enthält auch 18+-Beiträge, die die App anheften könnte) */
function nw_room_pins(array $who, array $in): array {
    $r = nw_room_text($who, (int)($in['room'] ?? 0)); $o = rm_pins($who, $r['id']);
    $o['items'] = gid_filter_posts($who, nw_room_sfw($o['items']));
    return $o;
}
/** Nur Beiträge mit Einstufung „sfw“ (nie 18+ im Web) */
function nw_room_sfw(array $items): array { return array_values(array_filter($items, fn($p) => is_array($p) && (string)($p['rating'] ?? '') === 'sfw')); }
/** Moderation: nur Aktionen aus NW_ROOM_MOD, nie in 🔒-Kanälen; Recht, Rangfolge, Ziel-Prüfung und Protokoll macht rm_mod */
function nw_room_mod(array $who, array $in): array {
    $do = (string)($in['do'] ?? '');
    if (!in_array($do, NW_ROOM_MOD, true)) throw new GidError('Unbekannte Aktion.');
    $r = rm_get((int)($in['room'] ?? 0));
    if ($r['enc']) throw new GidError(NW_ROOM_ENC . '.');
    // nie 18+ im Web: Aktionen an einer Nachricht nur bei SFW-Beiträgen (der alte Feed = #allgemein enthält auch 18+-Beiträge)
    if ($do !== 'queue' && $do !== 'slow' && (int)($in['id'] ?? 0) > 0) {
        $p = nc_post_row((int)$in['id']);
        if (!$p || (string)$p['rating'] !== 'sfw') throw new GidError('Nachricht nicht gefunden.');
    }
    $o = rm_mod($who, $r['id'], $do, $in);
    if ($do === 'queue') {   // Warteschlange/Meldungen ohne 18+-Beiträge
        $o['held'] = nw_room_sfw($o['held'] ?? []);
        $o['reports'] = array_values(array_filter($o['reports'] ?? [], function ($x) { $p = nc_post_row((int)($x['post_id'] ?? 0)); return $p && (string)$p['rating'] === 'sfw'; }));
    }
    return $o;
}

function nw_room_audit(array $who, array $in): array { return rm_audit_list($who, (int)($in['server'] ?? 0), (int)($in['before'] ?? 0)); }
function nw_room_info(array $who, array $in): array { return rm_server_info($who, (int)($in['server'] ?? 0)); }
function nw_room_category_save(array $who, array $in): array { return rm_category_save($who, (int)($in['server'] ?? 0), $in); }
function nw_room_category_delete(array $who, array $in): array { return rm_category_delete($who, (int)($in['server'] ?? 0), (int)($in['id'] ?? 0)); }
/** Kanal anlegen/ändern – neu als 🔒 nur, wenn diese Person ein angemeldetes Chat-Gerät hat (sonst könnte sie ihn selbst nicht lesen) */
function nw_room_channel_save(array $who, array $in): array {
    $enc = !empty($in['enc']) && !in_array((string)$in['enc'], ['0', 'false'], true);
    unset($in['enc']);
    $sid = (int)($in['server'] ?? 0);
    if ($enc && (int)($in['id'] ?? 0) === 0) {
        if ($sid > 0) {   // der GhostNode-Server lehnt 🔒 in rm_channel_save ab
            $st = rm_db()->prepare('SELECT COUNT(*) FROM chat_devices WHERE vrc_id = ?'); $st->execute([strtolower((string)$who['vrc_id'])]);
            if (!(int)$st->fetchColumn()) throw new GidError('🔒 Für verschlüsselte Kanäle richte zuerst die Verschlüsselung in diesem Browser ein – oder lege den Kanal in der App an.');
        }
        $in['enc'] = 1;
    }
    return rm_channel_save($who, $sid, $in);
}
function nw_room_channel_delete(array $who, array $in): array { return rm_channel_delete($who, (int)($in['id'] ?? 0)); }
function nw_room_role_save(array $who, array $in): array { $in['perms'] = nw_room_arr($in, 'perms'); return rm_role_save($who, (int)($in['server'] ?? 0), $in); }
function nw_room_role_delete(array $who, array $in): array { return rm_role_delete($who, (int)($in['server'] ?? 0), (int)($in['id'] ?? 0)); }
function nw_room_role_assign(array $who, array $in): array {
    $on = in_array((string)($in['on'] ?? ''), ['1', 'true'], true) || ($in['on'] ?? null) === true;
    return rm_role_assign($who, (int)($in['server'] ?? 0), (int)($in['role'] ?? 0), (string)($in['vrc_id'] ?? ''), $on);
}
function nw_room_overwrite(array $who, array $in): array {
    return rm_overwrite_set($who, (int)($in['room'] ?? 0), (string)($in['type'] ?? ''), (string)($in['target'] ?? ''), nw_room_arr($in, 'allow'), nw_room_arr($in, 'deny'));
}
function nw_room_invite(array $who, array $in): array { return rm_invite_new($who, (int)($in['server'] ?? 0), (int)($in['uses'] ?? 10), (int)($in['days'] ?? 7)); }

/** Einstieg aus gid_action(): $who kommt von gid_who() (Sitzung), $in sind die POST-Felder */
function nw_room_action(array $who, string $act, array $in): array {
    if (!in_array($act, NW_ROOM_ACTS, true)) throw new GidError('Unbekannte Aktion.');
    if (!in_array($act, NW_ROOM_READ, true)) gch_need_real(['preview' => $who['_preview'] ?? false]);
    elseif (!empty($who['_preview'])) $in['quiet'] = 1;   // ohne Anwesenheit zu schreiben
    try {
        return ('nw_' . $act)($who, $in);
    } catch (CsError $e) {
        throw new GidError($e->getMessage());   // Fehler aus spaces.php wie die der Chatraum-Funktionen melden (community.php fängt NcError)
    }
}
