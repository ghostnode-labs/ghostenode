<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5-B9 – Bilder, Sprachnachrichten, Tippen und Gruppen: echter Browser (Chromium) ↔ echte gchatapi.php/nexuschat.php ↔ echte
 * Chat-Klasse der App. Gleiches Gerüst wie gchat_core_server.php. Von Hand (Playwright, App-Quellen):
 *   GCHAT_APP_BACKEND=<App>/backend php tools/tests/gchat_media_server.php
 */
const GCS_PART = 'gchat_media_server.js';
define('GCS_ROUTER', 'if ($p === "/") { header("Content-Type: text/html; charset=utf-8"); header("Content-Security-Policy: default-src \'none\'; script-src \'self\'; worker-src \'self\'; connect-src \'self\'; img-src blob:; require-trusted-types-for \'script\'");
    echo "<!doctype html><meta charset=utf-8><title>t</title>"; foreach (["gc-e2ecore", "gchat-proto", "gchat-store", "gchat-trust", "gc-imgstrip", "gchat-media", "gchat-groups", "gchat-typing", "gchat-core"] as $f) echo "<script src=/assets/js/$f.js></script>"; exit; }
if ($p === "/__panic") { require ' . var_export(dirname(__DIR__, 2) . '/inc/core/pages.php', true) . '; set_setting("discord_nsfw_off", empty($_GET["on"]) ? "0" : "1"); echo "ok"; exit; }');
require __DIR__ . '/gchat_core_server.php';
