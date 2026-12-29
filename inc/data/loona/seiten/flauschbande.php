<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<p class="lo-einleitung lo-gross">„Eine deutschsprachige Furry-Community für alle, die das Furry-Fandom lieben.“</p>
<div class="lo-raster">
    <article class="lo-text sz-l">
        <p>Die Flauschbande ist eine allgemeine Furry-Community. Sie hängt nicht nur an VRChat, du musst also kein Headset besitzen, um dazuzugehören.</p>
        <p>Offen ist sie grundsätzlich für Furries und für alle, die sich für das Fandom interessieren. Du weißt noch nicht, ob du eine Fursona willst? Völlig okay.</p>
        <p>Damit es für alle nett bleibt, gelten die <?php echo loona_a('regeln', 'Community-Regeln'); ?>.</p>
    </article>
    <aside class="lo-zettel lo-folgt sz-s">
        <h2>Mitmachen</h2>
        <p>Der Einladungslink folgt.</p>
    </aside>
    <section class="lo-zettel sz-xl" aria-labelledby="h-themen">
        <h2 id="h-themen">Worum es bei uns geht</h2>
        <ul class="lo-marken">
<?php foreach (['Furry', 'Gaming', 'VRChat', 'Fursonas', 'Fursuits', 'Kunst', 'Conventions', 'Furwalks', 'Furdances', 'Musik', 'Events', 'Gespräche', 'Freundschaften', 'Memes', 'gemeinsame Aktivitäten'] as $w) echo '<li>' . e($w) . '</li>'; ?>
        </ul>
    </section>
    <p class="lo-hinweis sz-xl">Du suchst den EDM-Club? Das ist etwas Eigenes: <?php echo loona_a('sylvanclub', 'The Sylvan Club'); ?>.</p>
</div>
