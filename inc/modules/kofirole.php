<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Ko-fi-Spende → Dank-Abzeichen „Supporter“ für 1 Monat (freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung – keine Rechte, keine Vorteile auf der Webseite; Dankeschön nur auf Discord: Rolle + Kanal, Besitzerin 2026-12-25;
 * eigene Umsetzung für GhostNode; Ko-fi-Webhook-Felder nach der öffentlichen
 * Ko-fi-Dokumentation „Webhooks“ – kein fremder Code).
 *
 * Ablauf (aus kofi.php → vip_kofi_handle, NACH Token-Prüfung und Replay-Schutz über message_id):
 *  - Besitzerin 2026-12-12: keine Mitgliedschafts-Stufen mehr. type = „Donation“ (oder „Subscription“ – Altfälle, Stufe egal) mit
 *    amount ≥ Mindestbetrag (Einstellung, Standard 5,00) in currency = „EUR“ → Rolle vergeben bzw. verlängern: 31 Tage ab der Zahlung,
 *    nie verkürzt; mehrere Spenden addieren sich NICHT (höchstens 31 Tage ab der letzten Zahlung).
 *  - Andere Währung oder unlesbarer Betrag: nie umrechnen, nie automatisch vergeben – Eintrag „unklar“ in der Zuordnungsliste für die Besitzerin.
 *  - Unter dem Mindestbetrag: keine Rolle, nur ein Dank im Protokoll (Code bleibt ungenutzt).
 *  - Zuordnung zum Konto NUR sicher: (a) Verknüpfungs-Code GN-XXXX-XXXX aus „Mein Bereich → 💖 Ko-fi“ in der Ko-fi-Nachricht
 *    (zufällig, nur als HMAC gespeichert, 30 Tage gültig, einmalig), (b) früher sicher verknüpfte Ko-fi-E-Mail (nur HMAC am Konto).
 *    Nie über den Anzeigenamen und nie über Konto-/Newsletter-E-Mails (Sicherheitsprüfung 2026-12-11). Sonst: Eintrag „wartet auf Verknüpfung“ – die Besitzerin bzw. ein RootAdmin ordnet in der Zentrale zu.
 *  - Ablauf 31 Tage nach der letzten Zahlung (täglicher Task „kofirole“); jede weitere Spende ab dem Mindestbetrag verlängert. Entzogen wird nur, was
 *    Ko-fi selbst vergeben hat (Herkunft „kofi“) – von Hand vergebene bzw. schon vorhandene Rolle bleibt.
 *  - Schutz: die Rolle darf keine Rechte tragen (KOFI_ROLE_ALLOWED_PERMS = []), nie Systemrolle/18+; Besitzerin, Admins (Systemrolle) und gesperrte Konten bekommen nur einen
 *    Vermerk, keine Rollenänderung; während des Not-Aus (Panik) wird nichts vergeben, die Zahlung wird vorgemerkt.
 *  - Shop-Bestellungen landen nicht in der VIP-Liste, sondern in einer eigenen Liste (Zeit, Ko-fi-Name, Artikel – keine Adressen).
 *  - Audit-Log ohne E-Mail und ohne Ko-fi-Namen; die E-Mail wird nie im Klartext gespeichert.
 */
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/../core/roles.php';

const KR_SCHEMA = '2';   // Stufe 2: message_id-Prüfsumme (mid) eindeutig in kofi_pending und kofi_shop
const KR_DAYS = 31;                // Tage nach der letzten Zahlung (Besitzerin 2026-12-12: „1 Monat“)
const KR_MIN_DEFAULT_CENTS = 500;  // Mindestbetrag in Cent (5,00 €), einstellbar in der Zentrale
const KR_MIN_MAX_CENTS = 100000;   // höchstens 1000,00 € als Mindestbetrag
const KR_TYPES = ['Donation', 'Subscription'];   // Subscription nur für Altfälle (Stufe wird nicht mehr geprüft)
const KR_CURRENCY = 'EUR';
const KR_CODE_DAYS = 30;           // Gültigkeit eines Verknüpfungs-Codes
const KR_CODE_ALPHA = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';   // ohne 0/O, 1/I/L
const KR_KEEP_SHOP_DAYS = 180;     // Shop-Bestellungen
const KR_KEEP_DONE_DAYS = 90;      // erledigte/verworfene „wartet“-Einträge
const KR_KEEP_OPEN_DAYS = 180;     // offene „wartet“-Einträge
const KR_SYS = ['id' => null, 'username' => 'ko-fi'];
/**
 * Positivliste (Besitzerin, 2026-12-12 – ersetzt die Fassung vom 2026-12-11): die automatisch vergebene Rolle darf KEIN Recht tragen.
 * Ko-fi ist ein freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung – „Supporter“ ist nur noch ein Dank-Abzeichen. Gameserver
 * (panel.access) und mehr Speicher gibt es ausschließlich auf Antrag und Genehmigung (inc/modules/gsantrag.php), nie für Geld.
 * Trägt die Rolle doch ein Recht (z. B. von Hand ergänzt), vergibt Ko-fi sie nicht mehr und entzieht die bisher vergebene (Aufgabe „kofirole“).
 */
const KOFI_ROLE_ALLOWED_PERMS = [];

function kr_db(): PDO { kr_schema(); return site_db(); }
/**
 * Sicherheitsprüfung 2026-12-12: die einmalige Übernahme der Supporter (inc/modules/gsantrag.php, gsa_seed) muss VOR jeder Prüfung der
 * Positivliste laufen. Sonst sähe z. B. die tägliche Aufgabe „kofirole“ die Rolle „Supporter“ noch mit panel.access (KOFI_ROLE_ALLOWED_PERMS = [])
 * und entzöge allen Ko-fi-Supportern die Rolle – die Übernahme fände sie danach nicht mehr („niemand verliert etwas“).
 */
function kr_seed_first(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try { require_once __DIR__ . '/gsantrag.php'; gsa_schema(); } catch (Throwable $e) { error_log('kofirole: Übernahme der Anträge: ' . $e->getMessage()); }
}

/** Tabellen (additiv, idempotent; SQLite und MySQL über die Db-Übersetzung) */
function kr_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('kofirole_schema', '0') === KR_SCHEMA && in_array('kofi_members', db_tables($db), true)) return;
    // Stufe 1 (+ mid für Neuanlagen): erst alle Tabellen, dann Spalten, dann Indizes – die MySQL-Übersetzung liest die Spaltentypen beim ersten Index
    $db->exec("CREATE TABLE IF NOT EXISTS kofi_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, code_hash TEXT NOT NULL UNIQUE,
        created INTEGER NOT NULL DEFAULT 0, expires INTEGER NOT NULL DEFAULT 0, used INTEGER NOT NULL DEFAULT 0)");
    // je Konto: Stand der Ko-fi-Mitgliedschaft. origin = kofi (Ko-fi hat die Rolle vergeben) | hand (Rolle war schon da) ; state = aktiv | vermerk | abgelaufen
    $db->exec("CREATE TABLE IF NOT EXISTS kofi_members (user_id INTEGER PRIMARY KEY, mkey TEXT NOT NULL DEFAULT '', state TEXT NOT NULL DEFAULT 'aktiv',
        origin TEXT NOT NULL DEFAULT 'kofi', role_id INTEGER NOT NULL DEFAULT 0, first_paid INTEGER NOT NULL DEFAULT 0, last_paid INTEGER NOT NULL DEFAULT 0,
        expires INTEGER NOT NULL DEFAULT 0, tier TEXT NOT NULL DEFAULT '', via TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0)");
    // offene Zahlungen: reason = link (keine sichere Zuordnung) | panik (Not-Aus – vorgemerkt) | pruefen (Zeitstempel fehlt/alt) ; status = offen | erledigt | verworfen
    $db->exec("CREATE TABLE IF NOT EXISTS kofi_pending (id INTEGER PRIMARY KEY AUTOINCREMENT, mkey TEXT NOT NULL DEFAULT '', kofi_name TEXT NOT NULL DEFAULT '',
        tier TEXT NOT NULL DEFAULT '', paid INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL DEFAULT 'link', user_id INTEGER NOT NULL DEFAULT 0, hint TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'offen', done_by INTEGER NOT NULL DEFAULT 0, done_at INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, mid TEXT)");
    $db->exec("CREATE TABLE IF NOT EXISTS kofi_shop (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL DEFAULT 0, kofi_name TEXT NOT NULL DEFAULT '',
        items TEXT NOT NULL DEFAULT '', amount TEXT NOT NULL DEFAULT '', currency TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, mid TEXT)");
    // Stufe 2 (additiv): mid = SHA-256 der Ko-fi-message_id; NULL bei Altbeständen (mehrere NULL sind in UNIQUE erlaubt – SQLite und MySQL)
    foreach (['kofi_pending', 'kofi_shop'] as $t) if (!in_array('mid', db_columns($db, $t), true)) $db->exec("ALTER TABLE $t ADD COLUMN mid TEXT");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_kofi_codes_user ON kofi_codes (user_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_kofi_members_mkey ON kofi_members (mkey)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_kofi_pending_status ON kofi_pending (status, reason)');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_kofi_pending_mid ON kofi_pending (mid)');
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_kofi_shop_mid ON kofi_shop (mid)');
    set_setting('kofirole_schema', KR_SCHEMA);
}

// ---------------------------------------------------------------- Einstellungen & Hilfen

function kr_on(): bool { return setting('kofi_role_on', '1') === '1'; }
function kr_days(): int { return KR_DAYS; }
/** Mindestbetrag in Cent (Einstellung kofi_role_min_cents, Standard 500 = 5,00 €) */
function kr_min_cents(): int { $v = (int)setting('kofi_role_min_cents', (string)KR_MIN_DEFAULT_CENTS); return $v >= 1 && $v <= KR_MIN_MAX_CENTS ? $v : KR_MIN_DEFAULT_CENTS; }
/** Cent als Text „5,00 €“ */
function kr_eur(int $cents): string { return number_format($cents / 100, 2, ',', '.') . ' €'; }
/** Betrag aus Ko-fi („5.00“, „5“, „5,5“) → Cent oder null (unlesbar) */
function kr_cents(string $a): ?int {
    $a = trim($a);
    if (!preg_match('/^(\d{1,7})(?:[.,](\d{1,2}))?$/', $a, $m)) return null;
    return (int)$m[1] * 100 + (isset($m[2]) ? (int)str_pad($m[2], 2, '0') : 0);
}
function kr_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }   // Not-Aus der Webseite (wie upl_panic/nx_panic_on)
/** Ko-fi-Name nur zur Anzeige in der Zentrale: ohne Steuerzeichen, max. 64 */
function kr_clean(string $s, int $max = 64): string { return trim(mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? ''), 0, $max)); }
/** HMAC der Ko-fi-E-Mail (nie Klartext) – '' ohne gültige Adresse */
function kr_mkey(string $mail): string {
    $mail = strtolower(trim($mail));
    if ($mail === '' || strlen($mail) > 254 || !filter_var($mail, FILTER_VALIDATE_EMAIL)) return '';
    return hash_hmac('sha256', 'mail|' . $mail, crypto_key('kofi-link'));
}
function kr_code_hash(string $code): string { return hash_hmac('sha256', 'code|' . strtoupper($code), crypto_key('kofi-link')); }
/** Zahlungszeitpunkt: Ko-fi-„timestamp“, aber nie in der Zukunft und nie älter als 40 Tage (sonst jetzt) – nur für Anzeige/Shop */
function kr_paid_at(array $j, int $now): int { return kr_paid_check($j, $now)[1] ? kr_paid_check($j, $now)[0] : $now; }
/** Zeitstempel prüfen → [Zeit, plausibel?]: fehlt, älter als 40 Tage oder mehr als 5 Min. in der Zukunft = nicht plausibel (→ zur Prüfung vormerken) */
function kr_paid_check(array $j, int $now): array {
    $ts = (int)strtotime((string)($j['timestamp'] ?? ''));
    if ($ts <= 0) return [$now, false];
    if ($ts > $now + 300 || $ts < $now - 40 * 86400) return [$ts, false];
    return [min($ts, $now), true];
}
/** SHA-256 der Ko-fi-message_id (wie vip_kofi_seen) – Schlüssel gegen doppelte Einträge */
function kr_mid(array $j): ?string { $m = (string)($j['message_id'] ?? ''); return $m === '' ? null : hash('sha256', 'kofi|' . $m); }

/** die Supporter-Rolle (Kennung „supporter“, sonst Name „Supporter“) */
function kr_role(): ?array {
    $r = role_by_slug('supporter');
    if ($r) return $r;
    $st = site_db()->prepare('SELECT * FROM roles WHERE name = ? ORDER BY id LIMIT 1'); $st->execute(['Supporter']);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** Darf diese Rolle automatisch vergeben werden? → '' oder Grund (nur Rechte aus KOFI_ROLE_ALLOWED_PERMS, nie System, nie 18+) */
function kr_role_why(?array $r): string {
    kr_seed_first();
    if (!$r) return 'Rolle „Supporter“ gibt es nicht.';
    if ((int)$r['is_system'] === 1 || role_is_super($r)) return 'Die Rolle ist eine Systemrolle.';
    if ((string)($r['slug'] ?? '') === 'verified18') return 'Die Rolle betrifft 18+.';
    if (!in_array(role_kind($r), ['normal', 'verwaltet'], true)) return 'Die Rolle ist ein Trenner oder eine Farbrolle.';
    $bad = array_values(array_diff(role_permissions((int)$r['id']), KOFI_ROLE_ALLOWED_PERMS));
    if ($bad) return 'Die Rolle gibt Rechte (' . implode(', ', array_slice($bad, 0, 3)) . ') – Ko-fi vergibt nur ein Dank-Abzeichen ohne Rechte' . (KOFI_ROLE_ALLOWED_PERMS ? ' (erlaubt höchstens: ' . implode(', ', KOFI_ROLE_ALLOWED_PERMS) . ')' : '') . '. Gameserver und Speicher gibt es nur auf Antrag.';
    return '';
}
/** Besitzerin, Admins (Systemrolle), RootAdmin und gesperrte Konten: nur Vermerk → '' oder Grund */
function kr_protected_why(array $u): string {
    $uid = (int)$u['id'];
    if ($uid === roles_owner_id()) return 'Besitzerin';
    foreach (roles_user_rows($uid) as $r) if ((int)$r['is_system'] === 1) return 'Admin/Systemrolle';
    try { if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/../admin/server_tab.php'; if (sv_is_superuser($u)) return 'RootAdmin'; } catch (Throwable $e) { /* ohne Server-Bereich */ }
    if (empty($u['active'])) return 'Konto gesperrt/inaktiv';
    return '';
}
function kr_has_role(int $uid, int $rid): bool {
    $st = site_db()->prepare('SELECT 1 FROM user_roles WHERE user_id = ? AND role_id = ?'); $st->execute([$uid, $rid]);
    $v = (bool)$st->fetchColumn(); $st->closeCursor();
    return $v;
}
function kr_member(int $uid): ?array {
    $st = kr_db()->prepare('SELECT * FROM kofi_members WHERE user_id = ?'); $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** Ist die Ko-fi-Mitgliedschaft aktiv (für den Abgleich der verwalteten Rolle)? Fehler → false */
function kr_active(int $uid, ?int $now = null): bool {
    try { $m = kr_member($uid); } catch (Throwable $e) { return false; }
    if (!$m || $m['state'] !== 'aktiv' || (int)$m['expires'] <= ($now ?? time())) return false;
    try { return kr_role_why(kr_role()) === ''; } catch (Throwable $e) { return false; }   // Positivliste verletzt → zählt nicht (Rolle wird entzogen)
}
function kr_label(int $uid): string { $u = user_load($uid); return $u ? '@' . $u['username'] : '#' . $uid; }

// ---------------------------------------------------------------- Verknüpfungs-Code (Profil)

/** neuen Code erzeugen (alte, unbenutzte Codes des Kontos verfallen) → Klartext – wird nur dieses eine Mal gezeigt */
function kr_code_new(int $uid, ?int $now = null): string {
    $now = $now ?? time();
    if ($uid <= 0) throw new InvalidArgumentException('Bitte anmelden.');
    $db = kr_db();
    $db->prepare('DELETE FROM kofi_codes WHERE user_id = ? AND used = 0')->execute([$uid]);
    $a = KR_CODE_ALPHA; $n = strlen($a); $s = '';
    for ($i = 0; $i < 8; $i++) $s .= $a[random_int(0, $n - 1)];
    $code = 'GN-' . substr($s, 0, 4) . '-' . substr($s, 4, 4);
    $db->prepare('INSERT INTO kofi_codes (user_id, code_hash, created, expires, used) VALUES (?, ?, ?, ?, 0)')->execute([$uid, kr_code_hash($code), $now, $now + KR_CODE_DAYS * 86400]);
    audit('Ko-fi: Verknüpfungs-Code erzeugt', 'gültig bis ' . date('d.m.Y', $now + KR_CODE_DAYS * 86400), 'info', user_load($uid) ?? ['id' => $uid, 'username' => '']);
    return $code;
}
/** gültiger (unbenutzter, nicht abgelaufener) Code des Kontos? → Ablauf oder 0 */
function kr_code_valid_until(int $uid, ?int $now = null): int {
    $st = kr_db()->prepare('SELECT MAX(expires) FROM kofi_codes WHERE user_id = ? AND used = 0 AND expires > ?'); $st->execute([$uid, $now ?? time()]);
    $v = (int)$st->fetchColumn(); $st->closeCursor();
    return $v;
}
/** Code aus der Nachricht einlösen (einmalig) → Konto-ID oder 0 */
function kr_code_redeem(string $msg, int $now): int {
    if (!preg_match_all('/\bGN-([A-Z0-9]{4})-([A-Z0-9]{4})\b/i', $msg, $m, PREG_SET_ORDER)) return 0;
    $db = kr_db();
    foreach (array_slice($m, 0, 3) as $x) {
        $code = 'GN-' . strtoupper($x[1]) . '-' . strtoupper($x[2]);
        $st = $db->prepare('SELECT id, user_id FROM kofi_codes WHERE code_hash = ? AND used = 0 AND expires > ?'); $st->execute([kr_code_hash($code), $now]);
        $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$row) continue;
        $up = $db->prepare('UPDATE kofi_codes SET used = ? WHERE id = ? AND used = 0'); $up->execute([$now, (int)$row['id']]);
        if ($up->rowCount() === 1) return (int)$row['user_id'];
    }
    return 0;
}

// ---------------------------------------------------------------- Zuordnung

/** Konto über einen früher sicher verknüpften E-Mail-Hash → Konto-ID oder 0 */
function kr_mkey_match(string $mkey): int {
    if ($mkey === '') return 0;
    $st = kr_db()->prepare('SELECT user_id FROM kofi_members WHERE mkey = ?'); $st->execute([$mkey]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    return count($ids) === 1 && user_load($ids[0]) ? $ids[0] : 0;
}
/**
 * sichere Zuordnung einer Zustellung → [Konto-ID, Weg code|verknuepft] oder [0, ''].
 * Kein Abgleich über Newsletter-/Konto-E-Mails (Sicherheitsprüfung 2026-12-11: eine fremde Adresse ließ sich an ein Konto hängen) – sonst Zuordnung von Hand.
 */
function kr_match(array $j, int $now): array {
    if ($uid = kr_code_redeem((string)($j['message'] ?? ''), $now)) return [$uid, 'code'];
    $mkey = kr_mkey((string)($j['email'] ?? ''));
    if ($uid = kr_mkey_match($mkey)) return [$uid, 'verknuepft'];
    return [0, ''];
}

// ---------------------------------------------------------------- Vergeben / Verlängern

/** Ko-fi-Mitgliedschaft am Konto vermerken und – wenn erlaubt – die Rolle vergeben/verlängern → Ergebnis-Text */
function kr_grant(int $uid, int $paid, string $tier, string $via, string $mkey, int $now, ?array $actor = null): string {
    $db = kr_db();
    $u = user_load($uid);
    if (!$u) throw new InvalidArgumentException('Konto nicht gefunden.');
    $days = kr_days();
    $old = kr_member($uid);
    $exp = max($old && $old['state'] !== 'abgelaufen' ? (int)$old['expires'] : 0, $paid + $days * 86400);
    if ($exp <= $now) return 'abgelaufen';   // (vorgemerkte) Zahlung ist schon älter als die Laufzeit
    if ($mkey !== '') $db->prepare("UPDATE kofi_members SET mkey = '' WHERE mkey = ? AND user_id <> ?")->execute([$mkey, $uid]);   // eine Ko-fi-E-Mail gehört zu genau einem Konto
    $role = kr_role();
    $why = kr_protected_why($u);
    $rwhy = $why === '' ? kr_role_why($role) : '';
    $state = 'aktiv'; $origin = $old['origin'] ?? 'kofi'; $note = '';
    $who = $actor ?? KR_SYS;
    if ($why !== '' || $rwhy !== '') {
        $state = 'vermerk'; $note = $why !== '' ? $why : $rwhy;
        if ($old && $old['state'] === 'aktiv' && $old['origin'] === 'kofi' && kr_revoke($uid, $old))   // vorher von Ko-fi vergeben → sofort weg
            audit('Ko-fi: Supporter-Rolle entzogen', kr_label($uid) . ' – ' . $note, 'security', $who);
        audit('Ko-fi: Supporter nur vermerkt', kr_label($uid) . ' – ' . $note . ' – keine Rollenänderung, bis ' . date('d.m.Y', $exp), $rwhy !== '' ? 'security' : 'info', $who);
    } else {
        $rid = (int)$role['id'];
        $had = kr_has_role($uid, $rid);
        $ours = $old && $old['state'] === 'aktiv' && $old['origin'] === 'kofi' && (int)$old['role_id'] === $rid;
        if (!$had) {
            $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, $rid]);
            roles_sync_compat($uid);
            $origin = 'kofi';
        } else $origin = $ours ? 'kofi' : 'hand';   // war schon da (von Hand bzw. Nexus) → wird nie automatisch entzogen
        audit($had ? 'Ko-fi: Supporter verlängert' : 'Ko-fi: Supporter-Rolle vergeben', $role['name'] . ' → ' . kr_label($uid) . ' bis ' . date('d.m.Y', $exp) . ' (' . $via . ($origin === 'hand' ? ', Rolle war schon da' : '') . ')', 'info', $who);
    }
    $row = [$mkey !== '' ? $mkey : (string)($old['mkey'] ?? ''), $state, $origin, (int)($role['id'] ?? 0), $old ? min((int)$old['first_paid'] ?: $paid, $paid) : $paid,
            max((int)($old['last_paid'] ?? 0), $paid), $exp, mb_substr($tier, 0, 60), $via, $note, $now];
    if ($old) $db->prepare('UPDATE kofi_members SET mkey = ?, state = ?, origin = ?, role_id = ?, first_paid = ?, last_paid = ?, expires = ?, tier = ?, via = ?, note = ?, updated = ? WHERE user_id = ?')->execute(array_merge($row, [$uid]));
    else $db->prepare('INSERT INTO kofi_members (mkey, state, origin, role_id, first_paid, last_paid, expires, tier, via, note, updated, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute(array_merge($row, [$uid]));
    return $state;
}

/** Eintrag „wartet“ anlegen → ID */
function kr_pending_add(string $reason, array $j, int $paid, int $uid, string $mkey, int $now, string $hint = '', string $tier = ''): int {
    $msg = (string)($j['message'] ?? '');
    if ($hint === '') $hint = $reason === 'pruefen' ? 'Zeitstempel der Zahlung fehlt oder ist unplausibel – bitte in Ko-fi prüfen'
        : (preg_match('/\bGN-[A-Z0-9]{4}-[A-Z0-9]{4}\b/i', $msg) ? 'Code in der Nachricht ungültig, abgelaufen oder schon benutzt' : '');
    $mid = kr_mid($j);
    if ($mid !== null) {   // gleiche Zustellung noch einmal (z. B. nach Fehler neu zugestellt) → derselbe Eintrag
        $st = kr_db()->prepare('SELECT id FROM kofi_pending WHERE mid = ?'); $st->execute([$mid]); $id = (int)$st->fetchColumn(); $st->closeCursor();
        if ($id) return $id;
    }
    kr_db()->prepare('INSERT OR IGNORE INTO kofi_pending (mkey, kofi_name, tier, paid, reason, user_id, hint, status, created, mid) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$mkey, kr_clean((string)($j['from_name'] ?? '')), $tier !== '' ? $tier : kr_clean((string)($j['tier_name'] ?? ''), 60), $paid, $reason, $uid, mb_substr($hint, 0, 300), 'offen', $now, $mid]);
    $st = kr_db()->prepare('SELECT id FROM kofi_pending WHERE ' . ($mid !== null ? 'mid = ?' : 'id = ?')); $st->execute([$mid ?? (int)kr_db()->lastInsertId()]);
    $id = (int)$st->fetchColumn(); $st->closeCursor();
    return $id;
}

/**
 * Zustellung verarbeiten (Token und Replay sind schon geprüft) → Kurztext fürs Protokoll oder '' (nicht zuständig).
 * Wirft nie für „normale“ Fälle; Fehler fängt der Aufrufer ab.
 */
function kr_handle(array $j, ?int $now = null): string {
    $now = $now ?? time();
    $type = (string)($j['type'] ?? '');
    if ($type === 'Shop Order') return kr_shop_add($j, $now);
    if (!kr_on() || !in_array($type, KR_TYPES, true)) return '';
    $tier = $type === 'Subscription' ? 'Spende (Abo, alt)' : 'Spende';
    $cents = kr_cents((string)($j['amount'] ?? ''));
    $cur = strtoupper(trim((string)($j['currency'] ?? '')));
    $unclear = $cur !== KR_CURRENCY || $cents === null;
    if (!$unclear && $cents < kr_min_cents()) {   // unter dem Mindestbetrag: keine Rolle, nur Dank (kein Name, kein Betrag im Protokoll)
        audit('Ko-fi: Spende – danke', 'unter dem Mindestbetrag (' . kr_eur(kr_min_cents()) . ') – kein Dank-Abzeichen', 'info', KR_SYS);
        return 'Spende: danke (unter dem Mindestbetrag, keine Rolle)';
    }
    // eine Transaktion: Code-Einlösung, Vergabe und Einträge gemeinsam – bei einem Fehler bleibt der Code gültig (Ko-fi stellt neu zu)
    $db = kr_db();
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try { $r = $unclear ? kr_handle_unclear($j, $tier, $cur, $now) : kr_handle_sub($j, $tier, $now); if ($own) $db->commit(); return $r; }
    catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
}
/** andere Währung / Betrag unlesbar: nie umrechnen, nie automatisch vergeben → Eintrag „unklar“ für die Besitzerin (Konto vorbelegt, wenn sicher zugeordnet) */
function kr_handle_unclear(array $j, string $tier, string $cur, int $now): string {
    [$paid, $plausible] = kr_paid_check($j, $now);
    $mkey = kr_mkey((string)($j['email'] ?? ''));
    [$uid] = kr_match($j, $now);
    $amt = preg_match('/^\d{1,7}(?:[.,]\d{1,2})?$/', trim((string)($j['amount'] ?? ''))) ? trim((string)$j['amount']) : '?';
    $cur = preg_match('/^[A-Z]{3}$/', $cur) ? $cur : '?';
    $hint = 'Betrag unklar: ' . $amt . ' ' . $cur . ' – nicht umgerechnet; Dank-Abzeichen nur, wenn du es selbst prüfst (ab ' . kr_eur(kr_min_cents()) . ')';
    $id = kr_pending_add('unklar', $j, $plausible ? $paid : $now, $uid, $mkey, $now, $hint, $tier);
    audit('Ko-fi: Spende zur Prüfung (Betrag unklar)', 'Eintrag #' . $id . ($uid > 0 ? ' – ' . kr_label($uid) : ''), 'info', KR_SYS);
    return 'Spende: zur Prüfung (Betrag unklar)';
}
function kr_handle_sub(array $j, string $tier, int $now): string {
    [$paid, $plausible] = kr_paid_check($j, $now);
    $mkey = kr_mkey((string)($j['email'] ?? ''));
    [$uid, $via] = kr_match($j, $now);
    if ($uid > 0 && !$plausible) {   // fehlender/alter Zeitstempel: nicht automatisch voll verlängern
        $id = kr_pending_add('pruefen', $j, $now, $uid, $mkey, $now, '', $tier);
        audit('Ko-fi: Supporter zur Prüfung vorgemerkt', kr_label($uid) . ' – Eintrag #' . $id . ' (Zeitstempel fehlt/unplausibel)', 'warn', KR_SYS);
        return 'Supporter: zur Prüfung vorgemerkt';
    }
    if ($uid <= 0) {
        // ohne Zuordnung: unplausibler Zeitstempel nie übernehmen – als „prüfen“ vormerken (Laufzeit dann ab der Freigabe)
        $id = kr_pending_add($plausible ? 'link' : 'pruefen', $j, $plausible ? $paid : $now, 0, $mkey, $now, '', $tier);
        audit('Ko-fi: Supporter wartet auf Verknüpfung', 'Eintrag #' . $id . ' (keine sichere Zuordnung)', 'info', KR_SYS);
        return 'Supporter: wartet auf Verknüpfung';
    }
    if (kr_panic()) {
        $id = kr_pending_add('panik', $j, $paid, $uid, $mkey, $now, '', $tier);
        audit('Ko-fi: Supporter vorgemerkt (Not-Aus)', kr_label($uid) . ' – Eintrag #' . $id . ', wird nach dem Not-Aus angewendet', 'warn', KR_SYS);
        return 'Supporter: vorgemerkt (Not-Aus)';
    }
    $st = kr_grant($uid, $paid, $tier, $via, $mkey, $now);
    return 'Supporter: ' . $st;
}

// ---------------------------------------------------------------- Shop-Bestellungen

/** Shop-Bestellung merken: Zeit, Ko-fi-Name, Artikel (Code/Variante × Anzahl), Betrag – nie Adresse/E-Mail/Telefon */
function kr_shop_add(array $j, int $now): string {
    $items = [];
    foreach (array_slice(is_array($j['shop_items'] ?? null) ? $j['shop_items'] : [], 0, 20) as $it) {
        if (!is_array($it)) continue;
        $name = kr_clean((string)($it['variation_name'] ?? '') ?: (string)($it['direct_link_code'] ?? ''), 60);
        $items[] = ($name !== '' ? $name : 'Artikel') . ' × ' . max(1, min(999, (int)($it['quantity'] ?? 1)));
    }
    $amount = preg_match('/^\d{1,7}(?:[.,]\d{1,2})?$/', trim((string)($j['amount'] ?? ''))) ? trim((string)$j['amount']) : '';
    $cur = preg_match('/^[A-Z]{3}$/', (string)($j['currency'] ?? '')) ? (string)$j['currency'] : '';
    $mid = kr_mid($j);
    if ($mid !== null) { $st = kr_db()->prepare('SELECT 1 FROM kofi_shop WHERE mid = ?'); $st->execute([$mid]); $dup = (bool)$st->fetchColumn(); $st->closeCursor(); if ($dup) return 'Shop-Bestellung schon gemerkt'; }
    kr_db()->prepare('INSERT OR IGNORE INTO kofi_shop (ts, kofi_name, items, amount, currency, created, mid) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([kr_paid_at($j, $now), kr_clean((string)($j['from_name'] ?? '')), mb_substr(implode(', ', $items), 0, 500), $amount, $cur, $now, $mid]);
    audit('Ko-fi: Shop-Bestellung', count($items) . ' Artikel', 'info', KR_SYS);
    return 'Shop-Bestellung gemerkt';
}
function kr_shop_list(int $limit = 100): array {
    return kr_db()->query('SELECT * FROM kofi_shop ORDER BY ts DESC, id DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Zentrale: zuordnen / verwerfen

/** Wer darf Ko-fi-Zahlungen Konten zuordnen (= Rollen vergeben)? Nur die Besitzerin und RootAdmin – nie in „Ansicht als Rolle“ */
function kr_can_assign(?array $actor): bool {
    if (!$actor || empty($actor['id']) || !empty($actor['preview'])) return false;
    if (roles_is_owner($actor)) return true;
    try {
        if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/../admin/server_tab.php';
        return sv_is_superuser($actor);
    } catch (Throwable $e) { return false; }
}
function kr_need_assign(?array $actor, string $what): void {
    if (kr_can_assign($actor)) return;
    audit('Ko-fi: Aktion verweigert', $what . ' – nur Besitzerin/RootAdmin', 'security', $actor);
    throw new InvalidArgumentException('Diese Ko-fi-Aktion dürfen nur die Besitzerin und RootAdmin ausführen.');
}
function kr_pending_list(string $status = 'offen'): array {
    $st = kr_db()->prepare('SELECT * FROM kofi_pending WHERE status = ? ORDER BY created DESC, id DESC LIMIT 200'); $st->execute([$status]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function kr_pending(int $id): ?array {
    $st = kr_db()->prepare('SELECT * FROM kofi_pending WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** Konto aus der Eingabe „@name“, „name“ oder „#12“ */
function kr_find_user(string $q): ?array {
    $q = trim($q);
    if (preg_match('/^#?(\d{1,10})$/', $q, $m)) return user_load((int)$m[1]);
    $q = ltrim($q, '@');
    if ($q === '' || mb_strlen($q) > 64) return null;
    $st = site_db()->prepare('SELECT id FROM users WHERE username = ? COLLATE NOCASE'); $st->execute([$q]);
    $id = (int)$st->fetchColumn(); $st->closeCursor();
    return $id ? user_load($id) : null;
}
/** wartenden Eintrag einem Konto zuordnen (merkt die E-Mail-Prüfsumme fürs nächste Mal) → Text */
function kr_assign(array $actor, int $pid, string $who, ?int $now = null): string {
    $now = $now ?? time();
    kr_need_assign($actor, 'Zuordnung #' . $pid);
    $p = kr_pending($pid);
    if (!$p || $p['status'] !== 'offen' || !in_array($p['reason'], ['link', 'pruefen', 'unklar'], true)) throw new InvalidArgumentException('Eintrag nicht (mehr) offen – bitte neu laden.');
    $u = kr_find_user($who);
    if (!$u) throw new InvalidArgumentException('Konto nicht gefunden (Benutzername oder #ID).');
    if (kr_panic()) {   // Not-Aus: Zuordnung merken, Rolle erst danach (Task „kofirole“)
        kr_db()->prepare("UPDATE kofi_pending SET reason = 'panik', user_id = ? WHERE id = ?")->execute([(int)$u['id'], $pid]);
        audit('Ko-fi: Zahlung zugeordnet (vorgemerkt, Not-Aus)', 'Eintrag #' . $pid . ' → @' . $u['username'], 'security', $actor);
        return 'Zugeordnet – wegen des Not-Aus wird die Rolle erst danach vergeben.';
    }
    $st = kr_grant((int)$u['id'], $p['reason'] === 'pruefen' ? $now : min((int)$p['paid'], $now), (string)$p['tier'], 'zuordnung', (string)$p['mkey'], $now, $actor);   // „prüfen“: ab Freigabe
    kr_db()->prepare("UPDATE kofi_pending SET status = 'erledigt', user_id = ?, done_by = ?, done_at = ? WHERE id = ?")->execute([(int)$u['id'], (int)$actor['id'], $now, $pid]);
    audit('Ko-fi: Zahlung zugeordnet', 'Eintrag #' . $pid . ' → @' . $u['username'] . ' (' . $st . ')', 'security', $actor);
    return match ($st) {
        'aktiv' => 'Zugeordnet: ' . user_label($u) . ' ist Supporter' . ((string)$p['mkey'] !== '' ? ' – spätere Zahlungen derselben Ko-fi-E-Mail werden automatisch zugeordnet.' : '.'),
        'vermerk' => 'Zugeordnet und vermerkt – keine Rollenänderung (geschütztes Konto oder Rolle mit Rechten).',
        default => 'Zugeordnet – die Zahlung ist aber schon abgelaufen, keine Rolle vergeben.',
    };
}
function kr_dismiss(array $actor, int $pid, ?int $now = null): string {
    kr_need_assign($actor, 'Ko-fi-Eintrag #' . $pid . ' verwerfen');
    $p = kr_pending($pid);
    if (!$p || $p['status'] !== 'offen') throw new InvalidArgumentException('Eintrag nicht (mehr) offen – bitte neu laden.');
    kr_db()->prepare("UPDATE kofi_pending SET status = 'verworfen', done_by = ?, done_at = ? WHERE id = ?")->execute([(int)$actor['id'], $now ?? time(), $pid]);
    audit('Ko-fi: Eintrag verworfen', 'Eintrag #' . $pid, 'info', $actor);
    return 'Eintrag verworfen.';
}
function kr_settings_save(array $actor, array $in): string {
    kr_need_assign($actor, 'Ko-fi-Supporter-Einstellungen');
    $min = trim((string)($in['min'] ?? ''));
    $cents = $min === '' ? kr_min_cents() : kr_cents(str_replace(['€', ' '], '', $min));
    if ($cents === null || $cents < 1 || $cents > KR_MIN_MAX_CENTS) throw new InvalidArgumentException('Mindestbetrag: z. B. 5,00 (0,01 bis ' . kr_eur(KR_MIN_MAX_CENTS) . ').');
    set_setting('kofi_role_on', !empty($in['on']) ? '1' : '0');
    set_setting('kofi_role_min_cents', (string)$cents);
    audit('Ko-fi: Supporter-Einstellungen gespeichert', (kr_on() ? 'an' : 'aus') . ' · Spende ab ' . kr_eur(kr_min_cents()) . ' = ' . KR_DAYS . ' Tage Dank-Abzeichen', 'security', $actor);
    return 'Ko-fi-Supporter-Einstellungen gespeichert.';
}
/** Übersicht für die Zentrale */
function kr_members(): array {
    return kr_db()->query("SELECT m.*, u.username, u.display_name FROM kofi_members m LEFT JOIN users u ON u.id = m.user_id ORDER BY CASE m.state WHEN 'aktiv' THEN 0 WHEN 'vermerk' THEN 1 ELSE 2 END, m.expires DESC LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Ablauf (Task „kofirole“, täglich)

/** Rolle entziehen, wenn Ko-fi sie vergeben hat (verwaltete Rolle: nur wenn auch die Nexus-Lizenz sie nicht verlangt) → entzogen? */
function kr_revoke(int $uid, array $m): bool {
    if ($m['origin'] !== 'kofi' || (int)$m['role_id'] <= 0) return false;
    $r = role_row((int)$m['role_id']);
    if (!$r || !kr_has_role($uid, (int)$r['id'])) return false;
    if (role_kind($r) === 'verwaltet' && (string)$r['slug'] === 'supporter') {
        try { $need = roles_managed_state($uid)['supporter'] ?? null; } catch (Throwable $e) { $need = null; }
        if ($need === true) return false;   // Nexus-Lizenz „Supporter“ hält die Rolle
    }
    site_db()->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$uid, (int)$r['id']]);
    roles_sync_compat($uid);
    if (role_permissions((int)$r['id'])) user_bump_sessions($uid, true);   // trägt die Rolle (entgegen der Positivliste) Rechte → neu anmelden
    return true;
}
function kr_task(?int $now = null): string {
    $now = $now ?? time();
    $db = kr_db();
    $n = ['vorgemerkt' => 0, 'abgelaufen' => 0, 'entzogen' => 0, 'aufgeräumt' => 0];
    // 1) während des Not-Aus vorgemerkte Zahlungen anwenden, sobald es aus ist
    if (!kr_panic()) {
        foreach ($db->query("SELECT * FROM kofi_pending WHERE status = 'offen' AND reason = 'panik' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $st = 'abgelaufen';
            try { if ((int)$p['user_id'] > 0 && user_load((int)$p['user_id'])) $st = kr_grant((int)$p['user_id'], (int)$p['paid'], (string)$p['tier'], 'nach Not-Aus', (string)$p['mkey'], $now); }
            catch (Throwable $e) { error_log('kofirole: ' . $e->getMessage()); continue; }
            $db->prepare("UPDATE kofi_pending SET status = 'erledigt', done_at = ? WHERE id = ?")->execute([$now, (int)$p['id']]);
            $n['vorgemerkt']++;
        }
    }
    // 2a) Rolle verletzt die Positivliste (z. B. Recht nachträglich ergänzt) → alle von Ko-fi vergebenen sofort entziehen
    if (($why = kr_role_why(kr_role())) !== '') {
        foreach ($db->query("SELECT * FROM kofi_members WHERE state = 'aktiv' AND origin = 'kofi'")->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $uid = (int)$m['user_id'];
            $db->prepare("UPDATE kofi_members SET state = 'vermerk', note = ?, updated = ? WHERE user_id = ?")->execute([mb_substr($why, 0, 200), $now, $uid]);
            if (kr_revoke($uid, $m)) { $n['entzogen']++; audit('Ko-fi: Supporter-Rolle entzogen', kr_label($uid) . ' – ' . $why, 'security', KR_SYS); }
        }
    }
    // 2) abgelaufen: nur Ko-fi-vergebene Rolle entziehen
    $st = $db->prepare("SELECT * FROM kofi_members WHERE state IN ('aktiv', 'vermerk') AND expires <= ?"); $st->execute([$now]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $uid = (int)$m['user_id'];
        $db->prepare("UPDATE kofi_members SET state = 'abgelaufen', updated = ? WHERE user_id = ?")->execute([$now, $uid]);   // zuerst: Abgleich der verwalteten Rolle zählt Ko-fi nicht mehr
        $gone = kr_revoke($uid, $m);   // nur Herkunft „kofi“ (auch bei „vermerk“, falls noch vorhanden)
        $n['abgelaufen']++; if ($gone) $n['entzogen']++;
        audit('Ko-fi: Supporter abgelaufen', kr_label($uid) . ($gone ? ' – Rolle entzogen' : ($m['origin'] === 'hand' ? ' – Rolle bleibt (von Hand/schon vorher vergeben)' : ' – keine Rollenänderung')), 'info', KR_SYS);
    }
    // 3) aufräumen
    foreach ([['DELETE FROM kofi_codes WHERE expires < ?', $now - KR_CODE_DAYS * 86400], ['DELETE FROM kofi_shop WHERE ts < ?', $now - KR_KEEP_SHOP_DAYS * 86400],
              ["DELETE FROM kofi_pending WHERE status <> 'offen' AND done_at < ?", $now - KR_KEEP_DONE_DAYS * 86400],
              ["DELETE FROM kofi_pending WHERE status = 'offen' AND reason IN ('link', 'pruefen', 'unklar') AND created < ?", $now - KR_KEEP_OPEN_DAYS * 86400]] as [$sql, $cut]) {
        $q = $db->prepare($sql); $q->execute([$cut]); $n['aufgeräumt'] += $q->rowCount();
    }
    $parts = [];
    foreach ($n as $k => $v) if ($v) $parts[] = $v . ' ' . $k;
    return $parts ? implode(', ', $parts) : 'nichts zu tun';
}

// ---------------------------------------------------------------- Profil

/** Stand fürs Profil: ['state' => aktiv|vermerk|abgelaufen|'', 'expires' => ts, 'code_until' => ts, 'tier' => …] */
function kr_profile(int $uid): array {
    $m = kr_member($uid);
    return ['state' => (string)($m['state'] ?? ''), 'expires' => (int)($m['expires'] ?? 0), 'min' => kr_eur(kr_min_cents()), 'code_until' => kr_code_valid_until($uid), 'linked' => (string)($m['mkey'] ?? '') !== ''];
}
/** Ko-fi-Verknüpfung am eigenen Konto lösen (E-Mail-Prüfsumme weg, offene Codes weg – Rolle bleibt bis zum Ablauf) */
function kr_unlink(int $uid): void {
    $db = kr_db();
    $db->prepare("UPDATE kofi_members SET mkey = '' WHERE user_id = ?")->execute([$uid]);
    $db->prepare('DELETE FROM kofi_codes WHERE user_id = ? AND used = 0')->execute([$uid]);
    audit('Ko-fi: Verknüpfung gelöst', '', 'info', user_load($uid) ?? ['id' => $uid, 'username' => '']);
}
/** Datenexport (Mein Bereich → Datenschutz): Stand der Mitgliedschaft – die E-Mail-Prüfsumme nur als „verknüpft ja/nein“ */
function kr_export(int $uid): array {
    $m = kr_member($uid);
    return $m ? ['state' => $m['state'], 'tier' => $m['tier'], 'first_paid' => (int)$m['first_paid'] ? date('c', (int)$m['first_paid']) : '', 'last_paid' => (int)$m['last_paid'] ? date('c', (int)$m['last_paid']) : '',
                 'expires' => (int)$m['expires'] ? date('c', (int)$m['expires']) : '', 'linked_email' => (string)$m['mkey'] !== '', 'linked_via' => $m['via']] : [];
}
/** Konto gelöscht: Ko-fi-Daten des Kontos löschen */
function kr_delete_user(int $uid): void {
    $db = kr_db();
    foreach (['DELETE FROM kofi_members WHERE user_id = ?', 'DELETE FROM kofi_codes WHERE user_id = ?', 'DELETE FROM kofi_pending WHERE user_id = ?'] as $q) $db->prepare($q)->execute([$uid]);
}

