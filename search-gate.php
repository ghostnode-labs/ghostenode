<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSearch-Einlass (Webseite → search.<domain>). Logik: inc/modules/ghostsearch.php.
 *   GET ?b=<Hash>[&r=preferences]  angemeldet + gs_issue_reason() = '' → einmaliges Ticket → 303 auf search.<domain>/_gn_tor/einlass
 * Nicht angemeldet → Anmeldung, danach zurück hierher. Ohne Zugang 404 ohne Erklärung (für andere gibt es die eigene Suche nicht).
 * Das Ticket ist an das Bindungs-Cookie des Browsers auf search.<domain> gebunden – eine fremde Seite kann damit nichts anfangen.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/ghostsearch.php';

ip_block_check();
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');

$notFound = static function (): void { render_notice_page(404, '🔍', 'Nicht gefunden', 'Diese Seite gibt es nicht.'); exit; };
$c = gs_conf();
$bind = (string)($_GET['b'] ?? '');
if (!$c) $notFound();
$ret = ($_GET['r'] ?? '') === 'preferences' ? '/preferences' : '/';
if (!dr_bind_ok($bind)) { header('Location: https://' . $c['host'] . $ret, true, 303); exit; }
if (auth_has_cookie()) auth_session();
$me = current_user();
if (!$me) {
    header('Location: admin.php?next=' . urlencode('search-gate.php?' . ($ret === '/' ? '' : 'r=preferences&') . 'b=' . $bind), true, 302);
    exit;
}
if (gs_issue_reason($me) !== '') $notFound();
try {
    $tok = gs_ticket_issue($me, current_session_id(), $ret, $c, $bind);
} catch (Throwable $e) {
    error_log('search-gate: ' . get_class($e));
    render_notice_page(503, '⚠️', 'GhostSearch', 'Die Prüfung ist gerade nicht möglich – bitte später erneut versuchen.');
    exit;
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Location: https://' . $c['host'] . '/_gn_tor/einlass?t=' . $tok, true, 303);
exit;
