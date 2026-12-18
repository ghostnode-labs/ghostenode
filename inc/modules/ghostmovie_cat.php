<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – Katalog (Etappe P1b): Antworten verschlanken (DTO), Anime-Einstufung, Listen/Suche/Details, Streaming-Finder, Titel-Index.
 *
 *  - Alles kommt über mv_tmdb_get() (Erlaubnisliste, Zwischenspeicher, 150-Tage-Grenze, Filter gegen „adult“). Der Haken „dto“ verschlankt die Antwort,
 *    BEVOR sie gespeichert wird: gespeichert werden nur feste Felder in Obergrenzen, Bildpfade nur in der geprüften Form, Texte als reiner Text
 *    (die Ausgabe maskiert sie immer mit e(), nie „raw“). Fehlende Angaben bleiben leer („keine Angabe“ – nie erraten).
 *  - Medienart (movie|tv) steht in jeder Kennung, Route, Adresse und Tabelle; 353486 (Film) ist nie 353486 (Serie).
 *  - Anime ist nur eine Oberflächen-Kategorie (Plan §2.5): Genre „Animation“ (16) UND Originalsprache ja; manuelle Korrektur (class_override) gewinnt.
 *  - Streaming (Plan §2.6): nur Anbieter-Gruppen, keine Preise, keine Direktlinks, kein erfundener Starttermin („erstmals beobachtet“ nur als Beobachtung).
 *  - 18+: bleibt gesperrt (MV_ADULT_ENABLED = false); nichts davon wird hier gespeichert oder ausgegeben.
 * Studiert (nur Ideen, nichts kopiert): TMDB API Reference (Felder von /movie, /tv, discover, watch/providers), Stand 2026-12-18.
 */
require_once __DIR__ . '/ghostmovie_tmdb.php';
require_once __DIR__ . '/ghostmovie_img.php';

/** Form der gespeicherten verschlankten Antworten; bei Änderung hochzählen – alte Einträge werden dann beim Lesen neu geholt */
const MV_DTO_V = 1;
const MV_LANG = 'de-DE';
const MV_REGION_DEFAULT = 'DE';
const MV_GENRE_ANIMATION = 16;
const MV_ANIME_LANG = 'ja';
const MV_PTYPES = ['flatrate' => 'Abo', 'free' => 'Gratis', 'ads' => 'Mit Werbung', 'rent' => 'Leihen', 'buy' => 'Kaufen'];
/** Namen für die Regionsauswahl (andere Länder erscheinen mit ihrem Kürzel) */
const MV_REGION_NAMES = ['DE' => 'Deutschland', 'AT' => 'Österreich', 'CH' => 'Schweiz', 'US' => 'USA', 'GB' => 'Vereinigtes Königreich', 'FR' => 'Frankreich', 'NL' => 'Niederlande',
    'IT' => 'Italien', 'ES' => 'Spanien', 'PL' => 'Polen', 'JP' => 'Japan', 'CA' => 'Kanada', 'AU' => 'Australien', 'SE' => 'Schweden', 'DK' => 'Dänemark', 'BE' => 'Belgien'];
const MV_SORTS = ['pop' => 'Beliebtheit', 'neu' => 'Neueste zuerst', 'votes' => 'Meistbewertet'];
const MV_TABS = ['uebersicht' => 'Übersicht', 'cast' => 'Cast', 'staffeln' => 'Staffeln', 'streaming' => 'Streaming', 'bilder' => 'Bilder', 'empfehlungen' => 'Empfehlungen'];
const MV_DETAIL_APPEND = [
    'movie' => 'credits,images,videos,release_dates,watch/providers,recommendations,keywords',
    'tv' => 'aggregate_credits,images,videos,content_ratings,watch/providers,recommendations,keywords',
];

// ---------------------------------------------------------------- kleine Helfer (alles, was ins HTML oder in die Datenbank geht, läuft hier durch)

/** Reiner Text: Steuerzeichen raus, auf Länge gekürzt (HTML wird erst beim Ausgeben maskiert) */
function mv_txt($v, int $max = 0): string {
    if (!is_string($v) && !is_int($v) && !is_float($v)) return '';
    $s = trim((string)preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', (string)$v));
    if (!mb_check_encoding($s, 'UTF-8')) return '';
    return $max > 0 && mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
}
function mv_date($v): string { return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : ''; }
function mv_int($v, int $min = 0, int $max = 2147483647): int { return is_int($v) || (is_string($v) && preg_match('/^-?\d{1,12}$/D', $v)) ? max($min, min($max, (int)$v)) : 0; }
function mv_flt($v, int $dec = 1): float { return is_int($v) || is_float($v) ? round((float)$v, $dec) : 0.0; }
function mv_lang($v): string { return is_string($v) && preg_match('/^[a-z]{2,3}$/D', $v) ? $v : ''; }
function mv_ids_list($a, int $max = 8): array {
    $o = [];
    if (is_array($a)) foreach ($a as $x) { if (is_int($x) && $x > 0 && count($o) < $max) $o[] = $x; }
    return $o;
}
/** Medienart aus der Adresse (film|serie) → movie|tv oder null */
function mv_t_to_mtype(string $t): ?string { return $t === 'film' ? 'movie' : ($t === 'serie' ? 'tv' : null); }
function mv_mtype_to_t(string $mt): string { return $mt === 'movie' ? 'film' : 'serie'; }
/** Adresse einer Seite von GhostMovie (leere Werte werden weggelassen) */
function mv_url(array $q = []): string {
    $q = array_filter($q, static fn($v) => $v !== '' && $v !== null && $v !== 0 && $v !== '0' && $v !== false);
    return 'ghostmovie.php' . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '');
}
function mv_detail_url(string $mt, int $id, array $more = []): string { return mv_url(['v' => 'detail', 't' => mv_mtype_to_t($mt), 'id' => $id] + $more); }

// ---------------------------------------------------------------- Verschlankung (DTO)

/** Ein Eintrag einer Liste (Suche, Discover, Trends, Empfehlungen) – null, wenn weder Film noch Serie, ohne Kennung oder „adult“ */
function mv_dto_item($x, string $def = ''): ?array {
    if (!is_array($x) || mv_is_adult($x)) return null;
    $id = $x['id'] ?? null;
    if (!is_int($id) || $id < 1) return null;
    $mt = (string)($x['media_type'] ?? $def);
    if (!in_array($mt, MV_MEDIA_TYPES, true)) return null;
    $date = mv_date($x[$mt === 'movie' ? 'release_date' : 'first_air_date'] ?? '');
    return ['id' => $id, 'mt' => $mt, 'title' => mv_txt($x[$mt === 'movie' ? 'title' : 'name'] ?? '', 160), 'orig' => mv_txt($x[$mt === 'movie' ? 'original_title' : 'original_name'] ?? '', 160),
        'date' => $date, 'year' => $date !== '' ? (int)substr($date, 0, 4) : 0, 'poster' => mv_img_file($x['poster_path'] ?? null) ?? '', 'backdrop' => mv_img_file($x['backdrop_path'] ?? null) ?? '',
        'overview' => mv_txt($x['overview'] ?? '', 280), 'vote' => mv_flt($x['vote_average'] ?? 0), 'votes' => mv_int($x['vote_count'] ?? 0), 'pop' => mv_flt($x['popularity'] ?? 0, 2),
        'lang' => mv_lang($x['original_language'] ?? ''), 'gids' => mv_ids_list($x['genre_ids'] ?? [])];
}
function mv_dto_items($list, string $def = '', int $max = 20): array {
    $o = [];
    if (is_array($list)) foreach ($list as $x) { $i = mv_dto_item($x, $def); if ($i !== null) $o[] = $i; if (count($o) >= $max) break; }
    return $o;
}
/** Seite einer Liste */
function mv_dto_list(array $d, string $def = ''): array {
    return ['_v' => MV_DTO_V, 'page' => mv_int($d['page'] ?? 1, 1, 500), 'pages' => mv_int($d['total_pages'] ?? 1, 0, 500), 'total' => mv_int($d['total_results'] ?? 0), 'items' => mv_dto_items($d['results'] ?? [], $def)];
}
function mv_dto_genres($a): array {
    $o = [];
    if (is_array($a)) foreach ($a as $g) { if (is_array($g) && is_int($g['id'] ?? null) && $g['id'] > 0 && count($o) < 12) $o[] = ['id' => $g['id'], 'name' => mv_txt($g['name'] ?? '', 40)]; }
    return $o;
}
/** Anbieter je Region: nur Gruppen und Namen – keine Preise, keine fremden Links (den Link auf die TMDB-Seite bauen wir selbst) */
function mv_dto_providers($wp): array {
    $out = [];
    $res = is_array($wp) && is_array($wp['results'] ?? null) ? $wp['results'] : [];
    foreach ($res as $reg => $r) {
        if (!is_string($reg) || !preg_match('/^[A-Z]{2}$/D', $reg) || !is_array($r)) continue;
        $row = [];
        foreach (array_keys(MV_PTYPES) as $t) {
            $l = [];
            foreach ((array)($r[$t] ?? []) as $p) {
                if (!is_array($p) || !is_int($p['provider_id'] ?? null) || $p['provider_id'] < 1 || count($l) >= 40) continue;
                $l[] = ['id' => $p['provider_id'], 'name' => mv_txt($p['provider_name'] ?? '', 60), 'logo' => mv_img_file($p['logo_path'] ?? null) ?? '', 'prio' => mv_int($p['display_priority'] ?? 0, 0, 1000)];
            }
            if ($l) $row[$t] = $l;
        }
        if ($row) $out[$reg] = $row;
        if (count($out) >= 80) break;
    }
    return $out;
}
function mv_dto_images($im): array {
    $o = ['posters' => [], 'backdrops' => []];
    if (!is_array($im)) return $o;
    foreach (['posters', 'backdrops'] as $k) foreach ((array)($im[$k] ?? []) as $x) {
        $f = is_array($x) ? mv_img_file($x['file_path'] ?? null) : null;
        if ($f === null || count($o[$k]) >= 12) continue;
        $o[$k][] = ['f' => $f, 'w' => mv_int($x['width'] ?? 0, 0, 20000), 'h' => mv_int($x['height'] ?? 0, 0, 20000), 'l' => mv_lang($x['iso_639_1'] ?? '')];
    }
    return $o;
}
function mv_dto_videos($vd): array {
    $o = [];
    foreach ((array)(is_array($vd) ? ($vd['results'] ?? []) : []) as $x) {
        if (!is_array($x) || ($x['site'] ?? '') !== 'YouTube' || !is_string($x['key'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{6,20}$/D', $x['key'])) continue;
        $type = (string)($x['type'] ?? '');
        if (!in_array($type, ['Trailer', 'Teaser'], true)) continue;
        $o[] = ['key' => $x['key'], 'name' => mv_txt($x['name'] ?? '', 80), 'type' => $type, 'lang' => mv_lang($x['iso_639_1'] ?? '')];
    }
    usort($o, static fn($a, $b) => ($a['type'] === 'Trailer' ? 0 : 1) <=> ($b['type'] === 'Trailer' ? 0 : 1));   // Trailer vor Teaser (stabile Reihenfolge sonst)
    return array_slice($o, 0, 6);
}
function mv_dto_names($a, string $key = 'name', int $max = 8, int $len = 60): array {
    $o = [];
    if (is_array($a)) foreach ($a as $x) { $n = is_array($x) ? mv_txt($x[$key] ?? '', $len) : ''; if ($n !== '' && count($o) < $max) $o[] = $n; }
    return $o;
}
/** Felder, die Film und Serie gemeinsam haben */
function mv_dto_common(array $d, string $mt): array {
    $dateKey = $mt === 'movie' ? 'release_date' : 'first_air_date';
    $date = mv_date($d[$dateKey] ?? '');
    $rec = $d['recommendations'] ?? null;
    return ['_v' => MV_DTO_V, 'id' => mv_int($d['id'] ?? 0, 0), 'mt' => $mt,
        'title' => mv_txt($d[$mt === 'movie' ? 'title' : 'name'] ?? '', 160), 'orig' => mv_txt($d[$mt === 'movie' ? 'original_title' : 'original_name'] ?? '', 160),
        'tagline' => mv_txt($d['tagline'] ?? '', 200), 'overview' => mv_txt($d['overview'] ?? '', 4000), 'overview_lang' => 'de',
        'date' => $date, 'year' => $date !== '' ? (int)substr($date, 0, 4) : 0, 'status' => mv_txt($d['status'] ?? '', 24), 'lang' => mv_lang($d['original_language'] ?? ''),
        'genres' => mv_dto_genres($d['genres'] ?? []), 'poster' => mv_img_file($d['poster_path'] ?? null) ?? '', 'backdrop' => mv_img_file($d['backdrop_path'] ?? null) ?? '',
        'vote' => mv_flt($d['vote_average'] ?? 0), 'votes' => mv_int($d['vote_count'] ?? 0), 'pop' => mv_flt($d['popularity'] ?? 0, 2),
        'images' => mv_dto_images($d['images'] ?? null), 'videos' => mv_dto_videos($d['videos'] ?? null),
        'providers' => mv_dto_providers($d['watch/providers'] ?? null),
        'recs' => mv_dto_items(is_array($rec) ? ($rec['results'] ?? []) : [], $mt, 20)];
}
function mv_dto_movie(array $d): array {
    $o = mv_dto_common($d, 'movie');
    $o['runtime'] = mv_int($d['runtime'] ?? 0, 0, 2000);
    $o['countries'] = array_values(array_filter(array_map(static fn($c) => is_array($c) && is_string($c['iso_3166_1'] ?? null) && preg_match('/^[A-Z]{2}$/D', $c['iso_3166_1']) ? $c['iso_3166_1'] : '', (array)($d['production_countries'] ?? []))));
    $cast = [];
    foreach ((array)(is_array($d['credits'] ?? null) ? ($d['credits']['cast'] ?? []) : []) as $p) {
        if (!is_array($p) || count($cast) >= 30 || mv_int($p['id'] ?? 0) < 1) continue;
        $cast[] = ['id' => (int)$p['id'], 'name' => mv_txt($p['name'] ?? '', 80), 'role' => mv_txt($p['character'] ?? '', 80), 'img' => mv_img_file($p['profile_path'] ?? null) ?? ''];
    }
    $o['cast'] = $cast;
    $crew = [];
    foreach ((array)(is_array($d['credits'] ?? null) ? ($d['credits']['crew'] ?? []) : []) as $p) {
        $job = is_array($p) ? (string)($p['job'] ?? '') : '';
        if (!in_array($job, ['Director', 'Screenplay', 'Writer', 'Novel', 'Story'], true) || count($crew) >= 8) continue;
        $crew[] = ['name' => mv_txt($p['name'] ?? '', 80), 'job' => $job];
    }
    $o['crew'] = $crew;
    $cert = '';
    foreach ((array)(is_array($d['release_dates'] ?? null) ? ($d['release_dates']['results'] ?? []) : []) as $r) {
        if (!is_array($r) || ($r['iso_3166_1'] ?? '') !== 'DE') continue;
        foreach ((array)($r['release_dates'] ?? []) as $rd) { $c = is_array($rd) ? mv_txt($rd['certification'] ?? '', 8) : ''; if ($c !== '') { $cert = $c; break 2; } }
    }
    $o['cert'] = $cert;
    $o['keywords'] = mv_dto_names(is_array($d['keywords'] ?? null) ? ($d['keywords']['keywords'] ?? []) : [], 'name', 15, 40);
    return $o;
}
function mv_dto_tv(array $d): array {
    $o = mv_dto_common($d, 'tv');
    $o['last_date'] = mv_date($d['last_air_date'] ?? '');
    $o['runtime'] = mv_int(is_array($d['episode_run_time'] ?? null) ? ($d['episode_run_time'][0] ?? 0) : 0, 0, 2000);
    $o['countries'] = array_values(array_filter(array_map(static fn($c) => is_string($c) && preg_match('/^[A-Z]{2}$/D', $c) ? $c : '', (array)($d['origin_country'] ?? []))));
    $o['networks'] = mv_dto_names($d['networks'] ?? [], 'name', 5, 60);
    $o['created_by'] = mv_dto_names($d['created_by'] ?? [], 'name', 6, 80);
    $o['seasons_n'] = mv_int($d['number_of_seasons'] ?? 0, 0, 500);
    $o['episodes_n'] = mv_int($d['number_of_episodes'] ?? 0, 0, 100000);
    $seasons = [];
    foreach ((array)($d['seasons'] ?? []) as $s) {
        if (!is_array($s) || !is_int($s['season_number'] ?? null) || $s['season_number'] < 0 || $s['season_number'] > 500 || count($seasons) >= 60) continue;
        $seasons[] = ['n' => $s['season_number'], 'name' => mv_txt($s['name'] ?? '', 80), 'episodes' => mv_int($s['episode_count'] ?? 0, 0, 5000), 'date' => mv_date($s['air_date'] ?? ''),
            'poster' => mv_img_file($s['poster_path'] ?? null) ?? '', 'overview' => mv_txt($s['overview'] ?? '', 300)];
    }
    $o['seasons'] = $seasons;
    foreach (['next_episode_to_air' => 'next', 'last_episode_to_air' => 'last'] as $src => $dst) {
        $x = $d[$src] ?? null;
        $o[$dst] = is_array($x) ? ['date' => mv_date($x['air_date'] ?? ''), 's' => mv_int($x['season_number'] ?? 0), 'e' => mv_int($x['episode_number'] ?? 0), 'name' => mv_txt($x['name'] ?? '', 120)] : null;
    }
    $cast = [];
    foreach ((array)(is_array($d['aggregate_credits'] ?? null) ? ($d['aggregate_credits']['cast'] ?? []) : []) as $p) {
        if (!is_array($p) || count($cast) >= 30 || mv_int($p['id'] ?? 0) < 1) continue;
        $role = is_array($p['roles'][0] ?? null) ? mv_txt($p['roles'][0]['character'] ?? '', 80) : '';
        $cast[] = ['id' => (int)$p['id'], 'name' => mv_txt($p['name'] ?? '', 80), 'role' => $role, 'img' => mv_img_file($p['profile_path'] ?? null) ?? '', 'eps' => mv_int($p['total_episode_count'] ?? 0, 0, 100000)];
    }
    $o['cast'] = $cast;
    $o['crew'] = [];
    $cert = '';
    foreach ((array)(is_array($d['content_ratings'] ?? null) ? ($d['content_ratings']['results'] ?? []) : []) as $r) {
        if (is_array($r) && ($r['iso_3166_1'] ?? '') === 'DE') { $cert = mv_txt($r['rating'] ?? '', 8); break; }
    }
    $o['cert'] = $cert;
    $o['keywords'] = mv_dto_names(is_array($d['keywords'] ?? null) ? ($d['keywords']['results'] ?? []) : [], 'name', 15, 40);
    return $o;
}
function mv_dto_season(array $d): array {
    $eps = [];
    foreach ((array)($d['episodes'] ?? []) as $e) {
        if (!is_array($e) || !is_int($e['episode_number'] ?? null) || count($eps) >= 200) continue;
        $eps[] = ['n' => $e['episode_number'], 'name' => mv_txt($e['name'] ?? '', 120), 'date' => mv_date($e['air_date'] ?? ''), 'runtime' => mv_int($e['runtime'] ?? 0, 0, 2000),
            'overview' => mv_txt($e['overview'] ?? '', 400), 'still' => mv_img_file($e['still_path'] ?? null) ?? ''];
    }
    return ['_v' => MV_DTO_V, 'n' => mv_int($d['season_number'] ?? 0), 'name' => mv_txt($d['name'] ?? '', 80), 'overview' => mv_txt($d['overview'] ?? '', 800),
        'date' => mv_date($d['air_date'] ?? ''), 'poster' => mv_img_file($d['poster_path'] ?? null) ?? '', 'episodes' => $eps];
}

// ---------------------------------------------------------------- Anime-Einstufung (Plan §2.5)

/** Automatische Regel: Genre „Animation“ UND Originalsprache Japanisch. Alles andere (Zeichentrick auf Englisch, japanische Realverfilmung) bleibt Film/Serie. */
function mv_auto_anime(array $genreIds, string $lang): bool { return in_array(MV_GENRE_ANIMATION, $genreIds, true) && $lang === MV_ANIME_LANG; }
/** Manuelle Korrekturen zu Einträgen: "movie:123" => 'anime'|'none' */
function mv_overrides(array $items): array {
    $by = ['movie' => [], 'tv' => []];
    foreach ($items as $it) if (isset($it['mt'], $it['id']) && isset($by[$it['mt']])) $by[$it['mt']][(int)$it['id']] = true;
    $out = [];
    try {
        $db = mv_db();
        foreach ($by as $mt => $ids) {
            $ids = array_slice(array_keys($ids), 0, 200);
            if (!$ids) continue;
            $st = $db->prepare('SELECT tmdb_id, cls FROM class_override WHERE mtype = ? AND tmdb_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $st->execute(array_merge([$mt], $ids));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$mt . ':' . (int)$r['tmdb_id']] = (string)$r['cls'];
        }
    } catch (Throwable $e) { /* ohne Korrekturen weiter: die automatische Regel gilt */ }
    return $out;
}
/** Setzt bei jedem Eintrag 'cls' ('anime' oder '') und 'cls_src' ('auto'|'manual') */
function mv_classify(array $items): array {
    $ov = mv_overrides($items);
    foreach ($items as &$it) {
        $k = ($it['mt'] ?? '') . ':' . ($it['id'] ?? 0);
        $auto = mv_auto_anime((array)($it['gids'] ?? []), (string)($it['lang'] ?? ''));
        if (isset($ov[$k]) && in_array($ov[$k], ['anime', 'none'], true)) { $it['cls'] = $ov[$k] === 'anime' ? 'anime' : ''; $it['cls_src'] = 'manual'; }
        else { $it['cls'] = $auto ? 'anime' : ''; $it['cls_src'] = 'auto'; }
    }
    unset($it);
    return $items;
}
/** Hinweis-Signale (zählen nie allein – nur Zusatzinfo auf der Detailseite) */
function mv_anime_hints(array $d): array {
    $h = [];
    if (in_array('JP', (array)($d['countries'] ?? []), true)) $h[] = 'Herkunftsland Japan';
    return $h;
}

// ---------------------------------------------------------------- Abrufe (alle über mv_tmdb_get)

/** mv_tmdb_get mit Verschlankung; Einträge in alter Form (nach einer Änderung von MV_DTO_V) werden einmal neu geholt */
function mv_get(string $route, array $ids, array $params, callable $dto, array $o = []): array {
    $o['dto'] = $dto;
    $r = mv_tmdb_get($route, $ids, $params, $o);
    if ($r['ok'] && (int)($r['data']['_v'] ?? 0) !== MV_DTO_V && empty($o['force'])) {
        $r2 = mv_tmdb_get($route, $ids, $params, ['force' => true] + $o);
        if ($r2['ok'] && (int)($r2['data']['_v'] ?? 0) === MV_DTO_V) return $r2;
    }
    return $r;
}
/** Genre-Liste id => Name (leer, wenn nicht abrufbar) */
function mv_genres(string $mt, array $o = []): array {
    $r = mv_get('genre.' . mv_mtype($mt), [], ['language' => MV_LANG], static function (array $d): array {
        $g = [];
        foreach ((array)($d['genres'] ?? []) as $x) if (is_array($x) && is_int($x['id'] ?? null)) $g[(string)$x['id']] = mv_txt($x['name'] ?? '', 40);
        return ['_v' => MV_DTO_V, 'genres' => $g];
    }, $o);
    $out = [];
    if ($r['ok']) foreach ((array)($r['data']['genres'] ?? []) as $id => $name) if ($name !== '') $out[(int)$id] = $name;
    return $out;
}
/** Ergebnis einer Liste für die Seite: ['ok','items','page','pages','total','stale','fetched','error','code'] */
function mv_list_result(array $r): array {
    $d = $r['ok'] ? (array)$r['data'] : [];
    $items = mv_classify((array)($d['items'] ?? []));
    if ($r['ok'] && !$r['cached']) mv_media_upsert($items, (int)$r['fetched']);
    return ['ok' => $r['ok'], 'items' => $items, 'page' => (int)($d['page'] ?? 1), 'pages' => (int)($d['pages'] ?? 1), 'total' => (int)($d['total'] ?? 0), 'stale' => (bool)$r['stale'],
        'fetched' => (int)$r['fetched'], 'error' => (string)$r['error'], 'code' => (int)$r['code']];
}
function mv_clean_sort(string $s): string { return isset(MV_SORTS[$s]) ? $s : 'pop'; }
/**
 * Entdecken-Liste. $kind: 'filme' | 'serien' | 'anime' (anime: $f['typ'] = 'film'|'serie', Standard Serie).
 * Filme/Serien zeigen KEINEN Anime (jeder Titel steht genau einmal – Plan §2.5); Anime zeigt nur Anime.
 */
function mv_catalog(string $kind, array $f = [], array $o = []): array {
    $page = max(1, min(500, (int)($f['page'] ?? 1)));
    $sort = mv_clean_sort((string)($f['sort'] ?? 'pop'));
    $genre = max(0, min(999999, (int)($f['genre'] ?? 0)));
    $mt = $kind === 'filme' ? 'movie' : ($kind === 'serien' ? 'tv' : (($f['typ'] ?? '') === 'film' ? 'movie' : 'tv'));
    $today = date('Y-m-d');
    $p = ['language' => MV_LANG, 'page' => $page];
    if ($mt === 'movie') {
        $p['sort_by'] = ['pop' => 'popularity.desc', 'neu' => 'primary_release_date.desc', 'votes' => 'vote_count.desc'][$sort];
        if ($sort === 'neu') $p['primary_release_date.lte'] = $today;
    } else {
        $p['sort_by'] = ['pop' => 'popularity.desc', 'neu' => 'first_air_date.desc', 'votes' => 'vote_count.desc'][$sort];
        if ($sort === 'neu') $p['first_air_date.lte'] = $today;
    }
    if ($kind === 'anime') { $p['with_genres'] = (string)MV_GENRE_ANIMATION . ($genre > 0 && $genre !== MV_GENRE_ANIMATION ? ',' . $genre : ''); $p['with_original_language'] = MV_ANIME_LANG; }
    elseif ($genre > 0) $p['with_genres'] = (string)$genre;
    $res = mv_list_result(mv_get('discover.' . $mt, [], $p, static fn(array $d): array => mv_dto_list($d, $mt), $o));
    $res['items'] = array_values(array_filter($res['items'], static fn($i) => $kind === 'anime' ? $i['cls'] === 'anime' : $i['cls'] !== 'anime'));
    $res['mtype'] = $mt; $res['page'] = $page;   // die gewünschte Seite zählt (nicht die der Antwort)
    return $res;
}
/** Suche. $typ: alle | film | serie | anime. Der Suchtext wird nie im Klartext gespeichert (Schlüssel = Hash, Einträge 24 h). */
function mv_search(string $q, string $typ = 'alle', int $page = 1, array $o = []): array {
    $q = trim(preg_replace('/\s+/u', ' ', $q));
    $page = max(1, min(500, $page));
    if ($q === '' || mb_strlen($q) > 100 || preg_match('/[\x00-\x1f\x7f]/', $q) || !mb_check_encoding($q, 'UTF-8')) return ['ok' => false, 'items' => [], 'page' => 1, 'pages' => 0, 'total' => 0, 'stale' => false, 'fetched' => 0, 'error' => 'Bitte einen Suchbegriff mit 1 bis 100 Zeichen eingeben.', 'code' => 400];
    $route = $typ === 'film' ? 'search.movie' : ($typ === 'serie' ? 'search.tv' : 'search.multi');
    $def = $typ === 'film' ? 'movie' : ($typ === 'serie' ? 'tv' : '');
    $res = mv_list_result(mv_get($route, [], ['query' => $q, 'language' => MV_LANG, 'page' => $page], static fn(array $d): array => mv_dto_list($d, $def), $o));
    $res['page'] = $page;
    if ($typ === 'anime') $res['items'] = array_values(array_filter($res['items'], static fn($i) => $i['cls'] === 'anime'));
    elseif ($typ === 'film' || $typ === 'serie') $res['items'] = array_values(array_filter($res['items'], static fn($i) => $i['cls'] !== 'anime'));
    return $res;
}
/** Zeilen der Startseite: [Überschrift, Eintrage, Link-Adresse] – jede Zeile ein eigener, zwischengespeicherter Abruf */
function mv_start_rows(array $o = []): array {
    $rows = [];
    $spec = [
        ['Im Trend diese Woche', 'trending.all.week', [], '', ['v' => 'filme']],
        ['Jetzt im Kino', 'movie.now_playing', ['region' => MV_REGION_DEFAULT], 'movie', ['v' => 'filme', 'sort' => 'neu']],
        ['Läuft gerade im Fernsehen', 'tv.on_the_air', [], 'tv', ['v' => 'serien', 'sort' => 'neu']],
        ['Anime im Trend', 'discover.tv', ['sort_by' => 'popularity.desc', 'with_genres' => (string)MV_GENRE_ANIMATION, 'with_original_language' => MV_ANIME_LANG], 'tv', ['v' => 'anime']],
    ];
    foreach ($spec as [$title, $route, $extra, $def, $link]) {
        $res = mv_list_result(mv_get($route, [], ['language' => MV_LANG] + $extra, static fn(array $d): array => mv_dto_list($d, $def), $o));
        $items = $res['items'];
        if ($def !== '' && $route !== 'discover.tv') $items = array_values(array_filter($items, static fn($i) => $i['cls'] !== 'anime'));   // Anime steht in seiner eigenen Zeile
        $rows[] = ['title' => $title, 'items' => array_slice($items, 0, 12), 'link' => $link, 'ok' => $res['ok'], 'stale' => $res['stale'], 'error' => $res['error'], 'fetched' => $res['fetched']];
    }
    return $rows;
}
/** Detailseite eines Titels: ['ok','data','code','stale','fetched','error','cls','cls_src'] – 404 bei falscher Medienart/unbekannter Kennung (nie raten) */
function mv_detail(string $mt, int $id, array $o = []): array {
    $mt = mv_mtype($mt);
    $route = $mt . '.detail';
    $r = mv_get($route, ['id' => $id], ['language' => MV_LANG, 'append_to_response' => MV_DETAIL_APPEND[$mt], 'include_image_language' => 'de,en,null'],
        static fn(array $d): array => $mt === 'movie' ? mv_dto_movie($d) : mv_dto_tv($d), $o);
    if (!$r['ok']) return $r + ['cls' => '', 'cls_src' => 'auto'];
    $d = (array)$r['data'];
    if ((int)($d['id'] ?? 0) !== $id) return mv_result(false, null, 404, 'nicht gefunden') + ['cls' => '', 'cls_src' => 'auto'];
    if (($d['overview'] ?? '') === '') {   // Beschreibung leer → EINE zusätzliche Anfrage auf Englisch (zwischengespeichert), gekennzeichnet
        $en = mv_get($route, ['id' => $id], ['language' => 'en-US'], static fn(array $x): array => ['_v' => MV_DTO_V, 'overview' => mv_txt($x['overview'] ?? '', 4000)], $o);
        if ($en['ok'] && ($en['data']['overview'] ?? '') !== '') { $d['overview'] = (string)$en['data']['overview']; $d['overview_lang'] = 'en'; }
    }
    $item = ['mt' => $mt, 'id' => $id, 'gids' => array_map(static fn($g) => (int)$g['id'], (array)($d['genres'] ?? [])), 'lang' => (string)($d['lang'] ?? '')];
    $c = mv_classify([$item])[0];
    $d['cls'] = $c['cls']; $d['cls_src'] = $c['cls_src'];
    if (!$r['cached']) mv_media_upsert_detail($d, (int)$r['fetched']);
    $r['data'] = $d;
    return $r + ['cls' => $c['cls'], 'cls_src' => $c['cls_src']];
}
function mv_season(int $tvId, int $season, array $o = []): array {
    return mv_get('tv.season', ['id' => $tvId, 'season' => $season], ['language' => MV_LANG], static fn(array $d): array => mv_dto_season($d), $o);
}

// ---------------------------------------------------------------- Titel-Index (nur Listen-/Detaildaten; nichts für Besucher persönlich)

function mv_media_upsert(array $items, int $fetched): void {
    if (!$items) return;
    try {
        $db = mv_db();
        $st = $db->prepare('INSERT INTO media (mtype, tmdb_id, title, title_orig, year, poster, backdrop, popularity, vote, votes, lang_orig, genres, cls, cls_src, first_date, fetched)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(mtype, tmdb_id) DO UPDATE SET title = excluded.title, title_orig = excluded.title_orig, year = excluded.year, poster = excluded.poster, backdrop = excluded.backdrop,
              popularity = excluded.popularity, vote = excluded.vote, votes = excluded.votes, lang_orig = excluded.lang_orig, genres = excluded.genres, cls = excluded.cls, cls_src = excluded.cls_src,
              first_date = excluded.first_date, fetched = excluded.fetched');
        $db->beginTransaction();
        foreach ($items as $i) {
            if (!isset($i['mt'], $i['id']) || !in_array($i['mt'], MV_MEDIA_TYPES, true)) continue;
            $st->execute([$i['mt'], (int)$i['id'], (string)$i['title'], (string)$i['orig'], (int)$i['year'], (string)$i['poster'], (string)$i['backdrop'], (float)$i['pop'], (float)$i['vote'], (int)$i['votes'],
                (string)$i['lang'], implode(',', (array)$i['gids']), (string)($i['cls'] ?? ''), (string)($i['cls_src'] ?? 'auto'), (string)$i['date'], $fetched]);
        }
        $db->commit();
    } catch (Throwable $e) { try { if (isset($db) && $db->inTransaction()) $db->rollBack(); } catch (Throwable $e2) {} error_log('GhostMovie: Titel-Index nicht geschrieben (' . get_class($e) . ')'); }
}
function mv_media_upsert_detail(array $d, int $fetched): void {
    try {
        mv_db()->prepare('INSERT INTO media (mtype, tmdb_id, title, title_orig, year, poster, backdrop, popularity, vote, votes, lang_orig, genres, countries, cls, cls_src, status, first_date, fetched)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(mtype, tmdb_id) DO UPDATE SET title = excluded.title, title_orig = excluded.title_orig, year = excluded.year, poster = excluded.poster, backdrop = excluded.backdrop,
              popularity = excluded.popularity, vote = excluded.vote, votes = excluded.votes, lang_orig = excluded.lang_orig, genres = excluded.genres, countries = excluded.countries,
              cls = excluded.cls, cls_src = excluded.cls_src, status = excluded.status, first_date = excluded.first_date, fetched = excluded.fetched')
            ->execute([(string)$d['mt'], (int)$d['id'], (string)$d['title'], (string)$d['orig'], (int)$d['year'], (string)$d['poster'], (string)$d['backdrop'], (float)$d['pop'], (float)$d['vote'], (int)$d['votes'],
                (string)$d['lang'], implode(',', array_map(static fn($g) => (int)$g['id'], (array)$d['genres'])), implode(',', (array)$d['countries']), (string)$d['cls'], (string)$d['cls_src'],
                (string)$d['status'], (string)$d['date'], $fetched]);
    } catch (Throwable $e) { error_log('GhostMovie: Titel-Index nicht geschrieben (' . get_class($e) . ')'); }
}

// ---------------------------------------------------------------- Streaming-Finder (Plan §2.6)

/** Region prüfen: Kürzel (2 Großbuchstaben) und in den Daten vorhanden, sonst Standard-Region */
function mv_pick_region($want, array $providers): string {
    $w = is_string($want) && preg_match('/^[A-Z]{2}$/D', $want) ? $want : MV_REGION_DEFAULT;
    return isset($providers[$w]) || $w === MV_REGION_DEFAULT ? $w : MV_REGION_DEFAULT;
}
/** Regionen der Daten, Deutschland zuerst, dann nach Kürzel */
function mv_regions_of(array $providers): array {
    $k = array_keys($providers);
    sort($k, SORT_STRING);
    if (!in_array(MV_REGION_DEFAULT, $k, true)) array_unshift($k, MV_REGION_DEFAULT);
    else { $k = array_merge([MV_REGION_DEFAULT], array_values(array_diff($k, [MV_REGION_DEFAULT]))); }
    return $k;
}
/** Gruppen in fester Reihenfolge: [ptype => [Anbieter…]] (nur nicht leere), Anbieter nach TMDB-Priorität */
function mv_stream_groups(array $reg): array {
    $out = [];
    foreach (array_keys(MV_PTYPES) as $t) {
        $l = (array)($reg[$t] ?? []);
        if (!$l) continue;
        usort($l, static fn($a, $b) => ((int)$a['prio'] <=> (int)$b['prio']) ?: strcmp((string)$a['name'], (string)$b['name']));
        $out[$t] = $l;
    }
    return $out;
}
/** Link auf die TMDB-Seite („Wo ansehen“) – selbst gebaut aus Medienart + Kennung + Region, nie aus der Antwort übernommen */
function mv_watch_link(string $mt, int $id, string $region): string {
    return MV_TMDB_HOME . ($mt === 'movie' ? 'movie' : 'tv') . '/' . $id . '/watch?locale=' . (preg_match('/^[A-Z]{2}$/D', $region) ? $region : MV_REGION_DEFAULT);
}
/**
 * Anbieter-Beobachtung festhalten: Zeilen der Region ersetzen (verschwundene Anbieter fallen weg), „erstmals beobachtet“ (first_seen) bleibt je Anbieter erhalten.
 * Nur wenn die Daten neuer sind als der letzte Stand. Anbieter-Liste (Namen/Logos) wird dabei mit aufgefrischt.
 */
function mv_avail_sync(string $mt, int $id, string $region, array $reg, int $fetched, ?int $now = null): void {
    try {
        $db = mv_db(); $now = $now ?? time();
        $st = $db->prepare('SELECT ptype, provider_id, first_seen, fetched FROM availability WHERE mtype = ? AND tmdb_id = ? AND region = ?');
        $st->execute([$mt, $id, $region]);
        $old = []; $maxF = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $old[$r['ptype'] . ':' . $r['provider_id']] = (int)$r['first_seen']; $maxF = max($maxF, (int)$r['fetched']); }
        if ($old && $maxF >= $fetched) return;
        $cur = [];
        foreach (array_keys(MV_PTYPES) as $t) foreach ((array)($reg[$t] ?? []) as $p) $cur[$t . ':' . (int)$p['id']] = $p;
        if (!$old && !$cur) return;
        $db->beginTransaction();
        foreach (array_diff_key($old, $cur) as $k => $_) { [$t, $pid] = explode(':', $k); $db->prepare('DELETE FROM availability WHERE mtype = ? AND tmdb_id = ? AND region = ? AND ptype = ? AND provider_id = ?')->execute([$mt, $id, $region, $t, (int)$pid]); }
        $ins = $db->prepare('INSERT INTO availability (mtype, tmdb_id, region, ptype, provider_id, priority, first_seen, fetched) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(mtype, tmdb_id, region, ptype, provider_id) DO UPDATE SET priority = excluded.priority, fetched = excluded.fetched');
        $pv = $db->prepare('INSERT INTO providers (provider_id, region, name, logo, priority, fetched) VALUES (?, ?, ?, ?, ?, ?)
            ON CONFLICT(provider_id, region) DO UPDATE SET name = excluded.name, logo = excluded.logo, priority = excluded.priority, fetched = excluded.fetched');
        foreach ($cur as $k => $p) {
            [$t] = explode(':', $k);
            $ins->execute([$mt, $id, $region, $t, (int)$p['id'], (int)$p['prio'], $old[$k] ?? $now, $fetched]);
            $pv->execute([(int)$p['id'], $region, (string)$p['name'], (string)$p['logo'], (int)$p['prio'], $fetched]);
        }
        $db->commit();
    } catch (Throwable $e) { try { if (isset($db) && $db->inTransaction()) $db->rollBack(); } catch (Throwable $e2) {} error_log('GhostMovie: Verfügbarkeit nicht geschrieben (' . get_class($e) . ')'); }
}
/** Anbieter, die später als der erste beobachtete Stand dazukamen: "ptype:id" => Zeitpunkt der Beobachtung (nie ein Starttermin!) */
function mv_avail_new(string $mt, int $id, string $region): array {
    try {
        $st = mv_db()->prepare('SELECT ptype, provider_id, first_seen FROM availability WHERE mtype = ? AND tmdb_id = ? AND region = ?');
        $st->execute([$mt, $id, $region]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return [];
        $base = min(array_map(static fn($r) => (int)$r['first_seen'], $rows));
        $o = [];
        foreach ($rows as $r) if ((int)$r['first_seen'] > $base) $o[$r['ptype'] . ':' . $r['provider_id']] = (int)$r['first_seen'];
        return $o;
    } catch (Throwable $e) { return []; }
}

// ---------------------------------------------------------------- Pflege

/** Titel-Index, Anbieter und Verfügbarkeit nach höchstens 150 Tagen, Zähler nach 2 Tagen, Bild-Ablage → Anzahl gelöschter Einträge */
function mv_cat_purge(?int $now = null): int {
    $now = $now ?? time(); $n = 0;
    try {
        $db = mv_db();
        foreach (['media', 'providers', 'availability'] as $t) { $st = $db->prepare('DELETE FROM ' . $t . ' WHERE fetched < ?'); $st->execute([$now - MV_HARD_MAX_SECONDS]); $n += $st->rowCount(); }
        $st = $db->prepare('DELETE FROM rate_hits WHERE ts < ?'); $st->execute([$now - 2 * 86400]);
    } catch (Throwable $e) { error_log('GhostMovie: Pflege des Titel-Index fehlgeschlagen (' . get_class($e) . ')'); }
    return $n + mv_img_purge($now);
}

// ---------------------------------------------------------------- Alles von TMDB löschen (Beendigung der Lizenz / Wunsch von TMDB)

/** Bild-Ablage leeren → Anzahl gelöschter Dateien */
function mv_img_clear(): int {
    $n = 0;
    foreach ((array)@glob(mv_img_dir() . '/w*/*') as $f) if ((is_file($f) || is_link($f)) && @unlink($f)) $n++;
    return $n;
}
/**
 * Alle Inhalte von TMDB entfernen: Zwischenspeicher, Titel-Index, Anbieter, Verfügbarkeit, Kalender, Bilder.
 * Bleibt: Nutzerdaten (Merklisten, Fortschritt, Einstellungen, Feed-Adressen), manuelle Anime-Korrekturen (eigene Daten), Abruf-Zähler.
 * → ['cache' => n, 'index' => n, 'kalender' => n, 'bilder' => n]
 */
function mv_wipe_tmdb(): array {
    require_once __DIR__ . '/ghostmovie_cal.php';
    $db = mv_db(); $idx = 0;
    $c = $db->prepare('DELETE FROM cache'); $c->execute([]);
    foreach (['media', 'providers', 'availability'] as $t) { $st = $db->prepare('DELETE FROM ' . $t); $st->execute([]); $idx += $st->rowCount(); }
    return ['cache' => $c->rowCount(), 'index' => $idx, 'kalender' => mv_cal_clear(), 'bilder' => mv_img_clear()];
}
