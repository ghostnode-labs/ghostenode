<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostNode Admin-App (Handy + Uhr) – Geräteschlüssel und die Prüfungen der Schnittstelle adminapi.php (Besitzerin, 2026-12-04;
 * Plan im Admin-Repo: docs/plan-admin-app.md, Vertrag für die Apps: docs/adminapi.md). Eigene Umsetzung.
 *
 * Ablauf:
 *  1. Nur RootAdmins (/etc/ghostnode/superusers, sv_is_superuser) stellen in der Zentrale → „📱 Admin-Geräte“ ein Gerät aus (2FA wird dabei
 *     erneut abgefragt) – auch für andere Admins; root kann es auf dem Server mit „ghostnode admin-geraet neu“ (tools/admin-devices.php).
 *     Für das Konto der Besitzerin stellt nur sie selbst (oder root) aus. Ergebnis: Einmal-Code (12 Zeichen, 10 Minuten, einmal verwendbar;
 *     gespeichert nur als SHA-256) + QR-Code.
 *  2. Die App erzeugt ihr Schlüsselpaar im Android Keystore (ECDSA P-256) und meldet mit dem Code nur den öffentlichen Teil an (a=pair).
 *  3. Jeder weitere Aufruf ist signiert: Gerät, Zeitstempel (±120 s), Zufallswert (einmal verwendbar), SHA-256 des Inhalts.
 *
 * Rechte: ein Gerät bekommt nie mehr als die Person (Webseiten-Recht wird bei JEDEM Aufruf frisch geprüft) und nie mehr als seine
 * Freigaben (scopes). Fällt die Person weg (gelöscht, deaktiviert, abgelaufen, gebannt, Recht admin.access entzogen), werden alle ihre
 * Geräte widerrufen – beim Bann sofort (bans.php), nach Rollen-/Benutzer-Änderungen in der Zentrale (adm_sweep) und spätestens beim
 * nächsten Aufruf des Geräts. 18+ verlässt die Schnittstelle nie: 🔞-Einträge nur als „🔞 ***“.
 */
require_once __DIR__ . '/../core/logs.php';
require_once __DIR__ . '/bans.php';

final class AdmError extends RuntimeException {
    public int $http;
    public function __construct(int $http, string $msg) { parent::__construct($msg); $this->http = $http; }
}

/** Freigaben eines Geräts: Kennung => Beschreibung */
const ADM_SCOPES = [
    'read'      => 'Ansehen (Übersicht, Logs, Banne, Geräte)',
    'panic'     => 'Panik-Schalter',
    'confirm'   => 'Einfache Bestätigungen (Backup starten, eigene Geräte sperren)',
    'manage'    => 'Verwalten (Wartungsmodus, Geräte anderer sperren)',
    'dangerous' => 'Gefährliche Aktionen (Bann, Sperre, Firewall)',
    'approve'   => 'Freigaben bestätigen (Server-Aufträge; nur RootAdmins, Schlüssel muss root auf dem Server eintragen)',
];
const ADM_KINDS = ['phone' => 'Handy', 'watch' => 'Uhr'];
const ADM_WATCH_DEFAULT = ['read', 'panic', 'confirm', 'approve'];   // 🔐 approve: wirkt nur für RootAdmin und erst, wenn root den Schlüssel einträgt
const ADM_PAIR_TTL = 600;          // Einmal-Code: 10 Minuten
const ADM_SKEW = 120;              // erlaubte Uhrzeit-Abweichung in Sekunden
const ADM_NONCE_KEEP = 600;        // Zufallswerte so lange merken (deutlich länger als das Zeitfenster)
const ADM_DAYS_DEFAULT = 180;
const ADM_DAYS_MAX = 365;
const ADM_MAX_DEVICES = 10;        // aktive Geräte je Person
const ADM_CODE_ALPHA = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // 32 Zeichen, ohne 0/O/1/I → 12 Zeichen = 60 Bit
const ADM_SIG_PREFIX = 'gn-admin-v1';
/** Grenzen gegen Missbrauch: [Anzahl, Fenster in Sekunden] */
const ADM_RATE_PAIR = [10, 600];   // Anmelde-Versuche je IP
const ADM_RATE_FAIL = [20, 600];   // fehlgeschlagene Prüfungen je IP (danach 429 für alles von dort)
const ADM_RATE_DEVICE = [240, 60]; // Aufrufe je Gerät
const ADM_RATE_IP = [600, 60];     // Aufrufe je IP

function adm_now(): int { return (int)($GLOBALS['__adm_now'] ?? time()); }

/** RootAdmin? (Liste des Servers, wie Server-Aufträge) – nie während „Ansicht als Rolle“ */
function adm_is_superuser(?array $u): bool {
    if (!$u || !empty($u['preview'])) return false;
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/../admin/server_tab.php';
    return sv_is_superuser($u);
}
/** Konto der Besitzerin (Besitzer-Schutz: ihre Geräte stellt und sperrt nur sie selbst oder root) */
function adm_owner_id(): int { $o = auth_account(); return $o ? (int)$o['id'] : 0; }

/** Darf diese Person (noch) Admin-Geräte haben? '' = ja, sonst Grund */
function adm_ineligible(?array $u): string {
    if (!$u) return 'Konto gibt es nicht mehr';
    if (empty($u['active'])) return 'Konto deaktiviert';
    if (function_exists('user_expired') && user_expired($u)) return 'Konto abgelaufen';
    if (ban_user_banned((int)$u['id'])) return 'Bann';
    if (!in_array('admin.access', (array)($u['permissions'] ?? []), true)) return 'Admin-Recht entzogen';
    return '';
}

function adm_scopes_parse(string $s): array { return array_values(array_intersect(array_keys(ADM_SCOPES), array_map('trim', explode(',', $s)))); }
function adm_scopes_label(array $sc): string { return implode(', ', $sc) ?: '–'; }
function adm_kind_label(string $k): string { return ADM_KINDS[$k] ?? $k; }

function adm_device(int $id): ?array {
    $st = site_db()->prepare('SELECT * FROM admin_devices WHERE id = ?'); $st->execute([$id]);
    $d = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $d ?: null;
}
function adm_device_by_pub(string $pub): ?array {
    if (!preg_match('/^gnd_[0-9a-f]{24}$/', $pub)) return null;
    $st = site_db()->prepare('SELECT * FROM admin_devices WHERE pub_id = ?'); $st->execute([$pub]);
    $d = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $d ?: null;
}
/** Bezeichnung für Protokolle (#Nummer – die Kennung gnd_… würde log_scrub als Schlüssel maskieren) */
function adm_device_label(array $d): string { return adm_kind_label((string)$d['kind']) . ' „' . (string)$d['name'] . '“ #' . (int)$d['id']; }

/** Geräte einer Person (oder aller, $uid = 0) – neueste zuerst; $active: nur nicht widerrufene */
function adm_devices(int $uid = 0, bool $active = false): array {
    $w = []; $a = [];
    if ($uid > 0) { $w[] = 'd.user_id = ?'; $a[] = $uid; }
    if ($active) $w[] = 'd.revoked = 0';
    $st = site_db()->prepare('SELECT d.*, u.username AS owner_name FROM admin_devices d LEFT JOIN users u ON u.id = d.user_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY d.id DESC LIMIT 500');
    $st->execute($a);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Zustand eines Geräts: aktiv | wartet (Code noch nicht eingelöst) | abgelaufen | gesperrt */
function adm_device_state(array $d, ?int $now = null): string {
    $now = $now ?? adm_now();
    if ((int)$d['revoked'] > 0) return 'gesperrt';
    if ((int)$d['expires'] > 0 && (int)$d['expires'] < $now) return 'abgelaufen';
    if ((int)$d['paired'] === 0) return 'wartet';
    return 'aktiv';
}

// ---------------------------------------------------------------- Ausstellen

/** Einmal-Code erzeugen (12 Zeichen aus ADM_CODE_ALPHA) */
function adm_code_new(): string {
    $c = '';
    for ($i = 0; $i < 12; $i++) $c .= ADM_CODE_ALPHA[random_int(0, 31)];
    return $c;
}
/** Eingabe normalisieren: Großbuchstaben, ohne Leer-/Bindestriche */
function adm_code_norm(string $c): string { return strtoupper((string)preg_replace('/[\s-]+/', '', $c)); }
function adm_code_show(string $c): string { return implode('-', str_split($c, 4)); }
function adm_code_hash(string $c): string { return hash('sha256', 'gn-admin-pair|' . $c); }

/** Inhalt des QR-Codes (die App liest Webseite + Code daraus) */
function adm_pair_uri(string $code): string {
    $base = '';
    try { require_once __DIR__ . '/me.php'; $base = rtrim(me_site(), '/'); } catch (Throwable $e) { /* ohne Adresse: App fragt nach */ }
    return 'gnadmin://pair?v=1&code=' . rawurlencode($code) . ($base !== '' ? '&site=' . rawurlencode($base) : '');
}

/**
 * Gerät ausstellen. $issuer: Person in der Zentrale (RootAdmin, 2FA vorher erneut geprüft) oder null = root auf dem Server (CLI).
 * $o: name, kind (phone|watch), scopes (Liste; leer = Vorgabe), days (1–365), watch_dangerous (bool, nur Uhr).
 * → ['code' => 'ABCD…', 'shown' => 'ABCD-EFGH-JKLM', 'uri' => 'gnadmin://…', 'device' => Zeile, 'pair_expires' => ts]
 */
function adm_issue(?array $issuer, int $uid, array $o): array {
    $now = adm_now();
    if ($issuer !== null && !adm_is_superuser($issuer)) throw new AdmError(403, 'Nur RootAdmins dürfen Admin-Geräte ausstellen.');
    $u = user_load($uid);
    if (($why = adm_ineligible($u)) !== '') throw new AdmError(400, 'Für dieses Konto geht das nicht (' . $why . ').');
    if (!function_exists('user_has_2fa')) require_once __DIR__ . '/../core/webauthn.php';
    if (!user_has_2fa($u)) throw new AdmError(400, 'Admin-Geräte gibt es nur für Konten mit Zwei-Faktor-Anmeldung (2FA oder Passkey).');
    $owner = adm_owner_id();
    if ($issuer !== null && $uid === $owner && (int)$issuer['id'] !== $owner) throw new AdmError(403, 'Geräte für das Konto der Besitzerin stellt nur sie selbst aus.');
    $kind = isset(ADM_KINDS[$o['kind'] ?? '']) ? (string)$o['kind'] : 'phone';
    $name = trim(mb_substr((string)preg_replace('/[\x00-\x1f\x7f<>]+/u', '', (string)($o['name'] ?? '')), 0, 60));
    $want = array_values(array_intersect(array_keys(ADM_SCOPES), array_map('strval', (array)($o['scopes'] ?? []))));
    if (!$want) $want = $kind === 'watch' ? ADM_WATCH_DEFAULT : array_keys(ADM_SCOPES);   // Handy: wie die Person (Recht prüft jeder Aufruf)
    if ($kind === 'watch' && in_array('dangerous', $want, true) && empty($o['watch_dangerous'])) $want = array_values(array_diff($want, ['dangerous']));   // Uhr: nur ausdrücklich
    if (!in_array('read', $want, true)) array_unshift($want, 'read');
    $want = array_values(array_intersect(array_keys(ADM_SCOPES), $want));
    $days = max(1, min(ADM_DAYS_MAX, (int)($o['days'] ?? ADM_DAYS_DEFAULT) ?: ADM_DAYS_DEFAULT));
    $db = site_db();
    $st = $db->prepare('SELECT COUNT(*) FROM admin_devices WHERE user_id = ? AND revoked = 0 AND (expires = 0 OR expires >= ?)'); $st->execute([$uid, $now]);
    if ((int)$st->fetchColumn() >= ADM_MAX_DEVICES) throw new AdmError(409, 'Diese Person hat schon ' . ADM_MAX_DEVICES . ' Admin-Geräte – bitte zuerst eines sperren.');
    $pub = 'gnd_' . bin2hex(random_bytes(12));
    if ($name === '') $name = adm_kind_label($kind);
    $db->prepare('INSERT INTO admin_devices (pub_id, user_id, name, kind, scopes, created, created_by, created_name, expires) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$pub, $uid, $name, $kind, implode(',', $want), $now, $issuer['id'] ?? null, $issuer ? (string)$issuer['username'] : 'root (Server)', $now + $days * 86400]);
    $id = (int)$db->lastInsertId();
    $code = adm_code_new();
    $db->prepare('INSERT INTO admin_pair_codes (code_hash, device_id, created, expires) VALUES (?, ?, ?, ?)')->execute([adm_code_hash($code), $id, $now, $now + ADM_PAIR_TTL]);
    $d = adm_device($id);
    log_record('rechte', 'Admin-App: Gerät ausgestellt', ['actor_id' => $issuer['id'] ?? null, 'actor' => $issuer ? (string)$issuer['username'] : 'root', 'target' => '@' . $u['username'],
        'detail' => adm_device_label($d) . ' · Freigaben: ' . adm_scopes_label($want) . ' · gültig bis ' . date('d.m.Y', (int)$d['expires']) . ($issuer ? '' : ' · über ghostnode admin-geraet'), 'level' => 'warn'], $issuer !== null);
    ks_access($uid, 'access_admin');
    return ['code' => $code, 'shown' => adm_code_show($code), 'uri' => adm_pair_uri($code), 'device' => $d, 'pair_expires' => $now + ADM_PAIR_TTL];
}

// ---------------------------------------------------------------- Schlüssel

/** SPKI (DER, Base64) → PEM, nur ECDSA P-256; sonst null */
function adm_pubkey_pem(string $b64): ?string {
    $b64 = trim($b64);
    if ($b64 === '' || strlen($b64) > 400 || !preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $b64)) return null;
    $der = base64_decode($b64, true);
    if ($der === false || strlen($der) < 59 || strlen($der) > 200) return null;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    $k = @openssl_pkey_get_public($pem);
    if ($k === false) return null;
    $det = openssl_pkey_get_details($k);
    if (!is_array($det) || ($det['type'] ?? -1) !== OPENSSL_KEYTYPE_EC || (($det['ec']['curve_name'] ?? '') !== 'prime256v1')) return null;
    return $pem;
}
function adm_key_fp(string $b64): string { return hash('sha256', (string)base64_decode(trim($b64), true)); }

// ---------------------------------------------------------------- Anmelden (Einmal-Code einlösen)

/** → ['device_id', 'scopes', 'expires', 'kind', 'name', 'account', 'server_time'] */
function adm_pair(string $code, string $pubkey, string $name, string $kind): array {
    $now = adm_now();
    $code = adm_code_norm($code);
    $bad = 'Einmal-Code ungültig, abgelaufen oder schon benutzt.';
    if (!preg_match('/^[' . ADM_CODE_ALPHA . ']{12}$/', $code)) throw new AdmError(403, $bad);
    $db = site_db();
    $st = $db->prepare('SELECT * FROM admin_pair_codes WHERE code_hash = ?'); $st->execute([adm_code_hash($code)]);
    $c = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$c || (int)$c['used'] !== 0 || (int)$c['expires'] < $now) throw new AdmError(403, $bad);
    $d = adm_device((int)$c['device_id']);
    if (!$d || (int)$d['revoked'] > 0 || (int)$d['paired'] !== 0) throw new AdmError(403, $bad);
    if ($kind !== (string)$d['kind']) throw new AdmError(409, 'Der Code wurde für ein Gerät der Art „' . adm_kind_label((string)$d['kind']) . '“ ausgestellt.');
    if (adm_pubkey_pem($pubkey) === null) throw new AdmError(400, 'Öffentlicher Schlüssel ungültig (erwartet: ECDSA P-256, SPKI DER, Base64).');
    $fp = adm_key_fp($pubkey);
    $st = $db->prepare('SELECT COUNT(*) FROM admin_devices WHERE key_fp = ?'); $st->execute([$fp]);
    if ((int)$st->fetchColumn() > 0) throw new AdmError(409, 'Dieser Schlüssel ist schon angemeldet – bitte in der App einen neuen erzeugen.');
    // einmal verwendbar – auch bei gleichzeitigen Versuchen gewinnt genau einer
    $up = $db->prepare('UPDATE admin_pair_codes SET used = ? WHERE id = ? AND used = 0 AND expires >= ?'); $up->execute([$now, (int)$c['id'], $now]);
    if ($up->rowCount() !== 1) throw new AdmError(403, $bad);
    $u = user_load((int)$d['user_id']);
    if (($why = adm_ineligible($u)) !== '') { adm_revoke_user((int)$d['user_id'], $why); throw new AdmError(403, $bad); }
    $n = trim(mb_substr((string)preg_replace('/[\x00-\x1f\x7f<>]+/u', '', $name), 0, 60));
    $newName = ((string)$d['name'] === adm_kind_label((string)$d['kind']) && $n !== '') ? $n : (string)$d['name'];   // Name aus der Zentrale geht vor
    $db->prepare('UPDATE admin_devices SET pubkey = ?, key_fp = ?, paired = ?, name = ?, last_used = ?, last_ip = ? WHERE id = ? AND paired = 0 AND revoked = 0')
       ->execute([trim($pubkey), $fp, $now, $newName, $now, log_ip_part(client_ip()), (int)$d['id']]);
    $d = adm_device((int)$d['id']);
    log_record('rechte', 'Admin-App: Gerät angemeldet', ['actor_id' => (int)$u['id'], 'actor' => (string)$u['username'], 'target' => '@' . $u['username'],
        'detail' => adm_device_label($d) . ' · Schlüssel ' . substr($fp, 0, 16), 'level' => 'warn'], true);
    return ['device_id' => (string)$d['pub_id'], 'scopes' => adm_scopes_parse((string)$d['scopes']), 'expires' => (int)$d['expires'], 'kind' => (string)$d['kind'],
            'name' => (string)$d['name'], 'account' => (string)$u['username'], 'server_time' => $now];
}

// ---------------------------------------------------------------- Widerrufen

/** ein Gerät sperren (Zeile, Grund, wer) → true, wenn es noch aktiv war */
function adm_revoke_row(array $d, string $why, string $by): bool {
    $st = site_db()->prepare('UPDATE admin_devices SET revoked = ?, revoked_by = ?, revoke_reason = ? WHERE id = ? AND revoked = 0');
    $st->execute([adm_now(), mb_substr($by, 0, 60), mb_substr($why, 0, 120), (int)$d['id']]);
    if ($st->rowCount() !== 1) return false;
    site_db()->prepare('UPDATE admin_pair_codes SET used = ? WHERE device_id = ? AND used = 0')->execute([adm_now(), (int)$d['id']]);
    return true;
}
/** alle Geräte einer Person sperren (Bann, Recht entzogen …) → Anzahl */
function adm_revoke_user(int $uid, string $why, string $by = 'System'): int {
    $n = 0;
    try { $list = adm_devices($uid, true); } catch (Throwable $e) { return 0; }   // Tabelle fehlt (vor Migration 11)
    foreach ($list as $d) if (adm_revoke_row($d, $why, $by)) $n++;
    if ($n > 0) {
        $u = user_load($uid);
        log_record('rechte', 'Admin-App: alle Geräte gesperrt', ['actor' => $by, 'actor_id' => null, 'target' => '@' . (string)($u['username'] ?? ('#' . $uid)), 'detail' => $n . ' Gerät(e) · ' . $why, 'level' => 'warn'], false);
    }
    return $n;
}
/** Gerät sperren durch eine Person: eigene immer, fremde nur RootAdmins; Geräte der Besitzerin nur sie selbst */
function adm_revoke(array $actor, string $pub, string $why = ''): array {
    $d = adm_device_by_pub($pub);
    if (!$d) throw new AdmError(404, 'Gerät nicht gefunden.');
    $own = (int)$d['user_id'] === (int)$actor['id'];
    if (!$own && !adm_is_superuser($actor)) throw new AdmError(403, 'Fremde Geräte sperren nur RootAdmins.');
    if (!$own && (int)$d['user_id'] === adm_owner_id()) throw new AdmError(403, 'Geräte der Besitzerin sperrt nur sie selbst.');
    if ((int)$d['revoked'] > 0) return ['ok' => true, 'device' => (string)$d['pub_id'], 'message' => 'War schon gesperrt.'];
    $why = trim(mb_substr($why, 0, 120)) ?: ($own ? 'selbst gesperrt' : 'gesperrt');
    adm_revoke_row($d, $why, (string)$actor['username']);
    $owner = user_load((int)$d['user_id']);
    log_record('rechte', 'Admin-App: Gerät gesperrt', ['actor_id' => (int)$actor['id'], 'actor' => (string)$actor['username'], 'target' => '@' . (string)($owner['username'] ?? '?'),
        'detail' => adm_device_label($d) . ' · ' . $why, 'level' => 'warn'], true);
    return ['ok' => true, 'device' => (string)$d['pub_id'], 'message' => 'Gerät gesperrt.'];
}
/** Abgleich: Geräte von Personen sperren, die keine Admins mehr sind; nie eingelöste, abgelaufene Codes aufräumen → Anzahl gesperrt */
function adm_sweep(string $why = 'Abgleich'): int {
    $n = 0;
    try {
        $db = site_db();
        $uids = $db->query('SELECT DISTINCT user_id FROM admin_devices WHERE revoked = 0')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($uids as $uid) { $r = adm_ineligible(user_load((int)$uid)); if ($r !== '') $n += adm_revoke_user((int)$uid, $r . ' (' . $why . ')'); }
        $now = adm_now();
        $st = $db->prepare('SELECT d.id FROM admin_devices d WHERE d.revoked = 0 AND d.paired = 0 AND NOT EXISTS (SELECT 1 FROM admin_pair_codes c WHERE c.device_id = d.id AND c.used = 0 AND c.expires >= ?)');
        $st->execute([$now]);
        $up = $db->prepare('UPDATE admin_devices SET revoked = ?, revoked_by = ?, revoke_reason = ? WHERE id = ? AND revoked = 0 AND paired = 0');
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $up->execute([$now, 'System', 'Code nicht eingelöst', (int)$id]);
        $db->prepare('DELETE FROM admin_nonces WHERE ts < ?')->execute([$now - ADM_NONCE_KEEP]);
        $db->prepare('DELETE FROM admin_pair_codes WHERE expires < ?')->execute([$now - 30 * 86400]);
    } catch (Throwable $e) { /* Tabellen fehlen */ }
    return $n;
}

// ---------------------------------------------------------------- Grenzen gegen Missbrauch

/** zählt einen Aufruf für $key; false = Grenze überschritten */
function adm_rate(string $key, array $lim, bool $count = true): bool {
    [$max, $win] = $lim;
    $now = adm_now(); $w = intdiv($now, $win) * $win;
    $k = substr(hash('sha256', $key), 0, 40);
    $db = site_db();
    $st = $db->prepare('SELECT win, n FROM admin_api_rate WHERE k = ?'); $st->execute([$k]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    $n = ($r && (int)$r['win'] === $w) ? (int)$r['n'] : 0;
    if (!$count) return $n < $max;
    $n++;
    if ($r) $db->prepare('UPDATE admin_api_rate SET win = ?, n = ? WHERE k = ?')->execute([$w, $n, $k]);
    else $db->prepare('INSERT OR REPLACE INTO admin_api_rate (k, win, n) VALUES (?, ?, ?)')->execute([$k, $w, $n]);
    if (random_int(1, 200) === 1) $db->prepare('DELETE FROM admin_api_rate WHERE win < ?')->execute([$now - 86400]);
    return $n <= $max;
}

// ---------------------------------------------------------------- Signatur prüfen

/** Text, über den das Gerät signiert */
function adm_sig_text(string $method, string $pathQuery, string $ts, string $nonce, string $body): string {
    return ADM_SIG_PREFIX . "\n" . strtoupper($method) . "\n" . $pathQuery . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
}

/**
 * Signierten Aufruf prüfen. $h: Kopfzeilen (Kleinbuchstaben-Namen: x-gn-device, x-gn-ts, x-gn-nonce, x-gn-sig).
 * → ['device' => Zeile, 'user' => Person]; Fehler: AdmError 401 (immer dieselbe Meldung, damit nichts verraten wird) / 403.
 */
function adm_auth(string $method, string $pathQuery, string $body, array $h): array {
    $now = adm_now();
    $no = 'Nicht angemeldet oder Signatur ungültig.';
    $pub = (string)($h['x-gn-device'] ?? ''); $ts = (string)($h['x-gn-ts'] ?? ''); $nonce = (string)($h['x-gn-nonce'] ?? ''); $sig = (string)($h['x-gn-sig'] ?? '');
    if (!preg_match('/^\d{9,11}$/', $ts) || !preg_match('/^[0-9a-f]{32}$/', $nonce) || $sig === '' || strlen($sig) > 200) throw new AdmError(401, $no);
    if (abs($now - (int)$ts) > ADM_SKEW) throw new AdmError(401, 'Uhrzeit des Geräts weicht zu stark ab (mehr als 2 Minuten) – bitte Uhrzeit automatisch stellen.');
    $d = adm_device_by_pub($pub);
    if (!$d || adm_device_state($d, $now) !== 'aktiv') throw new AdmError(401, $no);
    $pem = adm_pubkey_pem((string)$d['pubkey']);
    $raw = base64_decode($sig, true);
    if ($pem === null || $raw === false || openssl_verify(adm_sig_text($method, $pathQuery, $ts, $nonce, $body), $raw, $pem, OPENSSL_ALGO_SHA256) !== 1) throw new AdmError(401, $no);
    // Wiederholung: jeder Zufallswert nur einmal je Gerät (Primärschlüssel erzwingt das auch bei gleichzeitigen Anfragen)
    $db = site_db();
    $st = $db->prepare('SELECT COUNT(*) FROM admin_nonces WHERE device_id = ? AND nonce = ?'); $st->execute([(int)$d['id'], $nonce]);
    if ((int)$st->fetchColumn() > 0) throw new AdmError(401, $no);
    try { $db->prepare('INSERT INTO admin_nonces (device_id, nonce, ts) VALUES (?, ?, ?)')->execute([(int)$d['id'], $nonce, $now]); }
    catch (Throwable $e) { throw new AdmError(401, $no); }
    if (random_int(1, 20) === 1) $db->prepare('DELETE FROM admin_nonces WHERE ts < ?')->execute([$now - ADM_NONCE_KEEP]);
    $u = user_load((int)$d['user_id']);
    if (($why = adm_ineligible($u)) !== '') { adm_revoke_user((int)$d['user_id'], $why); throw new AdmError(401, $no); }
    if (!adm_rate('dev:' . $d['id'], ADM_RATE_DEVICE)) throw new AdmError(429, 'Zu viele Anfragen – bitte kurz warten.');
    if ($now - (int)$d['last_used'] >= 60) $db->prepare('UPDATE admin_devices SET last_used = ?, last_ip = ? WHERE id = ?')->execute([$now, log_ip_part(client_ip()), (int)$d['id']]);
    return ['device' => $d, 'user' => $u];
}

// ---------------------------------------------------------------- 18+ nie nach außen

/** Log-Zeile für die App (🔞 nur „🔞 ***“, keine IP) */
function adm_log_out(array $r): array {
    $base = ['id' => (int)$r['id'], 'ts' => (int)$r['ts'], 'area' => (string)$r['area'], 'level' => (string)$r['level'], 'result' => (string)$r['result']];
    if (!empty($r['nsfw']) || $r['area'] === 'nsfw' || log_is_nsfw((string)$r['action'] . ' ' . (string)$r['detail'] . ' ' . (string)$r['target'], (string)$r['area']))
        return $base + ['nsfw' => true, 'action' => '🔞 ***', 'actor' => '', 'target' => '', 'detail' => ''];
    return $base + ['nsfw' => false, 'action' => (string)$r['action'], 'actor' => (string)$r['actor'], 'target' => (string)$r['target'], 'detail' => (string)$r['detail']];
}
function adm_mask(string $s): string { return log_is_nsfw($s) ? '🔞 ***' : $s; }

// ---------------------------------------------------------------- Lese-Endpunkte

function adm_can(array $u, string $perm): bool { return in_array($perm, (array)($u['permissions'] ?? []), true); }

/** Übersicht: Dienste, offene Meldungen, Banne, Backups, Server-Last – je nach Recht */
function adm_overview(array $u): array {
    $out = ['server_time' => adm_now(), 'panic' => setting('discord_nsfw_off', '') === '1', 'maintenance' => setting('maintenance', '0') === '1', 'superuser' => adm_is_superuser($u)];
    if ($out['superuser']) { try { require_once __DIR__ . '/hebel18.php'; $out['adult_stage'] = hb18_stage(); } catch (Throwable $e) { /* Anzeige optional */ } }   // 🔞 18+-Sperre (1 Team · 2 verifiziert · 3 offen mit Warnung) nur für RootAdmin/Besitzerin
    // öffentliche Dienste (Statusseite – sieht jede Person)
    try {
        require_once __DIR__ . '/status.php';
        $s = st_summary();
        $out['status'] = ['checked' => $s['checked'], 'down' => $s['down'], 'degraded' => $s['degraded'],
            'services' => array_map(fn($x) => ['id' => (string)$x['id'], 'name' => (string)$x['name'], 'state' => (string)$x['state'], 'ms' => (int)$x['ms']], $s['services'])];
    } catch (Throwable $e) { $out['status'] = null; }
    // offene Meldungen je Bereich (wie die Schnellinfo der Zentrale, nur mit Recht)
    $tabs = [];
    foreach (['feedback' => ['feedback.manage', 'feedback.php'], 'automod' => ['automod.review', 'automod.php'], 'market' => ['market.manage', 'market2.php'], 'vip' => ['vip.manage', 'vip.php'],
              'creator' => ['creator.moderate', 'creator.php'], 'avatars' => ['avatars.moderate', 'avatar.php'], 'bans' => ['bans.manage', 'bans.php']] as $tab => [$perm, $file]) {
        if (!adm_can($u, $perm)) continue;
        try { require_once __DIR__ . '/' . $file; $tabs[$tab] = true; } catch (Throwable $e) { /* Modul fehlt */ }
    }
    $out['open'] = [];
    try {
        require_once __DIR__ . '/../admin/nav.php';
        foreach (admin_open_items($tabs) as $tab => [, $label, $n]) $out['open'][] = ['area' => $tab, 'label' => $label, 'count' => (int)$n];
    } catch (Throwable $e) { /* leer */ }
    // Banne, die Aufmerksamkeit brauchen
    if (adm_can($u, 'bans.manage')) {
        $db = site_db(); $now = adm_now();
        $q = function (string $sql, array $a = []) use ($db) { $st = $db->prepare($sql); $st->execute($a); $v = (int)$st->fetchColumn(); $st->closeCursor(); return $v; };
        $out['bans'] = ['active' => $q("SELECT COUNT(*) FROM bans WHERE state = 'active'"), 'appeals' => $q("SELECT COUNT(*) FROM bans WHERE appeal_state = 'open'"),
            'manual_jobs' => $q('SELECT COUNT(*) FROM ban_jobs WHERE done = ?', [BAN_JOB_MANUAL]),
            'ending_24h' => $q("SELECT COUNT(*) FROM bans WHERE state = 'active' AND kind = 'temp' AND end_at > 0 AND end_at <= ?", [$now + 86400])];
    }
    // Server (Agent): Dienste, Last, Backups – nur mit system.manage
    if (adm_can($u, 'system.manage')) {
        if (!function_exists('sv_status')) require_once __DIR__ . '/../admin/server_tab.php';
        $s = sv_status();
        if ($s) {
            $cpus = max(1, (int)($s['cpus'] ?? 1)); $load = array_map('floatval', array_slice((array)($s['load'] ?? [0, 0, 0]), 0, 3));
            $mem = (array)($s['mem'] ?? []); $mt = (float)($mem['total'] ?? 0); $mu = max(0.0, $mt - (float)($mem['avail'] ?? 0));
            $net = is_array($s['net'] ?? null) ? array_map(fn($v) => $v === null ? null : (int)$v, array_intersect_key($s['net'], array_flip(['rx', 'tx', 'rx_bps', 'tx_bps']))) : null;
            $out['server'] = ['time' => (int)($s['time'] ?? 0), 'age' => adm_now() - (int)($s['time'] ?? 0), 'host' => (string)($s['host'] ?? ''), 'reboot_required' => !empty($s['reboot_required']),
                'cpu' => ['cores' => $cpus, 'load' => $load, 'pct' => round(min(100, ($load[0] ?? 0) / $cpus * 100), 1)],
                'ram' => ['total' => (int)$mt, 'used' => (int)$mu, 'pct' => $mt > 0 ? round($mu / $mt * 100, 1) : 0],
                'disk' => array_map(fn($d) => ['mount' => $d['mount'], 'label' => $d['label'], 'total' => (int)$d['total'], 'used' => (int)$d['used'], 'pct' => round(sv_usage_pct($d['used'], $d['total'], $d['free']), 1)], sv_disks($s)),
                'net' => $net,
                'services' => array_map(fn($x) => ['name' => (string)($x['name'] ?? ''), 'label' => SV_LABELS[$x['name'] ?? ''] ?? (string)($x['name'] ?? ''), 'active' => !empty($x['active'])], array_values(array_filter((array)($s['services'] ?? []), 'is_array')))];
            $bk = (array)($s['backups'] ?? []); $last = is_array($bk[0] ?? null) ? $bk[0] : null;
            $targets = [['target' => 'local', 'name' => 'Server (/var/backups/ghostnode)', 'enabled' => true, 'ok' => $last !== null, 'time' => $last ? (int)($last['time'] ?? 0) : 0, 'size' => $last ? (int)($last['size'] ?? 0) : 0]];
            $c = $s['cloud'] ?? null;
            if (is_array($c) && !empty($c['configured'])) {
                $raw = is_array($c['targets'] ?? null) ? $c['targets'] : [$c];
                foreach (array_slice($raw, 0, CLOUD_CARD_MAX_TARGETS) as $t) if (is_array($t)) {
                    $t = sv_cloud_target($t);
                    $targets[] = ['target' => 'cloud', 'name' => $t['name'], 'type' => CLOUD_CARD_TYPES[$t['type']] ?? $t['type'], 'enabled' => $t['enabled'], 'ok' => $t['rc'] === 0, 'time' => $t['time'], 'ok_time' => $t['ok_time'],
                        'stale' => $t['enabled'] && ($t['ok_time'] === 0 || adm_now() - $t['ok_time'] > CLOUD_CARD_MAX_AGE)];
                }
            }
            $out['backups'] = $targets;
        } else { $out['server'] = null; $out['backups'] = []; }
        if ($out['superuser']) { try { $out['approvals_open'] = fg_open_count(); } catch (Throwable $e) { /* Tabelle fehlt */ } }   // 🔐 Kachel „Freigaben (n)“
    }
    if (adm_can($u, 'audit.view')) {
        $out['recent_audit'] = array_map('adm_log_out', site_db()->query('SELECT * FROM admin_audit ORDER BY id DESC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC));
    }
    return $out;
}

/** Logs: stream=event|audit, since (Zeitstempel, nur neuere), area, level (Mindest-Stufe), limit (1–100) */
function adm_logs(array $q): array {
    $table = ($q['stream'] ?? 'event') === 'audit' ? 'admin_audit' : 'event_log';
    $w = ['action <> ?']; $a = [LOG_ROOT_ACTION];
    if (($s = (int)($q['since'] ?? 0)) > 0) { $w[] = 'ts > ?'; $a[] = $s; }
    if (($b = (int)($q['before_id'] ?? 0)) > 0) { $w[] = 'id < ?'; $a[] = $b; }
    if (isset(LOG_AREAS[$q['area'] ?? ''])) { $w[] = 'area = ?'; $a[] = (string)$q['area']; }
    if (isset(LOG_LEVELS[$q['level'] ?? ''])) {
        $lv = array_keys(array_filter(LOG_LEVELS, fn($n) => $n >= LOG_LEVELS[$q['level']]));
        $w[] = 'level IN (' . implode(',', array_fill(0, count($lv), '?')) . ')'; array_push($a, ...$lv);
    }
    $lim = max(1, min(100, (int)($q['limit'] ?? 50) ?: 50));
    $st = site_db()->prepare('SELECT * FROM ' . $table . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY id DESC LIMIT ' . $lim);
    $st->execute($a);
    return ['stream' => $table === 'admin_audit' ? 'audit' : 'event', 'entries' => array_map('adm_log_out', $st->fetchAll(PDO::FETCH_ASSOC)),
            'areas' => array_map(fn($x) => $x[1], LOG_AREAS)];
}

/** Banne (ohne interne Notizen; 🔞 maskiert) */
function adm_bans(array $q): array {
    $state = in_array($q['state'] ?? 'active', ['active', 'lifted', 'expired', 'appeals', 'all'], true) ? (string)($q['state'] ?? 'active') : 'active';
    $rows = ban_list($state, mb_substr((string)($q['q'] ?? ''), 0, 60), max(1, min(200, (int)($q['limit'] ?? 50) ?: 50)));
    $out = [];
    foreach ($rows as $b) {
        $links = [];
        foreach (ban_links((int)$b['id']) as $l) {
            $lab = (string)$l['value'];
            if (in_array($l['kind'], ['user', 'alt'], true)) { $lu = user_load((int)$l['value']); $lab = $lu ? '@' . $lu['username'] : 'gelöschtes Konto #' . (int)$l['value']; }
            $links[] = ['kind' => (string)$l['kind'], 'label' => $lab];
        }
        $out[] = ['id' => (int)$b['id'], 'label' => adm_mask((string)$b['label']), 'kind' => (string)$b['kind'], 'category' => (string)$b['category'], 'category_name' => BAN_CATEGORIES[$b['category']] ?? 'Sonstiges',
            'reason' => adm_mask((string)$b['reason']), 'start' => (int)$b['start_at'], 'end' => (int)$b['end_at'], 'state' => (string)$b['state'],
            'appeal_state' => (string)$b['appeal_state'], 'created_by' => (string)$b['created_name'], 'links' => $links];
    }
    return ['state' => $state, 'bans' => $out, 'presets' => array_map(fn($p) => $p[1], BAN_PRESETS), 'categories' => BAN_CATEGORIES];
}

function adm_device_out(array $d, int $current = 0): array {
    return ['id' => (string)$d['pub_id'], 'name' => (string)$d['name'], 'kind' => (string)$d['kind'], 'owner' => (string)($d['owner_name'] ?? ''),
        'scopes' => adm_scopes_parse((string)$d['scopes']), 'state' => adm_device_state($d), 'created' => (int)$d['created'], 'created_by' => (string)$d['created_name'],
        'paired' => (int)$d['paired'], 'expires' => (int)$d['expires'], 'last_used' => (int)$d['last_used'], 'revoked' => (int)$d['revoked'],
        'revoke_reason' => (string)$d['revoke_reason'], 'key' => substr((string)$d['key_fp'], 0, 16), 'current' => (int)$d['id'] === $current];
}

// ---------------------------------------------------------------- Aktionen

/**
 * Endpunkte: Methode, nötige Freigaben (alle), nötiges Webseiten-Recht, nur RootAdmins?
 * Gefährlich (Bann, Firewall) = Freigabe „dangerous“ – bei Uhren nur, wenn ein RootAdmin es beim Ausstellen freigegeben hat.
 */
const ADM_ENDPOINTS = [
    'overview'       => ['GET', ['read'], 'admin.access', false],
    'logs'           => ['GET', ['read'], 'audit.view', false],
    'bans'           => ['GET', ['read'], 'bans.manage', false],
    'devices'        => ['GET', ['read'], 'admin.access', false],
    'panic'          => ['POST', ['panic'], 'admin.access', false],
    'maintenance'    => ['POST', ['manage'], 'system.manage', false],
    'ban'            => ['POST', ['manage', 'dangerous'], 'bans.manage', false],
    'unban'          => ['POST', ['manage', 'dangerous'], 'bans.manage', false],
    'ban_extend'     => ['POST', ['manage', 'dangerous'], 'bans.manage', false],
    'backup_run'     => ['POST', ['confirm'], 'system.manage', true],
    'firewall_open'  => ['POST', ['manage', 'dangerous'], 'system.manage', true],
    'firewall_close' => ['POST', ['manage', 'dangerous'], 'system.manage', true],
    'device_revoke'  => ['POST', ['confirm'], 'admin.access', false],
    // 🔐 Freigabe-Anfragen (inc/modules/freigabe.php): Liste + Entscheidung; die Signatur über den Freigabe-Text prüft zusätzlich der Root-Agent
    'approvals'        => ['GET', ['approve'], 'system.manage', true],
    'approval_approve' => ['POST', ['approve'], 'system.manage', true],
    'approval_deny'    => ['POST', ['approve'], 'system.manage', true],
];

/** Aktion ausführen (Freigaben + Recht sind schon geprüft) → Antwort */
function adm_action(string $a, array $dev, array $u, array $in): array {
    $s = fn(string $k, int $max = 500) => mb_substr(trim((string)($in[$k] ?? '')), 0, $max);
    try {
        switch ($a) {
            case 'panic':
                if (!is_bool($in['on'] ?? null)) throw new AdmError(400, 'Feld „on“ (true/false) fehlt.');
                require_once __DIR__ . '/botlink.php';
                if ($in['on']) { $r = botlink_nsfw_set(false, $u); return ['ok' => true, 'panic' => true, 'pushed' => !empty($r['pushed']), 'message' => 'Panik: 18+ ist überall aus.']; }
                // wieder erlauben nur wie in der Zentrale: discord.manage + Verified 18+ mit NSFW-Recht
                if (!adm_can($u, 'discord.manage') || !botsso_nsfw18($u, true)) throw new AdmError(403, 'Wieder einschalten geht nur mit dem Recht „discord.manage“, Verified 18+ und dem NSFW-Recht.');
                botlink_nsfw_set(true, $u);
                return ['ok' => true, 'panic' => false, 'message' => '18+ ist wieder erlaubt (auf jedem Server bleibt es aus, bis es dort eingeschaltet wird).'];
            case 'maintenance':
                if (!is_bool($in['on'] ?? null)) throw new AdmError(400, 'Feld „on“ (true/false) fehlt.');
                $on = $in['on'];
                set_setting('maintenance', $on ? '1' : '0');
                try { require_once __DIR__ . '/sozapi.php'; sozapi_state_changed('maintenance'); } catch (Throwable $e) { /* GhostSocials-Meldung optional */ }
                if ($on) {   // sofort: ein geplanter Beginn in der Zukunft würde sonst warten
                    set_setting('maintenance_from', '');
                    $until = strtotime(setting('maintenance_until', '')) ?: 0;
                    if ($until > 0 && $until <= adm_now()) set_setting('maintenance_until', '');
                }
                log_record('einstellung', $on ? 'Wartungsmodus EIN' : 'Wartungsmodus AUS', ['actor_id' => (int)$u['id'], 'actor' => (string)$u['username'], 'level' => 'warn'], true);
                return ['ok' => true, 'maintenance' => $on, 'message' => $on ? 'Wartungsmodus ist an.' : 'Wartungsmodus ist aus.'];
            case 'ban':
                $id = ban_create($u, ['who' => $s('who', 80), 'label' => $s('label', 80), 'discord' => $s('discord', 30), 'vrc' => $s('vrc', 60), 'alts' => $s('alts', 300),
                    'kind' => ($in['kind'] ?? 'perm') === 'temp' ? 'temp' : 'perm', 'preset' => $s('preset', 10), 'until' => $s('until', 20), 'category' => $s('category', 30),
                    'reason' => $s('reason', 500), 'note' => $s('note', 4000)]);
                return ['ok' => true, 'ban_id' => $id, 'message' => 'Bann #' . $id . ' gesetzt.'];
            case 'unban':
                return ['ok' => true, 'message' => ban_lift($u, (int)($in['ban'] ?? 0), $s('why', 300))];
            case 'ban_extend':
                $upd = array_filter(['preset' => $s('preset', 10), 'until' => $s('until', 20)], fn($v) => $v !== '');
                if (!empty($in['make_perm'])) $upd['make_perm'] = 1;
                if (!$upd) throw new AdmError(400, 'Bitte „preset“, „until“ oder „make_perm“ angeben.');
                return ['ok' => true, 'message' => ban_update($u, (int)($in['ban'] ?? 0), $upd)];
            case 'backup_run':
                return ['ok' => true, 'message' => sv_request('backup', '', '', $u)];
            case 'firewall_open':
                $arg = sv_fw_open_arg($s('ports', 120), $s('proto', 10), $s('src', 60), $s('comment', 60), (array)(sv_status()['firewall']['protected'] ?? []));
                return ['ok' => true, 'message' => sv_request('fw_open', $arg, $s('otp', 10), $u)];
            case 'firewall_close':
                $port = $s('port', 20); $proto = $s('proto', 10); $src = $s('src', 60) ?: '-';
                $r = sv_fw_port($port);
                if (!$r || !in_array($proto, ['tcp', 'udp', 'beide'], true) || !sv_fw_src_ok($src)) throw new AdmError(400, 'Ungültige Angabe (port, proto tcp|udp|beide, src).');
                if (($hit = sv_fw_protected_hit($r, array_merge((array)(sv_status()['firewall']['protected'] ?? []) ?: [['22', 'SSH']], FW_CARD_PROTECTED))) !== '') throw new AdmError(400, 'Port ' . $port . ' ist geschützt (' . $hit . ').');
                return ['ok' => true, 'message' => sv_request('fw_close', $port . '/' . $proto . ' ' . $src, $s('otp', 10), $u)];
            case 'approval_approve': case 'approval_deny':
                $sig = (string)($in['sig'] ?? '');
                if ($a === 'approval_approve' && ($sig === '' || strlen($sig) > 200)) throw new AdmError(400, 'Feld „sig“ (Signatur über den Freigabe-Text, Base64) fehlt.');
                return fg_decide($u, $dev, $s('id', 16), $a === 'approval_approve', $sig);
            case 'device_revoke':
                $pub = $s('device', 40);
                $d = adm_device_by_pub($pub);
                if ($d && (int)$d['user_id'] !== (int)$u['id'] && !in_array('manage', adm_scopes_parse((string)$dev['scopes']), true)) throw new AdmError(403, 'Für fremde Geräte braucht dieses Gerät die Freigabe „manage“.');
                return adm_revoke($u, $pub, $s('why', 120));
        }
    } catch (BanError $e) { throw new AdmError(400, $e->getMessage()); }
    catch (InvalidArgumentException $e) { throw new AdmError(400, $e->getMessage()); }
    throw new AdmError(404, 'Unbekannter Endpunkt.');
}

// ---------------------------------------------------------------- Anfrage verarbeiten (adminapi.php, auch für Tests)

/**
 * $req: method, uri (Pfad + Query wie gesendet), body (roh), headers (Name => Wert), get (Query), https (bool)
 * → [HTTP-Code, Antwort-Array]
 */
function adm_handle(array $req): array {
    $method = strtoupper((string)($req['method'] ?? 'GET'));
    $get = array_filter((array)($req['get'] ?? []), 'is_string');   // nur einfache Werte (keine Listen)
    $h = array_change_key_case((array)($req['headers'] ?? []), CASE_LOWER);
    $body = (string)($req['body'] ?? '');
    $ip = 'ip:' . client_ip();
    try {
        if (empty($req['https'])) throw new AdmError(403, 'Nur über HTTPS.');
        if ((string)($get['v'] ?? '') !== '1') throw new AdmError(400, 'Version fehlt oder wird nicht unterstützt (v=1).');
        if (strlen($body) > 65536) throw new AdmError(413, 'Anfrage zu groß.');
        if (!adm_rate($ip, ADM_RATE_IP) || !adm_rate('fail:' . $ip, ADM_RATE_FAIL, false)) throw new AdmError(429, 'Zu viele Anfragen – bitte später erneut versuchen.');
        $a = (string)($get['a'] ?? '');
        $in = [];
        if ($method === 'POST') {
            $in = $body === '' ? [] : json_decode($body, true);
            if (!is_array($in)) throw new AdmError(400, 'JSON-Objekt erwartet.');
        }
        if ($a === 'pair') {
            if ($method !== 'POST') throw new AdmError(405, 'Nur POST.');
            if (!adm_rate('pair:' . $ip, ADM_RATE_PAIR)) throw new AdmError(429, 'Zu viele Anmelde-Versuche – bitte in 10 Minuten erneut.');
            try { return [200, adm_pair((string)($in['code'] ?? ''), (string)($in['pubkey'] ?? ''), (string)($in['device_name'] ?? ''), (string)($in['kind'] ?? ''))]; }
            catch (AdmError $e) {
                if ($e->http === 403) { adm_rate('fail:' . $ip, ADM_RATE_FAIL); log_event('rechte', 'Admin-App: Anmeldung mit Einmal-Code abgelehnt', ['actor' => '', 'result' => 'abgelehnt', 'level' => 'warn']); }
                throw $e;
            }
        }
        if (!isset(ADM_ENDPOINTS[$a])) throw new AdmError(404, 'Unbekannter Endpunkt.');
        [$m, $needScopes, $perm, $super] = ADM_ENDPOINTS[$a];
        if ($method !== $m) throw new AdmError(405, 'Nur ' . $m . '.');
        try { $ctx = adm_auth($method, (string)($req['uri'] ?? ''), $body, $h); }
        catch (AdmError $e) {
            if ($e->http === 401) {
                if (!adm_rate('fail:' . $ip, ADM_RATE_FAIL)) log_event('rechte', 'Admin-App: viele ungültige Signaturen', ['actor' => '', 'result' => 'abgelehnt', 'level' => 'warn']);
            }
            throw $e;
        }
        $dev = $ctx['device']; $u = $ctx['user'];
        $have = adm_scopes_parse((string)$dev['scopes']);
        if (array_diff($needScopes, $have)) throw new AdmError(403, 'Dieses Gerät hat dafür keine Freigabe (' . implode(', ', array_diff($needScopes, $have)) . ').');
        if (!adm_can($u, $perm)) throw new AdmError(403, 'Dafür fehlt dir das Recht „' . $perm . '“.');
        if ($super && !adm_is_superuser($u)) throw new AdmError(403, 'Nur RootAdmins dürfen Server-Aufträge geben.');
        if ($m === 'GET') {
            switch ($a) {
                case 'overview': return [200, adm_overview($u)];
                case 'logs': return [200, adm_logs($get)];
                case 'bans': return [200, adm_bans($get)];
                case 'approvals':
                    if (!function_exists('fg_open')) require_once __DIR__ . '/../admin/server_tab.php';
                    $ap = fg_approvers();
                    // 🔞 manuelle 18+-Anfragen (age_grant) und 18++ (pp_grant) sieht und entscheidet nur die Besitzerin
                    // 🔌 Anfragen aus dem Claude-Konnektor (self_req FG_SELF_CLAUDE) ebenso nur die Besitzerin
                    // 🔞 Darkroom-Sperre „weich“ (FG_DR_ACTION), 🔞 *** an (FG_STRIP_ACTION) und 🔞-Räume nach Not-Aus freigeben (FG_CH18_ACTION) ebenso nur die Besitzerin
                    // 🔞 Darkroom-Aufgaben aus „🧩 Dienste“ (Kontonamen) nur, wer selbst gerade durchs Tor dürfte (fg_dr_viewer_ok – auch die Besitzerin)
                    $drok = null;
                    $mine = function (array $r) use ($u, &$drok) {
                        if (fg_dr_dienst($r)) return $drok ??= fg_dr_viewer_ok($u);
                        return (!in_array((string)$r['action'], [FG_AGE_ACTION, FG_DR_ACTION, FG_STRIP_ACTION, FG_CH18_ACTION], true) && !in_array((string)$r['action'], [FG_PP_ACTION, FG_ACC18_ACTION], true) && (int)$r['self_req'] !== FG_SELF_CLAUDE) || (int)$u['id'] === adm_owner_id();
                    };
                    return [200, ['approvals' => array_map('fg_out', array_values(array_filter(fg_open(), $mine))), 'approvers' => ['state' => $ap['state'], 'count' => $ap['count']],
                        'device_registered' => in_array((string)$dev['key_fp'], $ap['fps'], true), 'key' => (string)$dev['key_fp'], 'sig_prefix' => FG_SIG_PREFIX, 'server_time' => adm_now()]];
                case 'devices':
                    $all = !empty($get['all']) && adm_is_superuser($u);
                    return [200, ['devices' => array_map(fn($d) => adm_device_out($d, (int)$dev['id']), adm_devices($all ? 0 : (int)$u['id'])), 'all' => $all, 'scopes' => ADM_SCOPES]];
            }
        }
        // Aktionen: alles, was geschrieben wird, mit „über Admin-App (Gerät …)“ ins Ereignis- und Audit-Log
        if (!function_exists('sv_request')) require_once __DIR__ . '/../admin/server_tab.php';
        $GLOBALS['__log_via'] = 'über Admin-App (Gerät „' . mb_substr((string)$dev['name'], 0, 40) . '“ #' . (int)$dev['id'] . ')';
        $GLOBALS['__log_admin_ctx'] = true;
        try { return [200, adm_action($a, $dev, $u, $in)]; }
        catch (AdmError $e) {
            log_record('rechte', 'Admin-App: Aktion abgelehnt', ['actor_id' => (int)$u['id'], 'actor' => (string)$u['username'], 'target' => $a, 'detail' => $e->getMessage(), 'result' => 'abgelehnt', 'level' => 'warn'], true);
            throw $e;
        } finally { unset($GLOBALS['__log_via'], $GLOBALS['__log_admin_ctx']); }
    } catch (AdmError $e) {
        return [$e->http, ['error' => $e->getMessage()]];
    } catch (Throwable $e) {
        error_log('adminapi: ' . get_class($e) . ' ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
        return [500, ['error' => 'Serverfehler – bitte gleich noch einmal versuchen.']];
    }
}
