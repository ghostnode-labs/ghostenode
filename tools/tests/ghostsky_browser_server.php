<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Testhilfe für ghostsky_browser.js: Wegwerf-Datenbank, Besitzerin mit einem verbundenen Attrappen-Konto, eingebauter PHP-Server.
 * Gibt eine Zeile JSON aus und läuft, bis die Eingabe endet. Kein Netz, nur ausgedachte Inhalte.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$tmp = sys_get_temp_dir() . '/gnskyb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers'); touch(SV_SUPERUSERS_FILE);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site-test.de';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostsky_web.php';
$GLOBALS['FAKE_FILE'] = $tmp . '/fake.json';
require __DIR__ . '/lib/atpc_fake.php';
set_setting('site_url', 'https://site-test.de');
$uid = auth_owner_id() ?: auth_create('betrieb', 'Test-Passwort-123!', 1, 'Test');
$mode = $argv[1] ?? '';
$write = in_array($mode, ['schreiben', 'mitteilungen', 'ordnung', 'listen'], true);
atpc_start($uid, AF_HANDLE, 's', $write, false, $mode === 'mitteilungen', $mode === 'ordnung' || $mode === 'listen');
atpc_finish($uid, ['state' => af_state()['par']['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'], 's');
if ($mode === 'mitteilungen') {   // ausgedachte Mitteilungen zum Gruppieren
    require_once __DIR__ . '/lib/atpc_daten.php';
    $who = fn(string $c, string $name) => af_actor('did:plc:' . str_repeat($c, 24), strtolower($name) . '.beispiel.de', $name);
    $mine = 'at://' . AF_DID . '/app.bsky.feed.post/p1';
    $reply = af_post('n1', $who('b', 'Bert'), 'Was für ein schönes Bild! Wo ist das entstanden?');
    $mention = af_post('n2', $who('c', 'Cora'), 'Schaut mal bei @alice.beispiel.de vorbei.');
    $n = fn(string $reason, array $a, int $h, array $x = []) => $x + ['uri' => 'at://' . $a['did'] . '/app.bsky.feed.' . $reason . '/k' . $h, 'author' => $a, 'reason' => $reason, 'record' => [],
        'isRead' => $h > 5, 'indexedAt' => sprintf('2026-03-01T%02d:00:00Z', 20 - $h)];
    $notes = [];
    foreach ([['b', 'Bert'], ['c', 'Cora'], ['d', 'Dora'], ['e', 'Egon'], ['f', 'Finn']] as $i => [$c, $name]) $notes[] = $n('like', $who($c, $name), $i, ['reasonSubject' => $mine]);
    $notes[] = ['uri' => $reply['uri'], 'record' => $reply['record']] + $n('reply', $reply['author'], 5);
    $notes[] = $n('follow', $who('k', 'Kim'), 6);
    $notes[] = $n('follow', $who('l', 'Lea'), 7);
    $notes[] = ['uri' => $mention['uri'], 'record' => $mention['record']] + $n('mention', $mention['author'], 8);
    af_state(['cfg' => ['notes' => $notes, 'extra' => [$reply, $mention]]] + af_state());
}
if ($mode === 'ordnung') {   // ausgedachte Einstellungen, Profil und Übersichten
    require_once __DIR__ . '/lib/atpc_daten.php';
    $feed = fn(string $r) => 'at://' . AF_DID2 . '/app.bsky.feed.generator/' . $r;
    $prefs = ['preferences' => [['$type' => 'app.bsky.actor.defs#savedFeedsPrefV2', 'items' => [['id' => '1', 'type' => 'timeline', 'value' => 'following', 'pinned' => true], ['id' => '2', 'type' => 'feed', 'value' => $feed('fuchs'), 'pinned' => true],
        ['id' => '3', 'type' => 'list', 'value' => 'at://' . AF_DID . '/app.bsky.graph.list/freunde', 'pinned' => true], ['id' => '4', 'type' => 'feed', 'value' => $feed('fuchs'), 'pinned' => false]]],
        ['$type' => 'app.bsky.actor.defs#mutedWordsPref', 'items' => [['id' => 'w1', 'value' => 'Spoiler', 'targets' => ['content', 'tag'], 'actorTarget' => 'exclude-following', 'expiresAt' => '2099-01-01T00:00:00.000Z']]]]];
    $p = fn(string $d, string $h, string $n) => af_actor($d, $h, $n, ['description' => 'Malt Füchse und sammelt Pilze.', 'viewer' => ['muted' => true]]);
    af_state(['prefs' => json_encode($prefs), 'profile' => ['cid' => 'cid-profil-1', 'value' => '{"$type":"app.bsky.actor.profile","displayName":"Alice Beispiel","description":"Füchsin\nZweite Zeile","createdAt":"2024-01-02T03:04:05.000Z"}'],
        'cfg' => ['mutes' => [$p(AF_DID2, AF_HANDLE2, 'Bert'), $p('did:plc:' . str_repeat('c', 24), 'cora.beispiel.de', 'Cora mit einem ziemlich langen Anzeigenamen')], 'blocks' => [$p(AF_DID2, AF_HANDLE2, 'Bert')]]] + af_state());
}
if ($mode === 'listen') {   // ausgedachte Listen, Sperrliste, Starterpaket, Label-Dienst und Live-Status
    require_once __DIR__ . '/lib/atpc_daten.php';
    $person = fn(string $c, string $h, string $n, array $x = []) => af_actor('did:plc:' . str_repeat($c, 24), $h, $n, $x);
    $live = ['status' => ['status' => 'app.bsky.actor.status#live', 'record' => [], 'isActive' => true, 'expiresAt' => '2099-01-01T00:00:00Z', 'embed' => ['external' => ['uri' => 'https://twitch.beispiel.de/dora', 'title' => 'Dora baut einen Fursuit-Kopf und erzählt dabei', 'description' => '']]]];
    $people = [$person('c', 'carl.beispiel.de', 'Carl Beispiel mit einem ziemlich langen Anzeigenamen'), $person('d', 'dora.beispiel.de', 'Dora', $live), $person('e', 'emil.beispiel.de', 'Emil')];
    $foreign = 'at://' . AF_DID2 . '/app.bsky.graph.list/sperre';
    $lab = 'did:plc:' . str_repeat('l', 24);
    $def = fn(string $id, string $name, string $set) => ['identifier' => $id, 'severity' => 'inform', 'blurs' => 'content', 'defaultSetting' => $set, 'locales' => [['lang' => 'de', 'name' => $name, 'description' => 'Kennzeichnet Beiträge, die ' . $name . ' enthalten.']]];
    $L = fn(string $k) => 'at://' . AF_DID . '/app.bsky.graph.list/' . $k;
    af_state(['records' => ['app.bsky.graph.list/l1' => ['purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Freunde', 'description' => 'Leute, die ich gern lese.'],
            'app.bsky.graph.list/l2' => ['purpose' => 'app.bsky.graph.defs#modlist', 'name' => 'Werbekonten'],
            'app.bsky.graph.list/p1' => ['purpose' => 'app.bsky.graph.defs#referencelist', 'name' => 'Fuchsrudel'],
            'app.bsky.graph.starterpack/s1' => ['name' => 'Fuchsrudel', 'description' => 'Zum Einstieg.', 'list' => $L('p1')],
            'app.bsky.graph.listitem/i1' => ['list' => $L('l1'), 'subject' => $people[0]['did']], 'app.bsky.graph.listitem/i2' => ['list' => $L('l1'), 'subject' => $people[1]['did']],
            'app.bsky.graph.listitem/i3' => ['list' => $L('p1'), 'subject' => $people[0]['did']], 'app.bsky.graph.listitem/i4' => ['list' => $L('p1'), 'subject' => $people[2]['did']]],
        'mutedlists' => [$foreign => 1],
        'db' => ['people' => $people, 'lists' => [$foreign => ['uri' => $foreign, 'cid' => 'x', 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'name' => 'Sperrliste gegen Werbung', 'purpose' => 'app.bsky.graph.defs#modlist', 'labels' => []]],
            'items' => [$foreign => [$people[2]]], 'extra' => [af_actor($lab, 'labels.beispiel.de', 'Prüfdienst')],
            'services' => [$lab => ['uri' => 'at://' . $lab . '/app.bsky.labeler.service/self', 'creator' => af_actor($lab, 'labels.beispiel.de', 'Prüfdienst'), 'labels' => [], 'policies' => ['labelValues' => ['spoiler', 'politik'], 'labelValueDefinitions' => [$def('spoiler', 'Spoiler', 'warn'), $def('politik', 'Politik', 'ignore')]]]]],
        'prefs' => json_encode(['preferences' => [['$type' => 'app.bsky.actor.defs#savedFeedsPrefV2', 'items' => [['id' => '1', 'type' => 'timeline', 'value' => 'following', 'pinned' => true]]], ['$type' => 'app.bsky.actor.defs#labelersPref', 'labelers' => [['did' => $lab]]]]])] + af_state());
}
// GhostMedia-Auswahl: eine Bilder-Quelle (e926) als Attrappe über der Bluesky-Attrappe
file_put_contents($tmp . '/medien.php', <<<'MOCK'
<?php
$GLOBALS['__bild'] = $GLOBALS['__net_http'];
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip = '', array $hd = [], string $b = '') {
    $png = function () { $i = imagecreatetruecolor(40, 30); imagefill($i, 0, 0, imagecolorallocate($i, 10, 120, 90)); ob_start(); imagepng($i); return (string)ob_get_clean(); };
    if (str_contains($url, '.e926.net/') || str_contains($url, '.e621.net/') || str_contains($url, '//e926.net/') || str_contains($url, '//e621.net/')) {
        if (!str_contains($url, '/posts.json')) return ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $png(), 'error' => ''];
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $ids = preg_match('/(?:^| )id:(\d+)/', (string)($q['tags'] ?? ''), $mm) ? [(int)$mm[1]] : range(1, 3);
        $S = 'https://static1.e621.net/data/';
        return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'error' => '', 'body' => json_encode(array_map(fn($i) => ['id' => $i, 'rating' => 's', 'tags' => ['wolf'], 'flags' => ['deleted' => false], 'stats' => ['score' => ['total' => $i], 'fav_count' => 0], 'sources' => [],
            'files' => ['meta' => ['ext' => 'png'], 'original' => ['url' => $S . $i . '.png', 'width' => 400, 'height' => 400], 'sample' => ['jpg' => $S . 's' . $i . '.png'], 'preview' => ['jpg' => $S . 'p' . $i . '.png'], 'video' => ['has' => false]]], $ids))];
    }
    return ($GLOBALS['__bild'])($m, $url, $ip, $hd, $b);
};
MOCK);
$router = $tmp . '/router.php';
file_put_contents($router, '<?php $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); chdir(' . var_export($root, true) . ');'
    . ' if (preg_match("#^/assets/[A-Za-z0-9_./-]+$#", $u) && !str_contains($u, "..") && is_file("." . $u)) { $t = ["js" => "text/javascript", "css" => "text/css", "svg" => "image/svg+xml", "json" => "application/json", "webp" => "image/webp", "png" => "image/png"]; header("Content-Type: " . ($t[pathinfo($u, PATHINFO_EXTENSION)] ?? "application/octet-stream")); readfile("." . $u); exit; }'
    . ' define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); $GLOBALS["FAKE_FILE"] = ' . var_export($GLOBALS['FAKE_FILE'], true) . '; require "tools/tests/lib/atpc_fake.php"; ' . ($mode === 'listen' ? 'require "tools/tests/lib/atpc_listen.php"; putenv("GN_LABELS_SYNC_SECRET=" . str_repeat("ab", 32)); putenv("GN_LABELS_HOST=labels.beispiel.de"); putenv("GN_LABELS_DID=did:plc:" . str_repeat("g", 24)); ' : '') . 'require ' . var_export($tmp . '/medien.php', true) . '; if (!empty($_SERVER["HTTP_X_TEST_BREMSE"])) { $GLOBALS["FAKE"] = ["rate" => true]; register_shutdown_function(function () { atpc_q("UPDATE atpc_session SET pause_until = 0"); }); }'
    . ' if (!empty($_SERVER["HTTP_X_TEST_VERLOREN"])) { $GLOBALS["FAKE"] = ["drop_at" => (int)(af_state()["creates"] ?? 0) + 1]; }'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (in_array($u, ["/ghostsky.php", "/session.php", "/datenschutz.php", "/medien.php"], true)) { $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1); exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
echo json_encode(['base' => 'http://127.0.0.1:' . $port, 'owner' => $uid, 'log' => $tmp . '/srv.log']), "\n";
while (fgets(STDIN) !== false) {}
proc_terminate($proc);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
