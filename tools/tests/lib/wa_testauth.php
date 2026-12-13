<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test-Authenticator für WebAuthn (eigener Code, nur für Tests): kleiner CBOR-Schreiber, Schlüsselpaar (ES256), Registrierungs- und
 * Anmelde-Antworten wie aus dem Browser. Gleiches Vorgehen wie in tools/tests/webauthn_test.php (dort eigene, vollständigere Fassung).
 */
function wat_cb_head(int $mt, int $n): string {
    if ($n < 24) return chr(($mt << 5) | $n);
    if ($n < 256) return chr(($mt << 5) | 24) . chr($n);
    if ($n < 65536) return chr(($mt << 5) | 25) . pack('n', $n);
    return chr(($mt << 5) | 26) . pack('N', $n);
}
function wat_cb($v): string {
    if ($v instanceof PkBytes) return wat_cb_head(2, strlen($v->b)) . $v->b;
    if (is_int($v)) return $v >= 0 ? wat_cb_head(0, $v) : wat_cb_head(1, -1 - $v);
    if (is_string($v)) return wat_cb_head(3, strlen($v)) . $v;
    unset($v['__map']);
    $o = wat_cb_head(5, count($v)); foreach ($v as $k => $x) $o .= wat_cb($k) . wat_cb($x); return $o;
}
final class WatAuth {
    public string $credId; public int $counter = 0; public $priv; public array $cose;
    public function __construct() {
        $this->credId = random_bytes(32);
        $this->priv = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $d = openssl_pkey_get_details($this->priv)['ec'];
        $this->cose = [1 => 2, 3 => -7, -1 => 1, -2 => new PkBytes(str_pad($d['x'], 32, "\0", STR_PAD_LEFT)), -3 => new PkBytes(str_pad($d['y'], 32, "\0", STR_PAD_LEFT))];
    }
    public function authData(string $rpId, int $flags, bool $attested): string {
        $ad = hash('sha256', $rpId, true) . chr($flags) . pack('N', $this->counter);
        if ($attested) $ad .= str_repeat("\x11", 16) . pack('n', strlen($this->credId)) . $this->credId . wat_cb($this->cose + ['__map' => 1]);
        return $ad;
    }
    private function cdj(string $type, string $ch, string $origin): string {
        return json_encode(['type' => $type, 'challenge' => pk_b64u($ch), 'origin' => $origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }
    /** Registrierung (fmt none, Prüfung am Gerät) */
    public function reg(string $rpId, string $ch, string $origin, array $transports = ['internal']): array {
        $ad = $this->authData($rpId, PK_F_UP | PK_F_UV | PK_F_AT, true);
        $att = ['fmt' => 'none', 'attStmt' => ['__map' => 1], 'authData' => new PkBytes($ad)];
        return ['id' => pk_b64u($this->credId), 'clientDataJSON' => pk_b64u($this->cdj('webauthn.create', $ch, $origin)), 'attestationObject' => pk_b64u(wat_cb($att)), 'transports' => $transports];
    }
    /** Anmeldung/Bestätigung; $uv = Prüfung am Gerät (PIN/Biometrie) gemeldet */
    public function get(string $rpId, string $ch, string $origin, bool $uv = true): array {
        $this->counter++;
        $ad = $this->authData($rpId, PK_F_UP | ($uv ? PK_F_UV : 0), false);
        $c = $this->cdj('webauthn.get', $ch, $origin);
        openssl_sign($ad . hash('sha256', $c, true), $sig, $this->priv, OPENSSL_ALGO_SHA256);
        return ['id' => pk_b64u($this->credId), 'clientDataJSON' => pk_b64u($c), 'authenticatorData' => pk_b64u($ad), 'signature' => pk_b64u($sig), 'userHandle' => ''];
    }
}
