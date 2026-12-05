<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → 💾 Backup (inc/admin/backup_tab.php + Cloud-Aufträge in server_tab.php/cloud_card.php).
 * Nur Mocks: Agent-Ordner, Status und Superuser-Liste liegen in einem Wegwerf-Ordner (SV_DIR / SV_SUPERUSERS_FILE),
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
$base = mktime(12, 0, 0, 6, 10, 2026);
t(bk_next_run($base) === mktime(3, 17, 0, 6, 11, 2026) && bk_next_run(mktime(2, 0, 0, 6, 10, 2026)) === mktime(3, 17, 0, 6, 10, 2026), 'nächster Lauf: täglich 03:17');
t(bk_keep_days($good) === 14 && bk_keep_days([]) === 14 && bk_keep_days(['backup' => ['keep_days' => '9']]) === 14, 'Aufbewahrung: 14 Tage (nur Zahl vom Agent)');
t(bk_hooks(['backup' => ['hooks' => ['mastodon', '<b>', '../x', 'pelican']]]) === ['mastodon' => 'Mastodon', 'pelican' => 'Gameserver-Panel (Pelican)'], 'Hooks: ungültige Namen verworfen');
t(bk_hooks($good) === ['mastodon' => 'Mastodon', 'pelican' => 'Gameserver-Panel (Pelican)', 'eigenes' => 'eigenes'], 'Hooks: bekannte Namen beschriftet, unbekannte bleiben');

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
t(bk_health($x, $web, $now)['level'] === 'warn', 'nur Spiegel in alte MySQL fehlte (rc 3) → gelb');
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
t(!str_contains($v, 'ghostnode-2026-12-05') && !str_contains($v, 'hetzner') && !str_contains($v, 'bucket/gn') && !str_contains($v, '☁ Cloud-Ziele') && !str_contains($v, 'Enthalten')
  && !str_contains($v, 'Letzte Aufträge') && !str_contains($v, 'cloud_upload') && !str_contains($v, 'Mastodon'), 'nur backup.download: keine Archive, Ziele, Remotes/Ordner, Hooks, Aufträge');
t(str_contains($v, 'Details nur mit dem Recht „System“') && str_contains($v, 'system.manage') && str_contains($v, 'Letztes Webseiten-Backup') && !str_contains($v, 'Letztes Server-Backup'),
    'nur backup.download: Übersicht nur Webseite + neutraler Hinweis');
t(str_contains(bk_overview_card($good, $web, $now, true), 'Alles in Ordnung') && str_contains(bk_overview_card($good, [], $now, true), 'Handlungsbedarf'), 'eingeschränkte Übersicht: Zustand nur aus Webseiten-Backups');
file_put_contents(SV_DIR . '/results/a.json', json_encode(['id' => 'a', 'action' => 'cloud_upload', 'arg' => 's3', 'by' => $own, 'started' => $now - 60, 'finished' => $now - 50, 'state' => 'ok', 'out' => 'GEHEIME-AUSGABE']));
file_put_contents(SV_DIR . '/results/b.json', json_encode(['id' => 'b', 'action' => 'update', 'by' => $own, 'started' => $now - 30, 'state' => 'ok', 'out' => 'x']));
$j = bk_jobs_card(sv_results(40), []);
t(!str_contains($j, 'GEHEIME-AUSGABE') && !str_contains($j, '>update'), 'Aufträge-Karte: Ausgabe nur mit system.manage (Karte selbst nur für system.manage)');
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'backup'])) && !$reqs(), 'nur backup.download: kein Auftrag (sv_request: Superuser)');
$w = bk_web_card([['name' => 'auto_2026.zip', 'time' => $now, 'size' => 4096]], current_user());
t(str_contains($w, 'backup.php?auto=auto_2026.zip') && str_contains($w, 'value="backup_delete"') && str_contains($w, 'value="backup_now"') && !str_contains($w, 'value="backup_restore"'),
    'Webseiten-Backups: Download/Löschen/Erstellen mit backup.download, Wiederherstellen nicht');
t(substr_count($w, 'name="tab" value="backup"') === 2 && str_contains($w, 'sz-m'), 'Webseiten-Backups: Formulare bleiben im Bereich Backup, Größe M');

$login($SYS);
$w = bk_web_card([['name' => 'auto_2026.zip', 'time' => $now, 'size' => 4096]], current_user());
t(bk_tab_visible() && !str_contains($w, 'backup_delete') && !str_contains($w, 'backup_restore') && !str_contains($w, 'href="backup.php') && str_contains($w, '📦'),
    'system.manage ohne backup.download: Liste sichtbar, kein Download/Löschen/Wiederherstellen');
t(!bk_can_act()[0] && str_contains(bk_can_act()[1], 'Superuser'), 'system.manage ohne Superuser-Eintrag: nur Ansicht');
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'backup']), '/Nur Superuser/') && !$reqs(), 'ohne Superuser: kein Auftrag');

$own_u = $login($OWN);
file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n@" . $own . "\n");
t(bk_can_act()[0], 'Besitzerin als Superuser: darf auslösen');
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
t(sv_cloud_arg_ok('cloud_toggle', 's3 an', ['s3']) && !sv_cloud_arg_ok('cloud_toggle', 's3  an', ['s3']) && !sv_cloud_arg_ok('cloud_upload', 's3', []) && !sv_cloud_arg_ok('cloud_list', 's3', ['s3']), 'sv_cloud_arg_ok: Form und Zielliste');
$q = $db->prepare("SELECT level FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? AND detail = 'cloud_toggle s3 aus'"); $q->execute([$own]);
t($q->fetchColumn() === 'security', "Audit: Cloud-Ziel ausschalten als Sicherheits-Eintrag ($engine)");
$q = $db->prepare("SELECT level FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? AND detail = 'cloud_test s3'"); $q->execute([$own]);
t($q->fetchColumn() === 'info', 'Audit: Cloud-Test protokolliert');
// Server-Code: Agent verlangt ihn → Cloud-Aufträge brauchen ihn, „Jetzt sichern“ (wie bisher) nicht
$writeStatus(['otp' => true] + $good);
t(sv_needs_code('cloud_test') && sv_needs_code('cloud_upload') && sv_needs_code('cloud_toggle') && !sv_needs_code('backup'), 'Server-Code für Cloud-Aufträge, nicht für Backup');
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'cloud_test', 'target' => 's3']), '/Server-Code/') && !$reqs(), 'ohne Server-Code kein Cloud-Auftrag');
admin_bk_post('bk_do', ['do' => 'cloud_test', 'target' => 's3', 'otp' => '123 456']);
t(($reqs()[0]['otp'] ?? '') === '123456', 'Server-Code geht mit dem Auftrag an den Agent');
$clear();
$c = bk_cloud_card(json_decode((string)file_get_contents(SV_DIR . '/status.json'), true), $now);
t(substr_count($c, 'name="otp"') === 3 && substr_count($c, 'class="bk-acts"') === 3, 'Cloud-Karte: je Ziel ein Formular mit Server-Code-Feld');
// Step-up
set_setting('server_stepup', '1');
t(throws(fn() => admin_bk_post('bk_do', ['do' => 'cloud_test', 'target' => 's3', 'otp' => '123456']), '/Passwort und 2FA/') && !$reqs(), 'mit Step-up: Cloud-Aufträge erst nach Passwort + 2FA');
set_setting('server_stepup', '0');
$writeStatus($good);
// Ansicht als Rolle
$_SESSION['auth']['preview'] = $SYSROLE; $pu = current_user(true);
t(!empty($pu['preview']) && !bk_can_act()[0] && throws(fn() => admin_bk_post('bk_do', ['do' => 'backup']), '/Ansicht als Rolle/') && !$reqs(), 'Ansicht als Rolle: keine Aufträge');
unset($_SESSION['auth']['preview']); $login($OWN);

// ---------- Darstellung
$o = bk_overview_card($good, $web, $now);
t(str_contains($o, 'sz-xl') && str_contains($o, 'Letztes Server-Backup') && str_contains($o, '2,0 GB') && str_contains($o, '🔒 verschlüsselt') && str_contains($o, '14 Tage · 2 Archive')
  && str_contains($o, '(täglich 03:17)') && str_contains($o, '2 von 3 Zielen an') && str_contains($o, 'Letztes Webseiten-Backup'), 'Übersicht: letztes Backup, nächster Lauf, Aufbewahrung, Cloud, Webseite');
t(str_contains($o, 'role="status"') && preg_match('/<span aria-hidden="true">[✔▲✖]<\/span> (Alles in Ordnung|Achtung – bitte prüfen|Handlungsbedarf)/u', $o), 'Übersicht: Zustand mit Symbol UND Text (nicht nur Farbe)');
t(str_contains(bk_overview_card($g2, $web, $now), 'Alles in Ordnung') && str_contains(bk_overview_card(null, [], $now), 'Handlungsbedarf'), 'Übersicht: grün/rot als Text');
$sc = bk_server_card($good, []);
t(str_contains($sc, 'sz-l') && str_contains($sc, 'ghostnode-2026-12-05_0317.tar.age') && str_contains($sc, 'keinen Download über die Webseite') && !preg_match('/href="[^"]*ghostnode-2026/', $sc),
    'Server-Backups: Liste ohne Download-Link, Hinweis auf Ort und Verschlüsselung');
t(str_contains($sc, 'value="bk_do"') && str_contains($sc, 'value="backup"') && substr_count($sc, 'btn-gold') === 1 && !str_contains($sc, 'name="otp"'), 'Server-Backups: „Jetzt sichern“ (eine hervorgehobene Aktion, ohne Server-Code)');
$pc = bk_parts_card($good);
t(str_contains($pc, 'sz-s') && str_contains($pc, 'Mastodon') && str_contains($pc, 'Gameserver-Panel (Pelican)') && str_contains($pc, 'backup.d/eigenes.sh') && str_contains($pc, 'Einstellungen (/etc/ghostnode)'), 'Enthalten: feste Teile + Hooks');
$cc = bk_cloud_card($good, $now);
t(str_contains($cc, 'sz-l') && substr_count($cc, 'value="cloud_test"') === 3 && substr_count($cc, 'value="cloud_off"') === 2 && substr_count($cc, 'value="cloud_on"') === 1
  && str_contains($cc, 'value="cloud_upload" disabled'), 'Cloud-Ziele: Test, Hochladen (nur wenn an), An/Aus je Ziel');
t(str_contains($cc, 'Object Lock 30 Tage') && str_contains($cc, '14 / 14') && str_contains($cc, '5,0 MB') && str_contains($cc, 'ghostnode cloud einrichten NAME') && !preg_match('/rclone\.conf[^<]*<\/code>|token|secret|passw/i', $cc),
    'Cloud-Ziele: Object Lock, Anzahl, Größe, Einrichten-Hinweis, keine Zugangsdaten');
t(str_contains(bk_cloud_card(['cloud' => ['configured' => false]], $now), 'Noch kein Cloud-Ziel') && str_contains(bk_cloud_card([], $now), 'ghostnode cloud einrichten NAME'), 'Cloud-Ziele: nicht eingerichtet → Terminal-Hinweis');
$bad = $good; $bad['cloud']['targets'][0] = ['name' => '<b>x', 'enabled' => true, 'remote' => '<script>x</script>', 'type' => '<b>', 'dir' => '"><img src=x>', 'last' => ['time' => 1, 'rc' => 1, 'msg' => '<script>alert(1)</script>']];
$cc = bk_cloud_card($bad, $now);
t(!str_contains($cc, '<script') && !str_contains($cc, '<img') && str_contains($cc, '&lt;script&gt;') && !str_contains($cc, 'value="&lt;b&gt;x"'), 'Cloud-Ziele: fremde Werte escaped');
t(str_contains(bk_restore_card(), 'age -d') && str_contains(bk_restore_card(), 'sz-s'), 'Zurückholen: Anleitung (S)');
// 4er-Raster: Zeilen füllen sich (XL | L+S | L+S | M+M)
ob_start(); admin_bk_view(); $v = ob_get_clean();
preg_match_all('/<div class="panel (?:[a-z-]+ )?sz-(s|m|l|xl)\b/', $v, $m);
$w = ['s' => 1, 'm' => 2, 'l' => 3, 'xl' => 4]; $rows = []; $cur = 0;
foreach ($m[1] as $z) { $cur += $w[$z]; if ($cur >= 4) { $rows[] = $cur; $cur = 0; } }
t($m[1] === ['xl', 'l', 's', 'l', 's', 'm', 'm'] && $cur === 0 && !array_filter($rows, fn($r) => $r !== 4), 'Raster mit Agent: XL | L+S | L+S | M+M (keine Lücken) ' . implode(',', $m[1]));
t(str_contains($v, 'class="gna-grid nx-masonry"') && substr_count($v, '<div') === substr_count($v, '</div>'), 'Ansicht: 4er-Mauerwerk, Tags geschlossen');
unlink(SV_DIR . '/status.json');
ob_start(); admin_bk_view(); $v = ob_get_clean();
preg_match_all('/<div class="panel (?:[a-z-]+ )?sz-(s|m|l|xl)\b/', $v, $m);
t($m[1] === ['xl', 'm', 'm'] && str_contains($v, 'GhostNode-Root-Server') && !str_contains($v, 'value="bk_do"'), 'ohne Agent: XL | M+M, Hinweis, keine Server-Aufträge');

// ---------- Einbindung
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, "require_once __DIR__ . '/inc/admin/backup_tab.php'") && str_contains($adm, '+ BK_ADMIN_ACTIONS;') && str_contains($adm, 'isset(BK_ADMIN_ACTIONS[$act])') && str_contains($adm, '+ BK_ADMIN_TABS +')
  && str_contains($adm, 'admin_bk_view()'), 'admin.php: Bereich, Aktion und Ansicht eingebunden');
t(BK_ADMIN_ACTIONS === ['bk_do' => 'system.manage'] && BK_ADMIN_TABS['backup'][2] === ['backup.download', 'system.manage'], 'Rechte: ansehen backup.download|system.manage, auslösen system.manage');
t(str_contains($adm, "'backup_delete' => 'backup.download', 'backup_now' => 'backup.download'") && str_contains($adm, "if (empty(current_user()['role_is_system'])) throw new InvalidArgumentException('Nur das Besitzer-Konto darf wiederherstellen.');"),
    'Webseiten-Backups: Rechte und Besitzer-Prüfung beim Wiederherstellen unverändert');
t(!str_contains($adm, 'value="backup_restore"') && str_contains($adm, 'admin.php?tab=backup'), 'System-Bereich: Liste verschoben, Link auf 💾 Backup');
require_once $root . '/inc/admin/nav.php';
t(in_array('backup', ADMIN_NAV_GROUPS['server'][2], true), 'Menü: „Server & Dienste“ enthält 💾 Backup');
$dict = (string)file_get_contents($root . '/assets/js/site-dict.js');
t(str_contains($dict, '"Server-Backups"') && str_contains($dict, '"Cloud-Ziele"') && str_contains($dict, '"Jetzt sichern"') && str_contains($dict, '"Webseiten-Backups"'), 'Texte im Wörterbuch (i18n-build gelaufen)');

echo "\n$n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
