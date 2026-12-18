<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – TMDB-Adapter (nur lesend). Eigener schlanker Client auf net_fetch (SSRF-Schutz, feste Adresse, keine Weiterleitungen).
 *
 *  - NUR GET und NUR Routen aus der festen Erlaubnisliste MV_ROUTES; Kennungen sind Zahlen, Parameter kommen aus einer je Route erlaubten Liste mit
 *    Wert-Prüfung. Freie Pfade, „api_key“, „include_adult“ oder fremde Parameter werden abgelehnt (MvRule) – so kann nichts eingeschleust werden.
 *  - include_adult=false steht IMMER an jeder Such-/Discover-Anfrage (die Funktion hängt es selbst an; der Aufrufer kann es nicht setzen). Zusätzlich
 *    werden Treffer mit „adult“ vor dem Speichern und vor der Ausgabe verworfen (Plan §5: 18+ bleibt in P1 fest gesperrt).
 *  - Medienart (movie/tv) steht in jeder Detail-Route und im Zwischenspeicher-Schlüssel – 353486 (Film) ist nie 353486 (Serie).
 *  - Zwischenspeicher mit Gültigkeit (TTL), „veraltet noch lieferbar“ (Stale) und harter Obergrenze von 150 Tagen (TMDB: höchstens 6 Monate).
 *  - Schlüssel (API Read Access Token) NUR aus /etc/ghostnode/tmdb.env (strenge Leseprüfung nach dem Muster der anderen Zugangsdateien in /etc/ghostnode): regulär, kein Symlink, nicht für Andere
 *    lesbar, nicht für die Gruppe schreibbar, Format TMDB_READ_TOKEN='…'. Der Wert steht nie in HTML, Protokollen, Fehlertexten, Audit oder argv.
 * Studiert (nur Ideen, nichts kopiert): TMDB API Reference (Routen, Parameter, append_to_response, Rate-Limiting-Hinweise), Stand 2026-12-18.
 */
require_once __DIR__ . '/ghostmovie.php';

/** Regelverstoß (falsche Route/Parameter) – ein Programmfehler oder Einschleusungsversuch, nie ein Netzfehler */
class MvRule extends InvalidArgumentException {}

const MV_TMDB_HOST = 'api.themoviedb.org';
const MV_TMDB_BASE = 'https://api.themoviedb.org/3';
const MV_TMDB_MAX_BYTES = 4 * 1024 * 1024;
const MV_DAY = 86400;

/** append_to_response: nur diese Bausteine (Film bzw. Serie) */
const MV_APPEND = ['credits', 'aggregate_credits', 'images', 'videos', 'release_dates', 'content_ratings', 'watch/providers', 'recommendations', 'external_ids', 'keywords'];
const MV_SORT_BY = ['popularity.desc', 'popularity.asc', 'primary_release_date.desc', 'primary_release_date.asc', 'first_air_date.desc', 'first_air_date.asc',
    'vote_average.desc', 'vote_average.asc', 'vote_count.desc', 'original_title.asc'];
const MV_MONETIZATION = ['flatrate', 'free', 'ads', 'rent', 'buy'];

/**
 * Erlaubnisliste: Schlüssel => [Pfad, erlaubte Parameter, Medienart ('' = beides), Art, Gültigkeit (s), Stale bis (s), adult-Filter (hängt include_adult=false an)]
 * Zeiten nach Plan §2.4 (alle kleiner als 6 Monate; die harte Grenze 150 Tage gilt zusätzlich).
 */
const MV_ROUTES = [
    'authentication'         => ['/authentication', [], '', 'auth', 0, 0, false],
    'configuration'          => ['/configuration', [], '', 'config', 7 * MV_DAY, 30 * MV_DAY, false],
    'genre.movie'            => ['/genre/movie/list', ['language'], 'movie', 'genre', 30 * MV_DAY, 90 * MV_DAY, false],
    'genre.tv'               => ['/genre/tv/list', ['language'], 'tv', 'genre', 30 * MV_DAY, 90 * MV_DAY, false],
    'search.multi'           => ['/search/multi', ['query', 'language', 'page', 'region'], '', 'search', 3600, 0, true],
    'search.movie'           => ['/search/movie', ['query', 'language', 'page', 'region', 'year', 'primary_release_year'], 'movie', 'search', 3600, 0, true],
    'search.tv'              => ['/search/tv', ['query', 'language', 'page', 'first_air_date_year'], 'tv', 'search', 3600, 0, true],
    'discover.movie'         => ['/discover/movie', ['language', 'page', 'region', 'sort_by', 'primary_release_date.gte', 'primary_release_date.lte', 'release_date.gte', 'release_date.lte',
                                    'with_release_type', 'with_genres', 'with_original_language', 'with_watch_providers', 'watch_region', 'with_watch_monetization_types'], 'movie', 'discover', 6 * 3600, 3 * MV_DAY, true],
    'discover.tv'            => ['/discover/tv', ['language', 'page', 'sort_by', 'air_date.gte', 'air_date.lte', 'first_air_date.gte', 'first_air_date.lte',
                                    'with_genres', 'with_original_language', 'with_watch_providers', 'watch_region', 'with_watch_monetization_types'], 'tv', 'discover', 6 * 3600, 3 * MV_DAY, true],
    'trending.all.day'       => ['/trending/all/day', ['language', 'page'], '', 'trending', 3 * 3600, 2 * MV_DAY, true],
    'trending.all.week'      => ['/trending/all/week', ['language', 'page'], '', 'trending', 3 * 3600, 2 * MV_DAY, true],
    'movie.detail'           => ['/movie/{id}', ['language', 'append_to_response', 'include_image_language'], 'movie', 'detail', MV_DAY, 14 * MV_DAY, false],
    'tv.detail'              => ['/tv/{id}', ['language', 'append_to_response', 'include_image_language'], 'tv', 'detail', MV_DAY, 14 * MV_DAY, false],
    'tv.season'              => ['/tv/{id}/season/{season}', ['language', 'append_to_response'], 'tv', 'season', 7 * MV_DAY, 30 * MV_DAY, false],
    'movie.upcoming'         => ['/movie/upcoming', ['language', 'page', 'region'], 'movie', 'discover', 6 * 3600, 3 * MV_DAY, true],
    'movie.now_playing'      => ['/movie/now_playing', ['language', 'page', 'region'], 'movie', 'discover', 6 * 3600, 3 * MV_DAY, true],
    'tv.on_the_air'          => ['/tv/on_the_air', ['language', 'page'], 'tv', 'discover', 6 * 3600, 3 * MV_DAY, true],
    'tv.airing_today'        => ['/tv/airing_today', ['language', 'page'], 'tv', 'discover', 6 * 3600, 3 * MV_DAY, true],
    'watch.providers.movie'  => ['/watch/providers/movie', ['language', 'watch_region'], 'movie', 'providers', 7 * MV_DAY, 30 * MV_DAY, false],
    'watch.providers.tv'     => ['/watch/providers/tv', ['language', 'watch_region'], 'tv', 'providers', 7 * MV_DAY, 30 * MV_DAY, false],
    'watch.providers.regions' => ['/watch/providers/regions', ['language'], '', 'providers', 7 * MV_DAY, 30 * MV_DAY, false],
];

// ---------------------------------------------------------------- Schlüsseldatei

/** Pfad der Schlüsseldatei (Tests: Umgebungsvariable GN_TMDB_CONF – nur von root/Test gesetzt, nie aus einer Anfrage) */
function mv_conf_file(): string {
    $f = getenv('GN_TMDB_CONF');
    return is_string($f) && $f !== '' ? $f : '/etc/ghostnode/tmdb.env';
}
/**
 * Zustand der Schlüsseldatei OHNE den Wert zu zeigen: 'ok' | 'fehlt' | 'unsicher' (Symlink, für Andere lesbar, für die Gruppe schreibbar, falsches Format).
 * Gibt nie einen Pfad oder Wert zurück.
 */
function mv_conf_state(bool $fresh = false): string {
    $r = mv_conf_load($fresh);
    return $r[0];
}
/** Der Schlüssel (Read Access Token) oder null – fail closed bei jeder Unsicherheit */
function mv_conf(bool $fresh = false): ?array {
    $r = mv_conf_load($fresh);
    return $r[0] === 'ok' ? ['token' => $r[1]] : null;
}
function mv_conf_load(bool $fresh): array {
    static $cache = [];
    $f = mv_conf_file();
    if (!$fresh && array_key_exists($f, $cache)) return $cache[$f];
    clearstatcache(true, $f);
    if (is_link($f) && @file_exists($f)) return $cache[$f] = ['unsicher', ''];    // Symlink: nie folgen
    if (is_link($f) || !@file_exists($f)) return $cache[$f] = ['fehlt', ''];
    if (!@is_file($f) || !@is_readable($f)) return $cache[$f] = ['unsicher', ''];
    $mode = @fileperms($f);
    if ($mode === false || ($mode & 0027)) return $cache[$f] = ['unsicher', ''];   // für Andere lesbar/schreibbar oder für die Gruppe schreibbar → Schlüssel gilt als verbrannt
    $raw = @file_get_contents($f, false, null, 0, 8192);
    if (!is_string($raw)) return $cache[$f] = ['unsicher', ''];
    $token = '';
    foreach (preg_split('/\R/', $raw) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        if (preg_match("/^TMDB_READ_TOKEN='([A-Za-z0-9._-]{40,2000})'$/", $line, $m) && $token === '') { $token = $m[1]; continue; }
        return $cache[$f] = ['unsicher', ''];   // unbekannte Zeile oder doppelter Eintrag → ablehnen
    }
    return $cache[$f] = $token !== '' ? ['ok', $token] : ['unsicher', ''];
}

// ---------------------------------------------------------------- Anfrage bauen (Erlaubnisliste)

/** Wert eines Parameters prüfen und als Text zurückgeben; wirft MvRule */
function mv_param(string $name, $v): string {
    if (is_bool($v)) throw new MvRule('Parameter ' . $name . ': Wahrheitswerte sind nicht erlaubt.');
    if (is_array($v) || is_object($v) || $v === null) throw new MvRule('Parameter ' . $name . ': ungültiger Typ.');
    $s = (string)$v;
    switch ($name) {
        case 'language':
            if (!preg_match('/^[a-z]{2}-[A-Z]{2}$/', $s)) throw new MvRule('Parameter language ungültig.'); return $s;
        case 'region': case 'watch_region':
            if (!preg_match('/^[A-Z]{2}$/', $s)) throw new MvRule('Parameter ' . $name . ' ungültig.'); return $s;
        case 'page':
            if (!preg_match('/^[0-9]{1,3}$/', $s) || (int)$s < 1 || (int)$s > 500) throw new MvRule('Parameter page: 1 bis 500.'); return (string)(int)$s;
        case 'year': case 'primary_release_year': case 'first_air_date_year':
            if (!preg_match('/^[0-9]{4}$/', $s) || (int)$s < 1870 || (int)$s > 2100) throw new MvRule('Parameter ' . $name . ' ungültig.'); return $s;
        case 'query':
            $len = mb_strlen($s);
            if ($len < 1 || $len > 100 || preg_match('/[\x00-\x1f\x7f]/', $s) || !mb_check_encoding($s, 'UTF-8')) throw new MvRule('Suchtext: 1 bis 100 Zeichen ohne Steuerzeichen.'); return $s;
        case 'append_to_response':
            $parts = explode(',', $s);
            foreach ($parts as $p) if (!in_array($p, MV_APPEND, true)) throw new MvRule('append_to_response: unbekannter Baustein.');
            return implode(',', $parts);
        case 'include_image_language':
            if (!preg_match('/^(?:[a-z]{2}|null)(?:,(?:[a-z]{2}|null)){0,5}$/', $s)) throw new MvRule('include_image_language ungültig.'); return $s;
        case 'primary_release_date.gte': case 'primary_release_date.lte': case 'release_date.gte': case 'release_date.lte':
        case 'air_date.gte': case 'air_date.lte': case 'first_air_date.gte': case 'first_air_date.lte':
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw new MvRule('Datum ' . $name . ' ungültig (JJJJ-MM-TT).'); return $s;
        case 'with_release_type':
            if (!preg_match('/^[1-6](?:[|,][1-6]){0,5}$/', $s)) throw new MvRule('with_release_type ungültig.'); return $s;
        case 'with_watch_providers': case 'with_genres':
            if (!preg_match('/^[0-9]{1,6}(?:[|,][0-9]{1,6}){0,9}$/', $s)) throw new MvRule($name . ' ungültig.'); return $s;
        case 'with_watch_monetization_types':
            foreach (preg_split('/[|,]/', $s) as $p) if (!in_array($p, MV_MONETIZATION, true)) throw new MvRule('with_watch_monetization_types ungültig.');
            return $s;
        case 'with_original_language':
            if (!preg_match('/^[a-z]{2}$/', $s)) throw new MvRule('with_original_language ungültig.'); return $s;
        case 'sort_by':
            if (!in_array($s, MV_SORT_BY, true)) throw new MvRule('sort_by ungültig.'); return $s;
    }
    throw new MvRule('Unbekannter Parameter.');
}
/** Kennung (Zahl > 0) */
function mv_id($v, string $name = 'id'): int {
    if (is_int($v)) $n = $v;
    elseif (is_string($v) && preg_match('/^[1-9][0-9]{0,9}$/', $v)) $n = (int)$v;
    else throw new MvRule('Kennung ' . $name . ' ungültig.');
    if ($n < 1 || $n > 2147483647) throw new MvRule('Kennung ' . $name . ' ungültig.');
    return $n;
}
/** Medienart prüfen (nur movie|tv) */
function mv_mtype(string $t): string {
    if (!in_array($t, MV_MEDIA_TYPES, true)) throw new MvRule('Medienart muss movie oder tv sein.');
    return $t;
}
/**
 * Fertige Adresse für eine Route der Erlaubnisliste. $ids: ['id' => N, 'season' => N] (nur was der Pfad braucht), $params: nur erlaubte Namen.
 * include_adult=false wird bei Such-/Discover-/Trend-Routen immer angehängt; der Aufrufer kann es nicht setzen.
 */
function mv_tmdb_url(string $route, array $ids = [], array $params = []): string {
    if (!isset(MV_ROUTES[$route])) throw new MvRule('Route nicht erlaubt.');
    [$path, $allowed, , , , , $adult] = MV_ROUTES[$route];
    preg_match_all('/\{([a-z]+)\}/', $path, $need);
    foreach ($ids as $k => $_) if (!in_array((string)$k, $need[1], true)) throw new MvRule('Unerwartete Kennung.');
    foreach ($need[1] as $name) {
        if (!array_key_exists($name, $ids)) throw new MvRule('Kennung ' . $name . ' fehlt.');
        $path = str_replace('{' . $name . '}', (string)mv_id($ids[$name], $name), $path);
    }
    $q = [];
    foreach ($params as $name => $v) {
        $name = (string)$name;
        if (!in_array($name, $allowed, true)) throw new MvRule('Parameter ' . $name . ' ist für diese Route nicht erlaubt.');
        $q[$name] = mv_param($name, $v);
    }
    ksort($q);
    if ($adult) $q['include_adult'] = 'false';   // IMMER, nach dem Prüfen der Eingabe (überschreibt nichts, weil include_adult nie erlaubt ist)
    return MV_TMDB_BASE . $path . ($q ? '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986) : '');
}
/** Schlüssel des Zwischenspeichers: Route + Medienart + Kennungen + sortierte Parameter + Bereich; Suchtexte stehen nur als Hash darin */
function mv_cache_key(string $route, array $ids, array $params): string {
    $url = mv_tmdb_url($route, $ids, $params);   // prüft zugleich alles
    $mt = MV_ROUTES[$route][2];
    return hash('sha256', json_encode(['v' => 1, 'route' => $route, 'mtype' => $mt, 'url' => substr($url, strlen(MV_TMDB_BASE)), 'scope' => 'sfw'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

// ---------------------------------------------------------------- 18+-Filter

/** Eintrag mit „adult“ = wahr? */
function mv_is_adult($x): bool {
    return is_array($x) && array_key_exists('adult', $x) && ($x['adult'] === true || $x['adult'] === 1 || $x['adult'] === '1' || $x['adult'] === 'true');
}
/** Entfernt Treffer mit „adult“ in allen Listen (Ergebnisse, Empfehlungen, Trends …) → [bereinigt, Anzahl entfernt]; der Aufrufer prüft das Hauptobjekt selbst (mv_is_adult). */
function mv_strip_adult(array $data, int &$removed = 0): array {
    $isList = $data === [] || array_keys($data) === range(0, count($data) - 1);
    $out = [];
    foreach ($data as $k => $v) {
        if ($isList && mv_is_adult($v)) { $removed++; continue; }
        $out[$k] = is_array($v) ? mv_strip_adult($v, $removed) : $v;
    }
    return $isList ? array_values($out) : $out;
}

// ---------------------------------------------------------------- Statistik, Zwischenspeicher

function mv_stat(string $field, ?int $now = null): void {
    if (!in_array($field, ['req', 'ok', 'err', 'r429', 'cache_hits'], true)) return;
    try {
        $db = mv_db(); $h = intdiv($now ?? time(), 3600);
        $db->prepare('INSERT OR IGNORE INTO api_stats (hour) VALUES (?)')->execute([$h]);
        $db->prepare('UPDATE api_stats SET ' . $field . ' = ' . $field . ' + 1 WHERE hour = ?')->execute([$h]);
    } catch (Throwable $e) { /* Statistik ist nie wichtiger als die Anfrage */ }
}
/** Zeile des Zwischenspeichers oder null; Zeilen jenseits der harten Grenze werden nie geliefert (und gelöscht) */
function mv_cache_row(string $k, int $now): ?array {
    $db = mv_db();
    $st = $db->prepare('SELECT k, kind, mtype, body, fetched, expires, stale_until FROM cache WHERE k = ?');
    $st->execute([$k]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    if ((int)$r['fetched'] < $now - MV_HARD_MAX_SECONDS) { $db->prepare('DELETE FROM cache WHERE k = ?')->execute([$k]); return null; }
    return $r;
}
function mv_cache_put(string $k, string $route, string $body, int $now, int $ttl, int $stale): void {
    [, , $mt, $kind] = MV_ROUTES[$route];
    $ttl = max(0, min($ttl, MV_HARD_MAX_SECONDS)); $stale = max(0, min($stale, MV_HARD_MAX_SECONDS));
    mv_db()->prepare('INSERT INTO cache (k, kind, mtype, scope, body, fetched, expires, stale_until, hits, size) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?)
        ON CONFLICT(k) DO UPDATE SET kind = excluded.kind, mtype = excluded.mtype, scope = excluded.scope, body = excluded.body, fetched = excluded.fetched, expires = excluded.expires, stale_until = excluded.stale_until, size = excluded.size')
        ->execute([$k, $kind, $mt, 'sfw', $body, $now, $now + $ttl, $now + $ttl + $stale, strlen($body)]);
}
function mv_nosleep(): bool { return !empty($GLOBALS['__mv_nosleep']); }
function mv_sleep(float $s): void { if (!mv_nosleep() && $s > 0) usleep((int)($s * 1000000)); }
function mv_is_cli(): bool { return PHP_SAPI === 'cli' && empty($GLOBALS['__mv_web']); }

/** Kleine Antwort-Hülle */
function mv_result(bool $ok, ?array $data, int $code, string $error = '', array $x = []): array {
    return $x + ['ok' => $ok, 'data' => $data, 'code' => $code, 'error' => $error, 'stale' => false, 'cached' => false, 'fetched' => 0];
}
/** Gespeicherten Text lesen (und beim Lesen noch einmal von „adult“ bereinigen – Filter auf Speichern UND Ausgabe) */
function mv_cache_decode(string $body): ?array {
    $j = json_decode($body, true);
    if (!is_array($j) || mv_is_adult($j)) return null;
    $n = 0;
    return mv_strip_adult($j, $n);
}

/**
 * Hauptfunktion: Antwort einer erlaubten Route holen – aus dem Zwischenspeicher (frisch), sonst von TMDB, sonst veraltet-aber-gekennzeichnet.
 * Optionen: now (Tests), force (Zwischenspeicher überspringen), dto (callable: Antwort verschlanken, bevor sie gespeichert wird).
 * Rückgabe: ['ok', 'data', 'code', 'error', 'stale', 'cached', 'fetched'] – bricht nie ab (Netzfehler stehen in 'error').
 * Im Web wird nie geschlafen; Wartezeiten (429) setzen nur die Einstellung movie_backoff_until, Läufe auf der Kommandozeile warten mit Wiederholung.
 */
function mv_tmdb_get(string $route, array $ids = [], array $params = [], array $o = []): array {
    $url = mv_tmdb_url($route, $ids, $params);   // wirft MvRule bei allem außerhalb der Erlaubnisliste – das ist ein Programmfehler, kein Netzfehler
    [, , , $kind, $ttl, $staleSecs] = MV_ROUTES[$route];
    $now = (int)($o['now'] ?? time());
    $cacheable = $ttl > 0;
    $k = $cacheable ? mv_cache_key($route, $ids, $params) : '';
    $row = $cacheable ? mv_cache_row($k, $now) : null;
    $hit = static function (array $row, bool $stale) use ($k, $now): array {
        $d = mv_cache_decode((string)$row['body']);
        if ($d === null) return mv_result(false, null, 404, 'nicht gefunden');
        if (!$stale) { mv_stat('cache_hits', $now); try { mv_db()->prepare('UPDATE cache SET hits = hits + 1 WHERE k = ?')->execute([$k]); } catch (Throwable $e) {} }
        return mv_result(true, $d, 200, '', ['stale' => $stale, 'cached' => true, 'fetched' => (int)$row['fetched']]);
    };
    if ($row && (int)$row['expires'] > $now && empty($o['force'])) return $hit($row, false);
    $staleOk = $row && (int)$row['stale_until'] > $now && $kind !== 'search';
    $fallback = static function (string $why, int $code) use ($row, $staleOk, $hit): array {
        if ($staleOk) { $r = $hit($row, true); if ($r['ok']) { $r['error'] = $why; return $r; } }
        return mv_result(false, null, $code, $why);
    };
    if (!mv_enabled()) return $fallback('GhostMovie ist ausgeschaltet.', 503);
    if (mv_pause_reason() !== '') return $fallback(mv_pause_reason(), 503);
    $conf = mv_conf();
    if (!$conf) return $fallback('Datenquelle nicht eingerichtet.', 503);
    if ((int)setting('movie_backoff_until', '0') > $now) return $fallback('TMDB bittet um eine Pause – kurz später wieder.', 429);

    // gleiche Anfragen zusammenfassen: eine Sperrdatei je Schlüssel; wer wartet, liest danach den frischen Treffer
    $lock = null;
    if ($cacheable) {
        $dir = DATA_DIR . '/cache/movie';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $lock = @fopen($dir . '/lock-' . $k, 'c');
        if ($lock) {
            $got = false;
            for ($i = 0; $i < 40; $i++) { if (@flock($lock, LOCK_EX | LOCK_NB)) { $got = true; break; } if (mv_nosleep()) break; usleep(50000); }
            $row = mv_cache_row($k, $now);   // hat ein anderer Prozess inzwischen geholt? → dessen Treffer nehmen
            if ($row && (int)$row['expires'] > $now && (empty($o['force']) || !$got)) { if ($got) @flock($lock, LOCK_UN); fclose($lock); return $hit($row, false); }
            if (!$got) { fclose($lock); $lock = null; }   // Sperre nicht bekommen und nichts Frisches da: trotzdem selbst holen
        }
    }
    $res = mv_tmdb_fetch($url, $conf['token'], $now, mv_is_cli());
    if ($res['ok']) {
        $data = $res['data'];
        if (mv_is_adult($data)) { if ($lock) { @flock($lock, LOCK_UN); fclose($lock); } return mv_result(false, null, 404, 'nicht gefunden'); }   // Direkt-ID eines „adult“-Titels: wie nicht vorhanden (keine Existenz verraten)
        $removed = 0; $data = mv_strip_adult($data, $removed);
        if (isset($o['dto']) && is_callable($o['dto'])) { $d2 = ($o['dto'])($data); if (is_array($d2)) $data = $d2; }
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (is_string($body)) {
            if ($cacheable) { try { mv_cache_put($k, $route, $body, $now, $ttl, $staleSecs); } catch (Throwable $e) { error_log('GhostMovie: Zwischenspeicher nicht geschrieben (' . get_class($e) . ')'); } }
            if ($lock) { @flock($lock, LOCK_UN); fclose($lock); }
            return mv_result(true, $data, 200, '', ['fetched' => $now]);
        }
        $res = mv_result(false, null, 502, 'Antwort nicht lesbar.');
    }
    if ($lock) { @flock($lock, LOCK_UN); fclose($lock); }
    if ($res['code'] === 404) return mv_result(false, null, 404, 'nicht gefunden');
    return $fallback($res['error'] !== '' ? $res['error'] : 'TMDB nicht erreichbar.', $res['code'] ?: 502);
}

/**
 * Ein Abruf bei TMDB mit Wiederholung (nur auf der Kommandozeile): 429 → Retry-After beachten (Standard 30 s), 5xx/Netzfehler → wachsende Pause mit Zufall.
 * Gibt nie Kopfzeilen, Schlüssel oder Adressen mit Schlüssel zurück; error_log bekommt nur den Statuscode.
 */
function mv_tmdb_fetch(string $url, string $token, int $now, bool $cli): array {
    $tries = $cli ? 4 : 1;
    $last = mv_result(false, null, 0, 'TMDB nicht erreichbar.');
    for ($i = 0; $i < $tries; $i++) {
        if ($i > 0) mv_sleep(min(120, 5 * (2 ** ($i - 1))) + mt_rand(0, 1000) / 1000);
        if ($cli) mv_sleep(0.1);   // eigene Drossel: höchstens etwa 10 Anfragen je Sekunde
        mv_stat('req', $now);
        $r = net_fetch($url, ['headers' => ['Authorization: Bearer ' . $token, 'Accept: application/json'], 'agent' => MV_UA, 'timeout' => 10, 'connect' => 5,
            'max' => MV_TMDB_MAX_BYTES, 'redirects' => 0, 'host_ok' => static fn(string $h): bool => $h === MV_TMDB_HOST]);
        $code = (int)$r['code'];
        if ($code === 200) {
            $j = json_decode((string)$r['body'], true);
            if (is_array($j)) { mv_stat('ok', $now); return mv_result(true, $j, 200); }
            mv_stat('err', $now); $last = mv_result(false, null, 502, 'Antwort ist kein JSON.'); continue;
        }
        if ($code === 429) {
            mv_stat('r429', $now);
            $wait = max(5, min(900, (int)($r['headers']['retry-after'] ?? 30)));
            try { set_setting('movie_backoff_until', (string)($now + $wait)); } catch (Throwable $e) {}
            error_log('GhostMovie: TMDB HTTP 429');
            $last = mv_result(false, null, 429, 'TMDB bittet um eine Pause – kurz später wieder.');
            if ($cli) mv_sleep($wait);
            continue;
        }
        mv_stat('err', $now);
        if ($code === 401 || $code === 403) { error_log('GhostMovie: TMDB HTTP ' . $code); return mv_result(false, null, $code, 'Der Zugangsschlüssel wurde abgelehnt.'); }
        if ($code === 404) return mv_result(false, null, 404, 'nicht gefunden');
        if ($code >= 400 && $code < 500) return mv_result(false, null, $code, 'Anfrage abgelehnt (HTTP ' . $code . ').');
        error_log('GhostMovie: TMDB ' . ($code === 0 ? 'Netzfehler' : 'HTTP ' . $code));
        $last = mv_result(false, null, $code, $code === 0 ? 'TMDB nicht erreichbar.' : 'TMDB meldet einen Fehler (HTTP ' . $code . ').');
    }
    return $last;
}

/**
 * Schlüssel prüfen (für „ghostnode movie zugang/test“): GET /authentication – nie zwischengespeichert, nie mit Ausgabe des Werts.
 * → ['ok' => bool, 'code' => int, 'msg' => Text ohne Schlüssel]
 */
function mv_tmdb_check(?int $now = null): array {
    $state = mv_conf_state(true);
    if ($state === 'fehlt') return ['ok' => false, 'code' => 0, 'msg' => 'Kein Schlüssel eingetragen (ghostnode movie zugang).'];
    if ($state !== 'ok') return ['ok' => false, 'code' => 0, 'msg' => 'Schlüsseldatei unsicher oder ungültig (Rechte 0640 root:Webgruppe, kein Symlink, Format TMDB_READ_TOKEN=\'…\').'];
    $conf = mv_conf();
    $r = mv_tmdb_fetch(mv_tmdb_url('authentication'), $conf['token'], $now ?? time(), false);
    if ($r['ok']) return ['ok' => true, 'code' => 200, 'msg' => 'gültig'];
    return ['ok' => false, 'code' => (int)$r['code'], 'msg' => ($r['code'] === 401 || $r['code'] === 403 ? 'ungültig' : 'nicht geprüft') . ' (' . ($r['code'] ? 'HTTP ' . $r['code'] : 'Netzfehler') . ')'];
}
