<?php
/**
 * 9.5 Chaträume für VRC Nexus – der bisherige Community-Feed wird ein Chat-System mit mehreren Räumen.
 *
 *  - Räume sind Community-Chat: NICHT Ende-zu-Ende-verschlüsselt (die Webseite speichert die Nachrichten, Moderation kann sie lesen).
 *    Private 1:1-/Gruppen-Chats bleiben wie bisher E2E (nexuschat.php) – das sagt auch die Oberfläche.
 *  - Nachrichten sind Beiträge in comm_posts (gleiche Formatierung, Bilder, Antworten, Reaktionen, Melden wie im Feed).
 *    room_id 0 = Raum „#allgemein“ = der alte Feed: alte Beiträge bleiben unverändert, alte Apps (≤ 9.5.1) sehen und posten dort weiter.
 *  - Raum-Arten: „public“ (von GhostNode, Moderation = Community-Moderatoren mit NXK1-Recht „mod“),
 *    „space“ (gehört einem Community-Raum aus spaces.php: lesen/schreiben nur Mitglieder, moderieren ab Rolle „Moderation“ IN DIESEM Raum –
 *    Rechte der Webseite und globale Community-Moderatoren geben dort keinen Zugriff, wie bei spaces.php).
 *    „invite“ (Einladungsräume) ist vorgesehen, in v1 aber nicht freigeschaltet.
 *  - Nie 18+: Räume nehmen nur SFW-Beiträge (der getrennte 🔞-Feed bleibt unverändert und erscheint in keinem Raum).
 *  - Automatische Moderation aus automod.php (Wortliste inkl. Wortfilter der Webseite, Links, Spam, Raten): nur markieren/zurückhalten,
 *    entscheiden tut ein Mensch (App-Moderation oder Admin → Auto-Moderation). Meldeschwelle → ausblenden bis zur Prüfung.
 *  - Grenzen: Langsam-Modus je Raum, 12 Nachrichten/min und 120/Std. je Konto (Moderation ausgenommen), 2000 Zeichen.
 *  - Echtzeit: nach jeder Änderung meldet die Webseite dem Live-Dienst (apps/nexus-live, POST /room) NUR Raum + Art + Beitrags-ID;
 *    die App holt den Inhalt dann hier ab – so sieht jede Person nur, was sie sehen darf (Quelle der Wahrheit bleibt die Webseite).
 * Eigene Umsetzung für GhostNode. Tabellen im Modul „vrchat“ (Migration 23).
 */
require_once __DIR__ . '/nexuscomm.php';

const RM_DEFAULT = [
    ['allgemein', '#allgemein', 'Alles rund um VRChat und VRC Nexus – der bisherige Feed', 1],
    ['hilfe', '#hilfe', 'Fragen zu VRC Nexus und VRChat – hier hilft die Community', 0],
    ['welten', '#welten', 'Welten-Tipps, Entdeckungen und eigene Welten', 0],
    ['events', '#events', 'Events, Treffen und Partys', 0],
    ['suche-gruppe', '#suche-gruppe', 'Leute zum Spielen, Erkunden oder für Events finden', 0],
];
const RM_RATE_MIN = 12, RM_RATE_HOUR = 120, RM_SLOW_MAX = 600, RM_TIMEOUT_MAX = 7 * 24 * 60, RM_ONLINE_SECS = 300, RM_SPACE_ROOMS = 10;

function rm_db(): PDO { return nc_db(); }

/** Standard-Räume anlegen (einmal je Anfrage, idempotent) */
function rm_seed(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = rm_db();
    $have = array_flip($db->query('SELECT slug FROM comm_rooms')->fetchAll(PDO::FETCH_COLUMN));
    foreach (RM_DEFAULT as $i => [$slug, $name, $topic, $legacy]) {
        if (isset($have[$slug])) continue;
        $db->prepare("INSERT INTO comm_rooms (slug, name, topic, kind, space_id, legacy, slow, pinned, sort, archived, by_id, created) VALUES (?, ?, ?, 'public', 0, ?, 0, 0, ?, 0, '', ?)")
            ->execute([$slug, $name, $topic, $legacy, $i * 10, time()]);
    }
}
function rm_row(?array $r): ?array {
    if (!$r) return null;
    foreach (['id', 'space_id', 'legacy', 'slow', 'pinned', 'sort', 'archived', 'created'] as $k) $r[$k] = (int)$r[$k];
    return $r;
}
function rm_room(int $id): ?array {
    rm_seed();
    $st = rm_db()->prepare('SELECT * FROM comm_rooms WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return rm_row($r ?: null);
}
function rm_legacy(): array {
    rm_seed();
    $r = rm_db()->query('SELECT * FROM comm_rooms WHERE legacy = 1 ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    return rm_row($r ?: null) ?? ['id' => 0, 'slug' => 'allgemein', 'name' => '#allgemein', 'topic' => '', 'kind' => 'public', 'space_id' => 0, 'legacy' => 1, 'slow' => 0, 'pinned' => 0, 'sort' => 0, 'archived' => 0, 'created' => 0, 'by_id' => ''];
}
/** Wert in comm_posts.room_id für einen Raum (der alte Feed = 0) */
function rm_pid(array $room): int { return $room['legacy'] ? 0 : (int)$room['id']; }
function rm_of_post(array $p): ?array { return (int)($p['room_id'] ?? 0) === 0 ? rm_legacy() : rm_room((int)$p['room_id']); }
/** room_id-Werte aller öffentlichen Räume (für Profil, „Folge ich“, Gemerkt, Trends, Moderation der Community) */
function rm_public_pids(): array {
    rm_seed();
    $ids = [0];
    foreach (rm_db()->query("SELECT id, legacy FROM comm_rooms WHERE kind = 'public' AND archived = 0")->fetchAll(PDO::FETCH_ASSOC) as $r) if (!(int)$r['legacy']) $ids[] = (int)$r['id'];
    return $ids;
}
function rm_in(array $ids): string { return implode(',', array_map('intval', $ids ?: [0])); }
function rm_is_public_post(array $p): bool { return in_array((int)($p['room_id'] ?? 0), rm_public_pids(), true); }

/** Webseiten-Konto zur VRChat-ID (für die Rollen eines Community-Raums); 0 = nicht verknüpft */
function rm_site_uid(string $vrc): int {
    static $c = [];
    $vrc = strtolower($vrc);
    if (isset($c[$vrc])) return $c[$vrc];
    try { require_once __DIR__ . '/vrchat.php'; $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE lower(vrc_id) = ? ORDER BY user_id LIMIT 1'); $st->execute([$vrc]); $c[$vrc] = (int)$st->fetchColumn(); }
    catch (Throwable $e) { $c[$vrc] = 0; }
    return $c[$vrc];
}
function rm_space(array $room): ?array {
    if ($room['kind'] !== 'space' || $room['space_id'] <= 0) return null;
    require_once __DIR__ . '/spaces.php';
    return cs_space_by_id($room['space_id']);
}
function rm_sanction(int $roomId, string $vrc): array {
    $st = rm_db()->prepare('SELECT * FROM comm_room_sanctions WHERE room_id = ? AND vrc_id = ?'); $st->execute([$roomId, strtolower($vrc)]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: ['room_id' => $roomId, 'vrc_id' => $vrc, 'mute_until' => 0, 'banned' => 0, 'note' => ''];
}

/**
 * Rechte einer Person in einem Raum (bei jeder Anfrage neu): read, write, mod, rank (nur Community-Räume), why (Grund, wenn nicht).
 */
function rm_access(array $who, array $room): array {
    $o = ['read' => false, 'write' => false, 'mod' => false, 'rank' => 0, 'why' => ''];
    if ($room['archived']) { $o['why'] = 'Dieser Raum ist geschlossen.'; return $o; }
    if ($room['kind'] === 'public') { $o['read'] = true; $o['mod'] = !empty($who['_mod']); }
    elseif ($room['kind'] === 'space') {
        $s = rm_space($room);
        if (!$s || $s['status'] !== 'active') { $o['why'] = 'Dieser Community-Raum ist gesperrt oder gelöscht.'; return $o; }
        $o['rank'] = cs_rank($s, rm_site_uid((string)$who['vrc_id']));
        if ($o['rank'] < CS_RANK['member']) { $o['why'] = 'Nur für Mitglieder dieses Community-Raums.'; return $o; }
        $o['read'] = true; $o['mod'] = $o['rank'] >= CS_RANK['mod'];
    } else { $o['why'] = 'Diese Raum-Art gibt es noch nicht.'; return $o; }
    $sx = rm_sanction($room['id'], (string)$who['vrc_id']);
    if ((int)$sx['banned'] && !$o['mod']) { $o['read'] = false; $o['why'] = 'Du bist aus diesem Raum ausgeschlossen.'; return $o; }
    $g = nc_sanction((string)$who['vrc_id']);
    $o['write'] = !(int)$g['banned'] && (int)$g['mute_until'] <= time() && ((int)$sx['mute_until'] <= time() || $o['mod']);
    if (!$o['write']) $o['why'] = (int)$g['banned'] ? 'Du bist in der Community gesperrt.' : ((int)$g['mute_until'] > time() ? 'Du bist gerade stummgeschaltet.' : 'Auszeit in diesem Raum bis ' . date('d.m.Y H:i', (int)$sx['mute_until']) . '.');
    return $o;
}
function rm_need(array $who, array $room, string $what): array {
    $a = rm_access($who, $room);
    if (!$a[$what]) throw new NcError($a['why'] !== '' ? $a['why'] : ($what === 'mod' ? 'Nur für die Moderation dieses Raums.' : 'Kein Zugriff auf diesen Raum.'));
    return $a;
}
function rm_get(int $id): array { $r = $id > 0 ? rm_room($id) : null; if (!$r) throw new NcError('Raum nicht gefunden.'); return $r; }

// ---------- Hooks für nexuscomm.php (Feed = Raum) ----------
/** SQL-Zusatz für nc_feed: mit Raum → genau dieser Raum (nur SFW); ohne Raum → alter Feed (room_id 0) bzw. bei Profil/Folge ich/Gemerkt alle öffentlichen Räume */
function rm_feed_scope(array $who, array $opt, string &$rating): array {
    $room = (int)($opt['room'] ?? 0);
    if ($room > 0) {
        $r = rm_get($room);
        rm_need($who, $r, 'read');
        $rating = 'sfw';   // nie 18+ in Räumen
        if (empty($opt['quiet'])) rm_touch($r, (string)$who['vrc_id']);
        return [' AND p.room_id = ?', [rm_pid($r)]];
    }
    if (($opt['mode'] ?? '') !== '' || ($opt['author'] ?? '') !== '') return [' AND p.room_id IN (' . rm_in(rm_public_pids()) . ')', []];
    return [' AND p.room_id = 0', []];
}
/** Anwesenheit („online in diesem Raum“) – höchstens einmal pro Minute schreiben */
function rm_touch(array $room, string $vrc): void {
    $db = rm_db(); $now = time();
    $st = $db->prepare('SELECT at FROM comm_room_seen WHERE room_id = ? AND vrc_id = ?'); $st->execute([$room['id'], $vrc]);
    $at = $st->fetchColumn(); $st->closeCursor();
    if ($at !== false && $now - (int)$at < 60) return;
    if ($at === false) $db->prepare('INSERT INTO comm_room_seen (room_id, vrc_id, at) VALUES (?, ?, ?)')->execute([$room['id'], $vrc, $now]);
    else $db->prepare('UPDATE comm_room_seen SET at = ? WHERE room_id = ? AND vrc_id = ?')->execute([$now, $room['id'], $vrc]);
}
/** Vor dem Anlegen eines Beitrags: Raum bestimmen, Rechte, Langsam-Modus, Raten. Rückgabe: [Raum, room_id-Wert] */
function rm_before_post(array $who, array $in, ?array $parent): array {
    $room = $parent ? rm_of_post($parent) : ((int)($in['room'] ?? 0) > 0 ? rm_get((int)$in['room']) : rm_legacy());
    if (!$room) throw new NcError('Raum nicht gefunden.');
    $a = rm_need($who, $room, 'read');
    if (!$a['write']) throw new NcError($a['why'] ?: 'Du kannst hier gerade nicht schreiben.');
    $vrc = (string)$who['vrc_id'];
    if (!$a['mod']) {
        if ($room['slow'] > 0) {
            $st = rm_db()->prepare('SELECT MAX(created) FROM comm_posts WHERE author = ? AND room_id = ?'); $st->execute([$vrc, rm_pid($room)]);
            $left = (int)$st->fetchColumn() + $room['slow'] - time();
            if ($left > 0) throw new NcError('Langsam-Modus: noch ' . $left . ' s bis zur nächsten Nachricht.');
        }
        if (nw_rate_over('room|' . $vrc, RM_RATE_MIN)) throw new NcError('Zu viele Nachrichten – kurz warten.');
        $n = rm_db()->prepare('SELECT COUNT(*) FROM comm_posts WHERE author = ? AND created > ?'); $n->execute([$vrc, time() - 3600]);
        if ((int)$n->fetchColumn() >= RM_RATE_HOUR) throw new NcError('Zu viele Beiträge – kurz Pause.');
    }
    return [$room, rm_pid($room)];
}
/** Bereich der Auto-Moderation: 0 = GhostNode-Räume, sonst die Nummer des Community-Raums */
function rm_scope(array $room): int { return $room['kind'] === 'space' ? $room['space_id'] : 0; }
/** Text prüfen (automod.php). Rückgabe: 'none' | 'flag' | 'hold' – „hold“ heißt: erst nach menschlicher Prüfung sichtbar */
function rm_automod(array $who, array $room, string $text, bool $record = true): array {
    try {
        require_once __DIR__ . '/automod.php';
        return am_evaluate(rm_scope($room), 'room_msg', rm_site_uid((string)$who['vrc_id']), $text, $record);
    } catch (Throwable $e) { error_log('rooms automod: ' . $e->getMessage()); return ['action' => 'none', 'reasons' => [], 'detail' => '']; }
}
function rm_automod_queue(array $who, array $room, int $id, array $verdict, string $text): void {
    if (($verdict['action'] ?? 'none') === 'none') return;
    try { am_enqueue(rm_scope($room), 'room_msg', $id, rm_site_uid((string)$who['vrc_id']), $verdict, $text); } catch (Throwable $e) { error_log('rooms automod: ' . $e->getMessage()); }
}
/** Zustand aus der Auto-Moderation (Admin → Auto-Moderation) übernehmen – nie löschen */
function rm_msg_state(int $id, string $state): void {
    $map = ['visible' => 'visible', 'held' => 'pending', 'hidden' => 'hidden', 'rejected' => 'hidden'];
    $p = nc_post_row($id);
    if (!$p || $p['status'] === 'deleted' || !isset($map[$state])) return;
    rm_db()->prepare('UPDATE comm_posts SET status = ? WHERE id = ?')->execute([$map[$state], $id]);
    rm_live_post($p, $state === 'visible' ? 'new' : 'del');
}
/** Darf $who diesen Beitrag als Moderation anfassen? (öffentliche Räume: Community-Moderation; Community-Räume: Rolle im Raum) */
function rm_can_mod_post(array $who, array $p): bool {
    $r = rm_of_post($p);
    return $r !== null && rm_access($who, $r)['mod'];
}
/** Meldeschwelle: genug verschiedene offene Meldungen → ausblenden bis zur Prüfung (nie löschen) */
function rm_after_report(array $p): void {
    $r = rm_of_post($p);
    if (!$r || $p['status'] !== 'visible') return;
    try {
        require_once __DIR__ . '/automod.php';
        $c = am_config(rm_scope($r));
        $st = rm_db()->prepare("SELECT COUNT(DISTINCT reporter) FROM comm_reports WHERE post_id = ? AND status = 'open'"); $st->execute([(int)$p['id']]);
        if ($c['enabled'] && (int)$st->fetchColumn() >= max(1, (int)$c['reports_n'])) {
            rm_db()->prepare("UPDATE comm_posts SET status = 'hidden' WHERE id = ?")->execute([(int)$p['id']]);
            am_enqueue(rm_scope($r), 'room_msg', (int)$p['id'], rm_site_uid((string)$p['author']), ['action' => 'hide', 'reasons' => ['reports'], 'detail' => 'Meldeschwelle erreicht'], (string)$p['text']);
            rm_live_post($p, 'del');
        }
    } catch (Throwable $e) { error_log('rooms report: ' . $e->getMessage()); }
}

// ---------- Endpunkte ----------
/** Raumliste mit Ungelesen-Zählern. $seen = {Raum-ID: zuletzt gesehene Beitrags-ID} (merkt sich die App) */
function rm_list(array $who, array $seen = []): array {
    rm_seed();
    $db = rm_db(); $vrc = (string)$who['vrc_id'];
    $rows = array_map('rm_row', $db->query('SELECT * FROM comm_rooms WHERE archived = 0 ORDER BY sort, id')->fetchAll(PDO::FETCH_ASSOC));
    $name = '';
    $nq = $db->prepare('SELECT display_name FROM nexus_accounts WHERE vrc_id = ?'); $nq->execute([$vrc]); $name = mb_strtolower(trim((string)$nq->fetchColumn())); $nq->closeCursor();
    $spaces = [];
    $out = [];
    foreach ($rows as $r) {
        $a = rm_access($who, $r);
        if (!$a['read']) continue;
        $pid = rm_pid($r);
        $last = $db->prepare("SELECT MAX(id) FROM comm_posts WHERE room_id = ? AND rating = 'sfw' AND parent = 0 AND status = 'visible'"); $last->execute([$pid]);
        $lastId = (int)$last->fetchColumn();
        $since = max(0, (int)($seen[(string)$r['id']] ?? $seen[$r['id']] ?? 0));
        $unread = 0; $mention = false;
        if ($since > 0 && $lastId > $since) {
            $u = $db->prepare("SELECT COUNT(*) FROM (SELECT id FROM comm_posts WHERE room_id = ? AND rating = 'sfw' AND parent = 0 AND status = 'visible' AND id > ? AND author <> ? LIMIT 100) x"); $u->execute([$pid, $since, $vrc]);
            $unread = (int)$u->fetchColumn();
            if ($name !== '' && mb_strlen($name) >= 2) {
                $m = $db->prepare("SELECT COUNT(*) FROM comm_posts WHERE room_id = ? AND rating = 'sfw' AND status = 'visible' AND id > ? AND author <> ? AND lower(text) LIKE ? ESCAPE '\\'");
                $m->execute([$pid, $since, $vrc, '%@' . addcslashes($name, '%_\\') . '%']);
                $mention = (int)$m->fetchColumn() > 0;
            }
        }
        $space = null;
        if ($r['kind'] === 'space') { $s = rm_space($r); $space = $s ? ['slug' => $s['slug'], 'name' => $s['name']] : null; }
        $out[] = ['id' => $r['id'], 'slug' => $r['slug'], 'name' => $r['name'], 'topic' => $r['topic'], 'kind' => $r['kind'], 'space' => $space, 'legacy' => (bool)$r['legacy'],
            'slow' => $r['slow'], 'pinned' => $r['pinned'] ? rm_pinned($who, $r) : null, 'last_id' => $lastId, 'unread' => $unread, 'mention' => $mention,
            'mod' => $a['mod'], 'can_write' => $a['write'], 'why' => $a['write'] ? '' : $a['why'], 'e2e' => false];
    }
    return ['rooms' => $out, 'e2e' => false, 'limits' => ['text' => NC_MAX_TEXT, 'per_min' => RM_RATE_MIN, 'per_hour' => RM_RATE_HOUR]];
}
function rm_pinned(array $who, array $r): ?array {
    $p = nc_post_row($r['pinned']);
    if (!$p || $p['status'] !== 'visible' || (int)$p['room_id'] !== rm_pid($r) || $p['rating'] !== 'sfw') return null;
    return nc_decorate([$p], $who)[0];
}
/** „Online in diesem Raum“: wer in den letzten 5 Minuten hineingeschaut hat (die App schickt im Privat-Modus „quiet“ und erscheint nicht) */
function rm_members(array $who, int $roomId): array {
    $r = rm_get($roomId);
    rm_need($who, $r, 'read');
    $st = rm_db()->prepare('SELECT s.vrc_id, s.at, a.display_name FROM comm_room_seen s LEFT JOIN nexus_accounts a ON a.vrc_id = s.vrc_id WHERE s.room_id = ? AND s.at > ? ORDER BY s.at DESC LIMIT 100');
    $st->execute([$r['id'], time() - RM_ONLINE_SECS]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $bx = rm_sanction($r['id'], (string)$m['vrc_id']);
        if ((int)$bx['banned']) continue;
        $out[] = ['vrc_id' => $m['vrc_id'], 'name' => (string)($m['display_name'] ?? ''), 'at' => (int)$m['at'], 'me' => $m['vrc_id'] === $who['vrc_id']];
    }
    return ['room' => $r['id'], 'members' => $out];
}
/** Moderation in einem Raum: delete, approve, hide, timeout, ban, unban, pin, unpin, slow, queue */
function rm_mod(array $who, int $roomId, string $do, array $in): array {
    $r = rm_get($roomId);
    $a = rm_need($who, $r, 'mod');
    $db = rm_db(); $note = nc_cut((string)($in['note'] ?? ''), 300);
    $space = rm_space($r);
    $log = function (string $what, string $target, string $detail) use ($who, $r, $space) {
        if ($space) { cs_log($space, rm_site_uid((string)$who['vrc_id']), 'Chatraum ' . $r['name'] . ': ' . $what, rm_site_uid($target), mb_substr($detail, 0, 300)); }
        else nw_log((string)$who['vrc_id'], 'Mod: Raum ' . $r['name'] . ' – ' . $what, $target, $detail);
    };
    $post = function () use ($in, $r): array {
        $p = nc_post_row((int)($in['id'] ?? 0));
        if (!$p || (int)$p['room_id'] !== rm_pid($r)) throw new NcError('Nachricht nicht in diesem Raum.');
        return $p;
    };
    $target = function () use ($in, $who, $r, $space, $a): string {
        $t = strtolower(trim((string)($in['vrc_id'] ?? '')));
        if ($t === '' && !empty($in['id'])) { $p = nc_post_row((int)$in['id']); $t = $p && (int)$p['room_id'] === rm_pid($r) ? (string)$p['author'] : ''; }
        if (!nx_uid_ok($t)) throw new NcError('Ungültige VRChat-User-ID.');
        if ($t === $who['vrc_id']) throw new NcError('Dich selbst kannst du nicht sperren.');
        if (nw_is_owner($t)) throw new NcError('Die Besitzerin kann nicht gesperrt werden.');
        if ($space) { $tr = cs_rank($space, rm_site_uid($t)); if ($tr >= $a['rank']) throw new NcError('Das darfst du nur bei Personen mit niedrigerer Rolle.'); }
        return $t;
    };
    switch ($do) {
        case 'queue':
            $pid = rm_pid($r);
            $pend = $db->prepare("SELECT * FROM comm_posts WHERE room_id = ? AND status IN ('pending', 'hidden') ORDER BY id DESC LIMIT 100"); $pend->execute([$pid]);
            $rep = $db->prepare("SELECT r.id, r.post_id, r.reason, r.created, p.author, p.text FROM comm_reports r JOIN comm_posts p ON p.id = r.post_id WHERE p.room_id = ? AND r.status = 'open' ORDER BY r.id LIMIT 100"); $rep->execute([$pid]);
            $san = $db->prepare('SELECT s.vrc_id, s.mute_until, s.banned, s.note, a.display_name AS name FROM comm_room_sanctions s LEFT JOIN nexus_accounts a ON a.vrc_id = s.vrc_id WHERE s.room_id = ? AND (s.banned = 1 OR s.mute_until > ?)'); $san->execute([$r['id'], time()]);
            return ['held' => nc_decorate($pend->fetchAll(PDO::FETCH_ASSOC), $who), 'reports' => $rep->fetchAll(PDO::FETCH_ASSOC), 'sanctions' => $san->fetchAll(PDO::FETCH_ASSOC)];
        case 'delete':
            $p = $post();
            $db->prepare("UPDATE comm_posts SET status = 'deleted', text = '', media = '[]' WHERE id = ?")->execute([(int)$p['id']]);
            $db->prepare("UPDATE comm_reports SET status = 'done', resolver = ?, result = 'delete' WHERE post_id = ? AND status = 'open'")->execute([$who['vrc_id'], (int)$p['id']]);
            try { require_once __DIR__ . '/automod.php'; am_resolved('room_msg', (int)$p['id'], false, 'app'); } catch (Throwable $e) { /* egal */ }
            $log('Nachricht gelöscht', (string)$p['author'], '#' . $p['id'] . ($note ? ' – ' . $note : ''));
            rm_live_post($p, 'del');
            break;
        case 'approve': case 'hide':
            $p = $post();
            if ($p['status'] === 'deleted') throw new NcError('Schon gelöscht.');
            $db->prepare('UPDATE comm_posts SET status = ?, mod_note = ? WHERE id = ?')->execute([$do === 'approve' ? 'visible' : 'hidden', $note, (int)$p['id']]);
            if ($do === 'approve') foreach (json_decode($p['media'] ?: '[]', true) ?: [] as $m) $db->prepare("UPDATE comm_media SET status = 'ok' WHERE id = ? AND rating = 'sfw'")->execute([$m]);
            $db->prepare("UPDATE comm_reports SET status = 'done', resolver = ?, result = ? WHERE post_id = ? AND status = 'open'")->execute([$who['vrc_id'], $do, (int)$p['id']]);
            try { require_once __DIR__ . '/automod.php'; am_resolved('room_msg', (int)$p['id'], $do === 'approve', 'app'); } catch (Throwable $e) { /* egal */ }
            $log($do === 'approve' ? 'freigegeben' : 'ausgeblendet', (string)$p['author'], '#' . $p['id'] . ($note ? ' – ' . $note : ''));
            rm_live_post($p, $do === 'approve' ? 'new' : 'del');
            break;
        case 'timeout': case 'ban': case 'unban':
            $t = $target();
            $s = rm_sanction($r['id'], $t);
            $mins = max(1, min(RM_TIMEOUT_MAX, (int)($in['minutes'] ?? 10)));
            $until = $do === 'timeout' ? time() + $mins * 60 : ($do === 'unban' ? 0 : (int)$s['mute_until']);
            $ban = $do === 'ban' ? 1 : ($do === 'unban' ? 0 : (int)$s['banned']);
            $db->prepare('DELETE FROM comm_room_sanctions WHERE room_id = ? AND vrc_id = ?')->execute([$r['id'], $t]);
            if ($until > time() || $ban) $db->prepare('INSERT INTO comm_room_sanctions (room_id, vrc_id, mute_until, banned, note, by_id, at) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$r['id'], $t, $until, $ban, $note, $who['vrc_id'], time()]);
            $log(['timeout' => 'Auszeit ' . $mins . ' min', 'ban' => 'aus dem Raum ausgeschlossen', 'unban' => 'Sperre aufgehoben'][$do], $t, $note);
            if ($do === 'ban') { require_once __DIR__ . '/toybox.php'; rm_live($r, 'revoked', 0, tb_hash($t)); }
            break;
        case 'pin': case 'unpin':
            $id = 0;
            if ($do === 'pin') { $p = $post(); if ($p['status'] !== 'visible' || (int)$p['parent']) throw new NcError('Nur sichtbare Nachrichten (keine Antworten) lassen sich anheften.'); $id = (int)$p['id']; }
            $db->prepare('UPDATE comm_rooms SET pinned = ? WHERE id = ?')->execute([$id, $r['id']]);
            $log($do === 'pin' ? 'Nachricht angeheftet' : 'Anheften aufgehoben', '', $id ? '#' . $id : '');
            rm_live($r, 'pin', $id);
            break;
        case 'slow':
            $secs = max(0, min(RM_SLOW_MAX, (int)($in['secs'] ?? 0)));
            $db->prepare('UPDATE comm_rooms SET slow = ? WHERE id = ?')->execute([$secs, $r['id']]);
            $log('Langsam-Modus ' . ($secs ? $secs . ' s' : 'aus'), '', '');
            rm_live($r, 'room', 0);
            break;
        default: throw new NcError('Unbekannte Aktion.');
    }
    return ['ok' => true, 'msg' => 'Erledigt.'];
}
/** Community-Raum (spaces.php) bekommt einen Chatraum – ab Rolle „Verwaltung“, höchstens 10 je Community-Raum */
function rm_create_space_room(array $who, string $slug, string $name, string $topic): array {
    require_once __DIR__ . '/spaces.php';
    $s = cs_space($slug);
    if (!$s || $s['status'] !== 'active') throw new NcError('Community-Raum nicht gefunden.');
    if (cs_rank($s, rm_site_uid((string)$who['vrc_id'])) < CS_RANK['admin']) throw new NcError('Chaträume anlegen darf nur die Verwaltung dieses Community-Raums.');
    $name = nc_cut(str_replace("\n", ' ', $name), 40); $topic = nc_cut(str_replace("\n", ' ', $topic), 200);
    $plain = trim((string)preg_replace('/[^\p{L}\p{N}_ -]/u', '', ltrim($name, '#')));
    if (mb_strlen($plain) < 2) throw new NcError('Bitte einen Namen mit mindestens 2 Zeichen.');
    $db = rm_db();
    $n = $db->prepare('SELECT COUNT(*) FROM comm_rooms WHERE space_id = ? AND archived = 0'); $n->execute([$s['id']]);
    if ((int)$n->fetchColumn() >= RM_SPACE_ROOMS) throw new NcError('Höchstens ' . RM_SPACE_ROOMS . ' Chaträume je Community-Raum.');
    $rs = 's' . $s['id'] . '-' . substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $plain) ?: 'raum')), '-') ?: 'raum', 0, 24) . '-' . bin2hex(random_bytes(2));
    $db->prepare("INSERT INTO comm_rooms (slug, name, topic, kind, space_id, legacy, slow, pinned, sort, archived, by_id, created) VALUES (?, ?, ?, 'space', ?, 0, 0, 0, 1000, 0, ?, ?)")
        ->execute([$rs, '#' . $plain, $topic, $s['id'], $who['vrc_id'], time()]);
    $id = (int)$db->lastInsertId();
    cs_log($s, rm_site_uid((string)$who['vrc_id']), 'Chatraum angelegt', 0, '#' . $plain);
    return ['ok' => true, 'id' => $id, 'msg' => 'Chatraum angelegt.'];
}
/** Community-Raum gelöscht: seine Chaträume schließen, Nachrichten löschen (die Daten gehören der Community) */
function rm_space_gone(int $sid): void {
    $db = rm_db();
    $st = $db->prepare('SELECT id FROM comm_rooms WHERE space_id = ?'); $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        $db->prepare("UPDATE comm_posts SET status = 'deleted', text = '', media = '[]' WHERE room_id = ?")->execute([(int)$rid]);
        foreach (['comm_room_seen', 'comm_room_sanctions'] as $t) $db->prepare('DELETE FROM ' . $t . ' WHERE room_id = ?')->execute([(int)$rid]);
    }
    $db->prepare('UPDATE comm_rooms SET archived = 1, pinned = 0 WHERE space_id = ?')->execute([$sid]);
}
/** Live-Dienst: welche Räume darf dieses Konto mitlesen? (nur Kennungen, kein Inhalt) */
function rm_live_rooms(array $who): array { return array_map(fn($r) => (int)$r['id'], rm_list($who)['rooms']); }

// ---------- Datenschutz (me.php) ----------
function rm_export_vrc(string $vrc): array {
    $db = rm_db();
    $st = $db->prepare("SELECT p.id, p.room_id, p.parent, p.text, p.media, p.created, p.edited, p.status FROM comm_posts p WHERE p.author = ? AND p.rating = 'sfw' AND p.status <> 'deleted' ORDER BY p.id"); $st->execute([strtolower($vrc)]);
    $names = [0 => rm_legacy()['name']];
    foreach ($db->query('SELECT id, name FROM comm_rooms WHERE legacy = 0')->fetchAll(PDO::FETCH_ASSOC) as $r) $names[(int)$r['id']] = $r['name'];
    $msgs = array_map(fn($m) => ['id' => (int)$m['id'], 'room' => $names[(int)$m['room_id']] ?? '#' . $m['room_id'], 'reply_to' => (int)$m['parent'], 'text' => $m['text'], 'images' => json_decode($m['media'] ?: '[]', true) ?: [],
        'created' => date('c', (int)$m['created']), 'edited' => $m['edited'] ? date('c', (int)$m['edited']) : '', 'status' => $m['status']], $st->fetchAll(PDO::FETCH_ASSOC));
    $sn = $db->prepare('SELECT room_id, mute_until, banned, note, at FROM comm_room_sanctions WHERE vrc_id = ?'); $sn->execute([strtolower($vrc)]);
    return ['messages' => $msgs, 'room_sanctions' => $sn->fetchAll(PDO::FETCH_ASSOC), 'note' => 'Chaträume sind Community-Chat (nicht Ende-zu-Ende-verschlüsselt). Private Chats sind verschlüsselt und nicht Teil dieses Exports.'];
}
function rm_count_vrc(string $vrc): int {
    $st = rm_db()->prepare("SELECT COUNT(*) FROM comm_posts WHERE author = ? AND rating = 'sfw' AND status <> 'deleted'"); $st->execute([strtolower($vrc)]);
    return (int)$st->fetchColumn();
}
/** Eigene Nachrichten in allen Chaträumen löschen (Text + Bilder weg, Platzhalter bleibt für Antworten); Anwesenheit weg. Sanktionen bleiben (Moderations-Nachweis). */
function rm_delete_vrc(string $vrc): int {
    $db = rm_db(); $vrc = strtolower($vrc);
    $st = $db->prepare("SELECT id FROM comm_posts WHERE author = ? AND rating = 'sfw' AND status <> 'deleted'"); $st->execute([$vrc]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $db->prepare("UPDATE comm_posts SET status = 'deleted', text = '', media = '[]' WHERE author = ? AND rating = 'sfw'")->execute([$vrc]);
    $db->prepare('DELETE FROM comm_room_seen WHERE vrc_id = ?')->execute([$vrc]);
    try { require_once __DIR__ . '/automod.php'; foreach ($ids as $id) am_content_gone('room_msg', $id); } catch (Throwable $e) { /* egal */ }
    foreach ($ids as $id) { try { nc_ap($id); } catch (Throwable $e) { /* Fediverse egal */ } }
    return count($ids);
}

// ---------- Live-Dienst (apps/nexus-live) ----------
function rm_live_post(array $p, string $ev): void {
    $r = rm_of_post($p);
    if ($r && $p['rating'] === 'sfw') rm_live($r, $ev, (int)$p['id']);
}
/** Meldung an den Live-Dienst: nur Raum, Art und Beitrags-ID (nie Text). Fehler stören nie. revoke = Briefkasten, der den Raum verlassen muss. */
function rm_live(array $room, string $ev, int $id, string $revoke = ''): void {
    $msg = ['room' => (int)$room['id'], 'ev' => $ev, 'id' => $id] + ($revoke !== '' ? ['revoke' => $revoke] : []);
    if (isset($GLOBALS['__rm_live_log'])) { $GLOBALS['__rm_live_log'][] = $msg; return; }   // Tests
    $secret = (string)getenv('GN_LIVE_SECRET');
    if (strlen($secret) < 32) return;
    $url = rtrim((string)(getenv('GN_LIVE_URL') ?: 'http://127.0.0.1:18093'), '/') . '/live/room';
    if (!preg_match('#^http://(127\.0\.0\.1|localhost|\[::1\])(:\d+)?/#', $url)) return;   // nur der lokale Dienst
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 0.8, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\nX-GhostNode-Live: " . $secret . "\r\n", 'content' => json_encode($msg)]]);
    @file_get_contents($url, false, $ctx);
}
