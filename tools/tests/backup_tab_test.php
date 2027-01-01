<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → 💾 Backup (inc/admin/backup_tab.php + Cloud-Aufträge in server_tab.php/cloud_card.php).
 * Nur Mocks: Agent-Ordner, Status und RootAdmin-Liste liegen in einem Wegwerf-Ordner (SV_DIR / SV_SUPERUSERS_FILE),
 * kein echter Server, keine echte Cloud, keine echten Konten. Läuft auf beiden Treibern (Rollen, Einstellungen, Audit in der Datenbank):
 *   php tools/tests/backup_tab_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/backup_tab_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnbk-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/backup_tab.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
set_setting('server_stepup', '0');
$now = time();
$reqs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$writeStatus = fn(array $s) => file_put_contents(SV_DIR . '/status.json', json_encode($s + ['time' => time()]));
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['BkT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$login = function (int $uid) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; return current_user(true); };

// ---------- Mock-Status wie vom Agent
$tg = fn(array $o) => $o + ['name' => '1', 'enabled' => true, 'remote' => 'gdrive', 'type' => 'drive', 'dir' => 'gn', 'keep' => 14, 'lock_days' => 0,
    'last' => ['time' => $now - 3600, 'rc' => 0, 'file' => 'ghostnode-x.tar.age', 'size' => 5 * 1048576, 'msg' => 'ok'], 'ok_time' => $now - 3600, 'count' => 14, 'total' => 70 * 1048576, 'client' => 'eigen'];
$good = ['time' => $now, 'otp' => false,
    'cron' => [['name' => 'backup', 'time' => $now - 7200, 'rc' => 0], ['name' => 'web-backup', 'time' => $now - 86400 * 3, 'rc' => 1], ['name' => 'update', 'time' => $now, 'rc' => 0]],
    'backup' => ['dir' => '/var/backups/ghostnode', 'keep_days' => 14, 'recipients' => true, 'hooks' => ['mastodon', 'pelican', 'eigenes'], 'count' => 2, 'total' => 3 * 1073741824,
        'archives' => [['name' => 'ghostnode-2026-12-04_0317.tar.age', 'size' => 1073741824, 'time' => $now - 86400 - 7200, 'enc' => true],
                       ['name' => 'ghostnode-2026-12-05_0317.tar.age', 'size' => 2 * 1073741824, 'time' => $now - 7200, 'enc' => true]]],
    'cloud' => ['configured' => true, 'rclone' => true, 'targets' => [$tg([]), $tg(['name' => 's3', 'remote' => 'hetzner', 'type' => 's3', 'dir' => 'bucket/gn', 'lock_days' => 30]),
        $tg(['name' => 'alt', 'enabled' => false, 'type' => 'sftp', 'last' => null, 'ok_time' => null, 'count' => null, 'total' => null])]]];

// ---------- Daten
$a = bk_archives($good);
t(count($a) === 2 && $a[0]['name'] === 'ghostnode-2026-12-05_0317.tar.age' && $a[0]['enc'], 'Archive: neueste zuerst, verschlüsselt erkannt');
$a = bk_archives(['backups' => [['name' => 'ghostnode-alt.tar', 'size' => 10, 'time' => $now], ['name' => '../etc/shadow', 'size' => 1, 'time' => $now], ['name' => 'ghostnode-x.tar.age.tmp', 'size' => 1, 'time' => $now],
    ['name' => 'ghostnode-<b>.tar', 'size' => 1, 'time' => $now], 'kein array', ['name' => 'ghostnode-y.tar.age', 'size' => '9; drop', 'time' => 'x']]]);
t(count($a) === 2 && $a[0]['name'] === 'ghostnode-alt.tar' && !$a[0]['enc'] && $a[1]['size'] === 0 && $a[1]['time'] === 0, 'Archive (alter Agent „backups“): nur passende Namen, Zahlen nur als Zahl');
$l = bk_last_run($good);
t($l && $l['time'] === $now - 7200 && $l['rc'] === 0 && !$l['web'], 'letzter Lauf: neuester von Cron „backup“ / Auftrag „web-backup“');
$l = bk_last_run(['cron' => [['name' => 'backup', 'time' => $now - 86400, 'rc' => 0], ['name' => 'web-backup', 'time' => $now - 60, 'rc' => 2]]]);
t($l['rc'] === 2 && $l['web'], 'letzter Lauf: Auftrag aus der Webseite zählt');
// Laufstand von ghostnode-backup: „Archiv fertig, aber Lauf nicht zu Ende“ ist ein eigener Zustand
$mit = function (array $run) use ($good) { $x = $good; $x['backup']['run'] = $run; return $x; };
$file = 'ghostnode-2026-12-05_0317.tar.age';
$x = $mit(['state' => 'archiv', 'alive' => false, 'start' => $now - 7300, 'time' => $now - 7200, 'file' => $file]);
$x['cron'] = [['name' => 'backup', 'time' => $now - 2 * 86400, 'rc' => 0]];
$l = bk_last_run($x); $txt = json_encode(bk_health($x, [], $now), JSON_UNESCAPED_UNICODE);
t($l['state'] === 'offen' && $l['time'] === $now - 7300 && $l['file'] === $file, 'Archiv fertig, Lauf tot → „nicht zu Ende gekommen“ statt altem „ok“');
t(str_contains($txt, 'nicht zu Ende gekommen') && str_contains($txt, $file) && bk_health($x, [], $now)['level'] !== 'ok', '… mit Warnung');
$h = bk_overview_card($x, [], $now);
t(str_contains($h, 'nicht zu Ende gekommen (Archiv fertig)'), '… in der Übersicht');
$x['backup']['run']['state'] = 'abgebrochen'; unset($x['backup']['run']['alive']);
t(bk_last_run($x)['state'] === 'offen', 'abgebrochen (Signal) → ebenso');
foreach ([['state' => 'abgebrochen', 'rc' => 143], ['state' => 'fertig', 'rc' => 0], ['state' => 'fertig', 'rc' => 3]] as $r) {
    $y = $mit($r + ['start' => $now - 100, 'time' => $now - 50, 'file' => '']); $hl = bk_health($y, [], $now);
    t($hl['level'] === 'bad' && str_contains(json_encode($hl, JSON_UNESCAPED_UNICODE), 'kein neues Archiv'), 'ohne neues Archiv immer rot (' . $r['state'] . ', Code ' . $r['rc'] . ')');
}
$x = $mit(['state' => 'archiv', 'alive' => true, 'start' => $now - 600, 'time' => $now - 500, 'file' => $file]);
t(bk_last_run($x)['state'] === 'laeuft' && !str_contains(json_encode(bk_health($x, [], $now), JSON_UNESCAPED_UNICODE), 'zu Ende') && str_contains(bk_overview_card($x, [], $now), 'läuft noch'), 'Prozess lebt → „läuft noch“, keine Warnung');
t(str_contains(json_encode(bk_health($mit(['state' => 'laeuft', 'alive' => true, 'start' => $now - 30000, 'time' => $now - 30000]), [], $now), JSON_UNESCAPED_UNICODE), 'seit mehr als 6 Stunden'), 'läuft seit Stunden → Warnung');
$l = bk_last_run($mit(['state' => 'fertig', 'start' => $now - 100, 'time' => $now - 50, 'rc' => 0, 'file' => $file]));
t($l['state'] === 'fertig' && $l['time'] === $now - 50 && $l['rc'] === 0, 'Lauf von Hand (ohne Cron-Stand) zählt als letzter Lauf');
t(bk_last_run($mit(['state' => 'fertig', 'time' => $now - 9999, 'rc' => 2]))['rc'] === 0, 'älterer fertiger Laufstand verdrängt den neueren Cron-Stand nicht');
t(bk_run_state($mit(['state' => '<b>', 'time' => $now])) === null && bk_run_state($mit(['state' => 'fertig', 'time' => '1'])) === null, 'Laufstand: nur bekannte Werte');
$base = mktime(12, 0, 0, 6, 10, 2026);
t(bk_next_run($base) === mktime(3, 17, 0, 6, 11, 2026) && bk_next_run(mktime(2, 0, 0, 6, 10, 2026)) === mktime(3, 17, 0, 6, 10, 2026), 'nächster Lauf: täglich 03:17');
t(bk_keep_days($good) === 14 && bk_keep_days([]) === 14 && bk_keep_days(['backup' => ['keep_days' => '9']]) === 14, 'Aufbewahrung: 14 Tage (nur Zahl vom Agent)');
t(bk_hooks(['backup' => ['hooks' => ['mastodon', '<b>', '../x', 'pelican']]]) === ['mastodon' => 'Mastodon', 'pelican' => 'GhostServers (Pelican)'], 'Hooks: ungültige Namen verworfen');
t(bk_hooks($good) === ['mastodon' => 'Mastodon', 'pelican' => 'GhostServers (Pelican)', 'eigenes' => 'eigenes'], 'Hooks: bekannte Namen beschriftet, unbekannte bleiben');

// ---------- „Archive nur in der Cloud“
$nc = $good; $nc['backup']['local_newest'] = true;
t(!bk_local_newest($good) && !bk_local_newest(['backup' => ['local_newest' => '1']]) && bk_local_newest($nc), 'nur Cloud: nur ein echtes true vom Agent zählt');
t(bk_waiting(bk_archives($nc)) === 1 && bk_waiting([]) === 0, 'nur Cloud: ältere Archive warten auf ihre Kopie');
$h = bk_overview_card($nc, [], $now);
t(str_contains($h, 'nur das neueste · 1 warten auf ihre Kopie') && !str_contains($h, '14 Tage'), 'Übersicht: keine falsche „14 Tage“-Aussage');
$h = bk_plan_card($nc, []);
t(str_contains($h, 'lokal nur das neueste') && str_contains($h, '--nur-cloud=aus'), 'Plan: Einstellung sichtbar, Umschalten im Terminal');
t(str_contains(bk_plan_card($good, []), '--nur-cloud=an'), 'Plan: aus → Befehl zum Einschalten');
$x = $nc; foreach ($x['cloud']['targets'] as &$tz) $tz['enabled'] = false; unset($tz);
t(str_contains(json_encode(bk_health($x, [], $now)['items'], JSON_UNESCAPED_UNICODE), 'lokal wird nichts aufgeräumt'), 'nur Cloud ohne eingeschaltetes Ziel → Warnung');

// ---------- Gesamtzustand
$web = [['name' => 'auto_x.zip', 'time' => $now - 3600, 'size' => 2048]];
t(bk_health($good, $web, $now) === ['level' => 'ok', 'items' => []], 'ausgeschaltetes Ziel neben eingeschalteten → keine Warnung');
$g2 = $good; $g2['cloud']['targets'] = array_slice($g2['cloud']['targets'], 0, 2);
$h = bk_health($g2, $web, $now);
t($h['level'] === 'ok' && $h['items'] === [], 'alles frisch, verschlüsselt, Cloud ok → grün');
$x = $g2; $x['time'] = $now - 600;
t(bk_health($x, $web, $now)['level'] === 'warn' && str_contains(bk_health($x, $web, $now)['items'][0][1], 'veraltet'), 'Status veraltet → gelb');
$x = $g2; foreach ($x['backup']['archives'] as &$ar) $ar['time'] = $now - 40 * 3600; unset($ar);
t(bk_health($x, $web, $now)['level'] === 'bad', 'Server-Backup älter als 36 h → rot');
$x = $g2; $x['backup']['archives'] = [];
t(bk_health($x, $web, $now)['level'] === 'bad' && str_contains(json_encode(bk_health($x, $web, $now)['items'], JSON_UNESCAPED_UNICODE), 'Noch kein Server-Backup'), 'kein Archiv → rot');
$x = $g2; $x['cron'][0]['rc'] = 1;
t(bk_health($x, $web, $now)['level'] === 'bad', 'letzter Lauf fehlgeschlagen → rot');
$x = $g2; $x['cron'][0]['rc'] = 3;
t(bk_health($x, $web, $now)['level'] === 'warn' && str_contains(json_encode(bk_health($x, $web, $now)['items'], JSON_UNESCAPED_UNICODE), 'SQLite-Kopie') && !str_contains(json_encode(bk_health($x, $web, $now)['items'], JSON_UNESCAPED_UNICODE), 'alte MySQL'), 'nur die SQLite-Kopie fehlte (rc 3) → gelb, Text nennt die SQLite-Kopie');
$x = $g2; $x['backup']['archives'][1]['name'] = 'ghostnode-2026-12-05_0317.tar';
$hj = json_encode(bk_health($x, $web, $now)["items"], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
t(bk_health($x, $web, $now)['level'] === 'bad' && str_contains($hj, 'unverschlüsselt') && str_contains($hj, '/etc/ghostnode/backup-recipients.txt') && str_contains($hj, 'server/SECURITY.md') && str_contains($hj, 'ghostnode backup'),
    'neuestes Backup unverschlüsselt → rot (Handlungsbedarf) mit Grund und Abhilfe');
t(str_contains(bk_overview_card($x, $web, $now), 'Handlungsbedarf'), 'Übersicht: unverschlüsselt → „Handlungsbedarf“');
$x = $g2; $x['cloud'] = ['configured' => false, 'targets' => []];
t(bk_health($x, $web, $now)['level'] === 'warn' && str_contains(bk_health($x, $web, $now)['items'][0][1], 'Keine Cloud-Kopie'), 'keine Cloud-Kopie → gelb');
$x = $g2; $x['cloud']['targets'][1]['last']['rc'] = 1;
t(str_contains(json_encode(bk_health($x, $web, $now)['items'], JSON_UNESCAPED_UNICODE), 's3') && bk_health($x, $web, $now)['level'] === 'warn', 'Cloud-Fehler bei einem Ziel → gelb, mit Namen');
$x = $g2; $x['cloud']['targets'][0]['ok_time'] = $now - 3 * 86400;
t(bk_health($x, $web, $now)['level'] === 'warn', 'Cloud seit 2 Tagen ohne Erfolg → gelb');
t(bk_health(null, [], $now)['level'] === 'bad' && bk_health(null, $web, $now)['level'] === 'ok' && bk_health(null, [['time' => $now - 9 * 86400, 'size' => 1]], $now)['level'] === 'warn',
    'ohne Agent (Webhosting): Webseiten-Backups zählen');

// ---------- Konten + Rechte
$own = 'bkown' . bin2hex(random_bytes(3));
$OWN = auth_create($own, 'Test-Passwort-123!', 1, 'Besitzerin');                                         // Administrator (is_system)
$SYSROLE = $mkrole(['system.manage', 'admin.access']);
$SYS = auth_create('bksys' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $SYSROLE, 'System ohne Backup-Recht');
$DL = auth_create('bkdl' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['backup.download']), 'Nur Backup-Recht');
$NO = auth_create('bkno' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'users.view']), 'Ohne Backup');
$writeStatus($good);

$login($NO);
t(!bk_tab_visible() && count(array_filter((array)BK_ADMIN_TABS['backup'][2], 'can')) === 0, 'ohne backup.download/system.manage: Bereich unsichtbar');
$login($DL);
t(bk_tab_visible() && !can('system.manage'), 'nur backup.download: Bereich sichtbar');
t(!bk_can_act()[0], 'nur backup.download: keine Server-Aufträge');
ob_start(); admin_bk_view(); $v = ob_get_clean();
preg_match_all('/<div class="panel (?:[a-z-]+ )?sz-(s|m|l|xl)\b/', $v, $m);
t($m[1] === ['xl', 'm', 'm'] && !str_contains($v, 'value="bk_do"'), 'nur backup.download: Übersicht + Webseiten-Backups + Hinweis (XL | M+M), keine Aufträge');
t(!str_contains($v, 'ghostnode-2026-12-05') && !str_contains($v, 'hetzner') && !str_contains($v, 'bucket/gn') && !str_contains($v, 'Cloud-Ziele</span>') && !str_contains($v, 'Enthalten')
  && !str_contains($v, 'Letzte Aufträge') && !str_contains($v, 'cloud_upload') && !str_contains($v, 'Mastodon'), 'nur backup.download: keine Archive, Ziele, Remotes/Ordner, Hooks, Aufträge');
t(str_contains($v, 'Details nur mit dem Recht „System“') && str_contains($v, 'system.manage') && str_contains($v, 'Letztes Webseiten-Backup') && !str_contains($v, 'Letztes Server-Backup'),
    'nur backup.download: Übersicht nur Webseite + neutraler Hinweis');
t(str_contains(bk_overview_card($good, $web, $now, true), 'Alles in Ordnung') && str_contains(bk_overview_card($good, [], $now, true), 'Handlungsbedarf'), 'eingeschränkte Übersicht: Zustand nur aus Webseiten-Backups');
file_put_contents(SV_DIR . '/results/a.json', json_encode(['id' => 'a', 'action' => 'cloud_upload', 'arg' => 's3', 'by' => $own, 'started' => $now - 60, 'finished' => $now - 50, 'state' => 'ok', 'out' => 'GEHEIME-AUSGABE']));
file_put_contents(SV_DIR . '/results/b.json', json_encode(['id' => 'b', 'action' => 'update', 'by' => $own, 'started' => $now - 30, 'state' => 'ok', 'out' => 'x']));
$j = bk_jobs_card(sv_results(40), []);
t(!str_contains($j, 'GEHEIME-AUSGABE') && !str_contains($j, '>update'), 'Aufträge-Karte: Ausgabe nur mit system.manage (Karte selbst nur für system.manage)');
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'backup'])) && !$reqs(), 'nur backup.download: kein Auftrag (sv_request: RootAdmin)');
$w = bk_web_card([['name' => 'auto_2026.zip', 'time' => $now, 'size' => 4096]], current_user());
t(str_contains($w, 'backup.php?auto=auto_2026.zip') && str_contains($w, 'value="backup_delete"') && str_contains($w, 'value="backup_now"') && !str_contains($w, 'value="backup_restore"'),
    'Webseiten-Backups: Download/Löschen/Erstellen mit backup.download, Wiederherstellen nicht');
t(substr_count($w, 'name="tab" value="backup"') === 2 && str_contains($w, 'sz-m'), 'Webseiten-Backups: Formulare bleiben im Bereich Backup, Größe M');

$login($SYS);
$w = bk_web_card([['name' => 'auto_2026.zip', 'time' => $now, 'size' => 4096]], current_user());
t(bk_tab_visible() && !str_contains($w, 'backup_delete') && !str_contains($w, 'backup_restore') && !str_contains($w, 'href="backup.php') && str_contains($w, '#paket'),
    'system.manage ohne backup.download: Liste sichtbar, kein Download/Löschen/Wiederherstellen');
t(!bk_can_act()[0] && str_contains(bk_can_act()[1], 'RootAdmin'), 'system.manage ohne RootAdmin-Eintrag: nur Ansicht');
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'backup']), '/kein RootAdmin.*Server-Code/') && !$reqs(), 'ohne RootAdmin und ohne eingerichteten Server-Code: kein Auftrag');
// Besitzerin, 2026-12-05: normale Admins (system.manage) nur mit Server-Code – nur wenn der Agent ihn verlangt; Zugänge nie
$writeStatus(['otp' => true] + $good);
t(bk_can_act()[0] && sv_needs_code('backup') && str_contains(bk_otp_field('backup'), 'name="otp"'), 'normaler Admin + Server-Code eingerichtet: darf auslösen, mit Code-Feld');
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'backup']), '/Server-Code/') && !$reqs(), 'normaler Admin ohne Code: kein Auftrag');
admin_bk_post('bk_do', ['do' => 'backup', 'otp' => '654321']);
t(($reqs()[0]['otp'] ?? '') === '654321' && ($reqs()[0]['action'] ?? '') === 'backup', 'normaler Admin mit Code: Auftrag mit Code an den Agent'); $clear();
test_2fa_session((int)((int)$SYS));
t(throws(fn() => admin_bk_post('bk_cloud_wipe', ['confirm' => 'LÖSCHEN', 'otp' => '123456']), '/nur RootAdmins/') && throws(fn() => admin_bk_post('bk_cloud_add', ['typ' => 'sftp', 'name' => 'x2', 'host' => 'u2.example', 'user' => 'u2', 'otp' => '123456']), '/nur RootAdmins/')
  && throws(fn() => admin_bk_post('bk_cloud_remove', ['target' => 's3', 'confirm' => 's3', 'zugang' => '1', 'otp' => '123456']), '/nur RootAdmins/') && throws(fn() => sv_request('cloud_wipe', 'alle', '123456'), '/nur RootAdmins/') && !$reqs(),
  'normaler Admin: Zugänge anlegen/löschen auch mit Code und Bestätigung nie');
t(!str_contains(bk_cloud_card($good, $now), 'bk_cloud_wipe') && !str_contains(bk_cloud_card($good, $now), 'name="zugang"') && !str_contains(bk_cloud_add_card($good), 'name="host"'), 'normaler Admin: kein Formular für Zugänge');
test_2fa_off();
$writeStatus($good);

$own_u = $login($OWN);
file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n@" . $own . "\n");
t(bk_can_act()[0], 'Besitzerin als RootAdmin: darf auslösen');
$w = bk_web_card([['name' => 'auto_2026.zip', 'time' => $now, 'size' => 4096]], current_user());
t(str_contains($w, 'value="backup_restore"') && str_contains($w, 'WIEDERHERSTELLEN') && str_contains($w, 'enctype="multipart/form-data"'), 'Besitzer-Konto: Wiederherstellen (Liste + Upload) mit Bestätigung');

// ---------- Aufträge
$msg = admin_bk_post('bk_do', ['do' => 'backup']);
$r = $reqs();
t(str_contains($msg, 'Auftrag angenommen') && count($r) === 1 && $r[0]['action'] === 'backup' && $r[0]['arg'] === '' && $r[0]['by'] === $own, '„Jetzt sichern“ → Agent-Auftrag backup');
$clear();
admin_bk_post('bk_do', ['do' => 'cloud_test', 'target' => 's3']);
admin_bk_post('bk_do', ['do' => 'cloud_upload', 'target' => '1']);
admin_bk_post('bk_do', ['do' => 'cloud_off', 'target' => 's3']);
admin_bk_post('bk_do', ['do' => 'cloud_on', 'target' => 'alt']);
$r = array_map(fn($x) => $x['action'] . '|' . $x['arg'], $reqs()); sort($r);
t($r === ['cloud_test|s3', 'cloud_toggle|alt an', 'cloud_toggle|s3 aus', 'cloud_upload|1'], 'Test/Hochladen/An/Aus → cloud_test, cloud_upload, cloud_toggle NAME an|aus');
$clear();
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'cloud_upload', 'target' => 'alt']), '/ist aus/') && !$reqs(), 'Hochladen in ausgeschaltetes Ziel abgelehnt');
t(str_contains(admin_bk_post('bk_do', ['do' => 'cloud_on', 'target' => 's3']), 'schon an') && !$reqs(), 'schon an → kein Auftrag');
foreach (['../x', 'a b', 'x;reboot', '$(id)', '', 'gibtsnicht', str_repeat('a', 33), '-rf'] as $bad)
    t(throws(fn() => admin_bk_post('bk_do', ['do' => 'cloud_test', 'target' => $bad]), '/gibt es nicht/') && !$reqs(), 'unbekanntes/ungültiges Ziel abgelehnt: ' . json_encode($bad));
$q = $db->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'Backup: Cloud-Auftrag abgelehnt' AND username = ? AND level = 'security'"); $q->execute([$own]);
t((int)$q->fetchColumn() >= 8, "Audit: abgelehnte Cloud-Aufträge als Sicherheits-Eintrag ($engine)");
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'update'])) && throws(fn() => admin_bk_post('bk_do', ['do' => 'restart:nginx'])) && throws(fn() => admin_bk_post('bk_other', [])) && !$reqs(),
    'nur die Backup-Knöpfe (kein update/restart über diesen Bereich)');
// direkt über sv_request (gleiche Prüfung wie im Agent)
t(throws(fn() => sv_request('cloud_toggle', 's3 vielleicht'), '/Ungültige Angabe/') && throws(fn() => sv_request('cloud_toggle', 's3'), '/Ungültige Angabe/')
  && throws(fn() => sv_request('cloud_test', 'nicht-da'), '/Ungültige Angabe/') && throws(fn() => sv_request('cloud_test', "s3\nreboot"), '/Ungültige Angabe/') && !$reqs(), 'sv_request: Argumente streng geprüft, nur gemeldete Ziele');
t(sv_cloud_arg_ok('cloud_toggle', 's3 an', ['s3']) && !sv_cloud_arg_ok('cloud_toggle', 's3  an', ['s3']) && !sv_cloud_arg_ok('cloud_upload', 's3', []) && sv_cloud_arg_ok('cloud_list', 's3', ['s3']) && !sv_cloud_arg_ok('cloud_list', 'x', ['s3']) && !sv_cloud_arg_ok('cloud_unbekannt', 's3', ['s3']), 'sv_cloud_arg_ok: Form und Zielliste');
$q = $db->prepare("SELECT level FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? AND detail = 'cloud_toggle s3 aus'"); $q->execute([$own]);
t($q->fetchColumn() === 'security', "Audit: Cloud-Ziel ausschalten als Sicherheits-Eintrag ($engine)");
$q = $db->prepare("SELECT level FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? AND detail = 'cloud_test s3'"); $q->execute([$own]);
t($q->fetchColumn() === 'info', 'Audit: Cloud-Test protokolliert');
// Server-Code eingerichtet: RootAdmin brauchen trotzdem keinen (Besitzerin, 2026-12-05)
$writeStatus(['otp' => true] + $good);
t(!sv_needs_code('cloud_test') && !sv_needs_code('cloud_upload') && !sv_needs_code('cloud_add') && !sv_needs_code('backup'), 'RootAdmin: kein Server-Code, auch wenn er eingerichtet ist');
admin_bk_post('bk_do', ['do' => 'cloud_test', 'target' => 's3', 'otp' => '123 456']);
t(count($reqs()) === 1 && !isset($reqs()[0]['otp']), 'RootAdmin: Auftrag ohne Server-Code an den Agent (ein mitgeschickter Code wird verworfen)');
$clear();
$c = bk_cloud_card(json_decode((string)file_get_contents(SV_DIR . '/status.json'), true), $now);
t(substr_count($c, 'name="otp"') === 0 && substr_count($c, 'class="bk-acts"') === 3 && str_contains($c, 'bk_cloud_wipe') && str_contains($c, 'name="zugang"'), 'Cloud-Karte (RootAdmin): je Ziel Aktionen, Bearbeiten, Entfernen, alle Zugänge löschen – ohne Server-Code-Feld');
// Step-up
set_setting('server_stepup', '1');
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'cloud_test', 'target' => 's3', 'otp' => '123456']), '/ohne zweiten Faktor|Zwei-Faktor/') && !$reqs(), 'mit Step-up: Cloud-Aufträge erst nach Passwort + 2FA');
set_setting('server_stepup', '0');
$writeStatus($good);
// Ansicht als Rolle
$_SESSION['auth']['preview'] = $SYSROLE; $pu = current_user(true);
t(!empty($pu['preview']) && !bk_can_act()[0] && throws(fn() => admin_bk_post('bk_do', ['do' => 'backup']), '/Ansicht als Rolle/') && !$reqs(), 'Ansicht als Rolle: keine Aufträge');
unset($_SESSION['auth']['preview']); $login($OWN);

// ---------- Darstellung
$o = bk_overview_card($good, $web, $now);
t(str_contains($o, 'sz-xl') && str_contains($o, 'Letztes Server-Backup') && str_contains($o, '2,0 GB') && str_contains($o, ' · verschlüsselt') && str_contains($o, '14 Tage · 2 Archive')
  && str_contains($o, '(täglich 03:17)') && str_contains($o, '2 von 3 Zielen an') && str_contains($o, 'Letztes Webseiten-Backup'), 'Übersicht: letztes Backup, nächster Lauf, Aufbewahrung, Cloud, Webseite');
t(str_contains($o, 'role="status"') && preg_match('/<span aria-hidden="true">(?:▲|<svg class="gn-ui".{0,200}?<\/svg>)<\/span> (Alles in Ordnung|Achtung – bitte prüfen|Handlungsbedarf)/u', $o), 'Übersicht: Zustand mit Symbol UND Text (nicht nur Farbe)');
t(str_contains(bk_overview_card($g2, $web, $now), 'Alles in Ordnung') && str_contains(bk_overview_card(null, [], $now), 'Handlungsbedarf'), 'Übersicht: grün/rot als Text');
$sc = bk_server_card($good, []);
t(str_contains($sc, 'sz-l') && str_contains($sc, 'ghostnode-2026-12-05_0317.tar.age') && str_contains($sc, 'keinen Download über die Webseite') && !preg_match('/href="[^"]*ghostnode-2026/', $sc),
    'Server-Backups: Liste ohne Download-Link, Hinweis auf Ort und Verschlüsselung');
t(str_contains($sc, 'value="bk_do"') && str_contains($sc, 'value="backup"') && substr_count($sc, 'btn-gold') === 1 && !str_contains($sc, 'name="otp"'), 'Server-Backups: „Jetzt sichern“ (eine hervorgehobene Aktion, ohne Server-Code)');
$pc = bk_parts_card($good);
t(str_contains($pc, 'sz-s') && str_contains($pc, 'Mastodon') && str_contains($pc, 'GhostServers (Pelican)') && str_contains($pc, 'backup.d/eigenes.sh') && str_contains($pc, 'Einstellungen (/etc/ghostnode)'), 'Enthalten: feste Teile + Hooks');
$cc = bk_cloud_card($good, $now);
t(str_contains($cc, 'sz-l') && substr_count($cc, 'value="cloud_test"') === 3 && substr_count($cc, 'value="cloud_off"') === 2 && substr_count($cc, 'value="cloud_on"') === 1
  && str_contains($cc, 'value="cloud_upload" disabled'), 'Cloud-Ziele: Test, Hochladen (nur wenn an), An/Aus je Ziel');
t(str_contains($cc, 'Object Lock 30 Tage') && str_contains($cc, 'behält 14 Tage') && str_contains($cc, '5,0 MB') && str_contains($cc, 'ghostnode cloud einrichten NAME') && !preg_match('/rclone\.conf[^<]*<\/code>|token|secret|passw/i', $cc),
    'Cloud-Ziele: Object Lock, Anzahl, Größe, Einrichten-Hinweis, keine Zugangsdaten');
t(str_contains(bk_cloud_card(['cloud' => ['configured' => false]], $now), 'Noch kein Cloud-Ziel') && str_contains(bk_cloud_card([], $now), 'ghostnode cloud einrichten NAME'), 'Cloud-Ziele: nicht eingerichtet → Terminal-Hinweis');
$bad = $good; $bad['cloud']['targets'][0] = ['name' => '<b>x', 'enabled' => true, 'remote' => '<script>x</script>', 'type' => '<b>', 'dir' => '"><img src=x>', 'last' => ['time' => 1, 'rc' => 1, 'msg' => '<script>alert(1)</script>']];
$cc = preg_replace('#<img class="gn-pi"[^>]*>#', '', bk_cloud_card($bad, $now));   // Kartenbilder gehören zur Seite
t(!str_contains($cc, '<script') && !str_contains($cc, '<img') && str_contains($cc, '&lt;script&gt;') && !str_contains($cc, 'value="&lt;b&gt;x"'), 'Cloud-Ziele: fremde Werte escaped');
t(str_contains(bk_restore_card(), 'age -d') && str_contains(bk_restore_card(), 'sz-s'), 'Zurückholen: Anleitung (S)');
// 4er-Raster: Zeilen füllen sich (XL | L+S | L+S | M+M)
ob_start(); admin_bk_view(); $v = ob_get_clean();
preg_match_all('/<div class="panel (?:[a-z-]+ )?sz-(s|m|l|xl)\b/', $v, $m);
$w = ['s' => 1, 'm' => 2, 'l' => 3, 'xl' => 4]; $rows = []; $cur = 0;
foreach ($m[1] as $z) { $cur += $w[$z]; if ($cur >= 4) { $rows[] = $cur; $cur = 0; } }
t($m[1] === ['xl', 'l', 's', 'l', 's', 'm', 'm', 'm', 'm', 'xl'] && $cur === 0 && !array_filter($rows, fn($r) => $r !== 4), 'Raster mit Agent: XL | L+S | L+S | M+M | M+M | ☁ XL (🗄 steht jetzt auf der Seite Speicher; keine Lücken) ' . implode(',', $m[1]));
t(str_contains($v, 'class="gna-grid nx-masonry"') && substr_count($v, '<div') === substr_count($v, '</div>'), 'Ansicht: 4er-Mauerwerk, Tags geschlossen');
unlink(SV_DIR . '/status.json');
ob_start(); admin_bk_view(); $v = ob_get_clean();
preg_match_all('/<div class="panel (?:[a-z-]+ )?sz-(s|m|l|xl)\b/', $v, $m);
t($m[1] === ['xl', 'm', 'm'] && str_contains($v, 'GhostNode-Root-Server') && !str_contains($v, 'value="bk_do"'), 'ohne Agent: XL | M+M, Hinweis, keine Server-Aufträge');

// ---------- 💾 Erweiterungen: Plan, Prüfung, Ziele anlegen/bearbeiten/entfernen, S3-Umschlag, Liste, Warnungen, Wächter
$login($OWN); $clear();
$OWNU = current_user();
$stepup = function (bool $on) use ($OWNU) { if ($on) test_2fa_session((int)(int)$OWNU['id']); else test_2fa_off(); };
$stepup(false);
$priv = openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$pub = openssl_pkey_get_details($priv)['key'];
$ext = $good;
$ext['seal_pub'] = $pub;
$ext['backup'] += ['schedule' => '5 2 * * *', 'recipient_keys' => ['age1k3yaj2yf…vsau93'], 'sqlite_copy' => true, 'disk' => ['total' => 100 * 1073741824, 'free' => 50 * 1073741824],
    'verify' => ['time' => $now - 600, 'rc' => 0, 'file' => 'ghostnode-2026-12-05_0317.tar.age', 'size' => 2 * 1073741824, 'msg' => 'ok: age-Kopf gültig (1 Schlüssel)']];
$ext['backup']['keep_days'] = 30;
$ext['cloud']['targets'][2] = $tg(['name' => 'box', 'enabled' => false, 'type' => 'sftp', 'remote' => 'gn-box', 'dir' => 'gn', 'last' => null, 'ok_time' => null, 'count' => null, 'total' => null,
    'host' => 'u1.your-storagebox.de', 'user' => 'u1', 'port' => 23, 'pubkey' => 'ssh-ed25519 ' . str_repeat('A', 68) . ' ghostnode-cloud-box']);
$ext['cloud']['targets'][0]['listing'] = ['time' => $now - 60, 'files' => [['name' => 'ghostnode-2026-12-05_0317.tar.age', 'size' => 5, 'time' => '2026-12-05 03:20:00'],
    ['name' => 'ghostnode-2026-11-01_0317.tar.age', 'size' => 5, 'time' => '2026-11-01 03:20:00'], ['name' => '../etc/passwd', 'size' => 1, 'time' => 'x']]];
$writeStatus($ext);
// Plan
t(bk_schedule($ext) === [2, 5] && bk_schedule($good) === [3, 17] && bk_schedule(['backup' => ['schedule' => '99 3 * * *']]) === [3, 17] && bk_next_run(mktime(12, 0, 0, 6, 10, 2026), [2, 5]) === mktime(2, 5, 0, 6, 11, 2026), 'Plan: Uhrzeit vom Agent, sonst 03:17');
t(str_contains(bk_overview_card($ext, $web, $now), '(täglich 02:05)') && str_contains(bk_overview_card($ext, $web, $now), '30 Tage'), 'Übersicht: Uhrzeit und Aufbewahrung aus dem Plan');
admin_bk_post('bk_plan', ['tage' => '30', 'zeit' => '02:05']);
t(array_map(fn($x) => $x['action'] . '|' . $x['arg'], $reqs()) === ['backup_plan|tage=30 zeit=02:05'], 'Plan speichern → Auftrag backup_plan „tage=30 zeit=02:05“');
$clear();
foreach ([['tage' => '2'], ['tage' => '366'], ['tage' => '7;reboot'], ['zeit' => '24:00'], ['zeit' => '3:17'], ['tage' => '', 'zeit' => '']] as $bad)
    t(throws(fn() => admin_bk_post('bk_plan', $bad)) && !$reqs(), 'Plan: ungültig abgelehnt ' . json_encode($bad));
t(throws(fn() => sv_request('backup_plan', 'tage=30 tage=31')) && throws(fn() => sv_request('backup_plan', 'rm=1')) && throws(fn() => sv_request('backup_plan', '')) && !$reqs(), 'sv_request backup_plan: Form streng geprüft');
$q = $db->prepare("SELECT level FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? AND detail = 'backup_plan tage=30 zeit=02:05'"); $q->execute([$own]);
t($q->fetchColumn() === 'security', "Audit: Plan ändern als Sicherheits-Eintrag ($engine)");
// Prüfen: liest nur → ohne Server-Code, auch wenn der Agent einen verlangt
$writeStatus(['otp' => true] + $ext);
admin_bk_post('bk_do', ['do' => 'verify']);
t(array_map(fn($x) => $x['action'] . '|' . $x['arg'] . '|' . ($x['otp'] ?? ''), $reqs()) === ['backup_verify||'] && !sv_needs_code('backup_verify') && !sv_needs_code('backup_plan') && !sv_needs_code('cloud_add'), 'Prüfen → backup_verify; RootAdmin nie mit Server-Code');
$clear(); $writeStatus($ext);
// Liste
admin_bk_post('bk_do', ['do' => 'cloud_list', 'target' => 's3']);
t(array_map(fn($x) => $x['action'] . '|' . $x['arg'], $reqs()) === ['cloud_list|s3'], 'Liste → cloud_list NAME'); $clear();
// Bearbeiten
admin_bk_post('bk_cloud_edit', ['target' => 's3', 'dir' => '/bucket/neu', 'keep' => '20', 'bw' => '', 'lock' => '14']);
admin_bk_post('bk_cloud_edit', ['target' => 'box', 'dir' => 'gn', 'keep' => '7', 'bw' => '8M', 'lock' => '30']);
$r = array_map(fn($x) => $x['action'] . '|' . $x['arg'], $reqs()); sort($r);
t($r === ['cloud_edit|box dir=gn keep=7 bw=8M', 'cloud_edit|s3 dir=bucket/neu keep=20 bw=- lock=14'], 'Bearbeiten → cloud_edit (Object Lock nur bei S3) ' . json_encode($r));
$clear();
foreach ([['dir' => '../x', 'keep' => '3'], ['dir' => 'a//b', 'keep' => '3'], ['dir' => 'x', 'keep' => '0'], ['dir' => 'x', 'keep' => '400'], ['dir' => 'x', 'keep' => '3', 'bw' => '1M;reboot'], ['dir' => 'x y', 'keep' => '3']] as $bad)
    t(throws(fn() => admin_bk_post('bk_cloud_edit', ['target' => 's3'] + $bad), '/Ungültige Angabe/') && !$reqs(), 'Bearbeiten: ungültig abgelehnt ' . json_encode($bad));
t(throws(fn() => admin_bk_post('bk_cloud_edit', ['target' => 'fehlt', 'dir' => 'x', 'keep' => '3']), '/gibt es nicht/') && throws(fn() => sv_request('cloud_edit', 's3 host=evil.example')) && throws(fn() => sv_request('cloud_edit', 's3')) && !$reqs(), 'Bearbeiten: unbekanntes Ziel / fremde Schlüssel abgelehnt');
// Entfernen + alles löschen: Name/LÖSCHEN eintippen + immer Passwort/2FA
t(throws(fn() => admin_bk_post('bk_cloud_remove', ['target' => 's3', 'confirm' => 'S3'])) && throws(fn() => admin_bk_post('bk_cloud_remove', ['target' => 's3', 'confirm' => 's3']), '/ohne zweiten Faktor|Zwei-Faktor/') && !$reqs(), 'Entfernen: Name + Bestätigung (Passwort/2FA) nötig, obwohl die Zusatz-Bestätigung aus ist');
t(throws(fn() => sv_request('cloud_remove', 's3')) && throws(fn() => sv_request('cloud_wipe', 'alle')) && throws(fn() => sv_request('cloud_remove', 's3', '', $OWNU), '/Zentrale/') && !$reqs(), 'sv_request: Zugänge löschen ohne Bestätigung / aus der Admin-App abgelehnt');
$stepup(true);
admin_bk_post('bk_cloud_remove', ['target' => 's3', 'confirm' => 's3', 'zugang' => '1']);
admin_bk_post('bk_cloud_remove', ['target' => 'box', 'confirm' => 'box']);
$r = array_map(fn($x) => $x['action'] . '|' . $x['arg'], $reqs()); sort($r);
t($r === ['cloud_remove|box', 'cloud_remove|s3 zugang'], 'Entfernen → cloud_remove NAME [zugang]'); $clear();
t(throws(fn() => admin_bk_post('bk_cloud_wipe', ['confirm' => 'ja'])) && !$reqs(), 'Alle Zugänge löschen: nur mit LÖSCHEN');
$writeStatus($ext);   // ohne eingerichteten Server-Code: für RootAdmin trotzdem (Besitzerin, 2026-12-05)
t(str_contains(bk_cloud_card($ext, $now), 'bk_cloud_wipe'), 'Alle Zugänge löschen: RootAdmin auch ohne eingerichteten Server-Code angeboten');
admin_bk_post('bk_cloud_wipe', ['confirm' => 'LÖSCHEN']);
t(array_map(fn($x) => $x['action'] . '|' . $x['arg'], $reqs()) === ['cloud_wipe|alle'], 'Alle Zugänge löschen → cloud_wipe alle'); $clear();
$q = $db->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? AND level = 'security' AND (detail LIKE 'cloud_remove%' OR detail = 'cloud_wipe alle')"); $q->execute([$own]);
t((int)$q->fetchColumn() === 3, "Audit: Entfernen/Löschen als Sicherheits-Einträge ($engine)");
// Anlegen: RootAdmin (auch ohne eingerichteten Server-Code), immer Passwort + 2FA, dann Storage Box
$writeStatus($ext);
t(str_contains(bk_cloud_add_card($ext), 'name="host"') && !str_contains(bk_cloud_add_card($ext), 'name="otp"'), 'Anlegen: RootAdmin sieht das Formular ohne Server-Code-Feld');
$stepup(false);
t(throws(fn() => admin_bk_post('bk_cloud_add', ['typ' => 'sftp', 'name' => 'box2', 'host' => 'u2.your-storagebox.de', 'user' => 'u2']), '/ohne zweiten Faktor|Zwei-Faktor/') && !$reqs(), 'Anlegen: ohne Passwort/2FA abgelehnt');
$stepup(true);
admin_bk_post('bk_cloud_add', ['typ' => 'sftp', 'name' => 'box2', 'host' => 'U2.Your-Storagebox.de', 'user' => 'u2', 'port' => '', 'dir' => '', 'keep' => '', 'bw' => '', 'otp' => '123456']);
$r = $reqs();
t(count($r) === 1 && $r[0]['action'] === 'cloud_add' && $r[0]['arg'] === 'box2 sftp dir=ghostnode-backups keep=14 host=u2.your-storagebox.de user=u2 port=23' && !isset($r[0]['seal']), 'Storage Box → cloud_add (Port 23, Standardordner, kein Kennwort) ' . json_encode($r[0]['arg'] ?? ''));
$clear();
foreach ([['name' => 's3'], ['name' => '../x'], ['host' => 'h;reboot'], ['host' => '-oProxyCommand=x'], ['user' => 'u x'], ['port' => '70000'], ['dir' => '../etc'], ['keep' => '0'], ['bw' => 'x']] as $bad)
    t(throws(fn() => admin_bk_post('bk_cloud_add', $bad + ['typ' => 'sftp', 'name' => 'box3', 'host' => 'u3.example', 'user' => 'u3', 'otp' => '123456'])) && !$reqs(), 'Storage Box: ungültig abgelehnt ' . json_encode($bad));
t(throws(fn() => admin_bk_post('bk_cloud_add', ['typ' => 'drive', 'name' => 'gd']), '/ghostnode cloud einrichten/') && !$reqs(), 'Google Drive & Co. → nur Terminal (Hinweis)');
t(throws(fn() => sv_request('cloud_add', 'neu sftp host=h.example user=u dir=x')) && throws(fn() => sv_request('cloud_add', 's3 sftp host=h.example user=u dir=x keep=3'))
  && throws(fn() => sv_request('cloud_add', 'neu sftp host=h.example user=u dir=x keep=3 secret=x')) && throws(fn() => sv_request('cloud_test', 's3', '', null, ['id' => str_repeat('a', 16), 'seal' => str_repeat('A', 400)]), '/Ungültige Angabe/') && !$reqs(),
    'sv_request cloud_add: Pflichtfelder, freier Name, nur bekannte Schlüssel; Umschlag nur bei cloud_add');
// Anlegen: S3 – Zugang nur verschlüsselt (an den öffentlichen Schlüssel des Agents), nie gespeichert/protokolliert
$SEC = 'GEHEIM/s3+Secret=0123456789abcdef'; $KID = 'AKIDWEB12345678';
$_POST = ['s3_secret' => $SEC]; $_REQUEST = ['s3_secret' => $SEC];
$msg = admin_bk_post('bk_cloud_add', ['typ' => 's3', 'name' => 'hs3', 'endpoint' => 'https://FSN1.your-objectstorage.com/', 'region' => 'fsn1', 'dir' => 'bucket/gn', 'keep' => '7', 'lock' => '30', 's3_key' => $KID, 's3_secret' => $SEC, 'otp' => '123456']);
$r = $reqs(); $raw = implode('', array_map('file_get_contents', glob(SV_DIR . '/requests/*.json')));
t(count($r) === 1 && $r[0]['arg'] === 'hs3 s3 dir=bucket/gn keep=7 endpoint=fsn1.your-objectstorage.com region=fsn1 lock=30' && preg_match('#^[A-Za-z0-9+/]{300,1400}={0,2}$#', (string)($r[0]['seal'] ?? '')), 'S3 → cloud_add mit Umschlag, Argumente ohne Zugang ' . json_encode($r[0]['arg'] ?? ''));
t(!str_contains($raw, $SEC) && !str_contains($raw, $KID) && !str_contains($msg, $SEC) && !isset($_POST['s3_secret']) && !isset($_REQUEST['s3_secret']), 'S3: Geheimnis und Schlüssel-ID nie im Klartext in der Auftragsdatei/Meldung, POST-Feld entfernt');
openssl_private_decrypt(base64_decode((string)$r[0]['seal']), $plain, $priv, OPENSSL_PKCS1_OAEP_PADDING);
$pl = json_decode((string)$plain, true);
t(is_array($pl) && $pl['rid'] === $r[0]['id'] && $pl['n'] === 'hs3' && $pl['k'] === $KID && $pl['s'] === $SEC && abs($pl['ts'] - time()) < 60, 'S3: Umschlag nur mit dem privaten Schlüssel des Agents lesbar, gebunden an Auftrag, Ziel und Zeit');
t(substr(sprintf('%o', fileperms(glob(SV_DIR . '/requests/*.json')[0])), -3) === '660', 'S3: Auftragsdatei 0660 (nur root + Web-Gruppe, wird sofort abgeholt)');
$q = $db->prepare('SELECT action, detail FROM audit_log WHERE username = ?'); $q->execute([$own]); $aud = json_encode($q->fetchAll(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$ev = ''; try { $ev = json_encode($db->query('SELECT * FROM ' . (function_exists('db_table') ? db_table('event_log') : 'event_log'))->fetchAll(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); } catch (Throwable $e) { $ev = ''; }
t(!str_contains($aud, $SEC) && !str_contains($aud, $KID) && str_contains($aud, 'Backup: Cloud-Ziel anlegen') && !str_contains($ev, $SEC), "S3: Audit/Ereignis-Log ohne Zugang, Anlegen protokolliert ($engine)");
$q = $db->prepare("SELECT level FROM audit_log WHERE action = 'Backup: Cloud-Ziel anlegen' AND username = ? AND detail = 'hs3 (S3)'"); $q->execute([$own]);
t($q->fetchColumn() === 'security', 'Audit: Ziel anlegen als Sicherheits-Eintrag');
$clear();
foreach ([['s3_secret' => 'kurz'], ['s3_secret' => 'mit leer zeichen 123'], ['s3_key' => "AKID\nX12345"], ['endpoint' => 'http://e.example'], ['endpoint' => 'e.example/../x'], ['region' => 'FSN 1'], ['lock' => '9999']] as $bad) {
    $e = ''; try { admin_bk_post('bk_cloud_add', $bad + ['typ' => 's3', 'name' => 'hs4', 'endpoint' => 'e.example', 'dir' => 'b/x', 's3_key' => $KID, 's3_secret' => $SEC, 'otp' => '123456']); } catch (Throwable $x) { $e = $x->getMessage(); }
    t($e !== '' && !str_contains($e, $SEC) && !str_contains($e, 'kurz') && !$reqs(), 'S3: ungültig abgelehnt, Meldung ohne Zugang ' . json_encode(array_keys($bad)));
}
$x = ['otp' => true] + $ext; unset($x['seal_pub']); $writeStatus($x);
t(throws(fn() => admin_bk_post('bk_cloud_add', ['typ' => 's3', 'name' => 'hs4', 'endpoint' => 'e.example', 'dir' => 'b/x', 's3_key' => $KID, 's3_secret' => $SEC]), '/ghostnode update/') && !$reqs(), 'S3: ohne Schlüssel vom Agent → nichts gesendet');
$weak = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]))['key'];
t(bk_seal_pub(['seal_pub' => $weak]) === '' && bk_seal_pub(['seal_pub' => "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----\n"]) === '' && bk_seal_pub($ext) === $pub, 'S3: nur RSA ≥ 3072 Bit vom Agent wird benutzt');
$writeStatus(['otp' => true] + $ext); $stepup(false);
// Darstellung der neuen Teile
$cc = bk_cloud_card($ext, $now);
t(str_contains($cc, 'value="cloud_list"') && str_contains($cc, 'ssh-ed25519 ' . str_repeat('A', 68)) && str_contains($cc, 'Hetzner Console') && str_contains($cc, 'sftp -P 23 u1@u1.your-storagebox.de') && !preg_match('/token|secret|passw/i', $cc),
    'Cloud-Ziele: Liste, öffentlicher Schlüssel + Anleitung für die Storage Box, keine Zugangsdaten');
t(str_contains($cc, 'Nur in der Cloud: 1') && str_contains($cc, 'Nur lokal: 1') && str_contains($cc, 'ghostnode-2026-11-01_0317.tar.age') && !str_contains($cc, '../etc/passwd'), 'Cloud-Ziele: Vergleich „Nur in der Cloud / Nur lokal“ (nur gültige Namen)');
t(str_contains($cc, 'value="bk_cloud_edit"') && str_contains($cc, 'value="bk_cloud_remove"') && str_contains($cc, 'value="bk_cloud_wipe"') && substr_count($cc, 'name="lock"') === 1, 'Cloud-Ziele: Bearbeiten (Object Lock nur bei S3), Entfernen, alle Zugänge löschen');
$ac = bk_cloud_add_card($ext);
t(str_contains($ac, 'sz-m') && str_contains($ac, 'value="sftp"') && str_contains($ac, 'value="s3"') && str_contains($ac, 'type="password" required maxlength="128" autocomplete="new-password"') && !preg_match('/name="s3_secret"[^>]*value=/', $ac)
  && str_contains($ac, 'ghostnode cloud einrichten NAME') && str_contains($ac, 'disabled title="Erst oben bestätigen"'), 'Hinzufügen: Storage Box + S3 (verdecktes Feld ohne Wert), OAuth-Hinweis, ohne Bestätigung gesperrt');
t(str_contains(bk_cloud_add_card(['cloud' => []] + $good), 'ghostnode update'), 'Hinzufügen: ohne Schlüssel vom Agent → Hinweis statt S3-Formular');
$writeStatus($ext);
$pc = bk_plan_card($ext, []);
t(str_contains($pc, 'sz-m') && str_contains($pc, 'value="30"') && str_contains($pc, 'value="02:05"') && str_contains($pc, 'value="verify"') && str_contains($pc, 'age1k3yaj2yf…vsau93') && str_contains($pc, 'SQLite-Kopie der Webseite') && str_contains($pc, 'datenbank-sqlite/webseite') && !str_contains($pc, 'alte MySQL') && str_contains($pc, 'ok'),
    'Plan & Prüfung: Formular, Prüfen-Knopf, letzte Prüfung, öffentliche Schlüssel, Hinweis SQLite-Kopie (kein Spiegel mehr)');
$login($DL); t(!str_contains(bk_plan_card($ext, []), 'name="tage"') && !str_contains(bk_cloud_add_card($ext), 'name="host"'), 'ohne Recht: Plan/Anlegen nur Ansicht'); $login($OWN);
// Warnungen
$x = $ext; $x['backup']['recipients'] = false; $x['backup']['recipient_keys'] = [];
t(bk_health($x, $web, $now)['level'] === 'bad' && str_contains(json_encode(bk_health($x, $web, $now)['items'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'Kein age-Schlüssel'), 'Warnung: kein age-Empfänger → rot');
$x = $ext; $x['backup']['disk'] = ['total' => 100 * 1073741824, 'free' => 3 * 1073741824];
t(bk_health($x, $web, $now)['level'] === 'warn' && str_contains(json_encode(bk_health($x, $web, $now)['items'], JSON_UNESCAPED_UNICODE), 'Wenig Platz'), 'Warnung: wenig Platz (weniger als 2× neuestes Archiv / 10 %) → gelb');
$x = $ext; $x['backup']['verify']['rc'] = 1; $x['backup']['verify']['msg'] = 'kein age-Kopf';
t(bk_health($x, $web, $now)['level'] === 'bad', 'Warnung: Prüfung des neuesten Archivs fehlgeschlagen → rot');
$x['backup']['verify']['file'] = 'ghostnode-2026-12-04_0317.tar.age';
t(!str_contains(json_encode(bk_health($x, $web, $now)['items'], JSON_UNESCAPED_UNICODE), 'Prüfung'), 'Warnung: alte Prüfung eines älteren Archivs zählt nicht');
$x = $ext; $x['cloud']['targets'][0]['ok_time'] = $now - 49 * 3600;
t(str_contains(json_encode(bk_health($x, $web, $now)['items'], JSON_UNESCAPED_UNICODE), 'seit mehr als 2 Tagen'), 'Warnung: > 48 h ohne erfolgreichen Cloud-Upload');
// Wächter: jedes Problem einmal ins Ereignis-Log (→ Logs → Discord), dann „wieder in Ordnung“
require_once $root . '/inc/core/logs.php';
set_setting('bk_watch_last', '[]');
$evc = fn() => (int)$db->query("SELECT COUNT(*) FROM " . (function_exists('db_table') ? db_table('event_log') : 'event_log') . " WHERE area = 'backup'")->fetchColumn();
$e0 = $evc();
$x = $ext; $x['backup']['disk'] = ['total' => 100 * 1073741824, 'free' => 3 * 1073741824]; $x['backup']['recipients'] = false;
$r1 = bk_watch($x, $web, $now); $e1 = $evc();
$x['backup']['disk']['free'] = 2 * 1073741824;   // andere Zahl, gleiches Problem
$r2 = bk_watch($x, $web, $now); $e2 = $evc();
$r3 = bk_watch($ext, $web, $now); $e3 = $evc();
$r4 = bk_watch($ext, $web, $now); $e4 = $evc();
t($e1 - $e0 === 2 && $e2 === $e1 && $e3 === $e2 + 1 && $e4 === $e3 && str_contains($r1, '2 neu') && $r4 === 'alles in Ordnung', "Wächter: je Problem eine Meldung, keine Wiederholung, einmal „wieder in Ordnung“ ($engine) $r1 / $r2 / $r3");
$lv = $db->query("SELECT level FROM " . (function_exists('db_table') ? db_table('event_log') : 'event_log') . " WHERE area = 'backup' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
t(array_slice($lv, -3) === ['error', 'warn', 'info'] || array_slice($lv, -3) === ['warn', 'error', 'info'], 'Wächter: Stufen Fehler/Warnung/Info ' . json_encode($lv));
require_once $root . '/inc/core/tasks.php';
t(isset(TASKS['bkwatch']) && TASKS['bkwatch'][4] === true && TASKS['bkwatch'][3] === 15, 'Aufgabe „Backup-Wächter“ (alle 15 min, standardmäßig an)');
$writeStatus($ext); set_setting('bk_watch_last', '[]');
t(is_string(task_run('bkwatch')), 'Aufgabe bkwatch läuft im Aufgabenplaner');
// Ansicht: Bestätigungsfeld für RootAdmin auch ohne Zusatz-Bestätigung
ob_start(); admin_bk_view(); $v = ob_get_clean();
t(str_contains($v, 'Cloud-Zugänge anlegen, entfernen und löschen gehen nur aus einer Anmeldung mit 2FA') && !str_contains($v, 'name="password"'), 'Ansicht: Zugänge nur aus einer 2FA-Anmeldung – kein Passwort-Formular');
unlink(SV_DIR . '/status.json'); $clear();

// ---------- Einbindung
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, "require_once __DIR__ . '/inc/admin/backup_tab.php'") && str_contains($adm, '+ BK_ADMIN_ACTIONS;') && str_contains($adm, 'isset(BK_ADMIN_ACTIONS[$act])') && str_contains($adm, '+ BK_ADMIN_TABS +')
  && str_contains($adm, 'admin_bk_view()'), 'admin.php: Bereich, Aktion und Ansicht eingebunden');
t(array_keys(BK_ADMIN_ACTIONS) === ['bk_do', 'bk_plan', 'bk_cloud_add', 'bk_cloud_edit', 'bk_cloud_remove', 'bk_cloud_wipe', 'bk_speicher'] && array_unique(BK_ADMIN_ACTIONS) === ['bk_do' => 'system.manage']
  && BK_ADMIN_TABS['backup'][2] === ['backup.download', 'system.manage'], 'Rechte: ansehen backup.download|system.manage, alle Aktionen system.manage');
t(str_contains($adm, "'backup_delete' => 'backup.download', 'backup_now' => 'backup.download'") && str_contains($adm, "if (empty(current_user()['role_is_system'])) throw new InvalidArgumentException('Nur das Besitzer-Konto darf wiederherstellen.');"),
    'Webseiten-Backups: Rechte und Besitzer-Prüfung beim Wiederherstellen unverändert');
t(!str_contains($adm, 'value="backup_restore"') && str_contains($adm, 'admin.php?tab=backup'), 'System-Bereich: Liste verschoben, Link auf 💾 Backup');
require_once $root . '/inc/admin/nav.php';
t(in_array('backup', ADMIN_NAV_GROUPS['server'][2], true) && ADMIN_NAV_GROUPS['server'][1] === 'System' && in_array('speicher', ADMIN_NAV_GROUPS['server'][2], true), 'Menü: „System“ enthält 💾 Backup und 🗄 Speicher');
$dict = (string)file_get_contents($root . '/assets/js/site-dict.js');
t(str_contains($dict, '"Server-Backups"') && str_contains($dict, '"Cloud-Ziele"') && str_contains($dict, '"Jetzt sichern"') && str_contains($dict, '"Webseiten-Backups"'), 'Texte im Wörterbuch (i18n-build gelaufen)');

echo "\n$n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
