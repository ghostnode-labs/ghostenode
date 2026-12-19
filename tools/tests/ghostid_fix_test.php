<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests (2026-12-19): (1) nx_auth prüft Nexus-Sperren an allen Kennungen der Person (Geräte-Token einer anderen VRChat-ID desselben GhostID-Kontos),
 * fail closed bei Lesefehler; (2) nw_is_owner erkennt die Besitzerin auch über gn_<Konto> (nie RootAdmin/andere Admins);
 * (3) Sperren per Benutzername (@name) über nc_resolve_target / nc_mod / rm_mod / Admin-Nexus-Sperre.
 * Nur Attrappen: Wegwerf-Ordner, Test-Konten, erfundene VRChat-IDs – kein Netz.
 *   php tools/tests/ghostid_fix_test.php        (SQLite)      php tools/ci/my.php tools/tests/ghostid_fix_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngidfix-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/community_rooms.php';
require_once $root . '/inc/admin/nexus_tabs.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (Throwable $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$db = site_db(); $nc = nc_db();
set_setting('discord_nsfw_off', '');
$tag = bin2hex(random_bytes(3));
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, 0, 12);
$PW = 'Test-Passwort-123!';
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['FxUse' . $tag]); $rUse = (int)$db->lastInsertId();
$ownerId = auth_owner_id();
if ($ownerId <= 0) { $ownerId = auth_create('fxown' . $tag, $PW, 1, 'Besitzerin'); }
$GLOBALS['__nw_owner_uid'] = null; unset($GLOBALS['__nw_owner_uid']);
$U = [];
foreach (['a', 'b', 'c', 'dup1', 'dup2'] as $k) $U[$k] = auth_create('fx' . $k . $tag, $PW, $rUse, 'Fx ' . $k);
$root2 = auth_create('fxroot' . $tag, $PW, 1, 'Zweiter Admin');   // Rolle 1, aber NICHT die älteste → nicht die Besitzerin
$V = ['old' => $vid('a'), 'new' => $vid('b'), 'solo' => $vid('c')];

// ---------- 1. nx_auth: Sperre an früherer Kennung ----------
nx_account_ensure($V['old'], 'Alt', 'test'); nx_account_ensure($V['new'], 'Neu', 'test'); nx_account_ensure($V['solo'], 'Solo', 'test');
vrc_save_account($U['a'], ['id' => $V['new'], 'displayName' => 'Neu'], ['auth' => 'x']);
nx_db()->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen, gn_uid) VALUES (?, ?, ?, ?, ?, ?)')->execute([hash('sha256', 'olddev' . $tag), $V['old'], 'alt', time(), time(), (int)$U['a']]);
$tokNew = nx_device_token($V['new'], 'neu', 0); $tokSolo = nx_device_token($V['solo'], 'solo', 0);
$reset = function () { $GLOBALS['__nx_pban'] = []; unset($GLOBALS['__nc_person_cache']); };
$reset();
t(nx_auth($tokNew)['vrc_id'] === $V['new'], 'ungesperrt: Token der neuen ID ok');
nx_db()->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$V['old']]); $reset();
t(err(fn() => nx_auth($tokNew), 'gesperrt'), 'Sperre an früherer ID: Token der neuen ID abgelehnt');
t(nx_auth($tokSolo)['vrc_id'] === $V['solo'], 'unbeteiligte Person bleibt ok');
nx_db()->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$V['old']]); $reset();
t(nx_auth($tokNew)['vrc_id'] === $V['new'], 'Sperre aufgehoben: Token wieder ok');
// Lesefehler → 503 (fail closed): gid_merges-Abfrage scheitert, wenn die Tabelle fehlt
$reset();
$GLOBALS['__nx_pban'] = [];
$nc->exec('ALTER TABLE accounts RENAME TO accounts_x');
$code = 0; try { nx_auth($tokNew); } catch (NxLinkError $e) { $code = $e->status; } catch (Throwable $e) { $code = -1; }
$nc->exec('ALTER TABLE accounts_x RENAME TO accounts');
t($code === 503, 'Lesefehler bei der Sperrenprüfung → 503 (fail closed)');
$reset();

// ---------- 2. nw_is_owner über gn_<Konto> ----------
unset($GLOBALS['__nw_owner_uid']);
t(nw_is_owner('gn_' . $ownerId), 'Besitzerin per gn_<Konto> erkannt');
t(!nw_is_owner('gn_' . $U['a']), 'anderes gn_ nicht');
t(!nw_is_owner('gn_' . $root2), 'zweiter Admin (Rolle 1, nicht die Besitzerin) nicht');
t(!nw_is_owner('gn_0') && !nw_is_owner('gn_01') && !nw_is_owner('GN_' . $ownerId . 'x'), 'ungültige Formen nicht');
t(!nw_is_owner($V['solo']), 'fremde VRChat-ID nicht');

// ---------- 3. Sperren per Benutzername ----------
$M = ['vrc_id' => $vid('7'), '_mod' => true, '_nsfw' => false];
$uA = 'fxa' . $tag;
[$r1, $via] = nc_resolve_target('@' . strtoupper($uA));
t($r1 === 'gn_' . $U['a'] && $via !== '', '@NAME (Groß/Klein egal) → gn_<Konto>, Hinweis gesetzt');
t(nc_resolve_target($uA)[0] === 'gn_' . $U['a'], 'name ohne @ ebenso');
t(nc_resolve_target($V['solo']) === [$V['solo'], ''], 'Kennung bleibt Kennung');
t(err(fn() => nc_resolve_target('@gibtsnicht' . $tag), 'nicht gefunden'), 'unbekannter Name → Fehler');
nc_mod($M, 'ban', ['vrc_id' => '@' . $uA, 'note' => 'Test']);
t((int)nc_sanction('gn_' . $U['a'])['banned'] === 1 && (int)nc_sanction($V['new'])['banned'] === 1, '@name sperrt dieselbe Person wie die Kennung (auch verbundene VRChat-ID)');
$lg = nw_db()->query("SELECT detail FROM warn_log WHERE action = 'Mod: gesperrt' ORDER BY id DESC LIMIT 1")->fetchColumn();
t(is_string($lg) && strpos($lg, $uA) !== false && strpos($lg, 'gn_' . $U['a']) !== false, 'Protokoll nennt Eingabe und aufgelöste Person');
nc_mod($M, 'unban', ['vrc_id' => '@' . $uA]);
t((int)nc_sanction('gn_' . $U['a'])['banned'] === 0, '@name hebt die Sperre auf');
$ownName = (string)$db->query('SELECT username FROM users WHERE id = ' . (int)$ownerId)->fetchColumn();
t(err(fn() => nc_mod($M, 'ban', ['vrc_id' => '@' . $ownName]), 'Besitzerin'), 'Besitzerin per Name → abgelehnt');
$Mself = ['vrc_id' => 'gn_' . $U['b'], '_mod' => true, '_nsfw' => false];
t(err(fn() => nc_mod($Mself, 'ban', ['vrc_id' => '@fxb' . $tag]), 'selbst'), 'sich selbst per Name → abgelehnt');
t(err(fn() => nc_mod($M, 'ban', ['vrc_id' => '@nichtda' . $tag]), 'nichts gesperrt'), 'unbekannter Name → nichts gesperrt');
// Admin-Tab Nexus-Sperre per Name
nx_db()->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$V['new']]);
try { admin_nexus_post('nx_ban', ['vrc_id' => '@' . $uA]); } catch (Throwable $e) { echo "  (admin: " . $e->getMessage() . ")\n"; }
t(nc_person_banned($V['new']) || (int)nx_account($V['new'])['banned'] === 1, 'Admin-Nexus-Sperre per @name trifft die verbundene VRChat-ID');
t(err(fn() => admin_nexus_post('nx_ban', ['vrc_id' => '@nichtda' . $tag]), 'nicht gefunden'), 'Admin: unbekannter Name → Fehler');

echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
