<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Bilder der Medien-Quellen: jede Quelle hat ein eigenes, vorhandenes Motiv; Motivnamen und Dateien verraten keine Quelle;
 * die Zuordnung steht nur serverseitig (nie in Skripten, Stilen oder Wörterbüchern).
 *   php tools/tests/quellbild_test.php   (SQLite in einem Wegwerf-Ordner)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnqb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/medien.php';
require $root . '/inc/modules/strip.php';
require $root . '/tools/build-page-icons.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

$quellen = array_values(array_unique(array_merge(array_keys(NSFW_PROVIDERS), array_keys(MEDIEN_SFW_SOURCES), array_keys(MEDIEN_VIDEO_SOURCES), [STRIP_GALLERY_ID, 'eigen', 'tg'])));
$ohne = array_diff($quellen, array_keys(QUELLBILD_MOTIVE));
t(!$ohne, 'jede Quelle hat ein eigenes Motiv (' . count($quellen) . ') ' . implode(' ', $ohne));
t(!array_diff(array_keys(QUELLBILD_MOTIVE), $quellen), 'keine Zuordnung ohne Quelle');
t(count(array_unique(QUELLBILD_MOTIVE)) === count(QUELLBILD_MOTIVE), 'keine zwei Quellen mit demselben Motiv');
t(!array_filter(QUELLBILD_MOTIVE, fn($m) => !isset(PI_MOTIVE[$m]) || !is_file("$root/assets/img/pages/$m.svg")), 'jedes Motiv gibt es als Datei');
t(count(array_unique(array_map(fn($m) => md5(PI_MOTIVE[$m] ?? ''), QUELLBILD_MOTIVE))) === count(QUELLBILD_MOTIVE), 'jede Zeichnung ist anders');
// Namen und Dateiinhalt: keine Quellen-Namen
$namen = array_filter(array_keys(QUELLBILD_MOTIVE), fn($q) => strlen($q) > 1);
$rx = '/' . implode('|', array_map(fn($q) => preg_quote($q, '/'), $namen)) . '|booru|hentai|nsfw|18\+/i';
$verraten = [];
foreach (QUELLBILD_MOTIVE as $m) if (preg_match($rx, $m . (string)@file_get_contents("$root/assets/img/pages/$m.svg"))) $verraten[] = $m;
t(!$verraten, 'Motivnamen und Dateien nennen keine Quelle ' . implode(' ', $verraten));
$oeffentlich = '';
foreach (array_merge(glob("$root/assets/js/*.js"), glob("$root/assets/css/*.css"), glob("$root/assets/i18n/*.tsv")) as $f) $oeffentlich .= file_get_contents($f);
t(!array_filter(QUELLBILD_MOTIVE, fn($m) => str_contains($oeffentlich, $m)), 'Zuordnung steht in keinem Skript, Stil oder Wörterbuch');
t(str_contains(quellbild('e926', 24), 'q-wappen.svg') && str_contains(quellbild('e926'), 'aria-hidden="true"') && quellbild_name('unbekannt') === 'medien', 'Ausgabe als Schmuck; unbekannte Quelle: allgemeines Medien-Bild');

array_map('unlink', glob("$tmp/data/{,.}[!.]*", GLOB_BRACE) ?: []);
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen\n" : "\n✔ $n Tests bestanden\n");
exit($fails ? 1 : 0);
