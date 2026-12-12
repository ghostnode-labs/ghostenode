<?php
declare(strict_types=1);
/**
 * 9.9 🔞 Vorlagen-Bibliothek (adult.php) – Lizenz-Hinweise und Meldeweg. Nur für Konten mit Verified 18+ UND NSFW ($who['_nsfw']).
 *   • Lizenz je Vorlage: frei anpassen · mit Namensnennung · nur privat · nicht weitergeben (Standard: frei anpassen).
 *     Nur die Person, die geteilt hat, legt sie fest; angezeigt in App und Nexus Web.
 *   • Melden: feste Gründe + kurze Notiz, eine Meldung je Person und Vorlage, höchstens 20 am Tag, nicht die eigene.
 *     Ab 3 Meldungen verschiedener Personen – oder sofort beim Grund „minor“ (Hinweis auf Minderjährige) – wird die Vorlage
 *     zurückgehalten (status 'pending') und landet in der Prüf-Warteschlange der Mods; deren Entscheidung schließt die Meldungen.
 * Eigenes Schema-Flag (additiv, keine Daten gelöscht); läuft über nc_db() mit SQLite und MySQL/MariaDB.
 */
require_once __DIR__ . '/adult.php';

const AD99_SCHEMA = '1';
const AD99_LIC = ['adapt' => '✏ Frei anpassen', 'credit' => '👤 Mit Namensnennung', 'private' => '🔒 Nur privat nutzen', 'nopass' => '⛔ Nicht weitergeben'];
const AD99_REASONS = ['minor' => 'Hinweis auf Minderjährige', 'consent' => 'Ohne Einverständnis / Grenzen verletzt', 'copyright' => 'Fremdes Werk / Urheberrecht', 'harm' => 'Gefährlich oder verletzend', 'spam' => 'Spam / Werbung', 'other' => 'Sonstiges'];
const AD99_HOLD_AT = 3;
const AD99_DAY_MAX = 20;

function ad99_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    ad_schema();
    $db = nc_db();
    if (setting('adult99_schema', '0') === AD99_SCHEMA && in_array('adult_tpl_reports', db_tables($db), true)) return;
    $db->exec("
        CREATE TABLE IF NOT EXISTS adult_tpl_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, tpl_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, reason TEXT NOT NULL, note TEXT NOT NULL DEFAULT '',
            created INTEGER NOT NULL, resolved INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_ad_rep_tpl ON adult_tpl_reports(tpl_id);
        CREATE INDEX IF NOT EXISTS idx_ad_rep_who ON adult_tpl_reports(vrc_id);
    ");
    try { $db->exec("ALTER TABLE adult_templates ADD COLUMN license TEXT NOT NULL DEFAULT 'adapt'"); } catch (Throwable $e) { /* gibt es schon */ }
    set_setting('adult99_schema', AD99_SCHEMA);
}

function ad99_license(array $r): string { $l = (string)($r['license'] ?? 'adapt'); return isset(AD99_LIC[$l]) ? $l : 'adapt'; }

/** Felder für ad_tpl_pub(): Lizenz, eigene Meldung, offene Meldungen (nur Mods) */
function ad99_pub(array $r, array $who): array {
    ad99_schema();
    $o = ['license' => ad99_license($r), 'license_label' => AD99_LIC[ad99_license($r)]];
    $st = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ? AND vrc_id = ?'); $st->execute([$r['id'], $who['vrc_id']]);
    $o['reported'] = (int)$st->fetchColumn() > 0;
    if (!empty($who['_mod'])) {
        $st = nc_db()->prepare('SELECT reason, note, created FROM adult_tpl_reports WHERE tpl_id = ? AND resolved = 0 ORDER BY id'); $st->execute([$r['id']]);
        $o['reports'] = array_map(fn($x) => ['reason' => (string)$x['reason'], 'label' => AD99_REASONS[$x['reason']] ?? '?', 'note' => (string)$x['note'], 'created' => (int)$x['created']], $st->fetchAll(PDO::FETCH_ASSOC));
    }
    return $o;
}

function ad99_set_license(array $who, int $id, string $lic): array {
    ad_need($who); ad99_schema();
    if (!isset(AD99_LIC[$lic])) throw new NcError('Unbekannte Lizenz.');
    $r = ad_tpl_row($id);
    if ($r['author'] !== $who['vrc_id']) throw new NcError('Die Lizenz legt nur die Person fest, die die Vorlage geteilt hat.');
    nc_db()->prepare('UPDATE adult_templates SET license = ?, updated = ? WHERE id = ?')->execute([$lic, time(), $id]);
    return ['item' => ad_tpl_pub(ad_tpl_row($id), $who, true), 'msg' => '📜 Lizenz: ' . AD99_LIC[$lic]];
}

function ad99_report(array $who, int $id, string $reason, string $note): array {
    ad_need($who); ad99_schema();
    if (!isset(AD99_REASONS[$reason])) throw new NcError('Bitte einen Grund wählen.');
    $r = ad_tpl_row($id);
    if ($r['status'] !== 'ok' && $r['status'] !== 'pending') throw new NcError('Vorlage nicht gefunden.');
    if ($r['author'] === $who['vrc_id']) throw new NcError('Die eigene Vorlage kannst du löschen statt melden.');
    $db = nc_db();
    $st = $db->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ? AND vrc_id = ?'); $st->execute([$id, $who['vrc_id']]);
    if ((int)$st->fetchColumn() > 0) throw new NcError('Du hast diese Vorlage schon gemeldet – danke!');
    $st = $db->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE vrc_id = ? AND created > ?'); $st->execute([$who['vrc_id'], time() - 86400]);
    if ((int)$st->fetchColumn() >= AD99_DAY_MAX) throw new NcError('Höchstens ' . AD99_DAY_MAX . ' Meldungen am Tag.');
    $db->prepare('INSERT INTO adult_tpl_reports (tpl_id, vrc_id, reason, note, created) VALUES (?, ?, ?, ?, ?)')->execute([$id, $who['vrc_id'], $reason, nc_cut($note, 300), time()]);
    $st = $db->prepare('SELECT COUNT(DISTINCT vrc_id) FROM adult_tpl_reports WHERE tpl_id = ? AND resolved = 0'); $st->execute([$id]);
    $held = false;
    if ($r['status'] === 'ok' && ($reason === 'minor' || (int)$st->fetchColumn() >= AD99_HOLD_AT)) {
        $db->prepare("UPDATE adult_templates SET status = 'pending' WHERE id = ? AND status = 'ok'")->execute([$id]);
        $held = true;
    }
    return ['msg' => $held ? '⚑ Gemeldet – die Vorlage ist bis zur Prüfung ausgeblendet.' : '⚑ Gemeldet – das Mod-Team schaut es sich an.', 'held' => $held];
}

/** Mods: gemeldete Vorlagen (auch noch sichtbare) */
function ad99_reports(array $who): array {
    nc_require_mod($who); nc_need_nsfw($who); ad99_schema();   // 18+-Inhalte sehen auch Mods nur mit eigener Freigabe
    $st = nc_db()->prepare('SELECT DISTINCT tpl_id FROM adult_tpl_reports WHERE resolved = 0 ORDER BY tpl_id LIMIT 100'); $st->execute();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $tid) { try { $out[] = ad_tpl_pub(ad_tpl_row((int)$tid), $who, true); } catch (NcError $e) { /* gelöscht */ } }
    return ['items' => $out, 'reasons' => AD99_REASONS];
}

/** Mods: Entscheidung (Freigeben / Ausblenden) schließt alle offenen Meldungen der Vorlage */
function ad99_resolve(int $id): void {
    ad99_schema();
    nc_db()->prepare('UPDATE adult_tpl_reports SET resolved = 1 WHERE tpl_id = ? AND resolved = 0')->execute([$id]);
}

function ad99_open_reports(int $id): int {
    ad99_schema();
    $st = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ? AND resolved = 0'); $st->execute([$id]);
    return (int)$st->fetchColumn();
}

/** Aufräumen beim Löschen einer Vorlage */
function ad99_forget(int $id): void {
    ad99_schema();
    nc_db()->prepare('DELETE FROM adult_tpl_reports WHERE tpl_id = ?')->execute([$id]);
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
