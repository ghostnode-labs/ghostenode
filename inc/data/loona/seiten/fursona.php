<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<div class="lo-raster">
    <figure class="lo-wappen sz-s"><?php echo loona_emblem('lo-wappen-bild', true); ?><figcaption>Mein Wappentier, grob skizziert. Richtige Bilder von Loona folgen.</figcaption></figure>
    <article class="lo-text sz-l">
        <p class="lo-gross">Loona ist ein Hybrid aus Novabeast und Säbelzahntiger.</p>
        <p>Sie ist wild und nicht so leicht zu zähmen, hat scharfe Zähne und trotzdem viel Flausch. Verspielt ist sie sowieso. Und ein bisschen mystisch, als hätte sie ein Stück Nachthimmel im Fell hängen.</p>
        <ul class="lo-marken">
<?php foreach (['wild', 'sharp', 'untamed', 'verspielt', 'flauschig', 'mystisch', 'Säbelzahntiger', 'Novabeast'] as $w) echo '<li>' . e($w) . '</li>'; ?>
        </ul>
        <p>Ob sie irgendwann auch in echt vor dir steht? Das ist der Plan: <?php echo loona_a('fursuit', 'zum Fursuit'); ?>.</p>
    </article>
</div>
