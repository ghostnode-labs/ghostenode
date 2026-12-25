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

// Sicherheitsmeldung bei einer Kontoänderung geht auch ohne Verschlüsselung raus – nur ohne „Rückgängig“-Link
$GLOBALS['__crypto_no_openssl'] = false;
ob_start(); require_once APP_ROOT . '/inc/core/pages.php'; require_once APP_ROOT . '/inc/core/security.php'; require_once APP_ROOT . '/inc/modules/kontoschutz.php'; ob_end_clean();
auth_create('chefin', 'Sehr-Langes-Passwort-1!', 1, 'C'); $u = auth_create('anna', 'Sehr-Langes-Passwort-1!', 1, 'A');
$before = ks_state($u); site_db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute(['x', $u]);
$GLOBALS['__crypto_no_openssl'] = true;
$err = '';
try { ks_record($u, $before); } catch (Throwable $e) { $err = get_class($e) . ' ' . $e->getMessage(); }
$row = site_db()->query('SELECT case_id, token_hash FROM acc_changes')->fetch(PDO::FETCH_ASSOC);
t($err === '' && $row && (int)$row['case_id'] === 0 && $row['token_hash'] === '', 'Kontoschutz: Änderung vermerkt und gemeldet, ohne Rückgängig-Vorgang ' . $err);
t(str_contains((string)file_get_contents(APP_ROOT . '/admin.php'), 'catch (InvalidArgumentException | CryptoUnavailable $e)')
    && strpos((string)file_get_contents(APP_ROOT . '/admin.php'), "crypto_encrypt('dlogin'") < strpos((string)file_get_contents(APP_ROOT . '/admin.php'), "set_setting('reg_mode'")
    && str_contains((string)file_get_contents(APP_ROOT . '/botdash.php'), 'catch (CryptoUnavailable $e) { $msg'), 'Zentrale und Bot-Dashboard: Meldung statt 500, verschlüsselt vor dem ersten Speichern');
$GLOBALS['__crypto_no_openssl'] = false;
exec('rm -rf ' . escapeshellarg($d));
echo $fail ? "$fail von $n fehlgeschlagen\n" : "OK ($n Prüfungen)\n";
exit($fail ? 1 : 0);
