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
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();   // CLI: Sitzung vor jeder Ausgabe (Admin-Tab)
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
$ren = fn(string $x, string $y) => $nc->mysql ? $nc->rawExec('RENAME TABLE `' . $nc->prefix . $x . '` TO `' . $nc->prefix . $y . '`') : $nc->exec('ALTER TABLE ' . $x . ' RENAME TO ' . $y);   // MySQL: Präfix nx_
$ren('accounts', 'accounts_x');
$code = 0; try { nx_auth($tokNew); } catch (NxLinkError $e) { $code = $e->status; } catch (Throwable $e) { $code = -1; }
$ren('accounts_x', 'accounts');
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
t(is_string($lg) && strpos($lg, $uA) !== false && strpos($lg, gid_pub_of((int)$U['a'])) !== false && strpos($lg, 'gn_' . $U['a'] . ' ') === false, 'Protokoll nennt Eingabe und aufgelöste Person (öffentliche Kennung, nie die Konto-Nummer)');
nc_mod($M, 'unban', ['vrc_id' => '@' . $uA]);
t((int)nc_sanction('gn_' . $U['a'])['banned'] === 0, '@name hebt die Sperre auf');
$ownName = (string)$db->query('SELECT username FROM users WHERE id = ' . (int)$ownerId)->fetchColumn();
t(err(fn() => nc_mod($M, 'ban', ['vrc_id' => '@' . $ownName]), 'Besitzerin'), 'Besitzerin per Name → abgelehnt');
$Mself = ['vrc_id' => 'gn_' . $U['b'], '_mod' => true, '_nsfw' => false];
t(err(fn() => nc_mod($Mself, 'ban', ['vrc_id' => '@fxb' . $tag]), 'selbst'), 'sich selbst per Name → abgelehnt');
t(err(fn() => nc_mod($M, 'ban', ['vrc_id' => '@nichtda' . $tag]), 'nichts gesperrt'), 'unbekannter Name → nichts gesperrt');
// Beitrag ohne Eingabe: Autor (Kennung) wird gesperrt, nie als Name gedeutet
$pp = nc_create(['vrc_id' => $V['solo'], '_mod' => false, '_nsfw' => false], ['text' => 'Hallo fx'])['post'];
nc_mod($M, 'ban', ['id' => $pp['id'], 'note' => 'Autor']);
t((int)nc_sanction($V['solo'])['banned'] === 1, 'ohne Eingabe: Autor des Beitrags gesperrt');
nc_mod($M, 'unban', ['vrc_id' => $V['solo']]);

// ---------- 3b. Name ↔ Kennung: nie die falsche Person (Review 2026-12-19) ----------
// Benutzername sieht aus wie eine alte 10-stellige VRChat-ID → ohne „@“ Fehler (nicht raten), mit „@“ das Konto
$legacy = substr('q' . $tag . 'zzzzzzzzz', 0, 10);
$uL = auth_create($legacy, $PW, $rUse, 'Legacy-Name');
t(err(fn() => nc_resolve_target($legacy), 'zugleich'), 'Name in Kennungs-Form ohne @ → Fehler statt fremder VRChat-ID');
t(nc_resolve_target('@' . $legacy)[0] === 'gn_' . $uL, '„@name“ ist immer ein Name');
// Benutzername „gn_<fremde Nummer>“
$uG = auth_create('gn_' . $U['c'], $PW, $rUse, 'Täuschung');
t(err(fn() => nc_resolve_target('gn_' . $U['c']), 'zugleich') && nc_resolve_target('@gn_' . $U['c'])[0] === 'gn_' . $uG, '„gn_N“ als Name eines anderen Kontos → Kennung abgelehnt, @ trifft das Namens-Konto');
t(nc_resolve_target('gn_' . $U['a']) === ['gn_' . $U['a'], ''], 'gn_-Kennung ohne gleichnamiges Konto bleibt Kennung');
// Unicode/Groß-Klein: „Ärger…“ und „ärger…“ (SQLite trennt Umlaute) → nicht eindeutig; „ü“ ≠ „u“ (MySQL-Kollation)
$u1 = auth_create('Ärger' . $tag, $PW, $rUse, 'U1'); $u2 = 0; try { $u2 = auth_create('ärger' . $tag, $PW, $rUse, 'U2'); } catch (Throwable $e) { /* MySQL: eindeutiger Index */ }
t($u2 ? err(fn() => nc_resolve_target('@ÄRGER' . $tag), 'nicht eindeutig') : nc_resolve_target('@ÄRGER' . $tag)[0] === 'gn_' . $u1, 'Umlaut-Groß/Klein: zwei Konten → nicht eindeutig, eines → genau dieses');
$um = auth_create('müller' . $tag, $PW, $rUse, 'Mü');
t(err(fn() => nc_resolve_target('@muller' . $tag), 'nicht gefunden') && nc_resolve_target('@MÜLLER' . $tag)[0] === 'gn_' . $um, '„u“ trifft nie „ü“ (keine Akzent-Gleichheit)');
// Umbenennung: aufgelöst wird zum Zeitpunkt; Sperre hängt an gn_<Konto>, nicht am Namen
nc_mod($M, 'ban', ['vrc_id' => '@müller' . $tag]);
$db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['neu' . $tag, $um]);
t((int)nc_sanction('gn_' . $um)['banned'] === 1 && err(fn() => nc_resolve_target('@müller' . $tag), 'nicht gefunden'), 'Umbenennung: Sperre bleibt an der Person, alter Name trifft niemanden');
nc_mod($M, 'unban', ['vrc_id' => 'gn_' . $um]);
// gelöschtes Konto: Name trifft niemanden mehr
$ux = auth_create('weg' . $tag, $PW, $rUse, 'Weg'); $db->prepare('DELETE FROM users WHERE id = ?')->execute([$ux]);
t(err(fn() => nc_resolve_target('@weg' . $tag), 'nicht gefunden'), 'gelöschtes Konto: Name nicht gefunden');
// Dienst-/Bot-Konto nie per Name
$us = auth_create('bot' . $tag, $PW, $rUse, 'Bot');
if (in_array('service_account', db_columns($db, 'users'), true)) { $db->prepare('UPDATE users SET service_account = 1 WHERE id = ?')->execute([$us]); t(err(fn() => nc_resolve_target('@bot' . $tag), 'Dienst'), 'Dienst-/Bot-Konto: per Name abgelehnt'); }
set_setting('nexus_service_uid', (string)$U['dup1']);
t(err(fn() => nc_resolve_target('@fxdup1' . $tag), 'Dienst'), 'VRChat-Dienstkonto der 18+-Prüfung: per Name abgelehnt');
set_setting('nexus_service_uid', '0');

// ---------- 3c. Raum-Sperre per Name (rm_mod) ----------
rm_seed();
$Lr = rm_list($M); $Rm = []; foreach ($Lr['servers'][0]['channels'] as $ch) $Rm[$ch['slug']] = $ch['id'];
rm_mod($M, $Rm['hilfe'], 'ban', ['vrc_id' => '@' . $uA, 'note' => 'Raumtest']);
t((int)rm_sanction(0, 'gn_' . $U['a'])['banned'] === 1 && (int)rm_sanction(0, $V['new'])['banned'] === 1, 'Raum-Sperre per @name: gn_<Konto> und verbundene VRChat-ID gesperrt');
$au = rm_db()->query("SELECT target, detail FROM comm_audit WHERE server_id = 0 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t(is_array($au) && $au['target'] === 'gn_' . $U['a'] && strpos((string)$au['detail'], $uA) !== false, 'Raum-Protokoll: Ziel gn_<Konto>, Eingabe + Name im Detail');
rm_mod($M, $Rm['hilfe'], 'unban', ['vrc_id' => '@' . $uA]);
t((int)rm_sanction(0, $V['new'])['banned'] === 0, 'Raum-Sperre per @name aufgehoben');
t(err(fn() => rm_mod($M, $Rm['hilfe'], 'ban', ['vrc_id' => '@' . $ownName]), 'Besitzerin'), 'Raum: Besitzerin per Name → abgelehnt');
t(err(fn() => rm_mod($Mself, $Rm['hilfe'], 'ban', ['vrc_id' => '@fxb' . $tag])), 'Raum: sich selbst per Name → abgelehnt');
t(err(fn() => rm_mod($M, $Rm['hilfe'], 'ban', ['vrc_id' => '@nichtda' . $tag]), 'nichts gesperrt'), 'Raum: unbekannter Name → nichts gesperrt');

// ---------- 3d. Admin-Tab Nexus-Sperre per Name ----------
$ownRow = user_load($ownerId);
$_SESSION['auth'] = ['uid' => $ownerId, 'version' => (int)$ownRow['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($ownerId, false)];
t(current_user(true) !== null, 'Admin (Besitzerin) angemeldet');
nx_db()->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$V['new']]);
try { admin_nexus_post('nx_ban', ['vrc_id' => '@' . $uA]); } catch (Throwable $e) { echo "  (admin: " . $e->getMessage() . ")\n"; }
t((int)nx_account($V['new'])['banned'] === 1 && (int)nx_account($V['old'])['banned'] === 1, 'Admin-Nexus-Sperre per @name trifft alle VRChat-IDs der Person');
admin_nexus_post('nx_unban', ['vrc_id' => $V['old']]);
t((int)nx_account($V['new'])['banned'] === 0 && (int)nx_account($V['old'])['banned'] === 0, 'Entsperren über EINE Kennung hebt die Sperre der ganzen Person auf');
t(err(fn() => admin_nexus_post('nx_ban', ['vrc_id' => '@nichtda' . $tag]), 'nicht gefunden'), 'Admin: unbekannter Name → Fehler');
t(err(fn() => admin_nexus_post('nx_ban', ['vrc_id' => '@fxdup2' . $tag]), 'kein Nexus-Konto'), 'Admin: Person ohne Nexus-Konto → Hinweis, nichts geändert');
t(err(fn() => admin_nexus_post('nx_ban', ['vrc_id' => '@' . $ownName]), 'Besitzerin'), 'Admin: Besitzerin per Name → abgelehnt');
// zweiter Admin (Rolle 1, nicht Besitzerin) darf die Besitzerin nicht, und niemanden mit gleich hoher Rolle
$Vown = $vid('e'); nx_account_ensure($Vown, 'Own', 'test'); vrc_save_account($ownerId, ['id' => $Vown, 'displayName' => 'Own'], ['auth' => 'x']);
$r2 = user_load($root2);
$_SESSION['auth'] = ['uid' => $root2, 'version' => (int)$r2['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($root2, false)];
current_user(true);
t(err(fn() => admin_nexus_post('nx_ban', ['vrc_id' => $Vown]), 'Besitzerin'), 'Admin: VRChat-ID der Besitzerin (über gn_) → abgelehnt');
$Vr2 = $vid('f'); nx_account_ensure($Vr2, 'R2', 'test'); vrc_save_account($root2, ['id' => $Vr2, 'displayName' => 'R2'], ['auth' => 'x']);
t(err(fn() => admin_nexus_post('nx_ban', ['vrc_id' => $Vr2]), 'selbst'), 'Admin: eigene (auch verbundene) Kennung → abgelehnt');

$root3 = auth_create('fxroot3' . $tag, $PW, 1, 'Dritter Admin'); $Vr3 = $vid('9'); nx_account_ensure($Vr3, 'R3', 'test'); vrc_save_account($root3, ['id' => $Vr3, 'displayName' => 'R3'], ['auth' => 'x']);
t(err(fn() => admin_nexus_post('nx_ban', ['vrc_id' => $Vr3]), 'gleich hohe') && (int)nx_account($Vr3)['banned'] === 0, 'Admin: gleich hohe Rolle (über die VRChat-ID) → abgelehnt');
echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
