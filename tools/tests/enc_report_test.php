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
$A = $u('a'); $C = $u('c'); $E = $u('e'); $X = $u('f'); $M = $u('d');   // A beschuldigt (Besitzerin), C und E melden, X fremd, M im Raum-Team
cs_schema(); $sdb = site_db();
$sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['EncRep' . bin2hex(random_bytes(3))]); $role = (int)$sdb->lastInsertId();
$KEYS = []; $UID = [];
foreach ([$A => 'Anna', $C => 'Cleo', $E => 'Emil', $X => 'Xaver', $M => 'Mara'] as $id => $nm) {
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$id, $nm, time(), time()]);
    $kp = sodium_crypto_sign_keypair(); $KEYS[$id] = ['sk' => sodium_crypto_sign_secretkey($kp), 'pk' => sodium_crypto_sign_publickey($kp), 'dev' => substr(hash('sha256', sodium_crypto_sign_publickey($kp)), 0, 16)];   // wie nexuschat.php publish
    $db->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen) VALUES (?, ?, 'x', ?, 1, 'x', 'x', ?, ?)")->execute([$KEYS[$id]['dev'], $id, base64_encode($KEYS[$id]['pk']), time(), time()]);
    $UID[$id] = auth_create('er' . bin2hex(random_bytes(4)), 'Test-Passwort-123!', $role, 'EncRep ' . $nm);
    vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, '', '', ?)")->execute([$UID[$id], $id, time()]);
}
$w = fn(string $id, bool $mod = false) => ['vrc_id' => $id, '_mod' => $mod, '_nsfw' => false];
$sdb->prepare("INSERT INTO cs_spaces (slug, name, owner_id, join_mode, visibility, status, created, updated) VALUES (?, 'Meldeclub', ?, 'open', 'public', 'active', ?, ?)")->execute(['er-' . bin2hex(random_bytes(3)), $UID[$A], time() - 3600, time()]);
$sid = (int)$sdb->lastInsertId();
foreach ([$C => 'member', $E => 'member', $M => 'mod'] as $id => $rl) $sdb->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, ?, 'active', ?)")->execute([$sid, $UID[$id], $rl, time() - 600]);
$srv = array_values(array_filter(rm_list($w($A))['servers'], fn($s) => $s['id'] === $sid))[0];
$room = $srv['channels'][0]['id'];
$other = rm_channel_save($w($A), $sid, ['name' => 'zwei', 'enc' => 1])['id'];

$msg = function (int $r, string $text, int $skew = 0) use ($w, $A, $KEYS) {
    $mid = bin2hex(random_bytes(8)); $ts = (int)(microtime(true) * 1000) + $skew;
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
rm_mod($w($M), $room, 'report_done', ['report' => (int)$row['id']]);
t(rm_enc_report($w($C), $room, $bad($m2))['msg'] === 'Schon gemeldet.' && count($rows($m2['id'])) === 1, 'Raum: auch nach dem Erledigen nicht erneut');
$r = rm_enc_report($w($C), $room, $m2);
$row = $rows($m2['id'])[0];
t($r['verified'] === true && count($rows($m2['id'])) === 1 && (int)$row['unverified'] === 0 && $row['status'] === 'open' && $row['plaintext'] === 'zweite', 'Raum: später bestätigt → dieselbe Meldung wird bestätigt und wieder offen');

// ---------- Anzeige ----------
$m3 = $msg($room, 'dritte');
rm_enc_report($w($C), $room, $bad($m3));
$m4 = $msg($room, 'vierte'); rm_enc_report($w($C), $room, $m4);
$q = rm_mod($w($M), $room, 'queue', ['unverified' => 1])['reports'];
$last = end($q);
t((int)$last['enc_id'] === $m3['id'] && $last['unverified'] === true && $last['verified'] === false && $last['notice'] === ER_NOTICE && str_starts_with($last['plaintext'], ER_NOTICE), 'Raum-Team: nicht bestätigt steht hinten, mit Hinweis im Feld und im Text');
t($q[0]['verified'] === true && $q[0]['notice'] === '' && !str_contains($q[0]['plaintext'], ER_NOTICE), 'Raum-Team: bestätigte ohne Hinweis, zuerst');

t(rm_mod($w($M), $room, 'queue', [])['reports'] === array_values(array_filter($q, fn($x) => $x['verified'])) && rm_mod($w($M), $room, 'queue', [])['hidden'] === 1, 'Ältere App (ohne Kennzeichen in der Anfrage): nicht bestätigte fehlen, nur ihre Zahl kommt mit');
$own = rm_mod($w($A), $room, 'queue', ['unverified' => 1]);
t($own['reports'] === [] && $own['hidden'] === 0, 'Gemeldete Person im Team sieht Meldungen über sich nicht (auch keine Zahl)');
$rid4 = (int)$rows($m4['id'])[0]['id'];
t(err(fn() => rm_mod($w($A), $room, 'report_done', ['report' => $rid4]), 'nicht gefunden') && err(fn() => rm_mod($w($A), $room, 'report_done', ['report' => 999999]), 'nicht gefunden') && $rows($m4['id'])[0]['status'] === 'open', 'Gemeldete Person kann die Meldung über sich nicht erledigen (gleiche Antwort wie „gibt es nicht“)');
rm_enc_delete($w($A), $room, $m4['id']);
t(count(rm_mod($w($M), $room, 'queue', [])['reports']) === 3, 'Löschen der Nachricht nimmt die Meldung nicht zurück');
t(rm_enc_report($w($E), $room, $m4)['verified'] === true, 'Gelöschte Nachricht: wer sie noch hat, kann sie bestätigt melden');

// ---------- entferntes Gerät, Zeit, Länge ----------
$m5 = $msg($room, 'vom alten Gerät');
$m6 = $msg($room, str_repeat('a', 4001));
$m7 = $msg($room, 'falsche Uhr');
t(rm_enc_report($w($E), $room, $m6)['verified'] === true && mb_strlen($rows($m6['id'])[0]['plaintext']) === 4001, 'Raum: langer Text mit gültiger Signatur → bestätigt und vollständig');
t(rm_enc_report($w($C), $room, ['text' => str_repeat('b', 5000), 'unverified' => 1] + $m6)['verified'] === false && mb_strlen($rows($m6['id'])[1]['plaintext']) === 4000, 'Raum: langer Text ohne gültige Signatur → nicht bestätigt, auf 4000 gekürzt');
t(err(fn() => rm_enc_report($w($M), $room, ['text' => str_repeat('b', RM_ENC_MAX + 1)] + $m6), 'Signatur'), 'Raum: Text über der Nachrichtengrenze nie bestätigt');
$mu = $msg($room, 'verstellte Uhr', 5 * 86400000);
t(rm_enc_report($w($E), $room, $mu)['verified'] === true, 'Raum: verstellte Uhr der gemeldeten Person verhindert die Bestätigung nicht');
$future = $m7['ts'] + 3 * 86400000;
t(rm_enc_report($w($E), $room, ['ts' => $future, 'unverified' => 1] + $m7)['verified'] === false, 'Raum: Zeit außerhalb → nicht bestätigt');
$db->prepare('DELETE FROM chat_devices WHERE device_id = ?')->execute([$KEYS[$A]['dev']]);
t(err(fn() => rm_enc_report($w($E), $room, $m5), 'Signatur'), 'Raum: entferntes Gerät, alte App → wie bisher abgelehnt');
t(err(fn() => rm_enc_report($w($E), $room, ['ik_sig' => base64_encode($KEYS[$E]['pk']), 'rsig' => base64_encode(sodium_crypto_sign_detached(rm_report_payload($room, 'x', 1, 'x'), $KEYS[$E]['sk']))] + $m5), 'Signatur'), 'Raum: entferntes Gerät, fremder Schlüssel → passt nicht zur Geräte-Kennung');
$mid5 = (string)$db->query('SELECT mid FROM comm_room_enc WHERE id = ' . $m5['id'])->fetchColumn();
$forged = ['text' => 'erfunden', 'ik_sig' => base64_encode($KEYS[$E]['pk']), 'rsig' => base64_encode(sodium_crypto_sign_detached(rm_report_payload($room, $mid5, $m5['ts'], 'erfunden'), $KEYS[$E]['sk'])), 'unverified' => 1] + $m5;
t(rm_enc_report($w($C), $room, $forged)['verified'] === false, 'Raum: mit eigenem Schlüssel erfundene Signatur wird nie bestätigt');
t(rm_enc_report($w($E), $room, ['unverified' => 1] + $m5)['verified'] === false, 'Raum: entferntes Gerät mit Kennzeichen, ohne Schlüssel → nicht bestätigt');
t(rm_enc_report($w($E), $room, ['ik_sig' => base64_encode($KEYS[$A]['pk'])] + $m5)['verified'] === true && count($rows($m5['id'])) === 2, 'Raum: entferntes Gerät, bekannter Schlüssel aus der App → bestätigt');
$db->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen) VALUES (?, ?, 'x', ?, 1, 'x', 'x', ?, ?)")->execute([$KEYS[$A]['dev'], $A, base64_encode($KEYS[$A]['pk']), time(), time()]);

// ---------- Rechte, fremde Zeile ----------
$m8 = $msg($room, 'achte');
t(err(fn() => rm_enc_report($w($X), $room, $bad($m8)), 'Mitglieder') && !$rows($m8['id']), 'Raum: Nichtmitglied kann nicht melden');
t(err(fn() => rm_enc_report($w($C), $other, $bad($m8)), 'nicht gefunden'), 'Raum: Zeile eines anderen Kanals abgelehnt');
t(err(fn() => rm_enc_report($w($C), $room, ['id' => 999999] + $bad($m8)), 'nicht gefunden'), 'Raum: erfundene Zeile abgelehnt');
t(err(fn() => rm_enc_report($w($A), $room, $bad($m8)), 'Eigene'), 'Raum: eigene Nachricht nicht meldbar');
$db->prepare('UPDATE comm_room_enc SET created = ? WHERE id = ?')->execute([time() - 3600, $m8['id']]);
t(err(fn() => rm_enc_report($w($C), $room, $bad($m8)), 'nicht gefunden'), 'Raum: Nachricht von vor dem Beitritt nicht unbestätigt meldbar');

// ---------- entfernte oder gesperrte meldende Person ----------
$m10 = $msg($room, 'vor dem Entfernen'); $m11 = $msg($room, 'zweite davor');
$sdb->prepare('UPDATE cs_members SET status = ? WHERE space_id = ? AND user_id = ?')->execute(['left', $sid, $UID[$E]]);
t(err(fn() => rm_enc_report($w($E), $room, $bad($m10)), 'Mitglieder') && !$rows($m10['id']), 'Entferntes Mitglied: nicht bestätigt geht nicht');
t(rm_enc_report($w($E), $room, $m10)['verified'] === true, 'Entferntes Mitglied: mit gültiger Signatur geht es weiter');
$sdb->prepare('UPDATE cs_members SET status = ? WHERE space_id = ? AND user_id = ?')->execute(['active', $sid, $UID[$E]]);
rm_mod($w($A), $room, 'ban', ['vrc_id' => $E]);
t(err(fn() => rm_enc_report($w($E), $room, $bad($m11)), 'gesperrt') && rm_enc_report($w($E), $room, $m11)['verified'] === true, 'Gesperrtes Mitglied: ebenso nur mit gültiger Signatur');
rm_mod($w($A), $room, 'unban', ['vrc_id' => $E]);
t(str_contains(rm_enc_report($w($E), $room, $msg($room, 'Team'))['msg'], ER_MSG_STAFF), 'Antwort sagt, dass die gemeldete Person selbst zum Team gehört');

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
$mod = ['vrc_id' => $X, '_mod' => true, '_nsfw' => true];
$fake = fn(array $p) => ['plain' => base64_encode("\x89PNG\r\n\x1a\nerfunden"), 'unverified' => 1] + $p;
$areps = fn(int $photo) => $db->query('SELECT * FROM album_reports WHERE photo_id = ' . $photo . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$p1 = $photo($alb);
t(err(fn() => al_report($w($C), $alb, ['unverified' => 0] + $fake($p1)), 'Signatur') && err(fn() => al_report($w($C), $alb, ['ts' => $p1['ts'] + 3 * 86400000] + $p1), 'Zeitstempel') && !$areps($p1['photo']), 'Album: ohne Kennzeichen abgelehnt wie bisher');
$p9 = $photo($alb2);
t(err(fn() => al_report($w($X), $alb, $fake($p1)), 'Mitglieder') && err(fn() => al_report($w($C), $alb, $fake($p9)), 'nicht gefunden'), 'Album: Nichtmitglied und fremdes Bild abgelehnt');
t(err(fn() => al_report($w($C), $alb, ['plain' => ''] + $p1), 'Bild fehlt') && err(fn() => al_report($w($C), $alb, ['plain' => base64_encode(random_bytes(al_set('album_max_mb') * 1048576 + 1))] + $p1), 'Bild fehlt'), 'Album: ohne bzw. mit zu großem Bild abgelehnt');
$db->exec("UPDATE comm_room_enc_reports SET created = created - 90000 WHERE reporter = '$C' AND unverified = 1 AND enc_id <> {$m3['id']}");
// C hat heute schon eine nicht bestätigte Raum-Meldung (m3) – Grenze gilt für Räume und Alben zusammen
$mine = fn() => (int)$db->query("SELECT COUNT(*) FROM comm_room_enc_reports WHERE unverified = 1 AND reporter = '$C' AND created > " . (time() - 86400))->fetchColumn() + (int)$db->query("SELECT COUNT(*) FROM album_reports WHERE unverified = 1 AND reporter = '$C' AND created > " . (time() - 86400))->fetchColumn();
$r = al_report($w($C), $alb, $fake($p1));
$row = $areps($p1['photo'])[0];
t($r['verified'] === false && $r['unverified'] === true && (int)$row['unverified'] === 1 && $row['author'] === $A, 'Album: mit Kennzeichen angenommen, als nicht bestätigt gespeichert');
t(!is_file(al_file((int)$row['id'], 'r')) && $row['sha'] === '' && $row['mime'] === '' && (int)$row['size'] === 0 && err(fn() => al_report_image($mod, (int)$row['id']), 'kein Bild'), 'Album: vorgelegtes Bild einer nicht bestätigten Meldung wird nie gespeichert');
t(al_report($w($C), $alb, $fake($p1))['msg'] === 'Schon gemeldet.' && count($areps($p1['photo'])) === 1, 'Album: dasselbe Bild nicht doppelt');
t(al_photo_row($alb, $p1['photo'])['status'] === 'active', 'Album: keine automatische Folge für das Bild');
$p2 = $photo($alb); al_report($w($C), $alb, $p2);
$items = al_reports($mod, $alb)['items'];
t($items[0]['photo'] === $p2['photo'] && $items[0]['verified'] === true && $items[0]['notice'] === '' && end($items)['unverified'] === true && str_starts_with(end($items)['reason'], ER_NOTICE) && $items[0]['image'] === true && end($items)['image'] === false, 'Album-Moderation: bestätigte zuerst, nicht bestätigte mit Hinweis');
$r = al_report($w($C), $alb, $p1);
$row = $areps($p1['photo'])[0];
t($r['verified'] === true && count($areps($p1['photo'])) === 1 && (int)$row['unverified'] === 0 && $row['sha'] === hash('sha256', $plain) && al_report_image($mod, (int)$row['id'])[1] === $plain, 'Album: später bestätigt → Meldung mit geprüftem Bild');
$p3 = $photo($alb);
t(al_report($w($E), $alb, ['unverified' => 1] + $p3)['verified'] === true, 'Album: Signatur stimmt → bestätigt trotz Kennzeichen');
$p4 = $photo($alb);
$db->prepare('DELETE FROM chat_devices WHERE device_id = ?')->execute([$KEYS[$A]['dev']]);
t(err(fn() => al_report($w($E), $alb, $p4), 'Signatur'), 'Album: entferntes Gerät, alte App → abgelehnt');
t(al_report($w($E), $alb, ['ik_sig' => base64_encode($KEYS[$A]['pk'])] + $p4)['verified'] === true, 'Album: entferntes Gerät, bekannter Schlüssel aus der App → bestätigt');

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

// ---------- die gemeldete Person räumt nichts weg ----------
$q1 = $photo($alb); $q2 = $photo($alb); $q3 = $photo($alb);
$st = fn(array $q) => $areps($q['photo'])[0];
al_report($w($E), $alb, $q1);
al_photo_delete($w($A), $alb, $q1['photo']);
$it = array_values(array_filter(al_reports($mod, 0)['items'], fn($x) => $x['photo'] === $q1['photo']))[0];
t($st($q1)['status'] === 'open' && $it['gone'] === true && al_report_image($mod, $it['id'])[1] === $plain, 'Album: löscht die gemeldete Person das Bild, bleibt die Meldung samt geprüftem Bild offen');
al_photo_delete($w($A), $alb, $q2['photo']);
t(err(fn() => al_report($w($E), $alb, $fake($q2)), 'nicht gefunden') && al_report($w($E), $alb, $q2)['verified'] === true, 'Album: schon gelöschtes Bild nur mit gültiger Signatur meldbar');
al_remove($w($A), $alb, $E);
t(err(fn() => al_report($w($E), $alb, $fake($q3)), 'Mitglieder') && al_report($w($E), $alb, $q3)['verified'] === true, 'Album: entferntes Mitglied kann mit gültiger Signatur melden');
al_delete($w($A), $alb);
$left = array_column(al_reports($mod, 0)['items'], 'photo');
t($st($q3)['status'] === 'open' && in_array($q3['photo'], $left, true) && al_report_image($mod, (int)$st($q3)['id'])[1] === $plain && err(fn() => al_report_row($w($A), (int)$st($q3)['id']), 'nicht gefunden'), 'Album: löscht die gemeldete Person das ganze Album, bleibt die Meldung für die Moderation');
t(al_report_resolve($mod, (int)$st($q3)['id'], 'delete')['ok'] && $st($q3)['status'] === 'done' && !is_file(al_file((int)$st($q3)['id'], 'r')), 'Album: Moderation erledigt sie auch ohne Album');

// ---------- Fristen ----------
$db->prepare('UPDATE album_reports SET created = ? WHERE photo_id = ?')->execute([time() - ER_OPEN_DAYS * 86400 - 60, $q1['photo']]);
al_cleanup();
t($st($q1)['status'] === 'done' && (int)$st($q1)['size'] === 0 && !is_file(al_file((int)$st($q1)['id'], 'r')) && $st($q2)['status'] === 'open', 'Frist: offene Meldung zu einem gelöschten Bild endet nach ' . ER_OPEN_DAYS . ' Tagen, jüngere bleiben');
$m12 = $msg($room, 'zwölf'); $m13 = $msg($room, 'dreizehn'); $m14 = $msg($room, 'vierzehn');
rm_enc_report($w($C), $room, $m12); rm_enc_report($w($C), $room, $m13); $db->exec("DELETE FROM comm_room_enc_reports WHERE unverified = 1 AND reporter = '$C'"); $db->exec("DELETE FROM album_reports WHERE unverified = 1 AND reporter = '$C'"); rm_enc_report($w($C), $room, $bad($m14));
rm_mod($w($M), $room, 'report_done', ['report' => (int)$rows($m12['id'])[0]['id']]);
er_cleanup(time() + (ER_DONE_DAYS - 1) * 86400);
t($rows($m12['id'])[0]['plaintext'] === 'zwölf', 'Frist: erledigte Raum-Meldung behält den Text ' . ER_DONE_DAYS . ' Tage');
er_cleanup(time() + (ER_DONE_DAYS + 1) * 86400);
t($rows($m12['id'])[0]['plaintext'] === '' && $rows($m12['id'])[0]['reason'] === '' && $rows($m13['id'])[0]['plaintext'] === 'dreizehn', 'Frist: danach leer, offene bestätigte bleiben');
er_cleanup(time() + (ER_OPEN_DAYS + 1) * 86400);
t($rows($m14['id'])[0]['status'] === 'done' && $rows($m13['id'])[0]['status'] === 'open', 'Frist: offene nicht bestätigte endet nach ' . ER_OPEN_DAYS . ' Tagen, bestätigte nie von selbst');

// ---------- Export ----------
$xr = rm_export_vrc($C)['encrypted_reports']; $xa = al_export_vrc($C)['reports'];
t(count($xr) >= 3 && count(array_filter($xr, fn($x) => !$x['verified'])) >= 1 && $xa && isset($xa[0]['verified'], $xa[0]['album']) && !rm_export_vrc($X)['encrypted_reports'] && !str_contains(json_encode(rm_export_vrc($A)), 'dreizehn'), 'Export: eigene Meldungen mit Kennzeichen; gemeldete Personen erfahren nichts');

echo "\n" . ($n - $fails) . "/$n ok" . ($fails ? " – $fails FEHLER" : '') . "\n";
exit($fails ? 1 : 0);
