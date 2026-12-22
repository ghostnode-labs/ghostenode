<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5-B8 – Kopplung: echter Browser (Chromium) ↔ echte gchatapi.php/nexuschat.php ↔ echte Chat-Klasse der App.
 * Von Hand (Playwright, App-Quellen), Aufbau wie gchat_core_server.php:
 *   GCHAT_APP_BACKEND=<App>/backend php tools/tests/gchat_pair_server.php [Wurzel der Webseite]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
const GCS_PART = 'gchat_pair_browser.js';
require __DIR__ . '/gchat_core_server.php';
