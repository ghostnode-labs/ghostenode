<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Darkroom-Tor – nur für nginx auf darkroom.<domain> (Server-Block von „ghostnode darkroom install“, server/module/67-darkroom.sh).
 * nginx ruft dieses Script direkt über den PHP-Pool der Webseite auf (fastcgi_pass, SCRIPT_FILENAME fest) und setzt GN_DARKROOM_TOR
 * auf pruefen | start | einlass | abmelden – Besucher können diesen Wert nicht setzen (nur HTTP_*-Köpfe kommen von außen).
 * Über die Webseite selbst ist tools/ gesperrt; ohne den Wert von nginx antwortet das Script mit 404. Logik: inc/modules/darkroom.php (dr_tor).
 */
if (PHP_SAPI === 'cli') { fwrite(STDERR, "Nur für nginx (FastCGI).\n"); exit(2); }
$aktion = (string)($_SERVER['GN_DARKROOM_TOR'] ?? '');
if (!in_array($aktion, ['pruefen', 'start', 'einlass', 'abmelden'], true)) { http_response_code(404); exit; }
chdir(dirname(__DIR__));
try {
    require_once __DIR__ . '/../inc/core/common.php';
    require_once __DIR__ . '/../inc/core/auth.php';
    require_once __DIR__ . '/../inc/modules/darkroom.php';
    [$code, $headers, $body] = dr_tor($aktion, $_SERVER, $_COOKIE, $_GET);
} catch (Throwable $e) {
    error_log('darkroom-tor: ' . $e->getMessage());
    [$code, $headers, $body] = [$aktion === 'pruefen' ? 403 : 503, ['Cache-Control: no-store'], ''];   // fail closed
}
http_response_code($code);
foreach ($headers as $h) header($h, stripos($h, 'Set-Cookie:') !== 0);   // ersetzt die Rückfall-Köpfe der Webseite (z. B. Referrer-Policy) statt sie zu doppeln
if ($body !== '' && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') echo $body;
