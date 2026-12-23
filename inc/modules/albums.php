<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.9 📸 Geteilte Foto-Alben für VRC Nexus – Ende-zu-Ende verschlüsselt. Die Webseite sieht NIE Bilder oder Schlüssel.
 *
 *  Gespeichert wird nur: Album (Name, Art, Besitzer:in, Club/Event), Mitglieder, je Bild der Chiffretext (Datei außerhalb des Web-Ordners),
 *  ein kleiner verschlüsselter Metadaten-Block (Bildunterschrift usw., ebenfalls Chiffretext), Größe, Zeit, Autor:in, Gerät,
 *  Bild-ID (pid) und Schlüssel-ID (kid). Schlüssel erzeugt und verteilt die App (backend/albums.js) über die vorhandenen 1:1-Sitzungen
 *  des Privat-Chats – wie bei den 🔒-Kanälen (rooms.php/roomcrypt.js). EXIF/GPS entfernt die App VOR dem Verschlüsseln.
 *
 *  Arten:
 *   - friends: Mitglieder lädt die Besitzerin/der Besitzer ein (album_members).
 *   - club:    Mitglieder = aktive Mitglieder eines Clubs (nur Club-Leitung legt an). Nie für 18+-Clubs.
 *   - event:   Foto-Wand eines Club-Events: Mitglieder = Zusagen („going“) + Club-Leitung. Hochladen ab Beginn bis 30 Tage nach dem Ende.
 *              Moderation (Bilder löschen, Meldungen sehen) durch die Event-Leitung (= Club-Leitung).
 *  Epoche = Prüfsumme über Album + Generation „gen“ + aktuelle Mitgliederliste. gen steigt bei JEDER Änderung der Liste (al_sync_gen, Hash der
 *  letzten Liste in album_albums.mhash) – auch bei Club-Austritt oder zurückgezogener Zusage –, die Epoche kehrt also nie zurück. Die App rechnet
 *  die Epoche nach, nimmt nie eine kleinere gen an und erzeugt für neue Bilder einen eigenen neuen Schlüssel, den Entfernte nie bekommen.
 *  Freundes-Alben: Eingeladene zählen erst als Mitglied (und bekommen Schlüssel), wenn sie die Einladung in der App annehmen.
 *  Melden ohne Bruch der Verschlüsselung: das meldende Mitglied legt das entschlüsselte Bild + die Ed25519-Signatur der Autorin/des Autors
 *  (Identitätsschlüssel des Chat-Geräts) vor; die Webseite prüft die Signatur über sha256(Bild) – nur dieses eine Bild wird lesbar.
 *  Grenzen: Kontingent je Konto (Rollen-Kontingent des Upload-Dienstes bei verbundener GhostID, sonst album_quota_mb),
 *  Dateigröße, 100 Mitglieder je Album (Schlüssel gehen an jedes Gerät), Bremse je Konto. Nie 18+ – Alben sind jugendfrei.
 *  Löschen: Album-Besitzer:in löscht alles; Konto-Löschung (me.php) löscht eigene Alben und eigene Bilder.
 *  Album-Format „mv“ (additive Spalte album_albums.mv): 1 = nur Konten mit VRChat (bisherige App), 2 = auch GhostID-Konten ohne VRChat. 1 → 2 nur
 *  durch die Leitung mit Rückfrage (al_upgrade), nie zurück. Kennungen gehen immer öffentlich hinaus (nx_cid_out), die Epoche wird über genau diese
 *  öffentlichen Kennungen gerechnet (für mv = 1 gleich wie bisher). Apps ohne „mv“ in der Anfrage sehen mv-2-Alben nicht (al_app_action).
 *  Schnittstellen: nexusalbum.php (App, al_app_action) und community.php über community_albums.php (GhostCommunity, mit Sitzung).
 * Eigene Umsetzung für GhostNode Labs (Aufbau nach dem eigenen Muster der verschlüsselten Kanäle, inc/modules/rooms.php).
 * Tabellen im Modul „vrchat“ (Migration 25).
 */
require_once __DIR__ . '/nexuscomm.php';
require_once __DIR__ . '/clubs.php';
require_once __DIR__ . '/encreport.php';

class AlbumError extends NcError {}

const AL_KINDS = ['friends', 'club', 'event'];
const AL_MEMBERS_MAX = 100;
const AL_EVENT_DAYS = 30;                 // Foto-Wand: so lange nach dem Event-Ende offen
const AL_META_MAX = 8192;                 // verschlüsselte Metadaten (Base64)
const AL_PHOTOS_MAX = 2000;               // Bilder je Album
const AL_ALBUMS_MAX = 50;                 // eigene Alben je Konto
const AL_REPORT_CTX = 'nexus-album-v1';
const AL_PAGE = 100;                      // Bilder je Seite
const AL_REPORTS_OPEN = 20;               // offene Meldungen je meldendem Konto
const AL_URGENT_EXTRA = 5;
const AL_EVIDENCE_DAYS = 30;              // Beweisbild nach „bleibt“ so lange, danach gelöscht
const AL_DEFAULTS = ['album_quota_mb' => '200', 'album_max_mb' => '12'];
const AL_MSG_NEW_APP = 'Dieses Album braucht eine neuere Version von VRC Nexus.';

function al_db(): PDO { cl_db(); al_schema(); return nc_db(); }   // Club-Tabellen sicher angelegt (Events/Mitglieder)
/** nur eine zusätzliche Spalte, wiederholbar, ohne eigene Migrationsnummer (wie er_schema in encreport.php) */
function al_schema(): void {
    static $done = false;
    if ($done) return;
    $db = nc_db();
    if (!in_array('mv', db_columns($db, 'album_albums'), true)) {
        try { $db->exec('ALTER TABLE album_albums ADD COLUMN mv INTEGER NOT NULL DEFAULT 1'); }
        catch (Throwable $e) { if (!in_array('mv', db_columns($db, 'album_albums'), true)) throw $e; }   // gleichzeitig angelegt
    }
    $done = true;
}
function al_set(string $k): int { return max(1, (int)setting($k, AL_DEFAULTS[$k])); }
function al_dir(): string {
    $d = DATA_DIR . '/albums';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    return $d;
}
function al_file(int $id, string $kind = 'p'): string {
    $d = al_dir() . '/' . $kind . '/' . sprintf('%02d', $id % 100);
    if (!is_dir($d)) @mkdir($d, 0700, true);
    return $d . '/' . $id . '.bin';
}
function al_vrc(array $who): string { return strtolower((string)$who['vrc_id']); }
function al_valid_vrc(string $v): bool { return (bool)preg_match('/^(?:usr_[0-9a-f-]{36}|[0-9a-z]{10})$/', $v); }
/** darf diese (gespeicherte) Kennung Mitglied sein? mv = 2: auch gn_<Konto> */
function al_valid_member(array $a, string $v): bool { return al_valid_vrc($v) || ($a['mv'] >= 2 && nx_gn_ok($v)); }
/** Kennungen nach außen (gn_<Konto> → öffentliche Kennung), in Zeichencode-Reihenfolge wie im Browser und in der App */
function al_public_ids(array $ids): array { $o = array_map(fn($x) => nx_cid_out((string)$x), $ids); sort($o, SORT_STRING); return $o; }
/** Ziel-Kennung aus einer Anfrage: öffentlich → gespeichert. Die interne Form gn_<Nummer> wird nicht angenommen (sonst wären Konten durchzählbar). */
function al_target_in(string $raw): string { $raw = strtolower(trim($raw)); return nx_gn_ok($raw) ? '' : nx_cid_norm($raw); }
function al_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }   // Not-Aus der Webseite (wie upl_panic)
function al_maintenance(): bool { return setting('maintenance', '0') === '1' && function_exists('maintenance_window_active') && maintenance_window_active(); }

// ---------------------------------------------------------------- Album + Rechte

function al_row(int $id): array {
    $st = al_db()->prepare("SELECT * FROM album_albums WHERE id = ? AND status = 'active'"); $st->execute([$id]);
    $a = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$a) throw new AlbumError('Album nicht gefunden.');
    foreach (['id', 'club_id', 'event_id', 'gen', 'created', 'mv'] as $k) $a[$k] = (int)$a[$k];
    if ($a['club_id'] > 0) { $c = al_club($a['club_id']); if (!$c || !empty($c['adult'])) throw new AlbumError('Album nicht gefunden.'); }   // Club weg oder nachträglich 18+ → Album unsichtbar
    return $a;
}
function al_club(int $cid): ?array {
    $st = al_db()->prepare("SELECT * FROM clubs WHERE id = ? AND status = 'active'"); $st->execute([$cid]);
    $c = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $c ?: null;
}
function al_event(int $eid): ?array {
    $st = al_db()->prepare('SELECT * FROM club_events WHERE id = ?'); $st->execute([$eid]);
    $e = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $e ?: null;
}
/** Club-Leitung (Besitzer:in/Moderation) – für Club-Alben und Event-Foto-Wände */
function al_club_staff(int $cid): array {
    $st = al_db()->prepare("SELECT vrc_id FROM club_members WHERE club_id = ? AND status = 'active' AND role IN ('owner', 'mod')"); $st->execute([$cid]);
    return array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN));
}
/** aktuelle Mitglieder (sortiert, klein geschrieben) – Grundlage für Lesen, Epoche und Schlüsselverteilung */
function al_member_ids(array $a): array {
    $db = al_db();
    if ($a['kind'] === 'friends') { $st = $db->prepare('SELECT vrc_id FROM album_members WHERE album_id = ? AND accepted = 1'); $st->execute([$a['id']]); $ids = $st->fetchAll(PDO::FETCH_COLUMN); $ids[] = $a['owner']; }
    elseif ($a['kind'] === 'club') { $st = $db->prepare("SELECT vrc_id FROM club_members WHERE club_id = ? AND status = 'active'"); $st->execute([$a['club_id']]); $ids = $st->fetchAll(PDO::FETCH_COLUMN); }
    else { $st = $db->prepare("SELECT vrc_id FROM club_rsvp WHERE event_id = ? AND status = 'going'"); $st->execute([$a['event_id']]); $ids = array_merge($st->fetchAll(PDO::FETCH_COLUMN), al_club_staff($a['club_id']), [$a['owner']]); }
    $ids = array_values(array_unique(array_filter(array_map('strtolower', $ids), fn($x) => al_valid_member($a, $x) && nx_cid_out($x) !== NX_GN_GONE)));
    sort($ids, SORT_STRING);
    return $ids;
}
/** Leitung eines Albums: Besitzer:in; bei Club/Event zusätzlich die Club-Leitung (Moderation der Bilder) */
function al_is_lead(array $a, array $who): bool {
    $v = al_vrc($who);
    if ($v === $a['owner']) return true;
    return $a['kind'] !== 'friends' && in_array($v, al_club_staff($a['club_id']), true);
}
/** Lese-Recht prüfen (aktuelles Mitglied). Gibt die Mitgliederliste zurück. Prüft auch die Generation (al_sync_gen). */
function al_need_member(array &$a, array $who): array {
    $ids = al_member_ids($a);
    al_sync_gen($a, $ids);
    if (!in_array(al_vrc($who), $ids, true)) throw new AlbumError('Nur für Mitglieder dieses Albums.');
    return $ids;
}
/** Foto-Wand-Fenster eines Event-Albums: [offen ab, offen bis] (0/0 = keine Grenze) */
function al_window(array $a): array {
    if ($a['kind'] !== 'event') return [0, 0];
    $e = al_event($a['event_id']);
    if (!$e || $e['status'] !== 'active') return [1, 1];   // abgesagt/weg → Foto-Wand zu
    return [(int)$e['starts'], (int)$e['ends'] + AL_EVENT_DAYS * 86400];
}
function al_can_upload(array $a, int $now = 0): string {
    $now = $now ?: time();
    if (al_panic()) return 'Not-Aus ist an – neue Bilder sind gesperrt.';
    if (al_maintenance()) return 'Wartung – neue Bilder sind gerade gesperrt.';
    [$from, $to] = al_window($a);
    if ($from === 1 && $to === 1) return 'Das Event wurde abgesagt – die Foto-Wand ist geschlossen.';
    if ($from && $now < $from) return 'Die Foto-Wand öffnet mit Beginn des Events.';
    if ($to && $now > $to) return 'Die Foto-Wand ist geschlossen (' . AL_EVENT_DAYS . ' Tage nach dem Event).';
    return '';
}
/**
 * Generation: steigt bei JEDER Änderung der Mitgliederliste (auch Club-Austritt, zurückgezogene Zusage, angenommene Einladung) – die Liste
 * wird als Hash in album_albums.mhash gemerkt. So kehrt eine Epoche nie zu einem früheren Wert zurück (Prüfbefund H1). Die App rechnet die
 * Epoche aus gen + Liste nach und nimmt nie eine kleinere gen an.
 */
function al_sync_gen(array &$a, array $ids): void {
    $h = substr(hash('sha256', implode(',', $ids)), 0, 32);
    if (hash_equals((string)$a['mhash'], $h)) return;
    al_db()->prepare('UPDATE album_albums SET gen = gen + 1, mhash = ? WHERE id = ? AND mhash = ?')->execute([$h, $a['id'], (string)$a['mhash']]);
    $st = al_db()->prepare('SELECT gen, mhash FROM album_albums WHERE id = ?'); $st->execute([$a['id']]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    $a['gen'] = (int)$r['gen']; $a['mhash'] = (string)$r['mhash'];
}
/** Epoche über die öffentlichen Kennungen – nur die kennt der Browser; bei mv = 1 (nur VRChat-IDs) dieselbe wie bisher */
function al_epoch(array $a, array $members): string { return substr(hash('sha256', 'nexus-album-epoch|' . $a['id'] . '|' . $a['gen'] . '|' . implode(',', al_public_ids($members))), 0, 32); }

// ---------------------------------------------------------------- Kontingent

/** Kontingent in Byte: Rollen-Kontingent des Upload-Dienstes (verbundene GhostID), sonst album_quota_mb */
function al_quota(string $vrc): int {
    $q = al_set('album_quota_mb') * 1048576;
    try {
        require_once __DIR__ . '/vrchat.php';
        $uids = nx_gn_ok(strtolower($vrc)) ? [(int)substr($vrc, 3)] : vrc_users_for($vrc);   // GhostID ohne VRChat: eigenes Konto
        if ($uids) { require_once __DIR__ . '/upload.php'; $q = max($q, upl_quota($uids[0])); }
    } catch (Throwable $e) { /* ohne Upload-Modul: Standard */ }
    return $q;
}
function al_used(string $vrc): int {
    $st = al_db()->prepare("SELECT (SELECT COALESCE(SUM(size), 0) FROM album_photos WHERE author = ? AND status = 'active') + (SELECT COALESCE(SUM(size), 0) FROM album_reports WHERE reporter = ? AND status = 'open')");
    $st->execute([strtolower($vrc), strtolower($vrc)]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    // … und die Kopien für das Team der Webseite, deren Quell-Meldung schon erledigt ist (sonst wüchse der Speicher durch wiederholtes Melden unbegrenzt)
    $st = er_db()->prepare("SELECT COALESCE(SUM(size), 0) FROM comm_team_reports WHERE kind = 'album' AND reporter = ? AND status = 'open' AND report_id NOT IN (SELECT id FROM album_reports WHERE status = 'open')"); $st->execute([strtolower($vrc)]);
    $n += (int)$st->fetchColumn(); $st->closeCursor();
    return $n;   // eigene Bilder + Beweisbilder offener eigener Meldungen
}
/** davon in Alben nachträglich als 18+ markierter Clubs – die GhostCommunity zeigt davon nichts, auch nicht als Zahl */
function al_used_hidden(string $vrc): int {
    $adult = 'SELECT a.id FROM album_albums a JOIN clubs c ON c.id = a.club_id WHERE c.adult <> 0';
    $st = al_db()->prepare("SELECT (SELECT COALESCE(SUM(size), 0) FROM album_photos WHERE author = ? AND status = 'active' AND album_id IN ($adult)) + (SELECT COALESCE(SUM(size), 0) FROM album_reports WHERE reporter = ? AND status = 'open' AND album_id IN ($adult))");
    $st->execute([strtolower($vrc), strtolower($vrc)]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
/** Sperre je Schlüssel (flock) – Kontingent-Prüfung und Eintrag passieren atomar */
function al_lock(string $key) {
    $h = @fopen(al_dir() . '/lock_' . substr(hash('sha256', $key), 0, 16), 'c');
    if ($h) flock($h, LOCK_EX);
    return $h;
}
function al_unlock($h): void { if (is_resource($h)) { flock($h, LOCK_UN); fclose($h); } }

// ---------------------------------------------------------------- Liste, Anlegen, Mitglieder

function al_pub(array $a, array $who): array {
    $ids = al_member_ids($a);
    $st = al_db()->prepare("SELECT COUNT(*), COALESCE(SUM(size), 0), COALESCE(MAX(created), 0) FROM album_photos WHERE album_id = ? AND status = 'active'"); $st->execute([$a['id']]);
    [$n, $bytes, $last] = array_map('intval', $st->fetch(PDO::FETCH_NUM)); $st->closeCursor();
    [$from, $to] = al_window($a);
    $o = ['id' => $a['id'], 'name' => $a['name'], 'kind' => $a['kind'], 'mv' => $a['mv'], 'owner' => nx_cid_out($a['owner']), 'mine' => al_vrc($who) === $a['owner'], 'lead' => al_is_lead($a, $who),
        'members' => count($ids), 'photos' => $n, 'bytes' => $bytes, 'last' => $last, 'created' => $a['created'], 'open_from' => $from, 'open_until' => $to, 'upload' => al_can_upload($a) === '', 'why' => al_can_upload($a)];
    if ($a['club_id']) { $c = al_club($a['club_id']); $o['club'] = $c ? ['id' => (int)$c['id'], 'slug' => $c['slug'], 'name' => $c['name']] : null; }
    if ($a['event_id']) { $e = al_event($a['event_id']); $o['event'] = $e ? ['id' => (int)$e['id'], 'title' => $e['title'], 'starts' => (int)$e['starts'], 'ends' => (int)$e['ends']] : null; }
    return $o;
}
/** Alben, in denen ich gerade Mitglied bin */
function al_list(array $who): array {
    $v = al_vrc($who); $db = al_db();
    if (mt_rand(1, 20) === 1) al_cleanup();
    $cand = [];
    $st = $db->prepare("SELECT id FROM album_albums WHERE status = 'active' AND (owner = ? OR id IN (SELECT album_id FROM album_members WHERE vrc_id = ?))"); $st->execute([$v, $v]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $cand[(int)$id] = true;
    $st = $db->prepare("SELECT a.id FROM album_albums a JOIN club_members m ON m.club_id = a.club_id WHERE a.status = 'active' AND a.kind IN ('club', 'event') AND m.vrc_id = ? AND m.status = 'active'"); $st->execute([$v]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $cand[(int)$id] = true;
    $st = $db->prepare("SELECT a.id FROM album_albums a JOIN club_rsvp r ON r.event_id = a.event_id WHERE a.status = 'active' AND a.kind = 'event' AND r.vrc_id = ? AND r.status = 'going'"); $st->execute([$v]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $cand[(int)$id] = true;
    $out = [];
    foreach (array_keys($cand) as $id) {
        try { $a = al_row($id); if (in_array($v, al_member_ids($a), true)) $out[] = al_pub($a, $who); } catch (AlbumError $e) { /* weg */ }
    }
    usort($out, fn($x, $y) => max($y['last'], $y['created']) <=> max($x['last'], $x['created']));
    // offene Einladungen in Freundes-Alben: Schlüssel gibt es erst nach dem Annehmen in der App (Prüfbefund M5)
    $st = $db->prepare("SELECT a.id, a.name, a.mv, a.owner, n.display_name FROM album_members m JOIN album_albums a ON a.id = m.album_id LEFT JOIN nexus_accounts n ON LOWER(n.vrc_id) = a.owner WHERE m.vrc_id = ? AND m.accepted = 0 AND a.status = 'active' AND a.kind = 'friends' ORDER BY m.added DESC LIMIT 50"); $st->execute([$v]);
    $inv = array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'mv' => (int)$r['mv'], 'owner' => nx_cid_out((string)$r['owner']), 'owner_name' => (string)($r['display_name'] ?? '')], $st->fetchAll(PDO::FETCH_ASSOC));
    $hidden = isset($who['_gid']) ? al_used_hidden($v) : 0;   // GhostCommunity: belegt UND Grenze ohne die 18+-Bytes, frei bleibt gleich viel
    return ['albums' => $out, 'invites' => $inv, 'quota' => ['used' => max(0, al_used($v) - $hidden), 'limit' => max(0, al_quota($v) - $hidden), 'max_file' => al_set('album_max_mb') * 1048576]];
}
function al_create(array $who, array $in): array {
    nc_can_post($who);
    $v = al_vrc($who); $db = al_db();
    $kind = (string)($in['kind'] ?? 'friends');
    if (!in_array($kind, AL_KINDS, true)) throw new AlbumError('Unbekannte Album-Art.');
    $name = nc_cut((string)($in['name'] ?? ''), 80);
    $own = $db->prepare("SELECT COUNT(*) FROM album_albums WHERE owner = ? AND status = 'active'"); $own->execute([$v]);
    if ((int)$own->fetchColumn() >= AL_ALBUMS_MAX) throw new AlbumError('Höchstens ' . AL_ALBUMS_MAX . ' eigene Alben.');
    // Format: GhostID-Konten ohne VRChat können ihr eigenes Album nur mit mv = 2 nutzen
    $mv = (int)($in['mv'] ?? 1) === 2 || nx_gn_ok($v) ? 2 : 1;
    $web = isset($who['_gid']);
    $cid = 0; $eid = 0;
    if ($kind === 'club' || $kind === 'event') {
        if ($kind === 'event') {
            $e = al_event((int)($in['event'] ?? 0));
            if (!$e || $e['status'] !== 'active') throw new AlbumError('Event nicht gefunden.');
            $eid = (int)$e['id']; $cid = (int)$e['club_id'];
            if ($name === '') $name = nc_cut((string)$e['title'], 70);
        } else $cid = (int)($in['club'] ?? 0);
        $c = al_club($cid);
        // GhostCommunity: 18+-Clubs und ihre Events gibt es dort nicht – gleiche Antwort wie bei unbekannter Nummer
        if (!$c || ($web && !empty($c['adult']))) throw new AlbumError($kind === 'event' ? 'Event nicht gefunden.' : 'Club nicht gefunden.');
        if (!empty($c['adult'])) throw new AlbumError('Foto-Alben sind jugendfrei – für 18+-Clubs gibt es keine Alben.');
        if (!in_array($v, al_club_staff($cid), true)) throw new AlbumError('Nur die Club-Leitung kann Club-Alben und Foto-Wände anlegen.');
        if ($kind === 'event') {
            $ex = $db->prepare("SELECT id FROM album_albums WHERE event_id = ? AND kind = 'event' AND status = 'active'"); $ex->execute([$eid]);
            if ($ex->fetchColumn()) throw new AlbumError('Für dieses Event gibt es schon eine Foto-Wand.');
        }
        if ($name === '') $name = nc_cut((string)$c['name'], 70);
    }
    if (mb_strlen($name) < 2) throw new AlbumError('Name: mindestens 2 Zeichen.');
    $db->prepare("INSERT INTO album_albums (name, kind, owner, club_id, event_id, gen, created, status, mv) VALUES (?, ?, ?, ?, ?, 0, ?, 'active', ?)")->execute([$name, $kind, $v, $cid, $eid, time(), $mv]);
    $id = (int)$db->lastInsertId();
    if ($kind === 'friends') foreach (array_slice((array)($in['members'] ?? []), 0, AL_MEMBERS_MAX) as $m) { try { al_invite($who, $id, al_target_in((string)(is_scalar($m) ? $m : ''))); } catch (AlbumError $e) { /* unbekannt → übersprungen */ } }
    return ['ok' => true, 'id' => $id, 'msg' => 'Album angelegt.', 'album' => al_pub(al_row($id), $who)];
}
/** Wofür darf ich Club-Alben/Foto-Wände anlegen? Clubs mit mir in der Leitung (nie 18+) und deren Events (bis 30 Tage nach dem Ende, ohne Foto-Wand) */
function al_targets(array $who): array {
    $v = al_vrc($who); $db = al_db();
    $st = $db->prepare("SELECT c.id, c.name, c.adult FROM clubs c JOIN club_members m ON m.club_id = c.id WHERE c.status = 'active' AND m.vrc_id = ? AND m.status = 'active' AND m.role IN ('owner', 'mod') ORDER BY c.name LIMIT 50"); $st->execute([$v]);
    $clubs = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($c) => empty($c['adult'])));
    $out = ['clubs' => [], 'events' => []];
    foreach ($clubs as $c) {
        $out['clubs'][] = ['id' => (int)$c['id'], 'name' => $c['name']];
        $e = $db->prepare("SELECT id, title, starts, ends FROM club_events WHERE club_id = ? AND status = 'active' AND ends > ? AND id NOT IN (SELECT event_id FROM album_albums WHERE kind = 'event' AND status = 'active') ORDER BY starts LIMIT 30");
        $e->execute([(int)$c['id'], time() - AL_EVENT_DAYS * 86400]);
        foreach ($e->fetchAll(PDO::FETCH_ASSOC) as $x) $out['events'][] = ['id' => (int)$x['id'], 'title' => $x['title'], 'club' => $c['name'], 'starts' => (int)$x['starts'], 'ends' => (int)$x['ends']];
    }
    return $out;
}
/** Mitglieder mit Chat-Geräten + Epoche (wie rm_enc_members) */
function al_members(array $who, int $id): array {
    $a = al_row($id);
    $ids = al_need_member($a, $who);
    if (count($ids) > AL_MEMBERS_MAX) throw new AlbumError('Zu viele Mitglieder für ein verschlüsseltes Album (höchstens ' . AL_MEMBERS_MAX . ').');
    $devs = []; $names = [];
    if ($ids) {
        $q = implode(',', array_fill(0, count($ids), '?'));
        $st = al_db()->prepare('SELECT device_id, vrc_id, ik_sig FROM chat_devices WHERE LOWER(vrc_id) IN (' . $q . ')'); $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) $devs[strtolower($d['vrc_id'])][] = ['device' => $d['device_id'], 'ik_sig' => $d['ik_sig']];
        $st = al_db()->prepare('SELECT vrc_id, display_name FROM nexus_accounts WHERE LOWER(vrc_id) IN (' . $q . ')'); $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n) $names[strtolower($n['vrc_id'])] = (string)$n['display_name'];
    }
    $pend = [];
    if ($a['kind'] === 'friends') { $st = al_db()->prepare('SELECT vrc_id FROM album_members WHERE album_id = ? AND accepted = 0 ORDER BY added'); $st->execute([$a['id']]); $pend = $st->fetchAll(PDO::FETCH_COLUMN); }
    $list = array_map(fn($x) => ['vrc_id' => nx_cid_out($x), 'name' => $names[$x] ?? '', 'devices' => $devs[$x] ?? []], $ids);
    usort($list, fn($x, $y) => strcmp($x['vrc_id'], $y['vrc_id']));   // Browser und App prüfen diese Reihenfolge und rechnen die Epoche nach
    return ['album' => $a['id'], 'mv' => $a['mv'], 'gen' => $a['gen'], 'epoch' => al_epoch($a, $ids), 'owner' => nx_cid_out($a['owner']), 'kind' => $a['kind'],
        'pending' => array_map(fn($x) => nx_cid_out((string)$x), $pend), 'members' => $list];
}
function al_invite(array $who, int $id, string $vrc): array {
    $a = al_row($id); $vrc = strtolower(trim($vrc));
    if ($a['kind'] !== 'friends') throw new AlbumError('Bei Club-Alben und Foto-Wänden bestimmt der Club bzw. die Zusage, wer dabei ist.');
    if (al_vrc($who) !== $a['owner']) throw new AlbumError('Nur die Besitzerin/der Besitzer lädt ein.');
    if ($a['mv'] < 2 && nx_gn_ok($vrc)) throw new AlbumError('Dieses Album nimmt nur Mitglieder mit VRChat auf.');
    if (!al_valid_member($a, $vrc) || $vrc === $a['owner']) throw new AlbumError('Ungültige VRChat-ID.');
    $st = al_db()->prepare('SELECT COUNT(*) FROM nexus_accounts WHERE LOWER(vrc_id) = ? AND banned = 0'); $st->execute([$vrc]);
    if (!(int)$st->fetchColumn()) throw new AlbumError('Diese Person hat kein Nexus-Konto.');
    $ex = al_db()->prepare('SELECT COUNT(*) FROM album_members WHERE album_id = ? AND vrc_id = ?'); $ex->execute([$a['id'], $vrc]);
    if ((int)$ex->fetchColumn()) return ['ok' => true, 'msg' => 'Schon eingeladen.'];
    $all = al_db()->prepare('SELECT COUNT(*) FROM album_members WHERE album_id = ?'); $all->execute([$a['id']]);
    if ((int)$all->fetchColumn() + 1 >= AL_MEMBERS_MAX) throw new AlbumError('Höchstens ' . AL_MEMBERS_MAX . ' Mitglieder.');
    require_once __DIR__ . '/gchooks.php';
    if (gch_blocked($a['owner'], $vrc)) throw new AlbumError('Diese Person kann nicht eingeladen werden.');
    al_db()->prepare('INSERT INTO album_members (album_id, vrc_id, added, accepted) VALUES (?, ?, ?, 0)')->execute([$a['id'], $vrc, time()]);
    return ['ok' => true, 'msg' => 'Eingeladen – Zugriff gibt es erst, wenn die Person annimmt.'];
}
/** Format 1 → 2 (auch GhostID-Konten ohne VRChat): nur die Leitung, erst nach Rückfrage (confirm), nie zurück */
function al_upgrade(array $who, int $id, bool $confirm): array {
    $a = al_row($id);
    if (!al_is_lead($a, $who)) throw new AlbumError('Nur für die Leitung des Albums.');
    nc_can_post($who);
    if ($a['mv'] >= 2) return ['ok' => true, 'mv' => 2, 'msg' => 'Mitglieder ohne VRChat sind schon zugelassen.'];
    if (!$confirm) return ['ok' => false, 'confirm' => true, 'mv' => 1, 'msg' => 'Auch Mitglieder ohne VRChat zulassen? Alle brauchen dann VRC Nexus mit Album-Format 2b, ältere Versionen zeigen dieses Album nicht mehr. Das lässt sich nicht zurücknehmen.'];
    al_db()->prepare('UPDATE album_albums SET mv = 2 WHERE id = ? AND mv = 1')->execute([$a['id']]);
    $a = al_row($a['id']); al_sync_gen($a, al_member_ids($a));   // kommen dadurch Mitglieder dazu: neue Generation sofort
    return ['ok' => true, 'mv' => 2, 'msg' => 'Mitglieder ohne VRChat sind jetzt zugelassen.', 'album' => al_pub($a, $who)];
}
/** Einladung annehmen (erst dann zählt die Person als Mitglied und bekommt Schlüssel) bzw. ablehnen */
function al_accept(array $who, int $id, bool $yes): array {
    $a = al_row($id); $v = al_vrc($who);
    $st = al_db()->prepare('SELECT accepted FROM album_members WHERE album_id = ? AND vrc_id = ?'); $st->execute([$a['id'], $v]);
    $r = $st->fetchColumn(); $st->closeCursor();
    if ($r === false) throw new AlbumError('Keine Einladung für dieses Album.');
    if ($yes) al_db()->prepare('UPDATE album_members SET accepted = 1 WHERE album_id = ? AND vrc_id = ?')->execute([$a['id'], $v]);
    else al_db()->prepare('DELETE FROM album_members WHERE album_id = ? AND vrc_id = ?')->execute([$a['id'], $v]);
    return ['ok' => true, 'msg' => $yes ? 'Einladung angenommen.' : 'Einladung abgelehnt.'];
}
/** Mitglied entfernen → neue Generation (al_sync_gen): neue Epoche, neue Bilder bekommen einen neuen Schlüssel, den die entfernte Person nie erhält */
function al_remove(array $who, int $id, string $vrc): array {
    $a = al_row($id); $vrc = strtolower(trim($vrc)); $me = al_vrc($who);
    if ($a['kind'] !== 'friends') throw new AlbumError('Bei Club-Alben und Foto-Wänden bestimmt der Club bzw. die Zusage, wer dabei ist.');
    if ($me !== $a['owner'] && $me !== $vrc) throw new AlbumError('Nur die Besitzerin/der Besitzer entfernt andere.');
    if ($vrc === $a['owner']) throw new AlbumError('Die Besitzerin/der Besitzer kann nicht austreten – Album stattdessen löschen.');
    al_db()->prepare('DELETE FROM album_members WHERE album_id = ? AND vrc_id = ?')->execute([$a['id'], $vrc]);
    $a2 = al_row($a['id']); al_sync_gen($a2, al_member_ids($a2));   // neue Generation sofort
    return ['ok' => true, 'msg' => $me === $vrc ? 'Album verlassen.' : 'Entfernt – neue Bilder bekommen einen neuen Schlüssel.'];
}
/** Album samt aller Bilder löschen (nur Besitzer:in) */
function al_delete(array $who, int $id): array {
    $a = al_row($id);
    if (al_vrc($who) !== $a['owner'] && empty($who['_mod'])) throw new AlbumError('Nur die Besitzerin/der Besitzer löscht das Album.');
    $n = al_purge($a['id']);
    return ['ok' => true, 'msg' => 'Album gelöscht (' . $n . ' Bilder).'];
}
function al_purge(int $id): int {
    $db = al_db();
    $st = $db->prepare("SELECT id FROM album_photos WHERE album_id = ? AND status = 'active'"); $st->execute([$id]);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    foreach ($ids as $p) @unlink(al_file($p));
    $db->prepare("UPDATE album_photos SET status = 'deleted', meta = '' WHERE album_id = ?")->execute([$id]);
    $db->prepare('DELETE FROM album_members WHERE album_id = ?')->execute([$id]);
    // offene Meldungen über die Besitzerin/den Besitzer bleiben für die Community-Moderation (höchstens ER_OPEN_DAYS) – sonst räumte sie das Löschen des Albums weg
    $ow = $db->prepare('SELECT owner FROM album_albums WHERE id = ?'); $ow->execute([$id]); $own = strtolower((string)$ow->fetchColumn()); $ow->closeCursor();
    $rs = $db->prepare("SELECT id FROM album_reports WHERE album_id = ? AND size > 0 AND NOT (status = 'open' AND author = ?)"); $rs->execute([$id, $own]);
    foreach (array_map('intval', $rs->fetchAll(PDO::FETCH_COLUMN)) as $rid) { @unlink(al_file($rid, 'r')); $db->prepare('UPDATE album_reports SET size = 0 WHERE id = ?')->execute([$rid]); }
    $db->prepare("UPDATE album_reports SET status = 'done', resolved = ? WHERE album_id = ? AND status = 'open' AND author <> ?")->execute([time(), $id, $own]);
    $db->prepare("UPDATE album_albums SET status = 'deleted' WHERE id = ?")->execute([$id]);
    return count($ids);
}

// ---------------------------------------------------------------- Bilder (nur Chiffretext)

function al_photo_row(int $album, int $pid): array {
    $st = al_db()->prepare("SELECT * FROM album_photos WHERE id = ? AND album_id = ? AND status = 'active'"); $st->execute([$pid, $album]);
    $p = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$p) throw new AlbumError('Bild nicht gefunden.');
    foreach (['id', 'album_id', 'size', 'created'] as $k) $p[$k] = (int)$p[$k];
    return $p;
}
/**
 * Chiffretext speichern. ct = AES-256-GCM des bereinigten Bildes (App), meta = AES-256-GCM der Metadaten (App, ≤ 8 KB Base64).
 * $bin = Chiffretext als Bytes (GhostCommunity: Datei-Feld „ct“); null = ct als Base64 (App).
 * epoch muss zur aktuellen Mitgliederliste passen – sonst „neu verschlüsseln“ (wie bei den 🔒-Kanälen).
 */
function al_put(array $who, int $id, array $in, ?string $bin = null): array {
    nc_can_post($who);
    $a = al_row($id); $v = al_vrc($who);
    $ids = al_need_member($a, $who);
    $why = al_can_upload($a); if ($why !== '') throw new AlbumError($why);
    $pid = (string)($in['pid'] ?? ''); $kid = (string)($in['kid'] ?? ''); $dev = (string)($in['dev'] ?? '');
    $meta = (string)($in['meta'] ?? ''); $ct = $bin ?? base64_decode((string)($in['ct'] ?? ''), true);
    if (!preg_match('/^[0-9a-f]{32}$/', $pid) || !preg_match('/^[0-9a-f]{16}$/', $kid) || !preg_match('/^[0-9a-f]{16}$/', $dev)) throw new AlbumError('Ungültiges Bild.');
    if ($ct === false || strlen($ct) < 64 || !preg_match('#^[A-Za-z0-9+/=]{24,}$#', $meta) || strlen($meta) > AL_META_MAX) throw new AlbumError('Ungültiges Bild.');
    if (strlen($ct) > al_set('album_max_mb') * 1048576) throw new AlbumError('Bild zu groß (höchstens ' . al_set('album_max_mb') . ' MB).');
    if (count($ids) > AL_MEMBERS_MAX) throw new AlbumError('Zu viele Mitglieder für ein verschlüsseltes Album.');
    if (!hash_equals(al_epoch($a, $ids), (string)($in['epoch'] ?? ''))) throw new AlbumError('Mitglieder haben sich geändert – neue Schlüssel nötig (epoch).');
    $d = al_db()->prepare('SELECT COUNT(*) FROM chat_devices WHERE device_id = ? AND LOWER(vrc_id) = ?'); $d->execute([$dev, $v]);
    if (!(int)$d->fetchColumn()) throw new AlbumError('Unbekanntes Gerät – bitte den Privat-Chat einmal öffnen.');
    if (nw_rate_over('al|' . $v, 60)) throw new AlbumError('Zu viele Bilder auf einmal – kurz warten.');
    $lk = al_lock('put|' . $v);   // Kontingent prüfen + eintragen atomar (auch bei parallelen Anfragen)
    try { return al_put_locked($a, $v, $pid, $kid, $dev, $meta, $ct); } finally { al_unlock($lk); }
}
function al_put_locked(array $a, string $v, string $pid, string $kid, string $dev, string $meta, string $ct): array {
    if (al_used($v) + strlen($ct) > al_quota($v)) throw new AlbumError('Speicher voll – dein Kontingent für Alben ist aufgebraucht. Alte Bilder löschen schafft Platz.');
    $c = al_db()->prepare("SELECT COUNT(*) FROM album_photos WHERE album_id = ? AND status = 'active'"); $c->execute([$a['id']]);
    if ((int)$c->fetchColumn() >= AL_PHOTOS_MAX) throw new AlbumError('Album ist voll (höchstens ' . AL_PHOTOS_MAX . ' Bilder).');
    $dup = al_db()->prepare('SELECT COUNT(*) FROM album_photos WHERE album_id = ? AND pid = ?'); $dup->execute([$a['id'], $pid]);
    if ((int)$dup->fetchColumn()) throw new AlbumError('Bild schon hochgeladen.');
    al_db()->prepare("INSERT INTO album_photos (album_id, pid, kid, author, device, meta, size, created, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active')")
        ->execute([$a['id'], $pid, $kid, $v, $dev, $meta, strlen($ct), time()]);
    $pidRow = (int)al_db()->lastInsertId();
    if (@file_put_contents(al_file($pidRow), $ct) === false) { al_db()->prepare('DELETE FROM album_photos WHERE id = ?')->execute([$pidRow]); throw new AlbumError('Speichern fehlgeschlagen.'); }
    return ['ok' => true, 'id' => $pidRow, 'created' => time()];
}
function al_photo_out(array $p): array {
    return ['id' => $p['id'], 'pid' => $p['pid'], 'kid' => $p['kid'], 'author' => nx_cid_out((string)$p['author']), 'device' => $p['device'], 'meta' => $p['meta'], 'size' => $p['size'], 'created' => $p['created']];
}
/** Bilderliste (nur Metadaten-Chiffretext), neueste zuerst; before = ältere */
function al_photos(array $who, int $id, int $before = 0): array {
    $a = al_row($id); al_need_member($a, $who);
    $sql = "SELECT * FROM album_photos WHERE album_id = ? AND status = 'active'"; $args = [$a['id']];
    if ($before > 0) { $sql .= ' AND id < ?'; $args[] = $before; }
    $st = al_db()->prepare($sql . ' ORDER BY id DESC LIMIT ' . (AL_PAGE + 1)); $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > AL_PAGE;
    $items = array_map(function ($p) { foreach (['id', 'album_id', 'size', 'created'] as $k) $p[$k] = (int)$p[$k]; return al_photo_out($p); }, array_slice($rows, 0, AL_PAGE));
    return ['album' => al_pub($a, $who), 'items' => $items, 'more' => $more, 'next' => $more ? $items[count($items) - 1]['id'] : 0];
}
/** ein einzelnes Bild (Metadaten-Chiffretext) – für die Anzeige ohne die ganze Liste */
function al_photo(array $who, int $id, int $photo): array {
    $a = al_row($id); al_need_member($a, $who);
    return ['item' => al_photo_out(al_photo_row($a['id'], $photo))];
}
/** Chiffretext eines Bildes (nur aktuelle Mitglieder) */
function al_get(array $who, int $id, int $photo): string {
    $a = al_row($id); al_need_member($a, $who);
    $p = al_photo_row($a['id'], $photo);
    $bin = @file_get_contents(al_file($p['id']));
    if ($bin === false) throw new AlbumError('Bild nicht gefunden.');
    return $bin;
}
/** Bild löschen: Autor:in, Besitzer:in oder Event-/Club-Leitung (Moderation) */
function al_photo_delete(array $who, int $id, int $photo): array {
    $a = al_row($id); $v = al_vrc($who);
    $p = al_photo_row($a['id'], $photo);
    $lead = al_is_lead($a, $who) || !empty($who['_mod']);
    $own = in_array(strtolower((string)$p['author']), er_own_ids($who), true);   // auch Bilder von vor dem Verbinden mit VRChat (gn_<Konto>)
    if (!$own && !$lead) throw new AlbumError('Nur eigene Bilder (oder als Leitung des Albums).');
    al_photo_remove($p['id']);
    // Löscht die Leitung/Moderation, ist die Meldung erledigt und der Beweis nicht mehr nötig. Löscht die gemeldete Person selbst, bleibt sie offen (samt
    // geprüftem Bild, höchstens ER_OPEN_DAYS) – sonst könnte sie jede Meldung über sich wegräumen.
    if (!in_array(strtolower((string)$p['author']), er_ids($v), true)) al_photo_reports_close($p['id'], $v);
    if (!$own && $a['club_id']) { try { $c = al_club($a['club_id']); if ($c && function_exists('cl3_log')) cl3_log($c, $who, 'Album-Bild gelöscht', $p['author'], $a['name'] . ' #' . $p['id']); } catch (Throwable $e) { /* Protokoll egal */ } }
    return ['ok' => true, 'msg' => 'Bild gelöscht.'];
}

function al_photo_remove(int $pid): void {
    @unlink(al_file($pid));
    al_db()->prepare("UPDATE album_photos SET status = 'deleted', meta = '' WHERE id = ?")->execute([$pid]);
}
function al_photo_reports_close(int $pid, string $resolver): void {
    $rs = al_db()->prepare("SELECT id FROM album_reports WHERE photo_id = ? AND status = 'open'"); $rs->execute([$pid]);
    foreach (array_map('intval', $rs->fetchAll(PDO::FETCH_COLUMN)) as $rid) @unlink(al_file($rid, 'r'));
    al_db()->prepare("UPDATE album_reports SET status = 'done', resolver = ?, resolved = ?, size = 0 WHERE photo_id = ? AND status = 'open'")->execute([$resolver, time(), $pid]);
}
/**
 * Entfernen durch das Team der Webseite (Zentrale), auch wenn das Album schon weg ist → false = war schon weg. Alle Beweisbilder zu diesem Bild gehen
 * mit, auch die schon erledigter Meldungen („bleibt“) und auch, wenn das Bild selbst schon gelöscht war.
 */
function al_team_remove(int $pid): bool {
    $st = al_db()->prepare("SELECT id FROM album_photos WHERE id = ? AND status = 'active'"); $st->execute([$pid]);
    $have = (bool)$st->fetchColumn(); $st->closeCursor();
    if ($have) al_photo_remove($pid);
    al_photo_reports_close($pid, 'web');
    $rs = al_db()->prepare('SELECT id FROM album_reports WHERE photo_id = ? AND size > 0'); $rs->execute([$pid]);
    foreach (array_map('intval', $rs->fetchAll(PDO::FETCH_COLUMN)) as $rid) { @unlink(al_file($rid, 'r')); al_db()->prepare('UPDATE album_reports SET size = 0 WHERE id = ?')->execute([$rid]); }
    return $have;
}

// ---------------------------------------------------------------- Melden ohne Bruch der Verschlüsselung

/** Text, den die Autorin/der Autor beim Hochladen signiert (Ed25519, Identitätsschlüssel des Chat-Geräts) */
function al_report_payload(int $album, string $pid, int $ts, string $sha): string { return AL_REPORT_CTX . "\n" . $album . "\n" . $pid . "\n" . $ts . "\n" . $sha; }
/**
 * Mitglied legt das entschlüsselte Bild + Signatur vor; die Webseite prüft sha256(Bild) + Signatur gegen den öffentlichen Geräte-Schlüssel
 * (ist das Gerät abgemeldet: gegen `ik_sig` aus der App, er_device_key). Eine gültige Signatur zählt auch, wenn die meldende Person kein Mitglied
 * mehr oder das Bild schon gelöscht ist. Lässt es sich nicht prüfen und schickt die App `unverified: 1`, wird die Meldung als „nicht bestätigt“
 * gespeichert – ohne Bild: sonst könnte jede Person dem Team beliebige (auch strafbare oder 18+) Bilder unter fremdem Namen vorlegen.
 * Optional `category: "minor"`: die Meldung geht zusätzlich an das Team der Webseite (ebenso, wenn der Grund diesen Verdacht nennt).
 */
function al_report(array $who, int $id, array $in): array {
    $a = al_row($id); $v = al_vrc($who); $deny = '';
    try { al_need_member($a, $who); } catch (AlbumError $x) { $deny = $x->getMessage(); }
    $st = al_db()->prepare('SELECT * FROM album_photos WHERE id = ? AND album_id = ?'); $st->execute([(int)($in['photo'] ?? 0), $a['id']]);
    $p = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$p) throw new AlbumError($deny !== '' ? $deny : 'Bild nicht gefunden.');
    $allow = !empty($in['unverified']); $ts = (int)($in['ts'] ?? 0);
    $img = (string)base64_decode((string)($in['plain'] ?? ''), true);
    if (strlen($img) > al_set('album_max_mb') * 1048576) $img = '';
    $sha = hash('sha256', $img);
    $ok = $img !== '' && er_sig_ok(er_device_key((string)$p['device'], (string)$p['author'], (string)($in['ik_sig'] ?? '')), (string)($in['rsig'] ?? ''), al_report_payload($a['id'], $p['pid'], $ts, $sha));
    if (!$ok && $deny !== '') throw new AlbumError($deny);
    if (!$ok && $p['status'] !== 'active') throw new AlbumError('Bild nicht gefunden.');   // ohne Signatur und ohne Bild gäbe es nichts zu prüfen
    if (in_array(strtolower((string)$p['author']), er_own_ids($who), true)) throw new AlbumError('Eigene Bilder kannst du nicht melden – lösche sie einfach.');
    $reason = nc_cut((string)($in['reason'] ?? ''), 300);
    if ($reason === '') throw new AlbumError('Bitte kurz den Grund angeben.');
    if (!$ok && !$allow) throw new AlbumError($img === '' ? 'Bild fehlt.' : (abs($ts - (int)$p['created'] * 1000) > 86400000 ? 'Zeitstempel passt nicht zum Bild.' : 'Signatur ungültig – die Meldung lässt sich nicht nachprüfen.'));
    $mime = $ok ? al_mime($img) : ''; $size = $ok ? strlen($img) : 0; if (!$ok) $sha = '';
    $cat = er_category($in['category'] ?? ''); $hint = false;
    $team = fn(int $rid, string $why, string $bin, bool $verified) => er_team_put('album', $rid, ['place' => $a['id'], 'item' => (int)$p['id'], 'author' => strtolower((string)$p['author']), 'reporter' => $v,
        'reason' => $why, 'bin' => $bin, 'mime' => $bin !== '' ? al_mime($bin) : '', 'verified' => $verified]);
    $ids = er_ids($v);
    $lk = er_lock($v);
    try {
        $ex = er_db()->prepare('SELECT id, unverified, reason, category FROM album_reports WHERE photo_id = ? AND reporter IN (' . er_in($ids) . ') ORDER BY unverified'); $ex->execute(array_merge([(int)$p['id']], $ids));
        $old = $ex->fetch(PDO::FETCH_ASSOC); $ex->closeCursor();
        $rid = 0;
        if ($old) {   // je Konto und Bild genau einmal – nur eine nicht bestätigte darf später bestätigt werden
            $un = (int)$old['unverified'] === 1;
            if (!$ok || !$un) {   // nur der Verdacht kommt neu dazu: Meldung an das Team der Webseite nachreichen
                if ($cat !== '' && ((string)$old['category'] === $cat || !er_day_full($ids, $cat))) er_db()->prepare('UPDATE album_reports SET category = ? WHERE id = ?')->execute([$cat, (int)$old['id']]);
                if (er_urgent($reason, $cat)) {
                    $bin = $ok ? $img : (!$un && is_file(al_file((int)$old['id'], 'r')) ? (string)file_get_contents(al_file((int)$old['id'], 'r')) : '');
                    if ($team((int)$old['id'], $reason, $bin, $ok || !$un)) gwf_urgent();
                }
                return ['ok' => true, 'verified' => !$un, 'unverified' => $un, 'msg' => 'Schon gemeldet.'];
            }
            $rid = (int)$old['id'];
        }
        if (!$ok && er_day_full($ids, $cat)) throw new AlbumError(er_day_msg($cat));
        // Verdacht auf Minderjährige hat einen eigenen Topf: andere offene Meldungen halten ihn nie auf
        $op = er_db()->prepare("SELECT COUNT(*) FROM album_reports WHERE reporter = ? AND status = 'open' AND COALESCE(category, '') " . ($cat === 'minor' ? '=' : '<>') . " 'minor'"); $op->execute([$v]);
        if ((int)$op->fetchColumn() >= AL_REPORTS_OPEN) throw new AlbumError('Zu viele offene Meldungen – bitte warten, bis die Leitung sie bearbeitet hat.');
        // dringend: auch bei vollem Speicher noch einige Bilder (AL_URGENT_EXTRA) – sonst ginge gerade diese Meldung nicht
        if ($ok && al_used($v) + $size > al_quota($v) + (er_urgent($reason, $cat) ? AL_URGENT_EXTRA * al_set('album_max_mb') * 1048576 : 0)) throw new AlbumError('Speicher voll – Beweisbilder zählen zu deinem Kontingent, bis die Meldung erledigt ist.');
        $before = $rid ? $old : null;
        if ($rid) er_db()->prepare("UPDATE album_reports SET reason = ?, sha = ?, mime = ?, size = ?, created = ?, status = 'open', resolver = '', resolved = 0, unverified = 0, category = ? WHERE id = ?")->execute([$reason, $sha, $mime, $size, time(), $cat !== '' ? $cat : (string)$old['category'], $rid]);
        else {
            er_db()->prepare("INSERT INTO album_reports (album_id, photo_id, reporter, author, reason, sha, mime, size, created, status, resolver, unverified, category) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', '', ?, ?)")
                ->execute([$a['id'], (int)$p['id'], $v, $p['author'], $reason, $sha, $mime, $size, time(), $ok ? 0 : 1, $cat]);
            $rid = (int)er_db()->lastInsertId();
        }
        if ($ok) @file_put_contents(al_file($rid, 'r'), $img);   // Beweis: nur dieses eine Bild, nur für die Leitung/Moderation
        set_setting('er_used', '1');
        if (er_urgent($reason, $cat)) $hint = $team($rid, $reason, $ok ? $img : '', $ok);
        elseif ($before && er_urgent((string)$before['reason'], (string)$before['category'])) $hint = $team($rid, (string)$before['reason'], $ok ? $img : '', $ok);
    } finally { er_unlock($lk); }
    if ($hint) gwf_urgent();
    $staff = al_is_lead($a, ['vrc_id' => $p['author']]) ? ' ' . ER_MSG_STAFF : '';
    return $ok ? ['ok' => true, 'verified' => true, 'unverified' => false, 'msg' => 'Gemeldet – die Signatur der Autorin/des Autors ist bestätigt. Die Leitung des Albums sieht es sich an.' . $staff]
        : ['ok' => true, 'verified' => false, 'unverified' => true, 'msg' => ER_MSG_UNVERIFIED_PHOTO . $staff];
}
function al_mime(string $b): string {
    if (strncmp($b, "\x89PNG\r\n\x1a\n", 8) === 0) return 'image/png';
    if (strncmp($b, "\xFF\xD8\xFF", 3) === 0) return 'image/jpeg';
    if (strlen($b) >= 12 && substr($b, 0, 4) === 'RIFF' && substr($b, 8, 4) === 'WEBP') return 'image/webp';
    return 'application/octet-stream';
}
/**
 * offene Meldungen eines Albums (Leitung) bzw. aller Alben (Community-Moderation, NXK1 „mod“) – nie die über die eigene Person.
 * image = ein geprüftes Bild liegt vor (report_image) · gone = die Autorin/der Autor hat das Bild inzwischen aus dem Album gelöscht
 */
function al_reports(array $who, int $id): array {
    er_schema();
    $w = "r.status = 'open'"; $args = [];
    if ($id > 0) { $a = al_row($id); if (!al_is_lead($a, $who) && empty($who['_mod'])) throw new AlbumError('Nur für die Leitung des Albums.'); $w .= ' AND r.album_id = ?'; $args[] = $a['id']; }
    elseif (empty($who['_mod'])) throw new AlbumError('Nur für die Community-Moderation.');
    $self = er_self_ids($who);
    if ($self) { $w .= ' AND LOWER(r.author) NOT IN (' . er_in($self) . ')'; $args = array_merge($args, $self); }
    $st = al_db()->prepare('SELECT r.*, p.status AS photo_status FROM album_reports r LEFT JOIN album_photos p ON p.id = r.photo_id WHERE ' . $w . ' ORDER BY r.unverified, r.id DESC LIMIT 100'); $st->execute($args);
    return ['items' => array_map(fn($r) => ['id' => (int)$r['id'], 'album' => (int)$r['album_id'], 'photo' => (int)$r['photo_id'], 'reporter' => nx_cid_out((string)$r['reporter']), 'author' => nx_cid_out((string)$r['author']),
        'reason' => (int)$r['unverified'] ? ER_NOTICE . ' · ' . $r['reason'] : $r['reason'], 'sha' => $r['sha'], 'mime' => $r['mime'], 'created' => (int)$r['created'],
        'verified' => !(int)$r['unverified'], 'unverified' => (bool)(int)$r['unverified'], 'notice' => (int)$r['unverified'] ? ER_NOTICE : '',
        'image' => !(int)$r['unverified'] && (int)$r['size'] > 0, 'gone' => $r['photo_status'] !== 'active'], $st->fetchAll(PDO::FETCH_ASSOC))];
}
function al_report_row(array $who, int $rid): array {
    $st = al_db()->prepare('SELECT * FROM album_reports WHERE id = ?'); $st->execute([$rid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r || in_array(strtolower((string)$r['author']), er_self_ids($who), true)) throw new AlbumError('Meldung nicht gefunden.');   // über sich selbst: wie „gibt es nicht“
    $ok = !empty($who['_mod']);
    // Album weg oder unsichtbar (18+-Club): für alle außer der Moderation wie „gibt es nicht“
    if (!$ok) { try { $ok = al_is_lead(al_row((int)$r['album_id']), $who); } catch (AlbumError $e) { throw new AlbumError('Meldung nicht gefunden.'); } }
    if (!$ok) throw new AlbumError('Nur für die Leitung des Albums.');
    return $r;
}
/**
 * gemeldetes Bild (geprüfter Klartext, den das meldende Mitglied vorgelegt hat) → [mime, bytes]. Die Leitung sieht es wie im Album; die
 * Community-Moderation gehört nicht zum Album und ein gemeldetes Bild kann 18+ sein – dort nur mit wirksamem Verified 18+ und NSFW an.
 */
function al_report_image(array $who, int $rid): array {
    $r = al_report_row($who, $rid); $lead = false;
    try { $lead = al_is_lead(al_row((int)$r['album_id']), $who); } catch (AlbumError $e) { /* Album weg */ }
    if (!$lead && empty($who['_nsfw'])) throw new AlbumError('Gemeldete Bilder darf nur ansehen, wer ein gültiges Verified 18+ hat und 18+ eingeschaltet hat.');
    $bin = @file_get_contents(al_file((int)$r['id'], 'r'));
    if ($bin === false) throw new AlbumError((int)($r['unverified'] ?? 0) ? 'Zu dieser nicht bestätigten Meldung gibt es kein Bild – sieh im Album selbst nach.' : 'Beweisbild nicht mehr vorhanden.');
    return [$r['mime'] ?: 'application/octet-stream', $bin];
}
/** Meldung erledigen: „keep“ (Bild bleibt) oder „delete“ (Bild weg) */
function al_report_resolve(array $who, int $rid, string $do): array {
    $r = al_report_row($who, $rid);
    if ($do === 'delete') { try { al_photo_delete($who, (int)$r['album_id'], (int)$r['photo_id']); } catch (AlbumError $e) { /* schon weg */ } }
    elseif ($do !== 'keep') throw new AlbumError('Unbekannt.');
    al_db()->prepare("UPDATE album_reports SET status = 'done', resolver = ?, resolved = ? WHERE id = ?")->execute([al_vrc($who), time(), $rid]);
    if ($do === 'delete') @unlink(al_file($rid, 'r'));   // Beweisbild sofort weg; bei „bleibt“ nach AL_EVIDENCE_DAYS (al_cleanup)
    al_cleanup();
    return ['ok' => true, 'msg' => $do === 'delete' ? 'Bild gelöscht, Meldung erledigt.' : 'Meldung erledigt – Bild bleibt.'];
}

/**
 * Fristen: Beweisbilder erledigter Meldungen nach AL_EVIDENCE_DAYS löschen; offene Meldungen, die nicht bestätigt sind oder deren Bild schon aus dem
 * Album gelöscht ist, nach ER_OPEN_DAYS schließen (samt Beweisbild). Läuft beim Bearbeiten und über al_list gelegentlich mit.
 */
function al_cleanup(?int $now = null): int {
    $now = $now ?? time(); $n = 0; $db = al_db(); er_schema();
    $db->prepare("UPDATE album_reports SET status = 'done', resolver = 'abgelaufen', resolved = ? WHERE status = 'open' AND created < ? AND (unverified = 1 OR photo_id NOT IN (SELECT id FROM album_photos WHERE status = 'active'))")->execute([$now - AL_EVIDENCE_DAYS * 86400 - 1, $now - ER_OPEN_DAYS * 86400]);
    $st = $db->prepare("SELECT id FROM album_reports WHERE status = 'done' AND resolved > 0 AND resolved < ? AND size > 0"); $st->execute([$now - AL_EVIDENCE_DAYS * 86400]);
    foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $rid) { @unlink(al_file($rid, 'r')); $db->prepare('UPDATE album_reports SET size = 0 WHERE id = ?')->execute([$rid]); $n++; }
    $db->prepare("UPDATE album_reports SET reason = '' WHERE status = 'done' AND resolved > 0 AND resolved < ? AND reason <> ''")->execute([$now - AL_EVIDENCE_DAYS * 86400]);
    return $n;
}

// ---------------------------------------------------------------- Datenschutz (me.php)

function al_export_vrc(string $vrc): array {
    $vrc = strtolower($vrc); $db = al_db();
    $st = $db->prepare("SELECT id, name, kind, created FROM album_albums WHERE owner = ? AND status = 'active' ORDER BY id"); $st->execute([$vrc]);
    $albums = array_map(fn($a) => ['id' => (int)$a['id'], 'name' => $a['name'], 'kind' => $a['kind'], 'created' => date('c', (int)$a['created'])], $st->fetchAll(PDO::FETCH_ASSOC));
    $st = $db->prepare("SELECT id, album_id, size, created FROM album_photos WHERE author = ? AND status = 'active' ORDER BY id"); $st->execute([$vrc]);
    $photos = array_map(fn($p) => ['id' => (int)$p['id'], 'album' => (int)$p['album_id'], 'bytes' => (int)$p['size'], 'created' => date('c', (int)$p['created']), 'note' => 'Ende-zu-Ende verschlüsselt – Inhalt nur in der App lesbar.'], $st->fetchAll(PDO::FETCH_ASSOC));
    return ['albums' => $albums, 'photos' => $photos, 'reports' => er_export('album_reports', $vrc)];
}
/** Konto-Löschung: eigene Alben (samt aller Bilder darin), eigene Bilder in fremden Alben, Mitgliedschaften. Meldungen bleiben (Moderations-Nachweis). */
function al_delete_vrc(string $vrc): int {
    $vrc = strtolower($vrc); $db = al_db(); $n = 0;
    $st = $db->prepare("SELECT id FROM album_albums WHERE owner = ? AND status = 'active'"); $st->execute([$vrc]);
    foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $id) $n += al_purge($id);
    $st = $db->prepare("SELECT id FROM album_photos WHERE author = ? AND status = 'active'"); $st->execute([$vrc]);
    foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $p) { @unlink(al_file($p)); $n++; }
    $db->prepare("UPDATE album_photos SET status = 'deleted', meta = '' WHERE author = ?")->execute([$vrc]);
    $db->prepare('DELETE FROM album_members WHERE vrc_id = ?')->execute([$vrc]);   // Generation steigt beim nächsten Zugriff (al_sync_gen)
    // Beweisbilder, an denen das Konto beteiligt ist (als Autor:in oder Meldende:r), sofort löschen; die Meldung selbst bleibt als Nachweis
    $st = $db->prepare('SELECT id FROM album_reports WHERE (author = ? OR reporter = ?) AND size > 0'); $st->execute([$vrc, $vrc]);
    foreach (array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)) as $rid) @unlink(al_file($rid, 'r'));
    $db->prepare("UPDATE album_reports SET size = 0, status = CASE WHEN status = 'open' THEN 'done' ELSE status END, resolved = CASE WHEN resolved = 0 THEN ? ELSE resolved END, resolver = CASE WHEN resolver = '' THEN 'konto-geloescht' ELSE resolver END WHERE author = ? OR reporter = ?")->execute([time(), $vrc, $vrc]);
    return $n;
}

// ---------------------------------------------------------------- Schnittstelle (nexusalbum.php, community_albums.php)

/** Album, um das es bei dieser Aktion geht (0 = keins) */
function al_action_album(string $a, array $in): int {
    if ($a !== 'report_image' && $a !== 'report_resolve') return (int)($in['album'] ?? 0);
    $st = al_db()->prepare('SELECT album_id FROM album_reports WHERE id = ?'); $st->execute([(int)($in['id'] ?? 0)]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
/**
 * App: Versionen ohne „mv“ kennen keine gn_-Kennungen und lehnten die ganze Mitgliederliste ab. Deshalb fehlen mv-2-Alben in „list“ und jede
 * Aktion darauf sagt, dass eine neuere Version nötig ist. Die Community-Moderation (mod) kann Meldungen und Bilder trotzdem bearbeiten.
 */
function al_app_action(array $who, string $a, array $in): array {
    if ((int)($in['mv'] ?? 1) >= 2) return al_action($who, $a, $in);
    $mod = !empty($who['_mod']) && in_array($a, ['delete', 'photo_delete', 'reports', 'report_image', 'report_resolve'], true);
    if (!$mod && !in_array($a, ['list', 'create', 'targets'], true) && ($id = al_action_album($a, $in)) > 0) {
        try { $mv = al_row($id)['mv']; } catch (AlbumError $e) { $mv = 1; }   // unbekannt/unsichtbar: die Aktion antwortet wie immer
        if ($mv >= 2) throw new AlbumError(AL_MSG_NEW_APP);
    }
    $r = al_action($who, $a, $in);
    if ($a === 'list') foreach (['albums', 'invites'] as $k) $r[$k] = array_values(array_filter($r[$k], fn($x) => $x['mv'] < 2));
    return $r;
}

/** Aktion ausführen → Array (JSON) oder ['__bin' => [mime, bytes]] */
function al_action(array $who, string $a, array $in): array {
    $id = (int)($in['album'] ?? 0);
    switch ($a) {
        case 'list': return al_list($who);
        case 'create': return al_create($who, $in);
        case 'targets': return al_targets($who);
        case 'members': return al_members($who, $id);
        case 'invite': return al_invite($who, $id, al_target_in((string)($in['vrc_id'] ?? '')));
        case 'remove': return al_remove($who, $id, al_target_in((string)($in['vrc_id'] ?? '')));
        case 'upgrade': return al_upgrade($who, $id, in_array($in['confirm'] ?? null, [true, 1, '1'], true));
        case 'leave': return al_remove($who, $id, al_vrc($who));
        case 'delete': return al_delete($who, $id);
        case 'put': return al_put($who, $id, $in);
        case 'photos': return al_photos($who, $id, (int)($in['before'] ?? 0));
        case 'photo': return al_photo($who, $id, (int)($in['photo'] ?? 0));
        case 'accept': return al_accept($who, $id, true);
        case 'decline': return al_accept($who, $id, false);
        case 'get': return ['__bin' => ['application/octet-stream', al_get($who, $id, (int)($in['photo'] ?? 0))]];
        case 'photo_delete': return al_photo_delete($who, $id, (int)($in['photo'] ?? 0));
        case 'report': return al_report($who, $id, $in);
        case 'reports': return al_reports($who, $id);
        case 'report_image': return ['__bin' => al_report_image($who, (int)($in['id'] ?? 0))];
        case 'report_resolve': return al_report_resolve($who, (int)($in['id'] ?? 0), (string)($in['do'] ?? ''));
    }
    throw new AlbumError('Unbekannte Aktion.');
}
