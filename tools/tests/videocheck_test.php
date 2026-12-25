<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🎥 Video-Hilfe zur 18+-Prüfung per Ausweis-Upload (inc/modules/videocheck.php, idcheck.php, alter18.php, inc/admin/idcheck_tab.php).
 * Aufgabe zufällig/kurz gültig/einmalig/an Konto gebunden, Einwilligung Pflicht, Einzelbilder geprüft + neu kodiert, verschlüsselt wie die Kopie,
 * Auswertung über eine ATTRAPPE des Dienstes (Funktion) und einmal über einen echten Unix-Socket (kleiner Python-Attrappen-Server), nur bekannte
 * Ergebnis-Felder (nie ein Datum), Ampel/Klartext in der Zentrale nur für die Besitzerin mit Step-up, Einzelbilder per Einmal-Link, Löschen
 * mit der Kopie (Entscheidung, Ablehnung, Zurückziehen, 7 Tage, Kontolöschung), Datenexport, Dienst fehlt → kein Video-Angebot.
 * Nur Attrappen: Wegwerf-Ordner, erzeugte Bilder ohne Gesichter – keine echten Konten, Ausweise oder Gesichter.
 *   php tools/tests/videocheck_test.php             (SQLite)
 *   php tools/ci/my.php tools/tests/videocheck_test.php   (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VC_SOCK', $tmp . '/vc.sock');
define('VC_APACHE_CONF', $tmp . '/apache-security.conf');
$_SERVER['REMOTE_ADDR'] = '203.0.113.81';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/core/tasks.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/admin/nexus_tabs.php';
require_once __DIR__ . '/../../inc/admin/idcheck_tab.php';
require_once __DIR__ . '/../../inc/admin/nav.php';
require_once __DIR__ . '/../../inc/modules/me.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = '', int $http = 0): bool {
    try { $f(); } catch (Throwable $e) { return ($rx === '' || (bool)preg_match($rx, $e->getMessage())) && (!$http || ($e instanceof IdcError && $e->http === $http)); }
    return false;
}
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema(); fg_schema(); idc_schema(); vc_schema();
set_setting('discord_nsfw_off', ''); set_setting('vc_off', '0');
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false, 'approvers' => ['state' => 'aus', 'count' => 0, 'fps' => [], 'error' => '']]));
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$events = fn(string $a) => (int)$one('SELECT COUNT(*) FROM event_log WHERE action = ? AND nsfw = 1', [$a]);
$row = fn(string $rid) => idc_row($rid);
$vrow = fn(string $rid) => ($r = idc_row($rid)) ? vc_for_request((int)$r['id']) : null;
$vrowById = function (int $id) use ($db) { $s = $db->prepare('SELECT * FROM idcheck_video WHERE id = ?'); $s->execute([$id]); return $s->fetch(PDO::FETCH_ASSOC) ?: null; };

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('vcown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $O]);
$A2 = auth_create('vcadm' . $sfx, $PW, 1, 'Zweit-Admin');
foreach ([$O, $A2] as $id) totp_enable($id, $SECRET);
$uO = user_load($O); $uA2 = user_load($A2);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . $uO['username'] . "\n");
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-4444-5555-6666-' . substr(str_repeat($c, 12) . $sfx, 0, 12);
$mk = function (string $name, ?string $v) use ($PW) { $id = auth_create($name, $PW, 2); if ($v) vrc_save_account($id, ['id' => $v, 'displayName' => ucfirst($name)], ['auth' => 'testcookie']); return user_load($id); };
$M = $mk('vcmia' . $sfx, $vid('a')); $M2 = $mk('vcmib' . $sfx, $vid('b')); $M3 = $mk('vcmic' . $sfx, $vid('c')); $M4 = $mk('vcmid' . $sfx, $vid('d')); $M5 = $mk('vcmie' . $sfx, $vid('e'));
$ok = ['consent' => '1', 'own' => '1', 'canvas' => '1'];
$stepup = function (int $uid) { test_2fa_session((int)($uid)); };
$nostep = function () { test_2fa_off(); };
$rl = function () use ($db) { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); $db->exec('DELETE FROM idcheck_vctask'); };   // Minuten-Bremse + 24-h-Zählung der Aufgaben leeren (nur Test)

// ---------- Testbilder (GD, ohne Gesichter) ----------
$img = function (int $w = 1200, int $h = 760, string $kind = 'jpg', string $text = 'MUSTERFRAU 12.08.1990'): string {
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 40, 90, 160));
    imagefilledrectangle($im, 20, 20, (int)($w / 3), (int)($h / 2), imagecolorallocate($im, 220, 200, 170)); imagestring($im, 5, (int)($w / 2), 40, $text, imagecolorallocate($im, 255, 255, 255));
    ob_start(); $kind === 'png' ? imagepng($im) : imagejpeg($im, null, 85); $b = (string)ob_get_clean(); imagedestroy($im);
    return $b;
};
$frames = function (int $n = 15, int $step = 350, int $w = 640, int $h = 480, string $kind = 'jpg') use ($img): array {
    $o = []; for ($i = 0; $i < $n; $i++) $o[] = ['t' => 100 + $i * $step, 'd' => base64_encode($img($w, $h, $kind, 'FRAME ' . $i))];
    return $o;
};
// Klartext-JPEG erkennen ohne Zufallstreffer im Chiffretext: Datei beginnt mit SOI oder enthält den vollständigen JFIF-Kopf (11 Byte)
$jpegSig = fn(string $b): bool => strncmp($b, "\xFF\xD8\xFF", 3) === 0 || strpos($b, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00") !== false;
$scan = function () use ($tmp, $jpegSig): array {   // Dateien mit Bild-Kopfdaten im Wegwerf-Ordner (außer SQLite)
    $hits = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || preg_match('/\.sqlite(-wal|-shm|-journal)?$/', $f->getFilename()) || str_starts_with($f->getFilename(), 'sess_')) continue;
        $b = (string)file_get_contents($f->getPathname());
        if ($jpegSig($b)) $hits[] = $f->getPathname();
    }
    return $hits;
};

// ---------- Dienst fehlt → kein Video-Angebot ----------
unset($GLOBALS['__vc_transport']);
t(!vc_available(), 'ohne Dienst (kein Socket): Video-Hilfe nicht verfügbar');
$rl();
t(throws(fn() => vc_task_new($M), '/Ausweis-Prüfung gerade nicht verfügbar/', 503), 'ohne Dienst: keine Aufgabe (Ausweis-Weg geschlossen)');
t(throws(fn() => idc_submit($M, $ok + ['vc' => '1', 'vc_consent' => '1', 'vc_task' => str_repeat('a', 32), 'vc_frames' => json_encode($frames())], $img()), '/gerade nicht verfügbar/', 503) && !idc_open_for((int)$M['id']), 'ohne Dienst: kein Upload (Video ist Pflicht → Weg geschlossen)');
$a18 = (string)file_get_contents(__DIR__ . '/../../alter18.php');
t(strpos($a18, "elseif (\$closed !== '') \$mode = 'closed';") !== false && strpos($a18, '$video = $vcOn || $preview;') !== false && preg_match('/if \(\$vcOn \|\| \$preview\) header\(\'Permissions-Policy: camera=\(self\)/', $a18) === 1,
    'alter18.php: ohne Dienst kein Formular (Weg geschlossen); Kamera-Erlaubnis nur mit Dienst oder in der Vorschau der Besitzerin');
$calls = []; $reply = null;
$GLOBALS['__vc_transport'] = function (string $p) use (&$calls, &$reply) { $calls[] = $p; if ($reply instanceof Throwable) throw $reply; return is_callable($reply) ? $reply($p) : (string)$reply; };
t(vc_available(), 'mit Dienst (Attrappe): verfügbar');
set_setting('vc_off', '1'); t(!vc_available(), 'abgeschaltet (ghostnode videocheck aus) → nicht verfügbar'); set_setting('vc_off', '0');
file_put_contents(VC_APACHE_CONF, "Header always set Permissions-Policy \"camera=(), microphone=()\"\n");
t(!vc_available() && strpos(vc_unavailable_reason(), 'Apache') !== false, 'Apache sperrt die Kamera noch (alte Einstellung) → kein Video-Angebot, Grund genannt');
file_put_contents(VC_APACHE_CONF, "<If \"%{REQUEST_URI} == '/alter18.php'\">\nHeader always set Permissions-Policy \"camera=(self)\"\n</If>\n<Else>\nHeader always set Permissions-Policy \"camera=()\"\n</Else>\n");
t(vc_available(), 'Apache erlaubt die Kamera für alter18.php → verfügbar');

// ---------- Aufgabe ----------
$rl();
$seen = [];
$wins = [];
for ($i = 0; $i < 6; $i++) { $tk = vc_task_new($M); $seen[implode(',', $tk['moves'])] = 1; $wins[json_encode($tk['win'])] = 1; $rl(); }
t(count($tk['moves']) === 3 && count(array_unique($tk['moves'])) === 3 && !array_diff($tk['moves'], array_keys(VC_MOVES)) && preg_match('/^[0-9a-f]{32}$/', $tk['id']) && $tk['ttl'] === VC_TASK_TTL, 'Aufgabe: 3 verschiedene aus links/rechts/oben/unten, Kennung, Gültigkeit');
$wok = count($tk['win']) === 3 && $tk['win'][0][0] >= 1000;
for ($i = 0; $i < 3; $i++) $wok = $wok && $tk['win'][$i][1] - $tk['win'][$i][0] === 1200 && ($i === 0 || $tk['win'][$i][0] - $tk['win'][$i - 1][1] >= 400);
t($wok && $tk['win'][2][1] + 800 <= 9500, 'Einsatzfenster vom Server: nach der Grundhaltung, je 1,2 s, mit Abstand, Aufnahme ≤ 9,5 s');
t(count($seen) >= 2 && count($wins) >= 2, 'Aufgabe und Fenster zufällig (mehrere verschiedene in 6 Versuchen)');
// höchstens 3 Aufgaben je Konto in 24 Stunden – dauerhaft gezählt (Datenbank, nicht Sitzung)
$rl(); for ($i = 0; $i < 3; $i++) { $tk3 = vc_task_new($M5); foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); }
$_SESSION = []; current_user(true);
t(throws(fn() => vc_task_new($M5), '/Höchstens 3 Video-Aufgaben/', 429) && (int)$one('SELECT COUNT(*) FROM idcheck_vctask WHERE user_id = ?', [(int)$M5['id']]) === 3 && $tk3['left'] === 0,
    'vierte Aufgabe in 24 Stunden → abgelehnt (gezählt in der Datenbank, auch mit neuer Sitzung)');
// Rennen: ein zweiter Prozess hat schon eingetragen – erst eintragen, dann zählen; zu viele → eigene Zeile wieder weg
$db->prepare('INSERT INTO idcheck_vctask (user_id, created) VALUES (?, ?)')->execute([(int)$M5['id'], time()]);
foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f);
t(throws(fn() => vc_task_new($M5), '/Höchstens 3/', 429) && (int)$one('SELECT COUNT(*) FROM idcheck_vctask WHERE user_id = ?', [(int)$M5['id']]) === 4, 'gleichzeitig geholt: abgelehnte Aufgabe nimmt ihre eigene Zeile wieder heraus');
$db->prepare('UPDATE idcheck_vctask SET created = ? WHERE user_id = ?')->execute([time() - 86401, (int)$M5['id']]);
foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f);
t(!throws(fn() => vc_task_new($M5)), 'nach 24 Stunden wieder möglich');
vc_task(); t((int)$one('SELECT COUNT(*) FROM idcheck_vctask WHERE user_id = ? AND created < ?', [(int)$M5['id'], time() - 86400]) === 0, 'alte Zählungen (> 24 h) werden gelöscht');
$rl();
t(!isset($_SESSION['vc_task']['moves']) || strpos(json_encode($_SESSION['vc_task']), $tk['id']) === false, 'Sitzung kennt nur den Hash der Kennung');
t(throws(fn() => vc_task_take($M2, $tk['id']), '/ungültig/') && !isset($_SESSION['vc_task']), 'anderes Konto kann die Aufgabe nicht einlösen (und sie ist danach verbraucht)');
$rl(); $tk = vc_task_new($M);
t(vc_task_take($M, $tk['id']) === ['moves' => $tk['moves'], 'win' => $tk['win']] && throws(fn() => vc_task_take($M, $tk['id']), '/ungültig/'), 'Aufgabe gilt genau einmal');
$rl(); $tk = vc_task_new($M); $_SESSION['vc_task']['until'] = time() - 1;
t(throws(fn() => vc_task_take($M, $tk['id']), '/abgelaufen/'), 'abgelaufene Aufgabe → abgelehnt');
$rl(); vc_task_new($M);
t(throws(fn() => vc_task_take($M, str_repeat('a', 32)), '/ungültig/'), 'falsche Kennung → abgelehnt');
set_setting('discord_nsfw_off', '1'); $rl();
t(throws(fn() => vc_task_new($M), '/Not-Aus/', 403), 'Panik → keine Aufgabe');
set_setting('discord_nsfw_off', '');
t(throws(fn() => vc_task_new(null), '/anmelden/', 403), 'ohne Anmeldung → keine Aufgabe');
$rl(); $hit = false; for ($i = 0; $i < 12 && !$hit; $i++) $hit = throws(fn() => vc_task_new($M3), '/Zu viele/', 429);
t($hit, 'Bremse für Aufgaben');

// ---------- Einzelbilder prüfen ----------
$withVc = function (array $u, array $fr, array $over = []) use ($ok, $rl): array { $rl(); $tk = vc_task_new($u); return array_replace($ok + ['vc' => '1', 'vc_consent' => '1', 'vc_task' => $tk['id'], 'vc_frames' => json_encode($fr)], $over) + ['_moves' => $tk['moves']]; };
$cases = [
    ['ohne Einwilligung', fn() => $withVc($M, $frames(), ['vc_consent' => '']), '/einwilligen/'],
    ['zu wenige Bilder', fn() => $withVc($M, $frames(VC_FRAMES_MIN - 1)), '/' . VC_FRAMES_MIN . ' bis ' . VC_FRAMES_MAX . '/'],
    ['zu viele Bilder', fn() => $withVc($M, $frames(VC_FRAMES_MAX + 1, 300)), '/' . VC_FRAMES_MIN . ' bis ' . VC_FRAMES_MAX . '/'],
    ['PNG statt JPEG', fn() => $withVc($M, $frames(12, 350, 640, 480, 'png')), '/JPEG/'],
    ['zu groß (800 px)', fn() => $withVc($M, $frames(12, 350, 800, 600)), '/ungültige Größe/'],
    ['kaputtes Base64', fn() => $withVc($M, array_replace($frames(12), [3 => ['t' => 1150, 'd' => '!!!']])), '/beschädigt/'],
    ['Zeit nicht steigend', fn() => $withVc($M, array_replace($frames(12), [3 => ['t' => 100, 'd' => $frames(1)[0]['d']]])), '/Zeitstempel/'],
    ['zu kurz (1 s)', fn() => $withVc($M, $frames(12, 90)), '/Sekunden dauern/'],
    ['ohne Aufgabe', fn() => ['vc_task' => ''] + $withVc($M, $frames()), '/Video ist Pflicht/'],
    ['erfundene Aufgabe', fn() => ['vc_task' => str_repeat('b', 32)] + $withVc($M, $frames()), '/ungültig/'],
    ['ohne Einzelbilder', fn() => ['vc_frames' => ''] + $withVc($M, $frames()), '/Video ist Pflicht/'],
    ['ganz ohne Video', fn() => $ok, '/Video ist Pflicht/'],
];
foreach ($cases as [$what, $mkIn, $rx]) {
    $in = $mkIn(); unset($in['_moves']); $rl();
    $msg = '';
    try { idc_submit($M, $in, $img()); } catch (Throwable $e) { $msg = $e->getMessage(); }
    t((bool)preg_match($rx, $msg) && !idc_open_for((int)$M['id']), 'Video ' . $what . ' → abgelehnt, nichts gespeichert' . (preg_match($rx, $msg) ? '' : ' [' . $msg . ']'));
}
t(!glob(DATA_DIR . '/idcheck/*.bin') && (int)$one('SELECT COUNT(*) FROM idcheck_video') === 0, 'nach allen Fehlversuchen: keine Datei, kein Eintrag');
$jp = $frames(1)[0]['d']; $exif = "\xFF\xD8\xFF\xE1" . pack('n', 40) . "Exif\0\0SECRET-VC-EXIF-MARKER-XXXXXXXXXX" . substr(base64_decode($jp), 2);
t(strpos(vc_process_frame($exif), 'SECRET-VC-EXIF-MARKER') === false, 'Einzelbild neu kodiert (EXIF weg)');

// ---------- Anfrage mit Video speichern ----------
$rl(); vc_task_new($M); vc_task_new($M); $tk1 = vc_task_new($M); $moves = $tk1['moves'];   // dreimal gewürfelt
$in = $ok + ['vc' => '1', 'vc_consent' => '1', 'vc_task' => $tk1['id'], 'vc_frames' => json_encode($frames())];
foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f);
$r1 = idc_submit($M, $in, $img(), '203.0.113.81');
$R1 = $row($r1['rid']); $V1 = $vrow($r1['rid']);
$vpath = DATA_DIR . '/idcheck/' . $V1['file'];
t($r1['video'] === true && $V1 && $V1['status'] === 'stored' && (int)$V1['nframes'] === 15 && vc_task_of($V1) === ['moves' => $moves, 'win' => $tk1['win']] && (int)$V1['user_id'] === (int)$M['id'], 'Anfrage mit Video: 15 Bilder, Aufgabe + Fenster, Stand „wartet“');
t((int)$V1['fetches'] === 3, 'Zahl der geholten Aufgaben (24 h) an der Video-Zeile gespeichert (3)');
t(preg_match('/^v[0-9a-f]{40}\.bin$/', $V1['file']) === 1 && is_file($vpath) && (fileperms($vpath) & 0777) === 0600, 'Video-Datei: Zufallsname v…bin, 0600');
$blob = (string)file_get_contents($vpath);
t(strncmp($blob, VC_FILE_MAGIC, 6) === 0 && !$jpegSig($blob) && $jpegSig($frames(1)[0]['d'] ? base64_decode($frames(1)[0]['d']) : ''), 'Video-Datei verschlüsselt (kein JPEG; die Erkennung findet echte JPEGs)');
t($scan() === [], 'kein Klartext-Bild im Daten-/Temp-Ordner');
t(strpos($V1['wkey'], 'gcm:') === 0 && $V1['wkey'] !== $R1['wkey'], 'eigener Schlüssel, nur verschlüsselt in der Datenbank');
$fr = vc_frames($V1);
t(is_array($fr) && count($fr) === 15 && $fr[0][0] === 100 && strncmp($fr[0][1], "\xFF\xD8\xFF", 3) === 0, 'mit dem Schlüssel entschlüsselbar → 15 JPEGs mit Zeit');
t(vc_frames(['req_id' => (int)$V1['req_id'] + 1] + $V1) === null && vc_frames(['user_id' => (int)$M2['id']] + $V1) === null, 'falsche Zuordnung → nicht entschlüsselbar (GCM)');
t(throws(fn() => idc_submit($M2, ['vc_task' => $in['vc_task']] + $in, $img()), '/ungültig/'), 'dieselbe Aufgabe ein zweites Mal (anderes Konto) → abgelehnt');
t(strpos($r1['msg'], 'Video-Hilfe') !== false && $events('Ausweis-Prüfung: Anfrage gestellt') === 1, 'Rückmeldung + Protokoll nennen die Video-Hilfe');
// Kopie ohne Video: seit 2026-12-13 abgelehnt (Pflicht)
$rl(); t(throws(fn() => idc_submit($M4, $ok, $img(), '203.0.113.84'), '/Video ist Pflicht/') && !idc_open_for((int)$M4['id']), 'ohne Video: abgelehnt (Pflicht), nichts gespeichert');
// alte Anfrage aus der Zeit vor der Pflicht (ohne Video-Eintrag) – nachgestellt: mit Video anlegen, Video-Eintrag entfernen
$in0 = $withVc($M4, $frames(12)); unset($in0['_moves']); $r0 = idc_submit($M4, $in0, $img(), '203.0.113.84');
$v0 = $vrow($r0['rid']); @unlink(DATA_DIR . '/idcheck/' . $v0['file']); $db->prepare('DELETE FROM idcheck_video WHERE id = ?')->execute([(int)$v0['id']]);
t(!empty($r0['video']) && $vrow($r0['rid']) === null, 'alte Anfrage ohne Video-Eintrag nachgestellt');
// Orphan-Suche der Ausweis-Prüfung lässt Video-Dateien offener Anfragen in Ruhe
touch($vpath, time() - 7200); idc_task();
t(is_file($vpath) && $vrow($r1['rid'])['file'] === $V1['file'], 'Aufgabe „idcheck“: Video-Datei einer offenen Anfrage bleibt');

// ---------- Auswertung über die Attrappe ----------
$good = ['ok' => true, 'v' => 1, 'frames' => 15, 'one_face' => 15, 'all_one_face' => true, 'multi_face' => 0, 'timing_ok' => true, 'task' => $moves, 'task_ok' => true, 'win_ok' => true, 'seen' => $moves,
    'mirrored' => false, 'base_ok' => true, 'same_person' => true, 'same_min' => 0.71, 'id_face' => true, 'match' => ['cos' => 0.552, 'pct' => 92, 'ampel' => 'gruen'], 'best' => 4,
    'age' => ['years' => 23, 'adult' => true, 'src' => 'mrz', 'conflict' => false, 'doc_expired' => false, 'birth' => '2003-05-01'], 'live_hint' => true, 'ms' => 1234,
    'birthdate' => '01.05.2003', 'dob' => '2003-05-01', 'ocr_text' => 'MUSTERFRAU 01.05.2003', 'embedding' => [0.1, 0.2]];
$db->prepare("UPDATE idcheck_video SET status = 'stored', tries = 0, err = '' WHERE id = ?")->execute([(int)$V1['id']]);   // (die Aufgabe oben lief ohne Antwort)
$reply = new IdcError('dienst', 503); $calls = [];
$V = vc_analyse($row($r1['rid']));
t($V['status'] === 'stored' && (int)$V['tries'] === 1 && $V['err'] === 'dienst' && count($calls) === 1, 'Dienst antwortet nicht → bleibt „wartet“ (Versuch 1)' . ' ' . json_encode([$V['status'], $V['tries'], $V['err'], count($calls)]));
$reply = json_encode($good); $calls = [];
$V = vc_analyse($row($r1['rid']));
$p = $calls[0] ?? '';
$hl = strpos($p, "\n"); $meta = json_decode(substr($p, 6, $hl - 6), true);
t(strncmp($p, 'GNVC1 ', 6) === 0 && $meta['task'] === $moves && $meta['win'] === $tk1['win'] && count($meta['frames']) === 15 && $meta['frames'][0][0] === 100 && strlen($p) === $hl + 1 + $meta['id'] + array_sum(array_map(fn($f) => $f[1], $meta['frames'])), 'Anfrage an den Dienst: Kopf (Aufgabe, Fenster, Längen) + Ausweis + Einzelbilder');
t(strncmp(substr($p, $hl + 1, 3), "\xFF\xD8\xFF", 3) === 0, 'Ausweis-Bild nur im Speicher entschlüsselt mitgeschickt');
$res = vc_result($V);
t($V['status'] === 'done' && $res['match']['pct'] === 92 && $res['age']['years'] === 23 && $res['live_hint'] === true && $res['win_ok'] === true, 'Ergebnis gespeichert (Ampel, Alter, Aufgabe + Fenster)');
$raw = (string)$V['result']; $rk = substr($vpath, 0, -4) . '.rk';
t(strncmp($raw, 'vr1:', 4) === 0 && strpos($raw, '"pct"') === false && strpos($raw, '"gruen"') === false && is_file($rk) && (fileperms($rk) & 0777) === 0600 && filesize($rk) === 32,
    'Ergebnis nur verschlüsselt in der Datenbank; Schlüssel als Datei neben den Bildern (0600, nie im Backup)');
$keepRk = file_get_contents($rk); unlink($rk);
t(vc_result($V) === null, 'ohne Schlüsseldatei (z. B. aus einem Datenbank-Backup) → Ergebnis unlesbar');
file_put_contents($rk, $keepRk); chmod($rk, 0600);
t(is_array($res) && preg_match('/(?<!\d)2003|birth|dob|musterfrau|embedding|ocr/i', (string)json_encode($res)) === 0,   // im entschlüsselten Ergebnis suchen: im Chiffretext stünden kurze Wörter ab und zu zufällig
    'gespeichert nur bekannte Felder – kein Geburtsdatum, kein OCR-Text, keine Gesichtsmerkmale');
$bad = vc_clean_result(['match' => ['cos' => 5, 'pct' => 900, 'ampel' => 'lila'], 'age' => ['years' => 999, 'adult' => 'ja', 'src' => 'x'], 'seen' => ['left', 'fly', 'up'], 'task_ok' => 'yes']);
t($bad['match'] === null && $bad['age']['years'] === null && $bad['age']['adult'] === null && $bad['age']['src'] === 'none' && $bad['seen'] === ['left', 'up'] && $bad['task_ok'] === null, 'unbekannte/ungültige Werte des Dienstes werden verworfen');
$sum = vc_summary($res);
t($sum['short'] === 'Gesicht passt (92 %), Aufgabe erfüllt (Hinweis), Geburtsdatum ergibt 23 Jahre', 'Klartext: „Gesicht passt (92 %), Aufgabe erfüllt (Hinweis), Geburtsdatum ergibt 23 Jahre“');
$mrzRow = array_values(array_filter($sum['rows'], fn($x) => strpos($x[1], 'Geburtsdatum') !== false))[0];
t($mrzRow[2] === 'neutral' && strpos($mrzRow[1], 'Lesefehler unwahrscheinlich, Echtheit nicht geprüft') !== false, 'MRZ: nie grün, „Lesefehler unwahrscheinlich – Echtheit nicht geprüft“');
t(strpos(json_encode(vc_summary($res)['rows'], JSON_UNESCAPED_UNICODE), 'lebendig') === false, 'nirgends „lebendig“ – nur „Aufgabe erfüllt (Hinweis)“');
$s2 = vc_summary(vc_clean_result(['frames' => 15, 'one_face' => 15, 'task_ok' => false, 'mirrored' => true, 'all_one_face' => true, 'same_person' => true, 'timing_ok' => true, 'match' => ['cos' => 0.2, 'pct' => 33, 'ampel' => 'rot'], 'age' => ['years' => null, 'src' => 'none'], 'live_hint' => false]));
t(strpos($s2['short'], 'passt nicht') !== false && strpos($s2['short'], 'Aufgabe nicht erfüllt (Hinweis)') !== false && strpos($s2['short'], 'Geburtsdatum unsicher') !== false && strpos(implode(' ', array_column($s2['rows'], 1)), 'spiegelverkehrt') !== false && strpos(implode(' ', array_column($s2['rows'], 1)), 'unsicher – bitte selbst lesen') !== false, 'Klartext bei schlechtem Ergebnis: passt nicht / Aufgabe nicht erfüllt / Datum unsicher');
$s4 = vc_summary(vc_clean_result(['task_ok' => false, 'win_ok' => false, 'one_face' => 15, 'live_hint' => false]));
t(strpos(implode(' ', array_column($s4['rows'], 1)), 'nicht in den vorgegebenen Zeitfenstern') !== false, 'Bewegungen außerhalb der Fenster → genannt');
$s3 = vc_summary(vc_clean_result(['age' => ['years' => 16, 'adult' => false, 'src' => 'label', 'doc_expired' => true], 'match' => null, 'one_face' => 0]));
t(strpos(implode(' ', array_column($s3['rows'], 1)), 'ergibt 16 Jahre') !== false && in_array('rot', array_column($s3['rows'], 2), true) && strpos(implode(' ', array_column($s3['rows'], 1)), 'abgelaufen') !== false, 'unter 18 / abgelaufen → rot markiert');
t($events('Ausweis-Prüfung: Video-Hilfe ausgewertet') === 1, 'Auswertung im (18+-markierten) Protokoll – ohne Alter');
$ev = (string)$one("SELECT detail FROM event_log WHERE action = 'Ausweis-Prüfung: Video-Hilfe ausgewertet'");
t($ev === 'ausgewertet', 'Protokoll: nur „ausgewertet“ – keine Ampel, kein Alter');
$calls = [];
t(vc_analyse($row($r1['rid']))['status'] === 'done' && $calls === [], 'fertige Auswertung wird nicht wiederholt');
// G4: Klartext-Ergebnisse aus der Zeit vor der Verschlüsselung werden bei der Umstellung geleert
$db->prepare("INSERT INTO idcheck_video (req_id, user_id, created, task, file, status, result, tries) VALUES (?, ?, ?, '', '', 'done', ?, 2)")->execute([888888, (int)$M5['id'], time(), '{"match":{"pct":92}}']);
$n4 = vc_migrate_v2($db);
$old4 = $db->query("SELECT status, result, tries FROM idcheck_video WHERE req_id = 888888")->fetch(PDO::FETCH_ASSOC);
t($n4 === 1 && $old4['result'] === '' && $old4['status'] === 'stored' && (int)$old4['tries'] === 0 && vc_result($vrow($r1['rid'])) !== null, 'Umstellung v2: Ergebnisse ohne „vr1:“ geleert, verschlüsselte bleiben');
$db->exec('DELETE FROM idcheck_video WHERE req_id = 888888');
// Fehler-Antwort des Dienstes
$rl(); $in2 = $withVc($M2, $frames(12)); unset($in2['_moves']); $r2 = idc_submit($M2, $in2, $img(), '203.0.113.82');
$reply = json_encode(['ok' => false, 'err' => 'modell']); $V2 = vc_analyse($row($r2['rid']));
t($V2['status'] === 'error' && $V2['err'] === 'modell' && $V2['result'] === '', 'Dienst meldet Fehler → „Fehler“ mit Kurz-Code, kein Ergebnis');
$reply = 'kein json'; $db->prepare("UPDATE idcheck_video SET status = 'stored' WHERE id = ?")->execute([(int)$V2['id']]);
t(vc_analyse($row($r2['rid']))['err'] === 'antwort', 'unlesbare Antwort → Fehler „antwort“');
$reply = new IdcError('dienst', 503); $db->prepare("UPDATE idcheck_video SET status = 'stored', tries = 2 WHERE id = ?")->execute([(int)$V2['id']]);
t(vc_analyse($row($r2['rid']))['status'] === 'error', 'nach ' . VC_TRIES . ' Versuchen: Fehler (keine Endlosschleife)');
// Aufgabe „idcheck“ wertet Wartende aus
$rl(); $in3 = $withVc($M3, $frames(12)); unset($in3['_moves']); $r3 = idc_submit($M3, $in3, $img(), '203.0.113.83');
$reply = json_encode($good); $calls = [];
// Not-Aus aus einem ANDEREN Prozess: direkt in der Datenbank (der setting()-Zwischenspeicher dieses Prozesses weiß davon nichts)
$panicSql = fn(string $v) => site_db()->prepare('UPDATE settings SET value = ? WHERE key = ?')->execute([$v, 'discord_nsfw_off']);
$tries0 = (int)$vrow($r3['rid'])['tries'];
$panicSql('1');
t(setting('discord_nsfw_off', '') === '' && vc_analyse($row($r3['rid']))['status'] === 'stored' && $calls === [], 'Not-Aus (nur in der Datenbank): keine Auswertung, bleibt „wartet“');
$panicSql('');
$reply = function ($p) use ($good, $panicSql) { $panicSql('1'); return json_encode($good); };   // Not-Aus kommt WÄHREND der Auswertung (anderer Prozess)
$Vp = vc_analyse($row($r3['rid']));
t($Vp['status'] === 'stored' && $Vp['result'] === '' && !is_file(DATA_DIR . '/idcheck/' . substr($Vp['file'], 0, -4) . '.rk'), 'Not-Aus während der Auswertung → Ergebnis verworfen, keine Schlüsseldatei, zurück auf „wartet“');
t((int)$Vp['tries'] === $tries0, 'Panik-Abbrüche zählen nicht als Versuch (tries ' . $tries0 . ' → ' . (int)$Vp['tries'] . ')');
$panicSql(''); task_run('idcheck');
$panicSql('1'); $calls = []; task_run('idcheck');
t($calls === [] && $vrow($r3['rid'])['status'] === 'stored', 'Aufgabe „idcheck“ wertet bei Not-Aus (nur in der Datenbank) nicht aus');
$panicSql(''); $reply = json_encode($good); $calls = [];
task_run('idcheck');
t($vrow($r3['rid'])['status'] === 'done' && count($calls) === 1, 'Aufgabe „idcheck“ wertet wartende Videos aus');

// ---------- echter Unix-Socket (Attrappen-Server in Python) ----------
$py = trim((string)shell_exec('command -v python3 2>/dev/null'));
if ($py !== '') {
    $srv = $tmp . '/fake_vc.py';
    file_put_contents($srv, "import socket, sys, os, json\np = sys.argv[1]\ns = socket.socket(socket.AF_UNIX); s.bind(p); s.listen(2)\n"
        . "for _ in range(2):\n    c, _a = s.accept(); buf = b''\n    while True:\n        d = c.recv(65536)\n        if not d: break\n        buf += d\n"
        . "    head = buf.split(b'\\n', 1)[0].decode()\n    meta = json.loads(head[6:])\n"
        . "    r = {'ok': True, 'v': 1, 'ocr': True} if meta.get('ping') else {'ok': True, 'v': 1, 'frames': len(meta['frames']), 'one_face': 0, 'got': len(buf), 'task': meta['task'], 'age': {'years': None, 'src': 'none'}}\n"
        . "    c.sendall((json.dumps(r) + '\\n').encode()); c.close()\n");
    $proc = proc_open([$py, '-I', $srv, VC_SOCK], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $tmp . '/fake.err', 'w']], $pipes);
    for ($i = 0; $i < 50 && @filetype(VC_SOCK) !== 'socket'; $i++) usleep(100000);
    $keep = $GLOBALS['__vc_transport']; unset($GLOBALS['__vc_transport']);
    t(vc_available(), 'Unix-Socket vorhanden → verfügbar');
    $pg = vc_ping(true);
    t($pg['ok'] && $pg['ocr'], 'Selbsttest über den Socket (ping)');
    $rl(); $in5 = $withVc($M5, $frames(12)); unset($in5['_moves']); $r5 = idc_submit($M5, $in5, $img(), '203.0.113.85');
    $V5 = vc_analyse($row($r5['rid']));
    t($V5['status'] === 'done' && vc_result($V5)['frames'] === 12 && strpos($V5['result'], 'got') === false, 'Auswertung über den echten Unix-Socket (Antwort gefiltert)');
    $GLOBALS['__vc_transport'] = $keep;
    proc_close($proc); @unlink(VC_SOCK);
} else echo "(python3 fehlt – Socket-Test übersprungen)\n";

// ---------- Zentrale: nur die Besitzerin ----------
$stepup($A2);
t(throws(fn() => vc_view_token($uA2, $r1['rid']), '/Nur die Besitzerin/', 403), 'weiterer Admin → kein Ansichts-Link für die Video-Bilder');
[$c, , $b] = vc_image_response($uA2, $r1['rid'], str_repeat('a', 32));
t($c === 403 && strpos($b, "\xFF\xD8") === false, 'weiterer Admin → Video-Bilder 403');
t(throws(fn() => vc_analyse_now($uA2, $r1['rid']), '/Nur die Besitzerin/', 403), 'weiterer Admin → „Jetzt auswerten“ 403');
auth_start_session($uA2); current_user(true);
t(throws(fn() => admin_idc_post('idc_vc_analyse', ['rid' => $r2['rid']]), '/Nur die Besitzerin/'), 'admin_idc_post (Video auswerten) als weiterer Admin → abgelehnt');
auth_start_session($uO); current_user(true); $uO = current_user();
$nostep();
t(throws(fn() => vc_view_token($uO, $r1['rid']), '/ohne zweiten Faktor|Zwei-Faktor/', 403), 'Besitzerin ohne Step-up → kein Link');
[$c] = vc_image_response($uO, $r1['rid'], str_repeat('a', 32));
t($c === 403, 'Besitzerin ohne Step-up → Video-Bilder 403');
ob_start(); admin_idc_view($uO); $hv = ob_get_clean();
t(strpos($hv, '</svg> ja</span>') !== false && strpos($hv, 'gn-st-') === false && strpos($hv, '92 %') === false && strpos($hv, '🟢') === false && strpos($hv, 'vc_img') === false && strpos($hv, 'Video-Hilfe: bereit') !== false, 'Liste ohne Step-up: nur „🎥 ja/wartet“ – keine Ampel, keine Prozent, keine Bilder');
$stepup($O);
$_GET['idc'] = $r1['rid']; ob_start(); admin_idc_view($uO); $hv = ob_get_clean(); unset($_GET['idc']);
t(strpos($hv, 'id="idc-video"') !== false && strpos($hv, 'Gesicht passt (92 %)') !== false && strpos($hv, 'Nur eine Hilfe, kein Beweis') !== false && strpos($hv, '<script') === false, 'Ansicht: Karte „🎥 Video-Hilfe“ mit Klartext und Hinweis „nur eine Hilfe“');
t(strpos($hv, '3× geholt') !== false && strpos($hv, 'Aufgabe 3× geholt') !== false, 'Karte zeigt „Aufgabe 3× geholt“');
t(preg_match('/class="panel sz-m" id="idc-view"/', $hv) === 1 && preg_match('/class="panel sz-m" id="idc-video"/', $hv) === 1, 'Kopie und Video-Hilfe nebeneinander (sz-m + sz-m)');
t(preg_match('/src="admin\.php\?vc_img=' . $r1['rid'] . '&amp;n=([0-9a-f]{32})"/', $hv, $mm) === 1 && strpos($hv, 'value="idc_approve"') !== false, 'Einzelbilder über Einmal-Link, Bestätigen bleibt der bestehende Weg');
[$c, $hd, $b] = vc_image_response($uO, $r1['rid'], $mm[1]);
$hs = implode("\n", $hd); $gi = @getimagesizefromstring($b);
t($c === 200 && $gi && $gi[2] === IMAGETYPE_JPEG && $gi[0] > 1000 && strpos($hs, 'Cache-Control: no-store') !== false && strpos($hs, "Content-Security-Policy: default-src 'none'; sandbox") !== false && strpos($hs, 'attachment') === false, 'Übersichtsbild: JPEG, no-store, CSP sandbox, kein Download');
[$c] = vc_image_response($uO, $r1['rid'], $mm[1]);
t($c === 403, 'derselbe Link ein zweites Mal → 403');
t($events('Ausweis-Prüfung: Video-Bilder angesehen') === 1 && (int)$vrow($r1['rid'])['views'] === 1, 'Abruf der Video-Bilder protokolliert');
[$c] = vc_image_response($uO, $R1['file'], str_repeat('a', 32)); [$c2] = vc_image_response($uO, $V1['file'], str_repeat('a', 32));
t($c === 403 && $c2 === 403, 'erratene Datei-/Anfrage-Namen → kein Bild');
$_GET['idc'] = $r2['rid']; ob_start(); admin_idc_view($uO); $hv2 = ob_get_clean(); unset($_GET['idc']);
t(strpos($hv2, 'Auswertung fehlgeschlagen') !== false && strpos($hv2, 'value="idc_vc_analyse"') !== false, 'Fehler: Hinweis + „Jetzt auswerten“');
$reply = json_encode($good);
$panicSql('1');
t(throws(fn() => vc_analyse_now($uO, $r2['rid']), '/Not-Aus/', 423), '„Jetzt auswerten“ bei Not-Aus (nur in der Datenbank) → abgelehnt');
$panicSql('');
$m = admin_idc_post('idc_vc_analyse', ['rid' => $r2['rid']]);
t(strpos($m, 'Ausgewertet') !== false && $vrow($r2['rid'])['status'] === 'done', '„Jetzt auswerten“ (Besitzerin + Step-up) → ausgewertet');
// G1: „fertig“, aber das Ergebnis ist nicht mehr lesbar (Schlüsseldatei fehlt) → Hinweis, zurück auf „wartet“, neu auswerten geht
$V2d = $vrow($r2['rid']); $rk2 = DATA_DIR . '/idcheck/' . substr($V2d['file'], 0, -4) . '.rk';
unlink($rk2);
$_GET['idc'] = $r2['rid']; ob_start(); admin_idc_view($uO); $hv3 = ob_get_clean(); unset($_GET['idc']);
t(strpos($hv3, 'Ergebnis nicht mehr lesbar') !== false && strpos($hv3, 'value="idc_vc_analyse"') !== false && $vrow($r2['rid'])['status'] === 'stored', 'Ergebnis unlesbar → Hinweis „Ergebnis nicht mehr lesbar“, Stand „wartet“, „Jetzt auswerten“ angeboten');
$m = admin_idc_post('idc_vc_analyse', ['rid' => $r2['rid']]);
t(strpos($m, 'Ausgewertet') !== false && vc_result($vrow($r2['rid'])) !== null && is_file($rk2) && (fileperms($rk2) & 0777) === 0600, 'danach neu ausgewertet, Schlüsseldatei wieder da (0600)');
// G3: Anfrage wird WÄHREND der Auswertung entschieden/gelöscht → keine Schlüsseldatei, kein Ergebnis
$db->prepare("UPDATE idcheck_video SET status = 'stored', result = '' WHERE id = ?")->execute([(int)$V2d['id']]); unlink($rk2);
$reply = function ($p) use ($good, $row, $r2) { vc_purge_request($row($r2['rid'])); return json_encode($good); };
vc_analyse($row($r2['rid']));
$V2g = $vrowById((int)$V2d['id']);
t($V2g['status'] === 'deleted' && $V2g['result'] === '' && !is_file($rk2) && !glob(DATA_DIR . '/idcheck/*.rk.tmp'), 'gleichzeitig gelöscht → Ergebnis wird nicht gespeichert, keine Schlüsseldatei');
$reply = json_encode($good);
$_GET['idc'] = $r0['rid']; ob_start(); admin_idc_view($uO); $hv0 = ob_get_clean(); unset($_GET['idc']);
t(strpos($hv0, 'id="idc-video"') === false && preg_match('/class="panel sz-xl" id="idc-view"/', $hv0) === 1, 'Anfrage ohne Video: Ansicht wie bisher (Kopie volle Breite)');
$keep = $GLOBALS['__vc_transport']; unset($GLOBALS['__vc_transport']);
ob_start(); admin_idc_view($uO); $hvx = ob_get_clean();
t(strpos($hvx, 'Video-Hilfe: <b>nicht verfügbar</b>') !== false, 'Dienst fehlt → deutlicher Hinweis in der Zentrale');
$GLOBALS['__vc_transport'] = $keep;

// ---------- Löschen zusammen mit der Kopie ----------
$nonce = idc_view_token($uO, $r1['rid']); idc_image_response($uO, $r1['rid'], $nonce);
idc_approve($uO, $r1['rid'], ['confirm' => '1', 'days' => '90']);
$V = $vrowById((int)$V1['id']);
t($row($r1['rid'])['status'] === 'approved' && $V['status'] === 'deleted' && $V['file'] === '' && $V['wkey'] === '' && $V['result'] === '' && !is_file($vpath), 'Bestätigen → Video, Schlüssel und Ergebnis sofort gelöscht');
t(nx_verified18(nx_account($vid('a'))) && nx_account($vid('a'))['age_src'] === 'manual', 'Freigabe weiter nur über den manuellen Weg der Besitzerin');
$p2 = DATA_DIR . '/idcheck/' . $vrow($r2['rid'])['file'];
idc_reject($uO, $r2['rid'], ['reason' => 'Foto passt nicht zur Person']);
t($vrow($r2['rid'])['status'] === 'deleted' && !glob(DATA_DIR . '/idcheck/' . $V2d['file']), 'Ablehnen → Video gelöscht');
$p3 = DATA_DIR . '/idcheck/' . $vrow($r3['rid'])['file'];
idc_withdraw($M3);
t($vrow($r3['rid'])['status'] === 'deleted' && !is_file($p3) && $vrow($r3['rid'])['result'] === '', 'Zurückziehen → Video + Ergebnis gelöscht');
$rl(); $in6 = $withVc($M3, $frames(12)); unset($in6['_moves']);
$db->prepare("UPDATE idcheck_requests SET created = ? WHERE user_id = ?")->execute([time() - 3600, (int)$M3['id']]);
$r6 = idc_submit($M3, $in6, $img(), '203.0.113.83'); $p6 = DATA_DIR . '/idcheck/' . $vrow($r6['rid'])['file'];
$db->prepare('UPDATE idcheck_requests SET created = ? WHERE rid = ?')->execute([time() - 7 * 86400 - 60, $r6['rid']]);
task_run('idcheck');
t($row($r6['rid'])['status'] === 'expired' && $vrow($r6['rid'])['status'] === 'deleted' && !is_file($p6), 'nach 7 Tagen ohne Entscheidung → Video gelöscht');
// Export + Kontolöschung
idc_withdraw($M4); $rl(); $in7 = $withVc($M4, $frames(12)); unset($in7['_moves']);
$r7 = idc_submit($M4, $in7, $img(), '203.0.113.84'); $p7 = DATA_DIR . '/idcheck/' . $vrow($r7['rid'])['file'];
$ex = me_export($M4);
$exj = json_encode($ex['age_id_check_video'] ?? null);
t(isset($ex['age_id_check_video'][0]) && $ex['age_id_check_video'][0]['frames_stored'] === true && strpos($exj, '.bin') === false && strpos($exj, 'gcm:') === false && strpos($exj, 'cos') === false, 'Datenexport: nur „genutzt/gespeichert“, keine Dateien, Schlüssel oder Werte');
idc_delete_user((int)$M4['id']);
t((int)$one('SELECT COUNT(*) FROM idcheck_video WHERE user_id = ?', [(int)$M4['id']]) === 0 && !is_file($p7), 'Kontolöschung → Video sofort gelöscht, Einträge weg');
// Reste: Datei ohne Eintrag, Eintrag ohne Anfrage
$orph = DATA_DIR . '/idcheck/v' . bin2hex(random_bytes(20)) . '.bin'; file_put_contents($orph, 'x'); touch($orph, time() - 7200);
$fresh = DATA_DIR . '/idcheck/v' . bin2hex(random_bytes(20)) . '.bin'; file_put_contents($fresh, 'y');
$db->prepare("INSERT INTO idcheck_video (req_id, user_id, created, status, file, result) VALUES (?, ?, ?, 'done', '', '{}')")->execute([999999, (int)$M5['id'], time()]);
idc_task();
t(!is_file($orph) && is_file($fresh) && (int)$one('SELECT COUNT(*) FROM idcheck_video WHERE req_id = 999999') === 0, 'Aufgabe: verwaiste Video-Dateien (> 1 Std.) und Einträge ohne Anfrage entfernt');
@unlink($fresh);
t($scan() === [], 'am Ende: kein Klartext-Bild im Daten-/Temp-Ordner');

// ---------- Seiten, Texte, Server ----------
$js = (string)file_get_contents(__DIR__ . '/../../assets/js/alter18.js');
t(strpos($js, 'getUserMedia') !== false && strpos($js, 'audio: false') !== false && strpos($js, '.stop()') !== false && !preg_match('/localStorage|sessionStorage|indexedDB|MediaRecorder/', $js), 'Browser: Kamera ohne Ton, wird gestoppt, nichts im Browser gespeichert, keine Videodatei');
t(strpos($js, "fd.append('vc_frames'") !== false && strpos($js, 'image/jpeg') !== false && strpos($js, 'SIDE = 640') !== false, 'Browser: Einzelbilder als JPEG ≤ 640 px');
t(strpos($a18, '<script>') === false && strpos($a18, 'name="vc_consent"') !== false && strpos($a18, 'Art. 9 Abs. 2 lit. a') !== false && strpos($a18, 'required') !== false, 'alter18.php: ausdrückliche Einwilligung (Art. 9), kein Inline-Skript');
t(preg_match('/name="vc_consent"[^>]*required/', $a18) === 1 && preg_match('/name="consent"[^>]*required/', $a18) === 1 && strpos($a18, 'name="vc_consent" value="1" id="a18-vc-consent" required') !== false,
    'Video ist Pflicht beim Ausweis-Weg: eigenes, getrenntes Pflicht-Häkchen (Art. 9) neben dem Häkchen zur Kopie');
$ds = (string)file_get_contents(__DIR__ . '/../../datenschutz.php');
t(strpos($ds, 'id="ausweis-video"') !== false && strpos($ds, 'Art. 9 Abs. 2 lit. a') !== false && stripos($ds, 'biometrisch') !== false && strpos($ds, 'lokal') !== false, 'Datenschutz: Abschnitt Video-Hilfe (biometrisch, Art. 9, lokal)');
t(is_file(__DIR__ . '/../../docs/dsfa-videocheck.md'), 'Kurzfassung der Datenschutz-Folgenabschätzung liegt bei');
$web = (string)file_get_contents(__DIR__ . '/../../server/module/04-web.sh');
t(strpos($web, 'camera=(self)') !== false && strpos($web, 'alter18') !== false && substr_count($web, 'camera=()') >= 2, 'Apache: Kamera nur für alter18.php, sonst weiter gesperrt');
$tp = (string)file_get_contents(__DIR__ . '/../../docs/third-party.md');
t(strpos($tp, 'YuNet') !== false && strpos($tp, 'SFace') !== false && strpos($tp, 'opencv-python-headless') !== false && strpos($tp, 'Tesseract') !== false && strpos($tp, '8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4') !== false, 'Lizenzen + SHA-256 in docs/third-party.md');
t(stripos((string)file_get_contents(__DIR__ . '/../../inc/modules/videocheck.php'), 'admin_nexus_age_grant(') === false, 'Video-Hilfe vergibt nie selbst Verified 18+');

echo "\n" . $n . ' Tests, ' . $fails . ' Fehler (' . $engine . ")\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
