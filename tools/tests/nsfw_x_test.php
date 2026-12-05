<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 18+-Galerie-Quelle „𝕏 X“ (FxTwitter über die GhostNode Social API, 9.8) – nur Mocks, kein Netz, keine echten Konten.
 *   php tools/tests/nsfw_x_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nsfw_x_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$tmp = sys_get_temp_dir() . '/gnx-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nsfw.php';
require __DIR__ . '/../../inc/modules/nsfwx.php';
require __DIR__ . '/../../inc/modules/nexusacct.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();
set_setting('discord_nsfw_off', '');
set_setting('nsfw_cfg', '{}');
foreach ([0, 5, 6] as $u) set_setting('nsfw_x_' . $u, '{}');
$err = function (callable $f) { try { $f(); } catch (NsfwError $e) { return $e->getMessage(); } return ''; };
$cacheFiles = fn() => array_map('basename', glob(DATA_DIR . '/cache/*') ?: []);

putenv('GN_SOCIALAPI_URL'); putenv('GN_SOCIALAPI_KEY'); putenv('GN_SOCIALAPI_OWNER_KEY');
$W = str_repeat('w', 64); $O = str_repeat('o', 64);
$env = $tmp . '/socialapi-web.env';
file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\n");
putenv('GN_SOCIALAPI_ENV=' . $env); sa_cfg(true);
$calls = []; $replies = [];
$reply = [200, ['ok' => true, 'items' => [], 'cursor' => '']];
$GLOBALS['__sa_transport'] = function (string $url, array $headers, ?string $body) use (&$calls, &$reply, &$replies) {
    $calls[] = [$url, $headers];
    $path = (string)parse_url($url, PHP_URL_PATH);
    $q = (string)parse_url($url, PHP_URL_QUERY);
    $r = $replies[$path . '?' . (preg_match('/cursor=([^&]+)/', $q, $m) ? $m[1] : '')] ?? $replies[$path] ?? $reply;
    return [$r[0], json_encode($r[1])];
};
$keyOf = fn(array $c) => in_array('Authorization: Bearer ' . $O, $c[1], true) ? 'owner' : (in_array('Authorization: Bearer ' . $W, $c[1], true) ? 'web' : '?');
$st = fn(string $id, string $acct, array $x = []) => $x + ['provider' => 'x', 'id' => $id, 'url' => 'https://x.com/' . $acct . '/status/' . $id, 'author' => ['handle' => '@' . $acct], 'description' => 'Text ' . $id,
    'media' => [['type' => 'image', 'url' => 'https://pbs.twimg.com/media/' . $id . '.jpg?name=orig', 'preview' => 'https://pbs.twimg.com/media/' . $id . '.jpg?name=small', 'width' => 100, 'height' => 80, 'alt' => 'Bild']],
    'statistics' => ['likes' => 3, 'shares' => 1], 'nsfw' => true, 'created_at' => '2026-12-0' . (int)substr($id, -1) . 'T10:00:00.000Z'];

t(isset(NSFW_PROVIDERS['x']) && NSFW_PROVIDERS['x'][0] === 'X' && NSFW_PROVIDERS['x'][1] === '𝕏' && NSFW_PROVIDERS['x'][3] === 'x', 'Quelle „𝕏 X“ vorhanden');

// ---- Freigabe: Vorgabe besitzerin → andere nie; alle → andere mit 18+-Tor
$GLOBALS['__sa_superuser'] = false; $GLOBALS['__nsfw_gate18'] = true;
foreach (['' => false, 'aus' => false, 'besitzerin' => false, 'alle' => true] as $acc => $on) {
    $GLOBALS['__sa_access'] = ['x' => $acc]; $calls = [];
    t(nsfw_provider_on('x') === $on && ($on || ($err(fn() => nsfw_search('x', '', 'nsfw')) === 'Unbekannte Bilder-Quelle.' && $calls === [])), 'andere bei „' . ($acc ?: 'Dienst fehlt') . '“: ' . ($on ? 'an' : 'aus, keine Anfrage'));
}
$GLOBALS['__sa_access'] = ['x' => 'besitzerin'];
t($err(fn() => nsfw_x_cfg_save(5, '[{"name":"NASA"}]', '')) === 'Unbekannte Bilder-Quelle.' && setting('nsfw_x_5', '') === '{}', 'besitzerin: andere können keine Liste speichern');
$GLOBALS['__sa_superuser'] = true;
t(nsfw_provider_on('x') && nsfw_host_allowed('pbs.twimg.com') && !nsfw_host_allowed('video.twimg.com'), 'Besitzerin: an; Bild-Proxy nur pbs.twimg.com (Videos nie über den Server)');

// ---- Einstellungen: Namen prüfen, je Konto
foreach (['a b', str_repeat('x', 16), 'böse', '../etc', '<x>', ''] as $bad) {
    $before = setting('nsfw_x_0', '');
    t(strpos($err(fn() => nsfw_x_cfg_save(0, json_encode([['name' => 'NASA'], ['name' => $bad]]), '')), 'Ungültiger X-Name') === 0 && setting('nsfw_x_0', '') === $before, 'ungültiger Name „' . $bad . '“ abgelehnt');
}
t(strpos($err(fn() => nsfw_x_cfg_save(0, json_encode(array_fill(0, 26, ['name' => 'abc'])), '')), 'Höchstens 25') === 0, 'höchstens 25 Konten');
$cfg = nsfw_x_cfg_save(0, json_encode([['name' => '@NASA', 'media_only' => true], ['name' => 'https://x.com/esa'], ['name' => 'nasa'], ['name' => 'Zweites_1', 'media_only' => false]]), "Werbung\nspam wort");
t($cfg['accounts'] === [['name' => 'NASA', 'media_only' => true], ['name' => 'esa', 'media_only' => false], ['name' => 'Zweites_1', 'media_only' => false]] && $cfg['block'] === ['werbung', 'spam_wort'], '@ und Adresse entfernt, doppelte einmal, „nur Medien“, Sperrwörter');
t(nsfw_x_cfg(6)['accounts'] === [], 'Liste gilt je Konto');

// ---- Abruf (Besitzerin): Besitzerin-Schlüssel, alle gemischt, Cursor je Konto
$replies = [
    '/v1/fxtwitter/feed/NASA?' => [200, ['ok' => true, 'cursor' => 'NASAc1', 'items' => [$st('1000005', 'NASA'), $st('1000003', 'NASA', ['description' => 'Werbung hier']),
        $st('1000004', 'NASA', ['media' => [['type' => 'video', 'url' => 'https://video.twimg.com/v/720.mp4', 'hls' => 'https://video.twimg.com/v/pl.m3u8?tag=29', 'sd' => 'https://video.twimg.com/v/320.mp4', 'preview' => 'https://pbs.twimg.com/media/T.jpg', 'duration' => 91.6]]]),
        $st('1000006', 'NASA', ['media' => []]), $st('1000007', 'NASA', ['description' => 'young girl']), $st('1000008', 'NASA', ['media' => [['type' => 'video', 'url' => 'https://evil.example/v.mp4', 'preview' => 'https://pbs.twimg.com/media/T.jpg']]]),
        $st('1000009', 'NASA', ['url' => 'https://evil.example/NASA/status/1000009'])]]],
    '/v1/fxtwitter/feed/esa?' => [200, ['ok' => true, 'cursor' => '', 'items' => [$st('2000002', 'esa'), $st('2000001', 'esa', ['nsfw' => false])]]],
    '/v1/fxtwitter/feed/Zweites_1?' => [503, ['ok' => false, 'error' => ['code' => 'provider_paused']]],
    '/v1/fxtwitter/feed/NASA?NASAc1' => [200, ['ok' => true, 'cursor' => '', 'items' => [$st('1000001', 'NASA')]]],
];
$calls = [];
$r = nsfw_search('x', '', 'nsfw', 'new', 1, 40);
t(count($calls) === 3 && $keyOf($calls[0]) === 'owner', 'alle gemischt: jedes Konto einmal, Besitzerin-Schlüssel');
parse_str((string)parse_url($calls[0][0], PHP_URL_QUERY), $qs);
t($qs === ['type' => 'media', 'limit' => '40', 'adult' => '1'] && strpos($calls[1][0], 'type=statuses') !== false, '„nur Medien“ → type=media, sonst statuses; 18+ mit adult=1');
t(array_column($r['posts'], 'id') === ['1000005', '1000004', '2000002'] && $r['hidden'] === 3, 'nach Zeit gemischt; Sperrwort + feste Sperrliste ausgeblendet; Text-only, fremder Rechner, fremder Link verworfen; jugendfrei bei „nur NSFW“ weg – ' . implode(',', array_column($r['posts'], 'id')));
t(strpos(implode(' ', $r['notes']), '@Zweites_1: X bremst gerade') !== false, 'gestörtes Konto: Hinweis, die anderen trotzdem');
$v = array_column($r['posts'], null, 'id')['1000004'];
t($v['media'][0]['t'] === 'video' && $v['media'][0]['src'] === 'https://video.twimg.com/v/720.mp4' && $v['media'][0]['hls'] === 'https://video.twimg.com/v/pl.m3u8?tag=29' && $v['preview'] === 'https://pbs.twimg.com/media/T.jpg' && $v['acct'] === 'NASA', 'Video von video.twimg.com (mp4 + HLS), Standbild, Konto');
t($r['more'] === true && $r['cursor'] !== '' && nsfw_x_cursor_unpack($r['cursor']) === ['nasa' => 'NASAc1'], 'Cursor: nur Konten mit weiterer Seite');
$calls = [];
$r2 = nsfw_search('x', '', 'nsfw', 'new', 2, 40, $r['cursor']);
t(count($calls) === 1 && strpos($calls[0][0], '/feed/NASA?') !== false && strpos($calls[0][0], 'cursor=NASAc1') !== false && array_column($r2['posts'], 'id') === ['1000001'] && $r2['more'] === false, 'Seite 2: nur NASA mit Cursor, dann Ende');
$calls = [];
t(nsfw_search('x', '', 'nsfw', 'new', 2, 40, 'kaputt!!')['posts'] === [] && $calls === [], 'ungültiger Cursor: nichts, keine Anfrage');
t(nsfw_x_cursor_unpack(rtrim(strtr(base64_encode(json_encode(['a b' => 'x', 'ok' => 'y"z', 'gut' => 'C1'])), '+/', '-_'), '=')) === ['gut' => 'C1'], 'Cursor: Inhalt wird geprüft');
$calls = [];
$r = nsfw_search('x', '@esa', 'safe', 'new', 1, 40);
t(count($calls) === 1 && strpos($calls[0][0], 'adult=') === false && array_column($r['posts'], 'id') === ['2000001'], 'ein Konto, jugendfrei: ohne adult, 18+ verworfen');
$calls = [];
t(strpos($err(fn() => nsfw_search('x', 'fremd', 'nsfw')), 'steht nicht in deiner Liste') !== false && $calls === [], 'Konto außerhalb der Liste abgelehnt');
t($err(fn() => nsfw_search('x', 'a b', 'nsfw')) === 'Ungültiger X-Name.' && $calls === [], 'ungültiger Name abgelehnt');

// ---- „alle“: andere Person mit 18+-Tor – normaler Schlüssel, eigene Liste
$GLOBALS['__sa_superuser'] = false; $GLOBALS['__sa_access'] = ['x' => 'alle'];
nsfw_x_cfg_save(5, json_encode([['name' => 'esa', 'media_only' => true]]), '');
$calls = [];
$r = nsfw_x_search(nsfw_provider('x'), '', 'nsfw', 1, 40, '', 5);
t(count($calls) === 1 && $keyOf($calls[0]) === 'web' && strpos($calls[0][0], '/feed/esa?') !== false, '„alle“: andere nur mit dem normalen Schlüssel, eigene Liste');
t(sa_call('/v1/fxtwitter/feed/esa', [], ['owner' => true]) === [0, []], '„alle“: Besitzerin-Schlüssel für andere nie');
set_setting('discord_nsfw_off', '1'); $calls = [];
t(!nsfw_provider_on('x') && $err(fn() => nsfw_search('x', '', 'nsfw')) === 'Unbekannte Bilder-Quelle.' && $calls === [], 'Not-Aus: aus, keine Anfrage');
set_setting('discord_nsfw_off', '');
$GLOBALS['__sa_superuser'] = true; set_setting('discord_nsfw_off', '1');
t(!nsfw_provider_on('x'), 'Not-Aus: auch für die Besitzerin aus');
set_setting('discord_nsfw_off', '');

// ---- Favoriten, Discord, Seite
$fav = ['provider' => 'x', 'id' => '1000004', 'url' => 'https://pbs.twimg.com/media/T.jpg', 'sample' => 'https://pbs.twimg.com/media/T.jpg', 'preview' => 'https://pbs.twimg.com/media/T.jpg', 'page' => 'https://x.com/NASA/status/1000004', 'rating' => 'e', 'tags' => ['@nasa'], 'acct' => 'NASA',
    'media' => [['t' => 'video', 'src' => 'https://video.twimg.com/v/720.mp4', 'hls' => 'https://video.twimg.com/v/pl.m3u8', 'poster' => 'https://pbs.twimg.com/media/T.jpg']]];
$in = nsfw_post_from_input(json_encode($fav));
t($in['media'][0]['hls'] === 'https://video.twimg.com/v/pl.m3u8' && $in['acct'] === 'NASA', 'Favorit angenommen');
foreach (['page' => 'https://x.com.evil.example/NASA/status/1', 'url' => 'https://evil.example/a.jpg'] as $k => $bad) { $f = $fav; $f[$k] = $bad; t($err(fn() => nsfw_post_from_input(json_encode($f))) === 'Ungültiger Beitrag.', 'Favorit mit fremder Adresse (' . $k . ') abgelehnt'); }
t(strpos($err(fn() => nsfw_discord_payload($in)), 'nicht nach Discord') !== false, 'nie nach Discord');
$src = (string)file_get_contents(__DIR__ . '/../../nsfw.php');
t(strpos($src, "case 'x_save':") > strpos($src, "guard_post('nsfw.browse')") && strpos($src, "\$xsrc = isset(\$providers['x']) ? nsfw_x_view(\$uid) : null;") !== false, 'x_save hinter guard_post; Liste nur, wenn die Quelle an ist');
t($cacheFiles() === [], 'nichts im Zwischenspeicher der Webseite');

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
