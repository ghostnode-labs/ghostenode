<?php
declare(strict_types=1);
/**
 * Impressum (§ 5 DDG, § 18 Abs. 2 MStV) für die Webseite, alle internen Dienste und die externen Auftritte (YouTube, Instagram …).
 * Der Text ist in der Zentrale bearbeitbar (Reiter „📜 Rechtstexte“, inc/modules/legal.php); Name, Anschrift, Kontakt und Hoster kommen
 * aus den Datenschutz-Einstellungen – nie aus dem Code. Fehlt etwas, steht dort „… werden ergänzt“.
 * <title>Impressum</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/modules/privacy.php';   // lädt auch inc/core/auth.php
require_once __DIR__ . '/inc/modules/legal.php';
auth_require_setup();

$pv = privacy_settings();
$complete = privacy_controller_complete($pv);
$lu = setting('legal_updated', '');
$stand = $lu !== '' ? (strtotime($lu) ?: time()) : (int)(@filemtime(__FILE__) ?: time());
$body = legal_fill(legal_md(legal_impressum_text(), 2), $pv);
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Impressum · GhostNode</title>
<meta name="description" content="Impressum von GhostNode Labs: Anbieter, Kontakt und Geltungsbereich für die Webseite, die Dienste und die Auftritte auf anderen Plattformen.">
<?php echo emoji_favicon('impressum'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.ds-wrap { padding-top: 20px; padding-bottom: 60px; }
.ds-eyebrow { color: var(--accent-cyan); font-size: .75rem; letter-spacing: 3px; font-weight: 700; }
.ds-wrap h1 { font-size: clamp(1.5rem, 3vw, 2.2rem); letter-spacing: 2px; overflow-wrap: anywhere; }
.ds-lead { color: var(--text-muted); max-width: 70ch; line-height: 1.55; margin: 8px 0 18px; }
.ds-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
.ds-grid > .ds-card { grid-column: span 2; }
.ds-grid > .ds-card.sz-s { grid-column: span 1; } .ds-grid > .ds-card.sz-l { grid-column: span 3; } .ds-grid > .ds-card.sz-xl { grid-column: 1 / -1; }
@media (max-width: 1100px) { .ds-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .ds-grid > .ds-card.sz-l, .ds-grid > .ds-card.sz-xl { grid-column: 1 / -1; } .ds-grid > .ds-card.sz-m { grid-column: span 2; } }
@media (max-width: 640px) { .ds-grid { grid-template-columns: minmax(0, 1fr); } .ds-grid > .ds-card, .ds-grid > .ds-card[class*="sz-"] { grid-column: 1 / -1; } }
.ds-card { container-type: inline-size; min-width: 0; margin: 0; background: var(--panel-bg); border: 1px solid var(--border-color); border-radius: 10px; padding: 18px 20px; backdrop-filter: none; }
.ds-card h2 { font-size: 1rem; letter-spacing: 1px; color: var(--accent-cyan); margin: 0 0 10px; }
.ds-card h3 { font-size: .9rem; color: var(--accent-gold); margin: 14px 0 6px; }
.ds-card p, .ds-card li { line-height: 1.55; font-size: .92rem; }
.ds-card p { margin: 0 0 8px; }
.ds-card ul { margin: 0 0 8px; padding-left: 20px; }
.ds-card a { color: var(--accent-cyan); }
.ds-muted { color: var(--text-muted); font-size: .85rem; }
.ds-todo { border: 1px dashed var(--accent-gold); color: var(--accent-gold); padding: 10px 12px; border-radius: 8px; font-weight: 700; margin: 0 0 10px; }
.ds-addr { font-style: normal; line-height: 1.55; margin: 0 0 8px; }
.ds-t { width: 100%; border-collapse: collapse; font-size: .85rem; }
.ds-t th, .ds-t td { text-align: left; vertical-align: top; padding: 8px; border-bottom: 1px solid var(--border-color); line-height: 1.45; overflow-wrap: anywhere; }
.ds-t thead th { color: var(--text-muted); font-size: .78rem; text-transform: uppercase; letter-spacing: 1px; }
.ds-t tbody th { color: var(--text-main); font-weight: 700; width: 15%; }
@container (max-width: 760px) {
    .ds-t thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
    .ds-t, .ds-t tbody, .ds-t tr, .ds-t th, .ds-t td { display: block; width: auto; }
    .ds-t tr { border-bottom: 1px solid var(--border-color); padding: 8px 0; }
    .ds-t th, .ds-t td { border: 0; padding: 3px 0; }
    .ds-t tbody th { width: auto; font-size: .92rem; }
    .ds-t td::before { content: attr(data-l) ": "; color: var(--text-muted); font-weight: 700; }
}
.ds-en { border-color: var(--accent-cyan); }
</style>
</head>
<body>
<main class="wrapper ds-wrap" id="main">
    <div class="ds-eyebrow">GHOST NODE // RECHTLICHES</div>
    <h1>Impressum</h1>
    <p class="ds-lead" data-no-i18n>Anbieterkennzeichnung nach § 5 DDG und § 18 Abs. 2 MStV. Stand: <?php echo e(date('d.m.Y', $stand)); ?>. Siehe auch die <a href="datenschutz.php">Datenschutzerklärung</a>.</p>
    <?php if (!$complete): ?><p class="ds-todo" role="status">Angaben zum Anbieter werden ergänzt</p><?php endif; ?>

    <div class="ds-grid nx-masonry">
<?php foreach (preg_split('/(?=<h2>)/', $body, -1, PREG_SPLIT_NO_EMPTY) as $i => $part): ?>
        <section class="ds-card <?php echo strlen($part) > 1100 ? 'sz-xl' : 'sz-m'; ?>" id="i<?php echo $i + 1; ?>" data-no-i18n>
<?php echo $part; ?>
        </section>
<?php endforeach; ?>
    </div>
</main>
<?php echo site_i18n_tags(); ?>
</body>
</html>
