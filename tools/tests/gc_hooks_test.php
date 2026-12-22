<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostCommunity-Grundlage (inc/modules/gchooks.php, gcprivacy.php) – Weiterleitung, Binärantwort, Ansichten, Ereignisse, Einwilligung
 * und Widerruf, Zusammenführen, Aufräumen, Datenexport, Konto löschen, Rechte. Konten mit und ohne VRChat (gn_<Nummer>).
 * Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten, kein Netz (außer eingebautem PHP-Server für community.php).
 *   php tools/tests/gc_hooks_test.php        (SQLite)      php tools/ci/my.php tools/tests/gc_hooks_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngch-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/mod'); mkdir($tmp . '/views');
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/core/tasks.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/gchooks.php';
require_once $root . '/inc/modules/gcprivacy.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/albums.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
/** Fehlermeldung einer Aktion ('' = kein Fehler) */
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: get_class($e); } }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db();
$tag = bin2hex(random_bytes(3));
$PW = 'Test-Passwort-123!';
auth_create('chefin' . $tag, $PW, 1, 'Chefin');
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $role('GchUse', ['community.use']); $rNo = $role('GchNo', []);
$mk = function (string $k, int $r, bool $vrc = false) use ($tag): array {
    $uid = auth_create('gch' . $k . $tag, 'Test-Passwort-123!', $r, 'Name ' . $k);
    $vid = 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-' . substr(md5($k . $tag), 8, 12);
    if ($vrc) vrc_save_account($uid, ['id' => $vid, 'displayName' => 'VR ' . $k], ['auth' => 'x']);
    return ['uid' => $uid, 'vid' => $vid, 'id' => $vrc ? $vid : 'gn_' . $uid];
};
$user = fn(array $p): array => user_load($p['uid']);
$gn = $mk('gn', $rUse); $vr = $mk('vr', $rUse, true); $no = $mk('no', $rNo); $other = $mk('other', $rUse);
foreach ([$gn, $vr, $other] as $p) gid_who($user($p));
$act = fn(array $p, string $a, array $in = [], array $extra = []) => gid_action($extra + $user($p), $a, $in);

// ---------- Weiterleitung ----------
$fake = fn(string $file, string $body) => file_put_contents($tmp . '/mod/' . $file, "<?php\n" . $body);
$GLOBALS['__gc_dir'] = $tmp . '/mod';
foreach (array_keys(GC_ACTS) as $p) t(err(fn() => $act($gn, $p . 'x')) === 'Unbekannte Aktion.', "fehlende Datei: {$p}x → Unbekannte Aktion.");
$fakes = array_diff_key(GC_ACTS, ['priv_' => 1, 'voice_' => 1]);   // gcprivacy.php und gcvoice.php sind echt (Aufgabe „gccare“ lädt sie: keine Attrappe mit gleichen Namen)
foreach ($fakes as $p => [$file, $fn]) $fake($file, "function $fn(array \$who, string \$sub, array \$in, array \$user): array { if (\$sub === 'bin') return ['__bin' => ['application/octet-stream', \"\\x00\\x01gn_1\"]];\n"
    . " return ['fn' => '$fn', 'sub' => \$sub, 'who' => (string)\$who['vrc_id'], 'uid' => (int)\$user['id'], 'x' => \$in['x'] ?? '']; }\n");
foreach ($fakes as $p => [, $fn]) { $r = $act($gn, $p . 'list_it', ['x' => '7']); t($r['fn'] === $fn && $r['sub'] === 'list_it' && $r['uid'] === $gn['uid'] && $r['x'] === '7' && $r['who'] === nx_cid_out($gn['id']), "Weiterleitung $p → $fn (öffentliche Kennung in der Antwort)"); }
t($act($vr, 'enc_members')['who'] === $vr['vid'], 'Konto mit VRChat: VRChat-ID');
t($act($gn, 'album_bin') === ['__bin' => ['application/octet-stream', "\x00\x01gn_1"]], 'Binärantwort unverändert durchgereicht');
t(err(fn() => $act($gn, 'enc_')) === 'Unbekannte Aktion.' && err(fn() => $act($gn, 'enc_../x')) === 'Unbekannte Aktion.', 'leerer/ungültiger Teilname');
t(str_contains(err(fn() => $act($no, 'enc_members')), 'Recht'), 'ohne community.use kommt nichts an');
t(err(fn() => gid_action(null, 'priv_get', [])) === 'Bitte anmelden.', 'nicht angemeldet');
t(isset(GC_RATE['album_']) && gch_prefix('album_put') === 'album_' && gch_prefix('voiceweb_token') === '' && gch_prefix('room_list') === '', 'Präfixe greifen nicht in vorhandene Aktionen');
t(in_array('Cache-Control: no-store', gch_bin_headers('a/b', 1), true) && in_array('X-Content-Type-Options: nosniff', gch_bin_headers('a/b', 1), true) && in_array('Content-Disposition: attachment', gch_bin_headers('a/b', 1), true)
    && in_array('Content-Type: application/octet-stream', gch_bin_headers("text/html\r\nX: 1", 1), true), 'Binär-Kopfzeilen, unsaubere Art wird ersetzt');

t(GC_ACTS['priv_'] === ['gcprivacy.php', 'gp_action'], 'priv_ → gcprivacy.php');

// ---------- Ereignisse, Aufräumen, Export mit Attrappen ----------
// Attrappen liegen in einem zweiten Ordner: PHP kann eine Funktion nur einmal definieren
mkdir($tmp . '/hook'); $GLOBALS['__gc_dir'] = $tmp . '/hook'; $GLOBALS['ev'] = [];
file_put_contents($tmp . '/hook/gcfriendlog.php', '<?php function gf_on_follow(...$a) { $GLOBALS["ev"][] = ["follow", ...$a]; } function gf_on_block(...$a) { $GLOBALS["ev"][] = ["block", ...$a]; }'
    . ' function gf_on_privacy(...$a) { $GLOBALS["ev"][] = ["privacy", ...$a]; throw new RuntimeException("absichtlich"); } function gf_care() { return 3; } function gf_export(array $ids, int $uid) { return ["ids" => $ids]; }');
ini_set('error_log', $tmp . '/php.log');
$act($gn, 'follow', ['id' => nx_cid_out($other['id']), 'on' => '1']); $act($gn, 'follow', ['id' => nx_cid_out($other['id']), 'on' => '1']); $act($gn, 'follow', ['id' => nx_cid_out($other['id']), 'on' => '0']);
t($GLOBALS['ev'] === [['follow', $gn['id'], $other['id'], true, true], ['follow', $gn['id'], $other['id'], true, false], ['follow', $gn['id'], $other['id'], false, true]], 'Ereignis follow (neu/wiederholt/entfolgt)');
$GLOBALS['ev'] = []; $act($gn, 'block', ['id' => nx_cid_out($other['id']), 'on' => '1']); $act($gn, 'block', ['id' => nx_cid_out($other['id']), 'on' => '0']);
t($GLOBALS['ev'] === [['block', $gn['id'], $other['id'], true], ['block', $gn['id'], $other['id'], false]], 'Ereignis block');
$GLOBALS['ev'] = []; $r = gp_set(gid_who($user($vr)), 'net_on', '1', $user($vr));
t($r['privacy']['net_on'] === true && $GLOBALS['ev'] === [['privacy', $vr['id'], 'net_on', '0', '1']], 'Ereignis privacy; ein Fehler darin stört nicht');
gp_set(gid_who($user($vr)), 'net_on', '0', $user($vr));
t(gch_care() === 'gf_care: 3', 'gccare ruft vorhandene Module (fehlende übergangen)');
unset($GLOBALS['__gc_dir']);

// ---------- Einwilligung ----------
$def = ['log_on' => false, 'follow_visible' => false, 'meet_on' => false, 'net_on' => false, 'voice_show' => 'none', 'log_days' => 90];
$same = function (array $a, array $b): bool { ksort($a); ksort($b); return $a === $b; };
t($same($act($gn, 'priv_get')['privacy'], $def), 'Standard: alles aus, nichts vorausgewählt');
$rows = fn(string $tbl, string $id) => (function () use ($tbl, $id) { $st = gp_db()->prepare("SELECT COUNT(*) FROM $tbl WHERE vrc_id = ?"); $st->execute([$id]); return (int)$st->fetchColumn(); })();
t($rows('gc_privacy', $gn['id']) === 0 && $rows('gc_privacy_log', $gn['id']) === 0, 'Ansehen legt nichts an');
foreach (['', 'yes', 'on', 'true', '2', ['1']] as $bad) t(err(fn() => $act($gn, 'priv_set', ['k' => 'net_on', 'v' => $bad])) === 'Ungültiger Wert.', 'kein Zustimmen durch ' . json_encode($bad));
t(err(fn() => $act($gn, 'priv_set', ['k' => 'net_on'])) === 'Ungültiger Wert.' && err(fn() => $act($gn, 'priv_set', ['k' => 'alles', 'v' => '1'])) === 'Unbekannte Einstellung.', 'ohne Wert / unbekannter Zweck');
$act($gn, 'priv_set', ['k' => 'log_on', 'v' => '1']);
$g = $act($gn, 'priv_get')['privacy'];
t($g['log_on'] === true && $g['net_on'] === false && $g['meet_on'] === false && $g['follow_visible'] === false && $g['voice_show'] === 'none', 'getrennt je Zweck');
$row = gp_rows($gn['id'])['log_on'];
t($row['ver'] === GP_FIELDS['log_on'][0] && abs((int)$row['at'] - time()) < 30, 'Fassung und Zeitpunkt gespeichert');
$act($gn, 'priv_set', ['k' => 'log_on', 'v' => '1']);
t($rows('gc_privacy_log', $gn['id']) === 1, 'gleicher Wert erzeugt keinen neuen Nachweis');
t(gp_on($gn['id'], 'log_on') && !gp_on($gn['id'], 'net_on') && !gp_on($gn['id'], 'quatsch') && !gp_on($other['id'], 'log_on'), 'gp_on');
$act($gn, 'priv_set', ['k' => 'log_on', 'v' => '0']);
t(!gp_on($gn['id'], 'log_on') && $rows('gc_privacy_log', $gn['id']) === 2 && gp_rows($gn['id'])['log_on']['v'] === '0', 'Widerruf: derselbe Aufruf, mit Nachweis');
$act($gn, 'priv_set', ['k' => 'voice_show', 'v' => 'friends']); $act($gn, 'priv_set', ['k' => 'log_days', 'v' => '365']);
t(gp_value($gn['id'], 'voice_show') === 'friends' && gp_on($gn['id'], 'voice_show') && gp_get($gn['id'])['log_days'] === 365, 'voice_show und Aufbewahrung');
t(gp_on_many([$gn['id'], $vr['id'], $other['id']], 'voice_show') === [$gn['id'] => true] && gp_on_many([$gn['id']], 'log_days') === [], 'gp_on_many nur Eingeschaltete');
gp_db()->prepare("UPDATE gc_privacy SET ver = 'alt' WHERE vrc_id = ? AND k = 'voice_show'")->execute([$gn['id']]);
t(!gp_on($gn['id'], 'voice_show') && gp_on_many([$gn['id']], 'voice_show') === [], 'veraltete Fassung zählt nicht');
$act($gn, 'priv_set', ['k' => 'voice_show', 'v' => 'channel']);
t(gp_value($gn['id'], 'voice_show') === 'channel', 'erneute Zustimmung unter neuer Fassung');
t(err(fn() => $act($gn, 'priv_set', ['k' => 'net_on', 'v' => '1'], ['preview' => 5])) === 'Nicht während „Ansicht als Rolle“.'
    && err(fn() => $act($gn, 'priv_set', ['k' => 'voice_show', 'v' => 'none'], ['preview' => 5])) !== '' && !gp_on($gn['id'], 'net_on') && gp_on($gn['id'], 'voice_show'), '„Ansicht als Rolle“: weder zustimmen noch widerrufen');
t($act($gn, 'priv_get', [], ['preview' => 5])['privacy']['voice_show'] === 'channel', '„Ansicht als Rolle“: lesen geht');
t(err(fn() => gp_set(gid_who($user($gn)), 'net_on', '1', $user($other))) === 'Bitte anmelden.', 'nur für die eigene Sitzung');
$act($vr, 'priv_set', ['k' => 'meet_on', 'v' => '1']);
t(gp_on($vr['id'], 'meet_on') && !gp_on($gn['id'], 'meet_on'), 'Konto mit VRChat');

// ---------- Zusammenführen GhostID → VRChat: die strengere Einstellung gewinnt ----------
$m = $mk('merge', $rUse); gid_who($user($m));
foreach ([['net_on', '1'], ['meet_on', '1'], ['follow_visible', '1'], ['voice_show', 'channel'], ['log_days', '30']] as [$k, $v]) $act($m, 'priv_set', ['k' => $k, 'v' => $v]);
$set = gp_db()->prepare('INSERT INTO gc_privacy (vrc_id, k, v, ver, at) VALUES (?, ?, ?, ?, ?)');   // Ziel hat schon Entscheidungen
foreach ([['meet_on', '0', '1'], ['voice_show', 'friends', '1'], ['log_days', '365', '']] as [$k, $v, $ver]) $set->execute([$m['vid'], $k, $v, $ver, time()]);
al_db()->prepare("INSERT INTO album_albums (name, kind, owner, created, status) VALUES ('A', 'friends', ?, 1, 'active')")->execute([$m['id']]); $aid = (int)al_db()->lastInsertId();
al_db()->prepare('INSERT INTO album_members (album_id, vrc_id, added, accepted) VALUES (?, ?, 1, 1)')->execute([$aid, $m['id']]);
al_db()->prepare("INSERT INTO album_photos (album_id, pid, kid, author, device, meta, size, created, status) VALUES (?, 'p', 'k', ?, 'd', 'm', 3, 1, 'active')")->execute([$aid, $m['id']]); $pid = (int)al_db()->lastInsertId();
al_db()->prepare("INSERT INTO album_reports (album_id, photo_id, reporter, author, created, status, resolver) VALUES (?, ?, ?, ?, 1, 'done', ?)")->execute([$aid, $pid, $m['id'], $m['id'], $m['id']]);
vrc_save_account($m['uid'], ['id' => $m['vid'], 'displayName' => 'VR m'], ['auth' => 'x']);
gid_who($user($m));
$g = gp_get($m['vid']);
t($g['net_on'] && $g['follow_visible'], 'nur auf einer Seite gesetzt → wandert mit');
t(!$g['meet_on'] && $g['voice_show'] === 'friends' && $g['log_days'] === 30, 'beide gesetzt → die strengere (Widerruf gewinnt)');
t($rows('gc_privacy', $m['id']) === 0 && $rows('gc_privacy_log', $m['id']) === 0 && $rows('gc_privacy_log', $m['vid']) === 5, 'Nachweise wandern mit, alte Kennung leer');
$col = function (string $sql) use ($aid) { $st = al_db()->prepare($sql); $st->execute([$aid]); return $st->fetchColumn(); };
t($col('SELECT owner FROM album_albums WHERE id = ?') === $m['vid'] && $col('SELECT vrc_id FROM album_members WHERE album_id = ?') === $m['vid']
    && $col('SELECT author FROM album_photos WHERE album_id = ?') === $m['vid'] && $col('SELECT reporter FROM album_reports WHERE album_id = ?') === $m['vid']
    && $col('SELECT author FROM album_reports WHERE album_id = ?') === $m['vid'] && $col('SELECT resolver FROM album_reports WHERE album_id = ?') === $m['vid'], 'Alben, Mitgliedschaft, Bilder, Meldungen ziehen um');
// VRChat getrennt: Zustimmung bleibt widerrufbar
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$m['uid']]);
set_setting('vrc_last_' . $m['uid'], $m['vid']);
$r = $act($m, 'priv_set', ['k' => 'net_on', 'v' => '0']);
t($r['privacy']['net_on'] === false && $r['privacy']['follow_visible'] === true && !gp_on($m['vid'], 'net_on') && $rows('gc_privacy', $m['vid']) === 0, 'VRChat getrennt: Einstellungen folgen und lassen sich widerrufen');

// ---------- Aufräumen ----------
gp_db()->prepare('INSERT INTO gc_privacy_log (vrc_id, k, v, ver, at) VALUES (?, ?, ?, ?, ?)')->execute([$gn['id'], 'net_on', '1', '1', time() - GP_LOG_KEEP - 100]);
$before = $rows('gc_privacy_log', $gn['id']);
t(gp_care() >= 1 && $rows('gc_privacy_log', $gn['id']) === $before - 1 && gp_care() === 0 && gp_on($gn['id'], 'voice_show'), 'Nachweise nach 1 Jahr weg, Einstellung bleibt; wiederholbar');
t(isset(TASKS['gccare']) && TASKS['gccare'][3] === 1440 && TASKS['gccare'][4] === true && is_string(task_run('gccare')), 'Aufgabe „gccare“ täglich');

// ---------- Datenexport ----------
al_db()->prepare("INSERT INTO album_albums (name, kind, owner, created, status) VALUES ('Meins', 'friends', ?, 1, 'active')")->execute([$gn['id']]);
require_once $root . '/inc/modules/rooms.php';
foreach ([$gn['id'], $other['id']] as $c) rm_db()->prepare("INSERT INTO comm_room_enc (room_id, author, device, mid, env, size, created, status) VALUES (5, ?, 'dev', ?, 'geheim', 6, 1, 'visible')")->execute([$c, bin2hex(random_bytes(6))]);
$act($other, 'priv_set', ['k' => 'net_on', 'v' => '1']);
$x = me_export($user($gn))['ghostcommunity'] ?? [];
$json = json_encode($x, JSON_UNESCAPED_UNICODE);
t(isset($x['privacy']['settings'], $x['privacy']['consent_log'], $x['albums']['owned'], $x['encrypted_rooms']['messages']) && !isset($x['friendlog']), 'Export: Einstellungen, Nachweis, Alben, 🔒-Metadaten');
t(count($x['albums']['owned']) === 1 && $x['albums']['owned'][0]['name'] === 'Meins' && count($x['encrypted_rooms']['messages']) === 1, 'Export auch für Konten ohne VRChat');
t(!str_contains($json, 'geheim') && !str_contains($json, '"' . $other['id'] . '"'), 'Export: kein Chiffretext, nichts von anderen');
$xm = gch_export($m['uid']);
t(count($xm['albums']['owned']) === 1 && $xm['albums']['photos'] !== [], 'Export über frühere VRChat-Verbindung');

// ---------- Konto löschen ----------
$gnBlocked = $rows('gc_privacy', $other['id']);
t(konto_loeschen($user($gn)) === [] && $rows('gc_privacy', $gn['id']) === 0 && $rows('gc_privacy_log', $gn['id']) === 0, 'gelöscht (gn-Konto): keine Einwilligungs-Zeilen');
$act($vr, 'priv_set', ['k' => 'net_on', 'v' => '1']);
t(konto_loeschen($user($vr)) === [] && $rows('gc_privacy', $vr['id']) === 0 && $rows('gc_privacy_log', $vr['id']) === 0, 'gelöscht (mit VRChat)');
t($rows('gc_privacy', $other['id']) === $gnBlocked && gp_on($other['id'], 'net_on'), 'andere Konten unberührt');

// ---------- community.php: Binärantwort, Upload-Feld, Ansicht, Skripte ----------
$h = $mk('http', $rUse);
mkdir($tmp . '/web');
file_put_contents($tmp . '/web/community_albums.php', '<?php function gca_action(array $who, string $sub, array $in, array $user): array { if ($sub === "get") return ["__bin" => ["application/octet-stream", "\x00\xffBYTES"]];'
    . ' return ["got" => isset($in["_files"]["ct"]["tmp_name"]) ? file_get_contents($in["_files"]["ct"]["tmp_name"]) : "", "spoof" => isset($in["_files"]["x"])]; }');
file_put_contents($tmp . '/views/friendlog.php', '<div class="gc-card sz-xl" id="TESTVIEW"><?= e($l) ?></div>');
mkdir($tmp . '/js'); file_put_contents($tmp . '/js/gc-friendlog.js', '//');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' $GLOBALS["__gc_dir"] = ' . var_export($tmp . '/web', true) . '; $GLOBALS["__gc_views"] = ' . var_export($tmp . '/views', true) . '; $GLOBALS["__gc_js"] = ' . var_export($tmp . '/js', true) . ';'
    . ' chdir(' . var_export($root, true) . '); $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); echo csrf_token(); exit; }'
    . ' if ($f === "community.php") { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f;'
    . ' require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $path, ?array $post = null, array $head = []) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $tmp . '/jar', CURLOPT_COOKIEFILE => $tmp . '/jar', CURLOPT_HTTPHEADER => $head]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return [$code, substr($r, 0, $hs), substr($r, $hs)];
};
[, , $csrf] = $http('/__login?uid=' . $h['uid']);
$head = ['X-CSRF-Token: ' . trim($csrf), 'Origin: http://127.0.0.1:' . $port, 'Accept: application/json'];
[$c, $hd, $b] = $http('/community.php', ['act' => 'album_get'], $head);
t($c === 200 && $b === "\x00\xffBYTES" && stripos($hd, 'Cache-Control: no-store') !== false && stripos($hd, 'Content-Disposition: attachment') !== false && stripos($hd, 'nosniff') !== false && stripos($hd, 'application/octet-stream') !== false, 'HTTP: Binärantwort mit Kopfzeilen' . ($c === 200 ? '' : " ($c $b)"));
file_put_contents($tmp . '/ct', 'CHIFFRE');
[$c, , $b] = $http('/community.php', ['act' => 'album_put', 'ct' => new CURLFile($tmp . '/ct'), '_files[x]' => '1'], $head);
$j = json_decode($b, true);
t($c === 200 && ($j['got'] ?? '') === 'CHIFFRE' && ($j['spoof'] ?? true) === false, 'HTTP: Datei-Upload kommt an, „_files“ lässt sich nicht vortäuschen');
[$c, , $b] = $http('/community.php?v=friendlog');
t($c === 200 && str_contains($b, 'id="TESTVIEW"') && !str_contains($b, 'id="s-friendlog"') && str_contains($b, 'assets/js/gc-friendlog.js?v='), 'HTTP: eigene Ansicht und Skript statt Platzhalter');
[$c, , $b] = $http('/community.php?v=network');
t($c === 200 && str_contains($b, 'id="s-network"') && !str_contains($b, 'gc-net.js'), 'HTTP: ohne Ansicht/Skript bleibt der Platzhalter');
proc_terminate($proc);
@unlink($tmp . '/jar');
t(gch_view_file('../x') === '' && gch_view_file('friendlog') === '', 'keine Ansichten ohne Datei, keine Pfade');

echo "\n$n Prüfungen, $fails Fehler\n";
if (!$fails) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($tmp); }
else echo "Arbeitsordner: $tmp\n";
ob_end_flush();
exit($fails ? 1 : 0);
