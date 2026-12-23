<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 🔑 „Neues Passwort senden“ (Besitzerin, 2026-12-13): Admins müssen Passwörter nicht mehr selbst erzeugen und weitergeben.
 *
 * Ablauf
 *  1. Zentrale → Benutzer → „Bearbeiten“ → „🔑 Neues Passwort senden“ (admin.php, Aktion user_pw_link, Recht users.manage).
 *     pwl_send_why() prüft: kein „Ansicht als Rolle“, nicht das eigene Konto, Rangfolge (roles_user_why, Besitzerin nur durch sich selbst),
 *     Besitzerin und RootAdmin nur durch die Besitzerin, keine gesperrten/abgelaufenen/gebannten Konten, höchstens PWL_DAY_MAX Links je
 *     Konto in 24 Stunden.
 *  2. Zustellung NUR an eigene Kanäle des Kontos (pwl_channels): bestätigte E-Mail-Adresse (users.email_verified = 1, über den
 *     vorhandenen System-Mail-Weg news_mail()). Discord-DM: der GhostNode-Bot hat (noch) keine siteapi-Aktion zum DM-Senden – dieser
 *     Kanal fehlt deshalb bewusst. Zusätzlich ein Hinweis OHNE Link im internen Postfach (sieht man erst nach dem Login). Gibt es keinen
 *     eigenen Kanal außer dem Postfach, wird NICHTS gesendet und der Admin bekommt „Kein Zustellweg“.
 *  3. Token: 32 Zufallsbytes (base64url, 43 Zeichen), in der Datenbank nur SHA-256 (pw_links.token_hash), gültig PWL_TTL (24 h),
 *     einmal nutzbar, gebunden an Konto + session_version; ein neuer Link widerruft alle offenen alten. Der Admin sieht weder Token
 *     noch Passwort. Der Link trägt das Token im Fragment (#t=…) – das schickt der Browser nie an den Server, es landet also weder in
 *     Zugriffs-Logs noch im Referer; passwort-neu.php überträgt es per POST (assets/js/passwort-neu.js).
 *  4. Einlösen (passwort-neu.php → pwl_redeem): CSRF + Bremse je IP, Passwort-Richtlinie (auth_validate_password), Link atomar
 *     verbrauchen, Passwort setzen, alle Sitzungen beenden (user_bump_sessions). 2FA bleibt unverändert und wird beim nächsten Login
 *     verlangt. Fehlermeldungen sind für alle ungültigen Links gleich (keine Konto-Aufzählung).
 * Ansatz nach dem OWASP „Forgot Password Cheat Sheet“ (zufälliges Token, nur Hash speichern, kurze Gültigkeit, einmalig, Sitzungen beenden,
 * Referrer-Policy) – eigene Umsetzung.
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/bans.php';

const PWL_TTL = 86400;          // 24 Stunden
const PWL_DAY_MAX = 5;          // höchstens so viele Links je Konto in 24 Stunden
const PWL_FAIL_FREE = 10;       // ungültige Einlöse-Versuche je IP …
const PWL_FAIL_WINDOW = 900;    // … in 15 Minuten, dann Wartezeit bis zum Ende des Fensters
const PWL_KEEP_DAYS = 30;       // alte Zeilen (verbraucht/abgelaufen/widerrufen) danach löschen
const PWL_CHANNELS = ['email' => 'E-Mail', 'email_old' => 'bisherige E-Mail', 'inbox' => 'Hinweis im Postfach'];
const PWL_BAD_LINK = 'Dieser Link ist ungültig, abgelaufen oder wurde schon benutzt. Bitte einen Admin um einen neuen Link.';

final class PwlError extends RuntimeException {}

function pwl_now(): int { return (int)($GLOBALS['__pwl_now'] ?? time()); }
function pwl_new_token(): string { return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='); }
function pwl_token_ok(string $t): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{43}$/', $t); }
function pwl_hash(string $t): string { return hash('sha256', $t); }

// ---------------------------------------------------------------- Rechte

/** Besitzerin oder RootAdmin? (Liste des Servers „ghostnode rootadmin“; ohne Liste: Konten mit Systemrolle) – oder Rolle „SuperAdmin“ */
function pwl_protected(array $target): bool {
    if ((int)$target['id'] === roles_owner_id()) return true;
    foreach (roles_user_rows((int)$target['id']) as $r) if (role_is_super($r)) return true;
    if (!function_exists('sv_superusers')) require_once __DIR__ . '/../admin/server_tab.php';
    $list = sv_superusers();
    if ($list) return in_array(mb_strtolower((string)$target['username']), array_map(fn($x) => mb_strtolower(ltrim($x, '@')), $list), true);
    return !empty($target['role_is_system']);
}

/** Darf $actor einen Link an $target senden? '' = ja, sonst der Grund (deutsch) */
function pwl_send_why(array $actor, array $target): string {
    if (empty($actor['id'])) return 'Bitte anmelden.';
    if (!empty($actor['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    if (!roles_is_owner($actor) && !in_array('users.manage', (array)($actor['permissions'] ?? []), true)) return 'Dafür fehlt das Recht „Benutzer verwalten“.';
    if ((int)$target['id'] === (int)$actor['id']) return 'Dein eigenes Passwort änderst du unter „Mein Konto“.';
    if ($w = roles_user_why($actor, $target)) return $w;
    if (pwl_protected($target) && !roles_is_owner($actor)) return 'Konten der Besitzerin und der RootAdmin bekommen einen Link nur von der Besitzerin.';
    if ((int)$target['active'] !== 1 || user_expired($target) || ban_user_banned((int)$target['id'])) return 'Gesperrte, abgelaufene oder gebannte Konten bekommen keinen Link.';
    $st = site_db()->prepare('SELECT COUNT(*) FROM pw_links WHERE user_id = ? AND created > ?');
    $st->execute([(int)$target['id'], pwl_now() - 86400]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    if ($n >= PWL_DAY_MAX) return 'Für dieses Konto wurden heute schon ' . PWL_DAY_MAX . ' Links gesendet – bitte später noch einmal.';
    return '';
}

// ---------------------------------------------------------------- Kanäle

/** Eigene Zustellwege des Kontos (ohne das Postfach, das nur ergänzt): ['email' => Adresse] */
function pwl_channels(array $target): array {
    $out = [];
    $good = fn(string $m): bool => $m !== '' && strlen($m) <= 190 && filter_var($m, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n\s,;<>"]/', $m);
    $m = trim((string)($target['email'] ?? ''));
    // Konto-Schutz: eine gerade erst (ohne Bestätigung) geänderte Adresse bekommt 24 h keine Links; die alte bleibt 72 h gültig
    if ((int)($target['email_verified'] ?? 0) === 1 && $good($m) && (int)($target['email_hold_until'] ?? 0) <= ks_now()) $out['email'] = $m;
    $old = trim((string)($target['email_old'] ?? ''));
    if ((int)($target['email_old_until'] ?? 0) > ks_now() && (int)($target['email_old_verified'] ?? 0) === 1 && $good($old) && strcasecmp($old, $m) !== 0) $out['email_old'] = $old;
    return $out;
}
/** E-Mail-Adresse für die Anzeige im Admin: a***@example.org */
function pwl_mask_email(string $m): string {
    $p = strrpos($m, '@');
    if ($p === false) return '***';
    return mb_substr($m, 0, 1) . '***' . substr($m, $p);
}

/** Text der E-Mail (der Link steht nur hier) */
function pwl_mail_text(array $u, string $url, int $expires): string {
    return 'Hallo ' . user_label($u) . ",\n\n"
        . "ein Admin von GhostNode hat für dein Konto „" . $u['username'] . "“ einen Link zum Setzen eines neuen Passworts angefordert.\n\n"
        . $url . "\n\n"
        . 'Der Link gilt bis ' . date('d.m.Y H:i', $expires) . " Uhr und funktioniert nur einmal. Danach werden alle Geräte abgemeldet; "
        . "eine eingerichtete Zwei-Faktor-Anmeldung bleibt bestehen.\n\n"
        . "Hast du das nicht erwartet? Dann ignoriere diese Nachricht – dein bisheriges Passwort bleibt gültig – und gib einem Admin Bescheid.\n"
        . "Gib den Link nie weiter; niemand von GhostNode fragt dich nach deinem Passwort.\n";
}

/** Mail über den vorhandenen System-Mail-Weg (news_mail: Absender aus „Newsletter → Absender“, Test-Haken $GLOBALS['__news_mail']) */
function pwl_mail_default(string $to, string $subject, string $text): bool {
    require_once __DIR__ . '/newsletter.php';
    $html = '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</p>';
    return news_mail($to, $subject, $text, $html);
}

/** Hinweis ins interne Postfach – NIE mit Link (Inhalt liegt in der Datenbank) */
function pwl_notice_default(int $uid, string $subject, string $text): bool {
    try {
        require_once __DIR__ . '/inbox.php';
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $raw = 'From: ' . $enc('GhostNode Konto') . ' <noreply@' . inbox_domain() . ">\r\n"
            . 'To: <' . inbox_address($uid) . ">\r\nSubject: " . $enc($subject) . "\r\nMessage-ID: <pwl-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\n"
            . 'Date: ' . date('r', pwl_now()) . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text));
        return inbox_deliver($raw, inbox_address($uid), pwl_now()) === INBOX_EX_OK;
    } catch (Throwable $e) { return false; }
}

/**
 * Adresse der Webseite für den Link. Nie blind aus dem Host-Kopf der Admin-Anfrage: sonst könnte ein Admin mit einem gefälschten
 * „Host:“ den Link des Opfers auf eine eigene Domain lenken und das Token abgreifen (Host-Header-Injection, OWASP Forgot Password
 * Cheat Sheet). Reihenfolge: Einstellung site_url → GN_SITE_URL → aus der Anfrage nur, wenn der Host ein schlichter Name ist, zum
 * server_name des vhosts passt (SERVER_NAME, ohne „www.“) und https benutzt wird (http nur für localhost). Sonst PwlError.
 */
function pwl_base(?string $sapi = null): string {   // $sapi: nur Tests
    $rx = '#^https://[A-Za-z0-9.\-]+(:\d{1,5})?(/[\w./\-]*)?$#';
    foreach ([(string)setting('site_url', ''), (string)getenv('GN_SITE_URL')] as $s) if (preg_match($rx, trim($s))) return rtrim(trim($s), '/');
    if (($sapi ?? PHP_SAPI) === 'cli') { require_once __DIR__ . '/me.php'; return me_site(); }
    $raw = (string)($_SERVER['HTTP_HOST'] ?? '');
    $bad = new PwlError('Die Adresse der Webseite ist nicht eindeutig (Einstellung site_url bzw. GN_SITE_URL fehlt) – Link nicht gesendet.');
    if (!preg_match('/^([A-Za-z0-9.\-]+)(:\d{1,5})?$/', $raw, $m)) throw $bad;
    $host = strtolower($m[1]);
    $local = (bool)preg_match('/^(localhost|127\.\d+\.\d+\.\d+)$/', $host);
    $sn = strtolower((string)($_SERVER['SERVER_NAME'] ?? ''));
    $strip = fn(string $h) => preg_replace('/^www\./', '', $h);
    if (preg_match('/^[a-z0-9\-]+(\.[a-z0-9\-]+)+$/', $sn) && $strip($sn) !== $strip($host)) throw $bad;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (!$https && !$local) throw $bad;
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    if (!preg_match('#^(/[\w.\-]+)*$#', $dir)) $dir = '';
    return ($https ? 'https' : 'http') . '://' . $raw . $dir;
}

// ---------------------------------------------------------------- Senden

/**
 * Link erzeugen und zustellen. Rückgabe: ['none' => true] (kein Zustellweg, nichts gesendet) oder ['sent' => [Kanäle], 'to' => [Anzeige]].
 * Wirft PwlError (Recht fehlt, Zustellung fehlgeschlagen). $mail(to, subject, text) → bool, $notice(uid, subject, text) → bool (Tests).
 * Das Token verlässt diese Funktion nie (nicht im Rückgabewert, nicht im Protokoll).
 */
function pwl_send(array $actor, int $uid, ?callable $mail = null, ?callable $notice = null): array {
    $db = site_db();
    $t = user_load($uid);
    if (!$t) throw new PwlError('Benutzer nicht gefunden.');
    if (($why = pwl_send_why($actor, $t)) !== '') {
        audit('Passwort-Link verweigert', '@' . $t['username'] . ' – ' . $why, 'security', $actor);
        throw new PwlError($why);
    }
    $ch = pwl_channels($t);
    if (!$ch) {
        audit('Passwort-Link: kein Zustellweg', '@' . $t['username'] . ' – keine bestätigte E-Mail-Adresse; nichts gesendet', 'info', $actor);
        return ['none' => true];
    }
    $base = pwl_base();   // vor dem Anlegen: ohne eindeutige Adresse kein Link
    $now = pwl_now();
    $db->prepare('DELETE FROM pw_links WHERE created < ?')->execute([$now - PWL_KEEP_DAYS * 86400]);
    $db->prepare('UPDATE pw_links SET revoked = 1 WHERE user_id = ? AND used_at = 0 AND revoked = 0')->execute([$uid]);   // neuer Link → alte ungültig
    $token = pwl_new_token();
    $db->prepare('INSERT INTO pw_links (user_id, token_hash, session_version, created, expires, created_by, channels) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$uid, pwl_hash($token), (int)$t['session_version'], $now, $now + PWL_TTL, (int)$actor['id'], implode(',', array_keys($ch))]);
    $lid = (int)$db->lastInsertId();
    $url = $base . '/passwort-neu.php#t=' . $token;
    $sent = []; $to = [];
    foreach ($ch as $kind => $addr) {
        $ok = false;
        try { $ok = (bool)($mail ?? 'pwl_mail_default')($addr, 'GhostNode: neues Passwort setzen', pwl_mail_text($t, $url, $now + PWL_TTL)); } catch (Throwable $e) { $ok = false; }
        if ($ok) { $sent[] = $kind; $to[] = 'E-Mail an ' . pwl_mask_email($addr); }
    }
    unset($token, $url);
    if (!$sent) {
        $db->prepare('UPDATE pw_links SET revoked = 1 WHERE id = ?')->execute([$lid]);
        audit('Passwort-Link: Zustellung fehlgeschlagen', '@' . $t['username'] . ' – ' . implode(', ', array_map(fn($k) => PWL_CHANNELS[$k], array_keys($ch))), 'warn', $actor);
        throw new PwlError('Der Link konnte nicht zugestellt werden (Mailserver). Bitte später noch einmal – oder ein Passwort erzeugen und persönlich weitergeben.');
    }
    $db->prepare('UPDATE pw_links SET channels = ? WHERE id = ?')->execute([implode(',', $sent), $lid]);
    $info = ($notice ?? 'pwl_notice_default')($uid, 'Link zum Zurücksetzen deines Passworts gesendet',
        'Ein Admin hat dir einen Link zum Setzen eines neuen Passworts geschickt (' . implode(', ', $to) . ").\n"
        . "Der Link gilt 24 Stunden und nur einmal. Hast du das nicht erwartet? Dann ignoriere den Link und gib einem Admin Bescheid.\n");
    if ($info) $sent[] = 'inbox';
    audit('Passwort-Link gesendet', '@' . $t['username'] . ' über Kanal ' . implode(' + ', array_map(fn($k) => PWL_CHANNELS[$k], $sent)) . ' · gültig 24 h', 'security', $actor);
    return ['sent' => $sent, 'to' => $to];
}

// ---------------------------------------------------------------- Einlösen

function pwl_rate_key(): string { return 'r:' . substr(hash('sha256', 'pwl|' . client_ip()), 0, 40); }
/** Sekunden Wartezeit für diese IP (0 = frei) */
function pwl_rate_wait(): int {
    $st = site_db()->prepare('SELECT count, last FROM login_attempts WHERE ip = ?');
    $st->execute([pwl_rate_key()]);
    $f = $st->fetch(); $st->closeCursor();
    if (!$f || (int)$f['count'] < PWL_FAIL_FREE) return 0;
    return max(0, (int)$f['last'] + PWL_FAIL_WINDOW - pwl_now());
}
function pwl_rate_fail(): void {
    site_db()->prepare('INSERT INTO login_attempts (ip, count, last) VALUES (:ip, 1, :t)
                        ON CONFLICT(ip) DO UPDATE SET count = CASE WHEN :t - last > :w THEN 1 ELSE count + 1 END, last = :t')
        ->execute([':ip' => pwl_rate_key(), ':t' => pwl_now(), ':w' => PWL_FAIL_WINDOW]);
}

/** Gültiger Link zum Token → [Link-Zeile, Konto] oder null (immer dieselbe Antwort, egal warum) */
function pwl_lookup(string $token): ?array {
    if (!pwl_token_ok($token)) return null;
    $st = site_db()->prepare('SELECT * FROM pw_links WHERE token_hash = ?');
    $st->execute([pwl_hash($token)]);
    $l = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    if (!$l || (int)$l['used_at'] !== 0 || (int)$l['revoked'] !== 0 || (int)$l['expires'] <= pwl_now()) return null;
    $u = user_load((int)$l['user_id']);
    if (!$u || (int)$u['session_version'] !== (int)$l['session_version']) return null;
    if ((int)$u['active'] !== 1 || user_expired($u) || ban_user_banned((int)$u['id'])) return null;
    return [$l, $u];
}

/**
 * Neues Passwort über den Link setzen. Wirft PwlError (ungültiger Link: immer PWL_BAD_LINK; Richtlinie: deren Meldung).
 * Danach: Link verbraucht, alle anderen offenen Links des Kontos widerrufen, alle Sitzungen beendet. 2FA bleibt unverändert.
 */
function pwl_redeem(string $token, string $pw, string $pw2): array {
    if (pwl_rate_wait() > 0) throw new PwlError('Zu viele Versuche – bitte ' . (int)ceil(pwl_rate_wait() / 60) . ' Minuten warten.');
    $hit = pwl_lookup($token);
    if (!$hit) { pwl_rate_fail(); throw new PwlError(PWL_BAD_LINK); }
    [$l, $u] = $hit;
    if ($e = auth_validate_password($pw, $pw2, (string)$u['username'])) throw new PwlError($e);
    $db = site_db();
    $st = $db->prepare('SELECT password_hash FROM users WHERE id = ?'); $st->execute([(int)$u['id']]);
    $old = (string)$st->fetchColumn(); $st->closeCursor();
    if ($old !== '' && password_verify($pw, $old)) throw new PwlError('Das neue Passwort muss sich vom bisherigen unterscheiden.');
    // atomar verbrauchen (zwei gleichzeitige Anfragen: nur eine gewinnt)
    $c = $db->prepare('UPDATE pw_links SET used_at = ? WHERE id = ? AND used_at = 0 AND revoked = 0');
    $c->execute([pwl_now(), (int)$l['id']]);
    if ($c->rowCount() !== 1) { pwl_rate_fail(); throw new PwlError(PWL_BAD_LINK); }
    ks_watch((int)$u['id']);   // Meldung mit „Das war ich nicht“
    $first = (int)($u['pw_set'] ?? 1) === 0;   // erstes Passwort: zählt erst nach der Reifezeit als Bestätigung
    $s = $db->prepare("UPDATE users SET password_hash = ?, password_changed = datetime('now','localtime'), pw_set = 1, must_change_pw = 0, pw_ripe = CASE WHEN ? = 1 THEN ? ELSE pw_ripe END WHERE id = ? AND session_version = ?");
    $s->execute([password_hash($pw, PASSWORD_DEFAULT), $first ? 1 : 0, ks_now() + KS_RIPE, (int)$u['id'], (int)$l['session_version']]);
    if ($s->rowCount() !== 1) throw new PwlError(PWL_BAD_LINK);   // Sitzungsstand hat sich in der Zwischenzeit geändert
    $db->prepare('UPDATE pw_links SET revoked = 1 WHERE user_id = ? AND used_at = 0 AND revoked = 0')->execute([(int)$u['id']]);
    user_bump_sessions((int)$u['id']);
    auth_account_clear((string)$u['username']);
    auth_2fa_clear((int)$u['id']);
    audit('Passwort über Einmal-Link neu gesetzt', 'alle Sitzungen beendet' . ((string)($u['totp_secret'] ?? '') !== '' ? ' · 2FA bleibt aktiv' : ''), 'security', $u);
    pwl_notice_default((int)$u['id'], 'Dein Passwort wurde geändert', "Dein Passwort wurde über einen Einmal-Link neu gesetzt; alle Geräte wurden abgemeldet.\nWarst du das nicht? Dann gib sofort einem Admin Bescheid.\n");
    return user_load((int)$u['id']) ?? $u;
}
