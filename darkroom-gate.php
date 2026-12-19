<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Darkroom-Einlass (Webseite → darkroom.<domain>). Logik: inc/modules/darkroom.php.
 *   GET ?r=/pfad&b=<Hash>  angemeldet + dr_issue_reason() = '' (inkl. Zwei-Faktor) → einmaliges Ticket (≤ 60 s, an den Browser gebunden: b = Hash
 *                  des Bindungs-Cookies auf darkroom.<domain>) → 303 https://darkroom.<domain>/_gn_tor/einlass?t=…; ohne gültiges b → erst zum Darkroom
 *                  Kam die Anfrage nicht von dieser Seite/darkroom.<domain> (Sec-Fetch-Site fremd oder fehlt) → erst eine Bestätigung (POST mit
 *                  Formular-Schlüssel) – so kann keine fremde Seite still einen Einlass auslösen.
 *   POST           Bestätigung (guard_post: Herkunft + Formular-Schlüssel)
 * Nicht angemeldet → Anmeldung der Webseite, danach zurück hierher. Ohne Zugang → 403 mit Grund (protokolliert).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/darkroom.php';

ip_block_check();
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen/POST „Origin: null“ → Herkunftsprüfung lehnt ab; nach außen geht weiterhin nichts
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");

$c = dr_conf();
if (!$c) { render_notice_page(404, '🔞', 'Darkroom', dr_reason_text('aus')); exit; }
$ret = dr_clean_return((string)($_POST['r'] ?? $_GET['r'] ?? '/'));
// Browser-Bindung (Hash des Cookies auf darkroom.<domain>, gesetzt von „start“): fehlt sie (Aufruf direkt hier), erst zum Darkroom –
// der schickt ohne Tor-Sitzung mit Bindung hierher zurück. Ohne Bindung gibt es nie ein Ticket.
$bind = (string)($_POST['b'] ?? $_GET['b'] ?? '');
if (!dr_bind_ok($bind)) { header('Location: https://' . $c['host'] . $ret, true, 303); exit; }
if (auth_has_cookie()) auth_session();
$me = current_user();
if (!$me) {
    $next = 'darkroom-gate.php?' . ($ret !== '/' ? 'r=' . str_replace('~', '%7E', rawurlencode($ret)) . '&' : '') . 'b=' . $bind;
    header('Location: admin.php?next=' . urlencode($next), true, 302);
    exit;
}
$why = dr_issue_reason($me);
if ($why !== '') {
    audit('Darkroom: Einlass verweigert', dr_reason_text($why), 'security', $me);
    if ($why === 'zweifaktor') {   // klare Meldung mit Link zur Einrichtung
        http_response_code(403); header('Content-Type: text/html; charset=utf-8');
        echo dr_page('Zwei-Faktor fehlt', dr_reason_text($why), DR_2FA_SETUP, 'Zwei-Faktor einrichten');
        exit;
    }
    render_notice_page(403, '⛔', 'Kein Zugang zum Darkroom', dr_reason_text($why));
    exit;
}
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'POST') {
    guard_post();   // Herkunft + Formular-Schlüssel, sonst Abbruch (403)
} else {
    $fetch = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if (!in_array($fetch, ['same-origin', 'same-site', 'none'], true)) {
        $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex,nofollow"><title>Darkroom öffnen</title><style>'
            . 'body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0b111a;color:#e6edf5;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}'
            . 'main{max-width:34rem;margin:24px;padding:28px;border-radius:14px;background:#121c2a}h1{font-size:1.3rem;margin:0 0 .6rem}p{margin:0 0 1rem;color:#c9d4e3}'
            . 'button{min-height:44px;padding:0 18px;border:0;border-radius:10px;background:#38d5e6;color:#04121a;font:600 1rem system-ui,sans-serif;cursor:pointer}'
            . 'button:focus-visible{outline:3px solid #ffd166;outline-offset:3px}</style></head><body><main><h1>🔞 Darkroom öffnen?</h1>'
            . '<p>Du wirst als <strong>' . $h((string)$me['username']) . '</strong> zu ' . $h($c['host']) . ' weitergeleitet.</p>'
            . '<form method="post" action="darkroom-gate.php">' . csrf_field() . '<input type="hidden" name="r" value="' . $h($ret) . '"><input type="hidden" name="b" value="' . $h($bind) . '">'
            . '<button type="submit">Weiter zum Darkroom</button></form></main></body></html>';
        exit;
    }
}
try {
    $tok = dr_ticket_issue($me, current_session_id(), $ret, $c, $bind);
} catch (Throwable $e) {
    error_log('darkroom-gate: ' . $e->getMessage());
    render_notice_page(503, '⚠️', 'Darkroom', dr_reason_text('fehler'));
    exit;
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Location: https://' . $c['host'] . '/_gn_tor/einlass?t=' . $tok, true, 303);
exit;
