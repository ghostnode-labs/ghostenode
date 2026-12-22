<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5: Einlass-Ticket auf der Chat-Adresse einlösen (inc/modules/gchat_tor.php). GET ?t=<Ticket> → eigenes Cookie → 303 gchat.php.
 * Das Ticket ist einmalig, höchstens 60 s gültig und an den Browser gebunden; nginx protokolliert diese Adresse nicht.
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/gchat_tor.php';
require_once __DIR__ . '/inc/modules/nexuswarn.php';

if (!gct_on_chat_host()) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Nicht gefunden.'); }
gct_send_headers();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { http_response_code(405); header('Allow: GET'); exit; }
ip_block_check();
if (nw_rate_over('gchat-einlass|' . client_ip(), 30)) { http_response_code(429); exit; }
[$why, $raw] = gct_redeem((string)($_GET['t'] ?? ''), (string)($_COOKIE[GCT_BIND_COOKIE] ?? ''));
if ($why !== '') {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
        . '<title>Kein Zugang – GhostNode Chat</title><link rel="stylesheet" href="assets/css/gchat.css"></head><body><main class="gch-note"><h1>Kein Zugang</h1><p>' . e(gct_reason_text($why))
        . '</p><a href="gchat.php">Neu öffnen</a></main></body></html>';
    exit;
}
gct_session_delete((string)($_COOKIE[GCC_COOKIE] ?? ''));   // eine vorherige Sitzung dieses Browsers endet
header('Set-Cookie: ' . gct_cookie_header($raw), false);
header('Set-Cookie: ' . gct_bind_cookie_header(''), false);
header('Location: gchat.php?neu=1', true, 303);
exit;
