<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostVoice für Clubs und Events (V1): Schalter, Unterräume und Event-Sprachräume (Community-DB: clubs.php cl_voice_schema) sowie alles,
 * was voice.php daraus braucht – Soll-Kanäle, wer hineindarf und unter welchem Namen ein Kanal am Sprachserver steht.
 *
 * Kanäle (voice_channels): kind 'club' ref '<club>' bzw. '<club>:<raum>' (Unterraum, Elternkanal = Club-Kanal);
 * kind 'event' ref '<event>', alle unter dem Sammelkanal ref 'root' („Events“), den es nur gibt, solange ein Event-Kanal offen ist.
 *
 * Namen: Mumble schickt jedem verbundenen Programm den ganzen Baum. Den Klarnamen bekommt der Server deshalb nur, was gq_loggable()
 * (gcqueer.php – die eine Erkennung für alles Sensible) durchlässt: gelistet, nicht 18+, kein Safe Space, keine sensiblen Wörter; Events
 * zusätzlich weder „nur Mitglieder“ noch Pride. Sonst Club-<Nr>, Raum-<Nr>, Event-<Nr> – <Nr> ist die Nummer des Sprachkanals, nie die von
 * Club oder Event: die kann jedes Konto auf der Webseite nachschlagen. Webseite, App und Browser zeigen Berechtigten den richtigen Namen.
 */
require_once __DIR__ . '/clubs.php';
require_once __DIR__ . '/voice.php';
require_once __DIR__ . '/gcqueer.php';   // gq_loggable, GQ_LOG_COLS

const CLV_ROOMS_MAX = 3;          // Unterräume je Club
const CLV_NAME_MAX = 40;
const CLV_EVENT_BEFORE = 900;     // Event-Raum offen ab 15 Minuten vor Beginn …
const CLV_EVENT_AFTER = 1800;     // … bis 30 Minuten nach Ende
const CLV_EVENT_MAX = 3;          // gleichzeitig offene Event-Räume je Club
const CLV_SPEAK = ['all' => 'alle Mitglieder', 'lead' => 'nur Leitung'];
const CLV_ACTIONS = ['voice_info', 'voice_set', 'voice_room', 'voice_room_del', 'event_voice'];

// ---------------------------------------------------------------- Stand je Club

function clv_enabled(int $cid): bool {
    $st = cl_db()->prepare('SELECT enabled FROM club_voice WHERE club_id = ?'); $st->execute([$cid]);
    $v = $st->fetchColumn(); $st->closeCursor();
    return $v === false || (int)$v === 1;   // ohne Eintrag an (wie bisher: jeder Club hat seinen Kanal)
}
function clv_rooms(int $cid): array {
    $st = cl_db()->prepare('SELECT id, name, speak FROM club_voice_rooms WHERE club_id = ? ORDER BY sort, id'); $st->execute([$cid]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'speak' => $r['speak'] === 'lead' ? 'lead' : 'all'], $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Darf das im Klartext in den Kanalbaum? $c = Club-Zeile, $title/$descr = Raum, Event oder angepasster Kanal, $e = Merkmale des Events (pride, nolog) */
function clv_clear(array $c, string $title = '', string $descr = '', array $e = []): bool {
    return gq_loggable(['title' => $title, 'descr' => $descr, 'club_name' => (string)$c['name'], 'club_descr' => (string)$c['descr'], 'safe_space' => $c['safe_space'],
        'adult' => $c['adult'], 'listed' => $c['listed'], 'pride' => $e['pride'] ?? 0, 'nolog' => $e['nolog'] ?? 0]);
}

/** Kanäle beim nächsten Abgleich (voice/sync, Kanalliste) neu berechnen. Darf die Club-Aktion nie stören. */
function clv_dirty(): void {
    try { vo_set(['auto_last' => '0']); } catch (Throwable $e) { error_log('clubvoice: ' . get_class($e)); }
}

/** Prüfen und Schreiben am Stück: gleichzeitige Aufrufe für denselben Club warten aufeinander (seine Zeile in club_voice ist die Sperre) – sonst wären die Obergrenzen umgehbar */
function clv_locked(int $cid, callable $f) {
    $db = cl_db();
    if ($db->inTransaction()) return $f();
    $db->beginTransaction();
    try {
        $db->prepare('INSERT INTO club_voice (club_id, enabled, updated) VALUES (?, 1, ?) ON CONFLICT(club_id) DO UPDATE SET updated = excluded.updated')->execute([$cid, time()]);
        $r = $f();
        $db->commit();
        return $r;
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}
/** Ändert diese Club-Aktion etwas an Sprachräumen? (nicht in „Ansicht als Rolle“) */
function clv_writes(string $a, array $in): bool {
    return (in_array($a, CLV_ACTIONS, true) && $a !== 'voice_info') || ($a === 'event_save' && array_key_exists('voice', $in) && (!empty($in['voice']) || !empty($in['id'])));
}

// ---------------------------------------------------------------- Event-Räume

function clv_event_window(array $e): array { return [(int)$e['starts'] - CLV_EVENT_BEFORE, (int)$e['ends'] + CLV_EVENT_AFTER]; }
/** Gerade offene Event-Räume: Event-ID => Zeile (mit club_id, adult, listed, safe_space); je Club höchstens CLV_EVENT_MAX */
function clv_open_events(?int $now = null): array {
    if (!vo_on('auto_club')) return [];
    $now = $now ?? time();
    $st = cl_db()->prepare('SELECT ' . GQ_LOG_COLS . ", e.club_id, e.members_only, e.starts FROM club_events e JOIN clubs c ON c.id = e.club_id
        WHERE e.voice = 1 AND e.status = 'active' AND c.status = 'active' AND e.starts <= ? AND e.ends >= ? ORDER BY e.starts, e.id");
    $st->execute([$now + CLV_EVENT_BEFORE, $now - CLV_EVENT_AFTER]);
    $out = []; $per = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cid = (int)$r['club_id'];
        if (($per[$cid] = ($per[$cid] ?? 0) + 1) <= CLV_EVENT_MAX) $out[(int)$r['id']] = $r;
    }
    return $out;
}
/** Haken „Sprachraum zum Event“: nicht mehr als CLV_EVENT_MAX Räume eines Clubs zur selben Zeit */
function clv_event_check(int $cid, int $eventId, int $starts, int $ends): void {
    [$von, $bis] = clv_event_window(['starts' => $starts, 'ends' => $ends]);
    $st = cl_db()->prepare("SELECT starts, ends FROM club_events WHERE club_id = ? AND id <> ? AND voice = 1 AND status = 'active' AND starts <= ? AND ends >= ?");
    $st->execute([$cid, $eventId, $bis + CLV_EVENT_BEFORE, $von - CLV_EVENT_AFTER]);
    $w = array_map('clv_event_window', $st->fetchAll(PDO::FETCH_ASSOC));
    // am vollsten ist es immer, wenn gerade ein Raum aufgeht
    $n = 0;
    foreach (array_merge([$von], array_filter(array_column($w, 0), fn($t) => $t > $von)) as $t) $n = max($n, count(array_filter($w, fn($x) => $x[0] <= $t && $x[1] >= $t)));
    if ($n >= CLV_EVENT_MAX) throw new NcError('Höchstens ' . CLV_EVENT_MAX . ' Event-Sprachräume je Club zur selben Zeit.');
}
function clv_event_flag(int $eventId, bool $on): void {
    cl_db()->prepare('UPDATE club_events SET voice = ? WHERE id = ?')->execute([$on ? 1 : 0, $eventId]);
}
/** Zusatzfelder eines Events für angemeldete Betrachter (cl_event_pub) */
function clv_event_pub(array $e, array $who, ?string $role = null): array {
    [$von, $bis] = clv_event_window($e);
    $on = !empty($e['voice']) && $e['status'] === 'active';
    if ($role === null) { $m = cl_member((int)$e['club_id'], (string)$who['vrc_id']); $role = !empty($who['_mod']) ? 'site_mod' : ($m && $m['status'] === 'active' ? $m['role'] : ''); }
    return ['voice' => $on, 'voice_from' => $von, 'voice_until' => $bis, 'voice_open' => $on && time() >= $von && time() <= $bis,
        'voice_manage' => in_array($role, ['owner', 'mod', 'site_mod'], true) && (int)$e['ends'] >= time()];
}

// ---------------------------------------------------------------- Aktionen (über cl_action)

function clv_info(array $who, array $c): array {
    cl_need_member($c, $who);
    $cid = (int)$c['id'];
    return ['enabled' => clv_enabled($cid), 'rooms' => clv_rooms($cid), 'max' => CLV_ROOMS_MAX, 'name_max' => CLV_NAME_MAX, 'speak' => CLV_SPEAK,
        'can_manage' => cl_is_staff($c, $who), 'hidden_name' => !clv_clear($c), 'available' => vo_on('enabled') && vo_on('auto_club') && vo_host() !== ''];
}
function clv_need_change(array $who, array $c): void {
    cl_need_ok($who); cl_need_staff($c, $who);
    if (nw_rate_over('clvoice|' . $who['vrc_id'], 20)) throw new NcError('Zu viele Änderungen – kurz warten.');
}
function clv_action(array $who, string $a, array $in): array {
    if ($a === 'event_voice') {
        $ev = cl_event_row((int)($in['id'] ?? 0)); $c = cl_get((string)$ev['club_id']); clv_need_change($who, $c);
        $on = !empty($in['on']) && $in['on'] !== '0';
        if ($on) {
            if ($ev['status'] !== 'active') throw new NcError('Dieses Event ist abgesagt.');
            if ((int)$ev['ends'] < time()) throw new NcError('Das Event ist vorbei.');
        }
        clv_locked((int)$c['id'], function () use ($on, $c, $ev) {
            if ($on) clv_event_check((int)$c['id'], (int)$ev['id'], (int)$ev['starts'], (int)$ev['ends']);
            clv_event_flag((int)$ev['id'], $on);
        });
        clv_dirty();
        cl3_log($c, $who, $on ? 'Event-Sprachraum an' : 'Event-Sprachraum aus', '', 'Event #' . (int)$ev['id']);
        return ['msg' => $on ? '🎙 Sprachraum zum Event eingeschaltet.' : 'Sprachraum zum Event ausgeschaltet.', 'event' => cl_event_pub(cl_event_row((int)$ev['id']), $who)];
    }
    $c = cl_get((string)($in['club'] ?? ''));
    $cid = (int)$c['id'];
    if ($a === 'voice_info') return ['voice' => clv_info($who, $c)];
    clv_need_change($who, $c);
    $db = cl_db();
    if ($a === 'voice_set') {
        $on = !empty($in['on']) && $in['on'] !== '0' ? 1 : 0;
        $db->prepare('INSERT INTO club_voice (club_id, enabled, updated) VALUES (?, ?, ?) ON CONFLICT(club_id) DO UPDATE SET enabled = excluded.enabled, updated = excluded.updated')->execute([$cid, $on, time()]);
        $msg = $on ? '🎙 Sprachraum eingeschaltet.' : 'Sprachraum ausgeschaltet.';
        cl3_log($c, $who, $on ? 'Sprachraum an' : 'Sprachraum aus');
    } elseif ($a === 'voice_room') {
        $id = (int)($in['id'] ?? 0);
        $raw = trim((string)($in['name'] ?? ''));
        $name = vo_name_clean($raw, 200);
        if ($name === '') throw new NcError('Bitte einen Namen für den Raum eingeben.');
        if (mb_strlen($name) > CLV_NAME_MAX) throw new NcError('Raumname: höchstens ' . CLV_NAME_MAX . ' Zeichen.');
        if (cl2_filtered($c, $name)) throw new NcError('Dieser Name enthält ein gefiltertes Wort.');
        $speak = (string)($in['speak'] ?? 'all');
        if (!isset(CLV_SPEAK[$speak])) throw new NcError('Sprechen: alle Mitglieder oder nur Leitung.');
        clv_locked($cid, function () use ($db, $cid, $id, $name, $speak, $who) {
            $rooms = clv_rooms($cid);
            foreach ($rooms as $r) if ($r['id'] !== $id && mb_strtolower($r['name']) === mb_strtolower($name)) throw new NcError('Diesen Raum gibt es schon.');
            if ($id) {
                if (!in_array($id, array_column($rooms, 'id'), true)) throw new NcError('Raum nicht gefunden.');
                $db->prepare('UPDATE club_voice_rooms SET name = ?, speak = ? WHERE id = ? AND club_id = ?')->execute([$name, $speak, $id, $cid]);
                return;
            }
            if (count($rooms) >= CLV_ROOMS_MAX) throw new NcError('Höchstens ' . CLV_ROOMS_MAX . ' Unterräume je Club.');
            $st = $db->prepare('SELECT COALESCE(MAX(sort), 0) + 1 FROM club_voice_rooms WHERE club_id = ?'); $st->execute([$cid]); $sort = (int)$st->fetchColumn(); $st->closeCursor();
            $db->prepare('INSERT INTO club_voice_rooms (club_id, name, speak, sort, created_by, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$cid, $name, $speak, $sort, (string)$who['vrc_id'], time()]);
        });
        $msg = $id ? 'Raum gespeichert.' : 'Raum angelegt.';
        cl3_log($c, $who, $id ? 'Sprachraum geändert' : 'Sprachraum angelegt', '', $name);
    } elseif ($a === 'voice_room_del') {
        $st = $db->prepare('DELETE FROM club_voice_rooms WHERE id = ? AND club_id = ?'); $st->execute([(int)($in['id'] ?? 0), $cid]);
        if (!$st->rowCount()) throw new NcError('Raum nicht gefunden.');
        $msg = 'Raum entfernt.';
        cl3_log($c, $who, 'Sprachraum entfernt', '', 'Raum #' . (int)$in['id']);
    } else throw new NcError('Unbekannte Aktion.');
    clv_dirty();
    return ['msg' => $msg, 'voice' => clv_info($who, $c)];
}

// ---------------------------------------------------------------- für voice.php: Zugang

/**
 * Clubs und offene Event-Räume eines Kontos, bei jedem Aufruf neu geprüft: ['clubs' => [Club-ID => Leitung?], 'events' => [Event-ID, …]].
 * Kennung wie in GhostCommunity (gid_ident: VRChat-ID oder gn_<Konto>). Community-Sperre, GhostNode-Bann oder Club-Sperre → nichts davon.
 * Konten ohne VRChat brauchen das Recht community.use (nur darüber sind sie in Clubs).
 */
function clv_access(int $uid): array {
    $out = ['clubs' => [], 'events' => []];
    require_once __DIR__ . '/ghostid.php';
    require_once __DIR__ . '/bans.php';
    try { [$id, $linked] = gid_ident($uid); } catch (GidError $e) { return $out; }   // mehrdeutige VRChat-Verbindung → keine Club-Räume, 18+ bleibt wie bisher
    if (!$linked && (!($u = user_load($uid)) || !in_array('community.use', wa_permissions($u), true))) return $out;
    if (ban_user_banned($uid) || nc_person_banned($id) || !empty(nc_sanction($id)['banned'])) return $out;
    // gn_<Konto> zusätzlich: Mitgliedschaft aus der Zeit vor dem Verbinden, solange noch nicht zusammengeführt
    $ids = array_values(array_unique([$id, 'gn_' . $uid]));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = cl_db()->prepare("SELECT c.id, c.adult, m.vrc_id, m.role, m.status FROM club_members m JOIN clubs c ON c.id = m.club_id WHERE m.vrc_id IN ($in) AND c.status = 'active'");
    $st->execute($ids);
    $aliases = array_values(array_unique(array_merge($ids, nc_person_ids($id))));
    $banned = [];
    $isBanned = function (int $cid) use (&$banned, $aliases): bool {
        if (!isset($banned[$cid])) { $banned[$cid] = false; foreach ($aliases as $a) if (cl2_ban($cid, $a)) { $banned[$cid] = true; break; } }
        return $banned[$cid];
    };
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cid = (int)$r['id'];
        if ($r['status'] === 'banned') { $banned[$cid] = true; unset($out['clubs'][$cid]); continue; }
        if ($r['status'] !== 'active' || (!empty($r['adult']) && !nx_uid_ok((string)$r['vrc_id'])) || $isBanned($cid)) continue;
        $out['clubs'][$cid] = ($out['clubs'][$cid] ?? false) || in_array($r['role'], ['owner', 'mod'], true);
    }
    $open = clv_open_events();
    if (!$open) return $out;
    $ev = implode(',', array_map('intval', array_keys($open)));
    $st = cl_db()->prepare("SELECT event_id FROM club_rsvp WHERE status = 'going' AND vrc_id IN ($in) AND event_id IN ($ev)");
    $st->execute($ids);
    $going = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
    foreach ($open as $eid => $e) {
        $cid = (int)$e['club_id'];
        if ($isBanned($cid) || (!empty($e['adult']) && !nx_uid_ok($id))) continue;
        if (!empty($out['clubs'][$cid]) || (isset($going[$eid]) && (empty($e['members_only']) || isset($out['clubs'][$cid])))) $out['events'][] = $eid;
    }
    return $out;
}

// ---------------------------------------------------------------- für voice.php: Soll-Kanäle und Namen am Server

/** ['club' => [ref => [Name, 18+, sehen, sprechen, moderieren, Eltern-Ref?]], 'event' => [...]] – wie vo_auto_wanted() */
function clv_wanted(): array {
    $db = cl_db();
    $off = [];
    foreach ($db->query('SELECT club_id FROM club_voice WHERE enabled = 0')->fetchAll(PDO::FETCH_COLUMN) as $cid) $off[(int)$cid] = true;
    $rooms = [];
    foreach ($db->query('SELECT id, club_id, name, speak FROM club_voice_rooms ORDER BY club_id, sort, id')->fetchAll(PDO::FETCH_ASSOC) as $r)
        if (count($rooms[(int)$r['club_id']] ?? []) < CLV_ROOMS_MAX) $rooms[(int)$r['club_id']][] = $r;
    $want = ['club' => [], 'event' => []];
    foreach ($db->query("SELECT id, name, adult FROM clubs WHERE status = 'active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cid = (int)$c['id']; $adult = (int)$c['adult'] ? 1 : 0;
        if (isset($off[$cid])) continue;
        $g = 'gn_club_' . $cid; $mod = [$g . '_mod', 'gn_mod'];
        $want['club'][(string)$cid] = [vo_name_clean((string)$c['name'], 60) ?: 'Club ' . $cid, $adult, [$g], [$g], $mod];
        foreach ($rooms[$cid] ?? [] as $r)
            $want['club'][$cid . ':' . (int)$r['id']] = [vo_name_clean((string)$r['name'], CLV_NAME_MAX) ?: 'Raum ' . (int)$r['id'], $adult, [$g], $r['speak'] === 'lead' ? [$g . '_mod'] : [$g], $mod, (string)$cid];
    }
    $open = clv_open_events();
    if ($open) $want['event']['root'] = ['Events', 0, ['gn_user'], ['gn_mod'], ['gn_mod']];   // im Sammelkanal spricht nur die Moderation
    foreach ($open as $eid => $e) {
        $g = 'gn_ev_' . $eid;
        $want['event'][(string)$eid] = [vo_name_clean((string)$e['title'], 60) ?: 'Event ' . $eid, (int)$e['adult'] ? 1 : 0, [$g], [$g], ['gn_club_' . (int)$e['club_id'] . '_mod', 'gn_mod'], 'root'];
    }
    return $want;
}

/** Neutraler Name eines Club-/Event-Kanals mit der Kanal-Nummer $id ('' = keiner, z. B. der Sammelkanal) */
function clv_neutral_name(string $kind, string $ref, int $id): string {
    if ($kind === 'club') return (strpos($ref, ':') === false ? 'Club-' : 'Raum-') . $id;
    return $kind === 'event' && $ref !== 'root' ? 'Event-' . $id : '';
}
/**
 * Kanal-ID => neutraler Name für alle Kanäle, deren Klarname nicht in den Baum darf. Stand nicht lesbar → alle neutral. Ein automatischer Name
 * muss außerdem der heutige sein: nach Umbenennen UND Veröffentlichen eines Clubs stünde sonst bis zum nächsten Abgleich der alte, verdeckte Name im Baum.
 */
function clv_neutral(array $channels): array {
    $want = ['club' => [], 'event' => []]; $clubs = [];
    try {
        $want = clv_wanted();
        foreach (cl_db()->query("SELECT id, name, descr, listed, adult, safe_space FROM clubs WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC) as $c) if (clv_clear($c)) $clubs[(int)$c['id']] = $c;
        $events = clv_open_events();
    } catch (Throwable $e) { error_log('clubvoice Namen: ' . get_class($e)); $clubs = []; $events = []; }
    $out = [];
    foreach ($channels as $c) {
        $kind = (string)$c['kind']; $ref = (string)$c['ref'];
        $n = clv_neutral_name($kind, $ref, (int)$c['id']);
        if ($n === '') continue;
        $e = $kind === 'event' ? ($events[(int)$ref] ?? null) : null;
        $club = $kind === 'event' && !$e ? null : ($clubs[$e ? (int)$e['club_id'] : (int)$ref] ?? null);
        $clear = !$c['archived'] && $club && (!$e || empty($e['members_only'])) && ($c['custom'] || ($want[$kind][$ref][0] ?? null) === $c['name'])
            && clv_clear($club, ($e ? $e['title'] . "\n" : '') . $c['name'], ($e ? $e['descr'] . "\n" : '') . $c['descr'], $e ?? []);
        if (!$clear) $out[(int)$c['id']] = $n;
    }
    return $out;
}
