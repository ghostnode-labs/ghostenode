<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostBuild (pcbau.php): Teile-Daten aus BuildCores OpenDB erzeugen.
 *   php tools/build-pcteile.php --quelle=<Git-Checkout> [--ziel=<Ordner>]
 *
 * Quelle: https://github.com/buildcores/buildcores-open-db, fest auf PCT_COMMIT – der letzte Stand unter ODC-By 1.0.
 * Neuere Stände stehen unter CC BY-NC-SA 4.0 (nicht kommerziell) und werden abgelehnt.
 * Übernommen werden nur Sachangaben. Nie: Händler-Kennungen (identifiers), Bilder, Logos, Adressen.
 * Ergebnis: je Kategorie eine kompakte JSON-Datei (kurze Schlüssel, sortiert, ohne Zeitstempel = reproduzierbar), index.json mit
 * Anzahl, Herstellern und Prüfsumme je Datei, dazu der Lizenztext. Eigene Ergänzungen: inc/data/pcteile/eigene.json.
 * Ausgeliefert werden die Dateien über pcbau.php?daten=<kat> (.json ist im Webordner gesperrt).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../inc/modules/pcbau_daten.php';

function pct_fail(string $m): void { fwrite(STDERR, "Fehler: $m\n"); exit(1); }

$opt = getopt('', ['quelle:', 'ziel:']);
$src = isset($opt['quelle']) && is_string($opt['quelle']) ? rtrim($opt['quelle'], '/') : '';
$out = isset($opt['ziel']) && is_string($opt['ziel']) ? rtrim($opt['ziel'], '/') : __DIR__ . '/../assets/data/pcteile';
if ($src === '' || !is_dir($src . '/open-db')) pct_fail('Aufruf: php tools/build-pcteile.php --quelle=<Git-Checkout mit open-db/>');

// ---------- Stand prüfen ----------
$git = function (array $args) use ($src): string {
    $cmd = array_merge(['git', '-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null', '-C', $src], $args);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) pct_fail('git lässt sich nicht starten.');
    $o = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
    return proc_close($p) === 0 ? trim((string)$o) : "\0";
};
$top = $git(['rev-parse', '--show-toplevel']);
if ($top === "\0" || realpath($top) !== realpath($src)) pct_fail('Die Quelle ist kein Git-Checkout – der Stand lässt sich nicht prüfen.');
$head = $git(['rev-parse', 'HEAD']);
if ($head !== PCT_COMMIT) pct_fail('Falscher Stand ' . substr($head, 0, 12) . ' – erlaubt ist nur ' . PCT_COMMIT . ' (ODC-By 1.0; neuere Stände sind CC BY-NC-SA).');
if ($git(['status', '--porcelain', '--untracked-files=all', '--', 'open-db', 'LICENSE.txt']) !== '') pct_fail('Die Quelle wurde verändert (git status ist nicht sauber).');
$licence = (string)@file_get_contents($src . '/LICENSE.txt');
if (!str_contains($licence, 'ODC Attribution License')) pct_fail('LICENSE.txt ist nicht die ODC-By.');

// ---------- Normalisieren ----------
/** Zahl im sinnvollen Bereich, sonst null (= unbekannt) */
function pct_num($v, float $min, float $max) {
    if (!is_int($v) && !is_float($v)) return null;
    if ($v < $min || $v > $max) return null;
    return floor($v) == $v ? (int)$v : round((float)$v, 2);
}
/** Text ohne Steuerzeichen, gekürzt */
function pct_str($v, int $len = 120): ?string {
    if (!is_string($v)) return null;
    $v = trim((string)preg_replace('/[\p{C}\s]+/u', ' ', mb_scrub($v)));
    return $v === '' ? null : mb_substr($v, 0, $len);
}
function pct_list($v): array { return is_array($v) ? $v : []; }
function pct_get(array $j, string $path) {
    foreach (explode('.', $path) as $k) { if (!is_array($j) || !array_key_exists($k, $j)) return null; $j = $j[$k]; }
    return $j;
}
function pct_bool($v): ?int { return is_bool($v) ? (int)$v : null; }

function pct_common(array $j): array {
    $col = [];
    foreach (pct_list($j['color'] ?? pct_get($j, 'metadata.color')) as $c) if ($c = pct_str($c, 20)) $col[$c] = strtoupper($c);
    $light = array_merge(pct_list($j['lighting'] ?? null), [$j['led'] ?? null]);
    $rgb = !empty($j['rgb']) || (bool)preg_match('/\bA?RGB\b/i', (string)pct_get($j, 'metadata.name'));
    foreach ($light as $l) if (is_string($l) && preg_match('/rgb|multicolor/i', $l)) $rgb = true;
    if (in_array('RGB', $col, true)) $rgb = true;
    $col = array_values(array_diff($col, ['RGB']));
    sort($col);
    return ['n' => pct_str(pct_get($j, 'metadata.name'), 160), 'h' => pct_str(pct_get($j, 'metadata.manufacturer'), 60),
            'y' => pct_num(pct_get($j, 'metadata.releaseYear'), 1995, 2027), 'f' => $col ? implode(',', array_slice($col, 0, 4)) : null, 'r' => $rgb ? 1 : null];
}

/** „2242/2260/2280“, „2242-2260“, „2580-25110“ → Liste der Längen in mm (22x42 → 42) */
function pct_m2_sizes($s): array {
    if (!is_string($s)) return [];
    $known = [30, 42, 60, 80, 110];
    $len = fn(string $c): int => (int)substr($c, 2);
    $out = [];
    if (preg_match_all('/(?<!\d)(2[25](?:30|42|60|80|110))(?:\s*-\s*(2[25](?:30|42|60|80|110)))?(?!\d)/', $s, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) {
            $a = $len($x[1]);
            if (isset($x[2]) && substr($x[1], 0, 2) === substr($x[2], 0, 2)) { foreach ($known as $k) if ($k >= $a && $k <= $len($x[2])) $out[$k] = $k; }
            else { $out[$a] = $a; if (isset($x[2])) $out[$len($x[2])] = $len($x[2]); }
        }
    }
    sort($out);
    return array_values($out);
}

function pct_map(string $cat, array $j): ?array {
    $x = pct_common($j);
    if ($x['n'] === null) return null;
    switch ($cat) {
        case 'cpu':
            $ig = pct_str(pct_get($j, 'specifications.integratedGraphics.model'), 60);
            $types = [];
            foreach (pct_list(pct_get($j, 'specifications.memory.types')) as $t) if (preg_match('/^DDR\d$/', (string)$t)) $types[] = $t;
            $x += ['s' => pct_str($j['socket'] ?? null, 20), 'ma' => pct_str($j['microarchitecture'] ?? null, 30),
                'co' => pct_num(pct_get($j, 'cores.total'), 1, 256), 'th' => pct_num(pct_get($j, 'cores.threads'), 1, 512),
                'bt' => pct_num(pct_get($j, 'clocks.performance.boost'), 0.5, 8),
                'tdp' => pct_num(pct_get($j, 'specifications.tdp'), 5, 500), 'ppt' => pct_num(pct_get($j, 'specifications.ppt'), 5, 600),
                'ig' => $ig === null ? null : (strcasecmp($ig, 'none') === 0 ? '' : $ig), 'rt' => $types ?: null,
                'rm' => pct_num(pct_get($j, 'specifications.memory.maxSupport'), 1, 4096),
                'k' => pct_bool(pct_get($j, 'specifications.includesCooler'))];
            break;
        case 'mb':
            $m2 = null;
            if (!empty($j['m2_slots']) && is_array($j['m2_slots'])) {
                $m2 = [];
                foreach ($j['m2_slots'] as $s) {
                    $key = strtoupper((string)($s['key'] ?? 'M'));
                    if ($key === 'E' || $key === 'A') continue;   // WLAN-Steckplatz
                    $if = (string)($s['interface'] ?? '');
                    $m2[] = [pct_m2_sizes($s['size'] ?? null), preg_match('/PCIe\s*(\d)/i', $if, $mm) ? (int)$mm[1] : 0, stripos($if, 'sata') !== false ? 1 : 0];
                }
            }
            $pwr = null;
            foreach (pct_list(pct_get($j, 'power_connectors.cpu_power')) as $p) if (preg_match('/^\s*([468])\s*-?\s*pin/i', (string)$p, $mm)) $pwr[] = (int)$mm[1];
            $s3 = pct_num(pct_get($j, 'storage_devices.sata_3_gb_s'), 0, 24); $s6 = pct_num(pct_get($j, 'storage_devices.sata_6_gb_s'), 0, 24);
            $w = pct_str($j['wireless_networking'] ?? null, 40);
            $x += ['s' => pct_str($j['socket'] ?? null, 30), 'ff' => pct_str($j['form_factor'] ?? null, 20), 'cs' => pct_str($j['chipset'] ?? null, 30),
                'rt' => preg_match('/^DDR\d$/', (string)pct_get($j, 'memory.ram_type')) ? pct_get($j, 'memory.ram_type') : null,
                'sl' => pct_num(pct_get($j, 'memory.slots'), 1, 32), 'rm' => pct_num(pct_get($j, 'memory.max'), 1, 8192),
                'm2' => $m2, 'sa' => (int)$s6 + (int)$s3 ?: null,   // 0 steht in der Quelle auch für „nicht erfasst“ 'cp' => $pwr,
                'wl' => $w === null ? null : (strcasecmp($w, 'none') === 0 ? '' : $w)];
            break;
        case 'ram':
            $rt = (string)($j['ram_type'] ?? '');
            $ff = (string)($j['form_factor'] ?? '');
            $q = pct_num(pct_get($j, 'modules.quantity'), 1, 16); $m = pct_num(pct_get($j, 'modules.capacity_gb'), 1, 512);
            $x += ['rt' => preg_match('/^DDR\d$/', $rt) ? $rt : null, 'gb' => $q && $m ? $q * $m : pct_num($j['capacity'] ?? null, 1, 1024), 'q' => $q, 'm' => $m,
                'sp' => pct_num($j['speed'] ?? null, 200, 12000), 'cl' => pct_num($j['cas_latency'] ?? null, 2, 100),
                'so' => $ff === '' ? null : (stripos($ff, 'SO-DIMM') !== false ? 1 : 0),
                'ecc' => ($j['ecc'] ?? '') === 'ECC' ? 1 : (($j['ecc'] ?? '') === 'Non-ECC' ? 0 : null),
                'reg' => ($j['registered'] ?? '') === 'Registered' ? 1 : (($j['registered'] ?? '') === 'Unbuffered' ? 0 : null),
                'ht' => pct_num($j['height'] ?? null, 20, 80)];
            break;
        case 'gpu':
            $sum = function (array $keys) use ($j) { $n = null; foreach ($keys as $k) { $v = pct_num(pct_get($j, 'video_outputs.' . $k), 0, 8); if ($v !== null) $n = (int)$n + $v; } return $n; };
            $pc = fn(string $k) => pct_num(pct_get($j, 'power_connectors.' . $k), 0, 6);
            $pw = [$pc('pcie_6_pin'), $pc('pcie_8_pin'), $pc('pcie_12VHPWR'), $pc('pcie_12V_2x6')];
            $x += ['cs' => pct_str($j['chipset'] ?? null, 40), 'len' => pct_num($j['length'] ?? null, 50, 500),
                'sw' => pct_num($j['total_slot_width'] ?? null, 1, 6), 'ew' => pct_num($j['case_expansion_slot_width'] ?? null, 1, 6),
                'tdp' => pct_num($j['tdp'] ?? null, 5, 900), 'gb' => pct_num($j['memory'] ?? null, 1, 128),
                'pc' => in_array(null, $pw, true) ? null : $pw,
                'o' => array_filter(['hdmi' => $sum(['hdmi_2_0', 'hdmi_2_0a', 'hdmi_2_0b', 'hdmi_2_1', 'hdmi_2_1a', 'hdmi_2_1b', 'hdmi_2_2']),
                    'dp' => $sum(['displayport_1_4a', 'displayport_2_1', 'displayport_2_1a', 'displayport_2_1_b']),
                    'dvi' => $sum(['dvi_d']), 'vga' => $sum(['vga']), 'usbc' => $sum(['usb_c'])]) ?: null];
            break;
        case 'ssd':
            $x += ['gb' => pct_num($j['capacity'] ?? null, 1, 100000), 'st' => pct_str($j['storage_type'] ?? null, 8),
                'ff' => pct_str($j['form_factor'] ?? null, 16), 'if' => pct_str($j['interface'] ?? null, 24)];
            break;
        case 'psu':
            $pc = fn(string $k) => pct_num(pct_get($j, 'connectors.' . $k), 0, 24);
            $ff = pct_str($j['form_factor'] ?? null, 12);
            $x += ['w' => pct_num($j['wattage'] ?? null, 50, 3000), 'ff' => $ff === 'ATX/EPS' ? 'ATX' : $ff, 'len' => pct_num($j['length'] ?? null, 50, 300),
                'ef' => pct_str($j['efficiency_rating'] ?? null, 20), 'md' => pct_str($j['modular'] ?? null, 16),
                'eps' => $pc('eps_8_pin'), 'p8' => $pc('pcie_6_plus_2_pin'), 'hp' => $pc('pcie_12vhpwr'), 'sa' => $pc('sata')];
            // Ein Netzteil ohne CPU-Stecker gibt es praktisch nicht: dann sind die Stecker in der Quelle nicht erfasst → unbekannt
            if (!$x['eps']) { $x['eps'] = null; if (!$x['p8'] && !$x['hp']) { $x['p8'] = null; $x['hp'] = null; $x['sa'] = $x['sa'] ?: null; } }
            break;
        case 'case':
            $mbs = [];
            foreach (pct_list($j['supported_motherboard_form_factors'] ?? null) as $f) if ($f = pct_str($f, 20)) $mbs[] = $f;
            $pf = [];
            foreach (pct_list($j['supported_power_supply_form_factors'] ?? null) as $f) if ($f = pct_str($f, 12)) $pf[] = $f;
            $x += ['ff' => pct_str($j['form_factor'] ?? null, 30), 'mb' => $mbs ?: null,
                'gl' => pct_num($j['max_video_card_length'] ?? null, 100, 700), 'ch' => pct_num($j['max_cpu_cooler_height'] ?? null, 30, 250),
                'pf' => $pf ?: null, 'pl' => pct_num($j['max_psu_length'] ?? null, 80, 450), 'sl' => pct_num($j['expansion_slots'] ?? null, 1, 12),
                'b2' => pct_num($j['internal_2_5_bays'] ?? null, 0, 24), 'b3' => pct_num($j['internal_3_5_bays'] ?? null, 0, 24),
                'ps' => preg_match('/^\s*(\d{2,4})\s*W/i', (string)($j['power_supply'] ?? ''), $m) ? (int)$m[1] : null,
                'sp' => pct_str($j['side_panel'] ?? null, 24)];
            break;
        case 'cooler':
            $socks = [];
            foreach (pct_list($j['cpu_sockets'] ?? null) as $s) if ($s = pct_str($s, 20)) $socks[] = $s;
            $w = pct_bool($j['water_cooled'] ?? null);
            $rad = pct_num($j['radiator_size'] ?? null, 80, 480);
            if ($w === 0 && $rad !== null) $w = null;   // „Luftkühler“ mit Radiator: widersprüchlich → unbekannt
            $x += ['s' => $socks ?: null, 'w' => $w, 'ht' => pct_num($j['height'] ?? null, 20, 200), 'rad' => $w === 1 ? $rad : null, 'fl' => pct_bool($j['fanless'] ?? null)];
            break;
        case 'fan':
            $x += ['sz' => pct_num($j['size'] ?? null, 40, 420), 'q' => pct_num($j['quantity'] ?? null, 1, 12), 'pwm' => pct_bool($j['pwm'] ?? null), 'cn' => pct_str($j['connector'] ?? null, 40)];
            break;
        case 'monitor':
            $con = is_string($j['connectors'] ?? null) ? $j['connectors'] : null;
            $o = null;
            if ($con !== null) {
                $o = [];
                foreach (['hdmi' => '/HDMI/i', 'dp' => '/Display\s*Port|\bDP\b/i', 'usbc' => '/Type-?C|USB-?C/i', 'dvi' => '/\bDVI/i', 'vga' => '/VGA|D-?Sub/i'] as $k => $re) if (preg_match($re, $con)) $o[] = $k;
            }
            $x += ['in' => pct_num($j['screen_size'] ?? null, 5, 100), 'rx' => pct_num(pct_get($j, 'resolution.horizontalRes'), 320, 16000),
                'ry' => pct_num(pct_get($j, 'resolution.verticalRes'), 200, 9000), 'hz' => pct_num($j['refresh_rate'] ?? null, 20, 1000),
                'pa' => pct_str($j['panel_type'] ?? null, 16), 'o' => $o ?: null];
            break;
        case 'keyboard':
            $x += ['sz' => pct_str($j['size'] ?? null, 16), 'sw' => pct_str($j['switch_type'] ?? null, 16), 'cn' => pct_cn($j['connectivity'] ?? null)];
            break;
        case 'mouse':
            $x += ['cn' => pct_cn($j['connectivity'] ?? null), 'dpi' => pct_num($j['max_dpi'] ?? null, 100, 100000), 'wg' => pct_num($j['weight'] ?? null, 20, 400)];
            break;
        case 'headset':
            $x += ['cn' => pct_cn($j['connection_types'] ?? null), 'mi' => pct_bool($j['has_microphone'] ?? null)];
            break;
        case 'mic':
            $x += ['cn' => pct_cn($j['connectivity_type'] ?? null)];
            break;
        case 'webcam':
            $x += ['cn' => pct_cn($j['connectivity_type'] ?? null), 're' => pct_str($j['resolution'] ?? null, 8)];
            break;
    }
    return $x;
}
function pct_cn($v): ?string {
    $o = [];
    foreach (is_string($v) ? [$v] : pct_list($v) as $c) if ($c = pct_str($c, 24)) $o[$c] = $c;
    return $o ? implode(', ', array_slice($o, 0, 4)) : null;
}

// ---------- Einlesen ----------
$rows = [];
foreach (PCT_KATS as $cat => [$dir]) {
    $rows[$cat] = [];
    $files = glob($src . '/open-db/' . $dir . '/*.json') ?: [];
    sort($files, SORT_STRING);
    foreach ($files as $f) {
        if (is_link($f)) pct_fail('Verknüpfung in den Quelldaten: ' . basename($f));
        $j = json_decode((string)file_get_contents($f), true, 32);
        if (!is_array($j)) { fwrite(STDERR, "Übersprungen (kein JSON): $dir/" . basename($f) . "\n"); continue; }
        $uuid = basename($f, '.json');
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f-]{27}$/', $uuid)) continue;
        $x = pct_map($cat, $j);
        if ($x === null) continue;
        $rows[$cat][] = ['i' => substr(str_replace('-', '', $uuid), 0, 12)] + $x;
    }
}
// Eigene Ergänzungen (nur Fakten vom Hersteller, mit Quelle)
$own = json_decode((string)@file_get_contents(__DIR__ . '/../inc/data/pcteile/eigene.json'), true);
foreach ((array)($own['teile'] ?? []) as $t) {
    $cat = (string)($t['kat'] ?? '');
    if (!isset(PCT_KATS[$cat]) || empty($t['quelle']) || !is_array($t['daten'] ?? null)) pct_fail('eigene.json: jeder Eintrag braucht kat, quelle, daten.');
    $d = $t['daten'];
    if (!preg_match('/^e[0-9a-z-]{3,30}$/', (string)($d['i'] ?? '')) || empty($d['n'])) pct_fail('eigene.json: daten.i (beginnt mit „e“) und daten.n sind Pflicht.');
    $rows[$cat][] = $d;
}

// Hersteller-Schreibweisen vereinheitlichen (häufigste gewinnt)
$spell = [];
foreach ($rows as $list) foreach ($list as $x) if (isset($x['h'])) { $k = mb_strtolower($x['h']); $spell[$k][$x['h']] = ($spell[$k][$x['h']] ?? 0) + 1; }
$canon = [];
foreach ($spell as $k => $v) { ksort($v); arsort($v); $canon[$k] = (string)array_key_first($v); }

// ---------- Schreiben ----------
if (!is_dir($out) && !mkdir($out, 0755, true)) pct_fail('Ziel lässt sich nicht anlegen.');
$index = ['v' => 1, 'quelle' => 'BuildCores OpenDB', 'commit' => PCT_COMMIT, 'lizenz' => 'ODC-By-1.0', 'kat' => []];

foreach ($rows as $cat => $list) {
    $makers = []; $ids = [];   // Kennungen sind je Kategorie eindeutig (die Quelle vergibt einzelne doppelt über Kategorien)
    foreach ($list as &$x) {
        if (isset($x['h'])) { $x['h'] = $canon[mb_strtolower($x['h'])]; $makers[$x['h']] = ($makers[$x['h']] ?? 0) + 1; }
        $x = array_filter($x, fn($v) => $v !== null);
        if (isset($ids[$x['i']])) pct_fail('Kennung doppelt: ' . $x['i']);
        $ids[$x['i']] = true;
    }
    unset($x);
    usort($list, fn($a, $b) => [mb_strtolower($a['h'] ?? "\u{FFFF}"), mb_strtolower($a['n']), $a['i']] <=> [mb_strtolower($b['h'] ?? "\u{FFFF}"), mb_strtolower($b['n']), $b['i']]);
    $body = '';
    foreach ($list as $x) $body .= ($body === '' ? '' : ",\n") . json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $body = '{"kat":"' . $cat . '","teile":[' . "\n" . $body . "\n]}\n";
    if (file_put_contents($out . '/' . $cat . '.json', $body) === false) pct_fail('Schreiben fehlgeschlagen.');
    ksort($makers, SORT_STRING | SORT_FLAG_CASE);
    $index['kat'][$cat] = ['anzahl' => count($list), 'stempel' => substr(hash('sha256', $body), 0, 12), 'hersteller' => $makers ?: new stdClass()];
    printf("%-9s %5d Teile, %7d KB, gzip %4d KB\n", $cat, count($list), strlen($body) / 1024, strlen((string)gzencode($body, 9)) / 1024);
}
file_put_contents($out . '/index.json', json_encode($index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
file_put_contents($out . '/LICENSE.txt', $licence);
echo "Fertig: $out\n";
