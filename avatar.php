<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.6 Profilbilder (inc/modules/avatar.php):
 *   GET  avatar.php?u=<Konto>&s=64|128|512&v=<Version>&k=<Signatur>[&f=png|webp]   Bild (passende Version: ein Jahr zwischenspeicherbar)
 *   POST avatar.php?do=report  u, reason, note   Bild melden (angemeldet, CSRF über guard_post) → JSON
 * Auch über Mastodon, das Gameserver-Panel, OIDC („picture“) und die App abgerufen – nur mit gültiger Signatur, sonst 404.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/avatar.php';

if (($_GET['do'] ?? '') === 'report') {
    guard_post();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $me = current_user();
    try {
        if (!$me || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new AvError('Bitte anmelden.');
        $msg = av_report((int)($_POST['u'] ?? 0), $me, (string)($_POST['reason'] ?? ''), (string)($_POST['note'] ?? ''));
        if (!empty($_POST['back']) && preg_match('#^(u/|u\.php\?n=)[a-z0-9_-]{3,24}$#', (string)$_POST['back'])) {
            header('Content-Type: text/html; charset=utf-8');
            header('Location: ' . (string)$_POST['back'] . (str_contains((string)$_POST['back'], '?') ? '&' : '?') . 'gemeldet=1', true, 303);
            exit;
        }
        echo json_encode(['ok' => true, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
    } catch (AvError $e) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
av_serve($_GET, $_SERVER);
