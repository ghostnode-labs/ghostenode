<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Interne Ansicht – Kern (Tore, Freigaben, Quellen, Mischen, Sperren, Löschen, Export). Eigene Umsetzung, keine Oberfläche in dieser Datei.
 * Alles hier läuft nur serverseitig; kopiert wird nichts, gelesen werden nur lokale Beiträge.
 *
 * Tore (keine eigenen Regeln, im Zweifel zu): gwf_reason() = Schalter + g18_gate() + Einwilligung (g18_consent, Schlüssel GWF_SECTION)
 *   + Not-Aus/Wartung für ALLE (auch die Besitzerin). Zusätzlich je Quelle ihr eigenes Tor (gwf_sources):
 *     strip  strip_viewer_reason() === ''          Freigabe der Urheber:innen = GhostStrip-Freigabe (strip_optin, strip.php)
 *     comm   v18_allowed() ohne Community-Sperre   Freigabe = gwf_share (Standard aus)
 *     social v18_allowed() + Recht social.access + eingerichtete Schnittstelle   Freigabe = gwf_share (Standard aus)
 *            Gelesen wird über den signierten Aufruf „peer.list“ (sozapi.php, Fork Ghostnode::PeerList); der prüft das Tor der betrachtenden
 *            Person noch einmal. Nicht erreichbar, älterer Stand oder kein Konto dort → die Quelle fehlt still, die anderen bleiben.
 * Harte Grenzen gelten für alle, auch Besitzerin und RootAdmin – aber mit Unterschied, was sie leisten:
 *   Textfilter (strip_text_blocked, feste Liste) sperrt nur BEKANNTE BEGRIFFE in Name, Text und Bildbeschreibung (samt einfacher Schreibvarianten,
 *   deutsch/englisch/französisch/japanisch). Umschreibungen erkennt er nicht, und in Bilder sieht er nicht.
 *   Was auf Bildern ist (Alter, Einvernehmen), sichern nur die Freigabe der Urheber:innen (samt Zusicherung), bei Community-Bildern die Bild-Freigabe
 *   der Moderation, sowie Meldeweg und Löschung.
 *
 * Schnittstellen: Ansicht → gwf_page(), gwf_media(), gwf_share_set(), gwf_share_state(), gwf_own_hide(), gwf_strip_hint_*().
 * Melden, Entscheidungen und Hinweis ans Team → inc/modules/gwfmod.php (nutzt gwf_find(), gwf_hide(), gwf_unhide(), Tabelle gwf_reports).
 *
 * gwf_hidden: je Grund eine Zeile. 'selbst' (Urheber:in, „Hier nicht zeigen“) wirkt nur in dieser Ansicht; jeder andere Grund (Moderation)
 * wirkt auch in GhostStrip selbst (strip_visible_posts → gwf_moderated_refs).
 */

const GWF_ON_SETTING = 'gwf_on';                 // Standard aus
const GWF_SECTION = 'beitraege';                 // Schlüssel der Einwilligung (g18_consent.feature)
const GWF_SOURCES = ['strip', 'comm', 'social'];           // Quellen der Ansicht
const GWF_SHARE_SOURCES = ['comm', 'social'];              // Quellen mit eigener Freigabe (gwf_share); strip nutzt strip_optin
const GWF_PAGE = 24;
const GWF_HIDE_SELF = 'selbst';
const GWF_HIDE_REASONS = [GWF_HIDE_SELF, 'minor', 'consent', 'mod'];
const GWF_SHARE_VER = '1';                       // Stand des Einwilligungstexts; anderer Stand in der Zeile → Freigabe gilt nicht
const GWF_SHARE_LABEL = ['comm' => 'der Community', 'social' => 'GhostSocials'];
const GWF_SOCIAL_SUBS = 100;                     // Konten je Anfrage an GhostSocials
const GWF_SOCIAL_CHUNKS = 5;                     // höchstens so viele solcher Gruppen (= 500 Freigaben) je Seite
const GWF_SOCIAL_CALLS = 3;                      // höchstens so viele Anfragen je Gruppe (Blockierte/Gefilterte nachladen)
const GWF_SOCIAL_BATCH = 20;                     // Beiträge je Anfrage (Höchstmaß der Schnittstelle)
const GWF_SOCIAL_SECONDS = 8;                    // Zeitgrenze für alle Anfragen einer Seite bzw. der Zentrale-Karte
const GWF_SOCIAL_SLOTS = 3;                      // höchstens so viele Anfragen an GhostSocials gleichzeitig (sie fragt bei der Webseite zurück)
const GWF_SOCIAL_PAGES = 30;                     // Seitenaufrufe mit dieser Quelle je Person und Minute
const GWF_SOCIAL_PAUSE = 30;                     // Sekunden nach einem Fehlschlag: nicht noch einmal fragen
const GWF_CHECK_MAX = 20000;                     // Zeichen: so viel Text liefert GhostSocials höchstens zum Prüfen
const GWF_SOCIAL_PATH_RE = '~^/gn/m/[0-9]{1,20}/f/(?:small|original)/[0-9]{1,12}/[0-9]{1,20}/[A-Za-z0-9_-]{43}$~D';
const GWF_STRIKES = 2;                           // so viele wegen minor/consent entzogene Freigaben → neu freigeben nur nach Erlaubnis der 18+-Moderation
const GWF_LOCKED_TEXT = 'Deine Freigabe ist gesperrt, bis die 18+-Moderation sie wieder erlaubt.';
const GWF_KEEP_SECONDS = 31536000;               // erledigte Meldungen und Nachweise widerrufener Freigaben: 1 Jahr

final class GwfError extends RuntimeException {}

function gwf_now(): int { return (int)($GLOBALS['__g18_now'] ?? time()); }

/** Module erst bei Bedarf laden (strip.php und ghost18vault.php binden diese Datei selbst ein) */
function gwf_deps(): void {
    require_once __DIR__ . '/../core/roles.php';
    require_once __DIR__ . '/ghost18.php';
    require_once __DIR__ . '/strip.php';
    require_once __DIR__ . '/ghostid.php';
    require_once __DIR__ . '/nsfw.php';
    require_once __DIR__ . '/bans.php';
}

/** eigene Tabellen (additiv, SQLite + MySQL, einmal angelegt) */
function gwf_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (setting('gwf_schema', '0') !== '12' || !in_array('gwf_jobs', db_tables($db), true)) {
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_share (user_id INTEGER NOT NULL, src TEXT NOT NULL, uname TEXT NOT NULL DEFAULT '', ver TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id, src))");
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_share_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, src TEXT NOT NULL, action TEXT NOT NULL, ver TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0)");
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_hidden (src TEXT NOT NULL, ref TEXT NOT NULL, reason TEXT NOT NULL, author_uid INTEGER NOT NULL DEFAULT 0, by_id INTEGER NOT NULL DEFAULT 0, at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (src, ref, reason))");
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, src TEXT NOT NULL, ref TEXT NOT NULL, author_uid INTEGER NOT NULL DEFAULT 0, reporter_uid INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'open', resolver INTEGER NOT NULL DEFAULT 0, resolved INTEGER NOT NULL DEFAULT 0, result TEXT NOT NULL DEFAULT '', instant INTEGER NOT NULL DEFAULT 0)");
        if (!in_array('instant', db_columns($db, 'gwf_reports'), true)) $db->exec('ALTER TABLE gwf_reports ADD COLUMN instant INTEGER NOT NULL DEFAULT 0');
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_report_block (user_id INTEGER PRIMARY KEY, by_id INTEGER NOT NULL DEFAULT 0, at INTEGER NOT NULL DEFAULT 0)");
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_notify (user_id INTEGER PRIMARY KEY, at INTEGER NOT NULL DEFAULT 0)");
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_strike (src TEXT NOT NULL, ref TEXT NOT NULL, user_id INTEGER NOT NULL, at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (src, ref))");   // wegen minor/consent entzogene Freigaben (gwfmod.php)
        if (in_array('gwf_strip_seen', db_tables($db), true) && !in_array('ref', db_columns($db, 'gwf_strip_seen'), true)) $db->exec('DROP TABLE gwf_strip_seen');   // Zwischenstand ohne Beitragsnummer
        $db->exec('CREATE TABLE IF NOT EXISTS gwf_strip_seen (rid INTEGER NOT NULL, ref TEXT NOT NULL, at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (rid, ref))');   // schon aufgenommene Meldungen aus GhostStrip
        // Nachweis ohne Bild zu Meldungen „minderjährig“ (gwfmod.php): Prüfsummen, Zeiten, Konto – nie Bild oder Text
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_evidence (src TEXT NOT NULL, ref TEXT NOT NULL, author_uid INTEGER NOT NULL DEFAULT 0, posted INTEGER NOT NULL DEFAULT 0, reported INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL DEFAULT 'minor', files TEXT NOT NULL DEFAULT '[]', due INTEGER NOT NULL DEFAULT 0, authority_at INTEGER NOT NULL DEFAULT 0, authority_by INTEGER NOT NULL DEFAULT 0, case_no TEXT NOT NULL DEFAULT '', gone_at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (src, ref))");
        // ausstehende Aufträge an GhostSocials (melden / löschen), mit Wiederholung
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_jobs (src TEXT NOT NULL, ref TEXT NOT NULL, act TEXT NOT NULL, hide INTEGER NOT NULL DEFAULT 0, tries INTEGER NOT NULL DEFAULT 0, next_at INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (src, ref, act))");
        // Stand 6: dringend ohne Sofort-Grund; Versiegelung/Freigabe/Verbleib des Originals
        foreach (['gwf_reports' => ['urgent'], 'gwf_evidence' => ['sealed_at', 'released_at', 'peer_released', 'missing']] as $t => $cols)
            foreach ($cols as $c) if (!in_array($c, db_columns($db, $t), true)) $db->exec("ALTER TABLE $t ADD COLUMN $c INTEGER NOT NULL DEFAULT 0");
        // Stand 7: Meldung von gesperrter Person, verlorene Ablage, Tageshinweis dazu
        foreach (['gwf_reports' => 'by_blocked', 'gwf_evidence' => 'sealed_lost', 'gwf_notify' => 'blocked_at'] as $t => $c)
            if (!in_array($c, db_columns($db, $t), true)) $db->exec("ALTER TABLE $t ADD COLUMN $c INTEGER NOT NULL DEFAULT 0");
        // Stand 8: „weitere nicht gespeichert“, von der Person selbst gelöscht
        foreach (['gwf_reports' => 'more', 'gwf_evidence' => 'self_deleted'] as $t => $c)
            if (!in_array($c, db_columns($db, $t), true)) $db->exec("ALTER TABLE $t ADD COLUMN $c INTEGER NOT NULL DEFAULT 0");
        // Stand 9: letzte Erinnerung an einen Fall „Behörde verständigt“
        if (!in_array('reminded_at', db_columns($db, 'gwf_evidence'), true)) $db->exec('ALTER TABLE gwf_evidence ADD COLUMN reminded_at INTEGER NOT NULL DEFAULT 0');
        // Stand 10: von der Zentrale freigegebener Stand eines Beitrags (nur Prüfsumme von Text und Bildliste)
        $db->exec("CREATE TABLE IF NOT EXISTS gwf_released (src TEXT NOT NULL, ref TEXT NOT NULL, fp TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (src, ref))");
        // Stand 11: Fristen aus früheren Ständen ohne Bestätigung anhalten (ohne Behördenvermerk bzw. dessen Freigabe) – nichts läuft von selbst
        $had = (int)setting('gwf_schema', '0');
        if ($had > 0 && $had < 11) $db->exec("UPDATE gwf_evidence SET due = 0 WHERE due > 0 AND gone_at = 0 AND authority_at = 0 AND released_at = 0 AND src IN ('comm', 'social', 'strip')");
        // Stand 12: GhostSocials – Vergleichswert bei der letzten Meldung (viewer, until_at bleiben ungenutzt)
        foreach (['base' => "TEXT NOT NULL DEFAULT ''", 'viewer' => 'INTEGER NOT NULL DEFAULT 0', 'until_at' => 'INTEGER NOT NULL DEFAULT 0'] as $c => $def)
            if (!in_array($c, db_columns($db, 'gwf_released'), true)) $db->exec("ALTER TABLE gwf_released ADD COLUMN $c $def");
        set_setting('gwf_schema', '12');
    }
    $done = true;
}

// ---------------------------------------------------------------- Tore

/** '' = darf die Ansicht sehen, sonst Grund. Jede Anfrage neu, jeder Fehler = zu. */
function gwf_reason(?array $u): string {
    try {
        gwf_deps();
        if (setting(GWF_ON_SETTING, '0') !== '1') return 'aus';
        $r = g18_gate($u);
        if ($r !== '') return $r;
        // g18_gate lässt die Besitzerin beim Not-Aus hinein (zum Aufheben) – Beiträge gibt es dann trotzdem für niemanden
        if (setting('maintenance', '0') === '1') return 'wartung';
        if (nx_panic_on()) return 'panik';
        if (acc18_private((int)$u['id'])) return 'alter';   // Ein-Klick-Privat an jeder Kennung (age18acc.php; g18_gate prüft das über v18_allowed auch)
        return g18_consent_has((int)$u['id'], GWF_SECTION) ? '' : 'einwilligung';
    } catch (Throwable $e) {
        error_log('gwfeed: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/** globale Community-Sperre an irgendeiner Kennung des Kontos (Stummschalten zählt nicht). Wirft, wenn nicht prüfbar. */
function gwf_community_banned(int $uid): bool {
    return nc_person_banned(gid_cid($uid)) || !empty(nc_sanction(gid_cid($uid))['banned']);
}

/** offene Quellen dieser Person – leer, wenn das Tor der Ansicht zu ist; eine Quelle mit zuem Tor fehlt ohne Hinweis */
function gwf_sources(?array $u): array {
    if (gwf_reason($u) !== '') return [];
    $out = [];
    try { if (strip_viewer_reason($u) === '') $out[] = 'strip'; } catch (Throwable $e) { error_log('gwfeed: Quelle strip – ' . $e->getMessage()); }
    try { if (v18_allowed($u) && !gwf_community_banned((int)$u['id'])) $out[] = 'comm'; } catch (Throwable $e) { error_log('gwfeed: Quelle comm – ' . $e->getMessage()); }
    try { if (v18_allowed($u) && gwf_social_may($u) && gwf_social_url() !== '') $out[] = 'social'; } catch (Throwable $e) { error_log('gwfeed: Quelle social – ' . $e->getMessage()); }
    return $out;
}

/** hat das Konto das Recht, GhostSocials zu nutzen? */
function gwf_social_may(?array $u): bool { return $u && in_array('social.access', (array)($u['permissions'] ?? []), true); }

/** Adresse von GhostSocials ('https://social.<domain>/', aus der Konfiguration) – '' wenn nicht eingerichtet bzw. ohne Schnittstelle */
function gwf_social_url(): string {
    require_once __DIR__ . '/sozapi.php';
    require_once __DIR__ . '/../core/sitenav.php';
    if (!sozapi_enabled()) return '';
    return (string)(sitenav_service_urls()['social'] ?? '');
}

/** Darf von diesem Konto JETZT etwas gezeigt werden? (aktiv, nicht abgelaufen/gebannt, kein Dienst-Konto, weiter 18+, nirgends Ein-Klick-Privat, keine Community-Sperre) */
function gwf_author_ok(?array $a): bool {
    try {
        if (!$a || empty($a['id']) || empty($a['active']) || user_expired($a)) return false;
        $uid = (int)$a['id'];
        if (ban_user_banned($uid) || acc18_excluded($a)) return false;
        if (!v18_allowed($a) || gwf_community_banned($uid)) return false;
        return true;
    } catch (Throwable $e) { return false; }
}

// ---------------------------------------------------------------- Freigaben

/** Einwilligungstext je Quelle (fest im Code; bei Änderung GWF_SHARE_VER erhöhen) */
function gwf_share_text(string $src): string {
    if (!isset(GWF_SHARE_LABEL[$src])) return '';
    return 'Meine öffentlichen, als 18+ markierten Beiträge aus ' . GWF_SHARE_LABEL[$src] . ' dürfen in der gemeinsamen 18+-Ansicht gezeigt werden. '
        . 'Ich bin auf allen Bildern volljährig, und alle Abgebildeten sind volljährig und einverstanden. '
        . 'Sehen können sie nur verifizierte Erwachsene (Verified 18+) mit eigener Einwilligung, im 18+-Bereich der GhostNode-Webseite unter „Beiträge“. '
        . 'Gezeigt werden Anzeigename, Zeitpunkt, Text und Bilder. Ich kann die Freigabe jederzeit zurücknehmen; das wirkt beim nächsten Abruf.'
        . ($src === 'social' ? ' Wird ein Beitrag gemeldet, sieht die 18+-Moderation beide Kontonamen (GhostSocials und Webseite).' : '');
}

/** gültige Freigabe (Konto-Nummer UND Benutzername wie beim Erteilen, aktueller Text) */
function gwf_share_on(int $uid, string $src): bool {
    if ($uid <= 0 || !in_array($src, GWF_SHARE_SOURCES, true)) return false;
    try {
        gwf_deps(); gwf_schema();
        $st = site_db()->prepare('SELECT uname, ver FROM gwf_share WHERE user_id = ? AND src = ?'); $st->execute([$uid, $src]);
        $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        return $r && (string)$r['ver'] === GWF_SHARE_VER && strip_optin_match(user_load($uid), (string)$r['uname']);
    } catch (Throwable $e) { return false; }
}

/** Stand für „Meine Freigaben“: [Quelle => an?] */
function gwf_share_state(?array $u): array {
    $uid = (int)($u['id'] ?? 0);
    gwf_deps();
    $out = ['strip' => strip_optin_on($uid)];
    foreach (GWF_SHARE_SOURCES as $s) $out[$s] = gwf_share_on($uid, $s);
    return $out;
}

function gwf_share_log(int $uid, string $src, string $action): void {
    site_db()->prepare('INSERT INTO gwf_share_log (user_id, src, action, ver, at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $src, $action, GWF_SHARE_VER, gwf_now()]);
}

/** angemeldete Person selbst → Konto-Nummer, sonst GwfError. „Ansicht als Rolle“ nur beim Zurücknehmen ($off) */
function gwf_self(?array $u, bool $off = false): int {
    if (!$u || empty($u['id'])) throw new GwfError('Bitte zuerst anmelden.', 403);
    if (!empty($u['preview']) && !$off) throw new GwfError('Nicht während „Ansicht als Rolle“.', 403);
    return (int)$u['id'];
}

/**
 * Freigabe setzen → true = geändert. Zurücknehmen geht IMMER (auch bei Not-Aus, ohne 2FA, Schalter aus) und wirkt beim nächsten Abruf.
 * Erteilen: volles Tor der Ansicht und der Quelle, eigene Sitzung, ausdrücklicher Haken ($confirmed). Für „strip“ geht hier nur das Zurücknehmen
 * (erteilt wird in GhostStrip selbst). Nichts davon kommt ins Audit-Log: wer freigegeben hat, steht nur in gwf_share/gwf_share_log.
 */
function gwf_share_set(?array $u, string $src, bool $on, bool $confirmed = false): bool {
    $uid = gwf_self($u, !$on);
    gwf_deps(); gwf_schema();
    if (!$on) {
        if ($src === 'strip') return strip_optin_set($u, false);
        if (!in_array($src, GWF_SHARE_SOURCES, true)) throw new GwfError('Unbekannte Quelle.', 400);
        $st = site_db()->prepare('DELETE FROM gwf_share WHERE user_id = ? AND src = ?'); $st->execute([$uid, $src]);
        if ($st->rowCount() < 1) return false;
        gwf_share_log($uid, $src, 'aus');
        return true;
    }
    if (!in_array($src, GWF_SHARE_SOURCES, true)) throw new GwfError('Unbekannte Quelle.', 400);
    if (gwf_reason($u) !== '' || !in_array($src, gwf_sources($u), true) || (int)($_SESSION['auth']['uid'] ?? 0) !== $uid) throw new GwfError('Kein Zugang.', 403);
    if (!$confirmed) throw new GwfError('Bitte bestätige zuerst den Einwilligungstext.', 400);
    if (gwf_share_on($uid, $src)) return false;
    if (gwf_share_locked($uid)) throw new GwfError(GWF_LOCKED_TEXT, 403);
    $full = user_load($uid);
    if (!$full || (string)($full['username'] ?? '') === '') throw new GwfError('Kein Zugang.', 403);
    $db = site_db();
    $db->prepare('DELETE FROM gwf_share WHERE user_id = ? AND src = ?')->execute([$uid, $src]);   // alte, nicht mehr passende Zeile
    $db->prepare('INSERT INTO gwf_share (user_id, src, uname, ver, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $src, (string)$full['username'], GWF_SHARE_VER, gwf_now()]);
    gwf_share_log($uid, $src, 'an');
    return true;
}

/** Neu freigeben gesperrt (Community und GhostStrip)? Zählt über alle GhostIDs derselben Person; nie für die Besitzerin. Zurücknehmen geht immer. Wirft bei Lesefehler. */
function gwf_share_locked(int $uid): bool {
    require_once __DIR__ . '/../core/roles.php';
    if ($uid <= 0 || $uid === roles_owner_id()) return false;
    gwf_schema();
    $ids = gwf_person_uids($uid);
    $st = site_db()->prepare('SELECT COUNT(*) FROM gwf_strike WHERE user_id IN (' . implode(',', $ids) . ')'); $st->execute();
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n >= GWF_STRIKES;
}
/** Konto-Nummern derselben Person (auch weitere GhostIDs am selben VRChat-Konto); nicht prüfbar → nur dieses Konto */
function gwf_person_uids(int $uid): array {
    $out = [$uid => true];
    try {
        require_once __DIR__ . '/ghostid.php'; require_once __DIR__ . '/nexuscomm.php';
        foreach (nc_person_ids(gid_cid($uid)) as $v) foreach (gid_uid_of($v) ? [$v] : nc_person_ids($v) as $c) if (($k = gid_uid_of($c)) > 0) $out[$k] = true;
    } catch (Throwable $e) { error_log('gwfeed: Kennungen – ' . get_class($e)); }
    return array_keys($out);
}

/** alle Freigaben dieser Person zurücknehmen (auch GhostStrip) → Zahl der geänderten */
function gwf_share_revoke_all(?array $u): int {
    $n = 0;
    foreach (array_merge(['strip'], GWF_SHARE_SOURCES) as $s) $n += gwf_share_set($u, $s, false) ? 1 : 0;
    return $n;
}

/** Bestehende GhostStrip-Freigabe gilt auch hier – einmaliger Hinweis (mit Zurücknehmen) noch offen? Unabhängig vom Tor der Ansicht. */
function gwf_strip_hint_needed(?array $u): bool {
    try {
        $uid = gwf_self($u);
        gwf_deps(); gwf_schema();
        if (!strip_optin_on($uid)) return false;
        $st = site_db()->prepare("SELECT COUNT(*) FROM gwf_share_log WHERE user_id = ? AND src = 'strip' AND action = 'hinweis'"); $st->execute([$uid]);
        $n = (int)$st->fetchColumn(); $st->closeCursor();
        return $n === 0;
    } catch (Throwable $e) { return false; }
}
function gwf_strip_hint_seen(?array $u): void {
    if (gwf_strip_hint_needed($u)) gwf_share_log((int)$u['id'], 'strip', 'hinweis');
}

// ---------------------------------------------------------------- Ausblenden (Urheber:in und Moderation)

function gwf_ref_ok(string $src, string $ref): bool {
    if ($src === 'strip' || $src === 'box') return (bool)preg_match('/^[0-9a-f]{24}$/D', $ref);   // box: eigene Dateien (medien_box.php)
    return ($src === 'comm' || $src === 'social') && preg_match('/^[1-9][0-9]{0,17}$/D', $ref);
}

/** Beitrag ausblenden (ohne Rechteprüfung – die macht der Aufrufer). Je Grund eine Zeile, doppelt ist folgenlos. */
function gwf_hide(string $src, string $ref, string $reason, int $authorUid = 0, int $byId = 0): void {
    if (!gwf_ref_ok($src, $ref) || !in_array($reason, GWF_HIDE_REASONS, true)) throw new GwfError('Ungültige Angabe.', 400);
    gwf_schema();
    site_db()->prepare('INSERT OR IGNORE INTO gwf_hidden (src, ref, reason, author_uid, by_id, at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$src, $ref, $reason, $authorUid, $byId, gwf_now()]);
}
/** „wieder zeigen“ der Moderation: entfernt alle Gründe außer 'selbst' (die Entscheidung der Urheber:in bleibt) */
function gwf_unhide(string $src, string $ref): int {
    gwf_schema();
    site_db()->prepare('DELETE FROM gwf_strike WHERE src = ? AND ref = ?')->execute([$src, $ref]);   // zurückgenommene Entscheidung zählt nicht
    $st = site_db()->prepare('DELETE FROM gwf_hidden WHERE src = ? AND ref = ? AND reason <> ?'); $st->execute([$src, $ref, GWF_HIDE_SELF]);
    return $st->rowCount();
}
function gwf_hidden_rows(string $src, string $ref): array {
    gwf_schema();
    $st = site_db()->prepare('SELECT reason, author_uid, by_id, at FROM gwf_hidden WHERE src = ? AND ref = ? ORDER BY reason'); $st->execute([$src, $ref]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** [ref => true]; $moderatedOnly = ohne 'selbst'. Wirft bei Lesefehler (Aufrufer liefern dann nichts). */
function gwf_hidden_set(string $src, bool $moderatedOnly): array {
    gwf_schema();
    $st = site_db()->prepare('SELECT ref FROM gwf_hidden WHERE src = ?' . ($moderatedOnly ? " AND reason <> '" . GWF_HIDE_SELF . "'" : ''));
    $st->execute([$src]);
    return array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
}
function gwf_moderated_refs(string $src): array { return gwf_hidden_set($src, true); }

/** eigene Community-Kennungen – streng: gn_<Konto> und die VRChat-ID nur, wenn sie zu keinem anderen Konto gehört */
function gwf_author_ids(int $uid): array {
    $ids = [gid_cid($uid)];
    try {
        $v = gid_linked_vid($uid);
        if ($v !== '') {
            $st = nx_db()->prepare('SELECT DISTINCT gn_uid FROM nexus_devices WHERE LOWER(vrc_id) = ? AND gn_uid > 0'); $st->execute([$v]);
            $others = array_diff(array_merge(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), vrc_users_for($v)), [$uid]);
            if (!$others) $ids[] = $v;
        }
    } catch (Throwable $e) { error_log('gwfeed: Kennungen – ' . $e->getMessage()); }
    return $ids;
}

/**
 * Urheber:in: eigenen Beitrag „hier nicht zeigen“ (geht immer) bzw. wieder zeigen (nur mit offenem Tor). Fremde oder unbekannte Beiträge
 * → dieselbe Meldung.
 */
function gwf_own_hide(?array $u, string $src, string $ref, bool $hide): void {
    $uid = gwf_self($u);
    gwf_deps(); gwf_schema();
    if (!gwf_ref_ok($src, $ref)) throw new GwfError('Beitrag nicht gefunden.', 404);
    if (!$hide) {
        if (gwf_reason($u) !== '') throw new GwfError('Kein Zugang.', 403);
        $st = site_db()->prepare('DELETE FROM gwf_hidden WHERE src = ? AND ref = ? AND reason = ? AND author_uid = ?'); $st->execute([$src, $ref, GWF_HIDE_SELF, $uid]);
        if ($st->rowCount() < 1) throw new GwfError('Beitrag nicht gefunden.', 404);
        return;
    }
    $own = false;
    if ($src === 'strip') {
        foreach (strip_index()['posts'] as $p) if ($p['id'] === $ref && (int)$p['sub'] === $uid) $own = true;
    } elseif ($src === 'comm') {
        $p = nc_post_row((int)$ref);
        $own = $p && in_array(strtolower((string)$p['author']), gwf_author_ids($uid), true);
    } elseif ($src === 'social' && gwf_social_url() !== '') {
        $own = gwf_social_post($uid, $uid, $ref) !== null;   // GhostSocials nennt nur Beiträge des genannten Kontos
    }
    if (!$own) throw new GwfError('Beitrag nicht gefunden.', 404);
    gwf_hide($src, $ref, GWF_HIDE_SELF, $uid, $uid);
}

// ---------------------------------------------------------------- Quellen

/** alle Kennungen, die gegenseitig blockiert sind (beide Richtungen, über alle Kennungen der betrachtenden Person) + Sperrliste */
function gwf_viewer_ctx(array $u): array {
    $bl = [];
    foreach (nc_person_ids(gid_cid((int)$u['id'])) as $id) $bl += gid_block_set($id);
    return ['uid' => (int)$u['id'], 'blocked' => $bl, 'own' => nsfw_user_blacklist_active()];
}

/** Filter für jede Quelle: ausgeblendet, blockiert (beidseitig), harte Grenzen + Sperrliste */
function gwf_item_ok(array $ctx, array $item, array $authorIds, array $hidden): bool {
    if (isset($hidden[$item['ref']])) return false;
    foreach ($authorIds as $a) if (isset($ctx['blocked'][strtolower($a)])) return false;
    return !strip_text_blocked($item['name'] . "\n" . $item['user'] . "\n" . $item['text'] . "\n" . implode("\n", array_column($item['media'], 'alt')), $ctx['own']);
}

/** Reihenfolge innerhalb einer Quelle: neueste zuerst, bei gleicher Zeit die höhere Nummer */
function gwf_ref_cmp(string $src, string $a, string $b): int { return $src === 'strip' ? strcmp($a, $b) : (int)$a <=> (int)$b; }
function gwf_cmp(array $x, array $y): int {
    return ($y['at'] <=> $x['at']) ?: strcmp($x['src'], $y['src']) ?: gwf_ref_cmp($x['src'], $y['ref'], $x['ref']);
}

/** GhostStrip über den Verbraucher „web“ (Schlüssel, Bereich, Zähler wie strip_api – nur ohne dessen 50er-Grenze) */
function gwf_list_strip(array $ctx, ?array $after, int $limit, ?string $only): array {
    $c = strip_conf();
    if (!$c || !strip_auth('web', STRIP_SCOPE, $c['web'])) return [];
    $posts = strip_visible_posts();
    strip_count('web');
    usort($posts, fn($a, $b) => ($b['at'] <=> $a['at']) ?: strcmp($b['id'], $a['id']));
    $hidden = gwf_hidden_set('strip', false);
    $authors = []; $out = [];
    foreach ($posts as $p) {
        if ($only !== null && $p['id'] !== $only) continue;
        if ($after && ($p['at'] > $after[0] || ($p['at'] === $after[0] && strcmp($p['id'], $after[1]) >= 0))) continue;
        $uid = (int)$p['sub'];
        if (!array_key_exists($uid, $authors)) $authors[$uid] = gwf_author_ok(user_load($uid)) ? nc_person_ids(gid_cid($uid)) : null;
        if ($authors[$uid] === null) continue;
        $item = ['src' => 'strip', 'ref' => $p['id'], 'uid' => $uid, 'own' => $uid === $ctx['uid'], 'name' => $p['name'], 'user' => $p['user'], 'at' => $p['at'], 'text' => $p['caption'],
            'media' => array_map(fn($m) => ['id' => $m['f'], 'alt' => $m['alt'], 'w' => $m['w'], 'h' => $m['h']], $p['media'])];
        if (!gwf_item_ok($ctx, $item, $authors[$uid], $hidden)) continue;
        $out[] = $item;
        if (count($out) >= $limit) break;
    }
    return $out;
}

/** [Kennung => Konto-Nummer] aller Konten mit gültiger Community-Freigabe, die gerade gezeigt werden dürfen; $only: nur die Person hinter dieser Kennung */
function gwf_comm_authors(?string $only = null): array {
    gwf_schema();
    $cand = null;
    if ($only !== null) { $cand = []; foreach (nc_person_ids($only) as $id) if (preg_match('/^gn_([1-9][0-9]{0,9})$/D', $id, $m)) $cand[(int)$m[1]] = true; }
    $st = site_db()->prepare("SELECT user_id, uname FROM gwf_share WHERE src = 'comm' AND ver = ?"); $st->execute([GWF_SHARE_VER]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $uid = (int)$r['user_id'];
        if ($cand !== null && !isset($cand[$uid])) continue;
        $a = $uid > 0 ? user_load($uid) : null;
        if (!strip_optin_match($a, (string)$r['uname']) || !gwf_author_ok($a)) continue;
        foreach (gwf_author_ids($uid) as $id) $out[$id] = $uid;
    }
    return $out;
}

/** Bilder der von der Moderation hier ausgeblendeten Beiträge [Bild => true] – dasselbe Bild darf auch über einen anderen Beitrag nicht erscheinen */
function gwf_moderated_media(): array {
    $out = [];
    foreach (array_chunk(array_map('intval', array_keys(gwf_moderated_refs('comm'))), 500) as $ids)
        foreach (nc_db()->query("SELECT media FROM comm_posts WHERE media <> '[]' AND id IN (" . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_COLUMN) as $j)
            foreach ((array)json_decode((string)$j, true) as $m) if (is_string($m)) $out[$m] = true;
    return $out;
}

/** Bilder eines Beitrags: nur freigegebene (status ok), nur eigene der Autorin, nur vorhandene Dateien */
function gwf_comm_media(array $p): array {
    $out = [];
    foreach (array_slice((array)(json_decode((string)$p['media'] ?: '[]', true) ?: []), 0, 10) as $id) {
        if (!is_string($id)) continue;
        $m = nc_media_row($id);
        if (!$m || $m['status'] !== 'ok' || (string)$m['owner'] !== (string)$p['author'] || !isset(NC_MIMES[$m['mime']]) || !is_file(nc_dir() . '/' . $m['id'] . '.bin')) continue;
        $out[] = ['id' => (string)$m['id'], 'alt' => '', 'w' => 0, 'h' => 0];
    }
    return $out;
}

/** fremde @Namen in Community-Texten unkenntlich machen (wie GhostStrip, aber auch Umlaute u. Ä.); der eigene Name der Autorin bleibt */
function gwf_mask_mentions(string $text, string $self): string {
    $text = (string)preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2060}-\x{2064}\x{feff}\x{00ad}]/u', '', $text);
    return (string)preg_replace_callback('~(?<![\p{L}\p{N}_./@])[@＠]([\p{L}\p{M}\p{N}_.-]{1,64})(?:@[\p{L}\p{N}.-]+)?~u',
        fn($m) => ($self !== '' && mb_strtolower($m[0]) === '@' . mb_strtolower(rtrim($self, '.'))) ? $m[0] : '@…', $text);
}

/** Community: nur selbst als 18+ eingestufte Beiträge (rated_by_mod = 0) des Hauptfeeds (Raum 0), keine Antworten, nur sichtbare, nur lokale Konten mit Freigabe. $mediaId: nur Beiträge mit diesem Bild */
function gwf_list_comm(array $ctx, ?array $after, int $limit, ?string $only, ?string $mediaId = null): array {
    $one = $only !== null ? nc_post_row((int)$only)['author'] ?? '' : ($mediaId !== null ? nc_media_row($mediaId)['owner'] ?? '' : null);   // ein Beitrag/Bild: nur diese Person prüfen
    if ($one === '') return [];
    $authors = gwf_comm_authors($one);
    $persons = []; $names = []; $selves = []; $out = [];
    foreach ($authors as $a => $uid) {   // Blockierte gleich weglassen – sonst liefe das Blättern über alle ihre Beiträge
        $persons[$a] = array_values(array_unique(array_merge(nc_person_ids(gid_cid($uid)), nc_person_ids($a))));
        foreach ($persons[$a] as $x) if (isset($ctx['blocked'][$x])) { unset($authors[$a]); break; }
    }
    if (!$authors) return [];
    $hidden = gwf_hidden_set('comm', false); $badMedia = gwf_moderated_media();
    if ($mediaId !== null && isset($badMedia[$mediaId])) return [];
    $ids = array_keys($authors);
    do {
        $sql = "SELECT id, author, text, media, created FROM comm_posts WHERE rating = 'nsfw' AND rated_by_mod = 0 AND parent = 0 AND status = 'visible' AND room_id = 0 AND author IN (" . implode(',', array_fill(0, count($ids), '?')) . ')';
        $args = $ids;
        if ($only !== null) { $sql .= ' AND id = ?'; $args[] = (int)$only; }
        if ($mediaId !== null) { $sql .= ' AND media LIKE ?'; $args[] = '%"' . $mediaId . '"%'; }
        if ($after) { $sql .= ' AND (created < ? OR (created = ? AND id < ?))'; array_push($args, $after[0], $after[0], (int)$after[1]); }
        $st = nc_db()->prepare($sql . ' ORDER BY created DESC, id DESC LIMIT 100'); $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $p) {
            $after = [(int)$p['created'], (string)(int)$p['id']];
            $a = (string)$p['author']; $uid = $authors[$a] ?? 0;
            if (!$uid || isset($hidden[(string)(int)$p['id']])) continue;   // Groß/Klein der Datenbank-Sortierung: nur exakt freigegebene Kennungen
            $names[$a] ??= (string)(nx_account($a)['display_name'] ?? '');
            $item = ['src' => 'comm', 'ref' => (string)(int)$p['id'], 'uid' => $uid, 'own' => $uid === $ctx['uid'], 'name' => $names[$a], 'user' => '', 'at' => (int)$p['created'],
                'text' => (string)$p['text'], 'media' => array_values(array_filter(gwf_comm_media($p), fn($m) => !isset($badMedia[$m['id']])))];
            if (($item['text'] === '' && !$item['media']) || !gwf_item_ok($ctx, $item, $persons[$a], $hidden)) continue;   // Sperrliste prüft den rohen Text
            $selves[$uid] ??= (string)(user_load($uid)['username'] ?? '');
            $item['text'] = gwf_mask_mentions($item['text'], $selves[$uid]);
            $out[] = $item;
            if (count($out) >= $limit) break 2;
        }
    } while (count($rows) === 100);
    return $out;
}

// ---------------------------------------------------------------- Quelle GhostSocials (signierter Aufruf, nur serverseitig)

/** einer von GWF_SOCIAL_SLOTS Plätzen (Dateisperre) oder null – so belegt die Ansicht nie alle PHP-Arbeiter, die GhostSocials für die Rückfrage braucht */
function gwf_peer_slot() {
    for ($i = 0; $i < GWF_SOCIAL_SLOTS; $i++) {
        $h = @fopen(DATA_DIR . '/gwf-peer-' . $i . '.lock', 'c');
        if ($h && flock($h, LOCK_EX | LOCK_NB)) return $h;
        if ($h) fclose($h);
    }
    return null;
}
/** Pause nach einem Fehlschlag aufheben (Tests, Zentrale) */
function gwf_peer_reset(): void { set_setting('gwf_peer_down', '0'); }

/** eine Anfrage „peer.list“ → geprüfte Antwort oder null (nicht erreichbar, älterer Stand, kein Konto/Tor dort, alle Plätze belegt, gerade Pause) */
function gwf_peer(int $viewerUid, array $subs, string $before, int $limit): ?array {
    if ((int)setting('gwf_peer_down', '0') > gwf_now()) return null;
    $slot = gwf_peer_slot();
    if (!$slot) return null;
    try {
        require_once __DIR__ . '/sozapi.php';
        $r = sozapi_call('peer.list', ['viewer' => (string)$viewerUid, 'subs' => array_values($subs), 'before' => $before, 'limit' => $limit]);
    } catch (Throwable $e) { set_setting('gwf_peer_down', (string)(gwf_now() + GWF_SOCIAL_PAUSE)); error_log('gwfeed: GhostSocials – ' . get_class($e)); return null; }
    finally { flock($slot, LOCK_UN); fclose($slot); }
    return ($r['linked'] ?? false) === true && is_array($r['items'] ?? null) ? $r : null;
}

/** ein Eintrag der Antwort streng geprüft (nur angefragte Konten, nur signierte Bild-Pfade) oder null. 'check' = voller Text für den Filter */
function gwf_peer_item($x, array $subs): ?array {
    if (!is_array($x)) return null;
    $id = $x['id'] ?? null; $sub = $x['sub'] ?? null; $at = $x['at'] ?? null; $text = $x['text'] ?? null; $user = $x['user'] ?? null;
    if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,17}$/D', $id) || !is_string($sub) || !in_array($sub, $subs, true)) return null;
    if (!is_int($at) || $at <= 0 || !is_string($text) || !is_string($user) || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $user)) return null;
    $check = $x['check'] ?? null;   // ohne den vollen Text zum Prüfen (älterer Stand oder zu lang) wird nichts gezeigt
    if (!is_string($check) || mb_strlen($check) > GWF_CHECK_MAX) return null;
    $media = [];
    foreach (array_slice(is_array($x['media'] ?? null) ? $x['media'] : [], 0, 4) as $m) {
        if (!is_array($m) || !is_string($m['path'] ?? null) || !preg_match(GWF_SOCIAL_PATH_RE, $m['path'])) continue;
        $media[] = ['id' => '', 'path' => $m['path'], 'alt' => is_string($m['alt'] ?? null) ? mb_substr(mb_scrub($m['alt']), 0, 1500) : '',
            'w' => max(0, min(20000, (int)($m['w'] ?? 0))), 'h' => max(0, min(20000, (int)($m['h'] ?? 0)))];
    }
    $whole = count((array)($x['media'] ?? [])) === count($media);   // ein verworfenes Bild = Stand nicht vollständig bekannt
    // Zeit der letzten Bearbeitung (null = nie); fehlt das Feld (älterer Stand dort), bleibt der Stand unbestimmbar (gwf_social_fp)
    $edited = array_key_exists('edited_at', $x) && ($x['edited_at'] === null || (is_int($x['edited_at']) && $x['edited_at'] >= 0)) ? ['edited_at' => $x['edited_at']] : [];
    return $edited + ['whole' => $whole, 'id' => $id, 'sub' => $sub, 'at' => $at, 'user' => $user, 'name' => is_string($x['name'] ?? null) ? mb_substr(mb_scrub($x['name']), 0, 100) : '',
        'text' => mb_substr(mb_scrub($text), 0, 1001), 'check' => mb_scrub($check),
        'media' => $media, 'video' => ($x['video'] ?? false) === true];
}

/**
 * Stand eines Beitrags aus GhostSocials: ungekürzter, unmaskierter Text ('check'), die Nummern der Bilder (stehen im signierten Pfad,
 * GWF_SOCIAL_PATH_RE) und die Zeit der letzten Bearbeitung ('edited_at' – so gilt auch Hin- und Zurücktauschen als geändert). '' = nicht vollständig bestimmbar (fehlende Angaben, Video, verworfenes Bild) – zählt als „geändert“.
 */
function gwf_social_fp(?array $x): string {
    if (!$x || !is_string($x['check'] ?? null) || !is_array($x['media'] ?? null) || !empty($x['video']) || ($x['whole'] ?? false) !== true || !array_key_exists('edited_at', $x)) return '';
    if (count($x['media']) >= 4) return '';   // gemeldet werden höchstens vier, erlaubt sind mehr: weitere Bilder blieben unbemerkt
    $ids = [];
    foreach ($x['media'] as $m) { if (!preg_match('~^/gn/m/([0-9]{1,20})/~', (string)($m['path'] ?? ''), $n)) return ''; $ids[] = $n[1]; }
    return $x['check'] === '' && !$ids ? '' : hash('sha256', $x['check'] . "\0" . implode(',', $ids) . "\0" . (int)$x['edited_at']);
}
/** genau EIN Beitrag $ref des Kontos $authorUid, so wie $viewerUid ihn dort sehen darf – null = nicht (mehr) da bzw. nicht abrufbar */
function gwf_social_post(int $viewerUid, int $authorUid, string $ref): ?array {
    if (!gwf_ref_ok('social', $ref) || $authorUid <= 0 || ($GLOBALS['__gwf_peer_spent'] ?? 0.0) > GWF_SOCIAL_SECONDS) return null;
    $t = microtime(true);
    $r = gwf_peer($viewerUid, [(string)$authorUid], (string)((int)$ref + 1), 1);
    $GLOBALS['__gwf_peer_spent'] = ($GLOBALS['__gwf_peer_spent'] ?? 0.0) + microtime(true) - $t;   // viele Meldungen + hängende Gegenstelle: nur noch Links
    $x = $r ? gwf_peer_item($r['items'][0] ?? null, [(string)$authorUid]) : null;
    return $x && $x['id'] === $ref ? $x : null;
}

/** [Konto-Nummer als Text => Konto-Nummer] aller mit gültiger Freigabe, die gerade gezeigt werden dürfen */
function gwf_social_authors(): array {
    gwf_schema();
    $st = site_db()->prepare("SELECT user_id, uname FROM gwf_share WHERE src = 'social' AND ver = ? ORDER BY created DESC, user_id"); $st->execute([GWF_SHARE_VER]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $uid = (int)$r['user_id'];
        $a = $uid > 0 ? user_load($uid) : null;
        if (!strip_optin_match($a, (string)$r['uname']) || !gwf_social_may($a) || !gwf_author_ok($a)) continue;
        $out[(string)$uid] = $uid;
    }
    return $out;
}

/**
 * GhostSocials: neueste zuerst. $meta: 'gone' = Quelle gerade nicht da, 'more' = dort gibt es noch ältere, 'floor' = bis zu dieser Nummer ist
 * vollständig nachgesehen (für die Blättermarke, wenn alles Gefundene herausgefiltert wurde).
 */
function gwf_list_social(array $ctx, ?array $after, int $limit, ?string $only, array &$meta): array {
    $base = gwf_social_url();
    if ($base === '') { $meta['gone'] = true; return []; }
    $authors = gwf_social_authors();
    $persons = [];
    foreach ($authors as $sub => $uid) {   // Blockierte gar nicht erst anfragen
        $persons[$sub] = nc_person_ids(gid_cid($uid));
        foreach ($persons[$sub] as $x) if (isset($ctx['blocked'][$x])) { unset($authors[$sub]); break; }
    }
    if (!$authors) return [];
    if ($only === null) {   // Bremse je Person: häufiges Neuladen belastet nicht beide Server
        require_once __DIR__ . '/sozapi.php';
        if (!sozapi_rate_hit('pl:' . $ctx['uid'], 60, GWF_SOCIAL_PAGES, gwf_now())) { $meta['gone'] = true; return []; }
    }
    $hidden = gwf_hidden_set('social', false);
    $chunks = array_slice(array_chunk(array_map('strval', array_keys($authors)), GWF_SOCIAL_SUBS), 0, GWF_SOCIAL_CHUNKS);
    $until = microtime(true) + GWF_SOCIAL_SECONDS;
    $found = []; $floor = 0; $more = false;
    foreach ($chunks as $subs) {
        if (microtime(true) > $until) { $meta['gone'] = true; return []; }   // zu langsam: lieber ohne diese Quelle als eine hängende Seite
        $before = $only !== null ? (string)((int)$only + 1) : ($after ? (string)$after[1] : '');
        $got = 0; $open = true; $low = 0;
        for ($call = 0; $call < GWF_SOCIAL_CALLS && $open && $got < $limit; $call++) {
            if ($call > 0 && microtime(true) > $until) break;
            $r = gwf_peer($ctx['uid'], $subs, $before, $only !== null ? 1 : GWF_SOCIAL_BATCH);
            if ($r === null) { $meta['gone'] = true; return []; }
            $open = ($r['more'] ?? false) === true && $only === null;
            $last = is_string($r['last'] ?? null) && preg_match('/^[1-9][0-9]{0,17}$/D', $r['last']) ? $r['last'] : '';
            foreach ($r['items'] as $raw) {
                $x = gwf_peer_item($raw, $subs);
                if (!$x || ($before !== '' && (int)$x['id'] >= (int)$before) || ($only !== null && $x['id'] !== $only)) continue;
                $uid = $authors[$x['sub']];
                $item = ['src' => 'social', 'ref' => $x['id'], 'uid' => $uid, 'own' => $uid === $ctx['uid'], 'name' => $x['name'], 'user' => $x['user'], 'at' => $x['at'],
                    'text' => $x['check'], 'media' => array_map(fn($m) => ['url' => rtrim($base, '/') . $m['path']] + $m, $x['media']),
                    'video' => $x['video'], 'link' => $base . '@' . $x['user'] . '/' . $x['id'], 'fp' => gwf_social_fp($x)];   // Stand vor dem Maskieren
                if (!gwf_item_ok($ctx, $item, $persons[$x['sub']], $hidden)) continue;
                $item['text'] = gwf_mask_mentions($x['text'], $x['user']);   // gefiltert wird oben der volle Text ('check'), gezeigt der kurze
                foreach ($item['media'] as &$m) $m['alt'] = gwf_mask_mentions($m['alt'], $x['user']);
                unset($m);
                $found[$x['id']] = $item; $got++;
            }
            if ($last === '' || ($before !== '' && (int)$last >= (int)$before)) { $open = false; break; }   // kein Fortschritt: nicht im Kreis fragen
            $before = $last; $low = (int)$last;
        }
        if ($open) { $more = true; $floor = max($floor, $low); }
    }
    // nur so weit, wie ALLE Gruppen vollständig nachgesehen sind – sonst käme beim Blättern etwas außer der Reihe
    if ($floor > 0) $found = array_filter($found, fn($i) => (int)$i['ref'] >= $floor);
    krsort($found, SORT_NUMERIC);
    if (count($found) > $limit) $more = true;
    $meta['more'] = $more; $meta['floor'] = $floor > 0 ? (string)$floor : '';
    return array_slice(array_values($found), 0, $limit);
}

/** Beiträge einer Quelle – jeder Fehler = Quelle leer (die anderen bleiben) */
function gwf_list(array $ctx, string $src, ?array $after, int $limit, ?string $only = null, array &$meta = []): array {
    try {
        if ($src === 'social') return nc_person_cached(function () use ($ctx, $after, $limit, $only, &$meta) { return gwf_list_social($ctx, $after, $limit, $only, $meta); });
        if ($src === 'strip') return nc_person_cached(fn() => gwf_list_strip($ctx, $after, $limit, $only));
        if ($src === 'comm') return nc_person_cached(fn() => gwf_list_comm($ctx, $after, $limit, $only));
    } catch (Throwable $e) { error_log('gwfeed: Quelle ' . $src . ' – ' . $e->getMessage()); if ($src === 'social') $meta['gone'] = true; }
    return [];
}

// ---------------------------------------------------------------- Mischen und Blättern

/** Blättermarke „s<Zeit>.<Nummer>_c<Zeit>.<Nummer>_o<Zeit>.<Nummer>“ (je Quelle der letzte gezeigte Beitrag, feste Reihenfolge) – bei jeder Abweichung: leer (erste Seite) */
const GWF_CURSOR_KEYS = ['s' => 'strip', 'c' => 'comm', 'o' => 'social'];
function gwf_cursor_parse(string $c): array {
    if ($c === '' || strlen($c) > 200) return [];
    $out = []; $last = -1; $order = array_keys(GWF_CURSOR_KEYS);
    foreach (explode('_', $c) as $part) {
        if (!preg_match('/^([sco])(\d{1,12})\.([0-9a-f]{1,24})$/D', $part, $m)) return [];
        $pos = array_search($m[1], $order, true); $src = GWF_CURSOR_KEYS[$m[1]];
        if ($pos <= $last || !gwf_ref_ok($src, $m[3])) return [];
        $last = $pos; $out[$src] = [(int)$m[2], $m[3]];
    }
    return $out;
}
function gwf_cursor_make(array $cur): string {
    $p = [];
    foreach (GWF_CURSOR_KEYS as $k => $src) if (isset($cur[$src])) $p[] = $k . $cur[$src][0] . '.' . $cur[$src][1];
    return implode('_', $p);
}

/**
 * Eine Seite, nach Zeit gemischt → ['why' => Grund|'', 'sources' => offene Quellen, 'items' => [...], 'next' => Blättermarke|''].
 * Eintrag: src, ref, uid (intern, nie ausgeben), own, name, user, at, text (roh, beim Ausgeben escapen), media [id, alt, w, h];
 * social zusätzlich media[url] (signierte Adresse auf GhostSocials), video, link.
 * $filter: '' (alle offenen) | 'strip' | 'comm' | 'social'; eine geschlossene oder unbekannte Quelle ergibt eine leere Liste.
 */
function gwf_page(?array $u, string $filter = '', string $cursor = ''): array {
    $none = ['why' => '', 'sources' => [], 'items' => [], 'next' => ''];
    if (($why = gwf_reason($u)) !== '') return ['why' => $why] + $none;
    try { $ctx = gwf_viewer_ctx($u); }
    catch (Throwable $e) { error_log('gwfeed: Sperren nicht lesbar – ' . $e->getMessage()); return ['why' => 'fehler'] + $none; }
    $open = gwf_sources($u);
    $cur = gwf_cursor_parse($cursor);
    $all = []; $meta = [];
    foreach ($filter === '' ? $open : array_intersect($open, [$filter]) as $src) {
        $m = [];
        $all = array_merge($all, gwf_list($ctx, $src, $cur[$src] ?? null, GWF_PAGE + 1, null, $m));
        if ($src === 'social') $meta = $m;
    }
    if (!empty($meta['gone'])) $open = array_values(array_diff($open, ['social']));   // nicht erreichbar/kein Konto dort: die Quelle fehlt still
    usort($all, 'gwf_cmp');
    $items = array_slice($all, 0, GWF_PAGE);
    foreach ($items as $i) $cur[$i['src']] = [$i['at'], $i['ref']];
    $next = count($all) > GWF_PAGE;
    if (!empty($meta['more'])) {   // GhostSocials hat noch ältere: auch dann weiterblättern, wenn auf dieser Seite alles von dort gefiltert war
        $next = true;
        if (($meta['floor'] ?? '') !== '' && !in_array('social', array_column($all, 'src'), true)) $cur['social'] = [0, $meta['floor']];
    }
    return ['why' => '', 'sources' => $open, 'items' => $items, 'next' => $next ? gwf_cursor_make($cur) : ''];
}

/** genau ein sichtbarer Beitrag (z. B. zum Melden) – null für „gibt es nicht“, „nicht freigegeben“, „blockiert“ und „kein Zugang“ gleichermaßen */
function gwf_find(?array $u, string $src, string $ref): ?array {
    if (!gwf_ref_ok($src, $ref) || !in_array($src, gwf_sources($u), true)) return null;
    try { $ctx = gwf_viewer_ctx($u); } catch (Throwable $e) { return null; }
    return gwf_list($ctx, $src, null, 1, $ref)[0] ?? null;
}

/** Community-Bild: volles Tor, Freigabe und sichtbarer Beitrag je Abruf neu → [Typ, Inhalt] oder null. GhostStrip-Bilder laufen über strip.php. */
function gwf_media(?array $u, string $id): ?array {
    if (!preg_match('/^[0-9a-f]{24}$/D', $id) || !in_array('comm', gwf_sources($u), true)) return null;
    try {
        foreach (nc_person_cached(fn() => gwf_list_comm(gwf_viewer_ctx($u), null, 20, null, $id)) as $item) {
            if (!in_array($id, array_column($item['media'], 'id'), true)) continue;
            $m = nc_media_row($id);
            $bin = @file_get_contents(nc_dir() . '/' . $id . '.bin');
            return $m && is_string($bin) && $bin !== '' ? [$m['mime'], $bin] : null;
        }
    } catch (Throwable $e) { error_log('gwfeed: Bild – ' . $e->getMessage()); }
    return null;
}

// ---------------------------------------------------------------- Löschen, Export, Fristen

/** „alle 18+-Daten löschen“: Freigaben (auch GhostStrip – sie gälte sonst nach dem nächsten Einschalten von NSFW still weiter) und Nachweise weg → Zahl der Zeilen. gwf_strike bleibt (sonst wäre die Sperre so umgehbar). */
function gwf_share_wipe(int $uid): int {
    if ($uid <= 0) return 0;
    require_once __DIR__ . '/strip.php';
    gwf_schema(); strip_schema();
    $n = 0;
    foreach (['strip_optin', 'gwf_share', 'gwf_share_log'] as $t) { $st = site_db()->prepare('DELETE FROM ' . $t . ' WHERE user_id = ?'); $st->execute([$uid]); $n += $st->rowCount(); }
    return $n;
}

/**
 * Konto gelöscht (aus g18_delete_user, alle Löschwege): Freigaben (auch GhostStrip), Nachweise, eigene „Hier nicht zeigen“ weg; in Meldungen
 * und Moderations-Ausblendungen verschwindet die Konto-Nummer (die Ausblendung selbst bleibt, solange es den Beitrag geben könnte). Nie werfend.
 */
function gwf_delete_user(int $uid): void {
    if ($uid <= 0) return;
    try { gwf_schema(); } catch (Throwable $e) { error_log('gwfeed: Löschen beim Konto-Löschen – ' . get_class($e)); }
    try { $have = db_tables(site_db()); } catch (Throwable $e) { error_log('gwfeed: Löschen beim Konto-Löschen – ' . get_class($e)); return; }
    foreach ([['DELETE FROM strip_optin WHERE user_id = ?'], ['DELETE FROM gwf_share WHERE user_id = ?'], ['DELETE FROM gwf_share_log WHERE user_id = ?'],
              ["DELETE FROM gwf_hidden WHERE author_uid = ? AND reason = '" . GWF_HIDE_SELF . "'"], ['UPDATE gwf_hidden SET author_uid = 0 WHERE author_uid = ?'],
              ['UPDATE gwf_hidden SET by_id = 0 WHERE by_id = ?'], ['UPDATE gwf_reports SET reporter_uid = 0 WHERE reporter_uid = ?'],
              ['UPDATE gwf_reports SET author_uid = 0 WHERE author_uid = ?'], ['UPDATE gwf_reports SET resolver = 0 WHERE resolver = ?'],
              ['DELETE FROM gwf_report_block WHERE user_id = ?'], ['UPDATE gwf_report_block SET by_id = 0 WHERE by_id = ?'], ['DELETE FROM gwf_notify WHERE user_id = ?'],
              ['UPDATE gwf_evidence SET author_uid = 0 WHERE author_uid = ?'], ['UPDATE gwf_evidence SET authority_by = 0 WHERE authority_by = ?']] as [$sql]) {
        if (!preg_match('/^(?:DELETE FROM|UPDATE) (\w+)/', $sql, $m) || !in_array($m[1], $have, true)) continue;   // nie angelegte Tabelle (z. B. GhostStrip unbenutzt)
        try { site_db()->prepare($sql)->execute([$uid]); } catch (Throwable $e) { error_log('gwfeed: Löschen beim Konto-Löschen – ' . get_class($e)); }
    }
    // Freigabe-Sperre: wie die Sprach-Sperre nur so lange, wie die Person wiedererkannt werden kann (behaltene VRChat-Zuordnung, gid_merges) –
    // sonst geht sie mit. Gespeichert sind nur Quelle, Nummer, Konto-Nummer und Zeit.
    if (in_array('gwf_strike', $have, true)) try {
        require_once __DIR__ . '/gcvoice.php';
        if (!gv_link_kept($uid)) site_db()->prepare('DELETE FROM gwf_strike WHERE user_id = ?')->execute([$uid]);
    } catch (Throwable $e) { error_log('gwfeed: Löschen beim Konto-Löschen – ' . get_class($e)); }
}
/** hat eine dieser Kennungen wegen minor/consent entzogene Freigaben? (gid_keep_link: dann bleibt die Zuordnung wie bei einer Sperre) */
function gwf_has_strikes(array $cids): bool {
    if (setting('gwf_schema', '0') === '0') return false;
    $uids = [];
    foreach ($cids as $c) if (preg_match('/^gn_([1-9][0-9]{0,9})$/D', (string)$c, $m)) $uids[] = (int)$m[1];
    if (!$uids) return false;
    gwf_schema();
    $st = site_db()->query('SELECT COUNT(*) FROM gwf_strike WHERE user_id IN (' . implode(',', $uids) . ')');
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n > 0;
}

/**
 * eigene Daten dieser Ansicht: mit offenem Tor (g18_gate) alles Eigene; ohne (z. B. Ghost18 ausgeschaltet) nur die eigenen Freigaben und ihre
 * Nachweise – Auskunft über das, was noch gilt, muss immer gehen. Ohne Daten bzw. „Ansicht als Rolle“ null. Nie Angaben über andere.
 */
function gwf_export(?array $u): ?array {
    try {
        $uid = gwf_self($u);
        gwf_deps(); gwf_schema(); strip_schema();
        $full = g18_gate($u) === '';
        $q = function (string $sql) use ($uid): array { $st = site_db()->prepare($sql); $st->execute([$uid]); return $st->fetchAll(PDO::FETCH_ASSOC); };
        $out = [
            'freigaben' => $q('SELECT src, ver, created FROM gwf_share WHERE user_id = ? ORDER BY src'),
            'ghoststrip_freigabe' => $q('SELECT created FROM strip_optin WHERE user_id = ?'),
            'nachweise' => $q('SELECT src, action, ver, at FROM gwf_share_log WHERE user_id = ? ORDER BY id'),
            'entzogen' => $q('SELECT src, at FROM gwf_strike WHERE user_id = ? ORDER BY at, src'),
        ];
        if ($full) $out += [
            'ausgeblendet' => $q("SELECT src, ref, at FROM gwf_hidden WHERE author_uid = ? AND reason = '" . GWF_HIDE_SELF . "' ORDER BY at, ref"),
            'meldungen' => $q('SELECT src, ref, reason, note, created, status FROM gwf_reports WHERE reporter_uid = ? ORDER BY id'),
        ];
        return array_filter($out) ?: null;
    } catch (Throwable $e) { if (!$e instanceof GwfError) error_log('gwfeed: Export – ' . $e->getMessage()); return null; }
}

/** Fristen (Aufgabe „cleanup“): erledigte Meldungen und Nachweise widerrufener Freigaben nach einem Jahr → Zahl der Zeilen */
function gwf_cleanup(?int $now = null): int {
    gwf_schema();
    $cut = ($now ?? gwf_now()) - GWF_KEEP_SECONDS;
    $db = site_db();
    $st = $db->prepare("DELETE FROM gwf_reports WHERE status <> 'open' AND resolved > 0 AND resolved < ?"); $st->execute([$cut]);
    $n = $st->rowCount();
    $st = $db->prepare('DELETE FROM gwf_released WHERE at < ?'); $st->execute([$cut]); $n += $st->rowCount();
    foreach ($db->query('SELECT user_id FROM gwf_strike GROUP BY user_id HAVING COUNT(*) < ' . GWF_STRIKES)->fetchAll(PDO::FETCH_COLUMN) as $x) {   // ohne Sperre: nach einem Jahr verjährt
        $del = $db->prepare('DELETE FROM gwf_strike WHERE user_id = ? AND at < ?'); $del->execute([(int)$x, $cut]);
        $n += $del->rowCount();
    }
    require_once __DIR__ . '/gwfmod.php';
    $n += gwf_evidence_expire($now ?? gwf_now());
    $n += gwf_minor_expire($now ?? gwf_now());
    gwf_jobs_run($now ?? gwf_now());
    $st = $db->prepare('DELETE FROM gwf_strip_seen WHERE at < ?'); $st->execute([$cut]); $n += $st->rowCount();
    $st = $db->prepare('DELETE FROM gwf_evidence WHERE gone_at > 0 AND gone_at < ? AND authority_at = 0'); $st->execute([$cut]); $n += $st->rowCount();
    $st = $db->prepare("SELECT id, user_id, src FROM gwf_share_log WHERE action = 'aus' AND at < ?"); $st->execute([$cut]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $later = $db->prepare("SELECT COUNT(*) FROM gwf_share_log WHERE user_id = ? AND src = ? AND action = 'an' AND id > ?"); $later->execute([$r['user_id'], $r['src'], $r['id']]);
        $again = (int)$later->fetchColumn() > 0; $later->closeCursor();
        if ($again) continue;
        $del = $db->prepare('DELETE FROM gwf_share_log WHERE user_id = ? AND src = ? AND id <= ?'); $del->execute([$r['user_id'], $r['src'], $r['id']]);
        $n += $del->rowCount();
    }
    return $n;
}
