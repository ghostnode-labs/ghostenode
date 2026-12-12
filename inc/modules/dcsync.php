<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.9 „DC × VRChat Sync“ und Discord ↔ Nexus (Besitzerin, 2026-12-12) – Webseiten-Seite. Eigene Umsetzung für GhostNode.
 *
 * Ein Discord-Server wird mit der VRChat-Gruppe des GhostNode-Gruppenkontos (inc/modules/vrcgruppe.php) verknüpft. Synchronisiert
 * werden NUR Personen mit aktivem GhostNode-Konto, das Discord (users.discord_id) UND VRChat (Verbindung der Webseite, me_vrc)
 * verknüpft hat – die Zuordnung Discord-ID ↔ Konto ↔ VRChat-ID kommt nur von hier, nie aus Namen. Alle anderen werden nie angefasst.
 *
 * Aufteilung:
 *  - Der Bot (node_discord, vrcsync.js) liest hier den Stand (Mitgliedschaft + Gruppenrollen der verknüpften Personen) und setzt
 *    NUR Discord-Rollen (Richtung VRChat → Discord). Discord-Rechte prüft der Bot (rolesafe), nie gefährliche Rollen.
 *  - VRChat-Rollen (Richtung Discord → VRChat) schreibt NUR die Webseite im Cron über das Gruppenkonto (vg_api „auto“: Budget,
 *    Rückzug bei 429, Pause bei Not-Aus/Wartung). Der Bot meldet nur, welche abgebildeten Discord-Rollen jemand hat.
 *  - Schalter der Webseite (nur Besitzerin + Passwort/2FA, Zentrale „VRChat-Gruppenkonto“): „dcsync“ (Abgleich überhaupt erlaubt)
 *    und „dcsync_write“ (zusätzlich Discord → VRChat schreiben). Ohne diese Schalter liefert die Webseite nichts.
 *  - Einrichten (Zuordnungstabelle) darf, wer auf der Webseite die Gruppe moderieren darf (Besitzerin oder Recht vrcgroup.moderate)
 *    UND im Bot-Dashboard „Server verwalten“ + „Rollen verwalten“ hat (prüft der Bot). Einschalten nur nach frischem Probelauf.
 *    Abschalten geht immer (auch nur mit Discord-Rechten).
 *  - Nie: Kicken/Bannen (nur Rollen), VRChat-Rollen mit Moderations-/Verwaltungsrechten vergeben, 18+-Rollen (Name/Rechte) –
 *    18+ läuft im Bot nur über adult.js.
 *  - Mitglieder schalten den Abgleich für sich ab (Datenschutz-Center, user_prefs „dc_sync_off“); dann wird nichts mehr geändert
 *    und offene Aufträge verfallen. „Online in VRChat“ zeigt der Bot nur mit Freigabe („dc_online“, Standard aus).
 *
 * Studierte Quelle (nur gelesen, kein Code übernommen): github.com/vrchatapi/specification, openapi/components/paths/groups.yaml
 * (Stand Dezember 2026): GET /groups/{groupId}/roles (GroupRole: id, name, permissions[], isManagementRole),
 * GET /groups/{groupId}/members/{userId} (GroupMember: roleIds, membershipStatus),
 * PUT|DELETE /groups/{groupId}/members/{userId}/roles/{groupRoleId}.
 * Unsicher und darum vorsichtig behandelt: Antwort von GET …/members/{userId} für Nicht-Mitglieder (404 ODER membershipStatus ≠ member →
 * beides „kein Mitglied“; alles andere → „unbekannt“, dann ändert der Bot nichts).
 */
require_once __DIR__ . '/vrcgruppe.php';
require_once __DIR__ . '/me.php';

const DCS_DIRS = ['v2d' => 'VRChat → Discord', 'd2v' => 'Discord → VRChat', 'both' => 'beide Richtungen'];
const DCS_MAP_MAX = 25;
const DCS_MEMBER_TTL = 1800;      // Mitgliedschaft je Person höchstens alle 30 min bei VRChat abfragen
const DCS_RUN_READS = 5;          // höchstens 5 Mitglieds-Abfragen je Lauf (Budget des Gruppenkontos schonen)
const DCS_DRY_TTL = 1800;         // Probelauf gilt 30 min
const DCS_ROLES_TTL = 21600;      // Gruppenrollen 6 h zwischenspeichern
const DCS_LINKED_MAX = 2000;
const DCS_QUEUE_TRIES = 5;
const DCS_WORLD_FETCH_HOUR = 20;  // /welt: unbekannte Welten je Stunde bei VRChat nachschlagen
const DCS_ROLE_RX = '/^grol_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';
const DCS_SNOW_RX = '/^\d{15,22}$/';
/** VRChat-Gruppenrechte, die eine per Abgleich VERGEBENE Rolle haben darf (nur Instanzen betreten/öffnen, Warteschlange) – alles andere gilt als Moderation/Verwaltung */
const DCS_SAFE_PERMS = ['group-instance-join', 'group-instance-open-create', 'group-instance-plus-create', 'group-instance-public-create', 'group-instance-restricted-create',
                        'group-instance-plus-portal', 'group-instance-plus-portal-unlocked', 'group-instance-queue-priority'];

final class DcsError extends RuntimeException {}

function dcs_now(): int { return vg_now(); }

// ---------------------------------------------------------------- Tabellen (eigene, additiv, idempotent – SQLite und MySQL)

function dcs_db(): PDO { dcs_schema(); return site_db(); }
function dcs_schema(): void {
    static $done = false;
    if ($done) return;
    vg_schema();
    $db = site_db();
    if (setting('dcsync_schema', '0') === '1' && in_array('dcs_queue', db_tables($db), true)) { $done = true; return; }
    $db->exec("CREATE TABLE IF NOT EXISTS dcs_guilds (guild_id TEXT PRIMARY KEY, group_id TEXT NOT NULL DEFAULT '', enabled INTEGER NOT NULL DEFAULT 0, conf TEXT NOT NULL DEFAULT '{}',
        linked_by INTEGER NOT NULL DEFAULT 0, linked_at INTEGER NOT NULL DEFAULT 0, updated_by INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL DEFAULT 0,
        dry_hash TEXT NOT NULL DEFAULT '', dry_at INTEGER NOT NULL DEFAULT 0)");
    // Stand je Person in der Gruppe: state = member | none | unknown
    $db->exec("CREATE TABLE IF NOT EXISTS dcs_members (group_id TEXT NOT NULL, vrc_id TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'unknown', role_ids TEXT NOT NULL DEFAULT '[]',
        checked INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (group_id, vrc_id))");
    // VRChat-Rollen, die der Abgleich selbst vergeben hat – entfernt wird nur, was hier steht (nie von Hand vergebene Rollen)
    $db->exec("CREATE TABLE IF NOT EXISTS dcs_granted (group_id TEXT NOT NULL, vrc_id TEXT NOT NULL, role_id TEXT NOT NULL, guild_id TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (group_id, vrc_id, role_id))");
    $db->exec("CREATE TABLE IF NOT EXISTS dcs_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, guild_id TEXT NOT NULL, group_id TEXT NOT NULL, vrc_id TEXT NOT NULL, role_id TEXT NOT NULL,
        op TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'open', created INTEGER NOT NULL DEFAULT 0, tries INTEGER NOT NULL DEFAULT 0, error TEXT NOT NULL DEFAULT '', done_at INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_dcs_queue_state ON dcs_queue (state, id)');
    set_setting('dcsync_schema', '1');
    $done = true;
}

// ---------------------------------------------------------------- Mitglieder-Einstellungen (Datenschutz-Center)

/** ['sync' => Rollen-Abgleich erlaubt (Standard an), 'online' => „online in VRChat“ im Discord zeigen (Standard aus)] */
function dcs_prefs(int $uid): array {
    $d = me_get($uid)['d'];
    return ['sync' => empty($d['dc_sync_off']), 'online' => !empty($d['dc_online'])];
}
function dcs_prefs_set(int $uid, string $what, bool $on): string {
    $p = me_get($uid); $d = $p['d'];
    if ($what === 'sync') {
        if ($on) unset($d['dc_sync_off']); else $d['dc_sync_off'] = 1;
        me_put($uid, $d);
        if (!$on) dcs_forget_user($uid);
        log_record('discord', 'Discord-Abgleich ' . ($on ? 'erlaubt' : 'abgeschaltet') . ' (eigenes Konto)', ['actor_id' => $uid, 'actor' => (string)(user_load($uid)['username'] ?? ''), 'level' => 'info'], false);
        return $on ? 'Rollen-Abgleich mit Discord ist an.' : 'Rollen-Abgleich ist für dich aus – der Bot und das Gruppenkonto ändern bei dir nichts mehr.';
    }
    if ($what === 'online') {
        if ($on) $d['dc_online'] = 1; else unset($d['dc_online']);
        me_put($uid, $d);
        return $on ? 'Discord darf zeigen, dass du gerade in VRChat bist (nur ja/nein, nie Welt oder Instanz).' : '„Online in VRChat“ wird in Discord nicht mehr gezeigt.';
    }
    throw new InvalidArgumentException('Unbekannte Einstellung.');
}
/** Abgeschaltet: offene Aufträge verwerfen und „vom Abgleich vergeben“ vergessen (damit später nie etwas entfernt wird) */
function dcs_forget_user(int $uid): void {
    $v = me_vrc($uid);
    if (!$v) return;
    $db = dcs_db();
    $db->prepare("UPDATE dcs_queue SET state = 'dropped', error = 'Abgleich vom Mitglied abgeschaltet', done_at = ? WHERE state = 'open' AND LOWER(vrc_id) = ?")->execute([dcs_now(), strtolower($v['id'])]);
    $db->prepare('DELETE FROM dcs_granted WHERE LOWER(vrc_id) = ?')->execute([strtolower($v['id'])]);
}

/** Konto gelöscht: alles zu seiner VRChat-ID entfernen (VOR dem Löschen der VRChat-Verbindung aufrufen) */
function dcs_delete_user(int $uid): void {
    $v = me_vrc($uid);
    if (!$v) return;
    dcs_forget_user($uid);
    dcs_db()->prepare('DELETE FROM dcs_members WHERE LOWER(vrc_id) = ?')->execute([strtolower($v['id'])]);
}

// ---------------------------------------------------------------- Wer ist verknüpft?

/**
 * Alle aktiven Konten mit Discord-ID, optional nur mit VRChat-Verbindung. → [['uid','did','vid','sync','online'], …]
 * Die VRChat-ID kommt nur aus der VRChat-Verbindung der Webseite (eine ID je Konto, inc/modules/vrchat.php).
 */
function dcs_linked(bool $needVrc = true): array {
    acc_schema();
    $out = [];
    $st = site_db()->query("SELECT id FROM users WHERE discord_id <> '' AND active = 1 ORDER BY id");
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (count($out) >= DCS_LINKED_MAX) break;
        $u = user_load((int)$id);
        if (!$u || empty($u['active']) || user_expired($u) || !preg_match(DCS_SNOW_RX, (string)$u['discord_id'])) continue;
        $v = me_vrc((int)$id);
        if ($needVrc && !$v) continue;
        $p = dcs_prefs((int)$id);
        $out[] = ['uid' => (int)$id, 'did' => (string)$u['discord_id'], 'vid' => $v ? strtolower($v['id']) : '', 'sync' => $p['sync'], 'online' => $p['online']];
    }
    return $out;
}

// ---------------------------------------------------------------- Pause, Rechte, Gruppe

/** Warum der Abgleich gerade nicht läuft – null = bereit. Not-Aus (Panik) und Wartung stoppen alles. */
function dcs_pause_reason(): ?string {
    if (vg_panic()) return 'Not-Aus (Panik) der Webseite ist an – der Abgleich ist gestoppt.';
    if (vg_maintenance()) return 'Wartungsmodus – der Abgleich pausiert.';
    $c = vg_conf();
    if (empty($c['enabled'])) return 'Das VRChat-Gruppenkonto der Webseite ist ausgeschaltet.';
    if (empty($c['features']['dcsync'])) return 'Die Besitzerin hat den Discord-Abgleich in der Zentrale (VRChat-Gruppenkonto) nicht freigegeben.';
    return vg_hard_pause();
}
function dcs_write_on(): bool { return !empty(vg_conf()['features']['dcsync_write']); }
function dcs_group_id(): string { $g = strtolower((string)vg_conf()['group_id']); return preg_match(VG_GROUP_RX, $g) ? $g : ''; }
/** Einrichten: Besitzerin oder Recht „vrcgroup.moderate“ (wie die Gruppen-Moderation der Webseite) – nie in „Ansicht als Rolle“ */
function dcs_can_setup(?array $u): bool { return vg_can_moderate($u); }

/** Gilt eine VRChat-Rolle als Moderation/Verwaltung? (Management-Rolle, „*“ oder ein Recht außerhalb der sicheren Liste) */
function dcs_role_is_mod(array $r): bool {
    if (!empty($r['isManagementRole'])) return true;
    foreach ((array)($r['permissions'] ?? []) as $p) if (!in_array((string)$p, DCS_SAFE_PERMS, true)) return true;
    return false;
}
/** 18+ am Namen/der Beschreibung erkennbar? Solche Rollen synchronisiert der Abgleich nie (18+ nur über adult.js im Bot) */
function dcs_role_is_adult(array $r): bool {
    if (in_array('group-instance-age-gated-create', array_map('strval', (array)($r['permissions'] ?? [])), true)) return true;
    return vg_is_nsfw((string)($r['name'] ?? '') . ' ' . (string)($r['description'] ?? ''));
}

/** Gruppenrollen (zwischengespeichert). → [['id','name','mod','adult','order'], …]; $refresh erzwingt die Abfrage (Budget „auto“) */
function dcs_roles(bool $refresh = false): array {
    $c = json_decode(vg_kv('dcs_roles', '{}'), true);
    $gid = dcs_group_id();
    $fresh = is_array($c) && ($c['group'] ?? '') === $gid && (int)($c['ts'] ?? 0) > dcs_now() - DCS_ROLES_TTL;
    if ($gid !== '' && ($refresh || !$fresh) && dcs_pause_reason() === null) {
        try {
            $items = [];
            foreach ((array)vg_api('GET', '/groups/' . rawurlencode($gid) . '/roles', [], null, 'auto') as $r) {
                if (!is_array($r) || !preg_match(DCS_ROLE_RX, (string)($r['id'] ?? ''))) continue;
                $items[] = ['id' => (string)$r['id'], 'name' => mb_substr((string)($r['name'] ?? ''), 0, 80), 'mod' => dcs_role_is_mod($r), 'adult' => dcs_role_is_adult($r), 'order' => (int)($r['order'] ?? 0)];
            }
            usort($items, fn($a, $b) => $a['order'] <=> $b['order']);
            $c = ['group' => $gid, 'ts' => dcs_now(), 'items' => array_slice($items, 0, 100)];
            vg_kv_set('dcs_roles', json_encode($c, JSON_UNESCAPED_UNICODE));
        } catch (VgError $e) { /* alter Stand bleibt – Budget/Rückzug/Sitzung */ }
    }
    return is_array($c) && ($c['group'] ?? '') === $gid ? (array)($c['items'] ?? []) : [];
}
function dcs_role(string $id): ?array { foreach (dcs_roles() as $r) if ($r['id'] === $id) return $r; return null; }

// ---------------------------------------------------------------- Verknüpfung Server ↔ Gruppe

function dcs_conf_default(): array { return ['member_role' => '', 'map' => [], 'notify' => true]; }
function dcs_link(string $guild): ?array {
    if (!preg_match(DCS_SNOW_RX, $guild)) return null;
    $st = dcs_db()->prepare('SELECT * FROM dcs_guilds WHERE guild_id = ?'); $st->execute([$guild]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r) return null;
    $c = json_decode((string)$r['conf'], true);
    $r['conf'] = array_replace(dcs_conf_default(), is_array($c) ? $c : []);
    $r['enabled'] = (int)$r['enabled'] === 1;
    return $r;
}
/** Prüfsumme der Einstellungen (für „erst Probelauf, dann einschalten“) */
function dcs_conf_hash(array $conf, string $group): string {
    $m = array_map(fn($x) => [$x['vrc'], $x['dc'], $x['dir']], (array)$conf['map']);
    sort($m);
    return hash('sha256', json_encode([$group, (string)$conf['member_role'], $m]));
}

/**
 * Zuordnungstabelle prüfen. Discord-Seite (Rolle vorhanden, nicht gefährlich, nicht 18+) prüft der Bot vor dem Aufruf;
 * hier: VRChat-Rollen vorhanden, Richtung gültig, VRChat-Rollen mit Moderationsrechten nie als Ziel (d2v/both), nie 18+.
 */
function dcs_conf_validate(array $in, array $roles): array {
    $byId = []; foreach ($roles as $r) $byId[$r['id']] = $r;
    $c = dcs_conf_default();
    $mr = (string)($in['member_role'] ?? '');
    if ($mr !== '' && !preg_match(DCS_SNOW_RX, $mr)) throw new InvalidArgumentException('Ungültige Discord-Rolle für „Gruppenmitglied“.');
    $c['member_role'] = $mr;
    $c['notify'] = !isset($in['notify']) || !empty($in['notify']);
    $seen = [];
    foreach (array_slice((array)($in['map'] ?? []), 0, DCS_MAP_MAX + 1) as $row) {
        if (!is_array($row)) continue;
        $vrc = (string)($row['vrc'] ?? ''); $dc = (string)($row['dc'] ?? ''); $dir = (string)($row['dir'] ?? 'v2d');
        if ($vrc === '' && $dc === '') continue;
        if (!preg_match(DCS_ROLE_RX, $vrc) || !isset($byId[$vrc])) throw new InvalidArgumentException('Unbekannte VRChat-Gruppenrolle – bitte die Rollenliste neu laden.');
        if (!preg_match(DCS_SNOW_RX, $dc)) throw new InvalidArgumentException('Ungültige Discord-Rolle in der Zuordnung.');
        if (!isset(DCS_DIRS[$dir])) $dir = 'v2d';
        $r = $byId[$vrc];
        if ($r['adult']) throw new InvalidArgumentException('Die VRChat-Rolle „' . $r['name'] . '“ wirkt wie eine 18+-Rolle – 18+ läuft nie über den Gruppen-Abgleich (nur über das 18+-Tor des Bots).');
        if ($dir !== 'v2d' && $r['mod']) throw new InvalidArgumentException('Die VRChat-Rolle „' . $r['name'] . '“ hat Moderations- oder Verwaltungsrechte – solche Rollen vergibt nur ein Mensch von Hand (Richtung nur „VRChat → Discord“ möglich).');
        if ($dc === $mr && $mr !== '') throw new InvalidArgumentException('Die Rolle „Gruppenmitglied“ kann nicht zusätzlich in der Zuordnung stehen.');
        $k = $vrc . '|' . $dc;
        if (isset($seen[$k])) throw new InvalidArgumentException('Eine Zuordnung steht doppelt in der Tabelle.');
        $seen[$k] = 1;
        $c['map'][] = ['vrc' => $vrc, 'dc' => $dc, 'dir' => $dir];
    }
    if (count($c['map']) > DCS_MAP_MAX) throw new InvalidArgumentException('Höchstens ' . DCS_MAP_MAX . ' Zuordnungen.');
    return $c;
}

/** Stand für das Bot-Dashboard (Aufruf mit Konto). */
function dcs_info(array $u, string $guild): array {
    $l = dcs_link($guild); $gid = dcs_group_id();
    $info = vg_account()['group'] ?? [];
    return ['can' => dcs_can_setup($u), 'pause' => dcs_pause_reason(), 'write' => dcs_write_on(),
        'group' => $gid !== '' ? ['id' => $gid, 'name' => (string)($info['name'] ?? '')] : null,
        'roles' => dcs_can_setup($u) ? dcs_roles() : [],
        'link' => $l ? ['enabled' => $l['enabled'], 'conf' => $l['conf'], 'group' => (string)$l['group_id'], 'stale' => (string)$l['group_id'] !== $gid,
                        'dry_ok' => $l['dry_hash'] === dcs_conf_hash($l['conf'], (string)$l['group_id']) && (int)$l['dry_at'] > dcs_now() - DCS_DRY_TTL,
                        'updated_at' => (int)$l['updated_at']] : null];
}

/** Einstellungen speichern bzw. einschalten. $in = ['conf' => […], 'enabled' => bool, 'refresh_roles' => bool] */
function dcs_save(array $u, string $guild, array $in): array {
    if (!preg_match(DCS_SNOW_RX, $guild)) throw new InvalidArgumentException('Ungültiger Discord-Server.');
    if (!dcs_can_setup($u)) {
        log_record('discord', 'Discord × VRChat: Einrichten verweigert', ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id'], 'target' => 'Server ' . $guild, 'result' => 'abgelehnt', 'level' => 'warn']);
        throw new DcsError('Dafür brauchst du auf der GhostNode-Webseite das Recht „' . VG_PERM_MOD . '“ (VRChat-Gruppe moderieren).', 403);
    }
    $gid = dcs_group_id();
    if ($gid === '') throw new DcsError('Auf der Webseite ist keine VRChat-Gruppe eingestellt.', 409);
    if (($why = dcs_pause_reason()) !== null && !empty($in['enabled'])) throw new DcsError($why, 409);
    $roles = dcs_roles(!empty($in['refresh_roles']));
    if (!$roles) throw new DcsError('Die Rollen der VRChat-Gruppe sind noch nicht geladen (VRChat bremst oder Budget verbraucht) – bitte später nochmal.', 409);
    $old = dcs_link($guild);
    $conf = isset($in['conf']) && is_array($in['conf']) ? dcs_conf_validate($in['conf'], $roles) : ($old['conf'] ?? dcs_conf_default());
    $hash = dcs_conf_hash($conf, $gid);
    $enable = !empty($in['enabled']);
    if ($enable && (!$old || $old['dry_hash'] !== $hash || (int)$old['dry_at'] <= dcs_now() - DCS_DRY_TTL))
        throw new DcsError('Bitte zuerst einen Probelauf mit genau diesen Einstellungen machen (gilt 30 Minuten) – danach einschalten.', 409);
    $db = dcs_db(); $now = dcs_now();
    if ($old) $db->prepare('UPDATE dcs_guilds SET group_id = ?, enabled = ?, conf = ?, updated_by = ?, updated_at = ? WHERE guild_id = ?')
                 ->execute([$gid, $enable ? 1 : 0, json_encode($conf, JSON_UNESCAPED_UNICODE), (int)$u['id'], $now, $guild]);
    else $db->prepare('INSERT INTO dcs_guilds (guild_id, group_id, enabled, conf, linked_by, linked_at, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$guild, $gid, $enable ? 1 : 0, json_encode($conf, JSON_UNESCAPED_UNICODE), (int)$u['id'], $now, (int)$u['id'], $now]);
    if (!$enable) $db->prepare("UPDATE dcs_queue SET state = 'dropped', error = 'Abgleich ausgeschaltet', done_at = ? WHERE guild_id = ? AND state = 'open'")->execute([$now, $guild]);
    log_record('discord', 'Discord × VRChat: ' . ($enable ? 'eingeschaltet' : 'Einstellungen gespeichert (aus)'), ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id'],
        'target' => 'Server ' . $guild . ' ↔ ' . $gid, 'detail' => count($conf['map']) . ' Zuordnung(en)' . ($conf['member_role'] !== '' ? ', Gruppenmitglied-Rolle gesetzt' : '')]);
    return ['ok' => true, 'msg' => $enable ? 'Abgleich ist eingeschaltet.' : 'Gespeichert (Abgleich aus). Jetzt Probelauf, dann einschalten.'];
}
/** Abschalten geht immer – auch ohne Webseiten-Recht (der Bot hat „Server verwalten“ geprüft) */
function dcs_off(string $guild, string $who): array {
    $l = dcs_link($guild);
    if (!$l || !$l['enabled']) return ['ok' => true, 'msg' => 'Abgleich war schon aus.'];
    dcs_db()->prepare('UPDATE dcs_guilds SET enabled = 0, updated_at = ? WHERE guild_id = ?')->execute([dcs_now(), $guild]);
    dcs_db()->prepare("UPDATE dcs_queue SET state = 'dropped', error = 'Abgleich ausgeschaltet', done_at = ? WHERE guild_id = ? AND state = 'open'")->execute([dcs_now(), $guild]);
    log_record('discord', 'Discord × VRChat: ausgeschaltet', ['actor' => mb_substr($who, 0, 60) ?: 'Discord', 'target' => 'Server ' . $guild, 'detail' => 'über das Bot-Dashboard']);
    return ['ok' => true, 'msg' => 'Abgleich ist aus.'];
}

// ---------------------------------------------------------------- Stand für den Bot + Meldungen vom Bot

/** Bereit für diesen Server? → [link, ''] oder [null, Grund] */
function dcs_ready(string $guild, bool $needEnabled = true): array {
    if (($why = dcs_pause_reason()) !== null) return [null, $why];
    $l = dcs_link($guild);
    if (!$l) return [null, 'Dieser Discord-Server ist mit keiner VRChat-Gruppe verknüpft.'];
    if ($needEnabled && !$l['enabled']) return [null, 'Der Abgleich ist für diesen Server aus.'];
    if ((string)$l['group_id'] !== dcs_group_id()) return [null, 'Die VRChat-Gruppe der Webseite wurde geändert – bitte neu einrichten.'];
    return [$l, ''];
}
function dcs_member_rows(string $gid): array {
    $out = [];
    $st = dcs_db()->prepare('SELECT vrc_id, state, role_ids, checked FROM dcs_members WHERE group_id = ?'); $st->execute([$gid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[strtolower((string)$r['vrc_id'])] = ['state' => (string)$r['state'], 'roles' => array_values(array_filter((array)json_decode((string)$r['role_ids'], true), 'is_string')), 'checked' => (int)$r['checked']];
    return $out;
}
function dcs_granted_rows(string $gid): array {
    $out = [];
    $st = dcs_db()->prepare('SELECT vrc_id, role_id FROM dcs_granted WHERE group_id = ?'); $st->execute([$gid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[strtolower((string)$r['vrc_id'])][(string)$r['role_id']] = true;
    return $out;
}

/**
 * Stand für den Bot: nur Personen mit Discord + VRChat verknüpft und Abgleich nicht abgeschaltet. Keine VRChat-IDs, keine Namen –
 * nur Discord-ID, Mitglied ja/nein/unbekannt und die Gruppenrollen-IDs. $needEnabled = false für den Probelauf.
 */
function dcs_state(string $guild, bool $needEnabled = true): array {
    [$l, $why] = dcs_ready($guild, $needEnabled);
    if (!$l) return ['paused' => $why];
    $gid = (string)$l['group_id']; $rows = dcs_member_rows($gid);
    $mem = [];
    foreach (dcs_linked() as $p) {
        if (!$p['sync']) continue;
        $r = $rows[$p['vid']] ?? null;
        $known = $r && $r['state'] !== 'unknown' && $r['checked'] > dcs_now() - 6 * DCS_MEMBER_TTL;
        $mem[] = ['d' => $p['did'], 'in' => $known ? $r['state'] === 'member' : null, 'roles' => $known ? $r['roles'] : []];
    }
    return ['ok' => true, 'conf' => $l['conf'], 'write' => dcs_write_on(), 'members' => $mem];
}

/** Gewünschte VRChat-Änderungen (Discord → VRChat) aus den gemeldeten Discord-Rollen: [['vid','did','role','op'], …] */
function dcs_d2v_plan(array $l, array $held): array {
    $gid = (string)$l['group_id']; $rows = dcs_member_rows($gid); $granted = dcs_granted_rows($gid);
    $map = array_values(array_filter((array)$l['conf']['map'], fn($m) => in_array($m['dir'], ['d2v', 'both'], true)));
    if (!$map) return [];
    $out = [];
    foreach (dcs_linked() as $p) {
        if (!$p['sync'] || !array_key_exists($p['did'], $held)) continue;
        $r = $rows[$p['vid']] ?? null;
        if (!$r || $r['state'] !== 'member') continue;   // nur Gruppenmitglieder mit bekanntem Stand – nie einladen, nie kicken
        $has = array_map('strval', (array)$held[$p['did']]);
        foreach ($map as $m) {
            $role = dcs_role($m['vrc']);
            if (!$role || $role['mod'] || $role['adult']) continue;   // beim Ausführen wird erneut geprüft
            $inVrc = in_array($m['vrc'], $r['roles'], true);
            if (in_array($m['dc'], $has, true) && !$inVrc) $out[$p['vid'] . '|' . $m['vrc']] = ['vid' => $p['vid'], 'did' => $p['did'], 'role' => $m['vrc'], 'op' => 'add'];
            elseif (!in_array($m['dc'], $has, true) && $inVrc && !empty($granted[$p['vid']][$m['vrc']])) $out[$p['vid'] . '|' . $m['vrc']] = ['vid' => $p['vid'], 'did' => $p['did'], 'role' => $m['vrc'], 'op' => 'remove'];
        }
    }
    // dieselbe VRChat-Rolle aus zwei Zeilen: hinzufügen gewinnt (nie Rolle wegnehmen, die eine andere Zeile verlangt)
    return array_values($out);
}
function dcs_held_clean(array $held): array {
    $out = [];
    foreach (array_slice($held, 0, DCS_LINKED_MAX, true) as $did => $roles) {
        $did = (string)$did;
        if (!preg_match(DCS_SNOW_RX, $did) || !is_array($roles)) continue;
        $out[$did] = array_values(array_filter(array_map('strval', array_slice($roles, 0, 50)), fn($x) => preg_match(DCS_SNOW_RX, $x)));
    }
    return $out;
}
/** Probelauf (Aufruf mit Konto): was würde sich in VRChat ändern? Merkt sich die Prüfsumme der Einstellungen. */
function dcs_dry(array $u, string $guild, array $held): array {
    if (!dcs_can_setup($u)) throw new DcsError('Dafür brauchst du auf der GhostNode-Webseite das Recht „' . VG_PERM_MOD . '“.', 403);
    [$l, $why] = dcs_ready($guild, false);
    if (!$l) throw new DcsError($why, 409);
    $plan = dcs_write_on() ? dcs_d2v_plan($l, dcs_held_clean($held)) : [];
    dcs_db()->prepare('UPDATE dcs_guilds SET dry_hash = ?, dry_at = ? WHERE guild_id = ?')->execute([dcs_conf_hash($l['conf'], (string)$l['group_id']), dcs_now(), $guild]);
    log_event('discord', 'Discord × VRChat: Probelauf', ['actor' => (string)$u['username'], 'actor_id' => (int)$u['id'], 'target' => 'Server ' . $guild, 'detail' => count($plan) . ' VRChat-Änderung(en) geplant']);
    $names = []; foreach (dcs_roles() as $r) $names[$r['id']] = $r['name'];
    return ['ok' => true, 'write' => dcs_write_on(), 'vrchat' => array_map(fn($c) => ['d' => $c['did'], 'role' => $c['role'], 'role_name' => $names[$c['role']] ?? $c['role'], 'op' => $c['op']], array_slice($plan, 0, 200))];
}
/** Meldung des Bots (laufender Abgleich): Discord-Rollen der verknüpften Mitglieder → Aufträge für VRChat (Cron schreibt) */
function dcs_report(string $guild, array $held): array {
    [$l, $why] = dcs_ready($guild);
    if (!$l) return ['paused' => $why];
    if (!dcs_write_on()) return ['ok' => true, 'queued' => 0];
    $db = dcs_db(); $n = 0; $gid = (string)$l['group_id'];
    foreach (dcs_d2v_plan($l, dcs_held_clean($held)) as $c) {
        $st = $db->prepare("SELECT COUNT(*) FROM dcs_queue WHERE group_id = ? AND vrc_id = ? AND role_id = ? AND state = 'open'"); $st->execute([$gid, $c['vid'], $c['role']]);
        $have = (int)$st->fetchColumn(); $st->closeCursor();
        if ($have) continue;
        $db->prepare('INSERT INTO dcs_queue (guild_id, group_id, vrc_id, role_id, op, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$guild, $gid, $c['vid'], $c['role'], $c['op'], dcs_now()]);
        $n++;
    }
    return ['ok' => true, 'queued' => $n];
}

// ---------------------------------------------------------------- Cron (aus vg_task, nach dem Not-Aus-/Pausen-Check)

/** Mitgliedschaft der verknüpften Personen nachladen (älteste zuerst, höchstens DCS_RUN_READS je Lauf) */
function dcs_refresh_members(int $max = DCS_RUN_READS): int {
    $gid = dcs_group_id();
    if ($gid === '') return 0;
    $rows = dcs_member_rows($gid); $todo = [];
    foreach (dcs_linked() as $p) {
        if (!$p['sync']) continue;
        $c = (int)($rows[$p['vid']]['checked'] ?? 0);
        if ($c <= dcs_now() - DCS_MEMBER_TTL) $todo[$p['vid']] = $c;
    }
    asort($todo); $n = 0; $db = dcs_db();
    foreach (array_slice(array_keys($todo), 0, $max) as $vid) {
        $state = 'unknown'; $roles = [];
        try {
            $m = vg_api('GET', '/groups/' . rawurlencode($gid) . '/members/' . rawurlencode($vid), [], null, 'auto');
            if (($m['membershipStatus'] ?? '') === 'member') { $state = 'member'; $roles = array_values(array_filter(array_map('strval', (array)($m['roleIds'] ?? [])), fn($x) => preg_match(DCS_ROLE_RX, $x))); }
            elseif (isset($m['membershipStatus'])) $state = 'none';
        } catch (VgBackoff | VgExpired $e) { throw $e; }
        catch (VgError $e) { if ($e->getCode() === 404) $state = 'none'; else continue; }
        $db->prepare('DELETE FROM dcs_members WHERE group_id = ? AND vrc_id = ?')->execute([$gid, $vid]);
        $db->prepare('INSERT INTO dcs_members (group_id, vrc_id, state, role_ids, checked) VALUES (?, ?, ?, ?, ?)')->execute([$gid, $vid, $state, json_encode($roles), dcs_now()]);
        $n++;
    }
    return $n;
}

/** Warum ein Auftrag jetzt NICHT ausgeführt werden darf – null = ausführen */
function dcs_queue_block(array $q): ?string {
    [$l, $why] = dcs_ready((string)$q['guild_id']);
    if (!$l) return $why;
    if (!dcs_write_on()) return 'Discord → VRChat ist auf der Webseite nicht freigegeben.';
    if ((string)$q['group_id'] !== (string)$l['group_id']) return 'Gruppe geändert.';
    $uid = vg_site_user_for((string)$q['vrc_id']);
    $u = $uid ? user_load($uid) : null;
    if (!$u || empty($u['active']) || user_expired($u) || !preg_match(DCS_SNOW_RX, (string)$u['discord_id'])) return 'Konto nicht (mehr) verknüpft.';
    if (!dcs_prefs($uid)['sync']) return 'Abgleich vom Mitglied abgeschaltet.';
    $row = null; foreach ((array)$l['conf']['map'] as $m) if ($m['vrc'] === $q['role_id'] && in_array($m['dir'], ['d2v', 'both'], true)) $row = $m;
    if (!$row) return 'Zuordnung entfernt.';
    $r = dcs_role((string)$q['role_id']);
    if (!$r) return 'VRChat-Rolle nicht mehr vorhanden.';
    if ($r['mod'] || $r['adult']) return 'VRChat-Rolle hat inzwischen Moderationsrechte oder wirkt wie 18+ – nur von Hand.';
    $mem = dcs_member_rows((string)$q['group_id'])[strtolower((string)$q['vrc_id'])] ?? null;
    if (!$mem || $mem['state'] !== 'member') return 'Nicht (mehr) in der Gruppe.';
    if ($q['op'] === 'remove' && empty(dcs_granted_rows((string)$q['group_id'])[strtolower((string)$q['vrc_id'])][(string)$q['role_id']])) return 'Rolle wurde nicht vom Abgleich vergeben – bleibt.';
    return null;
}
/** Offene Aufträge ausführen (höchstens $max Schreibaufrufe). → Anzahl ausgeführt */
function dcs_run_queue(int $max): int {
    if ($max <= 0) return 0;
    $db = dcs_db(); $n = 0;
    $st = $db->prepare("SELECT * FROM dcs_queue WHERE state = 'open' ORDER BY id LIMIT 50"); $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $q) {
        if ($n >= $max) break;
        if (($why = dcs_queue_block($q)) !== null) { $db->prepare("UPDATE dcs_queue SET state = 'dropped', error = ?, done_at = ? WHERE id = ?")->execute([mb_substr($why, 0, 200), dcs_now(), (int)$q['id']]); continue; }
        $path = '/groups/' . rawurlencode((string)$q['group_id']) . '/members/' . rawurlencode((string)$q['vrc_id']) . '/roles/' . rawurlencode((string)$q['role_id']);
        try {
            $n++;
            vg_api($q['op'] === 'add' ? 'PUT' : 'DELETE', $path, [], null, 'auto');
        } catch (VgBackoff | VgExpired $e) { throw $e; }
        catch (VgError $e) {
            $t = (int)$q['tries'] + 1;
            $db->prepare('UPDATE dcs_queue SET tries = ?, error = ?, state = ? WHERE id = ?')->execute([$t, mb_substr($e->getMessage(), 0, 200), $t >= DCS_QUEUE_TRIES ? 'failed' : 'open', (int)$q['id']]);
            continue;
        }
        $vid = strtolower((string)$q['vrc_id']); $gid = (string)$q['group_id']; $rid = (string)$q['role_id'];
        if ($q['op'] === 'add') {
            $db->prepare('DELETE FROM dcs_granted WHERE group_id = ? AND vrc_id = ? AND role_id = ?')->execute([$gid, $vid, $rid]);
            $db->prepare('INSERT INTO dcs_granted (group_id, vrc_id, role_id, guild_id, at) VALUES (?, ?, ?, ?, ?)')->execute([$gid, $vid, $rid, (string)$q['guild_id'], dcs_now()]);
        } else $db->prepare('DELETE FROM dcs_granted WHERE group_id = ? AND vrc_id = ? AND role_id = ?')->execute([$gid, $vid, $rid]);
        // Zwischenstand sofort anpassen (nächste Abfrage bestätigt ihn)
        $mem = dcs_member_rows($gid)[$vid] ?? ['roles' => []];
        $roles = $q['op'] === 'add' ? array_values(array_unique(array_merge($mem['roles'], [$rid]))) : array_values(array_diff($mem['roles'], [$rid]));
        $db->prepare('UPDATE dcs_members SET role_ids = ? WHERE group_id = ? AND vrc_id = ?')->execute([json_encode($roles), $gid, $vid]);
        $db->prepare("UPDATE dcs_queue SET state = 'done', done_at = ?, error = '' WHERE id = ?")->execute([dcs_now(), (int)$q['id']]);
        $r = dcs_role($rid);
        log_record('discord', 'Discord × VRChat: VRChat-Rolle ' . ($q['op'] === 'add' ? 'vergeben' : 'entfernt'), ['actor' => 'Gruppen-Abgleich', 'target' => $vid,
            'detail' => '„' . ($r['name'] ?? $rid) . '“ · Server ' . $q['guild_id']], false);
    }
    if (random_int(1, 20) === 1) $db->prepare("DELETE FROM dcs_queue WHERE state <> 'open' AND done_at < ?")->execute([dcs_now() - 30 * 86400]);
    return $n;
}
/** Ein Lauf (aus vg_task, Sperre und Pausen-Prüfung dort). $writes = schon verbrauchte Schreibaufrufe dieses Laufs */
function dcs_run(int &$writes): string {
    if (($why = dcs_pause_reason()) !== null) return 'pausiert: ' . $why;
    $any = (int)dcs_db()->query('SELECT COUNT(*) FROM dcs_guilds WHERE enabled = 1')->fetchColumn();
    if (!$any) return 'kein Server verknüpft';
    dcs_roles();
    $read = dcs_refresh_members();
    $done = dcs_run_queue(max(0, VG_RUN_WRITES - $writes));
    $writes += $done;
    return $read . ' Mitglied(er) geprüft, ' . $done . ' VRChat-Änderung(en)';
}

/** Übersicht für die Zentrale */
function dcs_overview(): array {
    $db = dcs_db();
    $g = $db->query('SELECT guild_id, enabled, conf, updated_at FROM dcs_guilds ORDER BY updated_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    $q = $db->query("SELECT state, COUNT(*) AS n FROM dcs_queue GROUP BY state")->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['guilds' => array_map(fn($r) => ['guild' => (string)$r['guild_id'], 'enabled' => (int)$r['enabled'] === 1, 'map' => count((array)(json_decode((string)$r['conf'], true)['map'] ?? [])), 'updated' => (int)$r['updated_at']], $g),
            'queue' => array_map('intval', $q ?: [])];
}

// ---------------------------------------------------------------- Weitere Dienste für den Bot (Supporter, Online, Warnliste, Welt)

/** Verknüpfte Discord-Konten (Abgleich nicht abgeschaltet) mit Supporter-Kennzeichen – für die Supporter-Rolle im Bot */
function dcs_members_flags(): array {
    $out = [];
    $sup = function (int $uid): bool {
        try {
            require_once __DIR__ . '/kofirole.php';
            if (kr_active($uid)) return true;
            $r = kr_role();
            return $r && kr_has_role($uid, (int)$r['id']);
        } catch (Throwable $e) { return false; }
    };
    foreach (dcs_linked(false) as $p) if ($p['sync']) $out[] = ['d' => $p['did'], 'sup' => $sup($p['uid'])];
    return $out;
}
/** Welche dieser Discord-IDs sind gerade in VRChat? Nur mit Freigabe „dc_online“ – nur ja/nein (VRC-Nexus-App, höchstens 5 min alt) */
function dcs_online(array $ids): array {
    $ids = array_slice(array_values(array_unique(array_filter(array_map('strval', $ids), fn($x) => preg_match(DCS_SNOW_RX, $x)))), 0, 200);
    if (!$ids) return [];
    $want = array_flip($ids); $on = [];
    foreach (dcs_linked(false) as $p) if (isset($want[$p['did']]) && $p['online'] && me_online($p['uid'])) $on[] = $p['did'];
    return $on;
}
/** Sichtbare Einträge der Nexus-Warnliste zu verknüpften Discord-IDs (für den Mod-Kanal, z. B. beim Beitritt) – ohne Melder, ohne Beweise */
function dcs_warn_check(array $ids): array {
    $ids = array_slice(array_values(array_unique(array_filter(array_map('strval', $ids), fn($x) => preg_match(DCS_SNOW_RX, $x)))), 0, 50);
    if (!$ids) return [];
    try { require_once __DIR__ . '/nexuswarn.php'; $vis = []; foreach (nw_list() as $e) $vis[strtolower((string)$e['id'])] = $e; } catch (Throwable $e) { return []; }
    if (!$vis) return [];
    $want = array_flip($ids); $out = [];
    foreach (dcs_linked() as $p) {
        if (!isset($want[$p['did']]) || !isset($vis[$p['vid']])) continue;
        $e = $vis[$p['vid']];
        $out[] = ['d' => $p['did'], 'reason' => (string)(NW_REASONS[$e['reason']][1] ?? $e['reason']), 'icon' => (string)(NW_REASONS[$e['reason']][0] ?? '⚠'), 'count' => (int)$e['count'], 'last' => (int)$e['last']];
    }
    return $out;
}
/** /welt: Welt nach ID (oder Link) – aus dem Welten-Speicher der Webseite, sonst einmal über das für Discord freigegebene VRChat-Konto; Namen nur im Speicher suchen */
function dcs_world(string $q): array {
    require_once __DIR__ . '/vrchat.php';
    $q = trim(mb_substr($q, 0, 200));
    $hide = fn(array $w) => vg_is_nsfw((string)$w['name']);
    $row = fn(string $id, array $w) => ['id' => $id, 'name' => (string)$w['name'], 'author' => (string)$w['author'], 'capacity' => (int)$w['capacity'],
        'thumb' => preg_match('#^https://#', (string)$w['thumb']) ? (string)$w['thumb'] : '', 'url' => 'https://vrchat.com/home/world/' . rawurlencode($id)];
    if (preg_match('/(wrld_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i', $q, $m)) {
        $id = strtolower($m[1]);
        $w = vrc_worlds([$id])[$id] ?? null;
        if (!$w) {
            $nx = json_decode(setting('discord_nexus', ''), true);
            $acc = is_array($nx) && !empty($nx['uid']) ? vrc_account((int)$nx['uid']) : null;
            // höchstens DCS_WORLD_FETCH_HOUR neue Welten je Stunde über dieses Konto (Schutz vor Missbrauch von /welt mit zufälligen IDs)
            $hk = 'dcs_world_fetch:' . intdiv(dcs_now(), 3600); $used = (int)vg_kv($hk, '0');
            if ($acc && $used < DCS_WORLD_FETCH_HOUR) {
                if ($used === 0) vg_db()->prepare("DELETE FROM vrcg_kv WHERE k LIKE 'dcs_world_fetch:%' AND k <> ?")->execute([$hk]);
                vg_kv_set($hk, (string)($used + 1));
                try { vrc_fetch_worlds($acc, [$id], 1); } catch (Throwable $e) { /* VRChat nicht erreichbar – nur Speicher */ }
                $w = vrc_worlds([$id])[$id] ?? null;
            }
        }
        if (!$w || (string)$w['name'] === '(unbekannte Welt)') return ['items' => [], 'notice' => 'Welt nicht gefunden (oder VRChat gerade nicht erreichbar).'];
        if ($hide($w)) return ['items' => [], 'notice' => '🔞 ***'];
        return ['items' => [$row($id, $w)]];
    }
    if (mb_strlen($q) < 3) return ['items' => [], 'notice' => 'Bitte mindestens 3 Zeichen oder eine Welt-ID (wrld_…) bzw. einen vrchat.com-Link angeben.'];
    $st = vrc_db()->prepare('SELECT world_id, name, thumb, author, capacity FROM worlds WHERE LOWER(name) LIKE ? ORDER BY fetched DESC LIMIT 20');
    $st->execute(['%' . str_replace(['%', '_', '\\'], '', mb_strtolower($q)) . '%']);   // Platzhalter entfernen (ESCAPE verhält sich in SQLite und MySQL unterschiedlich)
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) { if ((string)$w['name'] === '(unbekannte Welt)' || $hide($w)) continue; $out[] = $row((string)$w['world_id'], $w); if (count($out) >= 5) break; }
    return ['items' => $out, 'notice' => $out ? '' : 'Keine bekannte Welt mit diesem Namen – mit Welt-ID oder Link klappt es sicher.'];
}
