<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; }
$haupt = loona_absatz('technik.haupt', implode("\n\n", [
    'Ich bastle gern selbst an technischen Lösungen. Funktionieren muss es nicht beim ersten Versuch. Beim zwölften wäre schön.',
    'Ein bisschen „Warum funktioniert das jetzt nicht?“ gehört einfach dazu. Wenn etwas technisch nicht funktioniert, muss ich natürlich erst einmal herausfinden, warum. Und dann verbringe ich vermutlich viel zu lange damit. 😂',
    'Selfhosting hat es mir besonders angetan, weil ich da alles selbst verstellen (und kaputt machen) darf. Meine Daten liegen dann bei mir und nicht bei irgendeinem Konzern.',
    'Aus so einer Bastelei wird bei mir gern mal ein richtiges Projekt: eine Webseite, ein Bot, ein Server für die Community. Fertig ist davon nie etwas ganz, aber genau das macht Spaß.',
]), 'lo-gross');
$woT = loona_text('technik.womit_titel', 'Womit ich mich rumschlage');
$wo = loona_liste('technik.womit', implode("\n", ['Linux', 'Computer', 'PC-Hardware', 'Server', 'Docker', 'Webhosting', 'Netzwerke', 'Webseiten', 'Discord', 'VR-Technik', 'Selfhosting', 'Community-Systeme', 'Minecraft-Server', 'Automatisierung']));
?>
<div class="lo-raster">
<?php if ($haupt !== ''): ?>
    <article class="lo-text sz-m">
        <?php echo $haupt; ?>

    </article>
<?php endif; ?>
    <div class="lo-konsole sz-m">
        <pre class="lo-terminal" tabindex="0" role="log" aria-label="Kleine Spaß-Konsole"><code>$ systemctl restart alles
$ echo "diesmal aber"
diesmal aber
$ date +%H:%M
03:12</code></pre>
    </div>
    <?php echo loona_bild('panne', 'lo-sticker sz-s'); ?>
<?php if ($woT !== '' || $wo): ?>
    <section class="lo-zettel sz-l lo-mitte"<?php echo loona_von($woT, 'h-womit'); ?>>
        <?php echo loona_h2($woT, 'h-womit'); ?>

<?php if ($wo): ?>        <ul class="lo-marken lo-mono">
<?php echo loona_li($wo); ?>
        </ul>
<?php endif; ?>
    </section>
<?php endif; ?>
</div>
