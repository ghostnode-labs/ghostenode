<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Profilbilder im Webmail (inc/modules/mailavatar.php, avatar-mail.php) – nur Testdaten.
 *   php tools/tests/mailavatar_test.php          (SQLite im Wegwerf-Ordner)
 *   php my.php tools/tests/mailavatar_test.php   (lokales Test-MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmav-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/mailavatar.php';
require_once __DIR__ . '/../../inc/core/accounts.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function serve(array $q, array $srv = []): array {
    [$c, $h, $b] = mav_response($q, $srv);
    $l = []; foreach ($h as $k => $v) $l[] = $k . ': ' . $v;
    return [$c, $l, $b];
}
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "== Webmail-Profilbilder ($engine)\n";
$db = site_db();
av_schema();
$tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name, color) VALUES (?, ?)')->execute(['MavT' . $tag, '#ff8800']); $role = (int)$db->lastInsertId();
$A = auth_create('mva' . $tag, 'Test-Passwort-123!', $role, 'Anna Mail');
$B = auth_create('mvb' . $tag, 'Test-Passwort-123!', $role, 'Bea Mail');
$C = auth_create('mvc' . $tag, 'Test-Passwort-123!', $role, 'Cora Mail');
$D = auth_create('mvd' . $tag, 'Test-Passwort-123!', $role, 'Dora Mail');
set_setting('mail_domain', 'example.org');
$put = fn(int $u, string $a, int $s) => $db->prepare('INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (?, ?, ?, 1, 1)')->execute([$u, $a, $s]);
$put($A, "anna$tag@example.org", 1);
$put($B, "bea$tag@example.org", 2);
$put($C, "cora$tag@example.org", 0);          // gesperrt
$put($D, "dora$tag@other.example", 1);        // andere Domain
mav_map(true); av_rows(true);

// ---------- Zuordnung ----------
$hA = md5("anna$tag@example.org");
t(mav_hash("  Anna$tag@Example.ORG ") === $hA, 'Hash: Kleinschreibung + Leerzeichen wie bei Gravatar');
t(mav_uid($hA) === $A, 'Hash eines Postfachs (Stand 1) → Konto');
t(mav_uid(md5("bea$tag@example.org")) === $B, 'Stand 2 (nur Empfang) zählt auch');
t(mav_uid(md5("cora$tag@example.org")) === 0, 'gesperrtes Postfach (Stand 0) → kein Bild');
t(mav_uid(md5("dora$tag@other.example")) === 0, 'Adresse außerhalb der Haupt-Domain → kein Bild');
t(mav_uid(md5('irgendwer@gmail.com')) === 0 && mav_uid('xyz') === 0 && mav_uid(strtoupper($hA)) === 0 && mav_uid('') === 0, 'fremde Adresse, kaputter/großgeschriebener Hash → 0');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]); mav_map(true);
t(mav_uid($hA) === 0, 'deaktiviertes Konto → kein Bild');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]); mav_map(true);
set_setting('mail_domain', ''); mav_map(true);
t(mav_uid($hA) === 0, 'ohne Mail-Domain (Mailserver aus) → nichts');
set_setting('mail_domain', 'example.org'); mav_map(true);

// ---------- Auslieferung ----------
[$st, $h, $b] = serve(['h' => $hA, 's' => '48']);
$hs = implode("\n", $h);
t($st === 200 && stripos($hs, 'Content-Type: image/png') !== false && getimagesizefromstring($b)[0] === 64, 'Postfach → Profilbild (Geistling) 64 px PNG');
t(stripos($hs, 'Cache-Control: public, max-age=3600') !== false && stripos($hs, 'ETag:') !== false, 'kurze Zwischenspeicherung + ETag');
t(stripos($hs, 'Set-Cookie') === false && !str_contains(file_get_contents(__DIR__ . '/../../avatar-mail.php'), 'session_start') && stripos($hs, "default-src 'none'") !== false && stripos($hs, 'nosniff') !== false, 'kein Cookie, CSP, nosniff');
preg_match('/ETag: (".*")/i', $hs, $m);
[$st2] = serve(['h' => $hA, 's' => '48'], ['HTTP_IF_NONE_MATCH' => $m[1] ?? '']);
t($st2 === 304, 'If-None-Match → 304');
[$stw, $hw] = serve(['h' => $hA, 's' => '120'], ['HTTP_ACCEPT' => 'image/webp,*/*']);
t($stw === 200 && stripos(implode("\n", $hw), 'image/webp') !== false, 'Größe 120 → 128, WebP wenn der Browser es kann');
// eigenes Bild
$im = imagecreatetruecolor(300, 300); imagefill($im, 0, 0, imagecolorallocate($im, 10, 200, 40)); ob_start(); imagepng($im); $png = (string)ob_get_clean();
$ua = user_load($A);
av_set_bytes($A, $png, 'upload', null, $ua); av_rows(true);
[$st3, $h3, $b3] = serve(['h' => $hA, 's' => '64']);
$img = imagecreatefromstring($b3); $c = imagecolorat($img, 32, 32);
t($st3 === 200 && (($c >> 8) & 255) > 150 && (($c >> 16) & 255) < 60, 'eigenes Bild des Kontos wird ausgeliefert (grün)');
// unbekannt
[$s4, $h4, $b4] = serve(['h' => md5('wer@gmail.com')]);
[$s5, $h5, $b5] = serve(['h' => md5("cora$tag@example.org"), 'd' => '404']);
t($s4 === 404 && $s5 === 404 && $b4 === $b5, 'unbekannt und gesperrt: gleiche 404-Antwort (kein Hinweis, ob es die Adresse gibt)');
[$s6, $h6, $b6] = serve(['h' => md5('wer@gmail.com'), 'd' => 'mm']);
[$s7, $h7, $b7] = serve(['h' => md5("cora$tag@example.org"), 'd' => 'mm']);
t($s6 === 200 && $b6 === $b7 && str_contains($b6, '<svg') && stripos(implode("\n", $h6), 'image/svg+xml') !== false, 'd≠404: für alle Unbekannten dasselbe neutrale Bild');
[$s8] = serve(['h' => '../../etc/passwd']);
t($s8 === 404, 'Pfad statt Hash → 404');
t(!preg_match('/curl_init|fsockopen|stream_socket_client|file_get_contents\\(\\s*[\'\"]https?:/', file_get_contents(__DIR__ . '/../../avatar-mail.php') . file_get_contents(__DIR__ . '/../../inc/modules/mailavatar.php')), 'Endpunkt fragt nie nach außen (kein gravatar.com)');

echo "\n$n Prüfungen, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
