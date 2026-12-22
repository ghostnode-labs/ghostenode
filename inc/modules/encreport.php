<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Meldungen aus verschlüsselten Räumen (rooms.php) und Foto-Alben (albums.php): gemeinsame Teile für „nicht bestätigte“ Meldungen.
 *  Bestätigt = die Webseite hat Zeit und Signatur selbst geprüft. Sonst – nur wenn die App `unverified: 1` schickt – „nicht bestätigt“:
 *  Inhalt stammt dann allein von der meldenden Person. Solche Meldungen lösen nichts automatisch aus und stehen hinter den bestätigten.
 *  Schema: nur eine zusätzliche Spalte, wiederholbar, SQLite und MySQL (ohne eigene Migrationsnummer, wie gq_schema in gcqueer.php).
 */
require_once __DIR__ . '/nexuscomm.php';

/**
 * Höchstens so viele nicht bestätigte Meldungen je Person in 24 Stunden (Räume und Alben zusammen). 5: der Fall ist die Ausnahme (Gerät
 * entfernt, falsche Uhr, zu langer Text); das reicht für einen Vorfall mit mehreren Nachrichten, ein Konto kann das Team aber nicht fluten.
 */
const ER_UNVERIFIED_DAY = 5;
const ER_NOTICE = '⚠ Nicht bestätigt – der Text stammt von der meldenden Person und kann gefälscht sein';
const ER_MSG_UNVERIFIED = 'Gemeldet – als „nicht bestätigt“. Die Webseite konnte den Inhalt nicht prüfen; das Team sieht diesen Hinweis.';

function er_db(): PDO { er_schema(); return nc_db(); }
function er_schema(): void {
    static $done = false;
    if ($done) return;
    $db = nc_db();
    foreach (['comm_room_enc_reports', 'album_reports'] as $t) {
        if (in_array('unverified', db_columns($db, $t), true)) continue;
        try { $db->exec("ALTER TABLE $t ADD COLUMN unverified INTEGER NOT NULL DEFAULT 0"); }
        catch (Throwable $e) { if (!in_array('unverified', db_columns($db, $t), true)) throw $e; }   // gleichzeitig angelegt
    }
    $done = true;
}
/** alle Kennungen der Person – Doppel-Prüfung und Tagesgrenze lassen sich so nicht über eine zweite Kennung umgehen */
function er_ids(string $vrc): array { return array_values(array_unique(array_merge([strtolower($vrc)], array_map('strtolower', nc_person_ids($vrc))))); }
function er_in(array $ids): string { return implode(',', array_fill(0, count($ids), '?')); }
/** Sperre je Person: Prüfen und Eintragen passieren atomar */
function er_lock(string $vrc) {
    $ids = er_ids($vrc); sort($ids);
    $h = @fopen(nc_dir() . '/lock_report_' . substr(hash('sha256', $ids[0]), 0, 16), 'c');
    if ($h) flock($h, LOCK_EX);
    return $h;
}
function er_unlock($h): void { if (is_resource($h)) { flock($h, LOCK_UN); fclose($h); } }
/** true = die Tagesgrenze für nicht bestätigte Meldungen ist erreicht */
function er_day_full(array $ids, ?int $now = null): bool {
    $since = ($now ?? time()) - 86400; $n = 0;
    foreach (['comm_room_enc_reports', 'album_reports'] as $t) {
        $st = er_db()->prepare('SELECT COUNT(*) FROM ' . $t . ' WHERE unverified = 1 AND created > ? AND reporter IN (' . er_in($ids) . ')'); $st->execute(array_merge([$since], $ids));
        $n += (int)$st->fetchColumn(); $st->closeCursor();
    }
    return $n >= ER_UNVERIFIED_DAY;
}
function er_day_msg(): string { return 'Höchstens ' . ER_UNVERIFIED_DAY . ' nicht bestätigte Meldungen in 24 Stunden – bitte wende dich direkt an das Team.'; }
