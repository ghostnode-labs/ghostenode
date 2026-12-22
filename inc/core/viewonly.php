<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * „Ansicht als Rolle“ ($u['preview']) ist auf den Mitglieder-Seiten NUR LESEN (sonst würde mit dem echten Konto geschrieben).
 * EINE Sperre: vo_gate() – läuft in current_user() für jede Anfrage, die nicht GET/HEAD/OPTIONS ist, also auf JEDER Seite mit Web-Sitzung,
 * auch auf neuen (fail closed). Zusätzlich furhub.php?api=… (auch GET) und wenige GET-Wege, die etwas anlegen (oauth.php, auth-discord.php,
 * auth-telegram.php, budget.php Bank-Rückkehr) – dort steht vo_active().
 * Erlaubt ist nur, was unten ausdrücklich steht: reine Lese-Aktionen (VO_READ/VO_CLUB_READ) und Aktionen, bei denen der Schutz steigt
 * (Stopp, Not-Aus, Privat, 18+ aus, Widerrufe) oder die nur die eigene Anmeldung/Darstellung betreffen (vo_other). Wer eine neue Aktion
 * freigibt, trägt sie hier ein (und in tools/tests/viewonly_test.php). admin.php ist ausgenommen (VO_EXEMPT): dort gelten die simulierten
 * Rechte. Apps, Bot und API ohne Web-Sitzung: unverändert.
 * Stilles Schreiben beim Ansehen (gelesen-/gesehen-Marken, Anwesenheit, Verlauf) stellt vo_quiet() bzw. vo_active() im jeweiligen Modul ab.
 */
const VO_MSG = 'Nicht während „Ansicht als Rolle“.';

/** Club-Unteraktionen (cl_action), die nur lesen – gilt für community.php (club_…) und nexus.php (nw_club_…) */
const VO_CLUB_READ = ['list', 'view', 'calendar', 'queue', 'tickets', 'ticket_view', 'partners', 'invites', 'stats', 'moddash', 'task_list', 'goals',
    'event_ics', 'voice_info', 'attend', 'chat', 'stage', 'stage_now', 'couple_list', 'tpl_list', 'tpl_meta'];

/** Seiten ganz ohne Sperre */
const VO_EXEMPT = [
    'admin.php',     // Zentrale: simulierte Rechte gelten schon; „Vorschau beenden“ und Abmelden
    'sperre.php',    // Bildschirmsperre: sperren/entsperren
    'session.php',   // eigene Anmeldung verlängern
    'preview.php',   // Formatierungs-Vorschau, speichert nichts
];

/** me.php → Datenschutz-Center (action=priv, do=…): nur Widerrufe/Abschalten */
const VO_ME_REVOKE = ['public_off', 'device_revoke', 'watch_revoke', 'devices_all', 'sessions_others', 'apps_all', 'app_revoke', 'mcc_all', 'mcc_revoke',
    'dc_sync_off', 'dc_online_off', 'dc_supporter_off', 'dc_warn_off', 'newsletter_off', 'hooks_off'];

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

/** Seitenname, wenn die Sperre dort gilt, sonst '' */
function vo_page(string $script): string {
    $p = basename($script);
    return in_array($p, VO_EXEMPT, true) ? '' : $p;
}

/**
 * Freigaben der übrigen Seiten. Jede Regel liest GENAU die Felder, nach denen die Seite selbst verteilt – sonst ließe sich die Sperre mit
 * einem zweiten Feld ablenken.
 */
function vo_other(string $page, array $in, array $get): bool {
    $s = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    $action = $s('action'); $act = $s('act');
    switch ($page) {
        case 'me.php':
            if ($action === 'look' || $action === 'sitetheme') return true;   // Darstellung, Design
            if ($action === 'age18_nsfw') return $s('on') !== '1';   // 18+ ausschalten
            if ($action === 'newsletter') return $s('do') === 'off';
            return $action === 'priv' && in_array($s('do'), VO_ME_REVOKE, true);
        case 'daten18.php': return in_array($action, ['a94_private_on', 'private_on', 'g18f_revoke'], true);   // Ein-Klick-Privat, Freigaben zurück
        case 'auszeit18.php':   // ?a= geht vor action
            $a = is_string($get['a'] ?? null) ? $get['a'] : '';
            return $a !== '' ? in_array($a, ['ping', 'lock'], true) : $action === 'g18f_revoke';   // Jetzt sperren; Freigaben zurück – nie wieder öffnen
        case 'g18.php':
            if (in_array($act, ['g18_optout', 'g18_revoke', 'g18_tg_end', 'g18f_revoke'], true)) return true;
            if ($act === 'g18k_optin') return $s('on') !== '1';
            return $act === 'g18_tlang' && $s('v') !== 'sex';
        case 'g18api.php':
            if ($act === 'g18k_share_del' || $act === 'r_end') return true;
            return $act === 'r_app_do' && in_array($s('do'), ['end', 'stop', 'pause'], true);
        case 'strip.php': return $act === 'optout';
        case 'chat18.php': return $action === 'leave';
        case 'alter18.php': return $action === 'withdraw';
        case 'discord.php': return $act === 'nsfw_off';   // 18+-Not-Aus
        case 'postfach.php': return $action === 'apppw_revoke';
        case 'api.php': return $action === 'key_revoke';
        case 'newsletter.php':   // ?u= Abmelde-Link · ?c= Bestätigen (= Einwilligung) · sonst do=off
            if (isset($get['u'])) return true;
            return !isset($get['c']) && $s('do') === 'off';
        case 'medien.php': return in_array($act, ['search', 'favs', 'saved'], true) || ($act === 'mode_set' && $s('mode') !== 'nsfw');
        case 'widgets.php':   // verteilt nach $_POST + $_GET
            $m = $in + $get;
            return in_array($m['act'] ?? '', ['render', 'catalog', 'layout_export', 'prefs_export'], true);
        case 'feed.php': return in_array($act, ['sources', 'items', 'item'], true);
        case 'webauthn.php': return in_array($get['a'] ?? '', ['stepup_options', 'stepup_finish'], true);   // nur die eigene Anmeldung bestätigen
    }
    return false;
}

/** Darf diese Anfrage in der Vorschau laufen? $in = POST-Felder */
function vo_allowed(string $page, string $act, array $in, ?array $get = null): bool {
    if (!isset(VO_READ[$page])) return vo_other($page, $in, $get ?? $_GET);
    // furhub.php verteilt POSTs zuerst nach „hub_action“ (hub_handle_post), dann nach ?api – Links bearbeiten also nie
    if ($page === 'furhub.php' && isset($in['hub_action'])) return false;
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
    if ($page === 'feed.php' && $act === 'item') $in['keep_unread'] = '1';
}

/** Die Sperre. Außerhalb der Vorschau und auf den ausgenommenen Seiten passiert nichts. */
function vo_gate(?string $api = null): void {
    if (!vo_active()) return;
    $page = vo_page((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($page === '') return;
    // der Name, nach dem die Seite verteilt: furhub.php nach ?api, sonst POST „act“
    $key = $page === 'furhub.php' ? ($api ?? ($_GET['api'] ?? '')) : ($_POST['act'] ?? '');
    $act = is_string($key) ? $key : '';
    if (vo_allowed($page, $act, $_POST)) { vo_quiet($page, $act, $_POST); return; }
    $json = $api !== null || isset($_POST['act']) || isset($_POST['ajax']) || isset($_GET['api']) || isset($_GET['a'])
        || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
        || stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false;
    if ($json) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        exit(json_encode(['error' => VO_MSG], JSON_UNESCAPED_UNICODE));
    }
    render_notice_page(403, '⛔', 'Nur ansehen', VO_MSG);
}
