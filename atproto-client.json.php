<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Angaben zum OAuth-Client (AT-Protokoll) mit öffentlichem Schlüssel, unter /atproto-client.json (Umschreibung in .htaccess).
 * <title>Client-Angaben</title>
 */
require_once __DIR__ . '/inc/core/verdeckt.php';
$echt = verdeckt_als_fehlend();   // solange nie verbunden wurde: Antwort wie bei einer fehlenden Adresse
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/atproto_client.php';
$m = atpc_metadata();
if (!$m) { require __DIR__ . '/go.php'; exit; }
while (ob_get_level() > 0 && @ob_end_clean());
header_remove('X-Robots-Tag');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json');
header('Cache-Control: public, max-age=600');
echo json_encode($m, JSON_UNESCAPED_SLASHES);
