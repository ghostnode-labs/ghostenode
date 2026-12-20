<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.9 Absicherung der Barrierefreiheits-Durchsicht (tools/tests/a11y_scan.php): die wichtigsten öffentlichen Seiten dürfen keine „harten“ Funde haben
 * (Sprache, Titel, Alt-Texte, Feld-Beschriftungen, Namen von Knöpfen/Links, doppelte IDs, positive tabindex), und die Wörterbuch-Dateien site*.tsv
 * haben keine doppelten oder unvollständigen Zeilen. Der volle Durchlauf über alle Seiten: php tools/tests/a11y_scan.php --strict [--i18n]
 *   php tools/tests/a11y_test.php                 (SQLite)      php my.php tools/tests/a11y_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$root = realpath(__DIR__ . '/../..');
// Wörterbuch: 4 Spalten, keine Dopplung über alle Dateien, „#“-Anzahl gleich in allen Sprachen
$seen = []; $dup = []; $bad = []; $hash = [];
foreach (array_merge([$root . '/assets/i18n/site.tsv'], glob($root . '/assets/i18n/site-*.tsv') ?: [], [$root . '/inc/data/ghost18.tsv']) as $f) foreach (file($f, FILE_IGNORE_NEW_LINES) as $i => $line) {   // + 🔞 Ghost18-Wörterbuch (nur hinter dem Tor)
    if ($line === '' || str_starts_with($line, '//')) continue;
    $c = explode("\t", $line);
    if (count($c) !== 4 || in_array('', array_map('trim', $c), true)) { $bad[] = basename($f) . ':' . ($i + 1); continue; }
    $de = trim($c[0]);
    if (isset($seen[$de])) $dup[] = $de; $seen[$de] = 1;
    foreach ([1, 2, 3] as $k) if (substr_count($c[$k], '#') !== substr_count($c[0], '#')) $hash[] = basename($f) . ':' . ($i + 1);
}
t(!$bad, 'Wörterbuch: alle Zeilen haben 4 gefüllte Spalten ' . implode(' ', array_slice($bad, 0, 3)));
t(!$dup, 'Wörterbuch: keine doppelten deutschen Texte ' . implode(' | ', array_slice($dup, 0, 3)));
t(!$hash, 'Wörterbuch: gleiche Anzahl „#“ in allen Sprachen ' . implode(' ', array_slice($hash, 0, 3)));
t(str_contains((string)file_get_contents($root . '/assets/js/site-dict.js'), '"Verifizierter Creator"'), 'site-dict.js ist aktuell gebaut (php tools/i18n-build.php)');
// Durchsicht der wichtigsten Seiten in einem eigenen Prozess (eigene Wegwerf-Daten)
$pages = 'index.php,downloads.php,calendar.php,countdown.php,furhub.php,wiki.php,creator.php,market.php,poster.php,events.php,feedback.php,hilfe.php,tutorials.php,medien.php,changelog.php,Roadmap.php,status.php,transparenz.php,lizenzen.php,regeln.php,gamehub.php,search.php';
$wrap = $GLOBALS['__db_cfg'] ?? null;
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/a11y_scan.php') . ' --strict --pages=' . $pages;
$out = []; exec($cmd . ' 2>&1', $out, $code);
$text = implode("\n", $out);
t($code === 0 && preg_match('/Harte Funde: 0\b/', $text) === 1, 'Durchsicht der Kernseiten: keine harten Funde' . ($code ? ' – ' . mb_substr(preg_replace('/\s+/', ' ', $text), 0, 300) : ''));
t(preg_match('/Seiten geprüft: (\d+)/', $text, $m) && (int)$m[1] === count(explode(',', $pages))
    && !preg_match('/^  ~ /m', $text), 'Durchsicht hat die Seiten wirklich geladen');
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen\n" : "\n✔ $n Tests bestanden\n");
exit($fails ? 1 : 0);
