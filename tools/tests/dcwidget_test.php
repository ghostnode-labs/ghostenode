<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Discord-Serverkarte (inc/modules/dcwidget.php): Prüfung, Zwischenspeicher, veralteter Stand, Rate-Limit-Antwort, Escaping, Einladungsadresse,
 * CSP, Startseite ohne Fremdabruf. Nur Mocks (Fake-Abruf) – nie das echte Discord.
 *   php tools/tests/dcwidget_test.php            (SQLite in einem Wegwerf-Ordner)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/dcwidget.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
site_db();

function body(array $o = []): string {
    return json_encode($o + ['id' => '1571517746439528529', 'name' => 'GhostNode', 'instant_invite' => 'https://discord.com/invite/AbC-123', 'presence_count' => 3,
        'channels' => [['id' => '11', 'name' => 'Lounge', 'position' => 0]],
        'members' => [['id' => '1', 'username' => 'Anna', 'status' => 'online', 'avatar_url' => 'https://cdn.discordapp.com/x.png'],
                      ['id' => '2', 'username' => 'Bo', 'status' => 'idle', 'channel_id' => '11'], ['id' => '3', 'username' => 'Cy', 'status' => 'dnd']]]);
}
$reset = function () { set_setting('dcwidget_cache', ''); };
const JOIN = 'https://discord.gg/YaktdxVr2C';

// ---- Prüfung
$d = dcwidget_parse(body());
t($d && $d['name'] === 'GhostNode' && $d['online'] === 3 && count($d['members']) === 3 && $d['invite'] === 'https://discord.com/invite/AbC-123', 'Antwort wird gelesen');
t($d['members'][1]['voice'] === 'Lounge' && $d['members'][0]['voice'] === '', 'Sprachkanal der Mitglieder');
t(!isset($d['members'][0]['avatar_url']) && strpos(json_encode($d), 'cdn.discordapp') === false, 'Avatar-Adressen werden verworfen');
t(dcwidget_parse('{kaputt') === null && dcwidget_parse('') === null && dcwidget_parse('[]') === null && dcwidget_parse('"x"') === null, 'ungültiges JSON → null');
t(dcwidget_parse('{"code":0,"message":"You are being blocked from accessing our API temporarily."}') === null, 'Sperr-/Rate-Limit-Antwort → null');
t(dcwidget_parse('{"message":"You are being rate limited.","retry_after":1.2,"global":false,"code":20028}') === null, 'Rate-Limit mit retry_after → null');
$x = dcwidget_parse(body(['members' => [['username' => 'X', 'status' => 'invisible'], ['username' => '', 'status' => 'online'], ['username' => str_repeat('Ü', 300), 'status' => 'online'], 'zahl', ['status' => 'online']]]));
t($x && count($x['members']) === 1 && mb_strlen($x['members'][0]['name']) <= 40, 'Status per Whitelist, leere Namen weg, Namen gekürzt');
$x = dcwidget_parse(body(['presence_count' => -5, 'members' => []]));
t($x['online'] === 0, 'Zahl nach unten begrenzt');
$x = dcwidget_parse(body(['presence_count' => 99999999999]));
t($x['online'] === 1000000, 'Zahl nach oben begrenzt');
$x = dcwidget_parse(body(['presence_count' => 'viele', 'evil' => '<script>']));
t($x['online'] === 3 && array_keys($x) === ['name', 'invite', 'online', 'members'], 'nur erwartete Felder; Rückfall auf Mitgliederzahl');
$x = dcwidget_parse(body(['members' => array_map(fn($i) => ['username' => 'U' . $i, 'status' => 'online'], range(1, 300))]));
t(count($x['members']) === 100, 'höchstens 100 Mitglieder');
t(dcwidget_parse(body(['id' => 'abc'])) === null && dcwidget_parse(body(['name' => ''])) === null, 'ungültige ID / leerer Name → null');

// ---- Einladungsadresse
foreach (['https://discord.com/invite/abc', 'https://discord.gg/abc-DEF9'] as $u) t(dcwidget_invite($u) === $u, 'Einladung erlaubt: ' . $u);
foreach (['http://discord.gg/abc', 'https://evil.com/invite/abc', 'https://discord.com.evil.com/invite/x', 'javascript:alert(1)', 'https://discord.gg/a b', 'https://discord.gg/abc?x=1', 'https://discord.gg/', 'https://discord.gg/a"onmouseover="x', ''] as $u)
    t(dcwidget_invite($u) === '', 'Einladung abgelehnt: ' . $u);
t(dcwidget_parse(body(['instant_invite' => 'https://evil.com/x']))['invite'] === '', 'falsche Einladung wird leer');

// ---- Gilde einstellbar
set_setting('dcwidget_guild', '');
t(dcwidget_guild() === '1571517746439528529', 'Standard-Server-ID');
set_setting('dcwidget_guild', '123456789012345678');
t(dcwidget_guild() === '123456789012345678' && strpos(dcwidget_url(), '/guilds/123456789012345678/widget.json') !== false, 'Server-ID einstellbar');
set_setting('dcwidget_guild', '../../x');
t(dcwidget_guild() === '1571517746439528529', 'ungültige Server-ID → Standard');
set_setting('dcwidget_guild', '');

// ---- Karte
$html = dcwidget_card_html(JOIN, ['data' => dcwidget_parse(body(['name' => '<b>Evil</b> & "x"', 'members' => [['username' => '<img src=x onerror=alert(1)>', 'status' => 'online']]])), 'stale' => false, 'at' => 1]);
t(strpos($html, '&lt;b&gt;Evil&lt;/b&gt;') !== false && strpos($html, '<b>Evil') === false && strpos($html, '<img') === false && strpos($html, '&lt;img') !== false, 'fremder Text ist escaped');
t(strpos($html, 'class="dc-st"><span aria-hidden="true">●</span> <span>online</span>') !== false, 'Status: Symbol + Text (nie nur Farbe)');
t(strpos($html, 'href="https://discord.com/invite/AbC-123"') !== false && strpos($html, 'Discord beitreten') !== false && strpos($html, 'rel="noopener noreferrer"') !== false, 'Beitreten-Link aus der Einladung');
t(substr_count($html, 'discord.com') === 1, 'in der Karte nur die Einladung zeigt auf discord.com (kein Fremdabruf)');
t(strpos($html, '<iframe') === false && strpos($html, 'data-dc-load') !== false && strpos($html, 'CLOUD Act') !== false && strpos($html, 'IP-Adresse an Discord') !== false, 'Live-Widget erst nach Klick; Hinweis mit CLOUD Act');
$many = dcwidget_parse(body(['members' => array_map(fn($i) => ['username' => 'U' . $i, 'status' => 'online'], range(1, 20))]));
$html = dcwidget_card_html(JOIN, ['data' => $many, 'stale' => true, 'at' => 1]);
t(substr_count($html, 'class="dc-m ') === 12 && strpos($html, '+ 8 ') !== false && strpos($html, 'veraltet') !== false, 'höchstens 12 Zeilen, Rest als Zahl, veraltet markiert');
t(strpos(dcwidget_card_html(JOIN, ['data' => dcwidget_parse(body()), 'at' => 1]), 'Lounge') !== false, 'Sprachkanal mit Mitgliedern');
$html = dcwidget_card_html(JOIN, ['data' => null, 'stale' => false, 'at' => 0]);
t(strpos($html, 'nicht abrufbar') !== false && strpos($html, 'href="' . JOIN . '"') !== false && strpos($html, 'class="dc-list"') === false, 'ohne Daten: neutrale Karte mit Beitreten-Link');
$html = dcwidget_card_html(JOIN, ['data' => dcwidget_parse(body(['instant_invite' => 'https://evil.com/x'])), 'at' => 1]);
t(strpos($html, 'href="' . JOIN . '"') !== false && strpos($html, 'evil.com') === false, 'ohne gültige Einladung: Rückfall-Link');

// ---- Zwischenspeicher
$calls = 0;
$counting = function (string $b, int $code = 200) use (&$calls) { return function (string $u) use ($b, $code, &$calls) { $calls++; return ['code' => $code, 'body' => $b, 'headers' => [], 'error' => '']; }; };
$reset(); $T = 1_800_000_000;
$r = dcwidget_get($counting(body()), $T);
t($r['data'] && !$r['stale'] && $calls === 1, 'erster Abruf holt Daten');
$r = dcwidget_get($counting(body(['name' => 'Neu'])), $T + 120);
t($calls === 1 && $r['data']['name'] === 'GhostNode', 'innerhalb von 5 Minuten aus dem Zwischenspeicher');
$r = dcwidget_get($counting(body(['name' => 'Neu'])), $T + 301);
t($calls === 2 && $r['data']['name'] === 'Neu' && !$r['stale'], 'nach 5 Minuten neu geholt');
$tmo = function (string $u) use (&$calls) { $calls++; return ['code' => 0, 'body' => '', 'headers' => [], 'error' => 'Timeout']; };
$r = dcwidget_get($tmo, $T + 700);
t($calls === 3 && $r['data']['name'] === 'Neu' && $r['stale'] === true, 'Timeout → letzter Stand, veraltet');
$r = dcwidget_get($tmo, $T + 730);
t($calls === 3 && $r['stale'], 'nach Fehlschlag 60 s Pause');
$blocked = $counting('{"code":0,"message":"You are being blocked from accessing our API temporarily."}', 429);
$r = dcwidget_get($blocked, $T + 800);
t($calls === 4 && $r['stale'] && $r['data']['name'] === 'Neu', 'HTTP 429 mit Sperr-JSON → veralteter Stand');
$r = dcwidget_get($counting('{"code":0,"message":"blocked"}'), $T + 900);
t($calls === 5 && $r['stale'], 'Sperr-JSON auch mit HTTP 200 → veraltet');
$r = dcwidget_get($counting(body(['name' => 'Wieder'])), $T + 1000);
t($calls === 6 && !$r['stale'] && $r['data']['name'] === 'Wieder', 'Erholung');
$thrower = function (string $u) { throw new RuntimeException('boom'); };
$r = dcwidget_get($thrower, $T + 2000);
t($r['stale'] && $r['data'] !== null, 'Ausnahme beim Abruf → veraltet, kein Fehler');
$reset();
$r = dcwidget_get($tmo, $T);
t($r['data'] === null && !$r['stale'], 'nie Daten + Fehler → data null');

// ---- CSP / Startseite / Skript
$csp = WEBSEC_CSP_REPORT;
preg_match('/frame-src ([^;]*);/', $csp, $m);
t(strpos($m[1] ?? '', 'https://discord.com') !== false && strpos($m[1], 'discord.gg') === false, 'CSP frame-src enthält nur https://discord.com');
t(substr_count($csp, 'discord') === 1, 'CSP nennt Discord nur in frame-src');
$idx = file_get_contents($root . '/index.php');
t(strpos($idx, 'dcwidget_card_html(LANDING_LINKS') !== false && strpos($idx, 'assets/css/dcwidget.css') !== false && strpos($idx, 'assets/js/dcwidget.js') !== false, 'Startseite bindet Karte, CSS und Skript ein');
t(strpos($idx, 'discord.com') === false && strpos($idx, '<iframe') === false, 'index.php enthält keine discord.com-Adresse und keinen iframe');
t(!preg_match('#<script(?![^>]*\bsrc=)[^>]*>#', $idx), 'index.php: keine Inline-Skripte');
$js = file_get_contents($root . '/assets/js/dcwidget.js');
t(strpos($js, 'allow-popups allow-popups-to-escape-sandbox allow-same-origin allow-scripts') !== false && strpos($js, "'light'") !== false && strpos($js, "'dark'") !== false && strpos($js, "'500'") !== false, 'Skript: Sandbox-Attribute, Theme dark/light, Höhe 500');
t(strpos($js, 'localStorage') === false, 'nichts wird gemerkt (wie die Zwei-Klick-Einbettung auf der Medien-Seite)');
t(strpos($js, 'document.addEventListener') !== false && strpos($js, 'discord.com/widget?id=') !== false, 'Rahmen entsteht erst im Klick-Handler');

rmrf($tmp);
echo "\n$n Prüfungen, $fails Fehler (SQLite)\n";
exit($fails ? 1 : 0);
