<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<section class="lo-buehnenlicht">
    <p class="lo-riesig" aria-hidden="true">SYLVAN</p>
    <p>The Sylvan Club ist ein VRChat-Club für EDM, und ich bin die Inhaberin.</p>
    <?php echo loona_welle(64); ?>
</section>
<div class="lo-raster">
    <article class="lo-text sz-l">
        <p class="lo-gross">Dance-Nights in VRChat, mit elektronischer Musik und Leuten, die gern bis spät bleiben.</p>
        <p>Wir machen mindestens einmal im Monat auf. Nur wenn gerade etwas Besonderes ist, zum Beispiel die Eurofurence oder Furality, kann der Termin ausfallen.</p>
        <p>Im Mittelpunkt stehen die Musik und das Tanzen, dazu die Leute drumherum. Du musst nicht tanzen können und auch niemanden kennen. An den Rand stellen und erst mal zuhören ist völlig in Ordnung.</p>
        <p>Im Club gelten dieselben Dinge wie überall bei mir: nett sein, niemanden bedrängen und <?php echo loona_a('grenzen', 'Grenzen'); ?> respektieren.</p>
    </article>
<?php $nacht = loona_naechster(static fn($t) => ($t['kat'] ?? '') === 'vrchat' && stripos((string)$t['titel'], 'sylvan') !== false); ?>
    <aside class="lo-zettel <?php echo $nacht ? 'lo-neon' : 'lo-folgt'; ?> sz-s">
        <h2>Nächste Nacht</h2>
<?php if ($nacht): ?>
        <p><b><?php echo e(loona_datum($nacht['von'])); ?></b><br><?php echo e(loona_noch($nacht['von'], $nacht['bis'] ?? '')); ?></p>
        <p><?php echo e($nacht['titel']); ?></p>
        <?php if (($nacht['notiz'] ?? '') !== ''): ?><p><?php echo e($nacht['notiz']); ?></p><?php endif; ?>
<?php else: ?>
        <p>Termin und Einladungslink folgen.</p>
<?php endif; ?>
<?php if ($ich): ?>        <p class="lo-leise">Nur für dich: Trag bei <?php echo loona_a('conventions', 'Conventions'); ?> ein VRChat-Event mit „Sylvan“ im Titel ein, dann steht es hier von selbst.</p>
<?php endif; ?>
    </aside>
    <?php echo loona_bild('tanz', 'lo-sticker sz-s'); ?>
    <section class="lo-zettel sz-l lo-mitte" aria-labelledby="h-erstes">
        <h2 id="h-erstes">Zum ersten Mal da?</h2>
        <p>Zieh an, was du magst, such dir einen Platz und lass die Musik machen. Wenn du mich siehst, sag gern Hallo. Kann nur sein, dass ich gerade tanze oder hinter den Kulissen etwas rette.</p>
    </section>
</div>
