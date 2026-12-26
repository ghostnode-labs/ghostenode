<?php
require_once __DIR__ . '/_2fa.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Community und interne Ansicht zusammen – Fälle aus reinen Community-Meldungen, Community-Räume, Bilder ausgeblendeter Beiträge,
 * Bild-Freigabe bei offenen Fällen, Konto-Löschen, „Behörde verständigt“, Erinnerung.
 *   php tools/tests/gwfeed_community_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/gwfeed_community_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gncgwf-' . bin2hex(random_bytes(4));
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
require_once $root . '/inc/admin/meld18_tab.php';
require_once $root . '/inc/modules/inbox.php';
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
if (db_is_mysql()) { foreach (['comm_posts', 'comm_media', 'comm_reports', 'comm_profiles', 'comm_sanctions', 'comm_audit', 'warn_log', 'accounts', 'nexus_accounts'] as $tb) $v->exec('DELETE FROM ' . $tb); foreach (['gwf_reports', 'gwf_hidden', 'gwf_evidence', 'gwf_notify'] as $tb) $db->exec('DELETE FROM ' . $tb); }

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

set_setting('gwf_on', '1');
$clean = function () use ($db, $v): void { foreach (['gwf_reports', 'gwf_hidden', 'gwf_evidence', 'gwf_notify'] as $tb) $db->exec('DELETE FROM ' . $tb); foreach (['comm_posts', 'comm_media', 'comm_reports'] as $tb) $v->exec('DELETE FROM ' . $tb); };
$rows = fn(int $p) => $db->query("SELECT * FROM gwf_reports WHERE src = 'comm' AND ref = '$p' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$ev = fn(int $p) => gwf_evidence_row('comm', (string)$p);
$open = fn(int $p) => (int)$db->query("SELECT COUNT(*) FROM gwf_reports WHERE src = 'comm' AND ref = '$p' AND status = 'open'")->fetchColumn();
$creport = fn(int $p, string $by, string $cat = 'minor') => nc_report($W($by), $p, 'Testgrund', $cat);
$boss = function () use ($as, $owner): array { $as('own'); return current_user(true); };

// ---------- Verdacht aus der Community: ausdrücklich gewählter Grund wirkt sofort, freier Text nur als Fall ----------
$mails = fn() => (int)$db->query('SELECT COUNT(*) FROM inbox_mail')->fetchColumn();
foreach (['1', '0'] as $sw) foreach (['nsfw', 'sfw'] as $r) {
    $clean(); $db->exec('DELETE FROM inbox_mail'); set_setting('gwf_on', $sw);
    $m = $media('anna', $r); $p = $post('anna', [$m], $r); $as('bea'); $creport($p, 'bea');
    $x = $rows($p); $e = $ev($p);
    t(count($x) === 1 && $x[0]['reason'] === 'minor' && (int)$x[0]['instant'] === 1 && nc_post_row($p)['status'] === 'hidden' && (int)$e['due'] === 0 && !$sees($m, $W('anna')) && !$sees($m, $W('modx')) && $mails() > 0,
        "ausdrücklich „minderjährig“ ($r, Schalter $sw): sofort ausgeblendet, Fall, Hinweis – Frist erst nach Bestätigen");
}
set_setting('gwf_on', '1');
$clean(); $m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $as('bea'); $creport($p, 'bea'); $as('bea'); $creport($p, 'bea'); t(count($rows($p)) === 1, '… nur einer je Person und Beitrag');
$o = $boss(); t(gwf_open_count($o) === 1, 'Zentrale: einmal gezählt');
$as('anna'); nc_delete($W('anna'), $p);
t(nc_post_row($p)['status'] === 'deleted' && $file($m) && (int)$ev($p)['due'] === 0 && $open($p) === 1, 'beim Löschen bleibt das Original, der Fall offen (ohne Frist)');
$clean(); $p = $post('anna', [], 'nsfw'); $as('bea'); nc_report($W('bea'), $p, 'das sieht aus wie 15');
t(count($rows($p)) === 1 && (int)$rows($p)[0]['instant'] === 0 && nc_post_row($p)['status'] === 'visible' && (int)$ev($p)['due'] === 0 && str_contains(admin_gwf_html($boss()), 'Verdacht bestätigen'), 'Treffer im freien Text: nur Fall, nichts ausgeblendet, „Verdacht bestätigen“');
$as('bea'); $creport($p, 'bea'); t(count($rows($p)) === 1 && (int)$rows($p)[0]['instant'] === 1 && nc_post_row($p)['status'] === 'hidden', '… danach ausdrücklich gemeldet: wirkt');
// Bremse: Tagesgrenze und gesperrte Meldende
$clean(); $ps = []; for ($i = 0; $i <= GWF_REPORT_INSTANT_DAY; $i++) { $ps[] = $p = $post('anna', [], 'nsfw'); $as('bea'); $creport($p, 'bea'); }
t(nc_post_row($ps[0])['status'] === 'hidden' && nc_post_row(end($ps))['status'] === 'visible' && count($rows(end($ps))) === 1, 'über der Tagesgrenze: Meldung bleibt, blendet nichts aus');
$clean(); $db->prepare('INSERT INTO gwf_report_block (user_id, by_id, at) VALUES (?, 0, ?)')->execute([$U['bea'], time()]); $p = $post('anna', [], 'nsfw'); $as('bea'); $creport($p, 'bea');
t(nc_post_row($p)['status'] === 'visible' && (int)$rows($p)[0]['by_blocked'] === 1 && !$ev($p), 'gesperrte meldende Person: ohne Wirkung'); $db->exec('DELETE FROM gwf_report_block');
foreach (['Kinderporno', 'CSAM', 'jailbait', 'zu jung', 'sieht aus wie 15', 'looks 14', 'ist erst 12', '13 Jahre alt'] as $tx) t(gwf_urgent_text($tx), "Hinweis-Wort erkannt: $tx");
foreach (['Spam', 'sieht aus wie 25', 'ist erst 2 Tage her – Werbung mit 150 Links', 'childish'] as $tx) t(!gwf_urgent_text($tx), "kein Hinweis: $tx");
// Ausblenden durch die Community bei unbestätigtem Verdacht: Fall bleibt offen, Original bleibt
$clean(); $m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $as('bea'); nc_report($W('bea'), $p, 'das wirkt wie 14'); $as('modi'); nc_mod($M('modi'), 'hide', ['id' => $p]);
t($open($p) === 1 && nc_post_row($p)['status'] === 'hidden', 'ausgeblendet: der unbestätigte Fall bleibt offen');
t(str_contains(gwf_confirm($boss(), (int)$rows($p)[0]['id']), 'Bestätigt'), '… und lässt sich weiter bestätigen');
$clean(); $m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $as('bea'); nc_report($W('bea'), $p, 'das wirkt wie 14'); $as('modi'); nc_mod($M('modi'), 'hide', ['id' => $p]); $as('anna'); nc_delete($W('anna'), $p);
t($file($m) && nc_post_row($p)['status'] === 'deleted' && (int)$ev($p)['due'] === 0, '… löscht die Person danach selbst, bleibt das Original');
// wegen einer Meldung ausgeblendet: nur die 18+-Moderation hebt das auf
$clean(); $p = $post('anna', [], 'sfw'); $as('bea'); $creport($p, 'bea'); $as('modi'); $plain = $W('modi'); $plain['_mod'] = true;
t(err(fn() => nc_mod($plain, 'unhide', ['id' => $p]), '/ausgeblendet/') && err(fn() => nc_mod($plain, 'approve', ['id' => $p])) && nc_post_row($p)['status'] === 'hidden', 'Community-Moderation ohne 18+ hebt die Ausblendung nicht auf');
// Ohne „Verdacht bestätigen“ wird nie gelöscht; die Zentrale wird täglich neutral erinnert
$clean(); $db->exec('DELETE FROM inbox_mail'); $m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $as('bea'); $creport($p, 'bea'); $as('anna'); nc_delete($W('anna'), $p);
gwf_minor_expire(time() + 400 * 86400); gwf_evidence_expire(time() + 400 * 86400);
t($file($m) && (string)nc_post_row($p)['text'] !== '' && !(int)$ev($p)['gone_at'], 'unbestätigt: auch nach über einem Jahr nichts gelöscht');
$n0 = count(inbox_list($U['own'], 100)); $db->exec('UPDATE gwf_notify SET at = at - 90000'); gwf_urgent_retry();
$new = array_values(array_filter(inbox_list($U['own'], 100), fn($x) => $x['subject'] === GWF_URGENT_SUBJECT));
t(count(inbox_list($U['own'], 100)) === $n0 + 1 && !str_contains(json_encode(inbox_get($U['own'], (int)$new[0]['id'])), 'Testgrund'), '… tägliche Erinnerung ohne Inhalt');
$o = $boss(); $rid = (int)$rows($p)[0]['id'];
t(str_contains(gwf_decide($o, $rid, 'hide'), 'noch nicht entschieden') && $open($p) === 1, '„Dauerhaft ausblenden“ erledigt einen unbestätigten Fall nicht');
gwf_confirm($boss(), $rid); t((int)$ev($p)['due'] > time() && (int)$ev($p)['due'] <= time() + GWF_MINOR_DAYS * 86400 + 5, '„Verdacht bestätigen“ startet die Frist');
gwf_minor_expire(time() + GWF_MINOR_DAYS * 86400 + 60); t(!$file($m), '… danach gelöscht');
// in der Community hebt niemand etwas auf und Ausblenden schließt nichts – auch nicht bei laufender Frist oder Behörde
foreach (['offen', 'Frist', 'Behörde'] as $stufe) {
    $clean(); $m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $as('bea'); $creport($p, 'bea'); $rid = (int)$rows($p)[0]['id'];
    if ($stufe !== 'offen') gwf_confirm($boss(), $rid);
    if ($stufe === 'Behörde') gwf_authority($boss(), $rid, true, 'AZ');
    $as('modi');
    t(err(fn() => nc_mod($M('modi'), 'unhide', ['id' => $p]), '/Zentrale/') && err(fn() => nc_mod($M('modi'), 'approve', ['id' => $p])) && err(fn() => rm_mod($M('modi'), (int)rm_legacy()['id'], 'approve', ['id' => $p])) && $ev($p) !== null, "$stufe: auch die 18+-Moderation der Community gibt nichts frei");
    nc_mod($M('modi'), 'hide', ['id' => $p]);
    t($open($p) === 1, "$stufe: Ausblenden in der Community erledigt den Fall nicht");
}
// Freigabe in der Zentrale beendet Fall und Frist; danach blendet eine weitere Meldung den unveränderten Beitrag nicht aus
foreach (['nsfw', 'sfw'] as $r) {
    $clean(); $db->exec('DELETE FROM gwf_released'); $db->exec('DELETE FROM inbox_mail'); $m = $media('anna', $r); $p = $post('anna', [$m], $r); $as('bea'); $creport($p, 'bea'); gwf_confirm($boss(), (int)$rows($p)[0]['id']);
    gwf_decide($boss(), (int)$rows($p)[0]['id'], 'show');
    t(nc_post_row($p)['status'] === 'visible' && !$ev($p) && $open($p) === 0 && $sees($m, $W('modx')), "$r: in der Zentrale freigegeben – Fall und Frist beendet");
    $db->exec('DELETE FROM gwf_notify'); $b = $mails(); $as('modx'); $creport($p, 'modx');
    t(nc_post_row($p)['status'] === 'visible' && $open($p) === 1 && $mails() > $b, "$r: unverändert – weitere Meldung nur Fall und Hinweis");
    $v->exec("UPDATE comm_posts SET text = 'geändert' WHERE id = $p"); $as('own'); $creport($p, 'own');
    t(nc_post_row($p)['status'] === 'hidden', "$r: nach einer Bearbeitung wirkt eine Meldung wieder wie neu");
}
// nur der Auswahltext ohne Kategorie (Apps) zählt als ausdrücklich
$clean(); $db->exec('DELETE FROM gwf_released'); $p = $post('anna', [], 'sfw'); $as('bea'); nc_report($W('bea'), $p, 'Verdacht auf Minderjährige');
t(nc_post_row($p)['status'] === 'hidden', 'Auswahltext ohne Kategorie: wie ausdrücklich gewählt');
// Umstufen zieht offene Meldungen nach
$clean(); $p = $post('anna', [], 'sfw'); $report($p, 'bea', 'sieht aus wie 15'); t($rows($p) === [], '(Ausgangslage: alte Meldung ohne Fall)');
$as('modi'); nc_mod($M('modi'), 'nsfw', ['id' => $p]); t(count($rows($p)) === 1, 'beim Umstufen nachgezogen');
// Raum (unverschlüsselt)
$clean(); $v->prepare("INSERT INTO comm_rooms (space_id, name, slug) VALUES (?, 'z', ?)")->execute([987005, 'z' . $tag]); $zr = (int)$v->lastInsertId(); $p = $post('anna', [], 'sfw', 0, $zr); $db->exec('DELETE FROM inbox_mail');
$as('bea'); gwf_comm_report_urgent(nc_post_row($p), 'Verdacht auf Minderjährige', 'minor', 0, null); gwf_comm_minor_case(nc_post_row($p), $W('bea'), true);
t(count($rows($p)) === 1 && $mails() > 0, 'aus einem Community-Raum: Fall und Hinweis an die Zentrale');

// ---------- Bild-Freigabe bei offenen Fällen ----------
$clean(); $m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $as('bea'); $creport($p, 'bea');
$o = $boss();
t(err(fn() => nc_mod($M('own'), 'media_reject', ['media' => $m])) && err(fn() => nc_mod($M('own'), 'media_ok', ['media' => $m])) && $file($m), 'offener Verdacht: Bild weder ablehnen noch freigeben');
$clean(); $m = $media('modi'); $p = $post('modi', [$m]); $report($p, 'bea'); $as('modi');
t(err(fn() => nc_mod($M('modi'), 'media_reject', ['media' => $m]), '/jemand anderes/') && err(fn() => nc_mod($M('modi'), 'media_ok', ['media' => $m]), '/jemand anderes/'), 'eigener gemeldeter Beitrag: ebenso');
$clean(); $m = $media('anna'); $p = $post('anna', [$m]); $report($p, 'bea'); $as('modi'); nc_mod($M('modi'), 'media_reject', ['media' => $m]);
t(nc_media_row($m)['status'] === 'rejected' && $file($m) && !$sees($m, $W('bea')), '„Bild ablehnen“ bei Community-Meldung: nur gesperrt, Datei bleibt');
$clean(); $m = $media('anna'); $post('anna', [$m]); $as('modi'); nc_mod($M('modi'), 'media_reject', ['media' => $m]); t(!$file($m), '… ohne Meldung wie bisher gelöscht');

// ---------- Bilder nur ausgeblendeter Beiträge ----------
$clean(); $m = $media('anna'); $post('anna', [$m], 'sfw', 0, 0, 'hidden');
t(!$sees($m, $W('bea')) && $sees($m, $W('anna')) && $sees($m, $M('modi')), 'ausgeblendet: nur Urheber:in und zuständige Moderation');
$m2 = $media('anna'); $post('anna', [$m2], 'sfw', 0, 0, 'hidden'); $post('anna', [$m2]); t($sees($m2, $W('bea')), '… nicht, wenn es auch an einem sichtbaren Beitrag hängt');
$clean(); $m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $as('bea'); $creport($p, 'bea');
t(!$sees($m, $W('anna')) && !$sees($m, $W('bea')) && !$sees($m, ['_mod' => true] + $W('modi')) && $sees($m, $M('modi')), 'ausgeblendet mit Verdacht: auch nicht die Urheber:in, nur die 18+-Moderation');

// ---------- Community-Raum ----------
$clean(); $sdb = site_db(); require_once $root . '/inc/modules/spaces.php'; cs_schema();
$sdb->prepare("INSERT INTO cs_spaces (slug, name, owner_id, join_mode, visibility, status, created, updated) VALUES (?, 'Testclub', ?, 'open', 'public', 'active', ?, ?)")->execute(['gc-' . $tag, $U['modx'], time() - 3600, time()]);
$sid = (int)$sdb->lastInsertId();
$sdb->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, 'member', 'active', ?), (?, ?, 'member', 'active', ?)")->execute([$sid, $U['anna'], time() - 600, $sid, $U['bea'], time() - 600]);
$as('modx'); $room = rm_channel_save($W('modx'), $sid, ['name' => 'offen', 'type' => 'announce'])['id'];
$own = $post('modx', [], 'sfw', 0, $room); $report($own, 'bea'); $other = $post('anna', [], 'sfw', 0, $room); $report($other, 'bea');
$as('own'); $q = array_map('intval', array_column(nc_mod_queue($M('own'))['reports'], 'post_id'));
t(in_array($own, $q, true) && !in_array($other, $q, true), 'Meldung über die Raum-Moderation kommt auch in der Zentrale an, andere nicht');
$as('modx'); $rq = array_map('intval', array_column(rm_mod($W('modx'), $room, 'queue', [])['reports'], 'post_id'));
t(!in_array($own, $rq, true) && in_array($other, $rq, true) && err(fn() => rm_mod($W('modx'), $room, 'approve', ['id' => $own]), '/jemand anderes/'), 'dort sieht und erledigt niemand Meldungen über sich selbst');
rm_mod($W('modx'), $room, 'delete', ['id' => $own]);
t((string)$one('SELECT status FROM comm_reports WHERE post_id = ?', [$own]) === 'open', '… auch Löschen schließt sie nicht');
$v->exec("UPDATE comm_posts SET status = 'visible' WHERE id = $own"); $as('own'); nc_mod($M('own'), 'delete', ['id' => $own]);
t(nc_post_row($own)['status'] === 'deleted' && (string)$one('SELECT status FROM comm_reports WHERE post_id = ?', [$own]) === 'done', 'die Zentrale kann darüber entscheiden');
$p = $post('anna', [], 'nsfw', 0, $room); $as('bea'); $creport($p, 'bea');
t(count($rows($p)) === 1, 'Verdacht „minderjährig“ aus einem Raum: immer auch ein Fall der Zentrale');
$as('modx'); rm_mod($M('modx'), $room, 'hide', ['id' => $p]);
t($open($p) === 1 && err(fn() => rm_mod($M('modx'), $room, 'approve', ['id' => $p]), '/ausgeblendet/') && nc_post_row($p)['status'] === 'hidden', '… das Raum-Team erledigt ihn nicht für die Zentrale und zeigt ihn nicht wieder');

// ---------- Konto-Löschen ----------
$clean(); $m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $as('bea'); $creport($p, 'bea');
$m2 = $media('anna'); $p2 = $post('anna', [$m2]); $report($p2, 'bea');
kl_community(['cids' => [$vid('anna')], 'uid' => $U['anna']]);
t($file($m) && !$file($m2) && $one('SELECT author FROM comm_posts WHERE id = ?', [$p]) === '', 'Verdacht offen: Bild bis zur Frist ohne Konto; andere gemeldete sofort weg');

// ---------- „Behörde verständigt“: fehlende Dateien; Erinnerung ----------
$clean(); $db->exec('DELETE FROM inbox_mail'); $m = $media('anna', 'nsfw'); $p = $post('anna', [$m], 'nsfw'); $as('bea'); $creport($p, 'bea');
@unlink(nc_dir() . '/' . $m . '.bin'); $o = $boss(); $rid = (int)$rows($p)[0]['id'];
t(str_contains(gwf_authority($o, $rid, true, 'AZ 1'), 'nicht mehr da'), 'fehlende Dateien werden beim Vermerken genannt');
$n0 = count(inbox_list($U['own'], 100));
t(gwf_authority_remind(time() + 89 * 86400) === 0 && gwf_authority_remind(time() + 91 * 86400) >= 1 && count(inbox_list($U['own'], 100)) === $n0 + 1, 'Erinnerung nach 90 Tagen');
t(gwf_authority_remind(time() + 92 * 86400) === 0 && gwf_authority_remind(time() + 182 * 86400) >= 1, '… dann wieder alle 90 Tage');
$subj = array_column(inbox_list($U['own'], 100), 'subject');
t(in_array(GWF_REMIND_SUBJECT, $subj, true) && !preg_match('/18|minder|Meldung/i', GWF_REMIND_SUBJECT), '… neutral');

// ---------- sofort vernichten: Wort eintippen ----------
$clean(); $p = $post('anna', [], 'nsfw'); $as('bea'); $creport($p, 'bea'); $h = admin_gwf_html($boss());
t(preg_match('/<input type="text" name="confirm" required/', $h) === 1 && !str_contains($h, 'name="confirm" value='), 'Bestätigung wird eingetippt, nicht versteckt mitgeschickt');

$out = (string)ob_get_clean(); echo $out; rmrf($tmp);
echo $fails ? "\n✖ $fails von $n Tests fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n";
exit($fails ? 1 : 0);
