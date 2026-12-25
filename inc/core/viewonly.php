<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * „Ansicht als Rolle“ ($u['preview']) ist auf den Mitglieder-Seiten NUR LESEN (sonst würde mit dem echten Konto geschrieben).
 * EINE Sperre: vo_early() – läuft beim Laden von inc/core/auth.php, also BEVOR irgendein Seitencode etwas tun kann (nie mitten in einer
 * Änderung), für jede Anfrage mit Vorschau-Sitzung, die nicht GET/HEAD/OPTIONS ist – auf JEDER Seite, auch auf neuen (fail closed). Zusätzlich furhub.php?api=… (auch GET) und wenige GET-Wege, die etwas anlegen (oauth.php, auth-discord.php,
 * auth-telegram.php, budget.php Bank-Rückkehr) – dort steht vo_active().
 * Erlaubt ist nur, was unten ausdrücklich steht: reine Lese-Aktionen (VO_READ/VO_CLUB_READ) und Aktionen, bei denen der Schutz steigt
 * (Stopp, Not-Aus, Privat, 18+ aus, Widerrufe) oder die nur die eigene Anmeldung/Darstellung betreffen (vo_other). Wer eine neue Aktion
 * freigibt, trägt sie hier ein (und in tools/tests/viewonly_test.php). admin.php ist von der Erlaubnisliste ausgenommen (dort gelten die
 * simulierten Rechte); nur Änderungen am eigenen echten Konto stehen in der Sperrliste VO_ADMIN_DENY. Apps, Bot und API ohne Web-Sitzung: unverändert.
 * Stilles Schreiben beim Ansehen (gelesen-/gesehen-Marken, Anwesenheit, Verlauf) stellt vo_quiet() bzw. vo_active() im jeweiligen Modul ab.
 */
const VO_MSG = 'Nicht während „Ansicht als Rolle“.';
const VO_GONE_MSG = 'Die angesehene Rolle wurde gelöscht – die Vorschau ist beendet, es wurde nichts geändert. Bitte die Seite neu laden.';
/** g18.php: Widerrufe, die endgültig löschen – gesperrt, mit diesem Zusatz */
const VO_MSG_REVOKE = 'Vorschau beenden, um zu widerrufen.';

/** Club-Unteraktionen (cl_action), die nur lesen – gilt für community.php (club_…) und nexus.php (nw_club_…) */
const VO_CLUB_READ = ['list', 'view', 'calendar', 'queue', 'tickets', 'ticket_view', 'partners', 'invites', 'stats', 'moddash', 'task_list', 'goals',
    'event_ics', 'voice_info', 'attend', 'chat', 'stage', 'stage_now', 'couple_list', 'tpl_list', 'tpl_meta'];

/** Seiten ganz ohne Sperre */
const VO_EXEMPT = [
    'admin.php',     // Zentrale: simulierte Rechte gelten schon (eigenes Konto: VO_ADMIN_DENY)
    'sperre.php',    // Bildschirmsperre: sperren/entsperren
    'session.php',   // eigene Anmeldung verlängern
    'preview.php',   // Formatierungs-Vorschau, speichert nichts
    'konto-zurueck.php',   // „Das war ich nicht“ (Rettung, Nachweis ist der Einmal-Link)
    'passwort-neu.php',    // neues Passwort per Einmal-Link
];

/** admin.php (POST action): Änderungen am ECHTEN eigenen Konto, die kein Recht brauchen – Profil/Passwort, Verknüpfungen, E-Mail, 2FA, Passkeys */
const VO_ADMIN_DENY = ['account_save', 'acc_unlink', 'acc_tg_unlink', 'acc_first_pw', 'acc_email', 'totp_begin', 'totp_confirm', 'totp_disable',
    'totp_recovery', 'wa_rename', 'wa_delete', 'wa_cls'];   // Passkey hinzufügen läuft über webauthn.php (dort nicht freigegeben)

/** admin.php: Benutzerverwaltung am EIGENEN Konto – in der Vorschau ebenso gesperrt wie VO_ADMIN_DENY */
function vo_admin_own(array $in, int $uid): bool {
    if ($uid <= 0) return false;
    $a = $in['action'] ?? '';
    if (in_array($a, ['user_save', 'user_2fa_reset', 'user_delete'], true)) return (int)($in['id'] ?? 0) === $uid;
    return $a === 'user_bulk' && in_array($uid, array_map('intval', (array)($in['ids'] ?? [])), true);
}

/** GhostCommunity: Einwilligungen (gp_set-Feld => Wert „aus“) – in der Vorschau geht nur dieser Wert (Widerruf), nie Einschalten */
const VO_CONSENT_OFF = ['log_on' => '0', 'follow_visible' => '0', 'meet_on' => '0', 'net_on' => '0', 'voice_show' => 'none'];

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
            if (in_array($act, ['g18_tg_end', 'g18f_revoke'], true)) return true;   // g18_optout/g18_revoke löschen endgültig → gesperrt
            if ($act === 'g18k_optin') return $s('on') !== '1';
            return $act === 'g18_tlang' && $s('v') !== 'sex';
        case 'g18api.php':
            if ($act === 'g18k_share_del' || $act === 'r_end') return true;
            return $act === 'r_app_do' && in_array($s('do'), ['end', 'stop', 'pause'], true);
        case 'strip.php': return $act === 'optout' || $act === 'strip_optout';
        case 'chat18.php': return $action === 'leave';
        case 'alter18.php': return $action === 'withdraw';
        case 'discord.php': return $act === 'nsfw_off';   // 18+-Not-Aus
        case 'postfach.php': return $action === 'apppw_revoke';
        case 'api.php': return $action === 'key_revoke';
        case 'newsletter.php':   // ?u= Abmelde-Link · ?c= Bestätigen (= Einwilligung) · sonst do=off
            if (isset($get['u'])) return true;
            return !isset($get['c']) && $s('do') === 'off';
        case 'medien.php': return in_array($act, ['search', 'favs', 'saved', 'yt_feed', 'yt_list', 'yt_export', 'yt_segmente'], true) || ($act === 'mode_set' && $s('mode') !== 'nsfw');   // yt_*: nur lesen (yt_feed lädt in der Vorschau nichts nach)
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
    if ($page === 'admin.php') return !in_array($in['action'] ?? '', VO_ADMIN_DENY, true) && !vo_admin_own($in, (int)($_SESSION['auth']['uid'] ?? 0));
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
    if ($page === 'community.php') {
        // Formulare gehen vor „act“ (wie in community.php): Webseiten-Profil und Fursona schreiben immer, „Alle widerrufen“ darf
        if (isset($in['gcweb']) || isset($in['gcfury'])) return false;
        if (isset($in['gcpriv'])) return $in['gcpriv'] === 'off';
        // Widerrufe: nur in Richtung „aus“ (die Module prüfen dasselbe noch einmal)
        if ($act === 'queer_consent') return !in_array($in['on'] ?? '', ['1', 'true'], true);
        if ($act === 'priv_set' || $act === 'flog_set') { $k = $in['k'] ?? ''; return is_string($k) && isset(VO_CONSENT_OFF[$k]) && ($in['v'] ?? null) === VO_CONSENT_OFF[$k]; }
    }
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

/**
 * „Vorschau beenden“ + Hinweis für Seiten ohne auth_corner, Sperr-Hinweis und Wartungsseite – eine fest unten schwebende Leiste
 * (verschiebt kein Seitenlayout). Liest nur die Sitzung: läuft auch im Ausgabe-Filter, wo current_user() nichts verloren hat.
 */
function vo_bar_html(): string {
    if (empty($_SESSION['auth']['preview'])) return '';
    $base = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return '<div class="sb-preview vo-bar" role="status"><span>Ansicht als Rolle: nur ansehen (Ausschalten und Stopp gehen).</span>'
        . '<form method="post" action="' . htmlspecialchars($base . '/admin.php', ENT_QUOTES) . '">' . (function_exists('csrf_field') ? csrf_field() : '')
        . '<input type="hidden" name="action" value="preview_end"><button type="submit">Vorschau beenden</button></form></div>'
        . '<style>.vo-bar{position:fixed;left:50%;bottom:8px;transform:translateX(-50%);z-index:2147483000;display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:center;'
        . 'box-sizing:border-box;width:max-content;max-width:calc(100vw - 16px);padding:6px 14px;background:#2a2140;color:#e9dcff;border:1px solid #bd93f9;border-radius:10px;font:500 .8rem/1.4 system-ui,sans-serif}'
        . '.vo-bar form{margin:0}.vo-bar button{min-height:28px;padding:2px 12px;background:transparent;color:inherit;border:1px solid currentColor;border-radius:6px;font:inherit;cursor:pointer}'
        . '.vo-bar button:focus-visible{outline:2px solid #38d5e6;outline-offset:2px}@media (pointer:coarse){.vo-bar button{min-height:44px;padding:2px 16px}}body{padding-bottom:64px}</style>';
}

/** Die Leiste in eine fertige HTML-Seite setzen (hinter <body>), außer die Seite hat schon das Vorschau-Banner (site_banners) */
function vo_bar_inject(string $buf): string {
    if (empty($_SESSION['auth']['preview']) || strpos($buf, 'sb-preview') !== false) return $buf;
    foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return $buf;
    if ((ltrim(substr($buf, 0, 200))[0] ?? '') !== '<' || !preg_match('/<body\b[^>]*>/i', $buf, $m, PREG_OFFSET_CAPTURE)) return $buf;
    $at = $m[0][1] + strlen($m[0][0]);
    return substr($buf, 0, $at) . vo_bar_html() . substr($buf, $at);
}

/** Die Sperre für diese Anfrage durchsetzen (nur aufrufen, wenn sie in der Vorschau läuft) */
function vo_block(?string $api = null): void {
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $page = $script === 'admin.php' ? $script : vo_page($script);
    if ($page === '') return;
    // der Name, nach dem die Seite verteilt: furhub.php nach ?api, sonst POST „act“
    $key = $page === 'furhub.php' ? ($api ?? ($_GET['api'] ?? '')) : ($_POST['act'] ?? '');
    $act = is_string($key) ? $key : '';
    if (vo_allowed($page, $act, $_POST)) { vo_quiet($page, $act, $_POST); return; }
    $msg = VO_MSG;
    $del = $page === 'g18.php' && in_array($act, ['g18_optout', 'g18_revoke'], true);
    if ($del) $msg .= ' ' . VO_MSG_REVOKE;
    $json = $api !== null || (isset($_POST['act']) && !$del) || isset($_POST['ajax']) || isset($_GET['api']) || isset($_GET['a'])
        || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
        || stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false;
    if ($json) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        exit(json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE));
    }
    render_notice_page(403, '⛔', 'Nur ansehen', $msg);
}

/** Ausdrücklicher Aufruf für Wege, die auch per GET laufen (furhub.php?api=…) */
function vo_gate(?string $api = null): void {
    if (vo_active()) vo_block($api);
}

/**
 * Die zentrale Sperre, am Ende von inc/core/auth.php: jede ändernde Anfrage mit Vorschau-Sitzung – vor jedem Seitencode. Liest die Sitzung
 * selbst (nicht current_user(), das hängt Sperrschirm und Auszeit an und würde das Ergebnis vor dem Laden aller Teile merken). Eine
 * abgelaufene Sitzung sperrt nicht – dann entscheidet current_user() wie immer. Wurde die Vorschau-Rolle gelöscht, wird die nächste Änderung
 * einmal abgelehnt und die Vorschau beendet.
 */
function vo_early(): void {
    if (PHP_SAPI === 'cli' || in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'OPTIONS'], true)) return;
    if (session_status() !== PHP_SESSION_ACTIVE && !auth_has_cookie()) return;
    auth_session();
    $s = $_SESSION['auth'] ?? null;
    if (empty($s['uid']) || empty($s['preview'])) return;
    if (time() - (int)($s['last'] ?? 0) > (!empty($s['remember']) ? AUTH_REMEMBER : AUTH_IDLE_TIMEOUT)) return;
    $st = site_db()->prepare('SELECT COUNT(*) FROM roles WHERE id = ?'); $st->execute([(int)$s['preview']]);
    $known = (int)$st->fetchColumn() > 0; $st->closeCursor();
    if ($known) { vo_block(); return; }
    vo_early_gone();
}

/**
 * Die angesehene Rolle wurde gelöscht. Die Seite, von der diese Änderung kommt, war noch eine Vorschau: was dort erlaubt war (Stopp, Widerruf,
 * „Vorschau beenden“), läuft wie bisher; alles andere wird einmal abgelehnt und die Vorschau beendet. In der Zentrale zählt nur Beenden/Abmelden
 * (ihre übrigen Aktionen begrenzen in der Vorschau sonst die Rechte der Rolle).
 */
function vo_early_gone(): void {
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $page = $script === 'admin.php' ? $script : vo_page($script);
    if ($page === '') return;
    $key = $page === 'furhub.php' ? ($_GET['api'] ?? '') : ($_POST['act'] ?? '');
    $pass = $page === 'admin.php' ? in_array($_POST['action'] ?? '', ['preview_end', 'logout'], true)
        : vo_allowed($page, is_string($key) ? $key : '', $_POST);
    if ($pass) { vo_block(); return; }   // vo_block lässt Erlaubtes durch (und stellt Beigaben ab); die Markierung endet mit dem nächsten Seitenaufruf
    vo_preview_gone_end();
    http_response_code(403);
    header('Cache-Control: no-store');
    if (isset($_POST['act']) || isset($_POST['ajax']) || isset($_GET['api']) || isset($_GET['a'])
        || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false || stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false) {
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['error' => VO_GONE_MSG], JSON_UNESCAPED_UNICODE));
    }
    render_notice_page(403, '⛔', 'Vorschau beendet', VO_GONE_MSG);
}

/**
 * Markierung sauber beenden. Neue Sitzungs-ID, damit Formulare aus der Vorschau (altes CSRF-Token) nicht mehr schreiben; die alte Sitzung
 * behält die Markierung und bleibt damit „nur ansehen“ (gleichzeitige Abfragen). Geht das gerade nicht (Sitzung zu), bleibt alles beim Nur-Lesen.
 */
function vo_preview_gone_end(): void {
    if (session_status() !== PHP_SESSION_ACTIVE || (PHP_SAPI !== 'cli' && headers_sent())) return;
    if (!@session_regenerate_id(false)) return;
    unset($_SESSION['auth']['preview']);
    if (!empty($_SESSION['auth']['remember']) && PHP_SAPI !== 'cli') {   // „Angemeldet bleiben“: Cookie wieder mit Ablaufdatum
        $p = session_get_cookie_params();
        setcookie(session_name(), session_id(), ['expires' => time() + AUTH_REMEMBER, 'path' => $p['path'], 'httponly' => true, 'samesite' => 'Lax', 'secure' => $p['secure']]);
    }
}
