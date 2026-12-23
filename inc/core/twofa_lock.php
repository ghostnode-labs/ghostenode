<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔒 Sperre nach Leerlauf statt Abmelden (Besitzerin 2026-12-13: „Nach 60 Min Sperre, kein Logout.“) – eigene Umsetzung.
 *
 * Für wen: die Besitzerin, Konten mit Admin-Zugang (admin.access) und Konten der 2FA-Stufe „passkey“ (echte Rollen, nie die Vorschau).
 * Wo: immer in der Admin-Zentrale (TWOFA_LOCK_ADMIN_SCRIPTS); mit der Einstellung der Besitzerin „twofa_lock_site“ auf der ganzen
 * angemeldeten Seite (Schalter im 2FA-Hebel, Senken = Geräte-Freigabe wie die anderen Hebel).
 * Leerlauf: serverseitig (letzte Aktivität = Seitenaufruf, Formular oder Aktivitäts-Meldung von assets/js/lock.js; Hintergrund-Abfragen
 * zählen nie) – nach twofa_pk_idle() Minuten (5–120, Standard 60) wird die SITZUNG gesperrt, nicht abgemeldet.
 * Gesperrt: jede Anfrage im Bereich → 423 (JSON) bzw. eine Sperrseite – außer sperre.php (Entsperren), session.php, Abmelden
 * (admin.php action=logout) und dem Not-Aus (discord.php act=nsfw_off). Die offene Seite bleibt mit allen Eingaben unter der Sperr-Ebene.
 * Entsperren: Passkey/Windows Hello MIT Prüfung am Gerät (UV), oder – wenn die Stufe es erlaubt (nicht „passkey“) – Passwort + Code aus
 * der App (Konto ohne zweiten Faktor: Passwort). Fehlversuche bremsen (je IP, je Konto, je Sperre) und stehen im Audit-Log.
 */

/** Seiten der Admin-Zentrale: hier gilt die Sperre immer */
const TWOFA_LOCK_ADMIN_SCRIPTS = ['admin.php', 'pma.php', 'backup.php', 'socialbot.php'];
/** nie gesperrt: Entsperren selbst und der Sitzungs-Wächter (verlängert nichts, meldet nur die Restzeit) */
const TWOFA_LOCK_FREE_SCRIPTS = ['konto-zurueck.php', 'sperre.php', 'session.php'];
/** Fehlversuche je Sperre, danach 15 Minuten Pause (zusätzlich zur Bremse je IP und je Konto) */
const TWOFA_LOCK_MAX_TRIES = 8;
const TWOFA_LOCK_TRY_PAUSE = 900;

function twofa_lock_site(): bool { return setting('twofa_lock_site', '0') === '1'; }
function twofa_lock_script(): string { return basename((string)($_SERVER['SCRIPT_NAME'] ?? '')); }
function twofa_lock_in_scope(string $script): bool {
    if (in_array($script, TWOFA_LOCK_FREE_SCRIPTS, true)) return false;
    return in_array($script, TWOFA_LOCK_ADMIN_SCRIPTS, true) || twofa_lock_site();
}
/** gilt die Sperre für dieses Konto? (echtes Konto: Besitzerin, Admin-Zugang, Stufe „passkey“) */
function twofa_lock_applies(?array $u): bool {
    if (!$u || empty($u['id'])) return false;
    $full = user_load((int)$u['id']);
    if (!$full || empty($full['active'])) return false;
    return roles_is_owner($full) || in_array('admin.access', (array)($full['permissions'] ?? []), true) || twofa_level($full) === 'passkey';
}

/**
 * Stand der Sperre auswerten (und ggf. sperren). $activity = diese Anfrage zählt als Aktivität (nur wenn nicht gesperrt).
 * → ['applies', 'locked', 'left' (Sekunden bis zur Sperre), 'idle' (Minuten)]
 */
function twofa_lock_eval(?array $u, bool $activity = false, ?int $now = null): array {
    $idle = twofa_pk_idle();
    $out = ['applies' => false, 'locked' => false, 'left' => 0, 'idle' => $idle];
    if (session_status() !== PHP_SESSION_ACTIVE || !$u || empty($u['id']) || (int)($_SESSION['auth']['uid'] ?? 0) !== (int)$u['id'] || !twofa_lock_applies($u)) return $out;
    $now = $now ?? time();
    $r = $_SESSION['gn_lock'] ?? null;
    if (!is_array($r) || (int)($r['uid'] ?? 0) !== (int)$u['id']) $r = ['uid' => (int)$u['id'], 'last' => $now, 'locked' => 0, 'at' => 0, 'tries' => 0, 'try_at' => 0];
    if (empty($r['locked']) && $now - (int)$r['last'] > $idle * 60) {
        $r['locked'] = 1; $r['at'] = $now; $r['tries'] = 0;
        $_SESSION['gn_lock'] = $r;
        unset($_SESSION['pk_uv']);   // Stufe „passkey“: das Tor der Zentrale braucht nach der Sperre ohnehin eine neue Bestätigung mit UV
        audit('Sitzung gesperrt (Leerlauf)', $idle . ' Minuten ohne Aktivität – nicht abgemeldet', 'security', user_load((int)$u['id']) ?: $u);
    }
    if (empty($r['locked']) && $activity) $r['last'] = $now;
    $_SESSION['gn_lock'] = $r;
    return ['applies' => true, 'locked' => !empty($r['locked']), 'left' => empty($r['locked']) ? max(0, $idle * 60 - ($now - (int)$r['last'])) : 0, 'idle' => $idle];
}
/** sofort sperren („Jetzt sperren“) */
function twofa_lock_now(array $u): bool {
    if (!twofa_lock_eval($u)['applies']) return false;
    $_SESSION['gn_lock']['locked'] = 1; $_SESSION['gn_lock']['at'] = time(); $_SESSION['gn_lock']['tries'] = 0;
    unset($_SESSION['pk_uv']);
    audit('Sitzung gesperrt', 'von Hand („Jetzt sperren“)', 'security', user_load((int)$u['id']) ?: $u);
    return true;
}
function twofa_lock_release(array $u, string $how): void {
    $_SESSION['gn_lock'] = ['uid' => (int)$u['id'], 'last' => time(), 'locked' => 0, 'at' => 0, 'tries' => 0, 'try_at' => 0];
    audit('Sitzung entsperrt', $how, 'security', user_load((int)$u['id']) ?: $u);
}

/** womit entsperrt werden darf: Passkey (UV) immer, wenn eingetragen; Passwort + Code nur unterhalb der Stufe „passkey“ */
function twofa_lock_methods(array $u): array {
    $full = user_load((int)$u['id']) ?: $u;
    $pk = webauthn_count((int)$full['id']) > 0;
    $pkLevel = twofa_level($full) === 'passkey';
    $totp = (string)($full['totp_secret'] ?? '') !== '';
    $hasPw = (string)($full['password_hash'] ?? '') !== '' && (int)($full['pw_set'] ?? 1) !== 0;
    return ['passkey' => $pk, 'password' => !$pkLevel && $hasPw && ($totp || !user_has_2fa($full)), 'totp' => !$pkLevel && $hasPw && $totp];
}

/** Bremse vor jedem Versuch: '' = weiter, sonst Grund (429) */
function twofa_lock_throttle(array $u, bool $passkey = false): string {
    $r = $_SESSION['gn_lock'] ?? [];
    if ((int)($r['tries'] ?? 0) >= TWOFA_LOCK_MAX_TRIES && time() - (int)($r['try_at'] ?? 0) < TWOFA_LOCK_TRY_PAUSE) return 'Zu viele Fehlversuche – bitte 15 Minuten warten (oder abmelden).';
    if ($passkey ? auth_pk_wait() > 0 : (auth_locked_seconds() > 0 || auth_account_wait((string)$u['username']) > 0)) return 'Zu viele Fehlversuche – bitte warten.';
    return '';
}
function twofa_lock_fail(array $u, string $why): void {
    $_SESSION['gn_lock']['tries'] = (int)($_SESSION['gn_lock']['tries'] ?? 0) + 1;
    $_SESSION['gn_lock']['try_at'] = time();
    auth_register_fail(); auth_account_fail((string)$u['username'], $u);
    audit('Entsperren fehlgeschlagen', $why . ' (Versuch ' . (int)$_SESSION['gn_lock']['tries'] . ')', 'security', $u);
}
/** Entsperren mit Passwort (+ Code aus der App). Wirft InvalidArgumentException (Grund), sonst entsperrt. */
function twofa_lock_unlock_password(array $u, string $pass, string $code): void {
    $full = user_load((int)$u['id']);
    if (!$full) throw new InvalidArgumentException('Konto nicht gefunden.');
    if (($t = twofa_lock_throttle($full)) !== '') throw new InvalidArgumentException($t);
    $m = twofa_lock_methods($full);
    if (!$m['password']) { twofa_lock_fail($full, 'Passwort nicht erlaubt (Stufe „Nur Passkey/Schlüssel“)'); throw new InvalidArgumentException('Deine 2FA-Stufe erlaubt das Entsperren nur mit Passkey oder Sicherheitsschlüssel (PIN/Biometrie, z. B. Windows Hello).'); }
    $okp = password_verify($pass, (string)$full['password_hash']);
    $okc = !$m['totp'] || (preg_match('/^\d{3}\s?\d{3}$/', trim($code)) && totp_check_login($full, $code) === 'totp');
    if (!$okp || !$okc) { twofa_lock_fail($full, $okp ? 'Code falsch' : 'Passwort falsch'); throw new InvalidArgumentException($m['totp'] ? 'Passwort oder Code falsch.' : 'Passwort falsch.'); }
    auth_account_clear((string)$full['username']);
    if ($m['totp']) twofa_session_mark($full, ['totp']);
    twofa_lock_release($full, $m['totp'] ? 'Passwort + Code aus der App' : 'Passwort');
}
/** nach erfolgreicher WebAuthn-Bestätigung MIT UV (sperre.php, Modus uvstep) */
function twofa_lock_unlock_passkey(array $full, array $row): void {
    twofa_pk_mark($full);   // zählt auch als frische Passkey-Bestätigung (Tor der Zentrale auf Stufe „passkey“)
    twofa_lock_release($full, 'Passkey mit Prüfung am Gerät: ' . (string)($row['name'] ?? ''));
}

/** darf diese Anfrage trotz Sperre durch? (Abmelden, Not-Aus) */
function twofa_lock_exempt(string $script): bool {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return false;
    if ($script === 'admin.php' && (string)($_POST['action'] ?? '') === 'logout') return true;
    if ($script === 'discord.php' && (string)($_POST['act'] ?? '') === 'nsfw_off') return true;   // Not-Aus nie hinter der Sperre (CLAUDE.md)
    return false;
}
/** Anfrage aus einem Skript (fetch/XHR) statt einer Seite? */
function twofa_lock_wants_json(): bool {
    // Echte Seiten-Navigation (Adresszeile, Link, Tab wiederherstellen, Neu laden) bekommt immer die Sperrseite – auch mit ?api=…
    // in der Adresse oder in Android-WebViews/App-Browsern, die jeder Anfrage X-Requested-With: <App-Paket> mitgeben (Besitzerin 21.12.: rohes JSON am Handy).
    $mode = (string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '');
    $dest = (string)($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '');
    if ($mode === 'navigate' && ($dest === '' || $dest === 'document')) return false;
    return $dest === 'empty' || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false
        || stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false
        || strcasecmp((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') === 0 || isset($_GET['sv_procs']) || isset($_GET['api']);
}
/** Normale Browser-Navigation (Seitenaufruf, abgeschicktes HTML-Formular) – nie fetch/XHR? Dann gehört die Sperrseite statt rohem JSON in den Browser. */
function twofa_lock_is_navigation(): bool {
    if (twofa_lock_wants_json()) return false;
    $mode = (string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '');
    if ($mode !== '') return $mode === 'navigate';
    return stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html') !== false;   // ältere Browser ohne Sec-Fetch-*
}
/** zählt diese Anfrage als Aktivität? Nur Seitenaufrufe und abgeschickte Formulare – nie Hintergrund-Abfragen */
function twofa_lock_is_activity(): bool {
    $mode = (string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '');
    if ($mode !== '') return $mode === 'navigate';
    return !twofa_lock_wants_json();
}

/**
 * Durchsetzen (aus current_user(), sobald die Anmeldung feststeht). Nur im Bereich der Sperre; nie auf der Kommandozeile.
 */
function twofa_lock_enforce(?array $u): void {
    static $busy = false;
    if ($busy || PHP_SAPI === 'cli' || !$u || empty($u['id'])) return;
    $script = twofa_lock_script();
    if (!twofa_lock_in_scope($script)) return;
    $busy = true;
    try {
        $st = twofa_lock_eval($u, twofa_lock_is_activity());
        if (!$st['locked'] || twofa_lock_exempt($script)) return;
        header('Cache-Control: no-store');
        if ($_SERVER['REQUEST_METHOD'] === 'POST') audit('Anfrage während Sperre abgelehnt', $script . ' ' . mb_substr((string)($_POST['action'] ?? $_POST['act'] ?? ''), 0, 40), 'security', user_load((int)$u['id']) ?: $u);
        if (twofa_lock_wants_json() || ($_SERVER['REQUEST_METHOD'] === 'POST' && !twofa_lock_is_navigation())) {   // POST aus einem Formular (Navigation) → Sperrseite; die Aktion läuft nie
            http_response_code(423);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['locked' => true, 'error' => 'Gesperrt – bitte entsperren (Passkey/Windows Hello' . (twofa_lock_methods($u)['password'] ? ' oder Passwort + Code' : '') . ').'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        twofa_lock_page($u);
        exit;
    } finally { $busy = false; }
}

/** Einstellungen für assets/js/lock.js (data-Attribute; kein Inline-Skript) – '' wenn die Sperre auf dieser Seite nicht gilt */
function twofa_lock_script_tag(): string {
    if (PHP_SAPI === 'cli' || !function_exists('current_user')) return '';
    $u = current_user();
    if (!$u || !twofa_lock_in_scope(twofa_lock_script())) return '';
    $st = twofa_lock_eval($u);
    if (!$st['applies']) return '';
    $m = twofa_lock_methods($u);
    $panic = can('discord.manage');
    return '<script src="assets/js/lock.js?v=' . (int)@filemtime(APP_ROOT . '/assets/js/lock.js') . '" defer data-gn-lock data-idle="' . (int)$st['idle'] . '" data-left="' . (int)$st['left'] . '" data-locked="' . ($st['locked'] ? '1' : '0')
        . '" data-pk="' . ($m['passkey'] ? '1' : '0') . '" data-pw="' . ($m['password'] ? '1' : '0') . '" data-totp="' . ($m['totp'] ? '1' : '0') . '" data-panic="' . ($panic ? '1' : '0') . '"></script>';
}

/** Sperrseite (Seitenaufruf während der Sperre): gleiche Sperr-Ebene wie auf offenen Seiten, ohne Inhalt der Seite */
function twofa_lock_page(array $u): void {
    http_response_code(423);
    header('Content-Type: text/html; charset=utf-8');
    $v = fn(string $f) => (int)@filemtime(APP_ROOT . '/' . $f);
    $tok = function_exists('csrf_token') ? csrf_token() : '';
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex, nofollow">'
        . '<title>Gesperrt – GhostNode</title><meta name="csrf-token" content="' . htmlspecialchars($tok, ENT_QUOTES) . '"><script src="assets/js/csrf.js"></script>'
        . '<link rel="stylesheet" href="assets/css/hig.css?v=' . $v('assets/css/hig.css') . '"></head><body class="gn-lock-page" style="background:#0b0f14;color:#e6edf3">'
        . '<main><h1 class="sr-only">Gesperrt</h1><noscript><p style="padding:24px">Gesperrt. Zum Entsperren wird JavaScript gebraucht – oder <a href="admin.php" style="color:#5ce1ff">neu anmelden</a>.</p></noscript></main>'
        . preg_replace('/data-locked="0"/', 'data-locked="1"', twofa_lock_script_tag())
        . '</body></html>';
}
