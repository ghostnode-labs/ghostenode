<?php
declare(strict_types=1);
/**
 * 9.4 📜 Community-Regeln 18+ – eine Stelle für VRC Nexus (18+-Zentrale), Nexus Web, Discord-Bot und Webseite.
 * <title>Community-Regeln 18+</title>
 * Nur angemeldet und mit „Verified 18+“ (botsso_verified18 → nx_nsfw_allowed; im Ein-Klick-Privat ebenfalls zu). Sonst ein neutraler Hinweis.
 * Inhalt: Regel-Zentrale (inc/modules/regeln.php, Ziele „webseite18“ + „webseite18pp“) – Texte schreibt die Besitzerin (feste Schlüssel, Grok-JSON),
 * Vorgabe sind die bisherigen Regeln aus inc/modules/adult94.php a94_rules(). Der Schutzsatz kommt per Code dazu. Das Tor oben bleibt unverändert.
 * 18++ (Kink) erscheint nur, wenn die eigene Rolle dafür existiert und passt (adult_pp_allowed aus inc/modules/adultpp.php) – sonst nie (fail closed).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/regeln.php';
require_once __DIR__ . '/inc/modules/botsso.php';

$me = current_user();
if (!$me) { header('Location: admin.php?next=regeln18.php'); exit; }
if (!botsso_verified18($me)) render_notice_page(403, '🔒', 'Nur mit Verified 18+', 'Diese Seite gibt es nur mit „Verified 18+“ (auf deinem Profil unter „Mein Bereich“ bestätigt) und eingeschaltetem NSFW – nicht im Privat-Modus.');
header('Referrer-Policy: same-origin');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Community-Regeln 18+ · GhostNode</title>
<meta name="robots" content="noindex">
<?php echo emoji_favicon('📜'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.r18{padding:0;display:block}
.r18-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.r18-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.r18-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.r18-grid{grid-template-columns:minmax(0,1fr)}}
.r18-grid>.sz-m{grid-column:span 2}.r18-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:519px){.r18-grid>*{grid-column:1 / -1 !important}}
.r18-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.r18-card h1{margin:0 0 6px;font-size:1.5rem}.r18-card h2{margin:0 0 8px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px}
.r18-card p{margin:0;line-height:1.6;overflow-wrap:anywhere}
.r18-muted{color:var(--text-muted);font-size:.85rem}
.r18-card a{color:var(--accent-cyan)}.r18-card a:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
</style></head><body class="r18">
<main class="wrapper r18-wrap" id="main">
<div class="r18-grid nx-masonry">
<section class="r18-card sz-xl">
    <h1>📜 Community-Regeln 18+</h1>
    <p class="r18-muted">Gilt überall bei GhostNode: VRC Nexus, Nexus Web, 18+-Clubs, Sprachräume und der Discord-Bot. Wer den 18+-Bereich nutzt, akzeptiert diese Regeln.</p>
</section>
<?php
// Abschnitte: allgemeiner 18+-Teil, dann je Dienst (nur mit Text) – leere Schlüssel erscheinen hier nie (Platzhalter nur in der Zentrale)
$secs = [['allgemein', '18', '']];
foreach (['darkroom' => 'GhostStrip', 'matrix' => 'GhostChat – 🔞-Räume', 'discord' => 'GhostBot – 18+-Bereich', 'ghost18' => 'Ghost18 / GhostSex'] as $d => $label) $secs[] = [$d, '18', $label];
require_once __DIR__ . '/inc/modules/adultpp.php';
if (adult_pp_allowed($me)) $secs[] = ['allgemein', '18pp', '18++ (Kink)'];
$n = 0;
foreach ($secs as [$d, $b, $label]):
    $rules = rz_panic() ? [] : array_values(array_filter(rz18_items($d, $b), fn($it) => $it['text'] !== ''));
    if (!$rules) continue;
    if ($label !== ''): ?>
<section class="r18-card sz-xl"><h2><?php echo e($label); ?></h2></section>
<?php endif;
    foreach ($rules as $i => $it): $n++; ?>
<section class="r18-card <?php echo count($rules) % 2 && $i === count($rules) - 1 ? 'sz-xl' : 'sz-m'; ?>" id="r<?php echo $n; ?>">
    <h2><?php echo e($it['icon']) . ' ' . $n . '. ' . e($it['titel']); ?></h2>
    <p><?php echo nl2br(e($it['text']), false); ?></p>
</section>
<?php endforeach; endforeach; ?>
<section class="r18-card sz-xl" id="schutz">
    <h2>🛑 <?php echo e(RZ_18_SCHUTZ_TITEL); ?></h2>
    <p><?php echo e(RZ_18_SCHUTZ); ?></p>
</section>
<section class="r18-card sz-xl">
    <p class="r18-muted"><a href="daten18.php">🔒 Privatsphäre & Daten (Ein-Klick-Privat, Export, Löschen)</a> · <a href="me.php#age">🪪 Mein Altersstatus</a></p>
</section>
</div>
</main>
</body></html>
