<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLabels – Angaben zum OAuth-Client (AT-Protokoll), öffentlich unter /labels-client.json (Umschreibung in .htaccess).
 * <title>GhostLabels Client</title>
 */
require_once __DIR__ . '/inc/modules/ghostlabels.php';

while (ob_get_level() > 0 && @ob_end_clean());
header('X-Content-Type-Options: nosniff');
if (!lbl_conf()) { http_response_code(404); exit; }
header('Content-Type: application/json');
header('Cache-Control: public, max-age=600');
echo json_encode(lbl_client_metadata(), JSON_UNESCAPED_SLASHES);
