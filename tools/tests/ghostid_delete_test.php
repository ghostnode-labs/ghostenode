<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Datenschutz beim Löschen eines Kontos (gid_forget_user, gid_orphans_cron, me_export) – ohne Sperre weg, mit Sperre bleibt nur die Zuordnung,
 * nach Ablauf der Sperre räumt die Aufgabe auf, Umgehung (löschen + neu mit gleicher VRChat-ID) bleibt gesperrt, fremde Konten bleiben unberührt.
 * Nur Attrappen: Wegwerf-Ordner, Test-Konten, erfundene VRChat-IDs – kein Netz.
 *   php tools/tests/ghostid_delete_test.php        (SQLite)      php tools/ci/my.php tools/tests/ghostid_delete_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngiddel-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/community_rooms.php';
require_once $root . '/inc/modules/me.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nc = nc_db();
set_setting('discord_nsfw_off', '');
$tag = bin2hex(random_bytes(3));
$PW = 'Test-Passwort-123!';
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, 0, 12);
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['DelUse' . $tag]); $rUse = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rUse, 'community.use']);
$mk = fn(string $k) => auth_create('gd' . $k . $tag, $PW, $rUse, 'Del ' . $k);
$link = fn(int $u, string $v) => vrc_save_account($u, ['id' => $v, 'displayName' => 'VR'], ['auth' => 'x']);
$rows = function (int $u) use ($nc): array { $s = $nc->prepare('SELECT vrc_id, snapshot FROM gid_merges WHERE user_id = ?'); $s->execute([$u]); return $s->fetchAll(PDO::FETCH_ASSOC); };
$del = fn(int $u) => me_delete(user_load($u), 'gd' . ($GLOBALS['K'][$u] ?? '') . $GLOBALS['tag'], $GLOBALS['PW']);
$K = [];
$M = ['vrc_id' => $vid('7'), '_mod' => true, '_nsfw' => false];
$snap = '{"gn_posts":[{"text":"privat"}]}';
$seed = function (int $u, string $v) use ($nc, $snap) {   // Zusammenführung mit personenbezogenem snapshot, dazu vrc_last
    nc_gid_merges_schema();
    $nc->prepare('INSERT INTO gid_merges (user_id, gn_id, vrc_id, at, snapshot) VALUES (?, ?, ?, ?, ?)')->execute([$u, 'gn_' . $u, $v, time(), $snap]);
};

// ---------- 1. Ohne Sperre: Zuordnung + vrc_last weg ----------
$a = $mk('a'); $K[$a] = 'a'; $va = $vid('a');
$link($a, $va); $seed($a, $va);
t(setting('vrc_last_' . $a) === $va && count($rows($a)) >= 1, 'Vorbereitung: vrc_last und gid_merges vorhanden');
$del($a);
t(count($rows($a)) === 0, 'ohne Sperre: gid_merges des Kontos gelöscht');
t(setting('vrc_last_' . $a) === '', 'ohne Sperre: vrc_last entfernt');

// ---------- 2. Mit Sperre: nur Zuordnung bleibt, snapshot leer ----------
$b = $mk('b'); $K[$b] = 'b'; $vb = $vid('b');
$link($b, $vb); $seed($b, $vb);
nc_mod($M, 'ban', ['vrc_id' => $vb, 'note' => 'Test']);
$del($b);
$r = $rows($b);
t(count($r) >= 1 && strtolower($r[0]['vrc_id']) === strtolower($vb), 'mit Sperre: Zuordnung Konto ↔ VRChat-ID bleibt');
$allEmpty = true; foreach ($r as $x) if (strpos((string)$x['snapshot'], 'privat') !== false) $allEmpty = false;
t($allEmpty && !preg_match('/gn_posts/', json_encode($r)), 'mit Sperre: snapshot enthält keine Daten mehr');
t(setting('vrc_last_' . $b) === '', 'mit Sperre: vrc_last entfernt');
t(in_array('gn_' . $b, nc_person_ids($vb), true), 'Zuordnung wirkt weiter (gn_<Konto> gehört zur VRChat-ID)');

// ---------- 3. Umgehung: neu anlegen mit gleicher VRChat-ID während der Sperre ----------
$b2 = $mk('b2'); $K[$b2] = 'b2';
$link($b2, $vb);
t(nc_person_banned($vb) || (int)nc_sanction($vb)['banned'] === 1, 'Umgehung: Neuanlegen mit gleicher VRChat-ID bleibt gesperrt');
t((int)nc_sanction('gn_' . $b)['banned'] === 1, 'Umgehung: auch die alte gn_-Kennung bleibt gesperrt');

// ---------- 4. Nur eigene Daten: fremdes Konto unberührt ----------
$c = $mk('c'); $K[$c] = 'c'; $vc = $vid('c'); $link($c, $vc); $seed($c, $vc);
$d = $mk('d'); $K[$d] = 'd'; $vd = $vid('d'); $link($d, $vd); $seed($d, $vd);
$del($c);
t(count($rows($c)) === 0 && count($rows($d)) >= 1 && setting('vrc_last_' . $d) === $vd, 'fremde Konten bleiben unberührt');

// ---------- 5. Sperre abgelaufen + Aufgabe → Zuordnung weg ----------
t(gid_orphans_cron() === 0 && count($rows($b)) >= 1, 'Aufgabe: Sperre aktiv → Zuordnung bleibt');
$e = $mk('e'); $K[$e] = 'e'; $ve = $vid('e'); $link($e, $ve);
nc_mod($M, 'mute', ['vrc_id' => $ve, 'hours' => 1]);
$del($e);
t(count($rows($e)) >= 1, 'Auszeit aktiv: Zuordnung bleibt');
$nc->prepare('UPDATE comm_sanctions SET mute_until = ? WHERE vrc_id = ?')->execute([time() - 10, $ve]);
gid_orphans_cron();
t(count($rows($e)) === 0, 'Auszeit abgelaufen + Aufgabe: Zuordnung entfernt');
t(count($rows($d)) >= 1, 'Aufgabe: bestehendes Konto bleibt unberührt');
// Bann aufheben → Aufgabe räumt auf; zweiter Lauf ändert nichts (idempotent)
nc_mod($M, 'unban', ['vrc_id' => $vb]);
$n1 = gid_orphans_cron(); $n2 = gid_orphans_cron();
t(count($rows($b)) === 0 && $n1 >= 1 && $n2 === 0, 'Sperre aufgehoben + Aufgabe: Zuordnung weg, idempotent');

// ---------- 6. Auskunft/Export ----------
$f = $mk('f'); $vf = $vid('f'); $link($f, $vf); $seed($f, $vf);
$ex = me_export(user_load($f));
t(isset($ex['ghostid_links']) && count($ex['ghostid_links']) >= 1 && $ex['ghostid_links'][0]['vrc_id'] === $vf, 'Export enthält die gid_merges-Zeilen des eigenen Kontos');
t(!str_contains(json_encode($ex['ghostid_links']), $vd), 'Export enthält nichts fremdes');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
exit($fails ? 1 : 0);
