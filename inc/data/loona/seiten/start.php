<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<section class="lo-held">
    <div>
        <h1>Hi, ich bin <span>Sylvie.</span> <?php echo loona_emoji('🐾'); ?></h1>
        <p class="lo-unter">Furry • VRChat • Gaming • Technik</p>
        <p>Online bin ich vor allem als Loona unterwegs, ansprechen darfst du mich gern mit Sylvie. Ich hänge ziemlich viel in VRChat rum, habe dort einen eigenen Club, bastle an Servern und gehe gern auf Treffen. Manches davon passiert zu Uhrzeiten, zu denen vernünftige Leute schlafen.</p>
        <p>Schau dich in Ruhe um. Wenn du nur eine einzige Seite liest, dann bitte die mit meinen Grenzen.</p>
        <p class="lo-leise"><?php echo e(LOONA_UNTERTITEL), ' ', loona_emoji('🐾✨'); ?></p>
        <p class="lo-knoepfe"><?php echo loona_a('ueber', 'Lern mich kennen', 'lo-btn lo-btn-voll'), loona_a('grenzen', 'Meine Grenzen', 'lo-btn'); ?></p>
    </div>
    <div class="lo-held-bild">
        <?php echo loona_bild('hii', 'lo-held-img', true); ?>
        <button type="button" class="lo-nase" hidden aria-label="Nase boopen"></button>
        <p class="lo-blase" role="status" hidden></p>
    </div>
</section>

<?php if ($con = loona_naechster(static fn($t) => !empty($t['wichtig']))): ?>
<p class="lo-naechstes"><a href="<?php echo e(loona_href('conventions')); ?>"><b><?php echo e(loona_noch($con['von'], $con['bis'] ?? '')); ?></b><span><?php echo e($con['titel']); ?>, <?php echo e(LOONA_STATUS[$con['status'] ?? ''] ?? 'geplant'); ?></span></a></p>
<?php endif; ?>
<section aria-labelledby="h-themen">
    <h2 id="h-themen" class="lo-nur-leser">Meine Themen</h2>
    <ul class="lo-raster lo-themen">
        <li class="sz-m lo-t1"><a href="<?php echo e(loona_href('furry')); ?>"><?php echo loona_emoji('🐾'); ?><h3>Furry</h3><p>Fursonas, Fursuits, Kunst und vor allem die Leute dahinter.</p></a></li>
        <li class="sz-m lo-t2"><a href="<?php echo e(loona_href('vrchat')); ?>"><?php echo loona_emoji('🥽'); ?><h3>VRChat</h3><p>Ruhige, gemütliche Welten, Freunde und ab und zu ein Spiel.</p></a></li>
        <li class="sz-s lo-t3"><a href="<?php echo e(loona_href('gaming')); ?>"><?php echo loona_emoji('🎮'); ?><h3>Gaming</h3><p>Zelda, GTA, Minecraft, Hytale. Sportspiele eher nicht.</p></a></li>
        <li class="sz-m lo-t4"><a href="<?php echo e(loona_href('technik')); ?>"><?php echo loona_emoji('💻'); ?><h3>Technik</h3><p>Linux, Server, Docker und was sonst noch blinkt.</p></a></li>
        <li class="sz-s lo-t5"><a href="<?php echo e(loona_href('conventions')); ?>"><?php echo loona_emoji('🎟️'); ?><h3>Conventions</h3><p>Eurofurence, am liebsten jedes Jahr.</p></a></li>
        <li class="sz-xl lo-t6"><a href="<?php echo e(loona_href('musik')); ?>"><?php echo loona_emoji('🎧'); ?><h3>Musik</h3><p>EDM, Pop und Rock, gern laut.</p><?php echo loona_welle(60); ?></a></li>
    </ul>
</section>

<section class="lo-wegweiser" aria-labelledby="h-hier">
    <h2 id="h-hier">Was gibt's hier?</h2>
    <ul>
<?php foreach (['ueber', 'fursona', 'fursuit', 'conventions', 'sylvanclub', 'grenzen', 'kontakt'] as $s): ?>
        <li><a href="<?php echo e(loona_href($s)); ?>"><b><?php echo e(LOONA_SEITEN[$s][0]); ?></b><span><?php echo e(LOONA_SEITEN[$s][2]); ?></span></a></li>
<?php endforeach; ?>
    </ul>
</section>
