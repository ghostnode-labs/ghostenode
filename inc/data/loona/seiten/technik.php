<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<div class="lo-raster">
    <article class="lo-text sz-l">
        <p class="lo-gross">Ich bastle gern selbst an technischen Lösungen. Funktionieren muss es nicht beim ersten Versuch. Beim zwölften wäre schön.</p>
        <p>Ein bisschen „Warum funktioniert das jetzt nicht?“ gehört einfach dazu. Wenn etwas technisch nicht funktioniert, muss ich natürlich erst einmal herausfinden, warum. Und dann verbringe ich vermutlich viel zu lange damit. <?php echo loona_emoji('😂'); ?></p>
        <p>Am liebsten läuft bei mir Zeug auf eigener Hardware oder wenigstens auf einem eigenen Server, an dem ich alles selbst verstellen (und kaputt machen) darf.</p>
    </article>
    <pre class="lo-terminal sz-s" aria-label="Ein kleiner Witz als Terminalfenster"><code>$ sudo systemctl restart alles
$ echo "diesmal aber"
diesmal aber
$ date +%H:%M
03:12</code></pre>
    <section class="lo-zettel sz-xl" aria-labelledby="h-womit">
        <h2 id="h-womit">Womit ich mich rumschlage</h2>
        <ul class="lo-marken lo-mono">
<?php foreach (['Linux', 'Computer', 'PC-Hardware', 'Server', 'Docker', 'Webhosting', 'Netzwerke', 'Webseiten', 'Discord', 'VR-Technik', 'Selfhosting', 'Community-Systeme', 'Minecraft-Server', 'Automatisierung'] as $w) echo '<li>' . e($w) . '</li>'; ?>
        </ul>
    </section>
</div>
