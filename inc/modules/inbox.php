<?php
declare(strict_types=1);
/**
 * 📬 Internes Postfach (9.6): Jedes Konto hat die feste Adresse u<ID>@post.<domain>. Dienste auf demselben Server
 * (Gameserver-Panel, Mastodon, später weitere) schicken ihre Mails über das lokale Postfix; Postfix übergibt Mails
 * an post.<domain> per Pipe an tools/inbox-deliver.php → inbox_deliver(). Die Webseite zeigt sie unter postfach.php.
 *
 *   • Adresse    ID-basiert (bleibt bei Namensänderung gleich); Domain aus der Einstellung „inbox_domain“ (setzt das Root-Script),
 *                sonst post.<Host der Webseite>.
 *   • Speicher   Tabelle inbox_mail (Site-Datenbank, Migration 4 in inc/core/site.php) – Text immer, HTML nur nach strenger
 *                Bereinigung (eigene Allowlist, keine Skripte/Styles/fremden Bilder). Anhänge werden nie gespeichert.
 *   • Grenzen    10 MB je Mail, 500 Mails / 50 MB je Konto (älteste fallen weg), 90 Tage Aufbewahrung (Aufgabe „postfach“).
 *   • Zustellung unabhängig davon, wie die Mail ankam (lokal oder über den öffentlichen MX) – nur Rohtext + Empfänger.
 *   • Phase 2 (9.7, „ghostnode mail an“): zusätzlich <benutzername>@<domain> (Einstellung „mail_domain“, setzt das Root-Script),
 *                alte Namen 90 Tage als Alias (inbox_alias), Spam-Markierung von rspamd,
 *                Schreiben/Antworten nach außen (mail_send: eigener Absender, ≤ 10 Empfänger, ≤ 50 am Tag, Recht mail.send).
 *                Postfix kennt die gültigen Empfänger nur über die Liste aus „inbox-deliver.php --export-addresses“ (kein DB-Zugang).
 *   • Team-Postfächer (📮, Migration 28): contact@, info@, support@, webmaster@, admin@ und die RFC-2142-Adressen (postmaster@, abuse@,
 *                hostmaster@, security@) landen EINMAL in einem gemeinsamen Postfach (Tabelle team_mail, box = lokaler Teil) – keine Kopien
 *                mehr bei jeder RootAdmin. Lesen mit Recht admin.mail.read, Schreiben als contact@ … mit admin.mail.write, beides nur mit
 *                Zwei-Faktor-Anmeldung (team_mail_denied). In PHP hat jedes Team-Postfach eine feste negative Nummer (TEAM_BOXES) – so
 *                arbeiten Liste, Lesen, Markieren, Papierkorb … mit derselben Funktion; inbox_store() wählt Tabelle und Spalte.
 *                Konten haben immer Nummern > 0, Formulare und Sitzung liefern nie eine negative – nur postfach.php nach der Rechte-Prüfung.
 * Eigener MIME-Parser (RFC 2045–2047, 2231 nur für Dateinamen-Erkennung); Vorbild für Ablauf und Randfälle waren die RFCs selbst,
 * kein fremder Code.
 */
require_once __DIR__ . '/../core/site.php';

const INBOX_MAX_BYTES = 10 * 1024 * 1024;   // 9.7: wie message_size_limit des öffentlichen Mailservers
const INBOX_CAP_COUNT = 500;
const INBOX_CAP_BYTES = 50 * 1024 * 1024;
const INBOX_RETENTION_DAYS = 90;
const INBOX_TRASH_DAYS = 30;              // Papierkorb wird nach 30 Tagen geleert
const INBOX_PURGE_DELETED_SEC = 86400;   // gelöschte Mails (Inhalt schon leer) nach einem Tag ganz entfernen
const INBOX_MAX_PARTS = 100;
const INBOX_MAX_DEPTH = 10;
// Rückgabewerte für Postfix (sysexits.h)
const INBOX_EX_OK = 0;
const INBOX_EX_DATAERR = 65;
const INBOX_EX_NOUSER = 67;
const INBOX_EX_TEMPFAIL = 75;

class InboxError extends RuntimeException {}

// ------------------------------------------------------------------ Adresse
/** Domain für interne Zustellung (z. B. post.ghostnode-labs.dev) */
function inbox_domain(): string {
    $ok = fn(string $d) => (bool)preg_match('/^(?=.{4,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d);
    $d = strtolower(trim(setting('inbox_domain', '')));
    if ($ok($d)) return $d;
    $host = strtolower((string)parse_url(setting('site_url', ''), PHP_URL_HOST));
    if ($host === '') $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $host = preg_replace('/^www\./', '', $host);
    return $ok('post.' . $host) ? 'post.' . $host : 'post.ghostnode.invalid';
}
function inbox_address(int $uid): string { return 'u' . $uid . '@' . inbox_domain(); }

/** Empfänger „u<ID>[+zusatz]@post.<domain>“ → Konto-ID oder 0 */
function inbox_recipient_uid(string $rcpt): int {
    $rcpt = strtolower(trim($rcpt, " \t\r\n<>"));
    if (!preg_match('/^u([1-9]\d{0,9})(?:\+[a-z0-9._=-]{0,64})?(?:@([a-z0-9.-]+))?$/', $rcpt, $m)) return 0;
    if (isset($m[2]) && $m[2] !== '' && $m[2] !== inbox_domain()) return 0;
    return (int)$m[1];
}

// ------------------------------------------------------------------ Phase 2: <benutzername>@<domain>, Aliasse, Sammeladressen
/** Lokale Teile, die nie einem Konto gehören (Rollen, Dienste, typische Missbrauchsziele) */
const MAIL_RESERVED = ['postmaster', 'abuse', 'hostmaster', 'webmaster', 'root', 'admin', 'noreply', 'no-reply', 'mailer-daemon', 'panel', 'social', 'security', 'info', 'support', 'contact', 'mail', 'dmarc'];
/** RFC 2142 (Rollen-Adressen) – seit den Team-Postfächern je ein eigenes Team-Postfach (vorher Kopien bei allen RootAdmin) */
const MAIL_ROLE_ADDRS = ['postmaster', 'abuse', 'hostmaster', 'security'];
/**
 * 📮 Team-Postfächer: lokaler Teil → feste Nummer in PHP (< 0; Konten sind > 0). In der Datenbank steht der Name (team_mail.box).
 * Reihenfolge = Anzeige im Umschalter, contact zuerst (Standard). Nummern nie umbelegen – nur hinten anhängen.
 */
const TEAM_BOXES = ['contact' => -1, 'info' => -2, 'support' => -3, 'webmaster' => -4, 'admin' => -5, 'postmaster' => -6, 'abuse' => -7, 'hostmaster' => -8, 'security' => -9];
const TEAM_CAP_COUNT = 2000;                 // je Team-Postfach (älteste fallen weg)
const TEAM_CAP_BYTES = 200 * 1024 * 1024;
const TEAM_PERM_READ = 'admin.mail.read';
const TEAM_PERM_WRITE = 'admin.mail.write';
const TEAM_PERM_ADMIN = 'mail.admin';   // Admin-Postfach-Recht: schließt das LESEN der Team-Postfächer ein (nicht das Schreiben)
const MAIL_ALIAS_DAYS = 90;     // alte Adresse nach einer Umbenennung
const MAIL_MAX_RCPT = 10;       // Empfänger je Mail
const MAIL_MAX_RCPT_ROOT = 100; // technische Obergrenze je Mail für RootAdmin (Schutz vor Unfällen/gestohlener Sitzung; kein Tageslimit)
const MAIL_MAX_TO_LEN = 3000;       // Zeichen im Feld „An“ (10 Adressen à 254 passen)
const MAIL_MAX_TO_LEN_ROOT = 26000; // RootAdmin: 100 Adressen à 254 + Trenner
const MAIL_DAILY_CAP = 50;      // Empfänger je Konto in 24 Stunden
const MAIL_MIN_AGE_DAYS = 3;    // neue Konten schreiben erst nach 3 Tagen (Administratoren und RootAdmin sofort)
const MAIL_MAX_BODY = 100000;   // Zeichen je Mail
if (!defined('MAIL_SENDMAIL')) define('MAIL_SENDMAIL', '/usr/sbin/sendmail');
if (!defined('INBOX_SUPERUSERS_FILE')) define('INBOX_SUPERUSERS_FILE', '/etc/ghostnode/superusers');

/** Domain der öffentlichen Adressen (z. B. ghostnode-labs.dev) – leer, solange der Mailserver aus ist */
function mail_domain(): string {
    $d = strtolower(trim(setting('mail_domain', '')));
    return preg_match('/^(?=.{4,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d) && $d !== inbox_domain() ? $d : '';
}
function mail_enabled(): bool { return mail_domain() !== ''; }

/** taugt als lokaler Teil einer Adresse? (nur a–z, 0–9, . _ -, nicht am Rand, keine zwei Punkte, kein „+“) */
function inbox_local_ok(string $l): bool {
    return strlen($l) <= 64 && (bool)preg_match('/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/', $l) && strpos($l, '..') === false;
}
/** Benutzername → lokaler Teil, '' wenn ungeeignet (Umlaute, Sonderzeichen, reserviert) – dann gibt es nur u<ID>@post.<domain> */
function inbox_username_local(string $username): string {
    if (preg_match('/[^\x21-\x7e]/', $username)) return '';
    $l = strtolower($username);
    return inbox_local_ok($l) && !in_array($l, MAIL_RESERVED, true) ? $l : '';
}
/** nur aktive Konten aus der Liste */
function inbox_active_ids(array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($x) => $x > 0)));
    if (!$ids) return [];
    $st = site_db()->prepare('SELECT id FROM users WHERE active = 1 AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
    $st->execute($ids);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
/** RootAdmin (Liste des Servers, „ghostnode rootadmin @name“); ohne Liste die aktiven Administratoren */
function inbox_superuser_ids(): array {
    $names = [];
    $f = INBOX_SUPERUSERS_FILE;
    if (@is_readable($f)) foreach ((array)@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        $l = strtolower(ltrim(trim((string)$l), '@'));
        if ($l !== '' && $l[0] !== '#') $names[] = $l;
    }
    $db = site_db(); $ids = [];
    foreach (array_unique($names) as $n) { $st = $db->prepare('SELECT id FROM users WHERE username = ? COLLATE NOCASE AND active = 1'); $st->execute([$n]); if ($id = (int)$st->fetchColumn()) $ids[] = $id; $st->closeCursor(); }
    if (!$ids) $ids = array_map('intval', $db->query("SELECT DISTINCT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id WHERE r.is_system = 1 AND r.kind = 'normal' AND u.active = 1 ORDER BY u.id")->fetchAll(PDO::FETCH_COLUMN));   // alle Rollen
    return inbox_active_ids($ids);
}
/** gültiger Alias (alter Name nach Umbenennung) → Konto-ID oder 0 */
function inbox_alias_uid(string $local, ?int $now = null): int {
    $st = site_db()->prepare('SELECT user_id FROM inbox_alias WHERE local = ? AND expires > ?');
    $st->execute([$local, $now ?? time()]);
    $id = (int)$st->fetchColumn(); $st->closeCursor();
    return $id;
}

/**
 * Empfänger → Konto-IDs (leer = unbekannt → 5.1.1). Für Zustellung UND die Empfänger-Liste von Postfix:
 *   u<ID>[+x]@post.<domain> · postmaster|abuse@post.<domain> → Team-Postfach (negative Nummer aus TEAM_BOXES)
 *   <name>[+x]@<mail_domain>: reservierte Namen nie ein Konto (Team-Adressen → Team-Postfach, Rest unzustellbar), sonst zuerst ein gültiger Alias
 *   (schützt die bisherige Person 90 Tage lang), dann der aktuelle Benutzername. Nur aktive Konten.
 */
function inbox_resolve(string $rcpt, ?int $now = null): array {
    $a = strtolower(trim($rcpt, " \t\r\n<>"));
    if (!preg_match('/^([^@\s]{1,64})(?:@([a-z0-9.-]{1,253}))?$/', $a, $m)) return [];
    $local = $m[1]; $dom = $m[2] ?? '';
    if (($p = strpos($local, '+')) !== false) $local = substr($local, 0, $p);
    if ($local === '') return [];
    if ($dom === '' || $dom === inbox_domain()) {
        if (preg_match('/^u([1-9]\d{0,9})$/', $local, $u)) return inbox_active_ids([(int)$u[1]]);
        if ($dom !== '' && in_array($local, ['postmaster', 'abuse'], true)) return [TEAM_BOXES[$local]];   // 📮 Team-Postfach
        return [];
    }
    $main = mail_domain();
    if ($main === '' || $dom !== $main || !inbox_local_ok($local)) return [];
    if (in_array($local, MAIL_RESERVED, true)) return isset(TEAM_BOXES[$local]) ? [TEAM_BOXES[$local]] : [];   // 📮 Team-Postfach, sonst nie zustellbar
    if ($aid = inbox_alias_uid($local, $now)) return inbox_active_ids([$aid]);
    $st = site_db()->prepare('SELECT id, username FROM users WHERE username = ? COLLATE NOCASE AND active = 1');
    $st->execute([$local]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r && inbox_username_local((string)$r['username']) === $local ? [(int)$r['id']] : [];
}
/** Hauptadresse eines Kontos: <name>@<domain>, sonst (Mailserver aus, Name ungeeignet, Name noch als Alias belegt) u<ID>@post.<domain> */
function inbox_user_address(array $u, ?int $now = null): string {
    $id = (int)($u['id'] ?? 0);
    $main = mail_domain();
    $l = inbox_username_local((string)($u['username'] ?? ''));
    if ($main !== '' && $l !== '' && inbox_resolve($l . '@' . $main, $now) === [$id]) return $l . '@' . $main;
    return inbox_address($id);
}
/** nach einer Umbenennung: alter Name bleibt 90 Tage Alias (nur wenn er eine Adresse war); zurück zum alten Namen löscht den Alias */
function inbox_alias_on_rename(int $uid, string $oldName, string $newName, ?int $now = null): bool {
    $now = $now ?? time();
    $db = site_db();
    $new = inbox_username_local($newName);
    if ($new !== '') $db->prepare('DELETE FROM inbox_alias WHERE local = ? AND user_id = ?')->execute([$new, $uid]);
    $old = inbox_username_local($oldName);
    if ($old === '' || $old === $new) return false;
    $holder = inbox_alias_uid($old, $now);
    if ($holder && $holder !== $uid) return false;   // gehört schon (als Alias) jemand anderem – nicht übernehmen
    require_once __DIR__ . '/namenssperre.php';
    if (mail_domain() !== '' && ns_adresse_gesperrt($old . '@' . mail_domain())) return false;   // Adresse eines gelöschten Kontos (Sperrfrist)
    $db->prepare('DELETE FROM inbox_alias WHERE local = ?')->execute([$old]);
    $db->prepare('INSERT INTO inbox_alias (local, user_id, created, expires) VALUES (?, ?, ?, ?)')->execute([$old, $uid, $now, $now + MAIL_ALIAS_DAYS * 86400]);
    return true;
}
/** Aliasse eines Kontos (für die Anzeige) */
function inbox_aliases(int $uid, ?int $now = null): array {
    $st = site_db()->prepare('SELECT local, expires FROM inbox_alias WHERE user_id = ? AND expires > ? ORDER BY expires DESC');
    $st->execute([$uid, $now ?? time()]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/**
 * Empfänger-Liste für Postfix (relay_recipient_maps, texthash): „adresse OK“ je Zeile. Nur geprüfte lokale Teile – kein Leerzeichen,
 * kein Zeilenumbruch kann hineinkommen. Postfix selbst bekommt so nie Zugang zur Datenbank.
 */
function inbox_export_addresses(?int $now = null): array {
    $now = $now ?? time();
    $db = site_db(); $post = inbox_domain(); $main = mail_domain();
    $out = [];
    $users = $db->query('SELECT id, username FROM users WHERE active = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($users as $u) $out[] = 'u' . (int)$u['id'] . '@' . $post;
    $out[] = 'postmaster@' . $post; $out[] = 'abuse@' . $post;   // 📮 Team-Postfächer (gibt es immer)
    if ($main !== '') {
        $active = array_flip(array_map(fn($u) => (int)$u['id'], $users));
        $alias = [];
        $st = $db->prepare('SELECT local, user_id FROM inbox_alias WHERE expires > ?'); $st->execute([$now]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) if (inbox_local_ok((string)$a['local']) && !in_array($a['local'], MAIL_RESERVED, true) && isset($active[(int)$a['user_id']])) $alias[(string)$a['local']] = (int)$a['user_id'];
        foreach ($alias as $l => $_) $out[] = $l . '@' . $main;
        foreach ($users as $u) { $l = inbox_username_local((string)$u['username']); if ($l !== '' && !isset($alias[$l])) $out[] = $l . '@' . $main; }
        foreach (array_keys(TEAM_BOXES) as $b) $out[] = $b . '@' . $main;   // 📮 nur mit Mailserver-Domain
    }
    $out = array_values(array_unique(array_filter($out, fn($x) => (bool)preg_match('/^[a-z0-9._-]{1,64}@[a-z0-9.-]{4,200}$/', $x))));
    sort($out);
    return $out;
}

// ------------------------------------------------------------------ 📮 Team-Postfächer (contact@, info@ … – gemeinsam, Rechte admin.mail.read/write)
/**
 * Ablage einer Postfach-Nummer → [Tabelle, Spalte, Wert]: Konto (> 0) → inbox_mail.user_id, Team-Postfach (< 0) → team_mail.box.
 * Eine unbekannte negative Nummer ergibt den Wert '' – der trifft nie eine Zeile (box ist nie leer).
 */
function inbox_store(int $uid): array {
    if ($uid < 0) return ['team_mail', 'box', team_box_name($uid)];
    return ['inbox_mail', 'user_id', $uid];
}
function team_box_id(string $box): int { return TEAM_BOXES[$box] ?? 0; }
function team_box_name(int $id): string { $k = array_search($id, TEAM_BOXES, true); return $k === false ? '' : (string)$k; }
/** Mit Mailcow (umgeschaltet) gibt es nur das geteilte Postfach contact@ – admin@, info@ … sind dort Aliasse (inc/modules/mailcow.php) */
function team_mailcow(): bool {
    if (!function_exists('mcow_active')) { if (!is_file(__DIR__ . '/mailcow.php')) return false; require_once __DIR__ . '/mailcow.php'; }
    try { return mcow_active(); } catch (Throwable $e) { return false; }
}
/** Adresse eines Team-Postfachs: <box>@<mail_domain>; ohne Mailserver nur postmaster@/abuse@post.<domain>; sonst '' */
function team_box_address(string $box): string {
    if (!isset(TEAM_BOXES[$box])) return '';
    if (($main = mail_domain()) !== '') return $box . '@' . $main;
    return in_array($box, ['postmaster', 'abuse'], true) ? $box . '@' . inbox_domain() : '';
}
/** Absendername der Team-Postfächer (Einstellung „team_mail_name“, Standard „GhostNode Team“) */
function team_display_name(): string {
    $n = trim(preg_replace('/[\x00-\x1f\x7f<>"]+/', ' ', setting('team_mail_name', '')));
    return $n !== '' ? mb_substr($n, 0, 60) : 'GhostNode Team';
}
/**
 * Team-Postfächer für den Umschalter (Reihenfolge wie TEAM_BOXES, contact zuerst): die, die gerade Mails bekommen können
 * (mit Mailserver alle, mit Mailcow nur contact, ohne Mailserver postmaster/abuse@post) – dazu jedes, in dem noch Mails liegen.
 */
function team_boxes_visible(): array {
    $live = mail_domain() === '' ? ['postmaster', 'abuse'] : (team_mailcow() ? ['contact'] : array_keys(TEAM_BOXES));
    $have = [];
    try { $have = array_map('strval', site_db()->query('SELECT DISTINCT box FROM team_mail WHERE deleted_at IS NULL')->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) { /* Tabelle fehlt (vor Migration 28) */ }
    return array_values(array_filter(array_keys(TEAM_BOXES), fn($b) => in_array($b, $live, true) || in_array($b, $have, true)));
}
/**
 * Darf $u das Team-Postfach $box lesen ($write: als es schreiben/antworten)? '' = ja, sonst deutscher Grund.
 * Lesen: admin.mail.read, admin.mail.write ODER mail.admin (Besitzerin 2026-12-20; Schreiben enthält Lesen, mail.admin gibt kein Schreiben); Schreiben: admin.mail.write. Rechte aus $u (current_user –
 * so wirkt auch „Ansicht als Rolle“, die hier ohnehin gesperrt ist), Konto aktiv, Zwei-Faktor eingerichtet (wie andere Rechte der Zentrale).
 * Ob DIESE Anmeldung den zweiten Faktor bewiesen hat, prüft postfach.php zusätzlich (twofa_session_proved / guard_post).
 */
function team_mail_denied(?array $u, string $box, bool $write = false): string {
    if (!$u || empty($u['id']) || (int)$u['id'] <= 0) return 'Bitte anmelden.';
    if (!isset(TEAM_BOXES[$box])) return 'Dieses Team-Postfach gibt es nicht.';
    if (!empty($u['preview'])) return 'Team-Postfächer nicht während „Ansicht als Rolle“.';
    $p = (array)($u['permissions'] ?? []);
    $ok = $write ? in_array(TEAM_PERM_WRITE, $p, true) : (in_array(TEAM_PERM_READ, $p, true) || in_array(TEAM_PERM_WRITE, $p, true) || in_array(TEAM_PERM_ADMIN, $p, true));
    if (!$ok) return 'Dafür fehlt das Recht „' . ($write ? TEAM_PERM_WRITE : TEAM_PERM_READ) . '“.';
    $full = user_load((int)$u['id']);
    if (!$full || (int)$full['active'] !== 1 || user_expired($full)) return 'Dieses Konto ist gesperrt oder abgelaufen.';
    if (!function_exists('user_has_2fa')) require_once dirname(__DIR__) . '/core/webauthn.php';
    if (!user_has_2fa($full)) return 'Team-Postfächer gehen nur mit Zwei-Faktor-Anmeldung – richte sie unter „Mein Konto → Zwei-Faktor“ ein (Authenticator-App, Passkey oder Sicherheitsschlüssel).';
    return '';
}
/** darf $u überhaupt ein Team-Postfach sehen (Recht vorhanden – für den Umschalter; Zwei-Faktor etc. prüft team_mail_denied) */
function team_mail_any(?array $u): bool {
    $p = (array)($u['permissions'] ?? []);
    return $u && empty($u['preview']) && (in_array(TEAM_PERM_READ, $p, true) || in_array(TEAM_PERM_WRITE, $p, true) || in_array(TEAM_PERM_ADMIN, $p, true));
}
/** Darf $u jetzt als Team-Postfach senden? '' = ja (Mailserver an, Recht admin.mail.write, mit Mailcow nur als contact@) */
function team_send_denied(?array $u, string $box): string {
    if (!mail_enabled()) return 'Der Mailserver ist aus – Schreiben nach außen geht erst, wenn er auf dem Server eingeschaltet ist (ghostnode mail an).';
    if (($why = team_mail_denied($u, $box, true)) !== '') return $why;
    if (team_mailcow() && $box !== 'contact') return 'Mit Mailcow wird aus den Team-Postfächern nur als contact@ gesendet – bitte im Postfach „contact@“ antworten.';
    return '';
}
/**
 * 🌐 GhostMail (Besitzerin 2026-12-20): Konten OHNE Team-Recht öffnen statt postfach.php den Webmailer unter mail.<domain>.
 * → Adresse für die Weiterleitung, '' = hier bleiben (eigenes Postfach wie bisher). Nur wenn der Webmailer wirklich eingerichtet ist:
 *   Mailserver-Domain gesetzt + Recht mail.webmail; mit Mailcow (umgeschaltet, mcow_active) mcow_urls()['ui'] und ein bestätigtes
 *   Postfach (mailcow_box Stand 1), sonst der Webmailer der Mail-Programme (mp_webmail_url, Einstellung „webmail_url“, nur mit
 *   mailprog_on). Nie während „Ansicht als Rolle“, nie mit Team-Recht, nie auf den eigenen Host (keine Schleife).
 */
function postfach_webmail_redirect(?array $u, string $selfHost = ''): string { return team_mail_any($u) ? '' : postfach_webmail_url($u, $selfHost); }
/** Adresse des Webmailers für das EIGENE Postfach, auch mit Team-Recht (Link „Neue Mails in deinem eigenen Postfach“, Besitzerin 2026-12-31) – '' = keiner */
function postfach_webmail_url(?array $u, string $selfHost = ''): string {
    if (!$u || empty($u['id']) || (int)$u['id'] <= 0 || !empty($u['preview'])) return '';
    if (!in_array('mail.webmail', (array)($u['permissions'] ?? []), true) || !mail_enabled()) return '';
    $url = '';
    try {
        if (team_mailcow()) {
            $b = mcow_box((int)$u['id']);
            if ($b && (int)$b['state'] === 1) $url = (string)(mcow_urls()['ui'] ?? '');
        } else {
            if (!function_exists('mp_webmail_url')) require_once __DIR__ . '/mailprog.php';
            $url = mp_webmail_url();
        }
    } catch (Throwable $e) { return ''; }
    if (!preg_match('#^https://([a-z0-9.-]{4,200})/$#', $url, $m)) return '';
    $self = strtolower((string)preg_replace('/:\d+$/', '', trim($selfHost)));
    return $self !== '' && $m[1] === $self ? '' : $url;
}
/** ungelesene Mails je sichtbarem Team-Postfach → [box => Zahl] (eine Abfrage) */
function team_unread_counts(): array {
    $out = [];
    try {
        foreach (site_db()->query('SELECT box, COUNT(*) AS n FROM team_mail WHERE read_at IS NULL AND deleted_at IS NULL AND spam = 0 AND trashed_at IS NULL GROUP BY box')->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['box']] = (int)$r['n'];
    } catch (Throwable $e) { /* vor Migration 28 */ }
    return $out;
}

// ------------------------------------------------------------------ MIME
/** Kopf und Inhalt trennen, Kopfzeilen entfalten → [[name => [werte…]], body] */
function inbox_split(string $raw): array {
    $raw = str_replace("\r\n", "\n", $raw);
    $pos = strpos($raw, "\n\n");
    if (strncmp($raw, "\n", 1) === 0) { $head = ''; $body = substr($raw, 1); }
    elseif ($pos === false) { $head = $raw; $body = ''; }
    else { $head = substr($raw, 0, $pos); $body = substr($raw, $pos + 2); }
    $h = [];
    $head = preg_replace("/\n[ \t]+/", ' ', $head);   // RFC 5322: Faltung
    foreach (explode("\n", $head) as $line) {
        if (!preg_match('/^([!-9;-~]+):[ \t]*(.*)$/', $line, $m)) continue;
        $h[strtolower($m[1])][] = rtrim($m[2]);
    }
    return [$h, $body];
}
function inbox_h(array $h, string $name): string { return (string)($h[$name][0] ?? ''); }

/** „text/plain; charset="utf-8"; format=flowed“ → ['text/plain', ['charset' => 'utf-8', …]] */
function inbox_params(string $v): array {
    $parts = [];
    $cur = ''; $q = false;
    for ($i = 0, $n = strlen($v); $i < $n; $i++) {
        $c = $v[$i];
        if ($c === '"' && ($i === 0 || $v[$i - 1] !== '\\')) $q = !$q;
        if ($c === ';' && !$q) { $parts[] = $cur; $cur = ''; continue; }
        $cur .= $c;
    }
    $parts[] = $cur;
    $type = strtolower(trim((string)array_shift($parts)));
    $p = [];
    foreach ($parts as $x) {
        if (!preg_match('/^\s*([A-Za-z0-9_.*-]+)\s*=\s*(.*?)\s*$/s', $x, $m)) continue;
        $val = $m[2];
        if (strlen($val) >= 2 && $val[0] === '"' && substr($val, -1) === '"') $val = stripcslashes(substr($val, 1, -1));
        $k = strtolower($m[1]);
        if (substr($k, -1) === '*') {   // RFC 2231: charset'lang'%XX
            $k = rtrim(preg_replace('/\*\d+\*?$/', '', $k), '*');
            if (preg_match("/^([^']*)'[^']*'(.*)$/", $val, $e)) $val = inbox_utf8(rawurldecode($e[2]), $e[1]);
            $p[$k] = ($p[$k] ?? '') . $val;
        } else $p[$k] = $val;
    }
    return [$type, $p];
}

/** beliebigen Zeichensatz nach UTF-8 (unbekannt/kaputt → Windows-1252 als Annahme, ungültige Bytes entfernt) */
function inbox_utf8(string $s, string $charset): string {
    $cs = strtolower(trim($charset, " \t\"'"));
    if ($cs === '' || $cs === 'us-ascii' || $cs === 'ascii') $cs = 'utf-8';
    if ($cs === 'utf8') $cs = 'utf-8';
    if ($cs === 'utf-8') return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    if ($cs === 'iso-8859-1' || $cs === 'latin1') $cs = 'windows-1252';   // in der Praxis fast immer gemeint (WHATWG)
    static $mb = null;
    if ($mb === null) { $mb = []; foreach (mb_list_encodings() as $e) { $mb[strtolower($e)] = $e; foreach (mb_encoding_aliases($e) as $a) $mb[strtolower($a)] = $e; } }
    $out = null;
    if (isset($mb[$cs])) { try { $out = mb_convert_encoding($s, 'UTF-8', $mb[$cs]); } catch (Throwable $e) { $out = null; } }
    if ($out === null && function_exists('iconv') && preg_match('/^[a-z0-9_.:-]{1,40}$/', $cs)) { $r = @iconv($cs, 'UTF-8//IGNORE', $s); if ($r !== false) $out = $r; }
    if ($out === null) $out = mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    return mb_scrub($out, 'UTF-8');
}

/** RFC 2047: „=?utf-8?Q?Gr=C3=BC=C3=9Fe?= =?utf-8?B?…?=“ → UTF-8 (Leerraum zwischen zwei kodierten Wörtern fällt weg) */
function inbox_hdr_decode(string $v): string {
    $v = preg_replace('/(=\?[^?\s]+\?[BbQq]\?[^?\s]*\?=)\s+(?==\?[^?\s]+\?[BbQq]\?)/', '$1', $v);
    $out = preg_replace_callback('/=\?([^?\s]+)\?([BbQq])\?([^?\s]*)\?=/', function ($m) {
        $cs = preg_replace('/\*.*$/', '', $m[1]);   // RFC 2231: Sprache abtrennen
        $d = strtoupper($m[2]) === 'B' ? (string)base64_decode($m[3]) : quoted_printable_decode(str_replace('_', ' ', $m[3]));
        return inbox_utf8($d, $cs);
    }, $v);
    $out = (string)$out;
    if (!mb_check_encoding($out, 'UTF-8')) $out = mb_convert_encoding($out, 'UTF-8', 'Windows-1252');   // rohes 8-Bit im Kopf
    return trim(preg_replace('/[\x00-\x08\x0b-\x1f\x7f]+/', ' ', $out));
}

/** „Name <a@b>“, „a@b (Name)“, „a@b“ → [adresse, name] */
function inbox_addr(string $v): array {
    $v = inbox_hdr_decode($v);
    $addr = ''; $name = '';
    if (preg_match('/^(.*)<([^<>\s]+@[^<>\s]+)>/', $v, $m)) { $addr = $m[2]; $name = trim($m[1], " \t\"'"); }
    elseif (preg_match('/([^\s<>()"]+@[^\s<>()"]+)\s*(?:\((.*)\))?/', $v, $m)) { $addr = $m[1]; $name = trim((string)($m[2] ?? '')); }
    $addr = strtolower(mb_substr($addr, 0, 250));
    if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) $addr = '';
    return [$addr, mb_substr(str_replace(['\\"', '\\\\'], ['"', '\\'], $name), 0, 120)];
}

function inbox_decode_body(string $body, string $cte): string {
    $cte = strtolower(trim($cte));
    if ($cte === 'base64') return (string)base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body));
    if ($cte === 'quoted-printable') return quoted_printable_decode(preg_replace("/=[ \t]*\n/", "=\n", $body));
    return $body;
}

/**
 * Rohe Mail → ['from_addr', 'from_name', 'subject', 'message_id', 'text', 'html' (roh, unbereinigt), 'attachments']
 * multipart/alternative: text/plain und text/html werden gemerkt; multipart/mixed/related: Textteile gesammelt, Rest = Anhang.
 */
function inbox_parse(string $raw): array {
    [$h, $body] = inbox_split($raw);
    [$fa, $fn] = inbox_addr(inbox_h($h, 'from'));
    $out = ['from_addr' => $fa, 'from_name' => $fn, 'subject' => mb_substr(inbox_hdr_decode(inbox_h($h, 'subject')), 0, 300),
        'message_id' => mb_substr(trim(inbox_h($h, 'message-id'), " <>\t"), 0, 250), 'text' => '', 'html' => '', 'attachments' => 0,
        'spam' => inbox_spam_flag($h), 'bounce' => inbox_is_bounce($h, $fa), 'score' => inbox_spam_score($h),
        'to_hdr' => mb_substr(inbox_hdr_decode(implode(', ', array_merge((array)($h['to'] ?? []), (array)($h['cc'] ?? [])))), 0, 1000),
        'list' => (bool)array_filter(array_keys($h), fn($k) => strpos((string)$k, 'list-') === 0),
        'auto' => strtolower(trim(inbox_h($h, 'auto-submitted'))), 'precedence' => strtolower(trim(inbox_h($h, 'precedence')))];
    $st = ['text' => [], 'html' => [], 'att' => 0, 'parts' => 0];
    inbox_walk($h, $body, $st, 0);
    $out['text'] = implode("\n\n", $st['text']);
    $out['html'] = implode("\n<hr>\n", $st['html']);
    $out['attachments'] = $st['att'];
    return $out;
}
/** rspamd (Milter) setzt bei „add header“ X-Spam: Yes bzw. X-Spam-Status: Yes, … – irgendein „yes“ zählt (ein gefälschtes „No“ hebt es nie auf) */
function inbox_spam_flag(array $h): bool {
    foreach (['x-spam', 'x-spam-flag', 'x-spam-status'] as $k) foreach ((array)($h[$k] ?? []) as $v) if (preg_match('/^\s*(yes|true)\b/i', (string)$v)) return true;
    return false;
}
/** Spam-Punkte aus „X-Spam-Status: …, score=9.1“ (höchster Wert zählt – ein gefälschter niedriger Wert senkt nichts) */
function inbox_spam_score(array $h): float {
    $best = 0.0;
    foreach ((array)($h['x-spam-status'] ?? []) as $v) if (preg_match('/score=(-?\d{1,4}(?:\.\d{1,3})?)/i', (string)$v, $m)) $best = max($best, (float)$m[1]);
    return min($best, 999.0);
}
/** Unzustellbar-Meldung (RFC 3464) oder vom Mail-System */
function inbox_is_bounce(array $h, string $from): bool {
    [$t, $p] = inbox_params(inbox_h($h, 'content-type'));
    return ($t === 'multipart/report' && strtolower((string)($p['report-type'] ?? '')) === 'delivery-status') || (bool)preg_match('/^(mailer-daemon|postmaster)@/i', $from);
}
function inbox_walk(array $h, string $body, array &$st, int $depth): void {
    if (++$st['parts'] > INBOX_MAX_PARTS || $depth > INBOX_MAX_DEPTH) { $st['att']++; return; }
    [$type, $p] = inbox_params(inbox_h($h, 'content-type') ?: 'text/plain; charset=us-ascii');
    [$disp, $dp] = inbox_params(inbox_h($h, 'content-disposition'));
    if (strpos($type, 'multipart/') === 0 && ($p['boundary'] ?? '') !== '') {
        $kids = inbox_multipart($body, (string)$p['boundary']);
        if ($type === 'multipart/alternative') {
            // nur die beste Fassung je Art: letzte text/plain bzw. text/html (RFC 2046: aufsteigend „besser“)
            $alt = ['text' => [], 'html' => [], 'att' => 0, 'parts' => $st['parts']];
            foreach ($kids as $k) { [$kh, $kb] = inbox_split($k); $one = ['text' => [], 'html' => [], 'att' => 0, 'parts' => $alt['parts']]; inbox_walk($kh, $kb, $one, $depth + 1);
                $alt['parts'] = $one['parts']; if ($one['text']) $alt['text'] = $one['text']; if ($one['html']) $alt['html'] = $one['html']; $alt['att'] += $one['att']; }
            $st['parts'] = $alt['parts']; array_push($st['text'], ...$alt['text']); array_push($st['html'], ...$alt['html']); $st['att'] += $alt['att'];
            return;
        }
        foreach ($kids as $k) { [$kh, $kb] = inbox_split($k); inbox_walk($kh, $kb, $st, $depth + 1); }
        return;
    }
    $isAtt = $disp === 'attachment' || isset($dp['filename']) || isset($p['name']);
    if (!$isAtt && ($type === 'message/delivery-status' || $type === 'text/rfc822-headers')) { $st['text'][] = rtrim(inbox_utf8(inbox_decode_body($body, inbox_h($h, 'content-transfer-encoding')), 'utf-8')); return; }   // Bounce: Zustellbericht lesbar
    if (!$isAtt && ($type === 'text/plain' || $type === 'text/html' || $type === '')) {
        $txt = inbox_utf8(inbox_decode_body($body, inbox_h($h, 'content-transfer-encoding')), (string)($p['charset'] ?? 'us-ascii'));
        if ($type === 'text/html') $st['html'][] = $txt; else $st['text'][] = rtrim($txt);
        return;
    }
    $st['att']++;
}
/** Teile eines multipart-Inhalts (ohne Vorspann/Nachspann) */
function inbox_multipart(string $body, string $boundary): array {
    $b = '--' . $boundary;
    $parts = []; $cur = null;
    foreach (explode("\n", str_replace("\r\n", "\n", $body)) as $l) {
        $t = rtrim($l, " \t\r");
        if ($t === $b . '--') { if ($cur !== null) $parts[] = implode("\n", $cur); $cur = null; break; }   // Schluss-Trenner
        if ($t === $b) { if ($cur !== null) $parts[] = implode("\n", $cur); $cur = []; if (count($parts) >= INBOX_MAX_PARTS) { $cur = null; break; } continue; }
        if ($cur !== null) $cur[] = $l;   // Vorspann (vor dem ersten Trenner) fällt weg
    }
    if ($cur !== null) $parts[] = implode("\n", $cur);   // ohne Schluss-Trenner: Rest gehört zum letzten Teil
    return $parts;
}

// ------------------------------------------------------------------ HTML bereinigen
const INBOX_HTML_TAGS = ['p', 'br', 'div', 'span', 'b', 'strong', 'i', 'em', 'u', 's', 'strike', 'del', 'ins', 'small', 'sub', 'sup', 'blockquote', 'pre', 'code',
    'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'caption', 'a', 'center', 'font', 'abbr', 'q', 'cite', 'mark'];
/** samt Inhalt entfernen */
const INBOX_HTML_DROP = ['script', 'style', 'head', 'title', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'textarea', 'select', 'option',
    'svg', 'math', 'link', 'meta', 'base', 'noscript', 'template', 'audio', 'video', 'source', 'track', 'canvas', 'map', 'xml', 'portal', 'dialog'];
const INBOX_HTML_VOID = ['br', 'hr'];

/** Strenge Allowlist: eigene Ausgabe aus dem DOM (nichts geht ungeprüft durch). Leerer Text = HTML nicht zeigen. */
function inbox_html_sanitize(string $html): string {
    if (trim($html) === '' || !class_exists('DOMDocument')) return '';
    if (strlen($html) > 2 * 1024 * 1024) $html = substr($html, 0, 2 * 1024 * 1024);
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = $doc->loadHTML('<?xml encoding="UTF-8"?><!doctype html><html><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    if (!$ok) return '';
    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body) return '';
    $budget = 20000;   // Knoten-Obergrenze
    return trim(inbox_html_node($body, $budget, 0));
}
function inbox_html_node(DOMNode $n, int &$budget, int $depth): string {
    $out = '';
    foreach ($n->childNodes as $c) {
        if (--$budget < 0) break;
        if ($c instanceof DOMText) { $out .= htmlspecialchars($c->nodeValue ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'); continue; }
        if (!$c instanceof DOMElement) continue;   // Kommentare, CDATA, Verarbeitungsanweisungen fallen weg
        $tag = strtolower($c->tagName);
        if (in_array($tag, INBOX_HTML_DROP, true)) continue;
        if ($tag === 'img') {   // fremde Bilder nie laden (Tracking-Pixel) → Platzhalter
            $alt = trim((string)$c->getAttribute('alt'));
            $out .= '<span class="pf-img">[Bild entfernt' . ($alt !== '' ? ': ' . htmlspecialchars(mb_substr($alt, 0, 80), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '') . ']</span>';
            continue;
        }
        $inner = $depth < 60 ? inbox_html_node($c, $budget, $depth + 1) : '';
        if (!in_array($tag, INBOX_HTML_TAGS, true)) { $out .= $inner; continue; }   // unbekannt: nur den Inhalt behalten
        if ($tag === 'center' || $tag === 'font') { $out .= '<span>' . $inner . '</span>'; continue; }
        $attr = '';
        if ($tag === 'a') {
            $href = trim(preg_replace('/[\x00-\x20\x7f]+/', '', (string)$c->getAttribute('href')));
            if (preg_match('~^(https?://|mailto:)~i', $href) && strlen($href) <= 2000) $attr = ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '" target="_blank" rel="noopener noreferrer nofollow"';
            else { $out .= $inner; continue; }   // javascript:, data:, relative Links → nur Text
        }
        if (($tag === 'td' || $tag === 'th')) foreach (['colspan', 'rowspan'] as $a) { $v = (int)$c->getAttribute($a); if ($v > 1 && $v <= 50) $attr .= ' ' . $a . '="' . $v . '"'; }
        if (in_array($tag, ['abbr', 'a'], true) && ($t = trim((string)$c->getAttribute('title'))) !== '') $attr .= ' title="' . htmlspecialchars(mb_substr($t, 0, 200), ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
        $out .= in_array($tag, INBOX_HTML_VOID, true) ? '<' . $tag . '>' : '<' . $tag . $attr . '>' . $inner . '</' . $tag . '>';
    }
    return $out;
}
/** Text aus HTML (für Mails ohne Textteil) */
function inbox_html_text(string $html): string {
    if (!class_exists('DOMDocument')) return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $h = preg_replace('~<(br|/p|/div|/tr|/h[1-6]|/li|hr)\b[^>]*>~i', "$0\n", $html);
    $doc = new DOMDocument(); $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"?><html><body>' . $h . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    foreach (['script', 'style', 'head', 'title'] as $t) foreach (iterator_to_array($doc->getElementsByTagName($t)) as $x) $x->parentNode->removeChild($x);
    $t = (string)($doc->getElementsByTagName('body')->item(0)->textContent ?? '');
    return trim(preg_replace("/\n{3,}/", "\n\n", preg_replace("/[ \t]+\n/", "\n", $t)));
}

// ------------------------------------------------------------------ Zustellen (Postfix-Pipe → tools/inbox-deliver.php)
/**
 * Rohe Mail für einen Empfänger speichern → sysexits-Code: 0 ok, 67 unbekanntes Konto, 65 zu groß/kaputt, 75 später nochmal.
 * Unabhängig davon, wie die Mail ankam (heute nur lokale Dienste, später ggf. ein öffentlicher MX mit eigenem Filter davor).
 */
function inbox_deliver(string $raw, string $rcpt, ?int $now = null, ?callable $transport = null): int {
    $now = $now ?? time();
    try { $uids = inbox_resolve($rcpt, $now); } catch (Throwable $e) { error_log('inbox: ' . $e->getMessage()); return INBOX_EX_TEMPFAIL; }
    if (!$uids) return INBOX_EX_NOUSER;
    if (strlen($raw) > INBOX_MAX_BYTES) return INBOX_EX_DATAERR;
    $m = inbox_parse($raw);
    $html = inbox_html_sanitize($m['html']);
    $text = $m['text'] !== '' ? $m['text'] : ($m['html'] !== '' ? inbox_html_text($m['html']) : '');
    $text = mb_substr(str_replace("\r", '', $text), 0, 1000000);
    if ($m['attachments'] > 0) $text = rtrim($text) . "\n\n[" . $m['attachments'] . ' Anhang/Anhänge entfernt – das Postfach speichert keine Anhänge]';
    $to = mb_substr(strtolower(trim($rcpt, " \t\r\n<>")), 0, 250);
    $code = INBOX_EX_OK;
    foreach ($uids as $uid) {   // je Empfänger genau ein Postfach (Konto oder 📮 Team-Postfach)
        $team = $uid < 0;
        try {
            $db = site_db();
            [$T, $C, $V] = inbox_store($uid);
            if ($team && $V === '') continue;
            if ($m['message_id'] !== '') {   // dieselbe Mail nicht doppelt (z. B. nach einer Wiederholung durch Postfix)
                $st = $db->prepare("SELECT COUNT(*) FROM $T WHERE $C = ? AND message_id = ? AND received >= ?");
                $st->execute([$V, $m['message_id'], $now - 7 * 86400]);
                $dup = (int)$st->fetchColumn(); $st->closeCursor();
                if ($dup > 0) continue;
            }
            // Sperr-/Erlaubt-Liste + Regeln des Kontos (inbox_filter.php); Team-Postfächer haben keine eigenen Regeln
            $f = $team ? ['spam' => !empty($m['spam']) ? 1 : 0, 'folder_id' => null, 'read_at' => null, 'starred' => 0, 'trashed_at' => null, 'rules' => []] : inbox_filter_apply($uid, $m, $to, $text, $now);
            $db->prepare("INSERT INTO $T ($C, from_addr, from_name, subject, body_text, body_html_sanitized, received, size, message_id, attachments, spam, rcpt, kind, folder_id, read_at, starred, trashed_at, score) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$V, $m['from_addr'], $m['from_name'], $m['subject'], $text, $html, $now, strlen($raw), $m['message_id'], $m['attachments'], $f['spam'], $to, $m['bounce'] ? 'bounce' : '',
                    $f['folder_id'], $f['read_at'], $f['starred'], $f['trashed_at'], (int)round($m['score'] * 10)]);
            inbox_enforce_cap($uid);
        } catch (Throwable $e) { error_log('inbox: ' . $e->getMessage()); $code = INBOX_EX_TEMPFAIL; continue; }
        if ($team) continue;   // kein Push, keine Abwesenheitsnotiz aus Team-Postfächern
        if (!$f['spam'] && $f['trashed_at'] === null && $f['read_at'] === null) inbox_push($uid);
        if (!$f['spam'] && $f['trashed_at'] === null) { try { inbox_vacation_maybe($uid, $m, $now, $transport); } catch (Throwable $e) { error_log('inbox vacation: ' . $e->getMessage()); } }
    }
    return $code;
}
/** Meldungen des Konto-Schutzes sind bis zum Ablauf ihres Rückgängig-Links nicht löschbar (kontoschutz.php) */
function inbox_lock_sql(string $T): string { return $T === 'inbox_mail' ? ' AND locked_until <= ' . (function_exists('ks_now') ? ks_now() : time()) : ''; }
/** Obergrenzen eines Postfachs → [Anzahl, Bytes] (Team-Postfächer: TEAM_CAP_*) */
function inbox_caps(int $uid): array { return $uid < 0 ? [TEAM_CAP_COUNT, TEAM_CAP_BYTES] : [INBOX_CAP_COUNT, INBOX_CAP_BYTES]; }
/** höchstens INBOX_CAP_COUNT Mails bzw. INBOX_CAP_BYTES je Konto (Team-Postfach: TEAM_CAP_*) – die ältesten fallen weg */
function inbox_enforce_cap(int $uid): int {
    $db = site_db();
    [$T, $C, $V] = inbox_store($uid); [$capN, $capB] = inbox_caps($uid);
    $st = $db->prepare("SELECT id, size FROM $T WHERE $C = ? ORDER BY received DESC, id DESC"); $st->execute([$V]);
    $n = 0; $bytes = 0; $drop = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $n++; $bytes += (int)$r['size']; if ($n > $capN || $bytes > $capB) $drop[] = (int)$r['id']; }
    foreach (array_chunk($drop, 200) as $ch) $db->prepare("DELETE FROM $T WHERE $C = ? AND id IN (" . implode(',', array_fill(0, count($ch), '?')) . ')' . inbox_lock_sql($T))->execute(array_merge([$V], $ch));
    return count($drop);
}
/** Hinweis „neue Nachricht“ über GhostPush (inc/modules/ghostpush.php): feste Art, nie Absender oder Betreff; wirft nie */
function inbox_push(int $uid): void {
    try { require_once __DIR__ . '/ghostpush.php'; gpush_send($uid, 'post_neu'); } catch (Throwable $e) { /* Push ist optional */ }
}

// ------------------------------------------------------------------ Lesen (immer nur die eigenen Mails)
/** SQL-Bedingung für einen Ordner: inbox | spam | trash | f<ID> (eigener Ordner) */
function inbox_folder_sql(string $folder): array {
    if ($folder === 'spam') return ['spam = 1 AND trashed_at IS NULL', []];
    if ($folder === 'trash') return ['trashed_at IS NOT NULL', []];
    if (preg_match('/^f([1-9]\d{0,9})$/', $folder, $m)) return ['spam = 0 AND trashed_at IS NULL AND folder_id = ?', [(int)$m[1]]];
    return ['spam = 0 AND trashed_at IS NULL AND folder_id IS NULL', []];
}
/** Suchbereiche des Schnellfilters (postfach.php): Schlüssel → Spalten */
const INBOX_SEARCH_IN = ['from' => ['from_name', 'from_addr'], 'to' => ['rcpt'], 'subject' => ['subject'], 'body' => ['body_text']];
/**
 * Bedingung für Liste und Trefferzahl. $opt (alles optional):
 *   q        Suchtext (LIKE, % und _ werden maskiert, immer als Parameter)   in  Suchbereiche aus INBOX_SEARCH_IN (Standard: from + subject)
 *   unread   nur ungelesene    starred  nur markierte (Stern)    attach  nur mit (entferntem) Anhang
 * user_id (Team-Postfach: box) ist immer die erste Bedingung – fremde Mails kommen nie zurück.
 */
function inbox_list_where(int $uid, string $folder, array $opt = []): array {
    [$w, $p] = inbox_folder_sql($folder);
    [, $C, $V] = inbox_store($uid);
    $sql = $C . ' = ? AND deleted_at IS NULL AND ' . $w; $args = array_merge([$V], $p);
    if (!empty($opt['unread'])) $sql .= ' AND read_at IS NULL';
    if (!empty($opt['starred'])) $sql .= ' AND starred = 1';
    if (!empty($opt['attach'])) $sql .= ' AND attachments > 0';
    $q = trim(mb_substr((string)($opt['q'] ?? ''), 0, 100));
    if ($q !== '') {
        $in = array_values(array_intersect(array_keys(INBOX_SEARCH_IN), (array)($opt['in'] ?? [])));
        if (!$in) $in = ['from', 'subject'];
        $like = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $or = [];
        foreach ($in as $k) foreach (INBOX_SEARCH_IN[$k] as $col) { $or[] = $col . " LIKE ? ESCAPE '!'"; $args[] = $like; }
        $sql .= ' AND (' . implode(' OR ', $or) . ')';
    }
    return [$sql, $args];
}
/** $folder: inbox (ohne Spam/Papierkorb/eigene Ordner) | spam | trash | f<ID>; $opt siehe inbox_list_where. preview = erste 160 Zeichen des Texts */
function inbox_list(int $uid, int $limit = 50, int $offset = 0, string $folder = 'inbox', array $opt = []): array {
    [$w, $p] = inbox_list_where($uid, $folder, $opt);
    $st = site_db()->prepare('SELECT id, from_addr, from_name, subject, received, read_at, size, attachments, spam, kind, starred, folder_id, trashed_at, rcpt, SUBSTR(body_text, 1, 160) AS preview FROM ' . inbox_store($uid)[0] . ' WHERE ' . $w . ' ORDER BY received DESC, id DESC LIMIT ' . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset));
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Trefferzahl zu inbox_list (gleiche Bedingung, ohne Grenze) */
function inbox_list_count(int $uid, string $folder = 'inbox', array $opt = []): int {
    [$w, $p] = inbox_list_where($uid, $folder, $opt);
    $st = site_db()->prepare('SELECT COUNT(*) FROM ' . inbox_store($uid)[0] . ' WHERE ' . $w);
    $st->execute($p);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
function inbox_get(int $uid, int $id): ?array {
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("SELECT * FROM $T WHERE id = ? AND $C = ? AND deleted_at IS NULL");
    $st->execute([$id, $V]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** n/unread/last nur Posteingang (ohne Spam), bytes alles, spam = Zahl im Spam-Ordner */
function inbox_counts(int $uid): array {
    [$T, $C, $V] = inbox_store($uid);
    $in = 'spam = 0 AND trashed_at IS NULL AND folder_id IS NULL';
    $st = site_db()->prepare("SELECT SUM(CASE WHEN $in THEN 1 ELSE 0 END) AS n, SUM(CASE WHEN read_at IS NULL AND $in THEN 1 ELSE 0 END) AS unread, SUM(size) AS bytes, MAX(CASE WHEN $in THEN received ELSE 0 END) AS last, SUM(CASE WHEN spam = 1 AND trashed_at IS NULL THEN 1 ELSE 0 END) AS spam, SUM(CASE WHEN trashed_at IS NOT NULL THEN 1 ELSE 0 END) AS trash FROM $T WHERE $C = ? AND deleted_at IS NULL");
    $st->execute([$V]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: []; $st->closeCursor();
    return ['n' => (int)($r['n'] ?? 0), 'unread' => (int)($r['unread'] ?? 0), 'bytes' => (int)($r['bytes'] ?? 0), 'last' => (int)($r['last'] ?? 0), 'spam' => (int)($r['spam'] ?? 0), 'trash' => (int)($r['trash'] ?? 0)];
}
/** Spam ↔ Posteingang verschieben (nur eigene Mails) */
function inbox_mark_spam(int $uid, int $id, bool $spam): bool {
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("UPDATE $T SET spam = ? WHERE id = ? AND $C = ? AND deleted_at IS NULL");
    $st->execute([$spam ? 1 : 0, $id, $V]);
    return $st->rowCount() > 0;
}
/** Zahl ungelesener Mails – für Menü und Dashboard; nie ein Fehler nach außen */
function inbox_unread(int $uid): int {
    if ($uid <= 0) return 0;
    try { return inbox_counts($uid)['unread']; } catch (Throwable $e) { return 0; }
}
function inbox_mark(int $uid, int $id, bool $read = true, ?int $now = null): bool {
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("UPDATE $T SET read_at = ? WHERE id = ? AND $C = ? AND deleted_at IS NULL");
    $st->execute([$read ? ($now ?? time()) : null, $id, $V]);
    return $st->rowCount() > 0;
}
function inbox_mark_all(int $uid, ?int $now = null): int {
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("UPDATE $T SET read_at = ? WHERE $C = ? AND read_at IS NULL AND deleted_at IS NULL AND spam = 0 AND trashed_at IS NULL AND folder_id IS NULL");
    $st->execute([$now ?? time(), $V]);
    return $st->rowCount();
}
/** löschen = Inhalt sofort leeren, Zeile verschwindet mit der nächsten Aufräum-Runde ganz */
function inbox_delete(int $uid, int $id, ?int $now = null): bool {
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("UPDATE $T SET deleted_at = ?, body_text = '', body_html_sanitized = '', subject = '', from_name = '' WHERE id = ? AND $C = ? AND deleted_at IS NULL" . inbox_lock_sql($T));
    $st->execute([$now ?? time(), $id, $V]);
    return $st->rowCount() > 0;
}
function inbox_empty(int $uid): int {
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("DELETE FROM $T WHERE $C = ?" . inbox_lock_sql($T));
    $st->execute([$V]);
    return $st->rowCount();
}

/** Aufgabe „postfach“: älter als 90 Tage + gelöschte endgültig entfernen */
function inbox_cleanup(?int $now = null): string {
    $now = $now ?? time();
    if (function_exists('ks_purge')) { try { ks_purge(); } catch (Throwable $e) { error_log('kontoschutz (Aufräumen): ' . $e->getMessage()); } }
    $db = site_db();
    $a = $db->prepare('DELETE FROM inbox_mail WHERE received < ?'); $a->execute([$now - INBOX_RETENTION_DAYS * 86400]);
    $b = $db->prepare('DELETE FROM inbox_mail WHERE deleted_at IS NOT NULL AND deleted_at < ?'); $b->execute([$now - INBOX_PURGE_DELETED_SEC]);
    $db->prepare("UPDATE inbox_mail SET deleted_at = ?, body_text = '', body_html_sanitized = '', subject = '', from_name = '' WHERE trashed_at IS NOT NULL AND trashed_at < ? AND deleted_at IS NULL")->execute([$now, $now - INBOX_TRASH_DAYS * 86400]);   // Papierkorb: nach 30 Tagen leeren
    // 📮 Team-Postfächer: dieselben Fristen (90 Tage, gelöschte nach einem Tag, Papierkorb nach 30 Tagen)
    $ta = $db->prepare('DELETE FROM team_mail WHERE received < ?'); $ta->execute([$now - INBOX_RETENTION_DAYS * 86400]);
    $tb = $db->prepare('DELETE FROM team_mail WHERE deleted_at IS NOT NULL AND deleted_at < ?'); $tb->execute([$now - INBOX_PURGE_DELETED_SEC]);
    $db->prepare("UPDATE team_mail SET deleted_at = ?, body_text = '', body_html_sanitized = '', subject = '', from_name = '' WHERE trashed_at IS NOT NULL AND trashed_at < ? AND deleted_at IS NULL")->execute([$now, $now - INBOX_TRASH_DAYS * 86400]);
    $db->prepare('DELETE FROM inbox_vacation_log WHERE sent_at < ?')->execute([$now - 8 * 86400]);
    $c = $db->prepare('DELETE FROM inbox_alias WHERE expires <= ?'); $c->execute([$now]);
    $d = $db->prepare('DELETE FROM inbox_sent WHERE sent_at < ?'); $d->execute([$now - INBOX_RETENTION_DAYS * 86400]);
    return ($a->rowCount() + $ta->rowCount()) . ' alte, ' . ($b->rowCount() + $tb->rowCount()) . ' gelöschte Mail(s) entfernt' . ($c->rowCount() || $d->rowCount() ? ', ' . $c->rowCount() . ' abgelaufene Alias(se), ' . $d->rowCount() . ' alte gesendete' : '');
}

/** für „Mein Bereich → Benachrichtigungen“ (me_notes): ein Eintrag, wenn Ungelesenes da ist */
function inbox_note(int $uid): ?array {
    $c = inbox_counts($uid);
    if ($c['unread'] < 1) return null;
    $st = site_db()->prepare('SELECT from_name, from_addr, subject, received FROM inbox_mail WHERE user_id = ? AND read_at IS NULL AND deleted_at IS NULL AND spam = 0 AND trashed_at IS NULL AND folder_id IS NULL ORDER BY received DESC, id DESC LIMIT 1');
    $st->execute([$uid]); $r = $st->fetch(PDO::FETCH_ASSOC) ?: []; $st->closeCursor();
    return ['t' => (int)($r['received'] ?? $c['last']), 'icon' => '📬', 'title' => $c['unread'] === 1 ? '1 neue Nachricht im Postfach' : $c['unread'] . ' neue Nachrichten im Postfach',
        'sub' => mb_substr((($r['from_name'] ?? '') !== '' ? $r['from_name'] : ($r['from_addr'] ?? '')) . ': ' . ($r['subject'] ?? ''), 0, 90), 'href' => 'postfach.php'];
}

// ------------------------------------------------------------------ Schreiben & Antworten (Phase 2, nur mit „ghostnode mail an“)
/**
 * RootAdmin ohne Mail-Limits (Besitzerin 2026-12-20, Hauptregel RootAdmin): kein 10-Empfänger-/50-am-Tag-Limit, nur MAIL_MAX_RCPT_ROOT je Mail.
 * Nie während „Ansicht als Rolle“ (roles_is_superuser prüft preview). Absender-/Header-Regeln und Audit bleiben.
 */
function mail_unlimited(?array $u): bool {
    if (!$u || !function_exists('roles_is_superuser')) return false;
    try { return roles_is_superuser($u); } catch (Throwable $e) { return false; }
}
/** Darf dieses Konto gerade schreiben? '' = ja, sonst der Grund (deutsch, für die Anzeige) */
function mail_send_denied(array $u, ?int $now = null): string {
    $now = $now ?? time();
    if (!mail_enabled()) return 'Der Mailserver ist aus – Schreiben nach außen geht erst, wenn er auf dem Server eingeschaltet ist (ghostnode mail an).';
    if (!empty($u['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    $full = isset($u['id']) ? user_load((int)$u['id']) : null;
    if (!$full || (int)$full['active'] !== 1 || user_expired($full)) return 'Dieses Konto ist gesperrt oder abgelaufen.';
    if (!in_array('mail.send', (array)$full['permissions'], true)) return 'Zum Schreiben nach außen fehlt das Recht „mail.send“ – ein Admin kann es deiner Rolle geben.';
    $age = $now - (int)strtotime((string)$full['created_at']);
    if (empty($full['role_is_system']) && $age < MAIL_MIN_AGE_DAYS * 86400 && !mail_unlimited($full)) return 'Neue Konten können erst nach ' . MAIL_MIN_AGE_DAYS . ' Tagen schreiben (Schutz vor Spam).';
    return '';
}
/** Empfänger in den letzten 24 Stunden (auch gelöschte und fehlgeschlagene zählen) – Postfach der Webseite UND Mail-Programme (SMTP, mail_submit_log) zusammen */
function mail_sent_today(int $uid, ?int $now = null): int {
    $since = ($now ?? time()) - 86400; $n = 0;
    foreach (['SELECT SUM(rcpt_count) FROM inbox_sent WHERE user_id = ? AND sent_at > ?', 'SELECT SUM(rcpt_count) FROM mail_submit_log WHERE user_id = ? AND sent_at > ?'] as $q) {
        $st = site_db()->prepare($q); $st->execute([$uid, $since]);
        $n += (int)$st->fetchColumn(); $st->closeCursor();
    }
    return $n;
}
/** „a@b.de, c@d.org“ → geprüfte Liste. Nur reine Adressen (kein Name, keine Klammern, kein Zeilenumbruch), 1–10, ohne Doppelte. */
function mail_parse_rcpts(string $s, int $max = MAIL_MAX_RCPT): array {
    if (preg_match('/[\r\n\0]/', $s)) throw new InboxError('Ungültige Empfänger (Zeilenumbruch).');
    $out = [];
    foreach (preg_split('/[\s,;]+/', trim($s), -1, PREG_SPLIT_NO_EMPTY) as $a) {
        if (strlen($a) > 254 || preg_match('/[^\x21-\x7e]|[<>()"\[\]\\\\:]/', $a) || !filter_var($a, FILTER_VALIDATE_EMAIL)) throw new InboxError('Ungültige Empfänger-Adresse: ' . mb_substr($a, 0, 80));
        [$l, $d] = explode('@', $a, 2);
        if (strlen($l) > 64 || $l[0] === '-') throw new InboxError('Ungültige Empfänger-Adresse: ' . mb_substr($a, 0, 80));
        $a = $l . '@' . strtolower($d);
        $out[strtolower($a)] = $a;
    }
    if (!$out) throw new InboxError('Bitte mindestens einen Empfänger angeben.');
    if (count($out) > $max) throw new InboxError('Höchstens ' . $max . ' Empfänger je Nachricht.');
    return array_values($out);
}
/** Kopfzeilen-Text: Steuerzeichen (auch CR/LF – Header-Injection) werden Leerzeichen; Nicht-ASCII als RFC-2047-Wörter (B) */
function mail_hdr_text(string $s, int $max = 200): string {
    $s = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1f\x7f]+/', ' ', mb_scrub($s, 'UTF-8'))));
    $s = mb_substr($s, 0, $max);
    if (!preg_match('/[^\x20-\x7e]/', $s)) return $s;
    $words = []; $cur = '';
    foreach (mb_str_split($s) as $ch) { if (strlen($cur . $ch) > 45) { $words[] = $cur; $cur = ''; } $cur .= $ch; }
    if ($cur !== '') $words[] = $cur;
    return implode("\r\n ", array_map(fn($w) => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
}
/** „Anzeigename <adresse>“ – Name als quoted-string bzw. kodiertes Wort */
function mail_hdr_addr(string $name, string $addr): string {
    $n = mail_hdr_text($name, 80);
    if ($n === '') return $addr;
    if (strpos($n, '=?') === 0) return $n . ' <' . $addr . '>';
    return '"' . addcslashes($n, '"\\') . '" <' . $addr . '>';
}
/** eine Mail zusammensetzen (text/plain, UTF-8, quoted-printable) → [Message-ID, Rohtext mit LF] */
function mail_build(string $from, string $fromName, array $to, string $subject, string $body, string $inReplyTo = '', ?int $now = null, bool $autoReply = false): array {
    $now = $now ?? time();
    $dom = substr(strrchr($from, '@'), 1);
    $mid = bin2hex(random_bytes(12)) . '.' . $now . '@' . $dom;
    $h = ['Date: ' . date('r', $now), 'From: ' . mail_hdr_addr($fromName, $from), 'To: ' . implode(",\r\n ", $to), 'Subject: ' . mail_hdr_text($subject),
        'Message-ID: <' . $mid . '>', 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=utf-8; format=fixed', 'Content-Transfer-Encoding: quoted-printable'];
    if ($inReplyTo !== '' && preg_match('/^[\x21-\x3b\x3d\x3f-\x7e]{3,250}$/', $inReplyTo)) { $h[] = 'In-Reply-To: <' . $inReplyTo . '>'; $h[] = 'References: <' . $inReplyTo . '>'; }
    if ($autoReply) { $h[] = 'Auto-Submitted: auto-replied'; $h[] = 'X-Auto-Response-Suppress: All'; }   // RFC 3834
    $body = str_replace(["\r\n", "\r"], "\n", mb_scrub($body, 'UTF-8'));
    $body = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $body);
    $raw = implode("\r\n", $h) . "\r\n\r\n" . quoted_printable_encode(str_replace("\n", "\r\n", $body)) . "\r\n";
    return [$mid, str_replace("\r\n", "\n", $raw)];
}
/**
 * Übertragung für ausgehende Mails: nach dem Umstieg auf Mailcow (ghostnode mailcow umschalten) über dessen Submission + Kopie nach „Sent“
 * (inc/modules/mailcow.php), sonst wie bisher das lokale Postfix. Erkannt allein an /etc/ghostnode/mailcow.env.
 */
function mail_default_transport(): callable {
    if (is_file(__DIR__ . '/mailcow.php')) { require_once __DIR__ . '/mailcow.php'; if (mcow_active()) return 'mail_transport_mailcow'; }
    return 'mail_transport_sendmail';
}
/** Übergabe an das lokale Postfix (sendmail-Programm, Argumente als Liste – keine Shell) → [ok, Meldung] */
function mail_transport_sendmail(string $from, array $rcpts, string $raw): array {
    if (!is_executable(MAIL_SENDMAIL)) return [false, 'sendmail fehlt'];
    $p = @proc_open(array_merge([MAIL_SENDMAIL, '-i', '-f', $from, '--'], $rcpts), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) return [false, 'sendmail startet nicht'];
    fwrite($pipes[0], $raw); fclose($pipes[0]);
    $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    $rc = proc_close($p);
    return [$rc === 0, mb_substr(trim((string)$o), 0, 200)];
}
/**
 * Schreiben/Antworten: Absender ist die eigene Hauptadresse oder die eigene zweite Adresse (nie frei wählbar), ≤ 10 Empfänger, ≤ 50 Empfänger in 24 h,
 * Recht mail.send, Konto aktiv. Zustellfehler kommen als Unzustellbar-Meldung von Postfix ins eigene Postfach (Absender = eigene Adresse).
 * $transport(from, rcpts, raw) → [ok, info] (Tests: Attrappe). Liefert die ID in inbox_sent.
 */
function mail_send(array $u, string $to, string $subject, string $body, int $replyId = 0, ?callable $transport = null, ?int $now = null, string $box = '', string $absender = ''): int {
    $now = $now ?? time();
    $team = $box !== '';   // 📮 aus einem Team-Postfach (Absender <box>@<domain>, Recht admin.mail.write statt mail.send)
    if (($why = $team ? team_send_denied($u, $box) : mail_send_denied($u, $now)) !== '') throw new InboxError($why);
    $full = user_load((int)$u['id']);
    // RootAdmin: $u (current_user) trägt „preview“ – $full nicht; also beides zusammen prüfen
    $unl = mail_unlimited(array_merge($full, ['preview' => $u['preview'] ?? null]));
    $rcpts = mail_parse_rcpts($to, $unl ? MAIL_MAX_RCPT_ROOT : MAIL_MAX_RCPT);
    $left = MAIL_DAILY_CAP - mail_sent_today((int)$full['id'], $now);
    if (!$unl && count($rcpts) > $left) throw new InboxError('Tagesgrenze erreicht: höchstens ' . MAIL_DAILY_CAP . ' Empfänger in 24 Stunden (noch ' . max(0, $left) . ').');
    $subject = trim($subject);
    if (mb_strlen($body) > MAIL_MAX_BODY) throw new InboxError('Die Nachricht ist zu lang (höchstens ' . MAIL_MAX_BODY . ' Zeichen).');
    if ($subject === '' && trim($body) === '') throw new InboxError('Betreff oder Text fehlt.');
    $irt = '';
    $owner = $team ? team_box_id($box) : (int)$full['id'];   // Postfach, aus dem geantwortet wird
    if ($replyId > 0) { $orig = inbox_get($owner, $replyId); if (!$orig) throw new InboxError('Die Nachricht, auf die du antwortest, gibt es nicht (mehr).'); $irt = (string)$orig['message_id']; }
    $from = $team ? team_box_address($box) : inbox_user_address($full, $now);
    if ($from === '' || inbox_resolve($from, $now) !== [$owner]) throw new InboxError($team ? 'Die Adresse dieses Team-Postfachs ist gerade nicht verfügbar.' : 'Deine Absender-Adresse ist gerade nicht verfügbar.');   // nie eine fremde Adresse
    if ($absender !== '' && !$team && strtolower($absender) !== $from) {   // zweite eigene Adresse (Zusatz-Domain) – nur die eigene, vom Abgleich bestätigte
        require_once __DIR__ . '/mailcow.php';
        $absender = strtolower($absender);
        if (!mcow_active() || empty(mcow_zweit_for($full, $now)[$absender])) throw new InboxError('Diese Absender-Adresse gehört nicht zu deinem Konto oder ist noch nicht eingerichtet.');
        $from = $absender;
    }
    [$mid, $raw] = mail_build($from, $team ? team_display_name() : user_label($full), $rcpts, $subject, $body, $irt, $now);
    $db = site_db();
    $db->prepare('INSERT INTO inbox_sent (user_id, from_addr, to_addrs, subject, body_text, sent_at, message_id, rcpt_count, status, reply_to, team_box) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([(int)$full['id'], $from, implode(', ', $rcpts), mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $subject)), 0, 200), $body, $now, $mid, count($rcpts), 'pending', $replyId ?: null, $team ? $box : '']);
    $id = (int)$db->lastInsertId();
    try { [$ok, $info] = ($transport ?? mail_default_transport())($from, $rcpts, $raw); } catch (Throwable $e) { $ok = false; $info = $e->getMessage(); }
    $db->prepare('UPDATE inbox_sent SET status = ? WHERE id = ?')->execute([$ok ? 'sent' : 'failed', $id]);
    $doms = implode(', ', array_unique(array_map(fn($a) => substr(strrchr($a, '@'), 1), $rcpts)));
    if ($team) audit($ok ? 'Team-Postfach: Mail gesendet' : 'Team-Postfach: Senden fehlgeschlagen', 'als ' . $from . ' · ' . count($rcpts) . ' Empfänger (' . $doms . ')' . ($replyId ? ' · Antwort' : '') . ($ok ? '' : ' · ' . $info), $ok ? 'info' : 'warn', $full);
    else audit($ok ? 'Postfach: Mail gesendet' : 'Postfach: Senden fehlgeschlagen', count($rcpts) . ' Empfänger (' . $doms . ')' . ($ok ? '' : ' · ' . $info), $ok ? 'info' : 'warn', $full);
    if (!$ok) throw new InboxError('Der Mailserver hat die Nachricht nicht angenommen – bitte später noch einmal.');
    return $id;
}
/** Bedingung für „Gesendet“: eigenes Postfach = vom Konto, nicht aus einem Team-Postfach; Team-Postfach (< 0) = alle aus diesem Team-Postfach */
function mail_sent_scope(int $uid): array {
    if ($uid < 0) { $b = team_box_name($uid); return $b !== '' ? ['team_box = ?', [$b]] : ['1 = 0', []]; }   // unbekannte Nummer: nie etwas
    return ["user_id = ? AND team_box = ''", [$uid]];
}
function mail_sent_list(int $uid, int $limit = 50): array {
    [$w, $a] = mail_sent_scope($uid);
    $st = site_db()->prepare('SELECT id, user_id, to_addrs, subject, sent_at, rcpt_count, status FROM inbox_sent WHERE ' . $w . ' AND deleted_at IS NULL ORDER BY sent_at DESC, id DESC LIMIT ' . max(1, min(200, $limit)));
    $st->execute($a);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function mail_sent_get(int $uid, int $id): ?array {
    [$w, $a] = mail_sent_scope($uid);
    $st = site_db()->prepare('SELECT * FROM inbox_sent WHERE id = ? AND ' . $w . ' AND deleted_at IS NULL');
    $st->execute(array_merge([$id], $a));
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** gesendete löschen = Inhalt leeren, Zeile bleibt für die Tagesgrenze */
function mail_sent_delete(int $uid, int $id, ?int $now = null): bool {
    [$w, $a] = mail_sent_scope($uid);
    $st = site_db()->prepare("UPDATE inbox_sent SET deleted_at = ?, body_text = '', subject = '', to_addrs = '' WHERE id = ? AND " . $w . ' AND deleted_at IS NULL');
    $st->execute(array_merge([$now ?? time(), $id], $a));
    return $st->rowCount() > 0;
}
/** Zahlen für die Admin-Karte (letzte 24 h, nur Summen – keine Inhalte, keine Adressen) */
function mail_stats(?int $now = null): array {
    $now = $now ?? time(); $db = site_db();
    $q = function (string $sql) use ($db, $now) { $st = $db->prepare($sql); $st->execute([$now - 86400]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n; };
    $t = function (string $sql) use ($q) { try { return $q($sql); } catch (Throwable $e) { return 0; } };   // 📮 Team-Postfächer zählen mit (vor Migration 28: 0)
    return ['in' => $q('SELECT COUNT(*) FROM inbox_mail WHERE received > ? AND spam = 0') + $t('SELECT COUNT(*) FROM team_mail WHERE received > ? AND spam = 0'),
        'spam' => $q('SELECT COUNT(*) FROM inbox_mail WHERE received > ? AND spam = 1') + $t('SELECT COUNT(*) FROM team_mail WHERE received > ? AND spam = 1'),
        'sent' => $q("SELECT COALESCE(SUM(rcpt_count), 0) FROM inbox_sent WHERE sent_at > ? AND status = 'sent'"),
        'bounce' => $q("SELECT COUNT(*) FROM inbox_mail WHERE received > ? AND kind = 'bounce'") + $t("SELECT COUNT(*) FROM team_mail WHERE received > ? AND kind = 'bounce'")];
}

require_once __DIR__ . '/inbox_filter.php';   // 9.7: Ordner, Regeln, Absender-Listen, Abwesenheitsnotiz
