<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** „Reddit (privat)“ (inc/modules/redditprivate.php) – nachgebildete GhostSocial API, kein Netz, keine echten Konten.  php tools/tests/reddit_private_test.php */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnrp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/redditprivate.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

$W = str_repeat('w', 64); $O = str_repeat('o', 64);
$env = $tmp . '/socialapi-web.env';
file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\n");
putenv('GN_SOCIALAPI_ENV=' . $env); putenv('GN_SOCIALAPI_URL'); putenv('GN_SOCIALAPI_KEY'); putenv('GN_SOCIALAPI_OWNER_KEY');
sa_cfg(true);
$GLOBALS['__sa_superuser'] = true;
$calls = [];
$post = fn($id, $nsfw) => ['id' => $id, 'url' => 'https://www.reddit.com/r/VRChat/comments/' . $id . '/x/', 'title' => 'T <b>' . $id, 'author' => ['handle' => 'u1'], 'nsfw' => $nsfw,
    'statistics' => ['likes' => 5, 'comments' => 2], 'created_at' => '2026-12-01T10:00:00Z',
    'media' => [['type' => 'image', 'url' => 'https://i.redd.it/a.jpg', 'preview' => 'http://evil/x.jpg'], ['type' => 'video', 'url' => 'javascript:alert(1)']]];
$reply = [200, ['ok' => true, 'items' => [$post('abc1', false), $post('abc2', true)]]];
$GLOBALS['__sa_transport'] = function (string $url, array $h, ?string $b) use (&$calls, &$reply) { $calls[] = [$url, $h]; return [$reply[0], json_encode($reply[1])]; };
$lastUrl = function () use (&$calls) { return $calls ? end($calls)[0] : ''; };

// ---- Nicht-Besitzerin: 404, kein Aufruf
$GLOBALS['__rp_owner'] = false; $GLOBALS['__rp_nsfw'] = true; $calls = [];
foreach (['rp_list', 'rp_random', 'rp_auto'] as $a) {
    try { rp_action(1, $a, ['sub' => 'VRChat', 'q' => 'vr']); t(false, "$a: Nicht-Besitzerin bekommt 404"); } catch (RpError $e) { t($e->getMessage() === '404' && !$calls, "$a: Nicht-Besitzerin → 404, kein Aufruf"); }
}
// ---- Quelltext: Menü/Bereich/Skript nur mit $rp_owner
$src = file_get_contents(__DIR__ . '/../../nexus.php');
t(substr_count($src, 'if ($rp_owner)') === 3 && strpos($src, '$rp_owner = rp_visible()') !== false, 'nexus.php: Menüpunkt, Bereich und Skript nur für die Besitzerin');

// ---- Besitzerin, 18+ aus → nsfw=0
$GLOBALS['__rp_owner'] = true; $GLOBALS['__rp_nsfw'] = false; $calls = [];
$r = rp_action(1, 'rp_list', ['sub' => 'r/VRChat', 'sort' => 'neu']);
$u = $lastUrl();
t(strpos($u, '/v1/reddit/bulk/VRChat/new?') !== false && strpos($u, 'nsfw=0') !== false && strpos($u, 'nsfw=1') === false, 'Liste: Besitzerin-Weg, sort neu→new, nsfw=0 bei geschlossenem 18+-Tor');
t(count($r['items']) === 1 && $r['items'][0]['id'] === 'abc1' && !$r['nsfw'], '18+-Beitrag wird auch bei Fehlverhalten des Dienstes herausgefiltert');
t(strpos($calls[0][1][0], $O) !== false, 'Besitzerin-Schlüssel nur im Kopf der Anfrage zum Dienst');
t($r['items'][0]['media'] === [['type' => 'image', 'url' => 'https://i.redd.it/a.jpg', 'preview' => '']], 'Medien: nur https, unsichere Adressen verworfen');
$j = json_encode($r);
t(strpos($j, $O) === false && strpos($j, $W) === false && strpos($j, '127.0.0.1') === false && strpos($j, '18094') === false, 'Ausgabe enthält weder Schlüssel noch Adresse des Dienstes');
// ---- 18+ offen → nsfw=1
$GLOBALS['__rp_nsfw'] = true;
$r = rp_action(1, 'rp_list', ['sub' => 'VRChat', 'sort' => 'top', 't' => 'month']);
$u = $lastUrl();
t(strpos($u, 'nsfw=1') !== false && strpos($u, 't=month') !== false && count($r['items']) === 2 && $r['nsfw'], '18+ offen: nsfw=1, Zeitraum top/month, 18+-Beitrag sichtbar');
$r = rp_action(1, 'rp_list', ['sub' => 'VRChat', 'sort' => 'hot', 't' => 'month']);
t(!preg_match('~[?&]t=~', $lastUrl()), 'Zeitraum nur bei top');
// ---- zufällig
$reply = [200, ['ok' => true, 'item' => $post('zz9', false), 'cycle_reset' => true]];
$r = rp_action(1, 'rp_random', ['sub' => 'VRChat', 'sort' => 'hot']);
t(strpos($lastUrl(), '/v1/reddit/single/VRChat/hot?') !== false && strpos($lastUrl(), 'channel=web-owner') !== false && $r['item']['id'] === 'zz9' && $r['cycle_reset'], 'Zufall: single mit channel=web-owner');
$GLOBALS['__rp_nsfw'] = false; $reply = [200, ['ok' => true, 'item' => $post('zz8', true)]];
t(rp_action(1, 'rp_random', ['sub' => 'VRChat'])['item'] === null, 'Zufall: 18+-Beitrag ohne Tor nie geliefert');
// ---- Vorschläge
$reply = [200, ['ok' => true, 'items' => [['value' => 'VRChat', 'label' => 'r/VRChat', 'nsfw' => false, 'followers' => 900], ['value' => 'vrchaterp', 'nsfw' => true], ['value' => 'bad name']]]];
$r = rp_action(1, 'rp_auto', ['q' => 'vrc']);
t(count($r['items']) === 1 && $r['items'][0]['value'] === 'VRChat' && strpos($lastUrl(), '/v1/reddit/autocomplete?') !== false && strpos($lastUrl(), 'nsfw=0') !== false, 'Autocomplete: nsfw=0, 18+- und ungültige Namen herausgefiltert');
$calls = []; t(rp_action(1, 'rp_auto', ['q' => 'v'])['items'] === [] && !$calls, 'Autocomplete: unter 2 Zeichen kein Aufruf');
// ---- Eingaben und Fehler (deutsch)
foreach (['../x', 'a', 'a b', ''] as $bad) { try { rp_action(1, 'rp_list', ['sub' => $bad]); t(false, "Subreddit '{$bad}' abgelehnt"); } catch (RpError $e) { t(true, "Subreddit '{$bad}' abgelehnt"); } }
foreach ([[503, 'Keine Quelle'], [429, 'Tageskontingent'], [403, 'verweigert'], [0, 'nicht erreichbar']] as [$code, $txt]) {
    $reply = [$code, ['ok' => false, 'error' => ['code' => 'x']]];
    try { rp_action(1, 'rp_list', ['sub' => 'VRChat']); t(false, "Fehler $code"); } catch (RpError $e) { t(strpos($e->getMessage(), $txt) !== false, "Fehler $code → deutscher Text"); }
}
// ---- ohne Besitzerin-Schlüssel (kein RootAdmin) kein Aufruf
$GLOBALS['__sa_superuser'] = false; $calls = []; $reply = [200, ['ok' => true, 'items' => []]];
try { rp_action(1, 'rp_list', ['sub' => 'VRChat']); t(false, 'ohne RootAdmin-Sitzung'); } catch (RpError $e) { t(!$calls, 'ohne RootAdmin-Sitzung: kein Aufruf mit dem Besitzerin-Schlüssel'); }
echo "\n$n Prüfungen, $fails Fehler\n"; exit($fails ? 1 : 0);
