<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSearch-Tor – nur für nginx auf search.<domain> (server/module/85-search.sh). nginx ruft das Script direkt über den PHP-Pool der
 * Webseite auf und setzt GN_SEARCH_TOR (pruefen | suche | start | einlass | grenze) und GN_SEARCH_PATH (Pfad ohne Abfrage-Teil).
 * Die Adresse der Suche und der Inhalt der Anfrage werden nicht durchgereicht. Logik: inc/modules/ghostsearch.php (gs_tor).
 */
if (PHP_SAPI === 'cli') { fwrite(STDERR, "Nur für nginx (FastCGI).\n"); exit(2); }
$aktion = (string)($_SERVER['GN_SEARCH_TOR'] ?? '');
if (!in_array($aktion, ['pruefen', 'suche', 'start', 'einlass', 'grenze'], true)) { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$GLOBALS['__sitenav'] = true;   // eigene Herkunft: keine Menüleiste und keine Zusätze der Webseite in diese Antworten
try {
    require_once __DIR__ . '/../inc/core/common.php';
    require_once __DIR__ . '/../inc/core/auth.php';
    require_once __DIR__ . '/../inc/modules/ghostsearch.php';
    [$code, $headers, $body] = gs_tor($aktion, $_SERVER, $_COOKIE, $_GET);
} catch (Throwable $e) {
    error_log('suche-tor: ' . get_class($e));   // nie Meldungen, die etwas aus der Anfrage enthalten könnten
    [$code, $headers, $body] = [in_array($aktion, ['pruefen', 'suche'], true) ? 500 : 503, ['Cache-Control: no-store'], ''];   // fail closed
}
http_response_code($code);
foreach ($headers as $h) header($h, stripos($h, 'Set-Cookie:') !== 0);
if ($body !== '' && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') echo $body;
