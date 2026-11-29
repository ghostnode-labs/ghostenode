<?php
/**
 * 9.3 Fehlerseite für ErrorDocument (.htaccess) und zur Vorschau: errors.php?c=403
 * Statuscode = Code der Seite, noindex. Fehler-ID bei 5xx (Protokolleintrag nur, wenn der Webserver wirklich einen Fehler weitergibt, nicht bei der Vorschau).
 * <title>Fehlerseite</title>
 */
require_once __DIR__ . '/inc/core/common.php';
$c = (int)($_GET['c'] ?? $_SERVER['REDIRECT_STATUS'] ?? 404);
if (!isset(ERROR_PAGES[$c])) $c = 404;
$real = isset($_SERVER['REDIRECT_STATUS']) && (int)$_SERVER['REDIRECT_STATUS'] === $c;
// Pfad der ursprünglichen Anfrage nur anzeigen, wenn der Webserver sie weitergegeben hat (sonst wäre es „errors.php“)
$o = ['log' => $real ? 'via ErrorDocument' : ''];
if ($real) { $o['path'] = error_clean_path((string)($_SERVER['REDIRECT_URL'] ?? '')); $o['next'] = ltrim($o['path'], '/'); }
else { $o['path'] = ''; $o['next'] = 'index.php'; }
if ($c === 503 && !$real) $o['maintenance'] = false;
render_error_page($c, '', $o);
