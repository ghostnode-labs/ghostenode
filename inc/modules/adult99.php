<?php
declare(strict_types=1);
/**
 * 9.9 🔞 Vorlagen-Bibliothek (adult.php) – Lizenz-Hinweise und Meldeweg. Nur für Konten mit Verified 18+ UND NSFW ($who['_nsfw']).
 *   • Lizenz je Vorlage: frei anpassen · mit Namensnennung · nur privat · nicht weitergeben (Standard: frei anpassen).
 *     Nur die Person, die geteilt hat, legt sie fest; angezeigt in App und Nexus Web.
 *   • Melden: nur sichtbare Vorlagen (status 'ok'), feste Gründe + kurze Notiz, eine Meldung je Person und Vorlage, höchstens 20 am Tag,
 *     nicht die eigene. Zurückgehalten (status 'pending' → Prüf-Warteschlange der Mods) wird
 *       – ab 3 Meldungen verschiedener zuverlässiger Personen, nach einer Mod-Freigabe schon ab 2 neuen;
 *       – sofort beim Grund „minor“ (Hinweis auf Minderjährige) – aber nur von zuverlässigen Personen und höchstens 3× je Person und Tag.
 *     Begründung: Der Sofort-Rückhalt ist der wirksamste Schutz, darf aber nicht zum Zensur-Werkzeug werden. Meldungen
 *     unzuverlässiger Personen gehen deshalb NICHT verloren: sie landen bei den Mods (Minderjährigen-Hinweise ganz oben), lösen
 *     nur nichts automatisch aus. Unzuverlässig = in 180 Tagen mindestens 3 von Mods abgelehnte Meldungen und mehr abgelehnte als bestätigte.
 *   • Mod-Entscheidung (nur Mods mit eigener 18+-Freigabe) schließt die offenen Meldungen und bewertet sie (bestätigt / abgelehnt).
 *   • Löscht die teilende Person eine Vorlage mit offenen oder bestätigten Meldungen oder eine von Mods ausgeblendete, wird sie nur
 *     weich gelöscht (status 'deleted', unsichtbar, bleibt 'deleted' auch nach einer Mod-Entscheidung) – die Meldungen bleiben für
 *     die Mods. Nach 90 Tagen wird sie endgültig gelöscht; Meldungs-Ergebnisse (Zuverlässigkeit) und Sperr-Hash bleiben.
 *   • Sperrliste adult_tpl_blocked (nur Hash + Grund + Zeit, kein Personenbezug): NUR von Mods bestätigte Inhalte (Ausblenden,
 *     Mod-Löschung, Meldung mit Ergebnis „bestätigt“) – auch nach dem endgültigen Löschen bzw. „alle 18+-Daten löschen“.
 *     Gleicher Inhalt landet beim Hochladen sofort in der Prüfung. Solange eine Vorlage nur offene (unbestätigte) Meldungen hat,
 *     gilt die Sperre vorläufig und nur für NEUE Uploads (nicht für das Bearbeiten bestehender Vorlagen) – so kann eine grobe Kopie
 *     mit einer bestellten Meldung keine fremde, ältere Vorlage blockieren. Gibt ein Mod eine Vorlage frei, wird die Sperre ihres
 *     Hashes aufgehoben (protokolliert).
 *   • Protokoll: über log_record_nsfw (altes Protokoll nur „🔞 ***“; Einzelheiten mit VRChat-IDs im Ereignis-Log, das nach der Frist
 *     audit_keep_days – Voreinstellung 365 Tage, mindestens 30 – gelöscht wird; Mod-Entscheidungen zusätzlich maskiert im Audit-Log).
 *   • Endgültig gelöschte Vorlagen: Meldungen bleiben mit tpl_id = 0 (nur Ergebnis für die Zuverlässigkeit). GRENZE: Der Hash ist eine Hürde, keine sichere Erkennung – er nimmt den Ablauf normalisiert (Muster,
 *     Stärke auf 10 % gerundet, Dauer auf 15 s, Pausen; Reihenfolge, Runden, Steigerung, Tempo, Titel und Beschreibung zählen nicht;
 *     Fantasien: Wörter von Ort, Stimmung und Rollen, klein, sortiert). Wer den Inhalt wirklich umbaut, kommt durch – dafür bleiben
 *     Wortfilter, Meldungen und Mods.
 *   • Mod-Entscheidungen, Mod-Löschungen und jeder Minderjährigen-Hinweis gehen ins Protokoll (audit()).
 * Eigenes Schema-Flag (additiv, keine Daten gelöscht); läuft über nc_db() mit SQLite und MySQL/MariaDB.
 */
require_once __DIR__ . '/adult.php';

const AD99_SCHEMA = '3';
const AD99_SOFT_DAYS = 90;       // weich gelöschte Vorlagen danach endgültig löschen
const AD99_LIC = ['adapt' => '✏ Frei anpassen', 'credit' => '👤 Mit Namensnennung', 'private' => '🔒 Nur privat nutzen', 'nopass' => '⛔ Nicht weitergeben'];
const AD99_REASONS = ['minor' => 'Hinweis auf Minderjährige', 'consent' => 'Ohne Einverständnis / Grenzen verletzt', 'copyright' => 'Fremdes Werk / Urheberrecht', 'harm' => 'Gefährlich oder verletzend', 'spam' => 'Spam / Werbung', 'other' => 'Sonstiges'];
const AD99_HOLD_AT = 3;          // Meldungen verschiedener zuverlässiger Personen bis zum Zurückhalten
const AD99_REHOLD_AT = 2;        // … nach einer Mod-Freigabe (nur neue Meldungen zählen)
const AD99_DAY_MAX = 20;         // Meldungen je Person und Tag
const AD99_MINOR_DAY = 3;        // Sofort-Rückhalte wegen Minderjährigen-Hinweis je Person und Tag
const AD99_REL_DAYS = 180;       // Zeitraum für die Zuverlässigkeit
const AD99_REL_MIN_REJECTED = 3;

function ad99_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    ad_schema();
    $db = nc_db();
    if (setting('adult99_schema', '0') === AD99_SCHEMA && in_array('adult_tpl_reports', db_tables($db), true)) return;
    $db->exec("
        CREATE TABLE IF NOT EXISTS adult_tpl_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, tpl_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, reason TEXT NOT NULL, note TEXT NOT NULL DEFAULT '',
            created INTEGER NOT NULL, resolved INTEGER NOT NULL DEFAULT 0, outcome TEXT NOT NULL DEFAULT '', counted INTEGER NOT NULL DEFAULT 1, instant INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_ad_rep_tpl ON adult_tpl_reports(tpl_id);
        CREATE INDEX IF NOT EXISTS idx_ad_rep_who ON adult_tpl_reports(vrc_id);
    ");
    foreach (["ALTER TABLE adult_templates ADD COLUMN license TEXT NOT NULL DEFAULT 'adapt'", "ALTER TABLE adult_templates ADD COLUMN chash TEXT NOT NULL DEFAULT ''",
        'ALTER TABLE adult_templates ADD COLUMN reviewed_at INTEGER NOT NULL DEFAULT 0', "ALTER TABLE adult_tpl_reports ADD COLUMN outcome TEXT NOT NULL DEFAULT ''",
        'ALTER TABLE adult_tpl_reports ADD COLUMN counted INTEGER NOT NULL DEFAULT 1', 'ALTER TABLE adult_tpl_reports ADD COLUMN instant INTEGER NOT NULL DEFAULT 0'] as $sql) {
        try { $db->exec($sql); } catch (Throwable $e) { /* gibt es schon */ }
    }
    $db->exec("CREATE TABLE IF NOT EXISTS adult_tpl_blocked (id INTEGER PRIMARY KEY AUTOINCREMENT, chash TEXT NOT NULL, reason TEXT NOT NULL, created INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS idx_ad_blk_hash ON adult_tpl_blocked(chash);");
    // Altbestand: Hash (neue Normalisierung) nachtragen und schon gesperrte Inhalte in die Sperrliste übernehmen
    foreach ($db->query('SELECT id, kind, body, status FROM adult_templates')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $h = ad99_hash((string)$r['kind'], (string)$r['body']);
        $db->prepare('UPDATE adult_templates SET chash = ? WHERE id = ?')->execute([$h, $r['id']]);
        if (in_array($r['status'], ['hidden', 'deleted'], true)) ad99_block($h, (string)$r['status']);
    }
    set_setting('adult99_schema', AD99_SCHEMA);
}

/** Hash in die Sperrliste (einmal je Hash und Grund) – kein Personenbezug */
function ad99_block(string $hash, string $reason): void {
    if ($hash === '') return;
    $db = nc_db();
    $st = $db->prepare('SELECT COUNT(*) FROM adult_tpl_blocked WHERE chash = ? AND reason = ?'); $st->execute([$hash, $reason]);
    if ((int)$st->fetchColumn() === 0) $db->prepare('INSERT INTO adult_tpl_blocked (chash, reason, created) VALUES (?, ?, ?)')->execute([$hash, mb_substr($reason, 0, 20), time()]);
}
function ad99_block_row(array $r, string $reason): void { ad99_schema(); ad99_block((string)($r['chash'] ?? '') ?: ad99_hash((string)$r['kind'], (string)$r['body']), $reason); }

/** 18+-Protokoll: altes audit_log nur „🔞 ***“, Einzelheiten im Ereignis-Log (Frist audit_keep_days) bzw. maskiert im Audit-Log ($admin) */
function ad99_audit(string $what, string $target, string $detail, string $level = 'info', bool $admin = false): void {
    try {
        require_once APP_ROOT . '/inc/core/logs.php';
        log_record_nsfw('18+-Vorlagen: ' . $what, ['target' => $target, 'detail' => $detail, 'level' => $level], $admin);
    } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}
/** Mod-Freigabe: Sperre dieses Inhalts aufheben */
function ad99_unblock(string $hash, string $by): void {
    if ($hash === '') return;
    $st = nc_db()->prepare('DELETE FROM adult_tpl_blocked WHERE chash = ?'); $st->execute([$hash]);
    if ($st->rowCount()) ad99_audit('Sperre aufgehoben (Mod-Freigabe)', substr($hash, 0, 12), 'von ' . $by, 'warn', true);
}
function ad99_license(array $r): string { $l = (string)($r['license'] ?? 'adapt'); return isset(AD99_LIC[$l]) ? $l : 'adapt'; }
function ad99_is_mod18(array $who): bool { return nc_mod18($who) && !empty($who['_nsfw']); }   // wirksamer 18+-Moderator (adult_mod_ok) mit eigenem NSFW
/** Mod-Listen und -Entscheidungen zu Vorlagen (immer 18+) */
function ad99_need_mod18(array $who): void { nc_require_mod($who); nc_need_nsfw($who); if (!nc_mod18($who)) throw new NcError('Dafür brauchst du das Recht „18+-Moderator“.'); }

/** Felder für ad_tpl_pub(): Lizenz, eigene Meldung, offene Meldungen (nur Mods mit 18+-Freigabe) */
function ad99_pub(array $r, array $who): array {
    ad99_schema();
    $o = ['license' => ad99_license($r), 'license_label' => AD99_LIC[ad99_license($r)]];
    $st = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ? AND vrc_id = ?'); $st->execute([$r['id'], $who['vrc_id']]);
    $o['reported'] = (int)$st->fetchColumn() > 0;
    if (ad99_is_mod18($who)) {
        $st = nc_db()->prepare('SELECT reason, note, created, counted FROM adult_tpl_reports WHERE tpl_id = ? AND resolved = 0 ORDER BY id'); $st->execute([$r['id']]);
        $o['reports'] = array_map(fn($x) => ['reason' => (string)$x['reason'], 'label' => AD99_REASONS[$x['reason']] ?? '?', 'note' => (string)$x['note'], 'created' => (int)$x['created'],
            'reliable' => (int)$x['counted'] === 1], $st->fetchAll(PDO::FETCH_ASSOC));
    }
    return $o;
}

// ---------- Inhalts-Hash (erneutes Hochladen) ----------
function ad99_hash(string $kind, string $body): string {
    $b = json_decode($body, true); if (!is_array($b)) $b = [];
    if ($kind === 'fantasy') {
        $txt = implode(' ', [(string)($b['place'] ?? ''), (string)($b['mood'] ?? ''), ...array_map(fn($x) => ($x['name'] ?? '') . ' ' . ($x['desc'] ?? ''), (array)($b['roles'] ?? []))]);
        $w = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($txt), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($w); $norm = implode(' ', array_unique($w));
    } else {
        $parts = [];
        foreach ((array)($b['steps'] ?? []) as $st) {
            $sec = (int)round(max(0, (int)($st['seconds'] ?? 0)) / 15);
            $parts[] = !empty($st['pause']) ? 'p|' . $sec : (string)($st['pattern'] ?? '') . '|' . (int)round((int)($st['strength'] ?? 0) / 10) . '|' . $sec;
        }
        sort($parts); $norm = implode(';', $parts);
    }
    return hash('sha256', $kind . "\n" . $norm);
}
/** gleicher Inhalt einer ausgeblendeten, weich gelöschten oder gemeldet zurückgehaltenen Vorlage? */
function ad99_hash_blocked(string $hash, int $except = 0): bool {
    ad99_schema();
    $st = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_blocked WHERE chash = ?'); $st->execute([$hash]);
    if ((int)$st->fetchColumn() > 0) return true;
    if ($except > 0) return false;   // vorläufige Sperre (nur offene Meldungen) gilt nur für neue Uploads
    $st = nc_db()->prepare("SELECT COUNT(*) FROM adult_templates t WHERE t.chash = ? AND t.status IN ('pending', 'deleted') AND EXISTS (SELECT 1 FROM adult_tpl_reports r WHERE r.tpl_id = t.id AND r.resolved = 0)");
    $st->execute([$hash]);
    return (int)$st->fetchColumn() > 0;
}
function ad99_set_hash(int $id, string $hash): void { ad99_schema(); nc_db()->prepare('UPDATE adult_templates SET chash = ? WHERE id = ?')->execute([$hash, $id]); }

function ad99_set_license(array $who, int $id, string $lic): array {
    ad_need($who); ad99_schema();
    if (!isset(AD99_LIC[$lic])) throw new NcError('Unbekannte Lizenz.');
    $r = ad_tpl_row($id);
    if ($r['author'] !== $who['vrc_id'] || $r['status'] === 'deleted') throw new NcError('Die Lizenz legt nur die Person fest, die die Vorlage geteilt hat.');
    nc_db()->prepare('UPDATE adult_templates SET license = ?, updated = ? WHERE id = ?')->execute([$lic, time(), $id]);
    return ['item' => ad_tpl_pub(ad_tpl_row($id), $who, true), 'msg' => '📜 Lizenz: ' . AD99_LIC[$lic]];
}

// ---------- Zuverlässigkeit ----------
/** zuverlässig, solange nicht ≥ 3 abgelehnte Meldungen in 180 Tagen UND mehr abgelehnte als bestätigte */
function ad99_reliable(string $vid): bool {
    ad99_schema();
    $st = nc_db()->prepare("SELECT SUM(CASE WHEN outcome = 'rejected' THEN 1 ELSE 0 END) AS rej, SUM(CASE WHEN outcome = 'upheld' THEN 1 ELSE 0 END) AS up
        FROM adult_tpl_reports WHERE vrc_id = ? AND created > ?");
    $st->execute([$vid, time() - AD99_REL_DAYS * 86400]);
    $x = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $rej = (int)($x['rej'] ?? 0); $up = (int)($x['up'] ?? 0);
    return !($rej >= AD99_REL_MIN_REJECTED && $rej > $up);
}

function ad99_report(array $who, int $id, string $reason, string $note): array {
    ad_need($who); ad99_schema();
    if (!isset(AD99_REASONS[$reason])) throw new NcError('Bitte einen Grund wählen.');
    $r = ad_tpl_row($id);
    if ($r['status'] !== 'ok') throw new NcError('Vorlage nicht gefunden.');   // nur, was die Person gerade sehen darf
    if ($r['author'] === $who['vrc_id']) throw new NcError('Die eigene Vorlage kannst du löschen statt melden.');
    $db = nc_db(); $now = time();
    $st = $db->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ? AND vrc_id = ?'); $st->execute([$id, $who['vrc_id']]);
    if ((int)$st->fetchColumn() > 0) throw new NcError('Du hast diese Vorlage schon gemeldet – danke!');
    $st = $db->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE vrc_id = ? AND created > ?'); $st->execute([$who['vrc_id'], $now - 86400]);
    if ((int)$st->fetchColumn() >= AD99_DAY_MAX) throw new NcError('Höchstens ' . AD99_DAY_MAX . ' Meldungen am Tag.');
    $reliable = ad99_reliable($who['vrc_id']);
    $instant = false;
    if ($reason === 'minor' && $reliable) {
        $st = $db->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE vrc_id = ? AND instant = 1 AND created > ?'); $st->execute([$who['vrc_id'], $now - 86400]);
        $instant = (int)$st->fetchColumn() < AD99_MINOR_DAY;
    }
    $db->prepare('INSERT INTO adult_tpl_reports (tpl_id, vrc_id, reason, note, created, counted, instant) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$id, $who['vrc_id'], $reason, nc_cut($note, 300), $now, $reliable ? 1 : 0, $instant ? 1 : 0]);
    $st = $db->prepare('SELECT COUNT(DISTINCT vrc_id) FROM adult_tpl_reports WHERE tpl_id = ? AND resolved = 0 AND counted = 1'); $st->execute([$id]);
    $need = (int)($r['reviewed_at'] ?? 0) > 0 ? AD99_REHOLD_AT : AD99_HOLD_AT;
    $held = false;
    if ($instant || (int)$st->fetchColumn() >= $need) {
        $db->prepare("UPDATE adult_templates SET status = 'pending' WHERE id = ? AND status = 'ok'")->execute([$id]);
        $held = true;
    }
    if ($reason === 'minor') ad99_audit('Hinweis auf Minderjährige', 'Vorlage #' . $id, 'gemeldet von ' . $who['vrc_id'] . ' · ' . ($held ? 'zurückgehalten' : 'an Mods (' . ($reliable ? 'Tageslimit erreicht' : 'Melder unzuverlässig') . ')'), 'warn');
    if ($reason === 'minor') { try { require_once __DIR__ . '/gwfmod.php'; gwf_urgent(); } catch (Throwable $e) { error_log('adult99: Hinweis – ' . get_class($e)); } }
    return ['msg' => $held ? '⚑ Gemeldet – die Vorlage ist bis zur Prüfung ausgeblendet.' : '⚑ Gemeldet – das Mod-Team schaut es sich an.', 'held' => $held];
}

/** Mods (mit 18+-Freigabe): gemeldete Vorlagen – auch noch sichtbare und weich gelöschte; Minderjährigen-Hinweise zuerst */
function ad99_reports(array $who): array {
    ad99_need_mod18($who); ad99_schema();
    ad99_cleanup();
    $st = nc_db()->prepare("SELECT tpl_id, MAX(CASE WHEN reason = 'minor' THEN 1 ELSE 0 END) AS urgent FROM adult_tpl_reports WHERE resolved = 0 GROUP BY tpl_id ORDER BY urgent DESC, tpl_id LIMIT 100");
    $st->execute();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) { try { $out[] = ad_tpl_pub(ad_tpl_row((int)$x['tpl_id']), $who, true) + ['urgent' => (int)$x['urgent'] === 1]; } catch (NcError $e) { /* weg */ } }
    return ['items' => $out, 'reasons' => AD99_REASONS];
}

/** Mod-Entscheidung schließt alle offenen Meldungen; $upheld = Meldungen bestätigt (ausgeblendet) oder abgelehnt (freigegeben) */
function ad99_resolve(int $id, bool $upheld): void {
    ad99_schema();
    nc_db()->prepare('UPDATE adult_tpl_reports SET resolved = 1, outcome = ? WHERE tpl_id = ? AND resolved = 0')->execute([$upheld ? 'upheld' : 'rejected', $id]);
    if (!$upheld) nc_db()->prepare('UPDATE adult_templates SET reviewed_at = ? WHERE id = ?')->execute([time(), $id]);
}

function ad99_open_reports(int $id): int {
    ad99_schema();
    $st = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ? AND resolved = 0'); $st->execute([$id]);
    return (int)$st->fetchColumn();
}

/** endgültiges Löschen einer Vorlage: Meldungen bleiben (Ergebnis zählt für die Zuverlässigkeit), offene werden ohne Ergebnis geschlossen */
function ad99_forget(int $id): void {
    ad99_schema();
    nc_db()->prepare('UPDATE adult_tpl_reports SET resolved = 1 WHERE tpl_id = ? AND resolved = 0')->execute([$id]);
    nc_db()->prepare('UPDATE adult_tpl_reports SET tpl_id = 0 WHERE tpl_id = ?')->execute([$id]);   // kein Bezug mehr zur (gelöschten) Vorlage
}
/** von Mods bestätigt? (ausgeblendet oder bestätigte Meldung) – nur dann fest sperren */
function ad99_confirmed(array $r): bool {
    if ($r['status'] === 'hidden') return true;
    $st = nc_db()->prepare("SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ? AND outcome = 'upheld'"); $st->execute([$r['id']]);
    return (int)$st->fetchColumn() > 0;
}
/** muss die teilende Person weich löschen? (offene/bestätigte Meldungen oder von Mods ausgeblendet) */
function ad99_soft_needed(array $r): bool {
    if ($r['status'] === 'hidden') return true;
    ad99_schema();
    $st = nc_db()->prepare("SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ? AND (resolved = 0 OR outcome = 'upheld')"); $st->execute([$r['id']]);
    return (int)$st->fetchColumn() > 0;
}
/** weich gelöschte Vorlagen nach 90 Tagen endgültig löschen (Hash bleibt in der Sperrliste, Meldungs-Ergebnisse bleiben) */
function ad99_cleanup(): int {
    ad99_schema();
    $db = nc_db();
    $st = $db->prepare("SELECT * FROM adult_templates WHERE status = 'deleted' AND updated < ?"); $st->execute([time() - AD99_SOFT_DAYS * 86400]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (ad99_confirmed($r)) ad99_block_row($r, 'upheld');
        ad99_forget((int)$r['id']);
        $db->prepare('DELETE FROM adult_tpl_votes WHERE tpl_id = ?')->execute([$r['id']]);
        $db->prepare('DELETE FROM adult_templates WHERE id = ?')->execute([$r['id']]);
        $n++;
    }
    return $n;
}
/** „alle 18+-Daten löschen“ (adult94): gemeldete/ausgeblendete Vorlagen der Person zuerst in die Sperrliste (nur Hash) */
function ad99_before_account_delete(string $vid): void {
    ad99_schema();
    $st = nc_db()->prepare('SELECT * FROM adult_templates WHERE author = ?'); $st->execute([strtolower($vid)]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { if (ad99_confirmed($r)) ad99_block_row($r, 'upheld'); ad99_forget((int)$r['id']); }
}

function ad99_action(array $who, string $a, array $in): ?array {
    switch ($a) {
        case 'tpl_license': return ad99_set_license($who, (int)($in['id'] ?? 0), (string)($in['license'] ?? ''));
        case 'tpl_report': return ad99_report($who, (int)($in['id'] ?? 0), (string)($in['reason'] ?? ''), (string)($in['note'] ?? ''));
        case 'tpl_reports': return ad99_reports($who);
        case 'tpl_meta': nc_need_nsfw($who); ad99_schema(); return ['licenses' => AD99_LIC, 'reasons' => AD99_REASONS];
    }
    return null;
}
