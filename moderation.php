<?php
declare(strict_types=1);
/**
 * 9.4 Moderations-Hinweise – Transparenz für die betroffene Person.
 * <title>Moderations-Hinweise</title>
 *   moderation.php      was die (automatische) Moderation zu deinen Inhalten gemacht hat: Art, Bereich, Grund, Stand, Entscheidung;
 *                       Einspruch gegen eine Ablehnung (einmal, innerhalb von 30 Tagen).
 * Es erscheinen nur die eigenen Einträge – nie die anderer Personen, nie Prüfer-Details (z. B. welches Wort getroffen hat).
 * Logik: inc/modules/automod.php.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/automod.php';
require_once __DIR__ . '/inc/modules/nexuswarn.php';   // nw_rate_over

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
if (!$uid) { header('Location: admin.php?next=' . urlencode('moderation.php')); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();
    try {
        if (($_POST['action'] ?? '') !== 'appeal') throw new AmError('Unbekannte Aktion.');
        if (nw_rate_over('am|' . $uid, 6)) throw new AmError('Zu viele Aktionen – bitte kurz warten.');
        $_SESSION['am_flash'] = ['ok', am_appeal((int)($_POST['id'] ?? 0), $uid, (string)($_POST['text'] ?? ''))];
    } catch (AmError $e) { $_SESSION['am_flash'] = ['err', $e->getMessage()]; }
    header('Location: moderation.php'); exit;
}
$msg = $_SESSION['am_flash'] ?? null; unset($_SESSION['am_flash']);
$list = am_notices($uid);
am_mark_seen($uid);
header('Referrer-Policy: strict-origin-when-cross-origin');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Moderations-Hinweise · GhostNode</title>
<meta name="robots" content="noindex">
<?php echo emoji_favicon('moderation'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.amp{padding:0;display:block}
.amp-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.amp-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.amp-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.amp-grid{grid-template-columns:minmax(0,1fr)}}
.amp-grid>.sz-s{grid-column:span 1}.amp-grid>.sz-m{grid-column:span 2}.amp-grid>.sz-l{grid-column:span 3}.amp-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.amp-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.amp-grid>*{grid-column:1 / -1 !important}}
.amp-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.amp-card h1{margin:0 0 6px;font-size:1.5rem}.amp-card h2{margin:0 0 8px;font-size:1rem;color:var(--accent-gold);overflow-wrap:anywhere}
.amp-muted{color:var(--text-muted);font-size:.85rem}
.amp-tag{font-size:.78rem;padding:2px 8px;border:1px solid currentColor;border-radius:6px;white-space:nowrap;color:var(--accent-cyan)}
.amp-tag.open{color:var(--accent-gold)}.amp-tag.rejected{color:var(--accent-red)}.amp-tag.approved{color:var(--accent-green)}
.amp-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:6px}
.amp-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 12px;margin:8px 0;font-size:.9rem}.amp-dl dt{color:var(--text-muted)}.amp-dl dd{margin:0;overflow-wrap:anywhere}
.amp-text{margin:8px 0;padding:6px 10px;border-left:3px solid var(--accent-cyan);overflow-wrap:anywhere;font-size:.9rem;white-space:pre-wrap}
.amp-form label{display:flex;flex-direction:column;gap:5px;font-size:.85rem;color:var(--text-muted)}.amp-form textarea{width:100%;box-sizing:border-box;min-height:72px}
.amp-msg{padding:12px 16px;border:1px solid var(--accent-green)}.amp-msg.err{border-color:var(--accent-red)}
</style></head><body class="amp">
<main class="wrapper amp-wrap" id="main">
<div class="amp-grid nx-masonry">
<?php if ($msg): ?><div class="amp-card sz-xl amp-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo e($msg[1]); ?></div><?php endif; ?>
<section class="amp-card sz-xl"><h1>Moderations-Hinweise</h1>
    <p class="amp-muted" style="margin:0">Hier steht, wenn die Moderation einen deiner Inhalte (Rückmeldungen, „Über mich“-Text, Beiträge in Community-Räumen) markiert, zurückgehalten oder ausgeblendet hat – mit Grund und Stand.
    Die automatischen Regeln löschen und sperren nie selbst: Ein Mensch entscheidet. Gegen eine Ablehnung kannst du einmal innerhalb von <?php echo AM_APPEAL_DAYS; ?> Tagen Einspruch einlegen; darüber entscheidet, wenn möglich, eine andere Person.</p></section>
<?php if (!$list): ?><section class="amp-card sz-xl"><p class="amp-muted" style="margin:0">Keine Hinweise – zu deinen Inhalten gab es nichts.</p></section><?php endif; ?>
<?php foreach ($list as $n): ?>
<article class="amp-card sz-m">
    <div class="amp-row"><span class="amp-tag <?php echo e($n['status']); ?>"><?php echo e($n['status_text']); ?></span><?php if (!$n['seen']): ?><span class="amp-tag open">neu</span><?php endif; ?><span class="amp-muted"><?php echo e(date('d.m.Y H:i', $n['created'])); ?></span></div>
    <h2><?php echo e($n['kind']); ?> · <span data-no-i18n><?php echo e($n['scope']); ?></span></h2>
    <dl class="amp-dl"><dt>Maßnahme</dt><dd><?php echo e($n['action_text']); ?></dd><dt>Grund</dt><dd><?php echo e($n['reason_text'] !== '' ? $n['reason_text'] : 'Entscheidung des Teams'); ?></dd>
    <?php if ($n['decision'] !== ''): ?><dt>Entscheidung</dt><dd data-no-i18n><?php echo e($n['decision']); ?></dd><?php endif; ?>
    <?php if ($n['appeal_status'] !== ''): ?><dt>Einspruch</dt><dd><?php echo e(['open' => 'liegt vor, wird geprüft', 'accepted' => 'angenommen', 'denied' => 'abgelehnt'][$n['appeal_status']] ?? ''); ?><?php echo $n['appeal_note'] !== '' ? ' – <span data-no-i18n>' . e($n['appeal_note']) . '</span>' : ''; ?></dd><?php endif; ?></dl>
    <?php if ($n['excerpt'] !== ''): ?><div class="amp-text" data-no-i18n><?php echo e($n['excerpt']); ?></div><?php endif; ?>
    <?php if ($n['can_appeal']): ?><form method="POST" action="moderation.php" class="amp-form"><input type="hidden" name="action" value="appeal"><input type="hidden" name="id" value="<?php echo (int)$n['id']; ?>">
        <label>Einspruch – warum ist die Entscheidung falsch?<textarea name="text" minlength="10" maxlength="1000" required></textarea></label><button class="btn btn-gold" style="margin-top:8px">Einspruch einlegen</button></form><?php endif; ?>
</article>
<?php endforeach; ?>
</div>
</main>
</body></html>
