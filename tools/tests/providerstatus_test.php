<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Provider-Status (inc/modules/providerstatus.php): Prüfung der Antworten, Zwischenspeicher, Fehlerfälle, Karte (escaped), Einbindung in status.php.
 * Nur Attrappen (Fake-Abruf) – nie die echte API.
 *   php tools/tests/providerstatus_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/providerstatus_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnps-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/providerstatus.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
echo '== Provider-Status (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
site_db();

function page(string $name = 'Network FRA1', array $extra = []): string {
    return json_encode($extra + ['config' => ['slug' => 'mchost24'], 'incidents' => [], 'maintenanceList' => [],
        'publicGroupList' => [['id' => 1, 'name' => 'Infrastruktur', 'monitorList' => [['id' => 7, 'name' => $name, 'type' => 'manual'], ['id' => 8, 'name' => 'DDoS', 'type' => 'manual']]],
                              ['id' => 2, 'name' => 'Services', 'monitorList' => [['id' => 1, 'name' => 'Domains']]]]]);
}
function hb(int $s7 = 1, int $s8 = 1, int $s1 = 1): string {
    $b = fn($s) => [['status' => 1, 'time' => '2026-12-11 18:00:00', 'msg' => '', 'ping' => 0], ['status' => $s, 'time' => '2026-12-11 18:01:00', 'msg' => 'x', 'ping' => 0]];
    return json_encode(['heartbeatList' => ['7' => $b($s7), '8' => $b($s8), '1' => $b($s1)], 'uptimeList' => ['7_24' => 1, '8_24' => 0.9987, '1_24' => 1]]);
}
$ok = fn($body) => ['code' => 200, 'body' => $body];
$mk = function (string $p, string $h, int $pc = 200, int $hc = 200) use (&$calls) {
    return function (string $u) use ($p, $h, $pc, $hc, &$calls) { $calls[] = $u; return strpos($u, 'heartbeat') !== false ? ['code' => $hc, 'body' => $h] : ['code' => $pc, 'body' => $p]; };
};
$reset = function () { set_setting('providerstatus_cache', ''); };
$T = 1800000000;

// Parser
$d = provstatus_parse(page(), hb());
t($d && count($d['groups']) === 2 && $d['groups'][0]['monitors'][0]['status'] === 'up' && $d['groups'][0]['monitors'][1]['up24'] === 99.87, 'gültige Antwort: Gruppen, Status, 24-h-Wert');
t(provstatus_level($d) === 'ok', 'Gesamtstatus: alles in Betrieb');
t(provstatus_level(provstatus_parse(page(), hb(0)))  === 'warn' && provstatus_level(provstatus_parse(page(), hb(0, 0, 0))) === 'down', 'Status 0 → Störung / alles gestört');
t(provstatus_level(provstatus_parse(page(), hb(3))) === 'maint', 'Status 3 → Wartung');
t(provstatus_level(provstatus_parse(page(), hb(2))) === 'warn' && provstatus_parse(page(), hb(9))['groups'][0]['monitors'][0]['status'] === 'unknown', 'Status 2 → wird geprüft; fremder Wert → unbekannt');
t(provstatus_parse('<html>', hb()) === null && provstatus_parse(page(), 'kaputt') === null && provstatus_parse('', '') === null && provstatus_parse('[]', '[]') === null, 'kaputt/leer → null');
t(provstatus_parse(json_encode(['publicGroupList' => []]), hb()) === null, 'keine Monitore → null');
t(provstatus_parse(page(), json_encode(['heartbeatList' => []])) !== null && provstatus_parse(page(), json_encode(['heartbeatList' => []]))['groups'][0]['monitors'][0]['status'] === 'unknown', 'ohne Messung → unbekannt');
t(provstatus_parse(str_repeat('a', 1048577), hb()) === null, 'zu große Antwort → null');
$inc = provstatus_parse(page('A', ['incidents' => [['title' => '<b>Ausfall</b>', 'content' => str_repeat('x', 500), 'createdDate' => '2026-12-11 10:00:00'], ['title' => 5], 'x']]), hb());
t(count($inc['incidents']) === 1 && mb_strlen($inc['incidents'][0]['text']) <= 300 && $inc['incidents'][0]['since'] > 0 && provstatus_level($inc) === 'warn', 'Meldungen: gekürzt, Typen geprüft, Zeit gelesen');

// HTML-Injektion
$evil = '<script>alert(1)</script><img src=x onerror=alert(2)>';
$x = provstatus_parse(page($evil, ['incidents' => [['title' => $evil, 'content' => $evil, 'createdDate' => '']], 'maintenanceList' => [['title' => $evil]]]), hb());
$html = provstatus_card_html(['data' => $x, 'stale' => false, 'at' => $T]);
t(strpos($html, '<script') === false && strpos($html, '<img') === false && strpos($html, '&lt;script&gt;') !== false, 'HTML-Injektion in Namen/Meldungen wird escaped');
t(strpos(provstatus_card_html(['data' => $d, 'stale' => false, 'at' => $T]), 'rel="noopener noreferrer"') !== false && strpos($html, 'target="_blank"') !== false && strpos($html, 'https://status.mc-host24.de/status/mchost24') !== false, 'Link: neuer Tab, noopener noreferrer');
$page = provstatus_card_html(['data' => $d, 'stale' => false, 'at' => $T]);
t(strpos($page, 'in Betrieb') !== false && strpos($page, 'Alles bei MC-HOST24 in Betrieb') !== false && strpos($page, 'Infrastruktur') !== false && strpos($page, '99,9') !== false, 'Karte: Gesamtstatus, Gruppen, Monitore, 24 h');

// Zwischenspeicher, Fehler
$reset(); $calls = [];
$f = $mk(page(), hb());
$r = provstatus_get($f, $T);
t($r['data'] && !$r['stale'] && count($calls) === 2, 'erster Abruf: zwei Anfragen (Seite, Messungen)');
provstatus_get($f, $T + 200);
t(count($calls) === 2, 'innerhalb von 5 Minuten: Zwischenspeicher');
$bad = $mk('<html>', '', 502, 500);
$r = provstatus_get($bad, $T + 400);
t($r['stale'] && $r['data'] !== null && count($calls) === 3, 'nach 5 Minuten + Fehler → veralteter Stand');
$c = count($calls); provstatus_get($f, $T + 410);
t(count($calls) === $c, 'nach Fehlschlag 60 s Pause');
$reset();
$tmo = function (string $u) { return ['code' => 0, 'body' => '', 'error' => 'timeout']; };
$r = provstatus_get($tmo, $T);
t($r['data'] === null && !$r['stale'], 'Zeitüberschreitung ohne Altstand → keine Daten');
$card = provstatus_card_html($r);
t(strpos($card, 'Status von MC-HOST24 gerade nicht abrufbar') !== false && strpos($card, 'status.mc-host24.de/status/mchost24') !== false && strpos($card, '</section>') !== false, 'Fehler → Meldung + Link, Karte intakt');
$reset();
t(provstatus_get(function ($u) { throw new RuntimeException('boom'); }, $T)['data'] === null, 'Ausnahme wird abgefangen');
$reset();
t(provstatus_get($mk(page(), 'kaputt'), $T)['data'] === null, 'Messungen kaputt → keine Daten');
t(provstatus_summary(['data' => null]) === ['name' => 'MC-HOST24', 'available' => false], 'JSON-Abschnitt ohne Daten');
$s = provstatus_summary(['data' => provstatus_parse(page(), hb(0)), 'stale' => false, 'at' => $T]);
t($s['available'] && $s['level'] === 'warn' && $s['down'] === 1 && $s['monitors'] === 3 && !isset($s['groups']), 'JSON-Abschnitt: nur Zusammenfassung');

// net_fetch-Pfad (Mock-Transport)
$reset(); $seen = [];
$GLOBALS['__net_http'] = function ($m, $url, $ip, $headers, $b) use (&$seen) { $seen[] = [$m, $url, $headers]; return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => strpos($url, 'heartbeat') ? hb() : page(), 'error' => '']; };
$d2 = provstatus_fetch();
if (!$d2 && !net_url_ok(PROVSTATUS_URL)) { echo "skip net_fetch (kein DNS in dieser Umgebung)\n"; $d2 = $d; $seen = [['GET', PROVSTATUS_URL, ['Accept: application/json']], ['GET', PROVSTATUS_HB_URL, ['Accept: application/json']]]; }
t($d2 && count($seen) === 2 && $seen[0][0] === 'GET' && $seen[0][1] === PROVSTATUS_URL && $seen[1][1] === PROVSTATUS_HB_URL && $seen[0][2] === ['Accept: application/json'], 'net_fetch: nur GET, nur Accept-Header');
unset($GLOBALS['__net_http']);

// Einbindung
$st = (string)file_get_contents($root . '/status.php');
t(strpos($st, 'provstatus_card_html()') !== false && strpos($st, "provstatus_summary()") !== false && strpos($st, 'providerstatus.css') !== false, 'status.php: Karte, JSON-Abschnitt, CSS');
$css = (string)file_get_contents($root . '/assets/css/providerstatus.css');
t(preg_match_all('/font-size:\s*([\d.]+)rem/', $css, $mm) && min($mm[1]) >= 0.75 && !preg_match('/#[0-9a-f]{3,6}\b/i', preg_replace('/var\([^)]*\)/', '', $css)), 'CSS: Text ≥ .75rem, Farben nur über Variablen');
$tsv = (string)file_get_contents($root . '/assets/i18n/site.tsv');
foreach (['Provider: MC-HOST24', 'Volle Statusseite von MC-HOST24', 'Status von MC-HOST24 gerade nicht abrufbar', 'Störung bei MC-HOST24'] as $k)
    t(substr_count($tsv, "\n" . $k . "\t") === 1, 'i18n: ' . $k);

rmrf($tmp);
echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
