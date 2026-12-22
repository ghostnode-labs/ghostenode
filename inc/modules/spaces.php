<?php
declare(strict_types=1);
/**
 * 9.4 Community-Räume – Community-Verwaltung für fremde Gruppen und Clubs als Dienst (spaces.php).
 *
 *  Andere Communities (VRChat-Gruppen, Clubs, Discord-Runden, die NICHT von GhostNode betrieben werden) richten sich hier einen
 *  verwalteten Raum ein: Besitzer:in + Team-Rollen NUR für diesen Raum, Mitgliederliste, Termine, Regel-Seite, Beitritts-Anfragen,
 *  Pinnwand (Beiträge + Kommentare, mit automatischer Moderation aus inc/modules/automod.php), Moderations-Protokoll, Einladungslinks.
 *
 *  Rollen je Raum (Rang): Mitglied 1 < Moderation 2 < Verwaltung 3 < Besitzer:in 4. Jede Aktion prüft serverseitig die Rolle IN DIESEM
 *  Raum (cs_need) – Rechte der Webseite (auch Administrator) geben keinen Zugriff auf Mitglieder, Pinnwand, Warteschlange oder Protokoll
 *  eines Raums. Die Webseite (Recht spaces.manage) kann einen Raum nur sperren/entsperren und Missbrauchs-Meldungen bearbeiten.
 *  Personen ändern kann nur, wer echt über ihnen steht; die Besitzer:in kann niemand ändern.
 *
 *  Daten gehören der Community: die Besitzer:in exportiert alles als JSON (Einstellungen, Mitglieder, Termine, Beiträge, Protokoll,
 *  Einladungen, Regeln + Warteschlange der Auto-Moderation) und löscht den Raum samt allen Daten endgültig (Bestätigung mit dem Kürzel).
 *  Jede Person sieht/exportiert/löscht ihre eigenen Daten über das Datenschutz-Center (me.php).
 *
 *  Opt-in: der Dienst ist aus, bis die Webseite ihn einschaltet (Admin → Community-Räume); wer einen Raum anlegt, bestätigt die
 *  Bedingungen (Verantwortung für Inhalte und Mitglieder-Daten). Grenzen: Kontoalter, höchstens N Räume je Konto, 1 neuer Raum je
 *  24 Std., 20 Aktionen je Minute, 10 Beitritte/Anfragen je 24 Std., 30 Beiträge je Stunde und Raum, 20 aktive Einladungslinks je Raum.
 *  Protokoll: jede Team-Aktion im Raum-Protokoll (cs_log) UND im Protokoll der Webseite (audit_log).
 *  Keine 18+-Inhalte in Räumen (SFW-Hinweis, Meldegrund „18+“).
 *  Rahmen für eigene Instanzen (Mandanten): docs/tenants-framework.md – hier nicht umgesetzt.
 *
 * Eigene Umsetzung für GhostNode; die Rangfolge folgt dem Club-Moderations-Dashboard (inc/modules/clubs3.php).
 * Tabellen in der Site-Datenbank (SQLite oder MySQL über die Db-Übersetzung); Einrichtung über cs_schema().
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over
require_once __DIR__ . '/automod.php';

const CS_SCHEMA = '1';
const CS_ROLES = ['member' => 'Mitglied', 'mod' => 'Moderation', 'admin' => 'Verwaltung', 'owner' => 'Besitzer:in'];
const CS_RANK = ['' => 0, 'pending' => 0, 'banned' => 0, 'member' => 1, 'mod' => 2, 'admin' => 3, 'owner' => 4];
/** Fähigkeit → nötiger Rang im Raum */
const CS_CAN = ['members' => 1, 'board' => 1, 'post' => 1, 'events' => 2, 'applications' => 2, 'kick' => 2, 'ban' => 2, 'review' => 2, 'log' => 2, 'posts_mod' => 2,
    'invites' => 3, 'settings' => 3, 'roles' => 3, 'automod' => 3, 'export' => 4, 'delete' => 4, 'transfer' => 4];
const CS_JOIN = ['open' => 'offen – Beitritt sofort', 'apply' => 'mit Anfrage – das Team entscheidet', 'invite' => 'nur mit Einladungslink'];
const CS_VIS = ['public' => 'öffentlich gelistet', 'unlisted' => 'nicht gelistet (nur mit Link)'];
const CS_EVIS = ['public' => 'öffentlich', 'members' => 'nur Mitglieder'];
const CS_SLUG_RE = '/^[a-z0-9][a-z0-9-]{2,31}$/';
const CS_RESERVED = ['new', 'admin', 'ghostnode', 'api', 'system', 'support', 'team', 'official', 'offiziell'];
const CS_TERMS_VERSION = 1;
const CS_PLATFORM_REASONS = ['illegal' => 'rechtswidrige Inhalte', 'abuse' => 'Belästigung / Hass', 'nsfw' => '18+-Inhalte', 'scam' => 'Betrug / Phishing', 'impersonation' => 'gibt sich als andere Community aus', 'other' => 'Sonstiges'];

class CsError extends RuntimeException {}

function cs_db(): PDO { cs_schema(); return site_db(); }

function cs_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    am_schema();
    $db = site_db();
    if (setting('spaces_schema', '0') === CS_SCHEMA && in_array('cs_spaces', db_tables($db), true)) return;
    $db->exec("CREATE TABLE IF NOT EXISTS cs_spaces (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, descr TEXT NOT NULL DEFAULT '', vrc_group TEXT NOT NULL DEFAULT '',
        owner_id INTEGER NOT NULL, join_mode TEXT NOT NULL DEFAULT 'apply', visibility TEXT NOT NULL DEFAULT 'public', rules TEXT NOT NULL DEFAULT '', apply_question TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'active', suspend_reason TEXT NOT NULL DEFAULT '', terms_at INTEGER NOT NULL DEFAULT 0, terms_version INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cs_spaces_owner ON cs_spaces (owner_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS cs_members (space_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL DEFAULT 'member', status TEXT NOT NULL DEFAULT 'active', joined INTEGER NOT NULL DEFAULT 0,
        application TEXT NOT NULL DEFAULT '', reason TEXT NOT NULL DEFAULT '', decided_by INTEGER NOT NULL DEFAULT 0, via TEXT NOT NULL DEFAULT '', PRIMARY KEY (space_id, user_id))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cs_members_user ON cs_members (user_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS cs_events (id INTEGER PRIMARY KEY AUTOINCREMENT, space_id INTEGER NOT NULL, title TEXT NOT NULL, descr TEXT NOT NULL DEFAULT '', starts INTEGER NOT NULL DEFAULT 0,
        ends INTEGER NOT NULL DEFAULT 0, location TEXT NOT NULL DEFAULT '', visibility TEXT NOT NULL DEFAULT 'members', status TEXT NOT NULL DEFAULT 'planned', created_by INTEGER NOT NULL DEFAULT 0,
        created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cs_events_space ON cs_events (space_id, starts)');
    $db->exec("CREATE TABLE IF NOT EXISTS cs_invites (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, space_id INTEGER NOT NULL, created_by INTEGER NOT NULL DEFAULT 0, max_uses INTEGER NOT NULL DEFAULT 1,
        uses INTEGER NOT NULL DEFAULT 0, expires INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cs_invites_space ON cs_invites (space_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS cs_log (id INTEGER PRIMARY KEY AUTOINCREMENT, space_id INTEGER NOT NULL, ts INTEGER NOT NULL DEFAULT 0, actor_id INTEGER NOT NULL DEFAULT 0, action TEXT NOT NULL,
        target_id INTEGER NOT NULL DEFAULT 0, detail TEXT NOT NULL DEFAULT '')");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cs_log_space ON cs_log (space_id, id)');
    $db->exec("CREATE TABLE IF NOT EXISTS cs_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, space_id INTEGER NOT NULL, user_id INTEGER NOT NULL, parent_id INTEGER NOT NULL DEFAULT 0, body TEXT NOT NULL DEFAULT '',
        state TEXT NOT NULL DEFAULT 'visible', mod_note TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cs_posts_space ON cs_posts (space_id, parent_id, id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cs_posts_user ON cs_posts (user_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS cs_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, space_id INTEGER NOT NULL, user_id INTEGER NOT NULL, reason TEXT NOT NULL DEFAULT 'other', note TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'open', created INTEGER NOT NULL DEFAULT 0, UNIQUE (space_id, user_id))");
    set_setting('spaces_schema', CS_SCHEMA);
}

// ---------- Hilfen ----------
function cs_cut(string $s, int $n): string {
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $s);
    return trim(mb_substr(trim((string)preg_replace("/\n{3,}/", "\n\n", $s)), 0, $n));
}
function cs_line(string $s, int $n): string { return cs_cut(str_replace("\n", ' ', $s), $n); }
function cs_settings(): array {
    $num = fn(string $k, int $def) => ($v = setting($k, '')) === '' ? $def : (int)$v;
    return ['enabled' => setting('spaces_enabled', '0') === '1', 'max_per_user' => max(1, min(20, $num('spaces_max_per_user', 2))), 'min_age_days' => max(0, min(365, $num('spaces_min_age_days', 3)))];
}
function cs_user_ok(int $uid): array {
    $u = $uid > 0 ? user_load($uid) : null;
    if (!$u || empty($u['active'])) throw new CsError('Bitte anmelden.');
    return $u;
}
function cs_rate(int $uid): void { if (nw_rate_over('cs|' . $uid, 20)) throw new CsError('Zu viele Aktionen – bitte kurz warten.'); }
function cs_name(int $uid): string {
    if ($uid <= 0) return 'gelöschtes Konto';
    static $c = [];
    if (!isset($c[$uid])) { $st = site_db()->prepare('SELECT display_name, username FROM users WHERE id = ?'); $st->execute([$uid]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); $c[$uid] = $r ? (string)($r['display_name'] ?: $r['username']) : 'gelöschtes Konto'; }
    return $c[$uid];
}
function cs_row(?array $r): ?array {
    if (!$r) return null;
    foreach (['id', 'owner_id', 'terms_at', 'terms_version', 'created', 'updated'] as $k) $r[$k] = (int)$r[$k];
    return $r;
}
function cs_space(string $slug): ?array {
    if (!preg_match(CS_SLUG_RE, $slug)) return null;
    $st = cs_db()->prepare('SELECT * FROM cs_spaces WHERE slug = ?'); $st->execute([$slug]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return cs_row($r ?: null);
}
function cs_space_by_id(int $id): ?array {
    $st = cs_db()->prepare('SELECT * FROM cs_spaces WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return cs_row($r ?: null);
}
function cs_member(int $sid, int $uid): ?array {
    $st = cs_db()->prepare('SELECT * FROM cs_members WHERE space_id = ? AND user_id = ?'); $st->execute([$sid, $uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** Rang einer Person in GENAU diesem Raum (0 = keine Rolle). Rechte der Webseite zählen hier nicht. */
function cs_rank(array $s, int $uid): int {
    if ($uid <= 0) return 0;
    if ((int)$s['owner_id'] === $uid) return CS_RANK['owner'];
    $m = cs_member((int)$s['id'], $uid);
    return $m && $m['status'] === 'active' ? (CS_RANK[$m['role']] ?? 0) : 0;
}
function cs_role(array $s, int $uid): string {
    if ((int)$s['owner_id'] === $uid) return 'owner';
    $m = cs_member((int)$s['id'], $uid);
    if (!$m) return '';
    return $m['status'] === 'active' ? (string)$m['role'] : (string)$m['status'];
}
function cs_can(array $s, int $uid, string $cap): bool {
    if (!isset(CS_CAN[$cap])) return false;
    if ($s['status'] !== 'active' && !in_array($cap, ['export', 'delete'], true)) return false;   // gesperrt: nur noch Export/Löschen durch die Besitzer:in
    return cs_rank($s, $uid) >= CS_CAN[$cap];
}
/** zentrale Prüfung jeder Raum-Aktion */
function cs_need(array $s, int $uid, string $cap): void {
    if (cs_can($s, $uid, $cap)) return;
    if (function_exists('audit') && $uid > 0) audit('Aktion verweigert', 'Community-Raum #' . (int)$s['id'] . ': ' . $cap . ' ohne passende Rolle', 'warn', user_load($uid));
    if ($s['status'] !== 'active') throw new CsError('Dieser Raum ist gesperrt' . ($s['suspend_reason'] !== '' ? ' (' . $s['suspend_reason'] . ')' : '') . ' – die Besitzer:in kann nur noch exportieren oder löschen.');
    throw new CsError('Dafür fehlt dir in diesem Raum die passende Rolle.');
}
/** Ziel anfassen: nur wer echt darüber steht; die Besitzer:in und sich selbst nie */
function cs_need_touch(array $s, int $uid, int $target): void {
    if ($target === (int)$s['owner_id'] || $target === $uid) throw new CsError('Das geht bei dieser Person nicht.');
    $m = cs_member((int)$s['id'], $target);
    $rank = $m && $m['status'] === 'active' ? (CS_RANK[$m['role']] ?? 1) : 1;
    if (cs_rank($s, $uid) <= $rank) throw new CsError('Das darfst du nur bei Personen mit niedrigerer Rolle.');
}
function cs_log(array $s, int $actor, string $action, int $target = 0, string $detail = ''): void {
    cs_db()->prepare('INSERT INTO cs_log (space_id, ts, actor_id, action, target_id, detail) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([(int)$s['id'], time(), $actor, mb_substr($action, 0, 80), $target, cs_cut($detail, 400)]);
    if (random_int(1, 50) === 1) cs_db()->prepare('DELETE FROM cs_log WHERE ts < ?')->execute([time() - 400 * 86400]);
}
function cs_audit(array $s, int $actor, string $action, int $target = 0, string $detail = ''): void {
    cs_log($s, $actor, $action, $target, $detail);
    if ($action !== 'Auto-Moderation' && function_exists('audit')) audit('Community-Raum', '„' . mb_substr((string)$s['name'], 0, 40) . '“ (#' . (int)$s['id'] . ') · ' . $action . ($target ? ' · Konto #' . $target : '') . ($detail !== '' ? ' · ' . mb_substr($detail, 0, 160) : ''), 'info', $actor > 0 ? user_load($actor) : null);
}

// ---------- Räume ----------
function cs_validate(array $in, ?array $cur = null): array {
    $name = cs_line((string)($in['name'] ?? ($cur['name'] ?? '')), 60);
    if (mb_strlen($name) < 3) throw new CsError('Name: mindestens 3 Zeichen.');
    $descr = cs_cut((string)($in['descr'] ?? ($cur['descr'] ?? '')), 1500);
    $join = (string)($in['join_mode'] ?? ($cur['join_mode'] ?? 'apply'));
    if (!isset(CS_JOIN[$join])) throw new CsError('Unbekannte Beitritts-Art.');
    $vis = (string)($in['visibility'] ?? ($cur['visibility'] ?? 'public'));
    if (!isset(CS_VIS[$vis])) throw new CsError('Unbekannte Sichtbarkeit.');
    $grp = trim((string)($in['vrc_group'] ?? ($cur['vrc_group'] ?? '')));
    if ($grp !== '' && !preg_match('/^grp_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $grp)) throw new CsError('VRChat-Gruppe: bitte die Gruppen-ID (grp_…) angeben oder leer lassen.');
    $q = cs_line((string)($in['apply_question'] ?? ($cur['apply_question'] ?? '')), 200);
    return ['name' => $name, 'descr' => $descr, 'join_mode' => $join, 'visibility' => $vis, 'vrc_group' => strtolower($grp), 'apply_question' => $q];
}
function cs_create(int $uid, array $in): int {
    $u = cs_user_ok($uid); cs_rate($uid);
    $cfg = cs_settings();
    if (!$cfg['enabled']) throw new CsError('Der Dienst „Community-Räume“ ist auf dieser Webseite noch nicht eingeschaltet.');
    $t = strtotime((string)($u['created_at'] ?? '')) ?: time();
    if ((time() - $t) / 86400 < $cfg['min_age_days']) throw new CsError('Räume können Konten anlegen, die mindestens ' . $cfg['min_age_days'] . ' Tage alt sind.');
    if (empty($in['terms'])) throw new CsError('Bitte die Bedingungen bestätigen – ihr seid für Inhalte und Mitglieder-Daten eures Raums verantwortlich.');
    $db = cs_db();
    $own = $db->prepare('SELECT COUNT(*) AS n, MAX(created) AS last FROM cs_spaces WHERE owner_id = ?'); $own->execute([$uid]); $o = $own->fetch(PDO::FETCH_ASSOC); $own->closeCursor();
    if ((int)$o['n'] >= $cfg['max_per_user']) throw new CsError('Höchstens ' . $cfg['max_per_user'] . ' Räume je Konto.');
    if ((int)$o['last'] > time() - 86400) throw new CsError('Ein neuer Raum je 24 Stunden – bitte morgen wieder.');
    $slug = strtolower(trim((string)($in['slug'] ?? '')));
    if (!preg_match(CS_SLUG_RE, $slug)) throw new CsError('Kürzel: 3–32 Zeichen, nur a–z, 0–9 und Bindestrich, nicht mit Bindestrich beginnen.');
    if (in_array($slug, CS_RESERVED, true) && !roles_is_owner($u)) throw new CsError('Dieses Kürzel ist reserviert.');   // reservierte Kürzel (team, ghostnode …) darf nur die Besitzerin vergeben
    if (cs_space($slug)) throw new CsError('Dieses Kürzel ist schon vergeben.');
    $v = cs_validate($in);
    $now = time();
    $db->prepare('INSERT INTO cs_spaces (slug, name, descr, vrc_group, owner_id, join_mode, visibility, apply_question, status, terms_at, terms_version, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$slug, $v['name'], $v['descr'], $v['vrc_group'], $uid, $v['join_mode'], $v['visibility'], $v['apply_question'], 'active', $now, CS_TERMS_VERSION, $now, $now]);
    $id = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, ?, ?, ?)')->execute([$id, $uid, 'owner', 'active', $now]);
    cs_audit(cs_space_by_id($id), $uid, 'Raum angelegt', 0, $slug . ' · Bedingungen v' . CS_TERMS_VERSION . ' bestätigt');
    return $id;
}
function cs_update(int $uid, array $s, array $in): string {
    cs_rate($uid); cs_need($s, $uid, 'settings');
    $v = cs_validate($in, $s);
    cs_db()->prepare('UPDATE cs_spaces SET name = ?, descr = ?, vrc_group = ?, join_mode = ?, visibility = ?, apply_question = ?, updated = ? WHERE id = ?')
        ->execute([$v['name'], $v['descr'], $v['vrc_group'], $v['join_mode'], $v['visibility'], $v['apply_question'], time(), $s['id']]);
    cs_audit($s, $uid, 'Einstellungen', 0, 'Beitritt ' . $v['join_mode'] . ', ' . $v['visibility']);
    return 'Einstellungen gespeichert.';
}
function cs_rules_save(int $uid, array $s, string $rules): string {
    cs_rate($uid); cs_need($s, $uid, 'settings');
    $rules = cs_cut($rules, 8000);
    cs_db()->prepare('UPDATE cs_spaces SET rules = ?, updated = ? WHERE id = ?')->execute([$rules, time(), $s['id']]);
    cs_audit($s, $uid, 'Regeln geändert', 0, mb_strlen($rules) . ' Zeichen');
    return 'Regeln gespeichert.';
}
function cs_automod_save(int $uid, array $s, array $in): string {
    cs_rate($uid); cs_need($s, $uid, 'automod');
    $c = am_config_save((int)$s['id'], $in, $uid);
    cs_audit($s, $uid, 'Auto-Moderation eingestellt', 0, ($c['enabled'] ? 'an' : 'aus') . ', Meldeschwelle ' . $c['reports_n']);
    return 'Regeln der Auto-Moderation gespeichert.';
}

// ---------- Mitgliedschaft ----------
function cs_join(int $uid, array $s, string $application = ''): string {
    cs_user_ok($uid); cs_rate($uid);
    if ($s['status'] !== 'active') throw new CsError('Dieser Raum ist gesperrt.');
    $m = cs_member((int)$s['id'], $uid);
    if ($m && $m['status'] === 'banned') throw new CsError('Du bist in diesem Raum gesperrt' . ($m['reason'] !== '' ? ' (Grund: ' . $m['reason'] . ')' : '') . '.');
    if ($m && $m['status'] === 'active') throw new CsError('Du bist schon Mitglied.');
    if ($m && $m['status'] === 'pending') throw new CsError('Deine Anfrage liegt schon beim Team.');
    if ($s['join_mode'] === 'invite') throw new CsError('Diesem Raum trittst du nur mit einem Einladungslink bei.');
    cs_join_quota($uid);
    $now = time();
    if ($s['join_mode'] === 'open') {
        cs_db()->prepare('INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, ?, ?, ?)')->execute([$s['id'], $uid, 'member', 'active', $now]);
        cs_log($s, $uid, 'Beigetreten', $uid);
        return 'Willkommen – du bist jetzt Mitglied.';
    }
    $application = cs_cut($application, 1000);
    if (mb_strlen($application) < 10) throw new CsError('Bitte schreib ein paar Worte zu deiner Anfrage (mindestens 10 Zeichen).');
    cs_db()->prepare('INSERT INTO cs_members (space_id, user_id, role, status, joined, application) VALUES (?, ?, ?, ?, ?, ?)')->execute([$s['id'], $uid, 'member', 'pending', $now, $application]);
    cs_log($s, $uid, 'Beitritts-Anfrage', $uid);
    return 'Anfrage geschickt – das Team entscheidet.';
}
function cs_join_quota(int $uid): void {
    $st = cs_db()->prepare('SELECT COUNT(*) FROM cs_members WHERE user_id = ? AND joined > ?'); $st->execute([$uid, time() - 86400]);
    if ((int)$st->fetchColumn() >= 10) throw new CsError('Heute schon 10 Beitritte oder Anfragen – bitte morgen weiter.');
}
function cs_leave(int $uid, array $s): string {
    cs_rate($uid);
    if ((int)$s['owner_id'] === $uid) throw new CsError('Als Besitzer:in kannst du nicht austreten – übertrage den Raum zuerst oder lösche ihn.');
    $m = cs_member((int)$s['id'], $uid);
    if (!$m || $m['status'] === 'banned') throw new CsError('Du bist kein Mitglied.');
    cs_db()->prepare('DELETE FROM cs_members WHERE space_id = ? AND user_id = ?')->execute([$s['id'], $uid]);
    cs_log($s, $uid, $m['status'] === 'pending' ? 'Anfrage zurückgezogen' : 'Ausgetreten', $uid);
    return $m['status'] === 'pending' ? 'Anfrage zurückgezogen.' : 'Du bist ausgetreten.';
}
function cs_decide_application(int $uid, array $s, int $target, bool $accept, string $reason = ''): string {
    cs_rate($uid); cs_need($s, $uid, 'applications');
    $m = cs_member((int)$s['id'], $target);
    if (!$m || $m['status'] !== 'pending') throw new CsError('Keine offene Anfrage.');
    $reason = cs_line($reason, 300);
    if ($accept) cs_db()->prepare("UPDATE cs_members SET status = 'active', role = 'member', joined = ?, decided_by = ? WHERE space_id = ? AND user_id = ?")->execute([time(), $uid, $s['id'], $target]);
    else cs_db()->prepare('DELETE FROM cs_members WHERE space_id = ? AND user_id = ?')->execute([$s['id'], $target]);
    cs_audit($s, $uid, $accept ? 'Anfrage angenommen' : 'Anfrage abgelehnt', $target, $reason);
    return $accept ? 'Anfrage angenommen.' : 'Anfrage abgelehnt.';
}
function cs_set_role(int $uid, array $s, int $target, string $role): string {
    cs_rate($uid); cs_need($s, $uid, 'roles');
    if (!in_array($role, ['member', 'mod', 'admin'], true)) throw new CsError('Unbekannte Rolle.');
    cs_need_touch($s, $uid, $target);
    if (CS_RANK[$role] >= cs_rank($s, $uid)) throw new CsError('Du kannst nur Rollen unter deiner eigenen vergeben.');
    $m = cs_member((int)$s['id'], $target);
    if (!$m || $m['status'] !== 'active') throw new CsError('Nur aktive Mitglieder bekommen eine Rolle.');
    cs_db()->prepare('UPDATE cs_members SET role = ? WHERE space_id = ? AND user_id = ?')->execute([$role, $s['id'], $target]);
    cs_audit($s, $uid, 'Rolle', $target, CS_ROLES[$role]);
    return 'Rolle gesetzt: ' . CS_ROLES[$role] . '.';
}
function cs_kick(int $uid, array $s, int $target, string $reason): string {
    cs_rate($uid); cs_need($s, $uid, 'kick'); cs_need_touch($s, $uid, $target);
    $m = cs_member((int)$s['id'], $target);
    if (!$m || $m['status'] !== 'active') throw new CsError('Kein aktives Mitglied.');
    cs_db()->prepare('DELETE FROM cs_members WHERE space_id = ? AND user_id = ?')->execute([$s['id'], $target]);
    cs_audit($s, $uid, 'Entfernt', $target, cs_line($reason, 300));
    return 'Mitglied entfernt.';
}
function cs_ban(int $uid, array $s, int $target, string $reason): string {
    cs_rate($uid); cs_need($s, $uid, 'ban'); cs_need_touch($s, $uid, $target);
    $reason = cs_line($reason, 300);
    if (mb_strlen($reason) < 3) throw new CsError('Bitte einen Grund angeben – er steht im Protokoll und die Person sieht ihn.');
    if (!user_load($target)) throw new CsError('Unbekanntes Konto.');
    $db = cs_db();
    $db->prepare('DELETE FROM cs_members WHERE space_id = ? AND user_id = ?')->execute([$s['id'], $target]);
    $db->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined, reason, decided_by) VALUES (?, ?, 'member', 'banned', ?, ?, ?)")->execute([$s['id'], $target, time(), $reason, $uid]);
    cs_audit($s, $uid, 'Gesperrt', $target, $reason);
    return 'Person in diesem Raum gesperrt.';
}
function cs_unban(int $uid, array $s, int $target): string {
    cs_rate($uid); cs_need($s, $uid, 'ban');
    $m = cs_member((int)$s['id'], $target);
    if (!$m || $m['status'] !== 'banned') throw new CsError('Keine Sperre gefunden.');
    $by = (int)$m['decided_by'];
    if ($by > 0 && $by !== $uid && cs_rank($s, $uid) < cs_rank($s, $by)) throw new CsError('Diese Sperre kann nur aufheben, wer mindestens die Rolle der sperrenden Person hat.');
    cs_db()->prepare('DELETE FROM cs_members WHERE space_id = ? AND user_id = ?')->execute([$s['id'], $target]);
    cs_audit($s, $uid, 'Sperre aufgehoben', $target);
    return 'Sperre aufgehoben.';
}
function cs_transfer(int $uid, array $s, int $target): string {
    cs_rate($uid); cs_need($s, $uid, 'transfer');
    $m = cs_member((int)$s['id'], $target);
    if (!$m || $m['status'] !== 'active' || $m['role'] !== 'admin') throw new CsError('Übertragen geht nur an ein Mitglied mit der Rolle „Verwaltung“.');
    $db = cs_db();
    $db->prepare('UPDATE cs_spaces SET owner_id = ?, updated = ? WHERE id = ?')->execute([$target, time(), $s['id']]);
    $db->prepare("UPDATE cs_members SET role = 'owner' WHERE space_id = ? AND user_id = ?")->execute([$s['id'], $target]);
    $db->prepare("UPDATE cs_members SET role = 'admin' WHERE space_id = ? AND user_id = ?")->execute([$s['id'], $uid]);
    cs_audit($s, $uid, 'Raum übertragen', $target);
    return 'Raum übertragen – du bist jetzt „Verwaltung“.';
}

// ---------- Einladungslinks ----------
function cs_invite_new(int $uid, array $s, int $uses, int $days): string {
    cs_rate($uid); cs_need($s, $uid, 'invites');
    $db = cs_db();
    $n = $db->prepare('SELECT COUNT(*) FROM cs_invites WHERE space_id = ? AND (expires = 0 OR expires > ?) AND uses < max_uses'); $n->execute([$s['id'], time()]);
    if ((int)$n->fetchColumn() >= 20) throw new CsError('Höchstens 20 aktive Einladungslinks je Raum.');
    $uses = max(1, min(500, $uses)); $days = max(0, min(90, $days));
    $code = strtolower(substr(strtr(base64_encode(random_bytes(12)), '+/=', 'xyz'), 0, 14));
    $db->prepare('INSERT INTO cs_invites (code, space_id, created_by, max_uses, uses, expires, created) VALUES (?, ?, ?, ?, 0, ?, ?)')->execute([$code, $s['id'], $uid, $uses, $days ? time() + $days * 86400 : 0, time()]);
    cs_audit($s, $uid, 'Einladungslink', 0, $uses . '× · ' . ($days ? $days . ' Tage' : 'ohne Ablauf'));
    return $code;
}
function cs_invite_delete(int $uid, array $s, int $id): string {
    cs_rate($uid); cs_need($s, $uid, 'invites');
    $st = cs_db()->prepare('DELETE FROM cs_invites WHERE id = ? AND space_id = ?'); $st->execute([$id, $s['id']]);
    if (!$st->rowCount()) throw new CsError('Link nicht gefunden.');
    cs_audit($s, $uid, 'Einladungslink gelöscht', 0, '#' . $id);
    return 'Einladungslink gelöscht.';
}
function cs_invite_find(string $code): ?array {
    if (!preg_match('/^[a-z0-9]{14}$/', $code)) return null;
    $st = cs_db()->prepare('SELECT * FROM cs_invites WHERE code = ?'); $st->execute([$code]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r || ((int)$r['expires'] && (int)$r['expires'] < time()) || (int)$r['uses'] >= (int)$r['max_uses']) return null;
    return $r;
}
function cs_invite_accept(int $uid, string $code): array {
    cs_user_ok($uid); cs_rate($uid);
    $inv = cs_invite_find($code);
    if (!$inv) throw new CsError('Dieser Einladungslink ist ungültig, abgelaufen oder aufgebraucht.');
    $s = cs_space_by_id((int)$inv['space_id']);
    if (!$s || $s['status'] !== 'active') throw new CsError('Dieser Raum ist nicht verfügbar.');
    $m = cs_member((int)$s['id'], $uid);
    if ($m && $m['status'] === 'banned') throw new CsError('Du bist in diesem Raum gesperrt.');
    if ($m && $m['status'] === 'active') return [$s, 'Du bist schon Mitglied.'];
    cs_join_quota($uid);
    $db = cs_db();
    $db->prepare('UPDATE cs_invites SET uses = uses + 1 WHERE id = ? AND uses < max_uses')->execute([(int)$inv['id']]);
    $db->prepare('DELETE FROM cs_members WHERE space_id = ? AND user_id = ?')->execute([$s['id'], $uid]);
    $db->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined, via) VALUES (?, ?, 'member', 'active', ?, ?)")->execute([$s['id'], $uid, time(), 'invite#' . (int)$inv['id']]);
    cs_log($s, $uid, 'Beigetreten (Einladung)', $uid, '#' . (int)$inv['id']);
    return [$s, 'Willkommen – du bist jetzt Mitglied.'];
}

// ---------- Termine ----------
function cs_event_save(int $uid, array $s, array $in, int $id = 0): int {
    cs_rate($uid); cs_need($s, $uid, 'events');
    $title = cs_line((string)($in['title'] ?? ''), 100);
    if (mb_strlen($title) < 3) throw new CsError('Titel: mindestens 3 Zeichen.');
    $starts = strtotime((string)($in['starts'] ?? '')) ?: 0;
    if ($starts < time() - 86400 || $starts > time() + 400 * 86400) throw new CsError('Bitte einen Beginn in den nächsten 400 Tagen angeben.');
    $ends = trim((string)($in['ends'] ?? '')) !== '' ? (strtotime((string)$in['ends']) ?: 0) : 0;
    if ($ends && $ends <= $starts) throw new CsError('Das Ende muss nach dem Beginn liegen.');
    $vis = (string)($in['visibility'] ?? 'members');
    if (!isset(CS_EVIS[$vis])) $vis = 'members';
    $descr = cs_cut((string)($in['descr'] ?? ''), 2000); $loc = cs_line((string)($in['location'] ?? ''), 200);
    $db = cs_db();
    if ($id > 0) {
        $st = $db->prepare('UPDATE cs_events SET title = ?, descr = ?, starts = ?, ends = ?, location = ?, visibility = ?, updated = ? WHERE id = ? AND space_id = ?');
        $st->execute([$title, $descr, $starts, $ends, $loc, $vis, time(), $id, $s['id']]);
        if (!$st->rowCount() && !cs_event($s, $id)) throw new CsError('Termin nicht gefunden.');
    } else {
        $n = $db->prepare("SELECT COUNT(*) FROM cs_events WHERE space_id = ? AND starts > ? AND status = 'planned'"); $n->execute([$s['id'], time()]);
        if ((int)$n->fetchColumn() >= 100) throw new CsError('Höchstens 100 geplante Termine je Raum.');
        $db->prepare("INSERT INTO cs_events (space_id, title, descr, starts, ends, location, visibility, status, created_by, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?, 'planned', ?, ?, ?)")
            ->execute([$s['id'], $title, $descr, $starts, $ends, $loc, $vis, $uid, time(), time()]);
        $id = (int)$db->lastInsertId();
    }
    cs_audit($s, $uid, 'Termin gespeichert', 0, '#' . $id . ' ' . $title);
    return $id;
}
function cs_event(array $s, int $id): ?array {
    $st = cs_db()->prepare('SELECT * FROM cs_events WHERE id = ? AND space_id = ?'); $st->execute([$id, $s['id']]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
function cs_event_cancel(int $uid, array $s, int $id): string {
    cs_rate($uid); cs_need($s, $uid, 'events');
    $st = cs_db()->prepare("UPDATE cs_events SET status = 'cancelled', updated = ? WHERE id = ? AND space_id = ?"); $st->execute([time(), $id, $s['id']]);
    if (!$st->rowCount()) throw new CsError('Termin nicht gefunden.');
    cs_audit($s, $uid, 'Termin abgesagt', 0, '#' . $id);
    return 'Termin abgesagt.';
}
/** Termine für die betrachtende Person: Mitglieder alle, sonst nur öffentliche */
function cs_events(array $s, int $viewer, bool $past = false): array {
    $member = cs_rank($s, $viewer) >= 1 && $s['status'] === 'active';
    // nur Spalten mit Parametern vergleichen (SQLite bindet Parameter als Text; Spalten mit INTEGER-Affinität wandeln, Ausdrücke nicht)
    $sql = 'SELECT * FROM cs_events WHERE space_id = ? AND ' . ($past ? 'starts < ? AND starts > ?' : '(ends >= ? OR (ends = 0 AND starts >= ?))') . ($member ? '' : " AND visibility = 'public' AND status = 'planned'") . ' ORDER BY starts ' . ($past ? 'DESC' : 'ASC') . ' LIMIT 100';
    $st = cs_db()->prepare($sql); $st->execute($past ? [$s['id'], time() - 7200, 0] : [$s['id'], time(), time() - 7200]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------- Pinnwand (Beiträge + Kommentare, mit Auto-Moderation) ----------
function cs_post_create(int $uid, array $s, string $body, int $parent = 0): array {
    cs_user_ok($uid); cs_rate($uid); cs_need($s, $uid, 'post');
    $body = cs_cut($body, 2000);
    if (mb_strlen($body) < 2) throw new CsError('Bitte etwas schreiben.');
    $db = cs_db();
    if ($parent > 0) {
        $p = cs_post($parent);
        if (!$p || (int)$p['space_id'] !== (int)$s['id'] || (int)$p['parent_id'] !== 0 || $p['state'] !== 'visible') throw new CsError('Beitrag nicht gefunden.');
    }
    $h = $db->prepare('SELECT COUNT(*) FROM cs_posts WHERE space_id = ? AND user_id = ? AND created > ?'); $h->execute([$s['id'], $uid, time() - 3600]);
    if ((int)$h->fetchColumn() >= 30) throw new CsError('Höchstens 30 Beiträge je Stunde in diesem Raum.');
    $kind = $parent > 0 ? 'space_comment' : 'space_post';
    $v = am_evaluate((int)$s['id'], $kind, $uid, $body);
    $state = $v['action'] === 'hold' || $v['action'] === 'hide' ? 'held' : 'visible';
    $db->prepare('INSERT INTO cs_posts (space_id, user_id, parent_id, body, state, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$s['id'], $uid, $parent, $body, $state, time(), time()]);
    $id = (int)$db->lastInsertId();
    am_enqueue((int)$s['id'], $kind, $id, $uid, $v, $body);
    return ['id' => $id, 'state' => $state, 'action' => $v['action'], 'reason' => implode(', ', array_map(fn($k) => AM_REASONS[$k] ?? $k, $v['reasons']))];
}
function cs_post(int $id): ?array {
    $st = cs_db()->prepare('SELECT * FROM cs_posts WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** von der Auto-Moderation/Prüfung gesetzt – nie löschen */
function cs_post_state(int $id, string $state): void {
    cs_db()->prepare('UPDATE cs_posts SET state = ?, updated = ? WHERE id = ?')->execute([$state, time(), $id]);
}
function cs_post_delete_own(int $uid, int $id): string {
    cs_rate($uid);
    $p = cs_post($id);
    if (!$p || (int)$p['user_id'] !== $uid) throw new CsError('Beitrag nicht gefunden.');
    $db = cs_db();
    $kids = $db->prepare('SELECT id FROM cs_posts WHERE parent_id = ?'); $kids->execute([$id]);
    foreach (array_merge([$id], array_map('intval', $kids->fetchAll(PDO::FETCH_COLUMN))) as $pid) { am_content_gone($pid === $id && !(int)$p['parent_id'] ? 'space_post' : 'space_comment', $pid); }
    $db->prepare('DELETE FROM cs_posts WHERE id = ? OR parent_id = ?')->execute([$id, $id]);
    return 'Beitrag gelöscht.';
}
/** menschliche Moderation: ausblenden/wieder zeigen mit Grund (kein Löschen fremder Beiträge) */
function cs_post_mod(int $uid, array $s, int $id, string $do, string $reason): string {
    cs_rate($uid); cs_need($s, $uid, 'posts_mod');
    $p = cs_post($id);
    if (!$p || (int)$p['space_id'] !== (int)$s['id']) throw new CsError('Beitrag nicht gefunden.');
    if ((int)$p['user_id'] !== $uid) cs_need_touch($s, $uid, (int)$p['user_id']);
    $reason = cs_line($reason, 300);
    if ($do === 'hide') {
        if (mb_strlen($reason) < 3) throw new CsError('Bitte einen Grund angeben – die Person sieht ihn.');
        cs_db()->prepare("UPDATE cs_posts SET state = 'rejected', mod_note = ?, updated = ? WHERE id = ?")->execute([$reason, time(), $id]);
        $kind = (int)$p['parent_id'] ? 'space_comment' : 'space_post';
        $qid = am_enqueue((int)$s['id'], $kind, $id, (int)$p['user_id'], ['action' => 'hide', 'reasons' => [], 'detail' => 'vom Team ausgeblendet'], (string)$p['body']);
        am_db()->prepare("UPDATE am_queue SET status = 'rejected', decided = ?, decided_by = ?, decision = ?, seen = 0 WHERE id = ?")->execute([time(), $uid, $reason, $qid]);
        cs_audit($s, $uid, 'Beitrag ausgeblendet', (int)$p['user_id'], '#' . $id . ' ' . $reason);
        return 'Beitrag ausgeblendet – die Person sieht den Grund und kann Einspruch einlegen.';
    }
    if ($do === 'show') {
        cs_db()->prepare("UPDATE cs_posts SET state = 'visible', mod_note = '', updated = ? WHERE id = ?")->execute([time(), $id]);
        am_db()->prepare("UPDATE am_queue SET status = 'approved', decided = ?, decided_by = ?, decision = ?, seen = 0 WHERE kind IN ('space_post', 'space_comment') AND ref = ? AND status <> 'approved'")->execute([time(), $uid, $reason !== '' ? $reason : 'wieder sichtbar', $id]);
        cs_audit($s, $uid, 'Beitrag wieder sichtbar', (int)$p['user_id'], '#' . $id);
        return 'Beitrag ist wieder sichtbar.';
    }
    throw new CsError('Unbekannte Aktion.');
}
function cs_post_report(int $uid, array $s, int $id, string $reason): string {
    cs_rate($uid); cs_need($s, $uid, 'board');
    $p = cs_post($id);
    if (!$p || (int)$p['space_id'] !== (int)$s['id'] || $p['state'] !== 'visible') throw new CsError('Beitrag nicht gefunden.');
    try { $r = am_report((int)$s['id'], (int)$p['parent_id'] ? 'space_comment' : 'space_post', $id, $uid, $reason, (int)$p['user_id'], (string)$p['body']); }
    catch (AmError $e) { throw new CsError($e->getMessage()); }
    return $r['action'] === 'hide' ? 'Danke – der Beitrag ist bis zur Prüfung ausgeblendet.' : 'Danke – das Team schaut sich das an.';
}
/** Pinnwand für die betrachtende Person: sichtbare Beiträge + eigene verborgene (mit Hinweis) */
function cs_board(array $s, int $viewer, int $limit = 50): array {
    cs_need($s, $viewer, 'board');
    $db = cs_db();
    $st = $db->prepare("SELECT * FROM cs_posts WHERE space_id = ? AND parent_id = 0 AND (state = 'visible' OR user_id = ?) ORDER BY id DESC LIMIT " . max(1, min(200, $limit)));
    $st->execute([$s['id'], $viewer]);
    $posts = $st->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($posts as $p) {
        $c = $db->prepare("SELECT * FROM cs_posts WHERE parent_id = ? AND (state = 'visible' OR user_id = ?) ORDER BY id LIMIT 100"); $c->execute([(int)$p['id'], $viewer]);
        $out[] = cs_post_out($p, $viewer) + ['comments' => array_map(fn($x) => cs_post_out($x, $viewer), $c->fetchAll(PDO::FETCH_ASSOC))];
    }
    return $out;
}
function cs_post_out(array $p, int $viewer): array {
    $own = (int)$p['user_id'] === $viewer; $weg = (int)$p['user_id'] === 0 && (string)$p['body'] === '';   // Platzhalter eines gelöschten Kontos (cs_delete_user)
    $n = $own && $p['state'] !== 'visible' ? am_notice_for((int)$p['parent_id'] ? 'space_comment' : 'space_post', (int)$p['id'], $viewer) : null;
    return ['id' => (int)$p['id'], 'user_id' => (int)$p['user_id'], 'author' => cs_name((int)$p['user_id']), 'body' => $weg ? 'Beitrag gelöscht' : (string)$p['body'], 'gone' => $weg, 'state' => (string)$p['state'], 'created' => (int)$p['created'], 'own' => $own,
        'notice' => $n ? $n['text'] : ($own && $p['state'] === 'held' ? 'wartet auf Prüfung' : '')];
}

// ---------- Listen ----------
function cs_members_list(array $s, int $viewer): array {
    cs_need($s, $viewer, 'members');
    $staff = cs_can($s, $viewer, 'applications');
    $st = cs_db()->prepare('SELECT * FROM cs_members WHERE space_id = ? ' . ($staff ? '' : "AND status = 'active' ") . "ORDER BY CASE role WHEN 'owner' THEN 0 WHEN 'admin' THEN 1 WHEN 'mod' THEN 2 ELSE 3 END, joined LIMIT 2000");
    $st->execute([$s['id']]);
    $my = cs_rank($s, $viewer); $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $uid = (int)$m['user_id']; $role = $uid === (int)$s['owner_id'] ? 'owner' : (string)$m['role'];
        $rank = $m['status'] === 'active' ? (CS_RANK[$role] ?? 1) : 1;
        $touch = $uid !== (int)$s['owner_id'] && $uid !== $viewer && $my > $rank;
        $row = ['user_id' => $uid, 'name' => cs_name($uid), 'role' => $role, 'role_label' => CS_ROLES[$role] ?? $role, 'status' => (string)$m['status'], 'joined' => (int)$m['joined']];
        if ($staff) {
            $row['application'] = $m['status'] === 'pending' ? (string)$m['application'] : '';
            $row['reason'] = $m['status'] === 'banned' ? (string)$m['reason'] : '';
            $row['can'] = ['kick' => $touch && $m['status'] === 'active', 'ban' => $touch && $m['status'] !== 'banned', 'unban' => $m['status'] === 'banned',
                'roles' => $touch && $m['status'] === 'active' && $my >= CS_CAN['roles'] ? array_values(array_filter(['member', 'mod', 'admin'], fn($r) => CS_RANK[$r] < $my)) : [],
                'transfer' => $my === CS_RANK['owner'] && $role === 'admin' && $m['status'] === 'active'];
        }
        $out[] = $row;
    }
    return $out;
}
function cs_log_list(array $s, int $viewer, int $limit = 200): array {
    cs_need($s, $viewer, 'log');
    $st = cs_db()->prepare('SELECT * FROM cs_log WHERE space_id = ? ORDER BY id DESC LIMIT ' . max(1, min(1000, $limit))); $st->execute([$s['id']]);
    return array_map(fn($r) => ['ts' => (int)$r['ts'], 'actor' => cs_name((int)$r['actor_id']), 'action' => (string)$r['action'], 'target' => (int)$r['target_id'] ? cs_name((int)$r['target_id']) : '', 'detail' => (string)$r['detail']], $st->fetchAll(PDO::FETCH_ASSOC));
}
function cs_invites(array $s, int $viewer): array {
    cs_need($s, $viewer, 'invites');
    $st = cs_db()->prepare('SELECT * FROM cs_invites WHERE space_id = ? ORDER BY id DESC LIMIT 100'); $st->execute([$s['id']]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function cs_member_count(array $s): int {
    $st = cs_db()->prepare("SELECT COUNT(*) FROM cs_members WHERE space_id = ? AND status = 'active'"); $st->execute([$s['id']]);
    return (int)$st->fetchColumn();
}
function cs_list_public(string $q = '', int $limit = 100): array {
    $sql = "SELECT * FROM cs_spaces WHERE visibility = 'public' AND status = 'active'" . ($q !== '' ? ' AND (name LIKE ? OR descr LIKE ?)' : '') . ' ORDER BY updated DESC LIMIT ' . max(1, min(300, $limit));
    $st = cs_db()->prepare($sql); $st->execute($q !== '' ? ['%' . $q . '%', '%' . $q . '%'] : []);
    return array_map('cs_row', $st->fetchAll(PDO::FETCH_ASSOC));
}
function cs_list_mine(int $uid): array {
    if ($uid <= 0) return [];
    $st = cs_db()->prepare('SELECT s.*, m.role AS my_role, m.status AS my_status FROM cs_spaces s JOIN cs_members m ON m.space_id = s.id WHERE m.user_id = ? ORDER BY s.name');
    $st->execute([$uid]);
    return array_map('cs_row', $st->fetchAll(PDO::FETCH_ASSOC));
}

// ---------- Daten der Community: Export / Löschen ----------
function cs_export(int $uid, array $s): array {
    cs_need($s, $uid, 'export');
    $db = cs_db(); $sid = (int)$s['id'];
    $q = function (string $sql) use ($db, $sid) { $st = $db->prepare($sql); $st->execute([$sid]); return $st->fetchAll(PDO::FETCH_ASSOC); };
    $members = array_map(fn($m) => $m + ['name' => cs_name((int)$m['user_id'])], $q('SELECT * FROM cs_members WHERE space_id = ? ORDER BY joined'));
    $out = ['exported' => date('c'), 'format' => 'ghostnode-community-space-1', 'space' => $s, 'members' => $members, 'events' => $q('SELECT * FROM cs_events WHERE space_id = ? ORDER BY starts'),
        'posts' => $q('SELECT * FROM cs_posts WHERE space_id = ? ORDER BY id'), 'invites' => $q('SELECT * FROM cs_invites WHERE space_id = ? ORDER BY id'),
        'log' => $q('SELECT * FROM cs_log WHERE space_id = ? ORDER BY id'), 'automod' => am_scope_export($sid),
        'note' => 'Export aller Daten des Community-Raums für die Besitzer:in. Konten werden über ihre Nummer und den Anzeigenamen genannt; Passwörter, E-Mail-Adressen und Sitzungen gehören nicht dazu.'];
    cs_audit($s, $uid, 'Daten exportiert');
    return $out;
}
function cs_delete(int $uid, array $s, string $confirm): void {
    cs_need($s, $uid, 'delete');
    if (strtolower(trim($confirm)) !== $s['slug']) throw new CsError('Zur Bestätigung das Kürzel des Raums eintippen.');
    cs_purge($s);
    if (function_exists('audit')) audit('Community-Raum gelöscht', '„' . mb_substr((string)$s['name'], 0, 40) . '“ (#' . (int)$s['id'] . ', ' . $s['slug'] . ') von der Besitzer:in mit allen Daten', 'warn', user_load($uid));
}
function cs_purge(array $s): void {
    $db = cs_db(); $sid = (int)$s['id'];
    foreach (['cs_members', 'cs_events', 'cs_invites', 'cs_log', 'cs_posts', 'cs_reports'] as $t) $db->prepare('DELETE FROM ' . $t . ' WHERE space_id = ?')->execute([$sid]);
    am_scope_delete($sid);
    try { require_once __DIR__ . '/rooms.php'; rm_space_gone($sid); } catch (Throwable $e) { error_log('spaces: Chaträume ' . $e->getMessage()); }   // 9.5: Kanäle, Rollen, Nachrichten des Servers
    $db->prepare('DELETE FROM cs_spaces WHERE id = ?')->execute([$sid]);
}

// ---------- Missbrauch melden / Plattform (Recht spaces.manage) ----------
function cs_platform_report(int $uid, array $s, string $reason, string $note): string {
    cs_user_ok($uid); cs_rate($uid);
    if (!isset(CS_PLATFORM_REASONS[$reason])) throw new CsError('Bitte einen Grund wählen.');
    $note = cs_cut($note, 1000);
    cs_db()->prepare('INSERT OR REPLACE INTO cs_reports (space_id, user_id, reason, note, status, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$s['id'], $uid, $reason, $note, 'open', time()]);
    return 'Danke – das GhostNode-Team prüft die Meldung.';
}
function cs_need_platform(array $u): void {
    if (!am_user_perm($u, 'spaces.manage')) throw new CsError('Dafür fehlt das Recht „' . (PERMISSIONS['spaces.manage'][0] ?? 'spaces.manage') . '“.');
}
function cs_platform_suspend(array $u, int $sid, bool $on, string $reason): string {
    cs_need_platform($u);
    $s = cs_space_by_id($sid);
    if (!$s) throw new CsError('Raum nicht gefunden.');
    $reason = cs_line($reason, 300);
    if ($on && mb_strlen($reason) < 3) throw new CsError('Bitte einen Grund angeben – die Besitzer:in sieht ihn.');
    cs_db()->prepare('UPDATE cs_spaces SET status = ?, suspend_reason = ?, updated = ? WHERE id = ?')->execute([$on ? 'suspended' : 'active', $on ? $reason : '', time(), $sid]);
    cs_log($s, (int)$u['id'], $on ? 'Von GhostNode gesperrt' : 'Von GhostNode entsperrt', 0, $reason);
    audit($on ? 'Community-Raum gesperrt' : 'Community-Raum entsperrt', '„' . $s['name'] . '“ (#' . $sid . ')' . ($reason !== '' ? ' · ' . $reason : ''), 'warn', $u);
    return $on ? 'Raum gesperrt.' : 'Raum entsperrt.';
}
function cs_platform_report_done(array $u, int $id): string {
    cs_need_platform($u);
    $st = cs_db()->prepare("UPDATE cs_reports SET status = 'done' WHERE id = ?"); $st->execute([$id]);
    if (!$st->rowCount()) throw new CsError('Meldung nicht gefunden.');
    audit('Community-Raum: Meldung erledigt', '#' . $id, 'info', $u);
    return 'Meldung erledigt.';
}
/** Übersicht für die Plattform – nur Eckdaten, keine Inhalte der Räume */
function cs_platform_overview(array $u): array {
    cs_need_platform($u);
    $db = cs_db();
    $sp = $db->query('SELECT s.id, s.slug, s.name, s.owner_id, s.status, s.suspend_reason, s.visibility, s.join_mode, s.created, (SELECT COUNT(*) FROM cs_members m WHERE m.space_id = s.id AND m.status = \'active\') AS members FROM cs_spaces s ORDER BY s.created DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
    $rp = $db->query("SELECT r.*, s.name AS space_name, s.slug FROM cs_reports r JOIN cs_spaces s ON s.id = r.space_id WHERE r.status = 'open' ORDER BY r.id DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    return ['spaces' => array_map(fn($x) => $x + ['owner' => cs_name((int)$x['owner_id'])], $sp), 'reports' => $rp];
}

// ---------- Datenschutz der einzelnen Person ----------
function cs_export_user(int $uid): array {
    $db = cs_db();
    $m = $db->prepare('SELECT s.slug, s.name, m.role, m.status, m.joined, m.application, m.reason FROM cs_members m JOIN cs_spaces s ON s.id = m.space_id WHERE m.user_id = ?'); $m->execute([$uid]);
    $p = $db->prepare('SELECT p.id, s.slug, p.parent_id, p.body, p.state, p.mod_note, p.created FROM cs_posts p JOIN cs_spaces s ON s.id = p.space_id WHERE p.user_id = ? ORDER BY p.id'); $p->execute([$uid]);
    $o = $db->prepare('SELECT slug, name, created FROM cs_spaces WHERE owner_id = ?'); $o->execute([$uid]);
    $r = $db->prepare('SELECT space_id, reason, note, created FROM cs_reports WHERE user_id = ?'); $r->execute([$uid]);
    return ['owned_spaces' => $o->fetchAll(PDO::FETCH_ASSOC), 'memberships' => $m->fetchAll(PDO::FETCH_ASSOC), 'posts' => $p->fetchAll(PDO::FETCH_ASSOC), 'platform_reports' => $r->fetchAll(PDO::FETCH_ASSOC),
        'note' => 'Den vollständigen Export eines eigenen Raums gibt es im Raum unter „Daten“.'];
}
/** Konto gelöscht: Mitgliedschaften + eigene Beiträge weg, Protokoll anonymisiert; eigene Räume gehen an das ranghöchste aktive Mitglied
 *  (Verwaltung vor Moderation vor Mitglied, sonst am längsten dabei; gesperrte/abgeschaltete Konten nur, wenn sonst niemand da ist) – gelöscht wird nur ein Raum ohne weitere Mitglieder */
function cs_delete_user(int $uid): array {
    $db = cs_db(); $moved = 0; $deleted = 0;
    $o = $db->prepare('SELECT * FROM cs_spaces WHERE owner_id = ?'); $o->execute([$uid]);
    foreach (array_map('cs_row', $o->fetchAll(PDO::FETCH_ASSOC)) as $s) {
        $a = $db->prepare("SELECT m.user_id FROM cs_members m JOIN users u ON u.id = m.user_id WHERE m.space_id = ? AND m.status = 'active' AND m.user_id <> ?
            ORDER BY u.active DESC, CASE m.role WHEN 'admin' THEN 0 WHEN 'mod' THEN 1 ELSE 2 END, m.joined, m.user_id LIMIT 1"); $a->execute([$s['id'], $uid]);
        $next = (int)$a->fetchColumn(); $a->closeCursor();
        if ($next > 0) {
            $db->prepare('UPDATE cs_spaces SET owner_id = ?, updated = ? WHERE id = ?')->execute([$next, time(), $s['id']]);
            $db->prepare("UPDATE cs_members SET role = 'owner' WHERE space_id = ? AND user_id = ?")->execute([$s['id'], $next]);
            cs_log($s, 0, 'Raum übertragen (Konto der Besitzer:in gelöscht)', $next); $moved++;
        } else { cs_purge($s); $deleted++; }
    }
    // Eigene Beiträge weg; hängen Antworten anderer daran, bleiben diese und der Beitrag wird ein leerer Platzhalter ohne Personenbezug
    $p = $db->prepare('SELECT id, parent_id FROM cs_posts WHERE user_id = ? ORDER BY parent_id DESC, id DESC'); $p->execute([$uid]);
    foreach ($p->fetchAll(PDO::FETCH_ASSOC) as $x) {
        am_content_gone((int)$x['parent_id'] ? 'space_comment' : 'space_post', (int)$x['id']);
        $k = $db->prepare('SELECT COUNT(*) FROM cs_posts WHERE parent_id = ? AND user_id <> ?'); $k->execute([(int)$x['id'], $uid]); $others = (int)$k->fetchColumn(); $k->closeCursor();
        if ($others) $db->prepare("UPDATE cs_posts SET user_id = 0, body = '', mod_note = '', updated = ? WHERE id = ?")->execute([time(), (int)$x['id']]);
        else $db->prepare('DELETE FROM cs_posts WHERE id = ?')->execute([(int)$x['id']]);
    }
    foreach (['DELETE FROM cs_members WHERE user_id = ?', 'DELETE FROM cs_reports WHERE user_id = ?', 'UPDATE cs_log SET actor_id = 0 WHERE actor_id = ?', 'UPDATE cs_log SET target_id = 0 WHERE target_id = ?',
        'UPDATE cs_members SET decided_by = 0 WHERE decided_by = ?', 'UPDATE cs_invites SET created_by = 0 WHERE created_by = ?', 'UPDATE cs_events SET created_by = 0 WHERE created_by = ?'] as $q) $db->prepare($q)->execute([$uid]);
    return ['moved' => $moved, 'deleted' => $deleted];
}
