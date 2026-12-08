<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Umbenennung con → conplan (Windows-Dateiname „con“ ist reserviert):
 * Seite und Widget nur für die Besitzerin, alte Widget-ID „con“ in gespeicherten Anordnungen wird auf „conplan“ abgebildet
 * (gemeinsam, eigenes Dashboard, Import), Seitenregister zieht con.php → conplan.php mit, Weiterleitung der alten Adresse.
 * Nur Testdaten – keine echten Konten.
 *   php tools/tests/conplan_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/conplan_test.php     (dasselbe gegen ein lokales Test-MySQL)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gncp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/events.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/core/widgets.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();

// ---------- Dateien ----------
foreach (['conplan.php', 'inc/modules/conplan.php', 'assets/css/conplan.css', 'assets/js/conplan.js', 'widgets/conplan/widget.php', 'widgets/conplan/widget.css'] as $f) t(is_file("$root/$f"), "Datei $f vorhanden");
foreach (['con.php', 'inc/modules/con.php', 'assets/css/con.css', 'assets/js/con.js', 'widgets/con'] as $f) t(!file_exists("$root/$f"), "alter Name $f existiert nicht mehr (Windows)");

$pw = 'Test-Passwort-123!';
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['CpT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$OWNER = auth_account() ? (int)auth_account()['id'] : auth_create('owner' . bin2hex(random_bytes(3)), $pw, 1, 'Besitzerin');
$ADMIN2 = auth_create('adm' . bin2hex(random_bytes(3)), $pw, 1, 'Zweite Admin');
$RICH = auth_create('rich' . bin2hex(random_bytes(3)), $pw, $mkrole(['budget.access', 'con.access']), 'Mitglied mit Recht');
$as = function (?int $uid): ?array {
    if ($uid === null) { unset($_SESSION['auth']); current_user(true); return null; }
    $x = user_load($uid);
    $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)];
    return current_user(true);
};

// ---------- Zugriff: nur die Besitzerin ----------
$m = widgets_available()['conplan'] ?? null;
t($m !== null && empty($m['error']) && !empty($m['owner']) && ($m['permission'] ?? '') === 'con.access', 'Widget „conplan“ lädt, owner-only, Recht con.access');
t(!isset(widgets_available()['con']), 'Widget-Typ „con“ gibt es nicht mehr');
$as($OWNER); $wo = widget_allowed($m); $as($ADMIN2); $wa = widget_allowed($m); $as($RICH); $wr = widget_allowed($m); $as(null); $wg = widget_allowed($m);
t($wo && !$wa && !$wr && !$wg, 'Widget conplan: nur Besitzerin (nicht zweite Admin, nicht Mitglied mit Recht, nicht Gast)');
t(in_array('conplan.php', PAGE_OWNER_ONLY, true) && (PAGE_REQUIRED_PERMISSION['conplan.php'] ?? '') === 'con.access', 'Seitenregister: conplan.php owner-only + Recht con.access');
$src = (string)file_get_contents($root . '/conplan.php');
t(preg_match('/require_permission\(\'con\.access\'\);\s*\n[^\n]*\n[^\n]*page_is_site_owner\(\)\) render_notice_page\(403/', $src) === 1, 'conplan.php: direkter Aufruf nur Besitzerin (403 sonst)');
$dash = (string)file_get_contents($root . '/dashboard.php');
t(preg_match("/case 'conplan\.php':\s*\n\s*if \(!can\('con\.access'\) \|\| !page_is_site_owner\(\)\) return '';/", $dash) === 1, 'Dashboard-Live-Info: nur Besitzerin');

// ---------- Layout-Abbildung con → conplan ----------
$old = [['uid' => 'abc1234567', 'type' => 'con', 'size' => 'm', 'cfg' => ['x' => 1]], ['uid' => 'def1234567', 'type' => 'clock', 'size' => 's', 'cfg' => []]];
$mig = widgets_layout_migrate($old);
t($mig[0]['type'] === 'conplan' && $mig[0]['uid'] === 'abc1234567' && $mig[0]['size'] === 'm' && $mig[0]['cfg'] === ['x' => 1] && $mig[1]['type'] === 'clock', 'widgets_layout_migrate: nur der Typ ändert sich (uid, Größe, Einstellungen bleiben)');
$as($OWNER);
set_setting('widgets_mine_u' . $OWNER, '0');
set_setting('widgets_layout', json_encode($old));
$lay = widgets_layout();
t($lay[0]['type'] === 'conplan' && $lay[0]['uid'] === 'abc1234567', 'gemeinsame Anordnung mit altem Typ „con“ lädt als „conplan“');
widgets_layout_save($old);
$saved = json_decode(setting('widgets_layout'), true);
t($saved[0]['type'] === 'conplan' && $saved[0]['uid'] === 'abc1234567', 'Speichern schreibt die neue ID (kein altes „con“ mehr)');
// eigenes Dashboard (Baukasten)
set_setting('widgets_mine_u' . $OWNER, '1');
set_setting('widgets_layout_u' . $OWNER, json_encode($old));
$lay = widgets_layout();
t($lay[0]['type'] === 'conplan' && $lay[0]['uid'] === 'abc1234567' && count($lay) === 2, 'eigenes Dashboard mit altem Typ „con“ lädt als „conplan“, nichts geht verloren');
$ok = widget_ctx($lay[0]) !== null && widget_body($lay[0]) !== '' && strpos(widget_body($lay[0]), 'nicht (mehr) installiert') === false;
t($ok, 'abgebildetes Widget wird gerendert (nicht „nicht installiert“)');
// Zustand der Instanz hängt an der uid → bleibt
$ctx = widget_ctx($lay[0]); $ctx->save_state(['k' => 'v']);
t(widget_ctx(widgets_layout()[0])->state() === ['k' => 'v'], 'Instanz-Zustand (uid) bleibt nach der Abbildung erhalten');
set_setting('widgets_mine_u' . $OWNER, '0');
t((WIDGET_GROUP_DEFAULT['conplan'] ?? '') === 'plan' && !isset(WIDGET_GROUP_DEFAULT['con']), 'Widget-Gruppe „Planung“ gilt für conplan');

// ---------- Seitenregister: con.php → conplan.php ----------
pages_sync();
$db->prepare("UPDATE pages SET slug = 'con.php', title = 'Mein Con-Titel', access = 'roles' WHERE slug = 'conplan.php' AND kind = 'file'")->execute();
t(page_get('con.php') !== null && page_get('conplan.php') === null, 'Vorbereitung: Register kennt nur noch den alten Eintrag con.php');
pages_sync();
$p = page_get('conplan.php');
t($p !== null && page_get('con.php') === null && $p['title'] === 'Mein Con-Titel' && $p['access'] === 'roles', 'pages_sync: con.php → conplan.php, eigener Titel und Zugriff bleiben (kein Datenverlust)');
$cnt = $db->query("SELECT COUNT(*) FROM pages WHERE slug IN ('con.php','conplan.php')")->fetchColumn();
t((int)$cnt === 1, 'genau ein Registereintrag');
pages_sync(); t((int)$db->query("SELECT COUNT(*) FROM pages WHERE slug IN ('con.php','conplan.php')")->fetchColumn() === 1, 'zweiter Lauf: unverändert (idempotent)');

// ---------- Weiterleitung alter Adresse ----------
$ht = (string)file_get_contents($root . '/.htaccess');
t(strpos($ht, 'RewriteRule ^con\.php$ conplan.php [R=301,L,QSA]') !== false, '.htaccess: con.php → conplan.php (301, Query bleibt)');
$web = (string)file_get_contents($root . '/server/module/04-web.sh');
t(strpos($web, 'location = /con.php { return 301 /conplan.php') !== false && strpos($web, 'nginx_con_migrate()') !== false, 'nginx: neue Blöcke + Migration für vorhandene Blöcke');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
