<?php
/**
 * 9.4 Design-System: assets/design/tokens.json → assets/css/tokens.css (CSS-Variablen --gn-*).
 * Aufruf: php tools/build-tokens.php          (schreibt die Datei)
 *         php tools/build-tokens.php --check  (prüft nur: Datei aktuell, Bausteine unverändert, Kontrast ≥ 4,5:1 in jedem Thema)
 * Die gleiche tokens.json liegt im App-Repo (apps/vrc-nexus/renderer/design/tokens.json, Generator scripts/build-tokens.js).
 */
require __DIR__ . '/../inc/core/design.php';
$t = design_tokens();
$css = design_tokens_css_expected();
$bad = 0;
foreach (design_contrast_report($t) as [$th, $fg, $bg, $r, $ok]) if (!$ok) { fwrite(STDERR, "✖ Kontrast $th: $fg auf $bg = $r:1\n"); $bad++; }
$csha = hash_file('sha256', DESIGN_COMPONENTS_CSS);
if (($t['components_sha256'] ?? '') !== $csha) { fwrite(STDERR, "✖ components.css passt nicht zu tokens.json (components_sha256 = $csha)\n"); $bad++; }
if (in_array('--check', $argv, true)) {
    if ((string)@file_get_contents(DESIGN_TOKENS_CSS) !== $css) { fwrite(STDERR, "✖ assets/css/tokens.css ist veraltet – php tools/build-tokens.php\n"); $bad++; }
    if ($bad) exit(1);
    echo "✔ tokens.css aktuell, Kontrast ok\n"; exit(0);
}
file_put_contents(DESIGN_TOKENS_CSS, $css);
echo "✔ assets/css/tokens.css (" . strlen($css) . " Bytes)" . ($bad ? ", $bad Befund(e) – siehe oben" : '') . "\n";
exit($bad ? 1 : 0);
