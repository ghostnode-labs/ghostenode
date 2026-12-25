<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Konto-Schutz (Besitzerin 2026-12-23 „Meldung und 24 Stunden“): eine gekaperte Sitzung darf ein Konto nicht dauerhaft übernehmen.
 *
 *  - Reifezeit KS_RIPE (24 h): ein neu eingerichteter Faktor gilt sofort zum Anmelden, zählt aber nicht als Bestätigung, um andere Faktoren zu
 *    entfernen, Codes neu zu erzeugen, E-Mail/Passwort zu ändern oder Verknüpfungen zu trennen. Bestand (0) gilt als reif. Gibt es keinen
 *    anderen reifen Nachweis (Ersteinrichtung), zählt der neue – niemand wird ausgesperrt.
 *  - Jede Änderung an Faktoren, Codes, E-Mail, Passwort oder Verknüpfungen wird gemeldet (E-Mail an die ursprüngliche Adresse, internes
 *    Postfach, Audit). Die Meldung trägt einen Einmal-Link „Das war ich nicht“ (nur sein Hash wird gespeichert, 72 h). Er stellt den Stand
 *    VOR der ersten noch offenen Änderung wieder her und meldet alle Geräte ab – er gibt nie Zugang.
 *  - Auch neue dauerhafte Zugänge (Admin-App, Claude-Konnektor, API-Schlüssel, App-Passwort) werden so gemeldet; Zurückstellen entzieht sie.
 *  - Der Link geht nur per E-Mail an eine Adresse außerhalb von GhostNode – nie ins interne Postfach.
 *  - Der Vorher-Stand liegt verschlüsselt in acc_cases und wird 72 h nach der letzten Änderung gelöscht, spätestens nach 14 Tagen.
 * Kein Endpunkt für angemeldete Sitzungen bestätigt, verkürzt oder löscht einen offenen Vorgang. Nur ein Eingriff der Verwaltung oder des
 * Servers (Passwort setzen, 2FA zurücksetzen) schließt ihn (ks_close), damit ein alter Link den Eingriff nicht zurücknimmt.
 */
require_once __DIR__ . '/../core/crypto.php';

const KS_RIPE = 86400;        // 24 h
const KS_UNDO = 259200;       // 72 h
const KS_MAX_AGE = 1209600;   // ein Vorher-Stand liegt höchstens 14 Tage
const KS_MAILS_MAX = 20;      // höchstens so viele E-Mails je Konto UND Art in 24 Stunden (Postfach und Protokoll bekommen immer alles)
/** Art → Kontingent: Wiederholungen einer Art brauchen das der anderen nie auf */
const KS_MAIL_GROUP = ['email' => 'email', 'password' => 'password', 'password_first' => 'password', 'totp_on' => 'faktor', 'totp_off' => 'faktor', 'key_add' => 'faktor',
    'key_del' => 'faktor', 'key_cls' => 'faktor', 'codes' => 'faktor', 'name' => 'name', 'access_api' => 'zugang', 'access_mail' => 'zugang', 'access_mcp' => 'konnektor', 'access_admin' => 'adminapp', 'access_app' => 'app'];
const KS_BAD_LINK = 'Dieser Link ist ungültig, abgelaufen oder wurde schon benutzt.';
const KS_KINDS = [
    'totp_on' => 'Authenticator-App eingerichtet', 'totp_off' => 'Authenticator-App ausgeschaltet',
    'key_add' => 'Passkey oder Sicherheitsschlüssel hinzugefügt', 'key_del' => 'Passkey oder Sicherheitsschlüssel entfernt', 'key_cls' => 'Art eines Schlüssels geändert',
    'codes' => 'Neue Wiederherstellungscodes erzeugt', 'email' => 'E-Mail-Adresse geändert', 'password' => 'Passwort geändert', 'password_first' => 'Erstes Passwort gesetzt',
    'discord' => 'Discord-Verknüpfung geändert', 'telegram' => 'Telegram-Verknüpfung geändert', 'level' => 'Sicherheitsstufe geändert',
    'name' => 'Benutzername geändert', 'expiry' => 'Ablaufdatum des Kontos geändert',
    'access_api' => 'Zugang hinzugefügt: API-Schlüssel', 'access_mail' => 'Zugang hinzugefügt: App-Passwort für Mail-Programme',
    'access_mcp' => 'Zugang hinzugefügt: Claude-Konnektor', 'access_admin' => 'Zugang hinzugefügt: Admin-App',
    'access_app' => 'Zugang hinzugefügt: Verbundene App',
];
/** Spalten in users, die zum Sicherheitsstand gehören (und zurückgestellt werden) */
const KS_USER_COLS = ['username', 'expires_at', 'email', 'email_verified', 'password_hash', 'pw_set', 'totp_secret', 'totp_recovery', 'discord_id', 'discord_name', 'discord_avatar', 'sec_level',
    'totp_ripe', 'rec_ripe', 'pw_ripe', 'email_old', 'email_old_verified', 'email_old_until', 'email_hold_until'];

function ks_now(): int { return (int)($GLOBALS['__ks_now'] ?? time()); }

// ---------------------------------------------------------------- Reifezeit

function ks_ripe($ts): bool { return (int)$ts <= ks_now(); }
/** Hat das Konto irgendeinen reifen Nachweis? Ohne einen (Ersteinrichtung) zählt auch der neue – sonst wäre es ausgesperrt. */
function ks_has_mature(array $u): bool {
    $st = site_db()->prepare('SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = ? AND ripe_at <= ?');
    $st->execute([(int)$u['id'], ks_now()]);
    $pk = (int)$st->fetchColumn() > 0;
    $st->closeCursor();
    if ($pk) return true;
    if (function_exists('twofa_level') && twofa_level($u) === 'passkey') return false;   // dort zählt nur ein Passkey
    if ((int)($u['pw_set'] ?? 1) !== 0 && (string)($u['password_hash'] ?? '') !== '' && ks_ripe($u['pw_ripe'] ?? 0)) return true;
    return (string)($u['totp_secret'] ?? '') !== '' && ks_ripe($u['totp_ripe'] ?? 0);
}
/** bis wann die Telegram-Verknüpfung noch unreif ist (0 = reif, keine, oder es gibt keinen anderen reifen Nachweis) */
function ks_tg_unripe_until(int $uid): int {
    $st = site_db()->prepare('SELECT linked FROM tg_links WHERE user_id = ?');
    $st->execute([$uid]);
    $ripe = (int)$st->fetchColumn() + KS_RIPE;
    $st->closeCursor();
    if (ks_ripe($ripe)) return 0;
    $u = user_load($uid);
    return $u && (ks_has_mature($u) || (string)($u['discord_id'] ?? '') !== '') ? $ripe : 0;
}
/** Ist diese Anmeldung nur mit einem noch unreifen Faktor entstanden? (dann gibt es keine Ausnahme ohne Bestätigung) */
function ks_session_unripe(): bool { return (int)($_SESSION['auth']['unripe_until'] ?? 0) > ks_now(); }
/** noch unreife Faktoren eines Kontos: [['label' => …, 'at' => ts]] */
function ks_unripe_list(array $u): array {
    $out = [];
    if ((string)($u['totp_secret'] ?? '') !== '' && !ks_ripe($u['totp_ripe'] ?? 0)) $out[] = ['label' => 'Authenticator-App', 'at' => (int)$u['totp_ripe']];
    if ((int)($u['pw_set'] ?? 1) !== 0 && !ks_ripe($u['pw_ripe'] ?? 0)) $out[] = ['label' => 'Passwort', 'at' => (int)$u['pw_ripe']];
    foreach (webauthn_list((int)$u['id']) as $k) if (!ks_ripe($k['ripe_at'] ?? 0)) $out[] = ['label' => (string)$k['name'], 'at' => (int)$k['ripe_at']];
    return $out;
}

// ---------------------------------------------------------------- Stand erfassen und vergleichen

function ks_state(int $uid): ?array {
    require_once __DIR__ . '/../core/accounts.php';
    acc_schema();
    $db = site_db();
    $st = $db->prepare('SELECT ' . implode(', ', KS_USER_COLS) . ' FROM users WHERE id = ?');
    $st->execute([$uid]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$u) return null;
    $k = $db->prepare('SELECT * FROM webauthn_credentials WHERE user_id = ? ORDER BY id');
    $k->execute([$uid]);
    $t = $db->prepare('SELECT * FROM tg_links WHERE user_id = ?');
    $t->execute([$uid]);
    // gehörte ihr der Name schon als RootAdmin-Name? Nur dann darf ihn ein Zurückstellen wiederbringen (ks_apply)
    $norm = roles_su_norm((string)$u['username']);
    $su = (in_array($norm, array_map('roles_su_norm', sv_superusers()), true) || $norm === sv_owner_anchor()) && roles_su_holders($norm) === [$uid];
    return ['u' => $u, 'keys' => $k->fetchAll(PDO::FETCH_ASSOC), 'tg' => $t->fetchAll(PDO::FETCH_ASSOC), 'su' => $su];
}
function ks_codes(array $u): array { $l = json_decode((string)$u['totp_recovery'], true); return is_array($l) ? $l : []; }
/** Arten der Änderung zwischen zwei Ständen (verbrauchte Codes, Zähler, Namen zählen nicht) */
function ks_diff(array $a, array $b): array {
    $x = $a['u']; $y = $b['u']; $out = [];
    if ((string)$x['username'] !== (string)$y['username']) $out[] = 'name';
    if ((string)$x['expires_at'] !== (string)$y['expires_at']) $out[] = 'expiry';
    if ((string)$x['email'] !== (string)$y['email']) $out[] = 'email';
    if ((string)$x['password_hash'] !== (string)$y['password_hash']) $out[] = (int)$x['pw_set'] === 0 ? 'password_first' : 'password';
    if ((string)$x['totp_secret'] !== (string)$y['totp_secret']) $out[] = (string)$y['totp_secret'] === '' ? 'totp_off' : 'totp_on';
    $ka = array_column($a['keys'], 'cls', 'cred_hash'); $kb = array_column($b['keys'], 'cls', 'cred_hash');
    if (array_diff_key($kb, $ka)) $out[] = 'key_add';
    if (array_diff_key($ka, $kb)) $out[] = 'key_del';
    foreach (array_intersect_key($kb, $ka) as $h => $c) if ($c !== $ka[$h]) { $out[] = 'key_cls'; break; }
    if (array_diff(ks_codes($y), ks_codes($x))) $out[] = 'codes';
    if ((string)$x['discord_id'] !== (string)$y['discord_id']) $out[] = 'discord';
    if (array_column($a['tg'], 'tg_id') !== array_column($b['tg'], 'tg_id')) $out[] = 'telegram';
    if ((string)$x['sec_level'] !== (string)$y['sec_level']) $out[] = 'level';
    return $out;
}

/**
 * Änderungen dieser Anfrage am Konto $uid beobachten: merkt den Stand jetzt und vergleicht am Ende (auch nach exit oder Fehler).
 * $link = false: nur melden, ohne Rückgängig-Link (Änderungen eines Admins an fremden Konten).
 */
function ks_watch(int $uid, bool $link = true): void {
    static $seen = [];
    if ($uid <= 0 || isset($seen[$uid])) return;
    try { $before = ks_state($uid); } catch (Throwable $e) { error_log('kontoschutz (Stand): ' . $e->getMessage()); return; }
    if ($before === null) return;
    $seen[$uid] = true;
    register_shutdown_function(function () use ($uid, $before, $link) {
        try { ks_record($uid, $before, $link); } catch (Throwable $e) { error_log('kontoschutz: ' . $e->getMessage()); }
    });
}

/** grobe Geräte-Angabe aus dem User-Agent (kein Fingerabdruck) */
function ks_device(): string {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '') return PHP_SAPI === 'cli' ? 'Server' : 'unbekanntes Gerät';
    $b = 'Browser'; foreach (['Edg' => 'Edge', 'Firefox' => 'Firefox', 'OPR' => 'Opera', 'Chrome' => 'Chrome', 'Safari' => 'Safari'] as $k => $v) if (stripos($ua, $k) !== false) { $b = $v; break; }
    $o = 'unbekanntes System'; foreach (['Android' => 'Android', 'iPhone' => 'iPhone', 'iPad' => 'iPad', 'Windows' => 'Windows', 'Mac OS' => 'macOS', 'Linux' => 'Linux'] as $k => $v) if (stripos($ua, $k) !== false) { $o = $v; break; }
    return $b . ' / ' . $o;
}

/** offene Vorgänge eines Kontos, ältester zuerst */
function ks_open_cases(int $uid): array {
    $st = site_db()->prepare("SELECT * FROM acc_cases WHERE user_id = ? AND state = 'open' AND expires > ? ORDER BY id");
    $st->execute([$uid, ks_now()]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Änderungen der offenen Vorgänge, neueste zuerst */
function ks_events(int $uid): array {
    $st = site_db()->prepare("SELECT c.* FROM acc_changes c JOIN acc_cases k ON k.id = c.case_id WHERE c.user_id = ? AND k.state = 'open' AND k.expires > ? ORDER BY c.id DESC LIMIT 30");
    $st->execute([$uid, ks_now()]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function ks_kinds_text(string $kinds): string { return implode(', ', array_map(fn($k) => KS_KINDS[$k] ?? $k, explode(',', $kinds))); }

/** Vorher-Stände nach Ablauf wirklich löschen */
function ks_purge(): int {
    $db = site_db();
    $db->prepare('DELETE FROM acc_changes WHERE case_id IN (SELECT id FROM acc_cases WHERE expires <= ?)')->execute([ks_now()]);
    $db->prepare('DELETE FROM acc_changes WHERE case_id = 0 AND created <= ?')->execute([ks_now() - KS_UNDO]);   // reine Meldungen (ohne Vorgang)
    $st = $db->prepare('DELETE FROM acc_cases WHERE expires <= ?');
    $st->execute([ks_now()]);
    $n = $st->rowCount();
    // die bisherige E-Mail-Adresse wird nach Ablauf ihrer Frist wirklich gelöscht
    $db->prepare("UPDATE users SET email_old = '', email_old_verified = 0, email_old_until = 0 WHERE email_old_until > 0 AND email_old_until <= ?")->execute([ks_now()]);
    return $n;
}
/** Verwaltung/Server hat eingegriffen: offene Vorgänge schließen, Vorher-Stand und Link-Hashes löschen – alte Links sind danach wirkungslos */
function ks_close(int $uid): void {
    $db = site_db();
    $db->prepare("UPDATE acc_cases SET state = 'closed', snapshot = '' WHERE user_id = ? AND state IN ('open', 'undoing')")->execute([$uid]);
    $db->prepare("UPDATE acc_changes SET token_hash = '', token_expires = 0 WHERE user_id = ?")->execute([$uid]);
}

/**
 * Server oder Verwaltung setzt Passwort bzw. 2FA neu: läuft ein Vorgang, erst alle Zugänge seit seinem Beginn beenden (ks_close danach nimmt
 * den Link weg). → Sätze für die Anzeige, '' = nichts offen
 */
function ks_rescue(int $uid): string {
    $cases = ks_open_cases($uid);
    if (!$cases) return '';
    $since = (int)$cases[0]['created'];
    $kinds = [];
    foreach (ks_events($uid) as $e) foreach (explode(',', (string)$e['kind']) as $k) $kinds[$k] = true;
    $bad = ks_end_access($uid, $since);
    return 'Seit ' . date('d.m.Y H:i', $since) . ' gab es Änderungen an diesem Konto (' . ks_kinds_text(implode(',', array_keys($kinds))) . '). Entzogen: alle Anmeldungen, verbundene Apps, Apps und Uhr, Admin-App, Claude-Konnektoren, App-Passwörter, Web-Push, offene Passwort-Links und seitdem erstellte API-Schlüssel' . ($bad ? ' – AUSSER: ' . ks_bad_text($bad) : '') . '. Die Änderungen selbst bleiben – bitte E-Mail und Verknüpfungen prüfen.';
}

function ks_record(int $uid, array $before, bool $link = true): void {
    $after = ks_state($uid);
    if ($after === null) return;
    $kinds = ks_diff($before, $after);
    if (!$kinds) return;
    ks_purge();
    $db = site_db();
    $now = ks_now();
    if (in_array('email', $kinds, true)) {
        // die alte Adresse bleibt 72 h für Passwort-Links gültig (eine noch ältere offene wird nie überschrieben); die neue bekommt erst nach
        // 24 h welche, außer der Wechsel wurde mit Passwort bzw. reifem Faktor bestätigt
        $keep = (int)$before['u']['email_old_until'] > $now;
        $db->prepare('UPDATE users SET email_old = ?, email_old_verified = ?, email_old_until = ?, email_hold_until = ? WHERE id = ?')
           ->execute([$keep ? $before['u']['email_old'] : $before['u']['email'], $keep ? (int)$before['u']['email_old_verified'] : (int)$before['u']['email_verified'],
                      $keep ? (int)$before['u']['email_old_until'] : $now + KS_UNDO, empty($GLOBALS['__ks_confirmed']) ? $now + KS_RIPE : 0, $uid]);
    }
    ks_note($uid, $kinds, $before, $link);
}

/** Ein neuer dauerhafter Zugang ($kind: access_api|access_mail|access_mcp|access_admin) – gemeldet wie eine Änderung, nie mit seinem Inhalt */
function ks_access(int $uid, string $kind): void {
    try {
        $state = ks_state($uid);
        if ($state === null) return;
        ks_purge();
        ks_note($uid, [$kind], $state, true);
    } catch (Throwable $e) { error_log('kontoschutz (Zugang): ' . $e->getMessage()); }
}

/** Änderung in den offenen Vorgang eintragen und melden. $link = false (Eingriff der Verwaltung): nur melden, kein Vorgang */
function ks_note(int $uid, array $kinds, array $before, bool $link): void {
    $db = site_db();
    $now = ks_now();
    $caseId = 0;
    $snap = $before;
    $token = '';
    if ($link) {
        try {
            $cases = ks_open_cases($uid);
            $last = $cases ? end($cases) : null;
            // ein Vorgang verlängert sich mit jeder Änderung, aber nie über 14 Tage; reicht die Zeit nicht mehr für 72 h, beginnt ein neuer
            if ($last && (int)$last['created'] + KS_MAX_AGE >= $now + KS_UNDO) {
                $caseId = (int)$last['id'];
                $db->prepare('UPDATE acc_cases SET expires = ? WHERE id = ?')->execute([$now + KS_UNDO, $caseId]);   // nur verlängern
                $db->prepare("UPDATE acc_changes SET token_expires = ? WHERE case_id = ? AND token_hash <> ''")->execute([$now + KS_UNDO, $caseId]);
            } else {
                $db->prepare("INSERT INTO acc_cases (user_id, created, expires, state, snapshot) VALUES (?, ?, ?, 'open', ?)")
                   ->execute([$uid, $now, $now + KS_UNDO, crypto_encrypt('konto-undo', $before)]);
                $caseId = (int)$db->lastInsertId();
            }
            $first = ks_open_cases($uid)[0] ?? null;
            $snap = ($first ? crypto_decrypt('konto-undo', (string)$first['snapshot']) : null) ?: $before;
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        } catch (CryptoUnavailable $e) {   // ohne Verschlüsselung kein Rückgängig-Vorgang – benachrichtigt wird trotzdem
            error_log('kontoschutz: ' . $e->getMessage());
            $caseId = 0; $snap = $before; $token = '';
        }
    }
    // E-Mail-Kontingent je Art (vor dem Eintragen gezählt): 'normal', 'last' (die letzte der Art, mit Hinweis) oder 'none'
    $n = $db->prepare('SELECT kind FROM acc_changes WHERE user_id = ? AND created > ?');
    $n->execute([$uid, $now - 86400]);
    $seen = $n->fetchAll(PDO::FETCH_COLUMN);
    $group = fn(string $k): string => KS_MAIL_GROUP[$k] ?? 'sonstiges';
    $used = [];
    foreach ($seen as $row) foreach (array_unique(array_map($group, explode(',', (string)$row))) as $g) $used[$g] = ($used[$g] ?? 0) + 1;
    $least = min(array_map(fn($k) => $used[$group($k)] ?? 0, $kinds));
    $mail = $least >= KS_MAILS_MAX ? 'none' : ($least === KS_MAILS_MAX - 1 ? 'last' : 'normal');
    $same = count(array_keys($seen, implode(',', $kinds), true)) + 1;   // so oft genau diese Änderung in 24 h (fürs Postfach)
    $db->prepare('INSERT INTO acc_changes (case_id, user_id, kind, created, device, token_hash, token_expires) VALUES (?, ?, ?, ?, ?, ?, ?)')
       ->execute([$caseId, $uid, implode(',', $kinds), $now, mb_substr(ks_device(), 0, 80), $token !== '' ? hash('sha256', $token) : '', $token !== '' ? $now + KS_UNDO : 0]);
    $u = user_load($uid);
    if (!$u) return;
    audit('Konto geändert', ks_kinds_text(implode(',', $kinds)), 'security', $u);
    ks_notify($u, $kinds, $token, (string)$snap['u']['email'], (string)$before['u']['email'], $mail, $same);
}

/** Mail-Domains, die die Webseite kennt: internes Postfach, Mail- und Zweit-Domain und die Domains schon vergebener Postfächer */
function ks_mail_domains(): array {
    require_once __DIR__ . '/inbox.php';
    $own = [inbox_domain(), mail_domain(), webauthn_alt_domain()];   // nur Server-Konfiguration – nie aus einer Sitzung änderbar
    try {
        foreach (site_db()->query('SELECT address FROM mailcow_box')->fetchAll(PDO::FETCH_COLUMN) as $a) $own[] = strtolower((string)substr((string)strrchr((string)$a, '@'), 1));
    } catch (Throwable $e) { /* Mailcow nie eingerichtet */ }
    try {   // GhostMail-Anträge: nur wirklich in Mailcow angelegte Postfächer
        foreach (site_db()->query('SELECT dom FROM mailreg_requests WHERE mc_state > 0')->fetchAll(PDO::FETCH_COLUMN) as $d) $own[] = strtolower((string)$d);
    } catch (Throwable $e) { /* GhostMail nie benutzt */ }
    return array_values(array_unique(array_filter($own)));
}
/**
 * Liegt die Adresse bei GhostNode selbst? Dann könnte dieselbe Sitzung sie lesen – dorthin geht nie ein Link.
 * Bekannte Grenze: nur Domains, die die Webseite selbst kennt (ohne Netzwerkabfrage). Eine dem Mailserver von Hand hinzugefügte Domain oder
 * eine Weiterleitung von außen in ein GhostNode-Postfach wird wie eine externe Adresse behandelt.
 */
function ks_own_mailbox(string $mail): bool {
    $dom = strtolower(trim((string)substr((string)strrchr($mail, '@'), 1), " \t\r\n>."));
    if ($dom === '') return false;
    $own = ks_mail_domains();
    foreach ($own as $d) {
        if ($d === '') continue;
        $base = preg_replace('/^post\./', '', $d);
        if ($dom === $d || $dom === $base || str_ends_with($dom, '.' . $base)) return true;
    }
    return false;
}

/** Adresse des Rückgängig-Links ('' wenn die Adresse der Webseite nicht eindeutig ist) */
function ks_link(string $token): string {
    require_once __DIR__ . '/pwlink.php';
    try { return pwl_base() . '/konto-zurueck.php#t=' . $token; } catch (Throwable $e) { return ''; }
}
/** → true, wenn die E-Mail wirklich angenommen wurde */
function ks_mail(string $to, string $subject, string $text): bool {
    require_once __DIR__ . '/pwlink.php';
    if (trim($to) === '') return false;
    try { return (bool)($GLOBALS['__ks_mail'] ?? 'pwl_mail_default')(trim($to), 'GhostNode: ' . $subject, $text); } catch (Throwable $e) { error_log('kontoschutz (Mail): ' . $e->getMessage()); return false; }
}

/** Meldung an die ursprüngliche Adresse (mit Link), an die zuletzt gültige (ohne) und ins Postfach (nicht löschbar, solange offen) */
function ks_notify(array $u, array $kinds, string $token, string $origMail, string $prevMail, string $mail = 'normal', int $same = 1): void {
    $subject = 'Änderung an deinem Konto';
    $head = 'An deinem GhostNode-Konto „' . $u['username'] . '“ wurde etwas geändert.' . "\n\n"
        . 'Was: ' . ks_kinds_text(implode(',', $kinds)) . "\n"
        . 'Wann: ' . date('d.m.Y H:i', ks_now()) . " Uhr\n"
        . 'Gerät: ' . ks_device() . "\n\n";
    // der Link geht nur per E-Mail nach außen – nie ins Postfach und nie an eine Adresse, die bei GhostNode selbst liegt
    $url = $token !== '' && trim($origMail) !== '' && !ks_own_mailbox($origMail) ? ks_link($token) : '';
    $server = function_exists('roles_is_real_owner') && roles_is_real_owner($u)
        ? 'Als Besitzerin kannst du auch auf dem Server „ghostnode login wiederherstellen ' . $u['username'] . "“ ausführen.\n" : '';
    $ask = "Warst du das nicht? Dann gib sofort einem Admin Bescheid.\n" . $server;
    $sent = false;   // ging wirklich eine E-Mail mit Link raus?
    if ($mail !== 'none') {
        $msubject = $mail === 'last' ? 'Weitere Änderungen – bitte prüfen' : $subject;
        $mhead = $mail === 'last' ? "Es gibt viele Änderungen dieser Art – bitte prüfe dein Konto. In den nächsten 24 Stunden kommen dazu keine weiteren E-Mails, nur Meldungen im Postfach.\n\n" . $head : $head;
        $ok = ks_mail($origMail, $msubject, $mhead . ($url !== ''
            ? "Warst du das nicht? Dann öffne diesen Link (72 Stunden gültig, nur einmal). Er stellt den vorherigen Stand wieder her und meldet alle Geräte ab:\n" . $url . "\n" . $server
            : $ask));
        $sent = $ok && $url !== '';
        if (strcasecmp(trim($prevMail), trim($origMail)) !== 0) ks_mail($prevMail, $msubject, $mhead . $ask);
    }
    $where = ($sent ? "Der Link zum Zurückstellen ging an deine E-Mail-Adresse; ohne E-Mail hilft ein Admin.\n" : "Ein Admin kann helfen.\n") . $server;
    $more = $same > 1 ? "So eine Änderung gab es in den letzten 24 Stunden " . $same . "-mal.\n\n" : '';
    try { ks_inbox((int)$u['id'], $subject . ($same > 1 ? ' (' . $same . '×)' : ''), $head . $more . "Warst du das nicht? " . $where, 'ks-' . implode(',', $kinds)); } catch (Throwable $e) { error_log('kontoschutz (Postfach): ' . $e->getMessage()); }
}
/**
 * direkt ins eigene Postfach (ohne Regeln/Filter), nicht löschbar bis zum Ablauf des Links. Gleichartige Meldungen ($key) eines Tages werden
 * hochgezählt: die vorhandene kommt wieder ungelesen nach oben in den Posteingang – nie still.
 */
function ks_inbox(int $uid, string $subject, string $text, string $key = ''): void {
    require_once __DIR__ . '/inbox.php';
    $from = 'noreply@' . inbox_domain();
    $db = site_db();
    $old = 0;
    if ($key !== '') {
        $st = $db->prepare('SELECT id FROM inbox_mail WHERE user_id = ? AND message_id = ? AND locked_until > ? AND received > ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1');
        $st->execute([$uid, $key, ks_now(), ks_now() - 86400]);
        $old = (int)$st->fetchColumn();
        $st->closeCursor();
    }
    if ($old) {
        $db->prepare('UPDATE inbox_mail SET subject = ?, body_text = ?, received = ?, size = ?, locked_until = ?, read_at = NULL, trashed_at = NULL, spam = 0, folder_id = NULL WHERE id = ?')
           ->execute([$subject, $text, ks_now(), strlen($text), ks_now() + KS_UNDO, $old]);
    } else {
        $db->prepare('INSERT INTO inbox_mail (user_id, from_addr, from_name, subject, body_text, received, size, rcpt, message_id, locked_until) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$uid, $from, 'GhostNode Konto', $subject, $text, ks_now(), strlen($text), inbox_address($uid), $key, ks_now() + KS_UNDO]);
    }
    inbox_push($uid, ['from_name' => 'GhostNode Konto', 'from_addr' => $from, 'subject' => $subject], ks_now());
}

// ---------------------------------------------------------------- Zurückstellen

/** Konto zum Link (unbekannt / abgelaufen / benutzt → 0, immer gleich) */
function ks_token_uid(string $token): int {
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) return 0;
    $st = site_db()->prepare("SELECT c.user_id FROM acc_changes c JOIN acc_cases k ON k.id = c.case_id
                              WHERE c.token_hash = ? AND c.token_expires > ? AND k.state = 'open' AND k.expires > ?");
    $st->execute([hash('sha256', $token), ks_now(), ks_now()]);
    $uid = (int)$st->fetchColumn();
    $st->closeCursor();
    return $uid;
}

/**
 * Auf den Stand vor der ersten offenen Änderung zurückstellen und alle Zugänge beenden. false = nichts Offenes (oder ein gleichzeitiger
 * Aufruf war schneller).
 */
function ks_restore(int $uid, string $how, string &$note = ''): bool {
    $note = '';
    $cases = ks_open_cases($uid);
    if (!$cases) return false;
    $db = site_db();
    $first = $cases[0];
    $claim = $db->prepare("UPDATE acc_cases SET state = 'undoing' WHERE id = ? AND state = 'open'");
    $claim->execute([(int)$first['id']]);
    if ($claim->rowCount() !== 1) return false;
    $reopen = fn() => $db->prepare("UPDATE acc_cases SET state = 'open' WHERE id = ? AND state = 'undoing'")->execute([(int)$first['id']]);
    $snap = crypto_decrypt('konto-undo', (string)$first['snapshot']);
    if (!is_array($snap)) { $reopen(); throw new RuntimeException('Der gesicherte Stand ist nicht lesbar.'); }
    $st = $db->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$uid]);
    $mailBefore = (string)$st->fetchColumn();
    $st->closeCursor();
    try {
        ks_end_access($uid, (int)$first['created']);   // zuerst abmelden, damit keine Sitzung dazwischenschreibt
        $db->beginTransaction();
        $note = ks_apply($uid, $snap);
        $db->prepare("UPDATE acc_cases SET state = 'undone', snapshot = '' WHERE user_id = ? AND state IN ('open', 'undoing')")->execute([$uid]);
        $db->prepare("UPDATE acc_changes SET token_hash = '', token_expires = 0 WHERE user_id = ?")->execute([$uid]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $reopen();
        throw $e;
    }
    $bad = ks_end_access($uid, (int)$first['created']);
    if ($bad) $note = trim($note . ' ' . ucfirst(ks_bad_text($bad)) . '.');
    $u = user_load($uid);
    if ($u) {
        auth_account_clear((string)$u['username']);
        auth_2fa_clear($uid);
        audit('Konto zurückgestellt', $how . ' · Stand vom ' . date('d.m.Y H:i', (int)$first['created']) . ' · alle Geräte abgemeldet', 'security', $u);
        $text = 'Dein Konto wurde auf den Stand vom ' . date('d.m.Y H:i', (int)$first['created']) . " Uhr zurückgestellt und alle Geräte wurden abgemeldet.\n"
              . "Melde dich mit deinem bisherigen Passwort und zweiten Faktor an und ändere danach dein Passwort.\n" . ($note !== '' ? $note . "\n" : '');
        ks_mail((string)($u['email'] ?? ''), 'Konto zurückgestellt', $text);
        if (strcasecmp(trim($mailBefore), trim((string)($u['email'] ?? ''))) !== 0) {   // auch die Adresse von unmittelbar davor erfährt es
            ks_mail($mailBefore, 'Konto zurückgestellt', 'Das GhostNode-Konto, für das diese Adresse eingetragen war, wurde über „Das war ich nicht“ bzw. vom Server zurückgestellt.' . "\n"
                . "Wenn du das nicht wolltest, wende dich an einen Admin; wer den Server betreibt, hilft mit „ghostnode login“.\n");
        }
        try { ks_inbox($uid, 'Konto zurückgestellt', $text); } catch (Throwable $e) { error_log('kontoschutz (Postfach): ' . $e->getMessage()); }
    }
    return true;
}

/** Stand zurückschreiben → Hinweis, falls etwas nicht zurückgestellt werden konnte ('' = alles) */
function ks_apply(int $uid, array $snap): string {
    $db = site_db();
    $u = $snap['u'];
    $note = '';
    $st = $db->prepare('SELECT username FROM users WHERE id = ?');
    $st->execute([$uid]);
    $curName = (string)$st->fetchColumn();
    $st->closeCursor();
    if ((string)$u['username'] !== $curName) {
        $d = $db->prepare('SELECT COUNT(*) FROM users WHERE username = ? COLLATE NOCASE AND id <> ?');
        $d->execute([$u['username'], $uid]);
        if ((int)$d->fetchColumn() > 0 || (empty($snap['su']) && roles_su_name_blocked((string)$u['username'], $uid)) || auth_username_sperrfrist((string)$u['username'])) {
            $note = 'Der frühere Benutzername „' . $u['username'] . '“ ist inzwischen vergeben – der Name bleibt „' . $curName . '“. Bitte einen Admin fragen.';
            unset($u['username']);
        } else {
            try { require_once __DIR__ . '/inbox.php'; inbox_alias_on_rename($uid, $curName, (string)$u['username']); } catch (Throwable $e) { /* ohne Postfach */ }
        }
    }
    $now = $db->prepare('SELECT totp_recovery FROM users WHERE id = ?');
    $now->execute([$uid]);
    $cur = ks_codes(['totp_recovery' => (string)$now->fetchColumn()]);
    $now->closeCursor();
    if ($cur && !array_diff($cur, ks_codes($u))) $u['totp_recovery'] = json_encode(array_values($cur));   // nur verbraucht → bleibt verbraucht
    if ((string)$u['discord_id'] !== '') {
        $d = $db->prepare('SELECT COUNT(*) FROM users WHERE discord_id = ? AND id <> ?');
        $d->execute([$u['discord_id'], $uid]);
        if ((int)$d->fetchColumn() > 0) $u['discord_id'] = $u['discord_name'] = $u['discord_avatar'] = '';
    }
    $set = []; $val = [];
    foreach (KS_USER_COLS as $c) if (array_key_exists($c, $u)) { $set[] = "$c = ?"; $val[] = $u[$c]; }
    $val[] = $uid;
    $db->prepare('UPDATE users SET ' . implode(', ', $set) . ', session_version = session_version + 1, must_change_pw = 0 WHERE id = ?')->execute($val);
    $signs = $db->prepare('SELECT cred_hash, sign_count FROM webauthn_credentials WHERE user_id = ?');
    $signs->execute([$uid]);
    $count = array_column($signs->fetchAll(PDO::FETCH_ASSOC), 'sign_count', 'cred_hash');
    $db->prepare('DELETE FROM webauthn_credentials WHERE user_id = ?')->execute([$uid]);
    $ins = function (string $table, array $row) use ($db): void {
        $cols = array_keys($row);
        $db->prepare('INSERT OR IGNORE INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));
    };
    foreach ($snap['keys'] as $k) {
        $other = $db->prepare('SELECT COUNT(*) FROM webauthn_credentials WHERE id = ?');
        $other->execute([(int)$k['id']]);
        if ((int)$other->fetchColumn() > 0) unset($k['id']);
        $k['user_id'] = $uid;
        $k['sign_count'] = max((int)$k['sign_count'], (int)($count[$k['cred_hash']] ?? 0));
        $ins('webauthn_credentials', $k);
    }
    $db->prepare('DELETE FROM tg_links WHERE user_id = ?')->execute([$uid]);
    foreach ($snap['tg'] as $t) $ins('tg_links', $t);
    return $note;
}

/** Satz zu Zugängen, die sich gerade nicht entziehen ließen (nie „alles entzogen“ behaupten, wenn etwas scheiterte) */
function ks_bad_text(array $bad): string {
    return implode(', ', $bad) . ' ließen sich gerade nicht entziehen – bitte von Hand prüfen und noch einmal versuchen';
}

/**
 * Alle Sitzungen und Zugänge des Kontos beenden: Webseite, Apps, Uhr, Admin-App, Konnektoren, API-Schlüssel seit $since.
 * Ein Fehler hält die übrigen nicht auf. → Namen der Zugänge, die nicht entzogen werden konnten ([] = alle). Fehlt die Tabelle eines nie
 * benutzten Moduls, gibt es dort nichts zu entziehen.
 */
function ks_end_access(int $uid, int $since): array {
    user_bump_sessions($uid);
    $bad = [];
    $try = function (string $name, string $file, callable $f) use (&$bad): void {
        try { if ($file !== '') require_once __DIR__ . '/' . $file; $f(); }
        catch (Throwable $e) {
            if ($e instanceof PDOException && ((string)$e->getCode() === '42S02' || stripos($e->getMessage(), 'no such table') !== false)) return;
            $bad[] = $name;
            error_log('kontoschutz (' . $name . '): ' . get_class($e) . ' ' . $e->getMessage());
        }
    };
    $try('verbundene Apps', 'oauth.php', function () use ($uid) { oa_revoke_grants($uid); site_db()->prepare('DELETE FROM oauth_codes WHERE user_id = ?')->execute([$uid]); });   // auch noch nicht eingelöste Codes
    $try('Claude-Konnektoren', 'mcpconn.php', fn() => mcc_revoke_user($uid));
    $try('Sprach-Zugänge', 'voice.php', fn() => vo_tokens_revoke_open($uid));
    $try('Sprache im Browser', 'voiceweb.php', fn() => vw_tokens_revoke_open($uid));
    $try('GhostID-Anmeldungen der App', 'vrchat.php', fn() => vrc_nexus_revoke_gn($uid));
    $try('Uhr', 'watchpet.php', fn() => wp_revoke_user($uid));
    $try('Admin-App', 'admindev.php', fn() => adm_revoke_user($uid, 'Konto zurückgestellt'));
    $try('VRC-Nexus-Geräte', 'nexus_client.php', function () use ($uid) { foreach (nc_tokens($uid) as $t) nc_token_revoke($uid, (int)$t['id']); });
    $try('App-Passwörter', 'mailprog.php', fn() => mp_pw_revoke_all($uid));
    $try('API-Schlüssel', 'webapi.php', function () use ($uid, $since) { wa_schema(); site_db()->prepare('DELETE FROM api_keys WHERE user_id = ? AND created >= ?')->execute([$uid, $since - 60]); });
    $try('Web-Push', '', function () use ($uid) { site_db()->prepare('DELETE FROM push_subs WHERE user_id = ?')->execute([$uid]); });
    $try('GhostPush-Geräte', 'ghostpush.php', fn() => gpush_revoke_user($uid));
    $try('offene Passwort-Links', '', function () use ($uid) { site_db()->prepare('UPDATE pw_links SET revoked = 1 WHERE user_id = ? AND used_at = 0')->execute([$uid]); });
    return $bad;
}

/** Export „Meine Daten“: die noch offenen Änderungen (nie den gesicherten Stand oder Link-Hashes) */
function ks_export(int $uid): array {
    return array_map(fn($e) => ['what' => ks_kinds_text((string)$e['kind']), 'at' => date('c', (int)$e['created']), 'device' => (string)$e['device']], ks_events($uid));
}
