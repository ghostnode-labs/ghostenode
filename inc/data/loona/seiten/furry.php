<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$haupt = loona_absatz('furry.haupt', implode("\n\n", [
    'Furry heißt für mich nicht nur bunte Charaktere und große Pfoten. Die mag ich natürlich trotzdem sehr.',
    'Es geht mir um die Gemeinschaft. Darum, zusammen kreativ zu sein, Sachen zu erleben, über die man noch lange redet, und Menschen zu treffen, die ähnlich ticken wie ich.',
    'Dazu gehören Fursonas und Fursuits, Furry-Art, Abende in VRChat, Furwalks, Furdances und Conventions. Bei den meisten davon lernt man ganz nebenbei jemanden Neues kennen, ob man will oder nicht.',
    'Was ich daran besonders mag: Du kannst zeigen, wer du bist, und musst dich dafür nicht erklären. Meine Sona ist deshalb auch keine Rolle, in die ich schlüpfe. [Das bin einfach ich.](fursona)',
]), 'lo-gross');
$weiterT = loona_text('furry.weiter_titel', 'Gleich weiter');
$weiter = loona_liste('furry.weiter', "[Wer ist Loona?](fursona)\n[Mein Fursuit (irgendwann!)](fursuit)\n[Conventions & Treffen](conventions)");
$neuT = loona_text('furry.neu_titel', 'Du bist neu hier?');
$neu = loona_absatz('furry.neu', 'Du brauchst keinen Suit, keine Sona und auch sonst nichts, um dabei zu sein. Neugier reicht. Fragen sind okay, solange sie freundlich gemeint sind.');
$kunstT = loona_text('furry.kunst_titel', 'Kunst');
$kunst = loona_absatz('furry.kunst', 'Furry-Art lebt von den Leuten, die sie machen. Nenn sie also dazu, wenn du ihre Bilder teilst. KI-Bilder mag ich gar nicht, die nutzen die Arbeit anderer aus, oft ohne zu fragen. Bitte schick mir keine und lade Loona auch in keine KI.');
?>
<div class="lo-raster">
<?php if ($haupt !== ''): ?>
    <article class="lo-text sz-l">
        <?php echo $haupt; ?>

    </article>
<?php endif; ?>
<?php if ($weiterT !== '' || $weiter): ?>
    <aside class="lo-zettel sz-s">
        <?php echo loona_h2($weiterT); ?>

<?php if ($weiter): ?>        <ul><?php echo loona_li($weiter); ?></ul>
<?php endif; ?>
    </aside>
<?php endif; ?>
<?php if ($neuT !== '' || $neu !== ''): ?>
    <section class="lo-zettel sz-m"<?php echo loona_von($neuT, 'h-neu'); ?>>
        <?php echo loona_h2($neuT, 'h-neu'), $neu; ?>

    </section>
<?php endif; ?>
<?php if ($kunstT !== '' || $kunst !== ''): ?>
    <section class="lo-zettel sz-m"<?php echo loona_von($kunstT, 'h-kunst'); ?>>
        <?php echo loona_h2($kunstT, 'h-kunst'), $kunst; ?>

    </section>
<?php endif; ?>
</div>
