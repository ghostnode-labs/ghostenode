<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
require_once __DIR__ . '/lib/rootsrc.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → 💾 Backup & Speicher, Abschnitt „🗄 Zusatzspeicher“ (inc/admin/speicher_card.php + Einbindung in server_tab/backup_tab)
 * und den Hinweis „Zusatzspeicher nicht erreichbar“ (inc/modules/speicher.php, fdroid.php). Nur Mocks: Agent-Ordner, Status und
 * RootAdmin-Liste in einem Wegwerf-Ordner; Rollen/Konten/Audit in der Datenbank (beide Treiber):
 *   php tools/tests/speicher_card_test.php          (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/speicher_card_test.php   (lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/backup_tab.php';
require_once $root . '/inc/modules/speicher.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db();
set_setting('server_stepup', '0');
$now = time();
$reqs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$writeStatus = fn(array $s) => file_put_contents(SV_DIR . '/status.json', json_encode($s + ['time' => time()]));
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['SpT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$login = function (int $uid) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; return current_user(true); };

// ---------- Mock-Status (wie vom Agent: speicher_info)
$b = fn(string $n, bool $inst, bool $act, bool $mnt, ?int $size = 1000) => ['name' => $n, 'label' => 'L ' . $n, 'path' => '/var/x/' . $n, 'installed' => $inst, 'active' => $act, 'mounted' => $mnt, 'size' => $size, 'since' => $act ? $now - 60 : null];
$sp = ['configured' => true, 'time' => $now, 'on' => true, 'mounted' => true, 'host' => 'u1-sub2.your-storagebox.de', 'user' => 'u1-sub2', 'port' => 23, 'dir' => 'ghostnode-speicher', 'cache' => 'writes',
    'total' => 1000 * 1073741824, 'used' => 100 * 1073741824, 'free' => 900 * 1073741824, 'warn_pct' => 90,
    'bereiche' => [$b('fdroid', true, true, true), $b('mastodon-medien', true, false, false), $b('pelican-backups', false, false, false, null)], 'job' => ['time' => $now - 30, 'state' => 'ok', 'msg' => 'Bereich fdroid ausgelagert']];
$st = ['otp' => false, 'speicher' => $sp];

// ---------- Prüfungen der Argumente (gleich wie Agent)
foreach (['fdroid an', 'mastodon-medien aus', 'alle an', 'alle aus', 'pelican-backups an'] as $a) t(sv_speicher_arg_ok('speicher_bereich', $a), 'Argument ok: ' . $a);
foreach (['fdroid', 'mysql an', '../x an', 'fdroid an x', 'fdroid  an', 'fdroid vielleicht', '', "fdroid an\n"] as $a) t(!sv_speicher_arg_ok('speicher_bereich', $a), 'Argument abgelehnt: ' . json_encode($a));
t(sv_speicher_arg_ok('speicher_test', '') && !sv_speicher_arg_ok('speicher_test', 'x') && !sv_speicher_arg_ok('cloud_test', ''), 'speicher_test: ohne Argument');
t(sv_action_known('speicher_test') && sv_action_known('speicher_bereich') && sv_arg_ok('speicher_bereich', 'fdroid an') && !sv_arg_ok('speicher_bereich', 'fdroid'), 'server_tab: Aufträge bekannt, Argumente geprüft');
t(sv_superuser_only('speicher_bereich', 'fdroid an') && sv_superuser_only('speicher_bereich', 'alle an') && !sv_superuser_only('speicher_test', ''), 'nur RootAdmins: Bereiche umziehen; Test auch normale Admins (mit Code)');

// ---------- Säubern
$i = sv_speicher_info(['speicher' => ['configured' => true, 'on' => 'ja', 'host' => '<b>x</b>', 'user' => 'u1', 'total' => '5', 'used' => -1, 'bereiche' => [['name' => '../etc'], ['name' => 'fdroid', 'active' => 1, 'size' => 'x'], 'kein'], 'job' => ['state' => '<x>'], 'key' => 'GEHEIM']]);
t($i['on'] === false && $i['host'] === '' && $i['total'] === null && $i['used'] === null && count($i['bereiche']) === 1 && $i['bereiche'][0]['active'] === false && $i['bereiche'][0]['size'] === null
  && $i['job']['state'] === '' && !isset($i['key']), 'Status gesäubert: nur bekannte Felder/Bereiche, nur echte Wahrheitswerte und Zahlen');
t(sv_speicher_info([]) === null && sv_speicher_info(['speicher' => ['configured' => false]]) === ['configured' => false], 'alter Agent → null; nicht eingerichtet → configured false');

// ---------- Hinweis auf öffentlichen Seiten
t(speicher_bereich_down('fdroid', ['configured' => true, 'bereiche' => [['name' => 'fdroid', 'active' => true, 'mounted' => false]]]), 'fdroid ausgelagert + nicht eingehängt → „nicht erreichbar“');
t(!speicher_bereich_down('fdroid', $sp) && !speicher_bereich_down('fdroid', ['configured' => false]) && !speicher_bereich_down('mastodon-medien', $sp), 'eingehängt, lokal oder nicht eingerichtet → kein Hinweis');
$fdp = (string)file_get_contents($root . '/fdroid.php');
t(str_contains($fdp, "speicher_bereich_down('fdroid')") && str_contains($fdp, 'Zusatzspeicher nicht erreichbar') && str_contains($fdp, 'role="status"'), 'fdroid.php: ruhiger Hinweis bei getrenntem Zusatzspeicher');

// ---------- Konten
$OWN = auth_create('spown' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
$SYS = auth_create('spsys' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'Admin');
$DL = auth_create('spdl' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['backup.download']), 'Nur Backup');
file_put_contents(SV_SUPERUSERS_FILE, '@' . user_load($OWN)['username'] . "\n");
$writeStatus($st);

// normaler Admin mit Server-Code: Test ja, Umzüge nie
$writeStatus(['otp' => true] + $st);
$login($SYS);
$c = bk_speicher_section(sv_status(), $now);
t(str_contains($c, '🗄 Zusatzspeicher') && str_contains($c, 'u1-sub2@u1-sub2.your-storagebox.de:23') && str_contains($c, 'value="test"') && !str_contains($c, 'value="an"') && !str_contains($c, 'value="aus"') && !str_contains($c, 'value="alle"'),
    'normaler Admin: Zustand + Test, keine Umzugs-Knöpfe');
t(str_contains($c, 'nur RootAdmins'), '… mit Hinweis');
admin_bk_post('bk_speicher', ['do' => 'test', 'otp' => '123456']);
t(($reqs()[0]['action'] ?? '') === 'speicher_test' && ($reqs()[0]['otp'] ?? '') === '123456', 'normaler Admin: Test mit Server-Code an den Agent'); $clear();
test_2fa_session((int)((int)$SYS));
t(throws(fn() => admin_bk_post('bk_speicher', ['do' => 'an', 'bereich' => 'mastodon-medien', 'otp' => '123456']), '/nur RootAdmins/') && throws(fn() => admin_bk_post('bk_speicher', ['do' => 'alle', 'confirm' => 'ALLE', 'otp' => '123456']), '/nur RootAdmins/')
  && throws(fn() => sv_request('speicher_bereich', 'fdroid aus', '123456'), '/nur RootAdmins/') && !$reqs(), 'normaler Admin: Bereiche umziehen nie (auch mit Code und Bestätigung)');
test_2fa_off();
$login($DL);
t(throws(fn() => admin_bk_post('bk_speicher', ['do' => 'test'])) && !$reqs(), 'nur backup.download: kein Auftrag');
ob_start(); admin_bk_view(); $v = ob_get_clean();
t(!str_contains($v, 'Zusatzspeicher') && !str_contains($v, 'u1-sub2'), 'nur backup.download: Abschnitt Zusatzspeicher unsichtbar (Recht „System“)');

// RootAdmin
$writeStatus($st);
$login($OWN);
$c = bk_speicher_section(sv_status(), $now);
preg_match_all('/<div class="panel (?:[a-z-]+ )?sz-(s|m|l|xl)\b/', $c, $m);
t($m[1] === ['m', 'm'] && str_contains($c, '<h2 class="bk-sec"') && substr_count($c, 'gna-grid nx-masonry') === 1, 'RootAdmin: eigener Abschnitt mit eigenem Raster, M+M (keine Lücke)');
t(str_contains($c, 'value="aus"') && str_contains($c, 'name="bereich" value="fdroid"') && str_contains($c, 'name="bereich" value="mastodon-medien"') && !str_contains($c, 'value="pelican-backups"'),
    'RootAdmin: fdroid zurückholen, mastodon-medien auslagern, nicht vorhandener Bereich ohne Knopf');
t(str_contains($c, 'Alle Bereiche auslagern (1)') && str_contains($c, 'pattern="ALLE"') && str_contains($c, 'name="confirm"'), '„Alle Bereiche auslagern“ mit eingetipptem ALLE');
t(!str_contains($c, 'name="otp"'), 'RootAdmin: kein Server-Code-Feld');
t(str_contains($c, 'nicht</b> im täglichen Backup') && str_contains($c, '100,0 GB von 1.000,0 GB'), 'Hinweis Backup + Platz');
t(throws(fn() => admin_bk_post('bk_speicher', ['do' => 'an', 'bereich' => 'mastodon-medien']), '/ohne zweiten Faktor|Zwei-Faktor/') && !$reqs(), 'RootAdmin ohne Passwort + 2FA: abgelehnt');
test_2fa_session((int)((int)$OWN));
admin_bk_post('bk_speicher', ['do' => 'an', 'bereich' => 'mastodon-medien']);
t(($reqs()[0]['action'] ?? '') === 'speicher_bereich' && ($reqs()[0]['arg'] ?? '') === 'mastodon-medien an', 'RootAdmin: Auslagern → Auftrag „mastodon-medien an“'); $clear();
admin_bk_post('bk_speicher', ['do' => 'aus', 'bereich' => 'fdroid']);
t(($reqs()[0]['arg'] ?? '') === 'fdroid aus', 'RootAdmin: Zurückholen → „fdroid aus“'); $clear();
t(admin_bk_post('bk_speicher', ['do' => 'an', 'bereich' => 'fdroid']) === 'Bereich „fdroid“ ist schon ausgelagert.' && !$reqs(), 'schon ausgelagert: kein Auftrag');
t(throws(fn() => admin_bk_post('bk_speicher', ['do' => 'an', 'bereich' => 'pelican-backups']), '/gibt es auf diesem Server nicht/') && throws(fn() => admin_bk_post('bk_speicher', ['do' => 'an', 'bereich' => '../etc']), '/gibt es nicht/') && !$reqs(),
    'nicht vorhandener/unbekannter Bereich: abgelehnt');
t(throws(fn() => admin_bk_post('bk_speicher', ['do' => 'alle', 'confirm' => 'alle']), '/ALLE/') && !$reqs(), '„alle“ ohne genau ALLE: abgelehnt');
admin_bk_post('bk_speicher', ['do' => 'alle', 'confirm' => 'ALLE']);
t(($reqs()[0]['arg'] ?? '') === 'alle an', '„alle“ mit ALLE → Auftrag „alle an“'); $clear();
$x = $st; $x['speicher']['mounted'] = false; $writeStatus($x);
t(throws(fn() => admin_bk_post('bk_speicher', ['do' => 'an', 'bereich' => 'mastodon-medien']), '/nicht eingehängt/') && !$reqs(), 'Box nicht eingehängt: kein Auslagern');
t(str_contains(bk_speicher_section(sv_status(), $now), 'nicht erreichbar'), 'Box nicht eingehängt: deutlicher Hinweis');
$x = $st; $x['speicher']['job']['state'] = 'läuft'; $writeStatus($x);
t(throws(fn() => admin_bk_post('bk_speicher', ['do' => 'aus', 'bereich' => 'fdroid']), '/läuft schon/') && !$reqs() && str_contains(bk_speicher_section(sv_status(), $now), ' disabled'), 'Umzug läuft: weitere gesperrt, Knöpfe aus');
$x = $st; $x['speicher']['job'] = ['time' => $now - 5, 'state' => 'läuft', 'msg' => 'Vorab-Kopie mastodon-medien', 'phase' => 'vorab', 'pct' => 42, 'done' => '51.2 GiB', 'total' => '122.0 GiB', 'speed' => '19.8 MiB/s', 'eta' => '1h1m'];
$writeStatus($x); $c = bk_speicher_section(sv_status(), $now);
t(str_contains($c, 'Vorab-Kopie (Dienste laufen)') && str_contains($c, '42 % · 51.2 GiB von 122.0 GiB · 19.8 MiB/s · noch 1h1m') && str_contains($c, 'aria-valuenow="42"') && str_contains($c, 'width:42%'), 'Umzug läuft: Phase, Prozent, Tempo, Restzeit + Balken');
$i = sv_speicher_info(['speicher' => ['configured' => true, 'job' => ['state' => 'läuft', 'phase' => 'boese', 'pct' => 150, 'done' => '<b>1</b>', 'speed' => '5', 'eta' => '1 h']]]);
t($i['job']['phase'] === '' && $i['job']['pct'] === null && $i['job']['done'] === '' && $i['job']['speed'] === '' && $i['job']['eta'] === '', 'Fortschritt gesäubert (Phase aus der Liste, Prozent ≤ 100, Texte geprüft)');
$x['speicher']['job'] = ['time' => $now - 5, 'state' => 'ok', 'msg' => 'fertig', 'phase' => 'vorab', 'pct' => 42]; $writeStatus($x);
t(!str_contains(bk_speicher_section(sv_status(), $now), 'role="progressbar"'), 'fertig: kein Fortschrittsbalken');
$x = $st; $x['speicher']['used'] = 950 * 1073741824; $writeStatus($x);
t(str_contains(bk_speicher_section(sv_status(), $now), 'zu 95 % belegt'), 'Box fast voll: Warnung');
$writeStatus(['otp' => false, 'speicher' => ['configured' => false]]);
$c = bk_speicher_section(sv_status(), $now);
t(str_contains($c, 'nicht eingerichtet') && str_contains($c, 'ghostnode speicher einrichten') && str_contains($c, 'sz-xl') && !str_contains($c, 'value="bk_speicher"'), 'nicht eingerichtet: Hinweis (XL), keine Aufträge');
t(throws(fn() => admin_bk_post('bk_speicher', ['do' => 'test']), '/nicht eingerichtet/'), 'nicht eingerichtet: kein Auftrag');
$writeStatus($st);
ob_start(); admin_speicher_view(); $v = ob_get_clean();
t(str_contains($v, 'id="zusatzspeicher"') && substr_count($v, '<div class="gna-grid nx-masonry">') === 1 && str_contains($v, 'name="tab" value="speicher"'), 'Ansicht: eigene Seite Speicher mit eigenem Raster, Formulare bleiben dort');
ob_start(); admin_bk_view(); $v = ob_get_clean();
t(!str_contains($v, 'id="zusatzspeicher"'), 'Seite Backup: Zusatzspeicher steht nicht mehr dort');
t(substr_count($v, '<div') === substr_count($v, '</div>'), 'Ansicht: div-Tags ausgeglichen');

// ---------- 📥 Umzug aus einer Cloud (nur Anzeige)
$imp = ['configured' => true, 'time' => $now, 'anbieter' => 'onedrive', 'us' => true, 'host' => 'u1-sub3.your-storagebox.de', 'user' => 'u1-sub3', 'port' => 23, 'ziel' => 'onedrive',
    'auth' => 'passwort', 'bwlimit' => '20M', 'since' => $now - 99, 'ready' => true, 'running' => true, 'complete' => false,
    'job' => ['time' => $now - 5, 'state' => 'läuft', 'msg' => 'kopiere OneDrive', 'phase' => 'kopieren', 'pct' => 37, 'done' => '120.5 GiB', 'total' => '325 GiB', 'speed' => '48.2 MiB/s', 'eta' => '1h12m', 'errors' => 2],
    'check' => ['time' => null, 'ok' => null]];
t(sv_speicher_import_info([]) === null && sv_speicher_import_info(['speicher_import' => ['configured' => false]]) === ['configured' => false], 'Import: alter Agent → null; nicht eingerichtet → configured false');
$i = sv_speicher_import_info(['speicher_import' => ['configured' => true, 'anbieter' => 'evil', 'host' => '<x>', 'token' => 'GEHEIM', 'job' => ['state' => '<b>', 'phase' => 'x', 'pct' => 500, 'errors' => -1], 'check' => ['ok' => 'ja', 'missing' => 3]]]);
t($i['anbieter'] === '' && $i['host'] === '' && !isset($i['token']) && $i['job']['state'] === '' && $i['job']['phase'] === '' && $i['job']['pct'] === null && $i['job']['errors'] === null && $i['check']['ok'] === null && $i['check']['missing'] === 3,
    'Import: Status gesäubert (nur bekannte Felder und Werte)');
$writeStatus($st + ['speicher_import' => $imp]);
$login($OWN);
$c = bk_speicher_section(sv_status(), $now);
preg_match_all('/<div class="panel (?:[a-z-]+ )?sz-(s|m|l|xl)\b/', $c, $m);
t($m[1] === ['m', 'm', 'xl'] && substr_count($c, '<div') === substr_count($c, '</div>') && substr_count($c, 'gna-grid nx-masonry') === 1, 'Import-Karte: XL nach M+M im selben Raster, div-Tags ausgeglichen');
t(str_contains($c, '📥 Umzug aus einer Cloud') && str_contains($c, 'OneDrive (Microsoft)') && str_contains($c, 'US-Anbieter (CLOUD Act)') && str_contains($c, 'u1-sub3@u1-sub3.your-storagebox.de:23 → onedrive'), 'Import-Karte: Quelle, US-Hinweis, Ziel');
t(str_contains($c, '37 % · 120.5 GiB von 325 GiB · 48.2 MiB/s · noch 1h12m · 2 Fehler') && str_contains($c, 'aria-valuenow="37"') && str_contains($c, '⏳') && str_contains($c, 'kopiert'), 'Import-Karte: Fortschritt, Fehlerzahl, Balken');
t(str_contains($c, 'Persönlicher Tresor') && str_contains($c, 'OneNote') && str_contains($c, 'Weder der Import-Zugang (Token) noch die importierten Dateien sind im täglichen Backup'), 'Import-Karte: was nicht mitkommt + Backup-Hinweis');
t(!preg_match('/<form[^>]*>(?:(?!<\/form>).)*speicher_import/s', $c) && !str_contains($c, 'value="import'), 'Import-Karte: nur Anzeige, keine Aufträge');
$y = $imp; $y['safety_warn'] = 'Not-Aus und Wartung'; $writeStatus($st + ['speicher_import' => $y]); $c = bk_speicher_section(sv_status(), $now);
t(str_contains($c, 'Not-Aus und Wartung der Webseite ist an – der Import läuft trotzdem weiter') && str_contains($c, 'role="alert"'), 'Import-Karte: Warnung bei Not-Aus/Wartung während eines Laufs');
t(sv_speicher_import_info(['speicher_import' => ['configured' => true, 'safety_warn' => '<b>x</b>']])['safety_warn'] === '', 'Import: safety_warn gesäubert');
$x = $imp; $x['running'] = false; $x['complete'] = true; $x['job'] = ['time' => $now - 60, 'state' => 'ok', 'msg' => 'Prüfung: vollständig – 0 Unterschiede', 'phase' => 'pruefen'];
$x['check'] = ['time' => $now - 60, 'rc' => 0, 'ok' => 1, 'missing' => 0, 'differ' => 0, 'errors' => 0, 'src_count' => 15234, 'src_bytes' => 348966092800, 'dst_count' => 15234, 'dst_bytes' => 348966092800];
$writeStatus($st + ['speicher_import' => $x]); $c = bk_speicher_section(sv_status(), $now);
t(str_contains($c, '✔ vollständig – 0 Unterschiede') && str_contains($c, 'Quelle 15234 Dateien') && str_contains($c, 'ghostnode speicher import entfernen') && !str_contains($c, 'role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="37"'), 'Import-Karte: vollständig, Zahlen, Hinweis Zugang löschen');
$x['complete'] = false; $x['check'] = ['time' => $now - 60, 'rc' => 1, 'ok' => 0, 'missing' => 4, 'differ' => 1, 'errors' => 0]; $x['job']['state'] = 'Fehler';
$writeStatus($st + ['speicher_import' => $x]); $c = bk_speicher_section(sv_status(), $now);
t(str_contains($c, '✖ 4 fehlen, 1 abweichend, 0 Fehler') && str_contains($c, 'sv-bad'), 'Import-Karte: nicht vollständig deutlich');
$writeStatus(['otp' => false, 'speicher' => ['configured' => false], 'speicher_import' => ['configured' => false]]); $c = bk_speicher_section(sv_status(), $now);
preg_match_all('/<div class="panel (?:[a-z-]+ )?sz-(s|m|l|xl)\b/', $c, $m);
t($m[1] === ['xl', 'xl'] && str_contains($c, 'ghostnode speicher import einrichten onedrive') && str_contains($c, 'CLOUD Act') && substr_count($c, '<div') === substr_count($c, '</div>'), 'Import nicht eingerichtet: Hinweis (XL), Zusatzspeicher-Hinweis bleibt XL');
$writeStatus(['otp' => false, 'speicher' => ['configured' => false], 'speicher_import' => ['configured' => true, 'anbieter' => 'pcloud', 'us' => false, 'ziel' => 'pcloud', 'job' => [], 'check' => []]]);
$c = bk_speicher_section(sv_status(), $now);
t(str_contains($c, 'pCloud') && !str_contains($c, 'US-Anbieter (CLOUD Act)') && str_contains($c, 'Crypto-Ordner'), 'Import pCloud: kein US-Hinweis, eigene Hinweise');
$writeStatus($st);
t(!str_contains(bk_speicher_section(sv_status(), $now), 'Umzug aus einer Cloud'), 'alter Agent ohne „speicher_import“: keine Import-Karte');
t(str_contains($sh0 = (string)root_src($root), '"onedrive|OneDrive (Microsoft)|onedrive|us|1|1"') && array_keys(SPI_CARD_ANBIETER) === ['onedrive', 'google', 'dropbox', 'pcloud', 'box', 'icloud'], 'Anbieter gleich in Webseite und Root-Script');

// ---------- Einbindung
t(BK_ADMIN_TABS['backup'][1] === 'Backup' && BK_ADMIN_TABS['speicher'][1] === 'Speicher' && BK_ADMIN_TABS['speicher'][2] === 'system.manage' && isset(BK_ADMIN_ACTIONS['bk_speicher']) && BK_ADMIN_ACTIONS['bk_speicher'] === 'system.manage', 'Bereiche „Backup“ und „Speicher“ (Schlüssel „backup“ bleibt), Aktion bk_speicher = system.manage');
t(in_array('speicher_bereich', BK_JOB_ACTIONS, true) && in_array('speicher_test', BK_JOB_ACTIONS, true), 'Aufträge erscheinen in „Letzte Aufträge“');
$sh = (string)root_src($root);
t(str_contains($sh, "p[0] not in ('fdroid', 'mastodon-medien', 'pelican-backups', 'alle')") && str_contains($sh, '"fdroid|') && str_contains($sh, '"mastodon-medien|') && str_contains($sh, '"pelican-backups|'), 'Bereiche gleich in Webseite, Agent und Root-Script');

echo "\n$n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
