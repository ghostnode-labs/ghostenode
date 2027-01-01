<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Bluesky-Sicherung (inc/modules/sky_sicherung.php, inc/admin/sky_sicherung_card.php, tools/sky-sicherung.php).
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
function ch(int $major, int $v): string {
    if ($v < 24) return chr($major << 5 | $v);
    foreach ([24 => 'C', 25 => 'n', 26 => 'N', 27 => 'J'] as $info => $f) if ($info === 27 || $v < (1 << (8 << ($info - 24)))) return chr($major << 5 | $info) . pack($f, $v);
    return '';
}
function cb(mixed $v): string {
    if ($v === null) return "\xf6";
    if (is_bool($v)) return $v ? "\xf5" : "\xf4";
    if (is_int($v)) return $v >= 0 ? ch(0, $v) : ch(1, -1 - $v);
    if (is_string($v)) return ch(3, strlen($v)) . $v;
    if ($v instanceof SkysBytes) return ch(2, strlen($v->bin)) . $v->bin;
    if ($v instanceof SkysCid) return ch(6, 42) . ch(2, strlen($v->bin) + 1) . "\0" . $v->bin;
    if (array_is_list($v)) return ch(4, count($v)) . implode('', array_map('cb', $v));
    $o = ch(5, count($v));
    foreach ($v as $k => $x) $o .= cb((string)$k) . cb($x);
    return $o;
}
function cidbin(string $data, int $codec = 0x71): string { return "\x01" . chr($codec) . "\x12\x20" . hash('sha256', $data, true); }
function blobcid(string $data): string { return skys_cid_str(cidbin($data, 0x55)); }
function ref(string $data, string $mime): array { return ['$type' => 'blob', 'ref' => new SkysCid(cidbin($data, 0x55)), 'mimeType' => $mime, 'size' => strlen($data)]; }
function vi(int $v): string { $o = ''; do { $b = $v & 127; $v >>= 7; $o .= chr($v ? $b | 128 : $b); } while ($v); return $o; }
/** [„sammlung/schlüssel“ => Datensatz] → CAR; ab 3 Einträgen mit Unterbäumen (l und t) */
function mkcar(array $records, string $did, string $rev, array $opt = []): string {
    ksort($records, SORT_STRING);
    $blocks = [];
    $put = function (mixed $v) use (&$blocks): SkysCid { $d = cb($v); $c = cidbin($d); $blocks[$c] = $d; return new SkysCid($c); };
    $node = function (array $keys, ?SkysCid $l = null, array $trees = []) use ($records, $put): SkysCid {
        $e = []; $prev = '';
        foreach ($keys as $i => $k) {
            $p = 0; while ($p < min(strlen($prev), strlen($k)) && $prev[$p] === $k[$p]) $p++;
            $e[] = ['p' => $p, 'k' => new SkysBytes(substr($k, $p)), 'v' => $put($records[$k]), 't' => $trees[$i] ?? null];
            $prev = $k;
        }
        return $put(['l' => $l, 'e' => $e]);
    };
    $keys = array_map('strval', array_keys($records));
    if (count($keys) < 3) $tree = $node($keys);
    else $tree = $node([$keys[1]], $node([$keys[0]]), [$node(array_slice($keys, 2))]);
    $commit = $put(['did' => $opt['did'] ?? $did, 'version' => 3, 'data' => $tree, 'rev' => $rev, 'prev' => null, 'sig' => new SkysBytes(str_repeat("\1", 64))]);
    $head = cb(['version' => $opt['version'] ?? 1, 'roots' => [$commit]]);
    $o = vi(strlen($head)) . $head;
    foreach ($blocks as $c => $d) { if (($opt['drop'] ?? '') !== '' && str_contains($d, $opt['drop'])) continue; $o .= vi(36 + strlen($d)) . $c . $d; }
    return $o;
}
function post(string $text, array $extra = []): array { return ['$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => '2027-01-01T12:00:00Z'] + $extra; }
function records(int $n, array $extra = []): array { $o = []; for ($i = 0; $i < $n; $i++) $o[sprintf('app.bsky.feed.post/3kaaaaaaaa%03d', $i)] = post("Beitrag $i"); return $o + $extra; }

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
$audits = fn(string $a) => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE action = ' . $db->quote($a))->fetchColumn();
$post = fn(array $in) => admin_skys_post($in);
$view = function () { ob_start(); admin_gsky_view(); return ob_get_clean(); };
$actions = [['befehl' => 'pruefen', 'konto' => $HANDLE], ['befehl' => 'uebernehmen', 'did' => $DID], ['befehl' => 'an'], ['befehl' => 'aus'], ['befehl' => 'jetzt'], ['befehl' => 'grenze', 'limit_gb' => '1'],
    ['befehl' => 'klein_ok'], ['befehl' => 'loeschen', 'ja' => '1'], ['befehl' => 'laden_car'], ['befehl' => 'laden_json']];
$nothing = function () use ($dir, $post, $actions) { foreach ($actions as $a) if ($post($a) !== '') return false; return !glob("$dir/*") && !glob("$dir/repo/*"); };

unset($_SESSION['auth']); current_user(true);
t(!skys_owner(null) && skys_cards(null) === '' && $nothing(), 'Gast: keine Karte, keine Aktion');
foreach (['Mitglied' => $MEM, 'Admin (system.manage, 2FA)' => $ADM, 'RootAdmin (2FA)' => $SU] as $who => $uid) {
    $login($uid); $h = $view(); $before = $audits('Aktion verweigert');
    t(!skys_may(current_user()) && skys_cards(current_user()) === '' && !str_contains($h, 'Bluesky-Sicherung') && !str_contains($h, 'skys_do') && $nothing() && $audits('Aktion verweigert') === $before + count($actions), "$who: nichts sichtbar, jede Aktion still verworfen + protokolliert");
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
$a = $audits('Bluesky-Sicherung eingeschaltet');
$post(['befehl' => 'uebernehmen', 'did' => $DID]);
t(skys_cfg()['an'] === true && skys_cfg()['did'] === $DID && skys_request_pending() !== null && $audits('Bluesky-Sicherung eingeschaltet') === $a + 1, 'Übernehmen: an, Auftrag, Audit');

// ---------------------------------------------------------------- erster Lauf
$line = skys_run(false);
$st = skys_stand(); $s = skys_stands();
t($line === 'gesichert' && count($s) === 1 && count(glob("$dir/blobs/b*")) === 3 && $st['fehler'] === '' && $st['letzter_ok'] === $NOW && $st['offen'] === 0 && skys_request_pending() === null, 'erster Lauf: CAR + 3 Blobs, Auftrag weg (' . $line . ' ' . $st['fehler'] . ')');
$modes = array_map(fn($f) => fileperms($f) & 0777, array_merge(glob("$dir/repo/*"), glob("$dir/blobs/*"), glob("$dir/*.json")));
t(array_unique($modes) === [0600] && (fileperms("$dir/repo") & 0777) === 0700 && !glob("$dir/{,repo/,blobs/}.tmp-*", GLOB_BRACE), 'Dateien 0600, Ordner 0700, keine Reste');
t($calls('listBlobs') === 2 && $calls('getBlob') === 3 && count($slept) > 0, 'Blobliste seitenweise, nacheinander, gedrosselt');
$W['calls'] = [];
t(skys_run(false) === '' && $W['calls'] === [], 'ohne Auftrag tut der Auftrags-Lauf nichts');
$line = skys_run(true);
t($line === 'gesichert' && $calls('getRepo') === 0 && $calls('getBlob') === 0 && count(skys_stands()) === 1, 'unveränderte rev: kein neues CAR, vorhandene Blobs nicht noch einmal');
$h = skys_cards(current_user());
t(preg_match('/Beiträge:<\/span> <b data-no-i18n>5</', $h) === 1 && preg_match('/Likes:<\/span> <b data-no-i18n>2</', $h) === 1 && preg_match('/Bilder und Videos:<\/span> <b data-no-i18n>3</', $h) === 1
    && str_contains($h, 'Jetzt sichern') && str_contains($h, '>Aus</button>') && str_contains($h, 'Neuestes CAR') && !str_contains($h, '<script') && !str_contains($h, 'type="password"'), 'Karte: Zahlen und Knöpfe');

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
$later(40 * 86400); $n0 = count(skys_stands());
$setRepo(records(1), '3kaaaaaaaaaa5'); $W['blobs'] = [];
t(skys_run(true) === 'gesichert' && count(skys_stands()) === $n0 + 1 && skys_stand()['geschrumpft'] === true, 'weniger als die Hälfte: Warnung, ältere Stände (auch > 30 Tage) bleiben');
t(str_contains(skys_cards(current_user()), 'Ältere Stände werden deshalb nicht gelöscht'), 'Karte warnt');
$later(100 * 86400); $setRepo([], '3kaaaaaaaaaa6');
t(skys_run(true) === 'gesichert' && count(skys_stands()) === $n0 + 2 && count(glob("$dir/blobs/b*")) === 4 && skys_stand()['geschrumpft'], 'leeres Konto löscht nie ältere Stände oder Blobs');
$later(); $post(['befehl' => 'klein_ok']);
t(skys_run(false) === 'gesichert' && !skys_stand()['geschrumpft'] && count(skys_stands()) < $n0 + 2, 'erst die Bestätigung „Das war Absicht“ gibt das Aufräumen wieder frei');

// ---------------------------------------------------------------- Aufbewahrung
$post(['befehl' => 'loeschen', 'ja' => '1']);
t(!glob("$dir/repo/*") && !glob("$dir/blobs/*") && !is_file("$dir/stand.json") && !is_file("$dir/einstellungen.json") && $audits('Bluesky-Sicherung gelöscht') === 1, 'Löschen: alles weg, Audit');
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
t(str_contains(skys_run(false), 'Speichergrenze') && !skys_stands(), 'Gesamtgrenze');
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
t($audits('Bluesky-Sicherung ausgeschaltet') === 1 && msg(fn() => $post(['befehl' => 'jetzt'])) !== '' && skys_run(true) === '', 'ausgeschaltet: kein Lauf');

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
t($body === $W['car'] && in_array('X-Content-Type-Options: nosniff', $head, true) && in_array('Cache-Control: private, no-store', $head, true) && (bool)preg_grep('/^Content-Disposition: attachment; filename="bluesky-sicherung-\d{8}\.car"$/', $head), 'CAR: Inhalt, attachment, nosniff, privat');
[$head, $body] = $get('json');
$j = json_decode($body, true);
$bild = array_values(array_filter((array)$j, fn($p) => str_starts_with($p['text'], 'Mit <script>')))[0] ?? [];
t(is_array($j) && count($j) === 5 && ($bild['links'] ?? []) === ['https://example.org/a'] && ($bild['medien'][0]['datei'] ?? '') === 'blobs/' . blobcid($IMG) && $bild['medien'][0]['beschreibung'] === 'ein Bild'
    && $bild['antwort_auf'] === 'at://eltern' && $bild['zitat'] === 'at://did:plc:q/app.bsky.feed.post/1' && $bild['zeit'] === '2027-01-01T12:00:00Z' && str_starts_with($bild['uri'], "at://$DID/app.bsky.feed.post/"), 'lesbare Fassung: Text, Zeit, Links, Bilder, Verweise');
t(count(preg_grep('/attachment; filename="beitraege-\d{8}\.json"/', $head)) === 1, 'JSON als Anhang');
foreach (['laden_../../etc', 'laden_', 'laden_json/..', 'x'] as $c) if (msg(fn() => $post(['befehl' => $c, 'datei' => '../../x'])) === '') t(false, "Befehl $c angenommen");
$fresh(); $setRepo($recs + ['app.bsky.feed.post/3kq' => post('schief', ['facets' => [new SkysCid(cidbin('q'))]])], '3kaaaaaaaaaa2'); skys_run(false);
t(count((array)json_decode($get('json')[1], true)) === 6, 'schief geformter Datensatz: lesbare Fassung bleibt gültiges JSON');
$fresh(); skys_run(false);
$GLOBALS['__sky_http'] = function () { throw new TypeError('unerwartet'); }; $later(); skys_run(true);
t(str_contains(skys_stand()['fehler'], 'Unerwarteter Fehler'), 'unerwartete Fehler erscheinen in der Karte');
$GLOBALS['__sky_http'] = $inner; skys_run(true);
t(msg(fn() => skys_download('../x')) !== '', 'Herunterladen ohne Pfad-Angaben: nur „car“ oder „json“');
$a = $audits('Bluesky-Sicherung heruntergeladen'); $post(['befehl' => 'laden_car']);
$det = (string)json_encode($db->query("SELECT detail FROM audit_log WHERE action LIKE 'Bluesky-Sicherung%'")->fetchAll(PDO::FETCH_COLUMN));
t($audits('Bluesky-Sicherung heruntergeladen') === $a + 1 && !str_contains($det, 'did:') && !str_contains($det, 'example'), 'Herunterladen protokolliert, ohne Inhalte');

// ---------------------------------------------------------------- anderes Konto
$GLOBALS['__atp_dns'] = fn(string $name) => ['did=did:plc:' . str_repeat('c', 24)];
$o = $GLOBALS['__net_http'];
$GLOBALS['__net_http'] = fn(string $m, string $u) => str_starts_with($u, 'https://plc.directory/') ? $json(['id' => 'did:plc:' . str_repeat('c', 24), 'alsoKnownAs' => ['at://zwei.example.org'], 'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => $PDS]]]) : $o($m, $u);
t(str_contains(msg(fn() => $post(['befehl' => 'pruefen', 'konto' => 'zwei.example.org'])), 'anderen Kontos') && skys_cfg()['did'] === $DID, 'ein zweites Konto erst nach dem Löschen');
$GLOBALS['__net_http'] = $o;

// ---------------------------------------------------------------- Werkzeug „alter“ (für ghostnode check)
$tool = function (string $cmd) use ($root): array { $p = proc_open([PHP_BINARY, "$root/tools/sky-sicherung.php", $cmd], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp); $o = stream_get_contents($pp[1]); return [proc_close($p), trim($o)]; };
$st = skys_stand(); $st['letzter_ok'] = time() - 5 * 86400; skys_stand_save($st);
[$rc, $o] = $tool('alter');
t($rc === 0 && abs((int)$o - 5 * 86400) < 60, 'alter: Sekunden seit der letzten guten Sicherung');
$c = skys_cfg(); skys_cfg_save(['an' => false] + $c);
t($tool('alter') === [0, '-'] && $tool('auftrag') === [0, ''] && $tool('quatsch')[0] === 2, 'alter: aus = „-“; unbekannter Aufruf');

// ---------------------------------------------------------------- echter Abruf (curl) gegen einen Attrappen-Server auf 127.0.0.1
$GLOBALS['__skys_now'] = null; unset($GLOBALS['__sky_http']);
file_put_contents("$tmp/srv.php", '<?php $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if ($p === "/gross") { for ($i = 0; $i < 64; $i++) echo str_repeat("x", 4096); }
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
        // Das Protokoll (Recht audit.view) nennt die Aktionen – Karte, Formulare und Daten gibt es nicht
        t(!str_contains($page, '// Bluesky-Sicherung') && !str_contains($page, 'skys_do') && !str_contains($page, $DID) && $body !== $carBytes && !str_contains($head, 'bluesky-sicherung'), "admin.php: $who sieht und lädt nichts (HTTP $dc)");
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
