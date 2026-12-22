<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 🎬 GhostMovie, Etappe P1a (ghostmovie.php, inc/modules/ghostmovie*.php, inc/admin/movie_tab.php, tools/movie-sync.php) – NUR mit Attrappen:
 * TMDB wird über $GLOBALS['__net_http'] ersetzt (nie ein echter Abruf, nie ein echter Schlüssel), Konten sind Testkonten im Wegwerf-Ordner.
 *   php tools/tests/movie_test.php            (SQLite)
 *   php tools/ci/my.php tools/tests/movie_test.php   (gegen ein lokales Test-MySQL/MariaDB: GN_TEST_MYSQL_*)
 * Geprüft: Registrierung, Schlüsseldatei (Rechte/Symlink/Format), Erlaubnisliste (Einschleusen, include_adult), Abruf (nur GET, Header, Fehlerpfade 429/5xx/Zeitüberschreitung/
 * kaputtes JSON/zu groß/Weiterleitung), Zwischenspeicher (frisch/veraltet/150 Tage), Medienart-Trennung, 18+-Filter beim Speichern und Ausgeben, Schlüssel nie in Ausgaben,
 * Pflege (Bereinigung), Kommandozeile, Seite über HTTP, Admin-Karte (Recht, CSRF).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmv-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/modules/ghostmovie_tmdb.php';
require_once $root . '/inc/admin/nav.php';
require_once $root . '/inc/admin/movie_tab.php';
$GLOBALS['__mv_nosleep'] = true;
$GLOBALS['__mv_web'] = true;   // wie eine Webanfrage: ein Versuch, nie schlafen (CLI-Wiederholung wird weiter unten getrennt geprüft)
ini_set('error_log', $tmp . '/php-error.log');

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $cls = MvRule::class): bool { try { $f(); return false; } catch (Throwable $e) { return $e instanceof $cls; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = mv_db();
$sdb = site_db();
$tag = bin2hex(random_bytes(3));
$NOW = (int)strtotime('2026-12-18 12:00:00');
$fx = $root . '/tools/tests/fixtures/movie';
$fixture = fn(string $f) => (string)file_get_contents($fx . '/' . $f);
$TOKEN = 'eyJhbGciOiJIUzI1NiJ9.' . str_repeat('QkNEdGVzdA', 8) . '.sig-_TESTONLY' . $tag;
$conf = $tmp . '/tmdb.env';
putenv('GN_TMDB_CONF=' . $conf);
foreach (['movie_enabled' => '1', 'movie_backoff_until' => '0', 'maintenance' => '0'] as $k => $v) set_setting($k, $v);
$writeConf = function (string $content, int $mode = 0640) use ($conf) { @unlink($conf); file_put_contents($conf, $content); chmod($conf, $mode); clearstatcache(); };
$goodConf = "TMDB_READ_TOKEN='" . $TOKEN . "'\n";

// ---------- Registrierung ----------
t(isset(DB_MODULES['movie']) && DB_MODULES['movie']['prefix'] === 'mv_' && DB_MODULES['movie']['migrate'] === 'mv_migrate' && DB_MODULE_FILES['movie'] === '/modules/ghostmovie.php', 'Datenbank-Modul „movie“ (Präfix mv_) registriert');
t(isset(PERMISSIONS['movie.manage']) && isset(ROLE_PERM_TITLES['movie.manage']) && in_array('movie.manage', role_permissions(1, true), true), 'Recht movie.manage (mit Kurztitel); Administratoren haben es');
t(!preg_match('/18\+?|nsfw|🔞/i', PERMISSIONS['movie.manage'][0] . ' ' . (ROLE_PERM_TITLES['movie.manage'] ?? '')) || str_contains(PERMISSIONS['movie.manage'][0], 'nie 18+'), 'Recht hat nichts mit 18+ zu tun (nur „nie 18+“ als Zusicherung)');
t(isset(PAGE_DEFAULTS['ghostmovie.php']) && PAGE_DEFAULTS['ghostmovie.php'][4] === 'public' && PAGE_DEFAULTS['ghostmovie.php'][3] === 'Community', 'Seitenregister: ghostmovie.php öffentlich');
$grp = array_merge(...array_map(fn($g) => $g[3], array_values(SITENAV_GROUPS)));
t(in_array('ghostmovie.php', $grp, true) && isset(SITENAV_SHORT['ghostmovie.php']), 'Menü: Eintrag „GhostMovie“ in „Apps & Spiele“');
$adm = (string)file_get_contents($root . '/admin.php');
t(isset(MV_ADMIN_TABS['movie']) && str_contains($adm, 'admin_mv_view()') && str_contains($adm, 'MV_ADMIN_ACTIONS') && str_contains($adm, 'admin_mv_post'), 'Admin-Reiter „GhostMovie“ eingebunden');
t(!in_array('movie', ADMIN_NAV_GROUPS['community'][2], true) && (ADMIN_NAV_PARENT['movie'] ?? '') === 'dienste', 'Admin-Menü: GhostMovie steht im Untermenü von „Dienste“ (System)');
t(MV_ADULT_ENABLED === false, 'MV_ADULT_ENABLED ist fest false');
t(strpos(MV_UA, '@') === false && str_starts_with(MV_UA, 'GhostNodeMovie/1.0'), 'User-Agent ohne E-Mail-Adresse');
$tables = db_tables($db);
t(count(array_intersect(['cache', 'api_stats', 'sync_jobs'], $tables)) === 3, 'Tabellen cache, api_stats, sync_jobs angelegt (' . $engine . ')');
t(!preg_match('/adult|nsfw|18/i', implode(' ', $tables)) && !array_filter($tables, fn($x) => preg_match('/adult|nsfw/i', implode(' ', db_columns($db, $x)))), 'keine 18+-Tabellen, -Spalten oder -Flags');
mv_migrate($db); mv_migrate($db);
t(count(db_tables($db)) === count($tables), 'Migration ist idempotent');
$cols = db_columns($db, 'cache');
t(!array_diff(['k', 'kind', 'mtype', 'scope', 'body', 'fetched', 'expires', 'stale_until', 'hits', 'size'], $cols), 'Zwischenspeicher-Spalten (Art, Medienart, Bereich, Gültigkeit, Stale)');

// ---------- Schlüsseldatei ----------
@unlink($conf);
t(mv_conf_state(true) === 'fehlt' && mv_conf(true) === null, 'Schlüsseldatei fehlt → „fehlt“, kein Schlüssel');
$writeConf($goodConf, 0640);
t(mv_conf_state(true) === 'ok' && mv_conf(true)['token'] === $TOKEN, 'Datei 0640 mit gültigem Format → ok');
$writeConf($goodConf, 0600); t(mv_conf_state(true) === 'ok', 'Datei 0600 → ok');
foreach ([0644, 0604, 0602, 0660, 0666, 0620] as $m) { $writeConf($goodConf, $m); t(mv_conf_state(true) === 'unsicher' && mv_conf(true) === null, 'Rechte ' . decoct($m) . ' (für Andere lesbar/schreibbar oder Gruppe schreibbar) → verweigert'); }
$writeConf($goodConf, 0640);
$link = $tmp . '/link.env'; @unlink($link); symlink($conf, $link); putenv('GN_TMDB_CONF=' . $link);
t(mv_conf_state(true) === 'unsicher' && mv_conf(true) === null, 'Symlink → verweigert');
@unlink($link); symlink($tmp . '/gibt-es-nicht', $link);
t(mv_conf_state(true) === 'fehlt', 'Symlink ins Leere → „fehlt“');
putenv('GN_TMDB_CONF=' . $conf);
mkdir($tmp . '/dir.env'); putenv('GN_TMDB_CONF=' . $tmp . '/dir.env'); t(mv_conf_state(true) === 'unsicher', 'Ordner statt Datei → verweigert'); putenv('GN_TMDB_CONF=' . $conf);
$bad = ["TMDB_READ_TOKEN=\"" . $TOKEN . "\"\n", "TMDB_READ_TOKEN=" . $TOKEN . "\n", "TMDB_READ_TOKEN='kurz'\n", "TMDB_READ_TOKEN='" . str_repeat('a', 39) . "'\n", "TMDB_READ_TOKEN='" . str_repeat('a', 2001) . "'\n",
    "TMDB_READ_TOKEN='" . $TOKEN . "'\nTMDB_READ_TOKEN='" . $TOKEN . "'\n", $goodConf . "ANDERES='x'\n", "TMDB_READ_TOKEN='" . $TOKEN . "; id'\n", "TMDB_READ_TOKEN='a b" . str_repeat('c', 40) . "'\n", '', "# nur Kommentar\n"];
foreach ($bad as $i => $c) { $writeConf($c, 0640); t(mv_conf_state(true) === 'unsicher' && mv_conf(true) === null, 'falsches Format #' . $i . ' → verweigert'); }
$writeConf("# Kommentar\n\n" . $goodConf . "\n", 0640); t(mv_conf_state(true) === 'ok', 'Kommentare und Leerzeilen sind erlaubt');
$writeConf("TMDB_READ_TOKEN='" . str_repeat('a', 40) . "'\n"); t(mv_conf_state(true) === 'ok', 'Schlüssel mit 40 Zeichen → ok');
$writeConf("TMDB_READ_TOKEN='" . str_repeat('a', 2000) . "'\n"); t(mv_conf_state(true) === 'ok', 'Schlüssel mit 2000 Zeichen → ok');
t(!str_contains(json_encode([mv_conf_state(true)]), $TOKEN), 'Zustand verrät den Schlüssel nicht');
$writeConf($goodConf, 0640); mv_conf_state(true);

// ---------- Erlaubnisliste: Adressen ----------
$u = mv_tmdb_url('movie.detail', ['id' => 353486], ['language' => 'de-DE', 'append_to_response' => 'credits,videos']);
t($u === 'https://api.themoviedb.org/3/movie/353486?append_to_response=credits%2Cvideos&language=de-DE', 'movie.detail: feste Adresse, Parameter sortiert');
t(mv_tmdb_url('tv.detail', ['id' => 82684]) === 'https://api.themoviedb.org/3/tv/82684' && mv_tmdb_url('tv.season', ['id' => 82684, 'season' => 2]) === 'https://api.themoviedb.org/3/tv/82684/season/2', 'tv.detail, tv.season');
t(mv_tmdb_url('movie.detail', ['id' => 82684]) !== mv_tmdb_url('tv.detail', ['id' => 82684]), '82684 als Film ≠ 82684 als Serie (Medienart steht im Pfad)');
$adultRoutes = []; $allRoutes = [];
foreach (MV_ROUTES as $route => $def) {
    $ids = []; preg_match_all('/\{([a-z]+)\}/', $def[0], $m); foreach ($m[1] as $nm) $ids[$nm] = 5;
    $params = in_array('query', $def[1], true) ? ['query' => 'Test'] : [];
    $url = mv_tmdb_url($route, $ids, $params);
    $allRoutes[] = $url;
    if ($def[6]) $adultRoutes[$route] = $url;
    t(str_starts_with($url, 'https://api.themoviedb.org/3/') && substr_count($url, 'include_adult') === ($def[6] ? 1 : 0) && (!$def[6] || str_contains($url, 'include_adult=false')), 'Route ' . $route . ': include_adult=false ' . ($def[6] ? 'immer angehängt' : '(nicht nötig)'));
}
foreach (['search.multi', 'search.movie', 'search.tv', 'discover.movie', 'discover.tv', 'trending.all.day', 'trending.all.week', 'movie.upcoming', 'movie.now_playing', 'tv.on_the_air', 'tv.airing_today'] as $r) t(isset($adultRoutes[$r]), 'Such-/Discover-/Trend-/Kalender-Route ' . $r . ' trägt den 18+-Filter');
t(!array_filter($allRoutes, fn($x) => str_contains($x, 'include_adult=true') || str_contains($x, 'api_key')), 'keine Adresse mit include_adult=true oder api_key');
foreach (['include_adult' => 'true', 'include_adult' => 'false', 'api_key' => 'x'] as $k => $v) t(throws(fn() => mv_tmdb_url('search.multi', [], ['query' => 'a', $k => $v])), 'Aufrufer darf ' . $k . ' nicht setzen');
foreach (['../x', '1/../2', '1?x=1', '1#', '-1', '0', '99999999999', '1.5', 'abc', '', ' 1', '1 ', '0x10', '1e3', true, null, [], [1]] as $bad) t(throws(fn() => mv_tmdb_url('movie.detail', ['id' => $bad])), 'Kennung ' . json_encode($bad) . ' abgelehnt');
t(throws(fn() => mv_tmdb_url('movie.detail')) && throws(fn() => mv_tmdb_url('movie.detail', ['id' => 1, 'season' => 1])) && throws(fn() => mv_tmdb_url('tv.season', ['id' => 1])) && throws(fn() => mv_tmdb_url('movie.detail', ['id' => 1, 'x' => 1])), 'fehlende oder überzählige Kennungen abgelehnt');
foreach (['//evil.example/x', 'movie/../../x', 'movie.detail ', 'movie.detail/x', 'MOVIE.DETAIL', '', 'person.detail', 'movie.delete', 'account', 'authentication/../x', 'http://evil.example'] as $r) t(throws(fn() => mv_tmdb_url($r, ['id' => 1])), 'Route „' . $r . '“ nicht in der Erlaubnisliste');
foreach ([['language', 'de'], ['language', 'DE-de'], ['language', 'de-DE&x=1'], ['append_to_response', 'credits,../x'], ['append_to_response', 'secrets'], ['include_image_language', 'de;x'], ['page', 0], ['page', 501], ['page', 'a'], ['page', '1;2'], ['region', 'de'], ['region', 'DEU'], ['query', ''], ['query', str_repeat('a', 101)], ['query', "a\x00b"], ['query', "a\nb"], ['query', ['a']]] as [$nm, $val]) {
    $route = $nm === 'query' || $nm === 'page' || $nm === 'region' ? 'search.multi' : 'movie.detail'; $ids = $route === 'movie.detail' ? ['id' => 1] : [];
    $p = [$nm => $val] + ($route === 'search.multi' && $nm !== 'query' ? ['query' => 'a'] : []);
    t(throws(fn() => mv_tmdb_url($route, $ids, $p)), 'Parameter ' . $nm . '=' . json_encode($val) . ' abgelehnt');
}
t(throws(fn() => mv_tmdb_url('movie.detail', ['id' => 1], ['page' => 1])) && throws(fn() => mv_tmdb_url('genre.movie', [], ['query' => 'x'])), 'Parameter, die die Route nicht erlaubt, werden abgelehnt');
t(mv_tmdb_url('search.multi', [], ['query' => 'Hello World & Co. äöü', 'page' => 2, 'language' => 'de-DE']) === 'https://api.themoviedb.org/3/search/multi?language=de-DE&page=2&query=Hello%20World%20%26%20Co.%20%C3%A4%C3%B6%C3%BC&include_adult=false', 'Suchtext wird kodiert, include_adult=false steht am Ende');
t(mv_tmdb_url('discover.movie', [], ['primary_release_date.gte' => '2026-12-01', 'primary_release_date.lte' => '2027-02-28', 'with_release_type' => '2|3', 'region' => 'DE', 'sort_by' => 'popularity.desc']) !== '', 'discover.movie mit Datumsfenster und Typ-Gruppe');
foreach ([['primary_release_date.gte', '2026-13-01'], ['primary_release_date.gte', '2026-02-30'], ['primary_release_date.gte', '01.12.2026'], ['with_release_type', '7'], ['with_release_type', '2|x'], ['sort_by', 'popularity.desc;x'], ['with_watch_providers', '8;9'], ['with_watch_monetization_types', 'gratis']] as [$nm, $val]) t(throws(fn() => mv_tmdb_url('discover.movie', [], [$nm => $val])), 'discover: ' . $nm . '=' . $val . ' abgelehnt');
t(mv_mtype('movie') === 'movie' && mv_mtype('tv') === 'tv' && throws(fn() => mv_mtype('person')) && throws(fn() => mv_mtype('')) && throws(fn() => mv_mtype('Movie')), 'Medienart nur movie|tv');
$keys = [mv_cache_key('movie.detail', ['id' => 82684], []), mv_cache_key('tv.detail', ['id' => 82684], []), mv_cache_key('movie.detail', ['id' => 82684], ['language' => 'en-US']), mv_cache_key('movie.detail', ['id' => 353486], [])];
t(count(array_unique($keys)) === 4 && mv_cache_key('movie.detail', ['id' => 82684], []) === $keys[0] && strlen($keys[0]) === 64 && ctype_xdigit($keys[0]), 'Zwischenspeicher-Schlüssel: Medienart, Sprache und Kennung getrennt, stabil');
t(mv_cache_key('search.multi', [], ['query' => 'a', 'page' => 1]) === mv_cache_key('search.multi', [], ['page' => 1, 'query' => 'a']), 'Schlüssel unabhängig von der Parameter-Reihenfolge');

// ---------- Attrappe für TMDB ----------
$H = ['calls' => [], 'resp' => null, 'headers' => []];
$GLOBALS['__net_resolve'] = fn($h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = function ($method, $url, $ip, $headers, $body) use (&$H) {
    $H['calls'][] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
    $f = $H['resp'];
    return $f ? $f($method, $url) : ['code' => 500, 'headers' => [], 'body' => '', 'error' => ''];
};
$ok200 = fn(string $body, array $h = []) => ['code' => 200, 'headers' => $h + ['content-type' => 'application/json'], 'body' => $body, 'error' => ''];
$route = function (string $path) use ($fixture, $ok200) {
    return match (true) {
        str_contains($path, '/movie/353486') => $ok200($fixture('movie_353486.json')),
        str_contains($path, '/tv/82684') => $ok200($fixture('tv_82684.json')),
        str_contains($path, '/movie/82684') => ['code' => 404, 'headers' => [], 'body' => '{"status_code":34}', 'error' => ''],
        str_contains($path, '/movie/999001') => $ok200($fixture('movie_adult_999001.json')),
        str_contains($path, '/movie/777') => $ok200($fixture('xss_movie.json')),
        str_contains($path, '/search/multi') => $ok200($fixture('search_multi.json')),
        str_contains($path, '/authentication') => $ok200('{"success":true}'),
        default => $ok200('{"results":[],"page":1}'),
    };
};
$H['resp'] = fn($m, $u) => $route((string)parse_url($u, PHP_URL_PATH));
$calls = function () use (&$H) { return count($H["calls"]); };
$reset = function () use (&$H, $db) { $H['calls'] = []; $db->exec('DELETE FROM cache'); set_setting('movie_backoff_until', '0'); };

// ---------- Abruf, Zwischenspeicher ----------
$reset();
$r = mv_tmdb_get('movie.detail', ['id' => 353486], ['language' => 'de-DE'], ['now' => $NOW]);
t($r['ok'] && $r['data']['title'] === 'Testfilm Alpha' && !$r['cached'] && !$r['stale'] && $calls() === 1, 'Abruf: Film 353486 geholt');
$c = $H['calls'][0];
t($c['method'] === 'GET' && $c['body'] === '' && str_starts_with($c['url'], 'https://api.themoviedb.org/3/movie/353486?') && parse_url($c['url'], PHP_URL_HOST) === MV_TMDB_HOST, 'nur GET, ohne Rumpf, fester Host');
t(in_array('Authorization: Bearer ' . $TOKEN, $c['headers'], true) && !str_contains($c['url'], $TOKEN) && !str_contains($c['url'], 'api_key'), 'Schlüssel nur im Authorization-Kopf, nie in der Adresse');
t(in_array('Accept: application/json', $c['headers'], true), 'Accept: application/json');
$r2 = mv_tmdb_get('movie.detail', ['id' => 353486], ['language' => 'de-DE'], ['now' => $NOW + 100]);
t($r2['ok'] && $r2['cached'] && !$r2['stale'] && $calls() === 1 && $r2['data']['title'] === 'Testfilm Alpha', 'zweiter Abruf kommt aus dem Zwischenspeicher (kein Netz)');
$row = $db->query("SELECT kind, mtype, scope, hits, size, fetched, expires, stale_until FROM cache")->fetch(PDO::FETCH_ASSOC);
t($row['kind'] === 'detail' && $row['mtype'] === 'movie' && $row['scope'] === 'sfw' && (int)$row['hits'] === 1 && (int)$row['size'] > 100 && (int)$row['fetched'] === $NOW && (int)$row['expires'] === $NOW + 86400 && (int)$row['stale_until'] === $NOW + 86400 + 14 * 86400, 'Zeile: Art, Medienart movie, Bereich sfw, Treffer, Gültigkeit 24 Std., Stale 14 Tage');
$r3 = mv_tmdb_get('tv.detail', ['id' => 82684], [], ['now' => $NOW]);
t($r3['ok'] && $r3['data']['name'] === 'Testserie Beta' && (int)$db->query("SELECT COUNT(*) FROM cache WHERE mtype = 'tv'")->fetchColumn() === 1, 'Serie 82684 getrennt gespeichert (mtype tv)');
$r4 = mv_tmdb_get('movie.detail', ['id' => 82684], [], ['now' => $NOW]);
t(!$r4['ok'] && $r4['code'] === 404 && (int)$db->query('SELECT COUNT(*) FROM cache')->fetchColumn() === 2, '82684 als Film → 404 (nicht mit der Serie vermischt, nichts gespeichert)');
// abgelaufen → neu holen
$before = $calls();
$r = mv_tmdb_get('movie.detail', ['id' => 353486], ['language' => 'de-DE'], ['now' => $NOW + 86400 + 5]);
t($r['ok'] && !$r['cached'] && $calls() === $before + 1, 'abgelaufen (24 Std.) → neu geholt');
// Stale: Quelle ausgefallen
$H['resp'] = fn() => ['code' => 500, 'headers' => [], 'body' => 'x', 'error' => ''];
$t2 = $NOW + 86400 + 5 + 86400 + 10;
$r = mv_tmdb_get('movie.detail', ['id' => 353486], ['language' => 'de-DE'], ['now' => $t2]);
t($r['ok'] && $r['stale'] && $r['cached'] && $r['data']['title'] === 'Testfilm Alpha' && $r['error'] !== '' && $r['fetched'] === $NOW + 86400 + 5, 'TMDB fällt aus (500): veraltete Daten werden geliefert und gekennzeichnet (stale, Stand = fetched)');
$r = mv_tmdb_get('movie.detail', ['id' => 353486], ['language' => 'de-DE'], ['now' => $NOW + 86400 + 5 + 86400 + 14 * 86400 + 10]);
t(!$r['ok'] && !$r['stale'] && $r['data'] === null && $r['code'] === 500, 'jenseits von „veraltet noch lieferbar“ (14 Tage): sauberer Fehler statt alter Daten');
// 150 Tage
$reset(); $H['resp'] = fn($m, $u) => $route((string)parse_url($u, PHP_URL_PATH));
mv_tmdb_get('genre.movie', [], ['language' => 'de-DE'], ['now' => $NOW]);   // Genre-Liste: TTL 30 Tage, Stale 90 Tage → 120 Tage
$H['resp'] = fn() => ['code' => 500, 'headers' => [], 'body' => '', 'error' => ''];
$r = mv_tmdb_get('genre.movie', [], ['language' => 'de-DE'], ['now' => $NOW + 100 * 86400]);
t($r['ok'] && $r['stale'], 'Genre-Liste nach 100 Tagen und Ausfall: noch als „veraltet“ lieferbar');
$r = mv_tmdb_get('genre.movie', [], ['language' => 'de-DE'], ['now' => $NOW + 151 * 86400]);
t(!$r['ok'] && (int)$db->query('SELECT COUNT(*) FROM cache')->fetchColumn() === 0, 'älter als 150 Tage wird nie geliefert und sofort gelöscht (auch wenn die Stale-Frist noch liefe)');
$db->exec('DELETE FROM cache');
$r = $H['resp'] = fn($m, $u) => $route((string)parse_url($u, PHP_URL_PATH));
mv_tmdb_get('configuration', [], [], ['now' => $NOW]);
$mx = (int)$db->query('SELECT MAX(stale_until - fetched) FROM cache')->fetchColumn();
t($mx <= MV_HARD_MAX_SECONDS && MV_HARD_MAX_SECONDS === 150 * 86400, 'keine Zeile darf länger als 150 Tage gültig/stale sein');
foreach (MV_ROUTES as $rk => $def) t($def[4] + $def[5] <= MV_HARD_MAX_SECONDS && $def[4] <= 180 * 86400, 'Route ' . $rk . ': Gültigkeit + Stale ≤ 150 Tage');
// Suche: kein Stale, kein Klartext
$reset(); $H['resp'] = fn($m, $u) => $route((string)parse_url($u, PHP_URL_PATH));
$secretQ = 'ZyxwGeheimerSuchbegriff' . $tag;
$r = mv_tmdb_get('search.multi', [], ['query' => $secretQ, 'language' => 'de-DE'], ['now' => $NOW]);
$all = json_encode($db->query('SELECT * FROM cache')->fetchAll(PDO::FETCH_ASSOC));
t($r['ok'] && !str_contains($all, $secretQ) && !str_contains($all, rawurlencode($secretQ)) && (int)$db->query("SELECT COUNT(*) FROM cache WHERE kind = 'search'")->fetchColumn() === 1, 'Suche: Suchtext steht nur als Hash im Schlüssel, nie im Klartext in der Datenbank');
$H['resp'] = fn() => ['code' => 500, 'headers' => [], 'body' => '', 'error' => ''];
$r = mv_tmdb_get('search.multi', [], ['query' => $secretQ, 'language' => 'de-DE'], ['now' => $NOW + 3600 + 5]);
t(!$r['ok'] && !$r['stale'], 'Suche: nach Ablauf kein „veraltet“ (kein Stale für Suchen)');
$st = $db->prepare('UPDATE cache SET fetched = ?'); $st->execute([$NOW - 86400 - 10]);
$db->prepare("INSERT INTO cache (k, kind, mtype, scope, body, fetched, expires, stale_until, size) VALUES (?, 'detail', 'movie', 'sfw', '{}', ?, ?, ?, 2)")->execute([str_repeat('a', 64), $NOW, $NOW + 100, $NOW + 200]);
$pn = mv_purge($NOW);
t($pn >= 1 && (int)$db->query("SELECT COUNT(*) FROM cache WHERE kind = 'search'")->fetchColumn() === 0 && (int)$db->query('SELECT COUNT(*) FROM cache')->fetchColumn() === 1, 'Bereinigung: Suchanfragen älter als 24 Std. gelöscht, Rest bleibt');
// Bereinigung: harte Grenze und Reste
$db->exec('DELETE FROM cache');
$ins = $db->prepare("INSERT INTO cache (k, kind, mtype, scope, body, fetched, expires, stale_until, size) VALUES (?, 'detail', 'tv', 'sfw', '{}', ?, ?, ?, 2)");
$ins->execute([hash('sha256', 'alt'), $NOW - 151 * 86400, $NOW + 99999999, $NOW + 99999999]);
$ins->execute([hash('sha256', 'ablauf'), $NOW - 5 * 86400, $NOW - 4 * 86400, $NOW - 3 * 86400]);
$ins->execute([hash('sha256', 'neu'), $NOW - 5 * 86400, $NOW + 86400, $NOW + 5 * 86400]);
is_dir(DATA_DIR . '/cache/movie') || mkdir(DATA_DIR . '/cache/movie', 0700, true); file_put_contents(DATA_DIR . '/cache/movie/lock-alt', ''); touch(DATA_DIR . '/cache/movie/lock-alt', $NOW - 3 * 86400); file_put_contents(DATA_DIR . '/cache/movie/lock-neu', ''); touch(DATA_DIR . '/cache/movie/lock-neu', $NOW);
$pn = mv_purge($NOW);
t($pn === 2 && (int)$db->query('SELECT COUNT(*) FROM cache')->fetchColumn() === 1 && $db->query('SELECT k FROM cache')->fetchColumn() === hash('sha256', 'neu'), 'Bereinigung: > 150 Tage und abgelaufene Reste weg, frische Zeile bleibt');
t(!is_file(DATA_DIR . '/cache/movie/lock-alt') && is_file(DATA_DIR . '/cache/movie/lock-neu'), 'Bereinigung räumt alte Sperrdateien auf');
$cs = mv_cache_stats();
t($cs['entries'] === 1 && $cs['bytes'] === 2 && $cs['oldest'] === $NOW - 5 * 86400 && $cs['kinds'][0]['kind'] === 'detail', 'Zwischenspeicher-Zahlen für die Admin-Karte');
t(mv_cache_clear('tv') === 0 && mv_cache_clear('detail') === 1 && mv_cache_stats()['entries'] === 0, 'Zwischenspeicher leeren (nach Art)');

// ---------- Fehlerpfade ----------
$reset();
$H['resp'] = fn() => ['code' => 429, 'headers' => ['retry-after' => '90'], 'body' => '{}', 'error' => ''];
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]);
t(!$r['ok'] && $r['code'] === 429 && (int)setting('movie_backoff_until') === $NOW + 90 && $calls() === 1 && !str_contains((string)$r['error'], $TOKEN), '429 mit Retry-After 90: Pause bis jetzt+90 s gemerkt, im Web kein Schlafen/Wiederholen');
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW + 10]);
t(!$r['ok'] && $r['code'] === 429 && $calls() === 1, 'während der Pause kein Netzabruf');
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW + 91]);
t($calls() === 2, 'nach der Pause wird wieder abgerufen');
$reset(); $H['resp'] = fn() => ['code' => 429, 'headers' => [], 'body' => '', 'error' => ''];
mv_tmdb_get('movie.detail', ['id' => 1], [], ['now' => $NOW]);
t((int)setting('movie_backoff_until') === $NOW + 30, '429 ohne Retry-After: Standard 30 Sekunden');
$reset(); $H['resp'] = fn() => ['code' => 429, 'headers' => ['retry-after' => '999999'], 'body' => '', 'error' => ''];
mv_tmdb_get('movie.detail', ['id' => 1], [], ['now' => $NOW]);
t((int)setting('movie_backoff_until') === $NOW + 900, 'Retry-After wird auf 15 Minuten begrenzt');
// Stale bei 429
$reset(); $H['resp'] = fn($m, $u) => $route((string)parse_url($u, PHP_URL_PATH));
mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]);
$H['resp'] = fn() => ['code' => 429, 'headers' => [], 'body' => '', 'error' => ''];
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW + 2 * 86400]);
t($r['ok'] && $r['stale'], '429 bei abgelaufenem Eintrag: veraltete Daten gekennzeichnet geliefert');
foreach ([[500, 'HTTP 500'], [502, 'HTTP 502'], [503, 'HTTP 503']] as [$code, $needle]) { $reset(); $H['resp'] = fn() => ['code' => $code, 'headers' => [], 'body' => '<html>', 'error' => '']; $r = mv_tmdb_get('movie.detail', ['id' => 1], [], ['now' => $NOW]); t(!$r['ok'] && $r['code'] === $code && str_contains($r['error'], $needle) && $calls() === 1, 'HTTP ' . $code . ': sauberer Fehler, im Web ein Versuch'); }
$reset(); $H['resp'] = fn() => ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'timeout'];
$r = mv_tmdb_get('movie.detail', ['id' => 1], [], ['now' => $NOW]);
t(!$r['ok'] && str_contains($r['error'], 'nicht erreichbar'), 'Zeitüberschreitung/Netzfehler: sauberer Fehler');
$reset(); $H['resp'] = fn() => $ok200('das ist kein json');
$r = mv_tmdb_get('movie.detail', ['id' => 1], [], ['now' => $NOW]);
t(!$r['ok'] && (int)$db->query('SELECT COUNT(*) FROM cache')->fetchColumn() === 0, 'kaputtes JSON: Fehler, nichts gespeichert');
$reset(); $H['resp'] = fn() => $ok200('"nur ein String"');
$r = mv_tmdb_get('movie.detail', ['id' => 1], [], ['now' => $NOW]);
t(!$r['ok'], 'JSON, das kein Objekt/Liste ist: abgelehnt');
$reset(); $H['resp'] = fn() => $ok200(str_repeat('x', MV_TMDB_MAX_BYTES + 10));
$r = mv_tmdb_get('movie.detail', ['id' => 1], [], ['now' => $NOW]);
t(!$r['ok'] && (int)$db->query('SELECT COUNT(*) FROM cache')->fetchColumn() === 0, 'riesige Antwort (> 4 MB): abgelehnt, nichts gespeichert');
$reset(); $H['resp'] = fn() => ['code' => 302, 'headers' => ['location' => 'https://evil.example/x'], 'body' => '', 'error' => ''];
$r = mv_tmdb_get('movie.detail', ['id' => 1], [], ['now' => $NOW]);
t(!$r['ok'] && $calls() === 1 && !array_filter($H['calls'], fn($x) => str_contains($x['url'], 'evil.example')), 'Weiterleitung wird nicht verfolgt');
$reset(); $H['resp'] = fn() => ['code' => 401, 'headers' => [], 'body' => '{"status_message":"Invalid API key"}', 'error' => ''];
$r = mv_tmdb_get('movie.detail', ['id' => 1], [], ['now' => $NOW]);
t(!$r['ok'] && $r['code'] === 401 && !str_contains($r['error'], $TOKEN) && str_contains($r['error'], 'abgelehnt'), '401: „Schlüssel abgelehnt“, ohne den Schlüssel zu nennen');
$reset(); $H['resp'] = fn($m, $u) => $route((string)parse_url($u, PHP_URL_PATH));
t(throws(fn() => mv_tmdb_get('person.detail', ['id' => 1])) && $calls() === 0, 'Route außerhalb der Erlaubnisliste: MvRule, kein Netzabruf');
// Kommandozeile: Wiederholung mit Pause (Web: nie)
$GLOBALS['__mv_web'] = false;
$reset(); $seq = [500, 502, 200]; $H['resp'] = function ($m, $u) use (&$seq, $route) { $c = array_shift($seq); return $c === 200 ? $route((string)parse_url($u, PHP_URL_PATH)) : ['code' => $c, 'headers' => [], 'body' => '', 'error' => '']; };
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]);
t($r['ok'] && $calls() === 3, 'CLI: bei 5xx bis zu 4 Versuche (hier: 500, 502, dann 200)');
$reset(); $H['resp'] = fn() => ['code' => 500, 'headers' => [], 'body' => '', 'error' => ''];
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]);
t(!$r['ok'] && $calls() === 4, 'CLI: nach 4 Versuchen Schluss (nie endlos)');
$reset(); $seq = [429, 200]; $H['resp'] = function ($m, $u) use (&$seq, $route) { $c = array_shift($seq); return $c === 200 ? $route((string)parse_url($u, PHP_URL_PATH)) : ['code' => 429, 'headers' => ['retry-after' => '5'], 'body' => '', 'error' => '']; };
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]);
t($calls() === 2 && $r['ok'], 'CLI: bei 429 wird gewartet (Retry-After) und erneut versucht');
$GLOBALS['__mv_web'] = true; $reset(); $H['resp'] = fn($m, $u) => $route((string)parse_url($u, PHP_URL_PATH));
// ohne Schlüssel, ausgeschaltet, Wartung
@unlink($conf); mv_conf(true);
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]);
t(!$r['ok'] && $r['code'] === 503 && str_contains($r['error'], 'nicht eingerichtet') && $calls() === 0 && !str_contains($r['error'], '/etc'), 'ohne Schlüssel: „Datenquelle nicht eingerichtet“, kein Netzabruf, keine Pfade im Text');
$writeConf($goodConf); mv_conf(true);
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]); $reset();
set_setting('movie_enabled', '0'); mv_conf(true);
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]);
t(!$r['ok'] && $r['code'] === 503 && $calls() === 0, 'ausgeschaltet: kein Netzabruf'); set_setting('movie_enabled', '1');
$writeConf("TMDB_READ_TOKEN='" . $TOKEN . "'\n", 0644); mv_conf(true);
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]);
t(!$r['ok'] && $calls() === 0, 'Schlüsseldatei mit lockeren Rechten: kein Netzabruf'); $writeConf($goodConf, 0640); mv_conf(true);

// ---------- 18+-Filter ----------
$reset(); $H['resp'] = fn($m, $u) => $route((string)parse_url($u, PHP_URL_PATH));
$r = mv_tmdb_get('search.multi', [], ['query' => 'test'], ['now' => $NOW]);
$titles = array_map(fn($x) => $x['title'] ?? $x['name'] ?? '', $r['data']['results']);
t($r['ok'] && $titles === ['Testfilm Alpha', 'Testserie Beta'], 'Suche: Treffer mit adult=true und adult="true" werden verworfen (auch wenn die Attrappe sie liefert)');
$stored = (string)$db->query('SELECT body FROM cache')->fetchColumn();
t(!str_contains($stored, 'Attrappe') && !str_contains($stored, '999001'), 'Filter beim SPEICHERN: kein adult-Treffer im Zwischenspeicher');
$db->exec("UPDATE cache SET body = '" . str_replace("'", "''", $fixture('search_multi.json')) . "'");
$r = mv_tmdb_get('search.multi', [], ['query' => 'test'], ['now' => $NOW + 10]);
t($r['ok'] && $r['cached'] && count($r['data']['results']) === 2 && !str_contains(json_encode($r['data']), 'Attrappe'), 'Filter beim AUSGEBEN: auch ein von Hand eingeschleuster adult-Treffer im Speicher wird nicht ausgeliefert');
$reset();
$r = mv_tmdb_get('movie.detail', ['id' => 999001], [], ['now' => $NOW]);
t(!$r['ok'] && $r['code'] === 404 && (int)$db->query('SELECT COUNT(*) FROM cache')->fetchColumn() === 0, 'Direkt-ID eines adult-Titels: 404 wie „nicht vorhanden“, nichts gespeichert');
$db->prepare("INSERT INTO cache (k, kind, mtype, scope, body, fetched, expires, stale_until, size) VALUES (?, 'detail', 'movie', 'sfw', ?, ?, ?, ?, 10)")->execute([mv_cache_key('movie.detail', ['id' => 999001], []), $fixture('movie_adult_999001.json'), $NOW, $NOW + 1000, $NOW + 2000]);
$r = mv_tmdb_get('movie.detail', ['id' => 999001], [], ['now' => $NOW + 5]);
t(!$r['ok'] && $r['code'] === 404, 'Direkt-ID eines adult-Titels, schon im Speicher: ebenfalls 404');
$reset();
$r = mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW]);
$rec = array_map(fn($x) => $x['title'], $r['data']['recommendations']['results']);
t($rec === ['Harmlos'], 'Empfehlungen im Detail: adult-Eintrag wird verworfen');
t(!mv_is_adult(['adult' => false]) && !mv_is_adult(['adult' => 0]) && !mv_is_adult(['adult' => '0']) && !mv_is_adult(['title' => 'x']) && mv_is_adult(['adult' => true]) && mv_is_adult(['adult' => 1]) && mv_is_adult(['adult' => '1']) && mv_is_adult(['adult' => 'true']), 'mv_is_adult: nur echte Wahrheitswerte zählen');
$n0 = 0; $s = mv_strip_adult(['a' => ['results' => [['adult' => true], ['adult' => false, 'x' => 1]], 'deep' => [['y' => [['adult' => 1], ['z' => 2]]]]]], $n0);
t($n0 === 2 && $s['a']['results'] === [['adult' => false, 'x' => 1]] && $s['a']['deep'][0]['y'] === [['z' => 2]], 'mv_strip_adult: filtert Listen in beliebiger Tiefe, Zähler stimmt');
$tm = (string)file_get_contents($root . '/inc/modules/ghostmovie_tmdb.php'); $pm = (string)file_get_contents($root . '/inc/modules/ghostmovie.php');
t(!preg_match('/include_adult[\'"]?\s*(=>|=)\s*[\'"]?(true|1)/', $tm . $pm), 'Quelltext enthält nirgends include_adult=true');
t(!preg_match('/CREATE TABLE[^;]*(adult|nsfw)/i', $pm) && !preg_match('/darkroom|botsso|nsfw/i', (string)file_get_contents($root . '/ghostmovie.php') . $tm . $pm . (string)file_get_contents($root . '/inc/admin/movie_tab.php')), 'kein Zugriff auf 18+-Module (darkroom/botsso/nsfw), keine 18+-Tabellen');

// ---------- Schlüssel nie in Ausgaben ----------
$reset();
$H['resp'] = fn() => ['code' => 500, 'headers' => [], 'body' => $TOKEN, 'error' => ''];
$r = mv_tmdb_get('movie.detail', ['id' => 5], [], ['now' => $NOW]);
mv_tmdb_get('search.multi', [], ['query' => 'x'], ['now' => $NOW]);
$H['resp'] = fn() => ['code' => 429, 'headers' => [], 'body' => $TOKEN, 'error' => ''];
mv_tmdb_get('movie.detail', ['id' => 6], [], ['now' => $NOW + 100]);
$H['resp'] = fn($m, $u) => $route((string)parse_url($u, PHP_URL_PATH));
mv_tmdb_get('movie.detail', ['id' => 353486], [], ['now' => $NOW + 1000]);
$chk = mv_tmdb_check($NOW + 5000);
$dump = json_encode([$r, $chk]) . json_encode($db->query('SELECT * FROM cache')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM sync_jobs')->fetchAll(PDO::FETCH_ASSOC))
    . json_encode($sdb->query('SELECT * FROM settings')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($sdb->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC)) . (string)@file_get_contents($tmp . '/php-error.log');
t(!str_contains($dump, $TOKEN) && !str_contains($dump, substr($TOKEN, 5, 40)), 'der Schlüssel steht nie in Ergebnissen, Datenbank, Einstellungen, Protokoll oder Fehlerprotokoll');
t(is_file($tmp . '/php-error.log') && str_contains((string)file_get_contents($tmp . '/php-error.log'), 'GhostMovie: TMDB'), 'Fehlerprotokoll bekommt nur Statuscodes („GhostMovie: TMDB HTTP …“)');
$mvTool = (string)file_get_contents($root . '/ghostmovie.php') . (string)file_get_contents($root . '/inc/admin/movie_tab.php') . (string)file_get_contents($root . '/tools/movie-sync.php');
t(!str_contains($mvTool, 'mv_conf(') && substr_count($tm, "['token']") === 2, 'Seite, Admin und Werkzeug lesen den Schlüssel nie selbst (nur mv_conf_state); im Adapter nur zwei Stellen');
t(substr_count($tm, 'net_fetch(') === 1 && substr_count($tm, "'host_ok'") === 1 && substr_count($tm, "'redirects' => 0") === 1 && !preg_match("/'method'\s*=>\s*'(POST|PUT|DELETE|PATCH)/i", $tm) && !str_contains($tm, 'CURLOPT'), 'genau ein Abruf (net_fetch) mit Hostprüfung, ohne Weiterleitungen, ohne schreibende Methoden');
t(substr_count((string)file_get_contents($root . '/ghostmovie.php'), 'net_fetch') === 0, 'die Seite selbst ruft nie ein Netz ab');
// Schlüsselprüfung
$H['calls'] = [];
$H['resp'] = fn() => $ok200('{"success":true}');
$chk = mv_tmdb_check($NOW);
t($chk['ok'] && $chk['msg'] === 'gültig' && str_ends_with($H['calls'][0]['url'], '/3/authentication') && $H['calls'][0]['method'] === 'GET', 'Schlüsselprüfung: GET /authentication → „gültig“');
$H['resp'] = fn() => ['code' => 401, 'headers' => [], 'body' => '{}', 'error' => ''];
$chk = mv_tmdb_check($NOW);
t(!$chk['ok'] && str_starts_with($chk['msg'], 'ungültig') && str_contains($chk['msg'], '401') && !str_contains($chk['msg'], $TOKEN), 'Schlüsselprüfung: 401 → „ungültig (HTTP 401)“');
$H['resp'] = fn() => ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'x'];
$chk = mv_tmdb_check($NOW);
t(!$chk['ok'] && str_contains($chk['msg'], 'nicht geprüft') && str_contains($chk['msg'], 'Netzfehler'), 'Schlüsselprüfung: Netzfehler → „nicht geprüft“');
@unlink($conf); mv_conf(true); $H['calls'] = [];
$chk = mv_tmdb_check($NOW);
t(!$chk['ok'] && !$H['calls'] && str_contains($chk['msg'], 'zugang'), 'Schlüsselprüfung ohne Schlüssel: Hinweis, kein Abruf');
$writeConf($goodConf); mv_conf(true);

// ---------- Statistik, Lauf-Protokoll ----------
$st = mv_api_stats_24h($NOW);
t($st['req'] >= 1 && $st['err'] >= 1 && $st['r429'] >= 1 && $st['hits'] >= 0, 'Abruf-Statistik zählt Anfragen, Fehler und 429 (letzte 24 Stunden)');
$jid = mv_job_start('purge', $NOW); mv_job_end($jid, 'ok', 3, 'Bereinigung', $NOW + 2);
$jobs = mv_last_jobs(3);
t($jobs && $jobs[0]['kind'] === 'purge' && $jobs[0]['status'] === 'ok' && (int)$jobs[0]['n_items'] === 3 && (int)$jobs[0]['finished'] === $NOW + 2, 'Lauf-Protokoll');
t(mv_pause_reason() === '' && mv_enabled(), 'keine Pause im Normalfall');

// ---------- Anhänge, Attribution ----------
$att = mv_attribution_html();
t(str_contains($att, 'TMDB') && str_contains($att, MV_DISCLAIMER_DE) && str_contains($att, MV_DISCLAIMER_EN) && str_contains($att, 'rel="noopener noreferrer"') && !str_contains($att, '<img'), 'Attribution: TMDB-Hinweis, Disclaimer DE+EN, Platzhalter-Text statt Logo-Datei');

// ---------- Konten und Rechte ----------
$role = function (string $name, array $perms) use ($sdb, $tag): int {
    $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]);
    $id = (int)$sdb->lastInsertId();
    foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rMember = $role('MVMitglied', []); $rMgr = $role('MVVerwaltung', ['movie.manage', 'admin.access']); $rAdm = 1;
$U = [];
foreach (['a' => $rMember, 'mgr' => $rMgr, 'adm' => $rAdm] as $k => $rid) {
    $U[$k] = auth_create('mv' . $k . $tag, 'Test-Passwort-123!', $rid, 'MV ' . strtoupper($k));
    $sdb->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $U[$k]]);
}
$user = fn(string $k) => user_load($U[$k]);
t(!in_array('movie.manage', role_permissions($rMember), true) && in_array('movie.manage', role_permissions($rMgr), true), 'Recht movie.manage: nur Verwaltung/Admin, nicht jedes Mitglied');

// ---------- Kommandozeile ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
file_put_contents($tmp . '/pre.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' $GLOBALS["__mv_nosleep"] = true; $GLOBALS["__net_resolve"] = fn($h) => ["93.184.216.34"]; $GLOBALS["__net_http"] = fn($m, $u, $ip, $h, $b) => str_contains($u, "/authentication") ? ["code" => 200, "headers" => [], "body" => "{\"success\":true}", "error" => ""] : ["code" => 404, "headers" => [], "body" => "", "error" => ""];');
$cli = function (string $args, string $confPath = '') use ($tmp, $root, $conf): array { $o = []; exec('GN_TMDB_CONF=' . escapeshellarg($confPath !== '' ? $confPath : $conf) . ' ' . escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($tmp . '/pre.php') . ' ' . escapeshellarg($root . '/tools/movie-sync.php') . ' ' . $args . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; };
[$rc, $out] = $cli('status');
t($rc === 0 && str_contains($out, 'Schlüssel vorhanden: ja') && str_contains($out, 'Zwischenspeicher:') && str_contains($out, '18+: gesperrt') && !str_contains($out, $TOKEN), 'CLI status: Schlüssel „ja“ (nie der Wert), Zahlen, 18+ gesperrt' . ($rc !== 0 ? ' – ' . substr($out, 0, 300) : ''));
[$rc, $out] = $cli('check');
t($rc === 0 && str_contains($out, 'gültig') && !str_contains($out, $TOKEN), 'CLI check: „gültig“, Rückgabe 0, ohne Schlüssel');
[$rc, $out] = $cli('status', $tmp . '/gibtsnicht.env');
t($rc === 1 && str_contains($out, 'Schlüssel vorhanden: nein'), 'CLI status ohne Schlüssel: „nein“, Rückgabe 1');
[$rc, $out] = $cli('check', $tmp . '/gibtsnicht.env');
t($rc === 1 && str_contains($out, 'zugang'), 'CLI check ohne Schlüssel: Hinweis, Rückgabe 1');
[$rc, $out] = $cli('purge');
t($rc === 0 && str_contains($out, 'Bereinigt:'), 'CLI purge läuft');
[$rc, $out] = $cli('quatsch');
t($rc === 2 && str_contains($out, 'Aufruf:'), 'CLI: unbekannter Befehl → Rückgabe 2');
[$rc, $out] = $cli('check extra');
t($rc === 2, 'CLI: überzählige Argumente → Rückgabe 2');
t(str_contains((string)file_get_contents($root . '/tools/movie-sync.php'), "PHP_SAPI !== 'cli'"), 'CLI-Skript ist über den Browser nicht erreichbar');

// ---------- eingebauter PHP-Server: Seite und Zentrale ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__mv_nosleep"] = true; $GLOBALS["__net_resolve"] = fn($h) => ["93.184.216.34"]; $GLOBALS["__net_http"] = fn($m, $u, $ip, $h, $b) => ["code" => 200, "headers" => [], "body" => "{\"success\":true}", "error" => ""];'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if (!in_array($f, ["ghostmovie.php", "admin.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
putenv('GN_TMDB_CONF=' . $conf);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50; $i++) { $f = @fsockopen('127.0.0.1', $port, $en, $es, 0.2); if ($f) { fclose($f); break; } usleep(100000); }
function http(string $method, string $path, string $jar = '', array $post = [], array $hdr = [], bool $csrfHdr = true): array {
    global $port;
    if ($csrfHdr) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr];
    if ($jar !== '') { $o[CURLOPT_COOKIEJAR] = $jar; $o[CURLOPT_COOKIEFILE] = $jar; }
    if ($method === 'POST') $o[CURLOPT_POSTFIELDS] = http_build_query($post);
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; http('GET', '/__testlogin/' . $U[$k], $jar); return $jar; };
$origin = ['Origin: http://127.0.0.1:' . $port];
$dbset = fn(string $k) => (string)site_db()->query("SELECT value FROM settings WHERE key = '" . $k . "'")->fetchColumn();
try {
    $r = http('GET', '/ghostmovie.php');
    $b = $r['body'];
    t($r['code'] === 200 && str_contains($b, 'GhostMovie') && str_contains($b, 'nx-masonry') && preg_match('/cm-card sz-(s|m|l|xl)/', $b) && !str_contains($r['head'], 'GHOSTNODE='), 'ghostmovie.php: Gast sieht die Startseite im 4er-Raster, kein Cookie');
    t(str_contains($b, 'class="hs-side"') && str_contains($b, 'hs-shell') && str_contains($b, 'hubside.css') && str_contains($b, 'hubside.js'), 'Seitenleiste (hubside) links, Inhalt rechts');
    foreach (['filme' => 'Filme', 'serien' => 'Serien', 'anime' => 'Anime', 'kalender' => 'Kalender', 'bibliothek' => 'Bibliothek'] as $v => $label) t(str_contains($b, 'href="ghostmovie.php?v=' . $v . '"') && str_contains($b, '<b>' . $label . '</b>'), 'Seitenleiste: Reiter ' . $label);
    t(str_contains($b, 'aria-current="page"') && substr_count($b, 'aria-current="page"') === 1, 'genau ein aktiver Reiter (aria-current)');
    t(str_contains($b, 'Gerade keine Einträge') && !str_contains($b, 'Datenquelle nicht eingerichtet'), 'mit Schlüssel (hier nur leere Attrappen-Antworten): „Gerade keine Einträge“, nicht „nicht eingerichtet“ (P1b)');
    t(str_contains($b, 'mv-attr') && str_contains($b, 'TMDB') && str_contains($b, MV_DISCLAIMER_DE) && !preg_match('#<img(?![^>]*\ssrc="assets/img/(?:brand|pages)/)#', preg_replace('#<script\b.*?</script>#s', '', $b)), 'Fußzeile mit TMDB-Hinweis und Disclaimer, keine Logo-Datei (nur eigene Menü-Bilder)');
    t(!preg_match('~<img[^>]+src="https?://~i', $b) && !preg_match('~<(link|script)[^>]+(href|src)="https?://~i', $b) && !str_contains($b, 'themoviedb.org/t/p') && !str_contains($b, 'image.tmdb.org'), 'keine externen Bilder/Skripte/Stile (Besucher kontaktieren TMDB nie)');
    t(str_contains($r['head'], 'Content-Security-Policy') && str_contains($r['head'], "object-src 'none'") && str_contains($r['head'], 'nosniff'), 'CSP- und nosniff-Kopf gesetzt');
    t(!preg_match('/\son[a-z]+\s*=/i', preg_replace('/<(script|style)\b.*?<\/\1>/is', '', $b)), 'keine Inline-Ereignis-Handler');
    t(!preg_match('/adult|18\+|🔞|nsfw|erwachsen/i', preg_replace('/<style\b.*?<\/style>/is', '', $b)), '18+: kein Hinweis, kein Menüpunkt im HTML');
    foreach (['kalender', 'bibliothek'] as $v) { $r = http('GET', '/ghostmovie.php?v=' . $v); t($r['code'] === 200 && !str_contains($r['body'], 'kommt in P1b') && str_contains($r['body'], 'mv-attr'), 'Reiter ' . $v . ': eigene Ansicht statt Platzhalter, Fußzeile da'); }
    foreach (['filme', 'serien', 'anime'] as $v) { $r = http('GET', '/ghostmovie.php?v=' . $v); t($r['code'] === 200 && str_contains($r['body'], 'mv-attr') && !str_contains($r['body'], 'kommt in P1b'), 'Reiter ' . $v . ': Katalog (P1b) statt Platzhalter, Fußzeile da'); }
    $r = http('GET', '/ghostmovie.php?img=x'); t($r['code'] === 404, 'ungültige Bildanfrage: 404');
    $r = http('GET', '/ghostmovie.php?v=quellen');
    t($r['code'] === 200 && str_contains($r['body'], 'themoviedb.org') && str_contains($r['body'], '150 Tage') && str_contains($r['body'], 'nie an TMDB'), 'Quellen-Seite: TMDB, 150 Tage, kein Datenfluss an TMDB');
    foreach (['/ghostmovie.php?v=quatsch', '/ghostmovie.php?v[]=filme', '/ghostmovie.php?v=' . rawurlencode('<script>alert(1)</script>'), '/ghostmovie.php?v=..%2f..%2fetc', '/ghostmovie.php?v=kalender&m=9999-99&art[]=x'] as $odd) { $rr = http('GET', $odd); if ($rr['code'] !== 200 || str_contains($rr['body'], 'Warning') || str_contains($rr['body'], 'Fatal') || str_contains($rr['body'], '<script>alert(1)')) t(false, 'seltsame Adresse ' . $odd . ' → 200 ohne Fehler'); }
    t(true, 'unbekannte/seltsame Adressen liefern die Startseite ohne Fehlermeldung oder XSS');
    // ohne Schlüssel
    @unlink($conf);
    $r = http('GET', '/ghostmovie.php');
    t($r['code'] === 200 && str_contains($r['body'], 'Datenquelle nicht eingerichtet') && !str_contains($r['body'], '/etc/ghostnode') && !str_contains($r['body'], 'tmdb.env') && !str_contains($r['body'], 'TMDB_READ_TOKEN'), 'ohne Schlüssel: „Datenquelle nicht eingerichtet“, keine Pfadangaben, kein Absturz');
    $writeConf($goodConf);
    set_setting('movie_enabled', '0');
    $r = http('GET', '/ghostmovie.php');
    t($r['code'] === 200 && str_contains($r['body'], 'ausgeschaltet'), 'ausgeschaltet: Hinweis statt Inhalt'); set_setting('movie_enabled', '1');

    // Zentrale
    $jadm = $login('adm'); $jmgr = $login('mgr'); $ja = $login('a');
    $r = http('GET', '/admin.php?tab=movie', $jadm);
    t($r['code'] === 200 && str_contains($r['body'], 'Schlüssel vorhanden') && str_contains($r['body'], 'Zwischenspeicher') && str_contains($r['body'], 'Verbindung testen') && str_contains($r['body'], 'gesperrt') && str_contains($r['body'], 'Bereinigung jetzt'), 'Admin → GhostMovie: Schlüssel ja/nein, Zwischenspeicher, Test, Bereinigung, 18+ gesperrt');
    t(!str_contains($r['body'], $TOKEN) && !str_contains($r['body'], substr($TOKEN, 5, 40)) && !str_contains($r['body'], 'TMDB_READ_TOKEN'), 'Admin zeigt den Schlüssel nie');
    t(!preg_match('/name="[^"]*adult[^"]*"/i', $r['body']), 'Admin: kein Schalter für 18+');
    $adminPost = fn(string $jar, array $p) => http('POST', '/admin.php', $jar, ['tab' => 'movie'] + $p, $origin);
    $r = $adminPost($jadm, ['action' => 'mv_check']);
    t(in_array($r['code'], [200, 302, 303], true) && str_contains($dbset('movie_last_check'), 'gültig') && !str_contains($dbset('movie_last_check'), $TOKEN), 'Admin: „Verbindung testen“ speichert das Ergebnis (ohne Schlüssel)');
    $r = $adminPost($jadm, ['action' => 'mv_settings']);
    t($dbset('movie_enabled') === '0', 'Admin: ohne Häkchen ist GhostMovie aus');
    $r = $adminPost($jadm, ['action' => 'mv_settings', 'enabled' => '1']);
    t($dbset('movie_enabled') === '1', 'Admin: mit Häkchen wieder an');
    $db->prepare("INSERT INTO cache (k, kind, mtype, scope, body, fetched, expires, stale_until, size) VALUES (?, 'detail', 'movie', 'sfw', '{}', ?, ?, ?, 2)")->execute([hash('sha256', 'adm'), time(), time() + 100, time() + 200]);
    $r = $adminPost($jadm, ['action' => 'mv_cache_clear', 'kind' => 'detail']);
    t((int)$db->query("SELECT COUNT(*) FROM cache WHERE kind = 'detail'")->fetchColumn() === 0, 'Admin: Zwischenspeicher einer Art leeren');
    $r = $adminPost($jadm, ['action' => 'mv_cache_clear', 'kind' => "x'; DROP TABLE cache;--"]);
    t(in_array('cache', db_tables($db), true) && str_contains(urldecode($r['head']), 'error='), 'Admin: ungültige Art wird abgelehnt (kein Einschleusen)');
    $r = $adminPost($jadm, ['action' => 'mv_purge']);
    t(in_array($r['code'], [200, 302, 303], true), 'Admin: Bereinigung jetzt');
    // P1e: Bilder-Modus, Bild-Speicher, Einstufung, Kalender-Wunsch, „Alles löschen“
    $r = $adminPost($jadm, ['action' => 'mv_settings', 'enabled' => '1', 'img_mode' => 'direkt']);
    t(str_contains(urldecode($r['head']), 'error=') && $dbset('movie_img_mode') !== 'direkt', 'Admin: unbekannter Bilder-Modus abgelehnt (kein „direkt von TMDB“)');
    $r = $adminPost($jadm, ['action' => 'mv_settings', 'enabled' => '1', 'img_mode' => 'off', 'img_max_mb' => '10']);
    t(str_contains(urldecode($r['head']), 'error=') && $dbset('movie_img_mode') !== 'off', 'Admin: Bild-Speicher unter 50 MB abgelehnt, nichts gespeichert');
    $r = $adminPost($jadm, ['action' => 'mv_settings', 'enabled' => '1', 'img_mode' => 'off', 'img_max_mb' => '300']);
    t($dbset('movie_img_mode') === 'off' && $dbset('movie_img_max_mb') === '300', 'Admin: Bilder-Modus „aus“ und Bild-Speicher 300 MB gespeichert');
    $r = http('GET', '/ghostmovie.php?img=w185/' . str_repeat('a', 12) . '.jpg'); t($r['code'] === 200 && str_contains($r['head'], 'image/svg+xml'), 'Bilder-Modus aus: nur Platzhalter');
    $r = $adminPost($jadm, ['action' => 'mv_settings', 'enabled' => '1', 'img_mode' => 'proxy', 'img_max_mb' => '2048']);
    $imgd = DATA_DIR . '/cache/movie/img/w185'; @mkdir($imgd, 0700, true); file_put_contents($imgd . '/zzzzzzzzzz.jpg', 'x');
    $r = $adminPost($jadm, ['action' => 'mv_img_clear']);
    t(!is_file($imgd . '/zzzzzzzzzz.jpg'), 'Admin: Bild-Speicher leeren');
    $db->prepare('DELETE FROM media WHERE tmdb_id = 987654')->execute([]);
    $db->prepare("INSERT INTO media (mtype, tmdb_id, title, year, cls, cls_src, fetched) VALUES ('tv', 987654, 'Einstufungs_Test 100%', 2020, '', 'auto', ?)")->execute([time()]);
    $r = http('GET', '/admin.php?tab=movie&mvq=' . rawurlencode('Einstufungs_Test 100%'), $jadm);
    t($r['code'] === 200 && str_contains($r['body'], 'Einstufungs_Test 100%') && str_contains($r['body'], 'kein Anime (automatisch)'), 'Admin: Titelsuche für die Einstufung (Sonderzeichen sicher)');
    $r = http('GET', '/admin.php?tab=movie&mvq=987654', $jadm); t(str_contains($r['body'], 'Einstufungs_Test'), 'Admin: Suche über die TMDB-Nummer');
    $r = $adminPost($jadm, ['action' => 'mv_class_set', 'mtype' => 'tv', 'id' => '987654', 'cls' => 'anime']);
    t((string)$db->query('SELECT cls FROM class_override WHERE tmdb_id = 987654')->fetchColumn() === 'anime', 'Admin: Einstufung von Hand gesetzt');
    $r = http('GET', '/admin.php?tab=movie&mvq=987654', $jadm); t(str_contains($r['body'], 'Anime (von Hand)'), 'Admin: zeigt „von Hand“');
    $r = $adminPost($jadm, ['action' => 'mv_class_set', 'mtype' => 'tv', 'id' => '987654', 'cls' => 'auto']);
    t((int)$db->query('SELECT COUNT(*) FROM class_override WHERE tmdb_id = 987654')->fetchColumn() === 0, 'Admin: Korrektur aufgehoben (automatisch)');
    foreach ([['mtype' => 'x', 'id' => '5', 'cls' => 'anime'], ['mtype' => 'tv', 'id' => '0', 'cls' => 'anime'], ['mtype' => 'tv', 'id' => '5', 'cls' => 'adult']] as $bad) { $r = $adminPost($jadm, ['action' => 'mv_class_set'] + $bad); t(str_contains(urldecode($r['head']), 'error='), 'Admin: ungültige Einstufung abgelehnt (' . json_encode($bad) . ')'); }
    set_setting('movie_sync_req', '');
    $r = $adminPost($jadm, ['action' => 'mv_cal_req']);
    t((int)$dbset('movie_sync_req') > 0, 'Admin: „Kalender jetzt aktualisieren“ setzt den Wunsch'); set_setting('movie_sync_req', '');
    $r = $adminPost($jadm, ['action' => 'mv_wipe', 'confirm' => 'nein']);
    t(str_contains(urldecode($r['head']), 'error=') && (int)$db->query('SELECT COUNT(*) FROM media')->fetchColumn() >= 0, 'Admin: „Alles löschen“ ohne Bestätigung abgelehnt');
    $db->prepare('INSERT INTO class_override (mtype, tmdb_id, cls, by_uid, created) VALUES (?, ?, ?, 0, ?)')->execute(['tv', 987655, 'anime', time()]);
    $db->prepare("INSERT INTO media (mtype, tmdb_id, title, year, cls, cls_src, fetched) VALUES ('movie', 987656, 'Wipe', 2020, '', 'auto', ?)")->execute([time()]);
    $db->prepare("INSERT INTO cache (k, kind, mtype, scope, body, fetched, expires, stale_until, size) VALUES (?, 'detail', 'movie', 'sfw', '{}', ?, ?, ?, 2)")->execute([hash('sha256', 'wipe'), time(), time() + 100, time() + 200]);
    $db->prepare("INSERT INTO release_events (mtype, tmdb_id, rtype, rdate, title) VALUES ('movie', 987656, 3, '2027-01-01', 'Wipe')")->execute([]);
    $r = $adminPost($jadm, ['action' => 'mv_wipe', 'confirm' => 'LÖSCHEN']);
    $cnt = fn(string $tb) => (int)$db->query('SELECT COUNT(*) FROM ' . $tb)->fetchColumn();
    t($cnt('cache') === 0 && $cnt('media') === 0 && $cnt('release_events') === 0 && $cnt('availability') === 0 && $cnt('providers') === 0, 'Admin: „Alle TMDB-Inhalte löschen“ leert Zwischenspeicher, Index, Kalender');
    t($cnt('class_override') >= 1 && $cnt('sync_jobs') >= 0, 'Admin: eigene Einstufungen bleiben beim Löschen erhalten');
    $db->exec('DELETE FROM class_override');
    t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostMovie: alle TMDB-Inhalte gelöscht'")->fetchColumn() >= 1, 'Löschen aller TMDB-Inhalte steht im Protokoll');
    t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action IN ('GhostMovie: Verbindung geprüft', 'GhostMovie: Einstellungen gespeichert', 'GhostMovie: Zwischenspeicher geleert', 'GhostMovie: Bereinigung')")->fetchColumn() >= 5, 'jede Admin-Aktion steht im Protokoll');
    $r = http('GET', '/admin.php?tab=movie', $jmgr);
    t($r['code'] === 200 && str_contains($r['body'], 'Schlüssel vorhanden'), 'Verwaltung mit movie.manage sieht die Karte');
    $r = $adminPost($jmgr, ['action' => 'mv_settings']);
    t($dbset('movie_enabled') === '0', 'Verwaltung mit movie.manage darf Schalter ändern'); set_setting('movie_enabled', '1');
    $r = http('GET', '/admin.php?tab=movie', $ja);
    t(!str_contains($r['body'], 'Schlüssel vorhanden') && !str_contains($r['body'], 'Verbindung testen'), 'Mitglied ohne Recht sieht die Karte nicht');
    foreach (['mv_settings', 'mv_check', 'mv_purge', 'mv_cache_clear', 'mv_img_clear', 'mv_cal_req', 'mv_class_set', 'mv_wipe'] as $act) { $r = $adminPost($ja, ['action' => $act]); t($r['code'] === 403, 'Mitglied ohne Recht: ' . $act . ' → 403'); }
    t($dbset('movie_enabled') === '1', 'Mitglied konnte nichts ändern');
    $r = http('POST', '/admin.php', $jadm, ['tab' => 'movie', 'action' => 'mv_settings'], ['Origin: https://evil.example']);
    t($r['code'] === 403 && $dbset('movie_enabled') === '1', 'Admin-Aktion von fremder Herkunft: 403');
} finally {
    if (isset($proc) && is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
}
t(!str_contains((string)@file_get_contents($tmp . '/srv.log'), 'Fatal') && !str_contains((string)@file_get_contents($tmp . '/srv.log'), 'Warning'), 'Server-Protokoll ohne Fehler/Warnungen' . (str_contains((string)@file_get_contents($tmp . '/srv.log'), 'Warning') ? ' – ' . substr((string)file_get_contents($tmp . '/srv.log'), -300) : ''));

$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (in_array(basename($f), ['.', '..'], true)) continue; is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f); } @rmdir($d); };
if (!getenv('MV_TEST_KEEP')) $rm($tmp);
echo "\n" . ($n - $fails) . ' von ' . $n . " Tests ok (" . $engine . ")\n";
if ($fails) { echo $fails . " FEHLGESCHLAGEN\n"; exit(1); }
