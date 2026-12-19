<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Stufe „18++“ und Team-Tickets (Besitzerin, 2026-12-18) – eigene Umsetzung für GhostNode.
 *
 * 18++ = Stufe über „Verified 18+“ hinaus, die spätere Kink-Bereiche abfragen – EINE Stelle: adult_pp_deny_reason($u) ('' = darf, fail closed).
 *  - Vergeben kann NUR die Besitzerin (pp_is_owner: echt angemeldet, nicht „Ansicht als Rolle“) – nie weitere Admins, RootAdmin, Bot, API,
 *    Admin-App. Pflicht: frisches Passwort + 2FA (sv_stepup), Nachweis-Notiz (10–300 Zeichen), Bestätigung, Ablauf 1–PP_MAX_DAYS Tage.
 *    Sind Freigabe-Geräte eingetragen, bestätigt sie zusätzlich auf ihrem Gerät (Auftrag FG_PP_ACTION, inc/modules/freigabe.php);
 *    Liste kaputt → gesperrt. Wie die manuelle Verified-18+-Vergabe (inc/admin/nexus_tabs.php, admin_nexus_age_grant).
 *  - Voraussetzung immer gültiges Verified 18+ (nx_verified18 des verbundenen VRChat-Kontos). Endet Verified 18+, endet 18++ sofort
 *    (Prüfung bei jedem Zugriff, Aufgabe pp_cron, und beim Beginn einer NEUEN 18+-Freigabe – pp_end_for_vrc aus nexusacct.php).
 *  - Not-Aus (Panik) und Wartung sperren 18++ für alle außer der Besitzerin. Die Besitzerin hat 18++ immer (auch bei Not-Aus).
 *  - Anzeige „18++ bis TT.MM.JJJJ“ nur in der Zentrale (inc/admin/adultpp_tab.php).
 *  - Protokoll: Einzelheiten nur im 18+-markierten Ereignis-Log (log_record_nsfw); das alte audit_log sieht nur „🔞 ***“.
 *
 * Team-Tickets (antrag.php): Kategorien Allgemein, Speicher, Gameserver, 18++.
 *  - Speicher/Gameserver: der bestehende Antragsweg (inc/modules/gsantrag.php) – antrag.php zeigt nur Stand + Weg dorthin.
 *  - Allgemein: Ticket an das Team (Zentrale → 📨 Team-Tickets, Recht feedback.manage oder Besitzerin).
 *  - 18++: nur mit gültigem Verified 18+ sichtbar und stellbar, nie bei Not-Aus; erscheint in der Zentrale NUR bei der Besitzerin.
 *  - Bei neuem Ticket/Antrag geht eine Mail an team@<Maildomain> – ohne Inhalt, ohne Namen („Neuer 18++-Antrag, bitte in der Zentrale prüfen“).
 *    Nie an die Adresse der Besitzerin. Die Person bekommt Entscheidungen neutral ins interne Postfach (ohne 18+-Einzelheiten).
 *
 * Texte der 18++-Antragsseite: feste Schlüssel (PP_TEXT_KEYS) mit sichtbaren Platzhaltern; die Besitzerin füllt sie als JSON
 * („✎ Texte bearbeiten“ im Reiter 🔞 18++), ein fester Schutzsatz (PP_TEXT_CORE) wird vom Code angehängt.
 * Datenbank: Tabellen adult_pp und team_tickets aus Migration 16 (inc/core/site.php) – SQLite und MySQL/MariaDB.
 */
require_once __DIR__ . '/../core/roles.php';
require_once __DIR__ . '/nexusacct.php';
require_once __DIR__ . '/age18acc.php';   // EINE 18+-Quelle (Nexus oder Konto-Freigabe der Besitzerin)

class PpError extends RuntimeException {}

const PP_MAX_DAYS = 183;                // wie die manuelle Verified-18+-Freigabe (NX_MANUAL_MAX_DAYS, Besitzerin 2026-12-19: ein halbes Jahr)
const PP_OWNER_ONLY = 'Nur die Besitzerin kann 18++ vergeben.';
const PP_RULES_VERSION = 1;
const PP_COOLDOWN_DAYS = 14;            // nach einer Ablehnung frühestens nach 14 Tagen neu beantragen
const PP_BODY_MIN = 10;
const PP_BODY_MAX = 1000;
const PP_NOTE_MAX = 300;
/** Kategorien: Schlüssel => [Symbol, Name] (Reihenfolge = Anzeige) */
const TT_CATS = ['allgemein' => ['💬', 'Allgemein'], 'speicher' => ['💾', 'Speicher'], 'gameserver' => ['🎮', 'Gameserver'], 'pp' => ['🔞', '18++']];
const TT_OWN = ['allgemein', 'pp'];     // in team_tickets gespeichert (Speicher/Gameserver: gsa_requests)
const TT_SUBJ_MAX = 120;
const TT_BODY_MAX = 2000;
const TT_MAX_OPEN = 3;                  // offene allgemeine Tickets je Konto
const TT_STATES = ['offen' => '⏳ offen', 'wartet' => '🔐 wartet auf Geräte-Freigabe', 'angenommen' => '✅ angenommen', 'erledigt' => '✅ erledigt', 'abgelehnt' => '❌ abgelehnt', 'storniert' => '↩ zurückgezogen'];
const TT_PERM = 'feedback.manage';      // allgemeine Tickets im Team (Rückmelde-Center); 18++ nur die Besitzerin

function pp_now(): int { return (int)($GLOBALS['__pp_now'] ?? time()); }   // Tests: $GLOBALS['__pp_now']

// ---------------------------------------------------------------- Besitzerin, Verified 18+

/** Ist $u die Besitzerin (auth_account) – echt angemeldet, aktiv, nicht „Ansicht als Rolle“? Bot/API/CLI ($u null) nie. */
function pp_is_owner(?array $u): bool { return acc18_is_owner($u); }
/** VRChat-ID des Kontos ('' = keins) */
function pp_vrc_id(int $uid): string {
    $acc = vrc_account($uid);
    $vid = strtolower((string)($acc['vrc_id'] ?? ''));
    return $acc && nx_uid_ok($vid) ? $vid : '';
}
/** gültiges Verified 18+ (nur die Gültigkeit – ohne NSFW-Schalter, ohne Not-Aus)? Fehler → false */
function pp_v18_valid(int $uid): bool { return v18_valid_uid($uid); }   // EINE Quelle: Nexus oder Konto-Freigabe (age18acc.php)
/** Verified-18+-Anzeige für die Zentrale: „Verified 18+ bis …“ bzw. „Verified 18+ (* bis …)“ bei manueller Freigabe (Stern = manuell) */
function pp_v18_label(int $uid): string { return v18_admin_label($uid); }
/** Konto-Grund gegen Antrag/Vergabe ('' = ok): inaktiv, abgelaufen, gebannt (Bann-Liste nicht lesbar → gesperrt, fail closed) */
function pp_account_block(?array $u): string {
    if (!$u || empty($u['id'])) return 'Bitte anmelden.';
    if (isset($u['active']) && !(int)$u['active']) return 'Das Konto ist nicht aktiv.';
    if (user_expired($u)) return 'Das Konto ist abgelaufen.';
    try { require_once __DIR__ . '/bans.php'; if (ban_user_banned((int)$u['id'])) return 'Das Konto ist gesperrt.'; }
    catch (Throwable $e) { return 'Das Konto ist gesperrt.'; }
    return '';
}

// ---------------------------------------------------------------- 18++: Stand und Tor

function pp_row(int $uid): ?array {
    $st = site_db()->prepare('SELECT * FROM adult_pp WHERE user_id = ?'); $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r;
}
/** Eintrag aktiv und noch nicht abgelaufen (ohne die Kopplung an Verified 18+) */
function pp_row_live(?array $r, ?int $now = null): bool { return $r !== null && (string)$r['status'] === 'aktiv' && (int)$r['valid_until'] > ($now ?? pp_now()); }

/** 18++ beenden (Ablauf, Verified 18+ beendet, Entzug). → true = es war aktiv. Protokoll nur 18+-markiert. */
function pp_end(int $uid, string $status, string $by, string $why, ?int $now = null): bool {
    $q = site_db()->prepare("UPDATE adult_pp SET status = ?, ended_at = ?, ended_by = ?, ended_why = ? WHERE user_id = ? AND status = 'aktiv'");
    $q->execute([$status, $now ?? pp_now(), mb_substr($by, 0, 80), mb_substr($why, 0, 200), $uid]);
    if ($q->rowCount() !== 1) return false;
    pp_log('18++ beendet', ['target' => '#' . $uid, 'detail' => $status . ' · ' . $why, 'level' => 'warn']);
    return true;
}
/** Verified 18+ dieser VRChat-ID endet bzw. beginnt neu → 18++ aller damit verbundenen Konten endet (aufgerufen aus nexusacct.php) */
function pp_end_for_vrc(string $vid, string $why): int {
    $n = 0;
    try { foreach (vrc_users_for($vid) as $uid) if (pp_end((int)$uid, 'beendet', 'System', $why)) $n++; }
    catch (Throwable $e) { error_log('adultpp: Ende über VRChat-ID fehlgeschlagen – ' . $e->getMessage()); }
    return $n;
}
/**
 * Hat das Konto 18++ (ohne Not-Aus-Prüfung)? Aktiv, nicht abgelaufen UND gültiges Verified 18+ – fehlt Verified 18+, wird 18++ dabei
 * beendet (es kommt mit einer neuen 18+-Bestätigung NICHT zurück). Die Besitzerin hat es immer.
 */
function pp_active(int $uid, ?int $now = null): bool {
    $now = $now ?? pp_now();
    try {
        $o = roles_owner_id();
        if ($o > 0 && $uid === $o) return true;
        $r = pp_row($uid);
        if (!$r || (string)$r['status'] !== 'aktiv') return false;
        if ((int)$r['valid_until'] <= $now) { pp_end($uid, 'abgelaufen', 'System', 'Ablaufdatum erreicht', $now); return false; }
        if (!pp_v18_valid($uid)) { pp_end($uid, 'beendet', 'System', 'Verified 18+ beendet', $now); return false; }
        return true;
    } catch (Throwable $e) { return false; }
}

/**
 * DAS Tor für 18++ (spätere Kink-Bereiche): '' = darf, sonst Grund. Fail closed – jeder Fehler sperrt.
 *   login | vorschau | gesperrt | abgelaufen | gebannt | wartung | panik | kein18pp | alter (Verified 18+ fehlt – 18++ endet damit)
 *   | nsfw (NSFW-Schalter aus / Privat) | fehler
 * Die Besitzerin: immer '' (auch bei Not-Aus und Wartung) – außer „Ansicht als Rolle“. RootAdmin/Admins haben keinen Notzugang.
 */
function adult_pp_deny_reason(?array $u, ?int $now = null): string {
    try {
        if (!$u || empty($u['id'])) return 'login';
        if (!empty($u['preview'])) return 'vorschau';
        if (acc18_is_real_owner($u)) return '';
        if (isset($u['active']) && !(int)$u['active']) return 'gesperrt';
        if (user_expired($u)) return 'abgelaufen';
        require_once __DIR__ . '/bans.php';
        if (ban_user_banned((int)$u['id'])) return 'gebannt';
        if (setting('maintenance', '0') === '1') return 'wartung';
        if (nx_panic_on()) return 'panik';
        $uid = (int)$u['id'];
        $now = $now ?? pp_now();
        $r = pp_row($uid);
        if (!pp_row_live($r, $now)) { if ($r && (string)$r['status'] === 'aktiv') pp_end($uid, 'abgelaufen', 'System', 'Ablaufdatum erreicht', $now); return 'kein18pp'; }
        if (!pp_v18_valid($uid)) { pp_end($uid, 'beendet', 'System', 'Verified 18+ beendet', $now); return 'alter'; }
        require_once __DIR__ . '/botsso.php';
        if (!botsso_verified18($u)) return 'nsfw';   // NSFW-Schalter aus oder Ein-Klick-Privat – 18++ bleibt bestehen
        return '';
    } catch (Throwable $e) {
        error_log('adultpp: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}
function adult_pp_allowed(?array $u): bool { return adult_pp_deny_reason($u) === ''; }
/** Gründe für die Anzeige */
const PP_DENY_TEXT = ['login' => 'Bitte anmelden.', 'vorschau' => 'Nicht während „Ansicht als Rolle“.', 'gesperrt' => 'Dein Konto ist nicht aktiv.', 'abgelaufen' => 'Dein Konto ist abgelaufen.',
    'gebannt' => 'Dein Konto ist gesperrt.', 'wartung' => 'Wartungsmodus – gerade nicht verfügbar.', 'panik' => 'Not-Aus ist an – 18+ ist überall aus.',
    'kein18pp' => 'Dafür brauchst du die Stufe 18++.', 'alter' => 'Dafür brauchst du ein gültiges Verified 18+.', 'nsfw' => 'Schalte NSFW in VRC Nexus oder Nexus Web ein (und „Privat“ aus).', 'fehler' => 'Gerade nicht prüfbar – bitte später noch einmal.'];

// ---------------------------------------------------------------- 18++: Vergabe (NUR Besitzerin)

/** abgelehnter Versuch → 18+-markiertes Ereignis-/Audit-Log (wer, Ziel, Grund) */
function pp_refuse(?array $me, int $uid, string $why): void {
    pp_log('18++ vergeben abgelehnt', ['actor_id' => isset($me['id']) ? (int)$me['id'] : null, 'actor' => (string)($me['username'] ?? 'unbekannt'),
        'target' => '#' . $uid, 'detail' => $why, 'level' => 'warn', 'result' => 'abgelehnt']);
}
function pp_log(string $action, array $o): void {
    try { require_once __DIR__ . '/../core/logs.php'; log_record_nsfw($action, $o); } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}
/** Eingaben → [Notiz, Tage]: Notiz 10–300 Zeichen (nur Text), Häkchen, Tage 1–PP_MAX_DAYS (ganze Zahl) */
function pp_input(array $in): array {
    $note = trim((string)preg_replace('/\s+/u', ' ', (string)($in['note'] ?? '')));
    $len = mb_strlen($note);
    if ($len < 10 || $len > PP_NOTE_MAX) throw new PpError('Bitte eine Nachweis-Notiz angeben (10 bis ' . PP_NOTE_MAX . ' Zeichen) – sie wird protokolliert.');
    if (preg_match('~data:[a-z]+/|base64,|[A-Za-z0-9+/=]{120,}~i', $note)) throw new PpError('Nur eine kurze Beschreibung – keine Bilder oder Daten-Adressen.');
    if (empty($in['confirm'])) throw new PpError('Bitte bestätigen, dass du die Person und die Regeln geprüft hast.');
    $d = trim((string)($in['days'] ?? ''));
    if (!preg_match('/^\d{1,3}$/', $d) || (int)$d < 1 || (int)$d > PP_MAX_DAYS) throw new PpError('Ablauf: 1 bis ' . PP_MAX_DAYS . ' Tage (Pflicht).');
    return [$note, (int)$d];
}
/** Ziel prüfen → Konto. Wirft PpError. */
function pp_target(int $uid): array {
    $u = $uid > 0 ? user_load($uid) : null;
    if (!$u) throw new PpError('Dieses Konto gibt es nicht.');
    if ($w = pp_account_block($u)) throw new PpError($w);
    if (acc18_is_real_owner($u)) throw new PpError('Die Besitzerin hat 18++ immer – nichts zu vergeben.');
    if (acc18_excluded($u)) throw new PpError('Bot-, System- und Dienst-Konten bekommen nie 18++.');
    if (!pp_v18_valid($uid)) throw new PpError('Voraussetzung fehlt: Das Konto hat kein gültiges Verified 18+.');
    return $u;
}
/** Argument (signierter Text) einer Geräte-Freigabe: „u<Konto> <Tage> <16 Hex von SHA-256 der Notiz>“ */
function pp_fg_arg(int $uid, int $days, string $note): string { return 'u' . $uid . ' ' . $days . ' ' . substr(hash('sha256', $note), 0, 16); }

/**
 * 18++ vergeben – Prüfkette (alles muss passen, sonst nichts eingetragen):
 *  1. $me ist die Besitzerin (sonst abgelehnt + protokolliert)   2. kein Not-Aus   3. Pflichtfelder   4. Ziel aktiv, nicht gebannt, Verified 18+
 *  5. frisches Passwort + 2FA (sv_stepup_ok bzw. hier bestätigt)   6. Freigabe-Geräte: Liste kaputt → gesperrt; eingetragen → Anfrage, erst
 *     nach gültiger Signatur ihres Geräts eingetragen (fg_pp_apply); keine Geräte → sofort.
 * Erreichbar nur über admin.php (guard_post: CSRF) – keine Route in adminapi.php, botapi.php oder der Web-API. → Meldung
 */
function pp_grant(?array $me, array $in, int $ticket = 0, ?int $now = null): string {
    $now = $now ?? pp_now();
    $uid = (int)($in['uid'] ?? 0);
    if (!pp_is_owner($me)) {
        pp_refuse($me, $uid, !$me ? 'nicht angemeldet' : (!empty($me['preview']) ? 'während „Ansicht als Rolle“' : 'nicht die Besitzerin'));
        throw new PpError(PP_OWNER_ONLY);
    }
    if (nx_panic_on()) throw new PpError('Not-Aus (Panik) ist an – solange wird 18++ nicht vergeben. Hebe ihn zuerst auf.');
    [$note, $days] = pp_input($in);
    if ($me && !acc18_is_real_owner($me) && $uid === (int)$me['id']) { pp_refuse($me, $uid, 'eigenes Konto'); throw new PpError('18++ vergibt man nie sich selbst.'); }   // nie für das eigene Konto (Review 2026-12-19: RootAdmin vergibt Alter nie sich selbst – Vier-Augen, harte Grenze)
    $u = pp_target($uid);
    try { adult_stepup_require($me, $in, '18++'); } catch (Acc18Error $e) { throw new PpError($e->getMessage()); }   // EINE Step-up-Prüfung (age18acc.php)
    $by = (roles_is_real_owner($me) ? 'Besitzerin' : 'RootAdmin') . ' (' . user_label($me) . ')';
    if (!function_exists('fg_approvers')) require_once __DIR__ . '/freigabe.php';
    $ap = fg_approvers_for($me);   // 👑 RootAdmin-Sitzung: ohne Geräte-Freigabe (Hauptregel 2026-12-19)
    if ($ap['state'] === 'fehler') {
        pp_refuse($me, $uid, 'Liste der Freigabe-Geräte auf dem Server fehlerhaft');
        throw new PpError('Die Liste der Freigabe-Geräte auf dem Server ist fehlerhaft – 18++ ist gesperrt, bis root sie repariert.');
    }
    if ($ap['state'] === 'an') {
        try { $r = fg_create($me, FG_PP_ACTION, pp_fg_arg($uid, $days, $note), true, ['pp' => ['uid' => $uid, 'days' => $days, 'note' => $note, 'by' => $by, 'ticket' => $ticket]]); }
        catch (InvalidArgumentException $e) { throw new PpError($e->getMessage()); }
        if ($ticket > 0) site_db()->prepare("UPDATE team_tickets SET status = 'wartet', updated = ? WHERE id = ? AND cat = 'pp' AND status = 'offen'")->execute([$now, $ticket]);
        pp_log('18++ angefragt (Geräte-Freigabe)', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => '#' . $uid, 'detail' => $days . ' Tage · ' . $note, 'level' => 'warn']);
        return '🔐 Bestätige in der Admin-App auf deinem Gerät („Freigaben“, gültig bis ' . date('H:i', (int)$r['expires']) . '). Erst dann wird 18++ eingetragen.';
    }
    $until = pp_apply($uid, $days, $note, $by, $ticket, $now);
    pp_log('18++ vergeben (Besitzerin)', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => '#' . $uid,
        'detail' => $days . ' Tage · bis ' . date('d.m.Y', $until) . ' · ' . $note, 'level' => 'warn']);
    return '🔞 18++ für ' . user_label($u) . ' vergeben – bis ' . date('d.m.Y', $until) . '.';
}
/**
 * Eintragen – NUR nach allen Prüfungen aufrufen (pp_grant bzw. fg_pp_apply nach gültiger Geräte-Signatur). Prüft Ziel + Verified 18+ erneut.
 * Ein zugehöriges Ticket wird „angenommen“. → gültig bis
 */
function pp_apply(int $uid, int $days, string $note, string $by, int $ticket = 0, ?int $now = null): int {
    $now = $now ?? pp_now();
    if ($days < 1 || $days > PP_MAX_DAYS) throw new PpError('Ablauf: 1 bis ' . PP_MAX_DAYS . ' Tage.');
    if (trim($by) === '' || mb_strlen(trim($note)) < 10) throw new PpError('Angaben unvollständig.');
    pp_target($uid);
    if (nx_panic_on()) throw new PpError('Not-Aus (Panik) ist an – solange wird 18++ nicht vergeben.');
    $until = $now + $days * 86400;
    $db = site_db();
    $db->prepare('DELETE FROM adult_pp WHERE user_id = ?')->execute([$uid]);
    $db->prepare("INSERT INTO adult_pp (user_id, status, valid_until, granted_at, granted_by, note, ticket_id) VALUES (?, 'aktiv', ?, ?, ?, ?, ?)")
        ->execute([$uid, $until, $now, mb_substr($by, 0, 80), mb_substr($note, 0, PP_NOTE_MAX), $ticket]);
    if ($ticket > 0) {
        $db->prepare("UPDATE team_tickets SET status = 'angenommen', decided_by = ?, decided_at = ?, updated = ? WHERE id = ? AND cat = 'pp' AND user_id = ? AND status IN ('offen', 'wartet')")
            ->execute([roles_owner_id(), $now, $now, $ticket, $uid]);
        tt_notify($uid, $ticket, $now);
    }
    return $until;
}
/** 18++ entziehen (nur Besitzerin; Schutz steigt → ohne Step-up) */
function pp_revoke(?array $me, int $uid, string $why = ''): string {
    if (!pp_is_owner($me)) { pp_refuse($me, $uid, 'Entziehen: nicht die Besitzerin'); throw new PpError(PP_OWNER_ONLY); }
    $why = mb_substr(trim((string)preg_replace('/\s+/u', ' ', $why)), 0, 200);
    if (!pp_end($uid, 'entzogen', 'Besitzerin (' . user_label($me) . ')', $why !== '' ? $why : 'entzogen')) throw new PpError('Dieses Konto hat kein aktives 18++.');
    return '18++ entzogen.';
}
/** aktive Einträge (Zentrale) – abgelaufene/ohne Verified 18+ werden dabei beendet */
function pp_list_active(?int $now = null): array {
    $now = $now ?? pp_now();
    $out = [];
    foreach (site_db()->query("SELECT * FROM adult_pp WHERE status = 'aktiv' ORDER BY valid_until")->fetchAll(PDO::FETCH_ASSOC) as $r)
        if (pp_active((int)$r['user_id'], $now)) $out[] = $r;
    return $out;
}
/** Aufgabe: abgelaufene bzw. ohne Verified 18+ beenden → Anzahl */
function pp_cron(?int $now = null): int {
    $now = $now ?? pp_now(); $n = 0;
    foreach (site_db()->query("SELECT user_id FROM adult_pp WHERE status = 'aktiv'")->fetchAll(PDO::FETCH_COLUMN) as $uid) if (!pp_active((int)$uid, $now)) $n++;
    return $n;
}
/** Konto gelöscht: Einträge und Tickets weg */
function pp_delete_user(int $uid): void {
    site_db()->prepare('DELETE FROM adult_pp WHERE user_id = ?')->execute([$uid]);
    site_db()->prepare('DELETE FROM team_tickets WHERE user_id = ?')->execute([$uid]);
}

// ---------------------------------------------------------------- Texte der 18++-Antragsseite (Besitzerin, JSON)

/** Schlüssel → [Art (line|block|list), Beschreibung de, en] */
const PP_TEXT_KEYS = [
    'pp_intro'    => ['block', 'Einleitung: was 18++ ist, 2–4 Sätze', 'intro: what 18++ is, 2–4 sentences'],
    'pp_rules'    => ['list', 'Regeln, die man bestätigt, 3–6 Zeilen', 'rules to confirm, 3–6 lines'],
    'pp_confirm'  => ['line', 'Text neben dem Häkchen „Regeln bestätigt“', 'text next to the “rules confirmed” checkbox'],
    'pp_ask'      => ['line', 'Frage über dem Antragsfeld', 'question above the request field'],
    'pp_waiting'  => ['line', 'Hinweis, solange der Antrag wartet', 'note while the request is pending'],
    'pp_granted'  => ['line', 'Hinweis, wenn 18++ aktiv ist', 'note when 18++ is active'],
    'pp_rejected' => ['line', 'Hinweis nach einer Ablehnung', 'note after a rejection'],
];
const PP_TEXT_MAX = ['line' => 200, 'block' => 800, 'list' => 800];
const PP_TEXT_LANGS = ['de', 'en'];
/** fester Schutzsatz – vom Code angehängt, durch keinen Text entfernbar */
const PP_TEXT_CORE = [
    'pp_rules'   => ['de' => 'Nur Erwachsene, nur einvernehmlich, Grenzen und Safeword gelten. Inhalte mit Minderjährigen sind ausnahmslos verboten. Not-Aus schaltet alles ab.',
                     'en' => 'Adults only, consent only, limits and safeword apply. Content involving minors is strictly forbidden. Panic switches everything off.'],
    'pp_confirm' => ['de' => 'Ich bin volljährig und halte mich an Einvernehmlichkeit und die Regeln.', 'en' => 'I am an adult and keep to consent and the rules.'],
];
function pp_text_placeholder(string $key, string $lang): string {
    $d = PP_TEXT_KEYS[$key] ?? ['line', $key, $key];
    return $lang === 'en' ? '[[Placeholder: ' . $key . ' – ' . $d[2] . ']]' : '[[Platzhalter: ' . $key . ' – ' . $d[1] . ']]';
}
function pp_text_clean(string $key, string $v): string {
    $kind = PP_TEXT_KEYS[$key][0] ?? 'line';
    $v = html_entity_decode(strip_tags(str_ireplace(['<br>', '<br/>', '<br />', '</li>', '</p>'], "\n", $v)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $v = strip_tags($v);
    $v = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $v) ?? '';
    $v = str_replace("\r", '', $v);
    if ($kind === 'list') {
        $lines = array_values(array_filter(array_map(fn($l) => trim(preg_replace('/^\s*(?:[-•*·–]|\d+[.)])\s*/u', '', $l) ?? ''), explode("\n", $v)), 'strlen'));
        return implode("\n", array_slice($lines, 0, 8));
    }
    if ($kind === 'block') return trim(preg_replace("/\n{3,}/", "\n\n", preg_replace('/[ \t]+/', ' ', $v) ?? '') ?? '');
    return trim(preg_replace('/\s+/u', ' ', $v) ?? '');
}
function pp_texts_stored(): array {
    $j = json_decode((string)setting('pp_texts', ''), true);
    $out = ['de' => [], 'en' => []];
    foreach (PP_TEXT_LANGS as $l) foreach ((array)($j[$l] ?? []) as $k => $v) {
        if (!isset(PP_TEXT_KEYS[$k]) || !is_string($v)) continue;
        $c = pp_text_clean($k, $v);
        if ($c !== '' && mb_strlen($c) <= PP_TEXT_MAX[PP_TEXT_KEYS[$k][0]]) $out[$l][$k] = $c;
    }
    return $out;
}
/** Text + fester Schutzsatz (pp_rules, pp_confirm) – gespeichert oder sichtbarer Platzhalter */
function pp_text(string $key, string $lang = 'de', ?array $stored = null): string {
    $lang = in_array($lang, PP_TEXT_LANGS, true) ? $lang : 'de';
    $s = $stored ?? pp_texts_stored();
    $t = $s[$lang][$key] ?? pp_text_placeholder($key, $lang);
    $core = PP_TEXT_CORE[$key][$lang] ?? '';
    return $core === '' ? $t : $t . ($key === 'pp_rules' ? "\n" : ' ') . $core;
}
/** JSON {"de":{…},"en":{…}} prüfen → ['texts' => bereinigt, 'errors' => [...]] – speichert nichts */
function pp_texts_parse(string $json): array {
    if (strlen($json) > 50000) return ['texts' => [], 'errors' => ['Zu lang (höchstens 50 000 Zeichen).']];
    $j = json_decode($json, true);
    if (!is_array($j)) return ['texts' => [], 'errors' => ['Kein gültiges JSON – erwartet {"de": {…}, "en": {…}}.']];
    $out = []; $errors = [];
    foreach ($j as $l => $block) {
        if (!in_array($l, PP_TEXT_LANGS, true)) { $errors[] = 'Unbekannte Sprache „' . mb_substr((string)$l, 0, 20) . '“ (erlaubt: de, en).'; continue; }
        if (!is_array($block)) { $errors[] = '„' . $l . '“ muss ein Objekt sein.'; continue; }
        foreach ($block as $k => $v) {
            $k = (string)$k;
            if (!isset(PP_TEXT_KEYS[$k])) { $errors[] = $l . ': unbekannter Schlüssel „' . mb_substr($k, 0, 40) . '“.'; continue; }
            if (is_array($v) && PP_TEXT_KEYS[$k][0] === 'list') $v = implode("\n", array_map(fn($x) => is_scalar($x) ? (string)$x : '', $v));
            if (!is_string($v)) { $errors[] = $l . '.' . $k . ': muss Text sein.'; continue; }
            $c = pp_text_clean($k, $v);
            $max = PP_TEXT_MAX[PP_TEXT_KEYS[$k][0]];
            if (mb_strlen($c) > $max) { $errors[] = $l . '.' . $k . ': zu lang (' . mb_strlen($c) . ' von höchstens ' . $max . ' Zeichen).'; continue; }
            $out[$l][$k] = $c;
        }
    }
    return ['texts' => $out, 'errors' => $errors];
}
/** speichern – nur die Besitzerin (prüft auch hier). Nur fehlerfreies JSON; leere Texte setzen auf den Platzhalter zurück. → Meldung */
function pp_texts_save(?array $me, string $json): string {
    if (!pp_is_owner($me)) { pp_refuse($me, 0, 'Texte speichern: nicht die Besitzerin'); throw new PpError('Nur die Besitzerin bearbeitet die 18++-Texte.'); }
    $p = pp_texts_parse($json);
    if ($p['errors']) throw new PpError('Nicht gespeichert: ' . implode(' · ', array_slice($p['errors'], 0, 5)));
    $cur = pp_texts_stored(); $n = 0;
    foreach (PP_TEXT_LANGS as $l) foreach ((array)($p['texts'][$l] ?? []) as $k => $v) { if ($v === '') unset($cur[$l][$k]); else $cur[$l][$k] = $v; $n++; }
    set_setting('pp_texts', json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    pp_log('18++: Texte gespeichert', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'detail' => $n . ' Felder']);
    return 'Texte gespeichert (' . $n . ' Felder).';
}
/** fertiger Grok-Auftrag (DE + EN), der genau diese Schlüssel als JSON füllt – harte Grenzen stehen im Auftrag */
function pp_grok_prompt(): array {
    $keys = []; $keysEn = [];
    foreach (PP_TEXT_KEYS as $k => [$kind, $de, $en]) { $keys[] = '- ' . $k . ' (' . $kind . ', höchstens ' . PP_TEXT_MAX[$kind] . ' Zeichen): ' . $de; $keysEn[] = '- ' . $k . ' (' . $kind . ', max ' . PP_TEXT_MAX[$kind] . ' characters): ' . $en; }
    return [
        'de' => "Schreibe kurze, sachliche Texte für die Antragsseite der Stufe „18++“ (Kink-Bereich nur für verifizierte Erwachsene) der Community-Webseite GhostNode.\n"
            . "Harte Grenzen: nur Erwachsene, nur Einvernehmlichkeit, keine Minderjährigen und nichts, was danach aussieht, keine expliziten Beschreibungen, keine Gewalt ohne Einvernehmen, keine Links.\n"
            . "Antworte NUR mit JSON in genau dieser Form: {\"de\": {…}, \"en\": {…}} mit diesen Schlüsseln (Listen als ein Text mit Zeilenumbrüchen):\n" . implode("\n", $keys)
            . "\nDer Schutzsatz zu Einvernehmlichkeit, Minderjährigen und Not-Aus wird automatisch angehängt – nicht wiederholen.",
        'en' => "Write short, factual texts for the request page of the “18++” tier (kink area only for verified adults) of the community website GhostNode.\n"
            . "Hard limits: adults only, consent only, no minors and nothing that looks like it, no explicit descriptions, no non-consensual violence, no links.\n"
            . "Reply ONLY with JSON exactly like {\"de\": {…}, \"en\": {…}} using these keys (lists as one text with line breaks):\n" . implode("\n", $keysEn)
            . "\nThe protective sentence about consent, minors and panic is appended automatically – do not repeat it.",
    ];
}

// ---------------------------------------------------------------- Team-Tickets

function tt_clean(string $s, bool $multiline = false): string {
    $s = str_replace("\r\n", "\n", $s);
    $s = preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]+/u' : '/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    return trim($s);
}
function tt_get(int $id): ?array {
    $st = site_db()->prepare('SELECT * FROM team_tickets WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r;
}
/** Darf das Konto die Kategorie 18++ sehen/stellen? '' = ja, sonst Grund. Nur mit gültigem Verified 18+, nie bei Not-Aus/Wartung. */
function tt_pp_block(?array $u): string {
    if (!$u || empty($u['id'])) return 'Bitte anmelden.';
    if (!empty($u['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    if ($w = pp_account_block($u)) return $w;
    if (setting('maintenance', '0') === '1' && !acc18_is_real_owner($u)) return 'Wartungsmodus – gerade nicht verfügbar.';
    if (nx_panic_on() && !acc18_is_real_owner($u)) return 'Not-Aus ist an – 18+ ist überall aus.';
    if (!acc18_is_real_owner($u) && !pp_v18_valid((int)$u['id'])) return 'Nur mit gültigem Verified 18+.';
    return '';
}
/** eigene Tickets einer Kategorie (neueste zuerst) */
function tt_mine(int $uid, string $cat, int $limit = 20): array {
    $st = site_db()->prepare('SELECT * FROM team_tickets WHERE user_id = ? AND cat = ? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)));
    $st->execute([$uid, $cat]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/**
 * Ticket bzw. 18++-Antrag stellen. $in: subject/body (Allgemein) bzw. body + rules (18++). $transport für die Team-Mail (Tests: Attrappe).
 * → ['ticket' => Zeile, 'mailed' => bool]. Wirft PpError mit deutscher Meldung.
 */
function tt_create(?array $u, string $cat, array $in, ?int $now = null, ?callable $transport = null): array {
    $now = $now ?? pp_now();
    if (!in_array($cat, TT_OWN, true)) throw new PpError('Diese Kategorie hat ihren eigenen Antrag (Mein Bereich).');
    if (!$u || empty($u['id'])) throw new PpError('Bitte anmelden.');
    if (!empty($u['preview'])) throw new PpError('Nicht während „Ansicht als Rolle“.');
    if ($w = pp_account_block($u)) throw new PpError($w);
    $uid = (int)$u['id'];
    $db = site_db();
    $body = tt_clean((string)($in['body'] ?? ''), true);
    $subject = '';
    if ($cat === 'pp') {
        if ($w = tt_pp_block($u)) throw new PpError($w);
        if (acc18_is_real_owner($u) || pp_active($uid, $now)) throw new PpError('Du hast 18++ schon.');
        $st = $db->prepare("SELECT COUNT(*) FROM team_tickets WHERE user_id = ? AND cat = 'pp' AND status IN ('offen', 'wartet')"); $st->execute([$uid]);
        $open = (int)$st->fetchColumn(); $st->closeCursor();
        if ($open > 0) throw new PpError('Du hast schon einen offenen Antrag – bitte warte auf die Entscheidung.');
        $st = $db->prepare("SELECT MAX(decided_at) FROM team_tickets WHERE user_id = ? AND cat = 'pp' AND status = 'abgelehnt'"); $st->execute([$uid]);
        $last = (int)$st->fetchColumn(); $st->closeCursor();
        if ($last > 0 && $now < $last + PP_COOLDOWN_DAYS * 86400) throw new PpError('Ein neuer Antrag geht ab dem ' . date('d.m.Y', $last + PP_COOLDOWN_DAYS * 86400) . '.');
        if (mb_strlen($body) < PP_BODY_MIN) throw new PpError('Bitte kurz beschreiben (mindestens ' . PP_BODY_MIN . ' Zeichen).');
        if (mb_strlen($body) > PP_BODY_MAX) throw new PpError('Zu lang (höchstens ' . PP_BODY_MAX . ' Zeichen).');
        if (empty($in['rules']) || $in['rules'] === '0') throw new PpError('Bitte bestätige die Regeln.');
        $subject = '18++';
    } else {
        $subject = tt_clean((string)($in['subject'] ?? ''));
        if (mb_strlen($subject) < 3 || mb_strlen($subject) > TT_SUBJ_MAX) throw new PpError('Bitte einen Betreff angeben (3 bis ' . TT_SUBJ_MAX . ' Zeichen).');
        if (mb_strlen($body) < 10 || mb_strlen($body) > TT_BODY_MAX) throw new PpError('Bitte dein Anliegen beschreiben (10 bis ' . TT_BODY_MAX . ' Zeichen).');
        $st = $db->prepare("SELECT COUNT(*) FROM team_tickets WHERE user_id = ? AND cat = 'allgemein' AND status = 'offen'"); $st->execute([$uid]);
        $open = (int)$st->fetchColumn(); $st->closeCursor();
        if ($open >= TT_MAX_OPEN) throw new PpError('Du hast schon ' . TT_MAX_OPEN . ' offene Tickets – bitte warte auf eine Antwort.');
    }
    $db->prepare("INSERT INTO team_tickets (user_id, cat, status, subject, body, rules_ok, created, updated) VALUES (?, ?, 'offen', ?, ?, ?, ?, ?)")
        ->execute([$uid, $cat, $subject, $body, $cat === 'pp' ? PP_RULES_VERSION : 0, $now, $now]);
    $id = (int)$db->lastInsertId();
    if ($cat === 'pp') pp_log('18++-Antrag gestellt', ['actor_id' => $uid, 'actor' => (string)($u['username'] ?? ''), 'target' => 'Antrag #' . $id]);
    else audit('Team-Ticket gestellt', 'Ticket #' . $id, 'info', $u);
    return ['ticket' => tt_get($id), 'mailed' => tt_mail_team($cat, $transport, $now)];
}
/**
 * Mail an team@<Maildomain>: NUR „neuer Antrag – in der Zentrale prüfen“. Kein Text, kein Name, keine 18+-Einzelheiten; nie an die
 * Besitzerin. Mailserver aus → nichts gesendet (false). Fehler stoppen nie das Ticket.
 */
function tt_mail_team(string $cat, ?callable $transport = null, ?int $now = null): bool {
    try {
        require_once __DIR__ . '/inbox.php';
        $dom = mail_domain();
        if ($dom === '') return false;
        $subject = $cat === 'pp' ? 'Neuer 18++-Antrag' : 'Neues Ticket (Allgemein)';
        $body = ($cat === 'pp' ? 'Neuer 18++-Antrag, bitte in der Zentrale prüfen.' : 'Neues Ticket (Allgemein), bitte in der Zentrale prüfen.') . "\n\nGhostNode · Zentrale";
        [, $raw] = mail_build('noreply@' . $dom, 'GhostNode Anträge', ['team@' . $dom], $subject, $body, '', $now);
        [$ok] = ($transport ?? mail_default_transport())('noreply@' . $dom, ['team@' . $dom], $raw);
        return (bool)$ok;
    } catch (Throwable $e) { error_log('adultpp: Team-Mail fehlgeschlagen – ' . $e->getMessage()); return false; }
}
/** neutrale Nachricht ins interne Postfach der Person (ohne Inhalt und ohne 18+-Einzelheiten) */
function tt_notify(int $uid, int $id, ?int $now = null): bool {
    if ($uid <= 0) return false;
    try {
        require_once __DIR__ . '/inbox.php';
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $text = 'Dein Antrag bzw. Ticket #' . $id . ' wurde bearbeitet. Den Stand siehst du unter „Anträge & Tickets“ (antrag.php).';
        $raw = 'From: ' . $enc('GhostNode Team') . ' <noreply@' . inbox_domain() . ">\r\n"
            . 'To: <' . inbox_address($uid) . ">\r\nSubject: " . $enc('Dein Antrag #' . $id . ' wurde bearbeitet') . "\r\nMessage-ID: <tt-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\n"
            . 'Date: ' . date('r', $now ?? pp_now()) . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text));
        return inbox_deliver($raw, inbox_address($uid), $now ?? pp_now()) === INBOX_EX_OK;
    } catch (Throwable $e) { return false; }
}
/** eigenes offenes Ticket zurückziehen */
function tt_cancel(?array $u, int $id, ?int $now = null): string {
    if (!$u || empty($u['id']) || !empty($u['preview'])) throw new PpError('Nicht möglich.');
    $q = site_db()->prepare("UPDATE team_tickets SET status = 'storniert', updated = ? WHERE id = ? AND user_id = ? AND status = 'offen'");
    $q->execute([$now ?? pp_now(), $id, (int)$u['id']]);
    if ($q->rowCount() !== 1) throw new PpError('Ticket nicht (mehr) offen.');
    return 'Zurückgezogen.';
}

/** Darf $me Tickets dieser Kategorie in der Zentrale sehen/entscheiden? 18++: nur die Besitzerin. Allgemein: Besitzerin oder feedback.manage. */
function tt_can_manage(?array $me, string $cat): bool {
    if (!$me || !empty($me['preview']) || empty($me['id'])) return false;
    if ($cat === 'pp') return pp_is_owner($me);
    return $cat === 'allgemein' && (pp_is_owner($me) || in_array(TT_PERM, (array)($me['permissions'] ?? []), true));
}
/** Liste für die Zentrale (wirft ohne Recht) */
function tt_admin_list(?array $me, string $cat, bool $open = true, int $limit = 200): array {
    if (!tt_can_manage($me, $cat)) throw new PpError($cat === 'pp' ? PP_OWNER_ONLY : 'Dafür fehlt das Recht.');
    $st = site_db()->prepare('SELECT * FROM team_tickets WHERE cat = ? AND status ' . ($open ? "IN ('offen', 'wartet')" : "NOT IN ('offen', 'wartet')") . ' ORDER BY id ' . ($open ? 'ASC' : 'DESC') . ' LIMIT ' . max(1, min(500, $limit)));
    $st->execute([$cat]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function tt_open_count(string $cat): int {
    try { $st = site_db()->prepare("SELECT COUNT(*) FROM team_tickets WHERE cat = ? AND status = 'offen'"); $st->execute([$cat]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n; }
    catch (Throwable $e) { return 0; }
}
/** 18++-Antrag annehmen = Vergabe (pp_grant mit allen Prüfungen, Step-up) */
function pp_ticket_accept(?array $me, int $id, array $in, ?int $now = null): string {
    $r = tt_get($id);
    if (!pp_is_owner($me)) { pp_refuse($me, $r ? (int)$r['user_id'] : 0, 'Antrag annehmen: nicht die Besitzerin'); throw new PpError(PP_OWNER_ONLY); }
    if (!$r || (string)$r['cat'] !== 'pp' || (string)$r['status'] !== 'offen') throw new PpError('Antrag nicht (mehr) offen – bitte neu laden.');
    return pp_grant($me, ['uid' => (int)$r['user_id']] + $in, $id, $now);
}
/** Ticket ablehnen (18++: nur Besitzerin, Begründung optional) bzw. allgemeines Ticket beantworten/schließen */
function tt_decide(?array $me, int $id, string $status, string $answer = '', ?int $now = null): string {
    $now = $now ?? pp_now();
    $r = tt_get($id);
    $cat = $r ? (string)$r['cat'] : '';
    if (!$r || !tt_can_manage($me, $cat)) {
        if ($cat === 'pp' || !$r) pp_refuse($me, $r ? (int)$r['user_id'] : 0, 'Ticket entscheiden: kein Recht');
        else audit('Team-Ticket: Aktion verweigert', 'Ticket #' . $id, 'security', $me);
        throw new PpError($cat === 'pp' ? PP_OWNER_ONLY : 'Dafür fehlt das Recht.');
    }
    $allowed = $cat === 'pp' ? ['abgelehnt'] : ['erledigt', 'abgelehnt'];
    if (!in_array($status, $allowed, true)) throw new PpError('Unbekannte Entscheidung.');
    $answer = tt_clean($answer, true);
    if (mb_strlen($answer) > PP_NOTE_MAX * 3) throw new PpError('Antwort zu lang (höchstens ' . (PP_NOTE_MAX * 3) . ' Zeichen).');
    $q = site_db()->prepare("UPDATE team_tickets SET status = ?, answer = ?, decided_by = ?, decided_at = ?, updated = ? WHERE id = ? AND status IN ('offen', 'wartet')");
    $q->execute([$status, $answer, (int)$me['id'], $now, $now, $id]);
    if ($q->rowCount() !== 1) throw new PpError('Ticket nicht (mehr) offen – bitte neu laden.');
    if ($cat === 'pp') pp_log('18++-Antrag abgelehnt', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => 'Antrag #' . $id, 'detail' => $answer, 'level' => 'warn']);
    else audit('Team-Ticket ' . $status, 'Ticket #' . $id, 'info', $me);
    tt_notify((int)$r['user_id'], $id, $now);
    return 'Ticket #' . $id . ': ' . (TT_STATES[$status] ?? $status) . '.';
}
