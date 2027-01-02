<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für den 🎮 GhostGames (gamehub.php, inc/modules/gamehub*.php, tools/gamehub-import.php, Admin → GhostGames) – NUR mit Attrappen:
 * Wikidata, Feeds und GamerPower werden über $GLOBALS['__net_http'] ersetzt (nie ein echter Abruf), Konten sind Testkonten im Wegwerf-Ordner.
 *   php tools/tests/gamehub_test.php            (SQLite)
 *   php my.php tools/tests/gamehub_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1) für die Seite gamehub.php.
 * Geprüft: Import (Upsert, idempotent, nur Geändertes, Löschmarkierung, Fehler/429, Bereinigung unsicherer Werte), Suche/Filter/Seiten/Einschleusen von SQL,
 * Geschwindigkeit mit 180 000 Zeilen (SQLite), News-Parser (Fixtures, XXE, Entity-Bombe, Skripte, falsche Links), Titel-Zuordnung, Feed-Abruf, GamerPower (Cache,
 * Filter), Cheats (Regeln, Links, Rate-Limit, Moderation, Rechte, Melden, Abstimmen, Panik/Wartung), Merkliste, Seite über HTTP (CSRF, Escaping, Raster, keine externen Bilder), Admin.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngh-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/modules/gamehub_data.php';
require_once $root . '/inc/modules/gamehub_cheats_io.php';
require_once $root . '/inc/modules/gamehub_emu.php';
require_once $root . '/inc/admin/gamehub_tab.php';
$GLOBALS['__gh_nosleep'] = true;

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $needle = '', string $cls = InvalidArgumentException::class): bool { try { $f(); return false; } catch (Throwable $e) { return $e instanceof $cls && ($needle === '' || mb_stripos($e->getMessage(), $needle) !== false); } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = gh_db();
$sdb = site_db();
$tag = bin2hex(random_bytes(3));
$NOW = (int)strtotime('2026-12-12 12:00:00');
foreach (['gh_steam_covers' => '0', 'gh_gog_covers' => '0', 'gh_commons_covers' => '0', 'gh_giveaways' => '1', 'gh_feeds' => '', 'gh_feed_state' => '', 'gh_import_req' => '', 'discord_nsfw_off' => '0', 'maintenance' => '0', 'maintenance_from' => '', 'maintenance_until' => ''] as $k => $v) set_setting($k, $v);

// ---------- Registrierung ----------
t(isset(PERMISSIONS['gamehub.moderate']) && isset(ROLE_PERM_TITLES['gamehub.moderate']) && in_array('gamehub.moderate', role_permissions(1, true), true), 'Recht gamehub.moderate (mit Kurztitel); Administratoren haben es (' . $engine . ')');
t(!preg_match('/18|nsfw|🔞/i', PERMISSIONS['gamehub.moderate'][0]), 'Recht hat nichts mit 18+ zu tun');
t(isset(DB_MODULES['gamehub']) && DB_MODULES['gamehub']['prefix'] === 'gh_' && DB_MODULE_FILES['gamehub'] === '/modules/gamehub.php', 'Datenbank-Modul „gamehub“ (Präfix gh_) registriert');
t(isset(PAGE_DEFAULTS['gamehub.php']) && PAGE_DEFAULTS['gamehub.php'][4] === 'public' && PAGE_DEFAULTS['gamehub.php'][3] === 'Community', 'Seitenregister: gamehub.php öffentlich');
$grp = array_merge(...array_map(fn($g) => $g[3], array_values(SITENAV_GROUPS)));
t(in_array('gamehub.php', $grp, true) && isset(SITENAV_SHORT['gamehub.php']) && !in_array('gamehub.php', array_column(SITENAV_MAIN, 0), true), 'Menü: Eintrag „GhostGames“ in „Apps & Spiele“');
t(isset(GH_ADMIN_TABS['gamehub']) && strpos((string)file_get_contents($root . '/admin.php'), 'admin_gh_view()') !== false && strpos((string)file_get_contents($root . '/admin.php'), 'GH_ADMIN_ACTIONS') !== false, 'Admin-Reiter „GhostGames“ eingebunden');
t(strpos(GH_UA, '@') === false && strpos(GH_UA, 'GhostNodeGameHub/1.0') === 0, 'User-Agent ohne E-Mail-Adresse');
$tables = db_tables($db);
t(count(array_intersect(['games', 'terms', 'game_terms', 'imports', 'news', 'news_games', 'cheats', 'cheat_votes', 'cheat_reports', 'watch'], $tables)) === 10, 'alle 10 Tabellen angelegt (' . $engine . ')');
t(!preg_match('/\b(nsfw|adult|18)/i', implode(' ', $tables)), 'keine 18+-Tabellen oder -Flags');
t(in_array('gamehub.php', SUPPORT_PAGES, true), 'Unterstützen-Fußzeile erlaubt (öffentliche Inhaltsseite)');

// ---------- Attrappe für Wikidata, Feeds, GamerPower ----------
$fx = $root . '/tools/tests/fixtures/gamehub';
$NET = ['fixtures' => $fx, 'real' => false, 'calls' => [], 'fail_main' => false, 'rate429' => 0, 'feeds' => [], 'gp' => (string)file_get_contents($fx . '/gamerpower.json'), 'gp_code' => 200, 'bytes' => []];
$ymd = fn(int $days) => date('Y-m-d', $NOW + $days * 86400) . 'T00:00:00Z';
$WD = ['games' => [
    1 => ['mod' => 1000, 'de' => 'The Legend of Zelda: Breath of the Wild', 'en' => 'The Legend of Zelda: Breath of the Wild', 'date' => '2017-03-03T00:00:00Z', 'site' => 'https://www.zelda.com/breath-of-the-wild/', 'img' => 'http://commons.wikimedia.org/wiki/Special:FilePath/Zelda%20BOTW%20cover.jpg'],
    2 => ['mod' => 1000, 'de' => 'Portal 2', 'en' => 'Portal 2', 'date' => '2011-04-18T00:00:00Z', 'steam' => '620', 'gog' => 'portal_2', 'pcgw' => 'Portal_2'],
    3 => ['mod' => 1000, 'de' => 'Die Siedler', 'en' => 'The Settlers', 'date' => '1993-01-01T00:00:00Z'],
    4 => ['mod' => 1000, 'de' => '', 'en' => 'Counter-Strike 2', 'date' => '2023-09-27T00:00:00Z', 'steam' => '730'],
    5 => ['mod' => 1000, 'de' => 'Starfall Odyssey', 'en' => 'Starfall Odyssey', 'date' => $ymd(8)],
    6 => ['mod' => 1000, 'de' => 'Lunar Harvest Tales', 'en' => 'Lunar Harvest Tales', 'date' => $ymd(-10)],
    7 => ['mod' => 1000, 'de' => 'Distant Horizon Saga', 'en' => 'Distant Horizon Saga', 'date' => $ymd(200)],
    8 => ['mod' => 1000, 'de' => 'Ärger im Paradies', 'en' => 'Trouble in Paradise', 'date' => '2015-05-05T00:00:00Z'],
    9 => ['mod' => 1000, 'de' => 'Hollow Knight: Silksong', 'en' => 'Hollow Knight: Silksong', 'date' => '2025-09-04T00:00:00Z'],
    10 => ['mod' => 1000, 'de' => 'Shadow Warrior Chronicles', 'en' => 'Shadow Warrior Chronicles', 'date' => '2010-01-05T00:00:00Z'],
    11 => ['mod' => 1000, 'de' => 'Shadow Warrior Chronicles', 'en' => 'Shadow Warrior Chronicles', 'date' => '2012-02-06T00:00:00Z'],
    12 => ['mod' => 1000, 'de' => 'Doom', 'en' => 'Doom', 'date' => '2016-05-13T00:00:00Z'],
    13 => ['mod' => 1000, 'de' => '', 'en' => ''],   // ohne Namen → wird nicht übernommen
    15 => ['mod' => 1000, 'de' => 'Adult Test Game', 'en' => 'Adult Test Game', 'date' => '2019-01-02T00:00:00Z'],
    16 => ['mod' => 1000, 'de' => '', 'en' => 'Hidden Hentai Title', 'date' => '2019-01-03T00:00:00Z'],
    17 => ['mod' => 1000, 'de' => 'Erotik Beispiel', 'en' => '', 'date' => '2019-01-04T00:00:00Z'],
    14 => ['mod' => 1000, 'de' => 'Unsichere Werte', 'en' => 'Unsafe Values', 'steam' => 'abc', 'site' => 'javascript:alert(1)', 'gog' => '../etc', 'pcgw' => 'Mit Leerzeichen', 'img' => '../../etc/passwd.png', 'date' => '1850-05-05T00:00:00Z'],
], 'rel' => [
    1 => ['platform' => [19610114, 15618653], 'genre' => [501], 'developer' => [601], 'publisher' => [601], 'mode' => [208850], 'usk' => [701]],
    2 => ['platform' => [1406], 'genre' => [502], 'developer' => [602], 'publisher' => [602], 'mode' => [208850, 6895044]],
    3 => ['platform' => [1406], 'genre' => [503], 'mode' => [208850]],
    4 => ['platform' => [1406], 'genre' => [504], 'developer' => [602], 'mode' => [6895044]],
    5 => ['platform' => [1406, 19610114], 'genre' => [501], 'mode' => [208850]],
    9 => ['platform' => [1406], 'genre' => [501]],
    15 => ['platform' => [1406], 'genre' => [3362070, 501], 'mode' => [208850]],
    16 => ['platform' => [1406], 'genre' => [506]],
    17 => ['platform' => [1406], 'genre' => [507]],
], 'labels' => [
    3362070 => ['de' => 'Videospiele für Erwachsene', 'en' => 'adult video game'], 506 => ['en' => 'hentai game'], 507 => ['de' => 'Erotikspiel'],
    1406 => ['de' => 'Microsoft Windows', 'en' => 'Microsoft Windows'], 19610114 => ['en' => 'Nintendo Switch'], 15618653 => ['de' => 'Wii U', 'en' => 'Wii U'],
    501 => ['de' => 'Action-Adventure', 'en' => 'action-adventure game'], 502 => ['de' => 'Puzzlespiel', 'en' => 'puzzle video game'], 503 => ['de' => 'Strategiespiel', 'en' => 'strategy video game'], 504 => ['en' => 'first-person shooter'],
    601 => ['de' => 'Nintendo', 'en' => 'Nintendo'], 602 => ['de' => 'Valve', 'en' => 'Valve Corporation'],
    208850 => ['de' => 'Einzelspieler-Videospiel', 'en' => 'single-player video game'], 6895044 => ['de' => 'Mehrspieler-Videospiel', 'en' => 'multiplayer video game'], 701 => ['en' => 'USK 12'],
]];
$WD0 = $WD;
$sparql = function (array $rows) { return json_encode(['head' => ['vars' => []], 'results' => ['bindings' => $rows]]); };
$lit = fn(string $v, string $lang = '') => $lang !== '' ? ['type' => 'literal', 'xml:lang' => $lang, 'value' => $v] : ['type' => 'literal', 'value' => $v];
$uri = fn(int $q) => ['type' => 'uri', 'value' => 'http://www.wikidata.org/entity/Q' . $q];
$GLOBALS['__net_resolve'] = fn($h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = function ($method, $url, $ip, $headers, $body) use (&$NET, &$WD, $sparql, $lit, $uri) {
    $NET['calls'][] = [$method, $url, $body];
    $host = (string)parse_url($url, PHP_URL_HOST);
    $ok = fn(string $b, string $ct = 'application/json') => ['code' => 200, 'headers' => ['content-type' => $ct], 'body' => $b, 'error' => ''];
    if ($host === 'query.wikidata.org') {
        parse_str((string)$body, $p); $q = (string)($p['query'] ?? '');
        if (!empty($NET['real'])) {   // echte, gekürzte Antworten von Wikidata (tools/tests/fixtures/gamehub/wikidata-*.json)
            $kind = strpos($q, 'schema:dateModified') !== false ? 'enum' : (strpos($q, 'GROUP BY ?g') !== false ? 'main' : (strpos($q, 'BIND("platform"') !== false ? 'rel' : (strpos($q, 'rdfs:label ?l') !== false ? 'labels' : '')));
            $f = $NET['fixtures'] . '/wikidata-' . $kind . '.json';
            return $kind !== '' && is_file($f) ? $ok((string)file_get_contents($f)) : ['code' => 400, 'headers' => [], 'body' => '', 'error' => ''];
        }
        if (!empty($NET['fail_all'])) return ['code' => 503, 'headers' => [], 'body' => 'down', 'error' => ''];
        if ($NET['rate429'] > 0) { $NET['rate429']--; return ['code' => 429, 'headers' => ['retry-after' => '3'], 'body' => 'slow down', 'error' => '']; }
        preg_match_all('/wd:Q(\d+)/', $q, $m); $ids = array_map('intval', $m[1]);
        if (strpos($q, 'schema:dateModified') !== false) {
            preg_match('/LIMIT (\d+) OFFSET (\d+)/', $q, $lo);
            $all = array_keys($WD['games']); sort($all, SORT_STRING);
            $rows = [];
            foreach (array_slice($all, (int)$lo[2], (int)$lo[1]) as $id) $rows[] = ['g' => $uri($id), 'm' => $lit(gmdate('Y-m-d\TH:i:s\Z', (int)$WD['games'][$id]['mod']))];
            return $ok($sparql($rows));
        }
        if (strpos($q, 'GROUP BY ?g') !== false) {
            if ($NET['fail_main']) return ['code' => 500, 'headers' => [], 'body' => 'boom', 'error' => ''];
            $rows = [];
            foreach ($ids as $id) { $g = $WD['games'][$id] ?? null; if (!$g) continue; $r = ['g' => $uri($id)];
                if (($g['de'] ?? '') !== '') $r['de'] = $lit($g['de'], 'de'); if (($g['en'] ?? '') !== '') $r['en'] = $lit($g['en'], 'en');
                foreach (['date', 'steam', 'gog', 'pcgw', 'site', 'img'] as $k) if (($g[$k] ?? '') !== '') $r[$k] = $lit($g[$k]);
                $rows[] = $r; }
            return $ok($sparql($rows));
        }
        if (strpos($q, 'BIND("platform" AS ?r)') !== false) {
            $rows = [];
            foreach ($ids as $id) foreach ($WD['rel'][$id] ?? [] as $role => $ts) foreach ($ts as $t) $rows[] = ['g' => $uri($id), 'r' => $lit($role), 'v' => $uri($t)];
            return $ok($sparql($rows));
        }
        if (strpos($q, 'rdfs:label ?l') !== false) {
            $rows = [];
            foreach ($ids as $id) foreach ($WD['labels'][$id] ?? [] as $lang => $v) $rows[] = ['t' => $uri($id), 'l' => $lit($v, $lang)];
            return $ok($sparql($rows));
        }
        return ['code' => 400, 'headers' => [], 'body' => 'unbekannte Abfrage', 'error' => ''];
    }
    if ($host === 'www.gamerpower.com' && $NET['gp_code'] === 302) return ['code' => 302, 'headers' => ['location' => 'https://evil.example/x'], 'body' => '', 'error' => ''];
    if ($host === 'www.gamerpower.com') return $NET['gp_code'] === 200 ? $ok($NET['gp']) : ['code' => $NET['gp_code'], 'headers' => [], 'body' => '', 'error' => ''];
    if (isset($NET['feeds'][$url])) { $f = $NET['feeds'][$url]; return is_array($f) ? $f + ['headers' => [], 'body' => '', 'error' => ''] : $ok((string)$f, 'application/rss+xml'); }
    return ['code' => 404, 'headers' => [], 'body' => '', 'error' => ''];
};
$wdCalls = function () use (&$NET) { return count(array_filter($NET['calls'], fn($c) => parse_url($c[1], PHP_URL_HOST) === 'query.wikidata.org')); };

// ---------- Hilfen: Normalisierung, Datum ----------
t(gh_norm('Ärger im Paradies: Teil II!') === 'arger im paradies teil ii' && gh_norm('Pokémon  Schwert & Schild') === 'pokemon schwert schild' && gh_norm('Straße') === 'strasse', 'gh_norm: klein, ohne Akzente/Sonderzeichen, ß → ss');
t(gh_norm('ゼルダの伝説') === 'ゼルダの伝説', 'gh_norm: andere Schriften bleiben erhalten');
t(gh_parse_date('2017-03-03T00:00:00Z') === [20170303, 11, 2017] && gh_parse_date('1993-01-01T00:00:00Z') === [19930101, 9, 1993] && gh_parse_date('1850-05-05T00:00:00Z') === [0, 0, 0] && gh_parse_date('quatsch') === [0, 0, 0], 'gh_parse_date: Tag/Jahr-Genauigkeit, unplausibel → 0');
t(gh_qid_parse('Q12345') === 12345 && gh_qid_parse('12345') === 0 && gh_qid_parse('Q0') === 0 && gh_qid_parse("Q1'; DROP") === 0 && gh_qid_parse('Q99999999999999') === 0, 'gh_qid_parse: nur Q + Zahl');

// ---------- Import ----------
$r = gh_import_run(['pause' => 0]);
t($r['status'] === 'ok' && $r['games'] === 13 && $r['failed'] === 0, 'Import: ok, 13 Spiele geschrieben (Eintrag ohne Namen übersprungen) – ' . $r['note']);
t((int)$db->query('SELECT COUNT(*) FROM games WHERE deleted = 0')->fetchColumn() === 13 && (int)$db->query('SELECT COUNT(*) FROM games WHERE qid = 13 AND deleted = 2 AND title = \'\'')->fetchColumn() === 1 && gh_game(13) === null, 'Spiele in der Datenbank; Q13 (ohne Namen) nur als unsichtbarer Platzhalter (deleted = 2)');
$g1 = gh_game(1); $g2 = gh_game(2);
t($g1 && $g1['title'] === 'The Legend of Zelda: Breath of the Wild' && (int)$g1['rel_date'] === 20170303 && (int)$g1['rel_prec'] === 11 && (int)$g1['rel_year'] === 2017 && (int)$g1['solo'] === 1 && (int)$g1['multi'] === 0, 'Q1: Titel, Datum (Tag), Einzelspieler-Kennzeichen');
t($g2 && (int)$g2['solo'] === 1 && (int)$g2['multi'] === 1 && $g2['steam_id'] === '620' && $g2['gog_id'] === 'portal_2' && $g2['pcgw_id'] === 'Portal_2', 'Q2: Einzel- UND Mehrspieler, Steam/GOG/PCGW-Kennungen');
$g4 = gh_game(4);
t($g4 && $g4['title'] === 'Counter-Strike 2' && gh_multi_only($g4), 'Q4: nur englischer Name → Titel; nur Mehrspieler erkannt');
t(gh_game(3)['title'] === 'Die Siedler' && gh_game(3)['title_en'] === 'The Settlers' && (int)gh_game(3)['rel_prec'] === 9 && gh_date_label(gh_game(3)) === '1993', 'Q3: deutscher Titel zuerst, englischer gespeichert; Jahr-Genauigkeit');
t($g1['terms']['platform'] === [15618653 => 'Wii U', 19610114 => 'Nintendo Switch'] && $g1['terms']['genre'][501] === 'Action-Adventure' && $g1['terms']['developer'][601] === 'Nintendo' && $g1['terms']['usk'][701] === 'USK 12', 'Begriffe: Plattformen/Genre/Entwickler/USK mit deutschem Namen, sonst englisch');
$g14 = gh_game(14);
t($g14 && $g14['steam_id'] === '' && $g14['website'] === '' && $g14['gog_id'] === '' && $g14['pcgw_id'] === '' && (int)$g14['rel_date'] === 0, 'Q14: unsichere Werte (Steam „abc“, javascript:-Adresse, GOG „../etc“, PCGW mit Leerzeichen, Jahr 1850) werden verworfen');
$g1i = gh_game(1);
t($g1i && $g1i['img_wd'] === 'Zelda BOTW cover.jpg' && $g14['img_wd'] === '' && $g2['img_wd'] === '', 'Import: Wikidata-Bild (P18/P154) als Commons-Dateiname gespeichert (aus der Special:FilePath-Adresse), unsichere Namen (../) verworfen');
t(gh_wd_commons_file('http://commons.wikimedia.org/wiki/Special:FilePath/A%20b%28c%29.PNG') === 'A b(c).PNG' && gh_wd_commons_file('x.exe') === '' && gh_wd_commons_file('a/b.png') === '' && gh_wd_commons_file('a#b.png') === '' && gh_wd_commons_file('') === '', 'gh_wd_commons_file: nur sichere Bilddateinamen');
t(in_array('img_wd', db_columns($db, 'games'), true) && (int)$db->query('PRAGMA user_version')->fetchColumn() === 3, 'Schema: Spalte games.img_wd (Version 3, additiv) (' . $engine . ')');
t(gh_norm('Ärger im Paradies') === $db->query('SELECT n_de FROM games WHERE qid = 8')->fetchColumn() && strpos((string)$db->query('SELECT norm FROM games WHERE qid = 8')->fetchColumn(), 'trouble in paradise') !== false, 'Suchform (norm, n_de) gespeichert, beide Sprachen durchsuchbar');
// 18+: der GhostGames zeigt keine 18+-Spiele (Genre „adult video game“ u. Ä.) – nur unsichtbare Platzhalter
t((int)$db->query('SELECT COUNT(*) FROM games WHERE qid IN (15, 16, 17) AND deleted = 2')->fetchColumn() === 3 && gh_game(15) === null && gh_game(16) === null && gh_game(17) === null && gh_search(['q' => 'adult test'])['total'] === 0 && gh_search(['q' => 'hentai'])['total'] === 0 && gh_search(['q' => 'erotik'])['total'] === 0
    && (int)$db->query('SELECT COUNT(*) FROM game_terms WHERE game IN (15, 16, 17)')->fetchColumn() === 0 && gh_news_title_games('Adult Test Game kommt bald') === [], '18+-Spiele (Wikidata-Genre „adult video game“, „hentai game“, „Erotikspiel“) werden nie angezeigt, gesucht oder zugeordnet');
t(gh_adult_genre([501], [501 => ['en' => 'action-adventure game']]) === false && gh_adult_genre([1], [1 => ['en' => 'young adult fiction game']]) === true && gh_adult_genre([GH_ADULT_GENRE_IDS[0]], []) === true && gh_adult_genre([2], [2 => ['de' => 'Rollenspiel']]) === false, 'gh_adult_genre: Nummer und Name, normale Genres bleiben');
$imp = $db->query('SELECT * FROM imports ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
t($imp && $imp['status'] === 'ok' && (int)$imp['finished'] > 0 && (int)$imp['n_games'] === 13, 'Import-Protokoll (imports): ok, Zeit, Anzahl');
// zweiter Lauf: nichts geändert → keine Detail-Abfragen, nichts doppelt
$before = $wdCalls();
$r = gh_import_run(['pause' => 0]);
t($r['status'] === 'ok' && $r['games'] === 0 && $wdCalls() - $before === 1 && (int)$db->query('SELECT COUNT(*) FROM games WHERE deleted = 0')->fetchColumn() === 13, 'zweiter Lauf: nur die ID-Liste abgefragt, nichts neu geladen, nichts doppelt (idempotent)');
t((int)$db->query('SELECT COUNT(*) FROM game_terms WHERE game = 1')->fetchColumn() === 7, 'Verknüpfungen unverändert (7 für Q1)');
// geänderter Eintrag
$WD['games'][2]['mod'] = 2000; $WD['games'][2]['de'] = 'Portal 2 (Neu)'; $WD['rel'][2]['platform'] = [1406, 19610114];
$r = gh_import_run(['pause' => 0]);
t($r['games'] === 1 && gh_game(2)['title'] === 'Portal 2 (Neu)' && count(gh_game(2)['terms']['platform']) === 2, 'geänderter Eintrag wird neu geladen (Upsert), Plattformen ersetzt');
// force
$r = gh_import_run(['pause' => 0, 'force' => true]);
t($r['games'] === 13 && (int)$db->query('SELECT COUNT(*) FROM games')->fetchColumn() === 17, '--force lädt alles neu, ohne Duplikate');
// Probelauf
$r = gh_import_run(['pause' => 0, 'limit' => 3]);
t($r['status'] === 'ok' && (int)$db->query('SELECT COUNT(*) FROM games WHERE deleted = 1')->fetchColumn() === 0, 'Probelauf (limit): markiert nichts als entfernt');
// Löschmarkierung (nicht hart löschen)
unset($WD['games'][12]);
$r = gh_import_run(['pause' => 0]);
$row = $db->query('SELECT deleted, title FROM games WHERE qid = 12')->fetch(PDO::FETCH_ASSOC);
t($r['status'] === 'ok' && $row && (int)$row['deleted'] === 1 && $row['title'] === 'Doom' && gh_game(12) === null && (int)$db->query('SELECT COUNT(*) FROM games WHERE deleted = 1')->fetchColumn() === 1, 'bei Wikidata verschwundenes Spiel: nur als „deleted“ markiert (Zeile bleibt), in der Suche/Detailseite weg');
$WD['games'][12] = $WD0['games'][12];
$r = gh_import_run(['pause' => 0]);
t($r['status'] === 'ok' && (int)$db->query('SELECT deleted FROM games WHERE qid = 12')->fetchColumn() === 0 && gh_game(12) !== null, 'taucht es wieder auf, ist es wieder da');
// Fehler: ein Block schlägt fehl → partial, nichts wird als entfernt markiert
unset($WD['games'][10]); $WD['games'][2]['mod'] = 3000; $NET['fail_main'] = true;
$r = gh_import_run(['pause' => 0]);
t($r['status'] === 'partial' && $r['failed'] === 1 && (int)$db->query('SELECT deleted FROM games WHERE qid = 10')->fetchColumn() === 0 && gh_game(2)['title'] === 'Portal 2 (Neu)', 'Blockfehler (HTTP 500): Lauf „partial“, bisherige Daten bleiben, nichts als entfernt markiert');
t(strpos((string)$db->query('SELECT note FROM imports ORDER BY id DESC LIMIT 1')->fetchColumn(), 'fehlgeschlagen') !== false, 'Fehler steht im Import-Protokoll');
$NET['fail_main'] = false;
$r = gh_import_run(['pause' => 0]);
t($r['status'] === 'ok' && (int)$db->query('SELECT deleted FROM games WHERE qid = 10')->fetchColumn() === 1, 'nächster Lauf holt es nach und markiert das fehlende Spiel');
$WD['games'][10] = $WD0['games'][10];
gh_import_run(['pause' => 0]);
// 429 → Wiederholung
$NET['rate429'] = 2; $WD['games'][3]['mod'] = 4000; $c0 = $wdCalls();
$r = gh_import_run(['pause' => 0]);
t($r['status'] === 'ok' && $wdCalls() - $c0 >= 5 && $NET['rate429'] === 0, 'HTTP 429: Wiederholung (Retry-After beachtet), Import gelingt trotzdem');
// Wikidata ganz weg
$NET['fail_all'] = true; $c0 = $wdCalls();
$r = gh_import_run(['pause' => 0]);
t($r['status'] === 'error' && $wdCalls() - $c0 === 4 && (int)$db->query('SELECT COUNT(*) FROM games WHERE deleted = 0')->fetchColumn() === 13 && (string)$db->query('SELECT status FROM imports ORDER BY id DESC LIMIT 1')->fetchColumn() === 'error', 'Wikidata nicht erreichbar: 4 Versuche, Status „error“, Bestand unverändert');
$NET['fail_all'] = false;
// auffällig kleine Liste → keine Löschmarkierung
$ins = $db->prepare("INSERT INTO games (qid, title, norm, n_de, n_en, deleted, seen) VALUES (?, ?, ?, ?, ?, 0, 1)");
$db->beginTransaction(); for ($i = 0; $i < 1500; $i++) $ins->execute([900000000 + $i, 'Filler ' . $i, 'filler ' . $i, '', 'filler ' . $i]); $db->commit();
$r = gh_import_run(['pause' => 0]);
t($r['status'] === 'partial' && strpos($r['note'], 'übersprungen') !== false && (int)$db->query('SELECT COUNT(*) FROM games WHERE deleted = 1')->fetchColumn() === 0, 'Liste auffällig kleiner als der Bestand: Löschmarkierung übersprungen (Schutz vor leerer Antwort)');
$db->exec('DELETE FROM games WHERE qid >= 900000000');
// Sperre
$lk = gh_lock('import'); $r = gh_import_run(['pause' => 0]);
t($lk && $r['status'] === 'error' && strpos($r['note'], 'läuft schon') !== false && gh_import_running(), 'zweiter paralleler Import wird abgewiesen (Sperre)');
@flock($lk, LOCK_UN); fclose($lk);
t(!gh_import_running(), 'Sperre ist wieder frei');
t(gh_mode_flags([777], [777 => ['en' => 'co-op video game']]) === [0, 1] && gh_mode_flags([778], [778 => ['de' => 'Einzelspieler-Spiel']]) === [1, 0] && gh_mode_flags([GH_Q_SOLO, GH_Q_MULTI], []) === [1, 1] && gh_mode_flags([], []) === [0, 0] && gh_mode_flags([1, 2, 3, 4], [1 => ['en' => 'two-player video game'], 2 => ['de' => 'Koop-Modus'], 3 => ['en' => 'hotseat'], 4 => ['en' => 'online game']]) === [0, 1] && gh_mode_flags([5], [5 => ['en' => 'player versus player']]) === [0, 1], 'Spielmodus: Wikidata-Nummern und Namen → Einzel-/Mehrspieler');
$q = (string)$NET['calls'][0][2];
t(strpos($q, 'format=json') !== false && strpos(urldecode($q), 'wdt:P31 wd:Q7889') !== false, 'Abfrage per POST an den SPARQL-Endpunkt (Spiele = Instanz von Videospiel)');

// ---------- Suche & Filter ----------
$ids = fn(array $res) => array_map('intval', array_column($res['rows'], 'qid'));
$sorted = function (array $a) { sort($a); return $a; };
t($ids(gh_search(['q' => 'zelda'])) === [1], 'Suche: „zelda“ → Q1');
t($ids(gh_search(['q' => 'Wild  BREATH'])) === [1], 'Suche: mehrere Wörter, beliebige Reihenfolge, Groß/Klein egal');
t($ids(gh_search(['q' => 'Ärger'])) === [8] && $ids(gh_search(['q' => 'arger'])) === [8] && $ids(gh_search(['q' => 'trouble paradise'])) === [8], 'Suche: ohne Akzente (Ärger = arger), deutscher und englischer Titel');
t(gh_search(['q' => 'portal'])['rows'][0]['qid'] == 2 && gh_search(['q' => 'settlers'])['rows'][0]['qid'] == 3, 'Suche: Titel der anderen Sprache (settlers → Die Siedler)');
t($sorted($ids(gh_search(['platform' => 19610114]))) === [1, 2, 5], 'Filter Plattform (Nintendo Switch) → Q1, Q2, Q5');
t($sorted($ids(gh_search(['genre' => 501]))) === [1, 5, 9] && $sorted($ids(gh_search(['genre' => 501, 'platform' => 1406]))) === [5, 9], 'Filter Genre, Genre + Plattform');
t($ids(gh_search(['year' => 2011])) === [2] && $ids(gh_search(['year' => 1993])) === [3], 'Filter Jahr');
t($sorted($ids(gh_search(['solo' => '1']))) === [1, 2, 3, 5] && $ids(gh_search(['solo' => '0'])) === [4], 'Filter Einzelspieler: ja → Q1,2,3,5 · nein (nur Mehrspieler) → Q4');
t($ids(gh_search(['q' => 'shadow warrior']))=== [10, 11] || $ids(gh_search(['q' => 'shadow warrior'])) === [11, 10], 'zwei Spiele mit gleichem Titel werden beide gefunden');
$new = gh_search(['sort' => 'new']); $az = gh_search(['sort' => 'az']); $old = gh_search(['sort' => 'old']);
t($new['rows'][0]['qid'] == 7 && $old['rows'][0]['qid'] == 3 && $az['rows'][0]['title'] === 'Ärger im Paradies' && $new['total'] === 13, 'Sortierung: neueste (Q7), älteste (Q3, Datum 0 am Ende), A–Z (Ä wie A, auf beiden Datenbanken gleich)');
// Einschleusen und Grenzen
foreach (["' OR 1=1 --", '"; DROP TABLE games; --', "zelda' UNION SELECT * FROM games --", '%', '_', '\\', '!!!'] as $bad) {
    try { $res = gh_search(['q' => $bad]); $ok = $res['total'] === 0; } catch (Throwable $e) { $ok = false; }
    if (!$ok) { t(false, 'SQL-Einschleusung/Sonderzeichen „' . $bad . '“ liefert 0 Treffer ohne Fehler'); }
}
t((int)$db->query('SELECT COUNT(*) FROM games')->fetchColumn() === 17 && in_array('games', db_tables($db), true), 'SQL-Einschleusung/Sonderzeichen: 0 Treffer, Tabelle unversehrt');
$fl = gh_filter(['q' => str_repeat('a', 500), 'platform' => '1 OR 1=1', 'genre' => 'x', 'year' => 'abc', 'solo' => "1' OR '1", 'sort' => 'DROP', 'page' => '-5']);
t(mb_strlen($fl['q']) === GH_MAX_Q && $fl['platform'] === 1 && $fl['genre'] === 0 && $fl['year'] === 0 && $fl['solo'] === '' && $fl['sort'] === 'rel' && $fl['page'] === 1, 'Eingaben begrenzt/bereinigt (Länge, Zahlen, Auswahl)');
t(gh_search(['q' => 'a b c d e f g h i j k l'])['total'] >= 0, 'höchstens 5 Suchwörter (kein Fehler bei vielen)');
// Seiten
$ins = $db->prepare("INSERT INTO games (qid, title, norm, n_de, n_en, rel_date, rel_prec, rel_year, deleted, seen) VALUES (?, ?, ?, '', ?, 0, 0, 0, 0, 1)");
$db->beginTransaction(); for ($i = 1; $i <= 60; $i++) { $nm = sprintf('Fuellspiel %03d', $i); $ins->execute([800000000 + $i, $nm, gh_norm($nm), gh_norm($nm)]); } $db->commit();
$p1 = gh_search(['q' => 'fuellspiel']); $p3 = gh_search(['q' => 'fuellspiel', 'page' => 3]); $p9 = gh_search(['q' => 'fuellspiel', 'page' => 99]);
t($p1['total'] === 60 && $p1['pages'] === 3 && count($p1['rows']) === GH_PAGE_SIZE && count($p3['rows']) === 12 && $p9['page'] === 3 && $p9['rows'] === $p3['rows'], 'Seitenwechsel: 60 Treffer → 3 Seiten (24/24/12), zu große Seite wird begrenzt');
t(count(array_unique(array_merge($ids($p1), $ids(gh_search(['q' => 'fuellspiel', 'page' => 2])), $ids($p3)))) === 60, 'Seiten überschneiden sich nicht');
$db->exec('DELETE FROM games WHERE qid >= 800000000');
// Auswahllisten und Kalender
@unlink(DATA_DIR . '/cache/gamehub_facets.json');
$fc = gh_facets(null, true);
$names = array_column($fc['platform'], 'name');
t(in_array('Nintendo Switch', $names, true) && in_array('Microsoft Windows', $names, true) && $fc['year_min'] === 1993 && $fc['year_max'] >= 2026 && count($fc['genre']) === 4, 'Auswahllisten: Plattformen/Genres nach Häufigkeit, Jahre');
$cal = gh_calendar(30, 60, $NOW);
t(array_column($cal['upcoming'], 'qid') == [5] && array_column($cal['recent'], 'qid') == [6], 'Kalender: nächste 60 Tage (Q5, nicht Q7 in 200 Tagen, nicht Q3 mit nur Jahr), letzte 30 Tage (Q6)');
$pf = gh_platforms_for([1, 5, 999]);
t(($pf[1] ?? []) === ['Wii U', 'Nintendo Switch'] || ($pf[1] ?? []) === ['Nintendo Switch', 'Wii U'], 'Plattformen je Spiel (für die Trefferliste)');
$ln = array_column(gh_links(gh_game(2)), 2);
t($ln === ['https://store.steampowered.com/app/620/', 'https://www.gog.com/game/portal_2', 'https://www.pcgamingwiki.com/wiki/Portal_2'], 'Links: Steam-Store, GOG, PCGamingWiki (nur als Link)');
t(array_column(gh_links(gh_game(1)), 2) === ['https://www.zelda.com/breath-of-the-wild/'] && gh_links(gh_game(14)) === [], 'Links: offizielle Webseite nur https; unsichere Werte → keine Links');
t(strpos((string)file_get_contents($root . '/inc/modules/gamehub.php'), 'pcgamingwiki.com/wiki/\' . rawurlencode') !== false && !preg_match('/pcgw[^;]*(file_get_contents|net_fetch|curl)/i', (string)file_get_contents($root . '/inc/modules/gamehub.php') . (string)file_get_contents($root . '/inc/modules/gamehub_data.php')), 'PCGamingWiki: nur Link – Inhalte werden nie abgerufen');
// Geschwindigkeit: 180 000 Zeilen (SQLite; bei MySQL 15 000, der Test-Server ist langsamer beim Einfügen)
$N = $engine === 'SQLite' ? 180000 : 15000;
$ins = $db->prepare("INSERT INTO games (qid, title, norm, n_de, n_en, rel_date, rel_prec, rel_year, steam_id, solo, multi, deleted, seen) VALUES (?, ?, ?, '', ?, ?, 11, ?, ?, ?, 0, 0, 1)");
$words = ['alpha', 'beta', 'gamma', 'delta', 'omega', 'nova', 'pixel', 'quest', 'saga', 'tales', 'legend', 'shadow', 'dragon', 'star', 'galaxy', 'forest', 'castle', 'racer', 'tycoon', 'arena'];
$t0 = microtime(true);
$db->beginTransaction();
for ($i = 1; $i <= $N; $i++) {
    $nm = ucfirst($words[$i % 20]) . ' ' . $words[($i * 7) % 20] . ' ' . $i; $y = 1990 + $i % 37;
    $ins->execute([700000000 + $i, $nm, gh_norm($nm), gh_norm($nm), $y * 10000 + 601, $y, $i % 5 === 0 ? (string)$i : '', $i % 3 === 0 ? 1 : 0]);
    if ($i % 20000 === 0) { $db->commit(); $db->beginTransaction(); }
}
$db->commit();
$ti = $db->prepare('INSERT OR IGNORE INTO game_terms (game, role, term) VALUES (?, ?, ?)');
$db->beginTransaction(); for ($i = 1; $i <= min($N, 60000); $i++) { $ti->execute([700000000 + $i, 'platform', 1406 + ($i % 3) * 100]); $ti->execute([700000000 + $i, 'genre', 501]); } $db->commit();
t(true, 'Testdaten: ' . $N . ' Spiele eingefügt (' . round(microtime(true) - $t0, 1) . ' s)');
$timed = function (callable $f) { $t = microtime(true); $r = $f(); return [$r, microtime(true) - $t]; };
foreach ([['q' => 'shadow dragon'], ['q' => 'legend'], ['q' => 'arena tycoon 123'], ['year' => 2005], ['platform' => 1406, 'genre' => 501], ['solo' => '1', 'sort' => 'new'], ['q' => 'nova', 'platform' => 1406, 'year' => 2010], ['sort' => 'az', 'page' => 100], []] as $f) {
    [$res, $sec] = $timed(fn() => gh_search($f));
    t($sec < 2.5 && $res['total'] >= 0, 'Suche mit ' . $N . ' Zeilen schnell genug: ' . ($f ? json_encode($f) : 'ohne Filter') . ' → ' . $res['total'] . ' Treffer in ' . round($sec * 1000) . ' ms');
}
[$tt, $sec] = $timed(fn() => gh_news_title_games('Neue Details zu Shadow Alpha 1234 aufgetaucht', $db));
t($sec < 1.0, 'Titel-Zuordnung (Index auf n_en/n_de) mit ' . $N . ' Zeilen: ' . round($sec * 1000) . ' ms');
$db->exec('DELETE FROM game_terms WHERE game >= 700000000'); $db->exec('DELETE FROM games WHERE qid >= 700000000');
@unlink(DATA_DIR . '/cache/gamehub_facets.json');

// ---------- News: Parser ----------
$pcg = gh_news_parse((string)file_get_contents($fx . '/pcgames.xml'), $NOW);
$gol = gh_news_parse((string)file_get_contents($fx . '/gol.xml'), $NOW);
$okItems = true;
foreach (array_merge($pcg, $gol) as $it) $okItems = $okItems && $it['title'] !== '' && mb_strlen($it['summary']) <= 300 && strpos($it['summary'], '<') === false && strpos($it['title'], '<') === false && preg_match('~^https://~', $it['url']) && $it['published'] > 0 && $it['published'] <= $NOW + 86400;
t(count($pcg) === 3 && count($gol) === 3 && $okItems, 'Feeds (echte Beispiele): 3 + 3 Einträge, nur Titel/Kurztext (≤ 300 Zeichen, ohne Tags)/Link/Datum');
t($gol[0]['title'] === 'Hollow Knight: Silksong - Sea of Sorrow is out now' && strpos($gol[0]['url'], 'https://www.gamingonlinux.com/') === 0 && $gol[0]['published'] === (int)strtotime('Fri, 11 Dec 2026 15:20:36 +0000'), 'RSS: CDATA-Titel, Link, Datum (pubDate)');
$rss = fn(string $items) => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><title>T</title>' . $items . '</channel></rss>';
$item = fn(string $title, string $link, string $desc = 'x', string $extra = '') => '<item><title>' . $title . '</title><link>' . $link . '</link><description>' . $desc . '</description>' . $extra . '</item>';
// XXE / Entity-Bombe / Skripte / Links
$xxe = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><rss version="2.0"><channel><item><title>&xxe;</title><link>https://example.org/a</link></item></channel></rss>';
t(throws(fn() => gh_news_parse($xxe, $NOW), 'Entity', GhError::class), 'XXE (externe Entity file:///etc/passwd): Feed wird abgelehnt');
$bomb = '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;"><!ENTITY lol3 "&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;">]><rss><channel><item><title>&lol3;</title><link>https://example.org/a</link></item></channel></rss>';
t(throws(fn() => gh_news_parse($bomb, $NOW), '', GhError::class), 'Entity-Bombe („Billion Laughs“): abgelehnt');
$dtd = '<?xml version="1.0"?><!DOCTYPE rss SYSTEM "http://127.0.0.1:9/evil.dtd"><rss version="2.0"><channel>' . $item('Mit DTD', 'https://example.org/dtd') . '</channel></rss>';
$tt = microtime(true); $pd = gh_news_parse($dtd, $NOW);
t(count($pd) === 1 && microtime(true) - $tt < 2, 'DOCTYPE mit externer DTD-Adresse: wird nicht nachgeladen (kein Netz), Feed bleibt lesbar');
$xxe2 = '<?xml version="1.0"?><!DOCTYPE r [<!ELEMENT r ANY>]><rss version="2.0"><channel><item><title>ok</title><link>https://example.org/b</link><description>root:x:0:0</description></item></channel></rss>';
t(count(gh_news_parse($xxe2, $NOW)) === 1, 'DOCTYPE ohne Entity: harmlos');
t(throws(fn() => gh_news_parse('kein xml <<<', $NOW), 'unlesbar', GhError::class) && throws(fn() => gh_news_parse('', $NOW), '', GhError::class), 'kaputtes/leeres XML: Fehler statt Absturz');
t(throws(fn() => gh_news_parse(str_repeat('<!-- x -->', 500000), $NOW), 'zu groß', GhError::class), 'zu großer Feed: abgelehnt');
$p = gh_news_parse($rss($item('Skript', 'https://example.org/s', '<![CDATA[<script>alert(1)</script><b>Hallo</b> &amp; <i>Welt</i><img src=x onerror=alert(2)>]]>')), $NOW);
t($p[0]['summary'] === 'Hallo & Welt' && strpos($p[0]['summary'], 'alert') === false, 'Kurztext: HTML und Skripte entfernt, Entitäten aufgelöst');
$p = gh_news_parse($rss($item('A', 'javascript:alert(1)') . $item('B', 'data:text/html,<b>x</b>') . $item('C', 'ftp://example.org/x') . $item('D', 'https://exa mple.org/x') . $item('E', 'https://example.org/ok') . $item('', 'https://example.org/leer')), $NOW);
t(count($p) === 1 && $p[0]['url'] === 'https://example.org/ok', 'Links: nur http(s) ohne Leerzeichen – javascript:, data:, ftp: und Einträge ohne Titel entfallen');
$p = gh_news_parse($rss($item('Lang', 'https://example.org/l', str_repeat('Wort ', 600))), $NOW);
t(mb_strlen($p[0]['summary']) <= 300 && mb_substr($p[0]['summary'], -1) === '…', 'langer Text wird auf 300 Zeichen gekürzt (kein Volltext)');
$p = gh_news_parse($rss($item('Zukunft', 'https://example.org/z', 'x', '<pubDate>Mon, 01 Jan 2040 00:00:00 +0000</pubDate>') . $item('Ohne', 'https://example.org/o')), $NOW);
t($p[0]['published'] === $NOW && $p[1]['published'] === $NOW, 'Datum in ferner Zukunft/fehlend → jetzt');
$many = ''; for ($i = 0; $i < 90; $i++) $many .= $item('Eintrag ' . $i, 'https://example.org/e' . $i);
t(count(gh_news_parse($rss($many), $NOW)) === GH_NEWS_MAX_ITEMS, 'höchstens ' . GH_NEWS_MAX_ITEMS . ' Einträge je Abruf');
$atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><title>A</title><entry><title>Atom &lt;b&gt;Titel&lt;/b&gt;</title><link rel="self" href="https://example.org/self"/><link rel="alternate" href="https://example.org/alt"/><summary>Kurz</summary><updated>2026-12-10T10:00:00Z</updated></entry></feed>';
$p = gh_news_parse($atom, $NOW);
t(count($p) === 1 && $p[0]['url'] === 'https://example.org/alt' && $p[0]['title'] === 'Atom Titel' && $p[0]['summary'] === 'Kurz' && $p[0]['published'] === (int)strtotime('2026-12-10T10:00:00Z'), 'Atom: Link „alternate“, Titel ohne Tags, Zusammenfassung, Datum');
// Titel-Zuordnung
t(gh_news_title_games('Hollow Knight: Silksong - Sea of Sorrow is out now') === [9], 'Zuordnung: eindeutiger, langer Titel → Q9');
t(gh_news_title_games('Shadow Warrior Chronicles bekommt ein Update') === [], 'Zuordnung: zwei Spiele mit gleichem Titel → keine (nicht eindeutig)');
t(gh_news_title_games('Doom ist wieder da') === [] && gh_news_title_games('Neues von Zelda') === [], 'Zuordnung: zu kurze Titel („Doom“) und Teilnamen werden nicht zugeordnet');
t(gh_news_title_games('Counter-Strike 2 bekommt eine neue Karte') === [4] && gh_news_title_games('') === [], 'Zuordnung: Satzzeichen egal („Counter-Strike 2“ → Q4)');
t(gh_news_title_games("x'; DROP TABLE games; -- Hollow Knight Silksong") === [9] && in_array('games', db_tables($db), true), 'Zuordnung: Sonderzeichen im Titel sind harmlos');

// ---------- News: Abruf aller Feeds ----------
$f1 = 'https://feeds.example.org/pcg.xml'; $f2 = 'https://feeds.example.org/gol.xml'; $f3 = 'https://feeds.example.org/blocked.xml'; $f4 = 'https://feeds.example.org/aus.xml';
$NET['feeds'] = [$f1 => (string)file_get_contents($fx . '/pcgames.xml'), $f2 => (string)file_get_contents($fx . '/gol.xml'), $f3 => ['code' => 403, 'body' => '<html>Just a moment...</html>', 'headers' => []], $f4 => (string)file_get_contents($fx . '/gol.xml')];
t(throws(fn() => gh_feeds_save([['name' => 'X', 'url' => 'http://feeds.example.org/x.xml']]), 'https', GhRule::class) && throws(fn() => gh_feeds_save([['name' => 'X', 'url' => 'https://a b.example/x']]), '', GhRule::class)
    && throws(fn() => gh_feeds_save([['name' => 'X', 'url' => $f1], ['name' => 'Y', 'url' => $f1]]), 'doppelt', GhRule::class) && throws(fn() => gh_feeds_save([['name' => '', 'url' => $f1]]), 'Namen', GhRule::class), 'Feed-Liste: nur https, keine Leerzeichen, keine Doppelten, Name Pflicht');
gh_feeds_save([['name' => 'PC Games', 'url' => $f1, 'lang' => 'de'], ['name' => 'GOL', 'url' => $f2, 'lang' => 'en'], ['name' => 'Gesperrt', 'url' => $f3, 'lang' => 'de'], ['name' => 'Aus', 'url' => $f4, 'lang' => 'de', 'enabled' => false]]);
t(count(gh_feeds_all()) === 4 && gh_feeds_all()[0]['enabled'] === true && gh_feeds_all()[3]['enabled'] === false, 'Feed-Liste gespeichert (an/aus je Feed)');
$def = (function () { set_setting('gh_feeds', ''); $d = gh_feeds_all(); return $d; })();
t(count($def) === 3 && $def[0]['name'] === 'GameStar' && $def[1]['name'] === 'PC Games' && $def[2]['name'] === 'GamingOnLinux' && $def[0]['url'] === 'https://www.gamestar.de/news/rss/news.rss', 'Vorgaben: GameStar, PC Games, GamingOnLinux');
gh_feeds_save([['name' => 'PC Games', 'url' => $f1, 'lang' => 'de'], ['name' => 'GOL', 'url' => $f2, 'lang' => 'en'], ['name' => 'Gesperrt', 'url' => $f3, 'lang' => 'de'], ['name' => 'Aus', 'url' => $f4, 'lang' => 'de', 'enabled' => false]]);
$c0 = count($NET['calls']);
$res = gh_news_refresh($NOW);
$keys = array_column(gh_feeds_all(), 'key');
t($res['new'] === 6 && $res['feeds'][$keys[0]]['ok'] && $res['feeds'][$keys[1]]['ok'] && !$res['feeds'][$keys[2]]['ok'] && $res['feeds'][$keys[2]]['error'] === 'HTTP 403' && !isset($res['feeds'][$keys[3]]) && count($NET['calls']) - $c0 === 3, 'Abruf: 6 neue Einträge, gesperrter Feed meldet HTTP 403 (die anderen laufen weiter), abgeschalteter wird nicht abgerufen');
$state = json_decode(setting('gh_feed_state'), true);
t(!empty($state[$keys[0]]['ok']) && $state[$keys[2]]['error'] === 'HTTP 403' && $state[$keys[2]]['last_ok'] === 0, 'Feed-Stand gespeichert (Erfolg/Fehler)');
$res = gh_news_refresh($NOW + 3600);
t($res['new'] === 0 && (int)$db->query('SELECT COUNT(*) FROM news')->fetchColumn() === 6, 'zweiter Abruf: keine Doppelten');
t((int)$db->query('SELECT COUNT(*) FROM news_games WHERE game = 9')->fetchColumn() === 1 && count(gh_news_for_game(9)) === 1 && gh_news_for_game(9)[0]['source'] === 'GOL', 'Zuordnung beim Abruf: News „Silksong“ gehört zu Q9');
$row = $db->query("SELECT * FROM news WHERE title LIKE 'Hollow%'")->fetch(PDO::FETCH_ASSOC);
t($row && $row['lang'] === 'en' && mb_strlen($row['summary']) <= 300 && gh_safe_url($row['url']) === $row['url'], 'News-Zeile: Quelle, Sprache, Kurztext, Link');
// Aufräumen
$ni = $db->prepare('INSERT INTO news (feed, source, lang, title, summary, url, published, fetched) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$db->beginTransaction(); for ($i = 0; $i < 10; $i++) $ni->execute(['x', 'x', 'de', 'Uralt ' . $i, '', 'https://old.example/' . $i, $NOW - 500 * 86400, $NOW]); for ($i = 0; $i < 300; $i++) $ni->execute(['x', 'x', 'de', 'Alt ' . $i, '', 'https://old.example/b' . $i, $NOW - 400 * 86400, $NOW]); $db->commit();
gh_news_refresh($NOW + 7200);
t((int)$db->query('SELECT COUNT(*) FROM news')->fetchColumn() === 306 && (int)$db->query('SELECT COUNT(*) FROM news WHERE published < ' . ($NOW - 450 * 86400))->fetchColumn() === 0, 'Aufräumen: Älteres als 180 Tage verschwindet, mindestens die neuesten 300 bleiben');
$db->exec("DELETE FROM news WHERE feed = 'x'");

// ---------- Gratis-Spiele ----------
$gp = gh_gp_parse($NET['gp'], $NOW);
$okg = count($gp) >= 10;
foreach ($gp as $i) $okg = $okg && preg_match('~^https://(www\.)?gamerpower\.com/~', $i['url']) && $i['title'] !== '' && mb_strlen($i['title']) <= 120 && ($i['end'] === 0 || $i['end'] > $NOW);
t($okg, 'GamerPower (echte Antwort als Fixture): ' . count($gp) . ' aktive Spiele, Links nur auf gamerpower.com, nichts Abgelaufenes');
$evil = json_encode([
    ['id' => 1, 'title' => 'Gut', 'type' => 'Game', 'status' => 'Active', 'platforms' => 'PC, Steam', 'worth' => '$5', 'end_date' => '2027-01-01 00:00:00', 'open_giveaway_url' => 'https://www.gamerpower.com/open/gut'],
    ['id' => 2, 'title' => 'Beute', 'type' => 'Loot', 'status' => 'Active', 'open_giveaway_url' => 'https://www.gamerpower.com/open/b'],
    ['id' => 3, 'title' => 'Abgelaufen', 'type' => 'Game', 'status' => 'Expired', 'open_giveaway_url' => 'https://www.gamerpower.com/open/c'],
    ['id' => 4, 'title' => 'Fremd', 'type' => 'Game', 'status' => 'Active', 'open_giveaway_url' => 'https://evil.example/x', 'gamerpower_url' => 'https://evil.example/y'],
    ['id' => 5, 'title' => 'Skript', 'type' => 'Game', 'status' => 'Active', 'open_giveaway_url' => 'javascript:alert(1)'],
    ['id' => 6, 'title' => 'Vorbei', 'type' => 'Game', 'status' => 'Active', 'end_date' => '2020-01-01 00:00:00', 'open_giveaway_url' => 'https://www.gamerpower.com/open/v'],
    ['id' => 7, 'title' => '<b>HTML</b>', 'type' => 'game', 'status' => 'active', 'end_date' => 'N/A', 'open_giveaway_url' => 'https://www.gamerpower.com/open/h'],
]);
$gp2 = gh_gp_parse($evil, $NOW);
t(count($gp2) === 2 && $gp2[0]['title'] === 'Gut' && $gp2[1]['end'] === 0, 'GamerPower: nur Spiele, nur aktive, nur Links auf gamerpower.com, Abgelaufenes entfällt');
t(throws(fn() => gh_gp_parse('kein json', $NOW), 'unlesbar', GhError::class), 'GamerPower: kaputte Antwort → Fehler');
@unlink(gh_gp_cache_file()); $c0 = count($NET['calls']);
$a = gh_giveaways('', false, $NOW);
$b = gh_giveaways('', false, $NOW + 1800);
t(count($a['items']) === count($gp) && $b['items'] == $a['items'] && count($NET['calls']) - $c0 === 1 && !$a['stale'], 'Gratis-Spiele: erster Aufruf ruft ab, zweiter innerhalb 1 Stunde kommt aus dem Cache (1 Abruf)');
$c = gh_giveaways('', false, $NOW + 3601);
t(count($NET['calls']) - $c0 === 2 && $c['fetched'] === $NOW + 3601, 'nach 1 Stunde wird neu abgerufen');
$NET['gp_code'] = 500;
$d = gh_giveaways('', false, $NOW + 7300);
t($d['stale'] && $d['error'] !== '' && count($d['items']) === count($gp), 'Quelle ausgefallen: alter Stand wird gezeigt (stale) + Fehler vermerkt');
$epic = gh_giveaways('epic', false, $NOW + 7300); $mob = gh_giveaways('mobile', false, $NOW + 7300);
t($epic['items'] && !array_filter($epic['items'], fn($i) => stripos($i['platforms'], 'epic') === false) && $mob['items'] && !array_filter($mob['items'], fn($i) => stripos($i['platforms'], 'android') === false && stripos($i['platforms'], 'ios') === false), 'Plattform-Filter (Epic, Mobil)');
@unlink(gh_gp_cache_file());
$e = gh_giveaways('', false, $NOW);
t($e['items'] === [] && $e['error'] !== '', 'ohne Cache und Quelle weg: leer + Fehler (kein Absturz)');
$NET['gp_code'] = 302; @unlink(gh_gp_cache_file()); $e = gh_giveaways('', false, $NOW);
t($e['items'] === [] && $e['error'] !== '', 'Weiterleitung auf fremden Host wird nicht verfolgt');
$NET['gp_code'] = 200; set_setting('gh_giveaways', '0'); @unlink(gh_gp_cache_file()); $c0 = count($NET['calls']);
$off = gh_giveaways('', false, $NOW);
t($off['items'] === [] && !$off['on'] && count($NET['calls']) === $c0, 'Schalter aus: keine Anzeige und kein Abruf');
set_setting('gh_giveaways', '1');

// ---------- Konten ----------
$role = function (string $name, array $perms) use ($sdb, $tag): int {
    $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]);
    $id = (int)$sdb->lastInsertId();
    foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rMember = $role('GHMitglied', []); $rMod = $role('GHModeration', ['gamehub.moderate']); $rAdm = 1;
$U = [];
foreach (['a' => $rMember, 'b' => $rMember, 'c' => $rMember, 'd' => $rMember, 'e' => $rMember, 'f' => $rMember, 'g' => $rMember, 'h' => $rMember, 'mod' => $rMod, 'adm' => $rAdm] as $k => $r) {
    $U[$k] = auth_create('gh' . $k . $tag, 'Test-Passwort-123!', $r, 'GH ' . strtoupper($k));
    $sdb->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $U[$k]]);
}
$u = fn(string $k) => user_load($U[$k]);
$resetRate = fn() => array_map('unlink', glob(DATA_DIR . '/nexuswarn/rate_*') ?: []);

// ---------- Cheats & Codes: Einreichen ----------
$base = ['kind' => 'code', 'title' => 'Unverwundbar im Hauptmenü', 'body' => "Im Hauptmenü eingeben:\n↑ ↑ ↓ ↓ ← → ← → B A", 'platform' => 'PC', 'version' => '1.2.3', 'offline' => '1'];
$sub = function (?array $user, array $over = [], int $qid = 1) use ($base, $resetRate) { $resetRate(); return gh_cheat_submit($user, $qid, $over + $base); };
t(throws(fn() => $sub(null), 'anmelden'), 'Einreichen ohne Anmeldung: abgelehnt');
t(throws(fn() => $sub($u('a') + ['preview' => 1]), 'Ansicht als Rolle'), 'Einreichen während „Ansicht als Rolle“: abgelehnt');
t(throws(fn() => $sub($u('a'), [], 999999), 'Spiel nicht gefunden') && throws(fn() => $sub($u('a'), [], 12345678), 'Spiel nicht gefunden'), 'Einreichen für ein unbekanntes Spiel: abgelehnt');
$id1 = $sub($u('a'));
$c1 = gh_cheat($id1);
t($id1 > 0 && $c1['status'] === 'pending' && (int)$c1['author'] === $U['a'] && $c1['kind'] === 'code' && $c1['version'] === '1.2.3' && (int)$c1['game'] === 1, 'Einreichen: gespeichert als „pending“ (Autor, Art, Version)');
t(gh_cheats_for_game(1) === [] && count(gh_cheat_queue()) === 1 && count(gh_cheats_mine($U['a'])) === 1 && gh_cheats_latest() === [], 'öffentlich sichtbar ist nur „approved“: Warteschlange ja, Spielseite/Neueste nein');
foreach ([['offline' => ''], ['offline' => null]] as $o) $okOff = throws(fn() => $sub($u('a'), $o), 'Einzelspieler');
t($okOff, 'ohne Bestätigung „nur Einzelspieler/Offline“: abgelehnt');
t(throws(fn() => $sub($u('a'), ['kind' => 'hack']), 'Art') && throws(fn() => $sub($u('a'), ['title' => 'ab']), 'zu kurz') && throws(fn() => $sub($u('a'), ['body' => 'xy']), 'zu kurz')
    && throws(fn() => $sub($u('a'), ['body' => str_repeat('a', GH_CHEAT_BODY_MAX + 1)]), 'zu lang') && throws(fn() => $sub($u('a'), ['title' => str_repeat('t', GH_CHEAT_TITLE_MAX + 1)]), 'zu lang'), 'Art, Titel- und Textlänge werden geprüft');
$badTexts = [
    'Link http://evil.example/x' => 'Link', 'Link https://evil.example/x' => 'Link', 'siehe www.evil-seite.de' => 'Link', 'evil.com/trainer' => 'Link', 'discord.gg/abc123' => 'Link', 'hxxp://x.y/z' => 'Link',
    '[hier klicken](javascript:alert(1))' => 'Link', 'bit.ly/abc' => 'Link', 'ftp://files.example/x' => 'Link', 'mail me@evil.de' => 'Link', 't.me/kanal' => 'Link',
    'Den Trainer starten' => 'Begriff', 'Download hier' => 'Begriff', 'Datei cheat.exe ausführen' => 'Begriff', 'Aimbot einschalten' => 'Begriff', 'Anti-Cheat umgehen mit bypass' => 'Begriff',
    'Gold kaufen im Shop' => 'Begriff', 'Wallhack aktivieren' => 'Begriff', 'Save als .zip laden' => 'Begriff', 'Elo boosting' => 'Begriff', 'Injector nutzen' => 'Begriff',
];
$allBad = true; $firstBad = '';
foreach ($badTexts as $txt => $why) { $bad = !throws(fn() => $sub($u('a'), ['body' => $txt]), $why === 'Link' ? 'Links' : 'Begriff') ; if ($bad && $firstBad === '') $firstBad = $txt; $allBad = $allBad && !$bad; }
t($allBad, 'Links/Adressen/verbotene Begriffe im Text werden abgelehnt (' . count($badTexts) . ' Fälle)' . ($firstBad !== '' ? ' – nicht abgelehnt: ' . $firstBad : ''));
t(throws(fn() => $sub($u('a'), ['title' => 'Gold kaufen']), 'Begriff') && throws(fn() => $sub($u('a'), ['platform' => 'www.x.de']), 'Link') && throws(fn() => $sub($u('a'), ['version' => 'Trainer 1']), 'Begriff'), 'Titel, Plattform und Version unterliegen denselben Regeln');
$okTexts = ['Drücke ↑ ↑ ↓ ↓ ← → ← → B A', 'Konsole öffnen mit ^ und eingeben: god', 'Im Menü 3x auf „Optionen“ klicken (v1.2.3)', 'Version 1.0.5 funktioniert z. B. im Keller, d.h. offline', 'Datei config.ini bearbeiten: GodMode=1', 'Taste F1, dann „noclip“ tippen. Fertig.'];
$allOk = true; $firstOk = '';
foreach ($okTexts as $i => $txt) { try { $sub($u('b'), ['body' => $txt, 'title' => 'Gültig ' . $i]); } catch (Throwable $e) { $allOk = false; $firstOk = $txt . ' → ' . $e->getMessage(); } }
t($allOk, 'normale Cheat-Texte (Tasten, Konsole, Dateinamen, Versionen) werden angenommen' . ($firstOk !== '' ? ' – abgelehnt: ' . $firstOk : ''));
t(throws(fn() => $sub($u('a')), 'schon eingereicht'), 'identischer Beitrag desselben Kontos: abgelehnt');
// Tageslimit, Minutenbremse
$ci = $db->prepare("INSERT INTO cheats (game, platform, kind, title, body, author, status, created) VALUES (1, 'PC', 'code', ?, 'x', ?, 'rejected', ?)");
for ($i = 0; $i < GH_CHEAT_PER_DAY; $i++) $ci->execute(['Vorrat ' . $i, $U['c'], time() - 60]);
t(throws(fn() => $sub($u('c'), ['title' => 'Elfter Beitrag']), 'Heute schon ' . GH_CHEAT_PER_DAY), 'Tageslimit: ' . GH_CHEAT_PER_DAY . ' Beiträge je Konto in 24 Stunden (auch abgelehnte zählen)');
$db->prepare('UPDATE cheats SET created = ? WHERE author = ?')->execute([time() - 2 * 86400, $U['c']]);
t($sub($u('c'), ['title' => 'Nach einem Tag wieder']) > 0, 'nach 24 Stunden geht es wieder');
$resetRate(); $ok3 = 0; for ($i = 0; $i < 3; $i++) { try { gh_cheat_submit($u('d'), 1, ['title' => 'Schnell ' . $i] + $base); $ok3++; } catch (Throwable $e) {} }
t($ok3 === 3 && throws(fn() => gh_cheat_submit($u('d'), 1, ['title' => 'Schnell 4'] + $base), 'Zu viele Anfragen'), 'Minutenbremse: 3 Beiträge je Minute, der vierte wird gebremst');
// Panik / Wartung
set_setting('discord_nsfw_off', '1');
t(throws(fn() => $sub($u('e')), 'Not-Aus') && gh_pause_reason() !== '', 'Panik/Not-Aus: Einreichen gesperrt');
set_setting('discord_nsfw_off', '0'); set_setting('maintenance', '1');
t(throws(fn() => $sub($u('e')), 'Wartung'), 'Wartungsmodus: Einreichen gesperrt');
set_setting('maintenance_until', date('Y-m-d H:i:s', time() - 3600));
t(gh_pause_reason() === '' && $sub($u('e'), ['title' => 'Nach der Wartung']) > 0, 'Wartungsfenster vorbei: es geht wieder');
set_setting('maintenance', '0'); set_setting('maintenance_until', '');

// ---------- Moderation ----------
t(throws(fn() => gh_cheat_moderate($u('a'), $id1, 'approve'), 'Recht') && gh_cheat($id1)['status'] === 'pending', 'Freigeben ohne Recht „gamehub.moderate“: abgelehnt');
t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Aktion verweigert' AND detail LIKE '%gamehub.moderate%'")->fetchColumn() >= 1, 'verweigerte Moderation steht im Protokoll');
t(throws(fn() => gh_cheat_moderate($u('mod') + ['preview' => 1], $id1, 'approve'), 'Ansicht als Rolle') && throws(fn() => gh_cheat_moderate(null, $id1, 'approve'), 'anmelden'), 'Moderation: nicht in der Rollenvorschau, nicht ohne Anmeldung');
t(throws(fn() => gh_cheat_moderate($u('mod'), $id1, 'reject'), 'Grund') && throws(fn() => gh_cheat_moderate($u('mod'), $id1, 'löschen'), 'Entscheidung') && throws(fn() => gh_cheat_moderate($u('mod'), 999999, 'approve'), 'nicht gefunden'), 'Ablehnen braucht einen Grund; unbekannte Entscheidung/ID abgelehnt');
$db->prepare('UPDATE cheats SET body = ? WHERE id = ?')->execute(["Lade von http://evil.example", $id1]);
t(throws(fn() => gh_cheat_moderate($u('mod'), $id1, 'approve'), 'Kann nicht freigegeben'), 'Freigabe prüft den Text noch einmal gegen die Regeln');
$db->prepare('UPDATE cheats SET body = ? WHERE id = ?')->execute([$base['body'], $id1]);
gh_cheat_moderate($u('mod'), $id1, 'approve');
$c1 = gh_cheat($id1);
t($c1['status'] === 'approved' && (int)$c1['reviewed_by'] === $U['mod'] && (int)$c1['reviewed'] > 0 && count(gh_cheats_for_game(1)) === 1 && count(gh_cheats_latest()) === 1 && gh_cheats_latest()[0]['game_title'] !== '', 'Freigeben: Prüfer/Zeit gespeichert, jetzt öffentlich (Spielseite + Neueste)');
t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostGames: Beitrag freigegeben' AND detail LIKE '#" . $id1 . " %'")->fetchColumn() === 1, 'Freigabe steht im Protokoll (audit_log)');
$id2 = $sub($u('a'), ['title' => 'Zweiter Beitrag', 'kind' => 'tipp', 'body' => 'Im Keller hinter dem Regal gibt es ein Geheimnis.']);
gh_cheat_moderate($u('mod'), $id2, 'reject', 'Zu allgemein, bitte Ort genauer beschreiben');
$c2 = gh_cheat($id2);
t($c2['status'] === 'rejected' && $c2['note'] !== '' && count(gh_cheats_for_game(1)) === 1 && gh_cheats_mine($U['a'])[0]['status'] === 'rejected', 'Ablehnen: Grund gespeichert, nicht öffentlich, die Autorin sieht ihn');
t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostGames: Beitrag abgelehnt'")->fetchColumn() === 1, 'Ablehnung steht im Protokoll');
// Abstimmen
t(throws(fn() => gh_cheat_vote(null, $id1, true), 'anmelden') && throws(fn() => gh_cheat_vote($u('a'), $id1, true), 'eigene') && throws(fn() => gh_cheat_vote($u('b'), $id2, true), 'nicht gefunden'), 'Abstimmen: nur angemeldet, nicht für eigene, nur für freigegebene Beiträge');
$resetRate(); gh_cheat_vote($u('b'), $id1, true); $c1 = gh_cheat($id1);
t((int)$c1['v_yes'] === 1 && (int)$c1['v_no'] === 0 && gh_cheat_my_vote($U['b'], $id1) === true, 'Stimme „funktioniert“ gezählt');
gh_cheat_vote($u('b'), $id1, false); $c1 = gh_cheat($id1);
t((int)$c1['v_yes'] === 0 && (int)$c1['v_no'] === 1 && gh_cheat_my_vote($U['b'], $id1) === false && (int)$db->query('SELECT COUNT(*) FROM cheat_votes WHERE cheat = ' . $id1)->fetchColumn() === 1, 'eine Stimme je Konto: Umentscheiden ersetzt sie (kein Doppelzählen)');
gh_cheat_vote($u('c'), $id1, true); $c1 = gh_cheat($id1);
t((int)$c1['v_yes'] === 1 && (int)$c1['v_no'] === 1, 'zweite Person: 1 ja / 1 nein');
set_setting('discord_nsfw_off', '1');
t(throws(fn() => gh_cheat_vote($u('d'), $id1, true), 'Not-Aus'), 'Panik: Abstimmen gesperrt');
set_setting('discord_nsfw_off', '0');
// Melden
t(throws(fn() => gh_cheat_report(null, $id1, 'Grund'), 'anmelden') && throws(fn() => gh_cheat_report($u('a'), $id1, 'Grund hier'), 'Eigene') && throws(fn() => gh_cheat_report($u('b'), $id1, 'x'), 'Grund') && throws(fn() => gh_cheat_report($u('b'), $id2, 'Grund hier'), 'nicht gefunden'), 'Melden: nur angemeldet, nicht eigene, Grund nötig, nur freigegebene');
$resetRate(); gh_cheat_report($u('b'), $id1, 'Gilt nur online'); gh_cheat_report($u('b'), $id1, 'nochmal');
t((int)gh_cheat($id1)['reports'] === 1 && gh_cheat($id1)['status'] === 'approved', 'Meldung zählt; doppelte Meldung derselben Person wird ignoriert');
gh_cheat_report($u('c'), $id1, 'Falsche Angabe');
t(gh_cheat($id1)['status'] === 'approved' && (int)gh_cheat($id1)['reports'] === 2, '2 Meldungen: noch freigegeben');
gh_cheat_report($u('d'), $id1, 'Enthält Online-Cheat');
$c1 = gh_cheat($id1);
t($c1['status'] === 'pending' && (int)$c1['reports'] === GH_REPORT_LIMIT && strpos($c1['note'], 'Automatisch') !== false && gh_cheats_for_game(1) === [] && count(gh_cheat_queue()) >= 1 && count(gh_cheat_reports_of($id1)) === 3, 'ab 3 Meldungen: automatisch zurück in die Warteschlange, nicht mehr öffentlich');
t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostGames: Beitrag zurück in die Warteschlange'")->fetchColumn() === 1 && (int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostGames: Beitrag gemeldet'")->fetchColumn() === 3, 'Meldungen und Rückstufung im Protokoll');
gh_cheat_moderate($u('mod'), $id1, 'approve');
t(gh_cheat($id1)['status'] === 'approved' && (int)gh_cheat($id1)['reports'] === 0 && count(gh_cheat_reports_of($id1)) === 0 && count(gh_cheats_for_game(1)) === 1, 'erneute Freigabe: Meldungen zurückgesetzt, wieder öffentlich');

// ---------- Cheats-JSON (Import/Export, nur Moderation) ----------
$cj = fn(array $rows, string $src = 'Testsammlung') => json_encode(['format' => GH_CIO_FORMAT, 'source' => $src, 'cheats' => $rows], JSON_UNESCAPED_UNICODE);
$row = fn(array $o = []) => $o + ['game' => ['qid' => 'Q2'], 'platform' => 'PC', 'kind' => 'konsole', 'title' => 'Entwicklerkonsole', 'text' => 'Taste ^ drücken, dann: sv_cheats 1', 'version' => ''];
t(throws(fn() => gh_cio_parse(str_repeat(' ', GH_CIO_MAX_BYTES + 1)), 'zu groß', GhRule::class), 'JSON: über 2 MB wird abgelehnt');
t(throws(fn() => gh_cio_parse('{kaputt'), 'Kein gültiges JSON', GhRule::class) && throws(fn() => gh_cio_parse('[1,2]'), 'Format', GhRule::class) && throws(fn() => gh_cio_parse('{"format":"x","source":"a","cheats":[]}'), 'Format', GhRule::class), 'JSON: kaputt / falsches Gerüst / falsches Format abgelehnt');
t(throws(fn() => gh_cio_parse('{"format":"ghostnode-cheats-v1","cheats":[]}'), 'source', GhRule::class) && throws(fn() => gh_cio_parse(json_encode(['format' => GH_CIO_FORMAT, 'source' => str_repeat('x', 101), 'cheats' => []])), 'source', GhRule::class) && throws(fn() => gh_cio_parse(json_encode(['format' => GH_CIO_FORMAT, 'source' => "a\x01b", 'cheats' => []])), 'source', GhRule::class), 'JSON: Herkunft Pflicht, höchstens 100 Zeichen, keine Steuerzeichen');
t(throws(fn() => gh_cio_parse('{"format":"ghostnode-cheats-v1","source":"a","cheats":{"a":1}}'), 'Liste', GhRule::class) && throws(fn() => gh_cio_parse(json_encode(['format' => GH_CIO_FORMAT, 'source' => 'a', 'cheats' => array_fill(0, GH_CIO_MAX_ROWS + 1, 1)])), 'Zu viele', GhRule::class), 'JSON: „cheats“ muss Liste sein, höchstens 5000 Einträge');
t(throws(fn() => gh_cio_parse('{"format":"ghostnode-cheats-v1","source":"a","cheats":[[[[[[[[1]]]]]]]]}'), 'verschachtelt', GhRule::class), 'JSON: zu tief verschachtelt abgelehnt');
t(gh_cio_parse("\xEF\xBB\xBF" . $cj([]))['source'] === 'Testsammlung', 'JSON: Byte-Order-Mark wird toleriert');
// Trockenlauf
$cnt0 = (int)$db->query('SELECT COUNT(*) FROM cheats')->fetchColumn();
$existingRow = $row(['game' => ['qid' => 'Q1'], 'kind' => 'code', 'title' => 'Noch ein Titel', 'text' => $base['body'], 'platform' => 'PC']);
$plan = gh_cio_plan($cj([
    $row(),                                                                  // 1 neu (Q2)
    $row(['game' => ['steam' => 620], 'title' => 'Zweite Konsole', 'text' => 'Mit ~ öffnen, dann: noclip']),            // 2 neu über Steam-ID
    $row(['game' => ['title' => 'Hollow Knight: Silksong', 'year' => 2025], 'kind' => 'tipp', 'title' => 'Bank-Tipp', 'text' => 'An jeder Bank lohnt es sich zu rasten.']),   // 3 neu über Titel
    $row(['game' => ['title' => 'Shadow Warrior Chronicles']]),             // 4 mehrdeutig
    $row(['game' => ['qid' => 'Q999999']]),                                  // 5 unbekannt
    $row(['game' => ['qid' => 'Q4']]),                                       // 6 nur Mehrspieler
    $row(['game' => ['qid' => 'Q15']]),                                      // 7 ausgeblendetes Spiel (18+-Genre)
    $row(['text' => 'Lade es hier: https://evil.example/trainer.exe']),      // 8 Link
    $row(['title' => 'Trainer', 'text' => 'Der Trainer macht dich unsterblich']),   // 9 verbotener Begriff
    $row(['kind' => 'hack']),                                                // 10 falsche Art
    $row(['title' => 'x']),                                                  // 11 zu kurz
    $row(['text' => 5]),                                                     // 12 Feld kein Text
    'kein Objekt',                                                           // 13
    $existingRow,                                                            // 14 Dublette im Bestand
    $row(),                                                                  // 15 Dublette in der Datei
    $row(['game' => ['qid' => 'Q2', 'steam' => 620, 'title' => 'x']]) + [],  // 16 QID hat Vorrang → neu? (Text gleich wie 1 → Dublette)
    $row(['platform' => str_repeat('P', 50), 'title' => 'Lange Plattform', 'text' => 'Anderer Text dazu']),                  // 17 Plattform zu lang
]));
$st = array_column($plan['items'], 'status');
t($plan['new'] === 3 && $plan['dup'] === 3 && $plan['rejected'] === 11 && count($plan['items']) === 17, 'Trockenlauf: 3 neu · 3 doppelt · 11 abgelehnt (' . json_encode([$plan['new'], $plan['dup'], $plan['rejected']]) . ')');
t($st[0] === 'new' && $st[1] === 'new' && $st[2] === 'new' && $plan['items'][1]['qid'] === 2 && $plan['items'][2]['qid'] === 9, 'Spielzuordnung per QID, Steam-ID und Titel+Jahr');
t(str_contains($plan['items'][3]['reason'], 'nicht eindeutig') && str_contains($plan['items'][4]['reason'], 'nicht gefunden') && str_contains($plan['items'][5]['reason'], 'Mehrspieler') && str_contains($plan['items'][6]['reason'], 'nicht gefunden'), 'mehrdeutig/unbekannt/nur Mehrspieler/18+-ausgeblendet: nie geraten, mit Grund');
t($st[7] === 'rejected' && $st[8] === 'rejected' && $st[9] === 'rejected' && $st[10] === 'rejected' && $st[11] === 'rejected' && $st[12] === 'rejected' && $st[16] === 'rejected', 'Links, verbotene Begriffe, falsche Art, zu kurz, falsche Typen, zu lange Plattform: abgelehnt');
t($st[13] === 'dup' && $st[14] === 'dup', 'Dubletten (im Bestand und innerhalb der Datei) werden erkannt');
t((int)$db->query('SELECT COUNT(*) FROM cheats')->fetchColumn() === $cnt0, 'Trockenlauf schreibt nichts');
// Übernehmen
t(throws(fn() => gh_cio_commit($u('a'), $cj([$row()])), 'Recht', GhRule::class) && throws(fn() => gh_cio_commit(null, $cj([$row()])), 'anmelden') && throws(fn() => gh_cio_commit($u('mod') + ['preview' => 1], $cj([$row()])), 'Ansicht als Rolle'), 'Import ohne Recht / ohne Anmeldung / in der Rollenvorschau: abgelehnt');
t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Aktion verweigert' AND detail LIKE '%Cheats-Import%'")->fetchColumn() >= 1 && (int)$db->query('SELECT COUNT(*) FROM cheats')->fetchColumn() === $cnt0, 'verweigerter Import steht im Protokoll, nichts gespeichert');
set_setting('discord_nsfw_off', '1');
t(throws(fn() => gh_cio_commit($u('mod'), $cj([$row()])), 'Not-Aus', GhRule::class), 'Panik: Import gesperrt');
set_setting('discord_nsfw_off', '0'); set_setting('maintenance', '1'); set_setting('maintenance_from', date('Y-m-d H:i:s', time() - 60)); set_setting('maintenance_until', date('Y-m-d H:i:s', time() + 3600));
t(throws(fn() => gh_cio_commit($u('mod'), $cj([$row()])), 'Wartung', GhRule::class), 'Wartungsmodus: Import gesperrt');
set_setting('maintenance', '0'); set_setting('maintenance_from', ''); set_setting('maintenance_until', '');
$rep = gh_cio_commit($u('mod'), $cj([$row(), $row(['game' => ['steam' => 620], 'title' => 'Zweite Konsole', 'text' => 'Mit ~ öffnen, dann: noclip']), $row(['text' => 'Lade von http://x.example/y']), $existingRow], 'Meine Sammlung'));
$iid = (int)$rep['import_id'];
$rows = $db->query('SELECT * FROM cheats WHERE import_id = ' . $iid . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
t($rep['new'] === 2 && $rep['dup'] === 1 && $rep['rejected'] === 1 && count($rows) === 2, 'Import: 2 gespeichert, 1 doppelt, 1 abgelehnt');
t($rows[0]['status'] === 'pending' && (int)$rows[0]['author'] === $U['mod'] && (int)$rows[0]['reviewed'] === 0 && gh_cheats_for_game(2) === [], 'ohne Haken: Warteschlange (pending), nicht öffentlich');
t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostGames: Cheats-Import' AND detail LIKE '#" . $iid . " %Meine Sammlung%'")->fetchColumn() === 1, 'Import steht im Protokoll (Nummer, Quelle, Zahlen)');
$imp = gh_cio_list();
t($imp[0]['source'] === 'Meine Sammlung' && (int)$imp[0]['n_new'] === 2 && $imp[0]['status'] === 'active', 'Liste der Importe');
// zweiter Import derselben Datei: alles doppelt
$rep2 = gh_cio_commit($u('mod'), $cj([$row(), $row(['game' => ['steam' => 620], 'title' => 'Zweite Konsole', 'text' => 'Mit ~ öffnen, dann: noclip'])], 'Nochmal'));
t($rep2['new'] === 0 && $rep2['dup'] === 2, 'zweiter Import derselben Einträge: nichts doppelt gespeichert');
// direkt freigeben
$rep3 = gh_cio_commit($u('adm'), $cj([$row(['game' => ['qid' => 'Q3'], 'kind' => 'tipp', 'title' => 'Freigegebener Tipp', 'text' => 'Im ersten Lager gibt es Extra-Holz.'])], 'Direkt'), true);
$ap = $db->query('SELECT * FROM cheats WHERE import_id = ' . (int)$rep3['import_id'])->fetch(PDO::FETCH_ASSOC);
t($ap && $ap['status'] === 'approved' && (int)$ap['reviewed_by'] === $U['adm'] && count(gh_cheats_for_game(3)) === 1, 'mit Haken „direkt freigeben“: öffentlich, Prüfer = importierende Person');
// Export
$ex = json_decode(gh_cio_export(), true);
t($ex['format'] === GH_CIO_FORMAT && count(array_filter($ex['cheats'], fn($c) => $c['title'] === 'Freigegebener Tipp')) === 1 && !array_filter($ex['cheats'], fn($c) => $c['title'] === 'Entwicklerkonsole'), 'Export: nur freigegebene Beiträge, im selben Format');
$ex3 = json_decode(gh_cio_export(3), true);
t(count($ex3['cheats']) === 1 && $ex3['cheats'][0]['game']['qid'] === 'Q3' && gh_cio_plan(json_encode($ex3))['dup'] === 1, 'Export eines Spiels; Wieder-Import erkennt alles als doppelt (Rundlauf)');
// Rückgängig
t(throws(fn() => gh_cio_undo($u('a'), $iid), 'Recht', GhRule::class), 'Rückgängig ohne Recht: abgelehnt');
$cid = (int)$rows[0]['id'];
$db->prepare('INSERT INTO cheat_reports (cheat, uid, reason, created) VALUES (?, ?, ?, ?)')->execute([$cid, $U['b'], 'Test', time()]);
t(gh_cio_undo($u('mod'), $iid) === 2 && (int)$db->query('SELECT COUNT(*) FROM cheats WHERE import_id = ' . $iid)->fetchColumn() === 0 && (int)$db->query('SELECT COUNT(*) FROM cheat_reports WHERE cheat = ' . $cid)->fetchColumn() === 0, 'Rückgängig: alle Beiträge des Imports samt Meldungen weg');
t(throws(fn() => gh_cio_undo($u('mod'), $iid), 'schon rückgängig', GhRule::class), 'Rückgängig nur einmal');
t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostGames: Cheats-Import rückgängig'")->fetchColumn() === 1 && (int)$db->query('SELECT COUNT(*) FROM cheats WHERE import_id = ' . (int)$rep3['import_id'])->fetchColumn() === 1, 'Rückgängig steht im Protokoll; andere Importe bleiben');
t(!str_contains(json_encode($plan), '<script') && gh_cio_plan($cj([$row(['title' => 'Mit <b>Tags</b>', 'text' => 'Eingabe: <script>alert(1)</script> & mehr'])]))['items'][0]['status'] === 'new', 'HTML im Text ist erlaubt, wird aber nur escaped gespeichert/angezeigt (keine Auswertung)');

// ---------- Merkliste ----------
t(throws(fn() => gh_watch_toggle(null, 1), 'anmelden') && throws(fn() => gh_watch_toggle($u('a'), 424242), 'Spiel nicht gefunden'), 'Merken: nur angemeldet, nur existierende Spiele');
$resetRate();
t(gh_watch_toggle($u('a'), 1) === true && gh_watching($U['a'], 1) && gh_watch_toggle($u('a'), 1) === false && !gh_watching($U['a'], 1), 'Merken/Entmerken (Umschalter)');
gh_watch_toggle($u('a'), 5); gh_watch_toggle($u('a'), 9); gh_watch_toggle($u('a'), 6);
$wo = gh_watch_overview($U['a'], $NOW);
t(count($wo['list']) === 3 && array_column($wo['upcoming'], 'qid') == [5] && count($wo['news']) === 1 && $wo['news'][0]['title'] === 'Hollow Knight: Silksong - Sea of Sorrow is out now', 'Merkliste: kommende Termine (nur Q5) und News zu gemerkten Spielen');
t(gh_watch_overview($U['b'], $NOW)['list'] === [] && !gh_watching($U['b'], 5), 'Merklisten sind je Konto getrennt');
$wi = $db->prepare('INSERT OR IGNORE INTO watch (uid, game, created) VALUES (?, ?, 1)'); $db->beginTransaction(); for ($i = 0; $i < GH_WATCH_MAX; $i++) $wi->execute([$U['f'], 5000000 + $i]); $db->commit();
t(throws(fn() => gh_watch_toggle($u('f'), 1), 'voll'), 'Merkliste: höchstens ' . GH_WATCH_MAX . ' Spiele');
// Datenschutz: Export und Löschen
gh_watch_toggle($u('g'), 1);
$sid = $sub($u('g'), ['title' => 'Datenschutz-Beitrag']); gh_cheat_moderate($u('mod'), $sid, 'approve');
$sid2 = $sub($u('g'), ['title' => 'Wartender Beitrag']);
$resetRate(); gh_cheat_vote($u('g'), $id1, true); gh_cheat_report($u('g'), $id1, 'Test für den Datenschutz');
$ex = gh_export_user($U['g']);
t(count($ex['watchlist']) === 1 && $ex['watchlist'][0]['title'] !== '' && count($ex['cheats']) === 2 && count($ex['votes']) === 1 && count($ex['reports']) === 1 && !isset($ex['cheats'][0]['author']), 'Export „Meine Daten“: Merkliste, Beiträge, Stimmen, Meldungen des Kontos');
t(gh_export_user($U['h']) === ['maps' => ['maps' => [], 'markers' => [], 'found' => []], 'watchlist' => [], 'cheats' => [], 'votes' => [], 'reports' => []], 'Export eines anderen Kontos enthält nichts von diesem');
gh_delete_user($U['g']);
t(gh_export_user($U['g'])['watchlist'] === [] && gh_export_user($U['g'])['votes'] === [] && gh_export_user($U['g'])['reports'] === [] && gh_cheat($sid2) === null && (int)gh_cheat($sid)['author'] === 0 && gh_cheat($sid)['status'] === 'approved' && gm_user_name(0) === 'Gelöschtes Konto', 'Konto löschen: Merkliste/Stimmen/Meldungen/wartende Beiträge weg, freigegebene Beiträge bleiben ohne Namen');
t((int)gh_cheat($id1)['v_yes'] === 1 && (int)gh_cheat($id1)['reports'] === 0 && strpos((string)file_get_contents($root . '/inc/modules/me.php'), 'gh_export_user') !== false && substr_count((string)file_get_contents($root . '/admin.php'), 'konto_loeschen($u)') === 2 && str_contains((string)file_get_contents($root . '/inc/modules/me.php'), 'konto_loeschen($u)') && str_contains((string)file_get_contents($root . '/inc/modules/konto_loeschen.php'), "'gh_delete_user'"), 'Datenschutz-Haken: Export (me.php), Löschen (me.php + beide Wege in admin.php)');
// Import anfordern
t(throws(fn() => gh_import_request($u('a')), 'Recht') && throws(fn() => gh_import_request($u('mod')), 'Recht') && setting('gh_import_req') === '', 'Import anfordern: nur mit Recht „System“');
gh_import_request($u('adm'));
t(setting('gh_import_req') !== '' && (int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostGames: Import angefordert'")->fetchColumn() === 1, 'Import angefordert (Wunsch gespeichert, protokolliert)');
$lk = gh_lock('import'); t(throws(fn() => gh_import_request($u('adm')), 'läuft', InvalidArgumentException::class), 'läuft schon ein Import: kein zweiter Wunsch'); flock($lk, LOCK_UN); fclose($lk);
set_setting('gh_import_req', '');


// ---------- Import mit echten Wikidata-Antworten (gekürzte Mitschnitte, 6 Spiele) ----------
$NET['real'] = true;
$r = gh_import_run(['pause' => 0, 'limit' => 6]);
$NET['real'] = false;
$cl = gh_game(110607); $mm = gh_game(100096); $lb = gh_game(112912); $ak = gh_game(102303); $bl = gh_game(100042);
t($r['status'] === 'ok' && $r['games'] === 5 && (int)$db->query('SELECT COUNT(*) FROM games WHERE qid IN (100042, 100096, 102303, 110607, 112912) AND deleted = 0')->fetchColumn() === 5, 'echte Wikidata-Antworten: 5 Spiele importiert (' . $r['note'] . ')');
t((int)$db->query('SELECT deleted FROM games WHERE qid = 106827')->fetchColumn() === 2 && gh_game(106827) === null && gh_search(['q' => 'second life'])['total'] === 0, 'echte Daten: „Second Life“ hat das Wikidata-Genre „Videospiele für Erwachsene“ → wird nicht angezeigt (kein 18+ im GhostGames)');
t($cl && $cl['title'] === 'Clannad' && (int)$cl['rel_date'] === 20040428 && (int)$cl['rel_prec'] === 11 && $cl['steam_id'] === '324160' && $cl['pcgw_id'] === 'Clannad' && $cl['website'] === 'https://key.visualarts.gr.jp/product/clannad/' && (int)$cl['solo'] === 1 && (int)$cl['multi'] === 0
    && in_array('PlayStation 3', $cl['terms']['platform'], true) && in_array('Visual Novel', $cl['terms']['genre'], true) && in_array('Key', $cl['terms']['developer'], true), 'echte Daten: Clannad (Datum, Steam, PCGW, Website, Plattformen, Genre, Entwickler, Einzelspieler)');
t($mm && (int)$mm['rel_date'] === 19941216 && in_array('USK 6', $mm['terms']['usk'], true) && in_array('Capcom', $mm['terms']['developer'], true) && (int)$bl['rel_prec'] === 9 && (int)$bl['solo'] === 1 && (int)$bl['multi'] === 1, 'echte Daten: Mega Man X2 (USK 6, Capcom), Blasteroids (nur Jahr; Einzel- und Mehrspieler)');
t($ak && $ak['title_en'] === 'Akalabeth: World of Doom' && $ak['title'] === 'Akalabeth' && strpos((string)$db->query('SELECT norm FROM games WHERE qid = 102303')->fetchColumn(), 'akalabeth world of doom') !== false && array_column(gh_links($ak), 2) === ['https://www.pcgamingwiki.com/wiki/Akalabeth%3A_World_of_Doom'], 'echte Daten: Akalabeth (deutscher Titel, englischer in der Suchform, PCGamingWiki-Link mit Doppelpunkt codiert)');
t($lb && strpos($lb['website'], 'http://') === 0 && !array_filter(gh_links($lb), fn($l) => $l[1] === 'Offizielle Webseite') && array_column(gh_links($lb), 2) === ['https://store.steampowered.com/app/213330/', 'https://www.pcgamingwiki.com/wiki/Lego_Batman_2%3A_DC_Super_Heroes'], 'echte Daten: Website nur mit http → kein Link; Steam und PCGW als Link');

// ---------- Kommandozeile (tools/gamehub-import.php) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
file_put_contents($tmp . '/pre.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' $GLOBALS["__gh_nosleep"] = true; $GLOBALS["__net_resolve"] = fn($h) => ["93.184.216.34"]; $GLOBALS["__net_http"] = fn($m, $u, $ip, $h, $b) => ["code" => 404, "headers" => [], "body" => "", "error" => ""];');
$cli = function (string $args) use ($tmp, $root): array { $o = []; exec(escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg($tmp . '/pre.php') . ' ' . escapeshellarg($root . '/tools/gamehub-import.php') . ' ' . $args . ' 2>&1', $o, $rc); return [$rc, implode("\n", $o)]; };
[$rc, $out] = $cli('status');
t($rc === 0 && strpos($out, 'Spiele:') !== false && strpos($out, 'Letzter Lauf') !== false && strpos($out, 'Feed PC Games') !== false, 'CLI status: Zahlen, letzter Lauf, Feeds (Rückgabe 0)' . ($rc !== 0 || strpos($out, 'Spiele:') === false ? ' – ' . substr($out, 0, 400) : ''));
[$rc, $out] = $cli('import --limit=5');
t($rc === 1 && strpos($out, 'Import: error') !== false, 'CLI import: Wikidata nicht erreichbar → Rückgabe 1, klare Meldung');
[$rc, $out] = $cli('news');
t($rc === 1 && strpos($out, 'HTTP 404') !== false, 'CLI news: Feed-Fehler werden je Feed gemeldet, Rückgabe 1');
[$rc, $out] = $cli('pending');
t($rc === 0 && trim($out) === '', 'CLI pending: ohne Wunsch aus der Zentrale passiert nichts');
[$rc, $out] = $cli('quatsch');
t($rc === 2 && strpos($out, 'Aufruf:') !== false, 'CLI: unbekannter Befehl → Rückgabe 2');
t(strpos((string)file_get_contents($root . '/tools/gamehub-import.php'), "PHP_SAPI !== 'cli'") !== false, 'CLI-Skript ist über den Browser nicht erreichbar');

// ---------- eingebauter PHP-Server: Seite und Zentrale ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if (!in_array($f, ["gamehub.php", "admin.php", "search.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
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
$token = fn(string $html) => preg_match('/name="_t" value="([0-9a-f]{48})"/', $html, $m) ? $m[1] : '';
$origin = ['Origin: http://127.0.0.1:' . $port];
$dbset = fn(string $k) => (string)site_db()->query("SELECT value FROM settings WHERE key = '" . $k . "'")->fetchColumn();
$resetRate();
try {
    // die Seiten rechnen mit der echten Uhr: Termine relativ zu heute setzen (sonst fallen sie irgendwann aus dem Fenster)
    foreach ([5 => 20, 6 => -10, 7 => 200] as $q => $tage) $db->prepare('UPDATE games SET rel_date = ? WHERE qid = ?')->execute([(int)gmdate('Ymd', time() + $tage * 86400), $q]);
    // Gast: Start, Suche, Spiel, Titelbild
    $r = http('GET', '/gamehub.php');
    $b = $r['body'];
    t($r['code'] === 200 && str_contains($b, 'GhostGames') && str_contains($b, 'nx-masonry') && preg_match('/cm-card sz-(s|m|l|xl)/', $b) && !str_contains($r['head'], 'GHOSTNODE='), 'gamehub.php: Gast sieht die Startseite im 4er-Raster, kein Cookie');
    t(str_contains($b, 'Spieldaten:') && str_contains($b, 'Wikidata') && str_contains($b, 'CC0'), 'Quellenangabe „Spieldaten: Wikidata (CC0)“');
    t(str_contains($b, 'class="gn-nav"') && str_contains($b, 'href="gamehub.php"'), 'Seitenmenü zeigt den GhostGames');
    t(str_contains($b, 'Neu &amp; demnächst') && str_contains($b, 'Zuletzt erschienen') && str_contains($b, 'Starfall Odyssey') && str_contains($b, 'Lunar Harvest Tales') && !str_contains($b, 'Distant Horizon Saga'), 'Karten „Neu & demnächst“ (nächste 60 Tage) und „Zuletzt erschienen“ (letzte 30 Tage)');
    t(!preg_match('~<img[^>]+src="https?://~i', $b) && !preg_match('~(steamstatic|akamai|wikimedia|wikidata\.org/[^"]*\.(jpg|png))~i', $b) && !preg_match('~<(link|script)[^>]+(href|src)="https?://~i', $b), 'Standard ohne externe Bilder/Skripte/Stile (Platzhalter-Grafik)');
    t(str_contains($b, 'Gratis-Spiele') && str_contains($b, 'GamerPower') && str_contains($b, 'href="https://www.gamerpower.com/"'), 'Gratis-Spiele-Karte nennt GamerPower mit Link');
    t(str_contains($r['head'], 'Content-Security-Policy') && str_contains($r['head'], "object-src 'none'"), 'CSP-Kopf gesetzt');
    t(!preg_match('/\son[a-z]+\s*=/i', preg_replace('/<(script|style)\b.*?<\/\1>/is', '', $b)) && !str_contains($b, 'style="') || str_contains($b, 'gh-mini'), 'keine Inline-Ereignis-Handler');
    $r = http('GET', '/gamehub.php?q=' . rawurlencode('zelda'));
    t($r['code'] === 200 && str_contains($r['body'], 'The Legend of Zelda') && str_contains($r['body'], 'Treffer') && str_contains($r['body'], 'href="gamehub.php?g=Q1"') && str_contains($r['body'], 'gh-cover'), 'Suche: Treffer mit Link und Platzhalter-Titelbild');
    $r = http('GET', '/gamehub.php?q=' . rawurlencode('<script>alert(1)</script>"\'') );
    t($r['code'] === 200 && !str_contains($r['body'], '<script>alert(1)') && str_contains($r['body'], '&lt;script&gt;'), 'Suchwort wird escaped zurückgegeben (kein XSS)');
    $r = http('GET', '/gamehub.php?q=' . rawurlencode("' OR 1=1 --") . '&platform=' . rawurlencode('1 OR 1=1') . '&year=abc&page=-3');
    t($r['code'] === 200 && str_contains($r['body'], 'Keine Spiele für diese Auswahl'), 'Einschleusungsversuche in der Adresse: 200 und „keine Treffer“, kein Fehler');
    foreach (['/gamehub.php?q[]=a&platform[]=1&g[]=Q1', '/gamehub.php?cover[]=1', '/gamehub.php?page[x]=2&sort[]=new'] as $arr) { $r = http('GET', $arr); if ($r['code'] !== 200 || str_contains($r['body'], 'Warning') || str_contains($r['body'], 'Fatal')) t(false, 'Listen-Parameter in der Adresse: ' . $arr . ' → ' . $r['code']); }
    t(true, 'Listen statt Text in der Adresse (?q[]=…, ?cover[]=…) liefern 200 ohne Fehlermeldung');
    $r = http('GET', '/gamehub.php?g=Q1');
    t($r['code'] === 200 && str_contains($r['body'], 'The Legend of Zelda: Breath of the Wild') && str_contains($r['body'], 'Nintendo Switch') && str_contains($r['body'], 'Action-Adventure') && str_contains($r['body'], 'USK 12') && str_contains($r['body'], 'https://www.zelda.com/breath-of-the-wild/') && str_contains($r['body'], 'wikidata.org/wiki/Q1'), 'Spiel Q1: Titel, Plattformen, Genre, USK, Website, Wikidata-Link');
    t(str_contains($r['body'], 'Unverwundbar im Hauptmenü') && str_contains($r['body'], '↑ ↑ ↓ ↓') && str_contains($r['body'], 'Cheatcode'), 'Spiel Q1: freigegebener Cheat sichtbar');
    t(!str_contains($r['body'], 'Zu allgemein') && !str_contains($r['body'], 'Zweiter Beitrag') && !str_contains($r['body'], 'Schnell 0'), 'abgelehnte/wartende Beiträge sind nicht öffentlich');
    t(str_contains($r['body'], 'Nur Einzelspieler bzw. Offline') && str_contains($r['body'], 'Zum Einreichen eines Beitrags bitte anmelden') && !str_contains($r['body'], 'name="body"'), 'Gast: Regeln sichtbar, kein Einreich-Formular');
    t(!str_contains($r['body'], 'gamehub.php?cover='), 'ohne Steam-Schalter: kein Bild-Link');
    $r = http('GET', '/gamehub.php?g=Q2');
    t(str_contains($r['body'], 'store.steampowered.com/app/620/') && str_contains($r['body'], 'gog.com/game/portal_2') && str_contains($r['body'], 'pcgamingwiki.com/wiki/Portal_2') && str_contains($r['body'], 'rel="noopener noreferrer nofollow"'), 'Spiel Q2: Links auf Steam, GOG, PCGamingWiki (nur Links, rel=noopener)');
    $r = http('GET', '/gamehub.php?g=Q4');
    t(str_contains($r['body'], 'nur ein Mehrspieler-Spiel'), 'Nur-Mehrspieler-Spiel: Hinweis beim Cheat-Bereich');
    foreach (['Q999999', 'Q12', 'abc', "Q1'", 'Q-1', ''] as $badg) { $r = http('GET', '/gamehub.php?g=' . rawurlencode($badg)); if ($r['code'] !== 404 && !($badg === 'Q12')) t(false, 'ungültige Spiel-Adresse „' . $badg . '“ → 404'); }
    t(http('GET', '/gamehub.php?g=Q999999')['code'] === 404 && http('GET', '/gamehub.php?g=abc')['code'] === 404, 'unbekannte/ungültige Spiel-Adresse: 404');
    $r = http('GET', '/gamehub.php?cover=2');
    t($r['code'] === 200 && str_contains($r['head'], 'image/svg+xml') && str_contains($r['body'], '<svg') && str_contains($r['head'], 'Cache-Control: public') && str_contains($r['head'], "default-src 'none'") && str_contains($r['head'], 'nosniff'), 'Titelbild ohne Schalter: Platzhalter-SVG, kein Abruf bei Steam');
    $r = http('GET', '/gamehub.php?cover=' . rawurlencode('2; rm -rf'));
    t($r['code'] === 200 && str_contains($r['head'], 'image/svg+xml'), 'Titelbild mit Unsinn in der Adresse: harmloses Platzhalter-SVG');
    $r = http('GET', '/search.php?q=zelda&json=1');
    t($r['code'] === 200 && str_contains($r['body'], 'gamehub.php?g=Q1') && str_contains($r['body'], 'Spiel'), 'Suche der Seite (search.php) findet Spiele des GhostGamess');

    // ---------- Emulatoren & Mods (öffentlich, nur Unbedenkliches) ----------
    $r = http('GET', '/gamehub.php?ansicht=emulatoren');
    $em = preg_match('~<main\b.*?</main>~s', $r['body'], $mm) ? $mm[0] : '';
    t($r['code'] === 200 && $em !== '' && str_contains($em, '<h1') && str_contains($em, 'Emulatoren &amp; Mods') && !str_contains($r['head'], 'GHOSTNODE='), 'Emulatoren & Mods: Gast sieht die Ansicht, kein Cookie');
    t(str_contains($r['body'], 'property="og:title" content="Emulatoren &amp; Mods · GhostGames"') && str_contains($r['body'], '<title>Emulatoren &amp; Mods · GhostNode</title>'), 'Emulatoren & Mods: Titel und OG-Titel');
    t(str_contains($em, 'nx-masonry') && substr_count($em, '<h3 class="gh-emu"') === count(gh_emu_data()['emulators']) && preg_match('/cm-card sz-s/', $em) === 1, 'Emulatoren & Mods: je Emulator eine Karte im 4er-Raster');
    foreach (['mGBA', 'Dolphin', 'Cemu', 'melonDS', 'PCSX2', 'PPSSPP', 'RetroArch', 'ScummVM', 'UKMM', 'Second Wind', 'Relics of the Past', 'FPS++', 'Stand geprüft am'] as $w) if (!str_contains($em, $w)) t(false, 'Emulatoren & Mods: „' . $w . '“ fehlt');
    t(str_contains($em, 'Was ist erlaubt?') && str_contains($em, 'keine Rechtsberatung') && str_contains($em, '§ 69d UrhG') && str_contains($em, 'Spielstände alter Module sichern'), 'Emulatoren & Mods: Kästen „Was ist erlaubt?“ und „Spielstände sichern“');
    t(str_contains($em, 'Mods: was geht, was nicht?') && str_contains($em, 'C-159/23') && str_contains($em, 'I ZR 157/21') && str_contains($em, 'Konto gesperrt') && substr_count($em, 'keine Rechtsberatung') === 2, 'Emulatoren & Mods: Kasten „Mods: was geht, was nicht?“ mit Urteil und Hinweis „keine Rechtsberatung“');
    preg_match_all('~<a\b([^>]*)>~', $em, $am);
    $badLink = []; $nExt = 0;
    foreach ($am[1] as $attr) {
        $href = preg_match('~\bhref="([^"]*)"~', $attr, $h) ? html_entity_decode($h[1]) : '';
        if (str_starts_with($href, '#') || preg_match('~^(gamehub|admin)\.php~', $href)) continue;
        $nExt++;
        if (parse_url($href, PHP_URL_SCHEME) !== 'https' || !in_array(parse_url($href, PHP_URL_HOST), GH_EMU_HOSTS, true) || !str_contains($attr, 'rel="noopener noreferrer"') || preg_match('~[?&](ref|tag|aff|utm_)~i', $href)) $badLink[] = $href;
    }
    t($nExt >= 13 && !$badLink, 'Emulatoren & Mods: alle fremden Links https, auf der Erlaubt-Liste, rel=noopener, ohne Partner-Parameter' . ($badLink ? ' – ' . implode(' ', $badLink) : ''));
    t(substr_count($em, 'US-Anbieter, CLOUD Act') === substr_count($em, 'href="https://github.com/'), 'Emulatoren & Mods: jeder GitHub-Link trägt den US-Anbieter-Hinweis');
    // „ROM“ und „BIOS“ kommen nur in den zwei erlaubten Sätzen vor
    $plain = html_entity_decode(strip_tags($em) . ' ' . implode(' ', array_column(gh_emu_data()['emulators'], 'url')));
    $plain = str_replace(['Fertige ROMs aus dem Netz sind nicht erlaubt', 'BIOS von der eigenen Konsole nötig'], '', $plain);
    $hit = preg_match('~\b(ROMs?|ISOs?|BIOS)\b|prod\.keys|keys\.txt|title\s?key|Schlüssel(n)?\b|Firmware|Modchip|Mod-Chip|Dumpling|dumpen|Kopierschutz|Yuzu|Ryujinx|Suyu|Citra|DuckStation|Torrent|€|\$\s?\d|Affiliate|Amazon|eBay~iu', $plain, $hm);
    t(!$hit, 'Emulatoren & Mods: keine verbotenen Wörter' . ($hit ? ' – „' . $hm[0] . '“' : ''));
    t(!preg_match('~<(img|script|link|iframe|video|source)\b[^>]+(src|href)="(https?:)?//~i', $r['body']) && !preg_match('/\son[a-z]+\s*=/i', $em) && !str_contains($em, '<script') && !str_contains($em, '<form'), 'Emulatoren & Mods: nichts von fremden Servern, kein Inline-Skript, ohne JavaScript nutzbar');
    t(str_contains(http('GET', '/gamehub.php')['body'], 'href="gamehub.php?ansicht=emulatoren"') && str_contains($em, 'aria-current="page">Emulatoren &amp; Mods<'), 'GhostGames: Umschalter „Spiele / Emulatoren & Mods“');
    foreach (['Emulator', 'mGBA', 'cemu', 'Second Wind', 'Action Replay'] as $sq) {
        $s = json_decode(http('GET', '/search.php?q=' . rawurlencode($sq) . '&json=1')['body'], true);
        t(in_array('gamehub.php?ansicht=emulatoren', array_column($s['items'] ?? [], 'h'), true), 'Suche findet „Emulatoren & Mods“ bei „' . $sq . '“');
    }

    // Anmeldung, Formulare, CSRF
    $ja = $login('a'); $jb = $login('b'); $jm = $login('mod');
    $r = http('GET', '/gamehub.php?g=Q1', $ja);
    $tk = $token($r['body']);
    t($tk !== '' && str_contains($r['body'], 'name="body"') && str_contains($r['body'], 'name="offline"') && str_contains($r['body'], 'Beitrag einreichen') && str_contains($r['body'], 'name="_csrf"'), 'angemeldet: Einreich-Formular mit beiden Schlüsseln (_t, _csrf)');
    $post = ['action' => 'cheat_submit', 'g' => 'Q1', '_t' => $tk, 'kind' => 'code', 'title' => 'HTTP-Beitrag <b>x</b>', 'body' => 'Eingabe: <script>alert(1)</script> & "Anführung"', 'platform' => 'PC', 'version' => '', 'offline' => '1'];
    $r = http('POST', '/gamehub.php', $ja, $post, $origin, false);
    t($r['code'] === 403, 'POST ohne CSRF-Kopf/-Feld (_csrf): 403');
    $r = http('POST', '/gamehub.php', $ja, ['_t' => ''] + $post, $origin);
    t($r['code'] === 403 && str_contains($r['body'], 'abgelehnt'), 'POST ohne Formular-Schlüssel (_t): 403');
    $r = http('POST', '/gamehub.php', $ja, $post, ['Origin: https://evil.example']);
    t($r['code'] === 403, 'POST von fremder Herkunft: 403');
    $r = http('POST', '/gamehub.php', '', $post, $origin);
    t(in_array($r['code'], [302, 303, 403], true), 'POST ohne Anmeldung: nicht angenommen');
    t((int)$db->query("SELECT COUNT(*) FROM cheats WHERE title LIKE 'HTTP-Beitrag%'")->fetchColumn() === 0, 'abgelehnte POSTs haben nichts gespeichert');
    $resetRate();
    $r = http('POST', '/gamehub.php', $ja, $post, $origin);
    t($r['code'] === 303 && str_contains($r['head'], 'gamehub.php?g=Q1#cheats'), 'Einreichen über die Seite: Weiterleitung (Post/Redirect/Get)');
    $hid = (int)$db->query("SELECT id FROM cheats WHERE title LIKE 'HTTP-Beitrag%'")->fetchColumn();
    t($hid > 0 && gh_cheat($hid)['status'] === 'pending', 'Beitrag über die Seite eingereicht (pending)');
    $r = http('GET', '/gamehub.php?g=Q1', $ja);
    t(str_contains($r['body'], 'Dein Beitrag wartet auf die Prüfung'), 'Rückmeldung nach dem Einreichen (Flash)');
    $r = http('GET', '/gamehub.php?g=Q1');
    t(!str_contains($r['body'], 'HTTP-Beitrag'), 'Gast sieht den wartenden Beitrag nicht');
    $r = http('GET', '/gamehub.php', $ja);
    t(!str_contains($r['body'], 'id="pruefung"') && !str_contains($r['body'], 'Freigeben') && str_contains($r['body'], 'Meine Merkliste') && str_contains($r['body'], 'Meine Beiträge') && str_contains($r['body'], 'HTTP-Beitrag'), 'Mitglied: keine Prüf-Karte, aber „Meine Beiträge“ und Merkliste');
    // Moderation über die Seite
    $r = http('GET', '/gamehub.php', $jm);
    $tkm = $token($r['body']);
    t(str_contains($r['body'], 'id="pruefung"') && str_contains($r['body'], 'HTTP-Beitrag') && str_contains($r['body'], '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($r['body'], '<script>alert(1)'), 'Moderation: Prüf-Karte zeigt den Beitrag, HTML wird escaped');
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'cheat_moderate', 'id' => $hid, 'decision' => 'approve', '_t' => $tk], $origin);
    t($r['code'] === 303 && gh_cheat($hid)['status'] === 'pending', 'Freigeben als Mitglied (ohne Recht): wird abgelehnt, Beitrag bleibt wartend');
    $r = http('POST', '/gamehub.php', $jm, ['action' => 'cheat_moderate', 'id' => $hid, 'decision' => 'approve', '_t' => $tkm], $origin);
    t($r['code'] === 303 && gh_cheat($hid)['status'] === 'approved', 'Freigeben als Moderation: freigegeben');
    $r = http('GET', '/gamehub.php?g=Q1');
    t(str_contains($r['body'], 'HTTP-Beitrag &lt;b&gt;x&lt;/b&gt;') && str_contains($r['body'], '&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;Anführung&quot;') && !str_contains($r['body'], '<script>alert(1)') && !str_contains($r['body'], 'HTTP-Beitrag <b>'), 'öffentlich: Text nur als escapter Text/Codeblock (<pre>)');
    t(str_contains($r['body'], '<pre data-no-i18n>') && !preg_match('~<a [^>]*href="[^"]*evil~i', $r['body']), 'Cheat als Codeblock, keine fremden Links');
    $r = http('GET', '/gamehub.php?g=Q1', $jb); $tkb = $token($r['body']);
    t(str_contains($r['body'], 'Funktioniert') && str_contains($r['body'], 'Melden'), 'andere angemeldete Person sieht „Funktioniert / Melden“');
    $r = http('POST', '/gamehub.php', $jb, ['action' => 'cheat_vote', 'g' => 'Q1', 'id' => $hid, 'works' => '1', '_t' => $tkb], $origin);
    t($r['code'] === 303 && (int)gh_cheat($hid)['v_yes'] === 1, 'Abstimmen über die Seite');
    $r = http('POST', '/gamehub.php', $jb, ['action' => 'cheat_report', 'g' => 'Q1', 'id' => $hid, 'reason' => 'Test-Meldung', '_t' => $tkb], $origin);
    t($r['code'] === 303 && (int)gh_cheat($hid)['reports'] === 1, 'Melden über die Seite');
    // Panik
    set_setting('discord_nsfw_off', '1');
    $r = http('GET', '/gamehub.php?g=Q1', $ja);
    t(str_contains($r['body'], 'Not-Aus ist an') && !str_contains($r['body'], 'name="body"'), 'bei Not-Aus: statt Formular ein Hinweis, Lesen bleibt möglich');
    $r = http('POST', '/gamehub.php', $ja, ['action' => 'cheat_vote', 'g' => 'Q1', 'id' => $hid, 'works' => '0', '_t' => $tk], $origin);
    $r2 = http('GET', '/gamehub.php?g=Q1', $ja);
    t($r['code'] === 303 && str_contains($r2['body'], 'Not-Aus') && (int)gh_cheat($hid)['v_no'] === 0, 'bei Not-Aus: Abstimmen wird abgewiesen');
    set_setting('discord_nsfw_off', '0');
    // Merken
    $r = http('GET', '/gamehub.php?g=Q3', $ja); $tk = $token($r['body']);
    t(str_contains($r['body'], 'Merken'), 'angemeldet: „Merken“-Knopf');
    http('POST', '/gamehub.php', $ja, ['action' => 'watch', 'g' => 'Q3', '_t' => $tk], $origin);
    t(gh_watching($U['a'], 3), 'Merken über die Seite');
    $r = http('GET', '/gamehub.php', $ja);
    t(str_contains($r['body'], 'Die Siedler') && str_contains($r['body'], 'gemerkt'), 'Karte „Meine Merkliste“ zeigt das Spiel');
    // Steam-Schalter an → Bild-Link (der Abruf selbst ist in diesem Prozess nicht erreichbar; der Server holt im Test nichts)
    set_setting('gh_steam_covers', '1');
    $r = http('GET', '/gamehub.php?g=Q2');
    t(str_contains($r['body'], 'src="gamehub.php?cover=2"') && !preg_match('~<img[^>]+src="https?://~i', $r['body']), 'Schalter „Steam-Titelbilder“ an: Bild kommt von der eigenen Seite (gamehub.php?cover=…), nie direkt von Steam');
    $r = http('GET', '/gamehub.php?g=Q1');
    t(!str_contains($r['body'], 'gamehub.php?cover=1'), 'Spiel ohne Steam-Kennung: weiter Platzhalter');
    set_setting('gh_steam_covers', '0');
    $r = http('GET', '/gamehub.php?g=Q2', $login('mod'));
    t(str_contains($r['body'], 'Titelbild verwalten') && str_contains($r['body'], 'name="action" value="cover_upload"') && str_contains($r['body'], 'enctype="multipart/form-data"') && str_contains($r['body'], 'name="credit"'), 'Moderation: „Titelbild verwalten“ mit Upload-Formular und Pflicht-Quellenzeile');
    $r = http('GET', '/gamehub.php?g=Q2', $login('a'));
    t(!str_contains($r['body'], 'Titelbild verwalten') && !str_contains($r['body'], 'cover_upload'), 'Mitglied und Gast sehen kein Upload-Formular');
    t(!str_contains(http('GET', '/gamehub.php?g=Q2')['body'], 'cover_upload'), 'Gast: kein Upload-Formular');
    $r = http('POST', '/gamehub.php', $login('a'), ['action' => 'cover_upload', 'g' => 'Q2', 'credit' => 'x y z', '_t' => $token(http('GET', '/gamehub.php?g=Q2', $login('a'))['body'])], $origin);
    t($r['code'] === 303 && !gh_cover_up_exists(2), 'Upload als Mitglied über die Seite: abgewiesen, nichts gespeichert');

    // Zentrale
    $jadm = $login('adm');
    $r = http('GET', '/admin.php?tab=gamehub', $jadm);
    t($r['code'] === 200 && str_contains($r['body'], 'Import starten') && str_contains($r['body'], 'Steam-Titelbilder') && str_contains($r['body'], 'News-Feeds') && str_contains($r['body'], 'Prüf-Warteschlange') && str_contains($r['body'], 'Kurzhilfe'), 'Admin → GhostGames: Import, Schalter, Feeds, Warteschlange, Kurzhilfe');
    t(str_contains($r['body'], 'US-Anbieter') && str_contains($r['body'], 'CLOUD Act'), 'Steam-Schalter nennt den Grund (US-Anbieter, CLOUD Act)');
    $adminPost = fn(string $jar, array $p) => http('POST', '/admin.php', $jar, ['tab' => 'gamehub'] + $p, $origin);
    $r = $adminPost($jadm, ['action' => 'gh_settings', 'covers' => '1', 'gog_covers' => '1', 'commons_covers' => '1', 'giveaways' => '1']);
    t(in_array($r['code'], [200, 302, 303], true) && $dbset('gh_steam_covers') === '1' && $dbset('gh_gog_covers') === '1' && $dbset('gh_commons_covers') === '1' && $dbset('gh_giveaways') === '1', 'Admin speichert die Schalter (Steam, GOG, Commons, Gratis-Spiele)');
    $r = http('GET', '/admin.php?tab=gamehub', $jadm);
    t(str_contains($r['body'], 'GOG-Titelbilder') && str_contains($r['body'], 'CD PROJEKT, Polen – EU') && str_contains($r['body'], 'Wikimedia Commons') && str_contains($r['body'], 'US-Stiftung, CLOUD Act') && substr_count($r['body'], 'name="gog_covers" value="1" checked') === 1, 'Admin: GOG-/Commons-Schalter mit Anbieter und Land (EU bzw. US-Stiftung, CLOUD Act), Zustand sichtbar');
    $adminPost($jadm, ['action' => 'gh_settings', 'giveaways' => '1']);
    t($dbset('gh_gog_covers') === '0' && $dbset('gh_commons_covers') === '0' && $dbset('gh_steam_covers') === '0', 'Admin: ohne Häkchen sind alle Bild-Schalter aus');
    $r = $adminPost($jadm, ['action' => 'gh_feeds', 'feed_name' => ['PCG', 'Neu'], 'feed_url' => [$f1, 'http://unsicher.example/x'], 'feed_lang' => ['de', 'de'], 'feed_on' => [0 => '1', 1 => '1']]);
    t(!in_array('http://unsicher.example/x', array_column(json_decode($dbset('gh_feeds') ?: '[]', true), 'url'), true) && str_contains(urldecode($r['head']), 'error=') && str_contains(urldecode($r['head']), 'https'), 'Admin: unsichere Feed-Adresse (http) wird abgelehnt (Fehlermeldung, nichts gespeichert)');
    $r = $adminPost($jadm, ['action' => 'gh_feeds', 'feed_name' => ['PCG', 'GOL'], 'feed_url' => [$f1, $f2], 'feed_lang' => ['de', 'en'], 'feed_on' => [0 => '1', 1 => '1']]);
    $saved = json_decode($dbset('gh_feeds'), true);
    t(is_array($saved) && count($saved) === 2 && $saved[1]['name'] === 'GOL', 'Admin: Feed-Liste gespeichert');
    $r = $adminPost($jadm, ['action' => 'gh_import']);
    t($dbset('gh_import_req') !== '', 'Admin: „Import starten“ merkt den Wunsch vor');
    $jm2 = $login('mod');
    $r = http('GET', '/admin.php?tab=gamehub', $jm2);
    t($r['code'] === 200 && str_contains($r['body'], 'Prüf-Warteschlange') && !str_contains($r['body'], 'Import starten') && !str_contains($r['body'], 'News-Feeds'), 'Moderation sieht nur die Warteschlange, keine System-Karten');
    set_setting('gh_import_req', ''); set_setting('gh_steam_covers', '0');
    $r = $adminPost($jm2, ['action' => 'gh_import']);
    t($r['code'] === 403 && $dbset('gh_import_req') === '', 'Moderation darf keinen Import anfordern (403)');
    $r = $adminPost($jm2, ['action' => 'gh_settings', 'covers' => '1']);
    t($r['code'] === 403 && $dbset('gh_steam_covers') === '0', 'Moderation darf keine Schalter ändern (403)');
    $jb2 = $login('b');
    $r = http('GET', '/admin.php?tab=gamehub', $jb2);
    t(!str_contains($r['body'], 'Import starten') && !str_contains($r['body'], 'Prüf-Warteschlange'), 'Mitglied ohne Recht sieht den Bereich nicht');
    $r = $adminPost($jb2, ['action' => 'gh_settings', 'covers' => '1']);
    t($r['code'] === 403, 'Mitglied ohne Recht: Aktion 403');
    $r = http('POST', '/admin.php', $jadm, ['tab' => 'gamehub', 'action' => 'gh_settings', 'covers' => '1'], ['Origin: https://evil.example']);
    t($r['code'] === 403, 'Admin-Aktion von fremder Herkunft: 403');

    // Cheats-JSON über die Seite (nur Moderation)
    $jm3 = $login('mod'); $jb3 = $login('b');
    $r = http('GET', '/gamehub.php', $jb3);
    t(!str_contains($r['body'], 'cio_check') && !str_contains($r['body'], 'Cheats importieren'), 'Mitglied: keine Import-Karte');
    $r = http('GET', '/gamehub.php?export=cheats', $jb3);
    t($r['code'] === 403 && !str_contains($r['body'], 'ghostnode-cheats-v1'), 'Export als Mitglied: 403');
    t(http('GET', '/gamehub.php?export=cheats')['code'] === 403, 'Export als Gast: 403');
    $r = http('GET', '/gamehub.php?export=cheats&g=Q3', $jm3);
    t($r['code'] === 200 && str_contains($r['head'], 'application/json') && str_contains($r['head'], 'attachment') && str_contains($r['head'], 'nosniff') && str_contains($r['body'], 'Freigegebener Tipp'), 'Export als Moderation: JSON-Download mit nosniff');
    $r = http('GET', '/gamehub.php', $jm3);
    $tk = $token($r['body']);
    t(str_contains($r['body'], 'Cheats importieren') && str_contains($r['body'], 'name="action" value="cio_check"') && $tk !== '', 'Moderation: Import-Karte mit Formular');
    $json = $cj([$row(['game' => ['qid' => 'Q5'], 'title' => 'Seiten-Import', 'text' => 'Im Menü zweimal links drücken.']), $row(['game' => ['qid' => 'Q4']])], 'Seitentest');
    $r = http('POST', '/gamehub.php', $jb3, ['action' => 'cio_check', 'json' => $json, '_t' => $tk], $origin);
    t((int)$db->query("SELECT COUNT(*) FROM cheats WHERE title = 'Seiten-Import'")->fetchColumn() === 0 && !str_contains($r['body'], 'Vorschau –'), 'Prüfen als Mitglied: nichts passiert');
    $r = http('POST', '/gamehub.php', $jm3, ['action' => 'cio_check', 'json' => $json, '_t' => $tk], $origin, false);
    t($r['code'] === 403, 'Prüfen ohne CSRF: 403');
    $r = http('POST', '/gamehub.php', $jm3, ['action' => 'cio_check', 'json' => $json, '_t' => $tk], ['Origin: https://evil.example']);
    t($r['code'] === 403, 'Prüfen von fremder Herkunft: 403');
    $r = http('POST', '/gamehub.php', $jm3, ['action' => 'cio_check', 'json' => $json, '_t' => $tk], $origin);
    $r = http('GET', '/gamehub.php', $jm3);
    t(str_contains($r['body'], 'Vorschau –') && str_contains($r['body'], 'Seitentest') && str_contains($r['body'], '1 neu') && str_contains($r['body'], 'Mehrspieler') && (int)$db->query("SELECT COUNT(*) FROM cheats WHERE title = 'Seiten-Import'")->fetchColumn() === 0, 'Vorschau: 1 neu, 1 abgelehnt (Mehrspieler); noch nichts gespeichert');
    preg_match('/name="token" value="([0-9a-f]{32})"/', $r['body'], $mt); $ctok = $mt[1] ?? '';
    $tk2 = $token($r['body']);
    t($ctok !== '' && is_file(DATA_DIR . '/cache/gamehub-cio-' . $ctok . '.json'), 'Vorschau: Zwischenspeicher mit zufälligem Namen');
    $r = http('POST', '/gamehub.php', $jm3, ['action' => 'cio_run', 'token' => '../../etc/passwd', '_t' => $tk2], $origin);
    t((int)$db->query("SELECT COUNT(*) FROM cheats WHERE title = 'Seiten-Import'")->fetchColumn() === 0, 'Importieren mit erfundener Vorschau-Nummer: nichts');
    $r = http('POST', '/gamehub.php', $jb3, ['action' => 'cio_run', 'token' => $ctok, '_t' => $tk2], $origin);
    t((int)$db->query("SELECT COUNT(*) FROM cheats WHERE title = 'Seiten-Import'")->fetchColumn() === 0, 'Importieren als Mitglied mit fremder Vorschau-Nummer: nichts');
    $r = http('POST', '/gamehub.php', $jm3, ['action' => 'cio_run', 'token' => $ctok, '_t' => $tk2], $origin);
    $row2 = $db->query("SELECT * FROM cheats WHERE title = 'Seiten-Import'")->fetch(PDO::FETCH_ASSOC);
    t($row2 && $row2['status'] === 'pending' && (int)$row2['import_id'] > 0 && !is_file(DATA_DIR . '/cache/gamehub-cio-' . $ctok . '.json'), 'Importieren: Beitrag in der Warteschlange, Zwischenspeicher gelöscht');
    $r = http('GET', '/gamehub.php', $jm3);
    t(str_contains($r['body'], 'Importe') && str_contains($r['body'], 'Import rückgängig'), 'Liste der Importe mit „Import rückgängig“');
    $r = http('POST', '/gamehub.php', $jb3, ['action' => 'cio_undo', 'id' => (string)$row2['import_id'], '_t' => $tk2], $origin);
    t((int)$db->query("SELECT COUNT(*) FROM cheats WHERE title = 'Seiten-Import'")->fetchColumn() === 1, 'Rückgängig als Mitglied: nichts');
    $r = http('POST', '/gamehub.php', $jm3, ['action' => 'cio_undo', 'id' => (string)$row2['import_id'], '_t' => $tk2], $origin);
    t((int)$db->query("SELECT COUNT(*) FROM cheats WHERE title = 'Seiten-Import'")->fetchColumn() === 0, 'Rückgängig als Moderation: Beitrag weg');
    set_setting('discord_nsfw_off', '1');
    $r = http('POST', '/gamehub.php', $jm3, ['action' => 'cio_check', 'json' => $json, '_t' => $tk2], $origin);
    $r = http('GET', '/gamehub.php', $jm3);
    $mt2 = preg_match('/name="token" value="([0-9a-f]{32})"/', $r['body'], $mm) ? $mm[1] : '';
    if ($mt2 !== '') http('POST', '/gamehub.php', $jm3, ['action' => 'cio_run', 'token' => $mt2, '_t' => $token($r['body'])], $origin);
    t((int)$db->query("SELECT COUNT(*) FROM cheats WHERE title = 'Seiten-Import'")->fetchColumn() === 0, 'Panik: Import über die Seite gesperrt');
    set_setting('discord_nsfw_off', '0');
    @array_map('unlink', glob(DATA_DIR . '/cache/gamehub-cio-*.json') ?: []);
} finally {
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
}

// ---------- Titelbild vom Server (Steam, nur mit Schalter) ----------
set_setting('gh_steam_covers', '1');
$jpeg = (function () { $im = imagecreatetruecolor(460, 215); imagefill($im, 0, 0, imagecolorallocate($im, 20, 60, 120)); ob_start(); imagejpeg($im, null, 70); imagedestroy($im); return ob_get_clean(); })();
$NET['cover'] = ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => $jpeg, 'error' => ''];
$prevHttp = $GLOBALS['__net_http'];
$GLOBALS['__net_http'] = function ($m, $u, $ip, $h, $b) use ($prevHttp, &$NET) { if (parse_url($u, PHP_URL_HOST) === 'cdn.akamai.steamstatic.com') { $NET['calls'][] = [$m, $u, '']; return $NET['cover']; } return $prevHttp($m, $u, $ip, $h, $b); };
@unlink(DATA_DIR . '/cache/gamehub_cover_budget.json');
$c0 = count($NET['calls']); [$ct, $body] = gh_cover_response(2);
t($ct === 'image/jpeg' && $body === $jpeg && substr($NET['calls'][$c0][1], 0, 59) === 'https://cdn.akamai.steamstatic.com/steam/apps/620/header.jp' && is_file(gh_cover_dir() . '/620.jpg'), 'Steam-Bild: der Server holt es einmal (feste Adresse, App-ID 620) und speichert es lokal');
$c1 = count($NET['calls']); [$ct, $body] = gh_cover_response(2);
t($ct === 'image/jpeg' && count($NET['calls']) === $c1, 'zweiter Aufruf kommt aus dem lokalen Speicher (kein neuer Abruf)');
@unlink(gh_cover_dir() . '/620.jpg'); $NET['cover'] = ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html>', 'error' => ''];
[$ct] = gh_cover_response(2);
t($ct === 'image/svg+xml' && !is_file(gh_cover_dir() . '/620.jpg') && is_file(gh_cover_dir() . '/620.none'), 'falscher Inhaltstyp: nichts gespeichert, Platzhalter, Fehlschlag wird 7 Tage nicht wiederholt');
$c2 = count($NET['calls']); gh_cover_response(2);
t(count($NET['calls']) === $c2, 'nach Fehlschlag: kein erneuter Abruf');
@unlink(gh_cover_dir() . '/620.none'); $NET['cover'] = ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => str_repeat('A', 2000000), 'error' => ''];
[$ct] = gh_cover_response(2);
t($ct === 'image/svg+xml' && !is_file(gh_cover_dir() . '/620.jpg'), 'zu große Antwort: nichts gespeichert');
@unlink(gh_cover_dir() . '/620.none'); $NET['cover'] = ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => 'kein bild' . str_repeat('x', 800), 'error' => ''];
[$ct] = gh_cover_response(2);
t($ct === 'image/svg+xml' && !is_file(gh_cover_dir() . '/620.jpg'), 'Inhalt ist kein JPEG: nichts gespeichert');
set_setting('gh_steam_covers', '0'); @unlink(gh_cover_dir() . '/620.none'); $c3 = count($NET['calls']); [$ct] = gh_cover_response(2);
t($ct === 'image/svg+xml' && count($NET['calls']) === $c3, 'Schalter aus: nie ein Abruf bei Steam');
t(gh_covers_on() === false && strpos(strtolower((string)file_get_contents($root . '/inc/modules/gamehub.php')), 'steamstatic.com/steam/apps/') !== false && substr_count((string)file_get_contents($root . '/inc/modules/gamehub.php'), "net_fetch('https://cdn.akamai.steamstatic.com") === 1 && substr_count((string)file_get_contents($root . '/gamehub.php'), 'steamstatic') === 0, 'der Steam-Abruf steht nur an einer Stelle im Server-Code (net_fetch) und nie in der Seite');

// ---------- Weitere Bildquellen: Upload der Moderation, GOG, Wikimedia Commons (Reihenfolge, Schalter, Fehlerfälle) ----------
$mkimg = function (string $type, int $w, int $h): string { $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 200, 90, 30)); imagefilledellipse($im, (int)($w / 2), (int)($h / 2), (int)($w / 2), (int)($h / 2), imagecolorallocate($im, 20, 200, 120));
    ob_start(); $type === 'png' ? imagepng($im) : ($type === 'gif' ? imagegif($im) : imagejpeg($im, null, 80)); imagedestroy($im); return ob_get_clean(); };
$up = fn(string $p) => ['tmp_name' => $p, 'error' => UPLOAD_ERR_OK, 'name' => basename($p), 'size' => (int)filesize($p)];
$GLOBALS['__gm_test_upload'] = true;
$resetRate = fn() => array_map('unlink', glob(DATA_DIR . '/nexuswarn/rate_*') ?: []);
$wipeCovers = function () { foreach (glob(gh_cover_dir() . '/*') ?: [] as $f) @unlink($f); @unlink(DATA_DIR . '/cache/gamehub_cover_budget.json'); };
foreach (['gh_steam_covers', 'gh_gog_covers', 'gh_commons_covers'] as $k) set_setting($k, '0');
$wipeCovers();
file_put_contents($tmp . '/c.png', $mkimg('png', 1400, 700)); file_put_contents($tmp . '/c.jpg', $mkimg('jpg', 640, 300)); file_put_contents($tmp . '/c.gif', $mkimg('gif', 300, 200));
file_put_contents($tmp . '/c.txt', '<?php echo 1; ?>'); file_put_contents($tmp . '/big.jpg', $mkimg('jpg', 300, 200) . str_repeat('A', GH_COVER_UPLOAD_MAX + 10)); file_put_contents($tmp . '/tiny.png', $mkimg('png', 40, 20));
$resetRate();
t(throws(fn() => gh_cover_upload($u('a'), 2, 'Quelle Test', $up($tmp . '/c.png')), 'Recht', GhRule::class) && throws(fn() => gh_cover_upload(null, 2, 'Quelle Test', $up($tmp . '/c.png')), 'anmelden') && !gh_cover_up_exists(2), 'Upload: Mitglied ohne Recht und Gast abgewiesen, nichts gespeichert');
t((int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Aktion verweigert' AND detail LIKE '%Titelbild hochladen%'")->fetchColumn() >= 1, 'Upload ohne Recht steht im Protokoll');
t(throws(fn() => gh_cover_upload($u('mod'), 2, 'Quelle Test', $up($tmp . '/c.txt')), 'PNG, JPEG') && throws(fn() => gh_cover_upload($u('mod'), 2, 'Quelle Test', $up($tmp . '/c.gif')), 'PNG, JPEG')
    && throws(fn() => gh_cover_upload($u('mod'), 2, 'Quelle Test', $up($tmp . '/big.jpg')), 'zu groß') && throws(fn() => gh_cover_upload($u('mod'), 2, 'Quelle Test', $up($tmp . '/tiny.png')), 'unpassende Größe')
    && throws(fn() => gh_cover_upload($u('mod'), 2, 'Quelle Test', null), 'wählen') && throws(fn() => gh_cover_upload($u('mod'), 999999, 'Quelle Test', $up($tmp . '/c.png')), 'Spiel'), 'Upload: Text, GIF, über 5 MB, zu klein, fehlend, unbekanntes Spiel abgelehnt');
t(throws(fn() => gh_cover_upload($u('mod'), 2, '', $up($tmp . '/c.png')), 'Quelle') && throws(fn() => gh_cover_upload($u('mod'), 2, "  \n ", $up($tmp . '/c.png')), 'Quelle') && !gh_cover_up_exists(2), 'Upload: Quellenzeile ist Pflicht');
$GLOBALS['__gm_test_upload'] = false;
t(throws(fn() => gh_cover_upload($u('mod'), 2, 'Quelle Test', $up($tmp . '/c.png')), 'fehlgeschlagen') && !gh_cover_up_exists(2), 'Upload: nur echte HTTP-Uploads (is_uploaded_file)');
$GLOBALS['__gm_test_upload'] = true;
// Attrappe für GOG, Steam und Commons (nie echtes Netz)
$CV = ['gog_catalog' => '', 'gog_img' => ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => '', 'error' => ''], 'steam' => ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => $jpeg, 'error' => ''],
    'thumb' => ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => '', 'error' => ''], 'orig' => ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => '', 'error' => ''], 'log' => []];
$CV['gog_img']['body'] = $mkimg('png', 1400, 700); $CV['thumb']['body'] = $mkimg('jpg', 500, 300); $CV['orig']['body'] = $mkimg('png', 3000, 1500);
$GLOBALS['__net_http'] = function ($m, $u, $ip, $h, $b) use ($prevHttp, &$CV, &$NET) {
    $host = (string)parse_url($u, PHP_URL_HOST);
    if (in_array($host, ['catalog.gog.com', 'cdn.akamai.steamstatic.com', 'upload.wikimedia.org'], true) || str_ends_with($host, 'gog-statics.com') || $host === 'images.gog-statics.com.evil.example') {
        $CV['log'][] = $host . (str_contains($u, '/thumb/') ? ' thumb' : ($host === 'upload.wikimedia.org' ? ' orig' : '')) . ' ' . $u;
        if ($host === 'catalog.gog.com') return $CV['gog_catalog'] instanceof Closure ? ($CV['gog_catalog'])($u) : ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => $CV['gog_catalog'], 'error' => ''];
        if (str_ends_with($host, 'gog-statics.com')) return $CV['gog_img'];
        if ($host === 'cdn.akamai.steamstatic.com') return $CV['steam'];
        return str_contains($u, '/thumb/') ? $CV['thumb'] : $CV['orig'];
    }
    return $prevHttp($m, $u, $ip, $h, $b);
};
$h64 = str_repeat('ab', 32);
$cat = fn(array $products) => json_encode(['products' => $products, 'productCount' => count($products)]);
// 1. Upload (Moderation)
$resetRate();
foreach (['gh_steam_covers', 'gh_gog_covers', 'gh_commons_covers'] as $k) set_setting($k, '1');
$db->exec("UPDATE games SET img_wd = 'Portal 2 logo.png' WHERE qid = 2");
gh_cover_upload($u('mod'), 2, 'Pressekit <b>Valve</b> & "Co"', $up($tmp . '/c.png'));
$upf = gh_cover_up_file(2);
$ib = (string)file_get_contents($upf); $ii = getimagesizefromstring($ib);
t(gh_cover_up_exists(2) && $ii && $ii[2] === IMAGETYPE_JPEG && $ii[0] === 1000 && gh_cover_up_credit(2) === 'Pressekit <b>Valve</b> & "Co"', 'Upload: als JPEG neu kodiert (auf 1000 px verkleinert), Quelle gespeichert');
$c0 = count($CV['log']); [$ct, $body, $ttl] = gh_cover_response(2);
t($ct === 'image/jpeg' && $body === $ib && count($CV['log']) === $c0, 'Quelle 1: hochgeladenes Bild gewinnt vor GOG/Steam/Commons – kein Abruf bei Dritten, vom eigenen Server');
$gh = gh_game(2); $html = gh_cover_credit_html($gh);
t(str_contains($html, 'Bild:') && str_contains($html, 'Pressekit &lt;b&gt;Valve&lt;/b&gt; &amp; &quot;Co&quot;') && !str_contains($html, '<b>Valve') && str_contains(gh_cover_html($gh), 'gamehub.php?cover=2'), 'Quellenzeile unter dem Bild („Bild: …“) ist escaped; <img> zeigt auf die eigene Seite');
file_put_contents($tmp . '/exif.jpg', substr($mkimg('jpg', 640, 300), 0, 2) . "\xFF\xE1\x00\x10Exif\x00\x00GEHEIMGPS" . substr($mkimg('jpg', 640, 300), 2));
$resetRate(); gh_cover_upload($u('mod'), 2, 'Zweites Bild', $up($tmp . '/exif.jpg'));
t(gh_cover_up_credit(2) === 'Zweites Bild' && !str_contains((string)file_get_contents($upf), 'GEHEIMGPS') && count(glob(gh_cover_dir() . '/q2.*')) === 2, 'neuer Upload ersetzt das alte Bild; Metadaten (EXIF) sind weg');
t(throws(fn() => gh_cover_remove($u('a'), 2), 'Recht', GhRule::class) && gh_cover_up_exists(2), 'Entfernen: Mitglied abgewiesen');
gh_cover_remove($u('mod'), 2);
t(!gh_cover_up_exists(2) && !is_file(gh_cover_up_meta_file(2)) && (int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action IN ('GhostGames: Titelbild hochgeladen', 'GhostGames: Titelbild entfernt')")->fetchColumn() >= 3 && throws(fn() => gh_cover_remove($u('mod'), 2), 'kein hochgeladenes'), 'Entfernen: Dateien weg, Hochladen/Entfernen im Protokoll');
// 2. GOG
$wipeCovers();
foreach (['gh_steam_covers', 'gh_gog_covers', 'gh_commons_covers'] as $k) set_setting($k, '0');
$CV['log'] = []; [$ct] = gh_cover_response(2);
t($ct === 'image/svg+xml' && !$CV['log'] && !str_contains(gh_cover_html(gh_game(2)), '<img'), 'alle Schalter aus: kein Abruf bei GOG/Steam/Commons, Platzhalter ohne <img>');
set_setting('gh_gog_covers', '1');
t(str_contains(gh_cover_html(gh_game(2)), 'gamehub.php?cover=2') && str_contains(gh_cover_html(gh_game(2)), 'alt=""') && str_contains(gh_cover_html(gh_game(2)), 'aria-hidden="true"') && str_contains(gh_cover_html(gh_game(2)), 'data-no-i18n>P'), 'GOG-Schalter an + GOG-Kennung: <img> auf die eigene Seite, Initialen und aria-hidden bleiben');
t(!str_contains(gh_cover_html(gh_game(3)), '<img') && !str_contains(gh_cover_html(gh_game(1)), '<img'), 'Spiele ohne GOG-Kennung (Schalter nur GOG): kein <img>');
$CV['gog_catalog'] = $cat([['slug' => 'portal_2_soundtrack', 'coverHorizontal' => 'https://images.gog-statics.com/' . $h64 . '.png'], ['slug' => 'portal_2', 'coverHorizontal' => 'https://images-3.gog-statics.com/' . $h64 . '.png']]);
$CV['log'] = []; [$ct, $body] = gh_cover_response(2);
$ii = getimagesizefromstring($body);
t($ct === 'image/jpeg' && $ii && $ii[2] === IMAGETYPE_JPEG && $ii[0] === 800 && count($CV['log']) === 2 && str_starts_with($CV['log'][0], 'catalog.gog.com https://catalog.gog.com/v1/catalog?query=portal%202&') && str_starts_with($CV['log'][1], 'images-3.gog-statics.com') && is_file(gh_cover_dir() . '/gog-portal_2.jpg'), 'GOG: Katalog nach dem Titel, Produkt mit gleichem Slug, Bild von images-N.gog-statics.com; als JPEG (800 px) lokal gespeichert');
$CV['log'] = []; [$ct] = gh_cover_response(2);
t($ct === 'image/jpeg' && !$CV['log'], 'GOG: zweiter Aufruf aus dem lokalen Speicher');
t(gh_cover_credit(gh_game(2)) === null, 'GOG-Bild: keine Commons-Quellenzeile');
// Reihenfolge GOG vor Steam
set_setting('gh_steam_covers', '1');
t($ct === 'image/jpeg', 'Reihenfolge: GOG (lokal) wird vor Steam geliefert');
$wipeCovers(); $CV['log'] = []; [$ct] = gh_cover_response(2);
t($ct === 'image/jpeg' && count($CV['log']) === 2 && !array_filter($CV['log'], fn($l) => str_starts_with($l, 'cdn.akamai')), 'Reihenfolge: bei beiden Schaltern holt der Server zuerst GOG – Steam wird nicht mehr gefragt');
// falsche Hosts / unpassende Antworten
$bad = function (string $why, string $catalog, ?array $img = null) use (&$CV, $wipeCovers, $cat) {
    $wipeCovers(); set_setting('gh_steam_covers', '0'); $CV['gog_catalog'] = $catalog; $keep = $CV['gog_img']; if ($img) $CV['gog_img'] = $img; $CV['log'] = [];
    [$ct] = gh_cover_response(2); $log = $CV['log']; $CV['gog_img'] = $keep;
    return [$ct === 'image/svg+xml' && !is_file(gh_cover_dir() . '/gog-portal_2.jpg') && is_file(gh_cover_dir() . '/gog-portal_2.none'), $log];
};
[$ok, $log] = $bad('fremder Host', $cat([['slug' => 'portal_2', 'coverHorizontal' => 'https://evil.example/' . $h64 . '.png']]));
t($ok && count($log) === 1, 'GOG: Bild-Adresse mit fremdem Host wird nie abgerufen (nur der Katalog-Abruf), Platzhalter, Fehlschlag gemerkt');
[$ok, $log] = $bad('Host-Trick', $cat([['slug' => 'portal_2', 'coverHorizontal' => 'https://images.gog-statics.com.evil.example/' . $h64 . '.png']]));
t($ok && count($log) === 1, 'GOG: Host mit angehängter fremder Domain abgelehnt');
[$ok, $log] = $bad('Pfad', $cat([['slug' => 'portal_2', 'coverHorizontal' => 'https://images.gog-statics.com/../x.png?a=b']]));
t($ok && count($log) === 1, 'GOG: unerwarteter Bild-Pfad abgelehnt');
[$ok] = $bad('anderer Slug', $cat([['slug' => 'portal_2_deluxe', 'coverHorizontal' => 'https://images.gog-statics.com/' . $h64 . '.png']]));
t($ok, 'GOG: nur Produkt mit exakt gleichem Slug zählt');
[$ok] = $bad('kein JSON', '<html>blockiert</html>');
t($ok, 'GOG: keine JSON-Antwort → Platzhalter');
[$ok] = $bad('HTML statt Bild', $cat([['slug' => 'portal_2', 'coverHorizontal' => 'https://images.gog-statics.com/' . $h64 . '.png']]), ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html>', 'error' => '']);
t($ok, 'GOG: falscher Inhaltstyp → nichts gespeichert');
[$ok] = $bad('kaputtes Bild', $cat([['slug' => 'portal_2', 'coverHorizontal' => 'https://images.gog-statics.com/' . $h64 . '.png']]), ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => 'kein bild' . str_repeat('x', 900), 'error' => '']);
t($ok, 'GOG: Inhalt ist kein Bild → nichts gespeichert');
$c0 = count($CV['log']); gh_cover_response(2);
t(count($CV['log']) === $c0, 'GOG: nach Fehlschlag kein erneuter Abruf');
// vorübergehender Fehler: nur 1 Stunde Pause
$wipeCovers(); $CV['gog_catalog'] = fn($u) => ['code' => 429, 'headers' => [], 'body' => 'slow', 'error' => '']; $CV['log'] = []; gh_cover_response(2);
$nf = (string)file_get_contents(gh_cover_dir() . '/gog-portal_2.none');
t(preg_match('/^\d+:3600$/', $nf) === 1 && gh_cover_none_active(gh_cover_dir() . '/gog-portal_2.none'), 'GOG: 429 → nur 1 Stunde Pause (kein 7-Tage-Sperre)');
file_put_contents(gh_cover_dir() . '/gog-portal_2.none', (time() - 4000) . ':3600'); $CV['gog_catalog'] = $cat([['slug' => 'portal_2', 'coverHorizontal' => 'https://images.gog-statics.com/' . $h64 . '.png']]); $CV['log'] = [];
[$ct] = gh_cover_response(2);
t($ct === 'image/jpeg' && count($CV['log']) === 2, 'GOG: nach Ablauf der Pause wird erneut geholt');
// Stundenbudget
$wipeCovers(); file_put_contents(DATA_DIR . '/cache/gamehub_cover_budget.json', json_encode(['h' => (int)floor(time() / 3600), 'n' => 40])); $CV['log'] = []; [$ct] = gh_cover_response(2);
t($ct === 'image/svg+xml' && !$CV['log'] && !is_file(gh_cover_dir() . '/gog-portal_2.none'), 'Stundenbudget (40) aufgebraucht: kein Abruf, Platzhalter, kein Fehlschlag-Merker');
// 3. Commons
$wipeCovers();
foreach (['gh_steam_covers', 'gh_gog_covers', 'gh_commons_covers'] as $k) set_setting($k, '0');
t(!str_contains(gh_cover_html(gh_game(1)), '<img'), 'Commons-Schalter aus: auch mit Wikidata-Bild kein <img>');
$CV['log'] = []; [$ct] = gh_cover_response(1); t($ct === 'image/svg+xml' && !$CV['log'], 'Commons-Schalter aus: kein Abruf bei Wikimedia');
set_setting('gh_commons_covers', '1');
t(str_contains(gh_cover_html(gh_game(1)), 'gamehub.php?cover=1') && !str_contains(gh_cover_html(gh_game(3)), '<img'), 'Commons-Schalter an: <img> nur bei Spielen mit Wikidata-Bild');
$CV['log'] = []; [$ct, $body] = gh_cover_response(1);
$ii = getimagesizefromstring($body); $nm = 'Zelda_BOTW_cover.jpg'; $hh = md5($nm);
t($ct === 'image/jpeg' && $ii && $ii[2] === IMAGETYPE_JPEG && count($CV['log']) === 1 && $CV['log'][0] === 'upload.wikimedia.org thumb https://upload.wikimedia.org/wikipedia/commons/thumb/' . $hh[0] . '/' . substr($hh, 0, 2) . '/' . $nm . '/500px-' . $nm, 'Commons: Vorschaubild (500 px) von upload.wikimedia.org nach dem MediaWiki-Pfadschema (md5 des Dateinamens)');
$cr = gh_cover_credit(gh_game(1)); $chtml = gh_cover_credit_html(gh_game(1));
t($cr && $cr['kind'] === 'commons' && str_contains($chtml, 'href="https://commons.wikimedia.org/wiki/File:Zelda_BOTW_cover.jpg"') && str_contains($chtml, 'Bild:') && str_contains($chtml, 'Wikimedia Commons') && str_contains($chtml, 'rel="noopener noreferrer nofollow"'), 'Commons: „Bild: Wikimedia Commons“ mit Link auf die Datei-Seite');
$CV['log'] = []; gh_cover_response(1); t(!$CV['log'], 'Commons: zweiter Aufruf lokal');
// Vorschau scheitert (400) → Original, serverseitig verkleinert
$wipeCovers(); $CV['thumb'] = ['code' => 400, 'headers' => ['content-type' => 'text/html'], 'body' => 'x', 'error' => '']; $CV['log'] = []; [$ct, $body] = gh_cover_response(1); $ii = getimagesizefromstring($body);
t($ct === 'image/jpeg' && $ii && $ii[0] === 800 && count($CV['log']) === 2 && str_contains($CV['log'][1], 'orig https://upload.wikimedia.org/wikipedia/commons/' . $hh[0] . '/' . substr($hh, 0, 2) . '/' . $nm), 'Commons: Vorschau nicht verfügbar → Original (3000 px) wird auf dem Server auf 800 px verkleinert');
$wipeCovers(); $CV['orig'] = ['code' => 404, 'headers' => [], 'body' => '', 'error' => '']; $CV['log'] = []; [$ct] = gh_cover_response(1);
t($ct === 'image/svg+xml' && is_file(gh_cover_dir() . '/wc-' . substr(sha1('Zelda BOTW cover.jpg'), 0, 16) . '.none') && gh_cover_credit(gh_game(1)) === null, 'Commons: beide Abrufe fehlgeschlagen → Platzhalter, Merker, keine Quellenzeile');
$CV['thumb'] = ['code' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => '<html>', 'error' => '']; $wipeCovers(); $CV['log'] = []; [$ct] = gh_cover_response(1);
t($ct === 'image/svg+xml' && count($CV['log']) === 1, 'Commons: 200 mit falschem Inhaltstyp → Platzhalter, kein zweiter Versuch');
$CV['thumb'] = ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => $mkimg('jpg', 500, 300), 'error' => ''];
// Dateinamen mit Sonderzeichen werden nie als Adresse benutzt
$db->exec("UPDATE games SET img_wd = '../../x/y.png' WHERE qid = 3"); $db->exec("UPDATE games SET img_wd = 'Datei.svg' WHERE qid = 4");
$wipeCovers(); $CV['log'] = []; [$ct] = gh_cover_response(3);
t($ct === 'image/svg+xml' && !$CV['log'] && !str_contains(gh_cover_html(gh_game(3)), '<img'), 'Commons: unsicherer Dateiname in der Datenbank wird nie abgerufen');
[, $o] = gh_commons_urls('Datei.svg'); [$th] = gh_commons_urls('Datei.svg');
t($o === '' && str_ends_with($th, '/500px-Datei.svg.png'), 'Commons: SVG nur als PNG-Vorschau (kein Original-Abruf)');
// Reihenfolge GOG → Steam → Commons mit allen Schaltern
foreach (['gh_steam_covers', 'gh_gog_covers', 'gh_commons_covers'] as $k) set_setting($k, '1');
$db->exec("UPDATE games SET img_wd = 'Portal 2 logo.png' WHERE qid = 2");
$wipeCovers(); $CV['gog_catalog'] = $cat([]); $CV['log'] = []; [$ct] = gh_cover_response(2);
$hosts = array_map(fn($l) => explode(' ', $l)[0], $CV['log']);
t($ct === 'image/jpeg' && $hosts === ['catalog.gog.com', 'cdn.akamai.steamstatic.com'], 'Reihenfolge: GOG ohne Treffer → Steam liefert; Commons wird nicht mehr gefragt');
$wipeCovers(); $CV['steam'] = ['code' => 404, 'headers' => [], 'body' => '', 'error' => '']; $CV['log'] = []; [$ct] = gh_cover_response(2);
$hosts = array_map(fn($l) => explode(' ', $l)[0], $CV['log']);
t($ct === 'image/jpeg' && $hosts === ['catalog.gog.com', 'cdn.akamai.steamstatic.com', 'upload.wikimedia.org'] && gh_cover_credit(gh_game(2))['kind'] === 'commons', 'Reihenfolge: GOG → Steam → Commons (erst wenn die früheren nichts liefern); Quellenzeile nennt Commons');
gh_cover_upload($u('mod'), 2, 'Eigenes Bild', $up($tmp . '/c.jpg')); $CV['log'] = []; [$ct, $body] = gh_cover_response(2);
t($ct === 'image/jpeg' && !$CV['log'] && gh_cover_credit(gh_game(2))['kind'] === 'upload' && gh_cover_credit(gh_game(2))['text'] === 'Eigenes Bild', 'Reihenfolge: der Upload der Moderation steht vor allem anderen');
gh_cover_remove($u('mod'), 2);
t(str_contains(gh_cover_credit_html(gh_game(2)), 'commons.wikimedia.org'), 'nach dem Entfernen greift wieder die nächste Quelle (lokal vorhanden)');
$wipeCovers(); foreach (['gh_steam_covers', 'gh_gog_covers', 'gh_commons_covers'] as $k) set_setting($k, '0');
$cs = (string)file_get_contents($root . '/inc/modules/gamehub_cover.php') . (string)file_get_contents($root . '/inc/modules/gamehub.php');
t(substr_count($cs, 'net_fetch(') === 4 && substr_count((string)file_get_contents($root . '/gamehub.php'), 'net_fetch') === 0 && substr_count($cs, "'host_ok'") === 4, 'jeder Abruf (Steam, GOG-Katalog, GOG-Bild, Commons) hat ein eigenes host_ok; die Seite ruft nie selbst ab');
$GLOBALS['__gm_test_upload'] = false;

$rm = function (string $d) use (&$rm) { foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (in_array(basename($f), ['.', '..'], true)) continue; is_dir($f) && !is_link($f) ? $rm($f) : @unlink($f); } @rmdir($d); };
if (!getenv('GH_TEST_KEEP')) $rm($tmp);
echo "\n" . ($n - $fails) . ' von ' . $n . " Tests ok (" . $engine . ")\n";
if ($fails) { echo $fails . " FEHLGESCHLAGEN\n"; exit(1); }
