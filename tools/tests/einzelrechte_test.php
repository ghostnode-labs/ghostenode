<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Einzelne Rechte je Konto (inc/core/userperms.php, Migration 31): geben/entfernen, Ablauf, nur eigene Rechte, Rang, Besitzerinnen-/RootAdmin-
 * Rechte, Selbstvergabe, „Ansicht als Rolle“, 2FA-Pflicht, 18+ ohne Verified 18+, unbekannte Rechte, gesperrtes Konto, Löschung, Export,
 * gefälschte Anfragen (Mock-Server php -S). Nur Attrappen – keine echten Konten.
 *   php tools/tests/einzelrechte_test.php          (SQLite)
 *   php tools/ci/my.php tools/tests/einzelrechte_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gneinz-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.90';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/tasks.php';
require_once $root . '/inc/modules/webapi.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/darkroom.php';
require_once $root . '/inc/modules/marktverkauf.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/admin/roles_tab.php';
require_once __DIR__ . '/_2fa.php';
require_once __DIR__ . '/_csrf.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$throws = function (callable $f, string $part = '') { try { $f(); return false; } catch (Throwable $e) { return $part === '' || mb_stripos($e->getMessage(), $part) !== false; } };
$web = ['via' => 'web'];
$raw = function (int $uid, string $perm, ?int $exp = null) use ($db) { $db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?')->execute([$uid, $perm]);
    $db->prepare('INSERT INTO user_permissions (user_id, permission, granted_by, note, created, expires) VALUES (?, ?, NULL, ?, ?, ?)')->execute([$uid, $perm, '', time(), $exp]); };
$perms = fn(int $uid) => user_load($uid)['permissions'];

t(!array_diff(['user_id', 'permission', 'granted_by', 'note', 'created', 'expires'], db_columns($db, 'user_permissions')) && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 31, 'Migration 31: Tabelle user_permissions (' . $engine . ')');

foreach ([29, 30, 30] as $v) {   // Stand 29, Stand 30 (Medien-Ablage schon live) und wiederholt
    if ($v === 29) $db->exec('DROP TABLE user_permissions');
    $db->exec('PRAGMA user_version = ' . $v); site_migrate($db);
    if (!in_array('user_permissions', db_tables($db), true) || (int)$db->query('PRAGMA user_version')->fetchColumn() !== SITE_SCHEMA_VERSION) t(false, 'Migration ab Stand ' . $v);
}
t(in_array('user_permissions', db_tables($db), true), 'Migration läuft ab Stand 29 und 30 und ist wiederholbar');

$PW = 'Test-Passwort-123!';
$mem = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied'");
$owner = auth_create('besitzerin', $PW, 1, 'Besitzerin');
$admin = auth_create('admin2', $PW, 1, 'Admin Zwei');
$rootU = auth_create('root', $PW, $mem, 'Root');
file_put_contents(SV_SUPERUSERS_FILE, "root\n");
$O = fn() => user_load($owner);
$mk = function (string $name, array $p) use ($db, $O) {
    $id = roles_create($O(), ['name' => $name, 'color' => '#7fd4a8']);
    $db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$id]);
    foreach ($p as $x) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $x]);
    return $id;
};
$rLeit = $mk('Leitung', ['roles.manage', 'users.manage', 'users.view', 'admin.access', 'links.edit', 'security.manage', 'market.sell']);
roles_reorder($O(), [$rLeit]);
$lead = auth_create('leitung', $PW, $mem, 'Leitung'); roles_assign($O(), $lead, $rLeit, $web);
$lead2 = auth_create('leitung2', $PW, $mem, 'Leitung Zwei'); roles_assign($O(), $lead2, $rLeit, $web);
$anna = auth_create('anna', $PW, $mem, 'Anna');
$bert = auth_create('bert', $PW, $mem, 'Bert');
$L = fn() => user_load($lead);
foreach ([$anna, $bert] as $x) test_2fa_account($x);   // Verwaltungs-Einzelrechte wirken nur bei Konten mit Zwei-Faktor

// ---------- geben / rechnen / entfernen ----------
$pos = roles_rank(user_load($anna)); $before = $perms($anna);
uperm_grant($L(), $anna, 'links.edit', null, "Urlaubs-\nVertretung", $web);
$A = user_load($anna);
t(in_array('links.edit', $A['permissions'], true) && !array_diff($before, $A['permissions']) && count($A['permissions']) === count($before) + 1, 'Einzelrecht kommt zu den Rollenrechten dazu');
t(in_array('links.edit', roles_user_permissions($anna), true) && wa_can($A, 'links.edit') && in_array('links.edit', wa_permissions(['id' => $anna, 'role_id' => $mem]), true), 'Alle Wege sehen dasselbe (Sitzung, ohne Sitzung, API)');
t(roles_rank($A) === $pos && (int)$A['role_id'] === $mem && !$A['role_is_system'], 'Rang und Rolle bleiben unverändert');
$row = uperm_rows($anna)[0];
t((int)$row['granted_by'] === $lead && $row['granter'] === 'leitung' && $row['note'] === 'Urlaubs- Vertretung' && $row['expires'] === null, 'Von wem, Notiz (ohne Zeilenumbruch), unbefristet');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Einzelrecht vergeben' AND level = 'security' AND detail LIKE '%anna%links.edit%'") === 1, 'Audit: vergeben (security)');
$sv = (int)$one('SELECT session_version FROM users WHERE id = ?', [$anna]);
uperm_revoke($L(), $anna, 'links.edit', $web);
t(!in_array('links.edit', $perms($anna), true) && (int)$one('SELECT session_version FROM users WHERE id = ?', [$anna]) === $sv + 1, 'Entfernen wirkt sofort, laufende Sitzungen enden');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Einzelrecht entfernt' AND level = 'security'") === 1 && $throws(fn() => uperm_revoke($L(), $anna, 'links.edit', $web), 'nicht einzeln'), 'Audit: entfernt; zweimal entfernen geht nicht');
$db->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$bert]);
$raw($bert, 'links.edit');
t(in_array('links.edit', roles_perms_of([], ['id' => $bert, 'username' => 'bert'])[0], true), 'Einzelrecht gilt auch ohne Rolle');
$db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$bert, $mem]); $db->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$bert]);

// ---------- Ablauf ----------
uperm_grant($L(), $anna, 'links.edit', time() + 3600, '', $web);
t(in_array('links.edit', $perms($anna), true) && uperm_counts()[$anna] === 1 && uperm_holders('links.edit') === [$anna], 'Befristet: gilt bis zum Ablauf, wird gezählt');
$db->prepare('UPDATE user_permissions SET expires = ? WHERE user_id = ?')->execute([time() - 5, $anna]);
t(!in_array('links.edit', $perms($anna), true) && !uperm_rows($anna) && empty(uperm_counts()[$anna]) && !uperm_holders('links.edit') && (int)$one('SELECT COUNT(*) FROM user_permissions') === 1, 'Abgelaufen wirkt sofort nicht mehr – auch ohne Aufräumen');
t(uperm_cleanup() === 1 && (int)$one('SELECT COUNT(*) FROM user_permissions') === 0 && uperm_cleanup() === 0 && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Einzelrecht abgelaufen' AND level = 'security'") === 1, 'Aufräumen löscht und protokolliert den Ablauf einmal');
t($throws(fn() => uperm_grant($L(), $anna, 'links.edit', time() - 1, '', $web), 'Vergangenheit'), 'Ablauf in der Vergangenheit: abgelehnt');
t(uperm_until('') === null && abs(uperm_until('7') - time() - 7 * 86400) < 3 && uperm_until('date', date('Y-m-d', time() + 86400 * 3)) > time()
    && $throws(fn() => uperm_until('date', '2001-01-01')) && $throws(fn() => uperm_until('date', '2030-02-31')) && $throws(fn() => uperm_until('99')), 'Ablauf-Auswahl: unbefristet, Tage, Datum; Unsinn abgelehnt');

// ---------- Regeln ----------
$no = fn(callable $f, string $part = '') => $throws($f, $part) && !uperm_rows($anna);
t($no(fn() => uperm_grant($L(), $anna, 'system.manage', null, '', $web), 'selbst nicht'), 'Nie mehr geben, als man selbst hat');
t($no(fn() => uperm_grant(user_load($bert), $anna, 'calendar.private', null, '', $web), 'Rollen verwalten'), 'Ohne „Rollen verwalten“: nichts');
t($throws(fn() => uperm_grant($L(), $lead2, 'links.edit', null, '', $web), 'höhere Rolle') && $throws(fn() => uperm_grant($L(), $admin, 'links.edit', null, '', $web), 'höhere Rolle')
    && $throws(fn() => uperm_grant($L(), $owner, 'links.edit', null, '', $web), 'Besitzerin') && $throws(fn() => uperm_grant(user_load($admin), $owner, 'links.edit', null, '', $web), 'Besitzerin'), 'Rang: nie an gleich hohe/höhere Konten oder die Besitzerin');
t($throws(fn() => uperm_grant($L(), $lead, 'links.edit', null, '', $web), 'eigenen Rechte') && $throws(fn() => uperm_grant(user_load($admin), $admin, 'links.edit', null, '', $web), 'eigenen Rechte'), 'Nie an sich selbst (auch Admins nicht)');
uperm_grant($O(), $owner, 'links.edit', null, '', $web);
t((bool)uperm_row($owner, 'links.edit'), 'Besitzerin darf sich selbst');
uperm_revoke($O(), $owner, 'links.edit', $web);
foreach (['api', 'app', 'bot', 'terminal', ''] as $via) if (!$no(fn() => uperm_grant($O(), $anna, 'links.edit', null, '', ['via' => $via]), 'nur in der Zentrale')) t(false, 'via ' . $via);
$GLOBALS['__log_admin_ctx'] = true;
t($no(fn() => uperm_grant($O(), $anna, 'links.edit', null, '', $web), 'nur in der Zentrale'), 'Nie über API, Bot, Admin-App (auch nicht als Besitzerin)');
unset($GLOBALS['__log_admin_ctx']);
t($no(fn() => uperm_grant($O(), $anna, 'gibts.nicht', null, '', $web), 'gibt es nicht') && $no(fn() => uperm_grant($O(), $anna, ROLE_VPN_PFLICHT, null, '', $web), 'Pflicht'), 'Unbekanntes Recht und GhostVPN-Pflicht: nicht vergebbar');
$raw($anna, 'gibts.nicht'); $raw($anna, ROLE_VPN_PFLICHT);
t($perms($anna) == $before && !uperm_rows($anna) && !uperm_active($anna), 'Unbekannte/entfernte Rechte in der Tabelle: ignoriert, kein Fehler');
$db->exec('DELETE FROM user_permissions');

// ---------- Besitzerinnen- und RootAdmin-Rechte ----------
foreach (['darkroom.access', 'chat18.moderate', 'ghost18.use', 'chat.create'] as $p)
    if (!$no(fn() => uperm_grant(user_load($admin), $anna, $p, null, '', $web), 'nur die Besitzerin')) t(false, 'Admin vergibt ' . $p);
t(!uperm_rows($anna), 'Besitzerinnen-Rechte: auch ein Admin (Systemrolle) nicht');
t($no(fn() => uperm_grant(user_load($admin), $anna, 'adult.moderate', null, '', $web), 'RootAdmin') && $no(fn() => uperm_grant(user_load($admin), $anna, 'debug.panel', null, '', $web), 'RootAdmin'), '18+-Moderator und Debug: nur RootAdmin');
t($no(fn() => uperm_grant(user_load($rootU), $anna, 'adult.moderate', null, '', $web)), 'RootAdmin ohne eigene 2FA-Sitzung: nichts');
test_2fa_session($rootU);
uperm_grant(user_load($rootU), $anna, 'adult.moderate', null, '', $web);
t(in_array('adult.moderate', $perms($anna), true) && in_array($anna, uperm_holders('adult.moderate'), true), 'RootAdmin in eigener 2FA-Sitzung vergibt 18+-Moderator');
t($throws(fn() => uperm_revoke(user_load($admin), $anna, 'adult.moderate', $web), 'RootAdmin'), '18+-Moderator entfernt auch nur RootAdmin');
uperm_revoke(user_load($rootU), $anna, 'adult.moderate', $web);
uperm_grant($O(), $anna, 'darkroom.access', null, '', $web);
t($throws(fn() => uperm_revoke(user_load($admin), $anna, 'darkroom.access', $web), 'Besitzerin'), 'Darkroom-Einzelrecht entfernt nur die Besitzerin');
// 18+-Recht ohne Verified 18+: wirkungslos
$_SESSION = []; test_2fa_session($anna);
$why = dr_deny_reason(user_load($anna));
t(in_array('darkroom.access', $perms($anna), true) && $why !== '' && !in_array('verified18', array_map(fn($r) => $r['slug'], user_load($anna)['roles']), true), '18+-Recht ohne Verified 18+: Tor bleibt zu (' . $why . ')');
uperm_revoke($O(), $anna, 'darkroom.access', $web);

// ---------- befristet weiterreichen ----------
$sub = $mk('Unterleitung', ['roles.manage']);
roles_reorder($O(), [$rLeit, $sub]);
$uli = auth_create('uli', $PW, $mem, 'Uli'); test_2fa_account($uli); roles_assign($O(), $uli, $sub, $web);
uperm_grant($O(), $uli, 'feed.edit', time() + 7200, '', $web);
t($throws(fn() => uperm_grant(user_load($uli), $anna, 'feed.edit', null, '', $web), 'nur bis') && $throws(fn() => uperm_grant(user_load($uli), $anna, 'feed.edit', time() + 86400, '', $web), 'nur bis'), 'Befristet erhaltenes Recht lässt sich nicht länger/unbefristet weitergeben');
uperm_grant(user_load($uli), $anna, 'feed.edit', time() + 3600, '', $web);
t((bool)uperm_row($anna, 'feed.edit'), 'Innerhalb der eigenen Frist geht es');
$db->exec('DELETE FROM user_permissions');

// ---------- befristetes Recht und Rollen ----------
$klein = $mk('Klein', ['links.edit']); roles_reorder($O(), [$rLeit, $sub, $klein]);
uperm_grant($O(), $uli, 'links.edit', time() + 7200, '', $web);
$U = fn() => user_load($uli);
$rp = fn(int $r) => role_permissions($r);
$own2 = roles_create($U(), ['name' => 'Eigene', 'color' => '#7fd4a8']);
t($throws(fn() => roles_set_perms($U(), $own2, ['links.edit']), 'befristet') && !$rp($own2), 'Befristetes Recht kommt in keine Rolle');
t($throws(fn() => roles_assign($U(), $uli, $klein, $web), 'befristet') && $throws(fn() => roles_assign($U(), $anna, $klein, $web), 'befristet')
    && !in_array($klein, user_load($uli)['role_ids'], true), 'Rolle mit einem nur befristet gehaltenen Recht: weder an sich noch an andere');
$dup = roles_duplicate($U(), $klein); [, $skipped] = roles_copy_perms($U(), $own2, $klein);
t(!$rp($dup) && !$rp($own2) && $skipped === 1, 'Rolle kopieren / „Rechte kopieren von …“ nimmt es nicht mit');
roles_set_perms($U(), $klein, []);
t($rp($klein) === ['links.edit'], 'Vorhandenes Recht der Rolle bleibt beim Speichern erhalten');
uperm_grant($O(), $uli, 'links.edit', null, '', $web);
t(roles_set_perms($U(), $own2, ['links.edit']) === 1 && uperm_role_perms($O()) == $O()['permissions'], 'Unbefristet erhalten: geht wie bisher; Besitzerin unberührt');
$db->exec('DELETE FROM user_permissions');

// ---------- „Ansicht als Rolle“ ----------
$raw($lead, 'feed.edit');
$pv = role_preview_apply(user_load($lead), $rLeit);
t(!in_array('feed.edit', $pv['permissions'], true) && in_array('links.edit', $pv['permissions'], true), 'Vorschau zeigt nur Rollenrechte, keine Einzelrechte');
t($throws(fn() => uperm_grant($pv, $anna, 'links.edit', null, '', $web), 'Ansicht als Rolle'), 'In der Vorschau wird nichts vergeben');
$db->exec('DELETE FROM user_permissions');

// ---------- 2FA ----------
t(twofa_user_role_level(user_load($anna)) === 'aus' && !twofa_must_have(user_load($anna)), 'Ohne Einzelrecht: keine 2FA-Pflicht');
$raw($anna, 'cloud.access');
t(twofa_user_role_level(user_load($anna)) === 'aus', 'Dienst-Recht einzeln: keine neue Pflicht');
foreach (['users.manage', 'bans.manage', 'links.edit', 'admin.access'] as $p) { $raw($anna, $p); if (!twofa_must_have(user_load($anna))) t(false, '2FA fehlt bei ' . $p); $db->exec('DELETE FROM user_permissions'); }
$raw($anna, 'users.manage');
t(twofa_must_have(user_load($anna)) && twofa_level(user_load($anna)) === 'login', 'Verwaltungs-Recht einzeln: 2FA beim Anmelden wie bei einer Rolle');
$raw($anna, 'admin.access');
t(twofa_admin_rights(user_load($anna)), 'admin.access einzeln zählt wie Rechte der Zentrale (Login-Pflicht, GhostVPN-Wand)');
$db->exec('DELETE FROM user_permissions');
set_setting('twofa_roles', json_encode([$rLeit => 'passkey']));
$raw($anna, 'security.manage');
t(twofa_user_role_level(user_load($anna)) === 'passkey', 'Strengere Stufe der Rolle mit demselben Recht gilt auch einzeln');
$raw($anna, 'security.manage', time() - 1);
t(twofa_user_role_level(user_load($anna)) === 'aus', 'Abgelaufen: keine Pflicht mehr');
set_setting('twofa_roles', ''); $db->exec('DELETE FROM user_permissions');

// Konto ohne 2FA bzw. laufende Anmeldung ohne 2FA: das Recht wirkt noch nicht
$cem = auth_create('cem', $PW, $mem, 'Cem');
foreach (['stats.view', 'cloud.access', 'admin.access'] as $p) $raw($cem, $p);
$cp = user_load($cem)['permissions'];
t(!in_array('stats.view', $cp, true) && !in_array('stats.view', roles_user_permissions($cem), true) && !wa_can(user_load($cem), 'stats.view') && in_array('cloud.access', $cp, true)
    && twofa_must_have(user_load($cem)) && twofa_admin_rights(user_load($cem)), 'Konto ohne 2FA: Verwaltungs-Einzelrecht wirkt nirgends, die 2FA-Pflicht gilt trotzdem; Dienst-Recht geht');
$_SESSION = []; test_2fa_session($cem);
test_2fa_off(); $cu = current_user(true);
t(!can('stats.view') && !can('admin.access') && can('cloud.access') && can('calendar.private') && in_array('stats.view', user_load($cem)['permissions'], true), 'Laufende Anmeldung ohne 2FA: neues Verwaltungs-Recht wirkt nicht');
t(twofa_admin_gate($cu, 'overview', '') === 'relogin', 'Zentrale: neu anmelden');
test_2fa_session($cem);
t(can('stats.view') && can('admin.access') && !vpn_wall_blocks(current_user()), 'Nach Anmeldung mit 2FA wirkt es');
$raw($cem, 'stats.view', time() - 1); current_user(true);
t(!can('stats.view') && can('admin.access'), 'Ablauf wirkt in der laufenden Anmeldung sofort');
set_setting('vpn_modus', 'pflicht');
$_SERVER['SCRIPT_NAME'] = '/admin.php';
t(vpn_wall_kind(user_load($cem)) === 'modus' && twofa_admin_rights(current_user(true)), 'GhostVPN-Pflicht gilt auch bei einzelnem admin.access');
set_setting('vpn_modus', 'aus');
$_SESSION = []; test_2fa_session($owner); $raw($owner, 'stats.view'); test_2fa_off(); $ou = current_user(true);
t(!array_diff(user_load($owner)['permissions'], $ou['permissions']), 'Besitzerin: ein Einzelrecht nimmt ihr nie etwas');
$db->exec('DELETE FROM user_permissions'); $_SESSION = [];
t(!array_filter(['settings.nsfw', 'darkroom.access', 'ghost18.use', 'ghost18.vault_dauerauf', 'adult.moderate', 'gibts.nicht'], fn($p) => !uperm_needs_2fa($p))
    && !array_filter(UPERM_PLAIN, fn($p) => !isset(PERMISSIONS[$p]) || in_array(perm_meta($p)[0], ['zentrale', 'server', 'moderation', 'debug', 'bot'], true)), 'Liste ohne 2FA-Pflicht: nur eigene Dienste, nie Verwaltung/Moderation');

// ---------- gesperrtes Konto, Marktplatz, Export ----------
uperm_grant($L(), $anna, 'market.sell', null, 'Stand', $web);
t(msl_source($anna) === 'manuell' && in_array($anna, array_column(msl_list(), 'id'), true), 'Verkaufsrecht einzeln steht in der Marktplatz-Liste');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$anna]);
t(in_array('market.sell', $perms($anna), true) && !user_load($anna)['active'] && !roles_root_session(user_load($anna)), 'Gesperrtes Konto: wie bei Rollenrechten (gerechnet, aber keine Anmeldung)');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$anna]);
$ex = me_export(user_load($anna));
t(($ex['einzelne_rechte'][0]['recht'] ?? '') === 'market.sell' && $ex['einzelne_rechte'][0]['notiz'] === 'Stand' && !isset($ex['einzelne_rechte'][0]['granted_by']), 'Datenexport enthält die einzelnen Rechte (ohne Vergebende)');

// ---------- Oberfläche ----------
$_SESSION = []; test_2fa_session($lead);
$html = admin_uperm_section(current_user(true), user_load($anna));
t(str_contains($html, 'Einzelne Rechte (1)') && str_contains($html, 'name="action" value="up_add"') && str_contains($html, 'value="up_remove"') && str_contains($html, 'über Rolle')
    && preg_match('~value="system\.manage" required disabled~', $html) && !str_contains($html, 'value="' . ROLE_VPN_PFLICHT . '"') && !preg_match('~<script| on[a-z]+="~i', $html), 'Abschnitt: Liste, Hinzufügen, „über Rolle“, Gesperrtes ausgegraut, keine Inline-Skripte');
$own = admin_uperm_section(current_user(), user_load($lead));
t(!str_contains($own, 'value="up_add"') && str_contains($own, 'nicht selbst'), 'Eigenes Konto: kein Hinzufügen');

// Notiz/Vergebende nur mit „Rollen verwalten“; 18+-Rechtenamen nur für Personen, die sie vergeben können oder haben
$raw($anna, 'darkroom.access'); $raw($anna, 'users.manage');
$db->prepare('UPDATE user_permissions SET note = ? WHERE user_id = ?')->execute(['Geheime Notiz <b>x</b>', $anna]);
$html = admin_uperm_section(current_user(true), user_load($anna));
t(!array_filter(array_keys(PERMISSIONS), fn($p) => uperm_is_adult($p) && (str_contains($html, '"' . $p . '"') || str_contains($html, '<b>' . e(ROLE_PERM_TITLES[$p]) . '</b>'))) && !preg_match('~darkroom|ghost18~i', $html) && str_contains($html, 'die du nicht verwalten kannst:</span> <b>1</b>') && str_contains($html, 'Geheime Notiz &lt;b&gt;x'), 'Ohne eigenes 18+-Recht: keine 18+-Rechtenamen, nur die Anzahl; Notiz escaped');
$_SESSION = []; test_2fa_session($owner);
t(str_contains(admin_uperm_section(current_user(true), user_load($anna)), 'value="ghost18.use"'), 'Besitzerin sieht alle');
$_SESSION = []; $raw($bert, 'users.view'); test_2fa_session($bert);
t(can('users.view') && admin_uperm_section(current_user(true), user_load($anna)) === '', 'Nur Benutzerliste: kein Abschnitt, keine Notiz');
$_SESSION = []; test_2fa_session($lead);
$ex = json_encode(me_export(user_load($anna))['einzelne_rechte'], JSON_UNESCAPED_UNICODE);
t(!str_contains($ex, 'darkroom') && str_contains($ex, 'auf Anfrage') && str_contains($ex, 'users.manage'), 'Datenexport ohne 18+-Tor: neutral statt 18+-Rechtename');
$db->exec('DELETE FROM user_permissions');
// Protokoll: Notiz nur beim Recht, Änderung mit altem Stand, 18+-Rechte maskiert
uperm_grant($L(), $anna, 'links.edit', null, 'Vertraulich-XY', $web); uperm_grant($L(), $anna, 'links.edit', time() + 86400, '', $web);
uperm_grant($O(), $anna, 'darkroom.access', null, '', $web); $throws(fn() => uperm_grant(user_load($admin), $anna, 'ghost18.use', null, '', $web));
uperm_revoke($O(), $anna, 'darkroom.access', $web);
$dump = json_encode($db->query('SELECT action, username, detail FROM audit_log')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
$ev = $db->query("SELECT nsfw, action, detail FROM event_log WHERE detail LIKE '%darkroom.access%' OR detail LIKE '%ghost18.use%'")->fetchAll(PDO::FETCH_ASSOC);
t(!str_contains($dump, 'Vertraulich-XY') && str_contains($dump, 'Einzelrecht geändert') && str_contains($dump, '(vorher unbefristet)'), 'Protokoll ohne Notiz-Text, Änderung mit vorherigem Stand');
t(!preg_match('~anna[^}]*(darkroom|ghost18)~', $dump) && count(array_filter($ev, fn($e) => str_starts_with($e['action'], 'Einzelrecht') && (int)$e['nsfw'] === 1)) >= 3
    && !array_filter($ev, fn($e) => str_starts_with($e['action'], 'Einzelrecht') && !(int)$e['nsfw']), 'Protokoll: 18+-Rechte nur maskiert, im 18+-Bereich vollständig');
$db->exec('DELETE FROM user_permissions');

// ---------- gefälschte Anfragen (Mock-Server) ----------
$db->exec('DELETE FROM user_permissions');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' if (!str_ends_with((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/admin.php")) { http_response_code(404); exit; }'
    . ' chdir(' . var_export($root, true) . '); $_SERVER["SCRIPT_NAME"] = "/admin.php";'
    . ' require "inc/core/pages.php"; require "tools/tests/_2fa.php";'
    . ' if (isset($_GET["as"])) { auth_session(); test_2fa_login((int)$_GET["as"]); exit("ok"); }'
    . ' require "admin.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$jar = fn(int $u) => $tmp . '/jar' . $u;
$http = function (int $u, string $path, ?array $post = null, bool $csrf = true) use ($port, $jar): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => $jar($u), CURLOPT_COOKIEJAR => $jar($u), CURLOPT_HEADER => true]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POSTFIELDS => http_build_query($post), CURLOPT_HTTPHEADER => $csrf ? test_csrf_hdr($jar($u)) : []]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, $r];
};
session_write_close();
foreach ([$lead, $bert] as $u) $http($u, '/admin.php?as=' . $u);
$add = fn(int $to, string $p) => ['tab' => 'users', 'action' => 'up_add', 'user' => $to, 'perm' => $p, 'until' => '', 'note' => '', 'back_user' => $to];
$has = fn(int $uid, string $p) => (int)$one('SELECT COUNT(*) FROM user_permissions WHERE user_id = ? AND permission = ?', [$uid, $p]) === 1;
$r = $http($lead, '/admin.php', $add($anna, 'links.edit'), false);
t($r[0] === 403 && !$has($anna, 'links.edit'), 'POST ohne CSRF-Token: abgelehnt');
$http($lead, '/admin.php?tab=users&action=up_add&user=' . $anna . '&perm=links.edit');
t(!$has($anna, 'links.edit'), 'Per GET wird nie etwas vergeben');
$r = $http($bert, '/admin.php', $add($anna, 'calendar.private'));
t(!$has($anna, 'calendar.private') && $r[0] === 403, 'Mitglied ohne Recht: 403');
$http($lead, '/admin.php', $add($admin, 'links.edit'));
$http($lead, '/admin.php', $add($lead, 'feed.edit'));
$http($lead, '/admin.php', $add($anna, 'system.manage'));
$http($lead, '/admin.php', $add(99999, 'links.edit'));
t((int)$one('SELECT COUNT(*) FROM user_permissions') === 0, 'Gefälschte Konto-Nummer / höheres Konto / sich selbst / fremdes Recht: nichts');
$r = $http($lead, '/admin.php', $add($anna, 'links.edit'));
t($r[0] === 302 && $has($anna, 'links.edit') && str_contains($r[1], 'user=' . $anna), 'Echte Anfrage der Zentrale vergibt und kehrt zum Benutzer zurück');
$r = $http($lead, '/admin.php?tab=users&user=' . $anna);
t($r[0] === 200 && str_contains($r[1], 'id="einzelrechte"') && str_contains($r[1], '+1 einzeln') && str_contains($r[1], 'value="einzeln"') && !preg_match('~(Warning|Fatal error|Deprecated)</b>~', $r[1]), 'Seite: Abschnitt, Kennzeichen „+1 einzeln“, Filter, keine PHP-Meldungen');
$http($lead, '/admin.php', ['tab' => 'users', 'action' => 'up_remove', 'user' => $anna, 'perm' => 'links.edit', 'back_user' => $anna]);
t(!$has($anna, 'links.edit'), 'Entfernen über die Zentrale');
// Zugangsdaten: wer ein Konto mit fremden Einzelrechten verwaltet, setzt weder Passwort noch 2FA
$hash = fn() => (string)$one('SELECT password_hash FROM users WHERE id = ?', [$anna]); $h0 = $hash();
$save = ['tab' => 'users', 'action' => 'user_save', 'id' => $anna, 'username' => 'anna', 'display_name' => 'Anna', 'active' => 1, 'password' => 'Neues-Passwort-456!'];
$reset = ['tab' => 'users', 'action' => 'user_2fa_reset', 'id' => $anna];
$raw($anna, 'database.admin');
$http($lead, '/admin.php', $save); $http($lead, '/admin.php', $reset);
t($hash() === $h0 && user_has_2fa(user_load($anna)), 'Konto mit fremden Einzelrechten: Passwort und 2FA setzt nur, wer sie selbst hat');
$raw($anna, 'database.admin', time() - 1); $raw($anna, 'links.edit');
$http($lead, '/admin.php', $save); $http($lead, '/admin.php', $reset);
t($hash() !== $h0 && !user_has_2fa(user_load($anna)), 'Eigene bzw. abgelaufene Rechte: geht wie bisher');
$db->exec('DELETE FROM user_permissions');
$raw($bert, 'system.manage');
$http($bert, '/admin.php', ['tab' => 'system', 'action' => 'reg_save', 'reg_mode' => 'invite', 'reg_role' => $rLeit]);
$r1 = (int)$one("SELECT value FROM settings WHERE key = 'reg_role'");
$http($bert, '/admin.php', ['tab' => 'system', 'action' => 'reg_save', 'reg_mode' => 'invite', 'reg_role' => $mem]);
t($r1 !== $rLeit && (int)$one("SELECT value FROM settings WHERE key = 'reg_role'") === $mem, 'Registrierungs-Rolle: nur eine Rolle ohne fremde Rechte');
$db->exec('DELETE FROM user_permissions');
proc_terminate($proc); proc_close($proc);

// ---------- Löschung ----------
$raw($anna, 'links.edit');
$db->prepare("INSERT INTO user_permissions (user_id, permission, granted_by, note, created, expires) VALUES (?, 'feed.edit', ?, '', ?, NULL)")->execute([$bert, $anna, time()]);
konto_loeschen(user_load($anna));
t((int)$one('SELECT COUNT(*) FROM user_permissions WHERE user_id = ?', [$anna]) === 0 && (int)$one('SELECT COUNT(*) FROM user_permissions WHERE granted_by = ?', [$anna]) === 0 && $has($bert, 'feed.edit'), 'Kontolöschung: eigene Zeilen weg, „von wem“ anonymisiert, fremde bleiben');

echo "\n" . ($fails ? "$fails von $n Tests fehlgeschlagen" : "Alle $n Tests bestanden ($engine)") . "\n";
exit($fails ? 1 : 0);
