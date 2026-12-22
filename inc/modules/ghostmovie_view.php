<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – HTML-Bausteine des Katalogs (Etappe P1b): Karten, Listen, Filter, Detail-Reiter, Streaming-Block.
 * Alles, was aus TMDB-Daten stammt, geht durch e() (nie „raw“); Bilder nur über den eigenen Bild-Proxy (mv_img_url); Links nur auf eigene Seiten, YouTube (Trailer, neuer Tab)
 * und die selbst gebaute TMDB-Seite. Kein Inline-Skript, keine Ereignis-Attribute. 4er-Raster: jede Karte ist sz-xl/-l/-m/-s, Poster-Raster liegen IN einer Karte.
 */
require_once __DIR__ . '/ghostmovie_cat.php';

function mv_fmt_date(string $d): string { return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $d, $m) ? $m[3] . '.' . $m[2] . '.' . $m[1] : ''; }
function mv_fmt_dt(int $t): string { return $t > 0 ? date('d.m.Y H:i', $t) : ''; }
function mv_type_label(array $it): string { return ($it['cls'] ?? '') === 'anime' ? 'Anime' : (($it['mt'] ?? '') === 'movie' ? 'Film' : 'Serie'); }
function mv_fsk(string $c): string { return $c === '' ? '' : (preg_match('/^\d{1,2}$/D', $c) ? 'FSK ' . $c : $c); }

/** <img> über den Bild-Proxy oder ein ruhiger Platzhalter; Größe fest (kein Layout-Sprung) */
function mv_img_html(string $file, string $size, int $w, int $h, string $alt = '', string $cls = 'mv-img'): string {
    $u = mv_img_url($file, $size);
    if ($u === '') return '<span class="' . e($cls) . ' mv-noimg" role="img" aria-label="Kein Bild" style="aspect-ratio:' . $w . '/' . $h . '"><span aria-hidden="true">' . gn_ui('video') . '</span></span>';
    return '<img class="' . e($cls) . '" src="' . e($u) . '" width="' . $w . '" height="' . $h . '" loading="lazy" decoding="async" alt="' . e($alt) . '">';
}
/** Eine Kachel im Poster-Raster */
function mv_card_html(array $it): string {
    $label = mv_type_label($it);
    return '<li class="mv-item"><a class="mv-link" href="' . e(mv_detail_url($it['mt'], (int)$it['id'])) . '">' . mv_img_html((string)$it['poster'], 'w342', 342, 513, '', 'mv-poster')
        . '<span class="mv-t" data-no-i18n>' . e($it['title'] !== '' ? $it['title'] : '–') . '</span></a>'
        . '<div class="cm-meta">' . ($it['year'] ? '<span data-no-i18n>' . (int)$it['year'] . '</span>' : '')
        . '<span class="mv-kind' . ($label === 'Anime' ? ' mv-anime' : '') . '">' . e($label) . '</span>'
        . ((float)$it['vote'] > 0 && (int)$it['votes'] > 0 ? '<span title="Bewertung bei TMDB" data-no-i18n>★ ' . e(number_format((float)$it['vote'], 1, ',', '')) . '</span>' : '') . '</div></li>';
}
function mv_grid_html(array $items): string {
    if (!$items) return '';
    return '<ul class="mv-grid">' . implode('', array_map('mv_card_html', $items)) . '</ul>';
}
/** Hinweis zum Stand der Daten (veraltet / nicht erreichbar) */
function mv_note_html(array $r): string {
    if (!empty($r['ok']) && !empty($r['stale'])) return '<p class="mv-note" role="status">Stand: <span data-no-i18n>' . e(mv_fmt_dt((int)$r['fetched'])) . '</span> – TMDB ist gerade nicht erreichbar, hier steht der letzte bekannte Stand.</p>';
    return '';
}
/** Meldung, wenn eine Liste gar nicht geholt werden konnte */
function mv_unavailable_html(array $r): string {
    $state = mv_conf_state();
    if (!mv_enabled()) return '<p class="cm-empty">GhostMovie ist im Moment ausgeschaltet.</p>';
    if ($state !== 'ok') return '<p class="cm-empty">Die Datenquelle ist noch nicht eingerichtet – die Film- und Serienlisten erscheinen, sobald das erledigt ist.</p>';
    if ((int)($r['code'] ?? 0) === 429) return '<p class="cm-empty">TMDB bittet gerade um eine Pause – bitte gleich noch einmal versuchen.</p>';
    return '<p class="cm-empty">Gerade nicht abrufbar – bitte später noch einmal versuchen.</p>';
}

// ---------------------------------------------------------------- Suche, Filter, Blättern

function mv_search_card(string $q = '', string $typ = 'alle'): string {
    $h = '<form class="mv-search" method="get" action="ghostmovie.php" role="search"><input type="hidden" name="v" value="suche">'
        . '<div class="mv-sq"><label class="field" for="mv-q">Suche in Filmen, Serien und Anime</label><input id="mv-q" type="search" name="q" maxlength="100" value="' . e($q) . '" placeholder="Titel eingeben" autocomplete="off" enterkeyhint="search"></div>'
        . '<div><label class="field" for="mv-typ">Art</label><select id="mv-typ" name="typ">';
    foreach (['alle' => 'Alles', 'film' => 'Filme', 'serie' => 'Serien', 'anime' => 'Anime'] as $k => $l) $h .= '<option value="' . $k . '"' . ($typ === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    return '<section class="cm-card sz-xl">' . $h . '</select></div><div><button class="btn btn-gold" type="submit">Suchen</button></div></form></section>';
}
/** Filter für Filme/Serien/Anime: Sortierung, Genre (und bei Anime Film/Serie) */
function mv_filter_card(string $kind, array $f, array $genres): string {
    $h = '<form class="mv-filter" method="get" action="ghostmovie.php"><input type="hidden" name="v" value="' . e($kind) . '">';
    if ($kind === 'anime') {
        $h .= '<div><label class="field" for="mv-ft">Art</label><select id="mv-ft" name="typ">';
        foreach (['serie' => 'Serien', 'film' => 'Filme'] as $k => $l) $h .= '<option value="' . $k . '"' . (($f['typ'] ?? 'serie') === $k ? ' selected' : '') . '>' . e($l) . '</option>';
        $h .= '</select></div>';
    }
    $h .= '<div><label class="field" for="mv-so">Sortierung</label><select id="mv-so" name="sort">';
    foreach (MV_SORTS as $k => $l) $h .= '<option value="' . $k . '"' . (($f['sort'] ?? 'pop') === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    $h .= '</select></div><div><label class="field" for="mv-ge">Genre</label><select id="mv-ge" name="genre"><option value="">Alle</option>';
    foreach ($genres as $id => $name) { if ($kind === 'anime' && (int)$id === MV_GENRE_ANIMATION) continue; $h .= '<option value="' . (int)$id . '"' . ((int)($f['genre'] ?? 0) === (int)$id ? ' selected' : '') . ' data-no-i18n>' . e($name) . '</option>'; }
    return '<section class="cm-card sz-xl">' . $h . '</select></div><div><button class="btn" type="submit">Anzeigen</button></div></form></section>';
}
function mv_pager_html(array $base, int $page, int $pages): string {
    $pages = max(1, min(500, $pages));
    if ($pages <= 1) return '';
    $h = '<nav class="mv-pager" aria-label="Seiten">';
    $h .= $page > 1 ? '<a href="' . e(mv_url($base + ['p' => $page - 1])) . '" rel="prev">‹ Zurück</a>' : '<span aria-hidden="true">‹ Zurück</span>';
    $h .= '<span class="on" aria-current="page">Seite <span data-no-i18n>' . $page . ' / ' . $pages . '</span></span>';
    $h .= $page < $pages ? '<a href="' . e(mv_url($base + ['p' => $page + 1])) . '" rel="next">Weiter ›</a>' : '<span aria-hidden="true">Weiter ›</span>';
    return $h . '</nav>';
}
/** Ergebniskarte (XL) mit Überschrift, Hinweisen, Raster und Blättern */
function mv_results_card(string $heading, array $res, array $base, string $emptyText): string {
    $h = '<section class="cm-card sz-xl"><h2>' . e($heading) . '</h2>' . mv_note_html($res);
    if (!$res['ok']) $h .= mv_unavailable_html($res);
    elseif (!$res['items']) $h .= '<p class="cm-empty">' . e($emptyText) . '</p>';
    else $h .= mv_grid_html($res['items']) . mv_pager_html($base, (int)$res['page'], (int)$res['pages']);
    return $h . '</section>';
}

// ---------------------------------------------------------------- Detail

function mv_chip_list(array $names): string {
    return $names ? '<ul class="mv-chips">' . implode('', array_map(static fn($n) => '<li data-no-i18n>' . e($n) . '</li>', $names)) . '</ul>' : '';
}
function mv_tabs_html(string $mt, int $id, string $tab): string {
    $h = '<section class="cm-card sz-xl mv-tabcard"><nav class="mv-tabs" aria-label="Bereiche dieses Titels"><ul>';
    foreach (MV_TABS as $k => $l) {
        if ($k === 'staffeln' && $mt !== 'tv') continue;
        $h .= '<li><a href="' . e(mv_detail_url($mt, $id, $k === 'uebersicht' ? [] : ['tab' => $k])) . '"' . ($k === $tab ? ' aria-current="page" class="active"' : '') . '>' . e($l) . '</a></li>';
    }
    return $h . '</ul></nav></section>';
}
function mv_detail_hero(array $d): string {
    $mt = (string)$d['mt']; $label = mv_type_label($d);
    $meta = [];
    if ($d['year']) $meta[] = '<span data-no-i18n>' . (int)$d['year'] . '</span>';
    if ($mt === 'movie' && (int)$d['runtime'] > 0) $meta[] = '<span data-no-i18n>' . (int)$d['runtime'] . ' min</span>';
    if ($mt === 'tv' && (int)($d['seasons_n'] ?? 0) > 0) $meta[] = '<span><span data-no-i18n>' . (int)$d['seasons_n'] . '</span> ' . ((int)$d['seasons_n'] === 1 ? 'Staffel' : 'Staffeln') . '</span>';
    if ($mt === 'tv' && (int)($d['episodes_n'] ?? 0) > 0) $meta[] = '<span><span data-no-i18n>' . (int)$d['episodes_n'] . '</span> Folgen</span>';
    if ($d['cert'] !== '') $meta[] = '<span title="Altersfreigabe in Deutschland" data-no-i18n>' . e(mv_fsk((string)$d['cert'])) . '</span>';
    if ($d['status'] !== '') $meta[] = '<span data-no-i18n>' . e($d['status']) . '</span>';
    if ((float)$d['vote'] > 0 && (int)$d['votes'] > 0) $meta[] = '<span title="Bewertung bei TMDB" data-no-i18n>★ ' . e(number_format((float)$d['vote'], 1, ',', '')) . ' / 10 · ' . e(number_format((int)$d['votes'], 0, ',', '.')) . '</span>';
    $anime = '';
    if ($d['cls'] === 'anime') {
        $why = $d['cls_src'] === 'manual' ? 'von der Moderation eingestuft' : 'erkannt über Genre Animation und Originalsprache Japanisch';
        $anime = '<p class="mv-animebox"><span class="mv-kind mv-anime">Anime</span> <span class="cm-hint">' . e($why) . '</span></p>';
    }
    $gl = [];
    foreach ((array)$d['genres'] as $g) {
        $q = $d['cls'] === 'anime' ? ['v' => 'anime', 'typ' => $mt === 'movie' ? 'film' : 'serie', 'genre' => (int)$g['id']] : ['v' => $mt === 'movie' ? 'filme' : 'serien', 'genre' => (int)$g['id']];
        $gl[] = '<li><a href="' . e(mv_url($q)) . '" data-no-i18n>' . e($g['name']) . '</a></li>';
    }
    return '<section class="cm-card sz-xl mv-hero"><div class="mv-hero-poster">' . mv_img_html((string)$d['poster'], 'w342', 342, 513, 'Plakat: ' . $d['title'], 'mv-poster') . '</div><div class="mv-hero-info">'
        . '<div class="cm-eyebrow">' . e($label) . '</div><h1 data-no-i18n>' . e($d['title'] !== '' ? $d['title'] : '–') . '</h1>'
        . ($d['orig'] !== '' && $d['orig'] !== $d['title'] ? '<p class="cm-hint" data-no-i18n>' . e($d['orig']) . '</p>' : '')
        . ($d['tagline'] !== '' ? '<p class="mv-tagline" data-no-i18n>' . e($d['tagline']) . '</p>' : '')
        . '<div class="cm-meta mv-meta">' . implode('', $meta) . '</div>' . $anime
        . ($gl ? '<ul class="mv-chips mv-genres" aria-label="Genres">' . implode('', $gl) . '</ul>' : '') . '</div></section>';
}
function mv_tab_overview(array $d): string {
    $mt = (string)$d['mt'];
    $h = '<section class="cm-card sz-l"><h2>Handlung</h2>';
    if ($d['overview'] !== '') $h .= ($d['overview_lang'] === 'en' ? '<p class="cm-hint">Beschreibung nur auf Englisch verfügbar.</p>' : '') . '<p class="mv-text"' . ($d['overview_lang'] === 'en' ? ' lang="en"' : '') . ' data-no-i18n>' . nl2br(e($d['overview']), false) . '</p>';
    else $h .= '<p class="cm-empty">Keine Beschreibung vorhanden.</p>';
    $h .= '</section><section class="cm-card sz-s"><h2>Angaben</h2><dl class="mv-facts">';
    $rows = [];
    if ($mt === 'movie') {
        foreach (['Director' => 'Regie', 'Screenplay' => 'Drehbuch', 'Writer' => 'Drehbuch', 'Novel' => 'Vorlage', 'Story' => 'Filmidee'] as $job => $lab) {
            $n = array_values(array_unique(array_map(static fn($c) => (string)$c['name'], array_filter((array)$d['crew'], static fn($c) => $c['job'] === $job))));
            if ($n && !isset($rows[$lab])) $rows[$lab] = implode(', ', $n);
        }
        if ($d['date'] !== '') $rows['Erstveröffentlichung'] = mv_fmt_date($d['date']);
    } else {
        if ($d['created_by']) $rows['Serienidee'] = implode(', ', (array)$d['created_by']);
        if ($d['networks']) $rows['Sender / Dienst'] = implode(', ', (array)$d['networks']);
        if ($d['date'] !== '') $rows['Erstausstrahlung'] = mv_fmt_date($d['date']);
        if (($d['last_date'] ?? '') !== '') $rows['Letzte Ausstrahlung'] = mv_fmt_date((string)$d['last_date']);
        if (is_array($d['next'] ?? null) && $d['next']['date'] !== '') $rows['Nächste Folge'] = mv_fmt_date($d['next']['date']) . ' (S' . (int)$d['next']['s'] . ' E' . (int)$d['next']['e'] . ')';
    }
    if ($d['lang'] !== '') $rows['Originalsprache'] = strtoupper($d['lang']);
    if ($d['countries']) $rows['Herkunft'] = implode(', ', (array)$d['countries']);
    foreach ($rows as $k => $v) $h .= '<dt>' . e($k) . '</dt><dd data-no-i18n>' . e($v) . '</dd>';
    if (!$rows) $h .= '<dt>–</dt><dd>keine Angabe</dd>';
    $h .= '</dl></section>';
    if ($d['keywords']) $h .= '<section class="cm-card sz-m"><h2>Schlagwörter</h2>' . mv_chip_list((array)$d['keywords']) . '</section>';
    $vid = (array)$d['videos'];
    if ($vid) {
        $v = $vid[0];
        $h .= '<section class="cm-card sz-m"><h2>Trailer</h2><p><a href="https://www.youtube.com/watch?v=' . e($v['key']) . '" target="_blank" rel="noopener noreferrer">Trailer bei YouTube ansehen</a></p>'
            . '<p class="cm-hint">Externer Link zu YouTube (US-Anbieter, CLOUD Act). Erst beim Klick verbindest du dich dorthin – GhostMovie bettet nichts ein.</p></section>';
    }
    return $h;
}
function mv_tab_cast(array $d): string {
    $cast = (array)$d['cast'];
    $h = '<section class="cm-card sz-xl"><h2>Besetzung</h2>';
    if (!$cast) return $h . '<p class="cm-empty">Keine Besetzung angegeben.</p></section>';
    $h .= '<ul class="mv-cast">';
    foreach ($cast as $p) {
        $h .= '<li class="mv-person">' . mv_img_html((string)$p['img'], 'w185', 185, 278, '', 'mv-face') . '<span class="mv-t" data-no-i18n>' . e($p['name']) . '</span>'
            . ($p['role'] !== '' ? '<span class="cm-hint" data-no-i18n>' . e($p['role']) . '</span>' : '')
            . ((int)($p['eps'] ?? 0) > 1 ? '<span class="cm-hint"><span data-no-i18n>' . (int)$p['eps'] . '</span> Folgen</span>' : '') . '</li>';
    }
    return $h . '</ul><p class="cm-hint" style="margin-top:10px">Angaben ohne Gewähr; Rollen können fehlen. Synchronsprecher gibt TMDB nicht verlässlich an.</p></section>';
}
function mv_tab_seasons(array $d, ?array $season, int $sel): string {
    $h = '<section class="cm-card sz-xl"><h2>Staffeln</h2>';
    $ss = (array)$d['seasons'];
    if (!$ss) return $h . '<p class="cm-empty">Keine Staffeln angegeben.</p></section>';
    $h .= '<ul class="mv-seasons">';
    foreach ($ss as $s) {
        $on = $sel === (int)$s['n'];
        $h .= '<li class="mv-season' . ($on ? ' on' : '') . '">' . mv_img_html((string)$s['poster'], 'w154', 154, 231, '', 'mv-sposter') . '<div><b data-no-i18n>' . e($s['name'] !== '' ? $s['name'] : 'Staffel ' . (int)$s['n']) . '</b>'
            . '<div class="cm-meta">' . ($s['episodes'] ? '<span><span data-no-i18n>' . (int)$s['episodes'] . '</span> Folgen</span>' : '') . ($s['date'] !== '' ? '<span data-no-i18n>' . e(mv_fmt_date($s['date'])) . '</span>' : '') . '</div>'
            . '<a class="mv-more" href="' . e(mv_detail_url('tv', (int)$d['id'], ['tab' => 'staffeln', 's' => (int)$s['n']])) . '#folgen"' . ($on ? ' aria-current="true"' : '') . '>Folgen anzeigen</a></div></li>';
    }
    $h .= '</ul></section>';
    if ($sel >= 0 && $season !== null) {
        $h .= '<section class="cm-card sz-xl" id="folgen"><h2><span data-no-i18n>' . e($season['name'] !== '' ? $season['name'] : 'Staffel ' . $sel) . '</span></h2>';
        if ($season['overview'] !== '') $h .= '<p class="mv-text" data-no-i18n>' . e($season['overview']) . '</p>';
        if (!$season['episodes']) $h .= '<p class="cm-empty">Keine Folgen angegeben.</p>';
        else {
            $h .= '<ol class="mv-eps">';
            foreach ($season['episodes'] as $e) {
                $h .= '<li class="mv-ep"><span class="mv-epn" data-no-i18n>' . (int)$e['n'] . '</span><div><b data-no-i18n>' . e($e['name'] !== '' ? $e['name'] : 'Folge ' . (int)$e['n']) . '</b>'
                    . '<div class="cm-meta">' . ($e['date'] !== '' ? '<span data-no-i18n>' . e(mv_fmt_date($e['date'])) . '</span>' : '') . ($e['runtime'] ? '<span data-no-i18n>' . (int)$e['runtime'] . ' min</span>' : '') . '</div>'
                    . ($e['overview'] !== '' ? '<p class="mv-text" data-no-i18n>' . e($e['overview']) . '</p>' : '') . '</div></li>';
            }
            $h .= '</ol>';
        }
        $h .= '</section>';
    } elseif ($sel >= 0) $h .= '<section class="cm-card sz-xl" id="folgen"><p class="cm-empty">Die Folgen dieser Staffel sind gerade nicht abrufbar.</p></section>';
    return $h;
}
/** Streaming-Block: Gruppen Abo/Gratis/Mit Werbung/Leihen/Kaufen, keine Preise, keine Direktlinks, Quelle JustWatch (über TMDB) */
function mv_tab_streaming(array $d, string $region, array $newSeen, int $fetched, bool $stale): string {
    $prov = (array)$d['providers'];
    $regions = mv_regions_of($prov);
    $h = '<section class="cm-card sz-xl"><h2>Wo ansehen?</h2>'
        . '<form class="mv-region" method="get" action="ghostmovie.php"><input type="hidden" name="v" value="detail"><input type="hidden" name="t" value="' . e(mv_mtype_to_t((string)$d['mt'])) . '"><input type="hidden" name="id" value="' . (int)$d['id'] . '"><input type="hidden" name="tab" value="streaming">'
        . '<div><label class="field" for="mv-reg">Land</label><select id="mv-reg" name="region">';
    foreach ($regions as $r) $h .= '<option value="' . e($r) . '"' . ($r === $region ? ' selected' : '') . ' data-no-i18n>' . e(MV_REGION_NAMES[$r] ?? $r) . '</option>';
    $h .= '</select></div><div><button class="btn" type="submit">Anzeigen</button></div></form>';
    $groups = mv_stream_groups((array)($prov[$region] ?? []));
    if (!$groups) $h .= '<p class="cm-empty">Für dieses Land sind bei TMDB keine Streaming-Angaben bekannt.</p>';
    foreach ($groups as $t => $list) {
        $h .= '<h3>' . e(MV_PTYPES[$t]) . '</h3><ul class="mv-provs">';
        foreach ($list as $p) {
            $k = $t . ':' . (int)$p['id'];
            $h .= '<li class="mv-prov">' . mv_img_html((string)$p['logo'], 'w92', 92, 92, '', 'mv-plogo') . '<span data-no-i18n>' . e($p['name']) . '</span>'
                . (isset($newSeen[$k]) ? '<span class="mv-new" title="Wir haben dieses Angebot beim Abgleich erstmals bemerkt – das ist KEIN Starttermin.">neu beobachtet seit <span data-no-i18n>' . e(date('d.m.Y', $newSeen[$k])) . '</span></span>' : '') . '</li>';
        }
        $h .= '</ul>';
    }
    if ($groups) $h .= '<p class="mv-extlink"><a href="' . e(mv_watch_link((string)$d['mt'], (int)$d['id'], $region)) . '" target="_blank" rel="noopener noreferrer">Auf TMDB ansehen (externer Link, TMDB/JustWatch)</a></p>';
    $h .= '<p class="cm-hint mv-sourceline">' . ($fetched > 0 ? 'Stand: <span data-no-i18n>' . e(mv_fmt_dt($fetched)) . '</span>' . ($stale ? ' (TMDB gerade nicht erreichbar)' : '') . ' · ' : '')
        . 'Streaming-Daten: <span data-no-i18n>JustWatch</span> (über <span data-no-i18n>TMDB</span>). Verfügbarkeit ist regional und zeitabhängig – keine Wiedergabegarantie, keine Preise.</p></section>';
    return $h;
}
function mv_tab_images(array $d): string {
    $im = (array)$d['images'];
    $h = '<section class="cm-card sz-xl"><h2>Bilder</h2>';
    if (!$im['posters'] && !$im['backdrops']) return $h . '<p class="cm-empty">Keine Bilder vorhanden.</p></section>';
    if ($im['posters']) {
        $h .= '<h3>Plakate</h3><ul class="mv-gallery mv-g-poster">';
        foreach ($im['posters'] as $x) $h .= '<li><a href="' . e(mv_img_url($x['f'], 'w780')) . '" target="_blank" rel="noopener">' . mv_img_html($x['f'], 'w342', 342, 513, 'Plakat öffnen', 'mv-poster') . '</a></li>';
        $h .= '</ul>';
    }
    if ($im['backdrops']) {
        $h .= '<h3>Hintergrundbilder</h3><ul class="mv-gallery mv-g-back">';
        foreach ($im['backdrops'] as $x) $h .= '<li><a href="' . e(mv_img_url($x['f'], 'w1280')) . '" target="_blank" rel="noopener">' . mv_img_html($x['f'], 'w500', 500, 281, 'Hintergrundbild öffnen', 'mv-back') . '</a></li>';
        $h .= '</ul>';
    }
    return $h . '<p class="cm-hint" style="margin-top:10px">Bilder liefert TMDB; sie werden über GhostMovie geladen, deine Adresse geht nicht an TMDB.</p></section>';
}
function mv_tab_recs(array $d): string {
    $items = mv_classify((array)$d['recs']);
    $h = '<section class="cm-card sz-xl"><h2>Empfehlungen</h2>';
    return $h . ($items ? mv_grid_html($items) : '<p class="cm-empty">Keine Empfehlungen vorhanden.</p>') . '</section>';
}
