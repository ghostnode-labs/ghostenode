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
require_once $root . '/inc/admin/logs_tab.php';
require_once $root . '/inc/modules/admindev.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $rx = ''): bool { try { $f(); } catch (Error $e) { return false; } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema(); $v = nc_db(); gq_schema(); rm_public_pids(); gwf_schema();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('nc_media_clean_since', '0'); set_setting('nc_media_clean_pos', '');
if (db_is_mysql()) { foreach (['comm_posts', 'comm_media', 'comm_reports', 'comm_profiles', 'comm_sanctions', 'comm_audit', 'warn_log', 'accounts', 'nexus_accounts'] as $tb) $v->exec('DELETE FROM ' . $tb); foreach (['gwf_reports', 'gwf_hidden'] as $tb) $db->exec('DELETE FROM ' . $tb); }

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
$locked = fn(string $m) => $nobody($m) && $file($m) && nc_media_row($m)['status'] === 'rejected';   // für niemanden abrufbar, Datei zurückgehalten
$noted = fn(string $m): int => count(array_filter($db->query("SELECT detail FROM event_log WHERE action = '" . LOG_ROOT_ACTION . "'")->fetchAll(PDO::FETCH_COLUMN), fn($d) => $d === nc_media_blocks($m)));
$BAD = '/Unbekanntes Bild|vor über zwei Tagen/';
$gone = fn(string $m) => $nobody($m) && !$file($m) && nc_media_row($m)['status'] === 'rejected';
$one = function (string $sql, array $a = []) use ($v): string { $st = $v->prepare($sql); $st->execute($a); $x = (string)$st->fetchColumn(); $st->closeCursor(); return $x; };
$as('anna');

// ---------- 1. Löschen auf jedem Weg ----------
foreach (['sfw', 'nsfw'] as $r) {
    $m = $media('anna', $r, 5 * 86400); $p = $post('anna', [$m], $r);
    t($sees($m, $W('anna')) && $sees($m, $W('bea')), "[$engine] $r: Bild eines vorhandenen Beitrags ist abrufbar");
    $as('anna'); nc_delete($W('anna'), $p);
    t($gone($m), "$r: selbst gelöscht → für niemanden abrufbar, Datei weg");
    t(err(fn() => nc_create($W('anna'), ['text' => 'x', 'media' => [$m], 'rating' => $r]), $BAD), "$r: … und nicht wieder verwendbar");
}
$m = $media('anna'); $p = $post('anna', [$m]); $report($p, 'bea'); $as('modi'); nc_mod($M('modi'), 'delete', ['id' => $p]);
t($locked($m) && $noted($m) === 1, 'von der Moderation gelöscht (mit offener Meldung): gesperrt, Datei zurückgehalten');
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
t($nobody($old) && $file($old) && err(fn() => nc_create($W('anna'), ['text' => 'x', 'media' => [$old]]), '/^Das Bild wurde vor über zwei Tagen hochgeladen\. Bitte noch einmal auswählen\.$/'), 'Altbestand (kein Beitrag mehr dazu): sofort gesperrt, Datei noch da');
t(err(fn() => nc_profile_save($W('anna'), ['bio' => 'x', 'avatar' => $old]), '/vor über zwei Tagen/'), '… auch im Profil mit verständlicher Meldung');
$d47 = $media('anna', 'sfw', 47 * 3600); t($sees($d47, $W('anna')) && (int)nc_create($W('anna'), ['text' => 'lang geschrieben', 'media' => [$d47]])['post']['id'] > 0, 'nach 47 Stunden ist der Entwurf noch verwendbar');
$rej = $media('anna', 'sfw', 100, 'rejected'); t(err(fn() => nc_profile_save($W('anna'), ['bio' => 'x', 'avatar' => $rej])), 'gesperrtes Bild neu als Profilbild: abgelehnt');
$v->prepare('UPDATE comm_profiles SET avatar = ? WHERE vrc_id = ?')->execute([$rej, $vid('anna')]); nc_profile_save($W('anna'), ['bio' => 'neu', 'avatar' => $rej]);
t($one('SELECT avatar FROM comm_profiles WHERE vrc_id = ?', [$vid('anna')]) === '' && $one('SELECT bio FROM comm_profiles WHERE vrc_id = ?', [$vid('anna')]) === 'neu', 'Profil mit gesperrtem Bild: gespeichert, ohne das Bild');

$pd = $media('anna', 'nsfw', NC_DRAFT_SECONDS + 100, 'pending'); $pn = $media('anna', 'nsfw', 3600, 'pending'); $pu = $media('anna', 'nsfw', 9 * 86400, 'pending'); $post('anna', [$pu], 'nsfw', 0, 0, 'pending');
$as('modi'); $ql = array_column(nc_mod_queue($M('modi'))['media'], 'id'); t(!in_array($pd, $ql, true) && in_array($pn, $ql, true) && in_array($pu, $ql, true), 'Freigabe-Liste: abgelaufener Upload ohne Beitrag fehlt, frischer und verwendeter sind da');
$v->prepare("UPDATE comm_media SET status = 'ok' WHERE id IN (?, ?)")->execute([$pn, $pu]); t(!nc_media_waiting([nc_media_row($pd)]), '… und zählt nicht als wartend');
// gleichzeitig gelöscht und gepostet: ein Trigger spielt den anderen Aufruf
$pre = db_is_mysql() ? $v->prefix : '';   // Trigger direkt anlegen (der MySQL-Übersetzer kennt sie nicht)
$trig = function (string $name, string $on, string $do) use ($v, $pre): void { $v->rawExec("CREATE TRIGGER $name AFTER $on ON {$pre}" . ($on === 'INSERT' ? 'comm_posts' : 'comm_media') . ' FOR EACH ROW ' . (db_is_mysql() ? $do : "BEGIN $do; END")); };
foreach (['nc_t1', 'nc_t2'] as $tr) $v->rawExec('DROP TRIGGER IF EXISTS ' . $tr);
$rm = $media('anna'); $before = $one('SELECT COUNT(*) FROM comm_posts'); $as('anna');
$trig('nc_t1', 'INSERT', "UPDATE {$pre}comm_media SET status = 'rejected' WHERE id = '$rm'");
t(err(fn() => nc_create($W('anna'), ['text' => 'RENNEN', 'media' => [$rm]]), $BAD) && $one('SELECT COUNT(*) FROM comm_posts') === $before, 'Bild während des Postens gesperrt: Meldung statt Beitrag ohne Bild');
$v->rawExec('DROP TRIGGER nc_t1'); $rm = $media('anna'); $rp = $post('anna', [$rm]);
$trig('nc_t2', 'UPDATE', "INSERT INTO {$pre}comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) SELECT owner, 'sfw', 'RENNEN2', '[\"$rm\"]', 0, 1, 0, 'visible', '', 0, '' FROM (SELECT '{$vid('anna')}' AS owner) x WHERE NEW.id = '$rm' AND NEW.status = 'rejected'");
nc_delete($W('anna'), $rp); $v->rawExec('DROP TRIGGER nc_t2');
t($one("SELECT COUNT(*) FROM comm_posts WHERE text = 'RENNEN2'") === '1' && $file($rm) && nc_media_row($rm)['status'] === 'ok' && $sees($rm, $W('bea')), 'Bild während des Löschens neu gepostet: bleibt');

// ---------- 3. Aufbewahrung bei offener Meldung hat Vorrang ----------
$m = $media('anna', 'nsfw', 5 * 86400); $p = $post('anna', [$m], 'nsfw');
$db->prepare("INSERT INTO gwf_reports (src, ref, author_uid, reporter_uid, reason, note, created, status) VALUES ('comm', ?, ?, ?, 'minor', '', ?, 'open')")->execute([(string)$p, $U['anna'], $U['bea'], time()]);
$as('anna'); nc_delete($W('anna'), $p);
t($nobody($m) && nc_media_row($m)['status'] === 'rejected' && $file($m) && nc_post_row($p)['status'] === 'deleted', 'offener Fall: gesperrt, die Datei bleibt nach der bestehenden Regel');
$as('modi'); t(err(fn() => nc_mod($M('modi'), 'unhide', ['id' => $p]), '/nicht gefunden/') && err(fn() => nc_mod($M('modi'), 'approve', ['id' => $p]), '/nicht gefunden/') && nc_post_row($p)['status'] === 'deleted' && nc_media_row($m)['status'] === 'rejected', '… ein gelöschter Beitrag wird nicht wieder sichtbar');
$held = $m;
// offene Meldung der Community (jeder Grund): auf jedem Weg nur gesperrt
$cases = []; $as('anna');
set_setting('log_discord', json_encode(['streams' => ['event' => ['on' => true, 'channel' => '123456789012345678', 'min' => 'info', 'digest' => 0]], 'nsfw_channel' => '123456789012345679']));
foreach (['sfw', 'nsfw'] as $r) { $m = $media('anna', $r, 5 * 86400); touch(nc_dir() . '/' . $m . '.bin', time() - 40 * 86400); $p = $post('anna', [$m], $r); $as('bea'); nc_report($W('bea'), $p, 'Spam'); $as('anna'); nc_delete($W('anna'), $p); $cases["selbst ($r)"] = [$m, $p, 'open']; }
$m = $media('modi'); $p = $post('modi', [$m]); $as('bea'); nc_report($W('bea'), $p, 'x', 'minor'); $as('modi'); nc_mod($M('modi'), 'delete', ['id' => $p]); $cases['Moderation, eigener Beitrag'] = [$m, $p, 'open'];
$m = $media('anna'); $p = $post('anna', [$m]); $report($p, 'bea'); $as('modi'); nc_mod($M('modi'), 'delete', ['id' => $p]); $cases['Moderation, fremder Beitrag'] = [$m, $p, 'done'];
$m = $media('anna'); $p = $post('anna', [$m]); $report($p, 'bea'); rm_mod($M('modi'), (int)rm_legacy()['id'], 'delete', ['id' => $p]); $cases['Kanal-Moderation'] = [$m, $p, 'done'];
$m = $media('bea'); $p = $post('bea', [$m]); $report($p, 'anna'); $m9 = $media('bea'); $post('bea', [$m9]); $as('bea'); rm_delete_vrc($vid('bea')); $cases['alle eigenen Nachrichten'] = [$m, $p, 'open'];
$v->prepare("INSERT INTO comm_rooms (space_id, name, slug) VALUES (?, 'y', ?)")->execute([987003, 's' . $tag]); $rid = (int)$v->lastInsertId();
$m = $media('anna'); $p = $post('anna', [$m], 'sfw', 0, $rid); $report($p, 'bea'); rm_space_gone(987003); $cases['Raum gelöscht'] = [$m, $p, 'open'];
$m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $report($p, 'bea'); $db->prepare("INSERT INTO gwf_reports (src, ref, author_uid, reporter_uid, reason, note, created, status) VALUES ('comm', ?, ?, ?, 'other', '', ?, 'open')")->execute([(string)$p, $U['anna'], $U['bea'], time()]);
$as('modi'); nc_mod($M('modi'), 'delete', ['id' => $p]); $cases['zugleich 18+-Meldung'] = [$m, $p, 'done'];
foreach ($cases as $nm => [$m, $p, $st]) t($locked($m) && $noted($m) === 1 && nc_post_row($p)['status'] === 'deleted' && $one('SELECT status FROM comm_reports WHERE post_id = ?', [$p]) === $st, "offene Community-Meldung – $nm: gesperrt, Datei zurückgehalten, Bildnummer im Protokoll");
t($gone($m9), '… der nicht gemeldete Beitrag daneben: Datei weg');
$m = $media('anna'); $p1 = $post('anna', [$m]); $p2 = $post('anna', [$m]); $report($p1, 'bea'); $as('anna'); nc_delete($W('anna'), $p1); $z = $sees($m, $W('bea')); nc_delete($W('anna'), $p2);
t($z && $locked($m), 'gemeldetes Bild steht noch in einem zweiten Beitrag: nach dessen Löschen ebenfalls zurückgehalten'); $cases['zweiter Beitrag'] = [$m, $p1, 'open'];
// Protokollzeile: nur Besitzerin/RootAdmin
$hm = $cases['Moderation, eigener Beitrag'][0]; $lq = fn(array $f = []) => json_encode(log_query('event', $f, 500), JSON_UNESCAPED_UNICODE);
$as('own'); t(str_contains($lq(), nc_media_blocks($hm)) && str_contains($lq(['q' => nc_media_blocks($hm)]), nc_media_blocks($hm)), 'Protokoll: die Besitzerin findet die Bildnummer');
$as('modi'); t(!str_contains($lq(), LOG_ROOT_ACTION) && log_query('event', ['q' => nc_media_blocks($hm)])['total'] === 0, '… alle anderen nicht, auch nicht über Suche und Anzahl');
$as('own'); $_SESSION['auth']['preview'] = 2; current_user(true); t(!str_contains($lq(), LOG_ROOT_ACTION), '… auch nicht in „Ansicht als Rolle“'); unset($_SESSION['auth']['preview']); current_user(true);
$logs = adm_logs(['stream' => 'event', 'limit' => 100]); $ids = $db->query("SELECT id FROM event_log WHERE action = '" . LOG_ROOT_ACTION . "'")->fetchAll(PDO::FETCH_COLUMN);
t($ids && !array_intersect(array_map('intval', $ids), array_column($logs['entries'], 'id')), 'Admin-App: die Zeilen fehlen ganz');
$row = $db->query("SELECT * FROM event_log WHERE action = '" . LOG_ROOT_ACTION . "' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t($row['actor'] === '' && $row['actor_id'] === null && $row['ip_part'] === '' && !str_contains(json_encode($row), 'usr_'), '… ohne Person und Adresse');
$x = log_event('nsfw', 'Vergleich', ['actor' => '', 'nsfw' => 1]); $outb = fn(string $in): int => (int)$db->query("SELECT COUNT(*) FROM log_outbox WHERE stream = 'event' AND entry_id IN ($in)")->fetchColumn();
t($outb(implode(',', array_map('intval', $ids))) === 0 && $outb((string)$x) === 1, '… und gehen nicht nach Discord (andere schon)'); set_setting('log_discord', '');
// Freigeben hebt eine Sperre nie auf
$m = $media('anna', 'nsfw', 5 * 86400, 'rejected'); $p = $post('anna', [$m], 'nsfw', 0, 0, 'hidden'); $as('modi'); nc_mod($M('modi'), 'approve', ['id' => $p]); $ok1 = nc_media_row($m)['status'];
$pub = (int)$v->query('SELECT id FROM comm_rooms WHERE space_id = 0 AND enc = 0 AND archived = 0 AND legacy = 0 LIMIT 1')->fetchColumn(); if (!$pub) { $v->prepare("INSERT INTO comm_rooms (space_id, name, slug) VALUES (0, 'pub', ?)")->execute(['p' . $tag]); $pub = (int)$v->lastInsertId(); }
$m = $media('anna', 'sfw', 5 * 86400, 'rejected'); $p = $post('anna', [$m], 'sfw', 0, $pub, 'hidden'); rm_mod($M('modi'), $pub, 'approve', ['id' => $p]);
t($ok1 === 'rejected' && nc_media_row($m)['status'] === 'rejected' && nc_post_row($p)['status'] === 'visible', 'Beitrag freigeben (Community und Kanal): gesperrtes Bild bleibt gesperrt');

// ---------- 4. Altbestand aufräumen ----------
$now = time(); $draft = $media('bea', 'sfw', 3600); $live = $media('bea', 'sfw', 40 * 86400); $post('bea', [$live]); $prof = $media('bea', 'sfw', 40 * 86400); $v->prepare('INSERT INTO comm_profiles (vrc_id, banner) VALUES (?, ?)')->execute([$vid('bea'), $prof]);
$hid = $media('bea', 'sfw', 40 * 86400); $post('bea', [$hid], 'sfw', 0, 0, 'hidden');
$dead = []; for ($i = 0; $i < 5; $i++) { $dead[] = $d = $media('bea', 'sfw', 40 * 86400); touch(nc_dir() . '/' . $d . '.bin', $now - 40 * 86400); }
$run = function (int $at, int $step) use ($v): array { $s = [0, 0]; for ($i = 0; $i < 60; $i++) { $r = nc_media_cleanup($step, $at); $s[0] += $r[0]; $s[1] += $r[1]; if (setting('nc_media_clean_pos', '') === '') break; } return $s; };
$first = nc_media_cleanup(2, $now); t(array_sum($first) <= 2 && setting('nc_media_clean_pos', '') !== '', 'kleine Schritte: höchstens so viele wie vorgegeben, der nächste Lauf macht weiter');
$run($now, 2); $alive = fn() => $file($live) && $file($prof) && $file($hid) && $file($held) && $sees($live, $W('anna')) && $sees($prof, $W('anna'));
t(count(array_filter($dead, $file)) === 5 && count(array_filter($dead, fn($d) => nc_media_row($d)['status'] === 'rejected')) === 5 && nc_media_row($draft)['status'] === 'ok' && $alive(), 'erster Durchgang: nur gesperrt, keine Datei gelöscht; Entwurf und Verwendetes unberührt');
t($run($now, 2) === [0, 0], 'zweiter Durchgang: nichts zu tun');
t($run($now + NC_MEDIA_KEEP - 60, 3)[1] === 0 && count(array_filter($dead, $file)) === 5 && count(array_filter(array_column($cases, 0), $file)) === count($cases), 'vor Ablauf von 14 Tagen: keine Datei gelöscht');
$r = $run($now + NC_MEDIA_KEEP + 60, 3);
t($r[1] >= 5 + count($cases) && !array_filter($dead, $file) && !array_filter(array_column($cases, 0), $file) && !$file($old) && $alive(), 'nach 14 Tagen: Dateien weg; offener Fall, Verwendetes, Verborgenes und Profil bleiben');
t($run($now + NC_MEDIA_KEEP + 60, 3)[1] === 0, '… noch einmal: nichts mehr');
$txt = task_run('nexuschat'); t(is_string($txt) && preg_match('/Bilder: \d+ gesperrt, \d+ gelöscht$/', $txt) === 1, 'Aufgabe läuft und nennt nur Zahlen');
if (!db_is_mysql()) {   // MySQL erlaubt in einem Trigger keine Änderung derselben Tabelle – der Ablauf ist dort derselbe
    // während des Laufs (nach dem Lesen der Bildlisten) nimmt das Löschen eines Beitrags die Sperre zurück, weil das Bild gerade neu gepostet wurde
    $a = '000000000000000000000001'; $m = 'ffffffffffffffffffffffff'; $gif2 = nc_dir() . '/' . $m . '.bin';
    $v->prepare('UPDATE comm_media SET id = ? WHERE id = ?')->execute([$a, $media('anna', 'sfw', 40 * 86400)]);
    $v->prepare('UPDATE comm_media SET id = ? WHERE id = ?')->execute([$m, $media('anna', 'sfw', 40 * 86400, 'rejected')]); file_put_contents($gif2, $gif); touch($gif2, $now - 40 * 86400);
    set_setting('nc_media_clean_since', (string)($now - 30 * 86400)); set_setting('nc_media_clean_pos', '');
    $v->rawExec("CREATE TRIGGER nc_t3 AFTER UPDATE ON {$pre}comm_media FOR EACH ROW WHEN NEW.id = '$a' BEGIN UPDATE comm_media SET status = 'ok' WHERE id = '$m'; "
        . "INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES ('{$vid('anna')}', 'sfw', 'frisch', '[\"$m\"]', 0, 1, 0, 'visible', '', 0, ''); END");
    nc_media_cleanup(5000); $v->rawExec('DROP TRIGGER nc_t3');
    t(nc_media_row($a)['status'] === 'rejected' && nc_media_row($m)['status'] === 'ok' && $file($m) && $sees($m, $W('bea')), 'während des Laufs neu verwendet: Datei bleibt');
}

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

// dasselbe über die Kanal-Moderation der GhostNode-Kanäle (alter Feed und öffentlicher Kanal)
foreach ([[(int)rm_legacy()['id'], 0, 'alter Feed'], [$pub, $pub, 'öffentlicher Kanal']] as [$room, $pid, $nm]) {
    $p = $post('modi', [], 'sfw', 0, $pid, 'hidden'); $r1 = $report($p, 'bea', 'GRUND-KANAL'); $as('modi'); rm_audit(0, 'usr_x', 'ausgeblendet in x', $vid('modi'), '#' . $p . ' – NOTIZ-KANAL');
    t(!str_contains(json_encode(rm_mod($M('modi'), $room, 'queue', [])), 'GRUND-KANAL') && !str_contains(json_encode(rm_audit_list($M('modi'), 0)), 'NOTIZ-KANAL'), "$nm: Liste und Protokoll ohne die Meldung über sich selbst");
    t(err(fn() => rm_mod($M('modi'), $room, 'approve', ['id' => $p]), '/jemand anderes/') && nc_post_row($p)['status'] === 'hidden', "$nm: eigenen gemeldeten Beitrag nicht wieder zeigen");
    rm_mod($M('modi'), $room, 'hide', ['id' => $p]); $h1 = $rs($r1); rm_mod($M('modi'), $room, 'delete', ['id' => $p]); t($h1 === 'open' && $rs($r1) === 'open' && nc_post_row($p)['status'] === 'deleted', "$nm: ausblenden und löschen schließen die Meldung nicht");
    $as('own'); t(str_contains(json_encode(rm_mod($M('own'), $room, 'queue', [])), 'GRUND-KANAL') && str_contains(json_encode(rm_audit_list($M('own'), 0)), 'NOTIZ-KANAL'), "$nm: andere Berechtigte sehen sie");
    $p = $post('bea', [], 'sfw', 0, $pid); $r2 = $report($p, 'anna'); $as('modi'); rm_mod($M('modi'), $room, 'hide', ['id' => $p]); t($rs($r2) === 'done', "$nm: fremde Meldung wie bisher erledigt");
}

// ---------- 7. Kopfzeilen ----------
unset($_SERVER['HTTP_IF_NONE_MATCH']); t(nc_media_headers($m, 'image/gif', 'sfw') === false, 'erste Anfrage: Bild senden');
$_SERVER['HTTP_IF_NONE_MATCH'] = '"' . $m . '"'; t(nc_media_headers($m, 'image/gif', 'sfw') === true && nc_media_headers($m, 'image/gif', 'nsfw') === false, 'Rückfrage: unverändert (304) nur für jugendfreie Bilder'); http_response_code(200);
foreach (['nexus.php', 'community.php'] as $f) t(preg_match('/nc_media_get\([^\n]+\n[^\n]*\n\s*if \(!nc_media_headers\(/', (string)file_get_contents($root . '/' . $f)) === 1, $f . ': Kopfzeilen erst nach der Zugriffsprüfung');
t(!preg_match("/case 'media':[\s\S]{0,700}max-age/", (string)file_get_contents($root . '/ap.php')), 'ap.php: Bilder nicht zwischenspeichern');

$out = (string)ob_get_clean(); echo $out; rmrf($tmp);
echo $fails ? "\n✖ $fails von $n Tests fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n";
exit($fails ? 1 : 0);
