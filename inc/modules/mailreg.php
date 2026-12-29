<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * ✉️ GhostMail-Postfach beantragen (Besitzerin 2026-12-20) – eigene Umsetzung für GhostNode.
 *
 * Mitglieder wählen Adresse (lokaler Teil) + Domain aus den eingerichteten Mail-Domains (Einstellung mailreg_domains; Hauptdomain
 * ist die Vorgabe, eine zweite Domain wie spukpost.de wird nur eingetragen – nichts ist fest verdrahtet) und bekommen ein ZUSÄTZLICHES
 * Postfach in Mailcow. Das automatische Postfach je Konto (inc/modules/mailcow.php, Tabelle mailcow_box) bleibt unberührt, ebenso der
 * Abgleich mcow_sync(): Er fasst nur Postfächer aus mailcow_box und Aliasse mit seinem Kennzeichen an – diese hier nie.
 *
 * Weg zu Mailcow (nichts Neues): dieselbe lokale API wie mcow_sync() – http://127.0.0.1, Schlüssel aus /etc/ghostnode/mailcow.env
 * (0640 root:Web-Benutzer, vom Root-Script geschrieben; mcow_api()). Der Schlüssel erscheint nie in einer Ausgabe, einem Protokoll, einer
 * Fehlermeldung oder im Browser. Darum KEINE neue Root-Agent-Aktion: der Agent hätte dieselbe Mailcow-API – nur mit mehr Rechten.
 *
 * Zustände (Spalte status), slot = Adresse NUR solange sie belegt ist (UNIQUE → eine Adresse nie doppelt, portabel SQLite/MySQL):
 *   offen      Antrag wartet auf die Verwaltung (Modus „approval“)          aktiv    Postfach in Mailcow angelegt und eingeschaltet
 *   fehler     genehmigt/automatisch, aber Mailcow-Aufruf schlug fehl (Wiederholung: Aufgabe bis 5×, dann Verwaltung → „Erneut versuchen“)
 *   ruhend     Konto gesperrt/gebannt/abgelaufen/gelöscht → Postfach in Mailcow AUS (nie gelöscht); kommt von selbst zurück, wenn das Konto wieder gilt
 *   gesperrt   von der Verwaltung gesperrt (bleibt, bis die Verwaltung entsperrt)
 *   abgelehnt | storniert   Adresse wieder frei (slot NULL)
 *
 * Passwort (Entscheidung): Mailcow bekommt beim Anlegen ein zufälliges, niemandem bekanntes Passwort (mcow_random_pw, nie gespeichert,
 * nie protokolliert) und das Postfach bleibt bis zum Setzen der Grenzen AUS. Das eigene Passwort legt die Person danach selbst fest
 * (Mein Bereich → GhostMail): Formular, nur mit eigener Anmeldung (+ 2FA-Beweis dieser Anmeldung, wenn verlangt), das Passwort geht
 * einmalig an Mailcow (edit/mailbox) und wird nirgends gespeichert/protokolliert. Kein Klartext-Passwort in der Datenbank, in Mails, im Audit-Log.
 * Warum nicht GhostID-Anmeldung (OIDC)? Die liefert je Konto GENAU EINE Adresse (mcow_userinfo_extra: das automatische Postfach) – ein
 * zweites Postfach ließe sich damit nicht anmelden. Darum authsource „mailcow“ + App-Passwörter in der Mailcow-Oberfläche.
 *
 * Missbrauchsschutz: Konto aktiv/nicht abgelaufen/nicht gebannt; 2FA im Konto (Vorgabe: verlangt); Mindestalter des Kontos (Vorgabe 0 Tage);
 * höchstens N Postfächer je Konto (Vorgabe 1); höchstens 5 Anträge je 24 h und je Minute begrenzt (Aufrufer: nw_rate_over); Vorgabe-Modus
 * „approval“ (Verwaltung entscheidet); Sende-Grenze je Postfach in Mailcow (rl-mbox, Vorgabe 50/h); Namens-Regeln (reservierte Namen,
 * Team-Postfächer, fremde Benutzernamen/Anzeigenamen, Ähnlichkeiten wie adm1n); Domain muss in Mailcow existieren.
 * Entscheiden darf die Besitzerin oder das Recht mail.admin; Einstellungen nur Besitzerin oder system.manage. Niemand genehmigt den
 * eigenen Antrag (außer der Besitzerin). Alles im Audit-Log.
 */
require_once __DIR__ . '/mailcow.php';
require_once __DIR__ . '/../core/roles.php';

const MRG_SCHEMA = '2';
const MRG_HOLD = ['offen', 'aktiv', 'fehler', 'ruhend', 'gesperrt'];   // belegen die Adresse (slot gesetzt)
const MRG_LOCAL_MIN = 3;
const MRG_LOCAL_MAX = 32;
const MRG_DAILY_MAX = 5;                  // Anträge je Konto in 24 h
const MRG_NOTE_MAX = 300;
const MRG_PW_MIN = 12;
const MRG_PW_MAX = 128;
const MRG_RETRY_MAX = 5;
const MRG_RULES = [
    'Das Postfach gehört zu meinem GhostNode-Konto. Ich nutze es nicht für Spam, Massenmails, Betrug oder rechtswidrige Inhalte.',
    'Ich gebe mich nicht als Team, Verwaltung oder andere Person aus. Die Sende-Grenze des Postfachs ist Absicht – Umgehen ist ein Regelverstoß.',
    'Bei Missbrauch oder Sperre meines Kontos wird das Postfach ausgeschaltet (nie ohne Hinweis gelöscht). Es gibt keinen Anspruch auf Genehmigung.',
    'Wichtige Mails sichere ich selbst – das Postfach ersetzt keine Sicherung.',
];
const MRG_SYS = ['id' => null, 'username' => 'ghostmail-antrag'];
/** Namen, die nie vergeben werden (zusätzlich: MAIL_RESERVED, TEAM_BOXES, Admin-/no-reply-Adressen, USERNAME_RESERVED) – verglichen ohne . _ - und mit Ähnlichkeits-Schreibweisen */
const MRG_RESERVED = ['admin', 'administrator', 'root', 'info', 'contact', 'kontakt', 'support', 'noreply', 'donotreply', 'team', 'staff', 'mod', 'moderator', 'moderation',
    'owner', 'besitzerin', 'inhaber', 'ghostnode', 'ghostnodelabs', 'ghost', 'ghostmail', 'ghostbot', 'ghostsocials', 'ghostchat', 'ghostcloud', 'postmaster', 'hostmaster',
    'webmaster', 'abuse', 'security', 'sicherheit', 'datenschutz', 'privacy', 'dpo', 'legal', 'impressum', 'billing', 'rechnung', 'sales', 'press', 'presse', 'news', 'newsletter',
    'hello', 'hallo', 'help', 'hilfe', 'mailerdaemon', 'daemon', 'nobody', 'www', 'ftp', 'smtp', 'imap', 'pop', 'pop3', 'api', 'dns', 'status', 'system', 'server', 'service',
    'spam', 'dmarc', 'dkim', 'bounce', 'bounces', 'unsubscribe', 'verwaltung', 'vorstand', 'panel', 'social', 'mail', 'autoconfig', 'autodiscover', 'test', 'testing'];
/** Wörter, die in JEDEM Namensteil (getrennt an . _ -) oder als Anfang des zusammengezogenen Namens verboten sind (Verwechslung mit dem Team) */
/** Teamwörter, die bei Namen ab 4 Zeichen auch MITTEN im Namen verboten sind (Teilstring nach der Normalisierung) */
const MRG_SUBSTR = ['admin', 'support', 'abuse', 'postmaster', 'ghostnode', 'security', 'noreply'];
const MRG_STRONG = ['admin', 'administrator', 'postmaster', 'hostmaster', 'webmaster', 'abuse', 'security', 'root', 'moderator', 'staff', 'support', 'noreply', 'donotreply', 'ghostnode', 'owner', 'besitzerin'];

class MrgError extends InvalidArgumentException {}

function mrg_db(): PDO { mrg_schema(); return site_db(); }

/** Tabelle (additiv, idempotent; SQLite und MySQL über die Db-Übersetzung) – wie gsantrag.php beim ersten Gebrauch */
function mrg_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('mailreg_schema', '0') === MRG_SCHEMA && in_array('mailreg_requests', db_tables($db), true)) return;
    $existed = in_array('mailreg_requests', db_tables($db), true);
    $db->exec("CREATE TABLE IF NOT EXISTS mailreg_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, lpart TEXT NOT NULL, dom TEXT NOT NULL,
        address TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'offen', slot TEXT, quota_mb INTEGER NOT NULL DEFAULT 1024, mc_state INTEGER NOT NULL DEFAULT 0,
        tries INTEGER NOT NULL DEFAULT 0, last_err TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', decided_by INTEGER NOT NULL DEFAULT 0,
        decided_at INTEGER NOT NULL DEFAULT 0, pw_set INTEGER NOT NULL DEFAULT 0, rules_ok INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0,
        updated INTEGER NOT NULL DEFAULT 0, rl_applied INTEGER NOT NULL DEFAULT 0, rl_at INTEGER NOT NULL DEFAULT 0)");
    if ($existed) foreach (['rl_applied', 'rl_at'] as $c) if (!in_array($c, db_columns($db, 'mailreg_requests'), true)) {   // Schema 2: gesetzte Sende-Grenze je Postfach (additiv)
        try { $db->exec('ALTER TABLE mailreg_requests ADD COLUMN ' . $c . ' INTEGER NOT NULL DEFAULT 0'); }
        catch (PDOException $e) { if (!in_array($c, db_columns($db, 'mailreg_requests'), true)) throw $e; }   // gleichzeitiger Lauf hat die Spalte schon ergänzt
    }
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_mailreg_slot ON mailreg_requests (slot)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mailreg_user ON mailreg_requests (user_id, status)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mailreg_status ON mailreg_requests (status)');
    set_setting('mailreg_schema', MRG_SCHEMA);
}

// ------------------------------------------------------------------ Einstellungen
function mrg_mode(): string { return setting('mailreg_mode', 'approval') === 'auto' ? 'auto' : 'approval'; }
function mrg_per_account(): int { return max(1, min(5, (int)setting('mailreg_per_account', '1'))); }
function mrg_quota_mb(): int { return max(100, min(10240, (int)setting('mailreg_quota_mb', '1024'))); }
function mrg_rl_per_hour(): int { $v = (int)setting('mailreg_rl_per_hour', '50'); return $v < 1 ? 50 : min(1000, $v); }   // „keine Grenze“ gibt es nicht; alte Werte ≤ 0 gelten als 50
const MRG_RL_REFRESH = 86400;   // Sende-Grenze je aktivem Postfach höchstens einmal am Tag neu setzen (heilt einen verlorenen Mailcow-Stand)
function mrg_require_2fa(): bool { return setting('mailreg_require_2fa', '1') !== '0'; }
function mrg_min_age_days(): int { return max(0, min(3650, (int)setting('mailreg_min_age_days', '0'))); }
function mrg_domain_ok(string $d): bool { return (bool)preg_match('/^(?=.{4,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d); }
/** Domains, aus denen gewählt werden darf (Einstellung mailreg_domains, kommagetrennt; leer → die Hauptdomain des Mailservers). Nie post.<domain> (intern). */
function mrg_domains(): array {
    $raw = trim(setting('mailreg_domains', ''));
    $list = $raw === '' ? array_filter([mail_domain()]) : array_map(fn($x) => strtolower(trim($x)), explode(',', $raw));
    $out = [];
    foreach ($list as $d) if (mrg_domain_ok($d) && $d !== inbox_domain() && !in_array($d, $out, true)) $out[] = $d;
    return array_slice($out, 0, 10);
}
/** Funktion verfügbar? (Mailcow eingerichtet, mindestens eine Domain, nicht ausgeschaltet) */
function mrg_enabled(): bool { return setting('mailreg_enabled', '1') !== '0' && mcow_installed() && mrg_domains() !== []; }

function mrg_can_decide(?array $actor): bool {
    if (!$actor || empty($actor['id']) || !empty($actor['preview'])) return false;
    return roles_is_owner($actor) || in_array('mail.admin', (array)($actor['permissions'] ?? []), true);
}
function mrg_can_configure(?array $actor): bool {
    if (!$actor || empty($actor['id']) || !empty($actor['preview'])) return false;
    $p = (array)($actor['permissions'] ?? []);
    return roles_is_owner($actor) || (in_array('system.manage', $p, true) && in_array('mail.admin', $p, true));   // Einstellungen: mail.admin UND system.manage (oder Besitzerin)
}
function mrg_need(bool $ok, ?array $actor, string $what): void {
    if ($ok) return;
    audit('GhostMail-Antrag: Aktion verweigert', $what, 'security', $actor);
    throw new MrgError('Dafür fehlt dir das Recht (Besitzerin oder „mail.admin“; Einstellungen: Besitzerin oder „system.manage“).');
}

// ------------------------------------------------------------------ Namen
function mrg_norm(string $s): string { return preg_replace('/[._-]+/', '', strtolower($s)) ?? ''; }
/** Schreibweisen mit Ziffern statt Buchstaben (adm1n, r00t, n0reply) → mögliche Klartext-Formen */
function mrg_variants(string $n): array {
    $a = strtr($n, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '8' => 'b']);
    $b = strtr($n, ['0' => 'o', '1' => 'l', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '8' => 'b']);
    $v = [$n, $a, $b];
    foreach ([$n, $a, $b] as $x) $v[] = str_replace('rn', 'm', $x);   // „adrnin“ liest sich wie „admin“
    return array_values(array_unique($v));
}
/** alle reservierten Namen, zusammengezogen (ohne . _ -) */
function mrg_reserved_set(): array {
    $all = array_merge(MRG_RESERVED, MAIL_RESERVED, array_keys(TEAM_BOXES), [MCOW_ADMIN_BOX, MCOW_NOREPLY], MCOW_ADMIN_ALIASES, MCOW_NOREPLY_ALIASES, USERNAME_RESERVED);
    return array_values(array_unique(array_map('mrg_norm', $all)));
}
/** Normalisierter lokaler Teil oder Exception (deutsche Meldung). $uid = anfragendes Konto (eigener Name zählt nicht als fremd). */
function mrg_check_local(string $raw, int $uid, string $dom = ''): string {
    $l = strtolower(trim($raw));
    if ($l === '' || strlen($l) < MRG_LOCAL_MIN || strlen($l) > MRG_LOCAL_MAX) throw new MrgError('Der Name muss ' . MRG_LOCAL_MIN . ' bis ' . MRG_LOCAL_MAX . ' Zeichen lang sein.');
    if (!preg_match('/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/', $l)) throw new MrgError('Erlaubt sind nur a–z, 0–9 sowie einzelne Punkte, Unterstriche und Bindestriche zwischen Buchstaben/Ziffern (keine Umlaute, keine Leerzeichen).');
    if (preg_match('/^u[1-9][0-9]{0,9}$/', $l)) throw new MrgError('Dieser Name ist für interne Adressen reserviert.');
    $n = mrg_norm($l);
    $res = mrg_reserved_set();
    $parts = preg_split('/[._-]/', $l) ?: [];
    $strong = array_map('mrg_norm', MRG_STRONG);
    foreach (mrg_variants($n) as $v) {
        if (in_array($v, $res, true)) throw new MrgError('Dieser Name ist reserviert.');
        foreach ($strong as $s) if (strncmp($v, $s, strlen($s)) === 0) throw new MrgError('Dieser Name klingt nach Team oder Verwaltung und ist nicht erlaubt.');
        if (strlen($n) >= 4) foreach (MRG_SUBSTR as $s) if (str_contains($v, $s)) throw new MrgError('Der Name darf kein Team-/Verwaltungswort enthalten (z. B. …admin…, …support…).');
    }
    foreach ($parts as $i => $p) foreach (mrg_variants($p) as $v) {
        if ($i === 0 && in_array($v, $res, true)) throw new MrgError('Der Name darf nicht mit einem reservierten Wort beginnen (z. B. support-… oder info.…).');
        if (in_array($v, $strong, true)) throw new MrgError('Der Name darf kein Team-/Verwaltungswort enthalten (z. B. …-admin).');
    }
    $db = site_db();
    $st = $db->prepare("SELECT id FROM users WHERE id <> ? AND (LOWER(username) = ? OR LOWER(REPLACE(REPLACE(REPLACE(username, '.', ''), '_', ''), '-', '')) = ?
        OR LOWER(REPLACE(REPLACE(REPLACE(REPLACE(display_name, ' ', ''), '.', ''), '_', ''), '-', '')) = ?) LIMIT 1");
    $st->execute([$uid, $l, $n, $n]);
    $hit = $st->fetchColumn(); $st->closeCursor();
    require_once __DIR__ . '/namenssperre.php';
    if ($hit !== false || ns_name_gesperrt($l)) throw new MrgError('Dieser Name gehört zu einem anderen Konto (Benutzer- oder Anzeigename).');
    if (($au = inbox_alias_uid($l)) > 0 && $au !== $uid) throw new MrgError('Dieser Name ist gerade als alter Name eines anderen Kontos belegt.');
    return $l;
}

// ------------------------------------------------------------------ Berechtigung des Kontos
function mrg_has_2fa(array $u): bool {
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0) return false;
    $st = site_db()->prepare('SELECT totp_secret FROM users WHERE id = ?'); $st->execute([$uid]); $t = $st->fetchColumn(); $st->closeCursor();
    if ($t !== false && (string)$t !== '') return true;
    return function_exists('webauthn_count') && webauthn_count($uid) > 0;
}
/** Bann-Stand: true/false, null = nicht lesbar */
function mrg_banned(int $uid): ?bool {
    try { require_once __DIR__ . '/bans.php'; return ban_user_banned($uid); } catch (Throwable $e) { return null; }
}
/** Konto gilt nicht (aktiv, nicht abgelaufen, nicht gebannt) → Grund, sonst '' (null-Stand der Bann-Liste: $failClosed) */
function mrg_account_block(?array $u, bool $failClosed = true): string {
    if (!$u || empty($u['id'])) return 'Bitte anmelden.';
    if (isset($u['active']) && !(int)$u['active']) return 'Dein Konto ist nicht aktiv.';
    if (function_exists('user_expired') && user_expired($u)) return 'Dein Konto ist abgelaufen.';
    $b = mrg_banned((int)$u['id']);
    if ($b === true || ($b === null && $failClosed)) return 'Dein Konto ist gesperrt.';
    return '';
}
/** darf dieses Konto ein Postfach beantragen? → '' oder Grund */
function mrg_block(?array $u, ?int $now = null): string {
    $now = $now ?? time();
    if ($w = mrg_account_block($u)) return $w;
    if (mrg_require_2fa() && !mrg_has_2fa($u)) return 'Für ein GhostMail-Postfach brauchst du Zwei-Faktor-Anmeldung (Mein Konto → Anmeldung).';
    $days = mrg_min_age_days();
    if ($days > 0) {
        $c = (string)($u['created_at'] ?? '');
        if ($c === '') { $st = site_db()->prepare('SELECT created_at FROM users WHERE id = ?'); $st->execute([(int)$u['id']]); $c = (string)$st->fetchColumn(); $st->closeCursor(); }
        $t = $c !== '' ? (int)strtotime($c) : 0;
        if ($t <= 0 || $now < $t + $days * 86400) return 'Dein Konto muss mindestens ' . $days . ' Tage alt sein' . ($t > 0 ? ' (ab ' . date('d.m.Y', $t + $days * 86400) . ').' : '.');
    }
    return '';
}

// ------------------------------------------------------------------ Zeilen
function mrg_get(int $id): ?array {
    $st = mrg_db()->prepare('SELECT * FROM mailreg_requests WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** Zeilen eines Kontos (neueste zuerst) */
function mrg_user_rows(int $uid): array {
    $st = mrg_db()->prepare('SELECT * FROM mailreg_requests WHERE user_id = ? ORDER BY id DESC'); $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function mrg_count_hold(int $uid): int {
    $st = mrg_db()->prepare("SELECT COUNT(*) FROM mailreg_requests WHERE user_id = ? AND status IN ('offen','aktiv','fehler','ruhend','gesperrt')"); $st->execute([$uid]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
/** Zeilen für die Verwaltung: Status(se) → Zeilen mit Benutzername */
function mrg_list(array $status, int $limit = 200): array {
    $in = implode(',', array_fill(0, count($status), '?'));
    $st = mrg_db()->prepare('SELECT r.*, u.username, u.active FROM mailreg_requests r LEFT JOIN users u ON u.id = r.user_id WHERE r.status IN (' . $in . ') ORDER BY r.id DESC LIMIT ' . (int)$limit);
    $st->execute(array_values($status));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function mrg_counts(): array {
    $o = ['offen' => 0, 'aktiv' => 0, 'fehler' => 0, 'ruhend' => 0, 'gesperrt' => 0, 'abgelehnt' => 0, 'storniert' => 0];
    foreach (mrg_db()->query('SELECT status, COUNT(*) AS n FROM mailreg_requests GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(string)$r['status']] = (int)$r['n'];
    return $o;
}
function mrg_open_count(): int { $c = mrg_counts(); return $c['offen'] + $c['fehler']; }
function mrg_clean(string $s): string { return trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', str_replace("\r\n", "\n", $s))); }
function mrg_label(array $r): string { $u = user_load((int)$r['user_id']); return ($u ? '@' . $u['username'] : '#' . (int)$r['user_id']) . ' (Postfach #' . (int)$r['id'] . ', ' . $r['address'] . ')'; }

/** Nachricht ins interne Postfach der Person (wie gsantrag.php) – nie mit Passwort */
function mrg_notify(int $uid, string $subject, string $text, ?int $now = null): bool {
    if ($uid <= 0) return false;
    try {
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $raw = 'From: ' . $enc('GhostMail') . ' <noreply@' . inbox_domain() . ">\r\n"
            . 'To: <' . inbox_address($uid) . ">\r\nSubject: " . $enc($subject) . "\r\nMessage-ID: <mrg-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\n"
            . 'Date: ' . date('r', $now ?? time()) . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text));
        return inbox_deliver($raw, inbox_address($uid), $now ?? time()) === INBOX_EX_OK;
    } catch (Throwable $e) { return false; }
}

// ------------------------------------------------------------------ Antrag stellen
/** Adresse frei? (keine offene/aktive Zeile – das erzwingt zusätzlich slot UNIQUE –, kein Postfach/Alias der Webseite) */
function mrg_address_taken(string $addr): bool {
    require_once __DIR__ . '/namenssperre.php';
    if (ns_adresse_gesperrt($addr)) return true;   // Adresse eines gelöschten Kontos (Sperrfrist)
    $st = site_db()->prepare('SELECT 1 FROM mailcow_box WHERE LOWER(address) = ?'); $st->execute([$addr]);
    $a = $st->fetchColumn() !== false; $st->closeCursor();
    if ($a) return true;
    try {   // ein früherer Antrag hat das Postfach in Mailcow schon angelegt (z. B. danach zurückgezogen) → bleibt vergeben
        $st = site_db()->prepare('SELECT 1 FROM mailreg_requests WHERE address = ? AND mc_state > 0'); $st->execute([$addr]);
        $a = $st->fetchColumn() !== false; $st->closeCursor();
        if ($a) return true;
    } catch (PDOException $e) { /* Tabelle fehlt noch */ }
    $st = site_db()->prepare('SELECT 1 FROM mailcow_zweit WHERE address = ?'); $st->execute([$addr]);   // zweite Adresse eines Kontos
    $a = $st->fetchColumn() !== false; $st->closeCursor();
    if ($a) return true;
    [$l, $d] = explode('@', $addr, 2);
    if (mail_domain() !== '' && ($d === mail_domain() || in_array($d, mcow_all_domains(), true))) {   // Haupt- und Zusatz-Domains: Benutzernamen/Aliasse/Team-Adressen
        if (inbox_resolve($l . '@' . mail_domain()) !== []) return true;
    }
    return false;
}
/**
 * Adressen, die ein GhostMail-Antrag hält (slot gesetzt) oder die schon in Mailcow angelegt wurden – für den Abgleich (mcow_desired:
 * nie als automatisches Postfach eines Kontos übernehmen) und die Namensprüfung neuer Benutzernamen. Ohne Tabelle: [].
 */
function mrg_held_addresses(): array {
    try {
        $rows = site_db()->query('SELECT address, slot, mc_state FROM mailreg_requests WHERE slot IS NOT NULL OR mc_state > 0')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    $out = [];
    foreach ($rows as $r) foreach ([(string)$r['slot'], (string)$r['address']] as $a) if ($a !== '') $out[strtolower($a)] = true;
    return $out;
}
/** Benutzername → gehört <name>@<Hauptdomain> schon einem GhostMail-Postfach (Antrag oder angelegt)? Dann darf ihn kein Konto neu bekommen. */
function mrg_username_held(string $username): bool {
    $l = strtolower(trim($username));
    if ($l === '' || preg_match('/[^\x21-\x7e]/', $l)) return false;   // so ein Name bekommt ohnehin keine <name>@-Adresse
    $main = mail_domain();
    if ($main === '') return false;
    $held = mrg_held_addresses();
    foreach (array_merge([$main], mcow_all_domains()) as $d) if (isset($held[$l . '@' . $d])) return true;   // Zusatz-Domains: jedes Konto bekommt <name>@ auch dort
    return false;
}
function mrg_insert(int $uid, string $l, string $dom, int $quota, int $now): int {
    $addr = $l . '@' . $dom;
    try {
        mrg_db()->prepare("INSERT INTO mailreg_requests (user_id, lpart, dom, address, status, slot, quota_mb, rules_ok, created, updated) VALUES (?, ?, ?, ?, 'offen', ?, ?, 1, ?, ?)")
            ->execute([$uid, $l, $dom, $addr, $addr, $quota, $now, $now]);
        return (int)mrg_db()->lastInsertId();
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['23000', '23505', 19], true) || stripos($e->getMessage(), 'unique') !== false || stripos($e->getMessage(), 'duplicate') !== false) return 0;
        throw $e;
    }
}
/**
 * Postfach beantragen. $in: name, domain, rules (Häkchen). Modus „auto“: sofort anlegen (bei Mailcow-Fehler Zustand „fehler“, Aufgabe wiederholt).
 * → Zeile. Wirft MrgError (deutsche Meldung).
 */
function mrg_request(array $u, array $in, ?int $now = null, ?callable $transport = null): array {
    $now = $now ?? time();
    if (!empty($u['preview'])) throw new MrgError('Nicht während „Ansicht als Rolle“.');
    if (!mrg_enabled()) throw new MrgError('GhostMail-Postfächer sind gerade nicht verfügbar.');
    if ($w = mrg_block($u, $now)) throw new MrgError($w);
    $uid = (int)$u['id'];
    $st = mrg_db()->prepare('SELECT COUNT(*) FROM mailreg_requests WHERE user_id = ? AND created > ?'); $st->execute([$uid, $now - 86400]);
    $day = (int)$st->fetchColumn(); $st->closeCursor();
    if ($day >= MRG_DAILY_MAX) throw new MrgError('Zu viele Anträge in 24 Stunden – bitte morgen wieder.');
    if (mrg_count_hold($uid) >= mrg_per_account()) throw new MrgError('Du hast schon ' . (mrg_per_account() === 1 ? 'ein GhostMail-Postfach (bzw. einen offenen Antrag)' : mrg_per_account() . ' GhostMail-Postfächer (bzw. offene Anträge)') . '.');
    if (empty($in['rules']) || $in['rules'] === '0') throw new MrgError('Bitte bestätige die Regeln.');
    $dom = strtolower(trim((string)($in['domain'] ?? '')));
    if (!in_array($dom, mrg_domains(), true)) throw new MrgError('Diese Domain steht nicht zur Auswahl.');
    $l = mrg_check_local((string)($in['name'] ?? ''), $uid, $dom);
    $ownLocal = inbox_username_local((string)($u['username'] ?? ''));
    if (($dom === mail_domain() || in_array($dom, mcow_all_domains(), true)) && $ownLocal !== '' && $l === $ownLocal) throw new MrgError('Das ist schon deine automatische Adresse – bitte einen anderen Namen wählen.');
    if (mrg_address_taken($l . '@' . $dom)) throw new MrgError('Diese Adresse ist schon vergeben.');
    $id = mrg_insert($uid, $l, $dom, mrg_quota_mb(), $now);
    if ($id === 0) throw new MrgError('Diese Adresse ist schon vergeben oder beantragt.');
    if (mrg_count_hold($uid) > mrg_per_account()) {   // zwei Anträge gleichzeitig: den späteren zurücknehmen
        mrg_db()->prepare("UPDATE mailreg_requests SET status = 'storniert', slot = NULL, updated = ? WHERE id = ?")->execute([$now, $id]);
        throw new MrgError('Du hast schon ein GhostMail-Postfach (bzw. einen offenen Antrag).');
    }
    $r = mrg_get($id);
    audit('GhostMail beantragt', 'Postfach #' . $id . ' · ' . $r['address'] . ' · ' . (mrg_mode() === 'auto' ? 'automatisch' : 'zur Prüfung'), 'info', $u);
    if (mrg_mode() === 'auto') {
        // automatisch entschieden (decided_by = -1): ab hier kein Zurückziehen/Ablehnen mehr, während Mailcow anlegt
        mrg_db()->prepare("UPDATE mailreg_requests SET decided_by = -1, decided_at = ?, updated = ? WHERE id = ? AND status = 'offen' AND decided_by = 0")->execute([$now, $now, $id]);
        mrg_provision($id, $transport, $now, MRG_SYS);
        $r = mrg_get($id);
    }
    return $r;
}
/** Eigenen offenen Antrag zurückziehen */
function mrg_cancel(array $u, int $id, ?int $now = null): string {
    $now = $now ?? time();
    if (!empty($u['preview'])) throw new MrgError('Nicht während „Ansicht als Rolle“.');
    $r = mrg_get($id);
    $okState = $r && ($r['status'] === 'fehler' || ($r['status'] === 'offen' && (int)$r['decided_by'] === 0));   // offen vor der Entscheidung oder im Fehler-Zustand
    if (!$r || (int)$r['user_id'] !== (int)$u['id'] || !$okState) throw new MrgError('Antrag nicht (mehr) offen.');
    $q = mrg_db()->prepare("UPDATE mailreg_requests SET status = 'storniert', slot = NULL, updated = ? WHERE id = ? AND (status = 'fehler' OR (status = 'offen' AND decided_by = 0))");   // nie, während schon angelegt wird
    $q->execute([$now, $id]);
    if ($q->rowCount() !== 1) throw new MrgError('Antrag nicht (mehr) offen.');
    audit('GhostMail-Antrag zurückgezogen', 'Postfach #' . $id . ' · ' . $r['address'], 'info', $u);
    return 'Antrag zurückgezogen.';
}

// ------------------------------------------------------------------ Mailcow (nur lokale API, Schlüssel aus mailcow.env)
/** kurze, bereinigte Fehlermeldung für die Verwaltung (McowError ist schon ohne Geheimnisse; hier zusätzlich gekürzt) */
function mrg_err_text(Throwable $e): string { return mb_substr((string)preg_replace('/[^\p{L}\p{N} .,:()\/_-]+/u', '', $e->getMessage()), 0, 160); }
/** Anzeigename des Postfachs in Mailcow (bereinigter Anzeigename des Kontos, sonst der lokale Teil) */
function mrg_box_name(?array $u, string $l): string {
    return mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f<>]+/u', ' ', $u ? user_label($u) : $l)), 0, 80) ?: $l;
}
/**
 * Postfach in Mailcow anlegen/fertigstellen (idempotent, wiederholbar): Domain da? → Postfach AUS anlegen (zufälliges, unbekanntes Passwort) →
 * Sende-Grenze (rl-mbox) → einschalten. Zustand „aktiv“ oder „fehler“ (+ tries, last_err). Gibt die Zeile zurück.
 */
function mrg_provision(int $id, ?callable $transport = null, ?int $now = null, ?array $actor = null): array {
    $now = $now ?? time();
    $r = mrg_get($id);
    if (!$r || !in_array($r['status'], ['offen', 'fehler'], true)) throw new MrgError('Antrag nicht (mehr) in diesem Zustand.');
    if ($r['status'] === 'offen' && (int)$r['decided_by'] === 0) throw new MrgError('Antrag ist noch nicht entschieden.');   // nur nach Genehmigung bzw. im Modus „automatisch“
    $addr = (string)$r['address']; $dom = (string)$r['dom']; $l = (string)$r['lpart'];
    if (!mcow_addr_ok($addr) || !mrg_domain_ok($dom)) throw new MrgError('Ungültige Adresse.');
    $u = user_load((int)$r['user_id']);
    $db = mrg_db();
    $mc = (int)$r['mc_state'];
    try {
        if ($w = mrg_account_block($u)) throw new McowError('Konto gilt gerade nicht (' . rtrim($w, '.') . ')');
        $have = array_map(fn($x) => strtolower((string)($x['domain_name'] ?? '')), mcow_list('get/domain/all', $transport));
        if (!in_array($dom, $have, true)) throw new McowError('Domain ' . $dom . ' ist in Mailcow noch nicht eingerichtet');
        if ($mc < 1) {
            $ex = mcow_api('GET', 'get/mailbox/' . $addr, null, $transport);
            if (!empty($ex['username'])) throw new McowError('Adresse ist in Mailcow schon belegt');
            $pw = mcow_random_pw();   // kennt niemand, wird nie gespeichert – das eigene Passwort setzt die Person später selbst
            mcow_api('POST', 'add/mailbox', ['local_part' => $l, 'domain' => $dom, 'name' => mrg_box_name($u, $l),
                'quota' => (int)$r['quota_mb'], 'password' => $pw, 'password2' => $pw, 'active' => 0, 'force_pw_update' => 0, 'tls_enforce_in' => 0, 'tls_enforce_out' => 0, 'authsource' => 'mailcow'], $transport);
            unset($pw);
            $mc = 1;
            $db->prepare('UPDATE mailreg_requests SET mc_state = 1, updated = ? WHERE id = ?')->execute([$now, $id]);
        }
        $rl = mrg_rl_per_hour();
        mcow_api('POST', 'edit/rl-mbox', ['items' => [$addr], 'attr' => ['rl_value' => $rl, 'rl_frame' => 'h']], $transport);
        $db->prepare('UPDATE mailreg_requests SET rl_applied = ?, rl_at = ? WHERE id = ?')->execute([$rl, $now, $id]);
        mcow_api('POST', 'edit/mailbox', ['items' => [$addr], 'attr' => ['active' => 1]], $transport);
    } catch (McowError $e) {
        $db->prepare("UPDATE mailreg_requests SET status = 'fehler', tries = tries + 1, last_err = ?, updated = ? WHERE id = ? AND status IN ('offen', 'fehler')")->execute([mrg_err_text($e), $now, $id]);
        audit('GhostMail: Anlegen fehlgeschlagen', 'Postfach #' . $id . ' · ' . $addr . ' · ' . mrg_err_text($e), 'warn', $actor ?? MRG_SYS);
        return mrg_get($id) ?? $r;
    }
    $q = $db->prepare("UPDATE mailreg_requests SET status = 'aktiv', last_err = '', updated = ? WHERE id = ? AND status IN ('offen', 'fehler')");
    $q->execute([$now, $id]);
    if ($q->rowCount() !== 1) {   // inzwischen anders entschieden (z. B. gleichzeitig ein zweiter Lauf) → Postfach nicht eingeschaltet lassen, wenn die Zeile es nicht hält
        $cur = mrg_get($id);
        if (!$cur || $cur['status'] !== 'aktiv') {
            try { mcow_api('POST', 'edit/mailbox', ['items' => [$addr], 'attr' => ['active' => 0]], $transport); } catch (McowError $e) { /* bleibt im Protokoll unten */ }
            audit('GhostMail: Anlegen überholt – Postfach ausgeschaltet', 'Postfach #' . $id . ' · ' . $addr . ' · Zustand ' . ($cur['status'] ?? 'weg'), 'warn', $actor ?? MRG_SYS);
        }
        return $cur ?? $r;
    }
    audit('GhostMail: Postfach angelegt', 'Postfach #' . $id . ' · ' . $addr . ' · ' . (int)$r['quota_mb'] . ' MB' . ' · ' . $rl . ' Mails/h', 'info', $actor ?? MRG_SYS);
    mrg_notify((int)$r['user_id'], 'GhostMail: dein Postfach ' . $addr . ' ist bereit',
        "Dein Postfach " . $addr . " wurde angelegt. Lege jetzt unter „Mein Bereich → GhostMail“ dein Passwort fest; dort stehen auch die Einstellungen für Webmail und Mail-Programme.", $now);
    return mrg_get($id) ?? $r;
}

// ------------------------------------------------------------------ Entscheiden (Besitzerin / Recht mail.admin)
function mrg_pending(array $actor, int $id, string $what, array $states): array {
    mrg_need(mrg_can_decide($actor), $actor, $what . ' #' . $id);
    $r = mrg_get($id);
    if (!$r || !in_array($r['status'], $states, true)) throw new MrgError('Antrag nicht (mehr) in diesem Zustand – bitte neu laden.');
    return $r;
}
function mrg_approve(array $actor, int $id, string $note = '', ?int $now = null, ?callable $transport = null): string {
    $now = $now ?? time();
    $r = mrg_pending($actor, $id, 'Genehmigen', ['offen']);
    $uid = (int)$r['user_id'];
    if ($uid === (int)$actor['id'] && !roles_is_owner($actor)) {
        audit('GhostMail-Antrag: Selbst-Genehmigung verweigert', mrg_label($r), 'security', $actor);
        throw new MrgError('Den eigenen Antrag entscheidet jemand anderes.');
    }
    $u = user_load($uid);
    if ($w = mrg_block($u, $now)) throw new MrgError('Nicht genehmigt – ' . str_replace('Dein Konto', 'das Konto', $w));
    $note = mb_substr(mrg_clean($note), 0, MRG_NOTE_MAX);
    $q = mrg_db()->prepare("UPDATE mailreg_requests SET note = ?, decided_by = ?, decided_at = ?, updated = ? WHERE id = ? AND status = 'offen' AND decided_by = 0");   // nur EINE Entscheidung gewinnt (zwei Prüfer gleichzeitig)
    $q->execute([$note, (int)$actor['id'], $now, $now, $id]);
    if ($q->rowCount() !== 1) throw new MrgError('Antrag nicht (mehr) offen – bitte neu laden.');
    audit('GhostMail-Antrag genehmigt', mrg_label($r), 'security', $actor);
    $res = mrg_provision($id, $transport, $now, $actor);
    return $res['status'] === 'aktiv' ? 'Genehmigt und angelegt: ' . mrg_label($r) . '.' : 'Genehmigt, aber Mailcow meldet einen Fehler (' . $res['last_err'] . ') – „Erneut versuchen“ oder die Aufgabe wiederholt es.';
}
function mrg_reject(array $actor, int $id, string $reason, ?int $now = null): string {
    $now = $now ?? time();
    $r = mrg_pending($actor, $id, 'Ablehnen', ['offen', 'fehler']);
    $note = mb_substr(mrg_clean($reason), 0, MRG_NOTE_MAX);
    if (mb_strlen($note) < 3) throw new MrgError('Bitte einen Grund angeben (sieht die Person).');
    $q = mrg_db()->prepare("UPDATE mailreg_requests SET status = 'abgelehnt', slot = NULL, note = ?, decided_by = ?, decided_at = ?, updated = ? WHERE id = ? AND (status = 'fehler' OR (status = 'offen' AND decided_by = 0))");   // nie nach einer Genehmigung, während Mailcow anlegt; im Fehler-Zustand schon
    $q->execute([$note, (int)$actor['id'], $now, $now, $id]);
    if ($q->rowCount() !== 1) throw new MrgError('Antrag nicht (mehr) offen – bitte neu laden.');
    audit('GhostMail-Antrag abgelehnt', mrg_label($r) . ' · ' . $note, 'security', $actor);
    mrg_notify((int)$r['user_id'], 'GhostMail: dein Antrag wurde abgelehnt', "Dein Antrag auf " . $r['address'] . " wurde abgelehnt.\n\nGrund: " . $note, $now);
    return 'Abgelehnt: ' . mrg_label($r) . '.';
}
function mrg_retry(array $actor, int $id, ?int $now = null, ?callable $transport = null): string {
    $r = mrg_pending($actor, $id, 'Erneut versuchen', ['fehler', 'offen']);
    if ($r['status'] === 'offen' && (int)$r['decided_by'] === 0) throw new MrgError('Antrag ist noch nicht entschieden – bitte genehmigen oder ablehnen.');   // nur „genehmigt, Anlegen abgebrochen“
    $res = mrg_provision($id, $transport, $now, $actor);
    return $res['status'] === 'aktiv' ? 'Angelegt: ' . mrg_label($r) . '.' : 'Weiterhin Fehler: ' . $res['last_err'];
}
const MRG_ADOPT_SLACK = 900;   // Spielraum (Sekunden) beim Vergleich „in Mailcow angelegt“ ↔ Entscheidung (Uhren/Rundung)
/** Übernehmen darf nur die Besitzerin oder ein RootAdmin (Server-Liste) – nie „nur“ mail.admin, nie in „Ansicht als Rolle“ */
function mrg_can_adopt(?array $actor): bool {
    if (!$actor || empty($actor['id']) || !empty($actor['preview'])) return false;
    return roles_is_owner($actor) || roles_is_superuser($actor);
}
/**
 * Anlagezeit aus Mailcow („created“ in get/mailbox/<adresse>, DATETIME „JJJJ-MM-TT hh:mm:ss“ in der Zeitzone von Mailcow – das Root-Script setzt
 * TZ wie die Webseite auf Europe/Berlin) → Unix-Zeit oder null, wenn der Wert fehlt oder nicht genau so lesbar ist.
 */
function mrg_mc_time($v): ?int {
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v)) return null;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $v);
    $e = DateTimeImmutable::getLastErrors();
    if (!$d || ($e && ($e['warning_count'] > 0 || $e['error_count'] > 0)) || $d->format('Y-m-d H:i:s') !== $v) return null;
    $t = $d->getTimestamp();
    return $t > 946684800 ? $t : null;   // nach 2000 – „0000-00-00 00:00:00“ o. Ä. zählt nicht
}
/**
 * Beweis für „Vorhandenes Postfach übernehmen“ → ['address', 'name', 'created', 'created_ts', 'decided_at'] oder null (dann gibt es keinen Knopf).
 * Alles muss stimmen: Zustand „fehler“ mit „schon belegt“, noch nichts angelegt (mc_state 0), von einer Person genehmigt; Konto gilt; kein anderer
 * Antrag hat dieses Postfach je angelegt; in Mailcow dieselbe Adresse, Name = Anzeigename des Kontos (wie beim Anlegen) UND Anlagezeit „created“
 * NACH der Entscheidung (höchstens MRG_ADOPT_SLACK früher) und nicht in der Zukunft. Fehlt „created“ oder ist es nicht sicher lesbar → null.
 */
function mrg_adopt_proof(array $r, ?callable $transport = null, ?int $now = null): ?array {
    $now = $now ?? time();
    if ($r['status'] !== 'fehler' || (int)$r['mc_state'] !== 0 || (int)$r['decided_by'] <= 0 || (int)$r['decided_at'] <= 0 || strpos((string)$r['last_err'], 'schon belegt') === false) return null;
    $u = user_load((int)$r['user_id']);
    if (!$u || mrg_account_block($u) !== '') return null;
    try {
        $st = site_db()->prepare('SELECT COUNT(*) FROM mailreg_requests WHERE address = ? AND id <> ? AND mc_state > 0'); $st->execute([(string)$r['address'], (int)$r['id']]);
        $other = (int)$st->fetchColumn(); $st->closeCursor();
    } catch (PDOException $e) { return null; }
    if ($other > 0) return null;   // ein anderer (zurückgezogener/abgelehnter) Antrag hat es angelegt – gehört nicht zu diesem
    try { $ex = mcow_api('GET', 'get/mailbox/' . $r['address'], null, $transport); } catch (McowError $e) { return null; }
    if (strtolower((string)($ex['username'] ?? '')) !== strtolower((string)$r['address'])) return null;
    $name = (string)($ex['name'] ?? '');
    if ($name !== mrg_box_name($u, (string)$r['lpart'])) return null;
    $created = $ex['created'] ?? null;
    $ts = mrg_mc_time($created);
    if ($ts === null || $ts < (int)$r['decided_at'] - MRG_ADOPT_SLACK || $ts > $now + MRG_ADOPT_SLACK) return null;
    return ['address' => (string)$r['address'], 'name' => $name, 'created' => (string)$created, 'created_ts' => $ts, 'decided_at' => (int)$r['decided_at']];
}
/**
 * Vorhandenes Mailcow-Postfach übernehmen (nur Besitzerin/RootAdmin, zweistufig: $confirmed + die bestätigte Anlagezeit $created müssen zum
 * aktuellen Beweis passen; Audit). Das alte Passwort wird sofort durch ein zufälliges ersetzt (die Person setzt ein neues), das Postfach bleibt aus,
 * bis die Sende-Grenze gesetzt ist; danach läuft das Anlegen weiter.
 */
function mrg_adopt(array $actor, int $id, bool $confirmed, string $created, ?int $now = null, ?callable $transport = null): string {
    $now = $now ?? time();
    mrg_need(mrg_can_adopt($actor), $actor, 'Postfach übernehmen #' . $id);
    $r = mrg_get($id);
    if (!$r || $r['status'] !== 'fehler') throw new MrgError('Antrag nicht (mehr) in diesem Zustand – bitte neu laden.');
    $proof = mrg_adopt_proof($r, $transport, $now);
    if ($proof === null) {
        audit('GhostMail: Übernehmen verweigert (kein Beweis)', mrg_label($r), 'security', $actor);
        throw new MrgError('Übernehmen nicht möglich – das Postfach in Mailcow ist nicht nachweislich nach der Genehmigung für dieses Konto angelegt worden. Bitte in Mailcow von Hand klären.');
    }
    if (!$confirmed || $created === '' || !hash_equals($proof['created'], $created)) throw new MrgError('Bitte die Übernahme mit Adresse, Name und Anlagezeit bestätigen (Ansicht neu laden).');
    try {
        $pw = mcow_random_pw();
        mcow_api('POST', 'edit/mailbox', ['items' => [(string)$r['address']], 'attr' => ['active' => 0, 'password' => $pw, 'password2' => $pw]], $transport);
        unset($pw);
    } catch (McowError $e) { throw new MrgError('Mailcow: ' . mrg_err_text($e)); }
    $q = mrg_db()->prepare("UPDATE mailreg_requests SET mc_state = 1, updated = ? WHERE id = ? AND status = 'fehler' AND mc_state = 0");
    $q->execute([$now, $id]);
    if ($q->rowCount() !== 1) throw new MrgError('Antrag nicht (mehr) in diesem Zustand – bitte neu laden.');
    audit('GhostMail: vorhandenes Postfach übernommen', mrg_label($r) . ' · Mailcow-Name ' . $proof['name'] . ' · angelegt ' . $proof['created'], 'security', $actor);
    $res = mrg_provision($id, $transport, $now, $actor);
    return $res['status'] === 'aktiv' ? 'Übernommen und eingeschaltet: ' . mrg_label($r) . '.' : 'Übernommen, aber Fehler: ' . $res['last_err'];
}
/** Postfach von der Verwaltung sperren (aus in Mailcow, nie löschen) bzw. entsperren – Grund Pflicht beim Sperren */
function mrg_lock(array $actor, int $id, bool $lock, string $note = '', ?int $now = null, ?callable $transport = null): string {
    $now = $now ?? time();
    $r = mrg_pending($actor, $id, $lock ? 'Sperren' : 'Entsperren', $lock ? ['aktiv', 'ruhend'] : ['gesperrt']);
    $note = mb_substr(mrg_clean($note), 0, MRG_NOTE_MAX);
    if ($lock && mb_strlen($note) < 3) throw new MrgError('Bitte einen Grund angeben (sieht die Person).');
    if (!$lock && (int)$r['user_id'] === (int)$actor['id'] && !roles_is_owner($actor)) {   // das eigene gesperrte Postfach entsperrt jemand anderes
        audit('GhostMail: Selbst-Entsperren verweigert', mrg_label($r), 'security', $actor);
        throw new MrgError('Das eigene Postfach entsperrt jemand anderes.');
    }
    if (!$lock) {
        $u = user_load((int)$r['user_id']);
        if ($w = mrg_account_block($u)) throw new MrgError('Nicht entsperrt – ' . str_replace('Dein Konto', 'das Konto', $w));
    }
    if ((int)$r['mc_state'] > 0) {
        try { mcow_api('POST', 'edit/mailbox', ['items' => [(string)$r['address']], 'attr' => ['active' => $lock ? 0 : 1]], $transport); }
        catch (McowError $e) { throw new MrgError('Mailcow: ' . mrg_err_text($e)); }
    }
    mrg_db()->prepare('UPDATE mailreg_requests SET status = ?, note = ?, decided_by = ?, decided_at = ?, updated = ? WHERE id = ?')
        ->execute([$lock ? 'gesperrt' : 'aktiv', $lock ? $note : '', (int)$actor['id'], $now, $now, $id]);
    audit($lock ? 'GhostMail gesperrt' : 'GhostMail entsperrt', mrg_label($r) . ($lock ? ' · ' . $note : ''), 'security', $actor);
    if ($lock) mrg_notify((int)$r['user_id'], 'GhostMail: dein Postfach wurde gesperrt', "Dein Postfach " . $r['address'] . " wurde gesperrt (nicht gelöscht).\n\nGrund: " . $note, $now);
    return ($lock ? 'Gesperrt: ' : 'Entsperrt: ') . mrg_label($r) . '.';
}

// ------------------------------------------------------------------ Einstellungen (Besitzerin / system.manage)
function mrg_settings_save(array $actor, array $in, ?callable $transport = null): string {
    mrg_need(mrg_can_configure($actor), $actor, 'Einstellungen');
    $mode = (string)($in['mode'] ?? 'approval');
    if (!in_array($mode, ['approval', 'auto'], true)) throw new MrgError('Unbekannter Modus.');
    $doms = [];
    foreach (preg_split('/[\s,;]+/', strtolower((string)($in['domains'] ?? ''))) ?: [] as $d) {
        if ($d === '') continue;
        if (!mrg_domain_ok($d)) throw new MrgError('Ungültige Domain: ' . mb_substr($d, 0, 60));
        if ($d === inbox_domain()) throw new MrgError('post.<domain> ist intern und kann nicht gewählt werden.');
        if (!in_array($d, $doms, true)) $doms[] = $d;
    }
    if (count($doms) > 10) throw new MrgError('Höchstens 10 Domains.');
    $num = function (string $k, int $min, int $max, string $name) use ($in): int {
        $v = trim((string)($in[$k] ?? ''));
        if (!ctype_digit($v) || (int)$v < $min || (int)$v > $max) throw new MrgError($name . ': Zahl von ' . $min . ' bis ' . $max . ' angeben.');
        return (int)$v;
    };
    $per = $num('per_account', 1, 5, 'Postfächer je Konto'); $quota = $num('quota_mb', 100, 10240, 'Speicher (MB)');
    $rl = $num('rl_per_hour', 1, 1000, 'Sende-Grenze je Stunde'); $age = $num('min_age_days', 0, 3650, 'Mindestalter (Tage)');
    if (array_key_exists('all_domains', $in)) {   // „Zusätzliche Domains für alle Konten“: nur, was es in Mailcow gibt
        $alle = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', strtolower((string)$in['all_domains'])) ?: [])));
        if (count($alle) > MCOW_ZUSATZ_MAX) throw new MrgError('Höchstens ' . MCOW_ZUSATZ_MAX . ' zusätzliche Domains.');
        foreach ($alle as $d) if (!mrg_domain_ok($d) || $d === inbox_domain() || $d === mail_domain()) throw new MrgError('Als zusätzliche Domain nicht möglich: ' . mb_substr($d, 0, 60));
        if ($neu = array_diff($alle, mcow_all_domains())) {
            try { $mc = mcow_domains($transport); } catch (McowError $e) { throw new MrgError('Mailcow ist nicht erreichbar – zusätzliche Domains nicht geändert.'); }
            foreach ($neu as $d) if (!isset($mc[$d])) throw new MrgError($d . ' gibt es nicht in Mailcow (ghostnode mailcow domain add ' . $d . ').');
        }
        if (implode(',', $alle) !== setting('mailcow_all_domains', '')) audit('GhostMail: zusätzliche Domains für alle', $alle ? implode(',', $alle) : 'aus', 'security', $actor);
        set_setting('mailcow_all_domains', implode(',', $alle));
    }
    set_setting('mailreg_mode', $mode); set_setting('mailreg_domains', implode(',', $doms)); set_setting('mailreg_per_account', (string)$per);
    set_setting('mailreg_quota_mb', (string)$quota); set_setting('mailreg_rl_per_hour', (string)$rl); set_setting('mailreg_min_age_days', (string)$age);
    set_setting('mailreg_require_2fa', !empty($in['require_2fa']) ? '1' : '0'); set_setting('mailreg_enabled', !empty($in['enabled']) ? '1' : '0');
    audit('GhostMail-Einstellungen', 'Modus ' . $mode . ' · Domains ' . ($doms ? implode(',', $doms) : '(Hauptdomain)') . ' · ' . $per . ' je Konto · ' . $quota . ' MB · ' . $rl . '/h · Alter ' . $age . ' Tage · 2FA '
        . (!empty($in['require_2fa']) ? 'verlangt' : 'nicht verlangt') . ' · ' . (!empty($in['enabled']) ? 'an' : 'aus'), 'security', $actor);
    return 'Gespeichert.';
}
/** Stand der Domains für die Verwaltung (best effort, ohne Geheimnisse): [domain => ['mailcow' => bool, 'active' => bool, 'dkim' => bool|null]] */
function mrg_domain_status(?callable $transport = null): array {
    $out = [];
    foreach (mrg_domains() as $d) $out[$d] = ['mailcow' => false, 'active' => false, 'dkim' => null];
    if (!$out || !mcow_installed()) return $out;
    try {
        $mc = mcow_domains($transport);
        foreach ($out as $d => $_) if (isset($mc[$d])) { $out[$d]['mailcow'] = true; $out[$d]['active'] = (bool)$mc[$d]['active']; }
        foreach ($out as $d => $x) if ($x['mailcow']) { $k = mcow_api('GET', 'get/dkim/' . $d, null, $transport); $out[$d]['dkim'] = trim((string)($k['dkim_txt'] ?? '')) !== ''; }
    } catch (Throwable $e) { /* Mailcow nicht erreichbar → Stand unbekannt */ }
    return $out;
}

// ------------------------------------------------------------------ Passwort (einmalig an Mailcow, nie gespeichert)
/** Passwort-Prüfung (ohne den Wert zu protokollieren) → Meldung oder '' */
function mrg_pw_problem(string $pw, string $pw2, array $r, array $u): string {
    if ($pw !== $pw2) return 'Die beiden Passwörter sind nicht gleich.';
    if (!mb_check_encoding($pw, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $pw)) return 'Das Passwort enthält ungültige Zeichen.';
    $len = mb_strlen($pw);
    if ($len < MRG_PW_MIN) return 'Das Passwort muss mindestens ' . MRG_PW_MIN . ' Zeichen lang sein.';
    if ($len > MRG_PW_MAX) return 'Das Passwort ist zu lang (höchstens ' . MRG_PW_MAX . ' Zeichen).';
    $low = mb_strtolower($pw);
    foreach ([(string)$r['address'], (string)$r['lpart'], (string)($u['username'] ?? '')] as $x) if ($x !== '' && mb_strlen($x) >= 3 && mb_strpos($low, mb_strtolower($x)) !== false) return 'Das Passwort darf deinen Namen/Adresse nicht enthalten.';
    if (count(array_unique(mb_str_split($pw))) < 6) return 'Das Passwort ist zu einfach (zu wenige verschiedene Zeichen).';
    return '';
}
/**
 * Eigenes Passwort für das Postfach festlegen. Nur der Besitzer der Zeile, nur Zustand „aktiv“, mit 2FA-Beweis dieser Anmeldung (wenn
 * 2FA verlangt ist). Das Passwort geht einmalig an Mailcow; Fehler werden OHNE vorherige Ausnahme (kein Stack mit Argumenten) weitergegeben.
 */
function mrg_set_password(array $u, int $id, string $pw, string $pw2, ?int $now = null, ?callable $transport = null): string {
    $now = $now ?? time();
    if (!empty($u['preview'])) throw new MrgError('Nicht während „Ansicht als Rolle“.');
    $r = mrg_get($id);
    if (!$r || (int)$r['user_id'] !== (int)$u['id'] || $r['status'] !== 'aktiv') throw new MrgError('Das Postfach ist nicht (mehr) aktiv.');
    if ($w = mrg_account_block($u)) throw new MrgError($w);
    if ((mrg_require_2fa() || mrg_has_2fa($u)) && !(function_exists('twofa_session_2fa') && twofa_session_2fa($u))) throw new MrgError('Bitte melde dich mit Zwei-Faktor an, um das Passwort zu setzen.');   // hat das Konto 2FA, beweist die Anmeldung sie immer
    if ($m = mrg_pw_problem($pw, $pw2, $r, $u)) throw new MrgError($m);
    try {
        mcow_api('POST', 'edit/mailbox', ['items' => [(string)$r['address']], 'attr' => ['password' => $pw, 'password2' => $pw]], $transport);
    } catch (McowError $e) {
        $msg = mrg_err_text($e);
        unset($e, $pw, $pw2);
        throw new MrgError('Mailcow hat das Passwort nicht angenommen (' . $msg . ').');
    }
    mrg_db()->prepare('UPDATE mailreg_requests SET pw_set = ?, updated = ? WHERE id = ?')->execute([$now, $now, $id]);
    audit('GhostMail: Passwort festgelegt', 'Postfach #' . $id . ' · ' . $r['address'], 'info', $u);
    return 'Passwort gespeichert – du kannst dich jetzt im Webmail oder Mail-Programm anmelden.';
}

// ------------------------------------------------------------------ Aufgabe (alle 5 min über mcow_task): Konto-Stand nachziehen, Fehler wiederholen
function mrg_task(?int $now = null, ?callable $transport = null): string {
    $now = $now ?? time();
    if (!mcow_installed()) return 'Mailcow nicht eingerichtet.';
    $n = ['ruhend' => 0, 'zurueck' => 0, 'retry' => 0, 'fehler' => 0, 'rl' => 0];
    $db = mrg_db();
    $t0 = microtime(true);
    // alle Zeilen (kein festes LIMIT – sonst würden Postfächer jenseits der ersten N nie ruhend); die Zeitgrenze schützt die Aufgabe, und
    // Zeilen mit Mailcow-Aufruf rücken über „updated“ nach hinten
    $rows = $db->query("SELECT * FROM mailreg_requests WHERE status IN ('aktiv','ruhend','fehler') OR (status = 'offen' AND decided_by <> 0) ORDER BY updated, id LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC);
    // Zustand nur mit bedingtem UPDATE wechseln (die Zeile kann seit dem Lesen von der Verwaltung gesperrt worden sein – „gesperrt“ fasst die Aufgabe nie an)
    $claim = function (int $id, string $from, string $to) use ($db, $now): bool {
        $q = $db->prepare('UPDATE mailreg_requests SET status = ?, updated = ? WHERE id = ? AND status = ?'); $q->execute([$to, $now, $id, $from]);
        return $q->rowCount() === 1;
    };
    foreach ($rows as $r) {
        if (microtime(true) - $t0 > 20) break;
        $id = (int)$r['id']; $st = (string)$r['status']; $addr = (string)$r['address'];
        $u = user_load((int)$r['user_id']);
        $blocked = mrg_account_block($u, false) !== '';          // sicherer Grund (inaktiv, abgelaufen, gebannt, Konto gelöscht)
        $unknown = $u && mrg_banned((int)$u['id']) === null;      // Bann-Liste nicht lesbar → nie wieder einschalten
        try {
            if ($st === 'aktiv' && $blocked) {
                if (!$claim($id, 'aktiv', 'ruhend')) continue;
                try { mcow_api('POST', 'edit/mailbox', ['items' => [$addr], 'attr' => ['active' => 0]], $transport); }
                catch (McowError $e) { $claim($id, 'ruhend', 'aktiv'); throw $e; }
                $n['ruhend']++;
                audit('GhostMail: Postfach ruhend (Konto gilt nicht)', 'Postfach #' . $id . ' · ' . $addr, 'info', MRG_SYS);
            } elseif ($st === 'ruhend' && !$blocked && !$unknown) {
                if (!$claim($id, 'ruhend', 'aktiv')) continue;
                try { mcow_api('POST', 'edit/mailbox', ['items' => [$addr], 'attr' => ['active' => 1]], $transport); }
                catch (McowError $e) { $claim($id, 'aktiv', 'ruhend'); throw $e; }
                $cur = mrg_get($id);
                if (!$cur || $cur['status'] !== 'aktiv') {   // gleichzeitig gesperrt → wieder aus
                    mcow_api('POST', 'edit/mailbox', ['items' => [$addr], 'attr' => ['active' => 0]], $transport);
                    continue;
                }
                $n['zurueck']++;
                audit('GhostMail: Postfach wieder aktiv', 'Postfach #' . $id . ' · ' . $addr, 'info', MRG_SYS);
            } elseif ($st === 'aktiv' && !$blocked && ((int)$r['rl_applied'] !== mrg_rl_per_hour() || (int)$r['rl_at'] < $now - MRG_RL_REFRESH)) {   // Einstellung geändert bzw. einmal am Tag erneut setzen
                $rl = mrg_rl_per_hour();
                mcow_api('POST', 'edit/rl-mbox', ['items' => [$addr], 'attr' => ['rl_value' => $rl, 'rl_frame' => 'h']], $transport);
                $db->prepare("UPDATE mailreg_requests SET rl_applied = ?, rl_at = ?, updated = ? WHERE id = ? AND status = 'aktiv'")->execute([$rl, $now, $now, $id]); $n['rl']++;
            } elseif ($st === 'offen' && (int)$r['decided_by'] !== 0 && (int)$r['updated'] < $now - 600 && !$blocked) {   // genehmigt, aber Anlegen abgebrochen (Absturz/Zeitüberschreitung) → nachholen
                $res = mrg_provision($id, $transport, $now, MRG_SYS);
                if ($res['status'] === 'aktiv') $n['retry']++; else $n['fehler']++;
            } elseif ($st === 'fehler' && (int)$r['tries'] < MRG_RETRY_MAX && !$blocked && ((int)$r['decided_by'] !== 0 || mrg_mode() === 'auto')) {
                $res = mrg_provision($id, $transport, $now, MRG_SYS);
                if ($res['status'] === 'aktiv') $n['retry']++; else $n['fehler']++;
            }
        } catch (McowError | MrgError $e) { $n['fehler']++; }
    }
    return $n['ruhend'] . ' ruhend, ' . $n['zurueck'] . ' zurück, ' . $n['retry'] . ' nachgeholt, ' . $n['rl'] . ' Sende-Grenzen gesetzt' . ($n['fehler'] ? ', ' . $n['fehler'] . ' Fehler' : '');
}

// ------------------------------------------------------------------ Profil, Export
/** Anzeige-Daten für „Mein Bereich → GhostMail“ (ohne Geheimnisse) */
function mrg_profile(array $u, ?int $now = null): array {
    $uid = (int)$u['id'];
    $rows = mrg_user_rows($uid);
    $urls = mcow_installed() ? mcow_urls() : ['ui' => '', 'sogo' => '', 'admin' => ''];
    $host = mcow_host();
    $can = $rows ? mrg_count_hold($uid) < mrg_per_account() : true;
    return ['enabled' => mrg_enabled(), 'rows' => $rows, 'block' => mrg_block($u, $now), 'can_request' => mrg_enabled() && $can, 'at_limit' => !$can,
        'domains' => mrg_domains(), 'mode' => mrg_mode(), 'quota_mb' => mrg_quota_mb(), 'rl' => mrg_rl_per_hour(), 'host' => $host, 'urls' => $urls,
        'need_2fa' => mrg_require_2fa(), 'has_2fa' => mrg_has_2fa($u), 'session_2fa' => function_exists('twofa_session_2fa') && twofa_session_2fa($u)];
}
/** Sichtbar im Menü „Mein Bereich“? (Funktion an oder schon eine Zeile) */
function mrg_tab_visible(?array $u): bool {
    if (!$u || empty($u['id'])) return false;
    try { return mrg_enabled() || mcow_zweit_for($u) !== [] || mrg_user_rows((int)$u['id']) !== []; } catch (Throwable $e) { return false; }
}
function mrg_export(int $uid): array {
    $out = [];
    foreach (mrg_user_rows($uid) as $r) $out[] = ['adresse' => $r['address'], 'status' => $r['status'], 'speicher_mb' => (int)$r['quota_mb'], 'hinweis' => $r['note'], 'beantragt' => (int)$r['created'], 'entschieden' => (int)$r['decided_at']];
    return $out;
}
