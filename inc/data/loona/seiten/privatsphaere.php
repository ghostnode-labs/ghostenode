<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<p class="lo-einleitung lo-gross">„Nicht alles, was privat ist, muss öffentlich sein.“</p>
<div class="lo-raster">
    <article class="lo-text sz-l">
        <p>Diese Seite zeigt mit Absicht nur meine Online-Identität. Meine Online-Namen sind Sylvie und Loona, und mehr Namen brauchst du hier nicht.</p>
        <p>Einen Klarnamen, eine private Adresse oder eine Telefonnummer wirst du nicht finden. Private Kontaktdaten stehen hier auch keine, außer ich habe sie ausdrücklich als öffentlichen Kontaktweg vorgesehen. Die stehen dann unter <?php echo loona_a('kontakt', 'Kontakt'); ?>.</p>
        <p>Wenn du mehr über mich weißt als das hier, behalte es bitte für dich. Das gilt auch für Fotos von Treffen: erst fragen, dann posten.</p>
        <p>Andersherum genauso. Was du mir im Vertrauen erzählst, landet nicht auf dieser Seite.</p>
    </article>
    <aside class="lo-zettel sz-s">
        <h2>Meine Namen</h2>
        <p class="lo-namen">Sylvie<br>Loona</p>
    </aside>
<?php if (loona_dm() !== ''): ?>
    <section class="lo-zettel sz-xl" aria-labelledby="h-besuch">
        <h2 id="h-besuch">Dein Besuch hier</h2>
        <p>Diese Seite setzt keine Cookies, führt keine Statistik, bindet keine fremden Dienste ein und schreibt keine Zugriffsprotokolle.</p>
    </section>
<?php endif; ?>
</div>
