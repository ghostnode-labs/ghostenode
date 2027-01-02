<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser (ghostsky.php, inc/modules/atproto_client.php, ghostsky_web.php): OAuth mit Fehlwegen und Erneuerung, Zugang,
 * Erlaubt-Liste, 18+-/Minderjährigen-Filter, Facets, XSS, Kontolöschung, keine Token in Ausgaben. Nur Attrappen, nur ausgedachte Inhalte.
 *   php tools/tests/ghostsky_browser_test.php       php tools/ci/my.php tools/tests/ghostsky_browser_test.php
 * NIE gegen eine echte Datenbank.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$root = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/gnskyw-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
ini_set('log_errors', '1'); ini_set('error_log', $tmp . '/php.log');
$_SERVER['REMOTE_ADDR'] = '203.0.113.77'; $_SERVER['HTTP_HOST'] = 'site-test.de';
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostsky_web.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/me.php';
$GLOBALS['FAKE_FILE'] = $tmp . '/fake.json';
require __DIR__ . '/lib/atpc_fake.php';
test_2fa_boot($tmp);

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
$why = function (callable $f): string { try { $f(); return ''; } catch (AtpError $e) { return $e->getMessage() ?: '?'; } };
$set = function (array $cfg = []) { $GLOBALS['FAKE'] = $cfg; $GLOBALS['FAKE_CALLS'] = []; };
$calls = fn(string $needle) => count(array_filter($GLOBALS['FAKE_CALLS'], fn($c) => str_contains($c, $needle)));
set_setting('site_url', 'https://site-test.de');
$db = site_db();
$mkrole = function (array $perms) { $db = site_db(); $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GswT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$OWN = auth_owner_id() ?: auth_create('gswown' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
$SU = auth_create($suName = 'gswsu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'RootAdmin');
$ADM = auth_create('gswadm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Admin');
$MEM = auth_create('gswmem' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole([]), 'Mitglied');
file_put_contents(SV_SUPERUSERS_FILE, $suName . "\n");
$own = user_load($OWN);

// ---------------------------------------------------------------- Zugang
test_2fa_login($OWN); $me = current_user(true);
t(gsw_may($me), 'Besitzerin mit 2FA: Zugang');
test_2fa_off(); t(!gsw_may(current_user(true)), 'Besitzerin ohne 2FA-Anmeldung: kein Zugang');
foreach ([[$SU, 'RootAdmin'], [$ADM, 'Admin'], [$MEM, 'Mitglied']] as [$id, $name]) { test_2fa_login($id); t(!gsw_may(current_user(true)), $name . ' mit 2FA: kein Zugang'); }
test_2fa_login($OWN); $me = current_user(true);
t(!gsw_may(null) && !gsw_may(['preview' => ['role' => 1]] + $me), 'Gast und „Ansicht als Rolle“: kein Zugang');
$GLOBALS['__vg_via_api'] = true; t(!gsw_may($me), 'API-Aufruf: kein Zugang'); unset($GLOBALS['__vg_via_api']);

// ---------------------------------------------------------------- Client-Angaben, Umfang, Erlaubt-Liste
t(atpc_metadata() === null, 'vor dem ersten Verbinden keine Client-Angaben');
$scope = atpc_scope();
t(str_starts_with($scope, 'atproto rpc?lxm=') && !str_contains($scope, 'transition') && !str_contains($scope, 'repo') && !str_contains($scope, 'blob') && str_ends_with($scope, '&aud=did:web:api.bsky.app%23bsky_appview'), 'Umfang: nur atproto + genaue Lese-Aufrufe');
$bad = array_filter(array_keys(ATPC_READ), fn($x) => preg_match('/\.(create|delete|put|update|register|mute|unmute|send|apply|upload)[A-Za-z]*$/', $x) || str_starts_with($x, 'com.atproto') || str_starts_with($x, 'chat.'));
t($bad === [], 'Erlaubt-Liste enthält keinen Schreib- oder Nachrichten-Aufruf');

// ---------------------------------------------------------------- Verbinden
$set();
$url = atpc_start($OWN, '@' . strtoupper(AF_HANDLE), 'sitzung-1');
$par = af_state()['par'];
t(str_starts_with($url, AF_AS . '/authorize?client_id=https%3A%2F%2Fsite-test.de%2Fatproto-client.json&request_uri=urn'), 'Weiterleitung nur mit client_id und request_uri');
t($par['scope'] === $scope && $par['code_challenge_method'] === 'S256' && $par['redirect_uri'] === 'https://site-test.de/atproto-cb.php' && !empty($par['client_assertion']), 'PAR: Umfang, PKCE, Rücksprung, Client-Nachweis (Signatur vom Anmeldeserver geprüft)');
$m = atpc_metadata();
t($m['token_endpoint_auth_method'] === 'private_key_jwt' && $m['grant_types'] === ['authorization_code', 'refresh_token'] && $m['scope'] === atpc_scope_all() && $m['dpop_bound_access_tokens'] && !isset($m['jwks']['keys'][0]['d']), 'Client-Angaben: vertraulich, nur öffentlicher Schlüssel');
t(!str_contains(json_encode($db->query('SELECT * FROM atpc_flow')->fetchAll(PDO::FETCH_ASSOC)) . setting('atpc_client_key', ''), 'PRIVATE KEY'), 'Schlüssel nur verschlüsselt gespeichert');
$q = ['state' => $par['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'];
t($why(fn() => atpc_finish($OWN, $q, 'andere')) !== '' && $why(fn() => atpc_finish($ADM, $q, 'sitzung-1')) !== '', 'fremde Sitzung oder fremdes Konto: abgelehnt');
$set(); $r = atpc_finish($OWN, $q, 'sitzung-1'); $id = $r['id'];
t($r['did'] === AF_DID && $r['handle'] === AF_HANDLE && atpc_accounts($OWN)[0]['state'] === 'ok', 'Verbunden: DID und Handle');
t($why(fn() => atpc_finish($OWN, $q, 'sitzung-1')) !== '', 'state nur einmal');
$dump = '';
foreach (db_tables($db) as $tb) $dump .= json_encode($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dump, 'GEHEIM-') && !str_contains($dump, 'PRIVATE KEY'), 'Token und DPoP-Schlüssel stehen nirgends im Klartext');

$finish = function (array $cfg = [], array $query = [], string $handle = AF_HANDLE) use ($set, $why, $OWN): string {
    $set();
    atpc_start($OWN, $handle, 's');
    $st = af_state()['par'];
    $set($cfg);
    $q = $query + ['state' => $st['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'];
    return $why(fn() => atpc_finish($OWN, array_filter($q, fn($v) => $v !== null), 's'));
};
$unrate = function () { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); };
$unrate();
t($finish([], ['iss' => 'https://boese.beispiel.de']) !== '' && $calls('/token') === 0, 'falscher iss: abgelehnt, kein Token-Abruf');
t($finish([], ['iss' => null]) !== '', 'fehlender iss: abgelehnt');
t($finish([], ['code' => null, 'error' => 'access_denied']) !== '', 'Abbruch beim Anmeldeserver');
t(str_contains($finish(['token' => ['sub' => AF_DID2]]), 'anderes Konto'), 'falscher sub/DID abgelehnt');
t($finish(['token' => ['scope' => 'atproto transition:generic']]) !== '', 'mehr Rechte als angefragt: abgelehnt');
t($finish(['token' => ['token_type' => 'Bearer']]) !== '', 'ohne DPoP-Token abgelehnt');
$unrate();
t($finish(['token' => ['refresh_token' => '']]) !== '', 'ohne Erneuerungs-Token abgelehnt');
$set(); atpc_start($OWN, AF_HANDLE, 's'); $st = af_state()['par']['state']; $db->exec('UPDATE atpc_flow SET expires = 1');
t($why(fn() => atpc_finish($OWN, ['state' => $st, 'iss' => AF_AS, 'code' => 'CODE-OK'], 's')) !== '', 'abgelaufener state');
$set(['meta' => ['token_endpoint_auth_methods_supported' => ['none']]]);
t($why(fn() => atpc_start($OWN, AF_HANDLE, 's')) !== '', 'Anmeldeserver ohne private_key_jwt: abgelehnt');
$unrate();

// frisch verbinden (die Fehlversuche haben den Attrappen-Zustand verändert)
$connect = function (int $uid, string $handle = AF_HANDLE, string $did = AF_DID) use ($set, $unrate): int {
    $unrate(); $set(['who' => $did]); atpc_start($uid, $handle, 's'); $st = af_state()['par']['state'];
    $r = atpc_finish($uid, ['state' => $st, 'iss' => AF_AS, 'code' => 'CODE-OK'], 's');
    $set();
    return $r['id'];
};
$id = $connect($OWN);

// ---------------------------------------------------------------- Abrufe, Nonce, Erneuerung
$set();
$j = atpc_xrpc($OWN, $id, 'app.bsky.feed.getTimeline', ['limit' => 5]);
t(count($j['feed']) > 3 && $calls('getTimeline') === 2, 'Abruf mit DPoP, ath und genau einer Nonce-Wiederholung');
t(in_array('atproto-proxy: ' . ATPC_APPVIEW, $GLOBALS['FAKE_LAST'], true), 'Weiterleitung an die App-Ansicht per Kopf');
$set(); atpc_xrpc($OWN, $id, 'app.bsky.feed.getTimeline', ['limit' => 5]);
t($GLOBALS['FAKE_CALLS'] === [], 'kurzer Zwischenspeicher');
$c = glob(DATA_DIR . '/atproto-cache/c*.php');
t($c && !str_contains((string)file_get_contents($c[0]), 'Fuchs') && !str_contains((string)file_get_contents($c[0]), 'Alice'), 'Zwischenspeicher verschlüsselt');
$set();
foreach (['app.bsky.feed.post', 'com.atproto.repo.createRecord', 'app.bsky.notification.updateSeen', 'app.bsky.graph.muteActor', 'chat.bsky.convo.listConvos', 'com.atproto.server.getSession', '../x'] as $nsid)
    if ($why(fn() => atpc_xrpc($OWN, $id, $nsid)) === '') { t(false, 'Erlaubt-Liste: ' . $nsid); }
t($GLOBALS['FAKE_CALLS'] === [], 'nicht erlaubte Aufrufe verlassen den Server nie');
t($why(fn() => atpc_xrpc($ADM, $id, 'app.bsky.feed.getTimeline')) !== '', 'Konto eines anderen Webseiten-Kontos: unbekannt');

$drop = function () use ($id) { atpc_cache_drop($id); };
$drop(); $set(['access_dead' => false]);
$GLOBALS['__atpc_now'] = time() + 2000;   // Zugriffs-Token abgelaufen
$before = (int)(af_state()['refreshes'] ?? 0);
atpc_xrpc($OWN, $id, 'app.bsky.feed.getTimeline');
unset($GLOBALS['__atpc_now']);
t((int)(af_state()['refreshes'] ?? 0) === $before + 1 && empty(af_state()['reuse']), 'Erneuerung vor dem Abruf, Erneuerungs-Token gewechselt');
$d = crypto_decrypt('atproto_client', (string)$db->query('SELECT data FROM atpc_session WHERE id = ' . $id)->fetchColumn());
t($d['refresh'] === af_state()['refresh'], 'neuer Erneuerungs-Token ist gespeichert');
// der Server widerruft das Zugriffs-Token → genau eine Erneuerung, dann klappt es
$drop(); $st = af_state(); $st['access'] = 'anderes'; af_state($st); $set();
$before = (int)$st['refreshes'];
$j = atpc_xrpc($OWN, $id, 'app.bsky.feed.getTimeline');
t(!empty($j['feed']) && (int)af_state()['refreshes'] === $before + 1, 'invalid_token: erneuert und wiederholt');
// zwei Prozesse zugleich: nur EINE Erneuerung, kein doppelt benutzter Token
$drop(); $set(); $st = af_state(); $st['cfg']['refresh_slow'] = true; $before = (int)$st['refreshes']; af_state($st);
$stale = crypto_decrypt('atproto_client', (string)$db->query('SELECT data FROM atpc_session WHERE id = ' . $id)->fetchColumn())['access'];
$child = $tmp . '/child.php';
file_put_contents($child, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); '
    . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '') . '$_SERVER["HTTP_HOST"] = "site-test.de"; require ' . var_export($root . '/inc/core/pages.php', true) . '; require ' . var_export($root . '/inc/modules/atproto_client.php', true) . '; '
    . '$GLOBALS["FAKE_FILE"] = ' . var_export($GLOBALS['FAKE_FILE'], true) . '; require ' . var_export($root . '/tools/tests/lib/atpc_fake.php', true) . '; '
    . 'try { echo atpc_refresh(' . $OWN . ', ' . $id . ', ' . var_export($stale, true) . ')["access"]; } catch (Throwable $e) { echo "FEHLER " . $e->getMessage(); }');
$procs = []; $pipes = [];
for ($i = 0; $i < 4; $i++) $procs[$i] = proc_open([PHP_BINARY, $child], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
$out = [];
foreach ($procs as $i => $p) { $out[] = stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]); proc_close($p); }
$st = af_state();
t((int)$st['refreshes'] === $before + 1 && empty($st['reuse']) && count(array_unique($out)) === 1 && $out[0] === $st['access'], 'parallele Erneuerung: genau ein Abruf, alle bekommen den neuen Token');
unset($st['cfg']['refresh_slow']); af_state($st);

$drop(); $unrate(); $set(['rate' => true]);
t(str_contains($why(fn() => atpc_xrpc($OWN, $id, 'app.bsky.feed.getTimeline')), 'bremst'), '429: Meldung');
$set(); $drop();
t(str_contains($why(fn() => atpc_xrpc($OWN, $id, 'app.bsky.feed.getTimeline')), 'bremst') && $GLOBALS['FAKE_CALLS'] === [], 'Retry-After: bis dahin kein Abruf');
$db->exec('UPDATE atpc_session SET pause_until = 0');

// ungültig → abgelaufen, bleibt bestehen
$drop(); $set(['refresh_dead' => true, 'access_dead' => true]);
$msg = $why(fn() => atpc_xrpc($OWN, $id, 'app.bsky.feed.getTimeline'));
t(str_contains($msg, 'abgelaufen') && !str_contains($msg, 'GEHEIM') && atpc_accounts($OWN)[0]['state'] === 'abgelaufen', 'Erneuerung abgelehnt: „abgelaufen“, Verbindung bleibt');
$id = $connect($OWN);
t(atpc_accounts($OWN)[0]['state'] === 'ok' && count(atpc_accounts($OWN)) === 1, 'neu verbinden ersetzt die abgelaufene Verbindung');

// ---------------------------------------------------------------- Darstellung und Filter
$env = ['GN_LABELS_SYNC_SECRET' => str_repeat('ab', 32), 'GN_LABELS_HOST' => 'labels.beispiel.de', 'GN_LABELS_DID' => 'did:plc:dddddddddddddddddddddddd'];
foreach ($env as $k => $v) $_SERVER[$k] = $v;
$view = function (string $act, array $in = []) use (&$me, &$id) { atpc_cache_drop($id); foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); return gsw_api($me, $act, $in); };
$set();
$r = $view('home');
$html = ($r['head'] ?? '') . ($r['items'] ?? '');
t($r['ok'] && str_contains($html, 'Fuchs-Feed') && str_contains($html, 'Freunde') && str_contains($html, 'Folge ich'), 'Start: Reiter mit angehefteten Feeds und Listen');
t(str_contains($html, 'Grüße 🦊 aus München – siehe <a href="https://beispiel.de/a?x=1&amp;y=2" target="_blank" rel="noopener noreferrer">https://beispiel.de/a?x=1&amp;y=2</a> <button'), 'Facets: Byte-Positionen mit Umlauten und Emojis, Link');
t(str_contains($html, 'data-go="profile" data-actor="' . AF_DID2 . '">@bert.beispiel.de</button>') && str_contains($html, 'data-q="#flauschig">#flauschig</button>'), 'Facets: Erwähnung und Hashtag');
t(!str_contains($html, '<script>alert') && str_contains($html, '&lt;script&gt;') && !str_contains($html, 'javascript:') && !str_contains($html, '<img src=x') && !str_contains($html, 'onerror=alert(1)>') && !str_contains($html, 'boese.beispiel.de') && str_contains($html, 'Bert &lt;Fuchs&gt;'), 'XSS: Text, Alt-Text, Namen, Links und fremde Rechner');
t(str_contains($html, 'data-hls="https://video.bsky.app/watch/did/x/playlist.m3u8"') && str_contains($html, 'data-full="' . AF_CDN . 'gross1@jpeg"') && str_contains($html, 'geteilt von') && str_contains($html, 'Zitierter Text'), 'Bilder, Video, Zitat, „geteilt von“');
foreach (['ERWACHSEN', 'SELBST-TEXT', 'SCHUTZ-TEXT', 'WEG-TEXT', 'VERSTECKT-TEXT', 'STUMM-TEXT', 'BLOCK-TEXT'] as $s) if (str_contains($html, $s)) t(false, 'ausgeblendet fehlt: ' . $s);
t(str_contains($html, '<b>7</b> <span>Beiträge ausgeblendet</span>'), '18+ aus: weggelassen und neutral gezählt (7)');
t(str_contains($html, 'Mit Abzeichen') && str_contains($html, '<span class="gsw-badge">Furry</span>') && substr_count($html, 'gsw-badge') === 1, 'GhostLabels-Abzeichen nur vom eigenen Labeler; !no-unauthenticated wird angezeigt');
t(in_array('atproto-accept-labelers: did:plc:ar7c4by46qjdydhdevvrndac;redact, did:plc:dddddddddddddddddddddddd', $GLOBALS['FAKE_LAST'], true), 'eigener Labeler zusätzlich zur Bluesky-Moderation');
t($r['next'] === ['act' => 'home', 'src' => 'following', 'cursor' => 'seite2'], 'Weiterblättern: Angaben ohne NSID/Adresse');
$r2 = $view('home', $r['next']);
t($r2['ok'] && $r2['head'] === '' && str_contains($r2['items'], 'Zweite Seite'), 'zweite Seite nur Einträge');

// 18+: Tor + Schalter
t(!gsw_adult_on($me), '18+ standardmäßig aus');
set_setting('gsw_adult_' . $OWN, '1');
t(!gsw_adult_open($me) && !gsw_adult_on($me) && !str_contains($view('home')['items'], 'ERWACHSEN'), 'Schalter allein reicht nicht – Tor zu (eigener NSFW-Schalter aus)');
require_once $root . '/inc/modules/age18acc.php';
acc18_set_nsfw($me, true);
t(gsw_adult_open($me), 'Tor offen (Besitzerin, NSFW an)');
$h = $view('home')['items'];
t(str_contains($h, 'ERWACHSEN-TEXT') && str_contains($h, 'SELBST-TEXT'), 'Tor offen und eingeschaltet: 18+ sichtbar');
t(!str_contains($h, 'SCHUTZ-TEXT') && !str_contains($h, 'WEG-TEXT') && !str_contains($h, 'STUMM-TEXT') && str_contains($h, '<b>5</b> <span>Beiträge ausgeblendet</span>'), 'Minderjährigenschutz läuft immer; !takedown/!hide/stumm nie');
set_setting('gsw_adult_' . $OWN, '0');

// ---------------------------------------------------------------- alle Ansichten
$bad = [];
$pages = ['thread' => ['did' => AF_DID, 'rkey' => 'p1'], 'profile' => ['actor' => AF_DID], 'me' => ['tab' => 'likes'], 'search' => ['kind' => 'posts', 'q' => 'fuchs', 'sort' => 'latest', 'from' => AF_HANDLE, 'lang' => 'de', 'since' => '2026-01-01', 'until' => '2027-01-01'],
    'feed' => ['did' => AF_DID2, 'rkey' => 'fuchs'], 'list' => ['did' => AF_DID, 'rkey' => 'freunde'], 'lists' => [], 'bookmarks' => [], 'notifications' => [], 'trends' => []];
$all = '';
foreach ($pages as $act => $in) { $r = $view($act, $in); if (empty($r['ok']) || ($r['items'] ?? '') === '') $bad[] = $act . ':' . ($r['error'] ?? 'leer'); $all .= json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
foreach (['profile' => [['actor' => AF_DID, 'tab' => 'replies'], ['actor' => AF_DID, 'tab' => 'media'], ['actor' => AF_DID, 'tab' => 'feeds'], ['actor' => AF_DID, 'tab' => 'lists'], ['actor' => AF_HANDLE2]],
    'search' => [['kind' => 'people', 'q' => 'bert'], ['kind' => 'feeds', 'q' => 'fuchs']], 'list' => [['did' => AF_DID, 'rkey' => 'freunde', 'tab' => 'people']], 'home' => [['src' => 'feed', 'did' => AF_DID2, 'rkey' => 'fuchs'], ['src' => 'list', 'did' => AF_DID, 'rkey' => 'freunde']]] as $act => $list)
    foreach ($list as $in) { $r = $view($act, $in); if (empty($r['ok'])) $bad[] = $act . ':' . $r['error']; $all .= json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
t($bad === [], 'alle Ansichten liefern Inhalt' . ($bad ? ' – ' . implode(', ', $bad) : ''));
t(!str_contains($all, 'GEHEIM') && !str_contains($all, 'PRIVATE KEY') && !str_contains($all, 'Bearer') && !str_contains($all, 'ERWACHSEN'), 'keine Token in Antworten, 18+ nirgends');
t(!str_contains($view('me', ['tab' => 'x'])['items'] ?? '', 'x') && !$view('me', ['tab' => 'x'])['ok'] && !$view('profile', ['actor' => AF_DID2, 'tab' => 'likes'])['ok'], 'Gefällt-mir nur beim eigenen Profil');
$th = $view('thread', ['did' => AF_DID, 'rkey' => 'p1'])['items'];
t(str_contains($th, 'gelöscht oder ist nicht abrufbar') && str_contains($th, 'Blockierter Beitrag') && str_contains($th, 'gsw-replies'), 'Verlauf: gelöscht, blockiert, Antworten eingerückt');
t(!$view('thread', ['did' => AF_DID, 'rkey' => 'gibtsnicht'])['ok'], 'nicht gefunden');
$np = $view('notifications');
$set(); $view('notifications');
t(str_contains($np['items'], 'gefällt dein Beitrag') && str_contains($np['items'], 'Antwort 🦊') && $calls('updateSeen') === 0, 'Mitteilungen nur lesen');
$set();
foreach ([['thread', ['did' => 'https://boese', 'rkey' => 'x']], ['thread', ['did' => AF_DID, 'rkey' => '..']], ['profile', ['actor' => 'http://x']], ['app.bsky.feed.getTimeline', []], ['search', ['kind' => 'x']], ['home', ['src' => 'x']]] as [$a, $in]) {
    $r = gsw_api($me, $a, $in);
    if (!empty($r['ok'])) t(false, 'ungültige Angaben: ' . $a);
}
t($GLOBALS['FAKE_CALLS'] === [], 'ungültige Angaben und NSIDs vom Browser: kein Abruf');

// Übersetzen: nur die Schnittstelle (ohne eingerichteten Dienst kein Knopf, keine Aktion)
$r = $view('uebersetzen', ['did' => AF_DID, 'rkey' => 'p1', 'lang' => 'en']);
t(empty($r['ok']) || str_contains($r['items'], 'GhostTranslate'), 'Übersetzen: nur über GhostTranslate');

// ---------------------------------------------------------------- Export, Datenschutz, Protokoll
$ex = me_export($me)['ghostsky'] ?? [];
t(count($ex) === 1 && array_keys($ex[0]) === ['handle', 'did', 'verbunden'], 'Datenexport: nur Handle, Kennung, Datum');
$log = json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC));
t(!preg_match('/GEHEIM|bsky|atproto|ghostsky/i', $log), 'Protokoll neutral');

// ---------------------------------------------------------------- mehrere Konten, Trennen, Löschen
$id2 = $connect($OWN, AF_HANDLE2, AF_DID2);
t(count(atpc_accounts($OWN)) === 2, 'zweites Konto');
set_setting('gsw_acc_' . $OWN, (string)$id2);
t(gsw_account($OWN) === $id2, 'Umschalter');
$revoked = count(af_state()['revoked'] ?? []);
atpc_disconnect($OWN, $id2);
t(count(atpc_accounts($OWN)) === 1 && count(af_state()['revoked']) === $revoked + 1 && str_starts_with(end(af_state()['revoked']), 'GEHEIM-ERNEUERN-') && glob(DATA_DIR . '/atproto-cache/c' . $id2 . '_*') === [], 'Trennen: beim Server widerrufen, lokal gelöscht');
for ($i = 0; $i < 4; $i++) $db->prepare('INSERT INTO atpc_session (user_id, did, pds, data) VALUES (?, ?, ?, ?)')->execute([$OWN, 'did:plc:' . str_repeat((string)($i + 2), 24), AF_PDS, 'x']);
$unrate(); $set();
t(str_contains($why(fn() => atpc_start($OWN, AF_HANDLE2, 's')), '5 Konten'), 'höchstens 5 Konten');
$db->exec("DELETE FROM atpc_session WHERE data = 'x'");
// Kontolöschung (an einem zweiten Webseiten-Konto)
$mid = $connect($MEM);
set_setting('gsw_adult_' . $MEM, '1'); 
$revoked = count(af_state()['revoked'] ?? []);
$rest = konto_loeschen(user_load($MEM));
t($rest === [] && atpc_accounts($MEM) === [] && count(af_state()['revoked']) === $revoked + 1 && setting('gsw_adult_' . $MEM, '') === '', 'Kontolöschung: widerrufen und gelöscht');
$set(['revoke_code' => 500]); $st = af_state(); atpc_disconnect($OWN, $id);
t(atpc_accounts($OWN) === [], 'Widerruf nicht erreichbar: lokal trotzdem gelöscht');
t(!preg_match('/GEHEIM|PRIVATE KEY/', (string)@file_get_contents($tmp . '/php.log')), 'Server-Log ohne Token');

// ---------------------------------------------------------------- Schutz Minderjähriger: immer, auch ohne Label
$vd = fn(array $texts, array $tags) => gsw_verdict([], $texts, ['alice.beispiel.de'], $tags, ['adult' => true, 'block' => []]);
t($vd(['nudes for trade', '14 year old girl'], []) === 'minor' && $vd(['nudes for trade'], ['schoolgirl']) === 'minor' && $vd(['nudes for trade'], []) === 'ok'
    && $vd(['My kid is 7 and loves foxes', 'Ein Fuchs im Schnee'], ['furry', 'art']) === 'ok', 'Schutzfilter: auf Text, Alt-Text und Tags aufgeteilt hilft nicht, Harmloses bleibt');
$id = $connect($OWN);
set_setting('gsw_acc_' . $OWN, (string)$id);
$set(['schutz' => true]);
foreach (['0', '1'] as $on) {
    set_setting('gsw_adult_' . $OWN, $on);
    $h = $view('home')['items'];
    t(!str_contains($h, 'OHNE-LABEL') && !str_contains($h, 'loli') && str_contains($h, 'HARMLOS') && str_contains($h, 'Fuchs-Paket') && substr_count($h, 'Starterpaket ausgeblendet') === ($on === '1' ? 1 : 2), 'unmarkierter Beitrag und Starterpaket gesperrt (18+ ' . ($on ? 'an' : 'aus') . ')');
}
set_setting('gsw_adult_' . $OWN, '0');
$h = $view('home')['items'];
t(!str_contains($h, 'PAKET-ERWACHSEN') && !str_contains($h, 'UNLESBAR') && !str_contains($h, 'NSFW-WERT'), 'Starterpaket mit 18+-Label, unlesbares Ablaufdatum und Label „nsfw“: gelten');
t(str_contains($h, 'ZAHLEN') && preg_match('/<details class="gsw-warn"><summary>[^<]+<\/summary><div class="gsw-text" data-no-i18n>EINGEKLAPPT/', $h) === 1, 'falsche Zähler-Typen brechen nichts; self-harm eingeklappt');
$tr = $view('trends')['items'];
t(!str_contains($tr, 'loli') && str_contains($tr, 'Füchse') && str_contains($tr, 'ausgeblendet'), 'Trend gesperrt');
$set();
foreach ([['kind' => 'posts', 'q' => 'loli'], ['kind' => 'people', 'q' => 'shota'], ['kind' => 'feeds', 'q' => 'lolicon']] as $in) { $r = $view('search', $in); if (!str_contains($r['head'] ?? '', 'gesperrt') || ($r['items'] ?? 'x') !== '') t(false, 'Suche ' . $in['q']); }
t($calls('search') === 0 && $calls('getPopularFeedGenerators') === 0, 'gesperrte Suche verlässt den Server nie');

// ---------------------------------------------------------------- Übersetzen: Zweck und Anbieter
$ctx = gsw_ctx($me, $id);
$P = af_posts();
t(gsw_translate_weg($P['p2'], $ctx) === ['zweck' => 'lesen', 'provider' => function_exists('gt_plan') ? 'auto' : 'libre'], 'jugendfrei: „lesen“');
$priv = ['zweck' => 'privat', 'provider' => 'libre'];
$x = fn(string $text) => af_post('x', af_actor(AF_DID2, AF_HANDLE2, 'Bert'), $text);
t(gsw_translate_weg($P['adult'], $ctx) === $priv && gsw_translate_weg($P['self'], ['adult' => true] + $ctx) === $priv && gsw_translate_weg($x('Bilder #nsfw'), $ctx) === $priv && gsw_translate_weg($P['badge'], $ctx) === $priv,
    '18+, Selbst-Label, 18+-Wort oder fremdes Label: „privat“, nur eigener Server');
$TR = [];
$GLOBALS['__tr_http'] = function (string $url, array $headers, string $body) use (&$TR) { $TR[] = $url; return [200, json_encode(['translatedText' => 'ok', 'translations' => [['text' => 'ok', 'detected_source_language' => 'DE']]])]; };
set_setting('ghosttranslate_deepl', '1'); set_setting('ghosttranslate_cache', '0'); set_setting('gsw_adult_' . $OWN, '1');
$GLOBALS['__gt_env'] = ['GN_DEEPL_KEY' => 'beispiel-schluessel-1234567890'];
t($ctx['translate'], 'Übersetzen ist für die Besitzerin an');
foreach (['adult' => 'adult', 'p2' => 'jugendfrei'] as $k => $name) { $set(['posts' => $P[$k]]); $view('uebersetzen', ['did' => AF_DID2, 'rkey' => 'a1', 'lang' => 'en']); }
t($TR === [], 'nur DeepL eingerichtet: kein Beitrag geht hin (ohne Weiche nur der eigene Server)');
$GLOBALS['__gt_env']['GN_LIBRETRANSLATE_URL'] = 'http://127.0.0.1:5999';
$set(['posts' => $P['adult']]);
$r = $view('uebersetzen', ['did' => AF_DID2, 'rkey' => 'a1', 'lang' => 'en']);
t(!empty($r['ok']) && count($TR) === 1 && str_starts_with($TR[0], 'http://127.0.0.1:5999/'), '18+-Beitrag erreicht DeepL nie, nur den eigenen Server');
set_setting('gsw_adult_' . $OWN, '0'); unset($GLOBALS['__gt_env'], $GLOBALS['__tr_http']);

// ---------------------------------------------------------------- Links
t(!gsw_url_ok('https://u:p@beispiel.de/') && !gsw_url_ok('https://u@beispiel.de/') && !gsw_url_ok("https://beispiel.de/\u{202E}gpj.exe") && gsw_url_ok('https://beispiel.de/ü'), 'Links: keine Zugangsdaten, keine unsichtbaren Zeichen');
$lk = fn(string $text) => gsw_text($text, [['index' => ['byteStart' => 0, 'byteEnd' => strlen($text)], 'features' => [['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://boese.beispiel.de/x']]]]);
t(str_contains($lk('bank.example.org'), '(boese.beispiel.de)') && str_contains($lk('https://www.bank.example.org/a'), '(boese.beispiel.de)') && !str_contains($lk('boese.beispiel.de/seite.html…'), 'gsw-host') && !str_contains($lk('hier klicken'), 'gsw-host'), 'fremde Domain im Linktext: echter Rechner steht dabei');

// ---------------------------------------------------------------- Umfang, Adresse, Wettlauf, Widerruf
$full = atpc_scope();
$all = array_merge(array_keys(ATPC_READ), ATPC_SCOPE_ONLY);
$parts = 'atproto ' . implode(' ', array_map(fn($x) => 'rpc:' . $x . '?aud=did:web:api.bsky.app%23bsky_appview', $all));
t($why(fn() => atpc_scope_check(explode(' ', $full))) === '' && $why(fn() => atpc_scope_check(explode(' ', $parts))) === '', 'Umfang wie angefragt (auch einzeln aufgeteilt): angenommen');
foreach (['atproto', 'atproto transition:generic', 'atproto rpc?lxm=app.bsky.feed.getTimeline&aud=did:web:api.bsky.app%23bsky_appview'] as $s)
    if ($why(fn() => atpc_scope_check(explode(' ', $s))) !== ATPC_NO_READ) t(false, 'ohne Leserechte: ' . $s);
t($why(fn() => atpc_scope_check(['atproto', 'rpc:*?aud=*'])) !== '' && $why(fn() => atpc_scope_check([...explode(' ', $full), 'rpc:*?aud=*'])) !== '' && $why(fn() => atpc_scope_check([...explode(' ', $full), 'rpc:com.atproto.repo.createRecord?aud=*'])) !== '', 'Platzhalter oder zusätzliche Rechte: abgelehnt');
$unrate(); $set();
$before = count(af_state()['revoked'] ?? []);
t($finish(['token' => ['scope' => 'atproto']]) === ATPC_NO_READ && count(af_state()['revoked']) === $before + 1, '„Leserechte nicht erteilt“ – und die Sitzung beim Server widerrufen');
$before = count(af_state()['revoked']);
t($finish(['token' => ['sub' => AF_DID2]]) !== '' && count(af_state()['revoked']) === $before + 1, 'falsches Konto: widerrufen');
$before = count(af_state()['revoked']);
$id = $connect($OWN);
t(count(af_state()['revoked']) === $before + 1, 'ersetzte Verbindung wird widerrufen');
$row = fn() => $db->query('SELECT * FROM atpc_session WHERE id = ' . (int)$id)->fetch(PDO::FETCH_ASSOC);
$dec = fn() => crypto_decrypt('atproto_client', (string)$row()['data']);
t($dec()['client_id'] === 'https://site-test.de/atproto-client.json' && $dec()['kid'] === atpc_client_key()['kid'], 'client_id und kid je Verbindung gespeichert');
// Wettlauf: während der Erneuerung wird neu verbunden (Merkmal der Sperre geleert) – nichts davon überschreiben
foreach ([false, true] as $dead) {
    $id = $connect($OWN);
    $stale = $dec()['access'];
    $fresh = (string)$row()['data'];
    $GLOBALS['__atpc_now'] = time() + 2000;
    $set($dead ? ['refresh_dead' => true] : []);
    $inner = $GLOBALS['__net_http'];
    $GLOBALS['__net_http'] = function (...$a) use ($inner, $db, $id, $fresh) {
        if (str_ends_with($a[1], '/token')) $db->prepare("UPDATE atpc_session SET data = ?, lock_token = '', lock_until = 0, state = 'ok' WHERE id = ?")->execute([$fresh, $id]);
        return $inner(...$a);
    };
    $why(fn() => atpc_refresh($OWN, $id, $stale));
    $GLOBALS['__net_http'] = $inner; unset($GLOBALS['__atpc_now']);
    t($row()['data'] === $fresh && $row()['state'] === 'ok', 'neu verbunden während der Erneuerung: ' . ($dead ? 'nicht „abgelaufen“' : 'nicht überschrieben'));
}
// Domain-Umzug: neu verbinden; Widerruf nutzt die gespeicherte client_id
$id = $connect($OWN);
set_setting('site_url', 'https://neu-test.de'); atpc_cache_drop($id); $unrate(); $set();
t(str_contains($why(fn() => atpc_xrpc($OWN, $id, 'app.bsky.feed.getTimeline')), 'neu verbinden') && $row()['state'] === 'abgelaufen', 'andere Adresse: „neu verbinden“');
set_setting('site_url', ''); $_SERVER['HTTP_HOST'] = 'boese.beispiel.de';
t(atpc_site() === '' && atpc_metadata() === null && $why(fn() => atpc_start($OWN, AF_HANDLE, 's')) !== '', 'ohne eingetragene Adresse nie der Host-Kopf');
putenv('GN_SITE_URL=https://site-test.de');
t(atpc_site() === 'https://site-test.de', 'GN_SITE_URL zählt');
putenv('GN_SITE_URL'); $_SERVER['HTTP_HOST'] = 'site-test.de'; set_setting('site_url', 'https://site-test.de');
// Anmeldeserver passt nicht mehr zur DID / Client abgelehnt
foreach (['http' => [AF_PDS . '/.well-known/oauth-protected-resource' => af_json(['authorization_servers' => ['https://fremd.beispiel.de']]), 'https://fremd.beispiel.de/.well-known/oauth-authorization-server' => af_json([])],
    'client' => [AF_AS . '/token' => af_json(['error' => 'invalid_client'], 401)]] as $name => $over) {
    $id = $connect($OWN); $stale = $dec()['access'];
    $GLOBALS['__atpc_now'] = time() + 2000; $set(['http' => $over]);
    $msg = $why(fn() => atpc_refresh($OWN, $id, $stale));
    unset($GLOBALS['__atpc_now']);
    t($calls('grant') === 0 && ($name === 'client' ? str_contains($msg, 'neu verbinden') && $row()['state'] === 'abgelaufen' : $msg !== '' && $calls(AF_AS . '/token') === 0), $name === 'client' ? 'dauerhaft invalid_client: „neu verbinden“' : 'Anmeldeserver gehört nicht mehr zur DID: kein Token gesendet');
}
// neuer Handle, der sich nicht auflösen lässt: Erneuerung klappt trotzdem, nur ohne Namen
$id = $connect($OWN); $stale = $dec()['access']; $GLOBALS['__atpc_now'] = time() + 2000;
$set(['http' => [ATP_PLC . '/' . AF_DID => af_json(['id' => AF_DID, 'alsoKnownAs' => ['at://kaputt.beispiel.de'], 'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => AF_PDS]]]),
    'https://kaputt.beispiel.de/.well-known/atproto-did' => ['code' => 404, 'headers' => [], 'body' => '']]]);
$msg = $why(fn() => atpc_refresh($OWN, $id, $stale)); unset($GLOBALS['__atpc_now']);
t($msg === '' && $row()['state'] === 'ok' && $row()['handle'] === '' && $dec()['access'] !== $stale, 'neuer Handle nicht auflösbar: Verbindung bleibt nutzbar (' . $msg . ')');
// Trennen meldet die Wahrheit
$id = $connect($OWN); $set(['revoke_code' => 500]);
t(atpc_disconnect($OWN, $id) === false && atpc_accounts($OWN) === [], 'Widerruf nicht bestätigt: gemeldet, lokal gelöscht');
$id = $connect($OWN);
t(atpc_disconnect($OWN, $id) === true, 'Widerruf bestätigt');
// Schlüsseldatei nur kurz unlesbar: kein neuer Client-Schlüssel
$kf = glob(DATA_DIR . '/keys/.atproto_client_key_*.php')[0]; $orig = file_get_contents($kf); $stored = atpc_row('SELECT value FROM settings WHERE key = ?', ['atpc_client_key'])['value'];
file_put_contents($kf, '');
$st = atpc_keyfile('atproto_client'); $msg = $why(fn() => atpc_client_keys(true));
file_put_contents($kf, $orig); clearstatcache();
t($st === 'unlesbar' && $msg !== '' && count(glob(DATA_DIR . '/keys/.atproto_client_key_*.php')) === 1 && atpc_row('SELECT value FROM settings WHERE key = ?', ['atpc_client_key'])['value'] === $stored, 'Schlüsseldatei unlesbar: nichts Neues angelegt, nichts gelöscht');
// Aufräumen
$id = $connect($OWN); $set(); atpc_xrpc($OWN, $id, 'app.bsky.feed.getTimeline');
$db->exec("INSERT INTO atpc_flow (state, user_id, sess, data, expires) VALUES ('alt', 1, 's', 'x', 1)");
$GLOBALS['__atpc_now'] = time() + 700; atpc_purge(); unset($GLOBALS['__atpc_now']);
t(glob(DATA_DIR . '/atproto-cache/c*') === [] && (int)$db->query("SELECT COUNT(*) FROM atpc_flow WHERE state = 'alt'")->fetchColumn() === 0, 'Aufgabenplaner: Zwischenspeicher und alte Anmelde-Stände gelöscht');
atpc_disconnect($OWN, $id);
$id = $connect($OWN);

// ---------------------------------------------------------------- über HTTP: Zugang und Seite
foreach ($env as $k => $v) unset($_SERVER[$k]);
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); '
    . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '')
    . 'chdir(' . var_export($root, true) . '); $p = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . 'if (str_starts_with($p, "/assets/")) return false;'
    . 'if ($p === "/atproto-client.json") $p = "/atproto-client.json.php";'
    . '$_SERVER["SCRIPT_NAME"] = $p;'
    . '$GLOBALS["FAKE_FILE"] = ' . var_export($GLOBALS['FAKE_FILE'], true) . '; require "tools/tests/lib/atpc_fake.php";'
    . 'if ($p === "/login") { require_once "inc/core/pages.php"; require "tools/tests/_2fa.php"; auth_session(); test_2fa_login((int)$_GET["as"]); if (!empty($_GET["ohne"])) test_2fa_off(); if (!empty($_GET["vorschau"])) $_SESSION["auth"]["preview"] = (int)$_GET["vorschau"]; exit("ok"); }'
    // wie der Webserver bei einer fehlenden Adresse (ErrorDocument 404 → go.php)
    . 'if (isset($_GET["__unbekannt"])) { $_SERVER["SCRIPT_NAME"] = "/go.php"; $_SERVER["REDIRECT_STATUS"] = "404"; $_SERVER["REDIRECT_URL"] = $p; $_SERVER["REQUEST_METHOD"] = "GET"; $_GET = $_POST = []; require "go.php"; exit; }'
    . 'if (!in_array($p, ["/ghostsky.php", "/atproto-cb.php", "/atproto-client.json.php", "/datenschutz.php", "/search.php", "/index.php"], true)) { http_response_code(404); exit; }'
    . 'require substr($p, 1);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
session_write_close();
$proc = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pp, null);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$get = function (string $path, array $o = []) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $jar = isset($o['jar']) ? $tmp . '/jar-' . $o['jar'] : '';
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => array_merge(['Host: site-test.de'], $o['headers'] ?? [])]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
    if (isset($o['post'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['post']));
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $len = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $hd = [];
    foreach (explode("\n", substr($r, 0, $len)) as $l) if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $k = strtolower(trim($k)); $hd[$k] = isset($hd[$k]) ? $hd[$k] . ', ' . trim($v) : trim($v); }
    return [$code, $hd, substr($r, $len)];
};
$norm = fn(string $b) => preg_replace(['~<div class="sb-preview vo-bar".*?</style>~s',   // Hinweisleiste der Vorschau steht auf jeder Seite
    '/name="csrf-token" content="[^"]*"/', '/name="_csrf" value="[^"]*"/', '/\?v=\d+/', '/\d{2}:\d{2}/', '/nonce-[A-Za-z0-9+\/=]+/'], ['', '', '', '', '', ''], $b);
$hdr = fn(array $h) => array_diff_key($h, array_flip(['date', 'host', 'set-cookie', 'content-length', 'x-powered-by']));
$get('/login?as=' . $MEM, ['jar' => 'x']);
$get('/login?as=' . $SU, ['jar' => 'su']); $get('/login?as=' . $ADM, ['jar' => 'adm']); $get('/login?as=' . $OWN . '&ohne=1', ['jar' => 'o1']);
$get('/login?as=' . $OWN . '&vorschau=' . $mkrole([]), ['jar' => 'vor']);
$M2 = auth_create('gswm2' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole([]), 'Mitglied 2'); $get('/login?as=' . $M2, ['jar' => 'mem']);
$bad = [];
foreach (['' => 'Gast', 'mem' => 'Mitglied', 'adm' => 'Admin', 'su' => 'RootAdmin', 'o1' => 'Besitzerin ohne 2FA', 'vor' => 'Vorschau'] as $jar => $name) {
    foreach (['/ghostsky.php', '/atproto-cb.php'] as $p) {
        $o = $jar !== '' ? ['jar' => $jar] : [];
        [$c1, $h1, $b1] = $get($p, $o); [$c2, $h2, $b2] = $get($p . '?__unbekannt=1', $o);
        $b2 = str_replace(['%3F__unbekannt%3D1', '?__unbekannt=1'], '', $b2);
        // Besitzerin ohne 2FA-Anmeldung: ihr eigenes Konto – 404, aber mit ihrer Anmeldung im Menü
        if ($c1 !== 404 || $c2 !== 404 || ($jar !== 'o1' && ($norm($b1) !== $norm($b2) || $hdr($h1) != $hdr($h2)))) $bad[] = "$name $p ($c1/$c2)";
    }
    [$c] = $get('/ghostsky.php', ($jar !== '' ? ['jar' => $jar] : []) + ['post' => ['act' => 'home']]);
    [$c2] = $get('/ghostsky.php?__unbekannt=1', ($jar !== '' ? ['jar' => $jar] : []) + ['post' => ['act' => 'home']]);
    if ($c !== $c2 || $c !== 404) $bad[] = "$name POST $c/$c2";
}
t($bad === [], 'ohne Zugang: dieselbe Antwort wie eine unbekannte Adresse' . ($bad ? ' – ' . implode(', ', $bad) : ''));
[$c, $h, $b] = $get('/atproto-client.json');
t($c === 200 && !isset($h['set-cookie']) && json_decode($b, true)['client_id'] === 'https://site-test.de/atproto-client.json' && !str_contains($b, '"d"') && stripos($b, 'ghostsky') === false && stripos($b, 'bluesky') === false, 'Client-Angaben öffentlich, neutral, ohne privaten Schlüssel');
$get('/login?as=' . $OWN, ['jar' => 'own']);
[$c, $h, $b] = $get('/ghostsky.php', ['jar' => 'own']);
t($c === 200 && str_contains($b, 'id="gswList"') && str_contains($b, '@' . AF_HANDLE) && !str_contains($b, 'type="password"') && !str_contains($b, 'GEHEIM') && !preg_match('/<script(?![^>]*\b(src=|type="application\/json"))[^>]*>[^<]*gsw/i', $b) && !preg_match('~(Warning|Fatal error|Deprecated|Notice)</b>:~', $b), 'Besitzerin: Seite ohne Passwortfeld und ohne Token');
t(!is_file($root . '/assets/js/ghostsky-web.js') && !is_file($root . '/assets/css/ghostsky-web.css') && !preg_match('/CLOUD|US-Anbieter|type="checkbox"/', substr($b, (int)strpos($b, 'gsw-shell'), (int)strpos($b, 'id="gswLb"') - (int)strpos($b, 'gsw-shell'))), 'kein öffentliches Skript/Stil, keine US-Warnung, keine Zustimmung');
foreach (['stil' => 'text/css', 'skript' => 'text/javascript'] as $datei => $typ) {
    [$c1, $h1, $b1] = $get('/ghostsky.php?datei=' . $datei, ['jar' => 'own']);
    $ok = $c1 === 200 && str_starts_with($h1['content-type'], $typ) && strlen($b1) > 500;
    foreach (['', 'mem', 'su'] as $jar) { [$c2, , $b2] = $get('/ghostsky.php?datei=' . $datei, $jar !== '' ? ['jar' => $jar] : []); $ok = $ok && $c2 === 404 && !str_contains($b2, 'gsw'); }
    t($ok, '?datei=' . $datei . ' nur mit Zugang');
}
t($get('/ghostsky.php?datei=../x', ['jar' => 'own'])[0] === 404, 'nur feste Namen');
$audit = (int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
[$c] = $get('/ghostsky.php', ['jar' => 'own', 'post' => ['act' => 'switch'], 'headers' => ['Origin: http://boese.test']]);
$rows = json_encode($db->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC));
t($c === 403 && !str_contains($rows, 'ghostsky') && (int)$db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === $audit, 'abgelehntes Formular: kein Protokolleintrag mit Seitenname');
t(str_contains($h['content-security-policy'] ?? '', "img-src 'self' data: blob: https://cdn.bsky.app") && str_contains($h['cache-control'] ?? '', 'no-store'), 'CSP mit Bluesky-Rechnern nur hier, nicht zwischenspeichern');
[$c, , $b] = $get('/ghostsky.php', ['jar' => 'own', 'post' => ['act' => 'home']]);
t($c === 403, 'POST ohne CSRF-Token: 403');
preg_match('/name="csrf-token" content="([^"]+)"/', $get('/ghostsky.php', ['jar' => 'own'])[2], $m);
$post = fn(array $p) => $get('/ghostsky.php', ['jar' => 'own', 'post' => $p, 'headers' => ['X-CSRF-Token: ' . ($m[1] ?? ''), 'Origin: http://site-test.de']]);
[$c, $h, $b] = $post(['act' => 'home']);
$j = json_decode($b, true);
t($c === 200 && ($j['ok'] ?? false) && str_contains($j['items'], 'Grüße 🦊') && !str_contains($b, 'GEHEIM'), 'JSON-Aktion „home“');
[$c, $h] = $post(['act' => 'connect', 'handle' => AF_HANDLE2]);
t($c === 303 && str_starts_with($h['location'] ?? '', AF_AS . '/authorize?client_id='), 'Verbinden leitet zum Anmeldeserver');
$st = af_state(); $state = $st['par']['state']; $st['cfg']['who'] = AF_DID2; af_state($st);
[$c, $h] = $get('/atproto-cb.php?state=' . rawurlencode($state) . '&iss=' . rawurlencode(AF_AS) . '&code=CODE-OK', ['jar' => 'own']);
t($c === 303 && $h['location'] === 'ghostsky.php' && count(atpc_accounts($OWN)) === 2, 'Rücksprung verbindet');
[$c, , $b] = $get('/datenschutz.php', ['jar' => 'own']);
[$c2, , $b2] = $get('/datenschutz.php');
t(!str_contains($b, 'Verbinden und Zustimmung') && str_contains($b, 'GhostSky im Browser') && !str_contains($b2, 'GhostSky im Browser') && !str_contains($b2, 'ghostsky.php'), 'Datenschutz-Abschnitt nur für Berechtigte');
[, , $b] = $get('/index.php', ['jar' => 'own']); [, , $s] = $get('/search.php?q=GhostSky');
t(!str_contains($b, 'href="ghostsky.php"') && !str_contains($s, 'ghostsky.php') && $db->query("SELECT COUNT(*) FROM pages WHERE slug IN ('ghostsky.php','atproto-cb.php','atproto-client.json.php')")->fetchColumn() == 0, 'kein Menüpunkt, keine Suche, kein Seitenregister');
proc_terminate($proc); proc_close($proc);

echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN\n" : "Alle $n Tests bestanden\n");
exit($fails ? 1 : 0);
