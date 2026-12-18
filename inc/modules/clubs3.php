<?php
declare(strict_types=1);
/**
 * 9.3 Moderations-Dashboard für Nexus-Clubs (baut auf clubs.php / clubs2.php auf, gleiche Aktionen für Web und App):
 *   - moddash: Mitglieder mit Rollen (+ offene Bewerbungen), Sperren mit Grund/Ablauf, Moderations-Protokoll des Clubs –
 *     für jede Zeile liefert der Server, was die angemeldete Person dort darf (Rangfolge: Seiten-Moderation > Besitzer:in > Moderation > Mitglied).
 *   - mod_role {target, role: member|mod}, mod_ban {target, hours, reason}, mod_unban {target}: Rangprüfung serverseitig.
 *   - Jede Moderations-Aktion (auch die bisherigen: manage, ban, unban, appeal_decide, queue_decide, wordfilter, post_mod, Einladungen)
 *     landet im Club-Protokoll (club_modlog) und im Protokoll der Webseite (audit_log).
 *   - Lücken geschlossen: Sperren von Moderator:innen kann nur aufheben, wer über ihnen steht (Rolle beim Sperren in club_bans.role_at).
 * Nur Daten der Webseite – keine VRChat-Gruppen-Moderation (bräuchte die VRChat-Sitzung der Person).
 */

const CL3_RANK = ['' => 0, 'pending' => 0, 'banned' => 0, 'member' => 1, 'mod' => 2, 'owner' => 3, 'site_mod' => 4];
/** Aktionen, die ins Protokoll gehören → Bezeichnung */
const CL3_LOGGED = ['manage' => 'Mitglied', 'ban' => 'Sperre', 'unban' => 'Sperre aufgehoben', 'appeal_decide' => 'Einspruch', 'queue_decide' => 'Warteschlange',
    'wordfilter' => 'Wortfilter', 'post_mod' => 'Beitrag', 'gallery_del' => 'Galerie', 'invite_new' => 'Einladungslink', 'invite_delete' => 'Einladungslink gelöscht',
    'update' => 'Club-Einstellungen', 'event_cancel' => 'Event abgesagt', 'mod_role' => 'Rolle', 'mod_ban' => 'Sperre', 'mod_unban' => 'Sperre aufgehoben'];
const CL3_LOG_KEEP = 400 * 86400;

function cl3_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('clubs_schema3', '0') === '1') return;
    cl2_schema();
    $db = nc_db();
    $db->exec("CREATE TABLE IF NOT EXISTS club_modlog (id INTEGER PRIMARY KEY AUTOINCREMENT, club_id INTEGER NOT NULL, ts INTEGER NOT NULL, actor TEXT NOT NULL, action TEXT NOT NULL,
        target TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_club_modlog ON club_modlog(club_id, id)');
    if (!in_array('role_at', db_columns($db, 'club_bans'), true)) $db->exec("ALTER TABLE club_bans ADD COLUMN role_at TEXT NOT NULL DEFAULT ''");
    set_setting('clubs_schema3', '1');
}

/** Rang der handelnden Person im Club */
function cl3_rank_of(array $c, array $who): int {
    if (!empty($who['_mod'])) return CL3_RANK['site_mod'];
    if ((string)$c['owner'] === (string)$who['vrc_id']) return CL3_RANK['owner'];
    return CL3_RANK[cl_role($c, $who)] ?? 0;
}
/** Rang eines Ziels (Mitglied, Bewerbung oder Fremde:r) */
function cl3_rank_target(array $c, string $target): int {
    if ($target === (string)$c['owner']) return CL3_RANK['owner'];
    $m = cl_member((int)$c['id'], $target);
    return $m && $m['status'] === 'active' ? (CL3_RANK[$m['role']] ?? 1) : 1;
}
/** darf $who das Ziel anfassen? Nur, wer echt darüber steht; die Besitzer:in nie */
function cl3_can_touch(array $c, array $who, string $target): bool {
    if ($target === (string)$c['owner'] || $target === (string)$who['vrc_id']) return false;
    return cl3_rank_of($c, $who) > cl3_rank_target($c, $target);
}
function cl3_need_touch(array $c, array $who, string $target): void {
    if (!cl3_can_touch($c, $who, $target)) throw new NcError('Das darfst du nicht: nur bei Personen mit niedrigerer Rolle (die Besitzer:in kann niemand ändern).');
}

function cl3_log(array $c, array $who, string $action, string $target = '', string $detail = ''): void {
    cl3_schema();
    nc_db()->prepare('INSERT INTO club_modlog (club_id, ts, actor, action, target, detail) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([(int)$c['id'], time(), (string)$who['vrc_id'], mb_substr($action, 0, 80), mb_substr($target, 0, 80), nc_cut($detail, 300)]);
    if (random_int(1, 40) === 1) nc_db()->prepare('DELETE FROM club_modlog WHERE ts < ?')->execute([time() - CL3_LOG_KEEP]);
    if (function_exists('audit')) audit('Club-Moderation', '„' . mb_substr((string)$c['name'], 0, 40) . '“ (#' . (int)$c['id'] . ') · ' . $action . ($target !== '' ? ' · ' . $target : '') . ($detail !== '' ? ' · ' . mb_substr($detail, 0, 120) : ''));
}

/** Prüfungen VOR den bisherigen Aktionen (Rangfolge auch bei Aufheben/Einsprüchen) */
function cl3_before(array $who, string $a, array $in): void {
    if ($a === 'ban' || ($a === 'manage' && ($in['do'] ?? '') === 'ban')) {   // Rolle vor dem Sperren merken (Mitgliedschaft wird dabei entfernt)
        try { $c = cl_get((string)($in['club'] ?? '')); $m = cl_member((int)$c['id'], (string)($in['target'] ?? '')); $GLOBALS['cl3_ban_role'] = $m && $m['status'] === 'active' ? (string)$m['role'] : 'member'; } catch (Throwable $e) { /* Fehler meldet die Aktion selbst */ }
        return;
    }
    if (!in_array($a, ['unban', 'appeal_decide', 'mod_unban'], true)) return;
    cl3_schema();
    $c = cl_get((string)($in['club'] ?? ''));
    cl_need_staff($c, $who);
    $st = nc_db()->prepare('SELECT role_at FROM club_bans WHERE club_id = ? AND vrc_id = ?'); $st->execute([(int)$c['id'], (string)($in['target'] ?? '')]);
    $was = (string)($st->fetchColumn() ?: 'member');
    if (cl3_rank_of($c, $who) <= (CL3_RANK[$was] ?? 1)) throw new NcError('Diese Sperre kann nur aufheben, wer über der gesperrten Rolle steht.');
}
/** nach einer erfolgreichen Aktion protokollieren */
function cl3_after(array $who, string $a, array $in, array $res): void {
    if (!isset(CL3_LOGGED[$a])) return;
    try {
        $c = cl_get((string)($in['club'] ?? ($a === 'event_cancel' ? (string)(cl_event_row((int)($in['id'] ?? 0))['club_id'] ?? '') : '')));
    } catch (Throwable $e) { return; }
    if ($a === 'post_mod' || $a === 'gallery_del' || $a === 'update' || $a === 'event_cancel') { if (!cl_is_staff($c, $who)) return; }   // eigene Beiträge löschen ist keine Moderation
    $detail = (string)($res['msg'] ?? '');
    if ($a === 'manage') $detail = (string)($in['do'] ?? '') . ' – ' . $detail;
    if (in_array($a, ['ban', 'mod_ban'], true) && trim((string)($in['reason'] ?? '')) !== '') $detail .= ' Grund: ' . (string)$in['reason'];
    if ($a === 'appeal_decide') $detail = (!empty($in['accept']) ? 'angenommen' : 'abgelehnt');
    if (in_array($a, ['post_mod', 'queue_decide', 'gallery_del', 'event_cancel'], true)) $detail = '#' . (int)($in['id'] ?? 0) . ' ' . $detail;
    if ($a === 'ban' || $a === 'mod_ban' || ($a === 'manage' && ($in['do'] ?? '') === 'ban')) {   // Rolle beim Sperren merken (für die Rangprüfung beim Aufheben)
        $role = (string)($GLOBALS['cl3_ban_role'] ?? 'member');
        nc_db()->prepare('UPDATE club_bans SET role_at = ? WHERE club_id = ? AND vrc_id = ?')->execute([$role, (int)$c['id'], (string)($in['target'] ?? '')]);
    }
    cl3_log($c, $who, CL3_LOGGED[$a], (string)($in['target'] ?? ''), $detail);
}

/** Dashboard-Daten */
function cl3_dash(array $who, array $c): array {
    cl_need_staff($c, $who); cl3_schema();
    $db = nc_db(); $cid = (int)$c['id']; $my = cl3_rank_of($c, $who);
    $m = $db->prepare("SELECT vrc_id, role, status, joined FROM club_members WHERE club_id = ? AND status IN ('active', 'pending') ORDER BY CASE role WHEN 'owner' THEN 0 WHEN 'mod' THEN 1 ELSE 2 END, joined LIMIT 1000");
    $m->execute([$cid]); $mem = $m->fetchAll(PDO::FETCH_ASSOC);
    $b = $db->prepare('SELECT * FROM club_bans WHERE club_id = ? ORDER BY created DESC LIMIT 300'); $b->execute([$cid]);
    $bans = array_values(array_filter($b->fetchAll(PDO::FETCH_ASSOC), fn($x) => (int)$x['until'] === 0 || (int)$x['until'] > time()));
    $l = $db->prepare('SELECT * FROM club_modlog WHERE club_id = ? ORDER BY id DESC LIMIT 200'); $l->execute([$cid]); $log = $l->fetchAll(PDO::FETCH_ASSOC);
    $names = nc_names(array_merge(array_column($mem, 'vrc_id'), array_column($bans, 'vrc_id'), array_column($bans, 'by_id'), array_column($log, 'actor'), array_column($log, 'target')));
    $members = [];
    foreach ($mem as $r) {
        $role = $r['vrc_id'] === $c['owner'] ? 'owner' : (string)$r['role'];
        $rank = $r['status'] === 'active' ? (CL3_RANK[$role] ?? 1) : 1;
        $touch = $r['vrc_id'] !== $c['owner'] && $r['vrc_id'] !== $who['vrc_id'] && $my > $rank;
        $roles = [];
        if ($touch && $r['status'] === 'active' && $my >= CL3_RANK['owner']) $roles = ['member', 'mod'];   // Rollen vergibt nur die Besitzer:in (bzw. Seiten-Moderation)
        $members[] = ['vrc_id' => $r['vrc_id'], 'name' => (string)($names[$r['vrc_id']] ?? ''), 'role' => $r['status'] === 'pending' ? 'pending' : $role, 'joined' => (int)$r['joined'],
            'can' => ['roles' => $roles, 'kick' => $touch && $r['status'] === 'active', 'ban' => $touch, 'accept' => $r['status'] === 'pending']];
    }
    return ['club' => ['slug' => $c['slug'], 'name' => $c['name'], 'owner' => $c['owner']], 'my_role' => cl_role($c, $who), 'my_rank' => $my,
        'counts' => ['members' => count(array_filter($members, fn($x) => $x['role'] !== 'pending')), 'pending' => count(array_filter($members, fn($x) => $x['role'] === 'pending')), 'bans' => count($bans)],
        'members' => $members,
        'bans' => array_map(fn($x) => ['vrc_id' => $x['vrc_id'], 'name' => (string)($names[$x['vrc_id']] ?? ''), 'until' => (int)$x['until'], 'reason' => (string)$x['reason'],
            'by' => (string)($names[$x['by_id']] ?? $x['by_id']), 'created' => (int)$x['created'], 'role_at' => (string)($x['role_at'] ?? ''), 'appeal' => (string)$x['appeal'], 'appeal_status' => (string)$x['appeal_status'],
            'can_unban' => $my > (CL3_RANK[(string)($x['role_at'] ?? '') ?: 'member'] ?? 1)], $bans),
        'log' => array_map(fn($x) => ['ts' => (int)$x['ts'], 'actor' => (string)($names[$x['actor']] ?? $x['actor']), 'action' => (string)$x['action'],
            'target' => (string)($x['target'] !== '' ? ($names[$x['target']] ?? $x['target']) : ''), 'detail' => (string)$x['detail']], $log),
        'durations' => [1 => '1 Stunde', 24 => '1 Tag', 72 => '3 Tage', 168 => '1 Woche', 720 => '30 Tage', 2160 => '90 Tage', 0 => 'dauerhaft']];
}

/** neue Aktionen des Dashboards; null = nicht zuständig */
function cl3_action(array $who, string $a, array $in): ?array {
    if (!in_array($a, ['moddash', 'mod_role', 'mod_ban', 'mod_unban'], true)) return null;
    cl3_schema();
    $c = cl_get((string)($in['club'] ?? ''));
    cl_need_staff($c, $who);
    $t = (string)($in['target'] ?? '');
    switch ($a) {
        case 'moddash': return cl3_dash($who, $c);
        case 'mod_role': {
            if (!cl_target_ok($c, $t)) throw new NcError('Unbekanntes Konto.');
            cl3_need_touch($c, $who, $t);
            if (cl3_rank_of($c, $who) < CL3_RANK['owner']) throw new NcError('Rollen vergibt nur die Besitzer:in.');
            $role = (string)($in['role'] ?? '');
            if (!in_array($role, ['member', 'mod'], true)) throw new NcError('Unbekannte Rolle.');
            $m = cl_member((int)$c['id'], $t);
            if (!$m || $m['status'] !== 'active') throw new NcError('Nur aktive Mitglieder bekommen eine Rolle.');
            nc_db()->prepare('UPDATE club_members SET role = ? WHERE club_id = ? AND vrc_id = ?')->execute([$role, $c['id'], $t]);
            return ['msg' => $role === 'mod' ? 'Jetzt Moderator:in.' : 'Jetzt Mitglied.'];
        }
        case 'mod_ban': {
            if (!cl_target_ok($c, $t)) throw new NcError('Unbekanntes Konto.');
            cl3_need_touch($c, $who, $t);
            $reason = nc_cut((string)($in['reason'] ?? ''), 300);
            if (mb_strlen($reason) < 3) throw new NcError('Bitte einen Grund angeben (mindestens 3 Zeichen) – er steht im Protokoll und die Person sieht ihn.');
            $m = cl_member((int)$c['id'], $t);
            $GLOBALS['cl3_ban_role'] = $m && $m['status'] === 'active' ? (string)$m['role'] : 'member';
            return cl2_ban_set($who, $c, $t, max(0, (int)($in['hours'] ?? 0)), $reason);
        }
        case 'mod_unban': return cl2_unban($who, $c, $t);
    }
    return null;
}
