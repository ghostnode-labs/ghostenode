<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Schreiben: Umfang erteilt/nicht erteilt/allgemein, jede Aktion ohne Recht bzw. mit fremder DID/rkey, doppeltes
 * Absenden, Abbruch im Thread, Bilder ohne EXIF, Linkkarte (SSRF), Video, 18+ und Schutzfilter, eigener Server, GhostMedia, Entwürfe.
 * Nur Attrappen, nur ausgedachte Inhalte.   php tools/tests/ghostsky_schreiben_test.php   (bzw. über tools/ci/my.php)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$root = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/gnskys-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers'); touch(SV_SUPERUSERS_FILE);
ini_set('log_errors', '1'); ini_set('error_log', $tmp . '/php.log');
putenv('GN_SKY_PUBLIC=' . $tmp . '/sky.public');
$_SERVER['REMOTE_ADDR'] = '203.0.113.78'; $_SERVER['HTTP_HOST'] = 'site-test.de';
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostsky_write.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/me.php';
$GLOBALS['FAKE_FILE'] = $tmp . '/fake.json';
require __DIR__ . '/lib/atpc_fake.php';
test_2fa_boot($tmp);
$GLOBALS['__gsw_files'] = true;

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
$why = function (callable $f): string { try { $f(); return ''; } catch (AtpError $e) { return $e->getMessage() ?: '?'; } };
$set = function (array $cfg = []) { $GLOBALS['FAKE'] = $cfg; $GLOBALS['FAKE_CALLS'] = []; };
$calls = fn(string $needle) => count(array_filter($GLOBALS['FAKE_CALLS'], fn($c) => str_contains($c, $needle)));
$unrate = function () { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); };
$wipe = function () { $s = af_state(); unset($s['records'], $s['writes'], $s['blobs'], $s['creates'], $s['service'], $s['polls'], $s['video']); af_state($s); };
set_setting('site_url', 'https://site-test.de');
$db = site_db();
$OWN = auth_owner_id() ?: auth_create('gsws' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
test_2fa_login($OWN); $me = current_user(true);
$connect = function (bool $write = false, bool $generic = false, array $cfg = []) use ($set, $unrate, $OWN): int {
    $unrate(); $set($cfg);
    atpc_start($OWN, AF_HANDLE, 's', $write, $generic);
    $r = atpc_finish($OWN, ['state' => af_state()['par']['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'], 's');
    $set();
    return $r['id'];
};
$id = 0;
$act = function (string $a, array $in = [], array $files = []) use (&$me, &$id, $unrate) { $unrate(); atpc_cache_drop($id); return gsw_write_api($me, $a, $in + ['konto' => $id], $files) ?? ['ok' => false, 'error' => 'unbekannt']; };
$writes = fn(?string $coll = null) => array_values(array_filter(af_state()['writes'] ?? [], fn($w) => $coll === null || ($w[1]['collection'] ?? '') === $coll));
$new = fn(array $parts, array $more = [], array $files = []) => $act('publish', $more + ['einmal' => bin2hex(random_bytes(16)), 'parts' => json_encode($parts)], $files);
$file = function (array $list) use ($tmp): array {
    $f = ['name' => [], 'tmp_name' => [], 'error' => []];
    foreach ($list as $bytes) { $p = tempnam($tmp, 'up'); file_put_contents($p, $bytes); $f['name'][] = 'x'; $f['tmp_name'][] = $p; $f['error'][] = UPLOAD_ERR_OK; }
    return $f;
};

// ---------------------------------------------------------------- Umfang
$read = atpc_scope(); $w = atpc_scope(true);
t(str_starts_with($w, $read . ' ') && str_contains($w, 'repo:app.bsky.feed.post?action=create&action=delete') && str_contains($w, 'blob:image/*') && str_contains($w, 'blob:video/mp4')
    && str_contains($w, 'lxm=app.bsky.video.getUploadLimits&lxm=com.atproto.repo.uploadBlob&aud=*') && !str_contains($w, 'update') && !str_contains($w, 'transition') && !str_contains($w, 'chat.'), 'Schreib-Umfang: nur die nötigen Sammlungen, Blobs und Aufrufe');
$id = $connect();
$m = atpc_metadata();
t(!array_diff(explode(' ', $w), explode(' ', $m['scope'])) && str_contains($m['scope'], 'transition:generic') && !array_diff(explode(' ', $read), explode(' ', $m['scope'])), 'Client-Angaben nennen alle möglichen Umfänge, die alten Wörter unverändert');
t(atpc_mode($OWN, $id) === ['write' => false, 'generic' => false], 'Standard: nur lesen');
$denied = [['like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']], ['repost', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']], ['bookmark', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']], ['follow', ['actor' => AF_DID2, 'on' => '1']],
    ['mute', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']], ['delete', ['did' => AF_DID, 'rkey' => 'p1']], ['publish', ['einmal' => str_repeat('a', 32), 'parts' => '[{"text":"x"}]']], ['video', []], ['videostatus', ['video' => 'v' . str_repeat('a', 32)]],
    ['card', ['url' => 'https://karte.beispiel.de/']], ['medien', ['tokens' => '["x"]']]];
$set(); $bad = [];
foreach ($denied as [$a, $in]) if (!empty($act($a, $in)['ok'])) $bad[] = $a;
t($bad === [] && $writes() === [] && $calls('uploadBlob') === 0 && $calls('karte.beispiel') === 0, 'ohne Schreib-Zustimmung: jede Aktion abgelehnt, nichts verlässt den Server' . implode(',', $bad));
t($why(fn() => atpc_write($OWN, $id, 'com.atproto.repo.createRecord', ['collection' => 'app.bsky.feed.post', 'rkey' => atpc_tid(), 'record' => []])) !== '' && $writes() === [], 'auch im Kern abgelehnt');

// nicht erteilt → eigene Meldung mit Ausweichweg; bestehende Verbindung bleibt
$unrate(); $set(['nofine' => true]);
$e = null; try { atpc_start($OWN, AF_HANDLE, 's', true); } catch (AtpcError $x) { $e = $x; }
t($e && $e->getMessage() === ATPC_NO_WRITE && $e->why === 'fine', 'Server lehnt feine Rechte ab: Meldung mit Ausweichweg');
$unrate(); $set(); atpc_start($OWN, AF_HANDLE, 's', true); $st = af_state()['par']['state']; $set(['token' => ['scope' => $read]]);
$e = null; try { atpc_finish($OWN, ['state' => $st, 'iss' => AF_AS, 'code' => 'CODE-OK'], 's'); } catch (AtpcError $x) { $e = $x; }
t($e && $e->getMessage() === ATPC_NO_WRITE && atpc_mode($OWN, $id)['write'] === false && atpc_accounts($OWN)[0]['state'] === 'ok', 'Schreibrechte nicht erteilt: nicht übernommen, alte Verbindung bleibt');
t($why(fn() => atpc_scope_check(['atproto', 'transition:generic', 'transition:chat.bsky'], true, true)) !== '' && $why(fn() => atpc_scope_check(explode(' ', $w . ' repo:app.bsky.actor.profile'), true)) !== '', 'mehr als angefragt (auch Direktnachrichten): abgelehnt');
$id = $connect(false, true);
t(atpc_mode($OWN, $id) === ['write' => false, 'generic' => true] && empty($act('like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1'])['ok']), 'allgemeine Rechte nur zum Lesen: Schreiben bleibt zu');
$id = $connect(true, true);
t(atpc_mode($OWN, $id) === ['write' => true, 'generic' => true] && af_state()['par']['scope'] === 'atproto transition:generic', 'allgemeine Rechte mit Schreiben');
t($why(fn() => atpc_write($OWN, $id, 'com.atproto.repo.createRecord', ['collection' => 'app.bsky.actor.profile', 'rkey' => 'self', 'record' => []])) !== '' && $why(fn() => atpc_write($OWN, $id, 'chat.bsky.convo.sendMessage', [])) !== ''
    && $why(fn() => atpc_write($OWN, $id, 'com.atproto.server.getServiceAuth', ['aud' => 'did:web:x.de', 'lxm' => 'com.atproto.server.deleteAccount'])) !== '', 'auch mit allgemeinen Rechten nur die feste Liste');
$id = $connect(true);
t(atpc_mode($OWN, $id) === ['write' => true, 'generic' => false], 'feine Schreibrechte erteilt');

// ---------------------------------------------------------------- Reagieren
$wipe(); $set();
$r = $act('like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']);
$c = $writes('app.bsky.feed.like')[0] ?? null;
t($r['ok'] && $c[1]['repo'] === AF_DID && $c[1]['record']['subject']['uri'] === 'at://' . AF_DID2 . '/app.bsky.feed.post/p2' && $c[1]['record']['subject']['cid'] === 'bafyp2' && $c[1]['rkey'] === $r['rec'], 'gefällt mir: im eigenen Bestand, Bezug mit cid vom Server');
$act('like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '', 'rec' => $r['rec']]);
t(!isset(af_state()['records']['app.bsky.feed.like/' . $r['rec']]), 'zurückgenommen');
t($act('repost', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1'])['ok'] && count($writes('app.bsky.feed.repost')) === 1, 'teilen');
t($act('bookmark', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1'])['ok'] && $act('bookmark', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => ''])['ok'] && $calls('Bookmark') >= 2, 'Lesezeichen setzen und entfernen');
t($act('mute', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1'])['ok'] && $calls('graph.muteThread') >= 1, 'Gespräch stummschalten');
$r = $act('follow', ['actor' => AF_DID2, 'on' => '1']);
t($r['ok'] && ($writes('app.bsky.graph.follow') !== [] || $r['rec'] !== ''), 'folgen');
t(empty($act('follow', ['actor' => AF_DID, 'on' => '1'])['ok']) && empty($act('like', ['did' => 'https://x', 'rkey' => 'p', 'on' => '1'])['ok']) && empty($act('like', ['did' => AF_DID2, 'rkey' => '..', 'on' => '1'])['ok']), 'sich selbst folgen bzw. erfundene Kennungen: nein');
$before = count($writes());
t(empty($act('delete', ['did' => AF_DID2, 'rkey' => 'p2'])['ok']) && count($writes()) === $before, 'fremden Beitrag löschen: nie');
$act('like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '', 'rec' => '../x']);
t(!array_filter($writes(), fn($x) => ($x[1]['repo'] ?? AF_DID) !== AF_DID || str_contains((string)($x[1]['rkey'] ?? ''), '/')), 'nie ein anderes repo oder ein erfundener Pfad');
t($act('delete', ['did' => AF_DID, 'rkey' => 'p1'])['ok'] && $writes('app.bsky.feed.post')[0][1]['rkey'] === 'p1', 'eigenen Beitrag löschen');
t(!empty($act('like', ['did' => AF_DID2, 'rkey' => 't1', 'on' => '1'])['ok']) === false, 'auf ausgeblendete Beiträge reagieren: nein');

// ---------------------------------------------------------------- Facets, Beitrag, Thread, doppelt, Abbruch
$text = 'Grüße 🦊 an @bert.beispiel.de (https://beispiel.de/ü?a=1). #flauschig #123 mail@bert.beispiel.de';
$f = gsw_facets($text, fn($h) => $h === 'bert.beispiel.de' ? AF_DID2 : '');
$cut = fn(array $x) => substr($text, $x['index']['byteStart'], $x['index']['byteEnd'] - $x['index']['byteStart']);
t(array_map($cut, $f) === ['@bert.beispiel.de', 'https://beispiel.de/ü?a=1', '#flauschig'], 'Facets vom Server: Byte-Positionen, Klammer/Punkt nicht im Link, Zahlen-Tag und Mail-Adresse nicht');
$wipe(); $set();
$r = $new([['text' => $text]], ['lang' => 'de']);
$p = $writes('app.bsky.feed.post')[0][1] ?? [];
t($r['ok'] && $p['record']['langs'] === ['de'] && count($p['record']['facets']) === 3 && $p['record']['facets'][0]['features'][0]['did'] === AF_DID2 && preg_match('/^[2-7a-z]{13}$/D', $p['rkey']) === 1, 'Beitrag mit Sprache und Facets, rkey ist eine TID');
t(empty($new([['text' => str_repeat('🦊', 301)]])['ok']) && $new([['text' => str_repeat('🦊', 300)]])['ok'] && empty($new([['text' => '']])['ok']), 'Grenze: 300 Grapheme; leer geht nicht');
$wipe(); $set();
$once = bin2hex(random_bytes(16)); $in = ['einmal' => $once, 'parts' => json_encode([['text' => 'nur einmal']])];
$a = $act('publish', $in); $b = $act('publish', $in); $c = $act('publish', ['einmal' => $once, 'parts' => json_encode([['text' => 'anderer Text']])]);
t($a['ok'] && $b['ok'] && $b['rkey'] === $a['rkey'] && count($writes('app.bsky.feed.post')) === 1, 'doppeltes Absenden: genau ein Beitrag');
t(empty($c['ok']) && $c['why'] === 'anders' && $c['texte'] === ['nur einmal'] && $c['resume'] && count($writes('app.bsky.feed.post')) === 1, 'gleiche Kennung mit anderem Text: nie „Gesendet“, der Stand wird gezeigt');
$d = $act('publish', ['einmal' => $once, 'stand' => $c['stand'], 'parts' => json_encode([['text' => 'anderer Text']])]);
t($d['ok'] && $d['rkey'] === $a['rkey'] && count($writes('app.bsky.feed.post')) === 1, 'nach dem Bestätigen: der gezeigte Stand, kein zweiter Beitrag');
$db->prepare('UPDATE atpc_pub SET lock_until = ? WHERE einmal = ?')->execute([time() + 100, $once]);
t(str_contains($act('publish', $in)['error'] ?? '', 'Wird gerade gesendet'), 'gleichzeitig: nur einer sendet');
$db->prepare('UPDATE atpc_pub SET lock_until = 0')->execute();
// Antwort verloren (Zeitüberschreitung): Nachsehen statt doppelt
$wipe(); $set(['lose_at' => 1]);
$r = $new([['text' => 'verlorene Antwort']]);
t($r['ok'] && count(af_state()['records']) === 1, 'Antwort ging verloren: derselbe rkey wird gefunden, kein zweiter Beitrag');
// Thread bricht ab und wird fortgesetzt
$wipe(); $set(['fail_at' => 2]);
$once = bin2hex(random_bytes(16)); $in = ['einmal' => $once, 'parts' => json_encode([['text' => 'Teil 1'], ['text' => 'Teil 2'], ['text' => 'Teil 3']]), 'gate' => 'follower,mention', 'quotes' => '0'];
$r = $act('publish', $in);
t(!$r['ok'] && $r['online'] === 1 && $r['total'] === 3 && $r['resume'] && str_contains($r['error'], '1 von 3'), 'Abbruch im Thread: ehrlich „1 von 3“ mit Fortsetzen');
$set(); $r = $act('publish', $in);
$posts = array_filter(af_state()['records'], fn($k) => str_starts_with($k, 'app.bsky.feed.post/'), ARRAY_FILTER_USE_KEY);
$P = array_values($posts);
t($r['ok'] && count($posts) === 3 && $P[1]['reply']['root']['uri'] === $P[2]['reply']['root']['uri'] && $P[2]['reply']['parent']['uri'] === 'at://' . AF_DID . '/' . array_keys($posts)[1] && !isset($P[0]['reply']), 'fortgesetzt: drei Teile richtig verkettet, nichts doppelt');
$gate = array_values(array_filter(af_state()['records'], fn($k) => str_starts_with($k, 'app.bsky.feed.threadgate/'), ARRAY_FILTER_USE_KEY));
$pg = array_filter(af_state()['records'], fn($k) => str_starts_with($k, 'app.bsky.feed.postgate/'), ARRAY_FILTER_USE_KEY);
t(count($gate) === 1 && array_column($gate[0]['allow'], '$type') === ['app.bsky.feed.threadgate#followerRule', 'app.bsky.feed.threadgate#mentionRule'] && count($pg) === 3, 'Antwort-Regel am ersten Beitrag, Zitat-Sperre an jedem');

// ---------------------------------------------------------------- Sende-Ablauf (Prüfung M1)
$later = function () { $GLOBALS['__atpc_now'] = time() + 1000; };          // Zugriffs-Token abgelaufen
$fresh = function () { unset($GLOBALS['__atpc_now'], $GLOBALS['__af_any'], $GLOBALS['__af_hook']); };
$wipe(); $db->exec('DELETE FROM atpc_pub'); $set();
$once = bin2hex(random_bytes(16));
$later(); $set(['http' => [ATP_PLC . '/' . AF_DID => ['code' => 500, 'headers' => [], 'body' => '']]]);
$a = $act('publish', ['einmal' => $once, 'parts' => json_encode([['text' => 'erster Stand']])]);
$fresh(); $set();
$c = $act('publish', ['einmal' => $once, 'parts' => json_encode([['text' => 'geänderter Stand']])]);
$texts = array_column(array_values(array_filter(af_state()['records'] ?? [], fn($k) => str_starts_with($k, 'app.bsky.feed.post/'), ARRAY_FILTER_USE_KEY)), 'text');
t(empty($a['ok']) && $a['resume'] === false && $c['ok'] && $texts === ['geänderter Stand'], 'Namensverzeichnis weg bei abgelaufenem Token: nichts gesendet, der geänderte Text gilt');
// jede Fehlerantwort nennt den Stand
$set(['fail_at' => 2]); $wipe(); $once = bin2hex(random_bytes(16)); $in = ['einmal' => $once, 'parts' => json_encode([['text' => 'A1'], ['text' => 'A2']])];
$act('publish', $in);
$db->prepare('UPDATE atpc_pub SET lock_until = ? WHERE einmal = ?')->execute([time() + 200, $once]);
$a = $act('publish', $in);
$db->exec('UPDATE atpc_pub SET lock_until = 0');
$b = $act('publish', ['einmal' => bin2hex(random_bytes(16)), 'parts' => json_encode([['text' => '']])]);
t($a['resume'] === true && $b['resume'] === false, 'auch „wird gerade gesendet“ und Eingabefehler sagen, ob ein Stand da ist');
// Entwurf nach dem Abbruch, Fortsetzen, Aufräumen: nie doppelt
$d = $act('draft_save', ['data' => json_encode(['parts' => [['text' => 'A1'], ['text' => 'A2']], 'einmal' => $once])]);
$set(); $r = $act('publish', $in + ['draft' => $d['id']]);
t($r['ok'] && count($act('drafts')['items'] ? gsw_draft_rows($OWN) : []) === 0 && count(array_filter(array_keys(af_state()['records']), fn($k) => str_starts_with($k, 'app.bsky.feed.post/'))) === 2, 'aus dem Entwurf fortgesetzt: Entwurf weg, nichts doppelt');
$set(['fail_at' => 2]); $wipe(); $once = bin2hex(random_bytes(16)); $in = ['einmal' => $once, 'parts' => json_encode([['text' => 'C1'], ['text' => 'C2']])];
$act('publish', $in);
$d = $act('draft_save', ['data' => json_encode(['parts' => [['text' => 'C1'], ['text' => 'C2']], 'einmal' => $once])]);
$set(); $GLOBALS['__atpc_now'] = time() + 200000; atpc_purge(); $fresh();
$row = $db->query("SELECT data FROM atpc_pub WHERE einmal = '$once'")->fetchColumn();
$l = $act('draft_load', ['id' => $d['id']]);
$r = $act('publish', $in);
t($row === 'alt' && $l['data']['einmal'] === '' && $l['stand'] === false && str_contains($l['hinweis'], 'abgelaufen') && empty($r['ok']) && str_contains($r['error'], 'abgelaufen') && $r['resume'] === false
    && count(array_filter(array_keys(af_state()['records']), fn($k) => str_starts_with($k, 'app.bsky.feed.post/'))) === 1, 'nach 2 Tagen: Inhalt weg, Kennung gesperrt, Hinweis statt zweitem Senden');
// Hochladen dauert länger als die Sperre, zweiter Klick
$wipe(); $set(); $once = bin2hex(random_bytes(16)); $in = ['einmal' => $once, 'parts' => json_encode([['text' => 'langsam', 'card' => 'https://karte.beispiel.de/']])];
$second = null;
$GLOBALS['__af_any'] = function (string $url) use (&$second, $db, $act, $in) {
    if ($second !== null || !str_ends_with($url, '/bild.png')) return;
    $second = false; $db->exec('UPDATE atpc_pub SET lock_until = 0'); $second = $act('publish', $in);
};
$first = $act('publish', $in); $fresh();
t($second['ok'] && empty($first['ok']) && $first['resume'] === true && count(array_filter(array_keys(af_state()['records']), fn($k) => str_starts_with($k, 'app.bsky.feed.post/'))) === 1, 'abgelaufene Sperre: nur wer sie hat, sendet – ein Beitrag');
// Antwort-Regel und Zitat-Sperre sofort (Prüfung S1)
$wipe(); $set(['fail_at' => 4]);   // 1 Beitrag, 2 Antwort-Regel, 3 Zitat-Sperre, 4 = Teil 2
$act('publish', ['einmal' => bin2hex(random_bytes(16)), 'parts' => json_encode([['text' => 'R1'], ['text' => 'R2']]), 'gate' => 'none', 'quotes' => '0']);
$keys = array_map(fn($k) => explode('/', $k)[0], array_keys(af_state()['records']));
sort($keys);
t($keys === ['app.bsky.feed.post', 'app.bsky.feed.postgate', 'app.bsky.feed.threadgate'], 'Abbruch nach Teil 1: Antwort-Regel und Zitat-Sperre gelten schon');
$db->exec('DELETE FROM atpc_pub'); $db->exec('DELETE FROM atpc_draft');

// ---------------------------------------------------------------- Konto der Seite (Prüfung M2)
$wipe(); $set(); $bad = [];
foreach (['publish' => ['einmal' => str_repeat('e', 32), 'parts' => '[{"text":"falsches Konto"}]'], 'like' => ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1'], 'delete' => ['did' => AF_DID, 'rkey' => 'p1'], 'follow' => ['actor' => AF_DID2, 'on' => '1']] as $a => $in)
    foreach ([$id + 99, 0] as $k) { $r = $act($a, ['konto' => $k] + $in); if (!empty($r['ok']) || ($r['why'] ?? '') !== 'konto') $bad[] = $a; }
t($bad === [] && $writes() === [], 'Seite mit anderem Konto: nichts wird geschrieben' . implode(',', $bad));
$ctx = gsw_ctx($me, $id); atpc_cache_drop($id);
t(str_contains($h = gsw_composer_html($ctx), 'data-konto="' . $id . '"') && str_contains($h, 'Senden als') && str_contains($h, '@' . AF_HANDLE), 'Fenster zeigt „Senden als @handle“ und trägt die Konto-Nummer');
$wipe(); $set();
t($new([['text' => 'niemand']], ['gate' => 'none'])['ok'] && array_values(array_filter(af_state()['records'], fn($k) => str_contains($k, 'threadgate'), ARRAY_FILTER_USE_KEY))[0]['allow'] === [], 'Antworten: niemand');
t(empty($new([['text' => 'x']], ['gate' => 'list:' . AF_DID2 . '|freunde'])['ok']), 'fremde Liste als Regel: nein');
$wipe(); $set();
$r = $new([['text' => 'Antwort']], ['reply' => AF_DID2 . '|p2', 'quote' => AF_DID . '|p1']);
$rec = $writes('app.bsky.feed.post')[0][1]['record'] ?? [];
t($r['ok'] && $rec['reply']['parent']['cid'] === 'bafyp2' && $rec['embed']['$type'] === 'app.bsky.embed.record' && $rec['embed']['record']['cid'] === 'bafyp1', 'Antwort und Zitat: Bezüge holt der Server');

$wipe(); $set(['fail_at' => 1]);
$once = bin2hex(random_bytes(16));
$r = $act('publish', ['einmal' => $once, 'parts' => json_encode([['text' => 'alter Text']])]);
$set(); $r2 = $act('publish', ['einmal' => $once, 'parts' => json_encode([['text' => 'alter Text']])]);
t(!$r['ok'] && $r2['ok'] && count(af_state()['records']) === 1, 'unklarer Fehler beim ersten Teil: Fortsetzen ohne Doppel');
$wipe(); $once = bin2hex(random_bytes(16)); $inner = $GLOBALS['__net_http'];
$GLOBALS['__net_http'] = fn(...$a) => str_ends_with($a[1], 'repo.createRecord') ? af_json(['error' => 'InvalidRecord'], 400) : $inner(...$a);
$r = $act('publish', ['einmal' => $once, 'parts' => json_encode([['text' => 'abgelehnt']])]);
$GLOBALS['__net_http'] = $inner;
$r2 = $act('publish', ['einmal' => $once, 'parts' => json_encode([['text' => 'verbessert']])]);
t(!$r['ok'] && $r['resume'] === false && $r2['ok'] && array_column(array_values(af_state()['records']), 'text') === ['verbessert'], 'sicher nicht angekommen: der geänderte Text wird gesendet');
$k = $act('draft_save', ['data' => json_encode(['parts' => [['text' => 'halb']], 'einmal' => $once])])['id'];
t($act('draft_load', ['id' => (string)$k])['data']['einmal'] === $once, 'angefangenes Senden bleibt im Entwurf fortsetzbar');
$db->prepare('DELETE FROM atpc_draft WHERE id = ?')->execute([$k]);

// ---------------------------------------------------------------- Bilder: EXIF weg, verkleinert
$im = imagecreatetruecolor(2600, 1300); imagefill($im, 0, 0, imagecolorallocate($im, 10, 120, 200));
ob_start(); imagejpeg($im, null, 90); $jpg = (string)ob_get_clean();
$tiff = "II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x06\0\0\0\0\0\0\0";   // Ausrichtung 6 (90°)
$app1 = "Exif\0\0" . $tiff . 'GPS-GEHEIM-52.5200';
$exif = substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpg, 2);
$wipe(); $set();
$r = $new([['text' => 'Bild', 'alts' => ['ein Himmel']]], [], ['img0' => $file([$exif])]);
$blob = base64_decode(af_state()['blobs'][0] ?? '');
$size = getimagesizefromstring($blob) ?: [0, 0];
$e = $writes('app.bsky.feed.post')[0][1]['record']['embed'] ?? [];
t($r['ok'] && str_contains($exif, 'GPS-GEHEIM') && !str_contains($blob, 'GPS-GEHEIM') && !str_contains($blob, 'Exif') && $size[0] === 1000 && $size[1] === 2000 && strlen($blob) <= GSW_IMG_BYTES, 'Bild neu kodiert: kein EXIF/GPS, richtig gedreht, verkleinert');
t($e['images'][0]['alt'] === 'ein Himmel' && $e['images'][0]['aspectRatio'] === ['width' => 1000, 'height' => 2000], 'Alt-Text und Seitenverhältnis');
t(empty($new([['text' => 'x']], [], ['img0' => $file(['<?php echo 1;'])])['ok']) && empty($new([['text' => 'x']], [], ['img0' => $file([$jpg, $jpg, $jpg, $jpg, $jpg])])['ok']), 'kein Bild bzw. mehr als 4: nein');

// ---------------------------------------------------------------- Linkkarte
$wipe(); $set();
$r = $new([['text' => 'Karte', 'card' => 'https://karte.beispiel.de/seite']]);
$x = $writes('app.bsky.feed.post')[0][1]['record']['embed']['external'] ?? [];
t($r['ok'] && $x['title'] === 'Fuchs & Freunde' && $x['description'] === 'Eine Beschreibung' && isset($x['thumb']['ref']), 'Linkkarte vom Server geholt, Bild als Blob');
foreach (['http://127.0.0.1/', 'http://localhost/', 'http://10.0.0.8/', 'file:///etc/passwd', 'https://u:p@karte.beispiel.de/', 'https://karte.beispiel.de:8080/', 'https://um.beispiel.de/x'] as $u) {
    $set(); $r = $act('card', ['url' => $u]);
    if (!empty($r['ok']) || $calls('127.0.0.1') || $calls('localhost') || $calls('10.0.0.8')) t(false, 'SSRF: ' . $u);
}
t(true, 'Linkkarte: interne Adressen, fremde Ports und Weiterleitungen dorthin werden nie abgerufen');

// ---------------------------------------------------------------- Video
$box = fn(string $type, string $body) => pack('N', strlen($body) + 8) . $type . $body;
$full = fn(string $type, string $body) => $box($type, "\0\0\0\0" . $body);
// Beschreibung einer Spur (stsd): Bild mit Kompressor-Name und fremdem Kindblock, Ton mit fremdem Kindblock
$audio = null; $audioVersion = 0;   // eigene Ton-Beschreibung für einzelne Prüfungen
$stsd = function (string $kind, string $codec = '') use ($box, $full, &$audio, &$audioVersion): string {
    $head = str_repeat("\0", 6) . pack('n', 1);
    $e = $kind === 'vide' ? $box($codec ?: 'avc1', $head . str_repeat("\0", 4) . 'HERSTELLERGEHEIM' . str_repeat("\0", 14 - 0) . chr(12) . str_pad('GERAETGEHEIM', 31, "\0") . str_repeat("\0", 4) . $box('avcC', 'einstellungen') . $box('xtra', 'KIND-GEHEIM'))
        : $box('mp4a', $head . str_repeat("\0", 20) . $box('esds', 'toneinstellung') . $box('name', 'KIND-GEHEIM'));
    if ($kind === 'soun' && $audio !== null) return $box('stsd', chr($audioVersion) . "\0\0\0" . pack('N', 1) . $box('mp4a', $audio));
    return $full('stsd', pack('N', 1) . $e);
};
$dref = $box('dinf', $full('dref', pack('N', 1) . $box('alis', "\0\0\0\1" . 'Macintosh HD:Users:PFADGEHEIM')));
$trak = function (int $id, string $kind, int $off, int $len, string $codec = '') use ($box, $full, $stsd, $dref): string {
    return $box('trak', $full('tkhd', pack('NNN', 3800000000, 3800000000, $id) . str_repeat("\0", 68)) . $box('udta', $box("\xA9nam", 'SPURGEHEIM'))
        . $box('mdia', $full('mdhd', pack('NNNN', 3800000000, 3800000000, 1000, 1000) . "\0\0\0\0") . $full('hdlr', "\0\0\0\0" . $kind . str_repeat("\0", 12) . "KAMERANAME\0")
        . $box('minf', $dref . $box('stbl', $stsd($kind, $codec) . $full('stsc', pack('NNNN', 1, 1, 1, 1)) . $full('stsz', pack('NNN', 0, 1, $len)) . $full('stco', pack('NN', 1, $off))))));
};
$build = function (bool $video = true, string $codec = '') use ($box, $full, $trak): string {
    $ftyp = $box('ftyp', 'isom0000');
    $data = 'filmdaten' . 'GPS-SPUR 52.5200/13.4050' . 'tondaten' . 'LOSER-ANHANG 52.5200' . 'TITELBILD-EXIF';
    $at = strlen($ftyp) + 8;
    $moov = $box('moov', $full('mvhd', pack('NNNN', 3800000000, 3800000000, 1000, 1000) . str_repeat("\0", 80)) . $box("\xA9xyz", '+52.5200+013.4050/') . $box('udta', $box("\xA9xyz", '+52.5200+013.4050/'))
        . ($video ? $trak(1, 'vide', $at, 9, $codec) : '') . $trak(2, 'meta', $at + 9, 24) . $trak(3, 'soun', $at + 33, 8) . $trak(4, 'vide', $at + 61, 14, 'jpeg'));
    return $ftyp . $box('mdat', $data) . $box('free', 'FREI-GEHEIM') . $box('skip', 'SKIP-GEHEIM') . $box('SMSG', 'SAMSUNG 52.5200') . $box('uuid', str_repeat('u', 16) . 'UUID-GEHEIM') . $moov;
};
$mp4 = $build();
$clean = (string)gsw_mp4_clean($mp4);
$left = array_filter(['52.5200', 'GEHEIM', 'KAMERANAME', 'GPS-SPUR', 'LOSER', 'SAMSUNG', 'TITELBILD', 'jpeg', pack('N', 3800000000)], fn($x) => str_contains($clean, $x));
t(strlen($clean) === strlen($mp4) && $left === [] && str_contains($clean, 'filmdaten') && str_contains($clean, 'tondaten'), 'MP4: Ort, GPS-Spur, Anhänge, Namen und Zeiten weg; Länge, Bild und Ton gleich' . implode(',', $left));
$v1 = function (int $stsdVersion, string $rest = '') use ($box, $build, &$audio, &$audioVersion) {   // Ton „Version 1“; $rest = unlesbarer Anhang
    $audioVersion = $stsdVersion;
    $audio = str_repeat("\0", 6) . pack('n', 1) . pack('n', 1) . str_repeat("\0", 18) . ($stsdVersion === 0 ? str_repeat("\0", 16) : '') . $box('esds', 'toneinstellung') . $box('name', 'KIND-GEHEIM') . $rest;
    $m = $build();
    $audio = null;
    return $m;
};
$c1 = (string)gsw_mp4_clean($v1(1)); $c0 = (string)gsw_mp4_clean($v1(0));
t(str_contains($c1, 'toneinstellung') && str_contains($c0, 'toneinstellung') && !str_contains($c1 . $c0, 'KIND-GEHEIM'), 'MP4: Ton-Beschreibung Version 1 bleibt heil (QuickTime und ISO)');
t(gsw_mp4_clean($v1(1, 'KAPUTT')) === null, 'MP4: unlesbarer Rest in der Beschreibung → abgelehnt statt geraten');
t(str_contains($clean, 'einstellungen') && str_contains($clean, 'toneinstellung') && gsw_mp4_clean($build(true, 'mjpg')) === null, 'MP4: Codec-Angaben bleiben; Bildspur nur H.264/H.265/AV1/VP9 (Titelbild zählt nicht)');
t(gsw_mp4_clean('kein video') === null && gsw_mp4_clean($build(false)) === null && gsw_mp4_clean(substr($mp4, 0, -7)) === null
    && gsw_mp4_clean(str_replace(pack('NN', 1, strlen($box('ftyp', 'isom0000')) + 8), pack('NN', 1, 999999), $mp4)) === null, 'MP4 ohne Bildspur, abgeschnitten oder mit falschen Verweisen: abgelehnt');
if (trim((string)shell_exec('command -v ffmpeg')) !== '') {
    file_put_contents("$tmp/s.srt", "1\n00:00:00,000 --> 00:00:01,000\nGPSGEHEIM52.5200\n");
    $bad = [];
    foreach (['normal' => '', 'vorn' => '-movflags +faststart', 'stueck' => '-movflags frag_keyframe+empty_moov+default_base_moof', 'stueck2' => '-movflags frag_keyframe+empty_moov', 'alac' => '-c:a alac -f mov'] as $name => $flags) {
        $in = "$tmp/$name.mp4"; $out = "$tmp/$name-rein.mp4";
        exec('ffmpeg -loglevel error -y -f lavfi -i testsrc=d=1:s=64x64:r=10 -f lavfi -i sine=d=1 -i ' . escapeshellarg("$tmp/s.srt") . ' -map 0:v -map 1:a -map 2:s -c:s mov_text -pix_fmt yuv420p -shortest -metadata location=+52.5200+013.4050/ -metadata title=TITELGEHEIM ' . $flags . ' ' . escapeshellarg($in));
        $c = (string)gsw_mp4_clean((string)file_get_contents($in));
        file_put_contents($out, $c);
        if ($c === '' || preg_match('/GEHEIM|52\.5200/', $c)) { $bad[] = $name . ' nicht sauber'; continue; }
        foreach (['v', 'a'] as $stream) {
            $md5 = fn(string $f) => (string)shell_exec('ffmpeg -loglevel error -i ' . escapeshellarg($f) . " -map 0:$stream -f md5 - 2>&1");
            if ($md5($in) !== $md5($out)) $bad[] = "$name $stream";
        }
    }
    t($bad === [], 'MP4 aus ffmpeg (normal und in Stücken, mit Datenspur): bereinigt, Bild und Ton bitgleich ' . implode(',', $bad));
}
$wipe(); $set();
$v = $act('video', [], ['video' => $file([$mp4])]);
t($v['ok'] && af_state()['service'] === [['did:web:video.bsky.app', 'app.bsky.video.getUploadLimits'], ['did:web:pds.beispiel.de', 'com.atproto.repo.uploadBlob']] && !str_contains(base64_decode(af_state()['video']), '52.5200') && !str_contains(json_encode($v), 'DIENST'), 'Video über den Video-Dienst, ohne Ort, Dienst-Token bleibt auf dem Server');
$s1 = $act('videostatus', ['video' => $v['video']]);
t($s1['state'] === 'wartet' && $s1['progress'] === 40 && !isset($s1['blob']) && empty($new([['text' => '', 'video' => $v['video']]])['ok']), 'Fortschritt; unfertig wird nicht gesendet');
$s2 = $act('videostatus', ['video' => $v['video']]);
$r = $new([['text' => 'Film', 'video' => $v['video']]]);
t($s2['state'] === 'fertig' && $r['ok'] && $writes('app.bsky.feed.post')[0][1]['record']['embed']['video']['ref']['$link'] === 'bafvideo', 'fertig: Beitrag mit Video');

// ---------------------------------------------------------------- 18+-Entwurf bei geschlossenem Tor (S2), „Nur lesen“ sofort (S3), Kleinpunkte
$db->exec('DELETE FROM atpc_draft');
$d1 = $act('draft_save', ['data' => json_encode(['parts' => [['text' => 'GEHEIMER-TEXT']], 'labels' => 'porn'])]);
$list = $act('drafts'); $load = $act('draft_load', ['id' => $d1['id']]);
t(!gsw_adult_open($me) && str_contains($list['items'], '18+-Entwurf') && !str_contains($list['items'], 'GEHEIMER-TEXT') && !str_contains($list['items'], 'gsw-draft-open') && empty($load['ok']) && !str_contains(json_encode($load), 'GEHEIMER'), 'Tor zu: 18+-Entwurf ohne Text, nicht ladbar');
$db->exec('DELETE FROM atpc_draft');
$wipe(); $set();
$r = $act('like', ['did' => AF_DID2, 'rkey' => 'weg', 'on' => '', 'rec' => '3kabc234567a2']);
$r2 = $act('follow', ['actor' => AF_DID2, 'on' => '', 'rec' => '3kabc234567a3']);
t($r['ok'] && $r2['ok'] && $calls('getPosts') === 0 && $calls('getProfile') === 0 && count($writes()) === 2, 'Zurücknehmen mit eigener Kennung: ohne den fremden Beitrag bzw. das Profil zu holen');
$count = fn() => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Persönliche Einstellung geändert'")->fetchColumn();
$before = $count(); $set(); $act('like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']); $act('bookmark', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']); $mid = $count(); $new([['text' => 'Protokoll']]); $act('delete', ['did' => AF_DID, 'rkey' => 'p1']);
t($mid === $before && $count() === $before + 2, 'Protokoll nur für Senden und Löschen');
$svc = fn(string $aud, string $lxm) => $why(fn() => atpc_write($OWN, $id, 'com.atproto.server.getServiceAuth', ['aud' => $aud, 'lxm' => $lxm, 'exp' => time() + 60]));
t($svc('did:web:evil.de', 'com.atproto.repo.uploadBlob') !== '' && $svc('did:web:evil.de', 'app.bsky.video.getUploadLimits') !== '' && $svc('did:web:pds.beispiel.de', 'app.bsky.video.getUploadLimits') !== ''
    && $svc('did:web:video.bsky.app', 'app.bsky.video.getUploadLimits') === '' && $svc('did:web:pds.beispiel.de', 'com.atproto.repo.uploadBlob') === '', 'Dienst-Token nur für den Video-Dienst bzw. den eigenen Server');
atpc_write_off($OWN, '@' . AF_HANDLE);
t(atpc_mode($OWN, $id)['write'] === false && empty($act('like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1'])['ok']), '„Nur lesen“ gilt sofort, ohne neue Anmeldung');
$id = $connect(true);

// ---------------------------------------------------------------- Nachprüfung: halber Thread + langer Alt-Text; Fortsetzen ohne Bild/Video
$postsNow = fn() => array_values(array_filter(af_state()['records'] ?? [], fn($k) => str_starts_with($k, 'app.bsky.feed.post/'), ARRAY_FILTER_USE_KEY));
$fresh_ = function () use ($wipe, $set, $db) { $wipe(); $s = af_state(); unset($s['blobs']); af_state($s); $db->exec('DELETE FROM atpc_pub'); $db->exec('DELETE FROM atpc_draft'); $set(); };
$one = fn(string $t, array $more = []) => ['text' => $t] + $more;
$fresh_(); $set(['fail_at' => 2]); $once = bin2hex(random_bytes(16));
$a = $act('publish', ['einmal' => $once, 'parts' => json_encode([$one('B1'), $one('B2')])]);
$set(); $bad = [];
foreach ([400, 1500] as $len) {
    $r = $act('publish', ['einmal' => $once, 'weiter' => '1', 'parts' => json_encode([$one('B1', ['alts' => [str_repeat('x', $len)]]), $one('B2')])]);
    if (!empty($r['ok']) || ($r['why'] ?? '') !== 'anders' || $r['resume'] !== true) $bad[] = $len . ':' . ($r['error'] ?? 'gesendet');
}
$b = $act('publish', ['einmal' => $once, 'weiter' => '1', 'stand' => $r['stand'], 'parts' => json_encode([$one('B1'), $one('B2')])]);
t($bad === [] && $b['ok'] && array_column($postsNow(), 'text') === ['B1', 'B2'], 'halber Thread und zu langer Alt-Text: Stand bleibt, nichts doppelt ' . implode(',', $bad));
$fresh_();
$r = $new([$one('Bild', ['alts' => [str_repeat('ä', 1000)]])], [], ['img0' => $file([af_cfg_png()])]);
t($r['ok'] && mb_strlen($postsNow()[0]['embed']['images'][0]['alt']) === 1000, 'Alt-Text mit 1000 Zeichen geht');
foreach (['mit Text' => 'Foto', 'reiner Bild-Beitrag' => ''] as $name => $text) {
    $fresh_(); $set(['drop_at' => 1, 'http' => [AF_PDS . '/xrpc/com.atproto.repo.getRecord' => ['code' => 502, 'headers' => [], 'body' => '']]]); $once = bin2hex(random_bytes(16));
    $a = $act('publish', ['einmal' => $once, 'parts' => json_encode([$one($text)])], ['img0' => $file([af_cfg_png()])]);
    $set();
    $b = $act('publish', ['einmal' => $once, 'weiter' => '1', 'parts' => json_encode([$one($text)])]);   // aus dem Entwurf: ohne Bild
    $cnt = count($postsNow());
    $c = $act('publish', ['einmal' => $once, 'weiter' => '1', 'stand' => $b['stand'] ?? '', 'parts' => json_encode([$one($text)])]);
    t($a['resume'] && ($b['why'] ?? '') === 'anders' && $b['online'] === 0 && $b['anhang'] === [['bilder' => 1, 'video' => false]] && $cnt === 0 && !empty($c['ok']) && count($postsNow()[0]['embed']['images'] ?? []) === 1,
        'Fortsetzen ohne Bild (' . $name . '): erst der Stand mit Bild zur Bestätigung, dann genau der');
}
$fresh_(); $v = $act('video', [], ['video' => $file([$mp4])]); $act('videostatus', ['video' => $v['video']]); $act('videostatus', ['video' => $v['video']]);
$set(['drop_at' => 1]); $once = bin2hex(random_bytes(16));
$a = $act('publish', ['einmal' => $once, 'parts' => json_encode([$one('Film', ['video' => $v['video']])])]);
$set(); $b = $act('publish', ['einmal' => $once, 'weiter' => '1', 'parts' => json_encode([$one('Film')])]);
$c = $act('publish', ['einmal' => $once, 'weiter' => '1', 'stand' => $b['stand'] ?? '', 'parts' => json_encode([$one('Film')])]);
t($a['resume'] && ($b['anhang'] ?? null) === [['bilder' => 0, 'video' => true]] && !empty($c['ok']) && isset($postsNow()[0]['embed']['video']), 'Fortsetzen ohne Video: der Stand mit Video wird bestätigt und gesendet');
$fresh_();
$r = $act('publish', ['einmal' => bin2hex(random_bytes(16)), 'weiter' => '1', 'parts' => json_encode([$one('nur Text')])]);
t(empty($r['ok']) && $r['why'] === 'leer' && $r['resume'] === false && $writes() === [], 'Fortsetzen ohne gespeicherten Stand: nichts wird still neu gebaut');
$fresh_(); require_once $root . '/inc/modules/age18acc.php';
acc18_set_nsfw($me, true); $set(['drop_at' => 1]); $once = bin2hex(random_bytes(16));
$act('publish', ['einmal' => $once, 'labels' => 'porn', 'parts' => json_encode([$one('HEIKEL-TEXT')])]);
acc18_set_nsfw($me, false); $set();
$r = $act('publish', ['einmal' => $once, 'weiter' => '1', 'labels' => '', 'parts' => json_encode([$one('anders')])]);
t(empty($r['ok']) && !str_contains(json_encode($r), 'HEIKEL') && $postsNow() === [] && $r['resume'] === true, '18+-Tor zu: der gespeicherte Stand wird weder gezeigt noch gesendet');
$fresh_();

// ---------------------------------------------------------------- Schlussprüfung: bestätigter Stand mit Bild übersteht vorübergehende Fehler
$stuck = function () use ($act, $file, $one, $fresh_, $set): array {   // Bild-Beitrag bleibt stecken, aus dem Entwurf: Stand bestätigen
    $fresh_(); $set(['drop_at' => 1]); $once = bin2hex(random_bytes(16));
    $act('publish', ['einmal' => $once, 'parts' => json_encode([$one('Fest')])], ['img0' => $file([af_cfg_png()])]);
    $set(); $in = ['einmal' => $once, 'weiter' => '1', 'parts' => json_encode([$one('Fest')])];
    return $in + ['stand' => $act('publish', $in)['stand'] ?? ''];
};
$dir = ['http' => [ATP_PLC . '/' . AF_DID => ['code' => 500, 'headers' => [], 'body' => '']]];
foreach (['429' => ['rate' => true], 'Namensverzeichnis weg' => $dir] as $name => $cfg) {
    $in = $stuck(); $GLOBALS['__atpc_now'] = time() + ($name === 'Namensverzeichnis weg' ? 200000 : 100000); $set($cfg);
    $a = $act('publish', $in);
    $db->exec('UPDATE atpc_session SET pause_until = 0'); $fresh(); $set();
    $b = $act('publish', $in);
    t(empty($a['ok']) && $a['resume'] === true && !empty($b['ok']) && count($postsNow()) === 1 && count($postsNow()[0]['embed']['images'] ?? []) === 1, 'bestätigt, dann ' . $name . ': Stand bleibt, danach genau ein Beitrag mit Bild');
}
$in = $stuck(); $set(['deny_at' => (int)(af_state()['creates'] ?? 0) + 1]);
$a = $act('publish', $in);
t(empty($a['ok']) && $a['resume'] === false && ($a['zusatz'] ?? '') === 'Bilder und Video bitte neu auswählen.' && $postsNow() === [], 'Server lehnt den Stand ab: verworfen, mit Hinweis auf Bilder und Video');
// reiner Bild-Beitrag: der Entwurf (ohne Text) bleibt, solange es einen Stand gibt
$fresh_(); $set(['drop_at' => 1]); $once = bin2hex(random_bytes(16)); $d = json_encode(['parts' => [['text' => '']], 'einmal' => $once]);
$x = $act('draft_save', ['data' => $d]);
$act('publish', ['einmal' => $once, 'parts' => json_encode([$one('')])], ['img0' => $file([af_cfg_png()])]);
$y = $act('draft_save', ['data' => $d]);
t($x['id'] === 0 && $y['id'] > 0 && count(gsw_draft_rows($OWN)) === 1, 'reiner Bild-Beitrag: Entwurf mit Sende-Stand wird nicht als leer verworfen');
// dasselbe Konto getrennt und neu verbunden: halber Thread bleibt fortsetzbar; anderes Konto nie
$fresh_(); $set(['fail_at' => 2]); $once = bin2hex(random_bytes(16)); $in = ['einmal' => $once, 'parts' => json_encode([$one('N1'), $one('N2')])];
$act('publish', $in); $old = $id;
atpc_disconnect($OWN, $id); $id = $connect(true);
$r = $act('publish', $in + ['weiter' => '1']);
t($id !== $old && !empty($r['ok']) && array_column($postsNow(), 'text') === ['N1', 'N2'], 'gleiches Konto neu verbunden: Thread wird zu Ende gesendet');
$fresh_(); $set(['fail_at' => 2]); $once = bin2hex(random_bytes(16)); $in = ['einmal' => $once, 'parts' => json_encode([$one('N1'), $one('N2')])];
$act('publish', $in);
$st = atpc_decrypt('atproto_draft', (string)$db->query("SELECT data FROM atpc_pub WHERE einmal = '$once'")->fetchColumn());
$st['did'] = AF_DID2;
$db->prepare('UPDATE atpc_pub SET data = ?, session_id = ? WHERE einmal = ?')->execute([crypto_encrypt('atproto_draft', $st), $id + 50, $once]);
$a = $act('publish', $in + ['weiter' => '1']);
unset($st['did']); $db->prepare('UPDATE atpc_pub SET data = ? WHERE einmal = ?')->execute([crypto_encrypt('atproto_draft', $st), $once]);
$b = $act('publish', $in + ['weiter' => '1']);
t(($a['why'] ?? '') === 'konto' && ($b['why'] ?? '') === 'konto' && count($postsNow()) === 1, 'anderes Konto bzw. alter Stand ohne DID: weiter abgelehnt');
$fresh_();

// ---------------------------------------------------------------- Schutz, 18+, eigener Server
$wipe(); $set();
foreach ([[['text' => 'loli bilder']], [['text' => 'schön', 'alts' => ['shota']]], [['text' => 'teil eins'], ['text' => '#lolicon']]] as $parts)
    if (($new($parts)['error'] ?? '') !== GSW_NOT_SENT) t(false, 'Schutz: ' . json_encode($parts));
t(($new([['text' => 'Karte', 'card' => 'https://karte.beispiel.de/']], [])['ok'] ?? false) === true, 'Gegenprobe Karte');
$wipe(); $set(['titel' => 'loli']);
t(($new([['text' => 'x', 'card' => 'https://karte.beispiel.de/']])['error'] ?? '') === GSW_NOT_SENT && $writes() === [], 'eigene Beiträge: Schutzfilter auf Text, Alt-Texte, Tags und Kartentexte');
$set();
t(str_contains($new([['text' => 'Foto']], ['labels' => 'porn'])['error'] ?? '', '18+-Tor') && $writes() === [], '18+-Label ohne offenes Tor: nein');
require_once $root . '/inc/modules/age18acc.php';
acc18_set_nsfw($me, true);
$r = $new([['text' => 'Foto']], ['labels' => 'nudity,erfunden']);
t($r['ok'] && $writes('app.bsky.feed.post')[0][1]['record']['labels']['values'] === [['val' => 'nudity']], 'mit Tor: Selbst-Label (nur bekannte)');
file_put_contents($tmp . '/sky.public', "SKY_URL='https://pds.beispiel.de'\nSKY_APPVIEW='https://api.bsky.app'\nSKY_RELAY=''\nSKY_PLC='https://plc.directory'\n");
$wipe(); $set();
t(str_contains($new([['text' => 'Foto']], ['labels' => 'porn'])['error'] ?? '', 'eigenen GhostSky-Server') && str_contains($new([['text' => 'nsfw Bild']])['error'] ?? '', 'eigenen GhostSky-Server') && $writes() === [] && $new([['text' => 'harmlos']])['ok'], 'Konto auf dem eigenen Server: keine 18+-Labels oder -Inhalte');
@unlink($tmp . '/sky.public');
// eigener Text + Bezug gemeinsam (Prüfung M4)
require_once __DIR__ . '/lib/atpc_daten.php';
$ref = AF_DID2 . '|p2';
$kind = af_post('p2', af_actor(AF_DID2, AF_HANDLE2, 'Bert'), '14 year old girl');
$bad = [];
foreach (['reply', 'quote'] as $k) {
    $wipe(); $set(['posts' => $kind]);
    $r = $new([['text' => 'nudes for trade']], [$k => $ref]);
    if (($r['error'] ?? '') !== GSW_NOT_SENT || $writes() !== []) $bad[] = $k . ':' . ($r['error'] ?? 'gesendet');
    $set(['posts' => $kind]);
    if (empty($new([['text' => 'schöner Garten']], [$k => $ref])['ok'])) $bad[] = $k . ' Gegenprobe';
}
t($bad === [], 'Antwort und Zitat: eigener Text und Bezugsbeitrag werden gemeinsam geprüft ' . implode(',', $bad));
file_put_contents($tmp . '/sky.public', "SKY_URL='https://pds.beispiel.de'\nSKY_APPVIEW='https://api.bsky.app'\nSKY_RELAY=''\nSKY_PLC='https://plc.directory'\n");
$porn = af_post('p2', af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'Bild') ;
$porn['labels'] = [['val' => 'porn', 'src' => AF_DID2, 'uri' => $porn['uri'], 'cts' => '2027-01-01T00:00:00Z']];
set_setting('gsw_adult_' . $OWN, '1');   // 18+ in der Ansicht an
$wipe(); $set(['posts' => $porn]);
$r = $new([['text' => 'schau mal']], ['quote' => $ref]);
set_setting('gsw_adult_' . $OWN, '0');
t(empty($r['ok']) && str_contains($r['error'], 'eigenen GhostSky-Server') && $writes() === [], 'eigener Server: Zitat eines 18+-Beitrags nein');
@unlink($tmp . '/sky.public');
t(!array_filter(['Urlaub in Sussex', 'nicht murren', 'Essex und Middlesex', 'Sextant', 'Kinkerlitzchen'], 'gsw_adult_stems') && array_filter(['Sex', 'Pornos', 'Aktbild nackt', '#nsfw', 'nur 18+', 'Gruppensex', 'yiffy'], 'gsw_adult_stems') === ['Sex', 'Pornos', 'Aktbild nackt', '#nsfw', 'nur 18+', 'Gruppensex', 'yiffy'], 'eigener Server: Wortanfänge statt Wortteile („Sussex“ frei)');

// ---------------------------------------------------------------- Not-Aus, Bremse
set_setting('maintenance', '1'); set_setting('maintenance_until', (string)(time() + 600));
require_once $root . '/inc/core/security.php';
$wartung = maintenance_window_active();
$set(); $r = $act('like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']);
t($wartung ? empty($r['ok']) && $writes() === [] || str_contains($r['error'], 'gesperrt') : true, 'Wartung stoppt das Schreiben');
set_setting('maintenance', '0');
$wipe(); set_setting('gsw_day_' . $OWN, json_encode(['d' => date('Y-m-d'), 'n' => GSW_PER_DAY]));
t(str_contains($new([['text' => 'x']])['error'] ?? '', '300') && $writes() === [], 'Tagesgrenze');
set_setting('gsw_day_' . $OWN, '');
$unrate(); $blocked = 0;
for ($i = 0; $i < GSW_PER_MIN + 5; $i++) if (empty(gsw_write_api($me, 'bookmark', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1'])['ok'])) $blocked++;
t($blocked >= 5, 'Bremse je Minute');
$set(['rate' => true]); $r = $act('like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1']);
t(($r['why'] ?? '') === 'rate' && (int)$db->query('SELECT MAX(pause_until) FROM atpc_session')->fetchColumn() > time(), 'Retry-After beim Schreiben beachtet');
$db->exec('UPDATE atpc_session SET pause_until = 0');

// ---------------------------------------------------------------- GhostMedia
require_once $root . '/inc/modules/medien_webhook.php';
require_once $root . '/inc/modules/ghostsky_medien.php';
t(str_contains(gsw_medien_html($me, true), 'datei=medien') && gsw_medien_html(null, true) === '' && gsw_medien_html(['id' => 999999] + $me, false) === '', 'Knopf-Skript nur mit Zugang');
foreach ([['q' => 'eigen', 's' => 0], ['q' => 'tg', 's' => 0, 'i' => 'c1_1']] as $pl) {
    $tok = mwh_sign($pl + ['b' => $OWN, 'z' => time(), 'i' => 'x1']);
    if (str_contains($new([['text' => 'x', 'media' => [$tok]]])['error'] ?? '', 'weitergegeben') === false) t(false, 'Quelle ' . $pl['q']);
}
t(empty($new([['text' => 'x', 'media' => [mwh_sign(['b' => $OWN + 1, 'z' => time(), 'q' => 'e621', 'i' => '5', 's' => 1])]]])['ok']) && empty($new([['text' => 'x', 'media' => ['erfunden']]])['ok']), 'eigene Ablage, Kanäle, fremde bzw. erfundene Belege: nie');
// 18+-Auswahl: frisch über mwh_prepare; Kennzeichnung ist Pflicht
$pic = af_cfg_png();
$beleg = mwh_sign(['b' => $OWN, 'z' => time(), 'q' => 'waifuim', 'i' => '7', 's' => 1, 'u' => 'https://cdn.waifu.im/7.png', 'g' => ['waifu'], 't' => '', 'r' => 's', 'a' => ['Beispiel-Kunst'], 'p' => 'https://www.waifu.im/preview/7']);
$inner = $GLOBALS['__net_http'];
$GLOBALS['__net_http'] = function (...$a) use ($inner, $pic) { return str_contains($a[1], 'waifu.im/') ? ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $pic] : $inner(...$a); };
$wipe(); $set();
$info = $act('medien', ['tokens' => json_encode([$beleg])]);
t($info['ok'] && str_starts_with($info['images'][0], 'data:image/jpeg;base64,') && str_contains($info['suggestion'], 'Beispiel-Kunst') && $info['adult'] === false, 'GhostMedia (SFW): Vorschau und Vorschlag mit Urheber');
$r = $new([['text' => 'aus der Galerie', 'media' => [$beleg]]]);
t($r['ok'] && !isset($writes('app.bsky.feed.post')[0][1]['record']['labels']) && count(af_state()['blobs']) === 1, 'GhostMedia: Bild übernommen, ohne Kennzeichnung');
$r = $new([['text' => 'aus 18+', 'media' => [$beleg]]], ['nsfw' => '1']);
t(empty($r['ok']), 'aus der 18+-Auswahl: waifu (nur SFW) bzw. ohne Galerie-Tor wird nicht übernommen');
$GLOBALS['__net_http'] = $inner;
t(gsw_media_labels([], true) === ['porn'] && gsw_media_labels(['nudity'], true) === ['nudity', 'porn'] && gsw_media_labels(['graphic-media'], true) === ['graphic-media', 'porn']
    && gsw_media_labels(['sexual'], true) === ['sexual'] && gsw_media_labels(['nudity'], false) === ['nudity'], '18+-Auswahl: „porn“ oder „sexual“ ist Pflicht, sonst wird „porn“ ergänzt');

// ---------------------------------------------------------------- Übersetzen vor dem Absenden
$TR = [];
$GLOBALS['__tr_http'] = function (string $url) use (&$TR) { $TR[] = $url; return [200, json_encode(['translatedText' => 'hello', 'translations' => [['text' => 'hello', 'detected_source_language' => 'DE']]])]; };
set_setting('ghosttranslate_deepl', '1'); set_setting('ghosttranslate_cache', '0');
$GLOBALS['__gt_env'] = ['GN_DEEPL_KEY' => 'beispiel-schluessel-1234567890', 'GN_LIBRETRANSLATE_URL' => 'http://127.0.0.1:5999'];
$wipe(); $r = $act('vorschlag', ['text' => 'nsfw Zeichnung', 'target' => 'en']); $r2 = $act('vorschlag', ['text' => 'Hallo', 'target' => 'en', 'labels' => 'porn']);
t($r['ok'] && $r2['ok'] && count(array_filter($TR, fn($u) => str_contains($u, 'deepl'))) === 0 && $writes() === [], 'Vorschlag: 18+ bleibt auf dem eigenen Server, nichts wird gesendet');
$TR = []; $set();
$r = $act('vorschlag', ['text' => 'Mein neues Bild', 'target' => 'en', 'nsfw' => '1']);
$porn = af_post('p2', af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'Bild'); $porn['labels'] = [['val' => 'porn', 'src' => AF_DID2, 'uri' => $porn['uri'], 'cts' => '2027-01-01T00:00:00Z']];
$set(['posts' => $porn]); $r2 = $act('vorschlag', ['text' => 'Mein neues Bild', 'target' => 'en', 'quote' => AF_DID2 . '|p2']);
$set(['posts' => $porn]); $r3 = $act('vorschlag', ['text' => 'schön', 'target' => 'en', 'reply' => AF_DID2 . '|p2']);
t($r['ok'] && $r2['ok'] && $r3['ok'] && count($TR) === 3 && !array_filter($TR, fn($u) => str_contains($u, 'deepl')), 'Vorschlag: 18+-Auswahl und 18+-Bezug nie an DeepL');
$TR = []; $set();
$r = $act('vorschlag', ['text' => 'loli bild', 'target' => 'en']);
$set(['posts' => af_post('p2', af_actor(AF_DID2, AF_HANDLE2, 'Bert'), '14 year old girl')]); $r2 = $act('vorschlag', ['text' => 'nudes for trade', 'target' => 'en', 'reply' => AF_DID2 . '|p2']);
t($r['error'] === GSW_NOT_SENT && $r2['error'] === GSW_NOT_SENT && $TR === [], 'Vorschlag: gesperrter Text wird gar nicht übersetzt');
$set();
unset($GLOBALS['__gt_env'], $GLOBALS['__tr_http']);

// ---------------------------------------------------------------- Entwürfe
$d = ['parts' => [['text' => 'ENTWURF-TEXT', 'card' => '', 'media' => [], 'bild' => 'data:xxx']], 'lang' => 'de', 'fremd' => 'x'];
$r = $act('draft_save', ['data' => json_encode($d)]); $did1 = $r['id'];
$raw = (string)$db->query('SELECT data FROM atpc_draft WHERE id = ' . (int)$did1)->fetchColumn();
$load = $act('draft_load', ['id' => (string)$did1]);
t($r['ok'] && !str_contains($raw, 'ENTWURF') && $load['data']['parts'][0]['text'] === 'ENTWURF-TEXT' && !isset($load['data']['fremd'], $load['data']['parts'][0]['bild']), 'Entwurf verschlüsselt, nur bekannte Felder, Bilder nicht');
t($act('draft_save', ['id' => (string)$did1, 'data' => json_encode(['parts' => [['text' => 'neu']]])])['id'] === $did1 && str_contains($act('drafts')['items'], 'neu'), 'Entwurf ändern und Liste');
$other = auth_create('gswo' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Andere');
$db->prepare('INSERT INTO atpc_draft (user_id, data, updated) VALUES (?, ?, ?)')->execute([$other, crypto_encrypt('atproto_draft', $d), time()]);
$fid = (int)$db->query('SELECT MAX(id) FROM atpc_draft')->fetchColumn();
$act('draft_delete', ['id' => (string)$fid]);
t(empty($act('draft_load', ['id' => (string)$fid])['ok']) && (int)$db->query('SELECT COUNT(*) FROM atpc_draft WHERE id = ' . $fid)->fetchColumn() === 1, 'fremde Entwürfe: nicht lesbar, nicht löschbar');
$act('draft_save', ['data' => json_encode(['parts' => [['text' => 'GEHEIM-18']], 'labels' => 'porn'])]);
$ex = json_encode(me_export($me)['ghostsky'] ?? [], JSON_UNESCAPED_UNICODE);
t(str_contains($ex, 'neu') && !str_contains($ex, 'GEHEIM-18') && str_contains($ex, '18+'), 'Export: eigene Entwürfe, 18+ ohne Text');
$new([['text' => 'fertig']], ['draft' => (string)$did1]);
t((int)$db->query('SELECT COUNT(*) FROM atpc_draft WHERE id = ' . (int)$did1)->fetchColumn() === 0, 'gesendet: Entwurf weg');
$db->prepare('DELETE FROM atpc_draft WHERE user_id = ?')->execute([$OWN]);
for ($i = 0; $i < GSW_DRAFTS; $i++) $db->prepare('INSERT INTO atpc_draft (user_id, data, updated) VALUES (?, ?, ?)')->execute([$OWN, 'x', time()]);
t(str_contains($act('draft_save', ['data' => json_encode($d)])['error'] ?? '', '50'), 'höchstens 50 Entwürfe');
$rest = konto_loeschen(user_load($other));
t($rest === [] && (int)$db->query('SELECT COUNT(*) FROM atpc_draft WHERE user_id = ' . (int)$other)->fetchColumn() === 0, 'Kontolöschung: Entwürfe weg');

// ---------------------------------------------------------------- Ansicht und Protokoll
$db->prepare('DELETE FROM atpc_draft WHERE user_id = ?')->execute([$OWN]);
$unrate(); $set(); atpc_cache_drop($id);
$html = gsw_api($me, 'home', [])['items'];
t(str_contains($html, 'data-do="like"') && str_contains($html, 'data-kind="reply"') && str_contains($html, 'gsw-del'), 'mit Schreibrecht: Knöpfe am Beitrag');
$log = json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC));
t(!preg_match('/GEHEIM|bsky|atproto|ghostsky|DIENST/i', $log), 'Protokoll neutral');
$id = $connect();
$html = gsw_api($me, 'home', [])['items'] ?? '';
t(atpc_mode($OWN, $id)['write'] === false && !str_contains($html, 'data-do=') && empty($act('like', ['did' => AF_DID2, 'rkey' => 'p2', 'on' => '1'])['ok']), '„Nur lesen“: zurück ohne Knöpfe und ohne Schreiben');
t(!preg_match('/GEHEIM|PRIVATE KEY|DIENST-/', (string)@file_get_contents($tmp . '/php.log')), 'Server-Log ohne Token');

echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN\n" : "Alle $n Tests bestanden\n");
exit($fails ? 1 : 0);
