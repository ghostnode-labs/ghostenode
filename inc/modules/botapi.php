<?php
/**
 * Schnittstelle für den GhostNode-Discord-Bot (node_discord ≥ 2.7): Dinge, die auf der Webseite bleiben, aber im
 * Discord-Dashboard des Bots gebraucht werden – Kalender (lesen + Discord-Event übernehmen), Countdowns und die
 * einmalige Übernahme der geplanten Nachrichten aus der alten Discord-Zentrale.
 *
 * Sicherheit (kein neues Geheimnis): Schlüssel = HMAC-SHA256(GN_BOT_SSO_SECRET bzw. botsso-Schlüssel, "botapi-v1") – ein
 * Anmelde-Ticket taugt so nie als API-Aufruf. Jede Anfrage: Signatur über den rohen JSON-Text (Kopfzeile X-GN-Sig, base64url),
 * Zeitstempel ±120 s, Einmal-Nummer (wird 10 min gemerkt). Rechte prüft die Webseite selbst: die Discord-ID muss mit einem
 * aktiven GhostNode-Konto verknüpft sein, und dieses Konto braucht das passende Recht (calendar.edit, calendar.private, discord.manage).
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

/** Einmal-Nummern (Schutz gegen Wiederholung) – klein gehalten in den Einstellungen */
function botapi_nonce_ok(string $n, int $now): bool {
    $l = json_decode(setting('botapi_nonces', '{}'), true);
    if (!is_array($l)) $l = [];
    foreach ($l as $k => $exp) if ((int)$exp < $now) unset($l[$k]);
    if (isset($l[$n])) return false;
    $l[$n] = $now + 600;
    if (count($l) > 2000) $l = array_slice($l, -2000, null, true);
    set_setting('botapi_nonces', json_encode($l));
    return true;
}

/** Konto zur Discord-ID (nur aktive, nicht abgelaufene Konten) */
function botapi_user(string $discord_id): array {
    if (!preg_match('/^\d{15,22}$/', $discord_id)) throw new BotApiError('Ungültige Discord-ID.', 400);
    acc_schema();
    $st = site_db()->prepare("SELECT id FROM users WHERE discord_id = ? AND discord_id <> ''");
    $st->execute([$discord_id]);
    $id = (int)$st->fetchColumn();
    $u = $id ? user_load($id) : null;
    if (!$u || empty($u['active']) || user_expired($u)) throw new BotApiError('Kein aktives GhostNode-Konto mit diesem Discord-Konto verknüpft.', 403);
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
        $u = botapi_user((string)($in['uid'] ?? ''));
        return [200, botapi_action((string)($in['a'] ?? ''), $in, $u, $now)];
    } catch (BotApiError $e) {
        return [$e->getCode() ?: 400, ['error' => $e->getMessage()]];
    } catch (InvalidArgumentException $e) {
        return [400, ['error' => $e->getMessage()]];
    } catch (Throwable $e) {
        error_log('botapi: ' . $e->getMessage());
        return [500, ['error' => 'Interner Fehler.']];
    }
}

function botapi_action(string $a, array $in, array $u, int $now): array {
    $perms = $u['permissions'];
    switch ($a) {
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
