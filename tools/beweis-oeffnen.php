<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Versiegelte Community-Originale („Behörde verständigt“, inc/modules/gwfmod.php gwf_comm_seal) für die Behörde öffnen – nur root auf dem Server:
 *   php tools/beweis-oeffnen.php /etc/ghostnode/beweis.key <Datei data/community/beweis-N.sealed> <leerer Ziel-Ordner>
 * Schreibt angaben.json (Beitrag, Konto-Kennung, Zeit, Text) und die Bilddateien, nur für root lesbar.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
[, $keyFile, $sealed, $dir] = array_pad($argv, 4, '');
$key = base64_decode(trim((string)@file_get_contents($keyFile)), true);
$blob = (string)@file_get_contents($sealed);
if (!is_string($key) || strlen($key) !== 64 || $blob === '' || $dir === '') { fwrite(STDERR, "Aufruf: php tools/beweis-oeffnen.php <schlüssel> <datei.sealed> <ziel-ordner>\n"); exit(2); }
$j = json_decode((string)sodium_crypto_box_seal_open($blob, $key), true);
if (!is_array($j)) { fwrite(STDERR, "Lässt sich mit diesem Schlüssel nicht öffnen.\n"); exit(1); }
umask(0077);
if (!is_dir($dir) && !mkdir($dir, 0700, true)) { fwrite(STDERR, "Ziel-Ordner nicht anlegbar.\n"); exit(1); }
foreach ((array)($j['files'] ?? []) as $n => $f) file_put_contents($dir . '/' . (int)$n . '.' . preg_replace('/[^a-z0-9]/', '', (string)substr(strrchr((string)$f['mime'], '/') ?: '/bin', 1)), base64_decode((string)$f['data']));
unset($j['files']);
file_put_contents($dir . '/angaben.json', json_encode($j, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
echo "Geöffnet nach $dir\n";
