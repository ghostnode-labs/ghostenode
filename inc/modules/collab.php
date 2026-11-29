<?php
/**
 * 9.3 Kollaborations-Suche – Leute für Projekte finden (collab.php).
 *
 *  - Gesuche von angemeldeten Konten: Titel, gesuchte Rollen (Modelling, Rigging, Scripting, Welten-Bau, Kunst, Musik, Testen …),
 *    Beschreibung, Zeitraum, Vergütung. Liste mit Filtern (Rolle, Vergütung, Suche, Sortierung) – auch für Gäste lesbar.
 *  - Kontakt: Die Webseite hat keinen eigenen Klartext-Chat für Webseiten-Konten (der Nexus-Chat ist Ende-zu-Ende in der App).
 *    Deshalb Kontaktanfrage: Interessierte schreiben eine kurze Nachricht + wie man sie erreicht; erst wenn die Person, die das
 *    Gesuch erstellt hat, annimmt, sehen BEIDE den Kontakt der anderen Seite. Abgelehnte Anfragen zeigen nichts.
 *  - Ablauf nach 60 Tagen (Status „abgelaufen“, Aufgabe „collab“); verlängern setzt wieder 60 Tage. Schließen jederzeit.
 *  - Melden (Spam, 18+, Betrug, Sonstiges) → Warteschlange im Admin (Recht „collab.moderate“). Ab 3 offenen Meldungen wird das
 *    Gesuch bis zur Prüfung ausgeblendet. Wortfilter der Community (Einstellung „community_wordfilter“) → erst nach Prüfung sichtbar.
 *  - Keine 18+-Inhalte: die Kollab-Suche ist bewusst SFW (Hinweis im Formular, Meldegrund „18+“ blendet nach Prüfung aus).
 *  - Ratenbegrenzung: je Konto 3 Aktionen/Minute, höchstens 3 neue Gesuche je 24 Std., 5 offene Gesuche, 10 Kontaktanfragen je 24 Std.
 *  - Datensparsam: gespeichert werden nur Konto-ID, Texte und Zeitpunkte; geschlossene/abgelaufene Gesuche werden nach 90 Tagen
 *    mit Anfragen und Meldungen gelöscht, abgelehnte Anfragen nach 30 Tagen. Export/Löschen über das Datenschutz-Center (me.php).
 *
 * Tabellen in der Site-Datenbank (SQLite oder MySQL über die Db-Übersetzung); Einrichtung/Migration über cb_schema().
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over (Bremse je Minute)

const CB_SCHEMA = '1';
const CB_DAYS = 60;            // Gesuche laufen nach 60 Tagen ab
const CB_KEEP_DAYS = 90;       // geschlossene/abgelaufene Gesuche danach löschen
const CB_MAX_OPEN = 5;         // offene Gesuche je Konto
const CB_MAX_NEW_DAY = 3;      // neue Gesuche je 24 Std.
const CB_MAX_REQ_DAY = 10;     // Kontaktanfragen je 24 Std.
const CB_AUTOHIDE = 3;         // offene Meldungen bis zum automatischen Ausblenden
const CB_ROLES = [
    'modeller' => '🧊 3D-Modelling', 'rigger' => '🦴 Rigging', 'scripter' => '💻 Scripting (Udon/C#)', 'world' => '🌍 Welten-Bau',
    'artist' => '🎨 Kunst & Texturen', 'musician' => '🎵 Musik & Sound', 'tester' => '🧪 Testen', 'other' => '✨ Sonstiges',
];
const CB_TIMES = ['asap' => 'so bald wie möglich', 'week' => 'in den nächsten Tagen', 'month' => 'innerhalb eines Monats', 'quarter' => 'in den nächsten 3 Monaten', 'open' => 'ohne festen Zeitraum'];
const CB_COMP = ['free' => 'unbezahlt / Hobby', 'paid' => 'bezahlt', 'trade' => 'Tausch / Gegenleistung'];
const CB_REPORT = ['spam' => 'Spam / Werbung', 'nsfw' => '18+-Inhalt', 'scam' => 'Betrug / unseriös', 'other' => 'Sonstiges'];
const CB_STATUS = ['open' => 'offen', 'review' => 'wird geprüft', 'closed' => 'geschlossen', 'expired' => 'abgelaufen', 'hidden' => 'ausgeblendet'];

class CbError extends RuntimeException {}

function cb_db(): PDO { cb_schema(); return site_db(); }

function cb_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('collab_schema', '0') === CB_SCHEMA && in_array('collab_posts', db_tables($db), true)) return;
    // Migration 1
    $db->exec("CREATE TABLE IF NOT EXISTS collab_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, title TEXT NOT NULL, roles TEXT NOT NULL DEFAULT '',
        descr TEXT NOT NULL DEFAULT '', timeframe TEXT NOT NULL DEFAULT 'open', comp TEXT NOT NULL DEFAULT 'free', contact TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'open', mod_note TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, expires INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_collab_posts_st ON collab_posts (status, expires)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_collab_posts_user ON collab_posts (user_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS collab_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, user_id INTEGER NOT NULL, message TEXT NOT NULL DEFAULT '',
        contact TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'pending', created INTEGER NOT NULL DEFAULT 0, decided INTEGER NOT NULL DEFAULT 0, UNIQUE (post_id, user_id))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_collab_req_user ON collab_requests (user_id)');
    $db->exec("CREATE TABLE IF NOT EXISTS collab_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, user_id INTEGER NOT NULL, reason TEXT NOT NULL DEFAULT 'other',
        note TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'open', created INTEGER NOT NULL DEFAULT 0, UNIQUE (post_id, user_id))");
    set_setting('collab_schema', CB_SCHEMA);
}

// ---------- Hilfen ----------
function cb_cut(string $s, int $n): string {
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $s);
    return trim(mb_substr(trim((string)preg_replace("/\n{3,}/", "\n\n", $s)), 0, $n));
}
function cb_line(string $s, int $n): string { return cb_cut(str_replace("\n", ' ', $s), $n); }
/** Wortfilter der Community (gleiche Liste wie die Clubs): auch „w.o.r.t“ */
function cb_filtered(string $text): bool {
    $words = array_filter(array_map(fn($w) => mb_strtolower(trim($w)), explode(',', (string)setting('community_wordfilter', ''))), fn($w) => mb_strlen($w) >= 2);
    if (!$words) return false;
    $t = mb_strtolower($text); $sq = (string)preg_replace('/[\s._*\-]+/u', '', $t);
    foreach ($words as $w) if (str_contains($t, $w) || str_contains($sq, (string)preg_replace('/\s+/u', '', $w))) return true;
    return false;
}
function cb_user_ok(int $uid): array {
    $u = $uid > 0 ? user_load($uid) : null;
    if (!$u || empty($u['active'])) throw new CbError('Bitte anmelden.');
    return $u;
}
function cb_rate(int $uid): void { if (nw_rate_over('cb|' . $uid, 6)) throw new CbError('Zu viele Aktionen – bitte kurz warten.'); }
function cb_names(array $uids): array {
    $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
    if (!$uids) return [];
    $st = site_db()->prepare('SELECT id, display_name, username FROM users WHERE id IN (' . implode(',', array_fill(0, count($uids), '?')) . ')');
    $st->execute($uids);
    $o = [];
    foreach ($st->fetchAll() as $r) $o[(int)$r['id']] = (string)($r['display_name'] !== '' ? $r['display_name'] : $r['username']);
    return $o;
}
function cb_row(int $id): ?array {
    $st = cb_db()->prepare('SELECT * FROM collab_posts WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}
/** Status, wie er gerade gilt (abgelaufen auch vor dem nächsten Aufgabenlauf) */
function cb_status(array $p, ?int $now = null): string {
    $now = $now ?? time();
    return $p['status'] === 'open' && (int)$p['expires'] > 0 && (int)$p['expires'] <= $now ? 'expired' : (string)$p['status'];
}
function cb_roles_of(array $p): array { return array_values(array_intersect(array_keys(CB_ROLES), explode(',', (string)$p['roles']))); }
/** Öffentliche Sicht auf ein Gesuch (ohne Kontakt, ohne Moderationsnotiz) */
function cb_pub(array $p, array $names = []): array {
    return ['id' => (int)$p['id'], 'title' => (string)$p['title'], 'roles' => cb_roles_of($p), 'descr' => (string)$p['descr'], 'timeframe' => (string)$p['timeframe'],
        'comp' => (string)$p['comp'], 'status' => cb_status($p), 'author' => (string)($names[(int)$p['user_id']] ?? ''), 'created' => (int)$p['created'], 'expires' => (int)$p['expires']];
}

// ---------- Gesuche ----------
function cb_clean(array $in): array {
    $title = cb_line((string)($in['title'] ?? ''), 80);
    if (mb_strlen($title) < 5) throw new CbError('Titel: mindestens 5 Zeichen.');
    $roles = array_values(array_intersect(array_keys(CB_ROLES), array_map('strval', (array)($in['roles'] ?? []))));
    if (!$roles) throw new CbError('Bitte mindestens eine gesuchte Rolle wählen.');
    $descr = cb_cut((string)($in['descr'] ?? ''), 3000);
    if (mb_strlen($descr) < 20) throw new CbError('Beschreibung: mindestens 20 Zeichen – worum geht es, was wird gebraucht?');
    $tf = (string)($in['timeframe'] ?? 'open'); $comp = (string)($in['comp'] ?? 'free');
    return ['title' => $title, 'roles' => implode(',', $roles), 'descr' => $descr, 'timeframe' => isset(CB_TIMES[$tf]) ? $tf : 'open',
        'comp' => isset(CB_COMP[$comp]) ? $comp : 'free', 'contact' => cb_line((string)($in['contact'] ?? ''), 200)];
}
function cb_create(int $uid, array $in, ?int $now = null): int {
    $now = $now ?? time();
    cb_user_ok($uid); cb_rate($uid);
    $d = cb_clean($in);
    $db = cb_db();
    $q = $db->prepare('SELECT COUNT(*) FROM collab_posts WHERE user_id = ? AND created > ?'); $q->execute([$uid, $now - 86400]);
    if ((int)$q->fetchColumn() >= CB_MAX_NEW_DAY) throw new CbError('Höchstens ' . CB_MAX_NEW_DAY . ' neue Gesuche in 24 Stunden.');
    $q = $db->prepare("SELECT COUNT(*) FROM collab_posts WHERE user_id = ? AND status IN ('open', 'review') AND expires > ?"); $q->execute([$uid, $now]);
    if ((int)$q->fetchColumn() >= CB_MAX_OPEN) throw new CbError('Du hast schon ' . CB_MAX_OPEN . ' offene Gesuche – schließe erst eines.');
    $status = cb_filtered($d['title'] . "\n" . $d['descr']) ? 'review' : 'open';
    $db->prepare('INSERT INTO collab_posts (user_id, title, roles, descr, timeframe, comp, contact, status, created, updated, expires) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$uid, $d['title'], $d['roles'], $d['descr'], $d['timeframe'], $d['comp'], $d['contact'], $status, $now, $now, $now + CB_DAYS * 86400]);
    return (int)$db->lastInsertId();
}
/** eigenes Gesuch holen (wirft, wenn fremd) */
function cb_own(int $uid, int $id): array {
    $p = cb_row($id);
    if (!$p || (int)$p['user_id'] !== $uid) throw new CbError('Gesuch nicht gefunden.');
    return $p;
}
function cb_update(int $uid, int $id, array $in): void {
    cb_user_ok($uid); cb_rate($uid);
    $p = cb_own($uid, $id);
    if ($p['status'] === 'hidden') throw new CbError('Dieses Gesuch wurde von der Moderation ausgeblendet und kann nicht mehr bearbeitet werden.');
    $d = cb_clean($in);
    $status = $p['status'];
    if (in_array($status, ['open', 'review'], true)) $status = cb_filtered($d['title'] . "\n" . $d['descr']) || $p['status'] === 'review' ? 'review' : 'open';
    cb_db()->prepare('UPDATE collab_posts SET title = ?, roles = ?, descr = ?, timeframe = ?, comp = ?, contact = ?, status = ?, updated = ? WHERE id = ?')
        ->execute([$d['title'], $d['roles'], $d['descr'], $d['timeframe'], $d['comp'], $d['contact'], $status, time(), $id]);
}
/** Eigentümer: schließen | wieder öffnen/verlängern (60 Tage ab jetzt) | löschen */
function cb_owner_act(int $uid, int $id, string $do, ?int $now = null): string {
    $now = $now ?? time();
    cb_user_ok($uid); cb_rate($uid);
    $p = cb_own($uid, $id); $db = cb_db();
    switch ($do) {
        case 'close':
            $db->prepare("UPDATE collab_posts SET status = 'closed', updated = ? WHERE id = ? AND status <> 'hidden'")->execute([$now, $id]);
            return 'Gesuch geschlossen.';
        case 'extend':
            if ($p['status'] === 'hidden') throw new CbError('Ausgeblendete Gesuche kann man nicht verlängern.');
            if ($p['status'] === 'review') { $db->prepare('UPDATE collab_posts SET expires = ?, updated = ? WHERE id = ?')->execute([$now + CB_DAYS * 86400, $now, $id]); return 'Verlängert – das Gesuch wird noch geprüft.'; }
            $q = $db->prepare("SELECT COUNT(*) FROM collab_posts WHERE user_id = ? AND id <> ? AND status IN ('open', 'review') AND expires > ?"); $q->execute([$uid, $id, $now]);
            if ((int)$q->fetchColumn() >= CB_MAX_OPEN) throw new CbError('Du hast schon ' . CB_MAX_OPEN . ' offene Gesuche.');
            $db->prepare("UPDATE collab_posts SET status = 'open', expires = ?, updated = ? WHERE id = ?")->execute([$now + CB_DAYS * 86400, $now, $id]);
            return 'Gesuch ist wieder offen – für ' . CB_DAYS . ' Tage.';
        case 'delete':
            cb_purge([$id]);
            return 'Gesuch gelöscht.';
    }
    throw new CbError('Unbekannte Aktion.');
}
function cb_purge(array $ids): void {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return;
    $in = implode(',', array_fill(0, count($ids), '?')); $db = cb_db();
    foreach (['collab_requests WHERE post_id', 'collab_reports WHERE post_id', 'collab_posts WHERE id'] as $t) $db->prepare('DELETE FROM ' . $t . ' IN (' . $in . ')')->execute($ids);
}

/** Liste: offene, nicht abgelaufene Gesuche mit Filtern; mine = eigene in jedem Status */
function cb_list(array $f, int $viewer = 0, ?int $now = null): array {
    $now = $now ?? time();
    $db = cb_db(); $args = [];
    if (!empty($f['mine']) && $viewer > 0) { $sql = 'SELECT * FROM collab_posts WHERE user_id = ?'; $args[] = $viewer; }
    else { $sql = "SELECT * FROM collab_posts WHERE status = 'open' AND expires > ?"; $args[] = $now; }
    $role = (string)($f['role'] ?? '');
    if (isset(CB_ROLES[$role])) { $sql .= ' AND (roles = ? OR roles LIKE ? OR roles LIKE ? OR roles LIKE ?)'; array_push($args, $role, $role . ',%', '%,' . $role, '%,' . $role . ',%'); }   // ohne || (in MySQL ein ODER)
    $comp = (string)($f['comp'] ?? '');
    if (isset(CB_COMP[$comp])) { $sql .= ' AND comp = ?'; $args[] = $comp; }
    $q = cb_line((string)($f['q'] ?? ''), 60);
    if ($q !== '') { $sql .= " AND (title LIKE ? ESCAPE '!' OR descr LIKE ? ESCAPE '!')"; $like = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'; $args[] = $like; $args[] = $like; }
    $sql .= ($f['sort'] ?? '') === 'ending' ? ' ORDER BY expires ASC, id DESC' : ' ORDER BY id DESC';
    $st = $db->prepare($sql . ' LIMIT 120'); $st->execute($args);
    $rows = $st->fetchAll();
    $names = cb_names(array_column($rows, 'user_id'));
    $out = array_map(fn($p) => cb_pub($p, $names), $rows);
    if (!empty($f['mine']) && $viewer > 0) {   // eigene: Zahl offener Anfragen
        foreach ($out as &$o) { $c = $db->prepare("SELECT COUNT(*) FROM collab_requests WHERE post_id = ? AND status = 'pending'"); $c->execute([$o['id']]); $o['pending'] = (int)$c->fetchColumn(); }
        unset($o);
    }
    return $out;
}

/** Einzelansicht: öffentlich nur offene (bzw. abgelaufene/geschlossene) Gesuche; Eigentümer:in sieht alles inkl. Anfragen */
function cb_view(int $id, int $viewer = 0, bool $mod = false): ?array {
    $p = cb_row($id);
    if (!$p) return null;
    $own = $viewer > 0 && (int)$p['user_id'] === $viewer;
    $st = cb_status($p);
    if (!$own && !$mod && in_array($st, ['hidden', 'review'], true)) return null;
    $db = cb_db();
    $names = cb_names([(int)$p['user_id']]);
    $o = cb_pub($p, $names) + ['own' => $own];
    if ($own || $mod) $o['mod_note'] = (string)$p['mod_note'];
    if ($own) {
        $o['contact'] = (string)$p['contact'];
        $r = $db->prepare("SELECT * FROM collab_requests WHERE post_id = ? ORDER BY CASE status WHEN 'pending' THEN 0 WHEN 'accepted' THEN 1 ELSE 2 END, id DESC"); $r->execute([$id]);
        $reqs = $r->fetchAll(); $rn = cb_names(array_column($reqs, 'user_id'));
        $o['requests'] = array_map(fn($x) => ['id' => (int)$x['id'], 'name' => (string)($rn[(int)$x['user_id']] ?? ''), 'message' => (string)$x['message'], 'status' => (string)$x['status'],
            'contact' => $x['status'] === 'accepted' ? (string)$x['contact'] : '', 'created' => (int)$x['created']], $reqs);
    } elseif ($viewer > 0) {
        $r = $db->prepare('SELECT * FROM collab_requests WHERE post_id = ? AND user_id = ?'); $r->execute([$id, $viewer]);
        if ($x = $r->fetch()) $o['my_request'] = ['id' => (int)$x['id'], 'status' => (string)$x['status'], 'message' => (string)$x['message'],
            'contact' => $x['status'] === 'accepted' ? (string)$p['contact'] : ''];   // Kontakt der Gegenseite erst nach dem Annehmen
        $r = $db->prepare('SELECT 1 FROM collab_reports WHERE post_id = ? AND user_id = ?'); $r->execute([$id, $viewer]);
        $o['reported'] = (bool)$r->fetchColumn();
    }
    return $o;
}

// ---------- Kontaktanfragen ----------
function cb_request(int $uid, int $id, string $message, string $contact, ?int $now = null): void {
    $now = $now ?? time();
    cb_user_ok($uid); cb_rate($uid);
    $p = cb_row($id);
    if (!$p || cb_status($p, $now) !== 'open') throw new CbError('Dieses Gesuch ist nicht (mehr) offen.');
    if ((int)$p['user_id'] === $uid) throw new CbError('Das ist dein eigenes Gesuch.');
    $msg = cb_cut($message, 1000); $ct = cb_line($contact, 200);
    if (mb_strlen($msg) < 10) throw new CbError('Nachricht: mindestens 10 Zeichen – was kannst du beitragen?');
    if (mb_strlen($ct) < 3) throw new CbError('Bitte angeben, wie man dich erreicht (z. B. Discord-Name) – das sieht die andere Seite erst nach dem Annehmen.');
    $db = cb_db();
    $q = $db->prepare('SELECT COUNT(*) FROM collab_requests WHERE user_id = ? AND created > ?'); $q->execute([$uid, $now - 86400]);
    if ((int)$q->fetchColumn() >= CB_MAX_REQ_DAY) throw new CbError('Höchstens ' . CB_MAX_REQ_DAY . ' Kontaktanfragen in 24 Stunden.');
    $q = $db->prepare('SELECT status FROM collab_requests WHERE post_id = ? AND user_id = ?'); $q->execute([$id, $uid]);
    if ($q->fetchColumn() !== false) throw new CbError('Du hast für dieses Gesuch schon angefragt.');
    $db->prepare("INSERT INTO collab_requests (post_id, user_id, message, contact, status, created) VALUES (?, ?, ?, ?, 'pending', ?)")->execute([$id, $uid, $msg, $ct, $now]);
}
function cb_request_answer(int $uid, int $rid, bool $accept): string {
    cb_user_ok($uid); cb_rate($uid);
    $db = cb_db();
    $st = $db->prepare('SELECT r.*, p.user_id AS owner FROM collab_requests r JOIN collab_posts p ON p.id = r.post_id WHERE r.id = ?'); $st->execute([$rid]);
    $r = $st->fetch();
    if (!$r || (int)$r['owner'] !== $uid) throw new CbError('Anfrage nicht gefunden.');
    if ($r['status'] !== 'pending') throw new CbError('Über diese Anfrage wurde schon entschieden.');
    $db->prepare('UPDATE collab_requests SET status = ?, decided = ? WHERE id = ?')->execute([$accept ? 'accepted' : 'declined', time(), $rid]);
    return $accept ? 'Angenommen – ihr seht jetzt gegenseitig eure Kontaktangaben.' : 'Abgelehnt.';
}
function cb_request_withdraw(int $uid, int $rid): string {
    cb_user_ok($uid);
    $st = cb_db()->prepare('DELETE FROM collab_requests WHERE id = ? AND user_id = ?'); $st->execute([$rid, $uid]);
    if (!$st->rowCount()) throw new CbError('Anfrage nicht gefunden.');
    return 'Anfrage zurückgezogen.';
}

// ---------- Melden & Moderation ----------
function cb_report(int $uid, int $id, string $reason, string $note, ?int $now = null): string {
    $now = $now ?? time();
    cb_user_ok($uid); cb_rate($uid);
    $p = cb_row($id);
    if (!$p || in_array(cb_status($p, $now), ['hidden'], true)) throw new CbError('Gesuch nicht gefunden.');
    if ((int)$p['user_id'] === $uid) throw new CbError('Das ist dein eigenes Gesuch.');
    if (!isset(CB_REPORT[$reason])) $reason = 'other';
    $db = cb_db();
    $q = $db->prepare('SELECT 1 FROM collab_reports WHERE post_id = ? AND user_id = ?'); $q->execute([$id, $uid]);
    if ($q->fetchColumn()) return 'Du hast dieses Gesuch schon gemeldet – danke.';
    $db->prepare("INSERT INTO collab_reports (post_id, user_id, reason, note, status, created) VALUES (?, ?, ?, ?, 'open', ?)")->execute([$id, $uid, $reason, cb_line($note, 300), $now]);
    $q = $db->prepare("SELECT COUNT(*) FROM collab_reports WHERE post_id = ? AND status = 'open'"); $q->execute([$id]);
    if ((int)$q->fetchColumn() >= CB_AUTOHIDE && $p['status'] === 'open') $db->prepare("UPDATE collab_posts SET status = 'review' WHERE id = ?")->execute([$id]);
    return 'Danke – die Moderation sieht sich das an.';
}
/** Warteschlange: Gesuche mit offenen Meldungen oder Status „review“ */
function cb_mod_queue(): array {
    $db = cb_db();
    $rows = $db->query("SELECT * FROM collab_posts WHERE status = 'review' OR id IN (SELECT post_id FROM collab_reports WHERE status = 'open') ORDER BY id DESC LIMIT 200")->fetchAll();
    $names = cb_names(array_column($rows, 'user_id'));
    $out = [];
    foreach ($rows as $p) {
        $r = $db->prepare("SELECT reason, note, created FROM collab_reports WHERE post_id = ? AND status = 'open' ORDER BY id"); $r->execute([$p['id']]);
        $out[] = cb_pub($p, $names) + ['raw_status' => (string)$p['status'], 'mod_note' => (string)$p['mod_note'], 'reports' => $r->fetchAll()];
    }
    return $out;
}
/** Moderation (Rechteprüfung „collab.moderate“ macht der Aufrufer): hide | unhide | dismiss | delete */
function cb_mod(int $id, string $do, string $note = ''): string {
    $p = cb_row($id);
    if (!$p) throw new CbError('Gesuch nicht gefunden.');
    $db = cb_db(); $note = cb_line($note, 300);
    switch ($do) {
        case 'hide':
            $db->prepare("UPDATE collab_posts SET status = 'hidden', mod_note = ?, updated = ? WHERE id = ?")->execute([$note, time(), $id]);
            $db->prepare("UPDATE collab_reports SET status = 'done' WHERE post_id = ?")->execute([$id]);
            $msg = 'Gesuch ausgeblendet.'; break;
        case 'unhide':   // freigeben: wieder offen (Ablauf bleibt), Meldungen erledigt
            $db->prepare("UPDATE collab_posts SET status = 'open', mod_note = ?, updated = ? WHERE id = ?")->execute([$note, time(), $id]);
            $db->prepare("UPDATE collab_reports SET status = 'done' WHERE post_id = ?")->execute([$id]);
            $msg = 'Gesuch freigegeben.'; break;
        case 'dismiss':
            $db->prepare("UPDATE collab_reports SET status = 'done' WHERE post_id = ?")->execute([$id]);
            if ($p['status'] === 'review') $db->prepare("UPDATE collab_posts SET status = 'open' WHERE id = ?")->execute([$id]);
            $msg = 'Meldungen erledigt – Gesuch bleibt sichtbar.'; break;
        case 'delete':
            cb_purge([$id]);
            $msg = 'Gesuch gelöscht.'; break;
        default: throw new CbError('Unbekannte Aktion.');
    }
    audit('Kollab-Suche: ' . $do, '#' . $id . ' „' . mb_substr((string)$p['title'], 0, 60) . '“' . ($note !== '' ? ' – ' . $note : ''), $do === 'delete' ? 'warn' : 'info');
    return $msg;
}

// ---------- Aufgabe, Datenschutz ----------
/** Aufgabe „collab“: Ablauf setzen, alte Daten löschen */
function cb_task(?int $now = null): string {
    $now = $now ?? time();
    $db = cb_db();
    $st = $db->prepare("UPDATE collab_posts SET status = 'expired', updated = ? WHERE status = 'open' AND expires > 0 AND expires <= ?"); $st->execute([$now, $now]);
    $exp = $st->rowCount();
    $old = $db->prepare("SELECT id FROM collab_posts WHERE status IN ('closed', 'expired', 'hidden') AND updated < ?"); $old->execute([$now - CB_KEEP_DAYS * 86400]);
    $ids = $old->fetchAll(PDO::FETCH_COLUMN);
    cb_purge($ids);
    $st = $db->prepare("DELETE FROM collab_requests WHERE status = 'declined' AND decided < ?"); $st->execute([$now - 30 * 86400]);
    return $exp . ' abgelaufen · ' . count($ids) . ' alte Gesuche und ' . $st->rowCount() . ' abgelehnte Anfragen gelöscht';
}
/** Datenexport: eigene Gesuche, Anfragen, Meldungen */
function cb_export(int $uid): array {
    $db = cb_db();
    $p = $db->prepare('SELECT id, title, roles, descr, timeframe, comp, contact, status, created, updated, expires FROM collab_posts WHERE user_id = ?'); $p->execute([$uid]);
    $r = $db->prepare('SELECT post_id, message, contact, status, created, decided FROM collab_requests WHERE user_id = ?'); $r->execute([$uid]);
    $m = $db->prepare('SELECT post_id, reason, note, status, created FROM collab_reports WHERE user_id = ?'); $m->execute([$uid]);
    return ['posts' => $p->fetchAll(), 'requests' => $r->fetchAll(), 'reports' => $m->fetchAll()];
}
/** Konto gelöscht: alles entfernen (eigene Gesuche samt Anfragen anderer, eigene Anfragen und Meldungen) */
function cb_delete_user(int $uid): void {
    $db = cb_db();
    $p = $db->prepare('SELECT id FROM collab_posts WHERE user_id = ?'); $p->execute([$uid]);
    cb_purge($p->fetchAll(PDO::FETCH_COLUMN));
    $db->prepare('DELETE FROM collab_requests WHERE user_id = ?')->execute([$uid]);
    $db->prepare('DELETE FROM collab_reports WHERE user_id = ?')->execute([$uid]);
}
/** offene Gesuche eines Kontos (für die Profil-Karte „Projekte“) */
function cb_user_open(int $uid, int $limit = 5): array {
    $st = cb_db()->prepare("SELECT * FROM collab_posts WHERE user_id = ? AND status = 'open' AND expires > ? ORDER BY id DESC LIMIT " . max(1, min(20, $limit)));
    $st->execute([$uid, time()]);
    return array_map(fn($p) => ['id' => (int)$p['id'], 'title' => (string)$p['title'], 'roles' => cb_roles_of($p)], $st->fetchAll());
}
