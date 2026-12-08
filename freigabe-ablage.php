<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * ⬆️ Ablage für die statische Freigabe-Seite https://freigabe.<DOMAIN> (Update-Freigabe per Passkey, inc/modules/updfreigabe.php → uf_ablage).
 * Speichert eine Passkey-Antwort NUR ab (einmal, nur für offene Angebote/Registrierungen, nur von der Herkunft der Freigabe-Seite) – geprüft wird sie
 * ausschließlich vom Root-Agent (Block gn-update-agent). Keine Anmeldung, keine Sitzung, nichts wird hier freigegeben.
 */
require_once __DIR__ . '/inc/core/pages.php';
if (!defined('SV_DIR')) define('SV_DIR', '/var/lib/ghostnode');
require_once __DIR__ . '/inc/modules/updfreigabe.php';
require_once __DIR__ . '/inc/modules/nexuswarn.php';   // nw_rate_over
header('X-Robots-Tag: noindex');
$method = (string)($_SERVER['REQUEST_METHOD'] ?? '');
if ($method === 'POST' && nw_rate_over('updablage|' . client_ip(), 20)) { http_response_code(429); header('Content-Type: application/json'); exit('{"error":"Zu viele Anfragen."}'); }
try {
    [$code, $hdr, $out] = uf_ablage($method, (string)($_SERVER['HTTP_ORIGIN'] ?? ''), $method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, UF_ABLAGE_MAX + 1) : '');
} catch (Throwable $e) {
    error_log('freigabe-ablage: ' . $e->getMessage());
    [$code, $hdr, $out] = [500, ['Content-Type' => 'application/json; charset=utf-8'], ['error' => 'Interner Fehler.']];
}
http_response_code($code);
foreach ($hdr as $k => $v) header($k . ': ' . $v);
if ($code !== 204) echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
