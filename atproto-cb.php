<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Rücksprung der AT-Protokoll-Anmeldung. Ohne Zugang wie eine Adresse, die es nicht gibt.
 * <title>Rücksprung</title>
 */
require_once __DIR__ . '/inc/core/verdeckt.php';
$echt = verdeckt_als_fehlend();
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
if (!verdeckt_besitzerin()) { require __DIR__ . '/go.php'; exit; }
[$_SERVER, $_GET, $_POST, $_REQUEST] = $echt;
require_once __DIR__ . '/inc/modules/ghostsky_web.php';
$me = current_user();
if (!gsw_may($me)) { verdeckt_als_fehlend(); require __DIR__ . '/go.php'; exit; }
auth_require_setup();
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
try {
    $r = atpc_finish((int)$me['id'], $_GET, (string)($_SESSION['gsw_bind'] ?? ''));
    set_setting('gsw_acc_' . (int)$me['id'], (string)$r['id']);
    gsw_log($me);
    $_SESSION['gsw_flash'] = ['ok', 'Konto verbunden.'];
    unset($_SESSION['gsw_bind']);   // nur nach Erfolg – ein untergeschobener Link bricht keine laufende Anmeldung ab
} catch (AtpError $e) {
    $_SESSION['gsw_flash'] = ['fehler', $e->getMessage()];
    if ($e instanceof AtpcError && $e->why === 'fine' && !empty($_SESSION['gsw_try'])) $_SESSION['gsw_offer'] = $_SESSION['gsw_try'];
}
catch (Throwable $e) { error_log('atproto-cb: ' . get_class($e)); $_SESSION['gsw_flash'] = ['fehler', 'Die Anmeldung ist fehlgeschlagen.']; }
header('Location: ghostsky.php', true, 303);
