<?php
declare(strict_types=1);
/**
 * 9.4 Design-System – lebende Übersicht der gemeinsamen Bausteine von Webseite und VRC Nexus (öffentlich, ohne Anmeldung).
 * <title>Design-System</title>
 * Quelle der Werte: assets/design/tokens.json → assets/css/tokens.css (php tools/build-tokens.php); Bausteine: assets/css/components.css
 * (identisch im App-Repo, dort Einstellungen → Über → „Design-System“). Widget-Layout-Format: docs/widget-layout-format.md.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/core/design.php';
require_once __DIR__ . '/inc/core/widgetlayout.php';
auth_require_setup();

$tok = design_tokens();
$report = design_contrast_report($tok);
$fails = count(array_filter($report, fn($r) => !$r[4]));
$sha = substr(hash_file('sha256', DESIGN_TOKENS_FILE), 0, 12);
$example = wl_validate(['format' => WL_FORMAT, 'version' => 1, 'columns' => 4, 'page' => 'home', 'items' => [
    ['id' => 'clock', 'size' => 's', 'hidden' => false], ['id' => 'friends', 'size' => 'm', 'hidden' => false],
    ['id' => 'app:chat', 'size' => 'm', 'hidden' => false], ['id' => 'web:weather', 'size' => 's', 'hidden' => true]]]);
header('Referrer-Policy: strict-origin-when-cross-origin');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Design-System · GhostNode</title>
<meta name="description" content="Gemeinsame Design-Tokens und Bausteine von GhostNode-Webseite und VRC Nexus: Farben je Thema, Schrift, Abstände, Knöpfe, Chips, Schalter, Felder, Reiter, Hinweise.">
<?php echo emoji_favicon('creator'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.ds{padding:0;display:block}
.ds-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.ds-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.ds-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.ds-grid{grid-template-columns:minmax(0,1fr)}}
.ds-grid>.sz-s{grid-column:span 1}.ds-grid>.sz-m{grid-column:span 2}.ds-grid>.sz-l{grid-column:span 3}.ds-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.ds-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.ds-grid>*{grid-column:1 / -1 !important}}
.ds-grid h1{margin:0 0 6px;font-size:var(--gn-text-2xl);overflow-wrap:anywhere}
.ds-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 10px}
.ds-sw{display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:8px}
.ds-sw div{border:1px solid var(--gn-line);border-radius:var(--gn-radius-s);overflow:hidden;font-size:var(--gn-text-xs);background:var(--gn-surface)}
.ds-sw i{display:block;height:34px}
.ds-sw span{display:block;padding:4px 6px;overflow-wrap:anywhere;color:var(--gn-text)}
.ds-sw code{color:var(--gn-muted)}
.ds-tbl{width:100%;border-collapse:collapse;font-size:var(--gn-text-xs)}
.ds-tbl th,.ds-tbl td{text-align:left;padding:4px 6px;border-bottom:1px solid var(--gn-line);vertical-align:top}
.ds-tbl .ok{color:var(--gn-success)}.ds-tbl .bad{color:var(--gn-danger);font-weight:700}
.ds-scroll{overflow-x:auto}
.ds-ts p{margin:2px 0;line-height:1.3}
.ds-sp{display:flex;align-items:center;gap:8px;font-size:var(--gn-text-xs);margin:3px 0}.ds-sp i{display:block;height:12px;background:var(--gn-accent);border-radius:2px}
.ds-pre{white-space:pre;overflow:auto;max-height:340px;font-size:var(--gn-text-xs);background:var(--gn-surface);border:1px solid var(--gn-line);border-radius:var(--gn-radius-s);padding:10px;margin:0}
.ds-demo{min-height:60px;display:flex;align-items:center;justify-content:center;color:var(--gn-muted);font-size:var(--gn-text-xs)}
</style></head><body class="ds">
<main class="wrapper ds-wrap" id="main">
<div class="ds-grid nx-masonry">
<section class="gn-card sz-xl">
    <h1>Design-System</h1>
    <p class="muted">Webseite und VRC Nexus teilen dieselben Design-Tokens (Farben je Thema, Schrift, Abstände, Ecken, Fokus, Bewegung) und dieselben Bausteine.
        Eine Quelle: <code>tokens.json</code> (Version <?php echo e($tok['version']); ?>, <code>sha256 <?php echo e($sha); ?>…</code>) – daraus entstehen die CSS-Variablen <code>--gn-*</code> in beiden Projekten.
        Was du hier siehst, ist echt: jede Karte nutzt die Klassen aus <code>components.css</code>. Oben im Menü kannst du das Thema wechseln.</p>
    <div class="ds-row">
        <span class="gn-badge gn-badge-accent">Tokens <?php echo e($tok['version']); ?></span>
        <span class="gn-badge <?php echo $fails ? 'gn-badge-danger' : 'gn-badge-success'; ?>"><?php echo $fails ? $fails . ' Kontrast-Fehler' : 'Kontrast ≥ ' . e((string)$tok['contrast']['min']) . ':1 in allen Themen'; ?></span>
        <span class="gn-badge">4er-Raster · S / M / L / XL</span>
    </div>
</section>

<section class="gn-card sz-m" aria-labelledby="ds-btn">
    <h2 class="gn-card-h" id="ds-btn">Knöpfe</h2>
    <p class="muted">Eine Hauptaktion je Ansicht (gefüllt). Sonst gerahmt; zerstörerische Aktionen rot und nie hervorgehoben.</p>
    <div class="ds-row">
        <button type="button" class="gn-btn gn-btn-primary" data-ds-toast="Gespeichert.">Speichern</button>
        <button type="button" class="gn-btn">Normal</button>
        <button type="button" class="gn-btn gn-btn-secondary">Zweitrangig</button>
        <button type="button" class="gn-btn gn-btn-danger" data-ds-toast="Gelöscht (nur Vorschau)." data-ds-bad="1">Löschen</button>
        <button type="button" class="gn-btn" disabled>Gesperrt</button>
    </div>
    <div class="ds-row"><button type="button" class="gn-btn gn-btn-sm">Klein</button><button type="button" class="gn-btn gn-btn-sm gn-btn-secondary">Klein, zweitrangig</button></div>
    <p class="muted"><code>.gn-btn</code> · <code>.gn-btn-primary</code> · <code>.gn-btn-secondary</code> · <code>.gn-btn-danger</code> · <code>.gn-btn-sm</code></p>
</section>

<section class="gn-card sz-m" aria-labelledby="ds-chip">
    <h2 class="gn-card-h" id="ds-chip">Chips, Abzeichen, Schalter</h2>
    <div class="ds-row" role="group" aria-label="Filter (Beispiel)">
        <button type="button" class="gn-chip" aria-pressed="true">Alle</button>
        <button type="button" class="gn-chip" aria-pressed="false">Freunde</button>
        <button type="button" class="gn-chip" aria-pressed="false">Welten</button>
    </div>
    <div class="ds-row"><span class="gn-badge">neutral</span><span class="gn-badge gn-badge-accent">neu</span><span class="gn-badge gn-badge-success">online</span><span class="gn-badge gn-badge-danger">Fehler</span></div>
    <div class="ds-row"><label class="gn-toggle"><input type="checkbox" role="switch" checked> Benachrichtigungen</label><label class="gn-toggle"><input type="checkbox" role="switch"> Töne</label></div>
    <p class="muted"><code>.gn-chip</code> (+ <code>aria-pressed</code>) · <code>.gn-badge(-accent|-success|-danger)</code> · <code>.gn-toggle</code> mit <code>role="switch"</code></p>
</section>

<section class="gn-card sz-m" aria-labelledby="ds-in">
    <h2 class="gn-card-h" id="ds-in">Eingabe &amp; Reiter</h2>
    <div class="gn-field"><label for="dsName">Anzeigename</label><input class="gn-input" id="dsName" type="text" placeholder="z. B. Geistling"></div>
    <div class="gn-field" style="margin-top:8px"><label for="dsSel">Thema</label><select class="gn-input" id="dsSel"><?php foreach ($tok['themes'] as $k => $th) echo '<option value="' . e($k) . '">' . e($th['label']) . '</option>'; ?></select></div>
    <div class="gn-tabs" role="tablist" aria-label="Beispiel-Reiter" style="margin-top:12px" data-ds-tabs>
        <button type="button" class="gn-tab" role="tab" aria-selected="true">Übersicht</button>
        <button type="button" class="gn-tab" role="tab" aria-selected="false" tabindex="-1">Medien</button>
        <button type="button" class="gn-tab" role="tab" aria-selected="false" tabindex="-1">System</button>
    </div>
    <p class="muted"><code>.gn-field</code> · <code>.gn-input</code> · <code>.gn-tabs</code> / <code>.gn-tab</code> (Pfeiltasten wechseln)</p>
</section>

<section class="gn-card sz-m" aria-labelledby="ds-empty">
    <h2 class="gn-card-h" id="ds-empty">Leerer Zustand &amp; Hinweis</h2>
    <div class="gn-empty"><span class="gn-empty-i" aria-hidden="true"><?= gn_ui('ordner') ?></span><b>Noch nichts hier</b><span>Sobald du etwas speicherst, erscheint es an dieser Stelle.</span><button type="button" class="gn-btn gn-btn-sm" data-ds-toast="Das ist ein Hinweis (Toast).">Hinweis zeigen</button></div>
    <p class="muted"><code>.gn-empty</code> · <code>.gn-toast</code> (schwebt unten rechts, <code>role="status"</code>)</p>
</section>

<section class="gn-card sz-xl" aria-labelledby="ds-sz">
    <h2 class="gn-card-h" id="ds-sz">Karten im 4er-Raster</h2>
    <p class="muted">Jede Karte ist S (1 Spalte), M (2, Standard), L (3) oder XL (4, ganze Breite) – Klassen <code>sz-s|m|l|xl</code>. Schmal 2 Spalten, Handy 1.</p>
    <div class="ds-grid nx-masonry">
        <div class="gn-card sz-s ds-demo">S</div><div class="gn-card sz-l ds-demo">L</div>
        <div class="gn-card sz-m ds-demo">M</div><div class="gn-card sz-m ds-demo">M</div>
        <div class="gn-card sz-xl ds-demo">XL</div>
    </div>
</section>

<?php foreach ($tok['themes'] as $name => $th): ?>
<section class="gn-card sz-m" aria-labelledby="ds-th-<?php echo e($name); ?>">
    <h2 class="gn-card-h" id="ds-th-<?php echo e($name); ?>">Farben · <?php echo e($th['label']); ?></h2>
    <div class="ds-sw">
        <?php foreach ($th['color'] as $k => $v): ?><div><i style="background:<?php echo e($v); ?>"></i><span><?php echo e($k); ?><br><code><?php echo e($v); ?></code></span></div><?php endforeach; ?>
    </div>
</section>
<?php endforeach; ?>

<section class="gn-card sz-m" aria-labelledby="ds-c">
    <h2 class="gn-card-h" id="ds-c">Kontrast (WCAG, mindestens <?php echo e((string)$tok['contrast']['min']); ?>:1)</h2>
    <div class="ds-scroll"><table class="ds-tbl"><thead><tr><th>Thema</th><th>Schrift</th><th>auf</th><th>Verhältnis</th></tr></thead><tbody>
    <?php foreach ($report as [$th, $fg, $bg, $r, $ok]): ?><tr><td><?php echo e($th); ?></td><td><?php echo e($fg); ?></td><td><?php echo e($bg); ?></td><td class="<?php echo $ok ? 'ok' : 'bad'; ?>"><?php echo e(number_format($r, 2, ',', '')); ?>:1 <?php echo $ok ? '✓' : '✗'; ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
</section>

<section class="gn-card sz-m" aria-labelledby="ds-t">
    <h2 class="gn-card-h" id="ds-t">Schrift, Abstände, Ecken, Bewegung</h2>
    <div class="ds-ts"><?php foreach ($tok['text'] as $k => $v): ?><p style="font-size:var(--gn-text-<?php echo e($k); ?>)"><?php echo e($k); ?> · <?php echo e($v); ?> – Schnelle Füchse</p><?php endforeach; ?></div>
    <p class="muted">Mindestgröße 12 px (<code>--gn-text-xs</code>). Überschriften und Fließtext: je eine Schrift pro Thema (<code>--gn-font-heading</code>, <code>--gn-font-body</code>), Code: <code>--gn-font-mono</code>.</p>
    <?php foreach ($tok['space'] as $k => $v): ?><div class="ds-sp"><i style="width:<?php echo e($v); ?>"></i><code>--gn-space-<?php echo e((string)$k); ?></code> <?php echo e($v); ?></div><?php endforeach; ?>
    <p class="muted">Ecken: <?php foreach ($tok['radius'] as $k => $v) echo '<code>' . e($k) . '</code> ' . e($v) . ' · '; ?>Klickfläche <?php echo e($tok['hit']['desktop']); ?> (Touch <?php echo e($tok['hit']['touch']); ?>) · Fokus <?php echo e($tok['focus']['width']); ?> Rahmen · Bewegung <?php echo e($tok['motion']['fast']); ?> / <?php echo e($tok['motion']['base']); ?> / <?php echo e($tok['motion']['slow']); ?> – bei „weniger Bewegung“ aus.</p>
</section>

<section class="gn-card sz-xl" aria-labelledby="ds-wl">
    <h2 class="gn-card-h" id="ds-wl">Widget-Layout teilen (Webseite ⇄ App)</h2>
    <p class="muted">Dashboard und App-Startseite verstehen dieselbe Datei <code>ghostnode-widget-layout</code>: nur Widget-Kennung, Größe und „ausgeblendet“ – nie Inhalte oder persönliche Daten.
        Webseite: Dashboard → Anpassen → „⇄ Layout für VRC Nexus“ bzw. „Importieren“. App: Start → Anpassen → „⇄ Layout“.</p>
    <pre class="ds-pre"><?php echo e((string)json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); ?></pre>
</section>
</div>
</main>
<div class="gn-toast-host" id="dsToasts" role="status" aria-live="polite"></div>
<script src="assets/js/design.js" defer></script>
</body></html>
