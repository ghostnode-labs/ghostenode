<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * ✉️ Startseite einer zweiten Mail-Domain (inc/modules/mailstart.php). Erreichbar nur über den nginx-Block aus
 * „ghostnode mailcow domain seite <domain> an“ – auf der Hauptseite antwortet diese Datei mit 404.
 */
require_once __DIR__ . '/inc/core/site.php';
require_once __DIR__ . '/inc/modules/mailstart.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'");
header_remove('Content-Security-Policy-Report-Only');
header_remove('Strict-Transport-Security');   // setzt nginx dort selbst – ohne includeSubDomains

$req = mst_request($_SERVER);
if ($req === null) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Not Found\n"; exit; }
header('Content-Type: text/html; charset=utf-8');
echo mst_html($req[0], $req[1]);
