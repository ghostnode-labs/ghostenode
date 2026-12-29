<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<div class="lo-raster">
    <article class="lo-text sz-l">
        <p class="lo-gross">VRChat ist ein wichtiger Teil meiner Online-Welt. Headset auf, und plötzlich habe ich Fangzähne.</p>
        <p>Am liebsten bin ich in ruhigen, gemütlichen Welten. Hinsetzen, quatschen, Musik im Hintergrund, und auf einmal ist es wieder viel zu spät. Zwischendurch dürfen es auch mal Spielwelten sein.</p>
        <p>Da treffe ich Freunde, lerne neue Leute kennen, gehe zu Events und hänge mit anderen Furries ab. Und ich kann dort so aussehen, wie ich mich fühle, statt nur ein Bild davon zu zeigen.</p>
        <p>Dance-Events gehören natürlich dazu, einen eigenen Club habe ich ja auch: <?php echo loona_a('sylvanclub', 'The Sylvan Club'); ?>. Und beim Thema Full Body Tracking geht es genau darum, dass nicht nur die Hände mittanzen. Ob das dann elegant aussieht, sei mal dahingestellt.</p>
    </article>
    <aside class="lo-zettel lo-neon sz-s">
        <h2>Stichworte</h2>
        <ul class="lo-marken">
<?php foreach (['VR', 'Gemütliche Welten', 'Spielwelten', 'Avatar', 'Full Body Tracking', 'Events', 'Dance-Events', 'Freunde', 'Furry-Community'] as $w) echo '<li>' . e($w) . '</li>'; ?>
        </ul>
    </aside>
    <section class="lo-zettel sz-xl" aria-labelledby="h-besuch">
        <h2 id="h-besuch">Bevor du mich besuchst</h2>
        <ul class="lo-ja">
            <li>Sag Sylvie zu mir</li>
            <li>Lass mir etwas Platz vor meinem Avatar</li>
            <li>Frag vor dem Umarmen</li>
            <li>Finger weg von der Nase</li>
        </ul>
        <p>Warum das so ist, steht bei <?php echo loona_a('grenzen', 'meinen Grenzen'); ?>. Meine Nase wird es dir danken.</p>
    </section>
</div>
