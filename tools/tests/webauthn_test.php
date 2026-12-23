<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Passkeys & Sicherheitsschlüssel (inc/core/webauthn.php, webauthn.php, admin.php) und die Sicherheitsstufen 2FA/3FA/4FA.
 * Nur Mocks: Test-Authenticatoren werden hier mit openssl/sodium erzeugt (authenticatorData, clientDataJSON, CBOR-Attestation selbst gebaut
 * und signiert) – keine echten Konten, kein Netz außer einem kurz gestarteten eingebauten PHP-Server auf 127.0.0.1.
 *   php tools/tests/webauthn_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/webauthn_test.php     (Test-MySQL/MariaDB, $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnwa-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'ghostnode.test';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/oidc.php';
require $root . '/inc/admin/server_tab.php';
require_once __DIR__ . '/_csrf.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();   // CLI: Sitzung vor jeder Ausgabe

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n, $lastHttp; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) { $fails++; if (!empty($lastHttp)) echo "     (letzte HTTP-Antwort: " . $lastHttp . ")\n"; } }
function err(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
// Warnungen/Notices sind in diesem Test Fehler
$warns = [];
set_error_handler(function ($no, $str, $file, $line) use (&$warns) {
    if (!(error_reporting() & $no) || str_contains($str, 'headers have already been sent')) return true;   // mit @ unterdrückt bzw. nur CLI (Sitzungs-Cookie) – echte Anfragen prüft das Server-Protokoll
    $warns[] = "$str @ " . basename($file) . ":$line"; return true;
});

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

$RP = ['id' => 'ghostnode.test', 'name' => 'T', 'origins' => ['https://ghostnode.test']];
$O = 'https://ghostnode.test';

// ================================================================ 1. reine Prüfungen
t(webauthn_rp()['id'] === 'ghostnode.test' && webauthn_rp()['origins'] === ['https://ghostnode.test'], 'rpId/Herkunft aus dem Host der Anfrage');
$_SERVER['HTTP_HOST'] = 'app.ghostnode.test'; set_setting('webauthn_rp_id', 'ghostnode.test');
t(webauthn_rp()['id'] === 'ghostnode.test' && webauthn_rp()['origins'] === ['https://app.ghostnode.test'], 'rpId einstellbar (Hauptdomain für Subdomains), Herkunft bleibt die Subdomain');
$_SERVER['HTTP_HOST'] = 'other.example'; $refused = false; try { webauthn_rp(); } catch (PkError $e) { $refused = true; } t($refused, 'fremder Host-Header bei eingestellter rpId wird abgelehnt (kein Rückfall)');
// Zweit-Domain (ghostnode zweitdomain): nur aus der Server-Einstellung GN_ALT_DOMAIN, nie aus dem Host-Kopf
set_setting('webauthn_rp_id', 'ghostnode.test');
$_SERVER['HTTP_HOST'] = 'alt.example'; $refused = false; try { webauthn_rp(); } catch (PkError $e) { $refused = true; }
t($refused, 'Zweit-Domain ohne Server-Einstellung: Host-Kopf allein genügt nicht (abgelehnt)');
putenv('GN_ALT_DOMAIN=alt.example');
t(webauthn_alt_domain() === 'alt.example' && webauthn_rp()['id'] === 'alt.example' && webauthn_rp()['origins'] === ['https://alt.example'], 'Zweit-Domain aus GN_ALT_DOMAIN: rpId = Zweit-Domain, Herkunft = Anfrage-Host');
$_SERVER['HTTP_HOST'] = 'ghostnode.test'; t(webauthn_rp()['id'] === 'ghostnode.test', 'Hauptdomain bleibt unverändert, auch wenn GN_ALT_DOMAIN gesetzt ist');
$_SERVER['HTTP_HOST'] = 'evil.example'; $refused = false; try { webauthn_rp(); } catch (PkError $e) { $refused = true; } t($refused, 'fremder Host-Kopf wird auch mit GN_ALT_DOMAIN abgelehnt');
$_SERVER['HTTP_HOST'] = 'alt.example.evil.test'; $refused = false; try { webauthn_rp(); } catch (PkError $e) { $refused = true; } t($refused, 'Host mit der Zweit-Domain nur als Anfang (alt.example.evil.test) wird abgelehnt');
set_setting('webauthn_rp_id', 'app.ghostnode.test'); putenv('GN_ALT_DOMAIN=ghostnode.test'); $_SERVER['HTTP_HOST'] = 'app.ghostnode.test';
t(webauthn_rp()['id'] === 'app.ghostnode.test', 'Zweit-Domain als Elternteil der eingestellten rpId: die eingestellte Hauptdomain hat Vorrang');
set_setting('webauthn_rp_id', 'ghostnode.test'); $_SERVER['HTTP_HOST'] = 'evil.example';
putenv('GN_ALT_DOMAIN=alt.example/../x'); t(webauthn_alt_domain() === '', 'ungültiger Wert in GN_ALT_DOMAIN wird ignoriert');
putenv('GN_ALT_DOMAIN');
set_setting('webauthn_rp_id', ''); $_SERVER['HTTP_HOST'] = 'ghostnode.test';
t(pk_origin_ok('https://ghostnode.test', $RP) && !pk_origin_ok('http://ghostnode.test', $RP) && !pk_origin_ok('https://evil.test', $RP) && !pk_origin_ok('https://ghostnode.test.evil.test', $RP)
  && !pk_origin_ok('https://x.ghostnode.test', $RP) && !pk_origin_ok('https://ghostnode.test/pfad', $RP), 'Herkunft: nur https://eigene Seite (keine Fremd-/Unter-Domain ohne Freigabe, kein http, kein Pfad)');
t(pk_origin_ok('http://localhost:8080', ['id' => 'localhost', 'origins' => ['http://localhost:8080']]), 'localhost über http nur für Tests');

foreach ([-7 => 'ES256', -8 => 'EdDSA', -257 => 'RS256'] as $alg => $label) {
    $a = new TestAuth($alg); $ch = random_bytes(32);
    $reg = pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['fmt' => 'packed']));
    t($reg['alg'] === $alg && $reg['credId'] === $a->credId && $reg['attType'] === 'self' && str_contains($reg['pem'], 'BEGIN PUBLIC KEY'), "$label: Registrierung (packed, Selbst-Bescheinigung)");
    $ch2 = random_bytes(32);
    $r = pk_login_verify($RP, $ch2, mkget($a, 'ghostnode.test', $ch2, $O), ['cred_raw' => $a->credId, 'alg' => $reg['alg'], 'public_key' => $reg['pem'], 'sign_count' => 0], true);
    t($r['signCount'] === 1 && $r['uv'] && !$r['clone'], "$label: Anmeldung mit Signatur");
    t(err(fn() => pk_login_verify($RP, $ch2, mkget($a, 'ghostnode.test', $ch2, $O, ['badsig' => true]), ['cred_raw' => $a->credId, 'alg' => $reg['alg'], 'public_key' => $reg['pem'], 'sign_count' => 0]), '/Signatur/'), "$label: falsche Signatur abgelehnt");
}
$a = new TestAuth(-7); $ch = random_bytes(32);
t(pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O))['attType'] === 'none', 'Bescheinigung „none“');
t(pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['fmt' => 'fido-u2f']))['attType'] === 'basic', 'Bescheinigung „fido-u2f“ (Zertifikat nur zur Signaturprüfung, ohne Vertrauen)');
t(pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['fmt' => 'packed-x5c']))['attType'] === 'basic', 'Bescheinigung „packed“ mit x5c');
t(err(fn() => pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['fmt' => 'tpm'])), '/nicht unterstützt/'), 'unbekannte Bescheinigung (tpm) abgelehnt');
t(err(fn() => pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['stmt' => ['x' => 1]]))), '„none“ mit Daten abgelehnt');
t(err(fn() => pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['fmt' => 'packed', 'stmt' => ['alg' => -7, 'sig' => B(str_repeat('x', 70))]])), '/Signatur/'), 'packed mit falscher Signatur abgelehnt');
t(err(fn() => pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, 'https://evil.test')), '/Herkunft/'), 'Registrierung: falsche Herkunft');
t(err(fn() => pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['rpId' => 'evil.test'])), '/rpId/'), 'Registrierung: falsche rpId');
t(err(fn() => pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['challenge' => random_bytes(32)])), '/abgelaufen/'), 'Registrierung: fremde Challenge');
t(err(fn() => pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['type' => 'webauthn.get'])), '/type/'), 'Registrierung: falscher type');
t(err(fn() => pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['flags' => PK_F_AT])), '/berührt/'), 'Registrierung: ohne UP abgelehnt');
t(err(fn() => pk_register_verify($RP, $ch, mkreg($a, 'ghostnode.test', $ch, $O, ['flags' => PK_F_UP | PK_F_AT]), true), '/PIN/'), 'Registrierung: UV verlangt, aber nicht geliefert');
$cdjX = json_encode(['type' => 'webauthn.create', 'challenge' => pk_b64u($ch), 'origin' => $O, 'crossOrigin' => true]);
t(err(fn() => pk_client_data($cdjX, 'webauthn.create', $ch, $RP), '/crossOrigin/'), 'crossOrigin = true abgelehnt');
$cred = ['cred_raw' => $a->credId, 'alg' => -7, 'public_key' => pk_cose_to_pem($a->cose)[1], 'sign_count' => 5];
$ch = random_bytes(32);
t(pk_login_verify($RP, $ch, mkget($a, 'ghostnode.test', $ch, $O, ['count' => 3]), $cred)['clone'], 'Zähler zurückgesprungen → als möglicher Klon erkannt');
t(!pk_login_verify($RP, $ch, mkget($a, 'ghostnode.test', $ch, $O, ['count' => 0]), ['sign_count' => 0] + $cred)['clone'], 'Zähler 0 → 0 (synchronisierte Passkeys) ist in Ordnung');
t(err(fn() => pk_login_verify($RP, $ch, mkget($a, 'ghostnode.test', $ch, $O, ['flags' => PK_F_UP]), $cred, true), '/PIN|Fingerabdruck/'), 'ohne Passwort: UV fehlt → abgelehnt');
t(err(fn() => pk_login_verify($RP, $ch, mkget($a, 'ghostnode.test', $ch, $O, ['flags' => PK_F_UV]), $cred), '/berührt/'), 'Anmeldung ohne UP abgelehnt');
t(err(fn() => pk_login_verify($RP, $ch, mkget($a, 'ghostnode.test', $ch, $O, ['origin' => 'https://evil.test']), $cred), '/Herkunft/'), 'Anmeldung: falsche Herkunft');
t(err(fn() => pk_login_verify($RP, $ch, mkget($a, 'ghostnode.test', $ch, $O, ['rpId' => 'evil.test']), $cred), '/rpId/'), 'Anmeldung: falsche rpId');
t(err(fn() => pk_login_verify($RP, $ch, mkget($a, 'ghostnode.test', $ch, $O, ['credId' => random_bytes(16)]), $cred), '/gehört nicht/'), 'Anmeldung: andere Schlüssel-ID');

// CBOR: kaputte Daten werden sauber (ohne Warnungen) abgelehnt
$w0 = count($warns);
$good = cb(['fmt' => 'none', 'attStmt' => ['__map' => 1], 'authData' => B(str_repeat('a', 40))]);
$bad = [
    'abgeschnitten' => substr($good, 0, -5),
    'zu tief' => str_repeat("\x81", 40) . "\x01",
    'riesige Länge' => "\x5b\x7f\xff\xff\xff\xff\xff\xff\xff",
    'Länge > Daten' => "\x5a\x00\x10\x00\x00ab",
    'riesige Map' => "\xbb\x00\x00\x00\x00\x10\x00\x00\x00",
    'unbestimmte Länge' => "\x5f\x41a\xff",
    'Tag' => "\xc0\x61a",
    'Fließkomma' => "\xfb" . str_repeat("\0", 8),
    'doppelter Schlüssel' => "\xa2\x61a\x01\x61a\x02",
    'überzählige Daten' => $good . "\x00",
    'leer' => '',
    'Zahl > 2^63' => "\x1b\xff\xff\xff\xff\xff\xff\xff\xff",
    'kaputtes UTF-8' => "\x62\xff\xfe",
];
foreach ($bad as $k => $d) t(err(fn() => pk_cbor_decode($d)), 'CBOR abgelehnt: ' . $k);
$ad = (new TestAuth(-7))->authData('ghostnode.test', PK_F_UP | PK_F_AT, true);
t(err(fn() => pk_parse_authdata(substr($ad, 0, -3))) && err(fn() => pk_parse_authdata($ad . 'x')) && err(fn() => pk_parse_authdata(substr($ad, 0, 36))), 'authenticatorData: abgeschnitten/überzählig abgelehnt');
t(err(fn() => pk_parse_authdata(hash('sha256', 'x', true) . chr(PK_F_UP | PK_F_BS) . "\0\0\0\0")), 'authenticatorData: BS ohne BE abgelehnt');
t(err(fn() => pk_cose_to_pem([1 => 2, 3 => -7, -1 => 1, -2 => B(str_repeat("\x01", 32)), -3 => B(str_repeat("\x02", 32))])), 'ES256: Punkt nicht auf der Kurve abgelehnt');
t(err(fn() => pk_cose_to_pem([1 => 3, 3 => -257, -1 => B(str_repeat("\xff", 64)), -2 => B("\x01\x00\x01")]), '/2048/'), 'RS256: zu kurzer Schlüssel abgelehnt');
t(err(fn() => pk_cose_to_pem([1 => 2, 3 => -35]), '/nicht unterstützt/'), 'unbekannter Algorithmus (ES384) abgelehnt');
t(pk_b64u_dec('a+b') === null && pk_b64u_dec('abcde') === null && pk_b64u_dec(pk_b64u("\xfb\xff")) === "\xfb\xff", 'base64url streng');
t(count($warns) === $w0, 'keine PHP-Warnungen bei kaputten Daten' . ($warns ? ' (' . implode('; ', array_slice($warns, $w0, 3)) . ')' : ''));

// ================================================================ 2. Datenbank + Abläufe (Sitzung als Array)
t(in_array('webauthn_credentials', db_tables($db), true) && in_array('sec_level', db_columns($db, 'users'), true) && in_array('cls', db_columns($db, 'webauthn_credentials'), true), 'Migration 5: Tabelle webauthn_credentials + users.sec_level (' . $engine . ')');
$tag = bin2hex(random_bytes(3));
$roleU = (int)$db->query('SELECT id FROM roles WHERE is_system = 0 ORDER BY id LIMIT 1')->fetchColumn();
$mk = function (string $k, int $role = 0) use ($tag, $roleU) { return user_load(auth_create('wa' . $k . $tag, 'Test-Passwort-123!', $role ?: $roleU)); };
$ann = $mk('ann'); $bob = $mk('bob');
$regFor = function (array $u, TestAuth $a, array $o = []) use ($O) {
    $opt = webauthn_reg_options($u);
    $ch = pk_b64u_dec($opt['challenge']);
    return webauthn_reg_finish($u, mkreg($a, $opt['rp']['id'], $ch, $O, $o), $o['name'] ?? '');
};
$loginWith = function (string $mode, TestAuth $a, int $uid = 0, array $o = [], array $cls = []) use ($O) {
    $opt = webauthn_login_options($mode, $uid, $cls);
    $ch = pk_b64u_dec($opt['challenge']);
    return webauthn_login_finish($mode, mkget($a, $opt['rpId'], $ch, $O, $o), $uid);
};
$opt = webauthn_reg_options($ann);
t(strlen(pk_b64u_dec($opt['challenge'])) === 32 && $opt['rp']['id'] === 'ghostnode.test' && $opt['attestation'] === 'none' && $opt['user']['id'] === pk_b64u(webauthn_user_handle((int)$ann['id']))
  && $opt['user']['id'] !== pk_b64u((string)$ann['id']) && array_column($opt['pubKeyCredParams'], 'alg') === [-8, -7, -257], 'Optionen: 32-Byte-Challenge, rpId, attestation none, undurchsichtige user.id, ES256/EdDSA/RS256');
$A = [];
foreach ([-7 => 'es', -8 => 'ed', -257 => 'rs'] as $alg => $k) {
    $A[$k] = new TestAuth($alg);
    $row = $regFor($ann, $A[$k], ['name' => 'Stick ' . $k, 'transports' => ['usb']]);
    t($row && (int)$row['alg'] === $alg && $row['cls'] === 'key' && $row['name'] === 'Stick ' . $k, 'gespeichert: ' . $k . ' als Sicherheitsschlüssel (usb, BE=0)');
}
t(err(fn() => webauthn_reg_finish($ann, mkreg($A['es'], 'ghostnode.test', random_bytes(32), $O), 'x'), '/abgelaufen/'), 'Registrierung ohne offene Challenge abgelehnt');
$opt = webauthn_reg_options($ann); $ch = pk_b64u_dec($opt['challenge']);
t(err(fn() => webauthn_reg_finish($ann, mkreg($A['es'], 'ghostnode.test', $ch, $O), 'dup'), '/schon eingetragen/'), 'derselbe Schlüssel nicht doppelt');
t(count(array_column($opt['excludeCredentials'], 'id')) === 3, 'excludeCredentials listet vorhandene Schlüssel');
// Klassen
$P = new TestAuth(-7); $prow = $regFor($ann, $P, ['be' => true, 'transports' => ['internal', 'hybrid'], 'name' => 'Handy']);
t($prow['cls'] === 'passkey' && !(int)$prow['cls_amb'] && webauthn_kind_label($prow) === 'Passkey (synchronisiert)', 'BE=1 → Passkey (synchronisiert)');
$M = new TestAuth(-8); $mrow = $regFor($ann, $M, ['transports' => [], 'name' => 'Unklar']);
t($mrow['cls'] === 'passkey' && (int)$mrow['cls_amb'] === 1, 'ohne Angaben → Passkey, als unklar markiert');
t(webauthn_classify(false, ['internal'])[0] === 'passkey' && webauthn_classify(false, ['nfc', 'usb']) === ['key', 0] && webauthn_classify(false, ['usb', 'internal']) === ['passkey', 1], 'Klassen: Gerät/Handy = Passkey, Stick = Sicherheitsschlüssel, gemischt = unklar');
t(err(fn() => webauthn_set_class((int)$ann['id'], (int)$prow['id'], 'key')), 'eindeutiger Passkey lässt sich nicht umstufen');
webauthn_set_class((int)$ann['id'], (int)$mrow['id'], 'key');
t(webauthn_kind(webauthn_get((int)$ann['id'], (int)$mrow['id'])) === 'key' && err(fn() => webauthn_set_class((int)$ann['id'], (int)$mrow['id'], 'passkey')), 'unklar → nur zur strengeren Klasse (Sicherheitsschlüssel), nie zurück');

// zweiter Faktor + ohne Passwort
[$u1, $r1] = $loginWith('second', $A['ed'], (int)$ann['id']);
t((int)$u1['id'] === (int)$ann['id'] && (int)$r1['sign_count'] === 1 && $r1['last_used'] !== null, 'zweiter Faktor (EdDSA): Konto erkannt, Zähler + „zuletzt benutzt“ gespeichert');
[$u2] = $loginWith('passwordless', $A['rs'], 0, ['uh' => pk_b64u(webauthn_user_handle((int)$ann['id']))]);
t((int)$u2['id'] === (int)$ann['id'], 'ohne Passwort (RS256, UV=1, userHandle passt)');
t(err(fn() => $loginWith('passwordless', $A['es'], 0, ['flags' => PK_F_UP, 'uh' => pk_b64u(webauthn_user_handle((int)$ann['id']))]), '/PIN|Fingerabdruck/'), 'ohne Passwort ohne UV → abgelehnt (Rückfall auf Passwort)');
t(err(fn() => $loginWith('passwordless', $A['es'], 0, ['uh' => pk_b64u(webauthn_user_handle((int)$bob['id']))]), '/anderes Konto/'), 'ohne Passwort: userHandle eines anderen Kontos → abgelehnt');
$bobA = new TestAuth(-7); $regFor($bob, $bobA);
t(err(fn() => webauthn_login_options('second', (int)$ann['id']) && webauthn_login_finish('second', mkget($bobA, 'ghostnode.test', pk_b64u_dec($_SESSION['webauthn']['second']['c']), $O), (int)$ann['id']), '/gehört nicht/'), 'Schlüssel eines anderen Kontos als zweiter Faktor → abgelehnt');
// Wiederholung / Ablauf
$opt = webauthn_login_options('second', (int)$ann['id']); $ch = pk_b64u_dec($opt['challenge']);
$resp = mkget($A['es'], 'ghostnode.test', $ch, $O);
webauthn_login_finish('second', $resp, (int)$ann['id']);
t(err(fn() => webauthn_login_finish('second', $resp, (int)$ann['id']), '/abgelaufen|schon benutzt/'), 'dieselbe Antwort noch einmal (Replay) → abgelehnt');
$opt = webauthn_login_options('second', (int)$ann['id']); $ch = pk_b64u_dec($opt['challenge']);
$_SESSION['webauthn']['second']['t'] = time() - PK_CHALLENGE_TTL - 1;
t(err(fn() => webauthn_login_finish('second', mkget($A['es'], 'ghostnode.test', $ch, $O), (int)$ann['id']), '/abgelaufen/'), 'Challenge älter als 5 Minuten → abgelehnt');
// Klon
$cnt = (int)webauthn_find($A['es']->credId)['sign_count'];
t(err(fn() => $loginWith('second', $A['es'], (int)$ann['id'], ['count' => max(0, $cnt - 1)]), '/auffälligen Zähler/'), 'Zähler zurückgesprungen → Anmeldung abgelehnt');
t((int)webauthn_find($A['es']->credId)['flagged'] === 1 && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Passkey: möglicher Klon erkannt'")->fetchColumn() === 1, '… Schlüssel markiert + Sicherheitsprotokoll');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Passkey hinzugefügt' AND level = 'security'")->fetchColumn() >= 5
  && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Passkey-Anmeldung fehlgeschlagen' AND level = 'security'")->fetchColumn() >= 4, 'Protokoll: Hinzufügen + Fehlversuche auf Stufe „security“');
auth_clear_fails(); auth_account_clear((string)$ann['username']);

// 2FA-Regeln: Passkey zählt
$cat = $mk('cat');
t(!user_has_2fa($cat) && sec_required($cat) === 0, 'ohne Faktoren: kein zweiter Schritt');
$C = new TestAuth(-7); $regFor($cat, $C, ['be' => true, 'transports' => ['internal']]);
$cat = user_load((int)$cat['id']);
t(user_has_2fa($cat) && sec_required($cat) === 1 && auth_login((string)$cat['username'], 'Test-Passwort-123!', false) === '2fa', 'nur Passkey: zählt als 2FA, Passwort-Login verlangt den zweiten Schritt');
$app = ['req_perm' => 'panel.access'];
$catP = ['permissions' => ['panel.access']] + $cat;
set_setting('oidc_require_2fa', '1'); t(oidc_user_allowed($app, $catP) && !oidc_user_allowed($app, ['totp_secret' => '', 'id' => (int)$bob['id'] + 99999, 'permissions' => ['panel.access']]), 'oidc_user_allowed (mit 2FA-Pflicht): Passkey zählt als Zwei-Faktor'); set_setting('oidc_require_2fa', '0');
// Löschen: letzter Faktor bei Pflicht-2FA
$adm = $mk('adm', 1);
set_setting('pw_admin_2fa', '1');
$AD = new TestAuth(-7); $arow = $regFor($adm, $AD, ['transports' => ['usb']]);
$adm = user_load((int)$adm['id']);
t(err(fn() => webauthn_delete($adm, (int)$arow['id']), '/Pflicht/'), 'Admin (2FA Pflicht): letzten Faktor löschen blockiert');
$AD2 = new TestAuth(-8); $arow2 = $regFor($adm, $AD2, ['transports' => ['nfc']]);
t(!err(fn() => webauthn_delete(user_load((int)$adm['id']), (int)$arow['id'])) && webauthn_count((int)$adm['id']) === 1, '… mit einem weiteren Schlüssel geht es');
t(webauthn_factor_remove_block(user_load((int)$adm['id']), 'totp') === '' && webauthn_factor_remove_block(user_load((int)$adm['id']), 'key', (int)$arow2['id']) !== '', 'Regel auch für TOTP (Schlüssel bleibt) bzw. letzten Schlüssel');
set_setting('pw_admin_2fa', '0');
t(err(fn() => webauthn_delete(user_load((int)$cat['id']), (int)$arow2['id']), '/gibt es nicht/'), 'fremden Schlüssel löschen geht nicht');

// erneute Bestätigung
$_SESSION['pk_proof'] = null;
t(!webauthn_reauth_ok($cat, 'falsch', false) && webauthn_reauth_ok($cat, 'Test-Passwort-123!', false), 'Bestätigung: Passwort');
$loginWith('stepup', $C, (int)$cat['id']); webauthn_proof_add((int)$cat['id'], 'passkey');
t(webauthn_reauth_ok($cat, '', true) && !webauthn_reauth_ok($cat, '', true), 'Bestätigung: frischer Passkey (einmal verwendbar)');
webauthn_proof_add((int)$cat['id'], 'passkey'); $_SESSION['pk_proof']['f']['passkey'] = time() - 1;
t(!webauthn_reauth_ok($cat, '', true), 'Passkey-Bestätigung läuft nach 2 Minuten ab');

// ================================================================ 3. Sicherheitsstufen
$dan = $mk('dan');
$secret = totp_new_secret(); totp_enable((int)$dan['id'], $secret);
$code = function (array $u) use ($secret) { set_setting('totp_last_' . $u['id'], '0'); return totp_code($secret, intdiv(time(), 30)); };
$DP = new TestAuth(-7); $DK = new TestAuth(-8);
$dan = user_load((int)$dan['id']);
t(err(fn() => sec_set_level($dan, '3fa', ['password', 'totp']), '/2 verschiedene/'), '3FA nur mit mindestens zwei eingerichteten Arten');
$regFor($dan, $DP, ['be' => true, 'transports' => ['internal']]);
$dan = user_load((int)$dan['id']);
t(err(fn() => sec_set_level($dan, '4fa', ['password', 'totp']), '/3 verschiedene/'), '4FA nur mit allen drei Arten');
t(err(fn() => sec_set_level($dan, '2fa', ['password']), '/aktuellen Stufe/'), 'Stufe ändern mit Passwort allein → abgelehnt (Standard mit 2FA braucht einen Faktor)');
t(err(fn() => sec_set_level($dan, '2fa', ['totp']), '/Passwort/'), 'Stufe ändern ohne Passwort → abgelehnt');
sec_set_level($dan, '3fa', ['password', 'totp']); $dan = user_load((int)$dan['id']);
t(sec_level($dan) === '3fa' && sec_required($dan) === 2 && sec_badge($dan) === '3FA', 'Stufe 3FA gesetzt (Passwort + Code bestätigt)');
t(err(fn() => sec_set_level($dan, '2fa', ['password', 'totp']), '/aktuellen Stufe/'), 'Senken 3FA → 2FA nur mit Passwort + einem Faktor → abgelehnt');
t(err(fn() => sec_set_level($dan, '', ['password']), '/aktuellen Stufe/'), 'Senken auf Standard nur mit Passwort → abgelehnt');
$regFor($dan, $DK, ['transports' => ['usb']]); $dan = user_load((int)$dan['id']);
t(err(fn() => sec_set_level($dan, '4fa', ['password', 'passkey']), '/aktuellen Stufe/'), 'Erhöhen 3FA → 4FA braucht die zwei Faktoren der aktuellen Stufe');
sec_set_level($dan, '4fa', ['password', 'passkey', 'key']); $dan = user_load((int)$dan['id']);
t(sec_level($dan) === '4fa' && sec_required($dan) === 3, 'Stufe 4FA (Passwort + Passkey + Schlüssel bestätigt)');
t(webauthn_factor_remove_block($dan, 'totp') !== '' && webauthn_factor_remove_block($dan, 'key', (int)webauthn_find($DK->credId)['id']) !== '', '4FA: kein Faktor löschbar, solange die Stufe ihn braucht');
// Teil-Anmeldungen (auth_pending_* wie admin.php/webauthn.php)
$_SESSION['auth_pending'] = ['uid' => (int)$dan['id'], 'remember' => false, 't' => time(), 'tries' => 0, 'done' => ['password'], 'rec' => false];
[, $c1] = auth_pending_add('passkey'); [, $c2] = auth_pending_add('passkey');
t(!$c1 && !$c2, '4FA: Passwort + Passkey (auch doppelt) reicht nicht');
[, $c3] = auth_pending_add('totp');
t(!$c3, '4FA: Passwort + Passkey + Code reicht nicht');
[, $c4] = auth_pending_add('key');
t($c4, '4FA: alle drei → fertig');
$_SESSION['auth_pending'] = ['uid' => (int)$dan['id'], 'remember' => false, 't' => time(), 'tries' => 0, 'done' => ['password', 'passkey'], 'rec' => false];   // wie „ohne Passwort“
auth_pending_add('totp'); [, $c5] = auth_pending_add('recovery');
t($c5, '4FA: Wiederherstellungscode ersetzt EINEN fehlenden Faktor (Passkey ohne Passwort + Code + Code-Ersatz)');
$_SESSION['auth_pending'] = ['uid' => (int)$dan['id'], 'remember' => false, 't' => time(), 'tries' => 0, 'done' => ['password'], 'rec' => false];
[, $c6] = auth_pending_add('recovery'); [, $c7] = auth_pending_add('totp');
t(!$c6 && !$c7 && !sec_satisfied(3, ['password', 'totp'], true), '4FA: Code + Wiederherstellungscode = nur zwei → nicht fertig');
$_SESSION['auth_pending']['t'] = time() - 301;
t(auth_pending() === null && auth_pending_add('key')[0] === null, 'offene Anmeldung verfällt nach 5 Minuten');
// 3FA: zwei beliebige verschiedene Arten
sec_set_level($dan, '3fa', ['password', 'passkey', 'key', 'totp']); $dan = user_load((int)$dan['id']);
foreach ([['totp', 'key'], ['passkey', 'key'], ['totp', 'passkey']] as $pair) {
    $_SESSION['auth_pending'] = ['uid' => (int)$dan['id'], 'remember' => false, 't' => time(), 'tries' => 0, 'done' => ['password'], 'rec' => false];
    [, $x1] = auth_pending_add($pair[0]); [, $x2] = auth_pending_add($pair[1]);
    t(!$x1 && $x2, '3FA: ' . implode(' + ', $pair) . ' → erst mit beiden fertig');
}
// 2FA: jeder einzelne Faktor
sec_set_level($dan, '2fa', ['password', 'passkey', 'totp']); $dan = user_load((int)$dan['id']);
foreach (['totp', 'passkey', 'key'] as $f) { $_SESSION['auth_pending'] = ['uid' => (int)$dan['id'], 'remember' => false, 't' => time(), 'tries' => 0, 'done' => ['password'], 'rec' => false]; t(auth_pending_add($f)[1], '2FA: ' . $f . ' allein genügt'); }
// Sitzung + OIDC + Server-Bestätigung erzwingen die Stufe
sec_set_level($dan, '3fa', ['password', 'totp']); $dan = user_load((int)$dan['id']);
$_SESSION['auth'] = ['uid' => (int)$dan['id'], 'factors' => ['password', 'totp']];
t(!sec_session_ok($dan), 'OIDC: Sitzung mit nur einem Faktor erfüllt 3FA nicht');
$_SESSION['auth']['factors'] = ['password', 'totp', 'key'];
t(sec_session_ok($dan), 'OIDC: Sitzung mit zwei Faktoren erfüllt 3FA');
$_SESSION['auth'] = ['uid' => (int)$dan['id']];
t(!sec_session_ok($dan) && sec_session_ok(['id' => (int)$dan['id'], 'sec_level' => '']), 'alte Sitzung ohne Angabe: nur bei Stufe „Standard“');
// 🔐 2026-12-19 (Besitzerin): keine Server-Bestätigung mehr – sv_stepup fragt nichts ab, es zählt nur die 2FA-Anmeldung
$_SESSION['auth'] = ['uid' => (int)$dan['id'], 'factors' => ['password']];
t(err(fn() => sv_stepup($dan, 'Test-Passwort-123!', $code($dan), true), '/ohne zweiten Faktor/') && !sv_stepup_ok($dan), 'ohne 2FA-Anmeldung: auch Passwort + Code helfen nicht (keine erneute Abfrage mehr)');
$_SESSION['auth']['factors'] = ['password', 'totp', 'key'];
t(!err(fn() => sv_stepup($dan, '', '')) && sv_stepup_ok($dan), 'mit 2FA-Anmeldung: ohne jede Eingabe bestätigt');
auth_clear_fails(); auth_account_clear((string)$cat['username']);

// ================================================================ 4. HTTP (eingebauter Server, Host localhost)
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__news_mail"] = function ($to, $subj) { file_put_contents(' . var_export($tmp . '/mail.log', true) . ', $to . "\\n", FILE_APPEND); if (is_file(' . var_export($tmp . '/mail.die', true) . ')) exit; return true; };'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($u, 13))); $_SESSION["auth"]["factors"] = ["password"]; echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["webauthn.php", "admin.php", "backup.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$HO = 'http://localhost:' . $port;
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = true): array {
    global $port, $HO;
    // Explizite Testwerte (auch absichtlich falsche) dürfen keinen zweiten CSRF-Header erhalten.
    if ($csrf && !preg_grep('/^X-CSRF-Token:/i', $hdr)) $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init($HO . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1']]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $GLOBALS['lastHttp'] = $path . ' → ' . $code . ' ' . mb_substr(preg_replace('/\s+/', ' ', substr($r, $hs)), 0, 300);   // nur zur Fehlersuche bei FAIL
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$wa = function (string $a, array $body, string $jar, array $extra = []) use ($HO) {
    return req('/webauthn.php?a=' . $a, $jar, json_encode($body), array_merge(['Content-Type: application/json', 'Origin: ' . $HO], $extra));
};
try {
    $eve = $mk('eve');
    $jar = $tmp . '/jar_eve'; req('/__testlogin/' . $eve['id'], $jar);
    $r = $wa('reg_options', ['confirm' => 'falsch'], $jar);
    t($r['code'] === 403 && !isset($r['json']['options']), 'HTTP reg_options: falsches Passwort → 403');
    auth_clear_fails(); auth_account_clear((string)$eve['username']);
    $r = $wa('reg_options', ['confirm' => 'Test-Passwort-123!'], $jar, ['X-CSRF-Token: falsch']);
    t($r['code'] === 403, 'HTTP: falsches CSRF-Token → 403');
    $r = req('/webauthn.php?a=reg_options', $jar, json_encode(['confirm' => 'Test-Passwort-123!']), ['Content-Type: application/json', 'Origin: https://evil.test']);
    t($r['code'] === 403, 'HTTP: fremde Herkunft → 403');
    $r = $wa('reg_options', ['confirm' => 'Test-Passwort-123!'], $jar);
    t($r['code'] === 200 && ($r['json']['options']['rp']['id'] ?? '') === 'localhost', 'HTTP reg_options mit Passwort → Optionen (rpId localhost)');
    $E = new TestAuth(-7);
    $resp = mkreg($E, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO, ['transports' => ['usb']]);
    $r = $wa('reg_finish', ['credential' => $resp, 'name' => 'Mein Stick'], $jar);
    t($r['code'] === 200 && !empty($r['json']['ok']) && str_contains((string)$r['json']['msg'], 'Mein Stick'), 'HTTP reg_finish → gespeichert');
    $r = $wa('reg_finish', ['credential' => $resp, 'name' => 'nochmal'], $jar);
    t($r['code'] === 400, 'HTTP reg_finish: Antwort noch einmal → abgelehnt');
    $page = req('/admin.php?tab=account', $jar);
    t(str_contains($page['body'], 'id="passkeys"') && str_contains($page['body'], 'Mein Stick') && str_contains($page['body'], 'Sicherheitsschlüssel (Stick)') && str_contains($page['body'], 'id="seclevel"')
      && str_contains($page['body'], 'assets/js/webauthn.js'), 'Mein Konto: Liste mit Name + Art, Sicherheitsstufen, Skript eingebunden');
    // ohne Passwort anmelden (Gast)
    $g = $tmp . '/jar_g1'; @unlink($g);
    $r = $wa('login_options', ['mode' => 'passwordless'], $g);
    t($r['code'] === 200 && ($r['json']['options']['userVerification'] ?? '') === 'required' && $r['json']['options']['allowCredentials'] === [] && ($r['json']['csrf'] ?? '') !== '', 'HTTP login_options (ohne Passwort): UV Pflicht, keine Liste, CSRF-Token');
    $resp = mkget($E, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO, ['uh' => pk_b64u(webauthn_user_handle((int)$eve['id']))]);
    $r = $wa('login_finish', ['mode' => 'passwordless', 'credential' => $resp, 'next' => 'admin.php'], $g, ['X-CSRF-Token: ' . $r['json']['csrf']]);
    t($r['code'] === 200 && !empty($r['json']['ok']) && empty($r['json']['more']), 'HTTP ohne Passwort angemeldet');
    t(str_contains(req('/admin.php?tab=account', $g)['body'], 'id="passkeys"'), '… Sitzung gilt');
    t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Login' AND detail LIKE '%Passkey ohne Passwort%'")->fetchColumn() === 1, 'Protokoll: Login „Passkey ohne Passwort“');
    $g2 = $tmp . '/jar_g2'; @unlink($g2);
    $r = $wa('login_options', ['mode' => 'passwordless'], $g2);
    $resp = mkget($E, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO, ['flags' => PK_F_UP, 'uh' => pk_b64u(webauthn_user_handle((int)$eve['id']))]);
    $r = $wa('login_finish', ['mode' => 'passwordless', 'credential' => $resp], $g2, ['X-CSRF-Token: ' . $r['json']['csrf']]);
    t($r['code'] === 400 && empty($r['json']['ok']), 'HTTP ohne Passwort ohne UV → abgelehnt');
    // Sicherheitsschlüssel ohne gespeicherte Anmeldung (nicht auffindbar): erst Benutzername, dann allowCredentials, kein userHandle
    $g3 = $tmp . '/jar_g3'; @unlink($g3);
    $r = $wa('login_options', ['mode' => 'passwordless', 'cls' => 'key', 'username' => strtoupper((string)$eve['username'])], $g3);
    t($r['code'] === 200 && count($r['json']['options']['allowCredentials']) === 1 && $r['json']['options']['allowCredentials'][0]['id'] === pk_b64u($E->credId) && $r['json']['options']['userVerification'] === 'required', 'HTTP Stick ohne Passwort: mit Benutzername → allowCredentials des Kontos, UV Pflicht');
    $resp = mkget($E, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO);
    $r = $wa('login_finish', ['mode' => 'passwordless', 'credential' => $resp], $g3, ['X-CSRF-Token: ' . $r['json']['csrf']]);
    t($r['code'] === 200 && !empty($r['json']['ok']) && empty($r['json']['more']), 'HTTP Stick ohne Passwort (PIN = UV, ohne userHandle) → angemeldet (2FA vollständig)');
    $g4 = $tmp . '/jar_g4'; @unlink($g4);
    $r = $wa('login_options', ['mode' => 'passwordless'], $g4);
    $resp = mkget($E, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO);
    $r = $wa('login_finish', ['mode' => 'passwordless', 'credential' => $resp], $g4, ['X-CSRF-Token: ' . $r['json']['csrf']]);
    t($r['code'] === 400 && str_contains((string)$r['json']['error'], 'Benutzernamen'), 'HTTP: ohne userHandle und ohne vorher genannten Namen → abgelehnt');
    $r = $wa('login_options', ['mode' => 'passwordless', 'cls' => 'key', 'username' => 'gibtsnicht' . $tag], $g4);
    t($r['code'] === 200 && $r['json']['options']['allowCredentials'] === [], 'HTTP: unbekannter Benutzername → leere Liste (verrät nichts)');
    $g5 = $tmp . '/jar_g5'; @unlink($g5);
    $r = $wa('login_options', ['mode' => 'passwordless', 'cls' => 'key', 'username' => (string)$eve['username']], $g5);
    $resp = mkget($E, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO, ['flags' => PK_F_UP]);
    $r = $wa('login_finish', ['mode' => 'passwordless', 'credential' => $resp], $g5, ['X-CSRF-Token: ' . $r['json']['csrf']]);
    t($r['code'] === 400 && !str_contains(req('/admin.php?tab=account', $g5)['body'], 'id="passkeys"'), 'HTTP Stick ohne PIN (UV=0) → nie ohne Passwort');
    auth_clear_fails(); auth_account_clear((string)$eve['username']);
    $r = $wa('login_options', ['mode' => 'second'], $g2);
    t($r['code'] === 400 && !empty($r['json']['restart']), 'HTTP zweiter Faktor ohne offene Anmeldung → abgelehnt');
    auth_clear_fails(); auth_account_clear((string)$eve['username']);

    // 3FA über HTTP: Passwort → Passkey → Code (Stufe in der DB setzen wie oben geprüft)
    $fay = $mk('fay'); $fs = totp_new_secret(); totp_enable((int)$fay['id'], $fs);
    $F = new TestAuth(-8); $_SERVER['HTTP_HOST'] = 'localhost:' . $port;
    $o = webauthn_reg_options(user_load((int)$fay['id'])); webauthn_reg_finish(user_load((int)$fay['id']), mkreg($F, 'localhost', pk_b64u_dec($o['challenge']), $HO, ['be' => true, 'transports' => ['internal']]), 'Laptop');
    $_SERVER['HTTP_HOST'] = 'ghostnode.test';
    $db->prepare("UPDATE users SET sec_level = '3fa' WHERE id = ?")->execute([(int)$fay['id']]);
    $j = $tmp . '/jar_fay'; @unlink($j);
    $r = req('/admin.php', $j, ['username' => $fay['username'], 'password' => 'Test-Passwort-123!', 'login' => '1', 'next' => 'admin.php'], ['Origin: ' . $HO], false);
    t($r['code'] === 302, 'HTTP 3FA: Passwort → weiter zum nächsten Schritt');
    $p = req('/admin.php', $j);
    t(str_contains($p['body'], 'noch 2 von 2') && str_contains($p['body'], 'data-wa-login="second"') && str_contains($p['body'], 'name="code"'), 'Schritt-Seite: „noch 2 von 2“, Passkey-Knopf + Code-Feld');
    $r = $wa('login_options', ['mode' => 'second'], $j);
    $resp = mkget($F, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO);
    $r = $wa('login_finish', ['mode' => 'second', 'credential' => $resp], $j);
    t($r['code'] === 200 && !empty($r['json']['more']), 'HTTP 3FA: Passkey bestätigt → noch nicht angemeldet (more)');
    t(!str_contains(req('/admin.php?tab=account', $j)['body'], 'id="passkeys"'), '… nach zwei von drei Schritten nicht angemeldet');
    $r = $wa('login_options', ['mode' => 'second'], $j);
    t($r['code'] === 400, 'HTTP 3FA: Passkey ein zweites Mal zählt nicht (keine weitere Passkey-Art)');
    set_setting('totp_last_' . $fay['id'], '0');
    $r = req('/admin.php', $j, ['code' => totp_code($fs, intdiv(time(), 30)), 'totp_login' => '1', 'next' => 'admin.php'], ['Origin: ' . $HO]);
    t($r['code'] === 302 && str_contains(req('/admin.php?tab=account', $j)['body'], 'id="seclevel"'), 'HTTP 3FA: Code als zweiter Faktor → angemeldet');
    // Wiederherstellungscode ersetzt einen Faktor
    $plain = totp_enable((int)$fay['id'], $fs);
    $j2 = $tmp . '/jar_fay2'; @unlink($j2);
    req('/admin.php', $j2, ['username' => $fay['username'], 'password' => 'Test-Passwort-123!', 'login' => '1', 'next' => 'admin.php'], ['Origin: ' . $HO], false);
    $r = req('/admin.php', $j2, ['code' => $plain[0], 'totp_login' => '1', 'next' => 'admin.php'], ['Origin: ' . $HO]);
    t($r['code'] === 302 && !str_contains(req('/admin.php?tab=account', $j2)['body'], 'id="seclevel"'), 'HTTP 3FA: Wiederherstellungscode ersetzt einen Faktor – einer fehlt noch');
    $r = req('/admin.php', $j2, ['code' => $plain[1], 'totp_login' => '1', 'next' => 'admin.php'], ['Origin: ' . $HO]);
    t(str_contains($r['body'], 'nur ein Wiederherstellungscode'), 'HTTP: zweiter Wiederherstellungscode in derselben Anmeldung abgelehnt (Code bleibt gültig)');
    set_setting('totp_last_' . $fay['id'], '0');
    $r = req('/admin.php', $j2, ['code' => totp_code($fs, intdiv(time(), 30)), 'totp_login' => '1', 'next' => 'admin.php'], ['Origin: ' . $HO]);
    t(str_contains(req('/admin.php?tab=account', $j2)['body'], 'id="seclevel"') && count(json_decode(user_load((int)$fay['id'])['totp_recovery'], true)) === 7, 'HTTP: Wiederherstellungscode + Code → angemeldet (ein Code verbraucht, Stufe bleibt 3FA)');
    t(sec_level(user_load((int)$fay['id'])) === '3fa' && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Wiederherstellungscode benutzt' AND detail LIKE '%ersetzt%'")->fetchColumn() === 1, '… protokolliert, Stufe unverändert');
    // Senken über das Formular nur mit den Faktoren der aktuellen Stufe
    set_setting('totp_last_' . $fay['id'], '0');
    $r = req('/admin.php', $j2, ['tab' => 'account', 'action' => 'sec_level', 'level' => '', 'current' => 'Test-Passwort-123!', 'code' => totp_code($fs, intdiv(time(), 30))], ['Origin: ' . $HO]);
    t(str_contains((string)urldecode($r['head']), 'aktuellen Stufe') && sec_level(user_load((int)$fay['id'])) === '3fa', 'HTTP: 3FA → Standard mit Passwort + nur einem Faktor → abgelehnt');
    auth_clear_fails(); auth_account_clear((string)$fay['username']);
    // Passkey löschen mit Passwort
    $kid = (int)webauthn_find($E->credId)['id'];
    $r = req('/admin.php', $jar, ['tab' => 'account', 'action' => 'wa_delete', 'id' => $kid, 'confirm' => 'falsch'], ['Origin: ' . $HO]);
    t(webauthn_get((int)$eve['id'], $kid) !== null, 'HTTP: Löschen mit falschem Passwort → bleibt');
    auth_clear_fails(); auth_account_clear((string)$eve['username']);
    $r = req('/admin.php', $jar, ['tab' => 'account', 'action' => 'wa_delete', 'id' => $kid, 'confirm' => 'Test-Passwort-123!'], ['Origin: ' . $HO]);
    t(webauthn_get((int)$eve['id'], $kid) === null && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Passkey entfernt' AND level = 'security'")->fetchColumn() === 1, 'HTTP: Löschen mit Passwort → entfernt + protokolliert');
    // ================================================================ 5. Wiederherstellungscodes je Konto (auch nur mit Passkey)
    auth_clear_fails();
    $pwd = 'Test-Passwort-123!';
    $ivy = $mk('ivy'); $iid = (int)$ivy['id'];
    $db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['ivy@example.test', $iid]);
    $count = fn(string $action) => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE action = ' . $db->quote($action) . ' AND user_id = ' . $iid)->fetchColumn();
    $jI = $tmp . '/jar_ivy'; req('/__testlogin/' . $iid, $jI);
    $addKey = function (TestAuth $a, string $jar, array $confirm) use ($wa, $HO) {
        $r = $wa('reg_options', $confirm, $jar);
        return $wa('reg_finish', ['credential' => mkreg($a, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO, ['be' => true, 'transports' => ['internal']]), 'name' => 'Handy'], $jar);
    };
    t(recovery_left($iid) === 0, 'vor dem ersten Faktor: keine Codes');
    $I = new TestAuth(-7);
    $r = $addKey($I, $jI, ['confirm' => $pwd]);
    $codes = (array)($r['json']['codes'] ?? []);
    t(count($codes) === 8 && count(array_unique($codes)) === 8 && preg_match('/^[a-z2-9]{4}-[a-z2-9]{4}$/', $codes[0] ?? '') && recovery_left($iid) === 8, 'erster Passkey: 8 Codes einmalig in der Antwort');
    $stored = recovery_stored($iid);
    t(!str_contains($stored, str_replace('-', '', $codes[0])) && !str_contains($stored, $codes[0]) && str_contains($stored, hash('sha256', str_replace('-', '', $codes[0]))), 'gespeichert nur als Prüfsumme');
    $sess = $tmp . '/jar_ivy_s'; req('/__testlogin/' . $iid, $sess);
    // zweiter Passkey (mit Passwort bestätigt) → keine neuen Codes
    $I2 = new TestAuth(-8);
    $r = $addKey($I2, $jI, ['confirm' => $pwd]);
    t(!empty($r['json']['ok']) && !isset($r['json']['codes']) && recovery_stored($iid) === $stored, 'weiterer Passkey: keine neuen Codes, alte bleiben');

    $login = function (string $name, string $jar) use ($HO, $pwd) {
        @unlink($jar);
        return req('/admin.php', $jar, ['username' => $name, 'password' => $pwd, 'login' => '1', 'next' => 'admin.php'], ['Origin: ' . $HO], false);
    };
    $step = fn(string $jar, string $code) => req('/admin.php', $jar, ['code' => $code, 'totp_login' => '1', 'next' => 'admin.php'], ['Origin: ' . $HO]);
    $in = fn(string $jar) => str_contains(req('/admin.php?tab=account', $jar)['body'], 'id="passkeys"');

    // Code allein (ohne ersten Schritt) meldet nie an
    $j0 = $tmp . '/jar_iv0'; @unlink($j0);
    $r = req('/admin.php', $j0, ['username' => $ivy['username'], 'code' => $codes[7], 'totp_login' => '1'], ['Origin: ' . $HO], false);
    t(!$in($j0) && recovery_left($iid) === 8, 'Code ohne Passwort: keine Anmeldung, Code unverbraucht');
    $j1 = $tmp . '/jar_iv1';
    t($login((string)$ivy['username'], $j1)['code'] === 302, 'nur Passkey: Passwort → zweiter Schritt');
    $p = req('/admin.php', $j1)['body'];
    t(str_contains($p, 'name="code"') && str_contains($p, 'data-wa-login="second"') && str_contains($p, 'placeholder="abcd-efgh"') && str_contains($p, 'inputmode="text"'), 'zweiter Schritt: Passkey-Knopf und Feld für den Wiederherstellungscode');
    $r = $step($j1, '123456');
    t(str_contains($r['body'], 'Das ist kein gültiger Code.') && !str_contains($r['body'], 'schon bestätigt'), '6 Ziffern ohne App: ungültig');
    $r = $step($j1, 'aaaa-aaaa');
    t(str_contains($r['body'], 'Der Code stimmt nicht') && $count('2FA-Code falsch') === 1, 'falscher Code: abgelehnt und gezählt');
    $r = $step($j1, strtoupper($codes[0]));
    t($r['code'] === 302 && $in($j1) && recovery_left($iid) === 7, 'Passwort + Code → angemeldet, Code verbraucht (Groß/klein egal)');
    t($count('Wiederherstellungscode benutzt') === 1, 'Audit beim Einlösen');
    require_once $root . '/inc/modules/inbox.php';
    [$T, $C, $V] = inbox_store($iid);
    $st = $db->prepare("SELECT COUNT(*) FROM $T WHERE $C = ?"); $st->execute([$V]);
    $inboxN = (int)$st->fetchColumn(); $st->closeCursor();
    t($inboxN === 1 && str_contains((string)@file_get_contents($tmp . '/mail.log'), 'ivy@example.test'), 'Benachrichtigung: Postfach und E-Mail');
    $login((string)$ivy['username'], $j1);
    $r = $step($j1, $codes[0]);
    t(str_contains($r['body'], 'Der Code stimmt nicht') && !$in($j1) && recovery_left($iid) === 7, 'derselbe Code ein zweites Mal: abgelehnt');
    // Bremse: 5 Fehlversuche beenden die offene Anmeldung
    auth_clear_fails(); auth_account_clear((string)$ivy['username']);
    $login((string)$ivy['username'], $j1);
    $unbrake = fn() => $db->exec('DELETE FROM login_attempts');   // Test: alle Zähler leeren
    $unbrake();
    for ($i = 0; $i < 5; $i++) { $r = $step($j1, 'zzzz-zzz' . $i); auth_clear_fails(); }
    t($r['code'] === 302 && str_contains(urldecode($r['head']), 'Zu viele falsche Codes'), 'Bremse: nach 5 falschen Codes neu anmelden');
    $login((string)$ivy['username'], $j1);
    for ($i = 0; $i < AUTH_ACC_FREE; $i++) auth_account_fail((string)$ivy['username'], $ivy);
    t(auth_account_wait((string)$ivy['username']) > 0 && auth_2fa_wait($iid) === 0, 'Konto-Wartezeit der ersten Stufe (falsche Passwörter) liegt getrennt vom zweiten Schritt');
    $unbrake();

    // gleichzeitig: zwei offene Anmeldungen, derselbe Code
    $pa = $tmp . '/jar_pa'; $pb = $tmp . '/jar_pb';
    $login((string)$ivy['username'], $pa); $login((string)$ivy['username'], $pb);
    $mh = curl_multi_init(); $hs = [];
    foreach ([$pa, $pb] as $jar2) {
        $ch = curl_init($HO . '/admin.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true, CURLOPT_COOKIEFILE => $jar2, CURLOPT_COOKIEJAR => $jar2,
            CURLOPT_POSTFIELDS => http_build_query(['code' => $codes[1], 'totp_login' => '1', 'next' => 'admin.php']),
            CURLOPT_HTTPHEADER => array_merge(['Origin: ' . $HO], test_csrf_hdr($jar2)), CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1']]);
        curl_multi_add_handle($mh, $ch); $hs[] = $ch;
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.1); } while ($run);
    $codesHttp = array_map(fn($h) => (int)curl_getinfo($h, CURLINFO_HTTP_CODE), $hs);
    foreach ($hs as $h) { curl_multi_remove_handle($mh, $h); curl_close($h); }
    curl_multi_close($mh);
    sort($codesHttp);
    t($codesHttp === [200, 302] && recovery_left($iid) === 6, 'gleichzeitig über HTTP: derselbe Code meldet genau einmal an (' . implode('/', $codesHttp) . ')');
    // gleichzeitig: 10 Prozesse, derselbe bzw. verschiedene Codes
    $worker = $tmp . '/worker.php';
    file_put_contents($worker, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;'
        . ' require ' . var_export($root . '/inc/core/pages.php', true) . '; site_db(); while (microtime(true) < (float)$argv[1]) usleep(1000); echo recovery_redeem((int)$argv[2], $argv[3]) ? "1" : "0";');
    $race = function (array $list) use ($worker, $iid): string {
        $go = microtime(true) + 2.0; $ps = []; $out = '';
        foreach ($list as $c) { $pr = proc_open([PHP_BINARY, $worker, (string)$go, (string)$iid, $c], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp); $ps[] = [$pr, $pp]; }
        foreach ($ps as [$pr, $pp]) { $o = stream_get_contents($pp[1]); $e = stream_get_contents($pp[2]); proc_close($pr); $out .= $o === '1' || $o === '0' ? $o : 'x(' . trim($o . $e) . ')'; }
        return $out;
    };
    $res = $race(array_fill(0, 10, $codes[2]));
    t(substr_count($res, '1') === 1 && substr_count($res, '0') === 9 && recovery_left($iid) === 5, '10 Prozesse, ein Code: genau einmal (' . $res . ')');
    $res = $race(array_slice($codes, 3, 5));
    t($res === '11111' && recovery_left($iid) === 0, '5 Prozesse, 5 Codes: alle gelten, keiner geht verloren oder kommt zurück (' . $res . ')');

    // Mein Konto: Hinweis, Erstellen, Neu erzeugen, Warnung (Bestandskonto mit Passkey ohne Codes)
    $acct = fn() => req('/admin.php?tab=account', $sess)['body'];
    $db->prepare("UPDATE users SET totp_recovery = '[]' WHERE id = ?")->execute([$iid]);
    // Sitzung mit zweitem Faktor
    $jS = $tmp . '/jar_ivy_2fa'; $login((string)$ivy['username'], $jS);
    $r = $wa('login_options', ['mode' => 'second'], $jS);
    $wa('login_finish', ['mode' => 'second', 'credential' => mkget($I, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO)], $jS);
    $sess = $jS;
    $b = $acct();
    t(str_contains($b, 'id="notfallcodes"') && str_contains($b, 'Notfall-Codes erstellen') && str_contains($b, 'noch keine Notfall-Codes'), 'Bestandskonto mit Passkey ohne Codes: Hinweis und Knopf');
    $make = fn(string $pw) => req('/admin.php', $sess, ['tab' => 'account', 'action' => 'totp_recovery', 'current' => $pw, 'wa_ok' => ''], ['Origin: ' . $HO]);
    $r = $make('falsch');
    t(recovery_left($iid) === 0 && str_contains(urldecode($r['head']), 'ist falsch') && $count('Wiederherstellungscodes: Bestätigung falsch') === 1, 'Erstellen mit falschem Passwort: abgelehnt');
    auth_clear_fails(); auth_account_clear((string)$ivy['username']);
    $r = $make('');
    t(recovery_left($iid) === 0, 'Erstellen ohne Bestätigung: abgelehnt');
    auth_clear_fails(); auth_account_clear((string)$ivy['username']);
    $r = $make($pwd);
    t(str_contains($r['head'], 'totp=codes#notfallcodes') && recovery_left($iid) === 8, 'Erstellen mit Passwort: 8 Codes');
    $b = req('/admin.php?tab=account&totp=codes', $sess)['body'];
    preg_match_all('/<code>([a-z2-9]{4}-[a-z2-9]{4})<\/code>/', $b, $m);
    t(count($m[1]) === 8 && str_contains($b, 'download="ghostnode-wiederherstellungscodes.txt"') && str_contains($b, 'data-copy-text=') && str_contains($b, 'Ich habe die Codes gesichert'), 'einmalige Anzeige: kopieren, herunterladen, Häkchen');
    $old = $m[1];
    t(!str_contains(req('/admin.php?tab=account&totp=codes', $sess)['body'], $old[0]), '… danach nie wieder');
    $make($pwd);
    t(recovery_left($iid) === 8 && !recovery_redeem($iid, $old[0]) && recovery_left($iid) === 8, 'neu erzeugen macht alte ungültig');
    $db->prepare('UPDATE users SET totp_recovery = ? WHERE id = ?')->execute([json_encode(array_slice(recovery_list(recovery_stored($iid)), 0, 2)), $iid]);
    t(str_contains($acct(), 'Nur noch 2 von 8 Codes'), 'Warnung bei 2 oder weniger');

    // App dazu und wieder weg: Codes bleiben; letzter Faktor weg: Codes weg
    $keep = recovery_stored($iid);
    $sc = totp_new_secret();
    t(totp_enable($iid, $sc, true) === [] && recovery_stored($iid) === $keep, 'App zusätzlich einrichten: vorhandene Codes bleiben');
    totp_disable($iid);
    t(recovery_stored($iid) === $keep, 'App ausschalten, Passkey bleibt: Codes bleiben');
    foreach (webauthn_list($iid) as $k) webauthn_delete(user_load($iid), (int)$k['id']);
    t(recovery_left($iid) === 0, 'letzter Faktor entfernt: Codes gelöscht');
    totp_enable($iid, $sc); totp_disable($iid);
    t(recovery_left($iid) === 0, 'nur App, ausgeschaltet: Codes gelöscht (wie bisher)');
    totp_enable($iid, $sc);
    t(recovery_left($iid) === 8, 'App als erster Faktor: 8 Codes (wie bisher)');
    totp_disable($iid);
    // Konto ohne Passwort (Discord/Telegram): erster Schritt extern + Code, nie der Code allein
    $webI = new TestAuth(-7); $_SERVER['HTTP_HOST'] = 'localhost:' . $port;
    $o = webauthn_reg_options(user_load($iid)); webauthn_reg_finish(user_load($iid), mkreg($webI, 'localhost', pk_b64u_dec($o['challenge']), $HO), 'K');
    $_SERVER['HTTP_HOST'] = 'ghostnode.test';
    $ext = recovery_issue($iid);
    $db->prepare('UPDATE users SET pw_set = 0 WHERE id = ?')->execute([$iid]);
    $_SESSION['auth_pending'] = ['uid' => $iid, 'remember' => false, 't' => time(), 'tries' => 0, 'done' => ['discord'], 'rec' => false];
    t(totp_check_login(user_load($iid), $ext[0]) === 'recovery' && auth_pending_add('recovery')[1], 'ohne Passwort: externe Anmeldung + Code genügt (wie mit der App)');
    unset($_SESSION['auth_pending']);
    auth_clear_fails(); auth_account_clear((string)$ivy['username']);
    // ================================================================ 6. Härtung: zweite Stufe, Stufe „passkey“, Faktor-Schutz
    $unbrake();
    $key = function (array $u, string $name = 'K') use ($HO, $port): TestAuth {
        $a = new TestAuth(-7); $_SERVER['HTTP_HOST'] = 'localhost:' . $port;
        $o = webauthn_reg_options(user_load((int)$u['id'])); webauthn_reg_finish(user_load((int)$u['id']), mkreg($a, 'localhost', pk_b64u_dec($o['challenge']), $HO), $name);
        $_SERVER['HTTP_HOST'] = 'ghostnode.test';
        return $a;
    };
    $pkLogin = function (string $jar, TestAuth $a) use ($wa, $HO) {
        $r = $wa('login_options', ['mode' => 'second'], $jar);
        return $wa('login_finish', ['mode' => 'second', 'credential' => mkget($a, 'localhost', pk_b64u_dec($r['json']['options']['challenge'] ?? ''), $HO)], $jar);
    };
    $post = fn(string $jar, array $f) => req('/admin.php', $jar, ['tab' => 'account'] + $f, ['Origin: ' . $HO]);
    $loc = fn(array $r) => urldecode((string)$r['head']);

    // Zweiter-Faktor-Zähler: fremde Anmeldungen setzen ihn nicht zurück
    $jon = $mk('jon'); $jid = (int)$jon['id']; $JK = $key($jon); recovery_issue($jid);
    $other = $mk('kim');
    $jj = $tmp . '/jar_jon'; $jo2 = $tmp . '/jar_kim';
    $checked = fn() => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = '2FA-Code falsch' AND user_id = " . $jid)->fetchColumn();
    for ($i = 0; $i < 32; $i++) {
        if ($i % 4 === 0) { $login((string)$other['username'], $jo2); $login((string)$jon['username'], $jj); }   // anderes Konto leert den IP-Zähler der ersten Stufe
        $last = $step($jj, 'zzzz-zz' . str_pad((string)$i, 2, 'z', STR_PAD_LEFT));
    }
    $n32 = $checked();
    t($n32 >= AUTH_ACC_FREE && $n32 <= AUTH_ACC_FREE + 1, '32 falsche Codes mit fremden Anmeldungen dazwischen: nur ' . $n32 . ' geprüft, dann Wartezeit');
    t(auth_2fa_wait($jid) > 0 && auth_account_wait((string)$jon['username']) === 0, 'Wartezeit liegt im Zähler der zweiten Stufe, nicht in dem der ersten');
    $login((string)$other['username'], $jo2);
    $login((string)$jon['username'], $jj);
    $fresh = recovery_issue($jid);
    $r = $step($jj, $fresh[0]);
    t(str_contains($r['body'], 'Zu viele falsche Codes') && recovery_left($jid) === 8, 'während der Wartezeit wird auch ein richtiger Code nicht geprüft');
    $r = $pkLogin($jj, $JK);
    t(!empty($r['json']['ok']) && empty($r['json']['more']) && $in($jj), 'Passkey-Anmeldung bleibt während der Wartezeit möglich');
    t((int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE ip = 'f2u:" . $jid . "'")->fetchColumn() === 0
        && (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE ip LIKE 'f2i:%'")->fetchColumn() === 1, 'vollständige Anmeldung leert nur den Konto-Zähler');
    $unbrake();

    // Versand bricht ab: die Person ist trotzdem angemeldet
    $db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['jon@example.test', $jid]);
    $login((string)$jon['username'], $jj);
    file_put_contents($tmp . '/mail.die', '1');
    $r = $step($jj, $fresh[1]);
    unlink($tmp . '/mail.die');
    t($r['code'] === 302 && $in($jj) && str_contains((string)@file_get_contents($tmp . '/mail.log'), 'jon@example.test'), 'Abbruch beim Mailversand: Anmeldung steht');

    // Sitzung ohne zweiten Faktor (Konto MIT 2FA): weder Codes noch Faktoren noch Anmeldedaten
    $ju = $tmp . '/jar_unproved'; req('/__testlogin/' . $jid, $ju);
    $left = recovery_left($jid); $kid2 = (int)webauthn_find($JK->credId)['id'];
    foreach ([['action' => 'totp_recovery', 'current' => $pwd], ['action' => 'wa_delete', 'id' => $kid2, 'confirm' => $pwd], ['action' => 'totp_begin', 'confirm' => $pwd],
              ['action' => 'acc_email', 'email' => 'x@example.test', 'confirm' => $pwd], ['action' => 'sec_level', 'level' => '2fa', 'current' => $pwd]] as $f) {
        $r = $post($ju, $f);
        t(str_contains($loc($r), 'ohne zweiten Faktor'), 'ohne 2FA-Nachweis abgelehnt: ' . $f['action']);
    }
    $r = $wa('reg_options', ['confirm' => $pwd], $ju);
    t($r['code'] === 403 && recovery_left($jid) === $left && webauthn_count($jid) === 1, '… auch kein neuer Passkey');

    // Markierung „nicht gesichert“
    $acc = fn(string $jar) => req('/admin.php?tab=account', $jar)['body'];
    t(recovery_unsaved($jid) && str_contains($acc($jj), 'noch nicht als gesichert bestätigt'), 'Karte zeigt: noch nicht als gesichert bestätigt');
    $post($jj, ['action' => 'recovery_ack']);
    t(!str_contains($acc($jj), 'noch nicht als gesichert bestätigt'), '… nach der Bestätigung nicht mehr');

    // CSRF, no-store
    $r = req('/admin.php', $jj, ['tab' => 'account', 'action' => 'totp_recovery', 'current' => $pwd], ['Origin: ' . $HO], false);
    t($r['code'] === 403 && recovery_left($jid) === $left, 'ohne CSRF-Token: abgelehnt');
    $r = $post($jj, ['action' => 'totp_recovery', 'current' => $pwd]);
    $r = req('/admin.php?tab=account&totp=codes', $jj);
    t(str_contains($r['body'], 'id="recCodes"') && stripos($r['head'], 'no-store') !== false, 'Seite mit Codes: no-store');

    // App einrichten: nur mit frischer Bestätigung
    $r = $post($jj, ['action' => 'totp_begin']);
    t(str_contains($loc($r), 'ist falsch'), 'totp_begin ohne Bestätigung abgelehnt');
    $r = $post($jj, ['action' => 'totp_confirm', 'code' => '123456']);
    t(str_contains($loc($r), 'neu starten') && (string)user_load($jid)['totp_secret'] === '', 'totp_confirm ohne totp_begin abgelehnt');
    $unbrake();
    $r = $post($jj, ['action' => 'totp_begin', 'confirm' => $pwd]);
    t(str_contains($r['head'], 'totp=setup'), 'totp_begin mit Passwort');
    preg_match('/<code class="secret">([A-Z2-7 ]+)<\/code>/', req('/admin.php?tab=account&totp=setup', $jj)['body'], $ms);
    $sec6 = str_replace(' ', '', $ms[1] ?? '');
    $post($jj, ['action' => 'totp_confirm', 'code' => totp_code($sec6, intdiv(time(), 30))]);
    t((string)user_load($jid)['totp_secret'] !== '', '… totp_confirm danach');
    // App ausschalten: Code genügt, falsche Eingaben werden gebremst
    $r = $post($jj, ['action' => 'totp_disable', 'current' => 'falsch']);
    t(str_contains($loc($r), 'ist falsch') && (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE ip LIKE 'u:%'")->fetchColumn() === 1, 'totp_disable: Fehlversuch zählt');
    $r = $post($jj, ['action' => 'account_save', 'display_name' => 'J', 'password' => 'Neues-Passwort-987!', 'password2' => 'Neues-Passwort-987!', 'current' => 'falsch']);
    t(str_contains($loc($r), 'aktuelle Passwort ist falsch') && (int)$db->query("SELECT count FROM login_attempts WHERE ip LIKE 'u:%'")->fetchColumn() === 2, 'Passwort ändern: Fehlversuch zählt');
    for ($i = 0; $i < AUTH_ACC_FREE; $i++) auth_account_fail((string)$jon['username']);
    $r = $post($jj, ['action' => 'totp_disable', 'current' => $pwd]);
    t(str_contains($loc($r), 'Zu viele Fehlversuche') && (string)user_load($jid)['totp_secret'] !== '', '… und bremst');
    $unbrake();
    set_setting('totp_last_' . $jid, '0');
    $post($jj, ['action' => 'totp_disable', 'current' => totp_code($sec6, intdiv(time(), 30))]);
    t((string)user_load($jid)['totp_secret'] === '', 'App ausschalten mit App-Code');

    // Codes ohne jeden zweiten Faktor: nein
    $lea = $mk('lea'); $jl = $tmp . '/jar_lea'; req('/__testlogin/' . $lea['id'], $jl);
    $r = $post($jl, ['action' => 'totp_recovery', 'current' => $pwd]);
    t(str_contains($loc($r), 'gibt es erst') && recovery_left((int)$lea['id']) === 0, 'ohne 2FA keine Codes');

    // Konto ohne Passwort und ohne 2FA: nur mit frischer externer Anmeldung
    $db->prepare('UPDATE users SET pw_set = 0 WHERE id = ?')->execute([(int)$lea['id']]);
    $_SESSION['auth'] = ['uid' => (int)$lea['id'], 'factors' => ['discord'], 'ext_at' => time() - 601];
    t(!webauthn_reauth_ok($lea, '', false), 'ohne Passwort: externe Anmeldung älter als 10 Minuten reicht nicht');
    $_SESSION['auth']['ext_at'] = time() - 30;
    t(webauthn_reauth_ok($lea, '', false), '… frische externe Anmeldung reicht');
    // Verknüpfen ohne 2FA: nur kurz nach der Anmeldung
    $db->prepare('UPDATE users SET pw_set = 1 WHERE id = ?')->execute([(int)$lea['id']]);
    $_SESSION['auth'] = ['uid' => (int)$lea['id'], 'factors' => ['password'], 'login_at' => time() - 601];
    t(twofa_link_reason(user_load((int)$lea['id'])) !== '', 'Verknüpfen: alte Anmeldung ohne 2FA abgelehnt');
    $_SESSION['auth']['login_at'] = time();
    t(twofa_link_reason(user_load((int)$lea['id'])) === '', '… frische Anmeldung erlaubt');
    $_SESSION['auth'] = ['uid' => $jid, 'factors' => ['password'], 'login_at' => time()];
    t(twofa_link_reason(user_load($jid)) !== '', 'Verknüpfen: Konto mit 2FA nur aus 2FA-Anmeldung');

    // Stufe „passkey“
    $role = (int)$db->query('SELECT id FROM roles WHERE is_system = 0 ORDER BY id LIMIT 1')->fetchColumn();
    set_setting('twofa_roles', json_encode([$role => 'passkey']));
    $jid_u = user_load($jid);
    $_SESSION['auth'] = ['uid' => $jid, 'factors' => ['password'], 'rec' => true];
    t(twofa_level($jid_u) === 'passkey' && !twofa_session_proved($jid_u) && !twofa_session_2fa($jid_u) && dr_2fa_reason($jid_u, true) === 'zweifaktor_anmeldung', 'Stufe „passkey“: Notfall-Code zählt nicht als 2FA-Nachweis');
    $_SESSION['auth'] = ['uid' => $jid, 'factors' => ['password', 'totp']]; unset($_SESSION['pk_uv']);
    t(twofa_session_proved($jid_u) && twofa_pk_outside_reason($jid_u) !== '' && twofa_floor_reason($jid_u) !== '', 'Stufe „passkey“: App-Code allein öffnet außerhalb der Zentrale nichts');
    twofa_pk_mark($jid_u);
    t(twofa_floor_reason($jid_u) === '', '… mit Passkey-Bestätigung schon');
    $login((string)$jon['username'], $jj); $left = recovery_issue($jid);
    $step($jj, $left[0]);
    $b = $acc($jj);
    t(str_contains($b, 'auf dieser Stufe nicht') && !str_contains($b, 'id="passkeys"'), 'Code-Anmeldung auf dieser Stufe: Zentrale bleibt zu und erklärt es');
    $post($jj, ['action' => 'totp_recovery', 'current' => $pwd]);
    t(recovery_left($jid) === 7, '… und ändert keine Faktoren');
    $wa('stepup_options', [], $jj);
    $r = $wa('stepup_options', [], $jj);
    $wa('stepup_finish', ['credential' => mkget($JK, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO)], $jj);
    t(str_contains($acc($jj), 'öffnet ein Notfall-Code nicht die Zentrale'), 'nach Passkey-Bestätigung: Satz in der Karte');
    set_setting('twofa_roles', '{}');
    $_SESSION['auth'] = ['uid' => $jid, 'factors' => ['password'], 'rec' => true];
    t(twofa_session_proved(user_load($jid)), 'ohne Stufe „passkey“ zählt der Code wie bisher');

    // Vorschau-Sperre und Löschen beim Admin-Reset
    $unbrake();
    $own = user_load(auth_owner_id()); $oid = (int)$own['id'];
    if ((string)$own['totp_secret'] === '' && webauthn_count($oid) === 0) $key($own, 'Chef');
    foreach (webauthn_list($oid) as $k) $db->prepare('DELETE FROM webauthn_credentials WHERE id = ?')->execute([(int)$k['id']]);
    $OK = $key($own, 'Chef2');
    $jo3 = $tmp . '/jar_own'; $login((string)$own['username'], $jo3); $pkLogin($jo3, $OK);
    recovery_issue($oid);
    $keepO = recovery_stored($oid);
    $post($jo3, ['action' => 'preview_start', 'id' => $role]);
    $r = $post($jo3, ['action' => 'totp_recovery', 'current' => $pwd]);
    t($r['code'] === 403 && str_contains($r['body'], 'Ansicht als Rolle') && recovery_stored($oid) === $keepO, '„Ansicht als Rolle“: keine Codes erzeugen');
    $post($jo3, ['action' => 'preview_end']);
    t(recovery_left($jid) === 7, 'vor dem Admin-Reset: Codes vorhanden');
    req('/admin.php', $jo3, ['tab' => 'users', 'action' => 'user_2fa_reset', 'id' => $jid], ['Origin: ' . $HO]);
    t(webauthn_count($jid) === 0 && recovery_left($jid) === 0, 'Admin-Reset löscht Passkeys und Codes');
    $unbrake();

    // ================================================================ 7. Nachprüfung N1–N4, K1–K4
    $unbrake();
    $max = $mk('max'); $mid = (int)$max['id']; $MK = $key($max);
    $pwless = function (string $jar, TestAuth $a, array $u, int $flags = PK_F_UP | PK_F_UV) use ($wa, $HO) {
        @unlink($jar);
        $r = $wa('login_options', ['mode' => 'passwordless'], $jar);
        if (empty($r['json']['options'])) return $r;
        return $wa('login_finish', ['mode' => 'passwordless', 'credential' => mkget($a, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO, ['uh' => pk_b64u(webauthn_user_handle((int)$u['id'])), 'flags' => $flags])], $jar, ['X-CSRF-Token: ' . $r['json']['csrf']]);
    };
    // N1: Fremde mit falschen Passwörtern bremsen den Passkey nie
    for ($i = 0; $i < 20; $i++) { auth_account_fail((string)$max['username'], $max); auth_register_fail(); }
    $jm = $tmp . '/jar_max';
    t(auth_account_wait((string)$max['username']) > 0 && auth_locked_seconds() > 0, 'Ausgangslage: Konto und IP durch falsche Passwörter gebremst');
    $r = $pwless($jm, $MK, $max);
    t(!empty($r['json']['ok']) && $in($jm), 'N1: Passkey ohne Passwort geht trotzdem');
    $unbrake(); $jm2 = $tmp . '/jar_max2'; $login((string)$max['username'], $jm2);
    for ($i = 0; $i < 20; $i++) { auth_account_fail((string)$max['username'], $max); auth_register_fail(); }
    $r = $pkLogin($jm2, $MK);
    t(!empty($r['json']['ok']) && $in($jm2), 'N1: Passkey als zweiter Schritt geht trotzdem');
    t(str_contains(req('/admin.php', $tmp . '/jar_blank')['body'], 'data-wa-login="passwordless" hidden>'), 'N1: Passkey-Knopf bleibt bei IP-Sperre bedienbar');
    $unbrake();
    for ($i = 0; $i < AUTH_PK_MAX; $i++) auth_pk_fail();
    $r = $pwless($tmp . '/jar_max3', $MK, $max);
    t($r['code'] === 429, 'N1: eigene Passkey-Bremse je IP greift nach ' . AUTH_PK_MAX . ' Fehlversuchen');
    $unbrake();

    // N3: eine neue Anmeldung übernimmt keine Passkey-Bestätigung
    $_SESSION['pk_uv'] = ['uid' => $mid, 'at' => time(), 'seen' => time()]; $_SESSION['pk_proof'] = ['uid' => $mid, 'f' => ['passkey' => time() + 60]];
    auth_finish_login(user_load($mid), false, '', ['password', 'totp']);
    t(!isset($_SESSION['pk_uv']) && !isset($_SESSION['pk_proof']), 'N3: Anmeldung leert pk_uv und pk_proof');

    // N4: 40 gleichzeitige Versuche – nie mehr als erlaubt
    $unbrake();
    $w4 = $tmp . '/worker4.php';
    file_put_contents($w4, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;'
        . ' $_SERVER["REMOTE_ADDR"] = $argv[3]; require ' . var_export($root . '/inc/core/pages.php', true) . '; site_db(); while (microtime(true) < (float)$argv[1]) usleep(1000);'
        . ' if ($argv[4] === "claim") echo auth_2fa_claim((int)$argv[2]) ? "1" : "0"; else echo totp_check_login(user_load((int)$argv[2]), "zzzz-zzzz") === "" ? "1" : "x";');
    $race4 = function (string $how, int $uid, bool $sameIp) use ($w4): string {
        $go = microtime(true) + 4.0; $ps = []; $out = '';
        for ($i = 0; $i < 40; $i++) { $pr = proc_open([PHP_BINARY, $w4, (string)$go, (string)$uid, $sameIp ? '10.9.9.9' : '10.1.0.' . $i, $how], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp); $ps[] = [$pr, $pp]; }
        foreach ($ps as [$pr, $pp]) { $o = stream_get_contents($pp[1]); $e = stream_get_contents($pp[2]); proc_close($pr); $out .= $o === '1' || $o === '0' ? $o : 'x(' . trim($o . $e) . ')'; }
        return $out;
    };
    $res = $race4('claim', $mid, false);
    t(substr_count($res, '1') === AUTH_ACC_FREE && substr_count($res, '0') === 40 - AUTH_ACC_FREE, 'N4: 40 gleichzeitige Sitzungen, ' . substr_count($res, '1') . ' Prüfungen (erlaubt ' . AUTH_ACC_FREE . ')');
    $unbrake();
    $res = $race4('login', $mid, false);
    t($res === str_repeat('1', 40) && auth_2fa_row('f2u:' . $mid)[0] === AUTH_ACC_FREE, 'N4: auch über totp_check_login nie mehr als ' . AUTH_ACC_FREE . ' (' . auth_2fa_row('f2u:' . $mid)[0] . ')');
    $unbrake();
    $code6 = recovery_issue($mid);
    for ($i = 0; $i < 20; $i++) totp_check_login(user_load($mid), 'zzzz-zz' . $i);
    t(totp_check_login(user_load($mid), $code6[0]) === '' && recovery_left($mid) === 8, 'gebremst wird auch der richtige Code nicht geprüft');
    $unbrake();
    t(totp_check_login(user_load($mid), $code6[0]) === 'recovery' && auth_2fa_row('f2u:' . $mid)[0] === 0, 'richtiger Code: der vorab gezählte Versuch wird zurückgenommen');

    // geteilte IP: Wartezeit gerade vorbei – ein richtiger Code darf sie nicht für alle neu starten
    $unbrake();
    $kU = 'f2u:' . $mid; $kI = auth_2fa_keys($mid)[1]; $alt = time() - 1000;
    foreach ([$kU => 13, $kI => 35] as $k => $c) $db->prepare('INSERT INTO login_attempts (ip, count, last) VALUES (?, ?, ?)')->execute([$k, $c, $alt]);
    t(auth_2fa_wait($mid) === 0 && totp_check_login(user_load($mid), $code6[1]) === 'recovery' && auth_2fa_wait($mid) === 0 && auth_2fa_row($kI) === [35, $alt] && auth_2fa_row($kU) === [13, $alt], 'richtiger Code: Zähler und Zeit wie vorher, keine neue Wartezeit');
    // zählt inzwischen jemand anderes, bleibt dessen neuere Zeit stehen
    auth_2fa_claim($mid); auth_2fa_fail($mid); auth_2fa_release($mid);
    t(auth_2fa_row($kI)[0] === 36 && auth_2fa_row($kI)[1] > $alt && auth_2fa_wait($mid) > 0, 'Rücknahme überschreibt keinen neueren Fehlversuch');

    // K4: IP-Schwelle 30, Hinweis höchstens einmal je 24 h
    $unbrake();
    $res = $race4('claim', $mid, true);
    t(substr_count($res, '1') === AUTH_ACC_FREE, 'K4: eine IP, ein Konto: Konto-Schwelle ' . AUTH_ACC_FREE);
    $db->exec("DELETE FROM login_attempts WHERE ip LIKE 'f2u:%'");
    $got = 0; $keep = $_SERVER['REMOTE_ADDR'];
    for ($i = 0; $i < 40; $i++) { $db->exec("DELETE FROM login_attempts WHERE ip LIKE 'f2u:%'"); if (auth_2fa_claim($mid)) $got++; }
    t($got === AUTH_2F_IP_FREE, 'K4: IP-Schwelle ' . AUTH_2F_IP_FREE . ' (' . $got . ' Versuche von einer IP)');
    $unbrake();
    $warn = fn() => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Viele Fehlversuche für ein Konto' AND user_id = " . $mid . " AND detail LIKE '%Hinweis%'")->fetchColumn();
    $w0 = $warn();
    for ($i = 0; $i < 12; $i++) auth_2fa_fail($mid);
    $db->exec("DELETE FROM login_attempts WHERE ip LIKE 'f2u:%' OR ip LIKE 'f2i:%'");
    for ($i = 0; $i < 12; $i++) auth_2fa_fail($mid);
    t($warn() === $w0 + 1, 'K4: Hinweis an die Person genau einmal je 24 Stunden');
    $unbrake();

    // Konto-Zähler: ein richtiges Passwort (auch von vielen IPs) leert ihn nicht
    foreach (range(1, 9) as $i) { $_SERVER['REMOTE_ADDR'] = '10.2.0.' . $i; auth_2fa_fail($mid); auth_account_fail((string)$max['username'], $max); }
    $_SERVER['REMOTE_ADDR'] = '10.2.0.99';
    $db->prepare("UPDATE login_attempts SET last = ? WHERE ip LIKE 'u:%'")->execute([time() - 3000]);   // Wartezeit der ersten Stufe vorbei
    t(auth_login((string)$max['username'], $pwd, false) === '2fa' && auth_2fa_row('f2u:' . $mid)[0] === 9 && auth_2fa_wait($mid) > 0
        && (int)$db->query("SELECT COUNT(*) FROM login_attempts WHERE ip LIKE 'u:%'")->fetchColumn() === 1, 'Passwort richtig: beide Konto-Zähler bleiben stehen');
    $_SERVER['REMOTE_ADDR'] = $keep; unset($_SESSION['auth_pending']);
    $unbrake();

    // E-Mail ändern und erstes Passwort: nur mit Bestätigung bzw. frischer Anmeldung
    $nia = $mk('nia'); $nid = (int)$nia['id']; $NK = $key($nia);
    $jn = $tmp . '/jar_nia'; $login((string)$nia['username'], $jn); $pkLogin($jn, $NK);
    $r = $post($jn, ['action' => 'acc_email', 'email' => 'neu@example.test']);
    t(str_contains($loc($r), 'ist falsch') && (string)(user_load($nid)['email'] ?? '') === '', 'E-Mail ändern ohne Bestätigung abgelehnt');
    $unbrake();
    $post($jn, ['action' => 'acc_email', 'email' => 'neu@example.test', 'confirm' => $pwd]);
    t((string)user_load($nid)['email'] === 'neu@example.test', '… mit Passwort gespeichert');
    $db->prepare('UPDATE users SET pw_set = 0 WHERE id = ?')->execute([$nid]);
    $hash = (string)user_load($nid)['password_hash'];
    $r = $post($jn, ['action' => 'acc_first_pw', 'password' => 'Erstes-Passwort-987!', 'password2' => 'Erstes-Passwort-987!']);
    t((string)user_load($nid)['password_hash'] === $hash && (int)user_load($nid)['pw_set'] === 0, 'N2: erstes Passwort ohne frische Anmeldung und ohne Bestätigung abgelehnt (Konto mit 2FA)');
    // K3: Konto ohne Passwort bekommt beim neuen Passkey den Hinweis
    $r = $wa('stepup_options', [], $jn);
    $wa('stepup_finish', ['credential' => mkget($NK, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO)], $jn);
    $r = $wa('reg_options', ['passkey' => true], $jn);
    $r = $wa('reg_finish', ['credential' => mkreg(new TestAuth(-8), 'localhost', pk_b64u_dec($r['json']['options']['challenge'] ?? ''), $HO), 'name' => 'Zwei'], $jn);
    t(str_contains((string)($r['json']['msg'] ?? ''), 'Setze zuerst ein Passwort'), 'K3: Hinweis beim neuen Passkey ohne Passwort');
    $unbrake();
    $r = $wa('stepup_options', [], $jn);
    $wa('stepup_finish', ['credential' => mkget($NK, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO)], $jn);
    $post($jn, ['action' => 'acc_first_pw', 'password' => 'Erstes-Passwort-987!', 'password2' => 'Erstes-Passwort-987!', 'confirm' => '', 'wa_ok' => '1']);
    t((int)user_load($nid)['pw_set'] === 1, 'N2: mit Passkey-Bestätigung gesetzt');
    $unbrake();

    // Stufe „passkey“: K1, K2, guard_post
    set_setting('twofa_roles', json_encode([$role => 'passkey']));
    $jk = $tmp . '/jar_max4'; $r = $pwless($jk, $MK, $max);
    t(!empty($r['json']['ok']) && $in($jk), 'K1: Anmeldung mit eigenem Passkey (UV) öffnet die Zentrale ohne zweite Bestätigung');
    $jk2 = $tmp . '/jar_max5'; $login((string)$max['username'], $jk2);
    $r = $wa('login_options', ['mode' => 'second'], $jk2);
    t(($r['json']['options']['userVerification'] ?? '') === 'preferred', 'K1: zweiter Schritt bittet auf dieser Stufe um Nutzerprüfung');
    $wa('login_finish', ['mode' => 'second', 'credential' => mkget($MK, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO, ['flags' => PK_F_UP])], $jk2);
    t(!$in($jk2), 'K1: ohne Nutzerprüfung (nur Berührung) bleibt das Tor zu');
    $unbrake();
    $jk3 = $tmp . '/jar_max6'; $login((string)$max['username'], $jk3); $pkLogin($jk3, $MK);
    t($in($jk3), 'K1: zweiter Schritt mit Nutzerprüfung öffnet sie');
    $_SESSION['auth_pending'] = ['uid' => $mid, 'remember' => false, 't' => time(), 'tries' => 0, 'done' => ['password', 'passkey'], 'rec' => false, 'pk_uv' => true];
    t(!isset($_SESSION['pk_uv']), 'K1: vor dem letzten Faktor noch keine Passkey-Bestätigung');
    auth_pending_finish(user_load($mid), 'Test');
    t(twofa_pk_gate_ok(user_load($mid)), 'K1: nach dem Abschluss gesetzt');
    // guard_post ohne Passkey-Bestätigung
    unset($_SESSION['pk_uv']);
    $gp = ['permissions' => ['links.edit']] + user_load($mid);
    set_setting('twofa_perms', json_encode(['database.admin']));
    t(twofa_session_proved($gp) && str_contains(twofa_guard($gp, 'database.admin'), 'Passkey'), 'guard_post: Stufe „passkey“ ohne Bestätigung → abgelehnt');
    twofa_pk_mark(user_load($mid));
    t(twofa_guard($gp, 'database.admin') === '', '… mit Bestätigung erlaubt');
    // K2: Arbeit zählt als Aktivität
    $_SERVER['REQUEST_METHOD'] = 'POST';
    twofa_lock_eval(user_load($mid), true);
    $_SESSION['gn_lock']['last'] = time() - (twofa_pk_idle() * 60 - 30);
    t(twofa_pk_gate_ok(user_load($mid)) && time() - (int)$_SESSION['gn_lock']['last'] < 5, 'K2: das Passkey-Tor zählt die Aktivität mit');
    unset($_SERVER['REQUEST_METHOD']);
    set_setting('twofa_roles', '{}'); set_setting('twofa_perms', '');
    $unbrake();

} finally {
    proc_terminate($proc);
}
$srvlog = (string)@file_get_contents($tmp . '/srv.log');
t(!preg_match('/PHP (Warning|Notice|Fatal|Deprecated)/', $srvlog), 'Server-Protokoll ohne PHP-Warnungen' . (preg_match('/PHP (Warning|Notice|Fatal|Deprecated)[^\n]*/', $srvlog, $mm) ? ': ' . $mm[0] : ''));
t($warns === [], 'keine PHP-Warnungen im ganzen Test' . ($warns ? ': ' . implode('; ', array_slice($warns, 0, 3)) : ''));
restore_error_handler();
echo "\n" . ($n - $fails) . "/$n ok ($engine)\n";
exit($fails ? 1 : 0);
