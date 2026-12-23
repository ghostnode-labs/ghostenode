<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Test-Hilfe (nur Tests): Test-Authenticator für Passkeys – von webauthn_test.php und kontoschutz_test.php benutzt.
// ---------------------------------------------------------------- Test-Authenticator (eigener Code, nur für Tests)
function cb_head(int $mt, int $n): string {
    if ($n < 24) return chr(($mt << 5) | $n);
    if ($n < 256) return chr(($mt << 5) | 24) . chr($n);
    if ($n < 65536) return chr(($mt << 5) | 25) . pack('n', $n);
    if ($n < 4294967296) return chr(($mt << 5) | 26) . pack('N', $n);
    return chr(($mt << 5) | 27) . pack('J', $n);
}
function cb($v): string {
    if ($v instanceof PkBytes) return cb_head(2, strlen($v->b)) . $v->b;
    if (is_int($v)) return $v >= 0 ? cb_head(0, $v) : cb_head(1, -1 - $v);
    if (is_string($v)) return cb_head(3, strlen($v)) . $v;
    if (is_bool($v)) return chr($v ? 0xf5 : 0xf4);
    if ($v === null) return chr(0xf6);
    if (is_array($v) && array_is_list($v) && !isset($v['__map'])) { $o = cb_head(4, count($v)); foreach ($v as $x) $o .= cb($x); return $o; }
    unset($v['__map']);
    $o = cb_head(5, count($v)); foreach ($v as $k => $x) $o .= cb($k) . cb($x); return $o;
}
function B(string $b): PkBytes { return new PkBytes($b); }

final class TestAuth {
    public int $alg; public string $credId; public int $counter = 0; public $priv; public string $edSk = ''; public array $cose;
    public function __construct(int $alg) {
        $this->alg = $alg; $this->credId = random_bytes(32);
        if ($alg === -7) {
            $this->priv = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
            $d = openssl_pkey_get_details($this->priv)['ec'];
            $this->cose = [1 => 2, 3 => -7, -1 => 1, -2 => B(str_pad($d['x'], 32, "\0", STR_PAD_LEFT)), -3 => B(str_pad($d['y'], 32, "\0", STR_PAD_LEFT))];
        } elseif ($alg === -257) {
            $this->priv = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            $d = openssl_pkey_get_details($this->priv)['rsa'];
            $this->cose = [1 => 3, 3 => -257, -1 => B($d['n']), -2 => B($d['e'])];
        } else {
            $kp = sodium_crypto_sign_keypair();
            $this->edSk = sodium_crypto_sign_secretkey($kp);
            $this->cose = [1 => 1, 3 => -8, -1 => 6, -2 => B(sodium_crypto_sign_publickey($kp))];
        }
    }
    public function sign(string $data): string {
        if ($this->alg === -8) return sodium_crypto_sign_detached($data, $this->edSk);
        openssl_sign($data, $sig, $this->priv, OPENSSL_ALGO_SHA256);
        return $sig;
    }
    public function authData(string $rpId, int $flags, bool $attested, ?int $count = null): string {
        $ad = hash('sha256', $rpId, true) . chr($flags) . pack('N', $count ?? $this->counter);
        if ($attested) $ad .= str_repeat("\x11", 16) . pack('n', strlen($this->credId)) . $this->credId . cb($this->cose + ['__map' => 1]);
        return $ad;
    }
}
function cdj(string $type, string $challenge, string $origin, array $extra = []): string {
    return json_encode(['type' => $type, 'challenge' => pk_b64u($challenge), 'origin' => $origin, 'crossOrigin' => false] + $extra, JSON_UNESCAPED_SLASHES);
}
/** Registrierungs-Antwort wie aus dem Browser */
function mkreg(TestAuth $a, string $rpId, string $challenge, string $origin, array $o = []): array {
    $flags = $o['flags'] ?? (PK_F_UP | PK_F_UV | PK_F_AT | (!empty($o['be']) ? PK_F_BE : 0));
    $ad = $a->authData($o['rpId'] ?? $rpId, $flags, true);
    $c = cdj($o['type'] ?? 'webauthn.create', $o['challenge'] ?? $challenge, $origin);
    $fmt = $o['fmt'] ?? 'none';
    $st = ['__map' => 1];
    if ($fmt === 'packed') $st = ['alg' => $a->alg, 'sig' => B($a->sign($ad . hash('sha256', $c, true)))];
    if ($fmt === 'packed-x5c' || $fmt === 'fido-u2f') {
        [$ck, $der] = test_cert();
        if ($fmt === 'packed-x5c') { $fmt = 'packed'; openssl_sign($ad . hash('sha256', $c, true), $sig, $ck, OPENSSL_ALGO_SHA256); $st = ['alg' => -7, 'sig' => B($sig), 'x5c' => [B($der)]]; }
        else {
            $pub = "\x04" . $a->cose[-2]->b . $a->cose[-3]->b;
            openssl_sign("\x00" . hash('sha256', $rpId, true) . hash('sha256', $c, true) . $a->credId . $pub, $sig, $ck, OPENSSL_ALGO_SHA256);
            $st = ['sig' => B($sig), 'x5c' => [B($der)]];
        }
    }
    if (isset($o['stmt'])) $st = $o['stmt'];
    $att = ['fmt' => $fmt, 'attStmt' => $st, 'authData' => B($ad)];
    return ['id' => pk_b64u($a->credId), 'clientDataJSON' => pk_b64u($c), 'attestationObject' => pk_b64u(cb($att)), 'transports' => $o['transports'] ?? ['usb']];
}
/** Anmelde-Antwort */
function mkget(TestAuth $a, string $rpId, string $challenge, string $origin, array $o = []): array {
    if (!isset($o['count'])) $a->counter++;
    $ad = $a->authData($o['rpId'] ?? $rpId, $o['flags'] ?? (PK_F_UP | PK_F_UV), false, $o['count'] ?? null);
    $c = cdj($o['type'] ?? 'webauthn.get', $o['challenge'] ?? $challenge, $o['origin'] ?? $origin);
    $sig = $a->sign($ad . hash('sha256', $c, true));
    if (!empty($o['badsig'])) $sig[10] = chr(ord($sig[10]) ^ 0xff);
    return ['id' => pk_b64u($o['credId'] ?? $a->credId), 'clientDataJSON' => pk_b64u($c), 'authenticatorData' => pk_b64u($ad), 'signature' => pk_b64u($sig), 'userHandle' => $o['uh'] ?? ''];
}
function test_cert(): array {
    static $c = null;
    if ($c) return $c;
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $csr = openssl_csr_new(['commonName' => 'Test Attestation'], $k, ['digest_alg' => 'sha256']);
    $x = openssl_csr_sign($csr, null, $k, 30, ['digest_alg' => 'sha256']);
    openssl_x509_export($x, $pem);
    return $c = [$k, base64_decode(preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem))];
}

