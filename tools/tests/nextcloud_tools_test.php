<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → Server → „☁️ Nextcloud → Werkzeuge“ (inc/admin/nextcloud_tools.php + Auftrag nc_tool in server_tab.php/freigabe.php).
 * Nur Mocks: Agent-Ordner, Status und RootAdmin-Liste in einem Wegwerf-Ordner (SV_DIR / SV_SUPERUSERS_FILE) – kein echter Server, kein Nextcloud,
 * keine echten Konten. Prüft Whitelist + Werte (auch Injektionsversuche), Rechte je Art, Step-up, RootAdmin-Pflicht, Not-Aus/Wartung, Admin-App,
 * Bestätigung, Audit, Darstellung (4-Spalten-Raster, kein freies occ-Feld, keine Inline-Skripte) und die Einbindung in admin.php (guard_post/CSRF).
 *   php tools/tests/nextcloud_tools_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nextcloud_tools_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnnct-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
foreach (['server_stepup' => '0', 'discord_nsfw_off' => '', 'maintenance' => '0'] as $k => $v) set_setting($k, $v);
$reqs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$writeStatus = fn(array $s) => file_put_contents(SV_DIR . '/status.json', json_encode($s + ['time' => time()]));
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['NctT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$login = function (int $uid) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; test_2fa_off(); return current_user(true); };
$stepup = function () { $u = current_user(); test_2fa_session((int)$u['id']); };

// ---------- Whitelist + Werte (gleiche Regeln wie Agent und Root-Script)
$good = ['status', 'pruefen', 'apps', 'app_updates', 'gruppen', 'jobs', 'extern', 'hintergrund', 'benutzer', 'benutzer 3', 'benutzer_info 42', 'benutzer_info notfall-admin',
    'benutzer_info a.b@c_d-e', 'log', 'log 50', 'zweifaktor_status 42', 'appstore status', 'appstore an', 'appstore an 480', 'appstore aus', 'wartung an', 'wartung aus', 'db',
    'reparieren', 'reparieren teuer', 'scan 42', 'scan alle', 'aufraeumen', 'app_update', 'mimetype', 'aktivieren 42', 'deaktivieren 42', 'email 42 anna.b+x@mail.example.org',
    'quota 42 10GB', 'quota 42 512MB', 'quota 42 none', 'quota 42 default', 'gruppe_rein 42 team', 'gruppe_raus 42 team-2', 'papierkorb 42', 'papierkorb alle',
    'versionen 42', 'versionen alle', 'zweifaktor_aus 42'];
$okAll = true; foreach ($good as $a) if (!nct_arg_ok($a)) { $okAll = false; echo "  nicht erkannt: $a\n"; }
t($okAll, 'gültige Werkzeuge erkannt (' . count($good) . ')');
$bad = ['', ' status', 'status ', 'status  x', 'status x', 'occ user:list', 'user:delete 42', 'user:resetpassword 42', 'app:install x', 'config:system:set x', 'benutzer_info',
    'benutzer_info a;id', 'benutzer_info $(id)', 'benutzer_info `id`', 'benutzer_info --help', 'benutzer_info -h', 'benutzer_info ../../etc/passwd', 'benutzer_info a/b',
    "benutzer_info a\nid", "benutzer_info a\tb", "benutzer_info a\0b", 'benutzer_info Ä', 'benutzer_info ａ', 'benutzer_info ' . str_repeat('a', 65), 'benutzer_info a|b', 'benutzer_info a&b',
    "benutzer_info a'b", 'benutzer_info a"b', 'benutzer_info *', 'benutzer 0', 'benutzer 1000', 'benutzer -1', 'log 51', 'log 0', 'log 1e3', 'appstore an 4', 'appstore an 481',
    'appstore an x', 'appstore zu', 'wartung', 'wartung ja', 'wartung --on', 'reparieren --include-expensive', 'scan --all', 'scan', 'email 42', 'email 42 a@b', 'email 42 a..b@c.de',
    'email 42 .a@b.de', 'email 42 a@b.de;id', 'email 42 a@-b.de', 'email 42 a@b.de x', 'email 42 Ä@b.de', 'quota 42 10 GB', 'quota 42 10gb', 'quota 42 0GB', 'quota 42 100000GB',
    'quota 42 10PB', 'quota 42 -1', 'quota 42 unlimited', 'gruppe_rein 42 admin', 'gruppe_rein 42 Admin', 'gruppe_rein 42 ADMIN', 'gruppe_raus 42 admin', 'gruppe_rein 42',
    'gruppe_rein 42 a;b', 'gruppe_rein 42 --x', 'zweifaktor_aus', 'zweifaktor_aus 42 totp', 'deaktivieren', 'papierkorb', 'papierkorb 42 alle', 'hintergrund x', str_repeat('db ', 200)];
$noneOk = true; foreach ($bad as $a) if (nct_arg_ok($a)) { $noneOk = false; echo '  fälschlich erlaubt: ' . json_encode($a) . "\n"; }
t($noneOk, 'Injektionsversuche/ungültige Werte abgelehnt (' . count($bad) . ': ; $() ` --help ../ Zeilenumbruch Tab NUL Unicode Vollbreite admin …)');
t(sv_arg_ok('nc_tool', 'status') && !sv_arg_ok('nc_tool', 'status;id') && sv_action_known('nc_tool') && !sv_action_known('nc_occ'), 'server_tab: nc_tool bekannt, Argument über nct_arg_ok');
t(nct_kind('appstore status') === 'lesen' && nct_kind('appstore an') === 'aendern' && nct_kind('appstore an 90') === 'aendern', 'Art je Form, nicht je Name (appstore status = lesen)');
t(nct_kind('status') === 'lesen' && nct_kind('wartung an') === 'aendern' && nct_kind('papierkorb 42') === 'gefahr' && nct_kind('zweifaktor_aus 42') === 'gefahr' && nct_kind('kaputt') === 'gefahr', 'Art je Werkzeug (unbekannt = Gefahr)');
t(nct_superuser_only('zweifaktor_aus 42') && nct_superuser_only('papierkorb alle') && nct_superuser_only('versionen alle') && nct_superuser_only('scan alle') && nct_superuser_only('x;y')
  && nct_superuser_only('gruppe_rein 42 team') && nct_superuser_only('log') && nct_superuser_only('log 5')
  && !nct_superuser_only('papierkorb 42') && !nct_superuser_only('scan 42') && !nct_superuser_only('gruppe_raus 42 team') && !nct_superuser_only('wartung an') && !nct_superuser_only('status'),
  'nur RootAdmins: 2FA aus, in Gruppe aufnehmen, Protokoll, Scan/Papierkorb/Versionen aller Konten (unbekannt → ja)');
t(sv_superuser_only('nc_tool', 'zweifaktor_aus 42') && sv_superuser_only('nc_tool', 'scan alle') && !sv_superuser_only('nc_tool', 'scan 42'), 'sv_superuser_only nutzt dieselbe Regel');
t(!nct_arg_ok('deaktivieren notfall-admin') && !nct_arg_ok('deaktivieren NOTFALL-ADMIN') && !nct_arg_ok('deaktivieren Notfall-Admin') && nct_arg_ok('aktivieren NOTFALL-ADMIN')
  && !nct_arg_ok('scan ALLE') && !nct_arg_ok('papierkorb Alle') && nct_arg_ok('papierkorb alle'), 'NOTFALL-ADMIN: deaktivieren in keiner Schreibweise; „ALLE“/„Alle“ nie als Kennung');
// gleiche Liste wie der Agent
$agent = (string)file_get_contents($root . '/server/libexec/ghostnode-agent.py');
preg_match("/NCT_TOOLS = \{(.*?)\}\n/s", $agent, $m);
preg_match_all("/'([a-z_]+)': \(\[/", $m[1] ?? '', $mm);
$ak = $mm[1]; sort($ak); $pk = array_keys(NCT_TOOLS); sort($pk);
t($ak === $pk, 'gleiche Werkzeug-Namen wie im Agent (NCT_TOOLS)');
$mod = (string)file_get_contents($root . '/server/module/61-nextcloud.sh');
$missing = array_filter($pk, fn($k) => !preg_match('/^\s+(?:[a-z_|]+\|)?' . $k . '(?:\|[a-z_|]+)?\)/m', $mod));
t(!$missing, 'jedes Werkzeug hat einen Zweig in nc_tool_cmd (Root-Script)' . ($missing ? ': ' . implode(',', $missing) : ''));

// ---------- Formular → Argument
t(nct_form_arg(['tool' => 'benutzer_info', 'uid' => ' 42 ']) === 'benutzer_info 42' && nct_form_arg(['tool' => 'benutzer']) === 'benutzer 1' && nct_form_arg(['tool' => 'log']) === 'log 30',
    'Formular: Werte getrimmt, Vorgaben Seite 1 / 30 Zeilen');
t(nct_form_arg(['tool' => 'quota', 'uid' => '42', 'menge' => '10', 'einheit' => 'GB']) === 'quota 42 10GB' && nct_form_arg(['tool' => 'quota', 'uid' => '42', 'menge' => 'egal', 'einheit' => 'none']) === 'quota 42 none',
    'Formular: Quota nur feste Formen (Zahl + MB/GB/TB, unbegrenzt, Standard)');
t(throws(fn() => nct_form_arg(['tool' => 'quota', 'uid' => '42', 'menge' => '10 GB', 'einheit' => 'GB'])) && throws(fn() => nct_form_arg(['tool' => 'quota', 'uid' => '42', 'menge' => '5', 'einheit' => 'PB'])), 'Formular: Quota mit Leerzeichen/fremder Einheit abgelehnt');
t(nct_form_arg(['tool' => 'scan_alle']) === 'scan alle' && nct_form_arg(['tool' => 'papierkorb_alle']) === 'papierkorb alle' && nct_form_arg(['tool' => 'wartung_an']) === 'wartung an'
  && nct_form_arg(['tool' => 'appstore_an', 'min' => '90']) === 'appstore an 90' && nct_form_arg(['tool' => 'appstore_status']) === 'appstore status', 'Formular: feste Wörter (alle/an/aus/status) kommen aus der Auswahl, nicht vom Formular');
t(throws(fn() => nct_form_arg(['tool' => 'papierkorb', 'uid' => 'alle']), '/reserviert/') && throws(fn() => nct_form_arg(['tool' => 'scan', 'uid' => 'ALLE']), '/reserviert/'), 'Formular: Kennung „alle“ nie als einzelnes Konto (sonst ALLE Konten)');
t(throws(fn() => nct_form_arg(['tool' => 'occ'])) && throws(fn() => nct_form_arg(['tool' => 'benutzer_info', 'uid' => 'a;id'])) && throws(fn() => nct_form_arg(['tool' => 'email', 'uid' => '42', 'mail' => 'x@y.de; id']))
  && throws(fn() => nct_form_arg(['tool' => 'gruppe_rein', 'uid' => '42', 'group' => 'admin']), '/admin/'), 'Formular: unbekannte Aufgabe, Injektion, Gruppe admin abgelehnt');
t(!array_diff(array_column(NCT_FORM, 2), array_keys(NCT_TOOLS)) && !isset(NCT_FORM['occ']) && !isset(NCT_TOOLS['occ']), 'Auswahl nur aus der festen Liste – kein freier occ-Befehl');

// ---------- Konten
$own = 'nctown' . bin2hex(random_bytes(3));
$OWN = auth_create($own, 'Test-Passwort-123!', 1, 'Besitzerin');
$ADM = auth_create('nctadm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'Admin ohne RootAdmin');
$VIEW = auth_create('nctview' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'users.view']), 'Ohne System-Recht');
file_put_contents(SV_SUPERUSERS_FILE, '@' . $own . "\n");
$ncst = ['installed' => true, 'url' => 'https://cloud.site.test', 'version' => '34.0.6', 'pinned' => '34.0.6', 'ready' => true, 'updated' => time()];
$writeStatus(['otp' => false, 'nextcloud' => $ncst]);

// ohne system.manage
$login($VIEW);
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'status']), '/system\.manage/') && !$reqs(), 'ohne Recht „System“: kein Auftrag');
t(sv_nextcloud_tools($ncst, current_user(), []) === '', 'ohne Recht „System“: Bereich unsichtbar');

// normaler Admin ohne Server-Code
$login($ADM);
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'status']), '/Server-Code/') && !$reqs(), 'normaler Admin ohne eingerichteten Server-Code: nur Ansicht');
$html = sv_nextcloud_tools($ncst, current_user(), []);
t(str_contains($html, 'Nur Ansicht') && substr_count($html, 'btn btn-sm btn-gold" disabled') === 3, 'normaler Admin ohne Server-Code: Knöpfe gesperrt, Hinweis „Nur Ansicht“');
// normaler Admin mit Server-Code
$writeStatus(['otp' => true, 'nextcloud' => $ncst]);
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'status']), '/6-stellig/') && !$reqs(), 'normaler Admin: ohne Server-Code abgelehnt');
$msg = admin_nct_post('nct_do', ['tool' => 'benutzer_info', 'uid' => '42', 'otp' => '123456']);
$r = $reqs();
t(str_contains($msg, 'Auftrag angenommen') && count($r) === 1 && $r[0]['action'] === 'nc_tool' && $r[0]['arg'] === 'benutzer_info 42' && $r[0]['otp'] === '123456', 'normaler Admin mit Server-Code: Lesen → Auftrag nc_tool (Code geht an den Agent)');
$clear();
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'zweifaktor_aus', 'uid' => '42', 'bestaetigung' => '42', 'otp' => '123456']), '/nur RootAdmins/') && !$reqs(), 'normaler Admin: 2FA abschalten nie (nur RootAdmins)');
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'papierkorb_alle', 'bestaetigung' => 'ALLE', 'otp' => '123456']), '/nur RootAdmins/') && !$reqs(), 'normaler Admin: Papierkorb ALLER Konten nie');
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'wartung_an', 'otp' => '123456']), '/ohne zweiten Faktor|Zwei-Faktor/') && !$reqs(), 'normaler Admin: Ändern ohne Step-up abgelehnt');
$stepup();
$msg = admin_nct_post('nct_do', ['tool' => 'quota', 'uid' => '42', 'menge' => '20', 'einheit' => 'GB', 'otp' => '654321']);
$r = $reqs();
t(count($r) === 1 && $r[0]['arg'] === 'quota 42 20GB', 'normaler Admin mit Step-up + Server-Code: Quota setzen');
$clear();
$html = sv_nextcloud_tools($ncst, current_user(), []);
t(str_contains($html, 'name="otp"') && str_contains($html, 'value="zweifaktor_aus" data-nct-need="uid,confirm" disabled') && str_contains($html, 'value="papierkorb_alle" data-nct-need="confirm" disabled'),
    'normaler Admin: Server-Code-Feld, RootAdmin-Aufgaben in der Auswahl gesperrt');

// RootAdmin
$login($OWN);
$writeStatus(['otp' => false, 'nextcloud' => $ncst]);
$msg = admin_nct_post('nct_do', ['tool' => 'log', 'lines' => '12']);
$r = $reqs();
t(count($r) === 1 && $r[0]['arg'] === 'log 12' && !isset($r[0]['otp']) && $r[0]['by'] === $own, 'RootAdmin: Lesen ohne Step-up und ohne Server-Code');
$clear();
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'deaktivieren', 'uid' => '42']), '/ohne zweiten Faktor|Zwei-Faktor/') && !$reqs(), 'RootAdmin: Ändern nur mit Step-up (immer, auch wenn die Zusatz-Bestätigung aus ist)');
$_SESSION['sv_stepup'] = ['uid' => (int)$OWN, 'until' => time() - 1];
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'deaktivieren', 'uid' => '42'])) && !$reqs(), 'RootAdmin: abgelaufener Step-up zählt nicht');
$stepup();
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'papierkorb', 'uid' => '42']), '/„42“ eintippen/') && throws(fn() => admin_nct_post('nct_do', ['tool' => 'papierkorb', 'uid' => '42', 'bestaetigung' => '43'])) && !$reqs(),
    'Gefahr: Papierkorb leeren nur mit eingetippter Kennung');
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'versionen_alle', 'bestaetigung' => 'alle']), '/ALLE/') && !$reqs(), 'Gefahr: alle Konten nur mit „ALLE“');
$before = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Nextcloud-Werkzeug'")->fetchColumn();
admin_nct_post('nct_do', ['tool' => 'versionen_alle', 'bestaetigung' => 'ALLE']);
admin_nct_post('nct_do', ['tool' => 'zweifaktor_aus', 'uid' => '42', 'bestaetigung' => '42']);
admin_nct_post('nct_do', ['tool' => 'wartung_an']);
$r = $reqs(); $args = array_column($r, 'arg'); sort($args);
t($args === ['versionen alle', 'wartung an', 'zweifaktor_aus 42'], 'RootAdmin mit Step-up: Versionen aller Konten, 2FA aus, Wartung an → Aufträge');
$a = $db->query("SELECT detail, level FROM audit_log WHERE action = 'Nextcloud-Werkzeug' ORDER BY id DESC LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Nextcloud-Werkzeug'")->fetchColumn() === $before + 3 && count(array_filter($a, fn($x) => $x['level'] === 'security')) === 3,
    'Audit: jede ändernde Aufgabe als „security“');
$sa = $db->query("SELECT level FROM audit_log WHERE action = 'Server: Auftrag' AND detail = 'nc_tool wartung an' ORDER BY id DESC LIMIT 1")->fetchColumn();
$sl = $db->query("SELECT level FROM audit_log WHERE action = 'Server: Auftrag' AND detail = 'nc_tool log 12' ORDER BY id DESC LIMIT 1")->fetchColumn();
t($sa === 'security' && $sl === 'info', 'Audit „Server: Auftrag“: Ändern = security, Lesen = info');
t(admin_nct_post('nct_do', ['tool' => 'wartung_an']) === 'Auftrag wartet schon – der Server holt ihn innerhalb einer Minute ab.' && count($reqs()) === 3, 'gleicher Auftrag nicht doppelt');
$clear();
$c0 = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Nextcloud-Werkzeug abgelehnt'")->fetchColumn();
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'benutzer_info', 'uid' => '--help'])) && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Nextcloud-Werkzeug abgelehnt'")->fetchColumn() === $c0 + 1,
    'abgelehnte Eingabe wird protokolliert');

// andere Wege
t(throws(fn() => admin_server_post('sv_do', ['do' => 'nc_tool', 'arg' => 'papierkorb alle']), '/Werkzeuge/') && !$reqs(), 'generischer Weg sv_do: nc_tool gesperrt (nur über das Formular mit Bestätigung)');
t(throws(fn() => sv_request('nc_tool', 'wartung an', '', user_load($OWN)), '/nur in der Zentrale/') && !$reqs(), 'Admin-App ($as): ändernde Werkzeuge nie');
t(str_contains(sv_request('nc_tool', 'status', '', user_load($OWN)), 'Auftrag angenommen') && count($reqs()) === 1, 'Admin-App ($as): Lesen geht (RootAdmin)');
$clear();
t(throws(fn() => sv_request('nc_tool', 'status;id')) && throws(fn() => sv_request('nc_tool', 'user:delete 42')) && !$reqs(), 'sv_request: ungültige Argumente nie als Auftrag');
// 🔐 Freigabe-Weg (normaler Admin statt Server-Code): dieselben Zusatzregeln
$login($ADM);
t(throws(fn() => fg_request(current_user(), 'nc_tool', 'wartung an'), '/ohne zweiten Faktor|Zwei-Faktor/'), 'Freigabe-Anfrage: Ändern ohne Step-up abgelehnt');
t(throws(fn() => fg_request(current_user(), 'nc_tool', 'zweifaktor_aus 42'), '/nur RootAdmins/'), 'Freigabe-Anfrage: RootAdmin-Werkzeuge nie');
$login($OWN); $stepup();

// Not-Aus / Wartung der Webseite
set_setting('discord_nsfw_off', '1');
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'aktivieren', 'uid' => '42']), '/Not-Aus/') && !$reqs(), 'Not-Aus: ändernde Werkzeuge gesperrt');
admin_nct_post('nct_do', ['tool' => 'status']);
t(count($reqs()) === 1, 'Not-Aus: Ansehen geht weiter');
$clear();
$html = sv_nextcloud_tools($ncst, current_user(), []);
t(str_contains($html, '⏸ Not-Aus ist an') && substr_count($html, 'btn btn-sm btn-gold" disabled') === 2, 'Not-Aus: Hinweis, Wartung/Konten-Knöpfe gesperrt, Ansehen nicht');
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '1');
admin_nct_post('nct_do', ['tool' => 'db']);
t(count($reqs()) === 1 && $reqs()[0]['arg'] === 'db' && nct_paused() === '', 'Wartung der Webseite sperrt die Werkzeuge nicht (nur der Not-Aus)');
set_setting('maintenance', '0'); $clear();

// ---------- geschützte Konten (M1/M2): Notfall-Admin in jeder Schreibweise, Besitzerin, RootAdmin → nur RootAdmin
$SU2 = auth_create('nctsu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'Zweiter RootAdmin');
file_put_contents(SV_SUPERUSERS_FILE, '@' . $own . "\n@" . user_load($SU2)['username'] . "\n");
t(nct_protected_target('aktivieren notfall-admin') && nct_protected_target('email NOTFALL-ADMIN a@b.de') && nct_protected_target('quota Notfall-Admin 1GB')
  && nct_protected_target('quota ' . $OWN . ' 1GB') && nct_protected_target('email ' . $SU2 . ' a@b.de') && !nct_protected_target('quota ' . $VIEW . ' 1GB')
  && !nct_protected_target('quota 999999 1GB') && !nct_protected_target('benutzer_info ' . $OWN) && !nct_protected_target('papierkorb alle'), 'geschützte Ziele: Notfall-Admin (jede Schreibweise), Besitzerin, RootAdmin – andere nicht');
t(nct_needs_fg_su('deaktivieren 42') && nct_needs_fg_su('email 42 a@b.de') && nct_needs_fg_su('papierkorb 42') && !nct_needs_fg_su('papierkorb alle')
  && !nct_needs_fg_su('benutzer_info 42') && !nct_needs_fg_su('status') && !nct_needs_fg_su('kaputt;x'), 'N1: Konto-Werkzeuge auf ein Konto → RootAdmin braucht bei Freigabe-Geräten die Freigabe');
$login($ADM); $stepup(); $writeStatus(['otp' => true, 'nextcloud' => $ncst]);
foreach (['aktivieren NOTFALL-ADMIN' => ['tool' => 'aktivieren', 'uid' => 'NOTFALL-ADMIN'], 'quota Besitzerin' => ['tool' => 'quota', 'uid' => (string)$OWN, 'menge' => '1', 'einheit' => 'GB'],
          'email RootAdmin' => ['tool' => 'email', 'uid' => (string)$SU2, 'mail' => 'x@mail.example.org'], 'gruppe_raus Besitzerin' => ['tool' => 'gruppe_raus', 'uid' => (string)$OWN, 'group' => 'team'],
          'deaktivieren RootAdmins' => ['tool' => 'deaktivieren', 'uid' => (string)$SU2]] as $label => $in)
    t(throws(fn() => admin_nct_post('nct_do', $in + ['otp' => '123456']), '/geschützt/') && !$reqs(), "normaler Admin: $label → nur RootAdmins");
t(throws(fn() => admin_nct_post('nct_do', ['tool' => 'deaktivieren', 'uid' => 'NOTFALL-ADMIN', 'otp' => '123456'])) && !$reqs(), 'NOTFALL-ADMIN: deaktivieren auch über das Formular abgelehnt');
t(throws(fn() => fg_request(current_user(), 'nc_tool', 'quota ' . $OWN . ' 1GB'), '/geschützt/'), 'Freigabe-Anfrage: geschütztes Konto nur RootAdmins');
foreach (['gruppe_rein' => ['tool' => 'gruppe_rein', 'uid' => '42', 'group' => 'team'], 'scan alle' => ['tool' => 'scan_alle'], 'log' => ['tool' => 'log']] as $label => $in)
    t(throws(fn() => admin_nct_post('nct_do', $in + ['otp' => '123456']), '/nur RootAdmins/') && !$reqs(), "normaler Admin: $label nie (nur RootAdmins)");
admin_nct_post('nct_do', ['tool' => 'quota', 'uid' => (string)$VIEW, 'menge' => '1', 'einheit' => 'GB', 'otp' => '123456']);
t(count($reqs()) === 1, 'normaler Admin: gewöhnliches Konto geht (Root-Script schützt zusätzlich die Nextcloud-Gruppe admin)');
$clear(); test_2fa_off();
admin_nct_post('nct_do', ['tool' => 'appstore_status', 'otp' => '123456']);
t(count($reqs()) === 1 && $reqs()[0]['arg'] === 'appstore status', 'appstore status: lesen – ohne Step-up');
$clear();
$login($OWN); $stepup(); $writeStatus(['otp' => false, 'nextcloud' => $ncst]);
admin_nct_post('nct_do', ['tool' => 'aktivieren', 'uid' => 'NOTFALL-ADMIN']); admin_nct_post('nct_do', ['tool' => 'gruppe_rein', 'uid' => (string)$SU2, 'group' => 'team']);
$args = array_column($reqs(), 'arg'); sort($args);
t($args === ['aktivieren NOTFALL-ADMIN', 'gruppe_rein ' . $SU2 . ' team'], 'RootAdmin: geschützte Konten und gruppe_rein gehen');
$clear();
t(str_contains((string)file_get_contents($root . '/inc/admin/nextcloud_tools.php'), 'Bekannte Grenze: Step-up (Passwort + 2FA) und die eingetippte Bestätigung prüft nur die Webseite'), 'Kopfkommentar nennt die bekannte Grenze (Step-up nur Webseite)');

// ---------- Darstellung
file_put_contents(SV_DIR . '/results/r1.json', json_encode(['id' => 'r1', 'action' => 'nc_tool', 'arg' => 'log 5', 'by' => $own, 'started' => time() - 30, 'finished' => time() - 20, 'state' => 'ok',
    'out' => "<script>alert(1)</script>\n" . str_repeat('x', 6000) . "\nENDE"]));
file_put_contents(SV_DIR . '/results/r3.json', json_encode(['id' => 'r3', 'action' => 'nc_tool', 'arg' => 'status', 'by' => $own, 'started' => time() - 40, 'finished' => time() - 39, 'state' => 'Fehler', 'out' => '<b onmouseover=x>"&\'']));
file_put_contents(SV_DIR . '/results/r2.json', json_encode(['id' => 'r2', 'action' => 'backup', 'arg' => '', 'by' => $own, 'started' => time() - 10, 'state' => 'ok', 'out' => 'NICHT-ZEIGEN']));
$st = $ncst + ['job' => ['state' => 'läuft', 'msg' => 'scan alle', 'time' => time(), 'out' => '']];
$html = sv_nextcloud_tools($st, current_user(), sv_results());
preg_match_all('/<div class="panel sz-(s|m|l|xl)\b/', $html, $m);
t(str_contains($html, '<div class="gna-grid nct-grid">') && $m[1] === ['m', 'm', 'm', 'm'], '4-Spalten-Raster: vier M-Karten (2 × 2, schmal 1 Spalte) – ohne Lücken');
t(substr_count($html, 'btn-gold') === 3 && substr_count($html, '<form method="POST" class="nct-form"') === 3, 'je Karte genau eine Hauptaktion (Step-up bestätigt → Ergebnis-Karte ohne Knopf)');
t(!preg_match('/name="(occ|cmd|befehl|command)"/', $html) && !preg_match('/<textarea/', $html), 'kein freies occ-/Befehlsfeld');
preg_match_all('/<option value="([a-z_]+)"/', $html, $o);
t(!array_diff(array_filter($o[1], fn($x) => !in_array($x, ['GB', 'MB', 'TB', 'none', 'default'], true)), array_keys(NCT_FORM)), 'Auswahl enthält nur feste Aufgaben');
t(!preg_match('/<script(?![^>]*\bsrc=)/', $html) && !preg_match('/<[^>]*\son[a-z]+=/i', $html) && str_contains($html, 'src="assets/js/nct.js?v=') && is_file($root . '/assets/js/nct.js'), 'keine Inline-Skripte/-Handler, nur assets/js/nct.js');
t(str_contains($html, 'ENDE') && !str_contains($html, 'alert(1)') && str_contains($html, '<pre class="sv-log nct-pre"') && str_contains($html, '&lt;b onmouseover=x&gt;&quot;&amp;&#039;') && !str_contains($html, '<b onmouseover'),
    'Ergebnis: <pre>, lange Ausgabe auf das Ende gekürzt (höchstens 4000 Zeichen), alles escaped');
preg_match('/<pre class="sv-log nct-pre" tabindex="0">(.*?)<\/pre>/s', $html, $pre);
t(isset($pre[1]) && mb_strlen(html_entity_decode($pre[1])) <= NCT_OUT_MAX + 2, 'Ergebnis-Länge begrenzt');
t(!str_contains($html, 'NICHT-ZEIGEN') && str_contains($html, '⏳ Hintergrund: läuft') && str_contains($html, 'scan alle'), 'nur nc_tool-Ergebnisse, Hintergrund-Lauf mit Stand');
t(str_contains($html, 'data-confirm=') && str_contains($html, 'name="bestaetigung"') && str_contains($html, '/login?direct=1') && str_contains($html, 'Passwörter nie hier'), 'Rückfrage, Bestätigungsfeld, Hinweis „Passwörter nie hier“ (SSO/Notzugang)');
t(!preg_match('/user:resetpassword|resetpassword|name="pass/i', $html), 'kein Passwort-Werkzeug');
test_2fa_off();
$html = sv_nextcloud_tools($ncst, current_user(), []);
t(!str_contains($html, 'name="password"') && str_contains($html, '● Ändern gesperrt') && str_contains($html, 'mit 2FA neu anmelden'), 'ohne 2FA-Anmeldung: Hinweis statt Passwort-Formular');
$h2 = sv_nextcloud_tools($ncst + ['wartung_seit' => 1765000000, 'job' => ['state' => 'abgebrochen', 'msg' => 'scan alle', 'time' => 5]], current_user(), []);
$h3 = sv_nextcloud_tools($ncst + ['wartung_seit' => 1765000000, 'wartung_von' => 'backup'], current_user(), []);
t(str_contains($h2, 'Nextcloud-Wartung an seit ' . date('d.m.Y H:i', 1765000000) . ' (über die Werkzeuge)') && str_contains($h2, '✖ Hintergrund: abgebrochen') && str_contains($h3, '(vom Backup')
  && !str_contains(sv_nextcloud_tools($ncst + ['wartung_seit' => 'x'], current_user(), []), 'Wartung an seit'), 'Wartung an seit … (Werkzeuge/Backup), abgebrochener Hintergrund-Lauf');
t(sv_nextcloud_tools(null, current_user(), []) === '' && sv_nextcloud_tools(['installed' => false], current_user(), []) === '' && sv_nextcloud_tools($ncst, ['preview' => 2] + current_user(), []) === '',
    'unsichtbar ohne Nextcloud und in „Ansicht als Rolle“');
t(nct_job(['job' => ['state' => 'x;rm', 'msg' => 'a']]) === null && nct_job(['job' => ['state' => 'ok', 'msg' => str_repeat('m', 500), 'time' => '5']])['time'] === 0
  && mb_strlen(nct_job(['job' => ['state' => 'ok', 'msg' => str_repeat('m', 500)]])['msg']) === 200, 'Hintergrund-Stand: nur gültige Zustände, Text begrenzt');

// ---------- Einbindung
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, '$perm_for += NCT_ADMIN_ACTIONS;') && str_contains($adm, 'isset(NCT_ADMIN_ACTIONS[$act])') && str_contains($adm, 'admin_nct_post($act, $_POST)')
  && strpos($adm, '$perm_for += NCT_ADMIN_ACTIONS;') < strpos($adm, 'guard_post($perm_for[$act] ?? null);') && NCT_ADMIN_ACTIONS === ['nct_do' => 'system.manage'],
    'admin.php: Recht system.manage über $perm_for → guard_post (CSRF + Recht) vor der Aktion');
$tab = (string)file_get_contents($root . '/inc/admin/server_tab.php');
t(str_contains($tab, "sv_nextcloud_tools(\$s['nextcloud'] ?? null, current_user(), \$res)") && str_contains($tab, "require_once __DIR__ . '/nextcloud_tools.php'"), 'server_tab: Bereich eingebunden');
t(str_contains($adm, '+ DNS_ADMIN_ACTIONS + BK_ADMIN_ACTIONS;'), 'bestehende Aktionsliste unverändert');
$dict = (string)file_get_contents($root . '/assets/js/site-dict.js');
t(str_contains($dict, '"Nextcloud → Werkzeuge"') || str_contains($dict, '"☁️ Nextcloud → Werkzeuge"'), 'Texte im Wörterbuch (i18n-build gelaufen)');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
