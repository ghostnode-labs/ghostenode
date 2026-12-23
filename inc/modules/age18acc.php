<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Verified 18+ – EINE Quelle der Wahrheit für die Webseite (Besitzerin, 2026-12-18) – eigene Umsetzung.
 *
 * Zwei Wege zu „Verified 18+“:
 *   1. Nexus-Konto (VRChat-Verifizierung über das Profil oder manuelle Freigabe der Besitzerin am Nexus-Konto) – nexusacct.php, unverändert.
 *   2. NEU: manuelle Freigabe der Besitzerin direkt am Webseiten-Konto – für Konten OHNE Nexus/VRChat-Verbindung (Tabelle age_manual_acc).
 *      Gleiche Regeln wie Weg 1: nur die Besitzerin und (seit 2026-12-19) RootAdmins in eigener 2FA-Sitzung mit eigenem Verified 18+, nie für
 *      sich selbst – nie andere Admins, „Ansicht als Rolle“, Bot, API, Admin-App; Login mit 2FA statt erneuter Passwort-Abfrage,
 *      Nachweis-Notiz (nx_age_manual_input), höchstens NX_MANUAL_MAX_DAYS Tage, Geräte-Freigabe wenn eingetragen (FG_ACC18_ACTION),
 *      18+-markiertes Protokoll. NSFW schaltet die Person selbst ein (Mein Bereich → Altersfreigabe).
 *
 * v18_valid_uid()  gültig? (ohne NSFW-Schalter, ohne Not-Aus) – Nexus ODER Konto-Freigabe; gesperrtes Nexus-Konto sperrt beides (fail closed)
 * v18_allowed()    darf JETZT 18+ bekommen? – hinter botsso_verified18() und damit hinter ALLEM (nx-Tore der Webseite, Darkroom, GhostStrip,
 *                  Bot-Gate, Medien, Rolle „verified18“). Not-Aus sperrt (außer $ignorePanic für das Aufheben/den Rollen-Abgleich).
 * Hat die Person (später) ein gültiges Nexus-Verified-18+, gilt dieses (mit seinem NSFW-Schalter/Privat); sonst die Konto-Freigabe.
 * Ablauf und Entzug wirken sofort, weil jede Prüfung den gespeicherten Stand liest. Anzeige „Verified 18+ (* bis …)“ nur in der Zentrale.
 */
require_once __DIR__ . '/nexusacct.php';

class Acc18Error extends RuntimeException {}

const ACC18_OWNER_ONLY = 'Nur die Besitzerin und RootAdmins können 18+ manuell vergeben (Login mit 2FA); alle anderen bestätigen selbst über VRChat.';

function acc18_now(): int { return (int)($GLOBALS['__acc18_now'] ?? time()); }   // Tests: $GLOBALS['__acc18_now']

/** Besitzerin (auth_account) – echt angemeldet, aktiv, nicht „Ansicht als Rolle“; Bot/API/CLI ($u null) nie */
function acc18_is_owner(?array $u): bool {
    if (!$u || !empty($u['preview']) || empty($u['id']) || empty($u['active'])) return false;   // wie nx_age_is_owner: „active“ muss gesetzt sein
    $o = function_exists('roles_owner_id') ? roles_owner_id() : (int)(auth_account()['id'] ?? 0);
    return ($o > 0 && (int)$u['id'] === $o) || (function_exists('roles_root_session') && roles_root_session($u));   // 👑 Hauptregel 2026-12-19: RootAdmin in eigener 2FA-Sitzung zählt wie die Besitzerin
}
/** nur die echte Besitzerin (ohne RootAdmin) – für ihre persönlichen Ausnahmen (z. B. bleibt bei Not-Aus im 18+-Bereich, um ihn aufzuheben) */
function acc18_is_real_owner(?array $u): bool {
    if (!$u || !empty($u['preview']) || empty($u['id']) || empty($u['active'])) return false;
    $o = function_exists('roles_owner_id') ? roles_owner_id() : (int)(auth_account()['id'] ?? 0);
    return $o > 0 && (int)$u['id'] === $o;
}
function acc18_log(string $action, array $o): void {
    try { require_once __DIR__ . '/../core/logs.php'; log_record_nsfw($action, $o); } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}
/** Nexus-Konto des Webseiten-Kontos (über die VRChat-Verbindung) oder null */
function acc18_nexus(int $uid): ?array {
    $acc = vrc_account($uid);
    $vid = strtolower((string)($acc['vrc_id'] ?? ''));
    if (!$acc || !nx_uid_ok($vid)) return null;
    return nx_account($vid);
}
function acc18_row(int $uid): ?array {
    $st = site_db()->prepare('SELECT * FROM age_manual_acc WHERE user_id = ?'); $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r;
}
/** Konto-Freigabe gültig? Abgelaufene werden dabei als „abgelaufen“ vermerkt (NSFW aus). Fehler → false. */
function acc18_active(int $uid, ?int $now = null): bool {
    try {
        $r = acc18_row($uid);
        if (!$r || (string)$r['status'] !== 'aktiv' || trim((string)$r['granted_by']) === '') return false;
        if ((int)$r['valid_until'] > ($now ?? acc18_now())) return true;
        site_db()->prepare("UPDATE age_manual_acc SET status = 'abgelaufen', nsfw_on = 0, ended_at = ?, ended_by = 'System' WHERE user_id = ? AND status = 'aktiv'")->execute([$now ?? acc18_now(), $uid]);
        return false;
    } catch (Throwable $e) { return false; }
}
/**
 * Webseiten-Konto darf die Konto-Freigabe nutzen? Aktiv, nicht abgelaufen, nicht gebannt (Bann-Liste nicht lesbar → nein), kein Bot-/System-/
 * Dienst-Konto (acc18_excluded). Gilt NUR für Weg 2 (Konto-Freigabe) – Weg 1 (Nexus) prüft wie bisher sein eigenes Nexus-Konto. Fail closed.
 */
function acc18_account_ok(int $uid): bool {
    try { $u = user_load($uid); return $u !== null && acc18_block($u) === '' && !acc18_excluded($u); } catch (Throwable $e) { return false; }
}
/** Spalte users.service_account da? (Migration 17; falls eine Datenbank schon auf 17 stand, bevor die Spalte dazukam: hier nachgetragen, additiv) */
function acc18_service_col(): void {
    static $ok = [];
    $k = spl_object_id(site_db());
    if (!empty($ok[$k])) return;
    if (!in_array('service_account', db_columns(site_db(), 'users'), true)) site_db()->exec('ALTER TABLE users ADD COLUMN service_account INTEGER NOT NULL DEFAULT 0');
    $ok[$k] = true;
}
/** Dienst-/Bot-Konto laut Kennzeichen users.service_account (Migration 17)? Fehler → true (fail closed: dann gibt es auch kein 18+) */
function acc18_service_flag(int $uid): bool {
    try {
        acc18_service_col();
        $st = site_db()->prepare('SELECT service_account FROM users WHERE id = ?'); $st->execute([$uid]);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v === false ? true : (int)$v === 1;
    } catch (Throwable $e) { return true; }
}
/**
 * 👑 Besitzerin 2026-12-20 („Ich zähle auch ohne Verify18+ als Verified 18+“): das Konto der ECHTEN Besitzerin (auth_account) gilt immer als
 * Verified 18+ – ohne Prüfdatensatz, ohne Ablauf. Nie RootAdmin oder andere Konten. Ihr NSFW-Schalter, Ein-Klick-Privat und Not-Aus wirken
 * weiter wie bisher (v18_allowed). Konto muss aktiv sein.
 */
function acc18_owner_uid(int $uid): bool {
    try {
        $o = function_exists('roles_owner_id') ? roles_owner_id() : (int)(auth_account()['id'] ?? 0);
        if ($uid <= 0 || $o <= 0 || $uid !== $o) return false;
        $u = user_load($uid);
        return $u !== null && (int)$u['active'] === 1;
    } catch (Throwable $e) { return false; }
}
/** EINE Gültigkeitsprüfung „Verified 18+“ eines Webseiten-Kontos (ohne NSFW-Schalter, ohne Not-Aus) */
function v18_valid_uid(int $uid): bool {
    try {
        if ($uid <= 0 || acc18_service_flag($uid)) return false;   // als Dienst-/Bot-Konto gekennzeichnet → nie Verified 18+ (beide Wege)
        if (acc18_owner_uid($uid)) return true;   // 👑 die Besitzerin gilt immer als Verified 18+ (2026-12-20)
        $a = acc18_nexus($uid);
        if ($a && !empty($a['banned'])) return false;
        if ($a && nx_verified18($a)) return true;
        return acc18_active($uid) && acc18_account_ok($uid);
    } catch (Throwable $e) { return false; }
}
/**
 * Alle Kennungen, an denen für dieses Konto ein Ein-Klick-Privat liegen kann: gn_<Konto>, die auf der Webseite verbundene VRChat-ID (auch bei
 * doppeltem Altbestand – im Zweifel privat) und jede über die App („Mit GhostID verbinden“) gültig verbundene. Eine tote Geräte-Zeile (die
 * VRChat-ID hängt inzwischen nur an einem anderen Konto, nx_gn_device_ok) zählt nicht – sonst ließe sich „Privat“ nie mehr selbst beenden.
 * Wirft bei Lesefehlern (Aufrufer: zu).
 */
function acc18_linked_vids(int $uid): array {
    require_once __DIR__ . '/ghostid.php';
    $ids = [gid_cid($uid) => true];
    $st = nx_db()->prepare('SELECT vrc_id FROM accounts WHERE user_id = ?'); $st->execute([$uid]);   // ohne vrc_account(): läuft in Listen je Person
    $web = strtolower(trim((string)$st->fetchColumn())); $st->closeCursor();
    if ($web !== '') $ids[$web] = true;
    $st = nx_db()->prepare('SELECT DISTINCT vrc_id FROM nexus_devices WHERE gn_uid = ?'); $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) {
        $v = strtolower((string)$v);
        if ($v !== '' && !isset($ids[$v]) && nx_gn_device_ok($uid, $v)) $ids[$v] = true;
    }
    return array_map('strval', array_keys($ids));
}
/** Ein-Klick-Privat an irgendeiner Kennung dieses Kontos? (zentral für alle 18+-Tore über v18_allowed) */
function acc18_private(int $uid): bool {
    if ($uid <= 0) return false;
    foreach (acc18_linked_vids($uid) as $v) if (nx_private_on($v)) return true;
    return false;
}
/** Darf das Konto JETZT 18+-Inhalte bekommen? (Verified 18+, eigener NSFW-Schalter, Ein-Klick-Privat, Not-Aus) – fail closed */
function v18_allowed(array $u, bool $ignorePanic = false): bool {
    try {
        $uid = (int)($u['id'] ?? 0);
        if ($uid <= 0 || !empty($u['preview'])) return false;   // „Ansicht als Rolle“: kein 18+ über das echte Konto
        require_once __DIR__ . '/hebel18.php';
        if (!hb18_user_ok($uid, $u)) return false;   // 🔞 18+-Sperre Stufe 1 „Nur noch Team“ (gilt auch für Verwaltungs-/Abgleichsprüfungen: wer nicht Team ist, hat kein 18+)
        require_once __DIR__ . '/auszeit18.php';
        // 🔞 18+-Auszeit: nach Inaktivität in DIESER Sitzung gesperrt (nur das eigene Konto der Sitzung). $ignorePanic = Verwaltungsprüfung
        // („Not-Aus aufheben“, Darkroom-Abgleich, Anzeige in der Zentrale) – kein 18+-Inhalt, darum nicht von der eigenen Auszeit blockiert.
        if (!$ignorePanic && az18_blocked($uid)) return false;
        if (!$ignorePanic && nx_panic_on()) return false;
        if (acc18_service_flag($uid)) return false;   // Dienst-/Bot-Konto (Kennzeichen) → nie
        if (acc18_private($uid)) return false;   // Ein-Klick-Privat: Webseiten- UND App-Kennung, für jeden Weg (auch Besitzerin: ihr eigener Schalter)
        $a = acc18_nexus($uid);
        if ($a && !empty($a['banned'])) return false;
        if ($a && nx_verified18($a)) return nx_nsfw_allowed($a, $ignorePanic);
        if (empty($u['preview']) && acc18_owner_uid($uid)) {   // 👑 Besitzerin: Verified 18+ ohne Datensatz – ihr eigener NSFW-Schalter und Ein-Klick-Privat gelten weiter
            return (int)(acc18_row($uid)['nsfw_on'] ?? 0) === 1;
        }
        if (!acc18_active($uid) || !acc18_account_ok($uid)) return false;   // Konto-Freigabe: zusätzlich Konto aktiv, nicht abgelaufen, nicht gebannt, kein Bot
        return (int)(acc18_row($uid)['nsfw_on'] ?? 0) === 1;
    } catch (Throwable $e) { return false; }
}
/** Anzeige NUR für die Zentrale: „Verified 18+ (* bis …)“ (Stern = manuell, Nexus oder Konto) bzw. „Verified 18+ bis …“; '' = nicht */
function v18_admin_label(int $uid): string {
    try {
        $a = acc18_nexus($uid);
        if ($a && !empty($a['banned'])) return '';
        if ($a && nx_verified18($a)) return nx_manual_active($a) ? 'Verified 18+ (* bis ' . date('d.m.Y', nx_manual_until($a)) . ')' : 'Verified 18+ bis ' . date('d.m.Y', (int)$a['age_until']);
        if (acc18_active($uid)) return 'Verified 18+ (* bis ' . date('d.m.Y', (int)acc18_row($uid)['valid_until']) . ')';
    } catch (Throwable $e) { /* leer */ }
    return '';
}
/** Stand für „Mein Bereich“ (ohne Stern, wie normales Verified 18+) – nur wenn die Konto-Freigabe gilt und Nexus nicht */
function acc18_self_state(int $uid): ?array {
    $a = acc18_nexus($uid);
    if ($a && nx_verified18($a)) return null;
    if (acc18_owner_uid($uid)) return ['until' => 0, 'nsfw' => (int)(acc18_row($uid)['nsfw_on'] ?? 0) === 1, 'owner' => true];   // 👑 ohne Ablauf
    if (!acc18_active($uid)) return null;
    $r = acc18_row($uid);
    return ['until' => (int)$r['valid_until'], 'nsfw' => (int)$r['nsfw_on'] === 1];
}

/**
 * 🔞 18+-Moderator wirksam? (Recht adult.moderate, Besitzerin 2026-12-19) – nur mit EIGENEM gültigem Verified 18+ (v18_valid_uid: automatisch über
 * VRChat/Nexus ODER manuell durch die Besitzerin, solange nicht abgelaufen/widerrufen, kein Bann, kein Dienst-Konto) und ohne Not-Aus. Läuft die
 * manuelle Freigabe ab, wirkt das Recht sofort nicht mehr. Die Besitzerin immer; RootAdmin in eigener 2FA-Sitzung hat das Recht über seinen
 * Status, braucht aber ebenso eigenes gültiges Verified 18+ und keinen Not-Aus. Nie in „Ansicht als Rolle“. Fehler → nein.
 */
function adult_mod_ok(?array $u): bool {
    try {
        if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
        if (acc18_is_real_owner($u)) return true;
        // 👑 RootAdmin (eigene 2FA-Sitzung) hat das Recht über seinen Status – es WIRKT aber wie bei allen nur mit eigenem gültigem Verified 18+ und
        // ohne Not-Aus (harte Grenze „keine Minderjährigen“; Review 2026-12-19, wie der Synapse-Admin nur für RootAdmins mit Verified 18+)
        $perms = roles_is_owner($u) ? ['adult.moderate'] : (isset($u['permissions']) ? (array)$u['permissions'] : roles_user_permissions((int)$u['id']));
        if (!in_array('adult.moderate', $perms, true)) return false;
        if (nx_panic_on()) return false;
        return v18_valid_uid((int)$u['id']);
    } catch (Throwable $e) { return false; }
}
/**
 * EINE Prüfung für alle 18+-Verwaltungsaktionen der Zentrale (Verified 18+ am Nexus- und am Webseiten-Konto, 18++, 🔞-Regeln, Darkroom, 🔞-Räume,
 * Ausweis-Prüfung). Seit 2026-12-19 (Besitzerin): KEINE erneute Passwort/2FA-Abfrage mehr – stattdessen 2FA-Anmeldung (sv_stepup_ok) UND
 * wirksamer 🔞 18+-Moderator (adult_mod_ok). Abgelehnt → 18+-Protokoll + Acc18Error. $in bleibt als Parameter (ältere Aufrufer), wird nicht gelesen.
 */
function adult_stepup_require(array $me, array $in, string $what): void {
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/../admin/server_tab.php';
    if (!sv_stepup_ok($me)) throw new Acc18Error(twofa_admin_reason($me));
    if (!adult_mod_ok($me)) {
        acc18_log('18+-Verwaltung abgelehnt (kein 18+-Moderator)', ['actor_id' => (int)($me['id'] ?? 0) ?: null, 'actor' => (string)($me['username'] ?? '?'), 'detail' => $what, 'level' => 'warn', 'result' => 'abgelehnt']);
        throw new Acc18Error('Dafür brauchst du das Recht „18+-Moderator“ (vergibt nur RootAdmin) und selbst ein gültiges Verified 18+ – nötig für ' . $what . '.');
    }
}

/** Namen von Dienst-/System-Konten, die nie Verified 18+ bekommen (zusätzlich zum Kennzeichen, „bot“ im Namen und Konten ohne Passwort) */
const ACC18_SYSTEM_NAMES = ['ghostnode', 'system', 'noreply', 'no-reply', 'root', 'postmaster', 'mailer-daemon', 'gast', 'guest'];
/**
 * Bot-, System- oder Gast-Konto? Solche Konten sind in keiner Auswahl und bekommen serverseitig nie Verified 18+ (fail closed).
 * Erkannt an: kein Passwort (Dienst-Konto), Benutzer- oder Anzeigename mit „bot“ als Wort/Wortteil am Rand (z. B. „GhostNode Bot“, „bot-x“,
 * „mybot“), reservierte System-Namen – und vor allem das Kennzeichen users.service_account (Migration 17), das die Besitzerin am Konto setzt
 * (acc18_set_service). Die Namensregel ist nur ein zusätzliches Netz: alle Konten haben ein Passwort, und ein Dienst-Konto kann jeden Namen tragen.
 */
function acc18_excluded(?array $u): bool {
    if (!$u || empty($u['id'])) return true;
    if (array_key_exists('service_account', $u) ? (int)$u['service_account'] === 1 : acc18_service_flag((int)$u['id'])) return true;   // Kennzeichen (Migration 17)
    if ((string)($u['password_hash'] ?? 'x') === '') return true;
    $names = [mb_strtolower((string)($u['username'] ?? '')), mb_strtolower((string)($u['display_name'] ?? ''))];
    foreach ($names as $nm) {
        if ($nm === '') continue;
        if (in_array($nm, ACC18_SYSTEM_NAMES, true)) return true;
        if (preg_match('/(^|[^a-z])bot([^a-z]|$)|bot$|^bot/u', $nm)) return true;
    }
    return false;
}
/** Konten, die in der Auswahl „＋ 18+ manuell freigeben“ stehen dürfen: aktiv, kein Bot/System, nicht die Besitzerin, noch ohne Verified 18+ */
function acc18_candidates(int $limit = 500): array {
    $out = [];
    foreach (site_db()->query('SELECT id FROM users WHERE active = 1 ORDER BY username LIMIT ' . max(1, min(2000, $limit)))->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $u = user_load((int)$id);
        if (!$u || acc18_excluded($u) || acc18_is_real_owner($u) || acc18_block($u) !== '' || v18_valid_uid((int)$id)) continue;
        $out[] = $u;
    }
    return $out;
}

/** Konto-Grund gegen eine Vergabe ('' = ok); Bann-Liste nicht lesbar → gesperrt */
function acc18_block(?array $u): string {
    if (!$u) return 'Dieses Konto gibt es nicht.';
    if (isset($u['active']) && !(int)$u['active']) return 'Das Konto ist nicht aktiv.';
    if (user_expired($u)) return 'Das Konto ist abgelaufen.';
    try { require_once __DIR__ . '/bans.php'; if (ban_user_banned((int)$u['id'])) return 'Das Konto ist gesperrt.'; } catch (Throwable $e) { return 'Das Konto ist gesperrt.'; }
    return '';
}
function acc18_refuse(?array $me, int $uid, string $why): void {
    acc18_log('Konto: 18+ manuell vergeben abgelehnt', ['actor_id' => isset($me['id']) ? (int)$me['id'] : null, 'actor' => (string)($me['username'] ?? 'unbekannt'),
        'target' => '#' . $uid, 'detail' => $why, 'level' => 'warn', 'result' => 'abgelehnt']);
}
/** Argument (signierter Text) der Geräte-Freigabe: „u<Konto> <Tage> <16 Hex von SHA-256 der Notiz>“ */
function acc18_fg_arg(int $uid, int $days, string $note): string { return 'u' . $uid . ' ' . $days . ' ' . substr(hash('sha256', $note), 0, 16); }

/**
 * Manuelle Verified-18+-Freigabe am Webseiten-Konto. Prüfkette wie admin_nexus_age_grant: Besitzerin/RootAdmin → Pflichtfelder → Ziel (aktiv, nicht
 * gebannt, nicht die Besitzerin, nicht schon über VRChat bestätigt) → Login mit 2FA → Geräte-Freigabe (Liste kaputt → gesperrt; in RootAdmin-Sitzung entfällt sie).
 * Erreichbar nur über admin.php (guard_post: CSRF) – keine Route in adminapi.php, botapi.php oder der Web-API. → Meldung
 */
function acc18_grant(?array $me, array $in, ?int $now = null): string {
    $now = $now ?? acc18_now();
    $uid = (int)($in['uid'] ?? 0);
    if (!acc18_is_owner($me)) {
        acc18_refuse($me, $uid, !$me ? 'nicht angemeldet' : (!empty($me['preview']) ? 'während „Ansicht als Rolle“' : 'nicht die Besitzerin'));
        throw new Acc18Error(ACC18_OWNER_ONLY);
    }
    try { [$note, $days] = nx_age_manual_input($in); } catch (NxError $e) { throw new Acc18Error($e->getMessage()); }
    if ($me && !acc18_is_real_owner($me) && $uid === (int)$me['id']) { acc18_refuse($me, $uid, 'eigenes Konto'); throw new Acc18Error('Verified 18+ vergibt man nie sich selbst.'); }   // nie für das eigene Konto (Review 2026-12-19: RootAdmin vergibt Alter nie sich selbst – Vier-Augen, harte Grenze)
    $u = acc18_target($uid);
    adult_stepup_require($me, $in, 'eine manuelle 18+-Freigabe');
    $by = (roles_is_real_owner($me) ? 'Besitzerin' : 'RootAdmin') . ' (' . user_label($me) . ')';
    if (!function_exists('fg_approvers')) require_once __DIR__ . '/freigabe.php';
    $ap = fg_approvers_for($me);   // 👑 RootAdmin-Sitzung: ohne Geräte-Freigabe (Hauptregel 2026-12-19)
    if ($ap['state'] === 'fehler') {
        acc18_refuse($me, $uid, 'Liste der Freigabe-Geräte auf dem Server fehlerhaft');
        throw new Acc18Error('Die Liste der Freigabe-Geräte auf dem Server ist fehlerhaft – manuelle 18+-Freigaben sind gesperrt, bis root sie repariert.');
    }
    if ($ap['state'] === 'an') {
        try { $r = fg_create($me, FG_ACC18_ACTION, acc18_fg_arg($uid, $days, $note), true, ['acc18' => ['uid' => $uid, 'days' => $days, 'note' => $note, 'by' => $by]]); }
        catch (InvalidArgumentException $e) { throw new Acc18Error($e->getMessage()); }
        acc18_log('Konto: 18+ manuell angefragt (Geräte-Freigabe)', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => '#' . $uid, 'detail' => $days . ' Tage · ' . $note, 'level' => 'warn']);
        return 'Bestätige in der Admin-App auf deinem Gerät („Freigaben“, gültig bis ' . date('H:i', (int)$r['expires']) . '). Erst dann wird Verified 18+ eingetragen.';
    }
    $until = acc18_apply($uid, $days, $note, $by, $now);
    acc18_log('Konto: 18+ manuell vergeben (Besitzerin)', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => '#' . $uid,
        'detail' => $days . ' Tage · bis ' . date('d.m.Y', $until) . ' · ' . $note, 'level' => 'warn']);
    return 'Verified 18+ für ' . user_label($u) . ' manuell freigegeben bis ' . date('d.m.Y', $until) . '. NSFW schaltet die Person selbst ein.';
}
/** Ziel prüfen → Konto */
function acc18_target(int $uid): array {
    $u = $uid > 0 ? user_load($uid) : null;
    if ($w = acc18_block($u)) throw new Acc18Error($w);
    if (acc18_is_real_owner($u)) throw new Acc18Error('Die Besitzerin braucht keine Freigabe.');
    if (acc18_excluded($u)) throw new Acc18Error('Bot-, System- und Gast-Konten bekommen nie Verified 18+.');
    $a = acc18_nexus($uid);
    if ($a && !empty($a['banned'])) throw new Acc18Error('Das verbundene Nexus-Konto ist gesperrt.');
    if ($a && ($a['age_src'] ?? '') === 'web' && nx_verified18($a)) throw new Acc18Error('Diese Person ist schon über VRChat bestätigt – eine manuelle Freigabe ist nicht nötig.');
    return $u;
}
/** Eintragen – NUR nach allen Prüfungen (acc18_grant bzw. fg_acc18_apply nach gültiger Geräte-Signatur). → gültig bis */
function acc18_apply(int $uid, int $days, string $note, string $by, ?int $now = null): int {
    $now = $now ?? acc18_now();
    if ($days < 1 || $days > NX_MANUAL_MAX_DAYS) throw new Acc18Error('Gültigkeit: 1 bis ' . NX_MANUAL_MAX_DAYS . ' Tage.');
    if (trim($by) === '' || mb_strlen(trim($note)) < 10) throw new Acc18Error('Angaben unvollständig.');
    acc18_target($uid);
    $was = v18_valid_uid($uid);
    if (!$was) { try { require_once __DIR__ . '/adultpp.php'; pp_end($uid, 'beendet', 'System', 'neue 18+-Freigabe nach Ende'); } catch (Throwable $e) { /* 18++ prüft selbst */ } }
    $prev = acc18_row($uid);
    $nsfw = $was && $prev && (string)$prev['status'] === 'aktiv' ? (int)$prev['nsfw_on'] : 0;   // durchgehend gültig: Schalter bleibt, sonst aus
    $until = $now + $days * 86400;
    $db = site_db();
    $db->prepare('DELETE FROM age_manual_acc WHERE user_id = ?')->execute([$uid]);
    $db->prepare("INSERT INTO age_manual_acc (user_id, status, valid_until, granted_at, granted_by, note, nsfw_on) VALUES (?, 'aktiv', ?, ?, ?, ?, ?)")
        ->execute([$uid, $until, $now, mb_substr($by, 0, 80), mb_substr($note, 0, 300), $nsfw]);
    acc18_sync_role($uid);
    return $until;
}
/** Rolle „verified18“ sofort angleichen (zusätzlich zu Login und Aufgabe „roles“) */
function acc18_sync_role(int $uid): void {
    try { if (function_exists('roles_sync_managed')) roles_sync_managed($uid); } catch (Throwable $e) { /* Abgleich läuft später erneut */ }
}
/** Entziehen: Besitzerin oder Recht nexus.age (Schutz steigt → ohne Step-up). 18++ endet mit. */
function acc18_revoke(?array $me, int $uid, string $why = ''): string {
    $may = $me && empty($me['preview']) && (acc18_is_owner($me) || in_array('nexus.age', (array)($me['permissions'] ?? []), true));
    if (!$may) { acc18_refuse($me, $uid, 'Entziehen ohne Recht'); throw new Acc18Error('Dafür fehlt das Recht.'); }
    $q = site_db()->prepare("UPDATE age_manual_acc SET status = 'entzogen', nsfw_on = 0, ended_at = ?, ended_by = ? WHERE user_id = ? AND status = 'aktiv'");
    $q->execute([acc18_now(), mb_substr(user_label($me), 0, 80), $uid]);
    if ($q->rowCount() !== 1) throw new Acc18Error('Dieses Konto hat keine aktive manuelle Freigabe.');
    try { require_once __DIR__ . '/adultpp.php'; if (!v18_valid_uid($uid)) pp_end($uid, 'beendet', 'System', 'Verified 18+ entzogen'); } catch (Throwable $e) { /* 18++ prüft selbst */ }
    acc18_sync_role($uid);
    acc18_log('Konto: 18+ entzogen', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => '#' . $uid, 'detail' => mb_substr($why, 0, 200), 'level' => 'warn']);
    return 'Freigabe entzogen.';
}
/** NSFW-Schalter der Person selbst (nur mit gültiger Konto-Freigabe einschaltbar; aus geht immer) */
function acc18_set_nsfw(array $u, bool $on): string {
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0 || ($on && !empty($u['preview']))) throw new Acc18Error('Nicht möglich.');   // ausschalten geht auch in „Ansicht als Rolle“
    $own = acc18_owner_uid($uid);
    if ($on && !$own && !acc18_active($uid)) throw new Acc18Error('NSFW lässt sich nur mit gültigem „Verified 18+“ einschalten.');
    // 👑 Besitzerin ohne Datensatz: Zeile nur für ihren Schalter (Status „besitzerin“ – zählt nie als Freigabe, acc18_active bleibt false)
    if ($own && !acc18_row($uid)) site_db()->prepare("INSERT INTO age_manual_acc (user_id, status, granted_by, nsfw_on) VALUES (?, 'besitzerin', '', 0)")->execute([$uid]);
    site_db()->prepare('UPDATE age_manual_acc SET nsfw_on = ? WHERE user_id = ?')->execute([$on ? 1 : 0, $uid]);
    acc18_sync_role($uid);
    return $on ? 'NSFW eingeschaltet.' : 'NSFW ausgeschaltet.';
}
/** Aufgabe: abgelaufene Konto-Freigaben vermerken und die Rolle angleichen → Anzahl */
function acc18_cron(?int $now = null): int {
    $n = 0;
    foreach (site_db()->query("SELECT user_id FROM age_manual_acc WHERE status = 'aktiv'")->fetchAll(PDO::FETCH_COLUMN) as $uid)
        if (!acc18_active((int)$uid, $now)) { $n++; acc18_sync_role((int)$uid); }
    return $n;
}
/** aktive Konto-Freigaben (Zentrale) */
function acc18_list_active(): array {
    $out = [];
    foreach (site_db()->query("SELECT * FROM age_manual_acc WHERE status = 'aktiv' ORDER BY valid_until")->fetchAll(PDO::FETCH_ASSOC) as $r) if (acc18_active((int)$r['user_id'])) $out[] = $r;
    return $out;
}
function acc18_delete_user(int $uid): void { site_db()->prepare('DELETE FROM age_manual_acc WHERE user_id = ?')->execute([$uid]); }
/**
 * Dienst-/Bot-Konto kennzeichnen (users.service_account) – NUR die Besitzerin (nicht „Ansicht als Rolle“), nie sie selbst. Ein gekennzeichnetes
 * Konto bekommt nie Verified 18+ (beide Wege) und kein 18++; beim Setzen endet eine Konto-Freigabe sofort (Status „entzogen“), 18++ endet mit.
 * Erreichbar nur über admin.php (guard_post: CSRF, Aktion nx_acc_service). → Meldung
 */
function acc18_set_service(?array $me, int $uid, bool $on): string {
    if (!acc18_is_owner($me)) { acc18_refuse($me, $uid, 'Dienst-Kennzeichen ohne Besitzerin'); throw new Acc18Error('Nur die Besitzerin kennzeichnet Dienst-/Bot-Konten.'); }
    $u = $uid > 0 ? user_load($uid) : null;
    if (!$u) throw new Acc18Error('Dieses Konto gibt es nicht.');
    if (acc18_is_real_owner($u) || (int)$u['id'] === (int)$me['id']) throw new Acc18Error('Die Besitzerin ist kein Dienst-Konto.');
    acc18_service_col();
    site_db()->prepare('UPDATE users SET service_account = ? WHERE id = ?')->execute([$on ? 1 : 0, $uid]);
    if ($on) {
        site_db()->prepare("UPDATE age_manual_acc SET status = 'entzogen', nsfw_on = 0, ended_at = ?, ended_by = ? WHERE user_id = ? AND status = 'aktiv'")
            ->execute([acc18_now(), 'Dienst-Konto', $uid]);
        try { require_once __DIR__ . '/adultpp.php'; pp_end($uid, 'beendet', 'System', 'Dienst-/Bot-Konto'); } catch (Throwable $e) { /* 18++ prüft selbst (v18_valid_uid) */ }
    }
    acc18_sync_role($uid);
    audit($on ? 'Konto als Dienst-/Bot-Konto gekennzeichnet' : 'Dienst-/Bot-Kennzeichen entfernt', '@' . (string)$u['username'], 'security', $me);
    return $on ? '@' . $u['username'] . ' ist jetzt als Dienst-/Bot-Konto gekennzeichnet – nie Verified 18+.' : 'Kennzeichen „Dienst-/Bot-Konto“ entfernt.';
}
