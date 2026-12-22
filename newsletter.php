<?php
declare(strict_types=1);
/**
 * 9.3 Creator-Newsletter – Anmeldung mit doppeltem Opt-in, Bestätigen, Abmelden mit einem Klick, Archiv.
 * <title>Creator-Newsletter</title>
 *   newsletter.php              Anmelden (angemeldet: Konto-Adresse oder andere; Gäste nur, wenn im Admin erlaubt) + Archiv
 *   newsletter.php?c=<token>    Bestätigungsseite – bestätigt erst per Knopf (POST), damit Link-Vorschauen nichts auslösen
 *   newsletter.php?u=<token>    Abmelden mit einem Klick (GET aus der Mail, POST für List-Unsubscribe-Post nach RFC 8058) – Adresse wird gelöscht
 *   newsletter.php?issue=N      eine versendete Ausgabe im Archiv
 * Logik: inc/modules/newsletter.php. Ausgaben schreiben: Admin → 📰 Newsletter (Recht newsletter.manage).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/newsletter.php';

header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen „Origin: null“ → guard_post lehnt ab; nach außen geht weiterhin nichts
header('Cache-Control: no-store');
$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
$msg = ''; $err = ''; $state = '';
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

// Abmelden mit einem Klick (Token aus der Mail); Mail-Programme schicken POST „List-Unsubscribe=One-Click“ ohne Herkunft/Cookie
if (isset($_GET['u'])) {
    $ok = news_unsubscribe_token((string)$_GET['u']);
    if ($post && isset($_POST['List-Unsubscribe'])) { http_response_code($ok ? 200 : 404); header('Content-Type: text/plain; charset=utf-8'); exit($ok ? 'abgemeldet' : 'unbekannt'); }
    $state = $ok ? 'unsub' : 'unsub_bad';
    if (!$ok) http_response_code(404);
} elseif (isset($_GET['c'])) {
    $tok = (string)$_GET['c'];
    if ($post) {
        if (!same_origin_request()) { http_response_code(403); exit('Anfrage abgelehnt (fremde Herkunft).'); }
        $state = news_confirm($tok) ? 'confirmed' : 'confirm_bad';
    } else $state = news_confirm_find($tok) ? 'confirm_ask' : 'confirm_bad';
    if ($state === 'confirm_bad') http_response_code(404);
} elseif ($post) {
    if (!same_origin_request()) { http_response_code(403); exit('Anfrage abgelehnt (fremde Herkunft).'); }
    try {
        if (($_POST['website'] ?? '') !== '') throw new NewsError('Anfrage abgelehnt.');   // Honigtopf-Feld für Bots
        if (($_POST['do'] ?? '') === 'off' && $uid) { news_unsubscribe_user($uid); $msg = 'Abgemeldet – deine Adresse ist gelöscht.'; }
        else {
            if (empty($_POST['consent'])) throw new NewsError('Bitte bestätige, dass du den Newsletter bekommen möchtest.');
            $msg = news_subscribe((string)($_POST['email'] ?? ''), $uid);
        }
    } catch (NewsError $e) { $err = $e->getMessage(); }
}
$cfg = news_cfg();
$sub = $uid ? news_sub_of_user($uid) : null;
$archive = news_archive();
$one = null;
if (isset($_GET['issue'])) { foreach ($archive as $a) if ((int)$a['id'] === (int)$_GET['issue']) $one = $a; if (!$one) http_response_code(404); }
$acctMail = $me ? (string)($me['email'] ?? '') : '';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $one ? e($one['subject']) . ' · ' : ''; ?>Creator-Newsletter · GhostNode</title>
<meta name="robots" content="<?php echo isset($_GET['u']) || isset($_GET['c']) ? 'noindex, nofollow' : 'index, follow'; ?>">
<?php echo emoji_favicon('newsletter'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.nl{padding:0;display:block}
.nl-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.nl-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.nl-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.nl-grid{grid-template-columns:minmax(0,1fr)}}
.nl-grid>.sz-s{grid-column:span 1}.nl-grid>.sz-m{grid-column:span 2}.nl-grid>.sz-l{grid-column:span 3}.nl-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.nl-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.nl-grid>*{grid-column:1 / -1 !important}}
.nl-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.nl-card h1{margin:0 0 6px;font-size:1.5rem;overflow-wrap:anywhere}.nl-card h2{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);overflow-wrap:anywhere}
.nl-muted{color:var(--text-muted);font-size:.85rem}
.nl-form{display:flex;flex-direction:column;gap:12px}.nl-form label{display:flex;flex-direction:column;gap:5px;font-size:.85rem;color:var(--text-muted)}
.nl-form input[type=email]{width:100%;box-sizing:border-box;min-height:36px}
.nl-form .chk{flex-direction:row;align-items:flex-start;gap:8px;color:inherit;font-size:.9rem;line-height:1.45}
.nl-hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.nl-msg{border-color:var(--accent-green)}.nl-msg.err{border-color:var(--accent-red)}
.nl-issue{line-height:1.6;overflow-wrap:anywhere}.nl-issue a{color:var(--accent-cyan)!important}
.nl-list a{display:flex;justify-content:space-between;gap:10px;padding:8px 0;min-height:28px;border-bottom:1px solid var(--border-color);color:inherit;text-decoration:none}
.nl-list a:hover,.nl-list a:focus-visible{color:var(--accent-cyan)}
</style></head><body class="nl">
<main class="wrapper nl-wrap" id="main">
<div class="nl-grid nx-masonry">
<?php if ($state !== ''): ?>
<section class="nl-card sz-xl<?php echo in_array($state, ['unsub', 'confirmed'], true) ? ' nl-msg' : ''; ?>" role="status">
<?php if ($state === 'unsub'): ?><h1>Abgemeldet</h1><p>Du bekommst keine Newsletter mehr. Deine Adresse ist gelöscht.</p>
<?php elseif ($state === 'unsub_bad'): ?><h1>Abmelde-Link ungültig</h1><p class="nl-muted">Dieser Link ist ungültig oder die Adresse ist schon abgemeldet. Angemeldet kannst du den Newsletter auch unter <a href="me.php?tab=notes#newsletter">Mein Bereich</a> abbestellen.</p>
<?php elseif ($state === 'confirm_ask'): ?><h1>Anmeldung bestätigen</h1><p>Möchtest du den Creator-Newsletter von GhostNode bekommen?</p>
    <form method="POST" action="newsletter.php?c=<?php echo e(rawurlencode((string)$_GET['c'])); ?>"><button class="btn btn-gold">Ja, Anmeldung bestätigen</button></form>
    <p class="nl-muted">Warst du das nicht? Dann schließe diese Seite einfach – ohne Bestätigung wird die Adresse nach 48 Stunden gelöscht.</p>
<?php elseif ($state === 'confirmed'): ?><h1>Bestätigt</h1><p>Danke! Ab jetzt bekommst du den Creator-Newsletter. Abmelden kannst du dich mit dem Link in jeder Mail.</p>
<?php else: ?><h1>Link ungültig oder abgelaufen</h1><p class="nl-muted">Bestätigungslinks gelten 48 Stunden. Melde dich einfach noch einmal an.</p><?php endif; ?>
</section>
<?php endif; ?>

<?php if ($one): ?>
<article class="nl-card sz-xl"><p><a class="btn btn-sm" href="newsletter.php">← Newsletter</a></p><h1 data-no-i18n><?php echo e($one['subject']); ?></h1>
<p class="nl-muted"><?php echo e(date('d.m.Y', (int)$one['finished'])); ?></p><div class="nl-issue" data-no-i18n><?php echo news_md_html((string)$one['body']); ?></div></article>
<?php elseif (isset($_GET['issue'])): ?>
<section class="nl-card sz-xl"><h1>Ausgabe nicht gefunden</h1><a class="btn" href="newsletter.php">← Newsletter</a></section>
<?php endif; ?>

<section class="nl-card sz-m">
    <h1>Creator-Newsletter</h1>
    <p>Neuigkeiten für Creator: neue Werkzeuge in VRC Nexus, Unity-Helfer, Plugins im Marktplatz und Events. Selten, ohne Werbung, ohne Öffnungs- oder Klick-Tracking.</p>
    <?php if ($msg !== ''): ?><p class="nl-card nl-msg" role="status">✓ <?php echo e($msg); ?></p><?php endif; ?>
    <?php if ($err !== ''): ?><p class="nl-card nl-msg err" role="alert"><?= gn_ui('warnung') ?> <?php echo e($err); ?></p><?php endif; ?>
    <?php if ($sub && $sub['status'] === 'active'): ?>
        <p>✓ Du bist angemeldet mit <code data-no-i18n><?php echo e($sub['email']); ?></code>.</p>
        <form method="POST"><button class="btn" name="do" value="off">Abbestellen</button></form>
    <?php elseif (!$uid && !$cfg['guests']): ?>
        <p class="nl-muted">Gerade nur für angemeldete Konten.</p><a class="btn btn-gold" href="admin.php?next=newsletter.php">Anmelden</a>
    <?php else: ?>
        <?php if ($sub && $sub['status'] === 'pending'): ?><p>Wartet auf deine Bestätigung – schau in dein Postfach (<code data-no-i18n><?php echo e($sub['email']); ?></code>).</p><?php endif; ?>
        <form method="POST" class="nl-form">
            <label>E-Mail-Adresse<input type="email" name="email" required maxlength="190" autocomplete="email" value="<?php echo e($sub['email'] ?? $acctMail); ?>"></label>
            <label class="nl-hp" aria-hidden="true">Webseite<input type="text" name="website" tabindex="-1" autocomplete="off"></label>
            <label class="chk"><input type="checkbox" name="consent" value="1" required> <span>Ich möchte den Creator-Newsletter per E-Mail bekommen. Abmelden geht jederzeit mit einem Klick.</span></label>
            <div><button class="btn btn-gold" name="do" value="on">Abonnieren</button></div>
        </form>
    <?php endif; ?>
</section>
<section class="nl-card sz-m"><h2>So gehen wir mit deiner Adresse um</h2>
    <ul class="nl-muted" style="margin:0;padding-left:18px;line-height:1.6">
        <li>Doppeltes Opt-in: erst nach dem Klick auf den Bestätigungslink bekommst du Ausgaben. Unbestätigte Adressen werden nach 48 Stunden gelöscht.</li>
        <li>Gespeichert werden nur deine E-Mail-Adresse, bei Konten die Konto-Nummer, und wann du dich angemeldet und bestätigt hast – keine IP-Adresse, kein Tracking.</li>
        <li>Jede Mail hat einen Abmelde-Link; abmelden löscht die Adresse sofort. Angemeldet auch unter <a href="me.php?tab=notes#newsletter">Mein Bereich</a>.</li>
        <li>Mehr dazu in der <a href="datenschutz.php">Datenschutzerklärung</a>.</li>
    </ul>
</section>
<section class="nl-card sz-xl"><h2>Archiv</h2>
<?php if (!$archive): ?><p class="nl-muted" style="margin:0">Noch keine Ausgaben verschickt.</p><?php else: ?><div class="nl-list">
<?php foreach ($archive as $a): ?><a href="newsletter.php?issue=<?php echo (int)$a['id']; ?>"><span data-no-i18n><?php echo e($a['subject']); ?></span><span class="nl-muted"><?php echo e(date('d.m.Y', (int)$a['finished'])); ?></span></a><?php endforeach; ?>
</div><?php endif; ?>
</section>
</div>
</main>
</body></html>
