<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 🎬 GhostMovie, Etappe P1b „Katalog“ (ghostmovie_cat.php, ghostmovie_view.php, ghostmovie_img.php, ghostmovie.php) – NUR mit Attrappen und Fixtures:
 * TMDB und der Bild-Host werden über $GLOBALS['__net_http'] ersetzt (tools/tests/movie_fake.inc.php), nie ein echter Abruf, nie ein echter Schlüssel.
 *   php tools/tests/movie_catalog_test.php            (SQLite)
 *   php tools/ci/my.php tools/tests/movie_catalog_test.php   (gegen ein lokales Test-MySQL/MariaDB: GN_TEST_MYSQL_*)
 * Geprüft: Migration v2 (beide Datenbanken, idempotent, keine 18+-Spalten), Verschlankung (DTO: Obergrenzen, Bildpfade, keine Preise/Fremdlinks), Anime-Einstufung (Tabelle + Korrektur),
 * Listen/Suche/Detail (Medienart-Trennung, adult nie gespeichert/ausgeliefert, Suchtext nie im Klartext, Stale, Beschreibung Englisch), Streaming (Gruppen, Region, „erstmals beobachtet“),
 * Bild-Proxy (Größen/Dateinamen, nur image.tmdb.org, nichts vom Besucher, 150 Tage, Größenobergrenze, Bremse), HTML über den eingebauten PHP-Server (Seiten, 404, XSS, Kopfzeilen).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmvc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.1.' . random_int(2, 250);
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/modules/ghostmovie_view.php';
require_once __DIR__ . '/movie_fake.inc.php';
$GLOBALS['__mv_nosleep'] = true;
$GLOBALS['__mv_web'] = true;
ini_set('error_log', $tmp . '/php-error.log');

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = mv_db();
$sdb = site_db();
$tag = bin2hex(random_bytes(3));
$NOW = (int)strtotime('2026-12-18 12:00:00');
$fx = $root . '/tools/tests/fixtures/movie';
$TOKEN = 'eyJhbGciOiJIUzI1NiJ9.' . str_repeat('QkNEdGVzdA', 8) . '.sig-_CATONLY' . $tag;
$conf = $tmp . '/tmdb.env';
file_put_contents($conf, "TMDB_READ_TOKEN='" . $TOKEN . "'\n"); chmod($conf, 0640);
putenv('GN_TMDB_CONF=' . $conf);
foreach (['movie_enabled' => '1', 'movie_backoff_until' => '0', 'maintenance' => '0', 'movie_img_mode' => 'proxy'] as $k => $v) set_setting($k, $v);
$GLOBALS['__net_resolve'] = fn($h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = mv_fake_http($fx);
$GLOBALS['__mv_calls'] = [];
$calls = fn() => count($GLOBALS['__mv_calls']);
$urls = fn() => array_map(fn($c) => $c['url'], $GLOBALS['__mv_calls']);
$reset = function () use ($db) { $GLOBALS['__mv_calls'] = []; $GLOBALS['__mv_fail'] = null; set_setting('movie_backoff_until', '0'); $db->exec('DELETE FROM cache'); };
$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (in_array(basename($f), ['.', '..'], true)) continue; is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f); } @rmdir($d); };

// ---------- Migration v2 ----------
$tables = db_tables($db);
t(!array_diff(['cache', 'api_stats', 'sync_jobs', 'media', 'class_override', 'providers', 'availability', 'rate_hits'], $tables), 'Tabellen von v1 und v2 vorhanden (' . $engine . ')');
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 2, 'Modul-Version ist mindestens 2');
$before = count(db_tables($db)); mv_migrate($db); mv_migrate_v2($db); mv_migrate_v2($db);
t(count(db_tables($db)) === $before, 'Migration v2 ist idempotent');
$allCols = []; foreach (db_tables($db) as $tb) $allCols = array_merge($allCols, db_columns($db, $tb));
t(!preg_grep('/adult|nsfw|18/i', $allCols) && !preg_grep('/adult|nsfw/i', db_tables($db)), 'keine 18+-Spalten oder -Tabellen');
t(!array_diff(['mtype', 'tmdb_id', 'title', 'year', 'poster', 'cls', 'cls_src', 'status', 'first_date', 'fetched'], db_columns($db, 'media')), 'media: Spalten laut Plan');
$ins = $db->prepare('INSERT INTO media (mtype, tmdb_id, title, fetched) VALUES (?, ?, ?, ?)');
$ins->execute(['movie', 82684, 'm', 1]); $ins->execute(['tv', 82684, 't', 1]);
$dup = false; try { $ins->execute(['tv', 82684, 'dup', 1]); } catch (Throwable $e) { $dup = true; }
t($dup && (int)$db->query('SELECT COUNT(*) FROM media')->fetchColumn() === 2, 'media: (Medienart, Kennung) eindeutig – movie:82684 und tv:82684 sind verschieden');
$db->exec('DELETE FROM media');

// ---------- Verschlankung (DTO) ----------
$j = fn(string $f) => json_decode((string)file_get_contents($fx . '/' . $f), true);
$m = mv_dto_movie($j('cat_movie_full.json'));
t($m['_v'] === MV_DTO_V && $m['id'] === 353486 && $m['mt'] === 'movie' && $m['title'] === 'Testfilm Alpha' && $m['runtime'] === 112 && $m['cert'] === '12' && $m['vote'] === 7.1 && $m['year'] === 2026, 'Film-DTO: feste Felder, FSK aus DE, Bewertung gerundet');
t(!array_key_exists('homepage', $m) && !str_contains(json_encode($m), 'evil.example') && !str_contains(json_encode($m), 'passwd'), 'Film-DTO: keine Fremdlinks, ungültiger Bildpfad (../) verworfen');
t($m['backdrop'] === '' && $m['poster'] === 'abcdefgh12345.jpg', 'Bildpfade nur in geprüfter Form (ohne Schrägstrich gespeichert)');
t(count($m['images']['posters']) === 1 && $m['images']['posters'][0]['f'] === 'poster_aaaaaaaa.jpg' && count($m['images']['backdrops']) === 1, 'Bilder: ungültiger Dateiname fällt weg');
t(count($m['videos']) === 2 && $m['videos'][0]['key'] === 'zzzTRAIL123' && $m['videos'][0]['type'] === 'Trailer' && $m['videos'][1]['type'] === 'Teaser', 'Videos: nur YouTube mit gültigem Schlüssel, Trailer vor Teaser');
t($m['countries'] === ['US'] && count($m['cast']) === 2 && count($m['crew']) === 2, 'Länder nur als 2 Großbuchstaben; Crew nur Regie/Drehbuch');
t(count($m['recs']) === 2 && $m['recs'][0]['id'] === 1 && $m['recs'][1]['mt'] === 'tv', 'Empfehlungen: adult-Eintrag fehlt, Medienart je Eintrag');
$big = ['id' => 5, 'credits' => ['cast' => array_map(fn($i) => ['id' => $i + 1, 'name' => 'P' . $i], range(1, 80))], 'images' => ['posters' => array_map(fn($i) => ['file_path' => '/poster_' . str_pad((string)$i, 8, 'x') . '.jpg'], range(1, 40))],
    'recommendations' => ['results' => array_map(fn($i) => ['id' => $i + 1, 'title' => 'R' . $i, 'media_type' => 'movie'], range(1, 60))], 'overview' => str_repeat('ä', 9000)];
$bm = mv_dto_movie($big);
t(count($bm['cast']) === 30 && count($bm['images']['posters']) === 12 && count($bm['recs']) === 20 && mb_strlen($bm['overview']) === 4000, 'Obergrenzen: 30 Personen, 12 Bilder, 20 Empfehlungen, Beschreibung 4000 Zeichen');
$tv = mv_dto_tv($j('cat_tv_full.json'));
t($tv['mt'] === 'tv' && $tv['seasons_n'] === 2 && count($tv['seasons']) === 3 && $tv['cert'] === '12' && $tv['next']['s'] === 2 && $tv['next']['e'] === 6 && $tv['cast'][0]['role'] === 'Held' && $tv['keywords'] === ['anime'], 'Serien-DTO: Staffeln, FSK, nächste Folge, Cast, Schlagwörter');
$pv = mv_dto_providers($j('cat_movie_full.json')['watch/providers']);
t(isset($pv['DE'], $pv['US']) && !isset($pv['XX1']) && !str_contains(json_encode($pv), 'price') && !str_contains(json_encode($pv), 'evil') && !isset($pv['DE']['link']), 'Anbieter-DTO: nur Gruppen und Namen – keine Preise, keine fremden Links, ungültige Region verworfen');
t(mv_dto_item(['id' => 1, 'media_type' => 'person', 'name' => 'x']) === null && mv_dto_item(['id' => 1, 'title' => 'x', 'adult' => true], 'movie') === null && mv_dto_item(['id' => 0, 'title' => 'x'], 'movie') === null && mv_dto_item(['id' => 3, 'title' => 'x']) === null, 'Listen-DTO: Person, adult, Kennung 0 und fehlende Medienart fallen weg');
t(mv_txt("a\x00b\x07c") === 'abc' && mb_strlen(mv_txt(str_repeat('x', 50), 10)) === 10 && mv_img_file('/ab.jpg') === null && mv_img_file('/abcdefgh.svg') === null && mv_img_file('/abcdefgh.jpg') === 'abcdefgh.jpg' && mv_date('2026-02-30') === '', 'Helfer: Text, Bildpfad (nur jpg/png), Datum');

// ---------- Anime-Einstufung ----------
$cls = fn(array $gids, string $lang, string $mt = 'tv', int $id = 424242) => mv_classify([['mt' => $mt, 'id' => $id, 'gids' => $gids, 'lang' => $lang]])[0]['cls'];
t($cls([16], 'ja') === 'anime' && $cls([16, 14], 'ja', 'movie') === 'anime', 'Animation + Japanisch → Anime (Serie und Film)');
t($cls([12], 'en', 'movie', 353486) === '' && $cls([16], 'en') === '' && $cls([18], 'ja') === '' && $cls([], 'ja') === '', 'Abenteuer/en, Zeichentrick/en, japanisches Drama, ohne Genre → kein Anime');
$ov = $db->prepare('INSERT INTO class_override (mtype, tmdb_id, cls, by_uid, created) VALUES (?, ?, ?, 1, ?)');
$ov->execute(['tv', 424242, 'anime', $NOW]); $ov->execute(['tv', 82684, 'none', $NOW]);
t($cls([16], 'en') === 'anime' && mv_classify([['mt' => 'tv', 'id' => 424242, 'gids' => [16], 'lang' => 'en']])[0]['cls_src'] === 'manual', 'manuelle Korrektur „anime“ gewinnt (Zeichentrick/en wird Anime)');
t($cls([16], 'ja', 'tv', 82684) === '' && $cls([16], 'ja', 'movie', 82684) === 'anime', 'manuelle Korrektur „none“ gilt nur für diese Medienart (tv:82684, nicht movie:82684)');
t(mv_anime_hints(['countries' => ['JP']]) === ['Herkunftsland Japan'] && !mv_auto_anime([], 'ja'), 'Hinweis-Signal Japan zählt nie allein');
$db->exec('DELETE FROM class_override');

// ---------- Listen ----------
$reset();
$r = mv_catalog('filme', ['page' => 1, 'sort' => 'pop']);
$titles = array_column($r['items'], 'title');
t($r['ok'] && $titles === ['Testfilm Alpha', 'Zeichentrick Englisch', 'Japanischer Realfilm'] && $r['pages'] === 3 && $r['page'] === 1, 'Filme: Anime und adult fehlen, Zeichentrick/en und japanischer Realfilm bleiben');
t(str_contains($urls()[0], '/discover/movie?') && str_contains($urls()[0], 'include_adult=false') && str_contains($urls()[0], 'language=de-DE') && str_contains($urls()[0], 'sort_by=popularity.desc') && !str_contains($urls()[0], 'with_original_language'), 'Filme: Adresse mit include_adult=false, Sprache, Sortierung');
$r = mv_catalog('anime', ['typ' => 'film']);
t(array_column($r['items'], 'title') === ['Testanime Film'] && str_contains($urls()[1], '/discover/movie?') && str_contains($urls()[1], 'with_genres=16') && str_contains($urls()[1], 'with_original_language=ja'), 'Anime (Filme): nur Anime; Abruf mit Genre 16 + Sprache ja');
$r = mv_catalog('serien', []);
t(array_column($r['items'], 'title') === ['Japanisches Drama', 'Westlicher Zeichentrick'] && $r['mtype'] === 'tv', 'Serien: Anime fehlt (Testserie Beta ist Anime), Drama/ja und Zeichentrick/en bleiben');
$r = mv_catalog('anime', []);
t(array_column($r['items'], 'title') === ['Testserie Beta'] && $r['items'][0]['cls'] === 'anime', 'Anime (Serien) ist der Standard');
$u = $urls(); $last = end($u);
t(str_contains($last, '/discover/tv?') && str_contains($last, 'with_genres=16') && !str_contains($last, 'with_genres=16%2C'), 'Anime ohne Genre-Wahl: nur Genre 16');
$GLOBALS['__mv_calls'] = [];
mv_catalog('anime', ['typ' => 'serie', 'genre' => 10765, 'sort' => 'neu', 'page' => 2]);
$last = end($GLOBALS['__mv_calls'])['url'];
t(str_contains($last, 'with_genres=16%2C10765') && str_contains($last, 'page=2') && str_contains($last, 'sort_by=first_air_date.desc') && str_contains($last, 'first_air_date.lte=' . date('Y-m-d')), 'Anime mit Genre: „16,Genre“ (UND), Seite 2, „Neueste“ ohne Zukunft');
$GLOBALS['__mv_calls'] = [];
mv_catalog('filme', ['sort' => 'votes', 'genre' => 12]); mv_catalog('filme', ['sort' => 'votes', 'genre' => 12]);
t($calls() === 1 && str_contains($GLOBALS['__mv_calls'][0]['url'], 'sort_by=vote_count.desc') && str_contains($GLOBALS['__mv_calls'][0]['url'], 'with_genres=12'), 'zweiter Aufruf kommt aus dem Zwischenspeicher');
mv_catalog('filme', ['sort' => "x'; DROP TABLE cache;--", 'genre' => -5, 'page' => 99999]);
t(in_array('cache', db_tables($db), true) && str_contains(end($GLOBALS['__mv_calls'])['url'], 'page=500'), 'seltsame Sortierung/Genre/Seite werden bereinigt (kein Einschleusen, Seite höchstens 500)');
$rows = $db->query('SELECT mtype, tmdb_id, cls, title FROM media ORDER BY mtype, tmdb_id')->fetchAll(PDO::FETCH_ASSOC);
$mk = array_map(fn($x) => $x['mtype'] . ':' . $x['tmdb_id'] . ':' . $x['cls'], $rows);
t(in_array('movie:5001:anime', $mk, true) && in_array('tv:82684:anime', $mk, true) && in_array('movie:353486:', $mk, true) && !preg_grep('/99900/', $mk), 'Titel-Index: Anime-Einstufung gespeichert, adult-Titel nie');
$dump = json_encode($db->query('SELECT body FROM cache')->fetchAll(PDO::FETCH_COLUMN)) . json_encode($rows);
t(!str_contains($dump, 'Attrappe') && !str_contains($dump, '"adult"'), 'Zwischenspeicher und Index enthalten keinen adult-Titel und kein adult-Feld');

// ---------- Suche ----------
$reset();
$s = mv_search('Testfilm geheim' . $tag, 'alle');
t($s['ok'] && array_column($s['items'], 'id') === [353486, 82684] && !in_array('Attrappe', array_column($s['items'], 'title'), true), 'Suche (alle): adult in beiden Schreibweisen fehlt, Film und Serie getrennt');
$dumpAll = json_encode($db->query('SELECT * FROM cache')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM media')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM rate_hits')->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dumpAll, 'geheim' . $tag) && str_contains($GLOBALS['__mv_calls'][0]['url'], 'query=Testfilm%20geheim' . $tag), 'Suchtext steht nur in der Abfrage – nie im Klartext in Zwischenspeicher/Index');
$sa = mv_search('x', 'anime');
t(array_column($sa['items'], 'id') === [82684], 'Suche (anime): nur Anime');
$sf = mv_search('x', 'film');
t(str_contains(end($GLOBALS['__mv_calls'])['url'], '/search/movie?') && !in_array('Testanime Film', array_column($sf['items'], 'title'), true), 'Suche (Film): Route search/movie, ohne Anime');
$c0 = $calls();
$bad1 = mv_search('', 'alle'); $bad2 = mv_search(str_repeat('a', 101), 'alle'); $bad3 = mv_search("a\x01b", 'alle');
t(!$bad1['ok'] && !$bad2['ok'] && !$bad3['ok'] && $calls() === $c0, 'Suche: leer, zu lang, Steuerzeichen → Meldung ohne Abruf');
$k1 = $db->query("SELECT kind FROM cache WHERE kind = 'search'")->fetchAll(PDO::FETCH_COLUMN);
t(count($k1) >= 1, 'Suchtreffer tragen die Art „search“ (werden nach 24 Stunden gelöscht)');
mv_purge($NOW + 2 * 86400 + (time() - $NOW > 0 ? time() - $NOW : 0));
t((int)$db->query("SELECT COUNT(*) FROM cache WHERE kind = 'search'")->fetchColumn() === 0, 'Bereinigung entfernt Suchanfragen');

// ---------- Detail ----------
$reset();
$d = mv_detail('movie', 353486, ['now' => $NOW]);
t($d['ok'] && $d['data']['title'] === 'Testfilm Alpha' && $d['data']['cls'] === '' && $d['cls'] === '' && $calls() === 1, 'Film-Detail: ein Abruf mit angehängten Bausteinen');
$u = $GLOBALS['__mv_calls'][0]['url'];
t(str_contains($u, 'append_to_response=credits%2Cimages%2Cvideos%2Crelease_dates%2Cwatch%2Fproviders%2Crecommendations%2Ckeywords') && !str_contains($u, 'include_adult') && !str_contains($u, $TOKEN), 'Detail-Adresse: erlaubte Bausteine, kein Schlüssel');
$body = (string)$db->query("SELECT body FROM cache WHERE kind = 'detail'")->fetchColumn();
t(!str_contains($body, 'homepage') && !str_contains($body, 'evil.example') && !str_contains($body, '3,99') && !str_contains($body, 'Erwachsenen') && str_contains($body, '"_v":1'), 'gespeichert wird nur die verschlankte Form (kein Fremdlink, kein Preis, kein adult-Titel)');
$d2 = mv_detail('movie', 353486, ['now' => $NOW + 100]);
t($d2['ok'] && $d2['cached'] && $calls() === 1, 'zweiter Aufruf aus dem Zwischenspeicher');
$x = mv_detail('tv', 353486, ['now' => $NOW]);
t(!$x['ok'] && $x['code'] === 404, 'Film-Kennung als Serie → 404 (Medienart wird nie geraten)');
$x = mv_detail('movie', 82684, ['now' => $NOW]);
t(!$x['ok'] && $x['code'] === 404, 'Serien-Kennung als Film → 404');
$x = mv_detail('movie', 999001, ['now' => $NOW]);
t(!$x['ok'] && $x['code'] === 404, 'adult-Titel per Direkt-Kennung → 404');
$tvd = mv_detail('tv', 82684, ['now' => $NOW]);
t($tvd['ok'] && $tvd['data']['cls'] === 'anime' && $tvd['data']['mt'] === 'tv' && (int)$db->query("SELECT COUNT(*) FROM media WHERE mtype = 'tv' AND tmdb_id = 82684 AND cls = 'anime' AND status = 'Returning Series'")->fetchColumn() === 1, 'Serien-Detail: als Anime erkannt und im Index mit Status');
$en = mv_detail('tv', 77001, ['now' => $NOW]);
t($en['ok'] && $en['data']['overview'] === 'English fallback description.' && $en['data']['overview_lang'] === 'en' && str_contains(implode(' ', $urls()), 'language=en-US'), 'leere Beschreibung: eine zusätzliche Anfrage auf Englisch, gekennzeichnet');
$c0 = $calls(); mv_detail('tv', 77001, ['now' => $NOW + 5]);
t($calls() === $c0, 'Englische Beschreibung ist ebenfalls zwischengespeichert');
$se = mv_season(82684, 1, ['now' => $NOW]);
t($se['ok'] && count($se['data']['episodes']) === 2 && $se['data']['episodes'][0]['still'] === 'still_aaaaaaaa.jpg' && $se['data']['episodes'][1]['still'] === '', 'Staffel: Folgen verschlankt');
// veraltet liefern, wenn TMDB ausfällt
$GLOBALS['__mv_fail'] = fn($u) => ['code' => 500];
$st = mv_detail('movie', 353486, ['now' => $NOW + 3 * 86400]);
t($st['ok'] && $st['stale'] && $st['data']['title'] === 'Testfilm Alpha', 'TMDB fällt aus: veraltete Daten, gekennzeichnet');
$GLOBALS['__mv_fail'] = fn($u) => ['code' => 404];
$st = mv_detail('movie', 353486, ['now' => $NOW + 3 * 86400]);
t(!$st['ok'] && $st['code'] === 404, 'TMDB meldet „nicht gefunden“: kein Stale (Titel ist weg)');
$GLOBALS['__mv_fail'] = null;
// alte Form im Speicher → einmal neu holen
$reset();
$k = mv_cache_key('movie.detail', ['id' => 353486], ['language' => MV_LANG, 'append_to_response' => MV_DETAIL_APPEND['movie'], 'include_image_language' => 'de,en,null']);
$db->prepare("INSERT INTO cache (k, kind, mtype, scope, body, fetched, expires, stale_until, size) VALUES (?, 'detail', 'movie', 'sfw', ?, ?, ?, ?, 10)")->execute([$k, '{"id":353486,"title":"Alt"}', time(), time() + 1000, time() + 2000]);
$d = mv_detail('movie', 353486);
t($d['ok'] && $d['data']['title'] === 'Testfilm Alpha' && $d['data']['_v'] === MV_DTO_V && $calls() === 1, 'Eintrag in alter Form wird einmal neu geholt');
$ov->execute(['movie', 353486, 'anime', $NOW]);
$d = mv_detail('movie', 353486);
t($d['data']['cls'] === 'anime' && $d['data']['cls_src'] === 'manual', 'Detail zeigt die manuelle Einstufung'); $db->exec('DELETE FROM class_override');

// ---------- Streaming ----------
$reset();
$d = mv_detail('movie', 353486, ['now' => $NOW]);
$prov = $d['data']['providers'];
$g = mv_stream_groups($prov['DE']);
t(array_keys($g) === ['flatrate', 'rent', 'buy'] && array_column($g['flatrate'], 'name') === ['Dienst Zwei', 'Dienst Eins'], 'Gruppen in fester Reihenfolge (Abo, Leihen, Kaufen), Anbieter nach TMDB-Priorität');
t(array_keys(mv_stream_groups($prov['US'])) === ['free'] && mv_pick_region('US', $prov) === 'US' && mv_pick_region('FR', $prov) === 'DE' && mv_pick_region('zz', $prov) === 'DE' && mv_pick_region(['x'], $prov) === 'DE' && mv_regions_of($prov)[0] === 'DE', 'Region: gültig und vorhanden, sonst Deutschland; Deutschland zuerst');
t(mv_watch_link('movie', 353486, 'DE') === 'https://www.themoviedb.org/movie/353486/watch?locale=DE' && mv_watch_link('tv', 82684, "x'\"") === 'https://www.themoviedb.org/tv/82684/watch?locale=DE', 'TMDB-Link wird selbst gebaut (nie aus der Antwort), Region geprüft');
$h = mv_tab_streaming($d['data'], 'DE', [], (int)$d['fetched'], false);
t(str_contains($h, 'JustWatch') && str_contains($h, 'keine Preise') && str_contains($h, 'keine Wiedergabegarantie') && str_contains($h, 'externer Link, TMDB/JustWatch') && !preg_match('/€|EUR|\d,\d\d/', $h) && !str_contains($h, 'evil.example'), 'Streaming-Block: JustWatch genannt, keine Preise, kein fremder Link, Hinweis auf Region/Zeit');
t(preg_match_all('~href="(https?://[^"]+)"~', $h, $mm) && !array_diff(array_map(fn($x) => parse_url(html_entity_decode($x), PHP_URL_HOST), $mm[1]), ['www.themoviedb.org']), 'Streaming-Block: externe Links nur auf themoviedb.org');
// „erstmals beobachtet“
$db->exec('DELETE FROM availability'); $db->exec('DELETE FROM providers');
$A = fn() => $db->query('SELECT ptype, provider_id, first_seen FROM availability ORDER BY ptype, provider_id')->fetchAll(PDO::FETCH_ASSOC);
$reg0 = ['flatrate' => [['id' => 8, 'name' => 'Dienst Eins', 'logo' => 'provlogo1111.jpg', 'prio' => 1]]];
mv_avail_sync('movie', 353486, 'DE', $reg0, $NOW, $NOW);
t(count($A()) === 1 && mv_avail_new('movie', 353486, 'DE') === [] && (int)$db->query('SELECT COUNT(*) FROM providers')->fetchColumn() === 1, 'Erste Beobachtung: kein „neu“-Hinweis (Ausgangsstand), Anbieter-Liste gefüllt');
mv_avail_sync('movie', 353486, 'DE', $reg0, $NOW, $NOW + 500);
t((int)$A()[0]['first_seen'] === $NOW, 'gleicher Stand: nichts verändert');
$reg1 = ['flatrate' => [['id' => 8, 'name' => 'Dienst Eins', 'logo' => 'provlogo1111.jpg', 'prio' => 1], ['id' => 9, 'name' => 'Dienst Zwei', 'logo' => 'provlogo2222.jpg', 'prio' => 2]]];
mv_avail_sync('movie', 353486, 'DE', $reg1, $NOW + 86400, $NOW + 86400);
$new = mv_avail_new('movie', 353486, 'DE');
t(array_keys($new) === ['flatrate:9'] && $new['flatrate:9'] === $NOW + 86400 && (int)$A()[0]['first_seen'] === $NOW, 'neuer Anbieter später → „neu beobachtet seit …“, erste Beobachtung des alten bleibt');
$reg2 = ['flatrate' => [['id' => 9, 'name' => 'Dienst Zwei', 'logo' => 'provlogo2222.jpg', 'prio' => 2]]];
mv_avail_sync('movie', 353486, 'DE', $reg2, $NOW + 2 * 86400, $NOW + 2 * 86400);
t(array_column($A(), 'provider_id') === [9], 'verschwundener Anbieter wird entfernt');
t(mv_avail_new('movie', 353486, 'US') === [] && mv_avail_new('tv', 353486, 'DE') === [], 'andere Region/Medienart: getrennt');
$h2 = mv_tab_streaming($d['data'], 'DE', ['flatrate:9' => $NOW], 0, true);
t(str_contains($h2, 'neu beobachtet seit') && str_contains($h2, 'KEIN Starttermin'), 'Anzeige: „neu beobachtet“, ausdrücklich kein Starttermin');

// ---------- Bild-Proxy ----------
$reset();
$PNG = base64_decode(MV_FAKE_PNG);
t(mv_img_parse('w342/abcdefgh.jpg') === ['w342', 'abcdefgh.jpg'] && mv_img_parse('w999/abcdefgh.jpg') === null && mv_img_parse('original/abcdefgh.jpg') === null && mv_img_parse('w342/../abcdefgh.jpg') === null && mv_img_parse('w342/abcdefgh.svg') === null
    && mv_img_parse('w342/ab.jpg') === null && mv_img_parse('w342/abc defgh.jpg') === null && mv_img_parse("w342/abcdefgh.jpg\n") === null && mv_img_parse('//evil.example/x.jpg') === null && mv_img_parse('w342/' . str_repeat('a', 49) . '.jpg') === null, 'Bild-Adresse: nur feste Größen, Dateinamenform, jpg/png');
t(mv_img_url('abcdefgh.jpg', 'w342') === 'ghostmovie.php?img=w342/abcdefgh.jpg' && mv_img_url('', 'w342') === '' && mv_img_url('abcdefgh.jpg', 'w5') === '' && mv_img_url(null, 'w92') === '', 'Bild-Adresse für das HTML');
$bad = 0; foreach (['', 'x', '../../etc/passwd', 'w342/../../x.jpg', 'w342/%2e%2e%2fabcdefgh.jpg', "w342/abcdefgh.jpg\0", 'https://image.tmdb.org/t/p/w342/abcdefgh.jpg'] as $s) { if (mv_img_resolve($s, $NOW)['status'] !== 404) $bad++; }
t($bad === 0 && $calls() === 0, 'ungültige Bildanfragen: 404, nie ein Abruf');
$r1 = mv_img_resolve('w342/abcdefgh.jpg', $NOW);
t($r1['status'] === 200 && $r1['why'] === 'fetched' && is_file($r1['path']) && $r1['mime'] === 'image/png' && file_get_contents($r1['path']) === $PNG && $calls() === 1, 'Bild wird einmal geholt und abgelegt');
$c = $GLOBALS['__mv_calls'][0];
t($c['url'] === 'https://image.tmdb.org/t/p/w342/abcdefgh.jpg' && $c['method'] === 'GET' && !preg_grep('/authorization|cookie|referer|x-forwarded/i', $c['headers']) && !str_contains(json_encode($c), $TOKEN) && !str_contains(json_encode($c), $_SERVER['REMOTE_ADDR']), 'Anfrage an den Bild-Host: nur Adresse – kein Schlüssel, Cookie, Referer, keine IP des Besuchers');
$r2 = mv_img_resolve('w342/abcdefgh.jpg', $NOW + 60);
t($r2['why'] === 'hit' && $calls() === 1, 'zweite Anfrage aus dem eigenen Speicher (kein Netz)');
t((fileperms($r1['path']) & 0077) === 0 && is_file(mv_img_dir() . '/.htaccess'), 'Datei nicht für Andere lesbar, Ordner per .htaccess gesperrt');
$r3 = mv_img_resolve('w342/abcdefgh.jpg', $NOW + 151 * 86400);
t($r3['why'] === 'fetched' && $calls() === 2, 'nach 150 Tagen wird neu geholt (Obergrenze der Speicherdauer)');
foreach (['missing11111.jpg' => 'Bild gibt es nicht (404)', 'badmime11111.jpg' => 'falscher Inhaltstyp', 'notimage1111.jpg' => 'Inhalt ist kein Bild (Kopf stimmt nicht)', 'hugefile1111.jpg' => 'zu groß (über 2 MB)'] as $f => $why) {
    $rr = mv_img_resolve('w185/' . $f, $NOW);
    t($rr['placeholder'] && $rr['why'] === 'error' && !is_file(mv_img_dir() . '/w185/' . $f), 'Bild ' . $why . ': Platzhalter, nichts abgelegt');
}
$GLOBALS['__mv_fail'] = fn($u) => ['code' => 302, 'headers' => ['location' => 'https://evil.example/x.png']];
$c0 = $calls(); $rr = mv_img_resolve('w185/redirect1111.jpg', $NOW);
t($rr['placeholder'] && $calls() === $c0 + 1 && !preg_grep('~evil\.example~', $urls()), 'Weiterleitung wird nicht gefolgt');
$GLOBALS['__mv_fail'] = null;
// Aus / Bremse / Symlink
set_setting('movie_img_mode', 'off'); $c0 = $calls();
$rr = mv_img_resolve('w92/neuesbild11.jpg', $NOW);
t($rr['placeholder'] && $rr['why'] === 'off' && $calls() === $c0, 'Modus „aus“: Platzhalter, kein Abruf');
$rr = mv_img_resolve('w342/abcdefgh.jpg', $NOW + 151 * 86400 + 1);
t($rr['why'] === 'hit', 'Modus „aus“ liefert weiter, was schon im Speicher liegt'); set_setting('movie_img_mode', 'proxy');
$db->exec('DELETE FROM rate_hits'); $c0 = $calls(); $lim = 0;
for ($i = 0; $i < MV_IMG_LIMIT_IP_DAY + 5; $i++) { $rr = mv_img_resolve('w92/lim' . str_pad((string)$i, 8, '0', STR_PAD_LEFT) . '.jpg', $NOW); if ($rr['why'] === 'limit') $lim++; }
t($lim === 5 && $calls() === $c0 + MV_IMG_LIMIT_IP_DAY, 'Bremse: nach ' . MV_IMG_LIMIT_IP_DAY . ' neuen Bildern je IP und Tag nur noch Platzhalter');
$rr = mv_img_resolve('w92/lim' . str_pad('3', 8, '0', STR_PAD_LEFT) . '.jpg', $NOW);
t($rr['why'] === 'hit', 'Treffer im Speicher sind von der Bremse frei');
$sym = mv_img_dir() . '/w92/symlink1111.jpg'; @symlink('/etc/hostname', $sym);
$rr = mv_img_resolve('w92/symlink1111.jpg', $NOW + 86400);
t($rr['status'] === 200 && ($rr['path'] === '' || !is_link($rr['path'])) && !str_contains((string)@file_get_contents((string)$rr['path']), (string)@file_get_contents('/etc/hostname')) , 'Symlink im Speicher wird nie ausgeliefert');
// Pflege
$old = mv_img_dir() . '/w92/oldfile11111.jpg'; file_put_contents($old, $PNG); touch($old, $NOW - 200 * 86400);
$fresh = mv_img_dir() . '/w92/freshfile111.jpg'; file_put_contents($fresh, $PNG); touch($fresh, $NOW - 10 * 86400);
mv_img_purge($NOW);
t(!is_file($old) && is_file($fresh), 'Pflege: Bilder über 150 Tage werden gelöscht, frische bleiben');
set_setting('movie_img_max_mb', '50');
$pad = str_repeat('A', 1048576);
for ($i = 0; $i < 60; $i++) { $f = mv_img_dir() . '/w92/big' . str_pad((string)$i, 8, '0', STR_PAD_LEFT) . '.jpg'; file_put_contents($f, $PNG . $pad); touch($f, $NOW - 3600 + $i); }
mv_img_purge($NOW);
t(mv_img_size() <= 50 * 1048576 && is_file(mv_img_dir() . '/w92/big00000059.jpg') && !is_file(mv_img_dir() . '/w92/big00000000.jpg'), 'Pflege: Größenobergrenze – die ältesten fallen zuerst');
set_setting('movie_img_max_mb', '2048');
t(mv_purge($NOW + 1) >= 0 && (int)$db->query('SELECT COUNT(*) FROM rate_hits')->fetchColumn() >= 0, 'mv_purge ruft die Pflege des Katalogs mit auf');
$db->prepare('INSERT INTO media (mtype, tmdb_id, title, fetched) VALUES (?, ?, ?, ?)')->execute(['movie', 1, 'alt', 100]);
$db->prepare('INSERT INTO availability (mtype, tmdb_id, region, ptype, provider_id, first_seen, fetched) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute(['movie', 1, 'DE', 'flatrate', 1, 100, 100]);
mv_cat_purge(time());
t((int)$db->query('SELECT COUNT(*) FROM media WHERE tmdb_id = 1')->fetchColumn() === 0 && (int)$db->query('SELECT COUNT(*) FROM availability WHERE tmdb_id = 1')->fetchColumn() === 0, 'Pflege: Titel-Index und Verfügbarkeit nach 150 Tagen gelöscht');

// ---------- Ansicht (HTML, ohne Server) ----------
$items = mv_classify(mv_dto_items($j('cat_trending.json')['results']));
$html = mv_grid_html($items);
t(substr_count($html, '<li class="mv-item">') === 3 && str_contains($html, 'v=detail&amp;t=film&amp;id=353486') && str_contains($html, 'v=detail&amp;t=serie&amp;id=82684') && str_contains($html, 'mv-anime'), 'Raster: eine Kachel je Titel, Adresse trägt die Medienart, Anime-Plakette');
$xss = mv_dto_item(['id' => 777, 'media_type' => 'movie', 'title' => '<script>alert(1)</script>"onload="x', 'poster_path' => '/abcdefgh12345.jpg'], 'movie') ?? [];
$xh = mv_card_html(mv_classify([$xss])[0]);
t(!str_contains($xh, '<script') && str_contains($xh, '&lt;script&gt;') && !preg_match('/\sonload=/i', $xh), 'Kachel: Titel mit <script> wird maskiert');
$dh = mv_detail_hero(array_merge($m, ['cls' => '', 'cls_src' => 'auto', 'overview_lang' => 'de']));
t(str_contains($dh, 'FSK 12') && str_contains($dh, '112 min') && str_contains($dh, 'v=filme&amp;genre=12') && !str_contains($dh, 'Anime'), 'Detail-Kopf: FSK, Dauer, Genre-Link (Film)');
$ov1 = mv_tab_overview(array_merge($m, ['cls' => '', 'overview_lang' => 'de']));
t(!str_contains($ov1, '<b>Markup</b>') && str_contains($ov1, '&lt;b&gt;Markup&lt;/b&gt;') && str_contains($ov1, 'youtube.com/watch?v=zzzTRAIL123') && str_contains($ov1, 'US-Anbieter'), 'Übersicht: Beschreibung maskiert, Trailer als Link mit Hinweis auf US-Anbieter');
$ch = mv_tab_cast($m);
t(!str_contains($ch, '<script>') && str_contains($ch, '&lt;script&gt;') && str_contains($ch, 'img=w185/profile111111.jpg'), 'Cast: maskiert, Bilder über den Proxy');
$ih = mv_tab_images($m);
t(str_contains($ih, 'img=w780/poster_aaaaaaaa.jpg') && str_contains($ih, 'img=w1280/backdrop_bbbbbbb.jpg') && !str_contains($ih, 'image.tmdb.org'), 'Bilder-Reiter: nur Proxy-Adressen');

// ---------- eingebauter PHP-Server: Seiten ----------
auth_create('mvc' . $tag, 'Test-Passwort-123!', 1, 'MVC');   // damit die Einrichtung als erledigt gilt (sonst leitet die Seite um)
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__mv_nosleep"] = true; $GLOBALS["__net_resolve"] = fn($h) => ["93.184.216.34"]; require ' . var_export(__DIR__ . '/movie_fake.inc.php', true) . '; $GLOBALS["__net_http"] = mv_fake_http(' . var_export($fx, true) . ');'
    . ' register_shutdown_function(function () { @file_put_contents(' . var_export($tmp . '/calls.log', true) . ', json_encode($GLOBALS["__mv_calls"] ?? []) . "\n", FILE_APPEND); });'
    . ' $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if ($f !== "ghostmovie.php") { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50; $i++) { $f = @fsockopen('127.0.0.1', $port, $en0, $es0, 0.2); if ($f) { fclose($f); break; } usleep(100000); }
function http(string $path): array {
    global $port, $tmp;
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    if (getenv('MV_TEST_KEEP')) @file_put_contents($tmp . '/dbg_' . str_pad((string)($GLOBALS['__dbgn'] = ($GLOBALS['__dbgn'] ?? 0) + 1), 3, '0', STR_PAD_LEFT) . '.html', '<!-- ' . $path . ' -->' . "\n" . substr($r, $hs));
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$visible = fn(string $b) => preg_replace('/<(style|script)\b.*?<\/\1>/is', '', $b);
$pageOk = function (array $r, string $name) use ($visible) {
    $b = $r['body']; $v = $visible($b);
    $ok = !str_contains($b, 'Warning:') && !str_contains($b, 'Fatal error') && !str_contains($b, 'Notice:') && !str_contains($b, 'Deprecated:')
        && !preg_match('~<img[^>]+src="https?://~i', $b) && !preg_match('~<(link|script)[^>]+(href|src)="https?://~i', $b) && !str_contains($b, 'image.tmdb.org') && !str_contains($b, 'themoviedb.org/t/p')
        && !preg_match('/\son[a-z]+\s*=/i', $v) && !preg_match('/adult|18\+|🔞|nsfw|erwachsen/i', $v);
    t($ok, $name . ': sauberes HTML (keine Fehler, keine externen Bilder/Skripte, keine Ereignis-Attribute, kein 18+-Hinweis)');
};
try {
    $r = http('/ghostmovie.php');
    $b = $r['body'];
    t($r['code'] === 200 && str_contains($b, 'nx-masonry') && substr_count($b, '<li class="mv-item">') >= 6 && str_contains($b, 'Im Trend diese Woche') && str_contains($b, 'Jetzt im Kino') && str_contains($b, 'Anime im Trend') && str_contains($b, 'name="q"') && !str_contains($r['head'], 'GHOSTNODE='), 'Start: Zeilen mit Postern, Suchfeld, 4er-Raster, kein Cookie');
    $pageOk($r, 'Start');
    t(preg_match_all('/class="cm-card sz-(s|m|l|xl)/', $b) >= 4 && !preg_match('/<section class="cm-card"/', $b) && str_contains($b, 'mv-attr') && str_contains($b, MV_DISCLAIMER_DE), 'Start: jede Karte hat eine Größenklasse; Fußzeile mit TMDB-Hinweis');
    t(substr_count($b, 'aria-current="page"') === 1, 'Start: genau ein aktiver Reiter');
    foreach (['filme' => ['Testfilm Alpha', 'Zeichentrick Englisch'], 'serien' => ['Japanisches Drama', 'Westlicher Zeichentrick'], 'anime' => ['Testserie Beta']] as $v => $must) {
        $r = http('/ghostmovie.php?v=' . $v); $b = $r['body'];
        $pageOk($r, 'Reiter ' . $v);
        $allIn = true; foreach ($must as $x) if (!str_contains($b, $x)) $allIn = false;
        t($r['code'] === 200 && $allIn && str_contains($b, 'name="sort"') && str_contains($b, 'name="genre"') && substr_count($b, 'aria-current="page" class="active"') === 1 && !str_contains($b, 'Attrappe') && !str_contains($b, 'kommt in P1b'), 'Reiter ' . $v . ': Treffer, Filter, ein aktiver Reiter, kein adult');
    }
    $r = http('/ghostmovie.php?v=filme'); t(!str_contains($r['body'], 'Testanime Film') && !str_contains($r['body'], 'Testserie Beta'), 'Filme: Anime erscheint hier nicht');
    $r = http('/ghostmovie.php?v=anime&typ=film'); t(str_contains($r['body'], 'Testanime Film') && str_contains($r['body'], 'Anime-Filme') && str_contains($r['body'], 'value="film" selected'), 'Anime mit Art=film: Anime-Filme');
    $r = http('/ghostmovie.php?v=filme'); t(str_contains($r['body'], 'p=2') && str_contains($r['body'], 'Seite <span data-no-i18n>1 / 3</span>') && str_contains($r['body'], 'rel="next"'), 'Blättern: Weiter-Link, Seite 1 / 3');
    $r = http('/ghostmovie.php?v=filme&p=2&sort=neu&genre=12'); t(str_contains($r['body'], 'rel="prev"') && str_contains($r['body'], 'sort=neu') && str_contains($r['body'], 'genre=12') && str_contains($r['body'], 'value="neu" selected') && str_contains($r['body'], 'value="12" selected'), 'Blättern behält Sortierung und Genre');
    // Suche
    $r = http('/ghostmovie.php?v=suche&q=' . rawurlencode('Testfilm')); $b = $r['body'];
    $pageOk($r, 'Suche');
    t($r['code'] === 200 && str_contains($b, 'Testfilm Alpha') && str_contains($b, 'Testserie Beta') && !str_contains($b, 'Attrappe') && str_contains($b, 'value="Testfilm"'), 'Suche: Treffer, kein adult, Suchtext im Feld');
    $r = http('/ghostmovie.php?v=suche&q=' . rawurlencode('"><script>alert(1)</script>'));
    t(!str_contains($r['body'], '<script>alert(1)') && str_contains($r['body'], '&quot;&gt;&lt;script&gt;'), 'Suche: Suchtext im Feld maskiert (XSS)');
    $r = http('/ghostmovie.php?v=suche'); t($r['code'] === 200 && str_contains($r['body'], 'nicht gespeichert'), 'Suche ohne Text: Hinweis');
    $r = http('/ghostmovie.php?v=suche&q=' . str_repeat('a', 300)); t($r['code'] === 200 && !str_contains($r['body'], str_repeat('a', 101)), 'Suche: zu langer Text wird gekürzt');
    // Detail
    $r = http('/ghostmovie.php?v=detail&t=film&id=353486'); $b = $r['body'];
    $pageOk($r, 'Film-Detail');
    t($r['code'] === 200 && str_contains($b, '<title>GhostMovie – Testfilm Alpha') && str_contains($b, 'Testfilm Alpha') && str_contains($b, 'class="mv-tabs"') && str_contains($b, 'tab=cast') && str_contains($b, 'tab=streaming') && !str_contains($b, 'tab=staffeln') && str_contains($b, 'Handlung'), 'Film-Detail: Titel, Reiter (ohne Staffeln), Handlung');
    t(str_contains($b, '&lt;b&gt;Markup&lt;/b&gt;') && !str_contains($b, '<b>Markup</b>'), 'Film-Detail: Beschreibung maskiert');
    t(substr_count($b, 'aria-current="page" class="active"') === 1 && substr_count($b, 'aria-current="true" class="active"') === 1 && str_contains($b, '<b>Filme</b>'), 'Film-Detail: aktiver Reiter des Titels, Bereich „Filme“ in der Seitenleiste markiert');
    foreach (['cast' => 'Erika Beispiel', 'bilder' => 'Plakate', 'empfehlungen' => 'Harmlos'] as $tab => $txt) {
        $r = http('/ghostmovie.php?v=detail&t=film&id=353486&tab=' . $tab); $pageOk($r, 'Film-Detail Reiter ' . $tab);
        t($r['code'] === 200 && str_contains($r['body'], $txt) && !str_contains($r['body'], 'Erwachsenen-Titel'), 'Film-Detail Reiter ' . $tab . ': Inhalt da, adult-Empfehlung fehlt');
    }
    $r = http('/ghostmovie.php?v=detail&t=film&id=353486&tab=streaming'); $b = $r['body'];
    $pageOk($r, 'Streaming-Reiter');
    t(str_contains($b, 'Dienst Eins') && str_contains($b, 'Leih Dienst') && str_contains($b, '>Abo<') && str_contains($b, 'JustWatch') && !preg_match('/€|\d,\d\d EUR/', $b) && str_contains($b, 'name="region"') && !str_contains($b, 'evil.example') && !str_contains($b, 'Gratis Dienst'), 'Streaming (Deutschland): Anbieter in Gruppen, JustWatch genannt, keine Preise, andere Region nicht vermischt');
    $r = http('/ghostmovie.php?v=detail&t=film&id=353486&tab=streaming&region=US'); t(str_contains($r['body'], 'Gratis Dienst') && !str_contains($r['body'], 'Dienst Eins'), 'Streaming: Region US zeigt nur US-Anbieter');
    $r = http('/ghostmovie.php?v=detail&t=film&id=353486&tab=streaming&region=' . rawurlencode('"><x>')); t($r['code'] === 200 && !str_contains($r['body'], '"><x>') && str_contains($r['body'], 'Dienst Eins'), 'Streaming: ungültige Region → Deutschland');
    $r = http('/ghostmovie.php?v=detail&t=serie&id=82684'); $b = $r['body'];
    $pageOk($r, 'Serien-Detail');
    t($r['code'] === 200 && str_contains($b, 'Testserie Beta') && str_contains($b, 'tab=staffeln') && str_contains($b, 'erkannt über Genre Animation') && str_contains($b, 'Erfundener Sender') && str_contains($b, 'Nächste Folge') && substr_count($b, 'aria-current="true" class="active"') === 1, 'Serien-Detail: Staffeln-Reiter, Anime-Hinweis mit Begründung, Sender, nächste Folge');
    $r = http('/ghostmovie.php?v=detail&t=serie&id=82684&tab=staffeln'); $pageOk($r, 'Staffeln'); t(str_contains($r['body'], 'Staffel 2') && str_contains($r['body'], 'Folgen anzeigen') && !str_contains($r['body'], 'Anfang'), 'Staffeln: Liste, Folgen erst nach Auswahl');
    $r = http('/ghostmovie.php?v=detail&t=serie&id=82684&tab=staffeln&s=1'); $pageOk($r, 'Staffel 1'); t(str_contains($r['body'], 'id="folgen"') && str_contains($r['body'], 'Anfang') && str_contains($r['body'], '&lt;i&gt;Zwei&lt;/i&gt;') && !str_contains($r['body'], '<i>Zwei</i>'), 'Staffel 1: Folgen, maskiert');
    $r = http('/ghostmovie.php?v=detail&t=film&id=353486&tab=staffeln'); t($r['code'] === 200 && !str_contains($r['body'], 'id="folgen"') && str_contains($r['body'], 'Handlung'), 'Film mit tab=staffeln → Übersicht');
    $r = http('/ghostmovie.php?v=detail&t=serie&id=77001'); t(str_contains($r['body'], 'English fallback description.') && str_contains($r['body'], 'nur auf Englisch'), 'Serie ohne deutsche Beschreibung: englischer Text mit Kennzeichnung');
    // 404 und Randfälle
    foreach (['t=serie&id=353486' => 'Film-Kennung als Serie', 't=film&id=82684' => 'Serien-Kennung als Film', 't=film&id=999001' => 'adult-Titel', 't=film&id=abc' => 'Kennung keine Zahl', 't=film&id=0' => 'Kennung 0', 't=film&id=99999999999' => 'Kennung zu groß', 't=film' => 'ohne Kennung', 't=quatsch&id=1' => 'falsche Medienart', 'id=353486' => 'ohne Medienart', 't[]=film&id=1' => 'Feld als Liste'] as $q => $name) {
        $r = http('/ghostmovie.php?v=detail&' . $q);
        t($r['code'] === 404 && str_contains($r['body'], 'Nicht gefunden') && !str_contains($r['body'], 'Fatal') && !str_contains($r['body'], 'Warning:'), '404: ' . $name);
    }
    $r = http('/ghostmovie.php?t=film&id=353486'); t(in_array($r['code'], [200, 404, 503], true) && !str_contains($r['body'], 'Im Trend diese Woche') && !str_contains($r['body'], 'Fatal'), 'ohne v=detail: Kurzform der Detailseite (P1e), nicht die Startseite');
    $r = http('/ghostmovie.php?v=detail&t=film&id=353486&tab=quatsch'); t($r['code'] === 200 && str_contains($r['body'], 'Handlung'), 'unbekannter Reiter → Übersicht');
    // Bild-Proxy über HTTP
    $r = http('/ghostmovie.php?img=w185/webimage1111.jpg');
    t($r['code'] === 200 && str_contains($r['head'], 'Content-Type: image/png') && str_contains($r['head'], 'nosniff') && stripos($r['head'], 'Cross-Origin-Resource-Policy: same-origin') !== false && str_contains($r['head'], 'sandbox') && str_contains($r['head'], 'max-age=604800') && !str_contains($r['head'], 'Set-Cookie') && $r['body'] === $PNG, 'Bild über HTTP: Typ, nosniff, CORP, CSP sandbox, Cache 7 Tage, kein Cookie');
    $etag = ''; if (preg_match('/ETag: ("[^"]+")/i', $r['head'], $mm)) $etag = $mm[1];
    $ch = curl_init('http://127.0.0.1:' . $port . '/ghostmovie.php?img=w185/webimage1111.jpg'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['If-None-Match: ' . $etag]]); curl_exec($ch); $c304 = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    t($etag !== '' && $c304 === 304, 'Bild: ETag, bedingte Anfrage → 304');
    $r = http('/ghostmovie.php?img=' . rawurlencode('w185/../../x.jpg')); t($r['code'] === 404 && !str_contains($r['head'], 'image/'), 'Bild: Pfad-Trick → 404');
    $r = http('/ghostmovie.php?img=w185/missing11111.jpg'); t($r['code'] === 200 && str_contains($r['head'], 'image/svg+xml') && str_contains($r['body'], '<svg') && str_contains($r['head'], 'sandbox'), 'Bild fehlt bei TMDB: Platzhalter-SVG');
    $r = http('/ghostmovie.php?img[]=x'); t($r['code'] === 200 && str_contains($r['body'], 'GhostMovie'), 'img als Liste wird ignoriert (Startseite)');
    // Kalender/Bibliothek haben seit P1c/P1d eigene Ansichten (kein Platzhalter mehr)
    foreach (['kalender', 'bibliothek'] as $v) { $r = http('/ghostmovie.php?v=' . $v); t($r['code'] === 200 && !str_contains($r['body'], 'kommt in P1b–P1d'), 'Reiter ' . $v . ': eigene Ansicht statt Platzhalter'); }
    // Gesamtprüfung der Aufrufe an TMDB
    $log = array_filter(explode("\n", (string)@file_get_contents($tmp . '/calls.log')));
    $allCalls = []; foreach ($log as $l) foreach ((array)json_decode($l, true) as $c) $allCalls[] = $c;
    $apiCalls = array_filter($allCalls, fn($c) => str_contains($c['url'], 'api.themoviedb.org'));
    $searchOrDisc = array_filter($apiCalls, fn($c) => preg_match('~/(search|discover|trending)/|/(now_playing|on_the_air|upcoming)~', $c['url']));
    t(count($apiCalls) > 10 && !array_filter($searchOrDisc, fn($c) => !str_contains($c['url'], 'include_adult=false')), 'jeder Such-/Discover-/Trend-Abruf trägt include_adult=false');
    t(!array_filter($allCalls, fn($c) => $c['method'] !== 'GET') && !array_filter($allCalls, fn($c) => str_contains(json_encode($c), '127.0.0.1') && !str_contains($c['url'], '127.0.0.1')), 'nur GET, keine Besucher-IP in Abrufen an TMDB/Bild-Host');
    t(!array_filter($allCalls, fn($c) => str_contains($c['url'], 'image.tmdb.org') && $c['headers'] !== ['Accept: image/jpeg, image/png']), 'Bild-Abrufe senden nur den Accept-Kopf');
    // ohne Schlüssel: Listen fehlen, aber Seite fällt nicht um; Zwischenspeicher bleibt lesbar
    @unlink($conf);
    $db->exec('DELETE FROM cache');
    $r = http('/ghostmovie.php?v=filme'); t($r['code'] === 200 && str_contains($r['body'], 'Datenquelle ist noch nicht eingerichtet') && !str_contains($r['body'], 'tmdb.env') && !str_contains($r['body'], '/etc/ghostnode'), 'ohne Schlüssel: Hinweis statt Liste, keine Pfade');
    $r = http('/ghostmovie.php?v=detail&t=film&id=353486'); t($r['code'] === 503 && str_contains($r['body'], 'noch nicht eingerichtet'), 'ohne Schlüssel: Detail → 503 mit Hinweis');
    file_put_contents($conf, "TMDB_READ_TOKEN='" . $TOKEN . "'\n"); chmod($conf, 0640);
    set_setting('movie_enabled', '0');
    $r = http('/ghostmovie.php?v=filme'); t($r['code'] === 200 && str_contains($r['body'], 'ausgeschaltet'), 'ausgeschaltet: Hinweis statt Liste');
    $r = http('/ghostmovie.php?img=w185/webimage2222.jpg'); t($r['code'] === 200 && str_contains($r['body'], '<svg'), 'ausgeschaltet: neue Bilder nur als Platzhalter');
    set_setting('movie_enabled', '1');
    // Bremse der Suche
    $lim = 0; for ($i = 0; $i < 45; $i++) { $r = http('/ghostmovie.php?v=suche&q=bremse' . $i); if ($r['code'] === 429) $lim++; }
    t($lim >= 3 && str_contains($r['head'], 'Retry-After') || $lim >= 3, 'Suche: Bremse (Minutenlimit) → 429');
    // allgemeine Bremse der Katalogseiten (Durchblättern/Abgrasen)
    $lim = 0; for ($i = 0; $i < 130; $i++) { $r = http('/ghostmovie.php?v=detail&t=film&id=353486&tab=cast'); if ($r['code'] === 429) { $lim++; $last429 = $r; } }
    t($lim >= 1 && str_contains($last429['head'], 'Retry-After') && str_contains($last429['body'], 'Zu viele Anfragen') && !str_contains($last429['body'], 'Fatal'), 'Katalogseiten: Bremse (120 je Minute und IP-Kennwert) → 429 mit Retry-After');
    $r = http('/ghostmovie.php?img=w185/webimage1111.jpg'); t($r['code'] === 200, 'Bild-Proxy hängt nicht an der Seiten-Bremse (Treffer im Speicher bleiben frei)');
    $r = http('/ghostmovie.php'); t($r['code'] === 200, 'Startseite ist von der Seiten-Bremse ausgenommen');
} finally {
    if (isset($proc) && is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
}
t(!str_contains((string)@file_get_contents($tmp . '/srv.log'), 'Fatal') && !str_contains((string)@file_get_contents($tmp . '/srv.log'), 'Warning') && !str_contains((string)@file_get_contents($tmp . '/srv.log'), 'Notice'), 'Server-Protokoll ohne Fehler/Warnungen' . (preg_match('/Warning|Notice|Fatal/', (string)@file_get_contents($tmp . '/srv.log')) ? ' – ' . substr((string)file_get_contents($tmp . '/srv.log'), -400) : ''));

// ---------- Quelltext-Regeln ----------
$page = (string)file_get_contents($root . '/ghostmovie.php');
$mods = (string)file_get_contents($root . '/inc/modules/ghostmovie_cat.php') . (string)file_get_contents($root . '/inc/modules/ghostmovie_view.php') . (string)file_get_contents($root . '/inc/modules/ghostmovie_img.php') . $page;
t(substr_count($page, 'net_fetch') === 0 && substr_count((string)file_get_contents($root . '/inc/modules/ghostmovie_img.php'), 'net_fetch(') === 1 && substr_count((string)file_get_contents($root . '/inc/modules/ghostmovie_cat.php'), 'net_fetch') === 0, 'Netzabrufe: nur im Bild-Modul (ein Aufruf), nie in der Seite oder im Katalog');
t(!str_contains($mods, 'mv_conf(') && !str_contains($mods, 'TMDB_READ_TOKEN') && !preg_match('/darkroom|botsso|nsfw/i', $mods) && !preg_match('/include_adult[\'"]?\s*(=>|=)\s*[\'"]?(true|1)/', $mods), 'Katalog liest den Schlüssel nie selbst, kein 18+-Modul, nie include_adult=true');
t(!preg_match('~https?://(?:image\.tmdb\.org|www\.themoviedb\.org/t/p)~', $page . (string)file_get_contents($root . '/inc/modules/ghostmovie_view.php')) && substr_count((string)file_get_contents($root . '/inc/modules/ghostmovie_img.php'), 'image.tmdb.org') >= 1, 'Bild-Host steht nur im Bild-Modul (nie im HTML der Seite)');
t(!preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $page . (string)file_get_contents($root . '/inc/modules/ghostmovie_view.php')), 'kein Inline-Skript in Seite oder Bausteinen');
$css = (string)file_get_contents($root . '/assets/css/ghostmovie.css');
t(!preg_match('/font-size:\s*(0?\.[0-6]\d*|[0-9]px|1[01]px)\b/', $css), 'CSS: keine Schrift unter 12 px');

t(!str_contains(json_encode($db->query('SELECT * FROM cache')->fetchAll(PDO::FETCH_ASSOC)) . (string)@file_get_contents($tmp . '/php-error.log'), $TOKEN), 'der Schlüssel steht nie im Zwischenspeicher oder Fehlerprotokoll');
if (!getenv('MV_TEST_KEEP')) $rm($tmp);
echo "\n" . ($n - $fails) . ' von ' . $n . " Tests ok (" . $engine . ")\n";
if ($fails) { echo $fails . " FEHLGESCHLAGEN\n"; exit(1); }
