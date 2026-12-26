<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 18+ per Ausweis-Upload mit manueller Prüfung durch die Besitzerin (inc/modules/idcheck.php, alter18.php, inc/admin/idcheck_tab.php).
 * Upload nur angemeldet/Einwilligung/Canvas, kein Klartext auf der Platte, EXIF weg, nur die Besitzerin sieht/entscheidet (Admin/RootAdmin/
 * Bot/Vorschau → 403), Step-up + Einmal-Link, no-store, Bestätigen über den bestehenden manuellen Weg (max. 183 Tage), Ablehnen, Löschen nach
 * Entscheidung/7 Tagen/Zurückziehen/Kontolöschung, Panik, Bremse, Datenexport, kein Abruf per erratenem Pfad.
 * 🎥 Video ist Pflicht (2026-12-13): ohne Video/Einwilligung kein Upload (serverseitig), ohne Auswerte-Dienst ist der Weg geschlossen;
 * Seitenaufbau (Hauptaktion zuerst, Info-Karten daneben), Vorschau nur für die Besitzerin, Mein Bereich: VRChat als Hauptaktion, Ausweis zweitrangig.
 * Der Auswerte-Dienst ist eine ATTRAPPE (Funktion $GLOBALS['__vc_transport'], im HTTP-Teil im Router).
 * Nur Attrappen: Wegwerf-Ordner, Testschlüssel, erzeugte Bilder – keine echten Konten oder Ausweise.
 *   php tools/tests/idcheck_test.php            (SQLite)
 *   php my.php tools/tests/idcheck_test.php     (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnidc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VC_SOCK', $tmp . '/vc.sock');
define('VC_APACHE_CONF', $tmp . '/apache-security.conf');   // fehlt → Apache sperrt die Kamera nicht
$_SERVER['REMOTE_ADDR'] = '203.0.113.71';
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
require_once __DIR__ . '/../../inc/modules/botsso.php';
require_once __DIR__ . '/../../inc/modules/me.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = '', int $http = 0): bool {
    try { $f(); } catch (Throwable $e) { return ($rx === '' || (bool)preg_match($rx, $e->getMessage())) && (!$http || ($e instanceof IdcError && $e->http === $http)); }
    return false;
}
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nx = nx_db();
// Altbestand (Schema 1, ohne consent_ver) samt offener Anfrage – idc_schema() muss die Spalte ergänzen, der alte Wert bleibt 0
$db->exec('DROP TABLE IF EXISTS idcheck_requests');
$db->exec("CREATE TABLE idcheck_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, rid TEXT NOT NULL DEFAULT '', user_id INTEGER NOT NULL DEFAULT 0, vrc_id TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'open', method TEXT NOT NULL DEFAULT 'ausweis_upload', file TEXT NOT NULL DEFAULT '', wkey TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0,
    decided_at INTEGER NOT NULL DEFAULT 0, decided_by TEXT NOT NULL DEFAULT '', reason TEXT NOT NULL DEFAULT '', valid_until INTEGER NOT NULL DEFAULT 0)");
$db->prepare('INSERT INTO idcheck_requests (rid, user_id, created) VALUES (?, ?, ?)')->execute([str_repeat('a', 20), 999999, time()]);
set_setting('idc_schema', '1');
acc_schema(); fg_schema(); idc_schema();
t(in_array('consent_ver', db_columns($db, 'idcheck_requests'), true) && (int)idc_row(str_repeat('a', 20))['consent_ver'] === 0, 'Migration: Spalte consent_ver ergänzt, Altbestand = 0 (nur Besitzerin)');
$db->exec('DELETE FROM idcheck_requests');
set_setting('discord_nsfw_off', '');
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false, 'approvers' => ['state' => 'aus', 'count' => 0, 'fps' => [], 'error' => '']]));
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$audits = fn(string $a) => (int)$one('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$a]);
$row = fn(string $rid) => idc_row($rid);
$events = fn(string $a) => (int)$one('SELECT COUNT(*) FROM event_log WHERE action = ? AND nsfw = 1', [$a]);   // Einzelheiten nur im (18+-markierten) Ereignis-Log
$adm = fn(string $a) => (int)$one('SELECT COUNT(*) FROM admin_audit WHERE action = ? AND nsfw = 1', [$a]);

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('icown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $O]);   // nur Test-Datenbank
$A2 = auth_create('icadm' . $sfx, $PW, 1, 'Zweit-Admin');
$S = auth_create('icsup' . $sfx, $PW, 1, 'RootAdmin');
foreach ([$O, $A2, $S] as $id) totp_enable($id, $SECRET);
$uO = user_load($O); $uA2 = user_load($A2); $uS = user_load($S);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . $uO['username'] . "\n" . $uS['username'] . "\n");
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-4444-5555-6666-' . substr(str_repeat($c, 12) . $sfx, 0, 12);
$mk = function (string $name, ?string $v) use ($PW) { $id = auth_create($name, $PW, 2); if ($v) vrc_save_account($id, ['id' => $v, 'displayName' => ucfirst($name)], ['auth' => 'testcookie']); return user_load($id); };
$M = $mk('icmia' . $sfx, $vid('a')); $M2 = $mk('icmib' . $sfx, $vid('b')); $M3 = $mk('icmic' . $sfx, $vid('c')); $M4 = $mk('icmid' . $sfx, $vid('d')); $NV = $mk('icnov' . $sfx, null);
// 🎥 Video ist Pflicht: Felder vorhanden (für Fehlerfälle, die vorher abbrechen); echte Aufgabe + Einzelbilder über $okv()
$ok = ['consent' => '1', 'own' => '1', 'canvas' => '1', 'vc' => '1', 'vc_consent' => '1', 'vc_task' => str_repeat('0', 32), 'vc_frames' => '[]'];
$GLOBALS['__vc_transport'] = fn(string $p): string => '{"ok":false,"err":"intern"}';   // Attrappe des lokalen Auswerte-Dienstes
$stepup = function (int $uid) { test_2fa_session((int)($uid)); };
$nostep = function () { test_2fa_off(); };
$rl = function () use ($db) { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); vc_schema(); $db->exec('DELETE FROM idcheck_vctask'); };   // Minuten-Bremse + 24-h-Zählung der Video-Aufgaben leeren (nur Test)

// ---------- Testbilder (GD) mit EXIF/GPS-Block ----------
$img = function (int $w = 1200, int $h = 760, string $kind = 'jpg'): string {
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 40, 90, 160));
    imagefilledrectangle($im, 40, 40, 300, 380, imagecolorallocate($im, 220, 200, 170)); imagestring($im, 5, 340, 60, 'MUSTERFRAU ERIKA 12.08.1990', imagecolorallocate($im, 255, 255, 255));
    ob_start(); $kind === 'png' ? imagepng($im) : ($kind === 'webp' ? imagewebp($im, null, 80) : imagejpeg($im, null, 90)); $b = ob_get_clean(); imagedestroy($im);
    if ($kind === 'jpg') {   // APP1/Exif mit Markierung + „GPS“ direkt hinter SOI
        $tiff = "II*\x00\x08\x00\x00\x00\x00\x00" . 'GPSLatitude SECRET-EXIF-MARKER 52.52N 13.40E';
        $seg = "Exif\x00\x00" . $tiff;
        $b = "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($seg) + 2) . $seg . substr($b, 2);
    }
    return $b;
};
$frames = function (int $n = 12, int $step = 380): array {   // Einzelbilder des Videos (GD, ohne Gesichter)
    $o = [];
    for ($i = 0; $i < $n; $i++) {
        $im = imagecreatetruecolor(640, 480); imagefill($im, 0, 0, imagecolorallocate($im, 30 + $i * 5, 60, 90)); imagestring($im, 5, 40, 40, 'FRAME ' . $i, imagecolorallocate($im, 255, 255, 255));
        ob_start(); imagejpeg($im, null, 80); $o[] = ['t' => 100 + $i * $step, 'd' => base64_encode((string)ob_get_clean())]; imagedestroy($im);
    }
    return $o;
};
/** gültige Eingabe MIT Pflicht-Video: frische Aufgabe vom Server (Sitzung) + Einzelbilder */
$okv = function (array $u, array $over = []) use ($ok, $rl, $frames): array { $rl(); $tk = vc_task_new($u); return array_replace($ok, ['vc_task' => $tk['id'], 'vc_frames' => json_encode($frames())], $over); };
$jpg = $img();
t(strpos($jpg, 'SECRET-EXIF-MARKER') !== false && @getimagesizefromstring($jpg) !== false, 'Testbild: JPEG mit EXIF/GPS-Block lesbar');
$scan = function () use ($tmp): array {   // alle Dateien im Wegwerf-Ordner, die mit Bild-Kopfdaten beginnen oder die Markierung enthalten
    $hits = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile() || preg_match('/\.sqlite(-wal|-shm|-journal)?$/', $f->getFilename())) continue;   // SQLite-Dateien nie öffnen (POSIX-Sperren des Prozesses gingen sonst verloren)
        $b = (string)file_get_contents($f->getPathname());
        if (strncmp($b, "\xFF\xD8\xFF", 3) === 0 || strncmp($b, "\x89PNG", 4) === 0 || strpos($b, 'SECRET-EXIF-MARKER') !== false || strpos($b, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00") !== false || strpos($b, 'MUSTERFRAU') !== false) $hits[] = $f->getPathname();   // vollständiger JFIF-Kopf: keine Zufallstreffer im Chiffretext
    }
    return $hits;
};

// ---------- Anfrage: Voraussetzungen ----------
t(idc_block_reason(null) !== '' && strpos(idc_block_reason($NV), 'VRChat') !== false && idc_block_reason($M) === '', 'Sperrgründe: ohne Anmeldung / ohne VRChat-Verbindung; mit Verbindung frei');
t(strpos(idc_block_reason($M + ['preview' => ['role' => 'x']]), 'Ansicht als Rolle') !== false, '„Ansicht als Rolle“ → keine Anfrage');
foreach (['consent' => '/willige/', 'own' => '/eigener Ausweis/', 'canvas' => '/Bearbeitungsfeld/'] as $k => $rx) {
    $in = $ok; unset($in[$k]);
$rl();
    t(throws(fn() => idc_submit($M, $in, $jpg), $rx) && !idc_open_for((int)$M['id']), 'ohne „' . $k . '“ → abgelehnt, nichts gespeichert');
}
$rl();
t(throws(fn() => idc_submit($NV, $ok, $jpg), '/VRChat/', 403), 'ohne VRChat-Verbindung → 403');
set_setting('discord_nsfw_off', '1');
$rl();
t(throws(fn() => idc_submit($M, $ok, $jpg), '/Not-Aus/', 403) && !idc_open_for((int)$M['id']), 'Panik/Not-Aus → Upload gesperrt');
set_setting('discord_nsfw_off', '');
$rl();
t(throws(fn() => idc_submit($M, $ok, 'GIF89a' . str_repeat("\0", 40)), '/JPEG, PNG oder WebP/', 415), 'GIF → 415');
$rl();
t(throws(fn() => idc_submit($M, $ok, '<svg xmlns="http://www.w3.org/2000/svg"></svg>'), '/JPEG, PNG oder WebP/', 415), 'SVG → 415');
$rl();
t(throws(fn() => idc_submit($M, $ok, "\xFF\xD8\xFF\xE0" . random_bytes(200)), '/Bildformat|lesen/'), 'kaputtes JPEG → abgelehnt');
$rl();
t(throws(fn() => idc_submit($M, $ok, $img(150, 100)), '/zu klein/'), 'zu kleines Bild → abgelehnt');
$rl();
t(throws(fn() => idc_submit($M, $ok, str_repeat('x', IDC_MAX_BYTES + 1)), '/zu groß/', 413), 'zu große Datei → 413');
t(!glob(DATA_DIR . '/idcheck/*.bin'), 'nach allen Fehlversuchen keine Datei');
$rl(); $hit = false; for ($i = 0; $i < 8 && !$hit; $i++) $hit = throws(fn() => idc_submit($M, $ok, 'x'), '/Zu viele Versuche/', 429);
t($hit, 'Minuten-Bremse: zu viele Versuche → 429');

// ---------- 🎥 Video ist Pflicht (serverseitig) ----------
foreach (['vc' => 'ohne vc=1', 'vc_task' => 'ohne Aufgabe', 'vc_frames' => 'ohne Einzelbilder'] as $k => $l) {
    $in = $okv($M); unset($in[$k]);
    t(throws(fn() => idc_submit($M, $in, $jpg), '/Video ist Pflicht/', 400) && !idc_open_for((int)$M['id']) && !glob(DATA_DIR . '/idcheck/*.bin'), 'Upload ' . $l . ' → abgelehnt („Video ist Pflicht“), nichts gespeichert');
}
$in = $okv($M); $in['vc'] = '0';
t(throws(fn() => idc_submit($M, $in, $jpg), '/Video ist Pflicht/') && !idc_open_for((int)$M['id']), 'vc=0 (Video abgewählt) → abgelehnt');
$in = $okv($M); unset($in['vc_consent']);
t(throws(fn() => idc_submit($M, $in, $jpg), '/ausdrücklich.*Art\. 9/u') && !idc_open_for((int)$M['id']) && !glob(DATA_DIR . '/idcheck/*.bin'), 'ohne Einwilligung zum Video (Art. 9) → abgelehnt, nichts gespeichert');
$rl(); $in = $ok;
t(throws(fn() => idc_submit($M, $in, $jpg), '/ungültig/') && !idc_open_for((int)$M['id']), 'erfundene Aufgabe (nicht vom Server) → abgelehnt');
$in = $okv($M, ['vc_frames' => json_encode(array_slice($frames(), 0, 4))]);
t(throws(fn() => idc_submit($M, $in, $jpg), '/Einzelbilder/') && !idc_open_for((int)$M['id']) && !glob(DATA_DIR . '/idcheck/*.bin'), 'zu wenige Einzelbilder → abgelehnt, keine Kopie ohne Video gespeichert');
// Dienst aus → Ausweis-Weg geschlossen (auch mit vollständigem Video)
$in = $okv($M);
set_setting('vc_off', '1');
t(idc_closed_reason() === IDC_CLOSED && strpos(IDC_CLOSED, 'Ausweis-Prüfung gerade nicht verfügbar – bitte später oder über VRChat') === 0, 'Dienst aus → Weg geschlossen, klare Meldung');
t(throws(fn() => idc_submit($M, $in, $jpg), '/gerade nicht verfügbar/', 503) && !idc_open_for((int)$M['id']) && !glob(DATA_DIR . '/idcheck/*.bin'), 'Dienst aus → Upload 503, nichts gespeichert');
$rl(); t(throws(fn() => vc_task_new($M), '/gerade nicht verfügbar/', 503), 'Dienst aus → keine Video-Aufgabe');
set_setting('vc_off', '0');
unset($GLOBALS['__vc_transport']);
t(idc_closed_reason() === IDC_CLOSED && throws(fn() => idc_submit($M, $okv0 = $ok, $jpg), '/gerade nicht verfügbar/', 503), 'Dienst nicht eingerichtet (kein Socket) → Weg geschlossen');
$GLOBALS['__vc_transport'] = fn(string $p): string => '{"ok":false,"err":"intern"}';
t(idc_closed_reason() === '', 'Dienst da → Weg offen');
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/idcheck.php');
t(preg_match('/\$video = vc_prepare\(\$u, \$in\);/', $src) === 1 && strpos($src, "if ((\$in['vc'] ?? '') === '1')") === false, 'idc_submit prüft das Video immer (nicht mehr optional)');

// ---------- Anfrage: speichern ----------
$rl();
$r1 = idc_submit($M, $okv($M), $jpg, '203.0.113.71');
$R = $row($r1['rid']);
$path = DATA_DIR . '/idcheck/' . $R['file'];
t($R && $R['status'] === 'open' && $R['method'] === 'ausweis_upload' && (int)$R['user_id'] === (int)$M['id'] && $R['vrc_id'] === $vid('a'), 'Anfrage offen: Konto, VRChat-ID, Methode „ausweis_upload“');
t(is_file($path) && (fileperms($path) & 0777) === 0600 && (fileperms(DATA_DIR . '/idcheck') & 0777) === 0700, 'Datei 0600 in Ordner 0700');
t(is_file(DATA_DIR . '/idcheck/.htaccess') && strpos((string)file_get_contents(DATA_DIR . '/idcheck/.htaccess'), 'Require all denied') !== false, 'Ordner per .htaccess gesperrt');
$blob = (string)file_get_contents($path);
t(strncmp($blob, IDC_FILE_MAGIC, 6) === 0 && strpos($blob, "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00") === false && strpos($blob, 'SECRET-EXIF-MARKER') === false, 'Datei ist verschlüsselt (kein JPEG, keine Markierung)');
t($scan() === [], 'kein Klartext-Bild irgendwo im Daten-/Temp-Ordner (auch keine .tmp-Reste)');
t(preg_match('/^[0-9a-f]{40}\.bin$/', $R['file']) && strpos($R['file'], $r1['rid']) === false, 'Dateiname zufällig, ohne Bezug zu Anfrage oder Konto');
t(strpos($R['wkey'], 'gcm:') === 0 && strpos((string)$one('SELECT wkey FROM idcheck_requests WHERE id = ?', [(int)$R['id']]), base64_encode(idc_row_key($R))) === false, 'Anfrage-Schlüssel nur verschlüsselt in der Datenbank');
$plain = idc_decrypt($blob, idc_row_key($R), idc_aad($r1['rid'], (int)$M['id']));
$info = $plain ? @getimagesizefromstring($plain) : false;
t($plain !== null && $info && $info[2] === IMAGETYPE_JPEG && $info[0] === 1200, 'mit Anfrage-Schlüssel entschlüsselbar → JPEG');
t($plain !== null && strpos($plain, 'SECRET-EXIF-MARKER') === false && strpos($plain, "Exif\0\0") === false && strpos($plain, 'GPSLatitude') === false, 'EXIF/GPS entfernt (neu kodiert)');
t(idc_decrypt($blob, idc_row_key($R), idc_aad($r1['rid'], (int)$M2['id'])) === null && idc_decrypt($blob, random_bytes(32), idc_aad($r1['rid'], (int)$M['id'])) === null, 'falsche Zuordnung/falscher Schlüssel → nicht entschlüsselbar (GCM)');
$big = idc_process_image($img(3600, 2400, 'png'));
$bi = getimagesizefromstring($big);
t(max($bi[0], $bi[1]) <= IDC_OUT_SIDE && $bi[2] === IMAGETYPE_JPEG, 'großes PNG → JPEG, höchstens ' . IDC_OUT_SIDE . ' px');
if (function_exists('imagewebp')) t(getimagesizefromstring(idc_process_image($img(900, 600, 'webp')))[2] === IMAGETYPE_JPEG, 'WebP angenommen → JPEG');
t($events('Ausweis-Prüfung: Anfrage gestellt') === 1, 'Anfrage im Protokoll');
$rl();
t(throws(fn() => idc_submit($M, $ok, $jpg), '/offene Anfrage/', 403), 'zweite Anfrage bei offener → abgelehnt (höchstens 1 offen)');
$inbox = in_array('inbox_mail', db_tables($db), true);
if ($inbox) t((int)$one('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND subject LIKE ?', [$O, '%Ausweis-Prüfung%']) === 1
    && strpos((string)$one('SELECT body_text FROM inbox_mail WHERE user_id = ? ORDER BY id DESC', [$O]), 'MUSTERFRAU') === false, 'Besitzerin: Hinweis im Postfach (ohne Ausweisdaten)');
t(idc_open_count() === 1 && isset(admin_open_items(['idcheck' => 1])['idcheck']), 'Zähler „Ausweis-Prüfungen warten“ in der Schnellinfo');

// ---------- Zugriff: nur die Besitzerin ----------
$ref = $events('Ausweis-Prüfung: Zugriff abgelehnt');
$stepup($S);
t(idc_is_owner($uS) && idc_tab_visible($uS), '👑 Hauptregel 2026-12-19: RootAdmin in eigener 2FA-Sitzung zählt wie die Besitzerin (Ausweis-Prüfung sichtbar)');
foreach ([['weiterer Administrator', $uA2, $A2]] as [$who, $u, $id]) {
    $stepup($id);
    $tok = '';
    t(throws(fn() => idc_view_token($u, $r1['rid']), '/Nur die Besitzerin/', 403), $who . ' (mit Passwort + 2FA) → kein Ansichts-Link');
    [$c, , $b] = idc_image_response($u, $r1['rid'], str_repeat('a', 32));
    t($c === 403 && strpos($b, "\xFF\xD8") === false, $who . ' → Bild 403');
    t(throws(fn() => idc_approve($u, $r1['rid'], ['confirm' => '1', 'days' => '30']), '/Nur die Besitzerin/', 403) && throws(fn() => idc_reject($u, $r1['rid'], ['reason' => 'nicht lesbar']), '/Nur die Besitzerin/', 403), $who . ' → bestätigen/ablehnen 403');
    t(!idc_tab_visible($u), $who . ': Bereich unsichtbar');
}
$stepup($O);
[$c] = idc_image_response($uO + ['preview' => ['role' => 'Admin']], $r1['rid'], str_repeat('a', 32));
t($c === 403, 'Besitzerin in „Ansicht als Rolle“ → 403');
t(idc_is_owner($uO) && !idc_is_owner($uO + ['preview' => ['role' => 'Admin']]) && !idc_is_owner(null) && !idc_is_owner(['id' => (int)$uO['id']]), 'Vorschau-Recht: Besitzerin ja; in „Ansicht als Rolle“, ohne Konto oder ohne aktiv-Kennung nein (fail-closed)');
[$c] = idc_image_response(null, $r1['rid'], str_repeat('a', 32));
t($c === 403, 'ohne Anmeldung (Bot/CLI) → 403');
t($events('Ausweis-Prüfung: Zugriff abgelehnt') - $ref >= 5, 'abgelehnte Zugriffe protokolliert (Ereignis-Log, 18+-markiert)');
if (time() % 60 > 45) sleep(61 - time() % 60);   // die Bremse zählt je Kalenderminute – die 40 Versuche dürfen nicht über den Wechsel laufen
$ref = $events('Ausweis-Prüfung: Zugriff abgelehnt');
for ($i = 0; $i < 40; $i++) { try { idc_view_token($uA2, $r1['rid']); } catch (IdcError $e) { /* erwartet */ } }
t($events('Ausweis-Prüfung: Zugriff abgelehnt') - $ref <= 20, 'Bremse: abgelehnte Zugriffe fluten das Protokoll nicht (höchstens 20/Min. je Konto)');
t(!array_filter(array_keys(ADM_ENDPOINTS), fn($k) => stripos($k, 'idc') !== false || stripos($k, 'ausweis') !== false), 'Admin-App/API: keine Route für Ausweis-Prüfungen');
test_2fa_session((int)($A2));
auth_start_session($uA2); current_user(true);
t(throws(fn() => admin_idc_post('idc_approve', ['rid' => $r1['rid'], 'confirm' => '1']), '/Nur die Besitzerin/'), 'admin_idc_post als weiterer Admin → abgelehnt');
$nostep();
t(throws(fn() => admin_idc_post('idc_stepup', ['password' => $PW, 'code' => totp_code($SECRET, intdiv(time(), 30))]), '/Nur die Besitzerin/') && !isset($_SESSION['sv_stepup']), 'Step-up über diesen Bereich nur für die Besitzerin');
ob_start(); admin_idc_view(user_load($A2)); $hv = ob_get_clean();
t(strpos($hv, 'Nur die Besitzerin') !== false && strpos($hv, 'idc_img') === false && strpos($hv, $M['username']) === false, 'Ansicht als weiterer Admin: nur Hinweis, keine Liste, kein Bild');
auth_start_session($uO); current_user(true); $uO = current_user();

// ---------- Besitzerin: Step-up + Einmal-Link ----------
$nostep();
t(throws(fn() => idc_view_token($uO, $r1['rid']), '/ohne zweiten Faktor|Zwei-Faktor/', 403), 'Besitzerin ohne 2FA-Anmeldung → kein Ansichts-Link');
[$c] = idc_image_response($uO, $r1['rid'], str_repeat('a', 32));
t($c === 403, 'Besitzerin ohne 2FA-Anmeldung → Bild 403');
ob_start(); admin_idc_view($uO); $hv = ob_get_clean();
t(strpos($hv, '@' . $M['username']) !== false && strpos($hv, 'idc_img') === false && strpos($hv, 'name="password"') === false, 'Liste ohne 2FA-Anmeldung: Konto + Datum, kein Bild, kein Passwort-Feld (2026-12-19)');
$stepup($O); $uO = current_user(true) ?: $uO;
t(sv_stepup_ok($uO), 'Besitzerin mit 2FA-Anmeldung → ohne erneute Abfrage freigeschaltet');
$nonce = idc_view_token($uO, $r1['rid']);
[$c, $hd, $b] = idc_image_response($uO, $r1['rid'], str_repeat('0', 32));
t($c === 403, 'falscher Einmal-Link → 403');
$nonce = idc_view_token($uO, $r1['rid']);
[$c, $hd, $b] = idc_image_response($uO, $r1['rid'], $nonce);
$hs = implode("\n", $hd);
t($c === 200 && strncmp($b, "\xFF\xD8\xFF", 3) === 0 && strpos($b, 'SECRET-EXIF-MARKER') === false, 'Besitzerin mit Step-up + Einmal-Link → Bild (im Speicher entschlüsselt)');
t(strpos($hs, 'Cache-Control: no-store') !== false && strpos($hs, 'X-Content-Type-Options: nosniff') !== false && strpos($hs, "Content-Security-Policy: default-src 'none'; sandbox") !== false
    && strpos($hs, 'Content-Type: image/jpeg') !== false && strpos($hs, 'attachment') === false && strpos($hs, 'Referrer-Policy: no-referrer') !== false, 'Antwort: no-store, nosniff, CSP sandbox, kein Download');
[$c] = idc_image_response($uO, $r1['rid'], $nonce);
t($c === 403, 'derselbe Einmal-Link ein zweites Mal → 403');
$nonce = idc_view_token($uO, $r1['rid']); $_SESSION['idc_view'][$r1['rid']]['until'] = time() - 1;
[$c] = idc_image_response($uO, $r1['rid'], $nonce);
t($c === 403, 'abgelaufener Einmal-Link → 403');
t($events('Ausweis-Prüfung: Bild angesehen') === 1 && (int)$row($r1['rid'])['views'] === 1, 'jeder Abruf im Protokoll (1 Abruf)');
[$c] = idc_image_response($uO, bin2hex(random_bytes(10)), str_repeat('a', 32));
[$c2] = idc_image_response($uO, '../idcheck/' . $R['file'], str_repeat('a', 32));
[$c3] = idc_image_response($uO, $R['file'], str_repeat('a', 32));
t($c === 403 && $c2 === 403 && $c3 === 403, 'erratene Anfrage-ID / Pfad / Dateiname → kein Bild');
$_GET['idc'] = $r1['rid'];
ob_start(); admin_idc_view($uO); $hv = ob_get_clean(); unset($_GET['idc']);
t(preg_match('/<img class="idc-img" src="admin\.php\?idc_img=' . $r1['rid'] . '&amp;n=([0-9a-f]{32})"/', $hv, $mm) === 1 && strpos($hv, 'value="idc_approve"') !== false && strpos($hv, 'value="idc_reject"') !== false
    && strpos($hv, '<option value="183" selected>') !== false && strpos($hv, 'value="184"') === false && strpos($hv, '<script') === false, 'Ansicht mit Step-up: Bild über Einmal-Link, Bestätigen (max. 183 Tage) / Ablehnen, kein Inline-Skript');
[$c] = idc_image_response($uO, $r1['rid'], $mm[1] ?? '');
t($c === 200, 'Einmal-Link aus der Ansicht funktioniert genau einmal');

// ---------- Bestätigen über den bestehenden manuellen Weg ----------
t(throws(fn() => idc_approve($uO, $r1['rid'], ['days' => '30']), '/selbst geprüft/'), 'ohne Haken „selbst geprüft“ → abgelehnt');
$db->prepare('UPDATE idcheck_requests SET views = 0 WHERE rid = ?')->execute([$r1['rid']]);
t(throws(fn() => idc_approve($uO, $r1['rid'], ['confirm' => '1', 'days' => '90']), '/zuerst ansehen/', 409) && $row($r1['rid'])['status'] === 'open', 'Bestätigen ohne vorheriges Ansehen → abgelehnt');
$db->prepare('UPDATE idcheck_requests SET views = 2 WHERE rid = ?')->execute([$r1['rid']]);
foreach (['184', '0', 'abc', '12.5'] as $d) t(throws(fn() => idc_approve($uO, $r1['rid'], ['confirm' => '1', 'days' => $d]), '/1 bis 183/'), 'Gültigkeit ' . $d . ' → abgelehnt');
set_setting('discord_nsfw_off', '1');
t(throws(fn() => idc_approve($uO, $r1['rid'], ['confirm' => '1', 'days' => '90']), '/Not-Aus/', 423) && $row($r1['rid'])['status'] === 'open', 'Panik → keine Freigabe (Anfrage bleibt offen)');
set_setting('discord_nsfw_off', '');
$nostep();
t(throws(fn() => idc_approve($uO, $r1['rid'], ['confirm' => '1', 'days' => '90']), '/ohne zweiten Faktor|Zwei-Faktor/', 403), 'Bestätigen ohne 2FA-Anmeldung → abgelehnt');
$stepup($O);
$sess = vrc_account((int)$M['id'])['cookies'];
vrc_db()->prepare("UPDATE accounts SET cookies = '' WHERE user_id = ?")->execute([(int)$M['id']]);
t(throws(fn() => idc_approve($uO, $r1['rid'], ['confirm' => '1', 'days' => '90']), '/abgelaufen/', 409) && $row($r1['rid'])['status'] === 'open' && str_contains(idc_block_reason($M), 'neu anmelden'), 'abgelaufene VRChat-Sitzung: keine Bestätigung, keine neue Anfrage');
vrc_db()->prepare('UPDATE accounts SET cookies = ? WHERE user_id = ?')->execute([$sess, (int)$M['id']]);
$m = idc_approve($uO, $r1['rid'], ['confirm' => '1', 'days' => '90']);
$a = nx_account($vid('a')); $R1 = $row($r1['rid']);
t(nx_verified18($a) && $a['age_src'] === 'manual' && (int)$a['age_manual_until'] <= time() + 90 * 86400 && (int)$a['age_manual_until'] >= time() + 90 * 86400 - 10, 'Verified 18+ eingetragen (manuell, höchstens 90 Tage)');
t(strpos($a['age_manual_note'], 'Nachweis per Upload geprüft am ' . date('d.m.Y')) === 0 && stripos($a['age_manual_note'], 'Ausweis') === false && strpos($a['age_manual_by'], 'Besitzerin') === 0 && (int)$a['nsfw_on'] === 0, 'neutrale Nachweis-Notiz „Nachweis per Upload geprüft am …“ (ohne „Ausweis“), von der Besitzerin, NSFW bleibt aus');
t($events('Nexus: 18+ manuell vergeben (Besitzerin)') === 1 && $events('Ausweis-Prüfung: 18+ bestätigt') === 1, 'bestehendes Protokoll der manuellen Freigabe + eigenes Protokoll');
t($R1['status'] === 'approved' && $R1['file'] === '' && $R1['wkey'] === '' && (int)$R1['valid_until'] === (int)$a['age_manual_until'] && strpos($R1['decided_by'], 'Besitzerin') === 0 && (int)$R1['decided_at'] > 0, 'gespeichert bleibt nur: Ergebnis, Datum, Prüferin, Ablauf');
t(!is_file($path) && !glob(DATA_DIR . '/idcheck/*.bin'), 'Bild nach der Entscheidung sofort gelöscht');
[$c] = idc_image_response($uO, $r1['rid'], str_repeat('a', 32));
t($c === 403 || $c === 404, 'entschiedene Anfrage → kein Bild mehr');
t(strpos($m, 'Ausweis-Kopie ist gelöscht') !== false, 'Rückmeldung nennt die Löschung');
t(throws(fn() => idc_approve($uO, $r1['rid'], ['confirm' => '1', 'days' => '90'])) && $events('Nexus: 18+ manuell vergeben (Besitzerin)') === 1, 'Doppelklick: zweites Bestätigen → abgelehnt, nur eine Freigabe');
t(strpos(idc_block_reason($M), 'schon „Verified 18+“') !== false, 'danach: neue Anfrage nicht nötig (Status sichtbar)');
if ($inbox) t((int)$one('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND subject LIKE ?', [(int)$M['id'], '%bestätigt%']) === 1, 'Hinweis an das Konto (Postfach)');
t(!botsso_verified18(user_load((int)$M['id'])), '18+-Tor bleibt zu, bis die Person NSFW selbst einschaltet');
$nx = nx_db(); $nx->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vid('a')]);
t(botsso_verified18(user_load((int)$M['id'])), 'mit NSFW an: Webseiten-/Bot-Tor erkennt die Freigabe');
set_setting('discord_nsfw_off', '1');
t(!botsso_verified18(user_load((int)$M['id'])), 'Panik gilt auch für per Ausweis bestätigte Konten');
set_setting('discord_nsfw_off', '');

// ---------- Ablehnen ----------
$rl();
$r2 = idc_submit($M2, $okv($M2), $img(1000, 640), '203.0.113.72');
$p2 = DATA_DIR . '/idcheck/' . $row($r2['rid'])['file'];
t(throws(fn() => idc_reject($uO, $r2['rid'], ['reason' => 'nö']), '/5 bis 300/'), 'Grund: Pflicht');
foreach (['Geburtsdatum 12.08.2010 zu jung', 'geboren 1.2.09, zu jung', 'Datum 2010-08-12 zu jung', 'Nummer L01X00T47 lesbar', 'CAN 123456789 sichtbar'] as $bad)
    t(throws(fn() => idc_reject($uO, $r2['rid'], ['reason' => $bad]), '/keine Ausweisdaten/') && $row($r2['rid'])['status'] === 'open', 'Grund mit Ausweisdaten abgelehnt: ' . $bad);
// Freigabe scheitert nach der Übernahme (VRChat-Verbindung geändert) → wieder offen
$p2view = idc_view_token($uO, $r2['rid']); idc_image_response($uO, $r2['rid'], $p2view);
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$vid('f'), (int)$M2['id']]);
t(throws(fn() => idc_approve($uO, $r2['rid'], ['confirm' => '1', 'days' => '30']), '/geändert/', 409) && $row($r2['rid'])['status'] === 'open' && is_file($p2), 'Fehler nach der Übernahme → Anfrage wieder offen, Bild bleibt');
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$vid('b'), (int)$M2['id']]);
// Rennen: Übernahme ist atomar
$R2x = $row($r2['rid']);
t(idc_claim($R2x) && !idc_claim($R2x), 'atomare Übernahme: nur der erste gewinnt');
t(throws(fn() => idc_withdraw($M2), '/schon bearbeitet/', 409) && is_file($p2) && $row($r2['rid'])['status'] === 'deciding', 'Zurückziehen während einer Entscheidung → 409, nichts doppelt gelöscht');
t(throws(fn() => idc_reject($uO, $r2['rid'], ['reason' => 'Ausweis abgelaufen']), '/nicht \(mehr\) offen/'), 'Ablehnen während einer Entscheidung → abgelehnt');
idc_release($R2x);
t($row($r2['rid'])['status'] === 'open' && idc_task() !== '' && $row($r2['rid'])['status'] === 'open', 'wieder freigegeben; Aufgabe lässt frische Anfragen in Ruhe');
$m = idc_reject($uO, $r2['rid'], ['reason' => 'Geburtsdatum geschwärzt – nicht prüfbar']);
$R2 = $row($r2['rid']);
t($R2['status'] === 'rejected' && $R2['reason'] === 'Geburtsdatum geschwärzt – nicht prüfbar' && $R2['file'] === '' && !is_file($p2) && !nx_verified18(nx_account($vid('b')) ?? []), 'Ablehnen: Grund gespeichert, Bild gelöscht, kein Verified 18+');
t($events('Ausweis-Prüfung: abgelehnt') === 1 && $adm('Ausweis-Prüfung: abgelehnt') === 1, 'Ablehnung im Ereignis- und Audit-Log (18+-markiert)');
$old = $db->query('SELECT action, detail, username, user_id FROM audit_log')->fetchAll(PDO::FETCH_ASSOC);
$leak = array_filter($old, fn($x) => stripos($x['action'] . ' ' . $x['detail'], 'Ausweis-Prüfung:') !== false || stripos($x['action'] . ' ' . $x['detail'], '18+ manuell') !== false || strpos($x['detail'], 'Nachweis per Upload') !== false || strpos($x['detail'], $vid('a')) !== false || strpos($x['detail'], 'Geburtsdatum geschwärzt') !== false || strpos($x['detail'], '#' . $r2['rid']) !== false);
$stars = array_filter($old, fn($x) => $x['action'] === '🔞 ***');
t(!$leak && count($stars) >= 5 && !array_filter($stars, fn($x) => $x['detail'] !== '' || $x['username'] !== '' || $x['user_id'] !== null), 'altes audit_log: nur „🔞 ***“ ohne Person, Konto oder Grund');
if ($inbox) t((int)$one('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND subject LIKE ?', [(int)$M2['id'], '%nicht bestätigt%']) === 1, 'Hinweis mit Grund an das Konto');

// ---------- Bremse ----------
t(idc_block_reason($M2) === '' || strpos(idc_block_reason($M2), '24 Stunden') !== false, 'nach Ablehnung neue Anfrage möglich (Bremse zählt)');
$db->prepare("INSERT INTO idcheck_requests (rid, user_id, vrc_id, created, status, decided_at) VALUES (?, ?, ?, ?, 'withdrawn', ?), (?, ?, ?, ?, 'withdrawn', ?)")
    ->execute([bin2hex(random_bytes(10)), (int)$M2['id'], $vid('b'), time() - 60, time(), bin2hex(random_bytes(10)), (int)$M2['id'], $vid('b'), time() - 50, time()]);
$rl();
t(throws(fn() => idc_submit($M2, $ok, $jpg), '/Höchstens 3 Anfragen in 24 Stunden/', 403), 'Bremse: höchstens 3 Anfragen in 24 Stunden');

// ---------- Ablauf nach 7 Tagen ----------
$rl();
$r3 = idc_submit($M3, $okv($M3), $img(), '203.0.113.73');
$p3 = DATA_DIR . '/idcheck/' . $row($r3['rid'])['file'];
$db->prepare('UPDATE idcheck_requests SET created = ? WHERE rid = ?')->execute([time() - 6 * 86400, $r3['rid']]);
idc_task();
t($row($r3['rid'])['status'] === 'open' && is_file($p3), 'nach 6 Tagen noch offen');
$db->prepare('UPDATE idcheck_requests SET created = ? WHERE rid = ?')->execute([time() - 7 * 86400 - 60, $r3['rid']]);
$stepup($O);
t(throws(fn() => idc_view_token($uO, $r3['rid']), '/abgelaufen/', 404), 'abgelaufene Anfrage: auch vor dem Lauf nicht mehr ansehbar');
$res = task_run('idcheck');
$R3 = $row($r3['rid']);
t($R3['status'] === 'expired' && $R3['file'] === '' && !is_file($p3) && strpos($R3['decided_by'], 'automatisch') === 0, 'nach 7 Tagen: automatisch gelöscht (Aufgabe „idcheck“)');
t(isset(TASKS['idcheck']) && TASKS['idcheck'][4] === true && TASKS['idcheck'][3] <= 1440, 'Aufgabe „idcheck“ standardmäßig an, mindestens täglich');
if ($inbox) t((int)$one('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND subject LIKE ?', [(int)$M3['id'], '%gelöscht%']) === 1, 'Hinweis an das Konto nach Ablauf');
// verwaiste Datei (Absturz zwischen Schreiben und Eintragen)
$orph = DATA_DIR . '/idcheck/' . bin2hex(random_bytes(20)) . '.bin'; file_put_contents($orph, 'x'); touch($orph, time() - 7200);
$fresh = DATA_DIR . '/idcheck/' . bin2hex(random_bytes(20)) . '.bin'; file_put_contents($fresh, 'y');
idc_task();
t(!is_file($orph) && is_file($fresh), 'verwaiste Dateien (älter als 1 Std.) werden entfernt, frische nicht');
@unlink($fresh);
$db->prepare('UPDATE idcheck_requests SET decided_at = ? WHERE rid = ?')->execute([time() - 91 * 86400, $r3['rid']]);
idc_task();
t($row($r3['rid']) === null && $row($r1['rid']) !== null, 'abgelaufene Einträge nach 90 Tagen ganz weg; Bestätigungen bleiben');

// ---------- Zurückziehen ----------
$rl();
$r3b = idc_submit($M3, $okv($M3), $img(), '203.0.113.73');
$p3b = DATA_DIR . '/idcheck/' . $row($r3b['rid'])['file'];
t(strpos(idc_withdraw($M3), 'gelöscht') !== false && $row($r3b['rid'])['status'] === 'withdrawn' && !is_file($p3b), 'Zurückziehen → Bild sofort gelöscht');
t(throws(fn() => idc_withdraw($M3), '/Keine offene/'), 'nichts mehr zum Zurückziehen');

// ---------- Server ausgelastet ----------
$GLOBALS['__upl_slot_tries'] = 0;
t(throws(fn() => idc_process_image($jpg), '/ausgelastet/', 503), 'kein Dekodier-Platz frei → 503 „bitte gleich noch einmal“');
unset($GLOBALS['__upl_slot_tries']);

// ---------- Datei fehlt / nicht lesbar ----------
$rl(); $r6 = idc_submit($M3, $okv($M3), $img(), '203.0.113.73');
$R6 = $row($r6['rid']); idc_wipe_file(DATA_DIR . '/idcheck/' . $R6['file']);
$stepup($O);
t(!idc_file_ok($R6), 'fehlende Datei erkannt');
$_GET['idc'] = $r6['rid']; ob_start(); admin_idc_view($uO); $hv = ob_get_clean(); unset($_GET['idc']);
t(strpos($hv, 'Ablehnen (Datei fehlt)') !== false && strpos($hv, 'idc_img') === false && strpos($hv, 'value="idc_approve"') === false, 'Zentrale: „Ablehnen (Datei fehlt)“ statt Bild/Bestätigen');
$_SESSION['idc_view'][$r6['rid']] = ['n' => hash('sha256', str_repeat('b', 32)), 'until' => time() + 60];
[$c, , $b] = idc_image_response($uO, $r6['rid'], str_repeat('b', 32));
t($c === 410 && strpos($b, 'Datei fehlt') !== false, 'Bild-Abruf bei fehlender Datei → 410 statt 500');
idc_reject($uO, $r6['rid'], ['reason' => 'Datei fehlt oder ist nicht lesbar – bitte neu hochladen']);
t($row($r6['rid'])['status'] === 'rejected', 'Ablehnen geht auch ohne Datei');

// ---------- Ablauf ohne laufenden Aufgabenplaner (gedrosselt beim Öffnen) ----------
$rl(); $db->prepare("DELETE FROM idcheck_requests WHERE user_id = ? AND status <> 'open'")->execute([(int)$M3['id']]);
$r7 = idc_submit($M3, $okv($M3), $img(), '203.0.113.73');
$db->prepare('UPDATE idcheck_requests SET created = ? WHERE rid = ?')->execute([time() - 8 * 86400, $r7['rid']]);
set_setting('idc_task_last', (string)time());
ob_start(); admin_idc_view($uO); ob_end_clean();
t($row($r7['rid'])['status'] === 'open', 'gedrosselt: innerhalb von 5 Minuten kein zweiter Lauf');
set_setting('idc_task_last', '0');
ob_start(); admin_idc_view($uO); ob_end_clean();
t($row($r7['rid'])['status'] === 'expired', 'Öffnen der Zentrale löscht abgelaufene Kopien (Aufgabenplaner ruht)');
t(strpos((string)file_get_contents(__DIR__ . '/../../alter18.php'), 'idc_task_maybe();') !== false, 'alter18.php ruft die gedrosselte Aufräum-Aufgabe auf');

// ---------- Aufbewahrung bestätigter Einträge ----------
$ins = $db->prepare("INSERT INTO idcheck_requests (rid, user_id, vrc_id, created, status, decided_at, decided_by, valid_until) VALUES (?, ?, ?, ?, 'approved', ?, 'Besitzerin (t)', ?)");
$ra = bin2hex(random_bytes(10)); $ins->execute([$ra, (int)$M3['id'], $vid('c'), time() - 200 * 86400, time() - 190 * 86400, time() - 91 * 86400]);
$rb = bin2hex(random_bytes(10)); $ins->execute([$rb, (int)$M3['id'], $vid('c'), time() - 9 * 86400, time() - 8 * 86400, 0]);
$rc = bin2hex(random_bytes(10)); $ins->execute([$rc, (int)$M3['id'], $vid('c'), time() - 9 * 86400, time() - 3 * 86400, 0]);
idc_task();
t($row($ra) === null, 'bestätigt: 90 Tage nach Ablauf der Freigabe gelöscht');
t($row($rb)['status'] === 'expired' && $row($rb)['reason'] === 'Geräte-Freigabe nicht erteilt' && $row($rc)['status'] === 'approved', 'Geräte-Freigabe nach 7 Tagen nicht erteilt → abgelaufen (jüngere bleiben)');
if ($inbox) t((int)$one('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND subject LIKE ?', [(int)$M3['id'], '%nicht eingetragen%']) === 1, 'Hinweis an das Konto: nicht eingetragen');

// ---------- Datenexport + Kontolöschung ----------
$rl();
$r4 = idc_submit($M4, $okv($M4), $img(), '203.0.113.74');
$p4 = DATA_DIR . '/idcheck/' . $row($r4['rid'])['file'];
$ex = me_export(user_load((int)$M4['id']));
$exj = json_encode($ex['age_id_check'] ?? null);
t(isset($ex['age_id_check'][0]) && $ex['age_id_check'][0]['status'] === 'open' && $ex['age_id_check'][0]['method'] === 'ausweis_upload' && $ex['age_id_check'][0]['image_stored'] === true
    && strpos($exj, '.bin') === false && strpos($exj, 'gcm:') === false, 'Datenexport: Ergebnis-Daten, ohne Datei/Schlüssel');
auth_start_session(user_load((int)$M4['id'])); current_user(true);
me_delete(user_load((int)$M4['id']), $M4['username'], $PW);
t(!is_file($p4) && $row($r4['rid']) === null && !user_load((int)$M4['id']), 'Kontolöschung: offene Kopie sofort gelöscht, Einträge weg');
auth_start_session($uO); current_user(true);
// ---------- Einwilligungs-Fassung: alte Anfragen öffnet nur die Besitzerin, neue auch ein RootAdmin ----------
require_once __DIR__ . '/../../inc/modules/age18acc.php';
acc18_apply($S, 30, 'Testfreigabe für den RootAdmin', 'Test');   // RootAdmin braucht eigenes Verified 18+ (adult_mod_ok)
$asRoot = function () use ($S, $uS) { auth_start_session($uS); current_user(true); test_2fa_session($S); return current_user(true); };
$asOwner = function () use ($O, $uO) { auth_start_session($uO); current_user(true); test_2fa_session($O); return current_user(true); };
$M5 = $mk('icold' . $sfx, $vid('7')); $M6 = $mk('icnew' . $sfx, $vid('8'));
$rl(); $old = idc_submit($M5, $okv($M5, ['consent_ver' => '1']), $img(), '203.0.113.75');
$rl(); $new = idc_submit($M6, $okv($M6, ['consent_ver' => (string)IDC_CONSENT_VER]), $img(), '203.0.113.76');
t(IDC_CONSENT_VER === 2 && (int)$row($old['rid'])['consent_ver'] === 0 && (int)$row($new['rid'])['consent_ver'] === 2, 'Fassung gespeichert: ohne/alte Angabe → 0, aktuelle → 2');
$uR = $asRoot();
t(idc_is_owner($uR) && !idc_real_owner($uR) && adult_mod_ok($uR), 'Testperson: wirksamer RootAdmin, nicht die Besitzerin');
$ref = $events('Ausweis-Prüfung: Zugriff abgelehnt');
t(throws(fn() => idc_view_token($uR, $old['rid']), '/früheren Einwilligung/', 403) && throws(fn() => vc_view_token($uR, $old['rid']), '/früheren Einwilligung/', 403), 'alte Fassung: RootAdmin bekommt keinen Ansichts-Link (Kopie und Video)');
t(throws(fn() => idc_approve($uR, $old['rid'], ['confirm' => '1', 'days' => '30']), '/früheren Einwilligung/', 403) && throws(fn() => vc_analyse_now($uR, $old['rid']), '/früheren Einwilligung/', 403), 'alte Fassung: RootAdmin kann weder bestätigen noch auswerten');
$n1 = str_repeat('b', 32);
$_SESSION['idc_view'][$old['rid']] = ['n' => hash('sha256', $n1), 'until' => time() + 60]; $_SESSION['vc_view'][$old['rid']] = ['n' => hash('sha256', $n1), 'until' => time() + 60];
[$c1, , $b1] = idc_image_response($uR, $old['rid'], $n1); [$c2, , $b2] = vc_image_response($uR, $old['rid'], $n1);
t($c1 === 403 && $c2 === 403 && strpos($b1 . $b2, "\xFF\xD8") === false, 'alte Fassung: auch mit gültigem Einmal-Link kein Bild (serverseitig)');
t($events('Ausweis-Prüfung: Zugriff abgelehnt') > $ref, 'Ablehnung protokolliert');
$_GET['idc'] = $old['rid']; ob_start(); admin_idc_view($uR); $hv = ob_get_clean();
t(strpos($hv, 'früheren Einwilligung') !== false && strpos($hv, 'idc_img') === false && strpos($hv, 'vc_img') === false && strpos($hv, 'value="idc_approve"') === false, 'Zentrale (RootAdmin, alte Fassung): nur Hinweis, kein Bild');
$_GET['idc'] = $new['rid']; ob_start(); admin_idc_view($uR); $hv = ob_get_clean(); unset($_GET['idc']);
t(strpos($hv, 'idc_img=' . $new['rid']) !== false && strpos($hv, 'value="idc_approve"') !== false, 'Zentrale (RootAdmin, neue Fassung): Ansicht mit Einmal-Link');
// ohne eigenes Verified 18+: auch in der neuen Fassung weder Kopie noch Video-Werte in der Ansicht (wie die Aktionen, adult_mod_ok)
$db->prepare("UPDATE age_manual_acc SET status = 'entzogen' WHERE user_id = ?")->execute([(int)$S]);
$_GET['idc'] = $new['rid']; ob_start(); admin_idc_view($uR); $hv = ob_get_clean(); unset($_GET['idc']);
t(!adult_mod_ok($uR) && strpos($hv, 'eigenem gültigem „Verified 18+“') !== false && strpos($hv, 'idc-video') === false && strpos($hv, 'idc_img=') === false && strpos($hv, 'value="idc_approve"') === false && strpos($hv, '#idc-view') === false,
    'Zentrale (RootAdmin ohne eigenes Verified 18+): keine Kopie, keine Video-Werte, nur Hinweis');
$db->prepare("UPDATE age_manual_acc SET status = 'aktiv' WHERE user_id = ?")->execute([(int)$S]);
$nn = idc_view_token($uR, $new['rid']); [$c] = idc_image_response($uR, $new['rid'], $nn);
t($c === 200, 'neue Fassung: RootAdmin sieht die Kopie');
$uO = $asOwner();
$nn = idc_view_token($uO, $old['rid']); [$c] = idc_image_response($uO, $old['rid'], $nn);
t($c === 200 && vc_view_token($uO, $old['rid']) !== '', 'alte Fassung: Besitzerin sieht Kopie und Video weiterhin');
$uR = $asRoot();
idc_approve($uR, $new['rid'], ['confirm' => '1', 'days' => '30']);
t($row($new['rid'])['status'] === 'approved' && strpos((string)$row($new['rid'])['decided_by'], 'RootAdmin (') === 0, 'RootAdmin bestätigt (neue Fassung): als RootAdmin festgehalten');
$uO = $asOwner();
idc_reject($uO, $old['rid'], ['reason' => 'Testlauf beendet']);
$a18p = (string)file_get_contents(__DIR__ . '/../../alter18.php');
t(strpos($a18p, 'name="consent_ver" value="<?php echo IDC_CONSENT_VER; ?>"') !== false && strpos($a18p, 'die Besitzerin oder ein RootAdmin sie <b>nur zur Altersprüfung</b>') !== false
    && !preg_match('/<b>nur die Besitzerin<\/b>|nach erneuter Anmeldung/', $a18p), 'alter18.php: neuer Einwilligungstext samt Fassung, keine „nur die Besitzerin“-Aussage');

$src = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(substr_count($src, 'konto_loeschen($u)') === 2 && str_contains((string)file_get_contents(__DIR__ . '/../../inc/modules/me.php'), 'konto_loeschen($u)') && str_contains((string)file_get_contents(__DIR__ . '/../../inc/modules/konto_loeschen.php'), "'idc_delete_user'"), 'Admin löscht Konto (einzeln + Sammelaktion) → Ausweis-Kopie mit weg');

// ---------- HTTP (eingebauter PHP-Server, gleiche Datenbank): angemeldet, CSRF, echter Upload, Bild-Abruf ----------
$root = realpath(__DIR__ . '/../..');
$cfg = $GLOBALS['__db_cfg'] ?? null;
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' define("VC_SOCK", ' . var_export(VC_SOCK, true) . '); define("VC_APACHE_CONF", ' . var_export(VC_APACHE_CONF, true) . ');'
    . ' $GLOBALS["__vc_transport"] = function ($p) { return "{\\"ok\\":false,\\"err\\":\\"intern\\"}"; };'   // Attrappe des Auswerte-Dienstes
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["alter18.php", "admin.php", "me.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = true): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; if ($csrf) $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => array_merge(['Origin: http://127.0.0.1:' . $port], $hdr)]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
try {
    $_SERVER['HTTP_HOST'] = '127.0.0.1:' . $port;
    $M5 = $mk('icmie' . $sfx, $vid('e'));
    $jarG = $tmp . '/jar_guest'; $jar5 = $tmp . '/jar_m5'; $jarO = $tmp . '/jar_o'; $jarA = $tmp . '/jar_a';
    $r = req('/alter18.php', $jarG);
    t($r['code'] === 302 && strpos($r['head'], 'Location: admin.php?next=alter18.php') !== false, 'HTTP: ohne Anmeldung → Weiterleitung zur Anmeldung');
    $up = tempnam(sys_get_temp_dir(), 'gnidcup'); file_put_contents($up, $img(1100, 700));   // Testbild außerhalb des geprüften Ordners
    $form = fn() => ['action' => 'submit', 'canvas' => '1', 'consent' => '1', 'own' => '1', 'bild' => new CURLFile($up, 'image/jpeg', 'ausweis-kopie.jpg')];
    // 🎥 Pflicht-Video: Aufgabe über action=vc_task (JSON) holen, dann Einzelbilder mitschicken
    $vtask = function (string $jar) { $r = req('/alter18.php', $jar, ['action' => 'vc_task'], ['Accept: application/json']); $j = json_decode($r['body'], true); return (string)($j['task']['id'] ?? ''); };
    $formV = fn(string $tid, bool $consent = true) => $form() + ['vc' => '1', 'vc_task' => $tid, 'vc_frames' => json_encode($frames())] + ($consent ? ['vc_consent' => '1'] : []);
    $r = req('/alter18.php', $jarG, $form(), ['Accept: application/json']);
    t($r['code'] >= 300 && !glob(DATA_DIR . '/idcheck/*.bin'), 'HTTP: Upload ohne Anmeldung → abgelehnt, nichts gespeichert');
    req('/__testlogin/' . (int)$M5['id'], $jar5);
    $r = req('/alter18.php', $jar5);
    t($r['code'] === 200 && strpos($r['body'], 'id="a18-form"') !== false && stripos($r['head'], 'Cache-Control: no-store') !== false && strpos($r['body'], 'name="_csrf"') !== false, 'HTTP: angemeldet → Seite mit Formular (CSRF-Feld, no-store)');
    $r = req('/alter18.php', $jar5, $form(), ['Accept: application/json'], false);
    t($r['code'] === 403 && !glob(DATA_DIR . '/idcheck/*.bin'), 'HTTP: Upload ohne CSRF-Token → 403, nichts gespeichert');
    $f = $form(); unset($f['consent']);
    $r = req('/alter18.php', $jar5, $f, ['Accept: application/json']);
    t($r['code'] === 400 && strpos($r['body'], 'willige') !== false && !glob(DATA_DIR . '/idcheck/*.bin'), 'HTTP: ohne Einwilligung → 400');
    $rl();
    $r = req('/alter18.php', $jar5, $form(), ['Accept: application/json']);
    t($r['code'] === 400 && strpos($r['body'], 'Video ist Pflicht') !== false && !glob(DATA_DIR . '/idcheck/*.bin'), 'HTTP: Upload ohne Video → 400 „Video ist Pflicht“, nichts gespeichert');
    $rl(); $tid = $vtask($jar5);
    $r = req('/alter18.php', $jar5, $formV($tid, false), ['Accept: application/json']);
    t(preg_match('/^[0-9a-f]{32}$/', $tid) === 1 && $r['code'] === 400 && strpos($r['body'], 'Art. 9') !== false && !glob(DATA_DIR . '/idcheck/*.bin'), 'HTTP: Video ohne eigene Einwilligung (Art. 9) → 400, nichts gespeichert');
    set_setting('vc_off', '1');
    $r = req('/alter18.php', $jar5);
    t(strpos($r['body'], 'id="a18-form"') === false && strpos($r['body'], 'Ausweis-Prüfung gerade nicht verfügbar – bitte später oder über VRChat') !== false && strpos($r['body'], 'me.php?tab=age#age') !== false, 'HTTP: Dienst aus → kein Formular, klare Meldung + Weg über VRChat');
    $r = req('/alter18.php', $jar5, $form(), ['Accept: application/json']);
    t($r['code'] === 503 && strpos($r['body'], 'gerade nicht verfügbar') !== false && !glob(DATA_DIR . '/idcheck/*.bin'), 'HTTP: Dienst aus → Upload 503');
    set_setting('vc_off', '0');
    $rl(); $tid = $vtask($jar5);
    $r = req('/alter18.php', $jar5, $formV($tid), ['Accept: application/json']);
    $j = json_decode($r['body'], true);
    $R5 = idc_open_for((int)$M5['id']);
    $V5 = $R5 ? vc_for_request((int)$R5['id']) : null;
    t($r['code'] === 200 && !empty($j['ok']) && $R5 && is_file(DATA_DIR . '/idcheck/' . $R5['file']) && $V5 && (string)$V5['file'] !== '' && $scan() === [], 'HTTP: echter Upload (multipart) mit Video → verschlüsselt gespeichert, kein Klartext im Datenordner');
    $r = req('/alter18.php', $jar5);
    t(strpos($r['body'], 'wartet auf die Prüfung') !== false && strpos($r['body'], 'value="withdraw"') !== false && strpos($r['body'], 'id="a18-form"') === false, 'HTTP: Seite zeigt offene Anfrage + Zurückziehen (statt Formular)');
    // Mein Bereich: zwei gleichwertige Knöpfe + Stand der offenen Ausweis-Anfrage
    $r = req('/me.php?tab=age', $jar5);
    t(preg_match('/<button class="btn btn-gold me-age-btn">18\+ über VRChat bestätigen<\/button><a class="btn me-age-btn" href="alter18\.php">/u', $r['body']) === 1 && substr_count($r['body'], 'btn-gold me-age-btn') === 1 && strpos($r['body'], 'Ausweis-Anfrage vom') !== false && strpos($r['body'], '<b>offen</b>') !== false,
        'HTTP Mein Bereich: VRChat-Knopf als einzige Hauptaktion (Gold), Ausweis-Knopf zweitrangig daneben, Stand „offen“');
    // nicht verbunden: Karte „VRChat verbinden“ als Hauptaktion statt Formular, Info-Karten bleiben
    $jarN = $tmp . '/jar_nv'; req('/__testlogin/' . (int)$NV['id'], $jarN);
    $r = req('/alter18.php', $jarN);
    $pm = strpos($r['body'], 'id="a18-main"'); $pw = strpos($r['body'], '<h2>Wozu?</h2>');
    t(strpos($r['body'], 'id="a18-form"') === false && strpos($r['body'], '<a class="btn btn-gold a18-big" href="nexus.php">VRChat verbinden</a>') !== false && $pm !== false && $pw !== false && $pm < $pw && strpos($r['body'], 'Ehrlich gesagt') !== false,
        'HTTP ohne VRChat: Karte „VRChat verbinden“ als Hauptaktion oben, Info-Karten weiter sichtbar');
    t(strpos($r['body'], 'data-preview') === false && strpos(req('/alter18.php?vorschau=1', $jarN)['body'], 'data-preview') === false, 'HTTP: ?vorschau=1 für normale Konten wirkungslos');
    $r = req('/alter18.php?vorschau=zu', $jarN);
    t(strpos($r['body'], 'Hinweis: ' . IDC_CLOSED) === false && strpos($r['body'], ' Vorschau') === false, 'HTTP: ?vorschau=zu für normale Konten wirkungslos (kein falscher „geschlossen“-Hinweis)');
    $r = req('/me.php?tab=age', $jarN);
    t(strpos($r['body'], 'Über VRChat') !== false && strpos($r['body'], 'Per Ausweis mit Video') !== false && strpos($r['body'], '<a class="btn btn-gold me-age-btn" href="nexus.php">VRChat verbinden</a>') !== false && strpos($r['body'], 'href="alter18.php"') === false,
        'HTTP Mein Bereich ohne VRChat: beide Wege erklärt, Hauptaktion „VRChat verbinden“');
    // Bild-Abruf: weiterer Admin, Besitzerin ohne/mit Step-up
    req('/__testlogin/' . $A2, $jarA);
    $r = req('/admin.php?idc_img=' . $R5['rid'] . '&n=' . str_repeat('a', 32), $jarA);
    t($r['code'] === 403 && strpos($r['body'], "\xFF\xD8") === false && stripos($r['head'], 'no-store') !== false, 'HTTP: weiterer Admin → Bild 403');
    $r = req('/admin.php?tab=idcheck', $jarA);
    t(strpos($r['body'], 'idc_img') === false && strpos($r['body'], 'Ausweis-Prüfung</') === false, 'HTTP: weiterer Admin sieht den Bereich nicht');
    $r = req('/admin.php?idc_img=' . $R5['rid'] . '&n=' . str_repeat('a', 32), $jarG);
    t($r['code'] !== 200 || strpos($r['body'], "\xFF\xD8") === false, 'HTTP: Gast → kein Bild');
    $r = req('/alter18.php?vorschau=1', $jarA);
    t($r['code'] === 200 && strpos($r['body'], 'data-preview') === false && strpos($r['body'], ' Vorschau') === false, 'HTTP: Vorschau nicht für weitere Admins');
    req('/__testlogin/' . $O, $jarO);
    $r = req('/admin.php?idc_img=' . $R5['rid'] . '&n=' . str_repeat('a', 32), $jarO);
    t($r['code'] === 403, 'HTTP: Besitzerin ohne Step-up → 403');
    // 👁 Vorschau nur für die Besitzerin – auch ohne verbundenes VRChat-Konto, alles sichtbar, Hochladen aus
    $r = req('/alter18.php?vorschau=1', $jarO);
    t($r['code'] === 200 && empty(vrc_account($O)) && preg_match('/<form [^>]*id="a18-form"[^>]*data-preview="1"/', $r['body']) === 1 && strpos($r['body'], ' Vorschau') !== false && strpos($r['body'], 'id="a18-vc"') !== false
        && strpos($r['body'], 'data-moves=') !== false && strpos($r['body'], 'Hochladen (in der Vorschau aus)') !== false && stripos($r['head'], 'camera=(self)') !== false,
        'HTTP: Besitzerin → Vorschau mit Formular + Video-Teil, Hinweis „Vorschau“, Hochladen aus (ohne VRChat-Konto)');
    t(strpos(req('/alter18.php?vorschau=vrchat', $jarO)['body'], 'VRChat verbinden</a>') !== false && strpos(req('/alter18.php?vorschau=zu', $jarO)['body'], 'Ausweis-Prüfung gerade nicht verfügbar</h2>') !== false, 'HTTP: Vorschau-Varianten „ohne VRChat“ und „Weg geschlossen“');
    $n0 = (int)$one('SELECT COUNT(*) FROM idcheck_vctask');
    t(strpos(req('/alter18.php?vorschau=1', $jarO)['body'], 'vc_task') === false && (int)$one('SELECT COUNT(*) FROM idcheck_vctask') === $n0, 'HTTP: Vorschau holt keine Aufgabe und zählt nichts');
    $r = req('/admin.php?tab=idcheck', $jarO);
    t(strpos($r['body'], 'href="alter18.php?vorschau=1"') !== false && strpos($r['body'], 'Formular-Vorschau') !== false, 'HTTP Zentrale: Link „Formular-Vorschau“ für die Besitzerin');
    auth_account_clear((string)$uO['username']); $db->exec('DELETE FROM login_attempts'); set_setting('totp_last_' . $O, '0');   // nur Test: Code-Sperre gegen Wiederverwendung zurücksetzen
    $rs = req('/admin.php', $jarO, http_build_query(['tab' => 'idcheck', 'action' => 'idc_stepup', 'password' => $PW, 'code' => totp_code($SECRET, intdiv(time(), 30))]));
    $r = req('/admin.php?tab=idcheck&idc=' . $R5['rid'], $jarO);
    $hasImg = preg_match('/src="admin\.php\?idc_img=' . $R5['rid'] . '&amp;n=([0-9a-f]{32})"/', $r['body'], $mm) === 1;
    t($hasImg && strpos($r['body'], 'value="idc_approve"') !== false, 'HTTP: Besitzerin nach Step-up → Ansicht mit Einmal-Link');
    $r = req('/admin.php?idc_img=' . $R5['rid'] . '&n=' . ($mm[1] ?? ''), $jarO);
    t($r['code'] === 200 && strncmp($r['body'], "\xFF\xD8\xFF", 3) === 0 && stripos($r['head'], 'Cache-Control: no-store') !== false && stripos($r['head'], 'X-Content-Type-Options: nosniff') !== false
        && stripos($r['head'], "Content-Security-Policy: default-src 'none'; sandbox") !== false && stripos($r['head'], 'Content-Type: image/jpeg') !== false, 'HTTP: Bild 200 mit no-store/nosniff/CSP sandbox');
    $r = req('/admin.php?idc_img=' . $R5['rid'] . '&n=' . ($mm[1] ?? ''), $jarO);
    t($r['code'] === 403, 'HTTP: derselbe Link ein zweites Mal → 403');
    $r = req('/admin.php', $jarO, http_build_query(['tab' => 'idcheck', 'action' => 'idc_reject', 'rid' => $R5['rid'], 'reason' => 'Testlauf – bitte erneut versuchen']));
    t(idc_row($R5['rid'])['status'] === 'rejected' && !glob(DATA_DIR . '/idcheck/*.bin'), 'HTTP: Ablehnen über die Zentrale → Bild gelöscht');
} finally { proc_terminate($proc); @unlink($up ?? ''); }

// ---------- Seite alter18.php (Aufbau) ----------
$page = (string)file_get_contents(__DIR__ . '/../../alter18.php');
t(strpos($page, "if (!\$uid) { header('Location: admin.php?next=") !== false && preg_match('/if \(\$isPost\) \{\s*guard_post\(\);/', $page) === 1, 'nur angemeldet; POST nur mit guard_post (gleiche Herkunft + CSRF-Token)');
t(preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $page) === 0 && strpos($page, 'onclick=') === false, 'kein Inline-Skript');
t(preg_match('/<input type="file" id="a18-file"[^>]*>/', $page, $fm) === 1 && strpos($fm[0], 'name=') === false, 'Dateifeld ohne name – das Original wird nie mitgeschickt');
t(strpos($page, '<noscript>') !== false && preg_match('/<form [^>]*id="a18-form"[^>]*\bhidden\b/', $page) === 1, 'ohne JavaScript: Formular verborgen + Hinweis');
t(strpos($page, 'name="consent"') !== false && strpos($page, '§ 20 PAuswG') !== false && strpos($page, 'kein</b> von der KJM') !== false && strpos($page, 'EU-Wallet') !== false && strpos($page, 'freiwillig') !== false, 'Einwilligung, § 20 PAuswG, ehrlicher KJM-Hinweis, andere Wege');
t(strpos($page, 'sz-xl') !== false && strpos($page, 'sz-m') !== false && strpos((string)file_get_contents(__DIR__ . '/../../assets/css/alter18.css'), 'repeat(4,minmax(0,1fr))') !== false, '4-Spalten-Raster mit sz-*');
// Aufbau: Hauptaktion (Formular bzw. Karte) vor den Info-Karten; zwei sz-m-Spalten in einem XL-Block, beide gleich hoch (keine Lücke)
$iSplit = strpos($page, '<div class="a18-split sz-xl">'); $iForm = strpos($page, 'id="a18-form"'); $iConn = strpos($page, 'Zuerst: VRChat verbinden'); $iEcho = strpos($page, "if (\$mode !== 'form') echo \$info['wozu'] . \$info['ehrlich'];");
t($iSplit !== false && $iForm > $iSplit && $iConn > $iSplit && $iEcho > $iForm && strpos($page, "echo (\$mode === 'form' ? \$info['wozu'] . \$info['ehrlich'] : '') . \$info['gespeichert'] . \$info['sogehts'];") !== false,
    'Hauptaktion (Formular / VRChat verbinden) zuerst (Handy oben); ohne Formular zwei Info-Karten links darunter, sonst alle rechts');
$css = (string)file_get_contents(__DIR__ . '/../../assets/css/alter18.css');
t(strpos($page, '<div class="a18-split sz-xl">') !== false && substr_count($page, '<div class="a18-col sz-m') === 2 && strpos($page, '<div class="a18-col sz-m a18-colmain">') < strpos($page, '<div class="a18-col sz-m a18-colinfo">')
    && strpos($css, '.a18-split{display:grid;grid-template-columns:repeat(4,minmax(0,1fr))') !== false && strpos($css, 'align-items:stretch') !== false && strpos($css, '.a18-col>:last-child{flex-grow:1}') !== false,
    'Raster: Hauptaktion links (sz-m), Info-Karten rechts (sz-m), beide Spalten gleich hoch – keine Lücke');
preg_match_all('/class="a18-card (sz-[a-z]+)/', $page, $cm);
t(!array_diff($cm[1], ['sz-xl']) && preg_match('/<form class="a18-card a18-tool a18-main" id="a18-form"/', $page) === 1, 'keine einzelne Karte am Ende, die ein Loch lässt (außer Kopf/Hinweisen nur Karten in den zwei Spalten)');
foreach (['Wozu?', 'Ehrlich gesagt', 'Was wird gespeichert – und wann gelöscht?', 'So geht’s'] as $hd) $ok4 = ($ok4 ?? true) && strpos($page, '<h2>' . $hd . '</h2>') !== false;
t($ok4 && strpos($page, 'Das Video ist Pflicht.') !== false && strpos($page, 'Optional') === false && strpos($page, 'ohne Video hoch') === false, 'Info-Karten vollständig, Texte: Video ist Pflicht (kein „optional“ mehr)');
t(preg_match('/name="vc_consent"[^>]*required/', $page) === 1 && preg_match('/name="consent"[^>]*required/', $page) === 1 && strpos($page, '§ 20 PAuswG') < strpos($page, 'Art. 9 Abs. 2 lit. a'), 'zwei getrennte, ausdrückliche Einwilligungen (Kopie § 20 PAuswG, Video Art. 9)');
t(preg_match('/\$preview = in_array\(\$pv, \[[^\]]+\], true\) && idc_is_owner\(\$me\);/', $page) === 1 && strpos($page, "\$pv = \$isPost ? '' :") !== false, 'Vorschau nur für die Besitzerin (nx_age_is_owner) und nie bei POST');
$js = (string)file_get_contents(__DIR__ . '/../../assets/js/alter18.js');
t(strpos($js, 'send.disabled = preview || !on || busy || !vc.frames;') !== false && strpos($js, "if (preview) { stat.textContent") !== false && strpos($js, 'if (preview) j = { ok: true, task: demoTask() };') !== false, 'Browser: Hochladen erst mit Video; Vorschau sendet nichts (Aufgabe nur lokal)');
t(strpos($js, "toBlob") !== false && strpos($js, "fd.append('bild'") !== false && strpos($js, 'fillRect(r.x, r.y, r.w, r.h)') !== false && strpos($js, 'data-mark') !== false, 'Browser: Canvas schwärzt, Wasserzeichen, nur Canvas-Bild wird gesendet');
t(in_array('alter18.php', PAGE_IGNORE, true), 'Seite steht nicht im öffentlichen Menü');
$ds = (string)file_get_contents(__DIR__ . '/../../datenschutz.php');
t(strpos($ds, 'ohne Video wird keine Kopie angenommen') !== false && strpos($ds, 'Ausweis-Prüfung gerade nicht verfügbar – bitte später oder über VRChat') !== false && strpos($ds, 'Ohne Video läuft die Prüfung genauso') === false, 'Datenschutz #ausweis: Video ist Pflicht, Weg geschlossen ohne Dienst');
t(strpos($ds, 'id="ausweis"') !== false && strpos($ds, 'nie auf der Festplatte') === false && strpos($ds, 'Zwischendatei beim Hochladen') !== false && strpos($page, 'Zwischendatei beim Hochladen') !== false, 'Datenschutz-Text ergänzt, ehrlich zur Zwischendatei');
t(strpos((string)file_get_contents(__DIR__ . '/../../server/module/04-web.sh'), 'location ^~ /data/ { return 404; }') !== false, 'nginx liefert data/ nie aus (Verteidigung in der Tiefe)');
t(strpos((string)file_get_contents(__DIR__ . '/../../server/libexec/ghostnode-backup.sh'), '--exclude=data/idcheck') !== false, 'Ausweis-Kopien nicht im Server-Backup');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
