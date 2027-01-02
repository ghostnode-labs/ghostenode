<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * AT-Protokoll-Client mit dauerhafter Verbindung (gemeinsamer Kern, erste Nutzung: ghostsky.php). Lesen ist der Standard, Schreiben nur mit
 * eigener Zustimmung je Verbindung. Eigene Umsetzung.
 * Baut auf inc/modules/atproto_oauth.php auf (Auflösung, Anmeldeserver, DPoP); dessen Nachweis-Weg für GhostLabels bleibt unverändert.
 *
 *  - Vertraulicher Client (private_key_jwt, ES256): laut atproto.com/specs/oauth dürfen Sitzungen dann unbegrenzt laufen
 *    (öffentliche Clients: höchstens 2 Wochen). Client-Schlüssel verschlüsselt in den Einstellungen, öffentlich nur das JWK.
 *  - Umfang: feingranular nach atproto.com/specs/permission – Lesen: genau die Aufrufe aus ATPC_READ beim Bluesky-AppView. Schreiben (nur
 *    nach „Schreiben erlauben“): repo: nur die Sammlungen aus ATPC_COLL, blob: Bilder und MP4, rpc: nur die nötigen Aufrufe, Video-Dienst.
 *    Ausweichweg transition:generic nur auf ausdrücklichen Knopf; benutzt wird auch dann nur die feste Liste, nie Direktnachrichten.
 *    Der erteilte Umfang steht je Verbindung bei den Token und wird vor JEDEM Schreiben geprüft (atpc_can).
 *    Mitteilungs-Rechte (ATPC_MIT_*: Einstellungen, Glocke, „gelesen“) werden NUR auf „Mitteilungen erlauben“ zusätzlich angefragt
 *    (Merkmal „mit“ je Verbindung) – ältere Verbindungen behalten ihren Umfang und werden beim Erneuern auch nur gegen den geprüft.
 *    Ebenso Profil und Ordnung (ATPC_ORD_*: Profil, Stummschalten, Blockieren, Einstellungen, Melden): nur auf „Profil und Ordnung
 *    erlauben“ (Merkmal „ord“).
 *  - Token und DPoP-Schlüssel nur verschlüsselt (Zweck „atproto_client“) in atpc_session; nie an den Browser, ins Protokoll oder in Fehlertexte.
 *  - Anfragen nur an den PDS des Kontos (Weiterleitung an den AppView per Kopf atproto-proxy): lesen nur ATPC_READ, schreiben nur ATPC_WRITE;
 *    repo ist immer die DID der Verbindung, Sammlung und rkey prüft der Server.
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

const ATPC_EXPIRED = 'Die Verbindung ist abgelaufen – bitte neu verbinden.';
const ATPC_NO_READ = 'Bluesky hat die Leserechte nicht erteilt.';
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
/** Schreib-Aufrufe (getrennt von ATPC_READ): NSID => HTTP-Methode. Nichts anderes wird je geschrieben. */
const ATPC_WRITE = [
    'com.atproto.repo.createRecord' => 'POST', 'com.atproto.repo.deleteRecord' => 'POST', 'com.atproto.repo.uploadBlob' => 'POST',
    'com.atproto.server.getServiceAuth' => 'GET',
    'app.bsky.bookmark.createBookmark' => 'POST', 'app.bsky.bookmark.deleteBookmark' => 'POST',
    'app.bsky.graph.muteThread' => 'POST', 'app.bsky.graph.unmuteThread' => 'POST',
];
/** Mitteilungen, eigener Umfang (nur nach „Mitteilungen erlauben“): Lesen mit Sekunden im Zwischenspeicher … */
const ATPC_MIT_READ = ['app.bsky.notification.getPreferences' => 30, 'app.bsky.notification.listActivitySubscriptions' => 30];
/** … und Schreiben (nur zusammen mit „Schreiben erlauben“) */
const ATPC_MIT_WRITE = ['app.bsky.notification.putActivitySubscription' => 'POST', 'app.bsky.notification.putPreferencesV2' => 'POST', 'app.bsky.notification.updateSeen' => 'POST'];
const ATPC_NO_MIT = 'Bluesky hat die Mitteilungs-Rechte nicht erteilt.';
/** Profil und Ordnung, eigener Umfang (nur nach „Profil und Ordnung erlauben“): Lesen … */
const ATPC_ORD_READ = ['app.bsky.graph.getBlocks' => 30, 'app.bsky.graph.getMutes' => 30,
    'app.bsky.graph.getListBlocks' => 30, 'app.bsky.graph.getListMutes' => 30, 'app.bsky.graph.getListsWithMembership' => 20,
    'app.bsky.graph.getActorStarterPacks' => 60, 'app.bsky.graph.getStarterPack' => 60, 'app.bsky.labeler.getServices' => 600];
/** … und Schreiben (nur zusammen mit „Schreiben erlauben“) */
const ATPC_ORD_WRITE = ['app.bsky.actor.putPreferences' => 'POST', 'app.bsky.graph.muteActor' => 'POST', 'app.bsky.graph.unmuteActor' => 'POST',
    'com.atproto.moderation.createReport' => 'POST', 'com.atproto.repo.putRecord' => 'POST', 'com.atproto.repo.applyWrites' => 'POST',
    'app.bsky.graph.muteActorList' => 'POST', 'app.bsky.graph.unmuteActorList' => 'POST'];
/** Sammlungen dieser Stufe (Listen, Starterpakete, Sperrlisten, Live-Status, Blockieren, Profil) => erlaubte Aktionen */
const ATPC_ORD_REPO = ['app.bsky.graph.block' => ['create', 'delete'], 'app.bsky.actor.profile' => ['create', 'update'],
    'app.bsky.graph.list' => ['create', 'update', 'delete'], 'app.bsky.graph.listitem' => ['create', 'delete'], 'app.bsky.graph.starterpack' => ['create', 'update', 'delete'],
    'app.bsky.graph.listblock' => ['create', 'delete'], 'app.bsky.actor.status' => ['create', 'update', 'delete']];
/** Datensätze, die sich per putRecord ändern lassen ('' = jeder rkey) */
const ATPC_PUT = ['app.bsky.actor.profile' => 'self', 'app.bsky.actor.status' => 'self', 'app.bsky.graph.list' => '', 'app.bsky.graph.starterpack' => ''];
/** applyWrites nur für genau diese Fälle: viele Personen folgen, viele Listen-Einträge entfernen */
const ATPC_APPLY = ['create' => ['app.bsky.graph.follow'], 'delete' => ['app.bsky.graph.listitem']];
/** höchstens so viele Label-Dienste je Abruf (samt Moderationsdienst von Bluesky) */
const ATPC_MAX_LABELERS = 20;
const ATPC_NO_ORD = 'Bluesky hat die Rechte für Profil und Ordnung nicht erteilt.';
/** Meldungen gehen immer an den Moderationsdienst von Bluesky (moderation.bsky.app) */
const ATPC_MODSERVICE = 'did:plc:ar7c4by46qjdydhdevvrndac#atproto_labeler';
/** Sammlungen, in die je geschrieben bzw. aus denen gelöscht wird */
const ATPC_COLL = ['app.bsky.feed.post', 'app.bsky.feed.like', 'app.bsky.feed.repost', 'app.bsky.graph.follow', 'app.bsky.feed.threadgate', 'app.bsky.feed.postgate'];
const ATPC_BLOBS = ['image/*', 'video/mp4'];
/** Aufrufe an den AppView (über den PDS) */
const ATPC_WRITE_RPC = ['app.bsky.bookmark.createBookmark', 'app.bsky.bookmark.deleteBookmark', 'app.bsky.graph.muteThread', 'app.bsky.graph.unmuteThread'];
/** Dienst-Token für den Video-Dienst (Empfänger: Video-Dienst bzw. der eigene PDS – darum aud=*) */
const ATPC_VIDEO_RPC = ['app.bsky.video.getUploadLimits', 'com.atproto.repo.uploadBlob'];
const ATPC_NO_WRITE = 'Bluesky hat die Schreibrechte nicht erteilt.';
/** nur im Umfang, nie selbst aufgerufen: der PDS verlangt es zusätzlich für getFeed */
const ATPC_SCOPE_ONLY = ['app.bsky.feed.getFeedSkeleton'];
const ATPC_MAX_ACCOUNTS = 5;
const ATPC_MAX_BODY = 4194304;
/** engere Antwortgrenzen je Aufruf (Byte) */
const ATPC_MAX_BY = ['app.bsky.notification.listNotifications' => 2097152];
const ATPC_MAX_QUERY = 1600;   // Listen in der Adresse: netguard erlaubt 2000 Zeichen insgesamt (Rest für Server und Aufruf)
const ATPC_MAX_LIST = 25;      // … und die Lexicons höchstens 25 Einträge je Abruf
const ATPC_FLOW_TTL = 600;
const ATPC_RATE = 120;            // Abrufe je Konto und Minute
const ATPC_LOCK_TTL = 60;         // länger als ATP_DEADLINE

function atpc_now(): int { return (int)($GLOBALS['__atpc_now'] ?? time()); }
function atpc_q(string $sql, array $p = []): PDOStatement { $s = site_db()->prepare($sql); $s->execute($p); return $s; }
function atpc_row(string $sql, array $p = []): ?array { $s = atpc_q($sql, $p); $r = $s->fetch(PDO::FETCH_ASSOC); $s->closeCursor(); return $r ?: null; }

// ---------------------------------------------------------------- Client-Angaben und Schlüssel
/** https-Adresse der Webseite (client_id und Rücksprung); '' = nicht eingerichtet. Nie aus dem Host-Kopf der Anfrage. */
function atpc_site(): string {
    foreach ([(string)setting('site_url', ''), (string)getenv('GN_SITE_URL')] as $s)
        if (preg_match('#^https://[a-z0-9.-]+/?$#Di', trim($s))) return strtolower(rtrim(trim($s), '/'));
    require_once __DIR__ . '/domains.php';
    $m = strtolower((string)(dom_cfg()['main'] ?? ''));
    return preg_match('/^[a-z0-9.-]{1,253}$/D', $m) ? 'https://' . $m : '';
}
function atpc_client_id(): string { return atpc_site() . '/atproto-client.json'; }
function atpc_redirect(): string { return atpc_site() . '/atproto-cb.php'; }
/** einzelne Umfang-Angaben (Wörter) – die Reihenfolge und Schreibweise bleiben fest, sonst erkennt der Anmeldeserver sie nicht wieder */
function atpc_scope_tokens(bool $write, bool $mit = false, bool $ord = false): array {
    $l = array_merge(array_keys(ATPC_READ), ATPC_SCOPE_ONLY);
    sort($l, SORT_STRING);
    $t = ['atproto', 'rpc?lxm=' . implode('&lxm=', $l) . '&aud=' . str_replace('#', '%23', ATPC_APPVIEW)];
    $app = '&aud=' . str_replace('#', '%23', ATPC_APPVIEW);
    // eigene Wörter, damit die bisherigen unverändert bleiben (bestehende Verbindungen)
    if ($mit) $t[] = 'rpc?lxm=' . implode('&lxm=', array_keys(ATPC_MIT_READ)) . $app;
    if ($mit && $write) $t[] = 'rpc?lxm=' . implode('&lxm=', array_keys(ATPC_MIT_WRITE)) . $app;
    if ($ord) $t[] = 'rpc?lxm=' . implode('&lxm=', array_keys(ATPC_ORD_READ)) . $app;
    if ($ord && $write) {
        $t[] = 'rpc?lxm=app.bsky.actor.putPreferences&lxm=app.bsky.graph.muteActor&lxm=app.bsky.graph.muteActorList&lxm=app.bsky.graph.unmuteActor&lxm=app.bsky.graph.unmuteActorList' . $app;
        $t[] = 'rpc?lxm=com.atproto.moderation.createReport&aud=' . str_replace('#', '%23', ATPC_MODSERVICE);
        foreach (ATPC_ORD_REPO as $c => $a) $t[] = 'repo:' . $c . '?action=' . implode('&action=', $a);
    }
    if (!$write) return $t;
    foreach (ATPC_COLL as $c) $t[] = 'repo:' . $c . '?action=create&action=delete';
    foreach (ATPC_BLOBS as $b) $t[] = 'blob:' . $b;
    $t[] = 'rpc?lxm=' . implode('&lxm=', ATPC_WRITE_RPC) . '&aud=' . str_replace('#', '%23', ATPC_APPVIEW);
    $t[] = 'rpc?lxm=' . implode('&lxm=', ATPC_VIDEO_RPC) . '&aud=*';
    return $t;
}
/** angefragter Umfang: nur lesen, mit Schreiben oder der allgemeine Ausweichweg */
function atpc_scope(bool $write = false, bool $generic = false, bool $mit = false, bool $ord = false): string {
    return $generic ? 'atproto transition:generic' : implode(' ', atpc_scope_tokens($write, $mit, $ord));
}
/** alles, was je angefragt werden kann – steht in den Client-Angaben (bestehende Verbindungen behalten ihre Wörter darin) */
function atpc_scope_all(): string { return implode(' ', array_unique(array_merge(atpc_scope_tokens(true), atpc_scope_tokens(true, true, true), ['transition:generic']))); }
/** 'ok' · 'fehlt' · 'unlesbar' – vor jedem Zugriff geprüft, damit crypto_key() bei einer nur kurz unlesbaren Datei keinen neuen Schlüssel anlegt */
function atpc_keyfile(string $name): string {
    clearstatcache();
    $files = glob(DATA_DIR . '/keys/.' . $name . '_key_*.php') ?: [];
    if (!$files) return 'fehlt';
    return is_readable($files[0]) && strlen((string)base64_decode((string)(secure_load($files[0], [])['key'] ?? ''))) === 32 ? 'ok' : 'unlesbar';
}
function atpc_decrypt(string $name, string $s): mixed {
    $state = atpc_keyfile($name);
    if ($state === 'unlesbar') throw new AtpcError('Gerade nicht erreichbar – bitte noch einmal versuchen.');
    return $state === 'ok' ? crypto_decrypt($name, $s) : null;
}
/**
 * Client-Schlüssel als Liste [['pem', 'kid'], …], der erste ist der aktuelle (ein späterer Wechsel stellt einen neuen davor, alte
 * Verbindungen unterschreiben weiter mit ihrem kid). $create legt beim ersten Verbinden an.
 */
function atpc_client_keys(bool $create = false): array {
    for ($i = 0; $i < 2; $i++) {
        $s = atpc_row('SELECT value FROM settings WHERE key = ?', ['atpc_client_key']);
        if ($s) {
            $k = atpc_decrypt('atproto_client', (string)$s['value']);
            if (is_array($k) && isset($k['keys'][0]['pem'], $k['keys'][0]['kid'])) return array_values($k['keys']);
            // nur wenn die Schlüsseldatei wirklich weg ist (bzw. nicht mehr passt), ist der Eintrag verloren
            if (!$create) return [];
            atpc_q('DELETE FROM settings WHERE key = ? AND value = ?', ['atpc_client_key', $s['value']]);
        }
        if (!$create) return [];
        // INSERT OR IGNORE: bei gleichzeitigem ersten Verbinden gewinnt einer, alle lesen denselben
        atpc_q('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)', ['atpc_client_key', crypto_encrypt('atproto_client', ['keys' => [['pem' => atp_key_new(), 'kid' => bin2hex(random_bytes(8))]]])]);
    }
    return [];
}
/** Schlüssel zum kid ('' = aktueller) oder null */
function atpc_client_key(string $kid = '', bool $create = false): ?array {
    foreach (atpc_client_keys($create) as $k) if ($kid === '' || $k['kid'] === $kid) return $k;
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
    $keys = atpc_client_keys();
    if (!$keys || atpc_site() === '') return null;
    return ['client_id' => atpc_client_id(), 'client_name' => 'GhostNode', 'client_uri' => atpc_site() . '/', 'application_type' => 'web',
        'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'scope' => atpc_scope_all(), 'redirect_uris' => [atpc_redirect()],
        'dpop_bound_access_tokens' => true, 'token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_signing_alg' => 'ES256',
        'jwks' => ['keys' => array_map('atpc_jwk', $keys)]];
}
/** Nachweis des Clients gegenüber dem Anmeldeserver (RFC 7523) – je Anfrage neu (jti einmalig). client_id und kid gehören zur Verbindung. */
function atpc_assertion(string $issuer, string $clientId, string $kid): array {
    $k = atpc_client_key($kid);
    if (!$k) throw new AtpcError(ATPC_EXPIRED, 'expired');
    $now = time();
    $in = atp_b64(json_encode(['alg' => 'ES256', 'typ' => 'JWT', 'kid' => $k['kid']])) . '.'
        . atp_b64(json_encode(['iss' => $clientId, 'sub' => $clientId, 'aud' => $issuer, 'jti' => atp_b64(random_bytes(18)), 'iat' => $now, 'exp' => $now + 60], JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($in, $der, $k['pem'], OPENSSL_ALGO_SHA256)) throw new AtpcError('Signieren fehlgeschlagen.');
    return ['client_id' => $clientId, 'client_assertion_type' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer', 'client_assertion' => $in . '.' . atp_b64(atp_der_to_raw($der))];
}
/** POST an den Anmeldeserver mit Client-Nachweis ($c: issuer, client_id, kid) und DPoP; genau eine Wiederholung für die Nonce → ['code', 'json'] */
function atpc_as_post(string $url, array $c, array $params, string $pem, string &$nonce, float $deadline): array {
    for ($try = 0; ; $try++) {
        $r = atp_fetch('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'DPoP: ' . atp_dpop($pem, 'POST', $url, $nonce)],
            http_build_query($params + atpc_assertion((string)$c['issuer'], (string)$c['client_id'], (string)$c['kid']), '', '&', PHP_QUERY_RFC3986), $deadline);
        $j = json_decode($r['body'], true);
        $j = is_array($j) ? $j : [];
        $new = (string)($r['headers']['dpop-nonce'] ?? '');
        if (!preg_match('/^[\x21-\x7e]{1,500}$/D', $new)) $new = '';
        if ($new !== '') $nonce = $new;
        if ($try > 0 || $new === '' || !in_array($r['code'], [400, 401], true) || ($j['error'] ?? '') !== 'use_dpop_nonce') return ['code' => $r['code'], 'json' => $j];
    }
}
/** beim Anmeldeserver widerrufen (best effort) → true = bestätigt */
function atpc_revoke(array $d): bool {
    try {
        $tok = (string)($d['refresh'] ?? '') !== '' ? (string)$d['refresh'] : (string)($d['access'] ?? '');
        if ($tok === '' || (string)($d['revoke'] ?? '') === '') return false;
        $nonce = (string)($d['as_nonce'] ?? '');
        $r = atpc_as_post($d['revoke'], $d, ['token' => $tok], $d['key'], $nonce, microtime(true) + 10);
        if ($r['code'] >= 200 && $r['code'] < 300) return true;
        error_log('atproto: Widerruf nicht bestätigt (' . $r['code'] . ')');
    } catch (Throwable $e) { error_log('atproto: Widerruf fehlgeschlagen (' . get_class($e) . ')'); }
    return false;
}
function atpc_server(string $pds, float $dl): array {
    $as = atp_auth_server($pds, $dl);
    if (!$as['confidential']) throw new AtpcError('Der Anmeldeserver unterstützt diese Art der Verbindung nicht.');
    return $as;
}

// ---------------------------------------------------------------- Verbinden
/** Schritt 1 → Adresse beim Anmeldeserver. $sess bindet den Ablauf an diese Sitzung. */
function atpc_start(int $uid, string $input, string $sess, bool $write = false, bool $generic = false, bool $mit = false, bool $ord = false): string {
    if ($uid <= 0 || $sess === '') throw new AtpcError('Bitte neu anmelden.');
    if (atpc_site() === '') throw new AtpcError('Die Adresse der Webseite ist nicht eingerichtet (Haupt-Domain in der Zentrale bzw. GN_SITE_URL).');
    if (nw_rate_over('atpc-start|' . $uid, 10)) throw new AtpcError('Zu viele Versuche – bitte kurz warten.', 'rate');
    $dl = microtime(true) + ATP_DEADLINE;
    $id = atp_identity($input, $dl);
    if (!atpc_row('SELECT id FROM atpc_session WHERE user_id = ? AND did = ?', [$uid, $id['did']])
        && (int)atpc_row('SELECT COUNT(*) AS n FROM atpc_session WHERE user_id = ?', [$uid])['n'] >= ATPC_MAX_ACCOUNTS)
        throw new AtpcError('Mehr als ' . ATPC_MAX_ACCOUNTS . ' Konten lassen sich nicht verbinden.');
    $as = atpc_server($id['pds'], $dl);
    $kid = (string)(atpc_client_key('', true)['kid'] ?? '');
    $c = ['issuer' => $as['issuer'], 'client_id' => atpc_client_id(), 'kid' => $kid];
    $pem = atp_key_new();
    $state = atp_b64(random_bytes(32));
    $verifier = atp_b64(random_bytes(48));
    $nonce = '';
    $r = atpc_as_post($as['par'], $c, ['redirect_uri' => atpc_redirect(), 'response_type' => 'code', 'scope' => atpc_scope($write, $generic, $mit, $ord), 'state' => $state,
        'code_challenge' => atp_b64(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256', 'login_hint' => $id['handle']], $pem, $nonce, $dl);
    if (($r['json']['error'] ?? '') === 'invalid_scope') throw new AtpcError($ord ? ATPC_NO_ORD : ($mit ? ATPC_NO_MIT : ($write ? ATPC_NO_WRITE : ATPC_NO_READ)), $generic ? '' : 'fine');
    $uri = $r['json']['request_uri'] ?? null;
    if (!in_array($r['code'], [200, 201], true) || !is_string($uri) || $uri === '' || strlen($uri) > 2000) throw new AtpcError('Der Anmeldeserver hat die Anfrage abgelehnt.');
    atpc_q('DELETE FROM atpc_flow WHERE expires < ? OR user_id = ?', [atpc_now(), $uid]);
    atpc_q('INSERT INTO atpc_flow (state, user_id, sess, data, expires) VALUES (?, ?, ?, ?, ?)', [hash('sha256', $state), $uid, hash('sha256', $sess),
        crypto_encrypt('atproto_client', ['did' => $id['did'], 'verifier' => $verifier, 'key' => $pem, 'nonce' => $nonce, 'token' => $as['token'], 'revoke' => $as['revoke'], 'redirect' => atpc_redirect(), 'write' => $write, 'generic' => $generic, 'mit' => $mit, 'ord' => $ord] + $c),
        atpc_now() + ATPC_FLOW_TTL]);
    return $as['authorize'] . (strpos($as['authorize'], '?') === false ? '?' : '&') . http_build_query(['client_id' => $c['client_id'], 'request_uri' => $uri], '', '&', PHP_QUERY_RFC3986);
}

/** ein Umfang-Wort → einzelne Rechte („repo:<Sammlung>:<Aktion>“, „blob:<Art>“, „rpc:<lxm>|<aud>“) oder null = unbekannt */
function atpc_scope_atoms(string $s): ?array {
    if ($s === 'atproto' || $s === 'transition:generic') return [$s];
    if (!preg_match('/^(rpc|repo|blob)(?::([^?]+))?(?:\?(.*))?$/D', $s, $m)) return null;
    [, $kind] = $m;
    $p = [];
    foreach (explode('&', $m[3] ?? '') as $kv) {
        if ($kv === '') continue;
        [$k, $v] = explode('=', $kv, 2) + [1 => ''];
        $p[$k][] = rawurldecode($v);
    }
    $first = ['rpc' => 'lxm', 'repo' => 'collection', 'blob' => 'accept'][$kind];
    $allowed = ['rpc' => ['lxm', 'aud'], 'repo' => ['collection', 'action'], 'blob' => ['accept']][$kind];
    if (array_diff(array_keys($p), $allowed)) return null;
    if (($m[2] ?? '') !== '') { if (isset($p[$first])) return null; $p[$first] = [rawurldecode($m[2])]; }
    if (empty($p[$first])) return null;
    $o = [];
    if ($kind === 'rpc') {
        if (count($p['aud'] ?? []) !== 1) return null;
        foreach ($p[$first] as $x) $o[] = 'rpc:' . $x . '|' . $p['aud'][0];
    } elseif ($kind === 'repo') {
        foreach ($p[$first] as $c) foreach ($p['action'] ?? ['create', 'update', 'delete'] as $a) $o[] = 'repo:' . $c . ':' . $a;
    } else foreach ($p[$first] as $x) $o[] = 'blob:' . $x;
    return $o;
}
function atpc_atoms(array $tokens, bool &$unknown = false): array {
    $o = [];
    foreach ($tokens as $t) { $a = atpc_scope_atoms($t); if ($a === null) { $unknown = true; continue; } foreach ($a as $x) $o[$x] = true; }
    return array_keys($o);
}
/** Erteilt ist genau das Angefragte: nichts fehlt, nichts darüber hinaus */
function atpc_scope_check(array $granted, bool $write = false, bool $generic = false, bool $mit = false, bool $ord = false): void {
    if (!in_array('atproto', $granted, true)) throw new AtpcError('Die Anmeldung ist fehlgeschlagen.');
    $unknown = false;
    $have = atpc_atoms($granted, $unknown);
    $more = 'Der Anmeldeserver wollte mehr Rechte vergeben als angefragt.';
    if ($generic) {
        if (!in_array('transition:generic', $have, true)) throw new AtpcError($write ? ATPC_NO_WRITE : ATPC_NO_READ);
        if ($unknown || array_diff($have, atpc_atoms(explode(' ', atpc_scope_all())))) throw new AtpcError($more);
        return;
    }
    $want = atpc_atoms(atpc_scope_tokens($write, $mit, $ord));
    $read = atpc_atoms(atpc_scope_tokens(false));
    if (array_diff($read, $have)) throw new AtpcError(ATPC_NO_READ, 'fine');
    if (($mit || $ord) && array_diff(atpc_atoms(atpc_scope_tokens($write)), $have) === [] && array_diff($want, $have))
        throw new AtpcError($mit && array_diff(atpc_atoms(atpc_scope_tokens($write, true)), $have) ? ATPC_NO_MIT : ATPC_NO_ORD, 'fine');
    if (array_diff($want, $have)) throw new AtpcError(ATPC_NO_WRITE, 'fine');
    if ($unknown || array_diff($have, $want)) throw new AtpcError($more);
}
/** Darf diese Verbindung das? $need = einzelnes Recht wie oben. Nur mit Zustimmung zum Schreiben (write). */
function atpc_can(array $d, string $need): bool {
    if (empty($d['write'])) return false;
    $have = atpc_atoms(preg_split('/\s+/', (string)($d['scope'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    if (in_array('transition:generic', $have, true)) return !str_contains($need, 'chat.bsky.');
    if (in_array($need, $have, true)) return true;
    if (str_starts_with($need, 'rpc:')) return in_array(explode('|', $need)[0] . '|*', $have, true);
    if (str_starts_with($need, 'blob:')) return in_array(explode('/', $need)[0] . '/*', $have, true);
    return false;
}
/** Modus der Verbindung für die Anzeige: ['write' => bool, 'generic' => bool] */
function atpc_mode(int $uid, int $id): array {
    $d = atpc_decrypt('atproto_client', (string)atpc_load($uid, $id)['data']);
    return ['write' => is_array($d) && atpc_can($d, 'repo:app.bsky.feed.post:create'), 'generic' => is_array($d) && !empty($d['generic'])];
}
/** Hat die Verbindung die Mitteilungs-Rechte? (allgemeine Rechte schließen sie ein) */
function atpc_mit(int $uid, int $id): bool {
    $d = atpc_decrypt('atproto_client', (string)atpc_load($uid, $id)['data']);
    return is_array($d) && (!empty($d['mit']) || !empty($d['generic']));
}
/** Hat die Verbindung die Rechte für Profil und Ordnung? */
function atpc_ord(int $uid, int $id): bool {
    $d = atpc_decrypt('atproto_client', (string)atpc_load($uid, $id)['data']);
    return is_array($d) && (!empty($d['ord']) || !empty($d['generic']));
}
/** einmal erlaubte Zusatz-Stufe ('mit', 'ord') zum Handle bzw. zur DID: beim neuen Anmelden („Nur lesen“, „Schreiben erlauben“) nicht verlieren */
function atpc_mit_of(int $uid, string $who, string $stufe = 'mit'): bool {
    $who = ltrim(strtolower(trim($who)), '@');
    foreach (atpc_accounts($uid) as $a) if ($who === strtolower((string)$a['handle']) || $who === strtolower((string)$a['did'])) {
        $d = atpc_decrypt('atproto_client', (string)atpc_load($uid, $a['id'])['data']);
        return is_array($d) && !empty($d[$stufe]);
    }
    return false;
}
/** Token-Antwort prüfen → zu speichernde Werte */
function atpc_token_data(array $r, string $did, string $pem, bool $write = false, bool $generic = false, bool $mit = false, bool $ord = false): array {
    $j = $r['json'];
    $s = fn(string $k) => is_string($j[$k] ?? null) ? $j[$k] : '';
    if ($r['code'] !== 200 || strcasecmp($s('token_type'), 'DPoP') !== 0) throw new AtpcError('Die Anmeldung ist fehlgeschlagen.');
    if (!hash_equals($did, $s('sub'))) throw new AtpcError('Angemeldet wurde ein anderes Konto als angegeben.');
    $scope = preg_split('/\s+/', $s('scope'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    atpc_scope_check($scope, $write, $generic, $mit, $ord);
    foreach (['access_token', 'refresh_token'] as $k) if (!preg_match('/^[\x21-\x7e]{1,8000}$/D', $s($k))) throw new AtpcError('Die Anmeldung ist fehlgeschlagen.');
    $ttl = is_int($j['expires_in'] ?? null) ? max(60, min(3600, $j['expires_in'])) : 300;
    return ['access' => $s('access_token'), 'refresh' => $s('refresh_token'), 'key' => $pem, 'exp' => atpc_now() + $ttl,
        'scope' => implode(' ', $scope), 'write' => $write, 'generic' => $generic, 'mit' => $mit, 'ord' => $ord];
}

/** Schritt 2: Rückkehr. state einmalig und an Konto + Sitzung gebunden. → ['id', 'did', 'handle'] */
function atpc_finish(int $uid, array $q, string $sess): array {
    $str = fn(string $k) => is_string($q[$k] ?? null) ? $q[$k] : '';
    $h = hash('sha256', $str('state'));
    $row = $sess !== '' && $str('state') !== '' ? atpc_row('SELECT * FROM atpc_flow WHERE state = ? AND user_id = ? AND sess = ? AND expires >= ?', [$h, $uid, hash('sha256', $sess), atpc_now()]) : null;
    if (!$row || atpc_q('DELETE FROM atpc_flow WHERE state = ?', [$h])->rowCount() !== 1) throw new AtpcError('Die Anmeldung ist abgelaufen – bitte neu beginnen.');
    $f = atpc_decrypt('atproto_client', (string)$row['data']);
    if (!is_array($f)) throw new AtpcError('Die Anmeldung ist abgelaufen – bitte neu beginnen.');
    if (!hash_equals((string)$f['issuer'], $str('iss'))) throw new AtpcError('Die Antwort kam nicht vom erwarteten Anmeldeserver.');
    $code = $str('code');
    if ($str('error') === 'invalid_scope') throw new AtpcError(!empty($f['write']) ? ATPC_NO_WRITE : ATPC_NO_READ, !empty($f['generic']) ? '' : 'fine');
    if ($str('error') !== '' || $code === '' || strlen($code) > 2000) throw new AtpcError('Die Anmeldung wurde abgebrochen.');
    $dl = microtime(true) + ATP_DEADLINE;
    $nonce = (string)$f['nonce'];
    $c = ['issuer' => $f['issuer'], 'client_id' => $f['client_id'], 'kid' => $f['kid']];
    $r = atpc_as_post($f['token'], $c, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $f['redirect'], 'code_verifier' => $f['verifier']], $f['key'], $nonce, $dl);
    // ab hier gibt es beim Server eine Sitzung: wird sie nicht übernommen, wird sie widerrufen
    try {
        $data = atpc_token_data($r, (string)$f['did'], $f['key'], !empty($f['write']), !empty($f['generic']), !empty($f['mit']), !empty($f['ord']));
        // gehört dieser Anmeldeserver wirklich (noch) zur DID? Frisch auflösen
        $doc = atp_did_doc($f['did'], $dl);
        $as = atpc_server($doc['pds'], $dl);
        if ($as['issuer'] !== $f['issuer']) throw new AtpcError('Dieser Anmeldeserver gehört nicht zu deinem Konto.');
        $handle = $doc['handle'] !== '' && atp_resolve_handle($doc['handle'], $dl) === $f['did'] ? $doc['handle'] : '';
        $old = atpc_row('SELECT id, data FROM atpc_session WHERE user_id = ? AND did = ?', [$uid, $f['did']]);
        if (!$old && (int)atpc_row('SELECT COUNT(*) AS n FROM atpc_session WHERE user_id = ?', [$uid])['n'] >= ATPC_MAX_ACCOUNTS) throw new AtpcError('Mehr als ' . ATPC_MAX_ACCOUNTS . ' Konten lassen sich nicht verbinden.');
        $data += ['token' => $as['token'], 'revoke' => $as['revoke'], 'as_nonce' => $nonce] + $c;
        $enc = crypto_encrypt('atproto_client', $data);
        // lock_token leeren: eine gerade laufende Erneuerung der alten Sitzung darf nichts mehr überschreiben
        if ($old) atpc_q("UPDATE atpc_session SET handle = ?, pds = ?, data = ?, state = 'ok', nonce = '', pause_until = 0, lock_until = 0, lock_token = '', updated = ? WHERE id = ?", [$handle, $doc['pds'], $enc, atpc_now(), $old['id']]);
        else atpc_q('INSERT INTO atpc_session (user_id, did, handle, pds, data, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?)', [$uid, $f['did'], $handle, $doc['pds'], $enc, atpc_now(), atpc_now()]);
    } catch (Throwable $e) {
        $j = $r['code'] === 200 ? $r['json'] : [];
        if (is_string($j['refresh_token'] ?? $j['access_token'] ?? null))
            atpc_revoke(['refresh' => $j['refresh_token'] ?? '', 'access' => $j['access_token'] ?? '', 'revoke' => $f['revoke'], 'key' => $f['key'], 'as_nonce' => $nonce] + $c);
        throw $e;
    }
    // die ersetzte Sitzung beim Server beenden
    if ($old && is_array($prev = atpc_decrypt('atproto_client', (string)$old['data']))) atpc_revoke($prev);
    $id = (int)atpc_row('SELECT id FROM atpc_session WHERE user_id = ? AND did = ?', [$uid, $f['did']])['id'];
    atpc_q('UPDATE atpc_notify SET next_at = 0, fails = 0 WHERE session_id = ?', [$id]);   // neu verbunden: gleich wieder abfragen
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
/** als abgelaufen zeigen – nur, wenn die Zeile noch die ist, um die es ging (inzwischen neu verbunden → nichts tun) */
function atpc_expire(int $id, string $col = '', string $val = ''): void {
    $where = $col === 'lock_token' ? ' AND lock_token = ?' : ($col === 'data' ? ' AND data = ?' : '');
    atpc_q("UPDATE atpc_session SET state = 'abgelaufen', updated = ? WHERE id = ?" . $where, array_merge([atpc_now(), $id], $where !== '' ? [$val] : []));
    atpc_cache_drop($id);
}
/** Sperre je Konto holen → Merkmal oder '' (nach $wait Sekunden) */
function atpc_lock(int $id, float $wait): string {
    $lock = bin2hex(random_bytes(16));
    $until = microtime(true) + $wait;
    do {
        if (atpc_q('UPDATE atpc_session SET lock_until = ?, lock_token = ? WHERE id = ? AND lock_until < ?', [time() + ATPC_LOCK_TTL, $lock, $id, time()])->rowCount() === 1) return $lock;
        usleep(150000);
    } while (microtime(true) < $until);
    return '';
}
function atpc_unlock(int $id, string $lock): void { atpc_q('UPDATE atpc_session SET lock_until = 0 WHERE id = ? AND lock_token = ?', [$id, $lock]); }
/** entschlüsselte Werte der Zeile; nicht mehr zum heutigen Client passend → „neu verbinden“ */
function atpc_data(array $row): array {
    $d = atpc_decrypt('atproto_client', (string)$row['data']);
    $site = atpc_client_id();
    if (!is_array($d) || !isset($d['client_id'], $d['kid']) || (atpc_site() !== '' && $d['client_id'] !== $site)) {
        atpc_expire((int)$row['id'], 'data', (string)$row['data']);
        throw new AtpcError(ATPC_EXPIRED, 'expired');
    }
    return $d;
}

/**
 * Erneuern unter Sperre je Konto (der Erneuerungs-Token gilt nur einmal). $stale = Zugriffs-Token, der nicht mehr taugt; hat ihn inzwischen
 * jemand anders ersetzt, wird nichts gesendet. Vorher wird neu geprüft, welcher Server und Anmeldeserver zur DID gehören. Neue Token werden
 * gespeichert, bevor sie benutzt werden – und nur, solange die Sperre noch unsere ist. → entschlüsselte Werte
 */
function atpc_refresh(int $uid, int $id, string $stale): array {
    $until = microtime(true) + ATP_DEADLINE;
    while (true) {
        $row = atpc_load($uid, $id);
        if ($row['state'] !== 'ok') throw new AtpcError(ATPC_EXPIRED, 'expired');
        $d = atpc_data($row);
        if (!hash_equals($stale, (string)$d['access']) && $d['exp'] > atpc_now() + 30) return $d;
        if (($lock = atpc_lock($id, 0)) !== '') break;
        if (microtime(true) > $until) throw new AtpcError('Gerade nicht erreichbar – bitte noch einmal versuchen.');
        usleep(150000);
    }
    try {
        // nach dem Sperren noch einmal lesen: ein anderer kann zwischen Lesen und Sperren fertig geworden sein
        $row = atpc_load($uid, $id);
        $d = atpc_data($row);
        if (!hash_equals($stale, (string)$d['access']) && $d['exp'] > atpc_now() + 30) return $d;
        $dl = microtime(true) + ATP_DEADLINE;
        $doc = atp_did_doc((string)$row['did'], $dl);
        if (atp_auth_server($doc['pds'], $dl)['issuer'] !== $d['issuer']) { atpc_expire($id, 'lock_token', $lock); throw new AtpcError(ATPC_EXPIRED, 'expired'); }
        // ein neuer Handle, der sich nicht auflösen lässt, sperrt nicht aus: dann ohne Namen weiter (die DID zählt)
        try { $handle = $doc['handle'] !== '' && ($doc['handle'] === $row['handle'] || atp_resolve_handle($doc['handle'], $dl) === $row['did']) ? $doc['handle'] : ''; }
        catch (AtpError $e) { $handle = ''; }
        atpc_q('UPDATE atpc_session SET pds = ?, handle = ? WHERE id = ? AND lock_token = ?', [$doc['pds'], $handle, $id, $lock]);
        $nonce = (string)($d['as_nonce'] ?? '');
        $r = atpc_as_post($d['token'], $d, ['grant_type' => 'refresh_token', 'refresh_token' => $d['refresh']], $d['key'], $nonce, $dl);
        $err = (string)($r['json']['error'] ?? '');
        if (($r['code'] === 400 && $err === 'invalid_grant') || (in_array($r['code'], [400, 401], true) && $err === 'invalid_client')) { atpc_expire($id, 'lock_token', $lock); throw new AtpcError(ATPC_EXPIRED, 'expired'); }
        if ($r['code'] !== 200) throw new AtpcError('Der Anmeldeserver ist gerade nicht erreichbar.');
        try { $new = atpc_token_data($r, (string)$row['did'], $d['key'], !empty($d['write']), !empty($d['generic']), !empty($d['mit']), !empty($d['ord'])); }
        catch (AtpcError $e) { atpc_expire($id, 'lock_token', $lock); throw new AtpcError(ATPC_EXPIRED, 'expired'); }   // der alte Erneuerungs-Token ist verbraucht
        $new += ['token' => $d['token'], 'revoke' => $d['revoke'], 'as_nonce' => $nonce, 'issuer' => $d['issuer'], 'client_id' => $d['client_id'], 'kid' => $d['kid']];
        if (atpc_q('UPDATE atpc_session SET data = ?, updated = ? WHERE id = ? AND lock_token = ?', [crypto_encrypt('atproto_client', $new), atpc_now(), $id, $lock])->rowCount() !== 1) {
            atpc_revoke($new);   // inzwischen neu verbunden oder getrennt: diese Sitzung braucht niemand mehr
            return atpc_data(atpc_load($uid, $id));
        }
        return $new;
    } finally {
        atpc_unlock($id, $lock);
    }
}

/** beim Anmeldeserver widerrufen und lokal löschen → false = vom Server nicht bestätigt (lokal trotzdem gelöscht) */
function atpc_disconnect(int $uid, int $id): bool {
    if (!atpc_row('SELECT id FROM atpc_session WHERE id = ? AND user_id = ?', [$id, $uid])) return true;
    $lock = atpc_lock($id, 10);   // eine laufende Erneuerung erst fertig werden lassen, damit der gültige Token widerrufen wird
    $ok = false;
    try {
        $row = atpc_row('SELECT data FROM atpc_session WHERE id = ? AND user_id = ?', [$id, $uid]);
        $d = $row ? atpc_decrypt('atproto_client', (string)$row['data']) : null;
        $ok = is_array($d) && isset($d['client_id'], $d['kid']) && atpc_revoke($d);
    } catch (Throwable $e) { error_log('atproto: Widerruf fehlgeschlagen (' . get_class($e) . ')'); }
    atpc_q('DELETE FROM atpc_session WHERE id = ? AND user_id = ?', [$id, $uid]);
    atpc_q('DELETE FROM atpc_notify WHERE session_id = ? AND user_id = ?', [$id, $uid]);   // Merker und GhostPush-Einstellung
    atpc_q('DELETE FROM settings WHERE key = ?', ['gsw_lab_' . $uid . '_' . $id]);          // gemerkte Label-Dienste und Wahl
    if (function_exists('setting_cache')) { $cache = &setting_cache(); unset($cache['gsw_lab_' . $uid . '_' . $id]); unset($cache); }
    atpc_cache_drop($id);
    return $ok;
}
/** „Nur lesen“ gilt sofort, auch wenn die neue Anmeldung danach abgebrochen wird */
function atpc_write_off(int $uid, string $who): void {
    $who = ltrim(strtolower(trim($who)), '@');
    foreach (atpc_accounts($uid) as $a) {
        if ($who !== strtolower((string)$a['handle']) && $who !== strtolower((string)$a['did'])) continue;
        $lock = atpc_lock($a['id'], 10);   // eine laufende Erneuerung würde den alten Stand zurückschreiben
        try {
            $d = atpc_decrypt('atproto_client', (string)atpc_load($uid, $a['id'])['data']);
            if (is_array($d) && !empty($d['write'])) { $d['write'] = false; atpc_q('UPDATE atpc_session SET data = ?, updated = ? WHERE id = ? AND user_id = ?', [crypto_encrypt('atproto_client', $d), atpc_now(), $a['id'], $uid]); }
        } finally { if ($lock !== '') atpc_unlock($a['id'], $lock); }
    }
}
/** Kontolöschung */
function atpc_delete_user(int $uid): void {
    foreach (atpc_accounts($uid) as $a) atpc_disconnect($uid, $a['id']);
    atpc_q('DELETE FROM atpc_flow WHERE user_id = ?', [$uid]);
    atpc_q('DELETE FROM atpc_pub WHERE user_id = ?', [$uid]);
    atpc_q('DELETE FROM atpc_draft WHERE user_id = ?', [$uid]);
    atpc_q('DELETE FROM atpc_notify WHERE user_id = ?', [$uid]);
}
/** Aufgabenplaner: Zwischenspeicher nach 10 Minuten und abgelaufene Anmelde-Stände löschen */
function atpc_purge(): int {
    $n = atpc_q('DELETE FROM atpc_flow WHERE expires < ?', [atpc_now()])->rowCount();
    // Sende-Stände: nach 2 Tagen Inhalt weg; bei Beiträgen bleibt die Kennung als 'alt' stehen, damit nichts ein zweites Mal gesendet wird
    $n += atpc_q("DELETE FROM atpc_pub WHERE updated < ? AND (einmal LIKE 'v%' OR data = '')", [atpc_now() - 172800])->rowCount();
    $n += atpc_q("UPDATE atpc_pub SET data = 'alt' WHERE updated < ? AND data <> 'alt' AND einmal NOT LIKE 'v%'", [atpc_now() - 172800])->rowCount();
    if (is_dir(DATA_DIR . '/atproto-cache')) foreach (glob(DATA_DIR . '/atproto-cache/c*') ?: [] as $f) if (atpc_now() - (int)@filemtime($f) >= 600 && @unlink($f)) $n++;
    return $n;
}

// ---------------------------------------------------------------- Zwischenspeicher (kurz, verschlüsselt, je Konto)
function atpc_cache_dir(): string {
    $d = DATA_DIR . '/atproto-cache';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    return $d;
}
/** alles dieser Verbindung oder nur bestimmte Aufrufe ($nsids: Namensende, z. B. 'getPosts') */
function atpc_cache_drop(int $id, array $nsids = []): void {
    foreach ($nsids ?: ['*'] as $n) foreach (glob(atpc_cache_dir() . '/c' . $id . '_' . ($n === '*' ? '*' : $n . '_*') . '.php') ?: [] as $f) @unlink($f);
}
function atpc_cache_get(string $file, int $ttl): ?array {
    clearstatcache(true, $file);
    if (!is_file($file) || atpc_now() - (int)filemtime($file) >= $ttl) return null;
    if (atpc_keyfile('atproto_cache') !== 'ok') return null;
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
 * Eine Anfrage an den PDS der Verbindung mit DPoP: Nonce genau einmal wiederholen, abgelaufenes Token einmal erneuern, Bremse des Servers
 * merken. Wiederholt wird nur, wenn der Server die Anfrage sicher NICHT ausgeführt hat (Nonce bzw. Token abgelehnt).
 * → ['code', 'json', 'headers', 'body', 'err' (Fehlername + WWW-Authenticate)]
 */
function atpc_send(int $uid, int $id, string $method, string $nsid, string $qs, array $headers, string $body, int $timeout = 15): array {
    $row = atpc_load($uid, $id);
    if ($row['state'] !== 'ok') throw new AtpcError(ATPC_EXPIRED, 'expired');
    if ((int)$row['pause_until'] > atpc_now()) throw new AtpcError('Der Server bremst gerade – bitte in einer Minute noch einmal.', 'rate');
    $d = atpc_data($row);
    if ($d['exp'] <= atpc_now() + 30) $d = atpc_refresh($uid, $id, (string)$d['access']);
    $row = atpc_load($uid, $id);   // nach einer Erneuerung kann der Server des Kontos ein anderer sein
    $url = atp_origin((string)$row['pds']) . '/xrpc/' . $nsid;
    $nonce = (string)$row['nonce'];
    $nonced = false; $refreshed = false;
    while (true) {
        $h = array_merge(['Accept: application/json', 'Authorization: DPoP ' . $d['access'], 'DPoP: ' . atp_dpop($d['key'], $method, $url, $nonce, ['ath' => atp_b64(hash('sha256', $d['access'], true))])], $headers);
        $r = net_fetch($url . $qs, ['method' => $method, 'headers' => $h, 'body' => $body, 'redirects' => 0, 'max' => ATPC_MAX_BY[$nsid] ?? ATPC_MAX_BODY, 'timeout' => $timeout, 'connect' => 5,
            'deadline' => microtime(true) + max(ATP_DEADLINE, $timeout + 5), 'schemes' => ['https'], 'ports' => [443]]);
        $code = (int)$r['code'];
        $new = (string)($r['headers']['dpop-nonce'] ?? '');
        if (preg_match('/^[\x21-\x7e]{1,500}$/D', $new) && $new !== $nonce) { $nonce = $new; atpc_q('UPDATE atpc_session SET nonce = ? WHERE id = ?', [$nonce, $id]); }
        else $new = '';
        $j = json_decode((string)$r['body'], true);
        $j = is_array($j) ? $j : [];
        $err = (is_string($j['error'] ?? null) ? $j['error'] : '') . ' ' . (string)($r['headers']['www-authenticate'] ?? '');
        if (($code === 401 || $code === 400) && !$nonced && $new !== '' && str_contains($err, 'use_dpop_nonce')) { $nonced = true; continue; }
        if (($code === 401 && preg_match('/invalid_token|ExpiredToken|InvalidToken/', $err)) || ($code === 400 && str_contains($err, 'ExpiredToken'))) {
            if ($refreshed) { atpc_expire($id, 'data', (string)atpc_load($uid, $id)['data']); throw new AtpcError(ATPC_EXPIRED, 'expired'); }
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
        return ['code' => $code, 'json' => $j, 'headers' => (array)$r['headers'], 'body' => (string)$r['body'], 'err' => $err];
    }
}
/** Kopf „atproto-accept-labelers“: Moderationsdienst von Bluesky immer zuerst (redact), dann die weiteren ($labeler: DIDs mit Komma) */
function atpc_accept(string $labeler): array {
    $bsky = strtok(ATPC_MODSERVICE, '#');
    $o = [];
    foreach (explode(',', $labeler) as $d) if ($d !== '' && $d !== $bsky && atp_valid_did($d)) $o[$d] = $d;
    return $o ? array_merge([$bsky . ';redact'], array_slice(array_values($o), 0, ATPC_MAX_LABELERS - 1)) : [];
}
/**
 * Ein Lese-Aufruf für das Konto $id des Webseiten-Kontos $uid. Nur NSIDs aus ATPC_READ, nur GET, nur an den PDS dieses Kontos.
 * $labeler: zusätzlicher eigener Label-Dienst (DID) – der Moderationsdienst von Bluesky bleibt dann ausdrücklich dabei. $fresh: ohne Zwischenspeicher.
 */
function atpc_xrpc(int $uid, int $id, string $nsid, array $params = [], string $labeler = '', bool $fresh = false): array {
    $ttl = ATPC_READ[$nsid] ?? ATPC_MIT_READ[$nsid] ?? ATPC_ORD_READ[$nsid] ?? null;
    if ($ttl === null) throw new AtpcError('Unbekannte Aktion.');
    $row = atpc_load($uid, $id);
    if ($row['state'] !== 'ok') throw new AtpcError(ATPC_EXPIRED, 'expired');
    if (isset(ATPC_MIT_READ[$nsid]) && !atpc_mit($uid, $id)) throw new AtpcError('Dafür fehlt die Mitteilungs-Berechtigung dieser Verbindung.', 'right');
    if (isset(ATPC_ORD_READ[$nsid]) && !atpc_ord($uid, $id)) throw new AtpcError('Dafür fehlt die Berechtigung „Profil und Ordnung“ dieser Verbindung.', 'right');
    $qs = atpc_query($params);
    $cache = atpc_cache_dir() . '/c' . $id . '_' . substr($nsid, strrpos($nsid, '.') + 1) . '_' . hash('sha256', $row['did'] . "\n" . $nsid . $qs . "\n" . $labeler) . '.php';
    if (!$fresh && ($hit = atpc_cache_get($cache, $ttl)) !== null) return $hit;
    if (nw_rate_over('atpc|' . $id, ATPC_RATE)) throw new AtpcError('Zu viele Abrufe – bitte kurz warten.', 'rate');
    $h = [];
    if (str_starts_with($nsid, 'app.bsky.')) $h[] = 'atproto-proxy: ' . ATPC_APPVIEW;
    if ($accept = atpc_accept($labeler)) $h[] = 'atproto-accept-labelers: ' . implode(', ', $accept);
    $r = atpc_send($uid, $id, 'GET', $nsid, $qs, $h, '');
    $code = $r['code'];
    if ($code !== 200) {
        if ($code === 404 || ($code === 400 && preg_match('/NotFound|not found|Unknown(Feed|List)|InvalidRequest/i', $r['err']))) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
        if ($code === 403) throw new AtpcError('Dafür hat die Verbindung keine Berechtigung – bitte neu verbinden.');
        error_log('atproto: ' . $nsid . ' → ' . $code);   // nur Aufruf und Status
        throw new AtpcError('Gerade nicht erreichbar – bitte noch einmal versuchen.');
    }
    $j = json_decode($r['body'], true);
    if (!is_array($j)) throw new AtpcError('Die Antwort ist unlesbar.');
    // persönliche Angaben (Geburtsdatum, daraus abgeleitetes Alter) werden nie gespeichert und nicht weitergereicht
    if ($nsid === 'app.bsky.actor.getPreferences') $j['preferences'] = array_values(array_filter(is_array($j['preferences'] ?? null) ? $j['preferences'] : [],
        fn($p) => !in_array($p['$type'] ?? '', ['app.bsky.actor.defs#personalDetailsPref', 'app.bsky.actor.defs#declaredAgePref'], true)));
    atpc_cache_put($cache, $j);
    return $j;
}

/** Liste so teilen, dass jede Adresse kurz genug bleibt (kodierte Länge UND Anzahl) */
function atpc_chunks(string $name, array $values): array {
    $o = []; $part = []; $len = 0;
    foreach ($values as $v) {
        $n = strlen($name) + strlen(rawurlencode((string)$v)) + 2;
        if ($part && (count($part) >= ATPC_MAX_LIST || $len + $n > ATPC_MAX_QUERY)) { $o[] = $part; $part = []; $len = 0; }
        $part[] = $v; $len += $n;
    }
    if ($part) $o[] = $part;
    return $o;
}
/**
 * Die EINE Stelle für Lese-Aufrufe mit Listen in der Adresse: Stücke abrufen und $key zusammensetzen. Fällt ein Stück aus, bleibt der
 * Rest ($partial = true); erst wenn alle ausfallen (oder die Verbindung abgelaufen ist), wird geworfen.
 */
function atpc_xrpc_list(int $uid, int $id, string $nsid, string $param, array $values, string $key, string $labeler = '', ?bool &$partial = null): array {
    $partial = false;
    $o = []; $ok = 0; $error = null;
    foreach (atpc_chunks($param, $values) as $part) {
        try {
            $j = atpc_xrpc($uid, $id, $nsid, [$param => $part], $labeler);
            if (is_array($j[$key] ?? null)) $o = array_merge($o, array_values($j[$key]));
            $ok++;
        } catch (AtpError $e) {
            if ($e instanceof AtpcError && $e->why === 'expired') throw $e;
            $error = $e; $partial = true;
        }
    }
    if ($error && !$ok) throw $error;
    return $o;
}

/**
 * Einstellungen des Kontos als unveränderter Antworttext – nur zum Zurückschreiben (ghostsky_prefs.php): nie zwischengespeichert, nie
 * protokolliert (er kann persönliche Angaben enthalten).
 */
function atpc_prefs_raw(int $uid, int $id): string {
    if (nw_rate_over('atpc|' . $id, ATPC_RATE)) throw new AtpcError('Zu viele Abrufe – bitte kurz warten.', 'rate');
    $r = atpc_send($uid, $id, 'GET', 'app.bsky.actor.getPreferences', '', ['atproto-proxy: ' . ATPC_APPVIEW], '');
    if ($r['code'] !== 200) { error_log('atproto: app.bsky.actor.getPreferences → ' . $r['code']); throw new AtpcError('Gerade nicht erreichbar – bitte noch einmal versuchen.'); }
    return $r['body'];
}

// ---------------------------------------------------------------- Schreiben
/** neue TID (rkey): Mikrosekunden + Zufall, 13 Zeichen, streng steigend je Anfrage (atproto.com/specs/tid) */
function atpc_tid(): string {
    static $last = 0;
    $us = (int)(microtime(true) * 1000000);
    if ($us <= $last) $us = $last + 1;
    $last = $us;
    $n = ($us << 10) | random_int(0, 1023);
    $o = '';
    for ($i = 0; $i < 13; $i++) { $o = '234567abcdefghijklmnopqrstuvwxyz'[$n & 31] . $o; $n >>= 5; }
    return $o;
}
function atpc_rkey_ok(string $r): bool { return preg_match('/^[A-Za-z0-9._~:-]{1,512}$/D', $r) === 1 && $r !== '.' && $r !== '..'; }
/** Welches Recht braucht dieser Aufruf? '' = nicht erlaubt */
function atpc_need(string $nsid, array $body, string $mime): string {
    $c = (string)($body['collection'] ?? '');
    if ($nsid === 'com.atproto.repo.createRecord' || $nsid === 'com.atproto.repo.deleteRecord') {
        $a = $nsid === 'com.atproto.repo.createRecord' ? 'create' : 'delete';
        // Profil und Live-Status werden nie „angelegt“ (nur putRecord), das Profil nie gelöscht
        return in_array($c, ATPC_COLL, true) || (in_array($a, ATPC_ORD_REPO[$c] ?? [], true) && !($a === 'create' && isset(ATPC_PUT[$c]) && ATPC_PUT[$c] === 'self')) ? 'repo:' . $c . ':' . $a : '';
    }
    // ändern nur Profil, Live-Status, Listen und Starterpakete
    if ($nsid === 'com.atproto.repo.putRecord') return isset(ATPC_PUT[$c]) && (ATPC_PUT[$c] === '' || ($body['rkey'] ?? '') === ATPC_PUT[$c]) ? 'repo:' . $c . ':update' : '';
    if ($nsid === 'com.atproto.moderation.createReport') return 'rpc:' . $nsid . '|' . ATPC_MODSERVICE;
    if ($nsid === 'com.atproto.repo.uploadBlob') return $mime === 'video/mp4' || preg_match('#^image/(jpeg|png|webp)$#D', $mime) ? 'blob:' . $mime : '';
    if ($nsid === 'com.atproto.server.getServiceAuth') return in_array($body['lxm'] ?? '', ATPC_VIDEO_RPC, true) && preg_match('/^did:web:[a-z0-9.-]{1,253}$/D', (string)($body['aud'] ?? '')) ? 'rpc:' . $body['lxm'] . '|' . $body['aud'] : '';
    return $nsid !== 'com.atproto.repo.applyWrites' && (in_array($nsid, ATPC_WRITE_RPC, true) || isset(ATPC_MIT_WRITE[$nsid]) || isset(ATPC_ORD_WRITE[$nsid])) ? 'rpc:' . $nsid . '|' . ATPC_APPVIEW : '';
}
/** alle Rechte eines Aufrufs (applyWrites: je Eintrag eines); [] = nicht erlaubt */
function atpc_needs(string $nsid, array $body, string $mime): array {
    if ($nsid !== 'com.atproto.repo.applyWrites') return ($n = atpc_need($nsid, $body, $mime)) === '' ? [] : [$n];
    $writes = $body['writes'] ?? null;
    if (!is_array($writes) || !$writes || count($writes) > 200) return [];
    $o = [];
    foreach ($writes as $w) {
        $a = ['com.atproto.repo.applyWrites#create' => 'create', 'com.atproto.repo.applyWrites#delete' => 'delete'][$w['$type'] ?? ''] ?? '';
        $c = (string)($w['collection'] ?? '');
        if ($a === '' || !in_array($c, ATPC_APPLY[$a], true) || !atpc_rkey_ok((string)($w['rkey'] ?? ''))) return [];
        $o['repo:' . $c . ':' . $a] = 'repo:' . $c . ':' . $a;
    }
    return array_values($o);
}
/**
 * Ein Schreib-Aufruf. Nur ATPC_WRITE, nur mit erteiltem Recht; repo ist IMMER die DID der Verbindung. $body: Felder (bzw. Abfrage bei GET);
 * $raw/$mime für uploadBlob. why 'unknown' = vielleicht ausgeführt (keine Antwort).
 */
function atpc_write(int $uid, int $id, string $nsid, array $body = [], string $raw = '', string $mime = ''): array {
    $method = ATPC_WRITE[$nsid] ?? ATPC_MIT_WRITE[$nsid] ?? ATPC_ORD_WRITE[$nsid] ?? null;
    if ($method === null) throw new AtpcError('Unbekannte Aktion.');
    $row = atpc_load($uid, $id);
    if ($row['state'] !== 'ok') throw new AtpcError(ATPC_EXPIRED, 'expired');
    $needs = atpc_needs($nsid, $body, $mime);
    $d = atpc_data($row);
    if (!$needs || array_filter($needs, fn($n) => !atpc_can($d, $n))) throw new AtpcError('Dafür fehlt die Schreib-Berechtigung dieser Verbindung.', 'right');
    // Dienst-Token nur für genau diese Empfänger: Grenzen beim Video-Dienst abfragen, Hochladen zum eigenen Server
    if ($nsid === 'com.atproto.server.getServiceAuth') {
        $aud = ($body['lxm'] ?? '') === 'com.atproto.repo.uploadBlob' ? 'did:web:' . strtolower((string)parse_url((string)$row['pds'], PHP_URL_HOST)) : 'did:web:video.bsky.app';
        if (($body['aud'] ?? '') !== $aud) throw new AtpcError('Unbekannte Aktion.');
    }
    if ($nsid === 'com.atproto.repo.applyWrites') $body = ['repo' => (string)$row['did'], 'writes' => array_values($body['writes'])];
    elseif (str_starts_with($nsid, 'com.atproto.repo.') && $nsid !== 'com.atproto.repo.uploadBlob') {
        if (!atpc_rkey_ok((string)($body['rkey'] ?? ''))) throw new AtpcError('Unbekannte Aktion.');
        $body = ['repo' => (string)$row['did']] + $body;
    }
    $h = []; $qs = ''; $send = '';
    if (str_starts_with($nsid, 'app.bsky.')) $h[] = 'atproto-proxy: ' . ATPC_APPVIEW;
    if ($nsid === 'com.atproto.moderation.createReport') $h[] = 'atproto-proxy: ' . ATPC_MODSERVICE;
    if ($method === 'GET') $qs = atpc_query($body);
    elseif ($raw !== '') { $h[] = 'Content-Type: ' . $mime; $send = $raw; }
    else { $h[] = 'Content-Type: application/json'; $send = (string)json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
    $r = atpc_send($uid, $id, $method, $nsid, $qs, $h, $send, $raw !== '' ? 60 : 20);
    if ($r['code'] === 200) return $r['json'];
    error_log('atproto: ' . $nsid . ' → ' . $r['code']);
    if ($nsid === 'com.atproto.repo.putRecord' && str_contains($r['err'], 'InvalidSwap')) throw new AtpcError('Inzwischen anderswo geändert – nichts überschrieben.', 'swap');
    if ($r['code'] === 0 || $r['code'] >= 500) throw new AtpcError('Keine Antwort vom Server – bitte noch einmal versuchen.', 'unknown');
    if ($r['code'] === 403 || str_contains($r['err'], 'insufficient_scope') || str_contains($r['err'], 'ScopeMissing')) throw new AtpcError('Dafür fehlt die Schreib-Berechtigung dieser Verbindung.', 'right');
    throw new AtpcError('Der Server hat die Änderung abgelehnt.', 'denied');
}
/** Gibt es den Datensatz schon? (öffentlicher Abruf am PDS, ohne Token) → cid, '' = nein */
function atpc_record_cid(string $pds, string $did, string $coll, string $rkey): string {
    $r = net_fetch(atp_origin($pds) . '/xrpc/com.atproto.repo.getRecord' . atpc_query(['repo' => $did, 'collection' => $coll, 'rkey' => $rkey]),
        ['headers' => ['Accept: application/json'], 'redirects' => 0, 'max' => ATPC_MAX_BODY, 'timeout' => 10, 'connect' => 5, 'schemes' => ['https'], 'ports' => [443]]);
    $j = json_decode((string)$r['body'], true);
    if ((int)$r['code'] === 200 && is_string($j['cid'] ?? null)) return $j['cid'];
    if ((int)$r['code'] === 400 || (int)$r['code'] === 404) return '';
    throw new AtpcError('Keine Antwort vom Server – bitte noch einmal versuchen.', 'unknown');
}
/** eigener Datensatz, unverändert als JSON-Text → ['cid', 'value'] oder null = gibt es noch nicht. Alles andere wirft (dann nie schreiben). */
function atpc_record_raw(string $pds, string $did, string $coll, string $rkey): ?array {
    require_once __DIR__ . '/ghostsky_prefs.php';
    $r = net_fetch(atp_origin($pds) . '/xrpc/com.atproto.repo.getRecord' . atpc_query(['repo' => $did, 'collection' => $coll, 'rkey' => $rkey]),
        ['headers' => ['Accept: application/json'], 'redirects' => 0, 'max' => ATPC_MAX_BODY, 'timeout' => 10, 'connect' => 5, 'schemes' => ['https'], 'ports' => [443]]);
    $body = (string)$r['body'];
    $j = json_decode($body, true);
    if ((int)$r['code'] === 400 && ($j['error'] ?? '') === 'RecordNotFound') return null;
    $m = (int)$r['code'] === 200 ? gsp_map($body) : null;
    $cid = $j['cid'] ?? null;
    if ($m === null || !isset($m['value']) || !is_string($cid) || $cid === '' || gsp_map($m['value'][1]) === null) throw new AtpcError('Gerade nicht erreichbar – bitte noch einmal versuchen.');
    return ['cid' => $cid, 'value' => $m['value'][1]];
}
/** Datensatz schreiben (Text unverändert übernommen); $swap: Stand, den er ersetzt – null = es darf noch keinen geben */
function atpc_put_record(int $uid, int $id, string $coll, string $rkey, string $record, ?string $swap): void {
    $did = (string)atpc_load($uid, $id)['did'];
    $raw = '{"repo":' . json_encode($did) . ',"collection":' . json_encode($coll) . ',"rkey":' . json_encode($rkey) . ',"record":' . $record . ',"swapRecord":' . json_encode($swap) . '}';
    atpc_write($uid, $id, 'com.atproto.repo.putRecord', ['collection' => $coll, 'rkey' => $rkey], $raw, 'application/json');
}
function atpc_put_profile(int $uid, int $id, string $record, ?string $swap): void { atpc_put_record($uid, $id, 'app.bsky.actor.profile', 'self', $record, $swap); }
/** eigene Datensätze einer Sammlung, eine Seite (öffentlicher Abruf am PDS, ohne Token) → ['records' => [...], 'cursor' => '']. Wirft bei allem anderen. */
function atpc_list_records(string $pds, string $did, string $coll, string $cursor = ''): array {
    $r = net_fetch(atp_origin($pds) . '/xrpc/com.atproto.repo.listRecords' . atpc_query(['repo' => $did, 'collection' => $coll, 'limit' => 100, 'cursor' => $cursor]),
        ['headers' => ['Accept: application/json'], 'redirects' => 0, 'max' => ATPC_MAX_BODY, 'timeout' => 10, 'connect' => 5, 'schemes' => ['https'], 'ports' => [443]]);
    $j = json_decode((string)$r['body'], true);
    if ((int)$r['code'] !== 200 || !is_array($j['records'] ?? null)) throw new AtpcError('Gerade nicht erreichbar – bitte noch einmal versuchen.');
    return ['records' => $j['records'], 'cursor' => is_string($j['cursor'] ?? null) && $j['records'] ? $j['cursor'] : ''];
}
