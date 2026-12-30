<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$spruch = loona_absatz('privatsphaere.spruch', '„Nicht alles, was privat ist, muss öffentlich sein.“', 'lo-einleitung lo-gross');
$haupt = loona_absatz('privatsphaere.haupt', implode("\n\n", [
    'Diese Seite zeigt mit Absicht nur meine Online-Identität. Meine Online-Namen sind Sylvie und Loona, und mehr Namen brauchst du hier nicht.',
    'Einen Klarnamen, eine private Adresse oder eine Telefonnummer wirst du nicht finden. Private Kontaktdaten stehen hier auch keine, außer ich habe sie ausdrücklich als öffentlichen Kontaktweg vorgesehen. Die stehen dann unter [Kontakt](kontakt).',
    'Wenn du mehr über mich weißt als das hier, behalte es bitte für dich. Das gilt auch für Fotos von Treffen: erst fragen, dann posten.',
    'Andersherum genauso. Was du mir im Vertrauen erzählst, landet nicht auf dieser Seite.',
]));
$naT = loona_text('privatsphaere.namen_titel', 'Meine Namen');
$namen = loona_liste('privatsphaere.namen', "Sylvie\nLoona");
?>
<?php echo $spruch !== '' ? $spruch . "\n" : ''; ?>
<div class="lo-raster">
<?php if ($haupt !== ''): ?>
    <article class="lo-text sz-l">
        <?php echo $haupt; ?>

    </article>
<?php endif; ?>
<?php if ($naT !== '' || $namen): ?>
    <aside class="lo-zettel sz-s">
        <?php echo loona_h2($naT); ?>

<?php if ($namen): ?>        <p class="lo-namen"><?php echo implode('<br>', $namen); ?></p>
<?php endif; ?>
    </aside>
<?php endif; ?>
<?php if (loona_dm() !== ''): ?>
    <section class="lo-zettel sz-xl" aria-labelledby="h-besuch">
        <h2 id="h-besuch">Dein Besuch hier</h2>
        <p>Diese Seite setzt keine Cookies, führt keine Statistik, bindet keine fremden Dienste ein und schreibt keine Zugriffsprotokolle.</p>
    </section>
<?php endif; ?>
</div>
