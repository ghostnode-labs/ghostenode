<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Rangordnung der globalen Community-Moderation (Mods sperren keine Mods, Zentrale nur unter dem eigenen Rang),
 * Kick entfernt Rollen unter allen Kennungen, Kontonummern werden nie wiederverwendet (users_id_hwm).
 * Nur Attrappen: Wegwerf-Ordner, Test-Konten, erfundene VRChat-IDs – kein Netz.
 *   php tools/tests/comm_rank_test.php        (SQLite)      php tools/ci/my.php tools/tests/comm_rank_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gncrank-' . bin2hex(random_bytes(4));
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
$db = site_db();
$tag = bin2hex(random_bytes(3));
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, 0, 12);

$role = function (string $name, int $pos, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name, position) VALUES (?, ?)')->execute([$name . $tag, $pos]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse  = $role('RkUse', 1, ['community.use']);
$rMod  = $role('RkMod', 5, ['community.use', 'nexus.community']);
$rLow  = $role('RkLow', 20, ['community.use', 'admin.access', 'nexus.community']);
$rHigh = $role('RkHigh', 40, ['community.use', 'admin.access', 'nexus.community']);
$U = [];
foreach (['plain' => $rUse, 'webmod' => $rMod, 'appmod' => $rUse, 'low' => $rLow, 'high' => $rHigh, 'low2' => $rLow] as $k => $r) $U[$k] = auth_create('rk' . $k . $tag, 'Test-Passwort-123!', $r, 'Rk ' . $k);
$gn = fn(string $k) => 'gn_' . $U[$k];

// App-Mod: kein Webseiten-Recht, aber Mod-Einträge im Protokoll (Schlüssel „mod“ in der App)
nw_log($gn('appmod'), 'Mod: Beitrag ausgeblendet', $gn('plain'), '#1');

$M = ['vrc_id' => $vid('7'), '_mod' => true, '_nsfw' => false];   // globaler Mod über die App (Rang 1)

// ---------- 1. Mods sperren keine Mods ----------
t(!err(fn() => nc_mod($M, 'ban', ['vrc_id' => $gn('plain')])) && (int)nc_sanction($gn('plain'))['banned'] === 1, 'Mod sperrt normales Mitglied');
nc_mod($M, 'unban', ['vrc_id' => $gn('plain')]);
t(err(fn() => nc_mod($M, 'ban', ['vrc_id' => $gn('webmod')]), 'Moderatoren'), 'Mod sperrt keinen Web-Mod (Recht nexus.community)');
t(err(fn() => nc_mod($M, 'mute', ['vrc_id' => $gn('appmod'), 'hours' => 1]), 'Moderatoren'), 'Mod schaltet keinen App-Mod stumm (Mod-Einträge im Protokoll)');
t(err(fn() => nc_mod($M, 'ban', ['vrc_id' => $gn('low')]), 'Moderatoren'), 'Mod sperrt keinen Admin (admin.access)');
t((int)nc_sanction($gn('webmod'))['banned'] === 0 && (int)nc_sanction($gn('appmod'))['mute_until'] === 0, 'abgelehnt → nichts gespeichert');
t(nc_target_is_mod($gn('webmod')) && nc_target_is_mod($gn('appmod')) && !nc_target_is_mod($gn('plain')), 'nc_target_is_mod: Web-Mod, App-Mod ja, Mitglied nein');

// Raum-Team: „Mod: Beitrag gelöscht“ (nc_delete im eigenen Raum) macht niemanden zum globalen Mod
nw_log($vid('9'), 'Mod: Beitrag gelöscht', $vid('8'), '#2');
t(!nc_target_is_mod($vid('9')) && !err(fn() => nc_mod($M, 'mute', ['vrc_id' => $vid('9'), 'hours' => 1])), 'Löschen im eigenen Raum schützt nicht vor globalen Mods');
nc_mod($M, 'unban', ['vrc_id' => $vid('9')]);

// ---------- 2. Zentrale: Rang der Rollen ----------
$Z = fn(string $k) => ['vrc_id' => $gn($k), '_mod' => true, '_nsfw' => true, '_rank' => 2, '_uid' => $U[$k]];
t(!err(fn() => nc_mod($Z('low'), 'ban', ['vrc_id' => $gn('webmod')])) && (int)nc_sanction($gn('webmod'))['banned'] === 1, 'Zentrale (Rang 20) sperrt Web-Mod (Rang 5)');
nc_mod($Z('low'), 'unban', ['vrc_id' => $gn('webmod')]);
t(err(fn() => nc_mod($Z('low'), 'ban', ['vrc_id' => $gn('high')]), 'Rang'), 'Zentrale (Rang 20) sperrt niemanden mit Rang 40');
t(err(fn() => nc_mod($Z('low'), 'ban', ['vrc_id' => $gn('low2')]), 'Rang'), 'Zentrale sperrt niemanden mit gleichem Rang');
t(!err(fn() => nc_mod($Z('high'), 'mute', ['vrc_id' => $gn('low'), 'hours' => 1])), 'Zentrale (Rang 40) schaltet Rang 20 stumm');
nc_mod($Z('high'), 'unban', ['vrc_id' => $gn('low')]);
t(!err(fn() => nc_mod($Z('high'), 'ban', ['vrc_id' => $gn('plain')])), 'Zentrale sperrt normales Mitglied');
nc_mod($Z('high'), 'unban', ['vrc_id' => $gn('plain')]);

// ---------- 3. Kick: Rollen unter allen Kennungen (Quelltext) ----------
$rooms = (string)file_get_contents($root . '/inc/modules/rooms.php');
t((bool)preg_match("~\\\$kal = rm_aliases\\(\\\$t\\).*DELETE FROM comm_role_members WHERE server_id = \\? AND vrc_id IN~s", $rooms), 'Kick löscht Rollen unter allen Kennungen der Person');

// ---------- 4. Kontonummern nie wiederverwenden ----------
$hwm = auth_users_hwm();
t($hwm >= max($U), 'users_id_hwm ≥ höchste angelegte Nummer');
$top = auth_create('rktop' . $tag, 'Test-Passwort-123!', $rUse);
$db->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$top]);
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$top]);   // höchstes Konto gelöscht
if (!db_is_mysql()) { try { $db->rawExec("UPDATE sqlite_sequence SET seq = " . ($top - 1) . " WHERE name = 'users'"); } catch (Throwable $e) { /* ohne Sequenz egal */ } }   // Zähler zurückgesetzt (wie nach Export/Import bzw. altem MySQL-Neustart)
$new = auth_create('rknew' . $tag, 'Test-Passwort-123!', $rUse);
t($new > $top, 'neues Konto bekommt nie die Nummer eines gelöschten (' . $new . ' > ' . $top . ')');
set_setting('users_id_hwm', (string)($new + 50));
$jump = auth_create('rkjump' . $tag, 'Test-Passwort-123!', $rUse);
t($jump === $new + 51 && (int)setting('users_id_hwm') === $jump, 'Lücke über der Hochwassermarke: Nummer = Marke + 1, Marke wandert mit');
t(user_load($jump) !== null && in_array('community.use', roles_user_permissions($jump), true), 'Konto mit ausdrücklicher Nummer ist vollständig (Rolle, Rechte)');

// Marke sinkt nie (gleichzeitige Anlagen: die kleinere Nummer schreibt zuletzt)
$m0 = auth_users_hwm(); auth_users_hwm_raise($m0 - 5);
t(auth_users_hwm() === $m0, 'Hochwassermarke wird nie gesenkt (' . auth_users_hwm() . ' = ' . $m0 . ')');
auth_users_hwm_raise($m0 + 3); t(auth_users_hwm() === $m0 + 3, 'Hochwassermarke steigt');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
exit($fails ? 1 : 0);
