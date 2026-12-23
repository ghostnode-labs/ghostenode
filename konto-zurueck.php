<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * „Das war ich nicht“: stellt ein Konto auf den Stand vor den letzten Änderungen zurück (inc/modules/kontoschutz.php). Kein Login nötig.
 *   <title>Konto zurückstellen</title>
 * Das Token steht im Fragment des Links (#t=…) – es landet weder in Zugriffs-Logs noch im Referer; assets/js/passwort-neu.js legt es ins
 * versteckte Feld. Ein Aufruf (GET) ändert nie etwas; erst der Knopf (POST mit CSRF-Token) stellt zurück. Der Link gibt keinen Zugang:
 * danach sind alle Geräte abgemeldet und es braucht Passwort und Faktor von vorher. Bremse je IP, gleiche Meldung für jeden ungültigen
 * Link, Referrer-Policy same-origin, no-store.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/pwlink.php';

header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst beim POST „Origin: null“
header('X-Robots-Tag: noindex');
ip_block_check();
auth_session();

$err = '';
$done = false;
$note = '';
$tok = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $tok = (string)($_POST['t'] ?? '');
    if (!same_origin_request()) {
        http_response_code(403);
        $err = 'Anfrage abgelehnt (abgelaufenes Formular) – bitte den Link aus der Nachricht noch einmal öffnen.';
    } elseif (pwl_rate_wait() > 0) {
        http_response_code(429);
        $err = 'Zu viele Versuche – bitte später noch einmal.';
    } else {
        try {
            $uid = ks_token_uid($tok);
            if ($uid > 0 && ks_restore($uid, 'Link „Das war ich nicht“', $note)) $done = true;
            else { pwl_rate_fail(); $err = KS_BAD_LINK; $tok = ''; }
        } catch (Throwable $e) {
            error_log('konto-zurueck: ' . get_class($e));   // nie das Token ins Log
            $err = 'Das hat gerade nicht geklappt – bitte noch einmal versuchen oder einem Admin Bescheid geben.';
        }
    }
}
if ($done || !preg_match('/^[A-Za-z0-9_-]{43}$/', $tok)) $tok = '';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Konto zurückstellen · GhostNode</title>
<meta name="robots" content="noindex">
<meta name="referrer" content="same-origin">
<?php echo emoji_favicon('passwort'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/hig.css">
<style>
body.kz{padding:0;display:block}
.kz-wrap{box-sizing:border-box;width:100%;padding:28px clamp(16px,4vw,64px) 60px}
.kz-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;max-width:36rem;margin:0 auto 16px;box-sizing:border-box}
.kz-card h1{margin:0 0 8px;font-size:1.5rem}.kz-muted{color:var(--text-muted);font-size:.9rem}
.kz-card .btn{min-height:36px;margin-top:14px}@media (pointer:coarse){.kz-card .btn{min-height:44px}}
.kz-card .btn:focus-visible,.kz-card input:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
.kz-err{border-color:var(--accent-red)}
.kz-miss[hidden]{display:none}
</style></head><body class="kz">
<main class="wrapper kz-wrap" id="main">
<?php if ($err !== ''): ?><div class="kz-card kz-err" role="alert"><?php echo e($err); ?></div><?php endif; ?>
<?php if ($done): ?>
<section class="kz-card" role="status"><h1>Konto zurückgestellt</h1>
    <?php if ($note !== ''): ?><p class="kz-muted" data-no-i18n><?php echo e($note); ?></p><?php endif; ?>
    <p class="kz-muted">Der vorherige Stand ist wiederhergestellt und alle Geräte sind abgemeldet. Melde dich mit deinem bisherigen Passwort und zweiten Faktor an und ändere danach dein Passwort.</p>
    <a class="btn btn-gold" href="admin.php">Zur Anmeldung</a></section>
<?php else: ?>
<section class="kz-card"><h1>Das war ich nicht</h1>
    <p class="kz-muted">Damit stellst du dein Konto auf den Stand vor den letzten Änderungen zurück: E-Mail, Authenticator-App, Passkeys, Wiederherstellungscodes, Passwort und Verknüpfungen. Seitdem hinzugefügte Faktoren werden entfernt und alle Geräte abgemeldet. Zugang bekommst du dadurch nicht – dafür brauchst du dein bisheriges Passwort und deinen Faktor.</p>
    <p class="kz-miss kz-muted" id="pwnMiss" hidden>Im Link fehlt der Code. Bitte öffne den Link aus der Nachricht vollständig.</p>
    <form method="post" action="konto-zurueck.php" autocomplete="off">
        <input type="hidden" name="t" id="pwnT" value="<?php echo e($tok); ?>">
        <noscript><label>Code aus dem Link (alles nach „#t=“) <input type="text" name="t" maxlength="64" spellcheck="false" autocomplete="off"></label></noscript>
        <button type="submit" class="btn btn-gold">Vorherigen Stand wiederherstellen</button>
    </form>
</section>
<?php endif; ?>
</main>
<script src="assets/js/passwort-neu.js"></script>
<?php echo site_i18n_tags(); ?>
</body></html>
