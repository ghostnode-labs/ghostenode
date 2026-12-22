<?php
declare(strict_types=1);
/**
 * 📜 Regeln – öffentliche, jugendfreie Regelseite der Webseite aus der Regel-Zentrale (inc/modules/regeln.php, Ziel „webseite“ + die
 * Ergänzungen der Dienste). Nie 18+: die 18+-Regeln stehen nur auf regeln18.php hinter dem vorhandenen Tor (Verified 18+).
 * Sprachen wie das Sprachmenü (de, en, fr, ja): die Seite kennt die Wahl nur im Browser (site-i18n.js setzt <html lang>), darum steht jede Regel in
 * allen Sprachen da und CSS zeigt die passende (sonst Deutsch). Fehlt eine Übersetzung → deutscher Text; veraltet → Übersetzung mit Hinweis.
 * <title>Regeln</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/regeln.php';

$allg = ['de' => rz_compose_lang('webseite', 'de')];
foreach (RZ_TR_SPRACHEN as $l) $allg[$l] = rz_compose_lang('webseite', $l);
$stand = rz_last_change('webseite');
$extra = [];
foreach (['mastodon', 'pixelfed', 'matrix', 'discord'] as $d) {
    $it = rz_set($d, 'sfw')['items'];
    if ($it) { $extra[$d] = ['de' => rz_tr_apply($it, $d, 'sfw', 'de')]; foreach (RZ_TR_SPRACHEN as $l) $extra[$d][$l] = rz_tr_apply($it, $d, 'sfw', $l); }
    $stand = max($stand, rz_set($d, 'sfw')['created']);
}
// (Karten werden unten nach $card gebaut)
$missing = [];   // Sprachen, in denen mindestens eine Regel noch deutsch ist
$card = function (array $byLang, string $cls = 'sz-m') use (&$missing) {
    $h = '';
    foreach ($byLang['de'] as $i => $de) {
        $h .= '<section class="rg-card ' . $cls . '">';
        foreach ($byLang as $l => $items) {
            $it = $items[$i] ?? $de;
            if (($it['tr'] ?? '') === 'fehlt') $missing[$l] = true;
            $h .= '<div class="rz-v rz-v-' . e($l) . '" lang="' . e($l) . '"><div lang="' . e($it['lang'] ?? 'de') . '" data-no-i18n><h2>' . e(trim($it['icon'] . ' ' . ($it['titel'] !== '' ? $it['titel'] : 'Regel'))) . '</h2><p>' . nl2br(e($it['text']), false) . '</p>'
                . ($it['hint'] !== '' ? '<p class="rg-muted">' . nl2br(e($it['hint']), false) . '</p>' : '') . '</div>'
                . (($it['tr'] ?? '') === 'veraltet' ? '<p class="rg-muted rz-alt">Übersetzung veraltet – maßgeblich ist die deutsche Fassung.</p>' : '') . '</div>';
        }
        $h .= '</section>';
    }
    return $h;
};
$body = $card($allg);
$bodyExtra = [];
foreach ($extra as $d => $items) $bodyExtra[$d] = $card($items);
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
/* Sprache: <html lang> (site-i18n.js) wählt die Fassung; ohne passende Sprache Deutsch */
.rz-v { display: none; }
html:not([lang="en"]):not([lang="fr"]):not([lang="ja"]) .rz-v-de, html[lang="en"] .rz-v-en, html[lang="fr"] .rz-v-fr, html[lang="ja"] .rz-v-ja { display: block; }
</style>
</head>
<body>
<main class="wrapper rg-wrap" id="main">
    <div class="rg-eyebrow">GHOST NODE // REGELN</div>
    <h1>📜 Regeln</h1>
    <p class="rg-lead">Diese Regeln gelten für die Webseite und alle Dienste von GhostNode. Für einzelne Dienste kommen Ergänzungen dazu. <span data-no-i18n>Stand: <?php echo e(date('d.m.Y', $stand ?: time())); ?>.</span></p>
<?php foreach (RZ_TR_SPRACHEN as $l) if (!empty($missing[$l])): ?>
    <p class="rg-muted rz-v rz-v-<?php echo e($l); ?>">Einige Regeln sind noch nicht übersetzt – dort steht der deutsche Text.</p>
<?php endif; ?>
    <h2 class="rg-sec" id="allgemein"><span id="webseite"></span>Für alle Dienste</h2>
    <div class="rg-grid nx-masonry">
<?php echo $body; ?>
    </div>
<?php foreach ($extra as $d => $items): ?>
    <h2 class="rg-sec" id="<?php echo e($d); ?>"><?php echo ($d === 'darkroom' ? gn_img('z1', 26) : ($d === 'ghost18' ? gn_img('z2', 26) : gn_icon_html(RZ_DIENSTE[$d][0], 'rz:' . $d, 26))) . ' ' . e(RZ_DIENSTE[$d][1]); ?></h2>
    <div class="rg-grid nx-masonry">
<?php echo $bodyExtra[$d]; ?>
    </div>
<?php endforeach; ?>
    <p class="rg-muted">Verstoß gesehen? Melde ihn über die Melde-Funktion des Dienstes. Siehe auch <a href="impressum.php">Impressum</a> und <a href="datenschutz.php">Datenschutz</a>.</p>
</main>
<?php echo site_i18n_tags(); ?>
</body>
</html>
