<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für den 📣 GhostChat-Ankündigungs-Bot (inc/modules/chatann.php, Karte in inc/admin/ghostchat_tab.php, Aufgabe „chatann“).
 * Nur Mocks: Ablage- und Raumlisten-Ordner im Wegwerf-Ordner, GitHub als Funktion, kein Netz, kein Synapse, keine echten Konten.
 * Prüft: nur SFW (18+-Club/-Text/-Poster/-Raum nie), nie in 🔞-Räume, keine Doppelposts, Not-Aus + Wartung stoppen, Grenzen je Lauf, Escaping,
 * Baseline beim Einschalten, Raumliste fail closed, Rechte + CSRF der Zentrale-Karte, Audit, Ablage-Format (Gegenstück: matrixank_root_test.sh).
 *   php tools/tests/chatann_test.php      ·   php tools/ci/my.php tools/tests/chatann_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnca-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/spool', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('CA_SPOOL', $tmp . '/spool');
define('CA_ROOMS_FILE', $tmp . '/raeume.json');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/chat18.php';
require_once $root . '/inc/modules/chatadmin.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/admin/ghostchat_tab.php';
require_once $root . '/inc/core/tasks.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db();
foreach (['discord_nsfw_off' => '', 'maintenance' => '0', 'matrix_host' => 'matrix.site.test', 'site_url' => 'https://site.test'] as $k => $v) set_setting($k, $v);
foreach (array_keys(CA_KINDS) as $k) foreach (['chatann_on_', 'chatann_init_', 'chatann_seen_'] as $p) set_setting($p . $k, '');
$first = auth_create('cabown' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
$ADM = auth_create('caadm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Admin');
$R = fn(string $c) => '!' . str_repeat($c, 43);
$ROOM = $R('a'); $ROOM18 = $R('b');
ch18_schema(); $db->exec('DELETE FROM chat18_rooms');
$db->prepare('INSERT INTO chat18_rooms (rkey, kind, name, room_id, status) VALUES (?, ?, ?, ?, ?)')->execute(['r00000001', 'room', 'x', $ROOM18, 'aktiv']);
$writeRooms = function (array $rooms, ?int $zeit = null) { file_put_contents(CA_ROOMS_FILE, json_encode(['v' => 1, 'zeit' => $zeit ?? time(), 'raeume' => $rooms])); };
$spool = fn() => array_map(fn($f) => json_decode((string)file_get_contents($f), true), glob(CA_SPOOL . '/*.json') ?: []);
$clear = function () { foreach (glob(CA_SPOOL . '/*') ?: [] as $f) @unlink($f); };
$audits = fn(string $a) => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE " . $db->quote($a . '%'))->fetchColumn();

// ---------- Raumliste (fail closed)
t(ca_rooms_info()['rooms'] === [] && ca_rooms_info()['why'] !== '', 'Raumliste fehlt → leer');
$writeRooms([['id' => $ROOM, 'name' => 'Neuigkeiten'], ['id' => $ROOM18, 'name' => 'Chat'], ['id' => $R('c'), 'name' => 'Nur 18+ Chat'], ['id' => 'kein-raum', 'name' => 'x'],
    ['id' => $R('d'), 'name' => '<b>Name</b>'], ['id' => $R('e')], 'x']);
$info = ca_rooms_info();
t(array_keys($info['rooms']) === [$ROOM, $R('d')], 'Raumliste: nur normale Räume (nie 🔞-Raum der Webseite, 18+-Name, ungültige ID)');
t(!str_contains(implode('', $info['rooms']), '<'), 'Raumnamen ohne < >');
$writeRooms([['id' => $ROOM, 'name' => 'Neuigkeiten']], time() - 7200); t(ca_rooms_info()['rooms'] === [], 'Raumliste älter als 1 Stunde → leer');
file_put_contents(CA_ROOMS_FILE, '{kaputt'); t(ca_rooms_info()['rooms'] === [], 'Raumliste ungültig → leer');
$writeRooms([['id' => $ROOM, 'name' => 'Neuigkeiten']]);
t(ca_room_ok($ROOM) && !ca_room_ok($ROOM18) && !ca_room_ok(''), 'ca_room_ok');

// ---------- Nachricht / Escaping
$m = ca_message('🚀', 'A <script>"x"</script> & B', ['Zeile <i>1</i>', "böse\x01"], 'https://site.test/events.php');
t(!str_contains($m['html'], '<script') && !str_contains($m['html'], '<i>') && str_contains($m['html'], '&lt;script&gt;') && str_contains($m['html'], '<a href="https://site.test/events.php">') && !preg_match('/[\x00-\x09\x0b-\x1f]/', $m['body']),
  'Nachricht: HTML escapt, nur <b>/<br>/<a>, keine Steuerzeichen');
$tags = preg_replace('#</?(b|br)>|<a href="https://[^"]+">|</a>#', '', $m['html']); t(!str_contains($tags, '<') && !str_contains($tags, '>'), 'Nachricht: nach Abzug der erlaubten Tags kein < oder >');
foreach (['http://x.test/', 'javascript:alert(1)', 'https://a.test/"onmouseover=', 'https://a.test/nsfw.php', 'https://a.test/x y', 'https://a.test/adult/x'] as $u)
    if (!throws(fn() => ca_message('i', 't', [], $u))) t(false, 'Adresse abgelehnt: ' . $u);
t(throws(fn() => ca_message('i', 't', [], 'https://a.test/nsfw.php')), 'Adressen: nur https, nie aus 18+-Bereichen/mit Sonderzeichen');

// ---------- Quellen (Mocks)
$rel = fn(string $v, string $body = '') => [200, json_encode([['tag_name' => 'vrc-nexus-v' . $v, 'prerelease' => false, 'draft' => false, 'published_at' => gmdate('c'), 'html_url' => 'https://github.com/x/y',
    'body' => $body, 'assets' => []]])];
$ver = '1.0.0'; $notes = "### New in 1.0.0\n- Neues **Feature** [Link](https://x.test)\n- 🔞 ***\n- Zweites <b>Ding</b>\n- Drittes\n- Viertes\n";
$fetch = function (string $url) use (&$ver, &$notes, $rel) { return str_contains($url, 'vrc_nexus') ? $rel($ver, $notes) : [200, '[]']; };
@unlink(DATA_DIR . '/cache/releases_vrc.json'); foreach (['vrc', 'd2', 'bot'] as $p) @unlink(DATA_DIR . '/cache/releases_' . $p . '.json');
$c = ca_collect('release', $fetch);
t(count($c) === 1 && $c[0]['ref'] === 'release:vrc:1.0.0' && substr_count($c[0]['msg']['body'], '•') === 3 && !str_contains($c[0]['msg']['body'], '18+') && !str_contains($c[0]['msg']['body'], '🔞') && !str_contains($c[0]['msg']['body'], '***')
  && str_contains($c[0]['msg']['body'], 'Neues Feature') && !str_contains($c[0]['msg']['body'], 'x.test') && str_contains($c[0]['msg']['body'], 'https://site.test/changelog.php'), 'Release: Stichpunkte (max 3, ohne 18+/Links/Markdown), Link auf die eigene Seite');

// ---------- Not-Aus, Wartung, Einrichtung, Aus
$cfgSave = fn(array $in) => ca_save($in + ['room' => $ROOM, 'max' => '2'], user_load($first), $fetch);
t(str_contains(ca_run(null, $fetch), 'aus'), 'ohne Einstellung: aus, nichts abgelegt');
t(throws(fn() => $cfgSave(['room' => $ROOM18, 'kind' => ['release' => '1']]), '/nicht wählbar/') && ca_cfg()['room'] === '', '🔞-Raum wählen → abgelehnt');
t(throws(fn() => $cfgSave(['room' => $R('z'), 'kind' => ['release' => '1']])), 'Raum, den der Server nicht liefert → abgelehnt');
$a0 = $audits('GhostChat-Ankündigungen gespeichert');
$cfgSave(['kind' => ['release' => '1', 'event' => '1', 'poster' => '1', 'status' => '1', 'bogus' => '1']]);
$cf = ca_cfg();
t($cf['room'] === $ROOM && $cf['on'] === ['release' => true, 'event' => true, 'poster' => true, 'status' => true] && $cf['max'] === 2 && $audits('GhostChat-Ankündigungen gespeichert') === $a0 + 1, 'Einstellung gespeichert + Audit');
t($spool() === [] && ca_seen('release') === ['release:vrc:1.0.0'] && setting('chatann_init_release') === '1', 'Einschalten: aktueller Stand = gesehen (keine Flut), nichts gesendet');
$clear();
$run = fn() => ca_run(null, $fetch);
t($run() !== '' && $spool() === [], 'nächster Lauf ohne Neues: nichts');
// neue Version
$ver = '1.0.1'; $notes = "### New in 1.0.1\n- Neu\n"; @unlink(DATA_DIR . '/cache/releases_vrc.json');
$run(); $s = $spool();
t(count($s) === 1 && $s[0]['kind'] === 'release' && $s[0]['room'] === $ROOM && $s[0]['v'] === 1 && preg_match('/^[0-9a-f]{24}$/', $s[0]['id']) && str_contains($s[0]['body'], '1.0.1'), 'neues Release → eine Mitteilung in der Ablage');
@unlink(DATA_DIR . '/cache/releases_vrc.json'); $run();
t(count($spool()) === 1, 'keine Doppelposts (zweiter Lauf)');
$files = glob(CA_SPOOL . '/*.json'); t(preg_match('#/\d{14}-[0-9a-f]{24}\.json$#', $files[0]) === 1 && (fileperms($files[0]) & 0007) === 0, 'Dateiname + Rechte (nichts für Andere)');
$clear();

// ---------- Not-Aus / Wartung
$ver = '1.0.2'; @unlink(DATA_DIR . '/cache/releases_vrc.json');
set_setting('discord_nsfw_off', '1'); $r1 = $run(); set_setting('discord_nsfw_off', '');
t(str_contains($r1, 'Not-Aus') && $spool() === [], 'Not-Aus: nichts abgelegt');
set_setting('maintenance', '1'); $r2 = $run(); set_setting('maintenance', '0');
t(str_contains($r2, 'Wartung') && $spool() === [], 'Wartung: nichts abgelegt');
t(throws(fn() => ca_test(null), '/.+/') === false, 'Test (nicht pausiert) möglich'); $clear(); set_setting('chatann_test_at', '0');
set_setting('discord_nsfw_off', '1'); t(throws(fn() => ca_test(null), '/Not-Aus/'), 'Not-Aus: keine Testmitteilung'); set_setting('discord_nsfw_off', '');
$run(); t(count($spool()) === 1, 'danach geht es weiter (nichts verloren)'); $clear();

// ---------- Zielraum nicht mehr erlaubt
$ver = '1.0.3'; @unlink(DATA_DIR . '/cache/releases_vrc.json');
$db->prepare('INSERT INTO chat18_rooms (rkey, kind, name, room_id, status) VALUES (?, ?, ?, ?, ?)')->execute(['r00000002', 'room', 'y', $ROOM, 'aktiv']);
t(str_contains($run(), 'nicht (mehr) erlaubt') && $spool() === [], 'Zielraum jetzt als 🔞 geführt → nichts gesendet');
$db->prepare('DELETE FROM chat18_rooms WHERE room_id = ?')->execute([$ROOM]);
$writeRooms([], time()); t(str_contains($run(), 'nicht (mehr) erlaubt') && $spool() === [], 'Raum nicht mehr in der Serverliste → nichts gesendet');
$writeRooms([['id' => $ROOM, 'name' => 'Neuigkeiten']]);

// ---------- Events (nur öffentliche SFW), Grenzen je Lauf
$cl = cl_db(); $now = time();
$cl->exec('DELETE FROM club_events'); $cl->exec('DELETE FROM clubs');
$mkclub = function (string $slug, string $name, int $adult, int $listed = 1) use ($cl, $now) {
    $cl->prepare("INSERT INTO clubs (slug, name, owner, created, listed, status) VALUES (?, ?, 'x', ?, ?, 'active')")->execute([$slug, $name, $now, $listed]);
    $id = (int)$cl->lastInsertId(); if ($adult) $cl->prepare('UPDATE clubs SET adult = 1 WHERE id = ?')->execute([$id]); return $id;
};
$mkev = function (int $club, string $title, int $starts, int $members = 0) use ($cl, $now) {
    $cl->prepare("INSERT INTO club_events (club_id, title, starts, ends, place, members_only, created_by, created, status) VALUES (?, ?, ?, ?, 'Welt <X>', ?, 'x', ?, 'active')")->execute([$club, $title, $starts, $starts + 3600, $members, $now]);
    return (int)$cl->lastInsertId();
};
$pub = $mkclub('pub', 'Öffentlich', 0); $adc = $mkclub('adc', 'Erwachsene', 1); $hid = $mkclub('hid', 'Versteckt', 0, 0);
$run(); $clear();   // Baseline der Events (leer); zurückgehaltenes Release 1.0.3 abräumen
$e1 = $mkev($pub, 'Spieleabend', $now + 86400); $e2 = $mkev($adc, 'Heimlich', $now + 86400); $e3 = $mkev($pub, 'Nur Mitglieder', $now + 86400, 1); $e4 = $mkev($hid, 'Unsichtbar', $now + 86400);
$e5 = $mkev($pub, 'Party 18+ Special', $now + 90000); $e6 = $mkev($pub, 'Zwei', $now + 100000); $e7 = $mkev($pub, 'Drei', $now + 110000);
$run(); $s = $spool();
$titles = array_map(fn($x) => $x['body'], $s);
t(count($s) === 2 && str_contains($titles[0], 'Spieleabend') && str_contains($titles[1], 'Zwei') && !str_contains(implode('|', $titles), 'Heimlich') && !str_contains(implode('|', $titles), 'Nur Mitglieder')
  && !str_contains(implode('|', $titles), 'Unsichtbar') && !str_contains(implode('|', $titles), '18+'), 'Events: nur öffentliche SFW-Events, höchstens 2 je Lauf (kein 18+-Club, kein „nur Mitglieder“, kein ungelisteter Club, kein 18+-Titel)');
t(str_contains($s[0]['html'], 'Welt &lt;X&gt;'), 'Event: Ort escapt'); $clear();
$run(); t(count($spool()) === 1 && str_contains($spool()[0]['body'], 'Drei'), 'Rest kommt im nächsten Lauf'); $clear();
$run(); t($spool() === [], 'danach nichts mehr (keine Doppelposts)');

// ---------- Poster
$p = ps_db(); $p->exec('DELETE FROM images'); $p->exec('DELETE FROM slots');
$mkslot = function (string $slug, string $title, string $vis) use ($p, $now) {
    $p->prepare("INSERT INTO slots (slug, title, owner, enabled, visibility, created, updated) VALUES (?, ?, 1, 1, ?, ?, ?)")->execute([$slug, $title, $vis, $now, $now]); return (int)$p->lastInsertId();
};
$mkimg = function (int $slot, string $title) use ($p, $now) {
    $p->prepare("INSERT INTO images (slot_id, file, mime, w, h, size, sha1, title, created) VALUES (?, 'f.png', 'image/png', 1, 1, 1, ?, ?, ?)")->execute([$slot, bin2hex(random_bytes(8)), $title, $now]); return (int)$p->lastInsertId();
};
$sp = $mkslot('oeffentlich', 'Galerie', 'public'); $ss = $mkslot('privat-x', 'Privat', 'users'); $s18 = $mkslot('galerie18', 'NSFW Galerie', 'public');
$run(); $clear();
$i1 = $mkimg($sp, 'Sonnenuntergang'); $i2 = $mkimg($ss, 'Nur Konten'); $i3 = $mkimg($s18, 'x'); $i4 = $mkimg($sp, 'Nackt am See');
$run(); $s = $spool();
t(count($s) === 1 && $s[0]['kind'] === 'poster' && str_contains($s[0]['body'], 'Sonnenuntergang') && str_contains($s[0]['body'], 'https://site.test/p.php/oeffentlich.png'), 'Poster: nur öffentliche, nie 18+-Titel/-Galerie, nie „nur Konten“'); $clear();

// ---------- Status
require_once $root . '/inc/modules/status.php';
st_save(['hist' => [], 'last' => [], 'incidents' => [], 'at' => 0]); $run();
st_save(['hist' => [], 'last' => [], 'at' => $now, 'incidents' => [['id' => 'mail', 'name' => 'GhostMail <b>', 'start' => $now - 60, 'end' => 0, 'msg' => 'Verbindung zu 10.0.0.5:25 abgelehnt']]]);
$run(); $s = $spool();
t(count($s) === 1 && str_contains($s[0]['body'], 'ist gestört') && !str_contains($s[0]['body'] . $s[0]['html'], '10.0.0.5') && str_contains($s[0]['html'], '&lt;b&gt;'), 'Status: Störung ohne interne Fehlertexte, Name escapt'); $clear();
st_save(['hist' => [], 'last' => [], 'at' => $now, 'incidents' => [['id' => 'mail', 'name' => 'GhostMail', 'start' => $now - 60, 'end' => $now - 5, 'msg' => '']]]);
$run(); $s = $spool(); t(count($s) === 1 && str_contains($s[0]['body'], 'läuft wieder'), 'Status: Wiederherstellung (einmal)'); $clear(); $run(); t($spool() === [], 'Status: nicht doppelt');
st_save(['hist' => [], 'last' => [], 'at' => $now, 'incidents' => [['id' => 'alt', 'name' => 'GhostDrop', 'start' => $now - 86400, 'end' => 0, 'msg' => '']]]);
$run(); t($spool() === [], 'Status: alte Störung (> 6 Std.) wird nicht nachträglich gemeldet');

// ---------- Ablage voll / Ordner fehlt → nichts als gesehen markieren
$ver = '1.0.4'; @unlink(DATA_DIR . '/cache/releases_vrc.json');
rename(CA_SPOOL, CA_SPOOL . '.weg'); $run(); rename(CA_SPOOL . '.weg', CA_SPOOL);
t($spool() === [] && !in_array('release:vrc:1.0.4', ca_seen('release'), true), 'Ablage-Ordner fehlt: nichts verloren, später erneut');
$run(); t(count($spool()) === 1, 'danach abgelegt'); $clear();
for ($i = 0; $i < CA_SPOOL_MAX; $i++) file_put_contents(CA_SPOOL . "/20260101000000-" . sprintf('%024x', $i) . '.json', '{}');
t(!ca_spool_put($ROOM, 'release', ['body' => 'x', 'html' => 'x']), 'Ablage voll: nichts nachgelegt'); $clear();

// ---------- Aufgabe
t(isset(TASKS['chatann']) && task_conf('chatann')['on'] && is_string(task_run('chatann')), 'Aufgabe „chatann“ vorhanden und lauffähig');
$ok = true; foreach (['release', 'event', 'poster', 'status'] as $k) $ok = $ok && ca_collect($k, fn() => throw new RuntimeException('Netz')) !== null && is_array(ca_collect($k, fn() => throw new RuntimeException('Netz'))) ; t($ok, 'Quelle wirft nie nach außen');
set_setting('matrix_host', ''); t(str_contains(ca_run(), 'nicht eingerichtet'), 'GhostChat nicht eingerichtet: nichts'); set_setting('matrix_host', 'matrix.site.test');

// ---------- Zentrale-Karte: Rechte + CSRF
$post = ['gc_op' => 'ann_save', 'gc_confirm' => 'yes', 'room' => $ROOM, 'max' => '3', 'kind' => ['release' => '1']];
$_SERVER['REQUEST_METHOD'] = 'POST';
$b = $audits('GhostChat-Ankündigungen abgelehnt');
$before = ca_cfg();
$u = user_load($ADM);
t(throws(fn() => gc_ann_post($u, $post)) && ca_cfg() === $before && $audits('GhostChat-Ankündigungen abgelehnt') === $b + 1, 'ohne Zugang/frische Bestätigung/2FA: abgelehnt, nichts geändert, Audit');
t(throws(fn() => gc_ann_post($u, ['gc_confirm' => '', 'gc_op' => 'ann_save'] + $post)) && throws(fn() => gc_ann_post($u, ['gc_op' => 'ann_x'] + $post)) && throws(fn() => gc_ann_post([], $post)), 'ohne Bestätigung / unbekannte Aktion / ohne Konto: abgelehnt');
$_SERVER['REQUEST_METHOD'] = 'GET'; t(throws(fn() => gc_ann_post($u, $post)) && ca_cfg() === $before, 'GET statt POST: abgelehnt');
$_SERVER['REQUEST_METHOD'] = 'POST'; t(throws(fn() => gc_ann_post(['preview' => 2] + $u, $post)), '„Ansicht als Rolle“: abgelehnt');
t(isset(GC_AREAS['ann']), 'Bereich „Ankündigungen“ im GhostChat-Reiter');
gc_writable(true); $html = gc_ann_card();
t(str_contains($html, 'name="action" value="ghostchat_ann"') && substr_count($html, 'name="csrf') + substr_count($html, 'csrf') >= 2 && !str_contains($html, '<script') && !str_contains($html, 'onclick') && str_contains($html, 'class="panel sz-'), 'Karte: Formular mit CSRF, Raster, keine Skripte');
gc_writable(false); $html = gc_ann_card(); t(!str_contains($html, '<form'), 'ohne frische Bestätigung: keine Formulare');
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, "case 'ghostchat_ann':") && str_contains($adm, 'gc_ann_post($me, $_POST)'), 'admin.php: Aktion eingehängt (guard_post schützt Herkunft/CSRF vorher)');
// Ablage-Datei gegen das Gegenstück prüfen
$ok = ca_spool_put($ROOM, 'test', ca_message('📣', 'T', [], 'https://site.test/'));
$f = glob(CA_SPOOL . '/*.json')[0] ?? ''; $d = json_decode((string)@file_get_contents($f), true);
t($ok && is_array($d) && array_keys($d) === ['v', 'id', 'room', 'kind', 'body', 'html', 'at'], 'Ablage-Format = Schema des Servers (feste Schlüssel)');

function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
rmrf($tmp);
echo "\n$n Prüfungen, $fails fehlgeschlagen\n";
exit($fails ? 1 : 0);
