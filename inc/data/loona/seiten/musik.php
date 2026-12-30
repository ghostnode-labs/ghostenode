<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$gross = loona_text('musik.gross', 'EDM');
$buehne = loona_absatz('musik.buehne', 'Elektronische Musik ist mein Ding. Wenn der Drop kommt, ist das Gespräch kurz vorbei.');
$haupt = loona_absatz('musik.haupt', implode("\n\n", [
    'EDM steht ganz oben. Direkt danach kommen Pop und Rock.',
    'Dance Music läuft bei mir viel, Gaming Music auch, und wenn der Kopf mal Pause braucht (oder ich nachts noch an etwas sitze), darf es Lofi sein. Zwischen einem harten Drop und einem ruhigen Lied liegen bei mir manchmal genau null Sekunden.',
    'Musik ist für mich auch etwas Geselliges. Ich gehe gern auf Dance-Events und Musikveranstaltungen, in VR wie draußen. In VRChat habe ich dafür sogar einen eigenen Club: [The Sylvan Club](sylvanclub).',
    'KI-Musik ist nichts für mich. Hinter einem Lied soll ein Mensch stecken, der sich etwas dabei gedacht hat.',
]), 'lo-gross');
$laT = loona_text('musik.laeuft_titel', 'Läuft bei mir');
$la = loona_liste('musik.laeuft', "EDM\nPop\nRock\nDance Music\nGaming Music\nLofi");
?>
<section class="lo-buehnenlicht">
<?php if ($gross !== ''): ?>    <p class="lo-riesig"><?php echo $gross; ?></p>
<?php endif; ?>
    <?php echo $buehne; ?>

    <?php echo loona_welle(64); ?>
    <p class="lo-knoepfe" hidden><button type="button" class="lo-btn" data-drop>Drop!</button></p>
</section>
<div class="lo-raster">
<?php if ($haupt !== ''): ?>
    <article class="lo-text sz-l">
        <?php echo $haupt; ?>

    </article>
<?php endif; ?>
<?php if ($laT !== '' || $la): ?>
    <aside class="lo-zettel sz-s">
        <?php echo loona_h2($laT); ?>

<?php if ($la): ?>        <ul class="lo-marken"><?php echo loona_li($la); ?></ul>
<?php endif; ?>
    </aside>
<?php endif; ?>
</div>
