<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostNode-Gruppenkonto (Besitzerin, 2026-12-09): ein ZWEITES VRChat-Konto, das in VRChat nur eine Admin-/Moderations-Rolle in der
 * eigenen Gruppe „GhostNode Labs“ hat. Die Gruppe selbst gehört weiter dem Hauptkonto der Besitzerin – das Gruppenkonto darf nie
 * Besitzer der Gruppe und nie das eigene (verknüpfte) Hauptkonto sein; beides wird bei Anmeldung und beim Speichern geprüft.
 * Eigene Umsetzung für GhostNode.
 *
 * Studierte Quelle (nur gelesen, kein Code übernommen): die Community-Beschreibung der VRChat-API, github.com/vrchatapi/specification
 * (openapi/components/paths/groups.yaml, calendar.yaml, authentication.yaml; Stand Commit 1e99654, Dezember 2026). Genutzt:
 *   GET  /auth/user (Basic-Anmeldung, danach Cookie)            POST /auth/twofactorauth/{totp|otp|emailotp}/verify      PUT /logout
 *   GET  /groups/{groupId}                (ownerId, myMember.permissions)
 *   GET  /groups/{groupId}/requests       Beitrittsanfragen (Liste von GroupMember)
 *   PUT  /groups/{groupId}/requests/{userId}   {"action":"accept"|"reject"}
 *   GET  /groups/{groupId}/members        DELETE /groups/{groupId}/members/{userId} (Kick)
 *   GET  /groups/{groupId}/bans           POST /groups/{groupId}/bans {"userId"}   DELETE /groups/{groupId}/bans/{userId}
 *   GET  /groups/{groupId}/auditLogs      ({results, hasNext, totalCount})
 *   GET  /users/{userId}                  (tags → Vertrauensstufe, date_joined → Kontoalter)
 *   POST /calendar/{groupId}/event        PUT /calendar/{groupId}/{calendarId}/event   DELETE /calendar/{groupId}/{calendarId}
 *   POST /groups/{groupId}/posts          {title, text, visibility, sendNotification}
 * Unklar und darum NICHT genutzt: Rückgabeform von POST /groups/{id}/posts außerhalb von „id“, Serien-Termine (recurrence),
 * Bilder (imageId) und das ältere /groups/{id}/announcement.
 *
 * Regeln:
 *  - Das VRChat-Passwort wird NIE gespeichert (nicht in DB, Datei, Sitzung, Protokoll). Es geht genau einmal an VRChat; gespeichert wird
 *    nur das Sitzungs-Cookie, verschlüsselt (AES-256-GCM, eigener Schlüssel „vrcgruppe“ in data/keys, wie inc/modules/vrchat.php).
 *  - An-/Abmelden, Kriterien, Schalter und Event-Freigaben: NUR die Besitzerin (auth_account) mit frischer Bestätigung Passwort + 2FA
 *    (sv_stepup, 5 Minuten) – nie über die Admin-App, nie über API/Bot, nie während „Ansicht als Rolle“. Admins sehen den Stand.
 *  - Moderation über das Gruppenkonto: Besitzerin oder Recht vrcgroup.moderate; Bannen/Entbannen nur Besitzerin oder vrcgroup.ban.
 *    Jede Aktion bestätigt und im Audit-Log mit der handelnden Person.
 *  - Alles pausiert bei Not-Aus (Panik), Wartungsmodus, abgelaufener Sitzung, VRChat-Bremse (429) und ohne Gruppe/Konto.
 *  - Sparsam: Budget je Stunde, Mindestabstand je Funktion, Rückzug mit wachsender Wartezeit bei 429.
 *  - 18+: die Gruppe gilt als jugendfrei. „Verified 18+“ wird NUR geprüft, wenn die Besitzerin die Gruppe ausdrücklich als 18+-Gruppe
 *    einstellt – dann ist es für automatisches Annehmen Pflicht. Ankündigungen und Events sind nie 18+.
 *  - Nie automatisch ablehnen: automatisch angenommen werden nur eindeutige Treffer, alles andere bleibt zur Entscheidung liegen.
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/../core/logs.php';
require_once __DIR__ . '/vrchat.php';

const VG_PERM_MOD = 'vrcgroup.moderate';
const VG_PERM_BAN = 'vrcgroup.ban';
const VG_GROUP_RX = '/^grp_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
const VG_USER_RX = '/^(usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9A-Za-z]{10})$/';
/** Funktion => [Symbol, Name, Mindestabstand in Sekunden] */
const VG_FEATURES = [
    'requests' => ['📥', 'Beitrittsanfragen prüfen', 600],
    'events'   => ['📅', 'Events in den Gruppenkalender', 900],
    'posts'    => ['📣', 'Ankündigungen als Gruppen-Beitrag', 1800],
];
/** Vertrauensstufen (VRChat-Tags) aufsteigend: Kennung => [Tag, Anzeigename] */
const VG_TRUST = [
    ''        => ['', 'egal'],
    'basic'   => ['system_trust_basic', 'New User'],
    'known'   => ['system_trust_known', 'User'],
    'trusted' => ['system_trust_trusted', 'Known User'],
    'veteran' => ['system_trust_veteran', 'Trusted User'],
];
/** Ankündigungs-Quellen: Kennung => Name */
const VG_POST_SOURCES = ['rel_vrc' => 'Neue VRC-Nexus-Version', 'rel_bot' => 'Neue Version des Discord-Bots', 'news' => 'Neuigkeiten & Versionshinweise der Webseite (Archiv)'];
const VG_POST_MAX_DAY = 3;            // höchstens 3 Beiträge je 24 Stunden (fest, einstellbar nur nach unten)
const VG_BUDGET_DEFAULT = 30;         // API-Aufrufe je Stunde
const VG_BUDGET_MAX = 60;
const VG_RUN_WRITES = 5;              // höchstens 5 schreibende Aufrufe (annehmen, Event, Beitrag) je Lauf
/** Club-Thema → VRChat-Kategorie (CalendarEventCategory) */
const VG_TOPIC_CAT = ['musik' => 'music', 'tanz' => 'dance', 'kunst' => 'arts', 'rp' => 'roleplaying', 'games' => 'gaming', 'lernen' => 'education', 'chill' => 'hangout', 'events' => 'hangout', 'furry' => 'hangout'];
/** Rechte in der VRChat-Gruppe, die das Gruppenkonto je Funktion braucht (Anzeige; „*“ = alle) */
const VG_NEEDED_PERMS = ['requests' => 'group-invites-manage', 'kick' => 'group-members-remove', 'ban' => 'group-bans-manage', 'events' => 'group-calendar-manage',
                         'posts' => 'group-announcement-manage', 'audit' => 'group-audit-view'];

/** Fehler des Gruppenkontos; getCode() = HTTP-Status der VRChat-Antwort (0 = keine Antwort/eigene Prüfung) */
class VgError extends RuntimeException {}
final class VgBackoff extends VgError {}
final class VgExpired extends VgError {}

function vg_now(): int { return (int)($GLOBALS['__vg_now'] ?? time()); }

// ---------------------------------------------------------------- Tabellen (eigene, additiv, idempotent – SQLite und MySQL)

function vg_db(): PDO { vg_schema(); return site_db(); }

function vg_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    $have = db_tables($db);
    if (setting('vrcgruppe_schema', '0') === '3' && in_array('vrcg_budget', $have, true)) { $done = true; return; }
    $db->exec("CREATE TABLE IF NOT EXISTS vrcg_account (id INTEGER PRIMARY KEY, vrc_id TEXT NOT NULL DEFAULT '', display_name TEXT NOT NULL DEFAULT '',
        cookies TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'ok', connected_at INTEGER NOT NULL DEFAULT 0, connected_by INTEGER NOT NULL DEFAULT 0,
        group_json TEXT NOT NULL DEFAULT '{}', checked_at INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS vrcg_kv (k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT '')");
    $db->exec("CREATE TABLE IF NOT EXISTS vrcg_requests (group_id TEXT NOT NULL, vrc_user TEXT NOT NULL, display_name TEXT NOT NULL DEFAULT '', requested_at INTEGER NOT NULL DEFAULT 0,
        seen_at INTEGER NOT NULL DEFAULT 0, verdict TEXT NOT NULL DEFAULT 'manual', reasons TEXT NOT NULL DEFAULT '[]', state TEXT NOT NULL DEFAULT 'pending',
        decided_by TEXT NOT NULL DEFAULT '', decided_at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (group_id, vrc_user))");
    $db->exec("CREATE TABLE IF NOT EXISTS vrcg_events (src TEXT NOT NULL, src_id INTEGER NOT NULL, optin INTEGER NOT NULL DEFAULT 0, optin_by INTEGER NOT NULL DEFAULT 0,
        group_id TEXT NOT NULL DEFAULT '', vrc_event_id TEXT NOT NULL DEFAULT '', hash TEXT NOT NULL DEFAULT '', state TEXT NOT NULL DEFAULT 'new',
        synced_at INTEGER NOT NULL DEFAULT 0, error TEXT NOT NULL DEFAULT '', PRIMARY KEY (src, src_id))");
    $db->exec("CREATE TABLE IF NOT EXISTS vrcg_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, src TEXT NOT NULL, ref TEXT NOT NULL, title TEXT NOT NULL DEFAULT '',
        body TEXT NOT NULL DEFAULT '', state TEXT NOT NULL DEFAULT 'queued', vrc_post_id TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0,
        sent_at INTEGER NOT NULL DEFAULT 0, error TEXT NOT NULL DEFAULT '', UNIQUE (src, ref))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_vrcg_posts_state ON vrcg_posts (state, sent_at)');
    // Stufe 2 (Prüfung 2026-12-09): Budget-Zähler atomar je Stunde, Bewertungs-Zeitpunkt, freigegebener Event-Text, Sendeversuche – nur hinzufügen
    $db->exec('CREATE TABLE IF NOT EXISTS vrcg_budget (hour INTEGER PRIMARY KEY, used INTEGER NOT NULL DEFAULT 0, manual INTEGER NOT NULL DEFAULT 0)');
    $add = ['vrcg_requests' => ['eval_at' => 'INTEGER NOT NULL DEFAULT 0'], 'vrcg_events' => ['approved' => "TEXT NOT NULL DEFAULT ''", 'approved_hash' => "TEXT NOT NULL DEFAULT ''", 'del_tries' => 'INTEGER NOT NULL DEFAULT 0', 'del_next' => 'INTEGER NOT NULL DEFAULT 0'],
            'vrcg_posts' => ['attempts' => 'INTEGER NOT NULL DEFAULT 0']];
    foreach ($add as $tb => $cols) { $have = db_columns($db, $tb); foreach ($cols as $c => $def) if (!in_array($c, $have, true)) $db->exec("ALTER TABLE $tb ADD COLUMN $c $def"); }
    set_setting('vrcgruppe_schema', '3');   // Stufe 3: Wiederholung beim Löschen (del_tries, del_next)
    $done = true;
}

/** Zustand (Budget, Rückzug, letzte Läufe) – eigene Tabelle ohne Zwischenspeicher, weil Cron und Zentrale gleichzeitig schreiben können */
function vg_kv(string $k, string $def = ''): string {
    $st = vg_db()->prepare('SELECT v FROM vrcg_kv WHERE k = ?'); $st->execute([$k]);
    $v = $st->fetchColumn(); $st->closeCursor();
    return $v === false ? $def : (string)$v;
}
function vg_kv_set(string $k, string $v): void {
    vg_db()->prepare('INSERT INTO vrcg_kv (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v')->execute([$k, $v]);
}
/** Zustand je Feld eine eigene Zeile („st:<feld>“) – gleichzeitige Schreiber (Cron, Zentrale) überschreiben sich nie gegenseitig ganze Blöcke */
function vg_state(): array {
    $out = [];
    foreach (vg_db()->query("SELECT k, v FROM vrcg_kv WHERE k LIKE 'st:%'")->fetchAll(PDO::FETCH_ASSOC) as $r) $out[substr((string)$r['k'], 3)] = json_decode((string)$r['v'], true);
    return $out;
}
function vg_state_set(array $patch): void {
    foreach ($patch as $k => $v) vg_kv_set('st:' . $k, json_encode($v, JSON_UNESCAPED_UNICODE));
}

// ---------------------------------------------------------------- Einstellungen

function vg_conf_default(): array {
    return ['enabled' => false, 'group_id' => '', 'adult_group' => false,
            'features' => ['requests' => false, 'auto_accept' => false, 'events' => false, 'posts' => false,
                           'dcsync' => false, 'dcsync_write' => false],                   // 9.9 Discord × VRChat (inc/modules/dcsync.php)
            'dc_guilds' => [],   // 9.9: erlaubte Discord-Server für Gruppen-Abgleich, Supporter-Rolle, Warnlisten-Hinweis (leer = nur der Server der Webseite)
            'every' => ['requests' => 15, 'events' => 30, 'posts' => 60],                // Minuten
            'criteria' => ['min_trust' => '', 'min_age_days' => 0],
            'events' => ['access' => 'group'],
            'posts' => ['sources' => [], 'max_day' => 1],
            'budget' => VG_BUDGET_DEFAULT, 'notify_push' => true];
}
function vg_conf(): array {
    $c = json_decode(setting('vrcgruppe_conf', ''), true);
    return array_replace_recursive(vg_conf_default(), is_array($c) ? $c : []);
}

// ---------------------------------------------------------------- Wer darf was

/** Besitzerin der Webseite? (erstes Admin-Konto, wie page_is_site_owner) */
function vg_is_owner(?array $u): bool {
    if (!$u || empty($u['id'])) return false;
    try { $o = auth_account(); } catch (Throwable $e) { return false; }
    return ($o !== null && (int)$o['id'] === (int)$u['id']) || (function_exists('roles_root_session') && roles_root_session($u));   // 👑 Hauptregel 2026-12-19: RootAdmin in eigener 2FA-Sitzung zählt wie die Besitzerin
}
function vg_stepup_ok(?array $u): bool { return $u !== null && function_exists('sv_stepup_ok') && sv_stepup_ok($u); }
/** Nie über die Admin-App/API/Bot (adminapi.php setzt __log_admin_ctx), nie in „Ansicht als Rolle“ */
function vg_web_only(?array $u): void {
    if (!empty($GLOBALS['__log_admin_ctx']) || !empty($GLOBALS['__vg_via_api'])) throw new VgError('Das Gruppenkonto lässt sich nur in der Zentrale bedienen – nie über Admin-App, API oder Bot.');
    if (!$u || !empty($u['preview'])) throw new VgError('Nicht während „Ansicht als Rolle“.');
}
/** Besitzerin + frische Bestätigung (Passwort + 2FA) – für An-/Abmelden, Kriterien, Schalter, Event-Freigaben */
function vg_need_owner(?array $u, string $what): void {
    vg_web_only($u);
    if (!vg_is_owner($u)) {
        log_record('nexus', 'VRChat-Gruppenkonto: verweigert', ['actor' => (string)($u['username'] ?? ''), 'actor_id' => (int)($u['id'] ?? 0), 'target' => $what, 'detail' => 'nur die Besitzerin', 'result' => 'abgelehnt', 'level' => 'warn']);
        throw new VgError('Nur die Besitzerin darf ' . $what . '.');
    }
    if (!vg_stepup_ok($u)) throw new VgError(twofa_admin_reason($u));
    vg_account_verify();
}
function vg_can_moderate(?array $u): bool { return $u !== null && empty($u['preview']) && (vg_is_owner($u) || in_array(VG_PERM_MOD, (array)($u['permissions'] ?? []), true)); }
function vg_can_ban(?array $u): bool { return $u !== null && empty($u['preview']) && (vg_is_owner($u) || in_array(VG_PERM_BAN, (array)($u['permissions'] ?? []), true)); }

// ---------------------------------------------------------------- Pause

function vg_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }
function vg_maintenance(): bool { return setting('maintenance', '0') === '1' && (!function_exists('maintenance_window_active') || maintenance_window_active()); }

/** Grund, warum gerade nichts läuft – null = alles bereit. Gilt für Cron UND Moderation. */
function vg_pause_reason(): ?string {
    if (vg_panic()) return 'Not-Aus (Panik) ist an – das Gruppenkonto pausiert.';
    if (vg_maintenance()) return 'Wartungsmodus – das Gruppenkonto pausiert.';
    if (empty(vg_conf()['enabled'])) return 'Ausgeschaltet.';
    return vg_hard_pause();
}
/** Gründe, bei denen auch das Aufräumen (Events löschen) nicht geht: kein Konto, Sitzung weg, keine Gruppe, VRChat bremst */
function vg_hard_pause(): ?string {
    $c = vg_conf();
    $a = vg_account();
    if (!$a) return 'Kein Gruppenkonto angemeldet.';
    if ($a['status'] === 'expired') return 'Die VRChat-Sitzung ist abgelaufen – die Besitzerin muss sich neu anmelden.';
    if (!preg_match(VG_GROUP_RX, (string)$c['group_id'])) return 'Keine VRChat-Gruppe eingestellt.';
    $s = vg_state();
    if ((int)($s['backoff_until'] ?? 0) > vg_now()) return 'VRChat bremst (zu viele Anfragen) – Pause bis ' . date('H:i', (int)$s['backoff_until']) . ' Uhr.';
    return null;
}

// ---------------------------------------------------------------- Konto (Cookie verschlüsselt)

/** Nur echte Verschlüsselung (AES-256-GCM) – ohne OpenSSL wird nichts gespeichert; „plain:“ (Ausweichform von crypto.php) wird nie gelesen */
function vg_encrypt(array $d): string {
    if (!function_exists('openssl_encrypt') || !empty($GLOBALS['__vg_no_openssl'])) throw new VgError('Auf dem Server fehlt OpenSSL – das Sitzungs-Cookie kann nicht verschlüsselt werden, darum wird nichts gespeichert.');
    $c = crypto_encrypt('vrcgruppe', $d);
    if (strpos($c, 'gcm:') !== 0) throw new VgError('Verschlüsselung nicht verfügbar – nichts gespeichert.');
    return $c;
}
function vg_decrypt(string $s): array {
    if ($s === '' || strpos($s, 'gcm:') !== 0) return [];
    $d = crypto_decrypt('vrcgruppe', $s);
    return is_array($d) ? $d : [];
}

function vg_account(): ?array {
    $r = vg_db()->query('SELECT * FROM vrcg_account WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    if (!$r || (string)$r['vrc_id'] === '') return null;
    $r['jar'] = vg_decrypt((string)$r['cookies']);
    $r['group'] = json_decode((string)$r['group_json'], true) ?: [];
    if ($r['status'] === 'ok' && !$r['jar']) {   // Cookie fehlt/unlesbar (Klartext, falscher Schlüssel) → wie abgelaufen behandeln, aber
        $r['status'] = 'expired'; $r['unreadable'] = true;   // nur lesen: gespeichert/gemeldet wird erst von vg_account_verify (Cron, Besitzerin, API)
    }
    unset($r['cookies']);
    return $r;
}
/** Unlesbares Cookie wirklich als abgelaufen speichern und einmal melden – nur aus Cron, Aktionen der Besitzerin und API-Aufrufen, nie beim Ansehen */
function vg_account_verify(): void {
    $a = vg_account();
    if ($a && !empty($a['unreadable'])) vg_expire('Gespeichertes Sitzungs-Cookie nicht lesbar.');
}
function vg_account_jar_save(array $jar): void {
    vg_db()->prepare('UPDATE vrcg_account SET cookies = ? WHERE id = 1')->execute([$jar ? vg_encrypt($jar) : '']);
}

// ---------------------------------------------------------------- HTTP (Budget, Rückzug, Sitzung)

/** Rohe Anfrage. Tests setzen $GLOBALS['__vg_transport'] (nie echte Konten). */
function vg_http(array &$cookies, string $method, string $path, array $query = [], $body = null, array $headers = []): array {
    $t = $GLOBALS['__vg_transport'] ?? null;
    if (is_callable($t)) return $t($cookies, $method, $path, $query, $body, $headers);
    return vrc_http($cookies, $method, $path, $query, $body, $headers);
}

/**
 * Budget je Stunde. Ein Drittel (mind. 5) bleibt der Moderation von Hand vorbehalten: automatische Aufrufe dürfen nur „auto“ verbrauchen.
 * Aufrufe von Hand zählen mit, sind aber nur durch den Rückzug bei 429 begrenzt (Menschen klicken selten).
 */
function vg_budget(): array {
    $h = intdiv(vg_now(), 3600);
    $max = max(5, min(VG_BUDGET_MAX, (int)(vg_conf()['budget'] ?? VG_BUDGET_DEFAULT)));
    $st = vg_db()->prepare('SELECT used, manual FROM vrcg_budget WHERE hour = ?'); $st->execute([$h]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['used' => 0, 'manual' => 0]; $st->closeCursor();
    $reserve = max(5, intdiv($max, 3));
    return ['used' => (int)$r['used'], 'manual' => (int)$r['manual'], 'max' => $max, 'auto' => max(1, $max - $reserve), 'reserve' => $reserve, 'hour' => $h];
}
/** Einen Aufruf verbuchen – atomar (UPDATE … WHERE used < Grenze), auch wenn Cron und Zentrale gleichzeitig zählen */
function vg_budget_take(bool $manual = false): void {
    $b = vg_budget(); $db = vg_db();
    $db->prepare('INSERT OR IGNORE INTO vrcg_budget (hour, used, manual) VALUES (?, 0, 0)')->execute([$b['hour']]);
    if ($manual) { $db->prepare('UPDATE vrcg_budget SET manual = manual + 1 WHERE hour = ?')->execute([$b['hour']]); return; }
    $st = $db->prepare('UPDATE vrcg_budget SET used = used + 1 WHERE hour = ? AND used < ?'); $st->execute([$b['hour'], $b['auto']]);
    if ($st->rowCount() < 1) throw new VgBackoff('API-Budget dieser Stunde für automatische Aufrufe verbraucht (' . $b['auto'] . ' von ' . $b['max'] . ', Rest für die Moderation) – geht in der nächsten Stunde weiter.');
    if (random_int(1, 50) === 1) $db->prepare('DELETE FROM vrcg_budget WHERE hour < ?')->execute([$b['hour'] - 48]);
}

/** Sitzung abgelaufen: Cookie löschen, pausieren, Besitzerin einmal benachrichtigen (Zentrale + Ereignis-Log → Discord, optional Push) */
function vg_expire(string $why = ''): void {
    vg_db()->prepare("UPDATE vrcg_account SET status = 'expired', cookies = '' WHERE id = 1")->execute();
    $s = vg_state();
    if (empty($s['expired_notified'])) {
        vg_state_set(['expired_at' => vg_now(), 'expired_notified' => 1]);
        log_record('nexus', 'VRChat-Gruppenkonto: Sitzung abgelaufen', ['actor' => 'Gruppenkonto', 'detail' => 'Alles pausiert – Besitzerin muss sich in der Zentrale neu anmelden.' . ($why !== '' ? ' ' . $why : ''), 'level' => 'warn'], false);
        if (!empty(vg_conf()['notify_push'])) {
            try {
                require_once dirname(__DIR__) . '/core/webpush.php';
                $o = auth_account();
                if ($o) webpush_send_user((int)$o['id'], ['title' => 'VRChat-Gruppenkonto', 'body' => 'Sitzung abgelaufen – bitte in der Zentrale neu anmelden.', 'url' => 'admin.php?tab=vrcgruppe'], 'nexus');
            } catch (Throwable $e) { /* Push ist freiwillig */ }
        }
    }
}

/**
 * Aufruf im Namen des Gruppenkontos. $mode:
 *   auto    = Hintergrund: keine Pause, Budget-Anteil „auto“      manual  = Moderation von Hand: keine Pause, nur Rückzug begrenzt
 *   cleanup = nur Löschen (auch bei Not-Aus/aus): kein „harter“ Grund, Budget „auto“   force = Gruppen-Prüfung bei Anmeldung/Speichern
 * 429 → Rückzug (2, 4, 8 … min, höchstens 60) + VgBackoff. 401 → Gegenprobe /auth/user; abgelaufen → vg_expire + VgExpired.
 */
function vg_api(string $method, string $path, array $query = [], $body = null, string $mode = 'auto'): array {
    vg_account_verify();
    if (in_array($mode, ['auto', 'manual'], true) && ($why = vg_pause_reason()) !== null) throw new VgError($why);
    if ($mode === 'cleanup' && ($why = vg_hard_pause()) !== null) throw new VgError($why);
    $a = vg_account();
    if (!$a || $a['status'] !== 'ok' || !$a['jar']) throw new VgError('Kein angemeldetes Gruppenkonto.');
    if ($mode !== 'force' && (int)(vg_state()['backoff_until'] ?? 0) > vg_now()) throw new VgBackoff('VRChat bremst gerade – bitte später.');
    vg_budget_take(in_array($mode, ['manual', 'force'], true));
    $jar = $a['jar'];
    [$code, $json] = vg_http($jar, $method, $path, $query, $body);
    if ($jar !== $a['jar']) vg_account_jar_save($jar);
    if ($code === 429) {
        $n = min(5, (int)(vg_state()['backoff_n'] ?? 0) + 1);
        $wait = min(3600, 60 * (2 ** $n));
        vg_state_set(['backoff_n' => $n, 'backoff_until' => vg_now() + $wait]);
        log_event('nexus', 'VRChat-Gruppenkonto: VRChat bremst (429)', ['actor' => 'Gruppenkonto', 'detail' => 'Pause ' . intdiv($wait, 60) . ' min', 'level' => 'warn']);
        throw new VgBackoff('VRChat bremst (zu viele Anfragen) – Pause ' . intdiv($wait, 60) . ' Minuten.');
    }
    if ($code === 401) {
        $expired = strpos($path, '/auth/user') === 0;
        if (!$expired) {
            try { vg_budget_take(in_array($mode, ['manual', 'force'], true)); $j2 = $jar; $expired = vg_http($j2, 'GET', '/auth/user')[0] === 401; } catch (VgBackoff $e) { $expired = false; } catch (Throwable $e) { $expired = false; }
        }
        if ($expired) { vg_expire(); throw new VgExpired('Die VRChat-Sitzung des Gruppenkontos ist abgelaufen – alles pausiert, bitte neu anmelden.'); }
    }
    if ($code < 200 || $code >= 300) throw new VgError(vrc_error_text($code, $json), $code);
    if ((int)(vg_state()['backoff_n'] ?? 0) > 0) vg_state_set(['backoff_n' => 0]);
    return $json ?? [];
}

// ---------------------------------------------------------------- Anmelden / Abmelden (nur Besitzerin + Step-up)

/** Schritt 1: Benutzername + Passwort (Passwort wird nur an VRChat geschickt, danach verworfen) */
function vg_login(?array $u, string $username, #[\SensitiveParameter] string $password): array {
    vg_need_owner($u, 'das Gruppenkonto anmelden');
    $username = trim($username);
    if ($username === '' || $password === '') throw new VgError('Benutzername und Passwort angeben.');
    $cookies = [];
    [$code, $json] = vg_http($cookies, 'GET', '/auth/user', [], null, ['Authorization: Basic ' . base64_encode(rawurlencode($username) . ':' . rawurlencode($password))]);
    unset($password);   // nie gespeichert, nie protokolliert
    if ($code === 401) { vg_login_fail($u, 'falsche Zugangsdaten'); throw new VgError('VRChat: Benutzername/E-Mail oder Passwort falsch.'); }
    if ($code === 429) throw new VgError('VRChat: zu viele Anmeldeversuche – bitte einige Minuten warten.');
    if ($code !== 200 || !$json) throw new VgError('VRChat-Anmeldung fehlgeschlagen: ' . vrc_error_text($code, $json));
    if (empty($cookies['auth'])) throw new VgError('VRChat hat kein Sitzungs-Cookie geschickt – bitte später erneut versuchen.');
    if (!empty($json['requiresTwoFactorAuth'])) {
        $types = array_values(array_intersect(['totp', 'otp', 'emailOtp'], (array)$json['requiresTwoFactorAuth']));
        $_SESSION['vg_pending'] = ['jar' => vg_encrypt($cookies), 'types' => $types, 'until' => vg_now() + 600, 'uid' => (int)$u['id']];
        return ['need2fa' => $types];
    }
    return ['done' => vg_login_finish($u, $json, $cookies)];
}

/** Schritt 2: 2FA-Code (totp = App, otp = Wiederherstellungscode, emailOtp = Code aus der Mail) */
function vg_login_2fa(?array $u, string $type, string $code): array {
    vg_need_owner($u, 'das Gruppenkonto anmelden');
    $p = $_SESSION['vg_pending'] ?? null;
    if (!is_array($p) || (int)($p['until'] ?? 0) < vg_now() || (int)($p['uid'] ?? 0) !== (int)$u['id']) { unset($_SESSION['vg_pending']); throw new VgError('Die Anmeldung ist abgelaufen – bitte noch einmal mit Benutzername und Passwort beginnen.'); }
    $paths = ['totp' => '/auth/twofactorauth/totp/verify', 'otp' => '/auth/twofactorauth/otp/verify', 'emailOtp' => '/auth/twofactorauth/emailotp/verify'];
    if (!isset($paths[$type])) throw new VgError('Unbekannte 2FA-Art.');
    $jar = vg_decrypt((string)$p['jar']);
    [$st, $json] = vg_http($jar, 'POST', $paths[$type], [], ['code' => preg_replace('/\s+/', '', $code)]);
    if ($st === 429) throw new VgError('Zu viele Versuche – bitte kurz warten.');
    if ($st !== 200 || empty($json['verified'])) { vg_login_fail($u, '2FA-Code falsch'); throw new VgError('Der Code stimmt nicht (oder ist abgelaufen).'); }
    [$st, $user] = vg_http($jar, 'GET', '/auth/user');
    if ($st !== 200 || empty($user['id'])) throw new VgError('Anmeldung nach 2FA fehlgeschlagen: ' . vrc_error_text($st, $user));
    unset($_SESSION['vg_pending']);
    return ['done' => vg_login_finish($u, $user, $jar)];
}

function vg_login_fail(?array $u, string $why): void {
    log_record('nexus', 'VRChat-Gruppenkonto: Anmeldung fehlgeschlagen', ['actor' => (string)($u['username'] ?? ''), 'actor_id' => (int)($u['id'] ?? 0), 'detail' => $why, 'result' => 'fehler', 'level' => 'warn']);
}

/** Konto prüfen (nie das Hauptkonto, nie Gruppenbesitzer) und speichern – nur das Cookie, verschlüsselt */
function vg_login_finish(array $u, array $user, array $jar): string {
    $vid = (string)($user['id'] ?? '');
    if (!preg_match(VG_USER_RX, $vid)) throw new VgError('VRChat hat keine gültige Benutzer-ID geliefert.');
    require_once __DIR__ . '/me.php';
    $main = me_vrc((int)$u['id']);
    if ($main && strcasecmp($main['id'], $vid) === 0) {
        try { $j = $jar; vg_http($j, 'PUT', '/logout'); } catch (Throwable $e) { /* egal */ }
        throw new VgError('Das ist dein verknüpftes Hauptkonto. Bitte ein ZWEITES VRChat-Konto nur für die Gruppe benutzen – die Gruppe bleibt beim Hauptkonto.');
    }
    $enc = vg_encrypt($jar);   // ohne echte Verschlüsselung: nichts speichern
    vg_logout_remote();        // alte Sitzung des Gruppenkontos bei VRChat beenden, bevor die neue gespeichert wird
    $db = vg_db();
    $db->prepare("INSERT INTO vrcg_account (id, vrc_id, display_name, cookies, status, connected_at, connected_by, group_json, checked_at) VALUES (1, ?, ?, ?, 'ok', ?, ?, '{}', 0)
                  ON CONFLICT(id) DO UPDATE SET vrc_id = excluded.vrc_id, display_name = excluded.display_name, cookies = excluded.cookies, status = 'ok',
                  connected_at = excluded.connected_at, connected_by = excluded.connected_by, group_json = '{}', checked_at = 0")
       ->execute([$vid, mb_substr((string)($user['displayName'] ?? ''), 0, 60), $enc, vg_now(), (int)$u['id']]);
    vg_state_set(['expired_notified' => 0, 'expired_at' => 0, 'backoff_n' => 0, 'backoff_until' => 0]);
    $msg = 'Gruppenkonto „' . (string)($user['displayName'] ?? $vid) . '“ angemeldet.';
    $g = (string)vg_conf()['group_id'];
    if (preg_match(VG_GROUP_RX, $g)) {
        try { $msg .= ' ' . vg_group_check($g); }
        catch (VgError $e) { vg_logout_remote(); $db->exec('DELETE FROM vrcg_account WHERE id = 1'); throw $e; }
    }
    log_record('nexus', 'VRChat-Gruppenkonto angemeldet', ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id'], 'target' => $vid, 'detail' => 'nur Sitzungs-Cookie gespeichert (verschlüsselt)']);
    return $msg;
}

/** Gruppe abrufen: Gruppenkonto darf nicht Besitzer sein; Rechte merken. → Hinweistext */
function vg_group_check(string $gid): string {
    $g = vg_api('GET', '/groups/' . rawurlencode($gid), [], null, 'force');
    $a = vg_account();
    if (!$a) throw new VgError('Kein Gruppenkonto angemeldet.');
    if (strcasecmp((string)($g['ownerId'] ?? ''), (string)$a['vrc_id']) === 0)
        throw new VgError('Das Gruppenkonto ist Besitzer dieser Gruppe. Die Gruppe muss beim Hauptkonto der Besitzerin bleiben – bitte ein zweites Konto mit einer Moderations-Rolle benutzen.');
    $perms = array_values(array_map('strval', (array)($g['myMember']['permissions'] ?? [])));
    if (empty($g['myMember'])) throw new VgError('Das Gruppenkonto ist kein Mitglied dieser Gruppe.');
    $info = ['id' => (string)($g['id'] ?? $gid), 'name' => mb_substr((string)($g['name'] ?? ''), 0, 80), 'ownerId' => (string)($g['ownerId'] ?? ''), 'perms' => $perms];
    vg_db()->prepare('UPDATE vrcg_account SET group_json = ?, checked_at = ? WHERE id = 1')->execute([json_encode($info, JSON_UNESCAPED_UNICODE), vg_now()]);
    $miss = array_keys(array_filter(VG_NEEDED_PERMS, fn($p) => !in_array('*', $perms, true) && !in_array($p, $perms, true)));
    return 'Gruppe „' . $info['name'] . '“ geprüft' . ($miss ? ' – es fehlen Rechte für: ' . implode(', ', $miss) . '.' : '.');
}

function vg_logout_remote(): void {
    $a = vg_account();
    if ($a && $a['jar']) { try { $j = $a['jar']; vg_http($j, 'PUT', '/logout'); } catch (Throwable $e) { /* egal */ } }
}
function vg_logout(?array $u): string {
    vg_need_owner($u, 'das Gruppenkonto abmelden');
    vg_logout_remote();
    vg_db()->exec('DELETE FROM vrcg_account WHERE id = 1');
    unset($_SESSION['vg_pending']);
    log_record('nexus', 'VRChat-Gruppenkonto abgemeldet', ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id']]);
    return 'Gruppenkonto abgemeldet – das Sitzungs-Cookie ist gelöscht.';
}

// ---------------------------------------------------------------- Einstellungen speichern (nur Besitzerin + Step-up)

function vg_conf_save(?array $u, array $in): string {
    vg_need_owner($u, 'die Einstellungen des Gruppenkontos ändern');
    $old = vg_conf(); $c = vg_conf_default();
    $gid = strtolower(trim((string)($in['group_id'] ?? '')));
    if ($gid !== '' && !preg_match(VG_GROUP_RX, $gid)) throw new VgError('Gruppen-ID im Format grp_… (aus dem Link vrchat.com/home/group/grp_…).');
    $c['group_id'] = $gid;
    $c['enabled'] = !empty($in['enabled']);
    $c['adult_group'] = !empty($in['adult_group']) && ($in['adult_confirm'] ?? '') === '18+';
    if (!empty($in['adult_group']) && !$c['adult_group']) throw new VgError('18+-Gruppe nur mit Bestätigung: „18+“ in das Feld eintippen.');
    foreach (array_keys($c['features']) as $f) $c['features'][$f] = !empty($in['f_' . $f]);
    foreach (VG_FEATURES as $f => [, , $min]) $c['every'][$f] = max(intdiv($min, 60), min(1440, (int)($in['every_' . $f] ?? $c['every'][$f])));
    $t = (string)($in['min_trust'] ?? '');
    $c['criteria']['min_trust'] = isset(VG_TRUST[$t]) ? $t : '';
    $c['criteria']['min_age_days'] = max(0, min(3650, (int)($in['min_age_days'] ?? 0)));
    $c['events']['access'] = ($in['ev_access'] ?? 'group') === 'public' ? 'public' : 'group';
    $c['posts']['sources'] = array_values(array_intersect(array_keys(VG_POST_SOURCES), (array)($in['p_src'] ?? [])));
    $c['posts']['max_day'] = max(1, min(VG_POST_MAX_DAY, (int)($in['p_max'] ?? 1)));
    $c['budget'] = max(5, min(VG_BUDGET_MAX, (int)($in['budget'] ?? VG_BUDGET_DEFAULT)));
    $c['notify_push'] = !empty($in['notify_push']);
    if (array_key_exists('dc_guilds', $in)) { require_once __DIR__ . '/dcsync.php'; $c['dc_guilds'] = dcs_guilds_parse((string)$in['dc_guilds']); }
    else $c['dc_guilds'] = (array)($old['dc_guilds'] ?? []);
    if ($gid !== '' && $gid !== $old['group_id'] && vg_account()) vg_group_check($gid);
    set_setting('vrcgruppe_conf', json_encode($c, JSON_UNESCAPED_UNICODE));
    $diff = [];
    foreach (['enabled', 'group_id', 'adult_group', 'features', 'every', 'criteria', 'events', 'posts', 'budget', 'notify_push', 'dc_guilds'] as $k)
        if (json_encode($old[$k]) !== json_encode($c[$k])) $diff[] = $k . ': ' . json_encode($c[$k], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    log_record('nexus', 'VRChat-Gruppenkonto: Einstellungen geändert', ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id'], 'detail' => mb_substr($diff ? implode(' · ', $diff) : 'unverändert', 0, 480)]);
    return 'Einstellungen gespeichert.' . ($c['adult_group'] ? ' Achtung: als 18+-Gruppe eingestellt – automatisch angenommen wird dann nur mit „Verified 18+“.' : '');
}

// ---------------------------------------------------------------- Kriterien (Beitrittsanfragen)

/** GhostID zu einer VRChat-ID (verknüpftes Nexus-Konto der Webseite) oder 0 */
function vg_site_user_for(string $vrcId): int {
    try {
        $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE vrc_id = ?'); $st->execute([$vrcId]);
        $id = (int)$st->fetchColumn(); $st->closeCursor();
        return $id;
    } catch (Throwable $e) { return 0; }
}

/**
 * Bewertung einer Beitrittsanfrage. → ['verdict' => 'accept'|'manual', 'reasons' => [deutsch …], 'checks' => [...]]
 * 'accept' NUR, wenn jede eingestellte Bedingung sicher erfüllt ist. Nie 'reject' – Ablehnen geht nur von Hand.
 * $profile = GET /users/{id} (oder null, wenn nicht abgerufen/nötig).
 */
function vg_evaluate(string $vrcId, ?array $profile, ?array $conf = null): array {
    $c = $conf ?? vg_conf(); $why = []; $ok = true;
    $no = function (string $r) use (&$why, &$ok) { $why[] = $r; $ok = false; };
    if (!preg_match(VG_USER_RX, $vrcId)) return ['verdict' => 'manual', 'reasons' => ['Ungültige VRChat-ID.']];
    $uid = vg_site_user_for($vrcId);
    $u = $uid ? user_load($uid) : null;
    if (!$u) $no('Keine GhostID mit dieser VRChat-ID verknüpft.');
    else {
        if (empty($u['active'])) $no('GhostID ist deaktiviert.');
        if (function_exists('user_expired') && user_expired($u)) $no('GhostID ist abgelaufen.');
    }
    try {
        require_once __DIR__ . '/bans.php';
        if (($uid && ban_user_banned($uid)) || ban_active_for('vrc', $vrcId)) $no('Auf der GhostNode-Bannliste.');
    } catch (Throwable $e) { $no('Bannliste nicht prüfbar.'); }
    try {
        require_once __DIR__ . '/nexusacct.php';
        $nx = nx_account($vrcId);
        if ($nx && !empty($nx['banned'])) $no('Nexus-Konto gesperrt.');
    } catch (Throwable $e) { $nx = null; $no('Nexus-Konto nicht prüfbar.'); }
    try {
        $st = vrc_db()->prepare('SELECT COUNT(*) FROM warn_reports WHERE target = ? AND expires >= ?'); $st->execute([$vrcId, vg_now()]);
        if ((int)$st->fetchColumn() > 0) $no('Steht auf der Nexus-Warnliste (mindestens eine Meldung).');
        $st->closeCursor();
    } catch (Throwable $e) { $no('Warnliste nicht prüfbar.'); }
    $needProfile = ($c['criteria']['min_trust'] ?? '') !== '' || (int)($c['criteria']['min_age_days'] ?? 0) > 0;
    $tags = (array)($profile['tags'] ?? []);
    if ($needProfile && !$profile) $no('VRChat-Profil nicht abgerufen.');
    if ($profile && array_intersect(['system_troll', 'system_probable_troll'], $tags)) $no('VRChat markiert das Konto als störend.');
    if (($t = (string)($c['criteria']['min_trust'] ?? '')) !== '' && $profile) {
        $have = 0; $i = 0;
        foreach (VG_TRUST as $k => [$tag]) { if ($k === '') continue; $i++; if (in_array($tag, $tags, true)) $have = $i; }
        $need = array_search($t, array_keys(VG_TRUST), true);
        if ($have < $need) $no('Vertrauensstufe unter „' . VG_TRUST[$t][1] . '“.');
    }
    if (($d = (int)($c['criteria']['min_age_days'] ?? 0)) > 0 && $profile) {
        $j = strtotime((string)($profile['date_joined'] ?? ''));
        if (!$j) $no('Kontoalter unbekannt.');
        elseif ((vg_now() - $j) < $d * 86400) $no('VRChat-Konto jünger als ' . $d . ' Tage.');
    }
    // 18+ NUR für eine ausdrücklich eingestellte 18+-Gruppe – dann Pflicht. Sonst wird 18+ nie betrachtet.
    if (!empty($c['adult_group'])) {
        $v18 = false;
        try { if ($nx && !vg_panic()) $v18 = nx_verified18($nx); } catch (Throwable $e) { $v18 = false; }
        if (!$v18) $no('18+-Gruppe: kein „Verified 18+“.');
    }
    return ['verdict' => $ok ? 'accept' : 'manual', 'reasons' => $ok ? ['Alle Bedingungen erfüllt.'] : $why];
}

// ---------------------------------------------------------------- Hintergrund (cron.php → Aufgabe „vrcgruppe“, alle 5 min)

function vg_task(): string {
    $lock = @fopen(data_path('cache/vrcgruppe.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 'läuft schon';
    try {
        vg_schema();
        vg_account_verify();
        // Aufräumen zuerst und unabhängig von Schaltern/Not-Aus: Events löschen, die nicht (mehr) in die Gruppe gehören
        $clean = '';
        if (vg_hard_pause() === null && vg_events_to_delete()) {
            try { $d = vg_run_event_deletes(); $clean = $d ? $d . ' Event(s) aus dem Gruppenkalender gelöscht' : ''; } catch (Throwable $e) { $clean = 'Aufräumen: ' . $e->getMessage(); }
        }
        if (($why = vg_pause_reason()) !== null) { vg_state_set(['last_pause' => $why]); return 'pausiert: ' . $why . ($clean !== '' ? ' · ' . $clean : ''); }
        $c = vg_conf(); $s = vg_state(); $out = $clean !== '' ? [$clean] : []; $writes = 0;
        foreach (VG_FEATURES as $f => [, $name, $min]) {
            if (empty($c['features'][$f])) continue;
            $every = max($min, 60 * (int)($c['every'][$f] ?? 0));
            if ((int)($s['run_' . $f] ?? 0) + $every > vg_now()) continue;
            try {
                $r = ($f === 'requests' ? 'vg_run_requests' : ($f === 'events' ? 'vg_run_events' : 'vg_run_posts'))($writes);
                vg_state_set(['run_' . $f => vg_now(), 'res_' . $f => $r, 'err_' . $f => '']);
                $out[] = $name . ': ' . $r;
            } catch (Throwable $e) {   // VgError oder z. B. „VRChat nicht erreichbar“ – Fehler merken, nächste Funktion
                vg_state_set(['run_' . $f => vg_now(), 'err_' . $f => mb_substr($e->getMessage(), 0, 200)]);
                $out[] = $name . ': ' . $e->getMessage();
                if ($e instanceof VgBackoff || $e instanceof VgExpired) break;
            }
            $s = vg_state();
        }
        // 9.9 Discord × VRChat: Mitgliedschaft der verknüpften Personen + freigegebene Rollen-Aufträge (Discord → VRChat), gleiche Pause/Budget/Grenze je Lauf
        if (!empty($c['features']['dcsync']) && (int)($s['run_dcsync'] ?? 0) + 300 <= vg_now()) {
            try {
                require_once __DIR__ . '/dcsync.php';
                $r = dcs_run($writes);
                vg_state_set(['run_dcsync' => vg_now(), 'res_dcsync' => $r, 'err_dcsync' => '']);
                $out[] = 'Discord-Abgleich: ' . $r;
            } catch (Throwable $e) {
                vg_state_set(['run_dcsync' => vg_now(), 'err_dcsync' => mb_substr($e->getMessage(), 0, 200)]);
                $out[] = 'Discord-Abgleich: ' . $e->getMessage();
            }
        }
        vg_state_set(['last_pause' => '', 'last_run' => vg_now()]);
        return $out ? implode(' · ', $out) : 'nichts fällig';
    } finally { flock($lock, LOCK_UN); fclose($lock); }
}

const VG_PROFILE_TTL = 86400;   // VRChat-Profil je Person höchstens einmal am Tag abrufen
const VG_PROFILE_RUN = 5;       // höchstens 5 Profil-Abrufe je Lauf (viele Anfragen dürfen das Budget nicht leeren)

/** Abgelaufene Profile (älter als 24 h) aus dem Zwischenspeicher löschen → Anzahl */
function vg_profile_prune(): int {
    $db = vg_db(); $n = 0; $del = $db->prepare('DELETE FROM vrcg_kv WHERE k = ?');
    foreach ($db->query("SELECT k, v FROM vrcg_kv WHERE k LIKE 'prof:%'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $c = json_decode((string)$r['v'], true);
        if (!is_array($c) || (int)($c['t'] ?? 0) + VG_PROFILE_TTL <= vg_now()) { $del->execute([$r['k']]); $n++; }
    }
    return $n;
}

/** Profil aus dem Zwischenspeicher (24 h) oder – solange $left > 0 – von VRChat. → [gefunden?, Profil|null] */
function vg_profile(string $vid, int &$left): array {
    $c = json_decode(vg_kv('prof:' . $vid, ''), true);
    if (is_array($c) && (int)($c['t'] ?? 0) + VG_PROFILE_TTL > vg_now()) return [true, is_array($c['p'] ?? null) ? $c['p'] : null];
    if ($left <= 0) return [false, null];
    $left--;
    try { $p = vg_api('GET', '/users/' . rawurlencode($vid)); } catch (VgBackoff | VgExpired $e) { throw $e; } catch (VgError $e) { $p = null; }
    $slim = is_array($p) ? ['tags' => array_values(array_filter((array)($p['tags'] ?? []), 'is_string')), 'date_joined' => (string)($p['date_joined'] ?? '')] : null;
    vg_kv_set('prof:' . $vid, json_encode(['t' => vg_now(), 'p' => $slim]));
    return [true, $slim];
}

/**
 * Beitrittsanfragen abrufen, bewerten, eindeutige Treffer (falls eingeschaltet) annehmen. Nie automatisch ablehnen.
 * Wer früher schon entschieden wurde und wieder in der Liste steht, ist eine NEUE Anfrage (wieder „offen“).
 * Die Bewertung selbst prüft nur eigene Daten und läuft jedes Mal frisch (Bann/Warnung sofort wirksam); nur das VRChat-Profil wird 24 h gemerkt.
 */
function vg_run_requests(int &$writes): string {
    $c = vg_conf(); $gid = (string)$c['group_id']; $db = vg_db();
    vg_profile_prune();
    $list = vg_api('GET', '/groups/' . rawurlencode($gid) . '/requests', ['n' => 50, 'offset' => 0]);
    $seen = []; $acc = 0; $manual = 0; $left = VG_PROFILE_RUN; $later = 0;
    $needProfile = ($c['criteria']['min_trust'] ?? '') !== '' || (int)($c['criteria']['min_age_days'] ?? 0) > 0;
    foreach ((array)$list as $m) {
        if (!is_array($m)) continue;
        $vid = (string)($m['userId'] ?? ($m['user']['id'] ?? ''));
        if (!preg_match(VG_USER_RX, $vid) || in_array($vid, $seen, true)) continue;
        $seen[] = $vid;
        $profile = null; $have = true;
        if ($needProfile) [$have, $profile] = vg_profile($vid, $left);
        $ev = $have ? vg_evaluate($vid, $profile, $c) : ['verdict' => 'manual', 'reasons' => ['Noch nicht geprüft (Abruf-Grenze je Lauf) – beim nächsten Lauf.']];
        if (!$have) $later++;
        $name = mb_substr((string)($m['user']['displayName'] ?? ''), 0, 60);
        $req = strtotime((string)($m['createdAt'] ?? '')) ?: vg_now();
        $db->prepare("INSERT INTO vrcg_requests (group_id, vrc_user, display_name, requested_at, seen_at, verdict, reasons, state, eval_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?)
                      ON CONFLICT(group_id, vrc_user) DO UPDATE SET display_name = excluded.display_name, requested_at = excluded.requested_at, seen_at = excluded.seen_at,
                      verdict = excluded.verdict, reasons = excluded.reasons, state = 'pending', eval_at = excluded.eval_at, decided_by = '', decided_at = 0")
           ->execute([$gid, $vid, $name, $req, vg_now(), $ev['verdict'], json_encode($ev['reasons'], JSON_UNESCAPED_UNICODE), $have ? vg_now() : 0]);
        if ($ev['verdict'] === 'accept' && !empty($c['features']['auto_accept']) && $writes < VG_RUN_WRITES) {
            $writes++;
            vg_api('PUT', '/groups/' . rawurlencode($gid) . '/requests/' . rawurlencode($vid), [], ['action' => 'accept']);
            $db->prepare("UPDATE vrcg_requests SET state = 'accepted', decided_by = 'automatisch', decided_at = ? WHERE group_id = ? AND vrc_user = ?")->execute([vg_now(), $gid, $vid]);
            log_record('nexus', 'VRChat-Gruppe: Beitritt automatisch angenommen', ['actor' => 'Gruppenkonto (automatisch)', 'target' => $vid . ($name !== '' ? ' (' . $name . ')' : ''), 'detail' => 'Kriterien eindeutig erfüllt']);
            $acc++;
        } else $manual++;
    }
    // Nicht mehr in der Liste (anderswo entschieden oder zurückgezogen)
    $st = $db->prepare("SELECT vrc_user FROM vrcg_requests WHERE group_id = ? AND state = 'pending'"); $st->execute([$gid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) if (!in_array($v, $seen, true)) $db->prepare("UPDATE vrcg_requests SET state = 'gone' WHERE group_id = ? AND vrc_user = ?")->execute([$gid, $v]);
    return count($seen) . ' offen, ' . $acc . ' angenommen, ' . $manual . ' zur Entscheidung' . ($later ? ' (' . $later . ' noch ungeprüft)' : '');
}

// ---------------------------------------------------------------- Events

/** Text mit 18+-Hinweisen? (Events und Ankündigungen sind nie 18+) */
function vg_is_nsfw(string $s): bool {
    if (str_contains($s, '🔞')) return true;
    if (preg_match('/(^|[^\p{L}])(nsfw|18\s*\+|adult|erotik|erotic|porn|hentai|lewd|explicit|fetisch|fetish|kink)([^\p{L}]|$)/iu', $s)) return true;
    return function_exists('log_is_nsfw') && log_is_nsfw($s);
}

/** Quelle laden → ['ok' => bool, 'why' => …, 'title', 'descr', 'start', 'end', 'cat'] */
function vg_event_source(string $src, int $id): array {
    $bad = fn(string $w) => ['ok' => false, 'why' => $w];
    if ($src === 'cal') {
        require_once __DIR__ . '/calendar.php';
        $st = cal_db()->prepare('SELECT e.*, c.name AS cat_name FROM events e LEFT JOIN categories c ON c.id = e.category_id WHERE e.id = ?'); $st->execute([$id]);
        $e = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$e) return $bad('Termin gelöscht');
        if ((int)$e['private'] === 1) return $bad('privat');
        if ((int)($e['cancelled'] ?? 0) === 1) return $bad('abgesagt');
        if (!empty($e['source_id'])) return $bad('aus einem Abo (fremder Kalender)');
        if (($e['recurrence'] ?? 'none') !== 'none') return $bad('Serien-Termin (nicht unterstützt)');
        $start = strtotime((string)$e['start_at']); $end = strtotime((string)$e['end_at']);
        $descr = trim((string)$e['description'] . ((string)$e['location'] !== '' ? "\n\nOrt: " . $e['location'] : ''));
        $r = ['title' => (string)$e['title'], 'descr' => $descr, 'start' => $start, 'end' => max($end, $start + 1800), 'cat' => 'other'];
        if (vg_is_nsfw($r['title'] . ' ' . $r['descr'] . ' ' . (string)($e['cat_name'] ?? ''))) return $bad('18+ (nie in die Gruppe)');
        return ['ok' => true] + $r;
    }
    if ($src === 'club') {
        require_once __DIR__ . '/clubs.php';
        $st = cl_db()->prepare('SELECT e.*, c.name AS club_name, c.adult AS club_adult, c.listed AS club_listed, c.status AS club_status, c.topic AS club_topic
                                FROM club_events e JOIN clubs c ON c.id = e.club_id WHERE e.id = ?');
        $st->execute([$id]);
        $e = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$e) return $bad('Event gelöscht');
        if ((int)$e['club_adult'] === 1) return $bad('18+-Club (nie in die Gruppe)');
        if ($e['status'] !== 'active' || $e['club_status'] !== 'active') return $bad('abgesagt');
        if ((int)$e['club_listed'] !== 1 || (int)$e['members_only'] === 1) return $bad('nicht öffentlich');
        $descr = trim((string)$e['descr'] . "\n\nClub: " . $e['club_name'] . ((string)$e['place'] !== '' ? "\nOrt: " . $e['place'] : ''));
        $r = ['title' => (string)$e['title'], 'descr' => $descr, 'start' => (int)$e['starts'], 'end' => max((int)$e['ends'], (int)$e['starts'] + 1800), 'cat' => VG_TOPIC_CAT[(string)$e['club_topic']] ?? 'other'];
        if (vg_is_nsfw($r['title'] . ' ' . $r['descr'])) return $bad('18+ (nie in die Gruppe)');
        return ['ok' => true] + $r;
    }
    return $bad('unbekannte Quelle');
}

/** Kommende, öffentliche, jugendfreie Termine zum Freigeben (Kalender + Clubs) */
function vg_event_candidates(int $limit = 30): array {
    $out = [];
    try {
        require_once __DIR__ . '/calendar.php';
        $st = cal_db()->prepare("SELECT id FROM events WHERE private = 0 AND cancelled = 0 AND (source_id IS NULL OR source_id = 0) AND recurrence = 'none' AND end_at >= ? ORDER BY start_at LIMIT " . (int)$limit);
        $st->execute([date('Y-m-d H:i', vg_now())]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { $e = vg_event_source('cal', (int)$id); if ($e['ok']) $out[] = ['src' => 'cal', 'id' => (int)$id] + $e; }
    } catch (Throwable $e) { /* ohne Kalender */ }
    try {
        require_once __DIR__ . '/clubs.php';
        $st = cl_db()->prepare("SELECT e.id FROM club_events e JOIN clubs c ON c.id = e.club_id WHERE e.status = 'active' AND c.status = 'active' AND c.adult = 0 AND c.listed = 1 AND e.members_only = 0 AND e.ends >= ? ORDER BY e.starts LIMIT " . (int)$limit);
        $st->execute([vg_now()]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { $e = vg_event_source('club', (int)$id); if ($e['ok']) $out[] = ['src' => 'club', 'id' => (int)$id] + $e; }
    } catch (Throwable $e) { /* ohne Clubs */ }
    usort($out, fn($a, $b) => $a['start'] <=> $b['start']);
    return $out;
}

function vg_event_rows(): array {
    return vg_db()->query('SELECT * FROM vrcg_events ORDER BY synced_at DESC')->fetchAll(PDO::FETCH_ASSOC);
}

/** Prüfsumme des TEXTES eines Termins (Titel, Beschreibung inkl. Ort) – Zeiten gehören nicht dazu */
function vg_event_text_hash(array $e): string { return sha1(trim((string)$e['title']) . "\x1f" . trim((string)$e['descr'])); }

/**
 * „In VRChat-Gruppe posten“ an/aus (Standard aus) – nur Besitzerin + Step-up. Beim Freigeben wird der Text gemerkt: übertragen wird
 * immer nur dieser freigegebene Text. Ändert jemand später Titel/Beschreibung/Ort, geht das erst nach erneuter Freigabe in die Gruppe.
 */
function vg_event_optin(?array $u, string $src, int $id, bool $on): string {
    vg_need_owner($u, 'Events für die VRChat-Gruppe freigeben');
    if (!in_array($src, ['cal', 'club'], true) || $id <= 0) throw new VgError('Unbekannter Termin.');
    $appr = ''; $ah = '';
    if ($on) {
        $e = vg_event_source($src, $id);
        if (!$e['ok']) throw new VgError('Dieser Termin geht nicht in die Gruppe: ' . $e['why'] . '.');
        $appr = json_encode(['title' => $e['title'], 'descr' => $e['descr']], JSON_UNESCAPED_UNICODE); $ah = vg_event_text_hash($e);
    }
    vg_db()->prepare("INSERT INTO vrcg_events (src, src_id, optin, optin_by, approved, approved_hash) VALUES (?, ?, ?, ?, ?, ?)
                      ON CONFLICT(src, src_id) DO UPDATE SET optin = excluded.optin, optin_by = excluded.optin_by, approved = excluded.approved, approved_hash = excluded.approved_hash, hash = ''")
           ->execute([$src, $id, $on ? 1 : 0, (int)$u['id'], $appr, $ah]);
    log_record('nexus', 'VRChat-Gruppe: Event ' . ($on ? 'freigegeben' : 'zurückgezogen'), ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id'], 'target' => $src . '#' . $id, 'detail' => $on ? 'Text-Prüfsumme ' . substr($ah, 0, 12) : '']);
    return $on ? 'Freigegeben – wird beim nächsten Lauf in den Gruppenkalender übernommen.' : 'Zurückgezogen – ein schon übertragenes Event wird beim nächsten Lauf gelöscht.';
}

function vg_event_payload(array $e, array $c): array {
    $descr = mb_substr(trim($e['descr']) !== '' ? trim($e['descr']) : $e['title'], 0, 1500);
    return ['title' => mb_substr($e['title'], 0, 64), 'description' => $descr, 'startsAt' => gmdate('Y-m-d\TH:i:s\Z', (int)$e['start']), 'endsAt' => gmdate('Y-m-d\TH:i:s\Z', (int)$e['end']),
            'category' => $e['cat'], 'accessType' => ($c['events']['access'] ?? 'group') === 'public' ? 'public' : 'group', 'isDraft' => false, 'sendCreationNotification' => false];
}

/** Warum ein übertragenes Event weg muss (null = darf bleiben): zurückgezogen, abgesagt/privat/18+, andere Gruppe, Funktion „Events“ aus */
function vg_event_delete_why(array $r, array $e, array $c): ?string {
    if (!(int)$r['optin']) return 'zurückgezogen';
    if (!$e['ok']) return $e['why'];
    if ($r['group_id'] !== '' && $r['group_id'] !== (string)$c['group_id']) return 'andere Gruppe eingestellt';
    if (empty($c['features']['events'])) return 'Funktion „Events“ ausgeschaltet';
    return null;
}
/** Übertragene Events, die gelöscht werden müssen → [[Zeile, Quelle, Grund]] */
function vg_events_to_delete(): array {
    $c = vg_conf(); $out = [];
    foreach (vg_db()->query("SELECT * FROM vrcg_events WHERE vrc_event_id <> ''")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int)$r['del_tries'] >= VG_DEL_MAX || (int)$r['del_next'] > vg_now()) continue;   // aufgegeben bzw. Wartezeit läuft noch
        $e = vg_event_source((string)$r['src'], (int)$r['src_id']);
        if (($why = vg_event_delete_why($r, $e, $c)) !== null) $out[] = [$r, $e, $why];
    }
    return $out;
}
const VG_DEL_MAX = 10;   // höchstens 10 Löschversuche je Event (Wartezeit 5 min, 10, 20 … höchstens 24 h), danach Hinweis in der Zentrale

/** Nur löschen – läuft auch bei Not-Aus, Hauptschalter aus und Funktion aus (nicht ohne Sitzung/Gruppe und nicht während VRChat bremst). → Anzahl gelöscht */
function vg_run_event_deletes(int $max = VG_RUN_WRITES): int {
    $n = 0; $db = vg_db(); $gid = (string)vg_conf()['group_id'];
    foreach (vg_events_to_delete() as [$r, $e, $why]) {
        if ($n >= $max) break;
        $g = $r['group_id'] !== '' ? $r['group_id'] : $gid;
        try { vg_api('DELETE', '/calendar/' . rawurlencode($g) . '/' . rawurlencode((string)$r['vrc_event_id']), [], null, 'cleanup'); }
        catch (VgBackoff | VgExpired $x) { throw $x; }
        catch (Throwable $x) {
            if (!($x instanceof VgError && $x->getCode() === 404)) {   // 404 = schon weg → wie gelöscht; sonst später erneut
                $tries = (int)$r['del_tries'] + 1;
                $db->prepare('UPDATE vrcg_events SET state = ?, error = ?, del_tries = ?, del_next = ? WHERE src = ? AND src_id = ?')
                   ->execute(['error', mb_substr(($tries >= VG_DEL_MAX ? 'Löschen aufgegeben – bitte in VRChat von Hand löschen: ' : '') . $x->getMessage(), 0, 200), $tries, vg_now() + min(86400, 300 * 2 ** ($tries - 1)), $r['src'], $r['src_id']]);
                continue;
            }
        }
        $db->prepare("UPDATE vrcg_events SET vrc_event_id = '', hash = '', state = 'deleted', group_id = '', synced_at = ?, error = ?, del_tries = 0, del_next = 0 WHERE src = ? AND src_id = ?")
           ->execute([vg_now(), mb_substr($why, 0, 200), $r['src'], $r['src_id']]);
        log_record('nexus', 'VRChat-Gruppe: Event gelöscht', ['actor' => 'Gruppenkonto', 'target' => $r['src'] . '#' . $r['src_id'] . ' → ' . $r['vrc_event_id'], 'detail' => $why], false);
        $n++;
    }
    return $n;
}

/** Abgleich: anlegen, Zeiten ändern, löschen. Text nur so, wie er freigegeben wurde (sonst „neu prüfen“). Idempotent über vrcg_events. */
function vg_run_events(int &$writes): string {
    $c = vg_conf(); $gid = (string)$c['group_id']; $db = vg_db();
    $n = ['neu' => 0, 'geändert' => 0, 'gelöscht' => 0, 'unverändert' => 0, 'neu zu prüfen' => 0];
    if (vg_events_to_delete()) { $d = vg_run_event_deletes(max(0, VG_RUN_WRITES - $writes)); $n['gelöscht'] = $d; $writes += $d; }
    foreach ($db->query("SELECT * FROM vrcg_events WHERE optin = 1")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($writes >= VG_RUN_WRITES) break;
        $src = (string)$r['src']; $id = (int)$r['src_id']; $cid = (string)$r['vrc_event_id'];
        $e = vg_event_source($src, $id);
        if (vg_event_delete_why($r, $e, $c) !== null) continue;   // erledigt das Löschen
        $set = function (array $f) use ($db, $src, $id) {
            $cols = implode(', ', array_map(fn($k) => $k . ' = ?', array_keys($f)));
            $db->prepare("UPDATE vrcg_events SET $cols WHERE src = ? AND src_id = ?")->execute(array_merge(array_values($f), [$src, $id]));
        };
        try {
            if ((int)$e['end'] <= vg_now()) { if ($r['state'] !== 'past') $set(['state' => 'past']); continue; }
            $appr = json_decode((string)$r['approved'], true);
            $changed = !is_array($appr) || (string)$r['approved_hash'] === '' || vg_event_text_hash($e) !== (string)$r['approved_hash'];
            if ($changed) {
                if ($r['state'] !== 'review') {
                    $set(['state' => 'review', 'error' => 'Text geändert – bitte neu freigeben (bis dahin bleibt der alte Text)']);
                    log_record('nexus', 'VRChat-Gruppe: Event-Text geändert – neue Freigabe nötig', ['actor' => 'Gruppenkonto', 'target' => $src . '#' . $id, 'level' => 'warn'], false);
                }
                $n['neu zu prüfen']++;
                if ($cid === '' || !is_array($appr)) continue;   // nie mit ungeprüftem Text anlegen
            }
            // Übertragen wird der freigegebene Text; Zeiten und Kategorie folgen der Quelle
            $p = vg_event_payload(['title' => (string)$appr['title'], 'descr' => (string)$appr['descr']] + $e, $c);
            $h = sha1(json_encode($p));
            if ($cid === '') {
                $writes++;
                $res = vg_api('POST', '/calendar/' . rawurlencode($gid) . '/event', [], $p);
                $new = (string)($res['id'] ?? '');
                if (!preg_match('/^cal_[0-9a-f-]{36}$/', $new)) throw new VgError('VRChat hat keine Event-ID zurückgegeben (unsicher).');
                $set(['vrc_event_id' => $new, 'hash' => $h, 'state' => 'synced', 'group_id' => $gid, 'synced_at' => vg_now(), 'error' => '']);
                log_record('nexus', 'VRChat-Gruppe: Event angelegt', ['actor' => 'Gruppenkonto', 'target' => $src . '#' . $id . ' → ' . $new, 'detail' => $p['title']], false);
                $n['neu']++;
            } elseif ($h !== (string)$r['hash']) {
                $writes++;
                vg_api('PUT', '/calendar/' . rawurlencode($gid) . '/' . rawurlencode($cid) . '/event', [], $p);
                $set(['hash' => $h, 'synced_at' => vg_now()] + ($changed ? [] : ['state' => 'synced', 'error' => '']));
                $n['geändert']++;
            } elseif (!$changed) $n['unverändert']++;
        } catch (VgBackoff | VgExpired $x) { throw $x; }
        catch (VgError $x) { $set(['state' => 'error', 'error' => mb_substr($x->getMessage(), 0, 200)]); }
    }
    return implode(', ', array_map(fn($k, $v) => $v . ' ' . $k, array_keys($n), $n));
}

// ---------------------------------------------------------------- Ankündigungen (Gruppen-Beiträge)

/** Aktuelle Einträge je Quelle → [['src', 'ref', 'title', 'body']]. Tests: $GLOBALS['__vg_items']. Nie 18+. */
function vg_post_items(array $sources): array {
    if (isset($GLOBALS['__vg_items']) && is_array($GLOBALS['__vg_items'])) return array_values(array_filter($GLOBALS['__vg_items'], fn($i) => in_array($i['src'], $sources, true)));
    $out = [];
    require_once __DIR__ . '/me.php';
    $site = me_site();
    $rel = [];
    foreach (['rel_vrc' => 'vrc', 'rel_bot' => 'bot'] as $s => $id) if (in_array($s, $sources, true)) $rel[] = $id;
    if ($rel) {
        try {
            require_once __DIR__ . '/releases.php';
            foreach (rel_status($rel) as $id => $r) {
                if (($r['v'] ?? '') === '') continue;
                $out[] = ['src' => 'rel_' . $id, 'ref' => (string)$r['v'], 'title' => $r['name'] . ' ' . $r['v'] . ' ist da',
                          'body' => 'Neue Version ' . $r['v'] . ' von ' . $r['name'] . '. Download und Änderungen: ' . $site . '/' . ($id === 'vrc' ? 'downloads.php' : $r['page'])];
            }
        } catch (Throwable $e) { /* GitHub nicht erreichbar */ }
    }
    if (in_array('news', $sources, true)) {
        try {
            require_once __DIR__ . '/archive.php';
            foreach (array_slice(ar_notes_all(), 0, 10) as $n) {
                if (empty($n['published'])) continue;
                $out[] = ['src' => 'news', 'ref' => 'note' . (int)$n['id'], 'title' => (string)$n['title'],
                          'body' => ar_excerpt((string)$n['body'], 600) . "\n\n" . $site . '/archiv.php', 'raw' => (string)$n['body']];
            }
        } catch (Throwable $e) { /* ohne Archiv */ }
    }
    return $out;
}

function vg_posts_sent_24h(): int {
    $st = vg_db()->prepare("SELECT COUNT(*) FROM vrcg_posts WHERE state IN ('sent', 'sending') AND sent_at > ?"); $st->execute([vg_now() - 86400]);
    $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n;
}

/** Neue Einträge einreihen (erster Lauf einer Quelle: nur merken, nichts posten), dann höchstens max_day je 24 h senden */
function vg_run_posts(int &$writes): string {
    $c = vg_conf(); $gid = (string)$c['group_id']; $db = vg_db();
    $sources = (array)($c['posts']['sources'] ?? []);
    $queued = 0; $skipped = 0; $got = []; $now = [];
    foreach (vg_post_items($sources) as $it) {
        $src = (string)$it['src'];
        if (!isset(VG_POST_SOURCES[$src])) continue;
        $got[$src] = true;
        $now[$src . "\x1f" . mb_substr((string)$it['ref'], 0, 120)] = $it;
        $base = vg_kv('post_base_' . $src) === '1';
        $nsfw = vg_is_nsfw((string)$it['title'] . ' ' . (string)$it['body'] . ' ' . (string)($it['raw'] ?? ''));
        $state = !$base ? 'seen' : ($nsfw ? 'skipped' : 'queued');
        $st = $db->prepare('INSERT OR IGNORE INTO vrcg_posts (src, ref, title, body, state, created) VALUES (?, ?, ?, ?, ?, ?)');
        $st->execute([$src, mb_substr((string)$it['ref'], 0, 120), mb_substr((string)$it['title'], 0, 120), $nsfw ? '' : mb_substr((string)$it['body'], 0, 1500), $state, vg_now()]);
        if ($st->rowCount() > 0) { if ($state === 'queued') $queued++; elseif ($state === 'skipped') $skipped++; }
    }
    // Basis erst merken, wenn die Quelle wirklich Einträge geliefert hat (GitHub weg ≠ „alles neu“)
    foreach (array_keys($got) as $src) if (vg_kv('post_base_' . $src) !== '1') vg_kv_set('post_base_' . $src, '1');
    $max = max(1, min(VG_POST_MAX_DAY, (int)($c['posts']['max_day'] ?? 1)));
    $sent = 0;
    if (vg_posts_sent_24h() < $max && $writes < VG_RUN_WRITES) {
        $st = $db->prepare("SELECT * FROM vrcg_posts WHERE state = 'queued' AND src IN ('" . implode("','", array_map(fn($s) => preg_replace('/[^a-z_]/', '', $s), $sources ?: ['-'])) . "') ORDER BY id LIMIT 1");
        $st->execute();
        if ($p = $st->fetch(PDO::FETCH_ASSOC)) {
            $st->closeCursor();
            $pid = (int)$p['id'];
            // Kurz vor dem Senden neu prüfen: Eintrag noch da/veröffentlicht? aktueller Text jugendfrei? kein Not-Aus?
            $cur = $now[$p['src'] . "\x1f" . $p['ref']] ?? null;
            if (vg_panic()) {
                // Not-Aus: nichts senden, Eintrag wartet (der Hintergrundlauf pausiert ohnehin)
            } elseif ($cur === null && empty($got[$p['src']])) {
                // Quelle hat in diesem Lauf nichts geliefert (GitHub/Archiv nicht erreichbar) → nicht „weg“, später erneut
            } elseif ($cur === null) {
                $db->prepare("UPDATE vrcg_posts SET state = 'gone', error = 'Eintrag nicht mehr vorhanden/veröffentlicht' WHERE id = ?")->execute([$pid]);
            } elseif (vg_is_nsfw((string)$cur['title'] . ' ' . (string)$cur['body'] . ' ' . (string)($cur['raw'] ?? '') . ' ' . $p['title'] . ' ' . $p['body'])) {
                $db->prepare("UPDATE vrcg_posts SET state = 'skipped', body = '' WHERE id = ?")->execute([$pid]);
            } else {
                // Platz belegen, BEVOR gesendet wird: „sending“ zählt zur Tagesgrenze; bei unklarem Ausgang (Zeitüberschreitung) nie doppelt senden
                $claim = $db->prepare("UPDATE vrcg_posts SET state = 'sending', attempts = attempts + 1, sent_at = ?, title = ?, body = ? WHERE id = ? AND state = 'queued'");
                $title = mb_substr((string)$cur['title'], 0, 120); $body = mb_substr((string)$cur['body'], 0, 1500);
                $claim->execute([vg_now(), $title, $body, $pid]);
                if ($claim->rowCount() === 1) {
                    $writes++;
                    try {
                        $res = vg_api('POST', '/groups/' . rawurlencode($gid) . '/posts', [], ['title' => $title, 'text' => $body !== '' ? $body : $title, 'visibility' => 'group', 'sendNotification' => false]);
                        $db->prepare("UPDATE vrcg_posts SET state = 'sent', sent_at = ?, vrc_post_id = ?, error = '' WHERE id = ?")->execute([vg_now(), mb_substr((string)($res['id'] ?? ''), 0, 80), $pid]);
                        log_record('nexus', 'VRChat-Gruppe: Beitrag gesendet', ['actor' => 'Gruppenkonto', 'target' => $p['src'] . ' ' . $p['ref'], 'detail' => $title], false);
                        $sent++;
                    } catch (VgError $x) {   // VRChat hat sicher NICHT angenommen (Antwort mit Fehlercode, Budget, Rückzug, Sitzung) → zurück in die Warteschlange
                        $tries = (int)$p['attempts'] + 1;
                        $db->prepare("UPDATE vrcg_posts SET state = ?, sent_at = 0, error = ? WHERE id = ?")->execute([$tries >= 3 && !($x instanceof VgBackoff) ? 'error' : 'queued', mb_substr($x->getMessage(), 0, 200), $pid]);
                        throw $x;
                    } catch (Throwable $x) {   // Ausgang unklar (Netz/Zeitüberschreitung) → bleibt „sending“, wird nie automatisch wiederholt
                        $db->prepare("UPDATE vrcg_posts SET error = ? WHERE id = ?")->execute(['Zustellung unklar – bitte in VRChat prüfen: ' . mb_substr($x->getMessage(), 0, 150), $pid]);
                        throw $x;
                    }
                }
            }
        } else $st->closeCursor();
    }
    return $queued . ' neu eingereiht, ' . $sent . ' gesendet' . ($skipped ? ', ' . $skipped . ' übersprungen (18+)' : '');
}

function vg_post_rows(int $limit = 20): array {
    return vg_db()->query('SELECT * FROM vrcg_posts ORDER BY id DESC LIMIT ' . (int)$limit)->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Moderation von Hand (Zentrale)

const VG_MOD_ACTIONS = ['accept' => 'Beitritt annehmen', 'reject' => 'Beitritt ablehnen', 'kick' => 'aus der Gruppe entfernen', 'ban' => 'bannen', 'unban' => 'Bann aufheben'];

/**
 * Einmal-Schlüssel je Knopf (serverseitig in der Sitzung): gilt nur für genau diese Aktion + dieses Ziel + diese Person, 15 Minuten, einmal.
 * Ersetzt ein bloßes „confirm=1“ – ein fremdes oder wiederholtes Formular löst nichts aus.
 */
function vg_mod_token(?array $u, string $act, string $target): string {
    if (session_status() !== PHP_SESSION_ACTIVE || !$u) return '';
    $l = array_filter((array)($_SESSION['vg_tok'] ?? []), fn($x) => is_array($x) && (int)($x['exp'] ?? 0) > vg_now());
    if (count($l) > 300) $l = array_slice($l, -300, null, true);
    $t = bin2hex(random_bytes(16));
    $l[$t] = ['a' => $act, 't' => $target, 'u' => (int)$u['id'], 'exp' => vg_now() + 900];
    $_SESSION['vg_tok'] = $l;
    return $t;
}
function vg_mod_token_take(?array $u, string $act, string $target, string $token): bool {
    $x = $_SESSION['vg_tok'][$token] ?? null;
    if ($token === '' || !preg_match('/^[0-9a-f]{32}$/', $token) || !is_array($x)) return false;
    unset($_SESSION['vg_tok'][$token]);   // genau einmal
    return $u && $x['a'] === $act && $x['t'] === $target && (int)$x['u'] === (int)$u['id'] && (int)$x['exp'] > vg_now();
}

/** 18+-Gruppe: Annehmen (auch von Hand, auch durch die Besitzerin) nur mit „Verified 18+“ und nie bei Not-Aus. → Grund oder null */
function vg_accept_block(string $vid): ?string {
    if (empty(vg_conf()['adult_group'])) return null;
    if (vg_panic()) return '18+-Gruppe: bei Not-Aus wird niemand angenommen.';
    try {
        require_once __DIR__ . '/nexusacct.php';
        $nx = nx_account($vid);
        if ($nx && nx_verified18($nx)) return null;
    } catch (Throwable $e) { /* nicht prüfbar = nein */ }
    return '18+-Gruppe: kein „Verified 18+“ – Annehmen nicht möglich (auch nicht von Hand).';
}

/** Konten, die über das Gruppenkonto nie abgelehnt, entfernt oder gebannt werden: Gruppenkonto, Gruppenbesitzer, Besitzerin, Team mit vrcgroup.* */
function vg_protected_why(string $target): ?string {
    $a = vg_account(); $t = strtolower($target);
    if ($a && strtolower((string)$a['vrc_id']) === $t) return 'das Gruppenkonto selbst';
    if ($a && strtolower((string)($a['group']['ownerId'] ?? '')) === $t) return 'der Gruppenbesitzer';
    try {
        $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE vrc_id = ?'); $st->execute([$target]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $uid) {
            $su = user_load((int)$uid);
            if (!$su) continue;
            if (vg_is_owner($su)) return 'das Hauptkonto der Besitzerin';
            if (array_intersect([VG_PERM_MOD, VG_PERM_BAN], (array)($su['permissions'] ?? []))) return 'ein Teammitglied mit Gruppen-Rechten';
        }
    } catch (Throwable $e) { return 'nicht prüfbar'; }
    return null;
}

/** Steht die ID in der zuletzt geladenen Mitgliederliste bzw. bei den Beitrittsanfragen dieser Gruppe? */
function vg_known_member(string $vid): bool { return in_array($vid, array_column((array)(vg_mod_cache()['members'] ?? []), 'id'), true); }
function vg_known_requester(string $vid): bool {
    $st = vg_db()->prepare('SELECT COUNT(*) FROM vrcg_requests WHERE group_id = ? AND vrc_user = ?'); $st->execute([(string)vg_conf()['group_id'], $vid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n > 0;
}

/** Eine Aktion über das Gruppenkonto. Rechte: annehmen/ablehnen/entfernen = Besitzerin oder vrcgroup.moderate; bannen/entbannen = Besitzerin oder vrcgroup.ban. */
function vg_mod_action(?array $u, string $act, string $target, string $token): string {
    vg_web_only($u);
    if (!isset(VG_MOD_ACTIONS[$act])) throw new VgError('Unbekannte Aktion.');
    $ban = in_array($act, ['ban', 'unban'], true);
    if ($ban ? !vg_can_ban($u) : !vg_can_moderate($u)) {
        log_record('nexus', 'VRChat-Gruppe: Aktion verweigert', ['actor' => (string)($u['username'] ?? ''), 'actor_id' => (int)($u['id'] ?? 0), 'target' => $act . ' ' . $target, 'result' => 'abgelehnt', 'level' => 'warn']);
        throw new VgError($ban ? 'Bannen und Entbannen nur Besitzerin oder Recht „' . VG_PERM_BAN . '“.' : 'Dafür fehlt das Recht „' . VG_PERM_MOD . '“.');
    }
    if (!vg_mod_token_take($u, $act, $target, $token)) throw new VgError('Bitte die Aktion über den Knopf bestätigen (Formular abgelaufen oder schon benutzt – Seite neu laden).');
    if (!preg_match(VG_USER_RX, $target)) throw new VgError('Ungültige VRChat-ID.');
    if (($why = vg_pause_reason()) !== null) throw new VgError($why);
    $gid = (string)vg_conf()['group_id'];
    if (in_array($act, ['kick', 'ban', 'reject'], true) && ($p = vg_protected_why($target)) !== null) throw new VgError('Dieses Konto ist geschützt (' . $p . ').');
    if ($act === 'accept' && ($b = vg_accept_block($target)) !== null) {
        log_record('nexus', 'VRChat-Gruppe: Annehmen verweigert (18+)', ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id'], 'target' => $target, 'result' => 'abgelehnt', 'level' => 'warn']);
        throw new VgError($b);
    }
    if ($act === 'kick' && !vg_known_member($target)) throw new VgError('Nur Personen aus der geladenen Mitgliederliste können entfernt werden – bitte die Liste neu laden.');
    if ($act === 'ban' && !vg_is_owner($u) && !vg_known_member($target) && !vg_known_requester($target)) throw new VgError('Bannen nur für Mitglieder oder Anfragende dieser Gruppe (andere nur durch die Besitzerin).');
    $g = rawurlencode($gid); $t = rawurlencode($target);
    switch ($act) {
        case 'accept': case 'reject': vg_api('PUT', "/groups/$g/requests/$t", [], ['action' => $act], 'manual'); break;
        case 'kick':  vg_api('DELETE', "/groups/$g/members/$t", [], null, 'manual'); break;
        case 'ban':   vg_api('POST', "/groups/$g/bans", [], ['userId' => $target], 'manual'); break;
        case 'unban': vg_api('DELETE', "/groups/$g/bans/$t", [], null, 'manual'); break;
    }
    if (in_array($act, ['accept', 'reject'], true))
        vg_db()->prepare('UPDATE vrcg_requests SET state = ?, decided_by = ?, decided_at = ? WHERE group_id = ? AND vrc_user = ?')
               ->execute([$act === 'accept' ? 'accepted' : 'rejected', mb_substr((string)$u['username'], 0, 60), vg_now(), $gid, $target]);
    log_record('nexus', 'VRChat-Gruppe: ' . VG_MOD_ACTIONS[$act], ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id'], 'target' => $target, 'detail' => 'über das Gruppenkonto', 'level' => $ban ? 'warn' : 'info']);
    return 'Erledigt: ' . VG_MOD_ACTIONS[$act] . ' (' . $target . ').';
}

/** Listen für die Moderation neu laden (Mitglieder, Banne, Gruppen-Protokoll) – auf Knopfdruck, zwischengespeichert */
function vg_mod_refresh(?array $u): string {
    vg_web_only($u);
    if (!vg_can_moderate($u) && !vg_can_ban($u)) throw new VgError('Dafür fehlt das Recht „' . VG_PERM_MOD . '“.');
    $gid = rawurlencode((string)vg_conf()['group_id']);
    $slim = fn($m) => ['id' => (string)($m['userId'] ?? ($m['user']['id'] ?? '')), 'name' => mb_substr((string)($m['user']['displayName'] ?? ''), 0, 60),
                       'joined' => (string)($m['joinedAt'] ?? ($m['bannedAt'] ?? ($m['createdAt'] ?? '')))];
    $cache = ['ts' => vg_now(), 'members' => [], 'bans' => [], 'audit' => [], 'audit_err' => ''];
    foreach ((array)vg_api('GET', "/groups/$gid/members", ['n' => 50, 'offset' => 0], null, 'manual') as $m) if (is_array($m)) $cache['members'][] = $slim($m);
    foreach ((array)vg_api('GET', "/groups/$gid/bans", ['n' => 50, 'offset' => 0], null, 'manual') as $m) if (is_array($m)) $cache['bans'][] = $slim($m);
    try {
        $al = vg_api('GET', "/groups/$gid/auditLogs", ['n' => 25, 'offset' => 0], null, 'manual');
        foreach ((array)($al['results'] ?? []) as $l) if (is_array($l)) $cache['audit'][] = ['at' => (string)($l['created_at'] ?? ($l['createdAt'] ?? '')), 'type' => mb_substr((string)($l['eventType'] ?? ''), 0, 60),
            'actor' => mb_substr((string)($l['actorDisplayName'] ?? ''), 0, 60), 'text' => mb_substr((string)($l['description'] ?? ''), 0, 200)];
    } catch (VgBackoff | VgExpired $e) { throw $e; } catch (VgError $e) { $cache['audit_err'] = $e->getMessage(); }
    vg_kv_set('modcache', json_encode($cache, JSON_UNESCAPED_UNICODE));
    log_event('nexus', 'VRChat-Gruppe: Listen neu geladen', ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id']]);
    return count($cache['members']) . ' Mitglieder, ' . count($cache['bans']) . ' Banne geladen.';
}
function vg_mod_cache(): array { $c = json_decode(vg_kv('modcache', '{}'), true); return is_array($c) ? $c : []; }

function vg_request_rows(string $state = 'pending'): array {
    $st = vg_db()->prepare('SELECT * FROM vrcg_requests WHERE group_id = ? AND state = ? ORDER BY requested_at');
    $st->execute([(string)vg_conf()['group_id'], $state]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
