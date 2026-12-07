<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für „X über Nitter (Grauzone)“ in der Medien-Seite (inc/modules/nsfwx.php) – nur Mocks, kein Netz, nie echte Instanzen/Konten.
 * Geprüft: NUR die Besitzerin sieht/benutzt Nitter; andere Konten, Gäste, SFW-Modus, „sicher“, Not-Aus, fehlender Besitzerin-Schlüssel,
 * Dienst ohne Nitter ⇒ keine Anfrage an /v1/nitter/…; Reihenfolge und Rückfall; Cursor; Status-Anzeige nur geprüfte Werte.
 *   php tools/tests/nsfw_x_nitter_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nsfw_x_nitter_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$tmp = sys_get_temp_dir() . '/gnxn-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nexusacct.php';
require __DIR__ . '/../../inc/modules/medien.php';
require_once __DIR__ . '/../../inc/modules/nsfwx.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();
set_setting('discord_nsfw_off', '');
set_setting('nsfw_cfg', '{}');
$err = function (callable $f) { try { $f(); } catch (NsfwError $e) { return $e->getMessage(); } return ''; };

putenv('GN_SOCIALAPI_URL'); putenv('GN_SOCIALAPI_KEY'); putenv('GN_SOCIALAPI_OWNER_KEY');
$W = str_repeat('w', 64); $O = str_repeat('o', 64);
$env = $tmp . '/socialapi-web.env';
$writeEnv = function (bool $owner) use ($env, $W, $O) { file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='$W'\n" . ($owner ? "GN_SOCIALAPI_OWNER_KEY='$O'\n" : '')); sa_cfg(true); };
putenv('GN_SOCIALAPI_ENV=' . $env); $writeEnv(true);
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
$nitterCalls = function () use (&$calls) { return array_values(array_filter($calls, fn($c) => strpos($c[0], '/v1/nitter/') !== false)); };
$pathOf = fn(array $c) => (string)parse_url($c[0], PHP_URL_PATH);
$qOf = function (array $c) { parse_str((string)parse_url($c[0], PHP_URL_QUERY), $o); return $o; };
$st = fn(string $id, string $acct, array $x = []) => $x + ['provider' => 'x', 'id' => $id, 'url' => 'https://x.com/' . $acct . '/status/' . $id, 'author' => ['handle' => '@' . $acct], 'description' => 'Text ' . $id,
    'media' => [['type' => 'image', 'url' => 'https://pbs.twimg.com/media/' . $id . '.jpg', 'preview' => 'https://pbs.twimg.com/media/' . $id . '.jpg', 'width' => 100, 'height' => 80]],
    'statistics' => ['likes' => 0, 'shares' => 0], 'nsfw' => true, 'created_at' => '2026-12-0' . (int)substr($id, -1) . 'T10:00:00.000Z', 'platform' => ['nsfw_known' => false, 'via' => 'nitter', 'instance' => 'a.example']];
$fx = fn(string $id, string $acct) => array_merge($st($id, $acct), ['platform' => ['nsfw_known' => true]]);

// Dienst-Zeilen (GET /v1/providers): FxTwitter, X-API, Nitter
$rows = function (string $nitter = 'besitzerin', string $fxacc = 'besitzerin', bool $api = false) {
    return ['fxtwitter' => ['id' => 'fxtwitter', 'enabled' => $fxacc !== 'aus', 'access' => $fxacc],
            'x' => ['id' => 'x', 'enabled' => $api, 'access' => $api ? 'besitzerin' : 'aus', 'budget' => ['used' => 0, 'limit' => 200]],
            'nitter' => ['id' => 'nitter', 'enabled' => $nitter !== 'aus', 'access' => $nitter, 'grey' => true, 'hint' => 'Nitter-RSS',
                         'instances' => [['host' => 'a.example', 'state' => 'ok', 'last_ok' => '2026-12-07T10:00:00.000Z', 'last_fail' => '', 'error' => '', 'retry_after' => 0],
                                         ['host' => 'b.example', 'state' => 'zurueckgestellt', 'last_ok' => '', 'last_fail' => '2026-12-07T10:01:00.000Z', 'error' => 'http_403', 'retry_after' => 540],
                                         ['host' => '<script>', 'state' => 'ok'], ['host' => 'c.example', 'state' => 'böse', 'error' => 'a<b>c', 'last_ok' => '"><x>']]]];
};
set_setting('nsfw_x_0', json_encode(['accounts' => [['name' => 'Artist_1', 'media_only' => true]], 'block' => [], 'tags' => ['fuchs'], 'lang' => '']));
set_setting('nsfw_x_5', json_encode(['accounts' => [['name' => 'Artist_1', 'media_only' => true]], 'block' => [], 'tags' => ['fuchs'], 'lang' => '']));

// ---- Besitzerin, NSFW: Nitter zuerst (Vorgabe), Besitzerin-Schlüssel, adult=1
$GLOBALS['__sa_superuser'] = true; $GLOBALS['__sa_rows'] = $rows();
$replies = ['/v1/nitter/feed/Artist_1' => [200, ['ok' => true, 'cursor' => 'NC1', 'items' => [$st('1000001', 'Artist_1')]]],
            '/v1/nitter/search' => [200, ['ok' => true, 'cursor' => '', 'items' => [$st('1000002', 'Other_2')]]]];
t(nsfw_x_nitter_ready() && nsfw_x_cfg(0)['first'] === 'nitter', 'Besitzerin + Dienst meldet nitter besitzerin: bereit, Vorgabe „Nitter zuerst“');
$calls = [];
$r = nsfw_search('x', '', 'nsfw');
$nc = $nitterCalls();
t(count($r['posts']) === 2 && count($nc) === 2 && $calls[0][0] === $nc[0][0], 'alle gemischt: Konto + Hashtags über Nitter, Nitter zuerst');
t(array_unique(array_map($keyOf, $nc)) === ['owner'] && $qOf($nc[0])['adult'] === '1' && $qOf($nc[0])['type'] === 'media', 'nur der Besitzerin-Schlüssel, immer adult=1, Medien-Reiter');
t($pathOf($nc[1]) === '/v1/nitter/search' && $qOf($nc[1])['type'] === 'hashtags' && $qOf($nc[1])['q'] === 'fuchs', 'Hashtags über Nitter, auch ohne offizielle X-API');
t(!array_filter($calls, fn($c) => strpos($c[0], '/v1/fxtwitter/') !== false), 'FxTwitter nicht gefragt, wenn Nitter liefert');
$p = $r['posts'][0];
t($p['page'] === 'https://x.com/Other_2/status/1000002' || $p['page'] === 'https://x.com/Artist_1/status/1000001', 'Beitrag verlinkt auf x.com, nie auf die Instanz');
t(strpos($p['url'], 'https://pbs.twimg.com/') === 0 && $p['rating'] === 'e', 'Bild nur von pbs.twimg.com (Bild-Proxy-Allowlist), Bewertung 18+ (RSS ohne Kennzeichen)');
// Seite 2: Cursor mit „!“ ⇒ nur Nitter
$cur = $r['cursor'];
t(nsfw_x_cursor_unpack($cur) === ['!artist_1' => 'NC1'], 'Cursor von Nitter mit „!“ markiert');
$replies['/v1/nitter/feed/Artist_1?NC1'] = [200, ['ok' => true, 'cursor' => '', 'items' => [$st('1000003', 'Artist_1')]]];
$calls = [];
$r2 = nsfw_search('x', '', 'nsfw', 'new', 2, 40, $cur);
t(count($calls) === 1 && $pathOf($calls[0]) === '/v1/nitter/feed/Artist_1' && $qOf($calls[0])['cursor'] === 'NC1' && count($r2['posts']) === 1, 'Seite 2: nur die Quelle mit Cursor (Nitter)');

// ---- Rückfall: Nitter fällt aus ⇒ FxTwitter; Reihenfolge „api“ ⇒ FxTwitter zuerst
$replies['/v1/nitter/feed/Artist_1'] = [502, ['ok' => false, 'error' => ['code' => 'upstream_error']]];
$replies['/v1/fxtwitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => 'FX1', 'items' => [$fx('1000004', 'Artist_1')]]];
$calls = [];
$r = nsfw_search('x', '@Artist_1', 'nsfw');
t(count($calls) === 2 && strpos($calls[0][0], '/v1/nitter/') !== false && strpos($calls[1][0], '/v1/fxtwitter/') !== false && count($r['posts']) === 1 && nsfw_x_cursor_unpack($r['cursor']) === ['artist_1' => 'FX1'], 'Nitter fällt aus ⇒ FxTwitter (Cursor ohne „!“)');
$replies['/v1/fxtwitter/feed/Artist_1'] = [503, ['ok' => false, 'error' => ['code' => 'provider_paused']]];
$m = $err(fn() => nsfw_search('x', '@Artist_1', 'nsfw'));
t(strpos($m, 'X (Nitter)') !== false && strpos($m, ' / ') !== false, 'beide fallen aus ⇒ eine ruhige Meldung mit beiden Quellen: ' . $m);
$replies['/v1/nitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => '', 'items' => [$st('1000001', 'Artist_1')]]];
$replies['/v1/fxtwitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => '', 'items' => [$fx('1000004', 'Artist_1')]]];
t(nsfw_x_cfg_save(0, json_encode([['name' => 'Artist_1', 'media_only' => true]]), '', null, null, 'api')['first'] === 'api', 'Besitzerin wählt „bisherige Wege zuerst“');
$calls = [];
nsfw_search('x', '@Artist_1', 'nsfw');
t(count($calls) === 1 && strpos($calls[0][0], '/v1/fxtwitter/') !== false, 'Reihenfolge „api“: FxTwitter zuerst, Nitter nur als Rückfall');
t($err(fn() => nsfw_x_cfg_save(0, '[]', '', null, null, 'quatsch')) === 'Ungültige Reihenfolge.', 'ungültige Reihenfolge abgelehnt');
nsfw_x_cfg_save(0, json_encode([['name' => 'Artist_1', 'media_only' => true]]), '', null, null, 'nitter');

// ---- „Nichts gefunden“: warum (eigene Instanz ohne Konto, fremde blockieren) – nur die Besitzerin, feste Texte, nie rohe Dienst-Texte
$replies['/v1/nitter/feed/Artist_1'] = [502, ['ok' => false, 'error' => ['code' => 'upstream_error', 'reason' => 'local_no_sessions', 'public' => 'public_blocked', 'message' => '<b>roh</b>']]];
$replies['/v1/fxtwitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => '', 'items' => []]];
$calls = [];
$r = nsfw_search('x', '@Artist_1', 'nsfw');
t($r['posts'] === [] && count($r['why']) === 1 && strpos($r['why'][0], '@Artist_1 – Nitter: eigene Instanz ohne X-Konto – auf dem Server: „ghostnode nitter konto“; fremde Instanzen blockieren/zurückgestellt.') === 0, 'Nichts gefunden: Grund (eigene Instanz ohne Konto + fremde blockieren): ' . json_encode($r['why'], JSON_UNESCAPED_UNICODE));
t(strpos(json_encode($r, JSON_UNESCAPED_UNICODE), 'roh') === false, 'rohe Dienst-Meldung wird nicht weitergegeben');
$replies['/v1/fxtwitter/feed/Artist_1'] = [503, ['ok' => false, 'error' => ['code' => 'provider_paused']]];
foreach (['local_offline' => 'eigene Instanz antwortet nicht – „ghostnode nitter status“', 'local_rate_limited' => 'X bremst das hinterlegte Konto', 'all_paused' => 'alle Instanzen gerade zurückgestellt', 'quatsch<x>' => 'X (Nitter) meldet Fehler 502'] as $why => $want) {
    $replies['/v1/nitter/feed/Artist_1'] = [502, ['ok' => false, 'error' => ['code' => 'upstream_error', 'reason' => $why]]];
    $m = $err(fn() => nsfw_search('x', '@Artist_1', 'nsfw'));
    t(strpos($m, $want) !== false && strpos($m, '<x>') === false, 'Fehlertext mit Grund „' . $why . '“: ' . $m);
}
$replies['/v1/nitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => '', 'items' => []]];
$replies['/v1/fxtwitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => '', 'items' => []]];
$r = nsfw_search('x', '@Artist_1', 'nsfw');
t($r['why'] === ['@Artist_1 – Nitter antwortet, aber ohne Beiträge.'], 'Nitter leer: Hinweis statt Rätsel');
$src = file_get_contents(__DIR__ . '/../../inc/modules/medien_nsfw.php') . file_get_contents(__DIR__ . '/../../assets/js/nsfw.js');
t(strpos($src, "'why' => nsfw_social_owner() ?") !== false && strpos($src, "r.why.map(esc)") !== false, 'Seite: Grund nur für die Besitzerin, im Browser escaped');
// eigene Instanz in der Statustabelle: nur genau 127.0.0.1:<Port>
$GLOBALS['__sa_rows'] = $rows(); $GLOBALS['__sa_rows']['nitter']['instances'] = [['host' => '127.0.0.1:18100', 'local' => true, 'state' => 'zurueckgestellt', 'error' => 'no_sessions', 'retry_after' => 50],
    ['host' => '10.0.0.1:80', 'local' => true, 'state' => 'ok'], ['host' => '127.0.0.1:18100', 'state' => 'ok'], ['host' => 'a.example', 'state' => 'ok']];
$ns = nsfw_x_nitter_status();
t(array_column($ns, 'host') === ['127.0.0.1:18100', 'a.example'] && $ns[0]['local'] === true && $ns[0]['error'] === 'no_sessions' && $ns[1]['local'] === false, 'Status: eigene Instanz nur als 127.0.0.1:<Port> mit Kennzeichen');
$GLOBALS['__sa_rows'] = $rows();
$replies['/v1/nitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => '', 'items' => [$st('1000001', 'Artist_1')]]];
$replies['/v1/fxtwitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => '', 'items' => [$fx('1000004', 'Artist_1')]]];

// ---- Ansicht: nur die Besitzerin sieht Nitter (Hinweis, Instanzen, Status – nur geprüfte Werte)
$v = nsfw_x_view(0);
t(isset($v['nitter']) && $v['nitter']['ready'] && $v['nitter']['notice'] === NSFW_X_NITTER_NOTICE && strpos(NSFW_X_NITTER_NOTICE, 'Grauzone') !== false && strpos(NSFW_X_NITTER_NOTICE, 'X-Nutzungsbedingungen') !== false && strpos(NSFW_X_NITTER_NOTICE, 'unzuverlässig') !== false, 'Besitzerin: Grauzonen-Hinweis (fremde Instanzen, X-Nutzungsbedingungen, unzuverlässig)');
$hosts = array_column($v['nitter']['instances'], 'host');
t($hosts === ['a.example', 'b.example', 'c.example'] && $v['nitter']['instances'][1]['retry_after'] === 540 && $v['nitter']['instances'][2]['state'] === 'unbekannt'
  && $v['nitter']['instances'][2]['error'] === 'abc' && $v['nitter']['instances'][2]['last_ok'] === '', 'Status: nur gültige Rechnernamen, Zustände, Zeiten und Fehlercodes');
t($v['tags_on'] === true, 'Hashtags gelten als an, wenn Nitter bereit ist');
$src = file_get_contents(__DIR__ . '/../../inc/modules/medien_nsfw.php');
t(strpos($src, "if (!empty(\$xsrc['nitter'])):") !== false && strpos($src, "isset(\$in['first']) ? (string)\$in['first'] : null") !== false, 'Seite: Nitter-Teil nur mit nitter-Ansicht; Reihenfolge wird gespeichert');

// ---- SFW-Modus und „sicher“: nie Nitter
$calls = [];
try { nsfw_search('x', '', 'general'); } catch (NsfwError $e) {}
t($nitterCalls() === [], 'SFW-Modus (Bewertung „general“): keine Anfrage an Nitter');
$calls = [];
$mr = medien_sfw_search(1, 'x', '', 'new', 1, 20);
t($nitterCalls() === [] && array_filter($calls, fn($c) => strpos($c[0], '/v1/fxtwitter/') !== false) && is_array($mr['posts']), 'SFW-Modus der Medien-Seite (medien_sfw_search): FxTwitter ja, Nitter nie');
$calls = [];
try { nsfw_search('x', '', 'safe'); } catch (NsfwError $e) {}
t($nitterCalls() === [], 'Inhalt „sicher“: keine Anfrage an Nitter');
$replies['/v1/fxtwitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => '', 'items' => [array_merge($st('1000006', 'Artist_1'), ['nsfw' => false])]]];
$calls = [];
$r = nsfw_search('x', '@Artist_1', 'safe');
t($r['posts'] === [], 'Beitrag mit Nitter-Herkunft wird außerhalb des NSFW-Abrufs verworfen (fehlende Angabe → verwerfen)');
$m = $err(fn() => nsfw_search('x', '#fuchs', 'safe'));
t(strpos($m, 'Nitter gibt es nur im NSFW-Inhalt') !== false && $nitterCalls() === [], 'Hashtag ohne X-API bei „sicher“: Hinweis, keine Anfrage');

// ---- andere Konten (mit 18+-Tor, FxTwitter „alle“): nie Nitter, auch wenn der Dienst es meldet
$GLOBALS['__sa_superuser'] = false; $GLOBALS['__nsfw_gate18'] = true; $GLOBALS['__sa_rows'] = $rows('besitzerin', 'alle');
$replies['/v1/fxtwitter/feed/Artist_1'] = [200, ['ok' => true, 'cursor' => '', 'items' => [$fx('1000004', 'Artist_1')]]];
$calls = [];
$r = nsfw_search('x', '', 'nsfw', 'new', 1, 40, '', 5);
t(!nsfw_x_nitter_ready() && $nitterCalls() === [] && count($r['posts']) === 1 && array_unique(array_map($keyOf, $calls)) === ['web'], 'anderes Konto: nur FxTwitter mit dem normalen Schlüssel, nie Nitter');
t(($r['why'] ?? null) === [] && nsfw_x_nitter_err(502, ['error' => ['code' => 'upstream_error', 'reason' => 'local_no_sessions']]) === 'X (Nitter) meldet Fehler 502 (upstream_error).', 'anderes Konto: kein „warum“, keine Grauzonen-Gründe');
t(!isset(nsfw_x_view(5)['nitter']) && nsfw_x_nitter_status() === [], 'anderes Konto: keine Nitter-Ansicht, kein Status');
t($err(fn() => nsfw_x_cfg_save(5, '[]', '', null, null, 'nitter')) === 'Nur die Besitzerin wählt die Reihenfolge der X-Quellen.', 'anderes Konto: darf die Reihenfolge nicht setzen');
$m = $err(fn() => nsfw_search('x', '#fuchs', 'nsfw', 'new', 1, 40, '', 5));
t($nitterCalls() === [] && $m !== '', 'anderes Konto: Hashtag ohne X-API ⇒ Fehler, kein Nitter');
t(nsfw_x_nitter_call('/v1/nitter/feed/Artist_1', [])[0] === 403 && $nitterCalls() === [], 'nsfw_x_nitter_call verweigert ohne Besitzerin – ohne Anfrage');
// Gast (keine Sitzung, kein Test-Haken): nie
unset($GLOBALS['__sa_superuser']); $GLOBALS['__nsfw_gate18'] = false;
$calls = [];
t(!nsfw_social_owner() && !nsfw_x_nitter_ready() && nsfw_x_nitter_call('/v1/nitter/feed/a', [])[0] === 403 && $calls === [], 'Gast/ohne Sitzung: nie Nitter');

// ---- Besitzerin, aber: Not-Aus / Dienst ohne Nitter / Nitter aus / ohne Besitzerin-Schlüssel ⇒ nie
$GLOBALS['__sa_superuser'] = true; $GLOBALS['__sa_rows'] = $rows();
set_setting('discord_nsfw_off', '1'); $calls = [];
t(!nsfw_x_nitter_ready() && !isset(nsfw_x_view(0)['nitter']) && $err(fn() => nsfw_search('x', '', 'nsfw')) === 'Unbekannte Bilder-Quelle.' && $calls === [], 'Not-Aus: Nitter aus, keine Anfrage, keine Ansicht');
set_setting('discord_nsfw_off', '');
foreach (['Dienst ohne Nitter' => (fn() => array_diff_key($rows(), ['nitter' => 1]))(), 'Nitter aus' => $rows('aus'), 'Nitter „alle“ (nie gültig)' => $rows('alle')] as $what => $rw) {
    $GLOBALS['__sa_rows'] = $rw; $calls = [];
    try { nsfw_search('x', '', 'nsfw'); } catch (NsfwError $e) {}
    t(!nsfw_x_nitter_ready() && $nitterCalls() === [], $what . ': keine Anfrage an Nitter');
}
$GLOBALS['__sa_rows'] = $rows(); $writeEnv(false); $calls = [];
try { nsfw_search('x', '', 'nsfw'); } catch (NsfwError $e) {}
t(!nsfw_x_nitter_ready() && $nitterCalls() === [], 'ohne Besitzerin-Schlüssel: keine Anfrage an Nitter');
$writeEnv(true);
unset($GLOBALS['__sa_rows']);

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
