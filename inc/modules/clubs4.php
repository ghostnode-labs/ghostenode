<?php
declare(strict_types=1);
/**
 * 9.9 Clubs & Events 4 – baut auf clubs.php auf (eigene Umsetzung für GhostNode):
 *   ✅ Planung:   gemeinsame Aufgabenliste je Club und je Event (Mitglieder tragen ein, übernehmen, haken ab; Leitung weist zu/löscht).
 *                 Das Planungs-Board (CryptPad-Link, clubplan.php) bleibt daneben bestehen – die Liste ist die schnelle Variante ohne Dokumente-Recht.
 *   🎯 Ziele:      Spenden-/Unterstützer-Ziele je Club: NUR Link auf die eigene Seite (Ko-fi, Liberapay …) und ein vom Club von Hand gepflegter
 *                 Fortschrittsbalken. Keine Zahlungsabwicklung, keine Provision, nichts wird geprüft oder eingezogen. Höchstens 3 Ziele.
 *   ⭐ Punkte:     Anwesenheit und Punkte – freiwillig (Opt-in je Mitglied), nur Einlass-Haken der Leitung zählen (10 Punkte je Event),
 *                 jederzeit löschbar (Opt-out löscht alle eigenen Punkte dieses Clubs), beim Verlassen des Clubs wird alles gelöscht.
 *   💬 Chat:       Club ↔ vorhandener Chat-Raum (Community-Raum, spaces.php/rooms.php): nur die Club-Besitzer:in, die zugleich den Raum besitzt,
 *                 verknüpft ihn; sichtbar sind nur Kanäle, die die Person ohnehin sehen darf (Rechte prüft rooms.php).
 *   🎤 Bühne:      Sprecher/Zuhörer/„Hand heben“ für ein Event. Das ist die ABSPRACHE-Ebene (wer darf reden, wer hat die Hand oben); die
 *                 Stummschaltung der Zuhörer setzt der Client um. Eine serverseitig erzwungene Stummschaltung im Mumble-Server wäre Rechte-Arbeit
 *                 am Voice-Abgleich (voice.php/Authenticator) und ist bewusst NICHT Teil davon.
 *   🏅 Abzeichen:  Mod/Creator/Supporter aus den Lizenz-Tags (nexuslic.php) an der Mitgliederliste – nur Anzeige.
 *   📆 ICS:        einzelnes Event als iCal mit Erinnerung (VALARM); öffentliche Event-Seite event.php.
 * Tabellen: additiv, idempotent beim ersten Zugriff (SQLite + MySQL/MariaDB), nichts wird gelöscht außer auf Wunsch der Person selbst.
 * 18+: dieses Modul öffnet nichts – cl_get() hält 18+-Clubs weiterhin hinter dem Tor.
 */
const CL4_SCHEMA = '1';
const CL4_TASK_MAX = 100;       // Aufgaben je Club bzw. Event
const CL4_GOAL_MAX = 3;
const CL4_POINTS = 10;          // Punkte je eingelassenem Event
const CL4_STAGE_SPEAKERS = 20;
const CL4_BADGE_TAGS = ['mod', 'creator', 'supporter'];

function cl4_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('clubs_schema4', '0') === CL4_SCHEMA) return;
    $db = nc_db();
    cl_schema();
    $db->exec("CREATE TABLE IF NOT EXISTS club_tasks (id INTEGER PRIMARY KEY AUTOINCREMENT, club_id INTEGER NOT NULL, event_id INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL,
        assignee TEXT NOT NULL DEFAULT '', done INTEGER NOT NULL DEFAULT 0, done_by TEXT NOT NULL DEFAULT '', created_by TEXT NOT NULL, created INTEGER NOT NULL)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_club_tasks ON club_tasks (club_id, event_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS club_goals (id INTEGER PRIMARY KEY AUTOINCREMENT, club_id INTEGER NOT NULL, title TEXT NOT NULL, url TEXT NOT NULL DEFAULT '',
        current_val INTEGER NOT NULL DEFAULT 0, target_val INTEGER NOT NULL DEFAULT 0, unit TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_club_goals ON club_goals (club_id)');
    $db->exec('CREATE TABLE IF NOT EXISTS club_attend_opt (club_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, since INTEGER NOT NULL, PRIMARY KEY (club_id, vrc_id))');
    $db->exec('CREATE TABLE IF NOT EXISTS club_points (club_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, event_id INTEGER NOT NULL, points INTEGER NOT NULL, at INTEGER NOT NULL, PRIMARY KEY (club_id, vrc_id, event_id))');
    $db->exec("CREATE TABLE IF NOT EXISTS club_chat_link (club_id INTEGER PRIMARY KEY, space_id INTEGER NOT NULL, set_by TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE TABLE IF NOT EXISTS club_stage (event_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, role TEXT NOT NULL DEFAULT \'listener\', hand INTEGER NOT NULL DEFAULT 0, hand_at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (event_id, vrc_id))');
    $db->exec('CREATE TABLE IF NOT EXISTS club_stage_state (event_id INTEGER PRIMARY KEY, opened_by TEXT NOT NULL DEFAULT \'\', opened INTEGER NOT NULL DEFAULT 0)');
    set_setting('clubs_schema4', CL4_SCHEMA);
}

function cl4_name(array $ids): array { return $ids ? nc_names(array_values(array_unique($ids))) : []; }
function cl4_event_of(array $c, int $id): array {
    $e = cl_event_row($id);
    if ((int)$e['club_id'] !== (int)$c['id']) throw new NcError('Event nicht gefunden.');
    return $e;
}

// ---------------------------------------------------------------- ✅ Planung (Aufgabenliste)

function cl4_task_pub(array $r, array $names, array $who): array {
    return ['id' => (int)$r['id'], 'event' => (int)$r['event_id'], 'title' => $r['title'], 'done' => (bool)$r['done'], 'assignee' => $r['assignee'], 'assignee_name' => (string)($names[$r['assignee']] ?? ''),
        'by' => $r['created_by'], 'by_name' => (string)($names[$r['created_by']] ?? ''), 'own' => $r['created_by'] === $who['vrc_id'], 'mine' => $r['assignee'] === $who['vrc_id'], 'created' => (int)$r['created']];
}
function cl4_tasks(array $who, array $c, int $eventId): array {
    cl_need_member($c, $who);
    if ($eventId > 0) cl4_event_of($c, $eventId);
    $st = nc_db()->prepare('SELECT * FROM club_tasks WHERE club_id = ? AND event_id = ? ORDER BY done, id LIMIT ' . CL4_TASK_MAX); $st->execute([(int)$c['id'], $eventId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $names = cl4_name(array_merge(array_column($rows, 'assignee'), array_column($rows, 'created_by')));
    return ['items' => array_map(fn($r) => cl4_task_pub($r, $names, $who), $rows), 'event' => $eventId, 'staff' => cl_is_staff($c, $who),
            'done' => count(array_filter($rows, fn($r) => (int)$r['done'] === 1)), 'total' => count($rows)];
}
function cl4_task_add(array $who, array $c, int $eventId, string $title, string $assignee): array {
    cl_need_ok($who); cl_need_member($c, $who);
    if ($eventId > 0) cl4_event_of($c, $eventId);
    $t = nc_cut(str_replace("\n", ' ', $title), 120);
    if (mb_strlen($t) < 2) throw new NcError('Aufgabe: mindestens 2 Zeichen.');
    if (nw_rate_over('clt|' . $who['vrc_id'], 40)) throw new NcError('Zu viele Aufgaben – kurz warten.');
    $n = nc_db()->prepare('SELECT COUNT(*) FROM club_tasks WHERE club_id = ? AND event_id = ?'); $n->execute([(int)$c['id'], $eventId]);
    if ((int)$n->fetchColumn() >= CL4_TASK_MAX) throw new NcError('Die Liste ist voll (höchstens ' . CL4_TASK_MAX . ' Aufgaben) – erledigte bitte löschen.');
    $a = '';
    if ($assignee === 'me') $a = (string)$who['vrc_id'];
    elseif ($assignee !== '') { cl_need_staff($c, $who); $a = cl4_active_member($c, $assignee); }
    nc_db()->prepare('INSERT INTO club_tasks (club_id, event_id, title, assignee, done, done_by, created_by, created) VALUES (?, ?, ?, ?, 0, \'\', ?, ?)')
        ->execute([(int)$c['id'], $eventId, $t, $a, (string)$who['vrc_id'], time()]);
    return ['msg' => '✅ Aufgabe eingetragen.'] + cl4_tasks($who, $c, $eventId);
}
function cl4_active_member(array $c, string $vid): string {
    $vid = strtolower(trim($vid));
    $m = cl_target_ok($c, $vid) ? cl_member((int)$c['id'], $vid) : null;
    if (!$m || $m['status'] !== 'active') throw new NcError('Nur aktive Mitglieder können eine Aufgabe übernehmen.');
    return $vid;
}
function cl4_task_row(array $c, int $id): array {
    $st = nc_db()->prepare('SELECT * FROM club_tasks WHERE id = ? AND club_id = ?'); $st->execute([$id, (int)$c['id']]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new NcError('Aufgabe nicht gefunden.');
    return $r;
}
/** Abhaken/Zuweisen: Mitglieder haken ab und übernehmen frei Aufgaben (oder geben ihre eigenen zurück); fremde zuweisen darf nur die Leitung */
function cl4_task_set(array $who, array $c, int $id, array $in): array {
    cl_need_ok($who); cl_need_member($c, $who);
    $r = cl4_task_row($c, $id); $me = (string)$who['vrc_id']; $staff = cl_is_staff($c, $who);
    $db = nc_db();
    if (array_key_exists('done', $in)) {
        $on = !empty($in['done']) && $in['done'] !== '0';
        $db->prepare('UPDATE club_tasks SET done = ?, done_by = ? WHERE id = ?')->execute([$on ? 1 : 0, $on ? $me : '', $id]);
    }
    if (array_key_exists('assignee', $in)) {
        $want = (string)$in['assignee'];
        if ($want === 'me') $new = $me;
        elseif ($want === '') { if ($r['assignee'] !== '' && $r['assignee'] !== $me && !$staff) throw new NcError('Nur die Leitung nimmt anderen eine Aufgabe ab.'); $new = ''; }
        else { cl_need_staff($c, $who); $new = cl4_active_member($c, $want); }
        if ($new === $me && $r['assignee'] !== '' && $r['assignee'] !== $me && !$staff) throw new NcError('Diese Aufgabe hat schon jemand übernommen.');
        $db->prepare('UPDATE club_tasks SET assignee = ? WHERE id = ?')->execute([$new, $id]);
    }
    return cl4_tasks($who, $c, (int)$r['event_id']);
}
function cl4_task_delete(array $who, array $c, int $id): array {
    cl_need_ok($who); cl_need_member($c, $who);
    $r = cl4_task_row($c, $id);
    if (!cl_is_staff($c, $who) && $r['created_by'] !== $who['vrc_id']) throw new NcError('Löschen darf die Leitung oder wer die Aufgabe eingetragen hat.');
    nc_db()->prepare('DELETE FROM club_tasks WHERE id = ?')->execute([$id]);
    return cl4_tasks($who, $c, (int)$r['event_id']);
}

// ---------------------------------------------------------------- 🎯 Spenden- und Unterstützer-Ziele (nur Links, keine Zahlung)

/** nur https, keine Zugangsdaten in der Adresse, ein Host mit Punkt, kein Zeilenumbruch – sonst NcError */
function cl4_goal_url(string $u): string {
    $u = trim($u);
    if ($u === '') return '';
    if (strlen($u) > 300 || preg_match('/[\s<>"\'\\\\]/', $u)) throw new NcError('Ziel-Link: ungültige Zeichen oder zu lang (höchstens 300 Zeichen).');
    $p = parse_url($u);
    if (!$p || strtolower((string)($p['scheme'] ?? '')) !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) throw new NcError('Ziel-Link: nur https://… ohne Zugangsdaten (z. B. deine Ko-fi-Seite).');
    if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i', (string)$p['host'])) throw new NcError('Ziel-Link: ungültiger Server-Name.');
    return $u;
}
function cl4_goals(array $c): array {
    $st = nc_db()->prepare('SELECT * FROM club_goals WHERE club_id = ? ORDER BY id LIMIT ' . CL4_GOAL_MAX); $st->execute([(int)$c['id']]);
    return array_map(function ($r) {
        $t = (int)$r['target_val']; $cur = (int)$r['current_val'];
        $host = (string)(parse_url((string)$r['url'], PHP_URL_HOST) ?? '');
        return ['id' => (int)$r['id'], 'title' => $r['title'], 'url' => $r['url'], 'host' => $host, 'current' => $cur, 'target' => $t, 'unit' => $r['unit'],
                'percent' => $t > 0 ? (int)min(100, round($cur / $t * 100)) : 0, 'updated' => (int)$r['updated']];
    }, $st->fetchAll(PDO::FETCH_ASSOC));
}
function cl4_goal_save(array $who, array $c, array $in): array {
    cl_need_ok($who); cl_need_staff($c, $who);
    $title = nc_cut(str_replace("\n", ' ', (string)($in['title'] ?? '')), 80);
    if (mb_strlen($title) < 3) throw new NcError('Ziel: Titel mit mindestens 3 Zeichen.');
    if (function_exists('cl2_filtered') && cl2_filtered($c, $title)) throw new NcError('Der Titel enthält gesperrte Wörter.');
    $url = cl4_goal_url((string)($in['url'] ?? ''));
    $target = max(0, min(100000000, (int)($in['target'] ?? 0))); $cur = max(0, min(100000000, (int)($in['current'] ?? 0)));
    $unit = nc_cut(str_replace("\n", ' ', (string)($in['unit'] ?? '')), 12);
    $id = (int)($in['id'] ?? 0); $db = nc_db();
    if ($id > 0) {
        $st = $db->prepare('SELECT id FROM club_goals WHERE id = ? AND club_id = ?'); $st->execute([$id, (int)$c['id']]);
        if (!$st->fetchColumn()) throw new NcError('Ziel nicht gefunden.');
        $db->prepare('UPDATE club_goals SET title = ?, url = ?, current_val = ?, target_val = ?, unit = ?, updated = ? WHERE id = ?')->execute([$title, $url, $cur, $target, $unit, time(), $id]);
    } else {
        $n = $db->prepare('SELECT COUNT(*) FROM club_goals WHERE club_id = ?'); $n->execute([(int)$c['id']]);
        if ((int)$n->fetchColumn() >= CL4_GOAL_MAX) throw new NcError('Höchstens ' . CL4_GOAL_MAX . ' Ziele je Club.');
        $db->prepare('INSERT INTO club_goals (club_id, title, url, current_val, target_val, unit, updated) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([(int)$c['id'], $title, $url, $cur, $target, $unit, time()]);
    }
    cl3_log($c, $who, 'Ziel gespeichert', '', $title);   // nie die Adresse ins Protokoll
    return ['msg' => '🎯 Ziel gespeichert.', 'goals' => cl4_goals($c)];
}
function cl4_goal_delete(array $who, array $c, int $id): array {
    cl_need_ok($who); cl_need_staff($c, $who);
    nc_db()->prepare('DELETE FROM club_goals WHERE id = ? AND club_id = ?')->execute([$id, (int)$c['id']]);
    cl3_log($c, $who, 'Ziel entfernt', '', '#' . $id);
    return ['msg' => 'Ziel entfernt.', 'goals' => cl4_goals($c)];
}

// ---------------------------------------------------------------- ⭐ Anwesenheit & Punkte (freiwillig)

function cl4_attend(array $who, array $c): array {
    cl_need_member($c, $who);
    $db = nc_db(); $cid = (int)$c['id']; $me = (string)$who['vrc_id'];
    $o = $db->prepare('SELECT since FROM club_attend_opt WHERE club_id = ? AND vrc_id = ?'); $o->execute([$cid, $me]); $since = $o->fetchColumn();
    $out = ['optin' => $since !== false, 'since' => $since === false ? 0 : (int)$since, 'points_per_event' => CL4_POINTS, 'mine' => ['points' => 0, 'events' => 0], 'board' => []];
    if ($since === false) return $out;   // ohne Opt-in sieht man weder die Rangliste noch sammelt Punkte
    $m = $db->prepare('SELECT COALESCE(SUM(points), 0) AS p, COUNT(*) AS n FROM club_points WHERE club_id = ? AND vrc_id = ?'); $m->execute([$cid, $me]); $r = $m->fetch(PDO::FETCH_ASSOC);
    $out['mine'] = ['points' => (int)$r['p'], 'events' => (int)$r['n']];
    // Rangliste: nur Mitglieder, die selbst zugestimmt haben und noch aktiv im Club sind
    $b = $db->prepare("SELECT o.vrc_id, COALESCE(SUM(p.points), 0) AS pts, COUNT(p.event_id) AS n FROM club_attend_opt o
        JOIN club_members m ON m.club_id = o.club_id AND m.vrc_id = o.vrc_id AND m.status = 'active'
        LEFT JOIN club_points p ON p.club_id = o.club_id AND p.vrc_id = o.vrc_id
        WHERE o.club_id = ? GROUP BY o.vrc_id ORDER BY pts DESC, o.vrc_id LIMIT 20");
    $b->execute([$cid]); $rows = $b->fetchAll(PDO::FETCH_ASSOC); $names = cl4_name(array_column($rows, 'vrc_id'));
    $out['board'] = array_map(fn($x) => ['vrc_id' => $x['vrc_id'], 'name' => (string)($names[$x['vrc_id']] ?? ''), 'points' => (int)$x['pts'], 'events' => (int)$x['n'], 'me' => $x['vrc_id'] === $me], $rows);
    return $out;
}
function cl4_attend_set(array $who, array $c, bool $on): array {
    cl_need_ok($who); cl_need_member($c, $who);
    $db = nc_db(); $cid = (int)$c['id']; $me = (string)$who['vrc_id'];
    if ($on) {
        $db->prepare('DELETE FROM club_attend_opt WHERE club_id = ? AND vrc_id = ?')->execute([$cid, $me]);
        $db->prepare('INSERT INTO club_attend_opt (club_id, vrc_id, since) VALUES (?, ?, ?)')->execute([$cid, $me, time()]);
        return ['msg' => '⭐ Dabei – ab jetzt zählen Einlass-Haken der Leitung als Anwesenheit.'] + cl4_attend($who, $c);
    }
    cl4_purge($cid, $me);
    return ['msg' => 'Abgemeldet – alle deine Punkte und Anwesenheiten in diesem Club sind gelöscht.'] + cl4_attend($who, $c);
}
/** alles zu einer Person in diesem Club löschen (Opt-out, Verlassen) */
function cl4_purge(int $cid, string $vid): void {
    cl4_schema();
    $db = nc_db();
    $db->prepare('DELETE FROM club_points WHERE club_id = ? AND vrc_id = ?')->execute([$cid, $vid]);
    $db->prepare('DELETE FROM club_attend_opt WHERE club_id = ? AND vrc_id = ?')->execute([$cid, $vid]);
}
/** Einlass-Haken der Leitung → Punkte (nur mit Opt-in; Zurücknehmen nimmt sie zurück) */
function cl4_door(array $in, bool $on): void {
    $eid = (int)($in['id'] ?? 0); $t = strtolower((string)($in['target'] ?? ''));
    if ($eid <= 0 || !nx_uid_ok($t)) return;
    $e = cl_event_row($eid); $cid = (int)$e['club_id']; $db = nc_db();
    if (!$on) { $db->prepare('DELETE FROM club_points WHERE club_id = ? AND vrc_id = ? AND event_id = ?')->execute([$cid, $t, $eid]); return; }
    $o = $db->prepare('SELECT 1 FROM club_attend_opt WHERE club_id = ? AND vrc_id = ?'); $o->execute([$cid, $t]);
    if (!$o->fetchColumn()) return;
    $m = cl_member($cid, $t);
    if (!$m || $m['status'] !== 'active') return;
    $db->prepare('DELETE FROM club_points WHERE club_id = ? AND vrc_id = ? AND event_id = ?')->execute([$cid, $t, $eid]);
    $db->prepare('INSERT INTO club_points (club_id, vrc_id, event_id, points, at) VALUES (?, ?, ?, ?, ?)')->execute([$cid, $t, $eid, CL4_POINTS, time()]);
}

// ---------------------------------------------------------------- 💬 Chat (vorhandener Chat-Raum)

function cl4_chat(array $who, array $c): array {
    cl_need_member($c, $who);
    $st = nc_db()->prepare('SELECT space_id FROM club_chat_link WHERE club_id = ?'); $st->execute([(int)$c['id']]); $sid = (int)$st->fetchColumn();
    $out = ['linked' => $sid > 0, 'space' => null, 'rooms' => [], 'member' => false, 'can_link' => cl4_can_link($who, $c)];
    if ($sid <= 0) return $out;
    try {
        require_once __DIR__ . '/rooms.php'; require_once __DIR__ . '/spaces.php';
        $sp = cs_space_by_id($sid);
        if (!$sp || $sp['status'] !== 'active') return $out;
        $out['space'] = ['id' => $sid, 'name' => (string)$sp['name'], 'slug' => (string)$sp['slug']];
        $l = rm_list($who);   // Rechte und Mitgliedschaft prüft rooms.php – wer den Raum nicht sehen darf, bekommt keine Kanäle
        foreach ($l['servers'] as $s) if ((int)$s['id'] === $sid) {
            $out['member'] = true;
            foreach ($s['channels'] as $ch) if ($ch['type'] === 'text' || $ch['type'] === 'announce') $out['rooms'][] = ['id' => $ch['id'], 'name' => $ch['name'], 'topic' => $ch['topic'], 'enc' => $ch['enc'], 'unread' => $ch['unread'], 'mention' => $ch['mention'], 'can_write' => $ch['can_write']];
        }
    } catch (Throwable $e) { error_log('clubs4: Chat-Raum nicht lesbar (' . get_class($e) . ')'); }
    return $out;
}
function cl4_can_link(array $who, array $c): bool { return cl_role($c, $who) === 'owner'; }
/** verknüpfen darf NUR die Club-Besitzer:in, und nur einen Raum, den sie selbst besitzt; leerer Wert löst die Verknüpfung */
function cl4_chat_link(array $who, array $c, string $slug): array {
    cl_need_ok($who);
    if (!cl4_can_link($who, $c)) throw new NcError('Den Chat-Raum verknüpft nur die Club-Besitzer:in.');
    $db = nc_db(); $slug = strtolower(trim($slug));
    if ($slug === '') {
        $db->prepare('DELETE FROM club_chat_link WHERE club_id = ?')->execute([(int)$c['id']]);
        cl3_log($c, $who, 'Chat-Raum gelöst');
        return ['msg' => 'Chat-Raum gelöst.'] + cl4_chat($who, $c);
    }
    require_once __DIR__ . '/rooms.php'; require_once __DIR__ . '/spaces.php';
    $sp = cs_space($slug);
    $uid = rm_site_uid((string)$who['vrc_id']);
    if (!$sp || $sp['status'] !== 'active' || $uid <= 0 || (int)$sp['owner_id'] !== $uid) throw new NcError('Diesen Raum gibt es nicht oder er gehört nicht dir.');
    $db->prepare('DELETE FROM club_chat_link WHERE club_id = ?')->execute([(int)$c['id']]);
    $db->prepare('INSERT INTO club_chat_link (club_id, space_id, set_by, at) VALUES (?, ?, ?, ?)')->execute([(int)$c['id'], (int)$sp['id'], (string)$who['vrc_id'], time()]);
    cl3_log($c, $who, 'Chat-Raum verknüpft', '', (string)$sp['slug']);
    return ['msg' => '💬 Chat-Raum verknüpft.'] + cl4_chat($who, $c);
}

// ---------------------------------------------------------------- 🎤 Bühnen-Modus (Absprache-Ebene)

function cl4_stage(array $who, array $c, int $eventId): array {
    cl_need_member($c, $who); $e = cl4_event_of($c, $eventId); $db = nc_db(); $me = (string)$who['vrc_id']; $staff = cl_is_staff($c, $who);
    $s = $db->prepare('SELECT opened_by, opened FROM club_stage_state WHERE event_id = ?'); $s->execute([$eventId]); $state = $s->fetch(PDO::FETCH_ASSOC);
    $out = ['event' => ['id' => (int)$e['id'], 'title' => $e['title'], 'starts' => (int)$e['starts'], 'ends' => (int)$e['ends']], 'open' => (bool)$state, 'staff' => $staff,
            'mine' => ['role' => $staff ? 'speaker' : 'listener', 'hand' => false], 'speakers' => [], 'hands' => [], 'listeners' => 0, 'voice' => cl4_voice($c)];
    if (!$state) return $out;
    $rows = $db->prepare('SELECT vrc_id, role, hand, hand_at FROM club_stage WHERE event_id = ? ORDER BY hand_at, vrc_id LIMIT 300'); $rows->execute([$eventId]); $rows = $rows->fetchAll(PDO::FETCH_ASSOC);
    $names = cl4_name(array_column($rows, 'vrc_id')); $n = fn($v) => (string)($names[$v] ?? '');
    foreach ($rows as $r) {
        if ($r['role'] === 'speaker') $out['speakers'][] = ['vrc_id' => $r['vrc_id'], 'name' => $n($r['vrc_id'])];
        if ((int)$r['hand'] === 1) $out['hands'][] = ['vrc_id' => $r['vrc_id'], 'name' => $n($r['vrc_id']), 'at' => (int)$r['hand_at']];
        if ($r['vrc_id'] === $me) $out['mine'] = ['role' => $staff ? 'speaker' : $r['role'], 'hand' => (int)$r['hand'] === 1];
    }
    $q = $db->prepare("SELECT COUNT(*) FROM club_members WHERE club_id = ? AND status = 'active'"); $q->execute([(int)$c['id']]);
    $out['listeners'] = max(0, (int)$q->fetchColumn() - count($out['speakers']));
    if (!$staff) $out['hands'] = array_values(array_filter($out['hands'], fn($h) => $h['vrc_id'] === $me));   // die Liste sieht nur die Leitung (sonst nur die eigene Hand)
    return $out;
}
/** Name des Club-Sprachkanals (nur Anzeige); fehlt Voice → null */
function cl4_voice(array $c): ?array {
    try {
        require_once __DIR__ . '/voice.php';
        $st = vo_db()->prepare("SELECT id, name FROM voice_channels WHERE kind = 'club' AND ref = ? AND archived = 0"); $st->execute([(string)(int)$c['id']]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['id' => (int)$r['id'], 'name' => (string)$r['name']] : null;
    } catch (Throwable $e) { return null; }
}
function cl4_stage_open(array $who, array $c, int $eventId, bool $open): array {
    cl_need_ok($who); cl_need_staff($c, $who); cl4_event_of($c, $eventId); $db = nc_db();
    $db->prepare('DELETE FROM club_stage_state WHERE event_id = ?')->execute([$eventId]);
    if ($open) $db->prepare('INSERT INTO club_stage_state (event_id, opened_by, opened) VALUES (?, ?, ?)')->execute([$eventId, (string)$who['vrc_id'], time()]);
    else $db->prepare('DELETE FROM club_stage WHERE event_id = ?')->execute([$eventId]);
    cl3_log($c, $who, $open ? 'Bühne geöffnet' : 'Bühne geschlossen', '', 'Event #' . $eventId);
    return ['msg' => $open ? '🎤 Bühne offen – alle Mitglieder sind Zuhörer, bis die Leitung Sprechrecht gibt.' : 'Bühne geschlossen.'] + cl4_stage($who, $c, $eventId);
}
function cl4_stage_needs_open(int $eventId): void {
    $s = nc_db()->prepare('SELECT 1 FROM club_stage_state WHERE event_id = ?'); $s->execute([$eventId]);
    if (!$s->fetchColumn()) throw new NcError('Die Bühne ist für dieses Event nicht geöffnet.');
}
function cl4_stage_hand(array $who, array $c, int $eventId, bool $on): array {
    cl_need_ok($who); cl_need_member($c, $who); cl4_event_of($c, $eventId); cl4_stage_needs_open($eventId);
    if (nw_rate_over('cls|' . $who['vrc_id'], 30)) throw new NcError('Zu viele Aktionen – kurz warten.');
    $db = nc_db(); $me = (string)$who['vrc_id'];
    $cur = $db->prepare('SELECT role, hand FROM club_stage WHERE event_id = ? AND vrc_id = ?'); $cur->execute([$eventId, $me]); $r = $cur->fetch(PDO::FETCH_ASSOC);
    if ($r && (int)$r['hand'] === ($on ? 1 : 0)) return cl4_stage($who, $c, $eventId);   // schon so – Reihenfolge der Hände bleibt
    $role = $r ? $r['role'] : 'listener';
    $db->prepare('DELETE FROM club_stage WHERE event_id = ? AND vrc_id = ?')->execute([$eventId, $me]);
    $at = 0;
    if ($on) {   // Reihenfolge streng aufsteigend je Event – auch wenn mehrere in derselben Sekunde die Hand heben
        $mx = $db->prepare('SELECT MAX(hand_at) FROM club_stage WHERE event_id = ?'); $mx->execute([$eventId]);
        $at = max(time(), (int)$mx->fetchColumn() + 1);
    }
    $db->prepare('INSERT INTO club_stage (event_id, vrc_id, role, hand, hand_at) VALUES (?, ?, ?, ?, ?)')->execute([$eventId, $me, $role, $on ? 1 : 0, $at]);
    return ['msg' => $on ? '✋ Hand oben – die Leitung sieht dich in der Liste.' : 'Hand unten.'] + cl4_stage($who, $c, $eventId);
}
function cl4_stage_grant(array $who, array $c, int $eventId, string $target, string $role): array {
    cl_need_ok($who); cl_need_staff($c, $who); cl4_event_of($c, $eventId); cl4_stage_needs_open($eventId);
    if (!in_array($role, ['speaker', 'listener'], true)) throw new NcError('Rolle: Sprecher oder Zuhörer.');
    $t = cl4_active_member($c, $target); $db = nc_db();
    if ($role === 'speaker') {
        $n = $db->prepare("SELECT COUNT(*) FROM club_stage WHERE event_id = ? AND role = 'speaker' AND vrc_id <> ?"); $n->execute([$eventId, $t]);
        if ((int)$n->fetchColumn() >= CL4_STAGE_SPEAKERS) throw new NcError('Höchstens ' . CL4_STAGE_SPEAKERS . ' Sprecher gleichzeitig.');
    }
    $db->prepare('DELETE FROM club_stage WHERE event_id = ? AND vrc_id = ?')->execute([$eventId, $t]);
    $db->prepare('INSERT INTO club_stage (event_id, vrc_id, role, hand, hand_at) VALUES (?, ?, ?, 0, 0)')->execute([$eventId, $t, $role]);   // Sprechrecht gibt die Hand zurück
    cl3_log($c, $who, $role === 'speaker' ? 'Sprechrecht gegeben' : 'Sprechrecht entzogen', $t, 'Event #' . $eventId);
    return ['msg' => $role === 'speaker' ? '🎤 Sprechrecht gegeben.' : '🔇 Wieder Zuhörer.'] + cl4_stage($who, $c, $eventId);
}
/** Für Clients: bin ich auf der Bühne eines laufenden Events Zuhörer? → { event, listener } (Stummschaltung setzt der Client um) */
function cl4_stage_now(array $who): array {
    $me = (string)$who['vrc_id']; $now = time(); $out = [];
    $st = nc_db()->prepare("SELECT e.id, e.title, e.club_id FROM club_stage_state s JOIN club_events e ON e.id = s.event_id JOIN club_members m ON m.club_id = e.club_id AND m.vrc_id = ? AND m.status = 'active'
        WHERE e.status = 'active' AND e.starts <= ? AND e.ends >= ? ORDER BY e.starts LIMIT 5");
    $st->execute([$me, $now + 900, $now]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $e) {
        try { $c = cl_get((string)$e['club_id']); $r = cl4_stage($who, $c, (int)$e['id']); } catch (Throwable $x) { continue; }   // z. B. 18+-Club ohne Freigabe
        if (!$r['open']) continue;
        $out[] = ['club' => $c['slug'], 'event' => (int)$e['id'], 'title' => $e['title'], 'role' => $r['mine']['role'], 'hand' => $r['mine']['hand']];
    }
    return ['items' => $out];
}

// ---------------------------------------------------------------- 🏅 Abzeichen (Mod, Creator, Supporter)

/** Lizenz-Tags für viele VRChat-IDs auf einmal → [vrc_id => [{tag, icon, title, color}]] (nur Mod/Creator/Supporter, nur Anzeige) */
function cl4_badges(array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('strtolower', $ids), 'nx_uid_ok')));
    if (!$ids) return [];
    $out = [];
    try {
        require_once __DIR__ . '/nexuslic.php'; nl_schema();
        $rev = nl_revoked();
        foreach (array_chunk($ids, 100) as $part) {
            $in = implode(',', array_fill(0, count($part), '?'));
            $st = nl_db()->prepare('SELECT id, uid, roles FROM lic_keys WHERE lower(uid) IN (' . $in . ') AND revoked = 0 AND (exp = 0 OR exp > ?)');
            $st->execute(array_merge($part, [time()]));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (in_array((string)$r['id'], $rev, true)) continue;
                foreach (nl_tag_list((string)$r['roles']) as $t) if (in_array($t, CL4_BADGE_TAGS, true)) $out[strtolower((string)$r['uid'])][$t] = ['tag' => $t, 'icon' => NL_TAGS[$t][0], 'title' => NL_TAGS[$t][1], 'color' => NL_TAGS[$t][2]];
            }
        }
    } catch (Throwable $e) { /* ohne Lizenz-Register keine Abzeichen */ }
    return array_map('array_values', $out);
}

// ---------------------------------------------------------------- 📆 Einzel-Event: iCal mit Erinnerung, öffentliche Seite

/** iCal eines Events (RFC 5545) mit Erinnerung 30 Minuten vorher; nur öffentliche Events gelisteter Clubs ($who = null) */
function cl4_event_ics(int $id, ?array $who = null): string {
    $e = cl_event_row($id); $c = cl_get((string)$e['club_id']);
    $public = (int)$c['listed'] === 1 && (int)$e['members_only'] === 0 && empty($c['adult']);
    if (!$public && !($who && in_array(cl_role($c, $who), ['owner', 'mod', 'member', 'site_mod'], true))) throw new NcError('Event nicht gefunden.');
    return cl_ics_build($c['name'], [$e], 30);
}
/** gemeinsamer iCal-Bau (Club-Abo und Einzel-Event); $alarm = Minuten Erinnerung vorher (0 = keine) */
function cl_ics_build(string $name, array $events, int $alarm = 0): string {
    $esc = fn(string $s) => str_replace(["\\", ";", ",", "\r", "\n"], ["\\\\", "\\;", "\\,", '', "\\n"], $s);
    $fold = function (string $l): string { $o = ''; while (strlen($l) > 74) { $cut = 74; while ($cut > 0 && (ord($l[$cut]) & 0xC0) === 0x80) $cut--; $o .= substr($l, 0, $cut) . "\r\n "; $l = substr($l, $cut); } return $o . $l; };
    $L = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//GhostNode//Clubs//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:' . $esc($name)];
    foreach ($events as $e) {
        $L[] = 'BEGIN:VEVENT'; $L[] = 'UID:club-event-' . $e['id'] . '@ghostnode'; $L[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z');
        $L[] = 'DTSTART:' . gmdate('Ymd\THis\Z', (int)$e['starts']); $L[] = 'DTEND:' . gmdate('Ymd\THis\Z', (int)$e['ends']);
        $L[] = 'SUMMARY:' . $esc((string)$e['title']); if ($e['place'] !== '') $L[] = 'LOCATION:' . $esc((string)$e['place']); if ($e['descr'] !== '') $L[] = 'DESCRIPTION:' . $esc((string)$e['descr']);
        if ($alarm > 0) { $L[] = 'BEGIN:VALARM'; $L[] = 'ACTION:DISPLAY'; $L[] = 'DESCRIPTION:' . $esc((string)$e['title']); $L[] = 'TRIGGER:-PT' . $alarm . 'M'; $L[] = 'END:VALARM'; }
        $L[] = 'END:VEVENT';
    }
    $L[] = 'END:VCALENDAR';
    return implode("\r\n", array_map($fold, $L)) . "\r\n";
}
/** öffentliche Event-Seite (event.php): nur Events gelisteter, nicht-18+-Clubs ohne „nur Mitglieder“ */
function cl4_event_page(int $id): ?array {
    try {
        $e = cl_event_row($id); $c = cl_get((string)$e['club_id']);
    } catch (Throwable $x) { return null; }
    if (!(int)$c['listed'] || !empty($c['adult']) || (int)$e['members_only']) return null;
    return ['event' => cl_event_pub($e, null, $c), 'club' => ['slug' => $c['slug'], 'name' => $c['name'], 'color' => $c['color'], 'topic' => $c['topic'], 'lang' => $c['lang']], 'goals' => cl4_goals($c)];
}

// ---------------------------------------------------------------- Verteiler

/** Aktionen dieses Moduls; null = nicht zuständig */
function cl4_action(array $who, string $a, array $in): ?array {
    static $acts = ['task_list', 'task_add', 'task_set', 'task_delete', 'goals', 'goal_save', 'goal_delete', 'attend', 'attend_set', 'chat', 'chat_link', 'stage', 'stage_open', 'stage_hand', 'stage_grant', 'stage_now', 'event_ics'];
    if (!in_array($a, $acts, true)) return null;
    cl4_schema();
    if ($a === 'stage_now') return cl4_stage_now($who);
    if ($a === 'event_ics') return ['ics' => cl4_event_ics((int)($in['id'] ?? 0), $who)];
    $c = cl_get((string)($in['club'] ?? ''));
    $ev = (int)($in['event'] ?? 0);
    switch ($a) {
        case 'task_list': return cl4_tasks($who, $c, $ev);
        case 'task_add': return cl4_task_add($who, $c, $ev, (string)($in['title'] ?? ''), (string)($in['assignee'] ?? ''));
        case 'task_set': return cl4_task_set($who, $c, (int)($in['id'] ?? 0), $in);
        case 'task_delete': return cl4_task_delete($who, $c, (int)($in['id'] ?? 0));
        case 'goals': return ['goals' => cl4_goals($c), 'can_edit' => cl_is_staff($c, $who)];
        case 'goal_save': return cl4_goal_save($who, $c, $in);
        case 'goal_delete': return cl4_goal_delete($who, $c, (int)($in['id'] ?? 0));
        case 'attend': return cl4_attend($who, $c);
        case 'attend_set': return cl4_attend_set($who, $c, !empty($in['on']) && $in['on'] !== '0');
        case 'chat': return cl4_chat($who, $c);
        case 'chat_link': return cl4_chat_link($who, $c, (string)($in['space'] ?? ''));
        case 'stage': return cl4_stage($who, $c, $ev);
        case 'stage_open': return cl4_stage_open($who, $c, $ev, !isset($in['open']) || (!empty($in['open']) && $in['open'] !== '0'));
        case 'stage_hand': return cl4_stage_hand($who, $c, $ev, !isset($in['on']) || (!empty($in['on']) && $in['on'] !== '0'));
        case 'stage_grant': return cl4_stage_grant($who, $c, $ev, (string)($in['target'] ?? ''), (string)($in['role'] ?? ''));
    }
    return null;
}
