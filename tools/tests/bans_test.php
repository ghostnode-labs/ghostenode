<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 9.6 „GhostNode-Bann“ (inc/modules/bans.php, tools/bans.php, inc/admin/bans_tab.php, bann.php) und die erweiterten Protokolle
 * (inc/core/logs.php, inc/admin/logs_tab.php): Migration 10, Recht bans.manage, Schutz (Besitzerin, man selbst, Admins nur durch Admins),
 * Wirkung auf Webseite/OAuth/API-Schlüssel/Nexus/Discord/Mastodon, zeitliche Sperren (Vorgaben, Ablauf, Login), Null-Toleranz,
 * Umgehung, Aufheben, Einspruch, Mastodon-Frist, Export/Ack, Ereignis-Log, Audit-Log (nur anhängen, Kette), Discord-Versand (Routing,
 * 🔞 nur „🔞 ***“, Sammeln, Wiederholung). Nur Attrappen: kein Bot, kein Mastodon, keine echten Konten.
 *   php tools/tests/bans_test.php                 (SQLite)
 *   php my.php tools/tests/bans_test.php          (gleiche Tests gegen ein lokales Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnban-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/index.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/tasks.php';
require_once __DIR__ . '/../../inc/modules/oidc.php';
require_once __DIR__ . '/../../inc/modules/oauth.php';
require_once __DIR__ . '/../../inc/modules/webapi.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/modules/bans.php';
require_once __DIR__ . '/../../inc/modules/gsantrag.php';
require_once __DIR__ . '/../../inc/admin/bans_tab.php';
require_once __DIR__ . '/../../inc/admin/logs_tab.php';
require_once __DIR__ . '/_2fa.php';

session_save_path($tmp); session_name('GNBANTEST'); session_start(); ob_start();   // vor jeder Ausgabe (Login-Tests brauchen eine Sitzung; Ausgabe gepuffert, damit session_regenerate_id geht)
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$root = dirname(__DIR__, 2);
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$nxb = function (string $v) { $s = nx_db()->prepare('SELECT banned FROM nexus_accounts WHERE vrc_id = ?'); $s->execute([$v]); return $s->fetchColumn(); };
$throws = function (callable $f, string $part = '') { try { $f(); return false; } catch (Throwable $e) { return $part === '' || mb_stripos($e->getMessage(), $part) !== false; } };

// ---------- Migration 10, Recht, Zentrale ----------
$cols = fn($t) => db_columns($db, $t);
t(!array_diff(['id', 'user_id', 'label', 'category', 'reason', 'note', 'kind', 'start_at', 'end_at', 'perm_since', 'state', 'appeal', 'appeal_state'], $cols('bans'))
    && !array_diff(['ban_id', 'kind', 'value', 'prev'], $cols('ban_links')) && !array_diff(['ban_id', 'ts', 'actor', 'action', 'detail'], $cols('ban_log'))
    && !array_diff(['target', 'action', 'ref', 'payload', 'due', 'tries', 'next_try', 'done'], $cols('ban_jobs'))
    && !array_diff(['ts', 'area', 'action', 'actor', 'target', 'result', 'level', 'nsfw', 'ip_part'], $cols('event_log'))
    && !array_diff(['prev_hash', 'row_hash'], $cols('admin_audit')) && !array_diff(['stream', 'entry_id', 'channel', 'digest', 'next_try', 'sent'], $cols('log_outbox'))
    && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 10, 'Migration 10: bans, ban_links, ban_log, ban_jobs, event_log, admin_audit, log_outbox (' . $engine . ')');
t(isset(PERMISSIONS['bans.manage']) && isset(BANS_ADMIN_TABS['bans']) && isset(LOGS_ADMIN_TABS['events'], LOGS_ADMIN_TABS['adminaudit'], LOGS_ADMIN_TABS['logsend']) && isset(TASKS['bans'], TASKS['logs']), 'Recht bans.manage, Bereiche 🚫 Banne / 📋 / 🧾 / 📣, Aufgaben bans + logs');
$nav = (string)file_get_contents($root . '/inc/admin/nav.php');
t((bool)preg_match("/'people'.*'bans'/", $nav) && (bool)preg_match("/'system'.*'events', 'adminaudit', 'logsend'/", $nav), 'Menü: 🚫 Banne unter „Benutzer & Rechte“, Logs unter „System & Sicherheit“');
$adm = (string)file_get_contents($root . '/admin.php');
t(strpos($adm, 'BANS_ADMIN_ACTIONS') !== false && substr_count($adm, 'ban_user_banned(') >= 2 && (strpos($adm, "header('Location: bann.php')") !== false || strpos($adm, "\$lip_go('bann.php')") !== false), 'admin.php: Aktionen eingebunden, Gebannte nicht über „Benutzer“ aktivierbar, Login → bann.php');
t(task_conf('bans')['every'] === 1 && task_conf('logs')['every'] === 1, 'Aufgaben bans/logs laufen jede Minute');

// ---------- Konten ----------
$PW = 'Test-Passwort-123!';
$sfx = bin2hex(random_bytes(2));
$mkrole = function (array $perms, int $sys = 0) use ($db, $sfx) { $db->prepare('INSERT INTO roles (name, is_system) VALUES (?, ?)')->execute(['BN' . $sfx . bin2hex(random_bytes(2)), $sys]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$owner = auth_create('own' . $sfx, $PW, 1, 'Besitzerin');
$rMod = $mkrole(['bans.manage', 'admin.access']); $rUser = $mkrole([]); $rAdm2 = $mkrole([], 1);
$adm2 = auth_create('adm' . $sfx, $PW, $rAdm2, 'Admin 2');
$mod = auth_create('mod' . $sfx, $PW, $rMod, 'Mod');
$tgt = auth_create('tgt' . $sfx, $PW, $rUser, 'Ziel');
$alt = auth_create('alt' . $sfx, $PW, $rUser, 'Zweit');
$oth = auth_create('oth' . $sfx, $PW, $rUser, 'Andere');
$off = auth_create('off' . $sfx, $PW, $rUser, 'War schon aus');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$off]);
$DTG = '123456789012345678'; $DALT = '223456789012345678';
$db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$DTG, $tgt]);
$db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$DALT, $alt]);
$M = user_load($mod); $A2 = user_load($adm2); $O = user_load($owner);
t(auth_account() !== null && (int)auth_account()['id'] === $owner, 'Besitzerin = erstes Admin-Konto');
$VRC = 'usr_11111111-2222-3333-4444-555555555555';
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, banned) VALUES (?, 'Ziel', ?, 0)")->execute([$VRC, time()]);
nx_db()->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, created) VALUES (?, ?, ?)')->execute([hash('sha256', 'dev' . $sfx), $VRC, time()]);
// OAuth-Freigabe + eigener API-Schlüssel des Ziels
oa_schema();
$db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, redirects, created) VALUES (0, ?, ?, ?, ?)')->execute(['App', 'cid' . $sfx, 'https://x.test/cb', time()]);
$appId = (int)$db->lastInsertId();
$db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$tgt, 'oauth', 'gno_aaaaaa', hash('sha256', 'gno' . $sfx), 'read', time()]);
$kid = (int)$db->lastInsertId();
$db->prepare('INSERT INTO oauth_grants (user_id, app_id, key_id, scopes, created) VALUES (?, ?, ?, ?, ?)')->execute([$tgt, $appId, $kid, 'read', time()]);
$ownKey = wa_create($tgt, 'eigener', ['read']);
session_row_create($tgt, false);
$sv = (int)$one('SELECT session_version FROM users WHERE id = ?', [$tgt]);

// ---------- Schutz ----------
t($throws(fn() => ban_create(user_load($tgt), ['who' => (string)$oth, 'reason' => 'Test Grund']), 'bans.manage'), 'ohne Recht bans.manage: abgelehnt');
t($throws(fn() => ban_create($M, ['who' => '#' . $owner, 'reason' => 'Test Grund']), 'Besitzerin'), 'Besitzerin kann nicht gebannt werden');
t($throws(fn() => ban_create($M, ['who' => '#' . $mod, 'reason' => 'Test Grund']), 'selbst'), 'sich selbst bannen: abgelehnt');
t($throws(fn() => ban_create($M, ['who' => '#' . $adm2, 'reason' => 'Test Grund']), 'Administrator'), 'Admins nur durch Admins');
t($throws(fn() => ban_create($M, ['who' => '#' . $tgt, 'reason' => 'kurz']), 'Grund'), 'Grund ist Pflicht (mind. 5 Zeichen)');
t($throws(fn() => ban_create($M, ['who' => '#' . $tgt, 'reason' => 'Test Grund', 'kind' => 'temp', 'preset' => '', 'until' => '2001-01-01']), 'Zukunft'), 'eigenes Ende in der Vergangenheit: abgelehnt');
t($throws(fn() => ban_create($M, ['vrc' => 'usr_kaputt', 'reason' => 'Test Grund']), 'usr_'), 'VRChat-ID wird geprüft');

// ---------- ohne Mastodon keine Mastodon-Aufträge ----------
$_SERVER['SCRIPT_NAME'] = '/admin.php'; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['action' => 'ban_create', 'tab' => 'bans'];
$B0 = ban_create($M, ['vrc' => 'usr_99999999-2222-3333-4444-555555555555', 'discord' => '923456789012345678', 'reason' => 'Nur Discord und VRChat']);
t(!ban_mstdn_on() && (int)$one("SELECT COUNT(*) FROM ban_jobs WHERE target = 'mastodon'") === 0 && (int)$one("SELECT COUNT(*) FROM ban_jobs WHERE target = 'discord' AND ban_id = ?", [$B0]) === 1, 'ohne Mastodon: keine Mastodon-Aufträge; Bann nur mit Discord-/VRChat-ID geht');
set_setting('mastodon_oidc_client', 'gn-mastodon-test');

// ---------- Zeitliche Sperre (24 h) ----------
$_SERVER['SCRIPT_NAME'] = '/admin.php'; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['action' => 'ban_create', 'tab' => 'bans'];
$t0 = time();
$B1 = ban_create($M, ['who' => 'tgt' . $sfx, 'vrc' => $VRC, 'kind' => 'temp', 'preset' => '24h', 'category' => 'harassment', 'reason' => 'Beleidigungen im Chat', 'note' => 'Screenshot 1']);
$b1 = ban_get($B1);
t($b1['kind'] === 'temp' && abs((int)$b1['end_at'] - ($t0 + 86400)) <= 5 && $b1['state'] === 'active' && (int)$b1['perm_since'] === 0, 'Sperre 24 h: zeitlich, Ende = jetzt + 24 h');
t((int)$one('SELECT active FROM users WHERE id = ?', [$tgt]) === 0 && (int)$one('SELECT session_version FROM users WHERE id = ?', [$tgt]) === $sv + 1
    && (int)$one('SELECT COUNT(*) FROM user_sessions WHERE user_id = ?', [$tgt]) === 0, 'Webseite: Konto aus, Sitzungen beendet');
t((int)$one('SELECT COUNT(*) FROM oauth_grants WHERE user_id = ?', [$tgt]) === 0 && (int)$one('SELECT COUNT(*) FROM api_keys WHERE id = ?', [$kid]) === 0
    && (int)$one("SELECT COUNT(*) FROM api_keys WHERE user_id = ? AND prefix LIKE 'gnk_%'", [$tgt]) === 1, 'OAuth/OIDC-Tokens widerrufen, eigener API-Schlüssel bleibt gespeichert');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $ownKey;
t($throws(fn() => wa_auth(), 'gesperrt'), 'eigener API-Schlüssel ist blockiert (Konto gesperrt)');
unset($_SERVER['HTTP_AUTHORIZATION']);
t((int)$nxb($VRC) === 1 && (int)nx_db()->query("SELECT COUNT(*) FROM nexus_devices WHERE vrc_id = '" . $VRC . "'")->fetchColumn() === 0, 'Nexus: gesperrt, Geräte abgemeldet');
$jobs = $db->query('SELECT target, action, ref, payload, due FROM ban_jobs WHERE ban_id = ' . $B1 . ' AND done = 0 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$jm = array_map(fn($j) => $j['target'] . ':' . $j['action'] . ':' . $j['ref'], $jobs);
t(in_array('discord:ban:' . $DTG, $jm, true) && in_array('mastodon:suspend:' . $tgt, $jm, true) && !preg_grep('/^mastodon:delete/', $jm), 'Aufträge: Discord-Bann (ID vom Konto) + Mastodon sperren – keine eigene Lösch-Art');
$sp = json_decode($jobs[array_search('mastodon:suspend:' . $tgt, $jm)]['payload'], true);
t((int)$sp['delete_at'] === 0 && strpos($sp['reason'], 'bis') !== false && ban_mstdn_export()[0]['delete'] === 'nie', 'zeitliche Sperre: Löschdatum „nie“, Grund mit Ende');
t(!oidc_user_allowed(['req_perm' => ''], user_load($tgt)) && !oidc_user_allowed(['req_perm' => 'social.access'], user_load($tgt)) && oidc_user_allowed(['req_perm' => ''], user_load($oth)), 'OIDC: gebanntes Konto bekommt keine Anmeldung (auch ohne Recht der App)');
t(ban_user_banned($tgt) && !ban_user_banned($oth) && $throws(fn() => ban_create($M, ['who' => '#' . $tgt, 'reason' => 'Nochmal bannen']), 'schon in Bann'), 'zweiter Bann für dasselbe Konto: abgelehnt');
t((int)$one('SELECT COUNT(*) FROM ban_log WHERE ban_id = ?', [$B1]) >= 1 && (int)$one("SELECT COUNT(*) FROM admin_audit WHERE area = 'bann' AND action LIKE 'Sperre gesetzt%'") === 1
    && (int)$one("SELECT COUNT(*) FROM event_log WHERE area = 'bann' AND action LIKE 'Sperre gesetzt%'") === 1 && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Sperre gesetzt%'") === 1, 'Protokolle: Bann-Protokoll, Audit-Log, Ereignis-Log und altes Protokoll je genau einmal');

// ---------- Login mit gebanntem Konto ----------
$_SERVER['SCRIPT_NAME'] = '/admin.php'; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['login' => 1];
t(auth_login('tgt' . $sfx, $PW, false) === false && (int)($_SESSION['ban_view']['ban'] ?? 0) === $B1, 'Login mit richtigem Passwort: abgelehnt, Bann für bann.php gemerkt');
unset($_SESSION['ban_view']);
t(auth_login('tgt' . $sfx, 'falsch-falsch', false) === false && empty($_SESSION['ban_view']), 'falsches Passwort: kein Bann-Hinweis (verrät nichts)');
$pub = ban_public(ban_get($B1));
t($pub['reason'] === 'Beleidigungen im Chat' && !isset($pub['note']) && !isset($pub['created_name']) && $pub['can_appeal'], 'bann.php sieht Grund/Ende/Einspruch – nie Notiz oder wer gebannt hat');

// ---------- Ändern: verlängern, Umgehung → dauerhaft ----------
$_POST = ['action' => 'ban_update', 'tab' => 'bans'];
$r = ban_update($M, $B1, ['preset' => '7d', 'reason' => 'Beleidigungen im Chat']);
t(strpos($r, 'verlängert') !== false && abs((int)ban_get($B1)['end_at'] - (time() + 604800)) <= 5, 'verlängern auf 7 Tage');
$r = ban_update($M, $B1, ['preset' => '1h', 'reason' => 'Beleidigungen im Chat']);
t(strpos($r, 'verkürzt') !== false, 'verkürzen auf 1 Stunde');
$r = ban_link_add($M, $B1, 'alt', 'alt' . $sfx);
$b1 = ban_get($B1);
t($b1['kind'] === 'perm' && (int)$b1['end_at'] === 0 && (int)$b1['perm_since'] >= $t0 && (int)$one('SELECT active FROM users WHERE id = ?', [$alt]) === 0 && strpos($r, 'dauerhaft') !== false, 'Zweitkonto verknüpft (Umgehung) → Bann dauerhaft, Zweitkonto gesperrt');
t((int)$one("SELECT COUNT(*) FROM ban_links WHERE ban_id = ? AND kind = 'discord' AND value = ?", [$B1, $DALT]) === 1, 'Discord-ID des Zweitkontos automatisch verknüpft');
$suspOf = function (string $sub) { foreach (ban_mstdn_export(200) as $j) if ($j['action'] === 'suspend' && $j['sub'] === $sub) return $j; return null; };
$openSusp = fn(string $sub) => (int)$one("SELECT COUNT(*) FROM ban_jobs WHERE done = 0 AND target = 'mastodon' AND action = 'suspend' AND ref = ?", [$sub]);
t(($suspOf((string)$tgt)['delete'] ?? '') === date('Y-m-d', (int)$b1['perm_since'] + 30 * 86400) && $openSusp((string)$tgt) === 1, 'dauerhaft geworden → „suspend“ neu mit Löschdatum „dauerhaft seit“ + 30 Tage (alter Auftrag ersetzt)');
t((int)$one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Bann-Umgehung: Zweitkonto verknüpft'") === 1, 'Umgehung steht im Audit-Log');

// ---------- Null-Toleranz ----------
$B2 = ban_create($M, ['who' => '#' . $oth, 'kind' => 'temp', 'preset' => '1h', 'category' => 'minors', 'reason' => 'Null-Toleranz-Verstoß']);
t(ban_get($B2)['kind'] === 'perm', 'Null-Toleranz-Grund: immer dauerhaft (auch wenn „zeitlich“ gewählt)');
t(array_values(BAN_ZERO_TOLERANCE) === ['Diskriminierung', 'Extremismus (in jeder Form)', 'Sexualisierung von Minderjährigen', 'Betrug/Scam'] && !isset(BAN_ZERO_TOLERANCE['harassment']), 'Null-Toleranz = die vier Gründe der Besitzerin');

// ---------- Mastodon-Frist + Export/Ack ----------
$_POST = ['action' => 'ban_settings', 'tab' => 'bans'];
$r = ban_set_mstdn_days($M, 0);
t(ban_mstdn_days() === 0 && ($suspOf((string)$tgt)['delete'] ?? '') === 'nie' && ($suspOf((string)$alt)['delete'] ?? '') === 'nie' && $openSusp((string)$tgt) === 1, 'Frist 0 = nie: „suspend“ mit „nie“ neu geschickt');
$r = ban_set_mstdn_days($M, 10);
t(ban_mstdn_days() === 10 && ($suspOf((string)$tgt)['delete'] ?? '') === date('Y-m-d', (int)ban_get($B1)['perm_since'] + 10 * 86400) && ($suspOf((string)$oth)['delete'] ?? '') === date('Y-m-d', (int)ban_get($B2)['perm_since'] + 10 * 86400)
    && (int)$one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Mastodon-Löschfrist nach Bann geändert'") === 2, 'Frist 10 Tage: alle dauerhaften Banne mit neuem Datum, Änderung im Audit-Log');
$ex = ban_mstdn_export();
$acts = array_map(fn($j) => $j['action'] . ':' . $j['sub'], $ex);
t(in_array('suspend:' . $tgt, $acts, true) && in_array('suspend:' . $alt, $acts, true) && in_array('suspend:' . $oth, $acts, true) && !preg_grep('/^delete:/', $acts) && count(array_filter($ex, fn($j) => !preg_match('/^(\d{4}-\d{2}-\d{2}|nie)$/', $j['delete']))) === 0, 'Export: nur suspend/unsuspend, Löschdatum immer YYYY-MM-DD oder „nie“');
$ack = ban_mstdn_ack(['done' => array_map(fn($j) => $j['id'], array_filter($ex, fn($j) => $j['sub'] !== (string)$oth)), 'failed' => [(string)array_values(array_filter($ex, fn($j) => $j['sub'] === (string)$oth))[0]['id'] => 'Mastodon antwortet nicht']]);
t($ack['done'] >= 2 && $ack['failed'] === 1 && !in_array('suspend:' . $oth, array_map(fn($j) => $j['action'] . ':' . $j['sub'], ban_mstdn_export()), true), 'Ack: erledigt geschlossen, Fehler wartet (Wiederholung mit Wartezeit)');
t(strpos((string)file_get_contents($root . '/tools/bans.php'), "PHP_SAPI !== 'cli'") !== false, 'tools/bans.php nur auf der Kommandozeile');

// ---------- Discord-Aufträge ----------
$sent = [];
[$ok, $bad] = ban_discord_run(50, function (array $d) use (&$sent) { $sent[] = $d; return ['ok' => 1]; });
t($ok >= 2 && $bad === 0 && in_array($DTG, array_column($sent, 'user'), true) && $sent[0]['op'] === 'ban' && strpos($sent[0]['ref'], 'gn-ban-') === 0, 'Discord: Bann an den Bot (op, user, reason, until, ref)');
ban_job_add($B2, 'discord', 'ban', '323456789012345678', ['reason' => 'x']);
[$ok, $bad] = ban_discord_run(50, function () { throw new BotLinkError('Bot nicht erreichbar'); });
$j = $db->query("SELECT * FROM ban_jobs WHERE ref = '323456789012345678'")->fetch(PDO::FETCH_ASSOC);
t($bad === 1 && (int)$j['done'] === 0 && (int)$j['tries'] === 1 && (int)$j['next_try'] > time(), 'Bot nicht erreichbar: Auftrag bleibt, Wiederholung später');
// „manuell nötig“: von Hand gesperrt bzw. Löschung schon gestartet → sofort anhalten; allgemeine Fehler nach 7 Tagen
ban_job_add($B2, 'mastodon', 'unsuspend', '777001');
ban_job_add($B2, 'mastodon', 'unsuspend', '777002');
ban_job_add($B2, 'mastodon', 'unsuspend', '777003');
$jid = fn($ref) => (int)$one("SELECT id FROM ban_jobs WHERE ref = ? ORDER BY id DESC LIMIT 1", [$ref]);
$evBefore = (int)$one("SELECT COUNT(*) FROM event_log WHERE level = 'warn' AND action LIKE '%braucht Handarbeit%'");
ban_mstdn_ack(['failed' => [(string)$jid('777001') => 'MANUELL: Konto in Mastodon schon von Hand gesperrt', (string)$jid('777002') => 'MANUELL: Löschung in Mastodon war schon gestartet - keine Wiederherstellung', (string)$jid('777003') => 'Entsperren fehlgeschlagen']]);
$row = fn($ref) => $db->query("SELECT * FROM ban_jobs WHERE id = " . $jid($ref))->fetch(PDO::FETCH_ASSOC);
$exSubs = array_column(ban_mstdn_export(200), 'sub');
t((int)$row('777001')['done'] === BAN_JOB_MANUAL && strpos($row('777001')['err'], 'von Hand gesperrt') !== false && (int)$row('777002')['done'] === BAN_JOB_MANUAL && strpos($row('777002')['err'], 'schon gestartet') !== false
    && !in_array('777001', $exSubs, true) && !in_array('777002', $exSubs, true), '„fremd“ / Löschung gestartet: sofort „manuell nötig“, keine Wiederholung');
t((int)$one("SELECT COUNT(*) FROM event_log WHERE level = 'warn' AND action LIKE '%braucht Handarbeit%'") === $evBefore + 2 && (int)$one("SELECT COUNT(*) FROM ban_log WHERE ban_id = ? AND action LIKE '%braucht Handarbeit%'", [$B2]) >= 2, 'Ereignis-Log (Warnung) + Bann-Protokoll');
t((int)$row('777003')['done'] === 0 && (int)$row('777003')['tries'] === 1 && (int)$row('777003')['next_try'] > time(), 'allgemeiner Fehler: Wiederholung mit Wartezeit');
$db->prepare('UPDATE ban_jobs SET created = ?, next_try = 0 WHERE id = ?')->execute([time() - 8 * 86400, $jid('777003')]);
ban_mstdn_ack(['failed' => [(string)$jid('777003') => 'Entsperren fehlgeschlagen']]);
t((int)$row('777003')['done'] === BAN_JOB_MANUAL && strpos($row('777003')['err'], '7 Tagen') !== false, 'allgemeiner Fehler nach 7 Tagen: „manuell nötig“');
$db->prepare('UPDATE ban_jobs SET created = ?, next_try = 0 WHERE id = ?')->execute([time() - 8 * 86400, (int)$j['id']]);
ban_discord_run(50, function () { throw new BotLinkError('weg'); });
t((int)$one('SELECT done FROM ban_jobs WHERE id = ?', [(int)$j['id']]) === BAN_JOB_MANUAL, 'Discord-Auftrag nach 7 Tagen: „manuell nötig“');
$_GET = ['ban' => (string)$B2];
ob_start(); admin_bans_view(); $html = ob_get_clean(); $_GET = [];
t(substr_count($html, 'Manuell nötig') >= 3 && strpos($html, 'Erneut versuchen') !== false && strpos($html, 'bn-manual') !== false, 'Zentrale: Aufträge mit Handarbeit hervorgehoben, Knopf „Erneut versuchen“');
t($throws(fn() => ban_job_retry(user_load($tgt), $jid('777001')), 'bans.manage') && strpos(ban_job_retry($M, $jid('777001')), 'erneut') !== false
    && (int)$row('777001')['done'] === 0 && $row('777001')['err'] === '' && in_array('777001', array_column(ban_mstdn_export(200), 'sub'), true), '„Erneut versuchen“: nur mit Recht, Auftrag wieder offen und im Export');
t($throws(fn() => ban_job_retry($M, $jid('777001')), 'Handarbeit'), '„Erneut versuchen“ nur für angehaltene Aufträge');

// ---------- Einspruch, Aufheben ----------
t($throws(fn() => ban_appeal($B1, $tgt, 'zu kurz'), '20 Zeichen'), 'Einspruch: mindestens 20 Zeichen');
t(strpos(ban_appeal($B1, $tgt, 'Das war ein Missverständnis, bitte prüfen.'), 'eingegangen') !== false && !ban_public(ban_get($B1))['can_appeal'], 'Einspruch einmal möglich');
$_POST = ['action' => 'ban_appeal', 'tab' => 'bans'];
$r = ban_appeal_decide($M, $B1, true, 'Ok, aufgehoben.');
t(ban_get($B1)['state'] === 'lifted' && (int)$one('SELECT active FROM users WHERE id = ?', [$tgt]) === 1 && (int)$one('SELECT active FROM users WHERE id = ?', [$alt]) === 1
    && (int)$nxb($VRC) === 0, 'Einspruch angenommen → aufgehoben: Konten aktiv, Nexus frei');
$open = array_map(fn($j) => $j['target'] . ':' . $j['action'] . ':' . $j['ref'], $db->query("SELECT * FROM ban_jobs WHERE ban_id = $B1 AND done = 0")->fetchAll(PDO::FETCH_ASSOC));
t(in_array('mastodon:unsuspend:' . $tgt, $open, true) && in_array('discord:unban:' . $DTG, $open, true) && !preg_grep('/^mastodon:suspend:/', $open), 'Aufheben: Mastodon entsperren + Discord entbannen eingereiht, offene Sperre (mit Löschdatum) gestrichen');
t((int)$one('SELECT COUNT(*) FROM ban_log WHERE ban_id = ?', [$B1]) >= 6 && ban_get($B1)['note'] === 'Screenshot 1', 'Beweise bleiben: Bann-Protokoll und Notiz');
$_POST = ['login' => 1];
t(auth_login('tgt' . $sfx, $PW, false) === true, 'nach dem Aufheben: Login wieder möglich');
$_SESSION = [];

// ---------- Ablauf + war schon deaktiviert ----------
$_POST = ['action' => 'ban_create', 'tab' => 'bans'];
$B3 = ban_create($M, ['who' => '#' . $off, 'kind' => 'temp', 'preset' => '1h', 'category' => 'spam', 'reason' => 'Spam in Kommentaren']);
$GLOBALS['__ban_now'] = time() + 3700;
t(ban_expire_due() >= 1 && ban_get($B3)['state'] === 'expired' && (int)$one('SELECT active FROM users WHERE id = ?', [$off]) === 0, 'Ablauf: Sperre aufgehoben, vorher deaktiviertes Konto bleibt aus');
t((int)$one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Sperre abgelaufen'") === 0 && (int)$one("SELECT COUNT(*) FROM event_log WHERE action = 'Sperre abgelaufen'") === 1, 'Ablauf durch das System: Ereignis-Log, nicht Audit-Log');
unset($GLOBALS['__ban_now']);
$B4 = ban_create($M, ['who' => '#' . $tgt, 'kind' => 'temp', 'until' => date('Y-m-d\TH:i', time() + 7200), 'preset' => '', 'reason' => 'Eigenes Ende Test']);
t(abs((int)ban_get($B4)['end_at'] - (time() + 7200)) <= 60, 'eigenes Enddatum');
$GLOBALS['__ban_now'] = time() + 7300;
$_POST = ['login' => 1];
t(auth_login('tgt' . $sfx, $PW, false) === true && ban_get($B4)['state'] === 'expired', 'Prüfung beim Login: abgelaufene Sperre wird sofort aufgehoben');
unset($GLOBALS['__ban_now']);
$_SESSION = [];
$_POST = ['action' => 'ban_lift', 'tab' => 'bans'];
t($throws(fn() => ban_lift($M, $B2, ''), 'warum'), 'Aufheben braucht eine Begründung');
t($throws(fn() => ban_link_remove($M, $B2, (int)$one('SELECT id FROM ban_links WHERE ban_id = ?', [$B2])), 'letzte'), 'letzte Verknüpfung nicht lösbar');
// Admin-Ziel nur durch Admin
$B5 = ban_create($A2, ['who' => '#' . $mod, 'reason' => 'Admin bannt Mod']);
t(ban_get($B5)['state'] === 'active', 'Admin darf Mods bannen');

// ---------- Protokolle ----------
$_SERVER['SCRIPT_NAME'] = '/index.php'; $_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = [];
$before = (int)$one('SELECT COUNT(*) FROM admin_audit');
audit('Login fehlgeschlagen', 'Benutzername: x · Passwort=geheim123 · token gnk_' . str_repeat('a', 40), 'security', ['id' => null, 'username' => 'x']);
$ev = $db->query("SELECT * FROM event_log WHERE action = 'Login fehlgeschlagen' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t($ev && $ev['area'] === 'anmeldung' && $ev['level'] === 'warn' && $ev['result'] === 'fehler' && strpos($ev['detail'], 'geheim123') === false && strpos($ev['detail'], str_repeat('a', 40)) === false
    && $ev['ip_part'] === '203.0.113.x' && (int)$one('SELECT COUNT(*) FROM admin_audit') === $before, 'audit() → Ereignis-Log: Bereich, Stufe, Ergebnis, ohne Passwort/Schlüssel, IP gekürzt; kein Audit-Eintrag außerhalb der Verwaltung');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Login fehlgeschlagen'") >= 1, 'altes Protokoll wird weiter geschrieben (alte Einträge bleiben)');
$_SERVER['SCRIPT_NAME'] = '/admin.php'; $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['action' => 'role_save', 'tab' => 'roles'];
audit('Rolle gespeichert', 'Mod', 'security', $M);
$_POST = ['action' => 'account_save', 'tab' => 'account'];
audit('Konto geändert', 'eigenes', 'info', $M);
t((int)$one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Rolle gespeichert' AND area = 'rechte'") === 1 && (int)$one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Konto geändert'") === 0, 'Verwaltungs-Aktion in admin.php → Audit-Log; „Mein Konto“ nicht');
t(log_scrub('Mail an anna.schmidt@example.org von 198.51.100.23') === 'Mail an a…@example.org von 198.51.100.x' && log_scrub('Nexus ' . $VRC) === 'Nexus ' . $VRC && log_scrub('tok ' . str_repeat('Ab1-', 12) . 'x') === 'tok •••' && log_ip_part('2001:db8:abcd:1234::1') === '2001:db8:abcd::/48', 'log_scrub: Adressen gekürzt, VRChat-IDs bleiben, lange Tokens maskiert, IPv6 /48');
// gleichzeitige Schreiber: 4 Prozesse × 25 Einträge auf dieselbe Datenbank – die Kette darf nie verzweigen
$child = $tmp . '/audit_child.php';
file_put_contents($child, '<?php
define("DATA_DIR", ' . var_export(DATA_DIR, true) . ');
$c = getenv("GN_DBCFG"); if ($c) $GLOBALS["__db_cfg"] = json_decode($c, true);
$_SERVER["REMOTE_ADDR"] = "127.0.0.1";
require ' . var_export($root . '/inc/core/pages.php', true) . ';
require_once ' . var_export($root . '/inc/core/logs.php', true) . ';
$ok = 0; for ($i = 0; $i < 25; $i++) if (log_admin("rechte", "Parallel " . $argv[1] . "/" . $i, ["actor" => "p" . $argv[1]]) > 0) $ok++;
echo $ok;');
$before = (int)$one('SELECT COUNT(*) FROM admin_audit');
$env = getenv(); if (db_is_mysql()) $env['GN_DBCFG'] = json_encode($GLOBALS['__db_cfg']);
$procs = [];
for ($k = 0; $k < 4; $k++) $procs[$k] = proc_open([PHP_BINARY, $child, (string)$k], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$k], null, $env);
$written = 0;
foreach ($procs as $k => $pr) { $written += (int)stream_get_contents($pipes[$k][1]); $err = stream_get_contents($pipes[$k][2]); proc_close($pr); if ($err !== '' && getenv('BDEBUG')) echo $err; }
$v = log_audit_verify();
t($written === 100 && (int)$one('SELECT COUNT(*) FROM admin_audit') === $before + 100 && $v['ok'], 'Audit-Log: 4 gleichzeitige Schreiber × 25 → alle 100 geschrieben, Kette ungebrochen (' . $engine . ')');
$last = $db->query('SELECT prev_hash FROM admin_audit ORDER BY id DESC LIMIT 1')->fetchColumn();
t($throws(fn() => $db->prepare("INSERT INTO admin_audit (ts, area, action, prev_hash, row_hash) VALUES (1, 'x', 'Gabel', ?, 'x')")->execute([$last])), 'Datenbank erzwingt die Kette: zweiter Eintrag mit demselben Vorgänger wird abgelehnt (UNIQUE prev_hash)');
t($v['ok'] && $v['rows'] >= 5, 'Audit-Log: Prüfsummen-Kette vollständig');
$db->prepare("UPDATE admin_audit SET detail = 'manipuliert' WHERE id = (SELECT id FROM (SELECT MIN(id) AS id FROM admin_audit) x)")->execute();
t(!log_audit_verify()['ok'], 'nachträgliche Änderung am Audit-Log wird erkannt');
$src = '';
foreach (array_merge(glob($root . '/*.php'), glob($root . '/inc/*/*.php'), glob($root . '/tools/*.php')) as $f) $src .= file_get_contents($f);
// einzige Ausnahme: Pseudonymisieren bei einer Kontolöschung (Art. 17 DSGVO) in log_audit_pseudonym – ändert nur, löscht nie
$rest = preg_replace('/function log_audit_pseudonym\(.*?\n}\n/s', '', $src);
t($rest !== $src && !preg_match('/(UPDATE|DELETE\s+FROM)\s+admin_audit/i', $rest) && !preg_match('/DELETE\s+FROM\s+admin_audit/i', $src), 'kein Code ändert oder löscht Zeilen im Audit-Log (nur anhängen; Ausnahme Pseudonymisieren)');
log_cleanup();
t((int)$one('SELECT COUNT(*) FROM admin_audit') >= 5, 'Aufräumen kürzt das Audit-Log nie');

// ---------- Discord-Versand ----------
$_SERVER['SCRIPT_NAME'] = '/index.php'; $_SERVER['REQUEST_METHOD'] = 'GET'; $_POST = [];
putenv('GN_BOT_SSO_URL=http://127.0.0.1:9'); putenv('GN_BOT_SSO_SECRET=' . str_repeat('s', 40));
require_once $root . '/inc/modules/botlink.php';
$botCalls = 0; $botDown = false;
$BOT_CH = [['id' => '444444444444444444', 'name' => 'log-18', 'nsfw' => true], ['id' => '555555555555555555', 'name' => 'allgemein', 'nsfw' => false], ['id' => '666666666666666666', 'name' => 'nsfw-2', 'nsfw' => true]];
$GLOBALS['botlink_transport'] = function ($url, $body, $h) use (&$botCalls, &$botDown, &$BOT_CH) { $botCalls++; return $botDown ? [0, false] : [200, json_encode(['ok' => 1, 'channels' => $BOT_CH])]; };
$CH_A = '111111111111111111'; $CH_E = '222222222222222222'; $CH_M = '333333333333333333'; $CH_N = '444444444444444444';
t($throws(fn() => log_discord_save(['streams' => ['audit' => ['on' => 1, 'channel' => '']]], $M), 'Kanal'), 'Speichern: eingeschaltet ohne Kanal-ID → Fehler');
$LS = ['streams' => ['audit' => ['on' => 1, 'channel' => $CH_A, 'min' => 'info', 'digest' => 0], 'event' => ['on' => 1, 'channel' => $CH_E, 'min' => 'warn', 'digest' => 15]],
    'areas' => ['mastodon' => ['mode' => 'own', 'channel' => $CH_M, 'min' => 'info', 'digest' => 0], 'backup' => ['mode' => 'off']]];
$sm = auth_create('sm' . $sfx, $PW, $mkrole(['system.manage', 'admin.access']), 'System');   // aktives Konto mit system.manage, ohne 🔞 18+-Moderator
// 🔞 18+-Kanal (Prüfung 2026-12-20): nur mit 2FA-Anmeldung + wirksamem 18+-Moderator, nur ein in Discord als 18+ markierter Kanal, Bot weg → fail closed
test_2fa_session($sm); $SM = user_load($sm);
$b0 = $botCalls;
t($throws(fn() => log_discord_save($LS + ['nsfw_channel' => $CH_N], $SM), '18+-Moderator') && log_discord_conf()['nsfw_channel'] === '' && $botCalls === $b0, '18+-Kanal: system.manage ohne 🔞 18+-Moderator → abgelehnt (vor jeder Botabfrage)');
log_discord_save($LS + ['nsfw_channel' => ''], $SM);
t(log_discord_conf()['streams']['audit']['on'] && log_discord_conf()['nsfw_channel'] === '', 'ohne 18+-Kanal speichern geht für system.manage');
test_2fa_session($owner); $O = user_load($owner);
t($throws(fn() => log_discord_save($LS + ['nsfw_channel' => '555555555555555555'], $O), 'nicht als 18+') && log_discord_conf()['nsfw_channel'] === '', '18+-Kanal: Kanal ohne Discord-18+-Markierung → abgelehnt');
t($throws(fn() => log_discord_save($LS + ['nsfw_channel' => '777777777777777777'], $O), 'nicht als 18+'), '18+-Kanal: unbekannter Kanal → abgelehnt');
$botDown = true;
t($throws(fn() => log_discord_save($LS + ['nsfw_channel' => $CH_N], $O), 'nicht erreichbar') && log_discord_conf()['nsfw_channel'] === '', '18+-Kanal: Bot nicht erreichbar → abgelehnt (fail closed)');
$botDown = false;
log_discord_save($LS + ['nsfw_channel' => $CH_N], $O);
$b0 = $botCalls;
log_discord_save($LS + ['nsfw_channel' => $CH_N], $SM);
t(log_discord_conf()['nsfw_channel'] === $CH_N && $botCalls === $b0, '18+-Kanal unverändert: andere Einstellungen speichern ohne 18+-Recht und ohne Botabfrage');
ob_start(); admin_logs_send_view(); $html18 = ob_get_clean();
t(strpos($html18, '#log-18') !== false && strpos($html18, '#nsfw-2') !== false && strpos($html18, 'allgemein') === false, 'Zentrale (18+-Moderator): Auswahl nur der in Discord als 18+ markierten Kanäle');
test_2fa_session($sm);
ob_start(); admin_logs_send_view(); $html18 = ob_get_clean();
t(strpos($html18, '#log-18') === false && strpos($html18, 'nur mit dem Recht') !== false, 'Zentrale (ohne 18+-Moderator): keine Kanal-Auswahl, nur „keiner“ oder der bisherige');
$_SESSION['auth'] = null; current_user(true);
$c = log_discord_conf();
t($c['streams']['audit']['on'] && $c['areas']['mastodon']['channel'] === $CH_M && !$c['areas']['backup']['on'] && $c['nsfw_channel'] === $CH_N, 'Einstellungen je Strom und Bereich gespeichert');
t(log_route('event', 'system', 'info', false, $c) === null && log_route('event', 'system', 'warn', false, $c)['channel'] === $CH_E && log_route('event', 'system', 'warn', false, $c)['digest'] === 15
    && log_route('event', 'mastodon', 'info', false, $c)['channel'] === $CH_M && log_route('event', 'backup', 'error', false, $c) === null, 'Routing: Mindest-Stufe, eigener Kanal je Bereich, Bereich aus, Sammeln');
t(log_route('event', 'nsfw', 'warn', true, $c)['channel'] === $CH_N && log_route('audit', 'rechte', 'info', true, $c)['channel'] === $CH_N
    && log_route('event', 'nsfw', 'warn', true, ['nsfw_channel' => ''] + $c) === null, '🔞: nur in den 18+-Kanal, ohne 18+-Kanal nie');
$db->exec('DELETE FROM log_outbox');
log_event('mastodon', 'IFTAS-Import', ['actor' => 'ghostnode-root', 'detail' => '3 neue Sperren']);
log_event('nsfw', 'Verified 18+ entzogen', ['actor' => 'mod', 'target' => 'usr_x', 'level' => 'warn']);
log_admin('rechte', 'Rolle gespeichert', ['actor' => 'mod', 'actor_id' => $mod, 'detail' => 'Rechte geändert']);
log_event('system', 'Dienst neu gestartet', ['level' => 'warn', 'actor' => 'root']);
$got = [];
$r = log_send_due(100, function (array $d) use (&$got) { $got[] = $d; });
$byCh = []; foreach ($got as $g) $byCh[$g['channel']] = $g;
t(isset($byCh[$CH_M], $byCh[$CH_A]) && !isset($byCh[$CH_E]) && !isset($byCh[$CH_N]) && $byCh[$CH_M]['entries'][0]['action'] === 'IFTAS-Import', 'sofort: Mastodon-Kanal und Audit-Kanal; gesammelte Einträge (alle 15 min) warten');
t(!array_key_exists('ip_part', $byCh[$CH_A]['entries'][0]) && $byCh[$CH_A]['stream'] === 'audit', 'an Discord nie IP-Teile');
$db->exec('UPDATE log_outbox SET due = 0 WHERE sent = 0');
$r = log_send_due(100, function () { throw new BotLinkError('nicht erreichbar'); });
$q = $db->query("SELECT * FROM log_outbox WHERE channel = '$CH_E'")->fetch(PDO::FETCH_ASSOC);
t((int)$q['sent'] === 0 && (int)$q['tries'] === 1 && (int)$q['next_try'] > time() && strpos($r, 'Wiederholung') !== false, 'Bot nicht erreichbar: bleibt in der Warteschlange (Wiederholung)');
$db->exec('UPDATE log_outbox SET next_try = 0 WHERE sent = 0');
$got = [];
log_send_due(100, function (array $d) use (&$got) { $got[] = $d; });
$byCh = []; foreach ($got as $g) $byCh[$g['channel']] = $g;
t(count($got) === 2 && $byCh[$CH_E]['digest'] === true && $byCh[$CH_E]['entries'][0]['action'] === 'Dienst neu gestartet', 'Wiederholung klappt: Sammel-Nachricht (digest) an den Ereignis-Kanal');
t($byCh[$CH_N]['entries'][0]['action'] === '🔞 ***' && $byCh[$CH_N]['entries'][0]['target'] === '' && $byCh[$CH_N]['entries'][0]['detail'] === '' && $byCh[$CH_N]['nsfw'] === true
    && $byCh[$CH_N]['entries'][0]['klartext']['target'] === 'usr_x' && !array_key_exists('klartext', $byCh[$CH_A]['entries'][0] ?? []), '🔞-Ereignis: maskiert + Klartext-Teil (Bot gibt ihn nur im bestätigt altersbeschränkten Kanal aus), nur in den 18+-Kanal');
$db->exec('UPDATE log_outbox SET sent = 0, tries = 0, next_try = 0, created = ' . (time() - 4 * 86400) . " WHERE channel = '$CH_E'");
log_send_due(100, function () { throw new BotLinkError('weg'); });
t((int)$one("SELECT sent FROM log_outbox WHERE channel = ?", [$CH_E]) === -1, 'nach 3 Tagen aufgegeben');
// Not-Aus: keine 18+-Ereignisse mehr
set_setting('discord_nsfw_off', '1');
t(log_route('event', 'nsfw', 'warn', true, $c) === null && log_route('event', 'mastodon', 'info', false, $c) !== null, 'Not-Aus: 18+-Ereignisse werden nicht eingereiht, normale schon');
$db->exec('DELETE FROM log_outbox');
$db->prepare('INSERT INTO log_outbox (stream, entry_id, area, channel, nsfw, digest, created, due) VALUES (?, ?, ?, ?, 1, 0, ?, 0)')->execute(['event', (int)$one("SELECT MAX(id) FROM event_log WHERE nsfw = 1"), 'nsfw', $CH_N, time()]);
$got = []; log_send_due(100, function (array $d) use (&$got) { $got[] = $d; });
t(!$got && (int)$one('SELECT sent FROM log_outbox') === -1, 'Not-Aus: bereits eingereihte 18+-Einträge werden verworfen, nicht gesendet');
set_setting('discord_nsfw_off', '');
$db->exec('DELETE FROM log_outbox');
// noch nicht fällige (gesammelte) und wartende 18+-Einträge: Not-Aus verwirft auch sie, nicht erst bei Fälligkeit
log_event('nsfw', 'Verified 18+ entzogen', ['actor' => 'mod', 'target' => 'usr_x', 'level' => 'warn']);
$db->exec('UPDATE log_outbox SET due = ' . (time() + 3600));
set_setting('discord_nsfw_off', '1');
log_send_due(100, function () {});
t((int)$one('SELECT COUNT(*) FROM log_outbox WHERE nsfw = 1 AND sent = 0') === 0 && (int)$one("SELECT COUNT(*) FROM log_outbox WHERE nsfw = 1 AND err = 'Not-Aus'") >= 1, 'Not-Aus: auch noch nicht fällige 18+-Einträge werden verworfen');
set_setting('discord_nsfw_off', '');
$db->exec('DELETE FROM log_outbox');
log_event('nsfw', 'Verified 18+ entzogen', ['actor' => 'mod', 'target' => 'usr_x', 'level' => 'warn']);
$db->exec('UPDATE log_outbox SET due = 0');
$db->exec("UPDATE log_outbox SET sent = 1 WHERE channel <> '$CH_N'");
$got = []; log_send_due(100, function (array $d) use (&$got) { $got[] = $d; });
t(count($got) === 1 && $got[0]['entries'][0]['action'] === '🔞 ***' && $got[0]['entries'][0]['klartext']['action'] === 'Verified 18+ entzogen', 'nach Not-Aus wieder normal');
// Not-Aus mitten im Lauf (anderer Prozess setzt ihn): vor jedem 18+-Paket frisch geprüft
$db->exec('DELETE FROM log_outbox');
log_event('system', 'Dienst neu gestartet', ['level' => 'error', 'actor' => 'root']);
log_event('nsfw', 'Verified 18+ entzogen', ['actor' => 'mod', 'target' => 'usr_y', 'level' => 'warn']);
$db->exec('UPDATE log_outbox SET due = 0');
$got = []; log_send_due(100, function (array $d) use (&$got, $db) { $got[] = $d; $db->prepare('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value')->execute(['discord_nsfw_off', '1']); });
t(count($got) === 1 && !$got[0]['nsfw'] && (int)$one('SELECT COUNT(*) FROM log_outbox WHERE nsfw = 1 AND sent = 0') === 0, 'Not-Aus während des Versands (frisch aus der Datenbank): kein 18+-Paket mehr');
set_setting('discord_nsfw_off', '');
// Klartext-Inhalt: „detail“ nur bei geprüften Vorgängen – nie Nachweis-Notizen, Ausweis-Prüfung, Antworten, Melder
$ke = fn(string $a, string $d) => log_discord_entry(['ts' => 1, 'area' => 'nsfw', 'action' => $a, 'actor' => 'mod', 'target' => 'usr_z', 'result' => 'ok', 'level' => 'warn', 'detail' => $d, 'nsfw' => 1])['klartext'];
t($ke('Nexus: 18+ manuell vergeben (Besitzerin)', '30 Tage · Notiz: persönlich bekannt')['detail'] === '' && $ke('Konto: 18+ entzogen', 'Grund privat')['detail'] === ''
    && $ke('Ausweis-Prüfung: abgelehnt', 'Konto #3 · Grund')['detail'] === '' && $ke('18++-Antrag abgelehnt', 'Antwort')['detail'] === '' && $ke('18+-Vorlagen: Hinweis auf Minderjährige', 'gemeldet von usr_q')['detail'] === ''
    && $ke('Nexus: 18+ manuell vergeben (Besitzerin)', 'x')['target'] === 'usr_z', '🔞 Klartext: Notizen/Begründungen/Melder nie (Aktion, wer, Ziel bleiben)');
t($ke('Ghost18: Spielzeug-Höchststärke', '50 % → 80 %')['detail'] === '50 % → 80 %' && $ke('Telegram 18+: freigeschaltet', '4 h')['detail'] === '4 h', '🔞 Klartext: geprüfte Vorgänge mit Einzelheiten (Zahlen, Schalter)');
// 18+-Kanal geändert oder geleert: Wartendes für den alten Kanal wird verworfen, nie gesendet
$db->exec('DELETE FROM log_outbox');
log_event('nsfw', 'Ghost18: eingeschaltet', ['actor' => 'mod', 'level' => 'warn']);
$db->exec('UPDATE log_outbox SET due = ' . (time() + 3600));
test_2fa_session($owner); $O = user_load($owner);
log_discord_save($LS + ['nsfw_channel' => '666666666666666666'], $O);
t((int)$one("SELECT COUNT(*) FROM log_outbox WHERE nsfw = 1 AND sent = 0 AND channel = '$CH_N'") === 0 && (int)$one("SELECT COUNT(*) FROM log_outbox WHERE err = '18+-Kanal geändert'") >= 1, '18+-Kanal gewechselt: Wartendes für den alten Kanal verworfen');
log_event('nsfw', 'Ghost18: eingeschaltet', ['actor' => 'mod', 'level' => 'warn']);
test_2fa_session($sm); $SM = user_load($sm);
log_discord_save($LS + ['nsfw_channel' => ''], $SM);
$db->exec('UPDATE log_outbox SET due = 0');
$got = []; log_send_due(100, function (array $d) use (&$got) { $got[] = $d; });
t(log_discord_conf()['nsfw_channel'] === '' && !array_filter($got, fn($d) => $d['nsfw']) && (int)$one('SELECT COUNT(*) FROM log_outbox WHERE nsfw = 1 AND sent = 0') === 0, '18+-Kanal geleert (geht ohne 18+-Recht): nichts Wartendes wird mehr gesendet');
$_SESSION['auth'] = null; current_user(true);

// ---------- Ansichten (Ausgabe ohne Fehler) ----------
$_GET = ['ban' => (string)$B1]; $_SESSION['auth'] = null;
ob_start(); try { admin_bans_view(); $html = ob_get_clean(); } catch (Throwable $e) { ob_end_clean(); $html = 'ERR ' . $e->getMessage(); }
t(strpos($html, 'Bann #' . $B1) !== false && strpos($html, 'Null-Toleranz') !== false && strpos($html, 'Wiederherstellung in Mastodon') !== false && strpos($html, 'ERR ') !== 0, 'Zentrale „🚫 Banne“: Liste, Detail, Hinweis zur Mastodon-Löschung');
$_GET = [];
ob_start(); try { admin_logs_view('events'); admin_logs_view('adminaudit'); admin_logs_send_view(); $html = ob_get_clean(); } catch (Throwable $e) { ob_end_clean(); $html = 'ERR ' . $e->getMessage(); }
t(strpos($html, 'Ereignis-Log') !== false && strpos($html, 'Prüfsummen-Kette') !== false && strpos($html, '18+-Kanal') !== false && strpos($html, 'ERR ') !== 0, 'Zentrale: Ereignis-Log, Audit-Log (mit Kettenprüfung), Logs → Discord');
// ---------- Gameserver-Anträge × Bann (Besitzerin 2026-12-12): gebannte Konten verlieren im Soll-Stand der Panel-Grenzen das Recht → Server gesperrt; Bann vorbei → frei ----------
require_once $root . '/inc/modules/pellimits.php';
$gsU = auth_create('gs' . $sfx, $PW, $rUser, 'GS');
gsa_insert($gsU, 'gameserver', 'genehmigt', 'genehmigt', 'Minecraft', 'antrag', time()); gsa_sync_role($gsU);
$pxs = fn() => json_decode(json_encode(plim_export('')), true)['users'][(string)$gsU] ?? null;
t($pxs() === ['genehmigt', 'mitglied'], 'Panel-Soll-Stand: genehmigtes Konto mit Stufe „genehmigt“');
$gsb = ban_create($M, ['who' => '#' . $gsU, 'reason' => 'Testbann Panel', 'kind' => 'temp', 'preset' => '1h', 'category' => 'spam']);
t($pxs() === null && gsa_active($gsU, 'gameserver') && $db->query('SELECT active FROM users WHERE id = ' . $gsU)->fetchColumn() == 0, 'zeitlicher Bann: Konto fehlt im Soll-Stand (→ Abgleich sperrt die Server, löscht nie), Genehmigung bleibt');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$gsU]);
t($pxs() === null, 'Bann zählt auch bei active = 1 (eigene Prüfung gegen den Bann)');
ban_lift($M, $gsb, 'Bann beendet');
t($pxs() === ['genehmigt', 'mitglied'], 'Bann aufgehoben: Konto wieder im Soll-Stand (Server werden wieder freigegeben, solange die Genehmigung gilt)');
$gsb2 = ban_create($M, ['who' => '#' . $gsU, 'reason' => 'Testbann Zwei', 'kind' => 'perm', 'category' => 'spam']);
t((bool)gsa_user_block(user_load($gsU)), 'gebanntes Konto: keine neuen Anträge');
ban_lift($M, $gsb2, 'Test');

$bp = (string)file_get_contents($root . '/bann.php');
t(strpos($bp, 'ban_public(') !== false && strpos($bp, "['note']") === false && strpos($bp, 'same_origin_request()') !== false && strpos($bp, 'nw_rate_over') !== false, 'bann.php: nur öffentliche Angaben, CSRF + Bremse beim Einspruch');

// ---------- Partner-Verbindungen: Bann beendet sie und stoppt ----------
require_once __DIR__ . '/../../inc/modules/nexusplus.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
$GLOBALS['__g18r_live_log'] = [];
$rid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-9999-2222-3333-' . str_pad(dechex(crc32($c . $sfx . random_int(0, 99999))), 12, '0', STR_PAD_LEFT);
$vBan = $rid('a'); $vPartner = $rid('b'); $vOnly = $rid('c'); $vThird = $rid('d');
$pu = auth_create('pl' . $sfx, $PW, $rUser, 'Partnerlink');
vrc_save_account($pu, ['id' => $vBan, 'displayName' => 'PL'], ['auth' => 'x']);
$boxes = [];
foreach ([$vBan, $vPartner, $vOnly] as $v) { $boxes[$v] = tb_file(tb_hash($v)); tb_with($boxes[$v], function (array &$d) { $d = ['msgs' => []]; }); }
$stops = function (string $v) use (&$boxes): array { $raw = (string)@file_get_contents($boxes[$v]); $d = json_decode(substr($raw, strlen(TB_GUARD)), true) ?: [];
    return array_values(array_filter(array_map(fn($m) => json_decode($m['m'], true), $d['msgs'] ?? []), fn($m) => ($m['c'] ?? '') === 'stop')); };
$mkl = function (string $owner, string $partner, string $status = 'active') { $id = bin2hex(random_bytes(10));
    nc_db()->prepare("INSERT INTO toy_links (id, owner, partner, cap, patterns, surprise, limits, safeword, status, accepted, created, expires) VALUES (?, ?, ?, 50, '[]', 0, '', 'rot', ?, 1, ?, ?)")->execute([$id, $owner, $partner, $status, time(), time() + 3600]); return $id; };
$lst = function (string $id) { $st = nc_db()->prepare('SELECT status FROM toy_links WHERE id = ?'); $st->execute([$id]); $v = $st->fetchColumn(); $st->closeCursor(); return $v; };
$l1 = $mkl($vBan, $vPartner); $l2 = $mkl($vPartner, $vBan, 'paused'); $l3 = $mkl($vThird, $vPartner); $l4 = $mkl($vOnly, $vThird);
$mkg = function (int $o, int $p) { $id = bin2hex(random_bytes(10)); site_db()->prepare("INSERT INTO g18_remote_grant (id, owner, partner, basis, cap, status, created, expires, accepted, pub, kid, ended, ended_by) VALUES (?, ?, ?, 'paar', 50, 'aktiv', ?, 0, ?, '', '', 0, 0)")->execute([$id, $o, $p, time(), time()]); return $id; };
$gst = function (string $id) use ($one) { return $one('SELECT status FROM g18_remote_grant WHERE id = ?', [$id]); };
$g1 = $mkg($pu, $oth); $g2 = $mkg($oth, $pu); $g3 = $mkg($oth, $mod);
$pb = ban_create($M, ['who' => '#' . $pu, 'reason' => 'Test Partnerlinks', 'category' => 'spam']);
t($lst($l1) === 'ended' && $lst($l2) === 'ended' && $lst($l3) === 'active' && $lst($l4) === 'active', 'Bann: offene Partner-Links in beiden Rollen beendet, fremde unberührt');
t(count($stops($vBan)) === 1 && count($stops($vPartner)) === 1, 'Bann: Stopp an beide empfangenden Seiten');
t($gst($g1) === 'beendet' && $gst($g2) === 'beendet' && $gst($g3) === 'aktiv' && in_array('stop', array_column($GLOBALS['__g18r_live_log'], 1), true), 'Bann: Fernsteuer-Freigaben beendet und gestoppt');
ban_lift($M, $pb, 'Test Ende');
t($lst($l1) === 'ended' && $gst($g1) === 'beendet', 'Aufheben stellt Verbindungen nicht wieder her');
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, banned) VALUES (?, 'Nur', ?, 0)")->execute([$vOnly, time()]);
ban_create($M, ['vrc' => $vOnly, 'reason' => 'Nur VRChat-ID', 'category' => 'spam']);
t($lst($l4) === 'ended' && count($stops($vOnly)) === 1 && $lst($l3) === 'active', 'Bann nur auf eine VRChat-ID: deren Links beendet und gestoppt');
// beim Bann abgemeldete Geräte bekommen kurz nur noch „Stopp“
$vTok = $rid('e'); nx_account_ensure($vTok, 'Tok', 'Test');
$tok = nx_device_token($vTok, 'PC');
$boxes[$vTok] = tb_file(tb_hash($vTok));
tb_with($boxes[$vTok], function (array &$d) { $d = ['msgs' => [['t' => time(), 'm' => '{"c":"set","geheim":1}']]]; });
ban_create($M, ['vrc' => $vTok, 'reason' => 'Stopp-Frist prüfen', 'category' => 'spam']);
t(ban_stop_vid($tok) === $vTok && ban_stop_vid(str_repeat('0', 64)) === '', 'Vormerkung nur für die beim Bann entfernten Token');
file_put_contents($tmp . '/cfg.json', json_encode($GLOBALS['__db_cfg'] ?? null));
file_put_contents($tmp . '/router.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . '); require "toyrelay.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$poll = function (string $a, array $body) use ($port): array { $ch = curl_init('http://127.0.0.1:' . $port . '/toyrelay.php?a=' . $a);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return [$c, json_decode($r, true) ?: [], $r]; };
$body = ['token' => $tok, 'to' => tb_hash($vTok), 'key' => str_repeat('k', 40)];
[$c, $j, $raw] = $poll('poll', $body);
$m = json_decode((string)($j['msgs'][0] ?? ''), true);
t($c === 200 && count($j['msgs']) === 1 && $m['c'] === 'stop' && $m['from'] === $vTok && $m['to'] === $vTok && !str_contains($raw, 'geheim'), 'toyrelay: abgemeldetes Gerät bekommt ausschließlich „Stopp“');
t($poll('send', $body + ['msg' => '{"c":"set"}'])[0] === 401 && $poll('who', $body)[0] === 403 && $poll('poll', ['to' => tb_hash($vPartner)] + $body)[0] === 401, 'toyrelay: nichts anderes (senden, fremder Briefkasten)');
nx_db()->prepare('UPDATE nexus_ban_stops SET expires = ? WHERE vrc_id = ?')->execute([time() - 1, $vTok]);
t($poll('poll', $body)[0] === 401, 'toyrelay: nach der Frist wie bisher 401');
proc_terminate($srv); proc_close($srv);
foreach ($boxes as $b) @unlink($b);

echo "\nbans_test ($engine): " . ($n - $fails) . "/$n ok\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
