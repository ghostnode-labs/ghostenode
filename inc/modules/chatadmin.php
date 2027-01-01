<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🛠 GhostChat-Admin – Tor + Schnittstellen-Filter vor Synapse Admin (https://chat.<domain>/admin/). Eigene Umsetzung.
 *
 * Synapse Admin (Awesome-Technologies/synapse-admin, Apache-2.0, fester Release mit SHA-256 – docs/third-party.md) liegt statisch unter
 * /admin/ des Web-Clients; seine Anfragen an die Admin-Schnittstelle gehen an https://chat.<domain>/admin-api/… (config.json
 * restrictBaseUrl) und NIE direkt an Synapse: /_synapse/admin bleibt auf jedem Host und Port von außen gesperrt (nginx 404, Block gn-matrix).
 * Gelesen (nichts übernommen): synapse-admin 0.11.4 src/synapse/dataProvider.ts + authProvider.ts + pages/LoginPage.tsx (welche Pfade
 * die Oberfläche braucht → feste Liste MXA_ROUTES), Synapse v1.166.0 docs/admin_api/*.md, Matrix-Spezifikation (login, m.login.token, SSO).
 *
 * Ablauf (Muster wie das Darkroom-Tor, inc/modules/darkroom.php – das Cookie der Webseite gilt nur für <domain>):
 *   1. chat.<domain>/admin/… oder /admin-api/… ohne Tor-Sitzung → nginx auth_request (tools/chatadmin-tor.php „pruefen“) → 401 → „start“ →
 *      302 https://<domain>/chatadmin-gate.php?r=<Pfad>&b=<Bindung>
 *   2. chatadmin-gate.php: angemeldet + RootAdmin (Superuser-Liste des Servers bzw. Besitzerin) + Zwei-Faktor dieser Anmeldung + FRISCHE
 *      Bestätigung (Passwort + 2FA bzw. Passkey auf Stufe „passkey“, sv_stepup, 5 Minuten) + nie aus einer Anmeldung ohne zweiten Faktor
 *      + kein Not-Aus → Einlass-Ticket (einmalig, ≤ 60 s, an den Browser gebunden, HMAC mit dem Schlüssel aus /etc/ghostnode/matrix-admin.env)
 *   3. /_gn_admin/einlass?t=… → Ticket verbrauchen, Konto neu prüfen → Cookie „__Host-gn-chatadmin“ (HttpOnly, Secure, Lax)
 *   4. jede Anfrage: Not-Aus JEDES Mal (→ 503), Leerlauf ≤ 15 min, Höchstdauer 1 h (dann neue Bestätigung), volle Prüfung alle 60 s
 *      (RootAdmin, Sitzung der Webseite, session_version, Bann, Zwei-Faktor am Konto)
 *   5. /admin-api/…: nur Pfade + Methoden aus MXA_ROUTES (sonst 403), Matrix-Token gehört zum Konto der Tor-Sitzung (OIDC-Kennung = Konto-
 *      Nummer, sonst 403), 🔞-Räume (Ausschluss-Liste des Servers + chat18_rooms + Zustand dev.ghostnode-labs.adult) werden aus Listen
 *      gefiltert und als Ziel abgelehnt – nur die Besitzerin, wenn sie selbst durchs Darkroom-Tor kommt, sieht sie. Liste nicht lesbar →
 *      Raum-Funktionen ganz gesperrt (fail closed). Admin-Rechte in Synapse vergibt nur der Abgleich (nie über diese Oberfläche), das
 *      System-Konto ist unantastbar, neue Konten entstehen nur über „Mit GhostID anmelden“. Jeder Aufruf landet im Audit-Log
 *      (Methode + Pfad, 🔞-Raum-IDs maskiert; volle Angabe nur im 18+-Protokoll).
 * Fail closed: fehlt/unsicher die Einstellung, Fehler in Datenbank oder Prüfung → kein Zugang.
 */
require_once __DIR__ . '/darkroom.php';   // dr_b64u, dr_banned, dr_ws_alive, dr_clean_return, dr_deny_reason (Besitzerin + 🔞)

const MXA_TICKET_TTL = 60;
const MXA_IDLE = 900;              // 15 min ohne Anfrage → neu über die Webseite
const MXA_MAX = 3600;              // spätestens nach 1 h → neue frische Bestätigung
const MXA_RECHECK = 60;            // volle Prüfung des Kontos spätestens jede Minute
const MXA_SEEN_STEP = 30;
const MXA_COOKIE = '__Host-gn-chatadmin';
const MXA_BIND_COOKIE = '__Host-gn-chatadmin-bind';
const MXA_BIND_TTL = 600;
const MXA_SIG_CONTEXT = 'gn-chatadmin-tor-v1|';
const MXA_BODY_MAX = 65536;
const MXA_RESP_MAX = 8388608;
const MXA_FLAG = 'dev.ghostnode-labs.adult';   // gleich CH18_FLAG (inc/modules/chat18.php)
/** Felder, die „Benutzer bearbeiten“ ändern darf – Admin-Rechte, Anmelde-Kennungen (external_ids), Passwort, 3PIDs nie */
const MXA_USER_FIELDS = ['displayname', 'avatar_url', 'deactivated', 'locked'];

/**
 * Erlaubte Anfragen (alles andere → 403). Platzhalter: {v} r0|v3, {user}, {room}, {media}, {server}, {dest}, {tok}, {id}, {dev}.
 * Art: plain = durchreichen · room = Ziel-Raum prüfen · rooms/public/joined/reports/dest = Liste filtern · report = Einzelbericht prüfen ·
 * user_put/user_write = nie das System-Konto (+ Feldliste) · login/sso/flows/versions = Anmeldung (ohne Token) · dir = Raumverzeichnis.
 */
const MXA_ROUTES = [
    ['GET', '_matrix/client/versions', 'versions'],
    ['GET', '_matrix/client/{v}/login', 'flows'],
    ['POST', '_matrix/client/{v}/login', 'login'],
    ['GET', '_matrix/client/{v}/login/sso/redirect', 'sso'],
    ['POST', '_matrix/client/{v}/logout', 'logout'],
    ['GET', '_matrix/client/{v}/publicRooms', 'public'],
    ['PUT', '_matrix/client/{v}/directory/list/room/{room}', 'dir'],
    ['GET', '_synapse/admin/v1/server_version', 'plain'],
    ['GET', '_synapse/admin/v2/users', 'plain'],
    ['GET', '_synapse/admin/v2/users/{user}', 'plain'],
    ['PUT', '_synapse/admin/v2/users/{user}', 'user_put'],
    ['POST', '_synapse/admin/v1/deactivate/{user}', 'user_write'],
    ['GET', '_synapse/admin/v2/users/{user}/devices', 'plain'],
    ['DELETE', '_synapse/admin/v2/users/{user}/devices/{dev}', 'user_write'],
    ['GET', '_synapse/admin/v1/whois/{user}', 'plain'],
    ['GET', '_synapse/admin/v1/users/{user}/pushers', 'plain'],
    ['GET', '_synapse/admin/v1/users/{user}/joined_rooms', 'joined'],
    ['GET', '_synapse/admin/v1/users/{user}/media', 'plain'],
    ['GET', '_synapse/admin/v1/rooms', 'rooms'],
    ['GET', '_synapse/admin/v1/rooms/{room}', 'room'],
    ['DELETE', '_synapse/admin/v2/rooms/{room}', 'room'],
    ['GET', '_synapse/admin/v1/rooms/{room}/members', 'room'],
    ['GET', '_synapse/admin/v1/rooms/{room}/state', 'room'],
    ['GET', '_synapse/admin/v1/rooms/{room}/forward_extremities', 'room'],
    ['DELETE', '_synapse/admin/v1/rooms/{room}/forward_extremities', 'room'],
    ['GET', '_synapse/admin/v1/event_reports', 'reports'],
    ['GET', '_synapse/admin/v1/event_reports/{id}', 'report'],
    ['DELETE', '_synapse/admin/v1/event_reports/{id}', 'report'],
    ['POST', '_synapse/admin/v1/media/protect/{media}', 'plain'],
    ['POST', '_synapse/admin/v1/media/unprotect/{media}', 'plain'],
    ['POST', '_synapse/admin/v1/media/quarantine/{server}/{media}', 'plain'],
    ['POST', '_synapse/admin/v1/media/unquarantine/{server}/{media}', 'plain'],
    ['POST', '_synapse/admin/v1/media/{server}/delete', 'plain'],
    ['DELETE', '_synapse/admin/v1/media/{server}/{media}', 'plain'],
    ['POST', '_synapse/admin/v1/send_server_notice', 'plain'],
    ['GET', '_synapse/admin/v1/statistics/users/media', 'plain'],
    ['GET', '_synapse/admin/v1/federation/destinations', 'plain'],
    ['GET', '_synapse/admin/v1/federation/destinations/{dest}', 'plain'],
    ['POST', '_synapse/admin/v1/federation/destinations/{dest}/reset_connection', 'plain'],
    ['GET', '_synapse/admin/v1/federation/destinations/{dest}/rooms', 'dest'],
    ['GET', '_synapse/admin/v1/registration_tokens', 'plain'],
    ['GET', '_synapse/admin/v1/registration_tokens/{tok}', 'plain'],
];
const MXA_NOTOKEN = ['versions', 'flows', 'login', 'sso'];
const MXA_ROOMLIST = ['rooms', 'public', 'joined', 'reports', 'report', 'dest'];

// ---------------------------------------------------------------- Einstellung

/** Pfad der Einstellung (Tests: Umgebung GN_MXADMIN_CONF – setzt nur root bzw. der Test) */
function mxa_conf_file(): string {
    $f = getenv('GN_MXADMIN_CONF');
    return is_string($f) && $f !== '' ? $f : '/etc/ghostnode/matrix-admin.env';
}

/**
 * Einstellung aus matrix-admin.env (VAR='wert', geschrieben von „ghostnode matrix admin an“, 0640 root:<Web-Benutzer>).
 * null = aus, fehlt, unsicher (für Andere lesbar/schreibbar) oder ungültig → niemand kommt hinein.
 */
function mxa_conf(bool $fresh = false): ?array {
    static $cache = [];
    $f = mxa_conf_file();
    if (!$fresh && array_key_exists($f, $cache)) return $cache[$f];
    clearstatcache(true, $f);
    if (!@is_file($f) || is_link($f) || !@is_readable($f)) return $cache[$f] = null;
    $mode = @fileperms($f);
    if ($mode === false || ($mode & 0007)) return $cache[$f] = null;
    $c = [];
    foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line) {
        if (preg_match("/^(MXA_[A-Z]+)='([^'\\n]*)'$/", trim($line), $m)) $c[$m[1]] = $m[2];
    }
    $dom = '/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';
    $host = strtolower($c['MXA_HOST'] ?? ''); $hs = strtolower($c['MXA_HS'] ?? ''); $sn = strtolower($c['MXA_SN'] ?? '');
    $site = rtrim(strtolower($c['MXA_SITE'] ?? ''), '/');
    $ok = preg_match($dom, $host) && strlen($host) <= 200 && preg_match($dom, $hs) && preg_match($dom, $sn) && $host !== $hs
        && preg_match('#^https://([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$#', $site) && $site !== 'https://' . $host
        && preg_match('#^http://127\.0\.0\.1:[0-9]{2,5}$#', $c['MXA_API'] ?? '')
        && preg_match('/^@[a-z0-9._=-]{1,64}:[a-z0-9.-]{1,200}$/', $c['MXA_BOT'] ?? '')
        && preg_match('/^oidc-[a-z0-9_-]{1,40}$/', $c['MXA_IDP'] ?? '')
        && preg_match('#^/[A-Za-z0-9._/-]{1,250}\.json$#', $c['MXA_EXCLUDE'] ?? '') && !str_contains($c['MXA_EXCLUDE'] ?? '', '..')
        && preg_match('/^[0-9a-f]{16,64}$/', $c['MXA_GEN'] ?? '')
        && preg_match('/^[A-Za-z0-9]{48,256}$/', $c['MXA_KEY'] ?? '');
    return $cache[$f] = $ok ? ['host' => $host, 'hs' => $hs, 'sn' => $sn, 'site' => $site, 'api' => $c['MXA_API'], 'bot' => $c['MXA_BOT'],
        'idp' => $c['MXA_IDP'], 'exclude' => $c['MXA_EXCLUDE'], 'gen' => $c['MXA_GEN'], 'key' => $c['MXA_KEY']] : null;
}

/** Adresse der Oberfläche für den Link auf der Webseite ('' = aus) */
function mxa_url(): string { $c = mxa_conf(); return $c ? 'https://' . $c['host'] . '/admin/' : ''; }

/** eigene Tabellen (additiv, SQLite + MySQL) */
function mxa_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (setting('chatadmin_schema', '0') !== '1' || !in_array('mxa_sessions', db_tables($db), true)) {
        $db->exec("CREATE TABLE IF NOT EXISTS mxa_tickets (nonce TEXT PRIMARY KEY, user_id INTEGER NOT NULL, wsid TEXT NOT NULL DEFAULT '', ret TEXT NOT NULL DEFAULT '/admin/',
            host TEXT NOT NULL DEFAULT '', expires INTEGER NOT NULL DEFAULT 0)");
        $db->exec("CREATE TABLE IF NOT EXISTS mxa_sessions (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, wsid TEXT NOT NULL DEFAULT '', sv INTEGER NOT NULL DEFAULT 0,
            gen TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, seen INTEGER NOT NULL DEFAULT 0, checked INTEGER NOT NULL DEFAULT 0,
            tok TEXT NOT NULL DEFAULT '', mxid TEXT NOT NULL DEFAULT '')");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_mxa_sessions_user ON mxa_sessions (user_id)');
        set_setting('chatadmin_schema', '1');
    }
    $done = true;
}

// ---------------------------------------------------------------- Entscheidung

/** RootAdmin = Superuser-Liste des Servers (roles_is_superuser, auch die eingetragene Besitzerin) oder die Besitzerin der Webseite */
function mxa_is_rootadmin(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
    try {
        if (roles_is_superuser($u)) return true;
        $own = auth_owner_id();
        return $own > 0 && (int)$u['id'] === $own;
    } catch (Throwable $e) { return false; }
}
function mxa_is_owner(?array $u): bool {
    // nur die echte Besitzerin (Schutz IHRES Matrix-Kontos) – RootAdmin siehe mxa_is_root
    try { $own = auth_owner_id(); return $u && empty($u['preview']) && $own > 0 && (int)($u['id'] ?? 0) === $own; } catch (Throwable $e) { return false; }
}
/** 👑 Hauptregel 2026-12-19: RootAdmin in eigener 2FA-Web-Sitzung zählt wie die Besitzerin – außer beim Matrix-Konto der Besitzerin selbst */
function mxa_is_root(?array $u): bool {
    try { return $u !== null && function_exists('roles_root_session') && roles_root_session($u); } catch (Throwable $e) { return false; }
}

/** Darf dieses Konto JETZT (Neu-Prüfung jeder Tor-Sitzung)? '' = ja, sonst Grund */
function mxa_deny_reason(?array $u): string {
    try {
        if (!$u || empty($u['id'])) return 'login';
        if (!empty($u['preview'])) return 'vorschau';
        if (isset($u['active']) && !(int)$u['active']) return 'gesperrt';
        if (user_expired($u)) return 'abgelaufen';
        if (dr_banned((int)$u['id'])) return 'gebannt';
        require_once __DIR__ . '/nexusacct.php';
        if (nx_panic_on()) return 'panik';
        if (!mxa_is_rootadmin($u)) return 'recht';
        $full = user_load((int)$u['id']) ?: $u;
        if (!user_has_2fa($full)) return 'zweifaktor';
        return mxa_synapse_reason($full);
    } catch (Throwable $e) {
        error_log('chatadmin: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/**
 * Wäre dieses Konto nach dem Abgleich Synapse-Admin? '' = ja, sonst Grund. Ohne Synapse-Admin scheitert jede Anmeldung im GhostChat-Admin –
 * darum lässt das Tor nur durch, wen auch der Abgleich zum Synapse-Admin macht (sonst verwirrender Fehler erst nach „Mit GhostID anmelden“).
 * Gleiche Bedingung wie der Abgleich (Besitzerin 2026-12-13, Entscheidung „A“; tools/sso-admin.php ssoa_subs + ssoa_matrix_admin_ok):
 *   - Name auf der RootAdmin-Liste des Servers (/etc/ghostnode/superusers – nur diese Liste geht in den Abgleich, die Besitzerin-Eintragung
 *     /etc/ghostnode/besitzerin bisher nicht; nimmt der Abgleich sie auf, hier roles_is_superuser($u) statt der Liste prüfen)
 *   - Recht chat.access (OIDC-App „matrix“)
 *   - dieselbe Prüfung wie das Darkroom-Tor im Abgleich: dr_deny_reason($u, true) (Verified 18+, aktiv, nicht gebannt/abgelaufen, Recht
 *     darkroom.access bei Sperre „hart“) – ein Synapse-Admin könnte sich sonst per Admin-Schnittstelle in die 🔞-Räume setzen
 *   - Zwei-Faktor eingerichtet (dr_2fa_reason)
 * Fehler → 'fehler' (fail closed).
 */
function mxa_synapse_reason(array $u): string {
    try {
        $name = roles_su_norm((string)($u['username'] ?? ''));
        if ($name === '' || !in_array($name, array_map('roles_su_norm', sv_superusers()), true) || !roles_is_superuser($u)) return 'synapse_liste';
        $perms = isset($u['permissions']) ? (array)$u['permissions'] : roles_user_permissions((int)$u['id']);
        if (!in_array('chat.access', $perms, true)) return 'synapse_recht';
        if (dr_deny_reason($u, true) !== '') return 'synapse_18';
        if (dr_2fa_reason($u) !== '') return 'zweifaktor';
        return '';
    } catch (Throwable $e) {
        error_log('chatadmin: Synapse-Admin-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/**
 * Ticket ausstellen (Webseite, laufende Anmeldung): mxa_deny_reason + Passwortwechsel + Sicherheitsstufe + nie aus einer Anmeldung ohne
 * zweiten Faktor (Schalter der Besitzerin) + diese Anmeldung hat einen zweiten Faktor bewiesen + FRISCHE Bestätigung (sv_stepup, 5 min;
 * auf Stufe „passkey“ verlangt sv_stepup Passwort + Passkey mit Prüfung am Gerät).
 */
function mxa_issue_reason(?array $u): string {
    $r = mxa_deny_reason($u);
    if ($r !== '') return $r;
    try {
        if (!empty($u['must_change_pw'])) return 'passwort';
        $full = user_load((int)$u['id']) ?: $u;
        if (twofa_session_unproved($full) || (!empty($_SESSION['auth']['no2fa']) && !twofa_session_proved($full))) return 'no2fa';
        if (!twofa_session_proved($full) || twofa_pk_outside_reason($full) !== '') return 'zweifaktor_anmeldung';
        if (function_exists('sec_session_ok') && !sec_session_ok($full)) return 'sicherheit';
        if (!twofa_fresh_ok($u)) return 'stepup';
        if (current_session_id() === '') return 'login';
        return '';
    } catch (Throwable $e) {
        error_log('chatadmin: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

function mxa_reason_text(string $why): string {
    return [
        'login' => 'Bitte zuerst auf der Webseite anmelden.',
        'vorschau' => 'Nicht während „Ansicht als Rolle“ – erst die Vorschau beenden.',
        'gesperrt' => 'Dein Konto ist gesperrt.',
        'abgelaufen' => 'Dein Konto ist abgelaufen.',
        'gebannt' => 'Für dein Konto gilt ein Bann.',
        'panik' => 'Der Not-Aus der Webseite ist aktiv – der GhostChat-Admin ist geschlossen.',
        'recht' => 'Der GhostChat-Admin ist nur für RootAdmins (RootAdmin-Liste des Servers) und die Besitzerin.',
        'synapse_liste' => 'Synapse-Admin vergibt der Abgleich nur an Namen auf der RootAdmin-Liste des Servers – als root eintragen: ghostnode rootadmin add <Name>. Die Eintragung als Besitzerin allein reicht dafür noch nicht.',
        'synapse_recht' => 'Deinem Konto fehlt das Recht „GhostChat“ – ohne das wird dein Matrix-Konto kein Synapse-Admin, und der GhostChat-Admin bleibt zu.',
        'synapse_18' => 'Synapse-Admin (und damit der GhostChat-Admin) bekommen nur RootAdmins, die selbst die 18+-Prüfung der Webseite bestehen (Verified 18+, nicht gesperrt oder gebannt) – Entscheidung der Besitzerin. Dein Konto erfüllt das gerade nicht.',
        'zweifaktor' => 'Der GhostChat-Admin geht nur mit Zwei-Faktor-Anmeldung. Richte sie unter „Mein Konto → Zwei-Faktor“ ein.',
        'zweifaktor_anmeldung' => 'Diese Anmeldung lief ohne zweiten Faktor. Bitte abmelden und mit 2FA neu anmelden.',
        'no2fa' => 'Diese Anmeldung hat den zweiten Faktor übersprungen – damit öffnet sich der GhostChat-Admin nie. Bitte mit allen Faktoren anmelden.',
        'stepup' => 'Bitte abmelden und mit 2FA neu anmelden – danach den GhostChat-Admin erneut öffnen.',
        'passwort' => 'Bitte zuerst dein Passwort ändern.',
        'sicherheit' => 'Deine Sicherheitsstufe verlangt eine Anmeldung mit allen Faktoren.',
        'aus' => 'Der GhostChat-Admin ist auf diesem Server aus (ghostnode matrix admin an).',
        'abgemeldet' => 'Deine Anmeldung auf der Webseite ist beendet.',
        'fehler' => 'Die Prüfung ist gerade nicht möglich – bitte später erneut versuchen.',
    ][$why] ?? 'Kein Zugang.';
}

/**
 * Rücksprung nur auf /admin/… dieses Hosts – ohne Anfrage-Teil: Die SSO-Rückkehr kommt als /admin/?loginToken=… an; läuft gerade dann die
 * Tor-Sitzung ab, darf der Anmelde-Token nie über die Webseite (Adresse, Protokolle, Ticket-Tabelle) weiterwandern. Synapse Admin führt
 * seine Ansichten im #-Teil, der bleibt.
 */
function mxa_clean_return(string $r): string {
    $r = dr_clean_return($r);
    $h = strpos($r, '#');
    $frag = $h === false ? '' : substr($r, $h);
    $p = (string)strtok($h === false ? $r : substr($r, 0, $h), '?');
    return str_starts_with($p, '/admin/') && !preg_match('#/\.{1,2}(/|$)|%2e|%2f|//#i', $p) ? $p . $frag : '/admin/';
}

// ---------------------------------------------------------------- Ticket + Bindung

function mxa_sign(string $payload, string $key): string { return dr_b64u(hash_hmac('sha256', MXA_SIG_CONTEXT . $payload, $key, true)); }
function mxa_bind_ok(string $v): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{43}$/', $v); }
function mxa_bind_hash(string $raw): string { return dr_b64u(hash('sha256', 'gn-chatadmin-bind|' . $raw, true)); }
function mxa_bind_cookie_header(string $raw): string {
    return MXA_BIND_COOKIE . '=' . ($raw === '' ? 'x; Max-Age=0' : $raw . '; Max-Age=' . MXA_BIND_TTL) . '; Path=/; Secure; HttpOnly; SameSite=Lax';
}
function mxa_cookie_header(string $raw): string {
    return MXA_COOKIE . '=' . ($raw === '' ? 'x; Max-Age=0' : $raw . '; Max-Age=' . MXA_MAX) . '; Path=/; Secure; HttpOnly; SameSite=Lax';
}

function mxa_ticket_issue(array $u, string $wsid, string $ret, array $c, string $bind, ?int $now = null): string {
    $now = $now ?? time();
    if (!preg_match('/^[0-9a-f]{16,64}$/', $wsid)) throw new InvalidArgumentException('Keine gültige Sitzung der Webseite.');
    if (!mxa_bind_ok($bind)) throw new InvalidArgumentException('Keine Browser-Bindung.');
    mxa_schema();
    $db = site_db();
    if (random_int(1, 20) === 1) $db->prepare('DELETE FROM mxa_tickets WHERE expires < ?')->execute([$now - 300]);
    $nonce = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO mxa_tickets (nonce, user_id, wsid, ret, host, expires) VALUES (?, ?, ?, ?, ?, ?)')
       ->execute([$nonce, (int)$u['id'], $wsid, mxa_clean_return($ret), $c['host'], $now + MXA_TICKET_TTL]);
    $p = dr_b64u(json_encode(['v' => 1, 'n' => $nonce, 'h' => $c['host'], 'e' => $now + MXA_TICKET_TTL, 'b' => $bind], JSON_UNESCAPED_SLASHES));
    return $p . '.' . mxa_sign($p, $c['key']);
}

function mxa_ticket_redeem(string $tok, string $reqHost, array $c, string $bindRaw, ?int $now = null): ?array {
    $now = $now ?? time();
    if (!preg_match('/^([A-Za-z0-9_-]{20,400})\.([A-Za-z0-9_-]{43})$/', $tok, $m)) return null;
    if (!hash_equals(mxa_sign($m[1], $c['key']), $m[2])) return null;
    $d = json_decode(dr_b64u_dec($m[1]), true);
    if (!is_array($d) || ($d['v'] ?? 0) !== 1 || !is_string($d['n'] ?? null) || !preg_match('/^[0-9a-f]{32}$/', $d['n'])) return null;
    if (!is_string($d['h'] ?? null) || !hash_equals($c['host'], $d['h']) || strtolower($reqHost) !== $c['host']) return null;
    $e = $d['e'] ?? null;
    if (!is_int($e) || $e < $now || $e > $now + MXA_TICKET_TTL) return null;
    if (!is_string($d['b'] ?? null) || !mxa_bind_ok($d['b']) || !mxa_bind_ok($bindRaw) || !hash_equals($d['b'], mxa_bind_hash($bindRaw))) return null;
    mxa_schema();
    $db = site_db();
    $st = $db->prepare('SELECT nonce, user_id, wsid, ret, host, expires FROM mxa_tickets WHERE nonce = ?');
    $st->execute([$d['n']]);
    $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$row || (int)$row['expires'] < $now || !hash_equals($c['host'], (string)$row['host']) || (int)$row['user_id'] <= 0) return null;
    $del = $db->prepare('DELETE FROM mxa_tickets WHERE nonce = ?');
    $del->execute([$d['n']]);
    if ($del->rowCount() !== 1) return null;
    $row['ret'] = mxa_clean_return((string)$row['ret']);
    return $row;
}

// ---------------------------------------------------------------- Tor-Sitzung

function mxa_revalidate(int $uid, string $wsid, ?int $sv): string {
    try {
        $u = user_load($uid);
        if (!$u) return 'login';
        if ($sv !== null && (int)$u['session_version'] !== $sv) return 'abgemeldet';
        if (!dr_ws_alive($wsid, $uid)) return 'abgemeldet';
        return mxa_deny_reason($u);
    } catch (Throwable $e) {
        error_log('chatadmin: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

function mxa_session_create(int $uid, string $wsid, int $sv, array $c, ?int $now = null): string {
    $now = $now ?? time();
    mxa_schema();
    $raw = dr_b64u(random_bytes(32));
    site_db()->prepare('INSERT INTO mxa_sessions (id, user_id, wsid, sv, gen, created, seen, checked) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
             ->execute([hash('sha256', $raw), $uid, $wsid, $sv, $c['gen'], $now, $now, $now]);
    return $raw;
}

/**
 * Bei JEDER Anfrage: ['', Sitzung] = durchlassen, sonst [Grund, null]. Not-Aus jedes Mal (alle Sitzungen weg), Rest spätestens alle MXA_RECHECK s.
 * Generation (MXA_GEN) wechselt bei jedem „admin an“ – alte Sitzungen gelten dann nie wieder.
 */
function mxa_session_check(string $raw, array $c, ?int $now = null): array {
    $now = $now ?? time();
    try {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $raw)) return ['keine', null];
        mxa_schema();
        $db = site_db();
        require_once __DIR__ . '/nexusacct.php';
        if (nx_panic_on()) { $db->exec('DELETE FROM mxa_sessions'); return ['panik', null]; }
        $id = hash('sha256', $raw);
        $st = $db->prepare('SELECT id, user_id, wsid, sv, gen, created, seen, checked, tok, mxid FROM mxa_sessions WHERE id = ?'); $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$s) return ['keine', null];
        $kill = function (string $why) use ($db, $id): array { $db->prepare('DELETE FROM mxa_sessions WHERE id = ?')->execute([$id]); return [$why, null]; };
        if (!hash_equals($c['gen'], (string)$s['gen'])) return $kill('aus');
        if ($now - (int)$s['created'] > MXA_MAX || (int)$s['created'] > $now + 60) return $kill('ablauf');
        if ($now - (int)$s['seen'] > MXA_IDLE) return $kill('leerlauf');
        if ($now - (int)$s['checked'] >= MXA_RECHECK || (int)$s['checked'] > $now + 60) {
            $why = mxa_revalidate((int)$s['user_id'], (string)$s['wsid'], (int)$s['sv']);
            if ($why !== '') return $kill($why);
            $db->prepare('UPDATE mxa_sessions SET checked = ?, seen = ? WHERE id = ?')->execute([$now, $now, $id]);
        } elseif ($now - (int)$s['seen'] >= MXA_SEEN_STEP) {
            $db->prepare('UPDATE mxa_sessions SET seen = ? WHERE id = ?')->execute([$now, $id]);
        }
        return ['', $s];
    } catch (Throwable $e) {
        error_log('chatadmin: Tor-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return ['fehler', null];
    }
}

/** Tor-Sitzungen beenden (Abmelden auf der Webseite, Passwortwechsel …) */
function mxa_revoke_ws(string $wsid): void {
    if ($wsid === '' || setting('chatadmin_schema', '0') !== '1') return;
    site_db()->prepare('DELETE FROM mxa_sessions WHERE wsid = ?')->execute([$wsid]);
}
function mxa_revoke_user(int $uid): void {
    if ($uid <= 0 || setting('chatadmin_schema', '0') !== '1') return;
    site_db()->prepare('DELETE FROM mxa_sessions WHERE user_id = ?')->execute([$uid]);
}
function mxa_cleanup(?int $now = null): int {
    if (setting('chatadmin_schema', '0') !== '1') return 0;
    $now = $now ?? time();
    $db = site_db();
    $a = $db->prepare('DELETE FROM mxa_tickets WHERE expires < ?'); $a->execute([$now]);
    $b = $db->prepare('DELETE FROM mxa_sessions WHERE created < ? OR seen < ? OR created > ?'); $b->execute([$now - MXA_MAX, $now - MXA_IDLE, $now + 60]);
    return $a->rowCount() + $b->rowCount();
}

// ---------------------------------------------------------------- 🔞 Ausschluss

/**
 * Raum-IDs der 🔞-Räume: Ausschluss-Liste des Servers (matrix-ausschluss.json, schreibt „ghostnode matrix strip“ bzw. „admin an“) ∪ Räume der
 * Webseite (chat18_rooms). null = nicht lesbar → Raum-Funktionen gesperrt (fail closed).
 */
function mxa_excluded(array $c): ?array {
    try {
        $f = $c['exclude'];
        clearstatcache(true, $f);
        if (!@is_file($f) || is_link($f)) return null;
        $j = json_decode((string)@file_get_contents($f, false, null, 0, 1048576), true);
        if (!is_array($j) || ($j['v'] ?? null) !== 1 || !is_array($j['rooms'] ?? null)) return null;
        $ids = [];
        foreach ($j['rooms'] as $r) { if (!is_string($r)) return null; $ids[$r] = true; }
        require_once __DIR__ . '/chat18.php';
        ch18_schema();
        foreach (site_db()->query("SELECT room_id FROM chat18_rooms WHERE room_id <> ''")->fetchAll(PDO::FETCH_COLUMN) as $r) $ids[(string)$r] = true;
        return $ids;
    } catch (Throwable $e) {
        error_log('chatadmin: Ausschluss-Liste nicht lesbar – ' . $e->getMessage());
        return null;
    }
}

/** Darf $u 🔞-Räume sehen/verwalten? Besitzerin oder RootAdmin (eigene 2FA-Sitzung, eigenes Verified 18+, kein Not-Aus) – nur, wenn JETZT durchs Darkroom-Tor (dr_deny_reason). */
function mxa_adult_ok(?array $u): bool {
    // Besitzerin 2026-12-20: auch RootAdmin (eigene 2FA-Web-Sitzung) – aber nur mit EIGENEM gültigem Verified 18+ (automatisch oder manuell,
    // v18_valid_uid) und ohne Not-Aus; für alle gilt zusätzlich das Darkroom-Tor (dr_deny_reason: Verified 18+, NSFW-Schalter, Panik, Wartung)
    try {
        if (dr_deny_reason($u) !== '') return false;
        if (mxa_is_owner($u)) return true;
        if (!mxa_is_root($u) || nx_panic_on()) return false;
        require_once __DIR__ . '/age18acc.php';
        return v18_valid_uid((int)$u['id']);
    } catch (Throwable $e) { return false; }
}

// ---------------------------------------------------------------- Verbindung zu Synapse (nur 127.0.0.1, ohne Proxy)

/** → [Status, Inhalt]. Tests ersetzen die Verbindung über $GLOBALS['mxa_transport'] (callable mit denselben Argumenten). */
function mxa_http(array $c, string $method, string $path, ?string $token, ?string $body): array {
    if (isset($GLOBALS['mxa_transport']) && is_callable($GLOBALS['mxa_transport'])) return ($GLOBALS['mxa_transport'])($method, $path, $token, $body);
    $ch = curl_init($c['api'] . $path);
    $h = ['Accept: application/json'];
    if ($token !== null) $h[] = 'Authorization: Bearer ' . $token;
    if ($body !== null) $h[] = 'Content-Type: application/json';
    $buf = ''; $over = false;
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 60, CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
        CURLOPT_WRITEFUNCTION => function ($ch, $d) use (&$buf, &$over) { if (strlen($buf) + strlen($d) > MXA_RESP_MAX) { $over = true; return 0; } $buf .= $d; return strlen($d); }]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($ok === false || $over || $code === 0) return [0, ''];
    return [$code, $buf];
}

/**
 * Ziel-Raum 🔞? true/false, null = nicht feststellbar (fail closed). Liste ODER Zustand dev.ghostnode-labs.adult im Raum – der Zustand zählt
 * nur, wenn ihn das System-Konto gesetzt hat: Sonst könnte jede Person, die in ihrem eigenen Raum Zustände setzen darf, den Raum mit
 * dieser Markierung vor der Moderation verstecken (Raum + Meldungen daraus wären für RootAdmins unsichtbar). Echte 🔞-Räume legt nur
 * gnsystem an und markiert sie selbst (ghostnode matrix strip) – sie stehen außerdem auf der Ausschluss-Liste.
 */
function mxa_room_adult(array $c, string $room, ?array $excl, string $token, bool $requireState = false): ?bool {
    if ($excl === null) return null;
    if (isset($excl[$room])) return true;
    [$st, $b] = mxa_http($c, 'GET', '/_synapse/admin/v1/rooms/' . rawurlencode($room) . '/state', $token, null);
    if ($st === 404 && !$requireState) return false;   // Raum gibt es nicht – Synapse antwortet selbst
    $j = $st === 200 ? json_decode($b, true) : null;
    if (!is_array($j) || !is_array($j['state'] ?? null)) return null;
    foreach ($j['state'] as $e) if (is_array($e) && ($e['type'] ?? null) === MXA_FLAG && ($e['sender'] ?? null) === $c['bot']) return true;
    return false;
}

/** Token gehört zum Konto der Tor-Sitzung? (Matrix-Konto mit OIDC-Kennung = Konto-Nummer) → Matrix-ID oder '' (nein) */
function mxa_token_owner(array $c, string $token, int $uid, ?string $mxid = null): string {
    if ($mxid === null) {
        [$st, $b] = mxa_http($c, 'GET', '/_matrix/client/v3/account/whoami', $token, null);
        $j = $st === 200 ? json_decode($b, true) : null;
        $mxid = is_array($j) && is_string($j['user_id'] ?? null) ? $j['user_id'] : '';
    }
    if (!preg_match('/^@[A-Za-z0-9._=\/+-]{1,255}:[a-z0-9.-]{1,200}(:[0-9]{1,5})?$/', $mxid) || $mxid === $c['bot']) return '';
    [$st, $b] = mxa_http($c, 'GET', '/_synapse/admin/v2/users/' . rawurlencode($mxid), $token, null);
    $j = $st === 200 ? json_decode($b, true) : null;
    if (!is_array($j)) return '';
    foreach ((array)($j['external_ids'] ?? []) as $x)
        if (is_array($x) && ($x['auth_provider'] ?? null) === $c['idp'] && (string)($x['external_id'] ?? '') === (string)$uid) return $mxid;
    return '';
}

/** GhostID (OIDC-Kennung) eines Matrix-Kontos laut Synapse-Antwort → Konto-Nummer oder 0 */
function mxa_target_sub(array $c, array $cur): int {
    foreach ((array)($cur['external_ids'] ?? []) as $x)
        if (is_array($x) && ($x['auth_provider'] ?? null) === $c['idp'] && preg_match('/^[1-9][0-9]{0,11}$/', (string)($x['external_id'] ?? ''))) return (int)$x['external_id'];
    return 0;
}

/**
 * Darf $u dieses Ziel-Konto bearbeiten/deaktivieren/Geräte löschen? '' = ja, sonst Meldung. Besitzerin-Schutz wie auf der Webseite: das
 * Matrix-Konto der Besitzerin ändert nur sie selbst; andere Synapse-Admins (= RootAdmins über den Abgleich) ändert nur die Besitzerin –
 * wer RootAdmin ist, regelt allein die RootAdmin-Liste des Servers. Das eigene Konto bleibt frei (z. B. eigene Geräte abmelden).
 */
function mxa_target_guard(array $c, array $u, array $cur, string $target, string $myMx): string {
    if ($myMx !== '' && hash_equals($myMx, $target)) return '';
    if (mxa_is_owner($u)) return '';
    $own = auth_owner_id();
    if ($own > 0 && mxa_target_sub($c, $cur) === $own) return 'Das Matrix-Konto der Besitzerin ändert nur sie selbst.';
    if (mxa_is_root($u)) return '';   // 👑 RootAdmin (eigene 2FA-Sitzung): auch andere Synapse-Admins – nie das Konto der Besitzerin (oben)
    if (!empty($cur['admin'])) return 'Andere Synapse-Admins (RootAdmins) ändert nur die Besitzerin – wer RootAdmin ist, regelt die RootAdmin-Liste des Servers.';
    return '';
}

/** Entsperren/Wieder-Aktivieren erlaubt? '' = ja: verknüpfte GhostID aktiv, nicht abgelaufen/gebannt, Recht chat.access. Fehler → nein. */
function mxa_unlock_reason(array $c, array $cur): string {
    $no = 'Entsperren nur für Konten, die GhostChat laut Webseite nutzen dürfen (aktiv, nicht gebannt, Recht „GhostChat“) – sonst sperrt der Abgleich sie ohnehin wieder. Bann/Recht auf der Webseite ändern.';
    try {
        $sub = mxa_target_sub($c, $cur);
        $w = $sub > 0 ? user_load($sub) : null;
        if (!$w || (isset($w['active']) && !(int)$w['active']) || user_expired($w) || dr_banned($sub)) return $no;
        $perms = isset($w['permissions']) ? (array)$w['permissions'] : roles_user_permissions($sub);
        return in_array('chat.access', $perms, true) ? '' : $no;
    } catch (Throwable $e) {
        error_log('chatadmin: Entsperr-Prüfung fehlgeschlagen – ' . $e->getMessage());
        return $no;
    }
}

// ---------------------------------------------------------------- Schnittstellen-Filter (/admin-api/…)

/** Pfad in Teile zerlegen und gegen MXA_ROUTES prüfen → [Art, Parameter] oder null */
function mxa_route(string $method, array $segs, array $routes = MXA_ROUTES): ?array {
    $pat = [
        'v' => '/^(r0|v3)$/', 'room' => '/^!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+\/-]{1,200}:[a-z0-9.-]{1,200}(:[0-9]{1,5})?)$/D',
        'user' => '/^@[A-Za-z0-9._=\/+-]{1,255}:[a-z0-9.-]{1,200}(:[0-9]{1,5})?$/D', 'media' => '/^[A-Za-z0-9_-]{1,255}$/D',
        'server' => '/^[a-z0-9.-]{1,255}(:[0-9]{1,5})?$/D', 'dest' => '/^[a-z0-9.-]{1,255}(:[0-9]{1,5})?$/D', 'tok' => '/^[A-Za-z0-9._~-]{1,64}$/D',
        'id' => '/^[0-9]{1,18}$/D', 'dev' => '/^[A-Za-z0-9._~+=-]{1,255}$/D',
    ];
    foreach ($routes as [$m, $p, $kind]) {
        if ($m !== $method) continue;
        $tp = explode('/', $p);
        if (count($tp) !== count($segs)) continue;
        $par = []; $ok = true;
        foreach ($tp as $i => $t) {
            if (preg_match('/^\{([a-z]+)\}$/', $t, $mm)) {
                if (!preg_match($pat[$mm[1]], $segs[$i])) { $ok = false; break; }
                $par[$mm[1]] = $segs[$i];
            } elseif ($t !== $segs[$i]) { $ok = false; break; }
        }
        if ($ok) return [$kind, $par];
    }
    return null;
}

/** JSON-Antwort im Matrix-Stil */
function mxa_json(int $code, array $d): array {
    return [$code, ['Content-Type: application/json', 'Cache-Control: no-store', 'X-Content-Type-Options: nosniff'], json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
}
function mxa_deny(int $code, string $msg, string $err = 'M_FORBIDDEN'): array { return mxa_json($code, ['errcode' => $err, 'error' => $msg]); }

/** Audit: Methode + Pfad (🔞-Raum-IDs maskiert); volle Angabe bei 🔞 nur ins 18+-Protokoll */
function mxa_audit(?array $u, string $method, string $path, string $query, int $code, array $adultIds, string $note = ''): void {
    $masked = $path;
    foreach ($adultIds as $id) { $masked = str_replace([$id, rawurlencode($id)], '🔞***', $masked); }
    $q = $query !== '' ? '?' . mb_substr($query, 0, 200) : '';
    foreach ($adultIds as $id) { $q = str_replace([$id, rawurlencode($id)], '🔞***', $q); }
    $write = $method !== 'GET';
    audit('GhostChat-Admin: ' . $method . ' ' . mb_substr($masked, 0, 90), mb_substr($masked . $q, 0, 400) . ' → ' . $code . ($note !== '' ? ' · ' . $note : ''),
        $write || $code === 403 ? 'security' : 'info', $u);
    if ($adultIds) {
        try { require_once __DIR__ . '/chat18.php'; ch18_log('18+ GhostChat-Admin: ' . $method, $path . $q . ' → ' . $code, 'security', $u); } catch (Throwable $e) { /* Protokoll ist kein Tor */ }
    }
}

/**
 * Synapse Admin 0.11.4 nimmt als Server-Adresse nur einen Ursprung ohne Pfad (isValidBaseUrl in src/synapse/synapse.ts) – darum ist
 * restrictBaseUrl https://chat.<domain>, und nginx reicht dort /_matrix/client/… und /_synapse/admin/… (hinter dem Tor) an diesen Filter.
 * Beide Wege landen in derselben Prüfung: nur diese zwei Anfänge werden auf /admin-api/… abgebildet, alles andere bleibt, wie es ist (→ 403).
 */
function mxa_api_uri(string $uri): string {
    return str_starts_with($uri, '/_matrix/client/') || str_starts_with($uri, '/_synapse/admin/') ? '/admin-api' . $uri : $uri;
}

/**
 * Eine Anfrage an /admin-api/… (nach gültiger Tor-Sitzung $s) → [Status, Köpfe, Inhalt].
 * $hdr: authorization, origin, sec_fetch_site (kleingeschriebene Schlüssel), $uri = REQUEST_URI.
 */
function mxa_api(array $s, string $method, string $uri, array $hdr, string $body, array $c): array {
    $uid = (int)$s['user_id'];
    $u = user_load($uid);
    if (!$u) return mxa_deny(401, 'Nicht angemeldet.', 'M_UNKNOWN_TOKEN');
    $method = strtoupper($method);
    // Herkunft: nur die Oberfläche selbst (gleicher Host) – nie eine fremde Seite mit dem Cookie
    $origin = strtolower((string)($hdr['origin'] ?? ''));
    $fetch = strtolower((string)($hdr['sec_fetch_site'] ?? ''));
    if (($origin !== '' && $origin !== 'https://' . $c['host']) || ($fetch !== '' && !in_array($fetch, ['same-origin', 'none'], true))) {
        mxa_audit($u, $method, '(fremde Herkunft)', '', 403, []);
        return mxa_deny(403, 'Nur über die Oberfläche auf ' . $c['host'] . '.');
    }
    $qpos = strpos($uri, '?');
    $path = $qpos === false ? $uri : substr($uri, 0, $qpos);
    $query = $qpos === false ? '' : substr($uri, $qpos + 1);
    // access_token als Anfrage-Parameter nie (Token nur im Kopf – gleicher Weg wie die Bindung an das Tor-Konto, nie in Adressen/Protokollen)
    if (!str_starts_with($path, '/admin-api/') || strlen($uri) > 2048 || strlen($query) > 1500 || !preg_match('#^[A-Za-z0-9._~%&=+\-:!@,*/$\'()]*$#', $query)
        || in_array('access_token', array_map(fn($kv) => strtolower(urldecode(explode('=', $kv, 2)[0])), explode('&', $query)), true)) {
        mxa_audit($u, $method, '(ungültige Adresse)', '', 403, []);
        return mxa_deny(403, 'Ungültige Adresse.');
    }
    $segs = [];
    foreach (explode('/', substr($path, strlen('/admin-api/'))) as $raw) {
        $d = rawurldecode($raw);
        if ($d === '' || $d === '.' || $d === '..' || preg_match('/[\x00-\x20\x7f\/\\\\?#]/', $d)) { mxa_audit($u, $method, '(ungültige Adresse)', '', 403, []); return mxa_deny(403, 'Ungültige Adresse.'); }
        $segs[] = $d;
    }
    $rt = mxa_route($method, $segs);
    $logPath = '/' . implode('/', $segs);
    if (!$rt) { mxa_audit($u, $method, $logPath, $query, 403, [], 'nicht freigegeben'); return mxa_deny(403, 'Diese Funktion ist im GhostChat-Admin nicht freigegeben.'); }
    [$kind, $par] = $rt;
    // öffentliche Raumliste nur des eigenen Servers: „server=“ ließe Synapse fremde Server abfragen (und deren Räume ungeprüft zeigen)
    if ($kind === 'public' && in_array('server', array_map(fn($kv) => strtolower(urldecode(explode('=', $kv, 2)[0])), explode('&', $query)), true)) {
        mxa_audit($u, $method, $logPath, '', 403, [], 'fremder Server'); return mxa_deny(403, 'Nur die Raumliste dieses Servers.');
    }
    $fwd = '/' . implode('/', array_map('rawurlencode', $segs)) . ($query !== '' ? '?' . $query : '');

    // ---- Anmeldung (ohne Token)
    if ($kind === 'sso') {
        parse_str($query, $q);
        $r = is_string($q['redirectUrl'] ?? null) ? $q['redirectUrl'] : '';
        if (!str_starts_with($r, 'https://' . $c['host'] . '/admin/') || strlen($r) > 1000 || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $r)) {
            mxa_audit($u, $method, $logPath, '', 403, [], 'Rücksprung ungültig'); return mxa_deny(403, 'Ungültiger Rücksprung.');
        }
        mxa_audit($u, $method, $logPath, '', 302, []);
        return [302, ['Cache-Control: no-store', 'Location: https://' . $c['hs'] . '/_matrix/client/v3/login/sso/redirect?redirectUrl=' . rawurlencode($r)], ''];
    }
    $tok = '';
    if (preg_match('/^Bearer ([A-Za-z0-9._~+\/=-]{8,512})$/', (string)($hdr['authorization'] ?? ''), $mm)) $tok = $mm[1];
    if ($kind === 'login') {
        $j = json_decode($body, true);
        if (!is_array($j) || ($j['type'] ?? null) !== 'm.login.token' || !is_string($j['token'] ?? null) || strlen($j['token']) > 512) {
            mxa_audit($u, $method, $logPath, '', 403, [], 'nur m.login.token');
            return mxa_deny(403, 'Anmeldung nur über „Mit GhostID anmelden“ (SSO).');
        }
        $send = ['type' => 'm.login.token', 'token' => $j['token'], 'initial_device_display_name' => 'GhostChat-Admin (Synapse Admin)'];
        if (is_string($j['device_id'] ?? null) && preg_match('/^[A-Za-z0-9._~+=-]{1,255}$/', $j['device_id'])) $send['device_id'] = $j['device_id'];
        [$st, $b] = mxa_http($c, 'POST', $fwd, null, json_encode($send));
        $r = $st === 200 ? json_decode($b, true) : null;
        if (!is_array($r)) { mxa_audit($u, $method, $logPath, '', $st ?: 502, [], 'Anmeldung abgelehnt'); return [$st ?: 502, ['Content-Type: application/json', 'Cache-Control: no-store'], $st ? $b : '{"errcode":"M_UNKNOWN","error":"Synapse antwortet nicht."}']; }
        $nt = is_string($r['access_token'] ?? null) && preg_match('/^[A-Za-z0-9._~+\/=-]{8,512}$/', $r['access_token']) ? $r['access_token'] : '';
        $mx = $nt !== '' ? mxa_token_owner($c, $nt, $uid, is_string($r['user_id'] ?? null) ? $r['user_id'] : '') : '';
        if ($mx === '') {
            if ($nt !== '') mxa_http($c, 'POST', '/_matrix/client/v3/logout', $nt, '{}');   // Token sofort ungültig machen
            mxa_audit($u, $method, $logPath, '', 403, [], 'Matrix-Konto passt nicht / kein Synapse-Admin');
            return mxa_deny(403, 'Dieses Matrix-Konto gehört nicht zu deiner GhostID-Anmeldung oder ist (noch) kein Synapse-Admin (Abgleich alle 5 min, nur RootAdmins).');
        }
        site_db()->prepare('UPDATE mxa_sessions SET tok = ?, mxid = ? WHERE id = ?')->execute([hash('sha256', $nt), $mx, $s['id']]);
        mxa_audit($u, $method, $logPath, '', 200, [], 'angemeldet als ' . $mx);
        return [200, ['Content-Type: application/json', 'Cache-Control: no-store', 'X-Content-Type-Options: nosniff'], $b];
    }
    if (in_array($kind, ['versions', 'flows'], true)) {
        [$st, $b] = mxa_http($c, 'GET', $fwd, null, null);
        return [$st ?: 502, ['Content-Type: application/json', 'Cache-Control: no-store', 'X-Content-Type-Options: nosniff'], $st ? $b : '{}'];
    }

    // ---- ab hier nur mit Token des eigenen Matrix-Kontos
    if ($tok === '') { mxa_audit($u, $method, $logPath, $query, 401, [], 'ohne Token'); return mxa_deny(401, 'Bitte im GhostChat-Admin anmelden.', 'M_MISSING_TOKEN'); }
    $th = hash('sha256', $tok);
    $myMx = (string)$s['mxid'];
    if (!hash_equals((string)$s['tok'], $th)) {
        $mx = mxa_token_owner($c, $tok, $uid);
        if ($mx === '') { mxa_audit($u, $method, $logPath, $query, 403, [], 'Token gehört nicht zur Anmeldung'); return mxa_deny(403, 'Dieses Matrix-Konto gehört nicht zu deiner GhostID-Anmeldung.'); }
        site_db()->prepare('UPDATE mxa_sessions SET tok = ?, mxid = ? WHERE id = ?')->execute([$th, $mx, $s['id']]);
        $myMx = $mx;
    }
    if ($kind === 'logout') {
        [$st, $b] = mxa_http($c, 'POST', $fwd, $tok, '{}');
        site_db()->prepare("UPDATE mxa_sessions SET tok = '', mxid = '' WHERE id = ?")->execute([$s['id']]);
        mxa_audit($u, $method, $logPath, '', $st ?: 502, []);
        return [$st ?: 502, ['Content-Type: application/json', 'Cache-Control: no-store'], $st ? $b : '{}'];
    }

    // ---- Konten: das System-Konto ist unantastbar; Admin-Rechte nur über den Abgleich; neue Konten nur über die Anmeldung
    if (in_array($kind, ['user_put', 'user_write'], true) && hash_equals($c['bot'], $par['user'])) {
        mxa_audit($u, $method, $logPath, $query, 403, [], 'System-Konto');
        return mxa_deny(403, 'Das System-Konto von GhostChat wird nur vom Server verwaltet.');
    }
    if ($kind === 'user_write') {   // Deaktivieren, Gerät löschen: erst das Ziel-Konto ansehen (Besitzerin, andere Synapse-Admins)
        [$st0, $b0] = mxa_http($c, 'GET', '/_synapse/admin/v2/users/' . rawurlencode($par['user']), $tok, null);
        $cur0 = $st0 === 200 ? json_decode($b0, true) : null;
        if (!is_array($cur0)) { mxa_audit($u, $method, $logPath, '', $st0 ?: 502, []); return [$st0 ?: 502, ['Content-Type: application/json', 'Cache-Control: no-store'], $st0 ? $b0 : '{}']; }
        if (($g = mxa_target_guard($c, $u, $cur0, $par['user'], $myMx)) !== '') { mxa_audit($u, $method, $logPath, '', 403, [], 'geschütztes Konto'); return mxa_deny(403, $g); }
    }
    $send = null;
    if ($kind === 'user_put') {
        $j = json_decode($body, true);
        if (!is_array($j) || strlen($body) > MXA_BODY_MAX) { mxa_audit($u, $method, $logPath, '', 400, []); return mxa_deny(400, 'Ungültige Angaben.', 'M_BAD_JSON'); }
        [$st, $b] = mxa_http($c, 'GET', '/_synapse/admin/v2/users/' . rawurlencode($par['user']), $tok, null);
        if ($st === 404) { mxa_audit($u, $method, $logPath, '', 403, [], 'Konto anlegen'); return mxa_deny(403, 'Neue Konten entstehen nur über „Mit GhostID anmelden“.'); }
        $cur = $st === 200 ? json_decode($b, true) : null;
        if (!is_array($cur)) { mxa_audit($u, $method, $logPath, '', $st ?: 502, []); return [$st ?: 502, ['Content-Type: application/json', 'Cache-Control: no-store'], $st ? $b : '{}']; }
        if (array_key_exists('admin', $j) && (bool)$j['admin'] !== (bool)($cur['admin'] ?? false)) {
            mxa_audit($u, $method, $logPath, '', 403, [], 'Admin-Recht ändern');
            return mxa_deny(403, 'Synapse-Admin vergibt nur der Abgleich (RootAdmins der Webseite) – nicht über diese Oberfläche.');
        }
        if (($g = mxa_target_guard($c, $u, $cur, $par['user'], $myMx)) !== '') { mxa_audit($u, $method, $logPath, '', 403, [], 'geschütztes Konto'); return mxa_deny(403, $g); }
        $send = [];
        foreach (MXA_USER_FIELDS as $k) if (array_key_exists($k, $j)) $send[$k] = $j[$k];
        if (isset($send['displayname']) && (!is_string($send['displayname']) || mb_strlen($send['displayname']) > 256)) unset($send['displayname']);
        if (isset($send['avatar_url']) && (!is_string($send['avatar_url']) || !preg_match('#^mxc://[a-z0-9.-]{1,200}(:[0-9]{1,5})?/[A-Za-z0-9_-]{1,255}$#', $send['avatar_url']))) unset($send['avatar_url']);
        foreach (['deactivated', 'locked'] as $k) if (isset($send[$k])) $send[$k] = (bool)$send[$k];
        // Entsperren/Wieder-Aktivieren: nur Konten, die GhostChat laut Webseite nutzen dürfen – sonst hebelte das einen Bann aus, bis der
        // Abgleich (alle 5 min) wieder sperrt. Sperren/Deaktivieren (Moderation) bleibt frei.
        if ((($send['locked'] ?? true) === false && !empty($cur['locked'])) || (($send['deactivated'] ?? true) === false && !empty($cur['deactivated']))) {
            if (($g = mxa_unlock_reason($c, $cur)) !== '') { mxa_audit($u, $method, $logPath, '', 403, [], 'Entsperren abgelehnt'); return mxa_deny(403, $g); }
        }
        $send = json_encode((object)$send);
    } elseif (in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
        if (strlen($body) > MXA_BODY_MAX) return mxa_deny(413, 'Zu groß.', 'M_TOO_LARGE');
        if ($body !== '') { $j = json_decode($body, true); if (!is_array($j)) { mxa_audit($u, $method, $logPath, '', 400, []); return mxa_deny(400, 'Ungültige Angaben.', 'M_BAD_JSON'); } $send = json_encode($j); }
        elseif ($method !== 'DELETE') $send = '{}';
    }

    // ---- 🔞-Räume
    $adultOk = mxa_adult_ok($u);
    $excl = (in_array($kind, ['room', 'dir'], true) || in_array($kind, MXA_ROOMLIST, true)) ? mxa_excluded($c) : [];
    if ($excl === null && !$adultOk) {
        mxa_audit($u, $method, $logPath, $query, 503, [], '18+-Ausschluss-Liste nicht lesbar');
        return mxa_deny(503, 'Raum-Funktionen sind gesperrt: die 18+-Ausschluss-Liste ist nicht lesbar (ghostnode matrix strip status).', 'M_UNKNOWN');
    }
    $adultIds = [];
    if ($kind === 'room' || $kind === 'dir') {
        $a = mxa_room_adult($c, $par['room'], $excl ?? [], $tok);
        if ($a === null) { mxa_audit($u, $method, $logPath, $query, 503, [$par['room']], 'Raum nicht prüfbar'); return mxa_deny(503, 'Raum gerade nicht prüfbar – bitte später erneut.', 'M_UNKNOWN'); }
        if ($a) {
            $adultIds = [$par['room']];
            if (!$adultOk || $kind === 'dir') {   // ins öffentliche Raumverzeichnis nie – auch nicht durch die Besitzerin
                mxa_audit($u, $method, $logPath, $query, 403, $adultIds, '18+-Raum');
                return mxa_deny(403, '18+-Räume sind im GhostChat-Admin gesperrt.');
            }
        }
    }

    if ($kind === 'report' && !$adultOk) {   // Einzelbericht (ansehen oder löschen): vorher den Raum des Berichts prüfen
        [$st0, $b0] = mxa_http($c, 'GET', '/_synapse/admin/v1/event_reports/' . rawurlencode($par['id']), $tok, null);
        $r0 = $st0 === 200 ? json_decode($b0, true) : null;
        if ($st0 !== 200 && $st0 !== 0) { mxa_audit($u, $method, $logPath, $query, $st0, []); return [$st0, ['Content-Type: application/json', 'Cache-Control: no-store'], $b0]; }
        $rid = is_array($r0) && is_string($r0['room_id'] ?? null) ? $r0['room_id'] : '';
        if ($rid === '' || mxa_room_adult($c, $rid, $excl, $tok) !== false) {
            mxa_audit($u, $method, $logPath, $query, 403, [], 'Bericht aus 18+-Raum oder nicht prüfbar');
            return mxa_deny(403, '18+-Räume sind im GhostChat-Admin gesperrt.');
        }
    }
    [$st, $b] = mxa_http($c, $method, $fwd, $tok, $send);
    if ($st === 0) { mxa_audit($u, $method, $logPath, $query, 502, $adultIds, 'Synapse antwortet nicht'); return mxa_deny(502, 'Synapse antwortet nicht.', 'M_UNKNOWN'); }
    $out = $b;
    if ($st === 200 && in_array($kind, MXA_ROOMLIST, true) && !$adultOk && $method === 'GET') {
        $j = json_decode($b, true);
        if (!is_array($j)) { mxa_audit($u, $method, $logPath, $query, 502, [], 'Antwort ungültig'); return mxa_deny(502, 'Ungültige Antwort von Synapse.', 'M_UNKNOWN'); }
        // 🔞? Liste/Webseite immer; Zustand dev.ghostnode-labs.adult je Raum: „creator“ = nur Räume des System-Kontos (Raumliste, sonst zu viele
        // Abfragen), „always“ = jeder Raum (Räume eines Kontos, öffentliche Liste, Meldungen). Fehler beim Prüfen → ausblenden (fail closed).
        $seen = [];
        $isAdult = function (string $rid, string $mode, string $creator = '') use ($c, $excl, $tok, &$seen): bool {
            if (isset($excl[$rid])) return true;
            if ($mode === 'none' || ($mode === 'creator' && $creator !== $c['bot'])) return false;
            return $seen[$rid] ??= (mxa_room_adult($c, $rid, $excl, $tok) !== false);
        };
        $drop = 0;
        $filter = function (array $list, string $key, string $mode) use ($isAdult, &$drop): array {
            $o = [];
            foreach ($list as $x) {
                $rid = is_array($x) ? (string)($x[$key] ?? '') : (string)$x;
                if ($rid === '' || $isAdult($rid, $mode, is_array($x) ? (string)($x['creator'] ?? '') : '')) { $drop++; continue; }
                $o[] = $x;
            }
            return $o;
        };
        if ($kind === 'rooms') { $j['rooms'] = $filter((array)($j['rooms'] ?? []), 'room_id', 'creator'); if (isset($j['total_rooms'])) $j['total_rooms'] = max(0, (int)$j['total_rooms'] - $drop); }
        elseif ($kind === 'public') { $j['chunk'] = $filter((array)($j['chunk'] ?? []), 'room_id', 'always'); if (isset($j['total_room_count_estimate'])) $j['total_room_count_estimate'] = max(0, (int)$j['total_room_count_estimate'] - $drop); }
        elseif ($kind === 'joined') { $j['joined_rooms'] = $filter((array)($j['joined_rooms'] ?? []), '', 'always'); $j['total'] = count($j['joined_rooms']); }
        elseif ($kind === 'reports') { $j['event_reports'] = $filter((array)($j['event_reports'] ?? []), 'room_id', 'always'); if (isset($j['total'])) $j['total'] = max(0, (int)$j['total'] - $drop); }
        elseif ($kind === 'dest') { $j['rooms'] = $filter((array)($j['rooms'] ?? []), 'room_id', 'none'); if (isset($j['total'])) $j['total'] = max(0, (int)$j['total'] - $drop); }
        elseif ($kind === 'report' && isset($j['room_id']) && (string)$j['room_id'] !== $rid) return mxa_deny(403, '18+-Räume sind im GhostChat-Admin gesperrt.');   // Antwort passt nicht zur Prüfung
        $out = json_encode($j, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        mxa_audit($u, $method, $logPath, $query, $st, [], $drop ? $drop . ' 18+ ausgeblendet' : '');
    } else {
        mxa_audit($u, $method, $logPath, $query, $st, $adultIds);
    }
    return [$st, ['Content-Type: application/json', 'Cache-Control: no-store', 'X-Content-Type-Options: nosniff'], $out];
}

// ---------------------------------------------------------------- Tor auf chat.<domain> (tools/chatadmin-tor.php)

function mxa_page(string $title, string $text, string $link = '', string $linkText = ''): string {
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow,noarchive"><title>' . $h($title) . '</title><style>'
        . 'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0b111a;color:#e6edf5;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}'
        . 'main{max-width:34rem;margin:24px;padding:28px;border-radius:14px;background:#121c2a}h1{font-size:1.3rem;margin:0 0 .6rem}p{margin:0 0 1rem;color:#c9d4e3}'
        . 'a,button{display:inline-block;min-height:44px;line-height:44px;padding:0 18px;border:0;border-radius:10px;background:#38d5e6;color:#04121a;font:600 1rem system-ui,sans-serif;text-decoration:none;cursor:pointer}'
        . 'a:focus-visible,button:focus-visible{outline:3px solid #ffd166;outline-offset:3px}</style></head><body><main><h1>' . $h($title) . '</h1><p>' . $h($text) . '</p>'
        . ($link !== '' ? '<a href="' . $h($link) . '">' . $h($linkText) . '</a>' : '') . '</main></body></html>';
}

/**
 * Eine Anfrage an das Tor → [Status, Köpfe, Inhalt]. $aktion kommt nur aus nginx (fastcgi_param GN_CHATADMIN):
 *   pruefen  auth_request: 204 = durch, 401 = zur Webseite, 403 + X-Gn-Why: panik = Not-Aus (nginx antwortet 503)
 *   start    GET/HEAD → 302 auf chatadmin-gate.php (mit Rücksprung + Bindung), sonst 401
 *   einlass  Ticket einlösen → Cookie + 303 auf den Rücksprung
 *   abmelden GET: Bestätigung (Formular); POST (nur gleiche Herkunft, Schlüssel der Sitzung) → Tor-Sitzung beenden
 *   api      /admin-api/… (nach auth_request erneut geprüft) → mxa_api
 */
function mxa_tor(string $aktion, array $srv, array $cookies, array $get, string $body = '', ?int $now = null): array {
    $base = ['Cache-Control: no-store', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, nofollow, noarchive', 'X-Content-Type-Options: nosniff'];
    $c = mxa_conf();
    if (!$c) return $aktion === 'pruefen' ? [403, $base, ''] : [503, array_merge($base, ['Content-Type: text/plain; charset=utf-8']), mxa_reason_text('aus')];
    $host = strtolower((string)preg_replace('/:\d+$/', '', (string)($srv['HTTP_HOST'] ?? '')));
    if ($host !== $c['host']) return [403, $base, ''];
    $method = strtoupper((string)($srv['REQUEST_METHOD'] ?? 'GET'));
    $html = 'Content-Type: text/html; charset=utf-8';
    switch ($aktion) {
        case 'pruefen':
            [$why] = mxa_session_check((string)($cookies[MXA_COOKIE] ?? ''), $c, $now);
            if ($why === '') return [204, $base, ''];
            return $why === 'panik' ? [403, array_merge($base, ['X-Gn-Why: panik']), ''] : [401, $base, ''];
        case 'start':
            if ($method !== 'GET' && $method !== 'HEAD') return [401, array_merge($base, ['Content-Type: application/json']), '{"errcode":"M_UNKNOWN_TOKEN","error":"GhostChat-Admin: bitte neu öffnen (Anmeldung über die Webseite)."}'];
            $r = mxa_clean_return((string)($srv['REQUEST_URI'] ?? '/admin/'));
            $bind = (string)($cookies[MXA_BIND_COOKIE] ?? '');
            if (!mxa_bind_ok($bind)) $bind = dr_b64u(random_bytes(32));
            $q = 'r=' . rawurlencode($r) . '&b=' . mxa_bind_hash($bind);
            return [302, array_merge($base, ['Set-Cookie: ' . mxa_bind_cookie_header($bind), 'Location: ' . $c['site'] . '/chatadmin-gate.php?' . $q]), ''];
        case 'einlass':
            if ($method !== 'GET') return [405, $base, ''];
            try {
                require_once __DIR__ . '/nexuswarn.php';
                if (function_exists('nw_rate_over') && nw_rate_over('chatadmin-einlass|' . (string)($srv['REMOTE_ADDR'] ?? ''), 30)) return [429, $base, ''];
            } catch (Throwable $e) { return [503, $base, '']; }
            $t = mxa_ticket_redeem((string)($get['t'] ?? ''), $host, $c, (string)($cookies[MXA_BIND_COOKIE] ?? ''), $now);
            if (!$t) return [403, array_merge($base, [$html]), mxa_page('Einlass ungültig', 'Der Einlass-Link ist abgelaufen, wurde schon benutzt oder gehört zu einem anderen Browser.', 'https://' . $c['host'] . '/admin/', 'Neu öffnen')];
            $uid = (int)$t['user_id'];
            $sv = dr_user_sv($uid);
            $why = $sv === null ? 'login' : mxa_revalidate($uid, (string)$t['wsid'], $sv);
            if ($why !== '') {
                try { audit('GhostChat-Admin: Einlass verweigert', mxa_reason_text($why), 'security', user_load($uid) ?: ['id' => $uid, 'username' => '#' . $uid]); } catch (Throwable $e) { /* nie öffnen */ }
                return [403, array_merge($base, [$html]), mxa_page('Kein Zugang', mxa_reason_text($why))];
            }
            $raw = mxa_session_create($uid, (string)$t['wsid'], (int)$sv, $c, $now);
            try { audit('GhostChat-Admin: Einlass', $c['host'], 'security', user_load($uid)); } catch (Throwable $e) { /* Protokoll ist kein Tor */ }
            return [303, array_merge($base, ['Set-Cookie: ' . mxa_cookie_header($raw), 'Set-Cookie: ' . mxa_bind_cookie_header(''), 'Location: ' . $t['ret']]), ''];
        case 'abmelden':
            $raw = (string)($cookies[MXA_COOKIE] ?? '');
            $done = [303, array_merge($base, ['Set-Cookie: ' . mxa_cookie_header(''), 'Location: ' . $c['site'] . '/']), ''];
            if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $raw)) return $done;
            $k = mxa_sign('abmelden|' . hash('sha256', $raw), $c['key']);
            if ($method === 'GET' || $method === 'HEAD') {
                $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $page = str_replace('</main>', '<form method="post" action="/_gn_admin/abmelden?k=' . $h($k) . '"><button type="submit">Abmelden</button></form></main>',
                    mxa_page('GhostChat-Admin verlassen?', 'Die Sitzung im GhostChat-Admin endet. Deine Anmeldung auf der Webseite bleibt.'));
                return [200, array_merge(str_replace('Referrer-Policy: no-referrer', 'Referrer-Policy: same-origin', $base), [$html, "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self' " . $c['site'] . "; frame-ancestors 'none'"]), $page];
            }
            if ($method !== 'POST') return [405, $base, ''];
            $origin = strtolower((string)($srv['HTTP_ORIGIN'] ?? ''));
            $same = $origin !== '' ? hash_equals('https://' . $c['host'], $origin) : strtolower((string)($srv['HTTP_SEC_FETCH_SITE'] ?? '')) === 'same-origin';
            if (!$same || !hash_equals($k, (string)($get['k'] ?? ''))) return [403, array_merge($base, ['Content-Type: text/plain; charset=utf-8']), 'Abmelden nur über die Schaltfläche.'];
            mxa_schema();
            site_db()->prepare('DELETE FROM mxa_sessions WHERE id = ?')->execute([hash('sha256', $raw)]);
            return $done;
        case 'api':
            [$why, $s] = mxa_session_check((string)($cookies[MXA_COOKIE] ?? ''), $c, $now);
            if ($why === 'panik') return mxa_deny(503, 'Not-Aus – GhostChat-Admin geschlossen.', 'M_UNKNOWN');
            if ($why !== '' || !$s) return mxa_deny(401, 'GhostChat-Admin: bitte neu öffnen.', 'M_UNKNOWN_TOKEN');
            try {
                return mxa_api($s, $method, mxa_api_uri((string)($srv['REQUEST_URI'] ?? '')), [
                    'authorization' => (string)($srv['HTTP_AUTHORIZATION'] ?? ''), 'origin' => (string)($srv['HTTP_ORIGIN'] ?? ''),
                    'sec_fetch_site' => (string)($srv['HTTP_SEC_FETCH_SITE'] ?? '')], $body, $c);
            } catch (Throwable $e) {
                error_log('chatadmin: Schnittstelle – ' . $e->getMessage());
                return mxa_deny(503, 'Prüfung gerade nicht möglich.', 'M_UNKNOWN');
            }
    }
    return [404, $base, ''];
}
