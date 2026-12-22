<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Meldungen aus verschlüsselten Räumen (rooms.php) und Foto-Alben (albums.php): gemeinsame Teile.
 *  Bestätigt = die Webseite hat die Signatur der gemeldeten Person selbst geprüft. Sonst – nur wenn die App `unverified: 1` schickt – „nicht
 *  bestätigt“: der Inhalt stammt dann allein von der meldenden Person. Solche Meldungen lösen nichts automatisch aus, stehen hinter den
 *  bestätigten, und bei Alben wird kein Bild gespeichert (nur Verweis auf das verschlüsselte Bild + Begründung).
 *  Der signierte Zeitpunkt ist Angabe des Absenders: er ist Teil der Signatur, entscheidet aber nicht über „bestätigt“.
 *  Meldungen über sich selbst sieht und erledigt niemand (wie „nicht gefunden“, damit niemand davon erfährt; Ausnahme: Besitzerin der Webseite).
 *  Schema: nur zusätzliche Spalten, wiederholbar, SQLite und MySQL (ohne eigene Migrationsnummer, wie gq_schema in gcqueer.php).
 */
require_once __DIR__ . '/nexuscomm.php';

/**
 * Höchstens so viele nicht bestätigte Meldungen je Person in 24 Stunden (Räume und Alben zusammen). 5: der Fall ist die Ausnahme (Signatur
 * fehlt oder passt nicht); das reicht für einen Vorfall mit mehreren Nachrichten, ein Konto kann das Team aber nicht fluten.
 */
const ER_UNVERIFIED_DAY = 5;
const ER_DONE_DAYS = 30;   // erledigte Raum-Meldung: Text und Begründung so lange, danach leer (Alben: AL_EVIDENCE_DAYS)
const ER_OPEN_DAYS = 90;   // offen, aber nicht bestätigt oder Bild schon gelöscht: so lange, danach geschlossen und geleert
const ER_NOTICE = '⚠ Nicht bestätigt – der Text stammt von der meldenden Person und kann gefälscht sein';
const ER_MSG_UNVERIFIED = 'Gemeldet – als „nicht bestätigt“. Die Webseite konnte den Inhalt nicht prüfen; das Team sieht diesen Hinweis.';
const ER_MSG_UNVERIFIED_PHOTO = 'Gemeldet – als „nicht bestätigt“. Die Webseite konnte das Bild nicht prüfen und speichert es deshalb nicht; das Team sieht nur den Verweis auf das Bild im Album und deine Begründung.';
const ER_MSG_STAFF = 'Die gemeldete Person gehört selbst zum Team – sie sieht diese Meldung nicht. Wende dich in schweren Fällen bitte zusätzlich direkt an GhostNode.';

function er_db(): PDO { er_schema(); return nc_db(); }
function er_schema(): void {
    static $done = false;
    if ($done) return;
    $db = nc_db();
    foreach ([['comm_room_enc_reports', 'unverified'], ['album_reports', 'unverified'], ['comm_room_enc_reports', 'resolved']] as [$t, $c]) {
        if (in_array($c, db_columns($db, $t), true)) continue;
        try { $db->exec("ALTER TABLE $t ADD COLUMN $c INTEGER NOT NULL DEFAULT 0"); }
        catch (Throwable $e) { if (!in_array($c, db_columns($db, $t), true)) throw $e; }   // gleichzeitig angelegt
    }
    $done = true;
}
/** alle Kennungen der Person – Doppel-Prüfung und Tagesgrenze lassen sich so nicht über eine zweite Kennung umgehen */
function er_ids(string $vrc): array { return array_values(array_unique(array_merge([strtolower($vrc)], array_map('strtolower', nc_person_ids($vrc))))); }
function er_in(array $ids): string { return implode(',', array_fill(0, count($ids), '?')); }
/** Kennungen, deren Meldungen diese Person nicht bearbeiten darf: die eigenen ([] = keine, Besitzerin der Webseite) */
function er_self_ids(array $who): array { $v = (string)$who['vrc_id']; return nw_is_owner($v) ? [] : er_ids($v); }
/** Sperre je Person: Prüfen und Eintragen passieren atomar */
function er_lock(string $vrc) {
    $ids = er_ids($vrc); sort($ids);
    $h = @fopen(nc_dir() . '/lock_report_' . substr(hash('sha256', $ids[0]), 0, 16), 'c');
    if ($h) flock($h, LOCK_EX);
    return $h;
}
function er_unlock($h): void { if (is_resource($h)) { flock($h, LOCK_UN); fclose($h); } }
/**
 * Öffentlicher Signatur-Schlüssel des Absender-Geräts (32 Byte) oder ''. Ist das Gerät nicht mehr angemeldet, zählt der Schlüssel, den die App
 * der meldenden Person kennt ($given, `ik_sig`): die Geräte-Kennung in der Zeile ist der Anfang von sha256(Schlüssel) (nexuschat.php „publish“)
 * und wurde beim Senden gegen das Konto geprüft – ein anderer Schlüssel passt nicht dazu. So braucht es keine gespeicherten alten Schlüssel.
 */
function er_device_key(string $device, string $author, string $given): string {
    $st = nc_db()->prepare('SELECT ik_sig FROM chat_devices WHERE device_id = ? AND LOWER(vrc_id) = ?'); $st->execute([$device, strtolower($author)]);
    $k = base64_decode((string)$st->fetchColumn(), true); $st->closeCursor();
    if ($k !== false && strlen($k) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) return $k;
    $k = base64_decode($given, true);
    return $k !== false && strlen($k) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && strlen($device) === 16 && hash_equals($device, substr(hash('sha256', $k), 0, 16)) ? $k : '';
}
function er_sig_ok(string $key, string $sigB64, string $payload): bool {
    $s = base64_decode($sigB64, true);
    if ($key === '' || $s === false || strlen($s) !== SODIUM_CRYPTO_SIGN_BYTES) return false;
    try { return sodium_crypto_sign_verify_detached($s, $payload, $key); } catch (SodiumException $e) { return false; }
}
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
/** Fristen der Raum-Meldungen (läuft beim Melden und beim Öffnen der Warteschlange mit; Alben: al_cleanup) */
function er_cleanup(?int $now = null): void {
    $now = $now ?? time(); $db = er_db();
    $db->prepare("UPDATE comm_room_enc_reports SET status = 'done', resolver = 'abgelaufen', resolved = ?, plaintext = '', reason = '' WHERE status = 'open' AND unverified = 1 AND created < ?")->execute([$now, $now - ER_OPEN_DAYS * 86400]);
    $db->prepare("UPDATE comm_room_enc_reports SET plaintext = '', reason = '' WHERE status = 'done' AND ((resolved > 0 AND resolved < ?) OR (resolved = 0 AND created < ?)) AND (plaintext <> '' OR reason <> '')")->execute([$now - ER_DONE_DAYS * 86400, $now - ER_DONE_DAYS * 86400]);
}
/** eigene Meldungen für den Datenexport (nur die Seite der meldenden Person) */
function er_export(string $table, string $vrc): array {
    $st = er_db()->prepare('SELECT * FROM ' . $table . ' WHERE reporter = ? ORDER BY id'); $st->execute([strtolower($vrc)]);
    return array_map(fn($r) => array_filter(['id' => (int)$r['id'], 'channel' => (int)($r['room_id'] ?? 0), 'message' => (int)($r['enc_id'] ?? 0), 'album' => (int)($r['album_id'] ?? 0), 'photo' => (int)($r['photo_id'] ?? 0)])
        + ['reason' => $r['reason'], 'text' => (string)($r['plaintext'] ?? ''), 'verified' => !(int)$r['unverified'], 'created' => date('c', (int)$r['created']), 'status' => $r['status']], $st->fetchAll(PDO::FETCH_ASSOC));
}
