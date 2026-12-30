<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Wächter: Jede aufgerufene Funktion ist im Repo oder in PHP definiert (sonst Fehler 500 erst im echten Betrieb).
 * Nur Text (Tokens), nichts wird ausgeführt. Mit function_exists('name') abgesicherte Aufrufe zählen nicht. Panel-Plugins laufen in Laravel.
 *   php tools/tests/funktionen_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('memory_limit', '1G');
$root = realpath(__DIR__ . '/../..');

/** → [definierte Funktionen, aufgerufene Funktionen => [Fundstellen]] */
function fn_scan(string $src, string $name): array {
    $def = $call = [];
    preg_match_all('/function_exists\(\s*[\'"]\\\\?([a-z0-9_]+)[\'"]/i', $src, $m);
    $guard = array_flip(array_map('strtolower', $m[1]));
    $t = array_values(array_filter(token_get_all($src), fn($x) => !is_array($x) || !in_array($x[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($t as $i => $x) {
        if (!is_array($x) || !in_array($x[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || ($t[$i + 1] ?? '') !== '(') continue;
        $n = strtolower(ltrim($x[1], '\\'));
        $p = $t[$i - 1] ?? ''; $pt = is_array($p) ? $p[0] : $p;
        if ((is_array($p) ? $p[1] : $p) === '&' && ($t[$i - 2][0] ?? null) === T_FUNCTION) $pt = T_FUNCTION;   // function &name()
        if ($pt === T_FUNCTION) { $def[$n] = 1; continue; }
        if (in_array($pt, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_ATTRIBUTE], true) || isset($guard[$n]) || str_contains($n, '\\')) continue;
        $call[$n][] = $name . ':' . $x[2];
    }
    return [$def, $call];
}
$fails = 0; $n = 0;
$t = function (bool $ok, string $what) use (&$fails, &$n): void { $n++; if (!$ok) $fails++; echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n"; };

[$d, $c] = fn_scan('<?php function &a() {} a(); $x->b(); X::c(); new D(); if (function_exists("e")) e(); fehlt();', 'x');
$t(isset($d['a']) && array_keys($c) === ['a', 'function_exists', 'fehlt'], 'Erkennung: nur echte Funktionsaufrufe');

$def = array_flip(get_defined_functions()['internal']); $calls = []; $files = 0;
$skip = '#^(\.git|\.claude|node_modules|data|uploads|tools/tests|server/pelican-plugins)/#';
$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    fn($f) => !preg_match($skip, substr((string)$f, strlen($root) + 1) . ($f->isDir() ? '/' : ''))));
foreach ($it as $f) {
    if (!str_ends_with((string)$f, '.php')) continue;
    $files++;
    [$d, $c] = fn_scan((string)file_get_contents((string)$f), substr((string)$f, strlen($root) + 1));
    $def += $d;
    foreach ($c as $fn => $w) $calls[$fn] = array_merge($calls[$fn] ?? [], $w);
}
$t($files > 200, "Dateien gelesen ($files)");
$miss = array_diff_key($calls, $def);
foreach ($miss as $fn => $w) echo "     $fn() – " . implode(', ', array_slice($w, 0, 3)) . "\n";
$t(!$miss, 'jede aufgerufene Funktion gibt es');
echo $fails ? "$fails von $n fehlgeschlagen\n" : "Alle $n Tests bestanden\n";
exit($fails ? 1 : 0);
