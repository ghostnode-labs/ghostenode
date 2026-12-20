<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🛠 GhostChat-Admin-Einlass (Webseite → https://chat.<domain>/admin/). Logik: inc/modules/chatadmin.php.
 *   GET ?r=/admin/…&b=<Hash>  angemeldet + mxa_issue_reason() = '' (RootAdmin/Besitzerin, Zwei-Faktor dieser Anmeldung, FRISCHE Bestätigung
 *                  mit Passwort + 2FA bzw. Passkey, nie aus einer Anmeldung ohne zweiten Faktor, kein Not-Aus) → einmaliges Ticket (≤ 60 s, an den
 *                  Browser gebunden) → 303 https://chat.<domain>/_gn_admin/einlass?t=…; ohne gültiges b → erst zum GhostChat-Admin.
 *                  Anfrage nicht von dieser Seite (Sec-Fetch-Site fremd/fehlt) → erst Bestätigung per Formular (POST mit Formular-Schlüssel).
 *   POST           Bestätigung (guard_post: Herkunft + Formular-Schlüssel)
 * Nicht angemeldet → Anmeldung der Webseite, danach zurück. Ohne frische Bestätigung → Hinweis + Link zur Bestätigung (Zentrale → Server).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/chatadmin.php';

ip_block_check();
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen/POST „Origin: null“ → Herkunftsprüfung lehnt ab; nach außen geht weiterhin nichts
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");

$c = mxa_conf();
if (!$c) { render_notice_page(404, '🛠', 'GhostChat-Admin', mxa_reason_text('aus')); exit; }
$ret = mxa_clean_return((string)($_POST['r'] ?? $_GET['r'] ?? '/admin/'));
$bind = (string)($_POST['b'] ?? $_GET['b'] ?? '');
if (!mxa_bind_ok($bind)) { header('Location: https://' . $c['host'] . $ret, true, 303); exit; }
if (auth_has_cookie()) auth_session();
$me = current_user();
if (!$me) {
    header('Location: admin.php?next=' . urlencode('chatadmin-gate.php?r=' . str_replace('~', '%7E', rawurlencode($ret)) . '&b=' . $bind), true, 302);
    exit;
}
$why = mxa_issue_reason($me);
if ($why !== '') {
    audit('GhostChat-Admin: Einlass verweigert', mxa_reason_text($why), 'security', $me);
    if ($why === 'stepup' || $why === 'zweifaktor' || $why === 'zweifaktor_anmeldung') {
        http_response_code(403); header('Content-Type: text/html; charset=utf-8');
        echo $why === 'stepup'
            ? mxa_page('Bitte frisch bestätigen', mxa_reason_text($why), 'admin.php?tab=dienste&d=matrix#sv-matrix-admin', 'Jetzt bestätigen (Zentrale → System → Dienste → GhostChat)')
            : mxa_page('Zwei-Faktor nötig', mxa_reason_text($why), 'admin.php?tab=account#tfa', 'Mein Konto → Zwei-Faktor');
        exit;
    }
    render_notice_page(403, '⛔', 'Kein Zugang zum GhostChat-Admin', mxa_reason_text($why));
    exit;
}
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'POST') {
    guard_post();
} else {
    $fetch = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if (!in_array($fetch, ['same-origin', 'same-site', 'none'], true)) {
        $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        header('Content-Type: text/html; charset=utf-8');
        echo str_replace('</main>', '<form method="post" action="chatadmin-gate.php">' . csrf_field() . '<input type="hidden" name="r" value="' . $h($ret) . '"><input type="hidden" name="b" value="' . $h($bind) . '">'
            . '<button type="submit">Weiter zum GhostChat-Admin</button></form></main>',
            mxa_page('🛠 GhostChat-Admin öffnen?', 'Du wirst als ' . (string)$me['username'] . ' zu ' . $c['host'] . ' weitergeleitet.'));
        exit;
    }
}
try {
    $tok = mxa_ticket_issue($me, current_session_id(), $ret, $c, $bind);
} catch (Throwable $e) {
    error_log('chatadmin-gate: ' . $e->getMessage());
    render_notice_page(503, '⚠️', 'GhostChat-Admin', mxa_reason_text('fehler'));
    exit;
}
audit('GhostChat-Admin: Einlass-Ticket', $c['host'], 'security', $me);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Location: https://' . $c['host'] . '/_gn_admin/einlass?t=' . $tok, true, 303);
exit;
