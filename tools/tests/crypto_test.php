<?php
/** php tools/tests/crypto_test.php – O-14: ohne OpenSSL klarer Fehler statt Base64; alte „plain:“-Werte bleiben lesbar. */
$d = sys_get_temp_dir() . '/gn-crypto-' . bin2hex(random_bytes(4));
mkdir($d, 0700, true);
define('DATA_DIR', $d);
require_once __DIR__ . '/../../inc/core/crypto.php';
$fail = 0; $n = 0;
function t($ok, string $m): void { global $fail, $n; $n++; if (!$ok) { $fail++; echo "FEHLER: $m\n"; } }

$c = crypto_encrypt('probe', ['a' => 'geheim']);
t(str_starts_with($c, 'gcm:') && !str_contains($c, base64_encode('geheim')), 'AES-GCM');
t(crypto_decrypt('probe', $c) === ['a' => 'geheim'], 'lesbar');
$alt = 'plain:' . base64_encode(json_encode(['a' => 'alt']));
t(crypto_decrypt('probe', $alt) === ['a' => 'alt'], 'alter plain:-Wert bleibt lesbar');
t(str_starts_with(crypto_encrypt('probe', crypto_decrypt('probe', $alt)), 'gcm:'), 'beim nächsten Schreiben verschlüsselt');
$GLOBALS['__crypto_no_openssl'] = true;
$msg = '';
try { crypto_encrypt('probe', ['a' => 'x']); } catch (CryptoUnavailable $e) { $msg = $e->getMessage(); }
t(str_contains($msg, 'openssl') && str_contains($msg, 'nichts gespeichert'), 'ohne OpenSSL klarer Fehler');
t(!str_contains((string)file_get_contents(APP_ROOT . '/inc/core/crypto.php'), "return 'plain:'"), 'kein Rückfall im Quelltext');
t(crypto_decrypt('probe', $alt) === ['a' => 'alt'], 'Lesen geht weiter');

foreach (glob($d . '/keys/{,.}*', GLOB_BRACE) as $f) if (is_file($f)) @unlink($f);
@rmdir($d . '/keys'); @rmdir($d);
echo $fail ? "$fail von $n fehlgeschlagen\n" : "OK ($n Prüfungen)\n";
exit($fail ? 1 : 0);
