<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.6 GhostNode-Bann (Besitzerin, 2026-12-04): EIN Bann je Person über alle Dienste – eigene Umsetzung.
 *
 * Ein Bann gehört zu einer Person und hat verknüpfte Konten (ban_links):
 *   user    = GhostID (Konto-Nummer)            alt = Zweitkonto, von der Verwaltung verknüpft (= Bann-Umgehung → dauerhaft)
 *   discord = Discord-ID (vom Konto automatisch)         vrc = VRChat-/Nexus-ID (usr_…)
 * Arten: dauerhaft („perm“) oder zeitlich begrenzt („temp“: 1 h, 24 h, 3 d, 7 d, 30 d oder eigenes Ende). Die vier Null-Toleranz-Gründe
 * sind immer dauerhaft; wird ein Zweitkonto als Umgehung verknüpft, wird eine Sperre dauerhaft. Temporäre Sperren laufen von selbst ab
 * (Aufgabe „bans“ + Prüfung beim Login).
 *
 * Wirkung (ban_apply_link) – nie wird etwas gelöscht, was die Person zurückbekommen soll:
 *   Webseite: users.active = 0, alle Sitzungen beendet; OAuth-/OIDC-Tokens („Mit GhostID anmelden“) widerrufen; eigene API-Schlüssel
 *   und App-Tokens bleiben gespeichert, sind aber über active = 0 gesperrt (wa_auth, nc_auth); offene Voice-Tokens geschlossen;
 *   Mailcow/Panel folgen active = 0 beim nächsten Abgleich (gesperrt, nicht gelöscht); Fediverse-Profil der Webseite aus.
 *   Nexus: nexus_accounts.banned = 1 (auch wenn es das Konto noch nicht gibt), 18+ aus, Geräte-Tokens entfernt.
 *   Discord: Auftrag „ban“ an den Bot (botlink_call, Warteschlange ban_jobs mit Wiederholung).
 *   Mastodon: Auftrag „suspend“ mit Löschdatum für das Root-Script (tools/bans.php export|ack, Block „gn-bann“ → mstdn_account_suspend
 *   SUB GRUND YYYY-MM-DD|nie). Dauerhafter Bann: Datum = „dauerhaft seit“ + Frist (Vorgabe 30 Tage, 0 = nie); zeitliche Sperre: immer „nie“.
 *   Gelöscht wird in Mastodon vom Mastodon-Block selbst (mstdn_account_delete_due), wenn das Datum erreicht ist. Ändert sich das Datum
 *   (Frist geändert, Sperre dauerhaft geworden), wird „suspend“ mit dem neuen Datum erneut geschickt – der Hook aktualisiert nur das Datum.
 * Aufheben stellt alles wieder her (active, Nexus, Discord-Unban, Mastodon-Entsperren) – außer Beweisen (Bann-Protokoll, Notizen)
 * und widerrufenen Tokens (die Person meldet sich neu an). Geschützt: Besitzerin, man selbst, Admins nur durch Admins.
 * Jeder Schritt steht im Bann-Protokoll (ban_log), im Ereignis-Log und – bei Personen als Auslöser – im Audit-Log (inc/core/logs.php).
 */
require_once __DIR__ . '/../core/logs.php';

final class BanError extends RuntimeException {}

/** Null-Toleranz-Gründe: immer dauerhaft */
const BAN_ZERO_TOLERANCE = [   // Besitzerin, 2026-12-04
    'discrimination' => 'Diskriminierung',
    'extremism'      => 'Extremismus (in jeder Form)',
    'minors'         => 'Sexualisierung von Minderjährigen',
    'fraud'          => 'Betrug/Scam',
];
const BAN_CATEGORIES = BAN_ZERO_TOLERANCE + [
    'harassment' => 'Belästigung',
    'threats'    => 'Bedrohung oder Gewaltandrohung',
    'doxxing'    => 'Doxxing oder Erpressung',
    'spam'       => 'Spam',
    'evasion'    => 'Bann-Umgehung',
    'rules'      => 'Wiederholte Regelverstöße',
    'other'      => 'Sonstiges',
];
const BAN_PRESETS = ['1h' => [3600, '1 Stunde'], '24h' => [86400, '24 Stunden'], '3d' => [259200, '3 Tage'], '7d' => [604800, '7 Tage'], '30d' => [2592000, '30 Tage']];
const BAN_LINK_KINDS = ['user' => 'GhostID', 'alt' => 'Zweitkonto (Webseite)', 'discord' => 'Discord-ID', 'vrc' => 'VRChat-/Nexus-ID'];
const BAN_APPEAL_DAYS = 30;
const BAN_JOB_MANUAL = -2;            // Auftrag angehalten: „manuell nötig“ (Grund in err), in der Zentrale „erneut versuchen“
const BAN_JOB_GIVE_UP = 7 * 86400;    // allgemeine Fehler: Wiederholung bis 7 Tage, dann „manuell nötig“

function ban_now(): int { return (int)($GLOBALS['__ban_now'] ?? time()); }

/** Mastodon-Löschfrist in Tagen (nur dauerhafte Banne; 0 = nie automatisch löschen) */
function ban_mstdn_days(): int { return max(0, min(3650, (int)setting('ban_mstdn_delete_days', '30'))); }

function ban_get(int $id): ?array {
    $st = site_db()->prepare('SELECT * FROM bans WHERE id = ?'); $st->execute([$id]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    return $b ?: null;
}
function ban_links(int $id): array {
    $st = site_db()->prepare('SELECT * FROM ban_links WHERE ban_id = ? ORDER BY id'); $st->execute([$id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function ban_log_rows(int $id): array {
    $st = site_db()->prepare('SELECT * FROM ban_log WHERE ban_id = ? ORDER BY id DESC'); $st->execute([$id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Aktiver Bann, der diesen Wert (Art + Wert) abdeckt – Webseiten-Konten zählen als user ODER alt */
function ban_active_for(string $kind, string $value, int $exceptBan = 0): ?array {
    $kinds = in_array($kind, ['user', 'alt'], true) ? ['user', 'alt'] : [$kind];
    $st = site_db()->prepare("SELECT b.* FROM bans b JOIN ban_links l ON l.ban_id = b.id WHERE b.state = 'active' AND l.kind IN ('" . implode("','", $kinds) . "') AND l.value = ? AND b.id <> ? ORDER BY b.id DESC LIMIT 1");
    $st->execute([$value, $exceptBan]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    return $b ?: null;
}
function ban_active_for_user(int $uid): ?array { return $uid > 0 ? ban_active_for('user', (string)$uid) : null; }
function ban_user_banned(int $uid): bool { return ban_active_for_user($uid) !== null; }

function ban_log_add(int $banId, ?array $actor, string $action, string $detail = ''): void {
    site_db()->prepare('INSERT INTO ban_log (ban_id, ts, actor_id, actor, action, detail) VALUES (?, ?, ?, ?, ?, ?)')
             ->execute([$banId, ban_now(), $actor['id'] ?? null, mb_substr((string)($actor['username'] ?? 'System'), 0, 60), mb_substr($action, 0, 120), mb_substr(log_scrub($detail, 600), 0, 600)]);
}
/** Bann-Protokoll + Ereignis-Log + Audit-Log (Audit nur bei einer Person als Auslöser) */
function ban_record(int $banId, ?array $actor, string $action, string $target, string $detail = '', string $level = 'warn'): void {
    ban_log_add($banId, $actor, $action, $detail);
    log_record('bann', $action, ['actor_id' => $actor['id'] ?? null, 'actor' => (string)($actor['username'] ?? 'System'), 'target' => $target, 'detail' => $detail, 'level' => $level], !empty($actor['id']));
}

function ban_target_label(array $b): string { return 'Bann #' . (int)$b['id'] . ($b['label'] !== '' ? ' (' . $b['label'] . ')' : ''); }

// ---------------------------------------------------------------- Schutz

/** Darf $actor diese GhostID bannen/verknüpfen? Wirft BanError. */
function ban_guard_user(array $actor, int $uid): array {
    $t = user_load($uid);
    if (!$t) throw new BanError('Konto #' . $uid . ' gibt es nicht.');
    if ((int)$actor['id'] === $uid) throw new BanError('Du kannst dich nicht selbst bannen.');
    $owner = auth_account();
    if ($owner && (int)$owner['id'] === $uid) throw new BanError('Die Besitzerin kann nicht gebannt werden.');
    if (!empty($t['role_is_system']) && empty($actor['role_is_system'])) throw new BanError('Administratoren kann nur ein Administrator bannen.');
    return $t;
}
function ban_guard_actor(?array $actor): array {
    if (!$actor || empty($actor['id'])) throw new BanError('Bitte anmelden.');
    if (!in_array('bans.manage', (array)($actor['permissions'] ?? []), true)) throw new BanError('Dafür fehlt das Recht „bans.manage“.');
    return $actor;
}
/** GhostID aus „Name“, „@Name“, „#12“ oder „12“ */
function ban_resolve_user(string $who): int {
    $who = trim($who);
    if ($who === '') return 0;
    if (preg_match('/^#?(\d{1,12})$/', $who, $m)) return user_load((int)$m[1]) ? (int)$m[1] : 0;
    $st = site_db()->prepare('SELECT id FROM users WHERE username = ? COLLATE NOCASE'); $st->execute([ltrim($who, '@')]);
    return (int)$st->fetchColumn();
}
function ban_norm_link(string $kind, string $value): string {
    $value = trim($value);
    if ($kind === 'discord') { if (!preg_match('/^\d{15,22}$/', $value)) throw new BanError('Discord-ID: 15–22 Ziffern.'); return $value; }
    if ($kind === 'vrc') { if (!preg_match('/^usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value)) throw new BanError('VRChat-ID im Format usr_… (36 Zeichen nach usr_).'); return $value; }
    if (in_array($kind, ['user', 'alt'], true)) { $uid = ban_resolve_user($value); if ($uid <= 0) throw new BanError('Konto „' . mb_substr($value, 0, 40) . '“ nicht gefunden.'); return (string)$uid; }
    throw new BanError('Unbekannte Art der Verknüpfung.');
}

/** Ende aus Vorgabe („1h“ …) oder eigenem Datum (Y-m-d bzw. Y-m-d\TH:i, lokale Zeit) → Zeitstempel */
function ban_end_from(string $preset, string $until, int $from): int {
    if (isset(BAN_PRESETS[$preset])) return $from + BAN_PRESETS[$preset][0];
    $until = trim($until);
    if ($until !== '' && preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2})?$/', $until)) {
        $t = strtotime(strlen($until) === 10 ? $until . ' 23:59' : str_replace('T', ' ', $until));
        if ($t === false || $t <= ban_now()) throw new BanError('Das Ende muss in der Zukunft liegen.');
        if ($t > ban_now() + 5 * 365 * 86400) throw new BanError('Höchstens 5 Jahre – sonst bitte dauerhaft bannen.');
        return $t;
    }
    throw new BanError('Bitte eine Dauer wählen oder ein Ende angeben.');
}

// ---------------------------------------------------------------- Aufträge (Discord, Mastodon)

function ban_job_add(int $banId, string $target, string $action, string $ref, array $payload = [], int $due = 0): void {
    $now = ban_now();
    // Gegenläufige offene Aufträge für dasselbe Ziel schließen (z. B. „unsuspend“ nach „suspend“, das noch nicht lief)
    $cancel = ['suspend' => ['unsuspend'], 'unsuspend' => ['suspend'], 'ban' => ['unban'], 'unban' => ['ban']][$action] ?? [];
    if ($cancel) site_db()->prepare("UPDATE ban_jobs SET done = ?, err = 'überholt' WHERE done IN (0, -2) AND target = ? AND ref = ? AND action IN ('" . implode("','", $cancel) . "')")->execute([$now, $target, $ref]);
    site_db()->prepare('INSERT INTO ban_jobs (ban_id, target, action, ref, payload, due, created) VALUES (?, ?, ?, ?, ?, ?, ?)')
             ->execute([$banId, $target, $action, $ref, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $due ?: $now, $now]);
}
/** Mastodon-Löschzeitpunkt eines Banns (0 = nie): nur dauerhaft, ab perm_since + Frist */
/** Löschdatum für den Mastodon-Hook: YYYY-MM-DD oder „nie“ */
function ban_mstdn_delete_date(int $at): string { return $at > 0 ? date('Y-m-d', $at) : 'nie'; }
function ban_mstdn_delete_at(array $b): int {
    $d = ban_mstdn_days();
    return ($b['kind'] === 'perm' && $d > 0) ? (int)$b['perm_since'] + $d * 86400 : 0;
}
/** Mastodon eingerichtet? (das Root-Script legt die Dienst-App an – Einstellung mastodon_oidc_client). Ohne Mastodon keine Aufträge;
 *  ein später eingerichtetes Mastodon kennt gebannte Konten nicht, die SSO-Anmeldung verweigert ihnen aber oidc_user_allowed(). */
function ban_mstdn_on(): bool { return setting('mastodon_oidc_client', '') !== ''; }
function ban_mstdn_suspend(array $b, int $uid): void {
    if (!ban_mstdn_on()) return;
    // ein noch offener älterer „suspend“ für dasselbe Konto wird durch den neuen (mit aktuellem Löschdatum) ersetzt
    site_db()->prepare("UPDATE ban_jobs SET done = ?, err = 'überholt' WHERE done IN (0, -2) AND target = 'mastodon' AND action = 'suspend' AND ref = ?")->execute([ban_now(), (string)$uid]);
    ban_job_add((int)$b['id'], 'mastodon', 'suspend', (string)$uid, ['reason' => ban_short_reason($b), 'delete_at' => ban_mstdn_delete_at($b)]);
}
function ban_short_reason(array $b): string {
    return mb_substr('GhostNode: ' . (BAN_CATEGORIES[$b['category']] ?? 'Bann') . ($b['kind'] === 'temp' ? ' (bis ' . date('d.m.Y H:i', (int)$b['end_at']) . ')' : ''), 0, 200);
}

// ---------------------------------------------------------------- Partner-Verbindungen (Fernsteuerung)

/**
 * Beim Bann: offene Partner-Links (toy_links, App) und Fernsteuer-Freigaben (g18_remote_grant, Webseite) der Person in beiden Rollen beenden und
 * die empfangende Seite stoppen. $cid = 'gn_<Konto>' oder VRChat-ID; vor dem Löschen der Nexus-Geräte aufrufen (sie gehören zu den Kennungen).
 * Wird beim Aufheben nicht wiederhergestellt. Darf den Bann nie aufhalten. → Zahl beendeter Verbindungen
 * $only: nur diese Kennungen und keine Sperre (Lösen durch das Team) – sonst alle Kennungen der Person und Stopp-Vormerkung für ihre Geräte.
 */
function ban_end_remote(string $cid, ?array $only = null): int {
    $cid = strtolower(trim($cid)); $n = 0;
    $ids = $only ?? [$cid];
    if ($only === null) {
        try { require_once __DIR__ . '/nexuscomm.php'; $ids = nc_person_ids($cid); }
        catch (Throwable $e) { error_log('ban_end_remote (Kennungen): ' . $e->getMessage()); }
        try { ban_stop_remember($ids); } catch (Throwable $e) { error_log('ban_end_remote (Vormerkung): ' . $e->getMessage()); }
    }
    try {
        require_once __DIR__ . '/nexuscomm.php';
        require_once __DIR__ . '/nexusplus.php';
        $db = nc_db(); $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT id, owner, partner FROM toy_links WHERE status IN ('active', 'paused') AND (LOWER(owner) IN ($in) OR LOWER(partner) IN ($in))");
        $st->execute(array_merge($ids, $ids));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $by = in_array(strtolower((string)$l['owner']), $ids, true) ? (string)$l['owner'] : (string)$l['partner'];
            $db->prepare("UPDATE toy_links SET status = 'ended', ended = ?, last_lv = 0 WHERE id = ?")->execute([time(), $l['id']]); $n++;
            try { nxp_toy_deliver($by, (string)$l['owner'], 'stop', []); } catch (Throwable $e) { /* nicht erreichbar – beendet ist beendet */ }
            nxp_toy_log((string)$l['id'], (string)$l['owner'], $by, 'end', 'durch eine Sperre beendet');
        }
    } catch (Throwable $e) { error_log('ban_end_remote (Partner-Links): ' . $e->getMessage()); }
    foreach ($ids as $id) if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $id, $m)) {
        try { require_once __DIR__ . '/ghost18remote.php'; $n += g18r_end_all((int)$m[1], 'Sperre'); }
        catch (Throwable $e) { error_log('ban_end_remote (Freigaben): ' . $e->getMessage()); }
    }
    return $n;
}

/** Wie lange ein beim Bann abgemeldetes Gerät beim Abholen noch „Stopp“ bekommt (Sekunden) */
const BAN_STOP_SECONDS = 900;
function ban_stop_schema(): PDO {
    require_once __DIR__ . '/nexusacct.php';
    $db = nx_db();
    static $done = [];
    if (!isset($done[spl_object_id($db)])) {
        $db->exec('CREATE TABLE IF NOT EXISTS nexus_ban_stops (token_hash TEXT PRIMARY KEY, vrc_id TEXT NOT NULL, expires INTEGER NOT NULL)');
        $done[spl_object_id($db)] = true;
    }
    return $db;
}
/** Geräte der Kennungen merken (nur Token-Hash, VRChat-ID, Ablauf) – vor dem Entfernen aufrufen */
function ban_stop_remember(array $ids): void {
    $db = ban_stop_schema();
    $db->prepare('DELETE FROM nexus_ban_stops WHERE expires < ?')->execute([ban_now()]);
    $uids = [];
    foreach ($ids as $id) if (preg_match('/^gn_([1-9][0-9]{0,9})$/', (string)$id, $m)) $uids[] = (int)$m[1];
    $where = 'LOWER(vrc_id) IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' . ($uids ? ' OR gn_uid IN (' . implode(',', $uids) . ')' : '');
    $st = $db->prepare('SELECT token_hash, vrc_id FROM nexus_devices WHERE ' . $where); $st->execute(array_values($ids));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $db->prepare('DELETE FROM nexus_ban_stops WHERE token_hash = ?')->execute([$d['token_hash']]);
        $db->prepare('INSERT INTO nexus_ban_stops (token_hash, vrc_id, expires) VALUES (?, ?, ?)')->execute([$d['token_hash'], strtolower((string)$d['vrc_id']), ban_now() + BAN_STOP_SECONDS]);
    }
}
/** VRChat-ID zu einem vorgemerkten Geräte-Token, solange die Frist läuft ('' sonst) */
function ban_stop_vid(string $token): string {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return '';
    $st = ban_stop_schema()->prepare('SELECT vrc_id FROM nexus_ban_stops WHERE token_hash = ? AND expires >= ?'); $st->execute([hash('sha256', $token), ban_now()]);
    $v = (string)$st->fetchColumn(); $st->closeCursor();
    return $v;
}
/** die einzige Nachricht für vorgemerkte Geräte: „Stopp“ an sich selbst (Format der App, toyremote.js v1) */
function ban_stop_msg(string $vid): string {
    return json_encode(['v' => 1, 'from' => $vid, 'to' => $vid, 'tok' => '', 'ts' => (int)round(microtime(true) * 1000), 'n' => bin2hex(random_bytes(10)), 'c' => 'stop', 'a' => new stdClass()], JSON_UNESCAPED_UNICODE);
}

// ---------------------------------------------------------------- Wirkung je Verknüpfung

function ban_apply_link(array $b, array $l): string {
    $db = site_db(); $v = (string)$l['value']; $prev = [];
    switch ($l['kind']) {
        case 'user': case 'alt':
            $uid = (int)$v;
            $st = $db->prepare('SELECT active FROM users WHERE id = ?'); $st->execute([$uid]);
            $was = $st->fetchColumn();
            if ($was === false) return 'Konto fehlt';
            $prev['active'] = (int)$was;
            $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$uid]);
            user_bump_sessions($uid);
            try { require_once __DIR__ . '/sozapi.php'; sozapi_user_changed($uid, 'ban'); } catch (Throwable $e) { /* GhostSocials-Meldung optional */ }
            $n = 0;
            try { require_once __DIR__ . '/oauth.php'; $n = oa_revoke_grants($uid); } catch (Throwable $e) { /* OAuth nie benutzt */ }
            try { require_once __DIR__ . '/mcpconn.php'; $n += mcc_revoke_user($uid); } catch (Throwable $e) { /* Claude-Konnektoren nie benutzt */ }
            try { require_once __DIR__ . '/voice.php'; vo_tokens_revoke_open($uid); } catch (Throwable $e) { /* Voice nie benutzt */ }
            try { require_once __DIR__ . '/voiceweb.php'; vw_tokens_revoke_open($uid); } catch (Throwable $e) { /* Sprachraum im Browser nie benutzt */ }   // laufende Sitzungen trennt die Brücke (voice/web/check)
            ban_end_remote('gn_' . $uid);   // Partner-Verbindungen beenden + Stopp (vor dem Entfernen der Geräte)
            try { require_once __DIR__ . '/vrchat.php'; vrc_nexus_revoke_gn($uid); } catch (Throwable $e) { /* Nexus nie benutzt */ }   // über GhostID verbundene Nexus-Geräte
            try { require_once __DIR__ . '/watchpet.php'; wp_revoke_user($uid); } catch (Throwable $e) { /* Furry Hub nie benutzt */ }   // ⌚ Uhr-Tokens (Fluffogotchi)
            try { require_once __DIR__ . '/me.php'; if (function_exists('me_ap_sync')) me_ap_sync($uid); } catch (Throwable $e) { /* Fediverse aus */ }
            try { require_once __DIR__ . '/admindev.php'; adm_revoke_user($uid, 'Bann'); } catch (Throwable $e) { /* Admin-App nie benutzt */ }   // Geräteschlüssel der Admin-App sofort weg
            ban_mstdn_suspend($b, $uid);
            $out = 'Konto #' . $uid . ' gesperrt, Sitzungen beendet' . ($n ? ', ' . $n . ' Anmelde-Freigabe(n) widerrufen' : '');
            break;
        case 'discord':
            ban_job_add((int)$b['id'], 'discord', 'ban', $v, ['reason' => ban_short_reason($b), 'until' => $b['kind'] === 'temp' ? (int)$b['end_at'] : 0]);
            $out = 'Discord-Bann eingereiht';
            break;
        case 'vrc':
            try {
                require_once __DIR__ . '/nexusacct.php';
                $nx = nx_db();
                $st = $nx->prepare('SELECT banned FROM nexus_accounts WHERE vrc_id = ?'); $st->execute([$v]);
                $was = $st->fetchColumn();
                $prev['banned'] = $was === false ? 0 : (int)$was;
                $prev['existed'] = $was !== false;
                if ($was === false) $nx->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, '', ?, 0, '', 0, 0, 0, 1)")->execute([$v, ban_now()]);
                else $nx->prepare('UPDATE nexus_accounts SET banned = 1, nsfw_on = 0 WHERE vrc_id = ?')->execute([$v]);
                ban_end_remote($v);
                $nx->prepare('DELETE FROM nexus_devices WHERE vrc_id = ?')->execute([$v]);
                $out = 'Nexus-Konto gesperrt, Geräte abgemeldet';
            } catch (Throwable $e) { $out = 'Nexus nicht verfügbar'; }
            break;
        default: return '';
    }
    $db->prepare('UPDATE ban_links SET prev = ? WHERE id = ?')->execute([json_encode($prev), (int)$l['id']]);
    return $out;
}

/** Wirkung zurücknehmen – nur, wenn kein anderer aktiver Bann denselben Wert abdeckt */
function ban_unapply_link(array $b, array $l): string {
    $db = site_db(); $v = (string)$l['value'];
    if (ban_active_for((string)$l['kind'], $v, (int)$b['id'])) return 'bleibt gesperrt (anderer Bann)';
    $prev = json_decode((string)$l['prev'], true) ?: [];
    switch ($l['kind']) {
        case 'user': case 'alt':
            $uid = (int)$v;
            $db->prepare('UPDATE users SET active = ? WHERE id = ?')->execute([array_key_exists('active', $prev) ? (int)$prev['active'] : 1, $uid]);
            try { require_once __DIR__ . '/sozapi.php'; sozapi_user_changed($uid, 'ban'); } catch (Throwable $e) { /* GhostSocials-Meldung optional */ }
            try { require_once __DIR__ . '/me.php'; if (function_exists('me_ap_sync')) me_ap_sync($uid); } catch (Throwable $e) { /* egal */ }
            if (ban_mstdn_on()) ban_job_add((int)$b['id'], 'mastodon', 'unsuspend', (string)$uid);
            return 'Konto #' . $uid . (array_key_exists('active', $prev) && !(int)$prev['active'] ? ' bleibt deaktiviert (war schon vorher aus)' : ' wieder aktiv');
        case 'discord':
            ban_job_add((int)$b['id'], 'discord', 'unban', $v, ['reason' => 'GhostNode: Bann aufgehoben']);
            return 'Discord-Entbannung eingereiht';
        case 'vrc':
            try {
                require_once __DIR__ . '/nexusacct.php';
                nx_db()->prepare('UPDATE nexus_accounts SET banned = ? WHERE vrc_id = ?')->execute([(int)($prev['banned'] ?? 0), $v]);
                return 'Nexus-Konto entsperrt';
            } catch (Throwable $e) { return 'Nexus nicht verfügbar'; }
    }
    return '';
}

// ---------------------------------------------------------------- Bann setzen, ändern, aufheben

/**
 * Bann anlegen. $in: who (Konto), label, category, reason (sieht die Person), note (intern), kind perm|temp, preset (1h…30d), until,
 * discord, vrc, alts (Text, mehrere durch Komma/Leerzeichen/Zeile). → Bann-Nummer
 */
function ban_create(?array $actor, array $in): int {
    $actor = ban_guard_actor($actor);
    $now = ban_now();
    $uid = ban_resolve_user((string)($in['who'] ?? ''));
    if (trim((string)($in['who'] ?? '')) !== '' && $uid <= 0) throw new BanError('Konto nicht gefunden.');
    $links = [];
    if ($uid > 0) { $t = ban_guard_user($actor, $uid); $links[] = ['user', (string)$uid]; if (!empty($t['discord_id'])) $links[] = ['discord', (string)$t['discord_id']]; }
    foreach (preg_split('/[\s,;]+/', trim((string)($in['alts'] ?? ''))) as $a) if ($a !== '') {
        $aid = (int)ban_norm_link('alt', $a);
        if ($aid === $uid) continue;
        $at = ban_guard_user($actor, $aid);
        $links[] = ['alt', (string)$aid];
        if (!empty($at['discord_id'])) $links[] = ['discord', (string)$at['discord_id']];
    }
    if (trim((string)($in['discord'] ?? '')) !== '') $links[] = ['discord', ban_norm_link('discord', (string)$in['discord'])];
    if (trim((string)($in['vrc'] ?? '')) !== '') {
        $vid = ban_norm_link('vrc', (string)$in['vrc']);
        require_once __DIR__ . '/nexuswarn.php';
        if (nw_is_owner($vid)) throw new BanError('Die Besitzerin kann nicht gebannt werden.');
        $links[] = ['vrc', $vid];
    }
    if (!$links) throw new BanError('Bitte mindestens ein Konto, eine Discord-ID oder eine VRChat-ID angeben.');
    foreach ($links as [$k, $v]) if (($o = ban_active_for($k, $v))) throw new BanError(BAN_LINK_KINDS[$k] . ' ist schon in Bann #' . (int)$o['id'] . ' – dort ändern oder verknüpfen.');
    $cat = isset(BAN_CATEGORIES[$in['category'] ?? '']) ? (string)$in['category'] : 'other';
    $reason = trim(mb_substr((string)($in['reason'] ?? ''), 0, 500));
    if (mb_strlen($reason) < 5) throw new BanError('Bitte einen Grund angeben (die Person sieht ihn).');
    $kind = ($in['kind'] ?? 'perm') === 'temp' ? 'temp' : 'perm';
    $forced = '';
    if ($kind === 'temp' && (isset(BAN_ZERO_TOLERANCE[$cat]) || $cat === 'evasion')) { $kind = 'perm'; $forced = isset(BAN_ZERO_TOLERANCE[$cat]) ? ' (Null-Toleranz – immer dauerhaft)' : ' (Bann-Umgehung – dauerhaft)'; }
    $end = $kind === 'temp' ? ban_end_from((string)($in['preset'] ?? ''), (string)($in['until'] ?? ''), $now) : 0;
    $label = trim(mb_substr((string)($in['label'] ?? ''), 0, 80));
    if ($label === '' && $uid > 0) $label = (string)(user_load($uid)['username'] ?? '');
    $db = site_db();
    $db->prepare('INSERT INTO bans (user_id, label, category, reason, note, kind, start_at, end_at, perm_since, state, created_by, created_name, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$uid ?: null, $label, $cat, $reason, trim(mb_substr((string)($in['note'] ?? ''), 0, 4000)), $kind, $now, $end, $kind === 'perm' ? $now : 0, 'active', (int)$actor['id'], (string)$actor['username'], $now, $now]);
    $id = (int)$db->lastInsertId();
    $b = ban_get($id);
    $done = [];
    $seen = [];
    foreach ($links as [$k, $v]) {
        if (isset($seen[$k . '|' . $v])) continue;
        $seen[$k . '|' . $v] = 1;
        $db->prepare('INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, ?, ?, ?)')->execute([$id, $k, $v, $now]);
        $l = ['id' => (int)$db->lastInsertId(), 'kind' => $k, 'value' => $v, 'prev' => ''];
        $done[] = ban_apply_link($b, $l);
    }
    ban_record($id, $actor, $kind === 'perm' ? 'Bann gesetzt (dauerhaft)' : 'Sperre gesetzt (bis ' . date('d.m.Y H:i', $end) . ')', ban_target_label($b),
        (BAN_CATEGORIES[$cat]) . $forced . ' · ' . implode(' · ', array_filter($done)));
    return $id;
}

/** Ändern: Grund/Notiz/Kategorie, Dauer (verlängern/verkürzen: preset oder until ab jetzt), dauerhaft machen ('make_perm' = 1) */
function ban_update(?array $actor, int $id, array $in): string {
    $actor = ban_guard_actor($actor);
    $b = ban_get($id);
    if (!$b || $b['state'] !== 'active') throw new BanError('Dieser Bann ist nicht (mehr) aktiv.');
    ban_guard_links($actor, $id);
    $now = ban_now(); $changes = [];
    $cat = isset(BAN_CATEGORIES[$in['category'] ?? '']) ? (string)$in['category'] : (string)$b['category'];
    $reason = array_key_exists('reason', $in) ? trim(mb_substr((string)$in['reason'], 0, 500)) : (string)$b['reason'];
    if (mb_strlen($reason) < 5) throw new BanError('Bitte einen Grund angeben (die Person sieht ihn).');
    $note = array_key_exists('note', $in) ? trim(mb_substr((string)$in['note'], 0, 4000)) : (string)$b['note'];
    $kind = (string)$b['kind']; $end = (int)$b['end_at']; $perm = (int)$b['perm_since'];
    if ($cat !== $b['category']) $changes[] = 'Grund-Art: ' . BAN_CATEGORIES[$cat];
    if ($reason !== $b['reason']) $changes[] = 'Grund geändert';
    if ($note !== $b['note']) $changes[] = 'Notiz geändert';
    $makePerm = !empty($in['make_perm']) || ($kind === 'temp' && (isset(BAN_ZERO_TOLERANCE[$cat]) || $cat === 'evasion'));
    if ($kind === 'temp' && $makePerm) { $kind = 'perm'; $end = 0; $perm = $now; $changes[] = 'jetzt dauerhaft'; }
    elseif ($kind === 'temp' && (($in['preset'] ?? '') !== '' || trim((string)($in['until'] ?? '')) !== '')) {
        $new = ban_end_from((string)($in['preset'] ?? ''), (string)($in['until'] ?? ''), $now);
        $changes[] = ($new > $end ? 'verlängert' : 'verkürzt') . ' bis ' . date('d.m.Y H:i', $new);
        $end = $new;
    }
    if (!$changes) return 'Nichts geändert.';
    site_db()->prepare('UPDATE bans SET category = ?, reason = ?, note = ?, kind = ?, end_at = ?, perm_since = ?, updated = ? WHERE id = ?')->execute([$cat, $reason, $note, $kind, $end, $perm, $now, $id]);
    $nb = ban_get($id);
    // Dienste über die neue Dauer informieren (Discord: Ende; Mastodon: Löschfrist beginnt erst, wenn der Bann dauerhaft wird)
    if ($kind !== $b['kind'] || $end !== (int)$b['end_at']) foreach (ban_links($id) as $l) {
        if (in_array($l['kind'], ['user', 'alt'], true)) ban_mstdn_suspend($nb, (int)$l['value']);
        if ($l['kind'] === 'discord') ban_job_add($id, 'discord', 'ban', (string)$l['value'], ['reason' => ban_short_reason($nb), 'until' => $kind === 'temp' ? $end : 0]);
    }
    ban_record($id, $actor, 'Bann geändert', ban_target_label($nb), implode(' · ', $changes));
    return 'Gespeichert: ' . implode(', ', $changes) . '.';
}
/** Schutz bei Änderungen: alle verknüpften Webseiten-Konten müssen für $actor bannbar sein (z. B. Admins nur durch Admins) */
function ban_guard_links(array $actor, int $id): void {
    foreach (ban_links($id) as $l) if (in_array($l['kind'], ['user', 'alt'], true) && user_load((int)$l['value'])) {
        $t = user_load((int)$l['value']);
        if (!empty($t['role_is_system']) && empty($actor['role_is_system'])) throw new BanError('Diesen Bann kann nur ein Administrator ändern.');
    }
}

/** Konto verknüpfen. Zweitkonto (alt) = Bann-Umgehung → Bann wird dauerhaft. */
function ban_link_add(?array $actor, int $id, string $kind, string $value): string {
    $actor = ban_guard_actor($actor);
    $b = ban_get($id);
    if (!$b || $b['state'] !== 'active') throw new BanError('Dieser Bann ist nicht (mehr) aktiv.');
    if ($kind === 'user') $kind = 'alt';   // weiteres GhostID = Zweitkonto
    if (!isset(BAN_LINK_KINDS[$kind])) throw new BanError('Unbekannte Art der Verknüpfung.');
    $v = ban_norm_link($kind, $value);
    if (in_array($kind, ['user', 'alt'], true)) ban_guard_user($actor, (int)$v);
    if ($kind === 'vrc') { require_once __DIR__ . '/nexuswarn.php'; if (nw_is_owner($v)) throw new BanError('Die Besitzerin kann nicht gebannt werden.'); }
    if (($o = ban_active_for($kind, $v))) throw new BanError('Schon in Bann #' . (int)$o['id'] . '.');
    $now = ban_now(); $msg = [];
    if ($kind === 'alt' && $b['kind'] === 'temp') {
        site_db()->prepare('UPDATE bans SET kind = ?, end_at = 0, perm_since = ?, updated = ? WHERE id = ?')->execute(['perm', $now, $now, $id]);
        $b = ban_get($id);
        foreach (ban_links($id) as $l) {
            if (in_array($l['kind'], ['user', 'alt'], true)) ban_mstdn_suspend($b, (int)$l['value']);
            if ($l['kind'] === 'discord') ban_job_add($id, 'discord', 'ban', (string)$l['value'], ['reason' => ban_short_reason($b), 'until' => 0]);
        }
        $msg[] = 'Bann-Umgehung: Sperre ist jetzt dauerhaft';
    }
    site_db()->prepare('INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, ?, ?, ?)')->execute([$id, $kind, $v, $now]);
    $l = ['id' => (int)site_db()->lastInsertId(), 'kind' => $kind, 'value' => $v, 'prev' => ''];
    $msg[] = ban_apply_link($b, $l);
    if ($kind === 'alt') { $t = user_load((int)$v); if ($t && !empty($t['discord_id']) && !ban_active_for('discord', (string)$t['discord_id'])) { site_db()->prepare('INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, ?, ?, ?)')->execute([$id, 'discord', (string)$t['discord_id'], $now]); $msg[] = ban_apply_link($b, ['id' => (int)site_db()->lastInsertId(), 'kind' => 'discord', 'value' => (string)$t['discord_id'], 'prev' => '']); } }
    ban_record($id, $actor, $kind === 'alt' ? 'Bann-Umgehung: Zweitkonto verknüpft' : 'Konto verknüpft', ban_target_label($b), BAN_LINK_KINDS[$kind] . ' · ' . implode(' · ', $msg));
    return implode(' · ', $msg) . '.';
}

/** Verknüpfung lösen (Wirkung zurück, wenn kein anderer Bann greift); der Bann selbst bleibt */
function ban_link_remove(?array $actor, int $id, int $linkId): string {
    $actor = ban_guard_actor($actor);
    $b = ban_get($id);
    if (!$b) throw new BanError('Bann nicht gefunden.');
    ban_guard_links($actor, $id);
    $st = site_db()->prepare('SELECT * FROM ban_links WHERE id = ? AND ban_id = ?'); $st->execute([$linkId, $id]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    if (!$l) throw new BanError('Verknüpfung nicht gefunden.');
    if (count(ban_links($id)) <= 1) throw new BanError('Die letzte Verknüpfung kann nicht gelöst werden – bitte den Bann aufheben.');
    $msg = $b['state'] === 'active' ? ban_unapply_link($b, $l) : '';
    site_db()->prepare('DELETE FROM ban_links WHERE id = ?')->execute([$linkId]);
    ban_record($id, $actor, 'Verknüpfung gelöst', ban_target_label($b), BAN_LINK_KINDS[$l['kind']] . ' ' . ($l['kind'] === 'discord' || $l['kind'] === 'vrc' ? mb_substr((string)$l['value'], 0, 8) . '…' : '#' . $l['value']) . ($msg ? ' · ' . $msg : ''));
    return 'Verknüpfung gelöst' . ($msg ? ' – ' . $msg : '') . '.';
}

/** Aufheben (Person oder System beim Ablauf): alles zurück außer Beweisen */
function ban_lift(?array $actor, int $id, string $why, bool $expired = false): string {
    if (!$expired) $actor = ban_guard_actor($actor);
    $b = ban_get($id);
    if (!$b || $b['state'] !== 'active') throw new BanError('Dieser Bann ist nicht (mehr) aktiv.');
    if (!$expired) ban_guard_links($actor, $id);
    $why = trim(mb_substr($why, 0, 300));
    if (!$expired && mb_strlen($why) < 3) throw new BanError('Bitte kurz angeben, warum der Bann aufgehoben wird.');
    $now = ban_now();
    site_db()->prepare('UPDATE bans SET state = ?, lifted_at = ?, lifted_name = ?, lift_reason = ?, updated = ? WHERE id = ?')
             ->execute([$expired ? 'expired' : 'lifted', $now, $expired ? 'System' : (string)$actor['username'], $expired ? 'abgelaufen' : $why, $now, $id]);
    $done = [];
    foreach (ban_links($id) as $l) $done[] = ban_unapply_link($b, $l);
    ban_record($id, $expired ? null : $actor, $expired ? 'Sperre abgelaufen' : 'Bann aufgehoben', ban_target_label($b), ($expired ? '' : $why . ' · ') . implode(' · ', array_filter($done)), 'info');
    return ($expired ? 'Sperre abgelaufen' : 'Bann aufgehoben') . ': ' . implode(' · ', array_filter($done)) . '.';
}

/** Abgelaufene zeitliche Sperren aufheben (Aufgabe + beim Login). $uid: nur Banne dieses Kontos. → Anzahl */
function ban_expire_due(int $uid = 0): int {
    $sql = "SELECT b.id FROM bans b WHERE b.state = 'active' AND b.kind = 'temp' AND b.end_at > 0 AND b.end_at <= ?";
    $args = [ban_now()];
    if ($uid > 0) { $sql .= " AND EXISTS (SELECT 1 FROM ban_links l WHERE l.ban_id = b.id AND l.kind IN ('user','alt') AND l.value = ?)"; $args[] = (string)$uid; }
    $st = site_db()->prepare($sql); $st->execute($args);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) { try { ban_lift(null, (int)$id, '', true); $n++; } catch (Throwable $e) { /* nächster Lauf */ } }
    return $n;
}

/**
 * Prüfung beim Login (Passwort war richtig, Konto ist aus): abgelaufene Sperre sofort aufheben; sonst den Bann für bann.php merken.
 * → true, wenn das Konto jetzt wieder aktiv ist.
 */
function ban_login_check(int $uid): bool {
    try {
        if (ban_expire_due($uid) > 0) { $st = site_db()->prepare('SELECT active FROM users WHERE id = ?'); $st->execute([$uid]); return (int)$st->fetchColumn() === 1; }
        $b = ban_active_for_user($uid);
        if ($b && session_status() === PHP_SESSION_ACTIVE) $_SESSION['ban_view'] = ['ban' => (int)$b['id'], 'uid' => $uid, 't' => time()];
    } catch (Throwable $e) { /* Tabelle fehlt */ }
    return false;
}

/** Was die Person sehen darf (bann.php): Art, Grund, Ende, Einspruch – nie Notizen, nie wer gebannt hat */
function ban_public(array $b): array {
    $canAppeal = $b['state'] === 'active' && $b['appeal_state'] === '' && ban_now() - (int)$b['start_at'] <= BAN_APPEAL_DAYS * 86400;
    return ['id' => (int)$b['id'], 'kind' => (string)$b['kind'], 'category' => BAN_CATEGORIES[$b['category']] ?? 'Sonstiges', 'zero' => isset(BAN_ZERO_TOLERANCE[$b['category']]),
            'reason' => (string)$b['reason'], 'start' => (int)$b['start_at'], 'end' => (int)$b['end_at'], 'state' => (string)$b['state'],
            'appeal_state' => (string)$b['appeal_state'], 'appeal_answer' => (string)$b['appeal_answer'], 'can_appeal' => $canAppeal];
}

/** Einspruch der Person (einmal, innerhalb von BAN_APPEAL_DAYS Tagen) */
function ban_appeal(int $banId, int $uid, string $text): string {
    $b = ban_get($banId);
    if (!$b || !ban_active_for_user($uid) || (int)ban_active_for_user($uid)['id'] !== $banId) throw new BanError('Kein aktiver Bann gefunden.');
    if (!ban_public($b)['can_appeal']) throw new BanError('Ein Einspruch ist hier nicht (mehr) möglich.');
    $text = trim(mb_substr($text, 0, 2000));
    if (mb_strlen($text) < 20) throw new BanError('Bitte etwas ausführlicher schreiben (mindestens 20 Zeichen).');
    site_db()->prepare("UPDATE bans SET appeal = ?, appeal_at = ?, appeal_state = 'open', updated = ? WHERE id = ?")->execute([$text, ban_now(), ban_now(), $banId]);
    ban_record($banId, ['id' => null, 'username' => 'Konto #' . $uid], 'Einspruch eingelegt', ban_target_label($b), '', 'info');
    return 'Danke – dein Einspruch ist eingegangen. Das Team prüft ihn.';
}
/** Einspruch entscheiden: accept → Bann aufheben, deny → bleibt */
function ban_appeal_decide(?array $actor, int $id, bool $accept, string $answer): string {
    $actor = ban_guard_actor($actor);
    $b = ban_get($id);
    if (!$b || $b['appeal_state'] !== 'open') throw new BanError('Kein offener Einspruch.');
    ban_guard_links($actor, $id);
    $answer = trim(mb_substr($answer, 0, 1000));
    if (mb_strlen($answer) < 3) throw new BanError('Bitte eine kurze Antwort schreiben (die Person sieht sie).');
    site_db()->prepare('UPDATE bans SET appeal_state = ?, appeal_answer = ?, updated = ? WHERE id = ?')->execute([$accept ? 'accepted' : 'denied', $answer, ban_now(), $id]);
    ban_record($id, $actor, $accept ? 'Einspruch angenommen' : 'Einspruch abgelehnt', ban_target_label($b), '', 'info');
    return $accept ? ban_lift($actor, $id, 'Einspruch angenommen: ' . $answer) : 'Einspruch abgelehnt.';
}

/** Mastodon-Löschfrist ändern (Zentrale): für alle aktiven dauerhaften Banne „suspend“ mit dem neuen Löschdatum erneut schicken */
function ban_set_mstdn_days(?array $actor, int $days): string {
    $actor = ban_guard_actor($actor);
    $days = max(0, min(3650, $days));
    $old = ban_mstdn_days();
    if ($days === $old) return 'Unverändert.';
    set_setting('ban_mstdn_delete_days', (string)$days);
    $n = 0;
    if (ban_mstdn_on()) foreach (site_db()->query("SELECT * FROM bans WHERE state = 'active' AND kind = 'perm'")->fetchAll(PDO::FETCH_ASSOC) as $b)
        foreach (ban_links((int)$b['id']) as $l) if (in_array($l['kind'], ['user', 'alt'], true)) { ban_mstdn_suspend($b, (int)$l['value']); $n++; }
    log_record('bann', 'Mastodon-Löschfrist nach Bann geändert', ['actor_id' => (int)$actor['id'], 'actor' => (string)$actor['username'], 'detail' => $old . ' → ' . $days . ' Tage (0 = nie) · ' . $n . ' Konto/Konten mit neuem Löschdatum', 'level' => 'warn']);
    return 'Frist gespeichert: ' . ($days ? $days . ' Tage' : 'nie automatisch löschen') . ' (' . $n . ' Konto/Konten mit neuem Löschdatum).';
}

// ---------------------------------------------------------------- Aufgabe + Aufträge

/** Discord-Aufträge an den Bot (Aktion „ban“). Für Tests: $send = function (array $data): array */
function ban_discord_run(int $limit = 20, ?callable $send = null): array {
    $db = site_db(); $now = ban_now();
    $st = $db->prepare("SELECT * FROM ban_jobs WHERE done = 0 AND target = 'discord' AND due <= ? AND next_try <= ? ORDER BY id LIMIT " . max(1, $limit));
    $st->execute([$now, $now]);
    $jobs = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$jobs) return [0, 0];
    if ($send === null) {
        require_once __DIR__ . '/botlink.php';
        $send = function (array $d) { return botlink_call('ban', $d); };
    }
    $ok = 0; $bad = 0;
    foreach ($jobs as $j) {
        $p = json_decode((string)$j['payload'], true) ?: [];
        try {
            $send(['op' => $j['action'] === 'unban' ? 'unban' : 'ban', 'user' => (string)$j['ref'], 'reason' => (string)($p['reason'] ?? ''), 'until' => (int)($p['until'] ?? 0),
                   'ref' => 'gn-ban-' . (int)$j['ban_id'], 'guild' => preg_match('/^\d{15,22}$/', setting('discord_guild', '')) ? setting('discord_guild', '') : '']);
            $db->prepare("UPDATE ban_jobs SET done = ?, err = '' WHERE id = ?")->execute([$now, (int)$j['id']]);
            $ok++;
        } catch (Throwable $e) {
            $bad++;
            ban_job_retry_later($j, $e->getMessage());
        }
    }
    return [$ok, $bad];
}

/** Fehlgeschlagener Auftrag: Wiederholung mit wachsender Wartezeit (bis 1 h); nach 7 Tagen „manuell nötig“ */
function ban_job_retry_later(array $j, string $msg): void {
    $now = ban_now(); $tries = (int)$j['tries'] + 1;
    if ($now - (int)$j['created'] > BAN_JOB_GIVE_UP) { ban_job_manual($j, 'nach 7 Tagen aufgegeben: ' . $msg); return; }
    site_db()->prepare('UPDATE ban_jobs SET tries = ?, next_try = ?, err = ? WHERE id = ?')->execute([$tries, $now + min(3600, 60 * (2 ** min(6, $tries))), mb_substr(log_scrub($msg, 200), 0, 200), (int)$j['id']]);
}
/** Auftrag anhalten: „manuell nötig“ (done = -2) mit Grund, Bann-Protokoll + Ereignis-Log (Warnung); in der Zentrale „erneut versuchen“ */
function ban_job_manual(array $j, string $why): void {
    $why = mb_substr(log_scrub($why, 200), 0, 200);
    site_db()->prepare('UPDATE ban_jobs SET done = ?, tries = tries + 1, err = ? WHERE id = ?')->execute([BAN_JOB_MANUAL, 'manuell nötig: ' . $why, (int)$j['id']]);
    $what = ucfirst((string)$j['target']) . '-Auftrag „' . $j['action'] . '“ braucht Handarbeit';
    ban_log_add((int)$j['ban_id'], null, $what, $why);
    log_event($j['target'] === 'mastodon' ? 'mastodon' : 'bann', $what, ['actor' => 'System', 'target' => 'Bann #' . (int)$j['ban_id'] . ' · ' . ($j['target'] === 'mastodon' ? 'Konto #' : 'Discord ') . $j['ref'], 'level' => 'warn', 'result' => 'fehler', 'detail' => $why]);
}
/** „erneut versuchen“ (Zentrale) */
function ban_job_retry(?array $actor, int $jobId): string {
    $actor = ban_guard_actor($actor);
    $st = site_db()->prepare('SELECT * FROM ban_jobs WHERE id = ? AND done = ?'); $st->execute([$jobId, BAN_JOB_MANUAL]);
    $j = $st->fetch(PDO::FETCH_ASSOC);
    if (!$j) throw new BanError('Dieser Auftrag wartet nicht auf Handarbeit.');
    site_db()->prepare("UPDATE ban_jobs SET done = 0, tries = 0, next_try = 0, err = '', created = ? WHERE id = ?")->execute([ban_now(), $jobId]);
    ban_record((int)$j['ban_id'], $actor, 'Auftrag erneut versucht', 'Bann #' . (int)$j['ban_id'], ucfirst((string)$j['target']) . ': ' . $j['action'], 'info');
    return 'Auftrag wird erneut versucht.';
}

/** Aufgabe „bans“: Abläufe + Discord-Aufträge */
function ban_task(): string {
    $n = ban_expire_due();
    [$ok, $bad] = ban_discord_run();
    return $n . ' Sperre(n) abgelaufen · Discord: ' . $ok . ' erledigt' . ($bad ? ', ' . $bad . ' warten' : '');
}

/** Für das Root-Script (tools/bans.php export): fällige Mastodon-Aufträge */
function ban_mstdn_export(int $limit = 50): array {
    $now = ban_now();
    $st = site_db()->prepare("SELECT * FROM ban_jobs WHERE done = 0 AND target = 'mastodon' AND due <= ? AND next_try <= ? ORDER BY id LIMIT " . max(1, min(200, $limit)));
    $st->execute([$now, $now]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        if (!preg_match('/^\d{1,12}$/', (string)$j['ref'])) continue;
        $p = json_decode((string)$j['payload'], true) ?: [];
        $reason = preg_replace('/[^\p{L}\p{N} .,:()\-+]/u', '', (string)($p['reason'] ?? ''));
        $out[] = ['id' => (int)$j['id'], 'action' => (string)$j['action'], 'sub' => (string)$j['ref'], 'reason' => mb_substr($reason, 0, 200), 'delete' => $j['action'] === 'suspend' ? ban_mstdn_delete_date((int)($p['delete_at'] ?? 0)) : 'nie'];
    }
    return $out;
}
/** Rückmeldung des Root-Scripts: {"done":[id…], "failed":{"id":"Meldung"}} */
function ban_mstdn_ack(array $in): array {
    $db = site_db(); $now = ban_now(); $ok = 0; $bad = 0;
    foreach ((array)($in['done'] ?? []) as $id) {
        if (!is_int($id) && !ctype_digit((string)$id)) continue;
        $st = $db->prepare("SELECT * FROM ban_jobs WHERE id = ? AND target = 'mastodon' AND done = 0"); $st->execute([(int)$id]);
        if (!($j = $st->fetch(PDO::FETCH_ASSOC))) continue;
        $db->prepare("UPDATE ban_jobs SET done = ?, err = '' WHERE id = ?")->execute([$now, (int)$id]);
        $ok++;
        $p = json_decode((string)$j['payload'], true) ?: [];
        $what = ['suspend' => 'Mastodon-Konto gesperrt (Löschung: ' . ban_mstdn_delete_date((int)($p['delete_at'] ?? 0)) . ')', 'unsuspend' => 'Mastodon-Konto entsperrt'][$j['action']] ?? 'Mastodon';
        ban_log_add((int)$j['ban_id'], null, $what, 'Konto #' . $j['ref']);
        log_event('mastodon', $what, ['actor' => 'ghostnode-root', 'target' => 'Konto #' . $j['ref'] . ' · Bann #' . (int)$j['ban_id'], 'level' => 'info']);
    }
    foreach ((array)($in['failed'] ?? []) as $id => $msg) {
        if (!ctype_digit((string)$id)) continue;
        $st = $db->prepare("SELECT * FROM ban_jobs WHERE id = ? AND target = 'mastodon' AND done = 0"); $st->execute([(int)$id]);
        if (!($j = $st->fetch(PDO::FETCH_ASSOC))) continue;
        $bad++;
        $msg = (string)$msg;
        if (strpos($msg, 'MANUELL:') === 0) { ban_job_manual($j, trim(substr($msg, 8))); continue; }   // Wiederholen hilft nie (von Hand gesperrt, Löschung schon gestartet)
        ban_job_retry_later($j, $msg);
    }
    return ['done' => $ok, 'failed' => $bad];
}

// ---------------------------------------------------------------- Übersicht (Zentrale)

function ban_list(string $state = 'active', string $q = '', int $limit = 200): array {
    $w = []; $a = [];
    if (in_array($state, ['active', 'lifted', 'expired'], true)) { $w[] = 'state = ?'; $a[] = $state; }
    if ($state === 'appeals') $w[] = "appeal_state = 'open'";
    if (($q = trim($q)) !== '') {
        $w[] = '(label LIKE ? OR reason LIKE ? OR EXISTS (SELECT 1 FROM ban_links l WHERE l.ban_id = bans.id AND l.value = ?))';
        array_push($a, "%$q%", "%$q%", (string)(ban_resolve_user($q) ?: $q));
    }
    $st = site_db()->prepare('SELECT * FROM bans' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
    $st->execute($a);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function ban_jobs_open(int $banId = 0): array {
    $st = site_db()->prepare('SELECT * FROM ban_jobs WHERE done IN (0, ' . BAN_JOB_MANUAL . ')' . ($banId ? ' AND ban_id = ?' : '') . ' ORDER BY done, id DESC LIMIT 100');
    $st->execute($banId ? [$banId] : []);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
