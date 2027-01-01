<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostCommunity Freundes-Log (inc/modules/gcfriendlog.php, E7-1) – Standard aus, Einwilligung, Widerruf, Fristen, Obergrenze, Blockieren,
 * zwei Personen, gemeinsame Events, Aufräumen als Sicherheitsnetz, Export, Löschen, Rechte, „Ansicht als Rolle“, Kennungswechsel, Ansicht.
 * Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten, kein Netz.
 *   php tools/tests/gcfriendlog_test.php     (SQLite)      php tools/ci/my.php tools/tests/gcfriendlog_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnflog-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/gchooks.php';
require_once $root . '/inc/modules/gcfriendlog.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/me.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: get_class($e); } }
ini_set('error_log', $tmp . '/php.log');
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db(); $tag = bin2hex(random_bytes(3));
auth_create('chefin' . $tag, 'Test-Passwort-123!', 1, 'Chefin');
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $role('FlUse', ['community.use']); $rNo = $role('FlNo', []);
$mk = function (string $k, bool $vrc = false, ?int $r = null) use ($tag, $rUse): array {
    $uid = auth_create('fl' . $k . $tag, 'Test-Passwort-123!', $r ?? $rUse, 'Name ' . $k);
    $vid = 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-' . substr(md5($k . $tag), 8, 12);
    if ($vrc) vrc_save_account($uid, ['id' => $vid, 'displayName' => 'VR ' . $k], ['auth' => 'x']);
    $p = ['uid' => $uid, 'vid' => $vid, 'id' => $vrc ? $vid : 'gn_' . $uid];
    if (($r ?? $rUse) === $rUse) gid_who(user_load($uid));
    return $p;
};
$A = $mk('a'); $B = $mk('b', true); $C = $mk('c'); $NO = $mk('no', false, $rNo);
$user = fn(array $p): array => user_load($p['uid']);
$act = fn(array $p, string $a, array $in = [], array $extra = []) => gid_action($extra + $user($p), $a, $in);
$set = fn(array $p, string $k, string $v) => $act($p, 'flog_set', ['k' => $k, 'v' => $v]);
$log = fn(array $p): array => $act($p, 'flog_get')['items'];
$kinds = fn(array $p): array => array_column($log($p), 'kind');
$raw = function (?string $id = null): int {
    $st = gf_db()->prepare('SELECT COUNT(*) FROM gc_friendlog' . ($id === null ? '' : ' WHERE vrc_id = ?') ); $st->execute($id === null ? [] : [$id]); return (int)$st->fetchColumn();
};
$follow = fn(array $p, array $to, bool $on = true) => $act($p, 'follow', ['id' => nx_cid_out($to['id']), 'on' => $on ? '1' : '0']);
$block = fn(array $p, array $to, bool $on = true) => $act($p, 'block', ['id' => nx_cid_out($to['id']), 'on' => $on ? '1' : '0']);
/** Alles zurück: keine Folgen, Blocks, Einwilligungen, Einträge */
$reset = function () use ($A, $B, $C) {
    foreach (['comm_follows', 'chat_blocks', 'gc_privacy', 'gc_friendlog', 'comm_sanctions', 'club_rsvp', 'club_events', 'clubs'] as $tb) nc_db()->exec("DELETE FROM $tb");
    foreach ([$A, $B, $C] as $p) nc_db()->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$p['id']]);
};
/** Zeitpunkte zurückdatieren (Einwilligung, Folgen) */
$age = function (int $sec) { foreach (['gc_privacy' => 'at', 'comm_follows' => 'created'] as $tb => $c) nc_db()->exec("UPDATE $tb SET $c = $c - $sec"); };
cl_db(); gf_schema(); gp_schema();

// ---------- Standard: nichts ----------
$r = $act($A, 'flog_get');
t($r['items'] === [] && $r['settings'] === ['log_on' => false, 'follow_visible' => false, 'meet_on' => false, 'log_days' => 90] && $r['preview'] === false, 'Standard: alles aus, Aufbewahrung 90 Tage, leer');
$follow($A, $B); $follow($B, $A); $follow($B, $A, false); $follow($A, $B, false);
t($raw() === 0, 'ohne Einwilligung wird nichts gespeichert');

// ---------- Rechte und Eingaben ----------
t(str_contains(err(fn() => $act($NO, 'flog_get')), 'Recht') && err(fn() => gid_action(null, 'flog_get', [])) === 'Bitte anmelden.', 'ohne Recht / nicht angemeldet: nichts');
t(err(fn() => $set($A, 'net_on', '1')) === 'Unbekannte Einstellung.' && err(fn() => $set($A, 'voice_show', 'channel')) === 'Unbekannte Einstellung.' && err(fn() => $set($A, 'log_on', 'ja')) === 'Ungültiger Wert.' && err(fn() => $act($A, 'flog_x')) === 'Unbekannte Aktion.', 'nur die eigenen vier Schalter, nur gültige Werte');
$prev = ['preview' => 5];
t(err(fn() => $act($A, 'flog_set', ['k' => 'log_on', 'v' => '1'], $prev)) === 'Nicht während „Ansicht als Rolle“.' && err(fn() => $act($A, 'flog_clear', [], $prev)) === 'Nicht während „Ansicht als Rolle“.'
    && $act($A, 'flog_get', [], $prev)['preview'] === true && !gp_on($A['id'], 'log_on'), '„Ansicht als Rolle“: nur lesen');

// ---------- Folgen, Freundschaft, follow_visible ----------
$reset(); $set($A, 'log_on', '1'); $set($B, 'log_on', '1');
$follow($A, $B);
t($kinds($A) === ['follow_out'] && $log($B) === [], 'follow_visible aus: die andere Person erfährt nichts');
$follow($B, $A);
t(in_array('friend', $kinds($A), true) && $kinds($B) === ['friend', 'follow_out'] && !in_array('follow_in', $kinds($A), true), 'gegenseitig: „friend“ in beiden Logs, ohne follow_visible kein „folgt dir“');
$i = $log($A)[0];
t($i['other'] === nx_cid_out($B['id']) && $i['name'] !== '', 'Name kommt live, Kennung öffentlich');
$before = $log($B);
$follow($A, $B, false);
t($kinds($A)[0] === 'unfollow_out' && $log($B) === $before, 'Entfolgen: nur im eigenen Log, beim Gegenüber keine Spur');
$follow($A, $B);
t($log($B) === $before, 'erneutes Folgen erzeugt beim Gegenüber keinen zweiten Eintrag (Entfolgen bleibt unsichtbar)');
$reset(); $set($A, 'follow_visible', '1'); $set($B, 'log_on', '1');
$follow($A, $B);
t($kinds($B) === ['follow_in'] && $raw($A['id']) === 0, '„folgt dir“ mit follow_visible; ohne eigenes Log bleibt meins leer');
$follow($A, $B, false); $follow($A, $B);
t($kinds($B) === ['follow_in'], '„folgt dir“ nur einmal');
$got = json_encode($act($B, 'flog_get'));
t(!str_contains($got, '"' . $A['id'] . '"'), 'keine internen gn_-Kennungen in der Antwort');
$set($A, 'follow_visible', '0');
t($raw($B['id']) === 0 && $log($B) === [], 'Widerruf follow_visible: „folgt dir“ beim Gegenüber gelöscht');

// ---------- Ausschalten ----------
$reset(); $set($A, 'log_on', '1'); $set($B, 'log_on', '1'); $follow($A, $B); $follow($B, $A);
$set($A, 'log_on', '0');
t($raw($A['id']) === 0 && $raw($B['id']) > 0, 'Log aus: eigene Einträge sofort weg, fremde Logs bleiben');
$set($A, 'log_on', '1');
t($log($A) === [], 'wieder an: nichts wird nachgetragen');
gp_revoke_all($user($B));
t($raw($B['id']) === 0, '„Alle widerrufen“ löscht das Log');

// ---------- Blockieren ----------
$reset(); foreach ([$A, $B, $C] as $p) $set($p, 'log_on', '1');
$follow($A, $B); $follow($B, $A); $follow($A, $C);
$block($B, $A);
t(!array_filter($log($A), fn($i) => $i['other'] === nx_cid_out($B['id'])) && $log($B) === [] && $kinds($A) === ['follow_out'] && $raw($B['id']) === 0, 'Blockieren löscht die Einträge beider Seiten, andere bleiben');
$block($B, $A, false);
t($kinds($A) === ['follow_out'], 'Aufheben stellt nichts wieder her');
// Haken ausgefallen: Ansicht und Aufräumen fangen es ab
$follow($A, $B); $follow($B, $A);
nx_db()->prepare('INSERT INTO chat_blocks (owner, blocked, created) VALUES (?, ?, ?)')->execute([$B['id'], $A['id'], time()]);
t(!array_filter($log($A), fn($i) => $i['other'] === nx_cid_out($B['id'])) && $log($B) === [] && $raw($B['id']) > 0, 'Blockierte in der Ansicht ausgeblendet');
gf_care();
t($raw($B['id']) === 0 && !array_filter($log($A), fn($i) => $i['other'] === nx_cid_out($B['id'])), 'gf_care löscht Einträge zwischen Blockierten');

// ---------- gesperrt ----------
$reset(); $set($A, 'log_on', '1'); $follow($A, $B);
nx_db()->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$B['id']]);
t($log($A) === [] && $act($A, 'flog_get')['items'] === [] && gf_export([$A['id']], $A['uid']) === ['entries' => []], 'gesperrte Person in Ansicht und Export ausgeblendet');
nx_db()->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$B['id']]);
nc_db()->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, 0, 1, \'\', \'\', 1)')->execute([$B['id']]);
t($log($A) === [], 'Community-Sperre blendet auch aus');
nc_db()->exec('DELETE FROM comm_sanctions');
site_db()->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$B['uid']]);
t($log($A) === [], 'deaktiviertes Konto ausgeblendet');
site_db()->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$B['uid']]);
t(count($log($A)) === 1, 'danach wieder sichtbar');

// ---------- Fristen und Obergrenze ----------
$reset(); $set($A, 'log_on', '1'); $age(400 * 86400);
$ins = gf_db()->prepare('INSERT INTO gc_friendlog (vrc_id, at, kind, other) VALUES (?, ?, \'follow_out\', ?)');
foreach ([10, 45, 100, 200, 370] as $d) $ins->execute([$A['id'], time() - $d * 86400, $B['id']]);
t(count($log($A)) === 2, 'Ansicht zeigt nie Abgelaufenes (90 Tage)');
gf_care(); t($raw($A['id']) === 2, 'gf_care löscht Abgelaufenes');
foreach ([100, 200] as $d) $ins->execute([$A['id'], time() - $d * 86400, $B['id']]);
$set($A, 'log_days', '365'); t(count($log($A)) === 4 && $act($A, 'flog_get')['settings']['log_days'] === 365, '365 Tage');
$set($A, 'log_days', '30'); t($raw($A['id']) === 1, 'kürzere Frist wirkt sofort');
$t0 = time(); for ($k = 0; $k < GF_MAX + 5; $k++) $ins->execute([$A['id'], $t0 - 100 - $k, $B['id']]);
$follow($A, $C);
t($raw($A['id']) === GF_MAX && count($log($A)) === GF_MAX && $kinds($A)[0] === 'follow_out' && $log($A)[0]['other'] === nx_cid_out($C['id']), 'höchstens 500, die ältesten fallen weg');
$ins->execute([$A['id'], time() - 500 * 86400, $B['id']]);
t(gf_care() === 1, 'gf_care wiederholbar');
t(gf_care() === 0, 'zweiter Lauf ändert nichts');

// ---------- gf_care als Sicherheitsnetz ----------
$reset(); $set($A, 'log_on', '1'); $set($B, 'log_on', '1'); $age(1000);
$ins2 = gf_db()->prepare('INSERT INTO gc_friendlog (vrc_id, at, kind, other, ref) VALUES (?, ?, ?, ?, 1)');
$ins2->execute([$C['id'], time(), 'follow_out', $A['id']]);          // C hat kein Log
$ins2->execute([$A['id'], time(), 'follow_in', $B['id']]);           // B ohne follow_visible
$ins2->execute([$A['id'], time(), 'meet', $B['id']]);                // niemand meet_on
$ins2->execute([$A['id'], time() - 5000, 'friend', $B['id']]);       // älter als die Einwilligung
$ins2->execute([$A['id'], time(), 'unsinn', $B['id']]);
$ins2->execute([$A['id'], time(), 'friend', $B['id']]);
t(count($log($A)) === 1 && $log($C) === [], 'Ansicht zeigt nur Gedecktes');
gf_care();
t($raw($C['id']) === 0 && $raw($A['id']) === 1, 'gf_care: ohne log_on, ohne Zustimmung der anderen, zu alt, unbekannte Art → gelöscht');
// nur eine Seite hat meet_on
$set($A, 'meet_on', '1'); $ins2->execute([$A['id'], time(), 'meet', $B['id']]);
t(count($log($A)) === 1, 'meet nur mit beidseitigem meet_on sichtbar'); gf_care(); t($raw($A['id']) === 1, '… und wird gelöscht');
// veraltete Fassung
gp_db()->prepare("UPDATE gc_privacy SET ver = 'alt' WHERE vrc_id = ? AND k = 'log_on'")->execute([$A['id']]);
t($log($A) === [], 'veraltete Fassung: nichts zu sehen'); gf_care(); t($raw($A['id']) === 0, '… und gelöscht');

// ---------- Gemeinsame Events ----------
$club = function (int $listed, int $adult, string $slug): int {
    cl_db()->prepare("INSERT INTO clubs (slug, name, listed, owner, created, adult) VALUES (?, ?, ?, 'x', 1, ?)")->execute([$slug, 'Club ' . $slug, $listed, $adult]);
    return (int)cl_db()->lastInsertId();
};
$event = function (int $cid, int $ends, array $going, string $title = 'Treffen', string $status = 'active', string $rsvp = 'going'): int {
    cl_db()->prepare("INSERT INTO club_events (club_id, title, starts, ends, created_by, created, status) VALUES (?, ?, ?, ?, 'x', 1, ?)")->execute([$cid, $title, $ends - 3600, $ends, $status]);
    $e = (int)cl_db()->lastInsertId();
    foreach ($going as $p) cl_db()->prepare('INSERT INTO club_rsvp (event_id, vrc_id, status, created) VALUES (?, ?, ?, 1)')->execute([$e, $p['id'], $rsvp]);
    return $e;
};
$setup = function (array $meet, array $logs) use ($reset, $set) {
    $reset(); foreach ($logs as $p) $set($p, 'log_on', '1'); foreach ($meet as $p) $set($p, 'meet_on', '1');
};
$meets = fn(array $p) => array_values(array_filter($log($p), fn($i) => $i['kind'] === 'meet'));
foreach ([['keiner', [], 0, 0], ['nur A', [$A], 0, 0], ['nur B', [$B], 0, 0], ['beide', [$A, $B], 1, 1]] as [$name, $on, $na, $nb]) {
    $setup($on, [$A, $B]); $follow($A, $B); $follow($B, $A); $age(86400);
    $event($club(1, 0, 'k' . $na . md5($name)), time() - 3600, [$A, $B]);
    gf_care(); gf_care();
    t(count($meets($A)) === $na && count($meets($B)) === $nb, "meet_on $name → " . ($na ? 'je genau ein Eintrag' : 'kein Eintrag'));
}
$m = $meets($A)[0];
t($m['event'] === 'Treffen' && $m['other'] === nx_cid_out($B['id']) && $m['at'] <= time() - 3600, 'Eintrag: Event-Titel, Person, Zeit = Event-Ende');
$x = me_export($user($A))['ghostcommunity']['friendlog']['entries'] ?? null;
t(is_array($x) && count(array_filter($x, fn($e) => $e['kind'] === 'meet')) === 1 && !array_filter($x, fn($e) => $e['vrc_id'] !== $A['id']), 'Export (me_export): nur eigene Einträge');
$x = gf_export([$B['id']], $B['uid'])['entries'];
t($x !== [] && !str_contains(json_encode($x), '"other":"' . $A['id'] . '"') && str_contains(json_encode($x), nx_cid_out($A['id'])), 'Export: „other“ als öffentliche Kennung');
t(gf_export([$B['id']], $A['uid']) === ['entries' => []] && !str_contains(json_encode(me_export($user($C))['ghostcommunity']['friendlog'] ?? []), nx_cid_out($A['id'])), 'Export: nie fremde Logs');
$set($B, 'meet_on', '0');
t($meets($A) === [] && $meets($B) === [] && $raw($A['id']) > 0, 'Widerruf meet_on: Event-Einträge auf beiden Seiten gelöscht, Rest bleibt');
$set($B, 'meet_on', '1'); gf_care();
t($meets($A) === [] && $meets($B) === [], 'nach erneutem Einschalten wird das alte Event nicht nachgetragen');
// Grenzen
$setup([$A, $B], [$A, $B]); $follow($A, $B); $follow($B, $A); $age(10 * 86400);
$ok = $club(1, 0, 'ok'); $event($ok, time() - 49 * 3600, [$A, $B]); $event($ok, time() + 3600, [$A, $B]); $event($club(0, 0, 'priv'), time() - 60, [$A, $B]);
$event($club(1, 1, 'ad'), time() - 60, [$A, $B]); $event($ok, time() - 60, [$A, $B], 'Abgesagt', 'cancelled'); $event($ok, time() - 60, [$A, $B], 'Vielleicht', 'active', 'maybe');
gf_care();
t($meets($A) === [] && $meets($B) === [], 'kein meet: älter als 48 h, noch nicht vorbei, nicht gelistet, 18+, abgesagt, nur „vielleicht“');
$setup([$A, $B], [$A, $B]); $follow($A, $B); $age(86400); $event($club(1, 0, 'f1'), time() - 60, [$A, $B]); gf_care();
t($meets($A) === [] && $meets($B) === [], 'ohne Freundschaft kein meet');
$setup([$A, $B], [$A, $B]); $follow($A, $B); $event($club(1, 0, 'f2'), time() - 7200, [$A, $B]); $follow($B, $A); nc_db()->exec('UPDATE gc_privacy SET at = at - 86400'); gf_care();
t($meets($A) === [], 'Freundschaft erst nach dem Event: kein meet');
$setup([$A, $B], [$A, $B]); $follow($A, $B); $follow($B, $A); nc_db()->exec('UPDATE comm_follows SET created = created - 86400'); $event($club(1, 0, 'f3'), time() - 7200, [$A, $B]); gf_care();
t($meets($A) === [], 'Zustimmung erst nach dem Event: kein meet');
$setup([$A, $B], [$B]); $follow($A, $B); $follow($B, $A); $age(86400); $event($club(1, 0, 'f4'), time() - 60, [$A, $B]); gf_care();
t($raw($A['id']) === 0 && count($meets($B)) === 1, 'ohne eigenes Log kein Eintrag, die andere Seite (mit Log) schon');
// Freundschaft endet still, Club wird unsichtbar, „Alles löschen“
$setup([$A, $B], [$A, $B]); $follow($A, $B); $follow($B, $A); $age(86400); $cid = $club(1, 0, 'f5'); $event($cid, time() - 60, [$A, $B]); gf_care();
$follow($B, $A, false); gf_care();
t(count($meets($A)) === 1 && count($meets($B)) === 1, 'Freundschaft endet: Einträge bleiben, kein Hinweis');
cl_db()->exec('UPDATE clubs SET listed = 0');
t($meets($A) === [], 'Club nicht mehr gelistet: Eintrag ausgeblendet');
cl_db()->exec('UPDATE clubs SET listed = 1');
$follow($B, $A); nc_db()->exec('UPDATE comm_follows SET created = created - 86400');
$r = $act($A, 'flog_clear'); gf_care();
t($r['items'] === [] && $log($A) === [] && count($meets($B)) === 1, '„Alles löschen“ leert nur mein Log; gf_care trägt das Event nicht neu ein');

// ---------- Gemeinsame Events: was später passiert ----------
/** A und B befreundet, beide mit Log und meet_on seit gestern, ein beendetes Event; $clubSql/$evSql ändern Club bzw. Event vor dem Aufräumen */
$both = function (string $title = 'Treffen', string $clubSql = '', string $evSql = '') use ($setup, $follow, $age, $club, $event, $A, $B): array {
    $setup([$A, $B], [$A, $B]); $follow($A, $B); $follow($B, $A); $age(86400);
    $cid = $club(1, 0, 's' . bin2hex(random_bytes(3)));
    if ($clubSql) cl_db()->exec("UPDATE clubs SET $clubSql WHERE id = $cid");
    $eid = $event($cid, time() - 3600, [$A, $B], $title);
    if ($evSql) cl_db()->exec("UPDATE club_events SET $evSql WHERE id = $eid");
    return [$cid, $eid];
};
$rawMeet = fn(): int => (int)gf_run("SELECT COUNT(*) FROM gc_friendlog WHERE kind = 'meet'")->fetchAll(PDO::FETCH_COLUMN)[0];
foreach (['Zusage zurückgezogen' => "DELETE FROM club_rsvp WHERE vrc_id = '{$B['id']}'", 'Event abgesagt' => "UPDATE club_events SET status = 'cancelled'", 'Event gelöscht' => 'DELETE FROM club_events',
    'Event in die Zukunft verlegt' => 'UPDATE club_events SET ends = ends + 86400', 'Club nicht mehr gelistet' => 'UPDATE clubs SET listed = 0', 'Club jetzt 18+' => 'UPDATE clubs SET adult = 1', 'Club gelöscht' => 'DELETE FROM clubs',
    'Club jetzt Safe Space' => 'UPDATE clubs SET safe_space = 1', 'Event jetzt Pride' => 'UPDATE club_events SET pride = 1', 'Titel jetzt sensibel' => "UPDATE club_events SET title = 'Queerer Abend'"] as $name => $sql) {
    $both(); gf_care(); $was = $rawMeet(); cl_db()->exec($sql);
    $hid = $meets($A) === [] && $meets($B) === [] && !str_contains(json_encode(gf_export([$A['id']], $A['uid'])), 'meet'); gf_care();
    t($was === 2 && $hid && $rawMeet() === 0, "$name: Eintrag auf beiden Seiten sofort weg, gf_care löscht ihn");
}

// ---------- Sensible Clubs und Events (Art. 9 DSGVO): nie im Log ----------
foreach (['Safe Space' => ['Treffen', 'safe_space = 1', ''], 'Pride' => ['Treffen', '', 'pride = 1'], 'gesperrt' => ['Treffen', '', 'nolog = 1'], 'Titel' => ['LGBTQIA+ Stammtisch', '', ''], 'Flagge im Titel' => ['Treffen 🏳️‍🌈', '', ''],
    'Club-Name' => ['Treffen', "name = 'Schwul und Pelz'", ''], 'Club-Text' => ['Treffen', "descr = 'Selbsthilfe bei Depression'", ''], 'Event-Text' => ['Treffen', '', "descr = 'für trans Menschen'"]] as $name => $x) {
    $both(...$x); gf_care(); t($rawMeet() === 0, "sensibel ($name): kein Eintrag");
}
foreach (['Transport-Runde', 'Trance Nacht', 'Traumabend', 'Rainbow Six', 'Partyabend', 'Christmas Party'] as $x) { $both($x); gf_care(); t(count($meets($A)) === 1, "unverfänglich: „{$x}“ wird notiert"); }
// Merkmal fällt später weg (über die echten Wege in clubs.php): bleibt gesperrt, auch innerhalb der 48 h
$who = gid_who($user($A));
$own = function (int $cid) use ($A) { cl_db()->prepare("UPDATE clubs SET owner = ? WHERE id = ?")->execute([$A['id'], $cid]); cl_db()->prepare("INSERT OR IGNORE INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, 'owner', 'active', 1)")->execute([$cid, $A['id']]); };
$nolog = fn(int $eid): int => (int)cl_event_row($eid)['nolog'];
foreach (['Safe Space' => ['safe_space = 1', ['safe_space' => 0]], '18+' => ['adult = 1', null], 'nicht gelistet' => ['listed = 0', ['listed' => 1]], 'Name' => ["name = 'Queer Lounge'", ['name' => 'Lounge']]] as $name => [$sql, $in]) {
    [$cid, $eid] = $both('Treffen', $sql); $own($cid);
    if ($in) cl_update($who, (string)$cid, $in); else { $GLOBALS['cl_adult_ok'] = true; cl_update($who, (string)$cid, ['adult' => 0]); unset($GLOBALS['cl_adult_ok']); }
    gf_care(); $c = cl_get((string)$cid);
    t($nolog($eid) === 1 && $rawMeet() === 0 && empty($c['safe_space']) && empty($c['adult']) && !empty($c['listed']), "Merkmal „{$name}“ nach dem Event entfernt: kein Eintrag");
}
[$cid, $eid] = $both('Treffen', '', 'pride = 1'); $own($cid);
cl_event_save($who, (string)$cid, ['id' => $eid, 'title' => 'Abend', 'starts' => time() - 60, 'ends' => time() + 60, 'pride' => 0]);
t($nolog($eid) === 1 && (int)cl_event_row($eid)['pride'] === 0, '„Pride“ am Event entfernt: bleibt gesperrt');
[$cid, $eid] = $both(); $own($cid); gf_care(); cl_update($who, (string)$cid, ['safe_space' => 1, 'rules' => 'Seid nett zueinander.']); cl_update($who, (string)$cid, ['safe_space' => 0]);
t($nolog($eid) === 1 && $meets($B) === [], 'Merkmal nur kurz gesetzt: schon notierte Events verschwinden dauerhaft');
[$cid, $eid] = $both('Treffen', 'listed = 0', 'ends = ends + 90000'); $own($cid); cl_update($who, (string)$cid, ['listed' => 1]);
t($nolog($eid) === 0, 'vor der Veröffentlichung geplantes Event bleibt möglich');

// ---------- Gleichzeitig gefolgt, viele Logs, deaktiviert, doppelte Verbindung ----------
$reset(); $set($A, 'log_on', '1'); $age(100);
$sek = time() - 5;   // einmal lesen: sonst liegen die Einträge beim Sekundenwechsel nicht im selben Moment
foreach ([1, 2] as $x) gf_run("INSERT INTO gc_friendlog (vrc_id, at, kind, other) VALUES (?, ?, 'friend', ?)", [$A['id'], $sek, $B['id']]);
t($kinds($A) === ['friend'], 'im selben Moment gefolgt: nur einmal in der Ansicht');
for ($k = 1; $k <= 120; $k++) gf_run("INSERT INTO gc_friendlog (vrc_id, at, kind, other) VALUES (?, ?, 'friend', ?)", ['gn_9' . (100000 + $k), time(), $B['id']]);
t(gf_care() === 120 && $raw() === 2, 'gf_care räumt über mehrere Gruppen auf');
$F = $mk('f'); $follow($A, $F); site_db()->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$F['uid']]);
t(!in_array(nx_cid_out($F['id']), array_column($log($A), 'other'), true) && !isset($GLOBALS['__nc_person_cache']), 'deaktiviertes GhostID-Konto ausgeblendet, Zwischenspeicher wieder weg');
$reset(); $G = $mk('g', true); $set($G, 'log_on', '1'); $set($G, 'follow_visible', '1'); $set($A, 'log_on', '1'); $follow($G, $A); $follow($G, $C);
$H = $mk('h', true); vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$G['vid'], $H['uid']]);   // Altbestand: neu geht das nicht mehr
t(err(fn() => $log($G)) !== '' && err(fn() => $log($H)) !== '' && gf_visible($G['vid'], $G['uid']) === [] && gf_visible($G['vid'], $H['uid']) === [] && $kinds($A) === [], 'VRChat-ID an zwei Konten: kein Log, bei anderen kein „folgt dir“');
gf_care(); t($raw() === 0, '… und gf_care löscht beides');
vrc_disconnect($H['uid'], false); vrc_disconnect($G['uid'], false);
t(GC_RATE['flog_'][1] <= 60, 'eigene Mengenbremse');

// ---------- Kennungswechsel ----------
$reset(); $D = $mk('d'); $set($D, 'log_on', '1'); $set($B, 'log_on', '1'); $set($D, 'follow_visible', '1'); $follow($D, $B); $follow($D, $C);
t($raw($D['id']) === 2 && $raw($B['id']) === 1, 'vorher');
vrc_save_account($D['uid'], ['id' => $D['vid'], 'displayName' => 'VR d'], ['auth' => 'x']);
gid_who($user($D));   // Zusammenführen gn_ → VRChat-ID
t($raw($D['id']) === 0 && $raw($D['vid']) === 0 && $raw($B['id']) === 0 && $act($D, 'flog_get')['settings']['log_on'] === false, 'VRChat verbunden: Log und „folgt dir“ beim Gegenüber gelöscht, neu gefragt');
$set($D, 'log_on', '1'); $follow($D, $C, false); $follow($D, $C);
t($raw($D['vid']) === 2, 'unter der neuen Kennung');
vrc_disconnect($D['uid'], false);
t($raw($D['vid']) === 0, 'VRChat getrennt: laufendes Log sofort gelöscht');
// dieselbe Kennung an einem anderen Konto: nie ein fremdes Log
gf_db()->prepare('INSERT INTO gc_friendlog (vrc_id, at, kind, other) VALUES (?, ?, \'follow_out\', ?)')->execute([$D['vid'], time() - 100, $C['id']]);
$E = $mk('e', false); vrc_save_account($E['uid'], ['id' => $D['vid'], 'displayName' => 'VR e'], ['auth' => 'x']); gid_who($user($E));
$set($E, 'log_on', '1');
t($log($E) === [] && $raw($D['vid']) === 0, 'Kennung an anderem Konto: keine alten Einträge');

// ---------- Konto löschen ----------
$reset(); $set($A, 'log_on', '1'); $set($B, 'log_on', '1'); $set($C, 'log_on', '1'); $follow($A, $B); $follow($B, $A); $follow($C, $A); $follow($C, $B);
t(konto_loeschen($user($A)) === [] && $raw($A['id']) === 0, 'Konto gelöscht: eigene Einträge weg');
$st = gf_db()->prepare('SELECT COUNT(*) FROM gc_friendlog WHERE other = ?'); $st->execute([$A['id']]);
t((int)$st->fetchColumn() === 0 && $raw($B['id']) === 0 && $raw($C['id']) === 1, '… und alle Einträge über die Person, andere bleiben');

// ---------- Ansicht ----------
$h = gch_view('friendlog', ['id' => 'friendlog', 'ic' => '📜', 'l' => 'Freundes-Log', 'd' => '', 'me' => $user($B)]);
t(str_contains($h, 'sz-m') && substr_count($h, 'sz-m') === 2 && str_contains($h, 'sz-xl') && substr_count($h, 'data-fl=') === 4 && !preg_match('~<input[^>]+checked~', $h) && str_contains($h, 'trennst oder wechselst') && !str_contains($h, '<script'), 'Ansicht: zwei M, eine XL, vier Schalter, nichts vorausgewählt, Hinweis zum VRChat-Wechsel');
preg_match_all('~aria-describedby="([^"]+)"~', $h, $dd);
t(count($dd[1]) === 3 && !array_filter($dd[1], fn($x) => !str_contains($h, 'id="' . $x . '"')) && str_contains($h, 'Freundschaft auch ohne diesen Schalter') && str_contains($h, 'Safe-Space-Clubs werden nie notiert'), 'Ansicht: Erklärung je Schalter verknüpft, Ausnahmen genannt');
$tsv = (string)file_get_contents($root . '/assets/i18n/site-gc-e7log.tsv');
preg_match_all('~<p class="muted"[^>]*>([^<]+)</p>~', $h, $pp);
t($pp[1] && !array_filter($pp[1], fn($x) => $x !== 'Lädt …' && !str_contains("\n" . $tsv, "\n" . $x . "\t")) && !array_filter(explode("\n", trim($tsv)), fn($l) => substr_count($l, "\t") !== 3), 'Erklärtexte übersetzt (EN, FR, JA)');
t(str_contains(gch_view('friendlog', ['id' => 'friendlog', 'ic' => '', 'l' => '', 'd' => '', 'me' => ['preview' => 5]]), 'nur lesen'), 'Ansicht als Rolle: Hinweis');
t(isset(gch_scripts('friendlog')['assets/js/gc-friendlog.js'], gch_styles('friendlog')['assets/css/gc-friendlog.css']), 'Skript und Stylesheet eingehängt');
t(!preg_match('~innerHTML|insertAdjacentHTML|outerHTML~', (string)file_get_contents($root . '/assets/js/gc-friendlog.js')), 'Namen und Titel nur als Text (kein HTML)');
foreach (['api.php', 'search.php', 'inc/modules/webapi.php', 'inc/modules/activitypub.php', 'botapi.php'] as $f) if (is_file($root . '/' . $f)) t(!preg_match('~gc_friendlog|gf_visible|gcfriendlog~', (string)file_get_contents($root . '/' . $f)), "Log kommt nicht in $f vor");

echo "\n$n Prüfungen, $fails Fehler\n";
if (!$fails) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($tmp); }
else echo "Arbeitsordner: $tmp\n";
ob_end_flush();
exit($fails ? 1 : 0);
