<?php
/**
 * Nexus Community – Schnittstelle für die VRC-Nexus-App (JSON, ohne Sitzung/Cookies).
 * <title>Nexus Community</title>
 *
 * Jede Anfrage: {"token": Konto-Token (nexusacct), "key": optional NXK1 mit Recht „mod“}
 *   feed {rating:"sfw"|"nsfw", before, author} · thread {id} · post {text, rating, media[], parent} · edit {id,text} · delete {id}
 *   react {id, emoji} · report {id, reason} · upload {data(base64), rating} · media {id} → Bild (binär)
 *   profile {id} · profile_save {…} · mod_queue · mod {do, id, note, hours, vrc_id, media, report}
 *   9.5 Chaträume (inc/modules/rooms.php): feed {room, quiet} · post {room} · rooms {seen} · room_members/room_pins {room} · room_mod {room, do, id, vrc_id, minutes, secs, note}
 *       room_audit/srv_info {server} · srv_category/srv_channel/srv_role {server, …, delete} · srv_role_assign · srv_overwrite · srv_invite · srv_join {code}
 *       🔒 enc_members/enc_history/enc_post/enc_delete/enc_report {room, id, text, ts, rsig, ik_sig?, reason, unverified?} · room_mod do=queue {unverified:1} = App zeigt „nicht bestätigt“ an (sonst fehlen solche Meldungen, Zahl in hidden) · live_rooms {token} (nur Live-Dienst mit X-GhostNode-Live) → {box, rooms:[IDs]}
 *   5.3: feed {q, tag, mode:"following"|"saved"} · save {id,on} · follow {id,on} · follows · trends {rating} · inbox {seen}
 * NSFW wird bei jeder Anfrage serverseitig geprüft (Verified 18+ + NSFW an) – auch für Bilder und Antworten.
 */
require_once __DIR__ . '/inc/core/jsonguard.php'; json_guard();
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/nexuscomm.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$out = function (array $o, int $code = 200) { json_guard_clean(); header('Content-Type: application/json; charset=utf-8'); http_response_code($code); echo json_encode(nx_out_public($o), JSON_UNESCAPED_UNICODE); exit; };   // GhostID-Konten nach außen nur mit öffentlicher Kennung
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $out(['error' => 'Nur POST.'], 405);
$a = (string)($_GET['a'] ?? '');
// 9.5: Live-Dienst fragt, welche Chaträume ein Konto mitlesen darf – nur mit dem gemeinsamen Schlüssel (GN_LIVE_SECRET), Vergleich in konstanter Zeit
$live_secret = (string)getenv('GN_LIVE_SECRET');
if ($a === 'live_rooms') {
    if (strlen($live_secret) < 32 || !hash_equals(hash('sha256', $live_secret), hash('sha256', (string)($_SERVER['HTTP_X_GHOSTNODE_LIVE'] ?? '')))) $out(['error' => 'Nur für den Live-Dienst.'], 403);
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 4000), true);
    try { $who = nc_who(['token' => (string)(is_array($in) ? ($in['token'] ?? '') : '')]); require_once __DIR__ . '/inc/modules/toybox.php'; $out(['box' => tb_hash((string)$who['vrc_id']), 'rooms' => rm_live_rooms($who)]); }
    catch (NxError | NcError $e) { $out(['error' => $e->getMessage()], 401); }
    catch (Throwable $e) { error_log('nexuscomm live_rooms: ' . $e->getMessage()); $out(['error' => 'Serverfehler.'], 500); }
}
if (nw_rate_over('c|' . client_ip(), $a === 'media' ? 600 : 120)) $out(['error' => 'Zu viele Anfragen – kurz warten.'], 429);
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 8 * 1048576), true);
if (!is_array($in)) $out(['error' => 'JSON erwartet.'], 400);
try {
    $who = nc_who($in);
    switch ($a) {
        case 'me': $out(['vrc_id' => $who['vrc_id'], 'mod' => $who['_mod'], 'nsfw' => $who['_nsfw'], 'reactions' => NC_REACTIONS, 'sanction' => nc_sanction($who['vrc_id'])]);
        case 'feed': $out(['items' => nc_feed($who, (string)($in['rating'] ?? 'sfw'), (int)($in['before'] ?? 0), (string)($in['author'] ?? ''), ['q' => (string)($in['q'] ?? ''), 'tag' => (string)($in['tag'] ?? ''), 'mode' => (string)($in['mode'] ?? ''), 'room' => (int)($in['room'] ?? 0), 'quiet' => !empty($in['quiet'])])]);
        // 9.5 Chaträume: Server → Kategorien → Kanäle, Rollen, 🔒 verschlüsselte Kanäle (nur Chiffretext)
        case 'rooms': $out(rm_list($who, is_array($in['seen'] ?? null) ? array_map('intval', array_slice($in['seen'], 0, 300, true)) : []));
        case 'room_members': $out(rm_members($who, (int)($in['room'] ?? 0)));
        case 'room_mod': $out(rm_mod($who, (int)($in['room'] ?? 0), (string)($in['do'] ?? ''), $in));
        case 'room_pins': $out(rm_pins($who, (int)($in['room'] ?? 0)));
        case 'room_audit': $out(rm_audit_list($who, (int)($in['server'] ?? 0), (int)($in['before'] ?? 0)));
        case 'srv_info': $out(rm_server_info($who, (int)($in['server'] ?? 0)));
        case 'srv_category': $out(!empty($in['delete']) ? rm_category_delete($who, (int)($in['server'] ?? 0), (int)($in['id'] ?? 0)) : rm_category_save($who, (int)($in['server'] ?? 0), $in));
        case 'srv_channel': $out(!empty($in['delete']) ? rm_channel_delete($who, (int)($in['id'] ?? 0)) : rm_channel_save($who, (int)($in['server'] ?? 0), $in));
        case 'srv_role': $out(!empty($in['delete']) ? rm_role_delete($who, (int)($in['server'] ?? 0), (int)($in['id'] ?? 0)) : rm_role_save($who, (int)($in['server'] ?? 0), $in));
        case 'srv_role_assign': $out(rm_role_assign($who, (int)($in['server'] ?? 0), (int)($in['role'] ?? 0), (string)($in['vrc_id'] ?? ''), !empty($in['on'])));
        case 'srv_overwrite': $out(rm_overwrite_set($who, (int)($in['room'] ?? 0), (string)($in['type'] ?? ''), (string)($in['target'] ?? ''), $in['allow'] ?? 0, $in['deny'] ?? 0));
        case 'srv_invite': $out(rm_invite_new($who, (int)($in['server'] ?? 0), (int)($in['uses'] ?? 10), (int)($in['days'] ?? 7)));
        case 'srv_join': $out(rm_join($who, (string)($in['code'] ?? '')));
        case 'enc_members': $out(rm_enc_members($who, (int)($in['room'] ?? 0)));
        case 'enc_post': $out(rm_enc_post($who, (int)($in['room'] ?? 0), $in));
        case 'enc_history': $out(rm_enc_history($who, (int)($in['room'] ?? 0), (int)($in['before'] ?? 0), (int)($in['after'] ?? 0), !empty($in['quiet'])));
        case 'enc_delete': $out(rm_enc_delete($who, (int)($in['room'] ?? 0), (int)($in['id'] ?? 0)));
        case 'enc_report': $out(rm_enc_report($who, (int)($in['room'] ?? 0), $in));
        case 'save': $out(nc_save($who, (int)($in['id'] ?? 0), !empty($in['on'])));
        case 'follow': $out(nc_follow($who, (string)($in['id'] ?? ''), !empty($in['on'])));
        case 'follows': $out(nc_follows($who));
        case 'trends': $out(nc_trends($who, (string)($in['rating'] ?? 'sfw')));
        case 'inbox': $out(nc_inbox($who, !empty($in['seen'])));
        // 6.0 (18+): Anfragen, Verbindungen, Kompatibilität, Consent-Check
        case 'req_list': $out(nc_req_list($who));
        case 'req_send': $out(nc_req_send($who, (string)($in['id'] ?? ''), (string)($in['message'] ?? ''), (string)($in['limits'] ?? '')));
        case 'req_answer': $out(nc_req_answer($who, (int)($in['id'] ?? 0), !empty($in['accept'])));
        case 'req_withdraw': $out(nc_req_withdraw($who, (int)($in['id'] ?? 0)));
        case 'compat': $out(nc_compat($who, (string)($in['id'] ?? '')));
        case 'sess_start': $out(nc_sess_start($who, (string)($in['id'] ?? ''), (array)($in['terms'] ?? [])));
        case 'sess_answer': $out(nc_sess_answer($who, (int)($in['id'] ?? 0), !empty($in['agree']), (array)($in['terms'] ?? [])));
        case 'sess_end': $out(nc_sess_end($who, (int)($in['id'] ?? 0), (string)($in['reason'] ?? 'done')));
        case 'thread': $out(nc_thread($who, (int)($in['id'] ?? 0)));
        case 'post': $out(nc_create($who, $in));
        case 'edit': $out(nc_edit($who, (int)($in['id'] ?? 0), (string)($in['text'] ?? '')));
        case 'delete': $out(nc_delete($who, (int)($in['id'] ?? 0)));
        case 'react': $out(nc_react($who, (int)($in['id'] ?? 0), (string)($in['emoji'] ?? '')));
        case 'report': $out(nc_report($who, (int)($in['id'] ?? 0), (string)($in['reason'] ?? ''), (string)($in['category'] ?? '')));
        case 'upload': $out(nc_upload($who, $in));
        case 'media': { [$mime, $bin] = nc_media_get($who, (string)($in['id'] ?? '')); header('Content-Type: ' . $mime); header('Cache-Control: private, no-store'); header('Content-Length: ' . strlen($bin)); echo $bin; exit; }
        case 'profile': $out(['profile' => nc_profile($who, trim((string)($in['id'] ?? '')) !== '' ? (string)$in['id'] : (string)$who['vrc_id'])]);
        case 'world': $out(nc_world($who, (string)($in['world'] ?? '')));
        case 'world_note': $out(nc_world_note($who, (string)($in['world'] ?? ''), (string)($in['text'] ?? '')) + ['msg' => 'Beschreibung gespeichert.']);
        case 'profile_save': $out(['profile' => nc_profile_save($who, $in), 'msg' => 'Profil gespeichert.']);
        case 'profile_items': $out(nc_profile_items($who, $in) + ['msg' => 'Ghost18Profil aktualisiert.']);
        case 'mod_queue': $out(nc_mod_queue($who));
        case 'mod': $out(nc_mod($who, (string)($in['do'] ?? ''), $in));
    }
    $out(['error' => 'Unbekannte Aktion.'], 400);
} catch (NxError | NcError $e) {
    $out(['error' => $e->getMessage()], $e->getMessage() === 'Nicht angemeldet.' ? 401 : 400);
} catch (Throwable $e) {
    error_log('nexuscomm: ' . $e->getMessage());
    $out(['error' => 'Serverfehler.'], 500);
}
