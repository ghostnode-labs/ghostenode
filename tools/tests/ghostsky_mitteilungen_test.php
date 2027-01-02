<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Mitteilungen: Umfang („Mitteilungen erlauben“), Gruppen, Filter, 18+/Schutz Minderjähriger, „gesehen“, Einstellungen,
 * Glocke, Abos und GhostPush (nichts doppelt, keine Inhalte, 429, zwei Läufe, Entzug, Trennen). Nur Attrappen, nur ausgedachte Inhalte.
 *   php tools/tests/ghostsky_mitteilungen_test.php   ·   php tools/ci/my.php tools/tests/ghostsky_mitteilungen_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$root = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/gnskym-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers'); touch(SV_SUPERUSERS_FILE);
ini_set('log_errors', '1'); ini_set('error_log', $tmp . '/php.log');
putenv('GN_SKY_PUBLIC=' . $tmp . '/sky.public');
putenv('NEXUS_PUSH_TEST=1');
putenv('GN_PUSH_ENV=' . $tmp . '/ntfy.env');
file_put_contents($tmp . '/ntfy.env', "PUSH_URL='https://push.site-test.de'\nPUSH_LOCAL='http://127.0.0.1:18141'\nPUSH_ADMIN_TOKEN='tk_" . str_repeat('a', 29) . "'\nPUSH_SEND_TOKEN='tk_" . str_repeat('b', 29) . "'\nPUSH_SITE='https://site-test.de'\n");
$_SERVER['REMOTE_ADDR'] = '203.0.113.79'; $_SERVER['HTTP_HOST'] = 'site-test.de';
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostsky_notify.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/me.php';
$GLOBALS['FAKE_FILE'] = $tmp . '/fake.json';
require __DIR__ . '/lib/atpc_fake.php';
require_once __DIR__ . '/lib/atpc_daten.php';
test_2fa_boot($tmp);

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
$why = function (callable $f): string { try { $f(); return ''; } catch (AtpError $e) { return $e->getMessage() ?: '?'; } };
$set = function (array $cfg = []) { $GLOBALS['FAKE'] = $cfg; $GLOBALS['FAKE_CALLS'] = []; };
$calls = fn(string $needle) => count(array_filter($GLOBALS['FAKE_CALLS'], fn($c) => str_contains($c, $needle)));
$unrate = function () { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); };
set_setting('site_url', 'https://site-test.de');
$db = site_db();
$count = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
$OWN = auth_owner_id() ?: auth_create('gswm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
test_2fa_login($OWN); $me = current_user(true);
$connect = function (bool $write = false, bool $mit = false, array $cfg = []) use ($set, $unrate, $OWN): int {
    $unrate(); $set($cfg);
    atpc_start($OWN, AF_HANDLE, 's', $write, false, $mit);
    $r = atpc_finish($OWN, ['state' => af_state()['par']['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'], 's');
    $set();
    return $r['id'];
};
$id = 0;
$view = function (string $tab = 'all', array $cfg = [], array $in = []) use (&$me, &$id, $set, $unrate) { $unrate(); $set($cfg); atpc_cache_drop($id); return gsw_api($me, 'notifications', $in + ['tab' => $tab]); };
$act = function (string $a, array $in = [], array $cfg = []) use (&$me, &$id, $set, $unrate) { $unrate(); $set($cfg); atpc_cache_drop($id); return gsw_write_api($me, $a, $in + ['konto' => $id]) ?? ['ok' => false]; };
$writes = fn(string $nsid) => array_values(array_filter(af_state()['writes'] ?? [], fn($w) => $w[0] === $nsid));
$wipe = function () { $s = af_state(); unset($s['writes'], $s['seenAt']); af_state($s); };
$html = fn(array $r) => ($r['head'] ?? '') . ($r['items'] ?? '');

// ---------------------------------------------------------------- Umfang: nur auf Wunsch, Bestehendes bleibt
$base = atpc_scope(true);
t(!str_contains($base, 'updateSeen') && !str_contains($base, 'notification.getPreferences') && !str_contains(atpc_scope(), 'listActivitySubscriptions'), 'ohne „Mitteilungen erlauben“ kein neuer Umfang');
$m = atpc_scope(true, false, true);
t(str_starts_with($m, 'atproto ') && !array_diff(explode(' ', $base), explode(' ', $m)) && str_contains($m, 'lxm=app.bsky.notification.updateSeen') && str_contains($m, 'putPreferencesV2')
    && !str_contains(atpc_scope(false, false, true), 'updateSeen') && str_contains(atpc_scope(false, false, true), 'getPreferences&lxm=app.bsky.notification.listActivitySubscriptions'), 'mit: zusätzliche Wörter, alte unverändert; Nur-lesen ohne Schreibaufrufe');
$id = $connect(true);
t(!atpc_mit($OWN, $id) && !array_diff(explode(' ', $m), explode(' ', atpc_metadata()['scope'])), 'Client-Angaben nennen auch die Mitteilungs-Rechte');
$refresh = function () use (&$id, $OWN, $set) {
    $set();
    $stale = crypto_decrypt('atproto_client', (string)atpc_load($OWN, $id)['data'])['access'];
    atpc_refresh($OWN, $id, $stale);
    return atpc_load($OWN, $id)['state'];
};
t($refresh() === 'ok', 'bestehende Verbindung ohne die neuen Rechte erneuert sich weiter');
$set(); t($why(fn() => atpc_xrpc($OWN, $id, 'app.bsky.notification.getPreferences')) !== '' && $why(fn() => atpc_write($OWN, $id, 'app.bsky.notification.updateSeen', ['seenAt' => '2027-01-01T00:00:00Z'])) !== ''
    && $GLOBALS['FAKE_CALLS'] === [], 'ohne Erlaubnis verlässt kein Mitteilungs-Aufruf den Server');
$unrate(); $set(); atpc_start($OWN, AF_HANDLE, 's', true, false, true); $st = af_state()['par']['state']; $set(['token' => ['scope' => $base]]);
$e = null; try { atpc_finish($OWN, ['state' => $st, 'iss' => AF_AS, 'code' => 'CODE-OK'], 's'); } catch (AtpcError $x) { $e = $x; }
t($e && $e->getMessage() === ATPC_NO_MIT && $e->why === 'fine' && atpc_accounts($OWN)[0]['state'] === 'ok' && atpc_mode($OWN, $id)['write'], 'nicht erteilt: Meldung, alte Verbindung bleibt');
$unrate(); $set(['nofine' => true]); $e = null; try { atpc_start($OWN, AF_HANDLE, 's', false, false, true); } catch (AtpcError $x) { $e = $x; }
t($e && $e->getMessage() === ATPC_NO_MIT, 'Server ohne feine Rechte: Mitteilungs-Meldung');

// ---------------------------------------------------------------- Gruppen und Filter
$id = $connect(true);   // die Attrappe führt nur eine Sitzung: der abgelehnte Versuch oben hat deren Token ersetzt
$A = fn(string $c, string $name, array $x = []) => af_actor('did:plc:' . str_repeat($c, 24), $c . $c . '.beispiel.de', $name, $x);
$mine = 'at://' . AF_DID . '/app.bsky.feed.post/p1';
$note = fn(string $reason, array $author, string $time, array $x = []) => $x + ['uri' => 'at://' . $author['did'] . '/app.bsky.feed.' . $reason . '/' . substr(hash('sha256', $reason . $time), 0, 10),
    'author' => $author, 'reason' => $reason, 'record' => [], 'isRead' => false, 'indexedAt' => $time];
$post = fn(string $rkey, array $author, string $text, array $x = []) => af_post($rkey, $author, $text, $x);
$bert = $A('b', 'Bert');
$reply = $post('n1', $bert, 'ANTWORT-TEXT');
$mention = $post('n2', $A('c', 'Cora'), 'ERWAEHNUNG-TEXT');
$quote = $post('n3', $A('d', 'Dora'), 'ZITAT-TEXT', ['embed' => ['$type' => 'app.bsky.embed.record#view', 'record' => ['$type' => 'app.bsky.embed.record#viewRecord', 'uri' => $mine, 'author' => $A('e', 'Egon'), 'value' => ['text' => 'ZITIERT-18'], 'labels' => [af_label('porn')], 'embeds' => []]]]);
$adult = $post('n4', $A('f', 'Finn'), 'ERWACHSEN-TEXT', ['labels' => [af_label('porn')]]);
$minor = $post('n5', $A('g', 'Gert'), 'SCHUTZ-TEXT loli');
$alt = $post('n6', $A('h', 'Hugo'), 'ALT-HARMLOS', ['record' => ['embed' => ['$type' => 'app.bsky.embed.images', 'images' => [['alt' => 'loli ALT-TEXT']]]]]);
$asNote = fn(string $reason, array $p, string $time, array $x = []) => $x + ['uri' => $p['uri'], 'author' => $p['author'], 'reason' => $reason, 'record' => $p['record'], 'labels' => $p['labels'], 'isRead' => false, 'indexedAt' => $time];
$notes = [
    $note('like', $A('j', 'GEHEIM-STUMM', ['viewer' => ['muted' => true]]), '2026-03-01T20:00:00.000Z', ['reasonSubject' => $mine]),   // neueste, aber ausgeblendet
    $note('like', $bert, '2026-03-01T19:00:00.500Z', ['reasonSubject' => $mine]),
    $note('like', $A('c', 'Cora'), '2026-03-01T18:00:00Z', ['reasonSubject' => $mine]),
    $note('like', $A('d', 'Dora'), '2026-03-01T17:00:00Z', ['reasonSubject' => $mine]),
    $note('like', $A('e', 'Egon'), '2026-03-01T16:00:00Z', ['reasonSubject' => $mine]),
    $note('like', $A('f', 'Finn'), '2026-03-01T15:00:00Z', ['reasonSubject' => 'at://' . AF_DID . '/app.bsky.feed.post/p2']),
    $note('follow', $A('k', 'Kim'), '2026-03-01T14:00:00Z'),
    $note('follow', $A('l', 'Lea'), '2026-03-01T13:00:00Z'),
    $note('follow', $A('m', 'LOLI-NAME', ['description' => 'loli']), '2026-03-01T12:30:00Z'),
    $asNote('reply', $reply, '2026-03-01T12:00:00Z'), $asNote('mention', $mention, '2026-03-01T11:00:00Z'), $asNote('quote', $quote, '2026-03-01T10:00:00Z'),
    $asNote('reply', $adult, '2026-03-01T09:00:00Z'), $asNote('reply', $minor, '2026-03-01T08:00:00Z'), $asNote('reply', $alt, '2026-03-01T07:00:00Z'),
    $note('subscribed-post', $bert, '2026-03-01T06:00:00Z', ['uri' => 'at://' . $bert['did'] . '/app.bsky.feed.post/weg']),
];
$data = ['notes' => $notes, 'extra' => [$reply, $mention, $quote, $adult, $minor, $alt]];
$r = $view('all', $data); $h = $html($r);
t($r['ok'] && substr_count($h, 'class="gsw-row gsw-mit') === 7, 'gruppiert: Gefällt mir je Beitrag, Folgen zusammen, Antworten einzeln (' . substr_count($h, 'class="gsw-row gsw-mit') . ')');
t(preg_match('#aa|bb\.beispiel#', $h) && str_contains($h, '<span>und</span> <b>2</b> <span>weitere</span> <span>gefällt dein Beitrag</span>') && str_contains($h, '<span>folgen dir</span>') && str_contains($h, '<span>hat dir geantwortet</span>'), '„A, B und 2 weitere“, Mehrzahl');
t(str_contains($h, 'ANTWORT-TEXT') && str_contains($h, 'ERWAEHNUNG-TEXT') && str_contains($h, 'ZITAT-TEXT') && str_contains($h, 'Grüße 🦊'), 'Beiträge und eigener Bezugsbeitrag sichtbar');
$bad = array_filter(['GEHEIM-STUMM', 'LOLI-NAME', 'SCHUTZ-TEXT', 'ERWACHSEN-TEXT', 'ZITIERT-18', 'ALT-HARMLOS', 'ALT-TEXT', 'Finn</b> <span class="gsw-handle" data-no-i18n>@ff.beispiel.de</span></button> <span>hat dir'], fn($s) => str_contains($h, $s));
t(!$bad, '18+ zu / Schutzfilter / stumm: nichts davon, auch nicht in Gruppen, Zitaten und Alt-Texten ' . implode(',', $bad));
t(str_contains($h, '<b>5</b> <span>Einträge ausgeblendet</span>') || preg_match('#<b>\d</b> <span>(Einträge|Beiträge) ausgeblendet#', $h) === 1, 'Weggelassenes neutral gezählt');
t(!str_contains($h, '<span>hat dir geantwortet</span> <span class="gsw-tag gsw-neu-tag">Neu</span></p><div class="gsw-when"><time datetime="2026-03-01T09'), 'kein Eintrag zum 18+-Beitrag');
t(str_contains($h, 'gsw-neu-tag">Neu</span>') && str_contains($h, 'data-go="notifications" data-tab="mentions"'), 'ungelesen mit Wort „Neu“, Reiter');
t(str_contains($h, 'Mitteilungen erlauben') && str_contains($h, 'name="mit" value="1"'), 'ohne Rechte: Knopf „Mitteilungen erlauben“');
t(($r['seen'] ?? '') === '2026-03-01T19:00:00.500Z', '„gesehen“ = neueste ANGEZEIGTE, nicht die neuere ausgeblendete und nicht „jetzt“');

$r = $view('mentions', $data); $h = $html($r);
t($calls('reasons=mention&reasons=reply&reasons=quote') === 1 && substr_count($h, 'class="gsw-row gsw-mit') === 3 && !str_contains($h, 'folgen dir') && !isset($r['seen']), 'Erwähnungen: nur Antwort, Erwähnung, Zitat; kein „gesehen“');
t($r['next'] === null && ($view('all', $data + ['notes_mehr' => true])['next'] ?? null) === ['act' => 'notifications', 'tab' => 'all', 'cursor' => 'weiter'], 'Nachladen');
t(!isset($view('all', $data, ['cursor' => 'weiter'])['seen']), 'zweite Seite meldet kein „gesehen“');
t(!$view('x')['ok'], 'unbekannter Reiter');

set_setting('gsw_adult_' . $OWN, '1');
require_once $root . '/inc/modules/age18acc.php';
acc18_set_nsfw($me, true);
$h = $html($view('all', $data));
t(str_contains($h, 'ERWACHSEN-TEXT') && str_contains($h, 'ZITIERT-18') && !str_contains($h, 'SCHUTZ-TEXT') && !str_contains($h, 'ALT-HARMLOS') && !str_contains($h, 'LOLI-NAME'), 'Tor offen: 18+ sichtbar, Minderjährigenschutz läuft immer');
set_setting('gsw_adult_' . $OWN, '0');

// ---------------------------------------------------------------- gelesen
$wipe();
$set($data); atpc_cache_drop($id); $unrate();
$b = gsw_api($me, 'badge', []);
t($b['ok'] && $b['count'] === 11 && $b['more'] === false, 'Zahl am Menüpunkt zählt nur Anzeigbares (' . ($b['count'] ?? '?') . ')');
$seen = '2026-03-01T19:00:00.500Z';
$r = $act('seen', ['at' => $seen], $data);
t($r['ok'] && $r['remote'] === false && $calls('updateSeen') === 0 && gsn_row($OWN, $id)['seen_at'] === $seen, 'ohne Mitteilungs-Recht: nur auf unserem Server gemerkt');
$h = $html($view('all', $data));
t(substr_count($h, 'gsw-neu-tag') === 0 && !isset($view('all', $data)['seen']), 'gemerkter Stand hebt nichts mehr hervor');
$set($data); atpc_cache_drop($id); $unrate();
t(gsw_api($me, 'badge', [])['count'] === 0, 'Zahl danach 0');
$act('seen', ['at' => '2025-01-01T00:00:00Z'], $data);
t(gsn_row($OWN, $id)['seen_at'] === $seen, 'der Stand geht nie zurück');
t(!$act('seen', ['at' => 'jetzt'])['ok'] && gsn_row($OWN, $id)['seen_at'] === $seen, 'Unsinn abgelehnt');
$r = $act('seen', ['at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)]);
t($r['ok'] && gsn_ts(gsn_row($OWN, $id)['seen_at']) <= time() && gsn_ts(gsn_row($OWN, $id)['seen_at']) > time() - 60, 'Zukunft wird auf „jetzt“ gekappt');

$id = $connect(false, true);
t(atpc_mit($OWN, $id) && !atpc_mode($OWN, $id)['write'], 'Nur lesen mit Mitteilungs-Rechten');
$db->exec("UPDATE atpc_notify SET seen_at = ''"); $wipe();
$r = $view('all', $data);
t(str_contains($html($r), 'Nur lesen') && !str_contains($html($r), 'Mitteilungen erlauben'), 'Hinweis „Nur lesen“');
$r = $act('seen', ['at' => $seen]);
t($r['ok'] && !$r['remote'] && $calls('updateSeen') === 0, '„Nur lesen“: kein updateSeen');

$id = $connect(true, true);
$db->exec("UPDATE atpc_notify SET seen_at = ''"); $wipe();
$r = $view('all', $data); t(($r['seen'] ?? '') === $seen, 'mit Schreibrecht: gleicher Zeitpunkt');
$r = $act('seen', ['at' => $r['seen']]);
$w = $writes('app.bsky.notification.updateSeen');
t($r['ok'] && $r['remote'] && count($w) === 1 && $w[0][1] === ['seenAt' => '2026-03-01T19:00:00.501Z'], 'updateSeen: eine Millisekunde nach der neuesten angezeigten');
$r = $view('all', $data);
t(!isset($r['seen']) && !str_contains($html($r), 'gsw-neu-tag'), 'App-Ansicht liest streng: danach gelesen, erneutes Öffnen meldet nichts mehr');
$wipe();
t(!$act('seen', ['at' => $seen, 'konto' => $id + 99])['ok'] && $act('seen', ['at' => $seen, 'konto' => $id + 99])['why'] === 'konto' && $writes('app.bsky.notification.updateSeen') === [], 'falsche Konto-Nummer: nichts');
set_setting('nsfw_panic', '1'); set_setting('maintenance', '1');
if (gsw_write_blocked()) { $r = $act('seen', ['at' => $seen]); t($r['ok'] && !$r['remote'] && $calls('updateSeen') === 0, 'Schreibsperre: nur lokal'); }
set_setting('nsfw_panic', '0'); set_setting('maintenance', '0');
t($refresh() === 'ok' && atpc_mit($OWN, $id), 'Erneuern behält die Mitteilungs-Rechte');
t(atpc_mit_of($OWN, '@' . AF_HANDLE), 'beim neuen Anmelden bleibt die Erlaubnis erhalten');

// ---------------------------------------------------------------- Bluesky-Einstellungen
$r = $view('settings'); $h = $html($r);
t($r['ok'] && str_contains($h, 'data-k="like" data-f="list" data-orig="1"') && str_contains($h, 'data-k="subscribedPost" data-f="push" data-orig="0"') && !str_contains($h, 'data-k="chat"') && !str_contains($h, 'data-k="verified" data-f="include"'), 'Einstellungen gelesen (ohne veraltetes Chat-Feld)');
$wipe();
$r = $act('notify_prefs', ['changes' => json_encode(['like' => ['push' => false], 'reply' => ['include' => 'follows']])]);
$w = $writes('app.bsky.notification.putPreferencesV2');
t($r['ok'] && $r['saved'] === 2 && count($w) === 1 && array_keys($w[0][1]) === ['like', 'reply'] && $w[0][1]['like'] === ['push' => false, 'include' => 'all', 'list' => true] && $w[0][1]['reply']['include'] === 'follows' && $w[0][1]['reply']['push'] === true, 'nur Geändertes, je Art mit dem frischen Rest');
$wipe();
t($act('notify_prefs', ['changes' => '{}'])['saved'] === 0 && !$act('notify_prefs', ['changes' => '{"chat":{"push":false}}'])['ok'] && !$act('notify_prefs', ['changes' => '{"like":{"include":"nobody"}}'])['ok']
    && !$act('notify_prefs', ['changes' => '{"verified":{"include":"all"}}'])['ok'] && !$act('notify_prefs', ['changes' => '{"like":{"push":"ja"}}'])['ok'] && !$act('notify_prefs', ['changes' => '{"like":{"push":true}}', 'konto' => 0])['ok']
    && $writes('app.bsky.notification.putPreferencesV2') === [], 'nichts geändert bzw. erfundene Angaben oder falsches Konto: kein Schreiben');

// ---------------------------------------------------------------- Glocke und Abos
$profile = function (array $extra) use (&$id, $OWN, $me, $set, $unrate) {
    $unrate(); $set(); atpc_cache_drop($id);
    return gsn_bell_html(gsw_ctx($me, $id), ['did' => AF_DID2] + $extra);
};
t(str_contains($profile(['viewer' => ['following' => 'at://x']]), 'data-bell') && !str_contains($profile([]), 'data-bell') && !str_contains($profile(['viewer' => ['following' => 'at://x'], 'associated' => ['activitySubscription' => ['allowSubscriptions' => 'none']]]), 'data-bell')
    && !str_contains($profile(['viewer' => ['following' => 'at://x'], 'associated' => ['activitySubscription' => ['allowSubscriptions' => 'mutuals']]]), 'data-bell')
    && str_contains($profile(['viewer' => ['activitySubscription' => ['post' => true, 'reply' => false]]]), 'name="post" value="1" checked'), 'Glocke nur, wenn erlaubt; bestehendes Abo bleibt änderbar');
$unrate(); $set(); atpc_cache_drop($id);
$p = gsw_api($me, 'profile', ['actor' => AF_DID2]);
t(str_contains($p['head'], 'class="gsw-bell"') && !str_contains(gsw_api($me, 'profile', ['actor' => AF_DID])['head'] ?? '', 'gsw-bell'), 'Glocke im fremden, nicht im eigenen Profil');
$wipe();
$r = $act('bell', ['actor' => AF_DID2, 'post' => '', 'reply' => '1']);
$w = $writes('app.bsky.notification.putActivitySubscription');
t($r['ok'] && $w[0][1] === ['subject' => AF_DID2, 'activitySubscription' => ['post' => true, 'reply' => true]], 'Antworten abonnieren schließt Beiträge ein');
$act('bell', ['actor' => AF_DID2, 'post' => '', 'reply' => '']);
$w = $writes('app.bsky.notification.putActivitySubscription');
t($w[1][1]['activitySubscription'] === ['post' => false, 'reply' => false], 'abbestellen');
t(!$act('bell', ['actor' => AF_DID, 'post' => '1'])['ok'] && !$act('bell', ['actor' => 'x', 'post' => '1'])['ok'] && !$act('bell', ['actor' => AF_DID2, 'post' => '1', 'konto' => 0])['ok']
    && count($writes('app.bsky.notification.putActivitySubscription')) === 2, 'sich selbst, erfundene Kennung, falsches Konto: nein');
$r = $view('subs'); t($r['ok'] && str_contains($html($r), 'Beiträge und Antworten') && str_contains($html($r), 'gsw-unsub'), 'Übersicht der Abos');
$id = $connect(true);   // atpc_start ohne „mit“ (Test): Rechte weg
t(!atpc_mit($OWN, $id) && str_contains($html($view('subs')), 'Mitteilungen erlauben') && $calls('listActivitySubscriptions') === 0 && !$act('bell', ['actor' => AF_DID2, 'post' => '1'])['ok']
    && !$act('notify_prefs', ['changes' => '{"like":{"push":false}}'])['ok'] && str_contains($html($view('settings')), 'Mitteilungen erlauben'), 'ohne Rechte: erklärt statt Fehler, nichts geschrieben');
$id = $connect(false);
t(!$act('bell', ['actor' => AF_DID2, 'post' => '1'])['ok'] && $profile(['viewer' => ['following' => 'at://x']]) === '', '„Nur lesen“: keine Glocke');

// ---------------------------------------------------------------- GhostPush
$NTFY = ['sent' => []]; $WEB = [];
$wipe();
$GLOBALS['__gp_http'] = function (string $method, string $url, array $headers, string $body) use (&$NTFY): array {
    if ((string)parse_url($url, PHP_URL_PATH) === '/' && $method === 'POST') $NTFY['sent'][] = json_decode($body, true);
    return [200, '{}'];
};
$GLOBALS['__gp_webpush'] = function (int $uid, array $payload) use (&$WEB): int { $WEB[] = $payload; return 1; };
$p256 = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']))['ec'];
webpush_save($OWN, ['endpoint' => 'http://127.0.0.1:9/gsn', 'keys' => ['p256dh' => wp_b64u("\4" . str_pad($p256['x'], 32, "\0", STR_PAD_LEFT) . str_pad($p256['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => wp_b64u(random_bytes(16))]], 'PC', 'gp');
gpush_device_add($OWN, 'Handy');
date_default_timezone_set('Europe/Berlin');
$T = strtotime('2027-05-10 12:00:00 Europe/Berlin');
$clock = function (int $add) use (&$T) { $T += $add; $GLOBALS['__atpc_now'] = $GLOBALS['__gp_now'] = $T; };
$clock(0);
$db->exec('UPDATE atpc_session SET pause_until = 0');
$id = $connect(false);   // Zugriffs-Token zur Test-Uhr
$iso = fn(int $ts) => gmdate('Y-m-d\TH:i:s.000\Z', $ts);
$pn = fn(string $reason, int $ts, string $k, array $x = []) => $x + ['uri' => 'at://' . AF_DID2 . '/app.bsky.feed.post/' . $k, 'author' => $A('b', 'NAME-GEHEIM'), 'reason' => $reason,
    'record' => ['text' => 'INHALT-GEHEIM ' . $k], 'isRead' => false, 'indexedAt' => $iso($ts)];
$run = function (array $notes, array $cfg = []) use ($set, $unrate, &$NTFY, &$WEB) { $unrate(); $set($cfg + ['notes' => $notes]); $NTFY['sent'] = []; $WEB = []; return gsn_push_run(); };
$row = function () use ($OWN, &$id) { return gsn_row($OWN, $id); };
$text = function () use (&$NTFY, &$WEB) { return [$NTFY['sent'][0]['message'] ?? '', $WEB[0]['body'] ?? '']; };

t($run([$pn('reply', $T - 100, 'alt1')]) === 0 && $calls('listNotifications') === 0, 'Standard aus: kein Abruf');
t(!gsn_push_may($OWN), 'ohne Einschalten darf nichts gemeldet werden');
$r = $act('push_prefs', ['push' => '1', 'arts' => 'r,m,q,a']);
t($r['ok'] && (int)$row()['push'] === 1 && (int)$row()['since'] === $T && gsn_arts('') === ['r', 'm', 'q', 'a'], 'eingeschaltet (auch „Nur lesen“); Vorgabe: Antworten, Erwähnungen, Zitate, Abos');
t(!$act('push_prefs', ['push' => '1', 'arts' => 'r', 'konto' => 0])['ok'] && !$act('push_prefs', ['push' => '1', 'arts' => ''])['ok'], 'falsches Konto bzw. keine Art: nein');
t(str_contains($html($view('settings')), 'data-pushpref'), 'Schalter in den Einstellungen');
$old = [$pn('reply', $T - 100, 'alt1'), $pn('mention', $T - 50, 'alt2')];
$run($old);
t($NTFY['sent'] === [] && $WEB === [] && $calls('listNotifications') >= 1, 'erstes Einschalten: Altes wird nicht nachgemeldet');
$clock(301);
$new = [$pn('reply', $T - 30, 'n1'), $pn('reply', $T - 29, 'n2'), $pn('mention', $T - 28, 'n3'), $pn('like', $T - 27, 'n4'), $pn('follow', $T - 26, 'n5'),
    $pn('reply', $T - 25, 'n6', ['isRead' => true]), $pn('reply', $T - 24, 'n7', ['record' => ['text' => 'loli']]), $pn('reply', $T - 23, 'n8', ['labels' => [af_label('porn')]]),
    $pn('quote', $T - 22, 'n9', ['author' => $A('j', 'Stumm', ['viewer' => ['muted' => true]])]), $pn('subscribed-post', $T - 21, 'n10')];
$run(array_merge($new, $old));
[$a, $b] = $text();
t($a === 'GhostSky: 2 Antworten, 1 Erwähnung, 1 abonnierter Beitrag.' && $b === $a && count($NTFY['sent']) === 1 && count($WEB) === 1, 'eine Meldung mit Art und Anzahl (' . $a . ')');
$all = json_encode([$NTFY['sent'], $WEB]);
$texte = json_encode(array_merge(array_column($NTFY['sent'], 'message'), array_column($NTFY['sent'], 'title'), array_column($WEB, 'body'), array_column($WEB, 'title')));   // Thema ist Zufall
t(!str_contains($all, 'GEHEIM') && !str_contains($all, 'beispiel') && !str_contains($all, 'loli') && !preg_match('/18|nsfw|adult/i', $texte) && $NTFY['sent'][0]['click'] === 'https://site-test.de/ghostsky.php#mitteilungen' && $WEB[0]['url'] === 'ghostsky.php#mitteilungen', 'keine Namen, Texte, Handles; Klick führt zu den Mitteilungen');
$dump = json_encode($db->query('SELECT * FROM atpc_notify')->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dump, 'GEHEIM') && !str_contains($dump, 'at://'), 'gespeichert nur Prüfsummen und Zeiten');
$clock(301); $run(array_merge($new, $old));
t($NTFY['sent'] === [] && $WEB === [], 'dieselbe Mitteilung nie zweimal');
$clock(100); t($run($new) === 0 && $calls('listNotifications') === 0, 'höchstens alle 5 Minuten je Verbindung');

// Abstand/Drossel: nichts geht verloren
$clock(201);
$db->prepare("INSERT INTO gp_throttle (user_id, k, last, n) VALUES (?, 'm|sky_neu', ?, 0) ON CONFLICT(user_id, k) DO UPDATE SET last = excluded.last")->execute([$OWN, $T]);
$x = [$pn('reply', $T - 5, 'd1')];
$run($x); t($NTFY['sent'] === [], 'gebremst');
$clock(301); $run($x);
t($text()[0] === 'GhostSky: 1 Antwort.', 'beim nächsten Lauf doch gemeldet');
// Tagesgrenze
$clock(301);
$db->prepare("INSERT INTO gp_throttle (user_id, k, last, n) VALUES (?, 'tagsky', ?, 30) ON CONFLICT(user_id, k) DO UPDATE SET last = excluded.last, n = excluded.n")->execute([$OWN, (int)date('Ymd', $T)]);
$run([$pn('reply', $T - 5, 'g1')]);
t($NTFY['sent'] === [] && !$count("SELECT COUNT(*) FROM gp_throttle WHERE k = 'tagm'"), 'Tagesgrenze, eigener Zähler (Postfach bleibt unberührt)');
$db->exec("DELETE FROM gp_throttle WHERE k = 'tagsky'");
gpush_cleanup();
$clock(301); $run([$pn('reply', $T - 305, 'g1')]);
// Ruhezeit: wartet, zählt zusammen
set_setting('gp_prefs_' . $OWN, json_encode(['quiet_from' => '00:00', 'quiet_to' => '23:59']));
$clock(301); $run([$pn('reply', $T - 5, 'q1')]);
$clock(301); $run([$pn('reply', $T - 5, 'q2'), $pn('mention', $T - 4, 'q3')]);
t($NTFY['sent'] === [] && $WEB === [] && $count("SELECT COUNT(*) FROM gp_web WHERE art = 'sky_neu'") === 1 && $db->query("SELECT ref FROM gp_web WHERE art = 'sky_neu'")->fetchColumn() === 'r2m1', 'Ruhezeit: eine wartende Meldung mit Summe');
$T = strtotime('2027-05-10 23:59:30 Europe/Berlin'); $clock(0);
gpush_flush(100);
t(($NTFY['sent'][0]['message'] ?? '') === 'GhostSky: 2 Antworten, 1 Erwähnung.' && count($WEB) === 1, 'nach der Ruhezeit zugestellt');
set_setting('gp_prefs_' . $OWN, '');
$T = strtotime('2027-05-11 12:00:00 Europe/Berlin'); $clock(0);

// 429 und Fehler: wachsende Pause
$id = $connect(false); $db->exec('UPDATE atpc_session SET pause_until = 0');
$run([], ['rate' => true]);
$a = (int)$row()['next_at'] - $T; $f1 = (int)$row()['fails'];
$clock($a + 1); $db->exec('UPDATE atpc_session SET pause_until = 0');
$run([], ['rate' => true]);
$b = (int)$row()['next_at'] - $T;
t($f1 === 1 && (int)$row()['fails'] === 2 && $a >= 600 && $b >= 2 * $a, "429: Pause wächst ($a s → $b s)");
$clock(100); t($run([], ['rate' => true]) === 0 && $calls('listNotifications') === 0, 'in der Pause kein Abruf');
for ($i = 0; $i < 12; $i++) { $clock(GSN_PUSH_BACKOFF + 1); $db->exec('UPDATE atpc_session SET pause_until = 0'); $run([], ['http' => [AF_PDS . '/xrpc/app.bsky.notification.listNotifications' => af_json([], 500)]]); }
t((int)$row()['next_at'] - $T <= GSN_PUSH_BACKOFF, 'Pause hat eine Obergrenze');
$clock(GSN_PUSH_BACKOFF + 1); $db->exec('UPDATE atpc_session SET pause_until = 0');
$run([]); t((int)$row()['fails'] === 0, 'Erfolg setzt zurück');

// zwei Läufe zugleich
$clock(301);
$lock = fopen(data_path('cache/ghostsky-push.lock'), 'c'); flock($lock, LOCK_EX);
t($run([$pn('reply', $T - 5, 'z1')]) === 0 && $calls('listNotifications') === 0, 'läuft schon: kein zweiter Lauf');
flock($lock, LOCK_UN); fclose($lock);
$inner = null;
$GLOBALS['__af_any'] = function (string $url) use (&$inner) { if (str_contains($url, 'listNotifications') && $inner === null) $inner = gsn_push_run(); };
$run([$pn('reply', $T - 5, 'z1')]);
unset($GLOBALS['__af_any']);
t($inner === 0 && count($NTFY['sent']) === 1, 'Lauf im Lauf: abgewiesen, eine Meldung');

// Erneuerung läuft über den Kern: abgelaufener Zugriffs-Token, kein doppelt benutzter Erneuerungs-Token
$clock(5000); $before = (int)af_state()['refreshes'];
$run([$pn('reply', $T - 5, 'e1')]);
t((int)af_state()['refreshes'] === $before + 1 && empty(af_state()['reuse']) && count($NTFY['sent']) === 1, 'Hintergrund erneuert genau einmal');

// wie cron.php: eigener Prozess, der nur den Aufgabenplaner lädt – alles Nötige muss der Weg selbst nachladen
$clock(301); $unrate();
$set(['notes' => [$pn('reply', $T - 5, 'cron1')]]); $st = af_state(); $st['cfg']['notes'] = $GLOBALS['FAKE']['notes']; af_state($st);
$child = $tmp . '/cron.php';
file_put_contents($child, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); '
    . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '') . 'require ' . var_export($root . '/inc/core/tasks.php', true) . '; '
    . '$GLOBALS["__atpc_now"] = $GLOBALS["__gp_now"] = ' . $T . '; $GLOBALS["__gp_http"] = fn() => [200, "{}"]; $GLOBALS["__gp_webpush"] = function ($u, $p) { echo "MELDUNG " . $p["body"] . "\n"; return 1; }; '
    . '$GLOBALS["FAKE_FILE"] = ' . var_export($GLOBALS['FAKE_FILE'], true) . '; require ' . var_export($root . '/tools/tests/lib/atpc_fake.php', true) . '; echo task_run("ghostpush");');
$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($child) . ' 2>&1');
t(str_contains($out, 'MELDUNG GhostSky: 1 Antwort.') && !preg_match('/Warning|Fatal|Error/', $out), 'Aufgabenplaner allein: abgefragt und gemeldet');
$st = af_state(); unset($st['cfg']['notes']); af_state($st);

// Recht entzogen, Push aus, abgelaufen, getrennt, Konto gelöscht
$clock(301);
$totp = $db->query("SELECT totp_secret FROM users WHERE id = $OWN")->fetchColumn();
$db->exec("UPDATE users SET totp_secret = '' WHERE id = $OWN");
t($run([$pn('reply', $T - 5, 'w1')]) === 0 && $NTFY['sent'] === [] && $calls('listNotifications') === 0 && !gsn_push_may($OWN), 'kein Zugang (ohne 2FA): weder Abruf noch Meldung');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$totp, $OWN]);
$clock(3601); $run([$pn('reply', $T - 3700, 'w1')]);
t($NTFY['sent'] === [], 'danach nichts Liegengebliebenes');
$wait = function () use ($db, $OWN, $T) { $db->prepare("INSERT INTO gp_web (user_id, sub_id, art, ref, created, not_before, state) SELECT ?, id, 'sky_neu', 'r1', ?, ?, 'neu' FROM push_subs WHERE user_id = ?")->execute([$OWN, $T, $T, $OWN]); };
$db->exec("UPDATE atpc_session SET state = 'abgelaufen'");
$WEB = []; $wait(); gpush_flush(100);
t($WEB === [] && !$count("SELECT COUNT(*) FROM gp_web WHERE art = 'sky_neu'"), 'wartende Meldung wird ohne gültige Verbindung verworfen');
$db->exec("UPDATE atpc_session SET state = 'ok'");
$wait(); $act('push_prefs', ['push' => '', 'arts' => 'r']);
t((int)$row()['push'] === 0 && !$count("SELECT COUNT(*) FROM gp_web WHERE art = 'sky_neu'") && $run([$pn('reply', $T - 5, 'w2')]) === 0, 'ausgeschaltet: wartende Meldung weg, kein Abruf');
$act('push_prefs', ['push' => '1', 'arts' => 'l,f']);
$clock(5); $run([$pn('like', $T - 1, 'l1'), $pn('follow', $T - 1, 'f1'), $pn('reply', $T - 1, 'r1')]);
t($text()[0] === 'GhostSky: 1 „Gefällt mir“, 1 neuer Follower.', 'nur die gewählten Arten');
$e = gsw_export($OWN);
t($e[0]['mitteilungen']['ghostpush'] === true && $e[0]['mitteilungen']['arten'] === ['Gefällt mir', 'Neue Follower'], 'Datenexport: Wahl und Gelesen-Stand');
t(str_contains(gsw_datenschutz()[2], 'höchstens alle 5 Minuten'), 'Datenschutz nennt den Hintergrund-Abruf');
$wait(); atpc_disconnect($OWN, $id);
$WEB = []; gpush_flush(100);
t(!$count('SELECT COUNT(*) FROM atpc_notify') && $WEB === [] && $run([$pn('reply', $T - 1, 'x1')]) === 0, 'getrennt: Merker gelöscht, nichts mehr');
$id = $connect(false); $act('push_prefs', ['push' => '1', 'arts' => 'r']);
atpc_delete_user($OWN);
t(!$count('SELECT COUNT(*) FROM atpc_notify') && !$count('SELECT COUNT(*) FROM atpc_session'), 'Kontolöschung räumt die Merker');

// ================================================================ Nachbesserungen nach der Prüfung
$wipe(); $db->exec('DELETE FROM gp_throttle'); $clock(301);
$id = $connect(true, true);
// ---- lange Adressen: 30 Antworten in echter Länge
$viele = []; $extra = [];
for ($k = 0; $k < 30; $k++) { $p = $post(sprintf('3lzabcde%05d', $k), $bert, sprintf('LANG-%02d', $k)); $extra[] = $p; $viele[] = $asNote('reply', $p, sprintf('2026-03-01T10:%02d:00Z', 59 - $k)); }
t(strlen($extra[0]['uri']) === 70 && strlen(AF_DID2) === 32, 'Kennungen in echter Länge');
$lang = ['notes' => $viele, 'extra' => $extra];
$r = $view('all', $lang); $h = $html($r);
$urls = array_filter($GLOBALS['FAKE_CALLS'], fn($c) => str_contains($c, 'getPosts'));
t($r['ok'] && substr_count($h, 'LANG-') === 30 && count($urls) >= 2 && max(array_map('strlen', $urls)) <= 2000, '30 Antworten: Abrufe nach Länge geteilt, alles da (' . count($urls) . ' Abrufe)');
$r = $view('all', $lang + ['fail_uri' => $extra[29]['uri']]); $h = $html($r);
t($r['ok'] && str_contains($h, 'LANG-00') && !str_contains($h, 'LANG-29') && str_contains($h, 'nicht abrufbar') && substr_count($h, 'gsw-mit-wer') === 30, 'ein Stück fällt aus: der Rest wird gezeigt');
$r = $view('all', $lang + ['http' => [AF_PDS . '/xrpc/app.bsky.feed.getPosts' => af_json([], 500)]]);
t($r['ok'] && substr_count($html($r), 'gsw-mit-wer') === 30 && str_contains($html($r), 'nicht abrufbar'), 'alle Beitrags-Abrufe fallen aus: Mitteilungen bleiben');
$lang10 = array_fill(0, 10, 'at://' . AF_DID2 . '/app.bsky.feed.generator/' . str_repeat('x', 400));
t(count(atpc_chunks('feeds', $lang10)) > 1 && !array_filter(atpc_chunks('feeds', $lang10), fn($c) => strlen(atpc_query(['feeds' => $c])) > ATPC_MAX_QUERY + 1)
    && count(atpc_chunks('uris', array_fill(0, 60, 'a'))) === 3, 'gemeinsame Teilung nach Länge und Anzahl (auch angeheftete Feeds)');

// ---- Grenzen
$gross = [];
for ($k = 0; $k < 200; $k++) $gross[] = $note('follow', ['did' => 'did:plc:' . str_pad((string)$k, 24, 'z'), 'handle' => "f$k.beispiel.de", 'displayName' => "F$k", 'labels' => [], 'viewer' => []], sprintf('2026-03-01T09:%02d:%02dZ', 59 - intdiv($k, 60), 59 - $k % 60));
$db->exec("UPDATE atpc_notify SET seen_at = ''");
$r = $view('all', ['notes' => $gross]);
t(str_contains($html($r), '<b>28</b> <span>weitere</span>'), 'Ansicht kürzt auf 30 Mitteilungen');
$unrate(); $set(['notes' => $gross]); atpc_cache_drop($id);
t(gsw_api($me, 'badge', [])['count'] === 30, 'Zahl am Menüpunkt höchstens 30');
$riesig = ['http' => [AF_PDS . '/xrpc/app.bsky.notification.listNotifications' => af_json(['notifications' => [['record' => ['text' => str_repeat('x', 2100000)]]]])]];
$r = $view('all', $riesig);
t(!$r['ok'], 'übergroße Antwort wird abgelehnt');

// ---- Zukunfts-Zeitstempel in der Anzeige
$wipe(); $db->exec("UPDATE atpc_notify SET seen_at = ''");
$kommend = ['notes' => [$note('follow', $bert, gmdate('Y-m-d\TH:i:s\Z', $T + 900000))]];
$r = $view('all', $kommend);
t(isset($r['seen']) && gsn_ts($r['seen']) <= $T && str_contains($html($r), 'gsw-neu-tag'), 'Zukunft: beim ersten Ansehen neu, gemeldet wird „jetzt“');
$act('seen', ['at' => $r['seen']], $kommend);
$r = $view('all', $kommend);
$unrate(); $set($kommend); atpc_cache_drop($id);
t(!isset($r['seen']) && !str_contains($html($r), 'gsw-neu-tag') && gsw_api($me, 'badge', [])['count'] === 0 && count($writes('app.bsky.notification.updateSeen')) === 1, '… danach gelesen, kein zweites updateSeen');
$wipe(); $db->exec("UPDATE atpc_notify SET seen_at = ''");

// ---- Anzeige-Prüfungen
$eigen = fn(string $text, array $x = []) => af_post('own1', af_actor(AF_DID, AF_HANDLE, 'Alice'), $text, $x);
$bezug = function (array $own) use ($view, $note, $bert, $html) { return $html($view('all', ['notes' => [$note('like', $bert, '2026-03-01T08:00:00Z', ['reasonSubject' => $own['uri']])], 'extra' => [$own]])); };
t(!str_contains($bezug($eigen('EIGEN-18', ['labels' => [af_label('porn')]])), 'EIGEN-18'), 'Bezugsbeitrag: 18+ bei geschlossenem Tor weg');
t(!str_contains($bezug($eigen('EIGEN loli')), 'EIGEN'), 'Bezugsbeitrag: Schutzfilter');
$h = $bezug($eigen('<script>alert("bezug")</script>'));
t(str_contains($h, '&lt;script&gt;alert') && !str_contains($h, '<script>alert'), 'Bezugstext entwertet');
$mira = $A('q', 'Mira', ['description' => 'loli']);
$h = $html($view('all', ['notes' => [$note('follow', $mira, '2026-03-01T08:00:00Z')]]));
t(!str_contains($h, 'Mira') && str_contains($h, 'ausgeblendet'), 'Profiltext wird geprüft (Name harmlos)');
foreach (['18+' => $A('r', 'ADULT-NAME', ['labels' => [af_label('porn')]]), 'Schutz' => $A('s', 'Nora', ['description' => 'loli'])] as $k => $a) {
    $wipe();
    $r = $act('bell', ['actor' => $a['did'], 'post' => '1'], ['http' => [AF_PDS . '/xrpc/app.bsky.actor.getProfile' => af_json($a)]]);
    t(!$r['ok'] && $writes('app.bsky.notification.putActivitySubscription') === [], "Glocke ($k): nicht abonnierbar");
    $r = $view('subs', ['http' => [AF_PDS . '/xrpc/app.bsky.notification.listActivitySubscriptions' => af_json(['subscriptions' => [$a + ['viewer' => ['activitySubscription' => ['post' => true]]]]])]]);
    t($r['ok'] && !str_contains($html($r), $a['displayName']) && !str_contains($html($r), $a['handle']), "Abo-Übersicht ($k): ausgeblendet");
}
$wipe(); set_setting('maintenance', '1'); $unrate(); $set(); atpc_cache_drop($id);
$e = ''; try { gsn_prefs_save(gsw_ctx($me, $id), ['changes' => '{"like":{"push":false}}']); } catch (AtpcError $x) { $e = $x->getMessage(); }
t($e !== '' && $writes('app.bsky.notification.putPreferencesV2') === [], 'Einstellungen prüfen die Schreibsperre selbst');
set_setting('maintenance', '0');

// ---- Zugang im Hintergrund
$O2 = auth_create('gswm2' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Zweite Admin'); test_2fa_account($O2);
t(gsw_may_bg($OWN) && !gsw_may_bg($O2), 'Hintergrund: nur die Besitzerin, auch nicht eine Admin mit 2FA');
$db->exec("UPDATE users SET active = 0 WHERE id = $OWN"); t(!gsw_may_bg($OWN), 'Hintergrund: Konto gesperrt → nichts'); $db->exec("UPDATE users SET active = 1 WHERE id = $OWN");
$wipe(); $db->exec('DELETE FROM gp_queue');
$db->prepare("INSERT INTO gp_queue (device_id, art, ref, created, not_before, tries, state) SELECT id, 'sky_neu', 'r1', ?, ?, 0, 'neu' FROM gp_devices WHERE user_id = ?")->execute([$T, $T, $OWN]);
$NTFY['sent'] = []; gpush_flush(100);
t($count("SELECT COUNT(*) FROM gp_devices WHERE user_id = $OWN") === 1 && $NTFY['sent'] === [] && !$count("SELECT COUNT(*) FROM gp_queue WHERE art = 'sky_neu'"), 'auch der ntfy-Weg prüft vor dem Senden (Push aus)');

// ---- Push: Zukunft, Merker, Gelesen-Stand, Pause
$act('push_prefs', ['push' => '1', 'arts' => 'r']); $db->exec('DELETE FROM gp_throttle');
$zukunft = $pn('reply', $T + 900000, 'zukunft'); $sum = 0;
for ($i = 0; $i < 9; $i++) {
    $clock(301); $batch = [$zukunft]; for ($k = 0; $k < 49; $k++) $batch[] = $pn('like', $T - 5, "z$i-$k");
    $run($batch); if ($text()[0] !== '') $sum++;
}
t($sum === 1, "Zukunfts-Mitteilung nur einmal gemeldet, auch nach über 300 neuen ($sum)");
$r = gsn_push_count([$pn('reply', $T, 'alt')], ['done' => json_encode(array_merge([substr(hash('sha256', $pn('reply', $T, 'alt')['uri'] . '|reply'), 0, 16)], array_map(fn($i) => "k$i", range(1, 299)))), 'since' => 0, 'arts' => 'r', 'seen_at' => '']);
t($r[0] === [] && count($r[1]) === GSN_PUSH_MEMORY && in_array(substr(hash('sha256', $pn('reply', $T, 'alt')['uri'] . '|reply'), 0, 16), $r[1], true), 'was noch in der Liste steht, bleibt gemerkt');
$act('seen', ['at' => gmdate('Y-m-d\TH:i:s\Z', $T + 300)]); $clock(301); $run([$pn('reply', $T - 100, 'nachher')]);
t($text()[0] === 'GhostSky: 1 Antwort.', 'kein 5-Minuten-Loch nach einem Zukunfts-Stand');
// schon einmal angesehen, dann eine neue Antwort mit über 60 s Vorlauf (Uhr des Absenders geht vor): genau eine Meldung
$act('seen', ['at' => gmdate('Y-m-d\TH:i:s\Z', $T)]); $db->exec('DELETE FROM gp_throttle'); $vorlauf = $pn('reply', $T + 600, 'vorlauf'); $sum = 0;
for ($i = 0; $i < 4; $i++) { $clock(301); $run([$vorlauf]); if ($text()[0] !== '') $sum++; }
t($sum === 1, "Antwort mit Vorlauf nach dem Ansehen: genau eine Push-Meldung ($sum)");
$clock(301); $db->prepare('UPDATE atpc_notify SET seen_at = ?')->execute([$iso($T)]);
$run([$pn('reply', $T - 10, 'gesehen1')]);
t($NTFY['sent'] === [] && $WEB === [], 'schon Gesehenes (eigener Stand) wird nicht gemeldet');
$clock(301); $run(array_map(fn($k) => $pn('reply', $T - 1, "viel$k"), range(1, 120)));
t($text()[0] === 'GhostSky: 50 Antworten.', 'Push zählt höchstens 50 (' . $text()[0] . ')');
$clock(301); $run($gross, $riesig);
t((int)$row()['fails'] === 1, 'übergroße Antwort: Fehler mit Pause');
$clock(GSN_PUSH_BACKOFF + 1); $db->exec('UPDATE atpc_session SET pause_until = 0');
$run([], ['http' => [AF_PDS . '/xrpc/app.bsky.notification.listNotifications' => af_json(['error' => 'RateLimitExceeded'], 429, ['retry-after' => '3000'])]]);
t((int)$row()['next_at'] >= $T + 3000, 'die Bremse des Servers (pause_until) wird abgewartet');
$id = $connect(false, true);
t((int)$row()['next_at'] === 0 && (int)$row()['fails'] === 0 && (int)atpc_load($OWN, $id)['pause_until'] === 0, 'neu verbinden setzt Pause und nächsten Abruf zurück');

// ---- Not-Aus und Wartung
foreach (['maintenance', 'discord_nsfw_off'] as $schalter) {
    $db->exec('DELETE FROM gp_throttle'); $db->exec('DELETE FROM gp_web'); $db->exec('UPDATE atpc_session SET pause_until = 0');
    $clock(301); $run([]);
    set_setting($schalter, '1');
    $db->prepare("INSERT INTO gp_web (user_id, sub_id, art, ref, created, not_before, state) SELECT ?, id, 'sky_neu', 'r7', ?, ?, 'neu' FROM push_subs WHERE user_id = ?")->execute([$OWN, $T, $T, $OWN]);
    // andere Arten warten ebenfalls – sie dürfen beim Verwerfen nie mit verschwinden
    foreach (['post_neu', 'dienst_aus', 'sky_neu'] as $a) {
        $db->prepare("INSERT INTO gp_web (user_id, sub_id, art, ref, created, not_before, state) SELECT ?, id, ?, 'x', ?, ?, 'neu' FROM push_subs WHERE user_id = ?")->execute([$OWN, $a, $T, $T + 90000, $OWN]);
        $db->prepare("INSERT INTO gp_queue (device_id, art, ref, created, not_before, tries, state) SELECT id, ?, 'x', ?, ?, 0, 'neu' FROM gp_devices WHERE user_id = ?")->execute([$a, $T, $T + 90000, $OWN]);
    }
    $während = [];
    for ($i = 1; $i <= 3; $i++) { $clock(301); $während[] = $pn('reply', $T, "$schalter$i"); $x = $run($während); }
    t($x === 0 && $calls('listNotifications') === 0 && !gsn_push_may($OWN) && $NTFY['sent'] === [] && $WEB === [], "$schalter: weder Abruf noch Meldung");
    foreach (['gp_web', 'gp_queue'] as $tab) {
        $rest = $db->query("SELECT DISTINCT art FROM $tab WHERE ref = 'x' ORDER BY art")->fetchAll(PDO::FETCH_COLUMN);
        t($rest === ['dienst_aus', 'post_neu'], "$schalter: in $tab geht nur GhostSky weg (" . implode(',', $rest) . ')');
        $db->exec("DELETE FROM $tab WHERE ref = 'x'");
    }
    set_setting($schalter, '0'); $clock(301);
    gpush_flush(100); $run($während);
    t(count($NTFY['sent']) === 1 && count($WEB) === 1 && $text()[0] === 'GhostSky: 3 Antworten.', "$schalter vorbei: eine Zusammenfassung, kein Nachholstau (" . count($WEB) . ', ' . $text()[0] . ')');
}

// ---- Aufgabenplaner: erst zustellen, dann abrufen
require_once $root . '/inc/core/tasks.php';
$db->exec('DELETE FROM gp_throttle'); $db->exec('DELETE FROM gp_web');
$clock(301); $unrate(); $set(['notes' => [$pn('reply', $T - 5, 'reihe')]]); $WEB = [];
$db->prepare("INSERT INTO gp_web (user_id, sub_id, art, ref, created, not_before, state) SELECT ?, id, 'sky_neu', 'm1', ?, ?, 'neu' FROM push_subs WHERE user_id = ?")->execute([$OWN, $T, $T, $OWN]);
$vorher = null;
$GLOBALS['__af_any'] = function (string $url) use (&$WEB, &$vorher) { if (str_contains($url, 'listNotifications')) $vorher ??= count($WEB); };
task_run('ghostpush');
unset($GLOBALS['__af_any']);
t($vorher === 1, 'Wartendes geht vor dem Bluesky-Abruf hinaus (' . var_export($vorher, true) . ')');

// ---- über HTTP: fremdes Konto, ohne CSRF, als Gast
$id = $connect(true, true); $wipe();
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); '
    . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '')
    . 'chdir(' . var_export($root, true) . '); $p = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $_SERVER["SCRIPT_NAME"] = $p;'
    . '$GLOBALS["FAKE_FILE"] = ' . var_export($GLOBALS['FAKE_FILE'], true) . '; require "tools/tests/lib/atpc_fake.php";'
    . 'if ($p === "/login") { require_once "inc/core/pages.php"; require "tools/tests/_2fa.php"; auth_session(); test_2fa_login((int)$_GET["as"]); exit("ok"); }'
    . 'if ($p !== "/ghostsky.php") { http_response_code(404); exit; } require "ghostsky.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
session_write_close();
$proc = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pp);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $path, string $jar = '', ?array $postData = null, array $headers = []) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => array_merge(['Host: site-test.de'], $headers)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $tmp . "/jar-$jar", CURLOPT_COOKIEJAR => $tmp . "/jar-$jar"]);
    if ($postData !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
    $b = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, $b];
};
$http('/login?as=' . $OWN, 'own'); $http('/login?as=' . $O2, 'fremd');
$token = function (string $jar) use ($http): string { preg_match('/name="csrf-token" content="([^"]+)"/', $http('/ghostsky.php', $jar)[1], $m); return $m[1] ?? ''; };
$own = ['X-CSRF-Token: ' . $token('own'), 'Origin: http://site-test.de'];
$before = json_encode($db->query('SELECT * FROM atpc_notify')->fetchAll(PDO::FETCH_ASSOC));
$acts = ['notifications' => [], 'badge' => [], 'seen' => ['at' => '2026-03-01T00:00:00Z'], 'notify_prefs' => ['changes' => '{"like":{"push":false}}'], 'bell' => ['actor' => AF_DID2, 'post' => '1'], 'push_prefs' => ['push' => '', 'arts' => 'r']];
$bad = [];
foreach ($acts as $a => $in) {
    $p = ['act' => $a, 'konto' => $id] + $in;
    foreach (['Gast' => '', 'fremdes Konto' => 'fremd'] as $wer => $jar) { [$c, $b] = $http('/ghostsky.php', $jar, $p, ['Origin: http://site-test.de']); if ($c !== 404 || str_contains($b, '"ok"')) $bad[] = "$wer $a ($c)"; }
    [$c, $b] = $http('/ghostsky.php', 'own', $p, ['Origin: http://site-test.de']); if ($c !== 403) $bad[] = "ohne CSRF $a ($c)";
    [$c, $b] = $http('/ghostsky.php', 'own', $p, ['X-CSRF-Token: falsch', 'Origin: http://site-test.de']); if ($c !== 403) $bad[] = "falsches CSRF $a ($c)";
    if (!in_array($a, ['notifications', 'badge'], true)) { [, $b] = $http('/ghostsky.php', 'own', ['konto' => $id + 77] + $p, $own); if ((json_decode($b, true)['why'] ?? '') !== 'konto') $bad[] = "falsche Nummer $a"; }
}
t($bad === [], 'alle neuen Aktionen: Gast, fremdes Konto, ohne CSRF, falsche Konto-Nummer abgelehnt' . ($bad ? ' – ' . implode(', ', $bad) : ''));
t(json_encode($db->query('SELECT * FROM atpc_notify')->fetchAll(PDO::FETCH_ASSOC)) === $before && (af_state()['writes'] ?? []) === [], '… und nichts verändert');
[$c, $b] = $http('/ghostsky.php', 'own', ['act' => 'notifications'], $own);
t($c === 200 && (json_decode($b, true)['ok'] ?? false), 'Gegenprobe: die Besitzerin mit Token bekommt die Ansicht');
proc_terminate($proc); proc_close($proc);

// Aufgabenplaner ruft den Lauf auf
t(str_contains((string)file_get_contents($root . '/inc/core/tasks.php'), 'gsn_push_run()'), 'cron.php-Weg: Aufgabe „ghostpush“');
t($count('PRAGMA user_version') >= 52 && in_array('ref', db_columns($db, 'gp_web'), true), 'Migration 52 (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');
$db->exec('PRAGMA user_version = 51'); site_migrate($db);
t($count('PRAGMA user_version') >= 52, 'Migration 52 lässt sich wiederholen');

$log = (string)@file_get_contents($tmp . '/php.log');
t(!preg_match('/PHP (Warning|Notice|Fatal|Deprecated)/', $log) && !str_contains($log, 'GEHEIM'), 'keine PHP-Meldungen, keine Token im Protokoll');
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
@rmdir($tmp);
echo ($fails ? "\n$fails von $n Tests FEHLGESCHLAGEN\n" : "\nAlle $n Tests bestanden\n");
exit($fails ? 1 : 0);
