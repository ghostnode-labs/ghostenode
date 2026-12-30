<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$bildtext = loona_text('fursona.bild', 'Mein Ref Sheet. So sehe ich in VRChat aus.');
$haupt = loona_absatz('fursona.haupt', implode("\n\n", [
    'Wenn ich von Loona erzähle, erzähle ich eigentlich von mir.',
    'Loona ist kein Charakter, den ich mir ausgedacht habe und dann spiele. Das bin ich, nur mit Fell und Säbelzähnen. Eine große Hintergrundgeschichte gibt es deshalb nicht. Ich mag einfach die Farben.',
    'Als Tier bin ich eine Mischung aus Novabeast und Säbelzahntiger: wild und nicht so leicht zu zähmen, mit scharfen Zähnen und trotzdem viel Flausch. Verspielt sowieso. Und ein bisschen mystisch, schließlich trage ich ein Stück Nachthimmel auf den Ohren.',
]), 'lo-gross');
$sw = loona_liste('fursona.stichworte', implode("\n", ['wild', 'sharp', 'untamed', 'verspielt', 'flauschig', 'mystisch', 'Säbelzahntiger', 'Novabeast']));
$danach = loona_absatz('fursona.danach', "Was das für dich heißt? Wenn du mit Loona redest, redest du mit mir. Was du zu ihr sagst oder mit ihr machst, kommt also bei mir an.\n\nOb ich irgendwann auch mit echtem Fell vor dir stehe? Das ist der Plan: [zum Fursuit](fursuit).");
$mkT = loona_text('fursona.merkmale_titel', 'Woran du mich erkennst');
$mk = loona_paare('fursona.merkmale', implode("\n", ['Fell: Türkis, mit hellem Bauch und hellen Pfoten', 'Mähne und Schweif: Dunkelblau, wie lauter Blätter',
    'Ohren: Sternenhimmel an den Spitzen, dazu Piercings und Pinsel', 'Augen: Eins blau, eins violett bis pink', 'Streifen: Schimmern von Blau bis Gold', 'Zähne: Lang. Sehr lang.']));
$fbT = loona_text('fursona.farben_titel', 'Meine Farben');
$farben = [];
foreach (['Fell', 'Eisblau', 'Mähne', 'Nachthimmel', 'Bauch und Pfoten', 'Rechtes Auge', 'Linkes Auge', 'Piercings'] as $i => $w) {
    $name = loona_text('fursona.farbe' . ($i + 1), $w);
    if ($name !== '') $farben[] = '<li class="lo-f' . ($i + 1) . '"><span aria-hidden="true"></span>' . $name . '</li>';
}
?>
<figure class="lo-ref"><?php echo loona_bild('ref', 'lo-ref-bild', true); ?><?php echo $bildtext !== '' ? "<figcaption>$bildtext</figcaption>" : ''; ?></figure>
<div class="lo-raster">
<?php if ($haupt !== '' || $sw || $danach !== ''): ?>
    <article class="lo-text sz-l">
        <?php echo $haupt; ?>

<?php if ($sw): ?>        <ul class="lo-marken">
<?php echo loona_li($sw); ?>
        </ul>
<?php endif; ?>
        <?php echo $danach; ?>

    </article>
<?php endif; ?>
<?php if ($mkT !== '' || $mk): ?>
    <aside class="lo-zettel sz-s">
        <?php echo loona_h2($mkT); ?>

<?php if ($mk): ?>        <dl>
            <?php echo loona_dl($mk); ?>

        </dl>
<?php endif; ?>
    </aside>
<?php endif; ?>
<?php if ($farben): ?>
    <section class="lo-zettel sz-xl"<?php echo loona_von($fbT, 'h-farben'); ?>>
        <?php echo loona_h2($fbT, 'h-farben'); ?>

        <ul class="lo-farben">
<?php echo implode('', $farben); ?>
        </ul>
    </section>
<?php endif; ?>
</div>
