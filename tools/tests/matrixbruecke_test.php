<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Karte „🔗 GhostChat-Brücken“ (inc/admin/matrix_bruecken_card.php + Auftrag „matrix_bruecke“ in server_tab.php, Agent, matrix-oidc.php).
 * Nur Mocks: Agent-Ordner, Status und RootAdmin-Liste in einem Wegwerf-Ordner – kein Server, kein Synapse, keine Brücke, keine echten Konten.
 * Prüft: gleiche Form wie der Agent (Injektion), nur RootAdmins/Besitzerin (normale Admins nie, auch nicht mit Server-Code/Freigabe), Step-up immer,
 * nie Admin-App, 🔞-Räume nie (mx_bridge_allowed), Not-Aus, Audit „security“, Anzeige (Raster sz-m, keine Skripte, keine Tokens), GhostChat-Karte
 * (Verschlüsselung, Integrations-Manager), Werkzeug bruecke-pruefen.
 *   php tools/tests/matrixbruecke_test.php      ·   php tools/ci/my.php tools/tests/matrixbruecke_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmxb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/admin/nav.php';
require_once $root . '/inc/modules/chat18.php';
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
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MxbT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$login = function (int $uid) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; unset($_SESSION['sv_stepup']); return current_user(true); };
$stepup = function () { $u = current_user(); $_SESSION['sv_stepup'] = ['uid' => (int)$u['id'], 'until' => time() + 300]; };
$audits = fn(string $a) => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $db->quote($a))->fetchColumn();

$R = '!' . str_repeat('aB3_-', 8) . 'xyz';   // Raumversion 12 (43 Zeichen Hash)
$R18 = '!r18:site.test';

// ---------- Form (gleiche Regeln wie mxb_parse im Agent)
$good = ['discord an', 'discord aus', 'telegram an', 'telegram aus', "discord verbinden $R 112233445566778899", "telegram verbinden $R -1001234567", 'telegram verbinden !alt:site.test channel:42',
    "telegram verbinden $R chat:7", "discord trennen $R", 'telegram trennen !alt:site.test'];
$okAll = true; foreach ($good as $a) if (!mxb_arg_ok($a)) { $okAll = false; echo "  nicht erkannt: $a\n"; }
t($okAll, 'gültige Brücken-Aufträge erkannt (' . count($good) . ')');
$bad = ['', 'discord', 'discord zugang', 'discord abmelden', 'slack an', 'Discord an', ' discord an', 'discord an ', 'discord  an', 'discord an x', "discord verbinden $R 123",
    "discord verbinden $R 1122334455667788;id", "discord verbinden $R", 'discord verbinden raum 112233445566778899', "discord verbinden $R -100123456789012345", "telegram verbinden $R 12a",
    "telegram verbinden $R channel:", 'discord trennen', 'discord trennen !$(id):x', "discord trennen $R x", "discord verbinden !a:b\nc 112233445566778899", str_repeat('discord an ', 40)];
$noneOk = true; foreach ($bad as $a) if (mxb_arg_ok($a)) { $noneOk = false; echo '  fälschlich erlaubt: ' . json_encode($a) . "\n"; }
t($noneOk, 'ungültige/fremde Angaben abgelehnt (' . count($bad) . ', auch Tokens/zugang nie über die Webseite)');
$agent = (string)file_get_contents($root . '/server/libexec/ghostnode-agent.py');
t(str_contains($agent, "'matrix_bruecke'}") && str_contains($agent, "if act == 'matrix_bruecke': return mxb_action(arg)") && str_contains($agent, "if act == 'matrix_bruecke': return False,")
  && str_contains($agent, "return (['bash', ROOT_SCRIPT, 'matrix', 'bruecke'] + p, 900)"), 'Agent: matrix_bruecke nur RootAdmins (SUPERUSER_ONLY, nie Server-Code/Freigabe), eigene Prüfung, feste Befehlsform');
// Agent-Prüfung mit denselben Fällen (Python, ohne Netz)
preg_match('/# >>> gn-matrixbruecke-agent\n(.*?)# <<< gn-matrixbruecke-agent/s', $agent, $m);
$py = "import re, json, sys\nROOT_SCRIPT='x'\n" . ($m[1] ?? '') . "\ng, b = json.load(sys.stdin)\nprint(json.dumps([all(mxb_parse(a) for a in g), not any(mxb_parse(a) for a in b)]))\n";
$pf = $tmp . '/agent.py'; file_put_contents($pf, $py);
$pr = proc_open(['python3', '-I', $pf], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pp);
fwrite($pp[0], json_encode([$good, $bad])); fclose($pp[0]); $res = json_decode((string)stream_get_contents($pp[1]), true); proc_close($pr);
t($res === [true, true], 'Agent (mxb_parse) entscheidet genauso wie die Webseite');
t(sv_action_known('matrix_bruecke') && sv_arg_ok('matrix_bruecke', 'discord an') && !sv_arg_ok('matrix_bruecke', 'discord an;id') && sv_superuser_only('matrix_bruecke', 'discord aus'),
  'server_tab: Auftrag bekannt, Argument geprüft, immer nur RootAdmins');

// ---------- Konten
$first = auth_create('mxbown' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
$OWN = (int)(auth_account()['id'] ?? $first);
$SU = auth_create('mxbsu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'Superuser');
$ADM = auth_create('mxbadm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'Admin');
$suName = (string)user_load($SU)['username'];
file_put_contents(SV_SUPERUSERS_FILE, '@' . $suName . "\n");
$st = ['installed' => true, 'url' => 'https://matrix.site.test', 'web_url' => 'https://chat.site.test', 'server_name' => 'site.test', 'version' => 'v1.166.0', 'e2e' => 'alle', 'integrations' => true];
$mb = ['v' => 1, 'panik' => false, 'halt' => false, 'bridges' => ['discord' => ['on' => true, 'version' => 'v0.7.7', 'login' => true, 'bot' => 'GhostChatBruecke'], 'telegram' => ['on' => false]],
    'links' => [['bridge' => 'discord', 'room' => $R, 'remote' => '112233445566778899', 'name' => 'Plauderecke <b>', 'since' => time()]],
    'entfernt' => [['bridge' => 'telegram', 'room' => '!x:site.test', 'grund' => '18']], 'services' => ['discord' => true, 'wache' => true]];
$writeStatus(['otp' => true, 'matrix' => $st, 'matrix_bruecken' => $mb]);
ch18_schema(); $db->exec('DELETE FROM chat18_rooms');
$db->prepare('INSERT INTO chat18_rooms (rkey, kind, name, room_id, status) VALUES (?, ?, ?, ?, ?)')->execute(['r00000001', 'room', 'x', $R18, 'aktiv']);

// normaler Admin
$login($ADM); $stepup();
$b = $audits('🔗 GhostChat-Brücken: abgelehnt');
t(throws(fn() => admin_mxb_post(current_user(), ['bruecke' => 'discord', 'op' => 'an']), '/RootAdmins und die Besitzerin/') && !$reqs() && $audits('🔗 GhostChat-Brücken: abgelehnt') === $b + 1,
  'normaler Admin (mit Step-up): abgelehnt + protokolliert');
t(throws(fn() => sv_request('matrix_bruecke', 'discord an', '123456')) && throws(fn() => admin_server_post('sv_do', ['do' => 'matrix_bruecke', 'arg' => 'discord an', 'otp' => '123456']))
  && throws(fn() => fg_request(current_user(), 'matrix_bruecke', 'discord an')) && !$reqs(), 'normaler Admin: auch mit Server-Code, „sv_do“ oder Freigabe-Anfrage nie');
$html = sv_matrix_bruecken_card($mb, current_user(), true);
t($html !== '' && !str_contains($html, 'name="op"') && str_contains($html, 'nur RootAdmins'), 'normaler Admin sieht die Karte, aber keine Knöpfe');

// Superuser
$writeStatus(['otp' => false, 'matrix' => $st, 'matrix_bruecken' => $mb]);
$login($SU);
t(throws(fn() => admin_mxb_post(current_user(), ['bruecke' => 'discord', 'op' => 'an']), '/Passwort und 2FA/') && !$reqs(), 'Superuser ohne Step-up: abgelehnt');
$stepup();
$b2 = $audits('Server: Auftrag');
admin_mxb_post(current_user(), ['bruecke' => 'discord', 'op' => 'verbinden', 'raum' => " $R ", 'fern' => '112233445566778899']);
$r = $reqs(); $lvl = $db->query("SELECT level FROM audit_log WHERE action = 'Server: Auftrag' ORDER BY id DESC LIMIT 1")->fetchColumn();
t(count($r) === 1 && $r[0]['action'] === 'matrix_bruecke' && $r[0]['arg'] === "discord verbinden $R 112233445566778899" && $r[0]['by'] === $suName && !isset($r[0]['otp'])
  && $audits('Server: Auftrag') === $b2 + 1 && $lvl === 'security', 'Superuser mit Step-up: Verbinden abgelegt, Audit „security“');
$clear();
t(throws(fn() => admin_mxb_post(current_user(), ['bruecke' => 'discord', 'op' => 'verbinden', 'raum' => $R18, 'fern' => '112233445566778899']), '/🔞/') && !$reqs(), '🔞-Raum (Liste der Webseite) → nie verbunden');
t(throws(fn() => admin_mxb_post(current_user(), ['bruecke' => 'discord', 'op' => 'verbinden', 'raum' => 'kein-raum', 'fern' => '1'])) && throws(fn() => admin_mxb_post(current_user(), ['bruecke' => 'slack', 'op' => 'an']))
  && throws(fn() => admin_mxb_post(current_user(), ['bruecke' => 'discord', 'op' => 'zugang'])) && !$reqs(), 'ungültige Raum-ID, fremde Brücke, „zugang“ (Token) über die Webseite → abgelehnt');
set_setting('discord_nsfw_off', '1');
t(throws(fn() => admin_mxb_post(current_user(), ['bruecke' => 'telegram', 'op' => 'an']), '/Not-Aus/') && throws(fn() => admin_mxb_post(current_user(), ['bruecke' => 'discord', 'op' => 'verbinden', 'raum' => $R, 'fern' => '112233445566778899']), '/Not-Aus/') && !$reqs(),
  'Not-Aus: Einschalten und Verbinden abgelehnt');
admin_mxb_post(current_user(), ['bruecke' => 'discord', 'op' => 'trennen', 'raum' => $R]);
t(count($reqs()) === 1 && $reqs()[0]['arg'] === "discord trennen $R", 'Not-Aus: Trennen geht (senkt keinen Schutz)');
$clear(); set_setting('discord_nsfw_off', '');
t(throws(fn() => sv_request('matrix_bruecke', 'discord an', '', user_load($SU)), '/Admin-App/') && !$reqs(), 'nie aus der Admin-App');
t(!mxb_allowed(['preview' => 2] + current_user()), '„Ansicht als Rolle“: kein Zugang');
// Besitzerin ohne RootAdmin-Eintrag: sieht Knöpfe, Auftrag erst nach „ghostnode rootadmin besitzerin“
$login($OWN); $stepup();
t(throws(fn() => admin_mxb_post(current_user(), ['bruecke' => 'discord', 'op' => 'an']), '/ghostnode rootadmin/') && !$reqs(), 'Besitzerin ohne Server-Eintrag: abgelehnt, Hinweis auf „ghostnode rootadmin …“');

// ---------- Anzeige
$login($SU); $stepup();
$html = sv_matrix_bruecken_card($mb, current_user(), true);
t(str_contains($html, 'panel sv-matrix-bruecken sz-m') && !str_contains($html, '<script') && !str_contains($html, 'onsubmit=') && str_contains($html, 'Plauderecke &lt;b&gt;')
  && str_contains($html, 'CLOUD Act') && str_contains($html, 'Wache trennte') && substr_count($html, 'value="sv_mxb"') >= 4 && str_contains($html, 'name="fern"'), 'Karte: Raster M, keine Skripte, Namen maskiert, CLOUD-Act-Hinweis, Knöpfe für Superuser');
t(sv_matrix_bruecken_card($mb, current_user(), false) === '' && !str_contains(json_encode($mb), 'token'), 'ohne GhostChat keine Karte; Stand ohne Tokens');
$mh = sv_matrix_card($st, null, current_user());
t(str_contains($mh, 'Integrations-Manager') && str_contains($mh, 'Scalar – externer Dienst (Element)') && str_contains($mh, 'erweiterungen ghostextensions') && str_contains($mh, 'JEDEM neuen Raum') && str_contains($mh, '--verschluesselung=alle|privat'),
  'GhostChat-Karte: Integrations-Manager (Scalar, extern) und Verschlüsselung „alle“');
$mh = sv_matrix_card(['integrations' => false, 'extensions' => 'ghostextensions', 'e2e' => 'privat'] + $st, null, current_user());
t(str_contains($mh, 'GhostExtensions – eigener Matrix-Erweiterungsdienst (Standard)') && str_contains($mh, 'privaten Räumen und Direktnachrichten'), 'GhostChat-Karte: Standard (GhostExtensions / privat)');
$mh = sv_matrix_card(['integrations' => false, 'extensions' => 'aus'] + $st, null, current_user());
t(str_contains($mh, 'aus – keine Widgets') && !str_contains($mh, 'GhostExtensions – eigener'), 'GhostChat-Karte: Integrations-Manager aus');
$tab = (string)file_get_contents($root . '/inc/admin/server_tab.php');
t(str_contains($tab, "sv_matrix_bruecken_card(\$s['matrix_bruecken'] ?? null") && str_contains((string)file_get_contents($root . '/admin.php'), 'MXB_ADMIN_ACTIONS'), 'Karte im Bereich Server, Aktion sv_mxb in admin.php');

// ---------- Werkzeug bruecke-pruefen (wie mx_bridge_allowed)
require_once $root . '/inc/modules/matrix.php';
$tool = (string)file_get_contents($root . '/tools/matrix-oidc.php');
t(!mx_bridge_allowed($R18) && mx_bridge_allowed($R) && !mx_bridge_allowed('kein') && str_contains($tool, "if (\$cmd === 'bruecke-pruefen')") && str_contains($tool, '$out[$id] = mx_bridge_allowed($id);'),
  'bruecke-pruefen (tools/matrix-oidc.php) = mx_bridge_allowed: 🔞 nein, anderer Raum (Raumversion 12) ja, ungültig nein');

@exec('rm -rf ' . escapeshellarg($tmp));
echo "\nmatrixbruecke_test ($engine): $n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
