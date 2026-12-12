<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 9.9 Discord ↔ Nexus und „DC × VRChat Sync“ (inc/modules/dcsync.php, botapi-Aktionen dcsync.* / dc_* / svc_world,
 * Warnliste → Protokoll-Bereich „warnliste“, Datenschutz-Center). NUR mit VRChat-Attrappe ($GLOBALS['__vg_transport']) und
 * signierten botapi-Aufrufen wie vom Bot – keine echten Konten, kein Netz.
 *   php tools/tests/dcsync_test.php              (SQLite)
 *   php my.php tools/tests/dcsync_test.php       (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndcs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
const T_SECRET = 'test-secret-0123456789-abcdefghijklmnopq';
putenv('GN_BOT_SSO_SECRET=' . T_SECRET);
putenv('GN_BOT_SSO_URL=https://bot.example');
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/logs.php';
require_once __DIR__ . '/../../inc/modules/botapi.php';
require_once __DIR__ . '/../../inc/modules/dcsync.php';
require_once __DIR__ . '/../../inc/modules/nexuswarn.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
vg_schema(); dcs_schema();
foreach (['dcs_guilds', 'dcs_members', 'dcs_granted', 'dcs_grants', 'dcs_queue', 'dcs_counters', 'dcs_world_tags', 'vrcg_account', 'vrcg_kv', 'vrcg_budget'] as $tb) $db->exec('DELETE FROM ' . $tb);   // gemeinsame MySQL-Testdatenbank
foreach (['botapi_nonces' => '{}', 'discord_nsfw_off' => '', 'maintenance' => '0', 'discord_nexus' => '', 'nexuswarn_min' => '2'] as $k => $v) set_setting($k, $v);
$sfx = bin2hex(random_bytes(3));
$call = function (string $a, array $d = []) { $body = json_encode($d + ['a' => $a, 'ts' => time(), 'n' => bin2hex(random_bytes(16))]); return botapi_handle($body, botapi_sign($body, T_SECRET)); };
$mkrole = function (array $perms) use ($db, $sfx) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['Dcs' . $sfx . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$did = fn() => '9' . str_pad((string)random_int(0, 999999999999999999), 18, '0', STR_PAD_LEFT);
$mk = function (string $k, array $perms, bool $vrc, bool $discord = true) use ($mkrole, $db, $sfx, $did) {
    $id = auth_create($k . $sfx, 'Test-Passwort-123!', $mkrole($perms), ucfirst($k));
    $d = $discord ? $did() : '';
    $db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$d, $id]);
    $vid = '';
    if ($vrc) { $vid = 'usr_' . bin2hex(random_bytes(4)) . '-1111-2222-3333-444444444444'; vrc_save_account($id, ['id' => $vid, 'displayName' => 'Dcs ' . $k], ['auth' => 'test']); }
    return ['id' => $id, 'did' => $d, 'vid' => $vid];
};
$U = ['mod' => $mk('mod', ['vrcgroup.moderate', 'discord.manage'], true), 'plain' => $mk('plain', ['discord.manage'], true), 'out' => $mk('out', [], true),
      'novrc' => $mk('novrc', [], false), 'nodc' => $mk('nodc', [], true, false), 'other' => $mk('other', [], true)];
$GUILD = '1' . str_pad((string)random_int(0, 999999999999999999), 18, '0', STR_PAD_LEFT);
$GID = 'grp_dddddddd-1111-2222-3333-444444444444';
$R_OK = 'grol_00000000-aaaa-bbbb-cccc-000000000001'; $R_MOD = 'grol_00000000-aaaa-bbbb-cccc-000000000002'; $R_18 = 'grol_00000000-aaaa-bbbb-cccc-000000000003'; $R_HAND = 'grol_00000000-aaaa-bbbb-cccc-000000000004';
$DC_A = '2' . str_repeat('1', 17); $DC_MEMBER = '2' . str_repeat('2', 17); $DC_MODSRC = '2' . str_repeat('3', 17);

// ---------------------------------------------------------------- VRChat-Attrappe + Gruppenkonto
$M = ['calls' => [], 'mode' => '', 'members' => [], 'roles' => [
    ['id' => $R_OK, 'name' => 'Event-Team', 'permissions' => ['group-instance-join'], 'isManagementRole' => false, 'order' => 1],
    ['id' => $R_MOD, 'name' => 'Moderator', 'permissions' => ['group-members-remove'], 'isManagementRole' => false, 'order' => 2],
    ['id' => $R_18, 'name' => '18+ Lounge', 'permissions' => [], 'isManagementRole' => false, 'order' => 3],
    ['id' => $R_HAND, 'name' => 'Stammgast', 'permissions' => [], 'isManagementRole' => false, 'order' => 4]]];
$M['members'][$U['mod']['vid']] = ['membershipStatus' => 'member', 'roleIds' => []];
$M['members'][$U['out']['vid']] = ['membershipStatus' => 'member', 'roleIds' => []];
$M['members'][$U['other']['vid']] = ['membershipStatus' => 'member', 'roleIds' => [$R_HAND, $R_OK]];
$GLOBALS['__vg_transport'] = function (array &$cookies, string $method, string $path, array $query, $body, array $headers) use (&$M, $GID) {
    $M['calls'][] = [$method, $path];
    if ($M['mode'] === '429') return [429, ['error' => ['message' => 'slow down']]];
    $g = '/groups/' . $GID;
    if ($method === 'GET' && $path === $g . '/roles') return [200, $M['roles']];
    if ($method === 'GET' && preg_match('#^' . $g . '/members/([^/]+)$#', $path, $m)) return isset($M['members'][$m[1]]) ? [200, $M['members'][$m[1]]] : [404, ['error' => ['message' => 'not found']]];
    if (preg_match('#^' . $g . '/members/([^/]+)/roles/([^/]+)$#', $path, $m)) {
        if (!isset($M['members'][$m[1]])) return [404, null];
        $r = &$M['members'][$m[1]]['roleIds'];
        if ($method === 'PUT') $r = array_values(array_unique(array_merge($r, [$m[2]]))); else $r = array_values(array_diff($r, [$m[2]]));
        return [200, $r];
    }
    return [404, ['error' => ['message' => 'unbekannt']]];
};
$db->prepare("INSERT INTO vrcg_account (id, vrc_id, display_name, cookies, status, connected_at, connected_by, group_json, checked_at) VALUES (1, ?, 'GhostNode-Gruppe', ?, 'ok', ?, 0, ?, ?)")
   ->execute(['usr_aaaaaaaa-1111-2222-3333-444444444444', vg_encrypt(['auth' => 'x']), time(), json_encode(['id' => $GID, 'name' => 'GhostNode Labs', 'perms' => ['group-roles-assign']]), time()]);
$GUILD2 = '1' . str_pad((string)random_int(0, 999999999999999999), 18, '0', STR_PAD_LEFT);   // zweiter erlaubter Server
$EVIL = '1' . str_pad((string)random_int(0, 999999999999999999), 18, '0', STR_PAD_LEFT);     // nicht erlaubter Server
$DCG = [];
$conf = function (array $f) use ($GID, &$DCG) { $c = vg_conf_default(); $c['enabled'] = true; $c['group_id'] = $GID; $c['dc_guilds'] = $DCG; foreach ($f as $k => $v) $c['features'][$k] = $v; set_setting('vrcgruppe_conf', json_encode($c)); };
set_setting('discord_guild', $GUILD);   // Server der Webseite = Standard der Allowlist
$ALL = fn() => array_values(array_filter(array_column($GLOBALS['U'], 'did')));   // „Mitglieder des Servers“, die der Bot mitschickt
$conf(['dcsync' => false]);


t(vg_conf_default()['features']['dcsync'] === false && vg_conf_default()['features']['dcsync_write'] === false && vg_conf_default()['dc_guilds'] === [], 'Standard: Discord-Abgleich und Discord → VRChat aus, Allowlist leer');
[$c0, $r0] = $call('dcsync.state', ['guild' => $GUILD, 'ids' => $ALL()]);
t($c0 === 200 && str_contains((string)($r0['paused'] ?? ''), 'nicht freigegeben'), 'ohne Freigabe der Besitzerin: Stand nur „pausiert“, keine Daten');
$conf(['dcsync' => true]);

// ---------------------------------------------------------------- Allowlist der Besitzerin
t(dcs_allowed_guilds() === [$GUILD], 'Allowlist leer → nur der Server der Webseite');
t(dcs_guilds_parse("$GUILD, $GUILD2\n$GUILD") === [$GUILD, $GUILD2], 'Allowlist-Eingabe: Komma/Zeilen, ohne Doppelte');
t((function () { try { dcs_guilds_parse('abc'); return false; } catch (VgError $e) { return true; } })(), 'ungültige Server-ID abgelehnt');
$src = file_get_contents(__DIR__ . '/../../inc/modules/vrcgruppe.php');
t(str_contains($src, "'dc_guilds'") && preg_match('/function vg_conf_save[^{]*\{\s*vg_need_owner/', $src) === 1, 'Allowlist nur über vg_conf_save (Besitzerin + Passwort/2FA)');
[$c, $r] = $call('dcsync.save', ['uid' => $U['mod']['did'], 'guild' => $EVIL, 'conf' => ['map' => []]]);
t($c === 403 && str_contains($r['error'], 'Liste der Besitzerin'), 'Verknüpfung nur für Server der Allowlist');
[$c, $r] = $call('dc_members', ['guild' => $EVIL, 'ids' => $ALL()]);
t($r['allowed'] === false && $r['members'] === [], 'Supporter-Daten nur für Server der Allowlist');

// ---------------------------------------------------------------- Einrichten (Rechte, Prüfung der Zuordnung)
[$c, $r] = $call('dcsync.get', ['uid' => $U['plain']['did'], 'guild' => $GUILD]);
t($c === 200 && $r['can'] === false && $r['roles'] === [] && $r['allowed'] === true, 'ohne Recht vrcgroup.moderate: Stand ja, Gruppenrollen nein');
[$c, $r] = $call('dcsync.save', ['uid' => $U['plain']['did'], 'guild' => $GUILD, 'conf' => ['map' => []]]);
t($c === 403, 'Einrichten ohne Webseiten-Recht abgelehnt (403)');
[$c, $r] = $call('dcsync.get', ['uid' => $U['mod']['did'], 'guild' => $GUILD]);
t($c === 200 && $r['can'] === true && in_array($R_OK, array_column($r['roles'] ?? [], 'id'), true) && $r['group']['id'] === $GID, 'mit Recht: Gruppenrollen geladen');
$byId = array_column($r['roles'], null, 'id');
t($byId[$R_MOD]['mod'] === true && $byId[$R_OK]['mod'] === false && $byId[$R_18]['adult'] === true, 'Moderationsrechte und 18+-Namen werden erkannt');
[$c, $r] = $call('dcsync.save', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'conf' => ['map' => [['vrc' => $R_MOD, 'dc' => $DC_A, 'dir' => 'd2v']]]]);
t($c === 400 && str_contains($r['error'], 'Moderations'), 'VRChat-Rolle mit Moderationsrechten nie als Ziel (Discord → VRChat)');
[$c, $r] = $call('dcsync.save', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'conf' => ['map' => [['vrc' => $R_MOD, 'dc' => $DC_A, 'dir' => 'both']]]]);
t($c === 400, '… auch nicht bei „beide Richtungen“');
[$c, $r] = $call('dcsync.save', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'conf' => ['map' => [['vrc' => $R_18, 'dc' => $DC_A, 'dir' => 'v2d']]]]);
t($c === 400 && str_contains($r['error'], '18+'), '18+-Rollen nie im Gruppen-Abgleich (auch nicht VRChat → Discord)');
$good = ['member_role' => $DC_MEMBER, 'map' => [['vrc' => $R_OK, 'dc' => $DC_A, 'dir' => 'both'], ['vrc' => $R_MOD, 'dc' => $DC_MODSRC, 'dir' => 'v2d']], 'notify' => true];
[$c, $r] = $call('dcsync.save', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'conf' => $good, 'enabled' => true]);
t($c === 409 && str_contains($r['error'], 'Probelauf'), 'Einschalten ohne Probelauf abgelehnt');
[$c, $r] = $call('dcsync.save', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'conf' => $good, 'enabled' => false]);
t($c === 200 && dcs_link($GUILD)['enabled'] === false && count(dcs_link($GUILD)['conf']['map']) === 2, 'Zuordnung gespeichert (aus); Moderations-Rolle nur VRChat → Discord erlaubt');
[$c, $r] = $call('dcsync.state', ['guild' => $GUILD, 'ids' => $ALL()]);
t(str_contains((string)($r['paused'] ?? ''), 'aus'), 'ausgeschaltet: kein Stand für den laufenden Abgleich');

// ---------------------------------------------------------------- Opt-out, Mitgliedschaft (Cron), Stand
t(str_contains(dcs_prefs_set($U['out']['id'], 'sync', false), 'aus'), 'Mitglied schaltet den Abgleich für sich ab (Datenschutz-Center)');
$writes = 0;
t(str_contains(dcs_run($writes), 'kein Server'), 'Cron ohne eingeschalteten Server: nichts abgefragt');
dcs_refresh_members(20);
$mrows = dcs_member_rows($GID);
t(($mrows[$U['mod']['vid']]['state'] ?? '') === 'member' && ($mrows[$U['plain']['vid']]['state'] ?? '') === 'none', 'Mitgliedschaft je verknüpfter Person geladen (404 = kein Mitglied)');
t(!isset($mrows[$U['out']['vid']]), 'abgeschaltete Person wird bei VRChat gar nicht abgefragt');
[$c, $st] = $call('dcsync.state', ['guild' => $GUILD, 'dry' => true, 'ids' => $ALL()]);
$dids = array_column($st['members'] ?? [], 'd');
t($c === 200 && in_array($U['mod']['did'], $dids, true) && !in_array($U['out']['did'], $dids, true) && !in_array($U['novrc']['did'], $dids, true), 'Stand nur für Verknüpfte mit Discord + VRChat, ohne Abgeschaltete');
[$c, $st2] = $call('dcsync.state', ['guild' => $GUILD, 'dry' => true, 'ids' => [$U['mod']['did']]]);
t(array_column($st2['members'], 'd') === [$U['mod']['did']], 'nur Daten zu den mitgeschickten Server-Mitgliedern');
[$c, $st3] = $call('dcsync.state', ['guild' => $GUILD, 'dry' => true]);
t($st3['members'] === [], 'ohne mitgeschickte IDs: keine Daten');
t(!str_contains(json_encode($st), $U['mod']['vid']) && !str_contains(json_encode($st), 'Dcs mod'), 'Stand enthält keine VRChat-IDs und keine Namen');
$row = array_values(array_filter($st['members'], fn($m) => $m['d'] === $U['other']['did']))[0] ?? [];
t(($row['in'] ?? null) === true && in_array($R_HAND, $row['roles'] ?? [], true), 'Gruppenrollen eines Mitglieds im Stand');

// ---------------------------------------------------------------- Probelauf, Einschalten
$held = [$U['mod']['did'] => [$DC_A], $U['out']['did'] => [$DC_A], $U['other']['did'] => []];
[$c, $r] = $call('dcsync.dry', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'held' => $held]);
t($c === 200 && $r['write'] === false && $r['vrchat'] === [], 'Probelauf ohne Freigabe „Discord → VRChat“: keine VRChat-Änderungen');
$conf(['dcsync' => true, 'dcsync_write' => true]);
[$c, $r] = $call('dcsync.dry', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'held' => $held]);
$plan = $r['vrchat'] ?? [];
t($c === 200 && count($plan) === 1 && $plan[0]['d'] === $U['mod']['did'] && $plan[0]['op'] === 'add' && $plan[0]['role_name'] === 'Event-Team', 'Probelauf zeigt genau die VRChat-Änderung (abgeschaltete Person nie)');
t(!array_filter($plan, fn($p) => $p['d'] === $U['other']['did']), 'von Hand vergebene VRChat-Rolle (nicht vom Abgleich) wird nie entfernt');
[$c, $r] = $call('dcsync.save', ['uid' => $U['plain']['did'], 'guild' => $GUILD, 'enabled' => true]);
t($c === 403, 'Einschalten ohne Webseiten-Recht abgelehnt');
[$c, $r] = $call('dcsync.save', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'enabled' => true]);
t($c === 200 && dcs_link($GUILD)['enabled'] === true, 'nach Probelauf eingeschaltet');
[$c, $r] = $call('dcsync.save', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'refresh_roles' => true]);
t($c === 200 && dcs_link($GUILD)['enabled'] === true, '„Rollen neu laden“ lässt den Schalter unverändert');
$chg = $good; $chg['map'][] = ['vrc' => $R_HAND, 'dc' => '2' . str_repeat('4', 17), 'dir' => 'v2d'];
[$c, $r] = $call('dcsync.save', ['uid' => $U['mod']['did'], 'guild' => $GUILD, 'conf' => $chg, 'enabled' => true]);
t($c === 409, 'geänderte Zuordnung braucht einen neuen Probelauf');

// ---------------------------------------------------------------- Laufender Abgleich: Meldung → Auftrag → Cron
[$c, $r] = $call('dcsync.report', ['guild' => $GUILD, 'held' => $held]);
t($c === 200 && $r['queued'] === 1, 'Meldung des Bots erzeugt einen Auftrag');
[$c, $r] = $call('dcsync.report', ['guild' => $GUILD, 'held' => $held]);
t($r['queued'] === 0, 'kein doppelter Auftrag');
$M['calls'] = [];
$res = vg_task();
$puts = array_filter($M['calls'], fn($x) => $x[0] === 'PUT' && str_ends_with($x[1], '/roles/' . $R_OK));
t(count($puts) === 1 && in_array($R_OK, $M['members'][$U['mod']['vid']]['roleIds'], true), 'Cron vergibt die VRChat-Rolle über das Gruppenkonto (' . $res . ')');
t(isset(dcs_grant_rows($GID)[$U['mod']['vid']][$R_OK][$GUILD]), 'Vermerk „von diesem Server vergeben“');
t(!array_filter($M['calls'], fn($x) => str_contains($x[1], '/members/' . $U['out']['vid'])), 'abgeschaltete Person: keine einzige VRChat-Abfrage');
$ev = (int)$db->query("SELECT COUNT(*) FROM event_log WHERE area = 'discord' AND action LIKE 'Discord × VRChat: VRChat-Rolle vergeben%'")->fetchColumn();
t($ev >= 1, 'jede Änderung im Protokoll');

// zweiter erlaubter Server verlangt dieselbe Rolle → beim Wegfall auf Server 1 bleibt sie
$DCG = [$GUILD, $GUILD2]; $conf(['dcsync' => true, 'dcsync_write' => true]);
$db->prepare('INSERT INTO dcs_guilds (guild_id, group_id, enabled, conf, linked_by, linked_at, updated_by, updated_at) VALUES (?, ?, 1, ?, ?, ?, ?, ?)')
   ->execute([$GUILD2, $GID, json_encode(['member_role' => '', 'map' => [['vrc' => $R_OK, 'dc' => $DC_A, 'dir' => 'd2v']], 'notify' => false]), $U['mod']['id'], time(), $U['mod']['id'], time()]);
[$c, $r] = $call('dcsync.report', ['guild' => $GUILD2, 'held' => [$U['mod']['did'] => [$DC_A]]]);
t($r['queued'] === 0 && isset(dcs_grant_rows($GID)[$U['mod']['vid']][$R_OK][$GUILD2]), 'zweiter Server verlangt die Rolle mit (Vermerk, kein neuer Auftrag)');
[$c, $r] = $call('dcsync.report', ['guild' => $GUILD, 'held' => [$U['mod']['did'] => [], $U['other']['did'] => []]]);
t($r['queued'] === 0 && !isset(dcs_grant_rows($GID)[$U['mod']['vid']][$R_OK][$GUILD]) && in_array($R_OK, $M['members'][$U['mod']['vid']]['roleIds'], true), 'Rolle weg auf Server 1, Server 2 verlangt sie → nur eigener Vermerk gelöst, VRChat-Rolle bleibt');
[$c, $r] = $call('dcsync.report', ['guild' => $GUILD2, 'held' => [$U['mod']['did'] => []]]);
t($r['queued'] === 1, 'verlangt kein Server mehr die Rolle → Auftrag zum Entfernen');
vg_state_set(['run_dcsync' => 0]); $M['calls'] = [];
vg_task();
t(count(array_filter($M['calls'], fn($x) => $x[0] === 'DELETE')) === 1 && !in_array($R_OK, $M['members'][$U['mod']['vid']]['roleIds'], true), 'VRChat-Rolle entfernt');
t(in_array($R_HAND, $M['members'][$U['other']['vid']]['roleIds'], true) && in_array($R_OK, $M['members'][$U['other']['vid']]['roleIds'], true), 'von Hand vergebene Rollen anderer bleiben unberührt');
t(!array_filter($M['calls'], fn($x) => str_contains($x[1], '/bans') || ($x[0] === 'DELETE' && preg_match('#/members/[^/]+$#', $x[1]))), 'nie Kicken oder Bannen');
$db->prepare('DELETE FROM dcs_guilds WHERE guild_id = ?')->execute([$GUILD2]); $DCG = []; $conf(['dcsync' => true, 'dcsync_write' => true]);

// Rolle bekommt nachträglich Moderationsrechte → vor dem Schreiben frisch geladen (Rollen älter als 5 min) → verworfen
[$c, $r] = $call('dcsync.report', ['guild' => $GUILD, 'held' => $held]);
$M['roles'][0]['permissions'][] = 'group-bans-manage';
$GLOBALS['__vg_now'] = time() + 400; vg_state_set(['run_dcsync' => 0]); $M['calls'] = [];
vg_task();
$drop = $db->query("SELECT error FROM dcs_queue WHERE state = 'dropped' ORDER BY id DESC LIMIT 1")->fetchColumn();
t(array_filter($M['calls'], fn($x) => $x[1] === '/groups/' . $GID . '/roles') && !array_filter($M['calls'], fn($x) => $x[0] === 'PUT') && str_contains((string)$drop, 'Moderationsrechte'), 'Schreiblauf lädt die Rollen selbst frisch: Rolle mit Moderationsrechten → nichts vergeben');
$M['roles'][0]['permissions'] = ['group-instance-join']; dcs_roles(true); unset($GLOBALS['__vg_now']);

// Wer eingerichtet hat, verliert das Recht → keine Daten mehr
$db->prepare('UPDATE dcs_guilds SET updated_by = ? WHERE guild_id = ?')->execute([$U['plain']['id'], $GUILD]);
[$c, $r] = $call('dcsync.state', ['guild' => $GUILD, 'ids' => $ALL()]);
t(str_contains((string)($r['paused'] ?? ''), 'nicht mehr moderieren'), 'Recht der einrichtenden Person wird vor jeder Datenlieferung geprüft');
$db->prepare('UPDATE dcs_guilds SET updated_by = ? WHERE guild_id = ?')->execute([$U['mod']['id'], $GUILD]);

// ---------------------------------------------------------------- Not-Aus, Freigabe weg, Abschalten
set_setting('discord_nsfw_off', '1');
[$c, $r] = $call('dcsync.state', ['guild' => $GUILD, 'ids' => $ALL()]);
t(str_contains((string)($r['paused'] ?? ''), 'Not-Aus'), 'Not-Aus der Webseite stoppt den Abgleich (Stand pausiert)');
[$c, $r] = $call('dcsync.report', ['guild' => $GUILD, 'held' => $held]);
t(isset($r['paused']), '… und nimmt keine Meldungen an');
[$c, $r] = $call('dc_members', ['guild' => $GUILD, 'ids' => $ALL()]);
t($r['allowed'] === false, '… und liefert keine Supporter-Daten');
$M['calls'] = []; vg_state_set(['run_dcsync' => 0]);
$res = vg_task();
t(!$M['calls'] && str_contains($res, 'pausiert'), '… und der Cron fragt VRChat nicht ab');
set_setting('discord_nsfw_off', '');
set_setting('maintenance', '1');
t(dcs_pause_reason() !== null, 'Wartungsmodus pausiert den Abgleich');
set_setting('maintenance', '0');
$conf(['dcsync' => true, 'dcsync_write' => false]);
[$c, $r] = $call('dcsync.report', ['guild' => $GUILD, 'held' => $held]);
t($r['queued'] === 0, 'ohne „Discord → VRChat“-Freigabe keine VRChat-Aufträge');
$conf(['dcsync' => true, 'dcsync_write' => true]);
$M['mode'] = '429'; vg_state_set(['run_dcsync' => 0]);
$db->prepare("INSERT INTO dcs_queue (guild_id, group_id, vrc_id, role_id, op, created) VALUES (?, ?, ?, ?, 'add', ?)")->execute([$GUILD, $GID, $U['mod']['vid'], $R_OK, time()]);
vg_task();
t((int)(vg_state()['backoff_until'] ?? 0) > time(), 'VRChat bremst (429) → Rückzug, Auftrag bleibt offen');
$M['mode'] = ''; vg_state_set(['backoff_until' => 0, 'backoff_n' => 0]);
[$c, $r] = $call('dcsync.off', ['guild' => $GUILD, 'by' => 'Test']);
t($c === 200 && dcs_link($GUILD)['enabled'] === false && (int)$db->query("SELECT COUNT(*) FROM dcs_queue WHERE state = 'open'")->fetchColumn() === 0, 'Abschalten geht immer, offene Aufträge verfallen');

// Opt-out vergisst Vermerke; Trennen der VRChat-Verbindung löscht alles zur ID
dcs_grant_set($GID, $U['mod']['vid'], $R_OK, $GUILD);
dcs_prefs_set($U['mod']['id'], 'sync', false);
t(empty(dcs_grant_rows($GID)[$U['mod']['vid']]), 'Abschalten durch das Mitglied: Vermerke vergessen (später wird nie etwas entfernt)');
dcs_prefs_set($U['mod']['id'], 'sync', true);
dcs_grant_set($GID, $U['other']['vid'], $R_OK, $GUILD);
vrc_disconnect($U['other']['id'], false);
t(empty(dcs_grant_rows($GID)[$U['other']['vid']]) && !isset(dcs_member_rows($GID)[$U['other']['vid']]), 'VRChat-Verbindung getrennt → Stand und Vermerke dieser ID gelöscht');
vrc_save_account($U['other']['id'], ['id' => $U['other']['vid'], 'displayName' => 'Dcs other'], ['auth' => 'test']); dcs_cache_reset();

// ---------------------------------------------------------------- Supporter (Opt-in), Online, Warnliste, Welt
[$c, $r] = $call('dc_members', ['guild' => $GUILD, 'ids' => $ALL()]);
$sup = array_column($r['members'], 'sup', 'd');
t($r['allowed'] === true && count($r['members']) === count($ALL()) && !in_array(true, $sup, true), 'Supporter: ohne Einwilligung nie (für jede ID eine bestätigte Antwort)');
$GLOBALS['__dcs_supporter'] = fn(int $uid) => in_array($uid, [$GLOBALS['U']['novrc']['id'], $GLOBALS['U']['plain']['id']], true);   // Ko-fi-Stand nachgebaut
[$c, $r] = $call('dc_members', ['guild' => $GUILD, 'ids' => $ALL()]);
t(array_column($r['members'], 'sup', 'd')[$U['novrc']['did']] === false, 'Supporter ohne Einwilligung „Supporter-Rolle zeigen“ → nie');
dcs_prefs_set($U['novrc']['id'], 'supporter', true);
[$c, $r] = $call('dc_members', ['guild' => $GUILD, 'ids' => $ALL()]);
$sup = array_column($r['members'], 'sup', 'd');
t($sup[$U['novrc']['did']] === true && $sup[$U['plain']['did']] === false, 'Supporter mit Einwilligung (VRChat nicht nötig)');
dcs_prefs_set($U['novrc']['id'], 'sync', false);
[$c, $r] = $call('dc_members', ['guild' => $GUILD, 'ids' => $ALL()]);
t(array_column($r['members'], 'sup', 'd')[$U['novrc']['did']] === false, 'Abgleich abgeschaltet → keine Supporter-Rolle');
dcs_prefs_set($U['novrc']['id'], 'sync', true);
[$c, $r] = $call('dc_online', ['guild' => $GUILD, 'ids' => [$U['plain']['did'], $U['other']['did']]]);
t($c === 200 && $r['online'] === [], 'ohne Freigabe niemand „online“');
vrc_db()->prepare('INSERT INTO client_state (user_id, client_id, updated, state) VALUES (?, 0, ?, ?)')->execute([$U['plain']['id'], time(), json_encode(['running' => true])]);
vrc_db()->prepare('INSERT INTO client_state (user_id, client_id, updated, state) VALUES (?, 0, ?, ?)')->execute([$U['other']['id'], time(), json_encode(['running' => true])]);
dcs_prefs_set($U['plain']['id'], 'online', true);
dcs_prefs_set($U['plain']['id'], 'sync', false);
[$c, $r] = $call('dc_online', ['guild' => $GUILD, 'ids' => [$U['plain']['did'], $U['other']['did']]]);
t($r['online'] === [$U['plain']['did']], 'nur mit Freigabe und laufender App: online (unabhängig vom Rollen-Abgleich)');
dcs_prefs_set($U['plain']['id'], 'sync', true);
t(!str_contains(json_encode($r), 'wrld_'), 'nur ja/nein – nie Welt oder Instanz');
$nw = nw_db();
$nw->prepare("INSERT INTO warn_reports (target, target_name, reporter, reporter_name, reason, note, evidence, created, updated, expires) VALUES (?, ?, ?, '', 'troll', '', 'log', ?, ?, ?)")->execute([$U['other']['vid'], '[Klick](https://evil.example) **Troll**', 'usr_eeeeeeee-0000-0000-0000-000000000001', time(), time(), time() + 86400]);
[$c, $r] = $call('dc_warn', ['guild' => $GUILD, 'ids' => [$U['other']['did']]]);
t($r['hits'] === [], 'Warnliste: unter der Sichtbarkeits-Grenze kein Treffer');
nw_report(['uid' => 'usr_eeeeeeee-0000-0000-0000-000000000002', 'admin' => false], ['target' => $U['other']['vid'], 'reason' => 'troll', 'evidence' => 'Spiel-Log Zeile 12', 'name' => '[Klick](https://evil.example) **Troll**']);
[$c, $r] = $call('dc_warn', ['guild' => $GUILD, 'ids' => [$U['other']['did']]]);
t(count($r['hits']) === 1 && $r['hits'][0]['count'] === 2 && !str_contains(json_encode($r), 'usr_eeeeeeee') && !str_contains(json_encode($r), 'Spiel-Log'), 'sichtbare Warnung für den Mod-Kanal – ohne Melder, ohne Beweis');
[$c, $r] = $call('dc_warn', ['guild' => $EVIL, 'ids' => [$U['other']['did']]]);
t($r['hits'] === [], 'Warnlisten-Hinweis nur auf Servern der Allowlist');
dcs_prefs_set($U['other']['id'], 'warn', false);
[$c, $r] = $call('dc_warn', ['guild' => $GUILD, 'ids' => [$U['other']['did']]]);
t($r['hits'] === [], 'Widerspruch der Person → kein Hinweis');
dcs_prefs_set($U['other']['id'], 'warn', true); dcs_prefs_set($U['other']['id'], 'sync', false);
[$c, $r] = $call('dc_warn', ['guild' => $GUILD, 'ids' => [$U['other']['did']]]);
t($r['hits'] === [], 'abgeschalteter Abgleich gilt auch als Widerspruch');
dcs_prefs_set($U['other']['id'], 'sync', true);
$wl = $db->prepare("SELECT action, target, detail FROM event_log WHERE area = 'warnliste' ORDER BY id DESC LIMIT 1"); $wl->execute(); $wl = $wl->fetch(PDO::FETCH_ASSOC);
t($wl && str_contains($wl['action'], 'sichtbar') && !str_contains($wl['detail'], 'Spiel-Log'), 'Warnliste → Protokoll-Bereich „Warnliste & Mod-Meldungen“ (nach Discord routbar), ohne Beweis');
t($wl && !str_contains($wl['target'], 'https://') && !str_contains($wl['target'], '**') && !str_contains($wl['target'], ']('), 'Anzeigename ohne Links und Markdown');
t(isset(LOG_AREAS['warnliste']), 'Protokoll-Bereich „warnliste“ vorhanden');

$W = []; $fetches = 0;
$GLOBALS['__dcs_world_fetch'] = function (string $id) use (&$W, &$fetches) { $fetches++; return $W[$id] ?? null; };
$wid = fn() => 'wrld_' . bin2hex(random_bytes(4)) . '-1111-2222-3333-444444444444';
$WID = $wid(); $W[$WID] = ['id' => $WID, 'name' => 'Ghost Café ' . $sfx, 'thumbnailImageUrl' => 'https://files.example/x.png', 'authorName' => 'Ghosty', 'capacity' => 32, 'tags' => ['author_tag_cafe']];
$SID = $wid(); $W[$SID] = ['id' => $SID, 'name' => 'Harmlos ' . $sfx, 'thumbnailImageUrl' => '', 'authorName' => 'X', 'capacity' => 8, 'tags' => ['content_sex']];
$GID2 = $wid(); $W[$GID2] = ['id' => $GID2, 'name' => 'Arena ' . $sfx, 'thumbnailImageUrl' => '', 'authorName' => 'X', 'capacity' => 8, 'tags' => ['content_gore']];
$NID = $wid(); $W[$NID] = ['id' => $NID, 'name' => 'NSFW Club ' . $sfx, 'thumbnailImageUrl' => '', 'authorName' => 'X', 'capacity' => 16, 'tags' => []];
[$c, $r] = $call('svc_world', ['q' => 'https://vrchat.com/home/world/' . $WID, 'guild' => $GUILD]);
t($c === 200 && ($r['items'][0]['name'] ?? '') === 'Ghost Café ' . $sfx && $r['items'][0]['capacity'] === 32, '/welt: per Link (Tags geprüft)');
[$c, $r] = $call('svc_world', ['q' => 'café ' . $sfx, 'guild' => $GUILD]);
t(count($r['items']) === 1, '/welt: per Name aus dem Welten-Speicher');
[$c, $r] = $call('svc_world', ['q' => $SID, 'guild' => $GUILD]);
t($r['items'] === [] && $r['notice'] === '🔞 ***', '/welt: Welt mit 18+-Inhalts-Tag nie gezeigt (auch mit harmlosem Namen)');
[$c, $r] = $call('svc_world', ['q' => $GID2, 'guild' => $GUILD]);
t($r['items'] === [], '/welt: Gewalt-/Gore-Tag nie gezeigt');
[$c, $r] = $call('svc_world', ['q' => 'harmlos ' . $sfx, 'guild' => $GUILD]);
t($r['items'] === [], '/welt: … auch nicht in der Namenssuche');
[$c, $r] = $call('svc_world', ['q' => $NID, 'guild' => $GUILD]);
t($r['items'] === [] && $r['notice'] === '🔞 ***', '/welt: 18+-Weltnamen werden nie gezeigt');
$UNC = $wid(); vrc_db()->prepare('INSERT INTO worlds (world_id, name, thumb, author, capacity, fetched) VALUES (?, ?, ?, ?, ?, ?)')->execute([$UNC, 'Ungeprüft ' . $sfx, '', 'X', 4, time()]);
[$c, $r] = $call('svc_world', ['q' => 'ungeprüft ' . $sfx, 'guild' => $GUILD]);
t($r['items'] === [], '/welt: Welten ohne geprüfte Tags erscheinen nie in der Namenssuche');
[$c, $r] = $call('svc_world', ['q' => '%%', 'guild' => $GUILD]);
t($c === 200 && $r['items'] === [], '/welt: Platzhalter in der Suche sind wirkungslos');
$f0 = $fetches; $ok = 0;
for ($i = 0; $i < 8; $i++) { [$c, $r] = $call('svc_world', ['q' => $wid(), 'guild' => $GUILD2]); if (!str_contains((string)($r['notice'] ?? ''), 'zu viele')) $ok++; }
t($ok === DCS_WORLD_FETCH_GUILD && $fetches - $f0 === DCS_WORLD_FETCH_GUILD, '/welt: höchstens ' . DCS_WORLD_FETCH_GUILD . ' VRChat-Abrufe je Server und Stunde (atomar gezählt)');

// ---------------------------------------------------------------- Bot-API: Einmal-Nummern in eigener Tabelle
$body = json_encode(['a' => 'nsfw_state', 'ts' => time(), 'n' => bin2hex(random_bytes(16))]);
[$c1] = botapi_handle($body, botapi_sign($body, T_SECRET)); [$c2, $r2] = botapi_handle($body, botapi_sign($body, T_SECRET));
t($c1 === 200 && $c2 === 403 && str_contains($r2['error'], 'schon benutzt'), 'Wiederholung derselben Anfrage abgelehnt (Tabelle botapi_nonce, eindeutiger Schlüssel)');
t(in_array('botapi_nonce', db_tables($db), true), 'Einmal-Nummern-Tabelle angelegt');

// ---------------------------------------------------------------- Datenschutz-Center
$pv = me_privacy($U['plain']['id']);
t($pv['discord']['linked'] === true && $pv['discord']['sync'] === true && $pv['discord']['online'] === true && $pv['discord']['supporter'] === false && $pv['discord']['warn'] === true, 'Datenschutz-Center zeigt alle Discord-Schalter mit Standards');
me_privacy_act($U['plain']['id'], 'dc_online_off', []);
me_privacy_act($U['plain']['id'], 'dc_supporter_on', []);
me_privacy_act($U['plain']['id'], 'dc_warn_off', []);
$pp = dcs_prefs($U['plain']['id']);
t($pp['online'] === false && $pp['supporter'] === true && $pp['warn'] === false, 'Schalter im Datenschutz-Center wirken');
$src = file_get_contents(__DIR__ . '/../../me.php');
t(str_contains($src, "'dc_sync_off'") && str_contains($src, "'dc_online_on'") && str_contains($src, "'dc_supporter_on'") && str_contains($src, "'dc_warn_off'"), 'Knöpfe im Datenschutz-Center');

echo "\n$engine: " . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
