<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * AT-Protokoll-Client mit dauerhafter Verbindung (gemeinsamer Kern, erste Nutzung: ghostsky.php). Nur LESEN. Eigene Umsetzung.
 * Baut auf inc/modules/atproto_oauth.php auf (Auflösung, Anmeldeserver, DPoP); dessen Nachweis-Weg für GhostLabels bleibt unverändert.
 *
 *  - Vertraulicher Client (private_key_jwt, ES256): laut atproto.com/specs/oauth dürfen Sitzungen dann unbegrenzt laufen
 *    (öffentliche Clients: höchstens 2 Wochen). Client-Schlüssel verschlüsselt in den Einstellungen, öffentlich nur das JWK.
 *  - Umfang: feingranular nach atproto.com/specs/permission – genau die Lese-Aufrufe aus ATPC_READ beim Bluesky-AppView,
 *    keine transition:-Umfänge, keine Schreibrechte.
 *  - Token und DPoP-Schlüssel nur verschlüsselt (Zweck „atproto_client“) in atpc_session; nie an den Browser, ins Protokoll oder in Fehlertexte.
 *  - Abrufe nur an den PDS des Kontos (Weiterleitung an den AppView per Kopf atproto-proxy), nur mit GET und nur Aufrufe aus ATPC_READ.
 * Zum Verständnis gelesen (keine Code-Übernahme): atproto.com/specs/oauth, /permission, /xrpc; RFC 7009, 7523, 9126, 9449.
 */
require_once __DIR__ . '/atproto_oauth.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over (Bremse je Minute)

/** code: 'expired' (neu verbinden) · 'rate' · 'gone' (nicht gefunden) · '' */
class AtpcError extends AtpError {
    public function __construct(string $msg, public string $why = '') { parent::__construct($msg); }
}

const ATPC_APPVIEW = 'did:web:api.bsky.app#bsky_appview';
/** Erlaubte Aufrufe → Sekunden im Zwischenspeicher. Nichts anderes wird je abgerufen. */
const ATPC_READ = [
    'app.bsky.actor.getPreferences' => 120, 'app.bsky.actor.getProfile' => 60, 'app.bsky.actor.searchActors' => 60,
    'app.bsky.bookmark.getBookmarks' => 30,
    'app.bsky.feed.getActorFeeds' => 120, 'app.bsky.feed.getActorLikes' => 30, 'app.bsky.feed.getAuthorFeed' => 30, 'app.bsky.feed.getFeed' => 30,
    'app.bsky.feed.getFeedGenerators' => 300, 'app.bsky.feed.getListFeed' => 30, 'app.bsky.feed.getPostThread' => 30, 'app.bsky.feed.getPosts' => 60,
    'app.bsky.feed.getTimeline' => 20, 'app.bsky.feed.searchPosts' => 60,
    'app.bsky.graph.getList' => 60, 'app.bsky.graph.getLists' => 120,
    'app.bsky.notification.listNotifications' => 30,
    'app.bsky.unspecced.getPopularFeedGenerators' => 300, 'app.bsky.unspecced.getTrendingTopics' => 300,
];
/** nur im Umfang, nie selbst aufgerufen: der PDS verlangt es zusätzlich für getFeed */
const ATPC_SCOPE_ONLY = ['app.bsky.feed.getFeedSkeleton'];
const ATPC_MAX_ACCOUNTS = 5;
const ATPC_MAX_BODY = 4194304;
const ATPC_FLOW_TTL = 600;
const ATPC_RATE = 120;            // Abrufe je Konto und Minute
const ATPC_LOCK_TTL = 60;         // länger als ATP_DEADLINE

function atpc_now(): int { return (int)($GLOBALS['__atpc_now'] ?? time()); }
function atpc_q(string $sql, array $p = []): PDOStatement { $s = site_db()->prepare($sql); $s->execute($p); return $s; }
function atpc_row(string $sql, array $p = []): ?array { $s = atpc_q($sql, $p); $r = $s->fetch(PDO::FETCH_ASSOC); $s->closeCursor(); return $r ?: null; }

// ---------------------------------------------------------------- Client-Angaben und Schlüssel
/** https-Adresse der Webseite (client_id und Rücksprung) */
function atpc_site(): string {
    $s = rtrim(trim(setting('site_url', '')), '/');
    if (preg_match('#^https://[a-z0-9.-]+$#Di', $s)) return strtolower($s);
    require_once __DIR__ . '/domains.php';
    $m = (string)(dom_cfg()['main'] ?? '');
    if ($m === '') $m = preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    return preg_match('/^[a-z0-9.-]{1,253}$/D', $m) ? 'https://' . $m : 'https://localhost';
}
function atpc_client_id(): string { return atpc_site() . '/atproto-client.json'; }
function atpc_redirect(): string { return atpc_site() . '/atproto-cb.php'; }
function atpc_scope(): string {
    $l = array_merge(array_keys(ATPC_READ), ATPC_SCOPE_ONLY);
    sort($l, SORT_STRING);
    return 'atproto rpc?lxm=' . implode('&lxm=', $l) . '&aud=' . str_replace('#', '%23', ATPC_APPVIEW);
}
/** Client-Schlüssel ['pem', 'kid']; $create legt ihn beim ersten Verbinden an */
function atpc_client_key(bool $create = false): ?array {
    for ($i = 0; $i < 2; $i++) {
        $s = atpc_row('SELECT value FROM settings WHERE key = ?', ['atpc_client_key']);
        if ($s) {
            $k = crypto_decrypt('atproto_client', (string)$s['value']);
            if (is_array($k) && isset($k['pem'], $k['kid'])) return $k;
            if (!$create) return null;
            atpc_q('DELETE FROM settings WHERE key = ? AND value = ?', ['atpc_client_key', $s['value']]);   // Schlüsseldatei verloren → neu
        }
        if (!$create) return null;
        // INSERT OR IGNORE: bei gleichzeitigem ersten Verbinden gewinnt einer, alle lesen denselben
        atpc_q('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)', ['atpc_client_key', crypto_encrypt('atproto_client', ['pem' => atp_key_new(), 'kid' => bin2hex(random_bytes(8))])]);
    }
    return null;
}
/** öffentliches JWK zum Schlüssel */
function atpc_jwk(array $k): array {
    $key = openssl_pkey_get_private($k['pem']);
    $ec = $key ? (openssl_pkey_get_details($key)['ec'] ?? null) : null;
    if (!$ec) throw new AtpcError('Schlüssel unlesbar.');
    $pad = fn(string $b) => atp_b64(str_pad($b, 32, "\0", STR_PAD_LEFT));
    return ['kty' => 'EC', 'crv' => 'P-256', 'x' => $pad($ec['x']), 'y' => $pad($ec['y']), 'kid' => $k['kid'], 'use' => 'sig', 'alg' => 'ES256'];
}
/** öffentliche Angaben zum Client (atproto-client.json) oder null, solange nie verbunden wurde */
function atpc_metadata(): ?array {
    $k = atpc_client_key();
    if (!$k) return null;
    return ['client_id' => atpc_client_id(), 'client_name' => 'GhostNode', 'client_uri' => atpc_site() . '/', 'application_type' => 'web',
        'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'scope' => atpc_scope(), 'redirect_uris' => [atpc_redirect()],
        'dpop_bound_access_tokens' => true, 'token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_signing_alg' => 'ES256',
        'jwks' => ['keys' => [atpc_jwk($k)]]];
}
/** Nachweis des Clients gegenüber dem Anmeldeserver (RFC 7523) – je Anfrage neu (jti einmalig) */
function atpc_assertion(string $issuer): array {
    $k = atpc_client_key();
    if (!$k) throw new AtpcError('Schlüssel unlesbar.');
    $now = time();
    $in = atp_b64(json_encode(['alg' => 'ES256', 'typ' => 'JWT', 'kid' => $k['kid']])) . '.'
        . atp_b64(json_encode(['iss' => atpc_client_id(), 'sub' => atpc_client_id(), 'aud' => $issuer, 'jti' => atp_b64(random_bytes(18)), 'iat' => $now, 'exp' => $now + 60], JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($in, $der, $k['pem'], OPENSSL_ALGO_SHA256)) throw new AtpcError('Signieren fehlgeschlagen.');
    return ['client_id' => atpc_client_id(), 'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $in . '.' . atp_b64(atp_der_to_raw($der))];
}
/** POST an den Anmeldeserver mit Client-Nachweis und DPoP; genau eine Wiederholung für die Nonce → ['code', 'json'] */
function atpc_as_post(string $url, string $issuer, array $params, string $pem, string &$nonce, float $deadline): array {
    for ($try = 0; ; $try++) {
        $r = atp_fetch('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'DPoP: ' . atp_dpop($pem, 'POST', $url, $nonce)],
            http_build_query($params + atpc_assertion($issuer), '', '&', PHP_QUERY_RFC3986), $deadline);
        $j = json_decode($r['body'], true);
        $j = is_array($j) ? $j : [];
        $new = (string)($r['headers']['dpop-nonce'] ?? '');
        if (!preg_match('/^[\x21-\x7e]{1,500}$/D', $new)) $new = '';
        if ($new !== '') $nonce = $new;
        if ($try > 0 || $new === '' || !in_array($r['code'], [400, 401], true) || ($j['error'] ?? '') !== 'use_dpop_nonce') return ['code' => $r['code'], 'json' => $j];
    }
}
function atpc_server(string $pds, float $dl): array {
    $as = atp_auth_server($pds, $dl);
    if (!$as['confidential']) throw new AtpcError('Der Anmeldeserver unterstützt diese Art der Verbindung nicht.');
    return $as;
}

// ---------------------------------------------------------------- Verbinden
/** Schritt 1 → Adresse beim Anmeldeserver. $sess bindet den Ablauf an diese Sitzung. */
function atpc_start(int $uid, string $input, string $sess): string {
    if ($uid <= 0 || $sess === '') throw new AtpcError('Bitte neu anmelden.');
    if (nw_rate_over('atpc-start|' . $uid, 10)) throw new AtpcError('Zu viele Versuche – bitte kurz warten.', 'rate');
    $dl = microtime(true) + ATP_DEADLINE;
    $id = atp_identity($input, $dl);
    if (!atpc_row('SELECT id FROM atpc_session WHERE user_id = ? AND did = ?', [$uid, $id['did']])
        && (int)atpc_row('SELECT COUNT(*) AS n FROM atpc_session WHERE user_id = ?', [$uid])['n'] >= ATPC_MAX_ACCOUNTS)
        throw new AtpcError('Mehr als ' . ATPC_MAX_ACCOUNTS . ' Konten lassen sich nicht verbinden.');
    $as = atpc_server($id['pds'], $dl);
    atpc_client_key(true);
    $pem = atp_key_new();
    $state = atp_b64(random_bytes(32));
    $verifier = atp_b64(random_bytes(48));
    $nonce = '';
    $r = atpc_as_post($as['par'], $as['issuer'], ['redirect_uri' => atpc_redirect(), 'response_type' => 'code', 'scope' => atpc_scope(), 'state' => $state,
        'code_challenge' => atp_b64(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256', 'login_hint' => $id['handle']], $pem, $nonce, $dl);
    $uri = $r['json']['request_uri'] ?? null;
    if (!in_array($r['code'], [200, 201], true) || !is_string($uri) || $uri === '' || strlen($uri) > 2000) throw new AtpcError('Der Anmeldeserver hat die Anfrage abgelehnt.');
    atpc_q('DELETE FROM atpc_flow WHERE expires < ? OR user_id = ?', [atpc_now(), $uid]);
    atpc_q('INSERT INTO atpc_flow (state, user_id, sess, data, expires) VALUES (?, ?, ?, ?, ?)', [hash('sha256', $state), $uid, hash('sha256', $sess),
        crypto_encrypt('atproto_client', ['did' => $id['did'], 'verifier' => $verifier, 'key' => $pem, 'nonce' => $nonce, 'issuer' => $as['issuer'], 'token' => $as['token'], 'redirect' => atpc_redirect()]),
        atpc_now() + ATPC_FLOW_TTL]);
    return $as['authorize'] . (strpos($as['authorize'], '?') === false ? '?' : '&') . http_build_query(['client_id' => atpc_client_id(), 'request_uri' => $uri], '', '&', PHP_QUERY_RFC3986);
}

/** Token-Antwort prüfen → zu speichernde Werte */
function atpc_token_data(array $r, string $did, string $pem): array {
    $j = $r['json'];
    $s = fn(string $k) => is_string($j[$k] ?? null) ? $j[$k] : '';
    $scope = preg_split('/\s+/', $s('scope'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ($r['code'] !== 200 || strcasecmp($s('token_type'), 'DPoP') !== 0 || !in_array('atproto', $scope, true)) throw new AtpcError('Die Anmeldung ist fehlgeschlagen.');
    // mehr als angefragt (Schreiben, Übergangs-Umfänge) wird nicht angenommen
    foreach ($scope as $x) if ($x !== 'atproto' && !str_starts_with($x, 'rpc')) throw new AtpcError('Der Anmeldeserver wollte mehr Rechte vergeben als angefragt.');
    if (!hash_equals($did, $s('sub'))) throw new AtpcError('Angemeldet wurde ein anderes Konto als angegeben.');
    foreach (['access_token', 'refresh_token'] as $k) if (!preg_match('/^[\x21-\x7e]{1,8000}$/D', $s($k))) throw new AtpcError('Die Anmeldung ist fehlgeschlagen.');
    $ttl = is_int($j['expires_in'] ?? null) ? max(60, min(3600, $j['expires_in'])) : 300;
    return ['access' => $s('access_token'), 'refresh' => $s('refresh_token'), 'key' => $pem, 'exp' => atpc_now() + $ttl];
}

/** Schritt 2: Rückkehr. state einmalig und an Konto + Sitzung gebunden. → ['id', 'did', 'handle'] */
function atpc_finish(int $uid, array $q, string $sess): array {
    $str = fn(string $k) => is_string($q[$k] ?? null) ? $q[$k] : '';
    $h = hash('sha256', $str('state'));
    $row = $sess !== '' && $str('state') !== '' ? atpc_row('SELECT * FROM atpc_flow WHERE state = ? AND user_id = ? AND sess = ? AND expires >= ?', [$h, $uid, hash('sha256', $sess), atpc_now()]) : null;
    if (!$row || atpc_q('DELETE FROM atpc_flow WHERE state = ?', [$h])->rowCount() !== 1) throw new AtpcError('Die Anmeldung ist abgelaufen – bitte neu beginnen.');
    $f = crypto_decrypt('atproto_client', (string)$row['data']);
    if (!is_array($f)) throw new AtpcError('Die Anmeldung ist abgelaufen – bitte neu beginnen.');
    if (!hash_equals((string)$f['issuer'], $str('iss'))) throw new AtpcError('Die Antwort kam nicht vom erwarteten Anmeldeserver.');
    $code = $str('code');
    if ($str('error') !== '' || $code === '' || strlen($code) > 2000) throw new AtpcError('Die Anmeldung wurde abgebrochen.');
    $dl = microtime(true) + ATP_DEADLINE;
    $nonce = (string)$f['nonce'];
    $r = atpc_as_post($f['token'], $f['issuer'], ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $f['redirect'], 'code_verifier' => $f['verifier']], $f['key'], $nonce, $dl);
    $data = atpc_token_data($r, (string)$f['did'], $f['key']);
    // gehört dieser Anmeldeserver wirklich (noch) zur DID? Frisch auflösen
    $doc = atp_did_doc($f['did'], $dl);
    $as = atpc_server($doc['pds'], $dl);
    if ($as['issuer'] !== $f['issuer']) throw new AtpcError('Dieser Anmeldeserver gehört nicht zu deinem Konto.');
    $handle = $doc['handle'] !== '' && atp_resolve_handle($doc['handle'], $dl) === $f['did'] ? $doc['handle'] : '';
    $data += ['issuer' => $as['issuer'], 'token' => $as['token'], 'revoke' => $as['revoke'], 'as_nonce' => $nonce];
    $enc = crypto_encrypt('atproto_client', $data);
    $old = atpc_row('SELECT id FROM atpc_session WHERE user_id = ? AND did = ?', [$uid, $f['did']]);
    if ($old) atpc_q("UPDATE atpc_session SET handle = ?, pds = ?, data = ?, state = 'ok', nonce = '', pause_until = 0, lock_until = 0, updated = ? WHERE id = ?", [$handle, $doc['pds'], $enc, atpc_now(), $old['id']]);
    else {
        if ((int)atpc_row('SELECT COUNT(*) AS n FROM atpc_session WHERE user_id = ?', [$uid])['n'] >= ATPC_MAX_ACCOUNTS) throw new AtpcError('Mehr als ' . ATPC_MAX_ACCOUNTS . ' Konten lassen sich nicht verbinden.');
        atpc_q('INSERT INTO atpc_session (user_id, did, handle, pds, data, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?)', [$uid, $f['did'], $handle, $doc['pds'], $enc, atpc_now(), atpc_now()]);
    }
    $id = (int)atpc_row('SELECT id FROM atpc_session WHERE user_id = ? AND did = ?', [$uid, $f['did']])['id'];
    atpc_cache_drop($id);
    return ['id' => $id, 'did' => (string)$f['did'], 'handle' => $handle];
}

// ---------------------------------------------------------------- Konten
/** verbundene Konten ohne Geheimnisse */
function atpc_accounts(int $uid): array {
    return array_map(fn($r) => ['id' => (int)$r['id'], 'did' => (string)$r['did'], 'handle' => (string)$r['handle'], 'state' => (string)$r['state'], 'created' => (int)$r['created']],
        atpc_q('SELECT id, did, handle, state, created FROM atpc_session WHERE user_id = ? ORDER BY id', [$uid])->fetchAll(PDO::FETCH_ASSOC));
}
function atpc_load(int $uid, int $id): array {
    $r = atpc_row('SELECT * FROM atpc_session WHERE id = ? AND user_id = ?', [$id, $uid]);
    if (!$r) throw new AtpcError('Dieses Konto ist nicht verbunden.', 'expired');
    return $r;
}
function atpc_expire(int $id): void {
    atpc_q("UPDATE atpc_session SET state = 'abgelaufen', updated = ? WHERE id = ?", [atpc_now(), $id]);
    atpc_cache_drop($id);
}
const ATPC_EXPIRED = 'Die Verbindung ist abgelaufen – bitte neu verbinden.';

/**
 * Erneuern unter Sperre je Konto (der Erneuerungs-Token gilt nur einmal). $stale = Zugriffs-Token, der nicht mehr taugt; hat ihn inzwischen
 * jemand anders ersetzt, wird nichts gesendet. Neue Token werden gespeichert, bevor sie benutzt werden. → entschlüsselte Werte
 */
function atpc_refresh(int $uid, int $id, string $stale): array {
    $lock = bin2hex(random_bytes(16));
    $until = microtime(true) + ATP_DEADLINE;
    while (true) {
        $row = atpc_load($uid, $id);
        if ($row['state'] !== 'ok') throw new AtpcError(ATPC_EXPIRED, 'expired');
        $d = crypto_decrypt('atproto_client', (string)$row['data']);
        if (!is_array($d)) { atpc_expire($id); throw new AtpcError(ATPC_EXPIRED, 'expired'); }
        if (!hash_equals($stale, (string)$d['access']) && $d['exp'] > atpc_now() + 30) return $d;
        if (atpc_q('UPDATE atpc_session SET lock_until = ?, lock_token = ? WHERE id = ? AND lock_until < ?', [time() + ATPC_LOCK_TTL, $lock, $id, time()])->rowCount() === 1) break;
        if (microtime(true) > $until) throw new AtpcError('Gerade nicht erreichbar – bitte noch einmal versuchen.');
        usleep(150000);
    }
    try {
        // nach dem Sperren noch einmal lesen: ein anderer kann zwischen Lesen und Sperren fertig geworden sein
        $d = crypto_decrypt('atproto_client', (string)atpc_load($uid, $id)['data']);
        if (!hash_equals($stale, (string)$d['access']) && $d['exp'] > atpc_now() + 30) return $d;
        $nonce = (string)($d['as_nonce'] ?? '');
        $r = atpc_as_post($d['token'], $d['issuer'], ['grant_type' => 'refresh_token', 'refresh_token' => $d['refresh']], $d['key'], $nonce, microtime(true) + ATP_DEADLINE);
        if ($r['code'] === 400 && ($r['json']['error'] ?? '') === 'invalid_grant') { atpc_expire($id); throw new AtpcError(ATPC_EXPIRED, 'expired'); }
        if ($r['code'] !== 200) throw new AtpcError('Der Anmeldeserver ist gerade nicht erreichbar.');
        try { $new = atpc_token_data($r, (string)$row['did'], $d['key']); }
        catch (AtpcError $e) { atpc_expire($id); throw new AtpcError(ATPC_EXPIRED, 'expired'); }   // der alte Erneuerungs-Token ist verbraucht
        $new += ['issuer' => $d['issuer'], 'token' => $d['token'], 'revoke' => $d['revoke'], 'as_nonce' => $nonce];
        atpc_q('UPDATE atpc_session SET data = ?, updated = ? WHERE id = ?', [crypto_encrypt('atproto_client', $new), atpc_now(), $id]);
        return $new;
    } finally {
        atpc_q('UPDATE atpc_session SET lock_until = 0 WHERE id = ? AND lock_token = ?', [$id, $lock]);
    }
}

/** beim Anmeldeserver widerrufen (soweit erreichbar) und lokal löschen */
function atpc_disconnect(int $uid, int $id): void {
    $row = atpc_row('SELECT data FROM atpc_session WHERE id = ? AND user_id = ?', [$id, $uid]);
    if (!$row) return;
    try {
        $d = crypto_decrypt('atproto_client', (string)$row['data']);
        if (is_array($d) && ($d['revoke'] ?? '') !== '') {
            $nonce = (string)($d['as_nonce'] ?? '');
            $r = atpc_as_post($d['revoke'], $d['issuer'], ['token' => $d['refresh'], 'token_type_hint' => 'refresh_token'], $d['key'], $nonce, microtime(true) + 10);
            if ($r['code'] >= 300 || $r['code'] < 200) error_log('atproto: Widerruf nicht bestätigt (' . $r['code'] . ')');
        }
    } catch (Throwable $e) { error_log('atproto: Widerruf fehlgeschlagen (' . get_class($e) . ')'); }
    atpc_q('DELETE FROM atpc_session WHERE id = ? AND user_id = ?', [$id, $uid]);
    atpc_cache_drop($id);
}
/** Kontolöschung */
function atpc_delete_user(int $uid): void {
    foreach (atpc_accounts($uid) as $a) atpc_disconnect($uid, $a['id']);
    atpc_q('DELETE FROM atpc_flow WHERE user_id = ?', [$uid]);
}

// ---------------------------------------------------------------- Zwischenspeicher (kurz, verschlüsselt, je Konto)
function atpc_cache_dir(): string {
    $d = DATA_DIR . '/atproto-cache';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    return $d;
}
function atpc_cache_drop(int $id): void { foreach (glob(atpc_cache_dir() . '/c' . $id . '_*.php') ?: [] as $f) @unlink($f); }
function atpc_cache_get(string $file, int $ttl): ?array {
    clearstatcache(true, $file);
    if (!is_file($file) || atpc_now() - (int)filemtime($file) >= $ttl) return null;
    $j = crypto_decrypt('atproto_cache', (string)substr((string)@file_get_contents($file), strlen("<?php exit; ?>\n")));
    return is_array($j) ? $j : null;
}
function atpc_cache_put(string $file, array $j): void {
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, "<?php exit; ?>\n" . crypto_encrypt('atproto_cache', $j)) !== false) { @touch($tmp, atpc_now()); @rename($tmp, $file); }
    if (mt_rand(1, 50) === 1) foreach (glob(atpc_cache_dir() . '/c*') ?: [] as $f) if (time() - (int)@filemtime($f) > 900) @unlink($f);
}

// ---------------------------------------------------------------- Abrufe
/** Abfrage ohne „[]“: Listen als wiederholte Namen (XRPC) */
function atpc_query(array $p): string {
    $o = [];
    foreach ($p as $k => $v) foreach ((array)$v as $x) if ($x !== '' && $x !== null) $o[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$x);
    return $o ? '?' . implode('&', $o) : '';
}
/**
 * Ein Lese-Aufruf für das Konto $id des Webseiten-Kontos $uid. Nur NSIDs aus ATPC_READ, nur GET, nur an den PDS dieses Kontos.
 * $labeler: zusätzlicher eigener Label-Dienst (DID) – der Moderationsdienst von Bluesky bleibt dann ausdrücklich dabei.
 */
function atpc_xrpc(int $uid, int $id, string $nsid, array $params = [], string $labeler = ''): array {
    if (!isset(ATPC_READ[$nsid])) throw new AtpcError('Unbekannte Aktion.');
    $row = atpc_load($uid, $id);
    if ($row['state'] !== 'ok') throw new AtpcError(ATPC_EXPIRED, 'expired');
    $qs = atpc_query($params);
    $cache = atpc_cache_dir() . '/c' . $id . '_' . hash('sha256', $row['did'] . "\n" . $nsid . $qs . "\n" . $labeler) . '.php';
    if (($hit = atpc_cache_get($cache, ATPC_READ[$nsid])) !== null) return $hit;
    if ((int)$row['pause_until'] > atpc_now()) throw new AtpcError('Der Server bremst gerade – bitte in einer Minute noch einmal.', 'rate');
    if (nw_rate_over('atpc|' . $id, ATPC_RATE)) throw new AtpcError('Zu viele Abrufe – bitte kurz warten.', 'rate');

    $d = crypto_decrypt('atproto_client', (string)$row['data']);
    if (!is_array($d)) { atpc_expire($id); throw new AtpcError(ATPC_EXPIRED, 'expired'); }
    if ($d['exp'] <= atpc_now() + 30) $d = atpc_refresh($uid, $id, (string)$d['access']);
    $url = atp_origin((string)$row['pds']) . '/xrpc/' . $nsid;
    $nonce = (string)$row['nonce'];
    $nonced = false; $refreshed = false;
    while (true) {
        $h = ['Accept: application/json', 'Authorization: DPoP ' . $d['access'], 'DPoP: ' . atp_dpop($d['key'], 'GET', $url, $nonce, ['ath' => atp_b64(hash('sha256', $d['access'], true))])];
        if (str_starts_with($nsid, 'app.bsky.')) $h[] = 'atproto-proxy: ' . ATPC_APPVIEW;
        if ($labeler !== '' && atp_valid_did($labeler)) $h[] = 'atproto-accept-labelers: did:plc:ar7c4by46qjdydhdevvrndac;redact, ' . $labeler;
        $r = net_fetch($url . $qs, ['headers' => $h, 'redirects' => 0, 'max' => ATPC_MAX_BODY, 'timeout' => 15, 'connect' => 5, 'deadline' => microtime(true) + ATP_DEADLINE, 'schemes' => ['https'], 'ports' => [443]]);
        $code = (int)$r['code'];
        $new = (string)($r['headers']['dpop-nonce'] ?? '');
        if (preg_match('/^[\x21-\x7e]{1,500}$/D', $new) && $new !== $nonce) { $nonce = $new; atpc_q('UPDATE atpc_session SET nonce = ? WHERE id = ?', [$nonce, $id]); }
        else $new = '';
        if ($code === 200) break;
        $j = json_decode((string)$r['body'], true);
        $err = (is_array($j) && is_string($j['error'] ?? null) ? $j['error'] : '') . ' ' . (string)($r['headers']['www-authenticate'] ?? '');
        if (($code === 401 || $code === 400) && !$nonced && $new !== '' && str_contains($err, 'use_dpop_nonce')) { $nonced = true; continue; }
        if (($code === 401 && preg_match('/invalid_token|ExpiredToken|InvalidToken/', $err)) || ($code === 400 && str_contains($err, 'ExpiredToken'))) {
            if ($refreshed) { atpc_expire($id); throw new AtpcError(ATPC_EXPIRED, 'expired'); }
            $refreshed = true;
            $d = atpc_refresh($uid, $id, (string)$d['access']);
            continue;
        }
        if ($code === 429) {
            $wait = (int)($r['headers']['retry-after'] ?? 0);
            if ($wait <= 0 && ($reset = (int)($r['headers']['ratelimit-reset'] ?? 0)) > 0) $wait = $reset - time();
            atpc_q('UPDATE atpc_session SET pause_until = ? WHERE id = ?', [atpc_now() + max(10, min(3600, $wait ?: 60)), $id]);
            throw new AtpcError('Der Server bremst gerade – bitte in einer Minute noch einmal.', 'rate');
        }
        if ($code === 404 || ($code === 400 && preg_match('/NotFound|not found|Unknown(Feed|List)|InvalidRequest/i', $err))) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
        if ($code === 403) throw new AtpcError('Dafür hat die Verbindung keine Berechtigung – bitte neu verbinden.');
        error_log('atproto: ' . $nsid . ' → ' . $code);   // nur Aufruf und Status
        throw new AtpcError('Gerade nicht erreichbar – bitte noch einmal versuchen.');
    }
    $j = json_decode((string)$r['body'], true);
    if (!is_array($j)) throw new AtpcError('Die Antwort ist unlesbar.');
    atpc_cache_put($cache, $j);
    return $j;
}
