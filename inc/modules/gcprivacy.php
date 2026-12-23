<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity: Einwilligungen und Sichtbarkeit – je Zweck ein eigener Schalter mit Fassung, Zeitpunkt und Widerruf.
 * Keine Zeile = aus. Nichts ist vorausgewählt; eine Zustimmung gilt nur für die Fassung, unter der sie gegeben wurde.
 * Zustimmen und Widerrufen sind derselbe Aufruf (gp_set); in „Ansicht als Rolle“ ist beides gesperrt.
 * Eine Zustimmung gehört dem Konto (uid) UND der Kennung, unter der sie gegeben wurde (vrc_id): Sie wirkt nur, solange genau dieses aktive Konto
 * diese Kennung gerade trägt. VRChat verbinden, trennen oder wechseln beendet sie sofort – sie geht nie auf eine andere Kennung oder Person über,
 * es wird neu gefragt. gp_settle() räumt die alten Zeilen danach nur noch auf (samt Ereignis „privacy“, damit abhängige Daten verschwinden).
 * Gesperrte Konten und Konten ohne Recht kommen nicht mehr an die Schalter, können aber alles widerrufen: gp_revoke_all() (Karte in community.php).
 * Nachweis: gc_privacy_log (1 Jahr). Löschen: KL_REGELN (konto_loeschen.php). Plan: docs/ghostcommunity-plan.md, Etappen 7/8.
 */
require_once __DIR__ . '/nexuscomm.php';

/** Zweck => [Fassung der Einwilligung ('' = reine Einstellung), erlaubte Werte, Standard = aus]. Text geändert → Fassung hochzählen. */
const GP_FIELDS = [
    'log_on'         => ['1', ['0', '1'], '0'],                        // Freundes-Log führen
    'follow_visible' => ['1', ['0', '1'], '0'],                        // Leute sehen, dass ich ihnen neu folge
    'meet_on'        => ['1', ['0', '1'], '0'],                        // gemeinsame Events merken
    'net_on'         => ['1', ['0', '1'], '0'],                        // Verbindungen im Netz gemeinsamer Freunde
    'voice_show'     => ['1', ['none', 'friends', 'channel'], 'none'], // Name in „Wer ist da?“ (Reihenfolge = streng → offen)
    'log_days'       => ['', ['30', '90', '365'], '90'],               // Aufbewahrung des Logs (keine Einwilligung)
];
/** Kurzname je Einwilligung (Karte zum Widerrufen; Ansichten dürfen ihn mitbenutzen) */
const GP_LABELS = ['log_on' => 'Freundes-Log führen', 'follow_visible' => 'Leute sehen, dass ich ihnen neu folge', 'meet_on' => 'Gemeinsame Events merken',
    'net_on' => 'Meine Verbindungen im Netz gemeinsamer Freunde zeigen', 'voice_show' => 'Mein Name in „Wer ist da?“ der Sprachräume'];
const GP_LOG_KEEP = 365 * 86400;

function gp_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('gcprivacy_schema', '0') === '1') return;
    nc_db()->exec("
        CREATE TABLE IF NOT EXISTS gc_privacy (uid INTEGER NOT NULL, vrc_id TEXT NOT NULL, k TEXT NOT NULL, v TEXT NOT NULL DEFAULT '', ver TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (uid, k));
        CREATE TABLE IF NOT EXISTS gc_privacy_log (id INTEGER PRIMARY KEY AUTOINCREMENT, uid INTEGER NOT NULL, vrc_id TEXT NOT NULL, k TEXT NOT NULL, v TEXT NOT NULL, ver TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS idx_gc_privacy_vrc ON gc_privacy(vrc_id);
        CREATE INDEX IF NOT EXISTS idx_gc_privacy_log ON gc_privacy_log(uid);
    ");
    set_setting('gcprivacy_schema', '1');
}
function gp_db(): PDO { gp_schema(); return nc_db(); }

/**
 * Heutige Community-Kennung aktiver Konten: [uid => Kennung], '' = nicht eindeutig (VRChat-ID an mehreren Konten); inaktive/fehlende Konten fehlen.
 * Dasselbe Ergebnis wie gid_ident(), aber gebündelt für Listen. Lesefehler werfen.
 */
function gp_idents(array $uids): array {
    require_once __DIR__ . '/ghostid.php';
    $uids = array_values(array_unique(array_filter(array_map('intval', $uids), fn($u) => $u > 0)));
    $out = []; $db = nc_db();
    $q = function (PDO $d, string $sql, array $args): array { $st = $d->prepare(str_replace('(?)', '(' . implode(', ', array_fill(0, count($args), '?')) . ')', $sql)); $st->execute($args); return $st->fetchAll(PDO::FETCH_NUM); };
    foreach (array_chunk($uids, 500) as $part) {
        $vid = $app = $many = [];
        foreach ($q($db, 'SELECT user_id, vrc_id FROM accounts WHERE user_id IN (?)', $part) as [$u, $v]) { $v = strtolower(trim((string)$v)); if (nx_uid_ok($v)) $vid[(int)$u] = $v; }
        if ($vid) foreach ($q($db, 'SELECT LOWER(vrc_id) FROM accounts WHERE LOWER(vrc_id) IN (?) GROUP BY LOWER(vrc_id) HAVING COUNT(*) > 1', array_values(array_unique($vid))) as [$v]) $many[(string)$v] = true;
        foreach ($q($db, 'SELECT DISTINCT gn_uid FROM nexus_devices WHERE gn_uid IN (?)', $part) as [$u]) $app[(int)$u] = true;
        foreach ($q(site_db(), 'SELECT id FROM users WHERE active <> 0 AND id IN (?)', $part) as [$u]) {
            $u = (int)$u;
            if (isset($vid[$u])) $out[$u] = isset($many[$vid[$u]]) ? '' : $vid[$u];
            elseif (isset($app[$u])) { try { $out[$u] = strtolower(gid_ident($u)[0]); } catch (GidError $e) { $out[$u] = ''; } }   // nur über die App verknüpft
            else $out[$u] = gid_cid($u);
        }
    }
    return $out;
}
/** Nur Zeilen (uid, vrc_id), deren Konto die Kennung heute noch trägt */
function gp_bound(array $rows): array {
    if (!$rows) return [];
    $now = gp_idents(array_column($rows, 'uid'));
    return array_values(array_filter($rows, fn($r) => ($now[(int)$r['uid']] ?? '') === strtolower((string)$r['vrc_id'])));
}
/** Geltende Zeilen einer Kennung: Zweck => [uid, vrc_id, k, v, ver, at] */
function gp_rows(string $id): array {
    $st = gp_db()->prepare('SELECT uid, vrc_id, k, v, ver, at FROM gc_privacy WHERE vrc_id = ?'); $st->execute([strtolower($id)]);
    $out = [];
    foreach (gp_bound($st->fetchAll(PDO::FETCH_ASSOC)) as $r) $out[$r['k']] = $r;
    return $out;
}
/** Alle gespeicherten Zeilen eines Kontos, egal unter welcher Kennung (Aufräumen, Widerruf) */
function gp_account_rows(int $uid): array {
    $st = gp_db()->prepare('SELECT uid, vrc_id, k, v, ver, at FROM gc_privacy WHERE uid = ? ORDER BY k'); $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Wirksamer Wert: unbekannter Wert oder veraltete Fassung zählt als Standard */
function gp_effective(string $field, ?array $row): string {
    [$ver, $values, $def] = GP_FIELDS[$field];
    return $row && (string)$row['ver'] === $ver && in_array((string)$row['v'], $values, true) ? (string)$row['v'] : $def;
}
/** Wirksamer Wert als Text (z. B. voice_show); unbekannter Zweck oder Fehler → Standard bzw. '' (= aus) */
function gp_value(string $id, string $field): string {
    if (!isset(GP_FIELDS[$field])) return '';
    try { return gp_effective($field, gp_rows($id)[$field] ?? null); }
    catch (Throwable $e) { error_log('gp_value: ' . get_class($e)); return GP_FIELDS[$field][2]; }
}
/** Ist dieser Zweck eingeschaltet? Im Zweifel nein. */
function gp_on(string $id, string $field): bool { return !in_array(gp_value($id, $field), ['', '0', 'none'], true) && $field !== 'log_days'; }
/** Dasselbe für viele Kennungen auf einmal: [Kennung => true] nur für eingeschaltete (Fehler → leer) */
function gp_on_many(array $ids, string $field): array {
    if (!isset(GP_FIELDS[$field]) || $field === 'log_days') return [];
    [$ver, $values, $def] = GP_FIELDS[$field];
    $out = [];
    try {
        $db = gp_db();
        foreach (array_chunk(array_values(array_unique(array_map('strtolower', $ids))), 500) as $part) {
            $st = $db->prepare('SELECT uid, vrc_id, v FROM gc_privacy WHERE k = ? AND ver = ? AND vrc_id IN (' . implode(', ', array_fill(0, count($part), '?')) . ')');
            $st->execute(array_merge([$field, $ver], $part));
            foreach (gp_bound(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($r) => $r['v'] !== $def && in_array($r['v'], $values, true))) as $r) $out[$r['vrc_id']] = true;
        }
    } catch (Throwable $e) { error_log('gp_on_many: ' . get_class($e)); return []; }
    return $out;
}
/** Alle Schalter einer Kennung in Anzeige-Form: Ja/Nein als bool, log_days als Zahl, voice_show als Text */
function gp_get(string $id): array {
    try { $rows = gp_rows($id); } catch (Throwable $e) { error_log('gp_get: ' . get_class($e)); $rows = []; }
    $out = [];
    foreach (GP_FIELDS as $k => [, $values]) {
        $v = gp_effective($k, $rows[$k] ?? null);
        $out[$k] = $values === ['0', '1'] ? $v === '1' : ($k === 'log_days' ? (int)$v : $v);
    }
    return $out;
}

/** Nachweis schreiben */
function gp_note(int $uid, string $id, string $field, string $value): void {
    gp_db()->prepare('INSERT INTO gc_privacy_log (uid, vrc_id, k, v, ver, at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$uid, $id, $field, $value, GP_FIELDS[$field][0], time()]);
}
/** Beendete Einwilligungen [[Kennung, Zweck, alter Wert], …] als Ereignis „privacy“ melden – NACH einer Transaktion (Module dürfen dort Tabellen anlegen) */
function gp_fire_ended(array $ended): void {
    require_once __DIR__ . '/gchooks.php';
    foreach ($ended as [$id, $k, $old]) gch_fire('privacy', $id, $k, $old, GP_FIELDS[$k][2]);
}
/**
 * Das Konto trägt jetzt die Kennung $id: Zustimmungen unter jeder anderen Kennung enden (Nachweis bekommt einen Eintrag „aus“), es wird neu gefragt.
 * Die Aufbewahrungsdauer (keine Einwilligung) wandert mit, aber nie länger als der Standard. Rückgabe: beendete Einwilligungen für gp_fire_ended().
 */
function gp_settle(int $uid, string $id): array {
    $id = strtolower($id); $db = gp_db(); $ended = [];
    if ($uid <= 0 || $id === '') return [];
    $rows = array_filter(gp_account_rows($uid), fn($r) => strtolower((string)$r['vrc_id']) !== $id);
    if (!$rows) return [];
    $own = !$db->inTransaction() && $db->beginTransaction();
    try {
        foreach ($rows as $r) {
            $k = (string)$r['k'];
            if (isset(GP_FIELDS[$k]) && GP_FIELDS[$k][0] === '') {
                $v = gp_rank($k, $r) < gp_rank($k, null) ? (string)$r['v'] : GP_FIELDS[$k][2];
                $db->prepare('UPDATE gc_privacy SET vrc_id = ?, v = ? WHERE uid = ? AND k = ?')->execute([$id, $v, $uid, $k]);
                continue;
            }
            $db->prepare('DELETE FROM gc_privacy WHERE uid = ? AND k = ?')->execute([$uid, $k]);
            if (!isset(GP_FIELDS[$k]) || (string)$r['v'] === GP_FIELDS[$k][2]) continue;
            gp_note($uid, (string)$r['vrc_id'], $k, GP_FIELDS[$k][2]);
            $ended[] = [(string)$r['vrc_id'], $k, (string)$r['v']];
        }
        if ($own) $db->commit();
    } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
    return $ended;
}
/** VRChat verbunden, getrennt oder gewechselt (vrchat.php): sofort aufräumen. Darf nie stoppen; ohne Tabelle gibt es nichts zu tun. */
function gp_identity_changed(int $uid): void {
    try {
        if (setting('gcprivacy_schema', '0') !== '1' || !gp_account_rows($uid)) return;
        gp_fire_ended(gp_settle($uid, gp_idents([$uid])[$uid] ?? ''));
    } catch (Throwable $e) { error_log('gp_identity_changed: ' . get_class($e) . ' ' . $e->getMessage()); }
}
/** Die eigenen Schalter (Formular): nur für die Person aus der Sitzung */
function gp_own(array $who, array $user = []): array {
    if (empty($user['preview'])) gp_fire_ended(gp_settle((int)($who['_gid'] ?? 0), (string)$who['vrc_id']));
    return gp_get((string)$who['vrc_id']);
}

/**
 * Schalter setzen = zustimmen bzw. widerrufen. $who aus gid_who(), $user = current_user().
 * Werte: Ja/Nein '1'/'0' (oder bool), voice_show none|friends|channel, log_days 30|90|365. Alles andere wird abgelehnt (nie als Zustimmung gedeutet).
 */
function gp_set(array $who, string $field, $value, array $user): array {
    require_once __DIR__ . '/ghostid.php';
    if ((int)($who['_gid'] ?? 0) <= 0 || (int)($user['id'] ?? 0) !== (int)$who['_gid']) throw new GidError('Bitte anmelden.');
    if (!isset(GP_FIELDS[$field])) throw new GidError('Unbekannte Einstellung.');
    [$ver, $values] = GP_FIELDS[$field];
    if (is_bool($value)) $value = $value ? '1' : '0';
    $value = is_int($value) ? (string)$value : $value;
    if (!is_string($value) || !in_array($value, $values, true)) throw new GidError('Ungültiger Wert.');
    $id = strtolower((string)$who['vrc_id']);
    if (!empty($user['preview'])) {   // „Ansicht als Rolle“: nur widerrufen (Wert „aus“), nie einschalten oder die Frist ändern
        if ($ver === '' || $value !== GP_FIELDS[$field][2]) throw new GidError('Nicht während „Ansicht als Rolle“.');
        gp_revoke_all($user, $field);
        return ['privacy' => gp_get($id), 'msg' => 'Gespeichert.'];
    }
    $uid = (int)$who['_gid']; $db = gp_db();
    gp_fire_ended(gp_settle($uid, $id));
    $row = gp_rows($id)[$field] ?? null;
    $old = gp_effective($field, $row);
    if ($row ? ((string)$row['v'] === $value && (string)$row['ver'] === $ver) : $value === GP_FIELDS[$field][2])
        return ['privacy' => gp_get($id), 'msg' => 'Gespeichert.'];
    $own = !$db->inTransaction() && $db->beginTransaction();
    try {
        gp_put($uid, $id, $field, $value);
        if ($own) $db->commit();
    } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
    require_once __DIR__ . '/gchooks.php';
    gch_fire('privacy', $id, $field, $old, $value);   // z. B. Widerruf → betroffene Einträge löschen
    return ['privacy' => gp_get($id), 'msg' => 'Gespeichert.'];
}

/** Zeile + Nachweis schreiben */
function gp_put(int $uid, string $id, string $field, string $value): void {
    gp_db()->prepare('INSERT INTO gc_privacy (uid, vrc_id, k, v, ver, at) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(uid, k) DO UPDATE SET vrc_id = excluded.vrc_id, v = excluded.v, ver = excluded.ver, at = excluded.at')
        ->execute([$uid, $id, $field, $value, GP_FIELDS[$field][0], time()]);
    gp_note($uid, $id, $field, $value);
}

/** Erteilte Einwilligungen eines Kontos (Zwecke), auch unter früherer Kennung oder Fassung – für die Karte zum Widerrufen */
function gp_open(int $uid): array {
    if ($uid <= 0 || setting('gcprivacy_schema', '0') !== '1') return [];   // Seitenaufruf legt keine Tabelle an
    return array_values(array_column(array_filter(gp_account_rows($uid), fn($r) => isset(GP_LABELS[$r['k']]) && (string)$r['v'] !== GP_FIELDS[$r['k']][2]), 'k'));
}
/** Alles (oder nur das Feld $only) widerrufen: geht immer – auch gesperrt, ohne Recht „community.use“ und in „Ansicht als Rolle“ (schaltet nur aus); nur das eigene Konto ($user = current_user()) */
function gp_revoke_all(array $user, ?string $only = null): int {
    require_once __DIR__ . '/ghostid.php';
    $uid = (int)($user['id'] ?? 0);
    if ($uid <= 0) throw new GidError('Bitte anmelden.');
    $db = gp_db(); $ended = [];
    $own = !$db->inTransaction() && $db->beginTransaction();
    try {
        foreach (gp_account_rows($uid) as $r) {
            if (!isset(GP_LABELS[$r['k']]) || (string)$r['v'] === GP_FIELDS[$r['k']][2] || ($only !== null && $r['k'] !== $only)) continue;
            gp_put($uid, (string)$r['vrc_id'], $r['k'], GP_FIELDS[$r['k']][2]);
            $ended[] = [(string)$r['vrc_id'], $r['k'], (string)$r['v']];
        }
        if ($own) $db->commit();
    } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
    gp_fire_ended($ended);
    return count($ended);
}

/** priv_get · priv_set (k, v) */
function gp_action(array $who, string $sub, array $in, array $user): array {
    require_once __DIR__ . '/ghostid.php';
    if ($sub === 'get') return ['privacy' => gp_own($who, $user)];
    if ($sub === 'set') return gp_set($who, is_string($in['k'] ?? null) ? $in['k'] : '', $in['v'] ?? null, $user);
    throw new GidError('Unbekannte Aktion.');
}

/** Strenge eines Werts (kleiner = strenger): Position in der Werteliste, die von streng nach offen geordnet ist */
function gp_rank(string $field, ?array $row): int { return (int)array_search(gp_effective($field, $row), GP_FIELDS[$field][1], true); }
/** Aufgabe „gccare“: Nachweise nach einem Jahr löschen (die geltende Einstellung samt Fassung und Zeitpunkt bleibt); Zustimmungen unter früheren Kennungen beenden */
function gp_care(): int {
    $db = gp_db();
    $st = $db->prepare('DELETE FROM gc_privacy_log WHERE at < ?'); $st->execute([time() - GP_LOG_KEEP]);
    $n = $st->rowCount();
    foreach (gp_idents($db->query('SELECT DISTINCT uid FROM gc_privacy')->fetchAll(PDO::FETCH_COLUMN)) as $uid => $id) { $e = gp_settle($uid, $id); gp_fire_ended($e); $n += count($e); }
    return $n;
}

// ---------------------------------------------------------------- Datenexport (nur eigene Zeilen)

function gp_in(PDO $db, string $sql, array $ids): array {
    $st = $db->prepare(str_replace('(?)', '(' . implode(', ', array_fill(0, count($ids), '?')) . ')', $sql));
    $args = [];
    for ($i = substr_count($sql, '(?)'); $i > 0; $i--) $args = array_merge($args, array_values($ids));
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gp_export(array $ids, int $uid): array {
    $db = gp_db();
    return ['settings' => gp_in($db, 'SELECT vrc_id, k, v, ver, at FROM gc_privacy WHERE uid IN (?) ORDER BY k', [$uid]),
        'consent_log' => gp_in($db, 'SELECT vrc_id, k, v, ver, at FROM gc_privacy_log WHERE uid IN (?) ORDER BY id', [$uid])];
}
/** Album-Übersicht (Inhalte sind Ende-zu-Ende verschlüsselt und stehen nicht im Export) */
function gp_export_albums(array $ids): array {
    require_once __DIR__ . '/albums.php';
    $db = al_db();
    return ['owned' => gp_in($db, "SELECT id, name, kind, created FROM album_albums WHERE owner IN (?) AND status = 'active' ORDER BY id", $ids),
        'memberships' => gp_in($db, "SELECT m.album_id, a.name, m.added, m.accepted FROM album_members m JOIN album_albums a ON a.id = m.album_id WHERE m.vrc_id IN (?) AND a.status = 'active' ORDER BY m.album_id", $ids),
        'photos' => gp_in($db, "SELECT id, album_id, size, created FROM album_photos WHERE author IN (?) AND status = 'active' ORDER BY id", $ids)];
}
/** 🔒-Räume: nur Metadaten der eigenen Nachrichten */
function gp_export_enc(array $ids): array {
    require_once __DIR__ . '/rooms.php';
    return ['messages' => gp_in(rm_db(), "SELECT id, room_id, device, size, created FROM comm_room_enc WHERE author IN (?) AND status = 'visible' ORDER BY id", $ids)];
}
