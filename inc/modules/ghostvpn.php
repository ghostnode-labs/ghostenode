<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🛡 GhostVPN (#89, Besitzerin 2026-12-18) – Webseiten-Seite. Eigene Umsetzung für GhostNode Labs.
 * Gelesen, nichts übernommen: WireGuard-Whitepaper („Cryptokey Routing“: ein Paket aus dem Tunnel mit Quell-IP X kommt nur vom Peer,
 * dessen AllowedIPs X enthält), wg(8), Apache mod_remoteip (RemoteIPInternalProxy).
 *
 * Der Root-Server (server/module/73-vpn.sh, Block „gn-vpn“) betreibt WireGuard (Schnittstelle gn0) und schreibt die Peer-Liste OHNE
 * Schlüssel nach /var/lib/ghostnode/vpn.json (root:<Web-Gruppe> 0640). Jeder Peer gehört genau einem Webseiten-Konto (konto_id) und hat eine
 * feste Adresse aus VPN_NET4/VPN_NET6. Die Webseite liest nur diese Datei – sie startet, ändert oder kennt nie einen Schlüssel.
 *
 * „Über das VPN“ heißt hier: Quell-Adresse der Anfrage (client_ip() = REMOTE_ADDR; hinter nginx setzt Apache mod_remoteip sie aus dem
 * vertrauenswürdigen Proxy 127.0.0.1 – NIE ein Kopf des Browsers wie X-Forwarded-For/X-Real-IP direkt) liegt im VPN-Bereich UND gehört dem
 * Peer des angemeldeten Kontos UND der Peer ist nicht entzogen. „Irgendeine VPN-IP“ reicht nie.
 *
 * Wozu:
 *  1. Wand (Einstellung vpn_modus: aus | hinweis (Standard) | pflicht): bei „pflicht“ sind RootAdmin/SuperAdmin ohne eigenen VPN-Peer nur
 *     normale Admins (roles_is_superuser → false, roles_rank ohne SuperAdmin). Gilt nur für Web-Anfragen der angemeldeten Person, nie für
 *     root/Cron/Abgleiche, nie für oauth.php (Anmeldungen bei Diensten – GhostServers/Pelican-Admin bleibt unberührt, Besitzerin:
 *     „Pelican admin nicht“). Die Besitzerin ist nie betroffen (Freifahrtschein).
 *  2. Zweiter Faktor im Admin (#115, Besitzerin 2026-12-18: „Generell wo 2FA im Admin ist, soll via VPN übersprungen werden.“): überall, wo die
 *     Zentrale Passwort + 2FA verlangt (sv_stepup/sv_stepup_ok, twofa_fresh_ok/twofa_floor_reason – auch der feste Boden: phpMyAdmin, Backups,
 *     Zugänge/Cloud-Ziele, Dienste, Admin-Geräte, 18+/18++-Vergabe), ersetzt das eigene VPN-Gerät den Code; das Passwort
 *     bleibt. EINE Stelle: vpn_2fa_peer()/vpn_counts_as_2fa(). AUSNAHMEN (VPN_2FA_AUSNAHMEN, bleiben Passwort + echte 2FA): 2FA-Einstellungen
 *     (inkl. 2FA-Hebel der Rollen, 2FA-Beweis der Anmeldung), GhostVPN selbst (Wand senken, Modus herunterstufen, Geräte anderer Konten) und
 *     RootAdmin ernennen/entfernen sowie SuperAdmin vergeben/entziehen (Besitzerin 2026-12-19: „2FA bleibt Pflicht – via Terminal frei“:
 *     ghostnode rootadmin … / ghostnode superadmin … als root ohne 2FA, Konsolenzugang = Besitz).
 *     🔞-Räume nach Not-Aus freigeben: nur die Besitzerin, nur über ihr eigenes Gerät, dann ohne weitere Abfrage. Der Login selbst bleibt
 *     unverändert; die Admin-App (Edge/Admin-API, Dienst-Konten) bleibt ohne Wand.
 *  3. Notfall „🛡 VPN-Wand ausschalten (3FA)“: ohne VPN nur die Besitzerin mit Passwort + TOTP + dritter Faktor (heute: Einmal-Notfallcode von
 *     der Konsole; vorbereitet: Passkey/Sicherheitsschlüssel mit Prüfung am Gerät, vpn_third_factor). Höchstens VPN_RATE_MAX Versuche je Stunde,
 *     danach 1 h gesperrt; jede Nutzung im Audit und per Mail an die Besitzerin; die Wand geht nach vpn_wand_stunden (Standard 24) wieder an.
 */

const VPN_NET4 = '10.77.0.0/24';               // fest (Server .1, „split“ .2–.127, „voll“ .128–.254) – gleich im Root-Script
const VPN_NET6 = 'fd47:6e76:706e::/64';        // fest (ULA), Server ::1, Peer ::<letztes Oktett der IPv4 hexadezimal>
const VPN_MODES = ['aus' => 'Aus', 'hinweis' => 'Hinweis', 'pflicht' => 'Pflicht'];
const VPN_MODE_DEFAULT = 'hinweis';            // niemand sperrt sich aus
const VPN_WAND_STD_DEFAULT = 24;               // Stunden, bis die Wand nach dem Notfall wieder angeht
const VPN_WAND_STD_MAX = 168;
const VPN_RATE_MAX = 3;                        // Fehlversuche je Stunde für den Notfall-Login, danach 1 h Sperre
const VPN_RATE_WINDOW = 3600;
const VPN_PEER_NAME_RX = '/^[a-z0-9][a-z0-9-]{0,31}$/';
if (!defined('VPN_JSON')) define('VPN_JSON', '/var/lib/ghostnode/vpn.json');                 // Tests lenken auf einen Wegwerf-Ordner um
if (!defined('VPN_SPOOL')) define('VPN_SPOOL', '/var/lib/ghostnode/vpn-entzug');             // Anstoß für den Root-Abgleich (Inhalt egal)
// Nachweis „Anfrage kam über das öffentliche nginx“ (Härtung 2026-12-18): 64 Hex-Zeichen, vom Root-Script einmal zufällig erzeugt
// (root:<Web-Benutzer> 0640). nginx setzt in jedem Weg zur Webseite den Kopf X-GN-Front mit diesem Wert und überschreibt dabei einen vom Browser
// gesendeten gleichnamigen Kopf. Nie in Git, Datenbank, Protokoll, argv oder HTML.
if (!defined('VPN_FRONT_FILE')) define('VPN_FRONT_FILE', '/etc/ghostnode/front.key');      // Tests lenken auf einen Wegwerf-Ordner um

class VpnError extends RuntimeException {}

function vpn_now(): int { return (int)($GLOBALS['__vpn_now'] ?? time()); }   // Tests: $GLOBALS['__vpn_now']

// ---------------------------------------------------------------- Adressen

/** Adresse normalisieren (IPv4-gemappte IPv6 → IPv4) oder '' */
function vpn_ip_norm(string $ip): string {
    $ip = trim($ip);
    if ($ip === '' || strlen($ip) > 45) return '';
    $b = @inet_pton($ip);
    if ($b === false) return '';
    if (strlen($b) === 16 && substr($b, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff") $b = substr($b, 12);
    return (string)inet_ntop($b);
}
/** liegt $ip in CIDR $net? */
function vpn_cidr_has(string $net, string $ip): bool {
    [$base, $len] = array_pad(explode('/', $net, 2), 2, '');
    $a = @inet_pton($base); $b = @inet_pton($ip);
    if ($a === false || $b === false || strlen($a) !== strlen($b) || !ctype_digit($len)) return false;
    $len = (int)$len; $bytes = intdiv($len, 8); $bits = $len % 8;
    if ($len > strlen($a) * 8) return false;
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    if ($bits === 0) return true;
    $m = (0xff << (8 - $bits)) & 0xff;
    return (ord($a[$bytes]) & $m) === (ord($b[$bytes]) & $m);
}
function vpn_in_range(string $ip): bool {
    $ip = vpn_ip_norm($ip);
    return $ip !== '' && (vpn_cidr_has(VPN_NET4, $ip) || vpn_cidr_has(VPN_NET6, $ip));
}
/**
 * Geheimnis „über nginx gekommen“ aus VPN_FRONT_FILE oder '' (fehlt, kaputt, falsche Rechte → '' = fail closed: keine Anfrage zählt als VPN).
 * Nur root darf die Datei schreiben, niemand außer root/Web-Gruppe lesen (Tests: VPN_JSON_TRUST_TEST überspringt die Rechte-Prüfung).
 */
function vpn_front_secret(bool $reset = false): string {
    static $memo = null;
    if ($reset || !empty($GLOBALS['__vpn_nomemo'])) $memo = null;
    if ($memo !== null) return $memo;
    $memo = '';
    $f = VPN_FRONT_FILE;
    if (!@is_file($f) || @is_link($f)) return '';
    if (!defined('VPN_JSON_TRUST_TEST')) {
        $st = @stat($f);
        if (!$st || (int)$st['uid'] !== 0 || ((int)$st['mode'] & 0027)) return '';   // root-eigen, Gruppe nur lesen, Rest nichts
    }
    $s = trim((string)@file_get_contents($f, false, null, 0, 256));
    return $memo = preg_match('/^[0-9a-f]{64}$/D', $s) ? $s : '';
}
/** ist der Nachweis am Server eingerichtet? (sonst: „ghostnode update“ ausführen) */
function vpn_front_ready(): bool { return vpn_front_secret() !== ''; }
/** kam DIESE Anfrage nachweislich über das öffentliche nginx? (Kopf X-GN-Front = Geheimnis, Vergleich in konstanter Zeit) */
function vpn_front_ok(): bool {
    $s = vpn_front_secret();
    $h = $_SERVER['HTTP_X_GN_FRONT'] ?? null;
    return $s !== '' && is_string($h) && hash_equals($s, $h);
}
/**
 * Quell-Adresse der Anfrage – NUR REMOTE_ADDR (client_ip()); Köpfe wie X-Forwarded-For/X-Real-IP liefern hier nie eine Adresse.
 * Prüfung 2026-12-18 (nur einschränkend): hinter nginx setzt Apache mod_remoteip REMOTE_ADDR aus X-Forwarded-For und geht dabei über den
 * vertrauenswürdigen Proxy 127.0.0.1 HINWEG weiter nach links. Eine Anfrage vom Server selbst (127.0.0.1 → nginx) mit eigenem
 * „X-Forwarded-For: 10.77.0.x“ käme so als VPN-Adresse an. nginx überschreibt X-Real-IP immer mit seiner echten Gegenstelle – weicht ein
 * vorhandener X-Real-IP von REMOTE_ADDR ab, gilt die Anfrage nicht als VPN (''), sie wird dadurch nie „mehr“ VPN.
 * Härtung 2026-12-18: ein Prozess auf dem Server kann Apache (127.0.0.1:BACKEND_PORT) auch DIREKT ansprechen und X-Forwarded-For + X-Real-IP
 * selbst setzen. Eine Adresse im VPN-Bereich zählt deshalb nur, wenn die Anfrage nachweislich über nginx kam (vpn_front_ok) UND nginx' X-Real-IP
 * vorhanden ist und zu REMOTE_ADDR passt. Fehlt der Nachweis am Server (alter Stand), zählt keine Anfrage als VPN (fail closed).
 */
function vpn_request_ip(): string {
    $ip = vpn_ip_norm(function_exists('client_ip') ? client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $real = $_SERVER['HTTP_X_REAL_IP'] ?? null;   // nur zum Ablehnen
    if ($ip !== '' && $real !== null && vpn_ip_norm((string)$real) !== $ip) return '';
    if ($ip !== '' && vpn_in_range($ip) && ($real === null || !vpn_front_ok())) return '';   // VPN-Adresse ohne Weg über nginx → nie VPN
    return $ip;
}

// ---------------------------------------------------------------- Peer-Liste vom Root-Server

/** vpn.json lesen und prüfen (root-eigen, für niemanden sonst beschreibbar; Tests: VPN_JSON_TRUST_TEST) – Fehler → null (fail closed) */
function vpn_state(bool $reset = false): ?array {
    static $memo = false;
    if ($reset) $memo = false;
    if ($memo !== false) return $memo;
    $memo = null;
    $f = VPN_JSON;
    if (!@is_file($f) || @is_link($f)) return null;
    if (!defined('VPN_JSON_TRUST_TEST')) {
        $st = @stat($f);
        if (!$st || (int)$st['uid'] !== 0 || ((int)$st['mode'] & 0022)) return null;   // nur root darf schreiben
    }
    $raw = @file_get_contents($f, false, null, 0, 262144);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($j) || (int)($j['v'] ?? 0) !== 1) return null;
    $peers = [];
    foreach ((array)($j['peers'] ?? []) as $p) {
        if (!is_array($p)) continue;
        $name = (string)($p['name'] ?? ''); $pub = (string)($p['pub'] ?? '');
        $ip4 = vpn_ip_norm((string)($p['ip4'] ?? '')); $ip6 = vpn_ip_norm((string)($p['ip6'] ?? ''));
        $kid = $p['konto_id'] ?? 0;
        if (!preg_match(VPN_PEER_NAME_RX, $name) || !preg_match('#^[A-Za-z0-9+/]{42}[AEIMQUYcgkosw048]=$#', $pub)) continue;
        if (!is_int($kid) || $kid <= 0) continue;
        if ($ip4 === '' || !vpn_cidr_has(VPN_NET4, $ip4) || ($ip6 !== '' && !vpn_cidr_has(VPN_NET6, $ip6))) continue;
        // nie die Adressen des Servers selbst (.1 / ::1) oder Netz/Broadcast – sonst zählten Anfragen vom Server über gn0 als Gerät
        $last = (int)substr($ip4, strrpos($ip4, '.') + 1);
        if ($last < 2 || $last > 254 || ($ip6 !== '' && in_array($ip6, [vpn_ip_norm('fd47:6e76:706e::'), vpn_ip_norm('fd47:6e76:706e::1')], true))) continue;
        $peers[] = ['name' => $name, 'pub' => $pub, 'konto_id' => $kid, 'konto' => mb_substr((string)($p['konto'] ?? ''), 0, 40),
            'ip4' => $ip4, 'ip6' => $ip6, 'profil' => ($p['profil'] ?? '') === 'voll' ? 'voll' : 'split',
            'created' => is_int($p['created'] ?? null) ? $p['created'] : 0, 'handshake' => is_int($p['handshake'] ?? null) ? $p['handshake'] : 0];
    }
    $memo = ['installed' => !empty($j['installed']), 'time' => is_int($j['time'] ?? null) ? $j['time'] : 0, 'port' => is_int($j['port'] ?? null) ? $j['port'] : 0,
        'endpoint' => mb_substr((string)($j['endpoint'] ?? ''), 0, 120), 'peers' => $peers];
    return $memo;
}
/** entzogene Peers (öffentliche Schlüssel) – Fehler → null (dann zählt kein Peer) */
function vpn_revoked(): ?array {
    try {
        $out = [];
        foreach (site_db()->query('SELECT pub FROM vpn_entzug')->fetchAll(PDO::FETCH_COLUMN) as $p) $out[(string)$p] = true;
        return $out;
    } catch (Throwable $e) { return null; }
}
/** Peer zur Adresse (nicht entzogen) oder null */
function vpn_peer_for_ip(string $ip): ?array {
    $ip = vpn_ip_norm($ip);
    if ($ip === '' || !vpn_in_range($ip)) return null;
    $s = vpn_state(); $rev = vpn_revoked();
    if (!$s || empty($s['installed']) || $rev === null) return null;   // „ghostnode vpn remove“: Geräte-Dateien bleiben, zählen aber nicht mehr
    foreach ($s['peers'] as $p) {
        if ($ip !== $p['ip4'] && ($p['ip6'] === '' || $ip !== $p['ip6'])) continue;
        return isset($rev[$p['pub']]) ? null : $p;
    }
    return null;
}
/** kommt DIESE Anfrage über den eigenen (an das Konto gebundenen, nicht entzogenen) Peer? → Peer oder null */
function vpn_own_peer(?array $u): ?array {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return null;
    static $memo = [];
    $ip = vpn_request_ip();
    $k = (int)$u['id'] . '|' . $ip;
    if (array_key_exists($k, $memo) && empty($GLOBALS['__vpn_nomemo'])) return $memo[$k];
    $p = vpn_peer_for_ip($ip);
    return $memo[$k] = ($p && $p['konto_id'] === (int)$u['id']) ? $p : null;
}
/**
 * Peers eines Kontos (Zuordnung über die Konto-ID aus vpn.json, nie über den Namen; nicht entzogen). Fail closed (Prüfung E6, 2026-12-19):
 * vpn.json fehlt/kaputt/fremder Besitzer, GhostVPN abgebaut (installed = false) oder Entzugsliste nicht lesbar → [] (kein Gerät zählt).
 */
function vpn_peers_of(int $uid): array {
    if ($uid <= 0) return [];
    $s = vpn_state();
    if (!$s || empty($s['installed'])) return [];
    $rev = vpn_revoked();
    if ($rev === null) return [];
    return array_values(array_filter($s['peers'], fn($p) => $p['konto_id'] === $uid && !isset($rev[$p['pub']])));
}

// ---------------------------------------------------------------- GhostVPN als zweiter Faktor im Admin (#115, Besitzerin 2026-12-18)
/**
 * „Generell wo 2FA im Admin ist, soll via VPN übersprungen werden.“ EINE Stelle für die Entscheidung: kommt die Anfrage über das EIGENE, aktive,
 * nicht entzogene GhostVPN-Gerät dieses Kontos (Quell-IP = REMOTE_ADDR im VPN-Bereich UND Peer gehört genau diesem Konto), ersetzt das den
 * 2FA-Code (Besitz) – das Passwort bleibt, wo es verlangt wird (Wissen + Besitz). Nie im CLI-Kontext, nie in „Ansicht als Rolle“, nie für
 * inaktive Konten. Bereiche ($scope) in VPN_2FA_AUSNAHMEN verlangen IMMER echte 2FA (Code, Passkey, Sicherheitsschlüssel).
 * Sonderfall „ch18“ (🔞-Räume nach Not-Aus freigeben): nur die Besitzerin und NUR über ihr eigenes Gerät (admin_chat18_post).
 */
const VPN_2FA_AUSNAHMEN = [
    '2fa' => '2FA-Einstellungen (2FA ab-/einschalten, Passkeys/Wiederherstellung, 2FA-Hebel der Rollen, 2FA-Beweis der Anmeldung)',
    'vpn' => 'GhostVPN selbst (Wand senken/abschalten, Modus herunterstufen, Geräte anderer Konten verwalten)',
    'rootadmin' => 'RootAdmin ernennen oder entfernen (Besitzerin 2026-12-19: in der Zentrale immer echte 2FA; ohne 2FA nur im Terminal: ghostnode rootadmin)',
    'superadmin' => 'SuperAdmin vergeben oder entziehen (Besitzerin 2026-12-19: in der Zentrale immer echte 2FA; ohne 2FA nur im Terminal)',
];
/** Bereich aus dem Aufruf: true (alte Aufrufe „echte 2FA“) → '2fa' (fail closed), false/'' → allgemein */
function vpn_2fa_scope(string|bool $scope): string { return $scope === true ? '2fa' : ($scope === false ? '' : $scope); }
function vpn_2fa_excepted(string|bool $scope): bool { return isset(VPN_2FA_AUSNAHMEN[vpn_2fa_scope($scope)]); }
/** ersetzt das eigene GhostVPN-Gerät DIESER Anfrage den 2FA-Code? → Peer oder null */
function vpn_2fa_peer(?array $u, string|bool $scope = ''): ?array {
    if (vpn_2fa_excepted($scope)) return null;
    if (!$u || empty($u['id']) || !empty($u['preview']) || (isset($u['active']) && !(int)$u['active'])) return null;
    if (!vpn_web_context()) return null;   // root/Cron/Konsole: nie
    try { return vpn_own_peer($u); } catch (Throwable $e) { return null; }
}
function vpn_counts_as_2fa(?array $u, string|bool $scope = ''): bool { return vpn_2fa_peer($u, $scope) !== null; }
/** gilt eine Bestätigung über GhostVPN (Sitzung, Art „vpn“) noch – derselbe Peer, gleiche Bedingungen, kein Ausnahme-Bereich? */
function vpn_2fa_session_ok(array $u, array $s, string|bool $scope = ''): bool {
    $p = vpn_2fa_peer($u, $scope);
    return $p !== null && hash_equals((string)($s['peer'] ?? ''), (string)$p['pub']);
}
/** jede Übersprung-Entscheidung ins Audit-Log */
function vpn_2fa_audit(array $u, array $peer, string $what): void {
    try { audit('2FA via GhostVPN-Gerät ' . $peer['name'] . ' ersetzt', mb_substr($what, 0, 200), 'security', $u); } catch (Throwable $e) { /* nie stoppen */ }
}

// ---------------------------------------------------------------- Wand (aus / Hinweis / Pflicht)

function vpn_mode(): string { $m = function_exists('setting') ? setting('vpn_modus', VPN_MODE_DEFAULT) : VPN_MODE_DEFAULT; return isset(VPN_MODES[$m]) ? $m : VPN_MODE_DEFAULT; }
function vpn_wand_hours(): int { $h = (int)(function_exists('setting') ? setting('vpn_wand_stunden', (string)VPN_WAND_STD_DEFAULT) : VPN_WAND_STD_DEFAULT); return $h >= 1 && $h <= VPN_WAND_STD_MAX ? $h : VPN_WAND_STD_DEFAULT; }
/** Wand vorübergehend aus bis (0 = nicht) – abgelaufen → wird hier wieder eingeschaltet und protokolliert */
function vpn_wand_until(): int {
    $b = (int)(function_exists('setting') ? setting('vpn_wand_bis', '0') : 0);
    if ($b <= 0) return 0;
    if ($b > vpn_now()) return $b;
    try {
        set_setting('vpn_wand_bis', '0');   // zuerst zurücksetzen (audit() lädt ggf. das Konto → kein zweiter Durchlauf)
        audit('GhostVPN: Wand automatisch wieder an', 'Notfall-Zeit abgelaufen', 'security', ['id' => null, 'username' => 'System']);
    } catch (Throwable $e) { /* nie die Seite stoppen */ }
    return 0;
}
/** gilt jetzt: aus | hinweis | pflicht (Pflicht mit laufendem Notfall → Hinweis) */
function vpn_mode_effective(): string {
    $m = vpn_mode();
    if ($m === 'pflicht' && vpn_wand_until() > 0) return 'hinweis';
    return $m;
}
/** Web-Anfrage? (CLI = root/Cron/Tests ohne Haken: nie die Wand) */
function vpn_web_context(): bool { return PHP_SAPI !== 'cli' || !empty($GLOBALS['__vpn_web']); }
function vpn_session_uid(): int { return (int)($_SESSION['auth']['uid'] ?? 0); }
function vpn_owner_id(): int {
    static $o = null;
    if ($o === null || !empty($GLOBALS['__vpn_nomemo'])) { try { $o = function_exists('auth_owner_id') ? auth_owner_id() : 0; } catch (Throwable $e) { $o = 0; } }
    return $o;
}
/** Skripte, für die die Wand nie gilt: Anmeldungen bei Diensten (OIDC) – GhostServers/Pelican-Admin und andere Dienste bleiben unberührt */
const VPN_WALL_FREE_SCRIPTS = ['oauth.php'];
/**
 * Früher: die Wand stufte RootAdmin/SuperAdmin ohne eigenes Gerät herunter. Seit 2026-12-19 (Besitzerin: „RootAdmin = keine Limits … nur
 * Login-Schutz“; Wand Standard aus) stuft sie niemanden mehr herunter – sie SPERRT stattdessen die Zentrale (vpn_wall_blocks). Immer false.
 */
function vpn_wall_demotes(?array $u): bool { return false; }

/**
 * 🛡 Server-Notfallsperre („Lockdown“, Root-Script-Modul server/module/75-lockdown.sh): das Modul schreibt seinen Zustand nach VPN_LOCKDOWN_FILE
 * (/var/lib/ghostnode/lockdown.json, root:Web-Gruppe 0640, {"v":1,"aktiv":true|false,…}). An, wenn dort "aktiv": true steht – oder die
 * Einstellung gn_lockdown = 1 ist. Dann gilt die GhostVPN-Pflicht für alle ab Admin (nie die Besitzerin).
 * Fail closed (Review 2026-12-19): fehlt die Datei → aus (Modul nicht eingerichtet bzw. nie aktiviert); ist sie da, aber unlesbar, ein Symlink,
 * kein gültiges JSON, falsche Version oder "aktiv" kein true/false → AN (lieber Admins hinter GhostVPN als eine Sperre still übergehen).
 */
if (!defined('VPN_LOCKDOWN_FILE')) define('VPN_LOCKDOWN_FILE', '/var/lib/ghostnode/lockdown.json');   // Tests lenken um
function vpn_lockdown_on(): bool {
    if (function_exists('setting') && setting('gn_lockdown', '0') === '1') return true;
    $f = VPN_LOCKDOWN_FILE;
    clearstatcache(true, $f);
    if (!@file_exists($f) && !@is_link($f)) return false;
    if (@is_link($f) || !@is_file($f)) return true;
    $raw = @file_get_contents($f, false, null, 0, 4096);
    if (!is_string($raw)) return true;
    $j = json_decode($raw, true);
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || !is_bool($j['aktiv'] ?? null)) return true;
    return $j['aktiv'];
}
/** Recht-Häkchen im Rollen-Editor: „🛡 GhostVPN-Pflicht für die Zentrale“ – eine PFLICHT, kein Recht (zählt nur, wenn es an der Rolle selbst steht) */
const VPN_PERM_PFLICHT = 'zentrale.vpn_pflicht';
/** Steht die Pflicht an einer der Rollen des Kontos? (direkt in role_permissions – nie über „alle Rechte“ von RootAdmin/Systemrolle) */
function vpn_role_pflicht(int $uid): bool {
    try {
        $st = site_db()->prepare("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN role_permissions rp ON rp.role_id = ur.role_id
                                  WHERE ur.user_id = ? AND rp.permission = ? AND r.kind NOT IN ('trenner', 'farbe', 'gast') LIMIT 1");
        $st->execute([$uid, VPN_PERM_PFLICHT]); $v = $st->fetchColumn(); $st->closeCursor();
        return $v !== false;
    } catch (Throwable $e) { return true; }   // fail closed
}
/** Warum gilt die GhostVPN-Pflicht für dieses Konto? '' = gar nicht, sonst 'lockdown' | 'modus' | 'rolle' */
function vpn_wall_kind(array $u): string {
    if (vpn_lockdown_on()) return 'lockdown';   // Lockdown geht dem Notfall „Wand aus“ vor (Review 2026-12-19)
    if (vpn_wand_until() > 0) return '';   // Notfall „Wand aus“ (3FA) läuft
    if (vpn_mode() === 'pflicht') return 'modus';
    return vpn_role_pflicht((int)$u['id']) ? 'rolle' : '';
}
/**
 * 🛡 GhostVPN-Pflicht (Besitzerin 2026-12-19): Standard AUS – auch für RootAdmin. An für ALLE ab Admin (Rechte der Zentrale: admin.access,
 * RootAdmin, SuperAdmin), wenn (a) die Server-Notfallsperre/Lockdown aktiv ist oder der Modus „Pflicht“ eingeschaltet ist, oder (b) für Mitglieder
 * einer Rolle mit dem Häkchen VPN_PERM_PFLICHT. Dann: Zentrale (und jede Prüfung über twofa_admin_ok) nur über das eigene GhostVPN-Gerät.
 * Nicht-Admins nie, die Besitzerin nie (kein Aussperren), nur Web-Anfragen der angemeldeten Person selbst, nie oauth.php. Fehler → sperren.
 */
function vpn_wall_blocks(?array $u): bool {
    if (!$u || empty($u['id'])) return false;
    if (!vpn_web_context()) return false;
    if (vpn_session_uid() <= 0 || vpn_session_uid() !== (int)$u['id']) return false;
    if (in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), VPN_WALL_FREE_SCRIPTS, true)) return false;
    try {
        if ((int)$u['id'] === vpn_owner_id()) return false;   // 👑 Besitzerin: nie ausgesperrt
        if (!function_exists('twofa_admin_rights') || !twofa_admin_rights($u)) return false;   // Nicht-Admins betrifft die Wand nie
        if (vpn_wall_kind($u) === '') return false;
        return vpn_own_peer($u) === null;
    } catch (Throwable $e) { return true; }
}
/** Text zur Sperre ('' = keine) */
function vpn_wall_why(?array $u): string {
    if (!$u || !vpn_wall_blocks($u)) return '';
    return ['lockdown' => 'Grund: Server-Notfallsperre (Lockdown) ist aktiv – gilt für alle ab Admin.', 'modus' => 'Grund: GhostVPN-Modus „Pflicht“ – gilt für alle ab Admin.',
        'rolle' => 'Grund: eine deiner Rollen verlangt GhostVPN für die Zentrale.'][vpn_wall_kind($u)] ?? '';
}
/** RootAdmin oder SuperAdmin ohne die Wand? (für Hinweise) */
function vpn_is_elevated(array $u): bool {
    try {
        if (function_exists('roles_is_superuser') && roles_is_superuser($u, true)) return true;
        foreach (roles_user_rows((int)$u['id']) as $r) if (role_is_super($r)) return true;
    } catch (Throwable $e) { /* nein */ }
    return false;
}
/** Hinweis für die Zentrale ('' = keiner) */
function vpn_banner(?array $u): string {
    if (vpn_front_missing_for($u)) {
        $t = '🛡 GhostVPN wird gerade nicht erkannt: am Server fehlt der Nachweis „Anfrage kam über nginx“. Als root ausführen: ghostnode update – bis dahin gilt die normale Anmeldung mit Passwort + 2FA.';
        // Wand „Pflicht“: ohne Nachweis sind RootAdmin/SuperAdmin herabgestuft (Besitzerin nie) – Konsolen-Ausweg nennen
        if ((int)$u['id'] !== vpn_owner_id() && vpn_mode_effective() === 'pflicht') $t .= ' Wegen „Pflicht“ sind RootAdmin- und SuperAdmin-Funktionen bis dahin gesperrt (Ausweg an der Konsole: ghostnode vpn wand aus).';
        return $t;
    }
    if (!$u || empty($u['id']) || !empty($u['preview']) || (int)$u['id'] === vpn_owner_id() || !vpn_is_elevated($u)) return '';
    $m = vpn_mode_effective();
    if ($m === 'aus' || vpn_own_peer($u)) return '';
    if ($m === 'pflicht') return '🛡 Nur über GhostVPN: die Zentrale ist ohne dein GhostVPN-Gerät gesperrt. Verbinde es und lade die Seite neu.';
    return '🛡 Hinweis: Du bist nicht über dein GhostVPN-Gerät verbunden. Bei Lockdown, Modus „Pflicht“ oder einer Rolle mit GhostVPN-Pflicht geht die Zentrale nur noch über GhostVPN.';
}
/** GhostVPN eingerichtet, aber der Nachweis „über nginx“ fehlt (alter Stand) – Hinweis nur für Besitzerin, RootAdmin, SuperAdmin */
function vpn_front_missing_for(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
    if ((int)$u['id'] !== vpn_owner_id() && !vpn_is_elevated($u)) return false;
    $s = vpn_state();
    return $s && !empty($s['installed']) && !vpn_front_ready();
}
/** Meldung für abgelehnte RootAdmin-Aufträge ('' = nicht wegen der Wand) */
function vpn_wall_reason(?array $u): string {
    return $u && vpn_wall_blocks($u) ? 'Das geht nur über GhostVPN – für dich gilt gerade die GhostVPN-Pflicht der Zentrale. ' . vpn_wall_why($u) : '';
}

// ---------------------------------------------------------------- Protokoll + Mail an die Besitzerin

function vpn_log(string $action, ?array $actor, string $detail, string $result = 'ok'): void {
    try {
        require_once __DIR__ . '/../core/logs.php';
        log_record('rechte', $action, ['actor_id' => isset($actor['id']) ? (int)$actor['id'] : null, 'actor' => (string)($actor['username'] ?? 'root (Konsole)'),
            'target' => 'GhostVPN', 'detail' => mb_substr($detail, 0, 300), 'level' => 'warn', 'result' => $result]);
    } catch (Throwable $e) { try { audit($action, $detail, 'security', $actor); } catch (Throwable $e2) { /* nie stoppen */ } }
}
/** Hinweis-Mail an die Besitzerin (nie Codes, nie Schlüssel). Test-Haken: $GLOBALS['__vpn_mail'] = fn($to, $subject, $text) */
function vpn_mail_owner(string $subject, string $text): bool {
    try {
        $o = auth_account();
        $to = trim((string)($o['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
        $text .= "\n\nZeit: " . date('d.m.Y H:i', vpn_now()) . "\nWarst du das nicht? Dann sofort in der Zentrale prüfen (🖥 Server → 🛡 GhostVPN) bzw. auf dem Server: ghostnode vpn wand an\n\nGhostNode · GhostVPN";
        if (isset($GLOBALS['__vpn_mail']) && is_callable($GLOBALS['__vpn_mail'])) return (bool)($GLOBALS['__vpn_mail'])($to, $subject, $text);
        require_once __DIR__ . '/pwlink.php';
        return pwl_mail_default($to, $subject, $text);
    } catch (Throwable $e) { error_log('ghostvpn: Mail an die Besitzerin fehlgeschlagen – ' . $e->getMessage()); return false; }
}

// ---------------------------------------------------------------- Besitzerin: Modus, Entzug (Passwort + echte 2FA)

function vpn_is_owner(?array $u): bool { return $u && !empty($u['id']) && empty($u['preview']) && (!isset($u['active']) || (int)$u['active']) && ((int)$u['id'] === vpn_owner_id() || (function_exists('roles_root_session') && roles_root_session($u))); }   // 👑 Hauptregel 2026-12-19: RootAdmin in eigener 2FA-Sitzung zählt wie die Besitzerin
/**
 * Bestätigung für GhostVPN-Aktionen. $excepted = true (Ausnahme „vpn“: Wand senken, Modus herunterstufen, Notfall-Dauer verlängern, Geräte
 * anderer Konten): nur Passwort + ECHTE 2FA. Sonst (Schutz steigt, eigenes Gerät entziehen) zählt auch die Bestätigung über das eigene Gerät.
 */
function vpn_require_mfa(array $me, string $what, bool $excepted = true): void {
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/../admin/server_tab.php';
    if (!sv_stepup_ok($me)) throw new VpnError(twofa_admin_reason($me) . ' (nötig für ' . $what . ')');   // 🔐 2026-12-19: 2FA-Anmeldung statt erneuter Abfrage
}
/** Modus setzen (nur Besitzerin, echte 2FA; „pflicht“ nur über das eigene VPN-Gerät – beweist, dass es geht; senken nur über das eigene VPN, sonst Notfall 3FA) */
function vpn_set_mode(?array $me, string $mode, ?int $hours = null): string {
    if (!vpn_is_owner($me)) { vpn_log('GhostVPN: Modus ändern abgelehnt', $me, 'nicht die Besitzerin', 'abgelehnt'); throw new VpnError('Den GhostVPN-Schalter bedient nur die Besitzerin.'); }
    if (!isset(VPN_MODES[$mode])) throw new VpnError('Ungültiger Modus.');
    $old = vpn_mode();
    $rank = ['aus' => 0, 'hinweis' => 1, 'pflicht' => 2];
    // 🛡 #115: nur wenn der Schutz STEIGT (höherer Modus, Notfall-Dauer nicht länger) zählt das eigene Gerät – Senken bleibt echte 2FA
    $raises = $rank[$mode] > $rank[$old] && ($hours === null || $hours <= vpn_wand_hours());
    vpn_require_mfa($me, 'den GhostVPN-Schalter', !$raises);
    if ($mode === 'pflicht' && !vpn_own_peer($me)) throw new VpnError('„Pflicht“ schaltest du nur über dein eigenes GhostVPN-Gerät ein – so ist sicher, dass das VPN funktioniert.');
    if ($rank[$mode] < $rank[$old] && $old === 'pflicht' && !vpn_own_peer($me))
        throw new VpnError('Die Wand senkst du nur über dein GhostVPN-Gerät – ohne VPN: „🛡 VPN-Wand ausschalten (3FA)“.');
    if ($hours !== null) {
        if ($hours < 1 || $hours > VPN_WAND_STD_MAX) throw new VpnError('Notfall-Dauer: 1 bis ' . VPN_WAND_STD_MAX . ' Stunden.');
        set_setting('vpn_wand_stunden', (string)$hours);
    }
    set_setting('vpn_modus', $mode);
    if ($mode !== 'pflicht') set_setting('vpn_wand_bis', '0');
    vpn_log('GhostVPN: Modus ' . VPN_MODES[$mode], $me, VPN_MODES[$old] . ' → ' . VPN_MODES[$mode] . ($hours !== null ? ' · Notfall-Dauer ' . $hours . ' h' : ''));
    if ($rank[$mode] < $rank[$old]) vpn_mail_owner('GhostVPN: Wand gesenkt (' . VPN_MODES[$mode] . ')', 'Der GhostVPN-Schalter steht jetzt auf „' . VPN_MODES[$mode] . '“ (vorher „' . VPN_MODES[$old] . '“).');
    return 'GhostVPN: Modus „' . VPN_MODES[$mode] . '“.';
}
/** Gerät (Peer) entziehen: Besitzerin jedes, alle anderen nur eigene – immer echte 2FA. Wirkt auf der Webseite sofort, auf dem Server über den Abgleich. */
function vpn_revoke(?array $me, string $name): string {
    if (!$me || empty($me['id']) || !empty($me['preview'])) throw new VpnError('Nicht möglich.');
    $s = vpn_state();
    $p = null;
    foreach ((array)($s['peers'] ?? []) as $x) if ($x['name'] === $name) { $p = $x; break; }
    if (!$p) throw new VpnError('Dieses Gerät gibt es nicht (mehr).');
    $owner = vpn_is_owner($me);
    if (!$owner && $p['konto_id'] !== (int)$me['id']) { vpn_log('GhostVPN: Entzug abgelehnt', $me, $name . ' (fremdes Gerät)', 'abgelehnt'); throw new VpnError('Fremde Geräte entzieht nur die Besitzerin.'); }
    vpn_require_mfa($me, 'das Entziehen eines GhostVPN-Geräts', $p['konto_id'] !== (int)$me['id']);   // 🛡 #115: eigenes Gerät auch über GhostVPN, fremde nur echte 2FA
    $db = site_db();
    $st = $db->prepare('SELECT COUNT(*) FROM vpn_entzug WHERE pub = ?'); $st->execute([$p['pub']]);
    if ((int)$st->fetchColumn() === 0)
        $db->prepare('INSERT INTO vpn_entzug (pub, name, konto_id, by_uid, ts) VALUES (?, ?, ?, ?, ?)')->execute([$p['pub'], $name, $p['konto_id'], (int)$me['id'], vpn_now()]);
    vpn_spool_poke($name);
    vpn_log('GhostVPN: Gerät entzogen', $me, $name . ' · Konto #' . $p['konto_id'] . ' · ' . $p['ip4']);
    vpn_mail_owner('GhostVPN: Gerät entzogen', 'Das GhostVPN-Gerät „' . $name . '“ (Konto #' . $p['konto_id'] . ') wurde entzogen.');
    return 'Gerät „' . $name . '“ entzogen – zählt ab sofort nicht mehr; der Server trennt es innerhalb weniger Sekunden.';
}
/** Anstoß für den Root-Abgleich (systemd-Pfad-Einheit) – Inhalt egal, root liest die Liste aus der Datenbank (tools/vpn.php entzogen) */
function vpn_spool_poke(string $name): bool {
    if (!preg_match(VPN_PEER_NAME_RX, $name) || !@is_dir(VPN_SPOOL) || !@is_writable(VPN_SPOOL)) return false;
    $old = umask(0117);
    $ok = @file_put_contents(VPN_SPOOL . '/' . $name . '.entzug', (string)vpn_now()) !== false;
    umask($old);
    return $ok;
}
/** wieder einschalten (Schutz steigt): Besitzerin, ohne Step-up */
function vpn_wand_on(?array $me, string $via = 'Zentrale'): string {
    if ($via === 'Zentrale' && !vpn_is_owner($me)) throw new VpnError('Nur die Besitzerin.');
    set_setting('vpn_wand_bis', '0');
    vpn_log('GhostVPN: Wand wieder an', $me, 'über ' . $via);
    return 'Die VPN-Wand ist wieder an.';
}

// ---------------------------------------------------------------- Notfall: Wand ohne VPN ausschalten (3FA, nur Besitzerin)

/** neuen Einmal-Notfallcode erzeugen (nur Konsole) → Klartext (einmal anzeigen); ältere unbenutzte werden ungültig */
function vpn_notfallcode_new(string $via = 'Konsole (root)'): string {
    $alpha = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $c = '';
    for ($i = 0; $i < 20; $i++) $c .= $alpha[random_int(0, strlen($alpha) - 1)];
    $db = site_db();
    $db->prepare('UPDATE vpn_notfall SET used_at = ? WHERE used_at = 0')->execute([-vpn_now()]);   // ersetzt (negativ = ungültig gemacht)
    $db->prepare('INSERT INTO vpn_notfall (hash, created, used_at, by_text) VALUES (?, ?, 0, ?)')->execute([hash('sha256', $c), vpn_now(), mb_substr($via, 0, 60)]);
    vpn_log('GhostVPN: Notfallcode erzeugt', null, 'über ' . $via . ' (frühere unbenutzte Codes ungültig)');
    vpn_mail_owner('GhostVPN: neuer Notfallcode', 'Auf der Konsole wurde ein neuer Einmal-Notfallcode für „VPN-Wand ausschalten (3FA)“ erzeugt. Frühere, unbenutzte Codes gelten nicht mehr.');
    return implode('-', str_split($c, 5));
}
function vpn_notfallcode_active(): bool {
    try { return (int)site_db()->query('SELECT COUNT(*) FROM vpn_notfall WHERE used_at = 0')->fetchColumn() > 0; } catch (Throwable $e) { return false; }
}
/** Notfallcode prüfen und verbrauchen (genau einmal, auch bei gleichzeitigen Versuchen) */
function vpn_notfallcode_take(string $code): bool {
    $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    if (strlen($c) !== 20) return false;
    $q = site_db()->prepare('UPDATE vpn_notfall SET used_at = ? WHERE hash = ? AND used_at = 0');
    $q->execute([vpn_now(), hash('sha256', $c)]);
    return $q->rowCount() === 1;
}
/**
 * Dritter Faktor des Notfall-Logins → Art ('notfallcode') oder ''. EINE Stelle für den dritten Faktor: hier wird später „Passkey/Sicherheits-
 * schlüssel mit Prüfung am Gerät“ (WebAuthn userVerification = required, UV-Flag geprüft – z. B. YubiKey Bio, Passkey mit Fingerabdruck)
 * eingehängt (Besitzerin 2026-12-18: noch kein Hardware-Schlüssel – heute nur der Einmal-Notfallcode von der Konsole).
 */
function vpn_third_factor(array $full, array $in, bool $consume = true): string {
    $code = (string)($in['notfallcode'] ?? '');
    if ($code !== '' && $consume && vpn_notfallcode_take($code)) return 'notfallcode';
    // vorbereitet: if (!empty($in['wa_uv']) && webauthn_uv_proof_take((int)$full['id'])) return 'passkey_uv';
    return '';
}
function vpn_rate_state(?int $now = null): array {
    $now = $now ?? vpn_now();
    $st = site_db()->prepare('SELECT ts FROM vpn_versuche WHERE ok = 0 AND ts > ? ORDER BY ts DESC'); $st->execute([$now - VPN_RATE_WINDOW]);
    $f = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $locked = count($f) >= VPN_RATE_MAX ? $f[VPN_RATE_MAX - 1] + VPN_RATE_WINDOW : 0;   // 1 h nach dem Versuch, der die Grenze erreicht hat
    return ['fails' => count($f), 'locked_until' => $locked > $now ? $locked : 0];
}
function vpn_rate_note(array $me, bool $ok, string $why): void {
    site_db()->prepare('INSERT INTO vpn_versuche (user_id, ip, ts, ok, why) VALUES (?, ?, ?, ?, ?)')
        ->execute([(int)($me['id'] ?? 0), mb_substr(function_exists('client_ip') ? client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), vpn_now(), $ok ? 1 : 0, mb_substr($why, 0, 80)]);
}
/**
 * „🛡 VPN-Wand ausschalten (3FA)“: Passwort + TOTP-Code + dritter Faktor, nur die Besitzerin, nur bei „Pflicht“. Erfolg → Wand für
 * vpn_wand_stunden aus (Modus bleibt „Pflicht“ und greift danach von selbst wieder). → Meldung; wirft VpnError (Grund ohne Hinweis, welcher Faktor).
 */
function vpn_notfall_off(?array $me, array $in): string {
    if (!vpn_is_owner($me)) { vpn_log('GhostVPN: Notfall-Login abgelehnt', $me, 'nicht die Besitzerin', 'abgelehnt'); throw new VpnError('Den Notfall-Login hat nur die Besitzerin.'); }
    if (vpn_mode() !== 'pflicht') throw new VpnError('Die VPN-Wand ist nicht auf „Pflicht“ – es gibt nichts auszuschalten.');
    $r = vpn_rate_state();
    if ($r['locked_until'] > 0) throw new VpnError('Zu viele Fehlversuche – der Notfall-Login ist bis ' . date('H:i', $r['locked_until']) . ' Uhr gesperrt.');
    $full = user_load((int)$me['id']);
    if (!$full || (string)($full['totp_secret'] ?? '') === '') throw new VpnError('Der Notfall-Login braucht einen eingerichteten Code aus der Authenticator-App (TOTP).');
    $why = '';
    if ((string)$full['password_hash'] === '' || !password_verify((string)($in['password'] ?? ''), (string)$full['password_hash'])) $why = 'Passwort falsch';
    elseif (!preg_match('/^\d{3}\s?\d{3}$/', trim((string)($in['code'] ?? ''))) || totp_check_login($full, (string)$in['code']) !== 'totp') $why = 'TOTP-Code falsch';
    elseif (vpn_third_factor($full, $in) === '') $why = 'dritter Faktor falsch';
    if ($why !== '') {
        vpn_rate_note($full, false, $why);
        $r = vpn_rate_state();
        vpn_log('GhostVPN: Notfall-Login fehlgeschlagen', $full, $why . ' (' . $r['fails'] . '/' . VPN_RATE_MAX . ' in 1 h)', 'abgelehnt');
        if ($r['locked_until'] > 0) {
            vpn_mail_owner('GhostVPN: Notfall-Login gesperrt', 'Nach ' . VPN_RATE_MAX . ' Fehlversuchen ist „VPN-Wand ausschalten (3FA)“ bis ' . date('H:i', $r['locked_until']) . ' Uhr gesperrt.');
            throw new VpnError('Bestätigung fehlgeschlagen – zu viele Fehlversuche, gesperrt bis ' . date('H:i', $r['locked_until']) . ' Uhr.');
        }
        throw new VpnError('Bestätigung fehlgeschlagen (Passwort, TOTP-Code oder Notfallcode). Noch ' . (VPN_RATE_MAX - $r['fails']) . ' Versuch(e) in dieser Stunde.');
    }
    $until = vpn_now() + vpn_wand_hours() * 3600;
    set_setting('vpn_wand_bis', (string)$until);
    vpn_rate_note($full, true, 'ok');
    vpn_log('GhostVPN: Wand per Notfall-Login (3FA) aus', $full, 'Passwort + TOTP + Notfallcode · bis ' . date('d.m.Y H:i', $until));
    vpn_mail_owner('GhostVPN: Wand per Notfall-Login ausgeschaltet', 'Die VPN-Wand wurde mit Passwort + TOTP + Notfallcode (ohne VPN) bis ' . date('d.m.Y H:i', $until) . ' ausgeschaltet. Danach geht sie von selbst wieder an.');
    return '🛡 VPN-Wand aus bis ' . date('d.m.Y H:i', $until) . ' – danach geht sie von selbst wieder an. Der Notfallcode ist verbraucht (neuer: ghostnode vpn notfallcode).';
}
/** Konsole: Wand aus für N Stunden (root = Vertrauen, ohne Rückfrage) */
function vpn_console_wand_off(int $hours): int {
    if ($hours < 1 || $hours > VPN_WAND_STD_MAX) throw new VpnError('Stunden: 1 bis ' . VPN_WAND_STD_MAX . '.');
    $until = vpn_now() + $hours * 3600;
    set_setting('vpn_wand_bis', (string)$until);
    vpn_log('GhostVPN: Wand über die Konsole aus', null, 'root · ' . $hours . ' h · bis ' . date('d.m.Y H:i', $until));
    vpn_mail_owner('GhostVPN: Wand über die Konsole ausgeschaltet', 'Auf der Konsole (root) wurde die VPN-Wand bis ' . date('d.m.Y H:i', $until) . ' ausgeschaltet.');
    return $until;
}
/** Konsole: Modus setzen (root) */
function vpn_console_mode(string $mode): void {
    if (!isset(VPN_MODES[$mode])) throw new VpnError('Modus: aus, hinweis oder pflicht.');
    $old = vpn_mode();
    set_setting('vpn_modus', $mode);
    if ($mode !== 'pflicht') set_setting('vpn_wand_bis', '0');
    vpn_log('GhostVPN: Modus über die Konsole', null, 'root · ' . VPN_MODES[$old] . ' → ' . VPN_MODES[$mode]);
    vpn_mail_owner('GhostVPN: Modus über die Konsole geändert', 'Auf der Konsole (root) wurde der GhostVPN-Schalter von „' . VPN_MODES[$old] . '“ auf „' . VPN_MODES[$mode] . '“ gestellt.');
}
/** Konto für einen neuen Peer (Konsole): aktiv, mit 2FA, Besitzerin / RootAdmin / SuperAdmin → [id, name, art] */
function vpn_konto_for_peer(string $name): array {
    $st = site_db()->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(?)'); $st->execute([ltrim(trim($name), '@')]);
    $id = (int)$st->fetchColumn(); $st->closeCursor();
    $u = $id ? user_load($id) : null;
    if (!$u) throw new VpnError('Kein Konto „' . $name . '“.');
    if (empty($u['active']) || (function_exists('user_expired') && user_expired($u))) throw new VpnError('Das Konto ist nicht aktiv.');
    if (!user_has_2fa($u)) throw new VpnError('Das Konto hat keine Zwei-Faktor-Anmeldung – GhostVPN gibt es nur für Konten mit 2FA (fester Boden).');
    $art = '';
    if ($id === vpn_owner_id()) $art = 'besitzerin';
    elseif (roles_is_superuser($u, true)) $art = 'rootadmin';
    else foreach (roles_user_rows($id) as $r) if (role_is_super($r)) { $art = 'superadmin'; break; }
    if ($art === '') throw new VpnError('GhostVPN-Geräte gibt es nur für die Besitzerin, RootAdmins und SuperAdmins.');
    return [$id, (string)$u['username'], $art];
}
/** öffentliche Schlüssel entzogener Peers (für den Root-Abgleich) – Liste nicht lesbar → VpnError (der Abgleich bricht dann ab statt „nichts entzogen“) */
function vpn_revoked_pubs(): array {
    $rev = vpn_revoked();
    if ($rev === null) throw new VpnError('Liste entzogener GhostVPN-Geräte nicht lesbar (Datenbank).');
    return array_keys($rev);
}
