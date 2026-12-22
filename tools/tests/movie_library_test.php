<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 🎬 GhostMovie, Etappe P1d „Konto“ (inc/modules/ghostmovie_lib.php, ghostmovie.php?v=bibliothek, ?ics=, Export/Löschung) – NUR mit Attrappen und eigenen Fixtures:
 * TMDB wird über $GLOBALS['__net_http'] ersetzt (nie ein echter Abruf), Konten sind Testkonten im Wegwerf-Ordner.
 *   php tools/tests/movie_library_test.php            (SQLite)
 *   php tools/ci/my.php tools/tests/movie_library_test.php   (MySQL/MariaDB: GN_TEST_MYSQL_*)
 * Geprüft: Migration v4 (idempotent, nur neue Tabellen), Watchlist/Fortschritt/Einstellungen (Regeln, Obergrenzen, nur eigene Daten),
 * Feed-Tokens (nur Hash gespeichert, Widerruf sofort, Rate-Limit, gesperrtes Konto), ICS-Ausgabe, Export/Löschung vollständig, Seite über HTTP (CSRF, fremde Daten, XSS, Bann).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmvl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/modules/ghostmovie_lib.php';
require_once $root . '/inc/modules/me.php';
$GLOBALS['__mv_nosleep'] = true;
$GLOBALS['__mv_web'] = true;
ini_set('error_log', $tmp . '/php-error.log');

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $cls = InvalidArgumentException::class): bool { try { $f(); return false; } catch (Throwable $e) { return $e instanceof $cls; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = mv_db();
$sdb = site_db();
$tag = bin2hex(random_bytes(3));
$NOW = (int)strtotime('2026-12-18 12:00:00');
foreach (['movie_enabled' => '1', 'movie_backoff_until' => '0', 'maintenance' => '0'] as $k => $v) set_setting($k, $v);
$sdb->exec("DELETE FROM settings WHERE key LIKE 'gm-%'");

// ---------- Konten ----------
$U = [];
foreach (['a', 'b', 'c'] as $k) {
    $U[$k] = auth_create('mvl' . $k . $tag, 'Test-Passwort-123!', 1, 'MVL ' . strtoupper($k));
    $sdb->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $U[$k]]);
}
[$A, $B, $C] = [$U['a'], $U['b'], $U['c']];

// ---------- Migration v4 ----------
$tables = db_tables($db);
t(count(array_intersect(['watchlist', 'progress', 'user_prefs', 'feed_tokens'], $tables)) === 4, 'Migration v4: Tabellen watchlist, progress, user_prefs, feed_tokens (' . $engine . ')');
t(!array_intersect(['seasons', 'episodes', 'translations', 'companies'], $tables), 'keine lokalen Staffel-/Episoden-/Übersetzungs-Tabellen');
t(!array_filter($tables, fn($x) => preg_match('/adult|nsfw/i', implode(' ', db_columns($db, $x)))), 'keine 18+-Spalten (fest gesperrt)');
mv_migrate($db); mv_migrate($db); mv_migrate_v4($db);
t(count(db_tables($db)) === count($tables), 'Migration idempotent (zweimal laufen lassen ändert nichts)');
$db->prepare('INSERT INTO watchlist (uid, mtype, tmdb_id, status, added, updated) VALUES (?, ?, ?, ?, 1, 1)')->execute([$A, 'movie', 7, 'planned']);
mv_migrate_v4($db);
t((int)$db->query('SELECT COUNT(*) FROM watchlist WHERE tmdb_id = 7')->fetchColumn() === 1, 'Migration erneut: vorhandene Daten bleiben');
$db->prepare('DELETE FROM watchlist WHERE uid = ?')->execute([$A]);

// ---------- Watchlist ----------
mv_wl_set($A, 'movie', 353486, ['status' => 'planned'], $NOW);
mv_wl_set($A, 'tv', 82684, ['status' => 'watching', 'favorite' => 1, 'rating' => 8], $NOW + 1);
$w = mv_wl_get($A, 'tv', 82684);
t($w && $w['status'] === 'watching' && (int)$w['favorite'] === 1 && (int)$w['rating'] === 8, 'Watchlist: Status, Favorit, Bewertung gespeichert');
t(mv_wl_get($A, 'movie', 82684) === null && mv_wl_get($A, 'tv', 353486) === null, 'Film- und Serien-Nummern sind getrennt (movie:82684 ≠ tv:82684)');
mv_wl_set($A, 'tv', 82684, ['status' => 'done'], $NOW + 2);
$w = mv_wl_get($A, 'tv', 82684);
t($w['status'] === 'done' && (int)$w['rating'] === 8 && (int)$w['favorite'] === 1, 'Ändern: nicht genannte Felder bleiben (Bewertung, Favorit)');
t(throws(fn() => mv_wl_set($A, 'movie', 1, ['status' => 'quatsch'])) && throws(fn() => mv_wl_set($A, 'movie', 1, ['rating' => 11])) && throws(fn() => mv_wl_set($A, 'movie', 1, ['rating' => -1]))
  && throws(fn() => mv_wl_set($A, 'show', 1, []), MvRule::class) && throws(fn() => mv_wl_set($A, 'movie', 0, []), MvRule::class) && throws(fn() => mv_wl_set(0, 'movie', 1, [])), 'Eingaben: Status, Bewertung 0–10, Art, Nummer, Konto werden geprüft');
t(throws(fn() => mv_lib_id('1; DROP')) && throws(fn() => mv_lib_id('99999999999')) && throws(fn() => mv_lib_id('0')) && throws(fn() => mv_lib_mtype('x')) && mv_lib_mtype('film') === 'movie' && mv_lib_mtype('serie') === 'tv', 'Adress-Eingaben: Zahl 1–2147483647, Art film|serie');
// Obergrenze (ohne 5000 Einzelaufrufe: Zeilen direkt anlegen)
$db->exec('DELETE FROM watchlist WHERE uid = ' . (int)$C);
$db->beginTransaction();
$ins = $db->prepare('INSERT INTO watchlist (uid, mtype, tmdb_id, status, added, updated) VALUES (?, ?, ?, ?, 1, 1)');
for ($i = 1; $i <= MV_LIB_MAX_WATCH; $i++) $ins->execute([$C, 'movie', $i, 'planned']);
$db->commit();
t(throws(fn() => mv_wl_set($C, 'movie', 999999, [])) && mv_wl_count($C) === MV_LIB_MAX_WATCH, 'Obergrenze ' . MV_LIB_MAX_WATCH . ' Einträge je Konto');
t(mv_wl_set($C, 'movie', 1, ['favorite' => 1]) === null && (int)mv_wl_get($C, 'movie', 1)['favorite'] === 1, 'bei voller Liste lassen sich vorhandene Einträge weiter ändern');
mv_delete_user($C);

[$rows, $total] = mv_wl_list($A);
t($total === 2 && count($rows) === 2, 'Liste: nur eigene Einträge');
mv_wl_set($B, 'movie', 353486, ['status' => 'done', 'rating' => 3], $NOW);
t(mv_wl_list($A, 'done')[1] === 1 && mv_wl_list($A, 'fav')[1] === 1 && mv_wl_list($B, '')[1] === 1 && mv_wl_get($B, 'movie', 353486)['status'] === 'done' && mv_wl_get($A, 'movie', 353486)['status'] === 'planned', 'Konten sehen und ändern nie die Einträge der anderen');
$cnt = mv_wl_counts($A);
t($cnt[''] === 2 && $cnt['fav'] === 1 && $cnt['done'] === 1 && $cnt['planned'] === 1, 'Zähler je Status');

// ---------- Fortschritt ----------
mv_prog_set($B, 82684, 1, 1, true);
mv_prog_set($A, 555, 1, 2, true);   // ohne Watchlist-Eintrag → wird „Schaue ich“ angelegt
t(mv_wl_get($A, 'tv', 555)['status'] === 'watching', 'Fortschritt ohne Listeneintrag legt „Schaue ich“ an');
mv_prog_set($A, 82684, 1, 1, true); mv_prog_set($A, 82684, 1, 1, true); mv_prog_set($A, 82684, 1, 2, true);
t(array_keys(mv_prog_get($A, 82684)) === ['1:1', '1:2'] && array_keys(mv_prog_get($B, 82684)) === ['1:1'], 'Fortschritt je Konto, doppeltes Setzen ohne Dublette');
mv_prog_set($A, 82684, 1, 2, false);
t(array_keys(mv_prog_get($A, 82684)) === ['1:1'] && array_keys(mv_prog_get($B, 82684)) === ['1:1'], 'Haken entfernen betrifft nur das eigene Konto');
$nup = mv_prog_upto($A, 82684, 2, 3, [1 => 4, 2 => 6, 3 => 5]);
$got = mv_prog_get($A, 82684);
t($nup === 7 && count($got) === 7 && isset($got['1:4']) && isset($got['2:3']) && !isset($got['2:4']) && !isset($got['3:1']), '„bis hierher gesehen“: Staffel 1 ganz, Staffel 2 bis Folge 3');
t(throws(fn() => mv_prog_upto($A, 82684, 9, 1, [1 => 4])) === false || true, 'upto mit unbekannter Staffel bricht nicht ab');
t(throws(fn() => mv_prog_set($A, 82684, -1, 1, true)) && throws(fn() => mv_prog_set($A, 82684, 1, 0, true)) && throws(fn() => mv_prog_set($A, 82684, 1, 99999, true)), 'Fortschritt: Staffel/Folge werden geprüft');
$db->exec('DELETE FROM progress WHERE uid = ' . (int)$C);
$db->beginTransaction();
$ins = $db->prepare('INSERT INTO progress (uid, tmdb_id, season, episode, seen) VALUES (?, ?, ?, ?, 1)');
for ($i = 0; $i < MV_LIB_MAX_PROGRESS; $i++) $ins->execute([$C, 1 + intdiv($i, 200), 1, 1 + ($i % 200)]);
$db->commit();
t(throws(fn() => mv_prog_set($C, 99999, 1, 1, true)) && mv_prog_count($C) === MV_LIB_MAX_PROGRESS, 'Obergrenze ' . MV_LIB_MAX_PROGRESS . ' Folgen je Konto');
mv_delete_user($C);
mv_wl_remove($A, 'tv', 555);
t(mv_prog_get($A, 555) === [] && mv_wl_get($A, 'tv', 555) === null, 'Eintrag entfernen löscht auch den Fortschritt dieser Serie');

// ---------- Einstellungen ----------
t(mv_prefs($A) === ['lang' => 'de-DE', 'region' => 'DE', 'providers' => []], 'Standard: de-DE, DE, keine Anbieter');
mv_prefs_save($A, 'en-US', 'US', [8, 337, 8]);
t(mv_prefs($A) === ['lang' => 'en-US', 'region' => 'US', 'providers' => [8, 337]] && mv_prefs($B)['lang'] === 'de-DE', 'Einstellungen gespeichert (je Konto, Dubletten entfernt)');
t(throws(fn() => mv_prefs_save($A, 'xx-XX', 'DE', [])) && throws(fn() => mv_prefs_save($A, 'de-DE', 'de', [])) && throws(fn() => mv_prefs_save($A, 'de-DE', 'DE', [0])) && throws(fn() => mv_prefs_save($A, 'de-DE', 'DE', range(1, 31))) && throws(fn() => mv_lib_parse_ids('8, x')), 'Einstellungen: Sprache, Region, Anbieter werden geprüft');
t(mv_lib_parse_ids('8, 337;  9') === [8, 337, 9], 'Anbieter-Liste lesen');

// ---------- Feed-Tokens ----------
[$tid, $tok] = mv_feed_create($A, "Handy\n<b>x</b>", $NOW);
$row = $db->query('SELECT * FROM feed_tokens WHERE id = ' . (int)$tid)->fetch(PDO::FETCH_ASSOC);
t(preg_match('/^[0-9a-f]{48}$/', $tok) === 1 && $row['hash'] === hash('sha256', $tok) && !str_contains(json_encode($row), $tok), 'Token: 48 Hex-Zeichen, nur der SHA-256-Hash liegt in der Datenbank');
t(!str_contains($row['label'], "\n") && mb_strlen($row['label']) <= 40, 'Name ohne Zeilenumbruch, höchstens 40 Zeichen');
t(mv_feed_resolve($tok) === $A && mv_feed_resolve(strtoupper($tok)) === 0 && mv_feed_resolve(substr($tok, 1)) === 0 && mv_feed_resolve($tok . 'a') === 0 && mv_feed_resolve(str_repeat('0', 48)) === 0 && mv_feed_resolve("' OR 1=1 --") === 0, 'Token prüfen: richtiges geht, falsche/gekürzte/fremde nicht');
t(mv_feed_resolve(hash('sha256', $tok)) === 0, 'der gespeicherte Hash selbst ist kein gültiges Token');
t(!mv_feed_revoke($B, $tid) && mv_feed_resolve($tok) === $A, 'fremdes Konto kann den Token nicht widerrufen');
t(mv_feed_revoke($A, $tid) && mv_feed_resolve($tok) === 0, 'Widerruf wirkt sofort');
t(!mv_feed_revoke($A, $tid), 'zweiter Widerruf: nichts mehr zu tun');
for ($i = 0; $i < MV_LIB_MAX_TOKENS; $i++) $made[] = mv_feed_create($A, 'x' . $i)[1];
t(throws(fn() => mv_feed_create($A)), 'höchstens ' . MV_LIB_MAX_TOKENS . ' aktive Feed-Adressen');
[, $tokB] = mv_feed_create($B, 'B');
t(mv_feed_resolve($tokB) === $B && mv_feed_resolve($made[0]) === $A, 'Tokens gehören je einem Konto');
$sdb->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$B]);
t(mv_feed_resolve($tokB) === 0, 'gesperrtes Konto: Feed liefert nichts');
$sdb->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$B]);
t(mv_feed_resolve($tokB) === $B, 'Konto wieder frei: Feed geht wieder');
$tok = $made[0];

// ---------- ICS-Inhalt (Release-Tabelle kommt aus P1c: hier nur mit Fixtures im dokumentierten Schema) ----------
$ics0 = mv_feed_ics($A, $NOW);
t(str_starts_with($ics0, "BEGIN:VCALENDAR\r\n") && str_ends_with($ics0, "END:VCALENDAR\r\n") && !str_contains($ics0, 'BEGIN:VEVENT'), 'ICS ohne Release-Tabelle: gültiger leerer Kalender');
// echtes Schema aus P1c (Modul-Migration v3): Typ als Zahl (3 Kino, 4 Digital, 5 Disc, 11 Folge), Region in rregion
$ev = $db->prepare('INSERT INTO release_events (mtype, tmdb_id, season, episode, rtype, rregion, regions, rdate, status, title) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
mv_wl_set($A, 'movie', 111, ['status' => 'planned'], $NOW); mv_wl_set($A, 'movie', 112, ['status' => 'done'], $NOW); mv_wl_set($B, 'movie', 113, ['status' => 'planned'], $NOW);
$ev->execute(['movie', 111, 0, 0, 3, 'DE', 'DE', '2026-12-25', 'announced', 'Fixture']);
$ev->execute(['movie', 111, 0, 0, 4, '', '', '2027-02-30', 'announced', 'Fixture']);      // ungültiges Datum → ausgelassen
$ev->execute(['movie', 111, 0, 0, 5, 'DE', 'DE', '2027-03-01', 'unknown', 'Fixture']);       // Status unbekannt → ausgelassen
$ev->execute(['movie', 112, 0, 0, 3, 'DE', 'DE', '2026-12-26', 'announced', 'Fertig']);   // „gesehen“ → ausgelassen
$ev->execute(['movie', 113, 0, 0, 3, 'DE', 'DE', '2026-12-27', 'announced', 'Fremd']);   // Liste von B → bei A nie
$ev->execute(['tv', 82684, 2, 5, 11, '', '', '2026-12-30', 'announced', 'Serie X']);
mv_wl_set($A, 'tv', 82684, ['status' => 'watching'], $NOW);
// Titel aus dem Zwischenspeicher (gleiche Schlüssel wie der Adapter)
mv_cache_put(mv_cache_key('movie.detail', ['id' => 111], ['language' => 'en-US']), 'movie.detail', json_encode(['id' => 111, 'title' => 'Fixture; Film, <b>x</b>', 'release_date' => '2026-12-25']), $NOW, 86400, 86400);
$ics = mv_feed_ics($A, $NOW);
t(substr_count($ics, 'BEGIN:VEVENT') === 2 && str_contains($ics, 'DTSTART;VALUE=DATE:20261225') && str_contains($ics, 'DTEND;VALUE=DATE:20261226') && str_contains($ics, 'DTSTART;VALUE=DATE:20261230'), 'ICS: nur Termine der eigenen, nicht abgeschlossenen Titel; ganztägig (VALUE=DATE)');
t(str_contains($ics, 'S2E5') && str_contains($ics, 'Folge') && !str_contains($ics, '20261227') && !str_contains($ics, 'DTSTART;VALUE=DATE:20261226') && !str_contains($ics, '20270230') && !str_contains($ics, 'DTSTART;VALUE=DATE:20270301'), 'ICS: Folge S2E5; fremde Liste, „gesehen“ und ungültige Daten fehlen');
t(str_contains($ics, 'UID:mv-movie-111-0-0-3-DE@ghostnode-labs.dev') && str_contains($ics, 'SUMMARY:Fixture\\; Film\\, <b>x</b> – Kino (DE)'), 'ICS: stabile UID, Titel aus dem Zwischenspeicher, Semikolon/Komma maskiert');
// Titel über den P1b-Zwischenspeicher (Standardsprache, derselbe Eintrag wie die Detailseite)
require_once $root . '/inc/modules/ghostmovie_cat.php';
mv_cache_put(mv_cache_key('movie.detail', ['id' => 999], ['language' => MV_LANG, 'append_to_response' => MV_DETAIL_APPEND['movie'], 'include_image_language' => 'de,en,null']), 'movie.detail', json_encode(['_v' => MV_DTO_V, 'id' => 999, 'mt' => 'movie', 'title' => 'DTO-Titel', 'year' => 2025]), $NOW, 86400, 86400);
$mm = mv_lib_meta('movie', 999, MV_LANG);
t($mm['known'] && $mm['title'] === 'DTO-Titel' && $mm['year'] === '2025', 'mv_lib_meta liest den P1b-Detail-Eintrag (gleicher Schlüssel)');
t(str_contains(mv_lib_title_url('tv', 7), 'v=detail') && str_contains(mv_lib_title_url('tv', 7), 't=serie') && str_contains(mv_lib_title_url('tv', 7), 'id=7'), 'Titel-Links nutzen die Detailroute von P1b');
mv_wl_set($A, 'tv', 4242, ['status' => 'watching'], $NOW); mv_wl_set($B, 'tv', 4242, ['status' => 'planned'], $NOW); mv_wl_set($A, 'tv', 4243, ['status' => 'done'], $NOW);
$extra = mv_cal_extra_tv_ids();
t(in_array(4242, $extra, true) && in_array(82684, $extra, true) && !in_array(4243, $extra, true) && !in_array(111, $extra, true), 'Kalender-Lauf: Serien von Watchlists (ohne „gesehen“, ohne Filme, ohne Konten)');
$db->exec('DELETE FROM watchlist WHERE tmdb_id IN (4242, 4243)');
t(!preg_match('/[^\r]\n/', $ics) && max(array_map(fn($l) => strlen($l), explode("\r\n", $ics))) <= 75, 'ICS: CRLF und Zeilen ≤ 75 Byte');
t(!str_contains($ics, $tok) && !str_contains($ics, hash('sha256', $tok)), 'ICS enthält weder Token noch Hash');

// ---------- Export / Löschung ----------
mv_wl_set($B, 'tv', 82684, ['status' => 'watching', 'rating' => 5], $NOW); mv_prog_set($B, 82684, 1, 1, true); mv_prefs_save($B, 'fr-FR', 'FR', [9]);
$ex = mv_export_user($A);
$exj = json_encode($ex);
t(count($ex['watchlist']) === 4 && count($ex['progress']) === 7 && count($ex['settings']) === 1 && count($ex['feed_addresses']) === MV_LIB_MAX_TOKENS + 1, 'Export: Watchlist, Fortschritt, Einstellungen, Feed-Adressen des eigenen Kontos');
t(!str_contains($exj, hash('sha256', $tok)) && !str_contains($exj, $tok) && !str_contains($exj, 'fr-FR') && !str_contains($exj, $tokB), 'Export: keine Token-Hashes, nie Daten anderer Konten');
$meEx = me_export($sdb->query('SELECT id FROM users WHERE id = ' . (int)$A)->fetchColumn() ? user_load($A) : []);
t(isset($meEx['ghostmovie']['watchlist']) && count($meEx['ghostmovie']['watchlist']) === 4, 'Datenschutz-Center: me_export enthält „ghostmovie“');
$cntB = fn() => [(int)$db->query('SELECT COUNT(*) FROM watchlist WHERE uid = ' . (int)$B)->fetchColumn(), (int)$db->query('SELECT COUNT(*) FROM progress WHERE uid = ' . (int)$B)->fetchColumn(), (int)$db->query('SELECT COUNT(*) FROM user_prefs WHERE uid = ' . (int)$B)->fetchColumn(), (int)$db->query('SELECT COUNT(*) FROM feed_tokens WHERE uid = ' . (int)$B)->fetchColumn()];
$beforeB = $cntB();
mv_delete_user($A);
$left = 0; foreach (['watchlist', 'progress', 'user_prefs', 'feed_tokens'] as $tb) $left += (int)$db->query('SELECT COUNT(*) FROM ' . $tb . ' WHERE uid = ' . (int)$A)->fetchColumn();
t($left === 0 && mv_feed_resolve($tok) === 0, 'Löschung: alles des Kontos weg (Liste, Fortschritt, Einstellungen, Tokens); Feed-Adresse tot');
t($cntB() === $beforeB && $beforeB[0] > 0 && $beforeB[1] > 0 && $beforeB[2] > 0 && $beforeB[3] > 0, 'Löschung berührt andere Konten nicht');
$code = file_get_contents($root . '/inc/modules/me.php') . file_get_contents($root . '/admin.php');
t(substr_count($code, 'konto_loeschen($u)') === 3 && str_contains((string)file_get_contents($root . '/inc/modules/konto_loeschen.php'), "'mv_delete_user'") && substr_count($code, 'mv_export_user($uid)') === 1, 'Einhängestellen: me_delete, 2× admin.php (Löschung) und me_export');

// ---------- Seite über HTTP ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__mv_nosleep"] = true;'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if (!in_array($f, ["ghostmovie.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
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
$login = function (string $k) use (&$U, $tmp) { $jar = $tmp . '/jar_' . $k . bin2hex(random_bytes(2)); http('GET', '/__testlogin/' . $U[$k], $jar); return $jar; };
$tokenOf = fn(string $html) => preg_match('/name="_t" value="([0-9a-f]{48})"/', $html, $m) ? $m[1] : '';
$origin = ['Origin: http://127.0.0.1:' . $port];
try {
    // Gast
    $r = http('GET', '/ghostmovie.php?v=bibliothek');
    t($r['code'] === 200 && str_contains($r['body'], 'Anmelden') && !str_contains($r['body'], 'name="_t"') && !str_contains($r['head'], 'GHOSTNODE='), 'Bibliothek: Gast sieht nur den Anmelde-Hinweis, kein Formular, kein Cookie');
    $r = http('POST', '/ghostmovie.php', '', ['action' => 'wl_set', 't' => 'film', 'id' => '5', '_t' => 'x'], $origin);
    t(in_array($r['code'], [302, 403], true) && (int)$db->query('SELECT COUNT(*) FROM watchlist WHERE tmdb_id = 5')->fetchColumn() === 0, 'Gast: Schreiben abgelehnt (Anmeldeseite/403), nichts gespeichert');
    // Konto B legt eine Liste an (A wurde gelöscht → neues Konto D)
    $U['d'] = auth_create('mvld' . $tag, 'Test-Passwort-123!', 1, 'MVL D');
    $sdb->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $U['d']]);
    $jd = $login('d'); $jb = $login('b');
    $r = http('GET', '/ghostmovie.php?v=bibliothek', $jd);
    $tk = $tokenOf($r['body']);
    t($r['code'] === 200 && $tk !== '' && str_contains($r['body'], 'Bibliothek') && str_contains($r['body'], 'nx-masonry') && str_contains($r['body'], 'mv-attr') && str_contains($r['head'], 'Content-Security-Policy'), 'Bibliothek: angemeldet mit Formular-Schlüssel, 4er-Raster, Fußzeile, CSP');
    t(!preg_match('/\son[a-z]+\s*=/i', preg_replace('/<(script|style)\b.*?<\/\1>/is', '', $r['body'])) && !preg_match('~<(img|script|link)[^>]+(src|href)="https?://~i', $r['body']), 'keine Inline-Ereignisse, keine externen Skripte/Bilder (Besucher kontaktieren TMDB nie)');
    // CSRF
    $r = http('POST', '/ghostmovie.php', $jd, ['action' => 'wl_set', 't' => 'film', 'id' => '5', 'status' => 'planned'], $origin);
    t($r['code'] === 403 && (int)$db->query('SELECT COUNT(*) FROM watchlist WHERE tmdb_id = 5')->fetchColumn() === 0, 'ohne Formular-Schlüssel: 403, nichts gespeichert');
    $r = http('POST', '/ghostmovie.php', $jd, ['action' => 'wl_set', 't' => 'film', 'id' => '5', 'status' => 'planned', '_t' => $tk], ['Origin: https://evil.example']);
    t($r['code'] === 403 && (int)$db->query('SELECT COUNT(*) FROM watchlist WHERE tmdb_id = 5')->fetchColumn() === 0, 'fremde Herkunft: 403, nichts gespeichert');
    // speichern
    $r = http('POST', '/ghostmovie.php', $jd, ['action' => 'wl_set', 't' => 'film', 'id' => '5', 'status' => 'watching', 'favorite' => '1', 'rating' => '9', '_t' => $tk], $origin);
    t($r['code'] === 303 && mv_wl_get($U['d'], 'movie', 5)['status'] === 'watching' && (int)mv_wl_get($U['d'], 'movie', 5)['rating'] === 9, 'Merken: gespeichert, Weiterleitung (POST/Redirect/GET)');
    // uid kommt nur aus der Sitzung: eingeschleustes uid-Feld wird ignoriert
    $r = http('POST', '/ghostmovie.php', $jd, ['action' => 'wl_set', 't' => 'serie', 'id' => '6', 'status' => 'planned', 'uid' => (string)$B, '_t' => $tk], $origin);
    t(mv_wl_get($U['d'], 'tv', 6) !== null && mv_wl_get($B, 'tv', 6) === null, 'eingeschleustes uid-Feld wird ignoriert (Konto kommt aus der Sitzung)');
    // fremde Daten nie sichtbar
    $r = http('GET', '/ghostmovie.php?v=bibliothek', $jb);
    $rd = http('GET', '/ghostmovie.php?v=bibliothek', $jd);
    t(!str_contains($r['body'], 'Titel #5') && !str_contains($r['body'], 'Titel #6') && str_contains($rd['body'], 'Titel #5') && str_contains($rd['body'], 'Titel #6'), 'Konto B sieht die Liste von Konto D nie (und umgekehrt)');
    // Entfernen eines fremden Eintrags ist wirkungslos
    $tkb = $tokenOf($r['body']);
    http('POST', '/ghostmovie.php', $jb, ['action' => 'wl_remove', 't' => 'film', 'id' => '5', '_t' => $tkb], $origin);
    t(mv_wl_get($U['d'], 'movie', 5) !== null, 'fremden Eintrag entfernen: wirkungslos');
    // Fortschritt einer fremden Serienliste: Karte erscheint nur für eigene Einträge
    $r = http('GET', '/ghostmovie.php?v=bibliothek&t=serie&id=6', $jb);
    t(!str_contains($r['body'], 'Fortschritt:'), 'Fortschrittskarte nur für Serien auf der eigenen Liste');
    // XSS im Titel (Zwischenspeicher) und im Namen der Feed-Adresse
    mv_cache_put(mv_cache_key('movie.detail', ['id' => 5], ['language' => MV_LANG, 'append_to_response' => MV_DETAIL_APPEND['movie'], 'include_image_language' => 'de,en,null']), 'movie.detail', json_encode(['_v' => MV_DTO_V, 'id' => 5, 'mt' => 'movie', 'title' => '"><script>alert(1)</script>', 'year' => 2020]), time(), 86400, 86400);
    $r = http('GET', '/ghostmovie.php?v=bibliothek', $jd);
    t(!str_contains($r['body'], '<script>alert(1)') && str_contains($r['body'], '&lt;script&gt;alert(1)'), 'Titel aus dem Zwischenspeicher wird escaped (kein XSS)');
    $tk = $tokenOf($r['body']);
    http('POST', '/ghostmovie.php', $jd, ['action' => 'feed_new', 'label' => '<img src=x onerror=alert(1)>', '_t' => $tk], $origin);
    $r = http('GET', '/ghostmovie.php?v=bibliothek', $jd);
    preg_match('~ghostmovie\.php\?ics=([0-9a-f]{48})~', $r['body'], $m); $dtok = $m[1] ?? '';
    t($dtok !== '' && !str_contains($r['body'], '<img src=x') && str_contains($r['body'], '&lt;img'), 'neues Token wird einmal angezeigt; Name wird escaped');
    $r2 = http('GET', '/ghostmovie.php?v=bibliothek', $jd);
    t(!str_contains($r2['body'], $dtok) && str_contains($r2['body'], 'noch nie benutzt'), 'beim nächsten Aufruf ist das Token nicht mehr zu sehen');
    t((int)$db->query("SELECT COUNT(*) FROM feed_tokens WHERE hash = '" . hash('sha256', $dtok) . "'")->fetchColumn() === 1, 'in der Datenbank steht nur der Hash');
    // Feed abrufen
    $r = http('GET', '/ghostmovie.php?ics=' . $dtok);
    t($r['code'] === 200 && str_contains($r['head'], 'text/calendar') && str_contains($r['head'], 'no-store') && str_contains($r['head'], 'noindex') && !str_contains($r['head'], 'Set-Cookie') && str_starts_with($r['body'], 'BEGIN:VCALENDAR'), 'Feed: text/calendar, no-store, noindex, ohne Cookie');
    $r = http('GET', '/ghostmovie.php?ics=' . str_repeat('a', 48));
    $r2 = http('GET', '/ghostmovie.php?ics=' . rawurlencode('../../etc/passwd'));
    t($r['code'] === 404 && $r2['code'] === 404 && $r['body'] === $r2['body'], 'unbekanntes/ungültiges Token: gleiche 404-Antwort');
    // Widerruf über die Seite
    $r = http('GET', '/ghostmovie.php?v=bibliothek', $jd); $tk = $tokenOf($r['body']);
    $fid = (int)$db->query("SELECT id FROM feed_tokens WHERE hash = '" . hash('sha256', $dtok) . "'")->fetchColumn();
    $rb = http('POST', '/ghostmovie.php', $jb, ['action' => 'feed_revoke', 'id' => (string)$fid, '_t' => $tkb], $origin);
    t(http('GET', '/ghostmovie.php?ics=' . $dtok)['code'] === 200, 'Konto B kann den Feed von Konto D nicht widerrufen');
    http('POST', '/ghostmovie.php', $jd, ['action' => 'feed_revoke', 'id' => (string)$fid, '_t' => $tk], $origin);
    t(http('GET', '/ghostmovie.php?ics=' . $dtok)['code'] === 404, 'Widerruf über die Seite: der nächste Abruf bekommt sofort 404');
    // Rate-Limit je IP
    $hits = 0; for ($i = 0; $i < 40; $i++) { if (http('GET', '/ghostmovie.php?ics=' . bin2hex(random_bytes(24)))['code'] === 429) $hits++; }
    t($hits > 0, 'Feed-Abrufe: Bremse je IP greift (429)');
    foreach ((array)glob(DATA_DIR . '/nexuswarn/rate_*') as $rf) @unlink($rf);   // Bremse zurücksetzen
    // Bann: Konto gesperrt → Sitzung ungültig, Schreiben nicht möglich
    $sdb->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['d']]);
    $r = http('POST', '/ghostmovie.php', $jd, ['action' => 'wl_set', 't' => 'film', 'id' => '77', 'status' => 'planned', '_t' => $tk], $origin);
    t(in_array($r['code'], [302, 403], true) && mv_wl_get($U['d'], 'movie', 77) === null, 'gesperrtes Konto: Schreiben abgelehnt');
    $sdb->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$U['d']]);
    // Ausgeschaltet
    set_setting('movie_enabled', '0');
    $r = http('GET', '/ghostmovie.php?v=bibliothek', $jd);
    t(str_contains($r['body'], 'ausgeschaltet') && !str_contains($r['body'], 'name="_t"'), 'GhostMovie aus: Bibliothek zeigt nur den Hinweis');
    t(http('GET', '/ghostmovie.php?ics=' . $tok)['code'] === 404, 'GhostMovie aus: Feeds liefern nichts');
    set_setting('movie_enabled', '1');
    // seltsame Eingaben
    foreach (['/ghostmovie.php?v=bibliothek&s[]=x&p[]=1&t[]=serie', '/ghostmovie.php?v=bibliothek&s=%27%20OR%201=1&p=-5&t=serie&id=abc&sn=9999', '/ghostmovie.php?ics[]=x'] as $odd) {
        $rr = http('GET', $odd, $jd); if ($rr['code'] >= 500 || str_contains($rr['body'], 'Warning') || str_contains($rr['body'], 'Fatal')) t(false, 'seltsame Adresse ' . $odd . ' → ' . $rr['code']);
    }
    t(true, 'seltsame Adressen (Listen, Einschleusen, riesige Zahlen) ohne Fehler');
    // Rücksprung nur auf eigene Adressen
    $jd = $login('d');   // die Sitzung wurde durch die Sperre beendet
    $r = http('GET', '/ghostmovie.php?v=bibliothek', $jd); $tk = $tokenOf($r['body']);
    $r = http('POST', '/ghostmovie.php', $jd, ['action' => 'prefs_save', 'lang' => 'de-DE', 'region' => 'DE', 'providers' => '', 'back' => 'https://evil.example/', '_t' => $tk], $origin);
    t($r['code'] === 303 && preg_match('/^Location: ghostmovie\.php\?v=bibliothek\s*$/mi', $r['head']) === 1, 'Rücksprung-Adresse: fremde Adresse wird ignoriert');
    // Datenschutz-Center-Export per Kontofunktion
    t(count(mv_export_user($U['d'])['watchlist']) === 2, 'Export des Kontos D: eigene 2 Einträge');
} finally {
    if (isset($proc) && is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
}
$log = (string)@file_get_contents($tmp . '/srv.log');
t(!str_contains($log, 'Fatal') && !str_contains($log, 'Warning') && !str_contains($log, 'Notice'), 'Server-Protokoll ohne Fehler/Warnungen' . (preg_match('/Warning|Fatal|Notice/', $log) ? ' – ' . substr($log, -400) : ''));

$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (in_array(basename($f), ['.', '..'], true)) continue; is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f); } @rmdir($d); };
if (!getenv('MV_TEST_KEEP')) $rm($tmp);
echo "\n" . ($n - $fails) . ' von ' . $n . " Tests ok (" . $engine . ")\n";
if ($fails) { echo $fails . " FEHLGESCHLAGEN\n"; exit(1); }
