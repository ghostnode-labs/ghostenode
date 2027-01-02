<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Angaben zum OAuth-Client (AT-Protokoll) mit öffentlichem Schlüssel, unter /atproto-client.json (Umschreibung in .htaccess).
 * <title>Client-Angaben</title>
 */
require_once __DIR__ . '/inc/modules/atproto_client.php';

while (ob_get_level() > 0 && @ob_end_clean());
header('X-Content-Type-Options: nosniff');
$m = atpc_metadata();
if (!$m) { http_response_code(404); exit; }
header('Content-Type: application/json');
header('Cache-Control: public, max-age=600');
echo json_encode($m, JSON_UNESCAPED_SLASHES);
