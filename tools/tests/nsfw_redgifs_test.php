<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 18+-Galerie-Quelle „RedGIFs“ über die GhostNode Social API (9.8) – nur Mocks ($GLOBALS['__sa_transport'],
 * $GLOBALS['__sa_superuser'], $GLOBALS['__nsfw_gate18'], $GLOBALS['__sa_access']), kein Netz, keine echten Konten.
 *   php tools/tests/nsfw_redgifs_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nsfw_redgifs_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$tmp = sys_get_temp_dir() . '/gnrg-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nsfw.php';
require __DIR__ . '/../../inc/modules/nsfwredgifs.php';
require __DIR__ . '/../../inc/modules/nexusacct.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();
set_setting('discord_nsfw_off', '');
set_setting('nsfw_cfg', '{}');
$err = function (callable $f) { try { $f(); } catch (NsfwError $e) { return $e->getMessage(); } return ''; };
$cacheFiles = fn() => array_map('basename', glob(DATA_DIR . '/cache/*') ?: []);

putenv('GN_SOCIALAPI_URL'); putenv('GN_SOCIALAPI_KEY'); putenv('GN_SOCIALAPI_OWNER_KEY');
$W = str_repeat('w', 64); $O = str_repeat('o', 64);
$env = $tmp . '/socialapi-web.env';
file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\n");
putenv('GN_SOCIALAPI_ENV=' . $env); sa_cfg(true);

$gif = fn(string $id, array $x = []) => $x + ['provider' => 'redgifs', 'id' => $id, 'url' => 'https://www.redgifs.com/watch/' . $id, 'author' => ['handle' => 'anna_x'], 'title' => '',
    'description' => 'Tanz ' . $id, 'media' => [['type' => 'video', 'url' => 'https://media.redgifs.com/' . $id . '.mp4', 'sd' => 'https://media.redgifs.com/' . $id . '-mobile.mp4', 'preview' => 'https://media.redgifs.com/' . $id . '-poster.jpg', 'width' => 1080, 'height' => 1920, 'audio' => true, 'duration' => 12.5]],
    'statistics' => ['likes' => 5, 'views' => 99], 'nsfw' => true, 'created_at' => '2026-12-01T10:00:00.000Z', 'tags' => ['Dance', 'Cute Girl']];
$calls = []; $replies = [];
$reply = [200, ['ok' => true, 'items' => [], 'cursor' => '']];
$providersReply = fn(string $acc) => [200, ['ok' => true, 'providers' => [['id' => 'redgifs', 'enabled' => $acc !== 'aus', 'grey' => false, 'access' => $acc], ['id' => 'fxtwitter', 'enabled' => true, 'grey' => true, 'access' => 'besitzerin']]]];
$GLOBALS['__sa_transport'] = function (string $url, array $headers, ?string $body) use (&$calls, &$reply, &$replies) {
    $calls[] = [$url, $headers];
    $path = (string)parse_url($url, PHP_URL_PATH);
    $r = $replies[$path] ?? $reply;
    return [$r[0], json_encode($r[1])];
};
$keyOf = fn(array $c) => in_array('Authorization: Bearer ' . $O, $c[1], true) ? 'owner' : (in_array('Authorization: Bearer ' . $W, $c[1], true) ? 'web' : '?');

t(isset(NSFW_PROVIDERS['redgifs']) && NSFW_PROVIDERS['redgifs'][3] === 'redgifs' && NSFW_PROVIDERS['redgifs'][4] === true && NSFW_PROVIDERS['redgifs'][5] === false, 'Quelle „RedGIFs“ vorhanden, nur 18+');

// ---- Freigabe aus dem Dienst (/v1/providers, normaler Schlüssel, nur Status)
$GLOBALS['__sa_superuser'] = false; $GLOBALS['__nsfw_gate18'] = true;
$replies = ['/v1/providers' => $providersReply('alle')];
t(nsfw_social_access('redgifs') === 'alle' && $keyOf($calls[0]) === 'web' && count($calls) === 1, 'Freigabe aus /v1/providers (normaler Schlüssel)');
nsfw_social_access('x'); t(count($calls) === 1, 'Freigabe einmal je Anfrage gelesen');
$calls = [];

// ---- Matrix: Freigabe × Person (Besitzerin / andere mit 18+-Tor / andere ohne Tor) × Not-Aus
foreach (['aus', 'besitzerin', 'alle'] as $acc) {
    $GLOBALS['__sa_access'] = ['redgifs' => $acc];
    $GLOBALS['__sa_superuser'] = false; $GLOBALS['__nsfw_gate18'] = true;
    t(nsfw_provider_on('redgifs') === ($acc === 'alle'), $acc . ': andere mit 18+-Tor → ' . ($acc === 'alle' ? 'an' : 'aus'));
    $GLOBALS['__nsfw_gate18'] = false;
    t(!nsfw_provider_on('redgifs'), $acc . ': andere ohne 18+-Tor → aus');
    $GLOBALS['__sa_superuser'] = true;
    t(nsfw_provider_on('redgifs'), $acc . ': Besitzerin → an (bei „aus“ mit Hinweis des Dienstes)');
    set_setting('discord_nsfw_off', '1');
    t(!nsfw_provider_on('redgifs') && !nsfw_host_allowed('media.redgifs.com'), $acc . ': Not-Aus → aus für alle, Bild-Proxy gesperrt');
    set_setting('discord_nsfw_off', '');
}
unset($GLOBALS['__nsfw_gate18']); $GLOBALS['__sa_superuser'] = false; $GLOBALS['__sa_access'] = ['redgifs' => 'alle'];
t(!nsfw_provider_on('redgifs'), 'ohne Sitzung (Bot/Cron/CLI): aus');
$GLOBALS['__nsfw_gate18'] = true;

// ---- Suche als andere Person bei „alle“: normaler Schlüssel, adult=1, Abbildung, Sperrlisten
$reply = [200, ['ok' => true, 'cursor' => '2', 'items' => [
    $gif('alphabeta'), $gif('bildeins', ['media' => [['type' => 'image', 'url' => 'https://media.redgifs.com/B-large.jpg', 'preview' => 'https://media.redgifs.com/B-small.jpg']]]),
    $gif('lolitags', ['tags' => ['Loli']]), $gif('teilwort', ['tags' => ['cute loli']]), $gif('textsperr', ['description' => 'shota video']), $gif('fremdcdn', ['media' => [['type' => 'video', 'url' => 'https://evil.example/x.mp4', 'preview' => 'https://media.redgifs.com/x.jpg']]]),
    $gif('ohnebild', ['media' => [['type' => 'video', 'url' => 'https://media.redgifs.com/y.mp4', 'preview' => '']]]), $gif('BAD!!'), 'kaputt']]];
$calls = [];
$r = nsfw_search('redgifs', 'fox dance', 'nsfw', 'score', 1, 40, '', 'gifs');
t(count($calls) === 1 && $keyOf($calls[0]) === 'web', 'andere: nur der normale Schlüssel der Webseite');
parse_str((string)parse_url($calls[0][0], PHP_URL_QUERY), $qs);
t(parse_url($calls[0][0], PHP_URL_PATH) === '/v1/redgifs/search' && $qs === ['q' => 'fox dance', 'sort' => 'top', 'type' => 'gifs', 'limit' => '40', 'cursor' => '1', 'adult' => '1'], 'Suche: q, Sortierung (beste → top), Art, Seite als Cursor, adult=1');
t(array_column($r['posts'], 'id') === ['alphabeta', 'bildeins'] && $r['hidden'] === 3 && $r['more'] === true, 'Sperrliste (Tag, Teil eines Tags, Text) ausgeblendet; fremder CDN/ohne Vorschau/kaputt verworfen; „mehr“');
$p = $r['posts'][0];
t($p['media'][0]['t'] === 'video' && $p['media'][0]['src'] === 'https://media.redgifs.com/alphabeta.mp4' && $p['media'][0]['sd'] === 'https://media.redgifs.com/alphabeta-mobile.mp4' && $p['media'][0]['audio'] === true && $p['preview'] === 'https://media.redgifs.com/alphabeta-poster.jpg', 'Video: mp4 (hd + sd), Ton, Standbild');
t($p['page'] === 'https://www.redgifs.com/watch/alphabeta' && $p['rating'] === 'e' && $p['tags'] === ['dance', 'cute_girl'] && $p['artists'] === ['anna_x'] && $p['video'] === false, 'Link, 18+, Tags, Ersteller');
t($r['posts'][1]['media'][0]['t'] === 'image' && $r['posts'][1]['url'] === 'https://media.redgifs.com/B-large.jpg', 'Bild-Beitrag');
foreach (['trending' => 'top7', 'top7' => 'top7', 'new' => 'latest', 'random' => 'top7', 'quatsch' => 'top7'] as $o => $want) {   // trending → top7 (liefert bei Suchen kaum Treffer)
    $calls = []; nsfw_search('redgifs', 'x y', 'nsfw', $o, 2, 20, '', 'images');
    parse_str((string)parse_url($calls[0][0], PHP_URL_QUERY), $qs);
    t($qs['sort'] === $want && $qs['type'] === 'images' && $qs['cursor'] === '2', 'Sortierung ' . $o . ' → ' . $want . ', Bilder, Seite 2');
}
$calls = []; nsfw_search('redgifs', '@anna_x', 'nsfw', 'top', 1, 20);
t(parse_url($calls[0][0], PHP_URL_PATH) === '/v1/redgifs/feed/anna_x' && strpos($calls[0][0], 'sort=top') !== false, '„@name“: Beiträge eines Erstellers');
$replies['/v1/redgifs/post/alphabeta'] = [200, ['ok' => true, 'item' => $gif('alphabeta')]];
foreach (['https://www.redgifs.com/watch/AlphaBeta', 'id:alphabeta', 'https://v3.redgifs.com/watch/alphabeta?x=1'] as $q) {
    $calls = []; $r = nsfw_search('redgifs', $q, 'nsfw', 'new', 1, 20);
    t(array_column($r['posts'], 'id') === ['alphabeta'] && parse_url($calls[0][0], PHP_URL_PATH) === '/v1/redgifs/post/alphabeta', 'einzelnes GIF: ' . $q);
}
$calls = [];
t($err(fn() => nsfw_search('redgifs', 'loli', 'nsfw')) === 'Diese Suche ist gesperrt.' && $calls === [], 'gesperrte Suche geht nicht raus');
t($err(fn() => nsfw_search('redgifs', 'cute_shota', 'nsfw')) === 'Diese Suche ist gesperrt.' && $calls === [], 'gesperrte Suche (Teilwort) geht nicht raus');
t(!nsfw_social_blocked(['petite teen babe'], ['young', 'baby', 'teen', 'kid'], [], NSFW_HARD_BLACKLIST) && nsfw_social_blocked(['cute loli'], [], [], NSFW_HARD_BLACKLIST), 'RedGIFs: Alltagswörter (teen/young/baby) blockieren nicht mehr, harte Begriffe weiter');
$calls = []; nsfw_search('redgifs', '', 'nsfw'); parse_str((string)parse_url($calls[0][0] ?? '', PHP_URL_QUERY), $qs0);
t(($qs0['q'] ?? '') === 'furry', 'leere Suche: Furry als Vorgabe (Besitzerin 2026-12-05)');
$calls = [];
t($err(fn() => nsfw_search('redgifs', 'x', 'safe')) === 'RedGIFs hat keine jugendfreien Inhalte.' && $calls === [], 'jugendfrei gibt es nicht');

// ---- Abspielen (auch für RedGIFs-Links in Reddit-Beiträgen) und Schlagwörter
$pl = nsfw_redgifs_play('AlphaBeta');
t($pl['media'][0]['src'] === 'https://media.redgifs.com/alphabeta.mp4' && $pl['page'] === 'https://www.redgifs.com/watch/alphabeta', 'Abspielen: Medien direkt von media.redgifs.com');
t($err(fn() => nsfw_redgifs_play('../etc')) === 'Ungültige RedGIFs-ID.', 'Abspielen: ungültige ID');
$replies['/v1/redgifs/post/sperrbar'] = [200, ['ok' => true, 'item' => $gif('sperrbar', ['tags' => ['Child']])]];
t($err(fn() => nsfw_redgifs_play('sperrbar')) === 'Dieser Beitrag ist gesperrt.', 'Abspielen: Sperrliste gilt');
$replies['/v1/redgifs/tags'] = [200, ['ok' => true, 'items' => [['value' => 'Amateur', 'followers' => 10], ['value' => 'Teen Loli', 'followers' => 9], ['value' => 'Ass', 'followers' => 8]]]];
t(array_column(nsfw_redgifs_tags(), 'tag') === array_merge(NSFW_REDGIFS_FURRY_TAGS, ['Amateur', 'Ass']), 'Schlagwörter: Furry zuerst, Sperrliste angewandt');
$replies['/v1/redgifs/autocomplete'] = [200, ['ok' => true, 'items' => [['value' => 'Fox Dance', 'followers' => 3], ['value' => 'Shota', 'followers' => 1]]]];
t(array_column(nsfw_autocomplete('redgifs', 'fox'), 'tag') === ['Fox Dance'], 'Vorschläge: Sperrliste angewandt');

// ---- Fehler des Dienstes
foreach ([[403, 'grauzone_only', 'nur für die Besitzerin freigegeben'], [403, 'adult_paused', 'Not-Aus'], [503, 'provider_not_configured', 'abgeschaltet'], [429, 'upstream_budget', 'bremst gerade'], [0, '', 'antwortet gerade nicht'], [502, 'provider_refused', 'Fehler 502']] as [$c, $code, $want]) {
    $reply = $c === 0 ? [0, []] : [$c, ['ok' => false, 'error' => ['code' => $code]]];
    $m = $err(fn() => nsfw_search('redgifs', 'fox', 'nsfw'));
    t(strpos($m, $want) !== false, 'Dienst ' . $c . '/' . ($code ?: '-') . ' → „' . $m . '“');
}

// ---- Besitzerin: Besitzerin-Schlüssel, Einrichtungs-Hinweis
$GLOBALS['__sa_superuser'] = true; $GLOBALS['__sa_access'] = ['redgifs' => 'besitzerin'];
$reply = [200, ['ok' => true, 'cursor' => '', 'items' => [$gif('alphabeta')]]];
$calls = []; nsfw_search('redgifs', 'fox', 'nsfw');
t($keyOf($calls[0]) === 'owner', 'Besitzerin: Besitzerin-Schlüssel');
$reply = [503, ['ok' => false, 'error' => ['code' => 'provider_not_configured']]];
t(strpos($err(fn() => nsfw_search('redgifs', 'fox', 'nsfw')), 'ghostnode socialapi redgifs an') !== false, 'Besitzerin: Hinweis mit dem Root-Befehl');

// ---- Bild-Proxy, Favoriten, Discord, gespeicherte Suchen
$GLOBALS['__sa_superuser'] = false; $GLOBALS['__sa_access'] = ['redgifs' => 'alle'];
t(nsfw_host_allowed('media.redgifs.com') && !nsfw_host_allowed('evil.redgifs.com') && !nsfw_host_allowed('media.redgifs.com.evil.example'), 'Bild-Proxy nur für media.redgifs.com (Vorschaubilder)');
$fav = ['provider' => 'redgifs', 'id' => 'alphabeta', 'url' => 'https://media.redgifs.com/alphabeta-poster.jpg', 'sample' => 'https://media.redgifs.com/alphabeta-poster.jpg', 'preview' => 'https://media.redgifs.com/alphabeta-poster.jpg',
    'page' => 'https://www.redgifs.com/watch/alphabeta', 'rating' => 'e', 'tags' => ['dance'], 'media' => [['t' => 'video', 'src' => 'https://media.redgifs.com/alphabeta.mp4', 'poster' => 'https://media.redgifs.com/alphabeta-poster.jpg']]];
$in = nsfw_post_from_input(json_encode($fav));
t($in['media'][0]['src'] === 'https://media.redgifs.com/alphabeta.mp4' && $in['video'] === false, 'Favorit angenommen (Medien geprüft)');
foreach (['page' => 'https://evil.example/watch/x', 'url' => 'https://evil.example/a.jpg'] as $k => $bad) { $f = $fav; $f[$k] = $bad; t($err(fn() => nsfw_post_from_input(json_encode($f))) === 'Ungültiger Beitrag.', 'Favorit mit fremder Adresse (' . $k . ') abgelehnt'); }
$f = $fav; $f['media'][0]['src'] = 'https://evil.example/a.mp4';
t($err(fn() => nsfw_post_from_input(json_encode($f))) === 'Ungültiger Beitrag.', 'Favorit mit fremder Video-Adresse abgelehnt');
t(strpos($err(fn() => nsfw_discord_payload($in)), 'nicht nach Discord') !== false, 'nie nach Discord');
$GLOBALS['__nsfw_gate18'] = false;
t($err(fn() => nsfw_post_from_input(json_encode($fav))) === 'Ungültiger Beitrag.', 'ohne 18+-Tor: Favorit abgelehnt');
$src = (string)file_get_contents(__DIR__ . '/../../nsfw.php');
t(strpos($src, "if (in_array(\$in['provider'] ?? '', NSFW_SOCIAL_SOURCES, true)) throw new NsfwError('RedGIFs, X und Pixiv lassen sich nicht als gespeicherte Suche") !== false, 'keine gespeicherte Suche (Automatik/Bot)');
t(strpos($src, "case 'redgifs_play':") > strpos($src, "guard_post('nsfw.browse')") && strpos($src, "case 'redgifs_tags':") > strpos($src, "guard_post('nsfw.browse')"), 'Abspiel-/Tag-Aktionen hinter guard_post und 18+-Tor');
t($cacheFiles() === [], 'nichts im Zwischenspeicher der Webseite');
$js = (string)file_get_contents(__DIR__ . '/../../assets/js/nsfw.js');
t(strpos($js, "enableWorker: false") !== false && strpos($js, 'NS.hls') !== false && strpos($src, "'hls' => 'assets/vendor/hls.js-1.7.4/hls.min.js'") !== false && is_file(__DIR__ . '/../../assets/vendor/hls.js-1.7.4/hls.min.js') && is_file(__DIR__ . '/../../assets/vendor/hls.js-1.7.4/LICENSE'), 'hls.js 1.7.4 lokal (mit Lizenz), erst bei Bedarf geladen');
t(hash_file('sha512', __DIR__ . '/../../assets/vendor/hls.js-1.7.4/hls.min.js') === bin2hex(base64_decode('qAdlc/bqvk7TgsYN+hBGRedEDa7pemFS66dS4iAmMcG1hfL5xwq66KkI47KJQR7RONabnCbcM5M+W5pwxE/PEg==')), 'hls.min.js unverändert (SHA-512 wie cdnjs/npm 1.7.4)');

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
