<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Sperren gelten für alle Kennungen derselben Person (nc_person_ids, nexuscomm.php) – „VRChat trennen“ ist keine Bann-Umgehung.
 * Global (nexus_accounts.banned, comm_sanctions) und je Raum (comm_srv_sanctions), beide Richtungen (VRChat-ID → gn_<Konto> und umgekehrt),
 * Aufheben hebt beides auf, Unbeteiligte bleiben unberührt, Lesefehler → abgelehnt.
 * Nur Attrappen: Wegwerf-Ordner, Test-Konten, erfundene VRChat-IDs – kein Netz.
 *   php tools/tests/ghostid_ban_test.php        (SQLite)      php tools/ci/my.php tools/tests/ghostid_ban_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngidban-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/community_rooms.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (Throwable $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nc = nc_db();
set_setting('discord_nsfw_off', '');
$GLOBALS['__rm_live_log'] = [];
$tag = bin2hex(random_bytes(3));
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, 0, 12);

$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['BanUse' . $tag]); $rUse = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rUse, 'community.use']);
$U = [];
foreach (['gb', 'nb', 'rb', 'sw', 'ok', 'mod', 'rev'] as $k) $U[$k] = auth_create('gb' . $k . $tag, 'Test-Passwort-123!', $rUse, 'Ban ' . ucfirst($k));
$user = fn(string $k) => user_load($U[$k]);
$A = fn(string $k, string $act, array $in = []) => gid_action($user($k), $act, $in);
$gn = fn(string $k) => 'gn_' . $U[$k];
$V = ['gb' => $vid('a'), 'nb' => $vid('b'), 'rb' => $vid('c'), 'sw1' => $vid('d'), 'sw2' => $vid('e'), 'ok' => $vid('f'), 'rev' => $vid('9')];
$link = fn(string $k, string $v) => vrc_save_account($U[$k], ['id' => $v, 'displayName' => 'VR ' . $k], ['auth' => 'x']);
$unlink = fn(string $k) => vrc_disconnect($U[$k], false);
$cnt = function (string $sql, array $p) use ($nc): int { $s = $nc->prepare($sql); $s->execute($p); $c = (int)$s->fetchColumn(); $s->closeCursor(); return $c; };

// Moderation: globale Moderation (nc_mod) – Kennung einer Moderations-Person (kein echtes Konto nötig)
$M = ['vrc_id' => $vid('7'), '_mod' => true, '_nsfw' => false];

// ---------- 1. Globale Community-Sperre (comm_sanctions) an der VRChat-ID → Trennen → gn_ bleibt gesperrt ----------
$link('gb', $V['gb']);
t(gid_who($user('gb'))['vrc_id'] === $V['gb'], 'verbunden: Kennung = VRChat-ID');
nc_mod($M, 'ban', ['vrc_id' => $V['gb'], 'note' => 'Test']);
t(err(fn() => $A('gb', 'post', ['text' => 'hallo']), 'gesperrt'), 'global gesperrt (verbunden): Beitrag → abgelehnt');
$unlink('gb');
$w = gid_who($user('gb'));
t($w['vrc_id'] === $gn('gb') && $w['_linked'] === false, 'nach dem Trennen: Kennung gn_<Konto>');
t((int)nc_sanction($gn('gb'))['banned'] === 1 && err(fn() => $A('gb', 'post', ['text' => 'umgangen?']), 'gesperrt'), 'Sperre der früheren VRChat-ID gilt für gn_<Konto> (keine Bann-Umgehung)');
t((int)$A('gb', 'me')['sanction']['banned'] === 1, '„me“ zeigt die Sperre auch für gn_<Konto>');
// Aufheben über die gn_-Kennung hebt beide auf
nc_mod($M, 'unban', ['vrc_id' => $gn('gb')]);
t((int)nc_sanction($gn('gb'))['banned'] === 0 && (int)nc_sanction($V['gb'])['banned'] === 0, 'Aufheben über gn_<Konto> hebt die Sperre der VRChat-ID mit auf');
t(!err(fn() => $A('gb', 'post', ['text' => 'wieder da'])), 'nach dem Aufheben: wieder schreiben');
// Stummschalten über eine Kennung, Aufheben über die andere
nc_mod($M, 'mute', ['vrc_id' => $gn('gb'), 'hours' => 2]);
t((int)nc_sanction($V['gb'])['mute_until'] > time(), 'umgekehrt: Stummschaltung an gn_<Konto> gilt für die früher verbundene VRChat-ID (App)');
nc_mod($M, 'unban', ['vrc_id' => $V['gb']]);
t((int)nc_sanction($gn('gb'))['mute_until'] === 0, 'Aufheben über die VRChat-ID hebt auch die gn_-Zeile auf');

// ---------- 2. Nexus-Sperre (nexus_accounts.banned) → Trennen → gn_ gesperrt; Aufheben → frei ----------
$link('nb', $V['nb']);
gid_who($user('nb'));
$nc->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$V['nb']]);
t(err(fn() => gid_who($user('nb')), 'gesperrt'), 'Nexus-Sperre (verbunden): gid_who → abgelehnt');
$unlink('nb');
t(err(fn() => gid_who($user('nb')), 'gesperrt') && err(fn() => gid_viewer($user('nb')), 'gesperrt'), 'nach dem Trennen: gn_<Konto> gesperrt (gid_who und gid_viewer)');
t(err(fn() => $A('nb', 'feed'), 'gesperrt'), 'nach dem Trennen: keine Aktion über GhostCommunity');
$nc->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$V['nb']]);
t(gid_who($user('nb'))['vrc_id'] === $gn('nb'), 'Nexus-Sperre aufgehoben → gn_<Konto> wieder frei');
// umgekehrt: gn_-Konto gesperrt, dann VRChat verbinden → VRChat-ID gesperrt (gid_merge) und gn_ bleibt es nach erneutem Trennen
$nc->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$gn('nb')]);
$link('nb', $V['nb']);
t(err(fn() => gid_who($user('nb')), 'gesperrt') && !empty(nx_account($V['nb'])['banned']), 'umgekehrt: gesperrtes gn_-Konto verbindet VRChat → VRChat-ID gesperrt');
$unlink('nb');
t(err(fn() => gid_who($user('nb')), 'gesperrt'), 'und nach erneutem Trennen bleibt gn_<Konto> gesperrt');

// ---------- 3. Raum-Sperre (GhostNode-Server, comm_srv_sanctions) ----------
$nc->prepare('INSERT INTO comm_roles (server_id, name, color, position, perms, everyone, created) VALUES (0, ?, \'\', 60, ?, 0, ?)')->execute(['BanMod' . $tag, rm_bits(['view', 'send', 'react', 'manage_messages', 'timeout', 'ban']), time()]);
$rMod = (int)$nc->lastInsertId();
$nc->prepare('INSERT INTO comm_role_members (server_id, role_id, vrc_id) VALUES (0, ?, ?)')->execute([$rMod, $gn('mod')]);
gid_who($user('mod')); gid_who($user('ok'));
$g0 = array_values(array_filter($A('mod', 'room_list')['servers'], fn($s) => $s['id'] === 0))[0];
$CH = (int)array_values(array_filter($g0['channels'], fn($c) => $c['legacy']))[0]['id'];
$link('rb', $V['rb']);
t(gid_who($user('rb'))['vrc_id'] === $V['rb'] && is_array($A('rb', 'room_feed', ['room' => $CH])['items']), 'Raum: verbunden liest #allgemein');
$A('mod', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => $V['rb']]);
t($cnt('SELECT COUNT(*) FROM comm_srv_sanctions WHERE server_id = 0 AND vrc_id = ?', [$V['rb']]) === 1 && $cnt('SELECT COUNT(*) FROM comm_srv_sanctions WHERE server_id = 0 AND vrc_id = ?', [$gn('rb')]) === 0, 'Raum-Sperre: genau eine Zeile an der Ziel-Kennung');
$unlink('rb');
t(gid_who($user('rb'))['vrc_id'] === $gn('rb') && err(fn() => $A('rb', 'room_feed', ['room' => $CH]), 'gesperrt') && err(fn() => $A('rb', 'room_send', ['room' => $CH, 'text' => 'x'])), 'Raum-Sperre der VRChat-ID gilt nach dem Trennen für gn_<Konto>');
t(err(fn() => $A('mod', 'room_mod', ['room' => $CH, 'do' => 'timeout', 'vrc_id' => $gn('mod')]), 'selbst'), 'Rangfolge/Selbstschutz über alle Kennungen');
$A('mod', 'room_mod', ['room' => $CH, 'do' => 'unban', 'vrc_id' => $gn('rb')]);
t(is_array($A('rb', 'room_feed', ['room' => $CH])['items']) && $cnt('SELECT COUNT(*) FROM comm_srv_sanctions WHERE server_id = 0 AND vrc_id IN (?, ?)', [$gn('rb'), $V['rb']]) === 0, 'Raum: Aufheben über gn_<Konto> hebt beide auf');
// umgekehrt: Auszeit an gn_ → nach dem Verbinden gilt sie für die VRChat-ID (Zusammenführen: Strengeres gewinnt, auch wenn die VRChat-ID schon eine Zeile hat)
$nc->prepare('INSERT INTO comm_srv_sanctions (server_id, vrc_id, mute_until, banned, note, by_id, at) VALUES (0, ?, ?, 0, \'alt\', \'x\', ?)')->execute([$V['rb'], time() + 60, time()]);
$A('mod', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => $gn('rb')]);
$nc->prepare('INSERT INTO comm_srv_sanctions (server_id, vrc_id, mute_until, banned, note, by_id, at) VALUES (0, ?, ?, 0, \'alt\', \'x\', ?)')->execute([$V['rb'], time() + 60, time()]);
$link('rb', $V['rb']);
t(gid_who($user('rb'))['vrc_id'] === $V['rb'] && (int)rm_sanction(0, $V['rb'])['banned'] === 1 && err(fn() => $A('rb', 'room_feed', ['room' => $CH]), 'gesperrt'), 'umgekehrt: Raum-Sperre an gn_<Konto> gilt nach dem Verbinden für die VRChat-ID');
t($cnt('SELECT COUNT(*) FROM comm_srv_sanctions WHERE server_id = 0 AND vrc_id = ? AND banned = 1', [$V['rb']]) === 1, 'Zusammenführen: Sperre des gn_-Kontos fällt nicht weg, wenn die VRChat-ID schon eine Zeile hatte');
$A('mod', 'room_mod', ['room' => $CH, 'do' => 'unban', 'vrc_id' => $V['rb']]);
t(is_array($A('rb', 'room_feed', ['room' => $CH])['items']), 'Raum: Aufheben über die VRChat-ID → wieder frei');

// ---------- 4. VRChat-Konto wechseln, dann trennen (Verbindungs-Geschichte) ----------
$link('sw', $V['sw1']);
gid_who($user('sw'));
nc_mod($M, 'ban', ['vrc_id' => $V['sw1']]);
$link('sw', $V['sw2']);   // Wechsel: vrc_last_ zeigt jetzt auf sw2
t((int)nc_sanction($V['sw2'])['banned'] === 1 && err(fn() => $A('sw', 'post', ['text' => 'umgangen?']), 'gesperrt'), 'Wechsel auf ein anderes VRChat-Konto (verbunden, ohne Trennen): Sperre der ersten ID gilt weiter');
$unlink('sw');
t((int)nc_sanction($gn('sw'))['banned'] === 1, 'Wechsel auf ein anderes VRChat-Konto + Trennen: Sperre der ersten VRChat-ID gilt weiter für gn_<Konto>');
t(in_array($V['sw1'], nc_person_ids($gn('sw')), true) && in_array($V['sw2'], nc_person_ids($gn('sw')), true), 'Verbindungs-Geschichte kennt beide VRChat-IDs');
t((int)nc_sanction($V['sw2'])['banned'] === 1, 'Person = GhostID-Konto: auch die andere VRChat-ID desselben Kontos ist gesperrt');
$p2 = nc_person_ids($V['sw2']); $p3 = nc_person_ids($gn('sw')); $q1 = nc_person_ids($V['sw1']); sort($p2); sort($p3); sort($q1);
t($q1 === $p2 && $p2 === $p3, 'innerhalb eines Kontos: dieselbe Kennungs-Menge von jeder Kennung aus (Aufheben symmetrisch)');
nc_mod($M, 'unban', ['vrc_id' => $V['sw2']]);
t((int)nc_sanction($gn('sw'))['banned'] === 0 && (int)nc_sanction($V['sw1'])['banned'] === 0, 'Aufheben über die zweite VRChat-ID → alle Kennungen frei');
// Nexus-Sperre an der früheren VRChat-ID: „Mit GhostID verbinden“ mit der neuen ID wird abgelehnt
$link('sw', $V['sw2']);
$nc->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$V['sw1']]);
require_once $root . '/inc/modules/oauth.php'; oa_schema();
$app = oa_app_by_client(OA_APPS_CLIENT);
$kraw = 'gno_' . bin2hex(random_bytes(20));
$db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$U['sw'], 'Test', substr($kraw, 0, 10), hash('sha256', $kraw), 'read', time()]);
$kid = (int)$db->lastInsertId();
$db->prepare('INSERT INTO oauth_grants (user_id, app_id, key_id, scopes, created) VALUES (?, ?, ?, ?, ?)')->execute([$U['sw'], (int)$app['id'], $kid, 'read', time()]);
$krow = $db->prepare('SELECT * FROM api_keys WHERE id = ?'); $krow->execute([$kid]); $krow = $krow->fetch(PDO::FETCH_ASSOC); $krow['scopes'] = ['read'];
t(err(fn() => nx_link_gn([$krow, $user('sw')], $V['sw2'], 'Test'), 'gesperrt') && $cnt('SELECT COUNT(*) FROM nexus_devices WHERE gn_uid = ?', [$U['sw']]) === 0, 'Mit GhostID verbinden: Nexus-Sperre der früheren VRChat-ID → abgelehnt, kein Geräte-Token');
t(nc_person_banned($V['sw2']) && err(fn() => gid_who($user('sw')), 'gesperrt'), 'Nexus-Sperre der früheren VRChat-ID gilt für die jetzt verbundene');
$nc->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$V['sw1']]);
$unlink('sw');

// ---------- 5. Unbeteiligte bleiben unberührt ----------
$link('ok', $V['ok']); gid_who($user('ok')); $unlink('ok');
t(nc_person_ids($gn('ok')) === [$gn('ok'), $V['ok']] || (count(nc_person_ids($gn('ok'))) === 2 && in_array($V['ok'], nc_person_ids($gn('ok')), true)), 'eigene Kennungen: nur gn_<Konto> + eigene frühere VRChat-ID');
t(!array_intersect(nc_person_ids($gn('ok')), array_merge(nc_person_ids($gn('gb')), nc_person_ids($gn('rb')), nc_person_ids($gn('sw')))), 'keine Überschneidung mit Kennungen anderer Personen');
t((int)nc_sanction($gn('ok'))['banned'] === 0 && (int)rm_sanction(0, $gn('ok'))['banned'] === 0 && gid_who($user('ok'))['vrc_id'] === $gn('ok'), 'ungesperrtes Konto nach Trennen: frei');
t(is_array($A('ok', 'room_feed', ['room' => $CH])['items']) && !empty($A('ok', 'room_send', ['room' => $CH, 'text' => 'hallo'])), 'Unbeteiligte lesen und schreiben im Raum');
t(nc_person_ids('') === [] && nc_person_ids('gn_0') === ['gn_0'], 'ungültige Kennungen: keine Auflösung');

// ---------- 6. Fail closed: Lesefehler → abgelehnt ----------
// Tabelle kurz umbenennen (roh, mit dem echten Namen inkl. Präfix unter MySQL); der Schema-Merker hält sie für angelegt → Abfrage scheitert
$gm = db_is_mysql() ? (string)$nc->rawQuery("SHOW TABLES LIKE '%gid\\_merges'")->fetchColumn() : 'gid_merges';
$nc->rawExec('ALTER TABLE ' . $gm . ' RENAME TO ' . $gm . '_weg');
t(err(fn() => nc_sanction($gn('ok')), 'nicht prüfen') && err(fn() => gid_who($user('ok')), 'nicht prüfen') && err(fn() => rm_sanction(0, $gn('ok')), 'nicht prüfen'), 'Lesefehler bei der Verbindungs-Geschichte → abgelehnt (fail closed)');
$nc->rawExec('ALTER TABLE ' . $gm . '_weg RENAME TO ' . $gm);
t((int)nc_sanction($gn('ok'))['banned'] === 0, 'danach wieder normal');

// ---------- Quelltext ----------
$rooms = (string)file_get_contents($root . '/inc/modules/rooms.php');
t(!preg_match('~foreach \(\$al as \$x\) \$db->prepare\(\'INSERT INTO comm_srv_sanctions~', $rooms), 'rm_mod schreibt keine Kopien an weitere Kennungen');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
exit($fails ? 1 : 0);
