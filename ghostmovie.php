<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – Filme, Serien und Anime (Etappe P1a „Fundament“: Grundseite mit Seitenleiste, Reiter noch leer).
 * <title>GhostMovie</title>
 *   ghostmovie.php               Start (Stand der Datenquelle)
 *   ghostmovie.php?v=filme|serien|anime|kalender   Reiter – Platzhalter bis P1b–P1c
 *   ghostmovie.php?v=bibliothek  Merkliste, Fortschritt, Einstellungen, private Feeds (P1d, Konto)
 *   ghostmovie.php?ics=<token>   privater Kalender-Feed (nur Hash gespeichert, widerrufbar)
 *   ghostmovie.php?v=quellen     Quellen, Disclaimer (TMDB)
 * Logik: inc/modules/ghostmovie.php (Datenbank, Pflege), inc/modules/ghostmovie_tmdb.php (TMDB-Adapter, nur lesend). Plan: docs/ghostmovie-plan.md.
 * Besucher kontaktieren TMDB nie – das macht nur der Server. 18+ ist fest gesperrt (MV_ADULT_ENABLED = false): kein Menüpunkt, keine Route, kein Hinweis.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/ghostmovie_tmdb.php';
require_once __DIR__ . '/inc/modules/ghostmovie_lib.php';   // P1d: Konto (Watchlist, Fortschritt, Einstellungen, private Feeds)

// nur einfache Werte (Text) zulassen – ?v[]=… wird ignoriert
foreach (['_GET', '_POST'] as $__g) foreach ($GLOBALS[$__g] as $__k => $__v) if (!is_string($__v)) unset($GLOBALS[$__g][$__k]);
unset($__g, $__k, $__v);

/** Reiter der Seitenleiste: Schlüssel => [Symbol, Name, Platzhaltertext oder ''] */
const MV_VIEWS = [
    'start'      => ['🏠', 'Start', ''],
    'filme'      => ['🎞️', 'Filme', 'Filme entdecken, suchen und merken'],
    'serien'     => ['📺', 'Serien', 'Serien entdecken, Staffeln und Episoden'],
    'anime'      => ['🌸', 'Anime', 'Anime entdecken – erkannt über Genre und Originalsprache'],
    'kalender'   => ['📅', 'Kalender', 'Release-Kalender für Kino, Streaming und neue Folgen'],
    'bibliothek' => ['📚', 'Bibliothek', ''],
    'quellen'    => ['ℹ️', 'Quellen', ''],
];

// 🔒 privater Kalender-Feed (P1d): ghostmovie.php?ics=<token> – ohne Sitzung, ohne Cookie
if (isset($_GET['ics'])) mv_feed_serve((string)$_GET['ics']);

$me = current_user();
// Aktionen des Kontos (P1d): POST + Formular-Schlüssel + gleiche Herkunft, nur eigene Daten, danach Weiterleitung (POST/Redirect/GET)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    gm_guard_post();
    $to = 'ghostmovie.php?v=bibliothek';
    try { $to = mv_lib_post($me, $_POST); }
    catch (InvalidArgumentException $e) { gm_flash($e->getMessage(), true); }
    catch (Throwable $e) { error_log('ghostmovie: ' . get_class($e)); gm_flash('Interner Fehler – bitte später erneut versuchen.', true); }
    gm_redirect($to);
}

$view = (string)($_GET['v'] ?? 'start');
if (!isset(MV_VIEWS[$view])) $view = 'start';

header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: object-src 'none'; base-uri 'self'; frame-ancestors 'self'");
$title = 'GhostMovie' . ($view !== 'start' ? ' – ' . MV_VIEWS[$view][1] : '');
$v = static fn(string $f): string => '?v=' . (int)@filemtime(__DIR__ . '/' . $f);
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?php echo e($title); ?> · GhostNode</title>
    <meta name="description" content="Filme, Serien und Anime entdecken, Release-Kalender und Streaming-Finder – Daten von TMDB, ohne Werbung und Tracking.">
    <?php echo emoji_favicon('🎬'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/community.css">
    <link rel="stylesheet" href="assets/css/hubside.css<?php echo $v('assets/css/hubside.css'); ?>">
    <link rel="stylesheet" href="assets/css/ghostmovie.css<?php echo $v('assets/css/ghostmovie.css'); ?>">
</head>
<body class="cm hs-page">
<?php auth_corner(); ?>
<div class="wrapper hs-wrap">
<div class="hs-shell" data-hs-anchors>
    <aside class="hs-side" aria-label="GhostMovie Navigation">
        <button type="button" class="hs-side-toggle" aria-expanded="false" aria-controls="mvTabs"><span aria-hidden="true">☰</span> <b data-hs-now><?php echo e(MV_VIEWS[$view][1]); ?></b></button>
        <nav class="hs-tabs" id="mvTabs" aria-label="Bereiche">
            <div class="hs-sgroup" role="group" aria-labelledby="mvSg">
                <div class="hs-shead" id="mvSg"><span aria-hidden="true">🎬</span>GhostMovie</div>
                <?php foreach (MV_VIEWS as $k => [$ic, $label]): ?>
                <a href="ghostmovie.php<?php echo $k === 'start' ? '' : '?v=' . $k; ?>"<?php echo $k === $view ? ' aria-current="page" class="active"' : ''; ?>><span aria-hidden="true"><?php echo $ic; ?></span><b><?php echo e($label); ?></b></a>
                <?php endforeach; ?>
            </div>
        </nav>
    </aside>
    <main class="hs-main mv-main" id="main">
<?php
echo gm_flash_html();
echo '<div class="cm-grid nx-masonry">';
if ($view === 'bibliothek') {
    echo mv_lib_view($me, $_GET);
} elseif ($view === 'start') {
    $state = mv_conf_state();
    echo '<section class="cm-card sz-xl"><div class="cm-eyebrow">Filme · Serien · Anime</div><h1>🎬 GhostMovie</h1>'
        . '<p class="cm-lead">Entdecken, merken und nichts verpassen: Filme, Serien und Anime mit Release-Kalender und Streaming-Finder – ohne Werbung, ohne Tracking.</p></section>';
    if (!mv_enabled()) echo '<section class="cm-card sz-xl"><h2>Gerade ausgeschaltet</h2><p class="cm-empty">GhostMovie ist im Moment ausgeschaltet.</p></section>';
    elseif ($state !== 'ok') echo '<section class="cm-card sz-xl"><h2>Datenquelle nicht eingerichtet</h2><p class="cm-empty">Die Datenquelle ist noch nicht eingerichtet – die Film- und Serienlisten erscheinen, sobald das erledigt ist.</p></section>';
    else echo '<section class="cm-card sz-xl"><h2>Bereit</h2><p class="cm-empty">Die Datenquelle ist eingerichtet. Die Reiter Filme, Serien, Anime, Kalender und Bibliothek folgen in den nächsten Etappen.</p></section>';
} elseif ($view === 'quellen') {
    echo '<section class="cm-card sz-xl"><h1>Quellen</h1><p class="cm-lead">Woher die Daten stammen und was wir damit (nicht) tun.</p>'
        . '<ul class="mv-list"><li><b>Film- und Seriendaten:</b> <a href="' . e(MV_TMDB_HOME) . '" target="_blank" rel="noopener noreferrer"><span data-no-i18n>TMDB</span></a> (themoviedb.org) – nur lesend, nur von unserem Server abgerufen.</li>'
        . '<li><b>Speicherdauer:</b> Daten von TMDB halten wir höchstens 150 Tage zwischen (TMDB erlaubt höchstens 6 Monate).</li>'
        . '<li><b>Nichtkommerziell:</b> GhostMovie ist werbefrei und nicht auf Einnahmen ausgerichtet.</li>'
        . '<li><b>Datenschutz:</b> Deine IP-Adresse und deine Kontodaten gehen nie an TMDB. Suchbegriffe werden nicht gespeichert.</li></ul></section>';
} else {
    [$ic, $label, $what] = MV_VIEWS[$view];
    echo '<section class="cm-card sz-xl"><div class="cm-eyebrow">' . e($label) . '</div><h1>' . $ic . ' ' . e($label) . '</h1><p class="cm-lead">' . e($what) . '.</p>'
        . '<p class="cm-empty">Dieser Bereich kommt in P1b–P1d.</p></section>';
}
echo '</div>' . mv_attribution_html();
?>
    </main>
</div>
</div>
<script src="assets/js/hubside.js<?php echo $v('assets/js/hubside.js'); ?>"></script>
</body>
</html>
