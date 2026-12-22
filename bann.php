<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.6 GhostNode-Bann – Hinweis für die betroffene Person.
 * <title>Gesperrt</title>
 *   Erreichbar nach einer Anmeldung mit RICHTIGEM Passwort auf einem gebannten/gesperrten Konto (Sitzungs-Merker ban_view, 30 Minuten)
 *   – zeigt Art (dauerhaft/zeitlich), Grund, Ende und erlaubt einmal einen Einspruch (innerhalb von 30 Tagen).
 *   Nie sichtbar: interne Notizen, wer gebannt hat, verknüpfte Konten. Logik: inc/modules/bans.php.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/bans.php';
require_once __DIR__ . '/inc/modules/nexuswarn.php';   // nw_rate_over

header('Cache-Control: no-store');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Robots-Tag: noindex');
if (auth_has_cookie()) auth_session();
$v = (session_status() === PHP_SESSION_ACTIVE) ? ($_SESSION['ban_view'] ?? null) : null;
if (!is_array($v) || time() - (int)($v['t'] ?? 0) > 1800) { unset($_SESSION['ban_view']); $v = null; }
$b = $v ? ban_get((int)$v['ban']) : null;
$uid = (int)($v['uid'] ?? 0);
if ($b && (!ban_active_for_user($uid) || (int)ban_active_for_user($uid)['id'] !== (int)$b['id'])) {   // inzwischen aufgehoben/abgelaufen
    unset($_SESSION['ban_view']);
    header('Location: admin.php?error=' . urlencode('Die Sperre ist vorbei – bitte neu anmelden.')); exit;
}

$msg = null;
if ($b && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!same_origin_request()) { http_response_code(403); exit('Anfrage abgelehnt – bitte die Seite neu laden.'); }
    try {
        if (nw_rate_over('bann|' . $uid, 5)) throw new BanError('Zu viele Versuche – bitte kurz warten.');
        $msg = ['ok', ban_appeal((int)$b['id'], $uid, (string)($_POST['text'] ?? ''))];
        $b = ban_get((int)$b['id']);
    } catch (BanError $e) { $msg = ['err', $e->getMessage()]; }
}
$p = $b ? ban_public($b) : null;
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Konto gesperrt · GhostNode</title>
<meta name="robots" content="noindex">
<?php echo emoji_favicon('bann'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.bnp{padding:0;display:block}
.bnp-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.bnp-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.bnp-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.bnp-grid{grid-template-columns:minmax(0,1fr)}}
.bnp-grid>.sz-s{grid-column:span 1}.bnp-grid>.sz-m{grid-column:span 2}.bnp-grid>.sz-l{grid-column:span 3}.bnp-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.bnp-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.bnp-grid>*{grid-column:1 / -1 !important}}
.bnp-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.bnp-card h1{margin:0 0 6px;font-size:1.5rem}.bnp-card h2{margin:0 0 8px;font-size:1rem;color:var(--accent-gold)}
.bnp-muted{color:var(--text-muted);font-size:.85rem}
.bnp-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:6px 14px;margin:8px 0;font-size:.95rem}.bnp-dl dt{color:var(--text-muted)}.bnp-dl dd{margin:0;overflow-wrap:anywhere}
.bnp-form label{display:flex;flex-direction:column;gap:5px;font-size:.85rem;color:var(--text-muted)}.bnp-form textarea{width:100%;box-sizing:border-box;min-height:110px}
.bnp-form .btn{min-height:36px;margin-top:8px}@media (pointer:coarse){.bnp-form .btn{min-height:44px}}
.bnp-msg{padding:12px 16px;border:1px solid var(--accent-green)}.bnp-msg.err{border-color:var(--accent-red)}
</style></head><body class="bnp">
<main class="wrapper bnp-wrap" id="main">
<div class="bnp-grid nx-masonry">
<?php if ($msg): ?><div class="bnp-card sz-xl bnp-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo e($msg[1]); ?></div><?php endif; ?>
<?php if (!$p): ?>
<section class="bnp-card sz-xl"><h1>Konto gesperrt</h1>
    <p class="bnp-muted" style="margin:0">Hier siehst du nach der Anmeldung, warum dein Konto gesperrt ist und bis wann. Bitte <a href="admin.php">melde dich an</a> – mit deinem Passwort.</p></section>
<?php else: ?>
<section class="bnp-card sz-xl"><h1><?= gn_ui('verboten') ?> <?php echo $p['kind'] === 'perm' ? 'Dein Konto ist gebannt' : 'Dein Konto ist vorübergehend gesperrt'; ?></h1>
    <p class="bnp-muted" style="margin:0">Das gilt für alle GhostNode-Dienste: Webseite, Nexus, Discord, Mastodon, Mail, Sprachräume und Gameserver-Panel.
    <?php echo $p['kind'] === 'temp' ? 'Nach dem Ende wirst du automatisch wieder freigeschaltet.' : ''; ?></p></section>
<section class="bnp-card sz-m"><h2>Was gilt</h2>
    <dl class="bnp-dl"><dt>Art</dt><dd><?php echo $p['kind'] === 'perm' ? 'Dauerhafter Bann' : 'Zeitliche Sperre'; ?></dd>
    <dt>Grund</dt><dd><?php echo e($p['category']); ?></dd>
    <dt>Erklärung</dt><dd data-no-i18n><?php echo e($p['reason']); ?></dd>
    <dt>Seit</dt><dd><?php echo e(date('d.m.Y H:i', $p['start'])); ?></dd>
    <dt>Ende</dt><dd><?php echo $p['kind'] === 'perm' ? 'kein Ende' : e(date('d.m.Y H:i', $p['end'])); ?></dd></dl></section>
<section class="bnp-card sz-m"><h2>Einspruch</h2>
<?php if ($p['appeal_state'] === 'open'): ?>
    <p style="margin:0">Dein Einspruch liegt vor und wird geprüft.</p>
<?php elseif ($p['appeal_state'] !== ''): ?>
    <p style="margin:0">Dein Einspruch wurde <?php echo $p['appeal_state'] === 'accepted' ? 'angenommen' : 'abgelehnt'; ?>.</p>
    <?php if ($p['appeal_answer'] !== ''): ?><p class="bnp-muted" data-no-i18n><?php echo e($p['appeal_answer']); ?></p><?php endif; ?>
<?php elseif ($p['can_appeal']): ?>
    <form method="POST" action="bann.php" class="bnp-form"><label>Warum ist die Entscheidung falsch? (einmal möglich, innerhalb von <?php echo BAN_APPEAL_DAYS; ?> Tagen)
        <textarea name="text" minlength="20" maxlength="2000" required></textarea></label><button class="btn btn-gold">Einspruch einlegen</button></form>
<?php else: ?>
    <p class="bnp-muted" style="margin:0">Ein Einspruch ist hier nicht mehr möglich. Bei Fragen schreib an die Kontaktadresse der Webseite.</p>
<?php endif; ?>
</section>
<?php endif; ?>
</div>
</main>
</body></html>
