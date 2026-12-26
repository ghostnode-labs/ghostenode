<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSocials ↔ Webseite: Server-zu-Server-Schnittstelle (Webseiten-Seite, Etappe R1a; Vertrag: ghostsozials/docs/PLAN.md §8, §9).
 * Eigene Umsetzung; Muster nur aus botapi.php / botlink.php dieser Webseite (HMAC über den rohen JSON-Text, Zeitfenster, Einmal-Nummer).
 *
 * Richtung GhostSocials → Webseite:  POST https://<web>/sozapi.php   (sozapi_endpoint / sozapi_handle)
 *   Kopfzeilen  X-GN-Kid  (Schlüssel-Kennung)   X-GN-Sig  (base64url(HMAC-SHA256(Schlüssel, ROHER Körper)), 43 Zeichen)
 *   Körper      {"t":"q","act":"user.get","ts":<Unix>,"n":"<32 Hex = 128 Bit>", …Parameter}   – ts und n stehen IM signierten Körper
 *   Antwort     {"t":"r","n":"<n der Anfrage>","ts":<Unix>,"act":"<act>","ok":true|false, …}  mit eigener X-GN-Sig/X-GN-Kid:
 *               an die Anfrage gebunden (n, act, ts), damit sich ein altes {ok:true} nie wiederverwenden lässt. Der Client verwirft jede Antwort
 *               ohne gültige Signatur, mit fremdem n/act/kid oder zu altem ts – und behandelt das als „nicht erlaubt“ (fail closed).
 * Schlüssel: gemeinsames Geheimnis (≥ 43 Zeichen base64url = 32 Byte Zufall) → HKDF-SHA256 (RFC 5869, Salz leer, Länge 32) mit ZWEI Kontexten:
 *   „ghostsozials-to-site-v1“  signiert alles, was GhostSocials sendet (Anfragen an die Webseite, Antworten auf Webseiten-Anfragen)
 *   „site-to-ghostsozials-v1“  signiert alles, was die Webseite sendet (Antworten von sozapi.php, Anfragen an GhostSocials)
 *   → die Richtungen sind nie vertauschbar; ein mitgeschnittener Körper der einen Richtung ist in der anderen wertlos.
 *   Schlüsselwechsel: Kopf X-GN-Kid; zwei Geheimnisse gleichzeitig gültig (GN_SOZAPI_KID/SECRET und …_PREV), gesendet wird mit dem ersten.
 * Richtung Webseite → GhostSocials (sozapi_call / Warteschlange sozapi_outbox, Aufgabe „sozapi“): Ziel-Adresse FEST aus der Konfiguration
 *   (GN_SOZAPI_URL: https://host oder http://127.0.0.1:Port, Pfad immer /siteapi), nie aus Daten; keine Weiterleitungen, kein Proxy, kurze Zeitgrenzen.
 * Konfiguration NUR aus der Umgebung bzw. /etc/ghostnode/ghostsozials-web.env (NAME='wert', 0640 root:<Web-Benutzer>) – nie im Git, nie in der
 * Datenbank, nie im HTML, nie im Protokoll. Gleicher Wert wie GHOSTSOZIALS_SITE_SECRET auf der GhostSocials-Seite.
 * account.alias (Etappe R6b, nur synchron aus der Zentrale, nie über die Warteschlange): {sub, alias = Actor-Adresse der Webseite, op = set|remove} – GhostSocials trägt die
 *   Webseiten-Adresse als alsoKnownAs im Konto der GhostID ein (Voraussetzung für den ActivityPub-Umzug „Move“); Antwort {linked, actor, acct}.
 * Datensparsamkeit: user.get liefert nur das Konto des angefragten sub und nur, was GhostSocials braucht; 18+ nur als neutrale Wahrheitswerte
 * (gate.check area=adult → ok, reason immer „denied“ bei Nein; state.get adult_off); Verified-18+-Rolle und -Status tauchen nirgends auf.
 */
require_once __DIR__ . '/../core/accounts.php';
require_once __DIR__ . '/../core/security.php';
require_once __DIR__ . '/../core/format.php';

const SOZAPI_VERSION = 1;
const SOZAPI_WINDOW = 120;            // ± Sekunden
const SOZAPI_MAX_BODY = 65536;
const SOZAPI_NONCE_TTL = 600;
const SOZAPI_CTX_TO_SITE = 'ghostsozials-to-site-v1';
const SOZAPI_CTX_TO_SOZ = 'site-to-ghostsozials-v1';
const SOZAPI_ENV_FILE = '/etc/ghostnode/ghostsozials-web.env';
const SOZAPI_GATE_TTL = 15;
/** Aufrufe von GhostSocials (feste Liste) */
const SOZAPI_ACTS_IN = ['user.get', 'gate.check', 'state.get', 'perm.check', 'audit.write', 'club.list', 'club.events', 'report.adult'];
/** Aufrufe an GhostSocials (feste Liste) */
const SOZAPI_ACTS_OUT = ['user.changed', 'state.changed', 'club.sync', 'ping', 'account.alias', 'peer.list', 'peer.report', 'peer.drop', 'peer.release', 'peer.authority'];   // peer.*: nur sofort aus inc/modules/gwfeed.php bzw. gwfmod.php, nie über diese Warteschlange
/** Bereiche für gate.check (fest; 'adult' = der EINE 18+-Einhängepunkt, 'internal_peers' = vorgesehener, noch leerer Haken) */
const SOZAPI_AREAS = ['access', 'write', 'moderate', 'admin', 'adult', 'internal_peers'];
/** Rechte, die user.get ausgibt (sonst nichts) */
const SOZAPI_PERMS_OUT = ['social.access', 'social.moderate', 'federation.moderate'];
/** Rechte, die perm.check prüft (sonst „unknown_perm“) */
const SOZAPI_PERMS_CHECK = ['social.access', 'social.moderate', 'federation.moderate', 'system.manage'];
/** Moderations-/Admin-Rechte wirken nur mit eingerichteter 2FA (Regel der Webseite: Zentrale-Rechte nur mit 2FA) */
const SOZAPI_PERMS_2FA = ['social.moderate', 'federation.moderate', 'system.manage'];
const SOZAPI_FIELDS_USER = ['active', 'ban', 'name', 'roles', 'perms', '2fa', 'deleted', 'sessions'];
const SOZAPI_FIELDS_STATE = ['panic', 'maintenance', 'lever'];
const SOZAPI_AUDIT_RATE_SUB = 60;     // audit.write je Konto und Minute
const SOZAPI_AUDIT_RATE_ALL = 600;    // … insgesamt je Minute
const SOZAPI_REPORT_RATE = 300;       // report.adult insgesamt je Minute
const SOZAPI_FAIL_RATE = 30;          // abgelehnte Anfragen je IP und Minute, danach 429
const SOZAPI_OUT_GIVE_UP = 3 * 86400;

final class SozapiError extends RuntimeException {
    public string $err;
    public function __construct(string $err, int $http = 400) { parent::__construct($err, $http); $this->err = $err; }
}

// ---------------------------------------------------------------- Konfiguration + Schlüssel

/**
 * ['url' => …, 'keys' => [kid => Geheimnis, …], 'kid' => aktive Kennung, 'prev' => alte Kennung|''] – ungültige/fehlende Werte → leer (nicht eingerichtet).
 * $fresh = true liest Umgebung/Datei neu (Tests, Admin-Anzeige).
 */
function sozapi_cfg(bool $fresh = false): array {
    static $c = null;
    if ($c !== null && !$fresh) return $c;
    $v = [];
    foreach (['GN_SOZAPI_URL', 'GN_SOZAPI_KID', 'GN_SOZAPI_SECRET', 'GN_SOZAPI_KID_PREV', 'GN_SOZAPI_SECRET_PREV'] as $n) $v[$n] = (string)getenv($n);
    $f = (string)(getenv('GN_SOZAPI_ENV') ?: SOZAPI_ENV_FILE);
    if ($v['GN_SOZAPI_SECRET'] === '' && @is_readable($f)) {
        foreach ((array)@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {   // Format des Root-Scripts: NAME='wert' – wird gelesen, nie ausgeführt
            if (preg_match("/^(GN_SOZAPI_(?:URL|KID|SECRET|KID_PREV|SECRET_PREV))='([^']*)'$/", (string)$line, $m)) $v[$m[1]] = $m[2];
        }
    }
    // ≥ 43 Zeichen base64url und mindestens 16 verschiedene Zeichen (fängt Platzhalter wie „CHANGE_ME…“ oder „aaaa…“ ab; Zufall hat im Mittel ~31)
    $sec = fn(string $s) => preg_match('/^[A-Za-z0-9_-]{43,256}$/D', $s) && count(array_unique(str_split($s))) >= 16 ? $s : '';
    $kidOk = fn(string $k) => preg_match('/^[A-Za-z0-9_-]{1,16}$/', $k) ? $k : '';
    $kid = $kidOk($v['GN_SOZAPI_KID'] !== '' ? $v['GN_SOZAPI_KID'] : 'k1');
    $keys = []; $prev = '';
    if ($kid !== '' && $sec($v['GN_SOZAPI_SECRET']) !== '') $keys[$kid] = $v['GN_SOZAPI_SECRET'];
    $pk = $kidOk($v['GN_SOZAPI_KID_PREV']);
    if ($keys && $pk !== '' && $pk !== $kid && $sec($v['GN_SOZAPI_SECRET_PREV']) !== '' && !hash_equals($v['GN_SOZAPI_SECRET'], $v['GN_SOZAPI_SECRET_PREV'])) { $keys[$pk] = $v['GN_SOZAPI_SECRET_PREV']; $prev = $pk; }
    return $c = ['url' => sozapi_url_clean($v['GN_SOZAPI_URL']), 'keys' => $keys, 'kid' => $keys ? $kid : '', 'prev' => $prev];
}
/** Ziel-Adresse: nur https://host[:port] oder http://127.0.0.1|[::1]:Port (eigener Server), kein Pfad/Query/Login-Teil – sonst '' */
function sozapi_url_clean(string $u): string {
    $u = rtrim(trim($u), '/');
    if (strlen($u) > 200) return '';
    if (preg_match('#^https://([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}(:[0-9]{2,5})?$#D', $u)) return $u;
    if (preg_match('#^http://(127\.0\.0\.1|\[::1\]):[0-9]{2,5}$#D', $u)) return $u;
    return '';
}
/** Schnittstelle eingerichtet (Schlüssel vorhanden)? Für den Empfang genügt der Schlüssel; für das Senden braucht es zusätzlich die Ziel-Adresse. */
function sozapi_configured(): bool { return sozapi_cfg()['kid'] !== ''; }
function sozapi_enabled(): bool { $c = sozapi_cfg(); return $c['kid'] !== '' && $c['url'] !== ''; }

/** HKDF-SHA256 (RFC 5869), Salz leer (= HashLen Nullen), Länge 32; $dir = SOZAPI_CTX_TO_SITE | SOZAPI_CTX_TO_SOZ */
function sozapi_key(string $secret, string $dir): string { return hash_hkdf('sha256', $secret, 32, $dir, ''); }
function sozapi_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function sozapi_sign(string $raw, string $key): string { return sozapi_b64(hash_hmac('sha256', $raw, $key, true)); }
function sozapi_sig_ok(string $raw, string $sig, string $key): bool { return preg_match('/^[A-Za-z0-9_-]{43}$/D', $sig) === 1 && hash_equals(sozapi_sign($raw, $key), $sig); }
function sozapi_json(array $a): string { return json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}'; }

// ---------------------------------------------------------------- Tabellen (additiv, idempotent, SQLite + MySQL; beim ersten Gebrauch)

function sozapi_schema(): void {
    static $done = false;
    if ($done) return;
    if (setting('sozapi_schema', '0') === '6') { $done = true; return; }   // wie oauth_schema: nicht bei jedem Aufruf die Tabellenliste lesen
    $db = site_db();
    $have = db_tables($db);
    // Haken laufen teils in offenen Transaktionen (Rollen-Sammelaktion): CREATE TABLE würde dort auf MySQL/MariaDB still committen → dann nicht anlegen
    // (der Haken fängt die Ausnahme, die Aufgabe „sozapi“ legt die Tabellen beim nächsten Lauf an, der Abgleich holt die Meldung nach)
    if (array_diff(['sozapi_nonce', 'sozapi_rate', 'sozapi_outbox', 'sozapi_fp', 'sozapi_adult_reports'], $have) && $db->inTransaction()) throw new RuntimeException('sozapi: Tabellen fehlen (offene Transaktion)');
    if (!in_array('sozapi_nonce', $have, true)) {
        $db->exec('CREATE TABLE IF NOT EXISTS sozapi_nonce (n TEXT PRIMARY KEY, exp INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sozapi_nonce_exp ON sozapi_nonce(exp)');   // Aufräumen ohne Durchsuchen der ganzen Tabelle
    }
    if (!in_array('sozapi_rate', $have, true)) $db->exec('CREATE TABLE IF NOT EXISTS sozapi_rate (k TEXT PRIMARY KEY, win INTEGER NOT NULL DEFAULT 0, cnt INTEGER NOT NULL DEFAULT 0)');
    if (!in_array('sozapi_outbox', $have, true)) {
        $db->exec("CREATE TABLE IF NOT EXISTS sozapi_outbox (
            id INTEGER PRIMARY KEY AUTOINCREMENT, act TEXT NOT NULL DEFAULT '', dedupe TEXT NOT NULL DEFAULT '', payload TEXT NOT NULL DEFAULT '',
            created INTEGER NOT NULL DEFAULT 0, next_try INTEGER NOT NULL DEFAULT 0, tries INTEGER NOT NULL DEFAULT 0, done INTEGER NOT NULL DEFAULT 0, err TEXT NOT NULL DEFAULT '')");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sozapi_outbox_open ON sozapi_outbox(done, next_try)');
    }
    if (!in_array('sozapi_fp', $have, true)) $db->exec("CREATE TABLE IF NOT EXISTS sozapi_fp (uid INTEGER PRIMARY KEY, fp TEXT NOT NULL DEFAULT '', ts INTEGER NOT NULL DEFAULT 0)");
    // R5d: gemeldete Meldungen mit 18+-markierten Beiträgen – NUR Nummer + Anzahl + Zeiten, nie Inhalt oder Konten
    if (!in_array('sozapi_adult_reports', $have, true)) $db->exec('CREATE TABLE IF NOT EXISTS sozapi_adult_reports (rid INTEGER PRIMARY KEY, cnt INTEGER NOT NULL DEFAULT 0, first_ts INTEGER NOT NULL DEFAULT 0, last_ts INTEGER NOT NULL DEFAULT 0, urgent INTEGER NOT NULL DEFAULT 0, urgent_ts INTEGER NOT NULL DEFAULT 0, done INTEGER NOT NULL DEFAULT 0, state_ts INTEGER NOT NULL DEFAULT 0)');
    // Stand 5: „dringend“ (urgent, urgent_ts = seit wann), „erledigt“ (done) und Zeit der Anfrage, von der dieser Stand stammt (state_ts), für schon vorhandene Tabellen
    $cols = db_columns($db, 'sozapi_adult_reports');
    foreach (['urgent', 'urgent_ts', 'done', 'state_ts'] as $c) {
        if (in_array($c, $cols, true)) continue;
        if ($db->inTransaction()) return;   // ALTER TABLE würde auf MySQL/MariaDB still committen; die Haken brauchen die Spalte nicht – beim nächsten Aufruf
        try { $db->exec("ALTER TABLE sozapi_adult_reports ADD COLUMN $c INTEGER NOT NULL DEFAULT 0"); }
        catch (Throwable $e) { if (!in_array($c, db_columns($db, 'sozapi_adult_reports'), true)) throw $e; }   // gleichzeitiger Aufruf war schneller
    }
    // Stand 6: target_sub = GhostID der gemeldeten Person, falls GhostSocials sie nennt – nur, um ihr den Eintrag nicht zu zeigen
    if (!in_array('target_sub', $cols, true)) {
        if ($db->inTransaction()) return;
        try { $db->exec("ALTER TABLE sozapi_adult_reports ADD COLUMN target_sub TEXT NOT NULL DEFAULT ''"); }
        catch (Throwable $e) { if (!in_array('target_sub', db_columns($db, 'sozapi_adult_reports'), true)) throw $e; }
    }
    if (!$db->inTransaction()) set_setting('sozapi_schema', '6');
    $done = true;
}

/** Einmal-Nummer: atomar über den eindeutigen Schlüssel; true = neu. Eine benutzte Nummer wird nie wieder angenommen (auch nicht nach Ablauf). */
function sozapi_nonce_new(string $n, int $now): bool {
    sozapi_schema();
    $db = site_db();
    if (random_int(1, 50) === 1) $db->prepare('DELETE FROM sozapi_nonce WHERE exp < ?')->execute([$now - SOZAPI_WINDOW]);   // älter als Fenster + TTL: Zeitstempelprüfung lehnt sie ohnehin ab
    $st = $db->prepare('INSERT OR IGNORE INTO sozapi_nonce (n, exp) VALUES (?, ?)');
    $st->execute([$n, $now + SOZAPI_NONCE_TTL]);
    return $st->rowCount() > 0;
}
/**
 * Festes Fenster je Schlüssel; true = noch erlaubt (zählt den Aufruf mit). Spalte win = BEGINN des Fensters als Unix-Zeit (nicht die Fensternummer),
 * damit Fenster verschiedener Länge (60/300/600 s) beim Aufräumen vergleichbar sind.
 */
function sozapi_rate_hit(string $k, int $win, int $max, int $now): bool {
    sozapi_schema();
    $db = site_db(); $k = substr($k, 0, 120); $slot = intdiv($now, $win) * $win;
    $up = $db->prepare('UPDATE sozapi_rate SET cnt = cnt + 1 WHERE k = ? AND win = ?'); $up->execute([$k, $slot]);
    if ($up->rowCount() === 0) {
        $in = $db->prepare('INSERT OR IGNORE INTO sozapi_rate (k, win, cnt) VALUES (?, ?, 1)'); $in->execute([$k, $slot]);
        if ($in->rowCount() === 0) { $db->prepare('UPDATE sozapi_rate SET win = ?, cnt = 1 WHERE k = ? AND win <> ?')->execute([$slot, $k, $slot]); return true; }
        if (random_int(1, 100) === 1) $db->prepare('DELETE FROM sozapi_rate WHERE win < ?')->execute([$now - 3600]);   // längstes Fenster 600 s
        return true;
    }
    $c = $db->prepare('SELECT cnt FROM sozapi_rate WHERE k = ?'); $c->execute([$k]); $n = (int)$c->fetchColumn(); $c->closeCursor();
    return $n <= $max;
}
/** Wie sozapi_rate_hit, zählt aber nicht (nur prüfen) */
function sozapi_rate_over(string $k, int $win, int $max, int $now): bool {
    sozapi_schema();
    $st = site_db()->prepare('SELECT cnt FROM sozapi_rate WHERE k = ? AND win = ?'); $st->execute([substr($k, 0, 120), intdiv($now, $win) * $win]);
    $n = $st->fetchColumn(); $st->closeCursor();
    return $n !== false && (int)$n >= $max;
}

// ---------------------------------------------------------------- Empfang: GhostSocials → Webseite

/**
 * Anfrage prüfen und ausführen. Rückgabe [HTTP-Code, Antwort-Körper (fertiger JSON-Text), Schlüssel-Kennung für X-GN-Kid oder ''].
 * Nicht angemeldete Fehler (Schlüssel/Signatur/Größe) antworten OHNE Signatur und ohne Einzelheiten; nach gültiger Signatur ist jede Antwort signiert.
 * $now und $ip nur für Tests.
 */
function sozapi_handle(string $method, string $raw, string $sig, string $kid, ?int $now = null, ?string $ip = null): array {
    $now = $now ?? time();
    $ip = $ip ?? client_ip();
    $plain = fn(int $code, string $err) => [$code, sozapi_json(['ok' => false, 'error' => $err]), '', ''];
    try {
        $cfg = sozapi_cfg();
        if ($cfg['kid'] === '') return $plain(503, 'not_configured');
        if ($method !== 'POST') return $plain(405, 'method');
        $ipk = 'f:' . substr(hash('sha256', $ip), 0, 24);
        // Bremse nur für FALSCHE Anfragen: eine gültige Signatur wird nie gebremst – sonst könnte jeder, der dieselbe Absender-IP hat
        // (Loopback, gemeinsamer Proxy/NAT), mit 30 Fehlversuchen GhostSocials aussperren (dort gilt dann fail closed). HMAC ist billig.
        $fail = function (string $why) use ($ipk, $now, $plain, $ip) {
            if (sozapi_rate_over($ipk, 60, SOZAPI_FAIL_RATE, $now)) return $plain(429, 'rate_limited');
            sozapi_rate_hit($ipk, 60, SOZAPI_FAIL_RATE, $now);
            if (sozapi_rate_hit('fl:' . substr(hash('sha256', $ip), 0, 24), 300, 1, $now)) {   // höchstens ein Protokolleintrag je IP und 5 min
                try { audit('GhostSocials-API: Anfrage abgelehnt', $why, 'security', ['id' => null, 'username' => 'sozapi']); } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
            }
            return $plain(401, 'bad_auth');
        };
        if ($raw === '' || strlen($raw) > SOZAPI_MAX_BODY) return $plain(strlen($raw) > SOZAPI_MAX_BODY ? 413 : 400, 'bad_request');
        if (!isset($cfg['keys'][$kid])) return $fail('unbekannte Schlüssel-Kennung');
        $key = sozapi_key($cfg['keys'][$kid], SOZAPI_CTX_TO_SITE);
        if (!sozapi_sig_ok($raw, $sig, $key)) return $fail('Signatur falsch');
        // ab hier ist der Absender echt: alle Antworten signiert
        $out = sozapi_key($cfg['keys'][$kid], SOZAPI_CTX_TO_SOZ);
        $in = json_decode($raw, true, 8);
        $n = is_array($in) && is_string($in['n'] ?? null) && preg_match('/^[0-9a-f]{32}$/D', $in['n']) ? $in['n'] : '';
        $act = is_array($in) && is_string($in['act'] ?? null) && strlen($in['act']) <= 32 ? $in['act'] : '';
        $reply = function (int $code, array $data) use ($out, $kid, $n, $act, $now): array {
            $d = ['t' => 'r', 'n' => $n, 'ts' => $now, 'act' => $act] + $data;   // feste Felder zuerst und nie überschreibbar
            $raw = sozapi_json($d);
            return [$code, $raw, $kid, sozapi_sign($raw, $out)];
        };
        if ($n === '') return $plain(400, 'bad_request');
        if (($in['t'] ?? '') !== 'q') return $reply(400, ['ok' => false, 'error' => 'bad_request']);
        if (!is_int($in['ts'] ?? null) || abs($now - $in['ts']) > SOZAPI_WINDOW) return $reply(403, ['ok' => false, 'error' => 'stale']);
        if (!sozapi_nonce_new($n, $now)) return $reply(403, ['ok' => false, 'error' => 'replay']);
        if (!in_array($act, SOZAPI_ACTS_IN, true)) return $reply(400, ['ok' => false, 'error' => 'unknown_act']);
        try {
            $data = sozapi_dispatch($act, $in, $now);
            if ((int)setting('sozapi_last_in', '0') < $now - 30) { set_setting('sozapi_last_in', (string)$now); set_setting('sozapi_last_in_kid', $kid); }
            return $reply(200, array_merge(['ok' => true], $data));   // gate/perm liefern ihr eigenes ok (Ablehnung = ok false, ohne error)
        } catch (SozapiError $e) {
            return $reply((int)$e->getCode() ?: 400, ['ok' => false, 'error' => $e->err]);
        } catch (Throwable $e) {
            error_log('sozapi: ' . $act . ' – ' . get_class($e) . ' ' . substr(preg_replace('/[^\x20-\x7e]/', '?', $e->getMessage()), 0, 200));
            return $reply(500, ['ok' => false, 'error' => 'internal']);
        }
    } catch (Throwable $e) {
        error_log('sozapi: ' . get_class($e) . ' ' . substr(preg_replace('/[^\x20-\x7e]/', '?', $e->getMessage()), 0, 200));
        return $plain(500, 'internal');
    }
}

function sozapi_endpoint(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $raw = (string)file_get_contents('php://input', false, null, 0, SOZAPI_MAX_BODY + 1);
    $r = sozapi_handle((string)($_SERVER['REQUEST_METHOD'] ?? ''), $raw, (string)($_SERVER['HTTP_X_GN_SIG'] ?? ''), (string)($_SERVER['HTTP_X_GN_KID'] ?? ''));
    http_response_code($r[0]);
    if (($r[2] ?? '') !== '') { header('X-GN-Kid: ' . $r[2]); header('X-GN-Sig: ' . $r[3]); }
    echo $r[1];
}

/** sub: positive Ganzzahl als Text (GhostID-Nummer) */
function sozapi_sub(array $in, bool $required = true): int {
    $s = $in['sub'] ?? null;
    if ($s === null || $s === '') { if ($required) throw new SozapiError('bad_sub'); return 0; }
    if (!is_string($s) || !preg_match('/^[1-9][0-9]{0,9}$/D', $s)) throw new SozapiError('bad_sub');
    return (int)$s;
}

function sozapi_dispatch(string $act, array $in, int $now): array {
    switch ($act) {
        case 'user.get':
            return sozapi_user_get(sozapi_sub($in));
        case 'gate.check':
            $area = $in['area'] ?? null;
            if (!is_string($area) || !in_array($area, SOZAPI_AREAS, true)) throw new SozapiError('bad_area');
            return sozapi_gate(sozapi_sub($in), $area, $now);
        case 'state.get':
            return sozapi_state();
        case 'perm.check':
            $perm = $in['perm'] ?? null;
            if (!is_string($perm) || !in_array($perm, SOZAPI_PERMS_CHECK, true)) throw new SozapiError('unknown_perm');
            return ['ok' => sozapi_perm_ok(sozapi_sub($in), $perm)];
        case 'audit.write':
            return sozapi_audit_write($in, $now);
        case 'report.adult':
            return sozapi_report_adult($in, $now);
        case 'club.list':
        case 'club.events':
            require_once __DIR__ . '/clubs.php';   // lädt clubfedi.php; nur öffentliche, gelistete Clubs mit „im Fediverse“, nie 18+ / Mitglieder
            return $act === 'club.list' ? cfd_list($in) : cfd_events($in);
    }
    throw new SozapiError('unknown_act');
}

// ---------------------------------------------------------------- Konto-Stand (Datensparsamkeit: nur das nötige Feld je Zweck)

function sozapi_banned(int $uid): bool {
    try { require_once __DIR__ . '/bans.php'; return ban_user_banned($uid); } catch (Throwable $e) { error_log('sozapi: Bann-Prüfung – ' . $e->getMessage()); return true; }   // fail closed
}
/**
 * Stand eines Kontos: ['u' => geladenes Konto|null, 'active' => bool, 'banned' => bool, 'tfa' => bool, 'perms' => [ausgegebene Rechte]].
 * active = Konto aktiv, nicht abgelaufen, nicht gebannt. Rechte nur bei aktivem Konto; Moderations-Rechte nur mit eingerichteter 2FA.
 */
function sozapi_user_snapshot(int $uid): array {
    $u = user_load($uid);
    if (!$u) return ['u' => null, 'active' => false, 'banned' => false, 'tfa' => false, 'perms' => []];
    $banned = sozapi_banned($uid);
    $active = (int)($u['active'] ?? 0) === 1 && !user_expired($u) && !$banned;
    $tfa = user_has_2fa($u);
    $perms = [];
    if ($active) {
        foreach (SOZAPI_PERMS_OUT as $p) {
            if (!in_array($p, (array)$u['permissions'], true)) continue;
            if (in_array($p, SOZAPI_PERMS_2FA, true) && !$tfa) continue;
            $perms[] = $p;
        }
    }
    return ['u' => $u, 'active' => $active, 'banned' => $banned, 'tfa' => $tfa, 'perms' => $perms];
}
/**
 * Stufe wie die Mastodon-Rollen der Webseite (inc/modules/mstdn.php): owner | admin | moderator | '' – nie ohne 2FA, nie ohne social.access.
 * RootAdmin (Server-Liste, roles_is_superuser) = „admin“ (HAUPTREGEL RootAdmin: keine Limits; Schutz bleibt der Login mit 2FA).
 */
function sozapi_level(array $s): string {
    if (!$s['u'] || !$s['active'] || !$s['tfa'] || !in_array('social.access', $s['perms'], true)) return '';
    try {
        require_once __DIR__ . '/mstdn.php';
        $oid = auth_owner_id();
        $lv = mstdn_level($s['u'], $oid > 0 ? $oid : null);
        if ($lv === 'owner' || mstdn_age_status((int)$s['u']['id']) === 'minor') return $lv;
        return roles_is_superuser($s['u']) ? 'admin' : $lv;
    } catch (Throwable $e) { return ''; }
}
function sozapi_clean_text(string $s, int $max): string {
    return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $s) ?? ''), 0, $max);
}
function sozapi_person_ids(int $uid): array {
    require_once __DIR__ . '/gwfeed.php';
    return array_values(array_map('strval', gwf_person_uids($uid)));
}
function sozapi_user_get(int $uid): array {
    $s = sozapi_user_snapshot($uid);
    $u = $s['u'];
    if (!$u) {   // „deleted“ startet dort die 30-Tage-Löschung; ist das Mitlöschen über Aufträge an, heißt es nur „kein Zugang“ (= Sperre)
        require_once __DIR__ . '/konto_dienste.php';
        kdl_sozial_nachtragen($uid);
        return ['found' => false, 'deleted' => kdl_sozial_art($uid) !== 'sperre', 'active' => false, 'banned' => false];
    }
    // Datensparsamkeit: Konten, die mit GhostSocials nichts zu tun haben (kein social.access, nie abgeglichen), nur als „vorhanden, kein Zugang“ –
    // ohne Name, Anzeige, Rollen, Sprache, 2FA-Stand (kein Auslesen aller Webseiten-Konten über das gemeinsame Geheimnis)
    if (!sozapi_relevant($uid)) return ['found' => true, 'deleted' => false, 'active' => $s['active'], 'banned' => $s['banned'], 'perms' => []];
    $roles = [];
    foreach (array_slice(roles_public_badges((array)$u['roles']), 0, 10) as $r) $roles[] = sozapi_clean_text((string)$r['name'], 40);
    $loc = user_pref($uid, 'lang', 'de');
    return ['found' => true, 'deleted' => false, 'active' => $s['active'], 'banned' => $s['banned'],
        'username' => sozapi_clean_text((string)$u['username'], 64), 'display' => sozapi_clean_text((string)(($u['display_name'] ?? '') !== '' ? $u['display_name'] : $u['username']), 64),
        'locale' => preg_match('/^[a-z]{2}$/D', $loc) ? $loc : 'de', 'roles' => $roles, 'perms' => $s['perms'], 'level' => sozapi_level($s), 'twofa_ok' => $s['tfa'],
        'root' => roles_is_real_owner($u) || roles_is_superuser($u),   // Besitzerin/RootAdmin: von „eigenen Fällen“ ausgenommen
        'ids' => sozapi_person_ids($uid)];   // zusammengehörige GhostIDs derselben Person (nur die Nummern)
}
function sozapi_maintenance(): bool { return setting('maintenance', '0') === '1' && (!function_exists('maintenance_window_active') || maintenance_window_active()); }
function sozapi_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }
function sozapi_lever(): int { try { require_once __DIR__ . '/hebel18.php'; return hb18_stage(); } catch (Throwable $e) { return 1; } }   // fail closed: Stufe 1
/** Globaler Zustand: nur Wahrheitswerte. adult_off = Not-Aus ODER 18+-Sperre Stufe 1 („nur Team“) – für den allgemeinen Bereich zählt beides als „18+ aus“. */
function sozapi_state(): array {
    return ['maintenance' => sozapi_maintenance(), 'panic' => sozapi_panic(), 'adult_off' => sozapi_panic() || sozapi_lever() === 1, 'version' => SOZAPI_VERSION];
}
/** darf GhostSocials nutzen? → '' oder Grund (banned | inactive | no_access | age | unknown) */
function sozapi_access_reason(array $s): string {
    if (!$s['u']) return 'unknown';
    if ($s['banned']) return 'banned';
    if (!$s['active']) return 'inactive';
    if (!in_array('social.access', (array)$s['u']['permissions'], true)) return 'no_access';
    try { require_once __DIR__ . '/mstdn.php'; if (mstdn_age_status((int)$s['u']['id']) === 'minor') return 'age'; } catch (Throwable $e) { return 'unknown'; }
    return '';
}
function sozapi_perm_ok(int $uid, string $perm): bool {
    $s = sozapi_user_snapshot($uid);
    if (!$s['u'] || !$s['active']) return false;
    if (in_array($perm, SOZAPI_PERMS_2FA, true) && !$s['tfa']) return false;
    return in_array($perm, (array)$s['u']['permissions'], true);
}
/** Tor je Bereich (PLAN §9): {ok, reason, ttl}. Bei 'adult' ist jede Ablehnung nach bestandenem Zugang nur „denied“ (keine Auskunft über 18+-Stand). */
function sozapi_gate(int $uid, string $area, int $now): array {
    $deny = fn(string $r) => ['ok' => false, 'reason' => $r, 'ttl' => SOZAPI_GATE_TTL];
    $s = sozapi_user_snapshot($uid);
    $why = sozapi_access_reason($s);
    if ($why !== '') return $deny($why);
    $u = $s['u'];
    switch ($area) {
        case 'access':
            break;
        case 'write':
            if (sozapi_maintenance() && !roles_is_superuser($u)) return $deny('maintenance');
            break;
        case 'moderate':
            if (!array_intersect(['social.moderate', 'federation.moderate'], $s['perms'])) return $deny($s['tfa'] ? 'forbidden' : 'twofa');
            break;
        case 'admin':
            if (!in_array('system.manage', (array)$u['permissions'], true)) return $deny('forbidden');
            if (!$s['tfa']) return $deny('twofa');
            break;
        case 'adult':
            $ok = false;
            try { require_once __DIR__ . '/age18acc.php'; $ok = v18_allowed($u) === true; } catch (Throwable $e) { $ok = false; }
            // 18+-Protokoll: je Konto und Ergebnis höchstens einmal in 10 min (kein Fluten; Inhalt nur „Tor-Entscheidung“, nie Gründe)
            try { if (sozapi_rate_hit('ga:' . $uid . ':' . ($ok ? 1 : 0), 600, 1, $now)) { require_once __DIR__ . '/../core/logs.php'; log_record_nsfw('GhostSocials: 18+-Tor', ['actor_id' => $uid, 'actor' => (string)$u['username'], 'detail' => $ok ? 'ja' : 'nein', 'level' => 'info'], false); } } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
            return $ok ? ['ok' => true, 'reason' => '', 'ttl' => SOZAPI_GATE_TTL] : $deny('denied');
        case 'internal_peers':
            return $deny('not_available');   // vorgesehener Haken, noch leer
    }
    return ['ok' => true, 'reason' => '', 'ttl' => SOZAPI_GATE_TTL];
}
/**
 * audit.write: Eintrag im Protokoll der Webseite (Moderation, Rollen, Sperren, Tor-Entscheidungen von GhostSocials). Aktion = fester Code
 * (a–z, 0–9, . _ : -, ≤ 64), Ziel ≤ 120 Zeichen, meta ≤ 12 Felder mit einfachen Werten (≤ 400 Zeichen als JSON). Begrenzt: 60/min je Konto, 600/min gesamt.
 */
function sozapi_audit_write(array $in, int $now): array {
    $uid = sozapi_sub($in, false);
    $action = $in['action'] ?? null;
    if (!is_string($action) || !preg_match('/^[a-z][a-z0-9_.:-]{1,63}$/D', $action)) throw new SozapiError('bad_action');
    $target = $in['target'] ?? '';
    if (!is_string($target)) throw new SozapiError('bad_target');
    $meta = $in['meta'] ?? [];
    if (!is_array($meta) || count($meta) > 12) throw new SozapiError('bad_meta');
    $clean = [];
    foreach ($meta as $k => $v) {
        if (!is_string($k) || !preg_match('/^[a-z][a-z0-9_]{0,23}$/D', $k) || !(is_scalar($v) || $v === null)) throw new SozapiError('bad_meta');
        $clean[$k] = is_string($v) ? sozapi_clean_text($v, 100) : $v;
    }
    $level = $in['level'] ?? 'info';
    if (!is_string($level) || !in_array($level, ['info', 'warn', 'security'], true)) throw new SozapiError('bad_level');
    if (!sozapi_rate_hit('au:all', 60, SOZAPI_AUDIT_RATE_ALL, $now) || !sozapi_rate_hit('au:' . $uid, 60, SOZAPI_AUDIT_RATE_SUB, $now)) throw new SozapiError('rate_limited', 429);
    $name = 'GhostSocials';
    if ($uid > 0) { $st = site_db()->prepare('SELECT username FROM users WHERE id = ?'); $st->execute([$uid]); $n = $st->fetchColumn(); $st->closeCursor(); if ($n !== false) $name = (string)$n; else $uid = 0; }
    $detail = sozapi_clean_text((string)$target, 120);
    $mj = $clean ? sozapi_json($clean) : '';
    if (strlen($mj) > 400) throw new SozapiError('bad_meta');
    $act = 'GhostSocials: ' . $action;
    $dt = mb_substr($detail . ($mj !== '' ? ' ' . $mj : ''), 0, 500);
    $db = site_db();
    $db->prepare('INSERT INTO audit_log (user_id, username, action, detail, level, ip, agent) VALUES (?, ?, ?, ?, ?, ?, ?)')
       ->execute([$uid > 0 ? $uid : null, $name, mb_substr($act, 0, 120), $dt, $level, client_ip(), 'sozapi']);
    $id = (int)$db->lastInsertId();
    try { require_once __DIR__ . '/../core/logs.php'; log_from_audit($act, $dt, $level, ['id' => $uid > 0 ? $uid : null, 'username' => $name]); } catch (Throwable $e) { /* nie stoppen */ }
    return ['id' => $id];
}

/**
 * report.adult (R5d): GhostSocials meldet „Meldung <rid> enthält <cnt> 18+-markierte Beiträge“ – nie Inhalt oder Text.
 * Streng (fail closed): außer t/act/ts/n genau rid und cnt sowie wahlweise urg und done (je 0 oder 1), alles echte JSON-Ganzzahlen (kein Text, keine
 * Kommazahl, kein bool), und wahlweise sub (GhostID der gemeldeten Person als Ziffern-Text; fehlt sie, bleibt der Stand). urg 1 = GhostSocials hat selbst wegen eines Verdachts gemeldet; „dringend“ geht nie wieder verloren. done 1 = dort erledigt
 * (dann ist cnt 0 erlaubt), done 0 = wieder offen, ohne Feld bleibt der Stand. Eine Zeile je rid (Wiederholung aktualisiert Anzahl + Zeit).
 * Verspätet ausgeführte Aufrufe (z. B. dort schon als Zeitüberschreitung gewertet) ändern „done“ nicht mehr: es gilt die jüngste signierte Zeit ts.
 * Wird eine Meldung erstmals offen und dringend – oder eine erledigte mit urg 1 + done 0 wieder –: 18+-Protokoll + neutraler Hinweis an die
 * 18+-Moderation (gwf_urgent, sonst Aufgabe „teamhinweis“). Protokoll nur im 18+-Protokoll (maskiert), das allgemeine Audit-Log bekommt nur „🔞 ***“.
 * Gezeigt wird die Liste nur mit wirksamem 🔞 18+-Moderator (sozapi_adult_reports_list, Karte in inc/admin/sozapi_card.php).
 */
function sozapi_report_adult(array $in, int $now): array {
    if (array_diff(array_keys($in), ['t', 'act', 'ts', 'n', 'rid', 'cnt', 'urg', 'done', 'sub'])) throw new SozapiError('bad_payload');
    $target = $in['sub'] ?? null;
    if (array_key_exists('sub', $in) && (!is_string($target) || !preg_match('/^[1-9][0-9]{0,9}$/D', $target))) throw new SozapiError('bad_payload');
    $rid = $in['rid'] ?? null; $cnt = $in['cnt'] ?? null; $urg = array_key_exists('urg', $in) ? $in['urg'] : 0;
    $done = array_key_exists('done', $in) ? $in['done'] : -1;   // -1 = Feld fehlt: Stand bleibt
    if (array_key_exists('done', $in) && $done !== 0 && $done !== 1) throw new SozapiError('bad_payload');
    if (!is_int($rid) || $rid < 1 || $rid > 9007199254740991 || !is_int($cnt) || $cnt < ($done === 1 ? 0 : 1) || $cnt > 100000 || ($urg !== 0 && $urg !== 1)) throw new SozapiError('bad_payload');
    if (!sozapi_rate_hit('ra:all', 60, SOZAPI_REPORT_RATE, $now)) throw new SozapiError('rate_limited', 429);
    sozapi_schema();
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO sozapi_adult_reports (rid, cnt, first_ts, last_ts) VALUES (?, ?, ?, ?)')->execute([$rid, $cnt, $now, $now]);
    $db->prepare('UPDATE sozapi_adult_reports SET cnt = ?, last_ts = ? WHERE rid = ?')->execute([$cnt, $now, $rid]);
    if ($target !== null) $db->prepare('UPDATE sozapi_adult_reports SET target_sub = ? WHERE rid = ?')->execute([$target, $rid]);
    $new = false; $ts = is_int($in['ts'] ?? null) ? $in['ts'] : $now;
    // „neu“ = wird jetzt offen + dringend (erledigt und mit done 0 zurück, oder erstmals); die Bedingung im UPDATE erkennt genau ein Aufruf
    if ($urg === 1 && $done === 0) {
        $up = $db->prepare('UPDATE sozapi_adult_reports SET urgent = 1, urgent_ts = ?, done = 0, state_ts = ? WHERE rid = ? AND done = 1 AND state_ts <= ?');
        $up->execute([$now, $ts, $rid, $ts]); $new = $up->rowCount() > 0;
    }
    if ($done !== -1) $db->prepare('UPDATE sozapi_adult_reports SET done = ?, state_ts = ? WHERE rid = ? AND state_ts <= ?')->execute([$done, $ts, $rid, $ts]);
    if ($urg === 1) {   // nur setzen, nie zurücksetzen
        $up = $db->prepare('UPDATE sozapi_adult_reports SET urgent = 1, urgent_ts = ? WHERE rid = ? AND urgent = 0'); $up->execute([$now, $rid]);
        if ($up->rowCount() > 0) { $st = $db->prepare('SELECT done FROM sozapi_adult_reports WHERE rid = ?'); $st->execute([$rid]); $new = (int)$st->fetchColumn() === 0; $st->closeCursor(); }
    }
    if (random_int(1, 50) === 1) sozapi_adult_reports_prune($now);
    require_once __DIR__ . '/age18acc.php';
    acc18_log('GhostSocials: Meldung mit 18+-Beiträgen gemeldet', ['actor' => 'GhostSocials', 'detail' => $cnt . ' markiert', 'level' => 'info', 'result' => 'ok']);
    if ($new) {
        acc18_log('Dringende Meldung eingegangen', ['actor' => 'GhostSocials', 'level' => 'warn', 'result' => 'ok']);
        try { require_once __DIR__ . '/gwfmod.php'; gwf_urgent(); }   // im Web erst nach der Antwort
        catch (Throwable $e) { error_log('sozapi: Hinweis – ' . get_class($e)); }   // die Meldung ist gespeichert, „teamhinweis“ holt nach
    }
    return ['ok' => true];
}

/** Aufräumen nach 400 Tagen ohne Nachricht – offene dringende bleiben, bis sie erledigt sind */
function sozapi_adult_reports_prune(int $now): void {
    site_db()->prepare('DELETE FROM sozapi_adult_reports WHERE last_ts < ? AND (urgent = 0 OR done = 1)')->execute([$now - 400 * 86400]);
}

/** GhostIDs, deren Einträge $viewer nicht sieht: die eigenen (auch unter anderer Kennung); Besitzerin/RootAdmin sehen alles. Ohne $viewer: nichts ausnehmen */
function sozapi_own_subs(?array $viewer): array {
    if (!$viewer) return [];
    require_once __DIR__ . '/../core/roles.php';
    if (roles_is_owner($viewer)) return [];
    require_once __DIR__ . '/gwfeed.php';
    return array_map('strval', gwf_person_uids((int)$viewer['id']));
}
/** SQL-Zusatz dazu (nur Zahlen aus gwf_person_uids) */
function sozapi_not_own(?array $viewer): string {
    $own = array_map('intval', sozapi_own_subs($viewer));
    return $own ? " AND target_sub NOT IN ('" . implode("','", $own) . "')" : '';
}

/** Zahl der offenen dringenden Meldungen aus GhostSocials, die $viewer angehen dürfen (Plakette am Tab „Meldungen“; Aufrufer prüft das Recht) */
function sozapi_urgent_open(?array $viewer = null): int {
    try {
        if (setting('sozapi_schema', '0') === '0') return 0;
        sozapi_schema();
        $st = site_db()->query('SELECT COUNT(*) FROM sozapi_adult_reports WHERE urgent = 1 AND done = 0' . sozapi_not_own($viewer));
        $n = (int)$st->fetchColumn(); $st->closeCursor();
        return $n;
    } catch (Throwable $e) { error_log('sozapi: dringend – ' . get_class($e)); return 0; }
}

/** Zeit der neuesten offenen dringenden Meldung aus GhostSocials, 0 = keine (für gwf_urgent_latest) */
function sozapi_urgent_latest(?array $viewer = null): int {
    try {
        if (setting('sozapi_schema', '0') === '0') return 0;
        sozapi_schema();
        $st = site_db()->query('SELECT MAX(urgent_ts) FROM sozapi_adult_reports WHERE urgent = 1 AND done = 0' . sozapi_not_own($viewer));
        $t = (int)$st->fetchColumn(); $st->closeCursor();
        return $t;
    } catch (Throwable $e) { error_log('sozapi: dringend – ' . get_class($e)); return 0; }
}

/** die letzten gemeldeten Meldungen (offene vor erledigten, darin dringende zuerst, dann neueste) – NUR für den wirksamen 🔞 18+-Moderator, ohne die eigenen; sonst leere Liste (fail closed, kein Fehlertext) */
function sozapi_adult_reports_list(?array $viewer, int $limit = 50): array {
    try {
        require_once __DIR__ . '/age18acc.php';
        if (!adult_mod_ok($viewer)) return [];
        sozapi_schema();
        $st = site_db()->prepare('SELECT rid, cnt, first_ts, last_ts, urgent, done FROM sozapi_adult_reports WHERE rid > 0' . sozapi_not_own($viewer) . ' ORDER BY done ASC, urgent DESC, last_ts DESC, rid DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute(); $r = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor();
        return $r ?: [];
    } catch (Throwable $e) { return []; }
}

// ---------------------------------------------------------------- Senden: Webseite → GhostSocials

final class SozapiClientError extends RuntimeException {
    public bool $transport;
    public function __construct(string $m, bool $transport = false) { parent::__construct($m); $this->transport = $transport; }
}

/**
 * Aufruf bei GhostSocials (POST <GN_SOZAPI_URL>/siteapi). Rückgabe: geprüfte Antwort (ok === true). Fehler: SozapiClientError – auch bei
 * ungültiger/fehlender Signatur, fremder Einmal-Nummer/Aktion/Kennung oder zu altem ts (dann gilt der Aufruf als gescheitert).
 * Test-Haken: $GLOBALS['sozapi_transport'] = fn(string $url, string $body, array $headers): array{0:int,1:string,2:array<string,string>}
 */
function sozapi_call(string $act, array $params = [], ?int $now = null): array {
    $cfg = sozapi_cfg();
    if ($cfg['kid'] === '' || $cfg['url'] === '') throw new SozapiClientError('GhostSocials ist nicht eingerichtet.');
    if (!in_array($act, SOZAPI_ACTS_OUT, true)) throw new SozapiClientError('Unbekannte Aktion.');
    $now = $now ?? time();
    $kid = $cfg['kid']; $secret = $cfg['keys'][$kid];
    $n = bin2hex(random_bytes(16));
    $body = sozapi_json(['t' => 'q', 'act' => $act, 'ts' => $now, 'n' => $n] + $params);
    if (strlen($body) > SOZAPI_MAX_BODY) throw new SozapiClientError('Anfrage zu groß.');
    $headers = ['Content-Type: application/json', 'Accept: application/json', 'X-GN-Kid: ' . $kid, 'X-GN-Sig: ' . sozapi_sign($body, sozapi_key($secret, SOZAPI_CTX_TO_SOZ)), 'User-Agent: GhostNode-Webseite'];
    $url = $cfg['url'] . '/siteapi';
    $t = $GLOBALS['sozapi_transport'] ?? null;
    if (is_callable($t)) [$code, $raw, $rh] = $t($url, $body, $headers);
    else [$code, $raw, $rh] = sozapi_curl($url, $body, $headers);
    if ($raw === false || $raw === null || (int)$code === 0) throw new SozapiClientError('GhostSocials ist nicht erreichbar.', true);
    $rh = array_change_key_case((array)$rh, CASE_LOWER);
    return sozapi_verify_response((string)$raw, (string)($rh['x-gn-sig'] ?? ''), (string)($rh['x-gn-kid'] ?? ''), $kid, $secret, $n, $act, (int)$code, $now);
}
/**
 * Antwort von GhostSocials auf eine Anfrage der Webseite prüfen (rein, für Testvektoren): Signatur (Richtung GhostSocials → Webseite) und Kennung gleich der
 * gesendeten, t = r, n und act der Anfrage, ts im Fenster, HTTP 200 und ok === true. Wirft SozapiClientError bei jeder Abweichung.
 */
function sozapi_verify_response(string $raw, string $sig, string $respKid, string $kid, string $secret, string $n, string $act, int $code, int $now): array {
    if ($raw === '' || strlen($raw) > SOZAPI_MAX_BODY || $respKid !== $kid || !sozapi_sig_ok($raw, $sig, sozapi_key($secret, SOZAPI_CTX_TO_SITE))) throw new SozapiClientError('Antwort von GhostSocials nicht vertrauenswürdig (Signatur/Kennung).');
    $j = json_decode($raw, true, 8);
    if (!is_array($j) || ($j['t'] ?? '') !== 'r' || !is_string($j['n'] ?? null) || !hash_equals($n, $j['n']) || ($j['act'] ?? '') !== $act) throw new SozapiClientError('Antwort von GhostSocials gehört nicht zu dieser Anfrage.');
    if (!is_int($j['ts'] ?? null) || abs($now - $j['ts']) > SOZAPI_WINDOW) throw new SozapiClientError('Antwort von GhostSocials ist zu alt oder zu neu (Uhrzeit prüfen).');
    if ($code !== 200 || ($j['ok'] ?? false) !== true) throw new SozapiClientError('GhostSocials hat abgelehnt (' . preg_replace('/[^a-z_]/', '', (string)($j['error'] ?? 'fehler')) . ').');
    return $j;
}
/** echter Transport: keine Weiterleitungen, kein Proxy, kurze Zeitgrenzen, Antwort auf 64 KB begrenzt, Zertifikatsprüfung an */
function sozapi_curl(string $url, string $body, array $headers): array {
    $rh = []; $buf = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 4, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$rh) { if (strpos($line, ':') !== false) { [$k, $v] = explode(':', $line, 2); $rh[strtolower(trim($k))] = trim($v); } return strlen($line); },
        CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf) { $buf .= $d; return strlen($buf) > SOZAPI_MAX_BODY ? 0 : strlen($d); }]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$ok === false && $buf === '' ? 0 : $code, $buf, $rh];
}

// ---------------------------------------------------------------- Warteschlange (Aufgabe „sozapi“): user.changed · state.changed · club.sync · ping

/** Aufgabe sofort fällig machen (nächster Seitenaufruf bzw. Cron-Lauf) */
function sozapi_kick(): void { try { set_setting('task_sozapi_last', '0'); } catch (Throwable $e) { /* Aufgabe läuft spätestens zur normalen Zeit */ } }

function sozapi_outgoing_ok(string $act, array $p): bool {
    switch ($act) {
        case 'user.changed': return is_string($p['sub'] ?? null) && preg_match('/^[1-9][0-9]{0,9}$/D', $p['sub']) === 1 && in_array($p['field'] ?? null, SOZAPI_FIELDS_USER, true);
        case 'state.changed': return in_array($p['field'] ?? null, SOZAPI_FIELDS_STATE, true);
        case 'club.sync': return is_int($p['club'] ?? null) && $p['club'] > 0 && in_array($p['op'] ?? null, ['upsert', 'remove'], true);
        case 'ping': return $p === [];
    }
    return false;
}
/** Auftrag einreihen (gleicher offener Auftrag mit gleichem $dedupe wird nicht doppelt eingereiht). Nur mit Konfiguration; wirft nie. */
function sozapi_enqueue(string $act, array $params, string $dedupe = '', ?int $now = null): bool {
    try {
        if (!sozapi_enabled() || !sozapi_outgoing_ok($act, $params)) return false;
        sozapi_schema();
        $now = $now ?? time();
        $db = site_db();
        if ($dedupe !== '') {
            $st = $db->prepare('SELECT id FROM sozapi_outbox WHERE done = 0 AND act = ? AND dedupe = ?'); $st->execute([$act, $dedupe]);
            $have = $st->fetchColumn(); $st->closeCursor();
            if ($have !== false) { $db->prepare('UPDATE sozapi_outbox SET next_try = 0 WHERE id = ?')->execute([(int)$have]); sozapi_kick(); return true; }
        }
        $db->prepare('INSERT INTO sozapi_outbox (act, dedupe, payload, created, next_try) VALUES (?, ?, ?, ?, 0)')->execute([$act, $dedupe, sozapi_json($params), $now]);
        sozapi_kick();
        return true;
    } catch (Throwable $e) { error_log('sozapi: einreihen – ' . $e->getMessage()); return false; }
}
/** Konto betrifft GhostSocials? (hat ein Abbild oder das Recht social.access) – so lösen unbeteiligte Konten nie Aufträge aus */
function sozapi_relevant(int $uid): bool {
    sozapi_schema();
    $st = site_db()->prepare('SELECT 1 FROM sozapi_fp WHERE uid = ?'); $st->execute([$uid]);
    $has = $st->fetchColumn(); $st->closeCursor();
    if ($has !== false) return true;
    try { return in_array('social.access', roles_user_permissions($uid), true); } catch (Throwable $e) { return false; }
}
/** Haken: Konto geändert (Bann, Rolle, Sitzungen beendet …) → user.changed einreihen. $field ∈ SOZAPI_FIELDS_USER. Wirft nie, tut ohne Konfiguration nichts. */
function sozapi_user_changed(int $uid, string $field = 'sessions', bool $relevant = false): void {
    try {
        if ($uid <= 0 || !sozapi_enabled() || !in_array($field, SOZAPI_FIELDS_USER, true) || (!$relevant && !sozapi_relevant($uid))) return;   // $relevant: vom Aufrufer schon geprüft (Konto inzwischen gelöscht)
        $ok = sozapi_enqueue('user.changed', ['sub' => (string)$uid, 'field' => $field], 'u' . $uid . ':' . $field);
        if ($ok && ($field === 'deleted' || ($field === 'active' && !sozapi_user_snapshot($uid)['u']))) site_db()->prepare('DELETE FROM sozapi_fp WHERE uid = ?')->execute([$uid]);   // gemeldet → der Abgleich meldet es nicht noch einmal
    } catch (Throwable $e) { error_log('sozapi: user.changed – ' . $e->getMessage()); }
}
/** Haken: Not-Aus / Wartung / 18+-Sperre geändert → state.changed einreihen. Wirft nie. */
function sozapi_state_changed(string $field): void {
    try { if (sozapi_enabled() && in_array($field, SOZAPI_FIELDS_STATE, true)) sozapi_enqueue('state.changed', ['field' => $field], 's:' . $field); } catch (Throwable $e) { error_log('sozapi: state.changed – ' . $e->getMessage()); }
}
/** Haken: viele Konten betroffen (Rechte einer Rolle geändert) → Abgleich sofort von vorn */
function sozapi_reconcile_soon(): void {
    try { if (sozapi_enabled()) { set_setting('sozapi_cursor', '0'); sozapi_kick(); } } catch (Throwable $e) { /* Abgleich läuft ohnehin */ }
}

/** Fällige Aufträge senden → [erledigt, wartend]. Bei einem Übertragungsfehler wird der Lauf beendet (kein 20-faches Warten auf Zeitüberschreitung). */
function sozapi_flush(int $limit = 20, ?int $now = null): array {
    if (!sozapi_enabled()) return [0, 0];
    sozapi_schema();
    $now = $now ?? time(); $db = site_db(); $ok = 0; $bad = 0;
    $st = $db->prepare('SELECT * FROM sozapi_outbox WHERE done = 0 AND next_try <= ? ORDER BY id LIMIT ' . max(1, $limit)); $st->execute([$now]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $p = json_decode((string)$j['payload'], true);
        try {
            if (!is_array($p) || !sozapi_outgoing_ok((string)$j['act'], $p)) throw new SozapiClientError('ungültiger Auftrag');
            sozapi_call((string)$j['act'], $p, $now);
            $db->prepare("UPDATE sozapi_outbox SET done = ?, err = '' WHERE id = ?")->execute([$now, (int)$j['id']]);
            $ok++;
        } catch (Throwable $e) {
            $bad++; $tries = (int)$j['tries'] + 1;
            $msg = mb_substr(preg_replace('/[^\x20-\x7e\x{00c0}-\x{00ff}]/u', '?', $e->getMessage()) ?? '', 0, 160);
            if ($now - (int)$j['created'] > SOZAPI_OUT_GIVE_UP) {
                $db->prepare('UPDATE sozapi_outbox SET done = -1, tries = ?, err = ? WHERE id = ?')->execute([$tries, 'aufgegeben: ' . $msg, (int)$j['id']]);
                try { require_once __DIR__ . '/../core/logs.php'; log_event('system', 'GhostSocials-Auftrag aufgegeben', ['actor' => 'System', 'target' => (string)$j['act'], 'level' => 'warn', 'result' => 'fehler', 'detail' => $msg]); } catch (Throwable $e2) { /* nie stoppen */ }
            } else {
                $db->prepare('UPDATE sozapi_outbox SET tries = ?, next_try = ?, err = ? WHERE id = ?')->execute([$tries, $now + min(3600, 30 * (2 ** min(7, $tries))), $msg, (int)$j['id']]);
            }
            if ($e instanceof SozapiClientError && $e->transport) break;
        }
    }
    if (random_int(1, 50) === 1) $db->prepare('DELETE FROM sozapi_outbox WHERE done > 0 AND done < ?')->execute([$now - 7 * 86400]);
    return [$ok, $bad];
}

/** Gesundheitsprüfung: ping → Ergebnis in den Einstellungen (nur Zeit, Ergebnis, Dauer, Kennung – nie Geheimnisse) */
function sozapi_ping(?int $now = null): array {
    $now = $now ?? time(); $t0 = microtime(true);
    try { sozapi_call('ping', [], $now); $ok = true; $err = ''; }
    catch (Throwable $e) { $ok = false; $err = mb_substr(preg_replace('/[^\x20-\x7e\x{00c0}-\x{00ff}]/u', '?', $e->getMessage()) ?? '', 0, 160); }
    $ms = (int)round((microtime(true) - $t0) * 1000);
    set_setting('sozapi_ping_ts', (string)$now); set_setting('sozapi_ping_ok', $ok ? '1' : '0'); set_setting('sozapi_ping_ms', (string)$ms); set_setting('sozapi_ping_err', $err);
    set_setting('sozapi_ping_kid', sozapi_cfg()['kid']);
    return ['ok' => $ok, 'ms' => $ms, 'error' => $err];
}

// ---------------------------------------------------------------- Abgleich: Änderungen erkennen, die kein Haken gemeldet hat (Rollenrechte, Name, Ablauf, Löschung …)

/** Bestandteile, die GhostSocials sehen kann (gleich zu user.get) – Änderung = user.changed */
function sozapi_components(int $uid): ?array {
    $s = sozapi_user_snapshot($uid);
    if (!$s['u']) return null;
    $u = $s['u'];
    $roles = array_map(fn($r) => (int)$r['id'], (array)$u['roles']); sort($roles);
    $perms = $s['perms']; sort($perms);
    return ['active' => $s['active'] ? 1 : 0, 'ban' => $s['banned'] ? 1 : 0, 'name' => (string)$u['username'] . "\n" . (string)($u['display_name'] ?? ''), 'roles' => $roles, 'perms' => $perms, '2fa' => $s['tfa'] ? 1 : 0, 'level' => sozapi_level($s)];
}
/** Ein Stück der Konten durchgehen (Cursor in den Einstellungen) → Anzahl eingereihter Aufträge. Neue Konten ohne Abbild: still festhalten, nur wenn social.access. */
function sozapi_reconcile(int $limit = 100, ?int $now = null): int {
    if (!sozapi_enabled()) return 0;
    sozapi_schema();
    $now = $now ?? time(); $db = site_db(); $queued = 0;
    $cur = max(0, (int)setting('sozapi_cursor', '0'));
    $st = $db->prepare('SELECT id FROM users WHERE id > ? ORDER BY id LIMIT ' . max(1, $limit)); $st->execute([$cur]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        $id = (int)$id;
        $fs = $db->prepare('SELECT fp FROM sozapi_fp WHERE uid = ?'); $fs->execute([$id]); $old = $fs->fetchColumn(); $fs->closeCursor();
        if ($old === false && !in_array('social.access', roles_user_permissions($id), true)) continue;   // unbeteiligtes Konto: nichts laden
        $c = sozapi_components($id);
        $fp = sozapi_json($c ?? []);
        if ($old === false) {
            if ($c) $db->prepare('INSERT OR IGNORE INTO sozapi_fp (uid, fp, ts) VALUES (?, ?, ?)')->execute([$id, $fp, $now]);
            continue;
        }
        if ((string)$old === $fp) continue;
        $o = json_decode((string)$old, true) ?: [];
        foreach (['active', 'ban', 'name', 'roles', 'perms', '2fa'] as $f) {
            $diff = ($o[$f] ?? null) !== ($c[$f] ?? null) || ($f === 'perms' && ($o['level'] ?? null) !== ($c['level'] ?? null));   // Stufe (owner/admin/moderator) hängt an den Rechten
            if ($diff && sozapi_enqueue('user.changed', ['sub' => (string)$id, 'field' => $f], 'u' . $id . ':' . $f, $now)) $queued++;
        }
        $db->prepare('UPDATE sozapi_fp SET fp = ?, ts = ? WHERE uid = ?')->execute([$fp, $now, $id]);
    }
    if ($ids) set_setting('sozapi_cursor', (string)end($ids));
    else {
        set_setting('sozapi_cursor', '0');
        // gelöschte Konten: Abbild ohne Konto
        $gone = $db->query('SELECT uid FROM sozapi_fp WHERE uid NOT IN (SELECT id FROM users) LIMIT 50')->fetchAll(PDO::FETCH_COLUMN);
        if ($gone) require_once __DIR__ . '/konto_dienste.php';
        foreach ($gone as $g) {
            $f = kdl_sozial_feld((int)$g);
            if (sozapi_enqueue('user.changed', ['sub' => (string)(int)$g, 'field' => $f], 'u' . (int)$g . ':' . $f, $now)) $queued++;
            $db->prepare('DELETE FROM sozapi_fp WHERE uid = ?')->execute([(int)$g]);
        }
    }
    return $queued;
}

/** Aufgabe „sozapi“ (jede Minute): Abgleich → Aufträge senden → alle 5 min ping */
function sozapi_task(): string {
    if (!sozapi_enabled()) return 'nicht eingerichtet';
    $q = sozapi_reconcile();
    [$ok, $bad] = sozapi_flush();
    $ping = '';
    if ((int)setting('sozapi_ping_ts', '0') < time() - 300) { $r = sozapi_ping(); $ping = ' · ping ' . ($r['ok'] ? 'ok ' . $r['ms'] . ' ms' : 'FEHLER'); }
    return $q . ' Änderung(en) erkannt · ' . $ok . ' gesendet' . ($bad ? ', ' . $bad . ' warten' : '') . $ping;
}

/** Stand für die Zentrale (keine Geheimnisse) */
function sozapi_status(): array {
    $cfg = sozapi_cfg();
    $open = 0; $failed = 0;
    try {
        sozapi_schema();
        $open = (int)site_db()->query('SELECT COUNT(*) FROM sozapi_outbox WHERE done = 0')->fetchColumn();
        $failed = (int)site_db()->query('SELECT COUNT(*) FROM sozapi_outbox WHERE done = -1')->fetchColumn();
    } catch (Throwable $e) { /* Anzeige optional */ }
    $cid = setting('ghostsozials_oidc_client', '');
    return ['configured' => $cfg['kid'] !== '', 'url_set' => $cfg['url'] !== '', 'target' => preg_replace('#^https?://#', '', $cfg['url']), 'kid' => $cfg['kid'], 'prev_kid' => $cfg['prev'],
        'last_in' => (int)setting('sozapi_last_in', '0'), 'last_in_kid' => setting('sozapi_last_in_kid', ''),
        'ping_ts' => (int)setting('sozapi_ping_ts', '0'), 'ping_ok' => setting('sozapi_ping_ok', '') === '1', 'ping_ms' => (int)setting('sozapi_ping_ms', '0'), 'ping_err' => setting('sozapi_ping_err', ''), 'ping_kid' => setting('sozapi_ping_kid', ''),
        'open' => $open, 'failed' => $failed, 'oidc' => $cid !== ''];
}
