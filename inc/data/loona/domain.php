<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Persönliche Seite unter eigener Domain („ghostnode loona domain <domain> an“, Modul server/module/91-loona.sh).
 * Nur über den nginx-Block dieser Domain erreichbar: er setzt GN_LOONA_DOMAIN und dazu GN_LOONA_SEITE oder GN_LOONA_DATEI.
 * Immer reine Leseansicht als Gast: keine Sitzung, kein Login, keine Bearbeitung. Nichts, was hier ausgeliefert wird, darf auf das
 * Projekt, das Repo oder ein Konto hinweisen – auch keine Kommentare, Fehlerseiten oder Kopfzeilen (Test: tools/tests/loona_test.php).
 * Sicherheits-Kopfzeilen (CSP, HSTS …) setzt allein nginx.
 */

/** Einzige Antwort für „gibt es (noch) nicht“ und jeden Fehler – gleich wie im nginx-Block (LO_LEER) */
const LOONA_LEER = '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><meta name="color-scheme" content="light dark"><title>Nichts gefunden</title></head><body><p>Hier ist noch nichts.</p></body></html>';

/** Kurzname unter /a/ => [Datei, Inhaltstyp] */
const LOONA_DATEIEN = [
    'grund'  => ['assets/css/hig.css', 'text/css; charset=utf-8'],
    'stil'   => ['inc/data/loona/dateien/loona.css', 'text/css; charset=utf-8'],
    'skript' => ['inc/data/loona/dateien/loona.js', 'text/javascript; charset=utf-8'],
    'bild'   => ['assets/img/pages/loona.svg', 'image/svg+xml'],
];

function loona_domain_leer(int $code): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo LOONA_LEER;
    $GLOBALS['__loona_fertig'] = true;
}

/** Kommentare entfernen (samt Lizenzkopf; der bleibt in der Quelldatei) */
function loona_ohne_kommentare(string $text, string $art): string {
    if ($art === 'svg') return (string)preg_replace('/<!--.*?-->/s', '', $text);
    $text = (string)preg_replace('#/\*.*?\*/#s', '', $text);
    if ($art === 'js') $text = (string)preg_replace('#^\s*//.*$#m', '', $text);
    return trim((string)preg_replace('/\n\s*\n+/', "\n", $text)) . "\n";
}

/** Grund-Stilvorlage für die eigene Domain: nur Regeln ohne Klassen/IDs (die der übrigen Webseite gibt es hier nicht), neutrale Variablennamen */
function loona_grund_css(string $css): string {
    $aus = '';
    $n = strlen($css);
    for ($i = 0; $i < $n;) {
        $auf = strpos($css, '{', $i);
        if ($auf === false) break;
        $kopf = trim(substr($css, $i, $auf - $i));
        for ($j = $auf + 1, $tiefe = 1; $j < $n && $tiefe > 0; $j++) $tiefe += $css[$j] === '{' ? 1 : ($css[$j] === '}' ? -1 : 0);
        $inhalt = substr($css, $auf + 1, $j - $auf - 2);
        $i = $j;
        if (str_starts_with($kopf, '@')) {
            $innen = loona_grund_css($inhalt);
            if ($innen !== '') $aus .= $kopf . " {\n" . $innen . "}\n";
            continue;
        }
        $teile = [''];
        for ($k = 0, $t = 0, $l = strlen($kopf); $k < $l; $k++) {
            $z = $kopf[$k];
            $t += $z === '(' ? 1 : ($z === ')' ? -1 : 0);
            if ($z === ',' && $t === 0) $teile[] = '';
            else $teile[count($teile) - 1] .= $z;
        }
        $teile = array_filter(array_map('trim', $teile), static fn($s) => $s !== '' && !preg_match('/[.#][A-Za-z_-]/', (string)preg_replace('/\[[^\]]*\]/', '', $s)));
        if ($teile) $aus .= implode(', ', $teile) . ' {' . $inhalt . "}\n";
    }
    return str_replace(["var(--gn-hit)", "--gn-"], ["28px", "--g-"], $aus);
}

function loona_domain_datei(string $name): void {
    [$pfad, $typ] = LOONA_DATEIEN[$name];
    $roh = (string)file_get_contents(APP_ROOT . '/' . $pfad);
    $art = pathinfo($pfad, PATHINFO_EXTENSION);
    $text = loona_ohne_kommentare($roh, $art);
    if ($name === 'grund') $text = loona_grund_css($text);
    header('Content-Type: ' . $typ);
    header('Cache-Control: public, max-age=86400');
    echo $text;
    $GLOBALS['__loona_fertig'] = true;
}

/** Bild unter /a/b-<name>.webp: nur Namen aus LOONA_BILDER */
function loona_domain_bild(string $name): void {
    header('Content-Type: image/webp');
    header('Cache-Control: public, max-age=86400');
    readfile(__DIR__ . '/dateien/' . $name . '.webp');
    $GLOBALS['__loona_fertig'] = true;
}

function loona_domain_run(): void {
    ini_set('display_errors', '0');
    header_remove('X-Powered-By');
    // Auffangnetz: bricht irgendwo etwas ab (Datenbank weg, Fehler, fremdes exit), geht nur die neutrale Antwort hinaus
    ob_start(static function (string $puffer): string {
        if (!empty($GLOBALS['__loona_fertig'])) return $puffer;
        if (!headers_sent()) { header_remove('Location'); header('Content-Type: text/html; charset=utf-8'); http_response_code(503); }
        return LOONA_LEER;
    });
    // kein Menü, keine Sitzungs-/CSRF-Teile und keine Fehlerseiten der Webseite (inc/core/common.php prüft diese Merker)
    $GLOBALS['__sitenav'] = $GLOBALS['__websec'] = true;
    if (!defined('GN_NO_ERROR_PAGES')) define('GN_NO_ERROR_PAGES', true);
    try {
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) { loona_domain_leer(405); return; }
        require_once __DIR__ . '/../../core/common.php';
        require_once __DIR__ . '/../../core/pages.php';
        require_once __DIR__ . '/seite.php';
        if (loona_dm() === '') { loona_domain_leer(404); return; }
        if (ip_blocked()) { loona_domain_leer(403); return; }
        if (site_settings()['maintenance']) { loona_domain_leer(503); return; }
        if (!loona_oeffentlich()) { loona_domain_leer(404); return; }
        $datei = (string)($_SERVER['GN_LOONA_DATEI'] ?? '');
        if ($datei !== '') {
            if (isset(LOONA_DATEIEN[$datei])) loona_domain_datei($datei);
            elseif (str_starts_with($datei, 'b-') && isset(LOONA_BILDER[substr($datei, 2)])) loona_domain_bild(substr($datei, 2));
            else loona_domain_leer(404);
            return;
        }
        $seite = (string)($_SERVER['GN_LOONA_SEITE'] ?? '');
        if (!isset(LOONA_SEITEN[$seite])) { loona_domain_leer(404); return; }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache');
        loona_rahmen($seite, false);
        $GLOBALS['__loona_fertig'] = true;
    } catch (Throwable $e) {
        error_log('[loona] ' . get_class($e) . ' in ' . $e->getFile() . ':' . $e->getLine());
    }
}
