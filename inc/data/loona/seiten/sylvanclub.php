<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$gross = loona_text('sylvanclub.gross', 'SYLVAN');
$buehne = loona_absatz('sylvanclub.buehne', 'The Sylvan Club ist ein VRChat-Club für EDM, und ich bin die Inhaberin.');
$haupt = loona_absatz('sylvanclub.haupt', implode("\n\n", [
    'Dance-Nights in VRChat, mit elektronischer Musik und Leuten, die gern bis spät bleiben.',
    'Wir machen mindestens einmal im Monat auf. Nur wenn gerade etwas Besonderes ist, zum Beispiel die Eurofurence oder Furality, kann der Termin ausfallen.',
    'Im Mittelpunkt stehen die Musik und das Tanzen, dazu die Leute drumherum. Du musst nicht tanzen können und auch niemanden kennen. An den Rand stellen und erst mal zuhören ist völlig in Ordnung.',
    'Im Club gelten dieselben Dinge wie überall bei mir: nett sein, niemanden bedrängen und [Grenzen](grenzen) respektieren.',
]), 'lo-gross');
$naT = loona_text('sylvanclub.nacht_titel', 'Nächste Nacht');
$naLeer = loona_absatz('sylvanclub.nacht_leer', 'Termin und Einladungslink folgen.');
$erT = loona_text('sylvanclub.erstes_titel', 'Zum ersten Mal da?');
$er = loona_absatz('sylvanclub.erstes', 'Zieh an, was du magst, such dir einen Platz und lass die Musik machen. Wenn du mich siehst, sag gern Hallo. Kann nur sein, dass ich gerade tanze oder hinter den Kulissen etwas rette.');
$nacht = loona_naechster(static fn($t) => ($t['kat'] ?? '') === 'vrchat' && stripos((string)$t['titel'], 'sylvan') !== false);
?>
<section class="lo-buehnenlicht">
<?php if ($gross !== ''): ?>    <p class="lo-riesig" aria-hidden="true"><?php echo $gross; ?></p>
<?php endif; ?>
    <?php echo $buehne; ?>

    <?php echo loona_welle(64); ?>
</section>
<div class="lo-raster">
<?php if ($haupt !== ''): ?>
    <article class="lo-text sz-l">
        <?php echo $haupt; ?>

    </article>
<?php endif; ?>
<?php if ($nacht || $ich || $naT !== '' || $naLeer !== ''): ?>
    <aside class="lo-zettel <?php echo $nacht ? 'lo-neon' : 'lo-folgt'; ?> sz-s">
        <?php echo loona_h2($naT); ?>

<?php if ($nacht): ?>
        <p><b><?php echo e(loona_datum($nacht['von'])); ?></b><br><?php echo e(loona_noch($nacht['von'], $nacht['bis'] ?? '')); ?></p>
        <p><?php echo e($nacht['titel']); ?></p>
        <?php if (($nacht['notiz'] ?? '') !== ''): ?><p><?php echo e($nacht['notiz']); ?></p><?php endif; ?>
<?php else: ?>
        <?php echo $naLeer; ?>

<?php endif; ?>
<?php if ($ich): ?>        <p class="lo-leise">Nur für dich: Trag bei <?php echo loona_a('conventions', 'Conventions'); ?> ein VRChat-Event mit „Sylvan“ im Titel ein, dann steht es hier von selbst.</p>
<?php endif; ?>
    </aside>
<?php endif; ?>
    <?php echo loona_bild('tanz', 'lo-sticker sz-s'); ?>
<?php if ($erT !== '' || $er !== ''): ?>
    <section class="lo-zettel sz-l lo-mitte"<?php echo loona_von($erT, 'h-erstes'); ?>>
        <?php echo loona_h2($erT, 'h-erstes'), $er; ?>

    </section>
<?php endif; ?>
</div>
