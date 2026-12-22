<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Melden aus 🔒-Kanälen (rooms.php) und Foto-Alben (albums.php): bestätigt / „nicht bestätigt“ (encreport.php) – nur Testkonten, Attrappen.
 *   php tools/tests/enc_report_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/enc_report_test.php     (lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnencrep-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/nexuscomm.php';
require_once __DIR__ . '/../../inc/modules/spaces.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
require_once __DIR__ . '/../../inc/modules/albums.php';
require_once __DIR__ . '/../../inc/modules/automod.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (NcError | NxError $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = al_db(); rm_seed();
set_setting('community_wordfilter', 'verbotenwort');
$GLOBALS['__rm_live_log'] = [];

// ---------- Schema: additiv, wiederholbar ----------
er_schema(); er_schema();
t(in_array('unverified', db_columns($db, 'comm_room_enc_reports'), true) && in_array('unverified', db_columns($db, 'album_reports'), true), 'Spalte unverified in beiden Tabellen (' . $engine . ')');

// ---------- Testkonten ----------
$u = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-444444444444';
$A = $u('a'); $C = $u('c'); $E = $u('e'); $X = $u('f');   // A beschuldigt (Besitzerin), C und E melden, X fremd
cs_schema(); $sdb = site_db();
$sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['EncRep' . bin2hex(random_bytes(3))]); $role = (int)$sdb->lastInsertId();
$KEYS = []; $UID = [];
foreach ([$A => 'Anna', $C => 'Cleo', $E => 'Emil', $X => 'Xaver'] as $id => $nm) {
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$id, $nm, time(), time()]);
    $kp = sodium_crypto_sign_keypair(); $KEYS[$id] = ['sk' => sodium_crypto_sign_secretkey($kp), 'pk' => sodium_crypto_sign_publickey($kp), 'dev' => bin2hex(random_bytes(8))];
    $db->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen) VALUES (?, ?, 'x', ?, 1, 'x', 'x', ?, ?)")->execute([$KEYS[$id]['dev'], $id, base64_encode($KEYS[$id]['pk']), time(), time()]);
    $UID[$id] = auth_create('er' . bin2hex(random_bytes(4)), 'Test-Passwort-123!', $role, 'EncRep ' . $nm);
    vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, '', '', ?)")->execute([$UID[$id], $id, time()]);
}
$w = fn(string $id, bool $mod = false) => ['vrc_id' => $id, '_mod' => $mod, '_nsfw' => false];
$sdb->prepare("INSERT INTO cs_spaces (slug, name, owner_id, join_mode, visibility, status, created, updated) VALUES (?, 'Meldeclub', ?, 'open', 'public', 'active', ?, ?)")->execute(['er-' . bin2hex(random_bytes(3)), $UID[$A], time() - 3600, time()]);
$sid = (int)$sdb->lastInsertId();
foreach ([$C, $E] as $id) $sdb->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, 'member', 'active', ?)")->execute([$sid, $UID[$id], time() - 600]);
$srv = array_values(array_filter(rm_list($w($A))['servers'], fn($s) => $s['id'] === $sid))[0];
$room = $srv['channels'][0]['id'];
$other = rm_channel_save($w($A), $sid, ['name' => 'zwei', 'enc' => 1])['id'];

$msg = function (int $r, string $text) use ($w, $A, $KEYS) {
    $mid = bin2hex(random_bytes(8)); $ts = (int)(microtime(true) * 1000);
    $id = rm_enc_post(['vrc_id' => $A, '_mod' => true, '_nsfw' => false], $r, ['mid' => $mid, 'dev' => $KEYS[$A]['dev'], 'epoch' => rm_enc_members($w($A), $r)['epoch'],
        'env' => ['v' => 1, 's' => bin2hex(random_bytes(8)), 'i' => 0, 'c' => base64_encode(random_bytes(48)), 'sig' => base64_encode(random_bytes(64))]])['id'];
    return ['id' => $id, 'ts' => $ts, 'text' => $text, 'reason' => 'Beleidigung',
        'rsig' => base64_encode(sodium_crypto_sign_detached(rm_report_payload($r, $mid, $ts, $text), $KEYS[$A]['sk']))];
};
$bad = fn(array $m) => ['text' => 'erfundener Text', 'unverified' => 1] + $m;
$rows = fn(int $enc) => $db->query('SELECT * FROM comm_room_enc_reports WHERE enc_id = ' . (int)$enc . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$amCount = fn() => (int)am_db()->query('SELECT COUNT(*) FROM am_queue')->fetchColumn() + (int)am_db()->query('SELECT COUNT(*) FROM am_hits')->fetchColumn();

// ---------- Räume: altes Verhalten ----------
$m1 = $msg($room, 'hallo');
t(err(fn() => rm_enc_report($w($C), $room, ['text' => 'falsch'] + $m1), 'Signatur'), 'Raum: falsche Signatur ohne Kennzeichen → abgelehnt wie bisher');
t(err(fn() => rm_enc_report($w($C), $room, ['ts' => $m1['ts'] + 3 * 86400000] + $m1), 'Zeitstempel'), 'Raum: falsche Zeit ohne Kennzeichen → abgelehnt wie bisher');
t(!$rows($m1['id']), 'Raum: nichts gespeichert');
$r = rm_enc_report($w($C), $room, ['unverified' => 1] + $m1);
t($r['verified'] === true && $r['unverified'] === false && (int)$rows($m1['id'])[0]['unverified'] === 0, 'Raum: Signatur stimmt → bestätigt, trotz Kennzeichen');
t(rm_enc_report($w($C), $room, $bad($m1))['verified'] === true && count($rows($m1['id'])) === 1, 'Raum: nach bestätigter keine zweite (nicht bestätigte) Zeile');

// ---------- Räume: nicht bestätigt ----------
$m2 = $msg($room, 'zweite');
$before = [$amCount(), $db->query('SELECT status, env FROM comm_room_enc WHERE id = ' . $m2['id'])->fetch(PDO::FETCH_ASSOC), rm_sanction($sid, $A)];
$r = rm_enc_report($w($C), $room, ['text' => 'ein verbotenwort', 'unverified' => 1] + $m2);
$row = $rows($m2['id'])[0];
t($r['ok'] && $r['verified'] === false && $r['unverified'] === true && str_contains($r['msg'], 'nicht bestätigt'), 'Raum: falsche Signatur mit Kennzeichen → angenommen, Antwort sagt „nicht bestätigt“');
t((int)$row['unverified'] === 1 && $row['author'] === $A && $row['plaintext'] === 'ein verbotenwort' && $row['verdict'] === '', 'Raum: als nicht bestätigt gespeichert, beschuldigte Person laut Server, keine Auto-Bewertung');
$after = [$amCount(), $db->query('SELECT status, env FROM comm_room_enc WHERE id = ' . $m2['id'])->fetch(PDO::FETCH_ASSOC), rm_sanction($sid, $A)];
t($before === $after, 'Raum: keine automatische Folge (Automod, Ausblenden, Sperre)');
t(rm_enc_report($w($C), $room, $bad($m2))['msg'] === 'Schon gemeldet.' && count($rows($m2['id'])) === 1, 'Raum: dieselbe Zeile nicht doppelt');
rm_mod($w($A), $room, 'report_done', ['report' => (int)$row['id']]);
t(rm_enc_report($w($C), $room, $bad($m2))['msg'] === 'Schon gemeldet.' && count($rows($m2['id'])) === 1, 'Raum: auch nach dem Erledigen nicht erneut');
$r = rm_enc_report($w($C), $room, $m2);
$row = $rows($m2['id'])[0];
t($r['verified'] === true && count($rows($m2['id'])) === 1 && (int)$row['unverified'] === 0 && $row['status'] === 'open' && $row['plaintext'] === 'zweite', 'Raum: später bestätigt → dieselbe Meldung wird bestätigt und wieder offen');

// ---------- Anzeige ----------
$m3 = $msg($room, 'dritte');
rm_enc_report($w($C), $room, $bad($m3));
$m4 = $msg($room, 'vierte'); rm_enc_report($w($C), $room, $m4);
$q = rm_mod($w($A), $room, 'queue', [])['reports'];
$last = end($q);
t((int)$last['enc_id'] === $m3['id'] && $last['unverified'] === true && $last['verified'] === false && $last['notice'] === ER_NOTICE && str_starts_with($last['plaintext'], ER_NOTICE), 'Raum-Team: nicht bestätigt steht hinten, mit Hinweis im Feld und im Text');
t($q[0]['verified'] === true && $q[0]['notice'] === '' && !str_contains($q[0]['plaintext'], ER_NOTICE), 'Raum-Team: bestätigte ohne Hinweis, zuerst');

// ---------- entferntes Gerät, Zeit, Länge ----------
$m5 = $msg($room, 'vom alten Gerät');
$m6 = $msg($room, str_repeat('a', 4001));
$m7 = $msg($room, 'falsche Uhr');
t(rm_enc_report($w($E), $room, ['unverified' => 1] + $m6)['verified'] === false && mb_strlen($rows($m6['id'])[0]['plaintext']) === 4000, 'Raum: zu langer Text → nicht bestätigt, auf 4000 gekürzt');
$future = $m7['ts'] + 3 * 86400000;
t(rm_enc_report($w($E), $room, ['ts' => $future, 'unverified' => 1] + $m7)['verified'] === false, 'Raum: Zeit außerhalb → nicht bestätigt');
$db->prepare('DELETE FROM chat_devices WHERE device_id = ?')->execute([$KEYS[$A]['dev']]);
t(err(fn() => rm_enc_report($w($E), $room, $m5), 'Signatur'), 'Raum: entferntes Gerät, alte App → wie bisher abgelehnt');
t(rm_enc_report($w($E), $room, ['unverified' => 1] + $m5)['verified'] === false, 'Raum: entferntes Gerät mit Kennzeichen → nicht bestätigt');
$db->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen) VALUES (?, ?, 'x', ?, 1, 'x', 'x', ?, ?)")->execute([$KEYS[$A]['dev'], $A, base64_encode($KEYS[$A]['pk']), time(), time()]);

// ---------- Rechte, fremde Zeile ----------
$m8 = $msg($room, 'achte');
t(err(fn() => rm_enc_report($w($X), $room, $bad($m8)), 'Mitglieder') && !$rows($m8['id']), 'Raum: Nichtmitglied kann nicht melden');
t(err(fn() => rm_enc_report($w($C), $other, $bad($m8)), 'nicht gefunden'), 'Raum: Zeile eines anderen Kanals abgelehnt');
t(err(fn() => rm_enc_report($w($C), $room, ['id' => 999999] + $bad($m8)), 'nicht gefunden'), 'Raum: erfundene Zeile abgelehnt');
t(err(fn() => rm_enc_report($w($A), $room, $bad($m8)), 'Eigene'), 'Raum: eigene Nachricht nicht meldbar');
$db->prepare('UPDATE comm_room_enc SET created = ? WHERE id = ?')->execute([time() - 3600, $m8['id']]);
t(err(fn() => rm_enc_report($w($C), $room, $bad($m8)), 'nicht gefunden'), 'Raum: Nachricht von vor dem Beitritt nicht unbestätigt meldbar');

// ---------- Album: Verhalten ----------
$alb = (int)al_create($w($A), ['name' => 'Meldealbum', 'kind' => 'friends', 'members' => [$C, $E]])['id'];
al_accept($w($C), $alb, true); al_accept($w($E), $alb, true);
$alb2 = (int)al_create($w($A), ['name' => 'Zweites', 'kind' => 'friends'])['id'];
$plain = "\x89PNG\r\n\x1a\n" . random_bytes(300);
$photo = function (int $album) use ($w, $A, $KEYS, $plain) {
    $p = al_put($w($A), $album, ['pid' => bin2hex(random_bytes(16)), 'kid' => bin2hex(random_bytes(8)), 'epoch' => al_members($w($A), $album)['epoch'], 'dev' => $KEYS[$A]['dev'], 'ct' => base64_encode(random_bytes(100)), 'meta' => base64_encode(random_bytes(60))]);
    $row = al_photo_row($album, (int)$p['id']); $ts = $row['created'] * 1000;
    return ['photo' => (int)$p['id'], 'plain' => base64_encode($plain), 'ts' => $ts, 'reason' => 'x', 'rsig' => base64_encode(sodium_crypto_sign_detached(al_report_payload($album, $row['pid'], $ts, hash('sha256', $plain)), $KEYS[$A]['sk']))];
};
$fake = fn(array $p) => ['plain' => base64_encode("\x89PNG\r\n\x1a\nerfunden"), 'unverified' => 1] + $p;
$areps = fn(int $photo) => $db->query('SELECT * FROM album_reports WHERE photo_id = ' . $photo . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$p1 = $photo($alb);
t(err(fn() => al_report($w($C), $alb, ['unverified' => 0] + $fake($p1)), 'Signatur') && err(fn() => al_report($w($C), $alb, ['ts' => $p1['ts'] + 3 * 86400000] + $p1), 'Zeitstempel') && !$areps($p1['photo']), 'Album: ohne Kennzeichen abgelehnt wie bisher');
$p9 = $photo($alb2);
t(err(fn() => al_report($w($X), $alb, $fake($p1)), 'Mitglieder') && err(fn() => al_report($w($C), $alb, $fake($p9)), 'nicht gefunden'), 'Album: Nichtmitglied und fremdes Bild abgelehnt');
t(err(fn() => al_report($w($C), $alb, ['plain' => ''] + $fake($p1)), 'Bild fehlt'), 'Album: ohne Bild abgelehnt');
t(err(fn() => al_report($w($C), $alb, ['plain' => base64_encode(random_bytes(al_set('album_max_mb') * 1048576 + 1))] + $fake($p1)), 'Bild fehlt'), 'Album: Größengrenze gilt auch nicht bestätigt');
// C hat schon 2 nicht bestätigte Raum-Zeilen heute (m2 wurde bestätigt, m3 bleibt) – Grenze gilt für Räume und Alben zusammen
$mine = fn() => (int)$db->query("SELECT COUNT(*) FROM comm_room_enc_reports WHERE unverified = 1 AND reporter = '$C'")->fetchColumn() + (int)$db->query("SELECT COUNT(*) FROM album_reports WHERE unverified = 1 AND reporter = '$C'")->fetchColumn();
$r = al_report($w($C), $alb, $fake($p1));
$row = $areps($p1['photo'])[0];
t($r['verified'] === false && $r['unverified'] === true && (int)$row['unverified'] === 1 && $row['author'] === $A, 'Album: mit Kennzeichen angenommen, als nicht bestätigt gespeichert');
t(al_report($w($C), $alb, $fake($p1))['msg'] === 'Schon gemeldet.' && count($areps($p1['photo'])) === 1, 'Album: dasselbe Bild nicht doppelt');
t(al_photo_row($alb, $p1['photo'])['status'] === 'active', 'Album: keine automatische Folge für das Bild');
$p2 = $photo($alb); al_report($w($C), $alb, $p2);
$items = al_reports($w($A), $alb)['items'];
t($items[0]['photo'] === $p2['photo'] && $items[0]['verified'] === true && $items[0]['notice'] === '' && end($items)['unverified'] === true && str_starts_with(end($items)['reason'], ER_NOTICE), 'Album-Leitung: bestätigte zuerst, nicht bestätigte mit Hinweis');
$r = al_report($w($C), $alb, $p1);
$row = $areps($p1['photo'])[0];
t($r['verified'] === true && count($areps($p1['photo'])) === 1 && (int)$row['unverified'] === 0 && $row['sha'] === hash('sha256', $plain) && al_report_image($w($A), (int)$row['id'])[1] === $plain, 'Album: später bestätigt → Meldung und Beweisbild ersetzt');
$p3 = $photo($alb);
t(al_report($w($E), $alb, ['unverified' => 1] + $p3)['verified'] === true, 'Album: Signatur stimmt → bestätigt trotz Kennzeichen');
$p4 = $photo($alb);
$db->prepare('DELETE FROM chat_devices WHERE device_id = ?')->execute([$KEYS[$A]['dev']]);
t(err(fn() => al_report($w($E), $alb, $p4), 'Signatur'), 'Album: entferntes Gerät, alte App → abgelehnt');
$p5 = ['unverified' => 1] + $p4;

// ---------- Grenze ----------
$have = $mine(); $done = 0;
$pics = [];
$db->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen) VALUES (?, ?, 'x', ?, 1, 'x', 'x', ?, ?)")->execute([$KEYS[$A]['dev'], $A, base64_encode($KEYS[$A]['pk']), time(), time()]);
for ($i = $have; $i < ER_UNVERIFIED_DAY; $i++) { $p = $photo($alb); if (!al_report($w($C), $alb, $fake($p))['verified']) $done++; }
t($have >= 1 && $mine() === ER_UNVERIFIED_DAY && $done === ER_UNVERIFIED_DAY - $have, 'Grenze: ' . ER_UNVERIFIED_DAY . ' nicht bestätigte je Person und Tag (Räume + Alben zusammen)');
$p6 = $photo($alb); $m9 = $msg($room, 'neunte');
t(err(fn() => al_report($w($C), $alb, $fake($p6)), 'Höchstens') && err(fn() => rm_enc_report($w($C), $room, $bad($m9)), 'Höchstens'), 'Grenze: weitere werden in beiden abgelehnt');
t(rm_enc_report($w($C), $room, $m9)['verified'] === true && al_report($w($C), $alb, $p6)['verified'] === true, 'Grenze: bestätigte gehen weiterhin');
t(al_report($w($E), $alb, $fake($photo($alb)))['ok'] === true, 'Grenze: gilt je Person');
foreach (['comm_room_enc_reports', 'album_reports'] as $tb) $db->prepare("UPDATE $tb SET created = ? WHERE reporter = ?")->execute([time() - 90000, $C]);
t(al_report($w($C), $alb, $fake($photo($alb)))['ok'] === true, 'Grenze: nach 24 Stunden wieder frei');

echo "\n" . ($n - $fails) . "/$n ok" . ($fails ? " – $fails FEHLER" : '') . "\n";
exit($fails ? 1 : 0);
