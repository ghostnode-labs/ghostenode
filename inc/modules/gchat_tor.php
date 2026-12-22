<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5: Einlass auf die eigene Chat-Adresse (dm.<domain>, gcc_host()) – Muster Darkroom-Tor (inc/modules/darkroom.php).
 * Das Cookie der Hauptseite gilt nur für die Hauptseite; die Chat-Adresse hat ihr eigenes.
 *
 *   1. dm/gchat.php ohne gültige Sitzung → Bindungs-Cookie (32 Zufalls-Bytes) + Startseite, deren Skript auf gchat-gate.php der Hauptseite geht
 *      (nur der Hash, ?b=; der Teil hinter „#“ bleibt im sessionStorage der Chat-Adresse)
 *   2. gchat-gate.php: echt angemeldet (nie „Ansicht als Rolle“), gct_issue_reason() = '' → Ticket (Zufall, in der Datenbank nur SHA-256,
 *      höchstens 60 s, nur einmal, an den Browser gebunden; merkt Konto, Sitzung der Webseite, Zeit der letzten Anmeldung, zweiten Faktor)
 *   3. dm/gchat-einlass.php?t= → atomar verbrauchen (DELETE, rowCount = 1), Konto neu prüfen, eigene Sitzung: __Host-gn-gchat (HttpOnly, Secure,
 *      SameSite=Lax); in der Datenbank nur SHA-256
 *   4. JEDE Anfrage: gcc_tor_session() – Konto aktiv/nicht abgelaufen/nicht gebannt, Passwortstand, Sitzung der Webseite noch da (Abmelden dort
 *      beendet hier), Lockdown, zweiter Faktor, Leerlauf. Rechte, Wartung und Community-Sperre prüft gchatapi.php je Aktion (inkl. Ausnahmen).
 * Fail closed: jede Ausnahme → nicht angemeldet.
 */
require_once __DIR__ . '/gcchat.php';
require_once __DIR__ . '/darkroom.php';   // dr_b64u, dr_bind_ok, dr_ws_alive, dr_banned (dieselben Prüfungen wie beim anderen Tor)
require_once __DIR__ . '/../core/security.php';
require_once __DIR__ . '/../core/twofa.php';
require_once __DIR__ . '/../core/webauthn.php';

const GCT_TICKET_TTL = 60;          // Einlass-Ticket: höchstens 60 s, nur einmal
const GCT_BIND_COOKIE = '__Host-gn-gchat-bind';
const GCT_BIND_TTL = 600;           // Zeit für Anmeldung + zweiten Faktor auf der Hauptseite
const GCT_IDLE = 900;               // so lange ganz ohne Anfrage (Tab zu) → neu über die Hauptseite
const GCT_MAX = 43200;              // spätestens nach 12 h neu über die Hauptseite
const GCT_SEEN_STEP = 30;
const GCT_TICKETS_PER_10MIN = 20;   // Einlass-Tickets je Konto
const GCT_COOKIE_AGE = 2592000;    // so lange merkt sich der Browser, dass er angemeldet war (gültig bleibt die Sitzung höchstens GCT_MAX): ohne Klick kein neuer Einlass
const GCT_ACTIVE_HEADER = 'HTTP_X_GN_ACTIVE';   // „die Person hat gerade etwas getan“ (B7); Abrufe im Hintergrund zählen nie
/** Richtlinie der Chat-Seite: nur eigene Dateien, keine Inline-Skripte/-Stile, Trusted Types (einzige Policy: gn-scrypt für den Worker) */
const GCT_CSP = "default-src 'none'; script-src 'self'; worker-src 'self'; style-src 'self'; img-src 'self' blob:; media-src blob:; connect-src 'self'; font-src 'self'; "
    . "form-action 'none'; base-uri 'none'; object-src 'none'; frame-ancestors 'none'; require-trusted-types-for 'script'; trusted-types gn-scrypt";

function gct_page_headers(): array {
    return ['Content-Security-Policy: ' . GCT_CSP, 'Cache-Control: no-store', 'Referrer-Policy: no-referrer', 'X-Content-Type-Options: nosniff', 'X-Frame-Options: DENY',
        'Permissions-Policy: camera=(), microphone=(self), geolocation=(), usb=(), payment=(), browsing-topics=()',
        'Cross-Origin-Opener-Policy: same-origin', 'Cross-Origin-Resource-Policy: same-origin', 'X-Robots-Tag: noindex, nofollow, noarchive'];
}
function gct_send_headers(): void {
    header_remove('Content-Security-Policy-Report-Only');   // Vorschlags-Richtlinie der Hauptseite gilt hier nicht
    foreach (gct_page_headers() as $h) header($h);
}

/** Dateiliste (inc/data/gchat-files.txt) → [art => [pfad, …]] in Dateireihenfolge; nur geprüfte Formen */
function gct_files(): array {
    $out = ['php' => [], 'js' => [], 'css' => [], 'img' => []];
    foreach (preg_split('/\R/', (string)@file_get_contents(dirname(__DIR__) . '/data/gchat-files.txt')) as $line) {
        if (preg_match('#^(php) (gchat[a-z-]*\.php)$#D', $line, $m) || preg_match('#^(js|css|img) (assets/(?:js|css|img)/(?:[a-z0-9_-]+/)?[a-z0-9_-]+\.(?:js|css|png|webp|svg))$#D', $line, $m)) $out[$m[1]][] = $m[2];
    }
    return $out;
}
/** Läuft diese Anfrage auf der Chat-Adresse? */
function gct_on_chat_host(): bool { return gcc_host() !== '' && strtolower((string)($_SERVER['HTTP_HOST'] ?? '')) === gcc_host(); }
/** Adresse der Hauptseite (für Weiterleitungen) */
function gct_site_url(): string { return rtrim((string)setting('site_url', ''), '/'); }
function gct_chat_url(string $path): string { return (str_starts_with(gct_site_url(), 'http://') ? 'http://' : 'https://') . gcc_host() . '/' . $path; }

function gct_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (setting('gchat_schema', '0') !== '1' || !in_array('gct_sessions', db_tables($db), true)) {
        $db->exec("CREATE TABLE IF NOT EXISTS gct_tickets (hash TEXT PRIMARY KEY, user_id INTEGER NOT NULL, wsid TEXT NOT NULL DEFAULT '', bind TEXT NOT NULL DEFAULT '',
            fresh INTEGER NOT NULL DEFAULT 0, proved INTEGER NOT NULL DEFAULT 0, no2fa INTEGER NOT NULL DEFAULT 0, expires INTEGER NOT NULL DEFAULT 0)");
        $db->exec("CREATE TABLE IF NOT EXISTS gct_sessions (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, wsid TEXT NOT NULL DEFAULT '', sv INTEGER NOT NULL DEFAULT 0,
            fresh INTEGER NOT NULL DEFAULT 0, proved INTEGER NOT NULL DEFAULT 0, no2fa INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0,
            seen INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 0)");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_gct_sessions_user ON gct_sessions (user_id)');
        set_setting('gchat_schema', '1');
    }
    $done = true;
}

// ---------------------------------------------------------------- Entscheidung

/** Gilt gerade die Notfallsperre? (Besitzerin und RootAdmin nie ausgesperrt) */
function gct_lockdown_blocks(array $u): bool {
    require_once __DIR__ . '/ghostvpn.php';
    return vpn_lockdown_on() && (int)$u['id'] !== auth_owner_id() && !roles_is_superuser($u);
}
/** Zweiter Faktor ohne PHP-Sitzung: was die Anmeldung beim Einlass bewiesen hat ($proved), gegen die heutigen Regeln. true = fehlt */
function gct_needs_2fa(array $u, bool $proved, bool $no2fa): bool {
    if ($proved) return false;
    return $no2fa || twofa_is_owner_nologin($u) || sec_level($u) !== '' || twofa_perm_needs_proof($u, 'community.use');
}
/** Konto, Passwortstand, Sitzung der Webseite, Bann, Lockdown, zweiter Faktor. → ['' | Grund, Konto | null] */
function gct_account(int $uid, string $wsid, int $sv, bool $proved, bool $no2fa): array {
    try {
        $u = user_load($uid);
        if (!$u || empty($u['active']) || user_expired($u)) return ['login', null];
        if ((int)$u['session_version'] !== $sv || !dr_ws_alive($wsid, $uid)) return ['abgemeldet', null];
        if (dr_banned($uid)) return ['gebannt', null];
        if (gct_lockdown_blocks($u)) return ['lockdown', null];
        if (gct_needs_2fa($u, $proved, $no2fa)) return ['zweifaktor', null];
        return ['', $u];
    } catch (Throwable $e) {
        error_log('gchat-tor: Prüfung fehlgeschlagen – ' . get_class($e));
        return ['fehler', null];
    }
}
/** Darf dieses Konto den Chat öffnen? (Schalter, Wartung, Passwortwechsel, Recht, Dienst-Konto, Vorschau) */
function gct_entry_reason(?array $u): string {
    try {
        if (!$u || empty($u['id'])) return 'login';
        if (!gcc_enabled()) return 'aus';
        if (!empty($u['preview'])) return 'vorschau';
        if (empty($u['active']) || user_expired($u)) return 'login';
        if (!empty($u['must_change_pw'])) return 'passwort';
        if (site_settings()['maintenance'] && !in_array('admin.access', (array)($u['permissions'] ?? []), true)) return 'wartung';
        gid_need_person($u);
        return '';
    } catch (GidError $e) {
        return 'recht';
    } catch (Throwable $e) {
        error_log('gchat-tor: Prüfung fehlgeschlagen – ' . get_class($e));
        return 'fehler';
    }
}
/** Prüfung beim Ausstellen auf der Hauptseite (mit laufender Anmeldung): gct_entry_reason + Sperre, Lockdown, zweiter Faktor, Bann */
function gct_issue_reason(?array $u): string {
    $r = gct_entry_reason($u);
    if ($r !== '') return $r;
    try {
        if (dr_banned((int)$u['id'])) return 'gebannt';
        $full = user_load((int)$u['id']) ?: $u;
        if (gct_lockdown_blocks($full)) return 'lockdown';
        if (function_exists('twofa_lock_eval') && twofa_lock_eval($full)['locked']) return 'gesperrt';
        if (twofa_guard($u, 'community.use', 'gchat') !== '' || (function_exists('sec_session_ok') && !sec_session_ok($full))) return 'zweifaktor';
        if (current_session_id() === '') return 'login';
        return '';
    } catch (Throwable $e) {
        error_log('gchat-tor: Prüfung fehlgeschlagen – ' . get_class($e));
        return 'fehler';
    }
}
function gct_reason_text(string $why): string {
    return [
        'login' => 'Bitte zuerst auf der Webseite anmelden.',
        'aus' => 'Der Browser-Chat ist noch nicht freigeschaltet.',
        'vorschau' => 'Nicht während „Ansicht als Rolle“ – erst die Vorschau beenden.',
        'passwort' => 'Bitte zuerst dein Passwort ändern.',
        'wartung' => 'Die Webseite ist gerade in Wartung.',
        'recht' => 'Dafür fehlt dir das Recht „GhostCommunity“.',
        'gebannt' => 'Für dein Konto gilt ein Bann.',
        'lockdown' => 'Die Notfallsperre des Servers ist aktiv – der Chat ist so lange geschlossen.',
        'gesperrt' => 'Deine Sitzung ist gesperrt – bitte zuerst auf der Webseite entsperren.',
        'zweifaktor' => 'Dafür braucht es eine Anmeldung mit zweitem Faktor – bitte abmelden und mit 2FA neu anmelden.',
        'abgemeldet' => 'Deine Anmeldung auf der Webseite ist beendet.',
        'ticket' => 'Der Einlass-Link ist abgelaufen, wurde schon benutzt oder gehört zu einem anderen Browser.',
        'fehler' => 'Die Prüfung ist gerade nicht möglich – bitte später erneut versuchen.',
    ][$why] ?? 'Kein Zugang.';
}

// ---------------------------------------------------------------- Ticket (Hauptseite → Chat-Adresse)

/** Hash des Bindungs-Cookies (nur der steht im Link) */
function gct_bind_hash(string $raw): string { return dr_b64u(hash('sha256', 'gn-gchat-bind|' . $raw, true)); }
function gct_bind_cookie_header(string $raw): string {
    return GCT_BIND_COOKIE . '=' . ($raw === '' ? 'x; Max-Age=0' : $raw . '; Max-Age=' . GCT_BIND_TTL) . '; Path=/; Secure; HttpOnly; SameSite=Lax';
}
function gct_cookie_header(string $raw): string {
    return GCC_COOKIE . '=' . ($raw === '' ? 'x; Max-Age=0' : $raw . '; Max-Age=' . GCT_COOKIE_AGE) . '; Path=/; Secure; HttpOnly; SameSite=Lax';
}
/** Zeitpunkt der letzten echten Anmeldung dieser Sitzung (Passwort/2FA/Passkey) – 0 = unbekannt */
function gct_login_time(): int {
    return max((int)($_SESSION['auth']['since'] ?? 0), (int)($_SESSION['auth']['mfa_at'] ?? 0));
}
/** Ticket ausstellen – nur nach gct_issue_reason() === '' und mit laufender Anmeldung */
function gct_ticket_issue(array $u, string $bindHash, ?int $now = null): string {
    $now = $now ?? time();
    $wsid = current_session_id();
    if (!preg_match('/^[0-9a-f]{16,64}$/D', $wsid)) throw new InvalidArgumentException('Keine gültige Sitzung der Webseite.');
    if (!dr_bind_ok($bindHash)) throw new InvalidArgumentException('Keine Browser-Bindung.');
    gct_schema();
    $db = site_db();
    if (random_int(1, 10) === 1) gct_cleanup($now);
    $tok = dr_b64u(random_bytes(32));
    $db->prepare('INSERT INTO gct_tickets (hash, user_id, wsid, bind, fresh, proved, no2fa, expires) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([hash('sha256', $tok), (int)$u['id'], $wsid,
        $bindHash, gct_login_time(), twofa_session_proved($u) ? 1 : 0, !empty($_SESSION['auth']['no2fa']) ? 1 : 0, $now + GCT_TICKET_TTL]);
    return $tok;
}
/**
 * Einlass: Ticket verbrauchen und Sitzung anlegen → ['' , Cookie-Wert] oder [Grund, ''].
 * Die Bindung wird VOR dem Verbrauchen geprüft – ein fremder Versuch verbrennt das Ticket nicht.
 */
function gct_redeem(string $tok, string $bindRaw, ?int $now = null): array {
    $now = $now ?? time();
    try {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $tok) || !dr_bind_ok($bindRaw)) return ['ticket', ''];
        gct_schema();
        $db = site_db();
        $h = hash('sha256', $tok);
        $st = $db->prepare('SELECT * FROM gct_tickets WHERE hash = ?'); $st->execute([$h]);
        $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$row || (int)$row['expires'] < $now || (int)$row['expires'] > $now + GCT_TICKET_TTL || !hash_equals((string)$row['bind'], gct_bind_hash($bindRaw))) return ['ticket', ''];
        $del = $db->prepare('DELETE FROM gct_tickets WHERE hash = ?'); $del->execute([$h]);
        if ($del->rowCount() !== 1) return ['ticket', ''];
        $uid = (int)$row['user_id'];
        $st = $db->prepare('SELECT session_version FROM users WHERE id = ?'); $st->execute([$uid]);
        $sv = $st->fetchColumn(); $st->closeCursor();
        if ($sv === false) return ['login', ''];
        [$why, $u] = gct_account($uid, (string)$row['wsid'], (int)$sv, (bool)(int)$row['proved'], (bool)(int)$row['no2fa']);
        if ($why === '') $why = gct_entry_reason($u);
        if ($why !== '') return [$why, ''];
        $raw = dr_b64u(random_bytes(32));
        $db->prepare('INSERT INTO gct_sessions (id, user_id, wsid, sv, fresh, proved, no2fa, created, seen, active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([hash('sha256', $raw), $uid, (string)$row['wsid'], (int)$sv, (int)$row['fresh'], (int)$row['proved'], (int)$row['no2fa'], $now, $now, $now]);
        return ['', $raw];
    } catch (Throwable $e) {
        error_log('gchat-tor: Einlass fehlgeschlagen – ' . get_class($e));
        return ['fehler', ''];
    }
}

// ---------------------------------------------------------------- Sitzung auf der Chat-Adresse

/** CSRF-Token dieser Sitzung (an den Hash des Cookies gebunden – fremde Seiten kennen ihn nie) */
function gct_csrf(string $raw): string {
    require_once __DIR__ . '/../core/crypto.php';
    return dr_b64u(hash_hmac('sha256', 'gchat-csrf-v1|' . hash('sha256', $raw), crypto_key('csrf'), true));
}
function gct_session_delete(string $raw): void {
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $raw)) return;
    gct_schema();
    site_db()->prepare('DELETE FROM gct_sessions WHERE id = ?')->execute([hash('sha256', $raw)]);
}
/** Zählt diese Anfrage als Tätigkeit der Person? (Seitenaufruf oder ausdrücklich gemeldet – nie Hintergrund-Abrufe) */
function gct_is_activity(): bool {
    return (string)($_SERVER[GCT_ACTIVE_HEADER] ?? '') === '1' || (string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '') === 'navigate';
}
/**
 * Sitzung zu diesem Cookie prüfen → wie gcc_session() oder [] (ungültige Sitzungen werden gelöscht).
 * Gewollt: „Ansicht als Rolle“ oder die Sperre von Hand, auf der Hauptseite NACH dem Einlass begonnen, beenden diese Sitzung nicht – beides
 * sperrt nur neue Einlässe (gct_issue_reason); beides steht in der PHP-Sitzung der Hauptseite, die diese Adresse nicht kennt.
 */
function gct_session(string $raw, ?int $now = null): array {
    $now = $now ?? time();
    try {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $raw)) return [];
        gct_schema();
        $db = site_db();
        $id = hash('sha256', $raw);
        $st = $db->prepare('SELECT * FROM gct_sessions WHERE id = ?'); $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$s) return [];
        $kill = function () use ($db, $id): array { $db->prepare('DELETE FROM gct_sessions WHERE id = ?')->execute([$id]); return []; };
        if ($now - (int)$s['created'] > GCT_MAX || (int)$s['created'] > $now + 60 || $now - (int)$s['seen'] > GCT_IDLE) return $kill();
        [$why, $u] = gct_account((int)$s['user_id'], (string)$s['wsid'], (int)$s['sv'], (bool)(int)$s['proved'], (bool)(int)$s['no2fa']);
        if ($why !== '') return $why === 'fehler' ? [] : $kill();
        // Sperre nach Leerlauf wie auf der Webseite (Besitzerin, Admin-Zugang, Stufe „passkey“): abgelaufen → neu über die Hauptseite
        if (twofa_lock_applies($u) && $now - (int)$s['active'] > twofa_pk_idle() * 60) return $kill();
        $active = gct_is_activity() ? $now : (int)$s['active'];
        if ($now - (int)$s['seen'] >= GCT_SEEN_STEP || ($active !== (int)$s['active'] && $now - (int)$s['active'] >= GCT_SEEN_STEP))
            $db->prepare('UPDATE gct_sessions SET seen = ?, active = ? WHERE id = ?')->execute([$now, $active, $id]);
        $u['_gct'] = 1;   // der zweite Faktor ist hier schon geprüft (keine PHP-Sitzung auf dieser Adresse)
        return ['user' => $u, 'csrf' => gct_csrf($raw), 'fresh' => (int)$s['fresh']];
    } catch (Throwable $e) {
        error_log('gchat-tor: Sitzungsprüfung fehlgeschlagen – ' . get_class($e));
        return [];
    }
}
if (!function_exists('gcc_tor_session')) {   // (Tests setzen eine eigene ein)
    function gcc_tor_session(): array {
        return gct_on_chat_host() ? gct_session((string)($_COOKIE[GCC_COOKIE] ?? '')) : [];
    }
}
/** Abgelaufene Tickets und Sitzungen löschen (Aufgabe „Aufräumen“) → Anzahl */
function gct_cleanup(?int $now = null): int {
    if (setting('gchat_schema', '0') !== '1') return 0;
    $now = $now ?? time();
    $db = site_db();
    $a = $db->prepare('DELETE FROM gct_tickets WHERE expires < ?'); $a->execute([$now]);
    $b = $db->prepare('DELETE FROM gct_sessions WHERE created < ? OR seen < ? OR created > ?'); $b->execute([$now - GCT_MAX, $now - GCT_IDLE, $now + 60]);
    return $a->rowCount() + $b->rowCount();
}

// ---------------------------------------------------------------- Selbsttest und Schalter (Zentrale)

/** Antwort der Chat-Adresse auf ?selftest=<zufall>: nur DIESE Webseite kennt den Schlüssel */
function gct_selftest_answer(string $nonce): string {
    require_once __DIR__ . '/../core/crypto.php';
    return 'gn-gchat ' . hash_hmac('sha256', 'gchat-selftest-v1|' . $nonce, crypto_key('csrf'));
}
/** Adressen eines Namens (IPv4 + IPv6); Tests: $GLOBALS['__gct_resolve'] */
function gct_addresses(string $host): array {
    if (isset($GLOBALS['__gct_resolve'])) return $GLOBALS['__gct_resolve']($host);
    $ips = gethostbynamel($host) ?: [];
    foreach ((function_exists('dns_get_record') ? @dns_get_record($host, DNS_AAAA) : []) ?: [] as $r) if (!empty($r['ipv6'])) $ips[] = (string)$r['ipv6'];
    return array_values(array_unique($ips));
}
/** Adressen dieses Servers: Netzwerkkarten, die angesprochene Adresse und die der Hauptadresse der Webseite (Server hinter NAT/Vorschaltung) */
function gct_own_addresses(): array {
    $ips = gct_addresses((string)parse_url(gct_site_url(), PHP_URL_HOST));
    if (!empty($_SERVER['SERVER_ADDR'])) $ips[] = (string)$_SERVER['SERVER_ADDR'];
    foreach ((function_exists('net_get_interfaces') ? @net_get_interfaces() : []) ?: [] as $if)
        foreach ($if['unicast'] ?? [] as $u) if (!empty($u['address']) && !preg_match('/^(127\.|::1$|fe80)/i', (string)$u['address'])) $ips[] = (string)$u['address'];
    return array_values(array_unique($ips));
}
/** Zeigt die Chat-Adresse nur auf diesen Server? → [ja/nein, aufgelöste Adressen] */
function gct_points_here(string $host): array {
    $ips = gct_addresses($host);
    $norm = fn(array $l) => array_map(fn($i) => bin2hex((string)@inet_pton($i)), $l);
    return [$ips && !array_diff($norm($ips), $norm(gct_own_addresses())), $ips];
}
/** Abruf für den Selbsttest, Zertifikat immer geprüft → ['code', 'headers' (klein), 'body']; Tests: $GLOBALS['__gct_fetch'] */
function gct_fetch(string $url): array {
    if (isset($GLOBALS['__gct_fetch'])) return $GLOBALS['__gct_fetch']($url);
    $none = ['code' => 0, 'headers' => [], 'body' => ''];
    if (!function_exists('curl_init')) return $none;
    $host = (string)parse_url($url, PHP_URL_HOST);
    foreach ([[], [CURLOPT_RESOLVE => [$host . ':443:127.0.0.1']]] as $extra) {   // zweiter Versuch: Server hinter NAT erreicht sich nur lokal
        if ($extra && !gct_points_here($host)[0]) break;   // nur wenn der Name auf diesen Server zeigt, zählt der lokale Weg
        $head = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => function ($c, string $l) use (&$head): int { $p = explode(':', $l, 2); if (count($p) === 2) $head[strtolower(trim($p[0]))] = trim($p[1]); return strlen($l); }] + $extra);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($body !== false) return ['code' => $code, 'headers' => $head, 'body' => (string)substr((string)$body, 0, 4096)];
    }
    return $none;
}
/** Selbsttest der Chat-Adresse → [bestanden, [[ok, Text], …]] */
function gct_selftest(): array {
    $checks = [];
    $add = function (bool $ok, string $text) use (&$checks) { $checks[] = [$ok, $text]; return $ok; };
    if (!$add(gcc_host() !== '' && str_starts_with(gct_site_url(), 'https://'), 'Adresse der Webseite ist mit https eingetragen')) return [false, $checks];
    $base = gct_chat_url('');
    [$here, $ips] = gct_points_here((string)preg_replace('/:\d+$/', '', gcc_host()));
    $add($here, gcc_host() . ' → ' . ($ips ? implode(', ', $ips) : 'keine Adresse (DNS-Eintrag fehlt)') . ($ips && !$here ? ' – gehört nicht zu diesem Server' : ''));
    $nonce = bin2hex(random_bytes(16));
    $r = gct_fetch($base . 'gchat.php?selftest=' . $nonce);
    if (!$add($r['code'] === 200 && hash_equals(gct_selftest_answer($nonce), trim($r['body'])), gcc_host() . ' erreichbar (Zertifikat gültig) und zeigt auf diese Webseite')) return [false, $checks];
    $csp = (string)($r['headers']['content-security-policy'] ?? '');
    $add(str_contains($csp, "script-src 'self'") && str_contains($csp, "require-trusted-types-for 'script'") && str_contains($csp, "frame-ancestors 'none'")
        && !str_contains($csp, 'unsafe-') && ($r['headers']['referrer-policy'] ?? '') === 'no-referrer', 'strenge Kopfzeilen');
    $add(gct_fetch($base . 'index.php')['code'] === 404 && gct_fetch($base . 'admin.php')['code'] === 404 && gct_fetch($base . 'data/')['code'] === 404, 'andere Seiten gibt es dort nicht (404)');
    $add(gct_fetch($base . 'gchatapi.php')['code'] === 405, 'Schnittstelle antwortet');
    $js = gct_fetch($base . 'assets/js/gc-e2ecore.js');
    $add($js['code'] === 200 && str_contains(strtolower((string)($js['headers']['content-type'] ?? '')), 'javascript'), 'Chat-Dateien werden ausgeliefert');
    return [!in_array(false, array_column($checks, 0), true), $checks];
}
/** Schalter „gchat_enabled“: an nur, wenn der Selbsttest besteht; aus immer. → Meldung */
function gct_switch(?array $me, bool $on): string {
    if (!$me || !empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    if ($on) {
        [$ok, $checks] = gct_selftest();
        if (!$ok) {
            $bad = implode('; ', array_map(fn($c) => $c[1], array_filter($checks, fn($c) => !$c[0])));
            audit('Browser-Chat: Einschalten abgelehnt', 'Selbsttest: ' . $bad, 'warn', $me);
            throw new InvalidArgumentException('Nicht eingeschaltet – der Selbsttest ist nicht bestanden: ' . $bad);
        }
    }
    set_setting(GCC_SETTING, $on ? '1' : '0');
    audit('Browser-Chat ' . ($on ? 'an' : 'aus'), gcc_host(), 'security', $me);
    return $on ? 'Browser-Chat ist jetzt an (' . $checks[1][1] . ').' : 'Browser-Chat ist jetzt aus.';
}
