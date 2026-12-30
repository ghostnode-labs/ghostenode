<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<?php $links = loona_links();
$haupt = loona_absatz('kontakt.haupt', "Schreib mir gern.\n\nFang einfach mit „Hi Sylvie“ an und sag kurz, woher du mich kennst oder worum es geht, dann finde ich mich schneller zurecht. Wenn ich nicht gleich antworte, liegt es selten an dir. Meistens schlafe ich, oder ein Server hat gerade andere Pläne mit mir. Wo noch „folgt“ steht, habe ich den Link noch nicht eingetragen.", 'lo-gross'); ?>
<div class="lo-raster lo-kontaktkopf">
<?php if ($haupt !== ''): ?>    <div class="lo-text sz-l lo-mitte"><?php echo $haupt; ?></div>
<?php endif; ?>
    <?php echo loona_bild('schuechtern', 'lo-sticker sz-s', true); ?>
</div>
<ul class="lo-kontakte">
<?php foreach (LOONA_PLATTFORMEN as $k => $name): ?>
    <li><b><?php echo e($name); ?></b>
    <?php if ($links[$k] !== ''): ?><a href="<?php echo e($links[$k]); ?>" rel="me noopener noreferrer nofollow" target="_blank"><?php echo e((string)preg_replace('#^https://|/$#', '', $links[$k])); ?><span class="lo-nur-leser"> (<?php echo e($name); ?>, neuer Tab)</span></a>
    <?php else: ?><span class="lo-leise">folgt</span><?php endif; ?></li>
<?php endforeach; ?>
</ul>
<?php if ($ich): ?>
<section class="lo-zettel lo-bearbeiten" aria-labelledby="h-links">
    <h2 id="h-links">Links bearbeiten</h2>
    <p class="lo-leise">Nur https-Adressen. Ein leeres Feld zeigt wieder „folgt“.</p>
    <form method="post" action="<?php echo e(loona_href('kontakt')); ?>" class="lo-formular">
        <?php echo csrf_field(); ?><input type="hidden" name="aktion" value="links">
<?php foreach (LOONA_PLATTFORMEN as $k => $name): ?>
        <label><?php echo e($name); ?><input type="url" name="<?php echo $k; ?>" value="<?php echo e($links[$k]); ?>" maxlength="200" pattern="https://.*" placeholder="https://…" autocomplete="off"></label>
<?php endforeach; ?>
        <p class="lo-ganz"><button type="submit" class="lo-btn lo-btn-voll">Links speichern</button></p>
    </form>
</section>
<?php endif; ?>
