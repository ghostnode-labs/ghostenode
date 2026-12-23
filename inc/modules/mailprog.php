<?php
declare(strict_types=1);
/**
 * 📱 Mail-Programme (9.6) – IMAP/POP3/SMTP für Thunderbird, Outlook, Handy und der Webmailer (Roundcube, mail.<domain>).
 * Der Server-Teil steht in server/ghostnode-root.sh (Blöcke „gn-mailprog“ und „gn-webmail“): Dovecot (Maildir unter /var/vmail),
 * Postfix-Submission (587/465) und Roundcube. Diese Datei ist die Seite der Webseite:
 *
 *   • App-Passwörter   Mail-Programme melden sich NIE mit dem Webseiten-Passwort an, sondern mit einem App-Passwort aus dem Postfach
 *                      (24 Zeichen, nur einmal sichtbar, nur als password_hash gespeichert, einzeln widerrufbar, höchstens 10 je Konto).
 *   • Anmeldung        Dovecot fragt über einen kleinen Helfer (2.3: checkpassword-Programm, 2.4: passdb lua) mailauth.php (nur 127.0.0.1 + gemeinsames Geheimnis aus
 *                      /etc/ghostnode/mailprog.env) → mp_auth(). Gebremst (Fehlversuche je Adresse+IP und je IP – nie über alle IPs,
 *                      damit niemand ein fremdes Postfach aussperren kann), protokolliert.
 *   • Rechte           IMAP/POP3/Filter (lesen): jedes aktive Konto mit einem App-Passwort. SMTP (senden): zusätzlich alles, was auch
 *                      das Schreiben im Postfach verlangt (mail_send_denied: Recht mail.send, Konto ≥ 3 Tage, Mailserver an).
 *                      Webmail: Recht mail.webmail (bei jeder Verbindung neu geprüft).
 *   • Herkunft         App-Passwörter gelten nur von außen (nicht von 127.0.0.1 = Webmailer), das Webmail-Sitzungspasswort nur von
 *                      127.0.0.1 – der Helfer nennt immer die Adresse des Mail-Programms (ohne Adresse: abgelehnt, mailauth.php).
 *   • Webmail          Roundcube meldet über „Mit GhostID anmelden“ (OIDC) an. Die Webseite gibt der Dienst-App „roundcube“ im
 *                      userinfo zusätzlich die Mail-Adresse (gn_mail_address) und ein kurzlebiges Sitzungspasswort (gn_mail_pw, 12 h,
 *                      nur als SHA-256 gespeichert) – Roundcube nutzt dafür seine eingebaute Einstellung „oauth_password_claim“.
 *                      Kein Master-Passwort, kein XOAUTH2 nötig: Dovecot prüft auch dieses Passwort über mp_auth().
 *   • Tagesgrenze      Postfix fragt je Empfänger tools/mail-policy.php → mp_policy(): dieselbe Grenze wie im Postfach (MAIL_DAILY_CAP,
 *                      gemeinsam gezählt), Recht mail.send wird bei jeder Mail neu geprüft.
 *   • Einrichtung      Autoconfig (Thunderbird), Autodiscover (Outlook), .mobileconfig (Apple) – mailconfig.php, ohne Passwörter.
 *
 * Postfächer in Dovecot heißen u<ID>@mailbox.ghostnode.invalid (ID-basiert, bleibt bei Namensänderung gleich); die Anmeldung im
 * Mail-Programm erfolgt mit der vollen eigenen Adresse (<name>@<domain> oder u<ID>@post.<domain>).
 * Studiert (nur Dokumentation, kein fremder Code): Dovecot-Doku (checkpassword, Lua-Authentifizierung, LMTP, Sieve), Postfix-Doku (SMTPD_POLICY_README,
 * SASL_README), Roundcube config/defaults.inc.php (oauth_*), Mozilla „Autoconfiguration file format“, Microsoft „POX Autodiscover“,
 * Apple „Configuration Profile Reference“ (com.apple.mail.managed).
 */
require_once __DIR__ . '/inbox.php';

const MP_LMTP_DOMAIN = 'mailbox.ghostnode.invalid';   // interne Zustell-Domain (RFC 2606: .invalid), von außen nicht erreichbar
const MP_MAX_APP_PW = 10;
const MP_APP_ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';   // 32 Zeichen, ohne l/o/0/1 (Verwechslung beim Abtippen)
const MP_APP_LEN = 24;                // 120 Bit
const MP_SELECTOR_LEN = 6;            // erste Zeichen = Kennung der Zeile (nur eine Hash-Prüfung je Anmeldung)
const MP_WEBMAIL_TTL = 43200;         // 12 h – so lange gilt eine Webmail-Sitzung (danach nahtlos neu über „Mit GhostID anmelden“)
const MP_WEBMAIL_KEEP = 5;            // gleichzeitige Webmail-Sitzungen je Konto
const MP_FAIL_WINDOW = 900;           // 15 min
const MP_FAIL_MAX_LOGIN = 10;         // Fehlversuche je Adresse VON DERSELBEN IP im Fenster (nie über alle IPs: sonst könnte jeder ein fremdes Postfach aussperren)
const MP_FAIL_MAX_IP = 30;            // Fehlversuche je IP (IPv6: je /64) im Fenster, egal für welche Adresse
const MP_SERVICES = ['imap', 'pop3', 'smtp', 'sieve'];
const MP_PORTS = ['imap' => 993, 'pop3' => 995, 'smtp_tls' => 465, 'smtp_starttls' => 587];
const MP_ROUNDCUBE_NAME = 'GhostNode-Webmail';
if (!defined('MP_ENV_FILE')) define('MP_ENV_FILE', '/etc/ghostnode/mailprog.env');

class MailProgError extends RuntimeException {}

// ------------------------------------------------------------------ Zustand
/** Mail-Programme eingeschaltet? (setzt „ghostnode mail programme an“; braucht den öffentlichen Mailserver) */
function mp_enabled(): bool { return setting('mailprog_on', '0') === '1' && mail_enabled(); }
/** Servername für die Mail-Programme (mail.<domain>) */
function mp_host(): string { return mail_enabled() ? 'mail.' . mail_domain() : ''; }
/** Adresse des Webmailers ('' = aus) */
function mp_webmail_url(): string {
    $u = setting('webmail_url', '');
    return mp_enabled() && preg_match('#^https://[a-z0-9.-]{4,200}/?$#', $u) ? rtrim($u, '/') . '/' : '';
}
/** Name des Postfachs in Dovecot */
function mp_mailbox_user(int $uid): string { return 'u' . $uid . '@' . MP_LMTP_DOMAIN; }

/** Einstellungen aus mailprog.env (Format VAR='wert' wie save_kv im Root-Script) – nur die erlaubten Namen */
function mp_env(): array {
    static $cache = [];
    $f = MP_ENV_FILE;
    if (isset($cache[$f])) return $cache[$f];
    $out = [];
    if (@is_readable($f)) foreach ((array)@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        if (preg_match("/^(MP_AUTH_SECRET)='([A-Za-z0-9]{32,128})'$/", (string)$l, $m)) $out[$m[1]] = $m[2];
    }
    return $cache[$f] = $out;
}

// ------------------------------------------------------------------ App-Passwörter
function mp_random_pw(): string {
    $s = '';
    for ($i = 0; $i < MP_APP_LEN; $i++) $s .= MP_APP_ALPHABET[random_int(0, 31)];
    return $s;
}
/** Eingabe aus dem Mail-Programm: Leerzeichen/Bindestriche weg, klein */
function mp_pw_normalize(string $p): string { return strtolower(str_replace([' ', '-', "\t"], '', $p)); }
/** Anzeige in Vierergruppen (leichter abzutippen) */
function mp_pw_format(string $p): string { return implode('-', str_split($p, 4)); }

function mp_account_ok(?array $u): bool { return $u && (int)$u['active'] === 1 && !user_expired($u); }

/** Neues App-Passwort → [ID, Klartext (nur dieses eine Mal)] */
function mp_pw_create(array $u, string $name, ?int $now = null): array {
    $now = $now ?? time();
    if (!mp_enabled()) throw new MailProgError('Mail-Programme sind auf diesem Server nicht eingeschaltet.');
    if (!empty($u['preview'])) throw new MailProgError('Nicht während „Ansicht als Rolle“.');
    $full = isset($u['id']) ? user_load((int)$u['id']) : null;
    if (!mp_account_ok($full)) throw new MailProgError('Dieses Konto ist gesperrt oder abgelaufen.');
    $uid = (int)$full['id'];
    if (count(mp_pw_list($uid)) >= MP_MAX_APP_PW) throw new MailProgError('Höchstens ' . MP_MAX_APP_PW . ' App-Passwörter – bitte erst eines widerrufen.');
    $name = mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/[\x00-\x1f\x7f<>]+/', ' ', mb_scrub($name, 'UTF-8')))), 0, 40);
    if ($name === '') $name = 'Mail-Programm';
    $db = site_db();
    do {
        $pw = mp_random_pw();
        $st = $db->prepare('SELECT COUNT(*) FROM mail_app_pw WHERE selector = ?'); $st->execute([substr($pw, 0, MP_SELECTOR_LEN)]);
        $taken = (int)$st->fetchColumn() > 0; $st->closeCursor();
    } while ($taken);
    $db->prepare("INSERT INTO mail_app_pw (user_id, kind, name, selector, pw_hash, created) VALUES (?, 'app', ?, ?, ?, ?)")
        ->execute([$uid, $name, substr($pw, 0, MP_SELECTOR_LEN), password_hash($pw, PASSWORD_DEFAULT), $now]);
    $id = (int)$db->lastInsertId();
    audit('Postfach: App-Passwort erstellt', '„' . $name . '“ (#' . $id . ')', 'security', $full);
    ks_access($uid, 'access_mail');
    return [$id, $pw];
}
/** gültige App-Passwörter eines Kontos (ohne Hash) */
function mp_pw_list(int $uid): array {
    $st = site_db()->prepare("SELECT id, name, selector, created, last_used, last_ip, last_service FROM mail_app_pw WHERE user_id = ? AND kind = 'app' AND revoked_at IS NULL ORDER BY id DESC");
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** widerrufen: Hash wird geleert, die Zeile bleibt als Nachweis */
function mp_pw_revoke(int $uid, int $id, ?int $now = null): bool {
    $st = site_db()->prepare("UPDATE mail_app_pw SET revoked_at = ?, pw_hash = '' WHERE id = ? AND user_id = ? AND kind = 'app' AND revoked_at IS NULL");
    $st->execute([$now ?? time(), $id, $uid]);
    $ok = $st->rowCount() > 0;
    if ($ok) audit('Postfach: App-Passwort widerrufen', '#' . $id, 'security', user_load($uid));
    return $ok;
}
/** alle Zugänge eines Kontos beenden (App-Passwörter + Webmail-Sitzungen) – z. B. bei Sperre oder Passwort-Diebstahl */
function mp_pw_revoke_all(int $uid, ?int $now = null): int {
    $st = site_db()->prepare("UPDATE mail_app_pw SET revoked_at = ?, pw_hash = '' WHERE user_id = ? AND revoked_at IS NULL");
    $st->execute([$now ?? time(), $uid]);
    return $st->rowCount();
}

// ------------------------------------------------------------------ Webmail (Roundcube über „Mit GhostID anmelden“)
/** Sitzungspasswort für Roundcube (Klartext nur in der Antwort an Roundcube; gespeichert als SHA-256 – 192 Bit Zufall, 12 h gültig) */
function mp_webmail_pw(array $u, ?int $now = null): string {
    $now = $now ?? time();
    $full = isset($u['id']) ? user_load((int)$u['id']) : null;
    if (!mp_enabled() || !mp_account_ok($full) || !in_array('mail.webmail', (array)$full['permissions'], true)) throw new MailProgError('Kein Zugang zum Webmailer.');
    $uid = (int)$full['id'];
    $db = site_db();
    $db->prepare("DELETE FROM mail_app_pw WHERE kind = 'webmail' AND (expires < ? OR revoked_at IS NOT NULL)")->execute([$now]);
    $st = $db->prepare("SELECT id FROM mail_app_pw WHERE user_id = ? AND kind = 'webmail' ORDER BY id DESC"); $st->execute([$uid]);
    foreach (array_slice($st->fetchAll(PDO::FETCH_COLUMN), MP_WEBMAIL_KEEP - 1) as $old) $db->prepare('DELETE FROM mail_app_pw WHERE id = ?')->execute([(int)$old]);
    $pw = 'gnw' . bin2hex(random_bytes(24));
    $db->prepare("INSERT INTO mail_app_pw (user_id, kind, name, selector, pw_hash, created, expires) VALUES (?, 'webmail', 'Webmail', ?, ?, ?, ?)")
        ->execute([$uid, substr($pw, 3, 12), 'sha256:' . hash('sha256', $pw), $now, $now + MP_WEBMAIL_TTL]);
    audit('Webmail: angemeldet', 'Sitzung bis ' . date('d.m.Y H:i', $now + MP_WEBMAIL_TTL), 'info', $full);
    return $pw;
}
/** Gehört dieses Zugriffs-Token (api_keys-Zeile) zur Dienst-App „roundcube“? */
function mp_is_roundcube_key(array $key): bool {
    $cid = setting('roundcube_oidc_client', '');
    if ($cid === '' || empty($key['id'])) return false;
    $st = site_db()->prepare('SELECT a.client_id, a.user_id FROM oauth_grants g JOIN oauth_apps a ON a.id = g.app_id WHERE g.key_id = ?');
    $st->execute([(int)$key['id']]);
    $a = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $a && (int)$a['user_id'] === 0 && hash_equals($cid, (string)$a['client_id']);
}
/** Zusatz für /oauth/userinfo – nur für die Dienst-App „roundcube“: Mail-Adresse + Sitzungspasswort. Sonst leer. */
function mp_userinfo_extra(array $key, array $user): array {
    try {
        if (!mp_is_roundcube_key($key)) return [];
        $full = user_load((int)$user['id']);
        if (!$full) return [];
        return ['gn_mail_address' => inbox_user_address($full), 'gn_mail_pw' => mp_webmail_pw($full)];
    } catch (Throwable $e) { return []; }
}

// ------------------------------------------------------------------ Anmeldung der Mail-Programme (Dovecot → mailauth.php)
/** Anmeldename (volle eigene Adresse) → Konto-ID oder 0. Keine Sammeladressen, kein „+zusatz“, nur genau ein Konto. */
function mp_login_uid(string $login, ?int $now = null): int {
    $a = strtolower(trim($login));
    if (strlen($a) > 254 || !preg_match('/^([a-z0-9._-]{1,64})@([a-z0-9.-]{4,200})$/', $a, $m)) return 0;
    if ($m[2] === MP_LMTP_DOMAIN) return 0;   // der interne Name ist kein Anmeldename
    if ($m[2] === inbox_domain() ? !preg_match('/^u[1-9]\d{0,9}$/', $m[1]) : in_array($m[1], MAIL_RESERVED, true)) return 0;
    $ids = inbox_resolve($a, $now);
    return count($ids) === 1 && (int)$ids[0] > 0 ? (int)$ids[0] : 0;   // nie ein Team-Postfach
}
function mp_fail_count(string $k, int $now): int {
    $st = site_db()->prepare('SELECT COUNT(*) FROM mail_auth_fail WHERE k = ? AND t > ?');
    $st->execute([$k, $now - MP_FAIL_WINDOW]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
function mp_ip_clean(string $ip): string { return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : ''; }
function mp_ip_local(string $ip): bool { return $ip === '' || $ip === '127.0.0.1' || $ip === '::1'; }
/** Schlüssel einer IP für die Bremse: IPv4 ganz, IPv6 nur das /64-Netz (ein Anschluss hat dort beliebig viele Adressen) */
function mp_ip_key(string $ip): string {
    $b = @inet_pton($ip);
    return is_string($b) && strlen($b) === 16 ? bin2hex(substr($b, 0, 8)) . '::/64' : $ip;
}

/**
 * Prüft Anmeldename + Passwort eines Mail-Programms. → ['ok' => bool, 'user' => Postfach-Name, 'uid' => ID, 'why' => Kurzgrund]
 * Antwortet nach außen immer nur „ja/nein“ – der Grund steht im Protokoll. Das Webseiten-Passwort wird hier nie geprüft.
 */
function mp_auth(string $login, string $pass, string $service, string $ip = '', ?int $now = null): array {
    $now = $now ?? time();
    $no = fn(string $why) => ['ok' => false, 'user' => '', 'uid' => 0, 'why' => $why];
    $service = strtolower($service);
    $ip = mp_ip_clean($ip);
    $login = strtolower(trim($login));
    if (!in_array($service, MP_SERVICES, true)) return $no('dienst');
    if (!mp_enabled()) return $no('aus');
    $db = site_db();
    // Bremse nur für Verbindungen von außen: je (Adresse + IP) und je IP. Vom Server selbst (Webmailer) bremst Roundcube (login_rate_limit);
    // dort gelten ohnehin nur 192-Bit-Sitzungspasswörter, App-Passwörter werden vor jeder Hash-Prüfung abgelehnt.
    $remote = !mp_ip_local($ip);
    $ki = $remote ? 'i:' . mp_ip_key($ip) : ''; $kl = 'p:' . hash('sha256', $login . '|' . ($remote ? mp_ip_key($ip) : 'lokal'));
    if ($remote && (mp_fail_count($kl, $now) >= MP_FAIL_MAX_LOGIN || mp_fail_count($ki, $now) >= MP_FAIL_MAX_IP)) return $no('bremse');
    $fail = function (string $why, ?array $u = null) use ($db, $kl, $ki, $now, $login, $service, $ip, $no) {
        $db->prepare('INSERT INTO mail_auth_fail (k, t) VALUES (?, ?)')->execute([$kl, $now]);
        if ($ki !== '') $db->prepare('INSERT INTO mail_auth_fail (k, t) VALUES (?, ?)')->execute([$ki, $now]);
        if (random_int(1, 50) === 1) $db->prepare('DELETE FROM mail_auth_fail WHERE t < ?')->execute([$now - 86400]);
        $n = mp_fail_count($kl, $now);
        if ($n <= 3 || $n === MP_FAIL_MAX_LOGIN) {
            audit('Mail-Programm: Anmeldung abgelehnt', mb_substr($login, 0, 120) . ' · ' . $service . ($ip !== '' ? ' · ' . $ip : '') . ' · ' . $why . ($n === MP_FAIL_MAX_LOGIN ? ' · für ' . (MP_FAIL_WINDOW / 60) . ' min gebremst' : ''),
                'warn', $u ?? ['id' => null, 'username' => 'mail-programm']);
        }
        return $no($why);
    };
    $pw = mp_pw_normalize($pass);
    if (preg_match('/^gnw[0-9a-f]{48}$/', $pw)) { $kind = 'webmail'; $sel = substr($pw, 3, 12); }
    elseif (strlen($pw) === MP_APP_LEN && strspn($pw, MP_APP_ALPHABET) === MP_APP_LEN) { $kind = 'app'; $sel = substr($pw, 0, MP_SELECTOR_LEN); }
    else return $fail('kein App-Passwort');
    // Herkunft: App-Passwörter sind für Mail-Programme von außen, das Sitzungspasswort nur für den Webmailer auf diesem Server (127.0.0.1).
    // So lässt sich das Recht mail.webmail nicht mit einem App-Passwort am Anmeldeformular von Roundcube umgehen – und ein
    // abgefangenes Sitzungspasswort taugt nicht für ein Mail-Programm.
    if ($kind === 'app' && $ip !== '' && mp_ip_local($ip)) return $fail('App-Passwort nicht über den Webmailer');
    if ($kind === 'webmail' && !in_array($ip, ['127.0.0.1', '::1'], true)) return $fail('Sitzungspasswort nur für den Webmailer');
    $uid = mp_login_uid($login, $now);
    if (!$uid) return $fail('unbekannte Adresse');
    $st = $db->prepare('SELECT * FROM mail_app_pw WHERE selector = ? AND user_id = ? AND kind = ? AND revoked_at IS NULL');
    $st->execute([$sel, $uid, $kind]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $hit = null;
    foreach ($rows as $r) {
        $h = (string)$r['pw_hash'];
        $ok = $kind === 'webmail' ? ($h !== '' && hash_equals($h, 'sha256:' . hash('sha256', $pw))) : ($h !== '' && password_verify($pw, $h));
        if ($ok) { $hit = $r; break; }
    }
    if (!$hit) return $fail('falsches Passwort');
    if ($hit['expires'] !== null && (int)$hit['expires'] < $now) return $fail('abgelaufen');
    $u = user_load($uid);
    if (!mp_account_ok($u)) return $fail('Konto gesperrt', $u);
    if ($kind === 'webmail' && !in_array('mail.webmail', (array)$u['permissions'], true)) return $fail('Recht mail.webmail fehlt', $u);
    if ($service === 'smtp' && mail_send_denied($u, $now) !== '') return $fail('Senden nicht erlaubt', $u);
    // Erfolg: „zuletzt benutzt“ höchstens einmal je Minute schreiben; Protokoll bei neuem Gerät/Dienst oder einmal am Tag
    $new = (string)$hit['last_ip'] !== $ip || (string)$hit['last_service'] !== $service || (int)$hit['last_used'] < $now - 86400;
    if ($new || (int)$hit['last_used'] < $now - 60) $db->prepare('UPDATE mail_app_pw SET last_used = ?, last_ip = ?, last_service = ? WHERE id = ?')->execute([$now, $ip, $service, (int)$hit['id']]);
    if ($new && $kind === 'app') audit('Mail-Programm: angemeldet', '„' . $hit['name'] . '“ (#' . (int)$hit['id'] . ') · ' . $service . ($ip !== '' ? ' · ' . $ip : ''), 'info', $u);
    return ['ok' => true, 'user' => mp_mailbox_user($uid), 'uid' => $uid, 'why' => ''];
}
/** Anfrage des Helfers gültig? (nur vom Server selbst + gemeinsames Geheimnis) */
function mp_helper_ok(string $remote, string $secret): bool {
    $want = (string)(mp_env()['MP_AUTH_SECRET'] ?? '');
    return in_array($remote, ['127.0.0.1', '::1'], true) && strlen($want) >= 32 && hash_equals(hash('sha256', $want), hash('sha256', $secret));
}

// ------------------------------------------------------------------ Senden über SMTP: Tagesgrenze (Postfix-Policy)
/** Empfänger über SMTP in den letzten 24 Stunden */
function mp_submit_today(int $uid, ?int $now = null): int {
    $st = site_db()->prepare('SELECT COALESCE(SUM(rcpt_count), 0) FROM mail_submit_log WHERE user_id = ? AND sent_at > ?');
    $st->execute([$uid, ($now ?? time()) - 86400]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
/**
 * Antwort an Postfix (check_policy_service, je Empfänger): „DUNNO“ = weiter, sonst „REJECT …“ (nur ASCII).
 * Zählt jeden angenommenen Empfänger; Grenze gemeinsam mit dem Schreiben im Postfach (MAIL_DAILY_CAP).
 */
function mp_policy(array $a, ?int $now = null): string {
    $now = $now ?? time();
    if (($a['request'] ?? '') !== 'smtpd_access_policy') return 'DUNNO';
    if (($a['protocol_state'] ?? '') !== 'RCPT') return 'DUNNO';
    if (!preg_match('/^u([1-9]\d{0,9})@' . preg_quote(MP_LMTP_DOMAIN, '/') . '$/', (string)($a['sasl_username'] ?? ''), $m)) return 'REJECT 5.7.1 Anmeldung noetig';
    $uid = (int)$m[1];
    $u = user_load($uid);
    if (!mp_enabled() || !mp_account_ok($u) || mail_send_denied($u, $now) !== '') return 'REJECT 5.7.1 Senden ist fuer dieses Konto nicht erlaubt';
    if (!mail_unlimited($u) && mail_sent_today($uid, $now) >= MAIL_DAILY_CAP) return 'REJECT 5.7.1 Tagesgrenze erreicht (hoechstens ' . MAIL_DAILY_CAP . ' Empfaenger in 24 Stunden)';
    $db = site_db();
    $db->prepare('INSERT INTO mail_submit_log (user_id, sent_at, rcpt_count) VALUES (?, ?, 1)')->execute([$uid, $now]);
    if (random_int(1, 100) === 1) $db->prepare('DELETE FROM mail_submit_log WHERE sent_at < ?')->execute([$now - 7 * 86400]);
    return 'DUNNO';
}

// ------------------------------------------------------------------ Listen für das Root-Script (Postfix/Dovecot bekommen nie DB-Zugang)
/**
 * „adresse ids art“ je Zeile: ids = Konto-IDs (Komma), art = m (Hauptadresse des Kontos), p (weitere persönliche Adresse) oder
 * r (Sammeladresse). m und p sind Anmeldename + erlaubter Absender; m ist zusätzlich die Absender-Adresse der Abwesenheitsnotiz.
 * Daraus baut „ghostnode mail sync“ die Zustell-Karte (Kopie nach Dovecot), die Postfach-Liste und die Absender-Karte.
 */
function mp_export(?int $now = null): array {
    $now = $now ?? time();
    $out = []; $main = [];
    foreach (inbox_export_addresses($now) as $addr) {
        $ids = array_values(array_filter(inbox_resolve($addr, $now), fn($x) => $x > 0));   // 📮 Team-Postfächer (< 0) liegen nur in der Webseite, nie in Dovecot
        if (!$ids) continue;
        $kind = 'r';
        if ($uid = mp_login_uid($addr, $now)) {
            if (!array_key_exists($uid, $main)) { $u = user_load($uid); $main[$uid] = $u ? inbox_user_address($u, $now) : ''; }
            $kind = $main[$uid] === $addr ? 'm' : 'p';
        }
        $out[] = $addr . ' ' . implode(',', $ids) . ' ' . $kind;
    }
    return $out;
}

// ------------------------------------------------------------------ Karte „Mail-Programm einrichten“ + automatische Einrichtung
/** Angaben für die Karte im Postfach */
function mp_client_config(array $u): array {
    $perms = (array)($u['permissions'] ?? []);
    return ['on' => mp_enabled(), 'host' => mp_host(), 'address' => inbox_user_address($u), 'ports' => MP_PORTS,
        'can_send' => mail_send_denied($u) === '', 'webmail' => in_array('mail.webmail', $perms, true) ? mp_webmail_url() : ''];
}
function mp_x(string $s): string { return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8'); }
/** gehört die Adresse zu unseren Domains? (nur dann nennen wir sie in einer Antwort) */
function mp_own_address(string $a): string {
    $a = strtolower(trim($a));
    if (strlen($a) > 254 || !preg_match('/^[a-z0-9._+-]{1,64}@([a-z0-9.-]{4,200})$/', $a, $m)) return '';
    return in_array($m[1], [mail_domain(), inbox_domain()], true) ? $a : '';
}
/** Thunderbird & Co.: config-v1.1.xml (für alle gleich, keine persönlichen Daten) */
function mp_autoconfig_xml(string $docUrl = ''): string {
    $h = mp_x(mp_host()); $d = mail_domain();
    $in = fn(string $type, int $port) => '    <incomingServer type="' . $type . '"><hostname>' . $h . '</hostname><port>' . $port . '</port><socketType>SSL</socketType>'
        . '<authentication>password-cleartext</authentication><username>%EMAILADDRESS%</username></incomingServer>' . "\n";
    $out = fn(int $port, string $sock) => '    <outgoingServer type="smtp"><hostname>' . $h . '</hostname><port>' . $port . '</port><socketType>' . $sock . '</socketType>'
        . '<authentication>password-cleartext</authentication><username>%EMAILADDRESS%</username></outgoingServer>' . "\n";
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<clientConfig version="1.1">' . "\n" . '  <emailProvider id="' . mp_x($d) . '">' . "\n"
        . '    <domain>' . mp_x($d) . '</domain>' . "\n" . '    <domain>' . mp_x(inbox_domain()) . '</domain>' . "\n"
        . '    <displayName>GhostNode Mail</displayName>' . "\n" . '    <displayShortName>GhostNode</displayShortName>' . "\n"
        . $in('imap', MP_PORTS['imap']) . $in('pop3', MP_PORTS['pop3']) . $out(MP_PORTS['smtp_tls'], 'SSL') . $out(MP_PORTS['smtp_starttls'], 'STARTTLS')
        . ($docUrl !== '' ? '    <documentation url="' . mp_x($docUrl) . '"><descr lang="de">App-Passwort im Postfach der Webseite erstellen</descr></documentation>' . "\n" : '')
        . '  </emailProvider>' . "\n" . '</clientConfig>' . "\n";
}
/** Outlook (POX Autodiscover): Adresse aus der Anfrage per Muster lesen (kein XML-Parser → keine externen Entitäten) */
function mp_autodiscover_email(string $body): string {
    if (strlen($body) > 8192 || !preg_match('#<EMailAddress>\s*([^<>\s]{3,254})\s*</EMailAddress>#i', $body, $m)) return '';
    return mp_own_address(html_entity_decode($m[1], ENT_XML1 | ENT_QUOTES, 'UTF-8'));
}
function mp_autodiscover_xml(string $email): string {
    $h = mp_x(mp_host());
    $login = $email !== '' ? '<LoginName>' . mp_x($email) . '</LoginName>' : '';
    $p = fn(string $type, int $port, string $enc) => '      <Protocol><Type>' . $type . '</Type><Server>' . $h . '</Server><Port>' . $port . '</Port><DomainRequired>off</DomainRequired>' . $login
        . '<SPA>off</SPA>' . ($enc === 'TLS' ? '<Encryption>TLS</Encryption>' : '<SSL>on</SSL>') . '<AuthRequired>on</AuthRequired>' . ($type === 'SMTP' ? '<UsePOPAuth>off</UsePOPAuth><SMTPLast>off</SMTPLast>' : '') . '</Protocol>' . "\n";
    return '<?xml version="1.0" encoding="utf-8"?>' . "\n" . '<Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/responseschema/2006">' . "\n"
        . '  <Response xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a">' . "\n"
        . '    <Account><AccountType>email</AccountType><Action>settings</Action>' . "\n"
        . $p('IMAP', MP_PORTS['imap'], 'SSL') . $p('POP3', MP_PORTS['pop3'], 'SSL') . $p('SMTP', MP_PORTS['smtp_starttls'], 'TLS')
        . '    </Account>' . "\n" . '  </Response>' . "\n" . '</Autodiscover>' . "\n";
}
/** feste UUID aus einem Text (Profil bleibt beim erneuten Laden dasselbe) */
function mp_uuid(string $seed): string {
    $h = sha1('ghostnode-mail|' . $seed);
    return strtoupper(sprintf('%s-%s-5%s-%x%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), (hexdec($h[16]) & 3) | 8, substr($h, 17, 3), substr($h, 20, 12)));
}
/** Apple (iPhone, iPad, Mac): Konfigurationsprofil mit Servern und Adresse – OHNE Passwort (das App-Passwort tippt man am Gerät ein) */
function mp_mobileconfig(array $u): string {
    $addr = inbox_user_address($u); $h = mp_host();
    $name = user_label($u);
    $k = fn(string $key, string $val) => "\t\t\t<key>$key</key>\n\t\t\t$val\n";
    $s = fn(string $v) => '<string>' . mp_x($v) . '</string>';
    $mail = "\t\t<dict>\n" . $k('PayloadType', $s('com.apple.mail.managed')) . $k('PayloadVersion', '<integer>1</integer>')
        . $k('PayloadIdentifier', $s('dev.ghostnode.mail.' . mp_uuid($addr . '|mail'))) . $k('PayloadUUID', $s(mp_uuid($addr . '|mail')))
        . $k('PayloadDisplayName', $s('GhostNode Mail')) . $k('EmailAccountDescription', $s('GhostNode Mail')) . $k('EmailAccountName', $s($name))
        . $k('EmailAccountType', $s('EmailTypeIMAP')) . $k('EmailAddress', $s($addr))
        . $k('IncomingMailServerAuthentication', $s('EmailAuthPassword')) . $k('IncomingMailServerHostName', $s($h))
        . $k('IncomingMailServerPortNumber', '<integer>' . MP_PORTS['imap'] . '</integer>') . $k('IncomingMailServerUseSSL', '<true/>') . $k('IncomingMailServerUsername', $s($addr))
        . $k('OutgoingMailServerAuthentication', $s('EmailAuthPassword')) . $k('OutgoingMailServerHostName', $s($h))
        . $k('OutgoingMailServerPortNumber', '<integer>' . MP_PORTS['smtp_tls'] . '</integer>') . $k('OutgoingMailServerUseSSL', '<true/>') . $k('OutgoingMailServerUsername', $s($addr))
        . $k('OutgoingPasswordSameAsIncomingPassword', '<true/>') . "\t\t</dict>\n";
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">' . "\n"
        . '<plist version="1.0">' . "\n<dict>\n\t<key>PayloadContent</key>\n\t<array>\n" . $mail . "\t</array>\n"
        . "\t<key>PayloadDisplayName</key>\n\t" . $s('GhostNode Mail (' . $addr . ')') . "\n"
        . "\t<key>PayloadDescription</key>\n\t" . $s('Richtet dein GhostNode-Postfach ein. Das App-Passwort gibst du danach am Gerät ein.') . "\n"
        . "\t<key>PayloadIdentifier</key>\n\t" . $s('dev.ghostnode.mail.' . mp_uuid($addr . '|profile')) . "\n"
        . "\t<key>PayloadOrganization</key>\n\t" . $s('GhostNode') . "\n"
        . "\t<key>PayloadType</key>\n\t<string>Configuration</string>\n\t<key>PayloadUUID</key>\n\t" . $s(mp_uuid($addr . '|profile')) . "\n"
        . "\t<key>PayloadVersion</key>\n\t<integer>1</integer>\n</dict>\n</plist>\n";
}

/** Aufräumen (Aufgabe „postfach“): abgelaufene Webmail-Sitzungen, alte Fehlversuche, alte Zähler */
function mp_cleanup(?int $now = null): void {
    $now = $now ?? time(); $db = site_db();
    $db->prepare("DELETE FROM mail_app_pw WHERE kind = 'webmail' AND expires < ?")->execute([$now]);
    $db->prepare('DELETE FROM mail_auth_fail WHERE t < ?')->execute([$now - 86400]);
    $db->prepare('DELETE FROM mail_submit_log WHERE sent_at < ?')->execute([$now - 7 * 86400]);
}
