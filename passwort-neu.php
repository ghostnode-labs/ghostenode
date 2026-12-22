<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 🔑 Neues Passwort über einen Einmal-Link setzen (Links schickt ein Admin über „🔑 Neues Passwort senden“, inc/modules/pwlink.php).
 * <title>Neues Passwort</title>
 *   Das Token steht im Fragment des Links (passwort-neu.php#t=…) – der Browser schickt es nie per GET, es landet weder in Zugriffs-Logs noch
 *   im Referer. assets/js/passwort-neu.js legt es in das versteckte Feld und entfernt es aus der Adresszeile; ohne JavaScript kann man den
 *   Teil nach „#t=“ von Hand einfügen. Absenden nur per POST mit CSRF-Token (Gast-Sitzung), Bremse je IP, gleiche Meldung für jeden
 *   ungültigen Link (keine Konto-Aufzählung), Referrer-Policy same-origin (nie nach außen), no-store. Danach sind alle Sitzungen des Kontos beendet;
 *   2FA bleibt unverändert und wird beim nächsten Login verlangt.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/pwlink.php';

header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen/POST „Origin: null“ → Herkunftsprüfung lehnt ab; nach außen geht weiterhin nichts
header('X-Robots-Tag: noindex');
ip_block_check();
auth_session();   // Gast-Sitzung: nötig für das CSRF-Token des Formulars

$err = '';
$tok = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $tok = (string)($_POST['t'] ?? '');
    if (!same_origin_request()) {
        http_response_code(403);
        $err = 'Anfrage abgelehnt (abgelaufenes Formular) – bitte den Link aus der Nachricht noch einmal öffnen.';
    } else {
        try {
            pwl_redeem($tok, (string)($_POST['password'] ?? ''), (string)($_POST['password2'] ?? ''));
            header('Location: admin.php?msg=' . rawurlencode('Neues Passwort gesetzt – alle Geräte wurden abgemeldet. Bitte melde dich jetzt an' . ' (eine eingerichtete Zwei-Faktor-Anmeldung gilt weiter).'));
            exit;
        } catch (PwlError $e) {
            $err = $e->getMessage();
            if ($err === PWL_BAD_LINK || strpos($err, 'Zu viele') === 0) $tok = '';   // ungültiger Link: nicht wieder ins Formular
        } catch (Throwable $e) {
            error_log('passwort-neu: ' . get_class($e));   // nie Token oder Passwort ins Log
            $err = 'Das hat gerade nicht geklappt – bitte später noch einmal.';
        }
    }
}
if (!pwl_token_ok($tok)) $tok = '';
$pol = password_policy();
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Neues Passwort · GhostNode</title>
<meta name="robots" content="noindex">
<meta name="referrer" content="same-origin">
<?php echo emoji_favicon('passwort'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/hig.css">
<style>
body.pwn{padding:0;display:block}
.pwn-wrap{box-sizing:border-box;width:100%;padding:28px clamp(16px,4vw,64px) 60px}
.pwn-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.pwn-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.pwn-grid{grid-template-columns:minmax(0,1fr)}}
.pwn-grid>.sz-m{grid-column:span 2}.pwn-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:519px){.pwn-grid>*{grid-column:1 / -1 !important}}
.pwn-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.pwn-card h1{margin:0 0 6px;font-size:1.5rem}.pwn-card h2{margin:0 0 8px;font-size:1rem;color:var(--accent-gold)}
.pwn-muted{color:var(--text-muted);font-size:.85rem}
.pwn-form label{display:flex;flex-direction:column;gap:5px;font-size:.85rem;color:var(--text-muted);margin-top:10px}
.pwn-form input[type=password],.pwn-form input[type=text]{width:100%;box-sizing:border-box}
.pwn-form .btn{min-height:36px;margin-top:14px}@media (pointer:coarse){.pwn-form .btn{min-height:44px}}
.pwn-form .btn:focus-visible,.pwn-form input:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
.pwn-msg{padding:12px 16px;border:1px solid var(--accent-red)}
.pwn-miss[hidden]{display:none}
</style></head><body class="pwn">
<main class="wrapper pwn-wrap" id="main">
<div class="pwn-grid nx-masonry">
<?php if ($err !== ''): ?><div class="pwn-card sz-xl pwn-msg" role="alert"><?php echo e($err); ?></div><?php endif; ?>
<section class="pwn-card sz-m"><h1>Neues Passwort setzen</h1>
    <p class="pwn-muted" style="margin:0">Mit diesem Einmal-Link setzt du ein neues Passwort für deine GhostID. Der Link gilt 24 Stunden und nur einmal.
    Danach werden alle Geräte abgemeldet; eine eingerichtete Zwei-Faktor-Anmeldung bleibt bestehen und wird beim nächsten Login verlangt.</p>
    <p class="pwn-miss pwn-muted" id="pwnMiss" hidden>Im Link fehlt der Code. Bitte öffne den Link aus der Nachricht vollständig – oder bitte einen Admin um einen neuen.</p>
</section>
<section class="pwn-card sz-m">
    <form method="post" action="passwort-neu.php" class="pwn-form" autocomplete="off" id="pwnForm">
        <input type="hidden" name="t" id="pwnT" value="<?php echo e($tok); ?>">
        <noscript><label>Code aus dem Link (alles nach „#t=“)<input type="text" name="t" maxlength="64" spellcheck="false" autocomplete="off" value="<?php echo e($tok); ?>"></label></noscript>
        <label for="pwnP"><span>Neues Passwort <small>· <?php echo 'mind. ' . (int)$pol['min'] . ' Zeichen' . ($pol['classes'] ? ', ' . (int)$pol['classes'] . ' Zeichenarten' : ''); ?></small></span>
            <input type="password" id="pwnP" name="password" required minlength="<?php echo (int)$pol['min']; ?>" autocomplete="new-password"></label>
        <label for="pwnP2">Neues Passwort wiederholen
            <input type="password" id="pwnP2" name="password2" required minlength="<?php echo (int)$pol['min']; ?>" autocomplete="new-password"></label>
        <button type="submit" class="btn btn-gold">Passwort speichern</button>
    </form>
    <p class="pwn-muted">Nicht angefordert? Dann schließe diese Seite – dein bisheriges Passwort bleibt gültig – und gib einem Admin Bescheid.</p>
</section>
</div>
</main>
<script src="assets/js/passwort-neu.js"></script>
<?php echo site_i18n_tags(); ?>
</body></html>
