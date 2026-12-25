<?php
/**
 * Sicherheits-Erweiterungen der Benutzerverwaltung:
 *  - Sitzungen je Gerät (einzeln beendbar), Konto-Ablaufdatum, „Ansicht als Rolle“
 *  - Passwort-Richtlinie (Länge, Zeichenarten, Höchstalter, verbreitete Passwörter)
 *  - IP-Sperrliste (einzelne Adressen & Bereiche in CIDR-Schreibweise, optional befristet)
 *  - Zwei-Faktor-Anmeldung (TOTP, RFC 6238) mit Wiederherstellungscodes
 *  - Einladungscodes zur Selbst-Registrierung
 *  - geplante Wartung & Ankündigungs-Banner
 * Wird von inc/auth.php eingebunden.
 */

// ---------- Wartung & Konten ----------

/** Liegt „jetzt“ im geplanten Wartungsfenster? (leer = sofort bzw. unbegrenzt) */
function maintenance_window_active(): bool {
    $from = setting('maintenance_from', '');
    $until = setting('maintenance_until', '');
    if ($from !== '' && time() < strtotime($from)) return false;
    if ($until !== '' && time() >= strtotime($until)) return false;
    return true;
}

function user_expired(array $u): bool {
    return !empty($u['expires_at']) && strtotime($u['expires_at']) < time();
}

// ---------- Sitzungen je Gerät ----------

function session_row_create(int $uid, bool $remember): string {
    $id = bin2hex(random_bytes(16));
    site_db()->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, ?)')
             ->execute([$id, $uid, client_ip(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250), $remember ? 1 : 0]);
    if (random_int(1, 20) === 1) site_db()->exec("DELETE FROM user_sessions WHERE last_seen < datetime('now','localtime','-31 days')");
    return $id;
}

/** Sitzung noch gültig (nicht von einem Admin / anderen Gerät beendet)? Aktualisiert „zuletzt aktiv“. */
function session_row_touch(int $uid, bool $remember): bool {
    $sid = (string)($_SESSION['auth']['sid'] ?? '');
    if ($sid === '') {   // Sitzung aus der Vorversion → nachträglich erfassen
        $_SESSION['auth']['sid'] = session_row_create($uid, $remember);
        $_SESSION['auth']['touch'] = time();
        return true;
    }
    $st = site_db()->prepare('SELECT user_id FROM user_sessions WHERE id = ?');
    $st->execute([$sid]);
    if ((int)$st->fetchColumn() !== $uid) return false;
    if (time() - (int)($_SESSION['auth']['touch'] ?? 0) < 60) return true;
    site_db()->prepare("UPDATE user_sessions SET last_seen = datetime('now','localtime'), ip = ? WHERE id = ?")->execute([client_ip(), $sid]);
    $_SESSION['auth']['touch'] = time();
    return true;
}

function current_session_id(): string {
    return (string)($_SESSION['auth']['sid'] ?? '');
}

function sessions_list(?int $uid = null): array {
    $sql = "SELECT s.*, u.username, u.display_name, r.color AS role_color, s.last_seen > datetime('now','localtime','-15 minutes') AS online FROM user_sessions s JOIN users u ON u.id = s.user_id JOIN roles r ON r.id = u.role_id"
         . ($uid ? ' WHERE s.user_id = ?' : '') . ' ORDER BY s.last_seen DESC LIMIT 300';
    $st = site_db()->prepare($sql);
    $st->execute($uid ? [$uid] : []);
    return $st->fetchAll();
}

/** Grobe Gerätebeschreibung aus dem User-Agent: [Symbol, Text] */
function device_label(string $ua): array {
    $os = preg_match('/iPhone|iPad/i', $ua) ? 'iOS' : (preg_match('/Android/i', $ua) ? 'Android' : (preg_match('/Windows/i', $ua) ? 'Windows'
        : (preg_match('/Mac OS X|Macintosh/i', $ua) ? 'macOS' : (preg_match('/Linux/i', $ua) ? 'Linux' : 'Unbekannt'))));
    $br = preg_match('/Edg\//', $ua) ? 'Edge' : (preg_match('/OPR\//', $ua) ? 'Opera' : (preg_match('/Firefox\//', $ua) ? 'Firefox'
        : (preg_match('/Chrome\//', $ua) ? 'Chrome' : (preg_match('/Safari\//', $ua) ? 'Safari' : ($ua === '' ? '' : 'Browser')))));
    $mobile = preg_match('/Mobile|iPhone|Android/i', $ua);
    return [$mobile ? 'handy' : 'monitor', trim($br . ' · ' . $os, ' ·')];
}

// ---------- Ansicht als Rolle ----------

function role_preview_apply(array $u, int $rid): array {
    $st = site_db()->prepare('SELECT * FROM roles WHERE id = ?');
    $st->execute([$rid]);
    $r = $st->fetch();
    // Rolle während der Vorschau gelöscht: diese Anfrage bleibt „nur ansehen“ (mit den echten Rechten), die Markierung endet in current_user/vo_early
    if (!$r) { $u['preview'] = ['real_role' => $u['role_name'], 'role' => '(gelöscht)', 'gone' => true]; return $u; }
    $u['preview'] = ['real_role' => $u['role_name'], 'role' => $r['name']];
    $u['role_id'] = (int)$r['id'];
    $u['role_name'] = $r['name'];
    $u['role_color'] = $r['color'];
    $realSys = !empty($u['role_is_system']);
    $u['role_is_system'] = $realSys && (int)$r['is_system'] && ($r['kind'] ?? 'normal') === 'normal' ? 1 : 0;
    // Vorschau zeigt genau EINE Rolle – aber nie mehr Rechte, als die Person wirklich hat
    [$perms] = function_exists('roles_perms_of') ? roles_perms_of([$r]) : [role_permissions((int)$r['id'], (bool)$r['is_system'])];
    $u['permissions'] = array_values(array_intersect($perms, (array)$u['permissions']));
    $u['roles'] = [$r]; $u['role_ids'] = [(int)$r['id']];
    return $u;
}

// ---------- Passwort-Richtlinie ----------

function password_policy(): array {
    return [
        'min' => max(8, min(64, (int)setting('pw_min', '8'))),
        'classes' => max(0, min(4, (int)setting('pw_classes', '0'))),
        'max_age' => max(0, (int)setting('pw_max_age', '0')),
        'common' => setting('pw_common', '1') === '1',
        'admin_2fa' => setting('pw_admin_2fa', '0') === '1',
    ];
}

function password_is_common(string $pw): bool {
    $p = mb_strtolower($pw);
    $list = ['password', 'passwort', '12345678', '123456789', '1234567890', 'qwertzui', 'qwertyui', 'qwertz123', 'qwerty123', 'iloveyou', 'sunshine', 'princess',
             'football', 'fussball', 'master123', 'admin123', 'administrator', 'welcome1', 'willkommen', 'hallo123', 'letmein1', 'passwort1', 'password1',
             'abc12345', 'abcdefgh', '11111111', '00000000', 'geheim123', 'schatz123', 'dragon12', 'monkey12', 'starwars', 'pokemon1', 'minecraft', 'baseball'];
    if (in_array($p, $list, true)) return true;
    if (preg_match('/^(.)\1+$/u', $pw)) return true;                     // aaaaaaaa
    if (strpos('01234567890123456789', $p) !== false || strpos('abcdefghijklmnopqrstuvwxyz', $p) !== false) return true;   // Folgen
    return false;
}

// ---------- IP-Sperrliste ----------

function ip_rules(): array {
    $rules = json_decode(setting('ip_block', '[]'), true);
    if (!is_array($rules)) return [];
    $now = time();
    $keep = array_values(array_filter($rules, function ($r) use ($now) { return empty($r['until']) || strtotime($r['until']) > $now; }));
    if (count($keep) !== count($rules)) set_setting('ip_block', json_encode($keep, JSON_UNESCAPED_UNICODE));
    return $keep;
}

/** Gültige Adresse oder Bereich (z. B. 203.0.113.7, 203.0.113.0/24, 2001:db8::/32)? Liefert normalisiert oder ''. */
function ip_rule_normalize(string $s): string {
    $s = trim($s);
    [$ip, $bits] = array_pad(explode('/', $s, 2), 2, null);
    $bin = @inet_pton((string)$ip);
    if ($bin === false) return '';
    $max = strlen($bin) * 8;
    if ($bits === null) return inet_ntop($bin);
    if (!ctype_digit($bits) || (int)$bits < ($max === 32 ? 8 : 16) || (int)$bits > $max) return '';
    return inet_ntop($bin) . '/' . (int)$bits;
}

function ip_match(string $ip, string $rule): bool {
    [$net, $bits] = array_pad(explode('/', $rule, 2), 2, null);
    $a = @inet_pton($ip);
    $b = @inet_pton($net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $bits = $bits === null ? strlen($a) * 8 : (int)$bits;
    $bytes = intdiv($bits, 8);
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    $rest = $bits % 8;
    if (!$rest) return true;
    $mask = chr((0xff << (8 - $rest)) & 0xff);
    return ($a[$bytes] & $mask) === ($b[$bytes] & $mask);
}

function ip_blocked(?string $ip = null): ?array {
    $ip = $ip ?? client_ip();
    foreach (ip_rules() as $r) if (ip_match($ip, $r['ip'])) return $r;
    return null;
}

function ip_block_check(): void {
    if (!ip_blocked()) return;
    render_notice_page(403, '🚫', 'Zugriff gesperrt', 'Deine Adresse wurde für diese Webseite gesperrt.');
}

// ---------- Zwei-Faktor (TOTP) ----------

function base32_encode(string $bin): string {
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 5) as $chunk) $out .= $alpha[bindec(str_pad($chunk, 5, '0'))];
    return $out;
}

function base32_decode(string $s): string {
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $s = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s));
    $bits = '';
    foreach (str_split($s) as $c) $bits .= str_pad(decbin(strpos($alpha, $c)), 5, '0', STR_PAD_LEFT);
    $out = '';
    foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
    return $out;
}

function totp_new_secret(): string {
    return base32_encode(random_bytes(20));
}

function totp_code(string $secret_b32, int $step): string {
    $h = hash_hmac('sha1', pack('N2', 0, $step), base32_decode($secret_b32), true);
    $o = ord($h[19]) & 0x0f;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Code prüfen (±30 s Toleranz). Liefert den Zeitschritt oder 0. */
function totp_verify(string $secret_b32, string $code): int {
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6 || strlen(base32_decode($secret_b32)) < 10) return 0;   // ohne brauchbares Geheimnis (mind. 80 Bit) gilt kein Code
    $now = intdiv(time(), 30);
    for ($d = -1; $d <= 1; $d++) if (hash_equals(totp_code($secret_b32, $now + $d), $code)) return $now + $d;
    return 0;
}

function totp_uri(string $secret_b32, string $account): string {
    $issuer = setting('site_title', 'GhostNode') ?: 'GhostNode';
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account) . '?secret=' . $secret_b32 . '&issuer=' . rawurlencode($issuer) . '&digits=6&period=30';
}

function totp_secret_of(array $u): string {
    if (($u['totp_secret'] ?? '') === '') return '';
    require_once __DIR__ . '/crypto.php';
    return (string)(crypto_decrypt('totp', $u['totp_secret']) ?? '');
}

/** 8 Wiederherstellungscodes: [Klartext-Liste, Hash-Liste] */
function totp_recovery_new(): array {
    $alpha = 'abcdefghjkmnpqrstuvwxyz23456789';
    $plain = [];
    for ($i = 0; $i < 8; $i++) {
        $c = '';
        for ($j = 0; $j < 8; $j++) $c .= $alpha[random_int(0, strlen($alpha) - 1)];
        $plain[] = substr($c, 0, 4) . '-' . substr($c, 4);
    }
    return [$plain, array_map(function ($c) { return hash('sha256', str_replace('-', '', $c)); }, $plain)];
}

/*
 * Wiederherstellungscodes gelten je Konto – unabhängig davon, ob eine Authenticator-App, ein Passkey oder beides eingerichtet ist.
 * Gespeichert nur als SHA-256 in users.totp_recovery (der Spaltenname ist historisch, bestehende Codes bleiben gültig).
 * Sie ersetzen beim Anmelden höchstens EINEN fehlenden zweiten Faktor und gehen nie ohne den ersten Schritt.
 */
/** Gespeicherte Prüfsummen (nur Zeichenketten) */
function recovery_list(string $json): array {
    $l = json_decode($json, true);
    return is_array($l) ? array_values(array_filter($l, 'is_string')) : [];
}
function recovery_stored(int $uid): string {
    $st = site_db()->prepare('SELECT totp_recovery FROM users WHERE id = ?');
    $st->execute([$uid]);
    $v = (string)$st->fetchColumn();
    $st->closeCursor();
    return $v;
}
/** Wie viele Codes sind noch übrig? (frisch aus der Datenbank) */
function recovery_left(int $uid): int { return count(recovery_list(recovery_stored($uid))); }
/** Neue Codes speichern (alte werden ungültig) → Klartext-Liste, nur für die einmalige Anzeige */
function recovery_issue(int $uid): array {
    [$plain, $hashes] = totp_recovery_new();
    site_db()->prepare('UPDATE users SET totp_recovery = ?, rec_ripe = ? WHERE id = ?')->execute([json_encode($hashes), ks_now() + KS_RIPE, $uid]);
    set_setting('rec_unsaved_' . $uid, '1');   // bis die Person „gesichert“ bestätigt (recovery_ack)
    return $plain;
}
/** Neue Codes, deren Sicherung noch nicht bestätigt wurde? */
function recovery_unsaved(int $uid): bool { return setting('rec_unsaved_' . $uid, '0') === '1'; }
function recovery_ack(int $uid): void { set_setting('rec_unsaved_' . $uid, '0'); }
/**
 * Code einlösen – gilt genau einmal, auch bei gleichzeitigen Anfragen: geschrieben wird nur, wenn die Liste noch so dasteht wie gelesen
 * (sonst neu lesen). Verglichen wird zeitkonstant gegen jeden gespeicherten Wert.
 */
function recovery_redeem(int $uid, string $code): bool {
    $h = hash('sha256', strtolower((string)preg_replace('/[^A-Za-z0-9]/', '', $code)));
    for ($try = 0; $try < 12; $try++) {   // höchstens 8 Codes: so oft kann sich die Liste durch andere Einlösungen ändern
        $old = recovery_stored($uid);
        $rest = [];
        $hit = false;
        foreach (recovery_list($old) as $x) { if (hash_equals($x, $h)) $hit = true; else $rest[] = $x; }
        if (!$hit) return false;
        $up = site_db()->prepare('UPDATE users SET totp_recovery = ? WHERE id = ? AND totp_recovery = ?');
        $up->execute([json_encode($rest), $uid, $old]);
        if ($up->rowCount() === 1) return true;
    }
    return false;
}
/** Ohne jeden zweiten Faktor braucht es keine Codes – alte sollen nicht später wieder gelten */
function recovery_prune(int $uid): void {
    require_once __DIR__ . '/webauthn.php';
    site_db()->prepare("UPDATE users SET totp_recovery = '[]' WHERE id = ? AND totp_secret = ''
                        AND NOT EXISTS (SELECT 1 FROM webauthn_credentials w WHERE w.user_id = users.id)")->execute([$uid]);
}
/** Nach dem Einlösen: Hinweis ins Postfach und – falls hinterlegt – per E-Mail. Neutral, ohne Link und ohne Code. */
/** Sicherheitshinweis an die Person: Postfach und – falls hinterlegt – E-Mail; scheitert nie laut */
function security_notice(array $u, string $subject, string $text): void {
    try {
        require_once dirname(__DIR__) . '/modules/pwlink.php';
        pwl_notice_default((int)$u['id'], $subject, $text);
        if (trim((string)($u['email'] ?? '')) !== '') pwl_mail_default(trim((string)$u['email']), 'GhostNode: ' . $subject, $text);
    } catch (Throwable $e) { error_log('security_notice: ' . $e->getMessage()); }
}
function recovery_used_notify(array $u, int $left): void {
    $subject = 'Ein Wiederherstellungscode wurde benutzt';
    $text = 'Bei deiner Anmeldung am ' . date('d.m.Y \u\m H:i') . ' Uhr wurde ein Wiederherstellungscode benutzt. Noch ' . $left . " von 8 Codes sind übrig.\n"
          . "Warst du das nicht? Ändere dein Passwort, erzeuge unter „Mein Konto“ neue Codes und gib einem Admin Bescheid.\n";
    security_notice($u, $subject, $text);
}

/** $keepCodes: vorhandene Codes behalten (schon ein anderer zweiter Faktor da) → dann leere Liste */
function totp_enable(int $uid, string $secret_b32, bool $keepCodes = false): array {
    require_once __DIR__ . '/crypto.php';
    site_db()->prepare('UPDATE users SET totp_secret = ?, totp_ripe = ? WHERE id = ?')->execute([crypto_encrypt('totp', $secret_b32), ks_now() + KS_RIPE, $uid]);
    return $keepCodes && recovery_left($uid) > 0 ? [] : recovery_issue($uid);
}

function totp_disable(int $uid): void {
    site_db()->prepare("UPDATE users SET totp_secret = '' WHERE id = ?")->execute([$uid]);
    recovery_prune($uid);   // mit Passkey bleiben die Codes gültig
    set_setting('totp_last_' . $uid, '0');
    try { require_once APP_ROOT . '/inc/modules/ghostpush.php'; gpush_rights_changed($uid); } catch (Throwable $e) { /* GhostPush optional */ }
}

/** Code beim Login prüfen: '' (falsch), 'totp' oder 'recovery' (Code wird verbraucht) */
function totp_check_login(array $u, string $code): string {
    $code = trim($code);
    $uid = (int)$u['id'];
    $GLOBALS['__totp_braked'] = !auth_2fa_claim($uid);   // vorab gezählt; gebremst: gar nicht erst prüfen
    if ($GLOBALS['__totp_braked']) return '';
    if (preg_match('/^\d{3}\s?\d{3}$/', $code)) {
        $sec = totp_secret_of($u);
        if ($sec === '' && ($u['totp_secret'] ?? '') !== '') error_log('2FA: Geheimnis von Konto ' . $uid . ' nicht lesbar (Schlüsseldatei in data/ prüfen) – Anmeldung mit Code nicht möglich, Wiederherstellungscode oder „tools/login.php 2fa-aus“.');
        $step = totp_verify($sec, $code);
        if (!$step || $step <= (int)setting('totp_last_' . $u['id'], '0')) { auth_2fa_warn($uid); return ''; }   // kein zweimal benutzter Code
        auth_2fa_release($uid);
        set_setting('totp_last_' . $u['id'], (string)$step);
        return 'totp';
    }
    if (recovery_redeem($uid, $code)) { auth_2fa_release($uid); return 'recovery'; }
    auth_2fa_warn($uid);
    return '';
}

// ---------- Einladungen ----------

function invite_find(string $code): ?array {
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    if ($code === '') return null;
    $st = site_db()->prepare("SELECT i.*, r.name AS role_name, r.color AS role_color, r.is_system FROM invites i JOIN roles r ON r.id = i.role_id
                              WHERE i.code = ? AND i.uses < i.max_uses AND (i.expires_at IS NULL OR i.expires_at > ?)");
    $st->execute([$code, date('Y-m-d H:i:s')]);
    $r = $st->fetch();
    if (!$r) return null;
    // 🔞 Darkroom: Rollen mit einem Recht, das nur die Besitzerin vergibt (ROLE_OWNER_GRANT_PERMS), gelten nur aus IHREN Einladungen –
    // sonst würde eine ältere Einladung eines Admins das Recht verteilen, sobald die Besitzerin es der Rolle später gibt. Fehler → ungültig.
    try {
        if (array_intersect(role_permissions((int)$r['role_id']), roles_restricted_grant_perms())) {   // 🔞 auch 18+-Moderator
            $o = user_load(roles_owner_id());
            $by = strtolower((string)$r['created_by']);
            // 👑 Hauptregel 2026-12-19: auch Einladungen eines RootAdmins gelten – geprüft gegen die RootAdmin-Liste von JETZT (wer nicht mehr
            // RootAdmin ist, dessen Einladungen mit solchen Rollen gelten nicht mehr). Erstellt werden sie nur nach roles_assign_why (2FA-Sitzung).
            $isOwner = $o && strtolower((string)$o['username']) === $by;
            if (!$isOwner && ($by === '' || !roles_is_superuser(['id' => 0, 'username' => (string)$r['created_by']], true))) return null;
        }
    } catch (Throwable $e) { error_log('invite_find: ' . $e->getMessage()); return null; }
    return $r;
}

function invite_new(int $role_id, int $max_uses, int $days, string $note, string $by): string {
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 10; $i++) $code .= $alpha[random_int(0, strlen($alpha) - 1)];
    site_db()->prepare('INSERT INTO invites (code, role_id, max_uses, expires_at, note, created_by) VALUES (?, ?, ?, ?, ?, ?)')
             ->execute([$code, $role_id, max(1, min(100, $max_uses)), $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null, $note, $by]);
    return $code;
}

// ---------- Ankündigung & Hinweise ----------

function announcement(): array {
    $a = json_decode(setting('announcement', ''), true);
    $a = is_array($a) ? $a : [];
    return $a + ['text' => '', 'level' => 'info', 'until' => '', 'audience' => 'all', 'dismissible' => true, 'id' => ''];
}

function announcement_active(?array $a = null): bool {
    $a = $a ?? announcement();
    if (trim($a['text']) === '') return false;
    if ($a['until'] !== '' && strtotime($a['until']) < time()) return false;
    if ($a['audience'] === 'users' && !is_logged_in()) return false;
    if ($a['audience'] === 'guests' && is_logged_in()) return false;
    return true;
}

/** Ankündigung, Rollen-Vorschau und Passwort-Hinweis oben auf jeder Seite (einmal pro Aufruf) */
/** 9.0: Hinweis auf eine geplante Wartung (Wartungsmodus mit „Ab“ in der Zukunft, innerhalb der Vorankündigungszeit) oder null */
function maintenance_notice(?int $now = null): ?array {
    $now = $now ?? time();
    $h = (int)setting('maintenance_notice_h', '24');
    if ($h <= 0 || setting('maintenance', '0') !== '1') return null;
    $from = strtotime(setting('maintenance_from', '')) ?: 0;
    $until = strtotime(setting('maintenance_until', '')) ?: 0;
    if (!$from || $from <= $now || $from - $h * 3600 > $now) return null;
    $wd = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int)date('w', $from)];
    $left = $from - $now;
    $in = $left < 3600 ? 'in ' . max(1, intdiv($left, 60)) . ' Min.' : ($left < 86400 ? 'in ' . intdiv($left, 3600) . ' Std.' : 'am ' . $wd . ', ' . date('d.m.', $from));
    $text = 'Geplante Wartung ' . $in . ' um ' . date('H:i', $from) . ' Uhr' . ($until > $from ? ' bis ' . (date('Y-m-d', $until) === date('Y-m-d', $from) ? '' : date('d.m. ', $until)) . date('H:i', $until) . ' Uhr' : '')
          . ' – die Seite ist dann kurz nicht erreichbar.';
    $msg = trim(setting('maintenance_message', ''));
    if ($msg !== '' && $msg !== 'Wir sind gleich wieder da.') $text .= ' ' . $msg;
    return ['from' => date('c', $from), 'until' => $until ? date('c', $until) : '', 'text' => $text];
}

function site_banners(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $u = current_user();
    $a = announcement();
    $out = '';
    if ($u && !empty($u['preview'])) {
        require_once __DIR__ . '/viewonly.php';
        $out .= '<div class="sb sb-preview">Vorschau als Rolle <b>' . e($u['preview']['role']) . '</b> – du siehst die Seite mit deren Rechten.'
              . (vo_page((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== '' ? ' <b>Ansicht als Rolle: nur ansehen (Ausschalten und Stopp gehen).</b>' : '')
              . '<form method="POST" action="admin.php"><input type="hidden" name="action" value="preview_end"><button>Vorschau beenden</button></form></div>';
    }
    // 🔐 Besitzerin ohne zweiten Faktor angemeldet (Schalter, inc/core/twofa.php): sichtbarer Hinweis + Weg zur Bestätigung
    if ($u && empty($u['preview']) && function_exists('twofa_session_unproved') && twofa_session_unproved($u)) {
        $out .= '<div class="sb sb-warn"><span>' . gn_ui('schloss') . '</span><span class="sb-t">Ohne zweiten Faktor angemeldet – Änderungen mit Rechten fragen 2FA ab.</span><a href="admin.php?tab=account#tfa-session" style="color:inherit">Jetzt bestätigen</a></div>';
    }
    if ($mn = maintenance_notice()) {   // 9.0: Vorankündigung einer geplanten Wartung
        $out .= '<div class="sb sb-warn" data-sb="maint-' . e(md5($mn['from'])) . '"><span>' . gn_ui('werkzeug') . '</span><span class="sb-t">' . e($mn['text']) . '</span><button type="button" class="sb-x" aria-label="Ausblenden">×</button></div>';
    }
    if (announcement_active($a)) {
        $ic = ['info' => 'ℹ️', 'success' => '✅', 'warn' => '⚠️', 'danger' => '🚨'][$a['level']] ?? 'ℹ️';
        $out .= '<div class="sb sb-' . e($a['level']) . '" data-sb="' . e($a['id']) . '"><span>' . gn_sym((string)$ic) . '</span><span class="sb-t">' . nl2br(e($a['text'])) . '</span>'
              . (!empty($a['dismissible']) ? '<button type="button" class="sb-x" aria-label="Ausblenden">×</button>' : '') . '</div>';
    }
    if ($out === '') return;
    echo '<div class="site-banners">' . $out . '</div>';
    echo '<style>.site-banners{position:relative;z-index:60;font-size:.85rem}.sb{display:flex;align-items:center;gap:10px;padding:8px 16px;border-bottom:1px solid;justify-content:center;flex-wrap:wrap;text-align:center}'
       . '.sb form{margin:0}.sb button{background:transparent;border:1px solid currentColor;color:inherit;padding:2px 10px;cursor:pointer;font:inherit;font-size:.75rem}.sb .sb-x{border:0;font-size:1.1rem;padding:0 6px}'
       . '.sb-info{background:rgba(56,213,230,.12);color:#9be9f2;border-color:rgba(56,213,230,.4)}.sb-success{background:rgba(80,250,123,.1);color:#8ff5ab;border-color:rgba(80,250,123,.4)}'
       . '.sb-warn{background:rgba(243,194,98,.12);color:#f3c262;border-color:rgba(243,194,98,.45)}.sb-danger{background:rgba(255,85,85,.14);color:#ff8a8a;border-color:rgba(255,85,85,.5)}'
       . '.sb-preview{background:rgba(189,147,249,.15);color:#d6bcfa;border-color:rgba(189,147,249,.5)}.sb.gone{display:none}</style>';
    echo '<script>(function(){document.querySelectorAll(".sb[data-sb]").forEach(function(b){var k="sb-hide-"+b.dataset.sb;try{if(localStorage.getItem(k))b.classList.add("gone")}catch(e){}'
       . 'var x=b.querySelector(".sb-x");if(x)x.addEventListener("click",function(){b.classList.add("gone");try{localStorage.setItem(k,"1")}catch(e){}})})})();</script>';
}
