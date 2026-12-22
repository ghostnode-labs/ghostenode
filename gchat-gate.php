<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5: Einlass in den Browser-Chat – Teil der Hauptseite (Gegenstück: gchat-einlass.php, Logik inc/modules/gchat_tor.php).
 *   GET ?b=<Hash>  angemeldet und gct_issue_reason() = '' → einmaliges Ticket → 303 auf die Chat-Adresse
 *                  Kam die Anfrage nicht von dieser Webseite → erst eine Bestätigung (POST mit Formular-Schlüssel)
 *   ohne b         → erst zur Chat-Adresse (die setzt die Browser-Bindung)
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/gchat_tor.php';

ip_block_check();
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // wie beim Darkroom-Tor: no-referrer ließe die Herkunftsprüfung des Formulars scheitern
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");

if (gcc_host() === '' || gct_on_chat_host() || !gcc_enabled()) { render_notice_page(404, '💬', 'Chat', gct_reason_text('aus')); exit; }
$bind = (string)($_POST['b'] ?? $_GET['b'] ?? '');
if (!dr_bind_ok($bind)) { header('Location: ' . gct_chat_url('gchat.php'), true, 303); exit; }
if (auth_has_cookie()) auth_session();
$me = current_user();
if (!$me) { header('Location: admin.php?next=' . urlencode('gchat-gate.php?b=' . $bind), true, 302); exit; }
$why = gct_issue_reason($me);
if ($why !== '') {
    audit('Browser-Chat: Einlass verweigert', gct_reason_text($why), 'security', $me);
    render_notice_page(403, '⛔', 'Kein Zugang zum Chat', gct_reason_text($why));
    exit;
}
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    guard_post('community.use');   // Herkunft + Formular-Schlüssel, sonst Abbruch
} elseif (!in_array(strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')), ['same-origin', 'same-site', 'none'], true)) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>Chat öffnen</title><style>'
        . 'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0b111a;color:#e6edf5;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}'
        . 'main{max-width:34rem;margin:24px;padding:28px;border-radius:14px;background:#121c2a}h1{font-size:1.3rem;margin:0 0 .6rem}p{margin:0 0 1rem;color:#c9d4e3}'
        . 'button{min-height:44px;padding:0 18px;border:0;border-radius:10px;background:#38d5e6;color:#04121a;font:600 1rem system-ui,sans-serif;cursor:pointer}'
        . 'button:focus-visible{outline:3px solid #ffd166;outline-offset:3px}</style></head><body><main><h1>Chat öffnen?</h1>'
        . '<p>Du wirst als <strong>' . e((string)$me['username']) . '</strong> zu ' . e(gcc_host()) . ' weitergeleitet.</p>'
        . '<form method="post" action="gchat-gate.php">' . csrf_field() . '<input type="hidden" name="b" value="' . e($bind) . '">'
        . '<button type="submit">Weiter zum Chat</button></form></main></body></html>';
    exit;
}
require_once __DIR__ . '/inc/modules/nexuschat_core.php';
if (ch_over(ch_db(), 'gate', (string)(int)$me['id'], GCT_TICKETS_PER_10MIN, 600)) { header('Retry-After: 600'); render_notice_page(429, '⏳', 'Chat', 'Zu viele Anläufe – bitte ein paar Minuten warten.'); exit; }
try { $tok = gct_ticket_issue($me, $bind); }
catch (Throwable $e) { error_log('gchat-gate: ' . get_class($e)); render_notice_page(503, '⚠️', 'Chat', gct_reason_text('fehler')); exit; }
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Location: ' . gct_chat_url('gchat-einlass.php?t=' . $tok), true, 303);
exit;
