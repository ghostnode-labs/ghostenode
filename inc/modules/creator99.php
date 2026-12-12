<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.9 Creator-Erweiterungen (eigene Umsetzung, baut auf inc/modules/creator.php und market2.php auf):
 *
 *  • Verifizierung mit Abzeichen: Creator stellen einen Antrag (Begründung/Nachweis als Text), Moderation mit dem Recht „creator.verify“
 *    prüft (freigeben / ablehnen / später entziehen). Eigene Anträge entscheidet niemand selbst. Jede Entscheidung steht im Protokoll
 *    (audit) und in der Tabelle (wer, wann, Begründung). Das Abzeichen erscheint nur, solange das Konto verifiziert UND weiterhin
 *    Creator mit öffentlicher Seite ist (Sperre/Ausblenden nimmt es sofort weg).
 *  • Bewertungen & Erfahrungsberichte: 1–5 Sterne + Text, nur angemeldet, eine je Konto und Ziel, nie für den eigenen Eintrag, Tageslimit,
 *    Melden (gleiche Warteschlange wie der übrige Creator-Bereich, Recht „creator.moderate“), Entfernen/Wiederherstellen durch die Moderation.
 *    Ziele: Creator-Seiten („creator“) und Marktplatz-Einträge (Arten aus market2.php; die Sterne laufen zusätzlich in mkt_ratings, damit
 *    Durchschnitt und Sortierung im Marktplatz stimmen).
 * Alles SFW, keine IP-Adressen, nichts davon verlässt die Webseite.
 */
require_once __DIR__ . '/creator.php';

const CR99_SCHEMA = '1';
/** Antrag auf Verifizierung: Mindest-/Höchstlänge der Begründung, Wartezeit nach einer Ablehnung (Sekunden) */
const CV_NOTE_MIN = 20;
const CV_NOTE_MAX = 600;
const CV_COOLDOWN = 14 * 86400;
const CV_STATUS = ['requested' => '⏳ wartet auf Prüfung', 'verified' => '✔ verifiziert', 'rejected' => '✖ abgelehnt', 'revoked' => '⛔ entzogen'];
/** Bewertungen: Text höchstens so lang; je Konto und Tag höchstens so viele neue Berichte */
const RVW_TEXT_MAX = 1500;
const RVW_TEXT_MIN = 10;
const RVW_PER_DAY = 10;

function cr99_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    cr_schema();
    $db = cr_db();
    if (setting('creator99_schema', '0') === CR99_SCHEMA && in_array('gn_reviews', db_tables($db), true)) return;
    // Migration 1 (9.9) – nur neue Tabellen
    $db->exec("CREATE TABLE IF NOT EXISTS creator_verify (user_id INTEGER PRIMARY KEY, status TEXT NOT NULL DEFAULT 'requested', note TEXT NOT NULL DEFAULT '', requested INTEGER NOT NULL DEFAULT 0,
        decided_by TEXT NOT NULL DEFAULT '', decided_at INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_creator_verify_status ON creator_verify (status, requested)');
    $db->exec("CREATE TABLE IF NOT EXISTS gn_reviews (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, ref TEXT NOT NULL, user_id INTEGER NOT NULL, stars INTEGER NOT NULL DEFAULT 5,
        body TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'visible', created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, UNIQUE (kind, ref, user_id))");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_gn_reviews_target ON gn_reviews (kind, ref, status)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_gn_reviews_user ON gn_reviews (user_id, created)');
    set_setting('creator99_schema', CR99_SCHEMA);
}

// ---------------------------------------------------------------- Rechte

/** Darf dieses Konto Verifizierungen entscheiden? (Recht „creator.verify“; Administratoren haben es immer) */
function cv_can(?array $u): bool { return $u && !empty($u['active']) && in_array('creator.verify', (array)($u['permissions'] ?? []), true); }

// ---------------------------------------------------------------- Verifizierung

function cv_row(int $uid): ?array {
    cr99_schema();
    $st = cr_db()->prepare('SELECT * FROM creator_verify WHERE user_id = ?');
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? array_merge($r, ['user_id' => (int)$r['user_id'], 'requested' => (int)$r['requested'], 'decided_at' => (int)$r['decided_at'], 'updated' => (int)$r['updated']]) : null;
}
function cv_status(int $uid): string { return (string)(cv_row($uid)['status'] ?? ''); }
/** Ist das Konto verifiziert UND heute noch ein Creator mit öffentlicher Seite? (nur dann zeigt die Webseite das Abzeichen) */
function cv_badge_on(int $uid): bool {
    if (cv_status($uid) !== 'verified') return false;
    return cr_live(cr_page($uid));
}
function cv_badge_html(int $uid): string {
    return cv_badge_on($uid) ? '<span class="cr-chip cr-ok" title="Von der Moderation geprüft">✔ Verifizierter Creator</span>' : '';
}
/** Antrag stellen (nur Creator mit angelegter Seite; nicht gesperrt) */
function cv_request(array $user, string $note): void {
    cr99_schema();
    $uid = (int)$user['id'];
    if (!cr_is_creator($user)) throw new CrError('Nur Creator können sich verifizieren lassen.');
    if (!cr_page($uid)['created']) throw new CrError('Lege zuerst deine Creator-Seite an.');
    $note = cr_text($note, CV_NOTE_MAX, true);
    if (mb_strlen($note) < CV_NOTE_MIN) throw new CrError('Bitte beschreibe kurz, woran die Moderation dich erkennt (mindestens ' . CV_NOTE_MIN . ' Zeichen, z. B. Links zu deinen Shops).');
    $cur = cv_row($uid);
    if ($cur) {
        if ($cur['status'] === 'verified') throw new CrError('Du bist schon verifiziert.');
        if ($cur['status'] === 'requested') throw new CrError('Dein Antrag wartet schon auf die Prüfung.');
        if ($cur['status'] === 'revoked') throw new CrError('Die Verifizierung wurde entzogen – bitte wende dich an die Moderation.');
        if ($cur['status'] === 'rejected' && $cur['decided_at'] > time() - CV_COOLDOWN) throw new CrError('Nach einer Ablehnung kannst du frühestens nach ' . (int)(CV_COOLDOWN / 86400) . ' Tagen neu beantragen.');
    }
    $db = cr_db();
    if ($cur) $db->prepare("UPDATE creator_verify SET status = 'requested', note = ?, requested = ?, decided_by = '', decided_at = 0, reason = '', updated = ? WHERE user_id = ?")->execute([$note, time(), time(), $uid]);
    else $db->prepare("INSERT INTO creator_verify (user_id, status, note, requested, updated) VALUES (?, 'requested', ?, ?, ?)")->execute([$uid, $note, time(), time()]);
}
/** Antrag zurückziehen (nur solange er offen ist) */
function cv_cancel(array $user): void {
    cr99_schema();
    cr_db()->prepare("DELETE FROM creator_verify WHERE user_id = ? AND status = 'requested'")->execute([(int)$user['id']]);
}
/**
 * Entscheidung der Moderation. $do: approve | reject | revoke. Eigene Anträge entscheidet niemand selbst; ablehnen/entziehen braucht eine Begründung.
 * Prüft das Recht hier selbst (zusätzlich zu guard_post), damit auch Aufrufe aus anderen Stellen nie ohne Recht durchgehen.
 */
function cv_decide(array $actor, int $uid, string $do, string $reason): void {
    cr99_schema();
    if (!cv_can($actor)) throw new CrError('Dafür brauchst du das Recht „Creator verifizieren“.');
    if ((int)$actor['id'] === $uid) throw new CrError('Eigene Verifizierung entscheidet jemand anderes.');
    $cur = cv_row($uid);
    if (!$cur) throw new CrError('Kein Antrag gefunden.');
    $reason = cr_text($reason, 300);
    $by = (string)($actor['username'] ?? '?');
    $db = cr_db();
    if ($do === 'approve') {
        if ($cur['status'] !== 'requested') throw new CrError('Nur offene Anträge können freigegeben werden.');
        $db->prepare("UPDATE creator_verify SET status = 'verified', decided_by = ?, decided_at = ?, reason = ?, updated = ? WHERE user_id = ?")->execute([$by, time(), $reason, time(), $uid]);
    } elseif ($do === 'reject') {
        if ($cur['status'] !== 'requested') throw new CrError('Nur offene Anträge können abgelehnt werden.');
        if ($reason === '') throw new CrError('Bitte eine kurze Begründung angeben.');
        $db->prepare("UPDATE creator_verify SET status = 'rejected', decided_by = ?, decided_at = ?, reason = ?, updated = ? WHERE user_id = ?")->execute([$by, time(), $reason, time(), $uid]);
    } elseif ($do === 'revoke') {
        if ($cur['status'] !== 'verified') throw new CrError('Nur verifizierte Konten können entzogen werden.');
        if ($reason === '') throw new CrError('Bitte eine kurze Begründung angeben.');
        $db->prepare("UPDATE creator_verify SET status = 'revoked', decided_by = ?, decided_at = ?, reason = ?, updated = ? WHERE user_id = ?")->execute([$by, time(), $reason, time(), $uid]);
    } else throw new CrError('Unbekannte Aktion.');
    $u = user_load($uid);
    audit('Creator-Verifizierung: ' . ['approve' => 'freigegeben', 'reject' => 'abgelehnt', 'revoke' => 'entzogen'][$do], ($u ? user_label($u) : '#' . $uid) . ($reason !== '' ? ' – ' . $reason : ''), $do === 'approve' ? 'info' : 'warn', $actor);
}
/** Offene Anträge (älteste zuerst) bzw. aktuell Verifizierte für die Admin-Zentrale */
function cv_list(string $status, int $limit = 200): array {
    cr99_schema(); me_schema();
    $st = cr_db()->prepare('SELECT v.*, u.display_name, u.username, p.slug FROM creator_verify v LEFT JOIN users u ON u.id = v.user_id LEFT JOIN user_prefs p ON p.user_id = v.user_id
        WHERE v.status = ? ORDER BY v.requested ASC LIMIT ' . max(1, min(500, $limit)));
    $st->execute([$status]);
    return array_map(fn($r) => $r + ['name' => (string)(($r['display_name'] ?? '') ?: ($r['username'] ?? '?'))], $st->fetchAll(PDO::FETCH_ASSOC));
}

// ---------------------------------------------------------------- Bewertungen & Erfahrungsberichte

/** Marktplatz-Arten, die bewertet werden dürfen (market2.php) */
function rvw_kinds(): array {
    require_once __DIR__ . '/market2.php';
    return array_merge(['creator'], MKT_REPORT_KINDS);
}
/** Ziel prüfen → [Besitzer-Konto-ID (0 = unbekannt), Anzeigename]; null = gibt es nicht / nicht öffentlich */
function rvw_target(string $kind, string $ref): ?array {
    if ($ref === '' || strlen($ref) > 64 || !in_array($kind, rvw_kinds(), true)) return null;
    if ($kind === 'creator') {
        if (!ctype_digit($ref)) return null;
        $uid = (int)$ref;
        $page = cr_page($uid);
        if (!cr_live($page)) return null;
        $u = user_load($uid);
        return [$uid, $u ? (string)($u['display_name'] ?: $u['username']) : 'Creator'];
    }
    require_once __DIR__ . '/market2.php';
    mkt_schema();
    if (!mkt_exists($kind, $ref)) return null;
    return [mkt_owner_of($kind, $ref), $ref];
}
function rvw_clean_row(array $r): array {
    return array_merge($r, ['id' => (int)$r['id'], 'user_id' => (int)$r['user_id'], 'stars' => (int)$r['stars'], 'created' => (int)$r['created'], 'updated' => (int)$r['updated']]);
}
function rvw_get(int $id): ?array {
    cr99_schema();
    $st = cr_db()->prepare('SELECT * FROM gn_reviews WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? rvw_clean_row($r) : null;
}
function rvw_mine(int $uid, string $kind, string $ref): ?array {
    cr99_schema();
    $st = cr_db()->prepare('SELECT * FROM gn_reviews WHERE kind = ? AND ref = ? AND user_id = ?');
    $st->execute([$kind, $ref, $uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? rvw_clean_row($r) : null;
}
/** Schreiben oder ändern. Eigene Einträge nie; von der Moderation entfernte Berichte bleiben entfernt (kein Umgehen durch Neuschreiben). */
function rvw_save(array $user, string $kind, string $ref, int $stars, string $body): array {
    cr99_schema();
    $uid = (int)$user['id'];
    if (empty($user['active'])) throw new CrError('Bitte melde dich an.');
    if (cr_banned($uid)) throw new CrError('Dein Konto ist für den Creator-Bereich gesperrt.');
    $t = rvw_target($kind, $ref);
    if (!$t) throw new CrError('Eintrag nicht gefunden.');
    if ($t[0] === $uid) throw new CrError('Eigene Einträge kannst du nicht bewerten.');
    if ($stars < 1 || $stars > 5) throw new CrError('Bewertung: 1 bis 5 Sterne.');
    $body = cr_text($body, RVW_TEXT_MAX, true);
    if ($body !== '' && mb_strlen($body) < RVW_TEXT_MIN) throw new CrError('Der Bericht ist sehr kurz – mindestens ' . RVW_TEXT_MIN . ' Zeichen oder ganz leer lassen (nur Sterne).');
    $db = cr_db();
    $cur = rvw_mine($uid, $kind, $ref);
    if ($cur && $cur['status'] === 'removed') throw new CrError('Dein Bericht wurde von der Moderation entfernt.');
    if (!$cur) {
        $n = $db->prepare('SELECT COUNT(*) FROM gn_reviews WHERE user_id = ? AND created > ?');
        $n->execute([$uid, time() - 86400]);
        if ((int)$n->fetchColumn() >= RVW_PER_DAY) throw new CrError('Heute schon genug Bewertungen – bitte morgen wieder.');
    }
    if ($kind !== 'creator') {   // Sterne zusätzlich in die Marktplatz-Wertung (Durchschnitt/Sortierung), dort gelten ihre eigenen Prüfungen
        try { mkt_rate($user, $kind, $ref, $stars); } catch (InvalidArgumentException $e) { throw new CrError($e->getMessage()); }
    }
    $db->beginTransaction();
    try {
        if ($cur) $db->prepare('UPDATE gn_reviews SET stars = ?, body = ?, updated = ? WHERE id = ?')->execute([$stars, $body, time(), $cur['id']]);
        else $db->prepare("INSERT INTO gn_reviews (kind, ref, user_id, stars, body, status, created, updated) VALUES (?, ?, ?, ?, ?, 'visible', ?, ?)")->execute([$kind, $ref, $uid, $stars, $body, time(), time()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    return rvw_mine($uid, $kind, $ref) ?? [];
}
/** Eigenen Bericht zurücknehmen (Sterne im Marktplatz ebenfalls). Von der Moderation entfernte bleiben als Sperre bestehen. */
function rvw_delete_own(array $user, string $kind, string $ref): void {
    cr99_schema();
    $uid = (int)$user['id'];
    $cur = rvw_mine($uid, $kind, $ref);
    if (!$cur || $cur['status'] === 'removed') return;
    cr_db()->prepare('DELETE FROM gn_reviews WHERE id = ?')->execute([$cur['id']]);
    if ($kind !== 'creator') { try { mkt_rate($user, $kind, $ref, 0); } catch (Throwable $e) { /* Wertung ist nur Beiwerk */ } }
}
/** [Durchschnitt (1 Nachkommastelle), Anzahl] der sichtbaren Berichte */
function rvw_summary(string $kind, string $ref): array {
    cr99_schema();
    $st = cr_db()->prepare("SELECT COUNT(*) AS n, AVG(stars) AS a FROM gn_reviews WHERE kind = ? AND ref = ? AND status = 'visible'");
    $st->execute([$kind, $ref]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return [(int)$r['n'] ? round((float)$r['a'], 1) : 0.0, (int)$r['n']];
}
/** Sichtbare Berichte, neueste zuerst (mit Anzeigename) */
function rvw_list(string $kind, string $ref, int $limit = 50, int $offset = 0): array {
    cr99_schema();
    $st = cr_db()->prepare("SELECT r.*, u.display_name, u.username FROM gn_reviews r LEFT JOIN users u ON u.id = r.user_id WHERE r.kind = ? AND r.ref = ? AND r.status = 'visible' ORDER BY r.created DESC, r.id DESC LIMIT "
        . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset));
    $st->execute([$kind, $ref]);
    return array_map(fn($r) => rvw_clean_row($r) + ['name' => (string)(($r['display_name'] ?? '') ?: ($r['username'] ?? '?'))], $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Moderation: Bericht ausblenden (true) oder wiederherstellen (false) – aus der Meldungs-Warteschlange (cr_mod_set) */
function rvw_mod_set(int $id, bool $remove): void {
    cr99_schema();
    cr_db()->prepare('UPDATE gn_reviews SET status = ?, updated = ? WHERE id = ?')->execute([$remove ? 'removed' : 'visible', time(), $id]);
}
function rvw_stars_html(float $avg): string {
    $full = (int)round($avg);
    return '<span class="cr-stars" role="img" aria-label="' . e(number_format($avg, 1, ',', '')) . ' von 5 Sternen">' . str_repeat('★', $full) . str_repeat('☆', 5 - $full) . '</span>';
}

// ---------------------------------------------------------------- Datenschutz (Export / Konto löschen)

function cr99_export(int $uid): array {
    if (setting('creator99_schema', '0') === '0') return [];
    cr99_schema();
    $db = cr_db();
    $q = function (string $sql) use ($db, $uid) { $st = $db->prepare($sql); $st->execute([$uid]); return $st->fetchAll(PDO::FETCH_ASSOC); };
    return ['verification' => $q('SELECT status, note, requested, decided_by, decided_at, reason FROM creator_verify WHERE user_id = ?'),
            'reviews_written' => $q('SELECT kind, ref, stars, body, status, created FROM gn_reviews WHERE user_id = ?')];
}
function cr99_user_deleted(int $uid): void {
    if (setting('creator99_schema', '0') === '0') return;
    cr99_schema();
    $db = cr_db();
    foreach (['DELETE FROM creator_verify WHERE user_id = ?', 'DELETE FROM gn_reviews WHERE user_id = ?', "DELETE FROM gn_reviews WHERE kind = 'creator' AND ref = '" . $uid . "'"] as $sql)
        try { $db->prepare($sql)->execute(strpos($sql, '?') !== false ? [$uid] : []); } catch (Throwable $e) { error_log('cr99_user_deleted: ' . $e->getMessage()); }
}
