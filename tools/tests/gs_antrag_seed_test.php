<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Regressionstests aus der Sicherheitsprüfung der Anträge (2026-12-12), jeweils auf einem frischen Stand (eigene Wegwerf-Datenbank):
 *  1) Reihenfolge: die tägliche Aufgabe „kofirole“ läuft VOR dem ersten Gebrauch der Anträge – die Übernahme der Supporter (gsa_seed) muss
 *     trotzdem zuerst laufen, sonst entzöge Ko-fi allen Supportern die Rolle (Positivliste leer, Rolle trug noch panel.access) und die
 *     Übernahme fände sie nicht mehr („niemand verliert etwas“).
 *  2) Plätze: wird die Höchstzahl durch eine gleichzeitige Genehmigung überschritten, nimmt gsa_approve die eigene zurück.
 *  3) Abgebrochene Übernahme wird beim nächsten Gebrauch nachgeholt.
 * Nur Attrappen: Wegwerf-Ordner, erfundene Konten – kein Ko-fi, kein Panel.
 *   php tools/tests/gs_antrag_seed_test.php            (SQLite)
 *   php my.php tools/tests/gs_antrag_seed_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngsaseed-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.78';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
putenv('GN_KOFI_TOKEN');
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/tasks.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/kofirole.php';   // bewusst OHNE gsantrag.php vorab – wie die tägliche Aufgabe
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$sfx = bin2hex(random_bytes(3));
$PW = 'Test-Passwort-123!';
$now = time();
$mem = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied'");
$owner = auth_create('besitzerin' . $sfx, $PW, 1, 'Besitzerin');

// ---------- 1) Ko-fi-Aufgabe vor dem ersten Gebrauch der Anträge ----------
t(setting('gsa_seeded', '0') !== '1', 'frischer Stand: Übernahme noch nicht gelaufen (' . $engine . ')');
$sup = role_by_slug('supporter');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([(int)$sup['id'], 'panel.access']);   // wie in Produktion vor dem Update
$K1 = auth_create('kofi1' . $sfx, $PW, $mem, 'K1'); $K2 = auth_create('kofi2' . $sfx, $PW, $mem, 'K2');
kr_schema();
foreach ([$K1, $K2] as $k) {
    $db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$k, (int)$sup['id']]);
    $db->prepare("INSERT INTO kofi_members (user_id, mkey, state, origin, role_id, first_paid, last_paid, expires, tier, via, updated) VALUES (?, ?, 'aktiv', 'kofi', ?, ?, ?, ?, 'Supporter', 'test', ?)")
        ->execute([$k, 'm' . $k, (int)$sup['id'], $now - 86400, $now - 86400, $now + 30 * 86400, $now]);
}
// Team-Konten, die bisher über Rollen-Namen selbst anlegen durften (Leitung 2026-12-12: einmalig als Bestand übernehmen)
$team = role_by_slug('gameserver');
$redak = (int)$one("SELECT id FROM roles WHERE name = 'Redakteur'");
$admName = (int)$one("SELECT id FROM roles WHERE name = 'Administrator'");
if (!$admName) { $db->prepare("INSERT INTO roles (name, kind) VALUES ('Administrator', 'normal')")->execute(); $admName = (int)$db->lastInsertId(); }
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$admName, 'panel.access']);
$R1 = auth_create('redak' . $sfx, $PW, $mem, 'R1'); $T1 = auth_create('team' . $sfx, $PW, $mem, 'T1'); $A1 = auth_create('admname' . $sfx, $PW, $mem, 'A1');
$N1 = auth_create('nichts' . $sfx, $PW, $mem, 'N1'); $RO = auth_create('rednopanel' . $sfx, $PW, $mem, 'RO');
foreach ([[$R1, $redak], [$R1, (int)$team['id']], [$T1, (int)$team['id']], [$A1, $admName], [$RO, $redak]] as [$x, $y]) { $db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$x, $y]); roles_sync_compat($x); }
$res = kr_task($now);
t(kr_has_role($K1, (int)$sup['id']) && kr_has_role($K2, (int)$sup['id']), 'Ko-fi-Aufgabe zuerst: beide Supporter behalten das Dank-Abzeichen (Aufgabe: ' . $res . ')');
t(setting('gsa_seeded', '0') === GSA_SEED_VERSION && gsa_active($K1, 'speicher') && gsa_active($K2, 'speicher'), 'Übernahme lief vorher: beide haben „Mehr Speicher“ (Bestand)');
t(gsa_active($K1, 'gameserver') && gsa_active($K2, 'gameserver') && (gsa_grant($K2, 'gameserver')['tier'] ?? '') === 'supporter', 'Übernahme: beide behalten den Gameserver (Stufe „supporter“)');
t(!in_array('panel.access', role_permissions((int)$sup['id']), true) && kr_role_why(role_by_slug('supporter')) === '', 'danach: „Supporter“ ohne panel.access, Ko-fi darf das Abzeichen weiter vergeben');
t($one("SELECT state FROM kofi_members WHERE user_id = ?", [$K2]) === 'aktiv', 'Ko-fi-Mitgliedschaft bleibt aktiv (nicht „vermerk“)');

$tierOf = fn(int $u) => (gsa_grant($u, 'gameserver') ?? [])['tier'] ?? null;
$orig = fn(int $u) => (gsa_grant($u, 'gameserver') ?? [])['origin'] ?? null;
t($tierOf($R1) === 'redakteure' && $tierOf($T1) === 'genehmigt' && $tierOf($A1) === 'redakteure' && $orig($R1) === 'bestand' && $orig($T1) === 'bestand',
  'Bestand: Redakteur mit Panel-Recht → „redakteure“, Gameserver-Team → „genehmigt“, alter Admin-Name ohne Systemrolle → „redakteure“ (nie „admin“)');
t($tierOf($N1) === null && $tierOf($RO) === null && $tierOf($owner) === null, 'Bestand: ohne Panel-Recht (auch Redakteur ohne Panel-Recht) und Systemrolle bekommen nichts');
require_once __DIR__ . '/../../inc/modules/pellimits.php';
$ex = json_decode(json_encode(plim_export('')), true);
t(($ex['users'][(string)$R1] ?? null) === ['redakteure', 'mitglied'] && ($ex['users'][(string)$T1] ?? null) === ['genehmigt', 'mitglied'], 'Soll-Stand: Bestand behält seine bisherige Stufe (niemand verliert etwas)');
t(gsa_takes_slot(gsa_grant($T1, 'gameserver')) && !gsa_takes_slot(gsa_grant($R1, 'gameserver')), 'Plätze: Bestand „genehmigt“ belegt einen Platz, höherer Bestand nicht');
// Version 1 → 2 nachholen: neue Team-Konten werden übernommen, ein zurückgezogenes nie wieder
$T2 = auth_create('team2' . $sfx, $PW, $mem, 'T2'); $T3 = auth_create('team3' . $sfx, $PW, $mem, 'T3');
foreach ([$T2, $T3] as $x) { $db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$x, (int)$team['id']]); roles_sync_compat($x); }
gsa_insert($T3, 'gameserver', 'zurueckgezogen', 'genehmigt', '', 'antrag', $now);
$cntRows = (int)$one('SELECT COUNT(*) FROM gsa_requests');
set_setting('gsa_seeded', '1'); gsa_seed();
t($tierOf($T2) === 'genehmigt' && $tierOf($T3) === null && (int)$one('SELECT COUNT(*) FROM gsa_requests') === $cntRows + 1 && setting('gsa_seeded', '') === GSA_SEED_VERSION,
  'Übernahme Version 1 → 2 nachgeholt: neues Team-Konto übernommen, zurückgezogenes nicht wieder, keine Doppeleinträge');

// ---------- 3) abgebrochene Übernahme wird nachgeholt ----------
$K3 = auth_create('kofi3' . $sfx, $PW, $mem, 'K3');
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$K3, (int)$sup['id']]);
set_setting('gsa_seeded', '0');   // wie nach einem Abbruch mitten in der Übernahme (gsa_schema war schon gesetzt)
// statische Merker lassen sich nicht zurücksetzen – daher die Prüfung in einem neuen PHP-Prozess
$code = 'define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); $_SERVER["REMOTE_ADDR"]="203.0.113.78"; $_SERVER["HTTP_HOST"]="site.test";'
    . 'require ' . var_export(__DIR__ . '/../../inc/core/pages.php', true) . '; require ' . var_export(__DIR__ . '/../../inc/core/accounts.php', true) . '; require_once ' . var_export(__DIR__ . '/../../inc/modules/gsantrag.php', true) . ';'
    . 'echo gsa_active(' . $K3 . ', "speicher") ? "ja" : "nein", "|", setting("gsa_seeded", "0");';
$env = []; foreach (['GN_TEST_MYSQL_HOST', 'GN_TEST_MYSQL_PORT', 'GN_TEST_MYSQL_USER', 'GN_TEST_MYSQL_PASS', 'GN_TEST_MYSQL_DB', 'PATH'] as $k) if (getenv($k) !== false) $env[$k] = getenv($k);
if (db_is_mysql()) {
    t(true, 'abgebrochene Übernahme: nur auf SQLite im Unterprozess geprüft');
} else {
    $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $out = trim((string)stream_get_contents($pipes[1])); $errOut = (string)stream_get_contents($pipes[2]); proc_close($p);
    t($out === 'ja|' . GSA_SEED_VERSION, 'abgebrochene Übernahme wird beim nächsten Gebrauch nachgeholt (' . $out . ($errOut !== '' ? ' / ' . mb_substr($errOut, 0, 200) : '') . ')');
}

// ---------- 2) Plätze: Überschreitung durch gleichzeitige Genehmigung → eigene Genehmigung zurück ----------
$A = auth_create('antrag1' . $sfx, $PW, $mem, 'A1'); $B = auth_create('antrag2' . $sfx, $PW, $mem, 'A2');
$ra = gsa_request(user_load($A), 'gameserver', ['game' => 'Valheim', 'reason' => 'Ein Server für unsere Gruppe bitte', 'rules' => '1'], $now);
$rb = gsa_request(user_load($B), 'gameserver', ['game' => 'Minecraft', 'reason' => 'Ein Server für unsere Gruppe bitte', 'rules' => '1'], $now);
set_setting(GSA_SETTING_MAX, (string)(gsa_used() + 1));   // genau ein freier Platz – beide Entscheidungen sehen ihn (nachgestellt: beide UPDATEs durch)
foreach ([$ra, $rb] as $x) $db->prepare("UPDATE gsa_requests SET status = 'genehmigt', tier = 'genehmigt', decided_at = ? WHERE id = ?")->execute([$now, (int)$x['id']]);
$msg = '';
try { gsa_cap_guard(['id' => (int)$rb['id'], 'kind' => 'gameserver'], $rb, $now); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
$gb = gsa_get((int)$rb['id']);
t($msg !== '' && $gb['status'] === 'offen' && $gb['tier'] === '' && $gb['slot'] === 'gameserver|' . $B && gsa_used() === gsa_max(), 'Höchstzahl überschritten → diese Genehmigung zurückgenommen (Antrag wieder offen, Platz-Zählung stimmt)');
$msg = '';
try { gsa_cap_guard(['id' => (int)$ra['id'], 'kind' => 'gameserver'], $ra, $now); } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); }
t($msg === '' && gsa_get((int)$ra['id'])['status'] === 'genehmigt', 'innerhalb der Höchstzahl → bleibt genehmigt');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . "\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
