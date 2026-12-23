<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔑 Passkeys & Sicherheitsschlüssel („Stick“, z. B. YubiKey/FIDO2) über WebAuthn – eigene Server-Umsetzung ohne Bibliothek.
 *
 * Gelesene Spezifikationen (nur zur Orientierung, Code selbst geschrieben):
 *   W3C Web Authentication Level 2/3 – §5.8.1 Client Data, §6.1 Authenticator Data, §7.1 Registrierung, §7.2 Anmeldung,
 *     §8.2 „packed“, §8.6 „fido-u2f“, §8.7 „none“; RFC 8949 (CBOR), RFC 8152 / RFC 9053 (COSE-Schlüssel und -Algorithmen),
 *   RFC 8230 (RSA in COSE), RFC 8410 (Ed25519 als SubjectPublicKeyInfo), RFC 5480 (EC-Schlüssel als SubjectPublicKeyInfo).
 *
 * Ebenen:
 *   1. pk_*         reine Prüfungen (CBOR, authenticatorData, COSE → PEM, Signaturen, Registrierung/Anmeldung) – ohne Datenbank/Sitzung, testbar
 *   2. webauthn_*   Datenbank (Tabelle webauthn_credentials, Migration 5 in inc/core/site.php), Sitzung (Challenges), Abläufe für webauthn.php
 *
 * Grundsätze: Challenge = 32 Zufallsbytes, nur in der Sitzung, genau einmal benutzbar, 5 Minuten gültig. Herkunft (origin) muss die
 * eigene Seite sein (https, „localhost“ nur für Tests), rpId = eigener Host (oder per GN_WEBAUTHN_RP_ID / Einstellung „webauthn_rp_id“
 * die Hauptdomain, damit Subdomains mitgehen). Bescheinigungen (attestation) werden geprüft, aber keinem Hersteller-Zertifikat vertraut –
 * gespeichert wird nur die AAGUID. Zähler (signCount), der zurückspringt → Anmeldung abgelehnt, Schlüssel markiert, Sicherheitsprotokoll.
 */

const PK_CHALLENGE_TTL = 300;       // Sekunden
const PK_STEPUP_TTL = 120;          // so lange gilt eine frische Bestätigung mit Passkey (für Löschen, Server-Bereich …)
const PK_ALGS = [-8 => 'EdDSA', -7 => 'ES256', -257 => 'RS256'];
const PK_MAX_CRED_ID = 1023;        // WebAuthn: credentialId höchstens 1023 Bytes
const PK_MAX_PER_USER = 20;
const PK_CBOR_MAX_DEPTH = 8;
const PK_CBOR_MAX_ITEMS = 64;
const PK_CBOR_MAX_INPUT = 32768;
const PK_CDJ_MAX = 8192;
// Flags im authenticatorData (§6.1)
const PK_F_UP = 0x01, PK_F_UV = 0x04, PK_F_BE = 0x08, PK_F_BS = 0x10, PK_F_AT = 0x40, PK_F_ED = 0x80;

/** Fehler mit einer deutschen Meldung, die man so anzeigen kann */
class PkError extends RuntimeException {}

/** CBOR-Bytefolge (zur Unterscheidung von Text) */
final class PkBytes {
    public string $b;
    public function __construct(string $b) { $this->b = $b; }
}

// =====================================================================
// base64url
// =====================================================================
function pk_b64u(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }
/** streng: nur A–Z a–z 0–9 - _ (Padding „=“ am Ende erlaubt); null bei Fehler */
function pk_b64u_dec($s): ?string {
    if (!is_string($s) || strlen($s) > 65536 || !preg_match('/^[A-Za-z0-9_-]*={0,2}$/', $s)) return null;
    $s = rtrim($s, '=');
    if (strlen($s) % 4 === 1) return null;
    $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    return $r === false ? null : $r;
}

// =====================================================================
// CBOR (RFC 8949) – nur was WebAuthn braucht, streng: keine Tags, keine Fließkommazahlen, keine unbestimmten Längen,
// keine doppelten Schlüssel, Grenzen für Tiefe, Anzahl und Länge.
// =====================================================================
/** Ein Element ab $off lesen; $off zeigt danach hinter das Element */
function pk_cbor_item(string $d, int &$off, int $depth = 0) {
    if ($depth > PK_CBOR_MAX_DEPTH) throw new PkError('CBOR: zu tief verschachtelt.');
    $len = strlen($d);
    if ($off >= $len) throw new PkError('CBOR: Daten zu kurz.');
    $ib = ord($d[$off++]);
    $mt = $ib >> 5;
    $ai = $ib & 0x1f;
    if ($ai < 24) $val = $ai;
    elseif ($ai <= 27) {
        $n = 1 << ($ai - 24);   // 1, 2, 4, 8 Bytes
        if ($off + $n > $len) throw new PkError('CBOR: Daten zu kurz.');
        $raw = substr($d, $off, $n);
        $off += $n;
        if ($n === 8) {
            $p = unpack('Nhi/Nlo', $raw);
            if ($p['hi'] & 0x80000000) throw new PkError('CBOR: Zahl zu groß.');
            $val = ($p['hi'] << 32) | $p['lo'];
        } else $val = (int)hexdec(bin2hex($raw));
    } else throw new PkError('CBOR: unbestimmte Länge oder reservierter Wert.');
    switch ($mt) {
        case 0: return $val;
        case 1: return -1 - $val;
        case 2: case 3:
            if ($val > $len - $off) throw new PkError('CBOR: Länge größer als die Daten.');
            $s = substr($d, $off, $val);
            $off += $val;
            if ($mt === 2) return new PkBytes($s);
            if (!mb_check_encoding($s, 'UTF-8')) throw new PkError('CBOR: Text ist kein UTF-8.');
            return $s;
        case 4:
            if ($val > PK_CBOR_MAX_ITEMS || $val > $len - $off) throw new PkError('CBOR: zu viele Einträge.');
            $a = [];
            for ($i = 0; $i < $val; $i++) $a[] = pk_cbor_item($d, $off, $depth + 1);
            return $a;
        case 5:
            if ($val > PK_CBOR_MAX_ITEMS || $val * 2 > $len - $off) throw new PkError('CBOR: zu viele Einträge.');
            $m = [];
            for ($i = 0; $i < $val; $i++) {
                $k = pk_cbor_item($d, $off, $depth + 1);
                if (is_string($k)) { if (preg_match('/^-?\d+$/', $k)) throw new PkError('CBOR: mehrdeutiger Schlüssel.'); }
                elseif (!is_int($k)) throw new PkError('CBOR: Schlüssel muss Zahl oder Text sein.');
                if (array_key_exists($k, $m)) throw new PkError('CBOR: doppelter Schlüssel.');
                $m[$k] = pk_cbor_item($d, $off, $depth + 1);
            }
            return $m;
        case 6: throw new PkError('CBOR: Tags werden nicht unterstützt.');
        default:
            if ($ai === 20) return false;
            if ($ai === 21) return true;
            if ($ai === 22) return null;
            throw new PkError('CBOR: Wert wird nicht unterstützt.');
    }
}
/** Ganze Daten = genau ein Element */
function pk_cbor_decode(string $d) {
    if ($d === '' || strlen($d) > PK_CBOR_MAX_INPUT) throw new PkError('CBOR: leer oder zu groß.');
    $off = 0;
    $v = pk_cbor_item($d, $off);
    if ($off !== strlen($d)) throw new PkError('CBOR: überzählige Daten.');
    return $v;
}

// =====================================================================
// authenticatorData (§6.1)
// =====================================================================
function pk_parse_authdata(string $ad): array {
    $len = strlen($ad);
    if ($len < 37 || $len > PK_CBOR_MAX_INPUT) throw new PkError('authenticatorData hat eine ungültige Länge.');
    $flags = ord($ad[32]);
    $r = ['rpIdHash' => substr($ad, 0, 32), 'flags' => $flags, 'signCount' => unpack('N', substr($ad, 33, 4))[1],
          'up' => (bool)($flags & PK_F_UP), 'uv' => (bool)($flags & PK_F_UV), 'be' => (bool)($flags & PK_F_BE), 'bs' => (bool)($flags & PK_F_BS),
          'at' => (bool)($flags & PK_F_AT), 'ed' => (bool)($flags & PK_F_ED), 'aaguid' => null, 'credId' => null, 'cose' => null];
    if ($r['bs'] && !$r['be']) throw new PkError('authenticatorData: Sicherungs-Flags widersprechen sich.');
    $off = 37;
    if ($r['at']) {
        if ($len < $off + 18) throw new PkError('authenticatorData: Schlüsseldaten zu kurz.');
        $r['aaguid'] = substr($ad, $off, 16);
        $cl = unpack('n', substr($ad, $off + 16, 2))[1];
        $off += 18;
        if ($cl < 1 || $cl > PK_MAX_CRED_ID || $off + $cl > $len) throw new PkError('authenticatorData: Schlüssel-ID ungültig.');
        $r['credId'] = substr($ad, $off, $cl);
        $off += $cl;
        $cose = pk_cbor_item($ad, $off);
        if (!is_array($cose) || array_is_list($cose)) throw new PkError('authenticatorData: öffentlicher Schlüssel ungültig.');
        $r['cose'] = $cose;
    }
    if ($r['ed']) {
        $ext = pk_cbor_item($ad, $off);
        if (!is_array($ext) || ($ext !== [] && array_is_list($ext))) throw new PkError('authenticatorData: Erweiterungen ungültig.');
    }
    if ($off !== $len) throw new PkError('authenticatorData: überzählige Daten.');
    return $r;
}

// =====================================================================
// COSE-Schlüssel → PEM (SubjectPublicKeyInfo)
// =====================================================================
function pk_der_len(int $n): string {
    if ($n < 0x80) return chr($n);
    $b = ltrim(pack('N', $n), "\0");
    return chr(0x80 | strlen($b)) . $b;
}
function pk_der(int $tag, string $content): string { return chr($tag) . pk_der_len(strlen($content)) . $content; }
function pk_der_uint(string $bytes): string {
    $bytes = ltrim($bytes, "\0");
    if ($bytes === '') $bytes = "\0";
    if (ord($bytes[0]) & 0x80) $bytes = "\0" . $bytes;
    return pk_der(0x02, $bytes);
}
function pk_pem(string $der): string { return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n"; }
function pk_bytes($v, ?int $len = null): ?string {
    if (!$v instanceof PkBytes) return null;
    if ($len !== null && strlen($v->b) !== $len) return null;
    return $v->b;
}

/** → [alg, pem] für ES256 (P-256), EdDSA (Ed25519) oder RS256; sonst PkError */
function pk_cose_to_pem(array $k): array {
    $kty = $k[1] ?? null;
    $alg = $k[3] ?? null;
    if (!is_int($alg) || !isset(PK_ALGS[$alg])) throw new PkError('Dieser Schlüssel-Typ wird nicht unterstützt (nur ES256, EdDSA, RS256).');
    if ($alg === -7) {
        if ($kty !== 2 || ($k[-1] ?? null) !== 1) throw new PkError('ES256-Schlüssel ist kein P-256-Schlüssel.');
        $x = pk_bytes($k[-2] ?? null, 32);
        $y = pk_bytes($k[-3] ?? null, 32);
        if ($x === null || $y === null) throw new PkError('ES256-Schlüssel: Koordinaten fehlen.');
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
    } elseif ($alg === -8) {
        if ($kty !== 1 || ($k[-1] ?? null) !== 6) throw new PkError('EdDSA-Schlüssel ist kein Ed25519-Schlüssel.');
        $x = pk_bytes($k[-2] ?? null, 32);
        if ($x === null) throw new PkError('Ed25519-Schlüssel fehlt.');
        $der = hex2bin('302a300506032b6570032100') . $x;
    } else {
        if ($kty !== 3) throw new PkError('RS256-Schlüssel ist kein RSA-Schlüssel.');
        $n = pk_bytes($k[-1] ?? null);
        $e = pk_bytes($k[-2] ?? null);
        if ($n === null || $e === null) throw new PkError('RSA-Schlüssel unvollständig.');
        $nb = strlen(ltrim($n, "\0"));
        if ($nb < 256 || $nb > 512 || strlen(ltrim($e, "\0")) < 1 || strlen($e) > 8) throw new PkError('RSA-Schlüssel: Länge nicht erlaubt (2048–4096 Bit).');
        $alg_id = pk_der(0x30, hex2bin('06092a864886f70d010101') . "\x05\x00");
        $rsa = pk_der(0x30, pk_der_uint($n) . pk_der_uint($e));
        $der = pk_der(0x30, $alg_id . pk_der(0x03, "\0" . $rsa));
    }
    $pem = pk_pem($der);
    $key = @openssl_pkey_get_public($pem);
    while (openssl_error_string() !== false) { /* Fehlerpuffer leeren */ }
    if ($alg !== -8 && $key === false) throw new PkError('Öffentlicher Schlüssel ist ungültig.');
    return [$alg, $pem];
}

/** Rohen Ed25519-Schlüssel (32 Bytes) aus dem PEM holen */
function pk_ed25519_raw(string $pem): ?string {
    $der = base64_decode(preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem), true);
    if ($der === false || strlen($der) !== 44 || substr($der, 0, 12) !== hex2bin('302a300506032b6570032100')) return null;
    return substr($der, 12);
}

/** Signatur prüfen (Daten = authenticatorData ‖ SHA-256(clientDataJSON)) */
function pk_verify_sig(int $alg, string $pem, string $data, string $sig): bool {
    if ($sig === '' || strlen($sig) > 1024) return false;
    if ($alg === -8) {
        $pk = pk_ed25519_raw($pem);
        if ($pk === null || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) return false;
        try { return sodium_crypto_sign_verify_detached($sig, $data, $pk); } catch (Throwable $e) { return false; }
    }
    if ($alg !== -7 && $alg !== -257) return false;
    $key = @openssl_pkey_get_public($pem);
    if ($key === false) { while (openssl_error_string() !== false) {} return false; }
    $det = openssl_pkey_get_details($key);
    $want = $alg === -7 ? OPENSSL_KEYTYPE_EC : OPENSSL_KEYTYPE_RSA;
    if (!$det || $det['type'] !== $want) return false;
    if ($alg === -7 && (($det['ec']['curve_name'] ?? '') !== 'prime256v1')) return false;
    $ok = @openssl_verify($data, $sig, $key, OPENSSL_ALGO_SHA256);
    while (openssl_error_string() !== false) { /* leeren */ }
    return $ok === 1;
}

// =====================================================================
// clientDataJSON (§5.8.1) + Herkunft
// =====================================================================
/** Ist $origin für die Vertrauende Partei $rp erlaubt? $rp = ['id' => 'example.org', 'origins' => ['https://example.org', …]] */
function pk_origin_ok(string $origin, array $rp): bool {
    $p = parse_url($origin);
    if (!$p || empty($p['scheme']) || empty($p['host']) || isset($p['path']) || isset($p['query']) || isset($p['user'])) return false;
    $host = strtolower($p['host']);
    $id = strtolower((string)$rp['id']);
    $under = $host === $id || substr($host, -strlen('.' . $id)) === '.' . $id;
    $scheme_ok = $p['scheme'] === 'https' || ($p['scheme'] === 'http' && $host === 'localhost');
    if (!$under || !$scheme_ok) return false;
    $norm = $p['scheme'] . '://' . $host . (isset($p['port']) ? ':' . (int)$p['port'] : '');
    foreach ((array)($rp['origins'] ?? []) as $o) if (strtolower(rtrim((string)$o, '/')) === $norm) return true;
    return false;
}

/** clientDataJSON prüfen → [Rohdaten, Hash] */
function pk_client_data(string $cdj, string $type, string $challenge, array $rp): array {
    if ($cdj === '' || strlen($cdj) > PK_CDJ_MAX) throw new PkError('clientDataJSON fehlt oder ist zu groß.');
    $c = json_decode($cdj, true, 8);
    if (!is_array($c)) throw new PkError('clientDataJSON ist ungültig.');
    if (($c['type'] ?? null) !== $type) throw new PkError('Falscher Vorgang (type).');
    $got = pk_b64u_dec($c['challenge'] ?? null);
    if ($got === null || strlen($challenge) < 16 || !hash_equals($challenge, $got)) throw new PkError('Die Anfrage ist abgelaufen oder wurde schon benutzt – bitte noch einmal versuchen.');
    if (!is_string($c['origin'] ?? null) || !pk_origin_ok($c['origin'], $rp)) throw new PkError('Falsche Herkunft (origin) – nur über diese Webseite möglich.');
    if (($c['crossOrigin'] ?? false) === true) throw new PkError('Eingebettete Anmeldung (crossOrigin) ist nicht erlaubt.');
    return [$c, hash('sha256', $cdj, true)];
}

// =====================================================================
// Registrierung (§7.1)
// =====================================================================
/**
 * $resp = ['clientDataJSON' => b64u, 'attestationObject' => b64u, 'transports' => [...]]
 * → ['credId' (roh), 'alg', 'pem', 'signCount', 'aaguid' (hex), 'be', 'bs', 'uv', 'transports' (Liste), 'fmt', 'attType']
 */
function pk_register_verify(array $rp, string $challenge, array $resp, bool $requireUv = false): array {
    $cdj = pk_b64u_dec($resp['clientDataJSON'] ?? null);
    $ao = pk_b64u_dec($resp['attestationObject'] ?? null);
    if ($cdj === null || $ao === null) throw new PkError('Antwort des Schlüssels ist unvollständig.');
    [, $cdh] = pk_client_data($cdj, 'webauthn.create', $challenge, $rp);
    $att = pk_cbor_decode($ao);
    if (!is_array($att) || !is_string($att['fmt'] ?? null) || !($att['authData'] ?? null) instanceof PkBytes || !is_array($att['attStmt'] ?? null))
        throw new PkError('attestationObject ist ungültig.');
    if ($att['attStmt'] !== [] && array_is_list($att['attStmt'])) throw new PkError('attStmt ist ungültig.');
    $adRaw = $att['authData']->b;
    $ad = pk_parse_authdata($adRaw);
    if (!hash_equals(hash('sha256', (string)$rp['id'], true), $ad['rpIdHash'])) throw new PkError('Falsche Webseite (rpId).');
    if (!$ad['up']) throw new PkError('Der Schlüssel wurde nicht berührt (Anwesenheit fehlt).');
    if ($requireUv && !$ad['uv']) throw new PkError('Der Schlüssel hat dich nicht geprüft (PIN/Fingerabdruck fehlt).');
    if (!$ad['at'] || $ad['credId'] === null) throw new PkError('Der Schlüssel hat keine Schlüsseldaten geliefert.');
    [$alg, $pem] = pk_cose_to_pem($ad['cose']);
    $attType = pk_verify_attestation($att['fmt'], $att['attStmt'], $adRaw, $cdh, $ad, $alg, $pem);
    $tr = array_values(array_intersect(['usb', 'nfc', 'ble', 'internal', 'hybrid', 'smart-card'], is_array($resp['transports'] ?? null) ? $resp['transports'] : []));
    return ['credId' => $ad['credId'], 'alg' => $alg, 'pem' => $pem, 'signCount' => $ad['signCount'], 'aaguid' => bin2hex((string)$ad['aaguid']),
            'be' => $ad['be'], 'bs' => $ad['bs'], 'uv' => $ad['uv'], 'transports' => $tr, 'fmt' => $att['fmt'], 'attType' => $attType];
}

/** Bescheinigung prüfen (ohne Zertifikaten zu vertrauen) → 'none' | 'self' | 'basic' */
function pk_verify_attestation(string $fmt, array $st, string $adRaw, string $cdh, array $ad, int $alg, string $pem): string {
    if ($fmt === 'none') {
        if ($st !== []) throw new PkError('Bescheinigung „none“ darf keine Daten enthalten.');
        return 'none';
    }
    if ($fmt === 'packed') {
        $sig = pk_bytes($st['sig'] ?? null);
        $salg = $st['alg'] ?? null;
        if ($sig === null || !is_int($salg)) throw new PkError('Bescheinigung „packed“ ist unvollständig.');
        if (!isset($st['x5c'])) {   // Selbst-Bescheinigung: mit dem neuen Schlüssel selbst signiert
            if ($salg !== $alg) throw new PkError('Bescheinigung: Algorithmus passt nicht zum Schlüssel.');
            if (!pk_verify_sig($alg, $pem, $adRaw . $cdh, $sig)) throw new PkError('Bescheinigung: Signatur ungültig.');
            return 'self';
        }
        $cert = pk_x5c_first($st['x5c']);
        if (!in_array($salg, [-7, -257], true) || !pk_verify_sig($salg, $cert, $adRaw . $cdh, $sig)) throw new PkError('Bescheinigung: Signatur ungültig.');
        return 'basic';
    }
    if ($fmt === 'fido-u2f') {
        if ($alg !== -7) throw new PkError('U2F-Schlüssel muss ES256 sein.');
        $sig = pk_bytes($st['sig'] ?? null);
        if ($sig === null || !is_array($st['x5c'] ?? null) || count($st['x5c']) !== 1) throw new PkError('Bescheinigung „fido-u2f“ ist unvollständig.');
        $cert = pk_x5c_first($st['x5c']);
        $pub = "\x04" . $ad['cose'][-2]->b . $ad['cose'][-3]->b;
        $data = "\x00" . $ad['rpIdHash'] . $cdh . $ad['credId'] . $pub;
        if (!pk_verify_sig(-7, $cert, $data, $sig)) throw new PkError('Bescheinigung: Signatur ungültig.');
        return 'basic';
    }
    throw new PkError('Diese Art Bescheinigung („' . mb_substr($fmt, 0, 20) . '“) wird nicht unterstützt.');
}

/** Erstes Zertifikat aus x5c als PEM (nur um die Signatur zu prüfen – kein Vertrauen in die Kette) */
function pk_x5c_first($x5c): string {
    if (!is_array($x5c) || !$x5c || count($x5c) > 8 || !array_is_list($x5c)) throw new PkError('Bescheinigung: Zertifikat fehlt.');
    $der = pk_bytes($x5c[0]);
    if ($der === null || strlen($der) < 64 || strlen($der) > 8192) throw new PkError('Bescheinigung: Zertifikat ungültig.');
    $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    $k = @openssl_pkey_get_public($pem);
    if ($k === false) { while (openssl_error_string() !== false) {} throw new PkError('Bescheinigung: Zertifikat ungültig.'); }
    $det = openssl_pkey_get_details($k);
    return (string)($det['key'] ?? '');
}

// =====================================================================
// Anmeldung (§7.2)
// =====================================================================
/**
 * $resp = ['id' => b64u, 'clientDataJSON', 'authenticatorData', 'signature', 'userHandle' (b64u oder leer)]
 * $cred = ['cred_raw' (roh), 'alg', 'public_key' (PEM), 'sign_count']
 * → ['signCount', 'uv', 'be', 'bs', 'clone' (bool), 'userHandle' (roh oder '')]
 */
function pk_login_verify(array $rp, string $challenge, array $resp, array $cred, bool $requireUv = false): array {
    $id = pk_b64u_dec($resp['id'] ?? null);
    $cdj = pk_b64u_dec($resp['clientDataJSON'] ?? null);
    $adRaw = pk_b64u_dec($resp['authenticatorData'] ?? null);
    $sig = pk_b64u_dec($resp['signature'] ?? null);
    $uh = ($resp['userHandle'] ?? '') === '' || ($resp['userHandle'] ?? null) === null ? '' : pk_b64u_dec($resp['userHandle']);
    if ($id === null || $cdj === null || $adRaw === null || $sig === null || $uh === null) throw new PkError('Antwort des Schlüssels ist unvollständig.');
    if (!hash_equals((string)$cred['cred_raw'], $id)) throw new PkError('Dieser Schlüssel gehört nicht zu diesem Konto.');
    [, $cdh] = pk_client_data($cdj, 'webauthn.get', $challenge, $rp);
    $ad = pk_parse_authdata($adRaw);
    if (!hash_equals(hash('sha256', (string)$rp['id'], true), $ad['rpIdHash'])) throw new PkError('Falsche Webseite (rpId).');
    if (!$ad['up']) throw new PkError('Der Schlüssel wurde nicht berührt (Anwesenheit fehlt).');
    if ($requireUv && !$ad['uv']) throw new PkError('Dafür ist die Prüfung am Gerät Pflicht (PIN, Fingerabdruck oder Gesicht, z. B. Windows Hello).');
    if (!pk_verify_sig((int)$cred['alg'], (string)$cred['public_key'], $adRaw . $cdh, $sig)) throw new PkError('Die Signatur des Schlüssels stimmt nicht.');
    $old = (int)$cred['sign_count'];
    $new = (int)$ad['signCount'];
    $clone = ($old !== 0 || $new !== 0) && $new <= $old;
    return ['signCount' => $new, 'uv' => $ad['uv'], 'be' => $ad['be'], 'bs' => $ad['bs'], 'clone' => $clone, 'userHandle' => $uh];
}

// =====================================================================
// Ebene 2: Einstellungen, Sitzung, Datenbank
// =====================================================================

/** Zusätzlich erlaubte Zweit-Domain aus der Server-Einstellung (PHP-FPM-Umgebung GN_ALT_DOMAIN, gesetzt von „ghostnode zweitdomain“); sonst '' */
function webauthn_alt_domain(): string {
    $a = strtolower(trim((string)getenv('GN_ALT_DOMAIN')));
    return preg_match('/^(?=.{3,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $a) ? $a : '';
}

/** Host der Anfrage (ohne Port, klein) */
function webauthn_req_host(): string {
    $h = strtolower(preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    return preg_replace('/:\d+$/', '', $h);
}

/**
 * Vertrauende Partei: ['id' => rpId, 'name' => Seitenname, 'origins' => erlaubte Herkünfte]
 * rpId: GN_WEBAUTHN_RP_ID → Einstellung „webauthn_rp_id“ → Host von „site_url“ (ohne www.) → Host der Anfrage.
 * Kommt die Anfrage von der Zweit-Domain GN_ALT_DOMAIN (nur Server-Einstellung), ist sie selbst die rpId (Passkeys sind an die Domain gebunden).
 * Gilt nur, wenn die Anfrage von diesem Host oder einer Subdomain kommt – sonst der Host der Anfrage.
 * Herkünfte: die eigene Seite (https://Host[:Port] der Anfrage) + GN_WEBAUTHN_ORIGINS / „webauthn_origins“ (kommagetrennt).
 */
function webauthn_rp(): array {
    $req = webauthn_req_host();
    $cfg = strtolower(trim((string)(getenv('GN_WEBAUTHN_RP_ID') ?: setting('webauthn_rp_id', ''))));
    if ($cfg === '') $cfg = preg_replace('/^www\./', '', strtolower((string)parse_url((string)setting('site_url', ''), PHP_URL_HOST)));
    $under = fn(string $id) => $id !== '' && preg_match('/^[a-z0-9.\-]+$/', $id) && ($req === $id || substr($req, -strlen('.' . $id)) === '.' . $id);
    // Zweit-Domain (ghostnode zweitdomain): nur wenn der Server sie eingestellt hat (GN_ALT_DOMAIN) – nie aus dem Host-Kopf abgeleitet
    $alt = webauthn_alt_domain();
    if ($alt !== '' && $under($alt) && !$under((string)$cfg)) $cfg = $alt;   // die Hauptdomain (site_url/rpId) hat Vorrang
    if ($cfg !== '' && !$under((string)$cfg) && $req !== 'localhost' && $req !== '127.0.0.1')
        throw new PkError('Passkeys gehen nur über die eingestellte Adresse der Webseite (' . $cfg . ').');   // Lead-Review: kein Rückfall auf fremde Host-Header
    $id = $under((string)$cfg) ? (string)$cfg : $req;
    $hostport = strtolower(preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $origins = ['https://' . $hostport];
    if ($req === 'localhost') $origins[] = 'http://' . $hostport;   // nur für Tests am eigenen Rechner
    foreach (explode(',', (string)(getenv('GN_WEBAUTHN_ORIGINS') ?: setting('webauthn_origins', ''))) as $o) if (($o = trim($o)) !== '') $origins[] = $o;
    $name = trim((string)setting('site_title', '')) ?: 'GhostNode';
    return ['id' => $id, 'name' => mb_substr($name === 'Startseite' ? 'GhostNode' : $name, 0, 60), 'origins' => array_values(array_unique($origins))];
}

/** Undurchsichtige Benutzer-Kennung für den Schlüssel (keine Konto-ID im Klartext) */
function webauthn_user_handle(int $uid): string {
    require_once __DIR__ . '/crypto.php';
    return substr(hash_hmac('sha256', 'wa-user|' . $uid, crypto_key('webauthn'), true), 0, 32);
}

/** Neue Challenge (32 Zufallsbytes) für einen Zweck in der Sitzung – überschreibt eine offene */
function webauthn_challenge_new(string $purpose, array $extra = []): string {
    $c = random_bytes(32);
    $_SESSION['webauthn'][$purpose] = ['c' => pk_b64u($c), 't' => time()] + $extra;
    return $c;
}
/** Challenge holen und sofort verbrauchen (einmalig, 5 Minuten) – null, wenn keine/abgelaufen */
function webauthn_challenge_take(string $purpose): ?array {
    $s = $_SESSION['webauthn'][$purpose] ?? null;
    unset($_SESSION['webauthn'][$purpose]);
    if (!is_array($s) || time() - (int)($s['t'] ?? 0) > PK_CHALLENGE_TTL) return null;
    $s['raw'] = (string)pk_b64u_dec((string)$s['c']);
    return strlen($s['raw']) === 32 ? $s : null;
}

function webauthn_list(int $uid): array {
    try {
        $st = site_db()->prepare('SELECT * FROM webauthn_credentials WHERE user_id = ? ORDER BY id');
        $st->execute([$uid]);
        return $st->fetchAll();
    } catch (Throwable $e) { return []; }
}
function webauthn_count(int $uid): int {
    if ($uid <= 0) return 0;
    try {
        $st = site_db()->prepare('SELECT COUNT(*) FROM webauthn_credentials WHERE user_id = ?');
        $st->execute([$uid]);
        return (int)$st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}
/** IDs aller Konten mit mindestens einem Passkey (für Übersichten) */
function webauthn_user_ids(): array {
    try { return array_map('intval', site_db()->query('SELECT DISTINCT user_id FROM webauthn_credentials')->fetchAll(PDO::FETCH_COLUMN)); }
    catch (Throwable $e) { return []; }
}
function webauthn_find(string $raw): ?array {
    $st = site_db()->prepare('SELECT c.* FROM webauthn_credentials c JOIN users u ON u.id = c.user_id WHERE c.cred_hash = ?');
    $st->execute([hash('sha256', $raw)]);
    $r = $st->fetch();
    return $r ?: null;
}
/**
 * Klasse eines Schlüssels bei der Registrierung (Besitzerin 2026-11-30):
 *   BE=1 (synchronisierbar) oder nur internal/hybrid        → „passkey“
 *   BE=0 und nur usb/nfc/ble/smart-card (wandernder Stick)  → „key“ (Sicherheitsschlüssel)
 *   sonst (keine/gemischte Angaben)                         → „passkey“, als unklar markiert – darf nur zur strengeren Klasse „key“ korrigiert werden
 * → [Klasse, unklar]
 */
function webauthn_classify(bool $be, array $transports): array {
    if ($be) return ['passkey', 0];
    $plat = array_intersect($transports, ['internal', 'hybrid']);
    $roam = array_intersect($transports, ['usb', 'nfc', 'ble', 'smart-card']);
    if ($roam && !$plat) return ['key', 0];
    if ($plat && !$roam) return ['passkey', 0];
    return ['passkey', 1];
}
/** „passkey“ oder „key“ (gespeicherte Klasse) */
function webauthn_kind(array $row): string {
    if (in_array($row['cls'] ?? '', ['passkey', 'key'], true)) return $row['cls'];
    return webauthn_classify(!empty($row['backup_eligible']), array_filter(explode(',', (string)($row['transports'] ?? ''))))[0];
}
function webauthn_kind_label(array $row): string {
    return webauthn_kind($row) === 'passkey' ? (!empty($row['backup_eligible']) ? 'Passkey (synchronisiert)' : 'Passkey (auf dem Gerät)') : 'Sicherheitsschlüssel (Stick)';
}
/** Anzahl Schlüssel je Klasse: ['passkey' => n, 'key' => n] */
function webauthn_class_counts(int $uid): array {
    $c = ['passkey' => 0, 'key' => 0];
    foreach (webauthn_list($uid) as $r) $c[webauthn_kind($r)]++;
    return $c;
}
/** Unklare Klasse zur strengeren „key“ korrigieren (nur dann erlaubt) */
function webauthn_set_class(int $uid, int $id, string $cls): void {
    $row = webauthn_get($uid, $id);
    if (!$row) throw new InvalidArgumentException('Diesen Schlüssel gibt es nicht (mehr).');
    if ($cls !== 'key' || webauthn_kind($row) !== 'passkey' || empty($row['cls_amb'])) throw new InvalidArgumentException('Die Art lässt sich nur bei unklaren Schlüsseln und nur zu „Sicherheitsschlüssel“ ändern.');
    site_db()->prepare("UPDATE webauthn_credentials SET cls = 'key', cls_amb = 0 WHERE id = ? AND user_id = ?")->execute([$id, $uid]);
}

function webauthn_clean_name(string $name, string $fallback): string {
    $name = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $name));
    return mb_substr($name !== '' ? $name : $fallback, 0, 60);
}

// ---------- Zwei-Faktor-Regeln & Sicherheitsstufen ----------

/** Faktor-Arten: totp = Code aus der App, passkey = Passkey, key = Sicherheitsschlüssel (Stick) */
const SEC_FACTORS = ['totp' => 'Code (Authenticator-App)', 'passkey' => 'Passkey', 'key' => 'Sicherheitsschlüssel/YubiKey'];
/**
 * Sicherheitsstufen je Konto (users.sec_level, Besitzerin 2026-11-30): Kennung → [Name, Anzahl verschiedener Faktor-Arten nach dem Passwort, Abzeichen].
 * Welche Arten, wählt die Person bei der Anmeldung selbst (aus den eingerichteten). '' = Standard (wie bisher: ein Faktor, falls eingerichtet).
 */
const SEC_LEVELS = [
    ''    => ['Standard', 0, ''],
    '2fa' => ['2FA', 1, '2FA'],
    '3fa' => ['3FA', 2, '3FA'],
    '4fa' => ['4FA', 3, '4FA'],
];

/** Hat das Konto einen zweiten Faktor (TOTP oder mindestens einen Passkey/Stick)? */
function user_has_2fa(array $u): bool {
    if ((string)($u['totp_secret'] ?? '') !== '') return true;
    return isset($u['id']) && webauthn_count((int)$u['id']) > 0;
}
/** Ist Zwei-Faktor für dieses Konto Pflicht? (Administratoren, wenn die Richtlinie es verlangt) */
function user_2fa_required(array $u): bool {
    // 🔐 2FA-Hebel (inc/core/twofa.php): Rolle „login“ (ohne Eintrag: Systemrolle + Richtlinie) – ohne geladenen Hebel wie bisher
    if (function_exists('twofa_must_have')) return twofa_must_have($u);
    return !empty($u['role_is_system']) && password_policy()['admin_2fa'];
}
/** Eingerichtete Faktor-Arten: ['totp' => bool, 'passkey' => bool, 'key' => bool] */
function sec_available(array $u): array {
    $c = isset($u['id']) ? webauthn_class_counts((int)$u['id']) : ['passkey' => 0, 'key' => 0];
    return ['totp' => (string)($u['totp_secret'] ?? '') !== '', 'passkey' => $c['passkey'] > 0, 'key' => $c['key'] > 0];
}
function sec_level(array $u): string {
    $l = (string)($u['sec_level'] ?? '');
    return isset(SEC_LEVELS[$l]) ? $l : '';
}
/** Wie viele verschiedene Faktor-Arten die Anmeldung nach dem ersten Schritt (Passwort / Discord / Passkey ohne Passwort) braucht */
function sec_required(array $u): int {
    $l = sec_level($u);
    if ($l === '') return user_has_2fa($u) ? 1 : 0;
    return SEC_LEVELS[$l][1];
}
/** erledigte Faktor-Arten (ohne „password“ u. ä.) */
function sec_done_types(array $done): array { return array_values(array_unique(array_intersect($done, array_keys(SEC_FACTORS)))); }
/** Wie viele fehlen noch? Ein Wiederherstellungscode ersetzt höchstens EINEN fehlenden Faktor. */
function sec_missing(int $need, array $done, bool $recovery = false): int {
    return max(0, $need - count(sec_done_types($done)) - ($recovery ? 1 : 0));
}
function sec_satisfied(int $need, array $done, bool $recovery = false): bool { return sec_missing($need, $done, $recovery) === 0; }
/** Kurzzeichen fürs Abzeichen in der Benutzerliste ('' = keins) */
function sec_badge(array $u): string { return SEC_LEVELS[sec_level($u)][2]; }
/** Faktoren der aktuellen Sitzung erfüllen die Stufe des Kontos? (OIDC-Freigaben; ältere Sitzungen ohne Angabe nur bei „Standard“) */
function sec_session_ok(array $u): bool {
    if ((int)($_SESSION['auth']['uid'] ?? 0) !== (int)($u['id'] ?? -1)) return false;
    $f = $_SESSION['auth']['factors'] ?? null;
    if (!is_array($f)) return sec_level($u) === '';
    return sec_satisfied(sec_required($u), $f, !empty($_SESSION['auth']['rec']));
}

/** Darf ein Faktor entfernt werden? $what = 'totp', 'passkey' oder 'key' (bei Schlüsseln: Klasse über $credId). '' = ja, sonst deutscher Grund */
function webauthn_factor_remove_block(array $u, string $what, int $credId = 0): string {
    if ($what !== 'totp' && $credId && ($r = webauthn_get((int)$u['id'], $credId))) $what = webauthn_kind($r);
    $c = isset($u['id']) ? webauthn_class_counts((int)$u['id']) : ['passkey' => 0, 'key' => 0];
    $c['totp'] = (string)($u['totp_secret'] ?? '') !== '' ? 1 : 0;
    if (isset($c[$what])) $c[$what] = max(0, $c[$what] - 1);
    $types = count(array_filter($c));
    $l = sec_level($u);
    if ($l !== '' && $types < SEC_LEVELS[$l][1])
        return 'Deine Sicherheitsstufe „' . SEC_LEVELS[$l][0] . '“ braucht ' . SEC_LEVELS[$l][1] . ' verschiedene Faktor-Arten – senke erst die Stufe oder richte vorher eine andere Art ein.';
    if (user_2fa_required($u) && $types === 0)
        return 'Für Administratoren ist Zwei-Faktor Pflicht – das ist dein letzter zweiter Faktor. Richte erst einen anderen ein (Authenticator-App oder weiterer Passkey).';
    return '';
}

/**
 * Stufe ändern. $proof = frisch bestätigte Faktoren (z. B. ['password', 'totp', 'key']).
 * Die neue Stufe geht nur mit genug eingerichteten Arten; jede Änderung (höher wie niedriger) braucht Passwort + die Faktoren der
 * AKTUELLEN Stufe – ein Passwort allein senkt nie.
 */
function sec_set_level(array $u, string $level, array $proof): void {
    if (!isset(SEC_LEVELS[$level])) throw new InvalidArgumentException('Unbekannte Sicherheitsstufe.');
    $have = count(array_filter(sec_available($u)));
    if ($have < SEC_LEVELS[$level][1]) throw new InvalidArgumentException('Für „' . SEC_LEVELS[$level][0] . '“ brauchst du ' . SEC_LEVELS[$level][1] . ' verschiedene eingerichtete Faktor-Arten (Code, Passkey, Sicherheitsschlüssel) – eingerichtet: ' . $have . '.');
    $pwNeeded = (int)($u['pw_set'] ?? 1) !== 0 && (string)($u['password_hash'] ?? '') !== '';
    if ($pwNeeded && !in_array('password', $proof, true)) throw new InvalidArgumentException('Bitte mit deinem Passwort bestätigen.');
    $miss = sec_missing(sec_required($u), $proof);
    if ($miss > 0) throw new InvalidArgumentException('Zum Ändern der Stufe bitte erst die Faktoren der aktuellen Stufe bestätigen (noch ' . $miss . ' weitere' . ($miss === 1 ? 'r' : '') . ' Faktor' . ($miss === 1 ? '' : 'en') . ').');
    site_db()->prepare('UPDATE users SET sec_level = ? WHERE id = ?')->execute([$level, (int)$u['id']]);
}

// ---------- Speichern, Umbenennen, Löschen ----------

function webauthn_store(int $uid, array $reg, string $name): int {
    if (webauthn_count($uid) >= PK_MAX_PER_USER) throw new PkError('Höchstens ' . PK_MAX_PER_USER . ' Schlüssel je Konto.');
    if (webauthn_find($reg['credId'])) throw new PkError('Dieser Schlüssel ist schon eingetragen.');
    [$cls, $amb] = webauthn_classify((bool)$reg['be'], $reg['transports']);
    $name = webauthn_clean_name($name, $cls === 'passkey' ? 'Passkey' : 'Sicherheitsschlüssel');
    site_db()->prepare("INSERT INTO webauthn_credentials (user_id, cred_hash, cred_id, public_key, alg, sign_count, transports, aaguid, name, backup_eligible, backup_state, uv_init, cls, cls_amb, created, ripe_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
             ->execute([$uid, hash('sha256', $reg['credId']), pk_b64u($reg['credId']), $reg['pem'], $reg['alg'], $reg['signCount'], implode(',', $reg['transports']),
                        $reg['aaguid'], $name, $reg['be'] ? 1 : 0, $reg['bs'] ? 1 : 0, $reg['uv'] ? 1 : 0, $cls, $amb, date('Y-m-d H:i:s'), ks_now() + KS_RIPE]);   // erst nach 24 h als Bestätigung
    return (int)site_db()->lastInsertId();
}
function webauthn_rename(int $uid, int $id, string $name): bool {
    $st = site_db()->prepare('UPDATE webauthn_credentials SET name = ? WHERE id = ? AND user_id = ?');
    $st->execute([webauthn_clean_name($name, 'Schlüssel'), $id, $uid]);
    return $st->rowCount() > 0 || (bool)webauthn_get($uid, $id);
}
function webauthn_get(int $uid, int $id): ?array {
    $st = site_db()->prepare('SELECT * FROM webauthn_credentials WHERE id = ? AND user_id = ?');
    $st->execute([$id, $uid]);
    return $st->fetch() ?: null;
}
/** Löschen – prüft die Pflicht-Regel; wirft InvalidArgumentException mit deutschem Grund */
function webauthn_delete(array $u, int $id): array {
    $row = webauthn_get((int)$u['id'], $id);
    if (!$row) throw new InvalidArgumentException('Diesen Schlüssel gibt es nicht (mehr).');
    if ($b = webauthn_factor_remove_block($u, webauthn_kind($row), $id)) throw new InvalidArgumentException($b);
    site_db()->prepare('DELETE FROM webauthn_credentials WHERE id = ? AND user_id = ?')->execute([$id, (int)$u['id']]);
    require_once __DIR__ . '/security.php';
    recovery_prune((int)$u['id']);
    return $row;
}
function webauthn_delete_all(int $uid): int {
    try { $st = site_db()->prepare('DELETE FROM webauthn_credentials WHERE user_id = ?'); $st->execute([$uid]); $n = $st->rowCount(); require_once __DIR__ . '/security.php'; recovery_prune($uid); return $n; }
    catch (Throwable $e) { return 0; }
}

// ---------- erneute Bestätigung (Löschen, Hinzufügen, Server-Bereich) ----------

/** Frische Passkey-Bestätigung merken (je Klasse, PK_STEPUP_TTL) – mehrere Klassen nacheinander für 3FA/4FA */
function webauthn_proof_add(int $uid, string $cls, bool $ripe = true): void {
    $s = $_SESSION['pk_proof'] ?? null;
    if (!is_array($s) || (int)($s['uid'] ?? 0) !== $uid) $s = ['uid' => $uid, 'f' => []];
    $s['f'][$cls === 'key' ? 'key' : 'passkey'] = time() + PK_STEPUP_TTL;
    if ($ripe) $s['r'] = time() + PK_STEPUP_TTL;   // mindestens ein reifer Schlüssel bestätigt
    $_SESSION['pk_proof'] = $s;
}
/** gültige bestätigte Klassen (ohne zu verbrauchen) */
function webauthn_proof_classes(int $uid): array {
    $s = $_SESSION['pk_proof'] ?? null;
    if (!is_array($s) || $uid <= 0 || (int)($s['uid'] ?? 0) !== $uid) return [];
    return array_keys(array_filter((array)($s['f'] ?? []), fn($t) => (int)$t >= time()));
}
/** bestätigte Klassen holen und verbrauchen */
function webauthn_proof_take(int $uid): array {
    $c = webauthn_proof_classes($uid);
    unset($_SESSION['pk_proof']);
    return $c;
}
/** Frische Passkey-Bestätigung (irgendeine Klasse) verbrauchen – einmalig */
/** liegt eine gültige Bestätigung mit einem reifen Schlüssel vor? (ohne zu verbrauchen) */
function webauthn_proof_ripe(int $uid): bool {
    return webauthn_proof_classes($uid) !== [] && (int)($_SESSION['pk_proof']['r'] ?? 0) >= time();
}
function webauthn_stepup_take(int $uid, bool $mature = false): bool {
    $ripe = webauthn_proof_ripe($uid);
    return webauthn_proof_take($uid) !== [] && (!$mature || $ripe);
}

/**
 * Bestätigung für eine heikle Änderung am eigenen Konto: Passwort ODER 2FA-Code (TOTP) ODER frische Passkey-Bestätigung.
 * Konten ganz ohne Passwort und ohne zweiten Faktor (z. B. frisch über Discord) → die Sitzung reicht (wie beim ersten Passwort).
 */
function webauthn_reauth_ok(array $u, string $confirm, bool $passkey, bool $mature = false): bool {
    $full = user_load((int)$u['id']);
    if (!$full) return false;
    // $mature (andere Faktoren entfernen, Codes, E-Mail, Passwort, Trennen): neue Faktoren zählen erst nach der Reifezeit – außer es gibt keinen
    // anderen reifen Nachweis (Ersteinrichtung)
    $mature = $mature && ks_has_mature($full);
    $ripe = fn(string $col): bool => !$mature || ks_ripe($full[$col] ?? 0);
    // 🔐 Review 2026-12-13: 2FA-Hebel Stufe „passkey“ mit eingetragenem Passkey – nur eine frische Passkey-Bestätigung MIT Prüfung am Gerät
    // (uvstep) zählt. Sonst könnte, wer Passwort + Code hat, einen eigenen Passkey eintragen (webauthn.php?a=reg_options) und damit das
    // Passkey-Tor der Zentrale öffnen.
    if (function_exists('twofa_level') && twofa_level($full) === 'passkey' && webauthn_count((int)$full['id']) > 0)
        return $passkey && twofa_pk_fresh($full, PK_STEPUP_TTL) && webauthn_stepup_take((int)$full['id'], $mature);
    if ($passkey && webauthn_stepup_take((int)$full['id'], $mature)) return true;
    $confirm = (string)$confirm;
    // 🔐 Anmeldung ohne zweiten Faktor (Schalter der Besitzerin): am eigenen 2FA (Schlüssel hinzufügen/entfernen …) reicht das Passwort NICHT –
    // sonst könnte, wer nur das Passwort kennt, einen eigenen Passkey eintragen und damit den festen Boden öffnen. Nur Code oder Passkey.
    $pwOk = !function_exists('twofa_session_unproved') || !twofa_session_unproved($full);
    if ($pwOk && $ripe('pw_ripe') && $confirm !== '' && (string)$full['password_hash'] !== '' && (int)($full['pw_set'] ?? 1) !== 0 && password_verify($confirm, (string)$full['password_hash'])) return true;
    if (preg_match('/^\d{3}\s?\d{3}$/', trim($confirm)) && (string)$full['totp_secret'] !== '' && $ripe('totp_ripe') && totp_check_login($full, $confirm) === 'totp') return true;
    // Konto ohne Passwort und ohne zweiten Faktor (nur Discord/Telegram): nur mit frischer externer Anmeldung (höchstens 10 Minuten)
    if ((int)($full['pw_set'] ?? 1) === 0 && !user_has_2fa($full)) return twofa_external_fresh($full);
    return false;
}

// ---------- Abläufe (von webauthn.php aufgerufen) ----------

function webauthn_cred_desc(array $row): array {
    $tr = array_values(array_filter(explode(',', (string)$row['transports'])));
    return ['type' => 'public-key', 'id' => (string)$row['cred_id']] + ($tr ? ['transports' => $tr] : []);
}

/** Optionen für navigator.credentials.create() */
function webauthn_reg_options(array $u): array {
    if (webauthn_count((int)$u['id']) >= PK_MAX_PER_USER) throw new PkError('Höchstens ' . PK_MAX_PER_USER . ' Schlüssel je Konto.');
    $rp = webauthn_rp();
    $c = webauthn_challenge_new('reg', ['uid' => (int)$u['id'], 'rp' => $rp['id']]);
    return [
        'rp' => ['id' => $rp['id'], 'name' => $rp['name']],
        'user' => ['id' => pk_b64u(webauthn_user_handle((int)$u['id'])), 'name' => (string)$u['username'], 'displayName' => (string)(($u['display_name'] ?? '') !== '' ? $u['display_name'] : $u['username'])],
        'challenge' => pk_b64u($c),
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -8], ['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'timeout' => 180000,
        'attestation' => 'none',
        'authenticatorSelection' => ['residentKey' => 'preferred', 'requireResidentKey' => false, 'userVerification' => 'preferred'],
        'excludeCredentials' => array_map('webauthn_cred_desc', webauthn_list((int)$u['id'])),
        'extensions' => ['credProps' => true],
    ];
}

/** Registrierung abschließen → neue Zeile */
function webauthn_reg_finish(array $u, array $resp, string $name): array {
    $ch = webauthn_challenge_take('reg');
    if (!$ch || (int)($ch['uid'] ?? 0) !== (int)$u['id']) throw new PkError('Die Anfrage ist abgelaufen oder wurde schon benutzt – bitte noch einmal versuchen.');
    $rp = webauthn_rp();
    if ($rp['id'] !== ($ch['rp'] ?? '')) throw new PkError('Falsche Webseite (rpId).');
    try {
        $reg = pk_register_verify($rp, $ch['raw'], $resp);
        $id = webauthn_store((int)$u['id'], $reg, $name);
    } catch (PkError $e) {
        audit('Passkey hinzufügen fehlgeschlagen', $e->getMessage(), 'security', $u);
        throw $e;
    }
    $row = webauthn_get((int)$u['id'], $id);
    audit('Passkey hinzugefügt', $row['name'] . ' · ' . webauthn_kind_label($row) . ' · ' . PK_ALGS[$reg['alg']] . ($reg['aaguid'] !== str_repeat('0', 32) ? ' · AAGUID ' . $reg['aaguid'] : ''), 'security', $u);
    return $row;
}

/**
 * Optionen für navigator.credentials.get()
 * $mode: 'second' (zweiter Faktor nach dem Passwort, $uid nötig), 'passwordless' (ohne Benutzername, UV Pflicht), 'stepup' (angemeldet, $uid)
 */
function webauthn_login_options(string $mode, int $uid = 0, array $classes = [], int $hint = 0): array {
    $rp = webauthn_rp();
    $c = webauthn_challenge_new($mode, ['uid' => $uid, 'rp' => $rp['id'], 'hint' => $mode === 'passwordless' ? $hint : 0]);
    $o = ['challenge' => pk_b64u($c), 'rpId' => $rp['id'], 'timeout' => 180000];
    if ($mode === 'passwordless') {
        // ohne Benutzername: nur auffindbare Schlüssel (Passkeys, Sticks mit „resident key“); mit Benutzername ($hint): dessen Schlüssel –
        // so gehen auch Sticks ohne gespeicherten Schlüssel. Unbekannter Name → leere Liste (verrät nicht, ob es das Konto gibt).
        $list = $hint ? webauthn_list($hint) : [];
        if ($classes) $list = array_values(array_filter($list, fn($r) => in_array(webauthn_kind($r), $classes, true)));
        $o['userVerification'] = 'required';
        $o['allowCredentials'] = array_map('webauthn_cred_desc', $list);
    }
    else {
        $list = webauthn_list($uid);
        if ($classes) $list = array_values(array_filter($list, fn($r) => in_array(webauthn_kind($r), $classes, true)));
        if (!$list) throw new PkError($classes === ['key'] ? 'Für dieses Konto ist kein Sicherheitsschlüssel eingerichtet.' : 'Für dieses Konto ist kein passender Passkey eingerichtet.');
        // uvstep: 2FA-Hebel „passkey“ (PIN/Biometrie Pflicht); zweiter Schritt auf dieser Stufe bittet darum (dann gilt er auch für die Zentrale)
        $o['userVerification'] = $mode === 'uvstep' ? 'required'
            : ($mode === 'second' && function_exists('twofa_level') && ($lu = user_load($uid)) && twofa_level($lu) === 'passkey' ? 'preferred' : 'discouraged');
        $o['allowCredentials'] = array_map('webauthn_cred_desc', $list);
    }
    return $o;
}

/**
 * Anmeldung prüfen → [Benutzer (user_load), Zeile] oder PkError.
 * Zählt Fehlversuche (je IP + je Konto) und schreibt das Sicherheitsprotokoll. Startet KEINE Sitzung (macht der Aufrufer).
 */
function webauthn_login_finish(string $mode, array $resp, int $uid = 0): array {
    $fail = function (string $why, ?array $u = null) use ($mode) {
        auth_pk_fail();   // eigene Bremse – Passkey-Fehler zählen nicht in die Passwort-Sperre der IP
        if ($u && $mode === 'passwordless') auth_account_fail((string)$u['username'], $u);
        elseif ($u) auth_2fa_fail((int)$u['id']);   // zweite Stufe: eigener Zähler
        audit('Passkey-Anmeldung fehlgeschlagen', $why, 'security', $u ? ['id' => $u['id'], 'username' => $u['username']] : ['id' => null, 'username' => '']);
    };
    $ch = webauthn_challenge_take($mode);
    if (!$ch || (int)($ch['uid'] ?? 0) !== $uid) { $fail('Challenge fehlt/abgelaufen'); throw new PkError('Die Anfrage ist abgelaufen oder wurde schon benutzt – bitte noch einmal versuchen.'); }
    $rp = webauthn_rp();
    $raw = pk_b64u_dec($resp['id'] ?? null);
    $row = $raw !== null && $raw !== '' && strlen($raw) <= PK_MAX_CRED_ID ? webauthn_find($raw) : null;
    $u = $row ? user_load((int)$row['user_id']) : ($uid ? user_load($uid) : null);
    if (!$row) { $fail('Unbekannter Schlüssel', $u); throw new PkError('Dieser Schlüssel ist hier nicht eingetragen.'); }
    if ($uid && (int)$row['user_id'] !== $uid) { $fail('Schlüssel eines anderen Kontos', user_load($uid)); throw new PkError('Dieser Schlüssel gehört nicht zu diesem Konto.'); }
    if (!$u || !$u['active'] || user_expired($u)) { $fail('Konto gesperrt/abgelaufen', $u); throw new PkError('Dieses Konto ist gesperrt oder abgelaufen.'); }
    if ($rp['id'] !== ($ch['rp'] ?? '')) { $fail('Falsche rpId', $u); throw new PkError('Falsche Webseite (rpId).'); }
    try {
        $r = pk_login_verify($rp, $ch['raw'], $resp, ['cred_raw' => $raw] + $row, $mode === 'passwordless' || $mode === 'uvstep');   // UV-Flag Pflicht
        if ($mode === 'passwordless') {
            // auffindbarer Schlüssel: userHandle muss zum Konto passen; Stick ohne userHandle nur, wenn vorher genau dieses Konto genannt wurde
            if ((string)$r['userHandle'] !== '') { if (!hash_equals(webauthn_user_handle((int)$u['id']), (string)$r['userHandle'])) throw new PkError('Der Schlüssel meldet ein anderes Konto.'); }
            elseif ((int)($ch['hint'] ?? 0) !== (int)$u['id']) throw new PkError('Bitte zuerst deinen Benutzernamen eingeben und dann den Sicherheitsschlüssel benutzen.');
        }
    } catch (PkError $e) { $fail($e->getMessage(), $u); throw $e; }
    if ($r['clone']) {
        site_db()->prepare('UPDATE webauthn_credentials SET flagged = 1 WHERE id = ?')->execute([(int)$row['id']]);
        $fail('Zähler zurückgesprungen (' . (int)$row['sign_count'] . ' → ' . $r['signCount'] . ') – möglicher Klon: ' . $row['name'], $u);
        audit('Passkey: möglicher Klon erkannt', $row['name'] . ' · Zähler ' . (int)$row['sign_count'] . ' → ' . $r['signCount'] . ' – Anmeldung abgelehnt, Schlüssel markiert', 'security', $u);
        throw new PkError('Dieser Schlüssel hat einen auffälligen Zähler (möglicherweise kopiert) – Anmeldung abgelehnt. Bitte nutze einen anderen Faktor und prüfe den Schlüssel unter „Mein Konto“.');
    }
    site_db()->prepare('UPDATE webauthn_credentials SET sign_count = ?, last_used = ?, backup_state = ? WHERE id = ?')
             ->execute([$r['signCount'], date('Y-m-d H:i:s'), $r['bs'] ? 1 : 0, (int)$row['id']]);
    return [$u, webauthn_get((int)$u['id'], (int)$row['id']), $r];
}
