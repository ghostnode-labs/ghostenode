<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien (Besitzerin 2026-12-07): Bilder und GIFs aus offenen Bilder-Quellen – für alle (auch ohne Anmeldung) im SFW-Modus.
 * Mit Recht nsfw.browse + Verified 18+ + Panik aus gibt es zusätzlich den Schalter SFW / NSFW (NSFW = frühere 18+-Galerie,
 * inc/modules/medien_nsfw.php). Tore, Modus und SFW-Prüfung: inc/modules/medien.php – bei JEDER Anfrage neu geprüft.
 *   medien.php                 Startansicht (Modus je Konto, Standard SFW)
 *   medien.php?modus=sfw|nsfw  Modus wechseln (NSFW nur mit allen Toren; beim ersten Mal Altersbestätigung)
 *   medien.php?vdl=ID          Video-Downloader „Auf mein Gerät“ (inc/modules/video_dl.php): nur eigene Datei, Recht bei jedem Abruf
 *   medien.php?img=…&s=…[&m=sfw]  Bild-Proxy (signiert; im SFW-Modus nur SFW-Signatur und SFW-Rechner)
 *   POST act=…                 Aktionen (JSON). Gäste: nur „search“ (Herkunft geprüft, Rate-Limit je IP); alles andere braucht Anmeldung + CSRF.
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/medien.php';
require_once __DIR__ . '/inc/modules/fastatus.php';

auth_require_setup();
$me = current_user();
$G = medien_gate($me);
$uid = $G['uid'];
$guest = $uid === 0;
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

// ---------------------------------------------------------------- Modus wechseln (Link/Formular ohne Skript)
$askAge = false;
if ($method === 'GET' && ($_GET['modus'] ?? '') === 'nsfw' && !isset($_GET['img']) && !isset($_GET['box']) && !$G['nsfw_ok']) { require_once __DIR__ . '/inc/modules/hebel18.php'; hb18_warn_exit($me, 'nsfw.php'); }   // Gäste und Ungeprüfte: Seite „403 · 18+“
if ($method === 'GET' && isset($_GET['modus']) && !$guest && !isset($_GET['img'])) {
    $want = (string)$_GET['modus'];
    if ($want === 'sfw') medien_mode_set($uid, 'sfw');
    elseif ($want === 'nsfw' && $G['nsfw_ok']) {
        if ($G['age']) medien_mode_set($uid, 'nsfw');
        else $askAge = true;
    }
    $G = medien_gate($me);
}

// ---------------------------------------------------------------- Bild-Proxy
if (isset($_GET['img'])) {
    if (!in_array($method, ['GET', 'HEAD'], true)) { http_response_code(405); exit; }
    if (medien_rate_over('img', $guest)) { http_response_code(429); header('Retry-After: 30'); exit; }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    nsfw_proxy((string)$_GET['img'], (string)($_GET['s'] ?? ''), $G['mode'] !== 'nsfw');   // SFW ⇒ nur SFW-Signatur + SFW-Rechner
    exit;
}

// ---------------------------------------------------------------- eigene Dateien (nur mit Recht und vollem Tor; sonst wie jeder unbekannte Parameter)
if (isset($_GET['box']) && !$guest && in_array($method, ['GET', 'HEAD'], true)) {
    require_once __DIR__ . '/inc/modules/medien_box_bild.php';
    if (mbx_may($me, $G)) {
        if (medien_rate_over('img', false)) { http_response_code(429); header('Retry-After: 30'); exit; }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // 18+-Auszeit ist oben schon geprüft
        mbx_emit(mbx_serve($me, $G, (string)$_GET['box'], (string)($_GET['k'] ?? ''), (string)($_SERVER['HTTP_RANGE'] ?? ''), $method === 'HEAD'), $method === 'GET', fn() => mbx_still_may((int)$me['id']) && mbx_item((string)$_GET['box']) !== null);
        exit;
    }
}

// ---------------------------------------------------------------- Kanal-Medien (Einzelrecht; sonst wie jeder unbekannte Parameter)
if (isset($_GET['tg']) && !$guest && in_array($method, ['GET', 'HEAD'], true)) {
    require_once __DIR__ . '/inc/modules/medien_tg.php';
    if (mtg_scope($me, $G) !== '') {
        if (medien_rate_over('img', false)) { http_response_code(429); header('Retry-After: 30'); exit; }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // 18+-Auszeit ist oben schon geprüft
        @set_time_limit(600);
        $res = mtg_serve($me, $G, (string)$_GET['tg'], (string)($_GET['k'] ?? ''), (string)($_SERVER['HTTP_RANGE'] ?? ''), $method === 'HEAD');
        mtg_emit($res, $method === 'GET', fn() => mtg_still_may((int)$me['id'], $res['scope']));
        exit;
    }
}

// ---------------------------------------------------------------- Video-Downloader: fertige Datei (ohne Recht wie jeder unbekannte Parameter)
if (isset($_GET['vdl']) && !$guest && in_array($method, ['GET', 'HEAD'], true)) {
    require_once __DIR__ . '/inc/modules/video_dl.php';
    if ($file = vd_serve($me, (int)$_GET['vdl'], (string)($_SERVER['HTTP_RANGE'] ?? ''), (string)($_SERVER['HTTP_IF_RANGE'] ?? ''))) {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $slot = $method === 'GET' ? vd_slot((int)$me['id']) : null;   // bleibt bis zum Ende des Abrufs gesperrt
        if ($method === 'GET' && $slot === null) { http_response_code(429); header('Retry-After: 30'); exit; }
        vd_emit($file, $method === 'HEAD', fn() => vd_may_still((int)$me['id'], (int)$_GET['vdl']));
        exit;
    }
}

// ---------------------------------------------------------------- Aktionen (JSON)
if ($method === 'POST') {
    $act = (string)($_POST['act'] ?? '');
    $json = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false || $act !== 'age_ok';
    $send = function (int $code, array $out) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    if ($guest) {
        if (!same_origin_request()) $send(403, ['error' => 'Anfrage abgelehnt (fremde Herkunft).']);
        if ($act !== 'search') $send(401, ['error' => 'Bitte anmelden – Favoriten und gespeicherte Suchen gibt es mit einem Konto.', 'login' => true]);
    } else guard_post();   // angemeldet + CSRF + eigene Herkunft
    $in = $_POST;
    try {
        if ($act === 'age_ok' || $act === 'mode_set') {
            $want = $act === 'age_ok' ? 'nsfw' : (string)($in['mode'] ?? 'sfw');
            if ($want !== 'nsfw') { medien_mode_set($uid, 'sfw'); $send(200, ['ok' => true, 'mode' => 'sfw']); }
            if (!$G['nsfw_ok']) throw new NsfwError('Unbekannte Aktion.');   // keine Auskunft über einen 18+-Modus
            if (!$G['age']) {
                if (empty($in['confirm'])) throw new NsfwError('Bitte bestätigen.');
                set_setting('nsfw_age_' . $uid, date('c'));
                audit('Medien: Alter bestätigt (18+)');
            }
            medien_mode_set($uid, 'nsfw');
            if (!$json) { header('Location: medien.php', true, 303); exit; }
            $send(200, ['ok' => true, 'mode' => 'nsfw']);
        }
        if ($act === 'video_cfg') {   // Verwaltung: YouTube/Twitch (US-Anbieter) an/aus + empfohlene Kanäle – nur mit Recht „System“
            if (!can('system.manage')) throw new NsfwError('Dafür fehlt deiner Rolle das Recht „System“.');
            medien_video_cfg_save($in);
            if (!$json || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') === false) { header('Location: medien.php', true, 303); exit; }
            $send(200, ['ok' => true, 'msg' => 'Gespeichert.']);
        }
        if ($act === 'search' && medien_rate_over('search', $guest)) $send(429, ['error' => 'Zu viele Suchen – bitte kurz warten.']);
        // „In meinen Speicher“ (nur Besitzerin): für alle anderen läuft die Aktion unten wie jede unbekannte Aktion weiter
        $own = false;
        if (!$guest) { require_once __DIR__ . '/inc/modules/medien_ablage.php'; $own = ma_allowed($me); }
        if ($own && str_starts_with($act, 'ablage_')) $send(200, ma_api($me, $G, $act, $in));
        // Webhooks (beide Modi); ohne Recht wie jede unbekannte Aktion
        $wh = false;
        if (!$guest) { require_once __DIR__ . '/inc/modules/medien_webhook.php'; $wh = mwh_may($me); }
        if ($wh && str_starts_with($act, 'wh_')) $send(200, mwh_api($me, $act, $in, $G['mode'] === 'nsfw') + ['ok' => true]);
        if (!$guest && $G['mode'] !== 'nsfw' && str_starts_with($act, 'vdl_')) {   // Video-Downloader (nur SFW-Modus); ohne Recht wie jede unbekannte Aktion
            require_once __DIR__ . '/inc/modules/video_dl.php';
            if (vd_sources($me)) $send(200, vd_api($me, $act, $in) + ['ok' => true]);
        }
        if ($G['mode'] === 'nsfw' && str_starts_with($act, 'box_')) {   // ohne Recht: weiter unten wie jede unbekannte Aktion
            require_once __DIR__ . '/inc/modules/medien_box.php';
            if (($r = mbx_api($me, $G, $act, $in)) !== null) $send(200, $r + ['ok' => true]);
        }
        if ($G['mode'] === 'nsfw') {
            require_once __DIR__ . '/inc/modules/medien_nsfw.php';
            $r = medien_nsfw_api($G, $act, $in);
            // „priv“ (Kanal- und eigene Medien): keine allgemeinen Belege – was weitergegeben werden darf, setzt die Quelle selbst
            if (isset($r['posts'][0]['priv'])) $send(200, $r);
            if ($own && in_array($act, ['search', 'favs'], true) && isset($r['posts'])) $r['posts'] = ma_annotate($r['posts'], 'nsfw', $uid, $act === 'search');
            elseif (isset($r['posts'])) $r['posts'] = ma_strip($r['posts']);
            if ($wh && in_array($act, ['search', 'favs'], true) && isset($r['posts'])) $r['posts'] = mwh_annotate($r['posts'], $uid, $act === 'search');
            if ($act === 'owner_filter' && stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') === false) { header('Location: medien.php', true, 303); exit; }   // Formular ohne Skript
            $send(200, $r);
        }
        // ---- SFW-Modus
        $needMember = ['favs', 'fav_toggle', 'saved', 'saved_add', 'saved_delete', 'sfav_list', 'sfav_toggle', 'sfav_term', 'sfav_delete', 'sfav_move'];
        if (in_array($act, $needMember, true) && !$G['member']) throw new NsfwError('Dafür fehlt deiner Rolle das Recht „Medien“.');
        if (str_starts_with($act, 'yt_')) {   // YouTube: Abos, Sperrliste, Einstellungen, SponsorBlock (nur Mitglieder, nur SFW; inc/modules/medien_yt.php)
            require_once __DIR__ . '/inc/modules/medien_yt.php';
            session_write_close();
            if (($r = yt_api($me, $G, $act, $in)) !== null) $send(200, $r + ['ok' => true]);
        }
        session_write_close();
        if ($act === 'search' && !$guest && ($in['provider'] ?? '') === 'tg') {   // ohne Recht: weiter unten wie jede unbekannte Quelle
            require_once __DIR__ . '/inc/modules/medien_tg.php';
            if (($r = mtg_search_api($me, $G, $in)) !== null) $send(200, $r);
        }
        if (str_starts_with($act, 'sfav_') && in_array($act, $needMember, true)) $send(200, msf_api($uid, 'sfw', $act, $in));   // Favoriten für Suchen/Begriffe
        switch ($act) {
            case 'search':
                $favs = $G['member'] ? array_flip(array_column(medien_sfw_favs($uid, $me), 'key')) : [];
                $arg = [(string)($in['provider'] ?? 'e926'), (string)($in['q'] ?? ''), (string)($in['order'] ?? 'new'), (int)($in['page'] ?? 1), (int)($in['limit'] ?? 40), (string)($in['cursor'] ?? '')];
                $r = $guest ? medien_gast_search(...$arg) : medien_sfw_search($uid, ...[...$arg, $favs]);
                if ($G['member'] && ($in['provider'] ?? '') === 'youtube') {   // eigene Sperrliste und „Shorts ausblenden“
                    require_once __DIR__ . '/inc/modules/medien_yt.php';
                    [$r['posts'], $weg] = yt_hide($r['posts'], $uid);
                    $r['hidden'] += $weg;
                }
                if ($own) $r['posts'] = ma_annotate($r['posts'], 'sfw', $uid, true);
                if ($wh) $r['posts'] = mwh_annotate($r['posts'], $uid, true);
                $send(200, $r);
            case 'favs':
                $favs = medien_sfw_favs($uid, $me);
                $r = medien_sfw_filter($favs, array_flip(array_column($favs, 'key')));
                $r = $own ? ma_annotate($r, 'sfw', $uid, false) : ($guest ? $r : ma_strip($r));
                $send(200, ['posts' => $wh ? mwh_annotate($r, $uid, false) : $r]);
            case 'fav_toggle':
                $p = medien_sfw_post_from_input((string)($in['post'] ?? ''));
                if ($own && ($dlt = ma_fav_tokens((string)($in['post'] ?? ''), $uid))) $p['dlt'] = $dlt;
                $on = medien_sfw_fav_toggle($uid, $p, $me);
                $send(200, ['fav' => $on, 'msg' => $on ? 'Zu den Favoriten.' : 'Aus den Favoriten entfernt.']);
            case 'saved':
                $send(200, ['items' => medien_sfw_saved($uid)]);
            case 'saved_add':
                $send(200, ['msg' => 'Suche gespeichert.', 'items' => medien_sfw_saved_add($uid, (string)($in['provider'] ?? ''), (string)($in['q'] ?? ''), (string)($in['name'] ?? ''), (string)($in['order'] ?? 'new'))]);
            case 'saved_delete':
                $send(200, ['items' => medien_sfw_saved_delete($uid, (string)($in['id'] ?? ''))]);
            default:
                throw new NsfwError('Unbekannte Aktion.');
        }
    } catch (Throwable $e) {
        $send(400, ['error' => $e instanceof NsfwError ? $e->getMessage() : 'Interner Fehler – bitte später erneut versuchen.']);
    }
}

// ---------------------------------------------------------------- Seite
if (PHP_SAPI !== 'cli' && !headers_sent()) header('Content-Security-Policy: ' . medien_csp($G['mode']));
$switch = medien_switch_html($G);
if ($askAge) { require_once __DIR__ . '/inc/modules/medien_nsfw.php'; medien_age_page($switch); exit; }
if ($G['mode'] === 'nsfw') { require_once __DIR__ . '/inc/modules/auszeit18.php'; az18_mark($me); require_once __DIR__ . '/inc/modules/medien_nsfw.php'; medien_nsfw_page($G, $switch); exit; }

$sources = medien_sfw_sources($uid);
if (!$guest) {   // nur mit Einzelrecht steht die Quelle in der Liste
    require_once __DIR__ . '/inc/modules/medien_tg.php';
    if (($tg = mtg_source($me, $G)) !== null) $sources[MTG_ID] = $tg;
}
$saved = $G['member'] ? medien_sfw_saved($uid) : [];
$favCount = $G['member'] ? count(medien_sfw_favs($uid, $me)) : 0;
$index = $guest && ($_SERVER['QUERY_STRING'] ?? '') === '';   // nur die Startansicht für Gäste darf in Suchmaschinen
$host = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$ma = '';
if (!$guest) { require_once __DIR__ . '/inc/modules/medien_ablage.php'; if (ma_allowed($me)) $ma = 'own'; }   // nur dann steht etwas davon im HTML
$data = ['sources' => $sources, 'member' => $G['member'], 'guest' => $guest, 'uid' => $uid, 'saved' => $saved, 'parent' => preg_match('/^[a-z0-9.-]{1,253}$/', $host) ? $host : '', 'default' => isset($sources['e926']) ? 'e926' : (string)array_key_first($sources)];
if ($G['member']) $data['sfav'] = msf_view($uid, 'sfw');   // Gäste: kein Stern
$yt = null;   // YouTube-Zusätze (Abos, Verlauf, Einstellungen): nur Mitglieder und nur bei eingeschalteter Quelle – sonst steht nichts davon im HTML
if ($G['member'] && medien_video_on('youtube')) { require_once __DIR__ . '/inc/modules/medien_yt.php'; $yt = yt_page_data($uid); $data['yt'] = $yt; }
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="<?php echo $index ? 'index, follow' : 'noindex, nofollow'; ?>">
    <meta name="referrer" content="same-origin">
    <meta name="description" content="Bilder und GIFs aus offenen Bilder-Quellen durchsuchen – Furry-Kunst, Anime-Kunst, Wallpaper und Reaktions-GIFs.">
    <title>Medien · GhostNode</title>
    <?php echo emoji_favicon('medien'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/community.css">
    <link rel="stylesheet" href="assets/css/medien.css">
    <link rel="stylesheet" href="assets/css/medien-player.css">
    <link rel="stylesheet" href="assets/css/bild-auswahl.css">
    <link rel="stylesheet" href="assets/css/fastatus.css">
    <link rel="stylesheet" href="assets/css/hubside.css">
    <link rel="stylesheet" href="assets/css/medien-leisten.css">
    <link rel="stylesheet" href="assets/css/medien-suchfav.css">
<?php if ($yt !== null): ?>    <link rel="stylesheet" href="assets/css/medien-yt.css">
<?php endif; ?></head>
<?php
// Rechte Leiste: Download-Teile nur für die Besitzerin ($ma), Suche merken nur mit Konto und Recht – ohne beides gibt es keine Leiste
$tools = !$G['member'] ? '' : '<section class="mdl-box" aria-labelledby="mdlToolT"><h2 id="mdlToolT">Werkzeuge</h2>'
    . '<button type="button" class="btn btn-sm" id="mdSave" title="Suche speichern">' . gn_ui('anheften') . ' Suche merken</button>'
    . '<button type="button" class="btn btn-sm" data-go="saved">Gespeicherte Suchen öffnen</button></section>';
$vd = '';
if (!$guest) { require_once __DIR__ . '/inc/modules/video_dl.php'; if (vd_sources($me)) $vd = vd_side_html($me); }   // nur mit Einzelrecht steht etwas davon im HTML
$wh = false;
if (!$guest) { require_once __DIR__ . '/inc/modules/medien_webhook.php'; $wh = mwh_may($me); }   // ebenso
$right = medien_leiste_rechts($ma !== '' || $vd !== '' ? 'Download und Werkzeuge' : 'Werkzeuge', medien_auswahl_html($ma !== '', $wh, $vd) . $tools);
$tabs = ['start' => 'Start', 'search' => 'Suche'] + ($G['member'] ? ['favs' => 'Favoriten', 'saved' => 'Gespeichert'] : []) + ($yt !== null ? ['ytsubs' => 'Abos', 'ythist' => 'Verlauf'] : [])
    + ($ma !== '' || $yt !== null || $wh ? ['mysettings' => 'Einstellungen'] : []);
?>
<body class="cm md-body mdl-page<?php echo $right === '' ? ' mdl-noright' : ''; ?>">
<?php auth_corner(); ?>
<div class="wrapper cm-wrap mdl-wrap">
<div class="hs-shell mdl-shell<?php echo $right === '' ? ' no-right' : ''; ?>">
    <?php echo medien_leiste_links($switch, 'mdTabs', $tabs, $sources), $right; ?>
    <main class="mdl-main" id="main">
    <div class="cm-grid nx-masonry">
        <section class="cm-card sz-xl md-head" aria-labelledby="mdTitle">
            <div class="cm-eyebrow">Community · Bilder &amp; GIFs</div>
            <h1 id="mdTitle">Medien</h1>
            <p class="cm-lead">Stöbere in offenen Bilder-Quellen: Furry- und Anime-Kunst, Wallpaper und Reaktions-GIFs. Alles wird vor der Anzeige auf unserem Server geprüft.</p>
        </section>
    </div>

    <div data-pane="start" class="cm-grid nx-masonry">
<?php // Ungerade Zahl an Quellen: die letzte Karte nimmt zwei Spalten, sonst bliebe neben ihr ein Loch (4er-Raster)
$breit = count($sources) % 2 ? array_key_last($sources) : null;
foreach ($sources as $id => $s): ?>
        <section class="cm-card <?php echo $id === $breit ? 'sz-m' : 'sz-s'; ?> md-src">
            <h2><?php echo quellbild($id, 24) . ' ' . e($s['name']); ?></h2>
            <p class="muted small"><?php echo e($s['hint']); ?></p>
            <button type="button" class="btn btn-sm" data-src="<?php echo e($id); ?>">Durchsuchen</button>
        </section>
<?php endforeach; ?>
        <?php echo fastatus_card_html(null, 'cm'); ?>
        <section class="cm-card sz-m">
            <h2>Tipps</h2>
            <ul class="md-list">
                <li>Mehrere Tags mit Leerzeichen trennen, z. B. <code>fox solo</code>; ein Minus schließt aus: <code>-sketch</code>.</li>
                <li>Danbooru erlaubt ohne Konto höchstens zwei Tags je Suche.</li>
                <li>Bei waifu.im und waifu.pics wählst du statt Tags eine Kategorie.</li>
                <li>Pfeiltasten blättern in der Großansicht, Esc schließt sie.</li>
                <li>Bilder laden direkt von der Quelle; klappt das nicht, springt unser Server ein.</li>
            </ul>
        </section>
<?php if ($G['member']): ?>
        <section class="cm-card sz-m">
            <h2>Deine Favoriten</h2>
            <p class="muted small"><?php echo $favCount ? 'Du hast ' . $favCount . ' Bild' . ($favCount === 1 ? '' : 'er') . ' gemerkt.' : 'Noch keine Favoriten – in der Großansicht „☆ Favorit“ wählen.'; ?></p>
            <button type="button" class="btn btn-sm" data-go="favs">Favoriten öffnen</button>
        </section>
        <section class="cm-card sz-m">
            <h2>Gespeicherte Suchen</h2>
<?php if ($saved): ?>
            <ul class="md-saved">
<?php foreach (array_slice($saved, 0, 8) as $s): ?>
                <li><button type="button" class="btn btn-sm" data-run="<?php echo e($s['id']); ?>" title="<?php echo e($s['q'] ?? ''); ?>"><?php echo quellbild($s['provider'], 18) . ' ' . e(msf_label($s, (string)($sources[$s['provider']]['name'] ?? ''))); ?></button></li>
<?php endforeach; ?>
            </ul>
<?php else: ?>
            <p class="muted small">Noch keine gespeicherten Suchen – in der Suche mit merken.</p>
<?php endif; ?>
        </section>
<?php else: ?>
        <section class="cm-card sz-m">
            <h2>Mit Konto mehr</h2>
            <p class="muted small"><?php echo $guest ? 'Angemeldet kannst du Bilder als Favoriten merken und Suchen speichern.' : 'Favoriten und gespeicherte Suchen sind für deine Rolle nicht freigegeben.'; ?></p>
            <?php if ($guest): ?><a class="btn btn-sm" href="admin.php?next=medien.php">Anmelden</a><?php endif; ?>
        </section>
<?php endif; ?>
<?php
// Eigene Dienste als Quellen der GhostSocial API (nur Status, jugendfrei, nur lesen). GhostStrip (18+) taucht hier nie auf.
require_once __DIR__ . "/inc/modules/nsfwsocial.php";
$gsRows = function_exists("nsfw_social_rows") ? nsfw_social_rows() : [];
$gsOwn = ['ghostsocials' => ['GhostSocials', '🐘', 'Eigenes Mastodon – öffentliche Beiträge'], 'ghostpictures' => ['GhostPictures', '📸', 'Eigenes Pixelfed (jugendfrei) – öffentliche Bilder']];
?>
        <section class="cm-card sz-m" aria-labelledby="mdOwnT">
            <h2 id="mdOwnT">Eigene Dienste</h2>
            <p class="muted small">Quellen der GhostSocial API – nur öffentliche, jugendfreie Beiträge, nur lesen.</p>
            <ul>
<?php foreach ($gsOwn as $gid => [$gname, $gicon, $ghint]): $gon = !empty($gsRows[$gid]['enabled']); ?>
                <li><span aria-hidden="true"><?php echo gn_img(gn_img_key($gname) ?? 'medien', 22); ?></span> <strong><?php echo e($gname); ?></strong> · <?php echo $gon ? 'verfügbar' : 'nicht eingerichtet'; ?><br><span class="muted small"><?php echo e($ghint); ?></span></li>
<?php endforeach; ?>
            </ul>
        </section>
<?php if (can('system.manage')): ?>
        <section class="cm-card sz-m md-admin" aria-labelledby="mdVidT">
            <h2 id="mdVidT">Video-Quellen (Verwaltung)</h2>
            <p class="muted small">YouTube (Google) und Twitch (Amazon) sind US-Anbieter: Nach dem US CLOUD Act und FISA können US-Behörden auf Daten dieser Firmen zugreifen. Darum sind beide optional und standardmäßig aus; eingebettet wird erst nach einem Klick.</p>
            <form method="post" action="medien.php" class="cm-form">
                <input type="hidden" name="act" value="video_cfg">
<?php foreach (MEDIEN_VIDEO_SOURCES as $vp => [$vn]): $ready = medien_video_ready($vp); ?>
                <label class="cm-check"><input type="checkbox" name="<?php echo $vp; ?>_on" value="1"<?php echo setting('media_' . $vp . '_on', '0') === '1' ? ' checked' : ''; ?>> <?php echo e($vn); ?> einschalten (US-Anbieter)<?php echo $ready ? '' : ' – noch nicht eingerichtet: ' . ($vp === 'youtube' ? 'GhostSocial API mit YOUTUBE_API_KEY' : 'GN_TWITCH_CLIENT_ID/-SECRET in /etc/ghostnode/twitch.env'); ?></label>
                <label class="field" for="md<?php echo $vp; ?>L">Empfohlene <?php echo $vp === 'youtube' ? 'Kanäle (UC… oder @handle)' : 'Streamer (Twitch-Namen)'; ?> – Leerzeichen oder Zeilen</label>
                <textarea id="md<?php echo $vp; ?>L" name="<?php echo $vp; ?>_list" rows="2"><?php echo e(implode("\n", medien_video_list($vp))); ?></textarea>
<?php endforeach; ?>
                <div class="cm-row"><button class="btn btn-sm btn-gold">Speichern</button></div>
            </form>
        </section>
<?php endif; ?>
    </div>

    <div data-pane="search" class="cm-grid" hidden>
        <section class="cm-card sz-xl">
            <form id="mdForm" class="md-search" role="search">
                <label class="md-f mdl-prov"><span>Quelle</span><select name="provider" id="mdProv" data-bild-auswahl></select></label>
                <label class="md-f md-q"><span>Tags oder Kategorie</span><input type="search" name="q" id="mdQ" autocomplete="off" maxlength="200" placeholder="z. B. fox solo"></label>
                <label class="md-f"><span>Sortierung</span><select name="order" id="mdOrder"><option value="new">neueste</option><option value="score">beste Bewertung</option><option value="favs">meiste Favoriten</option><option value="random">zufällig</option></select></label>
                <button class="btn btn-gold" type="submit">Suchen</button>
            </form>
            <p class="muted small" id="mdHint" aria-live="polite"></p>
            <div class="md-cats" id="mdCats" hidden></div>
        </section>
        <section class="cm-card sz-xl" aria-label="Ergebnisse">
            <div id="mdResults" class="md-grid" aria-live="polite"><p class="muted">Wähle eine Quelle und suche – oder einfach „Suchen“ für die neuesten Bilder.</p></div>
            <div class="md-more"><button type="button" class="btn" id="mdMore" hidden>Mehr laden</button></div>
        </section>
    </div>

<?php if ($G['member']): ?>
    <div data-pane="favs" class="cm-grid" hidden>
        <section class="cm-card sz-xl" aria-label="Favoriten"><div id="mdFavs" class="md-grid"></div></section>
    </div>
    <div data-pane="saved" class="cm-grid" hidden>
        <section class="cm-card sz-xl" aria-label="Gespeicherte Suchen"><h2>Gespeicherte Suchen</h2><div id="mdSavedBox"></div></section>
    </div>
<?php endif; ?>

<?php if ($yt !== null) echo yt_panes_html(); ?>

<?php if ($ma !== '' || $yt !== null || $wh): ?>
    <div data-pane="mysettings" class="cm-grid nx-masonry" hidden><?php echo $yt !== null ? yt_settings_html($uid) : ''; if ($wh) echo mwh_card_html('cm-card sz-m', false, ma_allowed($me)); if ($ma !== '') echo ma_card_html('cm-card sz-m'), ma_log_html('cm-card sz-m'), vd_channels_card_html('cm-card sz-m'); ?></div>
<?php endif; ?>
    </main>
</div>
    <div class="md-lb gp-dlg" id="mdLb" hidden role="dialog" aria-modal="true" aria-label="Großansicht">
        <button type="button" class="md-lbx" data-close aria-label="Schließen">&times;</button>
        <button type="button" class="md-nav prev" data-nav="-1" aria-label="Vorheriges">‹</button>
        <button type="button" class="md-nav next" data-nav="1" aria-label="Nächstes">›</button>
        <div class="md-lbmedia gp-box" id="mdLbMedia"></div>
        <aside class="md-lbside gp-side" id="mdLbSide"></aside>
    </div>
</div>
<script type="application/json" id="mdData"><?php echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
<?php if ($ma !== '' || $wh) echo medien_auswahl_assets(); ?>
<?php if ($ma !== '') echo ma_assets_html($G, $uid); ?>
<?php if ($vd !== '') echo vd_assets_html($me); ?>
<?php if ($wh) echo mwh_assets_html($me, false); ?>
<?php if ($wh) { require_once __DIR__ . '/inc/modules/ghostsky_medien.php'; echo gsw_medien_html($me, false); } ?>
<script src="assets/js/bild-auswahl.js"></script>
<script src="assets/js/medien-player.js"></script>
<script src="assets/js/medien-art.js"></script>
<script src="assets/js/medien-suchfav.js"></script>
<script src="assets/js/medien.js"></script>
<?php if ($yt !== null): ?><script src="assets/js/medien-yt.js"></script>
<?php endif; ?><script src="assets/js/medien-leisten.js"></script>
</body>
</html>
