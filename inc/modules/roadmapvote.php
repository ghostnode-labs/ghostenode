<?php
/**
 * 9.4 Öffentliche Roadmap mit Abstimmung (Roadmap.php).
 *
 *  - Angemeldete Konten stimmen für geplante Punkte ab (Status „Geplant“ oder „In Arbeit“): eine Stimme je Konto und Punkt, zurücknehmbar.
 *    Erledigte Punkte nehmen keine Stimmen mehr an (bestehende Stimmen bleiben sichtbar und zurücknehmbar).
 *  - Die Besitzerin (Recht roadmap.edit) kann die Abstimmung je Punkt sperren/öffnen: gesperrt nimmt keine neuen Stimmen an, zurücknehmen geht weiter.
 *  - 18+-Punkte zeigt die Roadmap nur als „🔞 ***“ und sie sind nicht abstimmbar (rm_adult(): Kennzeichen 🔞/18+/NSFW und Stichwörter der 18+-Bereiche).
 *  - Ratenbegrenzung: je Konto 20 Aktionen/Minute und 120 Stimmenänderungen je 24 Std. (Datei-Zähler wie im Rückmelde-Center).
 *  - Datenschutz: Konto-ID + Punkt-Schlüssel + Zeitpunkt; Anzeige nur als Zahl. Export/Löschen über das Datenschutz-Center (me.php) – Stimmen werden
 *    beim Löschen des Kontos mit entfernt (Aufgabe „cleanup“ räumt Stimmen gelöschter Konten auf).
 * Tabellen in der Site-Datenbank (SQLite und MySQL über die Db-Übersetzung); Einrichtung/Migration über rv_schema().
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over

const RV_SCHEMA = '1';
const RV_PER_MIN = 20;
const RV_PER_DAY = 120;

class RvError extends RuntimeException {}

function rv_db(): PDO { rv_schema(); return site_db(); }
function rv_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('roadmapvote_schema', '0') === RV_SCHEMA && in_array('roadmap_votes', db_tables($db), true)) return;
    $db->exec('CREATE TABLE IF NOT EXISTS roadmap_votes (item_key TEXT NOT NULL, user_id INTEGER NOT NULL, created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (item_key, user_id))');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_roadmap_votes_user ON roadmap_votes (user_id)');
    $db->exec('CREATE TABLE IF NOT EXISTS roadmap_locks (item_key TEXT PRIMARY KEY, locked_by INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0)');
    $db->exec('CREATE TABLE IF NOT EXISTS roadmap_vote_log (user_id INTEGER NOT NULL, created INTEGER NOT NULL)');   // nur Zeitpunkte für das Tageslimit
    $db->exec('CREATE INDEX IF NOT EXISTS idx_roadmap_vote_log ON roadmap_vote_log (user_id, created)');
    set_setting('roadmapvote_schema', RV_SCHEMA);
}

/** 18+-Punkt? Gruppenname mit 🔞 oder Text mit 🔞/18+/NSFW bzw. typischen Stichwörtern der 18+-Bereiche */
function rm_adult(string $group, string $item): bool {
    if (str_contains($group, '🔞') || str_contains($group, 'NSFW')) return true;
    return (bool)preg_match('/🔞|18\+|NSFW|Boob|Safeword|Aftercare|Szenen-(Vorlagen|Editor|Baukasten)|Gruppen-Szenen|Vorlagen-Bibliothek für Szenen|Fantasie-|Grenzen|Vorlieben|Einverständnis|Paar-Profil|Spielzeug|Profil-Anfragen|Kompatibilitäts-Anzeige|Event-Ampel|Vertrauensliste|Privat-Modus|Anfragen mit Nachricht/iu', $item);
}
function rv_valid_key(string $k): bool { return (bool)preg_match('/^[0-9a-f]{16}$/', $k); }

/** Stimmen je Punkt: key => Anzahl */
function rv_counts(): array {
    $out = [];
    $st = rv_db()->query('SELECT item_key, COUNT(*) AS n FROM roadmap_votes GROUP BY item_key');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['item_key']] = (int)$r['n'];
    return $out;
}
/** Eigene Stimmen: key => true */
function rv_mine(int $uid): array {
    if ($uid <= 0) return [];
    $st = rv_db()->prepare('SELECT item_key FROM roadmap_votes WHERE user_id = ?');
    $st->execute([$uid]);
    return array_fill_keys(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
}
function rv_locks(): array { return array_fill_keys(array_map('strval', rv_db()->query('SELECT item_key FROM roadmap_locks')->fetchAll(PDO::FETCH_COLUMN)), true); }

function rv_rate(int $uid): void {
    if (nw_rate_over('rv|' . $uid, RV_PER_MIN)) throw new RvError('Zu viele Aktionen – bitte kurz warten.');
}
/**
 * Stimme setzen/zurücknehmen. $votable: key => true nur für Punkte, die abstimmbar sind (nicht erledigt, nicht 18+); $adult: key => true.
 * Gibt [true = Stimme gesetzt | false = zurückgenommen, neue Anzahl] zurück.
 */
function rv_toggle(int $uid, string $key, array $votable, array $adult = []): array {
    if ($uid <= 0) throw new RvError('Bitte anmelden, um abzustimmen.');
    $u = user_load($uid);
    if (!$u || empty($u['active'])) throw new RvError('Bitte anmelden, um abzustimmen.');
    if (!rv_valid_key($key) || isset($adult[$key])) throw new RvError('Diesen Punkt gibt es nicht.');
    rv_rate($uid);
    $db = rv_db();
    $have = (int)rv_n($db, 'SELECT COUNT(*) FROM roadmap_votes WHERE item_key = ? AND user_id = ?', [$key, $uid]) > 0;
    if ($have) {
        $db->prepare('DELETE FROM roadmap_votes WHERE item_key = ? AND user_id = ?')->execute([$key, $uid]);
    } else {
        if (!isset($votable[$key])) throw new RvError('Für diesen Punkt kann nicht (mehr) abgestimmt werden.');
        if (isset(rv_locks()[$key])) throw new RvError('Die Abstimmung für diesen Punkt ist gesperrt.');
        if (rv_n($db, 'SELECT COUNT(*) FROM roadmap_vote_log WHERE user_id = ? AND created > ?', [$uid, time() - 86400]) >= RV_PER_DAY) throw new RvError('Tageslimit für Stimmen erreicht – morgen geht es weiter.');
        $db->prepare('INSERT OR IGNORE INTO roadmap_votes (item_key, user_id, created) VALUES (?, ?, ?)')->execute([$key, $uid, time()]);
    }
    $db->prepare('INSERT INTO roadmap_vote_log (user_id, created) VALUES (?, ?)')->execute([$uid, time()]);
    return [!$have, rv_n($db, 'SELECT COUNT(*) FROM roadmap_votes WHERE item_key = ?', [$key])];
}
function rv_n(PDO $db, string $sql, array $a = []): int { $st = $db->prepare($sql); $st->execute($a); $v = $st->fetchColumn(); $st->closeCursor(); return (int)$v; }

/** Abstimmung eines Punkts sperren/öffnen (nur mit Recht roadmap.edit; die Seite prüft es, hier zusätzlich) */
function rv_set_lock(string $key, bool $lock, int $uid): bool {
    if (!rv_valid_key($key)) throw new RvError('Ungültig.');
    $db = rv_db();
    if ($lock) $db->prepare('INSERT OR REPLACE INTO roadmap_locks (item_key, locked_by, created) VALUES (?, ?, ?)')->execute([$key, $uid, time()]);
    else $db->prepare('DELETE FROM roadmap_locks WHERE item_key = ?')->execute([$key]);
    return $lock;
}
/** Aufräumen: Stimmen gelöschter Konten, Zeitpunkte älter als 2 Tage */
function rv_cleanup(): int {
    $db = rv_db();
    $n = $db->exec('DELETE FROM roadmap_votes WHERE user_id NOT IN (SELECT id FROM users)');
    $db->prepare('DELETE FROM roadmap_vote_log WHERE created < ?')->execute([time() - 2 * 86400]);
    return (int)$n;
}
/** Sortierung nach Stimmen (stabil: bei Gleichstand bleibt die ursprüngliche Reihenfolge) */
function rv_sort(array $rows, array $counts): array {
    $i = 0; $tmp = [];
    foreach ($rows as $r) $tmp[] = [$r, $i++];
    usort($tmp, fn($a, $b) => ($counts[$b[0][2]] ?? 0) <=> ($counts[$a[0][2]] ?? 0) ?: $a[1] <=> $b[1]);
    return array_map(fn($x) => $x[0], $tmp);
}
