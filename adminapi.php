<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Schnittstelle der GhostNode Admin-App (Handy + Uhr), Version 1 – Vertrag: docs/adminapi.md, Logik: inc/modules/admindev.php.
 * Nur HTTPS, nur JSON, keine Sitzung und keine Cookies: jedes Gerät meldet sich einmal mit einem Einmal-Code an (a=pair) und signiert
 * danach jeden Aufruf mit seinem Schlüssel aus dem Android Keystore (ECDSA P-256). Rechte = Freigaben des Geräts UND Recht der Person.
 *
 *   POST adminapi.php?v=1&a=pair            {code, pubkey, device_name, kind} → {device_id, scopes, expires, …}
 *   GET  adminapi.php?v=1&a=overview|logs|bans|devices
 *   POST adminapi.php?v=1&a=panic|maintenance|ban|unban|ban_extend|backup_run|firewall_open|firewall_close|device_revoke
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/core/jsonguard.php';
require_once __DIR__ . '/inc/modules/admindev.php';
json_guard();

$headers = [];
foreach ($_SERVER as $k => $v) if (strpos($k, 'HTTP_X_GN_') === 0) $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
[$code, $out] = adm_handle([
    'method' => (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    'uri' => (string)($_SERVER['REQUEST_URI'] ?? ''),
    'body' => (string)file_get_contents('php://input', false, null, 0, 65537),
    'headers' => $headers,
    'get' => $_GET,
    'https' => websec_https(),
]);
json_guard_clean();
http_response_code($code);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$a = is_string($_GET['a'] ?? null) ? $_GET['a'] : '';
if ($code === 405) header('Allow: ' . ($a === 'pair' ? 'POST' : (ADM_ENDPOINTS[$a][0] ?? 'GET, POST')));
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
