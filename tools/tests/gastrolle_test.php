<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 👤 Rolle „Gast“ (Besucher ohne Konto), 🔑 Reiter „Zugang“, 💬 chat.create (Räume in GhostChat erstellen) und „neue Rollen bekommen
 * 2FA beim Anmelden“ (Besitzerin, 2026-12-13/14; inc/core/roles.php, inc/admin/roles_tab.php, Migration 15, inc/modules/matrix.php).
 * Nur Attrappen – keine echten Konten, kein Synapse.
 *   php tools/tests/gastrolle_test.php            (SQLite)
 *   php tools/ci/my.php tools/tests/gastrolle_test.php   (gleiche Tests gegen ein lokales Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngast-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');   // 👑 RootAdmin-Liste (Wegwerf-Datei)
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/modules/webapi.php';
require_once __DIR__ . '/../../inc/modules/matrix.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/roles_tab.php';
session_save_path($tmp); session_name('GNGASTTEST'); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$throws = function (callable $f, string $part = '') { try { $f(); return false; } catch (Throwable $e) { return $part === '' || mb_stripos($e->getMessage(), $part) !== false; } };
$rid = fn(string $name) => (int)$one('SELECT id FROM roles WHERE name = ?', [$name]);
$sorted = function (array $l) { sort($l); return $l; };

// ---------- Migration 15: Rolle „Gast“ ----------
$G = roles_guest_row();
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 15 && $G && $G['name'] === 'Gast' && role_kind($G) === 'gast' && role_is_guest($G) && (int)$G['position'] === 0
    && (int)$G['is_system'] === 0 && !roles_raw_perms((int)$G['id']), 'Migration 15: Rolle „Gast“ (Art gast, ganz unten, ohne Rechte) – ' . $engine);
$cnt = (int)$one('SELECT COUNT(*) FROM roles');
site_guest_seed($db); site_guest_seed($db);
t((int)$one('SELECT COUNT(*) FROM roles') === $cnt, 'Seed zweimal: keine zweite Gast-Rolle');
$mem = $rid('Mitglied');
$all = array_values(roles_all());
t($sorted(role_permissions($mem)) === ['calendar.private', 'community.use', 'ghosttranslate.use', 'media.browse', 'planer.use', 'push.use'] && roles_default_id() === $mem && (int)$all[count($all) - 1]['id'] === (int)$G['id'],
    'Ohne Rechteverlust: Mitglied behält seine Rechte, bleibt Standardrolle; Gast steht ganz unten');
// Name schon vergeben → „Gast (ohne Konto)“ (eigene Rolle bleibt unverändert)
$db->prepare('DELETE FROM roles WHERE id = ?')->execute([(int)$G['id']]);
$db->prepare("INSERT INTO roles (name, description, color) VALUES ('Gast', 'meine eigene', '#7fd4a8')")->execute();
site_guest_seed($db);
$G2 = roles_guest_row();
t($G2 && $G2['name'] === 'Gast (ohne Konto)' && $one("SELECT description FROM roles WHERE name = 'Gast'") === 'meine eigene', 'Gleichnamige eigene Rolle „Gast“ bleibt; neue heißt „Gast (ohne Konto)“');
$db->prepare("DELETE FROM roles WHERE name = 'Gast' AND kind = 'normal'")->execute();
$db->prepare('UPDATE roles SET name = ? WHERE id = ?')->execute(['Gast', (int)$G2['id']]);
$G = roles_guest_row(); $gid = (int)$G['id'];

// ---------- Konten ----------
$PW = 'Test-Passwort-123!';
$owner = auth_create('besitzerin', $PW, 1, 'Besitzerin');
$adm2 = auth_create('admin2', $PW, 1, 'Admin Zwei');
$root = auth_create('rooti', $PW, $mem, 'Root');
$plain = auth_create('mitglied', $PW, $mem, 'Mitglied');
$O = fn() => user_load($owner); $A = fn() => user_load($adm2);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\nrooti\n");
t(roles_owner_id() === $owner && roles_is_superuser(user_load($root)), 'Besitzerin + RootAdmin (Liste) eingerichtet');

// ---------- Gast: nie vergebbar, fest ----------
t(roles_assign_why($O(), user_load($plain), $G) !== '' && $throws(fn() => roles_assign($O(), $plain, $gid, ['via' => 'web']), 'ohne Konto'), 'Gast lässt sich keinem Konto geben (auch nicht durch die Besitzerin)');
t($throws(fn() => roles_delete($O(), $gid), 'Gast') && $throws(fn() => roles_duplicate($O(), $gid)) && role_row($gid) !== null, 'Gast: nicht löschbar, nicht kopierbar');
t($throws(fn() => roles_update($O(), $gid, ['kind' => 'normal'])) && $throws(fn() => roles_update($O(), $gid, ['name' => 'Besuch'])) && role_kind(role_row($gid)) === 'gast', 'Gast: Art und Name bleiben fest');
$nr = roles_create($O(), ['name' => 'Testrolle']);
t($throws(fn() => roles_update($O(), $nr, ['kind' => 'gast'])) && role_kind(role_row($nr)) === 'normal', 'Keine andere Rolle wird zur Art „gast“');
t(role_is_fixed($G) && !in_array($gid, array_map(fn($r) => (int)$r['id'], roles_assignable_for($O(), user_load($plain))), true), 'Gast: fest in der Rangfolge, nicht im ＋-Menü');
set_setting('reg_role', (string)$gid);
t(acc_reg_role() === null, 'Gast nie als Registrierungs-Rolle (Registrierung bleibt ein eigener Schalter)');
set_setting('reg_role', (string)$mem);

// ---------- Gast: nur die sichere Liste ----------
foreach (['chat.access', 'admin.access', 'nsfw.view', 'darkroom.access', 'calendar.edit'] as $bad)   // Besitzerin/RootAdmin dürfen mehr (2026-12-20, rollenroot_test.php) – normale Admins nicht
    t($throws(fn() => roles_set_perms($A(), $gid, [$bad])) && !in_array($bad, roles_raw_perms($gid), true), 'Gast bekommt „' . $bad . '“ nie von normalen Admins');
foreach (['nsfw.view', 'darkroom.access', 'adult.moderate'] as $bad)
    t($throws(fn() => roles_set_perms($O(), $gid, [$bad]), '18+') && !in_array($bad, roles_raw_perms($gid), true), '18+-Recht „' . $bad . '“ nie auf Gast (auch nicht von der Besitzerin)');
t(!array_intersect(ROLE_GUEST_SAFE_PERMS, array_merge(ROLE_NSFW_PERMS, ROLE_OWNER_GRANT_PERMS, ROLE_OWNER_TOGGLE_PERMS))
    && !array_filter(ROLE_GUEST_SAFE_PERMS, fn($p) => preg_match('/\.(edit|manage|upload|create|admin|moderate|send|submit|write|access)$/', $p)), 'Sichere Liste: nur Ansehen, nie 18+/Verwaltung/Schreiben');
t(!can('calendar.private') && roles_guest_permissions(true) === [], 'Ohne Recht an der Gast-Rolle: Besucher ohne Konto haben nichts');
roles_set_perms($O(), $gid, ['calendar.private']);
t(can('calendar.private') && !can('calendar.edit') && !can('admin.access') && roles_guest_permissions() === ['calendar.private'], 'Gast-Recht „private Termine ansehen“ wirkt für Besucher ohne Konto (can())');
$db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$gid, 'nsfw.view']);   // von Hand in die DB geschrieben
$db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$gid, 'chat.access']);
t(!in_array('nsfw.view', roles_guest_permissions(true), true) && !can('nsfw.view') && !can('chat.access'), 'Auch von Hand eingetragene Rechte außerhalb der Liste wirken für Gäste nie');
$db->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission IN ('nsfw.view', 'chat.access')")->execute([$gid]);
$ug = user_load($plain);
t(!in_array('calendar.private', array_diff($ug['permissions'], role_permissions($mem)), true) && roles_perms_of([$G])[0] === [], 'Gast gibt Konten nie Rechte (roles_perms_of überspringt die Art „gast“)');
[$c, $skip] = roles_copy_perms($O(), $gid, 1);
t(!array_intersect(roles_raw_perms($gid), ROLE_NSFW_PERMS) && !in_array('darkroom.access', roles_raw_perms($gid), true) && in_array('calendar.private', roles_raw_perms($gid), true) && $skip > 0, 'Rechte kopieren auf Gast: nie 18+ (Besitzerin darf sonst mehr)');
roles_set_perms($O(), $gid, ['calendar.private']);

// ---------- 💬 chat.create ----------
t(isset(PERMISSIONS['chat.create'], ROLE_PERM_TITLES['chat.create']) && in_array('chat.create', ROLE_OWNER_TOGGLE_PERMS, true), 'Recht chat.create vorhanden, nur durch die Besitzerin');
t(in_array('chat.create', $O()['permissions'], true), 'Besitzerin hat chat.create immer');
t(!in_array('chat.create', user_load($root)['permissions'], true) && in_array('darkroom.access', user_load($root)['permissions'], true), 'RootAdmin bekommt chat.create NICHT automatisch (alle anderen Rechte schon)');
t(!in_array('chat.create', $A()['permissions'], true) && !in_array('chat.create', role_permissions(1, true), true) && !wa_can($A(), 'chat.create'), 'Systemrolle Admin: chat.create nicht automatisch (auch nicht über die Web-API)');
t(!in_array('chat.create', user_load($plain)['permissions'], true), 'Neues Recht: Mitglied ohne chat.create (Standard aus)');
t($throws(fn() => roles_set_access($A(), $mem, ['chat.access', 'chat.create']), 'Besitzerin') && !in_array('chat.create', roles_raw_perms($mem), true), 'Admin kann chat.create nicht vergeben');
t($throws(fn() => roles_set_access(user_load($root), $mem, ['chat.create'])) && !roles_can_grant(user_load($root), 'chat.create') && roles_can_grant(user_load($root), 'links.edit'), 'RootAdmin kann chat.create nicht vergeben');
roles_set_access($O(), $mem, ['chat.access', 'chat.create', 'media.browse']);
t(in_array('chat.create', user_load($plain)['permissions'], true) && $sorted(roles_raw_perms($mem)) === ['calendar.private', 'chat.access', 'chat.create', 'media.browse'],
    'Besitzerin schaltet chat.create + chat.access für Mitglied an – andere Rechte bleiben');
roles_set_access($O(), 1, ['chat.create']);
t(in_array('chat.create', $A()['permissions'], true) && in_array('chat.create', role_permissions(1, true), true), 'Besitzerin schaltet chat.create an der Systemrolle Admin an');
t($throws(fn() => roles_set_access($A(), 1, [])), 'Systemrolle: Zugang ändert nur die Besitzerin');
roles_set_access($O(), 1, []);
t(!in_array('chat.create', $A()['permissions'], true) && count(role_permissions(1, true)) === count(array_diff(array_keys(PERMISSIONS), roles_owner_add_perms(), ROLE_ROOT_GRANT_PERMS, ROLE_SINGLE_ONLY_PERMS)), '… und wieder aus (Systemrolle behält alle übrigen Rechte)');
// Admin behält chat.create einer Rolle beim Speichern, auch wenn er es selbst nicht vergeben darf
roles_set_perms($A(), $mem, array_merge(roles_raw_perms($mem), ['links.edit']));
roles_set_access($A(), $mem, ['chat.access', 'chat.create', 'media.browse']);
t(in_array('chat.create', roles_raw_perms($mem), true) && in_array('links.edit', roles_raw_perms($mem), true), 'Admin speichert Rechte/Zugang: chat.create der Besitzerin bleibt erhalten');
roles_set_access($A(), $mem, ['chat.access', 'media.browse']);
t(!in_array('chat.create', roles_raw_perms($mem), true), 'Entziehen darf, wer die Rolle verwalten darf');
roles_set_access($O(), $mem, ['chat.access', 'chat.create', 'media.browse']);
// Matrix: wer darf Räume anlegen?
t(mx_creator_subs([(string)$plain, (string)$root, (string)$owner, 'x1', '999999']) === [(string)$plain, (string)$root, (string)$owner], 'mx_creator_subs: über die Rolle Mitglied (auch der RootAdmin – nur über die Rolle) + Besitzerin; ungültige/unbekannte nie');

// ---------- 🔑 Zugang: nie 18+ ----------
$acc = roles_access_perms();
t(isset($acc['chat.access'], $acc['chat.create'], $acc['pixelfed.access'], $acc['social.access'], $acc['cloud.access'], $acc['docs.access'], $acc['panel.access'])
    && !array_intersect(array_keys($acc), ROLE_NSFW_PERMS) && !isset($acc['darkroom.access']) && !array_diff(array_keys($acc), array_keys(PERMISSIONS)), 'Zugang: echte Dienst-Rechte, nie 18+');
t($throws(fn() => roles_set_access($O(), $mem, ['chat.access', 'darkroom.access']), '18+') && !in_array('darkroom.access', roles_raw_perms($mem), true), 'Zugang: 18+-Recht einschalten wird abgelehnt (auch für die Besitzerin)');
t($throws(fn() => roles_set_access($A(), $gid, ['chat.access']), 'Ansehen'), 'Zugang für Gast: Dienste brauchen ein Konto (normaler Admin)');

// ---------- 🔐 neue Rollen: 2FA beim Anmelden ----------
t(twofa_role_level(role_row($nr)) === 'login', 'Neue Rolle: „2FA beim Anmelden“');
t(twofa_role_level(role_row($mem)) === 'aus', 'Bestehende Rollen bleiben, wie sie waren (Mitglied: keine Pflicht)');
$map = twofa_role_map(); $map[$nr] = 'passkey'; set_setting('twofa_roles', json_encode($map));
$cp = roles_duplicate($O(), $nr);
t(twofa_role_level(role_row($cp)) === 'passkey', 'Kopie einer „nur Passkey“-Rolle behält die strengere Stufe');
$tr = roles_create($O(), ['name' => 'Trenner X', 'kind' => 'trenner']);
t(!isset(twofa_role_map()[$tr]) && twofa_role_level($G) === 'aus', 'Trenner und Gast: keine 2FA-Pflicht (kein Konto/keine Rechte)');
$fr = roles_create($A(), ['name' => 'Farbe X', 'kind' => 'farbe']);
roles_update($A(), $fr, ['kind' => 'normal']);
t(twofa_role_level(role_row($fr)) === 'login', 'Farbrolle → normale Rolle: bekommt den 2FA-Standard wie eine neue Rolle (kein Umweg)');

// ---------- Darstellung ----------
$_GET = ['tab' => 'roles', 'role' => (string)$mem, 'rt' => 'access'];
ob_start(); admin_roles_view($O()); $html = ob_get_clean();
t(strpos($html, 'id="rlp-access"') !== false && strpos($html, '>Zugang') !== false && strpos($html, 'value="rl_access"') !== false && strpos($html, 'Räume erstellen') !== false
    && strpos($html, 'RootAdmin: nur über eine Rolle') !== false, 'Reiter „🔑 Zugang“: Dienste, wer sie hat (bis RootAdmin), eigenes Formular');
preg_match('/id="rlp-access".*?<\/form><\/div>/s', $html, $m);
t(!empty($m) && strpos($m[0], 'darkroom') === false && strpos($m[0], '🔞') === false && strpos($m[0], 'nsfw') === false, 'Reiter „Zugang“ zeigt nie 18+-Rechte');
preg_match('/id="rlp-perms".*?<\/form>/s', $html, $mp);
t(!empty($mp) && strpos($mp[0], 'value="chat.access"') === false && strpos($mp[0], 'value="links.edit"') !== false, 'Dienst-Rechte stehen nur im Reiter „Zugang“, nicht doppelt bei „Berechtigungen“');
t(stripos($html, '<script') === false && !preg_match('/\son[a-z]+\s*=/i', $html) && substr_count($html, 'btn-gold') === 1, 'Ohne Inline-Skripte, genau eine hervorgehobene Aktion');
$_GET = ['tab' => 'roles', 'role' => (string)$gid];
ob_start(); admin_roles_view($O()); $html = ob_get_clean();
t(strpos($html, 'ohne Konto') !== false && strpos($html, 'rlt-members') === false && strpos($html, 'rl_delete') === false && strpos($html, 'rl_dup') === false && strpos($html, 'rl_preview') === false
    && strpos($html, 'value="calendar.private"') !== false && strpos($html, 'value="admin.access"') !== false && strpos($html, 'value="darkroom.access"') === false, 'Gast-Seite: Hinweis, keine Mitglieder/Löschen/Kopieren/Vorschau; Besitzerin sieht Schalter, 18+ nie');
preg_match('/id="twofa".*$/s', $html, $tf);
t(!empty($tf) && strpos($tf[0], '>Gast<') === false, '2FA-Hebel listet die Gast-Rolle nicht');
// rl_save (Berechtigungen) lässt die Dienst-Rechte unverändert
$_SESSION['auth'] = ['uid' => $owner, 'version' => (int)$one('SELECT session_version FROM users WHERE id = ?', [$owner]), 'last' => time()];
current_user(true);
admin_roles_post('rl_save', ['id' => $mem, 'perms_present' => '1', 'perms' => ['calendar.private', 'media.browse'], 'name' => 'Mitglied', 'kind' => 'normal']);
t(in_array('chat.access', roles_raw_perms($mem), true) && in_array('chat.create', roles_raw_perms($mem), true) && !in_array('links.edit', roles_raw_perms($mem), true), 'Speichern im Reiter „Berechtigungen“ behält die Dienst-Rechte');

echo "\n" . ($n - $fails) . '/' . $n . " Tests ok (" . $engine . ")\n";
exit($fails ? 1 : 0);
