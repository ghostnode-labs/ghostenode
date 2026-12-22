<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * „Ansicht als Rolle“ ($u['preview']) ist in GhostCommunity, Nexus Web und im Furry Hub NUR LESEN (sonst würde mit dem echten Konto geschrieben).
 * EINE Sperre: vo_gate() – läuft am Ende von guard_post() (nach CSRF und Recht, vor jedem Verteiler) und für furhub.php?api=….
 * Es gilt eine Erlaubnisliste (VO_READ): alles, was nicht darin steht, ist in der Vorschau verboten – neue Aktionen also von selbst (fail closed).
 * Wer eine neue reine Lese-Aktion baut, trägt sie hier ein (und in tools/tests/viewonly_test.php). Beenden der Vorschau, Abmelden, Not-Aus,
 * Sprache und Design laufen über admin.php, me.php, discord.php … und sind davon nicht berührt. Apps, Bot und API ohne Web-Sitzung: unverändert.
 * Stilles Schreiben beim Ansehen (gelesen-/gesehen-Marken, Anwesenheit, Verlauf) stellt vo_quiet() bzw. vo_active() im jeweiligen Modul ab.
 */
const VO_MSG = 'Nicht während „Ansicht als Rolle“.';

/** Club-Unteraktionen (cl_action), die nur lesen – gilt für community.php (club_…) und nexus.php (nw_club_…) */
const VO_CLUB_READ = ['list', 'view', 'calendar', 'queue', 'tickets', 'ticket_view', 'partners', 'invites', 'stats', 'moddash', 'task_list', 'goals',
    'event_ics', 'voice_info', 'attend', 'chat', 'stage', 'stage_now', 'couple_list', 'tpl_list', 'tpl_meta'];

/** Seite => Aktionen, die nur lesen (community.php/nexus.php: POST act · furhub.php: ?api) */
const VO_READ = [
    'community.php' => ['me', 'profile', 'feed', 'thread', 'queer_get', 'queer_view', 'follows', 'friends', 'trends', 'inbox', 'blocks',
        'room_list', 'room_discover', 'room_feed', 'room_members', 'room_pins', 'room_audit', 'room_info', 'room_mod',
        'priv_get', 'flog_get', 'net_get', 'voice_who', 'voice_line', 'voiceweb_channels',
        'fursona', 'fursona_search', 'furry_cons', 'furry_clubs'],
    'nexus.php' => [
        // VRChat (nur Abfragen)
        'state', 'feed', 'user', 'search', 'notifications', 'shop', 'shop_browse', 'global_stats', 'hot_worlds', 'groups', 'group', 'group_members',
        'group_requests', 'group_bans', 'group_instances', 'group_audit', 'user_mutuals', 'group_friends', 'user_mod', 'calendar', 'push_info',
        'discord_online', 'gallery', 'inventory', 'infopush', 'avatar', 'favs', 'fav_status', 'recent_instances', 'stats', 'encounters', 'timeline',
        'worlds', 'world', 'instance', 'avatars', 'tr_status', 'avatar_db', 'avatar_providers', 'moderations', 'group_posts', 'group_search',
        // Desktop-Client
        'client_overview', 'client_log', 'client_players', 'client_visits', 'client_osc_status',
        // Nexus Web: Community, Pulse, Steckbriefe
        'nw_me', 'nw_feed', 'nw_follows', 'nw_trends', 'nw_inbox', 'nw_req_list', 'nw_compat', 'nw_thread', 'nw_profile', 'nw_mod_queue',
        'nw_pulse', 'nw_pulse_comments', 'nw_sb_list', 'nw_sb_get', 'nw_sb_creator', 'nw_sb_queue',
        // 8.2
        'nxp_heart', 'nxp_devices', 'nxp_week', 'nxp_wish', 'nxp_profile_extra', 'nxp_toy_status', 'nxp_toy_log',
    ],
    'furhub.php' => ['stats', 'sonas', 'pet', 'pet_backups', 'cards', 'cards_shared', 'overview', 'gb'],
];

/**
 * Läuft diese Anfrage in „Ansicht als Rolle“? Ohne Web-Sitzung (Apps, Bot, API mit Token, Cron auf der Kommandozeile) nein. Achtung: die
 * Hintergrund-Aufgaben aus tasks_pseudo_cron() laufen in der Anfrage der betrachtenden Person – dort also ja; wer hier etwas unterlässt,
 * beschränkt es deshalb auf den eigenen Stand (z. B. vrc_call).
 */
function vo_active(): bool {
    if (!function_exists('current_user')) return false;
    $u = current_user();
    return !empty($u['preview']);
}

/** Seiten, für die die Sperre gilt; jede weitere nexus*.php fällt von selbst darunter */
function vo_page(string $script): string {
    $p = basename($script);
    return isset(VO_READ[$p]) || preg_match('/^nexus[a-z0-9_]*\.php$/D', $p) ? $p : '';
}

/** Darf diese Anfrage in der Vorschau laufen? $in = POST-Felder */
function vo_allowed(string $page, string $act, array $in): bool {
    // Not-Stopp geht immer: Spielzeug stoppen, Partner-Link pausieren/beenden, Session per Safeword beenden
    if ($page === 'nexus.php') {
        if ($act === 'nxp_toy_send') return ($in['c'] ?? '') === 'stop';
        if ($act === 'nxp_toy_link') return in_array($in['do'] ?? '', ['pause', 'end'], true);
        if ($act === 'nw_sess_end') return true;
        // Schutz steigt, nur Eigenes: NSFW ausschalten, Anfrage zurückziehen bzw. Verbindung lösen (nc_req_withdraw prüft die Beteiligung)
        if ($act === 'nw_nsfw') return in_array($in['on'] ?? '', ['', '0'], true);
        if ($act === 'nw_req_withdraw') return true;
    }
    // Formulare von community.php (Webseiten-Profil, Fursona, Widerruf) schreiben immer, egal was in „act“ steht
    if ($page === 'community.php' && (isset($in['gcweb']) || isset($in['gcfury']) || isset($in['gcpriv']))) return false;
    $club = $page === 'community.php' ? 'club_' : ($page === 'nexus.php' ? 'nw_club_' : '');
    if ($club !== '' && strncmp($act, $club, strlen($club)) === 0) return in_array(substr($act, strlen($club)), VO_CLUB_READ, true);
    if (!in_array($act, VO_READ[$page] ?? [], true)) return false;
    // Lese-Aktionen mit einem schreibenden Zweig
    if ($act === 'room_mod') return ($in['do'] ?? '') === 'queue';
    if ($act === 'discord_online' || $act === 'avatar_providers') return !isset($in['save']);
    return true;
}

/** Schreibende Beigaben einer Lese-Aktion abstellen (gelesen/gesehen, neu abgleichen) – ändert die POST-Felder */
function vo_quiet(string $page, string $act, array &$in): void {
    if ($act === 'inbox' || $act === 'nw_inbox') unset($in['seen'], $in['on']);
    if ($act === 'room_feed') $in['quiet'] = '1';
    if ($page === 'nexus.php' && $act === 'state') unset($in['refresh'], $in['force']);
    if ($page === 'nexus.php' && $act === 'calendar') unset($in['refresh']);
    if ($page === 'nexus.php' && $act === 'notifications') $in['cached'] = '1';
}

/** Die Sperre. Außerhalb der Vorschau und auf anderen Seiten passiert nichts. */
function vo_gate(?string $api = null): void {
    if (!vo_active()) return;
    $page = vo_page((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($page === '') return;
    $act = $api ?? (is_string($_POST['act'] ?? null) ? $_POST['act'] : '');
    // furhub.php verteilt POSTs nach „hub_action“ (hub_handle_post) bzw. ?api – „act“ liest dort niemand: ohne ausdrückliches $api immer sperren
    if (!($page === 'furhub.php' && $api === null) && vo_allowed($page, $act, $_POST)) { vo_quiet($page, $act, $_POST); return; }
    if ($api !== null || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false || isset($_POST['act'])) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        exit(json_encode(['error' => VO_MSG], JSON_UNESCAPED_UNICODE));
    }
    render_notice_page(403, '⛔', 'Nur ansehen', VO_MSG);
}
