<?php
/**
 * 🔀 Kurz-Weiterleitungen (8.1) und 404-Seite. Wird über .htaccess (ErrorDocument 404) für alle unbekannten Pfade aufgerufen.
 * Weiterleitungen verwaltet man unter Admin → System → Domains & Weiterleitungen.
 * <title>Nicht gefunden</title>
 * 9.3: Die Seite selbst kommt aus inc/core/errors.php (render_error_page).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/modules/domains.php';
$uri = (string)($_SERVER['REDIRECT_URL'] ?? $_SERVER['REQUEST_URI'] ?? '/');
$qs = (string)($_SERVER['REDIRECT_QUERY_STRING'] ?? '');
// 9.2: /u/<adresse> ohne mod_rewrite → Profilseite (gleiche Prüfung der Adresse wie in u.php)
if (preg_match('#^((?:/[A-Za-z0-9._-]+)*)/u/([A-Za-z0-9][A-Za-z0-9_-]{2,23})/?$#', $uri, $um) && strpos($um[1], '..') === false) {   // nur eigene Pfade (kein //fremd.example)
    header('Cache-Control: no-store'); header('Location: ' . $um[1] . '/u.php?n=' . rawurlencode(strtolower($um[2])), true, 302);
    exit;
}
$to = null;
try { $to = dom_resolve(dom_cfg(), (string)($_SERVER['HTTP_HOST'] ?? ''), $uri); } catch (Throwable $e) { $to = null; }
if ($to && $to['from'] !== null) {
    dom_hit($to['from']);
    header('Cache-Control: ' . ($to['code'] === 301 ? 'public, max-age=3600' : 'no-store'));
    header('Location: ' . $to['url'] . ($qs !== '' && strpos($to['url'], '?') === false && strpos($to['url'], 'https://') !== 0 ? '?' . $qs : ''), true, $to['code']);
    exit;
}
render_error_page(404, '', ['path' => error_clean_path($uri)]);
