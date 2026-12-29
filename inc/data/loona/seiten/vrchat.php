<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<div class="lo-raster">
    <article class="lo-text sz-l">
        <p class="lo-gross">VRChat ist ein wichtiger Teil meiner Online-Welt. Headset auf, und plötzlich habe ich Fangzähne.</p>
        <p>Da treffe ich Freunde, lerne neue Leute kennen, gehe zu Events und hänge mit anderen Furries ab. Loona kann dort richtig lebendig werden, statt nur auf einem Bild herumzustehen.</p>
        <p>Dance-Events gehören natürlich dazu. Und beim Thema Full Body Tracking geht es genau darum, dass nicht nur die Hände mittanzen. Ob das dann elegant aussieht, sei mal dahingestellt.</p>
        <p>Bevor du mich in VRChat besuchst, schau bitte kurz in <?php echo loona_a('grenzen', 'meine Grenzen'); ?>. Meine Nase wird es dir danken.</p>
    </article>
    <aside class="lo-zettel lo-neon sz-s">
        <h2>Stichworte</h2>
        <ul class="lo-marken">
<?php foreach (['VR', 'Virtuelle Welten', 'Avatar', 'Full Body Tracking', 'Events', 'Dance-Events', 'Freunde', 'Community', 'Furry-Community'] as $w) echo '<li>' . e($w) . '</li>'; ?>
        </ul>
    </aside>
</div>
