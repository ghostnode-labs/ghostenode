<?php
declare(strict_types=1);
/**
 * 9.4 📜 Community-Regeln 18+ – eine Stelle für VRC Nexus (18+-Zentrale), Nexus Web, Discord-Bot und Webseite.
 * <title>Community-Regeln 18+</title>
 * Nur angemeldet und mit „Verified 18+“ (botsso_verified18 → nx_nsfw_allowed; im Ein-Klick-Privat ebenfalls zu). Sonst ein neutraler Hinweis.
 * Inhalt: Regel-Zentrale (inc/modules/regeln.php, Ziele „webseite18“ + „webseite18pp“) – Texte schreibt die Besitzerin (feste Schlüssel, Grok-JSON),
 * Vorgabe sind die bisherigen Regeln aus inc/modules/adult94.php a94_rules(). Der Schutzsatz kommt per Code dazu. Das Tor oben bleibt unverändert.
 * Sprachen wie das Sprachmenü (de, en, fr, ja; site-i18n.js setzt <html lang>): jede Regel steht in allen Sprachen da, CSS zeigt die passende (sonst
 * Deutsch). Überschriften, Schutzsatz und Rahmen übersetzt der Code (inc/modules/regeln.php RZ_18_*_TR) – nie im öffentlichen Wörterbuch site-dict.js.
 * Fehlt eine Übersetzung → deutscher Text; veraltet → Übersetzung mit Hinweis. Not-Aus → keine 18+-Regel in keiner Sprache.
 * 18++ (Kink) erscheint nur, wenn die eigene Rolle dafür existiert und passt (adult_pp_allowed aus inc/modules/adultpp.php) – sonst nie (fail closed).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/regeln.php';
require_once __DIR__ . '/inc/modules/botsso.php';

$me = current_user();
require_once __DIR__ . '/inc/modules/hebel18.php';
hb18_warn_exit($me, 'regeln18.php');   // 🔞 18+-Sperre Stufe 3: Gäste und Unverifizierte bekommen die Warnseite (kein Inhalt); sonst unverändert
if (!$me) { header('Location: admin.php?next=regeln18.php'); exit; }
if (!botsso_verified18($me)) render_notice_page(403, '🔒', 'Nur mit Verified 18+', 'Diese Seite gibt es nur mit „Verified 18+“ (auf deinem Profil unter „Mein Bereich“ bestätigt) und eingeschaltetem NSFW – nicht im Privat-Modus.');
header('Referrer-Policy: same-origin');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Community-Regeln 18+ · GhostNode</title>
<meta name="robots" content="noindex">
<?php echo emoji_favicon('changelog'); ?>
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
.rz-v{display:none}
html:not([lang="en"]):not([lang="fr"]):not([lang="ja"]) .rz-v-de,html[lang="en"] .rz-v-en,html[lang="fr"] .rz-v-fr,html[lang="ja"] .rz-v-ja{display:block}
.r18-card a{color:var(--accent-cyan)}.r18-card a:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
</style></head><body class="r18">
<main class="wrapper r18-wrap" id="main">
<div class="r18-grid nx-masonry">
<?php
$LANGS = array_keys(RZ_SPRACHEN);
$v = function (string $l, string $html, string $tl = ''): string { return '<div class="rz-v rz-v-' . e($l) . '" lang="' . e($tl !== '' ? $tl : $l) . '" data-no-i18n>' . $html . '</div>'; };
$T = fn(string $k, string $l) => RZ_18_SEITE_TR[$k][$l] ?? RZ_18_SEITE_TR[$k]['de'];
$hdr = '';
foreach ($LANGS as $l) $hdr .= $v($l, '<h1>' . gn_img('z9', 32) . ' ' . e($T('h1', $l)) . '</h1><p class="r18-muted">' . e($T('intro', $l)) . '</p>');
?>
<section class="r18-card sz-xl"><?php echo $hdr; ?></section>
<?php
// Abschnitte: allgemeiner 18+-Teil, dann je Dienst (nur mit Text) – leere Schlüssel erscheinen hier nie (Platzhalter nur in der Zentrale)
$secs = [['allgemein', '18', '']];
foreach (['darkroom', 'matrix', 'discord', 'ghost18'] as $d) $secs[] = [$d, '18', $d];
require_once __DIR__ . '/inc/modules/adultpp.php';
if (adult_pp_allowed($me)) $secs[] = ['allgemein', '18pp', '18pp'];
$n = 0; $missing = [];
foreach ($secs as [$d, $b, $label]):
    $by = [];
    foreach ($LANGS as $l) $by[$l] = rz_panic() ? [] : rz18_items_lang($d, $b, $l);
    $rules = $by['de'];
    if (!$rules) continue;
    if ($label !== ''): $lh = ''; foreach ($LANGS as $l) $lh .= $v($l, '<h2>' . e($T($label, $l)) . '</h2>'); ?>
<section class="r18-card sz-xl"><?php echo $lh; ?></section>
<?php endif;
    foreach ($rules as $i => $it): $n++; $ch = '';
        foreach ($LANGS as $l) {
            $x = $by[$l][$i] ?? $it;
            if (($x['tr'] ?? '') === 'fehlt') $missing[$l] = true;
            $ch .= '<div class="rz-v rz-v-' . e($l) . '" lang="' . e($l) . '"><div lang="' . e($x['lang'] ?? 'de') . '" data-no-i18n><h2>' . gn_sym((string)$x['icon']) . ' ' . $n . '. ' . e($x['titel']) . '</h2><p>' . nl2br(e($x['text']), false) . '</p></div>'
                . (($x['tr'] ?? '') === 'veraltet' ? '<p class="r18-muted" data-no-i18n>' . e($T('veraltet', $l)) . '</p>' : '') . '</div>';
        } ?>
<section class="r18-card <?php echo count($rules) % 2 && $i === count($rules) - 1 ? 'sz-xl' : 'sz-m'; ?>" id="r<?php echo $n; ?>"><?php echo $ch; ?></section>
<?php endforeach; endforeach;
$sh = '';
foreach ($LANGS as $l) $sh .= $v($l, '<h2>' . gn_ui('stopp') . ' ' . e($l === 'de' ? RZ_18_SCHUTZ_TITEL : RZ_18_SCHUTZ_TITEL_TR[$l]) . '</h2><p>' . e($l === 'de' ? RZ_18_SCHUTZ : RZ_18_SCHUTZ_TR[$l]) . '</p>'
    . (!empty($missing[$l]) ? '<p class="r18-muted">' . e($T('fehlt', $l)) . '</p>' : ''));
$fh = '';
foreach ($LANGS as $l) $fh .= $v($l, '<p class="r18-muted"><a href="daten18.php">' . e($T('daten', $l)) . '</a> · <a href="me.php#age">' . e($T('alter', $l)) . '</a></p>');
?>
<section class="r18-card sz-xl" id="schutz"><?php echo $sh; ?></section>
<section class="r18-card sz-xl"><?php echo $fh; ?></section>
</div>
</main>
</body></html>
