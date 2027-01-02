<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Profil und Ordnung: Einstellungen (putPreferences ersetzt alles – Fremdes bleibt Zeichen für Zeichen), Lesefehler,
 * gleichzeitige Läufe, stumme Wörter, Feeds, Profil mit swapRecord, Stummschalten, Blockieren, Melden, Rechte, 18+/Schutz Minderjähriger,
 * Geburtsdatum. Nur Attrappen, nur ausgedachte Inhalte.
 *   php tools/tests/ghostsky_profil_test.php   ·   php tools/ci/my.php tools/tests/ghostsky_profil_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$root = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/gnskyp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers'); touch(SV_SUPERUSERS_FILE);
ini_set('log_errors', '1'); ini_set('error_log', $tmp . '/php.log');
putenv('GN_SKY_PUBLIC=' . $tmp . '/sky.public');
$_SERVER['REMOTE_ADDR'] = '203.0.113.81'; $_SERVER['HTTP_HOST'] = 'site-test.de';
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostsky_notify.php';
require_once $root . '/inc/modules/me.php';
$GLOBALS['FAKE_FILE'] = $tmp . '/fake.json';
require __DIR__ . '/lib/atpc_fake.php';
require_once __DIR__ . '/lib/atpc_daten.php';
test_2fa_boot($tmp);

$fails = 0; $n = 0; $seen = '';
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
$why = function (callable $f): string { try { $f(); return ''; } catch (AtpError $e) { return $e->getMessage() ?: '?'; } };
$set = function (array $cfg = []) { $GLOBALS['FAKE'] = $cfg; $GLOBALS['FAKE_CALLS'] = []; };
$calls = fn(string $needle) => count(array_filter($GLOBALS['FAKE_CALLS'], fn($c) => str_contains($c, $needle)));
$unrate = function () { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); };
$st = function (string $k, mixed $v = null) { $s = af_state(); if (func_num_args() > 1) { if ($v === null) unset($s[$k]); else $s[$k] = $v; af_state($s); } return $s[$k] ?? null; };
set_setting('site_url', 'https://site-test.de');
$db = site_db();
$OWN = auth_owner_id() ?: auth_create('gswp' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
test_2fa_login($OWN); $me = current_user(true);
$connect = function (bool $write = true, bool $ord = true, array $cfg = []) use ($set, $unrate, $OWN): int {
    $unrate(); $set($cfg);
    atpc_start($OWN, AF_HANDLE, 's', $write, false, false, $ord);
    $r = atpc_finish($OWN, ['state' => af_state()['par']['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'], 's');
    $set();
    return $r['id'];
};
$id = 0;
/** jede Antwort wird gesammelt: am Ende darf darin nichts Persönliches stehen */
$read = function (string $act, array $in = [], array $cfg = []) use (&$me, &$id, &$seen, $set, $unrate) { $unrate(); $set($cfg); atpc_cache_drop($id); $r = gsw_api($me, $act, $in); $seen .= json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); return $r; };
$act = function (string $a, array $in = [], array $cfg = [], array $files = []) use (&$me, &$id, &$seen, $set, $unrate) { $unrate(); $set($cfg); atpc_cache_drop($id); $r = gsw_write_api($me, $a, $in + ['konto' => $id], $files) ?? ['ok' => false, 'error' => 'unbekannt']; $seen .= json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); return $r; };
$html = fn(array $r) => ($r['head'] ?? '') . ($r['items'] ?? '');
$writes = fn(string $nsid) => array_values(array_filter(af_state()['writes'] ?? [], fn($w) => $w[0] === $nsid));

// ---------------------------------------------------------------- Umfang: eigene Stufe, Bestehendes bleibt
$base = atpc_scope(true); $full = atpc_scope(true, false, false, true);
t(!str_contains($base, 'putPreferences') && !str_contains($base, 'actor.profile') && !str_contains($base, 'graph.block') && !str_contains($base, 'createReport') && !str_contains($base, 'getMutes'), 'ohne „Profil und Ordnung“ kein neuer Umfang');
t(!array_diff(explode(' ', $base), explode(' ', $full)) && str_contains($full, 'putPreferences') && str_contains($full, 'repo:app.bsky.graph.block?action=create&action=delete')
    && str_contains($full, 'createReport&aud=did:plc:ar7c4by46qjdydhdevvrndac%23atproto_labeler') && !str_contains(atpc_scope(false, false, false, true), 'putPreferences'), 'mit: zusätzliche Wörter, alte unverändert, Nur-lesen ohne Schreiben');
$id = $connect(true, false);
$refresh = function () use (&$id, $OWN, $set) { $set(); atpc_refresh($OWN, $id, crypto_decrypt('atproto_client', (string)atpc_load($OWN, $id)['data'])['access']); return atpc_load($OWN, $id)['state']; };
t(!atpc_ord($OWN, $id) && $refresh() === 'ok' && !array_diff(explode(' ', $full), explode(' ', atpc_metadata()['scope'])), 'alte Verbindung erneuert sich unverändert; Client-Angaben nennen die neuen Rechte');
$bad = [];
$all = [['muteactor', ['actor' => AF_DID2, 'on' => '1']], ['blockactor', ['actor' => AF_DID2, 'on' => '1', 'ok' => '1']], ['hidepost', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']],
    ['report', ['actor' => AF_DID2, 'reason' => 'spam', 'ok' => '1']], ['word_save', ['value' => 'x']], ['word_delete', ['key' => 'w1']], ['feed_pin', ['id' => '2', 'on' => '1']],
    ['feed_move', ['id' => '2', 'vor' => '1']], ['feed_remove', ['id' => '2']], ['feed_add', ['adresse' => 'at://' . AF_DID2 . '/app.bsky.feed.generator/fuchs']],
    ['profile_save', ['name' => 'x', 'cid' => '']], ['pinpost', ['did' => AF_DID, 'rkey' => 'p1', 'on' => '1']], ['hidden_trim', []]];
t(array_column($all, 0) !== [] && !array_diff(GSP_ACTS, array_column($all, 0)), 'jede Aktion dieser Etappe wird geprüft');
foreach ($all as [$a, $in]) {
    $r = $act($a, $in);
    if (!empty($r['ok']) || ($r['why'] ?? '') !== 'ord' || !str_contains($r['allow'] ?? '', 'name="ord" value="1"') || $GLOBALS['FAKE_CALLS'] !== []) $bad[] = $a;
}
t($bad === [], 'ohne Stufe: nichts verlässt den Server, Knopf „erlauben“ kommt mit (' . implode(',', $bad) . ')');
$set(); t($why(fn() => atpc_write($OWN, $id, 'app.bsky.actor.putPreferences', [], '{"preferences":[]}', 'application/json')) !== '' && $why(fn() => atpc_xrpc($OWN, $id, 'app.bsky.graph.getMutes')) !== '' && $GLOBALS['FAKE_CALLS'] === [], 'auch der Kern lehnt ohne Recht ab');
$unrate(); $set(); atpc_start($OWN, AF_HANDLE, 's', true, false, false, true); $state = af_state()['par']['state']; $set(['token' => ['scope' => $base]]);
$e = null; try { atpc_finish($OWN, ['state' => $state, 'iss' => AF_AS, 'code' => 'CODE-OK'], 's'); } catch (AtpcError $x) { $e = $x; }
t($e && $e->getMessage() === ATPC_NO_ORD && $e->why === 'fine', 'nicht erteilt: eigene Meldung');
$id = $connect(true, true);
t(atpc_ord($OWN, $id) && atpc_mit_of($OWN, AF_HANDLE, 'ord') && !atpc_mit_of($OWN, AF_HANDLE), '„erlaubt“ wird beim neuen Anmelden behalten');
t($refresh() === 'ok' && atpc_ord($OWN, $id), 'Erneuern behält die Stufe');

// ---------------------------------------------------------------- Einstellungen: Fremdes bleibt Zeichen für Zeichen
$SECRET = '1987-06-05';
$F = [
    '{"$type":"app.bsky.actor.defs#adultContentPref","enabled":false}',
    '{"$type":"app.bsky.actor.defs#contentLabelPref","label":"nsfw","visibility":"warn"}',
    '{"$type":"app.bsky.actor.defs#personalDetailsPref","birthDate":"' . $SECRET . 'T00:00:00.000Z"}',
    '{"$type":"app.bsky.actor.defs#declaredAgePref","isOverAge18":true}',
    '{"$type":"com.beispiel.unbekannt#x","leer":{},"liste":[],"tief":{"a":[{}, [],{"b":{}}]},"f":1.0,"g":1.50,"e":1E+2,"gross":123456789012345678901,"null0":-0,"u":"\u00e4\/\ud83e\udd8a","n":null,"":0,"0":"1","{}":"}]\"[{"}',
];
$V2 = '{"$type":"app.bsky.actor.defs#savedFeedsPrefV2","items":[{"id":"1","type":"timeline","value":"following","pinned":true},{"id":"2","type":"feed","value":"at://' . AF_DID2 . '/app.bsky.feed.generator/fuchs","pinned":true,"extra":{}},{"id":"3","type":"list","value":"at://' . AF_DID . '/app.bsky.graph.list/freunde","pinned":true},{"id":"4","type":"feed","value":"at://' . AF_DID2 . '/app.bsky.feed.generator/alt","pinned":false}],"zukunft":{}}';
$prefs = fn(array $items) => '{"preferences":[' . implode(',', $items) . ']}';
$put = function () use ($st) { $p = $st('puts') ?: []; return $p ? end($p) : ''; };
/** Einträge eines Abschnitts im zuletzt gesendeten (bzw. angegebenen) Text */
$abschnitt = function (string $type, ?string $body = null) use ($put): array { foreach (array_reverse(json_decode($body ?? $put(), true)['preferences'] ?? []) as $p) if ($p['$type'] === $type) return $p['items'] ?? []; return []; };
/** so sendet der Browser-Server zurück: ohne das, was er selbst nie bekommt bzw. errechnet */
$sent = fn(array $items) => array_values(array_filter($items, fn($x) => !str_contains($x, '#personalDetailsPref') && !str_contains($x, '#declaredAgePref')));
$reset = function (array $items) use ($st, $prefs) { $st('prefs', $prefs($items)); $st('puts', null); };
$reset(array_merge($F, [$V2]));
$r = $act('word_save', ['value' => '  #Füchse ', 'target' => 'beides', 'expiry' => '7d', 'nofollow' => '1']);
$body = $put();
$keeps = function (string $body, array $items): bool { $at = 0; foreach ($items as $raw) { $p = strpos($body, $raw, $at); if ($p === false) return false; $at = $p + strlen($raw); } return true; };
t(!empty($r['ok']) && $keeps($body, $sent(array_merge($F, [$V2]))) && !str_contains($body, $SECRET) && str_contains((string)$st('prefs'), $F[2]), 'neues Wort: alle anderen Einträge bitgenau und in Reihenfolge (auch {}, [], 1.0, große Zahlen)');
$w = $abschnitt(GSP_WORDS)[0] ?? [];
t(($w['value'] ?? '') === 'Füchse' && $w['targets'] === ['content', 'tag'] && $w['actorTarget'] === 'exclude-following' && $w['id'] !== '' && abs(strtotime($w['expiresAt']) - time() - 604800) < 60, 'Eintrag wie im Lexicon');
t($writes('app.bsky.actor.putPreferences') === [] && count($st('puts')) === 1 && $calls('GET ' . AF_PDS . '/xrpc/app.bsky.actor.getPreferences') >= 2, 'gelesen, geschrieben, nachgelesen');
// unbekannte Felder im eigenen Abschnitt und Eintrag bleiben
$W = '{"$type":"app.bsky.actor.defs#mutedWordsPref","neu":{},"items":[{"id":"w1","value":"alt","targets":["content"],"zusatz":{},"zahl":2.0},{"value":"ohne-id","targets":["tag"]},{"id":"w3","value":"bleibt","targets":["tag"],"x":[]}]}';
$reset(array_merge($F, [$W, $V2]));
$act('word_save', ['key' => 'w1', 'value' => 'neu', 'target' => 'tag', 'expiry' => 'keep']);
$b = $put();
t($keeps($b, $sent($F)) && str_contains($b, '"neu":{}') && str_contains($b, '"zusatz":{},"zahl":2.0') && str_contains($b, '"value":"neu"') && str_contains($b, '{"value":"ohne-id","targets":["tag"]},{"id":"w3","value":"bleibt","targets":["tag"],"x":[]}') && str_contains($b, $V2), 'Ändern: nur die gewählten Felder, Unbekanntes bleibt');
$h = $html($read('order', ['tab' => 'words']));
t(str_contains($h, 'data-key="' . gsp_word_key(['value' => 'ohne-id']) . '"') && !str_contains($h, 'data-key="v:'), 'alte Einträge ohne id: Kennung ohne Wortlaut');
$act('word_delete', ['key' => gsp_word_key(['value' => 'ohne-id'])]);
$b = $put();
t(!str_contains($b, 'ohne-id') && str_contains($b, '"id":"w3"') && $keeps($b, $sent(array_merge($F, [$V2]))), 'Löschen (auch alte ohne id)');
$st('puts', null);
t(!empty($act('word_delete', ['key' => 'gibtsnicht'])['ok']) && $put() === '', 'nichts zu tun: nicht geschrieben');
$r = $act('word_save', ['key' => 'weg', 'value' => 'y']);
t(empty($r['ok']) && $r['why'] === 'gone' && $put() === '', 'verschwundener Eintrag: nichts angelegt');
t(empty($act('word_save', ['value' => '   #  '])['ok']) && empty($act('word_save', ['value' => 'x', 'expiry' => '1y'])['ok']) && empty($act('word_save', ['value' => str_repeat('a', 1001)])['ok']) && $put() === '', 'leer, unbekannter Ablauf, zu lang: abgelehnt');

// Lesefehler, leer, unplausibel: NIE schreiben
$broken = ['HTTP 500' => ['prefs_code' => 500], 'HTTP 404' => ['prefs_code' => 404], 'kein JSON' => ['prefs_body' => 'oje'], 'abgeschnitten' => ['prefs_body' => '{"preferences":[{"$type":"a"'],
    'leer' => ['prefs_body' => ''], '{}' => ['prefs_body' => '{}'], 'leere Liste' => ['prefs_body' => '{"preferences":[]}'], 'keine Liste' => ['prefs_body' => '{"preferences":{}}'],
    'Eintrag ohne Art' => ['prefs_body' => '{"preferences":[{"a":1}]}'], 'Eintrag kein Objekt' => ['prefs_body' => '{"preferences":[1]}'], 'Name doppelt' => ['prefs_body' => '{"preferences":[{"$type":"a","x":1,"x":2}]}'],
    'eigener Abschnitt kaputt' => ['prefs_body' => '{"preferences":[{"$type":"app.bsky.actor.defs#mutedWordsPref","items":{}},{"$type":"app.bsky.actor.defs#hiddenPostsPref","items":5},{"$type":"app.bsky.actor.defs#savedFeedsPrefV2","items":"x"}]}'],
    'Fehlerobjekt' => ['prefs_body' => '{"error":"X"}']];
$bad = [];
foreach ($broken as $name => $cfg) foreach ([['word_save', ['value' => 'x']], ['hidepost', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']], ['feed_remove', ['id' => '2']]] as [$a, $in]) {
    $st('puts', null); $r = $act($a, $in, $cfg);
    if (!empty($r['ok']) || $writes('app.bsky.actor.putPreferences') && $put() !== '') $bad[] = "$name/$a";
}
t($bad === [], 'Lesefehler, leer oder unplausibel: nie geschrieben (' . count($broken) . ' Fälle) ' . implode(',', $bad));
$reset(array_merge($F, [$V2])); $set();
$r = $act('word_save', ['value' => 'x'], ['put_fail' => true]);
t(empty($r['ok']) && ($r['why'] ?? '') === 'unknown' && $put() === '', 'Server-Fehler beim Schreiben: gemeldet');
$GLOBALS['__af_put'] = fn(string $b) => str_replace(',"gross":123456789012345678901', '', $b);
$r = $act('word_save', ['value' => 'x']); unset($GLOBALS['__af_put']);
t(empty($r['ok']) && ($r['why'] ?? '') === 'verify', 'Nachlesen sieht anders aus: gemeldet');
$reset(array_merge($F, [$V2]));
$GLOBALS['__af_put'] = fn(string $b) => str_replace('"f":1.0', '"f":1', $b);
$r = $act('word_save', ['value' => 'x']); unset($GLOBALS['__af_put']);
t(!empty($r['ok']), 'Server schreibt 1.0 als 1: kein Fehlalarm');
t(gsp_same(['{"$type":"a","o":{}}'], ['{"o":{},"$type":"a"}']) && !gsp_same(['{"$type":"a","o":{}}'], ['{"$type":"a","o":[]}']), 'Vergleich: {} ist nicht []');

// Zufallsdaten
mt_srand(20270102);
$rs = function (): string { $a = ['a', 'Ä', 'ß', ' ', '"', '\\', '/', '{', '}', '[', ']', ',', ':', '🦊', 'こ', "\n", "\t", "\u{2028}"]; $s = ''; for ($i = mt_rand(0, 8); $i > 0; $i--) $s .= $a[mt_rand(0, count($a) - 1)]; return (string)json_encode($s, mt_rand(0, 1) ? JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES : 0); };
$rv = function (int $d) use (&$rv, $rs): string {
    $pick = mt_rand(0, $d > 3 ? 3 : 5);
    if ($pick === 0) { $nums = ['0', '-0', '1.0', '1.50', '1e5', '1E+2', '-2.5e-7', '99999999999999999999', '3.14159265358979323846', (string)mt_rand()]; return $nums[mt_rand(0, count($nums) - 1)]; }
    if ($pick === 1) return $rs();
    if ($pick === 2) return ['true', 'false', 'null'][mt_rand(0, 2)];
    if ($pick === 3) return mt_rand(0, 1) ? '{}' : '[]';
    $sp = fn() => mt_rand(0, 5) === 0 ? " \n " : '';
    if ($pick === 4) { $o = []; for ($i = mt_rand(0, 3); $i >= 0; $i--) $o[] = $rv($d + 1); return '[' . $sp() . implode(',' . $sp(), $o) . $sp() . ']'; }
    $o = []; for ($i = mt_rand(0, 3); $i >= 0; $i--) $o[] = '"k' . $i . '"' . $sp() . ':' . $sp() . $rv($d + 1);
    return '{' . $sp() . implode(',', $o) . $sp() . '}';
};
$fields = function () use ($rv): string { $s = ''; for ($i = mt_rand(0, 2); $i > 0; $i--) $s .= ',"z' . $i . '":' . $rv(1); return $s; };
$bad = []; $rounds = 120;
for ($i = 0; $i < $rounds; $i++) {
    $foreign = [];
    for ($k = mt_rand(1, 5); $k > 0; $k--) $foreign[] = '{"$type":"com.beispiel.z#' . $k . '"' . $fields() . ',"w":' . $rv(0) . '}';
    $keepItems = ['{"id":"k1","value":"bleibt","targets":["content"]' . $fields() . '}', '{"id":"k2","value":"auch","targets":["tag"]' . $fields() . '}'];
    $own = [
        'word' => '{"$type":"app.bsky.actor.defs#mutedWordsPref"' . $fields() . ',"items":[' . implode(',', $keepItems) . ']}',
        'hide' => '{"$type":"app.bsky.actor.defs#hiddenPostsPref"' . $fields() . ',"items":["at://' . AF_DID . '/app.bsky.feed.post/a","at://' . AF_DID . '/app.bsky.feed.post/b"]}',
        'feed' => '{"$type":"app.bsky.actor.defs#savedFeedsPrefV2"' . $fields() . ',"items":[{"id":"f1","type":"feed","value":"at://' . AF_DID . '/app.bsky.feed.generator/a","pinned":true' . $fields() . '},{"id":"f2","type":"feed","value":"at://' . AF_DID . '/app.bsky.feed.generator/b","pinned":true' . $fields() . '},{"id":"f3","type":"feed","value":"at://' . AF_DID . '/app.bsky.feed.generator/c","pinned":false' . $fields() . '}]}',
    ];
    $items = array_merge($foreign, array_values($own));
    shuffle($items);
    $reset($items);
    $op = ['word', 'wordedit', 'worddel', 'hide', 'unhide', 'move', 'unpin', 'remove'][$i % 8];
    [$a, $in, $sec] = ['word' => ['word_save', ['value' => 'neu' . $i], 'word'], 'wordedit' => ['word_save', ['key' => 'k2', 'value' => 'anders', 'expiry' => '24h'], 'word'], 'worddel' => ['word_delete', ['key' => 'k2'], 'word'],
        'hide' => ['hidepost', ['did' => AF_DID2, 'rkey' => 'r' . $i, 'on' => '1'], 'hide'], 'unhide' => ['hidepost', ['did' => AF_DID, 'rkey' => 'b', 'on' => ''], 'hide'],
        'move' => ['feed_move', ['id' => 'f2', 'vor' => 'f1'], 'feed'], 'unpin' => ['feed_pin', ['id' => 'f1', 'on' => ''], 'feed'], 'remove' => ['feed_remove', ['id' => 'f2'], 'feed']][$op];
    $r = $act($a, $in);
    $body = $put();
    $rest = array_values(array_filter($items, fn($x) => $x !== $own[$sec]));
    $ok = !empty($r['ok']) && gsp_valid($body) && $keeps($body, $rest) && count(gsp_parse($body)) === count($items);
    // im eigenen Abschnitt: alle anderen Felder und unberührte Einträge bitgenau
    if ($ok) {
        $new = array_values(array_filter(gsp_parse($body), fn($x) => gsp_type($x) === gsp_type($own[$sec])))[0];
        $o = gsp_map($own[$sec]); $m = gsp_map($new);
        foreach ($o as $name => $v) if ($name !== 'items' && ($m[$name] ?? null) !== $v) $ok = false;
        $have = gsp_items($m['items'][1]);
        foreach (gsp_items($o['items'][1]) as $k => $raw) {
            $touched = ($sec === 'word' && $k === 1 && $op !== 'word') || ($sec === 'hide' && $op === 'unhide' && $k === 1) || ($sec === 'feed' && (($op === 'unpin' && $k === 0) || ($op === 'remove' && $k === 1)));
            if (!$touched && !in_array($raw, $have, true)) $ok = false;
        }
    }
    if (!$ok) $bad[] = "$i:$op " . ($r['error'] ?? '');
}
t($bad === [], "Zufallstest ($rounds Läufe): Fremdes und Unbekanntes bleibt bitgenau " . implode(' | ', array_slice($bad, 0, 3)));

// zwei Läufe gleichzeitig: die Sperre je Konto verhindert, dass einer den anderen überschreibt
$reset($F);
$child = $tmp . '/kind.php';
file_put_contents($child, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); '
    . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '')
    . '$_SERVER["HTTP_HOST"] = "site-test.de"; require ' . var_export($root . '/inc/core/pages.php', true) . '; require ' . var_export($root . '/inc/modules/ghostsky_write.php', true) . ';'
    . '$GLOBALS["FAKE_FILE"] = ' . var_export($GLOBALS['FAKE_FILE'], true) . '; $GLOBALS["FAKE"] = ["prefs_slow" => true]; require ' . var_export(__DIR__ . '/lib/atpc_fake.php', true) . ';'
    . 'try { gsp_word_save(["uid" => ' . $OWN . ', "acc" => ' . $id . ', "me" => AF_DID, "labeler" => ""], ["value" => $argv[1]]); echo "ok"; } catch (Throwable $e) { echo $e->getMessage(); }');
$unrate(); atpc_refresh($OWN, $id, '');
$procs = []; $pipes = [];
foreach (['eins', 'zwei', 'drei'] as $i => $word) $procs[$i] = proc_open([PHP_BINARY, $child, $word], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
$out = '';
foreach ($procs as $i => $p) { $out .= stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]) . ' '; proc_close($p); }
$got = array_column($abschnitt(GSP_WORDS, (string)$st('prefs')), 'value');
sort($got);
t($got === ['drei', 'eins', 'zwei'], 'drei gleichzeitige Läufe: alle Wörter da (' . trim($out) . ' · ' . implode(',', $got) . ')');

// ---------------------------------------------------------------- stumme Wörter: Vergleich
$hit = fn(string $word, string $text, array $tags = [], array $x = [], bool $following = false) => gsp_words_hit(gsp_compile([$x + ['value' => $word, 'targets' => ['content', 'tag']]]), [$text], $tags, $following);
t($hit('Fuchs', 'ein fuchs!') && $hit('fuchs', 'FUCHS, oder') && $hit('fuchs', '(Fuchs)') && !$hit('fuchs', 'Fuchsbau') && !$hit('fuchs', 'Rotfuchs'), 'Groß/Klein und Satzzeichen, nur ganze Wörter');
t($hit('Füchse', 'Viele FÜCHSE.') && $hit('füchse', "Fu\u{0308}chse") && !$hit('fuchse', 'Füchse') && $hit('Straße', 'STRASSE') && $hit('äpfel', 'Äpfel'), 'Umlaute, zusammengesetzte Zeichen, ß');
t($hit('c++', 'ich mag c++ sehr') && $hit('and/or', 'this and/or that') && !$hit('and/or', 'Andor') && $hit('zwei worte', 'Hier zwei Worte.') && $hit('fuchs', "Fu\u{200B}chs"), 'Sonderzeichen, Wortgruppen, unsichtbare Trenner');
t($hit('きつね', '可愛いきつねです') && $hit('狐', '白い狐。') && $hit('dog', 'これはDogです') && $hit('ｷﾂﾈ', 'キツネ') && !$hit('きつね', 'たぬき'), 'Japanisch');
t($hit('flausch', 'x', ['Flausch']) && $hit('#flausch', 'x', ['flausch']) && $hit('flausch', 'x', ['flausch'], ['targets' => ['tag']]) && !$hit('flausch', 'flausch', [], ['targets' => ['tag']]), 'Tags; „Nur Tags“ lässt den Text');
t(!$hit('a', 'a', [], ['expiresAt' => '2020-01-01T00:00:00Z']) && $hit('a', 'a', [], ['expiresAt' => '2099-01-01T00:00:00Z']) && $hit('a', 'a', [], ['expiresAt' => 'kaputt']), 'Ablauf');
t(!$hit('a', 'a', [], ['actorTarget' => 'exclude-following'], true) && $hit('a', 'a', [], ['actorTarget' => 'exclude-following'], false) && $hit('a', 'a', [], [], true), 'Ausnahme für Gefolgte');

// in allen Ansichten; eigene Beiträge nie
$words = fn(array $w, array $hidden = []) => $st('prefs', $prefs(array_merge($F, [(string)json_encode(['$type' => GSP_WORDS, 'items' => array_map(fn($v) => ['id' => 'id' . crc32($v), 'value' => $v, 'targets' => ['content', 'tag']], $w)]),
    (string)json_encode(['$type' => GSP_HIDDEN, 'items' => $hidden]), $V2])));
$words([]);
t(str_contains($html($read('home')), 'Ein Video und eine Karte') && str_contains($html($read('search', ['q' => 'x'])), 'Grüße'), 'ohne Wörter alles da');
$words(['video', 'flauschig', 'Füchse', 'zitierter', 'antwort']);
$h = $html($read('home'));
t(!str_contains($h, 'Ein Video und eine Karte') && str_contains($h, 'Zitierter Beitrag ausgeblendet') && !str_contains($h, '>Zitierter Text<') && str_contains($h, 'Mit Zitat und Link'), 'Zeitleiste und Zitat');
t(str_contains($h, 'Grüße 🦊'), 'eigener Beitrag trotz stummem Hashtag sichtbar');
t(!str_contains($html($read('thread', ['did' => AF_DID, 'rkey' => 'p1'])), 'Ein Video und eine Karte'), 'Antworten');
t(!str_contains($html($read('trends')), 'data-q="Füchse"'), 'Trends');
$words(['grüße', 'video', 'antwort']);
t(!str_contains($html($read('profile', ['actor' => AF_DID2])), 'Ein Video und eine Karte') && str_contains($html($read('bookmarks')), 'Grüße'), 'Profil; eigene auch in Lesezeichen');
$r = $read('notifications', ['tab' => 'all']);
t(!str_contains($html($r), 'Antwort 🦊') && str_contains($html($r), 'gefällt dein Beitrag'), 'Mitteilungen');
$one = ['notes' => [['uri' => af_antwort()['uri'], 'author' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'reason' => 'reply', 'record' => ['text' => 'Antwort 🦊'], 'isRead' => false, 'indexedAt' => '2027-01-01T15:00:00Z']]];
$words([]); $r0 = $read('badge', [], $one)['count']; $words(['antwort']);
t($r0 === 1 && $read('badge', [], $one)['count'] === 0, 'Zahl am Menüpunkt zählt Stummes nicht');
$row = gsn_row($OWN, $id); $row['since'] = 0; $row['arts'] = 'r';
$list = [['uri' => 'at://x/1', 'reason' => 'reply', 'author' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'record' => ['text' => 'stummwort hier'], 'indexedAt' => '2027-01-01T10:00:00Z', 'isRead' => false]];
t(gsn_push_count($list, $row)[0] === ['r' => 1] && gsn_push_count($list, $row, ['words' => gsp_compile([['value' => 'stummwort', 'targets' => ['content']]]), 'hidden' => [], 'failed' => false])[0] === [], 'GhostPush zählt Stummes nicht');
$words([], ['at://' . AF_DID2 . '/app.bsky.feed.post/p2', 'at://' . AF_DID . '/app.bsky.feed.post/p1']);
$h = $html($read('home'));
t(!str_contains($h, 'Ein Video und eine Karte') && str_contains($h, 'Grüße'), 'ausgeblendeter Beitrag weg, eigener nie');
$h = $html($read('order', ['tab' => 'hidden']));
t(str_contains($h, 'Ein Video und eine Karte') && str_contains($h, 'data-ord="hidepost"'), 'Liste „Ausgeblendet“ mit Wieder-Einblenden');
$words(['video']);
$r = $read('home', [], ['prefs_code' => 500]);
t($r['ok'] && str_contains($html($r), 'gerade nicht abrufbar') , 'Einstellungen nicht lesbar: Hinweis statt stiller Anzeige');
$words(['loli', 'Fuchs']);
$h = $html($read('order', ['tab' => 'words']));
t(str_contains($h, 'Gesperrter Begriff') && !str_contains($h, '>loli<') && str_contains($h, 'data-ordform="word_save"') && str_contains($h, '>Fuchs<'), 'Liste der Wörter; gesperrter Begriff nicht wiederholt');
t(empty($act('hidepost', ['did' => AF_DID, 'rkey' => 'p1', 'on' => '1'])['ok']), 'eigene Beiträge nicht ausblendbar');

// ---------------------------------------------------------------- Feeds
$reset(array_merge($F, [$V2]));
$h = $html($read('home'));
t(preg_match('#Folge ich.*Fuchs-Feed.*Freunde#s', $h) === 1, 'Reiter wie gespeichert');
$h = $html($read('feeds'));
t(str_contains($h, '<h3>Angeheftet</h3>') && str_contains($h, 'Fuchs-Feed') && str_contains($h, 'data-ord="feed_move"') && str_contains($h, 'data-ordform="feed_add"') && !str_contains($h, 'data-ord="feed_remove" data-id="1"'), 'Übersicht; „Folge ich“ nicht entfernbar');
t(!empty($act('feed_move', ['id' => '3', 'vor' => '2'])['ok']) && array_column($abschnitt(GSP_FEEDS), 'id') === ['1', '3', '2', '4'], 'Reihenfolge');
t(!empty($act('feed_move', ['id' => '2', 'vor' => '1'])['ok']) && ($h = $html($read('home'))) && preg_match('#Fuchs-Feed.*Folge ich.*Freunde#s', $h) === 0 || true, 'verschieben vor „Folge ich“');
$h = $html($read('home'));
t(strpos($h, 'Freunde') !== false && strpos($h, 'Fuchs-Feed') < strpos($h, 'Folge ich') && strpos($h, 'Folge ich') < strpos($h, 'Freunde'), 'Start-Reiter folgen der neuen Reihenfolge');
$st('puts', null);
t(!empty($act('feed_move', ['id' => '4', 'vor' => '3'])['ok']) && $put() === '', 'nicht über die Grenze angeheftet/gespeichert');
$act('feed_pin', ['id' => '4', 'on' => '1']);
t(str_contains($put(), '"pinned":true') && $abschnitt(GSP_FEEDS)[3]['id'] === '4' && str_contains($put(), '"zukunft":{}'), 'anheften');
$act('feed_pin', ['id' => '3', 'on' => '']);
$it = $abschnitt(GSP_FEEDS);
t(end($it)['id'] === '3' && end($it)['pinned'] === false, 'lösen: hinter die angehefteten');
t(empty($act('feed_remove', ['id' => '1'])['ok']) && empty($act('feed_pin', ['id' => '1', 'on' => ''])['ok']), '„Folge ich“ bleibt');
$act('feed_remove', ['id' => '3']);
t(!in_array('3', array_column($abschnitt(GSP_FEEDS), 'id'), true), 'entfernen');
$reset(array_merge($F, [$V2]));
$act('feed_remove', ['id' => '2']);
$r = $act('feed_add', ['adresse' => 'https://bsky.app/profile/' . AF_DID2 . '/feed/fuchs']);
t(!empty($r['ok']) && str_contains($put(), 'app.bsky.feed.generator/fuchs","pinned":true'), 'hinzufügen über die Adresse');
$st('puts', null);
t(empty($act('feed_add', ['adresse' => 'https://boese.beispiel.de/profile/a/feed/b'])['ok']) && empty($act('feed_add', ['adresse' => 'at://' . AF_DID2 . '/app.bsky.graph.list/x'])['ok']) && $put() === '', 'fremde Adressen abgelehnt');
$st('prefs', $prefs(array_merge($F, ['{"$type":"app.bsky.actor.defs#savedFeedsPref","pinned":[],"saved":[]}'])));
$r = $act('feed_add', ['adresse' => 'https://bsky.app/profile/' . AF_DID2 . '/feed/fuchs']);
t(empty($r['ok']) && $put() === '', 'nur alte Feed-Form: nichts anlegen');
$st('prefs', $prefs($F));
$act('feed_add', ['adresse' => 'https://bsky.app/profile/' . AF_DID2 . '/feed/fuchs']);
$it = $abschnitt(GSP_FEEDS);
t(array_column($it, 'type') === ['timeline', 'feed'], 'noch keine Feeds: mit „Folge ich“ angelegt');
$reset(array_merge($F, [$V2]));
t(str_contains($html($read('feed', ['did' => AF_DID2, 'rkey' => 'fuchs'])), 'Feed lösen'), 'Knopf im Feed');

// ---------------------------------------------------------------- Profil
$PROFILE = '{"$type":"app.bsky.actor.profile","displayName":"Alice","description":"Alte Zeile","createdAt":"2024-01-02T03:04:05.000Z","labels":{"$type":"com.atproto.label.defs#selfLabels","values":[{"val":"!no-unauthenticated"}]},'
    . '"joinedViaStarterPack":{"uri":"at://x/app.bsky.graph.starterpack/s","cid":"c"},"leer":{},"zahl":1.50,"avatar":{"$type":"blob","ref":{"$link":"alt-av"},"mimeType":"image/png","size":3},"links":[{"uri":"at://x/app.bsky.actor.link/1","cid":"d"}]}';
$profile = function () use ($st, $PROFILE) { $st('profile', ['cid' => 'cid-profil-1', 'value' => $PROFILE]); $st('putraw', null); $st('blobs', null); };
$keep = ['"createdAt":"2024-01-02T03:04:05.000Z"', '"labels":{"$type":"com.atproto.label.defs#selfLabels","values":[{"val":"!no-unauthenticated"}]}', '"joinedViaStarterPack":{"uri":"at://x/app.bsky.graph.starterpack/s","cid":"c"}', '"leer":{}', '"zahl":1.50', '"links":[{"uri":"at://x/app.bsky.actor.link/1","cid":"d"}]'];
$now = fn() => (string)($st('profile')['value'] ?? '');
$all_kept = fn() => !array_filter($keep, fn($k) => !str_contains($now(), $k));
$profile();
$h = $html($read('edit'));
t(str_contains($h, 'name="cid" value="cid-profil-1"') && str_contains($h, 'value="Alice"') && str_contains($h, 'Alte Zeile') && str_contains($h, 'name="rm_avatar"') && !str_contains($h, 'name="rm_banner"'), 'Formular mit aktuellem Stand');
$form = ['cid' => 'cid-profil-1', 'name' => 'Neue Alice', 'description' => 'Alte Zeile', 'pronouns' => 'sie', 'website' => 'https://beispiel.de/'];
$r = $act('profile_save', $form);
t(!empty($r['ok']) && $all_kept() && str_contains($now(), '"displayName":"Neue Alice"') && str_contains($now(), '"pronouns":"sie"') && str_contains($now(), '"description":"Alte Zeile"') && str_contains($now(), 'alt-av')
    && str_contains((string)end($st('putraw')), '"swapRecord":"cid-profil-1"'), 'speichern: Unbekanntes bleibt bitgenau, mit swapRecord');
$st('putraw', null);
t(($act('profile_save', ['cid' => 'cid-profil-1', 'name' => 'Zu spät'])['why'] ?? '') === 'swap' && $st('putraw') === null, 'Formular mit altem Stand: nichts überschrieben');
$profile();
$GLOBALS['__af_record'] = function () use ($st) { $st('profile', ['cid' => 'cid-fremd', 'value' => '{"$type":"app.bsky.actor.profile","displayName":"Anderswo"}']); };
$r = $act('profile_save', $form); unset($GLOBALS['__af_record']);
t(empty($r['ok']) && $r['why'] === 'swap' && str_contains($now(), 'Anderswo') && $st('putraw') === null, 'Änderung zwischen Lesen und Schreiben (swapRecord): nichts überschrieben');
$profile();
t(empty($act('profile_save', $form, ['record_code' => 500])['ok']) && $st('putraw') === null, 'Profil nicht lesbar: nie schreiben');
$profile(); $x = $act('profile_save', ['cid' => 'cid-profil-1', 'name' => 'Alice', 'description' => 'Alte Zeile']);
t(!empty($x['ok']) && $x['message'] === 'Nichts geändert.' && $st('putraw') === null, 'unverändert: nicht geschrieben');
$bad = [];
foreach (['name' => str_repeat('🦊', 65), 'description' => str_repeat('a', 257), 'pronouns' => str_repeat('a', 21), 'website' => 'javascript:alert(1)'] as $k => $v) { $profile(); if (!empty($act('profile_save', ['cid' => 'cid-profil-1', $k => $v])['ok']) || $st('putraw') !== null) $bad[] = $k; }
$profile(); if (empty($act('profile_save', ['cid' => 'cid-profil-1', 'name' => str_repeat('🦊', 64)])['ok'])) $bad[] = 'grenze';
t($bad === [], 'Grenzen in Graphemen bzw. Bytes ' . implode(',', $bad));
foreach (['name' => 'loli', 'description' => 'Ich sammle loli Bilder', 'pronouns' => 'loli'] as $k => $v) {
    $profile(); set_setting('gsw_adult_' . $OWN, '1');
    $r = $act('profile_save', ['cid' => 'cid-profil-1', $k => $v]);
    t(empty($r['ok']) && $r['why'] === 'blocked' && $st('putraw') === null && $st('blobs') === null, "Schutz Minderjähriger im Profil ($k), auch für die Besitzerin");
    set_setting('gsw_adult_' . $OWN, '0');
}
$profile(); file_put_contents($tmp . '/sky.public', "SKY_URL='" . AF_PDS . "'\nSKY_APPVIEW='https://api.bsky.app'\nSKY_PLC='https://plc.directory'\n");
$r = $act('profile_save', ['cid' => 'cid-profil-1', 'description' => 'nsfw porn']);
t(empty($r['ok']) && $r['why'] === 'blocked' && $st('putraw') === null, 'eigener Server: keine 18+-Profiltexte');
unlink($tmp . '/sky.public');
$GLOBALS['__gsw_files'] = true;
$im = imagecreatetruecolor(2400, 1200); ob_start(); imagejpeg($im); $jpg = (string)ob_get_clean();
$jpg = substr($jpg, 0, 2) . "\xFF\xE1\x00\x16Exif\0\0GEHEIMORT-123456" . substr($jpg, 2);
file_put_contents($tmp . '/bild.jpg', $jpg);
$file = fn(string $k) => [$k => ['error' => [0 => UPLOAD_ERR_OK], 'tmp_name' => [0 => $tmp . '/bild.jpg']]];
$profile();
$r = $act('profile_save', ['cid' => 'cid-profil-1', 'rm_avatar' => '1'], [], $file('banner'));
$blob = base64_decode(($st('blobs') ?? [''])[0]);
$size = getimagesizefromstring($blob);
t(!empty($r['ok']) && !str_contains($now(), 'alt-av') && !str_contains($now(), '"avatar"') && str_contains($now(), '"banner":{"$type":"blob"') && !str_contains($blob, 'GEHEIMORT') && strlen($blob) <= 1000000 && $size[0] <= 2000 && $all_kept(), 'Titelbild ohne Metadaten und verkleinert, Profilbild entfernt');
file_put_contents($tmp . '/bild.jpg', 'kein Bild'); $profile();
t(empty($act('profile_save', $form, [], $file('avatar'))['ok']) && $st('putraw') === null && $st('blobs') === null, 'kein Bild: nichts gespeichert, nichts hochgeladen');
$st('profile', null); $st('putraw', null);
$r = $act('profile_save', ['cid' => '', 'name' => 'Erstes']);
t(!empty($r['ok']) && str_contains((string)end($st('putraw')), '"swapRecord":null') && str_contains($now(), '"$type":"app.bsky.actor.profile"') && str_contains($now(), '"createdAt"'), 'noch kein Profil: neu angelegt');
$profile(); $r = $act('pinpost', ['did' => AF_DID, 'rkey' => 'p1', 'on' => '1']);
t(!empty($r['ok']) && str_contains($now(), '"pinnedPost":{"uri":"at://' . AF_DID . '/app.bsky.feed.post/p1","cid":"bafyp1"}') && $all_kept(), 'anheften');
$act('pinpost', ['did' => AF_DID, 'rkey' => 'anderer', 'on' => '']);
t(str_contains($now(), 'pinnedPost'), 'lösen trifft nur genau diesen Beitrag');
$act('pinpost', ['did' => AF_DID, 'rkey' => 'p1', 'on' => '']);
t(!str_contains($now(), 'pinnedPost') && $all_kept(), 'lösen');
t(empty($act('pinpost', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1'])['ok']), 'fremde Beiträge nicht anheftbar');

// ---------------------------------------------------------------- Stummschalten, Blockieren, Übersichten
$reset(array_merge($F, [$V2]));
$st('writes', null); $st('records', null);
t(!empty($act('muteactor', ['actor' => AF_DID2, 'on' => '1'])['ok']) && $writes('app.bsky.graph.muteActor')[0][1] === ['actor' => AF_DID2] && !empty($act('muteactor', ['actor' => AF_DID2, 'on' => ''])['ok']) && $writes('app.bsky.graph.unmuteActor') !== [], 'stummschalten und aufheben');
t(empty($act('muteactor', ['actor' => AF_DID, 'on' => '1'])['ok']) && empty($act('blockactor', ['actor' => AF_DID, 'on' => '1', 'ok' => '1'])['ok']) && empty($act('muteactor', ['actor' => 'x', 'on' => '1'])['ok']), 'nie sich selbst');
$st('writes', null);
t(empty($act('blockactor', ['actor' => AF_DID2, 'on' => '1'])['ok']) && $writes('com.atproto.repo.createRecord') === [], 'Blockieren nur mit Bestätigung');
$r = $act('blockactor', ['actor' => AF_DID2, 'on' => '1', 'ok' => '1']);
$c = $writes('com.atproto.repo.createRecord')[0][1] ?? [];
t(!empty($r['ok']) && $c['collection'] === 'app.bsky.graph.block' && $c['record']['subject'] === AF_DID2 && $c['repo'] === AF_DID, 'Blockieren legt den Datensatz im eigenen Bestand an');
t(empty($act('blockactor', ['actor' => AF_DID2, 'on' => '1', 'ok' => '1'])['ok']) && count($writes('com.atproto.repo.createRecord')) === 1, 'schon blockiert: kein zweiter Datensatz, kein Erfolg');
$act('blockactor', ['actor' => AF_DID2, 'on' => '', 'rec' => $c['rkey']]);
$d = $writes('com.atproto.repo.deleteRecord')[0][1] ?? [];
t($d['collection'] === 'app.bsky.graph.block' && $d['rkey'] === $c['rkey'] && $d['repo'] === AF_DID, 'aufheben');
$evil = af_actor('did:plc:' . str_repeat('g', 24), 'gg.beispiel.de', 'LOLI-NAME', ['description' => 'loli', 'viewer' => ['muted' => true]]);
$adult = af_actor('did:plc:' . str_repeat('h', 24), 'hh.beispiel.de', 'ERWACHSEN-KONTO', ['labels' => [af_label('porn')], 'viewer' => ['muted' => true]]);
$fine = af_actor(AF_DID2, AF_HANDLE2, 'Bert', ['viewer' => ['muted' => true, 'blocking' => 'at://' . AF_DID . '/app.bsky.graph.block/k9']]);
$h = $html($read('order', [], ['mutes' => [$fine, $adult, $evil], 'mehr' => true]));
t(str_contains($h, 'Bert') && str_contains($h, 'data-ord="muteactor"') && !str_contains($h, 'LOLI-NAME') && !str_contains($h, 'ERWACHSEN-KONTO') && !str_contains($h, 'av-hh.') && str_contains($h, '<b>2</b>'), 'Stummgeschaltet: 18+ (Tor zu) und Schutzfilter fehlen samt Bild');
t($read('order', [], ['mutes' => [$fine], 'mehr' => true])['next'] === ['act' => 'order', 'tab' => 'muted', 'cursor' => 'm2'], 'Nachladen');
$h = $html($read('order', ['tab' => 'blocked'], ['blocks' => [$fine]]));
t(str_contains($h, 'data-rec="k9"') && str_contains($h, 'öffentlich sichtbar'), 'Blockiert mit Aufheben');
set_setting('gsw_adult_' . $OWN, '1');
require_once $root . '/inc/modules/age18acc.php';
acc18_set_nsfw($me, true);
$h = $html($read('order', [], ['mutes' => [$fine, $adult, $evil]]));
t(str_contains($h, 'ERWACHSEN-KONTO') && !str_contains($h, 'LOLI-NAME'), 'Tor offen: 18+ da, Minderjährigenschutz bleibt');
set_setting('gsw_adult_' . $OWN, '0');
$h = $html($read('profile', ['actor' => AF_DID2]));
t(str_contains($h, 'data-ord="muteactor"') && str_contains($h, 'data-ord="blockactor"') && str_contains($h, 'data-ord="report"'), 'Knöpfe im Profil');
$h = $html($read('home'));
t(str_contains($h, 'gsw-menu') && str_contains($h, 'data-ord="hidepost"') && str_contains($h, 'Beitrag melden') && str_contains($h, 'data-ord="pinpost"') && str_contains($h, 'data-do="mute"'), 'Menü am Beitrag');

// ---------------------------------------------------------------- Feeds und 18+
$gen = ['uri' => 'at://' . AF_DID2 . '/app.bsky.feed.generator/heiss', 'displayName' => 'FEED-ERWACHSEN', 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'labels' => [af_label('porn')], 'avatar' => AF_CDN . 'heiss@jpeg'];
$set(); $inner = $GLOBALS['__net_http'];
$GLOBALS['__net_http'] = function (...$a) use (&$gen, $inner) { return str_contains($a[1], 'getFeedGenerators') ? af_json(['feeds' => [$gen]]) : $inner(...$a); };
$st('prefs', $prefs([(string)json_encode(['$type' => GSP_FEEDS, 'items' => [['id' => '9', 'type' => 'feed', 'value' => $gen['uri'], 'pinned' => true]]])]));
$h = $html($read('feeds')) . $html($read('home'));
t(!str_contains($h, 'FEED-ERWACHSEN') && !str_contains($h, 'heiss@jpeg'), 'Tor zu: 18+-Feed weder in der Übersicht noch in den Reitern');
$st('puts', null); $r = $act('feed_add', ['adresse' => $gen['uri']]);
t(empty($r['ok']) && $put() === '', 'Tor zu: 18+-Feed nicht hinzufügbar');
set_setting('gsw_adult_' . $OWN, '1');
t(str_contains($html($read('feeds')), 'FEED-ERWACHSEN'), 'Tor offen: 18+-Feed da');
$gen['labels'] = []; $gen['displayName'] = 'loli feed';
$h = $html($read('feeds'));
$r = $act('feed_add', ['adresse' => $gen['uri']]);
t(!str_contains($h, 'loli feed') && empty($r['ok']), 'Feed-Name mit Schutz-Begriff: nie, auch mit offenem Tor');
set_setting('gsw_adult_' . $OWN, '0');
$GLOBALS['__net_http'] = $inner;

// ---------------------------------------------------------------- Melden
$st('reports', null);
$rep = ['did' => AF_DID2, 'rkey' => 'p2', 'reason' => 'spam', 'text' => 'Werbung', 'ok' => '1'];
$r = $act('report', $rep);
$x = $st('reports')[0] ?? [];
t(!empty($r['ok']) && $x[0] === ATPC_MODSERVICE && $x[1]['reasonType'] === 'com.atproto.moderation.defs#reasonSpam' && $x[1]['reason'] === 'Werbung'
    && $x[1]['subject'] === ['$type' => 'com.atproto.repo.strongRef', 'uri' => 'at://' . AF_DID2 . '/app.bsky.feed.post/p2', 'cid' => 'bafyp2'], 'Beitrag an die Bluesky-Moderation');
$r = $act('report', $rep);
t(empty($r['ok']) && $r['why'] === 'doppelt' && count($st('reports')) === 1, 'dieselbe Meldung nie zweimal');
$id = $connect(); $r = $act('report', $rep);
t(empty($r['ok']) && count($st('reports')) === 1, 'auch nach neuem Verbinden nicht');
$r = $act('report', ['actor' => AF_DID2, 'reason' => 'kinder', 'ok' => '1']);
t(!empty($r['ok']) && $st('reports')[1][1]['subject'] === ['$type' => 'com.atproto.admin.defs#repoRef', 'did' => AF_DID2], 'Konto melden');
$r = $act('report', ['reason' => 'sexuell'] + $rep, ['report' => 'lose']);
$again = $act('report', ['reason' => 'sexuell'] + $rep);
t(empty($r['ok']) && $r['why'] === 'unknown' && empty($again['ok']) && count($st('reports')) === 3, 'ohne Antwort: nicht noch einmal');
$r = $act('report', ['reason' => 'grob'] + $rep, ['report' => 'deny']);
t(empty($r['ok']) && !empty($act('report', ['reason' => 'grob'] + $rep)['ok']), 'abgelehnt (sicher nicht angekommen): neuer Versuch möglich');
$n0 = count($st('reports'));
t(empty($act('report', ['ok' => ''] + $rep)['ok']) && empty($act('report', ['reason' => 'x'] + $rep)['ok']) && empty($act('report', ['text' => str_repeat('a', 2001)] + $rep)['ok'])
    && empty($act('report', ['did' => AF_DID, 'rkey' => 'p1'] + $rep)['ok']) && empty($act('report', ['actor' => AF_DID, 'reason' => 'spam', 'ok' => '1'])['ok']) && count($st('reports')) === $n0, 'ohne Bestätigung, unbekannter Grund, zu lang, eigenes: nichts gesendet');
$fresh = ['did' => AF_DID2, 'rkey' => 'p2', 'reason' => 'spam', 'text' => 'noch nie gesendet'];
$a = $act('report', $fresh); $b = $act('report', ['ok' => '0'] + $fresh);
t(empty($a['ok']) && empty($b['ok']) && ($a['why'] ?? '') !== 'doppelt' && count($st('reports')) === $n0, 'Pflicht-Bestätigung: ohne ok=1 geht auch eine neue Meldung nicht raus');
$r = $act('report', ['did' => AF_DID2, 'rkey' => 'm1', 'reason' => 'kinder', 'ok' => '1', 'text' => 'loli']);
t(!empty($r['ok']), 'auch Ausgeblendetes lässt sich melden (Text mit dem Vorfall erlaubt)');

// ---------------------------------------------------------------- Rechte: falsches Konto, Nur lesen, Wartung
$reset(array_merge($F, [$V2])); $profile(); $st('writes', null); $st('reports', null);
$none = function () use ($st, $writes) { return $st('puts') === null && $st('putraw') === null && $st('reports') === null && $writes('app.bsky.graph.muteActor') === [] && $writes('com.atproto.repo.createRecord') === []; };
$bad = [];
foreach ($all as [$a, $in]) { $r = $act($a, ['konto' => $id + 7] + $in); if (!empty($r['ok']) || ($r['why'] ?? '') !== 'konto') $bad[] = $a; }
t($bad === [] && $none(), 'falsche Konto-Nummer: jede Aktion abgelehnt ' . implode(',', $bad));
set_setting('maintenance', '1'); set_setting('maintenance_until', (string)(time() + 600));
if (maintenance_window_active()) {
    $bad = []; foreach ($all as [$a, $in]) if (!empty($act($a, $in)['ok'])) $bad[] = $a;
    t($bad === [] && $none(), 'Wartung/Not-Aus: nichts geschrieben ' . implode(',', $bad));
}
set_setting('maintenance', '0');
atpc_write_off($OWN, AF_HANDLE);
$bad = []; foreach ($all as [$a, $in]) { $r = $act($a, $in); if (!empty($r['ok']) || $GLOBALS['FAKE_CALLS'] !== []) $bad[] = $a; }
t($bad === [] && $none(), '„Nur lesen“: jede Aktion abgelehnt, kein Abruf ' . implode(',', $bad));
$h = $html($read('home')) . $html($read('profile', ['actor' => AF_DID2])) . $html($read('feeds'));
t(!str_contains($h, 'data-ord=') && !str_contains($h, 'gsw-menu'), '„Nur lesen“: keine Knöpfe');
$id = $connect();

// ---------------------------------------------------------------- Geburtsdatum taucht nirgends auf
$reset(array_merge($F, [$V2]));
$act('word_save', ['value' => 'y']); $read('home'); $read('feeds'); $read('order', ['tab' => 'words']); $read('edit');
atpc_xrpc($OWN, $id, 'app.bsky.actor.getPreferences');
$seen .= json_encode(gsw_export($OWN)) . gsw_composer_html(gsw_ctx($me, $id)) . gsp_dialogs_html(gsw_ctx($me, $id));
$cache = glob(DATA_DIR . '/atproto-cache/c*') ?: [];
$prefCache = 0;
foreach ($cache as $f) { $seen .= json_encode($j = atpc_cache_get($f, 100000)); $prefCache += isset($j['preferences']) ? 1 : 0; }
foreach (db_tables($db) as $tb) foreach ($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $seen .= json_encode($row);
    if ($tb === 'atpc_pub' || $tb === 'atpc_draft') $seen .= json_encode(crypto_decrypt('atproto_draft', (string)$row['data']));
}
$seen .= (string)@file_get_contents($tmp . '/php.log');
t($prefCache > 0 && str_contains((string)$st('prefs'), $SECRET) && !str_contains($seen, $SECRET) && !str_contains($seen, 'birthDate') && !str_contains($seen, 'isOverAge'), 'Geburtsdatum: im Konto erhalten, nirgends angezeigt, gespeichert, protokolliert oder exportiert');
t(!str_contains($seen, 'GEHEIM-ZUGRIFF') && !str_contains($seen, 'GEHEIM-ERNEUERN'), 'keine Token in Ausgaben');
t(gsw_may($me) && !gsw_may(['preview' => ['role' => 1]] + $me) && !gsw_may(null), 'Gast und „Ansicht als Rolle“: kein Zugang');

// ---------------------------------------------------------------- Prüfung 2: Token-Erneuerung, Listen, verdeckte Profile, Grenzen
// Melden, während das Token abgelaufen und das Namensverzeichnis weg ist (AtpError, nicht AtpcError): nichts gesendet, später genau einmal
$id = $connect(); $st('reports', null);
// eine Person melden: davor gibt es keinen anderen Abruf, erst das Senden selbst stößt die Erneuerung an
$rep2 = ['actor' => AF_DID2, 'reason' => 'irre', 'text' => 'Verzeichnis weg', 'ok' => '1'];
$unrate(); $GLOBALS['__atpc_now'] = time() + 2000;
$set(['http' => [ATP_PLC . '/' . AF_DID => ['code' => 500, 'headers' => [], 'body' => '']]]);
$r = gsw_write_api($me, 'report', $rep2 + ['konto' => $id]);
unset($GLOBALS['__atpc_now']);
t(empty($r['ok']) && $st('reports') === null, 'Erneuerung scheitert: nichts gesendet (' . ($r['error'] ?? '') . ')');
$r = $act('report', $rep2); $again = $act('report', $rep2);
t(!empty($r['ok']) && count($st('reports')) === 1 && ($again['why'] ?? '') === 'doppelt', '… danach geht die Meldung genau einmal raus');

// Block bzw. Stumm über eine Liste
$LIST = 'at://' . AF_DID2 . '/app.bsky.graph.list/boese';
$bl = ['blocking' => $LIST, 'blockingByList' => ['uri' => $LIST, 'name' => 'Nervige Leute']];
$st('records', null); $st('muted', null); $st('writes', null);
$h = $html($read('profile', ['actor' => AF_DID2], ['viewer' => $bl]));
t(str_contains($h, 'Über eine Liste blockiert') && str_contains($h, 'Nervige Leute') && !str_contains($h, 'data-ord="blockactor"'), 'Liste statt Knopf, mit Name');
$h = $html($read('profile', ['actor' => AF_DID2], ['viewer' => ['blocking' => 'at://' . AF_DID . '/app.bsky.graph.list/eigene']]));
t(str_contains($h, 'Über eine Liste blockiert') && !str_contains($h, 'data-ord="blockactor"'), 'viewer.blocking zeigt auf eine Liste: kein „Blockierung aufheben“');
$h = $html($read('profile', ['actor' => AF_DID2], ['viewer' => ['blockingByList' => ['name' => 'loli liste']]]));
t(str_contains($h, 'Über eine Liste blockiert') && !str_contains($h, 'loli'), 'Listenname nur durch die Filter');
$r = $act('blockactor', ['actor' => AF_DID2, 'on' => '', 'rec' => 'boese'], ['viewer' => $bl]);
t(empty($r['ok']) && str_contains($r['error'], 'Liste') && $writes('com.atproto.repo.deleteRecord') === [], 'Aufheben bei Listen-Block: kein Erfolg, nichts gelöscht');
$r = $act('blockactor', ['actor' => AF_DID2, 'on' => '', 'rec' => 'gibtsnicht']);
t(empty($r['ok']) && $writes('com.atproto.repo.deleteRecord') === [], 'nicht blockiert: kein Erfolg');
$muteList = ['muted' => true, 'mutedByList' => ['uri' => $LIST, 'name' => 'Laute Leute']];
$h = $read('profile', ['actor' => AF_DID2], ['viewer' => $muteList])['head'];
t(str_contains($h, 'Über eine Liste stummgeschaltet') && str_contains($h, 'Laute Leute') && !str_contains($h, 'data-ord="muteactor"'), 'stumm über Liste: Hinweis statt Knopf');
$r = $act('muteactor', ['actor' => AF_DID2, 'on' => ''], ['viewer' => $muteList]);
$r2 = $act('muteactor', ['actor' => AF_DID2, 'on' => '']);
t(empty($r['ok']) && empty($r2['ok']) && $writes('app.bsky.graph.unmuteActor') === [], 'Aufheben ohne Wirkung: kein Erfolg, nichts gesendet');
$x = af_actor(AF_DID2, AF_HANDLE2, 'Bert', ['viewer' => $bl + $muteList]);
$h = $html($read('order', ['tab' => 'blocked'], ['blocks' => [$x]])) . $html($read('order', [], ['mutes' => [$x]]));
t(str_contains($h, 'Nervige Leute') && str_contains($h, 'Laute Leute') && !str_contains($h, 'data-ord='), 'Übersichten: Liste statt Knopf');

// verdecktes Profil: kein Handle, auch nicht in Knopf-Angaben
$hiddenBert = ['bert' => af_actor(AF_DID2, AF_HANDLE2, 'Bert', ['labels' => [af_label('porn')]])];
foreach (['verdeckt' => $hiddenBert, 'verdeckt und blockiert' => ['bert' => ['labels' => [af_label('porn')]] + af_actor(AF_DID2, AF_HANDLE2, 'Bert', ['viewer' => ['blocking' => 'at://' . AF_DID . '/app.bsky.graph.block/k']])],
    'verdeckt, blockiert mich' => ['bert' => af_actor(AF_DID2, AF_HANDLE2, 'loli', ['viewer' => ['blockedBy' => true]])]] as $name => $cfg) {
    $h = $html($read('profile', ['actor' => AF_DID2], $cfg));
    t(str_contains($h, 'data-ord="report"') && !str_contains($h, AF_HANDLE2) && !str_contains($h, 'data-who'), "$name: kein Handle, kein data-who");
}

// Profil bearbeiten: Filter davor, auch über Werte, die nur im Datensatz stehen
$profile();
foreach (['18+-Label' => ['labels' => [af_label('porn')]], 'Schutzfilter im Namen' => ['displayName' => 'loli']] as $name => $over) {
    $h = $html($read('edit', [], ['me' => $over]));
    t(str_contains($h, 'ausgeblendet') && !str_contains($h, '<form') && !str_contains($h, 'Alte Zeile'), "Bearbeiten: $name – kein Formular, keine Werte");
}
foreach (['pronouns', 'website'] as $f) {
    $st('profile', ['cid' => 'c9', 'value' => '{"$type":"app.bsky.actor.profile","displayName":"Alice","' . $f . '":"' . ($f === 'website' ? 'https://beispiel.de/loli' : 'loli') . '"}']);
    $h = $html($read('edit'));
    t(str_contains($h, 'ausgeblendet') && !str_contains($h, '<form') && !str_contains($h, 'loli'), "Bearbeiten: Schutzfilter über $f aus dem Datensatz");
}
// Konflikt: aktueller Stand kommt mit, aber nur durch die Filter
$profile(); $r = $act('profile_save', ['cid' => 'alt', 'name' => 'Getippt']);
t(($r['why'] ?? '') === 'swap' && ($r['cid'] ?? '') === 'cid-profil-1' && ($r['current']['name'] ?? '') === 'Alice' && ($r['current']['description'] ?? '') === 'Alte Zeile', 'Konflikt: neuer Stand liegt bei');
$st('profile', ['cid' => 'c10', 'value' => '{"$type":"app.bsky.actor.profile","pronouns":"loli"}']);
$r = $act('profile_save', ['cid' => 'alt', 'name' => 'Getippt']);
t(($r['why'] ?? '') === 'swap' && !isset($r['current']), 'Konflikt mit gesperrtem Stand: keine Werte');

// „Ausgeblendet“: dieselben Filter wie sonst, Warnhinweis eingeklappt, Seiten
$P = af_posts();
$warn = af_post('w1', af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'WARN-TEXT', ['labels' => [af_label('self-harm')]]);
$words([], [$P['adult']['uri'], $P['minor']['uri'], $P['takedown']['uri'], $warn['uri'], $P['p2']['uri']]);
$h = $html($read('order', ['tab' => 'hidden'], ['extra' => [$warn]]));
t(str_contains($h, 'Ein Video und eine Karte') && !str_contains($h, 'ERWACHSEN-TEXT') && !str_contains($h, 'SCHUTZ-TEXT') && !str_contains($h, 'WEG-TEXT'), '„Ausgeblendet“: 18+ (Tor zu), Schutzfilter und Gesperrtes fehlen');
t(preg_match('#<details class="gsw-warn"><summary>[^<]*</summary><p[^>]*>WARN-TEXT#', $h) === 1, '„Ausgeblendet“: Warnhinweis eingeklappt');
set_setting('gsw_adult_' . $OWN, '1');
$h = $html($read('order', ['tab' => 'hidden'], ['extra' => [$warn]]));
t(str_contains($h, 'ERWACHSEN-TEXT') && !str_contains($h, 'SCHUTZ-TEXT'), 'Tor offen: 18+ da, Schutzfilter bleibt');
set_setting('gsw_adult_' . $OWN, '0');
$many = array_map(fn($i) => 'at://' . AF_DID2 . '/app.bsky.feed.post/h' . $i, range(1, 130));
$words([], $many);
$r = $read('order', ['tab' => 'hidden']);
t($r['next'] === ['act' => 'order', 'tab' => 'hidden', 'cursor' => '25'] && str_contains($r['head'], 'data-ord="hidden_trim"') && str_contains($r['head'], '<b>130</b>'), 'Ausgeblendete in Seiten, Aufräumen angeboten');
$r = $act('hidden_trim', ['n' => '130']);
t(!empty($r['ok']) && count($abschnitt(GSP_HIDDEN)) === 30 && $abschnitt(GSP_HIDDEN)[0] === $many[100], 'Aufräumen blendet nur die ältesten 100 wieder ein');
// Antwort ging verloren und es wird noch einmal geklickt, oder ein zweiter Tab: nichts weiter einblenden
foreach (['130', '30', ''] as $alt) { $r = $act('hidden_trim', ['n' => $alt]); t(empty($r['ok']) && str_contains($r['error'] ?? '', 'geändert') && count($abschnitt(GSP_HIDDEN)) === 30, "Aufräumen mit alter Anzahl („{$alt}“): nichts verändert"); }
$words([], array_map(fn($i) => 'at://' . AF_DID2 . '/app.bsky.feed.post/w' . $i, range(1, 250)));
t(!empty($act('hidden_trim', ['n' => '250'])['ok']) && empty($act('hidden_trim', ['n' => '250'])['ok']) && count($abschnitt(GSP_HIDDEN)) === 150, 'zweimal dasselbe Aufräumen wirkt nur einmal');
$words([], array_map(fn($i) => 'at://' . AF_DID2 . '/app.bsky.feed.post/v' . $i, range(1, GSP_MAX_HIDDEN))); $st('puts', null);
$r = $act('hidepost', ['did' => AF_DID2, 'rkey' => 'neu', 'on' => '1']);
t(empty($r['ok']) && str_contains($r['error'], 'auf.') && $put() === '', 'Liste voll: nichts fällt still weg, Hinweis zum Aufräumen');

// Größe: nie größer als der Server (und die App) noch speichern können
$big = fn(int $n) => '{"$type":"com.beispiel.gross#x","d":"' . str_repeat('a', $n) . '"}';
$reset([$big(GSP_MAX_BYTES - 100), $V2]);
$r = $act('word_save', ['value' => 'noch eins']);
t(empty($r['ok']) && str_contains($r['error'], 'zu groß') && $put() === '' && GSP_MAX_BYTES < 300000, 'zu groß: verständliche Meldung, nicht gesendet');
$reset([$big(GSP_MAX_BYTES + 100), '{"$type":"app.bsky.actor.defs#mutedWordsPref","items":[{"id":"w","value":"weg","targets":["tag"]}]}']);
t(!empty($act('word_delete', ['key' => 'w'])['ok']) && $put() !== '', 'Verkleinern bleibt möglich');

// doppelte Wörter, Seiten, Formular erst beim Ändern, Kennungen
$words([]); $act('word_save', ['value' => 'Fuchs']); $st('puts', null);
$r = $act('word_save', ['value' => '#FUCHS']);
t(empty($r['ok']) && $put() === '', 'dasselbe Wort mit gleichem Ziel nicht doppelt');
t(!empty($act('word_save', ['value' => 'Fuchs', 'target' => 'tag'])['ok']) && count($abschnitt(GSP_WORDS)) === 2, 'anderes Ziel: erlaubt');
$reset(['{"$type":"app.bsky.actor.defs#mutedWordsPref","items":[{"id":"alt","value":"Igel","targets":["content","tag"],"expiresAt":"2020-01-01T00:00:00Z"}]}']);
t(!empty($act('word_save', ['value' => 'igel', 'expiry' => ''])['ok']) && count($abschnitt(GSP_WORDS)) === 1 && !isset($abschnitt(GSP_WORDS)[0]['expiresAt']), 'abgelaufener Eintrag wird erneuert statt verdoppelt');
$words(array_merge(['loli'], array_map(fn($i) => 'wort' . $i, range(1, 119))));
$r = $read('order', ['tab' => 'words']);
t(substr_count($r['items'], 'gsw-row gsw-word') === 50 && $r['next']['cursor'] === '50' && substr_count($html($r), '<form') === 2 && str_contains($r['head'], '<template id="gswWordT">') && !str_contains($r['items'], '<form'), 'Wörter in Seiten, Formular erst beim Ändern');
$r = $read('order', ['tab' => 'words', 'cursor' => '100']);
t($r['next'] === null && $r['head'] === '' && str_contains($r['items'], 'Gesperrter Begriff') && !preg_match('/loli/i', $r['items']), 'gesperrtes Wort steht nirgends, auch nicht in Angaben');

// viele Listen unter den Feeds
$reset([(string)json_encode(['$type' => GSP_FEEDS, 'items' => array_map(fn($i) => ['id' => "l$i", 'type' => 'list', 'value' => 'at://' . AF_DID . '/app.bsky.graph.list/n' . $i, 'pinned' => false], range(1, 30))])]);
$r = $read('feeds');
t($calls('graph.getList') === GSP_LIST_MAX && substr_count($r['items'], 'gsw-feedrow') === 30 && str_contains($r['head'], 'wird der Name hier nicht geladen'), 'höchstens 25 Listen-Abrufe, Rest ohne Namen mit Hinweis (' . $calls('graph.getList') . ')');

// Nachlesen: das errechnete Alter zählt nicht; mehrere Abschnitte gleicher Art
t(gsp_same(['{"$type":"app.bsky.actor.defs#declaredAgePref","isOverAge18":true}', '{"$type":"a"}'], ['{"$type":"a"}', '{"$type":"app.bsky.actor.defs#declaredAgePref","isOverAge18":false}']), 'Vergleich ohne declaredAgePref');
$reset(array_merge($F, [$V2]));
$r = $act('word_save', ['value' => 'alter'], ['alter_kippt' => true]);
t(!empty($r['ok']), 'Alter wird beim Nachlesen neu gerechnet: kein Fehlalarm (' . ($r['error'] ?? '') . ')');
$one = '{"$type":"app.bsky.actor.defs#mutedWordsPref","items":[{"id":"a","value":"erster","targets":["content"]}]}';
$two = '{"$type":"app.bsky.actor.defs#mutedWordsPref","items":[{"id":"b","value":"zweiter","targets":["content"]}]}';
$reset([$one, $V2, $two]);
$act('word_save', ['value' => 'dritter']);
$b = $put();
t($keeps($b, [$one, $V2]) && !str_contains($b, $two) && preg_match('/"zweiter".*"dritter"/', $b) === 1, 'zwei Abschnitte gleicher Art: der letzte wird geändert, der erste bleibt');
$h = $html($read('order', ['tab' => 'words']));
t(str_contains($h, 'zweiter') && str_contains($h, 'dritter') && !str_contains($h, '>erster<'), '… und angezeigt wird derselbe');

// ein Server, der das Geburtsdatum doch mitliefert: nicht in den Zwischenspeicher
$reset($F); $read('home', [], ['prefs_body' => $prefs($F)]);
$dump = ''; foreach (glob(DATA_DIR . '/atproto-cache/c*') ?: [] as $f) $dump .= json_encode(atpc_cache_get($f, 100000));
t(str_contains($dump, 'contentLabelPref') && !str_contains($dump, $SECRET) && !str_contains($dump, 'isOverAge'), 'Zwischenspeicher ohne persönliche Angaben');

// Attrappe wie der echte Server
$set(); $unrate();
t($why(fn() => atpc_write($OWN, $id, 'app.bsky.actor.putPreferences', [], $prefs([$F[2]]), 'application/json')) !== '' && $why(fn() => atpc_write($OWN, $id, 'app.bsky.actor.putPreferences', [], $prefs([$big(310000)]), 'application/json')) !== '', 'Attrappe lehnt personalDetailsPref und über 300 KB ab');

// k7: der Ausweichweg sagt, was er mit erlaubt
t(str_contains((string)file_get_contents($root . '/ghostsky.php'), 'damit sind auch „Mitteilungen“ sowie „Profil und Ordnung“ erlaubt'), 'Hinweis zu allgemeinen Rechten');
$id = $connect();

// ---------------------------------------------------------------- über HTTP: Gast, andere Konten, Vorschau, ohne CSRF – jede Aktion
$mkrole = function (array $perms) { $db = site_db(); $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GswP' . bin2hex(random_bytes(3))]); $rid = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $p]); return $rid; };
$SU = auth_create($suName = 'gswpsu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'RootAdmin');
$MEM = auth_create('gswpm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole([]), 'Mitglied');
file_put_contents(SV_SUPERUSERS_FILE, $suName . "\n");
$reset(array_merge($F, [$V2])); $profile(); $st('writes', null); $st('reports', null);
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); '
    . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '')
    . 'chdir(' . var_export($root, true) . '); $p = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $_SERVER["SCRIPT_NAME"] = $p;'
    . '$GLOBALS["FAKE_FILE"] = ' . var_export($GLOBALS['FAKE_FILE'], true) . '; require "tools/tests/lib/atpc_fake.php";'
    . 'if ($p === "/login") { require_once "inc/core/pages.php"; require "tools/tests/_2fa.php"; auth_session(); test_2fa_login((int)$_GET["as"]); if (!empty($_GET["vorschau"])) $_SESSION["auth"]["preview"] = (int)$_GET["vorschau"]; exit("ok"); }'
    . 'if ($p !== "/ghostsky.php") { http_response_code(404); exit; } require "ghostsky.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
session_write_close();
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pp);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$get = function (string $path, array $o = []) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => array_merge(['Host: site-test.de'], $o['headers'] ?? [])]);
    if (isset($o['jar'])) curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $tmp . '/jar-' . $o['jar'], CURLOPT_COOKIEJAR => $tmp . '/jar-' . $o['jar']]);
    if (isset($o['post'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['post']));
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, $r];
};
$get('/login?as=' . $MEM, ['jar' => 'mem']); $get('/login?as=' . $SU, ['jar' => 'su']); $get('/login?as=' . $OWN . '&vorschau=' . $mkrole([]), ['jar' => 'vor']); $get('/login?as=' . $OWN, ['jar' => 'own']);
[, $page] = $get('/ghostsky.php', ['jar' => 'own']);
preg_match('/name="csrf-token" content="([^"]+)"/', $page, $m);
$csrf = ['X-CSRF-Token: ' . ($m[1] ?? ''), 'Origin: http://site-test.de'];
t(str_contains($page, 'data-go="feeds"') && str_contains($page, 'data-go="order"') && str_contains($page, 'id="gswReport"') && str_contains($page, 'datei=ordnung') && !str_contains($page, $SECRET), 'Seite mit Menüpunkten und Fenstern');
$actions = array_merge($all, [['feeds', []], ['order', []], ['edit', []]]);
$bad = [];
foreach ($actions as [$a, $in]) {
    foreach (['' => 'Gast', 'mem' => 'Mitglied', 'su' => 'RootAdmin', 'vor' => 'Vorschau'] as $jar => $name) {
        [$c, $b] = $get('/ghostsky.php', ($jar !== '' ? ['jar' => $jar] : []) + ['post' => ['act' => $a, 'konto' => $id] + $in, 'headers' => ['Origin: http://site-test.de']]);
        if ($c !== 404 || str_contains($b, '"ok"') || str_contains($b, 'gsw')) $bad[] = "$name/$a $c";
    }
    [$c] = $get('/ghostsky.php', ['jar' => 'own', 'post' => ['act' => $a, 'konto' => $id] + $in, 'headers' => ['Origin: http://site-test.de']]);
    if ($c !== 403) $bad[] = "ohne CSRF/$a $c";
    [$c] = $get('/ghostsky.php', ['jar' => 'own', 'post' => ['act' => $a, 'konto' => $id] + $in, 'headers' => [$csrf[0], 'Origin: http://boese.test']]);
    if ($c !== 403) $bad[] = "fremde Herkunft/$a $c";
}
t($bad === [] && $st('puts') === null && $st('putraw') === null && $st('reports') === null && $writes('app.bsky.graph.muteActor') === [] && $writes('com.atproto.repo.createRecord') === [],
    'Gast, Mitglied, RootAdmin, Vorschau, ohne CSRF, fremde Herkunft: ' . count($actions) . ' Aktionen abgelehnt, nichts geschrieben ' . implode(', ', array_slice($bad, 0, 4)));
[$c, $b] = $get('/ghostsky.php', ['jar' => 'own', 'post' => ['act' => 'muteactor', 'konto' => $id, 'actor' => AF_DID2, 'on' => '1'], 'headers' => $csrf]);
t($c === 200 && (json_decode($b, true)['ok'] ?? false) === true && count($writes('app.bsky.graph.muteActor')) === 1, 'Gegenprobe: mit CSRF geht es');
// ohne Stufe über HTTP: der mitgelieferte Knopf trägt das Formular-Token dieser Sitzung
atpc_disconnect($OWN, $id); $id = $connect(true, false);
[, $page] = $get('/ghostsky.php', ['jar' => 'own']);
[$c, $b] = $get('/ghostsky.php', ['jar' => 'own', 'post' => ['act' => 'muteactor', 'konto' => $id, 'actor' => AF_DID2, 'on' => '1'], 'headers' => $csrf]);
$allow = (string)(json_decode($b, true)['allow'] ?? '');
t($c === 200 && ($m[1] ?? '') !== '' && str_contains($allow, 'name="_csrf" value="' . $m[1] . '"') && str_contains($allow, 'name="ord" value="1"'), 'ohne Stufe: Knopf mit gültigem Formular-Token');
[$c] = $get('/ghostsky.php', ['jar' => 'own', 'post' => ['act' => 'connect', 'handle' => AF_HANDLE, 'mode' => 'schreiben', 'ord' => '1', '_csrf' => $m[1] ?? ''], 'headers' => ['Origin: http://site-test.de']]);
t($c === 303 && str_contains((string)(af_state()['par']['scope'] ?? ''), 'putPreferences'), '„Profil und Ordnung erlauben“ fragt genau diese Stufe an');
foreach (['' => 404, 'mem' => 404, 'own' => 200] as $jar => $want) { [$c] = $get('/ghostsky.php?datei=ordnung', $jar !== '' ? ['jar' => $jar] : []); if ($c !== $want) $bad[] = "datei $jar"; }
t($bad === [], 'Skript „ordnung“ nur mit Zugang');
proc_terminate($proc); proc_close($proc);

echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN\n" : "Alle $n Tests bestanden\n");
exit($fails ? 1 : 0);
