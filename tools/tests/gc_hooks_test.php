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
$fakes = array_diff_key(GC_ACTS, ['priv_' => 1, 'voice_' => 1, 'flog_' => 1]);   // gcprivacy.php, gcvoice.php und gcfriendlog.php sind echt (Aufgabe „gccare“ lädt sie: keine Attrappe mit gleichen Namen; Tests: gcfriendlog_test.php)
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
    && !array_filter(["text/html\r\nX: 1", 'text/html', 'image/svg+xml', 'application/xml', 'a/b', ''], fn($m) => gch_bin_headers($m, 1)[0] !== 'Content-Type: application/octet-stream')
    && gch_bin_headers('image/webp', 1)[0] === 'Content-Type: image/webp', 'Binär-Kopfzeilen, nur erlaubte Arten');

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
// Blockiert: Folgen (auch über die App, nc_follow direkt) löst kein Ereignis aus – sonst sähe die andere Person „folgt dir“
$act($other, 'block', ['id' => nx_cid_out($gn['id']), 'on' => '1']); $GLOBALS['ev'] = [];
nc_follow(['vrc_id' => $gn['id']], $other['id'], true); $e1 = $GLOBALS['ev']; nc_follow(['vrc_id' => $gn['id']], $other['id'], false);
t($e1 === [] && $GLOBALS['ev'] === [['follow', $gn['id'], $other['id'], false, true]], 'kein Ereignis „folgt“ zwischen Blockierten');
$act($other, 'block', ['id' => nx_cid_out($gn['id']), 'on' => '0']);
nx_db()->prepare('INSERT INTO nexus_devices (vrc_id, token_hash, created, last_seen, gn_uid) VALUES (?, ?, 1, 1, ?)')->execute([$vr['vid'], $th = bin2hex(random_bytes(16)), $vr['uid']]);
$GLOBALS['ev'] = []; cw_answer(nx_db(), ['vrc_id' => $vr['vid'], '_token_hash' => $th], 'usr_' . str_repeat('a', 8) . '-1111-2222-3333-' . str_repeat('a', 12), 'block');
t(count($GLOBALS['ev']) === 1 && $GLOBALS['ev'][0][0] === 'block' && $GLOBALS['ev'][0][3] === true, 'Chat-Anfrage blockieren löst das Ereignis auch aus');
$GLOBALS['ev'] = []; $r = gp_set(gid_who($user($vr)), 'net_on', '1', $user($vr));
t($r['privacy']['net_on'] === true && $GLOBALS['ev'] === [['privacy', $vr['id'], 'net_on', '0', '1']], 'Ereignis privacy; ein Fehler darin stört nicht');
gp_set(gid_who($user($vr)), 'net_on', '0', $user($vr));
t(gch_care() === 'gf_care: 3', 'gccare ruft vorhandene Module (fehlende übergangen)');
file_put_contents($tmp . '/hook/gcprivacy.php', '<?php // echte Funktionen sind schon geladen');
$GLOBALS['__gc_dir'] = $tmp . '/hook';   // nie zurück auf inc/modules: die echte gcfriendlog.php hätte dieselben Funktionsnamen wie die Attrappe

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
    && err(fn() => $act($gn, 'priv_set', ['k' => 'voice_show', 'v' => 'friends'], ['preview' => 5])) !== '' && err(fn() => $act($gn, 'priv_set', ['k' => 'log_days', 'v' => '30'], ['preview' => 5])) !== ''
    && !gp_on($gn['id'], 'net_on') && gp_value($gn['id'], 'voice_show') === 'channel', '„Ansicht als Rolle“: weder zustimmen noch ändern');
t($act($gn, 'priv_get', [], ['preview' => 5])['privacy']['voice_show'] === 'channel', '„Ansicht als Rolle“: lesen geht');
$act($gn, 'priv_set', ['k' => 'voice_show', 'v' => 'none'], ['preview' => 5]);
t(!gp_on($gn['id'], 'voice_show'), '„Ansicht als Rolle“: widerrufen geht');
$act($gn, 'priv_set', ['k' => 'voice_show', 'v' => 'channel']);
t(err(fn() => gp_set(gid_who($user($gn)), 'net_on', '1', $user($other))) === 'Bitte anmelden.', 'nur für die eigene Sitzung');
$act($vr, 'priv_set', ['k' => 'meet_on', 'v' => '1']);
t(gp_on($vr['id'], 'meet_on') && !gp_on($gn['id'], 'meet_on'), 'Konto mit VRChat');

// ---------- Kennung wechselt (VRChat verbinden, trennen, wechseln, anderes Konto): keine alte Zustimmung gilt weiter ----------
file_put_contents($tmp . '/hook/gcprivacy.php', '<?php // echte Funktionen sind schon geladen');
$GLOBALS['__gc_dir'] = $tmp . '/hook'; $GLOBALS['ev'] = [];
$ALL = [['net_on', '1'], ['meet_on', '1'], ['follow_visible', '1'], ['voice_show', 'channel']];
$give = function (array $p, string $days) use ($act, $ALL) { foreach (array_merge($ALL, [['log_days', $days]]) as [$k, $v]) $act($p, 'priv_set', ['k' => $k, 'v' => $v]); };
$allOff = fn(string $id): bool => !array_filter(array_keys(GP_LABELS), fn($k) => gp_on($id, $k) || gp_on_many([$id], $k));
$vrcOn = fn(array $p, string $vid) => vrc_save_account($p['uid'], ['id' => $vid, 'displayName' => 'VR m'], ['auth' => 'x']);
$logN = fn(int $uid) => (function () use ($uid) { $st = gp_db()->prepare('SELECT COUNT(*) FROM gc_privacy_log WHERE uid = ?'); $st->execute([$uid]); return (int)$st->fetchColumn(); })();
$m = $mk('merge', $rUse); $z = $mk('zwei', $rUse); gid_who($user($m)); gid_who($user($z));
$give($m, '30');
t(gp_on($m['id'], 'net_on') && gp_on_many([$m['id'], $z['id']], 'voice_show') === [$m['id'] => true], 'vorher eingeschaltet');
al_db()->prepare("INSERT INTO album_albums (name, kind, owner, created, status) VALUES ('A', 'friends', ?, 1, 'active')")->execute([$m['id']]); $aid = (int)al_db()->lastInsertId();
al_db()->prepare('INSERT INTO album_members (album_id, vrc_id, added, accepted) VALUES (?, ?, 1, 1)')->execute([$aid, $m['id']]);
al_db()->prepare("INSERT INTO album_photos (album_id, pid, kid, author, device, meta, size, created, status) VALUES (?, 'p', 'k', ?, 'd', 'm', 3, 1, 'active')")->execute([$aid, $m['id']]); $pid = (int)al_db()->lastInsertId();
al_db()->prepare("INSERT INTO album_reports (album_id, photo_id, reporter, author, created, status, resolver) VALUES (?, ?, ?, ?, 1, 'done', ?)")->execute([$aid, $pid, $m['id'], $m['id'], $m['id']]);
nc_db()->exec('CREATE TABLE IF NOT EXISTS gc_friendlog (id INTEGER PRIMARY KEY AUTOINCREMENT, vrc_id TEXT NOT NULL, at INTEGER NOT NULL DEFAULT 0, kind TEXT NOT NULL DEFAULT \'\', other TEXT NOT NULL DEFAULT \'\', ref INTEGER NOT NULL DEFAULT 0)');
nc_db()->prepare("INSERT INTO gc_friendlog (vrc_id, kind, other) VALUES (?, 'friend', ?)")->execute([$m['id'], $z['id']]);
// Datenbank direkt umgehängt (ohne vrc_save_account): schon ohne jedes Aufräumen wirkt nichts mehr
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, avatar, cookies, me_json, connected_at) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$m['uid'], $m['vid'], 'VR m', '', vrc_encrypt([]), '{}', 1]);
t($allOff($m['id']) && $allOff($m['vid']) && $rows('gc_privacy', $m['id']) === 5, 'VRChat verbunden: Zustimmung der GhostID wirkt sofort nicht mehr');
$GLOBALS['ev'] = [];
gid_who($user($m));   // Zusammenführen
$g = gp_get($m['vid']);
t($same($g, ['log_days' => 30] + $def) && $allOff($m['vid']), 'Zusammenführen: nie gefragt unter der VRChat-ID → alles aus, kürzere Aufbewahrung bleibt');
t(count($GLOBALS['ev']) === 4 && !array_filter($GLOBALS['ev'], fn($x) => $x[0] !== 'privacy' || $x[1] !== $m['vid'] || !in_array($x[4], ['0', 'none'], true)), 'Zusammenführen: Ereignis „aus“ je Einwilligung für die neue Kennung');
$snap = (string)(function () use ($m) { $st = nc_db()->prepare('SELECT snapshot FROM gid_merges WHERE user_id = ? ORDER BY id DESC LIMIT 1'); $st->execute([$m['uid']]); return $st->fetchColumn(); })();
t(str_contains($snap, 'album_albums') && !str_contains($snap, 'gc_friendlog') && !str_contains($snap, 'gc_privacy'), 'Sicherung ohne Freundes-Log und Einwilligungen');
t($rows('gc_privacy', $m['id']) === 0 && $logN($m['uid']) === 9, 'Nachweis: 5 Zustimmungen/Einstellungen + 4 × beendet');
$col = function (string $sql) use ($aid) { $st = al_db()->prepare($sql); $st->execute([$aid]); return $st->fetchColumn(); };
t($col('SELECT owner FROM album_albums WHERE id = ?') === $m['vid'] && $col('SELECT vrc_id FROM album_members WHERE album_id = ?') === $m['vid']
    && $col('SELECT author FROM album_photos WHERE album_id = ?') === $m['vid'] && $col('SELECT reporter FROM album_reports WHERE album_id = ?') === $m['vid']
    && $col('SELECT author FROM album_reports WHERE album_id = ?') === $m['vid'] && $col('SELECT resolver FROM album_reports WHERE album_id = ?') === $m['vid'], 'Alben, Mitgliedschaft, Bilder, Meldungen ziehen um');
// Trennen: beendet, auch nach erneutem Verbinden derselben VRChat-ID
$give($m, '365'); $GLOBALS['ev'] = [];
t(gp_on($m['vid'], 'net_on') && gp_get($m['vid'])['log_days'] === 365, 'unter der VRChat-ID neu zugestimmt');
vrc_disconnect($m['uid'], false);
t($allOff($m['vid']) && $allOff($m['id']) && gp_open($m['uid']) === [] && count($GLOBALS['ev']) === 4 && $GLOBALS['ev'][0][1] === $m['vid'], 'VRChat getrennt: alle Zustimmungen enden, Ereignis für die alte Kennung');
t($same($act($m, 'priv_get')['privacy'], $def), 'getrennt: Schalter aus, Aufbewahrung höchstens Standard');
$vrcOn($m, $m['vid']); gid_who($user($m));
t($allOff($m['vid']), 'wieder verbunden: alte Zustimmung lebt nicht auf');
// Wechseln auf eine andere VRChat-ID
$give($m, '90'); $vid2 = 'usr_' . substr(md5('2' . $tag), 0, 8) . '-1111-2222-3333-' . substr(md5('2' . $tag), 8, 12);
$vrcOn($m, $vid2); gid_who($user($m));
t($allOff($m['vid']) && $allOff($vid2) && gp_open($m['uid']) === [], 'VRChat gewechselt: weder alte noch neue Kennung hat eine Zustimmung');
// dieselbe VRChat-ID an einem anderen Konto: nichts geht über; auch bei Zeilen, die direkt in der Datenbank stehen blieben
$give($m, '90');
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$m['uid']]);
vrc_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$m['id']]);
$vrcOn($z, $vid2); gid_who($user($z));
t($allOff($vid2) && gp_get($vid2)['voice_show'] === 'none' && $rows('gc_privacy', $vid2) === 5, 'VRChat-ID jetzt an anderem Konto: Zustimmung geht nicht über');
$act($z, 'priv_set', ['k' => 'net_on', 'v' => '1']);
t(gp_on($vid2, 'net_on') && !gp_on($vid2, 'meet_on') && count(gch_export($z['uid'])['privacy']['consent_log']) === 1, 'neues Konto fragt selbst; Export ohne Nachweise der anderen Person');
$GLOBALS['ev'] = []; $n1 = gp_care(); $n2 = gp_care();
t($n1 === 4 && $n2 === 0 && count($GLOBALS['ev']) === 4 && gp_open($m['uid']) === [] && gp_on($vid2, 'net_on'), 'Aufräum-Aufgabe beendet liegen gebliebene Zustimmungen, wiederholbar');
// zwei Konten an einer VRChat-ID (Altbestand): nicht eindeutig → aus
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, avatar, cookies, me_json, connected_at) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$m['uid'], $vid2, 'VR m', '', vrc_encrypt([]), '{}', 1]);
t($allOff($vid2) && gp_idents([$m['uid'], $z['uid']]) === [min($m['uid'], $z['uid']) => '', max($m['uid'], $z['uid']) => ''], 'mehrdeutige Verbindung: aus');
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$m['uid']]);
// gebündelte Ermittlung = gid_ident(); auch nur über die App verknüpft
$ap = $mk('app', $rUse);
vrc_db()->prepare('INSERT INTO nexus_devices (vrc_id, token_hash, created, last_seen, gn_uid) VALUES (?, ?, 1, 1, ?)')->execute([$ap['vid'], bin2hex(random_bytes(16)), $ap['uid']]);
$all = [$gn, $vr, $other, $m, $z, $ap]; $id = gp_idents(array_column($all, 'uid'));
t($id[$ap['uid']] === $ap['vid'] && !array_filter($all, fn($p) => $id[$p['uid']] !== gid_ident($p['uid'])[0]), 'gp_idents stimmt mit gid_ident überein (App-Verknüpfung eingeschlossen)');
$act($ap, 'priv_set', ['k' => 'net_on', 'v' => '1']); $on1 = gp_on($ap['vid'], 'net_on');
site_db()->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$ap['uid']]);
t($on1 && $allOff($ap['vid']), 'inaktives Konto: Zustimmung wirkt nicht');

// ---------- Widerruf ohne Zugang (gesperrt, ohne Recht) ----------
$b = $mk('bann', $rUse); gid_who($user($b)); foreach ([['log_on', '1'], ['voice_show', 'friends']] as [$k, $v]) $act($b, 'priv_set', ['k' => $k, 'v' => $v]);
nx_db()->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$b['id']]);
t(str_contains(err(fn() => $act($b, 'priv_set', ['k' => 'log_on', 'v' => '0'])), 'gesperrt') && gp_open($b['uid']) === ['log_on', 'voice_show'], 'gesperrt: Schalter nicht erreichbar, Zustimmungen offen');
$GLOBALS['ev'] = [];
t(gp_revoke_all(['preview' => 5] + $user($b)) === 2 && $allOff($b['id']) && gp_open($b['uid']) === [] && count($GLOBALS['ev']) === 2 && gp_revoke_all($user($b)) === 0, 'gesperrt: alles widerrufen (auch in „Ansicht als Rolle“), wirkt sofort, wiederholbar');
$GLOBALS['__gc_dir'] = $tmp . '/hook';   // nie zurück auf inc/modules: die echte gcfriendlog.php hätte dieselben Funktionsnamen wie die Attrappe

// ---------- Aufräumen ----------
gp_db()->prepare('INSERT INTO gc_privacy_log (uid, vrc_id, k, v, ver, at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$gn['uid'], $gn['id'], 'net_on', '1', '1', time() - GP_LOG_KEEP - 100]);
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
t(isset($x['privacy']['settings'], $x['privacy']['consent_log'], $x['albums']['owned'], $x['encrypted_rooms']['messages']) && isset($x['friendlog']['ids']), 'Export: Einstellungen, Nachweis, Alben, 🔒-Metadaten');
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
    . ' if ($sub === "take") return ["got" => gch_upload($in, "ct", 7)];'
    . ' return ["got" => isset($in["_files"]["ct"]["tmp_name"]) ? file_get_contents($in["_files"]["ct"]["tmp_name"]) : "", "spoof" => isset($in["_files"]["x"])]; }');
file_put_contents($tmp . '/views/friendlog.php', '<div class="gc-card sz-xl" id="TESTVIEW"><?= e($l) ?></div><?php $menu = $view = $me = null; ?>');
file_put_contents($tmp . '/views/friendlog.head.php', '<?php header("X-Test-Head: 1"); echo "HEADTEXT";');
file_put_contents($tmp . '/views/together.php', '<div id="HALB"><?php throw new RuntimeException("geheim-intern");');
file_put_contents($tmp . '/views/albums.php', '<div id="ALBEN"></div>'); file_put_contents($tmp . '/views/albums.head.php', '<?php throw new RuntimeException("x");');
mkdir($tmp . '/css'); file_put_contents($tmp . '/css/gc-friendlog.css', '/**/');
mkdir($tmp . '/js'); file_put_contents($tmp . '/js/community-albums.js', '//'); file_put_contents($tmp . '/js/gc-friendlog.js', '//');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' $GLOBALS["__gc_dir"] = ' . var_export($tmp . '/web', true) . '; $GLOBALS["__gc_views"] = ' . var_export($tmp . '/views', true) . '; $GLOBALS["__gc_js"] = ' . var_export($tmp . '/js', true) . '; $GLOBALS["__gc_css"] = ' . var_export($tmp . '/css', true) . ';'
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
[, , $b2] = $http('/community.php', ['act' => 'album_take', 'ct' => new CURLFile($tmp . '/ct')], $head); file_put_contents($tmp . '/ct', 'CHIFFRE8');
[$c3, , $b3] = $http('/community.php', ['act' => 'album_take', 'ct' => new CURLFile($tmp . '/ct')], $head);
[$c4, , $b4] = $http('/community.php', ['act' => 'album_take', '_files[ct][tmp_name]' => '/etc/hostname', '_files[ct][error]' => '0'], $head);
t(json_decode($b2, true) === ['got' => 'CHIFFRE'] && $c3 === 400 && str_contains($b3, 'zu groß') && $c4 === 400 && str_contains($b4, 'Datei fehlt'), 'HTTP: gch_upload liest nur echte Uploads bis zur Höchstgröße');
t($c === 200 && ($j['got'] ?? '') === 'CHIFFRE' && ($j['spoof'] ?? true) === false, 'HTTP: Datei-Upload kommt an, „_files“ lässt sich nicht vortäuschen');
[$c, $hd, $b] = $http('/community.php?v=friendlog');
t(stripos($hd, 'X-Test-Head: 1') !== false && !str_contains($b, 'HEADTEXT') && str_contains($b, 'assets/css/gc-friendlog.css?v=') && str_contains($b, 'assets/js/community-app.js?v='), 'HTTP: Kopfzeilen-Datei, Stylesheet und Grundskript der Ansicht');
t($c === 200 && str_contains($b, 'id="TESTVIEW"') && !str_contains($b, 'id="s-friendlog"') && str_contains($b, 'assets/js/gc-friendlog.js?v='), 'HTTP: eigene Ansicht und Skript statt Platzhalter');
[$c, , $b] = $http('/community.php?v=chat');
t($c === 200 && str_contains($b, 'id="s-chat"') && !str_contains($b, 'gc-net.js'), 'HTTP: ohne Ansicht/Skript bleibt der Platzhalter');
[$c, , $b] = $http('/community.php?v=together');
t($c === 200 && !str_contains($b, 'HALB') && !str_contains($b, 'geheim-intern') && str_contains($b, 'lässt sich gerade nicht laden') && str_contains($b, '</body>'), 'HTTP: Fehler in einer Ansicht → nur Hinweis, Seite bleibt ganz');
[$c, , $b] = $http('/community.php?v=albums');
t($c === 200 && !str_contains($b, 'ALBEN') && !str_contains($b, 'community-albums.js') && str_contains($b, 'lässt sich gerade nicht laden'), 'HTTP: Kopfzeilen gescheitert → keine Ansicht, kein Skript');
// Widerruf-Karte: nur wenn die Schalter nicht erreichbar sind
$act($h, 'priv_set', ['k' => 'net_on', 'v' => '1']);
[, , $b] = $http('/community.php'); $free = !str_contains($b, 'id="gcRevoke"');
nx_db()->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$h['id']]);
[, , $b] = $http('/community.php?v=friends'); $ban = str_contains($b, 'id="gcRevoke"');
nx_db()->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$h['id']]);
site_db()->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$rNo, $h['uid']]); try { site_db()->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$h['uid']]); } catch (Throwable $e) {}
[, , $b] = $http('/community.php'); $noRight = str_contains($b, 'id="gcRevoke"') && str_contains($b, GP_LABELS['net_on']) && !str_contains($b, GP_LABELS['log_on']);
t($free && $ban && $noRight, 'HTTP: Karte zum Widerrufen bei Sperre und fehlendem Recht' . json_encode([$free, $ban, $noRight]));
[$c] = $http('/community.php', ['gcpriv' => 'off']);
t($c === 403 && gp_on($h['id'], 'net_on'), 'HTTP: Widerruf ohne CSRF-Token abgelehnt');
[$c, $hd] = $http('/community.php', ['gcpriv' => 'off'], $head);
t($c === 303 && !gp_on($h['id'], 'net_on') && gp_open($h['uid']) === [], 'HTTP: ohne Recht alles widerrufen');
proc_terminate($proc);
@unlink($tmp . '/jar');
t(gch_view_file('../x') === '' && gch_view_file('gibtsnicht') === '', 'keine Ansichten ohne Datei, keine Pfade');

echo "\n$n Prüfungen, $fails Fehler\n";
if (!$fails) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($tmp); }
else echo "Arbeitsordner: $tmp\n";
ob_end_flush();
exit($fails ? 1 : 0);
