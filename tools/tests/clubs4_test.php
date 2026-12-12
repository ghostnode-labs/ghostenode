<?php
/**
 * Tests 9.9 Clubs & Events 4 (inc/modules/clubs4.php, event.php): Aufgabenliste, Spenden-/Unterstützer-Ziele (nur https-Links, keine Zahlung),
 * Anwesenheit & Punkte (Opt-in, Löschen), Chat-Verknüpfung (Rechte), Bühnen-Modus (Hand heben, Sprechrecht), Abzeichen, Einzel-iCal mit Erinnerung, Event-Seite.
 * Nur Testdaten – keine echten Konten.
 *   php tools/tests/clubs4_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/clubs4_test.php     (gegen ein lokales Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnd4-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/nexus.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/nexusacct.php';
require $root . '/inc/modules/clubs.php';
require $root . '/inc/modules/nexuslic.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$tag = bin2hex(random_bytes(3));
$vid = fn(string $k) => 'usr_' . substr(hash('sha256', $k . $tag), 0, 8) . '-1111-2222-3333-' . substr(hash('sha256', 'x' . $k . $tag), 0, 12);
$W = [];
foreach (['owner', 'mod', 'mem', 'mem2', 'out'] as $k) {
    $W[$k] = ['vrc_id' => $vid($k), '_mod' => false, '_nsfw' => false, '_docs' => false];
    nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, \'\', 0, 0, 0, 0)')->execute([$vid($k), 'N-' . $k, time(), time()]);
}
$slug = 'c4-' . $tag;
cl_action($W['owner'], 'create', ['name' => 'Neun-Neun-Test', 'slug' => $slug, 'join_mode' => 'open']);
foreach (['mod', 'mem', 'mem2'] as $k) cl_action($W[$k], 'join', ['club' => $slug]);
cl_action($W['owner'], 'mod_role', ['club' => $slug, 'target' => $W['mod']['vrc_id'], 'role' => 'mod']);
$start = time() + 3600;
$ev = cl_action($W['owner'], 'event_save', ['club' => $slug, 'title' => 'Bühnenabend', 'starts' => $start, 'ends' => $start + 7200, 'place' => 'Welt X, Instanz Y', 'descr' => "Zeile1\nZeile2; mit, Zeichen"]);
$eid = (int)$ev['id'];
t($eid > 0, 'Vorbereitung: Club + Event (' . $engine . ')');
t(setting('clubs_schema4', '') === CL4_SCHEMA, 'Migration: Tabellen angelegt, Markierung gesetzt');

// ---------- ✅ Aufgabenliste ----------
t(throws(fn() => cl_action($W['out'], 'task_list', ['club' => $slug]), '/Mitglieder/'), 'Aufgaben: Nicht-Mitglied sieht nichts');
$r = cl_action($W['mem'], 'task_add', ['club' => $slug, 'event' => $eid, 'title' => 'Welt aufbauen', 'assignee' => 'me']);
t($r['total'] === 1 && $r['items'][0]['mine'] === true, 'Aufgaben: Mitglied trägt ein und übernimmt');
$tid = $r['items'][0]['id'];
t(throws(fn() => cl_action($W['mem'], 'task_add', ['club' => $slug, 'event' => $eid, 'title' => 'x']), '/mindestens 2/'), 'Aufgaben: zu kurz abgelehnt');
t(throws(fn() => cl_action($W['mem'], 'task_add', ['club' => $slug, 'event' => 999999, 'title' => 'Fremd']), '/nicht gefunden/'), 'Aufgaben: Event eines anderen/unbekannten wird abgelehnt');
t(throws(fn() => cl_action($W['mem2'], 'task_set', ['club' => $slug, 'id' => $tid, 'assignee' => 'me']), '/schon jemand/'), 'Aufgaben: fremde Aufgabe nicht wegnehmen');
t(throws(fn() => cl_action($W['mem2'], 'task_set', ['club' => $slug, 'id' => $tid, 'assignee' => '']), '/Leitung/'), 'Aufgaben: Zuweisung nicht ohne Leitung löschen');
t(throws(fn() => cl_action($W['mem'], 'task_add', ['club' => $slug, 'event' => $eid, 'title' => 'Für andere', 'assignee' => $W['mem2']['vrc_id']]), '/Leitung/'), 'Aufgaben: fremde zuweisen nur Leitung');
$r = cl_action($W['mod'], 'task_add', ['club' => $slug, 'event' => $eid, 'title' => 'Musik klären', 'assignee' => $W['mem2']['vrc_id']]);
t($r['total'] === 2, 'Aufgaben: Leitung weist zu');
$r = cl_action($W['mem2'], 'task_set', ['club' => $slug, 'id' => $tid, 'done' => 1]);
t($r['done'] === 1, 'Aufgaben: abhaken');
t(throws(fn() => cl_action($W['mem2'], 'task_delete', ['club' => $slug, 'id' => $tid]), '/Leitung/'), 'Aufgaben: Löschen nur Leitung oder Ersteller');
$r = cl_action($W['mem'], 'task_delete', ['club' => $slug, 'id' => $tid]);
t($r['total'] === 1, 'Aufgaben: Ersteller löscht');
t(cl_action($W['mem'], 'task_list', ['club' => $slug, 'event' => 0])['total'] === 0, 'Aufgaben: Club-Liste getrennt von Event-Liste');

// ---------- 🎯 Ziele ----------
t(throws(fn() => cl_action($W['mem'], 'goal_save', ['club' => $slug, 'title' => 'Server', 'url' => 'https://ko-fi.com/x']), '/Club-Leitung/'), 'Ziele: nur Leitung');
foreach (['http://ko-fi.com/x', 'javascript:alert(1)', 'https://user:pw@ko-fi.com/x', 'https://localhost/x', 'https://ko-fi.com/x y', '//ko-fi.com/x', 'https://ko-fi.com/"onmouseover="x', 'data:text/html,1'] as $bad)
    t(throws(fn() => cl_action($W['owner'], 'goal_save', ['club' => $slug, 'title' => 'Server', 'url' => $bad]), '/Ziel-Link/'), 'Ziele: Link abgelehnt: ' . substr($bad, 0, 30));
$r = cl_action($W['owner'], 'goal_save', ['club' => $slug, 'title' => 'Neuer Server', 'url' => 'https://ko-fi.com/mein-club', 'target' => 200, 'current' => 50, 'unit' => '€']);
t($r['goals'][0]['percent'] === 25 && $r['goals'][0]['host'] === 'ko-fi.com', 'Ziele: gespeichert, 25 %, Host ko-fi.com');
$r = cl_action($W['owner'], 'goal_save', ['club' => $slug, 'id' => $r['goals'][0]['id'], 'title' => 'Neuer Server', 'url' => 'https://ko-fi.com/mein-club', 'target' => 200, 'current' => 500]);
t($r['goals'][0]['percent'] === 100, 'Ziele: Fortschritt bei 100 % gedeckelt');
cl_action($W['owner'], 'goal_save', ['club' => $slug, 'title' => 'Ziel zwei']); cl_action($W['owner'], 'goal_save', ['club' => $slug, 'title' => 'Ziel drei']);
t(throws(fn() => cl_action($W['owner'], 'goal_save', ['club' => $slug, 'title' => 'Ziel vier']), '/Höchstens/'), 'Ziele: höchstens 3');
$v = cl_action($W['out'], 'view', ['club' => $slug]);
t(count($v['goals']) === 3 && $v['goals'][0]['url'] === 'https://ko-fi.com/mein-club', 'Ziele: in der Club-Ansicht für alle sichtbar');
$log = nc_db()->query("SELECT detail FROM club_modlog WHERE action LIKE 'Ziel%'")->fetchAll(PDO::FETCH_COLUMN);
t($log && !preg_grep('#ko-fi|https#', $log), 'Ziele: Protokoll enthält nie die Adresse');
cl_action($W['owner'], 'goal_delete', ['club' => $slug, 'id' => $v['goals'][2]['id']]);

// ---------- ⭐ Anwesenheit & Punkte ----------
cl_action($W['mem'], 'rsvp', ['id' => $eid, 'status' => 'going']); cl_action($W['mem2'], 'rsvp', ['id' => $eid, 'status' => 'going']);
$a = cl_action($W['mem'], 'attend', ['club' => $slug]);
t($a['optin'] === false && $a['board'] === [], 'Punkte: ohne Opt-in keine Rangliste');
cl_action($W['owner'], 'door_check', ['id' => $eid, 'target' => $W['mem']['vrc_id'], 'on' => 1]);
t(cl_action($W['mem'], 'attend', ['club' => $slug])['mine']['points'] === 0, 'Punkte: Einlass ohne Opt-in zählt nicht');
cl_action($W['mem'], 'attend_set', ['club' => $slug, 'on' => 1]);
cl_action($W['owner'], 'door_check', ['id' => $eid, 'target' => $W['mem']['vrc_id'], 'on' => 1]);
cl_action($W['owner'], 'door_check', ['id' => $eid, 'target' => $W['mem2']['vrc_id'], 'on' => 1]);
$a = cl_action($W['mem'], 'attend', ['club' => $slug]);
t($a['optin'] && $a['mine']['points'] === CL4_POINTS && $a['mine']['events'] === 1, 'Punkte: mit Opt-in 10 Punkte je Event, nicht doppelt');
t(count($a['board']) === 1 && $a['board'][0]['vrc_id'] === $W['mem']['vrc_id'], 'Punkte: Rangliste nur mit Opt-in-Personen (mem2 fehlt)');
cl_action($W['owner'], 'door_check', ['id' => $eid, 'target' => $W['mem']['vrc_id'], 'on' => 0]);
t(cl_action($W['mem'], 'attend', ['club' => $slug])['mine']['points'] === 0, 'Punkte: Haken zurück nimmt Punkte zurück');
cl_action($W['owner'], 'door_check', ['id' => $eid, 'target' => $W['mem']['vrc_id'], 'on' => 1]);
$a = cl_action($W['mem'], 'attend_set', ['club' => $slug, 'on' => 0]);
t($a['optin'] === false && (int)nc_db()->query("SELECT COUNT(*) FROM club_points WHERE vrc_id = '" . $W['mem']['vrc_id'] . "'")->fetchColumn() === 0, 'Punkte: Opt-out löscht alle eigenen Punkte');
cl_action($W['mem2'], 'attend_set', ['club' => $slug, 'on' => 1]); cl_action($W['owner'], 'door_check', ['id' => $eid, 'target' => $W['mem2']['vrc_id'], 'on' => 1]);
cl_action($W['mem2'], 'leave', ['club' => $slug]);
t((int)nc_db()->query("SELECT COUNT(*) FROM club_points WHERE vrc_id = '" . $W['mem2']['vrc_id'] . "'")->fetchColumn() === 0 && (int)nc_db()->query("SELECT COUNT(*) FROM club_attend_opt WHERE vrc_id = '" . $W['mem2']['vrc_id'] . "'")->fetchColumn() === 0, 'Punkte: Verlassen des Clubs löscht Anwesenheit und Opt-in');
cl_action($W['mem2'], 'join', ['club' => $slug]);

// ---------- 💬 Chat-Verknüpfung ----------
$c = cl_action($W['mem'], 'chat', ['club' => $slug]);
t($c['linked'] === false && $c['can_link'] === false && $c['rooms'] === [], 'Chat: ohne Verknüpfung leer, Mitglied darf nicht verknüpfen');
t(throws(fn() => cl_action($W['mod'], 'chat_link', ['club' => $slug, 'space' => 'irgendwas']), '/Besitzer/'), 'Chat: Moderator darf nicht verknüpfen');
t(throws(fn() => cl_action($W['owner'], 'chat_link', ['club' => $slug, 'space' => 'gibt-es-nicht']), '/gehört nicht dir|nicht/'), 'Chat: unbekannter Raum abgelehnt');
t(cl_action($W['owner'], 'chat_link', ['club' => $slug, 'space' => ''])['linked'] === false, 'Chat: Verknüpfung lösen ist erlaubt');
t(throws(fn() => cl_action($W['out'], 'chat', ['club' => $slug]), '/Mitglieder/'), 'Chat: Nicht-Mitglied sieht nichts');
// positiver Weg: ein eigener Raum (Testdaten direkt angelegt) – verknüpfen darf nur die Besitzer:in des Clubs UND des Raums
require_once $root . '/inc/modules/vrchat.php'; require_once $root . '/inc/modules/rooms.php'; require_once $root . '/inc/modules/spaces.php';
$ownUid = 880000 + random_int(1, 9999); $otherUid = $ownUid + 1;
foreach ([[$ownUid, $W['owner']['vrc_id']], [$otherUid, $W['mod']['vrc_id']]] as [$u, $v]) vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, me_json, connected_at) VALUES (?, ?, 'x', 'x', '{}', ?)")->execute([$u, $v, time()]);
$spSlug = 'raum-' . $tag; $spId = 0;
foreach ([[$spSlug, $ownUid], ['fremd-' . $tag, $otherUid]] as [$sl, $own]) {
    cs_db()->prepare("INSERT INTO cs_spaces (slug, name, owner_id, status, created, updated) VALUES (?, ?, ?, 'active', ?, ?)")->execute([$sl, 'Raum ' . $sl, $own, time(), time()]);
    $id = (int)cs_db()->lastInsertId(); if ($sl === $spSlug) $spId = $id;
    cs_db()->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, 'owner', 'active', ?)")->execute([$id, $own, time()]);
}
t(throws(fn() => cl_action($W['owner'], 'chat_link', ['club' => $slug, 'space' => 'fremd-' . $tag]), '/gehört nicht dir/'), 'Chat: fremder Raum lässt sich nicht verknüpfen');
$r = cl_action($W['owner'], 'chat_link', ['club' => $slug, 'space' => $spSlug]);
t($r['linked'] && $r['space']['slug'] === $spSlug && $r['member'] === true && count($r['rooms']) >= 1, 'Chat: eigener Raum verknüpft, Besitzer:in sieht die Kanäle');
$r = cl_action($W['mem'], 'chat', ['club' => $slug]);
t($r['linked'] && $r['member'] === false && $r['rooms'] === [] && $r['space']['name'] !== '', 'Chat: Club-Mitglied ohne Raum-Mitgliedschaft sieht keine Kanäle (nur Hinweis)');
cl_action($W['owner'], 'chat_link', ['club' => $slug, 'space' => '']);

// ---------- 🎤 Bühne ----------
t(throws(fn() => cl_action($W['mem'], 'stage_hand', ['club' => $slug, 'event' => $eid, 'on' => 1]), '/nicht geöffnet/'), 'Bühne: Hand heben nur bei offener Bühne');
t(throws(fn() => cl_action($W['mem'], 'stage_open', ['club' => $slug, 'event' => $eid]), '/Club-Leitung/'), 'Bühne: nur Leitung öffnet');
$s = cl_action($W['mod'], 'stage_open', ['club' => $slug, 'event' => $eid, 'open' => 1]);
t($s['open'] && $s['mine']['role'] === 'speaker', 'Bühne: Leitung öffnet und ist Sprecher');
$s = cl_action($W['mem'], 'stage', ['club' => $slug, 'event' => $eid]);
t($s['open'] && $s['mine']['role'] === 'listener', 'Bühne: Mitglieder sind Zuhörer');
cl_action($W['mem'], 'stage_hand', ['club' => $slug, 'event' => $eid, 'on' => 1]); cl_action($W['mem2'], 'stage_hand', ['club' => $slug, 'event' => $eid, 'on' => 1]);
$s = cl_action($W['mem'], 'stage', ['club' => $slug, 'event' => $eid]);
t($s['mine']['hand'] && count($s['hands']) === 1 && $s['hands'][0]['vrc_id'] === $W['mem']['vrc_id'], 'Bühne: Zuhörer sieht nur die eigene Hand');
$s = cl_action($W['mod'], 'stage', ['club' => $slug, 'event' => $eid]);
t(count($s['hands']) === 2 && $s['hands'][0]['vrc_id'] === $W['mem']['vrc_id'], 'Bühne: Leitung sieht die Liste in Reihenfolge');
t(throws(fn() => cl_action($W['mem'], 'stage_grant', ['club' => $slug, 'event' => $eid, 'target' => $W['mem']['vrc_id'], 'role' => 'speaker']), '/Club-Leitung/'), 'Bühne: Zuhörer kann sich kein Sprechrecht geben');
t(throws(fn() => cl_action($W['mod'], 'stage_grant', ['club' => $slug, 'event' => $eid, 'target' => $W['out']['vrc_id'], 'role' => 'speaker']), '/aktive Mitglieder/'), 'Bühne: Sprechrecht nur für Mitglieder');
$s = cl_action($W['mod'], 'stage_grant', ['club' => $slug, 'event' => $eid, 'target' => $W['mem']['vrc_id'], 'role' => 'speaker']);
t(count($s['speakers']) === 1 && count($s['hands']) === 1, 'Bühne: Sprechrecht gibt die Hand zurück');
t(cl_action($W['mem'], 'stage', ['club' => $slug, 'event' => $eid])['mine']['role'] === 'speaker', 'Bühne: Sprecher sieht seine Rolle');
cl_action($W['owner'], 'event_save', ['club' => $slug, 'title' => 'Läuft gerade', 'starts' => time() - 60, 'ends' => time() + 3600]);
$live = (int)nc_db()->query("SELECT id FROM club_events WHERE title = 'Läuft gerade'")->fetchColumn();
t($live > 0 && cl_action($W['mem'], 'stage_now', [])['items'] === [], 'Bühne: stage_now leer, solange keine Bühne offen ist');
cl_action($W['mod'], 'stage_open', ['club' => $slug, 'event' => $live, 'open' => 1]);
$sn = cl_action($W['mem'], 'stage_now', [])['items'];
t(count($sn) === 1 && $sn[0]['role'] === 'listener' && $sn[0]['event'] === $live, 'Bühne: stage_now meldet laufendes Event mit Rolle Zuhörer');
cl_action($W['mod'], 'stage_open', ['club' => $slug, 'event' => $live, 'open' => 0]);
$s = cl_action($W['mod'], 'stage_grant', ['club' => $slug, 'event' => $eid, 'target' => $W['mem']['vrc_id'], 'role' => 'listener']);
t(count($s['speakers']) === 0, 'Bühne: Sprechrecht entziehen');
$s = cl_action($W['mod'], 'stage_open', ['club' => $slug, 'event' => $eid, 'open' => 0]);
t(!$s['open'] && (int)nc_db()->query('SELECT COUNT(*) FROM club_stage WHERE event_id = ' . $eid)->fetchColumn() === 0, 'Bühne: Schließen räumt auf');

// ---------- 🏅 Abzeichen ----------
$bd = cl4_badges([$W['mem']['vrc_id'], 'kaputt']);
t($bd === [], 'Abzeichen: ohne Lizenz-Tags nichts');
nl_schema();
nl_db()->prepare('INSERT INTO lic_keys (id, uid, roles, iat, exp, revoked, revoked_src, token, updated) VALUES (?, ?, ?, ?, 0, 0, \'\', \'\', ?)')->execute(['k' . $tag, $W['mem']['vrc_id'], 'supporter,vip,mod', time(), time()]);
$bd = cl4_badges([$W['mem']['vrc_id'], $W['mod']['vrc_id']]);
t(isset($bd[strtolower($W['mem']['vrc_id'])]) && array_column($bd[strtolower($W['mem']['vrc_id'])], 'tag') === ['supporter', 'mod'] && !isset($bd[strtolower($W['mod']['vrc_id'])]), 'Abzeichen: nur Mod/Creator/Supporter (VIP nicht), nur der Inhaber');
$v = cl_action($W['mem'], 'view', ['club' => $slug]);
$m = array_values(array_filter($v['members'], fn($x) => $x['vrc_id'] === $W['mem']['vrc_id']))[0];
t(count($m['badges']) === 2 && $m['badges'][0]['icon'] !== '', 'Abzeichen: in der Mitgliederliste');

// ---------- 📆 iCal & Event-Seite ----------
$ics = cl4_event_ics($eid, null);
t(str_contains($ics, 'BEGIN:VALARM') && str_contains($ics, 'TRIGGER:-PT30M') && str_contains($ics, 'SUMMARY:Bühnenabend') && str_contains($ics, 'Zeile1\\nZeile2\; mit\\, Zeichen'), 'iCal: Einzel-Event mit Erinnerung, Zeichen maskiert');
t(preg_match('/^(.{0,75})\r\n/m', $ics) === 1 && !preg_match('/[^\r]\n/', $ics), 'iCal: Zeilen mit CRLF');
t(str_contains(cl_ics($slug), 'TRIGGER:-PT30M'), 'iCal: Club-Abo hat jetzt auch Erinnerung');
cl_action($W['owner'], 'event_save', ['club' => $slug, 'title' => 'Nur intern', 'starts' => $start, 'ends' => $start + 3600, 'members_only' => 1]);
$mid = (int)nc_db()->query("SELECT id FROM club_events WHERE title = 'Nur intern'")->fetchColumn();
t(throws(fn() => cl4_event_ics($mid, null), '/nicht gefunden/'), 'iCal: Mitglieder-Event nicht öffentlich');
t(cl4_event_ics($mid, $W['mem']) !== '', 'iCal: Mitglied bekommt Mitglieder-Event');
$p = cl4_event_page($eid);
t($p && $p['event']['title'] === 'Bühnenabend' && count($p['goals']) === 2, 'Event-Seite: öffentliche Daten + Ziele');
t(cl4_event_page($mid) === null && cl4_event_page(987654) === null, 'Event-Seite: Mitglieder-Event und Unbekanntes → nichts');
$html = (string)file_get_contents($root . '/event.php');
t(!preg_match('/<script|onclick=/i', $html) && str_contains($html, 'rel="noopener noreferrer"') && str_contains($html, 'csrf_valid'), 'Event-Seite: kein Skript, noopener, CSRF-Prüfung');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
