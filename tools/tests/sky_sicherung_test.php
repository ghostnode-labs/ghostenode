<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Bluesky-Sicherung (inc/modules/sky_sicherung.php, inc/admin/sky_sicherung_card.php, tools/zusatz93.php).
 * Nur Attrappen: Namensverzeichnis und Bluesky-Server werden eingespritzt (für den echten curl-Weg ein kleiner Server auf 127.0.0.1),
 * selbst gebaute CAR-Dateien, nur example-Werte, Wegwerf-Ordner.
 *   php tools/tests/sky_sicherung_test.php             (SQLite)
 *   php tools/ci/my.php tools/tests/sky_sicherung_test.php
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$tmp = sys_get_temp_dir() . '/gnsksi-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent', 0700); mkdir($tmp . '/sich', 0700);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
putenv('GN_SKY_SICHERUNG_DIR=' . $tmp . '/sich');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/admin/nav.php';
require_once $root . '/inc/admin/ghostsky_tab.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function msg(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: get_class($e); } }
$dir = $tmp . '/sich';

// ---------------------------------------------------------------- Attrappen: CBOR, CID, CAR
require __DIR__ . '/lib/skys_fake.php';   // CBOR, CID, CAR

$DID = 'did:plc:' . str_repeat('a', 24);
$HANDLE = 'name.example.org';
$PDS = 'https://pds.example.org';
$IMG = "\x89PNG bild eins"; $VID = 'video zwei'; $IMG3 = 'avatar drei';
$recs = records(3, [
    'app.bsky.feed.like/3kbbbbbbbbbbb' => ['$type' => 'app.bsky.feed.like', 'createdAt' => 'x', 'subject' => ['uri' => 'at://x', 'cid' => 'y']],
    'app.bsky.feed.like/3kbbbbbbbbbbc' => ['$type' => 'app.bsky.feed.like', 'createdAt' => 'x', 'subject' => ['uri' => 'at://z', 'cid' => 'y']],
    'app.bsky.graph.follow/3kccccccccccc' => ['$type' => 'app.bsky.graph.follow', 'subject' => 'did:plc:' . str_repeat('b', 24), 'createdAt' => 'x'],
    'app.bsky.actor.profile/self' => ['$type' => 'app.bsky.actor.profile', 'displayName' => 'Beispiel <b>Name</b>', 'avatar' => ref($IMG3, 'image/jpeg')],
    'app.bsky.feed.post/3kzzzzzzzzzzz' => post('Mit <script>Bild</script> und Link', ['facets' => [['features' => [['uri' => 'https://example.org/a']]]],
        'embed' => ['$type' => 'app.bsky.embed.recordWithMedia', 'record' => ['record' => ['uri' => 'at://did:plc:q/app.bsky.feed.post/1', 'cid' => 'x']],
            'media' => ['images' => [['image' => ref($IMG, 'image/png'), 'alt' => 'ein Bild']]]], 'reply' => ['parent' => ['uri' => 'at://eltern', 'cid' => 'x']]]),
    'app.bsky.feed.post/3kzzzzzzzzzzy' => post('Video', ['embed' => ['$type' => 'app.bsky.embed.video', 'video' => ref($VID, 'video/mp4')]]),
]);
$BLOBS = [blobcid($IMG) => $IMG, blobcid($VID) => $VID, blobcid($IMG3) => $IMG3];

// ---------------------------------------------------------------- Attrappen: Netz
$W = ['rev' => '3kaaaaaaaaaa2', 'car' => null, 'blobs' => $BLOBS, 'list' => null, 'calls' => [], 'code' => [], 'hdr' => [], 'clock' => 1000.0, 'cost' => 0.0];
$setRepo = function (array $r, string $rev, array $opt = []) use (&$W, $DID) { $W['rev'] = $rev; $W['car'] = mkcar($r, $DID, $rev, $opt); };
$setRepo($recs, '3kaaaaaaaaaa2');
$json = fn(array $d, int $code = 200) => ['code' => $code, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode($d)];
$GLOBALS['__net_resolve'] = fn(string $h) => $h === 'intern.example.org' ? ['10.0.0.8'] : ($h === 'mix.example.org' ? ['93.184.216.34', '127.0.0.1'] : ['93.184.216.34']);
$W['pds'] = $PDS;
$GLOBALS['__atp_dns'] = fn(string $name) => $name === '_atproto.' . $HANDLE ? ['did=' . $DID] : [];
$GLOBALS['__net_http'] = function (string $m, string $url) use (&$W, $DID, $HANDLE, $json) {
    if ($url === 'https://plc.directory/' . $DID) return $json(['id' => $DID, 'alsoKnownAs' => ['at://' . $HANDLE], 'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => $W['pds']]]]);
    if (str_contains($url, '/xrpc/com.atproto.repo.getRecord')) return $json(['value' => ['displayName' => 'Beispiel <b>Name</b>']]);
    return ['code' => 404, 'headers' => [], 'body' => ''];
};
$GLOBALS['__sky_http'] = function (string $url) use (&$W, $json) {
    $W['calls'][] = $url; $W['clock'] += $W['cost'];
    $p = parse_url($url); parse_str($p['query'] ?? '', $q);
    $m = basename($p['path']);
    if (!empty($W['code'][$m])) { $c = array_shift($W['code'][$m]); if ($c !== 200) return ['code' => $c, 'headers' => $W['hdr'], 'body' => '']; }
    if ($m === 'com.atproto.sync.getLatestCommit') return $json(['cid' => 'x', 'rev' => $W['rev']]);
    if ($m === 'com.atproto.sync.getRepo') return ['code' => 200, 'headers' => [], 'body' => $W['car']];
    if ($m === 'com.atproto.sync.listBlobs') {   // je Seite zwei
        $all = $W['list'] ?? array_keys($W['blobs']); $from = (int)($q['cursor'] ?? 0);
        return $json(['cids' => array_slice($all, $from, 2)] + ($from + 2 < count($all) ? ['cursor' => (string)($from + 2)] : []));
    }
    if ($m === 'com.atproto.sync.getBlob') return isset($W['blobs'][$q['cid']]) ? ['code' => 200, 'headers' => [], 'body' => $W['blobs'][$q['cid']]] : ['code' => 404, 'headers' => [], 'body' => ''];
    return ['code' => 404, 'headers' => [], 'body' => ''];
};
$calls = function (string $needle) use (&$W) { return count(array_filter($W['calls'], fn($u) => str_contains($u, $needle))); };
$slept = [];
$GLOBALS['__skys_clock'] = function () use (&$W) { return $W['clock']; };
$GLOBALS['__skys_sleep'] = function (float $s) use (&$W, &$slept) { $slept[] = $s; $W['clock'] += $s; };
$GLOBALS['__skys_free'] = 500 * 1073741824;
$NOW = gmmktime(14, 30, 0, 1, 10, 2027);
$GLOBALS['__skys_now'] = $NOW;

// ---------------------------------------------------------------- CID, CBOR
t(skys_cid_str(cidbin('', 0x55)) === 'bafkreihdwdcefgh4dqkjv67uzcmw7ojee6xedzdetojuzjevtenxquvyku' && skys_blob_digest('bafkreihdwdcefgh4dqkjv67uzcmw7ojee6xedzdetojuzjevtenxquvyku') === hash('sha256', '', true), 'CID: bekannter Wert (leere Datei), hin und zurück');
t(skys_blob_digest('../../etc/passwd') === '' && skys_blob_digest(skys_cid_str(cidbin('x'))) === '' && skys_blob_digest('b' . str_repeat('A', 58)) === '' && skys_blob_digest(blobcid('x') . "\n") === '', 'Blob-CID: Pfade, dag-cbor, falsche Schreibweise abgelehnt');
t(skys_cbor(cb(['a' => [1, -5, 300, 70000, true, null, 'ü']])) === ['a' => [1, -5, 300, 70000, true, null, 'ü']], 'CBOR: Grundwerte');
$bad = ['zu tief' => str_repeat("\x81", 5000) . "\x01", 'zu tief (Zuordnung)' => str_repeat("\xa1\x61a", 100) . "\x01", 'riesige Textlänge' => "\x7b\x7f\xff\xff\xff\xff\xff\xff\xff", 'riesige Liste' => "\x9a\xff\xff\xff\xff",
    'riesige Zuordnung' => "\xbb\xff\xff\xff\xff\xff\xff\xff\xff", 'unbestimmte Länge' => "\x9f\x01\xff", 'fremde Kennzeichnung' => "\xc1\x01", 'CID ohne führende 0' => "\xd8\x2a\x42\x01\x71", 'Schlüssel keine Zeichenkette' => "\xa1\x01\x02",
    'abgeschnitten' => "\x62a", 'Rest dahinter' => "\x01\x01", 'leer' => '', 'zu viele Werte' => "\x9a" . pack('N', 300000) . str_repeat("\x01", 300000)];
$ok = true; foreach ($bad as $was => $b) if (msg(fn() => skys_cbor($b)) === '') { $ok = false; echo "  angenommen: $was\n"; }
t($ok, 'CBOR: Tiefe, Längen und unerlaubte Formen abgelehnt (' . count($bad) . ')');

// ---------------------------------------------------------------- CAR
$car = function (string $bytes, string $did) use ($tmp) { file_put_contents("$tmp/x.car", $bytes); return skys_car_check("$tmp/x.car", $did); };
$i = $car($W['car'], $DID);
t($i['rev'] === '3kaaaaaaaaaa2' && $i['posts'] === 5 && $i['likes'] === 2 && $i['follows'] === 1 && $i['n'] === 9 && count($i['blobs']) === 3, 'CAR: Zahlen und Blobs aus dem Baum (mit Unterbäumen)');
$flip = $W['car']; $p = strpos($flip, 'Beitrag 1'); $flip[$p] = 'X';
t(str_contains(msg(fn() => $car($flip, $DID)), 'Prüfsumme'), 'CAR: veränderter Block verworfen');
t(str_contains(msg(fn() => $car($W['car'], 'did:plc:' . str_repeat('b', 24))), 'nicht zum eingetragenen Konto'), 'CAR: fremde DID verworfen');
t(msg(fn() => $car(substr($W['car'], 0, -5), $DID)) !== '' && msg(fn() => $car('', $DID)) !== '' && msg(fn() => $car('<html>Fehler</html>', $DID)) !== '', 'CAR: abgeschnitten, leer, Fehlerseite verworfen');
t(str_contains(msg(fn() => $car(mkcar($recs, $DID, '3kaaaaaaaaaa2', ['drop' => 'Beitrag 2']), $DID)), 'fehlt ein Block'), 'CAR: fehlender Datensatz verworfen');
t(msg(fn() => $car(mkcar($recs, $DID, '3kaaaaaaaaaa2', ['version' => 2]), $DID)) !== '', 'CAR: falsche Version verworfen');
t(msg(fn() => $car(vi(100000) . str_repeat('a', 100000), $DID)) !== '' && msg(fn() => $car(substr($W['car'], 0, 1 + ord($W['car'][0])) . vi(2000000000) . 'x', $DID)) !== '' && msg(fn() => $car(str_repeat("\xff", 20), $DID)) !== '', 'CAR: böswillige Längen abgelehnt, ohne Speicher zu füllen');

// ---------------------------------------------------------------- Konten + Rechte
$mkrole = function (array $perms) { $db = site_db(); $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['SksT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$db = site_db();
foreach (['server_stepup' => '0', 'discord_nsfw_off' => '', 'maintenance' => '0'] as $k => $v) set_setting($k, $v);
$login = function (int $uid, bool $tfa = true) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; test_2fa_off(); if ($tfa) test_2fa_session($uid); return current_user(true); };
$first = auth_create('sksown' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
$OWN = (int)(auth_account()['id'] ?? $first);
$SU = auth_create('skssu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'RootAdmin');
$ADM = auth_create('sksadm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'Admin');
$MEM = auth_create('sksmem' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access']), 'Mitglied');
file_put_contents(SV_SUPERUSERS_FILE, '@' . user_load($SU)['username'] . "\n");
$logged = fn(string $was) => count(array_filter(skys_log_list(), fn($x) => $x['was'] === $was));   // eigene Liste (nur in der Karte)
$protokoll = fn() => [(int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn(), (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM event_log')->fetchColumn(), (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM admin_audit')->fetchColumn()];
$protStart = $protokoll();
$post = fn(array $in) => admin_skys_post($in);
$confirm = fn() => admin_skys_post(['befehl' => 'klein_ok', 'stand' => (string)(skys_newest()['zeit'] ?? '')]);
$view = function () { ob_start(); admin_gsky_view(); return ob_get_clean(); };
$actions = [['befehl' => 'pruefen', 'konto' => $HANDLE], ['befehl' => 'uebernehmen', 'did' => $DID], ['befehl' => 'an'], ['befehl' => 'aus'], ['befehl' => 'jetzt'], ['befehl' => 'grenze', 'limit_gb' => '1'],
    ['befehl' => 'klein_ok'], ['befehl' => 'loeschen', 'ja' => '1'], ['befehl' => 'laden_car'], ['befehl' => 'laden_json'],
    ['befehl' => 'w_pruefen', 'konto' => 'zwei.example.org'], ['befehl' => 'w_uebernehmen', 'did' => 'did:plc:' . str_repeat('c', 24)], ['befehl' => 'alles_loeschen', 'ja' => '1'], ['befehl' => 'optionen', 'konto_id' => str_repeat('a', 24)]];
$nothing = function () use ($dir, $post, $actions) { foreach ($actions as $a) if ($post($a) !== '') return false; return !glob("$dir/*") && !glob("$dir/repo/*"); };

unset($_SESSION['auth']); current_user(true);
t(!skys_owner(null) && skys_cards(null) === '' && $nothing(), 'Gast: keine Karte, keine Aktion');
foreach (['Mitglied' => $MEM, 'Admin (system.manage, 2FA)' => $ADM, 'RootAdmin (2FA)' => $SU] as $who => $uid) {
    $login($uid); $h = $view(); $before = $protokoll();
    t(!skys_may(current_user()) && skys_cards(current_user()) === '' && !str_contains($h, 'Bluesky-Sicherung') && !str_contains($h, 'skys_do') && $nothing() && $protokoll() === $before && skys_log_list() === [], "$who: nichts sichtbar, jede Aktion still verworfen, kein Protokoll-Eintrag");
}
$login($OWN);
t(skys_may(current_user()) && str_contains($view(), 'Bluesky-Sicherung') && str_contains($view(), 'Direktnachrichten und private Einstellungen sind nicht dabei'), 'Besitzerin: Karte im GhostSky-Reiter, auch ohne GhostSky-Einrichtung');
t(skys_cards(['preview' => 5] + current_user()) === '' && !skys_may(['preview' => 5] + current_user()), '„Ansicht als Rolle“: nichts');
$GLOBALS['__log_admin_ctx'] = true; t(!skys_may(current_user()), 'nie aus der Admin-App'); unset($GLOBALS['__log_admin_ctx']);
$login($OWN, false);
t(!skys_may(current_user()) && str_contains(skys_cards(current_user()), 'disabled') && $post(['befehl' => 'pruefen', 'konto' => $HANDLE]) === '' && !glob("$dir/*"), 'Besitzerin ohne 2FA-Anmeldung: Knöpfe aus, Aktion verworfen');
$login($OWN);

// ---------------------------------------------------------------- Konto eintragen
t(msg(fn() => $post(['befehl' => 'pruefen', 'konto' => 'gibtsnicht.example.org'])) !== '' && msg(fn() => $post(['befehl' => 'uebernehmen', 'did' => $DID])) !== '', 'unbekannter Handle; Übernehmen ohne Prüfen abgelehnt');
$post(['befehl' => 'pruefen', 'konto' => '@' . $HANDLE]);
$h = skys_cards(current_user());
t(skys_cfg()['an'] === false && str_contains($h, $DID) && str_contains($h, 'Beispiel &lt;b&gt;Name&lt;/b&gt;') && !str_contains($h, '<b>Name'), 'Prüfen: DID und Anzeigename zur Bestätigung (maskiert), noch nicht an');
t(msg(fn() => $post(['befehl' => 'uebernehmen', 'did' => 'did:plc:' . str_repeat('b', 24)])) !== '', 'andere DID als geprüft: abgelehnt');
$a = $logged('Eingeschaltet');
$post(['befehl' => 'uebernehmen', 'did' => $DID]);
t(skys_cfg()['an'] === true && skys_cfg()['did'] === $DID && skys_request_pending() !== null && $logged('Eingeschaltet') === $a + 1, 'Übernehmen: an, Auftrag, eigene Liste');

// ---------------------------------------------------------------- erster Lauf
$line = skys_run(false);
$st = skys_stand(); $s = skys_stands();
t($line === 'gesichert' && count($s) === 1 && count(glob("$dir/blobs/b*")) === 3 && $st['fehler'] === '' && $st['letzter_ok'] === $NOW && $st['offen'] === 0 && skys_request_pending() === null, 'erster Lauf: CAR + 3 Blobs, Auftrag weg (' . $line . ' ' . $st['fehler'] . ')');
$modes = array_map(fn($f) => fileperms($f) & 0777, array_merge(glob("$dir/repo/*"), glob("$dir/blobs/*"), glob("$dir/*.json")));
t(array_unique($modes) === [0600] && (fileperms("$dir/repo") & 0777) === 0700 && !glob("$dir/{,repo/,blobs/}.tmp-*", GLOB_BRACE), 'Dateien 0600, Ordner 0700, keine Reste');
t($calls('listBlobs') === 2 && $calls('getBlob') === 3 && array_sum($slept) >= strlen($W['car']) / SKYS_RATE, 'Blobliste seitenweise, nacheinander, gedrosselt');
$W['calls'] = [];
t(skys_run(false) === '' && $W['calls'] === [], 'ohne Auftrag tut der Auftrags-Lauf nichts');
$line = skys_run(true);
t($line === 'gesichert' && $calls('getRepo') === 0 && $calls('getBlob') === 0 && count(skys_stands()) === 1, 'unveränderte rev: kein neues CAR, vorhandene Blobs nicht noch einmal');
$h = skys_cards(current_user());
t(preg_match('/Beiträge:<\/span> <b data-no-i18n>5</', $h) === 1 && preg_match('/Likes:<\/span> <b data-no-i18n>2</', $h) === 1 && preg_match('/Bilder und Videos:<\/span> <b data-no-i18n>3</', $h) === 1
    && str_contains($h, 'Jetzt sichern') && str_contains($h, '>Aus</button>') && str_contains($h, 'Neuestes CAR') && substr_count($h, '<script') === 2 && str_contains($h, 'class="gn-dict-extra"') && !str_contains($h, 'type="password"'), 'Karte: Zahlen, Knöpfe, Übersetzungen nur hier');

// ---------------------------------------------------------------- Echtheit: Fehler lassen den letzten guten Stand
$later = function (int $s = 86400) { $GLOBALS['__skys_now'] += $s; };
$good = skys_newest()['base']; $goodHash = hash_file('sha256', $good . '.car');
$later(); $setRepo($recs + ['app.bsky.feed.post/3kd' => post('neu')], '3kaaaaaaaaaa3');
$p = strpos($W['car'], 'Beitrag 1'); $W['car'][$p] = 'X';
$line = skys_run(true);
t(str_starts_with($line, 'Fehler') && count(skys_stands()) === 1 && hash_file('sha256', $good . '.car') === $goodHash && str_contains(skys_stand()['fehler'], 'Prüfsumme') && skys_stand()['letzter_ok'] < skys_now() && !glob("$dir/repo/.tmp-*"), 'manipulierte CAR verworfen, alter Stand bleibt, Fehler gemerkt');
t(str_contains(skys_cards(current_user()), 'Prüfsumme'), 'Karte zeigt den Fehler');
$setRepo($recs, '3kaaaaaaaaaa3', ['did' => 'did:plc:' . str_repeat('b', 24)]);
t(str_starts_with(skys_run(true), 'Fehler') && count(skys_stands()) === 1, 'Commit mit fremder DID: verworfen');
$W['code'] = ['com.atproto.sync.getRepo' => [500]]; $setRepo($recs, '3kaaaaaaaaaa3');
t(str_contains(skys_run(true), 'Antwort 500') && count(skys_stands()) === 1, 'Server-Fehler: alter Stand bleibt');
$new = 'viertes Bild'; $withNew = $recs + ['app.bsky.feed.post/3ke' => post('x', ['embed' => ['images' => [['image' => ref($new, 'image/png'), 'alt' => '']]]])];
$setRepo($withNew, '3kaaaaaaaaaa4'); $W['blobs'][blobcid($new)] = 'FALSCHER INHALT';
$line = skys_run(true);
t(str_starts_with($line, 'Fehler') && !is_file("$dir/blobs/" . blobcid($new)) && skys_stand()['offen'] === 1 && count(skys_stands()) === 2 && !glob("$dir/blobs/.tmp-*"), 'manipulierter Blob verworfen, Fehler gemerkt');
$W['blobs'][blobcid($new)] = $new;
t(skys_run(true) === 'gesichert' && is_file("$dir/blobs/" . blobcid($new)) && skys_stand()['fehler'] === '', 'nächster Lauf holt ihn nach');
$setRepo($recs, '3kaaaaaaaaaa2');
t(str_contains(skys_run(true), 'älteren Stand'), 'älterer Stand vom Server wird nicht übernommen');
$gone = blobcid('gibt es nicht mehr'); $W['list'] = array_merge(array_keys($W['blobs']), [$gone, '../../boese', 'bafy']);
$setRepo($withNew, '3kaaaaaaaaaa4');
t(skys_run(true) === 'gesichert' && skys_stand()['fehlend'] === 1 && $calls('boese') === 0 && !is_file("$dir/boese"), 'beim Server fehlender Blob = Hinweis; Pfad-Angaben in der Liste werden ignoriert');
$W['list'] = null;

// ---------------------------------------------------------------- Schrumpf-Schutz
$later(40 * 86400); $lastGood = skys_newest()['zeit'];
$setRepo(records(1), '3kaaaaaaaaaa5'); $W['blobs'] = [];
t(skys_run(true) === 'gesichert' && isset(skys_stands()[$lastGood]) && skys_newest()['zeit'] !== $lastGood && skys_stand()['geschrumpft'] === true, 'weniger als die Hälfte: Warnung, der letzte gute Stand (auch > 30 Tage) bleibt');
$keep = array_keys(skys_stands()); $n0 = count($keep);
t(str_contains(skys_cards(current_user()), 'Ältere Stände werden deshalb nicht gelöscht'), 'Karte warnt');
$later(100 * 86400); $setRepo([], '3kaaaaaaaaaa6');
t(skys_run(true) === 'gesichert' && !array_diff($keep, array_keys(skys_stands())) && count(skys_stands()) === $n0 + 1 && count(glob("$dir/blobs/b*")) === 4 && skys_stand()['geschrumpft'], 'leeres Konto löscht nie ältere Stände oder Blobs');
$later(500 * 86400); $confirm();
t($n0 > 1 && skys_run(false) === 'gesichert' && !skys_stand()['geschrumpft'] && count(skys_stands()) === 1, 'erst die Bestätigung „Das war Absicht“ gibt das Aufräumen wieder frei');

// ---------------------------------------------------------------- Aufbewahrung
$post(['befehl' => 'loeschen', 'ja' => '1']);
t(!glob("$dir/repo/*") && !glob("$dir/blobs/*") && !is_file("$dir/stand.json") && !is_file("$dir/einstellungen.json") && $logged('Gelöscht') === 1, 'Löschen: alles weg, Eintrag in der eigenen Liste');
$enable = function () use ($post, $HANDLE, $DID) { $post(['befehl' => 'pruefen', 'konto' => $HANDLE]); $post(['befehl' => 'uebernehmen', 'did' => $DID]); };
$W['blobs'] = $BLOBS; $GLOBALS['__skys_now'] = $NOW; $setRepo($recs, '3kaaaaaaaaaa2'); $enable(); skys_run(false);
$meta = (string)file_get_contents(skys_newest()['base'] . '.json'); $bytes = (string)file_get_contents(skys_newest()['base'] . '.car');
$fake = function (int $t, array $blobs = []) use ($dir, $meta, $bytes) { $b = "$dir/repo/" . gmdate('Ymd-His', $t); file_put_contents("$b.car", $bytes); file_put_contents("$b.json", json_encode(['blobs' => $blobs] + json_decode($meta, true))); return gmdate('Ymd', $t); };
$onlyOld = blobcid('nur im alten Stand'); file_put_contents("$dir/blobs/$onlyOld", 'nur im alten Stand');
$at = fn(string $d) => strtotime($d . ' 12:00:00 UTC');
foreach (['2025-11-15', '2026-01-20', '2026-02-03', '2026-02-27', '2026-06-01', '2026-06-30', '2026-12-05', '2026-12-20'] as $d) $fake($at($d), $d === '2026-01-20' ? [$onlyOld] : []);
$st = skys_stand(); skys_prune($st);
$days = array_map(fn($z) => substr((string)$z, 0, 8), array_keys(skys_stands()));
t($days === ['20260227', '20260630', '20261220', '20270110'], 'Aufbewahrung: 30 Tage + je Monat einer für 12 Monate (' . implode(' ', $days) . ')');
t(is_file("$dir/blobs/$onlyOld") && ($st['unbenutzt'][$onlyOld] ?? 0) === $NOW, 'unbenutzter Blob bleibt, Frist beginnt');
$later(89 * 86400); skys_prune($st); $kept = is_file("$dir/blobs/$onlyOld");
$later(2 * 86400); skys_prune($st);
t($kept && !is_file("$dir/blobs/$onlyOld") && count(glob("$dir/blobs/b*")) === 3, 'erst nach 90 Tagen gelöscht; gebrauchte bleiben');
t(count(skys_stands()) >= 1, 'der neueste Stand bleibt immer, auch wenn alt');
file_put_contents("$dir/blobs/$onlyOld", 'x'); file_put_contents(skys_newest()['base'] . '.json', 'kaputt'); $st['unbenutzt'] = [$onlyOld => 1]; skys_prune($st);
t(is_file("$dir/blobs/$onlyOld"), 'unlesbares Beiwerk: keine Blobs anfassen');

// ---------------------------------------------------------------- Grenzen
$fresh = function () use ($post, $enable, &$W, $setRepo, $recs, $BLOBS, $NOW) { $post(['befehl' => 'loeschen', 'ja' => '1']); $GLOBALS['__skys_now'] = $NOW; $W['blobs'] = $BLOBS; $W['calls'] = []; $W['code'] = []; $W['hdr'] = []; $W['cost'] = 0.0; $setRepo($recs, '3kaaaaaaaaaa2'); $enable(); };
$fresh(); $GLOBALS['__skys_max_blob'] = strlen($VID);
t(skys_run(false) === 'gesichert' && skys_stand()['zu_gross'] === 2 && count(glob("$dir/blobs/b*")) === 1 && !glob("$dir/blobs/.tmp-*"), 'zu große Einzeldateien werden ausgelassen und gezählt');
unset($GLOBALS['__skys_max_blob']);
$fresh(); $GLOBALS['__skys_max_car'] = 100;
t(str_contains(skys_run(false), 'größer als erlaubt') && !skys_stands() && !glob("$dir/repo/.tmp-*"), 'CAR-Grenze');
unset($GLOBALS['__skys_max_car']);
$fresh(); $GLOBALS['__skys_free'] = SKYS_FREE_MIN + 1000;
t(str_contains(skys_run(false), '10 GB') && $calls('getRepo') === 0, 'zu wenig Platz: gar nicht erst laden');
$GLOBALS['__skys_free'] = 500 * 1073741824;
$fresh(); $post(['befehl' => 'grenze', 'limit_gb' => '1']);
@mkdir("$dir/blobs", 0700); $fh = fopen("$dir/blobs/gross", 'w'); ftruncate($fh, 1073741824); fclose($fh);
t(str_contains(skys_run(false), 'Speichergrenze') && count(skys_stands()) === 1 && count(glob("$dir/blobs/b*")) === 0, 'Gesamtgrenze: der Stand darf kurz darüber, Bilder und Videos stoppen');
unlink("$dir/blobs/gross");
foreach (['0', '-1', '5000', '1.5', 'x'] as $g) if (msg(fn() => $post(['befehl' => 'grenze', 'limit_gb' => $g])) === '') t(false, "Grenze $g angenommen");
t(skys_cfg()['limit_gb'] === 1, 'ungültige Grenzen abgelehnt');

// ---------------------------------------------------------------- Abbruch und Fortsetzen
$fresh(); $W['cost'] = 700.0;   // jeder Abruf „dauert“ 700 s, Zeitgrenze 1800 s
$line = skys_run(false);
$req = skys_request_pending();
t(str_contains($line, 'Zeitgrenze') && count(skys_stands()) === 1 && ($req['grund'] ?? '') === 'weiter' && $req['nicht_vor'] === $NOW + SKYS_RESUME && !glob("$dir/blobs/.tmp-*"), 'Zeitgrenze: sauber beendet, Fortsetzen vorgemerkt (' . $line . ')');
t(skys_run(false) === '', 'vor „nicht_vor“ passiert nichts');
$W['cost'] = 0.0; $later(SKYS_RESUME + 1); $W['calls'] = [];
t(skys_run(false) === 'gesichert' && count(glob("$dir/blobs/b*")) === 3 && $calls('getRepo') === 0 && skys_request_pending() === null, 'Fortsetzen: nur das Fehlende');
$fresh(); $W['code'] = ['com.atproto.sync.getBlob' => [429]]; $W['hdr'] = ['retry-after' => '7']; $slept = [];
t(skys_run(false) === 'gesichert' && in_array(7.0, array_map('floatval', $slept), true), '429 mit kurzer Wartezeit: warten und wiederholen');
$fresh(); $W['code'] = ['com.atproto.sync.getBlob' => [429]]; $W['hdr'] = ['retry-after' => '3600'];
$line = skys_run(false);
t(str_contains($line, 'bremst') && skys_request_pending()['nicht_vor'] === $NOW + 3600 && count(glob("$dir/blobs/b*")) === 0, '429 mit langer Wartezeit: aufhören und erst danach weiter');
t(skys_retry_after(['ratelimit-reset' => (string)($NOW + 50)]) === 50 && skys_retry_after(['retry-after' => '999999999']) === 86400, 'Wartezeit aus ratelimit-reset, höchstens ein Tag');
$night = (new DateTimeImmutable('2027-01-11 03:30', new DateTimeZone('Europe/Berlin')))->getTimestamp();
$noon = (new DateTimeImmutable('2027-01-11 12:25', new DateTimeZone('Europe/Berlin')))->getTimestamp();
t(skys_quiet_until($night) === $night + 95 * 60 && skys_quiet_until($noon) === $noon + 25 * 60 && skys_quiet_until($NOW) === $NOW, 'Fortsetzen nie nachts 02:30–05:00 und nicht um 12:30');
$fresh(); $h = skys_lock();
t(skys_run(true) === 'läuft schon' && skys_running(), 'nie zwei Läufe gleichzeitig');
t(msg(fn() => $post(['befehl' => 'loeschen'])) !== '' && str_contains($post(['befehl' => 'loeschen', 'ja' => '1']), 'abgebrochen') && is_file("$dir/loeschen") && is_file("$dir/einstellungen.json"), 'Löschen während eines Laufs: Häkchen nötig, wird vorgemerkt');
flock($h, LOCK_UN); fclose($h);
t(skys_run(false) === 'Sicherung gelöscht' && !glob("$dir/*"), 'und dann vom Dienst ausgeführt');
$fresh(); $inner = $GLOBALS['__sky_http'];
$GLOBALS['__sky_http'] = function (string $url) use ($inner, $post) { if (str_contains($url, 'listBlobs')) $post(['befehl' => 'aus']); return $inner($url); };
t(skys_run(false) === 'abgebrochen' && count(glob("$dir/blobs/b*")) === 0 && skys_request_pending() === null, '„Aus“ bricht den laufenden Lauf ab');
$GLOBALS['__sky_http'] = $inner;
t($logged('Ausgeschaltet') === 1 && msg(fn() => $post(['befehl' => 'jetzt'])) !== '' && skys_run(true) === '', 'ausgeschaltet: kein Lauf');

// ---------------------------------------------------------------- SSRF
foreach (['private Adresse' => 'https://intern.example.org', 'gemischte Adressen' => 'https://mix.example.org', 'IP direkt' => 'https://127.0.0.1', 'ohne https' => 'http://pds.example.org', 'fremder Port' => 'https://pds.example.org:8443', 'Metadaten-IP' => 'https://169.254.169.254'] as $was => $bad) {
    $fresh(); $W['pds'] = $bad; $W['calls'] = [];
    $line = skys_run(false);
    t(str_starts_with($line, 'Fehler') && $W['calls'] === [] && !skys_stands(), "PDS abgelehnt: $was");
    $W['pds'] = $PDS;
}
$fresh(); $GLOBALS['__sky_http'] = fn(string $url) => str_contains($url, 'getRepo') ? ['code' => 302, 'headers' => ['location' => 'https://intern.example.org/x'], 'body' => ''] : $inner($url);
t(str_contains(skys_run(false), 'abgelehnt') && !skys_stands(), 'Weiterleitung ins interne Netz abgelehnt');
$GLOBALS['__sky_http'] = $inner;
$fresh(); $GLOBALS['__sky_http'] = fn(string $url) => str_contains($url, 'listBlobs') ? $json(['cids' => [blobcid('a')], 'cursor' => 'immer']) : $inner($url);
t(str_contains(skys_run(false), 'endet nicht'), 'endlose Blobliste bricht ab');
$GLOBALS['__sky_http'] = $inner;

// ---------------------------------------------------------------- Herunterladen
$fresh(); skys_run(false);
$get = function (string $w) { [$head, $emit] = skys_download($w); $o = ''; $emit(function (string $d) use (&$o) { $o .= $d; }); return [$head, $o]; };
[$head, $body] = $get('car');
t($body === $W['car'] && in_array('X-Content-Type-Options: nosniff', $head, true) && in_array('Cache-Control: private, no-store', $head, true) && (bool)preg_grep('/^Content-Disposition: attachment; filename="bluesky-sicherung-name\.example\.org-\d{8}\.car"$/', $head), 'CAR: Inhalt, attachment, nosniff, privat');
[$head, $body] = $get('json');
$j = json_decode($body, true);
$bild = array_values(array_filter((array)$j, fn($p) => str_starts_with($p['text'], 'Mit <script>')))[0] ?? [];
t(is_array($j) && count($j) === 5 && ($bild['links'] ?? []) === ['https://example.org/a'] && ($bild['medien'][0]['datei'] ?? '') === 'blobs/' . blobcid($IMG) && $bild['medien'][0]['beschreibung'] === 'ein Bild'
    && $bild['antwort_auf'] === 'at://eltern' && $bild['zitat'] === 'at://did:plc:q/app.bsky.feed.post/1' && $bild['zeit'] === '2027-01-01T12:00:00Z' && str_starts_with($bild['uri'], "at://$DID/app.bsky.feed.post/"), 'lesbare Fassung: Text, Zeit, Links, Bilder, Verweise');
t(count(preg_grep('/attachment; filename="beitraege-name\.example\.org-\d{8}\.json"/', $head)) === 1, 'JSON als Anhang');
foreach (['laden_../../etc', 'laden_', 'laden_json/..', 'x'] as $c) if (msg(fn() => $post(['befehl' => $c, 'datei' => '../../x'])) === '') t(false, "Befehl $c angenommen");
$fresh(); $setRepo($recs + ['app.bsky.feed.post/3kq' => post('schief', ['facets' => [new SkysCid(cidbin('q'))]])], '3kaaaaaaaaaa2'); skys_run(false);
t(count((array)json_decode($get('json')[1], true)) === 6, 'schief geformter Datensatz: lesbare Fassung bleibt gültiges JSON');
$fresh(); skys_run(false);
$GLOBALS['__sky_http'] = function () { throw new TypeError('unerwartet'); }; $later(); skys_run(true);
t(str_contains(skys_stand()['fehler'], 'Unerwarteter Fehler'), 'unerwartete Fehler erscheinen in der Karte');
$GLOBALS['__sky_http'] = $inner; skys_run(true);
t(msg(fn() => skys_download('../x')) !== '', 'Herunterladen ohne Pfad-Angaben: nur „car“ oder „json“');
$a = $logged('Heruntergeladen: CAR'); $post(['befehl' => 'laden_car']);
t($logged('Heruntergeladen: CAR') === $a + 1 && !str_contains(setting(SKYS_LOG), 'did:') && !str_contains(setting(SKYS_LOG), 'example') && str_contains(skys_cards(current_user()), 'Heruntergeladen: CAR'), 'Herunterladen in der eigenen Liste, ohne Inhalte, in der Karte sichtbar');

// ---------------------------------------------------------------- anderes Konto
$GLOBALS['__atp_dns'] = fn(string $name) => ['did=did:plc:' . str_repeat('c', 24)];
$o = $GLOBALS['__net_http'];
$GLOBALS['__net_http'] = fn(string $m, string $u) => str_starts_with($u, 'https://plc.directory/') ? $json(['id' => 'did:plc:' . str_repeat('c', 24), 'alsoKnownAs' => ['at://zwei.example.org'], 'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => $PDS]]]) : $o($m, $u);
t(str_contains(msg(fn() => $post(['befehl' => 'pruefen', 'konto' => 'zwei.example.org'])), 'anderen Kontos') && skys_cfg()['did'] === $DID, 'ein zweites Konto erst nach dem Löschen');
$GLOBALS['__net_http'] = $o;

// ---------------------------------------------------------------- M1: Schrumpf-Schutz übersteht Abbruch und fehlende stand.json
$GLOBALS['__atp_dns'] = fn(string $name) => $name === '_atproto.' . $HANDLE ? ['did=' . $DID] : [];
$threeGood = function () use ($fresh, $setRepo, $recs, $later, &$W, $BLOBS) {
    $fresh(); skys_run(false);
    foreach (['3kaaaaaaaaaa3' => 'x', '3kaaaaaaaaaa4' => 'y'] as $rev => $x) { $later(40 * 86400); $setRepo($recs + ["app.bsky.feed.post/3k$x" => post($x)], $rev); skys_run(true); }
    $later(); $setRepo([], '3kaaaaaaaaaa5'); $W['blobs'] = [];
    return array_keys(skys_stands());
};
$survives = function (array $good) use ($later): bool {
    skys_run(true); $later(200 * 86400); skys_run(true); $later(100 * 86400); skys_run(true);
    return !array_diff($good, array_keys(skys_stands())) && count(glob($GLOBALS['dir'] . '/blobs/b*')) === 3 && skys_stand()['geschrumpft'];
};
$GLOBALS['dir'] = $dir;
if (function_exists('pcntl_fork') && function_exists('posix_kill')) {
    $good = $threeGood();
    $inner2 = $GLOBALS['__sky_http'];
    $GLOBALS['__sky_http'] = function (string $url) use ($inner2) { if (str_contains($url, 'listBlobs')) posix_kill(posix_getpid(), 9); return $inner2($url); };
    $pid = pcntl_fork();
    if ($pid === 0) { skys_run(true); exit(0); }
    pcntl_waitpid($pid, $status);
    $GLOBALS['__sky_http'] = $inner2;
    t(count($good) === 3 && pcntl_wifsignaled($status) && count(skys_stands()) === 4 && $survives($good), 'M1: hart beendet bei listBlobs – alle 4 Stände und 3 Blobs bleiben');
} else t(false, 'M1: pcntl fehlt');
foreach (['fehlt' => null, 'ist kaputt' => '{"letzter_'] as $was => $content) {
    $good = $threeGood(); skys_run(true);
    $content === null ? unlink("$dir/stand.json") : file_put_contents("$dir/stand.json", $content);
    $later(40 * 86400);
    t($survives($good), "M1: stand.json $was – der größte vorhandene Stand ist der Maßstab, nichts wird gelöscht");
}
$good = $threeGood(); skys_run(true); unlink("$dir/stand.json"); $later(400 * 86400); $setRepo([], '3kaaaaaaaaaa6'); skys_run(true);
t(!array_diff($good, array_keys(skys_stands())), 'M1: stand.json fehlt und der Server hat eine neue rev – auch das Vor-Aufräumen löscht nichts');
$threeGood(); skys_run(true); $confirm(); skys_run(false);
t(!skys_stand()['geschrumpft'] && skys_stand()['ref_n'] === 0 && skys_run(true) === 'gesichert' && !skys_stand()['geschrumpft'], '„Das war Absicht“ bei leerem Konto bleibt bestätigt');

// ---------------------------------------------------------------- S6: Schrumpf-Schutz im Einzelnen
$fresh(); skys_run(false);
$later(); $setRepo(records(3), '3kaaaaaaaaaa3'); skys_run(true);
$ref = skys_stand()['ref_n'];
$later(); $setRepo(records(4), '3kaaaaaaaaaa4'); skys_run(true);
t($ref === 9 && skys_stand()['geschrumpft'] && skys_stand()['ref_n'] === 9, 'Maßstab wandert beim Schrumpfen nicht mit');
$big = []; foreach (records(9) as $k => $v) $big[$k] = post(str_repeat('a', 3000));
$fresh(); $setRepo($big, '3kaaaaaaaaaa2'); skys_run(false); $later(); $setRepo(records(9), '3kaaaaaaaaaa3'); skys_run(true);
t(skys_stand()['geschrumpft'], 'gleich viele Einträge, aber weniger als halb so groß: geschrumpft');
$fresh(); skys_run(false); $later(); $setRepo(records(1), '3kaaaaaaaaaa3'); skys_run(true);
$later(); $confirm(); skys_run(false); $ok1 = !skys_stand()['geschrumpft'];
$later(); $setRepo([], '3kaaaaaaaaaa4'); skys_run(true); $later(); skys_run(true);
t($ok1 && skys_stand()['geschrumpft'], 'eine alte Bestätigung gilt nicht für späteres Schrumpfen');

// ---------------------------------------------------------------- S1: kaputte Bilder halten die anderen nicht auf
$many = []; $files = [];
for ($i = 0; $i < 40; $i++) { $c = "datei $i"; $files[blobcid($c)] = $c; $many[sprintf('app.bsky.feed.post/3kmmmmmmmm%03d', $i)] = post("b$i", ['embed' => ['images' => [['image' => ref($c, 'image/png'), 'alt' => '']]]]); }
ksort($many);
$fresh(); $setRepo($many, '3kaaaaaaaaaa2');
$broken = array_slice(array_keys($files), 0, 5); $W['blobs'] = $files; foreach ($broken as $c) $W['blobs'][$c] = 'falsch';
$W['list'] = array_keys($files);
$line = skys_run(false);
t(str_starts_with($line, 'Fehler') && count(glob("$dir/blobs/b*")) === 35 && skys_stand()['offen'] === 5 && skys_stand()['letzter_ok'] === 0, '5 kaputte vorn: die 35 guten kommen trotzdem');
for ($i = 0; $i < 3; $i++) { $later(); skys_run(true); }
$day4 = skys_stand()['letzter_ok'];
$later(); $line = skys_run(true);
t($day4 === 0 && $line === 'gesichert' && skys_stand()['defekt'] === 5 && skys_stand()['letzter_ok'] === skys_now() && skys_stand()['offen'] === 0, 'ab dem 5. Tag „beim Server defekt“: der Lauf zählt als gut');
t(preg_match('/Beim Server defekt, nicht gesichert:<\/span> <b data-no-i18n>5</', skys_cards(current_user())) === 1, 'Anzahl steht in der Karte');
$W['blobs'] = $files; $later(); skys_run(true);
t(count(glob("$dir/blobs/b*")) === 40 && skys_stand()['defekt'] === 0 && skys_stand()['fehlversuche'] === [], 'wieder lieferbar: nachgeholt, Merker weg');
$fresh(); $setRepo($many, '3kaaaaaaaaaa2'); $W['blobs'] = $files; $W['list'] = array_keys($files);
$inner3 = $GLOBALS['__sky_http']; $dead = array_keys($files)[1];
$GLOBALS['__sky_http'] = function (string $url) use ($inner3, $dead) { if (str_contains($url, 'getBlob') && str_contains($url, $dead)) throw new SkysError('Verbindung zum Server fehlgeschlagen.'); return $inner3($url); };
skys_run(false);
t(count(glob("$dir/blobs/b*")) === 39 && str_contains(skys_stand()['fehler'], '1 Bild'), 'Verbindungsfehler bei einem Bild beendet nicht den Lauf');
$GLOBALS['__sky_http'] = $inner3; $W['list'] = null;

// ---------------------------------------------------------------- S2: beschädigte Dateien
$fresh(); skys_run(false);
$car0 = skys_newest()['base'] . '.car'; $bl = "$dir/blobs/" . blobcid($IMG);
file_put_contents($car0, ''); file_put_contents($bl, '');
$W['calls'] = []; $later(3600); $line = skys_run(true);
t($line === 'gesichert' && $calls('getRepo') === 1 && filesize($bl) === strlen($IMG) && skys_newest_ok(skys_newest(), true), 'leere CAR- und Bild-Datei (gleiche rev) werden neu geholt');
$np = skys_newest()['base'] . '.car'; $x = (string)file_get_contents($np); $x[strpos($x, 'Beitrag 1')] = 'X'; file_put_contents($np, $x);
$later(); $W['calls'] = []; skys_run(true);
t($calls('getRepo') === 1 && skys_newest_ok(skys_newest(), true) && count(glob("$dir/repo/*.car.defekt")) === 2 && count(skys_defect_stands()) === 2, 'gleich große, veränderte CAR: tägliche Prüfung merkt es');
file_put_contents($bl, str_repeat('z', strlen($IMG)));
for ($i = 0; $i < 30; $i++) { $later(); skys_run(true); }
t(file_get_contents($bl) === $IMG && !is_file("$bl.defekt"), 'veränderte Bild-Datei: innerhalb von 30 Tagen bemerkt und neu geholt');
$fresh(); skys_run(false);
$meta = (string)file_get_contents(skys_newest()['base'] . '.json'); $bytes = (string)file_get_contents(skys_newest()['base'] . '.car');
$old = gmdate('Ymd-His', $NOW - 500 * 86400); file_put_contents("$dir/repo/$old.car", $bytes); file_put_contents("$dir/repo/$old.json", $meta);
$x = $bytes; $x[strpos($x, 'Beitrag 1')] = 'X'; file_put_contents(skys_newest()['base'] . '.car', $x);
$st = skys_stand(); skys_prune($st);
t(count(skys_stands()) === 2, 'ist der neueste Stand beschädigt, wird nichts gelöscht');
file_put_contents(skys_newest()['base'] . '.car', $bytes); skys_prune($st);
t(count(skys_stands()) === 1, 'Gegenprobe: unversehrt → das Abgelaufene geht');
// der neueste Stand bleibt immer
$later(900 * 86400); skys_prune($st);
t(count(skys_stands()) === 1, 'auch wenn alle Fristen abgelaufen sind: der neueste Stand bleibt');

// ---------------------------------------------------------------- S3: nie zwei Konten mischen
$fresh(); skys_run(false);
$j = skys_newest(); file_put_contents($j['base'] . '.json', json_encode(['did' => 'did:plc:' . str_repeat('c', 24)] + array_diff_key($j, ['zeit' => 1, 'base' => 1])));
$later(); $W['calls'] = [];
t(str_contains(skys_run(true), 'anderen Kontos') && $W['calls'] === [] && count(skys_stands()) === 1, 'Stand eines anderen Kontos im Ordner: Abbruch, nichts geholt');
$fresh(); $inner4 = $GLOBALS['__sky_http'];
$GLOBALS['__sky_http'] = function (string $url) use ($inner4) { $a = $inner4($url); if (str_contains($url, 'getRepo')) skys_cfg_save(['did' => 'did:plc:' . str_repeat('c', 24)] + skys_cfg()); return $a; };
t(skys_run(false) === 'abgebrochen' && !skys_stands(), 'Kontowechsel während des Ladens: nichts wird abgelegt');
$GLOBALS['__sky_http'] = $inner4;

// ---------------------------------------------------------------- S5: volle Grenze
$fresh(); skys_run(false);
$meta = (string)file_get_contents(skys_newest()['base'] . '.json'); $bytes = (string)file_get_contents(skys_newest()['base'] . '.car');
$later(400 * 86400); $post(['befehl' => 'grenze', 'limit_gb' => '1']);
foreach ([1, 2] as $i) { $old = gmdate('Ymd-His', $NOW - (500 + $i) * 86400); file_put_contents("$dir/repo/$old.car", $bytes); file_put_contents("$dir/repo/$old.json", $meta); }
$fh = fopen("$dir/repo/" . gmdate('Ymd-His', $NOW - 501 * 86400) . '.car', 'r+'); ftruncate($fh, 1073741824); fclose($fh);
$setRepo($recs + ['app.bsky.feed.post/3kn' => post('neu')], '3kaaaaaaaaaa3');
$line = skys_run(true);
t($line === 'gesichert' && (skys_newest()['rev'] ?? '') === '3kaaaaaaaaaa3' && skys_used() < 1073741824, 'Grenze voll: zuerst Abgelaufenes weg, dann kommt der neue Stand (' . $line . ')');

// ---------------------------------------------------------------- S6: Zugang, Übernehmen, Platz, Baum, Maskierung
$GLOBALS['__vg_via_api'] = true; t(!skys_may(current_user()) && skys_cards(current_user()) === '', 'nie über die API'); unset($GLOBALS['__vg_via_api']);
$fresh(); skys_run(false);
skys_cfg_save(['vorschlag' => ['did' => $DID, 'handle' => $HANDLE, 'name' => '', 'zeit' => skys_now() - SKYS_VORSCHLAG_TTL - 5]] + skys_cfg());
t(str_contains(msg(fn() => $post(['befehl' => 'uebernehmen', 'did' => $DID])), 'noch einmal prüfen'), 'Übernehmen: Vorschlag älter als 1 Stunde abgelehnt');
$other = 'did:plc:' . str_repeat('c', 24);
skys_cfg_save(['vorschlag' => ['did' => $other, 'handle' => 'zwei.example.org', 'name' => '', 'zeit' => skys_now()]] + skys_cfg());
t(str_contains(msg(fn() => $post(['befehl' => 'uebernehmen', 'did' => $other])), 'anderen Kontos') && skys_cfg()['did'] === $DID, 'Übernehmen: anderes Konto bei vorhandener Sicherung abgelehnt');
$fresh(); $inner5 = $GLOBALS['__sky_http'];
$GLOBALS['__sky_http'] = function (string $url) use ($inner5) { $a = $inner5($url); if (str_contains($url, 'getBlob')) $GLOBALS['__skys_free'] = SKYS_FREE_MIN + 1000; return $a; };
t(str_contains(skys_run(false), '10 GB') && count(glob("$dir/blobs/b*")) === 1, 'Platzprüfung vor JEDEM Bild');
$GLOBALS['__sky_http'] = $inner5; $GLOBALS['__skys_free'] = 500 * 1073741824;
// selbst gebaute Bäume
$rawcar = function (callable $tree) use ($DID): string {
    $blocks = []; $put = function (array $v) use (&$blocks): SkysCid { $d = cb($v); $blocks[cidbin($d)] = $d; return new SkysCid(cidbin($d)); };
    $root = $tree($put);
    $commit = $put(['did' => $DID, 'version' => 3, 'data' => $root, 'rev' => '3kaaaaaaaaaa2', 'prev' => null, 'sig' => new SkysBytes('x')]);
    $head = cb(['version' => 1, 'roots' => [$commit]]); $o = vi(strlen($head)) . $head;
    foreach ($blocks as $c => $d) $o .= vi(36 + strlen($d)) . $c . $d;
    return $o;
};
$entry = fn($put, string $key, int $p = 0) => ['p' => $p, 'k' => new SkysBytes($key), 'v' => $put(post('x')), 't' => null];
t($car($rawcar(fn($put) => $put(['l' => null, 'e' => [$entry($put, 'app.x.y/eins')]])), $DID)['n'] === 1, 'Gegenprobe: selbst gebauter Baum wird angenommen');
t(str_contains(msg(fn() => $car($rawcar(function ($put) use ($entry) { $leaf = $put(['l' => null, 'e' => [$entry($put, 'app.x.y/eins')]]); return $put(['l' => $leaf, 'e' => [['t' => $leaf] + $entry($put, 'app.x.y/zwei')]]); }), $DID)), 'Baum'), 'derselbe Knoten zweimal: abgelehnt');
foreach (['ohne Schrägstrich' => 'kaputt', 'Leerzeichen' => 'app.x.y/a b', 'zwei Schrägstriche' => 'app/x/y', 'zu lang' => 'a/' . str_repeat('b', 1100)] as $was => $key)
    t(msg(fn() => $car($rawcar(fn($put) => $put(['l' => null, 'e' => [$entry($put, $key)]])), $DID)) !== '', "ungültiger Eintrag abgelehnt: $was");
t(msg(fn() => $car($rawcar(fn($put) => $put(['l' => null, 'e' => [$entry($put, 'a/b', 7)]])), $DID)) !== '', 'Vorsilbe länger als der vorige Schlüssel: abgelehnt');
$bomb = $rawcar(function ($put) { $rec = $put(['$type' => 'x', 'text' => str_repeat('a', 1000000)]); $e = [];
    for ($i = 0; $i < 400; $i++) $e[] = ['p' => 0, 'k' => new SkysBytes(sprintf('a/%04d', $i)), 'v' => $rec, 't' => null];
    return $put(['l' => null, 'e' => $e]); });
t(str_contains(msg(fn() => $car($bomb, $DID)), 'übermäßig oft'), 'derselbe große Datensatz vielfach: abgebrochen');
file_put_contents("$tmp/y.car", $rawcar(function ($put) { $e = []; $rec = $put(post('x'));
    for ($i = 0; $i < 900; $i++) $e[] = ['p' => 0, 'k' => new SkysBytes(sprintf('a/%04d', $i)), 'v' => $rec, 't' => null];
    return $put(['l' => null, 'e' => $e]); }));
t(msg(fn() => skys_car_check("$tmp/y.car", $DID, fn() => 'zeit')) === 'zeit', 'Zeitgrenze und Abbruch gelten auch während der Prüfung');
$fresh(); skys_run(false);
skys_cfg_save(['handle' => 'a"><img src=x>', 'name' => '<script>n()</script>', 'did' => 'did:<b>'] + skys_cfg());
skys_stand_save(['fehler' => '<img src=y onerror=z>', 'fehler_zeit' => $NOW] + skys_stand());
$h = skys_cards(current_user());
t(!str_contains($h, '<img') && !str_contains($h, '<script>n()') && !str_contains($h, 'did:<b>') && str_contains($h, '&lt;img src=y') && str_contains($h, '@a&quot;&gt;'), 'Handle, Name, DID und Fehlertext maskiert');

// ---------------------------------------------------------------- SSRF im Einzelnen
foreach (['http' => 'http://pds.example.org/x', 'fremder Port' => 'https://pds.example.org:8443/x'] as $was => $loc) {
    $fresh(); $seen = []; $inner6 = $GLOBALS['__sky_http'];
    $GLOBALS['__sky_http'] = function (string $url) use ($inner6, $loc, &$seen) { $seen[] = $url; return str_contains($url, 'getRepo') ? ['code' => 307, 'headers' => ['location' => $loc], 'body' => ''] : $inner6($url); };
    t(str_contains(skys_run(false), 'abgelehnt') && !in_array($loc, $seen, true) && !skys_stands(), "Weiterleitung abgelehnt: $was");
    $GLOBALS['__sky_http'] = $inner6;
}
$fresh(); $long = 'https://cdn.example.org/b?sig=' . str_repeat('a', 3000); $inner7 = $GLOBALS['__sky_http'];
$GLOBALS['__sky_http'] = function (string $url) use ($inner7, $long, &$W) {
    if (str_starts_with($url, 'https://cdn.example.org/')) return ['code' => 200, 'headers' => [], 'body' => $W['car']];
    return str_contains($url, 'getRepo') ? ['code' => 307, 'headers' => ['location' => $long], 'body' => ''] : $inner7($url); };
t(skys_run(false) === 'gesichert' && !net_url_ok($long, ['schemes' => ['https']]), 'lange signierte Weiterleitung geht hier – für andere Abrufe bleibt die Grenze');
$GLOBALS['__sky_http'] = $inner7;

// ---------------------------------------------------------------- Klein: Uhr, Fehlercodes, Sperre
$fresh(); $later(1000 * 86400); skys_run(false); $future = skys_newest()['zeit'];
$GLOBALS['__skys_now'] = $NOW; $setRepo($recs + ['app.bsky.feed.post/3kz1' => post('z')], '3kaaaaaaaaaa3'); skys_run(true); $W['calls'] = []; skys_run(true);
t(skys_newest()['zeit'] > $future && skys_newest()['rev'] === '3kaaaaaaaaaa3' && $calls('getRepo') === 0, 'nach falsch gehender Uhr bleibt der neue Stand der neueste');
foreach (['RepoTakendown' => 'gesperrt', 'RepoDeactivated' => 'deaktiviert', 'RepoNotFound' => 'kennt dieses Konto nicht'] as $code => $text) {
    $fresh(); $inner8 = $GLOBALS['__sky_http'];
    $GLOBALS['__sky_http'] = fn(string $url) => str_contains($url, 'getRepo') ? $json(['error' => $code], 400) : $inner8($url);
    t(str_contains(skys_run(false), $text), "klarer Text bei $code");
    $GLOBALS['__sky_http'] = $inner8;
}
if (function_exists('pcntl_fork')) {
    $fresh(); $pid = pcntl_fork();
    if ($pid === 0) { $h = skys_lock(); usleep(1500000); posix_kill(posix_getpid(), 9); }
    usleep(300000); $line = skys_run(false); pcntl_waitpid($pid, $status);
    t($line === 'gesichert', 'kurz belegte Sperre (Seitenaufruf): warten statt ausfallen (' . $line . ')');
}

// ---------------------------------------------------------------- Zweite Prüfung: Beschädigtes, frühes Aufräumen, Ausfall, .defekt
$many8 = function () use ($fresh, $later, $setRepo, $recs, $dir): array {
    $fresh(); skys_run(false);
    $meta = (string)file_get_contents(skys_newest()['base'] . '.json'); $bytes = (string)file_get_contents(skys_newest()['base'] . '.car');
    for ($i = 1; $i < 8; $i++) { $z = gmdate('Ymd-His', skys_now() - $i * 40 * 86400); file_put_contents("$dir/repo/$z.car", $bytes); file_put_contents("$dir/repo/$z.json", $meta); }
    return array_keys(skys_stands());
};
$alle = $many8();
foreach (skys_stands() as $base) file_put_contents("$base.car", 'kaputt');
$W['code'] = ['com.atproto.sync.getRepo' => [400]]; $later(); skys_run(true);
t(count(skys_defect_stands()) === 8 && count(glob("$dir/repo/*.car.defekt")) === 8 && !skys_stands(), 'alle Stände fallen durch, Konto gesperrt: alle 8 bleiben erhalten (beiseitegelegt)');
t(str_contains(skys_cards(current_user()), 'Beschädigt und beiseitegelegt:</span> <b data-no-i18n>8<'), 'Karte zeigt die Zahl der beiseitegelegten Stände');
$W['code'] = []; $later(); skys_run(true);
$erst = count(skys_defect_stands()); $later(500 * 86400); skys_run(true);
t($erst === 8 && count(skys_stands()) === 1 && count(skys_defect_stands()) === 0, 'mit neuem unversehrtem Stand gelten dieselben Fristen wie sonst');
$fresh(); skys_run(false); chmod(skys_newest()['base'] . '.car', 0000);
if (!is_readable(skys_newest()['base'] . '.car')) { $later(); t(str_contains(skys_run(true), 'nicht lesbar') && !skys_defect_stands(), 'nicht lesbar ist nicht „beschädigt“: nichts anfassen'); }
chmod(skys_newest()['base'] . '.car', 0600);
// frühes Aufräumen: Ausfall von getRepo löscht nichts
$alle = $many8(); $later(400 * 86400);
$setRepo($recs + ['app.bsky.feed.post/3kr' => post('r')], '3kaaaaaaaaaa3'); $W['code'] = ['com.atproto.sync.getRepo' => [500]]; skys_run(true);
t(array_keys(skys_stands()) === $alle, 'getRepo scheitert, getLatestCommit lebt: kein Stand wird gelöscht');
$alle = $many8(); $later(45 * 86400); $setRepo([], '3kaaaaaaaaaa3'); $W['blobs'] = []; $W['code'] = []; skys_run(true);
t(!array_diff($alle, array_keys(skys_stands())), 'Konto nach 45 Tagen Pause geleert: kein Stand wird gelöscht');
// Komplettausfall der Bilder ist nie „gut“
$fresh(); $inner9 = $GLOBALS['__sky_http'];
$GLOBALS['__sky_http'] = fn(string $url) => str_contains($url, 'getBlob') ? ['code' => 500, 'headers' => [], 'body' => ''] : $inner9($url);
$alleFehler = true;
for ($i = 0; $i < 7; $i++) { $line = skys_run(true); $alleFehler = $alleFehler && str_contains($line, 'liefert gerade keine Bilder'); $later(); }
t($alleFehler && skys_stand()['letzter_ok'] === 0 && skys_stand()['defekt'] === 0 && skys_stand()['fehlversuche'] === [], 'getBlob fällt 7 Tage ganz aus: immer Fehler, keine Fehltage');
$GLOBALS['__sky_http'] = $inner9;
// 400: nur „nicht gefunden“ zählt als fehlend
foreach (['BlobNotFound' => [['error' => 'BlobNotFound'], true], 'Blob not found' => [['error' => 'InvalidRequest', 'message' => 'Blob not found'], true], 'anderes 400' => [['error' => 'InvalidRequest', 'message' => 'x'], false]] as $was => [$body, $gone]) {
    $fresh(); $GLOBALS['__sky_http'] = fn(string $url) => str_contains($url, 'getBlob') ? $json($body, 400) : $inner9($url);
    $line = skys_run(false);
    t($gone ? ($line === 'gesichert' && skys_stand()['fehlend'] === 3) : (str_starts_with($line, 'Fehler') && skys_stand()['fehlend'] === 0 && skys_stand()['letzter_ok'] === 0), "400 bei getBlob: $was");
    $GLOBALS['__sky_http'] = $inner9;
}
$fresh(); $GLOBALS['__sky_http'] = fn(string $url) => str_contains($url, 'getBlob') ? $json(['error' => 'RepoTakendown'], 400) : $inner9($url);
t(str_contains(skys_run(false), 'beim Server gesperrt'), 'Repo…-Fehler bei getBlob beendet den Lauf mit klarem Text');
$GLOBALS['__sky_http'] = $inner9;
// .defekt-Bilder verschwinden nach 90 Tagen, wenn kein Stand sie mehr braucht
$fresh(); skys_run(false); $weg = "$dir/blobs/" . blobcid('nicht mehr gebraucht') . '.defekt'; $noch = "$dir/blobs/" . blobcid($IMG) . '.defekt';
file_put_contents($weg, 'x'); file_put_contents($noch, 'x'); $st = skys_stand(); skys_prune($st); $da = is_file($weg); $later(91 * 86400); skys_prune($st);
t($da && !is_file($weg) && is_file($noch), '.defekt-Datei ohne Stand: nach 90 Tagen weg; gebrauchte bleiben');
$fresh(); skys_run(false); $later(); $setRepo(records(1), '3kaaaaaaaaaa3'); skys_run(true);
$a = $logged('Kleineren Stand bestätigt'); $confirm();
t($logged('Kleineren Stand bestätigt') === $a + 1, '„Das war Absicht“ steht in der eigenen Liste');
t(str_contains(msg(fn() => $post(['befehl' => 'klein_ok', 'stand' => '20000101-000000'])), 'neueren Stand'), '„Das war Absicht“ nur für den gesehenen Stand');
$fresh(); skys_run(false); $later(); $setRepo(records(1), '3kaaaaaaaaaa3'); skys_run(true); $confirm(); $setRepo([], '3kaaaaaaaaaa4'); skys_run(true); skys_run(true);
t(skys_stand()['geschrumpft'], 'Bestätigung in derselben Sekunde gilt nicht für den nächsten, noch kleineren Stand');
$fresh(); skys_run(false);
$x = skys_newest(); $np = $x['base'] . '.car'; file_put_contents($np, str_repeat('k', (int)filesize($np))); $later(); $setRepo($recs + ['app.bsky.feed.post/3kzq' => post('q')], '3kaaaaaaaaaa3'); $GLOBALS['__skys_now'] -= 86400 * 2; skys_run(true); $GLOBALS['__skys_now'] += 86400 * 3; skys_run(true);
t(count(skys_defect_stands()) === 1 && count(skys_stands()) === 1 && array_key_first(skys_stands()) > array_key_first(skys_defect_stands()) && !array_intersect_key(skys_stands(), skys_defect_stands()), 'neuer Stand bekommt nie den Namen eines beiseitegelegten');
$fresh(); skys_run(false);

// ---------------------------------------------------------------- Dritte Prüfung: ungenutzte Bilder füllen die Grenze
$fresh(); skys_run(false);
for ($i = 0; $i < 20; $i++) file_put_contents("$dir/blobs/" . blobcid("alt $i"), str_repeat('a', 100000));
$neu = []; $np2 = [];
for ($i = 0; $i < 3; $i++) { $c = str_repeat("n$i", 20000); $neu[blobcid($c)] = $c; $np2["app.bsky.feed.post/3knnnnnnnnn$i"] = post("n$i", ['embed' => ['images' => [['image' => ref($c, 'image/png'), 'alt' => '']]]]); }
$setRepo($recs + $np2, '3kaaaaaaaaaa3'); $W['blobs'] = $BLOBS + $neu; $GLOBALS['__skys_limit'] = skys_used();
$later(); $line = skys_run(true); $voll = str_contains($line, 'Speichergrenze') && count(glob("$dir/blobs/b*")) === 23;
$later(91 * 86400); $line = skys_run(true);
t($voll && $line === 'gesichert' && count(glob("$dir/blobs/b*")) === 6, 'volle Grenze: nach 90 Tagen gehen die ungenutzten weg und die neuen kommen (' . $line . ')');
unset($GLOBALS['__skys_limit']);
$fresh(); skys_run(false);

// ---------------------------------------------------------------- Mehrere Konten
$D = ['ich' => $DID, 'b' => 'did:plc:' . str_repeat('b', 24), 'c' => 'did:plc:' . str_repeat('c', 24), 'd' => 'did:plc:' . str_repeat('d', 24)];
$H = ['ich' => $HANDLE, 'b' => 'beta.example.org', 'c' => 'gamma.example.org', 'd' => 'delta.example.org'];
$ID = array_map('skys_id', $D);
$M = [];
$mset = function (string $k, array $recs, int $rev, array $profile = []) use (&$M, $D) {
    $all = $recs + ['app.bsky.actor.profile/self' => $profile + ['$type' => 'app.bsky.actor.profile', 'displayName' => "Konto $k"]];
    $M[$k] = ($M[$k] ?? ['down' => '', 'profil' => []]);
    $M[$k]['rev'] = '3kaaaaaaaaaa' . $rev; $M[$k]['car'] = mkcar($all, $D[$k], $M[$k]['rev']); $M[$k]['profil'] = $all['app.bsky.actor.profile/self'];
};
$pics = function (string $k, array $extra = []) use (&$M): array {
    $o = []; $M[$k]['blobs'] = [];
    foreach (array_merge(["$k eins" => 'ein Bild', "$k zwei" => 'noch eins'], $extra) as $data => $alt) { $M[$k]['blobs'][blobcid($data)] = $data;
        $o['app.bsky.feed.post/3k' . substr(md5($data), 0, 11)] = post("Beitrag $data", ['embed' => ['images' => [['image' => ref($data, 'image/png'), 'alt' => $alt]]]]); }
    return $o;
};
$kOf = fn(string $url) => (string)array_search(true, array_map(fn($d) => str_contains(urldecode($url), $d), $D), true);
$multi = function (string $url) use (&$M, $kOf, $json, &$W) {
    $W['calls'][] = $url; $W['clock'] += $W['cost'];
    $k = $kOf($url); $m = basename((string)parse_url($url, PHP_URL_PATH)); parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    if (!isset($M[$k])) return ['code' => 404, 'headers' => [], 'body' => ''];
    if ($M[$k]['down'] === $m) return ['code' => 500, 'headers' => [], 'body' => ''];
    if ($M[$k]['down'] === 'wirft' && $m === 'com.atproto.sync.getRepo') throw new TypeError('kaputt');
    if ($m === 'com.atproto.sync.getLatestCommit') return $json(['rev' => $M[$k]['rev']]);
    if ($m === 'com.atproto.sync.getRepo') { $W['clock'] += $M[$k]['langsam'] ?? 0; return ['code' => 200, 'headers' => [], 'body' => $M[$k]['car']]; }
    if ($m === 'com.atproto.sync.listBlobs') return $json(['cids' => array_keys($M[$k]['blobs'])]);
    return isset($M[$k]['blobs'][$q['cid'] ?? '']) ? ['code' => 200, 'headers' => [], 'body' => $M[$k]['blobs'][$q['cid']]] : ['code' => 404, 'headers' => [], 'body' => ''];
};
$oldNet = $GLOBALS['__net_http']; $oldDns = $GLOBALS['__atp_dns']; $oldSky = $GLOBALS['__sky_http'];
$GLOBALS['__atp_dns'] = function (string $name) use ($D, $H) { $k = array_search(substr($name, 9), $H, true); return $k === false ? [] : ['did=' . $D[$k]]; };
$GLOBALS['__net_http'] = function (string $meth, string $url) use (&$M, $D, $H, $json, $PDS, $kOf) {
    $k = $kOf($url);
    if (str_starts_with($url, 'https://plc.directory/') && $k !== '') return $json(['id' => $D[$k], 'alsoKnownAs' => ['at://' . $H[$k]], 'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => $PDS]]]);
    if (str_contains($url, 'getRecord') && isset($M[$k])) return $json(['value' => $M[$k]['profil']]);
    return ['code' => 404, 'headers' => [], 'body' => ''];
};
$GLOBALS['__sky_http'] = $multi;
$kp = fn(array $in) => admin_skys_post($in);
// ohne die Übersetzungsliste – sie enthält jeden Satz und würde jede Suche erfüllen
$card = fn() => (string)preg_replace('#<script.*?</script>#s', '', skys_cards(current_user()));
$add = function (string $k, bool $bilder = false) use ($kp, $H, $D) { $kp(['befehl' => 'w_pruefen', 'konto' => $H[$k]]); return $kp(['befehl' => 'w_uebernehmen', 'did' => $D[$k], 'notiz' => "Notiz $k", 'bilder' => $bilder ? '1' : '']); };
$in = fn(string $k, callable $fn) => skys_with($k === 'ich' ? '' : $ID[$k], $fn);
$files = fn(string $k) => $in($k, fn() => [array_keys(skys_stands()), array_values(array_filter(array_map('basename', (array)glob(skys_dir() . '/blobs/*')), 'skys_blob_name'))]);
$reset = function () use ($kp, $mset, $pics, &$M, &$W, $NOW, $post, $DID, $HANDLE) {
    $kp(['befehl' => 'alles_loeschen', 'ja' => '1']); $GLOBALS['__skys_now'] = $NOW; $W['cost'] = 0.0; $W['calls'] = []; $M = [];
    foreach (['ich', 'b', 'c', 'd'] as $k) { $M[$k] = ['down' => '', 'profil' => [], 'blobs' => []]; $mset($k, $pics($k), 2); }
    $post(['befehl' => 'pruefen', 'konto' => $HANDLE]); $post(['befehl' => 'uebernehmen', 'did' => $DID]);
};
$fresh(); $post(['befehl' => 'loeschen', 'ja' => '1']);
$M['b'] = ['down' => '', 'profil' => [], 'blobs' => []]; $mset('b', $pics('b'), 2);
t(str_contains(msg(fn() => $kp(['befehl' => 'w_pruefen', 'konto' => $H['b']])), 'Zuerst'), 'weitere Konten erst nach „Mein Konto“');
$reset();
t(str_contains(msg(fn() => $kp(['befehl' => 'w_pruefen', 'konto' => $H['ich']])), 'schon „Mein Konto“'), '„Mein Konto“ nicht noch einmal');
$kp(['befehl' => 'w_pruefen', 'konto' => $H['b']]);
$v = skys_read("$dir/vorschlag.json");
t($v['did'] === $D['b'] && !$v['versteckt'] && !skys_extra_ids() && !isset(skys_cfg()['vorschlag']['did']), 'prüfen: Vorschlag außerhalb der Dateien fürs Server-Backup, noch nicht angelegt');
skys_write("$dir/vorschlag.json", json_encode(['zeit' => skys_now() - SKYS_VORSCHLAG_TTL - 5] + $v));
t(str_contains(msg(fn() => $kp(['befehl' => 'w_uebernehmen', 'did' => $D['b']])), 'noch einmal') && str_contains(msg(fn() => $kp(['befehl' => 'w_uebernehmen', 'did' => $D['c']])), 'noch einmal'), 'hinzufügen: nur der frisch geprüfte Vorschlag');
foreach (['Name' => ['displayName' => 'süße loli'], 'Beschreibung' => ['description' => 'bin 14 jahre alt, nsfw'], 'Selbstbeschreibung' => ['description' => 'shota art']] as $was => $p) {
    $mset('c', $pics('c'), 2, $p);
    t(str_contains(msg(fn() => $kp(['befehl' => 'w_pruefen', 'konto' => $H['c']])), 'Minderjährigenschutz'), "Profil betroffen ($was): abgelehnt");
}
$mset('c', $pics('c'), 2, ['labels' => ['$type' => 'com.atproto.label.defs#selfLabels', 'values' => [['val' => '!no-unauthenticated']]]]);
$kp(['befehl' => 'w_pruefen', 'konto' => $H['c']]);
t(str_contains($card(), 'bittet darum, nicht ohne Anmeldung gezeigt zu werden'), '!no-unauthenticated: Hinweis, Entscheidung bei ihr');
$add('b'); $add('c', true);
t(skys_extra_ids() === array_values(array_intersect([min($ID['b'], $ID['c']), max($ID['b'], $ID['c'])], [$ID['b'], $ID['c']])) && is_file("$dir/weitere/{$ID['b']}/einstellungen.json") && is_file("$dir/einstellungen.json")
    && $in('b', 'skys_cfg')['limit_gb'] === 5 && $in('b', 'skys_cfg')['bilder'] === false && (skys_request_pending()['konten'] ?? []) === ['ich', $ID['b'], $ID['c']] && $logged('Weiteres Konto hinzugefügt') >= 2, 'Ablage: Mein Konto wie bisher im Ordner, weitere in weitere/<Kennung>; Bilder Vorgabe aus, 5 GB, Auftrag sammelt');
t(str_contains(msg(fn() => $add('b')), 'schon in der Liste') && str_contains(msg(fn() => $post(['befehl' => 'pruefen', 'konto' => $H['b']])), 'anderen Kontos'), 'nie doppelt, auch nicht als „Mein Konto“');
$W['calls'] = []; $line = skys_run(false);
$order = array_values(array_unique(array_map($kOf, array_filter($W['calls'], fn($u) => str_contains($u, 'getLatestCommit')))));
t($order[0] === 'ich' && count($order) === 3 && count($files('ich')[1]) === 2 && count($files('b')[0]) === 1 && $files('b')[1] === [] && count($files('c')[1]) === 2, 'ein Lauf: „Mein Konto“ zuerst, dann nacheinander; Bilder nur wo eingeschaltet (' . $line . ')');
t(!array_filter($W['calls'], fn($u) => $kOf($u) !== 'ich' && str_contains($u, 'listBlobs')) && !array_filter($W['calls'], fn($u) => $kOf($u) === 'b' && str_contains($u, 'getBlob')), 'weitere Konten: nie listBlobs, ohne Bilder kein getBlob');
$h = $card();
t(str_contains($h, 'Nur für dich – nicht weitergeben.') && substr_count($h, 'class="gsky-row"><details>') === 2 && str_contains($h, 'Notiz b') && str_contains($h, $D['c']) && !str_contains($h, 'Beitrag c eins') && str_contains($h, 'geht nur „Mein Konto“'), 'Karte: Liste mit Status, Hinweise, keine Inhalte');

// Minderjährigenschutz bei Bildern
$bad = ['c drei' => 'little loli', 'c vier' => 'harmlos'];
$recs = $pics('c', $bad);
$recs['app.bsky.feed.post/3k' . substr(md5('c vier'), 0, 11)]['facets'] = [['features' => [['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'shota']]]];
$mset('c', $recs, 3); $later(); $W['calls'] = []; skys_run(true);
$got = $files('c')[1];
t(count($got) === 2 && !in_array(blobcid('c drei'), $got, true) && !in_array(blobcid('c vier'), $got, true) && $in('c', 'skys_newest')['gesperrt'] === 2
    && !array_filter($W['calls'], fn($u) => str_contains($u, blobcid('c drei')) || str_contains($u, blobcid('c vier'))), 'gesperrte Bilder (Alt-Text bzw. Tag) werden nicht geladen');
t(preg_match('/Wegen Minderjährigenschutz nicht geladen:<\/span> <b data-no-i18n>2</', $card()) === 1, 'Zahl steht in der Karte');
$own = $pics('ich', ['ich drei' => 'little loli']); $mset('ich', $own, 3); $later(); skys_run(true);
t(count($files('ich')[1]) === 3, '„Mein Konto“ bleibt ungefiltert');
$mset('b', $pics('b'), 4, ['description' => 'loli lover']); $before = $files('b'); $later(); skys_run(true); $later(); $W['calls'] = []; skys_run(true);
t($files('b') === $before && $in('b', 'skys_stand')['abgelehnt'] && !array_filter($W['calls'], fn($u) => $kOf($u) === 'b') && str_contains($card(), 'Abgelehnt'), 'Profil später betroffen: nichts Neues, Konto abgelehnt und nicht mehr abgeholt');

// Fehler bei einem Konto stört die anderen nicht
$reset(); $add('b'); $add('c'); $add('d'); skys_run(false);
foreach (['ich' => 'com.atproto.sync.getRepo', 'b' => 'wirft', 'c' => 'com.atproto.sync.getRepo'] as $k => $down) { $M[$k]['down'] = $down; }
foreach (['ich', 'b', 'c', 'd'] as $k) $mset($k, $pics($k, ["$k neu" => 'x']), 3);
$later(); skys_run(true);
t($in('ich', 'skys_stand')['fehler'] !== '' && $in('b', 'skys_stand')['fehler'] !== '' && $in('c', 'skys_stand')['fehler'] !== '' && $in('d', 'skys_stand')['fehler'] === '' && count($files('d')[0]) === 2, 'Fehler (auch unerwartete) bei anderen Konten: das vierte wird trotzdem gesichert');
foreach ($M as $k => $x) $M[$k]['down'] = '';

// je Konto: Schrumpf-Schutz, „Das war Absicht“, An/Aus, jetzt, Herunterladen, Löschen
$later(); skys_run(true); $later(); $mset('b', [], 5); skys_run(true);
t($in('b', 'skys_stand')['geschrumpft'] && !$in('ich', 'skys_stand')['geschrumpft'] && !$in('c', 'skys_stand')['geschrumpft'], 'Schrumpf-Schutz je Konto');
$kp(['befehl' => 'klein_ok', 'konto_id' => $ID['b'], 'stand' => $in('b', 'skys_newest')['zeit']]); $W['calls'] = []; skys_run(false);
t(!$in('b', 'skys_stand')['geschrumpft'] && !array_filter($W['calls'], fn($u) => $kOf($u) !== 'b'), '„Das war Absicht“ und der Auftrag gelten nur diesem Konto');
$kp(['befehl' => 'aus', 'konto_id' => $ID['c']]); $later(); $W['calls'] = []; skys_run(true);
t(!$in('c', 'skys_cfg')['an'] && $in('ich', 'skys_cfg')['an'] && !array_filter($W['calls'], fn($u) => $kOf($u) === 'c'), '„Aus“ je Konto');
$car = $in('b', fn() => skys_download('car')); ob_start(); $car[1](function ($d) { echo $d; }); $bytes = ob_get_clean();
t($bytes === $M['b']['car'], 'Herunterladen je Konto');
foreach (['../..', str_repeat('a', 24), 'ich'] as $x) if (msg(fn() => $kp(['befehl' => 'loeschen', 'ja' => '1', 'konto_id' => $x])) === '') t(false, "Konto-Kennung $x angenommen");
t(msg(fn() => $kp(['befehl' => 'w_pruefen', 'konto_id' => $ID['b'], 'konto' => $H['d']])) !== '' && count(skys_extra_ids()) === 3, 'unbekannte Konto-Kennungen und Pfade abgelehnt');
$mine = $files('ich'); $bb = $files('b');
$kp(['befehl' => 'loeschen', 'ja' => '1', 'konto_id' => $ID['c']]);
t(!is_dir("$dir/weitere/{$ID['c']}") && $files('ich') === $mine && $files('b') === $bb && count(skys_extra_ids()) === 2, 'ein Konto entfernen lässt die anderen');
$post(['befehl' => 'loeschen', 'ja' => '1']);
t(!is_file("$dir/einstellungen.json") && !glob("$dir/repo/*") && $files('b') === $bb && count(skys_extra_ids()) === 2, '„Mein Konto“ löschen lässt die weiteren');
$h = skys_lock(); $kp(['befehl' => 'loeschen', 'ja' => '1', 'konto_id' => $ID['b']]); flock($h, LOCK_UN); fclose($h); skys_run(false);
t(!is_dir("$dir/weitere/{$ID['b']}") && count(skys_extra_ids()) === 1, 'Löschen während eines Laufs: der Dienst holt es nach');
$kp(['befehl' => 'alles_loeschen', 'ja' => '1']);
t(!glob("$dir/*") && $logged('Alles gelöscht') >= 1, '„Alles löschen“: kein Rest');

// Grenzen: „Mein Konto“ hat Vorrang
$reset(); $add('b', true); skys_run(false);
$big = function (string $k, int $bytes) use ($in) { $in($k, function () use ($bytes) { $f = fopen(skys_sub('blobs') . '/' . blobcid('gross'), 'w'); ftruncate($f, $bytes); fclose($f); }); };
$GiB = 1073741824;
t($in('b', 'skys_limit') === min(5 * $GiB, 20 * $GiB - SKYS_EXTRA_RESERVE - $in('ich', 'skys_used')), 'Grenze weiterer Konten: eigene 5 GB, höchstens was nach „Mein Konto“ und Reserve bleibt');
$post(['befehl' => 'grenze', 'limit_gb' => '8']); $big('ich', 7 * $GiB);
t($in('b', 'skys_limit') === 0 && $in('ich', 'skys_limit') === 8 * $GiB, '„Mein Konto“ voll: für weitere bleibt nichts, sein Platz bleibt');
$mset('b', $pics('b', ['b neu' => 'x']), 3); $mset('ich', $pics('ich', ['ich neu' => 'x']), 3); $later(); skys_run(true);
t(str_contains($in('b', 'skys_stand')['fehler'], 'kein Platz') && $in('ich', 'skys_stand')['fehler'] === '' && count($files('ich')[1]) === 4, '… „Mein Konto“ sichert weiter, das weitere meldet es');
$reset(); $add('b', true); $post(['befehl' => 'grenze', 'limit_gb' => '8']); skys_run(false); $kp(['befehl' => 'grenze', 'limit_gb' => '2000', 'konto_id' => $ID['b']]); $big('b', 7 * $GiB);
t($in('ich', 'skys_limit') === 8 * $GiB && skys_used() < 8 * $GiB, 'volle weitere Konten zählen nicht gegen „Mein Konto“');
$mset('ich', $pics('ich', ['ich neu' => 'x']), 3); $later(); skys_run(true);
t($in('ich', 'skys_stand')['fehler'] === '' && count($files('ich')[1]) === 3, '… es sichert weiter');
$reset(); $add('b', true); $GLOBALS['__skys_free'] = SKYS_FREE_MIN + $GiB; skys_run(false);
t($in('ich', 'skys_stand')['fehler'] === '' && str_contains($in('b', 'skys_stand')['fehler'], '10 GB'), 'wenig Platte: weitere Konten hören früher auf');
$GLOBALS['__skys_free'] = 500 * $GiB;

// Gesamtzeit und reihum
$reset(); $add('b'); $add('c'); $add('d'); skys_run(false);
$W['cost'] = 400.0;   // „Mein Konto“ braucht 2 Abrufe + Bilder, jedes weitere sprengt seine 10 Minuten
foreach (['b', 'c', 'd'] as $k) $mset($k, $pics($k, ["$k neu" => 'x']), 3);
$seen = [];
for ($day = 0; $day < 3; $day++) { $later(); $W['calls'] = []; skys_run(true); $o = array_values(array_unique(array_map($kOf, $W['calls']))); $seen[] = array_values(array_diff($o, ['ich'])); t(($o[0] ?? '') === 'ich', "Tag $day: „Mein Konto“ zuerst"); }
$first = array_map(fn($x) => $x[0] ?? '', $seen);
t(count(array_unique(array_merge(...$seen))) === 3 && count($seen[0]) < 3 && $first[1] !== $first[0], 'Gesamtzeit begrenzt; die übrigen kommen reihum dran (' . json_encode($seen) . ')');
t((skys_request_pending()['konten'] ?? ['ich']) === ['ich'], 'nur „Mein Konto“ wird am selben Tag fortgesetzt');
$W['cost'] = 0.0;
$reset(); foreach (range(1, 9) as $i) { $id = substr(hash('sha256', "x$i"), 0, 24); @mkdir("$dir/weitere", 0700); mkdir("$dir/weitere/$id", 0700); file_put_contents("$dir/weitere/$id/einstellungen.json", json_encode(['did' => "did:plc:$i", 'handle' => "x$i.example.org"])); }
t(str_contains(msg(fn() => $add('b')), 'Höchstens 10') && !str_contains($card(), 'w_pruefen'), 'höchstens 10 Konten');
$kp(['befehl' => 'alles_loeschen', 'ja' => '1']);

// ein Konto, das den Prozess abschießt, sperrt die anderen nicht aus
if (function_exists('pcntl_fork') && function_exists('posix_kill')) {
    $reset(); $add('b'); $add('c'); $add('d'); skys_run(false);
    $order = skys_extra_ids(); $keyById = array_flip($ID); $kill = $keyById[$order[0]];
    foreach (['b', 'c', 'd'] as $k) $mset($k, $pics($k, ["$k neu" => 'x']), 3);
    $GLOBALS['__sky_http'] = function (string $url) use ($multi, $kOf, $kill) {
        if ($kOf($url) === $kill && str_contains($url, 'getLatestCommit')) posix_kill(posix_getpid(), 9);
        return $multi($url);
    };
    $day = function () use ($later): void { $later(); $pid = pcntl_fork(); if ($pid === 0) { skys_run(true); posix_kill(posix_getpid(), 9); } pcntl_waitpid($pid, $s); };
    $day();
    $stands = fn() => array_map(fn($id) => count(skys_with($id, 'skys_stands')), $order);
    t($stands() === [1, 1, 1] && (skys_read("$dir/lauf.json")['reihum'] ?? '') === $order[0], 'Absturz mitten im ersten weiteren Konto: es ist vorher gemerkt');
    $day();
    t($stands() === [1, 2, 2], '… ab Tag 2 sind die anderen dran (' . json_encode($stands()) . ')');
    $GLOBALS['__sky_http'] = $multi;
}

// zu viele Verweise in der CAR-Datei
$reset(); $add('b', true);
foreach (['__skys_max_refs' => 1, '__skys_max_refs_rec' => 0] as $hook => $max) {
    $GLOBALS[$hook] = $max; $later(); skys_run(true);
    t(str_contains($in('ich', 'skys_stand')['fehler'], 'zu viele Bilder') && str_contains($in('b', 'skys_stand')['fehler'], 'zu viele Bilder') && $files('b') === [[], []], "Grenze der genannten Bilder ($hook): verworfen, nichts gespeichert");
    unset($GLOBALS[$hook]);
}

// Dateinamen beim Herunterladen
$later(); skys_run(true);
$name = fn(string $k, string $what) => $in($k, fn() => preg_match('/filename="([^"]+)"/', implode("\n", skys_download($what)[0]), $x) ? $x[1] : '');
t(preg_match('/^bluesky-sicherung-beta\.example\.org-\d{8}\.car$/D', $name('b', 'car')) === 1 && preg_match('/^beitraege-name\.example\.org-\d{8}\.json$/D', $name('ich', 'json')) === 1, 'Dateiname mit Handle');
$in('b', fn() => skys_cfg_save(['handle' => "x\"\r\n/../y"] + skys_cfg()));
t(preg_match('/^bluesky-sicherung-' . $ID['b'] . '-\d{8}\.car$/D', $name('b', 'car')) === 1, 'Dateiname bei unbrauchbarem Handle: Kennung');

// konto_id, die kein Text ist, trifft nie „Mein Konto“
$mine = $files('ich');
foreach ([['x'], 5, null, true, ' '] as $x) if (msg(fn() => $kp(['befehl' => 'loeschen', 'ja' => '1', 'konto_id' => $x])) === '') t(false, 'konto_id angenommen: ' . json_encode($x));
t($files('ich') === $mine && is_file("$dir/einstellungen.json") && count(skys_extra_ids()) === 1, 'konto_id ohne Text bzw. leer gemeint: abgelehnt, nichts gelöscht');

// ein Formular je weiterem Konto
$kp(['befehl' => 'optionen', 'konto_id' => $ID['b'], 'notiz' => 'Neu', 'limit_gb' => '7']);
$h = $in('b', fn() => skys_extra_row(''));
t($in('b', 'skys_cfg')['limit_gb'] === 7 && $in('b', 'skys_cfg')['notiz'] === 'Neu' && $in('b', 'skys_cfg')['bilder'] === false && substr_count($h, '>Speichern</button>') === 1 && !str_contains($h, 'value="grenze"')
    && str_contains(msg(fn() => $kp(['befehl' => 'optionen', 'konto_id' => $ID['b'], 'limit_gb' => '0'])), 'zwischen'), 'Notizname, Bilder und Grenze mit einem „Speichern“');

// „Alles löschen“ während eines Laufs (bei „Mein Konto“ bzw. bei einem weiteren)
foreach (['ich', 'b'] as $bei) {
    $reset(); $add('b'); $add('c'); skys_run(false); skys_write("$dir/vorschlag.json", '{}'); skys_write("$dir/lauf.json", '{}');
    foreach (['ich', 'b', 'c'] as $k) $mset($k, $pics($k, ["$k neu" => 'x']), 3);
    $done = false;
    $GLOBALS['__sky_http'] = function (string $url) use ($multi, $kOf, $bei, $kp, &$done, $dir) {
        if (!$done && $kOf($url) === $bei && str_contains($url, 'getRepo')) { $done = true; $kp(['befehl' => 'alles_loeschen', 'ja' => '1']); t(!is_file("$dir/vorschlag.json") && !is_file("$dir/lauf.json"), 'Vorschlag und Reihum-Merker sofort weg'); }
        return $multi($url);
    };
    $later(); skys_run(true);
    if (glob("$dir/*")) echo implode(" ", glob("$dir/{,*/,*/*/}*", GLOB_BRACE)), "\n";
    t($done && !glob("$dir/*") && !glob("$dir/weitere/*"), "„Alles löschen“ während des Laufs (bei $bei): nach diesem Lauf kein Rest");
    $GLOBALS['__sky_http'] = $multi;
}

// ein Konto, das nie fertig wird
$reset(); $add('b'); $M['b']['langsam'] = SKYS_EXTRA_SECS + 100;
for ($i = 1; $i <= SKYS_STUCK_DAYS; $i++) {
    if ($i === SKYS_STUCK_DAYS) t(!str_contains($card(), '<span>Zu groß</span>'), 'Hinweis erst nach ' . SKYS_STUCK_DAYS . ' Tagen');
    $later(); skys_run(true);
}
$h = $card();
t($in('b', 'skys_stand')['zeit_tage'] === SKYS_STUCK_DAYS && str_contains($h, '<span>Zu groß</span>') && str_contains($h, 'nicht fertig') && $in('ich', 'skys_stand')['zeit_tage'] === 0, 'nie fertig: ehrlicher Hinweis statt „Wartet“');
$M['b']['langsam'] = 0; $later(); skys_run(true);
t($in('b', 'skys_stand')['zeit_tage'] === 0 && !str_contains($card(), '<span>Zu groß</span>') && count($files('b')[0]) === 1, 'geht es wieder, verschwindet der Hinweis');
$kp(['befehl' => 'alles_loeschen', 'ja' => '1']);
$GLOBALS['__net_http'] = $oldNet; $GLOBALS['__atp_dns'] = $oldDns; $GLOBALS['__sky_http'] = $oldSky; $W['calls'] = [];
$fresh(); skys_run(false);

// ---------------------------------------------------------------- M2: weder Protokoll noch öffentliches Wörterbuch nennen die Funktion
$rows = [];
foreach (['audit_log' => 0, 'event_log' => 1, 'admin_audit' => 2] as $tb => $i) $rows[$tb] = $db->query("SELECT * FROM $tb WHERE id > " . (int)$protStart[$i])->fetchAll(PDO::FETCH_ASSOC);
$rows['log_outbox'] = $db->query('SELECT * FROM log_outbox')->fetchAll(PDO::FETCH_ASSOC);
t($rows['audit_log'] && !preg_match('/bluesky|sicherung|skys/i', (string)json_encode($rows, JSON_UNESCAPED_UNICODE)), 'Protokoll, Ereignis-Log und Audit-Log: kein „Bluesky“, „Sicherung“, „skys“');
$dict = (string)file_get_contents("$root/assets/js/site-dict.js") . (string)file_get_contents("$root/assets/i18n/site.tsv");
$own = array_filter(file("$root/inc/data/sky_sicherung.tsv", FILE_IGNORE_NEW_LINES), fn($l) => $l !== '' && !str_starts_with($l, '//'));
t(!str_contains($dict, 'Bluesky-Sicherung') && !str_contains($dict, 'Sicherung: Konto') && count($own) > 60 && !array_filter($own, fn($l) => count(explode("\t", $l)) !== 4), 'Wörterbuch: nur inc/data, 4 Spalten');

// ---------------------------------------------------------------- Werkzeug „alter“ (für ghostnode check)
$tool = function (string $cmd) use ($root): array { $p = proc_open([PHP_BINARY, "$root/tools/zusatz93.php", $cmd], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp); $o = stream_get_contents($pp[1]); return [proc_close($p), trim($o)]; };
$st = skys_stand(); $st['letzter_ok'] = time() - 5 * 86400; skys_stand_save($st);
[$rc, $o] = $tool('alter');
t($rc === 0 && abs((int)$o - 5 * 86400) < 60, 'alter: Sekunden seit der letzten guten Sicherung');
$c = skys_cfg(); skys_cfg_save(['an' => false] + $c);
t($tool('alter') === [0, '-'] && $tool('auftrag') === [0, ''] && $tool('quatsch')[0] === 2, 'alter: aus = „-“; unbekannter Aufruf');

// ---------------------------------------------------------------- echter Abruf (curl) gegen einen Attrappen-Server auf 127.0.0.1
$GLOBALS['__skys_now'] = null; unset($GLOBALS['__sky_http']);
file_put_contents("$tmp/srv.php", '<?php $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if ($p === "/gross") { for ($i = 0; $i < 64; $i++) echo str_repeat("x", 4096); }
elseif ($p === "/schnell") { echo str_repeat("y", 12000000); }
elseif ($p === "/um") { header("Location: /klein", true, 302); }
elseif ($p === "/nein") { http_response_code(404); echo "nicht da"; }
elseif ($p === "/voll") { http_response_code(429); header("Retry-After: 5"); }
else echo "hallo";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$tmp/srv.php"], [1 => ['file', "$tmp/srv.log", 'a'], 2 => ['file', "$tmp/srv.log", 'a']], $pipes);
register_shutdown_function(static function () use (&$proc) { if (is_resource($proc)) proc_terminate($proc); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$base = "http://127.0.0.1:$port";
t(msg(fn() => skys_http("$base/klein", null, 100)) !== '', 'ohne Test-Haken: 127.0.0.1 abgelehnt');
$GLOBALS['__skys_local'] = true;
$f = fopen("$tmp/dl", 'w+'); $r = skys_http("$base/um", $f, 100); rewind($f);
t($r['code'] === 200 && stream_get_contents($f) === 'hallo' && $r['bytes'] === 5, 'curl: auf die Platte, Weiterleitung geprüft verfolgt');
ftruncate($f, 0); rewind($f);
t(str_contains(msg(fn() => skys_http("$base/gross", $f, 10000)), 'größer als erlaubt') && fstat($f)['size'] <= 10000, 'curl: Grenze bricht den Abruf ab');
ftruncate($f, 0); rewind($f); $r = skys_http("$base/nein", $f, 1000);
t($r['code'] === 404 && fstat($f)['size'] === 0, 'curl: Fehlerantworten landen nicht in der Datei');
$r = skys_http("$base/voll", null, 1000);
t($r['code'] === 429 && ($r['headers']['retry-after'] ?? '') === '5', 'curl: Kopfzeilen für die Bremse');
t(msg(fn() => skys_http("$base/klein", null, 100, fn() => 'zeit')) === 'zeit', 'curl: Abbruch von außen');
$GLOBALS['__net_resolve'] = fn(string $h) => ['127.0.0.1'];
t(skys_http("http://nur-geprueft.example.org:$port/klein", null, 100)['body'] === 'hallo', 'curl verbindet genau mit der geprüften IP (kein zweites Nachschlagen)');
$f2 = fopen("$tmp/dl2", 'w+'); $t0 = microtime(true); $r = skys_http("$base/schnell", $f2, 20000000); $dauer = microtime(true) - $t0; fclose($f2);
t($r['bytes'] === 12000000 && $dauer >= 1.5, 'curl: höchstens 5 MB/s (12 MB in ' . round($dauer, 1) . ' s)');
fclose($f); proc_terminate($proc);

// ---------------------------------------------------------------- über admin.php (echter Aufruf: Rechte, CSRF, Herunterladen)
pages_sync();
$router = "$tmp/router.php";
file_put_contents($router, '<?php ' . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '') . 'define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); chdir(' . var_export($root, true) . ');
$f = ltrim(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/");
if ($f === "__login") { require ' . var_export("$root/inc/core/pages.php", true) . '; require ' . var_export("$root/tools/tests/_2fa.php", true) . '; auth_session(); test_2fa_login((int)$_GET["u"]); echo "ok"; exit; }
if (!preg_match("/^[A-Za-z0-9_-]+\.php$/", $f) || !is_file($f)) return false;
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$env = array_merge(getenv(), array_fill_keys(['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY'], 'http://127.0.0.1:9'), ['no_proxy' => '127.0.0.1,localhost']);
$web = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'allow_url_fopen=0', '-S', "127.0.0.1:$port", '-t', $root, $router], [1 => ['file', "$tmp/web.log", 'a'], 2 => ['file', "$tmp/web.log", 'a']], $wp, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
register_shutdown_function(static function () use (&$web) { if (is_resource($web)) proc_terminate($web); });
$http = static function (string $path, string $jar, ?array $data = null) use ($port): array {
    $h = [];
    $c = curl_init("http://127.0.0.1:$port/$path");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_PROXY => '', CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 Firefox/140.0', 'Accept-Language: de'],
        CURLOPT_HEADERFUNCTION => function ($x, $l) use (&$h) { $h[] = trim($l); return strlen($l); }]);
    if ($data !== null) curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($data));
    $body = (string)curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
    curl_close($c);
    return [$code, $body, implode("\n", $h)];
};
skys_cfg_save(['an' => true] + skys_cfg());
$carBytes = (string)file_get_contents(skys_newest()['base'] . '.car');
foreach (['Besitzerin' => $OWN, 'RootAdmin' => $SU, 'Admin' => $ADM, 'Mitglied' => $MEM] as $who => $uid) {
    $jar = "$tmp/jar$uid";
    $http("__login?u=$uid", $jar);
    [$code, $page] = $http('admin.php?tab=ghostsky', $jar);
    preg_match('/name="_csrf" value="([^"]+)"/', $page, $m);
    $send = ['action' => 'skys_do', 'tab' => 'ghostsky', 'befehl' => 'laden_car', '_csrf' => $m[1] ?? ''];
    [$dc, $body, $head] = $http('admin.php?tab=ghostsky', $jar, $send);
    if ($who === 'Besitzerin') {
        t($code === 200 && str_contains($page, 'Bluesky-Sicherung') && !preg_match('/Warning:|Fatal error|Notice:|Deprecated:/', $page), 'admin.php: Besitzerin sieht die Karte ohne PHP-Meldungen');
        t($dc === 200 && $body === $carBytes && stripos($head, 'attachment; filename="bluesky-sicherung-') !== false && stripos($head, 'private, no-store') !== false && stripos($head, 'nosniff') !== false, 'admin.php: CAR gestreamt, byte-gleich, Kopfzeilen');
        [$jc, $jb] = $http('admin.php?tab=ghostsky', $jar, ['befehl' => 'laden_json'] + $send);
        t($jc === 200 && is_array(json_decode($jb, true)) && count(json_decode($jb, true)) === 5, 'admin.php: lesbare Fassung');
        [$nc, $nb] = $http('admin.php?tab=ghostsky', $jar, ['_csrf' => 'falsch'] + $send);
        t($nc === 403 && $nb !== $carBytes, 'admin.php: falsches CSRF-Token abgelehnt');
        [$ac] = $http('admin.php?tab=ghostsky', $jar, ['befehl' => 'aus', '_csrf' => ''] + $send);
        t($ac === 403 && skys_cfg()['an'] === true, 'admin.php: ohne CSRF-Token keine Änderung');
    } else {
        // weder Karte noch Protokoll noch Übersetzungen verraten etwas
        t(!str_contains($page, 'Bluesky-Sicherung') && !str_contains($page, 'sky_sicherung') && !str_contains($page, 'Bluesky backup') && !str_contains($page, 'skys_do') && !str_contains($page, $DID) && $body !== $carBytes && !str_contains($head, 'bluesky-sicherung'), "admin.php: $who sieht und lädt nichts (HTTP $dc)");
    }
}
[$gc, $gb, $gh] = $http('admin.php?tab=ghostsky', "$tmp/jar-gast", ['action' => 'skys_do', 'befehl' => 'laden_car']);
t($gb !== $carBytes && !str_contains($gh, 'bluesky-sicherung') && !str_contains($gb, 'Bluesky-Sicherung') && !str_contains($gb, 'skys_do'), "admin.php: Gast bekommt nichts (HTTP $gc)");
proc_terminate($web);

// ---------------------------------------------------------------- aufräumen
$rm = function (string $d) use (&$rm) { foreach (array_diff(scandir($d), ['.', '..']) as $x) is_dir("$d/$x") ? $rm("$d/$x") : unlink("$d/$x"); rmdir($d); };
$rm($tmp);
echo "\n" . ($n - $fails) . " von $n ok\n";
exit($fails ? 1 : 0);
