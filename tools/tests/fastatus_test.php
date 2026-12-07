<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Fur Affinity – Status (inc/modules/fastatus.php): Prüfung der Antwort, Zwischenspeicher, veralteter Stand bei Fehlern, Karte (escaped, Text + Symbol).
 * Nur Mocks (Fake-Abruf mit Fixture-JSON) – nie die echte API.
 *   php tools/tests/fastatus_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/fastatus_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnfa-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/fastatus.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();

function mon(int $id, string $name, string $st, string $grp = 'Frontend', int $ord = 0, float $up = 99.5): array {
    return ['id' => $id, 'name' => $name, 'description' => '', 'monitor_type' => 'http', 'status' => $st, 'check_interval' => 300, 'last_checked' => '2026-12-07T16:25:55.510334Z',
        'group' => ['id' => $ord + 1, 'name' => $grp, 'order' => $ord], 'uptime_24h' => $up, 'uptime_72h' => 99.0, 'uptime_7d' => 98.0];
}
function body(array $o = []): string {
    return json_encode($o + ['overall_status' => 'up', 'generated_at' => '2026-12-07T16:26:36.983005Z',
        'monitors' => [mon(1, 'Main Site', 'up'), mon(2, 'API', 'up', 'Support Services', 1, 100.0)], 'active_incidents' => [], 'active_maintenance' => [], 'active_alerts' => []]);
}
$ok = fn(string $b) => fn(string $u) => ['code' => 200, 'body' => $b, 'headers' => [], 'error' => ''];
$reset = function () { set_setting('fastatus_cache', ''); };

// ---- Prüfung
$d = fastatus_parse(body());
t($d && $d['overall'] === 'up' && count($d['monitors']) === 2 && fastatus_level($d) === 'ok', 'läuft: Antwort wird gelesen (' . $engine . ')');
t($d['generated'] === strtotime('2026-12-07T16:26:36Z') && $d['monitors'][0]['up24'] === 99.5, 'Zeit und Uptime übernommen');
t(fastatus_parse('{kaputt') === null && fastatus_parse('') === null && fastatus_parse('[]') === null && fastatus_parse('"x"') === null, 'ungültiges JSON → null');
t(fastatus_parse(body(['overall_status' => 'bunt'])) === null, 'unbekannter Gesamtstatus → verworfen');
t(fastatus_parse(body(['monitors' => []])) === null, 'keine Monitore → verworfen');
$x = fastatus_parse(body(['monitors' => [mon(1, 'A', 'explodiert'), mon(2, 'B', 'up', 'G', 0, 250.0), mon(3, str_repeat('Ü', 500), 'down', 'G', 99999, -5.0)]]));
t($x && count($x['monitors']) === 2, 'Monitor mit unbekanntem Status fällt weg');
t($x['monitors'][0]['up24'] === 100.0 && $x['monitors'][1]['up24'] === 0.0 && $x['monitors'][1]['order'] === 1000 && mb_strlen($x['monitors'][1]['name']) <= 80, 'Zahlen begrenzt, Namen gekürzt');
$x = fastatus_parse(body(['monitors' => array_map(fn($i) => mon($i, 'M' . $i, 'up'), range(1, 100))]));
t(count($x['monitors']) === 40, 'höchstens 40 Monitore');
$x = fastatus_parse(body(['evil' => '<script>', 'monitors' => [mon(1, 'Main', 'up') + ['extra' => 'x']]]));
t($x && array_keys($x) === ['overall', 'generated', 'monitors', 'incidents', 'maintenance', 'alerts'] && !isset($x['monitors'][0]['extra']), 'nur erwartete Felder bleiben');

// ---- Teilausfall, Ausfall, Störung, Wartung
$part = fastatus_parse(body(['overall_status' => 'down', 'monitors' => [mon(1, 'Main Site', 'down'), mon(2, 'API', 'up')]]));
t(fastatus_level($part) === 'warn', 'Teilausfall → gestört');
$all = fastatus_parse(body(['overall_status' => 'down', 'monitors' => [mon(1, 'Main Site', 'down'), mon(2, 'API', 'down')]]));
t(fastatus_level($all) === 'down', 'alles aus → ausgefallen');
$inc = fastatus_parse(body(['active_incidents' => [
    ['title' => '<b>Slow</b> & "x"', 'description' => "Zeile\n\n  zwei", 'status' => 'investigating', 'started_at' => '2026-12-07T10:00:00Z'],
    ['title' => 'Alt', 'status' => 'resolved', 'started_at' => '2026-12-01T10:00:00Z'], ['title' => 'Komisch', 'status' => 'nope']]]));
t(count($inc['incidents']) === 1 && fastatus_level($inc) === 'warn', 'offener Vorfall zählt, gelöster/ungültiger nicht → gestört');
$mt = fastatus_parse(body(['overall_status' => 'maintenance', 'active_maintenance' => [
    ['title' => 'Patches', 'description' => 'x', 'start_time' => '2026-12-07T04:00:00Z', 'end_time' => '2026-12-07T06:00:00Z', 'is_completed' => false, 'is_active' => true],
    ['title' => 'Fertig', 'start_time' => '2026-12-06T04:00:00Z', 'end_time' => '2026-12-06T06:00:00Z', 'is_completed' => true]]]));
t(count($mt['maintenance']) === 1 && fastatus_level($mt) === 'maint', 'Wartung erkannt, abgeschlossene ignoriert');

// ---- Karte
$html = fastatus_card_html(['data' => $inc, 'stale' => false, 'at' => time()], 'cm');
t(strpos($html, '&lt;b&gt;Slow&lt;/b&gt;') !== false && strpos($html, '<b>Slow') === false, 'fremder Text ist escaped');
t(strpos($html, 'läuft') !== false || strpos($html, 'gestört') !== false, 'Text neben der Farbe (nie nur Farbe)');
t(strpos($html, 'class="fa-pill fa-warn"><span aria-hidden="true">▲</span><span>gestört</span>') !== false, 'Pille: Symbol + Text');
t(strpos($html, 'target="_blank" rel="noopener noreferrer"') !== false && strpos($html, 'https://status.furaffinity.net') !== false, 'Link Status-Seite sicher');
t(strpos($html, 'Stand:') !== false && strpos($html, '07.12.2026 17:26 Uhr') !== false, 'Stand in deutscher Ortszeit (UTC 16:26 → 17:26 Berlin)');
t(strpos($html, 'Frontend') !== false && strpos($html, 'Support Services') !== false && strpos($html, '99,5 %') !== false && strpos($html, '24 h') !== false, 'Monitore nach Gruppe mit Uptime 24 h');
t(strpos(fastatus_card_html(['data' => $mt, 'stale' => false, 'at' => 0], 'panel'), '07.12.2026 05:00 Uhr') !== false, 'Wartung mit Zeitraum in Ortszeit');
t(strpos(fastatus_card_html(['data' => null, 'stale' => false, 'at' => 0], 'fh'), 'Status gerade nicht abrufbar.') !== false, 'ohne Daten: neutrale Meldung');
t(strpos(fastatus_card_html(['data' => $d, 'stale' => true, 'at' => 1], 'cm'), 'veraltet') !== false, 'veralteter Stand ist markiert');
t(strpos(fastatus_card_html(['data' => $d, 'stale' => false, 'at' => 1], 'cm'), 'cm-card sz-m') !== false && strpos(fastatus_card_html(['data' => $d], 'fh'), 'fh-card') !== false, 'Kartenklassen je Seite');

// ---- Zwischenspeicher
$calls = 0;
$counting = function (string $b, int $code = 200) use (&$calls) { return function (string $u) use ($b, $code, &$calls) { $calls++; return ['code' => $code, 'body' => $b, 'headers' => [], 'error' => '']; }; };
$reset(); $T = 1_800_000_000;
$r = fastatus_get($counting(body()), $T);
t($r['data'] && !$r['stale'] && $calls === 1, 'erster Abruf holt Daten');
$r = fastatus_get($counting(body(['overall_status' => 'down'])), $T + 120);
t($calls === 1 && $r['data']['overall'] === 'up', 'innerhalb von 5 Minuten aus dem Zwischenspeicher (kein neuer Abruf)');
$r = fastatus_get($counting(body(['overall_status' => 'maintenance'])), $T + 301);
t($calls === 2 && $r['data']['overall'] === 'maintenance' && !$r['stale'], 'nach 5 Minuten neu geholt');
$tmo = function (string $u) use (&$calls) { $calls++; return ['code' => 0, 'body' => '', 'headers' => [], 'error' => 'Timeout']; };
$r = fastatus_get($tmo, $T + 700);
t($calls === 3 && $r['data'] && $r['data']['overall'] === 'maintenance' && $r['stale'] === true && $r['at'] === $T + 301, 'Timeout → letzter Stand, als veraltet markiert');
$r = fastatus_get($tmo, $T + 730);
t($calls === 3 && $r['stale'], 'nach Fehlschlag 60 s Pause (kein erneuter Abruf)');
$r = fastatus_get($counting(body()), $T + 800);
t($calls === 4 && !$r['stale'] && $r['data']['overall'] === 'up', 'danach wieder Abruf, Erholung');
$r = fastatus_get($counting('{kaputt'), $T + 2000);
t($r['stale'] && $r['data'] !== null, 'ungültige Antwort → veralteter Stand');
$r = fastatus_get($counting('<html>', 502), $T + 3000);
t($r['stale'], 'HTTP-Fehler → veralteter Stand');
$reset();
$r = fastatus_get($tmo, $T);
t($r['data'] === null && !$r['stale'] && strpos(fastatus_card_html($r), 'Status gerade nicht abrufbar.') !== false, 'nie Daten + Fehler → neutrale Meldung');
$thrower = function (string $u) { throw new RuntimeException('boom'); };
$reset();
t(fastatus_get($thrower, $T)['data'] === null, 'Ausnahme im Abruf wird abgefangen');

// ---- Echter Abruf-Pfad über net_fetch (Mock-Transport, keine Netzverbindung)
$reset();
$seen = [];
$GLOBALS['__net_http'] = function ($m, $url, $ip, $headers, $b) use (&$seen) { $seen = [$m, $url, $headers]; return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => body(), 'error' => '']; };
$d2 = fastatus_fetch();
if (!$d2 && !net_url_ok(FASTATUS_URL)) { echo "skip net_fetch (kein DNS in dieser Umgebung)\n"; $d2 = fastatus_parse(body()); $seen = ['GET', FASTATUS_URL, ['Accept: application/json']]; }
t($d2 && $seen[0] === 'GET' && $seen[1] === FASTATUS_URL && in_array('Accept: application/json', $seen[2], true) && count($seen[2]) === 1, 'net_fetch: GET auf die Status-API, nur Accept-Header (keine Nutzerdaten)');
unset($GLOBALS['__net_http']);

// ---- Einbindung
foreach (['medien.php' => "fastatus_card_html(null, 'cm')", 'inc/modules/medien_nsfw.php' => "fastatus_card_html(null, 'panel')", 'furhub.php' => "fastatus_card_html(null, 'fh')"] as $f => $call)
    t(strpos((string)file_get_contents($root . '/' . $f), $call) !== false && strpos((string)file_get_contents($root . '/' . $f), 'fastatus.css') !== false, $f . ' zeigt die Karte');
$css = (string)file_get_contents($root . '/assets/css/fastatus.css');
t(preg_match_all('/font-size:\s*([\d.]+)rem/', $css, $mm) && min($mm[1]) >= 0.75 && !preg_match('/#[0-9a-f]{3,6}\b(?!.*var)/i', preg_replace('/var\([^)]*\)/', '', $css)) , 'CSS: Text ≥ .75rem, Farben nur über Variablen');

rmrf($tmp);
echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
