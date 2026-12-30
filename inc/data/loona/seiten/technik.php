<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<div class="lo-raster">
    <article class="lo-text sz-m">
        <p class="lo-gross">Ich bastle gern selbst an technischen Lösungen. Funktionieren muss es nicht beim ersten Versuch. Beim zwölften wäre schön.</p>
        <p>Ein bisschen „Warum funktioniert das jetzt nicht?“ gehört einfach dazu. Wenn etwas technisch nicht funktioniert, muss ich natürlich erst einmal herausfinden, warum. Und dann verbringe ich vermutlich viel zu lange damit. <?php echo loona_emoji('😂'); ?></p>
        <p>Selfhosting hat es mir besonders angetan, weil ich da alles selbst verstellen (und kaputt machen) darf. Meine Daten liegen dann bei mir und nicht bei irgendeinem Konzern.</p>
        <p>Aus so einer Bastelei wird bei mir gern mal ein richtiges Projekt: eine Webseite, ein Bot, ein Server für die Community. Fertig ist davon nie etwas ganz, aber genau das macht Spaß.</p>
    </article>
    <div class="lo-konsole sz-m">
        <pre class="lo-terminal" tabindex="0" role="log" aria-label="Kleine Spaß-Konsole"><code>$ systemctl restart alles
$ echo "diesmal aber"
diesmal aber
$ date +%H:%M
03:12</code></pre>
    </div>
    <?php echo loona_bild('panne', 'lo-sticker sz-s'); ?>
    <section class="lo-zettel sz-l lo-mitte" aria-labelledby="h-womit">
        <h2 id="h-womit">Womit ich mich rumschlage</h2>
        <ul class="lo-marken lo-mono">
<?php foreach (['Linux', 'Computer', 'PC-Hardware', 'Server', 'Docker', 'Webhosting', 'Netzwerke', 'Webseiten', 'Discord', 'VR-Technik', 'Selfhosting', 'Community-Systeme', 'Minecraft-Server', 'Automatisierung'] as $w) echo '<li>' . e($w) . '</li>'; ?>
        </ul>
    </section>
</div>
