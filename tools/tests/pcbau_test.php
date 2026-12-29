<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostBuild (pcbau.php): Generator und Teile-Daten, Prüflogik (über Node), Server-Speicherung, Teilen, Rechte, Auskunft und Löschen.
 *   php tools/tests/pcbau_test.php                  (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/pcbau_test.php  (lokales Test-MySQL/MariaDB)
 * Reproduzierbarkeit gegen die Quelle nur, wenn PCTEILE_QUELLE auf einen Checkout des festen Stands zeigt.
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmp = sys_get_temp_dir() . '/gnpc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/pcbau.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/pcbau_daten.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function sh(array $cmd, ?string &$out = null): int {
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return proc_close($p);
}

// ---------- Generator: falscher Stand wird abgelehnt ----------
$gen = $root . '/tools/build-pcteile.php';
mkdir($tmp . '/fremd/open-db/CPU', 0700, true);
file_put_contents($tmp . '/fremd/LICENSE.txt', "ODC Attribution License\n");
file_put_contents($tmp . '/fremd/open-db/CPU/00000000-0000-4000-8000-000000000001.json', '{"metadata":{"name":"X"}}');
$rc = sh([PHP_BINARY, $gen, '--quelle=' . $tmp . '/fremd', '--ziel=' . $tmp . '/aus'], $o);
t($rc !== 0 && str_contains($o, 'kein Git-Checkout') && !is_dir($tmp . '/aus'), 'Generator: Ordner ohne Git wird abgelehnt');
$g = ['git', '-C', $tmp . '/fremd', '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null'];
sh(['git', 'init', '-q', $tmp . '/fremd']); sh(array_merge($g, ['add', '-A'])); sh(array_merge($g, ['commit', '-qm', 'neuer Stand']));
$rc = sh([PHP_BINARY, $gen, '--quelle=' . $tmp . '/fremd', '--ziel=' . $tmp . '/aus'], $o);
t($rc !== 0 && str_contains($o, 'Falscher Stand') && !is_dir($tmp . '/aus'), 'Generator: falscher Commit wird abgelehnt');
t(PCT_COMMIT === 'ef7e601b78875a931a4ad9fa1ccce7000f3e5ecf', 'Fester Stand ist der letzte unter ODC-By');

// ---------- Teile-Daten ----------
$index = json_decode((string)file_get_contents(PCT_DIR . '/index.json'), true);
t(($index['commit'] ?? '') === PCT_COMMIT && array_keys($index['kat']) === array_keys(PCT_KATS), 'index.json: Stand und alle Kategorien');
t(str_contains((string)file_get_contents(PCT_DIR . '/LICENSE.txt'), 'ODC Attribution License'), 'Lizenztext liegt neben den Daten');
$erlaubt = array_flip(explode(' ', 'i n h y f r s ma co th bt tdp ppt ig rt rm k ff cs sl m2 sa cp wl gb q m sp cl so ecc reg ht len sw ew pc o st if w ef md eps p8 hp mb gl ch pf pl b2 b3 ps rad fl sz pwm cn in rx ry hz pa dpi wg mi re'));
$big = []; $stale = []; $bad = []; $sum = 0; $dupl = [];
foreach (PCT_KATS as $k => $_) {
    $raw = (string)file_get_contents(PCT_DIR . "/$k.json");
    if (strlen((string)gzencode($raw, 9)) >= 400 * 1024) $big[] = $k;
    if (substr(hash('sha256', $raw), 0, 12) !== ($index['kat'][$k]['stempel'] ?? '')) $stale[] = $k;
    if (preg_match('~retailer|source_product_id|amazon|newegg|identifiers|https?://|"upc"|"ean"~i', $raw, $m)) {
        // Produktnamen dürfen Händlermarken enthalten (z. B. Amazon Basics) – Kennungen und Adressen nie
        if (!in_array(strtolower($m[0]), ['amazon', 'newegg'], true)) $bad[] = "$k: $m[0]";
    }
    $d = json_decode($raw, true); $ids = [];
    foreach ($d['teile'] as $x) {
        $sum++;
        if (array_diff_key($x, $erlaubt)) $bad[] = "$k: " . implode(',', array_keys(array_diff_key($x, $erlaubt)));
        if (isset($ids[$x['i']])) $dupl[] = $x['i']; $ids[$x['i']] = 1;
        if (isset($x['y']) && ($x['y'] < 1995 || $x['y'] > 2027)) $bad[] = "$k: Jahr " . $x['y'];
        foreach (['ch', 'gl', 'ht', 'len', 'w'] as $f) if (isset($x[$f]) && $k !== 'cooler' && $x[$f] === 0) $bad[] = "$k: 0 bei $f";
        if (isset($x['rad']) && ($x['w'] ?? null) !== 1) $bad[] = "$k: Radiator ohne Wasserkühlung";
    }
    if (count($d['teile']) !== $index['kat'][$k]['anzahl']) $stale[] = "$k (Anzahl)";
}
t(!$big, 'jede Datei gzip unter 400 KB ' . implode(' ', $big));
t(!$stale, 'Stempel und Anzahl passen zu den Dateien ' . implode(' ', $stale));
t(!$bad, 'nur erlaubte Felder, keine Händler-Kennungen/Adressen, keine unsinnigen Werte ' . implode(' | ', array_slice($bad, 0, 5)));
t(!$dupl && $sum > 30000, "Kennungen je Kategorie eindeutig, $sum Teile");

$quelle = (string)getenv('PCTEILE_QUELLE');
if ($quelle !== '') {
    $rc = sh([PHP_BINARY, $gen, '--quelle=' . $quelle, '--ziel=' . $tmp . '/neu'], $o);
    $diff = [];
    foreach (array_merge(array_keys(PCT_KATS), ['index']) as $k) if (@file_get_contents($tmp . "/neu/$k.json") !== file_get_contents(PCT_DIR . "/$k.json")) $diff[] = $k;
    t($rc === 0 && !$diff, 'reproduzierbar: neuer Lauf ergibt dieselben Dateien ' . implode(' ', $diff));
} else echo "--   Reproduzierbarkeit übersprungen (PCTEILE_QUELLE nicht gesetzt)\n";

// ---------- Prüflogik (dieselbe Datei wie im Browser) ----------
$rc = sh(['node', $root . '/tools/tests/pcbau_check_test.js'], $o);
if (preg_match_all('/^FAIL .*$/m', $o, $m)) echo implode("\n", $m[0]) . "\n";
preg_match('/(\d+) Prüfungen, (\d+) fehlgeschlagen/', $o, $m);
t($rc === 0 && ($m[2] ?? '') === '0', 'Prüfregeln (Node): ' . ($m[0] ?? trim(substr($o, -300))));

// ---------- Aufräumen ----------
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $f) $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
echo "\n$n Prüfungen, $fails fehlgeschlagen\n";
exit($fails ? 1 : 0);
