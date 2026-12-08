<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Wächter: das Repository muss unter Windows auscheckbar sein. Schlägt fehl, wenn ein von Git verfolgter Pfad
 *  - einen unter Windows reservierten Gerätenamen trägt (CON, PRN, AUX, NUL, COM1–9, LPT1–9 – ohne/mit Endung, Groß-/Kleinschreibung egal,
 *    in jedem Ordner- oder Dateinamen des Pfads),
 *  - Zeichen enthält, die unter Windows ungültig sind (< > : " | ? * sowie Steuerzeichen und Backslash),
 *  - mit Punkt oder Leerzeichen endet,
 *  - oder sich nur durch Groß-/Kleinschreibung von einem anderen Pfad unterscheidet (Windows/macOS: gleiche Datei).
 *   php tools/tests/winpaths_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = realpath(__DIR__ . '/../..');
$raw = (string)shell_exec('git -C ' . escapeshellarg($root) . ' ls-files -z');
$files = array_values(array_filter(explode("\0", $raw), 'strlen'));
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

const WINP_RESERVED = '/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\..*)?$/i';

/** Gründe, warum ein Pfad unter Windows nicht anlegbar ist (leer = in Ordnung) */
function winpath_problems(string $path): array {
    $why = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '') continue;
        if (preg_match(WINP_RESERVED, $part)) $why[] = 'reservierter Name „' . $part . '“';
        if (preg_match('/[<>:"|?*\\\\\x00-\x1f]/', $part)) $why[] = 'ungültiges Zeichen in „' . $part . '“';
        if (preg_match('/[. ]$/', $part)) $why[] = 'endet mit Punkt/Leerzeichen: „' . $part . '“';
    }
    return $why;
}

// ---------- Selbsttest der Prüfung ----------
foreach (['con.php', 'CON', 'inc/modules/Con.php', 'widgets/con/widget.php', 'nul.txt', 'a/PRN.tar.gz', 'aux', 'COM1.txt', 'lpt9', 'x/com5/y', 'a:b.txt', 'a?.txt', 'a*b', 'a"b', 'a<b>', 'a|b', 'datei.', 'ordner /x', "a\tb"] as $bad)
    t(winpath_problems($bad) !== [], 'Prüfung erkennt: ' . json_encode($bad));
foreach (['conplan.php', 'console.php', 'inc/modules/conplan.php', 'widgets/conplan/widget.php', 'com10.txt', 'comm1.php', 'lpt.php', 'auxiliary.js', 'nulled.txt', '.htaccess', '.github/workflows/a.yml', 'assets/css/theme-warm.css', 'ü-Datei.txt'] as $good)
    t(winpath_problems($good) === [], 'Prüfung lässt zu: ' . $good);

// ---------- das echte Repository ----------
t(count($files) > 100, 'git ls-files liefert die verfolgten Dateien (' . count($files) . ')');
$bad = [];
foreach ($files as $f) { $w = winpath_problems($f); if ($w) $bad[$f] = $w; }
foreach ($bad as $f => $w) echo "     $f → " . implode('; ', $w) . "\n";
t(!$bad, 'kein verfolgter Pfad ist unter Windows reserviert oder ungültig');
$seen = []; $dup = [];
foreach ($files as $f) { $k = mb_strtolower($f); if (isset($seen[$k]) && $seen[$k] !== $f) $dup[] = $seen[$k] . ' ↔ ' . $f; $seen[$k] = $f; }
foreach ($dup as $d) echo "     $d\n";
t(!$dup, 'keine Pfade, die sich nur durch Groß-/Kleinschreibung unterscheiden');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . "\n";
exit($fails ? 1 : 0);
