<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Startseite: GhostNode ist eine Community und ein kostenloser Dienst, der freie Software (Open Source) an alle weitergibt.
 * Aufbau: Hero (eine Hauptaktion) → Was ist GhostNode? → Unsere Dienste (Karten je Dienst, Live-Link nur wenn eingerichtet, sonst „bald“,
 * mit Projekt + Lizenz + Link) → Unsere Apps → Wofür wir stehen → So machst du mit → Fußzeile.
 * Daten der Dienste: inc/modules/landing.php. Bilder-Plätze: eigenes Bild hochladen in der Zentrale (Seiten → „Startseite: Bilder der Dienste“).
 * Raster: 4 Spalten (schmal 2, Handy 1), Kacheln sz-s/m/l/xl, lückenlos (assets/css/landing.css). Kein 18+-Inhalt, kein Hinweis darauf.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/dcwidget.php';
require_once __DIR__ . '/inc/modules/landing.php';

auth_require_setup();
pages_sync();
$db = site_db();
$settings = site_settings();
$user = current_user();
$urls = function_exists('sitenav_service_urls') ? sitenav_service_urls() : [];
$chatUrl = (string)($urls['chat'] ?? '');

/** rel="me": bestätigt die Mastodon-Profile (grüner Haken am Webseiten-Link im Profil) – Besitzerin und GhostNode-Bot */
const LANDING_REL_ME = ['https://social.ghostnode-labs.dev/@xXLoonaXx', 'https://social.ghostnode-labs.dev/@8'];
const LANDING_LINKS = [
    'github'  => 'https://github.com/ghostnode-labs',
    'discord' => 'https://discord.gg/YaktdxVr2C',
    'signing' => 'https://github.com/ghostnode-labs/vrc_nexus/blob/claude/friendly-gates-kzgsll/CODE_SIGNING_POLICY.md',
];

// Seiten aus dem Register (für „offen für Gäste?“ der eigenen Seiten)
$pages = [];
foreach ($db->query('SELECT * FROM pages ORDER BY sort, title')->fetchAll() as $p) {
    if (!page_visible_in_index($p, false, true)) continue;   // Dienste aus Mitglieder-Kategorien bleiben auf der Startseite: „Anmelden & öffnen“ statt „Bald“
    $p['ok'] = page_access_ok($p) && !page_guest_closed($p);
    $p['href'] = $p['ok'] ? page_href($p) : 'admin.php?next=' . urlencode(page_href($p));
    $pages[$p['slug']] = $p;
}
$hidden = $user ? [] : page_guest_hidden_hrefs();   // Seiten „nur angemeldet – unsichtbar“: auch feste Verweise weglassen
$services = landing_services($urls, $pages, $hidden);
$zeig = fn(string $href): bool => !page_href_hidden($href, $hidden);
require_once __DIR__ . '/inc/core/support.php';
$support = support_cfg();
$title = in_array($settings['site_title'], ['', 'Startseite'], true) ? 'GhostNode' : $settings['site_title'];
$joinHref = $user ? 'dashboard.php' : 'admin.php?next=dashboard.php';
$joinText = $user ? 'Zum Dashboard' : 'Kostenlos mitmachen';
/** Beschriftung der Alternativtexte der Dienste (was auf dem Bild zu sehen ist) */
$shotAlt = fn(string $n) => 'Ansicht von ' . $n . ' auf unserem Server';
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($title); ?> · Community & freie Dienste</title>
    <meta name="description" content="<?php echo e($title); ?> ist eine Community: kostenlose Dienste aus der Open-Source-Welt – Soziales Netz, Fotos, Chat, Cloud, Dokumente und Gameserver. Eigener Server in der EU, kein Tracking, eine GhostID für alles.">
    <meta property="og:title" content="<?php echo e($title); ?> · Community & freie Dienste">
    <meta property="og:description" content="Wir geben freie Software an euch weiter – kostenlos, auf eigenem Server in der EU, ohne Tracking.">
    <meta property="og:image" content="assets/img/landing/nexus-home.jpg">
    <?php foreach (LANDING_REL_ME as $rm) echo '<link rel="me" href="' . e($rm) . '">' . "\n    "; ?>
<?php echo emoji_favicon(); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/landing.css">
    <link rel="stylesheet" href="assets/css/dcwidget.css">
</head>
<body class="ld">
<nav class="ld-top" aria-label="Hauptmenü"><div class="ld-top-in">
    <a href="index.php" class="ld-brand"><span>◈</span> GHOST<b>NODE</b></a>
    <div class="ld-nav">
        <a href="#was">Was ist GhostNode?</a><a href="#dienste">Dienste</a><a href="#apps">Apps</a><a href="#werte">Wofür wir stehen</a><a href="#mitmachen">Mitmachen</a>
    </div>
    <div class="ld-right">
    <?php echo sitenav_theme_switch($user !== null); ?>
    <div class="ld-acc">
        <?php if ($user): ?>
            <a href="dashboard.php" class="btn btn-sm" title="Dashboard" aria-label="Dashboard"><?php echo gn_ui('ort'); ?><span class="ld-bt"> Dashboard</span></a>
            <?php if (can('admin.access')): ?><a href="admin.php" class="btn btn-sm" title="Zentrale" aria-label="Zentrale"><?php echo gn_ui('zahnrad'); ?><span class="ld-bt"> Zentrale</span></a><?php endif; ?>
        <?php else: ?>
            <a href="admin.php?next=dashboard.php" class="btn btn-sm" title="Anmelden" aria-label="Anmelden"><?php echo gn_ui('schloss'); ?><span class="ld-bt"> Anmelden</span></a>
        <?php endif; ?>
    </div>
    </div>
</div></nav>

<main id="main" class="ld-main">
<header class="ld-hero">
    <div class="ld-eyebrow">COMMUNITY // OPEN SOURCE // EU</div>
    <h1><?php echo e($title); ?></h1>
    <p class="ld-slogan">Wir sind eine Community. Kostenlos. Offen. Fair.</p>
    <p class="ld-lead">Wir betreiben freie Dienste auf unserem eigenen Server in der EU und geben sie an euch weiter. Ohne Tracking. Mit einer GhostID für alles.</p>
    <ul class="ld-chips" aria-label="Das Wichtigste in Kürze">
        <li>Community</li><li>Kostenlos</li><li>Open Source</li><li>Server in der EU</li><li>Kein Tracking</li><li>Eine GhostID für alles</li>
    </ul>
    <div class="ld-cta">
        <a class="btn btn-gold ld-big" href="<?php echo e($joinHref); ?>"><?php echo e($joinText); ?></a>
        <a class="ld-quiet" href="#was">Was ist GhostNode?</a>
    </div>
    <?php if (landing_static_shot('hero') !== ''): ?><div class="ld-hero-shot"><?php echo img_pic(landing_static_shot('hero'), 'Das Dashboard von GhostNode mit Widgets für Termine, Neuigkeiten und Dienste', 'eager'); ?></div><?php endif; ?>
</header>

<section class="ld-sec ld-mean" id="bedeutung" aria-labelledby="h-bedeutung">
    <div class="ld-grid">
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true">◈</span><h2 id="h-bedeutung" class="ld-mean-h"><?php echo e(GN_MEANING_TITLE); ?></h2></div>
        <?php foreach (GN_MEANING as [$mi, $mw, $mt]): ?>
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true"><?php echo gn_img(['Ghost' => 'ghostvpn', 'Node' => 'verknuepfungen', 'Labs' => 'labor'][$mw] ?? 'startseite', 36); ?></span><b><?php echo e($mw); ?></b><p><?php echo e($mt); ?></p></div>
        <?php endforeach; ?>
    </div>
</section>

<section class="ld-sec" id="was" aria-labelledby="h-was">
    <div class="ld-head"><span class="ld-eyebrow">ÜBER UNS</span><h2 id="h-was">Was ist GhostNode?</h2>
        <p>GhostNode ist ein Zuhause im Netz für Leute, die gern zusammen spielen, bauen und quatschen. Wir betreiben freie Software auf unserem Server. Du meldest dich einmal an und kannst alles nutzen.</p></div>
    <div class="ld-grid">
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true"><?= gn_ui('personen') ?></span><b>Eine Community</b><p>Hier sind Menschen, keine Zahlen. Wir helfen uns gegenseitig.</p></div>
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true"><?= gn_ui('geschenk') ?></span><b>Kostenlos</b><p>Die Dienste kosten dich nichts. Spenden sind freiwillig.</p></div>
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true"><?= gn_ui('offen') ?></span><b>Open Source</b><p>Die Software kommt aus der Open-Source-Welt. Der Quelltext ist offen.</p></div>
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true"><?= gn_ui('schluessel') ?></span><b>Eine GhostID</b><p>Ein Login für alle Dienste. Einmal anmelden, überall drin.</p></div>
    </div>
</section>

<section class="ld-sec" id="dienste" aria-labelledby="h-dienste">
    <div class="ld-head"><span class="ld-eyebrow">UNSERE DIENSTE</span><h2 id="h-dienste">Das betreiben wir für euch</h2>
        <p>Wir betreiben die Dienste. Die Software kommt aus der Open-Source-Welt – danke an alle, die sie bauen. Wir nennen jedes Projekt und seine Lizenz.</p></div>
    <div class="ld-grid">
        <?php foreach ($services as $s): $own = $s['project'] === 'eigener Code'; ?>
            <article class="ld-card ld-svc sz-m" id="dienst-<?php echo e($s['key']); ?>">
                <?php echo landing_shot_html($s['key'], $shotAlt($s['name']), $s['icon'], $s['color']); ?>
                <h3><span aria-hidden="true"><?php echo gn_icon_html($s['icon'], $s['name'], 24); ?></span> <?php echo e($s['name']); ?></h3>
                <p><?php echo e($s['text']); ?></p>
                <p class="ld-oss"><span class="ld-oss-k"><?php echo $own ? 'Gebaut von uns' : 'Basiert auf'; ?></span>
                    <a href="<?php echo e($s['purl']); ?>" target="_blank" rel="noopener"><?php echo e($s['project']); ?></a> · <span data-no-i18n><?php echo e($s['license']); ?></span></p>
                <div class="ld-svc-foot">
                    <?php if ($s['live'] !== ''): ?>
                        <a class="btn btn-sm" href="<?php echo e($s['live']); ?>"<?php echo str_starts_with($s['live'], 'http') ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo !empty($s['lock']) ? 'Anmelden &amp; öffnen →' : 'Öffnen →'; ?></a>
                    <?php else: ?>
                        <span class="ld-soon">Bald</span>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
    <p class="ld-note">Alle Programme und Lizenzen stehen offen in unserer Liste der Fremdsoftware. <a href="<?php echo e(LANDING_LINKS['github']); ?>" target="_blank" rel="noopener">Quelltext auf GitHub</a></p>
</section>

<section class="ld-sec" id="apps" aria-labelledby="h-apps">
    <div class="ld-head"><span class="ld-eyebrow">UNSERE APPS</span><h2 id="h-apps">Apps für Spielerinnen und Spieler</h2>
        <p>Auch unsere eigenen Apps sind offen und kostenlos. Alle Downloads findest du an einem Ort.</p></div>
    <div class="ld-grid">
        <article class="ld-card ld-svc sz-m">
            <?php echo landing_shot_html('app-vrc', 'Die Desktop-App VRC Nexus mit Freunden, Welten und Verlauf', '🥽', '#38d5e6'); ?>
            <h3><span aria-hidden="true"><?php echo gn_img('nexus', 24); ?></span> VRC Nexus</h3>
            <p>Der Begleiter für VRChat. Am PC, auf dem Handy und an der Uhr.</p>
            <?php if ($zeig('downloads.php')): ?><div class="ld-svc-foot"><a class="btn btn-sm" href="downloads.php">Downloads →</a></div><?php endif; ?>
        </article>
        <article class="ld-card ld-svc sz-m">
            <?php echo landing_shot_html('app-d2', 'Die App D2 Nexus für Destiny 2', '💠', '#6a9bcc'); ?>
            <h3><span aria-hidden="true"><?php echo gn_img('d2nexus', 24); ?></span> D2 Nexus</h3>
            <p>Inventar, Loadouts und Builds für Destiny 2.</p>
            <?php if ($zeig('downloads.php')): ?><div class="ld-svc-foot"><a class="btn btn-sm" href="downloads.php">Downloads →</a></div><?php endif; ?>
        </article>
        <article class="ld-card ld-svc sz-m">
            <?php echo landing_shot_html('app-bot', 'Das Dashboard des GhostNode-Bots für Discord', '🤖', '#8b95ff'); ?>
            <h3><span aria-hidden="true"><?php echo gn_img('ghostbot', 24); ?></span> Discord-Bot</h3>
            <p>Willkommen, Rollen, Level und Moderation für euren Discord-Server.</p>
            <?php if ($zeig('downloads.php')): ?><div class="ld-svc-foot"><a class="btn btn-sm" href="downloads.php">Mehr →</a></div><?php endif; ?>
        </article>
        <article class="ld-card ld-svc sz-m">
            <?php echo landing_shot_html('app-all', 'Die Downloadseite mit allen Apps und Werkzeugen', '⬇️', '#f3c262'); ?>
            <h3><span aria-hidden="true"><?= gn_ui('herunterladen') ?></span> Alle Downloads</h3>
            <p>Android, Uhr, Stream Deck, Twitch und Unity-Werkzeuge. Alles an einem Ort.</p>
            <div class="ld-svc-foot"><?php if ($zeig('downloads.php')): ?><a class="btn btn-sm" href="downloads.php">Zu den Downloads →</a><?php endif; ?><?php if ($zeig('market.php')): ?><a class="btn btn-sm" href="market.php">Marktplatz →</a><?php endif; ?></div>
        </article>
    </div>
    <p class="ld-note ld-sign"><span data-no-i18n lang="en">Free code signing provided by <a href="https://about.signpath.io/" target="_blank" rel="noopener">SignPath.io</a>, certificate by <a href="https://signpath.org/" target="_blank" rel="noopener">SignPath Foundation</a></span> · <a href="<?php echo e(LANDING_LINKS['signing']); ?>" target="_blank" rel="noopener">Code-Signing-Richtlinie</a></p>
</section>

<section class="ld-sec" id="werte" aria-labelledby="h-werte">
    <div class="ld-head"><span class="ld-eyebrow">WOFÜR WIR STEHEN</span><h2 id="h-werte">Unsere Regeln für uns</h2></div>
    <div class="ld-grid">
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true"><?= gn_ui('server') ?></span><b>Server in der EU</b><p>Unsere Daten liegen auf eigenen Servern in Deutschland.</p></div>
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true"><?= gn_ui('wolke') ?></span><b>Keine US-Cloud</b><p>Wegen CLOUD Act und FISA nutzen wir keine US-Dienste als Pflicht. Sie sind nur freiwillig und klar benannt.</p></div>
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true"><?= gn_ui('schild') ?></span><b>Datenschutz</b><p>Kein Tracking, keine Werbung. Du bestimmst, was du teilst.</p></div>
        <div class="ld-card sz-s"><span class="ld-ic" aria-hidden="true"><?= gn_ui('buch') ?></span><b>Offener Quelltext</b><p>Unser Code steht unter AGPL-3.0. Jede und jeder darf nachlesen.</p></div>
        <div class="ld-card sz-m"><span class="ld-ic" aria-hidden="true"><?= gn_ui('personen') ?></span><b>Moderation aus der Community</b><p>Ein Team aus Moderatorinnen, Moderatoren und Admins achtet auf einen freundlichen Ton. Entscheidungen sind nachvollziehbar, und du kannst Einspruch einlegen.</p>
            <?php if ($zeig('moderation.php')): ?><p><a href="moderation.php">Moderations-Hinweise</a></p><?php endif; ?></div>
        <div class="ld-card sz-m"><span class="ld-ic" aria-hidden="true"><?= gn_ui('herz') ?></span><b>Spenden sind freiwillig</b><p>Alles hier ist kostenlos und bleibt es. Wer mag, hilft bei den Serverkosten. Dafür gibt es keine Gegenleistung.</p>
            <p><a href="<?php echo e($support['kofi']); ?>" target="_blank" rel="noopener noreferrer">Ko-fi (US-Anbieter, freiwillig)</a></p></div>
    </div>
</section>

<section class="ld-sec" id="mitmachen" aria-labelledby="h-mit">
    <div class="ld-head"><span class="ld-eyebrow">SO MACHST DU MIT</span><h2 id="h-mit">In drei Schritten dabei</h2></div>
    <div class="ld-grid ld-links">
        <div class="ld-card ld-step sz-s"><span class="ld-num" aria-hidden="true">1</span><b>GhostID anlegen</b><p>Eine GhostID reicht für alle Dienste.</p>
            <p><a href="<?php echo e($joinHref); ?>"><?php echo $user ? 'Zum Dashboard' : 'Zur Anmeldung'; ?> →</a></p></div>
        <div class="ld-card ld-step sz-s"><span class="ld-num" aria-hidden="true">2</span><b>Dienste nutzen</b><p>Such dir aus, was dir gefällt, und leg los.</p>
            <p><a href="#dienste">Zu den Diensten →</a></p></div>
        <div class="ld-card ld-step sz-s"><span class="ld-num" aria-hidden="true">3</span><b>Mitquatschen</b><p>Komm in den GhostChat und sag Hallo.</p>
            <p><?php if ($chatUrl !== ''): ?><a href="<?php echo e($chatUrl); ?>" target="_blank" rel="noopener">GhostChat öffnen →</a><?php else: ?><span class="ld-soon">GhostChat kommt bald</span><?php endif; ?></p></div>
        <div class="ld-card ld-step sz-s"><span class="ld-num" aria-hidden="true">＋</span><b>Mithelfen</b><p>Ideen, Fehler, Übersetzungen – alles ist willkommen.</p>
            <p><a href="<?php echo e(LANDING_LINKS['github']); ?>" target="_blank" rel="noopener">GitHub →</a><?php if ($zeig('feedback.php')): ?> · <a href="feedback.php">Feedback</a><?php endif; ?></p></div>
        <?php echo dcwidget_card_html(LANDING_LINKS['discord']); ?>
    </div>
</section>
<script src="assets/js/dcwidget.js" defer></script>
<?php if ($user === null && isset($_GET['abgemeldet'])): ?><script src="assets/js/abgemeldet.js" defer></script>
<?php endif; ?>

</main>
<footer class="ld-foot">
    <nav aria-label="Rechtliches und Regeln"><a href="impressum.php">Impressum</a> · <a href="datenschutz.php">Datenschutz</a> · <a href="regeln.php">Regeln</a> · <a href="transparenz.php">Transparenz</a> · <a href="infrastruktur.php">Infrastruktur</a> · <a href="lizenzen.php">Quellen &amp; Lizenzen</a><?php if ($zeig('changelog.php')): ?> · <a href="changelog.php">Neuigkeiten</a><?php endif; ?></nav>
    <span>◈ <?php echo e($title); ?> · <?php echo date('Y'); ?></span>
</footer>
<?php echo site_i18n_tags(); ?>
</body>
</html>
