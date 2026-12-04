<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Signatur-Prüfliste (inc/modules/siglist.php) und ihre Anzeige im Marktplatz – Wegwerf-Schlüssel, kein Netz.
 *   php tools/tests/siglist_test.php          (SQLite)
 *   php my.php tools/tests/siglist_test.php   (MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsigl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/mkstart.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

$kp = sodium_crypto_sign_keypair(); $sk = sodium_crypto_sign_secretkey($kp);
$pub = base64_encode(hex2bin('302a300506032b6570032100') . sodium_crypto_sign_publickey($kp));
$kp2 = sodium_crypto_sign_keypair();
$pub2 = base64_encode(hex2bin('302a300506032b6570032100') . sodium_crypto_sign_publickey($kp2));
function mk(array $files, string $sk, string $ver = '9.6.0', array $over = []): string {
    $l = ['v' => 2, 'alg' => 'ed25519', 'app' => 'vrc-nexus', 'version' => $ver, 'files' => $files, 'signed_at' => '2026-12-04T10:00:00Z'] + [];
    $names = array_keys($files); sort($names, SORT_STRING);
    $lines = ['ghostnode-update-list-v2', 'vrc-nexus', $ver, $l['signed_at'], (string)count($names)];
    foreach ($names as $x) $lines[] = $x . "\t" . $files[$x]['size'] . "\t" . $files[$x]['sha256'];
    $l['sig'] = base64_encode(sodium_crypto_sign_detached(implode("\n", $lines), $sk));
    return json_encode($over + $l, JSON_UNESCAPED_SLASHES);
}
$h = fn(string $s) => hash('sha256', $s);
$files = ['VRC-Nexus-9.6.0-Setup.exe' => ['size' => 1000, 'sha256' => $h('a')], 'VRC-Nexus-9.6.0-android.apk' => ['size' => 2000, 'sha256' => $h('b')], 'Zeta.zip' => ['size' => 5, 'sha256' => $h('c')]];
$good = mk($files, $sk);

t(sigl_verify($good, $pub) !== null, 'gültige Liste wird akzeptiert');
t(sigl_verify($good, $pub, 'vrc-nexus', '9.6.0') !== null, 'App + Version passen');
t(sigl_verify($good, $pub, 'vrc-nexus', '9.7.0') === null, 'andere erwartete Version → abgelehnt');
t(sigl_verify($good, $pub2) === null, 'falscher Schlüssel → abgelehnt');
t(sigl_verify($good) === null, 'Standard-Schlüssel (echt) passt nicht zu Testliste');
$d = json_decode($good, true);
$x = $d; $x['files']['Zeta.zip']['sha256'] = $h('evil'); t(sigl_verify(json_encode($x), $pub) === null, 'verfälschter Hash → abgelehnt');
$x = $d; $x['files']['Zeta.zip']['size'] = 6; t(sigl_verify(json_encode($x), $pub) === null, 'verfälschte Größe → abgelehnt');
$x = $d; $x['version'] = '9.7.0'; t(sigl_verify(json_encode($x), $pub) === null, 'verfälschte Version → abgelehnt');
$x = $d; $x['app'] = 'other'; t(sigl_verify(json_encode($x), $pub) === null, 'verfälschte App → abgelehnt');
$x = $d; $x['signed_at'] = '2026-12-05T10:00:00Z'; t(sigl_verify(json_encode($x), $pub) === null, 'verfälschter Zeitstempel → abgelehnt');
$x = $d; $x['files']['Extra.zip'] = ['size' => 1, 'sha256' => $h('z')]; t(sigl_verify(json_encode($x), $pub) === null, 'zusätzliche Datei → abgelehnt');
$x = $d; unset($x['files']['Zeta.zip']); t(sigl_verify(json_encode($x), $pub) === null, 'entfernte Datei → abgelehnt');
// Reihenfolge: signiert wird sortiert; eine unsortiert geschriebene Liste ist trotzdem gültig, eine falsch SIGNIERTE Reihenfolge nicht
$x = $d; $x['files'] = array_reverse($d['files'], true); t(sigl_verify(json_encode($x), $pub) !== null, 'Reihenfolge im JSON egal (Nachricht wird sortiert)');
$unsorted = $files; $names = array_keys($unsorted); $lines = ['ghostnode-update-list-v2', 'vrc-nexus', '9.6.0', '2026-12-04T10:00:00Z', '3'];
foreach (array_reverse($names) as $nm) $lines[] = $nm . "\t" . $files[$nm]['size'] . "\t" . $files[$nm]['sha256'];
$bad = $d; $bad['sig'] = base64_encode(sodium_crypto_sign_detached(implode("\n", $lines), $sk));
t(sigl_verify(json_encode($bad), $pub) === null, 'in falscher Reihenfolge signiert → abgelehnt');
$x = $d; $x['sig'] = base64_encode(str_repeat('a', 63)); t(sigl_verify(json_encode($x), $pub) === null, 'Signatur mit falscher Länge → abgelehnt');
$x = $d; $x['sig'] = '!!!'; t(sigl_verify(json_encode($x), $pub) === null, 'Signatur kein Base64 → abgelehnt');
$x = $d; $x['v'] = 1; t(sigl_verify(json_encode($x), $pub) === null, 'falsche Formatversion → abgelehnt');
$x = $d; $x['alg'] = 'rsa'; t(sigl_verify(json_encode($x), $pub) === null, 'falscher Algorithmus → abgelehnt');
$bf = ['../evil.exe' => ['size' => 1, 'sha256' => $h('a')]]; t(sigl_verify(mk($bf, $sk), $pub) === null, 'Dateiname mit Pfad → abgelehnt (auch korrekt signiert)');
$bf = ['a.exe' => ['size' => 1, 'sha256' => strtoupper($h('a'))]]; t(sigl_verify(mk($bf, $sk), $pub) === null, 'SHA-256 in Großbuchstaben → abgelehnt');
$big = ['v' => 2] + array_fill(0, 3000, 'x'); $pad = $good . str_repeat(' ', 70000);
t(sigl_verify($pad, $pub) === null, 'Liste über 64 KiB → abgelehnt');
t(sigl_verify('', $pub) === null && sigl_verify('{', $pub) === null && sigl_verify('[]', $pub) === null, 'leer / kaputtes JSON → abgelehnt');
t(sigl_verify($good, 'GHOSTNODE_UPDATE_PUBKEY_PLACEHOLDER') === null, 'Platzhalter-Schlüssel → abgelehnt');
t(sigl_raw_key(SIGL_PUBKEY) !== null && strlen(sigl_raw_key(SIGL_PUBKEY)) === 32, 'eingebauter Schlüssel: 32 Byte roh');
t(sigl_is_list_name('VRC-Nexus-9.6.0-signaturen.json') && !sigl_is_list_name('x.json') && !sigl_is_list_name('a/b-signaturen.json'), 'Namenserkennung -signaturen.json');

// ---- Marktplatz: Prüfliste als Begleitdatei, nicht als Download
$tag = 'https://github.com/ghostnode-labs/vrc_nexus/releases/download/vrc-nexus-v9.6.0/';
$asset = fn(string $nm, int $sz, string $sha = '') => ['name' => $nm, 'url' => $tag . $nm, 'size' => $sz, 'downloads' => 0, 'sha256' => $sha];
$assets = [$asset('VRC-Nexus-9.6.0-Setup.exe', 1000, $h('a')), $asset('VRC-Nexus-9.6.0-android.apk', 2000), $asset('VRC-Nexus-9.6.0-portable.exe', 777), $asset('VRC-Nexus-9.6.0-signaturen.json', 900),
           $asset('Nexus-Pet-1.5.0.apk', 50), $asset('Nexus-Pet-1.5.0.apk.sig', 10)];
$status = ['vrc' => ['v' => '9.6.0', 'date' => '2026-12-04T10:00:00Z', 'url' => 'https://github.com/x/y/releases/tag/z', 'assets' => $assets]];
$fetch = fn(string $u) => str_ends_with($u, '-signaturen.json') ? [200, $good] : [404, ''];
$listFor = fn(array $r) => sigl_for_release($r['assets'], $r['v'], $fetch, $pub);
$cards = mks_auto_cards($status, $listFor); $by = []; foreach ($cards as $c) $by[$c['key']] = $c;
$fl = []; foreach ($cards as $c) foreach ($c['files'] as $f) $fl[$f['name']] = $f;
t(!isset($fl['VRC-Nexus-9.6.0-signaturen.json']), 'signaturen.json ist keine eigene Download-Karte/-Datei');
t($fl['VRC-Nexus-9.6.0-Setup.exe']['sig'] && $fl['VRC-Nexus-9.6.0-Setup.exe']['in_list'], 'in der Liste (Größe + Hash passen) → signiert');
t($fl['VRC-Nexus-9.6.0-android.apk']['sig'], 'in der Liste (GitHub liefert keinen Hash) → signiert');
t(!$fl['VRC-Nexus-9.6.0-portable.exe']['sig'], 'nicht in der Liste → nicht signiert');
t($fl['Nexus-Pet-1.5.0.apk']['sig'] && !$fl['Nexus-Pet-1.5.0.apk']['in_list'], '.sig funktioniert weiter');
t(($by['vrc']['list_url'] ?? '') === $tag . 'VRC-Nexus-9.6.0-signaturen.json', 'Karte verweist auf die Prüfliste');
// Größe weicht ab / Hash weicht ab → nicht signiert
$a2 = $assets; $a2[0] = $asset('VRC-Nexus-9.6.0-Setup.exe', 1001, $h('a')); $a2[1] = $asset('VRC-Nexus-9.6.0-android.apk', 2000, $h('other'));
$fl2 = []; foreach (mks_auto_cards(['vrc' => ['assets' => $a2] + $status['vrc']], $listFor) as $c) foreach ($c['files'] as $f) $fl2[$f['name']] = $f;
t(!$fl2['VRC-Nexus-9.6.0-Setup.exe']['sig'] && !$fl2['VRC-Nexus-9.6.0-android.apk']['sig'], 'Größe oder GitHub-Hash weicht von der Liste ab → nicht signiert');
// ungültige Liste markiert nichts
$badFetch = fn(string $u) => [200, json_encode(['files' => $d['files'], 'sig' => $d['sig']] + array_merge($d, ['version' => '9.9.9']))];
$fl3 = []; foreach (mks_auto_cards($status, fn(array $r) => sigl_for_release($r['assets'], $r['v'], $badFetch, $pub)) as $c) { foreach ($c['files'] as $f) $fl3[$f['name']] = $f; $lu = $c['list_url']; }
t(!$fl3['VRC-Nexus-9.6.0-Setup.exe']['sig'] && !$fl3['VRC-Nexus-9.6.0-android.apk']['sig'] && $fl3['Nexus-Pet-1.5.0.apk']['sig'], 'ungültige Liste: nichts signiert, .sig bleibt');
$fl4 = []; foreach (mks_auto_cards($status, fn(array $r) => sigl_for_release($r['assets'], $r['v'], fn($u) => [404, ''], $pub)) as $c) foreach ($c['files'] as $f) $fl4[$f['name']] = $f;
t(!$fl4['VRC-Nexus-9.6.0-Setup.exe']['sig'], 'Prüfliste nicht ladbar: nichts signiert');
// Version der Liste muss zum Release passen
[$l5] = sigl_for_release($assets, '9.7.0', $fetch, $pub); t($l5 === null, 'Liste einer anderen Version → ignoriert');
// Fremde Adresse wird nie geladen
$called = false; sigl_for_release([['name' => 'VRC-Nexus-9.6.0-signaturen.json', 'url' => 'https://evil.example/VRC-Nexus-9.6.0-signaturen.json', 'size' => 1]], '9.6.0', function ($u) use (&$called) { $called = true; return [200, '']; }, $pub);
t(!$called, 'nur https://github.com/ wird geladen');

echo "\n$n Tests, $fails Fehler\n";
@exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
