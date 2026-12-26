<?php
/**
 * Schnittstelle für den GhostNode-Discord-Bot (node_discord ≥ 2.7): Dinge, die auf der Webseite bleiben, aber im
 * Discord-Dashboard des Bots gebraucht werden – Kalender (lesen + Discord-Event übernehmen), Countdowns und die
 * einmalige Übernahme der geplanten Nachrichten aus der alten Discord-Zentrale.
 *
 * Sicherheit (kein neues Geheimnis): Schlüssel = HMAC-SHA256(GN_BOT_SSO_SECRET bzw. botsso-Schlüssel, "botapi-v1") – ein
 * Anmelde-Ticket taugt so nie als API-Aufruf. Jede Anfrage: Signatur über den rohen JSON-Text (Kopfzeile X-GN-Sig, base64url),
 * Zeitstempel ±120 s, Einmal-Nummer (wird 10 min gemerkt). Rechte prüft die Webseite selbst: die Discord-ID muss mit einem
 * aktiven GhostID verknüpft sein, und dieses Konto braucht das passende Recht (calendar.edit, calendar.private, discord.manage).
 */
require_once __DIR__ . '/../core/accounts.php';
require_once __DIR__ . '/../core/security.php';
require_once __DIR__ . '/../core/format.php';
require_once __DIR__ . '/botsso.php';

const BOTAPI_WINDOW = 120;
const BOTAPI_MAX_BODY = 65536;

function botapi_key(?string $secret = null): string {
    return hash_hmac('sha256', 'botapi-v1', $secret ?? botsso_secret(), true);
}
function botapi_sign(string $body, ?string $secret = null): string {
    return botsso_b64(hash_hmac('sha256', $body, botapi_key($secret), true));
}

final class BotApiError extends RuntimeException {}

/**
 * Einmal-Nummern (Schutz gegen Wiederholung). 9.9 (Prüfung 2026-12-12): eigene Tabelle mit eindeutigem Schlüssel statt einer JSON-Liste
 * in den Einstellungen – gleichzeitige Anfragen können sich so nie gegenseitig überschreiben, und die Liste kann nicht „überlaufen“.
 * Additiv und idempotent (SQLite und MySQL); die alte Einstellung „botapi_nonces“ wird nicht mehr benutzt.
 */
function botapi_nonce_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (!in_array('botapi_nonce', db_tables($db), true)) $db->exec('CREATE TABLE IF NOT EXISTS botapi_nonce (n TEXT PRIMARY KEY, exp INTEGER NOT NULL DEFAULT 0)');
    $done = true;
}
function botapi_nonce_ok(string $n, int $now): bool {
    botapi_nonce_schema();
    $db = site_db();
    if (random_int(1, 50) === 1) $db->prepare('DELETE FROM botapi_nonce WHERE exp < ?')->execute([$now]);
    $st = $db->prepare('INSERT OR IGNORE INTO botapi_nonce (n, exp) VALUES (?, ?)'); $st->execute([$n, $now + 600]);
    if ($st->rowCount() > 0) return true;
    // schon da: abgelaufen? (nach 10 min darf dieselbe Zufallszahl theoretisch wieder vorkommen – praktisch nie)
    $old = $db->prepare('SELECT exp FROM botapi_nonce WHERE n = ?'); $old->execute([$n]);
    $exp = (int)$old->fetchColumn(); $old->closeCursor();
    if ($exp >= $now) return false;
    $up = $db->prepare('UPDATE botapi_nonce SET exp = ? WHERE n = ? AND exp < ?'); $up->execute([$now + 600, $n, $now]);
    return $up->rowCount() > 0;
}

/** Konto zur Discord-ID (nur aktive, nicht abgelaufene Konten) */
function botapi_user(string $discord_id): array {
    if (!preg_match('/^\d{15,22}$/', $discord_id)) throw new BotApiError('Ungültige Discord-ID.', 400);
    acc_schema();
    $st = site_db()->prepare("SELECT id FROM users WHERE discord_id = ? AND discord_id <> ''");
    $st->execute([$discord_id]);
    $id = (int)$st->fetchColumn();
    $u = $id ? user_load($id) : null;
    if (!$u || empty($u['active']) || user_expired($u)) throw new BotApiError('Keine aktive GhostID mit diesem Discord-Konto verknüpft.', 403);
    return $u;
}
function botapi_need(array $u, string ...$perms): void {
    foreach ($perms as $p) if (in_array($p, $u['permissions'], true)) return;
    throw new BotApiError('Dafür fehlt dir auf der GhostNode-Webseite das Recht „' . implode('“ oder „', array_map(fn($p) => PERMISSIONS[$p][0] ?? $p, $perms)) . '“.', 403);
}

/**
 * Anfrage prüfen und ausführen. Rückgabe [HTTP-Code, Antwort-Array].
 * $now nur für Tests.
 */
function botapi_handle(string $raw, string $sig, ?int $now = null): array {
    $now = $now ?? time();
    try {
        if (strlen(botsso_secret()) < 32) throw new BotApiError('Schnittstelle nicht eingerichtet (gemeinsamer Schlüssel fehlt).', 503);
        if ($raw === '' || strlen($raw) > BOTAPI_MAX_BODY) throw new BotApiError('Ungültige Anfrage.', 400);
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $sig) || !hash_equals(botapi_sign($raw), $sig)) throw new BotApiError('Signatur falsch.', 403);
        $in = json_decode($raw, true);
        if (!is_array($in)) throw new BotApiError('Ungültiges JSON.', 400);
        if (abs($now - (int)($in['ts'] ?? 0)) > BOTAPI_WINDOW) throw new BotApiError('Zeitstempel abgelaufen (Uhrzeit von Bot und Webseite prüfen).', 403);
        if (!preg_match('/^[0-9a-f]{32}$/', (string)($in['n'] ?? '')) || !botapi_nonce_ok((string)$in['n'], $now)) throw new BotApiError('Anfrage schon benutzt.', 403);
        $a = (string)($in['a'] ?? '');
        if (in_array($a, BOTAPI_SERVICE, true)) return [200, botapi_service($a, $in, $now)];   // 10.x: Bot-Dienste ohne Konto (öffentliche Daten, 18+-Tor)
        $u = botapi_user((string)($in['uid'] ?? ''));
        return [200, botapi_action($a, $in, $u, $now)];
    } catch (BotApiError $e) {
        return [$e->getCode() ?: 400, ['error' => $e->getMessage()]];
    } catch (InvalidArgumentException $e) {
        return [400, ['error' => $e->getMessage()]];
    } catch (DcsError $e) {   // 9.9 Discord × VRChat (inc/modules/dcsync.php): Rechte/Zustand als lesbarer Grund
        return [$e->getCode() ?: 409, ['error' => $e->getMessage()]];
    } catch (Throwable $e) {
        error_log('botapi: ' . $e->getMessage());
        return [500, ['error' => 'Interner Fehler.']];
    }
}

/**
 * 10.x „ein Bot“: Dienste für die Befehle und Auto-Posts des früheren Website-Bots, die jetzt der GhostNode-Bot ausführt.
 * Ohne verknüpftes Konto (wie früher jeder im Discord-Server), aber nur öffentliche Daten. Alles 18+ hängt am Not-Aus
 * der Webseite (discord_nsfw_off): ist er gesetzt, gibt es keine 18+-Bilder, keine 18+-Tags und niemand gilt als verifiziert.
 */
const BOTAPI_SERVICE = ['nsfw_state', 'verify18', 'svc_countdowns', 'svc_calendar', 'svc_online', 'img_random', 'img_tags', 'layouts.get', 'layouts.list',
    // 9.9 Discord ↔ Nexus (inc/modules/dcsync.php): Gruppen-Abgleich (Stand/Meldung/Aus), Supporter-Kennzeichen, „online in VRChat“ (nur mit Freigabe), Warnliste, /welt
    'dcsync.state', 'dcsync.report', 'dcsync.off', 'dc_members', 'dc_online', 'dc_warn', 'svc_world',
    // GhostBot auf GhostChat (Matrix) und Telegram: darf der Bot in diesem Raum / dieser Gruppe arbeiten? Nur ein echtes true erlaubt.
    'matrix.room_allowed', 'telegram.chat_allowed',
    // 🔞 *** GhostBot auf Telegram: Verified-18+-Prüfung der mit der Telegram-ID verknüpften GhostID (Verknüpfung: „Login mit Telegram“, work/tg-login)
    'telegram.verify18',
    // 🔞 *** GhostBot auf Telegram: 18+-Gruppen nur mit Einladung über die Webseite – Beitrittsanfrage prüfen, Mitglieder abgleichen (inc/modules/telegram18.php)
    'telegram.join18', 'telegram.members18',
    // 📜 Regel-Zentrale (inc/modules/regeln.php rz_for_bot): jugendfreie Regeln immer; 🔞 nur mit adult_ok === true und ohne Not-Aus
    'rules.get'];

function botapi_service(string $a, array $in, int $now): array {
    require_once __DIR__ . '/botlink.php';
    $on = botlink_nsfw_on();
    switch ($a) {
        case 'nsfw_state':
            return ['on' => $on];
        case 'verify18':   // welche dieser Discord-IDs gehören zu einem aktiven Konto mit Verified 18+ (und NSFW an)?
            $ids = array_slice(array_values(array_unique(array_filter(array_map('strval', (array)($in['ids'] ?? [])), fn($x) => preg_match('/^\d{15,22}$/', $x)))), 0, 100);
            if (!$on || !$ids) return ['verified' => []];
            acc_schema();
            $ok = [];
            foreach ($ids as $did) {
                $st = site_db()->prepare("SELECT id FROM users WHERE discord_id = ? AND discord_id <> ''"); $st->execute([$did]);
                $id = (int)$st->fetchColumn(); $u = $id ? user_load($id) : null;
                if ($u && !empty($u['active']) && !user_expired($u) && botsso_verified18($u)) $ok[] = $did;
            }
            return ['verified' => $ok];
        case 'svc_countdowns':
            require_once __DIR__ . '/countdown.php';
            [$up] = sorted_countdowns(load_countdowns()['events']);
            return ['items' => array_slice(array_map(fn($c) => ['title' => (string)$c['title'], 'icon' => (string)($c['icon'] ?? ''), 'ts' => (int)$c['ts']], $up), 0, 10)];
        case 'svc_calendar':   // nur öffentliche Termine (wie früher /termine)
            require_once __DIR__ . '/calendar.php';
            $from = new DateTimeImmutable('@' . $now);
            $items = array_values(array_filter(cal_items($from, $from->modify('+90 days'), false, ['events', 'countdowns']), fn($x) => $x['end']->getTimestamp() >= $now && empty($x['private'])));
            return ['items' => array_slice(array_map(fn($x) => ['title' => (string)$x['title'], 'start' => $x['start']->getTimestamp(), 'all_day' => !empty($x['all_day']), 'location' => (string)($x['location'] ?? ''), 'cancelled' => !empty($x['cancelled'])], $items), 0, max(1, min(10, (int)($in['count'] ?? 5))))];
        case 'svc_online':   // freigegebene VRChat-Freunde (VRC Nexus → Konto & Status → Discord „/online“)
            $nx = json_decode(setting('discord_nexus', ''), true);
            if (!$nx || empty($nx['uid'])) return ['notice' => 'VRC Nexus ist mit dem Bot nicht verbunden (Webseite: VRC Nexus → Konto & Status → Discord „/online“).'];
            require_once __DIR__ . '/vrchat.php';
            $sa = vrc_account((int)$nx['uid']);
            if ($sa && !vrc_session_ok($sa)) return ['notice' => 'Die VRChat-Sitzung ist abgelaufen – bitte auf der Webseite unter VRC Nexus neu bei VRChat anmelden.'];
            $fr = array_values(array_filter(vrc_friend_list((int)$nx['uid']), function ($f) use ($nx) {
                if (($nx['scope'] ?? 'list') === 'favorites') return !empty($f['favorite']);
                return in_array('discord', array_map('mb_strtolower', (array)$f['lists']), true);
            }));
            $where = function ($f) use ($nx) {
                if ($f['state'] === 'offline') return '⚫ offline';
                if ($f['state'] === 'active') return '🟡 online (nicht im Spiel)';
                $l = $f['loc']; $show = $nx['world'] ?? 'public';
                if (($l['kind'] ?? '') !== 'world' || $show === 'none') return '🟢 im Spiel';
                if ($show === 'public' && ($l['access'] ?? '') !== 'Public') return '🟢 im Spiel (' . ($l['access'] ?? 'privat') . ')';
                return '🟢 **' . (($l['world_name'] ?? '') ?: 'Welt') . '**' . (!empty($l['access']) ? ' · ' . $l['access'] : '');
            };
            $q = mb_strtolower(trim((string)($in['q'] ?? '')));
            if ($q !== '') return ['hits' => array_map(fn($f) => ['name' => (string)$f['name'], 'where' => $where($f), 'status' => (string)($f['status_desc'] ?? '')], array_slice(array_values(array_filter($fr, fn($f) => mb_strpos(mb_strtolower($f['name']), $q) !== false)), 0, 10))];
            $onl = array_values(array_filter($fr, fn($f) => $f['state'] === 'online'));
            return ['online' => array_map(fn($f) => ['name' => (string)$f['name'], 'where' => $where($f)], array_slice($onl, 0, 40)), 'active' => count(array_filter($fr, fn($f) => $f['state'] === 'active')),
                    'synced' => (int)((vrc_account((int)$nx['uid']) ?: [])['last_sync'] ?? 0)];
        case 'dcsync.state':
        case 'dcsync.report':
        case 'dcsync.off':
        case 'dc_members':
        case 'dc_online':
        case 'dc_warn':
        case 'svc_world':
            return botapi_dcsync_service($a, $in);
        case 'matrix.room_allowed':   // GhostBot (node_discord matrix.js): nie in 🔞-Räumen – gleiche Prüfung wie für Brücken (chat18_rooms), Fehler → nein
            require_once __DIR__ . '/matrix.php';
            $rid = is_string($in['room_id'] ?? null) ? $in['room_id'] : '';
            if ($rid === '' || !mx_bridge_allowed($rid)) return ['allowed' => false];
            // zusätzlich die Ausschluss-Liste des Servers (matrix-ausschluss.json, „jede Brücke/jeder Bot MUSS das prüfen“), wenn die Webseite auf
            // dem GhostChat-Server läuft (GhostChat-Admin eingerichtet): Liste nicht lesbar oder Einstellung vorhanden, aber ungültig → nein
            try {
                require_once __DIR__ . '/chatadmin.php';
                $mc = mxa_conf();
                if ($mc === null) { $cf = mxa_conf_file(); clearstatcache(true, $cf); if (@file_exists($cf) || is_link($cf)) return ['allowed' => false]; }
                else { $ex = mxa_excluded($mc); if ($ex === null || isset($ex[$rid])) return ['allowed' => false]; }
            } catch (Throwable $e) { error_log('botapi: Ausschluss-Prüfung fehlgeschlagen – ' . $e->getMessage()); return ['allowed' => false]; }
            return ['allowed' => true];
        case 'telegram.chat_allowed':   // GhostBot (telegram.js): Gruppen nur aus der Erlaubt-Liste der Webseite (Einstellung ghostbot_telegram_chats, IDs mit Komma) – leer → keine
            $cid = is_scalar($in['chat_id'] ?? null) ? (string)$in['chat_id'] : '';
            if (!preg_match('/^-?\d{1,20}$/D', $cid)) return ['allowed' => false];
            $list = array_filter(array_map('trim', explode(',', setting('ghostbot_telegram_chats', ''))), fn($x) => $x !== '');
            return ['allowed' => in_array($cid, $list, true)];
        case 'telegram.verify18':   // 🔞 *** GhostBot (adult.js, Telegram): ist die mit dieser Telegram-ID verknüpfte GhostID Verified 18+ (mit NSFW an)? Not-Aus/Fehler → nein
            // Verknüpfung Telegram ↔ GhostID kommt aus „Login mit Telegram“ (ghostid_by_telegram, Branch work/tg-login). Fehlt die Funktion → fail closed.
            $tid = is_scalar($in['tg_id'] ?? null) ? (string)$in['tg_id'] : '';
            try { require_once __DIR__ . '/tglogin.php'; } catch (Throwable $e) { /* unten: fail closed */ }
            if (!$on || !preg_match('/^[1-9]\d{0,15}$/D', $tid) || !function_exists('ghostid_by_telegram')) return ['verified' => false, 'linked' => false];
            try { $u = ghostid_by_telegram((int)$tid); } catch (Throwable $e) { error_log('botapi: telegram.verify18 – ' . $e->getMessage()); return ['verified' => false, 'linked' => false]; }
            if (!is_array($u) || empty($u['id'])) return ['verified' => false, 'linked' => false];
            $u = user_load((int)$u['id']);   // frisch laden: nur aktive, nicht abgelaufene Konten
            if (!$u || empty($u['active']) || user_expired($u)) return ['verified' => false, 'linked' => false];
            $ok = botsso_verified18($u);
            try { require_once __DIR__ . '/../core/logs.php'; log_record_nsfw('GhostBot Telegram: 18+-Prüfung', ['actor_id' => (int)$u['id'], 'actor' => (string)$u['username'], 'detail' => $ok ? 'ja' : 'nein', 'level' => 'info'], false); } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
            $out = ['verified' => $ok, 'linked' => true];
            if ($ok && preg_match('/^\d{15,22}$/', (string)($u['discord_id'] ?? ''))) $out['discord_id'] = (string)$u['discord_id'];   // Ampel/Safeword derselben Person auf Discord gelten auch auf Telegram
            return $out;
        case 'telegram.join18':   // 🔞 *** Beitrittsanfrage (chat_join_request): annehmen nur mit Freischaltung über die Webseite – Fehler → nein
            $tid = is_scalar($in['tg_id'] ?? null) ? (string)$in['tg_id'] : '';
            $cid = is_scalar($in['chat_id'] ?? null) ? (string)$in['chat_id'] : '';
            if (!$on) return ['approve' => false, 'reason' => 'panik'];
            if (!preg_match('/^[1-9]\d{0,15}$/D', $tid) || !preg_match('/^-?\d{1,20}$/D', $cid)) return ['approve' => false, 'reason' => 'ungueltig'];
            require_once __DIR__ . '/telegram18.php';
            if (t18_maintenance()) return ['approve' => false, 'reason' => 'wartung', 'text' => t18_reason_text('wartung')];   // Wartung: nichts annehmen (Not-Aus oben hat Vorrang)
            try { $r = t18_decide_join((int)$tid, $cid, is_string($in['chat_username'] ?? null) ? $in['chat_username'] : ''); }
            catch (Throwable $e) { error_log('botapi: telegram.join18 – ' . $e->getMessage()); return ['approve' => false, 'reason' => 'fehler']; }
            return ['approve' => $r['approve'] === true, 'reason' => (string)$r['reason'], 'text' => $r['approve'] === true ? '' : t18_reason_text((string)$r['reason'])];
        case 'telegram.members18':   // 🔞 *** Abgleich: wer darf in den 18+-Gruppen bleiben? Not-Aus → niemand. Fehler → HTTP 500 (Bot entfernt dann niemanden)
            $ids = is_array($in['ids'] ?? null) ? $in['ids'] : [];
            if (!$on) return ['keep' => [], 'panic' => true];
            require_once __DIR__ . '/telegram18.php';
            if (t18_maintenance()) throw new BotApiError('Wartung', 503);   // Wartung: Bot entfernt niemanden (Not-Aus oben hat Vorrang)
            return ['keep' => t18_member_keep($ids)['keep'], 'panic' => false];
        case 'rules.get':   // 📜 GhostBot: Regeln für den Regel-Kanal (bereich sfw | 18; 18 nur mit adult_ok === true des Kanals und ohne Not-Aus)
            require_once __DIR__ . '/regeln.php';
            return rz_for_bot($in);
        case 'layouts.get':   // Marktplatz „Discord-Layouts“: freigegebenes Layout für den Layout-Import des Bots (🔞 nur mit adult_ok des Servers)
            require_once __DIR__ . '/market2.php';
            return mkl_for_bot((string)($in['id'] ?? ''), ($in['adult_ok'] ?? false) === true);
        case 'layouts.list':
            require_once __DIR__ . '/market2.php';
            return ['ok' => true, 'items' => mkl_list_for_bot(($in['adult_ok'] ?? false) === true, ($in['sort'] ?? 'new') === 'top' ? 'top' : 'new', (int)($in['limit'] ?? 50))];
        case 'img_random':
        case 'img_tags':
            require_once __DIR__ . '/nsfw.php';
            $prov = (string)($in['provider'] ?? '');
            if (!isset(NSFW_PROVIDERS[$prov])) throw new BotApiError('Unbekannte Quelle.', 400);
            if ($a === 'img_tags') {
                if (!empty($in['nsfw']) && !$on) return ['tags' => []];
                try { return ['tags' => array_slice(nsfw_autocomplete($prov, mb_substr((string)($in['term'] ?? ''), 0, 60)), 0, 25)]; } catch (Throwable $e) { return ['tags' => []]; }
            }
            $rating = in_array($in['rating'] ?? '', ['safe', 'nsfw', 'questionable', 'explicit', 'all'], true) ? $in['rating'] : 'safe';
            if ($prov === 'e926') $rating = 'safe';
            if ($rating !== 'safe' && !$on) throw new BotApiError('🔞 18+ ist auf der GhostNode-Webseite abgeschaltet (Not-Aus).', 403);
            if ($rating === 'safe' && !NSFW_PROVIDERS[$prov][5]) throw new BotApiError('Diese Quelle hat keine jugendfreien Bilder.', 400);
            if ($rating !== 'safe' && !NSFW_PROVIDERS[$prov][4]) $rating = 'safe';
            $exclude = array_slice(array_map('strval', (array)($in['exclude'] ?? [])), 0, 300);
            $p = nsfw_random($prov, mb_substr(trim((string)($in['q'] ?? '')), 0, 200), $rating, $exclude);
            if (!$p) return ['payload' => null];
            $more = (string)($in['more'] ?? '');
            $more = preg_match('/^m\|\w{2,12}\|[snqea]\|/', $more) ? mb_substr($more, 0, 100) : '';
            return ['key' => (string)$p['key'], 'payload' => nsfw_discord_payload($p, mb_substr((string)($in['note'] ?? ''), 0, 300), $more !== '', $more)];
    }
    throw new BotApiError('Unbekannte Aktion.', 400);
}

function botapi_action(string $a, array $in, array $u, int $now): array {
    $perms = $u['permissions'];
    switch ($a) {
        case 'nsfw_check':   // darf dieses Konto 18+ im Bot-Dashboard einstellen? (Verified 18+ UND NSFW-Recht, Not-Aus nicht gesetzt)
            require_once __DIR__ . '/botlink.php';
            return ['ok' => botlink_nsfw_on() && botsso_nsfw18($u)];

        case 'dcsync.get':    // 9.9 Discord × VRChat: Stand + Gruppenrollen (Rollen nur mit Recht vrcgroup.moderate)
        case 'dcsync.save':
        case 'dcsync.dry':
            require_once __DIR__ . '/dcsync.php';
            $g = (string)($in['guild'] ?? '');
            if (!preg_match(DCS_SNOW_RX, $g)) throw new BotApiError('Ungültiger Discord-Server.', 400);
            if ($a === 'dcsync.get') return dcs_info($u, $g);
            if ($a === 'dcsync.save') return dcs_save($u, $g, ['conf' => is_array($in['conf'] ?? null) ? $in['conf'] : null, 'enabled' => is_bool($in['enabled'] ?? null) ? $in['enabled'] : null, 'refresh_roles' => !empty($in['refresh_roles'])]);
            return dcs_dry($u, $g, is_array($in['held'] ?? null) ? $in['held'] : []);

        case 'me':
            return ['user' => user_label($u), 'perms' => array_values(array_intersect(['discord.manage', 'calendar.edit', 'calendar.private'], $perms))];

        case 'calendar':   // Termine der Webseite (eigene, keine abonnierten), private nur mit „calendar.private“
            botapi_need($u, 'calendar.edit', 'calendar.private');
            require_once __DIR__ . '/calendar.php';
            $days = max(1, min(366, (int)($in['days'] ?? 120)));
            $from = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone(date_default_timezone_get()))->setTime(0, 0);
            $items = array_values(array_filter(cal_items($from, $from->modify('+' . $days . ' days'), in_array('calendar.private', $perms, true), ['events', 'countdowns']),
                fn($it) => empty($it['source'])));
            return ['edit' => in_array('calendar.edit', $perms, true), 'items' => array_slice(array_map(fn($it) => [
                'key' => (string)$it['key'], 'title' => (string)$it['title'], 'start' => $it['start']->getTimestamp(), 'end' => $it['end']->getTimestamp(), 'all_day' => !empty($it['all_day']),
                'location' => (string)($it['location'] ?? ''), 'desc' => mb_substr(format_plain($it['description'] ?? ''), 0, 1000), 'type' => (string)$it['type']], $items), 0, 60)];

        case 'calendar_add':   // Discord-Event in den Kalender übernehmen (einmal je Event)
            botapi_need($u, 'calendar.edit');
            require_once __DIR__ . '/calendar.php';
            $e = is_array($in['event'] ?? null) ? $in['event'] : [];
            $eid = (string)($e['id'] ?? '');
            if (!preg_match('/^\d{15,22}$/', $eid)) throw new BotApiError('Ungültiges Event.', 400);
            $start = (int)($e['start'] ?? 0); $end = (int)($e['end'] ?? 0) ?: $start + 3600;
            if ($start <= 0) throw new BotApiError('Beginn fehlt.', 400);
            if ($end <= $start) $end = $start + 3600;
            $mark = '(Discord-Event ' . $eid . ')';
            $st = cal_db()->prepare('SELECT id FROM events WHERE description LIKE ?');
            $st->execute(['%' . $mark . '%']);
            if ($st->fetchColumn()) return ['ok' => true, 'dup' => true];
            $id = cal_insert(cal_event_from_post(['title' => '💬 ' . mb_substr(trim((string)($e['name'] ?? '')) ?: 'Discord-Event', 0, 100),
                'start_date' => date('Y-m-d', $start), 'start_time' => date('H:i', $start), 'end_date' => date('Y-m-d', $end), 'end_time' => date('H:i', $end),
                'location' => mb_substr((string)($e['location'] ?? 'Discord'), 0, 100) ?: 'Discord',
                'description' => trim(mb_substr((string)($e['description'] ?? ''), 0, 1000) . "\n\nAus Discord übernommen " . $mark . '.'), 'private' => 0]));
            audit('Discord-Event in den Kalender übernommen', mb_substr((string)($e['name'] ?? ''), 0, 100) . ' (Bot-Dashboard)', 'info', $u);
            return ['ok' => true, 'id' => $id];

        case 'countdowns':
            botapi_need($u, 'discord.manage');
            require_once __DIR__ . '/countdown.php';
            [$up] = sorted_countdowns(load_countdowns()['events']);
            return ['items' => array_slice(array_map(fn($c) => ['title' => (string)$c['title'], 'icon' => (string)($c['icon'] ?? ''), 'ts' => (int)$c['ts'], 'days' => (int)ceil(($c['ts'] - $now) / 86400)], $up), 0, 30)];

        case 'scheduled_list':   // geplante Nachrichten der alten Discord-Zentrale (der Bot nimmt nur Kanäle seines Servers)
            botapi_need($u, 'discord.manage');
            require_once __DIR__ . '/discord.php';
            return ['items' => array_map(fn($s) => ['id' => (string)$s['id'], 'channel' => (string)$s['channel'], 'channel_name' => (string)($s['channel_name'] ?? ''), 'payload' => $s['payload'],
                'at' => (int)$s['at'], 'repeat' => (string)($s['repeat'] ?? 'none'), 'paused' => !empty($s['paused']), 'created_by' => (string)($s['created_by'] ?? ''),
                'last_sent' => (int)($s['last_sent'] ?? 0), 'last_error' => (string)($s['last_error'] ?? '')], discord_scheduled())];

        case 'scheduled_ack':   // übernommene Nachrichten hier nicht mehr senden – sie bleiben als Sicherung in „discord_scheduled_moved“
            botapi_need($u, 'discord.manage');
            require_once __DIR__ . '/discord.php';
            $ids = array_values(array_filter(array_map('strval', (array)($in['ids'] ?? [])), fn($x) => preg_match('/^[\w-]{1,40}$/', $x)));
            $guild = preg_match('/^\d{15,22}$/', (string)($in['guild'] ?? '')) ? (string)$in['guild'] : '';
            $keep = []; $moved = json_decode(setting('discord_scheduled_moved', '[]'), true);
            if (!is_array($moved)) $moved = [];
            $n = 0;
            foreach (discord_scheduled() as $s) {
                if (in_array((string)$s['id'], $ids, true)) { $moved[] = $s + ['moved_at' => $now, 'moved_to' => $guild, 'moved_by' => (int)$u['id']]; $n++; }
                else $keep[] = $s;
            }
            if ($n) {
                discord_scheduled_save($keep);
                set_setting('discord_scheduled_moved', json_encode(array_slice($moved, -500), JSON_UNESCAPED_UNICODE));
                audit('Geplante Discord-Nachrichten ins Bot-Dashboard übernommen', $n . ' → Server ' . $guild, 'info', $u);
            }
            return ['ok' => true, 'moved' => $n];
    }
    throw new BotApiError('Unbekannte Aktion.', 400);
}

/**
 * 9.9 Dienste ohne Konto für Discord ↔ Nexus (inc/modules/dcsync.php). Nur Daten verknüpfter Konten, die nicht abgeschaltet haben;
 * „online“ nur mit Freigabe; Warnliste nur sichtbare Einträge ohne Melder/Beweise; Not-Aus/Wartung stoppen den Gruppen-Abgleich.
 */
function botapi_dcsync_service(string $a, array $in): array {
    require_once __DIR__ . '/dcsync.php';
    $g = (string)($in['guild'] ?? '');
    $needGuild = $a !== 'svc_world';
    if ($needGuild && !preg_match(DCS_SNOW_RX, $g)) throw new BotApiError('Ungültiger Discord-Server.', 400);
    switch ($a) {
        case 'dcsync.state':  return dcs_state($g, ($in['dry'] ?? false) !== true, (array)($in['ids'] ?? []));
        case 'dcsync.report': return dcs_report($g, is_array($in['held'] ?? null) ? $in['held'] : []);
        case 'dcsync.off':    return dcs_off($g, (string)($in['by'] ?? ''));
        case 'dc_members':    return dcs_members_flags($g, (array)($in['ids'] ?? []));
        case 'dc_online':     return ['online' => dcs_online((array)($in['ids'] ?? []))];
        case 'dc_warn':       return ['hits' => dcs_warn_check($g, (array)($in['ids'] ?? []))];
        case 'svc_world':     return dcs_world((string)($in['q'] ?? ''), preg_match(DCS_SNOW_RX, $g) ? $g : '');
    }
    throw new BotApiError('Unbekannte Aktion.', 400);
}

/** Einstieg für botapi.php */
function botapi_endpoint(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Nur POST.']); return; }
    $raw = (string)file_get_contents('php://input', false, null, 0, BOTAPI_MAX_BODY + 1);
    [$code, $out] = botapi_handle($raw, (string)($_SERVER['HTTP_X_GN_SIG'] ?? ''));
    http_response_code($code);
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
