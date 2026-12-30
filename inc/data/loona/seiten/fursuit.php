<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$haupt = loona_absatz('fursuit.haupt', implode("\n\n", [
    'Einen eigenen Fursuit habe ich noch nicht. Er ist ein Zukunftsprojekt, und ich freue mich jetzt schon.',
    'In VRChat laufe ich ja schon als Loona herum. Mit dem Suit ginge das dann auch auf einer Convention, nur wärmer und mit weniger Sicht.',
    'Bis es so weit ist, wird gespart, geplant und bei anderen gestaunt. So ein Suit ist viel Handarbeit, das darf dauern.',
    'Sobald es ihn gibt und Fotos entstehen, fülle ich die Galerie. Bis dahin zeige ich lieber nichts als irgendein Bild, auf dem ich gar nicht bin.',
]), 'lo-gross');
$stT = loona_text('fursuit.steck_titel', 'Steckbrief');
$st = loona_paare('fursuit.steck', "Fursona: Loona\nSpezies: Novabeast × Säbelzahntiger\nSuit: in Zukunft");
$gaT = loona_text('fursuit.galerie_titel', 'Fursuit-Galerie – Coming Soon!');
$gaX = loona_absatz('fursuit.galerie_text', 'Hier ist noch Platz für die ersten Fotos.');
$ftT = loona_text('fursuit.furtrack_titel', '📸 Meine Fursuitbilder – FurTrack | Coming Soon!');
$ftG = loona_text('fursuit.furtrack_gross', 'Coming Soon');
$ftX = loona_absatz('fursuit.furtrack_text', 'Wenn es Bilder von meinem Suit auf FurTrack gibt, verlinke ich sie hier.');
?>
<div class="lo-raster">
<?php if ($haupt !== ''): ?>
    <article class="lo-text sz-l">
        <?php echo $haupt; ?>

    </article>
<?php endif; ?>
<?php if ($stT !== '' || $st): ?>
    <aside class="lo-zettel sz-s">
        <?php echo loona_h2($stT); ?>

<?php if ($st): ?>        <dl><?php echo loona_dl($st); ?></dl>
<?php endif; ?>
    </aside>
<?php endif; ?>
<?php if ($gaT !== '' || $gaX !== ''): ?>
    <section class="lo-galerie sz-xl"<?php echo loona_von($gaT, 'h-galerie'); ?>>
        <?php echo loona_h2($gaT, 'h-galerie'); ?>

        <div class="lo-rahmen" aria-hidden="true"><span><?php echo loona_kralle(); ?></span><span><?php echo loona_kralle(); ?></span><span><?php echo loona_kralle(); ?></span></div>
        <?php echo $gaX; ?>

    </section>
<?php endif; ?>
<?php if ($ftT !== '' || $ftG !== '' || $ftX !== ''): ?>
    <section class="lo-galerie lo-furtrack sz-xl" id="furtrack"<?php echo loona_von($ftT, 'h-furtrack'); ?>>
        <?php echo loona_h2($ftT, 'h-furtrack'); ?>

<?php if ($ftG !== ''): ?>        <p class="lo-baldig"><?php echo $ftG; ?></p>
<?php endif; ?>
        <?php echo $ftX; ?>

    </section>
<?php endif; ?>
</div>
