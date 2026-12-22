<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: verschlüsselte Foto-Alben in der GhostCommunity (inc/modules/community_albums.php, albums.php mit Album-Format mv 1/2).
 * Web läuft über community.php (Sitzung + CSRF, Datei-Feld „ct“), die App über nexusalbum.php (Geräte-Token) – beide gegen denselben
 * eingebauten PHP-Server. Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten, Zufallsbytes statt Chiffretext, einfarbige Kacheln.
 *   php tools/tests/community_albums_test.php   (SQLite)      php tools/ci/my.php tools/tests/community_albums_test.php   (MySQL/MariaDB)
 * Liegen die Browser-Module (assets/js/gc-albumcrypt.js bzw. GC_JS_DIR) und node vor, prüft zusätzlich checkMembers() die Server-Antworten.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngcal-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/gchooks.php';
require_once $root . '/inc/modules/albums.php';
require_once $root . '/inc/modules/community_albums.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
/** Fehlermeldung einer Aktion ('' = kein Fehler) */
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: get_class($e); } }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db(); $adb = al_db();
$tag = bin2hex(random_bytes(3));

// ---------- Konten ----------
auth_create('chefin' . $tag, 'Test-Passwort-123!', 1, 'Chefin');
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $role('AlbUse', ['community.use']); $rNo = $role('AlbNo', []);
$mk = function (string $k, bool $vrc, ?int $r = null) use ($tag, $rUse, $adb): array {
    $uid = auth_create('alb' . $k . $tag, 'Test-Passwort-123!', $r ?? $rUse, 'Name ' . $k);
    $vid = 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-' . substr(md5($k . $tag), 8, 12);
    if ($vrc) vrc_save_account($uid, ['id' => $vid, 'displayName' => 'VR ' . $k], ['auth' => 'x']);
    $p = ['uid' => $uid, 'id' => $vrc ? $vid : 'gn_' . $uid, 'name' => $k];
    if (($r ?? $rUse) !== $rUse) return $p;
    gid_who(user_load($uid));
    $kp = sodium_crypto_sign_keypair();
    $p += ['sk' => sodium_crypto_sign_secretkey($kp), 'dev' => substr(hash('sha256', sodium_crypto_sign_publickey($kp)), 0, 16), 'pub' => nx_cid_out($p['id'])];
    $adb->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen) VALUES (?, ?, 'x', ?, 1, 'x', 'x', ?, ?)")
        ->execute([$p['dev'], $p['id'], base64_encode(sodium_crypto_sign_publickey($kp)), time(), time()]);
    if ($vrc) $p['token'] = nx_device_token($p['id'], 'Test-App');
    return $p;
};
// anna, ben, cora mit VRChat (nutzen App und Web); gina, gero nur GhostID
$anna = $mk('anna', true); $ben = $mk('ben', true); $cora = $mk('cora', true); $gina = $mk('gina', false); $gero = $mk('gero', false); $no = $mk('no', false, $rNo);

// ---------- Server ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . ');'
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); echo csrf_token(); exit; }'
    . ' if ($f === "nexusalbum.php") $_SERVER["REMOTE_ADDR"] = "10." . random_int(1, 250) . "." . random_int(1, 250) . "." . random_int(1, 250);'   // Bremse je IP
    . ' if ($f === "community.php" || $f === "nexusalbum.php") { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-d', 'upload_max_filesize=20M', '-d', 'post_max_size=30M', '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $path, $post, array $head = [], string $jar = '') use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $head]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $tmp . '/' . $jar, CURLOPT_COOKIEFILE => $tmp . '/' . $jar]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return [$code, substr($r, 0, $hs), substr($r, $hs)];
};
$sess = [];
$login = function (array $p) use (&$sess, $http, $port): array {
    if (!isset($sess[$p['uid']])) {
        [, , $csrf] = $http('/__login?uid=' . $p['uid'], null, [], 'jar' . $p['uid']);
        $sess[$p['uid']] = ['X-CSRF-Token: ' . trim($csrf), 'Origin: http://127.0.0.1:' . $port, 'Accept: application/json'];
    }
    return $sess[$p['uid']];
};
/** GhostCommunity wie assets/js/community-app.js: Formularfelder, Listen als JSON; $ct = Datei-Feld. → JSON-Array bzw. ['bin' => …] */
$web = function (array $p, string $act, array $in = [], ?string $ct = null) use ($http, $login, $tmp): array {
    $f = ['act' => 'album_' . $act];
    foreach ($in as $k => $v) $f[$k] = is_array($v) ? json_encode($v) : (string)$v;
    if ($ct !== null) { file_put_contents($tmp . '/ct', $ct); $f['ct'] = new CURLFile($tmp . '/ct'); }
    [$code, $hd, $body] = $http('/community.php', $f, $login($p), 'jar' . $p['uid']);
    if (stripos($hd, 'Content-Disposition: attachment') !== false) return ['bin' => $body, 'head' => $hd];
    $j = json_decode($body, true);
    return is_array($j) ? $j + ['code' => $code] : ['error' => 'kein JSON (' . $code . '): ' . substr($body, 0, 200), 'code' => $code];
};
/** VRC Nexus über nexusalbum.php; $mv = 0: alte App ohne „mv“ */
$app = function (array $p, string $act, array $in = [], int $mv = 0) use ($http): array {
    [$code, $hd, $body] = $http('/nexusalbum.php?a=' . $act, json_encode($in + ($mv ? ['mv' => $mv] : []) + ['token' => $p['token']]), ['Content-Type: application/json']);
    if (stripos($hd, 'application/json') === false) return ['bin' => $body, 'code' => $code];
    return (array)json_decode($body, true) + ['code' => $code];
};
$errOf = fn(array $r): string => (string)($r['error'] ?? '');
/** hochladen wie der Browser: Epoche aus „members“, Chiffretext als Datei */
$put = function (array $p, int $album, ?string $bin = null, ?string $epoch = null, array $extra = []) use ($web): array {
    $epoch ??= (string)($web($p, 'members', ['album' => $album])['epoch'] ?? '');
    $bin ??= random_bytes(300);
    return $web($p, 'put', $extra + ['album' => $album, 'pid' => bin2hex(random_bytes(16)), 'kid' => bin2hex(random_bytes(8)), 'epoch' => $epoch, 'dev' => $p['dev'], 'meta' => base64_encode(random_bytes(60))], $bin);
};
$count = fn(string $sql, array $a = []) => (function () use ($adb, $sql, $a) { $st = $adb->prepare($sql); $st->execute($a); $v = (int)$st->fetchColumn(); $st->closeCursor(); return $v; })();
$tile = function (): string {   // einfarbige Kachel als „Klartext“ beim Melden
    $raw = str_repeat("\x00" . str_repeat("\x20\x80\xc0", 8), 8);
    $chunk = fn(string $type, string $d) => pack('N', strlen($d)) . $type . $d . pack('N', crc32($type . $d));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 8, 8, 8, 2, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw)) . $chunk('IEND', '');
};

// ---------- Epoche: Testvektoren (Browser/App) ----------
$vec = json_decode((string)file_get_contents($root . '/tools/tests/fixtures/e2e/mitglieder.json'), true)['vectors'] ?? [];
$av = array_values(array_filter($vec, fn($v) => $v['op'] === 'album_epoch'));
$okAll = $av !== []; $okOld = true;
foreach ($av as $v) {
    $ids = $v['in']['members']; $a = ['id' => $v['in']['album'], 'gen' => $v['in']['gen']];
    if (al_epoch($a, array_reverse($ids)) !== $v['epoch']) $okAll = false;
    if (($v['in']['mv'] ?? 1) < 2) { $old = $ids; sort($old); if (substr(hash('sha256', 'nexus-album-epoch|' . $a['id'] . '|' . $a['gen'] . '|' . implode(',', $old)), 0, 32) !== $v['epoch']) $okOld = false; }
}
t($okAll, 'al_epoch trifft alle ' . count($av) . ' Album-Vektoren (auch mv 2 mit gn-Kennung)');
t($okOld, 'mv 1: dieselbe Epoche wie mit der bisherigen Rechnung');
t(al_epoch(['id' => 1, 'gen' => 1], [$gina['id'], $anna['id']]) === al_epoch(['id' => 1, 'gen' => 1], [$gina['pub'], $anna['id']]) && str_starts_with($gina['pub'], 'gn_') && $gina['pub'] !== $gina['id'], 'Epoche wird über die öffentliche Kennung gerechnet');

// ---------- CSRF, Anmeldung, Recht, „Ansicht als Rolle“ ----------
$h = $login($anna);
$n0 = $count('SELECT COUNT(*) FROM album_albums');
[$c1] = $http('/community.php', ['act' => 'album_create', 'name' => 'Fremd'], [$h[1]], 'jar' . $anna['uid']);
[$c2] = $http('/community.php', ['act' => 'album_create', 'name' => 'Fremd'], [$h[0], 'Origin: https://boese.example'], 'jar' . $anna['uid']);
[$c3] = $http('/community.php', ['act' => 'album_create', 'name' => 'Fremd'], [$h[1]]);
t($c1 >= 400 && $c2 >= 400 && $c3 >= 300 && $count('SELECT COUNT(*) FROM album_albums') === $n0, "CSRF: ohne Token ($c1), fremde Herkunft ($c2), ohne Sitzung ($c3) → nichts angelegt");
$r = $web($no, 'list');
t(($r['code'] ?? 0) === 403 || str_contains($errOf($r), 'Recht'), 'ohne community.use kein Zugriff');
$prev = ['preview' => 5] + user_load($anna['uid']);
foreach (GCA_WRITE as $sub) t(err(fn() => gid_action($prev, 'album_' . $sub, ['album' => 1])) === 'Nicht während „Ansicht als Rolle“.', "„Ansicht als Rolle“: $sub gesperrt");
t(isset(gid_action($prev, 'album_list', [])['albums']), '„Ansicht als Rolle“: lesen geht');
t($errOf($web($anna, 'open_all')) === 'Unbekannte Aktion.' && err(fn() => gid_action(user_load($anna['uid']), 'album_cleanup', [])) === 'Unbekannte Aktion.', 'nur die aufgezählten Aktionen');

// ---------- Freunde-Album mv 1: Web und App ----------
$r = $web($anna, 'create', ['name' => 'Kacheln', 'kind' => 'friends', 'members' => [$ben['id'], $gina['pub']]]);
$alb = (int)($r['id'] ?? 0);
t($alb > 0 && $r['album']['mv'] === 1 && $r['album']['owner'] === $anna['id'], 'anlegen (Standard mv 1); gn-Kennung in der Einladungsliste wird bei mv 1 übergangen');
t($web($ben, 'list')['invites'][0]['id'] === $alb && $web($gina, 'list')['invites'] === [], 'nur die VRChat-Person ist eingeladen');
t(str_contains($errOf($web($anna, 'invite', ['album' => $alb, 'vrc_id' => $gina['pub']])), 'nur Mitglieder mit VRChat'), 'mv 1: gn-Konto nicht einladbar');
t(str_contains($errOf($web($ben, 'members', ['album' => $alb])), 'Nur für Mitglieder'), 'eingeladen, nicht angenommen → kein Zugriff');
t(str_contains($errOf($web($cora, 'accept', ['album' => $alb])), 'Keine Einladung'), 'annehmen nur mit Einladung');
t($web($ben, 'accept', ['album' => $alb])['ok'] === true, 'Einladung annehmen');
$m = $web($anna, 'members', ['album' => $alb]);
$sorted = [$anna['id'], $ben['id']]; sort($sorted, SORT_STRING);
t(array_column($m['members'], 'vrc_id') === $sorted && $m['owner'] === $anna['id'] && $m['mv'] === 1 && count($m['members'][0]['devices']) === 1, 'members: sortiert, mit Geräten');
$ma = $app($anna, 'members', ['album' => $alb]);
unset($ma['code']); $mw = $m; unset($mw['code']);
t($ma === $mw, 'alte App und Web lesen dieselbe Mitgliederliste und Epoche');
$bin = random_bytes(5000);
$p1 = $put($anna, $alb, $bin);
t(($p1['ok'] ?? false) === true && file_get_contents(al_file((int)$p1['id'])) === $bin, 'put: Datei-Feld wird als Bytes gespeichert' . $errOf($p1));
$g = $web($ben, 'get', ['album' => $alb, 'photo' => $p1['id']]);
t(($g['bin'] ?? '') === $bin && stripos($g['head'], 'application/octet-stream') !== false && stripos($g['head'], 'Cache-Control: no-store') !== false, 'get: Binärantwort octet-stream, ohne Zwischenspeicher');
$ag = $app($ben, 'get', ['album' => $alb, 'photo' => $p1['id']]);
t(($ag['bin'] ?? '') === $bin, 'App lädt denselben Chiffretext');
$lw = $web($ben, 'photos', ['album' => $alb]); $la = $app($ben, 'photos', ['album' => $alb]);
t($lw['items'] === $la['items'] && $lw['items'][0]['author'] === $anna['id'] && $web($ben, 'photo', ['album' => $alb, 'photo' => $p1['id']])['item'] === $lw['items'][0], 'photos/photo: App und Web gleich');
$r = $web($anna, 'put', ['album' => $alb, 'pid' => bin2hex(random_bytes(16)), 'kid' => bin2hex(random_bytes(8)), 'epoch' => $m['epoch'], 'dev' => $anna['dev'], 'meta' => base64_encode(random_bytes(60)), 'ct' => base64_encode(random_bytes(300))]);
t($errOf($r) === 'Datei fehlt.', 'put: Base64 im Textfeld wird nicht angenommen');
t(str_contains($errOf($put($anna, $alb, null, str_repeat('0', 32))), '(epoch)'), 'falsche Epoche: Text mit „(epoch)“ wörtlich');
t(str_contains($errOf($put($ben, $alb, null, null, ['dev' => $anna['dev']])), 'Unbekanntes Gerät'), 'fremdes Gerät abgelehnt');
t(str_contains($errOf($put($cora, $alb, null, $m['epoch'])), 'Nur für Mitglieder') && str_contains($errOf($web($cora, 'get', ['album' => $alb, 'photo' => $p1['id']])), 'Nur für Mitglieder'), 'Nicht-Mitglied: weder put noch get');
t($errOf($web($anna, 'get', ['album' => $alb + 999, 'photo' => $p1['id']])) === 'Album nicht gefunden.', 'fremde Album-Nummer');

// ---------- Umstellen auf mv 2 ----------
t(str_contains($errOf($web($ben, 'upgrade', ['album' => $alb, 'confirm' => 1])), 'Leitung'), 'umstellen nur durch die Leitung');
$r = $web($anna, 'upgrade', ['album' => $alb]);
t($r['ok'] === false && $r['confirm'] === true && al_row($alb)['mv'] === 1, 'ohne confirm nur die Rückfrage');
$r = $web($anna, 'upgrade', ['album' => $alb, 'confirm' => 1]);
t($r['ok'] === true && $r['album']['mv'] === 2, 'umgestellt');
t($web($anna, 'members', ['album' => $alb])['epoch'] === $m['epoch'], 'ohne neue Mitglieder bleiben Generation und Epoche');
t($web($anna, 'upgrade', ['album' => $alb, 'confirm' => 0])['mv'] === 2 && al_row($alb)['mv'] === 2, 'nie zurück');

// ---------- gn-Konten ----------
t($web($anna, 'invite', ['album' => $alb, 'vrc_id' => $gina['pub']])['ok'] === true, 'mv 2: gn-Konto einladbar (öffentliche Kennung)');
t(str_contains($errOf($web($anna, 'invite', ['album' => $alb, 'vrc_id' => $gero['id']])), 'Ungültige'), 'interne Form gn_<Nummer> wird nicht angenommen');
t($web($gina, 'list')['invites'][0]['owner'] === $anna['id'], 'gn-Konto sieht die Einladung');
$web($gina, 'accept', ['album' => $alb]);
$m2 = $web($gina, 'members', ['album' => $alb]);
$ids = array_column($m2['members'], 'vrc_id'); $s = $ids; sort($s, SORT_STRING);
t($ids === $s && in_array($gina['pub'], $ids, true) && !in_array($gina['id'], $ids, true), 'Liste mit öffentlicher Kennung, sortiert');
t($m2['epoch'] === substr(hash('sha256', 'nexus-album-epoch|' . $alb . '|' . $m2['gen'] . '|' . implode(',', $ids)), 0, 32) && $m2['gen'] > $m['gen'], 'Epoche lässt sich aus der Liste nachrechnen, neue Generation');
$p2 = $put($gina, $alb);
t(($p2['ok'] ?? false) === true, 'gn-Konto lädt hoch' . $errOf($p2));
$lw = $web($anna, 'photos', ['album' => $alb]); $lg = $web($gina, 'list');
t($lw['items'][0]['author'] === $gina['pub'] && $lg['albums'][0]['id'] === $alb && $lg['albums'][0]['mv'] === 2 && $lg['quota']['used'] === 300, 'Autor öffentlich, Liste und Kontingent für gn-Konten');
$all = json_encode([$m2, $lw, $lg, $web($anna, 'list')]);
t(!preg_match('/gn_[0-9]{1,10}(?![a-z0-9])/', $all), 'nirgends die interne gn_<Nummer>');   // öffentliche Kennungen (gn_ + 12 Zeichen) dürfen mit einer Ziffer beginnen
$js = (getenv('GC_JS_DIR') ?: $root . '/assets/js') . '/gc-albumcrypt.js';
$node = trim((string)shell_exec('command -v node'));
if (is_file($js) && $node !== '') {
    file_put_contents($tmp . '/check.js', "const A=require(process.argv[2]);const i=JSON.parse(require('fs').readFileSync(process.argv[3]));A.checkMembers(i.album,i,0).then(()=>console.log('OK'),e=>console.log(e.message));");
    file_put_contents($tmp . '/info.json', json_encode($m2));
    t(trim((string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp . '/check.js') . ' ' . escapeshellarg($js) . ' ' . escapeshellarg($tmp . '/info.json'))) === 'OK', 'Browser-Modul checkMembers() nimmt die Antwort an');
} else echo "--   Browser-Modul nicht vorhanden – checkMembers() übersprungen\n";

// ---------- alte und neue App ----------
$own = (int)$web($gina, 'create', ['name' => 'Ginas Album', 'members' => [$ben['id']]])['id'];
t(al_row($own)['mv'] === 2, 'gn-Konto legt an → immer mv 2');
$l = $app($ben, 'list');
t($l['albums'] === [] && $l['invites'] === [], 'alte App: mv-2-Alben und -Einladungen fehlen in list');
$l = $app($ben, 'list', [], 2);
t(array_column($l['albums'], 'id') === [$alb] && array_column($l['invites'], 'id') === [$own], 'neue App (mv 2) sieht sie');
foreach (['members' => [], 'photos' => [], 'photo' => ['photo' => $p1['id']], 'get' => ['photo' => $p1['id']], 'put' => [], 'invite' => ['vrc_id' => $cora['id']], 'remove' => ['vrc_id' => $ben['id']],
    'leave' => [], 'delete' => [], 'report' => ['photo' => $p1['id']], 'reports' => [], 'photo_delete' => ['photo' => $p1['id']]] as $a => $in)
    t($errOf($app($anna, $a, $in + ['album' => $alb])) === AL_MSG_NEW_APP, "alte App: $a auf mv 2 → klare Meldung");
t($errOf($app($ben, 'accept', ['album' => $own])) === AL_MSG_NEW_APP && al_row($alb)['mv'] === 2, 'alte App: auch Annehmen nicht');
$am = $app($ben, 'members', ['album' => $alb], 2); $wm = $web($ben, 'members', ['album' => $alb]);
unset($am['code'], $wm['code']);
t($am === $wm, 'neue App und Web lesen bei mv 2 dasselbe');
$r = $app($cora, 'create', ['name' => 'Alt-App'], 0);
t(al_row((int)$r['id'])['mv'] === 1, 'alte App legt mv 1 an');

// ---------- entfernen, verlassen ----------
$ep = $web($anna, 'members', ['album' => $alb])['epoch'];
t(str_contains($errOf($web($ben, 'remove', ['album' => $alb, 'vrc_id' => $gina['pub']])), 'Besitzer'), 'nur die Besitzerin entfernt andere');
$web($anna, 'remove', ['album' => $alb, 'vrc_id' => $gina['pub']]);
t($web($anna, 'members', ['album' => $alb])['epoch'] !== $ep && str_contains($errOf($web($gina, 'get', ['album' => $alb, 'photo' => $p1['id']])), 'Nur für Mitglieder') && str_contains($errOf($put($anna, $alb, null, $ep)), '(epoch)'), 'entfernt → neue Epoche, nichts mehr lesbar');
$web($anna, 'invite', ['album' => $alb, 'vrc_id' => $gina['pub']]); $web($gina, 'accept', ['album' => $alb]);
t($web($gina, 'leave', ['album' => $alb])['ok'] === true && str_contains($errOf($web($gina, 'members', ['album' => $alb])), 'Nur für Mitglieder'), 'gn-Konto kann austreten');
t($web($gina, 'decline', ['album' => $alb])['error'] !== '' && $web($ben, 'decline', ['album' => $own])['ok'] === true, 'ablehnen nur mit Einladung');

// ---------- Blockiert ----------
gid_action(user_load($cora['uid']), 'block', ['id' => $anna['id'], 'on' => '1']);
t($errOf($web($anna, 'invite', ['album' => $alb, 'vrc_id' => $cora['id']])) === 'Diese Person kann nicht eingeladen werden.', 'Blockierte lassen sich nicht einladen');

// ---------- Melden ----------
$plain = $tile();
$p3 = $put($anna, $alb);
$row = al_photo_row($alb, (int)$p3['id']); $ts = $row['created'] * 1000;
$sig = base64_encode(sodium_crypto_sign_detached(al_report_payload($alb, $row['pid'], $ts, hash('sha256', $plain)), $anna['sk']));
$r = $web($ben, 'report', ['album' => $alb, 'photo' => $p3['id'], 'plain' => base64_encode($plain), 'ts' => $ts, 'rsig' => $sig, 'reason' => 'Test']);
t(($r['verified'] ?? false) === true, 'melden mit Signatur → bestätigt' . $errOf($r));
$p4 = $put($anna, $alb);
$r = $web($ben, 'report', ['album' => $alb, 'photo' => $p4['id'], 'unverified' => 1, 'reason' => 'Test', 'category' => 'minor']);
t(($r['unverified'] ?? false) === true && $count("SELECT COUNT(*) FROM album_reports WHERE photo_id = ? AND size = 0 AND category = 'minor'", [(int)$p4['id']]) === 1, '„nicht bestätigt“ mit Kategorie, ohne Bild');
$reps = $web($anna, 'reports', ['album' => $alb]);
t($reps['items'] === [], 'gemeldete Besitzerin sieht Meldungen über sich nicht');
t(str_contains($errOf($web($ben, 'reports', ['album' => $alb])), 'Leitung') && str_contains($errOf($web($ben, 'reports', ['album' => 0])), 'Moderation'), 'Meldungen nur für die Leitung; Web ist nie Community-Moderation');
$p5 = $put($ben, $alb);
$row = al_photo_row($alb, (int)$p5['id']); $ts = $row['created'] * 1000;
$sig = base64_encode(sodium_crypto_sign_detached(al_report_payload($alb, $row['pid'], $ts, hash('sha256', $plain)), $ben['sk']));
$web($gina, 'report', ['album' => $alb, 'photo' => $p5['id'], 'plain' => base64_encode($plain), 'ts' => $ts, 'rsig' => $sig, 'reason' => 'Test']);   // nicht mehr Mitglied: gültige Signatur zählt
$reps = $web($anna, 'reports', ['album' => $alb])['items'];
t(count($reps) === 1 && $reps[0]['reporter'] === $gina['pub'] && $reps[0]['author'] === $ben['id'] && $reps[0]['image'], 'Leitung sieht die Meldung mit öffentlichen Kennungen');
$img = $web($anna, 'report_image', ['id' => $reps[0]['id']]);
t(($img['bin'] ?? '') === $plain && stripos($img['head'], 'image/png') !== false && stripos($img['head'], 'attachment') !== false, 'Beweisbild als Anhang');
t(str_contains($errOf($web($ben, 'report_image', ['id' => $reps[0]['id']])), 'Meldung nicht gefunden'), 'gemeldete Person nicht');
t($web($anna, 'report_resolve', ['id' => $reps[0]['id'], 'do' => 'keep'])['ok'] === true && gca_care() === 0 && al_cleanup(time() + 31 * 86400) >= 1, 'erledigen; Frist über gccare/al_cleanup');
t($web($anna, 'photo_delete', ['album' => $alb, 'photo' => $p5['id']])['ok'] === true && !is_file(al_file((int)$p5['id'])), 'Leitung löscht ein Bild');

// ---------- Kontingent, Größe, Not-Aus ----------
set_setting('album_max_mb', '1');
t(str_contains($errOf($put($ben, $alb, random_bytes(1048576 + 10))), 'zu groß'), 'Dateigröße begrenzt');
set_setting('album_max_mb', '');
set_setting('album_quota_mb', '1'); set_setting('upl_quota_mb', '0');   // sonst gilt das höhere Upload-Kontingent der GhostID
$put($cora, $c = (int)$web($cora, 'create', ['name' => 'Coras Album'])['id'], random_bytes(700000));
t(str_contains($errOf($put($cora, $c, random_bytes(400000))), 'Kontingent'), 'Kontingent wie bisher');
$gq = (int)$web($gero, 'create', ['name' => 'Geros Album'])['id'];
$put($gero, $gq, random_bytes(700000));
t(str_contains($errOf($put($gero, $gq, random_bytes(400000))), 'Kontingent') && $web($gero, 'list')['quota']['limit'] === 1048576, 'Kontingent auch für gn-Konten');
set_setting('album_quota_mb', ''); set_setting('upl_quota_mb', '');
set_setting('discord_nsfw_off', '1');
t(str_contains($errOf($put($ben, $alb)), 'Not-Aus') && isset($web($ben, 'get', ['album' => $alb, 'photo' => $p1['id']])['bin']), 'Not-Aus: hochladen gesperrt, lesen wie bisher');
set_setting('discord_nsfw_off', '');

// ---------- Club-Alben, Foto-Wand, 18+ ohne Spur ----------
$now = time();
$mkClub = function (string $slug, array $members) use ($adb, $tag, $now): int {
    $adb->prepare("INSERT INTO clubs (slug, name, owner, created, status) VALUES (?, ?, ?, ?, 'active')")->execute([$slug . $tag, $slug, $members[0][0], $now]);
    $id = (int)$adb->lastInsertId();
    foreach ($members as [$v, $rl]) $adb->prepare("INSERT INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, ?, 'active', ?)")->execute([$id, $v, $rl, $now]);
    return $id;
};
$club = $mkClub('Kachelclub', [[$anna['id'], 'owner'], [$ben['id'], 'member'], [$gina['id'], 'member']]);
$ca1 = (int)$web($anna, 'create', ['kind' => 'club', 'club' => $club])['id'];
t(array_column($web($anna, 'members', ['album' => $ca1])['members'], 'vrc_id') === $sorted && str_contains($errOf($web($gina, 'members', ['album' => $ca1])), 'Nur für Mitglieder'), 'Club-Album mv 1: gn-Mitglieder zählen nicht (App bleibt verträglich)');
$web($anna, 'upgrade', ['album' => $ca1, 'confirm' => 1]);
$mm = $web($gina, 'members', ['album' => $ca1]);
t(in_array($gina['pub'], array_column($mm['members'] ?? [], 'vrc_id'), true), 'Club-Album mv 2: gn-Mitglied ist dabei');
$pc = $put($gina, $ca1);
$adb->prepare("UPDATE club_members SET status = 'left' WHERE club_id = ? AND vrc_id = ?")->execute([$club, $gina['id']]);
t($web($anna, 'members', ['album' => $ca1])['epoch'] !== $mm['epoch'] && str_contains($errOf($web($gina, 'get', ['album' => $ca1, 'photo' => $pc['id']])), 'Nur für Mitglieder'), 'Austritt aus dem Club → neue Epoche, kein Zugriff');
$adb->prepare("UPDATE club_members SET status = 'active' WHERE club_id = ? AND vrc_id = ?")->execute([$club, $gina['id']]);
$adb->prepare("INSERT INTO club_events (club_id, title, starts, ends, created_by, created, status) VALUES (?, 'Kachelfest', ?, ?, ?, ?, 'active')")->execute([$club, $now - 7200, $now - 3600, $anna['id'], $now]);
$ev = (int)$adb->lastInsertId();
$adb->prepare("INSERT INTO club_rsvp (event_id, vrc_id, status, created) VALUES (?, ?, 'going', ?)")->execute([$ev, $ben['id'], $now]);
$t1 = $web($anna, 'targets');
t(array_column($t1['events'], 'id') === [$ev] && array_column($t1['clubs'], 'id') === [$club], 'targets: eigene Clubs und Events');
$wall = (int)$web($anna, 'create', ['kind' => 'event', 'event' => $ev])['id'];
t(($put($ben, $wall)['ok'] ?? false) === true, 'Foto-Wand: Zusage lädt hoch');
$pe = $put($gina, $ca1, random_bytes(2000));
$web($ben, 'report', ['album' => $ca1, 'photo' => $pe['id'], 'unverified' => 1, 'reason' => 'Test']);
$repHidden = $count("SELECT MAX(id) FROM album_reports WHERE album_id = ?", [$ca1]);
$before = $web($gina, 'list')['quota'];
$adb->prepare('UPDATE clubs SET adult = 1 WHERE id = ?')->execute([$club]);
$seen = [];
foreach ([$anna, $ben, $gina] as $p) $seen[] = [$web($p, 'list'), $web($p, 'targets')];
$flat = json_encode($seen, JSON_UNESCAPED_UNICODE);
t(!str_contains($flat, 'Kachelclub') && !str_contains($flat, 'Kachelfest'), '18+: weder in list noch in targets');
$after = $web($gina, 'list')['quota'];
t($before['used'] >= 2000 && $after['used'] === $before['used'] - 2300 && $before['limit'] - $before['used'] === $after['limit'] - $after['used'], '18+: auch nicht als belegte Zahl; frei bleibt gleich viel');
$same = true;
foreach (['members' => [], 'photos' => [], 'photo' => ['photo' => $pc['id']], 'get' => ['photo' => $pc['id']], 'reports' => [], 'report' => ['photo' => $pc['id'], 'reason' => 'x'], 'invite' => ['vrc_id' => $cora['id']],
    'leave' => [], 'delete' => [], 'photo_delete' => ['photo' => $pc['id']], 'upgrade' => ['confirm' => 1]] as $a => $in) foreach ([$ca1, $wall] as $id)
    if ($errOf($web($anna, $a, $in + ['album' => $id])) !== 'Album nicht gefunden.') { $same = false; echo "     $a: " . $errOf($web($anna, $a, $in + ['album' => $id])) . "\n"; }
t($same, '18+: jede Aktion antwortet wie bei unbekanntem Album');
t($errOf($web($anna, 'report_image', ['id' => $repHidden])) === 'Meldung nicht gefunden.' && $errOf($web($anna, 'report_resolve', ['id' => $repHidden, 'do' => 'keep'])) === 'Meldung nicht gefunden.', '18+: Meldungen dazu gibt es im Web nicht');
t($errOf($web($anna, 'create', ['kind' => 'club', 'club' => $club])) === $errOf($web($anna, 'create', ['kind' => 'club', 'club' => 999999]))
    && $errOf($web($anna, 'create', ['kind' => 'event', 'event' => $ev])) === $errOf($web($anna, 'create', ['kind' => 'event', 'event' => 999999])), '18+: anlegen antwortet wie bei unbekanntem Club bzw. Event');
$adb->prepare('UPDATE clubs SET adult = 0 WHERE id = ?')->execute([$club]);

// ---------- VRChat-ID wechselt das Konto: fremde Bilder bleiben fremd ----------
$dora = $mk('dora', true); $emil = $mk('emil', false); $x = $dora['id'];
$da = (int)$web($dora, 'create', ['name' => 'Doras Album', 'mv' => 2, 'members' => [$emil['pub'], $ben['id']]])['id'];
foreach ([$emil, $ben] as $p) $web($p, 'accept', ['album' => $da]);
$adb->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$dora['uid']]); set_setting('vrc_last_' . $dora['uid'], $x);   // dora hat getrennt …
vrc_save_account($emil['uid'], ['id' => $x, 'displayName' => 'VR neu'], ['auth' => 'x']);   // … die ID gehört jetzt zu emils Konto
$adb->prepare('INSERT INTO album_members (album_id, vrc_id, added, accepted) VALUES (?, ?, ?, 1)')->execute([$da, $dora['id'] = 'gn_' . $dora['uid'], time()]);
$ne = $web($emil, 'put', ['album' => $da, 'pid' => bin2hex(random_bytes(16)), 'kid' => bin2hex(random_bytes(8)), 'epoch' => $web($emil, 'members', ['album' => $da])['epoch'], 'dev' => $dora['dev'], 'meta' => base64_encode(random_bytes(60))], random_bytes(300));
t(($ne['ok'] ?? false) && al_photo_row($da, (int)$ne['id'])['author'] === $x && gid_ident($dora['uid'])[0] === $dora['id'], 'Ausgangslage: Bild unter der gewechselten VRChat-ID' . $errOf($ne));
t(str_contains($errOf($web($dora, 'photo_delete', ['album' => $da, 'photo' => $ne['id']])), 'Nur eigene'), 'früheres Konto kann das Bild nicht löschen');
t(($web($dora, 'report', ['album' => $da, 'photo' => $ne['id'], 'unverified' => 1, 'reason' => 'Test'])['ok'] ?? false) === true, '… aber melden');

// ---------- gesperrt, Panik ----------
$adb->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, by_id, note, at) VALUES (?, 0, 1, ?, ?, ?)')->execute([$ben['id'], 'web', 'Test', $now]);
t(str_contains($errOf($put($ben, $alb)), 'gesperrt') && str_contains($errOf($web($ben, 'create', ['name' => 'Nein'])), 'gesperrt') && str_contains($errOf($web($ben, 'invite', ['album' => $alb, 'vrc_id' => $cora['id']])), 'gesperrt'), 'Community-Sperre: nicht hochladen, anlegen, einladen');
nx_db()->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$gina['id']]);
t(str_contains($errOf($web($gina, 'list')), 'gesperrt') && str_contains($errOf($web($gina, 'get', ['album' => $ca1, 'photo' => $pc['id']])), 'gesperrt'), 'gesperrtes Konto: auch nichts lesen');

// ---------- eigenes Album löschen ----------
t($web($cora, 'delete', ['album' => $c])['ok'] === true && $errOf($web($cora, 'members', ['album' => $c])) === 'Album nicht gefunden.', 'Besitzerin löscht ihr Album');

proc_terminate($proc); proc_close($proc);
$log = (string)@file_get_contents($tmp . '/srv.log');
t(!preg_match('/(Fatal error|Warning:|Notice:|Deprecated:|community\.php: |nexusalbum: )/', $log), 'Server-Log ohne Fehler und Warnungen');
if ($fails) echo implode("\n", array_slice(preg_grep('/(Fatal|Warning|Notice|community\.php|nexusalbum)/', explode("\n", $log)), 0, 10)) . "\n";
echo "\n" . ($n - $fails) . '/' . $n . ' ok (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
ob_end_flush();
exit($fails ? 1 : 0);
