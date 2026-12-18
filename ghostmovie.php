<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – Filme, Serien und Anime (Etappe P1a „Fundament“: Grundseite mit Seitenleiste, Reiter noch leer).
 * <title>GhostMovie</title>
 *   ghostmovie.php               Start (Stand der Datenquelle)
 *   ghostmovie.php?v=filme|serien|anime|kalender|bibliothek   Reiter – Platzhalter bis P1b–P1d
 *   ghostmovie.php?v=quellen     Quellen, Disclaimer (TMDB)
 * Logik: inc/modules/ghostmovie.php (Datenbank, Pflege), inc/modules/ghostmovie_tmdb.php (TMDB-Adapter, nur lesend). Plan: docs/ghostmovie-plan.md.
 * Besucher kontaktieren TMDB nie – das macht nur der Server. 18+ ist fest gesperrt (MV_ADULT_ENABLED = false): kein Menüpunkt, keine Route, kein Hinweis.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/ghostmovie_tmdb.php';
require_once __DIR__ . '/inc/modules/ghostmovie_cal.php';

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
    'bibliothek' => ['📚', 'Bibliothek', 'Deine Merkliste, Fortschritt und privater Kalender-Feed'],
    'quellen'    => ['ℹ️', 'Quellen', ''],
];

// Öffentlicher Kalender-Feed (P1c): ghostmovie.php?feed=ics[&art=…&typ=…&land=alle] – ganztägige Termine, SFW, ohne Konto/Personenbezug
if (($_GET['feed'] ?? '') === 'ics') {
    if (!mv_enabled()) { http_response_code(404); exit; }
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="ghostmovie.ics"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=1800');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    echo mv_cal_ics(mv_cal_filters($_GET));
    exit;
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
<?php if ($view === 'kalender'): ?>    <link rel="stylesheet" href="assets/css/ghostmovie-cal.css<?php echo $v('assets/css/ghostmovie-cal.css'); ?>">
<?php endif; ?>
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
echo '<div class="cm-grid nx-masonry">';
if ($view === 'start') {
    $state = mv_conf_state();
    echo '<section class="cm-card sz-xl"><div class="cm-eyebrow">Filme · Serien · Anime</div><h1>🎬 GhostMovie</h1>'
        . '<p class="cm-lead">Entdecken, merken und nichts verpassen: Filme, Serien und Anime mit Release-Kalender und Streaming-Finder – ohne Werbung, ohne Tracking.</p></section>';
    if (!mv_enabled()) echo '<section class="cm-card sz-xl"><h2>Gerade ausgeschaltet</h2><p class="cm-empty">GhostMovie ist im Moment ausgeschaltet.</p></section>';
    elseif ($state !== 'ok') echo '<section class="cm-card sz-xl"><h2>Datenquelle nicht eingerichtet</h2><p class="cm-empty">Die Datenquelle ist noch nicht eingerichtet – die Film- und Serienlisten erscheinen, sobald das erledigt ist.</p></section>';
    else echo '<section class="cm-card sz-xl"><h2>Bereit</h2><p class="cm-empty">Die Datenquelle ist eingerichtet. Die Reiter Filme, Serien, Anime, Kalender und Bibliothek folgen in den nächsten Etappen.</p></section>';
} elseif ($view === 'kalender') {
    echo !mv_enabled() ? '<section class="cm-card sz-xl"><h2>Gerade ausgeschaltet</h2><p class="cm-empty">GhostMovie ist im Moment ausgeschaltet.</p></section>' : mv_cal_view_html($_GET);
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
