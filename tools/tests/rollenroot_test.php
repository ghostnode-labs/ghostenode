<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests (Besitzerin 2026-12-20): RootAdmin/Besitzerin dürfen der Rolle „Gast“ alles außer 18+ geben; Gast-Automatik für die Registrierung;
 * feste Ränge „Besitzerin“/„RootAdmin“ (nur Optik). Nur Attrappen.
 *   php tools/tests/rollenroot_test.php   |   php tools/ci/my.php tools/tests/rollenroot_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$tmp = sys_get_temp_dir() . '/gnrr-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.88';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/admin/roles_tab.php';
require_once __DIR__ . '/../../inc/admin/debug_tab.php';
require_once __DIR__ . '/../../inc/admin/nav.php';
test_2fa_boot($tmp); ob_start();
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$PW = 'Test-Passwort-123!';
$mem = (int)site_db()->query("SELECT id FROM roles WHERE name = 'Mitglied'")->fetchColumn();
$owner = auth_create('besitzerin', $PW, 1, 'Besitzerin');
$adm = auth_create('admin2', $PW, 1, 'Admin Zwei');
$root = auth_create('rooti', $PW, $mem, 'Root');
file_put_contents(SV_SUPERUSERS_FILE, "# Test\nrooti\n");
$u = fn(int $i) => user_load($i);
$G = roles_guest_row(); $gid = (int)$G['id'];

// RootAdmin in eigener 2FA-Sitzung
test_2fa_session($root);
t(roles_root_session($u($root)), 'RootAdmin mit 2FA-Anmeldung erkannt – ' . $engine);
$n1 = roles_set_perms($u($root), $gid, ['chat.access', 'calendar.private']);
t(in_array('chat.access', roles_raw_perms($gid), true), 'RootAdmin gibt Gast chat.access (gespeichert)');
t(throws(fn() => roles_set_perms($u($root), $gid, ['chat.access', 'darkroom.access']), '/18\+/') && throws(fn() => roles_set_perms($u($root), $gid, ['nsfw.view']), '/18\+/')
  && throws(fn() => roles_set_perms($u($root), $gid, ['adult.moderate']), '/18\+/') && throws(fn() => roles_set_perms($u($root), $gid, ['ghost18.use']), '/18\+/'), '18+-Rechte für Gast: auch RootAdmin abgelehnt');
t(!array_intersect(roles_raw_perms($gid), ROLE_NSFW_PERMS), 'kein 18+-Recht gespeichert');
t(roles_guest_permissions(true) === ['calendar.private'], 'wirksam für Besucher bleibt nur die Ansehen-Liste (fail closed)');
// Vorschau zählt nie als RootAdmin
$pv = $u($root); $pv['preview'] = ['x' => 1];
t(throws(fn() => roles_set_perms($pv, $gid, ['chat.access', 'cloud.access'])) && !in_array('cloud.access', roles_raw_perms($gid), true), '„Ansicht als Rolle“ ist kein RootAdmin');
// normaler Admin: wie bisher
test_2fa_session($adm);
t(!roles_guest_perm_ok($u($adm), 'chat.access') && roles_guest_perm_ok($u($adm), 'calendar.private'), 'normaler Admin: Gast nur Ansehen-Liste');
t(throws(fn() => roles_set_perms($u($adm), $gid, ['chat.access', 'cloud.access'])), 'normaler Admin darf Gast kein cloud.access geben');
// Optik/Editor
test_2fa_session($root);
$h = ''; ob_start(); admin_roles_detail($u($root), roles_guest_row(), roles_all(), [], 'access', true, $mem); $h = ob_get_clean();
t(strpos($h, 'dieses Recht öffnet nur die Registrierung') !== false && strpos($h, 'Standardrolle (Mitglied)') !== false && strpos($h, 'Die Standardrolle hat dieses Recht nicht') !== false && strpos($h, 'Registrierung per E-Mail/Passwort ist automatisch an') !== false, 'Editor (RootAdmin, Gast, Zugang): Info statt Sperre + Registrierungs-Hinweis');
test_2fa_session($adm); ob_start(); admin_roles_detail($u($adm), roles_guest_row(), roles_all(), [], 'access', false, $mem); $h2 = ob_get_clean();
t(strpos($h2, 'Braucht ein Konto – für Gäste nicht möglich.') !== false, 'Editor (normaler Admin): Sperre wie bisher');
test_2fa_session($root); ob_start(); admin_roles_detail($u($root), roles_guest_row(), roles_all(), [], 'perms', true, $mem); $h3 = ob_get_clean();
t(strpos($h3, 'nie für Gäste – Altersprüfung nötig') !== false && !preg_match('/name="perms\[\]" value="(nsfw\.view|darkroom\.access|adult\.moderate)"/', $h3), 'Editor: 18+-Zeilen nur als Info, kein Schalter');

// Gast-Automatik Registrierung
test_2fa_session($root);
set_setting('reg_mode', 'off');
roles_set_perms($u($root), $gid, ['calendar.private']);
t(acc_reg_mode() === 'off' && !acc_reg_auto_perms(), 'Gast ohne Dienst: Admin-Einstellung gilt (aus)');
roles_set_perms($u($root), $gid, ['calendar.private', 'chat.access']);
t(acc_reg_mode() === 'open' && acc_reg_auto_perms() === ['chat.access'] && acc_open(), 'Gast mit GhostChat → Registrierung automatisch offen');
t(!acc_open_discord() && throws(fn() => acc_create_from_discord(['id' => '999001', 'username' => 'discauto', 'verified' => false])), 'Gast-Automatik öffnet nur E-Mail/Passwort – nie Konten über Discord');
roles_set_perms($u($root), $gid, ['mail.webmail', 'mail.send']);
t(acc_reg_mode() === 'off' && !acc_open(), 'Gast nur mit Mail-Rechten → nicht ausgelöst');
roles_set_perms($u($root), $gid, ['mail.webmail', 'cloud.access']);
t(acc_reg_mode() === 'open', 'Mail + GhostCloud → offen');
roles_set_perms($u($root), $gid, []);
t(acc_reg_mode() === 'off', 'wieder aus → zurück zur Admin-Einstellung');
set_setting('reg_mode', 'invite');
t(acc_reg_mode() === 'invite', 'Admin-Einstellung „Einladung“ bleibt ohne Gast-Dienst');

// feste Ränge
test_2fa_session($root);
$def = roles_pseudo_style('owner');
t($def === ['Besitzerin', '#f3c262', '👑'] && roles_pseudo_style('root')[0] === 'RootAdmin', 'feste Ränge: Standardoptik');
t(roles_pseudo_members('owner') === ['besitzerin'] && roles_pseudo_members('root') === ['rooti'], 'Mitglieder: Besitzerin = Konto, RootAdmin = Server-Liste');
t(throws(fn() => roles_pseudo_set_perms($u($root), 'root', ['chat.access'])) && throws(fn() => admin_roles_post('rl_pseudo_perms', ['rank' => 'owner', 'perms' => ['x']])), 'Rechte der festen Ränge: immer abgelehnt');
t(!throws(fn() => roles_pseudo_save($u($root), 'root', ['name' => 'Wurzel', 'color' => '#88ddaa', 'icon' => '🌳'])) && roles_pseudo_style('root') === ['Wurzel', '#88ddaa', '🌳'], 'RootAdmin ändert Optik von RootAdmin');
roles_pseudo_save($u($root), 'root', ['name' => 'Wurzel', 'color' => '#112233', 'icon' => '🌳']);
t(roles_pseudo_style('root')[1] !== '#112233' && roles_contrast(roles_pseudo_style('root')[1]) >= ROLE_MIN_CONTRAST, 'zu dunkle Rangfarbe wird lesbar aufgehellt (≥ 4.5:1)');
test_2fa_session($root);
t(throws(fn() => roles_pseudo_save($u($root), 'owner', ['name' => 'X', 'color' => '#112233', 'icon' => 'x'])), 'RootAdmin ändert Besitzerin-Optik nicht');
test_2fa_session($adm);
t(throws(fn() => roles_pseudo_save($u($adm), 'root', ['name' => 'X', 'color' => '#112233', 'icon' => 'x'])) && roles_pseudo_style('root')[0] === 'Wurzel', 'normaler Admin: Optik abgelehnt');
test_2fa_session($owner);
t(!throws(fn() => roles_pseudo_save($u($owner), 'owner', ['name' => 'Chefin', 'color' => '#abcdef', 'icon' => '👸'])) && roles_pseudo_style('owner')[0] === 'Chefin', 'Besitzerin ändert ihre Optik');
t(throws(fn() => roles_pseudo_save($u($owner), 'owner', ['name' => 'X', 'color' => 'rot', 'icon' => 'x'])), 'ungültige Farbe abgelehnt');
$pv = $u($owner); $pv['preview'] = ['x' => 1];
t(throws(fn() => roles_pseudo_save($pv, 'owner', ['name' => 'Y', 'color' => '#abcdef', 'icon' => 'x'])), '„Ansicht als Rolle“: Optik gesperrt');
ob_start(); admin_roles_view($u($owner)); $pg = ob_get_clean();
t(strpos($pg, 'Chefin') !== false && strpos($pg, 'Wurzel') !== false, 'Rollenliste zeigt beide festen Ränge mit gespeicherter Optik');

// Kategorien + Emoji: jedes Recht genau eine Kategorie, nicht-leeres Emoji; keine Karteileichen
$noCat = array_values(array_filter(array_keys(PERMISSIONS), fn($k) => !isset(PERMISSION_META[$k]) || !isset(PERMISSION_CATEGORIES[PERMISSION_META[$k][0]])));
$noEmoji = array_values(array_filter(array_keys(PERMISSIONS), fn($k) => trim((string)(PERMISSION_META[$k][1] ?? '')) === ''));
$stale = array_values(array_diff(array_keys(PERMISSION_META), array_keys(PERMISSIONS)));
t(!$noCat, 'jedes Recht hat genau eine Kategorie' . ($noCat ? ' – fehlt: ' . implode(', ', $noCat) : ''));
t(!$noEmoji && !$stale, 'jedes Recht hat ein Emoji, keine Einträge ohne Recht' . ($stale ? ' – ' . implode(', ', $stale) : ''));
t(!array_diff(ROLE_NSFW_PERMS, array_keys(array_filter(PERMISSION_META, fn($m) => $m[0] === 'adult'))), 'alle 18+-Rechte liegen in der Kategorie 🔞 18+');
test_2fa_session($owner);
$_GET = ['tab' => 'roles', 'role' => (string)$mem];
ob_start(); admin_roles_view($u($owner)); $pg = ob_get_clean();
t(substr_count($pg, '<details class="rl-pg"') >= 3 && strpos($pg, ' von ') !== false && strpos($pg, 'aria-hidden="true">🔞</span>') !== false, 'Editor: Kategorien als details mit „x von y an“ und Emoji (aria-hidden)');

// ---------- 🐞 Debug-Rechte ----------
test_2fa_session($root);
$R = $u($root); $A = $u($adm); $O2 = $u($owner);
t(!array_diff(DEBUG_PERMS, array_keys(PERMISSIONS)) && !array_diff(DEBUG_PERMS, ROLE_ROOT_GRANT_PERMS) && !array_diff(DEBUG_PERMS, array_keys(array_filter(PERMISSION_META, fn($m) => $m[0] === 'debug'))), 'Debug-Rechte: registriert, Kategorie 🐞 Debug, nur RootAdmin/Besitzerin vergeben');
foreach (DEBUG_PERMS as $dp) {
    t(dbg_can($R, $dp) && dbg_can($O2, $dp) && !dbg_can($A, $dp), $dp . ': RootAdmin/Besitzerin ja, normaler Admin nein');
    t(roles_guest_hard_stop($dp) && throws(fn() => roles_set_perms($R, $gid, [$dp])) && !in_array($dp, roles_raw_perms($gid), true), $dp . ': Gast abgelehnt (auch von RootAdmin)');
}
// log_view
$lf = $tmp . '/php.log'; $lines = [];
for ($i = 0; $i < 250; $i++) $lines[] = "[20-Dec-2026] PHP Warning: zeile $i fuer test@example.com token=ABCDEF1234567890ABCDEF1234567890 Bearer abcdefghijklmnop1234 password=geheim123";
$lines[] = '[20-Dec-2026] PHP Notice: in g18.php Zeile 5 nsfw';
file_put_contents($lf, implode("\n", $lines) . "\n");
$tail = dbg_log_tail(200, $lf);
$joined = implode("\n", $tail);
t(count($tail) === 200 && strpos($joined, 'example.com') === false && strpos($joined, 'ABCDEF1234567890') === false && strpos($joined, 'abcdefghijklmnop') === false && strpos($joined, 'geheim123') === false && strpos($joined, '[mail]') !== false, 'log_view: 200 Zeilen, E-Mail/Token/Bearer/Passwort maskiert');
t(strpos($joined, 'g18.php') === false && strpos($joined, '18+-Bezug ausgelassen') !== false, 'log_view: Zeilen mit 18+-Bezug ausgelassen');
ini_set('error_log', $lf); ini_set('log_errors', '0');
t(count(dbg_log_view($R)) === 200 && throws(fn() => dbg_log_view($A), '/fehlt das Recht/'), 'log_view: mit Recht ja, ohne Recht abgelehnt');
// mail_preview: nie senden
$mp = dbg_mail_preview($R, 'register');
t($mp['sent'] === false && strpos($mp['to'], '.invalid') !== false && throws(fn() => dbg_mail_preview($A, 'register')) && throws(fn() => dbg_mail_preview($R, 'xyz')), 'mail_preview: Dummy-Daten, sent=false, ohne Recht/unbekannt abgelehnt');
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/debugtools.php');
t(!preg_match('/\b(mail|mb_send_mail|mail_send|wm_send|smtp)\s*\(/i', preg_replace('/\/\*.*?\*\/|\/\/[^\n]*/s', '', $src)), 'mail_preview: Modul enthält keinen Sendeaufruf');
// cache_clear
@mkdir(DATA_DIR . '/cache', 0700, true); file_put_contents(DATA_DIR . '/cache/x.json', '{}');
t(throws(fn() => dbg_cache_clear($R, false), '/bestätigen/') && is_file(DATA_DIR . '/cache/x.json') && throws(fn() => dbg_cache_clear($A, true)), 'cache_clear: ohne Bestätigung/Recht abgelehnt');
t(dbg_cache_clear($R, true) >= 1 && !is_file(DATA_DIR . '/cache/x.json'), 'cache_clear: mit Bestätigung geleert');
// flags + explain + panel
$fl = dbg_flags($R); $flat = json_encode($fl);
t(count($fl) >= 4 && throws(fn() => dbg_flags($A)) && strpos($flat, 'Registrierung (wirksam)') !== false, 'flags: Schalter lesbar, ohne Recht abgelehnt');
t(strpos(dbg_perm_explain($R, $A, 'users.manage'), 'erlaubt') === 0 && strpos(dbg_perm_explain($R, $A, 'debug.panel'), 'verboten') === 0 && throws(fn() => dbg_perm_explain($A, $A, 'users.manage')), 'perm_explain: erlaubt/verboten mit Grund, ohne Recht abgelehnt');
t(dbg_panel_html($R) === '' && !dbg_panel_on(), 'Debug-Leiste: Standard aus (auch für RootAdmin)');
t(dbg_panel_set($R, true) !== '' && strpos(dbg_panel_html($R), 'Debug-Leiste aus') !== false && strpos(dbg_panel_html($R), '<details') !== false && strpos(dbg_panel_html($R), 'name="tab" value="debug"') !== false && dbg_panel_html($A) === '' && throws(fn() => dbg_panel_set($A, true)), 'Debug-Leiste: selbst eingeschaltet → eingeklappte Pille mit „aus“-Knopf; ohne Recht nie');
dbg_panel_set($R, false);
t(dbg_panel_html($R) === '', 'Debug-Leiste: wieder aus');
t(dbg_preview_any_ok($R) && !dbg_preview_any_ok($A), 'preview_any: nur mit Recht');

// ---------- 🐞 18+ für Gast (nur Debug) ----------
set_setting('debug_guest_adult_until', '0');
t(throws(fn() => roles_guest_adult_debug_set($R, true, false), '/Verstanden/') && !roles_guest_adult_debug_on(), 'Debug-Schalter: Einschalten ohne „Verstanden“ serverseitig abgelehnt');
t(throws(fn() => roles_guest_adult_debug_set($A, true, true)) && !roles_guest_adult_debug_on(), 'Debug-Schalter: normaler Admin abgelehnt');
$pvx = $R; $pvx['preview'] = ['x' => 1];
t(throws(fn() => roles_guest_adult_debug_set($pvx, true, true)), 'Debug-Schalter: nie in „Ansicht als Rolle“');
roles_guest_adult_debug_set($R, true, true);
t(roles_guest_adult_debug_on() && abs(roles_guest_adult_debug_until() - (time() + 7200)) < 5, 'Debug-Schalter: nach „Verstanden“ an, 2 Stunden');
t(roles_guest_adult_debug_for($R) && roles_guest_adult_debug_for($O2) && !roles_guest_adult_debug_for($A) && !roles_guest_adult_debug_for(null), 'Debug-Schalter gilt nur für Besitzerin/RootAdmin, nie für andere/anonym');
t(strpos(roles_guest_adult_debug_interstitial($R, 'g18.php'), 'Bist du schon 18?') !== false && roles_guest_adult_debug_interstitial(null, 'g18.php') === '' && roles_guest_adult_debug_interstitial($A, 'g18.php') === '', 'Ja/Nein-Zwischenseite nur für Besitzerin/RootAdmin in der Vorschau, echte Gäste nie');
t(roles_guest_adult_debug_answer($R, true) && roles_guest_adult_debug_passed($R) && !roles_guest_adult_debug_answer($R, false) && !roles_guest_adult_debug_passed($R) && !roles_guest_adult_debug_answer($A, true), 'JA/NEIN: sitzungsgebunden, NEIN setzt zurück, normaler Admin nie');
// echte anonyme Anfrage bleibt blockiert (Schalter AN)
$sess = $_SESSION; $_SESSION = []; current_user(true);
t(roles_guest_adult_debug_on() && !can('nsfw.view') && !can('nsfw.browse') && !can('darkroom.access') && !array_intersect(roles_guest_permissions(true), ROLE_NSFW_PERMS) && !roles_guest_adult_debug_for(current_user()) && roles_guest_adult_debug_interstitial(current_user(), 'g18.php') === '',
    'anonyme Anfrage bei eingeschaltetem Debug-Schalter: 18+ gesperrt, nie die Ja/Nein-Frage');
$_SESSION = $sess; current_user(true);
// Not-Aus sperrt den Weg
set_setting('discord_nsfw_off', '1');
t(!roles_guest_adult_debug_for($R) && roles_guest_adult_debug_interstitial($R, 'g18.php') === '' && throws(fn() => roles_guest_adult_debug_set($R, true, true), '/Not-Aus/'), 'Not-Aus sperrt auch den Debug-Weg');
set_setting('discord_nsfw_off', '');
// Ablauf nach 2 h
set_setting('debug_guest_adult_until', (string)(time() - 1));
t(!roles_guest_adult_debug_on() && !roles_guest_adult_debug_for($R), 'Debug-Schalter läuft nach Ablauf von selbst aus');
// Editor-Seite: Karte + Schalter
test_2fa_session($root);
$_GET = ['tab' => 'roles', 'role' => (string)$gid, 'rt' => 'perms'];
ob_start(); admin_roles_view($u($root)); $pgg = ob_get_clean();
t(strpos($pgg, 'Verstanden') !== false && strpos($pgg, 'JMStV') !== false && strpos($pgg, 'id="rlDbgGo" disabled') !== false && strpos($pgg, 'Wirkt nur in deiner Vorschau') !== false && strpos($pgg, 'id="debug"') === false, 'Editor: Warnung, „Verstanden“, Einschalten-Knopf (bis Haken deaktiviert); Debug-Karte nicht mehr im Rollen-Editor');

// ---------- 🐞 Debug-Seite (System → Debug), 403-Warum, preview_any ----------
test_2fa_session($root);
$only = roles_create($u($root), ['name' => 'Nur Debug', 'color' => '#aabbcc']);
roles_set_perms($u($root), $only, ['debug.flags', 'debug.perm_explain', 'debug.panel', 'debug.cache_clear', 'debug.preview_any']);
$dbgU = auth_create('debuggerin', $PW, $only, 'Debuggerin');
$D = $u($dbgU);
t(dbg_can($D, 'debug.flags') && !in_array('roles.manage', $D['permissions'], true) && !in_array('system.manage', $D['permissions'], true), 'Debug-Rolle: hat debug.*, aber weder roles.manage noch system.manage');
test_2fa_session($dbgU); $D = $u($dbgU);
ob_start(); admin_debug_view($D); $dv = ob_get_clean();
t(strpos($dv, 'id="dbg-flags"') !== false && strpos($dv, 'id="dbg-why"') !== false && strpos($dv, 'id="dbg-panel"') !== false && strpos($dv, 'id="dbg-cache"') !== false && strpos($dv, 'id="dbg-preview"') !== false
  && strpos($dv, 'id="dbg-log"') === false && strpos($dv, 'id="dbg-mail"') === false, 'System → Debug: nur Abschnitte, für die das jeweilige Recht da ist');
t(admin_debug_post('dbg_panel', ['on' => '1']) !== '' && dbg_panel_on() && throws(fn() => admin_debug_post('dbg_cache', []), '/bestätigen/') && DEBUG_ADMIN_ACTIONS['dbg_cache'] === 'debug.cache_clear' && DEBUG_ADMIN_ACTIONS['dbg_panel'] === 'debug.panel', 'Debug-Aktionen: je eigenes Recht, Leiste einschaltbar, Leeren braucht Bestätigung');
dbg_panel_set($D, false);
// Tab sichtbar mit einem debug.*-Recht (Liste „eines von“)
t(DEBUG_ADMIN_TABS['debug'][2] === DEBUG_PERMS && ADMIN_NAV_GROUPS['server'][2] && in_array('debug', ADMIN_NAV_GROUPS['server'][2], true), 'Menü: Reiter „Debug“ in der Gruppe System, sichtbar mit jedem debug.*-Recht');
// Warum-Zeile
t(strpos(dbg_why_line($D, 'users.manage'), 'Warum?') === 0 && dbg_why_line($D, 'nsfw.view') === '' && dbg_why_line($D, 'darkroom.access') === '' && dbg_why_line($A, 'users.manage') === '' && dbg_why_line(null, 'users.manage') === '', '403-Warum: nur mit debug.perm_explain, nie bei 18+-Rechten');
$tabs = (string)file_get_contents(__DIR__ . '/../../inc/core/auth.php');
t(substr_count($tabs, 'dbg_why_line(current_user()') >= 2, '403-Seiten (require_permission, guard_post) hängen die Warum-Zeile an');
// preview_any
test_2fa_session($root);
$norm = roles_create($u($root), ['name' => 'Testrolle P', 'color' => '#334455']);
$sysR = role_row(1);
$gR = roles_guest_row();
t(roles_preview_why($D, role_row($norm)) === '', 'preview_any: normale Rolle ohne roles.manage erlaubt');
t(roles_preview_why($D, $sysR) !== '' && roles_preview_why($D, $gR) !== '', 'preview_any: nie Systemrolle, nie Gast');
$r18n = roles_create($u($root), ['name' => '🔞 Testrolle 18', 'color' => '#334456']);
$r18p = roles_create($u($root), ['name' => 'Testrolle Q', 'color' => '#334457']); roles_set_perms($u($root), $r18p, ['nsfw.view']);
t(roles_preview_why($D, role_row($r18n)) !== '' && roles_preview_why($D, role_row($r18p)) !== '', 'preview_any: nie 18+-Rollen (Name oder 18+-Recht)');
ob_start(); admin_debug_view($D); $dv2 = ob_get_clean();
t(strpos($dv2, 'Testrolle P') !== false && strpos($dv2, 'Testrolle 18') === false && strpos($dv2, 'Testrolle Q') === false, 'Debug-Seite: 18+-Rollen stehen nicht in der Vorschau-Liste');
$plain2 = auth_create('ohnedebug', $PW, $mem, 'Ohne');
t(roles_preview_why($u($plain2), role_row($norm)) !== '', 'ohne preview_any und ohne roles.manage: abgelehnt');
$pvD = $D; $pvD['preview'] = $norm;
t(roles_preview_why($pvD, role_row($norm)) !== '' && !roles_is_owner($pvD) && !roles_root_session($pvD), 'Vorschau zählt nie als RootAdmin/Besitzerin, keine Vorschau in der Vorschau');
$ra = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(strpos($ra, "dbg_preview_any_ok(current_user())") !== false, 'admin.php: guard_post lässt preview_start mit debug.preview_any ohne roles.manage zu');
// Flags: Not-Aus
test_2fa_session($root); set_setting('discord_nsfw_off', '1'); $fl = json_encode(dbg_flags($R), JSON_UNESCAPED_UNICODE);
t(strpos($fl, 'aus (Not-Aus)') !== false, 'Schalter-Ansicht: „18+ für Gast: aus (Not-Aus)“ bei Not-Aus');
set_setting('discord_nsfw_off', '');
echo "\n" . ($n - $fails) . '/' . $n . " Tests ok (" . $engine . ")\n";
exit($fails ? 1 : 0);
