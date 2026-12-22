<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – Release-Kalender (Etappe P1c): Tabelle release_events (Modul-Migration v3), Datumslogik, Abgleich mit TMDB (nur der Server),
 * Ansicht ghostmovie.php?v=kalender und öffentlicher ICS-Feed. Plan: docs/ghostmovie-plan.md §2.7.
 *
 *  - Termine sind GANZTÄGIG: TMDB liefert „…T00:00:00.000Z“ bzw. nur ein Datum – das ist kein Zeitpunkt. Wir nehmen nur den Datumsteil (nie in eine
 *    Zeitzone umrechnen), at_utc bleibt leer, es gibt nie eine erfundene Uhrzeit. „Heute“, Fenster und Countdown rechnen in Europe/Berlin.
 *  - Region DE: Filmtermine kommen je Land; eine Zeile je (Medienart, Titel, Staffel, Folge, Typ) mit Plaketten der Länder, Hauptdatum = DE sonst frühestes.
 *    Serienstart/Folgen haben keine Region (Erstausstrahlung im Herkunftsland) und werden nie mit deutschen Streaming-Starts vermischt.
 *  - Verschiebung: neues Datum ≠ gespeichertes → Status „moved“, prev_date bleibt sichtbar. Dubletten gibt es nicht (eindeutiger Schlüssel).
 *  - 18+ fest gesperrt: nur include_adult=false-Routen (Adapter), „adult“-Treffer werden verworfen und nie gespeichert, es gibt keine adult-Spalte.
 *  - Keine Personendaten: der öffentliche Feed und die Tabelle kennen keine Konten.
 * Studiert (nur Ideen, nichts kopiert): TMDB API Reference (discover, release_dates, tv/season), RFC 5545 (ganztägige Termine: DTEND exklusiv). ICS-Helfer ics_escape/ics_fold
 * aus inc/modules/calendar_ics.php werden mitbenutzt.
 */
require_once __DIR__ . '/ghostmovie_tmdb.php';
require_once __DIR__ . '/ghostmovie_cat.php';   // mv_detail_url (Detailroute aus P1b)
require_once __DIR__ . '/calendar_ics.php';

const MV_CAL_REGION = 'DE';
const MV_CAL_PAST_DAYS = 14;
const MV_CAL_FUTURE_DAYS = 180;
/** Termine werden nur gespeichert, wenn sie in diesem Rahmen liegen (vorhandene Zeilen werden immer aktualisiert, damit Verschiebungen auffallen) */
const MV_CAL_KEEP_PAST_DAYS = 30;
const MV_CAL_KEEP_FUTURE_DAYS = 400;
/** Release-Typen: 1–6 = TMDB-Typ (Film), 10 = Serienstart, 11 = Folge */
const MV_CAL_RTYPES = [1 => 'Premiere', 2 => 'Kino (begrenzt)', 3 => 'Kino', 4 => 'Digital', 5 => 'Disc', 6 => 'TV', 10 => 'Serienstart', 11 => 'Folge'];
const MV_CAL_RICON = [1 => '🎟️', 2 => '🎦', 3 => '🎬', 4 => '💻', 5 => '💿', 6 => '📡', 10 => '🆕', 11 => '📺'];
/** Filter „Termin“ (typ=…) → Release-Typen */
const MV_CAL_TYP = ['kino' => [2, 3], 'digital' => [4], 'disc' => [5], 'tv' => [6], 'premiere' => [1], 'start' => [10], 'folge' => [11]];
const MV_CAL_ART = ['alle' => 'Alle', 'filme' => 'Filme', 'serien' => 'Serien', 'anime' => 'Anime'];
const MV_CAL_MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
const MV_CAL_WDAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];

// ---------------------------------------------------------------- Datenbank (Modul-Migration v3)

// Die Migration v3 (Tabelle release_events) steht in inc/modules/ghostmovie.php (mv_migrate_v3) – nur diese Datei wird beim Öffnen des Moduls geladen.

// ---------------------------------------------------------------- Datumslogik (alles in Europe/Berlin, Tage als „JJJJ-MM-TT“)

function mv_cal_tz(): DateTimeZone { return new DateTimeZone('Europe/Berlin'); }
/** „Heute“ in Berlin (nicht UTC: um 23:30 UTC im Sommer ist es dort schon der nächste Tag) */
function mv_cal_today(?int $now = null): string { return (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(mv_cal_tz())->format('Y-m-d'); }
/** Datumsteil eines TMDB-Wertes („2026-12-24T00:00:00.000Z“ oder „2026-12-24“) – ohne Umrechnung. Unvollständig/unmöglich (2026, 2026-05, 2026-02-30) → null */
function mv_cal_parse_date($s): ?string {
    if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/', $s, $m)) return null;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 1888 || (int)$m[1] > 2200) return null;
    return $m[1] . '-' . $m[2] . '-' . $m[3];
}
/** Tage addieren (reine Kalenderrechnung in UTC um 12 Uhr: ohne Sommerzeit-Einfluss) */
function mv_cal_add_days(string $ymd, int $n): string { return (new DateTimeImmutable($ymd . ' 12:00:00', new DateTimeZone('UTC')))->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d'); }
/** Differenz in ganzen Kalendertagen (b − a) */
function mv_cal_diff(string $a, string $b): int {
    $x = new DateTimeImmutable($a . ' 00:00:00', new DateTimeZone('UTC')); $y = new DateTimeImmutable($b . ' 00:00:00', new DateTimeZone('UTC'));
    return (int)round(($y->getTimestamp() - $x->getTimestamp()) / 86400);
}
/** Abruf-Fenster [von, bis] */
function mv_cal_window(?int $now = null): array { $t = mv_cal_today($now); return [mv_cal_add_days($t, -MV_CAL_PAST_DAYS), mv_cal_add_days($t, MV_CAL_FUTURE_DAYS)]; }
function mv_cal_in_keep(string $d, string $today): bool { return $d >= mv_cal_add_days($today, -MV_CAL_KEEP_PAST_DAYS) && $d <= mv_cal_add_days($today, MV_CAL_KEEP_FUTURE_DAYS); }
/** „heute“, „morgen“, „in 5 Tagen“, „gestern“, „vor 3 Tagen“ (ganztägig: nur Tage, nie Stunden) */
function mv_cal_countdown(string $date, string $today): string {
    $d = mv_cal_diff($today, $date);
    if ($d === 0) return 'heute';
    if ($d === 1) return 'morgen';
    if ($d === -1) return 'gestern';
    return $d > 0 ? 'in ' . $d . ' Tagen' : 'vor ' . (-$d) . ' Tagen';
}
function mv_cal_fmt(string $ymd, bool $year = true): string { return substr($ymd, 8, 2) . '.' . substr($ymd, 5, 2) . '.' . ($year ? substr($ymd, 0, 4) : ''); }
function mv_cal_weekday(string $ymd): string { return MV_CAL_WDAYS[(int)(new DateTimeImmutable($ymd, new DateTimeZone('UTC')))->format('N') - 1]; }
/** Monat „JJJJ-MM“ prüfen; ungültig oder weiter als −1 … +2 Jahre entfernt → aktueller Monat */
function mv_cal_month($v, string $today): string {
    $cur = substr($today, 0, 7);
    if (!is_string($v) || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v)) return $cur;
    return ($v < substr(mv_cal_add_days($today, -366), 0, 7) || $v > substr(mv_cal_add_days($today, 800), 0, 7)) ? $cur : $v;
}
function mv_cal_month_shift(string $ym, int $n): string { return (new DateTimeImmutable($ym . '-01 12:00:00', new DateTimeZone('UTC')))->modify(($n >= 0 ? '+' : '') . $n . ' month')->format('Y-m'); }

/** Anime: Animation (Genre 16) UND (Originalsprache Japanisch ODER Herkunftsland JP) */
function mv_cal_is_anime(array $genreIds, string $lang, array $countries): bool {
    return in_array(16, $genreIds, true) && ($lang === 'ja' || in_array('JP', $countries, true));
}

// ---------------------------------------------------------------- Speichern (Dubletten, Verschiebung)

/** Text kürzen und von Steuerzeichen befreien */
function mv_cal_text($s, int $max): string { return mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string)$s) ?? ''), 0, $max); }

/**
 * Termin speichern. $e: mtype, tmdb_id, season, episode, rtype, rdate (leer/ungültig = unbekannt), rregion, regions[], title, sub, genres[], lang, country, poster, tmdb_status.
 * → 'new' | 'same' | 'moved' | 'changed' | 'skip' (18+, ungültig oder außerhalb des Rahmens)
 */
function mv_cal_upsert(array $e, ?int $now = null): string {
    $now = $now ?? time();
    if (mv_is_adult($e)) return 'skip';
    $mtype = (string)($e['mtype'] ?? ''); $id = (int)($e['tmdb_id'] ?? 0); $rt = (int)($e['rtype'] ?? 0);
    if (!in_array($mtype, MV_MEDIA_TYPES, true) || $id < 1 || !isset(MV_CAL_RTYPES[$rt])) return 'skip';
    $season = max(0, (int)($e['season'] ?? 0)); $ep = max(0, (int)($e['episode'] ?? 0));
    $date = mv_cal_parse_date($e['rdate'] ?? null) ?? '';
    $today = mv_cal_today($now);
    $db = mv_db();
    $st = $db->prepare('SELECT * FROM release_events WHERE mtype = ? AND tmdb_id = ? AND season = ? AND episode = ? AND rtype = ?');
    $st->execute([$mtype, $id, $season, $ep, $rt]);
    $old = $st->fetch(PDO::FETCH_ASSOC);
    if (!$old && $date !== '' && !mv_cal_in_keep($date, $today)) return 'skip';
    if (!$old && $date === '' && $rt >= 10) return 'skip';   // Serien ohne Datum: kein Platzhalter
    $regions = array_values(array_unique(array_filter(array_map('strval', (array)($e['regions'] ?? [])), fn($r) => preg_match('/^[A-Z]{2}$/', $r) === 1)));
    usort($regions, fn($a, $b) => (($a === MV_CAL_REGION) ? 0 : 1) <=> (($b === MV_CAL_REGION) ? 0 : 1) ?: strcmp($a, $b));
    $regions = array_slice($regions, 0, 12);
    $rregion = preg_match('/^[A-Z]{2}$/', (string)($e['rregion'] ?? '')) ? (string)$e['rregion'] : '';
    $gids = array_map('intval', (array)($e['genres'] ?? []));
    $genres = implode(',', array_slice($gids, 0, 12));
    $lang = preg_match('/^[a-z]{2,3}$/', (string)($e['lang'] ?? '')) ? (string)$e['lang'] : '';
    $country = preg_match('/^[A-Z]{2}$/', (string)($e['country'] ?? '')) ? (string)$e['country'] : '';
    $anime = mv_cal_is_anime($gids, $lang, $country !== '' ? [$country] : []) ? 1 : 0;
    $poster = preg_match('#^/[A-Za-z0-9._-]{1,80}$#', (string)($e['poster'] ?? '')) ? (string)$e['poster'] : '';
    $title = mv_cal_text($e['title'] ?? '', 200); $sub = mv_cal_text($e['sub'] ?? '', 200);
    if ($title === '') return 'skip';
    $released = (string)($e['tmdb_status'] ?? '') === 'Released';
    $meta = [implode(',', $regions), $rregion, $title, $sub, $genres, $lang, $country, $anime, $poster];
    if (!$old) {
        $status = $date === '' ? 'unknown' : (($released || ($date <= $today && $rt >= 10)) ? 'confirmed' : 'announced');
        $db->prepare('INSERT INTO release_events (mtype, tmdb_id, season, episode, rtype, rdate, prev_date, status, all_day, at_utc, regions, rregion, title, sub, genres, lang, country, is_anime, poster, first_seen, updated, last_seen, moved_at)
            VALUES (?, ?, ?, ?, ?, ?, \'\', ?, 1, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)')
            ->execute(array_merge([$mtype, $id, $season, $ep, $rt, $date, $status], $meta, [$now, $now, $now]));
        return 'new';
    }
    $oldDate = (string)$old['rdate']; $prev = (string)$old['prev_date']; $status = (string)$old['status']; $movedAt = (int)$old['moved_at']; $res = 'same';
    if ($date !== $oldDate) {
        if ($oldDate === '') { $status = $released ? 'confirmed' : 'announced'; $prev = ''; $res = 'changed'; }                    // Termin erstmals bekannt
        elseif ($date === '') { $status = 'unknown'; $prev = $oldDate; $movedAt = $now; $res = 'moved'; }                          // Termin fällt weg
        else { $status = 'moved'; $prev = $oldDate; $movedAt = $now; $res = 'moved'; }
    } elseif ($status === 'announced' && $released) { $status = 'confirmed'; $res = 'changed'; }
    $cur = [(string)$old['regions'], (string)$old['rregion'], (string)$old['title'], (string)$old['sub'], (string)$old['genres'], (string)$old['lang'], (string)$old['country'], (int)$old['is_anime'], (string)$old['poster']];
    if ($res === 'same' && $cur != $meta) $res = 'changed';
    $db->prepare('UPDATE release_events SET rdate = ?, prev_date = ?, status = ?, moved_at = ?, regions = ?, rregion = ?, title = ?, sub = ?, genres = ?, lang = ?, country = ?, is_anime = ?, poster = ?, updated = ?, last_seen = ? WHERE id = ?')
        ->execute(array_merge([$date, $prev, $status, $movedAt], $meta, [$res === 'same' ? (int)$old['updated'] : $now, $now, (int)$old['id']]));
    return $res;
}

/** Angezeigter Status: bestätigt, sobald der Tag erreicht ist (außer verschoben/unbekannt) */
function mv_cal_eff_status(array $r, string $today): string {
    if ($r['status'] === 'announced' && $r['rdate'] !== '' && $r['rdate'] <= $today) return 'confirmed';
    return (string)$r['status'];
}

/** Alte Zeilen entfernen: Termine älter als 30 Tage, nicht mehr gesehen seit 150 Tagen (TMDB-Grenze), Termine ohne Datum seit 30 Tagen → Anzahl */
function mv_cal_prune(?int $now = null): int {
    $now = $now ?? time(); $today = mv_cal_today($now); $n = 0;
    $db = mv_db();
    $st = $db->prepare("DELETE FROM release_events WHERE rdate <> '' AND rdate < ?"); $st->execute([mv_cal_add_days($today, -MV_CAL_KEEP_PAST_DAYS)]); $n += $st->rowCount();
    $st = $db->prepare('DELETE FROM release_events WHERE last_seen < ?'); $st->execute([$now - MV_HARD_MAX_SECONDS]); $n += $st->rowCount();
    $st = $db->prepare("DELETE FROM release_events WHERE rdate = '' AND last_seen < ?"); $st->execute([$now - 30 * 86400]); $n += $st->rowCount();
    return $n;
}
/** „Alles von TMDB löschen“ (Beendigung der Lizenz): auch der Kalender */
function mv_cal_clear(): int { $st = mv_db()->prepare('DELETE FROM release_events'); $st->execute([]); return $st->rowCount(); }

// ---------------------------------------------------------------- Übernehmen aus TMDB-Antworten

/** Film-Detail (mit release_dates) → Termine. → Anzahl gespeicherter/aktualisierter Zeilen */
function mv_cal_ingest_movie(array $d, ?int $now = null): int {
    $now = $now ?? time();
    if (mv_is_adult($d)) return 0;
    $id = (int)($d['id'] ?? 0); if ($id < 1) return 0;
    $genres = array_map(fn($g) => (int)($g['id'] ?? 0), array_filter((array)($d['genres'] ?? []), 'is_array'));
    $base = ['mtype' => 'movie', 'tmdb_id' => $id, 'title' => (string)($d['title'] ?? $d['original_title'] ?? ''), 'genres' => $genres, 'lang' => (string)($d['original_language'] ?? ''),
        'poster' => (string)($d['poster_path'] ?? ''), 'tmdb_status' => (string)($d['status'] ?? '')];
    $byType = [];   // Typ → Land → frühestes Datum
    foreach ((array)($d['release_dates']['results'] ?? []) as $c) {
        if (!is_array($c) || !preg_match('/^[A-Z]{2}$/', (string)($c['iso_3166_1'] ?? ''))) continue;
        foreach ((array)($c['release_dates'] ?? []) as $r) {
            if (!is_array($r)) continue;
            $t = (int)($r['type'] ?? 0); $dt = mv_cal_parse_date($r['release_date'] ?? null);
            if ($t < 1 || $t > 6 || $dt === null) continue;
            $cc = (string)$c['iso_3166_1'];
            if (!isset($byType[$t][$cc]) || $dt < $byType[$t][$cc]) $byType[$t][$cc] = $dt;
        }
    }
    $n = 0;
    foreach ($byType as $t => $perRegion) {
        $min = min($perRegion);
        $main = isset($perRegion[MV_CAL_REGION]) ? MV_CAL_REGION : (string)array_key_first(array_filter($perRegion, fn($x) => $x === $min));
        if (mv_cal_upsert($base + ['season' => 0, 'episode' => 0, 'rtype' => $t, 'rdate' => $perRegion[$main], 'rregion' => $main, 'regions' => array_keys($perRegion)], $now) !== 'skip') $n++;
    }
    if (!$byType) {   // keine Typ-Termine: Hauptdatum (Kino, ohne Land) oder „ohne Termin“
        $dt = mv_cal_parse_date($d['release_date'] ?? null);
        $planned = in_array((string)($d['status'] ?? ''), ['Rumored', 'Planned', 'In Production', 'Post Production'], true);
        if (($dt !== null || $planned) && mv_cal_upsert($base + ['season' => 0, 'episode' => 0, 'rtype' => 3, 'rdate' => $dt ?? '', 'rregion' => '', 'regions' => []], $now) !== 'skip') $n++;
    }
    return $n;
}
/** Serien-Detail → Serienstart + Folgen (nächste/letzte Folge); $season = Antwort von tv/{id}/season/{n} (optional) */
function mv_cal_ingest_tv(array $d, ?array $season = null, ?int $now = null): int {
    $now = $now ?? time();
    if (mv_is_adult($d)) return 0;
    $id = (int)($d['id'] ?? 0); if ($id < 1) return 0;
    $genres = array_map(fn($g) => (int)($g['id'] ?? 0), array_filter((array)($d['genres'] ?? []), 'is_array'));
    $country = (string)(((array)($d['origin_country'] ?? []))[0] ?? '');
    $name = (string)($d['name'] ?? $d['original_name'] ?? '');
    $base = ['mtype' => 'tv', 'tmdb_id' => $id, 'title' => $name, 'genres' => $genres, 'lang' => (string)($d['original_language'] ?? ''), 'country' => $country,
        'poster' => (string)($d['poster_path'] ?? ''), 'regions' => [], 'rregion' => $country];
    $n = 0;
    $start = mv_cal_parse_date($d['first_air_date'] ?? null);
    if ($start !== null && mv_cal_upsert($base + ['season' => 0, 'episode' => 0, 'rtype' => 10, 'rdate' => $start, 'sub' => 'Erstausstrahlung' . ($country !== '' ? ' (' . $country . ')' : '')], $now) !== 'skip') $n++;
    $eps = [];
    foreach (['next_episode_to_air', 'last_episode_to_air'] as $k) if (is_array($d[$k] ?? null)) $eps[] = $d[$k];
    foreach ((array)($season['episodes'] ?? []) as $x) if (is_array($x)) $eps[] = $x;
    foreach ($eps as $x) {
        $s = (int)($x['season_number'] ?? 0); $en = (int)($x['episode_number'] ?? 0); $dt = mv_cal_parse_date($x['air_date'] ?? null);
        if ($s < 1 || $en < 1 || $dt === null) continue;
        if ($s === 1 && $en === 1 && $start !== null) continue;   // Folge 1 der ersten Staffel = Serienstart (steht schon da)
        $sub = sprintf('S%02dE%02d', $s, $en) . ((string)($x['name'] ?? '') !== '' ? ' · ' . mv_cal_text($x['name'], 120) : '');
        if (mv_cal_upsert($base + ['season' => $s, 'episode' => $en, 'rtype' => 11, 'rdate' => $dt, 'sub' => $sub], $now) !== 'skip') $n++;
    }
    return $n;
}

// ---------------------------------------------------------------- Abgleich (Läufe: schnell / fenster)

/** Serien auf Merklisten (P1d): Kennungen laufender/geplanter Serien – nur Nummern, nie Konten; höchstens 200, die am häufigsten gemerkten zuerst */
function mv_cal_extra_tv_ids(): array {
    try {
        $st = mv_db()->query("SELECT tmdb_id FROM watchlist WHERE mtype = 'tv' AND status IN ('planned', 'watching', 'paused') GROUP BY tmdb_id ORDER BY COUNT(*) DESC, tmdb_id LIMIT 200");
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return []; }   // Tabelle fehlt (noch nicht migriert)
}

/**
 * Lauf. Art: 'schnell' (stündlich: bald im Kino, laufende Serien) oder 'fenster' (täglich: Fenster −14 … +180 Tage über discover, Nachprüfung alter Zeilen).
 * Optionen: now, pages (Seiten je Liste, Standard 10 bzw. 3), max_details (Obergrenze der Detail-Abrufe).
 * → ['ok' => bool, 'items' => Zeilen, 'req' => Anzahl Abrufe, 'note' => Text]. Bricht bei 429/nicht eingerichtet ab; schreibt ins Lauf-Protokoll.
 */
function mv_cal_run(string $mode, array $o = []): array {
    $now = (int)($o['now'] ?? time());
    $full = $mode === 'fenster';
    $pages = max(1, min(20, (int)($o['pages'] ?? ($full ? 10 : 3))));
    $maxDetails = (int)($o['max_details'] ?? ($full ? 150 : 40));
    $job = mv_job_start('cal-' . ($full ? 'fenster' : 'schnell'), $now);
    $req = 0; $items = 0; $errors = 0; $abort = '';
    $get = function (string $route, array $ids, array $params) use ($now, &$req, &$errors, &$abort): ?array {
        if ($abort !== '') return null;
        $r = mv_tmdb_get($route, $ids, $params, ['now' => $now]);
        if (!$r['cached']) $req++;
        if ($r['ok']) return $r['data'];
        if (in_array($r['code'], [429, 503, 401, 403], true)) $abort = $r['error'] !== '' ? $r['error'] : 'Abbruch (HTTP ' . $r['code'] . ')';
        elseif ($r['code'] !== 404) $errors++;
        return null;
    };
    $movies = []; $tvs = [];
    $lang = 'de-DE';
    $collect = function (?array $data, string $kind) use (&$movies, &$tvs): int {
        if (!$data) return 0;
        foreach ((array)($data['results'] ?? []) as $x) {
            if (!is_array($x) || mv_is_adult($x) || (int)($x['id'] ?? 0) < 1) continue;
            if ($kind === 'movie') $movies[(int)$x['id']] = true; else $tvs[(int)$x['id']] = true;
        }
        return (int)($data['total_pages'] ?? 1);
    };
    if ($full) {
        [$from, $to] = mv_cal_window($now);
        foreach (['2|3', '4', '5', '6'] as $grp) {
            for ($p = 1; $p <= $pages; $p++) {
                $tp = $collect($get('discover.movie', [], ['language' => $lang, 'region' => MV_CAL_REGION, 'with_release_type' => $grp, 'release_date.gte' => $from, 'release_date.lte' => $to, 'sort_by' => 'popularity.desc', 'page' => $p]), 'movie');
                if ($p >= $tp || $abort !== '') break;
            }
        }
        foreach (['air_date', 'first_air_date'] as $f) {
            for ($p = 1; $p <= $pages; $p++) {
                $tp = $collect($get('discover.tv', [], ['language' => $lang, $f . '.gte' => $from, $f . '.lte' => $to, 'sort_by' => 'popularity.desc', 'page' => $p]), 'tv');
                if ($p >= $tp || $abort !== '') break;
            }
        }
    } else {
        foreach (['movie.upcoming', 'movie.now_playing'] as $rt) for ($p = 1; $p <= $pages; $p++) { $tp = $collect($get($rt, [], ['language' => $lang, 'region' => MV_CAL_REGION, 'page' => $p]), 'movie'); if ($p >= $tp || $abort !== '') break; }
        foreach (['tv.on_the_air', 'tv.airing_today'] as $rt) for ($p = 1; $p <= $pages; $p++) { $tp = $collect($get($rt, [], ['language' => $lang, 'page' => $p]), 'tv'); if ($p >= $tp || $abort !== '') break; }
    }
    foreach (mv_cal_extra_tv_ids() as $x) if ((int)$x > 0) $tvs[(int)$x] = true;
    // Nachprüfung: Titel mit künftigem Termin, die länger nicht gesehen wurden (so fallen Verschiebungen aus dem Fenster auf)
    if ($full && $abort === '') {
        $st = mv_db()->prepare('SELECT mtype, tmdb_id FROM release_events WHERE rdate >= ? AND last_seen < ? GROUP BY mtype, tmdb_id ORDER BY MIN(last_seen) LIMIT 25');
        $st->execute([mv_cal_today($now), $now - 2 * 86400]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { if ($r['mtype'] === 'movie') $movies[(int)$r['tmdb_id']] = true; else $tvs[(int)$r['tmdb_id']] = true; }
    }
    $done = 0;
    foreach (array_keys($movies) as $id) {
        if ($done >= $maxDetails || $abort !== '') break;
        $done++;
        $d = $get('movie.detail', ['id' => $id], ['language' => $lang, 'append_to_response' => 'release_dates']);
        if ($d) $items += mv_cal_ingest_movie($d, $now);
    }
    foreach (array_keys($tvs) as $id) {
        if ($done >= $maxDetails || $abort !== '') break;
        $done++;
        $d = $get('tv.detail', ['id' => $id], ['language' => $lang]);
        if (!$d) continue;
        $sn = null;
        $nx = $d['next_episode_to_air']['season_number'] ?? null;
        if (is_int($nx) && $nx >= 1 && $nx <= 99) $sn = $get('tv.season', ['id' => $id, 'season' => $nx], ['language' => $lang]);
        $items += mv_cal_ingest_tv($d, $sn, $now);
    }
    $note = $abort !== '' ? 'Abbruch: ' . $abort : (($errors ? $errors . ' Fehler, ' : '') . count($movies) . ' Filme, ' . count($tvs) . ' Serien, ' . $req . ' Abrufe');
    mv_job_end($job, $abort !== '' ? 'abbruch' : ($errors ? 'teils' : 'ok'), $items, $note, $now);
    return ['ok' => $abort === '', 'items' => $items, 'req' => $req, 'note' => $note];
}
/** Zeitpunkt des letzten erfolgreichen Kalender-Laufs (0 = nie) */
function mv_cal_last_run(): int {
    $st = mv_db()->prepare("SELECT MAX(finished) FROM sync_jobs WHERE kind LIKE 'cal-%' AND status IN ('ok', 'teils')");
    $st->execute([]);
    return (int)$st->fetchColumn();
}

// ---------------------------------------------------------------- Lesen und Filtern

/** Filter prüfen (alles aus der Anfrage): art, typ, land, a (Ansicht), m (Monat) → bereinigte Werte */
function mv_cal_filters(array $q, ?int $now = null): array {
    $today = mv_cal_today($now);
    $art = isset($q['art']) && is_string($q['art']) && isset(MV_CAL_ART[$q['art']]) ? $q['art'] : 'alle';
    $typ = isset($q['typ']) && is_string($q['typ']) && isset(MV_CAL_TYP[$q['typ']]) ? $q['typ'] : '';
    $land = ($q['land'] ?? '') === 'alle' ? 'alle' : 'de';
    $ansicht = ($q['a'] ?? '') === 'kommend' ? 'kommend' : 'monat';
    return ['art' => $art, 'typ' => $typ, 'land' => $land, 'a' => $ansicht, 'm' => mv_cal_month($q['m'] ?? null, $today)];
}
/** Termine zwischen zwei Tagen (einschließlich), sortiert */
function mv_cal_events(array $f, string $from, string $to, int $limit = 1500): array {
    $w = ["rdate <> ''", 'rdate >= ?', 'rdate <= ?']; $args = [$from, $to];
    mv_cal_where($f, $w, $args);
    $st = mv_db()->prepare('SELECT * FROM release_events WHERE ' . implode(' AND ', $w) . ' ORDER BY rdate, rtype, title LIMIT ' . max(1, min(3000, $limit)));
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** „Ohne Termin“-Liste (nie im Raster) */
function mv_cal_unknown(array $f, int $limit = 30): array {
    $w = ["rdate = ''"]; $args = [];
    mv_cal_where($f, $w, $args);
    $st = mv_db()->prepare('SELECT * FROM release_events WHERE ' . implode(' AND ', $w) . ' ORDER BY title LIMIT ' . max(1, min(200, $limit)));
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function mv_cal_where(array $f, array &$w, array &$args): void {
    $art = $f['art'] ?? 'alle';
    if ($art === 'filme') $w[] = "mtype = 'movie'";
    elseif ($art === 'serien') $w[] = "mtype = 'tv'";
    elseif ($art === 'anime') $w[] = 'is_anime = 1';
    if (!empty($f['typ']) && isset(MV_CAL_TYP[$f['typ']])) $w[] = 'rtype IN (' . implode(',', array_map('intval', MV_CAL_TYP[$f['typ']])) . ')';
    if (($f['land'] ?? 'de') !== 'alle') { $w[] = "(rtype >= 10 OR regions = '' OR ('," . "' || regions || ',') LIKE ?)"; $args[] = '%,' . MV_CAL_REGION . ',%'; }
}

// ---------------------------------------------------------------- ICS (öffentlich, ganztägig, ohne Personenbezug)

function mv_cal_ics_text(string $s): string { return ics_escape(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $s) ?? '')); }
/** Feed „Neu im Kino/Streaming“: heute −7 … +180 Tage, höchstens 600 Termine, nur ganztägig (VALUE=DATE, DTEND = Folgetag), stabile UID */
function mv_cal_ics(array $f, ?int $now = null): string {
    $now = $now ?? time(); $today = mv_cal_today($now);
    $rows = mv_cal_events($f, mv_cal_add_days($today, -7), mv_cal_add_days($today, MV_CAL_FUTURE_DAYS), 600);
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//GhostNode//GhostMovie//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
        'X-WR-CALNAME:GhostMovie – Neu im Kino und Streaming', 'X-WR-TIMEZONE:Europe/Berlin', 'X-WR-CALDESC:Ganztägige Termine (Region Deutschland). Daten: TMDB – nicht von TMDB unterstützt oder zertifiziert.'];
    foreach ($rows as $r) {
        $uid = 'mv-' . $r['mtype'] . '-' . (int)$r['tmdb_id'] . '-' . (int)$r['season'] . '-' . (int)$r['episode'] . '-' . (int)$r['rtype'] . '-' . ((string)$r['rregion'] !== '' ? $r['rregion'] : 'xx') . '@ghost-node';
        $label = MV_CAL_RTYPES[(int)$r['rtype']] ?? '';
        $desc = $label . ((string)$r['sub'] !== '' ? ' – ' . $r['sub'] : '') . (((string)$r['prev_date'] !== '' && $r['status'] === 'moved') ? ' (verschoben von ' . mv_cal_fmt((string)$r['prev_date']) . ')' : '');
        $st = mv_cal_eff_status($r, $today);
        $stamp = gmdate('Ymd\THis\Z', max((int)$r['updated'], 1));
        $lines[] = 'BEGIN:VEVENT';
        $lines[] = 'UID:' . $uid;
        $lines[] = 'DTSTAMP:' . $stamp;
        $lines[] = 'LAST-MODIFIED:' . $stamp;
        $lines[] = 'DTSTART;VALUE=DATE:' . str_replace('-', '', (string)$r['rdate']);
        $lines[] = 'DTEND;VALUE=DATE:' . str_replace('-', '', mv_cal_add_days((string)$r['rdate'], 1));
        $lines[] = 'SUMMARY:' . mv_cal_ics_text(((int)$r['rtype'] >= 10 ? '' : $label . ': ') . $r['title'] . ((int)$r['rtype'] === 11 ? ' ' . $r['sub'] : ''));
        $lines[] = 'DESCRIPTION:' . mv_cal_ics_text($desc);
        $lines[] = 'TRANSP:TRANSPARENT';
        $lines[] = 'STATUS:' . ($st === 'confirmed' ? 'CONFIRMED' : 'TENTATIVE');
        $lines[] = 'CATEGORIES:' . ics_escape(((int)$r['is_anime'] ? 'Anime' : ($r['mtype'] === 'movie' ? 'Film' : 'Serie')) . ',' . $label);
        $lines[] = 'END:VEVENT';
    }
    $lines[] = 'END:VCALENDAR';
    return implode("\r\n", array_map('ics_fold', $lines)) . "\r\n";
}

// ---------------------------------------------------------------- Ansicht

function mv_cal_url(array $f, array $over = []): string {
    $q = array_merge($f, $over); $o = ['v' => 'kalender'];
    if (($q['art'] ?? 'alle') !== 'alle') $o['art'] = $q['art'];
    if (!empty($q['typ'])) $o['typ'] = $q['typ'];
    if (($q['land'] ?? 'de') === 'alle') $o['land'] = 'alle';
    if (($q['a'] ?? 'monat') === 'kommend') $o['a'] = 'kommend';
    elseif (!empty($q['m'])) $o['m'] = $q['m'];
    return 'ghostmovie.php?' . http_build_query($o, '', '&', PHP_QUERY_RFC3986);
}
function mv_cal_feed_url(array $f): string {
    $o = ['feed' => 'ics'];
    if (($f['art'] ?? 'alle') !== 'alle') $o['art'] = $f['art'];
    if (!empty($f['typ'])) $o['typ'] = $f['typ'];
    if (($f['land'] ?? 'de') === 'alle') $o['land'] = 'alle';
    return 'ghostmovie.php?' . http_build_query($o, '', '&', PHP_QUERY_RFC3986);
}
function mv_cal_ev_html(array $r, string $today, bool $inDay = false): string {
    $rt = (int)$r['rtype']; $st = mv_cal_eff_status($r, $today);
    $h = '<li class="mv-ev"><span class="mv-ev-t"><span aria-hidden="true">' . (MV_CAL_RICON[$rt] ?? '') . '</span> ' . e(MV_CAL_RTYPES[$rt] ?? '') . '</span> '
        . '<b class="mv-ev-n"><a class="mv-ev-a" href="' . e(mv_detail_url((string)$r['mtype'], (int)$r['tmdb_id'])) . '">' . e($r['title']) . '</a></b>' . ((string)$r['sub'] !== '' ? ' <span class="mv-ev-s">' . e($r['sub']) . '</span>' : '');
    if ((int)$r['is_anime']) $h .= ' <span class="mv-badge mv-b-anime">🌸 Anime</span>';
    foreach (array_filter(explode(',', (string)$r['regions'])) as $c) $h .= ' <span class="mv-badge" data-no-i18n>' . e($c) . '</span>';
    if ($st === 'moved' && (string)$r['prev_date'] !== '') $h .= ' <span class="mv-badge mv-b-moved">↪ verschoben von ' . e(mv_cal_fmt((string)$r['prev_date'], false)) . '</span>';
    elseif ($st === 'confirmed') $h .= ' <span class="mv-badge mv-b-ok">✓ bestätigt</span>';
    elseif ($st === 'announced') $h .= ' <span class="mv-badge">vorläufig</span>';
    if (!$inDay && (string)$r['rdate'] !== '') $h .= ' <span class="mv-ev-c">' . e(mv_cal_countdown((string)$r['rdate'], $today)) . '</span>';
    return $h . '</li>';
}
function mv_cal_list_html(array $rows, string $today, bool $countdown = false): string {
    if (!$rows) return '<p class="cm-empty">Keine Termine für diese Auswahl.</p>';
    $by = []; foreach ($rows as $r) $by[$r['rdate']][] = $r;
    $h = '';
    foreach ($by as $day => $list) {
        $h .= '<h3 class="mv-dh" id="d-' . e($day) . '">' . e(mv_cal_weekday($day) . ', ' . mv_cal_fmt($day)) . ($countdown ? ' <span class="mv-ev-c">' . e(mv_cal_countdown($day, $today)) . '</span>' : ($day === $today ? ' <span class="mv-badge mv-b-ok">heute</span>' : '')) . '</h3><ul class="mv-evl">';
        foreach ($list as $r) $h .= mv_cal_ev_html($r, $today, true);
        $h .= '</ul>';
    }
    return $h;
}
/** Gesamte Kalenderansicht (Karten) → HTML. Serverseitig, ohne Pflicht-JavaScript. */
function mv_cal_view_html(array $q, ?int $now = null): string {
    $now = $now ?? time(); $today = mv_cal_today($now);
    $f = mv_cal_filters($q, $now);
    $last = mv_cal_last_run();
    $out = '<section class="cm-card sz-xl"><div class="cm-eyebrow">Release-Kalender</div><h1>' . gn_img('m-kalender', 32) . ' Kalender</h1>'
        . '<p class="cm-lead">Kino, Digital, Serienstarts und neue Folgen – Termine ohne Uhrzeit, Region Deutschland.</p>';
    $out .= '<form class="mv-cfilter" method="get" action="ghostmovie.php"><input type="hidden" name="v" value="kalender">'
        . '<label>Art <select name="art">';
    foreach (MV_CAL_ART as $k => $n) $out .= '<option value="' . e($k) . '"' . ($k === $f['art'] ? ' selected' : '') . '>' . e($n) . '</option>';
    $out .= '</select></label> <label>Termin <select name="typ"><option value="">Alle Termine</option>';
    foreach (MV_CAL_TYP as $k => $ts) $out .= '<option value="' . e($k) . '"' . ($k === $f['typ'] ? ' selected' : '') . '>' . e(implode(' / ', array_map(fn($t) => MV_CAL_RTYPES[$t], $ts))) . '</option>';
    $out .= '</select></label> <label>Land <select name="land"><option value="de"' . ($f['land'] === 'de' ? ' selected' : '') . '>Deutschland</option><option value="alle"' . ($f['land'] === 'alle' ? ' selected' : '') . '>Alle Länder</option></select></label> '
        . '<label>Ansicht <select name="a"><option value="monat"' . ($f['a'] === 'monat' ? ' selected' : '') . '>Monat</option><option value="kommend"' . ($f['a'] === 'kommend' ? ' selected' : '') . '>Kommende Releases</option></select></label>'
        . ($f['a'] === 'monat' ? '<input type="hidden" name="m" value="' . e($f['m']) . '">' : '') . ' <button type="submit" class="btn">Filtern</button></form>';
    $out .= '<p class="mv-cnote">' . ($last > 0 ? 'Stand: ' . e((new DateTimeImmutable('@' . $last))->setTimezone(mv_cal_tz())->format('d.m.Y H:i')) . ' Uhr · ' : 'Noch kein Abgleich gelaufen · ')
        . 'Digital heißt: erhältlich zum Kaufen, Leihen oder Streamen – kein Abo-Start. Serienstarts und Folgen gelten für das Herkunftsland.</p></section>';
    if ($f['a'] === 'kommend') {
        $rows = mv_cal_events($f, $today, mv_cal_add_days($today, 60), 400);
        $out .= '<section class="cm-card sz-xl"><h2>Kommende Releases</h2>' . mv_cal_list_html($rows, $today, true) . '</section>';
    } else {
        $ym = $f['m']; $y = (int)substr($ym, 0, 4); $m = (int)substr($ym, 5, 2);
        $first = $ym . '-01'; $days = (int)(new DateTimeImmutable($first, new DateTimeZone('UTC')))->format('t'); $lastDay = $ym . '-' . sprintf('%02d', $days);
        $rows = mv_cal_events($f, $first, $lastDay, 1500);
        $by = []; foreach ($rows as $r) $by[$r['rdate']][] = $r;
        $out .= '<section class="cm-card sz-xl"><div class="mv-monthnav"><a class="btn" href="' . e(mv_cal_url($f, ['m' => mv_cal_month_shift($ym, -1)])) . '" rel="prev" aria-label="Vorheriger Monat">‹</a>'
            . '<h2 id="mvMonth">' . e(MV_CAL_MONTHS[$m - 1] . ' ' . $y) . '</h2>'
            . '<a class="btn" href="' . e(mv_cal_url($f, ['m' => mv_cal_month_shift($ym, 1)])) . '" rel="next" aria-label="Nächster Monat">›</a>'
            . '<a class="btn" href="' . e(mv_cal_url($f, ['m' => substr($today, 0, 7)])) . '">Heute</a></div>';
        $lead = (int)(new DateTimeImmutable($first, new DateTimeZone('UTC')))->format('N') - 1;
        $out .= '<table class="mv-cgrid" aria-labelledby="mvMonth"><thead><tr>';
        foreach (MV_CAL_WDAYS as $wd) $out .= '<th scope="col"><abbr title="' . e($wd) . '">' . e(mb_substr($wd, 0, 2)) . '</abbr></th>';
        $out .= '</tr></thead><tbody><tr>';
        for ($i = 0; $i < $lead; $i++) $out .= '<td class="mv-empty"></td>';
        for ($d = 1; $d <= $days; $d++) {
            $day = $ym . '-' . sprintf('%02d', $d);
            if (($lead + $d - 1) % 7 === 0 && $d > 1) $out .= '</tr><tr>';
            $ev = $by[$day] ?? [];
            $out .= '<td class="mv-day' . ($day === $today ? ' mv-today' : '') . ($ev ? ' mv-has' : '') . '"' . ($day === $today ? ' aria-current="date"' : '') . '><span class="mv-dn">' . $d . '</span>';
            foreach (array_slice($ev, 0, 3) as $r) $out .= '<span class="mv-chip" title="' . e((MV_CAL_RTYPES[(int)$r['rtype']] ?? '') . ': ' . $r['title']) . '"><span aria-hidden="true">' . (MV_CAL_RICON[(int)$r['rtype']] ?? '') . '</span> ' . e($r['title']) . '</span>';   // Raster nur zum Überblick; die Titel-Links stehen in der Liste darunter (große Trefferfläche)
            if (count($ev) > 3) $out .= '<a class="mv-cmore" href="#d-' . e($day) . '">+' . (count($ev) - 3) . ' weitere</a>';
            $out .= '</td>';
        }
        $tail = (7 - ($lead + $days) % 7) % 7;
        for ($i = 0; $i < $tail; $i++) $out .= '<td class="mv-empty"></td>';
        $out .= '</tr></tbody></table></section>';
        $out .= '<section class="cm-card sz-xl"><h2>Termine in diesem Monat</h2>' . mv_cal_list_html($rows, $today) . '</section>';
    }
    $un = mv_cal_unknown($f, 30);
    if ($un) {
        $out .= '<section class="cm-card sz-xl"><h2>Ohne Termin</h2><p class="mv-cnote">Angekündigt, aber noch ohne Datum.</p><ul class="mv-evl">';
        foreach ($un as $r) $out .= mv_cal_ev_html($r, $today, true);
        $out .= '</ul></section>';
    }
    $out .= '<section class="cm-card sz-xl"><h2>Kalender abonnieren</h2><p>Öffentlicher Feed ohne Konto und ohne Personenbezug – ganztägige Termine für Kalender-Apps.</p>'
        . '<p><a class="btn" href="' . e(mv_cal_feed_url($f)) . '" data-no-i18n>ICS-Feed (.ics)</a></p></section>';
    return $out;
}
