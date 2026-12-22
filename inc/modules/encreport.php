<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Meldungen aus verschlüsselten Räumen (rooms.php) und Foto-Alben (albums.php): gemeinsame Teile.
 *  Bestätigt = die Webseite hat die Signatur der gemeldeten Person selbst geprüft. Sonst – nur wenn die App `unverified: 1` schickt – „nicht
 *  bestätigt“: der Inhalt stammt dann allein von der meldenden Person. Solche Meldungen lösen nichts automatisch aus, stehen hinter den
 *  bestätigten, und bei Alben wird kein Bild gespeichert (nur Verweis auf das verschlüsselte Bild + Begründung).
 *  Der signierte Zeitpunkt ist Angabe des Absenders: er ist Teil der Signatur, entscheidet aber nicht über „bestätigt“.
 *  Meldungen über sich selbst sieht und erledigt niemand (wie „nicht gefunden“, damit niemand davon erfährt; Ausnahme: Besitzerin und RootAdmin, gwf_exempt).
 *  Verdacht auf Minderjährige (`category: "minor"` oder im Grund): zusätzlich eine eigene Zeile für das Team der Webseite (comm_team_reports)
 *  mit eigenem Stand und eigener Kopie des Inhalts – unabhängig vom Raum-Team und davon, ob Raum, Album oder Konto noch bestehen.
 *  Schema: nur zusätzliche Spalten bzw. Tabellen, wiederholbar, SQLite und MySQL (ohne eigene Migrationsnummer, wie gq_schema in gcqueer.php).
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
    $int = 'INTEGER NOT NULL DEFAULT 0'; $cat = "TEXT NOT NULL DEFAULT ''";
    foreach ([['comm_room_enc_reports', 'unverified', $int], ['album_reports', 'unverified', $int], ['comm_room_enc_reports', 'resolved', $int],
        ['comm_room_enc_reports', 'category', $cat], ['album_reports', 'category', $cat]] as [$t, $c, $def]) {
        if (in_array($c, db_columns($db, $t), true)) continue;
        try { $db->exec("ALTER TABLE $t ADD COLUMN $c $def"); }
        catch (Throwable $e) { if (!in_array($c, db_columns($db, $t), true)) throw $e; }   // gleichzeitig angelegt
    }
    // place/item: Kanal + Nachricht bzw. Album + Bild; content: Text der Raum-Nachricht (das Bild liegt als Datei al_file(id, 't'))
    $db->exec("CREATE TABLE IF NOT EXISTS comm_team_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, report_id INTEGER NOT NULL, place INTEGER NOT NULL, item INTEGER NOT NULL,
        author TEXT NOT NULL, reporter TEXT NOT NULL, reason TEXT NOT NULL, content TEXT NOT NULL, mime TEXT NOT NULL, size INTEGER NOT NULL DEFAULT 0, verified INTEGER NOT NULL DEFAULT 0,
        created INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'open', resolved INTEGER NOT NULL DEFAULT 0, resolver_uid INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL, UNIQUE (kind, report_id))");
    $done = true;
}
/** alle Kennungen der Person – Doppel-Prüfung und Tagesgrenze lassen sich so nicht über eine zweite Kennung umgehen */
function er_ids(string $vrc): array { return array_values(array_unique(array_merge([strtolower($vrc)], array_map('strtolower', nc_person_ids($vrc))))); }
function er_in(array $ids): string { return implode(',', array_fill(0, count($ids), '?')); }
/** Kennungen, deren Meldungen diese Person nicht bearbeiten darf: alle eigenen ([] = keine: Besitzerin und RootAdmin, wie in gwfmod) */
function er_self_ids(array $who): array {
    require_once __DIR__ . '/gwfmod.php';
    if (gwf_exempt($who)) return [];
    return array_values(array_unique(array_merge(er_ids((string)$who['vrc_id']), gwf_who_ids($who)[0])));
}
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
/** einziger Wert, den die App schicken kann; alles andere zählt wie „ohne Angabe“ */
function er_category($v): string { return $v === 'minor' ? 'minor' : ''; }
function er_urgent(string $reason, string $category): bool { require_once __DIR__ . '/gwfmod.php'; return gwf_urgent_text($reason, $category); }

/** Fristen der Raum-Meldungen (läuft beim Melden und beim Öffnen der Warteschlange mit; Alben: al_cleanup) */
function er_cleanup(?int $now = null): void {
    $now = $now ?? time(); $db = er_db();
    er_team_cleanup($now);
    $db->prepare("UPDATE comm_room_enc_reports SET status = 'done', resolver = 'abgelaufen', resolved = ?, plaintext = '', reason = '' WHERE status = 'open' AND unverified = 1 AND created < ?")->execute([$now, $now - ER_OPEN_DAYS * 86400]);
    $db->prepare("UPDATE comm_room_enc_reports SET plaintext = '', reason = '' WHERE status = 'done' AND ((resolved > 0 AND resolved < ?) OR (resolved = 0 AND created < ?)) AND (plaintext <> '' OR reason <> '')")->execute([$now - ER_DONE_DAYS * 86400, $now - ER_DONE_DAYS * 86400]);
}
/** eigene Meldungen für den Datenexport (nur die Seite der meldenden Person) */
function er_export(string $table, string $vrc): array {
    $st = er_db()->prepare('SELECT * FROM ' . $table . ' WHERE reporter = ? ORDER BY id'); $st->execute([strtolower($vrc)]);
    return array_map(fn($r) => array_filter(['id' => (int)$r['id'], 'channel' => (int)($r['room_id'] ?? 0), 'message' => (int)($r['enc_id'] ?? 0), 'album' => (int)($r['album_id'] ?? 0), 'photo' => (int)($r['photo_id'] ?? 0)])
        + ['reason' => $r['reason'], 'category' => (string)($r['category'] ?? ''), 'text' => (string)($r['plaintext'] ?? ''), 'verified' => !(int)$r['unverified'], 'created' => date('c', (int)$r['created']), 'status' => $r['status']], $st->fetchAll(PDO::FETCH_ASSOC));
}

// ---------------------------------------------------------------- Team der Webseite (Zentrale → 🔞 Meldungen)

/**
 * Dringende Meldung für das Team der Webseite ablegen bzw. ergänzen (je Quell-Meldung eine Zeile). Eine nachträglich bestätigte ersetzt Inhalt und
 * Grund und öffnet eine schon entschiedene wieder; sonst ändert sich nichts. $d: place, item, author, reporter, reason, content, bin (Bild|null),
 * mime, verified → true = neu wartend (dann Hinweis: gwf_urgent)
 */
function er_team_put(string $kind, int $reportId, array $d): bool {
    $db = er_db();
    $st = $db->prepare('SELECT id, status, verified FROM comm_team_reports WHERE kind = ? AND report_id = ?'); $st->execute([$kind, $reportId]);
    $old = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if ($old && ((int)$old['verified'] || !$d['verified'])) return false;
    $bin = (string)($d['bin'] ?? '');
    $row = [$d['reason'], (string)($d['content'] ?? ''), $bin !== '' ? (string)$d['mime'] : '', strlen($bin), $d['verified'] ? 1 : 0];
    $new = !$old || $old['status'] !== 'open';
    set_setting('er_team', '1');
    if (!$old) {
        $db->prepare("INSERT INTO comm_team_reports (kind, report_id, place, item, author, reporter, reason, content, mime, size, verified, created, status, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', '')")
            ->execute(array_merge([$kind, $reportId, (int)$d['place'], (int)$d['item'], $d['author'], $d['reporter']], $row, [time()]));
        $id = (int)$db->lastInsertId();
    } else {
        $id = (int)$old['id'];
        $db->prepare("UPDATE comm_team_reports SET reason = ?, content = ?, mime = ?, size = ?, verified = ?, status = 'open', resolved = 0, resolver_uid = 0, note = '' WHERE id = ?")->execute(array_merge($row, [$id]));
        if ($new) $db->prepare('UPDATE comm_team_reports SET created = ? WHERE id = ?')->execute([time(), $id]);
    }
    if ($bin !== '') {
        require_once __DIR__ . '/albums.php';
        if (@file_put_contents(al_file($id, 't'), $bin) !== strlen($bin)) { error_log('encreport: Kopie zur Meldung nicht gespeichert'); $db->prepare('UPDATE comm_team_reports SET size = 0 WHERE id = ?')->execute([$id]); }
    }
    return $new;
}
/** schließen und Inhalt samt Bild löschen */
function er_team_close(int $id, int $uid, string $note, ?int $now = null): bool {
    $st = er_db()->prepare("UPDATE comm_team_reports SET status = 'done', resolved = ?, resolver_uid = ?, note = ?, content = '', reason = '', mime = '', size = 0 WHERE id = ? AND status = 'open'");
    $st->execute([$now ?? time(), $uid, $note, $id]);
    if ($st->rowCount() < 1) return false;
    require_once __DIR__ . '/albums.php';
    @unlink(al_file($id, 't'));
    return true;
}
/** auch unentschieden höchstens ER_OPEN_DAYS */
function er_team_cleanup(?int $now = null): void {
    $now = $now ?? time();
    $st = er_db()->prepare("SELECT id FROM comm_team_reports WHERE status = 'open' AND created < ?"); $st->execute([$now - ER_OPEN_DAYS * 86400]);
    foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $id) er_team_close($id, 0, 'abgelaufen', $now);
}
/** Geht die Meldung die Person selbst an (gemeldet oder gemeldet worden)? Besitzerin/RootAdmin: nie. Nicht prüfbar → ja. */
function er_team_own(array $me, array $r): bool {
    require_once __DIR__ . '/gwfmod.php';
    if (roles_is_owner($me)) return false;
    try { $cids = gwf_mod_cids($me)[0]; } catch (Throwable $e) { error_log('encreport: eigener Fall – ' . get_class($e)); return true; }
    return in_array(strtolower((string)$r['author']), $cids, true) || in_array(strtolower((string)$r['reporter']), $cids, true);
}
/** offene Zeilen ohne die eigenen Fälle von $me (null = alle, nur zum Zählen) */
function er_team_open(?array $me): array {
    if (setting('er_team', '0') !== '1') return [];
    er_cleanup();
    $rows = er_db()->query("SELECT * FROM comm_team_reports WHERE status = 'open' ORDER BY created, id LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
    return $me ? array_values(array_filter($rows, fn($r) => !er_team_own($me, $r))) : $rows;
}
/** → ['n' => wartende Inhalte, 'latest' => Zeit der neuesten] */
function er_team_stat(?array $me = null): array {
    $rows = er_team_open($me); $seen = [];
    foreach ($rows as $r) $seen[$r['kind'] . ':' . $r['item']] = true;
    return ['n' => count($seen), 'latest' => $rows ? (int)max(array_column($rows, 'created')) : 0];
}
/** eine offene Meldung, über die $me entscheiden darf – sonst null (eigener Fall wie „gibt es nicht“) */
function er_team_row(?array $me, int $id): ?array {
    require_once __DIR__ . '/gwfmod.php';
    if (!gwf_mod_may($me)) return null;
    foreach (er_team_open($me) as $r) if ((int)$r['id'] === $id) return $r;
    return null;
}
/** bewusstes Öffnen des Inhalts (protokolliert) */
function er_team_view(?array $me, int $id): ?array {
    $r = er_team_row($me, $id);
    if ($r) gwf_log('Raum/Album – Inhalt geöffnet', $id, $me);
    return $r;
}
/** geprüftes Bild → [Typ, Inhalt] oder null; jeder Abruf steht im 18+-Protokoll */
function er_team_image(?array $me, int $id): ?array {
    $r = er_team_row($me, $id);
    if (!$r || (int)$r['size'] <= 0 || !in_array($r['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) return null;
    require_once __DIR__ . '/albums.php';
    $bin = @file_get_contents(al_file((int)$r['id'], 't'));
    if (!is_string($bin) || $bin === '') return null;
    gwf_log('Raum/Album – Bild angesehen', $id, $me);
    return [(string)$r['mime'], $bin];
}
/** Entscheidung: 'done' (mit Vermerk) oder 'remove' (Nachricht bzw. Bild entfernen). Die Meldung beim Raum-Team bleibt davon unberührt. */
function er_team_decide(?array $me, int $id, string $do, string $note = ''): string {
    require_once __DIR__ . '/gwfmod.php';
    gwf_mod_need($me);
    if (!in_array($do, ['done', 'remove'], true)) throw new GwfError('Unbekannte Aktion.', 400);
    $r = er_team_row($me, $id);
    if (!$r) throw new GwfError('Meldung nicht gefunden oder schon entschieden.', 404);
    $uid = (int)$me['id'];
    if ($do === 'done') {
        $note = nc_cut(trim($note), 200);
        if ($note === '') throw new GwfError('Bitte einen kurzen Vermerk angeben.', 400);
        if (!er_team_close($id, $uid, $note)) throw new GwfError('Meldung nicht gefunden oder schon entschieden.', 404);
        gwf_log('Raum/Album – erledigt', $id, $me);
        return 'Erledigt – der Inhalt wurde gelöscht.';
    }
    if ($r['kind'] === 'room') { require_once __DIR__ . '/rooms.php'; $gone = !rm_team_remove((int)$r['place'], (int)$r['item']); }
    else { require_once __DIR__ . '/albums.php'; $gone = !al_team_remove((int)$r['item']); }
    foreach (er_team_open($me) as $x) if ($x['kind'] === $r['kind'] && (int)$x['item'] === (int)$r['item']) er_team_close((int)$x['id'], $uid, 'Beitrag entfernt');
    gwf_log('Raum/Album – Beitrag entfernt', $id, $me);
    return $gone ? 'Der Beitrag war schon entfernt – Meldung erledigt.' : 'Beitrag entfernt, Meldung erledigt.';
}
