<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<section class="lo-held">
    <div>
        <h1>Hey, ich bin <span>Sylvie.</span> <?php echo loona_emoji('🐾'); ?></h1>
        <p class="lo-unter">Furry • VRChat • Gaming • Technik</p>
        <p>Online kennt man mich als Sylvie oder Loona. Ich hänge ziemlich viel in VRChat rum, bastle an Servern und gehe gern auf Treffen. Manches davon passiert zu Uhrzeiten, zu denen vernünftige Leute schlafen.</p>
        <p class="lo-leise"><?php $u = LOONA_UNTERTITEL; echo e(trim(str_replace('🐾✨', '', $u))), ' ', loona_emoji('🐾✨'); ?></p>
        <p class="lo-knoepfe"><?php echo loona_a('ueber', 'Lern mich kennen', 'lo-btn lo-btn-voll'), loona_a('grenzen', 'Meine Grenzen', 'lo-btn'); ?></p>
    </div>
    <?php echo loona_emblem('lo-held-bild', true); ?>
</section>

<section aria-labelledby="h-themen">
    <h2 id="h-themen" class="lo-nur-leser">Meine Themen</h2>
    <ul class="lo-raster lo-themen">
        <li class="sz-m lo-t1"><a href="<?php echo e(loona_href('furry')); ?>"><?php echo loona_emoji('🐾'); ?><h3>Furry</h3><p>Fursonas, Fursuits, Kunst und die Leute dahinter.</p></a></li>
        <li class="sz-m lo-t2"><a href="<?php echo e(loona_href('vrchat')); ?>"><?php echo loona_emoji('🥽'); ?><h3>VRChat</h3><p>Wo Loona rumlaufen kann.</p></a></li>
        <li class="sz-s lo-t3"><a href="<?php echo e(loona_href('gaming')); ?>"><?php echo loona_emoji('🎮'); ?><h3>Gaming</h3><p>Lieber zusammen als allein.</p></a></li>
        <li class="sz-m lo-t4"><a href="<?php echo e(loona_href('technik')); ?>"><?php echo loona_emoji('💻'); ?><h3>Technik</h3><p>Linux, Server, Docker und was sonst noch blinkt.</p></a></li>
        <li class="sz-s lo-t5"><a href="<?php echo e(loona_href('conventions')); ?>"><?php echo loona_emoji('🎟️'); ?><h3>Conventions</h3><p>Geplant ist einiges.</p></a></li>
        <li class="sz-xl lo-t6"><a href="<?php echo e(loona_href('musik')); ?>"><?php echo loona_emoji('🎧'); ?><h3>Musik</h3><p>EDM, gern laut.</p><?php echo loona_welle(60); ?></a></li>
    </ul>
</section>

<section class="lo-wegweiser" aria-labelledby="h-hier">
    <h2 id="h-hier">Was gibt's hier?</h2>
    <ul>
<?php foreach (['ueber', 'fursona', 'fursuit', 'conventions', 'flauschbande', 'sylvanclub', 'grenzen', 'regeln', 'kontakt'] as $s): ?>
        <li><a href="<?php echo e(loona_href($s)); ?>"><b><?php echo e(LOONA_SEITEN[$s][0]); ?></b><span><?php echo e(LOONA_SEITEN[$s][2]); ?></span></a></li>
<?php endforeach; ?>
    </ul>
</section>
