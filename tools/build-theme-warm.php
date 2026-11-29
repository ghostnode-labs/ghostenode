<?php
/**
 * Baut assets/css/theme-warm.css (optionales Seiten-Thema „Warm“).
 *
 * Die Webseite hat viele fest eingetragene Farben (Dunkel + Cyan/Gold) in assets/css/*.css und in <style>-Blöcken der PHP-Seiten.
 * Dieses Werkzeug liest sie und erzeugt daraus – nur für :root[data-site-theme="warm"] – die passenden hellen Gegenstücke
 * in der Warm-Palette (siehe tools/theme-warm/head.css). Handgeschriebenes steht in head.css (Farben, Schrift, Bedienelemente)
 * und tail.css (Feinschliff nach der Prüfung). Neu bauen nach jeder Änderung an Farben in den Seiten:
 *     php tools/build-theme-warm.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);

// ---------- Palette ----------
const W_DARK = [20, 20, 19];      // #141413  Text
const W_LIGHT = [250, 249, 245];  // #faf9f5  Seitenhintergrund
const W_CARD = [232, 230, 220];   // #e8e6dc  Karten
const W_MID = [176, 174, 165];    // #b0aea5  Rahmen
const W_MUTED = [86, 84, 77];     // #56544d  gedämpfter Text (≥ 4,5:1 auf Hell und Karte)
// Marken-Akzente (für Flächen/Rahmen) und dunklere Textvarianten (≥ 4,5:1 auf #e8e6dc)
const W_ACC = [
    'orange' => ['brand' => [217, 119, 87],  'text' => [143, 62, 31]],
    'blue'   => ['brand' => [106, 155, 204], 'text' => [45, 90, 135]],
    'green'  => ['brand' => [120, 140, 93],  'text' => [70, 87, 47]],
    'red'    => ['brand' => [229, 115, 106], 'text' => [155, 28, 28]],
];

function rgb2hsl(array $c): array {
    [$r, $g, $b] = [$c[0] / 255, $c[1] / 255, $c[2] / 255];
    $max = max($r, $g, $b); $min = min($r, $g, $b); $l = ($max + $min) / 2; $d = $max - $min;
    if ($d < 1e-9) return [0, 0, $l];
    $s = $l > .5 ? $d / (2 - $max - $min) : $d / ($max + $min);
    if ($max === $r) $h = fmod((($g - $b) / $d), 6); elseif ($max === $g) $h = ($b - $r) / $d + 2; else $h = ($r - $g) / $d + 4;
    $h *= 60; if ($h < 0) $h += 360;
    return [$h, $s, $l];
}
function hsl2rgb(float $h, float $s, float $l): array {
    $c = (1 - abs(2 * $l - 1)) * $s; $x = $c * (1 - abs(fmod($h / 60, 2) - 1)); $m = $l - $c / 2;
    [$r, $g, $b] = match ((int)floor($h / 60) % 6) { 0 => [$c, $x, 0], 1 => [$x, $c, 0], 2 => [0, $c, $x], 3 => [0, $x, $c], 4 => [$x, 0, $c], default => [$c, 0, $x] };
    return [(int)round(($r + $m) * 255), (int)round(($g + $m) * 255), (int)round(($b + $m) * 255)];
}
function rlum(array $c): float {
    $f = fn($v) => ($v /= 255) <= .03928 ? $v / 12.92 : (($v + .055) / 1.055) ** 2.4;
    return .2126 * $f($c[0]) + .7152 * $f($c[1]) + .0722 * $f($c[2]);
}
function ratio(array $a, array $b): float { $x = rlum($a); $y = rlum($b); return (max($x, $y) + .05) / (min($x, $y) + .05); }

/** Farbe lesen: #rgb, #rrggbb, #rrggbbaa, rgb()/rgba(), white/black → [r,g,b,a] oder null */
function parse_color(string $s): ?array {
    $s = trim($s);
    if (preg_match('/^#([0-9a-f]{3,4})$/i', $s, $m)) { $h = $m[1]; $a = strlen($h) === 4 ? hexdec($h[3] . $h[3]) / 255 : 1; return [hexdec($h[0] . $h[0]), hexdec($h[1] . $h[1]), hexdec($h[2] . $h[2]), $a]; }
    if (preg_match('/^#([0-9a-f]{6})([0-9a-f]{2})?$/i', $s, $m)) return [hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2)), isset($m[2]) && $m[2] !== '' ? hexdec($m[2]) / 255 : 1];
    if (preg_match('/^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)(?:\s*[,\/]\s*([\d.]+%?))?\s*\)$/i', $s, $m)) {
        $a = 1; if (isset($m[4]) && $m[4] !== '') $a = substr($m[4], -1) === '%' ? (float)$m[4] / 100 : (float)$m[4];
        return [(int)round((float)$m[1]), (int)round((float)$m[2]), (int)round((float)$m[3]), $a];
    }
    if (strcasecmp($s, 'white') === 0) return [255, 255, 255, 1];
    if (strcasecmp($s, 'black') === 0) return [0, 0, 0, 1];
    return null;
}
function fmt(array $c, float $a): string {
    $a = max(0, min(1, $a));
    return $a >= .995 ? sprintf('#%02x%02x%02x', $c[0], $c[1], $c[2]) : sprintf('rgba(%d,%d,%d,%s)', $c[0], $c[1], $c[2], rtrim(rtrim(number_format($a, 2, '.', ''), '0'), '.'));
}
/** Farbfamilie aus Farbton */
function family(float $h): string {
    if ($h >= 160 && $h < 215) return 'orange';       // Cyan/Türkis (Hauptakzent) → Orange
    if ($h >= 20 && $h < 70) return 'blue';           // Gold/Gelb/Orange (zweiter Akzent) → Blau
    if ($h >= 70 && $h < 160) return 'green';         // Grün → Grün
    if ($h >= 340 || $h < 20) return 'red';           // Rot bleibt Rot
    if ($h >= 260 && $h < 340) return 'blue';         // Lila/Pink → Blau
    return 'keep';                                    // Blau/Indigo (z. B. Discord) bleibt Blau, nur im Text abgedunkelt
}

/** Eine Farbe ins Warm-Thema abbilden. $ctx: 'text' | 'bg' | 'shadow'. Liefert [string, istAkzentFläche] */
function map_color(array $c, string $ctx): array {
    [$r, $g, $b, $a] = $c;
    [$h, $s, $l] = rgb2hsl([$r, $g, $b]);
    $lum = rlum([$r, $g, $b]);
    $neutral = $s < .22 || $lum < .004;
    if ($ctx === 'shadow') {
        if ($neutral) return [fmt([0, 0, 0], $a * .4), false];
        $f = family($h); if ($f === 'keep') return [fmt([$r, $g, $b], $a * .5), false];
        return [fmt(W_ACC[$f]['brand'], $a * .6), false];
    }
    if ($ctx === 'text') {
        if ($neutral) {
            if ($lum > .55) return [fmt(W_DARK, max($a, .78)), false];          // helle Schrift → dunkel
            if ($lum > .08) return [fmt(W_MUTED, max($a, .85)), false];         // grau → gedämpft
            return [fmt(W_DARK, $a), false];                                    // dunkle Schrift (auf Akzentflächen) → Dunkel
        }
        $f = family($h);
        if ($f === 'keep') { $t = [$r, $g, $b]; for ($i = 0; $i < 40 && ratio($t, W_CARD) < 5; $i++) { [$hh, $ss, $ll] = rgb2hsl($t); $t = hsl2rgb($hh, $ss, max(0, $ll - .02)); } return [fmt($t, max($a, .9)), false]; }
        return [fmt(W_ACC[$f]['text'], max($a, .9)), false];
    }
    // Flächen, Rahmen, Verläufe
    $border = $ctx === 'border';
    if ($neutral) {
        global $W_OVERLAY;
        if ($r + $g + $b === 0) {
            if ($a >= .9) return [fmt(W_DARK, 1), false];                                                 // deckend schwarz → Dunkel
            if ($W_OVERLAY) return [fmt([0, 0, 0], $a * .5), false];                                       // Hintergrund hinter Dialogen bleibt abgedunkelt
            return [fmt(W_LIGHT, min(1, $a * 1.5)), false];                                                // sonst Schleier hinter Symbolen/Text → hell
        }    // reines Schwarz: Hintergrund-Abdunklung bleibt (schwächer), deckend → Dunkel
        if ($lum < .02) return [$border ? fmt(W_MID, max($a, .5)) : fmt(W_LIGHT, $a), false];           // fast schwarz → Seitenhell (Rahmen: Mittelgrau); durchscheinend bleibt „heller Schleier“
        if ($lum < .14) return [$border ? fmt(W_MID, max($a, .5)) : fmt(W_CARD, $a), false];            // dunkle Karte → Kartengrau
        if ($lum < .5) return [fmt(W_MID, $border ? max($a, .6) : $a), false];                          // mittlere Grautöne → Mittelgrau
        if ($a < .5) return [$border ? fmt(W_DARK, min(1, $a * 1.6)) : fmt([255, 255, 255], min(1, $a * 2.5)), false];   // weißer Glanz: als Fläche heller, als Rahmen dunkler Schleier
        return [fmt([255, 255, 255], $a), false];                                                      // heller Grund bleibt hell
    }
    if ($lum < .06 && $a >= .5) return [$border ? fmt(W_MID, $a) : fmt($lum < .02 ? W_LIGHT : W_CARD, $a), false];   // dunkles Marineblau usw. → Hell/Karte (Rahmen: Mittelgrau)
    if ($lum < .06) return [$border ? fmt(W_MID, max($a, .5)) : fmt(W_LIGHT, $a), false];
    $f = family($h);
    if ($f === 'keep') return [fmt([$r, $g, $b], $a), false];
    return [fmt(W_ACC[$f]['brand'], $a), $a >= .6 && $lum > .12];
}

const VAR_BRAND = [
    '--accent-cyan' => '--w-orange', '--accent-color' => '--w-orange', '--c' => '--w-orange', '--hub-accent' => '--w-orange', '--nw-accent' => '--w-orange',
    '--accent-gold' => '--w-blue', '--g' => '--w-blue', '--hub-accent2' => '--w-blue', '--accent-purple' => '--w-blue',
    '--accent-green' => '--w-green', '--accent-red' => '--w-red', '--hub-red' => '--w-red',
];

function is_text_prop(string $p): bool { return in_array($p, ['color', 'caret-color', '-webkit-text-fill-color', 'text-decoration-color', 'fill', 'stroke', 'column-rule-color'], true); }

/** Wert einer Deklaration umsetzen. Liefert [neuerWert|null, akzentFläche] */
function map_value(string $prop, string $val, string $sel = '', bool $clipText = false): array {
    global $W_OVERLAY;
    $W_OVERLAY = (bool)preg_match('/overlay|modal|backdrop|lightbox|scrim|dim\b|popup|dialog|drawer/i', $sel);
    $ctx = is_text_prop($prop) ? 'text' : (str_contains($prop, 'shadow') ? 'shadow' : (preg_match('/^(border|outline|column-rule)/', $prop) ? 'border' : 'bg'));
    if ($prop === 'text-shadow') return ['none', false];
    if ($clipText && str_starts_with($prop, 'background')) $ctx = 'text';      // Verlaufsschrift (background-clip:text): Farben wie Schrift (lesbar auf Hell)
    $saved = [];
    $v = preg_replace_callback('/url\((?:[^()"\']|"[^"]*"|\'[^\']*\')*\)/i', function ($m) use (&$saved) { $saved[] = $m[0]; return "\x01" . (count($saved) - 1) . "\x02"; }, $val);
    $accent = false; $changed = false;
    $v = preg_replace_callback('/#[0-9a-fA-F]{3,8}\b|rgba?\([^)]*\)|\b(?:white|black)\b/i', function ($m) use ($ctx, &$accent, &$changed) {
        $c = parse_color($m[0]); if (!$c) return $m[0];
        [$out, $acc] = map_color($c, $ctx); if ($acc) $accent = true; $changed = true; return $out;
    }, $v);
    if ($ctx === 'text') {   // Farbe aus Daten (Rollen-/Kalenderfarbe) als Schrift: mit Dunkel mischen, damit sie lesbar bleibt
        $v = preg_replace_callback('/var\(\s*(--(?:rc|c))\s*(?:,[^)]*)?\)/i', function ($m) use (&$changed) { $changed = true; return 'color-mix(in srgb, ' . $m[0] . ' 35%, #141413)'; }, $v);
    }
    if ($ctx === 'bg' && str_starts_with($prop, 'background') && !$clipText) {
        $v = preg_replace_callback('/var\(\s*(--[a-z-]+)\s*(,|\))/i', function ($m) use (&$accent, &$changed) {
            if (!isset(VAR_BRAND[$m[1]])) return $m[0];
            $accent = true; $changed = true; return 'var(' . VAR_BRAND[$m[1]] . $m[2];
        }, $v);
    }
    $v = preg_replace_callback("/\x01(\\d+)\x02/", fn($m) => $saved[(int)$m[1]], $v);
    return [$changed ? $v : null, $accent];
}

// ---------- CSS lesen ----------
function strip_comments(string $css): string { return preg_replace('~/\*.*?\*/~s', '', $css); }
/** Teilt $s an $sep auf oberster Ebene (Klammern/Anführungszeichen beachtet) */
function split_top(string $s, string $sep): array {
    $out = []; $cur = ''; $d = 0; $q = '';
    for ($i = 0, $n = strlen($s); $i < $n; $i++) {
        $ch = $s[$i];
        if ($q !== '') { $cur .= $ch; if ($ch === '\\' && $i + 1 < $n) { $cur .= $s[++$i]; } elseif ($ch === $q) $q = ''; continue; }
        if ($ch === '"' || $ch === "'") { $q = $ch; $cur .= $ch; continue; }
        if ($ch === '(' || $ch === '[') $d++; elseif ($ch === ')' || $ch === ']') $d--;
        if ($ch === $sep && $d === 0) { $out[] = $cur; $cur = ''; continue; }
        $cur .= $ch;
    }
    if (trim($cur) !== '') $out[] = $cur;
    return $out;
}
function parse_nodes(string $css): array {
    $nodes = []; $i = 0; $n = strlen($css);
    while ($i < $n) {
        $start = $i; $d = 0; $q = '';
        while ($i < $n) { $ch = $css[$i]; if ($q !== '') { if ($ch === '\\') $i++; elseif ($ch === $q) $q = ''; } elseif ($ch === '"' || $ch === "'") $q = $ch; elseif ($ch === '(') $d++; elseif ($ch === ')') $d--; elseif ($ch === '{' && $d <= 0) break; elseif ($ch === ';' && $d <= 0) break; $i++; }
        $prelude = trim(substr($css, $start, $i - $start));
        if ($i >= $n) break;
        if ($css[$i] === ';') { $i++; continue; }              // @import usw.
        $b = $i + 1; $depth = 1; $i++; $q = '';
        while ($i < $n && $depth > 0) { $ch = $css[$i]; if ($q !== '') { if ($ch === '\\') $i++; elseif ($ch === $q) $q = ''; } elseif ($ch === '"' || $ch === "'") $q = $ch; elseif ($ch === '{') $depth++; elseif ($ch === '}') $depth--; $i++; }
        $body = substr($css, $b, $i - $b - 1);
        if ($prelude === '') continue;
        if ($prelude[0] === '@') {
            if (preg_match('/^@(media|supports|layer|container)\b/i', $prelude)) $nodes[] = ['at' => $prelude, 'children' => parse_nodes($body)];
            continue;                                          // @keyframes, @font-face, @page … werden nicht umgesetzt
        }
        $nodes[] = ['sel' => $prelude, 'body' => $body];
    }
    return $nodes;
}

const PFX = ':root[data-site-theme="warm"]';
function prefix_selector(string $sel): ?string {
    $parts = [];
    foreach (split_top($sel, ',') as $s) {
        $s = trim($s); if ($s === '') continue;
        if (preg_match('/[\n\r]|<\?|\$|\{|\}/', $s)) return null;       // Rest von PHP-Code im Selektor → Regel auslassen
        if (preg_match('/^(?:html|:root)(?![\w-])(.*)$/s', $s, $m)) { $parts[] = PFX . $m[1]; continue; }
        $parts[] = PFX . ' ' . $s;
    }
    return $parts ? implode(', ', $parts) : null;
}
function emit_nodes(array $nodes, array &$seen, int $lvl = 0): string {
    $out = '';
    foreach ($nodes as $nd) {
        if (isset($nd['at'])) {
            $inner = emit_nodes($nd['children'], $seen, $lvl + 1);
            if ($inner !== '') $out .= $nd['at'] . " {\n" . $inner . "}\n";
            continue;
        }
        $decls = []; $accent = false; $hasColor = false; $colorImp = '';
        $clipText = (bool)preg_match('/background-clip\s*:\s*text|text-fill-color\s*:\s*transparent/i', $nd['body']);
        foreach (split_top($nd['body'], ';') as $d) {
            $pos = strpos($d, ':'); if ($pos === false) continue;
            $prop = strtolower(trim(substr($d, 0, $pos))); $val = trim(substr($d, $pos + 1));
            if ($prop === '' || str_starts_with($prop, '--')) continue;           // eigene Variablen setzt head.css
            $imp = ''; if (preg_match('/\s*!important\s*$/i', $val)) { $imp = ' !important'; $val = trim(preg_replace('/\s*!important\s*$/i', '', $val)); }
            if ($prop === 'color') { $hasColor = true; $colorImp = $imp; }
            [$nv, $acc] = map_value($prop, $val, $nd['sel'], $clipText);
            if ($acc) $accent = true;
            if ($nv !== null) $decls[$prop] = $nv . $imp;
        }
        // Akzentfläche (Orange/Blau/Grün/Rot gefüllt): Schrift darauf immer dunkel (≥ 4,5:1), egal ob vorher hell oder dunkel
        if ($accent && $hasColor) $decls['color'] = '#141413' . $colorImp;
        if ($clipText && isset($decls['background'])) { $decls['-webkit-background-clip'] = 'text'; $decls['background-clip'] = 'text'; }   // die Kurzschreibweise setzt den Zuschnitt zurück
        if (!$decls) continue;
        $sel = prefix_selector($nd['sel']); if ($sel === null) continue;
        $line = $sel . ' { ';
        foreach ($decls as $p => $v) $line .= $p . ': ' . $v . '; ';
        $line .= "}\n";
        if (isset($seen[$line])) continue; $seen[$line] = 1;
        $out .= $line;
    }
    return $out;
}

// ---------- Quellen ----------
$sources = [];
foreach (array_merge(glob($root . '/assets/css/*.css'), glob($root . '/widgets/*/widget.css')) as $f) {
    $b = str_starts_with($f, $root . '/widgets/') ? str_replace($root . '/', '', $f) : basename($f);
    if (in_array($b, ['theme-warm.css', 'tokens.css', 'components.css'], true)) continue;   // 9.4: Tokens/Bausteine kennen „Warm“ schon selbst
    $sources[$b] = strip_comments((string)file_get_contents($f));
}
$phpFiles = array_merge(glob($root . '/*.php'), glob($root . '/inc/*/*.php'));
sort($phpFiles);
foreach ($phpFiles as $f) {
    $src = (string)file_get_contents($f);
    if (!preg_match_all('~<style\b[^>]*>(.*?)</style>~is', $src, $mm)) continue;
    $css = '';
    foreach ($mm[1] as $blk) {
        if (preg_match('/\s\.\s*[\x27"]|[\x27"]\s*\.\s/', $blk)) continue;     // zusammengesetzte PHP-Strings (z. B. a11y-Block) – manuell in tail.css
        $css .= preg_replace('~<\?(?:php|=).*?\?>~s', '', $blk) . "\n";
    }
    $css = strip_comments($css);
    if (trim($css) !== '') $sources[str_replace($root . '/', '', $f)] = $css;
}
$auto = '';
$seen = [];
// Reihenfolge: gemeinsame Dateien zuerst (hud, hig …), danach Seiten – wie beim Laden
$order = ['format.css', 'hud.css', 'hub-admin.css', 'hig.css', 'masonry.css'];
uksort($sources, function ($a, $b) use ($order) { $ia = array_search($a, $order, true); $ib = array_search($b, $order, true); $ia = $ia === false ? 99 : $ia; $ib = $ib === false ? 99 : $ib; return $ia <=> $ib ?: strcmp($a, $b); });
foreach ($sources as $name => $css) {
    $e = emit_nodes(parse_nodes($css), $seen);
    if ($e !== '') $auto .= "/* ---- $name ---- */\n" . $e;
}
$head = (string)file_get_contents(__DIR__ . '/theme-warm/head.css');
$tail = (string)file_get_contents(__DIR__ . '/theme-warm/tail.css');
$out = $head . "\n/* ===== AUTO (php tools/build-theme-warm.php) – nicht von Hand ändern ===== */\n" . $auto . "/* ===== /AUTO ===== */\n\n" . $tail;
file_put_contents($root . '/assets/css/theme-warm.css', $out);
echo 'theme-warm.css: ' . strlen($out) . " Bytes, " . count($sources) . " Quellen\n";
