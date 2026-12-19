<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🧩 GhostExtensions – eigener Integrations-Manager für GhostChat (Matrix/Element) statt „Scalar“ von Element (UK, Hosting AWS → CLOUD Act).
 * Plan + Sicherheitsregeln: docs/ghostextensions-plan.md. Seite/Router: ghostext.php (Rewrite /_matrix/integrations/v1/* in .htaccess).
 *
 * Eigene Umsetzung. Gelesen (nichts übernommen): Matrix-Vorschläge MSC1957 (Entdecken über /.well-known/matrix/client „m.integrations“),
 * MSC1961 (account/register mit OpenID-Token, account, account/logout), MSC2140 (terms); Matrix-Spezifikation Server-Server-API
 * „GET /_matrix/federation/v1/openid/userinfo“; Element Web (develop, 2026-12) apps/web/src/ScalarAuthClient.ts (Element ruft <rest>/register,
 * liest „scalar_token“, prüft mit <rest>/account?scalar_token=…) und ScalarMessaging.ts (postMessage get_widgets/can_send_event/set_widget).
 * Dimension (turt2live/matrix-dimension, GPL-3.0) nur als Vorbild genannt – kein Code gelesen oder übernommen.
 *
 * Grundsätze:
 *  - nur Konten des EIGENEN Homeservers (matrix_server_name + sub); nie wird ein fremder Server angefragt (kein SSRF, keine Föderation)
 *  - das OpenID-Token wird nur lokal geprüft: http://127.0.0.1:<port>/_matrix/federation/v1/openid/userinfo (Einstellung matrix_local_url)
 *  - GhostExtensions bekommt NIE das Zugangs-Token einer Person und nutzt keine Admin-API: Widgets setzt Element mit dem Zugang der Person,
 *    Synapse prüft dabei die Power-Levels verbindlich (die Oberfläche fragt vorher can_send_event)
 *  - Manager-Token: 256 Bit zufällig, nur als SHA-256 gespeichert, 1 h gültig, höchstens GX_TOKENS_MAX je Konto
 *  - Not-Aus/Wartung → 503; 🔞-Räume → keine Erweiterungen (fail closed); nur eigene Dienste als Widget-Ziel; Audit ohne Links/Schlüssel
 */
require_once __DIR__ . '/matrix.php';

const GX_TTL = 3600;               // Gültigkeit eines Manager-Tokens (Sekunden)
const GX_TOKENS_MAX = 20;          // höchstens so viele gültige Tokens je Matrix-Konto (ältere fallen weg)
const GX_PREFIX = 'gx1_';
/** Widget-Arten der Etappe 1: Art => [Symbol, Name, Dienst in sitenav_service_urls(), Hinweis] */
const GX_KINDS = [
    'pad'   => ['📝', 'GhostPad-Dokument', 'docs', 'Link eines Dokuments aus GhostPad (Teilen → Link kopieren). Alle im Raum sehen das Dokument.'],
    'cloud' => ['☁️', 'GhostCloud-Ordner/Datei', 'cloud', 'Freigabe-Link oder Ordner aus GhostCloud. Wer keinen Zugang hat, sieht nur die Freigabe.'],
];
/** 🔞-Räume: ausdrücklich freigegebene Erweiterungs-Arten – Etappe 1: keine (Besitzerin entscheidet je Art) */
const GX_ADULT_ALLOWED = [];

final class GxError extends RuntimeException {
    public int $status; public string $errcode;
    public function __construct(int $status, string $errcode, string $msg) { parent::__construct($msg); $this->status = $status; $this->errcode = $errcode; }
}

function gx_exclude_file(): string { return defined('GX_EXCLUDE_FILE') ? (string)GX_EXCLUDE_FILE : '/var/lib/ghostnode/matrix-ausschluss.json'; }

/** server_name der Matrix-Konten (@name:<server_name>) oder '' */
function gx_server_name(): string {
    $s = strtolower((string)setting('matrix_server_name', ''));
    return strlen($s) <= 200 && preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $s) ? $s : '';
}
/** lokale Adresse von Synapse – nur http://127.0.0.1:<port> (nie ein anderer Host) */
function gx_local_url(): string {
    $u = (string)setting('matrix_local_url', '');
    return preg_match('#^http://127\.0\.0\.1:([1-9][0-9]{1,4})$#', $u, $m) && (int)$m[1] <= 65535 ? $u : '';
}
/** Herkunft von Element Web („https://chat.<domain>“) oder '' */
function gx_chat_origin(): string {
    $u = mx_clean_url((string)setting('matrix_web', ''));
    if ($u === '') { try { $u = mx_clean_url((string)(sitenav_service_urls()['chat'] ?? '')); } catch (Throwable $e) { $u = ''; } }
    return $u;
}
/** eigene Webseite („https://<domain>“), ohne Schrägstrich am Ende */
function gx_site(): string {
    $x = mx_clean_url((string)setting('matrix_ext_site', ''));   // setzt das Root-Script (tools/matrix-oidc.php erweiterungen --seite=)
    if ($x !== '') return $x;
    $s = (string)setting('site_url', '');
    // nie aus dem Host-Kopf der Anfrage (vom Client setzbar) – sonst könnten Widget-Adressen und die Herkunftsprüfung umgebogen werden
    return preg_match('#^https://[a-z0-9.-]+$#i', rtrim($s, '/')) ? strtolower(rtrim($s, '/')) : '';
}
/** Host eines eigenen Dienstes (docs/cloud) oder '' */
function gx_service_host(string $svc): string {
    try { $u = (string)(sitenav_service_urls()[$svc] ?? ''); } catch (Throwable $e) { $u = ''; }
    return $u === '' ? '' : strtolower((string)parse_url($u, PHP_URL_HOST));
}

/** an? (Root-Script: „ghostnode matrix erweiterungen ghostextensions“ → tools/matrix-oidc.php erweiterungen) */
function gx_enabled(): bool {
    return setting('matrix_ext', '0') === '1' && mx_host() !== '' && gx_server_name() !== '' && gx_local_url() !== '' && gx_chat_origin() !== '' && gx_site() !== '';
}
/** Grund, warum gerade nichts geht – '' = frei */
function gx_pause_reason(): string {
    if (!gx_enabled()) return 'GhostExtensions ist auf diesem Server nicht eingeschaltet.';
    if (setting('discord_nsfw_off', '') === '1') return 'Not-Aus der Webseite ist aktiv – Erweiterungen sind pausiert.';
    if (setting('maintenance', '0') === '1' && (!function_exists('maintenance_window_active') || maintenance_window_active())) return 'Wartungsmodus ist aktiv.';
    return '';
}

/** eigene Tabelle (additiv, SQLite + MySQL) */
function gx_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (setting('ghostext_schema', '0') !== '1' || !in_array('ghostext_tokens', db_tables($db), true)) {
        $db->exec("CREATE TABLE IF NOT EXISTS ghostext_tokens (thash TEXT PRIMARY KEY, mxid TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, expires INTEGER NOT NULL DEFAULT 0)");
        set_setting('ghostext_schema', '1');
    }
    $done = true;
}

function gx_audit(string $text, string $detail = '', string $level = 'info'): void {
    audit('GhostExtensions: ' . $text, $detail, $level, ['id' => null, 'username' => 'ghostext']);
}

/** Matrix-ID dieses Servers? */
function gx_mxid_ok(string $id): bool {
    $sn = gx_server_name();
    return $sn !== '' && strlen($id) <= 255 && (bool)preg_match('/^@[a-z0-9._=\/+-]{1,200}:(.+)$/D', $id, $m) && $m[1] === $sn;
}

/**
 * HTTP-GET an den lokalen Homeserver → [Status, JSON-Array|null]. Tests ersetzen den Transport über $GLOBALS['gx_http'] (callable $url → [status, body]).
 * Ohne Proxy, ohne Weiterleitungen, 5 s Zeitlimit.
 */
function gx_http_get(string $url): array {
    if (isset($GLOBALS['gx_http']) && is_callable($GLOBALS['gx_http'])) { [$st, $body] = ($GLOBALS['gx_http'])($url); }
    else {
        if (!function_exists('curl_init')) return [0, null];
        $c = curl_init($url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $body = curl_exec($c); $st = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE); curl_close($c);
        if (!is_string($body)) return [0, null];
    }
    $j = json_decode(substr((string)$body, 0, 65536), true, 8);
    return [(int)$st, is_array($j) ? $j : null];
}

/** OpenID-Token (Objekt aus Element) prüfen → Matrix-ID der Person; Fehler → GxError */
function gx_openid_verify($o): string {
    if (!is_array($o)) throw new GxError(400, 'M_NOT_JSON', 'Anfrage ist kein gültiges JSON.');
    $tok = $o['access_token'] ?? null; $sn = $o['matrix_server_name'] ?? null;
    if (!is_string($sn) || $sn === '' || strtolower($sn) !== gx_server_name()) {
        gx_audit('Anmeldung abgelehnt (fremder Homeserver)', 'Server: ' . mb_substr(preg_replace('/[^a-z0-9.:-]/i', '?', (string)(is_string($sn) ? $sn : '')), 0, 80), 'warn');
        throw new GxError(403, 'M_FORBIDDEN', 'Nur Konten dieses GhostChat-Servers können GhostExtensions nutzen.');
    }
    if (!is_string($tok) || !preg_match('/^[A-Za-z0-9._~+\/=-]{1,512}$/', $tok)) throw new GxError(401, 'M_UNKNOWN_TOKEN', 'OpenID-Token ungültig.');
    if (isset($o['token_type']) && $o['token_type'] !== 'Bearer') throw new GxError(401, 'M_UNKNOWN_TOKEN', 'OpenID-Token ungültig.');
    [$st, $j] = gx_http_get(gx_local_url() . '/_matrix/federation/v1/openid/userinfo?access_token=' . rawurlencode($tok));
    if ($st === 0) throw new GxError(502, 'M_UNKNOWN', 'GhostChat ist gerade nicht erreichbar.');
    if ($st !== 200 || !is_array($j) || !is_string($j['sub'] ?? null)) throw new GxError(401, 'M_UNKNOWN_TOKEN', 'OpenID-Token ungültig oder abgelaufen.');
    if (!gx_mxid_ok($j['sub'])) {
        gx_audit('Anmeldung abgelehnt (Konto nicht von diesem Server)', '', 'warn');
        throw new GxError(403, 'M_FORBIDDEN', 'Nur Konten dieses GhostChat-Servers können GhostExtensions nutzen.');
    }
    return $j['sub'];
}

/**
 * Bremse für fehlgeschlagene Anmeldungen je IP (ohne Bremse könnte jeder Fremde beliebig oft Synapse anfragen lassen und das Audit-Log fluten).
 * Eigener Schlüssel „gx:“ in login_attempts – berührt nie die Login-Sperre der Webseite.
 */
const GX_FAIL_MAX = 30;            // so viele Fehlversuche je IP …
const GX_FAIL_WINDOW = 600;        // … innerhalb von 10 Minuten, danach 429 bis zum Ende des Fensters
function gx_fail_key(): string { return 'gx:' . substr(hash('sha256', client_ip()), 0, 40); }
function gx_throttled(?int $now = null): bool {
    $st = site_db()->prepare('SELECT count, last FROM login_attempts WHERE ip = ?'); $st->execute([gx_fail_key()]);
    $f = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $f && (int)$f['count'] >= GX_FAIL_MAX && ($now ?? time()) - (int)$f['last'] < GX_FAIL_WINDOW;
}
function gx_fail(): void {
    site_db()->prepare('INSERT INTO login_attempts (ip, count, last) VALUES (:ip, 1, :t)
                  ON CONFLICT(ip) DO UPDATE SET count = CASE WHEN :t - last > :w THEN 1 ELSE count + 1 END, last = :t')
        ->execute([':ip' => gx_fail_key(), ':t' => time(), ':w' => GX_FAIL_WINDOW]);
}

/** neues Manager-Token für $mxid (nur Hash gespeichert) */
function gx_token_issue(string $mxid, ?int $now = null): string {
    gx_schema(); $now = $now ?? time(); $db = site_db();
    $db->prepare('DELETE FROM ghostext_tokens WHERE expires < ?')->execute([$now]);
    $tok = GX_PREFIX . bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO ghostext_tokens (thash, mxid, created, expires) VALUES (?, ?, ?, ?)')->execute([hash('sha256', $tok), $mxid, $now, $now + GX_TTL]);
    $st = $db->prepare('SELECT thash FROM ghostext_tokens WHERE mxid = ? ORDER BY created DESC, expires DESC'); $st->execute([$mxid]);
    $all = $st->fetchAll(PDO::FETCH_COLUMN); $st->closeCursor();
    $del = $db->prepare('DELETE FROM ghostext_tokens WHERE thash = ?');
    foreach (array_slice($all, GX_TOKENS_MAX) as $h) if ($h !== hash('sha256', $tok)) $del->execute([$h]);
    return $tok;
}
/** Matrix-ID zum Token oder null (unbekannt/abgelaufen/falsches Format) */
function gx_token_user(string $tok, ?int $now = null): ?string {
    if (!preg_match('/^gx1_[0-9a-f]{64}$/', $tok)) return null;
    gx_schema();
    $st = site_db()->prepare('SELECT mxid, expires FROM ghostext_tokens WHERE thash = ?'); $st->execute([hash('sha256', $tok)]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r || (int)$r['expires'] < ($now ?? time()) || !gx_mxid_ok((string)$r['mxid'])) return null;
    return (string)$r['mxid'];
}
function gx_token_revoke(string $tok): void {
    if (!preg_match('/^gx1_[0-9a-f]{64}$/', $tok)) return;
    gx_schema(); site_db()->prepare('DELETE FROM ghostext_tokens WHERE thash = ?')->execute([hash('sha256', $tok)]);
}

/** Raum-ID gültig und von diesem Server (oder ohne Server-Teil, Raumversion 12)? */
function gx_room_id_ok(string $id): bool {
    if (strlen($id) > 255 || !preg_match('/^!(?:[A-Za-z0-9_-]{43}|[A-Za-z0-9._~=+\/-]{1,200}:([a-z0-9.-]{1,200}))$/D', $id, $m)) return false;
    return !isset($m[1]) || $m[1] === gx_server_name();
}
/** Ausschluss-Liste des Servers (🔞-Räume) → Liste der Raum-IDs oder null (fehlt/ungültig → fail closed) */
function gx_exclude_list(): ?array {
    $f = gx_exclude_file();
    clearstatcache(true, $f);
    if (!@is_file($f) || @is_link($f) || (int)@filesize($f) > 500000) return null;
    $j = json_decode((string)@file_get_contents($f), true, 6);
    if (!is_array($j) || ($j['v'] ?? 0) !== 1 || !is_array($j['rooms'] ?? null)) return null;
    return array_values(array_filter($j['rooms'], 'is_string'));
}
/** Darf in diesem Raum die Art $kind genutzt werden? → '' = ja, sonst Grund (deutsch) */
function gx_room_reason(string $roomId, string $kind = ''): string {
    if (!gx_room_id_ok($roomId)) return 'Unbekannter oder fremder Raum.';
    $excl = gx_exclude_list();
    $adult = $excl === null || in_array($roomId, $excl, true) || !mx_bridge_allowed($roomId);
    if ($excl === null) return 'Die Schutzliste des Servers fehlt – Erweiterungen sind gesperrt, bis „ghostnode matrix strip sync“ gelaufen ist.';
    if ($adult && !in_array($kind, GX_ADULT_ALLOWED, true)) return 'In diesem Raum gibt es keine Erweiterungen.';
    return '';
}
/** Raum-ID für das Audit: 🔞-/unbekannte Räume maskiert */
function gx_room_log(string $roomId): string {
    if (!gx_room_id_ok($roomId)) return '(ungültig)';
    $excl = gx_exclude_list();
    return ($excl !== null && !in_array($roomId, $excl, true) && mx_bridge_allowed($roomId)) ? $roomId : '(geschützter Raum)';
}

/** Titel: 1–60 Zeichen, ohne Steuerzeichen und spitze Klammern */
function gx_title(string $t, string $fallback): string {
    $t = trim((string)preg_replace('/[\x00-\x1f\x7f<>]+/u', ' ', $t));
    if ($t === '') $t = $fallback;
    return mb_strlen($t) > 60 ? rtrim(mb_substr($t, 0, 59)) . '…' : $t;
}

/** Ziel-Adresse eines Widgets prüfen → kanonische Adresse; nur eigene Dienste. Fehler → GxError 400 */
function gx_target_check(string $kind, string $url): string {
    if (!isset(GX_KINDS[$kind])) throw new GxError(400, 'M_INVALID_PARAM', 'Unbekannte Erweiterung.');
    $host = gx_service_host(GX_KINDS[$kind][2]);
    if ($host === '') throw new GxError(400, 'M_INVALID_PARAM', GX_KINDS[$kind][1] . ' ist auf diesem Server nicht eingerichtet.');
    $url = trim($url);
    $bad = new GxError(400, 'M_INVALID_PARAM', 'Bitte einen Link von ' . $host . ' einfügen (nur eigene Dienste).');
    if (strlen($url) > 1000 || !preg_match('~^https://([a-z0-9.-]+)(/[A-Za-z0-9._\~!$&\'()*+,;=:@%/-]*)?(\?[A-Za-z0-9._\~!$&\'()*+,;=:@%/?-]*)?(#[A-Za-z0-9._\~!$&\'()*+,;=:@%/?#-]*)?$~D', $url, $m)) throw $bad;
    if (strtolower($m[1]) !== $host) throw $bad;
    $path = $m[2] ?? '/'; $frag = $m[4] ?? '';
    if (str_contains($path, '..') || str_contains(rawurldecode($path), '..')) throw $bad;
    if ($kind === 'pad') {
        require_once __DIR__ . '/docs.php';
        $types = array_merge(array_keys(DOCS_TYPES), ['file', 'drive']);
        if (!preg_match('#^/([a-z]{2,20})/?$#', $path, $p) || !in_array($p[1], $types, true) || !preg_match('~^\#/[0-9]/~', $frag)) {
            throw new GxError(400, 'M_INVALID_PARAM', 'Das ist kein Dokument-Link von ' . $host . ' (Teilen → Link kopieren).');
        }
    } else {
        if (!preg_match('#^/(index\.php/)?(s/[A-Za-z0-9]{6,64}/?|f/[0-9]{1,15}|apps/files(/.*)?)$#', $path)) {
            throw new GxError(400, 'M_INVALID_PARAM', 'Das ist kein Freigabe- oder Ordner-Link von ' . $host . '.');
        }
    }
    return 'https://' . $host . $path . ($m[3] ?? '') . $frag;
}

function gx_b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function gx_b64u_dec(string $s): string { $r = base64_decode(strtr($s, '-_', '+/'), true); return $r === false ? '' : $r; }

/** Anfang aller Widget-Adressen von GhostExtensions */
function gx_widget_base(): string { return gx_site() . '/ghostext.php?v=w'; }

/**
 * Widget-Inhalt (für Element set_widget) bauen. Der Link (bei GhostPad mit Schlüssel im „#“) steht im „#“-Teil der Widget-Adresse:
 * Browser schicken ihn nie an den Server – er landet in keinem Protokoll. Element ersetzt $matrix_room_id/$theme beim Laden.
 */
function gx_widget_build(string $kind, string $roomId, string $url, string $title): array {
    $target = gx_target_check($kind, $url);
    $why = gx_room_reason($roomId, $kind);
    if ($why !== '') throw new GxError(403, 'M_FORBIDDEN', $why);
    $name = gx_title($title, GX_KINDS[$kind][1]);
    $wurl = gx_widget_base() . '&k=' . $kind . '&room=$matrix_room_id&theme=$theme#u=' . gx_b64u($target) . '&n=' . gx_b64u($name);
    return ['widget_id' => 'gx_' . bin2hex(random_bytes(8)), 'type' => 'm.custom', 'url' => $wurl, 'name' => GX_KINDS[$kind][0] . ' ' . $name,
        'data' => ['title' => $name, 'gx' => $kind]];
}

/** Token aus Kopf/Abfrage */
function gx_request_token(array $headers, array $query): string {
    $a = (string)($headers['authorization'] ?? '');
    if (preg_match('/^Bearer\s+(\S{1,600})$/i', $a, $m)) return $m[1];
    foreach (['access_token', 'scalar_token'] as $k) if (isset($query[$k]) && is_string($query[$k])) return $query[$k];
    return '';
}

/** Pfad hinter /_matrix/integrations/v1 normalisieren (Element hängt an die REST-Basis an; doppelte Präfixe tolerieren) */
function gx_path(string $p): string {
    $p = trim($p, '/');
    while (str_starts_with($p, '_matrix/integrations/v1')) $p = trim(substr($p, strlen('_matrix/integrations/v1')), '/');
    return $p === 'account/register' ? 'register' : ($p === 'logout' ? 'account/logout' : $p);
}

/**
 * Router (ohne Ausgabe – testbar): → [Status, Kopfzeilen(Array), Antwort(Array)].
 * $headers: Kleinbuchstaben-Schlüssel (authorization, origin). $self = eigene Herkunft (https://<domain>).
 */
function gx_api(string $method, string $path, array $query, string $body, array $headers, ?string $self = null): array {
    $path = gx_path($path); $method = strtoupper($method);
    $self = $self ?? gx_site(); $chat = gx_chat_origin(); $origin = (string)($headers['origin'] ?? '');
    $hdr = [];
    $own = str_starts_with($path, 'gx/');
    if (!$own && $chat !== '' && $origin === $chat) {   // CORS nur für den eigenen Web-Client
        $hdr = ['Access-Control-Allow-Origin' => $chat, 'Vary' => 'Origin', 'Access-Control-Allow-Headers' => 'Authorization, Content-Type', 'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS', 'Access-Control-Max-Age' => '600'];
    }
    $err = fn(int $s, string $c, string $m) => [$s, $hdr, ['errcode' => $c, 'error' => $m]];
    if ($method === 'OPTIONS') return [204, $hdr, []];
    $routes = ['register' => 'POST', 'account' => 'GET', 'account/logout' => 'POST', 'terms' => 'GET|POST', 'gx/info' => 'GET', 'gx/widget' => 'POST', 'gx/removed' => 'POST'];
    if (!isset($routes[$path])) return $err(404, 'M_UNRECOGNIZED', 'Unbekannter Endpunkt.');
    if (!in_array($method, explode('|', $routes[$path]), true)) return $err(405, 'M_UNRECOGNIZED', 'Methode nicht erlaubt.');
    if ($own && $method === 'POST' && $origin !== '' && $origin !== $self) return $err(403, 'M_FORBIDDEN', 'Fremde Herkunft.');
    try {
        $why = gx_pause_reason();
        if ($why !== '') return $err(503, 'M_UNKNOWN', $why);
        if ($path === 'terms') return [200, $hdr, $method === 'GET' ? ['policies' => (object)[]] : (object)[]];
        if ($path === 'register') {
            if (gx_throttled()) return $err(429, 'M_LIMIT_EXCEEDED', 'Zu viele fehlgeschlagene Anmeldungen – bitte in einigen Minuten erneut versuchen.');
            try { $mx = gx_openid_verify(json_decode(substr($body, 0, 8192), true, 4)); }
            catch (GxError $e) { if ($e->status !== 502) gx_fail(); throw $e; }
            $tok = gx_token_issue($mx);
            gx_audit('Anmeldung', $mx);
            return [200, $hdr, ['token' => $tok, 'scalar_token' => $tok]];
        }
        $tok = gx_request_token($headers, $query);
        $mx = gx_token_user($tok);
        if ($mx === null) return $err(401, 'M_UNKNOWN_TOKEN', 'Anmeldung bei GhostExtensions abgelaufen – bitte das Fenster neu öffnen.');
        if ($path === 'account') return [200, $hdr, ['user_id' => $mx]];
        if ($path === 'account/logout') { gx_token_revoke($tok); return [200, $hdr, (object)[]]; }
        $in = $method === 'POST' ? json_decode(substr($body, 0, 16384), true, 4) : $query;
        if (!is_array($in)) return $err(400, 'M_NOT_JSON', 'Anfrage ist kein gültiges JSON.');
        $room = is_string($in['room_id'] ?? null) ? $in['room_id'] : '';
        if ($path === 'gx/info') {
            $kinds = [];
            foreach (GX_KINDS as $k => [$icon, $label, $svc, $hint]) { $h = gx_service_host($svc); if ($h !== '') $kinds[] = ['kind' => $k, 'icon' => $icon, 'label' => $label, 'host' => $h, 'hint' => $hint]; }
            $rw = gx_room_reason($room);
            return [200, $hdr, ['user_id' => $mx, 'room_ok' => $rw === '', 'room_why' => $rw, 'kinds' => $kinds, 'widget_base' => gx_widget_base(), 'chat' => gx_chat_origin()]];
        }
        if ($path === 'gx/widget') {
            $kind = is_string($in['kind'] ?? null) ? $in['kind'] : '';
            try { $w = gx_widget_build($kind, $room, is_string($in['url'] ?? null) ? $in['url'] : '', is_string($in['title'] ?? null) ? $in['title'] : ''); }
            catch (GxError $e) {
                if ($e->status === 403) gx_audit('Widget abgelehnt', $mx . ' · Raum ' . gx_room_log($room) . ' · ' . $e->getMessage(), 'warn');
                throw $e;
            }
            gx_audit('Widget angelegt', $mx . ' · Raum ' . gx_room_log($room) . ' · ' . GX_KINDS[$kind][1] . ' · ' . $w['widget_id']);
            return [200, $hdr, ['widget' => $w]];
        }
        // gx/removed – nur Protokoll (entfernt hat Element mit dem Zugang der Person)
        $wid = is_string($in['widget_id'] ?? null) && preg_match('/^[A-Za-z0-9_.-]{1,80}$/', $in['widget_id']) ? $in['widget_id'] : '';
        if ($wid === '' || !gx_room_id_ok($room)) return $err(400, 'M_INVALID_PARAM', 'Raum oder Widget ungültig.');
        gx_audit('Widget entfernt', $mx . ' · Raum ' . gx_room_log($room) . ' · ' . $wid);
        return [200, $hdr, ['ok' => true]];
    } catch (GxError $e) {
        return $err($e->status, $e->errcode, $e->getMessage());
    } catch (Throwable $e) {
        error_log('ghostext: ' . $e->getMessage());
        return $err(500, 'M_UNKNOWN', 'Interner Fehler.');
    }
}

/** Widget-Seite (v=w): darf sie etwas zeigen? → '' = ja, sonst Grund */
function gx_widget_page_reason(string $kind, string $room): string {
    $why = gx_pause_reason();
    if ($why !== '') return $why;
    if (!isset(GX_KINDS[$kind])) return 'Unbekannte Erweiterung.';
    if (gx_service_host(GX_KINDS[$kind][2]) === '') return GX_KINDS[$kind][1] . ' ist auf diesem Server nicht eingerichtet.';
    return gx_room_reason($room, $kind);
}
