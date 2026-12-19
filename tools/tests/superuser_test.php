<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
require_once __DIR__ . '/lib/rootsrc.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → 🖥 Server → 👑 RootAdmin (inc/admin/superuser_card.php + sv_request in server_tab.php) und das Modell
 * „Server-Code nur für normale Admins – RootAdmin sind frei“ (Besitzerin, 2026-12-05).
 * Nur Mocks: Agent-Ordner, Status und RootAdmin-Liste liegen in einem Wegwerf-Ordner (SV_DIR / SV_SUPERUSERS_FILE), keine echten Konten.
 *   php tools/tests/superuser_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/superuser_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsu-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/core/logs.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
set_setting('server_stepup', '0');
$reqs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$status = fn(bool $otp) => file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => $otp, 'backup' => ['keep_days' => 14]]));
$su = fn(array $names) => file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n" . implode("\n", $names) . "\n");
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['SuT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$login = function (int $uid) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; test_2fa_off(); return current_user(true); };
$stepup = function (bool $on) { $u = current_user(); if ($on) test_2fa_session((int)$u['id']); else test_2fa_off(); };
$tfa = fn(int $uid) => $db->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$uid]);
$pw = 'Test-Passwort-123!';
$r6 = fn(string $p) => $p . bin2hex(random_bytes(3));

// ---------- Konten
$SYSROLE = $mkrole(['system.manage', 'admin.access']);
$owner = auth_account();
if (!$owner) { auth_create($r6('suown'), $pw, 1, 'Besitzerin'); $owner = auth_account(); }
$OWN = (int)$owner['id']; $own = (string)$owner['username']; $tfa($OWN);
$A = auth_create($a = $r6('sua'), $pw, $SYSROLE); $tfa($A);              // RootAdmin
$B = auth_create($b = $r6('Sub'), $pw, $SYSROLE); $tfa($B);              // wird ernannt
$ADM = auth_create($adm = $r6('suadm'), $pw, $SYSROLE); $tfa($ADM);      // normaler Admin (kein RootAdmin)
$NO2FA = auth_create($no2fa = $r6('suno2fa'), $pw, $SYSROLE);            // ohne 2FA
$NOSYS = auth_create($nosys = $r6('sunosys'), $pw, $mkrole(['admin.access'])); $tfa($NOSYS);
$OFF = auth_create($off = $r6('suoff'), $pw, $SYSROLE); $tfa($OFF); $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$OFF]);
$BAN = auth_create($ban = $r6('suban'), $pw, $SYSROLE); $tfa($BAN);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$BAN, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$BAN, time()]);

// ---------- Hilfen
t(sv_su_name_ok('Anna') && sv_su_name_ok('Jürgen_9') && sv_su_name_ok('a.b-c') && !sv_su_name_ok('ab') && !sv_su_name_ok('-dx') && !sv_su_name_ok('.abc') && !sv_su_name_ok('--force')
  && !sv_su_name_ok('a b') && !sv_su_name_ok('x;reboot') && !sv_su_name_ok('a$(id)') && !sv_su_name_ok(str_repeat('a', 33)) && !sv_su_name_ok("ab\nc"), 'Namen wie im Agent/Root-Script (nie mit . oder - am Anfang)');
$su(['@' . $own, strtoupper($a), $a]);
t(sv_su_list() === [strtolower($own), strtolower($a)], 'Liste: ohne @, ohne Groß/Klein, ohne Doppelte');
t(sv_su_ineligible(user_load($B)) === '' && str_contains(sv_su_ineligible(user_load($NO2FA)), 'Zwei-Faktor') && str_contains(sv_su_ineligible(user_load($NOSYS)), 'system.manage')
  && str_contains(sv_su_ineligible(user_load($OFF)), 'deaktiviert') && str_contains(sv_su_ineligible(user_load($BAN)), 'gebannt') && str_contains(sv_su_ineligible(null), 'gibt es nicht'), 'Ziel-Prüfung: 2FA, system.manage, aktiv, kein Bann, vorhanden');
t(sv_su_user(strtoupper($b))['id'] == $B && sv_su_user('@' . $b)['id'] == $B && sv_su_user('gibtsnicht' . $b) === null, 'Konto ohne Groß/Klein und mit @');

// ---------- normaler Admin (system.manage, kein RootAdmin): nie ernennen/entfernen, auch mit Server-Code
$status(true);
$login($ADM); $stepup(true);
t(!sv_is_superuser() && sv_can_act(), 'normaler Admin mit eingerichtetem Server-Code: darf Server-Aufträge geben');
t(throws(fn() => sv_su_post('sv_su_add', ['name' => $b, 'otp' => '123456']), '/Nur RootAdmins/') && throws(fn() => sv_request('superuser_add', $b, '123456'), '/nur RootAdmins/') && !$reqs(), 'normaler Admin: ernennen auch mit Code und Bestätigung abgelehnt');
t(throws(fn() => sv_request('superuser_del', $a, '123456'), '/nur RootAdmins/') && throws(fn() => admin_server_post('sv_do', ['do' => 'superuser_add', 'arg' => $b, 'otp' => '123456']), '/nur RootAdmins/') && !$reqs(),
    'normaler Admin: superuser_add/del auch mit Code und über „sv_do“ abgelehnt');
foreach (['ssh_key_add' => 'ssh-ed25519 ' . str_repeat('A', 68) . ' x', 'ssh_password' => 'on', 'pel_local_login' => 'an', 'fw_pelican' => 'an', 'mail_server' => 'an', 'backup_plan' => 'tage=7'] as $act => $arg)
    t(throws(fn() => sv_request($act, $arg, '123456'), '/nur RootAdmins/') && !$reqs(), 'normaler Admin: nur RootAdmins – ' . $act . ' ' . $arg);
sv_request('update', '', '123 456'); sv_request('backup_plan', 'tage=30', '234567'); sv_request('mail_server', 'aus', '345678');
$r = $reqs(); usort($r, fn($x, $y) => strcmp($x['action'], $y['action']));
t(array_map(fn($x) => $x['action'] . '|' . $x['arg'] . '|' . ($x['otp'] ?? '-') . '|' . $x['by'], $r) === ['backup_plan|tage=30|234567|' . $adm, 'mail_server|aus|345678|' . $adm, 'update||123456|' . $adm],
    'normaler Admin mit Code: normale Aufträge (Update, längere Aufbewahrung, Mailserver aus) mit Code an den Agent');
$clear();
t(throws(fn() => sv_request('update', ''), '/Server-Code/') && throws(fn() => sv_request('check', '', '12345'), '/Server-Code/') && !$reqs(), 'normaler Admin: ohne/mit falsch geformtem Code abgelehnt');
$status(false);
t(!sv_can_act() && throws(fn() => sv_request('update', '', '123456'), '/nicht eingerichtet/') && !$reqs(), 'normaler Admin ohne eingerichteten Server-Code: nur Ansicht');
$login($NOSYS); $status(true);
t(!sv_can_act() && throws(fn() => sv_request('update', '', '123456'), '/system\.manage/') && !$reqs(), 'ohne Recht system.manage: nie (auch mit Code)');

// ---------- RootAdmin: ohne Server-Code, aber immer Passwort + 2FA, nie aus der Admin-App
$status(false);   // Server-Code nicht eingerichtet – für RootAdmin egal
$login($A); $stepup(false);
t(sv_is_superuser() && sv_can_act() && !sv_needs_code('superuser_add') && !sv_needs_code('update'), 'RootAdmin: kein Server-Code nötig');
t(throws(fn() => sv_su_post('sv_su_add', ['name' => $b]), '/nur die Besitzerin/') && !$reqs(), 'ernennen als RootAdmin (nicht Besitzerin): abgelehnt, noch vor Passwort/2FA');
t(throws(fn() => sv_request('superuser_add', $b, '', user_load($A)), '/Admin-App/') && !$reqs(), 'ernennen: aus der Admin-App (adminapi) nie');
$stepup(true);
t(throws(fn() => sv_request('superuser_add', $b, '', user_load($A)), '/Admin-App/') && !$reqs(), 'Admin-App auch mit bestätigter Sitzung nie');
// Besitzerin, 2026-12-13: RootAdmin haben immer alle Rechte (auch 🔞 Darkroom) → ernennen nur die Besitzerin (Weitergeben = Besitzerin-only)
t(throws(fn() => sv_su_post('sv_su_add', ['name' => $b]), '/nur die Besitzerin/') && throws(fn() => sv_request('superuser_add', $b), '/nur die Besitzerin/')
  && throws(fn() => admin_server_post('sv_do', ['do' => 'superuser_add', 'arg' => $b]), '/nur die Besitzerin/') && !$reqs(), 'RootAdmin (nicht Besitzerin): ernennen abgelehnt – auch über sv_request/„sv_do“');
t(throws(fn() => sv_su_post('sv_su_add', ['name' => 'gibtsnicht' . $b]), '/nur die Besitzerin/'), 'RootAdmin (nicht Besitzerin): keine Auskunft über Konten');
$login($OWN); $stepup(false);
t(throws(fn() => sv_su_post('sv_su_add', ['name' => $b]), '/Passwort und 2FA/') && !$reqs(), 'Besitzerin: ernennen ohne Passwort/2FA abgelehnt');
$stepup(true);
foreach ([[$no2fa, '/Zwei-Faktor/'], [$nosys, '/system\.manage/'], ['gibtsnicht' . $b, '/gibt es nicht/'], [$off, '/deaktiviert/'], [$ban, '/gebannt/'], [$a, '/schon RootAdmin/'],
          ['x;reboot', '/Ungültige Angabe/'], ['--force', '/Ungültige Angabe/'], ["ab\ncd", '/Ungültige Angabe/']] as [$name, $rx])
    t(throws(fn() => sv_su_post('sv_su_add', ['name' => $name]), $rx) && !$reqs(), 'ernennen abgelehnt: ' . json_encode($name));
$msg = sv_su_post('sv_su_add', ['name' => '@' . strtoupper($b)]);
$r = $reqs();
t(str_contains($msg, 'Auftrag angenommen') && count($r) === 1 && $r[0]['action'] === 'superuser_add' && $r[0]['arg'] === $b && $r[0]['by'] === $own && !isset($r[0]['otp']) && preg_match('/^[0-9a-f]{16}$/', $r[0]['id'])
  && array_keys($r[0]) === ['id', 'action', 'arg', 'by', 'ts'], 'ernennen → Auftrag superuser_add mit dem Namen wie im Konto, ohne Server-Code, nur bekannte Felder');
t(str_contains(sv_su_post('sv_su_add', ['name' => $b]), 'wartet schon') && count($reqs()) === 1, 'gleicher Auftrag nicht doppelt');
$clear();
$q = $db->prepare("SELECT level, detail FROM audit_log WHERE action = 'RootAdmin: ernennen beantragt' AND username = ?"); $q->execute([$own]); $row = $q->fetch(PDO::FETCH_ASSOC);
t($row && $row['level'] === 'security' && str_contains($row['detail'], $b), "Audit: ernennen als Sicherheits-Eintrag mit Ziel ($engine)");
$q = $db->prepare("SELECT area, level, target, result FROM event_log WHERE action = 'RootAdmin: ernennen beantragt' AND actor = ?"); $q->execute([$own]); $ev = $q->fetch(PDO::FETCH_ASSOC);
t($ev && $ev['area'] === 'rechte' && $ev['level'] === 'warn' && $ev['target'] === $b && $ev['result'] === 'ok', "Ereignis-Log: Bereich Rechte & Rollen, Stufe Warnung (→ 📣 Logs → Discord) ($engine)");
$q = $db->prepare("SELECT COUNT(*) FROM admin_audit WHERE action = 'RootAdmin: ernennen beantragt' AND actor = ? AND target = ?"); $q->execute([$own, $b]);
t((int)$q->fetchColumn() === 1 && log_audit_verify()['ok'], "Audit-Log (Kette) mit genau einem Eintrag – „wartet schon“ zählt nicht doppelt ($engine)");
$q = $db->prepare("SELECT COUNT(*) FROM event_log WHERE action = 'RootAdmin: ernennen abgelehnt' AND actor = ? AND result = 'abgelehnt'"); $q->execute([$own]);
t((int)$q->fetchColumn() >= 9, "Ereignis-Log: Ablehnungen protokolliert ($engine)");
$q = $db->prepare("SELECT level FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? AND detail = ?"); $q->execute([$own, 'superuser_add ' . $b]);
t($q->fetchColumn() === 'security', "Audit: Server-Auftrag superuser_add als Sicherheits-Eintrag ($engine)");
$q = $db->prepare("SELECT COUNT(*) FROM event_log WHERE action = 'RootAdmin: ernennen abgelehnt' AND actor = ? AND detail = 'nicht die Besitzerin'"); $q->execute([$a]);
$okNo = (int)$q->fetchColumn() >= 2;
t($okNo, "Ereignis-Log: Ernennen durch Nicht-Besitzerin protokolliert ($engine)");

// ---------- entfernen: nie den letzten, die Besitzerin nur sie selbst, sich selbst nur mit Bestätigung (alle RootAdmins)
$login($A); $stepup(true);
$su([$a, $b]);
t(throws(fn() => sv_su_post('sv_su_del', ['name' => 'gibtsnicht' . $b]), '/kein RootAdmin/') && !$reqs(), 'entfernen: nur eingetragene');
t(throws(fn() => sv_su_post('sv_su_del', ['name' => $a]), '/eintippen/') && !$reqs(), 'sich selbst entfernen: nur mit eingetipptem eigenen Namen');
sv_su_post('sv_su_del', ['name' => $b]);
t(array_map(fn($x) => $x['action'] . '|' . $x['arg'], $reqs()) === ['superuser_del|' . strtolower($b)], 'entfernen → Auftrag superuser_del');
t(throws(fn() => sv_su_post('sv_su_del', ['name' => $a, 'confirm_self' => $a]), '/letzte RootAdmin/') && count($reqs()) === 1, 'wartendes Entfernen zählt: der letzte bleibt');
$clear();
$su([$a]);
t(throws(fn() => sv_su_post('sv_su_del', ['name' => $a, 'confirm_self' => $a]), '/letzte RootAdmin/') && throws(fn() => sv_request('superuser_del', $a), '/letzte RootAdmin/') && !$reqs(), 'den letzten RootAdmin nie entfernen');
$su([$a, $b]);
sv_su_post('sv_su_del', ['name' => $a, 'confirm_self' => strtoupper($a)]);
t(array_map(fn($x) => $x['action'] . '|' . $x['arg'], $reqs()) === ['superuser_del|' . strtolower($a)], 'sich selbst entfernen, wenn ein anderer bleibt (mit Bestätigung)');
$clear();
$su([$a, $own]);
t(throws(fn() => sv_su_post('sv_su_del', ['name' => $own]), '/Besitzerin/') && !$reqs(), 'die Besitzerin entfernt nur sie selbst');
$q = $db->prepare("SELECT COUNT(*) FROM admin_audit WHERE action = 'RootAdmin: entfernen beantragt' AND actor = ?"); $q->execute([$a]);
t((int)$q->fetchColumn() === 2, "Audit-Log: entfernen beantragt ($engine)");

// ---------- Karte
$su([]);
$c = sv_su_card();
t(str_contains($c, 'Noch kein RootAdmin') && str_contains($c, 'ghostnode rootadmin @') && !str_contains($c, 'sv_su_add') && str_contains($c, 'sz-m'), 'leere Liste: nur der Terminal-Befehl (kein Ernennen über die Webseite)');
$login($ADM); $su([$a, $own]); $status(true);
$c = sv_su_card();
t(str_contains($c, $a) && !str_contains($c, 'sv_su_add') && !str_contains($c, 'sv_su_del') && str_contains($c, 'nur RootAdmins'), 'normaler Admin: nur Liste, kein Formular');
t(throws(fn() => sv_su_post('sv_su_add', ['name' => 'gibtsnicht']), '/Nur RootAdmins/'), 'normaler Admin: keine Auskunft über Konten (Ablehnung vor der Prüfung)');
$login($A);
$c = sv_su_card();
t(str_contains($c, 'sv_reauth') && !str_contains($c, 'sv_su_add') && !str_contains($c, 'name="otp"'), 'RootAdmin ohne Bestätigung: erst Passwort + 2FA (kein Server-Code-Feld)');
$stepup(true);
$c = sv_su_card();
t(!str_contains($c, 'value="sv_su_add"') && str_contains($c, 'Ernennen kann nur die Besitzerin') && substr_count($c, 'value="sv_su_del"') === 1 && str_contains($c, 'nur sie selbst') && str_contains($c, 'confirm_self') && !str_contains($c, 'name="otp"'),
    'RootAdmin bestätigt: kein Ernennen (nur die Besitzerin), Entfernen (sich selbst mit Bestätigung, Besitzerin geschützt), kein Server-Code');
$login($OWN); $stepup(true);
$c = sv_su_card();
t(str_contains($c, 'value="sv_su_add"') && substr_count($c, 'btn-gold') === 1 && substr_count($c, 'value="sv_su_del"') === 2 && !str_contains($c, 'name="otp"'), 'Besitzerin bestätigt: Ernennen (eine Hauptaktion) + Entfernen');
$login($A); $stepup(true);
$su([$a]);
t(str_contains(sv_su_card(), 'letzter – nur im Terminal') && !str_contains(sv_su_card(), 'value="sv_su_del"'), 'letzter RootAdmin: kein Entfernen-Knopf');
$su([$a, 'weg' . $b]);
t(str_contains(sv_su_card(), 'gibt es nicht'), 'Liste: Hinweis bei Einträgen ohne Konto');
unlink(SV_DIR . '/status.json'); ob_start(); admin_server_view(); $v = ob_get_clean();
t(!str_contains($v, 'id="sv-su"'), 'ohne Agent-Status: Karte nicht gezeigt (wie alle Server-Karten)');
$status(false); ob_start(); admin_server_view(); $v = ob_get_clean();
t(str_contains($v, 'id="sv-su"') && str_contains($v, '👑 RootAdmin'), 'Server-Bereich zeigt die Karte');

// ---------- Einbindung
$adm_php = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm_php, '+ SV_SU_ADMIN_ACTIONS +') && SV_SU_ADMIN_ACTIONS === ['sv_su_add' => 'system.manage', 'sv_su_del' => 'system.manage'], 'admin.php: Aktionen mit Recht system.manage');
t(in_array('superuser_add', SV_ALWAYS_STEPUP, true) && in_array('superuser_del', SV_ALWAYS_STEPUP, true) && in_array('superuser_add', SV_SUPERUSER_ONLY, true) && in_array('superuser_del', SV_SUPERUSER_ONLY, true), 'immer Passwort + 2FA, nur RootAdmins');
$agent = (string)root_src($root);
preg_match("/^SUPERUSER_ONLY = \\{([^}]*)\\}/m", $agent, $m);
$agentSet = []; preg_match_all("/'([a-z_]+)'/", $m[1] ?? '', $mm); $agentSet = $mm[1]; sort($agentSet); $web = SV_SUPERUSER_ONLY; sort($web);
t($agentSet === $web, 'gleiche Liste „nur RootAdmins“ auf Webseite und im Agent');

// ---------- Benutzerliste: RootAdmin als Chip im Rollen-Chip-Muster (kein ×, kein Sonder-Pill)
require_once $root . '/inc/admin/roles_tab.php';
$su([$a]); $login($OWN);
$chA = admin_roles_chips(user_load($OWN), user_load($A), [], false); $chB = admin_roles_chips(user_load($OWN), user_load($ADM), [], false);
t(strpos($chA, 'rl-chip rl-chip-root') !== false && strpos($chA, '>RootAdmin<') !== false && strpos($chA, '🗝️') !== false && strpos($chA, 'ghostnode rootadmin') !== false && strpos($chA, 'user_role_remove') === false, 'Benutzerliste: RootAdmin-Chip (rl-chip, Schlüssel-Icon, Tooltip, ohne ×)');
t(strpos($chB, 'rl-chip-root') === false, 'Benutzerliste: normaler Admin ohne RootAdmin-Chip');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
