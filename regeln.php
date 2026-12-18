<?php
declare(strict_types=1);
/**
 * 📜 Regeln – öffentliche, jugendfreie Regelseite der Webseite aus der Regel-Zentrale (inc/modules/regeln.php, Ziel „webseite“ + die
 * Ergänzungen der Dienste). Nie 18+: die 18+-Regeln stehen nur auf regeln18.php hinter dem vorhandenen Tor (Verified 18+).
 * <title>Regeln</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/regeln.php';

$allg = rz_compose('webseite');
$stand = rz_last_change('webseite');
$extra = [];
foreach (['mastodon', 'pixelfed', 'matrix', 'discord'] as $d) {
    $it = rz_set($d, 'sfw')['items'];
    if ($it) $extra[$d] = $it;
    $stand = max($stand, rz_set($d, 'sfw')['created']);
}
$card = function (array $items, string $cls = 'sz-m') {
    $h = '';
    foreach ($items as $it) {
        $h .= '<section class="rg-card ' . $cls . '"><h2>' . e(trim($it['icon'] . ' ' . ($it['titel'] !== '' ? $it['titel'] : 'Regel'))) . '</h2><p>' . nl2br(e($it['text']), false) . '</p>'
            . ($it['hint'] !== '' ? '<p class="rg-muted">' . nl2br(e($it['hint']), false) . '</p>' : '') . '</section>';
    }
    return $h;
};
header('Referrer-Policy: same-origin');
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Regeln · GhostNode</title>
<meta name="description" content="Die Regeln von GhostNode: allgemeiner Teil für alle Dienste und Ergänzungen für GhostSocials, GhostPictures, GhostChat und GhostBot.">
<?php echo emoji_favicon('📜'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.rg-wrap { padding-top: 20px; padding-bottom: 60px; }
.rg-eyebrow { color: var(--accent-cyan); font-size: .75rem; letter-spacing: 3px; font-weight: 700; }
.rg-wrap h1 { font-size: clamp(1.5rem, 3vw, 2.2rem); letter-spacing: 2px; overflow-wrap: anywhere; }
.rg-lead { color: var(--text-muted); max-width: 70ch; line-height: 1.55; margin: 8px 0 18px; }
.rg-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-bottom: 16px; }
.rg-grid > .rg-card { grid-column: span 2; }
.rg-grid > .rg-card.sz-s { grid-column: span 1; } .rg-grid > .rg-card.sz-l { grid-column: span 3; } .rg-grid > .rg-card.sz-xl { grid-column: 1 / -1; }
@media (max-width: 1100px) { .rg-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .rg-grid > .rg-card.sz-l, .rg-grid > .rg-card.sz-xl { grid-column: 1 / -1; } }
@media (max-width: 640px) { .rg-grid { grid-template-columns: minmax(0, 1fr); } .rg-grid > .rg-card, .rg-grid > .rg-card[class*="sz-"] { grid-column: 1 / -1; } }
.rg-card { min-width: 0; margin: 0; background: var(--panel-bg); border: 1px solid var(--border-color); border-radius: 10px; padding: 18px 20px; box-sizing: border-box; }
.rg-card h2 { font-size: 1rem; letter-spacing: 1px; color: var(--accent-cyan); margin: 0 0 8px; }
.rg-card p { line-height: 1.55; font-size: .92rem; margin: 0 0 8px; overflow-wrap: anywhere; }
.rg-muted { color: var(--text-muted); font-size: .85rem; }
.rg-sec { font-size: 1.05rem; color: var(--accent-gold); letter-spacing: 1px; margin: 22px 0 10px; }
.rg-card a, .rg-lead a { color: var(--accent-cyan); }
.rg-card a:focus-visible, .rg-lead a:focus-visible { outline: 2px solid var(--accent-cyan); outline-offset: 2px; }
</style>
</head>
<body>
<main class="wrapper rg-wrap" id="main">
    <div class="rg-eyebrow">GHOST NODE // REGELN</div>
    <h1>📜 Regeln</h1>
    <p class="rg-lead">Diese Regeln gelten für die Webseite und alle Dienste von GhostNode. Für einzelne Dienste kommen Ergänzungen dazu. <span data-no-i18n>Stand: <?php echo e(date('d.m.Y', $stand ?: time())); ?>.</span></p>
    <h2 class="rg-sec" id="allgemein"><span id="webseite"></span>Für alle Dienste</h2>
    <div class="rg-grid nx-masonry">
<?php echo $card($allg); ?>
    </div>
<?php foreach ($extra as $d => $items): ?>
    <h2 class="rg-sec" id="<?php echo e($d); ?>"><?php echo e(RZ_DIENSTE[$d][0] . ' ' . RZ_DIENSTE[$d][1]); ?></h2>
    <div class="rg-grid nx-masonry">
<?php echo $card($items); ?>
    </div>
<?php endforeach; ?>
    <p class="rg-muted">Verstoß gesehen? Melde ihn über die Melde-Funktion des Dienstes. Siehe auch <a href="impressum.php">Impressum</a> und <a href="datenschutz.php">Datenschutz</a>.</p>
</main>
<?php echo site_i18n_tags(); ?>
</body>
</html>
