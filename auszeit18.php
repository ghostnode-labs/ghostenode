<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 🔒 18+-Auszeit – wieder öffnen + Schnittstelle für assets/js/auszeit18.js (Regeln: inc/modules/auszeit18.php). Selbst keine 18+-Seite:
 * zeigt nie 18+-Inhalt, nur ein Passwort-Feld (neutral, auch wenn ein Kind die Seite sieht).
 *   GET                     gesperrt → Formular „Wieder öffnen“; nicht gesperrt → daten18.php#auszeit
 *   POST action=open        Passwort → offen (Bremse: je Sperre + Login-Bremse je IP/Konto), danach zur 18+-Seite aus ?next (nur bekannte Seiten)
 *   POST action=g18f_revoke  eigene Freigaben zurücknehmen (geht auch gesperrt; Knopf nur für Personen mit einer Freigabe)
 *   POST ?a=ping            „Ich bin aktiv“ (nur bei echter Interaktion, höchstens 1/min, sonst 429) → {ok, locked, left, min}
 *   POST ?a=lock            Browser-Timer abgelaufen → sofort sperren
 * Jede POST-Anfrage: angemeldet, gleiche Herkunft + CSRF-Token.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/auszeit18.php';

header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
$me = current_user();
$a = (string)($_GET['a'] ?? '');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

if ($a !== '') {
    $out = function (int $code, array $j): void { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode($j, JSON_UNESCAPED_UNICODE); exit; };
    if (!$post) $out(405, ['ok' => false, 'error' => 'Nur per POST.']);
    if (!$me) $out(403, ['ok' => false, 'in' => false]);
    if (!same_origin_request()) $out(403, ['ok' => false, 'error' => 'Anfrage abgelehnt – bitte die Seite neu laden.']);
    if ($a === 'ping') { [$c, $j] = az18_ping($me); $out($c, $j); }
    if ($a === 'lock') { az18_lock($me, 'Browser-Timer abgelaufen'); $out(200, ['ok' => true, 'locked' => az18_blocked((int)$me['id'])]); }
    $out(400, ['ok' => false, 'error' => 'Unbekannte Aktion.']);
}

if (!$me) { header('Location: admin.php?next=auszeit18.php', true, 302); exit; }
guard_post();
$next = (string)($_POST['next'] ?? $_GET['next'] ?? '');
if (!in_array($next, AZ18_SCRIPTS, true) || $next === 'darkroom-gate.php') $next = '';
$msg = '';
require_once __DIR__ . '/inc/modules/ghost18.php';
if ($post) {
    try {
        if (($_POST['action'] ?? '') === 'g18f_revoke' && g18f_any_row((int)$me['id'])) {
            gwf_share_revoke_all($me);
            header('Location: auszeit18.php' . ($next !== '' ? '?next=' . rawurlencode($next) : ''), true, 303);
            exit;
        }
        if ((string)($_POST['action'] ?? '') !== 'open') throw new InvalidArgumentException('Unbekannte Aktion.');
        az18_reopen($me, (string)($_POST['pass'] ?? ''));
        header('Location: ' . ($next !== '' ? $next : 'daten18.php#auszeit'), true, 303);
        exit;
    } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
    catch (Throwable $e) { error_log('auszeit18: ' . get_class($e)); $msg = 'Gerade nicht möglich – bitte später erneut versuchen.'; }
}
if (!az18_blocked((int)$me['id'])) { header('Location: ' . ($next !== '' ? $next : 'daten18.php#auszeit'), true, 303); exit; }
$full = user_load((int)$me['id']) ?: $me;
$hasPw = az18_has_password($full);
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Wieder öffnen · GhostNode</title>
<meta name="robots" content="noindex">
<?php echo emoji_favicon('sicherheit'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.az18{padding:0;display:block}
.az18-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.az18-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.az18-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.az18-grid{grid-template-columns:minmax(0,1fr)}}
.az18-grid>.sz-m{grid-column:span 2}.az18-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:519px){.az18-grid>*{grid-column:1 / -1 !important}}
.az18-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.az18-card h1{margin:0 0 6px;font-size:1.5rem}
.az18-muted{color:var(--text-muted);font-size:.85rem;line-height:1.5}
.az18-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-top:12px}
.az18-row input[type=password]{flex:1;min-width:0;min-height:36px;box-sizing:border-box}
@media (max-width:519px){.az18-row input[type=password]{flex-basis:100%}}
.az18-msg{padding:10px 14px;border-left:3px solid #ff5c5c;background:rgba(255,92,92,.08);margin:12px 0 0;overflow-wrap:anywhere}
.az18-card a{color:var(--accent-cyan)}
.az18-card a:focus-visible,.az18-card button:focus-visible,.az18-card input:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
</style></head><body class="az18">
<main class="wrapper az18-wrap" id="main">
<div class="az18-grid nx-masonry">
<section class="az18-card sz-xl">
    <h1><?php echo gn_img('z8', 32); ?> Gesperrt nach Inaktivität</h1>
    <p class="az18-muted" style="margin:0">Dieser Bereich wurde nach längerer Zeit ohne Aktivität für diese Anmeldung gesperrt. Zum Wieder öffnen bitte dein Passwort eingeben.</p>
    <?php if ($msg !== ''): ?><p class="az18-msg" role="alert"><?php echo e($msg); ?></p><?php endif; ?>
    <?php if ($hasPw): ?>
    <form method="post" action="auszeit18.php" class="az18-row"><input type="hidden" name="action" value="open"><input type="hidden" name="next" value="<?php echo e($next); ?>">
        <input type="password" name="pass" required autocomplete="current-password" placeholder="Passwort" aria-label="Passwort">
        <button class="btn btn-gold">Wieder öffnen</button></form>
    <?php else: ?>
    <p class="az18-muted">Dein Konto hat kein eigenes Passwort – bitte abmelden und neu anmelden.</p>
    <?php endif; ?>
    <?php if (g18f_has_share($me)): ?>
    <form method="post" action="auszeit18.php" class="az18-row"><input type="hidden" name="action" value="g18f_revoke"><input type="hidden" name="next" value="<?php echo e($next); ?>">
        <button class="btn">Meine Freigaben zurücknehmen</button></form>
    <?php endif; ?>
    <p class="az18-muted"><a href="index.php">Zur Startseite</a></p>
</section>
</div>
</main>
</body></html>
