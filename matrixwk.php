<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 💬 GhostChat: /.well-known/matrix/client und /.well-known/matrix/server der Hauptdomain (Rewrite in .htaccess) – inc/modules/matrix.php.
 * Nur lesen, keine Anmeldung, keine Cookies. Ohne eingerichteten Homeserver (bzw. „server“ ohne Föderation) → 404.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/matrix.php';

header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
$t = (string)($_GET['t'] ?? '');
$j = null;
try { $j = in_array($t, ['client', 'server'], true) ? mx_wellknown($t) : null; } catch (Throwable $e) { $j = null; }
if ($j === null) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Not Found\n"; exit; }
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');   // Matrix-Spezifikation: Clients im Browser lesen /.well-known/matrix/client von fremden Seiten
header('Cache-Control: public, max-age=3600');
echo json_encode($j, JSON_UNESCAPED_SLASHES);
