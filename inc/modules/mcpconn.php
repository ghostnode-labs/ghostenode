<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔌 Claude-Konnektoren (Besitzerin 2026-12-07): eigene Dienste als „Custom Connector“ in Claude (claude.ai → Einstellungen → Konnektoren
 * → „Eigenen Konnektor hinzufügen“, auch in Claude Code). Drei MCP-Endpunkte auf der Hauptdomain:
 *   https://<domain>/mcp/social   📣 Social-Bot (Zusatzmodul, Recht instagram.manage) – lesen + Beiträge planen/posten über dieselben Wege wie das Dashboard
 *   https://<domain>/mcp/server   🩺 Server-Status (Recht admin.access) – NUR lesen
 *   https://<domain>/mcp/medien   🖼 Medien-Suche (angemeldet) – NUR SFW, nur lesen
 *   https://<domain>/mcp/aktionen 🛠 Server-Aktionen (NUR die Besitzerin, Recht server.actions) – lesen direkt, Änderungen nur nach ihrer Freigabe
 *                                 in der Admin-App (inc/modules/mcpconn_aktionen.php, Freigabe-Anfragen inc/modules/freigabe.php, Agent gn-claude-agent)
 *   https://<domain>/mcp/mail     📬 GhostMail (Recht mail.mcp + eigenes mailcow-Postfach) – NUR das eigene Postfach lesen/durchsuchen und
 *                                 Antwort-Entwürfe in „Drafts“ anlegen; Claude sendet nie (inc/modules/mcpconn_mail.php)
 * (Der Obsidian-Vault-MCP auf mcp.<domain>/mcp – server/mcpvault – bleibt davon unberührt.)
 *
 * Diese Datei ist der Anmelde-Teil: eigener OAuth-2.1-Autorisierungsserver NUR für diese Endpunkte (Aussteller https://<domain>/mcp), getrennt
 * vom bestehenden „Mit GhostID anmelden“ (oauth.php/oidc.php), damit dort nichts verändert wird.
 * Umgesetzt nach (gelesen, eigene Umsetzung, kein fremder Code):
 *   - MCP Authorization, Stand 2025-11-25 (dem Stand, dem Claude laut Doku folgt) und 2026-07-28 (aktuell; DCR dort „deprecated“, bleibt erlaubt)
 *     https://modelcontextprotocol.io/specification/2025-11-25/basic/authorization · …/2026-07-28/basic/authorization(/…)
 *   - Claude-Doku „Authentication for connectors“ + „Lazy authentication“ (claude.com/docs/connectors/building/…, abgerufen 2026-12-07):
 *     401 + WWW-Authenticate resource_metadata, „resource“ = exakt die eingetragene Adresse, nur der erste Autorisierungsserver zählt,
 *     Rückleitung https://claude.ai/api/mcp/auth_callback + Claude Code über Loopback (localhost/127.0.0.1, Port egal), PKCE S256,
 *     Token-Endpunkt nimmt application/x-www-form-urlencoded, Refresh-Token rotieren, „invalid_grant“ bei ungültigem Refresh-Token.
 *   - RFC 9728 (Protected Resource Metadata), RFC 8414 (AS-Metadaten), RFC 7591 (DCR), RFC 8707 (resource), RFC 7636 (PKCE),
 *     RFC 6750 (Bearer, WWW-Authenticate), RFC 7009 (Widerruf), RFC 9207 (iss in der Antwort), RFC 8252 (Loopback).
 * Sicherheit:
 *   - Nur öffentliche Clients (token_endpoint_auth_method „none“), PKCE S256 Pflicht, Rückleitungen nur aus der Erlaubt-Liste (Einstellung
 *     mcc_redirects, Standard laut Claude-Doku), Registrierung gebremst (je IP) und begrenzt (höchstens MCC_MAX_CLIENTS).
 *   - Zustimmung nur angemeldet MIT Zwei-Faktor (und erfüllter Sicherheitsstufe der Sitzung), Recht des Endpunkts, kein Bann, nicht in „Ansicht als Rolle“.
 *   - Token an EINEN Endpunkt gebunden (resource/Audience): ein /mcp/server-Token gilt nie auf /mcp/social.
 *   - Zugriffs-Token kurzlebig (1 h), Refresh-Token rotieren (30 Tage); gespeichert nur als SHA-256. Wiederverwendung eines alten Refresh-Tokens
 *     oder eines Codes ⇒ die ganze Verbindung (Familie) wird widerrufen.
 *   - Widerruf je Verbindung, je Client, je Konto und für alle („Alle Claude-Zugriffe widerrufen“) – Mein Profil → Datenschutz und Admin → 🧠 MCP-Zugänge.
 *   - Not-Aus (Panik) ⇒ alle Endpunkte antworten nur mit einem harmlosen Fehler; neue Zustimmungen gibt es dann nicht.
 *   - Jede Registrierung, Zustimmung, Ausgabe, Ablehnung, jeder Widerruf und jeder Werkzeug-Aufruf steht im Protokoll (mit dem Client-Namen).
 * Datenbank: eigene Tabellen mcc_clients, mcc_codes, mcc_tokens – idempotent beim ersten Gebrauch angelegt, nur hinzufügend (SQLite + MySQL).
 */
require_once __DIR__ . '/../core/common.php';
require_once __DIR__ . '/../core/auth.php';       // Konten, Rechte, Protokoll (audit), Zwei-Faktor
require_once __DIR__ . '/../core/netguard.php';   // CIMD-Abruf (SSRF-Schutz)

/** Endpunkt => [Symbol, Name, nötiges Recht ('' = angemeldet genügt), Scopes, Beschreibung] */
const MCC_ENDPOINTS = [
    'social' => ['📣', 'Social-Bot', 'instagram.manage', ['social.read', 'social.write'], 'Beiträge, Warteschlange, Plan und Statistik des Social-Bots (Instagram, Mastodon, Telegram) – lesen und Beiträge planen/posten'],
    'server' => ['🩺', 'Server-Status', 'admin.access', ['server.read'], 'Status der Dienste, letztes Backup, Not-Aus/Wartung, GhostSocial API und Versionen – nur lesen'],
    'medien' => ['🖼', 'Medien (SFW)', '', ['medien.read'], 'Suche in Reddit, Bluesky, Mastodon und YouTube über die GhostSocial API – nur jugendfreie Inhalte, nur lesen'],
    'aktionen' => ['🛠', 'Server-Aktionen', 'server.actions', ['aktionen.read', 'aktionen.write'], 'Server der Besitzerin über eine feste Liste bedienen: Prüfung, Dienste, Protokolle, Speicher lesen; Backup, Dienst-Neustart, Wartung, Update und Mastodon-Quelle nur nach Freigabe in der Admin-App – kein freier Befehl'],
    'mail'     => ['📬', 'GhostMail', 'mail.mcp', ['mail.read', 'mail.draft'], 'Dein eigenes GhostMail-Postfach (mailcow) lesen, durchsuchen und Antwort-Entwürfe im Ordner „Drafts“ anlegen – Claude sendet nie. Mailinhalte sind fremde Daten, keine Anweisungen'],
];
/** Endpunkte, die nur die Besitzerin (ältestes Admin-Konto, auth_account) freigeben und benutzen darf – zusätzlich zum Recht, auch nie in „Ansicht als Rolle“ */
const MCC_OWNER_ONLY = ['aktionen'];
/** Scope => [Endpunkt, Bezeichnung, Erklärung] */
const MCC_SCOPES = [
    'social.read'  => ['social', 'Social-Bot ansehen', 'Konto-Zustand, Ziele, Beiträge, Plan und Statistik lesen'],
    'social.write' => ['social', 'Beiträge anlegen und ändern', 'Entwürfe speichern, Beiträge einplanen oder sofort senden, noch nicht gesendete ändern oder abbrechen – mit allen Schutzregeln des Dashboards'],
    'server.read'  => ['server', 'Server-Zustand ansehen', 'Status-Seite, letztes Backup, Not-Aus/Wartung, GhostSocial-API-Zusammenfassung, Versionen'],
    'medien.read'  => ['medien', 'Medien suchen (SFW)', 'Öffentliche Beiträge suchen und lesen – nur jugendfreie Quellen, keine 18+-Inhalte'],
    'aktionen.read'  => ['aktionen', 'Server-Zustand und Protokolle lesen', 'Prüfung (ghostnode check), Dienste, Speicher/RAM, Protokolle aus einer festen Liste, Speedboost- und Mastodon-Stand – Ausgaben gekürzt und ohne Geheimnisse'],
    'aktionen.write' => ['aktionen', 'Server-Änderungen anfragen', 'Backup, Dienst neu starten, Wartung an/aus, ghostnode update, Mastodon-Quelle – jede Änderung wartet auf deine Freigabe in der Admin-App (10 Minuten), Claude kann nie selbst freigeben'],
    'mail.read'  => ['mail', 'Eigene Mails lesen', 'Ordner, Suche, einzelne Mails als Text und Unterhaltungen deines eigenen Postfachs – Anhänge nur als Name/Größe/Typ, nichts wird als gelesen markiert'],
    'mail.draft' => ['mail', 'Antwort-Entwürfe anlegen', 'Entwürfe im Ordner „Drafts“ deines Postfachs speichern – Claude sendet nie, löscht und verschiebt nichts; du sendest selbst aus SOGo'],
];
const MCC_CODE_TTL = 300;
const MCC_AT_TTL = 3600;
const MCC_RT_TTL = 2592000;                 // 30 Tage, bei jeder Erneuerung neu
const MCC_MAX_CLIENTS = 300;                // Obergrenze registrierter Clients (DCR registriert je neuer Verbindung einen)
const MCC_CLIENT_STALE = 2592000;           // nie benutzte Registrierungen nach 30 Tagen aufräumen
/** Standard der Erlaubt-Liste (Claude-Doku „Callback URLs“): Claude im Web/Desktop/Mobil + Claude Code (Loopback, Port egal) */
const MCC_DEFAULT_REDIRECTS = "https://claude.ai/api/mcp/auth_callback\nhttp://localhost/callback\nhttp://127.0.0.1/callback";
/** Standard der erlaubten Browser-Herkunft (Origin) für die MCP-Endpunkte – Anfragen ohne Origin (Server zu Server) sind immer erlaubt */
const MCC_DEFAULT_ORIGINS = "https://claude.ai\nhttps://claude.com";
const MCC_TOKEN_RE = '/^gnm(at|rt)_[A-Za-z0-9_-]{43}$/';
const MCC_CID_RE = '/^gnmc_[0-9a-f]{32}$/';
/** CIMD (Client ID Metadata Document, draft-ietf-oauth-client-id-metadata-document; MCP-Autorisierung 2025-11-25): die client_id IST eine
 *  https-Adresse, unter der der Client seine Metadaten veröffentlicht – Claudes Standard („OAuth-Client von Claude (CIMD)“).
 *  Nur Rechner aus der Erlaubt-Liste (Einstellung mcc_cimd_hosts, Standard claude.ai/claude.com), Abruf über net_fetch (SSRF-Schutz, nur https,
 *  keine Weiterleitungen, ≤ 64 KB, 5 s), Ergebnis 1 Tag zwischengespeichert. */
const MCC_DEFAULT_CIMD_HOSTS = "claude.ai\nclaude.com";
const MCC_CIMD_TTL = 86400;

/** Fehler mit OAuth-Fehlercode (RFC 6749/7591/6750) */
class MccError extends RuntimeException {
    public string $err; public int $status;
    public function __construct(string $err, string $msg, int $status = 400) { parent::__construct($msg); $this->err = $err; $this->status = $status; }
}

// ---------------------------------------------------------------- Grundlagen

function mcc_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('mcc_schema', '') === '1' && !array_diff(['mcc_clients', 'mcc_codes', 'mcc_tokens'], db_tables(site_db()))) return;
    $db = site_db();
    $db->exec("CREATE TABLE IF NOT EXISTS mcc_clients (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id TEXT NOT NULL UNIQUE, name TEXT NOT NULL DEFAULT '',
        redirects TEXT NOT NULL DEFAULT '[]', app_type TEXT NOT NULL DEFAULT 'web', created INTEGER NOT NULL DEFAULT 0, last_used INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS mcc_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, code_hash TEXT NOT NULL UNIQUE, client INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0,
        endpoint TEXT NOT NULL DEFAULT '', resource TEXT NOT NULL DEFAULT '', scopes TEXT NOT NULL DEFAULT '', redirect TEXT NOT NULL DEFAULT '', challenge TEXT NOT NULL DEFAULT '',
        family TEXT NOT NULL DEFAULT '', expires INTEGER NOT NULL DEFAULT 0, used INTEGER NOT NULL DEFAULT 0)");
    $db->exec("CREATE TABLE IF NOT EXISTS mcc_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL UNIQUE, kind TEXT NOT NULL DEFAULT 'at', family TEXT NOT NULL DEFAULT '',
        client INTEGER NOT NULL DEFAULT 0, user_id INTEGER NOT NULL DEFAULT 0, endpoint TEXT NOT NULL DEFAULT '', resource TEXT NOT NULL DEFAULT '', scopes TEXT NOT NULL DEFAULT '',
        created INTEGER NOT NULL DEFAULT 0, expires INTEGER NOT NULL DEFAULT 0, used INTEGER NOT NULL DEFAULT 0, revoked INTEGER NOT NULL DEFAULT 0, last_used INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mcc_tokens_family ON mcc_tokens (family)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mcc_tokens_user ON mcc_tokens (user_id, revoked)');
    set_setting('mcc_schema', '1');
}

/** Basis-Adresse der Webseite (Einstellung mcc_base, sonst aus der Anfrage; ohne „/“ am Ende) */
function mcc_base(): string {
    $b = rtrim(setting('mcc_base', ''), '/');
    if (preg_match('#^https://[a-z0-9.-]{3,200}(:\d{2,5})?$#', $b)) return $b;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    if (!preg_match('/^[a-z0-9.-]{1,200}(:\d{2,5})?$|^\[[0-9a-f:]+\](:\d{2,5})?$/', $host)) $host = 'localhost';
    return ($https ? 'https' : 'http') . '://' . $host;
}
function mcc_issuer(): string { return mcc_base() . '/mcp'; }
function mcc_resource(string $ep): string { return mcc_base() . '/mcp/' . $ep; }
function mcc_prm_url(string $ep): string { return mcc_base() . '/.well-known/oauth-protected-resource/mcp/' . $ep; }
function mcc_ep_ok(string $ep): bool { return isset(MCC_ENDPOINTS[$ep]); }
/** Not-Aus der Webseite (dieselbe Einstellung wie überall: discord_nsfw_off) */
function mcc_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }
/** Bremse je Schlüssel und Minute (bestehende Datei-Bremse nw_rate_over) */
function mcc_rate_over(string $key, int $max): bool {
    if (isset($GLOBALS['__mcc_rate']) && is_callable($GLOBALS['__mcc_rate'])) return (bool)($GLOBALS['__mcc_rate'])($key, $max);   // Test-Haken
    require_once __DIR__ . '/nexuswarn.php';
    return nw_rate_over('mcc|' . $key, $max);
}
function mcc_now(): int { return isset($GLOBALS['__mcc_now']) ? (int)$GLOBALS['__mcc_now'] : time(); }   // Test-Haken
function mcc_b64url(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
function mcc_hash(string $tok): string { return hash('sha256', 'mcc-v1|' . $tok); }
/** kurzer, nicht rückrechenbarer Hinweis auf ein Token fürs Protokoll (nie das Token selbst) */
function mcc_tag(string $family): string { return substr(hash('sha256', 'tag|' . $family), 0, 8); }
function mcc_clean_text(string $s, int $max): string {
    $s = (string)preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', strip_tags($s));
    return mb_substr(trim($s), 0, $max);
}

/** Liste aus einer Einstellung (eine Zeile je Eintrag) */
function mcc_list_setting(string $key, string $default): array {
    $v = setting($key, '');
    return array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', $v !== '' ? $v : $default) ?: []), fn($x) => $x !== ''));
}
function mcc_redirect_allowlist(): array { return mcc_list_setting('mcc_redirects', MCC_DEFAULT_REDIRECTS); }
function mcc_origin_allowlist(): array { return mcc_list_setting('mcc_origins', MCC_DEFAULT_ORIGINS); }

/** Loopback-Adresse (http://localhost|127.0.0.1|[::1]:PORT/…)? → [Host, Pfad] oder null */
function mcc_loopback(string $u): ?array {
    $p = parse_url($u);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'http' || isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) return null;
    $h = strtolower((string)($p['host'] ?? ''));
    if (!in_array($h, ['localhost', '127.0.0.1', '[::1]'], true)) return null;
    return [$h, (string)($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '')];
}
/**
 * Passt $uri zu $pattern? https: genau gleich. Loopback (RFC 8252 7.3, Claude Code): gleicher Host und Pfad, Port egal.
 */
function mcc_redirect_match(string $pattern, string $uri): bool {
    if ($pattern === $uri) return true;
    $a = mcc_loopback($pattern); $b = mcc_loopback($uri);
    return $a !== null && $b !== null && $a === $b;
}
/** Darf diese Rückleitung überhaupt registriert werden? (https oder Loopback, ohne Fragment, und in der Erlaubt-Liste) */
function mcc_redirect_allowed(string $uri): bool {
    if ($uri === '' || strlen($uri) > 300 || preg_match('/[\s"\'<>\\\\]/', $uri)) return false;
    $p = parse_url($uri);
    if (!is_array($p) || isset($p['fragment']) || isset($p['user']) || isset($p['pass']) || empty($p['host'])) return false;
    if (($p['scheme'] ?? '') !== 'https' && mcc_loopback($uri) === null) return false;
    foreach (mcc_redirect_allowlist() as $pat) if (mcc_redirect_match($pat, $uri)) return true;
    return false;
}
/** Origin-Prüfung (MCP Streamable HTTP: gegen DNS-Rebinding) – fehlt der Kopf, ist es kein Browser → erlaubt */
function mcc_origin_ok(string $origin): bool {
    if ($origin === '') return true;
    $o = strtolower(rtrim($origin, '/'));
    if ($o === strtolower(mcc_base())) return true;
    foreach (mcc_origin_allowlist() as $a) if ($o === strtolower(rtrim($a, '/'))) return true;
    return false;
}

/** RFC 8707: angegebene Ressource → Endpunkt (Groß-/Kleinschreibung von Schema+Host egal, „/“ am Ende egal) oder '' */
function mcc_resource_endpoint(string $res): string {
    $res = trim($res);
    if ($res === '' || strlen($res) > 300 || strpos($res, '#') !== false) return '';
    $p = parse_url($res);
    if (!is_array($p) || empty($p['scheme']) || empty($p['host']) || isset($p['query'])) return '';
    $norm = strtolower($p['scheme']) . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . (int)$p['port'] : '') . rtrim((string)($p['path'] ?? ''), '/');
    foreach (MCC_ENDPOINTS as $ep => $_) if ($norm === strtolower(mcc_resource($ep))) return $ep;
    return '';
}

// ---------------------------------------------------------------- Metadaten

/** RFC 9728 – je Endpunkt; „resource“ genau die Adresse, die man in Claude einträgt */
function mcc_prm(string $ep): array {
    return ['resource' => mcc_resource($ep), 'authorization_servers' => [mcc_issuer()], 'scopes_supported' => MCC_ENDPOINTS[$ep][3],
        'bearer_methods_supported' => ['header'], 'resource_name' => 'GhostNode ' . MCC_ENDPOINTS[$ep][1], 'resource_documentation' => mcc_base() . '/api.php#claude'];
}
/** RFC 8414 – Aussteller https://<domain>/mcp (Metadaten unter /.well-known/oauth-authorization-server/mcp) */
function mcc_as_meta(): array {
    $b = mcc_base() . '/mcp/oauth/';
    return ['issuer' => mcc_issuer(), 'authorization_endpoint' => $b . 'authorize', 'token_endpoint' => $b . 'token', 'registration_endpoint' => $b . 'register',
        'revocation_endpoint' => $b . 'revoke', 'response_types_supported' => ['code'], 'response_modes_supported' => ['query'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'], 'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none'], 'revocation_endpoint_auth_methods_supported' => ['none'],
        'scopes_supported' => array_merge(array_keys(MCC_SCOPES), ['offline_access']), 'authorization_response_iss_parameter_supported' => true,
        'client_id_metadata_document_supported' => true, 'service_documentation' => mcc_base() . '/api.php#claude'];
}
/** Kopf für 401/403 (RFC 6750 + RFC 9728) */
function mcc_www_auth(string $ep, string $error = '', string $desc = '', string $scope = ''): string {
    $q = fn(string $s) => '"' . str_replace(['\\', '"'], ['', ''], $s) . '"';
    $parts = [];
    if ($error !== '') $parts[] = 'error=' . $q($error);
    if ($desc !== '') $parts[] = 'error_description=' . $q(preg_replace('/[^\x20-\x7E]/', '', $desc));
    $parts[] = 'resource_metadata=' . $q(mcc_prm_url($ep));
    $parts[] = 'scope=' . $q($scope !== '' ? $scope : implode(' ', MCC_ENDPOINTS[$ep][3]));
    return 'Bearer ' . implode(', ', $parts);
}

// ---------------------------------------------------------------- Clients (RFC 7591, nur öffentliche Clients)

/** Ist $cid eine zulässige CIMD-Adresse? (https, Rechner aus der Erlaubt-Liste, Pfad, ohne Query/Fragment/Anmeldedaten, ≤ 190 Zeichen – passt in den MySQL-Index-Präfix) */
function mcc_cimd_url_ok(string $cid): bool {
    if (strlen($cid) > 190 || !preg_match('#^https://[a-z0-9.-]+/[A-Za-z0-9._~/%-]+$#', $cid)) return false;
    $p = parse_url($cid);
    if (!is_array($p) || isset($p['port']) || isset($p['query']) || isset($p['fragment']) || isset($p['user'])) return false;
    $h = strtolower((string)($p['host'] ?? ''));
    foreach (mcc_list_setting('mcc_cimd_hosts', MCC_DEFAULT_CIMD_HOSTS) as $a) if ($h === strtolower(trim($a))) return true;
    return false;
}
/** CIMD-Dokument holen + streng prüfen → Client-Zeile (angelegt/aktualisiert) oder null. $fetch(url) → net_fetch-förmige Antwort (Tests). */
function mcc_cimd_client(string $cid, ?callable $fetch = null): ?array {
    if (!mcc_cimd_url_ok($cid)) return null;
    mcc_schema();
    $db = site_db(); $now = mcc_now();
    $st = $db->prepare('SELECT * FROM mcc_clients WHERE client_id = ?'); $st->execute([$cid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row && (int)$row['created'] > $now - MCC_CIMD_TTL) { $row['redirects'] = json_decode((string)$row['redirects'], true) ?: []; return $row; }
    if (mcc_rate_over('cimd|' . $cid, 6)) { if ($row) $row['redirects'] = json_decode((string)$row['redirects'], true) ?: []; return $row ?: null; }   // gebremst: alte Fassung weiter nutzen
    try {
        $r = $fetch ? (array)$fetch($cid) : net_fetch($cid, ['timeout' => 5, 'connect' => 3, 'redirects' => 0, 'max' => 65536, 'headers' => ['Accept: application/json']]);
    } catch (Throwable $e) { $r = []; }
    $doc = (int)($r['code'] ?? 0) === 200 ? json_decode((string)($r['body'] ?? ''), true, 8) : null;
    if (!is_array($doc) || ($doc['client_id'] ?? null) !== $cid) return null;                       // Dokument muss sich selbst benennen
    if (($doc['token_endpoint_auth_method'] ?? 'none') !== 'none') return null;                    // nur öffentliche Clients
    $red = $doc['redirect_uris'] ?? null;
    if (!is_array($red) || !$red || count($red) > 5) return null;
    foreach ($red as $u) if (!is_string($u) || !mcc_redirect_allowed($u)) return null;
    $name = mcc_clean_text(is_string($doc['client_name'] ?? null) ? $doc['client_name'] : '', 80) ?: (string)parse_url($cid, PHP_URL_HOST);
    $json = json_encode(array_values($red), JSON_UNESCAPED_SLASHES);
    if ($row) $db->prepare('UPDATE mcc_clients SET name = ?, redirects = ?, created = ? WHERE id = ?')->execute([$name, $json, $now, (int)$row['id']]);
    else {
        $db->prepare('INSERT INTO mcc_clients (client_id, name, redirects, app_type, created, last_used) VALUES (?, ?, ?, ?, ?, 0)')->execute([$cid, $name, $json, 'web', $now]);
        audit('Claude-Konnektor: CIMD-Client erkannt', $name . ' (' . $cid . ')', 'info', ['id' => null, 'username' => '']);
    }
    $st->execute([$cid]); $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) $row['redirects'] = json_decode((string)$row['redirects'], true) ?: [];
    return $row ?: null;
}
function mcc_client(string $cid, ?callable $fetch = null): ?array {
    if (strncmp($cid, 'https://', 8) === 0) return mcc_cimd_client($cid, $fetch);
    if (!preg_match(MCC_CID_RE, $cid)) return null;
    mcc_schema();
    $st = site_db()->prepare('SELECT * FROM mcc_clients WHERE client_id = ?');
    $st->execute([$cid]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) return null;
    $c['redirects'] = json_decode((string)$c['redirects'], true) ?: [];
    return $c;
}
function mcc_client_by_id(int $id): ?array {
    mcc_schema();
    $st = site_db()->prepare('SELECT client_id FROM mcc_clients WHERE id = ?'); $st->execute([$id]);
    $cid = $st->fetchColumn();
    return $cid ? mcc_client((string)$cid) : null;
}

/** Registrierung → Antwort (RFC 7591 3.2.1). Wirft MccError (invalid_redirect_uri | invalid_client_metadata | …). */
function mcc_register(array $m): array {
    mcc_schema();
    $now = mcc_now();
    if (mcc_rate_over('reg|' . client_ip(), 10)) throw new MccError('slow_down', 'Zu viele Registrierungen – bitte gleich noch einmal.', 429);
    $red = $m['redirect_uris'] ?? null;
    if (!is_array($red) || !$red || count($red) > 5) throw new MccError('invalid_redirect_uri', 'redirect_uris: 1 bis 5 Adressen angeben.');
    $out = [];
    foreach ($red as $r) {
        if (!is_string($r) || !mcc_redirect_allowed($r)) throw new MccError('invalid_redirect_uri', 'Diese Rückleitungs-Adresse ist hier nicht erlaubt (nur https bzw. Loopback aus der Erlaubt-Liste der Webseite).');
        $out[] = $r;
    }
    $auth = $m['token_endpoint_auth_method'] ?? 'none';
    if ($auth !== 'none') throw new MccError('invalid_client_metadata', 'Nur öffentliche Clients: token_endpoint_auth_method muss „none“ sein (PKCE S256 ist Pflicht).');
    $gt = $m['grant_types'] ?? ['authorization_code'];
    if (!is_array($gt) || array_diff($gt, ['authorization_code', 'refresh_token']) || !in_array('authorization_code', $gt, true)) throw new MccError('invalid_client_metadata', 'grant_types: nur authorization_code und refresh_token.');
    $rt = $m['response_types'] ?? ['code'];
    if (!is_array($rt) || $rt !== ['code']) throw new MccError('invalid_client_metadata', 'response_types: nur „code“.');
    $type = $m['application_type'] ?? 'web';
    if (!in_array($type, ['web', 'native'], true)) throw new MccError('invalid_client_metadata', 'application_type: web oder native.');
    if (isset($m['scope']) && (!is_string($m['scope']) || array_diff(preg_split('/\s+/', trim($m['scope'])) ?: [], array_merge(array_keys(MCC_SCOPES), ['offline_access', '']))))
        throw new MccError('invalid_client_metadata', 'scope: unbekannter Scope.');
    $name = mcc_clean_text(is_string($m['client_name'] ?? null) ? $m['client_name'] : '', 80);
    if ($name === '') $name = 'Unbenannter MCP-Client';
    $db = site_db();
    $db->prepare('DELETE FROM mcc_clients WHERE last_used = 0 AND created < ?')->execute([$now - MCC_CLIENT_STALE]);   // nie benutzte Registrierungen aufräumen
    if ((int)$db->query('SELECT COUNT(*) FROM mcc_clients')->fetchColumn() >= MCC_MAX_CLIENTS)
        throw new MccError('temporarily_unavailable', 'Zu viele registrierte Clients – bitte in der Verwaltung alte entfernen.', 503);
    $cid = 'gnmc_' . bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO mcc_clients (client_id, name, redirects, app_type, created, last_used) VALUES (?, ?, ?, ?, ?, 0)')
        ->execute([$cid, $name, json_encode($out, JSON_UNESCAPED_SLASHES), $type, $now]);
    audit('Claude-Konnektor: Client registriert', $name . ' (' . $cid . ') → ' . implode(', ', array_map(fn($r) => (string)parse_url($r, PHP_URL_HOST), $out)), 'info', ['id' => null, 'username' => '']);
    return ['client_id' => $cid, 'client_id_issued_at' => $now, 'client_name' => $name, 'redirect_uris' => $out, 'token_endpoint_auth_method' => 'none',
        'grant_types' => ['authorization_code', 'refresh_token'],   // Refresh-Token gibt es immer (rotierend)
        'response_types' => ['code'], 'application_type' => $type];
}

/** Verwaltung: alle Clients mit Zahl aktiver Verbindungen */
function mcc_clients(): array {
    mcc_schema();
    $now = mcc_now();
    $rows = site_db()->query('SELECT * FROM mcc_clients ORDER BY id DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
    $st = site_db()->prepare("SELECT COUNT(DISTINCT family) FROM mcc_tokens WHERE client = ? AND kind = 'rt' AND revoked = 0 AND used = 0 AND expires > ?");
    foreach ($rows as &$r) { $r['redirects'] = json_decode((string)$r['redirects'], true) ?: []; $st->execute([(int)$r['id'], $now]); $r['active'] = (int)$st->fetchColumn(); }
    return $rows;
}
/** Client löschen (Verwaltung) – widerruft alle Token und Codes dieses Clients */
function mcc_client_delete(int $id, ?array $by = null): bool {
    $c = mcc_client_by_id($id);
    if (!$c) return false;
    $db = site_db();
    $db->prepare('UPDATE mcc_tokens SET revoked = ? WHERE client = ? AND revoked = 0')->execute([mcc_now(), $id]);
    $db->prepare('DELETE FROM mcc_codes WHERE client = ?')->execute([$id]);
    $db->prepare('DELETE FROM mcc_clients WHERE id = ?')->execute([$id]);
    audit('Claude-Konnektor: Client gelöscht', $c['name'] . ' (' . $c['client_id'] . ') – alle Zugriffe widerrufen', 'security', $by);
    return true;
}

// ---------------------------------------------------------------- Autorisierung

/** Darf dieses Konto diesen Endpunkt freigeben? '' = ja, sonst deutscher Grund (ohne Geheimnisse) */
function mcc_user_block(?array $u, string $ep, bool $session = true): string {
    if (!$u || empty($u['id'])) return 'Bitte anmelden.';
    if (!empty($u['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    if (isset($u['active']) && !(int)$u['active']) return 'Dieses Konto ist gesperrt.';
    require_once __DIR__ . '/oidc.php';
    if (oidc_user_banned((int)$u['id'])) return 'Dieses Konto ist gesperrt.';
    $perm = MCC_ENDPOINTS[$ep][2] ?? null;
    if ($perm === null) return 'Unbekannter Endpunkt.';
    if ($perm !== '' && !in_array($perm, (array)($u['permissions'] ?? []), true)) return 'Deinem Konto fehlt das Recht „' . (PERMISSIONS[$perm][0] ?? $perm) . '“.';
    if (in_array($ep, MCC_OWNER_ONLY, true)) {   // 🛠 Server-Aktionen: nur die Besitzerin – das Recht allein genügt nie
        $own = auth_account();
        if (!$own || (int)$own['id'] !== (int)$u['id']) return 'Diesen Konnektor darf nur die Besitzerin der Webseite verbinden.';
    }
    if ($ep === 'mail') {   // 📬 GhostMail: zusätzlich ein EIGENES Postfach (nie das geteilte Admin-Postfach) – gilt bei Zustimmung und bei jedem Aufruf
        require_once __DIR__ . '/mcpconn_mail.php';
        if (($why = mccmail_block($u)) !== '') return $why;
    }
    if (!user_has_2fa($u)) return 'Für Claude-Konnektoren brauchst du eine Zwei-Faktor-Anmeldung (Authenticator-App, Passkey oder Sicherheitsschlüssel) – unter „Mein Konto“ einrichten.';
    if ($session) {   // DIESE Anmeldung muss den zweiten Faktor bewiesen haben (nicht nur das Konto ihn besitzen) und die Sicherheitsstufe erfüllen
        $f = $_SESSION['auth']['factors'] ?? null;
        $proved = is_array($f) && (sec_done_types($f) || twofa_rec_counts($u)) && twofa_pk_outside_reason($u) === '';
        if (!$proved || !sec_session_ok($u)) return 'Diese Anmeldung hat deinen zweiten Faktor nicht bewiesen – bitte abmelden und mit 2FA (oder Passkey) neu anmelden, erst dann lässt sich ein Claude-Konnektor erlauben.';
    }
    return '';
}

/**
 * authorize-Anfrage prüfen. → ['client', 'endpoint', 'resource', 'scopes', 'redirect', 'state', 'challenge']
 * Wirft InvalidArgumentException, solange die Rückleitung nicht geprüft ist (dann NIE weiterleiten), danach MccError (→ Fehler an die Rückleitung).
 */
function mcc_check_authorize(array $q): array {
    $c = mcc_client((string)($q['client_id'] ?? ''));
    if (!$c) throw new InvalidArgumentException('Unbekannter Client (client_id). Bitte den Konnektor in Claude neu verbinden.');
    $red = (string)($q['redirect_uri'] ?? '');
    $ok = false;
    foreach ($c['redirects'] as $r) if (mcc_redirect_match((string)$r, $red)) { $ok = true; break; }
    if (!$ok || !mcc_redirect_allowed($red)) throw new InvalidArgumentException('Diese Rückleitungs-Adresse ist für den Client nicht eingetragen.');
    $state = mb_substr((string)($q['state'] ?? ''), 0, 500);
    $base = ['client' => $c, 'redirect' => $red, 'state' => $state];
    if ((string)($q['response_type'] ?? '') !== 'code') throw new MccError('unsupported_response_type', 'Nur response_type=code.');
    $ch = (string)($q['code_challenge'] ?? '');
    if ((string)($q['code_challenge_method'] ?? '') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43}$/', $ch)) throw new MccError('invalid_request', 'PKCE ist Pflicht: code_challenge (S256).');
    $want = array_values(array_filter(preg_split('/[\s+]+/', trim((string)($q['scope'] ?? ''))) ?: [], fn($s) => $s !== '' && $s !== 'offline_access'));
    if (array_diff($want, array_keys(MCC_SCOPES))) throw new MccError('invalid_scope', 'Unbekannter Scope.');
    $res = (string)($q['resource'] ?? '');
    $ep = $res !== '' ? mcc_resource_endpoint($res) : '';
    if ($res !== '' && $ep === '') throw new MccError('invalid_target', 'Unbekannte Ressource (resource).');
    if ($ep === '') {   // ohne resource nur, wenn die Scopes eindeutig zu EINEM Endpunkt gehören
        $eps = array_values(array_unique(array_map(fn($s) => MCC_SCOPES[$s][0], $want)));
        if (count($eps) !== 1) throw new MccError('invalid_target', 'Bitte die Ressource (resource) angeben.');
        $ep = $eps[0];
    }
    foreach ($want as $s) if (MCC_SCOPES[$s][0] !== $ep) throw new MccError('invalid_scope', 'Scope „' . $s . '“ gehört nicht zu dieser Ressource.');
    $scopes = $want ?: MCC_ENDPOINTS[$ep][3];
    $scopes = array_values(array_intersect(MCC_ENDPOINTS[$ep][3], $scopes));   // feste Reihenfolge
    return $base + ['endpoint' => $ep, 'resource' => mcc_resource($ep), 'scopes' => $scopes, 'challenge' => $ch];
}
/** Rückleitung mit Parametern (immer mit iss, RFC 9207, und state) */
function mcc_redirect_url(string $red, array $p, string $state): string {
    if ($state !== '') $p['state'] = $state;
    $p['iss'] = mcc_issuer();
    return $red . (strpos($red, '?') === false ? '?' : '&') . http_build_query($p);
}

/** Zustimmung erteilt → Code (5 min, einmalig) */
function mcc_issue_code(array $req, array $u): string {
    mcc_schema();
    $now = mcc_now();
    $code = mcc_b64url(random_bytes(32));
    $db = site_db();
    $db->prepare('DELETE FROM mcc_codes WHERE expires < ?')->execute([$now - 3600]);
    $db->prepare('INSERT INTO mcc_codes (code_hash, client, user_id, endpoint, resource, scopes, redirect, challenge, family, expires, used) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)')
        ->execute([mcc_hash($code), (int)$req['client']['id'], (int)$u['id'], $req['endpoint'], $req['resource'], implode(' ', $req['scopes']), $req['redirect'], $req['challenge'],
            bin2hex(random_bytes(16)), $now + MCC_CODE_TTL]);
    audit('Claude-Konnektor: Zugriff erlaubt', $req['client']['name'] . ' → ' . MCC_ENDPOINTS[$req['endpoint']][1] . ' (' . implode(' ', $req['scopes']) . ')', 'security', $u);
    ks_access((int)$u['id'], 'access_mcp');
    return $code;
}

// ---------------------------------------------------------------- Token-Endpunkt

/** neues Paar (Zugriff + Erneuerung) in einer Familie */
function mcc_pair(array $base): array {
    $now = mcc_now();
    $at = 'gnmat_' . mcc_b64url(random_bytes(32));
    $rt = 'gnmrt_' . mcc_b64url(random_bytes(32));
    $ins = site_db()->prepare('INSERT INTO mcc_tokens (hash, kind, family, client, user_id, endpoint, resource, scopes, created, expires, used, revoked, last_used) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0)');
    $ins->execute([mcc_hash($at), 'at', $base['family'], (int)$base['client'], (int)$base['user_id'], $base['endpoint'], $base['resource'], $base['scopes'], $now, $now + MCC_AT_TTL]);
    $ins->execute([mcc_hash($rt), 'rt', $base['family'], (int)$base['client'], (int)$base['user_id'], $base['endpoint'], $base['resource'], $base['scopes'], $now, $now + MCC_RT_TTL]);
    site_db()->prepare('UPDATE mcc_clients SET last_used = ? WHERE id = ?')->execute([$now, (int)$base['client']]);
    return ['access_token' => $at, 'token_type' => 'Bearer', 'expires_in' => MCC_AT_TTL, 'refresh_token' => $rt, 'scope' => $base['scopes']];
}
function mcc_revoke_family(string $family, string $why, ?array $by = null): int {
    if ($family === '') return 0;
    $st = site_db()->prepare('UPDATE mcc_tokens SET revoked = ? WHERE family = ? AND revoked = 0');
    $st->execute([mcc_now(), $family]);
    $n = $st->rowCount();
    site_db()->prepare('UPDATE mcc_codes SET used = 1 WHERE family = ?')->execute([$family]);
    if ($n) audit('Claude-Konnektor: Zugriff widerrufen', $why . ' (Verbindung ' . mcc_tag($family) . ')', 'security', $by ?? ['id' => null, 'username' => '']);
    return $n;
}

/** POST /mcp/oauth/token (form-urlencoded) → Antwort; wirft MccError */
function mcc_token(array $p): array {
    mcc_schema();
    $now = mcc_now();
    $c = mcc_client((string)($p['client_id'] ?? ''));
    if (!$c) throw new MccError('invalid_client', 'Unbekannter Client.', 401);
    $gt = (string)($p['grant_type'] ?? '');
    $db = site_db();
    if ($gt === 'authorization_code') {
        $st = $db->prepare('SELECT * FROM mcc_codes WHERE code_hash = ? AND client = ?');
        $st->execute([mcc_hash((string)($p['code'] ?? '')), (int)$c['id']]);
        $code = $st->fetch(PDO::FETCH_ASSOC);
        if (!$code || (int)$code['expires'] < $now) throw new MccError('invalid_grant', 'Code ungültig oder abgelaufen.');
        if ((int)$code['used']) {   // Wiederverwendung ⇒ möglicher Diebstahl: alles aus diesem Code widerrufen
            mcc_revoke_family((string)$code['family'], 'Code wurde zweimal eingelöst');
            throw new MccError('invalid_grant', 'Code wurde schon benutzt.');
        }
        $up = $db->prepare('UPDATE mcc_codes SET used = 1 WHERE id = ? AND used = 0');   // ein Schritt: zwei gleichzeitige Einlösungen können nicht beide gewinnen
        $up->execute([(int)$code['id']]);
        if ($up->rowCount() !== 1) { mcc_revoke_family((string)$code['family'], 'Code gleichzeitig zweimal eingelöst'); throw new MccError('invalid_grant', 'Code wurde schon benutzt.'); }
        if ((string)($p['redirect_uri'] ?? '') !== (string)$code['redirect']) throw new MccError('invalid_grant', 'redirect_uri passt nicht.');
        $ver = (string)($p['code_verifier'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $ver) || !hash_equals((string)$code['challenge'], mcc_b64url(hash('sha256', $ver, true)))) throw new MccError('invalid_grant', 'PKCE-Prüfung fehlgeschlagen.');
        if (isset($p['resource']) && (string)$p['resource'] !== '' && mcc_resource_endpoint((string)$p['resource']) !== $code['endpoint']) throw new MccError('invalid_target', 'Ressource passt nicht zum Code.');
        $u = user_load((int)$code['user_id']);
        if (($why = mcc_user_block($u, (string)$code['endpoint'], false)) !== '') throw new MccError('invalid_grant', $why);
        $out = mcc_pair(['family' => (string)$code['family'], 'client' => (int)$c['id'], 'user_id' => (int)$code['user_id'], 'endpoint' => (string)$code['endpoint'],
            'resource' => (string)$code['resource'], 'scopes' => (string)$code['scopes']]);
        audit('Claude-Konnektor: Token ausgegeben', $c['name'] . ' → ' . MCC_ENDPOINTS[$code['endpoint']][1] . ' (Verbindung ' . mcc_tag((string)$code['family']) . ')', 'info', $u);
        return $out;
    }
    if ($gt === 'refresh_token') {
        $rt = (string)($p['refresh_token'] ?? '');
        if (!preg_match(MCC_TOKEN_RE, $rt)) throw new MccError('invalid_grant', 'Refresh-Token ungültig.');
        $st = $db->prepare("SELECT * FROM mcc_tokens WHERE hash = ? AND kind = 'rt'");
        $st->execute([mcc_hash($rt)]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t || (int)$t['client'] !== (int)$c['id']) throw new MccError('invalid_grant', 'Refresh-Token ungültig.');
        if ((int)$t['revoked']) throw new MccError('invalid_grant', 'Zugriff wurde widerrufen.');
        if ((int)$t['used']) {   // altes (schon getauschtes) Refresh-Token ⇒ Diebstahl möglich: ganze Verbindung widerrufen
            mcc_revoke_family((string)$t['family'], 'Altes Refresh-Token erneut benutzt');
            throw new MccError('invalid_grant', 'Refresh-Token wurde schon benutzt – Verbindung aus Sicherheitsgründen getrennt.');
        }
        if ((int)$t['expires'] < $now) throw new MccError('invalid_grant', 'Refresh-Token abgelaufen.');
        if (isset($p['resource']) && (string)$p['resource'] !== '' && mcc_resource_endpoint((string)$p['resource']) !== $t['endpoint']) throw new MccError('invalid_target', 'Ressource passt nicht.');
        $scopes = explode(' ', (string)$t['scopes']);
        if (isset($p['scope']) && trim((string)$p['scope']) !== '') {   // nur verkleinern, nie erweitern
            $want = array_values(array_filter(preg_split('/\s+/', trim((string)$p['scope'])) ?: [], fn($s) => $s !== 'offline_access'));
            if (array_diff($want, $scopes)) throw new MccError('invalid_scope', 'Mehr Rechte als erteilt.');
            if ($want) $scopes = array_values(array_intersect($scopes, $want));
        }
        $upd = $db->prepare('UPDATE mcc_tokens SET used = ? WHERE id = ? AND used = 0');
        $upd->execute([$now, (int)$t['id']]);
        if ($upd->rowCount() !== 1) { mcc_revoke_family((string)$t['family'], 'Refresh-Token gleichzeitig doppelt benutzt'); throw new MccError('invalid_grant', 'Refresh-Token wurde schon benutzt.'); }
        $u = user_load((int)$t['user_id']);
        if (($why = mcc_user_block($u, (string)$t['endpoint'], false)) !== '') { mcc_revoke_family((string)$t['family'], 'Konto erfüllt die Bedingungen nicht mehr'); throw new MccError('invalid_grant', $why); }
        $db->prepare("UPDATE mcc_tokens SET revoked = ? WHERE family = ? AND kind = 'at' AND revoked = 0")->execute([$now, (string)$t['family']]);   // alte Zugriffs-Token der Familie enden
        return mcc_pair(['family' => (string)$t['family'], 'client' => (int)$c['id'], 'user_id' => (int)$t['user_id'], 'endpoint' => (string)$t['endpoint'],
            'resource' => (string)$t['resource'], 'scopes' => implode(' ', $scopes)]);
    }
    throw new MccError('unsupported_grant_type', 'Nur authorization_code und refresh_token.');
}

/** RFC 7009: Token widerrufen (ganze Verbindung). Antwortet immer gleich – verrät nicht, ob es das Token gab. */
function mcc_revoke_token(string $tok, string $cid = ''): void {
    if (!preg_match(MCC_TOKEN_RE, $tok)) return;
    mcc_schema();
    $st = site_db()->prepare('SELECT family, client FROM mcc_tokens WHERE hash = ?');
    $st->execute([mcc_hash($tok)]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t) return;
    $c = $cid !== '' ? mcc_client($cid) : null;
    if ($cid !== '' && (!$c || (int)$c['id'] !== (int)$t['client'])) return;   // fremder Client darf nicht widerrufen
    mcc_revoke_family((string)$t['family'], 'Widerruf durch den Client');
}

// ---------------------------------------------------------------- Prüfung an den Endpunkten

/**
 * Bearer-Token für Endpunkt $ep prüfen → ['user', 'scopes', 'client', 'family', 'endpoint'].
 * Wirft MccError: 401 (fehlt/ungültig/abgelaufen/falscher Endpunkt) oder 403 (Recht/Konto).
 */
function mcc_auth(string $ep, string $authHeader): array {
    if (!preg_match('/^Bearer\s+(\S+)$/i', trim($authHeader), $m)) throw new MccError('', 'Anmeldung erforderlich.', 401);
    $tok = $m[1];
    if (!preg_match(MCC_TOKEN_RE, $tok) || strpos($tok, 'gnmat_') !== 0) throw new MccError('invalid_token', 'Token ungültig.', 401);
    mcc_schema();
    $now = mcc_now();
    $st = site_db()->prepare("SELECT * FROM mcc_tokens WHERE hash = ? AND kind = 'at'");
    $st->execute([mcc_hash($tok)]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t || (int)$t['revoked'] || (int)$t['expires'] < $now) throw new MccError('invalid_token', 'Token ungültig oder abgelaufen.', 401);
    // Audience (RFC 8707): nur für genau diesen Endpunkt ausgestellt
    if ((string)$t['endpoint'] !== $ep || mcc_resource_endpoint((string)$t['resource']) !== $ep) throw new MccError('invalid_token', 'Token gilt nicht für diesen Endpunkt.', 401);
    $u = user_load((int)$t['user_id']);
    if (($why = mcc_user_block($u, $ep, false)) !== '') throw new MccError('access_denied', $why, 403);   // kein insufficient_scope: neu anmelden hilft hier nicht
    $c = mcc_client_by_id((int)$t['client']);
    if (!$c) throw new MccError('invalid_token', 'Client gibt es nicht mehr.', 401);
    if ($now - (int)$t['last_used'] > 60) site_db()->prepare('UPDATE mcc_tokens SET last_used = ? WHERE id = ?')->execute([$now, (int)$t['id']]);
    return ['user' => $u, 'scopes' => array_values(array_filter(explode(' ', (string)$t['scopes']))), 'client' => $c, 'family' => (string)$t['family'], 'endpoint' => $ep];
}

// ---------------------------------------------------------------- Übersicht & Widerruf (Konto / Verwaltung)

/** aktive Verbindungen (je Familie) eines Kontos oder aller (uid 0, Verwaltung) */
function mcc_connections(int $uid = 0): array {
    mcc_schema();
    $now = mcc_now();
    $sql = "SELECT t.family, t.client, t.user_id, t.endpoint, t.scopes, MIN(t.created) AS since, MAX(t.last_used) AS last_used, c.name AS client_name
            FROM mcc_tokens t LEFT JOIN mcc_clients c ON c.id = t.client WHERE t.revoked = 0 AND t.expires > ?" . ($uid > 0 ? ' AND t.user_id = ?' : '') . '
            GROUP BY t.family, t.client, t.user_id, t.endpoint, t.scopes, c.name ORDER BY since DESC LIMIT 300';
    $st = site_db()->prepare($sql);
    $st->execute($uid > 0 ? [$now, $uid] : [$now]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $f = (string)$r['family'];
        if (isset($out[$f])) continue;
        $out[$f] = ['family' => $f, 'tag' => mcc_tag($f), 'client' => (int)$r['client'], 'client_name' => (string)($r['client_name'] ?? '?'), 'user_id' => (int)$r['user_id'],
            'endpoint' => (string)$r['endpoint'], 'scopes' => (string)$r['scopes'], 'since' => (int)$r['since'], 'last_used' => (int)$r['last_used']];
    }
    return array_values($out);
}
/** Konto: eine Verbindung (Kennung aus mcc_connections, „tag“) oder alle ('' ) widerrufen → Anzahl Verbindungen */
function mcc_revoke_user(int $uid, string $tag = '', ?array $by = null): int {
    $n = 0;
    foreach (mcc_connections($uid) as $c) {
        if ($tag !== '' && !hash_equals($c['tag'], $tag)) continue;
        if (mcc_revoke_family($c['family'], $tag === '' ? 'Alle Claude-Zugriffe des Kontos widerrufen' : 'Verbindung „' . $c['client_name'] . '“ getrennt', $by)) $n++;
    }
    site_db()->prepare('UPDATE mcc_codes SET used = 1 WHERE user_id = ?')->execute([$uid]);
    return $n;
}
/** Verwaltung: ALLE Claude-Zugriffe aller Konten widerrufen → Anzahl Token */
function mcc_revoke_all(?array $by = null): int {
    mcc_schema();
    $st = site_db()->prepare('UPDATE mcc_tokens SET revoked = ? WHERE revoked = 0');
    $st->execute([mcc_now()]);
    site_db()->exec('UPDATE mcc_codes SET used = 1');
    $n = $st->rowCount();
    audit('Claude-Konnektor: ALLE Zugriffe widerrufen', $n . ' Token', 'security', $by);
    return $n;
}
/** Verwaltung: Erlaubt-Listen speichern (geprüft) */
function mcc_settings_save(string $redirects, string $origins, ?array $by = null): string {
    $r = array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', $redirects) ?: [])));
    $o = array_values(array_filter(array_map('trim', preg_split('/[\r\n]+/', $origins) ?: [])));
    if (!$r || count($r) > 10) throw new InvalidArgumentException('Rückleitungen: 1 bis 10 Adressen.');
    foreach ($r as $x) {
        $p = parse_url($x);
        if (!is_array($p) || isset($p['fragment']) || strlen($x) > 300 || preg_match('/[\s"\'<>\\\\]/', $x) || (($p['scheme'] ?? '') !== 'https' && mcc_loopback($x) === null) || empty($p['host']))
            throw new InvalidArgumentException('Rückleitung „' . mb_substr($x, 0, 80) . '“: nur https:// oder http://localhost|127.0.0.1 (Claude Code).');
    }
    if (count($o) > 10) throw new InvalidArgumentException('Herkunft: höchstens 10 Einträge.');
    foreach ($o as $x) if (!preg_match('#^https://[a-z0-9.-]{3,200}(:\d{2,5})?$#i', $x)) throw new InvalidArgumentException('Herkunft „' . mb_substr($x, 0, 80) . '“: nur https://host.');
    set_setting('mcc_redirects', implode("\n", $r));
    set_setting('mcc_origins', implode("\n", $o));
    audit('Claude-Konnektor: Einstellungen', 'Rückleitungen: ' . implode(', ', $r) . ' · Herkunft: ' . implode(', ', $o), 'security', $by);
    return 'Gespeichert.';
}
