<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 4b: Listen, Sperrlisten, Starterpakete, Label-Dienste/GhostLabels und Live-Status. Rechte, 18+-Tor,
 * Schutz Minderjähriger, Konflikte, Teilausfälle beim Löschen und bei „Allen folgen“. Nur Attrappen, nur ausgedachte Inhalte.
 *   php tools/tests/ghostsky_listen_test.php   ·   php tools/ci/my.php tools/tests/ghostsky_listen_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$GLOBALS['__lbl_on'] = true;
putenv('GN_LABELS_SYNC_SECRET=' . str_repeat('ab', 32)); putenv('GN_LABELS_HOST=labels.beispiel.de'); putenv('GN_LABELS_DID=did:plc:' . str_repeat('g', 24));
putenv('GN_LIVE_RUN=/nirgends');
$root = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/gnskyl-' . bin2hex(random_bytes(4));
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
$OWN = auth_owner_id() ?: auth_create('gswl' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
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


// ---------------------------------------------------------------- eigene Inhalte der Attrappe (Listen folgen dem Zustand)
$GHOST = 'did:plc:' . str_repeat('g', 24);
$person = fn(string $c, string $handle, string $name, array $x = []) => af_actor('did:plc:' . str_repeat($c, 24), $handle, $name, $x);
$P = ['carl' => $person('c', 'carl.beispiel.de', 'Carl'), 'dora' => $person('d', 'dora.beispiel.de', 'Dora'),
    'gefolgt' => $person('e', 'emil.beispiel.de', 'GEFOLGT', ['viewer' => ['following' => 'at://' . AF_DID . '/app.bsky.graph.follow/alt']]),
    'block' => $person('f', 'fred.beispiel.de', 'BLOCKIERT', ['viewer' => ['blockedBy' => true]]), 'stumm' => $person('h', 'hans.beispiel.de', 'STUMM', ['viewer' => ['muted' => true]]),
    'adult' => $person('i', 'ida.beispiel.de', 'ERWACHSEN-KONTO', ['labels' => [af_label('porn')]]), 'minor' => $person('j', 'jan.beispiel.de', 'SCHUTZ-KONTO loli'),
    'gross' => $person('k', 'kim.beispiel.de', 'Kim')];
$FOREIGN = 'at://' . AF_DID2 . '/app.bsky.graph.list/sperre';
$FPACK = 'at://' . AF_DID2 . '/app.bsky.graph.starterpack/paket';
$FPLIST = 'at://' . AF_DID2 . '/app.bsky.graph.list/paketliste';
$GLOBALS['DB'] = ['people' => array_values($P), 'lists' => [], 'items' => [], 'services' => [], 'starter' => [], 'extra' => []];
$many = function (int $n): array { $o = []; for ($i = 0; $i < $n; $i++) $o[] = af_actor('did:plc:' . str_pad(strtr((string)$i, '0123456789', 'abcdefghij'), 24, 'z', STR_PAD_LEFT), "p$i.beispiel.de", "Person $i"); return $o; };
require __DIR__ . '/lib/atpc_listen.php';
require_once $root . '/inc/modules/age18acc.php';
acc18_set_nsfw($me, true);   // eigener NSFW-Schalter der Besitzerin
$records = fn(string $coll) => array_filter(af_state()['records'] ?? [], fn($k) => str_starts_with((string)$k, $coll . '/'), ARRAY_FILTER_USE_KEY);
$wipe = function () use ($st) { foreach (['records', 'cids', 'writes', 'applies', 'mutedlists', 'puts', 'puts_rec', 'prefs', 'creates'] as $k) $st($k, null); $GLOBALS['DB']['lag'] = false; foreach (glob(DATA_DIR . '/atproto-cache/c*') ?: [] as $f) @unlink($f); atpc_q("DELETE FROM atpc_pub", []); };
$go = fn(array $r) => $r['go'] ?? [];
$id = $connect(true, true);

// ---------------------------------------------------------------- Rechte: alte Verbindungen unverändert, ohne Stufe nichts
$baseScope = atpc_scope(true); $full = atpc_scope(true, false, false, true);
t(!str_contains($baseScope, 'graph.list?') && !str_contains($baseScope, 'getListMutes') && !str_contains($baseScope, 'actor.status') && !str_contains($baseScope, 'starterpack'), 'ohne „Profil und Ordnung“ kein neuer Umfang');
t(str_contains($full, 'repo:app.bsky.graph.listitem?action=create&action=delete') && str_contains($full, 'repo:app.bsky.actor.status?action=create&action=update&action=delete') && str_contains($full, 'muteActorList') && str_contains($full, 'getStarterPack')
    && !str_contains(atpc_scope(false, false, false, true), 'muteActorList') && !str_contains(atpc_scope(false, false, false, true), 'repo:'), 'mit Stufe: Listen, Starterpakete, Live; „Nur lesen“ ohne Schreiben');
$L = 'at://' . AF_DID . '/app.bsky.graph.list/x1';
$ref = ['did' => AF_DID, 'rkey' => 'x1'];
$all = [['list_save', ['name' => 'x', 'purpose' => 'curate']], ['list_delete', $ref + ['ok' => '1']], ['member', $ref + ['actor' => $P['carl']['did'], 'on' => '1']], ['list_mute', $ref + ['on' => '1', 'ok' => '1']],
    ['list_block', $ref + ['on' => '1', 'ok' => '1']], ['pack_save', ['name' => 'x']], ['pack_delete', $ref + ['ok' => '1']], ['followplan', $ref], ['followall', $ref + ['ok' => '1', 'n' => '1']],
    ['labeler_set', ['actor' => AF_DID2, 'on' => '1']], ['label_set', ['actor' => AF_DID2, 'val' => 'x', 'vis' => 'hide']], ['live_set', ['url' => 'https://twitch.beispiel.de/a', 'minutes' => '60']], ['live_end', []]];
t(!array_diff(GSL_ACTS, array_column($all, 0)), 'jede Aktion dieser Etappe wird geprüft');
$wipe(); atpc_disconnect($OWN, $id); $id = $connect(true, false);
$bad = [];
foreach ($all as [$a, $in]) { $r = $act($a, $in); if (!empty($r['ok']) || ($r['why'] ?? '') !== 'ord' || $GLOBALS['FAKE_CALLS'] !== []) $bad[] = $a; }
t($bad === [], 'ohne Stufe: nichts verlässt den Server ' . implode(',', $bad));
$set(); t($why(fn() => atpc_write($OWN, $id, 'com.atproto.repo.createRecord', ['collection' => 'app.bsky.graph.list', 'rkey' => 'a', 'record' => []])) !== ''
    && $why(fn() => atpc_write($OWN, $id, 'com.atproto.repo.applyWrites', ['writes' => [['$type' => 'com.atproto.repo.applyWrites#delete', 'collection' => 'app.bsky.graph.listitem', 'rkey' => 'a']]])) !== '' && $GLOBALS['FAKE_CALLS'] === [], 'auch der Kern lehnt ohne Recht ab');
atpc_disconnect($OWN, $id); $id = $connect(false, true);
$bad = [];
foreach ($all as [$a, $in]) { $r = $act($a, $in); if (!empty($r['ok']) || ($r['why'] ?? '') !== 'right') $bad[] = $a; }
t($bad === [] && $calls('POST ' . AF_PDS) === 0, '„Nur lesen“: alles abgelehnt ' . implode(',', $bad));
atpc_disconnect($OWN, $id); $id = $connect(true, true);
$bad = [];
foreach ($all as [$a, $in]) { $unrate(); $set(); $r = gsw_write_api($me, $a, $in + ['konto' => $id + 99]); if (!empty($r['ok']) || ($r['why'] ?? '') !== 'konto' || $GLOBALS['FAKE_CALLS'] !== []) $bad[] = $a; }
t($bad === [], 'falsche Konto-Nummer: nichts ' . implode(',', $bad));
set_setting('maintenance', '1'); set_setting('nsfw_panic', '1');
require_once $root . '/inc/modules/nsfwsocial.php';
$blockedNow = gsw_write_blocked(); $bad = [];
if ($blockedNow) foreach ($all as [$a, $in]) { $r = $act($a, $in); if (!empty($r['ok'])) $bad[] = $a; }
t(!$blockedNow || ($bad === [] && $calls('POST ' . AF_PDS) === 0), 'Not-Aus bzw. Wartung: nichts geschrieben');
set_setting('maintenance', '0'); set_setting('nsfw_panic', '0');
$set(); foreach (['com.atproto.repo.createRecord' => 'app.bsky.actor.status', 'com.atproto.repo.deleteRecord' => 'app.bsky.actor.profile'] as $n2 => $c2) t($why(fn() => atpc_write($OWN, $id, $n2, ['collection' => $c2, 'rkey' => 'self', 'record' => []])) !== '', "Kern: $n2 auf $c2 bleibt zu");
t($why(fn() => atpc_write($OWN, $id, 'com.atproto.repo.applyWrites', ['writes' => [['$type' => 'com.atproto.repo.applyWrites#delete', 'collection' => 'app.bsky.feed.post', 'rkey' => 'a']]])) !== ''
    && $why(fn() => atpc_write($OWN, $id, 'com.atproto.repo.applyWrites', ['writes' => []])) !== '' && $GLOBALS['FAKE_CALLS'] === [], 'applyWrites nur für Folgen anlegen und Listen-Einträge löschen');

// ---------------------------------------------------------------- Listen anlegen, bearbeiten, Mitglieder
$wipe();
$r = $act('list_save', ['name' => 'Füchse <b>', 'description' => 'Alle Füchse', 'purpose' => 'curate']);
$lists = $records('app.bsky.graph.list');
$k = substr((string)array_key_first($lists), strlen('app.bsky.graph.list/'));
$LIST = 'at://' . AF_DID . '/app.bsky.graph.list/' . $k; $lr = ['did' => AF_DID, 'rkey' => $k];
t(!empty($r['ok']) && $go($r) === ['act' => 'list', 'did' => AF_DID, 'rkey' => $k] && count($lists) === 1 && current($lists)['purpose'] === 'app.bsky.graph.defs#curatelist' && current($lists)['name'] === 'Füchse <b>', 'Liste angelegt');
$r = $act('list_save', ['name' => 'Sperre', 'purpose' => 'mod']);
$mk = $go($r)['rkey'] ?? ''; $mr = ['did' => AF_DID, 'rkey' => $mk];
t(!empty($r['ok']) && $records('app.bsky.graph.list')['app.bsky.graph.list/' . $mk]['purpose'] === 'app.bsky.graph.defs#modlist', 'Sperrliste angelegt');
t(empty($act('list_save', ['name' => 'x', 'purpose' => 'andere'])['ok']) && empty($act('list_save', ['name' => '', 'purpose' => 'mod'])['ok']) && empty($act('list_save', ['name' => str_repeat('ä', 33), 'purpose' => 'mod'])['ok'])
    && empty($act('list_save', ['name' => 'x', 'description' => str_repeat('a', 301), 'purpose' => 'mod'])['ok']) && empty($act('list_save', ['name' => 'loli', 'purpose' => 'mod'])['ok'])
    && empty($act('list_save', ['name' => 'ok', 'description' => 'loli', 'purpose' => 'mod'])['ok']) && count($records('app.bsky.graph.list')) === 2, 'Grenzen und Schutz Minderjähriger: nichts angelegt');
$h = $html($read('lists', ['tab' => 'lists'])); $hm = $html($read('lists', ['tab' => 'mod']));
t(str_contains($h, 'Füchse &lt;b&gt;') && !str_contains($h, '>Sperre<') && str_contains($h, 'öffentlich') && str_contains($h, 'data-ordform="list_save"'), 'Reiter „Listen“: nur Listen');
t(str_contains($hm, '>Sperre<') && !str_contains($hm, 'Füchse') && str_contains($hm, 'data-open-form') && str_contains($hm, 'name="purpose" value="mod"'), 'Reiter „Sperrlisten“: nur Sperrlisten');
$r = $act('member', $lr + ['actor' => '@carl.beispiel.de', 'on' => '1']);
$rec = $r['rec'] ?? '';
t(!empty($r['ok']) && ($records('app.bsky.graph.listitem')['app.bsky.graph.listitem/' . $rec]['subject'] ?? '') === $P['carl']['did'], 'Person per Handle hinzugefügt');
$r = $act('member', $lr + ['actor' => $P['carl']['did'], 'on' => '1']);
t(empty($r['ok']) && count($records('app.bsky.graph.listitem')) === 1, 'zweites Mal: nicht doppelt, kein Erfolg');
t(empty($act('member', ['did' => AF_DID2, 'rkey' => 'sperre', 'actor' => $P['carl']['did'], 'on' => '1'])['ok']) && empty($act('member', $lr + ['actor' => $P['minor']['did'], 'on' => '1'])['ok'])
    && empty($act('member', $lr + ['actor' => $P['adult']['did'], 'on' => '1'])['ok']) && count($records('app.bsky.graph.listitem')) === 1, 'fremde Liste, Schutz, 18+ bei geschlossenem Tor: abgelehnt');
$h = $html($read('list', $lr + ['tab' => 'people']));
t(str_contains($h, 'Carl') && str_contains($h, 'data-ord="member"') && str_contains($h, 'data-rec="' . $rec . '"') && str_contains($h, 'data-ordform="member"') && str_contains($h, 'data-ord="list_delete"') && str_contains($h, 'data-kind="list"'), 'eigene Liste: Entfernen, Hinzufügen, Löschen, Anheften');
$r = $read('lists_for', ['actor' => $P['carl']['did']]);
t(!empty($r['ok']) && preg_match('/data-rkey="' . $k . '"[^>]*data-rec="' . $rec . '" checked/', $r['items']) && str_contains($r['items'], 'data-mod') && str_contains($r['items'], 'öffentlich'), '„Zu Liste hinzufügen“ mit Häkchen');
$h = $html($read('profile', ['actor' => $P['carl']['did']]));
t(str_contains($h, 'data-ord="lists_for"'), 'Menüpunkt im Profil');
$r = $act('member', $mr + ['actor' => $P['carl']['did'], 'on' => '', 'rec' => $rec]);
t(empty($r['ok']) && count($records('app.bsky.graph.listitem')) === 1, 'Kennung aus einer anderen Liste: nichts gelöscht');
$r = $act('member', $lr + ['actor' => $P['carl']['did'], 'on' => '', 'rec' => $rec]);
t(!empty($r['ok']) && $records('app.bsky.graph.listitem') === [], 'entfernt');
$st('writes', null); $r = $act('member', $lr + ['actor' => $P['carl']['did'], 'on' => '', 'rec' => $rec]);
t(empty($r['ok']) && $writes('com.atproto.repo.deleteRecord') === [], 'noch einmal: nichts zu löschen, kein Erfolg');
$r = $act('member', $lr + ['actor' => $P['carl']['did'], 'on' => '1'], ['lose_at' => (int)$st('creates') + 1]);
t(!empty($r['ok']) && count($records('app.bsky.graph.listitem')) === 1, 'Antwort verloren, aber angekommen: nachgesehen');

// Bearbeiten mit swapRecord, Unbekanntes bleibt
$st('records', array_merge($st('records'), ['app.bsky.graph.list/' . $k => $st('records')['app.bsky.graph.list/' . $k] + ['zukunft' => ['a' => 1], 'descriptionFacets' => [['x' => 1]]]]));
$h = $html($read('listedit', $lr));
preg_match('/name="cid" value="([^"]+)"/', $h, $m); $cid = $m[1] ?? '';
$r = $act('list_save', $lr + ['cid' => $cid, 'name' => 'Neu', 'description' => 'Alle Füchse']);
$v = $records('app.bsky.graph.list')['app.bsky.graph.list/' . $k];
t(!empty($r['ok']) && $v['name'] === 'Neu' && $v['zukunft'] === ['a' => 1] && $v['descriptionFacets'] === [['x' => 1]] && $v['purpose'] === 'app.bsky.graph.defs#curatelist', 'geändert, Unbekanntes und unveränderte Markierungen bleiben');
$r = $act('list_save', $lr + ['cid' => $cid, 'name' => 'Überschrieben', 'description' => 'y']);
t(empty($r['ok']) && $r['why'] === 'swap' && $records('app.bsky.graph.list')['app.bsky.graph.list/' . $k]['name'] === 'Neu', 'veralteter Stand: nichts überschrieben');
$h = $html($read('listedit', $lr)); preg_match('/name="cid" value="([^"]+)"/', $h, $m); $cid = $m[1] ?? '';
$GLOBALS['__af_record'] = function () use ($k) { $s = af_state(); $s['cids']['app.bsky.graph.list/' . $k] = 'anderswo'; af_state($s); };
$r = $act('list_save', $lr + ['cid' => $cid, 'name' => 'Zu spät', 'description' => 'y']); unset($GLOBALS['__af_record']);
t(empty($r['ok']) && $r['why'] === 'swap' && $records('app.bsky.graph.list')['app.bsky.graph.list/' . $k]['name'] === 'Neu', 'Änderung dazwischen: swapRecord greift');

// Anheften als Feed
$st('prefs', '{"preferences":[{"$type":"com.beispiel.fremd#x","a":{}},{"$type":"app.bsky.actor.defs#savedFeedsPrefV2","items":[{"id":"1","type":"timeline","value":"following","pinned":true}]}]}');
$r = $act('feed_pin', $lr + ['kind' => 'list', 'on' => '1']);
$b = (string)($st('puts') ? end($st('puts')) : '');
t(!empty($r['ok']) && str_contains($b, '"type":"list","value":"' . $LIST . '"') && str_contains($b, '{"$type":"com.beispiel.fremd#x","a":{}}'), 'Liste als Feed angeheftet, Fremdes bleibt');
t(empty($act('feed_pin', $mr + ['kind' => 'list', 'on' => '1'])['ok']), 'Sperrliste lässt sich nicht anheften');

// ---------------------------------------------------------------- Löschen in Portionen
$items = $st('records');
for ($i = 0; $i < 250; $i++) $items['app.bsky.graph.listitem/m' . str_pad((string)$i, 4, '0', STR_PAD_LEFT)] = ['$type' => 'app.bsky.graph.listitem', 'subject' => 'did:plc:' . str_repeat('m', 24), 'list' => $LIST];
for ($i = 0; $i < 5; $i++) $items['app.bsky.graph.listitem/n' . $i] = ['$type' => 'app.bsky.graph.listitem', 'subject' => $P['dora']['did'], 'list' => 'at://' . AF_DID . '/app.bsky.graph.list/' . $mk];
$st('records', $items); $st('writes', null); $st('applies', null);
$mine = fn() => count(array_filter($records('app.bsky.graph.listitem'), fn($v) => $v['list'] === $LIST));
$total = $mine();
$r = $act('list_delete', $lr);
t(empty($r['ok']) && $mine() === $total && isset($records('app.bsky.graph.list')['app.bsky.graph.list/' . $k]), 'ohne Bestätigung: nichts');
$r = $act('list_delete', $lr + ['ok' => '1'], ['apply_deny' => 2]);
t(!empty($r['ok']) && $r['done'] === false && $r['removed'] > 0 && $r['removed'] < $total && str_contains($r['message'], 'übrig') && $mine() === $total - $r['removed'] && isset($records('app.bsky.graph.list')['app.bsky.graph.list/' . $k]),
    'Teilausfall: ehrlich gemeldet, Liste bleibt, Rest übrig');
$r = $act('list_delete', $lr + ['ok' => '1', 'cursor' => $r['cursor']], ['apply_lose' => (int)$st('applies') + 1]);
t(!empty($r['ok']) && $r['done'] === false && str_contains($r['message'], 'Keine Antwort') && isset($records('app.bsky.graph.list')['app.bsky.graph.list/' . $k]), 'unklare Antwort: benannt, Liste bleibt');
$r = $act('list_delete', $lr + ['ok' => '1', 'cursor' => $r['cursor']]);
t(!empty($r['ok']) && $r['done'] === true && $mine() === 0 && !isset($records('app.bsky.graph.list')['app.bsky.graph.list/' . $k]) && count($records('app.bsky.graph.listitem')) === 5, 'fortgesetzt: alles weg, andere Liste unberührt');
t($r['go'] === ['act' => 'lists', 'tab' => 'lists'] && !str_contains((string)end($st('puts')), $LIST), 'auch aus den Feeds genommen');
t(empty($act('list_delete', ['did' => AF_DID2, 'rkey' => 'sperre', 'ok' => '1'])['ok']), 'fremde Liste lässt sich nicht löschen');

// ---------------------------------------------------------------- Sperrlisten abonnieren
$wipe();
$GLOBALS['DB']['lists'][$FOREIGN] = ['uri' => $FOREIGN, 'cid' => 'x', 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'name' => 'Fremde Sperre', 'purpose' => 'app.bsky.graph.defs#modlist', 'labels' => []];
$GLOBALS['DB']['items'][$FOREIGN] = [$P['carl'], $P['dora']];
$fr = ['did' => AF_DID2, 'rkey' => 'sperre'];
$r = $read('open', ['kind' => 'list', 'adresse' => 'https://bsky.app/profile/' . AF_HANDLE2 . '/lists/sperre']);
t(!empty($r['ok']) && $r['go'] === ['act' => 'list', 'did' => AF_DID2, 'rkey' => 'sperre'], 'Sperrliste per Adresse öffnen');
t(empty($read('open', ['kind' => 'list', 'adresse' => 'https://boese.beispiel.de/lists/x'])['ok']) && empty($read('open', ['kind' => 'list', 'adresse' => 'at://' . AF_DID2 . '/app.bsky.feed.post/x'])['ok']), 'andere Adressen: nein');
$h = $html($read('list', $fr));
t(str_contains($h, 'data-ord="list_mute"') && str_contains($h, 'data-ord="list_block"') && str_contains($h, 'data-n="2"') && str_contains($h, '<b>2</b>') && str_contains($h, 'data-ask=') && !str_contains($h, 'data-ord="list_delete"'), 'fremde Sperrliste: Knöpfe mit Rückfrage und Anzahl');
$st('writes', null);
t(empty($act('list_block', $fr + ['on' => '1'])['ok']) && empty($act('list_mute', $fr + ['on' => '1'])['ok']) && $st('writes') === null, 'ohne Bestätigung: nichts');
t(!empty($act('list_mute', $fr + ['on' => '1', 'ok' => '1'])['ok']) && empty($act('list_mute', $fr + ['on' => '1', 'ok' => '1'])['ok']) && count($writes('app.bsky.graph.muteActorList')) === 1, 'stummschalten, nicht zweimal');
t(!empty($act('list_block', $fr + ['on' => '1', 'ok' => '1'])['ok']) && empty($act('list_block', $fr + ['on' => '1', 'ok' => '1'])['ok']) && count($records('app.bsky.graph.listblock')) === 1, 'blockieren, nicht zweimal');
$h = $html($read('lists', ['tab' => 'mod']));
t(str_contains($h, 'Abonnierte Sperrlisten') && str_contains($h, 'Fremde Sperre') && str_contains($h, 'Stummschaltung aufheben') && str_contains($h, 'Blockierung aufheben'), 'Übersicht der abonnierten');
$brec = substr((string)array_key_first($records('app.bsky.graph.listblock')), strlen('app.bsky.graph.listblock/'));
t(!empty($act('list_block', $fr + ['on' => '', 'rec' => $brec])['ok']) && $records('app.bsky.graph.listblock') === [] && empty($act('list_block', $fr + ['on' => '', 'rec' => $brec])['ok']), 'Blockierung aufheben, nicht zweimal');
t(!empty($act('list_mute', $fr + ['on' => ''])['ok']) && empty($act('list_mute', $fr + ['on' => ''])['ok']) && count($writes('app.bsky.graph.unmuteActorList')) === 1, 'Stummschaltung aufheben, nicht zweimal');
$GLOBALS['DB']['lists'][$FOREIGN]['purpose'] = 'app.bsky.graph.defs#curatelist';
t(empty($act('list_block', $fr + ['on' => '1', 'ok' => '1'])['ok']) && $records('app.bsky.graph.listblock') === [], 'gewöhnliche Liste lässt sich nicht als Sperrliste blockieren');
$GLOBALS['DB']['lists'][$FOREIGN]['purpose'] = 'app.bsky.graph.defs#modlist';

// abonniert = alle Mitglieder „über eine Liste stumm“: ansehen muss man sie trotzdem
$by = fn(array $a) => ['viewer' => ['mutedByList' => ['uri' => $FOREIGN]]] + $a;
$GLOBALS['DB']['items'][$FOREIGN] = [$by($P['carl']), $by($P['minor'])];
$GLOBALS['DB']['people'] = [];
$h = $html($read('list', $fr));
t(str_contains($h, '>Carl<') && !str_contains($h, 'SCHUTZ-KONTO'), 'Mitglieder einer stummgeschalteten Sperrliste sichtbar, Schutz bleibt');
$GLOBALS['DB']['people'] = array_values($P);

// 18+ und Schutz an Listen
$act('list_mute', $fr + ['on' => '1', 'ok' => '1']);
foreach ([['name' => 'GEHEIMNAME nackt', 'labels' => [af_label('porn')]], ['name' => 'GEHEIMNAME loli', 'labels' => []]] as $i => $x) {
    $GLOBALS['DB']['lists'][$FOREIGN] = $x + ['description' => 'GEHEIMTEXT', 'avatar' => AF_CDN . 'GEHEIMBILD@jpeg'] + $GLOBALS['DB']['lists'][$FOREIGN];
    $a = $read('list', $fr); $b2 = $read('lists', ['tab' => 'mod']);
    t(!str_contains(json_encode([$a, $b2]), 'GEHEIM') && str_contains($html($b2), 'Ausgeblendete Sperrliste') && str_contains($html($b2), 'data-ord="list_mute"'), ($i ? 'Schutz Minderjähriger' : '18+ bei geschlossenem Tor') . ': nichts verraten, Aufheben bleibt');
}
set_setting('gsw_adult_' . $OWN, '1');
$a = $read('list', $fr);
t(!str_contains(json_encode($a), 'GEHEIM'), 'Schutz gilt auch bei offenem Tor');
$GLOBALS['DB']['lists'][$FOREIGN] = ['name' => 'Offen nackt', 'labels' => [af_label('porn')]] + $GLOBALS['DB']['lists'][$FOREIGN];
$GLOBALS['DB']['lists'][$FOREIGN]['description'] = '';
$x = $read('list', $fr);
t(str_contains($html($x), 'Offen nackt'), 'Tor offen: 18+-Liste sichtbar');
set_setting('gsw_adult_' . $OWN, '0');

// ---------------------------------------------------------------- Starterpakete
$wipe(); unset($GLOBALS['DB']['lists'][$FOREIGN]);
$r = $act('pack_save', ['name' => 'Fuchsrudel', 'description' => 'Zum Start']);
$pk = $go($r)['rkey'] ?? ''; $packs = $records('app.bsky.graph.starterpack'); $plists = $records('app.bsky.graph.list');
$PLIST = 'at://' . AF_DID . '/' . array_key_first($plists);
t(!empty($r['ok']) && count($packs) === 1 && count($plists) === 1 && current($plists)['purpose'] === 'app.bsky.graph.defs#referencelist' && current($packs)['list'] === $PLIST, 'Starterpaket samt Liste angelegt');
$pr = ['did' => AF_DID, 'rkey' => $pk];
t(empty($act('pack_save', ['name' => str_repeat('a', 51)])['ok']) && empty($act('pack_save', ['name' => 'x loli'])['ok']) && count($records('app.bsky.graph.starterpack')) === 1, 'Grenzen und Schutz');
$r = $act('pack_save', ['name' => 'Kaputt'], ['deny_at' => (int)$st('creates') + 2]);
t(empty($r['ok']) && count($records('app.bsky.graph.list')) === 1, 'Paket abgelehnt: die leere Liste wird wieder entfernt');
$plr = ['did' => AF_DID, 'rkey' => substr($PLIST, strrpos($PLIST, '/') + 1)];
t(!empty($act('member', $plr + ['actor' => $P['carl']['did'], 'on' => '1'])['ok']) && empty($act('member', $plr + ['actor' => $P['carl']['did'], 'on' => '1'])['ok']), 'Person ins Paket, nicht doppelt');
$h = $html($read('lists', ['tab' => 'packs']));
t(str_contains($h, 'Fuchsrudel') && str_contains($h, 'data-ordform="pack_save"') && str_contains($h, 'data-open-form'), 'Reiter „Starterpakete“');
$h = $html($read('pack', $pr));
t(str_contains($h, 'Fuchsrudel') && str_contains($h, 'data-do="follow"') && str_contains($h, 'data-ord="followplan"') && str_contains($h, 'data-ord="pack_delete"') && str_contains($h, 'data-ordform="member"'), 'Paket: einzeln folgen, Allen folgen, Verwalten');
$h = $html($read('packedit', $pr)); preg_match('/name="cid" value="([^"]+)"/', $h, $m);
$r = $act('pack_save', $pr + ['cid' => $m[1] ?? '', 'name' => 'Rudel', 'description' => 'Zum Start']);
$v = current($records('app.bsky.graph.starterpack'));
t(!empty($r['ok']) && $v['name'] === 'Rudel' && $v['list'] === $PLIST, 'bearbeitet, Liste bleibt');
$r = $act('pack_delete', $pr + ['ok' => '1']);
t(!empty($r['ok']) && $records('app.bsky.graph.starterpack') === [] && $records('app.bsky.graph.list') === [] && $records('app.bsky.graph.listitem') === [], 'gelöscht samt Liste und Einträgen');
$st('records', ['app.bsky.graph.list/normal' => ['purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Normal'], 'app.bsky.graph.listitem/i1' => ['list' => 'at://' . AF_DID . '/app.bsky.graph.list/normal', 'subject' => $P['carl']['did']],
    'app.bsky.graph.starterpack/q' => ['name' => 'Zeigt falsch', 'list' => 'at://' . AF_DID . '/app.bsky.graph.list/normal']]);
$r = $act('pack_delete', ['did' => AF_DID, 'rkey' => 'q', 'ok' => '1']);
t(!empty($r['ok']) && count($records('app.bsky.graph.list')) === 1 && count($records('app.bsky.graph.listitem')) === 1, 'eine gewöhnliche Liste wird nie mitgelöscht');
t(empty($act('pack_delete', ['did' => AF_DID2, 'rkey' => 'paket', 'ok' => '1'])['ok']), 'fremdes Paket nicht löschbar');

// ---------------------------------------------------------------- „Allen folgen“
$wipe();
$extra = $many(70); $GLOBALS['DB']['extra'] = $extra;
$me0 = af_actor(AF_DID, AF_HANDLE, 'Alice');
$GLOBALS['DB']['items'][$FPLIST] = array_merge($extra, [$me0, $P['gefolgt'], $P['block'], $P['stumm'], $P['adult'], $P['minor']]);
$GLOBALS['DB']['lists'][$FPLIST] = ['uri' => $FPLIST, 'cid' => 'x', 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'name' => 'p', 'purpose' => 'app.bsky.graph.defs#referencelist', 'labels' => []];
$GLOBALS['DB']['starter'][$FPACK] = ['uri' => $FPACK, 'cid' => 'x', 'record' => ['name' => 'Fremdes Paket', 'list' => $FPLIST], 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'list' => ['uri' => $FPLIST, 'listItemCount' => 76], 'labels' => []];
$fp = ['did' => AF_DID2, 'rkey' => 'paket'];
$follows = fn() => array_column($records('app.bsky.graph.follow'), 'subject');
/** wie die Seite: erst zählen, dann genau diese Auswahl bestätigen */
$fa = function (int $count, array $cfg = [], ?array $in = null) use ($act, $fp): array { $in ??= $fp; $p = $act('followplan', $in); return $act('followall', $in + ['ok' => '1', 'n' => (string)$count, 'sum' => (string)($p['sum'] ?? '')], $cfg); };
$r = $read('open', ['kind' => 'pack', 'adresse' => 'https://bsky.app/starter-pack/' . AF_HANDLE2 . '/paket']);
t(!empty($r['ok']) && $r['go']['act'] === 'pack', 'fremdes Paket per Adresse');
$h = $html($read('pack', $fp));
t(!str_contains($h, 'SCHUTZ-KONTO') && !str_contains($h, 'ERWACHSEN-KONTO') && !str_contains($h, 'data-ord="pack_delete"') && str_contains($h, 'data-ord="followplan"'), 'Mitglieder gefiltert, kein Verwalten');
$st('writes', null);
$r = $act('followplan', $fp);
t(!empty($r['ok']) && $r['n'] === 70 && $r['batch'] === 50 && $st('writes') === null, 'Zählen: ohne Gefolgte, Blockierte, Stumme, 18+, Schutz und mich selbst; höchstens 50');
t(empty($act('followall', $fp + ['n' => '50'])['ok']) && empty($fa(70)['ok']) && $st('writes') === null, 'ohne Bestätigung bzw. über 50: nichts');
$r = $fa(20);
t(empty($r['ok']) && $r['why'] === 'count' && $r['batch'] === 50 && $follows() === [], 'andere Zahl bestätigt: nichts, neue Zahl genannt');
$GLOBALS['DB']['lag'] = true;   // die App-Ansicht hinkt nach
$r = $fa(50);
t(!empty($r['ok']) && $r['followed'] === 50 && $r['left'] === 20 && count($follows()) === 50 && count($writes('com.atproto.repo.applyWrites')) === 1, '50 gefolgt, 20 offen – ein Aufruf');
$r = $fa(20);
t(!empty($r['ok']) && $r['left'] === 0 && count($follows()) === 70 && count(array_unique($follows())) === 70, 'fortgesetzt, auch bei nachhinkender Ansicht nichts doppelt');
$r = $fa(1);
t(empty($r['ok']) && count($follows()) === 70, 'niemand mehr: kein Erfolg');
$wipe(); $GLOBALS['DB']['lag'] = true;
$r = $fa(50, ['apply_lose' => 1]);
t(empty($r['ok']) && $r['why'] === 'unknown' && count($follows()) === 50, 'Antwort verloren: unklar gemeldet');
$r = $fa(20);
t(!empty($r['ok']) && count($follows()) === 70 && count(array_unique($follows())) === 70, 'nachgesehen: nichts doppelt');
$wipe(); $GLOBALS['DB']['lag'] = true;
$r = $fa(50, ['apply_drop' => 1]);
t(empty($r['ok']) && $follows() === [], 'nicht angekommen und keine Antwort: unklar');
$r = $fa(50);
t(!empty($r['ok']) && count($follows()) === 50, '… nachgesehen und dieselben erneut');
$wipe(); $GLOBALS['DB']['lag'] = true;
$fa(50, ['apply_lose' => 1]);
$r = $act('followall', $fp + ['ok' => '1', 'n' => '20', 'sum' => 'x'], ['record_code' => 500]);
t(empty($r['ok']) && count($follows()) === 50, 'Nachsehen geht nicht: nichts senden');
$wipe();
$r = $fa(50, ['apply_deny' => 1]);
t(empty($r['ok']) && $follows() === [], 'abgelehnt: kein Erfolg');
$r = $fa(50, ['rate' => true]);
t(empty($r['ok']) && $r['why'] === 'rate' && $follows() === [], 'Bremse des Servers wird beachtet');
atpc_q('UPDATE atpc_session SET pause_until = 0', []);

// ---------------------------------------------------------------- Label-Dienste
$wipe();
$LAB = 'did:plc:' . str_repeat('l', 24);
$GLOBALS['DB']['extra'] = [af_actor($LAB, 'labels.beispiel.de', 'Prüfdienst')];
$def = fn(string $id, string $name, string $set, bool $adult = false) => ['identifier' => $id, 'severity' => 'inform', 'blurs' => 'content', 'defaultSetting' => $set, 'adultOnly' => $adult, 'locales' => [['lang' => 'de', 'name' => $name, 'description' => 'Text zu ' . $name]]];
$GLOBALS['DB']['services'][$LAB] = ['uri' => 'at://' . $LAB . '/app.bsky.labeler.service/self', 'creator' => af_actor($LAB, 'labels.beispiel.de', 'Prüfdienst'), 'labels' => [],
    'policies' => ['labelValues' => ['spoiler', 'leise', 'nur18', 'porn'], 'labelValueDefinitions' => [$def('spoiler', 'Spoiler', 'warn'), $def('leise', 'Leise', 'ignore'), $def('nur18', 'GEHEIMLABEL', 'ignore', true), $def('loli-art', 'Verboten loli', 'warn')]]];
$FREMD = '[{"$type":"app.bsky.actor.defs#adultContentPref","enabled":false},{"$type":"app.bsky.actor.defs#contentLabelPref","label":"porn","visibility":"hide"},{"$type":"com.beispiel.fremd#x","leer":{},"f":1.0}]';
$st('prefs', '{"preferences":' . $FREMD . '}');
t(empty($act('labeler_set', ['actor' => AF_DID2, 'on' => '1'])['ok']) && $st('puts') === null, 'kein Label-Dienst: nichts geschrieben');
t(empty($act('labeler_set', ['actor' => GSLA_BSKY, 'on' => ''])['ok']) && empty($act('labeler_set', ['actor' => GSLA_BSKY, 'on' => '1'])['ok']) && $st('puts') === null, 'Moderationsdienst von Bluesky: nicht änderbar');
$r = $act('labeler_set', ['actor' => 'labels.beispiel.de', 'on' => '1']);
$b = (string)end($st('puts'));
t(!empty($r['ok']) && str_contains($b, '{"$type":"app.bsky.actor.defs#labelersPref","labelers":[{"did":"' . $LAB . '"}]}') && str_contains($b, substr($FREMD, 1, -1)), 'abonniert, Fremdes bleibt Zeichen für Zeichen');
t(empty($act('labeler_set', ['actor' => $LAB, 'on' => '1'])['ok']), 'nicht zweimal');
$h = $html($read('order', ['tab' => 'labels']));
t(str_contains($h, 'Prüfdienst') && str_contains($h, 'Spoiler') && str_contains($h, 'data-label="spoiler"') && !str_contains($h, 'GEHEIMLABEL') && !str_contains($h, 'Verboten') && !str_contains($h, 'nur18') && !str_contains($h, 'data-label="porn"')
    && str_contains($h, 'immer dabei') && str_contains($h, 'Vorgabe des Dienstes'), 'Labels zum Einstellen; 18+ bei geschlossenem Tor und Schutz-Begriffe nicht genannt');
t(str_contains($h, 'GhostLabels') && str_contains($h, 'href="labels.php"') && str_contains($h, 'data-actor="' . $GHOST . '" data-on="1"'), 'Karte GhostLabels');
t(preg_match('/data-actor="' . GSLA_BSKY . '" data-on/', $h) === 0, 'Bluesky-Moderation ohne Abbestellen');
$r = $act('label_set', ['actor' => $LAB, 'val' => 'spoiler', 'vis' => 'hide']);
$b = (string)end($st('puts'));
t(!empty($r['ok']) && str_contains($b, '"labelerDid":"' . $LAB . '","label":"spoiler","visibility":"hide"') && str_contains($b, substr($FREMD, 1, -1)) && str_contains($b, 'labelersPref'), 'Wahl gespeichert, allgemeine 18+-Einstellungen unberührt');
$act('label_set', ['actor' => $LAB, 'val' => 'leise', 'vis' => 'warn']); $r = $act('label_set', ['actor' => $LAB, 'val' => 'spoiler', 'vis' => 'ignore']);
$b = (string)end($st('puts'));
t(!empty($r['ok']) && substr_count($b, '"label":"spoiler"') === 1 && str_contains($b, '"label":"leise","visibility":"warn"') && str_contains($b, '"label":"spoiler","visibility":"ignore"'), 'zweiter Eintrag derselben Art: nur der gemeinte wird geändert');
t(empty($act('label_set', ['actor' => $LAB, 'val' => 'spoiler', 'vis' => 'ignore'])['ok']), 'gleiche Wahl: kein Erfolg');
$st('puts', null);
t(empty($act('label_set', ['actor' => $LAB, 'val' => 'nur18', 'vis' => 'ignore'])['ok']) && empty($act('label_set', ['actor' => $LAB, 'val' => 'porn', 'vis' => 'ignore'])['ok'])
    && empty($act('label_set', ['actor' => $LAB, 'val' => '!hide', 'vis' => 'ignore'])['ok']) && empty($act('label_set', ['actor' => AF_DID2, 'val' => 'spoiler', 'vis' => 'hide'])['ok'])
    && empty($act('label_set', ['actor' => $LAB, 'val' => 'spoiler', 'vis' => 'show-all'])['ok']) && $st('puts') === null, '18+, Systemlabels, nicht abonniert, unbekannte Wahl: nichts geschrieben');
// Anwendung: strenger ja, lockerer nie
$src = fn(string $val) => af_label($val, $LAB);
$dora = $P['dora'];
$posts = [af_post('z1', $dora, 'NORMALTEXT'), af_post('z2', $dora, 'SPOILERTEXT', ['labels' => [$src('spoiler')]]), af_post('z3', $dora, 'LEISETEXT', ['labels' => [$src('leise')]]),
    af_post('z4', $dora, 'NUR18TEXT', ['labels' => [$src('nur18')]]), af_post('z5', $dora, 'SCHUTZTEXT loli', ['labels' => [$src('spoiler')]]), af_post('z6', $dora, 'PORNTEXT', ['labels' => [$src('porn')]]),
    af_post('z7', $dora, 'SCHUTZWARN loli', ['labels' => [$src('leise')]])];
$inner = $GLOBALS['__af_data'];
$GLOBALS['__af_data'] = function (string $n, array $q) use ($inner, &$posts) { return $n === 'app.bsky.feed.getTimeline' ? ['feed' => array_map(fn($p) => ['post' => $p], $posts)] : $inner($n, $q); };
$home = fn() => $html($read('home'));
$h = $home();
t(str_contains($h, 'NORMALTEXT') && preg_match('/Mit Warnhinweis.*?LEISETEXT/s', $h) && str_contains($h, 'SPOILERTEXT') && !preg_match('/<summary>Mit Warnhinweis[^<]*<\/summary><div class="gsw-text" data-no-i18n>SPOILERTEXT/', $h), '„warnen“ eingeklappt, „aus“ offen');
t(!str_contains($h, 'NUR18TEXT') && !str_contains($h, 'SCHUTZTEXT') && !str_contains($h, 'SCHUTZWARN') && !str_contains($h, 'PORNTEXT'), 'Label „aus“ bzw. Vorgabe „aus“: 18+ und Schutz Minderjähriger bleiben zu');
t(str_contains((string)af_head($GLOBALS['FAKE_LAST'], 'atproto-accept-labelers'), 'did:plc:ar7c4by46qjdydhdevvrndac;redact, ' . $GHOST . ', ' . $LAB), 'Kopf mit Bluesky-Moderation, GhostLabels und Abonnierten');
// eine in der Bluesky-App gesetzte Wahl zu einem 18+-Label hebt unser Tor nie auf
$keep = $st('prefs');
$st('prefs', str_replace('{"preferences":[', '{"preferences":[{"$type":"app.bsky.actor.defs#contentLabelPref","labelerDid":"' . $LAB . '","label":"nur18","visibility":"warn"},', $keep));
t(!str_contains($home(), 'NUR18TEXT'), '18+-Label bleibt trotz eigener Wahl hinter dem Tor');
$st('prefs', $keep);
$act('label_set', ['actor' => $LAB, 'val' => 'spoiler', 'vis' => 'hide']);
t(!str_contains($home(), 'SPOILERTEXT'), '„ausblenden“ wirkt');
set_setting('gsw_adult_' . $OWN, '1');
$h = $home();
t(str_contains($h, 'NUR18TEXT') && str_contains($h, 'PORNTEXT') && !str_contains($h, 'SCHUTZTEXT'), 'Tor offen: 18+ sichtbar, Schutz bleibt');
t(str_contains($html($read('order', ['tab' => 'labels'])), '18+-Label – wird hier nicht geändert'), 'Tor offen: 18+-Label nur angezeigt');
set_setting('gsw_adult_' . $OWN, '0');
$GLOBALS['__af_data'] = $inner;
$many20 = implode(',', array_map(fn($a) => $a['did'], $many(30)));
t(count(atpc_accept($many20)) === ATPC_MAX_LABELERS && atpc_accept($many20)[0] === GSLA_BSKY . ';redact' && atpc_accept('') === [] && count(atpc_accept(GSLA_BSKY . ',' . $LAB . ',' . $LAB . ',kaputt')) === 2, 'Kopf: Obergrenze, keine Doppelten');
t(!empty($act('labeler_set', ['actor' => $GHOST, 'on' => '1'])['ok']) && str_contains((string)end($st('puts')), $GHOST), 'GhostLabels abonnieren');
t(!empty($act('labeler_set', ['actor' => $LAB, 'on' => ''])['ok']) && !str_contains((string)end($st('puts')), '{"did":"' . $LAB) && str_contains((string)end($st('puts')), '"label":"spoiler"') && empty($act('labeler_set', ['actor' => $LAB, 'on' => ''])['ok']), 'abbestellen, Wahl bleibt, nicht zweimal');
$st('puts', null); $r = $act('labeler_set', ['actor' => $LAB, 'on' => '1'], ['prefs_code' => 500]);
t(empty($r['ok']) && $st('puts') === null, 'Einstellungen unlesbar: nie geschrieben');

// ---------------------------------------------------------------- Live-Status
$wipe();
$url = 'https://twitch.beispiel.de/alice';
$r = $act('live_end'); t(empty($r['ok']), 'nicht live: beenden meldet keinen Erfolg');
$bad = [];
foreach (['http://twitch.beispiel.de/a', 'javascript:alert(1)', 'https://site-test.de/dashboard.php', 'https://site-test.de/live.php?key=abc', 'https://stream.site-test.de/hls/stream.m3u8', 'https://SITE-TEST.de./live.php', 'https://127.0.0.1/a', 'https://server.local/a',
    'https://a.beispiel.de/watch?token=abc', 'https://a.beispiel.de/watch?x=1&stream_key=abc', 'https://nutzer:pw@a.beispiel.de/', 'https://a.beispiel.de/live_123456_abcdefghijk', ''] as $u) { $r = $act('live_set', ['url' => $u, 'minutes' => '60']); if (!empty($r['ok'])) $bad[] = $u; }
t($bad === [] && $records('app.bsky.actor.status') === [], 'nicht öffentliche Adressen, Schlüssel und fremde Seiten der eigenen Domain: nie veröffentlicht ' . implode(' ', $bad));
t(empty($act('live_set', ['url' => $url, 'minutes' => '600'])['ok']) && empty($act('live_set', ['url' => $url, 'minutes' => '60', 'title' => 'loli'])['ok']) && $records('app.bsky.actor.status') === [], 'Dauer und Schutz');
$r = $act('live_set', ['url' => $url, 'title' => 'Bauen', 'minutes' => '90']); t(empty($r['ok']), 'nur feste Dauern');
$r = $act('live_set', ['url' => 'https://site-test.de/live.php', 'title' => 'Bauen', 'minutes' => '120']);
$v = current($records('app.bsky.actor.status'));
t(!empty($r['ok']) && $v['status'] === GSV_LIVE && $v['durationMinutes'] === 120 && $v['embed']['external']['uri'] === 'https://site-test.de/live.php' && abs(strtotime($v['createdAt']) - time()) < 60, 'Live gesetzt (öffentliche Live-Seite)');
$st('records', ['app.bsky.actor.status/self' => $v + ['zukunft' => 7]]);
$h = $html($read('live')); preg_match('/name="cid" value="([^"]+)"/', $h, $m);
t(str_contains($h, 'data-ord="live_end"') && str_contains($h, 'Twitch') && str_contains($h, 'verlängern'), 'Ansicht: verlängern, beenden, ehrlicher Hinweis');
t(empty($act('live_set', ['url' => $url, 'minutes' => '60', 'cid' => 'alt'])['ok']), 'veralteter Stand: nichts');
$r = $act('live_set', ['url' => $url, 'title' => 'Weiter', 'minutes' => '240', 'cid' => $m[1]]);
$v = current($records('app.bsky.actor.status'));
t(!empty($r['ok']) && $v['durationMinutes'] === 240 && $v['zukunft'] === 7 && $v['embed']['external']['uri'] === $url, 'verlängert, Unbekanntes bleibt');
t(!empty($act('live_end')['ok']) && $records('app.bsky.actor.status') === [], 'beendet');
t(gsv_default(['uid' => $OWN]) === ['', ''], 'GhostLive nicht eingerichtet: keine Vorgabe');
// fremde Live-Angaben
$status = fn(array $x = [], string $title = 'LIVETITEL', string $uri = 'https://twitch.beispiel.de/d') => ['status' => $x + ['status' => GSV_LIVE, 'record' => [], 'embed' => ['external' => ['uri' => $uri, 'title' => $title, 'description' => '']], 'expiresAt' => gmdate('c', time() + 600), 'isActive' => true]];
$prof = function (array $p) use ($P, $read, $html) { $GLOBALS['DB']['profile'] = [$P['dora']['did'] => $p]; return $html($read('profile', ['actor' => $P['dora']['did']])); };
t(str_contains($prof($status()), 'LIVETITEL') && str_contains($prof($status()), 'href="https://twitch.beispiel.de/d"'), 'Live im Profil');
t(!str_contains($prof($status(['expiresAt' => gmdate('c', time() - 5)])), 'LIVETITEL') && !str_contains($prof($status(['isActive' => false])), 'LIVETITEL') && !str_contains($prof($status(['isDisabled' => true])), 'LIVETITEL')
    && !str_contains($prof($status(['expiresAt' => null, 'record' => ['status' => GSV_LIVE, 'createdAt' => gmdate('c', time() - 7200), 'durationMinutes' => 60]])), 'LIVETITEL'), 'abgelaufen oder gesperrt: nicht gezeigt');
t(!str_contains($prof($status([], 'LIVETITEL loli')), 'LIVETITEL') && !str_contains($prof($status(['labels' => [af_label('porn')]])), 'LIVETITEL') && !str_contains($prof($status([], 'x', 'javascript:alert(1)')), 'gsw-livecard'), 'Filter: Schutz, 18+, keine gefährliche Adresse');
$GLOBALS['DB']['profile'] = [];
$posts = [af_post('l1', $P['dora'] + $status(), 'Hallo')];
$GLOBALS['__af_data'] = function (string $n, array $q) use ($inner, &$posts) { return $n === 'app.bsky.feed.getTimeline' ? ['feed' => array_map(fn($p) => ['post' => $p], $posts)] : $inner($n, $q); };
t(str_contains($html($read('home')), 'class="gsw-live"'), 'Kennzeichen am Beitrag');
$GLOBALS['__af_data'] = $inner;



// ================================================================ Nachprüfung
$OPEN = fn() => set_setting('gsw_adult_' . $OWN, '1');
$CLOSE = fn() => set_setting('gsw_adult_' . $OWN, '0');
$forget = function () { foreach (site_db()->query("SELECT key FROM settings WHERE key LIKE 'gsw_lab%'")->fetchAll(PDO::FETCH_COLUMN) as $k) set_setting($k, ''); };
$baseData = $GLOBALS['__af_data'];
$OVER = [];
$GLOBALS['__af_data'] = function (string $n, array $q) use ($baseData, &$OVER) { return isset($OVER[$n]) ? $OVER[$n]($q) : $baseData($n, $q); };
$LABDEF = ['uri' => 'at://' . $LAB . '/app.bsky.labeler.service/self', 'creator' => af_actor($LAB, 'labels.beispiel.de', 'Prüfdienst'), 'labels' => [],
    'policies' => ['labelValues' => ['nur18', 'harmlos', 'weg', 'leise'], 'labelValueDefinitions' => [$def('nur18', 'Nur18', 'ignore', true), $def('harmlos', 'Harmlos', 'ignore'), $def('weg', 'Weg', 'hide'), $def('nurweg', 'NurWeg', 'hide', true), $def('leise', 'Leise', 'warn')]]];
$PREFS = '{"preferences":[{"$type":"app.bsky.actor.defs#labelersPref","labelers":[{"did":"' . $LAB . '"}]}]}';
$labels = function (array $services = null) use ($st, $wipe, $forget, &$OVER, $LABDEF, $LAB, $PREFS) {
    $wipe(); $forget(); $OVER = [];
    $st('prefs', $PREFS);
    $GLOBALS['DB']['services'] = $services ?? [$LAB => $LABDEF];
};
$vis = fn(string $h) => str_contains($h, 'MARKE');
$who = fn(array $x = []) => $x + $P['dora'];
$W = 'MARKE schoolgirl cub';
require_once $root . '/inc/modules/nsfwbluesky.php';
t(!sb_blocked($W) && nsfw_bsky_blocked([$W], [], [], []), 'Prüfwort: nur der strengere 18+-Schutzfilter greift');
/** jede Stelle: $l = Labels, $text = Text mit Marke → HTML der Ansicht */
$sites = [
    'Beitrag' => function (array $l, string $text) use (&$OVER, $who, $read, $html) { $p = af_post('y1', $who(), $text, ['labels' => $l]); $OVER['app.bsky.feed.getTimeline'] = fn() => ['feed' => [['post' => $p]]]; return $html($read('home')); },
    'Konto' => function (array $l, string $text) use (&$OVER, $who, $read, $html, $baseData) { $a = $who(['description' => $text, 'labels' => $l]); $OVER['app.bsky.actor.getProfile'] = fn($q) => ($q['actor'] ?? '') === $a['did'] ? $a : $baseData('app.bsky.actor.getProfile', $q); return $html($read('profile', ['actor' => $a['did']])); },
    'Personenzeile' => function (array $l, string $text) use (&$OVER, $who, $read, $html) { $a = $who(['description' => $text, 'labels' => $l]); $OVER['app.bsky.actor.searchActors'] = fn() => ['actors' => [$a]]; return $html($read('search', ['kind' => 'people', 'q' => 'x'])); },
    'Liste' => function (array $l, string $text) use (&$OVER, $read, $html) { $x = ['uri' => 'at://' . AF_DID2 . '/app.bsky.graph.list/y', 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'name' => $text, 'purpose' => 'app.bsky.graph.defs#curatelist', 'labels' => $l]; $OVER['app.bsky.graph.getList'] = fn() => ['list' => $x, 'items' => []]; $OVER['app.bsky.feed.getListFeed'] = fn() => ['feed' => []]; return $html($read('list', ['did' => AF_DID2, 'rkey' => 'y'])); },
    'Feed' => function (array $l, string $text) use (&$OVER, $read, $html) { $g = ['uri' => 'at://' . AF_DID2 . '/app.bsky.feed.generator/y', 'displayName' => $text, 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'labels' => $l]; $OVER['app.bsky.feed.getFeedGenerators'] = fn() => ['feeds' => [$g]]; $OVER['app.bsky.feed.getFeed'] = fn() => ['feed' => []]; return $html($read('feed', ['did' => AF_DID2, 'rkey' => 'y'])); },
    'Starterpaket' => function (array $l, string $text) use (&$OVER, $read, $html, $FPACK, $FPLIST) { $s = ['uri' => $FPACK, 'record' => ['name' => $text, 'list' => $FPLIST], 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'list' => ['uri' => $FPLIST], 'labels' => $l]; $OVER['app.bsky.graph.getStarterPack'] = fn() => ['starterPack' => $s]; $OVER['app.bsky.graph.getList'] = fn() => ['list' => ['uri' => $FPLIST], 'items' => []]; return $html($read('pack', ['did' => AF_DID2, 'rkey' => 'paket'])); },
    'Zitat' => function (array $l, string $text) use (&$OVER, $who, $read, $html) { $p = af_post('y2', af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'aussen', ['embed' => ['$type' => 'app.bsky.embed.record#view', 'record' => ['$type' => 'app.bsky.embed.record#viewRecord', 'uri' => 'at://' . AF_DID2 . '/app.bsky.feed.post/q', 'author' => $who(), 'value' => ['text' => $text], 'labels' => $l, 'embeds' => []]]]); $OVER['app.bsky.feed.getTimeline'] = fn() => ['feed' => [['post' => $p]]]; return $html($read('home')); },
    'zitiertes Starterpaket' => function (array $l, string $text) use (&$OVER, $read, $html) { $p = af_post('y3', af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'aussen', ['embed' => ['$type' => 'app.bsky.embed.record#view', 'record' => ['$type' => 'app.bsky.graph.defs#starterPackViewBasic', 'uri' => 'at://' . AF_DID2 . '/app.bsky.graph.starterpack/y', 'record' => ['name' => $text], 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'labels' => $l]]]); $OVER['app.bsky.feed.getTimeline'] = fn() => ['feed' => [['post' => $p]]]; return $html($read('home')); },
    'Mitteilung' => function (array $l, string $text) use (&$OVER, $who, $read, $html) { $a = $who(['displayName' => $text, 'labels' => $l]); $OVER['app.bsky.notification.listNotifications'] = fn() => ['notifications' => [['uri' => 'at://' . $a['did'] . '/app.bsky.graph.follow/y', 'author' => $a, 'reason' => 'follow', 'record' => [], 'isRead' => false, 'indexedAt' => '2027-01-01T12:00:00Z']]]; return $html($read('notifications')); },
    'Live' => function (array $l, string $text) use (&$OVER, $who, $read, $html, $baseData, $status) { $x = $status(['labels' => $l], $text); $a = $who($x); $OVER['app.bsky.actor.getProfile'] = fn($q) => ($q['actor'] ?? '') === $a['did'] ? $a : $baseData('app.bsky.actor.getProfile', $q); return $html($read('profile', ['actor' => $a['did']])); },
];
$labels();
foreach ($sites as $name => $f) {
    $OPEN();
    $control = $vis($f([$src('harmlos')], 'MARKE ganz normal')) && $vis($f([$src('nur18')], 'MARKE ganz normal'));
    $hard = !$vis($f([af_label('porn')], $W)); $soft = !$vis($f([$src('nur18')], $W));
    $CLOSE();
    $closed = !$vis($f([$src('nur18')], 'MARKE ganz normal')) && $vis($f([$src('harmlos')], 'MARKE ganz normal'));
    t($control && $hard && $soft && $closed, "18+-Label eines Dienstes wie „porn“: $name (offen $hard/$soft, Kontrolle $control, zu $closed)");
    $OVER = [];
}
// Dienst-Regel „ausblenden“ an Konten, Listen, Feeds und den übrigen Stellen; „warnen“ auf Kontoebene
foreach ($sites as $name => $f) { t($vis($f([$src('harmlos')], 'MARKE x')) && !$vis($f([$src('weg')], 'MARKE x')), "„ausblenden“ des Dienstes wirkt: $name"); $OVER = []; }
foreach (['Personenzeile', 'Konto'] as $name) { $h = $sites[$name]([$src('leise')], 'MARKE x'); t(preg_match('/<summary>Mit Warnhinweis[^<]*<\/summary><p[^>]*>MARKE/', $h) === 1, "„warnen“ am Konto: $name"); $OVER = []; }

// fehlende Angaben: nie lockerer
$cases = ['getServices 500' => fn() => ['http' => [AF_PDS . '/xrpc/app.bsky.labeler.getServices' => af_json(['error' => 'x'], 500)]], 'leer' => fn() => [], 'kaputt' => fn() => [], 'ohne Stufe' => fn() => []];
foreach ($cases as $case => $cfg) {
    $labels($case === 'leer' ? [] : ($case === 'kaputt' ? [$LAB => ['creator' => af_actor($LAB, 'labels.beispiel.de', 'Prüfdienst'), 'policies' => 'kaputt']] : null));
    if ($case === 'ohne Stufe') { atpc_disconnect($OWN, $id); $id = $connect(true, false); $st('prefs', $PREFS); }
    $p = fn(string $t, string $val) => af_post('u' . $val, $who(), $t, ['labels' => [$src($val)]]);
    $OVER['app.bsky.feed.getTimeline'] = fn() => ['feed' => [['post' => $p('ERSTTEXT', 'harmlos')], ['post' => $p('ZWEITTEXT', 'spam')], ['post' => af_post('frei', $who(), 'FREITEXT')]]];
    $CLOSE(); $r = $read('home', [], $cfg()); $h = $html($r);
    $closed = str_contains($h, 'FREITEXT') && !str_contains($h, 'ERSTTEXT') && !str_contains($h, 'ZWEITTEXT') && str_contains($h, 'abonnierten Label-Diensten');
    $OVER['app.bsky.feed.getTimeline'] = fn() => ['feed' => [['post' => $p('MARKE schoolgirl cub', 'harmlos')], ['post' => $p('ERSTTEXT', 'leise')]]];
    $OPEN(); $h = $html($read('home', [], $cfg())); $CLOSE();
    t($closed && !str_contains($h, 'MARKE') && str_contains($h, 'ERSTTEXT'), "ohne Angaben ($case): zu = alles Gekennzeichnete weg samt Hinweis, offen = Schutzfilter ($closed)");
    if ($case === 'ohne Stufe') { atpc_disconnect($OWN, $id); $id = $connect(true, true); }
    $OVER = [];
}
// zuletzt bekannte Angaben und Einstellungen
$labels();
$p = fn(string $t, string $val) => af_post('v' . $val . strlen($t), $who(), $t, ['labels' => [$src($val)]]);
$OVER['app.bsky.feed.getTimeline'] = fn() => ['feed' => [['post' => $p('ERSTTEXT', 'harmlos')], ['post' => $p('NURTEXT', 'nur18')], ['post' => $p('NEUTEXT', 'unbekannt')], ['post' => $p('WEGTEXT', 'weg')]]];
$read('home');
$down = ['http' => [AF_PDS . '/xrpc/app.bsky.labeler.getServices' => af_json(['error' => 'x'], 500)]];
$h = $html($read('home', [], $down));
t(str_contains($h, 'ERSTTEXT') && !str_contains($h, 'NURTEXT') && !str_contains($h, 'NEUTEXT') && !str_contains($h, 'WEGTEXT'), 'gemerkte Angaben: Bekanntes wie zuvor, Unbekanntes und 18+ zurückgehalten');
$posts = $OVER['app.bsky.feed.getTimeline']; $TLH = '';
$OVER['app.bsky.feed.getTimeline'] = function () use ($posts, &$TLH) { $TLH = af_head($GLOBALS['FAKE_LAST'], 'atproto-accept-labelers'); return $posts([]); };
$h = $html($read('home', [], ['prefs_code' => 500]));
t(!str_contains($h, 'NURTEXT') && !str_contains($h, 'WEGTEXT') && str_contains($h, 'zuletzt bekannte Stand') && str_contains($TLH, $LAB), 'Einstellungen nicht lesbar: zuletzt bekannte Dienste und Wahl gelten');
atpc_disconnect($OWN, $id);
t(setting('gsw_lab_' . $OWN . '_' . $id, '') === '', 'Trennen vergisst die gemerkte Wahl');
$id = $connect(true, true);
// 18+ und eigene Wahl/Vorgabe getrennt: das Strengere gilt auch bei offenem Tor
$labels(); $OPEN();
$OVER['app.bsky.feed.getTimeline'] = fn() => ['feed' => [['post' => $p('VORGABETEXT', 'nurweg')], ['post' => $p('WAHLTEXT', 'nur18')], ['post' => $p('ERSTTEXT', 'harmlos')]]];
$st('prefs', str_replace('{"preferences":[', '{"preferences":[{"$type":"app.bsky.actor.defs#contentLabelPref","labelerDid":"' . $LAB . '","label":"nur18","visibility":"hide"},', $PREFS));
$h = $html($read('home'));
t(!str_contains($h, 'VORGABETEXT') && !str_contains($h, 'WAHLTEXT') && str_contains($h, 'ERSTTEXT'), 'offenes Tor: „ausblenden“ als Vorgabe oder Wahl zu einem 18+-Label gilt weiter');
$h = $html($read('order', ['tab' => 'labels']));
t(str_contains($h, 'data-label="harmlos"') && !str_contains($h, '<b>0</b> <span>ausgeblendet'), 'nichts übersprungen: keine Zahl');
$CLOSE();
$h = $html($read('order', ['tab' => 'labels']));
t(!str_contains($h, 'Nur18') && preg_match('/<b>2<\/b> <span>ausgeblendet<\/span>/', $h) === 1, 'übersprungene Label-Namen werden gezählt');
// Vorgabe des Bluesky-Dienstes
$labels([$LAB => $LABDEF, GSLA_BSKY => ['creator' => af_actor(GSLA_BSKY, 'moderation.bsky.app', 'Moderation'), 'labels' => [], 'policies' => ['labelValues' => ['intern', 'porn'], 'labelValueDefinitions' => [$def('intern', 'Intern', 'hide'), $def('porn', 'Porn', 'hide')]]]]);
$OVER['app.bsky.feed.getTimeline'] = fn() => ['feed' => [['post' => af_post('b1', $who(), 'INTERNTEXT', ['labels' => [af_label('intern')]])], ['post' => af_post('b2', $who(), 'PORNTEXT', ['labels' => [af_label('porn')]])]]];
$OPEN(); $h = $html($read('home')); $CLOSE();
t(!str_contains($h, 'INTERNTEXT') && str_contains($h, 'PORNTEXT') && $calls('dids=' . rawurlencode(GSLA_BSKY)) > 0, 'Vorgabe des Bluesky-Dienstes gilt; die festen 18+-Werte regelt allein unser Tor');
$OVER = []; $forget();

// ---------------------------------------------------------------- „Allen folgen“: eine Sperre, ein Merker je Konto, dieselbe Auswahl
$wipe(); $extra = $many(70); $GLOBALS['DB']['extra'] = $extra; $GLOBALS['DB']['lag'] = true;
$FPACK2 = 'at://' . AF_DID2 . '/app.bsky.graph.starterpack/zwei'; $FPLIST2 = 'at://' . AF_DID2 . '/app.bsky.graph.list/zwei';
$mk = fn(string $u, string $l) => ['uri' => $u, 'record' => ['name' => 'Paket', 'list' => $l], 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'list' => ['uri' => $l], 'labels' => []];
$ml = fn(string $l) => ['uri' => $l, 'creator' => af_actor(AF_DID2, AF_HANDLE2, 'Bert'), 'name' => 'p', 'purpose' => 'app.bsky.graph.defs#referencelist', 'labels' => []];
$GLOBALS['DB']['starter'] = [$FPACK => $mk($FPACK, $FPLIST), $FPACK2 => $mk($FPACK2, $FPLIST2)];
$GLOBALS['DB']['lists'] = [$FPLIST => $ml($FPLIST), $FPLIST2 => $ml($FPLIST2)];
$GLOBALS['DB']['items'] = [$FPLIST => array_slice($extra, 0, 10), $FPLIST2 => array_slice($extra, 5, 10)];
$two = ['did' => AF_DID2, 'rkey' => 'zwei'];
$plan = $act('followplan', $fp);
$GLOBALS['DB']['items'][$FPLIST] = array_slice($extra, 1, 10);
$r = $act('followall', $fp + ['ok' => '1', 'n' => '10', 'sum' => $plan['sum']]);
t(empty($r['ok']) && $r['why'] === 'count' && $r['batch'] === 10 && $follows() === [], 'gleiche Zahl, andere Personen: neu bestätigen');
$GLOBALS['DB']['items'][$FPLIST] = array_slice($extra, 0, 10);
// zweiter Tab: solange einer folgt, geht nichts anderes
$lock = fopen(data_path('cache/gsw-follow-' . substr(hash('sha256', AF_DID), 0, 32) . '.lock'), 'c'); flock($lock, LOCK_EX);
$a1 = $act('followplan', $fp); $a2 = $act('followall', $two + ['ok' => '1', 'n' => '10', 'sum' => 'x']); $a3 = $act('follow', ['actor' => $extra[0]['did'], 'on' => '1']);
t(($a1['why'] ?? '') === 'busy' && ($a2['why'] ?? '') === 'busy' && ($a3['why'] ?? '') === 'busy' && $follows() === [], 'Sperre je Konto: Zählen, Allen folgen und einzelnes Folgen warten');
flock($lock, LOCK_UN); fclose($lock);
$r = $fa(10, ['apply_lose' => 1]);
t(($r['why'] ?? '') === 'unknown' && count($follows()) === 10, 'Antwort verloren');
$r = $fa(5, [], $two);
t(!empty($r['ok']) && count($follows()) === 15 && count(array_unique($follows())) === 15, 'zweites Paket danach: die unklare Portion zählt mit, je Person genau ein Eintrag');
$rec0 = (string)array_search($extra[0]['did'], array_column($records('app.bsky.graph.follow'), 'subject', null), true);
$st('writes', null);
$r = $act('follow', ['actor' => $extra[0]['did'], 'on' => '1']);
t(!empty($r['ok']) && $r['rec'] !== '' && $writes('com.atproto.repo.createRecord') === [] && count($follows()) === 15, 'einzelnes Folgen bei nachhinkender Ansicht: kein zweiter Eintrag');
$r2 = $act('follow', ['actor' => $extra[0]['did'], 'on' => '', 'rec' => $r['rec']]);
$r3 = $act('follow', ['actor' => $extra[0]['did'], 'on' => '1']);
t(!empty($r2['ok']) && !empty($r3['ok']) && count($follows()) === 15 && count(array_unique($follows())) === 15, 'entfolgen und wieder folgen geht weiter');

// erst einzeln gefolgt, dann „Allen folgen“: die nachhinkende Ansicht führt zu keinem zweiten Eintrag
$wipe(); $GLOBALS['DB']['lag'] = true;
$act('follow', ['actor' => $extra[2]['did'], 'on' => '1']);
$r = $fa(9);
t(!empty($r['ok']) && count($follows()) === 10 && count(array_unique($follows())) === 10, 'einzeln Gefolgte zählen beim „Allen folgen“ mit');

// ---------------------------------------------------------------- Löschen: erst nach einem sauberen Durchlauf
$seed = function (int $count) use ($st, $wipe, $P) {
    $wipe();
    $o = ['app.bsky.graph.list/gross' => ['$type' => 'app.bsky.graph.list', 'purpose' => 'app.bsky.graph.defs#curatelist', 'name' => 'Groß']];
    for ($i = 0; $i < $count; $i++) $o['app.bsky.graph.listitem/m' . str_pad((string)$i, 4, '0', STR_PAD_LEFT)] = ['list' => 'at://' . AF_DID . '/app.bsky.graph.list/gross', 'subject' => $P['carl']['did']];
    $st('records', $o);
};
$GR = ['did' => AF_DID, 'rkey' => 'gross', 'ok' => '1'];
$left = fn() => count($records('app.bsky.graph.listitem'));
$there = fn() => isset($records('app.bsky.graph.list')['app.bsky.graph.list/gross']);
$seed(5);
$r = $act('list_delete', $GR + ['cursor' => '0']);
t(!empty($r['done']) && $left() === 0 && !$there(), 'falscher Cursor vom Browser: wird nicht beachtet');
$seed(150);
$r = $act('list_delete', $GR, ['list_page' => 2]);
t(empty($r['done']) && !empty($r['ok']) && $left() > 0 && $there(), 'zu viel für einen Klick: Liste bleibt');
// dazwischen kommt ein Mitglied hinzu (neuer rkey = vorn, vom laufenden Durchlauf schon passiert)
$st('records', $st('records') + ['app.bsky.graph.listitem/z9999' => ['list' => 'at://' . AF_DID . '/app.bsky.graph.list/gross', 'subject' => $P['dora']['did']]]);
for ($i = 0; $i < 8 && empty($r['done']); $i++) $r = $act('list_delete', $GR + ['cursor' => 'a'], ['list_page' => 2]);
t(!empty($r['done']) && $left() === 0 && !$there(), 'zwischen zwei Portionen Hinzugekommenes wird mitgelöscht, nichts verwaist');
// ein Eintrag mit fremder Kennung mitten im schon durchsuchten Teil: nur ein neuer Durchlauf ab Anfang findet ihn
$seed(150);
$r = $act('list_delete', $GR, ['list_page' => 2]);
$st('records', $st('records') + ['app.bsky.graph.listitem/m0100x' => ['list' => 'at://' . AF_DID . '/app.bsky.graph.list/gross', 'subject' => $P['dora']['did']]]);
for ($i = 0; $i < 8 && empty($r['done']); $i++) $r = $act('list_delete', $GR, ['list_page' => 2]);
t(empty($r['ok']) === false && !empty($r['done']) && $left() === 0, 'nach einem Durchlauf mit Treffern folgt ein weiterer ab Anfang');
// sauberer, aber über Klicks verteilter Durchlauf: das vorn Hinzugekommene wird trotzdem gefunden
$seed(0);
$o = $st('records');
for ($i = 0; $i < 130; $i++) $o['app.bsky.graph.listitem/k' . str_pad((string)$i, 4, '0', STR_PAD_LEFT)] = ['list' => 'at://' . AF_DID . '/app.bsky.graph.list/andere', 'subject' => $P['carl']['did']];
$st('records', $o);
$r = $act('list_delete', $GR, ['list_page' => 2]);
t(empty($r['done']) && $there(), 'erster Klick: noch nicht ganz durchsucht');
$st('records', $st('records') + ['app.bsky.graph.listitem/z9999' => ['list' => 'at://' . AF_DID . '/app.bsky.graph.list/gross', 'subject' => $P['dora']['did']]]);
for ($i = 0; $i < 6 && empty($r['done']); $i++) $r = $act('list_delete', $GR, ['list_page' => 2]);
t(!empty($r['done']) && !isset($records('app.bsky.graph.listitem')['app.bsky.graph.listitem/z9999']) && !$there(), 'vorn Hinzugekommenes nach sauberem Rest gefunden');
$seed(0);
$st('records', ['app.bsky.graph.list/pl' => ['purpose' => 'app.bsky.graph.defs#referencelist', 'name' => 'p'], 'app.bsky.graph.starterpack/sp' => ['name' => 'p', 'list' => 'at://' . AF_DID . '/app.bsky.graph.list/pl'],
    'app.bsky.graph.listitem/a1' => ['list' => 'at://' . AF_DID . '/app.bsky.graph.list/pl', 'subject' => $P['carl']['did']]]);
$r = $act('pack_delete', ['did' => AF_DID, 'rkey' => 'sp', 'ok' => '1', 'cursor' => '0']);
t(!empty($r['done']) && $left() === 0 && $records('app.bsky.graph.starterpack') === [], 'Starterpaket ebenso');

// ---------------------------------------------------------------- Live-Adresse: nichts Internes, keine eigenen Domains, kein Schlüssel
$wipe();
set_setting('domains_cfg', (string)json_encode(['main' => 'site-test.de', 'domains' => [['host' => 'zweit-test.de', 'mode' => 'serve']]]));
$bad = [];
foreach (['https://0x7f.0.0.1/a', 'https://2130706433/a', 'https://127.1/a', 'https://0x7f000001/a', 'https://[::1]/a', 'https://[::ffff:7f00:1]/a', 'https://127.0.0.1./a', 'https://fritz.box/a', 'https://nas.fritz.box/a', 'https://router.home.arpa/a', 'https://x.internal/a', 'https://x.lan/a', 'https://x.LOCAL/a', 'https://localhost/a', 'https://a.localhost/a',
    'https://zweit-test.de/a', 'https://sub.zweit-test.de/a', 'https://www.site-test.de/dashboard.php', 'https://a.beispiel.de/w?next=https%3A%2F%2Fsite-test.de%2Fdashboard.php', 'https://a.beispiel.de/w?n=https%253A%252F%252Fzweit-test.de%252Fx', 'https://a.beispiel.de/#site-test.de/admin.php',
    'https://a.beispiel.de/w?%74oken=abc', 'https://a.beispiel.de/w#access_token=abc', 'https://a.beispiel.de/w?a=1%26key%3Dabc', 'https://a.beispiel.de/l%69ve_123456_abcdefghijk', 'https://site-test.de/live.php#x'] as $u) {
    $r = $act('live_set', ['url' => $u, 'title' => 'x', 'minutes' => '60']); if (!empty($r['ok'])) $bad[] = $u;
}
foreach (['live_123456_abcdefghijk', 'siehe site-test.de/admin.php', 'zweit-test.de', 'Schlüssel: ?stream_key=abc', 'live%5F123456%5Fabcdefghijk'] as $title) { $r = $act('live_set', ['url' => 'https://a.beispiel.de/w', 'title' => $title, 'minutes' => '60']); if (!empty($r['ok'])) $bad[] = $title; }
t($bad === [] && $records('app.bsky.actor.status') === [], 'alle Schreibweisen abgelehnt ' . implode(' ', $bad));
$ok = [];
foreach (['https://twitch.beispiel.de/alice', 'https://xn--bcher-kva.beispiel.de/w?v=1', 'https://site-test.de/live.php', 'https://notsite-test.de/w'] as $u) { $st('records', null); $r = $act('live_set', ['url' => $u, 'title' => 'Ich streame auf site-test.de/live.php', 'minutes' => '60']); $st('records', null); $r = $act('live_set', ['url' => $u, 'title' => 'Bauen', 'minutes' => '60']); if (empty($r['ok'])) $ok[] = $u . ' ' . ($r['error'] ?? ''); }
t($ok === [], 'gewöhnliche Adressen gehen ' . implode(' ', $ok));
set_setting('domains_cfg', '');

// ---------------------------------------------------------------- GhostLive als Vorgabe: nur das eigene, offene Fenster
$live = $tmp . '/live'; mkdir($live . '/web', 0700, true);
file_put_contents($live . '/env', "GLIVE_URL='https://live.site-test.de'\nGLIVE_LOCAL='http://127.0.0.1:8080'\nGLIVE_ADMIN_PASSWORD='geheim-geheim'\n"); file_put_contents($live . '/bin', 'x');
foreach (['GN_LIVE_ENV' => $live . '/env', 'GN_LIVE_BIN' => $live . '/bin', 'GN_LIVE_RUN' => $live, 'GN_LIVE_AUS' => $live . '/aus'] as $k => $v) putenv("$k=$v");
$win = function (int $uid, string $phase, int $bis = 3600) use ($live) {
    set_setting(GLIVE_STATE_KEY, (string)json_encode(['id' => 'abcdef0123456789', 'uid' => $uid, 'ver' => 1, 'titel' => 'Mein Stream', 'name' => 'A', 'auf' => time() - 10, 'bis' => time() + $bis, 'ub' => 0]));
    foreach (['web-id', 'web-ergebnis', 'offen'] as $f) @unlink("$live/$f");
    if ($phase === 'offen') { file_put_contents("$live/web-id", 'abcdef0123456789'); file_put_contents("$live/web-ergebnis", 'abcdef0123456789 offen'); file_put_contents("$live/offen", (string)(time() + $bis)); }
};
require_once $root . '/inc/modules/ghostlive.php';
require_once $root . '/inc/core/pages.php';
pages_sync();
$dflt = fn() => gsv_default(['uid' => $OWN]);
$wipe();
$win($OWN, 'offen');
t(glive_installed() && glive_phase(glive_state()) === 'offen' && $dflt() === ['https://site-test.de/live.php', 'Mein Stream'], 'eigenes offenes Fenster: Vorgabe');
$h = $html($read('live'));
t(str_contains($h, 'value="https://site-test.de/live.php"') && str_contains($h, 'value="Mein Stream"') && !str_contains($h, 'geheim') && !str_contains($h, 'live.site-test.de'), 'im Formular nur die öffentliche Seite');
$win($OWN + 7, 'offen'); $a = $dflt();
$win($OWN, 'wartet'); $b = [glive_phase(glive_state()), $dflt()];
$win($OWN, 'offen', -5); $c = $dflt();
t($a === ['', ''] && $b === ['wartet', ['', '']] && $c === ['', ''], 'fremdes, wartendes, abgelaufenes Fenster: keine Vorgabe');
$win($OWN, 'offen');
atpc_q("UPDATE pages SET access = 'users' WHERE slug = 'live.php'", []); $a = $dflt();
atpc_q("UPDATE pages SET access = 'public' WHERE slug = 'live.php'", []);
page_cat_schema(); $cat = (int)atpc_row("SELECT category_id FROM pages WHERE slug = 'live.php'")['category_id'];
atpc_q('UPDATE page_categories SET members_only = 1 WHERE id = ?', [$cat]); page_cat_closed($cat, true); $b = $dflt();
atpc_q('UPDATE page_categories SET members_only = 0 WHERE id = ?', [$cat]); page_cat_closed($cat, true);
t($a === ['', ''] && $b === ['', ''] && $dflt()[0] !== '', 'Seite nur für Angemeldete (Seite oder Kategorie): keine Vorgabe');
putenv('GN_LIVE_RUN=/nirgends'); putenv('GN_LIVE_ENV=/nirgends');

// ---------------------------------------------------------------- Zustimmungstext
$tsv = (string)file_get_contents($root . '/inc/data/ghostsky_web.tsv');
$form = gsp_allow_form(['handle' => 'a', 'me' => AF_DID, 'write' => true]);
preg_match('/<p class="gsw-note">([^<]+)<\/p>/', $form, $m);
$row = array_values(array_filter(explode("\n", $tsv), fn($l) => str_starts_with($l, ($m[1] ?? 'x') . "\t")));
t(str_contains($m[1] ?? '', 'Listen, Sperrlisten, Starterpakete, Label-Dienste, Live-Status') && count($row) === 1 && count(explode("\t", $row[0])) === 4, 'Zustimmungstext nennt die neuen Bereiche, in allen Sprachen');
$GLOBALS['__af_data'] = $baseData;

// ---------------------------------------------------------------- über HTTP: Gast, andere Konten, Vorschau, ohne CSRF – jede Aktion
$reads = [['lists', ['tab' => 'mod']], ['list', $ref], ['listedit', $ref], ['pack', $ref], ['packedit', $ref], ['lists_for', ['actor' => AF_DID2]], ['open', ['kind' => 'list', 'adresse' => 'x']], ['live', []], ['order', ['tab' => 'labels']]];
$mkrole = function (array $perms) { $db = site_db(); $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GswL' . bin2hex(random_bytes(3))]); $rid = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $p]); return $rid; };
$SU = auth_create($suName = 'gswlsu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'RootAdmin');
$MEM = auth_create('gswlm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole([]), 'Mitglied');
file_put_contents(SV_SUPERUSERS_FILE, $suName . "\n");
$wipe();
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
$actions = array_merge($all, $reads);
$bad = [];
foreach ($actions as [$a, $in]) {
    foreach (['' => 'Gast', 'mem' => 'Mitglied', 'su' => 'RootAdmin', 'vor' => 'Vorschau'] as $jar => $name) {
        [$c, $b] = $get('/ghostsky.php', ($jar !== '' ? ['jar' => $jar] : []) + ['post' => ['act' => $a, 'konto' => $id] + $in, 'headers' => ['Origin: http://site-test.de']]);
        if ($c !== 404 || str_contains($b, '"ok"') || str_contains($b, 'gsw')) $bad[] = "$name/$a $c";
    }
    [$c] = $get('/ghostsky.php', ['jar' => 'own', 'post' => ['act' => $a, 'konto' => $id] + $in, 'headers' => ['Origin: http://site-test.de']]);
    if ($c !== 403) $bad[] = "ohne CSRF/$a $c";
}
t($bad === [] && $st('writes') === null && $st('puts') === null, 'Gast, Mitglied, RootAdmin, Vorschau, ohne CSRF: ' . count($actions) . ' Aufrufe abgelehnt, nichts geschrieben ' . implode(', ', array_slice($bad, 0, 4)));
[$c, $b] = $get('/ghostsky.php', ['jar' => 'own', 'post' => ['act' => 'list_save', 'konto' => $id, 'name' => 'HTTP', 'purpose' => 'curate'], 'headers' => $csrf]);
t($c === 200 && (json_decode($b, true)['ok'] ?? false) === true, 'Gegenprobe: mit CSRF geht es');
[, $page] = $get('/ghostsky.php', ['jar' => 'own']);
t(str_contains($page, 'id="gswLists"') && !str_contains($page, 'Fremde Sperre'), 'Seite mit Fenster „Zu Liste hinzufügen“');
proc_terminate($proc); proc_close($proc);

t(str_contains(implode(' ', gsw_datenschutz()), 'Listen') && str_contains(implode(' ', gsw_datenschutz()), 'Live-Status'), 'Datenschutztext nennt die neuen Dinge');
atpc_delete_user($OWN);
t((int)atpc_row('SELECT COUNT(*) AS n FROM atpc_pub WHERE user_id = ?', [$OWN])['n'] === 0, 'Kontolöschung räumt auch die Merker weg');
echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN\n" : "Alle $n Tests bestanden\n");
exit($fails ? 1 : 0);
