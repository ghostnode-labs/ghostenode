<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5-B6 – Sicherung und Chat-Ablauf zusammen gegen die echte gchatapi.php: einrichten, sichern, einspielen, verdrängen, zurückholen.
 * Gegenseite ist die echte Chat-Klasse der App. Von Hand (Playwright, App-Quellen, Server-Dateien aus B4), Aufbau wie gchat_core_server.php:
 *   GCHAT_APP_BACKEND=<App>/backend php tools/tests/gchat_backup_server.php [Wurzel der Webseite]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
const GCS_PART = 'gchat_backup_server.js';
require __DIR__ . '/gchat_core_server.php';
