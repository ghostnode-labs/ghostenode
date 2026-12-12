<?php
/**
 * Tests für 9.9 Poster-Verwaltung in der App (inc/modules/posters_app.php, client.php poster_*) – nur Testdaten.
 *   php tools/tests/posters_app_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/posters_app_test.php          (gegen ein lokales Test-MySQL/MariaDB)
 * Prüft vor allem: die App bekommt nie mehr Rechte als das Konto auf der Webseite hat.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpsa-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/posters_app.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); } catch (Throwable $e) { return $e->getMessage() ?: '!'; } return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = ps_db(); $sdb = site_db();
$tag = bin2hex(random_bytes(3));
set_setting('ps_quota_mb', '0'); set_setting('ps_groups', '1');
$mkrole = function (string $name, array $perms) use ($sdb, $tag) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rEd = $mkrole('PaEd', ['posters.view', 'posters.upload', 'posters.edit', 'vrcx.access']); $rView = $mkrole('PaView', ['posters.view', 'vrcx.access']); $rNone = $mkrole('PaNone', ['vrcx.access']); $rMan = $mkrole('PaMan', ['posters.manage', 'posters.edit', 'posters.upload', 'posters.view', 'vrcx.access']);
$U = ['own' => auth_create('pao' . $tag, 'Test-Passwort-123!', $rEd, 'Owner'), 'view' => auth_create('pav' . $tag, 'Test-Passwort-123!', $rView, 'Viewer'), 'none' => auth_create('pan' . $tag, 'Test-Passwort-123!', $rNone, 'Nobody'),
      'other' => auth_create('pax' . $tag, 'Test-Passwort-123!', $rEd, 'Other'), 'man' => auth_create('pam' . $tag, 'Test-Passwort-123!', $rMan, 'Manager')];
$user = fn(string $k) => user_load($U[$k]);
$t0 = time();
$mk = function (string $slug, int $owner, string $vis, string $mode = 'fixed') use ($db, $t0, $tag) { $db->prepare('INSERT INTO slots (slug, title, owner, visibility, mode, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$slug . $tag, 'Slot ' . $slug, $owner, $vis, $mode, $t0, $t0]); return (int)$db->lastInsertId(); };
$sMine = $mk('mine', $U['own'], 'private'); $sPub = $mk('pub', $U['other'], 'public'); $sPriv = $mk('priv', $U['other'], 'private'); $sShared = $mk('shared', $U['other'], 'private');
$db->prepare('INSERT INTO slot_acl (slot_id, user_id, level) VALUES (?, ?, ?)')->execute([$sShared, $U['own'], 'edit']);
$png = function (int $r) { $im = imagecreatetruecolor(64, 32); imagefill($im, 0, 0, imagecolorallocate($im, $r, 90, 140)); ob_start(); imagepng($im); return (string)ob_get_clean(); };
$i1 = ps_image_add(ps_slot($sMine), $png(10), 'upload', ['owner' => $U['own'], 'title' => 'Abend']);
$i2 = ps_image_add(ps_slot($sMine), $png(200), 'upload', ['owner' => $U['own'], 'title' => 'Party']);
$iO = ps_image_add(ps_slot($sPriv), $png(99), 'upload', ['owner' => $U['other'], 'title' => 'Geheim']);

// ---------- Liste ----------
$mine = array_column(psa_list($user('own')), 'id');
t(in_array($sMine, $mine, true) && in_array($sShared, $mine, true) && !in_array($sPriv, $mine, true) && !in_array($sPub, $mine, true), 'Liste „meine“: eigene und mit Bearbeiten-Recht freigegebene, keine fremden/öffentlichen');
$all = array_column(psa_list($user('own'), 'all'), 'id');
t(in_array($sPub, $all, true) && !in_array($sPriv, $all, true), 'Liste „alle“: öffentliche dazu, private fremde nie');
t(psa_list($user('none')) === [] && !in_array($sPriv, array_column(psa_list($user('none'), 'all'), 'id'), true), 'Konto ohne Poster-Rechte: nichts Privates');
t(in_array($sPriv, array_column(psa_list($user('man')), 'id'), true), 'Verwalten-Recht (posters.manage) sieht alle');
$row = psa_list($user('own'))[0];
t(!array_intersect(['token_hash', 'owner', 'ftp', 'cache_s', 'bg', 'format', 'tw', 'th'], array_keys($row)), 'Liste enthält nur App-Felder (kein Token, keine Interna)');
t(!isset($GLOBALS['__ps_acting']), 'Konto-Umschaltung (ps_act_as) wird nach dem Aufruf zurückgesetzt');

// ---------- Details ----------
$g = psa_get($user('own'), $sMine);
t(count($g['images']) === 2 && $g['slot']['level'] === 'manage' && !isset($g['images'][0]['source_url']), 'Details: Bilder, Stufe, keine Quell-Adressen');
t(str_contains(err(fn() => psa_get($user('own'), $sPriv)), 'nicht gefunden'), 'fremder privater Slot: nicht gefunden (nicht „verboten“)');
t(err(fn() => psa_get($user('view'), $sPub)) === '' && psa_get($user('view'), $sPub)['slot']['level'] === 'view', 'öffentlicher Slot: nur Ansehen');

// ---------- Bearbeiten ----------
$bg0 = ps_slot($sMine)['bg'];
$s = psa_slot_save($user('own'), $sMine, ['title' => 'Neuer <b>Titel</b>', 'mode' => 'rotate', 'interval_min' => 99999, 'note' => 'Notiz', 'enabled' => '0', 'slug' => 'gehackt', 'visibility' => 'public', 'owner' => $U['view'], 'bg' => '#123456', 'tw' => 5]);
$r = ps_slot($sMine);
t($s['title'] === 'Neuer <b>Titel</b>' && $r['mode'] === 'rotate' && (int)$r['interval_min'] === 10080 && (int)$r['enabled'] === 0 && $r['note'] === 'Notiz', 'Slot: Titel, Modus, Intervall (begrenzt), Notiz, an/aus gespeichert');
t($r['slug'] === 'mine' . $tag && $r['visibility'] === 'private' && (int)$r['owner'] === $U['own'] && $r['bg'] === $bg0 && (int)$r['tw'] === 0, 'Slot: Adresse, Sichtbarkeit, Besitz, Farbe, Größe lassen sich über die App NICHT ändern');
t(str_contains(err(fn() => psa_slot_save($user('view'), $sPub, ['title' => 'x'])), 'Recht'), 'Nur-Ansehen-Konto kann nichts ändern');
t(str_contains(err(fn() => psa_slot_save($user('none'), $sMine, ['title' => 'x'])), 'nicht gefunden'), 'fremdes Konto: Slot nicht gefunden');
t(str_contains(err(fn() => psa_slot_save($user('own'), $sPriv, ['title' => 'x'])), 'nicht gefunden'), 'fremder privater Slot nicht änderbar');
psa_slot_save($user('own'), $sShared, ['title' => 'Mit Freigabe']);
t(ps_slot($sShared)['title'] === 'Mit Freigabe', 'Freigabe „Bearbeiten“ gilt auch über die App');
t(err(fn() => psa_slot_save($user('own'), $sMine, ['title' => ['x'], 'mode' => 'bogus'])) === '' && ps_slot($sMine)['mode'] === 'rotate', 'ungültige Werte werden ignoriert');
$im = psa_image_save($user('own'), $i1['id'], ['title' => 'Abend 2', 'enabled' => '1', 'source_url' => 'http://intern/', 'visibility' => 'public', 'live' => '1']);
t($im['title'] === 'Abend 2' && ps_image($i1['id'])['source_url'] === '' && ps_image($i1['id'])['visibility'] === 'inherit', 'Bild: Titel/aktiv änderbar, Quelle/Sichtbarkeit nicht');
t(str_contains(err(fn() => psa_image_save($user('own'), $iO['id'], ['title' => 'x'])), 'nicht'), 'fremdes Bild nicht änderbar');
t(str_contains(err(fn() => psa_image_save($user('view'), $i1['id'], ['title' => 'x'])), 'nicht'), 'Nur-Ansehen-Konto: Bild nicht änderbar');

// ---------- Zeitplan ----------
$a = date('Y-m-d H:i', time() + 3600); $b = date('Y-m-d H:i', time() + 7200);
$p = psa_plan($user('own'), $sMine, $i2['id'], $a, $b, true);
t($p['start_at'] > time() && $p['end_at'] > $p['start_at'] && $p['mode'] === 'schedule', 'Zeitplan gesetzt, Modus „Nach Zeitplan“');
t(str_contains(err(fn() => psa_plan($user('own'), $sMine, $i2['id'], $b, $a, false)), 'nach'), 'Zeitplan: Ende vor Beginn abgelehnt');
t(str_contains(err(fn() => psa_plan($user('own'), $sMine, $i2['id'], 'kein Datum', '', false)), 'lesbar'), 'Zeitplan: unlesbares Datum abgelehnt');
t(err(fn() => psa_plan($user('own'), $sMine, $iO['id'], $a, $b, false)) !== '', 'Zeitplan: Bild gehört nicht zum Slot');
t(err(fn() => psa_plan($user('view'), $sPub, 1, $a, $b, true)) !== '', 'Nur-Ansehen-Konto: kein Zeitplan');
psa_plan($user('own'), $sMine, $i2['id'], '', '', false);
t(ps_image($i2['id'])['start_at'] == 0 && ps_image($i2['id'])['end_at'] == 0, 'Zeitplan zurücknehmen (leer)');
psa_activate($user('own'), $sMine, $i2['id']);
t((int)ps_slot($sMine)['active_image'] === $i2['id'] && err(fn() => psa_activate($user('own'), $sMine, $iO['id'])) !== '' && err(fn() => psa_activate($user('view'), $sPub, 1)) !== '', 'Aktives Bild wechseln – nur mit Recht, nur Bilder des Slots');

// ---------- Anbindung in client.php ----------
$cl = (string)file_get_contents(__DIR__ . '/../../client.php');
foreach (['poster_list', 'poster_get', 'poster_slot_save', 'poster_image_save', 'poster_plan', 'poster_activate'] as $a) t(str_contains($cl, "case '" . $a . "'"), 'client.php: ' . $a);
t(str_contains($cl, "posters_app.php") && !str_contains($cl, 'ps_slot_create') && !str_contains($cl, 'ps_slot_delete') && !str_contains($cl, 'ps_acl_set'), 'client.php: kein Anlegen/Löschen/Freigaben über die App');
$pp = (string)file_get_contents(__DIR__ . '/../../inc/modules/posters.php');
t(!preg_match('/\bcurrent_user\(\)/', preg_replace('/function ps_user\(\).*\n/', '', $pp)), 'posters.php fragt das Konto nur noch über ps_user() ab');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
