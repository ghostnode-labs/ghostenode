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
$rows = function (int $u) use ($nc): array { $s = $nc->prepare('SELECT vrc_id, snapshot, user_id FROM gid_merges WHERE user_id = ? OR (user_id = 0 AND gn_id = ?)'); $s->execute([$u, 'gn_' . $u]); return $s->fetchAll(PDO::FETCH_ASSOC); };   // gelöschte Konten: user_id = 0, alte gn_id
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
t(count(array_filter($r, fn($x) => (int)$x['user_id'] !== 0)) === 0, 'mit Sperre: behaltene Zeilen tragen user_id = 0 (keiner neuen Konto-Nummer zuordenbar)');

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

// ---------- 7. GhostNode-Bann (bans.php) zählt ebenfalls ----------
$gban = function (string $kind, string $value) use ($db): int {
    $db->prepare("INSERT INTO bans (label, category, reason, kind, start_at, state, created) VALUES ('Test', 'other', 'Testgrund', 'perm', ?, 'active', ?)")->execute([time(), time()]);
    $id = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, ?, ?, ?)')->execute([$id, $kind, $value, time()]);
    return $id;
};
$h = $mk('h'); $K[$h] = 'h'; $vh = $vid('1'); $link($h, $vh);
$bh = $gban('user', (string)$h);
t(gid_person_sanctioned('gn_' . $h), 'GhostNode-Bann am Konto zählt als Sperre');
$del($h);
t(count($rows($h)) >= 1 && in_array('gn_' . $h, nc_person_ids($vh), true), 'GhostNode-Bann (Konto): Zuordnung bleibt nach dem Löschen');
gid_orphans_cron();
t(count($rows($h)) >= 1, 'GhostNode-Bann aktiv: Aufgabe lässt die Zuordnung stehen');
$db->prepare("UPDATE bans SET state = 'lifted' WHERE id = ?")->execute([$bh]);
gid_orphans_cron();
t(count($rows($h)) === 0, 'GhostNode-Bann aufgehoben: Aufgabe entfernt die Zuordnung');
$i = $mk('i'); $K[$i] = 'i'; $vi = $vid('2'); $link($i, $vi);
$bi = $gban('vrc', $vi);
$del($i);
t(count($rows($i)) >= 1, 'GhostNode-Bann an der VRChat-ID: Zuordnung bleibt');
$db->prepare("UPDATE bans SET state = 'lifted' WHERE id = ?")->execute([$bi]);
gid_orphans_cron();
t(count($rows($i)) === 0, 'GhostNode-Bann (VRChat-ID) aufgehoben: Zuordnung weg');

// ---------- 8. Konto-Nummer neu vergeben (MySQL AUTO_INCREMENT nach Neustart, Umzug) ----------
$g = $mk('g'); $K[$g] = 'g'; $vg = $vid('3'); $link($g, $vg); $seed($g, $vg);
nc_mod($M, 'ban', ['vrc_id' => $vg, 'note' => 'Reuse']);
$del($g);
t(user_load($g) === null && count($rows($g)) >= 1, 'Vorbereitung: Konto gelöscht, Zuordnung (Sperre) bleibt');
$db->prepare('INSERT INTO users (id, username, display_name, password_hash, role_id) VALUES (?, ?, ?, ?, ?)')->execute([$g, 'gdneu' . $tag, 'Neu', password_hash($PW, PASSWORD_DEFAULT), $rUse]);
t(!in_array($vg, nc_person_ids('gn_' . $g), true), 'neues Konto mit gleicher Nummer erbt die alte VRChat-Zuordnung nicht');
t(!in_array('gn_' . $g, nc_person_ids($vg), true) && (int)nc_sanction($vg)['banned'] === 1, 'alte VRChat-ID bleibt gesperrt, zeigt aber nicht auf das neue Konto');
t((int)nc_sanction('gn_' . $g)['banned'] === 0 && !nc_person_banned('gn_' . $g), 'neues Konto ist nicht mitgesperrt');
$exn = me_export(user_load($g));
t(empty($exn['ghostid_links']), 'Export des neuen Kontos enthält nichts vom gelöschten');
gid_orphans_cron();
t(count($rows($g)) >= 1, 'Aufgabe: Sperre der gelöschten Person aktiv → Zuordnung bleibt (trotz neu vergebener Nummer)');
nc_mod($M, 'unban', ['vrc_id' => $vg]);
gid_orphans_cron();
$q = $nc->prepare('SELECT COUNT(*) FROM gid_merges WHERE user_id = 0 AND gn_id = ?'); $q->execute(['gn_' . $g]);
t((int)$q->fetchColumn() === 0, 'Sperre aufgehoben: Aufgabe entfernt die Zuordnung der gelöschten Person');

// ---------- 9. Altbestand: Zeilen eines schon gelöschten Kontos ohne user_id = 0 ----------
$j = $mk('j'); $vj = $vid('4'); $seed($j, $vj); $db->prepare('DELETE FROM users WHERE id = ?')->execute([$j]);
$k2 = $mk('k'); $vk = $vid('5'); $seed($k2, $vk); nx_account_ensure($vk, 'K', 'test'); nx_db()->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$vk]); $db->prepare('DELETE FROM users WHERE id = ?')->execute([$k2]);
gid_orphans_cron();
$q = $nc->prepare('SELECT user_id, snapshot FROM gid_merges WHERE gn_id = ?');
$q->execute(['gn_' . $j]); $rj = $q->fetchAll(PDO::FETCH_ASSOC);
$q->execute(['gn_' . $k2]); $rk = $q->fetchAll(PDO::FETCH_ASSOC);
t(!$rj && $rk && (int)$rk[0]['user_id'] === 0 && strpos((string)$rk[0]['snapshot'], 'privat') === false, 'Altbestand: ohne Sperre gelöscht, mit Sperre auf user_id = 0 und ohne snapshot');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
exit($fails ? 1 : 0);
