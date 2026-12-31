<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Seiten mit klassischem POST-Formular dürfen nicht „Referrer-Policy: no-referrer“ senden: Chromium schickt dann „Origin: null“,
 * und die Herkunftsprüfung (request_origin_state, inc/core/auth.php) lehnt jedes Absenden mit 403 ab.
 * Aufruf: php tools/tests/referrer_formular_test.php
 */
$root = dirname(__DIR__, 2); $ok = 0; $bad = 0;
function t(bool $c, string $n): void { global $ok, $bad; if ($c) $ok++; else { $bad++; echo "FEHLER: $n\n"; } }
/** l.php setzt für das Melde-Formular selbst „same-origin“ */
/** ghostsearch.php sendet no-referrer nur bei der Weiterleitung nach außen, die Formularseite selbst same-origin */
$ausnahmen = ['l.php', 'ghostsearch.php'];
$gefunden = [];
foreach (glob($root . '/*.php') as $f) {
    $s = (string)file_get_contents($f);
    if (!preg_match('~<form\b[^>]*\bmethod=["\']?post~i', $s)) continue;
    $kopf = preg_match('~header\(\s*[\'"]Referrer-Policy:\s*no-referrer[\'"]~i', $s) || preg_match('~<meta name="referrer" content="no-referrer"~i', $s);
    if ($kopf && !in_array(basename($f), $ausnahmen, true)) $gefunden[] = basename($f);
}
t($gefunden === [], 'POST-Formular und no-referrer zugleich: ' . implode(', ', $gefunden));
foreach (['antrag.php', 'alter18.php', 'labels.php'] as $f) {
    t(str_contains((string)file_get_contents("$root/$f"), "header('Referrer-Policy: same-origin')"), "$f sendet same-origin");
}
t(str_contains((string)file_get_contents("$root/ghostsearch.php"), "header('Referrer-Policy: same-origin')"), 'ghostsearch.php: Formularseite sendet same-origin');
t(str_contains((string)file_get_contents("$root/l.php"), 'same-origin'), 'l.php: Ausnahme setzt same-origin fürs Formular');
t(!str_contains((string)file_get_contents("$root/inc/modules/medien_nsfw.php"), '<meta name="referrer" content="no-referrer">'), 'Medien-Seite: Formulare mit eigener Herkunft');
foreach (['darkroom.php', 'chatadmin.php'] as $f) {
    t(str_contains((string)file_get_contents("$root/inc/modules/$f"), "str_replace('Referrer-Policy: no-referrer', 'Referrer-Policy: same-origin', \$base)"), "$f: Abmelde-Seite sendet same-origin");
}
echo "$ok ok, $bad Fehler\n"; exit($bad ? 1 : 0);
