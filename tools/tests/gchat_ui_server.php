<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5-B7 – die Oberfläche in Chromium gegen die echte gchatapi.php (Aufbau und Testkonten wie gchat_core_server.php).
 * Von Hand (braucht Playwright; die App wird nicht gebraucht, GCHAT_APP_BACKEND muss nur auf eine chat.js zeigen):
 *   GCHAT_APP_BACKEND=<App>/backend [GCHAT_PAGES=…] [GCHAT_BRAND=…] php tools/tests/gchat_ui_server.php [Wurzel der Webseite]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
const GCS_PART = 'gchat_ui_server.js';
$base = dirname(__DIR__, 2);
$list = [];
foreach (file($base . '/inc/data/gchat-ui-files.txt', FILE_IGNORE_NEW_LINES) as $line) if (preg_match('/^(css|js|img) (\S+)$/', $line, $m)) $list[] = [$m[1], $m[2]];
// Die Seite wie gchat.php: dieselbe strenge Richtlinie, Skripte aus der Liste; Dateien nur aus dieser Liste
define('GCS_ROUTER', '$ui = ' . var_export($list, true) . '; $here = ' . var_export($base, true) . ';
$csp = "default-src \'none\'; script-src \'self\'; worker-src \'self\'; style-src \'self\'; img-src \'self\' blob:; media-src blob:; connect-src \'self\'; font-src \'self\'; form-action \'none\'; base-uri \'none\'; object-src \'none\'; frame-ancestors \'none\'; require-trusted-types-for \'script\'; trusted-types gn-scrypt";
if ($p === "/gchat.php") { header("Content-Type: text/html; charset=utf-8"); header("Content-Security-Policy: " . $csp);
    echo \'<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="tok-\' . (int)($_COOKIE["gcstest"] ?? 0) . \'"><meta name="gchat-home" content="http://127.0.0.1:1"><title>Chat</title>\';
    foreach ($ui as [$k, $f]) if ($k !== "img") echo $k === "css" ? \'<link rel="stylesheet" href="\' . $f . \'">\' : \'<script src="\' . $f . \'" defer></script>\';
    echo \'</head><body><main id="gchat" aria-live="polite"></main></body></html>\'; exit; }
if ($p === "/assets/js/site-dict.js") { header("Content-Type: text/javascript; charset=utf-8"); echo "window.SiteDict = {};"; exit; }
foreach ($ui as [$k, $f]) if ($p === "/" . $f) {
    $file = $here . "/" . $f;
    if (strpos($f, "assets/img/pages/") === 0 && getenv("GCHAT_PAGES")) $file = getenv("GCHAT_PAGES") . "/" . basename($f);
    if (strpos($f, "assets/img/brand/") === 0 && getenv("GCHAT_BRAND")) $file = getenv("GCHAT_BRAND") . "/" . basename($f);
    if ($f === "assets/js/gchat-pair.js" && getenv("GCHAT_PAIR")) $file = getenv("GCHAT_PAIR");
    if (!is_file($file)) { http_response_code(404); exit; }
    header("Content-Type: " . ["js" => "text/javascript; charset=utf-8", "css" => "text/css; charset=utf-8", "svg" => "image/svg+xml", "png" => "image/png"][pathinfo($f, PATHINFO_EXTENSION)]); readfile($file); exit; }');
require __DIR__ . '/gchat_core_server.php';
