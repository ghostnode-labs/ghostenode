<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Attrappe für die Tests von GhostLabels: Namensverzeichnis, Bluesky-Server (PDS) und Anmeldeserver – nur Beispiel-Domains und -DIDs, kein Netz.
 * Der Anmeldeserver prüft DPoP-Signatur, Nonce und PKCE wirklich. Zustand in $GLOBALS['FAKE_FILE'] (auch über Prozesse hinweg).
 * $GLOBALS['FAKE'] verstellt das Verhalten (Angriffe), $GLOBALS['FAKE_CALLS'] zählt die Abrufe.
 */
const FK_DID = 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa';
const FK_HANDLE = 'alice.beispiel.de';
const FK_PDS = 'https://pds.beispiel.de';
const FK_AS = 'https://auth.beispiel.de';
$GLOBALS['FAKE'] = $GLOBALS['FAKE'] ?? [];
$GLOBALS['FAKE_CALLS'] = [];

function fk_state(?array $set = null): array {
    $f = $GLOBALS['FAKE_FILE'];
    if ($set !== null) file_put_contents($f, json_encode($set));
    return is_file($f) ? (array)json_decode((string)file_get_contents($f), true) : [];
}
function fk_cfg(string $k, $def = null) { $s = fk_state()['cfg'] ?? []; return $GLOBALS['FAKE'][$k] ?? $s[$k] ?? $def; }
function fk_unb64(string $s): string { return base64_decode(strtr($s, '-_', '+/')); }
function fk_json($d, int $code = 200, array $h = []): array { return ['code' => $code, 'headers' => ['content-type' => 'application/json'] + $h, 'body' => json_encode($d, JSON_UNESCAPED_SLASHES)]; }
/** DPoP-Nachweis prüfen → Nutzlast oder null */
function fk_dpop(array $headers, string $method, string $url): ?array {
    foreach ($headers as $h) if (stripos($h, 'DPoP: ') === 0) {
        [$a, $b, $c] = explode('.', substr($h, 6));
        $head = json_decode(fk_unb64($a), true); $body = json_decode(fk_unb64($b), true); $sig = fk_unb64($c);
        if (($head['typ'] ?? '') !== 'dpop+jwt' || ($head['alg'] ?? '') !== 'ES256' || strlen($sig) !== 64 || isset($head['jwk']['d'])) return null;
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004') . fk_unb64($head['jwk']['x']) . fk_unb64($head['jwk']['y']);
        $int = function (string $v) { $v = ltrim($v, "\0"); if ($v === '' || ord($v[0]) > 127) $v = "\0" . $v; return "\x02" . chr(strlen($v)) . $v; };
        $seq = $int(substr($sig, 0, 32)) . $int(substr($sig, 32));
        if (openssl_verify("$a.$b", "\x30" . chr(strlen($seq)) . $seq, "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64) . "-----END PUBLIC KEY-----\n", OPENSSL_ALGO_SHA256) !== 1) return null;
        return ($body['htm'] ?? '') === $method && ($body['htu'] ?? '') === $url && abs(time() - (int)($body['iat'] ?? 0)) < 60 && !empty($body['jti']) ? $body : null;
    }
    return null;
}
$GLOBALS['__net_resolve'] = fn(string $host) => fk_cfg('ips', [])[$host] ?? ['93.184.216.34'];
$GLOBALS['__atp_dns'] = function (string $name) {
    $map = fk_cfg('dns', ['_atproto.' . FK_HANDLE => ['did=' . FK_DID]]);
    return $map[$name] ?? [];
};
$GLOBALS['__net_http'] = function (string $method, string $url, string $ip, array $headers, string $body): array {
    $GLOBALS['FAKE_CALLS'][] = "$method $url";
    $over = fk_cfg('http', []);
    if (isset($over[$url])) return $over[$url];
    $did = FK_DID;
    if ($url === ATP_PLC . '/' . $did) return fk_json(['id' => fk_cfg('doc_id', $did), 'alsoKnownAs' => ['at://' . fk_cfg('handle', FK_HANDLE)],
        'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => fk_cfg('pds', FK_PDS)]]]);
    $as = fk_cfg('as', FK_AS);
    if ($url === fk_cfg('pds', FK_PDS) . '/.well-known/oauth-protected-resource') return fk_json(['authorization_servers' => fk_cfg('as_list', [$as])]);
    if ($url === $as . '/.well-known/oauth-authorization-server') return fk_json(fk_cfg('meta', []) + ['issuer' => $as, 'authorization_endpoint' => $as . '/authorize',
        'token_endpoint' => $as . '/token', 'pushed_authorization_request_endpoint' => $as . '/par', 'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'], 'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
        'dpop_signing_alg_values_supported' => ['ES256'], 'scopes_supported' => ['atproto', 'transition:generic'], 'authorization_response_iss_parameter_supported' => true,
        'require_pushed_authorization_requests' => true, 'client_id_metadata_document_supported' => true]);
    if ($method === 'POST' && ($url === $as . '/par' || $url === $as . '/token')) {
        parse_str($body, $p);
        $proof = fk_dpop($headers, 'POST', $url);
        if (!$proof) return fk_json(['error' => 'invalid_dpop_proof'], 400);
        $st = fk_state();
        $nonce = str_ends_with($url, '/par') ? 'nonce-par' : 'nonce-token';
        if (($proof['nonce'] ?? '') !== $nonce) return fk_json(['error' => 'use_dpop_nonce'], 400, ['dpop-nonce' => $nonce]);
        if (str_ends_with($url, '/par')) { $st['par'] = $p; fk_state($st); return fk_json(['request_uri' => 'urn:ietf:params:oauth:request_uri:beispiel', 'expires_in' => 60], 201); }
        $par = $st['par'] ?? [];
        if (($p['code'] ?? '') !== 'CODE-OK' || ($p['client_id'] ?? '') !== ($par['client_id'] ?? '-')
            || rtrim(strtr(base64_encode(hash('sha256', (string)($p['code_verifier'] ?? ''), true)), '+/', '-_'), '=') !== ($par['code_challenge'] ?? '-')) return fk_json(['error' => 'invalid_grant'], 400);
        return fk_json(fk_cfg('token', []) + ['access_token' => 'GEHEIM-ZUGRIFF', 'refresh_token' => 'GEHEIM-ERNEUERN', 'token_type' => 'DPoP', 'scope' => 'atproto', 'sub' => FK_DID]);
    }
    return ['code' => 404, 'headers' => [], 'body' => ''];
};
