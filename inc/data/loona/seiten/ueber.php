<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$haupt = loona_absatz('ueber.haupt', implode("\n\n", [
    'Hi, ich bin Sylvie. Online bin ich vor allem als Loona unterwegs.',
    'Beides bin ich, du musst dich also nicht entscheiden. Wenn du mich ansprichst, nimm am liebsten Sylvie und sprich mich bitte weiblich an. Das ist mir wirklich wichtig, und es kränkt mich ziemlich schnell, wenn jemand es nicht macht.',
    'Und weil es zu mir gehört: Ich bin ein Trans Girl, pansexuell und glücklich vergeben.',
    'Die Furry-Community ist ein großer Teil von mir, und ich bin ein ziemlich fester Teil von ihr. Viel Zeit geht außerdem in VRChat, ins Gaming, in Technik und in eigene Projekte, von denen ich eigentlich immer mindestens eins offen habe. Eins davon ist [The Sylvan Club](sylvanclub), mein Club in VRChat.',
    'Ich probiere gern neue Sachen aus. Linux, Server, Docker, Webseiten, VR, Computer, Netzwerke, Community-Systeme: Wenn man daran schrauben kann, schraube ich vermutlich irgendwann dran.',
    'Auch offline bin ich gern unterwegs, auf Conventions und Treffen. Ich lerne gern neue Menschen kennen, verbringe Zeit mit ihnen und sammle Erlebnisse, von denen man später noch erzählt.',
    'Und ja, ich bin eine Nachteule. Manchmal auch eine chaotische. Wenn mir um halb was weiß ich eine technische Idee kommt, kann es gut sein, dass ich sofort anfange, daran herumzubasteln. Schlaf läuft ja nicht weg 🦉',
]), 'lo-gross');
$kurzT = loona_text('ueber.kurz_titel', 'Kurz & knapp');
$kurz = loona_paare('ueber.kurz', implode("\n", ['So nennst du mich: Sylvie', 'Anrede: weiblich (sie/ihr)', 'Online-Name: Loona', 'Fursona: [Loona](fursona)',
    'Ich bin: Trans Girl, pansexuell', 'Vergeben?: Ja, und glücklich damit', 'Ordnungsgrad: kreatives Chaos']));
$kennenT = loona_text('ueber.kennen_titel', 'Wenn wir uns noch nicht kennen');
$kennen = loona_absatz('ueber.kennen', "Schreib mich einfach an oder sag Hallo, wenn wir in derselben Welt stehen. Ein „Hi Sylvie“ reicht völlig. Wenn dir kein Thema einfällt: Frag mich nach Musik, nach einem Spiel oder danach, welcher Server gerade kaputt ist.\n\nVorher einmal kurz [meine Grenzen](grenzen) lesen, dann kann eigentlich nichts mehr schiefgehen.");
?>
<div class="lo-raster">
<?php if ($haupt !== ''): ?>
    <article class="lo-text sz-l">
        <?php echo $haupt; ?>

    </article>
<?php endif; ?>
    <aside class="lo-zettel sz-s">
        <?php echo loona_h2($kurzT); ?>

        <dl>
            <?php echo loona_dl($kurz); ?>

<?php $jetzt = loona_jetzt(); ?>
            <dt>Bei mir ist es gerade</dt><dd><?php echo $jetzt->format('H:i'); ?> Uhr. <?php echo e(loona_uhrspruch((int)$jetzt->format('G'))); ?></dd>
        </dl>
    </aside>
    <?php echo loona_bild('schlaf', 'lo-sticker sz-s'); ?>
<?php if ($kennenT !== '' || $kennen !== ''): ?>
    <section class="lo-zettel sz-l lo-mitte"<?php echo loona_von($kennenT, 'h-kennen'); ?>>
        <?php echo loona_h2($kennenT, 'h-kennen'), $kennen; ?>

    </section>
<?php endif; ?>
</div>
