<?php
/**
 * 9.4 Design-System: gemeinsame Design-Tokens für Webseite und VRC Nexus.
 * Quelle: assets/design/tokens.json (identisch im App-Repo unter apps/vrc-nexus/renderer/design/tokens.json).
 * Daraus erzeugt tools/build-tokens.php die CSS-Variablen in assets/css/tokens.css (--gn-*).
 * Kontrast nach WCAG 2.x (relative Leuchtdichte) – eigene Umsetzung der veröffentlichten Formel.
 * Ohne Datenbank, ohne Sitzung: auch von Tests und Werkzeugen nutzbar.
 */

const DESIGN_TOKENS_FILE = __DIR__ . '/../../assets/design/tokens.json';
const DESIGN_TOKENS_CSS = __DIR__ . '/../../assets/css/tokens.css';
const DESIGN_COMPONENTS_CSS = __DIR__ . '/../../assets/css/components.css';

/** Tokens laden (wirft bei kaputter Datei) */
function design_tokens(?string $file = null): array {
    $raw = (string)@file_get_contents($file ?? DESIGN_TOKENS_FILE);
    $t = json_decode($raw, true);
    if (!is_array($t) || !isset($t['themes']) || !is_array($t['themes'])) throw new RuntimeException('tokens.json fehlt oder ist ungültig.');
    return $t;
}

/** #rgb / #rrggbb → [r, g, b] oder null (rgba() u. a. → null) */
function design_hex(string $c): ?array {
    if (!preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', trim($c), $m)) return null;
    $h = $m[1];
    if (strlen($h) === 3) $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
    return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
}

/** Kontrastverhältnis zweier Hex-Farben (1 … 21) */
function design_contrast(string $a, string $b): float {
    $l = static function (array $c): float {
        $f = static function (int $v): float { $s = $v / 255; return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4; };
        return 0.2126 * $f($c[0]) + 0.7152 * $f($c[1]) + 0.0722 * $f($c[2]);
    };
    $x = design_hex($a); $y = design_hex($b);
    if (!$x || !$y) return 0.0;
    $la = $l($x); $lb = $l($y);
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

/** Alle Kontrast-Paare je Thema prüfen: [[theme, fg, bg, ratio, ok], …] */
function design_contrast_report(array $t): array {
    $min = (float)($t['contrast']['min'] ?? 4.5);
    $out = [];
    foreach ($t['themes'] as $name => $th) {
        foreach ((array)($t['contrast']['pairs'] ?? []) as [$fg, $bg]) {
            $a = (string)($th['color'][$fg] ?? ''); $b = (string)($th['color'][$bg] ?? '');
            $r = design_contrast($a, $b);
            $out[] = [$name, $fg, $bg, round($r, 2), $r >= $min];
        }
    }
    return $out;
}

/** CSS-Text der Tokens für ein Ziel ('website' oder 'app'). Gleiches Format wie scripts/build-tokens.js im App-Repo. */
function design_tokens_css(array $t, string $target, string $sha, string $src, string $tool): string {
    $sel = (array)($t['targets'][$target] ?? []);
    if (!$sel) throw new RuntimeException('Unbekanntes Ziel: ' . $target);
    $L = [];
    $L[] = '/* GhostNode Design-Tokens ' . $t['version'] . ' – ERZEUGT aus ' . $src . ' mit ' . $tool . ', nicht von Hand ändern.';
    $L[] = ' * Quelle sha256:' . $sha . ' · Ziel: ' . $target . ' */';
    $L[] = ':root {';
    $L[] = '    --gn-font-mono: ' . $t['font']['mono'] . ';';
    foreach ($t['text'] as $k => $v) $L[] = '    --gn-text-' . $k . ': ' . $v . ';';
    foreach ($t['space'] as $k => $v) $L[] = '    --gn-space-' . $k . ': ' . $v . ';';
    foreach ($t['radius'] as $k => $v) $L[] = '    --gn-radius-' . $k . ': ' . $v . ';';
    $L[] = '    --gn-hit: ' . $t['hit']['desktop'] . ';';
    $L[] = '    --gn-hit-touch: ' . $t['hit']['touch'] . ';';
    $L[] = '    --gn-focus-width: ' . $t['focus']['width'] . ';';
    $L[] = '    --gn-focus-offset: ' . $t['focus']['offset'] . ';';
    foreach (['fast', 'base', 'slow'] as $k) $L[] = '    --gn-dur-' . $k . ': ' . $t['motion'][$k] . ';';
    $L[] = '    --gn-ease: ' . $t['motion']['ease'] . ';';
    $L[] = '}';
    foreach ($t['themes'] as $name => $th) {
        if (!isset($sel[$name])) continue;
        $L[] = '/* Thema ' . $name . ' – ' . $th['label'] . ' */';
        $L[] = $sel[$name] . ' {';
        $L[] = '    --gn-scheme: ' . $th['scheme'] . ';';
        foreach ($th['color'] as $k => $v) {
            $L[] = '    --gn-' . $k . ': ' . $v . ';';
            $rgb = design_hex($v);
            if ($rgb) $L[] = '    --gn-' . $k . '-rgb: ' . implode(', ', $rgb) . ';';
        }
        $L[] = '    --gn-font-heading: ' . $th['font']['heading'] . ';';
        $L[] = '    --gn-font-body: ' . $th['font']['body'] . ';';
        $L[] = '}';
    }
    $L[] = '@media (pointer: coarse) {';
    $L[] = '    :root { --gn-hit: ' . $t['hit']['touch'] . '; }';
    $L[] = '}';
    $L[] = '@media (prefers-reduced-motion: reduce) {';
    $L[] = '    :root { --gn-dur-fast: 0.01ms; --gn-dur-base: 0.01ms; --gn-dur-slow: 0.01ms; }';
    $L[] = '}';
    return implode("\n", $L) . "\n";
}

/** Erwarteter Inhalt von assets/css/tokens.css (für Werkzeug und Test) */
function design_tokens_css_expected(): string {
    $raw = (string)file_get_contents(DESIGN_TOKENS_FILE);
    return design_tokens_css(design_tokens(), 'website', hash('sha256', $raw), 'assets/design/tokens.json', 'php tools/build-tokens.php');
}
