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
 *  Einzelchats (gchatapi.php „report“, Art `dm`): die meldende Person schickt selbst ausgewählte Nachrichten unverschlüsselt. Immer „nicht
 *  bestätigt“, nur in comm_team_reports (place 0, item = report_id, content = JSON), dringend nur bei Verdacht auf Minderjährige, keine Folgen
 *  von selbst; die gemeldete Person erfährt nichts.
 *  Schema: nur zusätzliche Spalten bzw. Tabellen, wiederholbar, SQLite und MySQL (ohne eigene Migrationsnummer).
 */
require_once __DIR__ . '/nexuscomm.php';

/**
 * Höchstens so viele nicht bestätigte Meldungen je Person in 24 Stunden (Räume und Alben zusammen). 5: der Fall ist die Ausnahme (Signatur
 * fehlt oder passt nicht); das reicht für einen Vorfall mit mehreren Nachrichten, ein Konto kann das Team aber nicht fluten.
 */
const ER_UNVERIFIED_DAY = 5;
const ER_MINOR_DAY = 10;       // eigene Grenze für den gewählten Grund „Verdacht auf Minderjährige“ – er scheitert nie an der allgemeinen
const ER_DONE_DAYS = 30;   // erledigte Raum-Meldung: Text und Begründung so lange, danach leer (Alben: AL_EVIDENCE_DAYS)
const ER_OPEN_DAYS = 90;   // offen, aber nicht bestätigt oder Bild schon gelöscht: so lange, danach geschlossen und geleert
const ER_DM_REASONS = ['minor' => 'Verdacht auf Minderjährige', 'harass' => 'Belästigung oder Drohung', 'sexual' => 'Unerwünschte sexuelle Inhalte', 'scam' => 'Betrug oder Spam', 'other' => 'Sonstiges'];
const ER_DM_MSGS = 20;      // höchstens so viele Nachrichten je Meldung
const ER_DM_TEXT = 4000;    // Zeichen je Nachricht (wie das Eingabefeld des Chats)
const ER_DM_NOTE = 300;
/** Bilder und Sprachnachrichten: gespeichert wird nur, DASS es sie gab – nie Inhalt, Beschreibung oder Schlüssel (der Text steht hier fest) */
const ER_DM_MEDIA = ['img' => '[Bild, nicht übertragen]', 'voice' => '[Sprachnachricht, nicht übertragen]'];
const ER_DM_CAPTION = 'Text dazu: ';   // Bildbeschreibung bzw. Text zu einem Medium
const ER_NOTICE = 'Nicht bestätigt – der Text stammt von der meldenden Person und kann gefälscht sein';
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
    if (!in_array('urgent', db_columns($db, 'comm_team_reports'), true)) {   // bisher lagen hier nur dringende Meldungen: Standard 1
        try { $db->exec('ALTER TABLE comm_team_reports ADD COLUMN urgent INTEGER NOT NULL DEFAULT 1'); }
        catch (Throwable $e) { if (!in_array('urgent', db_columns($db, 'comm_team_reports'), true)) throw $e; }
    }
    if (!in_array('code', db_columns($db, 'comm_team_reports'), true)) {   // gewählter Grund (Einzelchat: Schlüssel aus ER_DM_REASONS)
        try { $db->exec("ALTER TABLE comm_team_reports ADD COLUMN code TEXT NOT NULL DEFAULT ''"); }
        catch (Throwable $e) { if (!in_array('code', db_columns($db, 'comm_team_reports'), true)) throw $e; }
    }
    $done = true;
}
/** alle Kennungen der Person – Doppel-Prüfung und Tagesgrenze lassen sich so nicht über eine zweite Kennung umgehen */
function er_ids(string $vrc): array { return array_values(array_unique(array_merge([strtolower($vrc)], array_map('strtolower', nc_person_ids($vrc))))); }
/**
 * Kennungen, unter denen diese Person heute selbst schreibt: die eigene und gn_<Konto> (Inhalte von vor dem Verbinden mit VRChat). Bewusst enger
 * als er_ids(): eine frühere VRChat-ID kann inzwischen zu einem anderen Konto gehören – darüber darf niemand fremde Inhalte löschen, und sie
 * darf keine Meldung als „eigener Inhalt“ verhindern.
 */
function er_own_ids(array $who): array {
    $v = strtolower((string)$who['vrc_id']); $uid = (int)($who['_gid'] ?? 0);
    if ($uid <= 0 && nx_uid_ok($v)) { require_once __DIR__ . '/vrchat.php'; $u = vrc_users_for($v); $uid = count($u) === 1 ? $u[0] : 0; }   // App: Konto über die verbundene VRChat-ID
    return $uid > 0 ? array_values(array_unique([$v, 'gn_' . $uid])) : [$v];
}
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
/**
 * true = die Tagesgrenze ist erreicht. Der gewählte Grund „minor“ ($cat) hat seine eigene Grenze (ER_MINOR_DAY) und zählt nicht in der
 * allgemeinen (ER_UNVERIFIED_DAY) mit; es zählt nur die Auswahl, nicht der freie Text.
 */
function er_day_full(array $ids, string $cat = '', ?int $now = null): bool {
    $since = ($now ?? time()) - 86400; $n = 0; $is = $cat === 'minor' ? '=' : '<>';
    foreach (['comm_room_enc_reports' => 'unverified = 1 AND category', 'album_reports' => 'unverified = 1 AND category', 'comm_team_reports' => "kind = 'dm' AND code"] as $t => $where) {
        $st = er_db()->prepare('SELECT COUNT(*) FROM ' . $t . ' WHERE ' . $where . ' ' . $is . " 'minor' AND created > ? AND reporter IN (" . er_in($ids) . ')'); $st->execute(array_merge([$since], $ids));
        $n += (int)$st->fetchColumn(); $st->closeCursor();
    }
    return $n >= ($cat === 'minor' ? ER_MINOR_DAY : ER_UNVERIFIED_DAY);
}
function er_day_msg(string $cat = ''): string {
    return $cat === 'minor' ? 'Höchstens ' . ER_MINOR_DAY . ' Meldungen wegen Verdachts auf Minderjährige in 24 Stunden – bitte wende dich direkt an das Team.'
        : 'Höchstens ' . ER_UNVERIFIED_DAY . ' nicht bestätigte Meldungen in 24 Stunden – bitte wende dich direkt an das Team.';
}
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
/** eigene Meldungen für den Datenexport (nur die Seite der meldenden Person); ist die Quell-Meldung mit dem Raum gelöscht, aus der Kopie für das Team */
function er_export(string $table, string $vrc): array {
    $st = er_db()->prepare('SELECT * FROM ' . $table . ' WHERE reporter = ? ORDER BY id'); $st->execute([strtolower($vrc)]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC); $room = $table === 'comm_room_enc_reports';
    $st = er_db()->prepare('SELECT * FROM comm_team_reports WHERE reporter = ? AND kind = ? AND report_id NOT IN (SELECT id FROM ' . $table . ') ORDER BY id'); $st->execute([strtolower($vrc), $room ? 'room' : 'album']);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) $rows[] = ['id' => $t['report_id'], $room ? 'room_id' : 'album_id' => $t['place'], $room ? 'enc_id' : 'photo_id' => $t['item'], 'reason' => $t['reason'], 'category' => 'minor',
        'plaintext' => $t['content'], 'unverified' => (int)$t['verified'] ? 0 : 1, 'created' => $t['created'], 'status' => $t['status']];
    return array_map(fn($r) => array_filter(['id' => (int)$r['id'], 'channel' => (int)($r['room_id'] ?? 0), 'message' => (int)($r['enc_id'] ?? 0), 'album' => (int)($r['album_id'] ?? 0), 'photo' => (int)($r['photo_id'] ?? 0)])
        + ['reason' => $r['reason'], 'category' => (string)($r['category'] ?? ''), 'text' => (string)($r['plaintext'] ?? ''), 'verified' => !(int)$r['unverified'], 'created' => date('c', (int)$r['created']), 'status' => $r['status']], $rows);
}

// ---------------------------------------------------------------- Team der Webseite (Zentrale → 🔞 Meldungen)

/**
 * Dringende Meldung für das Team der Webseite ablegen bzw. ergänzen (je Quell-Meldung eine Zeile). Eine nachträglich bestätigte ersetzt Inhalt und
 * Grund und öffnet eine schon entschiedene wieder; sonst ändert sich nichts. $d: place, item, author, reporter, reason, content, bin (Bild|null),
 * mime, verified, urgent (Standard true) → true = neu wartend (dann bei dringenden Hinweis: gwf_urgent)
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
        $db->prepare("INSERT INTO comm_team_reports (kind, report_id, place, item, author, reporter, reason, content, mime, size, verified, created, status, note, urgent, code) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', '', ?, ?)")
            ->execute(array_merge([$kind, $reportId, (int)$d['place'], (int)$d['item'], $d['author'], $d['reporter']], $row, [time(), ($d['urgent'] ?? true) ? 1 : 0, (string)($d['code'] ?? '')]));
        $id = (int)$db->lastInsertId();
    } else {
        $id = (int)$old['id'];
        $db->prepare("UPDATE comm_team_reports SET reason = ?, content = ?, mime = ?, size = ?, verified = ?, status = 'open', resolved = 0, resolver_uid = 0, note = '' WHERE id = ?")->execute(array_merge($row, [$id]));
        if ($new) $db->prepare('UPDATE comm_team_reports SET created = ? WHERE id = ?')->execute([time(), $id]);
    }
    if ($bin !== '') {
        require_once __DIR__ . '/albums.php';
        $f = al_file($id, 't');
        if (@file_put_contents($f, $bin) !== strlen($bin)) { error_log('encreport: Kopie zur Meldung nicht gespeichert'); $db->prepare('UPDATE comm_team_reports SET size = 0 WHERE id = ?')->execute([$id]); @unlink($f); }
        else @chmod($f, 0600);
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
/** auch unentschieden höchstens ER_OPEN_DAYS; erledigte Einzelchat-Zeilen (Inhalt ist schon leer) verschwinden nach ER_DONE_DAYS ganz */
function er_team_cleanup(?int $now = null): void {
    $now = $now ?? time();
    er_db()->prepare("DELETE FROM comm_team_reports WHERE kind = 'dm' AND status = 'done' AND resolved < ?")->execute([$now - ER_DONE_DAYS * 86400]);
    $st = er_db()->prepare("SELECT id FROM comm_team_reports WHERE status = 'open' AND created < ?"); $st->execute([$now - ER_OPEN_DAYS * 86400]);
    foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $id) er_team_close($id, 0, 'abgelaufen', $now);
}
/** Bilddateien ohne offene Meldung löschen (z. B. ließ sich eine Datei beim Entscheiden nicht löschen) – läuft mit der Aufgabe „Aufräumen“ → Zahl */
function er_team_sweep(): int {
    require_once __DIR__ . '/albums.php';
    $open = array_flip(array_map('intval', er_db()->query("SELECT id FROM comm_team_reports WHERE status = 'open' AND size > 0")->fetchAll(PDO::FETCH_COLUMN))); $n = 0;
    foreach (glob(al_dir() . '/t/*/*.bin') ?: [] as $f) if (!isset($open[(int)basename($f, '.bin')]) && (int)@filemtime($f) < time() - 3600 && @unlink($f)) $n++;
    return $n;
}
/**
 * Einmalig: schon vorhandene offene Meldungen mit Verdacht auf Minderjährige (vor dieser Funktion eingegangen) an das Team der Webseite geben.
 * Läuft mit der Aufgabe „teamhinweis“ → Zahl. Abgebrochen → beim nächsten Mal weiter (je Meldung höchstens eine Zeile).
 */
function er_adopt(): int {
    if (setting('er_adopt', '0') === '1') return 0;
    require_once __DIR__ . '/albums.php';
    $db = er_db(); al_db(); $n = 0;
    foreach (['room' => ['comm_room_enc_reports', 'room_id', 'enc_id'], 'album' => ['album_reports', 'album_id', 'photo_id']] as $kind => [$t, $place, $item]) {
        $rows = $db->query('SELECT * FROM ' . $t . " WHERE status = 'open' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        if ($rows || (int)$db->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn() > 0) set_setting('er_used', '1');   // Fristen gelten auch für die alten
        foreach ($rows as $r) {
            if (!er_urgent((string)$r['reason'], (string)$r['category'])) continue;
            $bin = $kind === 'album' && !(int)$r['unverified'] && (int)$r['size'] > 0 ? (string)@file_get_contents(al_file((int)$r['id'], 'r')) : '';
            if (er_team_put($kind, (int)$r['id'], ['place' => $r[$place], 'item' => $r[$item], 'author' => strtolower((string)$r['author']), 'reporter' => strtolower((string)$r['reporter']), 'reason' => $r['reason'],
                'content' => (string)($r['plaintext'] ?? ''), 'bin' => $bin, 'mime' => (string)($r['mime'] ?? ''), 'verified' => !(int)$r['unverified']])) $n++;
        }
    }
    set_setting('er_adopt', '1');
    return $n;
}
/** ohne die Meldungen, die die Person selbst angehen (gemeldet oder gemeldet worden; alle Kennungen). Besitzerin/RootAdmin: alle. Nicht prüfbar → keine. */
function er_team_foreign(array $me, array $rows): array {
    require_once __DIR__ . '/gwfmod.php';
    if (!$rows || roles_is_owner($me)) return $rows;
    try { $cids = array_map('strtolower', gwf_mod_cids($me)[0]); } catch (Throwable $e) { error_log('encreport: eigener Fall – ' . get_class($e)); return []; }
    return array_values(array_filter($rows, fn($r) => !in_array(strtolower((string)$r['author']), $cids, true) && !in_array(strtolower((string)$r['reporter']), $cids, true)));
}
/**
 * offene Zeilen (ohne den gemeldeten Text) ohne die eigenen Fälle von $me (null = alle, nur zum Zählen). Reihenfolge: dringende zuerst, je meldender Person die ersten
 * zehn zuerst – viele Meldungen einer Person schieben die der anderen nicht nach hinten –, darin bestätigte vor nicht bestätigten, ältere zuerst.
 */
function er_team_open(?array $me): array {
    if (setting('er_team', '0') !== '1') return [];
    er_cleanup();
    $rows = er_db()->query("SELECT id, kind, report_id, place, item, author, reporter, reason, mime, size, verified, created, status, urgent, code FROM comm_team_reports WHERE status = 'open' ORDER BY created, id")->fetchAll(PDO::FETCH_ASSOC);
    if (!$me) return $rows;
    $rows = er_team_foreign($me, $rows); $n = [];
    foreach ($rows as $i => $r) { $who = (string)$r['reporter']; $n[$who] = ($n[$who] ?? -1) + 1; $rows[$i]['_o'] = [1 - (int)$r['urgent'], intdiv($n[$who], 10), 1 - (int)$r['verified'], (int)$r['created'], (int)$r['id']]; }
    usort($rows, fn($a, $b) => $a['_o'] <=> $b['_o']);
    return $rows;
}
/** → ['n' => wartende Inhalte, 'latest' => Zeit der neuesten DRINGENDEN (nur die löst Hinweise aus)] */
function er_team_stat(?array $me = null): array {
    $rows = er_team_open($me); $seen = [];
    foreach ($rows as $r) $seen[$r['kind'] . ':' . $r['item']] = true;
    return ['n' => count($seen), 'latest' => (int)max([0, ...array_column(array_filter($rows, fn($r) => (int)$r['urgent']), 'created')])];
}
/** eine offene Meldung, über die $me entscheiden darf – sonst null (eigener Fall wie „gibt es nicht“) */
function er_team_row(?array $me, int $id): ?array {
    require_once __DIR__ . '/gwfmod.php';
    if (!gwf_mod_may($me)) return null;
    er_cleanup();
    $st = er_db()->prepare("SELECT * FROM comm_team_reports WHERE id = ? AND status = 'open'"); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r ? (er_team_foreign($me, [$r])[0] ?? null) : null;
}
/**
 * das gemeldete Konto (nur zur geöffneten Meldung) → ['name', 'user' => Benutzername oder '', 'links' => [Text => Adresse]]. Links und Kennung nur
 * mit dem Recht der jeweiligen Seite; über die meldende Person gibt es hier nie etwas.
 */
function er_team_account(array $me, array $r): array {
    $cid = strtolower((string)$r['author']); $may = fn(string ...$p) => (bool)array_intersect($p, (array)($me['permissions'] ?? []));
    if ($cid === '') return ['name' => 'Konto gelöscht', 'user' => '', 'links' => []];
    require_once __DIR__ . '/rooms.php';
    $uid = rm_site_uid($cid); $u = $uid > 0 ? user_load($uid) : null;
    $name = trim((string)(nx_account($cid)['display_name'] ?? '')) ?: (string)(($u['display_name'] ?? '') ?: ($u['username'] ?? ''));
    $l = [];
    if ($u && $may('users.view', 'users.manage')) $l['Nutzerkonto'] = 'admin.php?tab=users&user=' . $uid;
    if ($may('bans.manage')) $l['Banne'] = 'admin.php?tab=bans&state=all&q=' . rawurlencode($u ? '#' . $uid : $cid);
    if ($may('admin.access') && !nx_gn_ok($cid)) $l['Nexus-Konten'] = 'admin.php?tab=nx_accounts';
    return ['name' => $name !== '' ? $name : 'ohne Namen', 'user' => $u ? (string)$u['username'] : '', 'links' => $l];
}
function er_log_area(array $r): string { return $r['kind'] === 'dm' ? 'Einzelchat' : 'Raum/Album'; }
/** bewusstes Öffnen des Inhalts (protokolliert) */
function er_team_view(?array $me, int $id): ?array {
    $r = er_team_row($me, $id);
    if ($r) gwf_log(er_log_area($r) . ' – Inhalt geöffnet', $id, $me);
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
    if ($do === 'remove' && $r['kind'] === 'dm') throw new GwfError('Aus Einzelchats lässt sich nichts entfernen – die Nachrichten liegen nur bei den beiden.', 400);
    if ($do === 'done') {
        $note = nc_cut(trim($note), 200);
        if ($note === '') throw new GwfError('Bitte einen kurzen Vermerk angeben.', 400);
        if (!er_team_close($id, $uid, $note)) throw new GwfError('Meldung nicht gefunden oder schon entschieden.', 404);
        gwf_log(er_log_area($r) . ' – erledigt', $id, $me);
        return 'Erledigt – der Inhalt wurde gelöscht.';
    }
    if ($r['kind'] === 'room') { require_once __DIR__ . '/rooms.php'; $gone = !rm_team_remove((int)$r['place'], (int)$r['item']); }
    else { require_once __DIR__ . '/albums.php'; $gone = !al_team_remove((int)$r['item']); }
    foreach (er_team_open($me) as $x) if ($x['kind'] === $r['kind'] && (int)$x['item'] === (int)$r['item']) er_team_close((int)$x['id'], $uid, 'Beitrag entfernt');
    gwf_log('Raum/Album – Beitrag entfernt', $id, $me);
    return $gone ? 'Der Beitrag war schon entfernt – Meldung erledigt.' : 'Beitrag entfernt, Meldung erledigt.';
}

// ---------------------------------------------------------------- Einzelchats (Browser-Chat)

/** Fremdtext der Meldung: gültiges UTF-8, ohne Steuer- und Richtungszeichen (wie die Anzeige im Chat) */
function er_dm_clean(string $s): string {
    $s = (string)preg_replace('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', mb_scrub($s, 'UTF-8'));
    return trim($s);
}
/** die gemeldeten Nachrichten aus der Anfrage, streng geprüft → [['at' => ms, 'from' => 'me'|'them', 'text' => …], …] */
function er_dm_messages($in): array {
    $bad = fn(string $m) => new CcError(400, $m, 'format');
    if (!is_array($in) || !$in || !array_is_list($in)) throw $bad('Wähle mindestens eine Nachricht aus.');
    if (count($in) > ER_DM_MSGS) throw $bad('Höchstens ' . ER_DM_MSGS . ' Nachrichten je Meldung.');
    $out = [];
    foreach ($in as $m) {
        if (!is_array($m) || !in_array($m['from'] ?? null, ['me', 'them'], true) || !is_int($m['at'] ?? null) || $m['at'] < 0 || !is_string($m['text'] ?? null)) throw $bad('Meldung ungültig.');
        $kind = $m['kind'] ?? '';
        if ($kind !== '' && !(is_string($kind) && isset(ER_DM_MEDIA[$kind]))) throw $bad('Meldung ungültig.');
        if (strlen($m['text']) > ER_DM_TEXT * 8) throw $bad('Eine Nachricht ist zu lang.');
        $text = er_dm_clean($m['text']);
        if (mb_strlen($text) > ER_DM_TEXT) throw $bad('Eine Nachricht ist zu lang.');
        // Medien: der Platzhalter kommt von hier, dazu nur der geschriebene Text (Bildbeschreibung) – nie das Bild, die Aufnahme oder Schlüssel
        if ($kind !== '') $text = ER_DM_MEDIA[$kind] . ($text !== '' ? "\n" . ER_DM_CAPTION . $text : '');
        if ($text === '') throw $bad('Meldung ungültig.');
        $out[] = ['at' => $m['at'], 'from' => $m['from'], 'text' => $text] + ($kind !== '' ? ['kind' => $kind] : []) + (($m['group'] ?? false) === true ? ['group' => true] : []);
    }
    if (!in_array('them', array_column($out, 'from'), true)) throw $bad('Wähle mindestens eine Nachricht der anderen Person aus.');
    return $out;
}
/**
 * Meldung aus einem Einzelchat ($acc = angemeldete Person wie in gchatapi.php). Eingabe: uid, reason (ER_DM_REASONS), note, msgs.
 * Tagesgrenze zusammen mit den nicht bestätigten Raum-/Album-Meldungen. Die Antwort verrät nichts über die gemeldete Person.
 */
function er_dm_report(array $acc, array $in): array {
    $me = strtolower((string)$acc['vrc_id']);
    $who = is_string($in['uid'] ?? null) ? strtolower($in['uid']) : '';
    if (!nx_uid_ok($who)) throw new CcError(400, 'Diese Unterhaltung lässt sich nicht melden.', 'format');
    $ids = er_ids($me);
    if (in_array($who, $ids, true)) throw new CcError(400, 'Dich selbst kannst du nicht melden.', 'self');
    $st = er_db()->prepare('SELECT 1 FROM chat_devices WHERE vrc_id = ?'); $st->execute([$who]); $known = $st->fetchColumn(); $st->closeCursor();
    if ($known === false && !nx_account($who)) throw new CcError(404, 'Diese Person gibt es hier nicht.', 'unknown');
    $code = $in['reason'] ?? null;
    if (!is_string($code) || !isset(ER_DM_REASONS[$code])) throw new CcError(400, 'Bitte einen Grund wählen.', 'format');
    $note = $in['note'] ?? '';
    if (!is_string($note) || strlen($note) > ER_DM_NOTE * 8) throw new CcError(400, 'Der Text ist zu lang.', 'format');
    $note = er_dm_clean(str_replace(["\r", "\n", "\t"], ' ', $note));
    if (mb_strlen($note) > ER_DM_NOTE) throw new CcError(400, 'Der Text ist zu lang.', 'format');
    $content = (string)json_encode(er_dm_messages($in['msgs'] ?? null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $reason = ER_DM_REASONS[$code] . ($note !== '' ? ' – ' . $note : '');
    $urgent = er_urgent($reason, $code === 'minor' ? 'minor' : '');
    $new = false;
    $lk = er_lock($me);
    try {
        // dieselbe Meldung noch einmal (Antwort ging verloren): nichts Neues
        $st = er_db()->prepare("SELECT COUNT(*) FROM comm_team_reports WHERE kind = 'dm' AND status = 'open' AND author = ? AND reason = ? AND content = ? AND reporter IN (" . er_in($ids) . ')');
        $st->execute(array_merge([$who, $reason, $content], $ids)); $have = (int)$st->fetchColumn(); $st->closeCursor();
        if (!$have) {
            $cat = $code === 'minor' ? 'minor' : '';
            if (er_day_full($ids, $cat)) throw new CcError(429, er_day_msg($cat), 'rate');
            $rid = random_int(1, 2000000000);   // keine Quell-Meldung: eigene Nummer, damit (kind, report_id) eindeutig bleibt
            set_setting('er_used', '1');   // Fristen laufen mit den Aufgaben
            $new = er_team_put('dm', $rid, ['place' => 0, 'item' => $rid, 'author' => $who, 'reporter' => $me, 'reason' => $reason, 'content' => $content, 'verified' => false, 'urgent' => $urgent, 'code' => $code]);
        }
    } finally { er_unlock($lk); }
    if ($new && $urgent) { require_once __DIR__ . '/gwfmod.php'; gwf_urgent(); }
    return ['ok' => true];
}
/** eigene Einzelchat-Meldungen für den Datenexport (nur die Seite der meldenden Person; Inhalt nur, solange offen) */
function er_dm_export(string $vrc): array {
    $st = er_db()->prepare("SELECT reason, content, created, status FROM comm_team_reports WHERE kind = 'dm' AND reporter = ? ORDER BY id"); $st->execute([strtolower($vrc)]);
    return array_map(fn($r) => ['reason' => $r['reason'], 'messages' => json_decode((string)$r['content'], true) ?: [], 'created' => date('c', (int)$r['created']), 'status' => $r['status']],
        $st->fetchAll(PDO::FETCH_ASSOC));
}
