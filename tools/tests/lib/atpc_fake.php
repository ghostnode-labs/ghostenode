<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Attrappe für GhostSky im Browser: Namensverzeichnis, PDS, Anmeldeserver und App-Ansicht – nur ausgedachte Inhalte und Beispiel-Domains, kein Netz.
 * Prüft DPoP (Signatur, Nonce, ath), PKCE, den Client-Nachweis gegen die veröffentlichten Angaben und den Erneuerungs-Token nur einmal.
 * Zustand in $GLOBALS['FAKE_FILE'] (auch über Prozesse hinweg), Verstellungen in $GLOBALS['FAKE'], Abrufe in $GLOBALS['FAKE_CALLS'].
 */
const AF_DID = 'did:plc:aaaaaaaaaaaaaaaaaaaaaaaa';
const AF_DID2 = 'did:plc:bbbbbbbbbbbbbbbbbbbbbbbb';
const AF_HANDLE = 'alice.beispiel.de';
const AF_HANDLE2 = 'bert.beispiel.de';
const AF_PDS = 'https://pds.beispiel.de';
const AF_AS = 'https://auth.beispiel.de';
$GLOBALS['FAKE'] = $GLOBALS['FAKE'] ?? [];
$GLOBALS['FAKE_CALLS'] = [];

function af_state(?array $set = null): array {
    $f = $GLOBALS['FAKE_FILE'];
    if ($set !== null) file_put_contents($f, json_encode($set), LOCK_EX);
    return is_file($f) ? (array)json_decode((string)file_get_contents($f), true) : [];
}
function af_cfg(string $k, $def = null) { return $GLOBALS['FAKE'][$k] ?? (af_state()['cfg'][$k] ?? $def); }
function af_unb64(string $s): string { return base64_decode(strtr($s, '-_', '+/')); }
function af_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function af_json($d, int $code = 200, array $h = []): array { return ['code' => $code, 'headers' => ['content-type' => 'application/json'] + $h, 'body' => json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]; }
/** JWT (ES256) gegen ein JWK prüfen → [kopf, nutzlast] oder null */
function af_jwt(string $jwt, ?array $jwk = null): ?array {
    $p = explode('.', $jwt);
    if (count($p) !== 3) return null;
    [$a, $b, $c] = $p;
    $head = json_decode(af_unb64($a), true); $body = json_decode(af_unb64($b), true); $sig = af_unb64($c);
    $jwk ??= $head['jwk'] ?? null;
    if (($head['alg'] ?? '') !== 'ES256' || strlen($sig) !== 64 || !$jwk || isset($jwk['d'])) return null;
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004') . af_unb64($jwk['x']) . af_unb64($jwk['y']);
    $int = function (string $v) { $v = ltrim($v, "\0"); if ($v === '' || ord($v[0]) > 127) $v = "\0" . $v; return "\x02" . chr(strlen($v)) . $v; };
    $seq = $int(substr($sig, 0, 32)) . $int(substr($sig, 32));
    return openssl_verify("$a.$b", "\x30" . chr(strlen($seq)) . $seq, "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64) . "-----END PUBLIC KEY-----\n", OPENSSL_ALGO_SHA256) === 1 ? [$head, $body] : null;
}
function af_head(array $headers, string $name): string {
    foreach ($headers as $h) if (stripos($h, $name . ': ') === 0) return substr($h, strlen($name) + 2);
    return '';
}
function af_dpop(array $headers, string $method, string $url): ?array {
    $r = af_jwt(af_head($headers, 'DPoP'));
    if (!$r || ($r[0]['typ'] ?? '') !== 'dpop+jwt') return null;
    $b = $r[1];
    return ($b['htm'] ?? '') === $method && ($b['htu'] ?? '') === $url && abs(time() - (int)($b['iat'] ?? 0)) < 60 && !empty($b['jti']) ? $b : null;
}
/** Client-Nachweis (private_key_jwt) gegen die eigenen veröffentlichten Angaben */
function af_client_ok(array $p): bool {
    $m = atpc_metadata();
    if (!$m || ($p['client_id'] ?? '') !== $m['client_id'] || ($p['client_assertion_type'] ?? '') !== 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer') return false;
    $r = af_jwt((string)($p['client_assertion'] ?? ''), $m['jwks']['keys'][0]);
    if (!$r || ($r[0]['kid'] ?? '') !== $m['jwks']['keys'][0]['kid']) return false;
    $b = $r[1];
    $st = af_state();
    if (isset($st['jti'][$b['jti'] ?? ''])) return false;
    $st['jti'][$b['jti']] = 1; af_state($st);
    return ($b['iss'] ?? '') === $m['client_id'] && ($b['sub'] ?? '') === $m['client_id'] && ($b['aud'] ?? '') === AF_AS && (int)$b['exp'] > time() && (int)$b['exp'] < time() + 120;
}
function af_cfg_png(): string {
    $im = imagecreatetruecolor(40, 20); imagefill($im, 0, 0, imagecolorallocate($im, 200, 100, 50));
    ob_start(); imagepng($im); return (string)ob_get_clean();
}
/** Speichern: ersetzt alles, was diese Anmeldung sehen darf – personalDetailsPref bleibt, ein mitgeschicktes declaredAgePref fällt weg */
function af_prefs_store(string $sent, string $old): string {
    $top = gsp_map($sent);
    $new = array_values(array_filter(gsp_items($top['preferences'][1] ?? '[]') ?? [], fn($r) => gsp_type($r) !== 'app.bsky.actor.defs#declaredAgePref'));
    $o = $old !== '' ? gsp_map($old) : null;
    foreach (gsp_items($o['preferences'][1] ?? '[]') ?? [] as $r) if (gsp_type($r) === 'app.bsky.actor.defs#personalDetailsPref') $new[] = $r;
    return '{"preferences":' . gsp_list($new) . '}';
}
/** Lesen: ohne personalDetailsPref, das Alter daraus errechnet. Kaputte Vorgaben bleiben, wie sie sind. */
function af_prefs_read(string $stored, bool $written): string {
    $top = gsp_map($stored);
    $items = isset($top['preferences']) ? gsp_items($top['preferences'][1]) : null;
    if (!$items) return $stored;
    $types = array_map(fn($r) => gsp_map($r) === null ? '' : gsp_type($r), $items);
    if (!in_array('app.bsky.actor.defs#personalDetailsPref', $types, true)) return $stored;
    $o = [];
    foreach ($items as $i => $r) if (!in_array($types[$i], ['app.bsky.actor.defs#personalDetailsPref', 'app.bsky.actor.defs#declaredAgePref'], true)) $o[] = $r;
    // „alter_kippt“: zwischen Lesen und Nachlesen wird neu gerechnet
    $o[] = '{"$type":"app.bsky.actor.defs#declaredAgePref","isOverAge13":true,"isOverAge16":true,"isOverAge18":' . (af_cfg('alter_kippt') && $written ? 'false' : 'true') . '}';
    return '{"preferences":' . gsp_list($o) . '}';
}
function af_who(): string { return (string)(af_cfg('who') ?? AF_DID); }

$GLOBALS['__net_resolve'] = fn(string $host) => ['93.184.216.34'];
$GLOBALS['__atp_dns'] = function (string $name) {
    return ['_atproto.' . AF_HANDLE => ['did=' . AF_DID], '_atproto.' . AF_HANDLE2 => ['did=' . AF_DID2]][$name] ?? [];
};
$GLOBALS['__net_http'] = function (string $method, string $url, string $ip, array $headers, string $body): array {
    $path = strtok($url, '?');
    $GLOBALS['FAKE_CALLS'][] = "$method $url";
    if (isset($GLOBALS['__af_any'])) ($GLOBALS['__af_any'])($url);
    if (strlen($url) > 2000) return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Adresse zu lang.'];   // wie netguard
    $over = af_cfg('http', []);
    if (isset($over[$path])) return $over[$path];
    foreach ([AF_DID => AF_HANDLE, AF_DID2 => AF_HANDLE2] as $did => $h)
        if ($url === ATP_PLC . '/' . $did) return af_json(['id' => $did, 'alsoKnownAs' => ['at://' . $h], 'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => af_cfg('pds', AF_PDS)]]]);
    if ($url === AF_PDS . '/.well-known/oauth-protected-resource') return af_json(['authorization_servers' => [AF_AS]]);
    if ($url === AF_AS . '/.well-known/oauth-authorization-server') return af_json(af_cfg('meta', []) + ['issuer' => AF_AS, 'authorization_endpoint' => AF_AS . '/authorize',
        'token_endpoint' => AF_AS . '/token', 'revocation_endpoint' => AF_AS . '/revoke', 'pushed_authorization_request_endpoint' => AF_AS . '/par', 'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'], 'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
        'token_endpoint_auth_signing_alg_values_supported' => ['ES256'], 'dpop_signing_alg_values_supported' => ['ES256'], 'scopes_supported' => ['atproto'],
        'authorization_response_iss_parameter_supported' => true, 'require_pushed_authorization_requests' => true, 'client_id_metadata_document_supported' => true]);
    if ($method === 'POST' && str_starts_with($url, AF_AS . '/')) {
        parse_str($body, $p);
        $proof = af_dpop($headers, 'POST', $url);
        if (!$proof) return af_json(['error' => 'invalid_dpop_proof'], 400);
        if (($proof['nonce'] ?? '') !== 'nonce-as') return af_json(['error' => 'use_dpop_nonce'], 400, ['dpop-nonce' => 'nonce-as']);
        if (!af_client_ok($p)) return af_json(['error' => 'invalid_client'], 401);
        $st = af_state();
        if ($url === AF_AS . '/par') {
            $asked = explode(' ', (string)($p['scope'] ?? ''));
            if (array_diff($asked, explode(' ', atpc_metadata()['scope'])) || (af_cfg('nofine') && str_contains($p['scope'], 'rpc?'))) return af_json(['error' => 'invalid_scope'], 400);
            $st['par'] = $p; af_state($st); return af_json(['request_uri' => 'urn:ietf:params:oauth:request_uri:beispiel', 'expires_in' => 60], 201); }
        if ($url === AF_AS . '/revoke') { $st['revoked'][] = $p['token'] ?? ''; af_state($st); return af_json([], (int)af_cfg('revoke_code', 200)); }
        $n = (int)($st['n'] ?? 0) + 1;
        if (($p['grant_type'] ?? '') === 'authorization_code') {
            $par = $st['par'] ?? [];
            if (($p['code'] ?? '') !== 'CODE-OK' || af_b64(hash('sha256', (string)($p['code_verifier'] ?? ''), true)) !== ($par['code_challenge'] ?? '-') || ($p['redirect_uri'] ?? '') !== ($par['redirect_uri'] ?? '-')) return af_json(['error' => 'invalid_grant'], 400);
        } elseif (($p['grant_type'] ?? '') === 'refresh_token') {
            $st['refreshes'] = (int)($st['refreshes'] ?? 0) + 1;
            if (($p['refresh_token'] ?? '') !== ($st['refresh'] ?? '-')) { $st['reuse'] = true; $st['refresh'] = '-'; af_state($st); return af_json(['error' => 'invalid_grant'], 400); }
            if (af_cfg('refresh_dead')) { af_state($st); return af_json(['error' => 'invalid_grant'], 400); }
            if (af_cfg('refresh_slow')) usleep(600000);
        } else return af_json(['error' => 'unsupported_grant_type'], 400);
        $st['n'] = $n; $st['access'] = 'GEHEIM-ZUGRIFF-' . $n; $st['refresh'] = 'GEHEIM-ERNEUERN-' . $n; af_state($st);
        return af_json(af_cfg('token', []) + ['access_token' => $st['access'], 'refresh_token' => $st['refresh'], 'token_type' => 'DPoP', 'scope' => $st['par']['scope'] ?? 'atproto', 'sub' => af_who(), 'expires_in' => (int)af_cfg('expires_in', 900)]);
    }
    // öffentlicher Abruf eines eigenen Datensatzes (ohne Token)
    if ($method === 'GET' && $path === AF_PDS . '/xrpc/com.atproto.repo.getRecord') {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        if ($q['collection'] === 'app.bsky.actor.profile') {
            if (af_cfg('record_code')) return af_json(['error' => 'InternalServerError'], (int)af_cfg('record_code'));
            $p = af_state()['profile'] ?? null;
            return $p ? ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => '{"uri":"at://' . $q['repo'] . '/app.bsky.actor.profile/self","cid":"' . $p['cid'] . '","value":' . $p['value'] . '}'] : af_json(['error' => 'RecordNotFound'], 400);
        }
        if (af_cfg('record_code')) return af_json(['error' => 'InternalServerError'], (int)af_cfg('record_code'));
        $k = $q['collection'] . '/' . $q['rkey'];
        $st = af_state();
        return isset($st['records'][$k]) ? af_json(['uri' => 'at://' . $q['repo'] . '/' . $k, 'cid' => $st['cids'][$k] ?? 'cid-' . $q['rkey'], 'value' => $st['records'][$k]]) : af_json(['error' => 'RecordNotFound'], 400);
    }
    if ($method === 'GET' && $path === AF_PDS . '/xrpc/com.atproto.repo.listRecords') {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        if (af_cfg('list_code')) return af_json(['error' => 'InternalServerError'], (int)af_cfg('list_code'));
        $all = [];
        foreach (af_state()['records'] ?? [] as $k => $v) if (str_starts_with($k, $q['collection'] . '/')) $all[substr($k, strlen($q['collection']) + 1)] = $v;
        krsort($all, SORT_STRING);
        if (($q['cursor'] ?? '') !== '') $all = array_filter($all, fn($k) => strcmp((string)$k, $q['cursor']) < 0, ARRAY_FILTER_USE_KEY);
        $page = array_slice($all, 0, (int)af_cfg('list_page', 100), true);
        $o = [];
        foreach ($page as $k => $v) $o[] = ['uri' => 'at://' . $q['repo'] . '/' . $q['collection'] . '/' . $k, 'cid' => 'cid-' . $k, 'value' => $v];
        return af_json(['records' => $o] + (count($all) > count($page) ? ['cursor' => (string)array_key_last($page)] : []));
    }
    if (str_starts_with($url, 'https://video.bsky.app/')) {
        require_once __DIR__ . '/atpc_daten.php';
        return af_video($method, $url, $headers, $body);
    }
    if (str_starts_with($url, 'https://karte.beispiel.de/')) {
        if (str_ends_with($path, '/bild.png')) return ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => (string)af_cfg_png()];
        return ['code' => 200, 'headers' => ['content-type' => 'text/html; charset=utf-8'], 'body' => '<html><head><title>egal</title><meta property="og:title" content="' . htmlspecialchars((string)(af_cfg('titel') ?? 'Fuchs & Freunde')) . '"><meta name="description" content="Eine Beschreibung"><meta property="og:image" content="/bild.png"></head></html>'];
    }
    if (str_starts_with($url, 'https://um.beispiel.de/')) return ['code' => 302, 'headers' => ['location' => 'http://127.0.0.1/intern'], 'body' => ''];
    if ($method === 'POST' && str_starts_with($path, AF_PDS . '/xrpc/')) {
        $nsid = substr($path, strlen(AF_PDS . '/xrpc/'));
        $proof = af_dpop($headers, 'POST', $path);
        $tok = substr(af_head($headers, 'Authorization'), 5);
        $st = af_state();
        if (!$proof || ($proof['ath'] ?? '') !== af_b64(hash('sha256', $tok, true))) return af_json(['error' => 'InvalidProof'], 401);
        if (($proof['nonce'] ?? '') !== 'nonce-rs') return af_json(['error' => 'use_dpop_nonce'], 401, ['dpop-nonce' => 'nonce-rs', 'www-authenticate' => 'DPoP error="use_dpop_nonce"']);
        if ($tok !== ($st['access'] ?? '-')) return af_json(['error' => 'invalid_token'], 401, ['www-authenticate' => 'DPoP error="invalid_token"']);
        if (af_cfg('rate')) return af_json(['error' => 'RateLimitExceeded'], 429, ['retry-after' => '90']);
        $GLOBALS['FAKE_LAST'] = $headers;
        if ($nsid === 'com.atproto.repo.uploadBlob') {
            $st['blobs'][] = base64_encode($body); af_state($st);
            return af_json(['blob' => ['$type' => 'blob', 'ref' => ['$link' => 'bafblob' . count($st['blobs'])], 'mimeType' => af_head($headers, 'Content-Type'), 'size' => strlen($body)]]);
        }
        $in = (array)json_decode($body, true);
        if ($nsid === 'app.bsky.actor.putPreferences') {   // Text unverändert merken – wie ein Server, der alles ersetzt
            if (af_cfg('put_fail')) return af_json(['error' => 'InternalServerError'], 500);
            // wie der echte PDS bei OAuth: Größengrenze, kein personalDetailsPref annehmen
            if (strlen($body) > 307200) return af_json(['error' => 'PayloadTooLargeError'], 413);
            if (str_contains($body, 'app.bsky.actor.defs#personalDetailsPref')) return af_json(['error' => 'InvalidRequest', 'message' => 'Do not have authorization to set preferences.'], 400);
            $st['puts'][] = $body;
            if (isset($GLOBALS['__af_put'])) $body = ($GLOBALS['__af_put'])($body);
            $st['prefs'] = af_prefs_store($body, (string)($st['prefs'] ?? '')); $st['geschrieben'] = 1; af_state($st);
            return af_cfg('put_lose') ? ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Zeitüberschreitung'] : af_json([]);
        }
        if ($nsid === 'com.atproto.repo.putRecord' && $in['collection'] !== 'app.bsky.actor.profile') {
            if (isset($GLOBALS['__af_record'])) { ($GLOBALS['__af_record'])(); $st = af_state(); }
            $k = $in['collection'] . '/' . $in['rkey'];
            $cur = isset($st['records'][$k]) ? ($st['cids'][$k] ?? 'cid-' . $in['rkey']) : null;
            if (($in['swapRecord'] ?? null) !== $cur) return af_json(['error' => 'InvalidSwap'], 400);
            $st['puts_rec'][] = $body;
            $st['records'][$k] = $in['record']; $st['cids'][$k] = 'cid-neu-' . count($st['puts_rec']); af_state($st);
            return af_json(['uri' => 'at://' . $in['repo'] . '/' . $k, 'cid' => $st['cids'][$k]]);
        }
        if ($nsid === 'com.atproto.repo.putRecord') {
            if (isset($GLOBALS['__af_record'])) { ($GLOBALS['__af_record'])(); $st = af_state(); }   // jemand anders ändert dazwischen
            if (($in['swapRecord'] ?? null) !== ($st['profile']['cid'] ?? null)) return af_json(['error' => 'InvalidSwap', 'message' => 'Record was at ' . ($st['profile']['cid'] ?? 'null')], 400);
            $raw = substr($body, strpos($body, '"record":') + 9, strrpos($body, ',"swapRecord":') - strpos($body, '"record":') - 9);
            $st['putraw'][] = $body;
            $st['profile'] = ['cid' => 'cid-profil-' . (count($st['putraw']) + 1), 'value' => $raw]; af_state($st);
            return af_json(['uri' => 'at://' . $in['repo'] . '/app.bsky.actor.profile/self', 'cid' => $st['profile']['cid']]);
        }
        if ($nsid === 'com.atproto.moderation.createReport') {
            if (af_cfg('report') === 'deny') return af_json(['error' => 'InvalidRequest'], 400);
            $st['reports'][] = [af_head($headers, 'atproto-proxy'), $in]; af_state($st);
            return af_cfg('report') === 'lose' ? ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Zeitüberschreitung'] : af_json(['id' => count($st['reports'])]);
        }
        if ($nsid === 'com.atproto.repo.createRecord' && isset($GLOBALS['__af_hook'])) { ($GLOBALS['__af_hook'])($in); $st = af_state(); }   // mitten im Senden: zweiter Klick, Absturz …
        $st['writes'][] = [$nsid, $in];
        if ($nsid === 'com.atproto.repo.applyWrites') {   // wie der echte Server: ganz oder gar nicht
            $st['applies'] = (int)($st['applies'] ?? 0) + 1;
            if ((int)af_cfg('apply_drop') === $st['applies']) { af_state($st); return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Zeitüberschreitung']; }
            if ((int)af_cfg('apply_deny') === $st['applies']) { af_state($st); return af_json(['error' => 'InvalidRequest'], 400); }
            foreach ($in['writes'] as $w) {
                $k = $w['collection'] . '/' . $w['rkey'];
                if (str_ends_with($w['$type'], '#create') === isset($st['records'][$k])) { af_state($st); return af_json(['error' => 'InvalidRequest'], 400); }
            }
            foreach ($in['writes'] as $w) {
                $k = $w['collection'] . '/' . $w['rkey'];
                if (str_ends_with($w['$type'], '#create')) $st['records'][$k] = $w['value']; else unset($st['records'][$k]);
            }
            af_state($st);
            return (int)af_cfg('apply_lose') === $st['applies'] ? ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Zeitüberschreitung'] : af_json(['results' => []]);
        }
        if ($nsid === 'app.bsky.graph.muteActorList') $st['mutedlists'][$in['list']] = 1;
        if ($nsid === 'app.bsky.graph.unmuteActorList') unset($st['mutedlists'][$in['list']]);
        if ($nsid === 'app.bsky.graph.muteActor') $st['muted'][$in['actor']] = 1;
        if ($nsid === 'app.bsky.graph.unmuteActor') unset($st['muted'][$in['actor']]);
        if ($nsid === 'app.bsky.notification.updateSeen') $st['seenAt'] = $in['seenAt'];
        if ($nsid === 'com.atproto.repo.createRecord') {
            $k = $in['collection'] . '/' . $in['rkey'];
            $st['creates'] = (int)($st['creates'] ?? 0) + 1;
            if ((int)af_cfg('deny_at') === $st['creates']) { af_state($st); return af_json(['error' => 'InvalidRequest'], 400); }
            if ((int)af_cfg('drop_at') === $st['creates']) { af_state($st); return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Zeitüberschreitung']; }
            if ((int)af_cfg('fail_at') === $st['creates']) { af_state($st); return af_json(['error' => 'InternalServerError'], 500); }
            if (isset($st['records'][$k])) { af_state($st); return af_json(['error' => 'InvalidSwap', 'message' => 'Record already exists'], 400); }
            $st['records'][$k] = $in['record']; af_state($st);
            if ((int)af_cfg('lose_at') === $st['creates']) return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Zeitüberschreitung'];
            return af_json(['uri' => 'at://' . $in['repo'] . '/' . $k, 'cid' => 'cid-' . $in['rkey']]);
        }
        if ($nsid === 'com.atproto.repo.deleteRecord') unset($st['records'][$in['collection'] . '/' . $in['rkey']]);
        af_state($st);
        return af_json([]);
    }
    if ($method === 'GET' && str_starts_with($path, AF_PDS . '/xrpc/')) {
        $nsid = substr($path, strlen(AF_PDS . '/xrpc/'));
        $proof = af_dpop($headers, 'GET', $path);
        $tok = substr(af_head($headers, 'Authorization'), 5);
        $st = af_state();
        if (!$proof || !str_starts_with(af_head($headers, 'Authorization'), 'DPoP ') || ($proof['ath'] ?? '') !== af_b64(hash('sha256', $tok, true))) return af_json(['error' => 'InvalidProof'], 401);
        if (($proof['nonce'] ?? '') !== 'nonce-rs') return af_json(['error' => 'use_dpop_nonce'], 401, ['dpop-nonce' => 'nonce-rs', 'www-authenticate' => 'DPoP error="use_dpop_nonce"']);
        if ($tok !== ($st['access'] ?? '-') || af_cfg('access_dead')) return af_json(['error' => 'invalid_token'], 401, ['www-authenticate' => 'DPoP error="invalid_token"']);
        if (af_cfg('rate')) return af_json(['error' => 'RateLimitExceeded'], 429, ['retry-after' => '90']);
        $GLOBALS['FAKE_LAST'] = $headers;
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        if ($nsid === 'com.atproto.server.getServiceAuth') { $st['service'][] = [$q['aud'], $q['lxm']]; af_state($st); return af_json(['token' => 'DIENST-' . count($st['service'])]); }
        if ($nsid === 'app.bsky.actor.getPreferences') {
            if (af_cfg('prefs_slow')) usleep(300000);
            if (($c = af_cfg('prefs_code')) !== null) return af_json(['error' => 'InternalServerError'], (int)$c);
            if (($b = af_cfg('prefs_body')) !== null) return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => $b];
            if (($b = $st['prefs'] ?? null) !== null) return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => af_prefs_read($b, !empty($st['geschrieben']))];
        }
        require_once __DIR__ . '/atpc_daten.php';
        $d = isset($GLOBALS['__af_data']) ? ($GLOBALS['__af_data'])($nsid, $q) : null;   // eigene Inhalte eines Tests gehen vor
        $d ??= af_data($nsid, $q, $url);
        return $d === null ? af_json(['error' => 'NotFound', 'message' => 'not found'], 400) : af_json($d);
    }
    return ['code' => 404, 'headers' => [], 'body' => ''];
};
