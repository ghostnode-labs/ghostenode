<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Melden aus 🔒-Kanälen (rooms.php) und Foto-Alben (albums.php): bestätigt / „nicht bestätigt“ (encreport.php) – nur Testkonten, Attrappen.
 *   php tools/tests/enc_report_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/enc_report_test.php     (lokales Test-MySQL/MariaDB)
 * Zweiter Teil: dringende Meldungen (Verdacht auf Minderjährige) an das Team der Webseite.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnencrep-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
require_once __DIR__ . '/_2fa.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/nexuscomm.php';
require_once __DIR__ . '/../../inc/modules/spaces.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
require_once __DIR__ . '/../../inc/modules/albums.php';
require_once __DIR__ . '/../../inc/modules/automod.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/modules/inbox.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/meld18_tab.php';
require_once __DIR__ . '/../../inc/modules/konto_loeschen.php';
require_once __DIR__ . '/../../inc/core/tasks.php';
test_2fa_boot($tmp); ob_start();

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
// der gewählte Grund „minor“ scheitert nie an dieser Grenze (eigene: ER_MINOR_DAY), Räume wie Alben
$pm = $photo($alb); $pn = $photo($alb);
t(al_report($w($C), $alb, ['category' => 'minor'] + $fake($pm))['unverified'] === true && $mine() === ER_UNVERIFIED_DAY + 1, 'Album: Verdacht auf Minderjährige trotz voller Grenze');
$mm = $msg($room, 'Grenze minor');
t(rm_enc_report($w($C), $room, ['category' => 'minor', 'unverified' => 1, 'rsig' => base64_encode(random_bytes(64))] + $mm)['unverified'] === true && er_day_full(er_ids($C)) && !er_day_full(er_ids($C), 'minor'), 'Raum: Verdacht auf Minderjährige trotz voller Grenze, zählt nicht mit');
for ($i = 2; $i < ER_MINOR_DAY; $i++) { $p = $photo($alb); al_report($w($C), $alb, ['category' => 'minor'] + $fake($p)); }
t(er_day_full(er_ids($C), 'minor') && str_contains((string)(function () use ($w, $C, $alb, $fake, $pn) { try { al_report($w($C), $alb, ['category' => 'minor'] + $fake($pn)); return ''; } catch (AlbumError $e) { return $e->getMessage(); } })(), 'Minderjährige'), 'eigene Grenze ' . ER_MINOR_DAY . ' in 24 Stunden');
foreach (['comm_room_enc_reports', 'album_reports'] as $tb) $db->prepare("DELETE FROM $tb WHERE reporter = ? AND category = 'minor'")->execute([$C]);
// 20 andere offene Album-Meldungen halten „minor“ nicht auf (eigener Topf), weitere andere schon
$db->exec("UPDATE album_reports SET created = created - 200000"); $db->exec("UPDATE comm_room_enc_reports SET created = created - 200000");
for ($i = 0; $i < AL_REPORTS_OPEN; $i++) $db->prepare("INSERT INTO album_reports (album_id, photo_id, reporter, author, reason, sha, mime, size, created, status, resolver, unverified, category) VALUES (?, ?, ?, ?, 'Test', '', '', 0, ?, 'open', '', 0, ?)")->execute([$alb, 900000 + $i, $C, $A, time() - 200000, $i % 2 ? '' : 'other']);
$pv = $photo($alb);
t(err(fn() => al_report($w($C), $alb, $fake($pv)), 'Zu viele offene') && al_report($w($C), $alb, ['category' => 'minor'] + $fake($pv))['unverified'] === true, 'Album: 20 offene Meldungen halten den Verdacht auf Minderjährige nicht auf');
$db->exec('DELETE FROM album_reports WHERE photo_id >= 900000 OR photo_id = ' . (int)$pv['id']);
$db->exec("UPDATE album_reports SET created = created + 200000"); $db->exec("UPDATE comm_room_enc_reports SET created = created + 200000");
$db->exec("DELETE FROM comm_team_reports");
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

// =================================================================================================================================
// Dringende Meldungen an das Team der Webseite (category „minor“ bzw. Grund)
// =================================================================================================================================
foreach (['comm_room_enc_reports', 'album_reports'] as $tb) $db->exec('DELETE FROM ' . $tb);
if (db_is_mysql()) { foreach (['gwf_notify', 'inbox_mail'] as $tb) { try { $sdb->exec('DELETE FROM ' . $tb); } catch (Throwable $e) { /* noch nicht da */ } } $db->exec('DELETE FROM comm_team_reports'); }
gwf_schema();
// Übersetzung von VARCHAR(n) mit weiteren Angaben (database.php)
$db->exec("CREATE TABLE IF NOT EXISTS er_vc_test (id INTEGER PRIMARY KEY AUTOINCREMENT, a VARCHAR(40) NOT NULL DEFAULT 'x', b VARCHAR (8) NOT NULL UNIQUE, c varchar(5))");
$db->prepare('INSERT INTO er_vc_test (b, c) VALUES (?, ?)')->execute(['Ü1', str_repeat('z', 20)]);
$v = $db->query('SELECT a, b, c FROM er_vc_test')->fetch(PDO::FETCH_NUM);
t($v === ['x', 'Ü1', str_repeat('z', 20)], 'VARCHAR(n) mit NOT NULL, DEFAULT, UNIQUE (' . $engine . ')');
$db->exec('DROP TABLE er_vc_test');
t(in_array('category', db_columns($db, 'comm_room_enc_reports'), true) && in_array('category', db_columns($db, 'album_reports'), true) && in_array('comm_team_reports', db_tables($db), true), 'Spalte category und Tabelle für das Team (' . $engine . ')');
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('er_team', '0');

// ---------- Konten: 18+-Moderation, ohne Recht, RootAdmin ----------
$PW = 'Test-Passwort-123!'; $tag = bin2hex(random_bytes(3));
if (roles_owner_id() <= 0) auth_create('erown' . $tag, $PW, 1, 'Besitzerin');
$owner = roles_owner_id();
$mkrole = function (array $perms) use ($sdb): int { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['ErR' . bin2hex(random_bytes(4))]); $id = (int)$sdb->lastInsertId();
    foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$RM = $mkrole(['adult.moderate', 'admin.access']); $RN = $mkrole(['admin.access', 'nexus.community']);
$mk = function (string $k, int $r, string $vrc) use ($tag, $PW, $db): int {
    $id = auth_create('erm' . $k . $tag, $PW, $r, ucfirst($k)); test_2fa_account($id);
    vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, '', '', ?)")->execute([$id, $vrc, time()]);
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vrc, ucfirst($k), time(), time(), time(), time() + 86400]);
    $db->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vrc]);
    return $id;
};
$MOD = $mk('mod', $RM, $u('1')); $NO = $mk('no', $RN, $u('2')); $SU = $mk('su', $RN, $u('3'));
file_put_contents(SV_SUPERUSERS_FILE, "# Test\nermsu$tag\n");
$as = function (int $uid): array { unset($_SESSION['auth']); test_2fa_session($uid); current_user(true); return user_load($uid); };
$anon = function (): void { unset($_SESSION['auth']); current_user(true); };
$mails = function (int $uid): int { return count(array_filter(inbox_list($uid, 100), fn($m) => $m['subject'] === GWF_URGENT_SUBJECT)); };
$gap = function () use ($sdb) { $sdb->exec('UPDATE gwf_notify SET at = at - ' . (GWF_URGENT_GAP + 1) . ' WHERE at > 0'); };
$team = fn(string $kind, int $item) => $db->query("SELECT * FROM comm_team_reports WHERE kind = '$kind' AND item = $item ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$logs = fn(string $what) => (int)$sdb->query("SELECT COUNT(*) FROM event_log WHERE action = '18+-Meldung: Raum/Album – $what'")->fetchColumn();
$fails18 = fn(callable $f) => (function () use ($f) { try { $f(); return 0; } catch (GwfError $e) { return $e->getCode() ?: 1; } })();
foreach (['comm_room_enc_reports', 'album_reports'] as $tb) $db->prepare("UPDATE $tb SET created = ? WHERE reporter = ?")->execute([time() - 90000, $C]);
$anon();

// ---------- category ----------
$n1 = $msg($room, 'harmlos');
rm_enc_report($w($C), $room, $n1 + ['category' => 'etwas']);
t($rows($n1['id'])[0]['category'] === '' && !$team('room', $n1['id']) && $mails($MOD) === 0, 'unbekannter Wert wird ignoriert: nicht dringend, kein Hinweis');
$n2 = $msg($room, 'alte App');
rm_enc_report($w($C), $room, $n2);
t($rows($n2['id'])[0]['category'] === '' && !$team('room', $n2['id']), 'ohne Feld (alte App): unverändert');
$n3 = $msg($room, 'dringend eins');
$r = rm_enc_report($w($C), $room, ['category' => 'minor'] + $n3);
$x = $team('room', $n3['id']);
t($r['verified'] === true && $rows($n3['id'])[0]['category'] === 'minor' && count($x) === 1 && $x[0]['content'] === 'dringend eins' && (int)$x[0]['verified'] === 1 && $x[0]['status'] === 'open' && $x[0]['author'] === $A, 'category=minor → eigene offene Meldung für das Team mit Inhalt');
t($mails($MOD) === 1 && $mails($NO) === 0, 'Hinweis nur an die 18+-Moderation');
$body = json_encode(inbox_list($MOD, 10), JSON_UNESCAPED_UNICODE);
t(!str_contains($body, 'dringend eins') && !str_contains($body, 'Beleidigung'), 'Hinweis ohne Inhalt und Grund');
rm_enc_report($w($C), $room, ['category' => 'minor'] + $n3);
t(count($team('room', $n3['id'])) === 1 && $mails($MOD) === 1, 'erneut gemeldet: keine zweite Zeile, kein zweiter Hinweis');
$gap();
rm_enc_report($w($C), $room, ['reason' => 'ist unter 18'] + $n2);
t(count($team('room', $n2['id'])) === 1 && $mails($MOD) === 2, 'Verdacht kommt später dazu (nur im Grund) → nachgereicht, mit Hinweis');

// ---------- nicht bestätigt ----------
$gap();
$n4 = $msg($room, 'echt');
$r = rm_enc_report($w($C), $room, ['category' => 'minor'] + $bad($n4));
$x = $team('room', $n4['id']);
t($r['unverified'] === true && count($x) === 1 && (int)$x[0]['verified'] === 0 && $x[0]['content'] === 'erfundener Text' && $mails($MOD) === 3, 'nicht bestätigt: ebenfalls an das Team, gekennzeichnet, mit Hinweis');
$gap();
rm_enc_report($w($C), $room, $n4);
$x = $team('room', $n4['id']);
t(count($x) === 1 && (int)$x[0]['verified'] === 1 && $x[0]['content'] === 'echt' && $mails($MOD) === 3, 'später bestätigt: Inhalt ersetzt, kein zweiter Hinweis');

// ---------- Berechtigung, Anzeige, Öffnen ----------
$me = $as($MOD);
$st0 = gwf_other_urgent($me);
t($st0['raeume'] === 3 && gwf_open_count($me) >= 3 && gwf_urgent_latest() > 0, 'Zähler und Nachholen zählen offene Meldungen mit');
$h = admin_gwf_html($me);
t(str_contains($h, 'Raum · ') && str_contains($h, '<p>bestätigt</p>') && str_contains($h, 'Inhalt öffnen') && !str_contains($h, 'dringend eins') && !str_contains($h, $C) && !str_contains($h, 'Cleo'), 'Karte: Art, Grund, Kennzeichen; kein Text vor dem Öffnen, nie die meldende Person');
$id3 = (int)$team('room', $n3['id'])[0]['id'];
$lg = $logs('Inhalt geöffnet');
$h = admin_gwf_html($me, $id3);
t(str_contains($h, 'dringend eins') && !str_contains($h, '>echt<') && $logs('Inhalt geöffnet') === $lg + 1 && !str_contains($h, 'download'), 'Öffnen zeigt nur diesen Text, steht im 18+-Protokoll, kein Download');
$no = $as($NO);
t(admin_gwf_html($no, $id3) === '' && er_team_view($no, $id3) === null && $fails18(fn() => er_team_decide($no, $id3, 'done', 'x')) === 403 && gwf_open_count($no) === 0 && str_contains((string)$fails18(fn() => er_team_decide($no, $id3, 'remove')), '403'), 'ohne 18+-Recht: nichts');
$me = $as($MOD); test_2fa_off(); current_user(true);
t(er_team_view(user_load($MOD), $id3) === null, 'ohne 2FA-Anmeldung: nichts');
$me = $as($MOD);
t($fails18(fn() => er_team_decide($me, $id3, 'done', '  ')) === 400 && $team('room', $n3['id'])[0]['status'] === 'open', '„erledigt“ braucht einen Vermerk');

// ---------- unabhängig vom Raum-Team ----------
$anon();
rm_mod($w($M), $room, 'report_done', ['report' => (int)$rows($n3['id'])[0]['id']]);
er_cleanup(time() + (ER_DONE_DAYS + 1) * 86400);
t($rows($n3['id'])[0]['plaintext'] === '' && $team('room', $n3['id'])[0]['status'] === 'open' && $team('room', $n3['id'])[0]['content'] === 'dringend eins', 'Raum-Team erledigt: für das Team der Webseite bleibt sie offen, samt Inhalt');
$me = $as($MOD);
t(er_team_decide($me, $id3, 'done', 'geprüft') !== '' && ($x = $team('room', $n3['id'])[0])['status'] === 'done' && $x['content'] === '' && $x['reason'] === '' && $x['note'] === 'geprüft' && (int)$x['resolver_uid'] === $MOD && $logs('erledigt') === 1, 'erledigt: Vermerk, Inhalt gelöscht, Protokoll');
t($fails18(fn() => er_team_decide($me, $id3, 'done', 'x')) === 404, 'nicht zweimal');
$id4 = (int)$team('room', $n4['id'])[0]['id'];
er_team_decide($me, $id4, 'remove');
t(rm_enc_row($n4['id'])['status'] === 'deleted' && $team('room', $n4['id'])[0]['status'] === 'done' && $team('room', $n4['id'])[0]['content'] === '' && $logs('Beitrag entfernt') === 1 && $rows($n4['id'])[0]['status'] === 'open', '„Beitrag entfernen“: Raum-Nachricht weg, Meldung beim Raum-Team unberührt');

// ---------- eigene Fälle ----------
$own = $msg($room, 'egal');
$put = fn(int $rid, string $author, string $reporter) => er_team_put('room', $rid, ['place' => $room, 'item' => $rid, 'author' => $author, 'reporter' => $reporter, 'reason' => 'minor', 'content' => 'x', 'verified' => true]);
$put(900001, $u('1'), $C); $put(900002, 'gn_' . $MOD, $C); $put(900003, $C, $u('1')); $put(900004, $u('3'), $C);
$idOf = fn(int $item) => (int)$team('room', $item)[0]['id'];
$me = $as($MOD);
$h = admin_gwf_html($me, $idOf(900001));
t(!str_contains($h, 'id="er-' . $idOf(900001) . '"') && !str_contains($h, 'id="er-' . $idOf(900002) . '"') && !str_contains($h, 'id="er-' . $idOf(900003) . '"') && str_contains($h, 'id="er-' . $idOf(900004) . '"'), 'eigene Fälle (alle Kennungen, auch eigene Meldung) sind nicht sichtbar');
t($fails18(fn() => er_team_decide($me, $idOf(900001), 'done', 'x')) === 404 && $fails18(fn() => er_team_decide($me, $idOf(900002), 'remove')) === 404 && $team('room', 900001)[0]['status'] === 'open', '… und nicht entscheidbar');
t(gwf_other_urgent($me)['raeume'] === gwf_other_urgent()['raeume'] - 3, '… und nicht im eigenen Zähler');
$su = $as($SU);
t(gwf_mod_may($su) && er_team_row($su, $idOf(900004)) !== null && er_team_decide($su, $idOf(900004), 'done', 'root') !== '', 'RootAdmin entscheidet auch über sich selbst');
$o = $as($owner);
t(er_team_row($o, $idOf(900001)) !== null, 'Besitzerin sieht alle');
$db->exec("DELETE FROM comm_team_reports WHERE item >= 900000");
// Raum-Team: Besitzerin UND RootAdmin sind ausgenommen (eigene Web-Sitzung), sonst niemand
$anon();
$sv = $msg($room, 'über Anna'); rm_enc_report($w($C), $room, $sv);
$mine = fn() => array_column(rm_mod($w($A), $room, 'queue', ['unverified' => 1])['reports'], 'enc_id');
$seen0 = in_array($sv['id'], array_map('intval', $mine()), true);
$an = (string)$sdb->query('SELECT username FROM users WHERE id = ' . $UID[$A])->fetchColumn();
file_put_contents(SV_SUPERUSERS_FILE, "ermsu$tag\n$an\n");
$seen1 = in_array($sv['id'], array_map('intval', $mine()), true);
$as($UID[$A]);
$seen2 = in_array($sv['id'], array_map('intval', $mine()), true);
t(!$seen0 && !$seen1 && $seen2, 'Raum-Team: RootAdmin in eigener Sitzung ist ausgenommen, ohne Sitzung nicht');
file_put_contents(SV_SUPERUSERS_FILE, "ermsu$tag\n"); $anon();

// ---------- Album ----------
foreach (['comm_room_enc_reports', 'album_reports'] as $tb) $db->prepare("UPDATE $tb SET created = ? WHERE reporter IN (?, ?)")->execute([time() - 90000, $C, $E]);
$gap(); $mailsBefore = $mails($MOD);
$alb3 = (int)al_create($w($A), ['name' => 'Drittes', 'kind' => 'friends', 'members' => [$C, $E]])['id'];
al_accept($w($C), $alb3, true); al_accept($w($E), $alb3, true);
$a1 = $photo($alb3); $a2 = $photo($alb3); $a3 = $photo($alb3); $a4 = $photo($alb3);
al_report($w($C), $alb3, $a1);
t(!$team('album', $a1['photo']), 'Album ohne Verdacht: nicht für das Team');
al_report($w($C), $alb3, ['category' => 'minor'] + $a1);
$x = $team('album', $a1['photo']);
t(count($x) === 1 && (int)$x[0]['size'] === strlen($plain) && file_get_contents(al_file((int)$x[0]['id'], 't')) === $plain && $areps($a1['photo'])[0]['category'] === 'minor' && $mails($MOD) === $mailsBefore + 1, 'Album: Verdacht nachgereicht → Kopie des geprüften Bildes, Hinweis');
al_report($w($C), $alb3, ['category' => 'minor'] + $a2);
al_report($w($E), $alb3, ['category' => 'minor'] + $fake($a3));
$x = $team('album', $a3['photo'])[0];
t((int)$x['verified'] === 0 && (int)$x['size'] === 0 && !is_file(al_file((int)$x['id'], 't')), 'Album nicht bestätigt: kein Bild, nur der Verweis');
$i1 = (int)$team('album', $a1['photo'])[0]['id']; $i2 = (int)$team('album', $a2['photo'])[0]['id']; $i3 = (int)$x['id'];
$me = $as($MOD);
$lg = $logs('Bild angesehen');
$img = gwf_er_image_response($me, $i1);
t($img[0] === 200 && $img[2] === $plain && in_array('Content-Disposition: inline', $img[1], true) && gwf_er_image_response($me, $i1)[0] === 200 && $logs('Bild angesehen') === $lg + 2, 'Bild nur inline, jeder Aufruf im 18+-Protokoll');
t(gwf_er_image_response($me, $i3)[0] === 404 && gwf_er_image_response($as($NO), $i1)[0] === 404 && $logs('Bild angesehen') === $lg + 2, 'ohne Bild bzw. ohne Recht: 404');
$h = admin_gwf_html($as($MOD), $i3);
t(str_contains($h, 'Album · ') && str_contains($h, '</svg> nicht bestätigt</b>') && !str_contains($h, '<p>bestätigt</p><p class="muted small">Kein Bild') && str_contains($h, 'Kein Bild gespeichert'), 'Karte Album: Kennzeichen und Verweis');
// Leitung räumt auf bzw. löscht das Album
$anon();
al_report_resolve($mod, (int)$areps($a2['photo'])[0]['id'], 'delete');
$me = $as($MOD);
t(gwf_er_image_response($me, $i2)[2] === $plain && $team('album', $a2['photo'])[0]['status'] === 'open', 'Leitung löscht Bild und erledigt: die Kopie für das Team bleibt');
$anon();
al_delete($w($A), $alb3);
$me = $as($MOD);
t(al_db()->query('SELECT status FROM album_albums WHERE id = ' . $alb3)->fetchColumn() === 'deleted' && $team('album', $a1['photo'])[0]['status'] === 'open' && gwf_er_image_response($me, $i1)[2] === $plain, 'Album gelöscht: dringende Meldung bleibt samt Bild');
er_team_decide($me, $i1, 'done', 'ok');
t(!is_file(al_file($i1, 't')) && gwf_er_image_response($me, $i1)[0] === 404, 'nach der Entscheidung ist das Bild gelöscht');
$alb4 = (int)al_create($w($A), ['name' => 'Viertes', 'kind' => 'friends', 'members' => [$C]])['id']; al_accept($w($C), $alb4, true);
$anon();
foreach (['comm_room_enc_reports', 'album_reports'] as $tb) $db->prepare("UPDATE $tb SET created = ? WHERE reporter = ?")->execute([time() - 90000, $C]);
$b1 = $photo($alb4); al_report($w($C), $alb4, ['reason' => 'minderjährig'] + $b1);
$j1 = (int)$team('album', $b1['photo'])[0]['id'];
er_team_decide($as($MOD), $j1, 'remove');
t(al_db()->query('SELECT status FROM album_photos WHERE id = ' . $b1['photo'])->fetchColumn() === 'deleted' && $areps($b1['photo'])[0]['status'] === 'done' && !is_file(al_file($j1, 't')), '„Beitrag entfernen“ beim Bild: Bild weg, Meldungen erledigt');

// ---------- gemeldetes Konto in der geöffneten Ansicht ----------
$db->prepare("UPDATE nexus_accounts SET display_name = 'Anna <b>' WHERE vrc_id = ?")->execute([$A]);
$put(910001, $A, $C); $q = $idOf(910001); $aUser = (string)$sdb->query('SELECT username FROM users WHERE id = ' . $UID[$A])->fetchColumn();
$me = $as($MOD);
t(!str_contains(admin_gwf_html($me), 'Anna'), 'gemeldetes Konto: vor dem Öffnen nicht genannt');
$h = admin_gwf_html($me, $q);
t(str_contains($h, 'Gemeldetes Konto: <b data-no-i18n>Anna &lt;b&gt;</b>') && str_contains($h, '@' . $aUser) && str_contains($h, 'tab=nx_accounts') && !str_contains($h, 'tab=users&amp;user=') && !str_contains($h, 'tab=bans') && !str_contains($h, $C) && !str_contains($h, 'Cleo'), '… geöffnet: Name; Verweise nur mit Recht, nie die meldende Person');
$h = admin_gwf_html($as($SU), $q);
t(str_contains($h, 'tab=users&amp;user=' . $UID[$A]) && str_contains($h, 'tab=bans&amp;state=all&amp;q=%23' . $UID[$A]), '… mit den Rechten: Nutzer- und Bannseite');
$put(910002, 'usr_00000000-0000-4000-8000-0000000fffff', $C);
$l = er_team_account(user_load($SU), ['author' => 'usr_00000000-0000-4000-8000-0000000fffff']);
t($l['name'] === 'ohne Namen' && !isset($l['links']['Nutzerkonto']) && er_team_account(user_load($SU), ['author' => ''])['name'] === 'Konto gelöscht', '… ohne GhostID bzw. gelöscht: kein Verweis auf ein Nutzerkonto');

// ---------- viele Meldungen einer Person ----------
$db->exec('DELETE FROM comm_team_reports WHERE item >= 900000');
for ($i = 0; $i < 70; $i++) { $put(920000 + $i, $A, $E); $db->exec('UPDATE comm_team_reports SET created = created - 1000 WHERE item = ' . (920000 + $i)); }
$put(920100, $A, $C); er_team_put('room', 920101, ['place' => $room, 'item' => 920101, 'author' => $A, 'reporter' => $C, 'reason' => 'minor', 'content' => 'y', 'verified' => false]);
$me = $as($MOD);
$pos = array_flip(array_map(fn($r) => (int)$r['item'], er_team_open($me)));
t($pos[920100] < $pos[920101] && $pos[920101] < $pos[920010] && $pos[920009] < $pos[920101] && !isset(er_team_open($me)[0]['content']), 'viele Meldungen einer Person schieben die der anderen nicht nach hinten; bestätigte zuerst');
$h = admin_gwf_html($me, $idOf(920069));
t(substr_count($h, 'id="er-') === GWF_ER_SHOW && str_contains($h, 'id="er-' . $idOf(920069) . '"') && preg_match('/\d+ weitere Meldungen/u', $h) === 1, '… begrenzte Zahl von Karten mit Hinweis, die geöffnete ist dabei');
$db->exec('DELETE FROM comm_team_reports WHERE item >= 900000');

// ---------- schon vorhandene Meldungen übernehmen ----------
$anon();
$ins = fn(int $enc, string $reason, string $status, int $un = 0) => $db->prepare("INSERT INTO comm_room_enc_reports (room_id, enc_id, reporter, author, reason, plaintext, verdict, created, status, resolver, unverified) VALUES (?, ?, ?, ?, ?, 'alter Text', '', ?, ?, '', ?)")->execute([$room, $enc, $C, $A, $reason, time() - 5 * 86400, $status, $un]);
$ins(930001, 'die Person ist minderjährig', 'open'); $ins(930002, 'Beleidigung', 'open'); $ins(930003, 'minderjährig', 'done'); $ins(930004, 'unter 18', 'open', 1);
$db->prepare("INSERT INTO album_reports (album_id, photo_id, reporter, author, reason, mime, size, created, status, resolver) VALUES (1, 930005, ?, ?, 'ein Kind', 'image/png', ?, ?, 'open', '')")->execute([$C, $A, strlen($plain), time() - 5 * 86400]);
$old = (int)$db->lastInsertId(); file_put_contents(al_file($old, 'r'), $plain);
set_setting('er_adopt', '0'); set_setting('er_team', '0'); set_setting('er_used', '0'); $gap(); $mb = $mails($MOD);
task_run('teamhinweis');
t(($x = $team('room', 930001)) && $x[0]['content'] === 'alter Text' && (int)$x[0]['verified'] === 1 && $x[0]['author'] === $A && !$team('room', 930002) && !$team('room', 930003) && (int)$team('room', 930004)[0]['verified'] === 0
    && ($y = $team('album', 930005)) && file_get_contents(al_file((int)$y[0]['id'], 't')) === $plain, 'ältere offene Meldungen mit Verdacht: einmalig übernommen, samt Inhalt und Kennzeichen; andere nicht');
t($mails($MOD) === $mb + 1 && setting('er_adopt') === '1' && setting('er_used') === '1', '… mit einem gemeinsamen Hinweis');
$me = $as($MOD);
er_team_decide($me, $idOf(930001), 'done', 'ok'); $c0 = (int)$db->query('SELECT COUNT(*) FROM comm_team_reports')->fetchColumn();
set_setting('er_adopt', '0'); er_adopt();
t((int)$db->query('SELECT COUNT(*) FROM comm_team_reports')->fetchColumn() === $c0 && $team('room', 930001)[0]['status'] === 'done' && er_adopt() === 0, '… ein zweiter Lauf legt nichts doppelt an und öffnet nichts wieder');

// ---------- Bilddateien: Entfernen, Rechte, Aufräumen, Kontingent ----------
$tid = (int)$team('album', 930005)[0]['id'];
t((fileperms(al_file($tid, 't')) & 0777) === 0600 && (fileperms(dirname(al_file($tid, 't'))) & 0077) === 0, 'Bilddatei nur für die Webseite lesbar');
$db->prepare("UPDATE album_reports SET status = 'done', resolved = ? WHERE id = ?")->execute([time(), $old]);
er_team_decide($me, $tid, 'remove');
t(!is_file(al_file($tid, 't')) && !is_file(al_file($old, 'r')) && (int)$areps(930005)[0]['size'] === 0, '„Beitrag entfernen“ löscht auch Beweisbilder erledigter Meldungen und wenn das Bild selbst schon weg ist');
file_put_contents(al_file(987654, 't'), 'rest'); touch(al_file(987654, 't'), time() - 7200);
file_put_contents(al_file(987655, 't'), 'neu');
task_run('cleanup');
t(!is_file(al_file(987654, 't')) && is_file(al_file(987655, 't')), 'Aufgabe „Aufräumen“ löscht Bilddateien ohne offene Meldung (nicht gerade erst geschriebene)');
@unlink(al_file(987655, 't'));
$anon(); $used = al_used($C);
er_team_put('album', 940001, ['place' => 1, 'item' => 940001, 'author' => $A, 'reporter' => $C, 'reason' => 'minor', 'bin' => $plain, 'mime' => 'image/png', 'verified' => true]);
t(al_used($C) === $used + strlen($plain), 'Kopie ohne offene Quell-Meldung zählt zum Kontingent der meldenden Person');
$db->exec('DELETE FROM comm_team_reports WHERE item >= 900000');
$full = $photo($alb4); $full2 = $photo($alb4);
$db->prepare("INSERT INTO album_photos (album_id, author, device, pid, kid, meta, size, created, status) VALUES (?, ?, '', ?, '', '', ?, ?, 'active')")->execute([$alb4, $C, bin2hex(random_bytes(16)), al_quota($C) - al_used($C), time()]); $fill = (int)$db->lastInsertId();
t(err(fn() => al_report($w($C), $alb4, $full), 'Speicher voll') && al_report($w($C), $alb4, ['category' => 'minor'] + $full2)['verified'] === true, 'voller Speicher: gewöhnliche Meldung mit Bild geht nicht, eine dringende schon');
$db->exec('DELETE FROM album_photos WHERE id = ' . $fill);

// ---------- Raum gelöscht, Konto gelöscht ----------
$anon();
foreach (['comm_room_enc_reports', 'album_reports'] as $tb) $db->prepare("UPDATE $tb SET created = ? WHERE reporter = ?")->execute([time() - 90000, $C]);
$g1 = $msg($room, 'bleibt nach Raumlöschung'); rm_enc_report($w($C), $room, ['category' => 'minor'] + $g1);
$g2 = $msg($room, 'gewöhnlich'); rm_enc_report($w($C), $room, $g2);
$b2 = $photo($alb4); al_report($w($C), $alb4, ['category' => 'minor'] + $b2);
$k = $msg($other, 'anderer Kanal'); rm_enc_report($w($C), $other, ['category' => 'minor'] + $k);
rm_channel_delete($w($A), $other);
t($team('room', $k['id'])[0]['content'] === 'anderer Kanal', 'Kanal geschlossen: bleibt');
rm_space_gone($sid);
t(!$rows($g1['id']) && $team('room', $g1['id'])[0]['status'] === 'open' && $team('room', $g1['id'])[0]['content'] === 'bleibt nach Raumlöschung', 'Community-Raum gelöscht: dringende Meldung samt Text bleibt');
$me = $as($MOD);
$anon();
$x = array_values(array_filter(rm_export_vrc($C)['encrypted_reports'], fn($r) => ($r['message'] ?? 0) === $g1['id']));
t(count($x) === 1 && $x[0]['text'] === 'bleibt nach Raumlöschung' && $x[0]['category'] === 'minor' && $x[0]['verified'] === true && $x[0]['channel'] === $room && !str_contains(json_encode(rm_export_vrc($A)), 'Raumlöschung'), 'Export der meldenden Person enthält die Meldung auch nach Löschung des Raums, der der gemeldeten nicht');
$me = $as($MOD);
t(er_team_decide($me, (int)$team('room', $k['id'])[0]['id'], 'remove') !== '' && str_contains(er_team_decide($me, (int)$team('room', $g1['id'])[0]['id'], 'remove'), 'schon entfernt'), '„Beitrag entfernen“ geht auch, wenn der Raum schon weg ist');
// Konto der beschuldigten Person
$anon();
$db->prepare("INSERT INTO comm_room_enc_reports (room_id, enc_id, reporter, author, reason, plaintext, verdict, created, status, resolver, unverified) VALUES (1, 800001, ?, ?, 'Grund', 'Text', '', ?, 'open', '', 0)")->execute([$C, $A, time()]);
$db->prepare("INSERT INTO album_reports (album_id, photo_id, reporter, author, reason, created, status, resolver) VALUES (1, 800002, ?, ?, 'Grund', ?, 'open', '')")->execute([$C, $A, time()]);
$put(800003, $A, $C);
$i = $idOf(800003);
set_setting('er_team', '1');
al_delete_vrc($A); kl_tabellen('vrchat', ['uid' => $UID[$A], 'cids' => [$A, 'gn_' . $UID[$A]], 'name' => '', 'namen' => [], 'anzeige' => '', 'email' => '', 'email_ok' => false, 'vids' => [$A], 'pub' => '']);
$r1 = $rows(800001)[0]; $r2 = $areps(800002)[0];
t($r1['status'] === 'done' && $r1['reason'] === '' && $r1['plaintext'] === '' && $r1['author'] === '' && $r2['status'] === 'done' && $r2['reason'] === '' && $r2['author'] === '', 'Konto gelöscht: gewöhnliche Meldungen geschlossen, Grund und Text leer');
$x = $team('room', 800003)[0];
t($x['status'] === 'open' && $x['reason'] === 'minor' && $x['content'] === 'x' && $x['author'] === '', 'Konto gelöscht: dringende bleibt bis zur Entscheidung, ohne Kontobezug');

// ---------- Fristen ----------
$b3 = $put(700001, $C, $E); $j = $idOf(700001);
$db->prepare('UPDATE comm_team_reports SET created = ? WHERE id = ?')->execute([time() - ER_OPEN_DAYS * 86400 + 3600, $j]);
er_cleanup();
t($team('room', 700001)[0]['status'] === 'open', 'kurz vor ' . ER_OPEN_DAYS . ' Tagen noch offen');
$db->prepare('UPDATE comm_team_reports SET created = ? WHERE id = ?')->execute([time() - ER_OPEN_DAYS * 86400 - 60, $j]);
$db->prepare('UPDATE comm_team_reports SET created = ? WHERE id = ?')->execute([time() - ER_OPEN_DAYS * 86400 - 60, $i2]);
task_run('cleanup');
$x = $team('room', 700001)[0];
t($x['status'] === 'done' && $x['content'] === '' && $x['reason'] === '' && $x['note'] === 'abgelaufen' && !is_file(al_file($i2, 't')) && $team('album', $a2['photo'])[0]['status'] === 'done', 'nach ' . ER_OPEN_DAYS . ' Tagen geschlossen, Inhalt und Bild gelöscht (Aufgabe „Aufräumen“)');
$db->prepare("UPDATE album_reports SET resolved = ?, reason = 'Grund' WHERE photo_id = 800002")->execute([time() - (AL_EVIDENCE_DAYS + 1) * 86400]);
al_cleanup();
t($areps(800002)[0]['reason'] === '', 'erledigte Album-Meldung: Grund nach ' . AL_EVIDENCE_DAYS . ' Tagen leer');

// ---------- Nachholen ----------
$sdb->exec('DELETE FROM gwf_notify'); $sdb->exec('DELETE FROM inbox_mail'); $anon();
t(gwf_urgent_retry() >= 1 && $mails($MOD) === 1 && gwf_urgent_retry() === 0, 'Aufgabe „teamhinweis“ holt den Hinweis für offene Meldungen nach, nur einmal');

// ---------- Meldungen aus Einzelchats (Art „dm“) ----------
$anon(); $db->exec('DELETE FROM comm_team_reports');
$A = $u('9'); $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'Ziel', ?, ?, '', 0, 0, 0, 0)")->execute([$A, time(), time()]);
$dm = fn(string $reporter, string $author, string $reason, string $text = 'Hallo <script>x</script>') => er_dm_report(['vrc_id' => $reporter], ['uid' => $author, 'reason' => $reason, 'note' => '', 'msgs' => [
    ['at' => 1700000000000, 'from' => 'them', 'text' => $text], ['at' => 1700000001000, 'from' => 'me', 'text' => "nein\nMeldende Person · gefälscht"]]]);
foreach (['comm_room_enc_reports', 'album_reports'] as $tb) $db->prepare("UPDATE $tb SET created = ?")->execute([time() - 90000]);
$gap(); $mb = $mails($MOD);
$dm($C, $A, 'scam'); $o = $db->query("SELECT * FROM comm_team_reports WHERE kind = 'dm'")->fetch(PDO::FETCH_ASSOC);
t($mails($MOD) === $mb && er_team_stat()['latest'] === 0 && er_team_stat()['n'] === 1, 'Einzelchat ohne Verdacht: kein Hinweis, nicht dringend');
$dm($E, $A, 'minor', 'zweite');
t($mails($MOD) === $mb + 1 && er_team_stat()['latest'] > 0, 'Verdacht auf Minderjährige: dringender Hinweis');
t(!str_contains((string)json_encode(inbox_list($MOD, 10), JSON_UNESCAPED_UNICODE), 'zweite'), '… ohne Inhalt');
$me = $as($MOD); $rowsT = er_team_open($me);
t($rowsT[0]['reporter'] === $E && (int)$rowsT[0]['urgent'] === 1 && $rowsT[1]['reporter'] === $C, 'dringende zuerst');
$id = (int)$o['id'];
$h = admin_gwf_html($me);
t(str_contains($h, 'Einzelchat') && str_contains($h, 'nicht bestätigt') && str_contains($h, 'kann gefälscht sein') && !str_contains($h, 'Hallo') && substr_count($h, 'Dringend · Einzelchat') === 1 && !str_contains($h, $C) && !str_contains($h, 'Cleo'), 'Zentrale: „nicht bestätigt“, Inhalt erst beim Öffnen, meldende Person nie');
$h = admin_gwf_html($me, $id);
t(str_contains($h, 'Hallo &lt;script&gt;') && !str_contains($h, '<script>x') && substr_count($h, '>Gemeldetes Konto · ') === 1 && substr_count($h, '>Meldende Person · ') === 1 && !str_contains($h, 'name="do" value="er_remove"><input type="hidden" name="id" value="' . $id . '"'), '… geöffnet: maskiert, je Nachricht von wem; kein „Beitrag entfernen“');
t($fails18(fn() => er_team_decide($me, $id, 'remove')) === 400, '„Beitrag entfernen“ gibt es hier nicht');
t(admin_gwf_html($as($NO), $id) === '' && er_team_view($as($NO), $id) === null, 'ohne 18+-Recht: nichts');
$anon(); $dm($C, $u('1'), 'other');   // über das Konto der Moderation
$own = (int)$db->query("SELECT id FROM comm_team_reports WHERE author = '" . $u('1') . "'")->fetchColumn();
$me = $as($MOD);
t($own > 0 && er_team_row($me, $own) === null && !str_contains(admin_gwf_html($me, $own), 'er-' . $own . '"') && er_team_row($as($SU), $own) !== null, 'niemand bearbeitet Meldungen über sich selbst');
$me = $as($MOD); er_team_decide($me, $id, 'done', 'geprüft');
$x = $db->query('SELECT * FROM comm_team_reports WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
t($x['status'] === 'done' && $x['content'] === '' && $x['reason'] === '', 'Entscheidung: Nachrichten gelöscht');
er_team_cleanup(time() + (ER_DONE_DAYS + 1) * 86400);
t(!$db->query('SELECT 1 FROM comm_team_reports WHERE id = ' . $id)->fetch(), 'erledigte Zeile nach ' . ER_DONE_DAYS . ' Tagen ganz weg');
er_team_cleanup(time() + (ER_OPEN_DAYS + 1) * 86400);
t((int)$db->query("SELECT COUNT(*) FROM comm_team_reports WHERE kind = 'dm' AND (status = 'open' OR content <> '')")->fetchColumn() === 0, 'offene spätestens nach ' . ER_OPEN_DAYS . ' Tagen geschlossen und geleert');
$db->exec('DELETE FROM comm_team_reports'); $anon();

echo "\n" . ($n - $fails) . "/$n ok" . ($fails ? " – $fails FEHLER" : '') . "\n";
exit($fails ? 1 : 0);
