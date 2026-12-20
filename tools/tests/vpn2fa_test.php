<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Stand 2026-12-19 (Besitzerin): #115 entfällt – GhostVPN ersetzt die Login-2FA nicht mehr; die Zentrale fragt nichts erneut ab. Getestet werden
 * die Peer-Erkennung (vpn_2fa_peer, weiter für das 🔞-Tor) und die neue GhostVPN-Pflicht (Wand: Lockdown / Modus / Rolle, nur ab Admin).
 * Früher: 🛡 #115 „Generell wo 2FA im Admin ist, soll via VPN übersprungen werden“ (Besitzerin 2026-12-18) – EINE Stelle vpn_2fa_peer() in
 * inc/modules/ghostvpn.php, verwendet von sv_stepup/sv_stepup_ok/sv_stepup_fields (inc/admin/server_tab.php) und twofa_fresh_ok/twofa_floor_reason
 * (inc/core/twofa.php). Eigener Peer → Code übersprungen (Passwort bleibt); fremder/entzogener Peer, fremde IP, CLI, Kopf-Spoofing → nie;
 * Ausnahmen 2FA-Einstellungen + GhostVPN senken + RootAdmin/SuperAdmin vergeben/entziehen (Besitzerin 2026-12-19) → echte 2FA; 🔞-Räume nach Not-Aus nur die Besitzerin über ihr Gerät; Audit. Nur Attrappen.
 *   php tools/tests/vpn2fa_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/vpn2fa_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnv2f-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
define('VPN_JSON_TRUST_TEST', 1);
define('VPN_SPOOL', $tmp . '/spool');
define('VPN_LOCKDOWN_FILE', $tmp . '/lockdown.json');
define('VPN_FRONT_FILE', $tmp . '/front.key');   // Nachweis „über nginx“ (Attrappe wie vom Root-Script)
$FRONT = bin2hex(random_bytes(32)); file_put_contents(VPN_FRONT_FILE, $FRONT . "\n");
$PUBLIC = '203.0.113.88';
$_SERVER['REMOTE_ADDR'] = $PUBLIC;
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/roles_tab.php';
require_once __DIR__ . '/../../inc/admin/darkroom_card.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$audits = fn(string $like) => (int)$one('SELECT COUNT(*) FROM audit_log WHERE action LIKE ?', [$like]);
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false, 'approvers' => ['state' => 'aus', 'count' => 0, 'fps' => [], 'error' => '']]));
set_setting('discord_nsfw_off', ''); set_setting('vpn_modus', 'hinweis');

// ---------- Konten + Peers ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('v2fown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $O]);
$R = auth_create('v2froot' . $sfx, $PW, 1, 'RootAdmin');
$R2 = auth_create('v2fzwei' . $sfx, $PW, 1, 'RootAdmin 2');
foreach ([$O, $R, $R2] as $id) totp_enable($id, $SECRET);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($O)['username'] . "\n" . user_load($R)['username'] . "\n" . user_load($R2)['username'] . "\n");
$pub = fn(string $c) => substr(base64_encode(str_repeat($c, 32)), 0, 42) . 'A=';
$P_R = $pub('r'); $P_R2 = $pub('s'); $P_O = $pub('o'); $P_X = $pub('x');
file_put_contents(VPN_JSON, json_encode(['v' => 1, 'installed' => true, 'time' => time(), 'port' => 51820, 'endpoint' => 'site.test:51820', 'peers' => [
    ['name' => 'root-pc', 'konto_id' => $R, 'konto' => 'r', 'ip4' => '10.77.0.20', 'ip6' => '', 'profil' => 'split', 'pub' => $P_R, 'created' => time(), 'handshake' => time()],
    ['name' => 'zwei-pc', 'konto_id' => $R2, 'konto' => 'r2', 'ip4' => '10.77.0.21', 'ip6' => '', 'profil' => 'split', 'pub' => $P_R2, 'created' => time(), 'handshake' => time()],
    ['name' => 'owner-pc', 'konto_id' => $O, 'konto' => 'o', 'ip4' => '10.77.0.22', 'ip6' => '', 'profil' => 'split', 'pub' => $P_O, 'created' => time(), 'handshake' => time()],
    ['name' => 'alt-pc', 'konto_id' => $R, 'konto' => 'r', 'ip4' => '10.77.0.23', 'ip6' => '', 'profil' => 'split', 'pub' => $P_X, 'created' => time(), 'handshake' => 0],
]]));
vpn_state(true);
$db->prepare('INSERT INTO vpn_entzug (pub, name, konto_id, by_uid, ts) VALUES (?, ?, ?, ?, ?)')->execute([$P_X, 'alt-pc', $R, $O, time()]);   // entzogen
$GLOBALS['__vpn_nomemo'] = 1;
$u = fn(int $id) => user_load($id);
$web = function (int $uid, string $ip) use ($FRONT) { $GLOBALS['__vpn_web'] = 1; $_SESSION['auth']['uid'] = $uid; foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $k) unset($_SERVER[$k]); $_SERVER['REMOTE_ADDR'] = $ip;
    $_SERVER['HTTP_X_REAL_IP'] = $ip; $_SERVER['HTTP_X_GN_FRONT'] = $FRONT; };   // wie hinter nginx (X-Real-IP + Nachweis X-GN-Front)
$reset = function () { test_2fa_off(); site_db()->exec('DELETE FROM login_attempts'); };

// ---------- EINE Stelle ----------
$web($R, '10.77.0.20');
t(vpn_counts_as_2fa($u($R)) && vpn_2fa_peer($u($R))['name'] === 'root-pc', 'eigener aktiver Peer → zählt als zweiter Faktor (' . $engine . ')');
t(!vpn_counts_as_2fa($u($R), '2fa') && !vpn_counts_as_2fa($u($R), 'vpn') && !vpn_counts_as_2fa($u($R), true), 'Ausnahmen (2FA-Einstellungen, GhostVPN; true) → nie');
$web($R, '10.77.0.21'); t(!vpn_counts_as_2fa($u($R)), 'fremder Peer (anderes Konto) → nie');
$web($R, '10.77.0.23'); t(!vpn_counts_as_2fa($u($R)), 'widerrufener Peer → nie');
$web($R, '10.77.0.99'); t(!vpn_counts_as_2fa($u($R)), 'IP im VPN-Bereich ohne Peer → nie');
$web($R, $PUBLIC); t(!vpn_counts_as_2fa($u($R)), 'IP außerhalb des Bereichs → nie');
$web($R, $PUBLIC); $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.77.0.20'; t(!vpn_counts_as_2fa($u($R)), 'X-Forwarded-For mit VPN-Adresse → nie (nur REMOTE_ADDR)');
$web($R, '10.77.0.20'); $_SERVER['HTTP_X_REAL_IP'] = '198.51.100.1'; t(!vpn_counts_as_2fa($u($R)), 'abweichender X-Real-IP → nie');
$web($R, '10.77.0.20'); unset($_SERVER['HTTP_X_GN_FRONT']); t(!vpn_counts_as_2fa($u($R)) && !sv_stepup_ok($u($R)), 'Apache direkt (ohne Nachweis X-GN-Front von nginx), X-Forwarded-For/X-Real-IP passend gesetzt → nie');
$web($R, '10.77.0.20'); $_SERVER['HTTP_X_GN_FRONT'] = str_repeat('f', 64); t(!vpn_counts_as_2fa($u($R)), 'falscher Nachweis → nie');
$web($R, '10.77.0.20'); unset($GLOBALS['__vpn_web']); t(!vpn_counts_as_2fa($u($R)), 'CLI-Kontext → nie');

// ---------- 2026-12-19 (Besitzerin): keine erneute Abfrage mehr – GhostVPN ersetzt die Login-2FA NICHT (#115 entfällt) ----------
$web($R, '10.77.0.20'); auth_start_session($u($R)); current_user(true); $reset();
t(!sv_stepup_ok($u($R)) && !twofa_fresh_ok($u($R)) && throws(fn() => sv_stepup($u($R), $PW, ''), '/neu anmelden/') && empty($_SESSION['sv_stepup']),
    'eigenes GhostVPN-Gerät + Passwort ohne 2FA-Anmeldung → gesperrt (VPN ersetzt die Login-2FA nicht)');
t(!roles_root_session($u($R)) && !roles_is_owner($u($R)), 'RootAdmin über VPN, aber ohne 2FA-Anmeldung → keine RootAdmin-Freiheiten');
test_2fa_session($R);
t(sv_stepup_ok($u($R)) && twofa_fresh_ok($u($R)) && roles_root_session($u($R)), 'mit 2FA-Anmeldung: frei (egal ob über VPN)');
$web($R, $PUBLIC);
t(sv_stepup_ok($u($R)) && roles_root_session($u($R)) && !vpn_wall_blocks($u($R)), '👑 Hauptregel: RootAdmin ohne VPN (Wand Standard aus) – keine Hürde');

// ---------- 🛡 GhostVPN-Pflicht (Wand): Standard aus; an bei Lockdown, Modus „Pflicht“ oder als Pflicht einer Rolle – für alle ab Admin ----------
set_setting('vpn_modus', 'hinweis'); set_setting('gn_lockdown', '0');
$M = auth_create('v2fmit' . $sfx, $PW, 2); totp_enable($M, $SECRET);   // Mitglied ohne Rechte der Zentrale
$AD = auth_create('v2fadm' . $sfx, $PW, 1, 'Admin'); totp_enable($AD, $SECRET);   // Admin (Systemrolle), kein RootAdmin, ohne VPN-Gerät
$web($AD, $PUBLIC); test_2fa_session($AD);
t(!vpn_wall_blocks($u($AD)) && sv_stepup_ok($u($AD)) && twofa_admin_gate($u($AD), 'overview', '') === '', 'Standard: Wand aus – Admin ohne VPN kommt mit 2FA-Anmeldung in die Zentrale');
$a0 = $audits('Rollenrechte geändert');
set_setting('gn_lockdown', '1');
t(vpn_lockdown_on() && vpn_wall_blocks($u($AD)) && !sv_stepup_ok($u($AD)) && twofa_admin_gate($u($AD), 'overview', '') === 'vpn' && twofa_admin_gate($u($AD), '', 'logout') === ''
    && str_contains(twofa_admin_reason($u($AD)), 'GhostVPN'), 'Lockdown: Admin ohne eigenes Gerät → Zentrale gesperrt (nur Abmelden), Grund GhostVPN');
$web($R, $PUBLIC); test_2fa_session($R);
t(vpn_wall_blocks($u($R)) && !roles_root_session($u($R)) && twofa_admin_gate($u($R), 'overview', '') === 'vpn', 'Lockdown gilt auch für RootAdmin ohne Gerät');
$web($R, '10.77.0.20'); test_2fa_session($R);
t(!vpn_wall_blocks($u($R)) && roles_root_session($u($R)) && sv_stepup_ok($u($R)), 'Lockdown + eigenes GhostVPN-Gerät → frei');
$web($M, $PUBLIC); test_2fa_session($M);
t(!vpn_wall_blocks($u($M)), 'Nicht-Admins betrifft die Wand nie');
$web($O, $PUBLIC); test_2fa_session($O);
t(!vpn_wall_blocks($u($O)), 'die Besitzerin wird nie ausgesperrt');
set_setting('gn_lockdown', '0');
$web($AD, $PUBLIC); test_2fa_session($AD);
@unlink(VPN_LOCKDOWN_FILE);
t(!vpn_lockdown_on() && !vpn_wall_blocks($u($AD)), 'lockdown.json fehlt → Lockdown aus');
file_put_contents(VPN_LOCKDOWN_FILE, '{"v":1,"aktiv":false,"seit":0,"bestaetigt":0,"vpn_wand":false,"time":1}' . "\n");
t(!vpn_lockdown_on() && !vpn_wall_blocks($u($AD)), 'lockdown.json „aktiv“: false → aus');
file_put_contents(VPN_LOCKDOWN_FILE, '{"v":1,"aktiv":true,"seit":1,"bestaetigt":0,"vpn_wand":true,"time":1}' . "\n");
t(vpn_lockdown_on() && vpn_wall_blocks($u($AD)) && vpn_wall_kind($u($AD)) === 'lockdown', 'lockdown.json des Root-Scripts „aktiv“: true → Wand an');
set_setting('vpn_wand_bis', (string)(time() + 3600));
t(vpn_wall_blocks($u($AD)), 'Lockdown geht dem Notfall „Wand aus“ vor');
set_setting('vpn_wand_bis', '0');
foreach (['{kaputt', '{"v":2,"aktiv":false}', '{"v":1,"aktiv":"nein"}', '{"v":1}', ''] as $bad) {
    file_put_contents(VPN_LOCKDOWN_FILE, $bad);
    t(vpn_lockdown_on(), 'kaputte lockdown.json (' . ($bad === '' ? 'leer' : $bad) . ') → Lockdown an (fail closed)');
}
@unlink(VPN_LOCKDOWN_FILE);
if (@symlink($tmp . '/gibtsnicht', VPN_LOCKDOWN_FILE)) { t(vpn_lockdown_on(), 'lockdown.json als Symlink → an (fail closed)'); @unlink(VPN_LOCKDOWN_FILE); }
@mkdir(VPN_LOCKDOWN_FILE);
t(vpn_lockdown_on(), 'lockdown.json ist ein Ordner → an (fail closed)');
@rmdir(VPN_LOCKDOWN_FILE);
t(!vpn_lockdown_on(), 'danach wieder aus');
set_setting('vpn_modus', 'pflicht');
t(vpn_wall_blocks($u($AD)) && vpn_wall_kind($u($AD)) === 'modus', 'Modus „Pflicht“ → Wand für alle ab Admin');
set_setting('vpn_wand_bis', (string)(time() + 3600));
t(!vpn_wall_blocks($u($AD)), 'Notfall „Wand aus“ (3FA) läuft → keine Wand');
set_setting('vpn_wand_bis', '0'); set_setting('vpn_modus', 'hinweis');
t(!vpn_wall_blocks($u($AD)), 'Modus „Hinweis“ → aus');
// Pflicht je Rolle (Häkchen im Rollen-Editor): setzt, wer Rollen verwalten darf; nur Mitglieder dieser Rolle mit Rechten der Zentrale
$RP = (int)$db->query("SELECT id FROM roles WHERE is_system = 0 AND kind = 'normal' ORDER BY id LIMIT 1")->fetchColumn();
$db->prepare("INSERT INTO roles (name, kind, position) VALUES (?, 'normal', 50)")->execute(['VPN-Team ' . $sfx]); $RV = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$RV, 'admin.access']);
$OW = $u($O); test_2fa_session($O);
roles_set_perms($OW, $RV, ['admin.access', VPN_PERM_PFLICHT]);
t(in_array(VPN_PERM_PFLICHT, roles_raw_perms($RV), true) && $audits('Rollenrechte geändert') > $a0, 'Häkchen „GhostVPN-Pflicht“ an der Rolle gesetzt (protokolliert)');
$V = auth_create('v2fvpn' . $sfx, $PW, $RV); totp_enable($V, $SECRET);
$web($V, $PUBLIC); test_2fa_session($V);
t(vpn_wall_blocks($u($V)) && vpn_wall_kind($u($V)) === 'rolle' && twofa_admin_gate($u($V), 'overview', '') === 'vpn', 'Rolle mit Pflicht: Mitglied mit Rechten der Zentrale ohne Gerät → gesperrt');
$web($AD, $PUBLIC); test_2fa_session($AD);
t(!vpn_wall_blocks($u($AD)), 'andere Admins (ohne diese Rolle) nicht betroffen');
t(!vpn_role_pflicht($R) && !vpn_role_pflicht($AD), 'RootAdmin/Systemrolle bekommen die Pflicht nie über „alle Rechte“ (nur das Häkchen an der Rolle zählt)');
// Besitzerin 2026-12-20: ENTFERNEN nur die Besitzerin – nicht RootAdmin, nicht Admins (alle Wege, protokolliert)
$web($R, '10.77.0.20'); test_2fa_session($R); $uR = $u($R);
$d0 = $audits('Rolle: Aktion verweigert');
t(roles_root_session($uR) && throws(fn() => roles_set_perms($uR, $RV, ['admin.access']), '/nur die Besitzerin/') && in_array(VPN_PERM_PFLICHT, roles_raw_perms($RV), true)
    && $audits('Rolle: Aktion verweigert') === $d0 + 1, 'RootAdmin entfernt das Häkchen → abgelehnt + Audit');
$db->prepare("INSERT INTO roles (name, kind, position) VALUES (?, 'normal', 49)")->execute(['Leer ' . $sfx]); $RL = (int)$db->lastInsertId();
roles_copy_perms($uR, $RV, $RL);
t(in_array(VPN_PERM_PFLICHT, roles_raw_perms($RV), true), '„Rechte kopieren“ von einer Rolle ohne Pflicht: Pflicht bleibt');
t(throws(fn() => roles_delete($uR, $RV), '/nur die Besitzerin/') && role_row($RV) !== null, 'Rolle mit Pflicht löschen (RootAdmin) → abgelehnt');
$web($AD, $PUBLIC); test_2fa_session($AD);
$db->prepare("INSERT INTO roles (name, kind, position) VALUES (?, 'normal', 2)")->execute(['VPN-Unten ' . $sfx]); $RU = (int)$db->lastInsertId();
roles_set_perms($uR, $RU, [VPN_PERM_PFLICHT]);
t(in_array(VPN_PERM_PFLICHT, roles_raw_perms($RU), true), 'RootAdmin SETZT das Häkchen (erlaubt)');
t(throws(fn() => roles_set_perms($u($AD), $RU, []), '/nur die Besitzerin/') && in_array(VPN_PERM_PFLICHT, roles_raw_perms($RU), true), 'Admin (Rollen verwalten) entfernt das Häkchen → abgelehnt');
$web($R, '10.77.0.20'); test_2fa_session($R);
$RD2 = roles_duplicate($uR, $RV);
t(in_array(VPN_PERM_PFLICHT, roles_raw_perms($RD2), true), 'Duplikat behält die Pflicht');
$web($O, $PUBLIC); test_2fa_session($O);
roles_delete($u($O), $RD2);
t(role_row($RD2) === null, 'die Besitzerin löscht eine Rolle mit Pflicht');
roles_set_perms($OW, $RV, ['admin.access']); roles_set_perms($OW, $RU, []);
$web($V, $PUBLIC); test_2fa_session($V);
t(!vpn_wall_blocks($u($V)), 'Häkchen weg (durch die Besitzerin) → frei');

unset($GLOBALS['__vpn_web'], $GLOBALS['__vpn_nomemo']);
echo "\n" . ($n - $fails) . "/$n Tests ok ($engine)\n";
exit($fails ? 1 : 0);
