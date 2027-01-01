<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLabels – Soll-Stand für den Signier-Dienst (server/labels/SYNC.md). Nur signierte Anfragen; keine Sitzung, keine Cookies.
 * <title>GhostLabels Abgleich</title>
 */
require_once __DIR__ . '/inc/modules/ghostlabels.php';

[$code, $headers, $body] = lbl_sync($_SERVER);
while (ob_get_level() > 0 && @ob_end_clean());   // Körper byte-genau wie signiert
header_remove('Content-Security-Policy-Report-Only');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
foreach ($headers as $h) header($h);
http_response_code($code);
echo $body;
