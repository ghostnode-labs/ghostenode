<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * AT-Protokoll-OAuth als reiner Nachweis „dieses Bluesky-Konto gehört mir“ (GhostLabels, labels.php). Eigene Umsetzung.
 * Öffentlicher Client, Umfang nur „atproto“, PAR, PKCE S256, DPoP ES256 mit Nonce-Wiederholung. Das Token wird geprüft und sofort
 * verworfen – nie gespeichert, nie protokolliert. Alle Abrufe über net_fetch() (SSRF-Schutz), nur https, klein, ohne Weiterleitungen (Ausnahme: Handle-Nachweis, je Sprung geprüft).
 * Zum Verständnis gelesen: atproto.com/specs/oauth, /did, /handle (keine Code-Übernahme); RFC 7636, 9126, 9207, 9449.
 * Test-Haken: $GLOBALS['__net_http'], $GLOBALS['__net_resolve'] (netguard), $GLOBALS['__atp_dns'] = fn(string $name): array (TXT-Werte).
 */
require_once __DIR__ . '/../core/netguard.php';

class AtpError extends InvalidArgumentException {}

const ATP_PLC = 'https://plc.directory';
const ATP_MAX = 65536;       // Byte je Antwort
const ATP_DEADLINE = 25;     // Sekunden für alle Abrufe eines Schritts

/** DID wie der Signier-Dienst sie annimmt (server/labels/SYNC.md); höchstens 190 Zeichen (Schlüssel in der Datenbank) */
function atp_valid_did(string $did): bool {
    return strlen($did) <= 190 && preg_match('/^did:(plc:[a-z2-7]{24}|web:[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?)$/D', $did) === 1;
}
function atp_valid_handle(string $h): bool {
    return strlen($h) <= 253 && preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/D', $h) === 1
        && !preg_match('/\.(alt|arpa|example|internal|invalid|local|localhost|onion)$/D', $h);
}

/** ein Abruf → ['code', 'headers', 'body']; Weiterleitungen nur mit $hops > 0 (jeder Sprung wird neu geprüft, nur https/443) */
function atp_fetch(string $method, string $url, array $headers = [], string $body = '', ?float $deadline = null, int $hops = 0): array {
    $o = ['method' => $method, 'headers' => array_merge(['Accept: application/json'], $headers), 'body' => $body, 'redirects' => $hops,
        'max' => ATP_MAX, 'timeout' => 8, 'connect' => 5, 'schemes' => ['https'], 'ports' => [443]];
    if ($deadline !== null) $o['deadline'] = $deadline;
    $r = net_fetch($url, $o);
    return ['code' => (int)$r['code'], 'headers' => (array)$r['headers'], 'body' => (string)$r['body']];
}
function atp_get_json(string $url, float $deadline, string $what): array {
    $r = atp_fetch('GET', $url, [], '', $deadline);
    $j = $r['code'] === 200 ? json_decode($r['body'], true) : null;
    if (!is_array($j)) throw new AtpError($what . ' ist nicht abrufbar.');
    return $j;
}
/** https-Ursprung ohne Pfad, Anfrage, Zugangsdaten oder fremden Port */
function atp_origin(string $url): string {
    if (!preg_match('#^https://([a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?)/?$#D', $url, $m)) throw new AtpError('Ungültige Server-Adresse.');
    return 'https://' . $m[1];
}

function atp_dns_txt(string $name): array {
    if (isset($GLOBALS['__atp_dns'])) return array_values((array)($GLOBALS['__atp_dns'])($name));
    $o = [];
    foreach ((array)@dns_get_record($name, DNS_TXT) as $r) if (isset($r['txt'])) $o[] = (string)$r['txt'];
    return $o;
}
/** Handle → DID (DNS-TXT _atproto.<handle>, sonst https://<handle>/.well-known/atproto-did; dort erlaubt die Spezifikation Weiterleitungen) */
function atp_resolve_handle(string $handle, float $deadline): string {
    $dids = [];
    foreach (atp_dns_txt('_atproto.' . $handle) as $t) if (str_starts_with($t, 'did=')) $dids[substr($t, 4)] = true;
    if (count($dids) > 1) throw new AtpError('Der Handle zeigt auf mehrere Konten.');
    if ($dids) $did = (string)array_key_first($dids);
    else {
        $r = atp_fetch('GET', 'https://' . $handle . '/.well-known/atproto-did', [], '', $deadline, 3);
        $did = $r['code'] === 200 ? trim($r['body']) : '';
    }
    if (!atp_valid_did($did)) throw new AtpError('Diesen Handle gibt es nicht oder er lässt sich nicht auflösen.');
    return $did;
}
/** DID-Dokument → ['handle' => erster at://-Name, 'pds' => Ursprung] */
function atp_did_doc(string $did, float $deadline): array {
    if (!atp_valid_did($did)) throw new AtpError('Ungültige Kennung.');
    $url = str_starts_with($did, 'did:plc:') ? ATP_PLC . '/' . $did : 'https://' . substr($did, 8) . '/.well-known/did.json';
    $d = atp_get_json($url, $deadline, 'Das Namensverzeichnis');
    if (($d['id'] ?? '') !== $did) throw new AtpError('Das Namensverzeichnis antwortet für ein anderes Konto.');
    $handle = '';
    foreach ((array)($d['alsoKnownAs'] ?? []) as $a) if (is_string($a) && str_starts_with($a, 'at://')) { $handle = strtolower(substr($a, 5)); break; }
    $pds = '';
    foreach ((array)($d['service'] ?? []) as $s) {
        if (is_array($s) && in_array($s['id'] ?? '', ['#atproto_pds', $did . '#atproto_pds'], true) && ($s['type'] ?? '') === 'AtprotoPersonalDataServer' && is_string($s['serviceEndpoint'] ?? null)) { $pds = atp_origin($s['serviceEndpoint']); break; }
    }
    if ($pds === '') throw new AtpError('Zu diesem Konto ist kein Bluesky-Server eingetragen.');
    return ['handle' => atp_valid_handle($handle) ? $handle : '', 'pds' => $pds];
}
/** Eingabe (Handle oder DID) → ['did', 'handle', 'pds'] – der Handle muss in BEIDE Richtungen passen */
function atp_identity(string $input, float $deadline): array {
    $in = trim($input);
    if (str_starts_with($in, '@')) $in = substr($in, 1);
    if (str_starts_with($in, 'did:')) {
        $doc = atp_did_doc($in, $deadline);
        if ($doc['handle'] === '' || atp_resolve_handle($doc['handle'], $deadline) !== $in) throw new AtpError('Der Handle dieses Kontos passt nicht zur Kennung.');
        return ['did' => $in] + $doc;
    }
    $h = strtolower($in);
    if (!atp_valid_handle($h)) throw new AtpError('Bitte deinen Handle angeben, z. B. name.bsky.social.');
    $did = atp_resolve_handle($h, $deadline);
    $doc = atp_did_doc($did, $deadline);
    if ($doc['handle'] !== $h) throw new AtpError('Der Handle dieses Kontos passt nicht zur Kennung.');
    return ['did' => $did] + $doc;
}
/** Anmeldeserver eines Bluesky-Servers (PDS) → geprüfte Metadaten */
function atp_auth_server(string $pds, float $deadline): array {
    $res = atp_get_json($pds . '/.well-known/oauth-protected-resource', $deadline, 'Der Bluesky-Server');
    $list = $res['authorization_servers'] ?? null;
    if (!is_array($list) || count($list) !== 1 || !is_string($list[0])) throw new AtpError('Der Bluesky-Server nennt keinen eindeutigen Anmeldeserver.');
    $iss = atp_origin($list[0]);
    $m = atp_get_json($iss . '/.well-known/oauth-authorization-server', $deadline, 'Der Anmeldeserver');
    $has = fn(string $k, string $v) => in_array($v, (array)($m[$k] ?? []), true);
    if (($m['issuer'] ?? '') !== $iss || !$has('response_types_supported', 'code') || !$has('grant_types_supported', 'authorization_code')
        || !$has('code_challenge_methods_supported', 'S256') || !$has('token_endpoint_auth_methods_supported', 'none') || !$has('dpop_signing_alg_values_supported', 'ES256')
        || !$has('scopes_supported', 'atproto') || ($m['authorization_response_iss_parameter_supported'] ?? false) !== true
        || ($m['require_pushed_authorization_requests'] ?? false) !== true || ($m['client_id_metadata_document_supported'] ?? false) !== true)
        throw new AtpError('Der Anmeldeserver erfüllt die Vorgaben von AT-Protokoll nicht.');
    foreach (['authorization_endpoint', 'token_endpoint', 'pushed_authorization_request_endpoint'] as $k) {
        $u = $m[$k] ?? '';
        if (!is_string($u) || !preg_match('#^https://[A-Za-z0-9._~:/?=&%-]+$#D', $u) || strpos($u, '@') !== false || !net_url_ok($u, ['schemes' => ['https'], 'ports' => [443]]))
            throw new AtpError('Der Anmeldeserver nennt eine ungültige Adresse.');
    }
    // Zusätze für vertrauliche Clients (inc/modules/atproto_client.php); GhostLabels nutzt sie nicht
    $rev = $m['revocation_endpoint'] ?? '';
    if (!is_string($rev) || !preg_match('#^https://[A-Za-z0-9._~:/?=&%-]+$#D', $rev) || !net_url_ok($rev, ['schemes' => ['https'], 'ports' => [443]])) $rev = '';
    return ['issuer' => $iss, 'authorize' => $m['authorization_endpoint'], 'token' => $m['token_endpoint'], 'par' => $m['pushed_authorization_request_endpoint'], 'revoke' => $rev,
        'confidential' => $has('token_endpoint_auth_methods_supported', 'private_key_jwt') && $has('token_endpoint_auth_signing_alg_values_supported', 'ES256') && $has('grant_types_supported', 'refresh_token')];
}

// ---------- DPoP ----------
function atp_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
/** neues P-256-Schlüsselpaar (PEM) je Ablauf */
function atp_key_new(): string {
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    if (!$k || !openssl_pkey_export($k, $pem)) throw new AtpError('Schlüssel ließ sich nicht erzeugen (openssl).');
    return $pem;
}
/** ECDSA-Signatur aus DER in die feste Form r‖s (64 Byte) */
function atp_der_to_raw(string $der): string {
    $p = 2 + (ord($der[1]) === 0x81 ? 1 : 0);
    $o = '';
    for ($i = 0; $i < 2; $i++) {
        if (ord($der[$p]) !== 2) throw new AtpError('Signatur unlesbar.');
        $len = ord($der[$p + 1]);
        $o .= str_pad(ltrim(substr($der, $p + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
        $p += 2 + $len;
    }
    return $o;
}
function atp_dpop(string $pem, string $method, string $url, string $nonce = '', array $extra = []): string {
    $key = openssl_pkey_get_private($pem);
    $ec = $key ? (openssl_pkey_get_details($key)['ec'] ?? null) : null;
    if (!$ec) throw new AtpError('Schlüssel unlesbar.');
    $pad = fn(string $b) => atp_b64(str_pad($b, 32, "\0", STR_PAD_LEFT));
    $head = ['typ' => 'dpop+jwt', 'alg' => 'ES256', 'jwk' => ['kty' => 'EC', 'crv' => 'P-256', 'x' => $pad($ec['x']), 'y' => $pad($ec['y'])]];
    $body = ['jti' => atp_b64(random_bytes(18)), 'htm' => $method, 'htu' => preg_replace('/[?#].*$/', '', $url), 'iat' => time()] + ($nonce !== '' ? ['nonce' => $nonce] : []) + $extra;   // $extra z. B. „ath“ bei Abrufen mit Zugriffs-Token
    $in = atp_b64(json_encode($head, JSON_UNESCAPED_SLASHES)) . '.' . atp_b64(json_encode($body, JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($in, $der, $key, OPENSSL_ALGO_SHA256)) throw new AtpError('Signieren fehlgeschlagen.');
    return $in . '.' . atp_b64(atp_der_to_raw($der));
}
/** POST mit DPoP; verlangt der Server eine Nonce, genau eine Wiederholung. $nonce wird nachgeführt → ['code', 'json'] */
function atp_post(string $url, array $params, string $pem, string &$nonce, float $deadline): array {
    for ($try = 0; $try < 2; $try++) {
        $r = atp_fetch('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'DPoP: ' . atp_dpop($pem, 'POST', $url, $nonce)], http_build_query($params, '', '&', PHP_QUERY_RFC3986), $deadline);
        $j = json_decode($r['body'], true);
        $j = is_array($j) ? $j : [];
        $new = (string)($r['headers']['dpop-nonce'] ?? '');
        if (!preg_match('/^[\x21-\x7e]{1,500}$/D', $new)) $new = '';
        $again = in_array($r['code'], [400, 401], true) && ($j['error'] ?? '') === 'use_dpop_nonce' && $new !== '';
        if ($new !== '') $nonce = $new;
        if (!$again || $try === 1) return ['code' => $r['code'], 'json' => $j];
    }
    return ['code' => 0, 'json' => []];
}

/** Schritt 1: Konto auflösen, PAR senden → ['url' => Weiterleitung, 'flow' => geheim zu haltender Zwischenstand] */
function atp_start(string $input, string $clientId, string $redirect): array {
    $dl = microtime(true) + ATP_DEADLINE;
    $id = atp_identity($input, $dl);
    $as = atp_auth_server($id['pds'], $dl);
    $pem = atp_key_new();
    $state = atp_b64(random_bytes(32));
    $verifier = atp_b64(random_bytes(48));
    $nonce = '';
    $r = atp_post($as['par'], ['client_id' => $clientId, 'redirect_uri' => $redirect, 'response_type' => 'code', 'scope' => 'atproto', 'state' => $state,
        'code_challenge' => atp_b64(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256', 'login_hint' => $id['handle']], $pem, $nonce, $dl);
    $uri = $r['json']['request_uri'] ?? null;
    if (!in_array($r['code'], [200, 201], true) || !is_string($uri) || $uri === '' || strlen($uri) > 2000) throw new AtpError('Der Anmeldeserver hat die Anfrage abgelehnt.');
    return ['url' => $as['authorize'] . (strpos($as['authorize'], '?') === false ? '?' : '&') . http_build_query(['client_id' => $clientId, 'request_uri' => $uri], '', '&', PHP_QUERY_RFC3986),
        'flow' => ['state' => $state, 'did' => $id['did'], 'verifier' => $verifier, 'key' => $pem, 'nonce' => $nonce, 'issuer' => $as['issuer'], 'token' => $as['token'],
            'client_id' => $clientId, 'redirect' => $redirect]];
}
/** Schritt 2: Rückkehr prüfen (iss, Code, sub, Umfang, Anmeldeserver der DID) → ['did', 'handle']. state prüft der Aufrufer. */
function atp_finish(array $flow, array $q): array {
    $str = fn(string $k) => is_string($q[$k] ?? null) ? $q[$k] : '';
    if (!hash_equals((string)$flow['issuer'], $str('iss'))) throw new AtpError('Die Antwort kam nicht vom erwarteten Anmeldeserver.');
    if ($str('error') !== '') throw new AtpError('Die Anmeldung wurde abgebrochen.');
    $code = $str('code');
    if ($code === '' || strlen($code) > 2000) throw new AtpError('Die Anmeldung wurde abgebrochen.');
    $dl = microtime(true) + ATP_DEADLINE;
    $nonce = (string)$flow['nonce'];
    $r = atp_post($flow['token'], ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $flow['redirect'], 'client_id' => $flow['client_id'],
        'code_verifier' => $flow['verifier']], $flow['key'], $nonce, $dl);
    $j = $r['json'];
    $sub = is_string($j['sub'] ?? null) ? $j['sub'] : '';
    $scope = is_string($j['scope'] ?? null) ? explode(' ', $j['scope']) : [];
    $type = is_string($j['token_type'] ?? null) ? $j['token_type'] : '';
    unset($r, $j);   // Zugriffs- und Erneuerungs-Token: sofort verwerfen
    if (strcasecmp($type, 'DPoP') !== 0 || !in_array('atproto', $scope, true)) throw new AtpError('Die Anmeldung ist fehlgeschlagen.');
    if (!hash_equals((string)$flow['did'], $sub)) throw new AtpError('Angemeldet wurde ein anderes Konto als angegeben.');
    // gehört dieser Anmeldeserver wirklich (noch) zur DID? Frisch auflösen
    $doc = atp_did_doc($sub, $dl);
    if (atp_auth_server($doc['pds'], $dl)['issuer'] !== $flow['issuer']) throw new AtpError('Dieser Anmeldeserver gehört nicht zu deinem Konto.');
    $handle = $doc['handle'] !== '' && atp_resolve_handle($doc['handle'], $dl) === $sub ? $doc['handle'] : '';
    return ['did' => $sub, 'handle' => $handle];
}
