<?php
/**
 * Benutzer, Rollen & Rechte.
 *
 * - Beim allerersten Aufruf legt man auf admin.php das erste Konto an (wird Administrator).
 * - Jeder Benutzer hat eine Rolle; Rollen bündeln Rechte (siehe PERMISSIONS in inc/db.php).
 * - can('recht') prüft ein Recht, require_permission() schützt ganze Seiten, guard_post() alle Änderungen.
 * - Seiten haben eine Zugriffsstufe (öffentlich / angemeldet / bestimmte Rollen), die automatisch geprüft wird.
 * - Wartungsmodus: nur Benutzer mit Admin-Zugang sehen die Seite; Pflichtseiten (PAGE_ALWAYS_PUBLIC) bleiben für alle erreichbar.
 */
require_once __DIR__ . '/viewonly.php';   // „Ansicht als Rolle“: nur lesen (vo_gate/vo_active)
require_once __DIR__ . '/site.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/webauthn.php';   // 9.7: Passkeys & Sicherheitsschlüssel
require_once __DIR__ . '/roles.php';      // Rollen wie bei Discord: mehrere Rollen je Konto, Rangfolge, Regeln
require_once __DIR__ . '/twofa.php';      // 🔐 2FA-Hebel je Rolle, Schalter der Besitzerin, fester Boden (Besitzerin 2026-12-13)
require_once __DIR__ . '/../modules/kontoschutz.php';   // Reifezeit neuer Faktoren, Meldungen, „Das war ich nicht“

const AUTH_MAX_FAILS = 5;          // Fehlversuche pro IP …
const AUTH_LOCK_SECONDS = 600;     // … dann 10 Minuten Sperre
const AUTH_IDLE_TIMEOUT = 43200;   // 12 Std. ohne Aktivität -> abmelden (außer "angemeldet bleiben")
const AUTH_REMEMBER = 2592000;     // "Angemeldet bleiben" = 30 Tage

// ---------- Geschützter Datenspeicher (für .openbanking.php u. ä.) ----------

function secure_load(string $path, $default) {
    if (!is_file($path)) return $default;
    $raw = (string)@file_get_contents($path);
    $data = json_decode(substr($raw, (int)strpos($raw, "\n") + 1), true);
    return is_array($data) ? $data : $default;
}

function secure_save(string $path, array $data): bool {
    $content = "<?php http_response_code(404); exit; ?>\n" . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_dir(dirname($path))) @mkdir(dirname($path), 0755, true);
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, $content, LOCK_EX) === false) return false;
    @chmod($tmp, 0600);
    return rename($tmp, $path);
}

// ---------- Einstellungen (kompatibel zur Vorversion) ----------

function site_settings(): array {
    return [
        'show_nsfw' => setting('show_nsfw', '0') === '1',
        'maintenance' => setting('maintenance', '0') === '1' && maintenance_window_active(),
        'maintenance_flag' => setting('maintenance', '0') === '1',
        'maintenance_from' => setting('maintenance_from', ''),
        'maintenance_until' => setting('maintenance_until', ''),
        'maintenance_message' => setting('maintenance_message', 'Wir sind gleich wieder da.'),
        'site_title' => setting('site_title', 'Startseite'),
        'site_tagline' => setting('site_tagline', 'Zentrale Schnittstelle & Datenknoten'),
    ];
}

function save_site_setting(string $key, $value): void {
    set_setting($key, is_bool($value) ? ($value ? '1' : '0') : (string)$value);
}

// ---------- Session ----------

function auth_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    // Eigener Session-Ordner, damit fremde Aufräum-Jobs (oft nach 24 Min.) uns nicht abmelden
    $dir = sys_get_temp_dir() . '/ghostnode_sessions_' . substr(md5(__DIR__), 0, 8);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string)AUTH_REMEMBER);
    ini_set('session.use_strict_mode', '1');
    session_name(auth_cookie_name());   // 9.4: über HTTPS „__Host-GHOSTNODE“
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    session_start();
}

function auth_configured(): bool {
    return (int)site_db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
}

/** Benutzer samt Rolle und Rechten laden */
function user_load(int $id): ?array {
    $st = site_db()->prepare('SELECT u.*, r.name AS role_name, r.color AS role_color, r.is_system AS role_is_system FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?');
    $st->execute([$id]);
    $u = $st->fetch();
    if (!$u) return null;
    // Mehrere Rollen (inc/core/roles.php): Rechte = alle Rollen zusammen; role_id/role_name = höchste Rolle (für ältere Stellen)
    $rows = roles_user_reconcile((int)$u['id'], (int)$u['role_id']);
    [$perms, $sys] = roles_perms_of($rows, $u);   // 👑 RootAdmin (Server-Liste): immer alle Rechte (inc/core/roles.php)
    $top = roles_top($rows);
    if ($top) { $u['role_id'] = (int)$top['id']; $u['role_name'] = $top['name']; }
    $u['roles'] = $rows;
    $u['role_ids'] = array_map(fn($r) => (int)$r['id'], $rows);
    $u['role_is_system'] = $sys ? 1 : 0;
    $u['role_color'] = roles_display_color($rows, (string)$u['role_color']);
    $u['permissions'] = $perms;
    return $u;
}

function role_permissions(int $role_id, bool $is_system = false): array {
    if ($is_system) {
        // 🔞 Darkroom: nie von selbst über eine Systemrolle; 💬 chat.create (ROLE_OWNER_TOGGLE_PERMS) nur, wenn die Besitzerin es dieser Systemrolle gab (inc/core/roles.php)
        $all = array_values(array_diff(array_keys(PERMISSIONS), ROLE_OWNER_GRANT_PERMS, ROLE_OWNER_TOGGLE_PERMS, ROLE_ROOT_GRANT_PERMS, roles_single_only()));   // 🔞 18+-Moderator nie über Systemrollen
        $st = site_db()->prepare('SELECT permission FROM role_permissions WHERE role_id = ?'); $st->execute([$role_id]);
        return array_values(array_unique(array_merge($all, array_intersect($st->fetchAll(PDO::FETCH_COLUMN), ROLE_OWNER_TOGGLE_PERMS))));
    }
    $st = site_db()->prepare('SELECT permission FROM role_permissions WHERE role_id = ?');
    $st->execute([$role_id]);
    $p = array_values(array_intersect($st->fetchAll(PDO::FETCH_COLUMN), array_keys(PERMISSIONS)));
    if (in_array('system.manage', $p, true) && !in_array('status.manage', $p, true)) $p[] = 'status.manage';   // 9.6: Status-Hinweise erbt von „System“
    return $p;
}

/** Angemeldeter Benutzer (Array) oder null */
function current_user(bool $refresh = false): ?array {
    static $checked = false, $user = null;
    if ($refresh) { $checked = false; $user = null; }
    if ($checked) return $user;
    $checked = true;
    // Ohne Session-Cookie gar keine Session starten (Besucher bekommen kein Cookie)
    if (session_status() !== PHP_SESSION_ACTIVE && !auth_has_cookie()) return null;
    auth_session();
    $s = $_SESSION['auth'] ?? null;
    if (!$s || empty($s['uid'])) return null;
    $u = user_load((int)$s['uid']);
    $limit = !empty($s['remember']) ? AUTH_REMEMBER : AUTH_IDLE_TIMEOUT;
    // Passwortwechsel / "überall abmelden" / Deaktivierung machen alte Sitzungen ungültig
    if (!$u || !$u['active'] || (int)($s['version'] ?? -1) !== (int)$u['session_version'] || time() - ($s['last'] ?? 0) > $limit
        || user_expired($u) || !session_row_touch((int)$u['id'], !empty($s['remember']))) {
        unset($_SESSION['auth']);
        return null;
    }
    $GLOBALS['__auth_prev_last'] = (int)($s['last'] ?? 0);   // vorheriger Aufruf (18+-Auszeit: Startpunkt für Sitzungen ohne eigenen Zustand)
    $_SESSION['auth']['last'] = time();
    $u = uperm_session_filter($u);   // Verwaltungs-Einzelrechte erst nach einer Anmeldung mit 2FA (inc/core/userperms.php)
    if (!empty($s['preview'])) $u = role_preview_apply($u, (int)$s['preview']);
    // Vorschau-Rolle weg: nur bei lesenden Anfragen hier beenden – ändernde entscheidet vo_early (sonst liefe die laufende mit dem echten Konto durch)
    if (!empty($u['preview']['gone']) && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) vo_preview_gone_end();
    $user = $u;
    // 🔒 Sperre nach Leerlauf (inc/core/twofa_lock.php): gesperrt → 423/Sperrseite statt der Antwort (Abmelden + Not-Aus gehen immer)
    if (function_exists('twofa_lock_enforce')) twofa_lock_enforce($user);
    // 🔞 18+-Auszeit (inc/modules/auszeit18.php): 18+-Seite + nach Inaktivität gesperrt → Startseite bzw. 403; Seitenaufruf = Aktivität
    if (PHP_SAPI !== 'cli' || !empty($GLOBALS['__az18_test'])) { require_once dirname(__DIR__) . '/modules/auszeit18.php'; az18_enforce($user); }
    return $user;
}

/** Restzeit der Anmeldung in Sekunden, OHNE sie zu verlängern (für den Sitzungs-Wächter); null = nicht (mehr) angemeldet */
function auth_remaining(): ?int {
    if (session_status() !== PHP_SESSION_ACTIVE && !auth_has_cookie()) return null;
    auth_session();
    $s = $_SESSION['auth'] ?? null;
    if (!$s || empty($s['uid'])) return null;
    $u = user_load((int)$s['uid']);
    if (!$u || !$u['active'] || (int)($s['version'] ?? -1) !== (int)$u['session_version'] || user_expired($u)) return null;
    if (!empty($s['sid'])) { $st = site_db()->prepare('SELECT user_id FROM user_sessions WHERE id = ?'); $st->execute([(string)$s['sid']]); if ((int)$st->fetchColumn() !== (int)$u['id']) return null; }
    $left = (!empty($s['remember']) ? AUTH_REMEMBER : AUTH_IDLE_TIMEOUT) - (time() - (int)($s['last'] ?? 0));
    return $left > 0 ? $left : null;
}

/** Benutzername (kompatibel zur Vorversion) */
function auth_user(): ?string {
    $u = current_user();
    return $u ? $u['username'] : null;
}

function user_label(?array $u = null): string {
    $u = $u ?? current_user();
    return $u ? ($u['display_name'] !== '' ? $u['display_name'] : $u['username']) : '';
}

function is_logged_in(): bool {
    return current_user() !== null;
}

/**
 * 🔐 Login-IP (Root-Server: „ghostnode loginip an IP“): nginx reicht auf der eigenen Login-IP nur die Anmelde-Pfade durch und setzt dort
 * „X-GN-Login-IP: 1“. admin.php fragt hier, was auf dieser Adresse erlaubt ist: nur Anmeldung + weitere Faktoren für eine App-Anmeldung
 * (next = oauth.php?…), nie die Zentrale, Registrierung, Einladung oder Ersteinrichtung. Auf der Haupt-Adresse kann ein vom Browser
 * gesendeter Kopf nur einschränken, nie etwas freigeben.
 * → '' (normal weiter) | 'redirect' (angemeldet → zurück zu $next, der App-Anmeldung) | 'deny' (404)
 */
function auth_login_ip_gate(array $server, string $next, bool $configured, bool $logged_in, bool $signup_or_invite): string {
    // MASSGEBLICH ist diese Prüfung: $next ist hier schon dekodiert und durch safe_next() gelaufen (PHP nimmt bei doppelten Namen den
    // letzten Wert, dekodiert auch %-kodierte Namen). Die Muster in nginx (Block gn-loginip) sind nur eine zusätzliche, grobe Vorstufe.
    if ((string)($server['HTTP_X_GN_LOGIN_IP'] ?? '') === '') return '';
    if (!$configured || $signup_or_invite || strncmp($next, 'oauth.php?', 10) !== 0) return 'deny';
    return $logged_in ? 'redirect' : '';
}
/**
 * 🔐 Login-IP: Weiterleitung von admin.php, die sonst ohne Rücksprung wäre (Abbrechen beim zweiten Faktor, zu viele Codes, Bann).
 * Haupt-Adresse → $url unverändert. Login-IP → admin.php-Ziele behalten next=oauth.php?…; alles andere → '' (admin.php zeigt dann
 * nur „Fenster schließen und in der App neu anmelden“ – bann.php u. a. gibt es auf der Login-IP nicht).
 */
function auth_login_ip_url(array $server, string $url, string $next): string {
    if ((string)($server['HTTP_X_GN_LOGIN_IP'] ?? '') === '') return $url;
    if (strncmp($next, 'oauth.php?', 10) !== 0 || !preg_match('/^admin\.php(\?|$)/', $url)) return '';
    if (preg_match('/[?&]next=/', $url)) return $url;
    return $url . (strpos($url, '?') === false ? '?' : '&') . 'next=' . urlencode($next);
}

/** Hat der angemeldete Benutzer dieses Recht? */
function can(string $permission): bool {
    $u = current_user();
    if ($u === null) return in_array($permission, roles_guest_permissions(), true);   // 👤 Besucher ohne Konto: nur Rechte der Rolle „Gast“ aus der sicheren Liste
    return in_array($permission, $u['permissions'], true);
}

/** Kompatibel zur Vorversion: "Admin" = darf die Admin-Zentrale öffnen */
function is_admin(): bool {
    return can('admin.access');
}

function client_ip(): string {
    return (string)($_SERVER['REMOTE_ADDR'] ?? '?');
}

// ---------- Protokoll ----------

/** Eintrag ins Protokoll. $level: info | warn | security */
function audit(string $action, string $detail = '', string $level = 'info', ?array $user = null): void {
    try {
        $u = $user ?? current_user();
        site_db()->prepare('INSERT INTO audit_log (user_id, username, action, detail, level, ip, agent) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
            $u['id'] ?? null, $u['username'] ?? '', mb_substr($action, 0, 120), mb_substr($detail, 0, 500), $level,
            client_ip(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160),
        ]);
        // Protokoll begrenzen (auch ohne Cron): IP und Browser-Kennung nach 90 Tagen leeren, Einträge nach der eingestellten Frist löschen
        if (random_int(1, 50) === 1) { require_once __DIR__ . '/logs.php'; log_prune_audit(); }
    } catch (Throwable $e) { /* Protokoll darf nie die Seite stoppen */ }
    // 9.6: zusätzlich ins einheitliche Ereignis-Log und – bei Verwaltungs-Aktionen – ins Audit-Log (inc/core/logs.php); das alte Protokoll bleibt
    try { require_once __DIR__ . '/logs.php'; log_from_audit($action, $detail, $level, $u ?? null); } catch (Throwable $e) { /* nie die Seite stoppen */ }
}

/** Kompatibel zur Vorversion */
function auth_log(string $event, ?string $user = null): void {
    $level = preg_match('/fehl|abgelehnt|gesperrt/i', $event) ? 'security' : 'info';
    audit($event, '', $level, $user !== null && !current_user() ? ['id' => null, 'username' => $user] : null);
}

// ---------- Sperre bei Fehlversuchen ----------

function auth_locked_seconds(): int {
    $st = site_db()->prepare('SELECT count, last FROM login_attempts WHERE ip = ?');
    $st->execute([client_ip()]);
    $f = $st->fetch();
    if (!$f || $f['count'] < AUTH_MAX_FAILS) return 0;
    return max(0, $f['last'] + AUTH_LOCK_SECONDS - time());
}

function auth_register_fail(): void {
    $db = site_db();
    $db->prepare('INSERT INTO login_attempts (ip, count, last) VALUES (:ip, 1, :t)
                  ON CONFLICT(ip) DO UPDATE SET count = CASE WHEN :t - last > :lock THEN 1 ELSE count + 1 END, last = :t')
       ->execute([':ip' => client_ip(), ':t' => time(), ':lock' => AUTH_LOCK_SECONDS]);
    $db->prepare('DELETE FROM login_attempts WHERE last < ?')->execute([time() - 86400]);
}


function auth_clear_fails(): void {
    site_db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([client_ip()]);
}

// 9.4: Bremse je Konto (gegen verteiltes Durchprobieren von vielen IPs) – ab AUTH_ACC_FREE Fehlversuchen wachsende Wartezeit
const AUTH_ACC_FREE = 8;          // so viele Fehlversuche je Konto ohne Wartezeit
const AUTH_ACC_MAX_WAIT = 900;    // höchstens 15 Minuten
function auth_acc_key(string $username): string { return 'u:' . substr(hash('sha256', mb_strtolower(trim($username))), 0, 40); }
function auth_account_wait(string $username): int {
    $st = site_db()->prepare('SELECT count, last FROM login_attempts WHERE ip = ?');
    $st->execute([auth_acc_key($username)]);
    $f = $st->fetch();
    if (!$f || (int)$f['count'] < AUTH_ACC_FREE) return 0;
    $wait = min(AUTH_ACC_MAX_WAIT, 30 * (2 ** min(10, (int)$f['count'] - AUTH_ACC_FREE)));
    return max(0, (int)$f['last'] + $wait - time());
}
function auth_account_fail(string $username, ?array $row = null): void {
    $db = site_db(); $k = auth_acc_key($username);
    $db->prepare('INSERT INTO login_attempts (ip, count, last) VALUES (:ip, 1, :t)
                  ON CONFLICT(ip) DO UPDATE SET count = CASE WHEN :t - last > 3600 THEN 1 ELSE count + 1 END, last = :t')
       ->execute([':ip' => $k, ':t' => time()]);
    $st = $db->prepare('SELECT count FROM login_attempts WHERE ip = ?'); $st->execute([$k]); $n = (int)$st->fetchColumn();
    if ($row && $n >= AUTH_ACC_FREE && $n % AUTH_ACC_FREE === 0) {   // Hinweis im Sicherheitsprotokoll (Admin → Protokoll)
        audit('Viele Fehlversuche für ein Konto', $n . ' Fehlversuche in kurzer Zeit (verschiedene IPs möglich) – Konto wird gebremst', 'security', ['id' => $row['id'] ?? null, 'username' => $username]);
        auth_push_warn();
    }
}
/** GhostPush an die Besitzerin (neutral, ohne Namen; nie die Anmeldung stören) */
function auth_push_warn(string $art = 'login_angriff'): void {
    try { require_once APP_ROOT . '/inc/modules/ghostpush.php'; gpush_melden($art); } catch (Throwable $e) { /* optional */ }
}
function auth_account_clear(string $username): void { site_db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([auth_acc_key($username)]); }

/*
 * Zähler der zweiten Anmeldestufe (App-Code, Wiederherstellungscode, Passkey): je Konto und je IP, getrennt von den Zählern oben. Er steigt nur,
 * wenn die erste Stufe schon bestanden ist. Keine feste Sperre, nur eine wachsende Wartezeit auf Codes (Passkeys bleiben möglich). Den
 * Konto-Zähler leert nur eine VOLLSTÄNDIGE Anmeldung dieses Kontos; der IP-Zähler läuft nur über die Zeit ab.
 */
const AUTH_2F_IP_FREE = 30;       // je IP großzügiger (geteilte Anschlüsse); je Konto gilt AUTH_ACC_FREE
function auth_2fa_keys(int $uid): array { return ['f2u:' . $uid, 'f2i:' . substr(hash('sha256', client_ip()), 0, 36)]; }
function auth_2fa_row(string $k): array {
    $st = site_db()->prepare('SELECT count, last FROM login_attempts WHERE ip = ?');
    $st->execute([$k]);
    $f = $st->fetch();
    $st->closeCursor();
    return $f ? [(int)$f['count'], (int)$f['last']] : [0, 0];
}
/** Restliche Wartezeit eines Zählers bei $free freien Versuchen */
function auth_2fa_left(int $count, int $last, int $free): int {
    if ($count < $free || time() - $last > 3600) return 0;
    return max(0, $last + min(AUTH_ACC_MAX_WAIT, 30 * (2 ** min(10, $count - $free))) - time());
}
function auth_2fa_wait(int $uid): int {
    $left = 0;
    foreach (auth_2fa_keys($uid) as $i => $k) { [$c, $l] = auth_2fa_row($k); $left = max($left, auth_2fa_left($c, $l, $i === 0 ? AUTH_ACC_FREE : AUTH_2F_IP_FREE)); }
    return $left;
}
/**
 * Versuch VOR der Prüfung atomar zählen (auch bei vielen gleichzeitigen Anfragen nie mehr als erlaubt): geschrieben wird nur, wenn der Zähler
 * noch so dasteht wie gelesen. true = darf prüfen. Bei richtigem Code nimmt auth_2fa_release() den Versuch wieder zurück – samt Zeitstempel,
 * sonst begänne für alle an dieser IP die Wartezeit von vorn.
 */
function auth_2fa_claim(int $uid): bool {
    $db = site_db();
    $taken = [];
    foreach (auth_2fa_keys($uid) as $i => $k) {
        $db->prepare('INSERT OR IGNORE INTO login_attempts (ip, count, last) VALUES (?, 0, ?)')->execute([$k, time()]);
        $ok = false;
        for ($try = 0; $try < 100; $try++) {
            [$c, $l] = auth_2fa_row($k);
            if (auth_2fa_left($c, $l, $i === 0 ? AUTH_ACC_FREE : AUTH_2F_IP_FREE) > 0) break;
            $up = $db->prepare('UPDATE login_attempts SET count = ?, last = ? WHERE ip = ? AND count = ? AND last = ?');
            $new = [time() - $l > 3600 ? 1 : $c + 1, time()];
            $up->execute([$new[0], $new[1], $k, $c, $l]);
            if ($up->rowCount() === 1) { $ok = true; break; }
        }
        if (!$ok) { auth_2fa_release_keys($taken); return false; }
        $taken[$k] = [$new[0], $new[1], $l];
    }
    $GLOBALS['__auth_2fa_taken'][$uid] = $taken;
    return true;
}
/** $taken: Zähler => [eigener Stand, eigene Zeit, Zeit davor]; die alte Zeit kommt nur zurück, wenn seitdem niemand gezählt hat (last zuerst: MySQL
 *  rechnet in SET der Reihe nach) */
function auth_2fa_release_keys(array $taken): void {
    foreach ($taken as $k => [$n, $t, $old])
        site_db()->prepare('UPDATE login_attempts SET last = CASE WHEN last = ? AND count = ? THEN ? ELSE last END, count = count - 1 WHERE ip = ? AND count > 0')->execute([$t, $n, $old, $k]);
}
function auth_2fa_release(int $uid): void {
    auth_2fa_release_keys($GLOBALS['__auth_2fa_taken'][$uid] ?? []);
    unset($GLOBALS['__auth_2fa_taken'][$uid]);
}
/** Fehlversuch ohne vorheriges Zählen (Passkey) */
function auth_2fa_fail(int $uid): void {
    foreach (auth_2fa_keys($uid) as $k)
        site_db()->prepare('INSERT INTO login_attempts (ip, count, last) VALUES (:ip, 1, :t)
                      ON CONFLICT(ip) DO UPDATE SET count = CASE WHEN :t - last > 3600 THEN 1 ELSE count + 1 END, last = :t')
             ->execute([':ip' => $k, ':t' => time()]);
    auth_2fa_warn($uid);
}
/** Ab AUTH_ACC_FREE Fehlversuchen beim zweiten Faktor: Protokoll und Hinweis an die Person, höchstens einmal je 24 Stunden */
function auth_2fa_warn(int $uid): void {
    if (auth_2fa_row(auth_2fa_keys($uid)[0])[0] < AUTH_ACC_FREE) return;
    $db = site_db(); $k = 'f2n:' . $uid;
    $st = $db->prepare('INSERT OR IGNORE INTO login_attempts (ip, count, last) VALUES (?, 0, ?)');
    $st->execute([$k, time()]);
    if ($st->rowCount() !== 1) {
        $up = $db->prepare('UPDATE login_attempts SET last = ? WHERE ip = ? AND last <= ?');
        $up->execute([time(), $k, time() - 86400]);
        if ($up->rowCount() !== 1) return;
    }
    $u = user_load($uid);
    if (!$u) return;
    audit('Viele Fehlversuche für ein Konto', 'beim zweiten Faktor in kurzer Zeit – Codes werden gebremst, Hinweis verschickt', 'security', ['id' => $uid, 'username' => $u['username']]);
    auth_push_warn('login_faktor');
    security_notice($u, 'Jemand kennt dein Passwort, bitte ändere es',
        'Bei der Anmeldung an deinem Konto wurde der zweite Faktor mehrfach falsch eingegeben. Jemand kennt dein Passwort, bitte ändere es.' . "\n"
        . 'Warst du es selbst, musst du nur kurz warten; die Anmeldung mit Passkey bleibt möglich.' . "\n");
}
function auth_2fa_clear(int $uid): void { site_db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([auth_2fa_keys($uid)[0]]); }

/* Passkey-Anfragen: eigene, großzügige Bremse je IP. Falsche PASSWÖRTER sperren den Passkey-Weg nie (Signaturen lassen sich nicht raten). */
const AUTH_PK_MAX = 30;
const AUTH_PK_LOCK = 600;
function auth_pk_key(): string { return 'pk:' . substr(hash('sha256', client_ip()), 0, 36); }
function auth_pk_wait(): int {
    [$c, $l] = auth_2fa_row(auth_pk_key());
    return $c < AUTH_PK_MAX ? 0 : max(0, $l + AUTH_PK_LOCK - time());
}
function auth_pk_fail(): void {
    site_db()->prepare('INSERT INTO login_attempts (ip, count, last) VALUES (:ip, 1, :t)
                      ON CONFLICT(ip) DO UPDATE SET count = CASE WHEN :t - last > :lock THEN 1 ELSE count + 1 END, last = :t')
         ->execute([':ip' => auth_pk_key(), ':t' => time(), ':lock' => AUTH_PK_LOCK]);
}

// ---------- Konten ----------

/**
 * 9.6 (Mailcow): Namen der Systemadressen (admin@, contact@, no-reply@ …) – für NEUE Benutzernamen gesperrt, damit kein Konto
 * „admin“ die Adresse admin@<domain> bekommt. Bestehende Konten bleiben, bekommen aber nie diese Adresse (MAIL_RESERVED, inbox.php).
 */
const USERNAME_RESERVED = ['admin', 'contact', 'mail', 'postmaster', 'abuse', 'no-reply', 'noreply', 'hostmaster', 'webmaster', 'root', 'security'];
/** reserviert: Systemadressen + „club“/„club_…“ (R7: Namen der Club-Dienstkonten in GhostSocials – niemand kann sie belegen oder nachahmen) */
function auth_username_reserved(string $user): bool {
    $u = mb_strtolower(trim($user));
    return in_array($u, USERNAME_RESERVED, true) || $u === 'club' || str_starts_with($u, 'club_') || auth_username_mail_held($u);
}
/**
 * ✉️ <name>@<Hauptdomain> gehört schon einem GhostMail-Postfach eines anderen Kontos (inc/modules/mailreg.php) → Name für neue Konten gesperrt,
 * sonst bekäme das neue Konto beim Mailcow-Abgleich kein bzw. das fremde Postfach. Fehler beim Nachsehen → nicht gesperrt (Abgleich schützt zusätzlich).
 */
function auth_username_mail_held(string $user): bool {
    try {
        if (!function_exists('mrg_username_held')) require_once __DIR__ . '/../modules/mailreg.php';
        return mrg_username_held($user);
    } catch (Throwable $e) { return false; }
}

/** Name eines gelöschten Kontos, noch in der Sperrfrist (inc/modules/namenssperre.php)? Lässt es sich nicht prüfen, gilt der Name als gesperrt. */
function auth_username_sperrfrist(string $user): bool {
    try { require_once __DIR__ . '/../modules/namenssperre.php'; return ns_name_gesperrt($user); }
    catch (Throwable $e) { error_log('namenssperre: ' . $e->getMessage()); return true; }
}

/** Prüft Benutzername/Passwort-Regeln, liefert Fehlermeldung oder '' */
function auth_validate(string $user, string $pass, string $pass2): string {
    if (!preg_match('/^[\p{L}\p{N}_.\-]{3,32}$/u', $user)) return 'Benutzername: 3–32 Zeichen (Buchstaben, Zahlen, _ . -).';
    if (auth_username_reserved($user)) return 'Dieser Benutzername ist für Systemadressen reserviert – bitte einen anderen wählen.';
    if (roles_su_name_blocked($user)) return 'Den Benutzernamen gibt es schon.';   // 👑 Name auf der RootAdmin-Liste (inc/core/roles.php)
    return auth_validate_password($pass, $pass2, $user);
}

function auth_validate_password(string $pass, string $pass2, string $user = ''): string {
    $pol = password_policy();
    if (mb_strlen($pass) < $pol['min']) return 'Das Passwort muss mindestens ' . $pol['min'] . ' Zeichen lang sein.';
    $classes = (int)preg_match('/[a-z]/', $pass) + (int)preg_match('/[A-Z]/', $pass) + (int)preg_match('/\d/', $pass) + (int)preg_match('/[^A-Za-z0-9]/', $pass);
    if ($classes < $pol['classes']) return 'Das Passwort braucht mindestens ' . $pol['classes'] . ' der 4 Zeichenarten (klein, GROSS, Ziffer, Sonderzeichen).';
    if ($pol['common'] && password_is_common($pass)) return 'Dieses Passwort ist zu verbreitet – bitte ein anderes wählen.';
    if ($pass !== $pass2) return 'Die beiden Passwörter stimmen nicht überein.';
    if ($user !== '' && mb_strtolower($pass) === mb_strtolower($user)) return 'Passwort und Benutzername dürfen nicht gleich sein.';
    return '';
}

/** Neues Konto anlegen (Standard: Administrator-Rolle). Liefert die ID. */
function auth_create(string $user, string $pass, int $role_id = 1, string $display = ''): int {
    // letzte Sperre für jeden Weg (Einrichtung, Einladung, Registrierung, Discord, Zentrale): nie ein Name von der RootAdmin-Liste
    if (roles_su_name_blocked($user)) throw new InvalidArgumentException('Den Benutzernamen gibt es schon.');
    if (auth_username_sperrfrist($user)) throw new InvalidArgumentException('Den Benutzernamen gibt es schon.');   // derselbe Text wie bei vergebenen Namen: niemand soll erfahren, dass es hier eine Löschung gab
    // Kontonummern werden nie wiederverwendet (Sperren, GhostID gn_<Nummer> und Bann-Verknüpfungen hängen an der Nummer): SQLite-AUTOINCREMENT
    // vergibt nie doppelt, ältere MySQL/MariaDB (< 8.0 / < 10.2.4) setzen den Zähler nach einem Neustart aber auf MAX(id)+1 zurück. Deshalb merkt
    // sich die Webseite die höchste je vergebene Nummer (users_id_hwm) und legt auf MySQL bei Bedarf mit ausdrücklicher Nummer darüber an.
    $hash = password_hash($pass, PASSWORD_DEFAULT);
    $hwm = auth_users_hwm();
    $max = (int)site_db()->query('SELECT COALESCE(MAX(id), 0) FROM users')->fetchColumn();
    if ($max < $hwm) {   // auch SQLite: nach Export/Import kann sqlite_sequence zurückgesetzt sein
        site_db()->prepare('INSERT INTO users (id, username, display_name, password_hash, role_id) VALUES (?, ?, ?, ?, ?)')
                 ->execute([$hwm + 1, $user, $display, $hash, $role_id]);
        $id = $hwm + 1;
    } else {
        site_db()->prepare('INSERT INTO users (username, display_name, password_hash, role_id) VALUES (?, ?, ?, ?)')
                 ->execute([$user, $display, $hash, $role_id]);
        $id = (int)site_db()->lastInsertId();
    }
    if ($id <= $hwm) {   // Nummer schon einmal vergeben → nicht verwenden (darf mit dem Schutz oben nie passieren; Rückfall statt stiller Übernahme)
        site_db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        throw new RuntimeException('Kontonummer wäre doppelt vergeben – bitte erneut versuchen.');
    }
    auth_users_hwm_raise($id);
    site_db()->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$id, $role_id]);
    return $id;
}

/** Höchste je vergebene Kontonummer (beim ersten Aufruf aus MAX(id) übernommen – frühere Lücken lassen sich nicht mehr erkennen). */
function auth_users_hwm(): int {
    // frisch aus der Datenbank, nicht aus dem Zwischenspeicher der Anfrage – eine gleichzeitige Anlage kann die Marke inzwischen erhöht haben
    $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute(['users_id_hwm']);
    $v = (string)($st->fetchColumn() ?: ''); $st->closeCursor();
    if ($v !== '' && ctype_digit($v)) return (int)$v;
    $max = (int)site_db()->query('SELECT COALESCE(MAX(id), 0) FROM users')->fetchColumn();
    set_setting('users_id_hwm', (string)$max);
    return $max;
}

/** Marke nur anheben, nie senken: bei gleichzeitigen Anlagen darf die kleinere Nummer die größere nicht überschreiben (beide Seiten numerisch – SQLite vergleicht sonst Zahl mit Text) */
function auth_users_hwm_raise(int $id): void {
    site_db()->prepare("UPDATE settings SET value = ? WHERE key = 'users_id_hwm' AND (value + 0) < (? + 0)")->execute([(string)$id, (string)$id]);
    $cache = &setting_cache();
    $cache['users_id_hwm'] = (string)max($id, (int)($cache['users_id_hwm'] ?? 0));
}

/** Kompatibel zur Vorversion: erstes/ältestes Administrator-Konto */
function auth_account(): ?array {
    // Besitzerin = ältestes Konto mit der Rolle 1 (Admin) – auch wenn es weitere Rollen hat (user_roles); Rolle 1 an ein älteres Konto
    // zu geben, verweigert roles_assign_why() (würde die Besitzerin ändern)
    $id = auth_owner_id();
    return $id ? user_load($id) : null;
}
/** ID der Besitzerin (0 = noch keine) – nur die Abfrage, ohne user_load (roles_is_superuser braucht sie ohne Rechte-Auflösung, sonst Rekursion) */
function auth_owner_id(): int {
    return (int)site_db()->query('SELECT MIN(id) FROM users WHERE role_id = 1 OR id IN (SELECT user_id FROM user_roles WHERE role_id = 1)')->fetchColumn();
}

/** Liefert true (angemeldet), false (falsch) oder '2fa' (Passwort ok, Code nötig) */
function auth_login(string $username, string $pass, bool $remember) {
    $st = site_db()->prepare('SELECT id, password_hash, active FROM users WHERE username = ? COLLATE NOCASE');
    $st->execute([$username]);
    $row = $st->fetch();
    if (auth_account_wait($username) > 0) {   // 9.4: Konto gerade gebremst – Passwort wird gar nicht erst geprüft
        auth_register_fail();
        audit('Login abgelehnt (Konto gebremst)', 'Benutzername: ' . mb_substr($username, 0, 40), 'security', ['id' => $row['id'] ?? null, 'username' => $username]);
        usleep(random_int(200000, 500000));
        return false;
    }
    $ok = $row && password_verify($pass, $row['password_hash']);
    $exp = $ok ? user_load((int)$row['id']) : null;
    if ($exp && user_expired($exp)) {
        auth_register_fail();
        audit('Login abgelehnt (Konto abgelaufen)', 'Benutzername: ' . mb_substr($username, 0, 40), 'security', ['id' => $row['id'], 'username' => $username]);
        return false;
    }
    if ($ok && !$row['active']) {   // 9.6: gebannt/gesperrt? Abgelaufene Sperre sofort aufheben, sonst Bann für bann.php merken
        try { auth_session(); require_once APP_ROOT . '/inc/modules/bans.php'; if (ban_login_check((int)$row['id'])) $row['active'] = 1; } catch (Throwable $e) { /* ohne Bann-Tabellen wie bisher */ }
    }
    if (!$ok || !$row['active']) {
        auth_register_fail();
        if (!$ok) auth_account_fail($username, $row ?: null);
        audit($ok ? 'Login abgelehnt (Konto deaktiviert)' : 'Login fehlgeschlagen', 'Benutzername: ' . mb_substr($username, 0, 40), 'security', ['id' => $row['id'] ?? null, 'username' => $username]);
        usleep(random_int(400000, 900000)); // bremst automatisches Durchprobieren
        return false;
    }
    if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
        site_db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($pass, PASSWORD_DEFAULT), $row['id']]);
    }
    $u = user_load((int)$row['id']);
    if (twofa_login_factors($u, 'password') > 0) {   // 9.7: Code, Passkey oder Sicherheitsschlüssel – so viele Arten, wie die Sicherheitsstufe verlangt
        auth_pending_begin($u, $remember, ['password']);
        return '2fa';
    }
    // 🔐 Besitzerin mit Schalter „Anmeldung ohne 2FA“ (inc/core/twofa.php): nur Passwort – die Anmeldung gilt als NICHT 2FA-bewiesen
    // (Faktoren = nur „password“); Änderungen mit Rechten und der feste Boden fragen den zweiten Faktor später ab.
    $skip = sec_required($u) > 0;
    auth_finish_login($u, $remember, $skip ? 'ohne zweiten Faktor (Schalter der Besitzerin)' : '', ['password']);
    if ($skip) $_SESSION['auth']['no2fa'] = true;   // bleibt an DIESER Sitzung (twofa_session_unproved), bis 2FA nachgereicht ist
    if ($skip) audit('Anmeldung ohne zweiten Faktor', 'Schalter „Anmeldung ohne 2FA“ der Besitzerin – heikle Aktionen fragen 2FA ab', 'security', $u);
    return true;
}

/** 9.7: erster Schritt geschafft (Passwort, Discord oder Passkey ohne Passwort), weitere Faktoren offen */
function auth_pending_begin(array $u, bool $remember, array $done): void {
    auth_session();
    session_regenerate_id(true);
    $_SESSION['auth_pending'] = ['uid' => (int)$u['id'], 'remember' => $remember, 't' => time(), 'tries' => 0, 'done' => array_values(array_unique($done)), 'rec' => false];
}
/** Offene Anmeldung (höchstens 5 Minuten alt) oder null */
function auth_pending(): ?array {
    $p = $_SESSION['auth_pending'] ?? null;
    if (!is_array($p) || time() - (int)($p['t'] ?? 0) > 300) { unset($_SESSION['auth_pending']); return null; }
    $p['done'] = (array)($p['done'] ?? ['password']);
    return $p;
}
/** Faktor eintragen ('totp', 'passkey', 'key' oder 'recovery' = Wiederherstellungscode ersetzt EINEN Faktor) → [Benutzer, fertig?] */
function auth_pending_add(string $factor): array {
    $p = auth_pending();
    if (!$p) return [null, false];
    $u = user_load((int)$p['uid']);
    if ($factor === 'recovery') $p['rec'] = true; elseif (!in_array($factor, $p['done'], true)) $p['done'][] = $factor;
    $_SESSION['auth_pending'] = $p;
    return [$u, $u && sec_satisfied(sec_required($u), $p['done'], !empty($p['rec']))];
}
/** Reife des gerade benutzten zweiten Faktors in der offenen Anmeldung vermerken ($ripeAt = Spalte *_ripe / ripe_at) */
function auth_pending_ripe(int $ripeAt): void {
    if (empty($_SESSION['auth_pending'])) return;
    if (ks_ripe($ripeAt)) $_SESSION['auth_pending']['ripe_hit'] = true;
    else $_SESSION['auth_pending']['unripe_at'] = max($ripeAt, (int)($_SESSION['auth_pending']['unripe_at'] ?? 0));
}
/** Offene Anmeldung abschließen (nach auth_pending_add() mit fertig = true) */
function auth_pending_finish(array $u, string $how): void {
    $p = auth_pending() ?? ['remember' => false, 'done' => ['password'], 'rec' => false];
    auth_finish_login($u, !empty($p['remember']), $how, $p['done'], !empty($p['rec']));
    // nur mit einem noch unreifen Faktor entstanden? Dann gibt es in dieser Sitzung keine Ausnahme ohne Bestätigung (kontoschutz.php)
    if (!empty($p['unripe_at']) && empty($p['ripe_hit'])) $_SESSION['auth']['unripe_until'] = (int)$p['unripe_at'];
    if (!empty($p['pk_uv'])) twofa_pk_mark($u);   // eigener Passkey mit Nutzerprüfung in dieser Anmeldung – erst jetzt, wenn alle Faktoren da sind
}

/** Anmeldung abschließen (nach Passwort bzw. Zwei-Faktor-Code) */
function auth_finish_login(array $u, bool $remember, string $how = '', array $factors = ['password'], bool $recovery = false): void {
    site_db()->prepare("UPDATE users SET last_login = datetime('now','localtime'), last_ip = ? WHERE id = ?")->execute([client_ip(), $u['id']]);
    // Passwort zu alt? → beim nächsten Seitenaufruf Wechsel erzwingen
    $age = password_policy()['max_age'];
    if ($age > 0 && strtotime($u['password_changed']) < time() - $age * 86400) site_db()->prepare('UPDATE users SET must_change_pw = 1 WHERE id = ?')->execute([$u['id']]);
    unset($_SESSION['auth_pending']);
    try { roles_sync_managed((int)$u['id']); } catch (Throwable $e) { error_log('roles_sync_managed: ' . $e->getMessage()); }   // verwaltete Rollen (18+, VRChat, Supporter, Creator)
    auth_start_session(user_load((int)$u['id']), $remember);
    $_SESSION['auth']['factors'] = array_values(array_unique($factors));   // 9.7: womit angemeldet (für OIDC-Freigaben nach Sicherheitsstufe)
    $_SESSION['auth']['rec'] = $recovery;
    unset($_SESSION['auth']['no2fa'], $_SESSION['auth']['mfa_at'], $_SESSION['gn_lock'], $_SESSION['pk_uv'], $_SESSION['pk_proof']);   // neue Anmeldung: Stand nur aus DIESER Anmeldung (auth_login setzt no2fa danach)
    auth_clear_fails();
    auth_account_clear((string)$u['username']);
    auth_2fa_clear((int)$u['id']);
    unset($_SESSION['auth']['unripe_until']);
    $st = site_db()->prepare('SELECT pw_ripe FROM users WHERE id = ?'); $st->execute([(int)$u['id']]);
    $pr = (int)$st->fetchColumn(); $st->closeCursor();
    if (!ks_ripe($pr) && array_values($factors) === ['password'] && !$recovery) $_SESSION['auth']['unripe_until'] = $pr;   // gerade erst gesetztes Passwort
    $_SESSION['auth']['login_at'] = time();   // Zeitpunkt DIESER Anmeldung (bleibt bei neuen Sitzungs-Zeilen erhalten)
    if (array_intersect($factors, ['discord', 'telegram'])) $_SESSION['auth']['ext_at'] = time(); else unset($_SESSION['auth']['ext_at']);
    // eine gerade erst hinzugefügte Telegram-Verknüpfung meldet an, zählt aber 24 h nicht als Bestätigung – außer es gibt keinen anderen reifen Nachweis
    if (in_array('telegram', $factors, true) && ($ripe = ks_tg_unripe_until((int)$u['id'])) > 0) {
        unset($_SESSION['auth']['ext_at']);
        if (array_values($factors) === ['telegram']) $_SESSION['auth']['unripe_until'] = $ripe;
    }
    audit('Login', trim(($remember ? 'angemeldet bleiben' : '') . ($how ? ' · ' . $how : ''), ' ·'), 'info', $u);
}

function auth_start_session(array $u, bool $remember = false): void {
    auth_session();
    session_regenerate_id(true);
    $prev = is_array($_SESSION['auth'] ?? null) ? $_SESSION['auth'] : [];
    $_SESSION['auth'] = ['uid' => (int)$u['id'], 'version' => (int)$u['session_version'], 'last' => time(), 'since' => time(), 'remember' => $remember, 'sid' => session_row_create((int)$u['id'], $remember)];
    // 🔐 Review 2026-12-13: neue Sitzungs-Zeile für DASSELBE Konto (eigenes Passwort geändert, „andere Geräte abmelden“ …) behält, womit die
    // Anmeldung bewiesen wurde – vorher gingen Faktoren UND die Markierung „ohne 2FA“ verloren (Umgehung des 2FA-Hebels)
    if ((int)($prev['uid'] ?? 0) === (int)$u['id']) foreach (['factors', 'rec', 'no2fa', 'mfa_at', 'login_at', 'ext_at', 'unripe_until'] as $k) if (array_key_exists($k, $prev)) $_SESSION['auth'][$k] = $prev[$k];
    current_user(true);   // Zwischenspeicher auffrischen
    if ($remember) {
        $p = session_get_cookie_params();
        setcookie(session_name(), session_id(), ['expires' => time() + AUTH_REMEMBER, 'path' => $p['path'], 'httponly' => true, 'samesite' => 'Lax', 'secure' => $p['secure']]);
    }
}

function auth_logout(): void {
    auth_session();
    // phpMyAdmin-Sitzung (pma.php) endet mit der Abmeldung der Webseite
    try { require_once APP_ROOT . '/inc/modules/pma.php'; pma_signon_end(); } catch (Throwable $e) { /* nie die Abmeldung stoppen */ }
    // 🔞 Darkroom: Tor-Sitzungen aus dieser Anmeldung enden mit ihr (inc/modules/darkroom.php)
    try { if (!empty($_SESSION['auth']['sid'])) { require_once APP_ROOT . '/inc/modules/darkroom.php'; dr_revoke_ws((string)$_SESSION['auth']['sid']); } } catch (Throwable $e) { /* nie die Abmeldung stoppen */ }
    try { if (!empty($_SESSION['auth']['sid']) && setting('ghostsearch_schema', '0') === '1') { require_once APP_ROOT . '/inc/modules/ghostsearch.php'; gs_revoke_ws((string)$_SESSION['auth']['sid']); } } catch (Throwable $e) { /* nie die Abmeldung stoppen */ }
    // 🛠 GhostChat-Admin: Tor-Sitzungen aus dieser Anmeldung enden mit ihr (inc/modules/chatadmin.php)
    try { if (!empty($_SESSION['auth']['sid'])) { require_once APP_ROOT . '/inc/modules/chatadmin.php'; mxa_revoke_ws((string)$_SESSION['auth']['sid']); } } catch (Throwable $e) { /* nie die Abmeldung stoppen */ }
    if (!empty($_SESSION['auth']['sid'])) site_db()->prepare('DELETE FROM user_sessions WHERE id = ?')->execute([$_SESSION['auth']['sid']]);
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'httponly' => true, 'samesite' => 'Lax', 'secure' => $p['secure']]);
    session_destroy();
    current_user(true);
}

/**
 * Alle Sitzungen eines Benutzers beenden (z. B. nach Passwortwechsel). $keepPush = true nur bei reinen Rollen-/Rechteänderungen: sonst
 * gehen mit den Sitzungen auch die Push-Geräte (Bann, Deaktivierung, „alle Geräte abmelden“, Passwort, Konto-Schutz).
 */
function user_bump_sessions(int $uid, bool $keepPush = false): void {
    site_db()->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$uid]);
    site_db()->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$uid]);
    try { require_once APP_ROOT . '/inc/modules/darkroom.php'; dr_revoke_user($uid); } catch (Throwable $e) { /* 🔞 Tor prüft die Sitzung ohnehin alle 2 min */ }
    try { if (setting('ghostsearch_schema', '0') === '1') { require_once APP_ROOT . '/inc/modules/ghostsearch.php'; gs_revoke_user($uid); } } catch (Throwable $e) { /* GhostSearch: Tor prüft ohnehin spätestens nach 45 s */ }
    try { require_once APP_ROOT . '/inc/modules/chatadmin.php'; mxa_revoke_user($uid); } catch (Throwable $e) { /* 🛠 Tor prüft die Sitzung ohnehin jede Minute */ }
    try { require_once APP_ROOT . '/inc/modules/sozapi.php'; sozapi_user_changed($uid, 'sessions'); } catch (Throwable $e) { /* GhostSocials-Meldung ist optional – der Abgleich holt es nach */ }
    try { require_once APP_ROOT . '/inc/modules/ghostpush.php'; if ($keepPush) gpush_rights_changed($uid); else gpush_revoke_user($uid); } catch (Throwable $e) { /* GhostPush: der Server-Abgleich holt es nach */ }
}

// ---------- Schutz für Seiten & Formulare ----------

/** Seite mit 403/404/503 … beenden (9.3: eigene Fehlerseiten, inc/core/errors.php). $icon bleibt der Kompatibilität wegen, $title wird nur noch bei unbekannten Codes genutzt. */
function render_notice_page(int $code, string $icon, string $title, string $text, bool $login_link = false): void {
    require_once __DIR__ . '/errors.php';
    $o = $login_link ? ['login' => true] : [];
    // Standardtexte der Fehlerseite nicht doppeln
    if ($text === 'Diese Seite gibt es nicht (mehr).' || $text === 'Diese Seite ist für deine Rolle nicht freigegeben.') $text = '';
    render_error_page($code, $text, $o);
}

/**
 * Bei jedem Seitenaufruf: Ersteinrichtung, Wartungsmodus und Zugriffsstufe der Seite prüfen.
 * Startet außerdem die Sitzung, bevor HTML ausgegeben wird.
 * $ownMaint = true: die Seite behandelt den Wartungsmodus selbst (nur labels.php: Widerruf und Löschen müssen immer gehen) – alle anderen Prüfungen bleiben.
 */
function auth_require_setup(bool $ownMaint = false): void {
    if (!auth_configured()) {
        header('Location: admin.php');
        exit;
    }
    $u = current_user();
    ip_block_check();
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($script === 'admin.php') return;
    if ($u && !empty($u['must_change_pw']) && empty($u['preview'])) {
        if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json' || $_SERVER['REQUEST_METHOD'] === 'POST') { http_response_code(403); exit('Bitte zuerst dein Passwort ändern.'); }
        header('Location: admin.php?tab=account&must=1');
        exit;
    }
    if (site_settings()['maintenance'] && !$ownMaint && !can('admin.access') && in_array($script, PAGE_ALWAYS_PUBLIC, true)) {
        $GLOBALS['__gn_wartung_pflicht'] = true;   // Pflichtseiten bleiben erreichbar – ohne Menü und ohne Verweise in gesperrte Bereiche (sitenav_inject)
    } elseif (site_settings()['maintenance'] && !$ownMaint && !can('admin.access')) {
        require_once __DIR__ . '/errors.php';
        $st = site_settings(); $until = $st['maintenance_until'] !== '' ? strtotime($st['maintenance_until']) : false;
        render_error_page(503, (string)$st['maintenance_message'], ['maintenance' => true, 'login' => !is_logged_in(), 'retry' => $until && $until > time() ? min(86400, $until - time()) : 300]);
    }
    if ($script !== 'index.php' && $script !== 'page.php') require_page_access($script);
}

/**
 * Pflicht- und Infoseiten: immer ohne Anmeldung erreichbar (§ 5 DDG, Art. 13 DSGVO; Regeln, Lizenzen und Offenlegung sollen alle lesen können).
 * Zugriffsstufe und Kategorie („Nur für Angemeldete“) in der Seitenverwaltung bestimmen hier nur noch, was im Menü steht. Nur jugendfreie Seiten
 * ohne persönliche Daten eintragen – moderation.php (eigene Entscheidungen) gehört nicht hierher.
 */
const PAGE_ALWAYS_PUBLIC = ['impressum.php', 'datenschutz.php', 'regeln.php', 'transparenz.php', 'infrastruktur.php', 'lizenzen.php'];
function page_always_public(array $p): bool {
    return ($p['kind'] ?? '') === 'file' && in_array($p['slug'] ?? '', PAGE_ALWAYS_PUBLIC, true);
}

/** Besitzerin 2026-12-30: auch für Gäste offen, selbst wenn die Kategorie „Nur für Angemeldete“ ist – über den Zugriff der einzelnen Seite weiter schließbar */
const PAGE_GUEST_OPEN = ['medien.php', 'fdroid.php', 'design.php', 'linkcheck.php', 'labels.php'];

/** Zugriffsstufe einer registrierten Seite prüfen */
function page_access_ok(array $page): bool {
    if (page_always_public($page)) return true;   // Impressum, Datenschutz, Regeln …: nie sperrbar
    if ($page['access'] === 'public') return true;
    $u = current_user();
    if (!$u) return false;
    if ($page['access'] === 'users' || $page['access'] === 'members' || $u['role_is_system']) return true;
    $allowed = array_filter(explode(',', (string)$page['allowed_roles']));
    foreach ($u['role_ids'] ?? [(int)$u['role_id']] as $rid) if (in_array((string)$rid, $allowed, true)) return true;   // irgendeine der Rollen
    return false;
}

function require_page_access(string $slug): void {
    $st = site_db()->prepare('SELECT * FROM pages WHERE slug = ?');
    $st->execute([$slug]);
    $page = $st->fetch();
    // Seiten in einer Kategorie „nur für Angemeldete“ sind für Gäste auch per direktem Link gesperrt
    if ($page && !is_logged_in() && !empty($page['category_id']) && !(($page['kind'] ?? '') === 'file' && in_array($slug, PAGE_GUEST_OPEN, true))) {
        try { $c = site_db()->prepare('SELECT members_only FROM page_categories WHERE id = ?'); $c->execute([(int)$page['category_id']]); if ((int)$c->fetchColumn() === 1) $page['access'] = 'members'; } catch (Throwable $e) { /* Spalte noch nicht da */ }
    }
    if (!$page || page_access_ok($page)) return;
    if (!is_logged_in()) {
        header('Location: admin.php?next=' . urlencode($slug . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '')));
        exit;
    }
    render_notice_page(403, '⛔', 'Kein Zugriff', 'Diese Seite ist für deine Rolle nicht freigegeben.');
}

/** Ganze Seite nur mit einem bestimmten Recht */
function require_permission(string $permission): void {
    auth_require_setup();
    if (is_logged_in() && can($permission)) return;   // ganze Seiten nie für Gäste ohne Konto (Gast-Rechte wirken nur über can() innerhalb einer Seite)
    if (!is_logged_in()) {
        header('Location: admin.php?next=' . urlencode(basename($_SERVER['SCRIPT_NAME']) . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '')));
        exit;
    }
    render_notice_page(403, '⛔', 'Kein Zugriff', 'Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS[$permission][0] ?? $permission) . '“.' . (function_exists('dbg_why_line') && ($w = dbg_why_line(current_user(), $permission)) !== '' ? ' ' . $w : ''));   // 🔍 debug.perm_explain: „Warum?“
}

/** Kompatibel zur Vorversion */
function require_admin_page(): void {
    require_permission('admin.access');
}

/** Herkunft laut Origin/Referer: true = eigene Seite, false = fremd (auch „null“), null = keiner der Köpfe da */
function request_origin_state(): ?bool {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) {
        if (!empty($_SERVER[$h])) {
            $src = strtolower((string)parse_url($_SERVER[$h], PHP_URL_HOST) . (parse_url($_SERVER[$h], PHP_URL_PORT) ? ':' . parse_url($_SERVER[$h], PHP_URL_PORT) : ''));
            return $host !== '' && $src === $host;
        }
    }
    return null;
}
/**
 * Formular kommt wirklich von dieser Seite? (Schutz gegen fremde Seiten, die im Namen eines Benutzers Formulare abschicken)
 * 9.4: Bei Änderungen (POST/PUT/PATCH/DELETE) mit Sitzung zählt das CSRF-Token der Sitzung (Feld „_csrf“ oder Kopf „X-CSRF-Token“,
 * automatisch eingesetzt von inc/core/websec.php); Origin/Referer werden zusätzlich geprüft, wenn vorhanden. Ohne Sitzung (Gäste,
 * z. B. Anmeldung) MUSS Origin oder Referer da sein und passen – fehlen beide, wird abgelehnt.
 */
function same_origin_request(): bool {
    $o = request_origin_state();
    if ($o === false) return false;
    $m = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($m, ['GET', 'HEAD', 'OPTIONS'], true)) return true;
    if (session_status() === PHP_SESSION_ACTIVE || auth_has_cookie()) { auth_session(); return csrf_valid(); }
    return $o === true;
}

/** Jede Änderung (POST) nur angemeldet, mit Recht und von der eigenen Seite – sonst Abbruch. */
function guard_post(?string $permission = null): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    if (!is_logged_in()) {
        http_response_code(403);
        header('Location: admin.php?next=' . urlencode(basename($_SERVER['SCRIPT_NAME'])) . '&denied=1');
        exit;
    }
    if (!same_origin_request()) {
        audit('Anfrage abgelehnt', (request_origin_state() === false ? 'Fremde Herkunft: ' . ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '') : 'CSRF-Token fehlt/falsch') . ' · ' . basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), 'security');
        http_response_code(403);
        exit('Anfrage abgelehnt (fremde Herkunft oder abgelaufenes Formular) – bitte die Seite neu laden und noch einmal versuchen.');
    }
    if ($permission !== null && !can($permission)) {
        audit('Aktion verweigert', 'Fehlendes Recht: ' . $permission . ' auf ' . basename($_SERVER['SCRIPT_NAME']), 'warn');
        render_notice_page(403, '⛔', 'Keine Berechtigung', 'Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS[$permission][0] ?? $permission) . '“.' . (function_exists('dbg_why_line') && ($w = dbg_why_line(current_user(), $permission)) !== '' ? ' ' . $w : ''));
    }
    // 🔐 2FA-Hebel (inc/core/twofa.php): Rolle „heikel“/„login“ oder Recht auf der 2FA-Liste → nur mit 2FA-bewiesener Anmeldung
    if (($why = twofa_guard(current_user(), $permission, twofa_request_action())) !== '') {
        audit('Aktion verweigert (2FA-Hebel)', ($permission ?? twofa_request_action()) . ' auf ' . basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) . ' – Anmeldung ohne zweiten Faktor', 'security');
        if (stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false) { http_response_code(403); header('Content-Type: application/json; charset=utf-8'); exit(json_encode(['error' => $why], JSON_UNESCAPED_UNICODE)); }
        http_response_code(303);   // zu „Mein Konto“ (Hinweis: mit 2FA neu anmelden) – seit 2026-12-19 keine Bestätigung im Nachhinein mehr
        header('Location: admin.php?tab=account&error=' . urlencode($why) . '#tfa-session');
        exit;
    }
}

// ---------- NSFW ----------

/** Gilt ein Link als NSFW? (Markierung am Link oder Kategorie-Name mit NSFW/Adult/18+/🔞) */
function is_nsfw_link(array $link, string $category = ''): bool {
    return !empty($link['nsfw']) || (bool)preg_match('/\b(nsfw|adult)\b|18\+|\x{1F51E}/iu', $category);
}

/**
 * Wird der Link angezeigt? NSFW-Links (Markierung/Kategorie) sieht NUR, wer das zentrale 18+-Tor besteht: angemeldet + v18_allowed() (Verified 18+,
 * eigener NSFW-Schalter, kein Ein-Klick-Privat, kein Not-Aus, 18+-Auszeit, Hebel-Stufe 1 „nur Team“; die Besitzerin zählt als Verified).
 * Der Schalter show_nsfw ist nur noch ein zusätzlicher globaler AUS-Schalter (aus → niemand sieht NSFW-Links) und macht NIE etwas für Gäste/
 * Ungeprüfte sichtbar (Besitzerin 2026-12-19, „NSFW in öffentlichen Bereichen“). Bewusst ohne Zwischenspeicher (kein Übertrag zwischen Betrachtern). Fehler → nein (fail closed).
 */
function nsfw_visible(array $link, string $category = ''): bool {
    if (!is_nsfw_link($link, $category)) return true;
    return nsfw_links_gate_ok();
}
function nsfw_links_gate_ok(): bool {
    try {
        if (!site_settings()['show_nsfw']) return false;   // globaler AUS-Schalter
        $u = current_user();
        if (!$u || empty($u['id'])) return false;
        require_once __DIR__ . '/../modules/age18acc.php';
        return v18_allowed($u);   // enthält Hebel-Stufe 1 (nur Team), Not-Aus, Ein-Klick-Privat, NSFW-Schalter, Auszeit
    } catch (Throwable $e) { return false; }
}
/** Kleine Leiste "Angemeldet als … / Login" für die Seiten */
function auth_corner(): void {
    echo site_i18n_tags();
    $u = current_user();
    require_once __DIR__ . '/tasks.php';
    tasks_pseudo_cron();   // fällige Hintergrund-Aufgaben nach dem Ausliefern
    site_banners(); ?>
    <div class="auth-corner">
        <?php if ($u): ?>
            <?php require_once __DIR__ . '/../modules/furhub.php'; $pfp = fh_avatar_img((int)$u['id'], 'ac-pfp'); ?>
            <a href="admin.php" title="<?php echo e(user_rank($u)['label']); ?>"><?php echo $pfp ?: '<span class="ac-dot" style="background: ' . e($u['role_color']) . ';"></span>'; ?><?php echo e(user_label($u)); ?></a>
        <?php else: ?>
            <a href="admin.php?next=<?php echo urlencode(basename($_SERVER['SCRIPT_NAME'])); ?>" title="Anmelden">Login</a>
        <?php endif; ?>
    </div>
    <style>
        .auth-corner { position: fixed; top: 12px; right: 14px; z-index: 50; font-family: inherit; }
        .auth-corner a { display: inline-flex; align-items: center; gap: 7px; padding: 5px 11px; font-size: .75rem; letter-spacing: 1.5px; text-transform: uppercase; text-decoration: none;
            color: #e2e8f0; background: rgba(4, 6, 9, 0.85); border: 1px solid rgba(56, 213, 230, 0.35); backdrop-filter: blur(6px); }
        .auth-corner a:hover { border-color: #38d5e6; color: #38d5e6; }
        .ac-dot { width: 8px; height: 8px; border-radius: 50%; box-shadow: 0 0 8px currentColor; }
        .ac-pfp { width: 22px; height: 22px; border-radius: 50%; margin: -3px 0; object-fit: cover; box-shadow: 0 0 0 1px rgba(56, 213, 230, 0.6); }
        @media (max-width: 640px) { .auth-corner { top: auto; bottom: 12px; } }
    </style>
    <script src="assets/js/gender.js" defer></script>
<?php }

// „Ansicht als Rolle“: nur lesen (inc/core/viewonly.php). Steht bewusst am Ende: hier ist alles geladen, aber noch kein Seitencode gelaufen.
vo_early();
