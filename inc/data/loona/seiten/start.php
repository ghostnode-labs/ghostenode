<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$titel = loona_wert('start.titel', 'Hi, ich bin **Sylvie.** 🐾');
$h1 = (string)preg_replace('#<strong>(.*?)</strong>#s', '<span>$1</span>', loona_zeile($titel !== '' ? $titel : 'Hi, ich bin **Sylvie.** 🐾'));   // im großen Kopf ist „fett“ der Farbverlauf
$unter = loona_text('start.unter', 'Furry • VRChat • Gaming • Technik');
$haupt = loona_absatz('start.haupt', "Online bin ich vor allem als Loona unterwegs, ansprechen darfst du mich gern mit Sylvie. Ich hänge ziemlich viel in VRChat rum, habe dort einen eigenen Club, bastle an Servern und gehe gern auf Treffen. Manches davon passiert zu Uhrzeiten, zu denen vernünftige Leute schlafen.\n\nSchau dich in Ruhe um. Wenn du nur eine einzige Seite liest, dann bitte die mit meinen Grenzen.");
$kurz = loona_wert('start.untertitel', LOONA_UNTERTITEL);
$kacheln = [];
foreach ([
    'furry'       => ['sz-m lo-t1', '🐾', 'Furry', 'Fursonas, Fursuits, Kunst und vor allem die Leute dahinter.'],
    'vrchat'      => ['sz-m lo-t2', '🥽', 'VRChat', 'Ruhige, gemütliche Welten, Freunde und ab und zu ein Spiel.'],
    'gaming'      => ['sz-s lo-t3', '🎮', 'Gaming', 'Zelda, GTA, Minecraft, Hytale. Sportspiele eher nicht.'],
    'technik'     => ['sz-m lo-t4', '💻', 'Technik', 'Linux, Server, Docker und was sonst noch blinkt.'],
    'conventions' => ['sz-s lo-t5', '🎟️', 'Conventions', 'Eurofurence, am liebsten jedes Jahr.'],
    'musik'       => ['sz-xl lo-t6', '🎧', 'Musik', 'EDM, Pop und Rock, gern laut.'],
] as $s => [$klasse, $zeichen, $t, $text])
    $kacheln[$s] = [$klasse, $zeichen, loona_text("start.{$s}_titel", $t), loona_text("start.{$s}_text", $text)];
$hier = loona_text('start.hier', "Was gibt's hier?");
$wege = [];
foreach (['ueber', 'fursona', 'fursuit', 'conventions', 'sylvanclub', 'grenzen', 'kontakt'] as $s) $wege[$s] = loona_text("start.weg_$s", LOONA_SEITEN[$s][2]);
?>
<section class="lo-held">
    <div>
        <h1><?php echo $h1; ?></h1>
<?php if ($unter !== ''): ?>        <p class="lo-unter"><?php echo $unter; ?></p>
<?php endif; ?>
        <?php echo $haupt; ?>

<?php if ($kurz !== ''): ?>        <p class="lo-leise"><?php echo loona_zeile($kurz), ' ', loona_emoji('🐾✨'); ?></p>
<?php endif; ?>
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
<?php foreach ($kacheln as $s => [$klasse, $zeichen, $t, $text]): if ($t === '' && $text === '') continue; ?>
        <li class="<?php echo $klasse; ?>"><a href="<?php echo e(loona_href($s)); ?>"><?php echo loona_emoji($zeichen), $t !== '' ? "<h3>$t</h3>" : '', $text !== '' ? "<p>$text</p>" : '', $s === 'musik' ? loona_welle(60) : ''; ?></a></li>
<?php endforeach; ?>
    </ul>
</section>

<section class="lo-wegweiser"<?php echo loona_von($hier, 'h-hier'); ?>>
    <?php echo loona_h2($hier, 'h-hier'); ?>

    <ul>
<?php foreach ($wege as $s => $text): ?>
        <li><a href="<?php echo e(loona_href($s)); ?>"><b><?php echo e(LOONA_SEITEN[$s][0]); ?></b><?php echo $text !== '' ? "<span>$text</span>" : ''; ?></a></li>
<?php endforeach; ?>
    </ul>
</section>
