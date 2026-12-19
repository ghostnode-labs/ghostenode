<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 18+-Moderator (Recht adult.moderate, Besitzerin 2026-12-19) und die Hauptregel „RootAdmin = keine Limits … nur Login-Schutz“.
 * Vergeben/entziehen nur RootAdmin (und die Besitzerin) – serverseitig in roles_set_perms/roles_assign/roles_remove, protokolliert; nie über
 * Systemrollen, Einladungen oder die Registrierung. Wirkt nur mit eigenem gültigem Verified 18+ (automatisch oder manuell durch die Besitzerin,
 * v18_valid_uid) und ohne Not-Aus; läuft die manuelle Freigabe ab, wirkt das Recht sofort nicht mehr. Nur Attrappen.
 *   php tools/tests/adultmod_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/adultmod_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$tmp = sys_get_temp_dir() . '/gnamod-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.64';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/nexus_tabs.php';
require_once __DIR__ . '/../../inc/modules/age18acc.php';
require_once __DIR__ . '/../../inc/modules/chat18.php';
require_once __DIR__ . '/../../inc/modules/regeln.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$audits = fn(string $a) => (int)$one('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$a]);
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false, 'approvers' => ['state' => 'aus', 'count' => 0, 'fps' => [], 'error' => '']]));

$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3));
$owner = auth_account(); if (!$owner) { auth_create('amown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$A2 = auth_create('amadm' . $sfx, $PW, 1, 'Admin');          // Systemrolle Admin: alle Rechte – außer 18+-Moderator
$S = auth_create('amroot' . $sfx, $PW, 1, 'RootAdmin');      // Server-Liste
$MOD = auth_create('ammod' . $sfx, $PW, 2, 'Moderatorin');   // Mitglied, wird 18+-Moderatorin
$X = auth_create('amx' . $sfx, $PW, 2, 'Mitglied');
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($S)['username'] . "\n");
$u = fn(int $id) => user_load($id);
$db->prepare("INSERT INTO roles (name, description, color, kind, position) VALUES (?, '', '#38d5e6', 'normal', 3)")->execute(['18+-Moderator ' . $sfx]);
$RM = (int)$db->lastInsertId();

// ---------- Recht und Grundregeln ----------
t(isset(PERMISSIONS['adult.moderate'], ROLE_PERM_TITLES['adult.moderate']) && ROLE_PERM_TITLES['adult.moderate'] === '🔞 18+-Moderator'
    && in_array('adult.moderate', ROLE_ROOT_GRANT_PERMS, true) && in_array('adult.moderate', ROLE_NSFW_PERMS, true), 'Recht „🔞 18+-Moderator“ (adult.moderate) – nur RootAdmin vergibt, nie über „Verified 18+“ (' . $engine . ')');
t(!in_array('adult.moderate', role_permissions(1, true), true) && !in_array('adult.moderate', $u($A2)['permissions'], true), 'Systemrolle Admin bekommt es nie automatisch');
t(in_array('adult.moderate', $u($S)['permissions'], true) && in_array('adult.moderate', $u($O)['permissions'], true), 'RootAdmin (alle Rechte) und die Besitzerin haben es');
t(!in_array('adult.moderate', roles_guest_permissions(true), true) && !array_key_exists('adult.moderate', roles_access_perms()), 'nie für Gäste, nie im Reiter „Zugang“');

// ---------- Vergeben/entziehen nur RootAdmin (serverseitig, protokolliert) ----------
$d0 = $audits('Rolle: Aktion verweigert');
t(!roles_can_grant($u($S), 'adult.moderate'), 'RootAdmin ohne eigene 2FA-Web-Sitzung (Name auf der Liste reicht nicht) → darf 18+-Moderator nicht vergeben');
test_2fa_session($S);
t(!roles_can_grant($u($A2), 'adult.moderate') && roles_can_grant($u($S), 'adult.moderate') && roles_can_grant($u($O), 'adult.moderate'), 'roles_can_grant: Admin nein, RootAdmin (2FA-Sitzung) und Besitzerin ja');
$GLOBALS['__log_admin_ctx'] = true;
t(!roles_root_grant_ok($u($S)) && roles_root_grant_ok($u($O)), 'über die Admin-App: RootAdmin nein, Besitzerin ja');
unset($GLOBALS['__log_admin_ctx']);
t(throws(fn() => roles_set_perms($u($A2), $RM, ['adult.moderate']), '/nur RootAdmin/') && !in_array('adult.moderate', roles_raw_perms($RM), true) && $audits('Rolle: Aktion verweigert') === $d0 + 1,
    'Admin (alle Rechte, Rollen verwalten) fügt 18+-Moderator hinzu → abgelehnt + Audit');
$g0 = $audits('Rollenrechte geändert');
roles_set_perms($u($S), $RM, ['adult.moderate', 'calendar.private']);
t(in_array('adult.moderate', roles_raw_perms($RM), true) && $audits('Rollenrechte geändert') === $g0 + 1, 'RootAdmin setzt 18+-Moderator an der Rolle (Audit)');
roles_set_perms($u($A2), $RM, ['calendar.private', 'links.edit']);
t(in_array('adult.moderate', roles_raw_perms($RM), true) && in_array('links.edit', roles_raw_perms($RM), true), 'Admin bearbeitet die Rolle: 18+-Moderator bleibt (Abwahl ohne RootAdmin wirkungslos)');
$d1 = $audits('Rolle: Aktion verweigert');
t(throws(fn() => roles_assign($u($A2), $MOD, $RM), '/nur RootAdmin/') && !in_array($RM, $u($MOD)['role_ids'], true) && $audits('Rolle: Aktion verweigert') === $d1 + 1, 'Admin vergibt die Rolle → abgelehnt + Audit');
t(throws(fn() => roles_assign($u($A2), $A2, $RM), '/nur RootAdmin/'), 'Selbstvergabe durch Admin → abgelehnt');
t(roles_assign_why($u($A2), $u($MOD), role_row($RM)) !== '' && !in_array($RM, array_map(fn($r) => (int)$r['id'], roles_assignable_for($u($A2), $u($MOD))), true), 'Rolle erscheint für Admins nicht im ＋-Menü');
roles_assign($u($S), $MOD, $RM);
t(in_array($RM, $u($MOD)['role_ids'], true) && in_array('adult.moderate', $u($MOD)['permissions'], true), 'RootAdmin vergibt die Rolle');
t(throws(fn() => roles_remove($u($A2), $MOD, $RM), '/nur RootAdmin/') && in_array($RM, $u($MOD)['role_ids'], true), 'Admin entzieht die Rolle → abgelehnt');
$cp = roles_duplicate($u($A2), $RM);
t(!in_array('adult.moderate', roles_raw_perms($cp), true), 'Admin kopiert die Rolle → Kopie ohne 18+-Moderator');
$RD = roles_duplicate($u($S), $RM);
t(in_array('adult.moderate', roles_raw_perms($RD), true), 'RootAdmin kopiert die Rolle → Kopie mit 18+-Moderator');
t(throws(fn() => roles_delete($u($A2), $RD), '/nur RootAdmin/') && role_row($RD) !== null, 'Admin löscht eine Rolle mit 18+-Moderator (= entziehen) → abgelehnt');
roles_delete($u($S), $RD);
t(role_row($RD) === null, 'RootAdmin löscht sie');
// Einladungen: Rollen mit 18+-Moderator gelten nur aus Einladungen der Besitzerin oder eines (aktuellen) RootAdmins
$inv = fn(string $by) => invite_new($RM, 1, 1, 'Test', $by);
t(invite_find($inv((string)$u($A2)['username'])) === null && invite_find($inv((string)$u($O)['username'])) !== null && invite_find($inv((string)$u($S)['username'])) !== null,
    'Einladung mit 18+-Moderator-Rolle: von Admin ungültig, von Besitzerin und RootAdmin gültig');
$ci = $inv((string)$u($S)['username']);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n");
t(invite_find($ci) === null, 'Einladung eines früheren RootAdmins → ungültig');
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($S)['username'] . "\n");
set_setting('reg_role', (string)$RM);
t(acc_reg_role() === null, 'Registrierung: nie automatisch 18+-Moderator');
set_setting('reg_role', '0');

// ---------- Wirkung: nur mit eigenem gültigem Verified 18+ (automatisch ODER manuell) und ohne Not-Aus ----------
t(!adult_mod_ok($u($MOD)) && !ch18_is_mod($u($MOD)), 'Recht ohne eigenes Verified 18+ → wirkt nicht');
acc18_apply($MOD, 30, 'Persönlich bekannt (Test)', 'Besitzerin (Test)');
t(v18_valid_uid($MOD) && adult_mod_ok($u($MOD)) && ch18_is_mod($u($MOD)), 'manuelle Freigabe der Besitzerin zählt (v18_valid_uid) → wirkt, auch für die 🔞-Räume');
set_setting('discord_nsfw_off', '1');
t(!adult_mod_ok($u($MOD)) && !ch18_is_mod($u($MOD)), 'Not-Aus → wirkt nicht');
set_setting('discord_nsfw_off', '');
t(!adult_mod_ok(['preview' => ['role' => 'x']] + $u($MOD)), '„Ansicht als Rolle“ → nie');
$db->prepare("UPDATE age_manual_acc SET valid_until = ? WHERE user_id = ?")->execute([time() - 1, $MOD]);
t(!v18_valid_uid($MOD) && !adult_mod_ok($u($MOD)) && !ch18_is_mod($u($MOD)), 'manuelle Freigabe abgelaufen → wirkt sofort nicht mehr');
acc18_apply($MOD, 30, 'Persönlich bekannt (Test)', 'Besitzerin (Test)');
t(adult_mod_ok($u($MOD)), 'neue Freigabe → wirkt wieder');
acc18_revoke($u($O), $MOD, 'Test');
t(!adult_mod_ok($u($MOD)), 'Freigabe entzogen → wirkt nicht');
t(!adult_mod_ok($u($X)), 'ohne Recht → nie');

// ---------- 18+-Verwaltung der Zentrale: 2FA-Anmeldung + 18+-Moderator; Besitzerinnen-Aktionen bleiben Besitzerin bzw. RootAdmin ----------
test_2fa_session($A2);
t(throws(fn() => adult_stepup_require($u($A2), [], 'Test'), '/18\+-Moderator/'), 'Admin mit 2FA-Anmeldung, aber ohne 18+-Moderator → abgelehnt');
t(throws(fn() => admin_nexus_age_grant($u($A2), ['vrc_id' => 'usr_00000000-0000-0000-0000-000000000000', 'note' => 'Persönlich bekannt, sicher', 'confirm' => '1', 'days' => '30']), '/Nur die Besitzerin/'),
    'manuelle Verified-18+-Vergabe: Admin → abgelehnt (Besitzerinnen-Bindung bleibt)');
acc18_apply($MOD, 30, 'Persönlich bekannt (Test)', 'Besitzerin (Test)');
test_2fa_session($MOD);
t(adult_mod_ok($u($MOD)) && throws(fn() => acc18_grant($u($MOD), ['uid' => $X, 'note' => 'Persönlich bekannt, sicher', 'confirm' => '1', 'days' => '30']), '/Besitzerin/') && !acc18_row($X),
    '18+-Moderatorin vergibt kein Verified 18+ (nur Besitzerin bzw. RootAdmin)');
t(throws(fn() => rz18_guard($u($MOD), [], 'Test'), '/nur die Besitzerin/'), '🔞-Regeltexte: 18+-Moderatorin → abgelehnt');
test_2fa_session($S);
t(roles_root_session($u($S)) && !adult_mod_ok($u($S)) && throws(fn() => adult_stepup_require($u($S), [], 'Test'), '/Verified 18\+/'),
    'RootAdmin ohne eigenes Verified 18+ → 18+-Verwaltung wirkt nicht (harte Grenze, auch für RootAdmin)');
acc18_apply($S, 183, 'Persönlich bekannt (Test)', 'Besitzerin (Test)');
t(roles_root_session($u($S)) && adult_mod_ok($u($S)) && !throws(fn() => adult_stepup_require($u($S), [], 'Test')) && !throws(fn() => rz18_guard($u($S), [], 'Test')),
    '👑 RootAdmin mit 2FA-Anmeldung und eigenem Verified 18+: 18+-Verwaltung ohne weitere Hürde');
$m = acc18_grant($u($S), ['uid' => $X, 'note' => 'Persönlich bekannt, sicher', 'confirm' => '1', 'days' => '183']);
$r = acc18_row($X);
t(acc18_active($X) && strpos((string)$r['granted_by'], 'RootAdmin') === 0 && (int)$r['valid_until'] <= time() + 183 * 86400 + 5 && $r['note'] === 'Persönlich bekannt, sicher',
    'RootAdmin vergibt Verified 18+ manuell: Notiz, höchstens 183 Tage, „von“ RootAdmin');
t(throws(fn() => acc18_grant($u($S), ['uid' => $MOD, 'note' => 'Persönlich bekannt, sicher', 'confirm' => '1', 'days' => '184'])), '184 Tage → abgelehnt (Höchstwert halbes Jahr)');
test_2fa_off();
t(!roles_root_session($u($S)) && throws(fn() => adult_stepup_require($u($S), [], 'Test'), '/neu anmelden/'), 'RootAdmin ohne 2FA-Anmeldung → keine Freiheiten');
$GLOBALS['__log_admin_ctx'] = true; test_2fa_session($S);
t(!roles_root_session($u($S)) && !acc18_is_owner($u($S)), 'Admin-App/API (kein Login der Zentrale) → RootAdmin zählt nie wie die Besitzerin');
unset($GLOBALS['__log_admin_ctx']);
set_setting('discord_nsfw_off', '1');
test_2fa_session($S);
t(!adult_mod_ok($u($MOD)) && !adult_mod_ok($u($S)) && adult_mod_ok($u($O)), 'Not-Aus: Moderatorin und RootAdmin gesperrt, die Besitzerin nicht');
set_setting('discord_nsfw_off', '');
// Konto der Besitzerin bleibt geschützt (Schutz für Nutzer, kein Limit)
t(roles_user_why($u($S), $u($O)) !== '' && roles_user_why($u($O), $u($O)) === '', 'Konto der Besitzerin bearbeitet auch RootAdmin nicht');

echo "\n" . ($fails ? "✖ $fails von $n fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
