<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 📣 Social-Bot – eigene Seite („Dashboard“) des optionalen Zusatzmoduls Instagram-Brücke / Social-Bot (privates Repo, inc/modules/ext.php).
 * <title>Social-Bot</title>
 * Diese Datei ist nur die Hülle: Anmeldung, Zwei-Faktor-Pflicht wie in admin.php, Recht „instagram.manage“ (nie während „Ansicht als Rolle“),
 * CSRF (guard_post, Token wird automatisch in jedes POST-Formular eingesetzt), Weiterleitung nach dem Absenden (PRG) und der Seitenkopf.
 * Inhalt, Aktionen und alle Regeln des Bots liefert das Modul (ext_dashboard('instagram')). Ohne Modul: neutrale 404-Seite.
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/ext.php';

const SOCIALBOT_SELF = 'socialbot.php';

auth_require_setup();
$qs = (string)($_SERVER['QUERY_STRING'] ?? '');
if (!is_logged_in()) { header('Location: admin.php?next=' . urlencode(SOCIALBOT_SELF . ($qs !== '' && strlen($qs) < 200 ? '?' . $qs : ''))); exit; }
$me = current_user();
// Zwei-Faktor-Pflicht für Administratoren (wie admin.php): erst einrichten, dann weiter
if (empty($me['preview']) && !empty($me['role_is_system']) && password_policy()['admin_2fa'] && !user_has_2fa($me)) { header('Location: admin.php?tab=account'); exit; }
if (!empty($me['preview'])) render_notice_page(403, '⛔', 'Kein Zugriff', 'Nicht während „Ansicht als Rolle“.');
if (!can('instagram.manage')) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') audit('Aktion verweigert', 'Fehlendes Recht: instagram.manage auf ' . SOCIALBOT_SELF, 'warn');
    render_notice_page(403, '⛔', 'Kein Zugriff', 'Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS['instagram.manage'][0] ?? 'instagram.manage') . '“.');
}
$dash = ext_dashboard('instagram');
if (!$dash) render_notice_page(404, '🔍', 'Nicht gefunden', 'Diese Seite gibt es hier nicht.');

// Privates Vorschaubild (nur für diese Seite, nie öffentlich, nie zwischengespeichert)
if (isset($_GET['thumb'])) {
    $f = $dash['file'] && preg_match('/^[0-9a-f]{32}\.jpg$/', (string)$_GET['thumb']) ? ($dash['file'])((string)$_GET['thumb'], $me) : null;
    if (!is_array($f) || !in_array($f['mime'] ?? '', ['image/jpeg', 'image/png'], true) || !is_string($f['bytes'] ?? null)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('nicht gefunden'); }
    header('Content-Type: ' . $f['mime']);
    header('Cache-Control: private, no-store');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Length: ' . strlen($f['bytes']));
    echo $f['bytes'];
    exit;
}

$tab = preg_match('/^[a-z]{2,20}$/', (string)($_GET['tab'] ?? $_POST['tab'] ?? '')) ? (string)($_GET['tab'] ?? $_POST['tab']) : 'overview';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post('instagram.manage');   // angemeldet, eigene Seite (CSRF-Token der Sitzung), Recht
    $act = (string)($_POST['action'] ?? '');
    $back = isset($_POST['back_q']) && preg_match('/^[a-z0-9&=_.:-]{1,160}$/i', (string)$_POST['back_q']) ? '&' . $_POST['back_q'] : '';
    $to = SOCIALBOT_SELF . '?tab=' . urlencode($tab) . $back;
    if (!isset($dash['actions'][$act])) { http_response_code(400); exit('Unbekannte Aktion.'); }
    try { $msg = (string)($dash['post'])($act, $_POST, $me); }
    catch (InvalidArgumentException $e) { header('Location: ' . $to . '&error=' . urlencode(mb_substr($e->getMessage(), 0, 400))); exit; }
    catch (Throwable $e) {
        audit('Social-Bot: Fehler', get_class($e), 'warn');
        header('Location: ' . $to . '&error=' . urlencode('Interner Fehler – bitte im Protokoll nachsehen.')); exit;
    }
    header('Location: ' . $to . ($msg !== '' ? '&msg=' . urlencode(mb_substr($msg, 0, 400)) : ''));
    exit;
}
header('Cache-Control: private, no-store');
$v = static fn(string $f) => (int)@filemtime(__DIR__ . '/' . $f);
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e(mb_strtoupper($dash['title'])) ?> · GHOST NODE</title>
<?php echo emoji_favicon('📣'); ?>
<link rel="stylesheet" href="assets/css/hud.css?v=<?= $v('assets/css/hud.css') ?>">
<link rel="stylesheet" href="assets/css/admin.css?v=<?= $v('assets/css/admin.css') ?>">
<script src="assets/js/socialbot.js?v=<?= $v('assets/js/socialbot.js') ?>" defer></script>
</head>
<body class="sb-page">
<?php auth_corner(); ?>
<div class="wrapper sb-wrap" data-nxm-c4="720">
    <?php if (isset($_GET['msg']) && $_GET['msg'] !== ''): ?><div class="flash ok" role="status">✔ <?= e(mb_substr((string)$_GET['msg'], 0, 400)) ?></div><?php endif; ?>
    <?php if (isset($_GET['error']) && $_GET['error'] !== ''): ?><div class="flash err" role="alert">⚠ <?= e(mb_substr((string)$_GET['error'], 0, 400)) ?></div><?php endif; ?>
    <?php
    try { ($dash['view'])($me, $tab); }
    catch (Throwable $e) { audit('Social-Bot: Fehler', get_class($e), 'warn'); echo '<div class="flash err" role="alert">⚠ Diese Ansicht ließ sich nicht laden – bitte im Protokoll nachsehen.</div>'; }
    ?>
</div>
</body>
</html>
