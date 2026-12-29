<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 🎬 GhostMovie P1c „Release-Kalender“ (inc/modules/ghostmovie_cal.php, ghostmovie.php?v=kalender, ?feed=ics, tools/movie-sync.php kalender) – NUR mit Fixtures/Attrappen:
 * TMDB wird über $GLOBALS['__net_http'] ersetzt (nie ein echter Abruf, nie ein echter Schlüssel).
 *   php tools/tests/movie_calendar_test.php            (SQLite)
 *   php tools/ci/my.php tools/tests/movie_calendar_test.php   (MySQL/MariaDB, GN_TEST_MYSQL_*)
 * Geprüft: Migration v3 (auch ohne v2, idempotent), Datumsrandfälle (Europe/Berlin, Sommerzeit, Schaltjahr, Jahreswechsel, ungültige/unvollständige Daten, Mitternachts-Zeitstempel),
 * Region DE/Plaketten, Dubletten, Verschiebung/Rückverschiebung/Wegfall, Serie+Folgen, Anime-Erkennung, 18+ (nie gespeichert), Lauf (Abbruch bei 429, nur GET, include_adult=false),
 * Filter, Ansicht (XSS, ungültige Eingaben), ICS (ganztägig, DTEND exklusiv, stabile UID, keine Einschleusung, Zeilenlänge), Bereinigung, Kommandozeile, Seite über HTTP.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmvc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostmovie_cal.php';
$GLOBALS['__mv_nosleep'] = true;
$GLOBALS['__mv_web'] = true;
ini_set('error_log', $tmp . '/php-error.log');

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = mv_db();
$NOW = (int)strtotime('2026-12-18 12:00:00');   // Berlin
$TODAY = '2026-12-18';
$fx = $root . '/tools/tests/fixtures/movie';
$fixture = fn(string $f) => (string)file_get_contents($fx . '/' . $f);
$TOKEN = 'eyJhbGciOiJIUzI1NiJ9.' . str_repeat('QkNEdGVzdA', 8) . '.sig-_TESTONLY' . bin2hex(random_bytes(3));
$conf = $tmp . '/tmdb.env';
putenv('GN_TMDB_CONF=' . $conf);
file_put_contents($conf, "TMDB_READ_TOKEN='" . $TOKEN . "'\n"); chmod($conf, 0640);
foreach (['movie_enabled' => '1', 'movie_backoff_until' => '0', 'maintenance' => '0'] as $k => $v) set_setting($k, $v);
$rows = fn(string $where = '1=1') => $db->query('SELECT * FROM release_events WHERE ' . $where . ' ORDER BY rdate, rtype, id')->fetchAll(PDO::FETCH_ASSOC);
$one = fn(string $where) => ($rows($where)[0] ?? null);
auth_create('mvc' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'MVC Admin');   // damit die Ersteinrichtung nicht umleitet
$wipe = function () use ($db) { $db->exec('DELETE FROM release_events'); $db->exec('DELETE FROM sync_jobs'); $db->exec('DELETE FROM cache'); set_setting('movie_backoff_until', '0'); };

// ---------- Migration v3 ----------
$tables = db_tables($db);
t(in_array('release_events', $tables, true), 'Tabelle release_events angelegt (' . $engine . ')');
$cols = db_columns($db, 'release_events');
t(!preg_match('/adult|nsfw|18/i', implode(' ', $cols)) && in_array('at_utc', $cols, true) && in_array('prev_date', $cols, true), 'keine 18+-Spalte; at_utc und prev_date vorhanden');
$db->exec('DROP TABLE release_events'); $db->exec('PRAGMA user_version = 1');
mv_migrate($db); mv_migrate($db);
t(in_array('release_events', db_tables($db), true) && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 3, 'Migration v3 läuft auch ohne v2 und ist wiederholbar');
t(count(array_intersect(['cache', 'api_stats', 'sync_jobs'], db_tables($db))) === 3, 'v1-Tabellen unberührt');

// ---------- Datumslogik ----------
t(mv_cal_parse_date('2026-12-24T00:00:00.000Z') === '2026-12-24' && mv_cal_parse_date('2026-12-24T23:00:00.000Z') === '2026-12-24' && mv_cal_parse_date('2026-12-24') === '2026-12-24', 'Datumsteil wird nie umgerechnet (auch 23:00Z bleibt der Tag)');
foreach (['2026', '2026-05', '2026-02-30', '2027-02-29', '2026-13-01', '', 'morgen', '0000-00-00', '2026-12-24x'] as $bad) if (mv_cal_parse_date($bad) !== null) t(false, 'ungültiges Datum „' . $bad . '“ abgelehnt');
t(mv_cal_parse_date('2028-02-29') === '2028-02-29' && mv_cal_parse_date(null) === null && mv_cal_parse_date(20261224) === null && mv_cal_parse_date([]) === null, 'ungültige/unvollständige Daten → null (Schaltjahr gültig, falsche Typen null)');
t(mv_cal_today(strtotime('2026-07-01 22:30:00 UTC')) === '2026-07-02' && mv_cal_today(strtotime('2026-07-01 21:59:59 UTC')) === '2026-07-01', 'heute: Sommerzeit (UTC+2) – 22:00 UTC ist schon der nächste Berliner Tag');
t(mv_cal_today(strtotime('2026-12-31 23:00:00 UTC')) === '2027-01-01' && mv_cal_today(strtotime('2026-12-31 22:59:59 UTC')) === '2026-12-31', 'heute: Winterzeit (UTC+1), Jahreswechsel');
t(mv_cal_today(strtotime('2026-03-29 00:59:59 UTC')) === '2026-03-29' && mv_cal_today(strtotime('2026-03-28 23:00:00 UTC')) === '2026-03-29', 'heute: Tag der Zeitumstellung (März)');
t(mv_cal_add_days('2026-03-28', 1) === '2026-03-29' && mv_cal_add_days('2026-03-28', 2) === '2026-03-30' && mv_cal_diff('2026-03-28', '2026-03-30') === 2 && mv_cal_diff('2026-10-24', '2026-10-26') === 2, 'Tagesrechnung über die Zeitumstellung (kein 23/25-Stunden-Fehler)');
t(mv_cal_add_days('2028-02-28', 1) === '2028-02-29' && mv_cal_add_days('2027-02-28', 1) === '2027-03-01' && mv_cal_add_days('2026-12-31', 1) === '2027-01-01' && mv_cal_add_days('2027-01-01', -1) === '2026-12-31', 'Schaltjahr und Jahreswechsel');
t(mv_cal_countdown('2026-12-18', $TODAY) === 'heute' && mv_cal_countdown('2026-12-19', $TODAY) === 'morgen' && mv_cal_countdown('2026-12-17', $TODAY) === 'gestern' && mv_cal_countdown('2026-12-28', $TODAY) === 'in 10 Tagen' && mv_cal_countdown('2026-12-08', $TODAY) === 'vor 10 Tagen', 'Countdown in ganzen Tagen');
t(mv_cal_window($NOW) === ['2026-12-04', '2027-06-16'], 'Fenster −14 … +180 Tage (Berlin)');
t(mv_cal_month_shift('2026-12', 1) === '2027-01' && mv_cal_month_shift('2027-01', -1) === '2026-12' && mv_cal_month_shift('2026-03', 1) === '2026-04' && mv_cal_month_shift('2028-01', -1) === '2027-12', 'Monat vor/zurück (Jahreswechsel)');
t(mv_cal_month('2026-13', $TODAY) === '2026-12' && mv_cal_month('quatsch', $TODAY) === '2026-12' && mv_cal_month(['x'], $TODAY) === '2026-12' && mv_cal_month('1999-01', $TODAY) === '2026-12' && mv_cal_month('2027-02', $TODAY) === '2027-02', 'Monatsparameter geprüft (ungültig/weit weg → aktueller Monat)');
t(mv_cal_is_anime([16], 'ja', []) && mv_cal_is_anime([16, 18], 'en', ['JP']) && !mv_cal_is_anime([16], 'en', ['US']) && !mv_cal_is_anime([28], 'ja', ['JP']), 'Anime = Animation und (Japanisch oder Herkunft JP)');

// ---------- Film: Typen, Regionen, Dubletten ----------
$wipe();
$m = json_decode($fixture('cal_movie_5001.json'), true);
$cnt = mv_cal_ingest_movie($m, $NOW);
$k3 = $one("mtype = 'movie' AND tmdb_id = 5001 AND rtype = 3"); $k4 = $one('tmdb_id = 5001 AND rtype = 4'); $k5 = $one('tmdb_id = 5001 AND rtype = 5'); $k2 = $one('tmdb_id = 5001 AND rtype = 2');
t($cnt === 4 && count($rows()) === 4, 'Film: je Typ eine Zeile (Kino, Digital, Disc, Kino begrenzt) – ungültige Termine (30. Februar, nur „2027“) gibt es nicht');
t($k3 && $k3['rdate'] === '2026-12-24' && $k3['rregion'] === 'DE' && $k3['regions'] === 'DE,FR,US' && (int)$k3['all_day'] === 1 && $k3['at_utc'] === null, 'Kino: Hauptdatum Deutschland, Plaketten DE,FR,US, ganztägig, keine Uhrzeit (at_utc leer)');
t($k4 && $k4['rdate'] === '2027-02-02' && $k5 && $k5['rdate'] === '2027-03-05', 'Digital und Disc mit deutschem Datum – nicht mit Kino vermischt');
t($k2 && $k2['rregion'] === 'FR' && $k2['regions'] === 'FR', 'Kino (begrenzt) nur in FR: Hauptland FR');
t($k3['status'] === 'announced' && $k3['title'] === 'Kalenderfilm Eins' && (int)$k3['is_anime'] === 0, 'Status „announced“, kein Anime');
mv_cal_ingest_movie($m, $NOW + 3600); mv_cal_ingest_movie($m, $NOW + 7200);
t(count($rows()) === 4, 'Dubletten: dreimal übernehmen = weiter 4 Zeilen');
$de = mv_cal_events(['art' => 'alle', 'land' => 'de'], '2026-12-01', '2027-04-01');
$all = mv_cal_events(['art' => 'alle', 'land' => 'alle'], '2026-12-01', '2027-04-01');
t(count($de) === 3 && count($all) === 4, 'Land „Deutschland“ blendet Termine ohne DE aus, „Alle Länder“ zeigt sie');
t(count(mv_cal_events(['art' => 'alle', 'land' => 'de', 'typ' => 'kino'], '2026-12-01', '2027-04-01')) === 1 && count(mv_cal_events(['art' => 'alle', 'land' => 'alle', 'typ' => 'kino'], '2026-12-01', '2027-04-01')) === 2, 'Filter „Termin“: Kino = Typ 2+3');
t(count(mv_cal_events(['art' => 'serien', 'land' => 'alle'], '2026-12-01', '2027-04-01')) === 0 && count(mv_cal_events(['art' => 'filme', 'land' => 'de'], '2026-12-01', '2027-04-01')) === 3 && count(mv_cal_events(['art' => 'anime', 'land' => 'alle'], '2026-12-01', '2027-04-01')) === 0, 'Filter „Art“: Filme/Serien/Anime');
// Datum außerhalb des Rahmens wird nicht angelegt
$far = $m; $far['id'] = 5010; $far['release_dates'] = ['results' => [['iso_3166_1' => 'DE', 'release_dates' => [['type' => 3, 'release_date' => '2031-01-01T00:00:00.000Z'], ['type' => 4, 'release_date' => '2020-01-01T00:00:00.000Z']]]]];
t(mv_cal_ingest_movie($far, $NOW) === 0 && !$rows('tmdb_id = 5010'), 'Termine weit in Zukunft/Vergangenheit werden nicht gespeichert');
// ohne release_dates: Hauptdatum bzw. „ohne Termin“
$plain = ['id' => 5011, 'title' => 'Nur Hauptdatum', 'status' => 'Planned', 'release_date' => '2026-12-30', 'genres' => []];
mv_cal_ingest_movie($plain, $NOW); $pl = $one('tmdb_id = 5011');
t($pl && $pl['rtype'] == 3 && $pl['rdate'] === '2026-12-30' && $pl['regions'] === '', 'ohne release_dates: Hauptdatum als Kino ohne Land');
mv_cal_ingest_movie(['id' => 5012, 'title' => 'Gerücht', 'status' => 'Rumored', 'release_date' => '', 'genres' => []], $NOW); $ru = $one('tmdb_id = 5012');
t($ru && $ru['status'] === 'unknown' && $ru['rdate'] === '', 'Gerücht ohne Datum: Status „unknown“');
$un = mv_cal_unknown(['art' => 'alle', 'land' => 'de']);
t(count($un) === 1 && $un[0]['title'] === 'Gerücht' && !array_filter(mv_cal_events(['art' => 'alle', 'land' => 'alle'], '2000-01-01', '2100-01-01'), fn($r) => $r['rdate'] === ''), '„Ohne Termin“: nur in der eigenen Liste, nie im Raster');

// ---------- Verschiebung ----------
$base = ['mtype' => 'movie', 'tmdb_id' => 5020, 'season' => 0, 'episode' => 0, 'rtype' => 3, 'rdate' => '2027-01-15T00:00:00.000Z', 'rregion' => 'DE', 'regions' => ['DE'], 'title' => 'Wanderfilm', 'genres' => [], 'lang' => 'en'];
t(mv_cal_upsert($base, $NOW) === 'new' && mv_cal_upsert($base, $NOW + 60) === 'same', 'neu → gleich');
t(mv_cal_upsert(['rdate' => '2027-02-12'] + $base, $NOW + 120) === 'moved', 'neues Datum → „moved“');
$r = $one('tmdb_id = 5020');
t($r['status'] === 'moved' && $r['prev_date'] === '2027-01-15' && $r['rdate'] === '2027-02-12' && (int)$r['moved_at'] === $NOW + 120, 'verschoben: prev_date bleibt sichtbar, Zeitpunkt gemerkt');
t(mv_cal_upsert(['rdate' => '2027-03-05'] + $base, $NOW + 180) === 'moved' && $one('tmdb_id = 5020')['prev_date'] === '2027-02-12', 'zweite Verschiebung: prev_date = letzter Stand');
t(mv_cal_upsert(['rdate' => '2027-02-12'] + $base, $NOW + 240) === 'moved' && $one('tmdb_id = 5020')['prev_date'] === '2027-03-05', 'Verschiebung zurück');
mv_cal_upsert(['rdate' => '2027-03-05'] + $base, $NOW + 250); mv_cal_upsert(['rdate' => '2027-02-12'] + $base, $NOW + 260);
mv_cal_upsert(['rdate' => ''] + $base, $NOW + 300);
$r = $one('tmdb_id = 5020');
t($r['status'] === 'unknown' && $r['rdate'] === '' && $r['prev_date'] === '2027-02-12', 'Termin fällt weg: „unknown“, alter Termin als prev_date');
mv_cal_upsert(['rdate' => '2027-04-01'] + $base, $NOW + 360);
$r = $one('tmdb_id = 5020');
t($r['status'] === 'announced' && $r['rdate'] === '2027-04-01' && $r['prev_date'] === '' && count($rows('tmdb_id = 5020')) === 1, 'Termin erstmals wieder bekannt: „announced“, weiter eine Zeile');
t(mv_cal_upsert(['rdate' => '2027-04-01', 'tmdb_status' => 'Released'] + $base, $NOW + 400) === 'changed' && $one('tmdb_id = 5020')['status'] === 'confirmed', 'Status „Released“ → bestätigt');
// angezeigter Status am Tag selbst
$ev = ['status' => 'announced', 'rdate' => '2026-12-18']; $ev2 = ['status' => 'moved', 'rdate' => '2026-12-18'];
t(mv_cal_eff_status($ev, $TODAY) === 'confirmed' && mv_cal_eff_status($ev, '2026-12-17') === 'announced' && mv_cal_eff_status($ev2, $TODAY) === 'moved', 'Anzeige: am Termintag bestätigt, „verschoben“ bleibt');

// ---------- 18+ ----------
$wipe();
$ad = json_decode($fixture('cal_movie_5002_adult.json'), true);
t(mv_cal_ingest_movie($ad, $NOW) === 0 && !$rows(), '18+: Film mit „adult“ wird nie gespeichert');
t(mv_cal_upsert(['adult' => true] + $base, $NOW) === 'skip' && mv_cal_upsert(['adult' => 'true'] + $base, $NOW) === 'skip' && !$rows(), '18+: Termin mit „adult“-Merkmal wird verworfen');
t(mv_cal_ingest_tv(['id' => 6999, 'name' => 'X', 'adult' => true, 'first_air_date' => '2026-12-20', 'genres' => []], null, $NOW) === 0 && !$rows(), '18+: Serie mit „adult“ nie gespeichert');
t(MV_ADULT_ENABLED === false, 'MV_ADULT_ENABLED bleibt false');

// ---------- Serie: Start, Folgen, Anime ----------
$tv = json_decode($fixture('cal_tv_6001.json'), true); $sn = json_decode($fixture('cal_tv_6001_season1.json'), true);
$c = mv_cal_ingest_tv($tv, $sn, $NOW);
$st = $one('tmdb_id = 6001 AND rtype = 10'); $eps = $rows('tmdb_id = 6001 AND rtype = 11');
t($st && $st['rdate'] === '2026-12-20' && $st['rregion'] === 'JP' && $st['regions'] === '' && (int)$st['is_anime'] === 1 && str_contains($st['sub'], 'Erstausstrahlung (JP)'), 'Serienstart: Erstausstrahlung im Herkunftsland JP, Anime erkannt, keine deutsche Region');
t(count($eps) === 3 && $eps[0]['episode'] == 2 && $eps[1]['rdate'] === '2026-12-27' && $eps[2]['rdate'] === '2027-01-03', 'Folgen 2–4 (Folge 1 = Serienstart, nächste/letzte Folge + Staffel ohne Dubletten)');
t(str_contains($eps[1]['sub'], 'S01E03'), 'Folgentext „S01E03 · …“');
mv_cal_ingest_tv($tv, $sn, $NOW + 10);
t(count($rows('tmdb_id = 6001')) === 4, 'Serie erneut übernommen: keine Dubletten');
t(mv_cal_ingest_tv(['id' => 6002, 'name' => 'Ohne Datum', 'genres' => []], null, $NOW) === 0 && !$rows('tmdb_id = 6002'), 'Serie ohne Datum: kein Platzhalter');
t(count(mv_cal_events(['art' => 'anime', 'land' => 'de'], '2026-12-01', '2027-02-01')) === 4 && count(mv_cal_events(['art' => 'filme', 'land' => 'de'], '2026-12-01', '2027-02-01')) === 0, 'Serienzeilen erscheinen auch bei „Deutschland“ (Herkunftsland-Termine), Anime-Filter findet sie');

// ---------- Lauf mit Attrappe ----------
$wipe();
$H = ['calls' => [], 'mode' => 'ok'];
$GLOBALS['__net_resolve'] = fn($h) => ['93.184.216.34'];
$ok200 = fn(string $b) => ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => $b, 'error' => ''];
$GLOBALS['__net_http'] = function ($method, $url, $ip, $headers, $body) use (&$H, $fixture, $ok200) {
    $H['calls'][] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
    $p = (string)parse_url($url, PHP_URL_PATH);
    if ($H['mode'] === '429' && str_contains($p, '/movie/')) return ['code' => 429, 'headers' => ['retry-after' => '60'], 'body' => '', 'error' => ''];
    return match (true) {
        str_contains($p, '/discover/movie') => $ok200($fixture('cal_discover_movie.json')),
        str_contains($p, '/discover/tv') => $ok200($fixture('cal_discover_tv.json')),
        str_contains($p, '/movie/5001') => $ok200($fixture('cal_movie_5001.json')),
        str_contains($p, '/movie/5002') => $ok200($fixture('cal_movie_5002_adult.json')),
        str_contains($p, '/tv/6001/season/1') => $ok200($fixture('cal_tv_6001_season1.json')),
        str_contains($p, '/tv/6001') => $ok200($fixture('cal_tv_6001.json')),
        default => $ok200('{"results":[],"page":1,"total_pages":1}'),
    };
};
$res = mv_cal_run('fenster', ['now' => $NOW]);
t($res['ok'] && $res['items'] > 0 && count($rows("tmdb_id = 5001")) === 4 && count($rows('tmdb_id = 6001')) === 4, 'Lauf „fenster“: Film und Serie übernommen');
t(!$rows('tmdb_id = 5002'), '18+: „adult“ aus der Discover-Liste und Direkt-Abruf nie gespeichert');
$methods = array_unique(array_column($H['calls'], 'method')); $urls = implode("\n", array_column($H['calls'], 'url'));
t($methods === ['GET'] && !str_contains($urls, 'api_key') && !str_contains($urls, $TOKEN), 'nur GET, kein Schlüssel in Adressen');
$dis = array_filter(array_column($H['calls'], 'url'), fn($u) => str_contains($u, '/discover/'));
t($dis && count(array_filter($dis, fn($u) => str_contains($u, 'include_adult=false'))) === count($dis) && count(array_filter($dis, fn($u) => str_contains($u, 'region=DE') || str_contains($u, '/discover/tv'))) === count($dis), 'Discover: immer include_adult=false, Filme mit region=DE');
t(count(array_filter($dis, fn($u) => str_contains($u, 'with_release_type=2%7C3'))) >= 1 && count(array_filter($dis, fn($u) => str_contains($u, 'with_release_type=4'))) >= 1, 'Filme je Typgruppe (Kino/Digital/Disc/TV) abgefragt');
$j = mv_last_jobs(1)[0];
t($j['kind'] === 'cal-fenster' && $j['status'] === 'ok' && (int)$j['n_items'] === $res['items'] && mv_cal_last_run() === $NOW, 'Lauf-Protokoll: Art, ok, Anzahl; letzter Abgleich');
$before = count($rows());
$H['calls'] = [];
mv_cal_run('fenster', ['now' => $NOW + 100]);
t(count($rows()) === $before && count($H['calls']) === 0, 'zweiter Lauf: keine Dubletten, alles aus dem Zwischenspeicher');
// Verschiebung über neuen Abruf
$moved = json_decode($fixture('cal_movie_5001.json'), true);
foreach ($moved['release_dates']['results'] as &$cc) if ($cc['iso_3166_1'] === 'DE') $cc['release_dates'][0]['release_date'] = '2027-01-07T00:00:00.000Z';
unset($cc);
t(mv_cal_ingest_movie($moved, $NOW + 200) >= 1 && $one('tmdb_id = 5001 AND rtype = 3')['status'] === 'moved' && $one('tmdb_id = 5001 AND rtype = 3')['prev_date'] === '2026-12-24', 'Verschiebung aus neuer Antwort: Status „moved“, prev_date');
// 429 → Abbruch
$wipe(); $H['mode'] = '429'; $H['calls'] = [];
$res = mv_cal_run('fenster', ['now' => $NOW]);
$j = mv_last_jobs(1)[0];
t(!$res['ok'] && $j['status'] === 'abbruch' && !$rows() && (int)setting('movie_backoff_until', '0') > $NOW, 'HTTP 429: Lauf bricht ab, Pause wird gemerkt, nichts Halbes gespeichert');
$H['mode'] = 'ok'; set_setting('movie_backoff_until', '0'); $wipe();
$res = mv_cal_run('schnell', ['now' => $NOW]);
t($res['ok'] && mv_last_jobs(1)[0]['kind'] === 'cal-schnell' && str_contains(implode("\n", array_column($H['calls'], 'url')), '/movie/upcoming') && str_contains(implode("\n", array_column($H['calls'], 'url')), '/tv/on_the_air'), 'Lauf „schnell“: bald im Kino und laufende Serien');
// ohne Schlüssel
unlink($conf); mv_conf(true); $wipe(); $H['calls'] = [];
$res = mv_cal_run('schnell', ['now' => $NOW]);
t(!$res['ok'] && mv_last_jobs(1)[0]['status'] === 'abbruch' && !$rows(), 'ohne Schlüssel: Abbruch ohne Abruf');
file_put_contents($conf, "TMDB_READ_TOKEN='" . $TOKEN . "'\n"); chmod($conf, 0640); mv_conf(true);

// ---------- Ansicht ----------
$wipe();
mv_cal_ingest_movie(json_decode($fixture('cal_movie_5001.json'), true), $NOW);
mv_cal_ingest_tv($tv, $sn, $NOW);
mv_cal_upsert(['mtype' => 'movie', 'tmdb_id' => 5030, 'rtype' => 3, 'rdate' => '2026-12-24', 'rregion' => 'DE', 'regions' => ['DE'], 'title' => '<img src=x onerror=alert(1)> "Böse" & Co', 'genres' => []], $NOW);
foreach ([2, 3, 4] as $i) mv_cal_upsert(['mtype' => 'movie', 'tmdb_id' => 5040 + $i, 'rtype' => 3, 'rdate' => '2026-12-24', 'rregion' => 'DE', 'regions' => ['DE'], 'title' => 'Zusatz ' . $i, 'genres' => []], $NOW);
$html = mv_cal_view_html(['m' => '2026-12'], $NOW);
t(str_contains($html, 'Dezember 2026') && str_contains($html, 'Kalenderfilm Eins') && str_contains($html, 'Kalenderserie') && str_contains($html, 'aria-current="date"'), 'Ansicht: Monat, Titel, heute markiert');
t(!str_contains($html, '<img src=x') && str_contains($html, '&lt;img src=x'), 'Ansicht: Titel werden maskiert (kein XSS)');
t(str_contains($html, '<table class="mv-cgrid"') && str_contains($html, 'scope="col"') && str_contains($html, 'aria-labelledby="mvMonth"') && str_contains($html, 'weitere'), 'Raster als Tabelle mit Kopfzellen, „weitere“ bei vielen Terminen');
t(!str_contains($html, 'T00:00') && !preg_match('/\b\d{1,2}:\d{2}\s*Uhr\b.*Kalenderfilm/s', $html) && str_contains($html, 'ohne Uhrzeit'), 'keine erfundene Uhrzeit bei Terminen');
t(str_contains($html, 'Digital heißt') && str_contains($html, 'kein Abo-Start'), 'Legende: Digital ist kein Abo-Start');
$ha = mv_cal_view_html(['m' => '2026-12', 'art' => 'anime'], $NOW);
t(str_contains($ha, 'Kalenderserie') && !str_contains($ha, 'Kalenderfilm Eins'), 'Filter Anime');
$hm = mv_cal_view_html(['m' => '2027-01', 'art' => 'serien'], $NOW);
t(str_contains($hm, 'Januar 2027') && str_contains($hm, 'S01E04') && str_contains($hm, 'ghostmovie.php?v=kalender'), 'Monatswechsel Januar 2027, Folgen sichtbar');
$hk = mv_cal_view_html(['a' => 'kommend'], $NOW);
t(str_contains($hk, 'Kommende Releases') && str_contains($hk, 'in 6 Tagen'), 'Ansicht „Kommende Releases“ mit Countdown');
$hv = mv_cal_view_html(['art' => ['x'], 'typ' => '<x>', 'land' => ['a'], 'm' => ['1'], 'a' => ['b']], $NOW);
t(str_contains($hv, 'Dezember 2026') && !str_contains($hv, '<x>'), 'Ungültige/Array-Parameter fallen auf die Vorgabe zurück');
$he = (function () use ($wipe, $NOW) { $wipe(); return mv_cal_view_html([], $NOW); })();
t(str_contains($he, 'Keine Termine') && str_contains($he, 'Noch kein Abgleich'), 'leere Datenbank: freundlicher Hinweis');
$hmov = (function () use ($TOKEN, $NOW) { return mv_cal_view_html([], $NOW); })();
t(!str_contains($hmov, $TOKEN) && !preg_match('/adult|18\+|🔞|nsfw/i', $hmov), 'Ansicht: kein Schlüssel, kein 18+-Hinweis');

// ---------- ICS ----------
$wipe();
mv_cal_ingest_movie(json_decode($fixture('cal_movie_5001.json'), true), $NOW);
mv_cal_upsert(['mtype' => 'movie', 'tmdb_id' => 5050, 'rtype' => 3, 'rdate' => '2026-12-31', 'rregion' => 'DE', 'regions' => ['DE'], 'title' => "Böse\r\nBEGIN:VEVENT\r\nATTENDEE:mailto:x@example.org; Ä,;\\ " . str_repeat('lang ', 40), 'genres' => []], $NOW);
$vev = fn(string $x): int => preg_match_all('/^BEGIN:VEVENT\r$/m', $x);
$ics = mv_cal_ics(['art' => 'alle', 'land' => 'de'], $NOW);
t(str_starts_with($ics, "BEGIN:VCALENDAR\r\n") && str_ends_with($ics, "END:VCALENDAR\r\n") && !preg_match('/(?<!\r)\n/', $ics), 'ICS: CRLF, Rahmen');
t($vev($ics) === substr_count($ics, "\r\nEND:VEVENT") && $vev($ics) === 4, 'ICS: 4 Termine (3 Filmtypen DE + Zusatz)');
t(str_contains($ics, "DTSTART;VALUE=DATE:20261224\r\nDTEND;VALUE=DATE:20261225\r\n") && str_contains($ics, "DTSTART;VALUE=DATE:20261231\r\nDTEND;VALUE=DATE:20270101\r\n"), 'ICS: ganztägig, DTEND = Folgetag (auch über den Jahreswechsel)');
t(!preg_match('/DTSTART:|T\d{6}Z?\r\n(?=.*DTEND)/s', preg_replace('/(DTSTAMP|LAST-MODIFIED):[^\r]*\r\n/', '', $ics)) && !str_contains($ics, 'TZID'), 'ICS: keine Uhrzeit-Termine, keine Zeitzonen');
t(!preg_match('/^ATTENDEE/m', $ics) && $vev($ics) === 4 && str_contains($ics, 'SUMMARY:Kino: Böse BEGIN:VEVENT ATTENDEE:mailto'), 'ICS: Zeilenumbrüche im Titel können nichts einschleusen');
t(!preg_grep('/^.{76,}$/', array_map(fn($l) => rtrim($l, "\r"), explode("\n", $ics))) || max(array_map(fn($l) => strlen(rtrim($l, "\r")), explode("\n", $ics))) <= 75, 'ICS: Zeilen höchstens 75 Byte (gefaltet)');
t(str_contains($ics, 'UID:mv-movie-5001-0-0-3-DE@ghost-node') && $ics === mv_cal_ics(['art' => 'alle', 'land' => 'de'], $NOW), 'ICS: stabile UID, gleiche Ausgabe bei gleichem Stand');
t(!preg_match('/^(ATTENDEE|ORGANIZER)/m', $ics) && str_contains($ics, 'Daten: TMDB'), 'ICS: kein Teilnehmer/Organisator, Quelle genannt');
$icsAll = mv_cal_ics(['art' => 'alle', 'land' => 'alle'], $NOW);
t($vev($icsAll) === 5, 'ICS: „Alle Länder“ enthält zusätzlich Kino (begrenzt)');
t(mv_cal_feed_url(['art' => 'anime', 'typ' => 'digital', 'land' => 'alle']) === 'ghostmovie.php?feed=ics&art=anime&typ=digital&land=alle' && mv_cal_feed_url(['art' => 'alle', 'typ' => '', 'land' => 'de']) === 'ghostmovie.php?feed=ics', 'Feed-Adresse enthält nur gültige Filter');

// ---------- Bereinigung ----------
$wipe();
mv_cal_upsert(['rdate' => '2026-12-20'] + $base + [], $NOW);
$db->prepare('INSERT INTO release_events (mtype, tmdb_id, rtype, rdate, title, last_seen) VALUES (?, ?, ?, ?, ?, ?)')->execute(['movie', 7001, 3, '2026-10-01', 'alt', $NOW]);
$db->prepare('INSERT INTO release_events (mtype, tmdb_id, rtype, rdate, title, last_seen) VALUES (?, ?, ?, ?, ?, ?)')->execute(['movie', 7002, 3, '2027-01-01', 'lange nicht gesehen', $NOW - 151 * 86400]);
$db->prepare('INSERT INTO release_events (mtype, tmdb_id, rtype, rdate, title, last_seen) VALUES (?, ?, ?, ?, ?, ?)')->execute(['movie', 7003, 3, '', 'ohne Termin alt', $NOW - 31 * 86400]);
$db->prepare('INSERT INTO release_events (mtype, tmdb_id, rtype, rdate, title, last_seen) VALUES (?, ?, ?, ?, ?, ?)')->execute(['movie', 7004, 3, '2026-12-01', 'noch im Rahmen', $NOW]);
t(mv_cal_prune($NOW) === 3 && count($rows()) === 2 && $one('tmdb_id = 7004') && $one('tmdb_id = 5020'), 'Bereinigung: alte Termine, seit 150 Tagen ungesehen, „ohne Termin“ seit 30 Tagen');
t(mv_cal_clear() === 2 && !$rows(), '„Alles löschen“ leert den Kalender');

// ---------- Kommandozeile ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
file_put_contents($tmp . '/pre.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' $GLOBALS["__mv_nosleep"] = true; $GLOBALS["__net_resolve"] = fn($h) => ["93.184.216.34"]; $GLOBALS["__net_http"] = fn($m, $u, $ip, $h, $b) => ["code" => 200, "headers" => ["content-type" => "application/json"], "body" => "{\"results\":[],\"total_pages\":1}", "error" => ""];');
$cli = function (string $args, string $confPath = '') use ($tmp, $root, $conf): array { $o = []; exec('GN_TMDB_CONF=' . escapeshellarg($confPath !== '' ? $confPath : $conf) . ' ' . escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($tmp . '/pre.php') . ' ' . escapeshellarg($root . '/tools/movie-sync.php') . ' ' . $args . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; };
[$rc, $out] = $cli('kalender schnell');
t($rc === 0 && str_contains($out, 'Kalender (schnell)') && !str_contains($out, $TOKEN), 'CLI kalender schnell läuft' . ($rc ? ' – ' . substr($out, 0, 300) : ''));
[$rc, $out] = $cli('kalender');
t($rc === 0 && str_contains($out, 'Kalender (fenster)'), 'CLI kalender (ohne Angabe = fenster)');
[$rc, $out] = $cli('kalender quatsch');
t($rc === 2 && str_contains($out, 'Aufruf:'), 'CLI kalender mit falscher Art → 2');
[$rc, $out] = $cli('kalender fenster extra');
t($rc === 2, 'CLI kalender mit überzähligem Argument → 2');
[$rc, $out] = $cli('kalender schnell', $tmp . '/gibtsnicht.env');
t($rc === 1 && str_contains($out, 'zugang'), 'CLI kalender ohne Schlüssel: Hinweis, Rückgabe 1');
[$rc, $out] = $cli('status');
t(str_contains($out, 'Kalender:') && str_contains($out, 'Termine'), 'CLI status nennt den Kalender');
[$rc, $out] = $cli('purge');
t($rc === 0 && str_contains($out, 'Bereinigt:'), 'CLI purge bereinigt auch den Kalender');

// ---------- Seite und Feed über HTTP ----------
$wipe();
mv_cal_ingest_movie(json_decode($fixture('cal_movie_5001.json'), true), time());
$today = mv_cal_today();
mv_cal_upsert(['mtype' => 'movie', 'tmdb_id' => 5060, 'rtype' => 3, 'rdate' => mv_cal_add_days($today, 3), 'rregion' => 'DE', 'regions' => ['DE'], 'title' => 'Bald im Kino', 'genres' => []], time());
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__mv_nosleep"] = true; $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if ($f !== "ghostmovie.php") { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50; $i++) { $f = @fsockopen('127.0.0.1', $port, $en, $es, 0.2); if ($f) { fclose($f); break; } usleep(100000); }
$http = function (string $path) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30]);
    $r = (string)curl_exec($ch); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
};
try {
    $r = $http('/ghostmovie.php?v=kalender&m=' . substr(mv_cal_add_days($today, 3), 0, 7));   // Monat des Termins – am Monatsende ist das schon der nächste
    t($r['code'] === 200 && str_contains($r['body'], 'nx-masonry') && str_contains($r['body'], 'Bald im Kino') && str_contains($r['body'], 'ghostmovie-cal.css') && str_contains($r['body'], 'aria-current="page"') && str_contains($r['body'], 'mv-attr'), 'Kalender-Seite: Raster, Termin, Stil, aktiver Reiter, TMDB-Fußzeile');
    t(!str_contains($r['head'], 'GHOSTNODE=') && str_contains($r['head'], 'Content-Security-Policy') && !preg_match('/\son[a-z]+\s*=/i', preg_replace('/<(script|style)\b.*?<\/style>|<(script)\b.*?<\/script>/is', '', $r['body'])), 'Kalender-Seite: kein Cookie für Gäste, CSP, keine Inline-Handler');
    t(!preg_match('~<(img|link|script)[^>]+(src|href)="https?://~i', $r['body']), 'Kalender-Seite: keine externen Ressourcen');
    foreach (['?v=kalender&art=quatsch&m=9999-99&typ=%3Cx%3E', '?v=kalender&art[]=x&m[]=1', '?v=kalender&a=kommend', '?v=kalender&m=2027-01&land=alle&art=anime'] as $q) { $rr = $http('/ghostmovie.php' . $q); if ($rr['code'] !== 200 || str_contains($rr['body'], 'Warning') || str_contains($rr['body'], 'Fatal') || str_contains($rr['body'], '<x>')) t(false, 'Adresse ' . $q); }
    t(true, 'seltsame Filter liefern die Seite ohne Fehler');
    $f = $http('/ghostmovie.php?feed=ics');
    t($f['code'] === 200 && str_contains($f['head'], 'text/calendar') && str_contains($f['head'], 'nosniff') && !str_contains($f['head'], 'GHOSTNODE=') && str_starts_with($f['body'], "BEGIN:VCALENDAR\r\n") && str_contains($f['body'], 'Bald im Kino') && str_contains($f['body'], 'VALUE=DATE'), 'Feed ?feed=ics: text/calendar, ohne Cookie, ganztägige Termine');
    $f2 = $http('/ghostmovie.php?feed=ics&art=anime&typ=digital&land=alle');
    t($f2['code'] === 200 && $vev($f2['body']) === 0, 'Feed mit Filtern (Anime + Digital): leer, gültig');
    $f3 = $http('/ghostmovie.php?feed=ics&art[]=x');
    t($f3['code'] === 200 && str_starts_with($f3['body'], 'BEGIN:VCALENDAR'), 'Feed mit Array-Parameter: Vorgabe, kein Fehler');
    set_setting('movie_enabled', '0');
    $f4 = $http('/ghostmovie.php?feed=ics'); $k4 = $http('/ghostmovie.php?v=kalender');
    t($f4['code'] === 404 && $k4['code'] === 200 && str_contains($k4['body'], 'ausgeschaltet') && !str_contains($k4['body'], 'Bald im Kino'), 'ausgeschaltet: Feed 404, Seite „ausgeschaltet“');
    set_setting('movie_enabled', '1');
    // P1e: Bremse für den öffentlichen Feed (30 je Minute und IP-Kennwert) – dieser Test steht absichtlich zuletzt
    $got429 = null; for ($i = 0; $i < 40 && $got429 === null; $i++) { $x = $http('/ghostmovie.php?feed=ics'); if ($x['code'] === 429) $got429 = $x; }
    t($got429 !== null && str_contains($got429['head'], 'Retry-After') && !str_contains($got429['body'], 'BEGIN:VCALENDAR'), 'Feed: Bremse greift nach vielen Abrufen (429, Retry-After)');
} finally {
    if (isset($proc) && is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
}
t(!str_contains((string)@file_get_contents($tmp . '/srv.log'), 'Fatal') && !str_contains((string)@file_get_contents($tmp . '/srv.log'), 'Warning'), 'Server-Protokoll ohne Fehler/Warnungen');
t(!str_contains((string)@file_get_contents($tmp . '/php-error.log'), $TOKEN), 'Fehlerprotokoll enthält nie den Schlüssel');

$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (in_array(basename($f), ['.', '..'], true)) continue; is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f); } @rmdir($d); };
if (!getenv('MV_TEST_KEEP')) $rm($tmp);
echo "\n" . ($n - $fails) . ' von ' . $n . " Tests ok (" . $engine . ")\n";
if ($fails) { echo $fails . " FEHLGESCHLAGEN\n"; exit(1); }
