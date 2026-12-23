<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * Anmeldung mit Telegram (GhostID) – Logik und Sicherheitsregeln: inc/modules/tglogin.php.
 * <title>Anmeldung mit Telegram</title>
 *   ?go=login|link           → Zustand in die Sitzung, weiter zu oauth.telegram.org (kein fremdes Skript auf unserer Seite)
 *   ?s=<Kennung>#tgAuthResult=… → kleine Brücke: assets/js/tglogin.js schickt das Fragment per POST (CSRF-Token) zurück; das Fragment
 *                                  landet so nie in Zugriffs-Logs. Kommt die Antwort als Parameter (?s=…&id=…&hash=…), wird sie direkt geprüft.
 *   POST s, r                  → prüfen (HMAC, Zeit, Felder, Replay, Kennung der Sitzung) → anmelden, 2FA-Schritt oder verknüpfen.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/tglogin.php';

header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex');
ip_block_check();
acc_schema();
auth_session();

$back = function (string $to, string $msg = '', bool $err = true): void {
    $frag = ''; if (($h = strpos($to, '#')) !== false) { $frag = substr($to, $h); $to = substr($to, 0, $h); }   // Meldung vor den Anker, sonst landet sie im Fragment
    header('Location: ' . $to . ($msg !== '' ? (strpos($to, '?') !== false ? '&' : '?') . ($err ? 'error=' : 'msg=') . rawurlencode($msg) : '') . $frag);
    exit;
};
if (!tgl_ready()) $back('admin.php', 'Die Anmeldung mit Telegram ist nicht eingerichtet.');

if (isset($_GET['go'])) {
    $go = (string)$_GET['go'];
    $next = (string)($_GET['next'] ?? '');
    if (!preg_match('/^[A-Za-z0-9_\-]+\.php(\?[A-Za-z0-9_\-=&%.+#]*)?$/', $next)) $next = '';
    if ($go === 'link' && !is_logged_in()) $back('admin.php?next=admin.php%3Ftab%3Daccount', 'Bitte zuerst anmelden.');
    if (($c = current_user()) && ($why = twofa_link_reason(user_load((int)$c['id']) ?: $c)) !== '') $back('admin.php?tab=account&k=verknuepfungen', $why);
    if (auth_locked_seconds()) $back('admin.php', 'Zu viele Fehlversuche – bitte warten.');
    header('Location: ' . tgl_start($go, $next));
    exit;
}

$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$s = (string)($method === 'POST' ? ($_POST['s'] ?? '') : ($_GET['s'] ?? ''));
if (!preg_match('/^[a-f0-9]{32}$/', $s)) $s = '';

$data = null;
if ($method === 'POST') {
    if (!same_origin_request()) { http_response_code(403); $back(is_logged_in() ? 'admin.php?tab=account&k=verknuepfungen' : 'admin.php', 'Anfrage abgelehnt (abgelaufenes Formular) – bitte noch einmal versuchen.'); }
    $data = tgl_decode_result((string)($_POST['r'] ?? ''));
    if ($data === null) { tgl_take_state($s); auth_register_fail(); $back(is_logged_in() ? 'admin.php?tab=account&k=verknuepfungen' : 'admin.php', 'Telegram-Anmeldung abgebrochen.'); }
} elseif (isset($_GET['hash'])) {   // Antwort als Parameter (wie beim Widget mit data-auth-url)
    $data = [];
    foreach ($_GET as $k => $v) if ($k !== 's') $data[(string)$k] = is_string($v) ? $v : '';
}

if ($data !== null) {
    if (vo_active()) $back('admin.php?tab=account&k=verknuepfungen', VO_MSG);   // „Ansicht als Rolle“: nichts verknüpfen (auch nicht per GET)
    $state = tgl_take_state($s);
    if (!$state) { auth_register_fail(); $back(is_logged_in() ? 'admin.php?tab=account&k=verknuepfungen' : 'admin.php', 'Die Anmeldung ist abgelaufen – bitte noch einmal versuchen.'); }
    [$to, $msg, $err] = tgl_finish($state, $data);
    $back($to, $msg, $err);
}

// Brücke: das Fragment (#tgAuthResult=…) liest nur der Browser – assets/js/tglogin.js legt es ins Formular und schickt es ab
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Anmeldung mit Telegram · GhostNode</title>
<meta name="robots" content="noindex">
<meta name="referrer" content="same-origin">
<?php echo emoji_favicon('sicherheit'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/hig.css">
<style>
body.tgl{padding:0;display:block}
.tgl-wrap{box-sizing:border-box;width:100%;padding:28px clamp(16px,4vw,64px) 60px}
.tgl-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.tgl-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.tgl-grid{grid-template-columns:minmax(0,1fr)}}
.tgl-grid>.sz-m{grid-column:span 2}
@media (max-width:519px){.tgl-grid>*{grid-column:1 / -1 !important}}
.tgl-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.tgl-card h1{margin:0 0 6px;font-size:1.5rem}
.tgl-muted{color:var(--text-muted);font-size:.85rem}
.tgl-card .btn{min-height:36px;margin-top:12px}@media (pointer:coarse){.tgl-card .btn{min-height:44px}}
.tgl-card a:focus-visible,.tgl-card .btn:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
.tgl-miss[hidden]{display:none}
</style></head><body class="tgl">
<main class="wrapper tgl-wrap" id="main">
<div class="tgl-grid nx-masonry">
<section class="tgl-card sz-m"><h1>Anmeldung mit Telegram</h1>
    <p class="tgl-muted" id="tglWait" role="status" aria-live="polite">Einen Moment – die Antwort von Telegram wird geprüft …</p>
    <p class="tgl-miss tgl-muted" id="tglMiss" hidden>Von Telegram kam keine Antwort an. Bitte noch einmal versuchen.</p>
    <noscript><p class="tgl-muted">Für die Anmeldung mit Telegram wird JavaScript gebraucht (nur unser eigenes Skript, nichts von Telegram).</p></noscript>
    <form method="post" action="auth-telegram.php" id="tglForm"><input type="hidden" name="s" value="<?php echo e($s); ?>"><input type="hidden" name="r" value="" id="tglR"></form>
    <a class="btn" href="admin.php">← Zur Anmeldung</a>
</section>
</div>
</main>
<script src="assets/js/tglogin.js" defer></script>
</body></html>
