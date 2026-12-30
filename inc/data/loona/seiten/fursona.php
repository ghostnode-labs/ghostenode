<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<figure class="lo-ref"><?php echo loona_bild('ref', 'lo-ref-bild', true); ?><figcaption>Mein Ref Sheet. So sehe ich in VRChat aus.</figcaption></figure>
<div class="lo-raster">
    <article class="lo-text sz-l">
        <p class="lo-gross">Wenn ich von Loona erzähle, erzähle ich eigentlich von mir.</p>
        <p>Loona ist kein Charakter, den ich mir ausgedacht habe und dann spiele. Das bin ich, nur mit Fell und Säbelzähnen. Eine große Hintergrundgeschichte gibt es deshalb nicht. Ich mag einfach die Farben.</p>
        <p>Als Tier bin ich eine Mischung aus Novabeast und Säbelzahntiger: wild und nicht so leicht zu zähmen, mit scharfen Zähnen und trotzdem viel Flausch. Verspielt sowieso. Und ein bisschen mystisch, schließlich trage ich ein Stück Nachthimmel auf den Ohren.</p>
        <ul class="lo-marken">
<?php foreach (['wild', 'sharp', 'untamed', 'verspielt', 'flauschig', 'mystisch', 'Säbelzahntiger', 'Novabeast'] as $w) echo '<li>' . e($w) . '</li>'; ?>
        </ul>
        <p>Was das für dich heißt? Wenn du mit Loona redest, redest du mit mir. Was du zu ihr sagst oder mit ihr machst, kommt also bei mir an.</p>
        <p>Ob ich irgendwann auch mit echtem Fell vor dir stehe? Das ist der Plan: <?php echo loona_a('fursuit', 'zum Fursuit'); ?>.</p>
    </article>
    <aside class="lo-zettel sz-s">
        <h2>Woran du mich erkennst</h2>
        <dl>
            <dt>Fell</dt><dd>Türkis, mit hellem Bauch und hellen Pfoten</dd>
            <dt>Mähne und Schweif</dt><dd>Dunkelblau, wie lauter Blätter</dd>
            <dt>Ohren</dt><dd>Sternenhimmel an den Spitzen, dazu Piercings und Pinsel</dd>
            <dt>Augen</dt><dd>Eins blau, eins violett bis pink</dd>
            <dt>Streifen</dt><dd>Schimmern von Blau bis Gold</dd>
            <dt>Zähne</dt><dd>Lang. Sehr lang.</dd>
        </dl>
    </aside>
    <section class="lo-zettel sz-xl" aria-labelledby="h-farben">
        <h2 id="h-farben">Meine Farben</h2>
        <ul class="lo-farben">
<?php foreach (['f1' => 'Fell', 'f2' => 'Eisblau', 'f3' => 'Mähne', 'f4' => 'Nachthimmel', 'f5' => 'Bauch und Pfoten', 'f6' => 'Rechtes Auge', 'f7' => 'Linkes Auge', 'f8' => 'Piercings'] as $f => $w) echo '<li class="lo-' . $f . '"><span aria-hidden="true"></span>' . e($w) . '</li>'; ?>
        </ul>
    </section>
</div>
