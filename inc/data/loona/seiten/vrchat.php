<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$haupt = loona_absatz('vrchat.haupt', implode("\n\n", [
    'VRChat ist ein wichtiger Teil meiner Online-Welt. Headset auf, und plötzlich habe ich Fangzähne.',
    'Am liebsten bin ich in ruhigen, gemütlichen Welten. Hinsetzen, quatschen, Musik im Hintergrund, und auf einmal ist es wieder viel zu spät. Zwischendurch dürfen es auch mal Spielwelten sein.',
    'Da treffe ich Freunde, lerne neue Leute kennen, gehe zu Events und hänge mit anderen Furries ab. Und ich kann dort so aussehen, wie ich mich fühle, statt nur ein Bild davon zu zeigen.',
    'Dance-Events gehören natürlich dazu, einen eigenen Club habe ich ja auch: [The Sylvan Club](sylvanclub). Und beim Thema Full Body Tracking geht es genau darum, dass nicht nur die Hände mittanzen. Ob das dann elegant aussieht, sei mal dahingestellt.',
]), 'lo-gross');
$swT = loona_text('vrchat.stichworte_titel', 'Stichworte');
$sw = loona_liste('vrchat.stichworte', implode("\n", ['VR', 'Gemütliche Welten', 'Spielwelten', 'Avatar', 'Full Body Tracking', 'Events', 'Dance-Events', 'Freunde', 'Furry-Community']));
$beT = loona_text('vrchat.besuch_titel', 'Bevor du mich besuchst');
$be = loona_liste('vrchat.besuch', "Sag Sylvie zu mir\nLass mir etwas Platz vor meinem Avatar\nFrag vor dem Umarmen\nFinger weg von der Nase");
$beX = loona_absatz('vrchat.besuch_text', 'Warum das so ist, steht bei [meinen Grenzen](grenzen). Meine Nase wird es dir danken.');
?>
<div class="lo-raster">
<?php if ($haupt !== ''): ?>
    <article class="lo-text sz-l">
        <?php echo $haupt; ?>

    </article>
<?php endif; ?>
<?php if ($swT !== '' || $sw): ?>
    <aside class="lo-zettel lo-neon sz-s">
        <?php echo loona_h2($swT); ?>

<?php if ($sw): ?>        <ul class="lo-marken">
<?php echo loona_li($sw); ?>
        </ul>
<?php endif; ?>
    </aside>
<?php endif; ?>
<?php if ($beT !== '' || $be || $beX !== ''): ?>
    <section class="lo-zettel sz-xl"<?php echo loona_von($beT, 'h-besuch'); ?>>
        <?php echo loona_h2($beT, 'h-besuch'); ?>

<?php if ($be): ?>        <ul class="lo-ja">
            <?php echo loona_li($be); ?>

        </ul>
<?php endif; ?>
        <?php echo $beX; ?>

    </section>
<?php endif; ?>
</div>
