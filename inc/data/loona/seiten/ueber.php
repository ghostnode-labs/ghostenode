<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<div class="lo-raster">
    <article class="lo-text sz-l">
        <p class="lo-gross">Hi, ich bin Sylvie. Online bin ich vor allem als Loona unterwegs.</p>
        <p>Beides bin ich, du musst dich also nicht entscheiden. Wenn du mich ansprichst, nimm am liebsten Sylvie und sprich mich bitte weiblich an. Das ist mir wirklich wichtig, und es kränkt mich ziemlich schnell, wenn jemand es nicht macht.</p>
        <p>Und weil es zu mir gehört: Ich bin ein Trans Girl, pansexuell und glücklich vergeben.</p>
        <p>Die Furry-Community ist ein großer Teil von mir, und ich bin ein ziemlich fester Teil von ihr. Viel Zeit geht außerdem in VRChat, ins Gaming, in Technik und in eigene Projekte, von denen ich eigentlich immer mindestens eins offen habe. Eins davon ist <?php echo loona_a('sylvanclub', 'The Sylvan Club'); ?>, mein Club in VRChat.</p>
        <p>Ich probiere gern neue Sachen aus. Linux, Server, Docker, Webseiten, VR, Computer, Netzwerke, Community-Systeme: Wenn man daran schrauben kann, schraube ich vermutlich irgendwann dran.</p>
        <p>Auch offline bin ich gern unterwegs, auf Conventions und Treffen. Ich lerne gern neue Menschen kennen, verbringe Zeit mit ihnen und sammle Erlebnisse, von denen man später noch erzählt.</p>
        <p>Und ja, ich bin eine Nachteule. Manchmal auch eine chaotische. Wenn mir um halb was weiß ich eine technische Idee kommt, kann es gut sein, dass ich sofort anfange, daran herumzubasteln. Schlaf läuft ja nicht weg <?php echo loona_emoji('🦉'); ?></p>
    </article>
    <aside class="lo-zettel sz-s">
        <h2>Kurz &amp; knapp</h2>
        <dl>
            <dt>So nennst du mich</dt><dd>Sylvie</dd>
            <dt>Anrede</dt><dd>weiblich (sie/ihr)</dd>
            <dt>Online-Name</dt><dd>Loona</dd>
            <dt>Fursona</dt><dd><?php echo loona_a('fursona', 'Loona'); ?></dd>
            <dt>Ich bin</dt><dd>Trans Girl, pansexuell</dd>
            <dt>Vergeben?</dt><dd>Ja, und glücklich damit</dd>
            <dt>Ordnungsgrad</dt><dd>kreatives Chaos</dd>
<?php $jetzt = loona_jetzt(); ?>
            <dt>Bei mir ist es gerade</dt><dd><?php echo $jetzt->format('H:i'); ?> Uhr. <?php echo e(loona_uhrspruch((int)$jetzt->format('G'))); ?></dd>
        </dl>
    </aside>
    <?php echo loona_bild('schlaf', 'lo-sticker sz-s'); ?>
    <section class="lo-zettel sz-l lo-mitte" aria-labelledby="h-kennen">
        <h2 id="h-kennen">Wenn wir uns noch nicht kennen</h2>
        <p>Schreib mich einfach an oder sag Hallo, wenn wir in derselben Welt stehen. Ein „Hi Sylvie“ reicht völlig. Wenn dir kein Thema einfällt: Frag mich nach Musik, nach einem Spiel oder danach, welcher Server gerade kaputt ist.</p>
        <p>Vorher einmal kurz <?php echo loona_a('grenzen', 'meine Grenzen'); ?> lesen, dann kann eigentlich nichts mehr schiefgehen.</p>
    </section>
</div>
