<?php
require_once __DIR__ . '/_2fa.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Bilder gelöschter Community-Beiträge (gesperrt, Datei weg, außer ein anderer Beitrag/ein Profil verwendet sie), Aufbewahrung bei offener
 * Meldung, Entwürfe, Aufräumen des Altbestands, Kopfzeilen – und: über Meldungen zu eigenen Beiträgen entscheidet jemand anderes.
 *   php tools/tests/community_media_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/community_media_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gncmedia-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true);
define('DATA_DIR', $tmp . '/data'); define('SV_DIR', $tmp . '/sv'); define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.73'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
$root = dirname(__DIR__, 2);
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/tasks.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusweb.php';
require_once $root . '/inc/modules/rooms.php';
require_once $root . '/inc/modules/gwfeed.php';
require_once $root . '/inc/modules/gwfmod.php';
require_once $root . '/inc/modules/gcqueer.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/admin/nexus_cadm.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $rx = ''): bool { try { $f(); } catch (Error $e) { return false; } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema(); $v = nc_db(); gq_schema(); rm_public_pids(); gwf_schema();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('nc_media_clean_since', '0'); set_setting('nc_media_clean_pos', '');
if (db_is_mysql()) { foreach (['comm_posts', 'comm_media', 'comm_reports', 'comm_profiles', 'comm_sanctions', 'warn_log'] as $tb) $v->exec('DELETE FROM ' . $tb); foreach (['gwf_reports', 'gwf_hidden'] as $tb) $db->exec('DELETE FROM ' . $tb); }

$tag = bin2hex(random_bytes(3));
$owner = auth_account(); if (!$owner) { auth_create('cmown' . $tag, 'Test-Passwort-123!', 1, 'Besitzerin'); $owner = auth_account(); }
$vid = fn(string $c) => 'usr_' . substr(md5($c . $tag), 0, 8) . '-1111-2222-3333-444444444444';
$U = ['own' => (int)$owner['id']]; foreach (['anna', 'bea', 'modi', 'modx'] as $k) $U[$k] = auth_create('cm' . $k . $tag, 'Test-Passwort-123!', 2);
foreach ($U as $k => $id) {
    $v->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$id, $vid($k), 'VR ' . $k, '', time()]);
    $v->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 1, 0)")->execute([$vid($k), 'VR ' . $k, time(), time()]);
}
$as = function (string $k) use ($U): void { unset($_SESSION['auth']); test_2fa_session($U[$k]); current_user(true); };
// „W“ = Person mit Freigabe für 18+, „M“ = dazu Moderation mit 18+-Recht (die Tore selbst prüft mod_tor_test)
$W = fn(string $k) => ['vrc_id' => $vid($k), '_mod' => false, '_nsfw' => true, '_mod18' => false, '_uid' => $U[$k]];
$M = fn(string $k) => ['_mod' => true, '_mod18' => true] + $W($k);
$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
$media = function (string $k, string $rating = 'sfw', int $age = 100, string $status = 'ok') use ($v, $gif, $vid): string {
    $id = bin2hex(random_bytes(12)); file_put_contents(nc_dir() . '/' . $id . '.bin', $gif);
    $v->prepare("INSERT INTO comm_media (id, owner, mime, size, rating, status, created) VALUES (?, ?, 'image/gif', ?, ?, ?, ?)")->execute([$id, $vid($k), strlen($gif), $rating, $status, time() - $age]);
    return $id;
};
$post = function (string $k, array $m, string $rating = 'sfw', int $parent = 0, int $room = 0, string $status = 'visible') use ($v, $vid): int {
    $v->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, ?, 'Text', ?, ?, ?, 0, ?, '', ?, '')")->execute([$vid($k), $rating, json_encode($m), $parent, time(), $status, $room]);
    return (int)$v->lastInsertId();
};
$report = function (int $pid, string $by, string $reason = 'Testgrund') use ($v, $vid): int { $v->prepare("INSERT INTO comm_reports (post_id, reporter, reason, created, status, resolver, result, prio) VALUES (?, ?, ?, ?, 'open', '', '', 0)")->execute([$pid, $vid($by), $reason, time()]); return (int)$v->lastInsertId(); };
$file = fn(string $m) => is_file(nc_dir() . '/' . $m . '.bin');
$sees = function (string $m, array $who): bool { try { return nc_media_get($who, $m)[0] === 'image/gif'; } catch (NcError $e) { return false; } };
$nobody = fn(string $m) => !$sees($m, $W('anna')) && !$sees($m, $W('bea')) && !$sees($m, $M('modi')) && !$sees($m, ['vrc_id' => 'web', '_mod' => true, '_nsfw' => true, '_mod18' => true]);
$gone = fn(string $m) => $nobody($m) && !$file($m) && nc_media_row($m)['status'] === 'rejected';
$one = function (string $sql, array $a = []) use ($v): string { $st = $v->prepare($sql); $st->execute($a); $x = (string)$st->fetchColumn(); $st->closeCursor(); return $x; };
$as('anna');

// ---------- 1. Löschen auf jedem Weg ----------
foreach (['sfw', 'nsfw'] as $r) {
    $m = $media('anna', $r, 5 * 86400); $p = $post('anna', [$m], $r);
    t($sees($m, $W('anna')) && $sees($m, $W('bea')), "[$engine] $r: Bild eines vorhandenen Beitrags ist abrufbar");
    $as('anna'); nc_delete($W('anna'), $p);
    t($gone($m), "$r: selbst gelöscht → für niemanden abrufbar, Datei weg");
    t(err(fn() => nc_create($W('anna'), ['text' => 'x', 'media' => [$m], 'rating' => $r]), '/Unbekanntes Bild/'), "$r: … und nicht wieder verwendbar");
}
$m = $media('anna'); $p = $post('anna', [$m]); $report($p, 'bea'); $as('modi'); nc_mod($M('modi'), 'delete', ['id' => $p]);
t($gone($m), 'von der Moderation gelöscht (mit Community-Meldung): Bild weg');
t(err(fn() => nc_mod($M('modi'), 'media_ok', ['media' => $m]), '/nicht gefunden/') && nc_media_row($m)['status'] === 'rejected', '… und nicht wieder freizugeben');
$m = $media('bea'); $p = $post('anna', []); $a = $post('bea', [$m], 'sfw', $p); $as('bea'); nc_delete($W('bea'), $a);
t($gone($m), 'gelöschte Antwort: Bild weg');
$m = $media('anna'); $p = $post('anna', [$m]); rm_delete_vrc($vid('anna'));
t($gone($m), 'alle eigenen Nachrichten gelöscht: Bild weg');
$v->prepare("INSERT INTO comm_rooms (space_id, name, slug) VALUES (?, 'x', ?)")->execute([987001, 'r' . $tag]); $rid = (int)$v->lastInsertId();
$m = $media('anna'); $post('anna', [$m], 'sfw', 0, $rid); $m2 = $media('anna'); $post('anna', [$m2]);
rm_space_gone(987001);
t($gone($m) && $sees($m2, $W('bea')) && $file($m2), 'Raum gelöscht: seine Bilder weg, andere bleiben');
$v->prepare('INSERT INTO comm_profiles (vrc_id, avatar, banner) VALUES (?, ?, ?)')->execute([$vid('modx'), $x1 = $media('modx'), $x2 = $media('modx')]);
t($sees($x1, $W('bea')) && $sees($x2, $W('bea')), 'Profilbild und Banner sind abrufbar');
$as('own'); admin_nexus_cadm('web:test', ['do' => 'profile_reset', 'vrc_id' => $vid('modx'), 'parts' => ['images']]);
t($gone($x1) && $gone($x2), 'Profilbilder von der Verwaltung zurückgesetzt: weg');

// ---------- 2. Noch verwendet / Profil / Entwurf ----------
$m = $media('anna', 'sfw', 5 * 86400); $p1 = $post('anna', [$m]); $p2 = $post('anna', [$m]);
nc_delete($W('anna'), $p1); t($sees($m, $W('bea')) && $file($m), 'Bild in zwei Beiträgen: nach dem ersten Löschen noch da');
nc_delete($W('anna'), $p2); t($gone($m), '… nach dem zweiten weg');
$m = $media('anna', 'sfw', 5 * 86400); $v->prepare('INSERT INTO comm_profiles (vrc_id, avatar) VALUES (?, ?)')->execute([$vid('anna'), $m]); $p = $post('anna', [$m]);
nc_delete($W('anna'), $p); t($sees($m, $W('bea')) && $file($m), 'Bild ist zugleich Profilbild: bleibt');
$m = $media('anna');
t($sees($m, $W('anna')) && !$sees($m, $W('bea')) && !$sees($m, $M('modi')), 'frisch hochgeladen, noch ohne Beitrag: nur für die Person selbst');
$mp = $media('anna', 'nsfw', 100, 'pending'); t($sees($mp, $W('anna')) && !$sees($mp, $W('bea')) && $sees($mp, $M('modi')), '… wartet es auf die Freigabe, sieht es auch die Moderation');
$as('anna'); $r = nc_create($W('anna'), ['text' => 'neu', 'media' => [$m]]);
t((int)$r['post']['id'] > 0 && $sees($m, $W('bea')), 'Entwurf lässt sich posten und ist dann sichtbar');
$old = $media('anna', 'sfw', NC_DRAFT_SECONDS + 100);
t($nobody($old) && $file($old) && err(fn() => nc_create($W('anna'), ['text' => 'x', 'media' => [$old]]), '/Unbekanntes Bild/'), 'Altbestand (kein Beitrag mehr dazu): sofort gesperrt, Datei noch da');
$rej = $media('anna', 'sfw', 100, 'rejected'); nc_profile_save($W('anna'), ['bio' => 'neu', 'avatar' => $rej]);
t($one('SELECT avatar FROM comm_profiles WHERE vrc_id = ?', [$vid('anna')]) === '' && $one('SELECT bio FROM comm_profiles WHERE vrc_id = ?', [$vid('anna')]) === 'neu', 'Profil mit gesperrtem Bild: gespeichert, ohne das Bild');

// ---------- 3. Aufbewahrung bei offener Meldung hat Vorrang ----------
$m = $media('anna', 'nsfw', 5 * 86400); $p = $post('anna', [$m], 'nsfw');
$db->prepare("INSERT INTO gwf_reports (src, ref, author_uid, reporter_uid, reason, note, created, status) VALUES ('comm', ?, ?, ?, 'minor', '', ?, 'open')")->execute([(string)$p, $U['anna'], $U['bea'], time()]);
$as('anna'); nc_delete($W('anna'), $p);
t($nobody($m) && nc_media_row($m)['status'] === 'rejected' && $file($m) && nc_post_row($p)['status'] === 'deleted', 'offener Fall: gesperrt, die Datei bleibt nach der bestehenden Regel');
$as('modi'); t(err(fn() => nc_mod($M('modi'), 'unhide', ['id' => $p]), '/nicht gefunden/') && err(fn() => nc_mod($M('modi'), 'approve', ['id' => $p]), '/nicht gefunden/') && nc_post_row($p)['status'] === 'deleted' && nc_media_row($m)['status'] === 'rejected', '… ein gelöschter Beitrag wird nicht wieder sichtbar');
$held = $m; $heldPost = $p;

// ---------- 4. Altbestand aufräumen ----------
$now = time(); $draft = $media('bea', 'sfw', 3600); $live = $media('bea', 'sfw', 40 * 86400); $post('bea', [$live]); $prof = $media('bea', 'sfw', 40 * 86400); $v->prepare('INSERT INTO comm_profiles (vrc_id, banner) VALUES (?, ?)')->execute([$vid('bea'), $prof]);
$hid = $media('bea', 'sfw', 40 * 86400); $post('bea', [$hid], 'sfw', 0, 0, 'hidden');
$dead = []; for ($i = 0; $i < 5; $i++) { $dead[] = $d = $media('bea', 'sfw', 40 * 86400); touch(nc_dir() . '/' . $d . '.bin', $now - 40 * 86400); }
$run = function (int $at, int $step) use ($v): array { $s = [0, 0]; for ($i = 0; $i < 60; $i++) { $r = nc_media_cleanup($step, $at); $s[0] += $r[0]; $s[1] += $r[1]; if (setting('nc_media_clean_pos', '') === '') break; } return $s; };
$first = nc_media_cleanup(2, $now); t(array_sum($first) <= 2 && setting('nc_media_clean_pos', '') !== '', 'kleine Schritte: höchstens so viele wie vorgegeben, der nächste Lauf macht weiter');
$run($now, 2); $alive = fn() => $file($live) && $file($prof) && $file($hid) && $file($held) && $sees($live, $W('anna')) && $sees($prof, $W('anna'));
t(count(array_filter($dead, $file)) === 5 && count(array_filter($dead, fn($d) => nc_media_row($d)['status'] === 'rejected')) === 5 && nc_media_row($draft)['status'] === 'ok' && $alive(), 'erster Durchgang: nur gesperrt, keine Datei gelöscht; Entwurf und Verwendetes unberührt');
t($run($now, 2) === [0, 0], 'zweiter Durchgang: nichts zu tun');
t($run($now + NC_MEDIA_KEEP - 60, 3)[1] === 0 && count(array_filter($dead, $file)) === 5, 'vor Ablauf von 14 Tagen: keine Datei gelöscht');
$r = $run($now + NC_MEDIA_KEEP + 60, 3);
t($r[1] >= 5 && !array_filter($dead, $file) && !$file($old) && $alive(), 'nach 14 Tagen: Dateien weg; offener Fall, Verwendetes, Verborgenes und Profil bleiben');
t($run($now + NC_MEDIA_KEEP + 60, 3)[1] === 0, '… noch einmal: nichts mehr');
$txt = task_run('nexuschat'); t(is_string($txt) && preg_match('/Bilder: \d+ gesperrt, \d+ gelöscht$/', $txt) === 1, 'Aufgabe läuft und nennt nur Zahlen');

// ---------- 5. Konto löschen ----------
$m = $media('modx', 'sfw', 5 * 86400); $post('modx', [$m]); kl_community(['cids' => [$vid('modx')], 'uid' => $U['modx']]);
t($nobody($m) && !$file($m), 'Konto gelöscht: Bilder weg');

// ---------- 6. Meldungen über eigene Beiträge entscheidet jemand anderes ----------
$m = $media('modi'); $p = $post('modi', [$m]); $rep = $report($p, 'bea', 'GRUND-EIGEN'); $q0 = $post('bea', []); $rep2 = $report($q0, 'anna', 'GRUND-FREMD');
nw_log('web:x', 'Mod: Beitrag ausgeblendet', $vid('modi'), '#' . $p . ' – NOTIZ-EIGEN'); nw_log('web:x', 'Mod: Beitrag ausgeblendet', $vid('bea'), '#' . $q0 . ' – NOTIZ-FREMD'); nw_log('web:x', 'Mod: Bild freigegeben', $vid('modi'), $m); nw_log('web:x', 'Mod: Meldung erledigt', '', '#' . $rep);
$as('modi'); $q = json_encode(nc_mod_queue($M('modi')), JSON_UNESCAPED_UNICODE);
t(!str_contains($q, 'GRUND-EIGEN') && str_contains($q, 'GRUND-FREMD'), 'Liste: die Meldung über sich selbst fehlt, andere sind da');
t(!str_contains($q, 'NOTIZ-EIGEN') && !str_contains($q, $m) && !str_contains($q, '"#' . $rep . '"') && str_contains($q, 'NOTIZ-FREMD'), 'Protokoll: ohne die Zeilen dazu');
$w = json_encode(nw_admin_data(true)['log'], JSON_UNESCAPED_UNICODE); $w2 = json_encode(nw_admin($vid('modi'), 'admin_list', [])['log'], JSON_UNESCAPED_UNICODE);
t(!str_contains($w, 'NOTIZ-EIGEN') && str_contains($w, 'NOTIZ-FREMD') && !str_contains($w2, 'NOTIZ-EIGEN') && str_contains($w2, 'NOTIZ-FREMD'), '… auch im Protokoll der Warnliste');
$rs = fn(int $id) => $one('SELECT status FROM comm_reports WHERE id = ?', [$id]);
t(err(fn() => nc_mod($M('modi'), 'resolve', ['report' => $rep]), '/^Meldung nicht gefunden/') && err(fn() => nc_mod($M('modi'), 'resolve', ['report' => 999999]), '/^Meldung nicht gefunden/') && $rs($rep) === 'open', 'erledigen: wie bei einer unbekannten Nummer');
nc_mod($M('modi'), 'hide', ['id' => $p]);
t($rs($rep) === 'open' && err(fn() => nc_mod($M('modi'), 'unhide', ['id' => $p])) && err(fn() => nc_mod($M('modi'), 'approve', ['id' => $p])) && nc_post_row($p)['status'] === 'hidden', 'selbst ausblenden schließt die Meldung nicht, wieder zeigen kann es nur jemand anderes');
$as('own'); $q = json_encode(nc_mod_queue($M('own')), JSON_UNESCAPED_UNICODE); t(str_contains($q, 'GRUND-EIGEN') && str_contains($q, 'NOTIZ-EIGEN') && str_contains($q, 'GRUND-FREMD'), 'andere Berechtigte sehen alles');
$gn = $post('own', []); $rep3 = $report($gn, 'bea', 'GRUND-OWNER'); t(str_contains(json_encode(nc_mod_queue($M('own')), JSON_UNESCAPED_UNICODE), 'GRUND-OWNER'), 'Besitzerin: ausgenommen');
nc_mod($M('own'), 'resolve', ['report' => $rep]); t($rs($rep) === 'done', '… und kann erledigen');
$as('modi'); nc_mod($M('modi'), 'resolve', ['report' => $rep2]); t($rs($rep2) === 'done', 'fremde Meldung erledigen geht wie bisher');

// ---------- 7. Kopfzeilen ----------
unset($_SERVER['HTTP_IF_NONE_MATCH']); t(nc_media_headers($m, 'image/gif', 'sfw') === false, 'erste Anfrage: Bild senden');
$_SERVER['HTTP_IF_NONE_MATCH'] = '"' . $m . '"'; t(nc_media_headers($m, 'image/gif', 'sfw') === true && nc_media_headers($m, 'image/gif', 'nsfw') === false, 'Rückfrage: unverändert (304) nur für jugendfreie Bilder'); http_response_code(200);
foreach (['nexus.php', 'community.php'] as $f) t(preg_match('/nc_media_get\([^\n]+\n[^\n]*\n\s*if \(!nc_media_headers\(/', (string)file_get_contents($root . '/' . $f)) === 1, $f . ': Kopfzeilen erst nach der Zugriffsprüfung');
t(!preg_match("/case 'media':[\s\S]{0,700}max-age/", (string)file_get_contents($root . '/ap.php')), 'ap.php: Bilder nicht zwischenspeichern');

$out = (string)ob_get_clean(); echo $out; rmrf($tmp);
echo $fails ? "\n✖ $fails von $n Tests fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n";
exit($fails ? 1 : 0);
