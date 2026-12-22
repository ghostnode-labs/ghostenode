<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 9.6 „Status-Seite“ (inc/modules/status.php, status.php, inc/admin/st_tab.php, Recht status.manage) – nur Testdaten.
 *   php tools/tests/status96_test.php          (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/status96_test.php   (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * HTTP und TCP werden nie echt geöffnet (Mock-Callbacks), der Server-Agent ist ein Mock ($GLOBALS['__st_agent']). Keine Webhooks/Mails.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnst-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('UPL_DIR', $tmp . '/upl');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/status.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/status.php';
require __DIR__ . '/../../inc/admin/st_tab.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "== Status ($engine)\n";
$db = site_db();
st_schema();
t(!array_diff(['svc', 'daynum', 'n', 'up', 'deg', 'down', 'ms_sum'], db_columns($db, 'status_days')) && !array_diff(['id', 'svc', 'title', 'body', 'state', 'created', 'updated', 'author'], db_columns($db, 'status_notes')), 'Tabellen status_days / status_notes');

// Dienste aus dem Mock-Agent: Live, Mastodon, Mail, Mumble, Panel – Lavalink nie
$GLOBALS['__st_agent'] = ['time' => time(), 'services' => [['name' => 'ghostnode-live', 'active' => true], ['name' => 'mumble-server', 'active' => true], ['name' => 'lavalink', 'active' => true]],
    'mastodon' => ['installed' => true, 'url' => 'https://social.test'], 'mail' => ['on' => true], 'pelican' => ['installed' => true, 'url' => 'https://panel.test', 'wings' => true]];
$svcs = st_public_services();
t(isset($svcs['live'], $svcs['mastodon'], $svcs['smtp'], $svcs['imap'], $svcs['panel'], $svcs['wings'], $svcs['mumble']), 'Dienste aus dem Agent erkannt');
t(!array_filter(array_keys($svcs), fn($k) => stripos($k, 'lava') !== false) && !array_filter($svcs, fn($v) => stripos($v[1], 'lavalink') !== false), 'Lavalink bleibt draußen');
t($svcs['mumble'][2] === 'tcp' && (int)$svcs['mumble'][4] === 64738, 'Mumble: TCP-Port 64738');

// GhostCloud (Nextcloud) / GhostPad (CryptPad) / GhostDrop: nur wenn eingerichtet, Prüfung per status.php-JSON bzw. Startseite bzw. up.css (Mocks, kein Netz)
$agSave = $GLOBALS['__st_agent'];
$GLOBALS['__st_agent'] = ['time' => time(), 'services' => []];
upl_conf(true);
t(!array_intersect(['nextcloud', 'cryptpad', 'ghostdrop'], array_keys(st_public_services())), 'GhostCloud/GhostPad/GhostDrop nicht eingerichtet → nicht geprüft');
mkdir(UPL_DIR, 0700, true); file_put_contents(UPL_DIR . '/upload.conf', "host=up.site.test\nsite=https://site.test\n"); upl_conf(true);
$GLOBALS['__st_agent'] = ['time' => time(), 'services' => [], 'nextcloud' => ['installed' => true, 'url' => 'https://cloud.test'], 'docs' => ['installed' => true, 'url' => 'https://docs.test']];
$svcs = st_public_services();
t(($svcs['nextcloud'][1] ?? '') === 'GhostCloud (Nextcloud)' && ($svcs['cryptpad'][1] ?? '') === 'GhostPad (CryptPad)' && ($svcs['ghostdrop'][1] ?? '') === 'GhostDrop', 'Namen: GhostCloud (Nextcloud), GhostPad (CryptPad), GhostDrop');
t($svcs['nextcloud'][3] === 'https://cloud.test/status.php' && $svcs['cryptpad'][3] === 'https://docs.test/' && $svcs['ghostdrop'][3] === 'https://up.site.test/assets/up.css', 'Prüfadressen: status.php, Startseite, assets/up.css');
$ncj = fn(string $b, int $c = 200) => fn($u) => strpos($u, 'cloud.test') !== false ? [$c, $b] : [200, 'x'];
$ok = $ncj('{"installed":true,"maintenance":false,"needsDbUpgrade":false,"version":"33.0.0.1"}');
[$o1] = st_http('https://cloud.test/status.php', 'nextcloud', $ok);
[$o2, , $m2] = st_http('https://cloud.test/status.php', 'nextcloud', $ncj('{"installed":true,"maintenance":true}'));
[$o3, , $m3] = st_http('https://cloud.test/status.php', 'nextcloud', $ncj('{"installed":false,"maintenance":false}'));
[$o4, , $m4] = st_http('https://cloud.test/status.php', 'nextcloud', $ncj('<html>Bad Gateway</html>', 502));
[$o5, , $m5] = st_http('https://cloud.test/status.php', 'nextcloud', $ncj('{"installed":true,"maintenance":true}', 503));
t($o1 === true, 'GhostCloud: installed:true, maintenance:false → ok');
[$o6] = st_http('https://cloud.test/status.php', 'nextcloud', $ncj('{"installed":true,"maintenance":false}', 206));
t($o6 === true && strpos((string)file_get_contents(APP_ROOT . '/inc/modules/status.php'), 'CURLOPT_RANGE') === false, 'GhostCloud: Teilantwort 206 → ok; Abruf ohne Range');
t($o2 === false && $m2 === 'Wartung' && st_public_msg(false, $m2) === 'Wartung (503)', 'GhostCloud: Wartung → gestört (Wartung)');
t($o3 === false && $m3 === 'ungültig' && $o4 === false && $m4 === 'HTTP 502' && $o5 === false && $m5 === 'Wartung', 'GhostCloud: nicht installiert / 502 / 503-Wartung → gestört');
$res = st_check(fn($u) => strpos($u, 'docs.test') !== false ? [502, ''] : (strpos($u, 'cloud.test') !== false ? [200, '{"installed":true,"maintenance":false}'] : [200, 'x']), fn($h, $p) => true);
t($res['nextcloud'][2] === true && $res['cryptpad'][2] === false && $res['ghostdrop'][2] === true, 'st_check: GhostCloud ok, GhostPad 502 gestört, GhostDrop ok');
$GLOBALS['__st_agent'] = ['time' => time(), 'services' => [], 'nextcloud' => ['installed' => true, 'url' => 'http://cloud.test'], 'docs' => ['installed' => true, 'url' => 'https://docs.test/x y']];
t(!isset(st_public_services()['nextcloud']) && !isset(st_public_services()['cryptpad']), 'GhostCloud/GhostPad: ungültige URL (http, Pfad/Leerzeichen) → nicht geprüft');
$GLOBALS['__st_agent'] = $agSave; @unlink(UPL_DIR . '/upload.conf'); upl_conf(true);

// Prüfung mit Mocks
$calls = [];
$fetch = function (string $u) use (&$calls) { $calls[] = $u; return strpos($u, 'social.test') !== false ? [503, ''] : (strpos($u, 'panel.test') !== false ? [302, ''] : [200, '{"ok":true}']); };
$tcp = fn(string $h, int $p) => $p !== 993;   // IMAP „down“
$res = st_check($fetch, $tcp);
t($res['db'][2] === true && $res['site'][2] === true, 'Datenbank + Website ok');
t($res['mastodon'][2] === false && $res['mastodon'][4] === 'HTTP 503', 'Mastodon HTTP 503 → gestört');
t($res['panel'][2] === true && $res['imap'][2] === false && $res['smtp'][2] === true && $res['mumble'][2] === true, 'Panel 302 ok, IMAP down, SMTP/Mumble ok (TCP-Mock)');
t(st_public_msg(false, 'HTTP 503') === 'Fehler (503)' && st_public_msg(false, 'connect to 10.0.0.5:993 refused') === 'nicht erreichbar', 'öffentlicher Text: nie Rechner, Ports oder Fehlertexte');
// Wartungsseite (z. B. Pelican „artisan down“) → „Wartung (503)“ statt „Fehler (503)“; andere 503 bleiben Fehler
$mf = fn($body) => fn($u) => [503, $body];
[$okW, , $mW] = st_http('https://panel.example/', '2xx3xx', $mf('<html><title>Pelican</title>' . str_repeat(' ', 9000) . '503 | Maintenance</html>'));
t(!$okW && $mW === 'Wartung' && st_public_msg(false, $mW) === 'Wartung (503)', 'Wartungsseite (auch hinter 8 KB Kopf) → „Wartung (503)“');
[, , $mE] = st_http('https://panel.example/', '2xx3xx', $mf('<html>Bad Gateway</html>'));
t($mE === 'HTTP 503' && st_public_msg(false, $mE) === 'Fehler (503)', '503 ohne Wartungsseite bleibt „Fehler (503)“');
[$okO, , ] = st_http('https://panel.example/', '2xx3xx', fn($u) => [200, 'maintenance tips']);
t($okO, '200 mit dem Wort „maintenance“ bleibt ok');
t(st_state(true, 'langsam') === 'degraded' && st_state(false, 'x') === 'down' && st_state(true, 'ok') === 'up', 'Zustände up/degraded/down');

// Tagesverlauf (90 Tage) über Aufgabe; Zeitreise über st_record/st_days_add mit festem $now
$base = strtotime('2026-12-04 12:00:00');
$mk = fn(bool $ok, string $msg = 'ok') => ['a' => ['🅰', 'Dienst A', $ok, 120, $msg], 'b' => ['🅱', 'Dienst B', true, 80, 'ok']];
for ($d = 89; $d >= 0; $d--) {
    $t = $base - $d * 86400;
    st_record($mk($d !== 5), $t);                                        // Tag -5: alle Messungen gestört
    if ($d === 3) st_record($mk(true, 'langsam'), $t + 900);             // Tag -3: eine normale + eine langsame Messung
}
$sum = st_summary($base + 1800);
$A = null; foreach ($sum['services'] as $s) if ($s['id'] === 'a') $A = $s;
t($A && count($A['days']) === 90, '90 Tageswerte je Dienst');
t($A['days'][89 - 5] === 2, 'Tag mit nur gestörten Messungen = länger gestört (2)');
t($A['days'][89 - 3] === 1, 'Tag mit gemischten Messungen = zeitweise (1)');
t($A['days'][89] === 0 && $A['days'][0] === 0, 'normale Tage = 0');
t($A['up90'] !== null && $A['up90'] < 100 && $A['up90'] > 97, 'Verfügbarkeit 90 Tage berechnet (' . $A['up90'] . ' %)');
$st = $db->prepare('SELECT COUNT(*) FROM status_days WHERE svc = ?'); $st->execute(['a']);
t((int)$st->fetchColumn() <= ST_DAYS_KEEP + 1, 'ältere Tage werden gelöscht');
// Teilausfall im Gesamtzustand
st_record($mk(false), $base + 3600);
$sum = st_summary($base + 3700);
t($sum['ok'] === false && $sum['down'] === 1 && $sum['degraded'] === 0, 'Teilausfall: down = 1');
$json = json_decode(json_encode($sum), true);
t(isset($json['services'][0]['days'], $json['notes'], $json['days_end']) && !preg_match('/10\.0\.0|:993|refused/', json_encode($sum)), 'JSON-Aufbau, keine internen Angaben');

// Hinweise
$id1 = st_note_add('a', 'Wartung', 'Kurze Wartung heute Abend.', 'open', 'tester', $base);
$id2 = st_note_add('', 'Alt erledigt', '', 'resolved', 'tester', $base - 30 * 86400); st_note_state($id2, 'resolved', $base - 30 * 86400);
$pub = st_notes($base + 60);
t(count($pub) === 1 && $pub[0]['title'] === 'Wartung' && !isset($pub[0]['author']), 'öffentlich: offene Hinweise (alte erledigte ausgeblendet), ohne Verfasser');
t(count(st_notes($base + 60, true)) === 2 && st_notes($base + 60, true)[0]['author'] === 'tester', 'Verwaltung sieht alle');
t(err(fn() => st_note_add('', ' ', '', 'open', 'x')) !== '', 'Titel Pflicht');
st_note_state($id1, 'monitoring', $base + 120);
t(st_notes($base + 200)[0]['state'] === 'monitoring', 'Zustand ändern');
t(err(fn() => st_note_state($id1, 'kaputt')) !== '', 'unbekannter Zustand abgelehnt');
$long = st_note_add("a'; DROP TABLE x;--", str_repeat('ä', 300), str_repeat('b', 3000), 'open', 'x', $base);
$row = st_notes($base + 1, true)[0];
t(mb_strlen($row['title']) === 120 - 0 || mb_strlen($row['title']) <= 120, 'Titel gekürzt') ;
t(mb_strlen($row['body']) <= 2000 && $row['svc'] === '', 'Text gekürzt, ungültiger Dienst verworfen');

// Aufgabe mit Mocks (kein Webhook, kein Mail)
set_setting('status_webhook', ''); set_setting('status_email', '');
$out = st_task($fetch);
t(strpos($out, 'Dienste geprüft') !== false, 'Aufgabe läuft: ' . $out);

// Rechte: status.manage erbt von system.manage
t(isset(PERMISSIONS['status.manage']) && ST_ADMIN_TABS['status_notes'][2] === 'status.manage' && !array_diff(array_values(ST_ADMIN_ACTIONS), ['status.manage']), 'Recht status.manage, Tab + Aktionen');
$tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name, color) VALUES (?, ?)')->execute(['StSys' . $tag, '#38d5e6']); $r1 = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r1, 'system.manage']);
$db->prepare('INSERT INTO roles (name, color) VALUES (?, ?)')->execute(['StNone' . $tag, '#888888']); $r2 = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r2, 'users.view']);
t(in_array('status.manage', role_permissions($r1), true) && !in_array('status.manage', role_permissions($r2), true), 'Rolle mit system.manage erbt status.manage, andere nicht');

// Admin-Aktionen: ohne Recht abgelehnt; mit Recht + Protokoll
$U = auth_create('stu' . $tag, 'Test-Passwort-123!', $r2, 'Ohne');
$M = auth_create('stm' . $tag, 'Test-Passwort-123!', $r1, 'Mit');
$m = user_load($M); $u = user_load($U);
t(in_array('status.manage', $m['permissions'], true) && !in_array('status.manage', $u['permissions'], true), 'Konto mit system.manage darf, Konto ohne nicht');
t(err(fn() => admin_st_post('stn_add', ['title' => 'x'])) !== '', 'Aktion ohne angemeldetes Konto mit Recht abgelehnt');
t(err(fn() => admin_st_post('stn_zzz', [])) !== '', 'unbekannte Aktion abgelehnt');

// Seite rendern
function page(array $get = []): string { $_GET = $get; ob_start(); try { include __DIR__ . '/../../status.php'; } catch (Throwable $e) { ob_end_clean(); throw $e; } return ob_get_clean(); }
$_SERVER['REQUEST_METHOD'] = 'GET';
$html = page();
t(strpos($html, 'Teilausfall') !== false && substr_count($html, 'class="st-bars"') >= 2, 'Seite: Banner „Teilausfall“ + Balken je Dienst');
t(preg_match_all('/<i class="[^"]*" title="\d\d\.\d\d\.\d{4}: /', $html) >= 180, 'Seite: 90 Tagesbalken je Dienst mit Datum im Titel');
t(strpos($html, 'Wartung') !== false && strpos($html, 'Hinweise') !== false, 'Seite: Hinweise sichtbar');
t(strpos($html, '<script') === false || preg_match('/<script[^>]+src=/', $html) === 1 && !preg_match('/<script>(?!\s*<\/script>)/', $html), 'Seite: keine Inline-Skripte');
t(!preg_match('/10\.0\.0|connect to|refused/', $html), 'Seite: keine internen Angaben');
// JSON: neu + alter Name (status.php endet mit exit → eigener Prozess; nur im SQLite-Lauf, die Datei liegt im Wegwerf-Ordner)
if (!db_is_mysql()) foreach (['format=json' => ['format' => 'json'], 'api=1' => ['api' => '1']] as $label => $g) {
    $code = '$_SERVER=["REMOTE_ADDR"=>"127.0.0.1","HTTP_HOST"=>"site.test","SCRIPT_NAME"=>"/status.php"]; $_GET=' . var_export($g, true) . '; define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
        . 'require ' . var_export(__DIR__ . '/../../inc/core/pages.php', true) . '; require ' . var_export(__DIR__ . '/../../status.php', true) . ';';
    $o = shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1');
    $j = json_decode((string)$o, true);
    t(is_array($j) && isset($j['services'], $j['notes']), 'JSON ?' . $label . (is_array($j) ? '' : ' – ' . substr((string)$o, 0, 200)));
}

echo "\n$n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
