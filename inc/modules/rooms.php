<?php
/**
 * 9.5 Chaträume für VRC Nexus – aus dem Community-Feed wird ein Chat-System mit Servern, Kategorien, Kanälen, Rollen und Rechten.
 *
 *  Aufbau: Server → Kategorien → Kanäle.
 *   - Server 0 = „GhostNode“ (eingebaut, öffentlich, jede Person mit Nexus-Konto ist Mitglied). Server > 0 = ein Community-Raum aus spaces.php
 *     (Mitglieder, Besitzer:in und Team-Rollen kommen von dort; GhostID mit verbundenem VRChat nötig).
 *   - Kanal-Arten: „text“ und „announce“ (Ankündigungen: schreiben nur mit ausdrücklicher Erlaubnis oder „Nachrichten verwalten“).
 *     🌐 öffentlich (TLS + Moderation auf der Webseite, NICHT Ende-zu-Ende) oder 🔒 verschlüsselt (nur in Community-Servern: die Webseite
 *     speichert NUR Chiffretext + Metadaten – Raum, Absender, Gerät, Zeit, Größe; Schlüssel nur auf den Geräten, siehe docs/chatrooms.md der App).
 *   - Der bisherige Feed ist Kanal „#allgemein“ im GhostNode-Server: room_id 0 = alle alten Beiträge (nichts umgeschrieben); alte Apps (≤ 9.5.1)
 *     sehen und posten dort weiter. Der 🔞-Feed bleibt getrennt und erscheint in keinem Kanal (Kanäle sind nie 18+).
 *  Rechte (Bits, unten): Rolle @everyone + zugewiesene Rollen + Team-Rang aus spaces.php (Moderation/Verwaltung) bzw. Community-Moderation (NXK1 „mod“)
 *   im GhostNode-Server; Besitzer:in hat immer alles. Danach Kanal-Ausnahmen: @everyone, dann alle Rollen (erst verbieten, dann erlauben), dann die Person.
 *   Personen/Rollen anfassen nur, wer in der Rangfolge echt darüber steht. ALLES prüft die Webseite – die App blendet nur aus.
 *   (Gedankliche Vorlage: die eigene Rechte-Prüfung für Discord-Kanäle im Bot, ghostnode-labs/node_discord server.js – eigene Umsetzung.)
 *  Automatische Moderation (automod.php) nur in 🌐-Kanälen und auf gemeldeten Klartext; entscheiden tut immer ein Mensch.
 *  Grenzen: Langsam-Modus je Kanal, 12 Nachrichten/min und 120/Std. je Konto (Moderation ausgenommen), 2000 Zeichen, 🔒 64 KB je Chiffretext,
 *   🔒 höchstens 100 Mitglieder je verschlüsseltem Kanal (Schlüssel gehen über 1:1-Sitzungen an jedes Gerät).
 *  Echtzeit: die Webseite meldet dem Live-Dienst (apps/nexus-live, POST /live/room) NUR Kanal + Art + ID; Inhalte holt die App selbst.
 * Eigene Umsetzung für GhostNode. Tabellen im Modul „vrchat“ (Migration 23).
 */
require_once __DIR__ . '/nexuscomm.php';
require_once __DIR__ . '/encreport.php';

// ---------- Rechte-Bits ----------
const RM_P = ['view' => 1, 'send' => 2, 'links' => 4, 'mention_all' => 8, 'manage_messages' => 16, 'pin' => 32, 'timeout' => 64, 'kick' => 128, 'ban' => 256,
    'manage_channels' => 512, 'manage_roles' => 1024, 'manage_server' => 2048, 'audit' => 4096, 'encrypted' => 8192, 'react' => 16384, 'admin' => 32768];
const RM_P_LABEL = ['view' => 'Kanal sehen', 'send' => 'Nachrichten senden', 'links' => 'Links und Bilder', 'mention_all' => '@alle und Rollen erwähnen', 'manage_messages' => 'Nachrichten verwalten',
    'pin' => 'Anheften', 'timeout' => 'Auszeit geben', 'kick' => 'Mitglieder entfernen', 'ban' => 'Mitglieder sperren', 'manage_channels' => 'Kanäle verwalten', 'manage_roles' => 'Rollen verwalten (unter der eigenen)',
    'manage_server' => 'Server verwalten', 'audit' => 'Protokoll sehen', 'encrypted' => 'verschlüsselte Kanäle nutzen', 'react' => 'Reagieren', 'admin' => 'Administrator (alle Rechte)'];
const RM_ALL = 65535;
const RM_EVERYONE = 1 | 2 | 4 | 8192 | 16384;   // sehen, senden, Links, 🔒, reagieren
const RM_MOD_SET = 16 | 32 | 64 | 128 | 256 | 4096;
const RM_ADMIN_SET = RM_MOD_SET | 512 | 1024 | 2048 | 8;
const RM_RANK_POS = [0 => -1, 1 => 0, 2 => 500, 3 => 900, 4 => PHP_INT_MAX];   // Team-Rang aus spaces.php → Position in der Rangfolge
const RM_GN_CATS = [['Community', 10], ['Info', 0]];
const RM_DEFAULT = [   // GhostNode-Server: [slug, Name, Thema, alter Feed?, Kategorie, Art]
    ['ankuendigungen', '#ankündigungen', 'Neuigkeiten von GhostNode und VRC Nexus', 0, 'Info', 'announce'],
    ['allgemein', '#allgemein', 'Alles rund um VRChat und VRC Nexus – der bisherige Feed', 1, 'Community', 'text'],
    ['hilfe', '#hilfe', 'Fragen zu VRC Nexus und VRChat – hier hilft die Community', 0, 'Community', 'text'],
    ['welten', '#welten', 'Welten-Tipps, Entdeckungen und eigene Welten', 0, 'Community', 'text'],
    ['events', '#events', 'Events, Treffen und Partys', 0, 'Community', 'text'],
    ['suche-gruppe', '#suche-gruppe', 'Leute zum Spielen, Erkunden oder für Events finden', 0, 'Community', 'text'],
];
const RM_RATE_MIN = 12, RM_RATE_HOUR = 120, RM_SLOW_MAX = 21600, RM_TIMEOUT_MAX = 28 * 24 * 60, RM_ONLINE_SECS = 300, RM_CHANNELS = 50, RM_ROLES = 50, RM_PINS = 50, RM_ENC_MAX = 65536, RM_ENC_MEMBERS = 100;
const RM_REPORT_CTX = 'nexus-room-v1';

function rm_db(): PDO { return nc_db(); }
function rm_bits(array $names): int { $b = 0; foreach ($names as $n) $b |= RM_P[$n] ?? 0; return $b; }
function rm_bitnames(int $b): array { return array_keys(array_filter(RM_P, fn($v) => ($b & $v) === $v)); }
function rm_clean_bits(int $b): int { return $b & RM_ALL; }

// ---------- Anlegen (idempotent) ----------
function rm_seed(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = rm_db();
    $have = array_flip($db->query('SELECT slug FROM comm_rooms')->fetchAll(PDO::FETCH_COLUMN));
    $cats = [];
    foreach ($db->query('SELECT id, name FROM comm_categories WHERE server_id = 0')->fetchAll(PDO::FETCH_ASSOC) as $c) $cats[$c['name']] = (int)$c['id'];
    foreach (RM_GN_CATS as [$cn, $pos]) if (!isset($cats[$cn])) { $db->prepare('INSERT INTO comm_categories (server_id, name, position, created) VALUES (0, ?, ?, ?)')->execute([$cn, $pos, time()]); $cats[$cn] = (int)$db->lastInsertId(); }
    foreach (RM_DEFAULT as $i => [$slug, $name, $topic, $legacy, $cat, $type]) {
        if (isset($have[$slug])) continue;
        $db->prepare("INSERT INTO comm_rooms (slug, name, topic, kind, space_id, category_id, ctype, enc, legacy, slow, pinned, sort, archived, by_id, created) VALUES (?, ?, ?, 'public', 0, ?, ?, 0, ?, 0, 0, ?, 0, '', ?)")
            ->execute([$slug, $name, $topic, $cats[$cat] ?? 0, $type, $legacy, $i * 10, time()]);
    }
    rm_everyone(0);
}
/** Rolle @everyone eines Servers (wird bei Bedarf angelegt) */
function rm_everyone(int $sid): array {
    $st = rm_db()->prepare('SELECT * FROM comm_roles WHERE server_id = ? AND everyone = 1 LIMIT 1'); $st->execute([$sid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if ($r) return $r;
    rm_db()->prepare("INSERT INTO comm_roles (server_id, name, color, position, perms, everyone, created) VALUES (?, '@everyone', '', 0, ?, 1, ?)")->execute([$sid, RM_EVERYONE, time()]);
    return rm_everyone($sid);
}
/** Community-Server bekommt beim ersten Öffnen eine Kategorie „Text“ und einen 🔒-Kanal #allgemein */
function rm_seed_space(int $sid): void {
    $db = rm_db();
    $n = $db->prepare('SELECT COUNT(*) FROM comm_rooms WHERE space_id = ?'); $n->execute([$sid]);
    $has = (int)$n->fetchColumn(); $n->closeCursor();
    if ($has) return;
    rm_everyone($sid);
    $db->prepare('INSERT INTO comm_categories (server_id, name, position, created) VALUES (?, ?, 0, ?)')->execute([$sid, 'Text', time()]);
    $cat = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO comm_rooms (slug, name, topic, kind, space_id, category_id, ctype, enc, legacy, slow, pinned, sort, archived, by_id, created) VALUES (?, '#allgemein', 'Ende-zu-Ende-verschlüsselt', 'space', ?, ?, 'text', 1, 0, 0, 0, 0, 0, '', ?)")
        ->execute(['s' . $sid . '-allgemein-' . bin2hex(random_bytes(2)), $sid, $cat, time()]);
}

// ---------- Kanäle ----------
function rm_row(?array $r): ?array {
    if (!$r) return null;
    foreach (['id', 'space_id', 'category_id', 'enc', 'legacy', 'slow', 'pinned', 'sort', 'archived', 'created'] as $k) $r[$k] = (int)$r[$k];
    $r['server'] = $r['space_id'];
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
    return rm_row($r ?: null);
}
/** Wert in comm_posts.room_id (der alte Feed = 0) */
function rm_pid(array $room): int { return $room['legacy'] ? 0 : (int)$room['id']; }
function rm_of_post(array $p): ?array { return (int)($p['room_id'] ?? 0) === 0 ? rm_legacy() : rm_room((int)$p['room_id']); }
/** room_id-Werte aller öffentlichen GhostNode-Kanäle (Profil, Folge ich, Gemerkt, Trends, globale Moderation) */
function rm_public_pids(): array {
    rm_seed();
    $ids = [0];
    foreach (rm_db()->query("SELECT id, legacy FROM comm_rooms WHERE space_id = 0 AND enc = 0 AND archived = 0")->fetchAll(PDO::FETCH_ASSOC) as $r) if (!(int)$r['legacy']) $ids[] = (int)$r['id'];
    return $ids;
}
function rm_in(array $ids): string { return implode(',', array_map('intval', $ids ?: [0])); }
function rm_is_public_post(array $p): bool { return in_array((int)($p['room_id'] ?? 0), rm_public_pids(), true); }
function rm_get(int $id): array { $r = $id > 0 ? rm_room($id) : null; if (!$r || $r['archived']) throw new NcError('Kanal nicht gefunden.'); return $r; }

// ---------- Server, Mitglieder, Rollen ----------
/** GhostID zur VRChat-ID (Rollen eines Community-Raums); 0 = nicht verknüpft */
function rm_site_uid(string $vrc): int {
    $vrc = nx_cid_norm($vrc);
    if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $vrc, $m)) return (int)$m[1];   // GhostCommunity-Kennung eines Kontos ohne VRChat
    try { require_once __DIR__ . '/vrchat.php'; $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE lower(vrc_id) = ? ORDER BY user_id LIMIT 1'); $st->execute([$vrc]); $u = (int)$st->fetchColumn(); $st->closeCursor(); return $u; }
    catch (Throwable $e) { return 0; }
}
/** $ghostid = true (nur Mitgliederliste): Konten ohne VRChat auf der Webseite erscheinen mit ihrer GhostCommunity-Kennung (verknüpfte App oder gn_<Konto>), damit die Moderation sie sieht und anfassen kann */
function rm_vrc_of_uid(int $uid, bool $ghostid = false): string {
    $v = '';
    try { require_once __DIR__ . '/vrchat.php'; $st = vrc_db()->prepare('SELECT vrc_id FROM accounts WHERE user_id = ?'); $st->execute([$uid]); $v = strtolower((string)$st->fetchColumn()); $st->closeCursor(); } catch (Throwable $e) { $v = ''; }
    if ($v === '' && $ghostid && function_exists('gid_ident')) { try { $v = (string)gid_ident($uid)[0]; } catch (Throwable $e) { $v = ''; } }
    return $v;
}
function rm_space(int $sid): ?array {
    if ($sid <= 0) return null;
    require_once __DIR__ . '/spaces.php';
    return cs_space_by_id($sid);
}
function rm_space_uids(int $sid): array {
    $s = rm_space($sid);
    if (!$s) return [];
    $st = cs_db()->prepare("SELECT user_id FROM cs_members WHERE space_id = ? AND status = 'active'"); $st->execute([$sid]);
    return array_values(array_unique(array_merge([(int)$s['owner_id']], array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)))));
}
function rm_server_name(int $sid): string { if ($sid === 0) return 'GhostNode'; $s = rm_space($sid); return $s ? (string)$s['name'] : '–'; }
/**
 * Alle Kennungen derselben Person (nc_person_ids, nexuscomm.php): die Kennung selbst, gn_<Konto> und jede VRChat-ID, die mit diesem Konto verbunden
 * ist oder war – genau ein Schritt, symmetrisch, Lesefehler → Fehler (fail closed). Sperren/Auszeiten und die Rangfolge gelten über alle.
 */
function rm_aliases(string $vrc): array { return nc_person_ids($vrc); }
/** Sanktion auf einem Server – über alle Kennungen der Person, das Strengere gewinnt */
function rm_sanction(int $sid, string $vrc): array {
    $al = rm_aliases($vrc) ?: [strtolower($vrc)];
    $st = rm_db()->prepare('SELECT * FROM comm_srv_sanctions WHERE server_id = ? AND vrc_id IN (' . implode(',', array_fill(0, count($al), '?')) . ')'); $st->execute(array_merge([$sid], $al));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $o = ['server_id' => $sid, 'vrc_id' => strtolower($vrc), 'mute_until' => 0, 'banned' => 0, 'note' => ''];
    foreach ($rows as $r) {
        $o['mute_until'] = max((int)$o['mute_until'], (int)$r['mute_until']);
        $o['banned'] = max((int)$o['banned'], (int)$r['banned']);
        if ($o['note'] === '' && (string)$r['note'] !== '') $o['note'] = (string)$r['note'];
    }
    return $o;
}
/** Mitgliedschaft: member, rank (1 Mitglied, 2 Moderation, 3 Verwaltung, 4 Besitzer:in), joined */
function rm_membership(array $who, int $sid): array {   // _gid (Konto aus der Sitzung bzw. Mitgliederliste) gilt vor der Suche über die VRChat-ID
    $vrc = strtolower((string)$who['vrc_id']);
    if ($sid === 0) return ['member' => true, 'rank' => nw_is_owner($vrc) ? 4 : (!empty($who['_mod']) ? 2 : 1), 'joined' => 0];
    $s = rm_space($sid);
    if (!$s || $s['status'] !== 'active') return ['member' => false, 'rank' => 0, 'joined' => 0];
    $uid = (int)($who['_gid'] ?? 0) ?: rm_site_uid($vrc);   // nur über die App verknüpfte VRChat-ID steht nicht in accounts
    $rank = cs_rank($s, $uid);
    $joined = (int)$s['created'];
    if ($rank && $rank < 4) { $m = cs_member($sid, $uid); $joined = (int)($m['joined'] ?? 0); }
    return ['member' => $rank >= 1, 'rank' => $rank, 'joined' => $joined];
}
function rm_roles(int $sid): array {
    rm_everyone($sid);
    $st = rm_db()->prepare('SELECT * FROM comm_roles WHERE server_id = ? ORDER BY position DESC, id'); $st->execute([$sid]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'color' => $r['color'], 'position' => (int)$r['position'], 'perms' => (int)$r['perms'], 'everyone' => (bool)$r['everyone']], $st->fetchAll(PDO::FETCH_ASSOC));
}
function rm_role(int $id): ?array { $st = rm_db()->prepare('SELECT * FROM comm_roles WHERE id = ?'); $st->execute([$id]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); return $r ?: null; }
function rm_user_role_ids(int $sid, string $vrc): array {
    $st = rm_db()->prepare('SELECT role_id FROM comm_role_members WHERE server_id = ? AND vrc_id = ?'); $st->execute([$sid, strtolower($vrc)]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
/** Server-Rechte + Position in der Rangfolge (ohne Kanal) */
function rm_base(array $who, int $sid): array {
    $m = rm_membership($who, $sid);
    $o = ['perms' => 0, 'top' => -1, 'rank' => $m['rank'], 'member' => $m['member'], 'joined' => $m['joined'], 'owner' => $m['rank'] >= 4, 'roles' => []];
    if (!$m['member']) return $o;
    $vrc = (string)$who['vrc_id'];
    if ((int)rm_sanction($sid, $vrc)['banned'] && !$o['owner']) { $o['member'] = false; $o['banned'] = true; return $o; }
    if ($o['owner']) { $o['perms'] = RM_ALL; $o['top'] = PHP_INT_MAX; $o['roles'] = rm_user_role_ids($sid, $vrc); return $o; }
    $perms = (int)rm_everyone($sid)['perms']; $top = 0;
    $mine = rm_user_role_ids($sid, $vrc);
    foreach (rm_roles($sid) as $r) if (in_array($r['id'], $mine, true)) { $perms |= $r['perms']; $top = max($top, $r['position']); }
    if ($m['rank'] >= 3) $perms |= RM_ADMIN_SET; elseif ($m['rank'] >= 2) $perms |= RM_MOD_SET;
    $top = max($top, RM_RANK_POS[$m['rank']] ?? 0);
    if ($perms & RM_P['admin']) $perms = RM_ALL;
    $o['perms'] = $perms; $o['top'] = $top; $o['roles'] = $mine;
    return $o;
}
/** Wirksame Rechte in einem Kanal (Ausnahmen: @everyone → Rollen (verbieten, dann erlauben) → Person; Ankündigung; 🔒; Auszeit) */
function rm_perms(array $who, array $room, ?array $base = null): int {
    $b = $base ?? rm_base($who, $room['server']);
    if (!$b['member'] || $room['archived']) return 0;
    if ($b['owner'] || ($b['perms'] & RM_P['admin'])) $p = RM_ALL;
    else {
        $p = $b['perms'];
        $ow = rm_db()->prepare('SELECT ttype, target, allow_bits, deny_bits FROM comm_overwrites WHERE room_id = ?'); $ow->execute([$room['id']]);
        $rows = $ow->fetchAll(PDO::FETCH_ASSOC);
        $ev = (string)rm_everyone($room['server'])['id'];
        $explicitSend = false;
        foreach ($rows as $o) if ($o['ttype'] === 'role' && $o['target'] === $ev) { $p &= ~(int)$o['deny_bits']; $p |= (int)$o['allow_bits']; if ((int)$o['allow_bits'] & RM_P['send']) $explicitSend = true; }
        $ad = 0; $aa = 0;
        foreach ($rows as $o) if ($o['ttype'] === 'role' && $o['target'] !== $ev && in_array((int)$o['target'], $b['roles'], true)) { $ad |= (int)$o['deny_bits']; $aa |= (int)$o['allow_bits']; }
        $p = ($p & ~$ad) | $aa; if ($aa & RM_P['send']) $explicitSend = true;
        foreach ($rows as $o) if ($o['ttype'] === 'member' && $o['target'] === strtolower((string)$who['vrc_id'])) { $p = ($p & ~(int)$o['deny_bits']) | (int)$o['allow_bits']; if ((int)$o['allow_bits'] & RM_P['send']) $explicitSend = true; }
        if ($room['ctype'] === 'announce' && !$explicitSend && !($p & RM_P['manage_messages'])) $p &= ~RM_P['send'];
        if ($room['enc'] && !($p & RM_P['encrypted'])) $p &= ~(RM_P['view'] | RM_P['send']);
    }
    if (!($p & RM_P['view'])) return 0;
    $sx = rm_sanction($room['server'], (string)$who['vrc_id']);
    $g = nc_sanction((string)$who['vrc_id']);
    if (!$b['owner'] && ((int)$sx['mute_until'] > time() || (int)$g['banned'] || (int)$g['mute_until'] > time())) $p &= ~(RM_P['send'] | RM_P['react']);
    return $p;
}
function rm_can(int $perms, string $name): bool { return ($perms & RM_P[$name]) === RM_P[$name]; }
/** Kompatibel für nexuscomm.php: read / write / mod (+ why) */
function rm_access(array $who, array $room): array {
    $p = rm_perms($who, $room);
    $o = ['read' => rm_can($p, 'view'), 'write' => rm_can($p, 'send'), 'mod' => rm_can($p, 'manage_messages'), 'perms' => $p, 'why' => ''];
    if (!$o['read']) {
        $b = rm_base($who, $room['server']);
        $o['why'] = $room['archived'] ? 'Dieser Kanal ist geschlossen.' : (!empty($b['banned']) ? 'Du bist auf diesem Server gesperrt.' : (!$b['member'] ? ($room['server'] && (!($s = rm_space($room['server'])) || $s['status'] !== 'active') ? 'Dieser Community-Raum ist gesperrt oder gelöscht.' : 'Nur für Mitglieder dieses Servers.') : 'Kein Zugriff auf diesen Kanal.'));
    } elseif (!$o['write']) {
        $sx = rm_sanction($room['server'], (string)$who['vrc_id']); $g = nc_sanction((string)$who['vrc_id']);
        $o['why'] = (int)$g['banned'] ? 'Du bist in der Community gesperrt.' : ((int)$g['mute_until'] > time() ? 'Du bist gerade stummgeschaltet.' : ((int)$sx['mute_until'] > time() ? 'Auszeit bis ' . date('d.m.Y H:i', (int)$sx['mute_until']) . '.' : ($room['ctype'] === 'announce' ? 'In Ankündigungs-Kanälen schreiben nur berechtigte Rollen.' : 'Du darfst hier nicht schreiben.')));
    }
    return $o;
}
function rm_need(array $who, array $room, string $what): array {
    $a = rm_access($who, $room);
    if (!$a[$what]) throw new NcError($a['why'] !== '' ? $a['why'] : ($what === 'mod' ? 'Nur für die Moderation dieses Kanals.' : 'Kein Zugriff auf diesen Kanal.'));
    return $a;
}
/** Server-Recht prüfen (für Verwaltung) → Basis */
function rm_need_srv(array $who, int $sid, string $perm): array {
    $b = rm_base($who, $sid);
    if (!$b['member'] || !rm_can($b['perms'], $perm)) throw new NcError('Dafür fehlt dir auf diesem Server das Recht „' . (RM_P_LABEL[$perm] ?? $perm) . '“.');
    return $b;
}
/** Ziel anfassen: nur wer in der Rangfolge echt darüber steht; die Besitzer:in, sich selbst und die Besitzerin der Webseite nie */
function rm_need_above(array $who, int $sid, string $target, array $base): void {
    $target = nx_cid_norm($target);
    if (!nx_cid_ok($target)) throw new NcError('Ungültige VRChat-User-ID.');
    if ($target === strtolower((string)$who['vrc_id'])) throw new NcError('Bei dir selbst geht das nicht.');
    if (nw_is_owner($target) && !$base['owner']) throw new NcError('Die Besitzerin kann nicht gesperrt werden.');
    // Rangfolge über alle Kennungen der Person (gn_<Konto> und VRChat-ID) – sonst ließe sich eine höhere Rolle über die andere Kennung anfassen
    $me = rm_aliases((string)$who['vrc_id']);
    foreach (rm_aliases($target) as $al) {
        if (in_array($al, $me, true)) throw new NcError('Bei dir selbst geht das nicht.');
        if (nw_is_owner($al) && !$base['owner']) throw new NcError('Die Besitzerin kann nicht gesperrt werden.');
        $t = rm_base(['vrc_id' => $al, '_mod' => false], $sid);
        if ($t['owner']) throw new NcError('Die Besitzer:in des Servers kann niemand anfassen.');
        if ($t['top'] >= $base['top']) throw new NcError('Das darfst du nur bei Personen mit niedrigerer Rolle.');
    }
}
function rm_audit(int $sid, string $actor, string $action, string $target = '', string $detail = ''): void {
    rm_db()->prepare('INSERT INTO comm_audit (server_id, actor, action, target, detail, at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$sid, $actor, mb_substr($action, 0, 120), $target, mb_substr($detail, 0, 300), time()]);
    if ($sid > 0 && ($s = rm_space($sid))) { try { cs_log($s, rm_site_uid($actor), 'Chat: ' . $action, $target !== '' ? rm_site_uid($target) : 0, mb_substr($detail, 0, 300)); } catch (Throwable $e) { /* egal */ } }
}

// ---------- Hooks für nexuscomm.php (🌐-Kanal = Beiträge in comm_posts) ----------
function rm_feed_scope(array $who, array $opt, string &$rating): array {
    $room = (int)($opt['room'] ?? 0);
    if ($room > 0) {
        $r = rm_get($room);
        if ($r['enc']) throw new NcError('Verschlüsselter Kanal – Nachrichten nur über die App.');
        rm_need($who, $r, 'read');
        $rating = 'sfw';   // nie 18+ in Kanälen
        if (empty($opt['quiet'])) rm_touch($r, (string)$who['vrc_id']);
        return [' AND p.room_id = ?', [rm_pid($r)]];
    }
    if (($opt['mode'] ?? '') !== '' || ($opt['author'] ?? '') !== '') return [' AND p.room_id IN (' . rm_in(rm_public_pids()) . ')', []];
    return [' AND p.room_id = 0', []];
}
/** Anwesenheit („online“) – höchstens einmal pro Minute schreiben; die App schickt im Privat-Modus „quiet“ */
function rm_touch(array $room, string $vrc): void {
    $db = rm_db(); $now = time(); $vrc = strtolower($vrc);
    $st = $db->prepare('SELECT at FROM comm_room_seen WHERE room_id = ? AND vrc_id = ?'); $st->execute([$room['id'], $vrc]);
    $at = $st->fetchColumn(); $st->closeCursor();
    if ($at !== false && $now - (int)$at < 60) return;
    if ($at === false) $db->prepare('INSERT INTO comm_room_seen (room_id, vrc_id, at) VALUES (?, ?, ?)')->execute([$room['id'], $vrc, $now]);
    else $db->prepare('UPDATE comm_room_seen SET at = ? WHERE room_id = ? AND vrc_id = ?')->execute([$now, $room['id'], $vrc]);
}
/** Vor dem Anlegen: Kanal, Rechte (senden, Links/Bilder), Langsam-Modus, Raten. Rückgabe: [Kanal, room_id-Wert] */
function rm_before_post(array $who, array $in, ?array $parent): array {
    $room = $parent ? rm_of_post($parent) : ((int)($in['room'] ?? 0) > 0 ? rm_get((int)$in['room']) : rm_legacy());
    if (!$room) throw new NcError('Kanal nicht gefunden.');
    if ($room['enc']) throw new NcError('Verschlüsselter Kanal – bitte VRC Nexus ab 9.5 verwenden.');
    $a = rm_need($who, $room, 'read');
    if (!$a['write']) throw new NcError($a['why'] ?: 'Du kannst hier gerade nicht schreiben.');
    $text = (string)($in['text'] ?? '');
    if (!rm_can($a['perms'], 'links') && (preg_match('#https?://|www\.#i', $text) || !empty($in['media']))) throw new NcError('Links und Bilder sind in diesem Kanal für dich nicht erlaubt.');
    if (!$a['mod']) rm_rate($who, $room);
    return [$room, rm_pid($room)];
}
function rm_rate(array $who, array $room, string $table = 'comm_posts'): void {
    $vrc = strtolower((string)$who['vrc_id']);
    if ($room['slow'] > 0) {
        $st = rm_db()->prepare('SELECT MAX(created) FROM ' . $table . ' WHERE author = ? AND room_id = ?'); $st->execute([$vrc, $table === 'comm_posts' ? rm_pid($room) : $room['id']]);
        $left = (int)$st->fetchColumn() + $room['slow'] - time(); $st->closeCursor();
        if ($left > 0) throw new NcError('Langsam-Modus: noch ' . $left . ' s bis zur nächsten Nachricht.');
    }
    if (nw_rate_over('room|' . $vrc, RM_RATE_MIN)) throw new NcError('Zu viele Nachrichten – kurz warten.');
    $n = rm_db()->prepare('SELECT (SELECT COUNT(*) FROM comm_posts WHERE author = ? AND created > ?) + (SELECT COUNT(*) FROM comm_room_enc WHERE author = ? AND created > ?)'); $n->execute([$vrc, time() - 3600, $vrc, time() - 3600]);
    $cnt = (int)$n->fetchColumn(); $n->closeCursor();
    if ($cnt >= RM_RATE_HOUR) throw new NcError('Zu viele Beiträge – kurz Pause.');
}
/** Erwähnungen (nur 🌐): @Name (Anzeigename ohne Leerzeichen), @Rolle und @alle/@everyone (beides nur mit „@alle und Rollen erwähnen“). Gespeichert als „ u:… r:… all “ */
function rm_mentions(array $who, array $room, string $text): string {
    if (!preg_match_all('/(?:^|[^\p{L}\p{N}_])@([\p{L}\p{N}_.\-]{2,32})/u', $text, $m)) return '';
    $tok = array_values(array_unique(array_map('mb_strtolower', $m[1])));
    $p = rm_perms($who, $room); $out = [];
    if (rm_can($p, 'mention_all')) {
        if (array_intersect($tok, ['alle', 'everyone', 'here'])) $out[] = 'all';
        foreach (rm_roles($room['server']) as $r) if (!$r['everyone'] && in_array(mb_strtolower(str_replace(' ', '', $r['name'])), $tok, true)) $out[] = 'r:' . $r['id'];
    }
    $tok = array_slice($tok, 0, 20);
    $q = rm_db()->prepare('SELECT vrc_id FROM nexus_accounts WHERE lower(display_name) IN (' . implode(',', array_fill(0, count($tok), '?')) . ') LIMIT 20');
    $q->execute($tok);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $v) if (rm_perms(['vrc_id' => $v, '_mod' => false], $room) & RM_P['view']) $out[] = 'u:' . strtolower($v);
    return $out ? ' ' . implode(' ', array_unique($out)) . ' ' : '';
}
function rm_scope(array $room): int { return $room['server']; }   // Bereich der Auto-Moderation: 0 = GhostNode, sonst Community-Raum
function rm_automod(array $who, array $room, string $text, bool $record = true): array {
    try { require_once __DIR__ . '/automod.php'; return am_evaluate(rm_scope($room), 'room_msg', rm_site_uid((string)$who['vrc_id']), $text, $record); }
    catch (Throwable $e) { error_log('rooms automod: ' . $e->getMessage()); return ['action' => 'none', 'reasons' => [], 'detail' => '']; }
}
function rm_automod_queue(array $who, array $room, int $id, array $verdict, string $text): void {
    if (($verdict['action'] ?? 'none') === 'none') return;
    try { am_enqueue(rm_scope($room), 'room_msg', $id, rm_site_uid((string)$who['vrc_id']), $verdict, $text); } catch (Throwable $e) { error_log('rooms automod: ' . $e->getMessage()); }
}
/** Zustand aus Admin → Auto-Moderation übernehmen – nie löschen */
function rm_msg_state(int $id, string $state): void {
    $map = ['visible' => 'visible', 'held' => 'pending', 'hidden' => 'hidden', 'rejected' => 'hidden'];
    $p = nc_post_row($id);
    if (!$p || $p['status'] === 'deleted' || !isset($map[$state])) return;
    require_once __DIR__ . '/gwfmod.php';
    if ($state === 'visible' && gwf_comm_held($id)) return;   // wegen einer 18+-Meldung ausgeblendet: nur die Entscheidung dort (oder 18+-Moderation) zeigt wieder
    if ($state !== 'visible') gwf_comm_unmark($id);
    rm_db()->prepare('UPDATE comm_posts SET status = ? WHERE id = ?')->execute([$map[$state], $id]);
    rm_live_post($p, $state === 'visible' ? 'new' : 'del');
}
function rm_can_mod_post(array $who, array $p): bool { $r = rm_of_post($p); return $r !== null && rm_access($who, $r)['mod']; }
/** Meldeschwelle → ausblenden bis zur Prüfung (nie löschen) */
function rm_after_report(array $p): void {
    $r = rm_of_post($p);
    if (!$r || $p['status'] !== 'visible') return;
    try {
        require_once __DIR__ . '/automod.php';
        $c = am_config(rm_scope($r));
        $st = rm_db()->prepare("SELECT COUNT(DISTINCT reporter) FROM comm_reports WHERE post_id = ? AND status = 'open'"); $st->execute([(int)$p['id']]);
        $n = (int)$st->fetchColumn(); $st->closeCursor();
        if ($c['enabled'] && $n >= max(1, (int)$c['reports_n'])) {
            rm_db()->prepare("UPDATE comm_posts SET status = 'hidden' WHERE id = ?")->execute([(int)$p['id']]);
            am_enqueue(rm_scope($r), 'room_msg', (int)$p['id'], rm_site_uid((string)$p['author']), ['action' => 'hide', 'reasons' => ['reports'], 'detail' => 'Meldeschwelle erreicht'], (string)$p['text']);
            rm_live_post($p, 'del');
        }
    } catch (Throwable $e) { error_log('rooms report: ' . $e->getMessage()); }
}

// ---------- Liste: Server → Kategorien → Kanäle ----------
/** $seen = {Kanal-ID: zuletzt gesehene ID} (merkt sich die App) → Ungelesen + Erwähnung je 🌐-Kanal; bei 🔒 nur Ungelesen (Erwähnungen prüft die App nach dem Entschlüsseln) */
function rm_list(array $who, array $seen = []): array { return nc_person_cached(fn() => rm_list_x($who, $seen)); }   // Rechte je Kanal: Kennungen nur einmal auflösen
function rm_list_x(array $who, array $seen = []): array {
    rm_seed();
    $db = rm_db(); $vrc = strtolower((string)$who['vrc_id']);
    $servers = [0];
    require_once __DIR__ . '/spaces.php';
    $uid = (int)($who['_gid'] ?? 0) ?: rm_site_uid($vrc);
    if ($uid > 0) {
        foreach (cs_list_mine($uid) as $s) if ($s['status'] === 'active' && $s['my_status'] === 'active') $servers[] = (int)$s['id'];
        $o = cs_db()->prepare("SELECT id FROM cs_spaces WHERE owner_id = ? AND status = 'active'"); $o->execute([$uid]); foreach ($o->fetchAll(PDO::FETCH_COLUMN) as $x) $servers[] = (int)$x;
    }
    $out = [];
    foreach (array_values(array_unique($servers)) as $sid) {
        $base = rm_base($who, $sid);
        if (!$base['member']) continue;
        if ($sid > 0) rm_seed_space($sid);
        $cats = $db->prepare('SELECT id, name, position FROM comm_categories WHERE server_id = ? ORDER BY position DESC, id'); $cats->execute([$sid]);
        $catRows = $cats->fetchAll(PDO::FETCH_ASSOC);
        $chs = $db->prepare('SELECT * FROM comm_rooms WHERE space_id = ? AND archived = 0 ORDER BY sort, id'); $chs->execute([$sid]);
        $channels = [];
        foreach (array_map('rm_row', $chs->fetchAll(PDO::FETCH_ASSOC)) as $r) {
            $p = rm_perms($who, $r, $base);
            if (!rm_can($p, 'view')) continue;
            $since = max(0, (int)($seen[(string)$r['id']] ?? 0));
            $unread = 0; $mention = false;
            if ($r['enc']) {
                $l = $db->prepare("SELECT MAX(id) FROM comm_room_enc WHERE room_id = ? AND status = 'visible' AND created >= ?"); $l->execute([$r['id'], $base['joined']]);
                $last = (int)$l->fetchColumn();
                if ($since > 0 && $last > $since) { $u = $db->prepare("SELECT COUNT(*) FROM (SELECT id FROM comm_room_enc WHERE room_id = ? AND status = 'visible' AND id > ? AND author <> ? LIMIT 100) x"); $u->execute([$r['id'], $since, $vrc]); $unread = (int)$u->fetchColumn(); }
            } else {
                $pid = rm_pid($r);
                $l = $db->prepare("SELECT MAX(id) FROM comm_posts WHERE room_id = ? AND rating = 'sfw' AND parent = 0 AND status = 'visible'"); $l->execute([$pid]);
                $last = (int)$l->fetchColumn();
                if ($since > 0 && $last > $since) {
                    $u = $db->prepare("SELECT COUNT(*) FROM (SELECT id FROM comm_posts WHERE room_id = ? AND rating = 'sfw' AND parent = 0 AND status = 'visible' AND id > ? AND author <> ? LIMIT 100) x"); $u->execute([$pid, $since, $vrc]);
                    $unread = (int)$u->fetchColumn();
                    $like = ['mentions LIKE ?', 'mentions LIKE ?']; $args = [$pid, $since, $vrc, '% u:' . $vrc . ' %', '% all %'];
                    foreach ($base['roles'] as $rid) { $like[] = 'mentions LIKE ?'; $args[] = '% r:' . $rid . ' %'; }
                    $m = $db->prepare("SELECT COUNT(*) FROM comm_posts WHERE room_id = ? AND rating = 'sfw' AND status = 'visible' AND id > ? AND author <> ? AND (" . implode(' OR ', $like) . ')'); $m->execute($args);
                    $mention = (int)$m->fetchColumn() > 0;
                }
            }
            $pc = $db->prepare('SELECT COUNT(*) FROM comm_pins WHERE room_id = ?'); $pc->execute([$r['id']]);
            $channels[] = ['id' => $r['id'], 'server' => $sid, 'slug' => $r['slug'], 'name' => $r['name'], 'topic' => $r['topic'], 'type' => $r['ctype'], 'enc' => (bool)$r['enc'], 'category' => $r['category_id'],
                'legacy' => (bool)$r['legacy'], 'slow' => $r['slow'], 'pins' => (int)$pc->fetchColumn(), 'last_id' => $last, 'unread' => $unread, 'mention' => $mention,
                'perms' => rm_bitnames($p), 'can_write' => rm_can($p, 'send'), 'mod' => rm_can($p, 'manage_messages'), 'position' => $r['sort']];
        }
        $s = $sid ? rm_space($sid) : null;
        $out[] = ['id' => $sid, 'name' => rm_server_name($sid), 'slug' => $s['slug'] ?? 'ghostnode', 'builtin' => $sid === 0, 'owner' => $base['owner'], 'perms' => rm_bitnames($base['perms']),
            'categories' => array_map(fn($c) => ['id' => (int)$c['id'], 'name' => $c['name'], 'position' => (int)$c['position']], $catRows), 'channels' => $channels];
    }
    return ['servers' => $out, 'rooms' => $out ? array_merge(...array_map(fn($s) => $s['channels'], $out)) : [], 'permissions' => RM_P_LABEL,
        'limits' => ['text' => NC_MAX_TEXT, 'per_min' => RM_RATE_MIN, 'per_hour' => RM_RATE_HOUR, 'enc_members' => RM_ENC_MEMBERS]];
}
/** Live-Dienst: welche Kanäle darf dieses Konto mitlesen? (nur Kennungen) */
function rm_live_rooms(array $who): array { return array_map(fn($r) => (int)$r['id'], rm_list($who)['rooms']); }

/** Mitgliederliste eines Kanals nach Rollen gruppiert, mit „online“ (in den letzten 5 Minuten in einem Kanal des Servers aktiv) */
function rm_members(array $who, int $roomId): array {
    $r = rm_get($roomId);
    rm_need($who, $r, 'read');
    $db = rm_db(); $sid = $r['server'];
    $on = $db->prepare('SELECT s.vrc_id, MAX(s.at) AS at FROM comm_room_seen s JOIN comm_rooms c ON c.id = s.room_id WHERE c.space_id = ? AND s.at > ? GROUP BY s.vrc_id'); $on->execute([$sid, time() - RM_ONLINE_SECS]);
    $online = array_column($on->fetchAll(PDO::FETCH_ASSOC), 'at', 'vrc_id');
    if ($sid === 0) $ids = array_map('strval', array_keys($online));   // GhostNode: alle sind Mitglied → nur wer gerade da ist
    else { $ids = []; foreach (rm_space_uids($sid) as $u) { $v = rm_vrc_of_uid($u, true); if ($v !== '') { $ids[] = $v; $gid[$v] = $u; } } $ids = array_values(array_unique($ids)); }
    $roles = rm_roles($sid);
    $names = []; $gid ??= [];
    if ($ids) { $q = $db->prepare('SELECT vrc_id, display_name FROM nexus_accounts WHERE vrc_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'); $q->execute($ids); $names = $q->fetchAll(PDO::FETCH_KEY_PAIR); }
    $groups = [];
    nc_person_cached(function () use ($ids, $gid, $r, $sid, $roles, $names, $online, $who, &$groups) {   // Kennungen je Person nur einmal je Liste auflösen (rm_perms → rm_sanction/nc_sanction je Mitglied)
    foreach (array_slice($ids, 0, 500) as $v) {
        $w = ['vrc_id' => $v, '_mod' => false] + (isset($gid[$v]) ? ['_gid' => $gid[$v]] : []);
        if (!(rm_perms($w, $r) & RM_P['view'])) continue;
        $mine = rm_user_role_ids($sid, $v); $top = null;
        foreach ($roles as $x) if (!$x['everyone'] && in_array($x['id'], $mine, true)) { $top = $x; break; }
        $b = rm_membership($w, $sid);
        $label = $b['rank'] >= 4 ? 'Besitzer:in' : ($top ? $top['name'] : ($b['rank'] === 3 ? 'Verwaltung' : ($b['rank'] === 2 ? 'Moderation' : 'Mitglieder')));
        $groups[$label] = $groups[$label] ?? ['name' => $label, 'color' => $top['color'] ?? '', 'pos' => $b['rank'] >= 4 ? PHP_INT_MAX : ($top['position'] ?? (RM_RANK_POS[$b['rank']] ?? 0)), 'members' => []];
        $groups[$label]['members'][] = ['vrc_id' => nx_cid_out($v), 'name' => (string)($names[$v] ?? ''), 'online' => isset($online[$v]), 'me' => $v === strtolower((string)$who['vrc_id']), 'roles' => $mine];
    }
    });
    $groups = array_values($groups);
    usort($groups, fn($a, $b) => $b['pos'] <=> $a['pos']);
    foreach ($groups as &$g) { usort($g['members'], fn($a, $b) => [$b['online'], $a['name']] <=> [$a['online'], $b['name']]); unset($g['pos']); }
    return ['room' => $r['id'], 'groups' => $groups];
}

// ---------- Moderation ----------
function rm_mod(array $who, int $roomId, string $do, array $in): array {
    $r = rm_get($roomId);
    $sid = $r['server']; $db = rm_db(); $note = nc_cut((string)($in['note'] ?? ''), 300);
    $base = rm_base($who, $sid); $p = rm_perms($who, $r, $base);
    $need = function (string $perm) use ($p) { if (!rm_can($p, $perm)) throw new NcError('Dafür fehlt dir das Recht „' . (RM_P_LABEL[$perm] ?? $perm) . '“.'); };
    $me = strtolower((string)$who['vrc_id']);
    $post = function () use ($in, $r, $who): array {   // 🔞 (nachträglich umgestuft) nur für wirksame 18+-Moderatoren, sonst wie „nicht da“
        $x = nc_post_row((int)($in['id'] ?? 0));
        if (!$x || (int)$x['room_id'] !== rm_pid($r) || (nc_post_is18($x) && !nc_mod18($who))) throw new NcError('Nachricht nicht in diesem Kanal.');
        return $x;
    };
    $tvia = '';
    $target = function () use ($in, $r, $who, $sid, $base, &$tvia, &$note): string {
        $t = trim((string)($in['vrc_id'] ?? ''));
        if ($t !== '') { [$t, $tvia] = nc_resolve_target($t); if ($tvia !== '') $note = nc_cut($tvia . ($note !== '' ? ' · ' . $note : ''), 300); }   // Kennung oder @Benutzername
        $t = nx_cid_norm($t);
        if ($t === '' && !empty($in['id'])) { $x = $r['enc'] ? rm_enc_row((int)$in['id']) : nc_post_row((int)$in['id']); if ($x && $r['enc'] && $x['room_id'] !== $r['id']) $x = null; if ($x && !$r['enc'] && nc_post_is18($x) && !nc_mod18($who)) $x = null; $t = $x ? strtolower((string)$x['author']) : ''; }
        rm_need_above($who, $sid, $t, $base);
        return $t;
    };
    switch ($do) {
        case 'queue':
            $need('manage_messages');
            $held = []; $rep = []; $hidden = 0;
            if (!$r['enc']) {
                $pid = rm_pid($r);
                $pend = $db->prepare("SELECT * FROM comm_posts WHERE room_id = ? AND status IN ('pending', 'hidden') ORDER BY id DESC LIMIT 100"); $pend->execute([$pid]); $ok18 = fn(array $x) => nc_mod18($who) || !nc_post_is18($x); $held = nc_decorate(array_values(array_filter($pend->fetchAll(PDO::FETCH_ASSOC), $ok18)), $who);
                require_once __DIR__ . '/gcqueer.php'; gq_schema();
                $rq = $db->prepare("SELECT r.id, r.post_id, r.reason, r.created, r.prio, p.author, p.text, p.rating, p.media FROM comm_reports r JOIN comm_posts p ON p.id = r.post_id WHERE p.room_id = ? AND r.status = 'open' ORDER BY r.prio DESC, r.id LIMIT 100"); $rq->execute([$pid]);
                require_once __DIR__ . '/gwfmod.php';
                $rep = array_map(fn($x) => array_diff_key(gwf_comm_retained((int)$x['post_id']) ? ['text' => ''] + $x : $x, ['rating' => 1, 'media' => 1]), array_values(array_filter($rq->fetchAll(PDO::FETCH_ASSOC), $ok18)));
            } else [$rep, $hidden] = rm_enc_reports_open($who, $r['id'], !empty($in['unverified']));
            $san = $db->prepare('SELECT s.vrc_id, s.mute_until, s.banned, s.note, a.display_name AS name FROM comm_srv_sanctions s LEFT JOIN nexus_accounts a ON a.vrc_id = s.vrc_id WHERE s.server_id = ? AND (s.banned = 1 OR s.mute_until > ?)'); $san->execute([$sid, time()]);
            return ['held' => $held, 'reports' => !$r['enc'] ? nc_reports_foreign($who, $rep) : $rep, 'sanctions' => $san->fetchAll(PDO::FETCH_ASSOC), 'encrypted' => (bool)$r['enc'], 'hidden' => $hidden];
        case 'delete':
            $need('manage_messages');
            if ($r['enc']) { rm_enc_delete($who, $roomId, (int)($in['id'] ?? 0)); return ['ok' => true, 'msg' => 'Gelöscht.']; }
            $x = $post(); $mine = nc_own_reported($who, $x);   // wie nc_mod: nichts über sich selbst erledigen
            $pics = array_fill_keys(nc_media_ids((string)$x['media']), (int)$x['id']); $open = nc_report_open((int)$x['id']);
            require_once __DIR__ . '/gwfmod.php'; $own = gwf_comm_own($who, (int)$x['id']);
            $author = gwf_comm_is_author($who, $x);
            $keep = gwf_comm_before_delete((int)$x['id'], $own || $author, $author);
            $db->prepare("UPDATE comm_posts SET status = 'deleted'" . ($keep ? '' : ", text = '', media = '[]'") . ', rating = ? WHERE id = ?')->execute([nc_post_is18($x) ? 'nsfw' : 'sfw', (int)$x['id']]);   // wie nc_delete
            nc_media_drop(array_keys($pics), $open ? $pics : []);
            gwf_comm_decided((int)$x['id'], 'delete', nc_mod18($who), $who);
            if (!$mine) $db->prepare("UPDATE comm_reports SET status = 'done', resolver = ?, result = 'delete' WHERE post_id = ? AND status = 'open'")->execute([$me, (int)$x['id']]);
            try { require_once __DIR__ . '/automod.php'; am_resolved('room_msg', (int)$x['id'], false, 'app'); } catch (Throwable $e) { /* egal */ }
            rm_audit($sid, $me, 'Nachricht gelöscht in ' . $r['name'], (string)$x['author'], '#' . $x['id'] . ($note ? ' – ' . $note : ''));
            rm_live_post($x, 'del');
            break;
        case 'approve': case 'hide':
            $need('manage_messages');
            $x = $post();
            if ($x['status'] === 'deleted') throw new NcError('Schon gelöscht.');
            $mine = nc_own_reported($who, $x);
            if ($mine && $do === 'approve') throw new NcError(GWF_OWN_TEXT);   // eigenen gemeldeten Beitrag zeigt nur jemand anderes wieder
            require_once __DIR__ . '/gwfmod.php'; gwf_comm_guard($who, (int)$x['id']);
            if ($do === 'approve' && gwf_comm_unhide_blocked($who, (int)$x['id'])) throw new NcError(NC_HELD_TEXT);
            $db->prepare('UPDATE comm_posts SET status = ?, mod_note = ? WHERE id = ?')->execute([$do === 'approve' ? 'visible' : 'hidden', $note, (int)$x['id']]);
            gwf_comm_decided((int)$x['id'], $do, nc_mod18($who), $who);   // beide Stellen gleich halten (wie nc_mod)
            if ($do === 'approve') foreach (json_decode($x['media'] ?: '[]', true) ?: [] as $m) $db->prepare("UPDATE comm_media SET status = 'ok' WHERE id = ? AND rating = 'sfw' AND status <> 'rejected'")->execute([$m]);
            if (!$mine) $db->prepare("UPDATE comm_reports SET status = 'done', resolver = ?, result = ? WHERE post_id = ? AND status = 'open'")->execute([$me, $do, (int)$x['id']]);
            try { require_once __DIR__ . '/automod.php'; am_resolved('room_msg', (int)$x['id'], $do === 'approve', 'app'); } catch (Throwable $e) { /* egal */ }
            rm_audit($sid, $me, ($do === 'approve' ? 'freigegeben' : 'ausgeblendet') . ' in ' . $r['name'], (string)$x['author'], '#' . $x['id'] . ($note ? ' – ' . $note : ''));
            rm_live_post($x, $do === 'approve' ? 'new' : 'del');
            break;
        case 'report_done':
            $need('manage_messages');
            rm_enc_report_done($who, $r['id'], (int)($in['report'] ?? 0));
            rm_audit($sid, $me, 'Meldung erledigt', '', '#' . (int)($in['report'] ?? 0));
            break;
        case 'timeout': case 'ban': case 'unban': case 'kick':
            $need($do === 'unban' ? 'ban' : $do);
            $t = $target();
            $s = rm_sanction($sid, $t);
            $mins = max(1, min(RM_TIMEOUT_MAX, (int)($in['minutes'] ?? 10)));
            if ($do === 'kick') {
                if ($sid === 0) throw new NcError('Im GhostNode-Server kann niemand entfernt werden – dafür gibt es Auszeit oder Sperre.');
                $kal = rm_aliases($t) ?: [$t];   // Rollen unter jeder Kennung der Person (VRChat-ID, gn_<Konto>) entfernen, nicht nur unter der eingegebenen
                // Konto zur Kennung: auch wenn die VRChat-ID nur über die App verknüpft ist (steht nicht in accounts) – aber nur, wenn das Konto sie heute benutzt
                $uids = [rm_site_uid($t) => true];
                foreach ($kal as $x) if (nx_gn_ok($x) && rm_vrc_of_uid($u = (int)substr($x, 3), true) === $t) $uids[$u] = true;
                foreach (array_keys($uids) as $u) cs_db()->prepare('DELETE FROM cs_members WHERE space_id = ? AND user_id = ?')->execute([$sid, $u]);
                $db->prepare('DELETE FROM comm_role_members WHERE server_id = ? AND vrc_id IN (' . implode(',', array_fill(0, count($kal), '?')) . ')')->execute(array_merge([$sid], $kal));
                rm_audit($sid, $me, 'Mitglied entfernt', $t, $note);
                require_once __DIR__ . '/toybox.php'; rm_live_server($sid, tb_hash($t));
                break;
            }
            $until = $do === 'timeout' ? time() + $mins * 60 : ($do === 'unban' ? 0 : (int)$s['mute_until']);
            $ban = $do === 'ban' ? 1 : ($do === 'unban' ? 0 : (int)$s['banned']);
            // eine Zeile je Person (an der Ziel-Kennung): Einträge unter den anderen Kennungen fallen in diese zusammen. Wirkung auf die anderen
            // Kennungen kommt beim Lesen (rm_sanction über nc_person_ids, symmetrisch) – auch nach dem Trennen von VRChat (Verbindungs-Geschichte).
            // Keine Kopien an weitere Kennungen: die Lese-Seite deckt alle Kennungen desselben GhostID-Kontos ab, nie darüber hinaus.
            $al = rm_aliases($t) ?: [$t];
            $db->prepare('DELETE FROM comm_srv_sanctions WHERE server_id = ? AND vrc_id IN (' . implode(',', array_fill(0, count($al), '?')) . ')')->execute(array_merge([$sid], $al));
            if ($until > time() || $ban) $db->prepare('INSERT INTO comm_srv_sanctions (server_id, vrc_id, mute_until, banned, note, by_id, at) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$sid, $t, $until, $ban, $note, $me, time()]);
            rm_audit($sid, $me, ['timeout' => 'Auszeit ' . $mins . ' min', 'ban' => 'gesperrt', 'unban' => 'Sperre/Auszeit aufgehoben'][$do], $t, $note);
            if ($do === 'ban') { require_once __DIR__ . '/toybox.php'; rm_live_server($sid, tb_hash($t)); }
            break;
        case 'pin': case 'unpin':
            $need('pin');
            $ref = (string)(int)($in['id'] ?? 0);
            if ($r['enc']) { $e = rm_enc_row((int)$ref); if (!$e || $e['room_id'] !== $r['id'] || $e['status'] !== 'visible') throw new NcError('Nachricht nicht in diesem Kanal.'); $ref = 'e' . $ref; }
            else { $x = $post(); if ($x['status'] !== 'visible' || (int)$x['parent']) throw new NcError('Nur sichtbare Nachrichten (keine Antworten) lassen sich anheften.'); }
            if ($do === 'pin') {
                $c = $db->prepare('SELECT COUNT(*) FROM comm_pins WHERE room_id = ?'); $c->execute([$r['id']]);
                if ((int)$c->fetchColumn() >= RM_PINS) throw new NcError('Höchstens ' . RM_PINS . ' angeheftete Nachrichten je Kanal.');
                $db->prepare('INSERT OR IGNORE INTO comm_pins (room_id, ref, by_id, at) VALUES (?, ?, ?, ?)')->execute([$r['id'], $ref, $me, time()]);
            } else $db->prepare('DELETE FROM comm_pins WHERE room_id = ? AND ref = ?')->execute([$r['id'], $ref]);
            rm_audit($sid, $me, ($do === 'pin' ? 'angeheftet' : 'nicht mehr angeheftet') . ' in ' . $r['name'], '', $ref);
            rm_live($r, 'pin', (int)ltrim($ref, 'e'));
            break;
        case 'slow':   // Moderations-Werkzeug: „Nachrichten verwalten“ reicht
            $need('manage_messages');
            $secs = max(0, min(RM_SLOW_MAX, (int)($in['secs'] ?? 0)));
            $db->prepare('UPDATE comm_rooms SET slow = ? WHERE id = ?')->execute([$secs, $r['id']]);
            rm_audit($sid, $me, 'Langsam-Modus ' . $r['name'] . ': ' . ($secs ? $secs . ' s' : 'aus'));
            rm_live($r, 'room', 0);
            break;
        default: throw new NcError('Unbekannte Aktion.');
    }
    return ['ok' => true, 'msg' => 'Erledigt.'];
}
/** angeheftete Nachrichten eines Kanals (🌐: Beiträge, 🔒: Chiffretext zum Entschlüsseln in der App) */
function rm_pins(array $who, int $roomId): array {
    $r = rm_get($roomId); rm_need($who, $r, 'read');
    $st = rm_db()->prepare('SELECT ref FROM comm_pins WHERE room_id = ? ORDER BY at DESC'); $st->execute([$r['id']]);
    $refs = $st->fetchAll(PDO::FETCH_COLUMN);
    if ($r['enc']) { $b = rm_base($who, $r['server']); return ['encrypted' => true, 'items' => array_values(array_filter(array_map(fn($x) => rm_enc_out(rm_enc_row((int)ltrim($x, 'e'))), $refs), fn($m) => $m && $m['created'] >= $b['joined']))]; }
    $rows = array_values(array_filter(array_map(fn($x) => nc_post_row((int)$x), $refs), fn($p) => $p && $p['status'] === 'visible' && !nc_post_is18($p)));   // Chaträume sind nie 18+ (nachträglich umgestufte fehlen)
    return ['encrypted' => false, 'items' => nc_decorate($rows, $who)];
}
function rm_audit_list(array $who, int $sid, int $before = 0): array {
    rm_need_srv($who, $sid, 'audit');
    $st = rm_db()->prepare('SELECT a.*, x.display_name AS actor_name, y.display_name AS target_name FROM comm_audit a LEFT JOIN nexus_accounts x ON x.vrc_id = a.actor LEFT JOIN nexus_accounts y ON y.vrc_id = a.target WHERE a.server_id = ?' . ($before > 0 ? ' AND a.id < ' . (int)$before : '') . ' ORDER BY a.id DESC LIMIT 100');
    $st->execute([$sid]);
    $rows = nc_log_foreign($who, $st->fetchAll(PDO::FETCH_ASSOC));   // ohne Zeilen zu eigenen gemeldeten Beiträgen
    if ($sid === 0 && !nc_mod18($who)) $rows = array_values(array_filter($rows, function (array $a): bool {   // Zeilen zu 18+-Beiträgen nur für 18+-Moderatoren
        if (!preg_match('/^(Nachricht gelöscht|freigegeben|ausgeblendet) in /u', (string)$a['action']) || !preg_match('/^#(\d+)/', (string)$a['detail'], $m)) return true;
        $p = nc_post_row((int)$m[1]); return $p !== null && !nc_post_is18($p);
    }));
    return ['items' => array_map(fn($a) => ['id' => (int)$a['id'], 'actor' => $a['actor'], 'actor_name' => (string)$a['actor_name'], 'action' => $a['action'], 'target' => $a['target'], 'target_name' => (string)$a['target_name'], 'detail' => nx_text_out((string)$a['detail']), 'at' => (int)$a['at']], $rows)];
}

// ---------- Verwaltung: Kategorien, Kanäle, Rollen, Ausnahmen, Einladungen ----------
function rm_category_save(array $who, int $sid, array $in): array {
    rm_need_srv($who, $sid, 'manage_channels');
    $name = nc_cut(str_replace("\n", ' ', (string)($in['name'] ?? '')), 40); $id = (int)($in['id'] ?? 0); $pos = max(-1000, min(1000, (int)($in['position'] ?? 0)));
    if (mb_strlen($name) < 2) throw new NcError('Bitte einen Namen mit mindestens 2 Zeichen.');
    $db = rm_db();
    if ($id) { $c = $db->prepare('UPDATE comm_categories SET name = ?, position = ? WHERE id = ? AND server_id = ?'); $c->execute([$name, $pos, $id, $sid]); if (!$c->rowCount()) throw new NcError('Kategorie nicht gefunden.'); }
    else { $n = $db->prepare('SELECT COUNT(*) FROM comm_categories WHERE server_id = ?'); $n->execute([$sid]); if ((int)$n->fetchColumn() >= 20) throw new NcError('Höchstens 20 Kategorien.'); $db->prepare('INSERT INTO comm_categories (server_id, name, position, created) VALUES (?, ?, ?, ?)')->execute([$sid, $name, $pos, time()]); $id = (int)$db->lastInsertId(); }
    rm_audit($sid, strtolower((string)$who['vrc_id']), 'Kategorie gespeichert', '', $name);
    return ['ok' => true, 'id' => $id, 'msg' => 'Gespeichert.'];
}
function rm_category_delete(array $who, int $sid, int $id): array {
    rm_need_srv($who, $sid, 'manage_channels');
    $db = rm_db();
    $db->prepare('UPDATE comm_rooms SET category_id = 0 WHERE category_id = ? AND space_id = ?')->execute([$id, $sid]);
    $db->prepare('DELETE FROM comm_categories WHERE id = ? AND server_id = ?')->execute([$id, $sid]);
    rm_audit($sid, strtolower((string)$who['vrc_id']), 'Kategorie gelöscht', '', '#' . $id);
    return ['ok' => true, 'msg' => 'Kategorie gelöscht – ihre Kanäle bleiben.'];
}
/** Kanal anlegen/ändern. 🔒 nur in Community-Servern (öffentlich + Ende-zu-Ende wäre sinnlos); 🌐/🔒 lässt sich nachträglich nicht ändern */
function rm_channel_save(array $who, int $sid, array $in): array {
    rm_need_srv($who, $sid, 'manage_channels');
    $db = rm_db(); $id = (int)($in['id'] ?? 0);
    $name = trim((string)preg_replace('/[^\p{L}\p{N}_\- ]/u', '', ltrim(nc_cut(str_replace("\n", ' ', (string)($in['name'] ?? '')), 40), '#')));
    $topic = nc_cut(str_replace("\n", ' ', (string)($in['topic'] ?? '')), 200);
    $type = ($in['type'] ?? 'text') === 'announce' ? 'announce' : 'text';
    $cat = (int)($in['category'] ?? 0);
    if ($cat) { $c = $db->prepare('SELECT COUNT(*) FROM comm_categories WHERE id = ? AND server_id = ?'); $c->execute([$cat, $sid]); if (!(int)$c->fetchColumn()) throw new NcError('Kategorie nicht gefunden.'); }
    if (mb_strlen($name) < 2) throw new NcError('Bitte einen Namen mit mindestens 2 Zeichen.');
    $slow = max(0, min(RM_SLOW_MAX, (int)($in['slow'] ?? 0)));
    $me = strtolower((string)$who['vrc_id']);
    if ($id) {
        $r = rm_get($id);
        if ($r['server'] !== $sid) throw new NcError('Kanal nicht auf diesem Server.');
        $db->prepare('UPDATE comm_rooms SET name = ?, topic = ?, ctype = ?, category_id = ?, slow = ?, sort = ? WHERE id = ?')->execute(['#' . $name, $topic, $type, $cat, $slow, (int)($in['position'] ?? $r['sort']), $id]);
        rm_audit($sid, $me, 'Kanal geändert', '', '#' . $name);
        rm_live($r, 'room', 0);
        return ['ok' => true, 'id' => $id, 'msg' => 'Gespeichert.'];
    }
    $enc = !empty($in['enc']) ? 1 : 0;
    if ($sid === 0 && $enc) throw new NcError('Im öffentlichen GhostNode-Server gibt es keine verschlüsselten Kanäle (jede Person kann beitreten – Ende-zu-Ende wäre dort sinnlos).');
    $n = $db->prepare('SELECT COUNT(*) FROM comm_rooms WHERE space_id = ? AND archived = 0'); $n->execute([$sid]);
    if ((int)$n->fetchColumn() >= RM_CHANNELS) throw new NcError('Höchstens ' . RM_CHANNELS . ' Kanäle je Server.');
    $ascii = strtolower((string)(@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: 'kanal'));
    $slug = 's' . $sid . '-' . (substr(trim((string)preg_replace('/[^a-z0-9]+/', '-', $ascii), '-'), 0, 24) ?: 'kanal') . '-' . bin2hex(random_bytes(3));
    $db->prepare('INSERT INTO comm_rooms (slug, name, topic, kind, space_id, category_id, ctype, enc, legacy, slow, pinned, sort, archived, by_id, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 0, ?, 0, ?, ?)')
        ->execute([$slug, '#' . $name, $topic, $sid ? 'space' : 'public', $sid, $cat, $type, $enc, $slow, (int)($in['position'] ?? 100), $me, time()]);
    $id = (int)$db->lastInsertId();
    rm_audit($sid, $me, 'Kanal angelegt', '', ($enc ? '🔒 ' : '🌐 ') . '#' . $name);
    return ['ok' => true, 'id' => $id, 'msg' => 'Kanal angelegt.'];
}
function rm_channel_delete(array $who, int $roomId): array {
    $r = rm_get($roomId);
    rm_need_srv($who, $r['server'], 'manage_channels');
    if ($r['legacy']) throw new NcError('#allgemein (der bisherige Feed) bleibt immer.');
    rm_db()->prepare('UPDATE comm_rooms SET archived = 1 WHERE id = ?')->execute([$r['id']]);   // Nachrichten bleiben (kein Datenverlust), Kanal ist zu
    rm_audit($r['server'], strtolower((string)$who['vrc_id']), 'Kanal geschlossen', '', $r['name']);
    rm_live($r, 'room', 0);
    return ['ok' => true, 'msg' => 'Kanal geschlossen.'];
}
function rm_color(string $c): string { return preg_match('/^#[0-9a-f]{6}$/i', $c) ? strtolower($c) : ''; }
function rm_role_save(array $who, int $sid, array $in): array {
    $b = rm_need_srv($who, $sid, 'manage_roles');
    $db = rm_db(); $id = (int)($in['id'] ?? 0);
    $perms = rm_clean_bits(is_array($in['perms'] ?? null) ? rm_bits(array_map('strval', $in['perms'])) : (int)($in['perms'] ?? 0));
    if (!$b['owner'] && ($perms & ~$b['perms'])) throw new NcError('Du kannst nur Rechte vergeben, die du selbst hast.');
    $pos = max(1, min(899, (int)($in['position'] ?? 1)));
    if (!$b['owner'] && $pos >= $b['top']) throw new NcError('Rollen nur unter deiner eigenen Position.');
    $name = nc_cut(str_replace("\n", ' ', (string)($in['name'] ?? '')), 32); $color = rm_color((string)($in['color'] ?? ''));
    $me = strtolower((string)$who['vrc_id']);
    if ($id) {
        $r = rm_role($id);
        if (!$r || (int)$r['server_id'] !== $sid) throw new NcError('Rolle nicht gefunden.');
        if ((int)$r['everyone']) { $db->prepare('UPDATE comm_roles SET perms = ? WHERE id = ?')->execute([$perms, $id]); rm_audit($sid, $me, 'Rechte von @everyone geändert', '', implode(',', rm_bitnames($perms))); rm_live_server($sid, ''); return ['ok' => true, 'id' => $id, 'msg' => 'Gespeichert.']; }
        if (!$b['owner'] && (int)$r['position'] >= $b['top']) throw new NcError('Diese Rolle steht über oder neben dir.');
        if (mb_strlen($name) < 1) throw new NcError('Bitte einen Namen.');
        $db->prepare('UPDATE comm_roles SET name = ?, color = ?, position = ?, perms = ? WHERE id = ?')->execute([$name, $color, $pos, $perms, $id]);
    } else {
        if (mb_strlen($name) < 1) throw new NcError('Bitte einen Namen.');
        $n = $db->prepare('SELECT COUNT(*) FROM comm_roles WHERE server_id = ?'); $n->execute([$sid]);
        if ((int)$n->fetchColumn() >= RM_ROLES) throw new NcError('Höchstens ' . RM_ROLES . ' Rollen.');
        $db->prepare('INSERT INTO comm_roles (server_id, name, color, position, perms, everyone, created) VALUES (?, ?, ?, ?, ?, 0, ?)')->execute([$sid, $name, $color, $pos, $perms, time()]);
        $id = (int)$db->lastInsertId();
    }
    rm_audit($sid, $me, 'Rolle gespeichert', '', $name . ' (' . implode(',', rm_bitnames($perms)) . ')');
    rm_live_server($sid, '');
    return ['ok' => true, 'id' => $id, 'msg' => 'Gespeichert.'];
}
function rm_role_delete(array $who, int $sid, int $id): array {
    $b = rm_need_srv($who, $sid, 'manage_roles');
    $r = rm_role($id);
    if (!$r || (int)$r['server_id'] !== $sid || (int)$r['everyone']) throw new NcError('Rolle nicht gefunden.');
    if (!$b['owner'] && (int)$r['position'] >= $b['top']) throw new NcError('Diese Rolle steht über oder neben dir.');
    $db = rm_db();
    $db->prepare('DELETE FROM comm_role_members WHERE role_id = ?')->execute([$id]);
    $db->prepare("DELETE FROM comm_overwrites WHERE ttype = 'role' AND target = ?")->execute([(string)$id]);
    $db->prepare('DELETE FROM comm_roles WHERE id = ?')->execute([$id]);
    rm_audit($sid, strtolower((string)$who['vrc_id']), 'Rolle gelöscht', '', (string)$r['name']);
    rm_live_server($sid, '');
    return ['ok' => true, 'msg' => 'Rolle gelöscht.'];
}
function rm_role_assign(array $who, int $sid, int $roleId, string $target, bool $on): array {
    $b = rm_need_srv($who, $sid, 'manage_roles');
    $r = rm_role($roleId);
    if (!$r || (int)$r['server_id'] !== $sid || (int)$r['everyone']) throw new NcError('Rolle nicht gefunden.');
    if (!$b['owner'] && (int)$r['position'] >= $b['top']) throw new NcError('Nur Rollen unter deiner eigenen Position.');
    $target = nx_cid_norm($target);
    if (!nx_cid_ok($target)) throw new NcError('Ungültige VRChat-User-ID.');
    if ($target !== strtolower((string)$who['vrc_id'])) rm_need_above($who, $sid, $target, $b);
    if (!rm_membership(['vrc_id' => $target, '_mod' => false], $sid)['member'] || (nx_gn_ok($target) && !nx_account($target))) throw new NcError('Diese Person ist kein Mitglied des Servers.');   // gn_: nur bestehende GhostCommunity-Konten (keine erfundenen Kennungen im GhostNode-Server)
    $db = rm_db();
    $db->prepare('DELETE FROM comm_role_members WHERE role_id = ? AND vrc_id = ?')->execute([$roleId, $target]);
    if ($on) $db->prepare('INSERT INTO comm_role_members (server_id, role_id, vrc_id) VALUES (?, ?, ?)')->execute([$sid, $roleId, $target]);
    rm_audit($sid, strtolower((string)$who['vrc_id']), $on ? 'Rolle vergeben' : 'Rolle entzogen', $target, (string)$r['name']);
    rm_live_server($sid, '');
    return ['ok' => true, 'msg' => $on ? 'Rolle vergeben.' : 'Rolle entzogen.'];
}
/** Kanal-Ausnahme setzen (Rolle oder Person; allow/deny als Bits oder Namensliste; beides leer = Ausnahme entfernen) */
function rm_overwrite_set(array $who, int $roomId, string $ttype, string $target, $allow, $deny): array {
    $r = rm_get($roomId);
    $b = rm_need_srv($who, $r['server'], 'manage_roles');
    $bits = fn($v) => rm_clean_bits(is_array($v) ? rm_bits(array_map('strval', $v)) : (int)$v);
    $a = $bits($allow); $d = $bits($deny) & ~$a;
    if (!$b['owner'] && (($a | $d) & ~$b['perms'])) throw new NcError('Du kannst nur Rechte regeln, die du selbst hast.');
    if ($ttype === 'role') { $ro = rm_role((int)$target); if (!$ro || (int)$ro['server_id'] !== $r['server']) throw new NcError('Rolle nicht gefunden.'); if (!$b['owner'] && !(int)$ro['everyone'] && (int)$ro['position'] >= $b['top']) throw new NcError('Nur Rollen unter deiner eigenen Position.'); $target = (string)(int)$target; }
    elseif ($ttype === 'member') { $target = nx_cid_norm($target); if (!nx_cid_ok($target) || (nx_gn_ok($target) && !nx_account($target))) throw new NcError('Ungültige VRChat-User-ID.'); if ($target !== strtolower((string)$who['vrc_id'])) rm_need_above($who, $r['server'], $target, $b); }
    else throw new NcError('Unbekannte Art.');
    $db = rm_db();
    $db->prepare('DELETE FROM comm_overwrites WHERE room_id = ? AND ttype = ? AND target = ?')->execute([$r['id'], $ttype, $target]);
    if ($a || $d) $db->prepare('INSERT INTO comm_overwrites (room_id, ttype, target, allow_bits, deny_bits) VALUES (?, ?, ?, ?, ?)')->execute([$r['id'], $ttype, $target, $a, $d]);
    rm_audit($r['server'], strtolower((string)$who['vrc_id']), 'Kanal-Rechte ' . $r['name'], $ttype === 'member' ? $target : '', $ttype . ':' . ($ttype === 'member' ? nx_cid_out($target) : $target) . ' +' . implode(',', rm_bitnames($a)) . ' -' . implode(',', rm_bitnames($d)));
    rm_live($r, 'room', 0);
    return ['ok' => true, 'msg' => 'Gespeichert.'];
}
/** Einstellungen eines Servers für die Verwaltung (Rollen, Ausnahmen) */
function rm_server_info(array $who, int $sid): array {
    $b = rm_base($who, $sid);
    if (!$b['member']) throw new NcError('Nur für Mitglieder dieses Servers.');
    $out = ['id' => $sid, 'name' => rm_server_name($sid), 'perms' => rm_bitnames($b['perms']), 'top' => $b['top'] === PHP_INT_MAX ? 1000000 : $b['top'], 'owner' => $b['owner'], 'roles' => array_map(fn($r) => $r + ['perm_names' => rm_bitnames($r['perms'])], rm_roles($sid)), 'labels' => RM_P_LABEL];
    if (rm_can($b['perms'], 'manage_roles') || rm_can($b['perms'], 'manage_channels')) {
        $st = rm_db()->prepare('SELECT o.* FROM comm_overwrites o JOIN comm_rooms c ON c.id = o.room_id WHERE c.space_id = ?'); $st->execute([$sid]);
        $out['overwrites'] = array_map(fn($o) => ['room' => (int)$o['room_id'], 'type' => $o['ttype'], 'target' => $o['target'], 'allow' => rm_bitnames((int)$o['allow_bits']), 'deny' => rm_bitnames((int)$o['deny_bits'])], $st->fetchAll(PDO::FETCH_ASSOC));
    }
    return $out;
}
/** Einladungslink für einen Community-Server (nutzt die Einladungen aus spaces.php: Ablauf, Anzahl) – Team ab Moderation oder Recht „Server verwalten“ */
function rm_invite_new(array $who, int $sid, int $uses, int $days): array {
    if ($sid === 0) throw new NcError('Dem GhostNode-Server gehört jede Person mit Nexus-Konto schon an.');
    $b = rm_base($who, $sid);
    if (!$b['member'] || (!rm_can($b['perms'], 'manage_server') && $b['rank'] < 2)) throw new NcError('Einladungen erstellen darf das Team des Servers.');
    $s = rm_space($sid);
    $uid = (int)($who['_gid'] ?? 0) ?: rm_site_uid((string)$who['vrc_id']);
    try { cs_invite_new($uid, $s, max(1, min(100, $uses)), max(1, min(30, $days))); } catch (CsError $e) { throw new NcError($e->getMessage()); }
    $st = cs_db()->prepare('SELECT code, max_uses, uses, expires FROM cs_invites WHERE space_id = ? ORDER BY id DESC LIMIT 1'); $st->execute([$sid]);
    $inv = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    rm_audit($sid, strtolower((string)$who['vrc_id']), 'Einladung erstellt', '', ($inv['max_uses'] ?? '') . '× bis ' . date('d.m.Y', (int)($inv['expires'] ?? 0)));
    return ['ok' => true, 'code' => (string)($inv['code'] ?? ''), 'uses' => (int)($inv['max_uses'] ?? 0), 'expires' => (int)($inv['expires'] ?? 0), 'msg' => 'Einladung erstellt.'];
}
function rm_join(array $who, string $code): array {
    $uid = (int)($who['_gid'] ?? 0) ?: rm_site_uid((string)$who['vrc_id']);
    if ($uid <= 0) throw new NcError('Für Community-Server brauchst du eine GhostID mit verbundenem VRChat (Dashboard → VRC Nexus).');
    require_once __DIR__ . '/spaces.php';
    $inv = cs_invite_find($code);
    try { cs_invite_accept($uid, $code); } catch (CsError $e) { throw new NcError($e->getMessage()); }
    return ['ok' => true, 'msg' => 'Beigetreten.', 'server' => (int)($inv['space_id'] ?? 0)];
}

// ---------- 🔒 verschlüsselte Kanäle: die Webseite sieht nur Chiffretext ----------
function rm_enc_row(int $id): ?array {
    $st = rm_db()->prepare('SELECT * FROM comm_room_enc WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r) return null;
    foreach (['id', 'room_id', 'size', 'created'] as $k) $r[$k] = (int)$r[$k];
    return $r;
}
function rm_enc_out(?array $r): ?array {
    if (!$r) return null;
    $del = $r['status'] !== 'visible';
    return ['id' => $r['id'], 'author' => $r['author'], 'device' => $r['device'], 'mid' => $r['mid'], 'env' => $del ? null : json_decode($r['env'], true), 'size' => $r['size'], 'created' => $r['created'], 'deleted' => $del];
}
function rm_enc_room(int $roomId): array {
    $r = rm_get($roomId);
    if (!$r['enc']) throw new NcError('Das ist kein verschlüsselter Kanal.');
    return $r;
}
/** aktuelle Mitglieder (Sicht-Recht) mit ihren Chat-Geräten + Epoche (Prüfsumme der Mitgliederliste) – bei jedem Wechsel neue Sender-Sitzungen */
function rm_enc_members(array $who, int $roomId): array {
    $r = rm_enc_room($roomId);
    rm_need($who, $r, 'read');
    $members = rm_enc_member_ids($r);
    if (count($members) > RM_ENC_MEMBERS) throw new NcError('Zu viele Mitglieder für einen verschlüsselten Kanal (höchstens ' . RM_ENC_MEMBERS . ').');
    $devs = [];
    if ($members) {
        $st = rm_db()->prepare('SELECT device_id, vrc_id, ik_sig FROM chat_devices WHERE vrc_id IN (' . implode(',', array_fill(0, count($members), '?')) . ')'); $st->execute($members);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) $devs[strtolower($d['vrc_id'])][] = ['device' => $d['device_id'], 'ik_sig' => $d['ik_sig']];
    }
    $b = rm_base($who, $r['server']);
    return ['room' => $r['id'], 'epoch' => rm_epoch($r['id'], $members), 'joined' => $b['joined'], 'members' => array_map(fn($v) => ['vrc_id' => $v, 'devices' => $devs[$v] ?? []], $members)];
}
/**
 * Mitglieder eines 🔒-Kanals (interne Kennungen), auch Konten ohne VRChat (gn_<Konto>). Apps, die solche Kennungen nicht kennen, überspringen sie.
 * Hat der Server mehr als RM_ENC_MEMBERS Mitglieder, fallen Konten ohne VRChat und ohne Chat-Gerät weg – sie könnten ohnehin nichts lesen. Das
 * passiert in Sammelabfragen vor der Rechteprüfung: sonst dauerte jede Nachricht auf großen Servern Sekunden.
 */
function rm_enc_member_ids(array $r): array {
    return nc_person_cached(fn() => rm_enc_member_ids_x($r));   // Kennungen je Person nur einmal auflösen
}
function rm_enc_member_ids_x(array $r): array {
    require_once __DIR__ . '/ghostid.php';   // gid_ident: App und Web müssen dieselbe Liste (und Epoche) bekommen
    $ids = [];
    foreach (rm_enc_candidates(rm_space_uids($r['server'])) as $u) { $v = rm_vrc_of_uid($u, true); if ($v !== '' && (rm_perms(['vrc_id' => $v, '_mod' => false, '_gid' => $u], $r) & RM_P['view'])) $ids[] = $v; }
    $ids = array_values(array_unique($ids)); sort($ids, SORT_STRING);
    return $ids;
}
/** Konten, die für die Mitgliederliste eines 🔒-Kanals in Frage kommen (siehe rm_enc_member_ids) */
function rm_enc_candidates(array $uids): array {
    if (count($uids) <= RM_ENC_MEMBERS) return $uids;
    $keep = [];
    foreach (array_chunk($uids, 500) as $part) {
        $q = implode(',', array_fill(0, count($part), '?'));
        foreach ([['SELECT user_id FROM accounts WHERE user_id IN (' . $q . ')', $part], ['SELECT DISTINCT gn_uid FROM nexus_devices WHERE gn_uid IN (' . $q . ')', $part],
            ['SELECT DISTINCT vrc_id FROM chat_devices WHERE vrc_id IN (' . $q . ')', array_map(fn($u) => 'gn_' . $u, $part)]] as [$sql, $args]) {
            $st = rm_db()->prepare($sql); $st->execute($args);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $keep[(int)preg_replace('/^gn_/', '', (string)$x)] = true;
        }
    }
    return array_values(array_filter($uids, fn($u) => isset($keep[(int)$u])));
}
/** Epoche über die öffentlichen Kennungen – aus der Prüfsumme ließe sich sonst die Konto-Nummer eines gn-Kontos erraten */
function rm_epoch(int $roomId, array $members): string {
    $members = array_map('nx_cid_out', $members); sort($members, SORT_STRING);
    return substr(hash('sha256', 'nexus-room-epoch|' . $roomId . '|' . implode(',', $members)), 0, 32);
}
/** Chiffretext speichern. env = {v, s(Sitzung), i(Index), c(AES-256-GCM), sig(Ed25519 der Sitzung)}; epoch muss zur aktuellen Mitgliederliste passen (sonst neu verschlüsseln) */
function rm_enc_post(array $who, int $roomId, array $in): array {
    $r = rm_enc_room($roomId);
    $a = rm_need($who, $r, 'read');
    if (!$a['write']) throw new NcError($a['why'] ?: 'Du kannst hier gerade nicht schreiben.');
    $vrc = strtolower((string)$who['vrc_id']);
    $env = $in['env'] ?? null; $mid = (string)($in['mid'] ?? ''); $dev = (string)($in['dev'] ?? '');
    if (!is_array($env) || !preg_match('/^[0-9a-f]{16}$/', $mid) || !preg_match('/^[0-9a-f]{16}$/', $dev)) throw new NcError('Ungültige verschlüsselte Nachricht.');
    $clean = ['v' => (int)($env['v'] ?? 0), 's' => (string)($env['s'] ?? ''), 'i' => (int)($env['i'] ?? -1), 'c' => (string)($env['c'] ?? ''), 'sig' => (string)($env['sig'] ?? '')];
    if ($clean['v'] !== 1 || !preg_match('/^[0-9a-f]{16}$/', $clean['s']) || $clean['i'] < 0 || !preg_match('#^[A-Za-z0-9+/=]{24,}$#', $clean['c']) || !preg_match('#^[A-Za-z0-9+/=]{86,90}$#', $clean['sig'])) throw new NcError('Ungültige verschlüsselte Nachricht.');
    $json = json_encode($clean);
    if (strlen($json) > RM_ENC_MAX) throw new NcError('Nachricht zu groß.');
    $d = rm_db()->prepare('SELECT COUNT(*) FROM chat_devices WHERE device_id = ? AND vrc_id = ?'); $d->execute([$dev, $vrc]);
    $known = (int)$d->fetchColumn(); $d->closeCursor();
    if (!$known) throw new NcError('Unbekanntes Gerät – bitte den Privat-Chat einmal öffnen.');
    if (!hash_equals(rm_epoch($r['id'], rm_enc_member_ids($r)), (string)($in['epoch'] ?? ''))) throw new NcError('Mitglieder haben sich geändert – neue Schlüssel nötig (epoch).');
    if (!$a['mod']) rm_rate($who, $r, 'comm_room_enc');
    rm_db()->prepare("INSERT INTO comm_room_enc (room_id, author, device, mid, env, size, created, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'visible')")->execute([$r['id'], $vrc, $dev, $mid, $json, strlen($clean['c']), time()]);
    $id = (int)rm_db()->lastInsertId();
    rm_touch($r, $vrc);
    rm_live($r, 'new', $id);
    return ['ok' => true, 'id' => $id, 'created' => time()];
}
/** Verlauf (Chiffretext) ab dem Beitritt; before = ältere, after = neuere */
function rm_enc_history(array $who, int $roomId, int $before = 0, int $after = 0, bool $quiet = false): array {
    $r = rm_enc_room($roomId);
    rm_need($who, $r, 'read');
    $b = rm_base($who, $r['server']);
    if (!$quiet) rm_touch($r, strtolower((string)$who['vrc_id']));
    $sql = 'SELECT * FROM comm_room_enc WHERE room_id = ? AND created >= ?'; $args = [$r['id'], $b['joined']];
    if ($after > 0) { $sql .= ' AND id > ? ORDER BY id ASC LIMIT 100'; $args[] = $after; }
    else { if ($before > 0) { $sql .= ' AND id < ?'; $args[] = $before; } $sql .= ' ORDER BY id DESC LIMIT 50'; }
    $st = rm_db()->prepare($sql); $st->execute($args);
    $rows = array_map(function ($x) { foreach (['id', 'room_id', 'size', 'created'] as $k) $x[$k] = (int)$x[$k]; return rm_enc_out($x); }, $st->fetchAll(PDO::FETCH_ASSOC));
    if ($after <= 0) $rows = array_reverse($rows);
    return ['room' => $r['id'], 'joined' => $b['joined'], 'items' => $rows];
}
/** Löschen = Grabstein (Chiffretext weg, ID + Metadaten bleiben, damit Antworten/Reaktionen nicht ins Leere zeigen) */
function rm_enc_delete(array $who, int $roomId, int $id): array {
    $r = rm_enc_room($roomId);
    $a = rm_need($who, $r, 'read');
    $e = rm_enc_row($id);
    if (!$e || $e['room_id'] !== $r['id']) throw new NcError('Nachricht nicht gefunden.');
    $vrc = strtolower((string)$who['vrc_id']);
    $own = in_array(strtolower((string)$e['author']), er_own_ids($who), true);   // auch Nachrichten von vor dem Verbinden mit VRChat (gn_<Konto>)
    if (!$own && !$a['mod']) throw new NcError('Nur eigene Nachrichten.');
    rm_enc_remove($r, $e, $own ? (string)$e['author'] : $vrc);
    return ['ok' => true, 'msg' => 'Gelöscht.'];
}
function rm_enc_remove(array $r, array $e, string $actor): void {
    $id = (int)$e['id'];
    rm_db()->prepare("UPDATE comm_room_enc SET status = 'deleted', env = '' WHERE id = ?")->execute([$id]);
    rm_db()->prepare('DELETE FROM comm_pins WHERE room_id = ? AND ref = ?')->execute([$r['id'], 'e' . $id]);
    if ($e['author'] !== $actor) rm_audit($r['server'], $actor, 'Nachricht gelöscht in ' . $r['name'], $e['author'], '#' . $id);
    rm_live($r, 'del', $id);
}
/** Entfernen durch das Team der Webseite (Zentrale) → false = war schon weg */
function rm_team_remove(int $roomId, int $id): bool {
    $r = rm_room($roomId); $e = rm_enc_row($id);
    if (!$r || !$e || $e['room_id'] !== $roomId || $e['status'] !== 'visible') return false;
    rm_enc_remove($r, $e, 'web');
    return true;
}
/** Text, den der Absender signiert (Ed25519 mit dem Identitätsschlüssel seines Chat-Geräts) – Grundlage nachprüfbarer Meldungen */
function rm_report_payload(int $roomId, string $mid, int $ts, string $text): string { return RM_REPORT_CTX . "\n" . $roomId . "\n" . $mid . "\n" . $ts . "\n" . hash('sha256', $text); }
/**
 * Nachprüfbare Meldung: Mitglied schickt den entschlüsselten Text + Signatur des Absenders; die Webseite prüft sie gegen den öffentlichen
 * Geräte-Schlüssel (ist das Gerät abgemeldet: gegen `ik_sig` aus der App, er_device_key). Lässt sie sich nicht prüfen und schickt die App
 * `unverified: 1`, wird sie als „nicht bestätigt“ gespeichert (encreport.php). Eine gültige Signatur zählt auch, wenn die meldende Person
 * inzwischen kein Mitglied mehr ist – sonst ließe sich eine Meldung durch Entfernen verhindern.
 * Optional `category: "minor"`: die Meldung geht zusätzlich an das Team der Webseite (ebenso, wenn der Grund diesen Verdacht nennt).
 */
function rm_enc_report(array $who, int $roomId, array $in): array {
    $r = rm_enc_room($roomId); $deny = '';
    try { rm_need($who, $r, 'read'); } catch (NcError $x) { $deny = $x->getMessage(); }
    $e = rm_enc_row((int)($in['id'] ?? 0));
    if (!$e || $e['room_id'] !== $r['id']) throw new NcError($deny !== '' ? $deny : 'Nachricht nicht gefunden.');
    $vrc = strtolower((string)$who['vrc_id']);
    $text = (string)($in['text'] ?? ''); $ts = (int)($in['ts'] ?? 0);
    $allow = !empty($in['unverified']);
    $key = er_device_key((string)$e['device'], (string)$e['author'], (string)($in['ik_sig'] ?? ''));
    $signed = fn(string $t): bool => strlen($t) <= RM_ENC_MAX && er_sig_ok($key, (string)($in['rsig'] ?? ''), rm_report_payload($r['id'], $e['mid'], $ts, $t));   // über den ganzen Text
    $ok = $signed($text);
    if (str_contains($text, "\r\n")) {   // Browser-Formulare machen aus „\n“ unterwegs „\r\n“
        $lf = str_replace("\r\n", "\n", $text);
        if (!$ok) { $ok = $signed($lf); $text = $lf; }
    }
    if (!$ok && $deny !== '') throw new NcError($deny);
    $ids = er_ids($vrc);
    if (in_array(strtolower((string)$e['author']), er_own_ids($who), true)) throw new NcError('Eigene Nachrichten kannst du nicht melden.');
    $reason = nc_cut((string)($in['reason'] ?? ''), 300);
    if ($reason === '') throw new NcError('Bitte kurz den Grund angeben.');
    if (!$ok && !$allow) throw new NcError(abs($ts - $e['created'] * 1000) > 86400000 ? 'Zeitstempel passt nicht zur Nachricht.' : 'Signatur ungültig – die Meldung lässt sich nicht nachprüfen.');
    if (!$ok) $text = mb_substr($text, 0, 4000);
    // nicht Prüfbares nur zu Nachrichten, die die meldende Person lesen konnte (ab Beitritt)
    if (!$ok && $e['created'] < rm_base($who, $r['server'])['joined']) throw new NcError('Nachricht nicht gefunden.');
    $cat = er_category($in['category'] ?? ''); $hint = false; $already = null;
    $team = fn(int $rid, string $why, string $content, bool $verified) => er_team_put('room', $rid, ['place' => $r['id'], 'item' => $e['id'], 'author' => $e['author'], 'reporter' => $vrc,
        'reason' => $why, 'content' => $content, 'verified' => $verified]);
    $lk = er_lock($vrc);
    try {
        $ex = er_db()->prepare('SELECT id, unverified, status, reason, plaintext, category FROM comm_room_enc_reports WHERE enc_id = ? AND reporter IN (' . er_in($ids) . ')'); $ex->execute(array_merge([$e['id']], $ids));
        $upgrade = 0; $before = null;
        foreach ($ex->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $open = $x['status'] === 'open'; $un = (int)$x['unverified'] === 1;
            if (!$ok || ($open && !$un)) { $already = $x; break; }   // nicht bestätigt: je Person und Nachricht einmal
            if ($un) { $upgrade = (int)$x['id']; $before = $x; }
        }
        if ($already) {   // nur der Verdacht kommt neu dazu: Meldung an das Team der Webseite nachreichen
            $un = (int)$already['unverified'] === 1;
            // Verdacht nachgereicht: zählt dann in seiner eigenen Grenze – ist die voll, bleibt die Zeile in der allgemeinen
            if ($cat !== '' && ((string)$already['category'] === $cat || !er_day_full($ids, $cat))) er_db()->prepare('UPDATE comm_room_enc_reports SET category = ? WHERE id = ?')->execute([$cat, (int)$already['id']]);
            if (er_urgent($reason, $cat)) {
                $stored = !$ok && (string)$already['plaintext'] !== '';
                $hint = $team((int)$already['id'], $reason, $stored ? (string)$already['plaintext'] : $text, $ok || ($stored && !$un));
            }
        } else {
        if (!$ok && er_day_full($ids, $cat)) throw new NcError(er_day_msg($cat));
        // Auto-Moderation nur für bestätigten Text – aus nicht bestätigtem folgt nichts automatisch
        $verdict = '';
        if ($ok) { $v = rm_automod($who, $r, $text, false); $verdict = ($v['action'] ?? 'none') . (!empty($v['reasons']) ? ':' . implode(',', $v['reasons']) : ''); }
        if ($upgrade) er_db()->prepare("UPDATE comm_room_enc_reports SET reason = ?, plaintext = ?, verdict = ?, created = ?, status = 'open', resolver = '', resolved = 0, unverified = 0, category = ? WHERE id = ?")->execute([$reason, $text, $verdict, time(), $cat !== '' ? $cat : (string)$before['category'], $upgrade]);
        else er_db()->prepare("INSERT INTO comm_room_enc_reports (room_id, enc_id, reporter, author, reason, plaintext, verdict, created, status, resolver, unverified, category) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'open', '', ?, ?)")
            ->execute([$r['id'], $e['id'], $vrc, $e['author'], $reason, $text, $verdict, time(), $ok ? 0 : 1, $cat]);
        $rid = $upgrade ?: (int)er_db()->lastInsertId();
        set_setting('er_used', '1');
        $urgent = er_urgent($reason, $cat);
        if ($urgent) $hint = $team($rid, $reason, $text, $ok);
        elseif ($before && er_urgent((string)$before['reason'], (string)$before['category'])) $hint = $team($rid, (string)$before['reason'], $text, $ok);
        }
    } finally { er_unlock($lk); }
    if ($hint) gwf_urgent();
    if ($already) { $un = !$ok && (int)$already['unverified'] === 1; return ['ok' => true, 'verified' => !$un, 'unverified' => $un, 'msg' => 'Schon gemeldet.']; }
    er_cleanup();
    $staff = rm_can(rm_perms(['vrc_id' => $e['author'], '_mod' => false], $r), 'manage_messages') ? ' ' . ER_MSG_STAFF : '';
    return $ok ? ['ok' => true, 'verified' => true, 'unverified' => false, 'msg' => 'Gemeldet – die Signatur des Absenders ist bestätigt. Das Team sieht es sich an.' . $staff]
        : ['ok' => true, 'verified' => false, 'unverified' => true, 'msg' => ER_MSG_UNVERIFIED . $staff];
}
/**
 * offene Meldungen eines 🔒-Kanals für das Raum-Team: bestätigte zuerst, nie Meldungen über die eigene Person. Nicht bestätigte bekommen nur
 * Apps, die das Kennzeichen anzeigen ($marks, Anfrage mit `unverified: 1`) – ältere Fassungen setzen an jede Meldung „✔ Signatur bestätigt“.
 * Der Hinweis steht zusätzlich im Text selbst. → [Zeilen, Zahl der weggelassenen]
 */
function rm_enc_reports_open(array $who, int $roomId, bool $marks): array {
    er_cleanup();
    $self = er_self_ids($who);
    $st = er_db()->prepare("SELECT id, enc_id, author, reason, plaintext, verdict, created, unverified FROM comm_room_enc_reports WHERE room_id = ? AND status = 'open'" . ($self ? ' AND LOWER(author) NOT IN (' . er_in($self) . ')' : '') . ' ORDER BY unverified, id LIMIT 100'); $st->execute(array_merge([$roomId], $self));
    $out = []; $hidden = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
        $un = (int)$x['unverified'] === 1;
        if ($un && !$marks) { $hidden++; continue; }
        $x['unverified'] = $un; $x['verified'] = !$un; $x['notice'] = $un ? ER_NOTICE : '';
        if ($un) $x['plaintext'] = ER_NOTICE . "\n\n" . $x['plaintext'];
        $out[] = $x;
    }
    return [$out, $hidden];
}
/** Raum-Meldung erledigen – die über sich selbst ist „nicht gefunden“ */
function rm_enc_report_done(array $who, int $roomId, int $id): void {
    $st = er_db()->prepare('SELECT author FROM comm_room_enc_reports WHERE id = ? AND room_id = ?'); $st->execute([$id, $roomId]);
    $a = $st->fetchColumn(); $st->closeCursor();
    if ($a === false || in_array(strtolower((string)$a), er_self_ids($who), true)) throw new NcError('Meldung nicht gefunden.');
    er_db()->prepare("UPDATE comm_room_enc_reports SET status = 'done', resolver = ?, resolved = ? WHERE id = ? AND status = 'open'")->execute([strtolower((string)$who['vrc_id']), time(), $id]);
}

// ---------- Community-Raum gelöscht ----------
function rm_space_gone(int $sid): void {
    $db = rm_db();
    $w = 'room_id IN (SELECT id FROM comm_rooms WHERE space_id = ?)'; $pics = nc_media_of($w, [$sid]); $gemeldet = nc_media_reported($w, [$sid]);
    $st = $db->prepare('SELECT id FROM comm_rooms WHERE space_id = ?'); $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        // offener Verdacht: für alle gelöscht, das Original bleibt bis zum Ende der Frist
        require_once __DIR__ . '/gwfmod.php';
        $hold = gwf_comm_suspect_ids();
        foreach ($hold as $id) if ((int)(nc_post_row($id)['room_id'] ?? 0) === (int)$rid) gwf_comm_before_delete($id, false);
        $db->prepare("UPDATE comm_posts SET status = 'deleted' WHERE room_id = ?")->execute([(int)$rid]);
        $db->prepare("UPDATE comm_posts SET text = '', media = '[]' WHERE room_id = ?" . ($hold ? ' AND id NOT IN (' . implode(',', $hold) . ')' : ''))->execute([(int)$rid]);
        $db->prepare("UPDATE comm_room_enc SET status = 'deleted', env = '' WHERE room_id = ?")->execute([(int)$rid]);
        foreach (['comm_room_seen', 'comm_pins', 'comm_overwrites', 'comm_room_enc_reports'] as $t) $db->prepare('DELETE FROM ' . $t . ' WHERE room_id = ?')->execute([(int)$rid]);
    }
    foreach (['comm_roles', 'comm_role_members', 'comm_categories', 'comm_srv_sanctions'] as $t) $db->prepare('DELETE FROM ' . $t . ' WHERE server_id = ?')->execute([$sid]);
    $db->prepare('UPDATE comm_rooms SET archived = 1, pinned = 0 WHERE space_id = ?')->execute([$sid]);
    nc_media_drop(array_keys($pics), $gemeldet);
}

// ---------- Datenschutz (me.php) ----------
function rm_export_vrc(string $vrc): array {
    $db = rm_db(); $vrc = strtolower($vrc);
    $st = $db->prepare("SELECT id, room_id, parent, text, media, created, edited, status FROM comm_posts WHERE author = ? AND rating = 'sfw' AND status <> 'deleted' ORDER BY id"); $st->execute([$vrc]);
    $names = [0 => rm_legacy()['name']];
    foreach ($db->query('SELECT id, name FROM comm_rooms WHERE legacy = 0')->fetchAll(PDO::FETCH_ASSOC) as $r) $names[(int)$r['id']] = $r['name'];
    $msgs = array_map(fn($m) => ['id' => (int)$m['id'], 'channel' => $names[(int)$m['room_id']] ?? '#' . $m['room_id'], 'reply_to' => (int)$m['parent'], 'text' => $m['text'], 'images' => json_decode($m['media'] ?: '[]', true) ?: [],
        'created' => date('c', (int)$m['created']), 'edited' => $m['edited'] ? date('c', (int)$m['edited']) : '', 'status' => $m['status']], $st->fetchAll(PDO::FETCH_ASSOC));
    $en = $db->prepare("SELECT id, room_id, device, size, created FROM comm_room_enc WHERE author = ? AND status = 'visible' ORDER BY id"); $en->execute([$vrc]);
    $enc = array_map(fn($m) => ['id' => (int)$m['id'], 'channel' => $names[(int)$m['room_id']] ?? '#' . $m['room_id'], 'device' => $m['device'], 'bytes' => (int)$m['size'], 'created' => date('c', (int)$m['created'])], $en->fetchAll(PDO::FETCH_ASSOC));
    $sn = $db->prepare('SELECT server_id, mute_until, banned, note, at FROM comm_srv_sanctions WHERE vrc_id = ?'); $sn->execute([$vrc]);
    $ro = $db->prepare('SELECT r.server_id, r.name FROM comm_role_members m JOIN comm_roles r ON r.id = m.role_id WHERE m.vrc_id = ?'); $ro->execute([$vrc]);
    return ['messages' => $msgs, 'encrypted_messages' => $enc, 'encrypted_reports' => er_export('comm_room_enc_reports', $vrc), 'roles' => $ro->fetchAll(PDO::FETCH_ASSOC), 'sanctions' => $sn->fetchAll(PDO::FETCH_ASSOC),
        'note' => 'Offene Kanäle sind Community-Chat (nicht Ende-zu-Ende-verschlüsselt). Von verschlüsselten Kanälen speichert die Webseite nur Chiffretext und Metadaten – den Inhalt kennt nur deine App.'];
}
function rm_count_vrc(string $vrc): int {
    $st = rm_db()->prepare("SELECT (SELECT COUNT(*) FROM comm_posts WHERE author = ? AND rating = 'sfw' AND status <> 'deleted') + (SELECT COUNT(*) FROM comm_room_enc WHERE author = ? AND status = 'visible')"); $st->execute([strtolower($vrc), strtolower($vrc)]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
/** Eigene Nachrichten in allen Kanälen löschen (Platzhalter bleibt), Anwesenheit + Rollen weg; Sanktionen und Protokoll bleiben (Moderations-Nachweis) */
function rm_delete_vrc(string $vrc): int {
    $db = rm_db(); $vrc = strtolower($vrc);
    $st = $db->prepare("SELECT id FROM comm_posts WHERE author = ? AND rating = 'sfw' AND status <> 'deleted'"); $st->execute([$vrc]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    $en = $db->prepare("SELECT COUNT(*) FROM comm_room_enc WHERE author = ? AND status = 'visible'"); $en->execute([$vrc]); $ne = (int)$en->fetchColumn(); $en->closeCursor();
    $w = "author = ? AND rating = 'sfw'"; $pics = nc_media_of($w, [$vrc]); $gemeldet = nc_media_reported($w, [$vrc]);
    $db->prepare("UPDATE comm_posts SET status = 'deleted', text = '', media = '[]' WHERE author = ? AND rating = 'sfw'")->execute([$vrc]);
    nc_media_drop(array_keys($pics), $gemeldet);
    $db->prepare("UPDATE comm_room_enc SET status = 'deleted', env = '' WHERE author = ?")->execute([$vrc]);
    foreach (['comm_room_seen', 'comm_role_members'] as $t) $db->prepare('DELETE FROM ' . $t . ' WHERE vrc_id = ?')->execute([$vrc]);
    try { require_once __DIR__ . '/automod.php'; foreach ($ids as $id) am_content_gone('room_msg', $id); } catch (Throwable $e) { /* egal */ }
    foreach ($ids as $id) { try { nc_ap($id); } catch (Throwable $e) { /* Fediverse egal */ } }
    return count($ids) + $ne;
}

// ---------- Live-Dienst (apps/nexus-live) ----------
function rm_live_post(array $p, string $ev): void { $r = rm_of_post($p); if ($r && $p['rating'] === 'sfw') rm_live($r, $ev, (int)$p['id']); }
/** Rechte auf einem Server geändert (Rolle, Ausschluss): alle Kanäle neu prüfen lassen; revoke = Briefkasten, der sofort raus muss */
function rm_live_server(int $sid, string $revoke): void {
    $st = rm_db()->prepare('SELECT * FROM comm_rooms WHERE space_id = ? AND archived = 0'); $st->execute([$sid]);
    foreach (array_map('rm_row', $st->fetchAll(PDO::FETCH_ASSOC)) as $r) rm_live($r, $revoke !== '' ? 'revoked' : 'room', 0, $revoke);
}
/** Meldung an den Live-Dienst: nur Kanal, Art und ID (nie Text). Fehler stören nie. */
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
