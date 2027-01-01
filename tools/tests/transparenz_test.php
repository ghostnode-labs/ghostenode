<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Öffentliche Transparenzseite einschließlich der im Web automatisch ergänzten Navigation.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gn-transparenz-' . bin2hex(random_bytes(5));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test';
$_SERVER['HTTPS'] = 'on';
$_SERVER['SCRIPT_NAME'] = '/transparenz.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$root = dirname(__DIR__, 2);
require_once $root . '/inc/core/pages.php';
session_save_path($tmp);
session_start();
if (!auth_configured()) auth_create('testowner', bin2hex(random_bytes(16)), 1, 'Test');
pages_sync();
ob_start();
require $root . '/transparenz.php';
$page = ob_get_clean();
// Die gemeinsame Navigation hat eigene Inline-Skripte. Die Seite selbst darf keine ergänzen.
if (preg_match('~<script\b(?![^>]*\bsrc=)~i', $page)) throw new RuntimeException('Inline-Skript');
$html = sitenav_inject($page);
if (!preg_match('#<h1><img class="gn-pi gn-pi-h1" src="assets/img/pages/transparenz\.svg#', $html)) throw new RuntimeException('Fehlt: Seitenbild im Kopf');
$html = preg_replace('#<img class="gn-pi[^>]*> #', '', $html);
foreach (['<h1>Transparenz', 'href="transparenz.php"', 'GhostSocials', 'GhostPictures', 'GhostChat', 'GhostCloud',
          'GhostPad', 'GhostMail', 'GhostDrop', 'GhostVoice', 'GhostServers', 'GhostBot', 'CLOUD Act', 'keine Tracker',
          'Discord', 'GitHub', 'in der EU', 'Ghost steht für', 'Node steht für', 'Labs steht für'] as $required) {
    if (!str_contains($html, $required)) throw new RuntimeException('Fehlt: ' . $required);
}
foreach ([
    'Systempfad' => '~/(?:etc|var|opt|home|workspace|tmp)/~i',
    'IPv4' => '~\b(?:\d{1,3}\.){3}\d{1,3}\b~',
    'IPv6' => '~(?:[a-f0-9]{1,4}:){7}[a-f0-9]{1,4}|(?:[a-f0-9]{1,4}:)+:[a-f0-9:]*|::[a-f0-9]+\b~i',
    'Mailadresse' => '~[\w.+-]+@[\w.-]+\.[a-z]{2,}~i',
    'Externes Skript' => '~<script\b[^>]*\bsrc=["\x27](?:https?:)?//~i',
] as $label => $pattern) {
    if (preg_match($pattern, $html) !== 0) throw new RuntimeException($label);
}
if (str_contains($html, 'GhostLabels') || str_contains($html, 'plc.directory')) throw new RuntimeException('GhostLabels ohne Einrichtung genannt');
foreach (['GN_LABELS_SYNC_SECRET' => str_repeat('ab', 32), 'GN_LABELS_HOST' => 'labels.beispiel.de', 'GN_LABELS_DID' => 'did:plc:llllllllllllllllllllllll'] as $k => $v) $_SERVER[$k] = $v;
ob_start(); require $root . '/transparenz.php'; $mit = ob_get_clean();
if (!str_contains($mit, 'GhostLabels') || !str_contains($mit, 'Bluesky Social, PBC (USA)') || !str_contains($mit, 'plc.directory')) throw new RuntimeException('Eingerichtet: GhostLabels mit US-Hinweis fehlt');
echo 'OK Transparenz (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
