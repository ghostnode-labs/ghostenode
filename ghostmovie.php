<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – Filme, Serien und Anime (P1b Katalog, P1c Kalender, P1d Bibliothek, P1e Betrieb).
 * <title>GhostMovie</title>
 *   ghostmovie.php               Start (Trends, Kino, Fernsehen, Anime)
 *   ghostmovie.php?v=filme|serien|anime[&sort=&genre=&p=]   Entdecken-Listen (Anime: &typ=film|serie)
 *   ghostmovie.php?v=suche&q=…[&typ=alle|film|serie|anime&p=]   Suche
 *   ghostmovie.php?v=detail&t=film|serie&id=N[&tab=uebersicht|cast|staffeln|streaming|bilder|empfehlungen&s=Staffel&region=DE]   Detailseite (Medienart steht immer dabei)
 *   ghostmovie.php?img=<größe>/<datei>   Bild-Proxy mit eigenem Zwischenspeicher
 *   ghostmovie.php?v=kalender[&ansicht=&datum=&art=&typ=&land=&nur=]   Release-Kalender (P1c); ?feed=ics = öffentlicher Feed
 *   ghostmovie.php?v=bibliothek  Merkliste, Fortschritt, Einstellungen, private Feeds (P1d, Konto)
 *   ghostmovie.php?ics=<token>   privater Kalender-Feed (nur Hash gespeichert, widerrufbar)
 *   ghostmovie.php?v=quellen     Quellen, Disclaimer (TMDB)
 * Logik: inc/modules/ghostmovie.php (Datenbank, Pflege), ghostmovie_tmdb.php (TMDB-Adapter, nur lesend), ghostmovie_cat.php (Katalog, Anime, Streaming), ghostmovie_view.php (HTML),
 * ghostmovie_img.php (Bild-Proxy). Plan: docs/ghostmovie-plan.md.
 * Besucher kontaktieren TMDB nie – das macht nur der Server (auch Bilder). 18+ ist fest gesperrt (MV_ADULT_ENABLED = false): kein Menüpunkt, keine Route, kein Hinweis.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/ghostmovie_tmdb.php';
require_once __DIR__ . '/inc/modules/ghostmovie_view.php';
require_once __DIR__ . '/inc/modules/ghostmovie_cal.php';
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

/** Ansichten ohne eigenen Reiter in der Seitenleiste */
const MV_HIDDEN_VIEWS = ['suche' => ['🔎', 'Suche', ''], 'detail' => ['🎬', 'Titel', '']];

// Bild-Proxy: früh und ohne Seite (eigene Kopfzeilen, kein Cookie)
if (isset($_GET['img'])) { mv_img_serve((string)$_GET['img']); exit; }

// Öffentlicher Kalender-Feed (P1c): ghostmovie.php?feed=ics[&art=…&typ=…&land=alle] – ganztägige Termine, SFW, ohne Konto/Personenbezug
if (($_GET['feed'] ?? '') === 'ics') {
    if (!mv_enabled()) { http_response_code(404); exit; }
    // Bremse je IP-Kennwert (nicht umkehrbar, nur Zähler): höchstens 30 Abrufe je Minute – Kalender-Apps fragen selten, Abgraser oft
    if (mv_rate_over('feed|' . mv_ip_hash(), intdiv(time(), 60), 30)) { http_response_code(429); header('Retry-After: 60'); header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store'); exit("Zu viele Anfragen.\n"); }
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="ghostmovie.ics"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=1800');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    echo mv_cal_ics(mv_cal_filters($_GET));
    exit;
}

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

$view = (string)($_GET['v'] ?? (isset($_GET['t'], $_GET['id']) ? 'detail' : 'start'));   // ?t=film|serie&id=N ist die Kurzform der Detailseite
if (!isset(MV_VIEWS[$view]) && !isset(MV_HIDDEN_VIEWS[$view])) $view = 'start';
$viewDef = MV_VIEWS[$view] ?? MV_HIDDEN_VIEWS[$view];
$navView = isset(MV_VIEWS[$view]) ? $view : 'start';
$status = 200;
$pageTitle = '';

// ---------------------------------------------------------------- Inhalt zuerst bauen (damit der Statuscode stimmt), dann ausgeben
$p = max(1, min(500, (int)($_GET['p'] ?? 1)));
$sort = mv_clean_sort((string)($_GET['sort'] ?? 'pop'));
$genre = max(0, min(999999, (int)($_GET['genre'] ?? 0)));
$typ = (string)($_GET['typ'] ?? '');
$content = '';
// Bremse gegen Durchblättern/Abgrasen: jede neue Kombination kostet einen Abruf bei TMDB (Treffer im Zwischenspeicher sind billig) – höchstens 120 Katalogseiten je Minute und IP-Kennwert
$limited = in_array($view, ['filme', 'serien', 'anime', 'detail', 'suche'], true) && mv_rate_over('page|' . mv_ip_hash(), intdiv(time(), 60), 120);
if ($limited) {
    $status = 429; header('Retry-After: 60');
    $content .= '<section class="cm-card sz-xl"><h1>Zu viele Anfragen</h1><p class="cm-empty">Zu viele Anfragen – bitte kurz warten.</p></section>';
} elseif ($view === 'start') {
    $content .= '<section class="cm-card sz-xl"><div class="cm-eyebrow">Filme · Serien · Anime</div><h1>' . gn_img('ghostmovie', 32, '', '', false) . ' GhostMovie</h1>'
        . '<p class="cm-lead">Entdecken, merken und nichts verpassen: Filme, Serien und Anime mit Release-Kalender und Streaming-Finder – ohne Werbung, ohne Tracking.</p></section>';
    $content .= mv_search_card();
    if (!mv_enabled()) $content .= '<section class="cm-card sz-xl"><h2>Gerade ausgeschaltet</h2><p class="cm-empty">GhostMovie ist im Moment ausgeschaltet.</p></section>';
    else {
        $rows = mv_start_rows();
        $any = false;
        foreach ($rows as $r) if ($r['items']) $any = true;
        if (!$any) {
            $state = mv_conf_state();
            $content .= '<section class="cm-card sz-xl"><h2>' . ($state !== 'ok' ? 'Datenquelle nicht eingerichtet' : 'Gerade keine Einträge') . '</h2>'
                . ($state !== 'ok' ? '<p class="cm-empty">Die Datenquelle ist noch nicht eingerichtet – die Film- und Serienlisten erscheinen, sobald das erledigt ist.</p>' : mv_unavailable_html(['code' => 0])) . '</section>';
        } else foreach ($rows as $r) {
            if (!$r['items']) continue;
            $content .= '<section class="cm-card sz-xl"><div class="mv-rowhead"><h2>' . e($r['title']) . '</h2><a class="mv-more" href="' . e(mv_url($r['link'])) . '">Mehr anzeigen</a></div>' . mv_note_html($r) . mv_grid_html($r['items']) . '</section>';
        }
    }
} elseif (in_array($view, ['filme', 'serien', 'anime'], true)) {
    $f = ['page' => $p, 'sort' => $sort, 'genre' => $genre, 'typ' => $typ === 'film' ? 'film' : 'serie'];
    $titles = ['filme' => 'Filme', 'serien' => 'Serien', 'anime' => 'Anime'];
    $mtView = $view === 'filme' ? 'movie' : ($view === 'serien' ? 'tv' : ($f['typ'] === 'film' ? 'movie' : 'tv'));
    $content .= '<section class="cm-card sz-xl"><div class="cm-eyebrow">' . e($titles[$view]) . '</div><h1>' . gn_img(gn_img_key('mv:' . $view) ?? 'ghostmovie', 32, '', '', false) . ' ' . e($titles[$view]) . '</h1><p class="cm-lead">' . e($viewDef[2]) . '.</p></section>';
    $content .= mv_search_card('', $view === 'anime' ? 'anime' : ($view === 'filme' ? 'film' : 'serie'));
    if (!mv_enabled()) $content .= '<section class="cm-card sz-xl"><p class="cm-empty">GhostMovie ist im Moment ausgeschaltet.</p></section>';
    else {
        $content .= mv_filter_card($view, $f, mv_genres($mtView));
        $res = mv_catalog($view, $f);
        $base = ['v' => $view, 'sort' => $sort === 'pop' ? '' : $sort, 'genre' => $genre ?: '', 'typ' => $view === 'anime' && $f['typ'] === 'film' ? 'film' : ''];
        $content .= mv_results_card(MV_SORTS[$sort] . ($view === 'anime' ? ' · ' . ($f['typ'] === 'film' ? 'Anime-Filme' : 'Anime-Serien') : ''), $res, $base, 'Keine Treffer für diese Auswahl.');
        if ($view !== 'anime' && $res['ok']) $content .= '<p class="cm-hint mv-footnote">Anime steht im eigenen Reiter „Anime“ – jeder Titel erscheint nur einmal.</p>';
    }
} elseif ($view === 'suche') {
    $q = trim(preg_replace('/\s+/u', ' ', (string)($_GET['q'] ?? '')));
    $q = mb_substr($q, 0, 100);
    $st = in_array($typ, ['film', 'serie', 'anime'], true) ? $typ : 'alle';
    $content .= mv_search_card($q, $st);
    if ($q === '') $content .= '<section class="cm-card sz-xl"><h2>Suche</h2><p class="cm-empty">Gib oben einen Titel ein. Suchbegriffe werden nicht gespeichert und nicht mit dir verknüpft.</p></section>';
    elseif (!mv_enabled()) $content .= '<section class="cm-card sz-xl"><p class="cm-empty">GhostMovie ist im Moment ausgeschaltet.</p></section>';
    elseif (mv_rate_over('search|' . mv_ip_hash(), intdiv(time(), 60), 20)) { $status = 429; header('Retry-After: 60'); $content .= '<section class="cm-card sz-xl"><p class="cm-empty">Zu viele Suchanfragen – bitte eine Minute warten.</p></section>'; }
    else {
        $res = mv_search($q, $st, $p);
        $content .= mv_results_card('Treffer', $res, ['v' => 'suche', 'q' => $q, 'typ' => $st === 'alle' ? '' : $st], 'Keine Treffer. Versuch es mit einem anderen Titel oder einer anderen Schreibweise.');
    }
} elseif ($view === 'detail') {
    $mt = mv_t_to_mtype((string)($_GET['t'] ?? ''));
    $id = 0;
    try { $id = mv_id($_GET['id'] ?? ''); } catch (MvRule $e) { $id = 0; }
    $r = $mt !== null && $id > 0 && mv_enabled() ? mv_detail($mt, $id) : null;
    if ($mt === null || $id === 0 || ($r !== null && !$r['ok'] && (int)$r['code'] === 404)) {
        $status = 404;
        $content .= mv_search_card() . '<section class="cm-card sz-xl"><h1>Nicht gefunden</h1><p class="cm-empty">Diesen Titel gibt es nicht (oder nicht als diese Art). Versuch die Suche.</p></section>';
        $pageTitle = 'Nicht gefunden';
    } elseif ($r === null || !$r['ok']) {
        $status = 503;
        $content .= mv_search_card() . '<section class="cm-card sz-xl"><h1>Gerade nicht abrufbar</h1>' . mv_unavailable_html($r ?? ['code' => 0]) . '</section>';
    } else {
        $d = $r['data'];
        $tab = (string)($_GET['tab'] ?? 'uebersicht');
        if (!isset(MV_TABS[$tab]) || ($tab === 'staffeln' && $mt !== 'tv')) $tab = 'uebersicht';
        $pageTitle = $d['title'];
        $navView = $d['cls'] === 'anime' ? 'anime' : ($mt === 'movie' ? 'filme' : 'serien');
        $content .= mv_search_card() . mv_detail_hero($d) . mv_note_html($r)
            . '<section class="cm-card sz-xl mv-keep"><h2>Merken</h2>' . mv_lib_actions_html($me, $mt, $id, mv_detail_url($mt, $id)) . '</section>' . mv_tabs_html($mt, $id, $tab);
        if ($tab === 'uebersicht') $content .= mv_tab_overview($d);
        elseif ($tab === 'cast') $content .= mv_tab_cast($d);
        elseif ($tab === 'staffeln') {
            $sel = isset($_GET['s']) && preg_match('/^\d{1,3}$/', (string)$_GET['s']) && (int)$_GET['s'] <= 500 ? (int)$_GET['s'] : -1;
            $season = null;
            if ($sel >= 0) { $sr = mv_season($id, $sel); $season = $sr['ok'] ? $sr['data'] : null; }
            $content .= mv_tab_seasons($d, $season, $sel);
        } elseif ($tab === 'streaming') {
            $region = mv_pick_region($_GET['region'] ?? '', (array)$d['providers']);
            mv_avail_sync($mt, $id, $region, (array)($d['providers'][$region] ?? []), (int)$r['fetched']);
            $content .= mv_tab_streaming($d, $region, mv_avail_new($mt, $id, $region), (int)$r['fetched'], (bool)$r['stale']);
        } elseif ($tab === 'bilder') $content .= mv_tab_images($d);
        else $content .= mv_tab_recs($d);
    }
} elseif ($view === 'bibliothek') {
    $content .= mv_lib_view($me, $_GET);
} elseif ($view === 'kalender') {
    $content .= !mv_enabled() ? '<section class="cm-card sz-xl"><h2>Gerade ausgeschaltet</h2><p class="cm-empty">GhostMovie ist im Moment ausgeschaltet.</p></section>' : mv_cal_view_html($_GET);
} elseif ($view === 'quellen') {
    $content .= '<section class="cm-card sz-xl"><h1>Quellen</h1><p class="cm-lead">Woher die Daten stammen und was wir damit (nicht) tun.</p>'
        . '<ul class="mv-list"><li><b>Film- und Seriendaten:</b> <a href="' . e(MV_TMDB_HOME) . '" target="_blank" rel="noopener noreferrer"><span data-no-i18n>TMDB</span></a> (themoviedb.org) – nur lesend, nur von unserem Server abgerufen.</li>'
        . '<li><b>Streaming-Angaben:</b> <span data-no-i18n>JustWatch</span>, geliefert über <span data-no-i18n>TMDB</span>. Nur Anbieter-Gruppen, keine Preise, keine Direktlinks.</li>'
        . '<li><b>Bilder:</b> Plakate und Fotos stammen von TMDB, werden aber über GhostMovie geladen und bei uns zwischengespeichert – deine Adresse geht nie an TMDB.</li>'
        . '<li><b>Speicherdauer:</b> Daten von TMDB halten wir höchstens 150 Tage zwischen (TMDB erlaubt höchstens 6 Monate).</li>'
        . '<li><b>Nichtkommerziell:</b> GhostMovie ist werbefrei und nicht auf Einnahmen ausgerichtet.</li>'
        . '<li><b>Datenschutz:</b> Deine IP-Adresse und deine Kontodaten gehen nie an TMDB. Suchbegriffe werden nicht gespeichert.</li></ul></section>';
} else {
    [$ic, $label, $what] = $viewDef;
    $content .= '<section class="cm-card sz-xl"><div class="cm-eyebrow">' . e($label) . '</div><h1>' . gn_img(gn_img_key('mv:' . $view) ?? 'ghostmovie', 32, '', '', false) . ' ' . e($label) . '</h1><p class="cm-lead">' . e($what) . '.</p>'
        . '<p class="cm-empty">Dieser Bereich kommt in P1b–P1d.</p></section>';
}
if ($status !== 200) http_response_code($status);

header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: object-src 'none'; base-uri 'self'; frame-ancestors 'self'");
$title = 'GhostMovie' . ($pageTitle !== '' ? ' – ' . $pageTitle : ($view !== 'start' ? ' – ' . $viewDef[1] : ''));
$v = static fn(string $f): string => '?v=' . (int)@filemtime(__DIR__ . '/' . $f);
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?php echo e($title); ?> · GhostNode</title>
    <meta name="description" content="Filme, Serien und Anime entdecken, Release-Kalender und Streaming-Finder – Daten von TMDB, ohne Werbung und Tracking.">
    <?php echo emoji_favicon('ghostmovie'); ?>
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
        <button type="button" class="hs-side-toggle" aria-expanded="false" aria-controls="mvTabs"><span aria-hidden="true"><?php echo gn_ui('menue'); ?></span> <b data-hs-now><?php echo e(MV_VIEWS[$navView][1]); ?></b></button>
        <nav class="hs-tabs" id="mvTabs" aria-label="Bereiche">
            <div class="hs-sgroup" role="group" aria-labelledby="mvSg">
                <div class="hs-shead" id="mvSg"><span aria-hidden="true"><?= gn_ui('video') ?></span>GhostMovie</div>
                <?php foreach (MV_VIEWS as $k => [$ic, $label]): ?>
                <a href="ghostmovie.php<?php echo $k === 'start' ? '' : '?v=' . $k; ?>"<?php echo $k === $navView ? ($view === 'detail' ? ' aria-current="true" class="active"' : ' aria-current="page" class="active"') : ''; ?>><span aria-hidden="true"><?php echo gn_sym((string)$ic); ?></span><b><?php echo e($label); ?></b></a>
                <?php endforeach; ?>
            </div>
        </nav>
    </aside>
    <main class="hs-main mv-main" id="main">
<?php
echo gm_flash_html();
echo '<div class="cm-grid nx-masonry">' . $content;
echo '</div>' . mv_attribution_html();
?>
    </main>
</div>
</div>
<script src="assets/js/hubside.js<?php echo $v('assets/js/hubside.js'); ?>"></script>
</body>
</html>
