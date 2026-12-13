<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🛠 GhostChat-Admin-Tor – nur für nginx auf chat.<domain> (Server-Block von „ghostnode matrix admin an“, server/module/71-matrix.sh).
 * nginx ruft dieses Script direkt über den PHP-Pool der Webseite auf (fastcgi_pass, SCRIPT_FILENAME fest) und setzt GN_CHATADMIN auf
 * pruefen | start | einlass | abmelden | api – Besucher können diesen Wert nicht setzen (nur HTTP_*-Köpfe kommen von außen).
 * Über die Webseite selbst ist tools/ gesperrt; ohne den Wert von nginx antwortet das Script mit 404. Logik: inc/modules/chatadmin.php (mxa_tor).
 */
if (PHP_SAPI === 'cli') { fwrite(STDERR, "Nur für nginx (FastCGI).\n"); exit(2); }
$aktion = (string)($_SERVER['GN_CHATADMIN'] ?? '');
if (!in_array($aktion, ['pruefen', 'start', 'einlass', 'abmelden', 'api'], true)) { http_response_code(404); exit; }
chdir(dirname(__DIR__));
try {
    require_once __DIR__ . '/../inc/core/common.php';
    require_once __DIR__ . '/../inc/core/auth.php';
    require_once __DIR__ . '/../inc/modules/chatadmin.php';
    $body = $aktion === 'api' ? (string)file_get_contents('php://input', false, null, 0, MXA_BODY_MAX + 1) : '';
    [$code, $headers, $out] = mxa_tor($aktion, $_SERVER, $_COOKIE, $_GET, $body);
} catch (Throwable $e) {
    error_log('chatadmin-tor: ' . $e->getMessage());
    [$code, $headers, $out] = [$aktion === 'pruefen' ? 403 : 503, ['Cache-Control: no-store'], ''];   // fail closed
}
http_response_code($code);
foreach ($headers as $h) header($h, stripos($h, 'Set-Cookie:') !== 0);
if ($out !== '' && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'HEAD') echo $out;
