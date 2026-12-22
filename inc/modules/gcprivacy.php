<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity: Einwilligungen und Sichtbarkeit – je Zweck ein eigener Schalter mit Fassung, Zeitpunkt und Widerruf.
 * Keine Zeile = aus. Nichts ist vorausgewählt; eine Zustimmung gilt nur für die Fassung, unter der sie gegeben wurde.
 * Zustimmen und Widerrufen sind derselbe Aufruf (gp_set); in „Ansicht als Rolle“ ist beides gesperrt.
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
const GP_LOG_KEEP = 365 * 86400;

function gp_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('gcprivacy_schema', '0') === '1') return;
    nc_db()->exec("
        CREATE TABLE IF NOT EXISTS gc_privacy (vrc_id TEXT NOT NULL, k TEXT NOT NULL, v TEXT NOT NULL DEFAULT '', ver TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (vrc_id, k));
        CREATE TABLE IF NOT EXISTS gc_privacy_log (id INTEGER PRIMARY KEY AUTOINCREMENT, vrc_id TEXT NOT NULL, k TEXT NOT NULL, v TEXT NOT NULL, ver TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS idx_gc_privacy_log ON gc_privacy_log(vrc_id);
    ");
    set_setting('gcprivacy_schema', '1');
}
function gp_db(): PDO { gp_schema(); return nc_db(); }

/** Gespeicherte Zeilen einer Kennung: Zweck => [v, ver, at] */
function gp_rows(string $id): array {
    $st = gp_db()->prepare('SELECT k, v, ver, at FROM gc_privacy WHERE vrc_id = ?'); $st->execute([strtolower($id)]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['k']] = $r;
    return $out;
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
            $st = $db->prepare('SELECT vrc_id, v FROM gc_privacy WHERE k = ? AND ver = ? AND vrc_id IN (' . implode(', ', array_fill(0, count($part), '?')) . ')');
            $st->execute(array_merge([$field, $ver], $part));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ($r['v'] !== $def && in_array($r['v'], $values, true)) $out[$r['vrc_id']] = true;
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

/**
 * Einstellungen einer früheren Kennung derselben Person (z. B. VRChat getrennt → wieder gn_<Konto>) auf die jetzige holen – sonst ließe sich
 * eine Zustimmung nicht mehr widerrufen.
 */
function gp_adopt(int $uid, string $id): void {
    if ($uid <= 0) return;
    require_once __DIR__ . '/konto_loeschen.php';
    // nur Kennungen, die allein diesem Konto gehören
    foreach (array_merge(kl_vids($uid), ['gn_' . $uid]) as $alt) if ($alt !== strtolower($id) && gp_rows($alt)) gp_merge($alt, strtolower($id));
}
/** Die eigenen Schalter (Formular): nur für die Person aus der Sitzung */
function gp_own(array $who, array $user = []): array {
    if (empty($user['preview'])) gp_adopt((int)($who['_gid'] ?? 0), (string)$who['vrc_id']);
    return gp_get((string)$who['vrc_id']);
}

/**
 * Schalter setzen = zustimmen bzw. widerrufen. $who aus gid_who(), $user = current_user().
 * Werte: Ja/Nein '1'/'0' (oder bool), voice_show none|friends|channel, log_days 30|90|365. Alles andere wird abgelehnt (nie als Zustimmung gedeutet).
 */
function gp_set(array $who, string $field, $value, array $user): array {
    require_once __DIR__ . '/ghostid.php';
    if (!empty($user['preview'])) throw new GidError('Nicht während „Ansicht als Rolle“.');
    if ((int)($who['_gid'] ?? 0) <= 0 || (int)($user['id'] ?? 0) !== (int)$who['_gid']) throw new GidError('Bitte anmelden.');
    if (!isset(GP_FIELDS[$field])) throw new GidError('Unbekannte Einstellung.');
    [$ver, $values] = GP_FIELDS[$field];
    if (is_bool($value)) $value = $value ? '1' : '0';
    $value = is_int($value) ? (string)$value : $value;
    if (!is_string($value) || !in_array($value, $values, true)) throw new GidError('Ungültiger Wert.');
    $id = strtolower((string)$who['vrc_id']);
    $db = gp_db();
    gp_adopt((int)$who['_gid'], $id);
    $row = gp_rows($id)[$field] ?? null;
    $old = gp_effective($field, $row);
    if ($row ? ((string)$row['v'] === $value && (string)$row['ver'] === $ver) : $value === GP_FIELDS[$field][2])
        return ['privacy' => gp_get($id), 'msg' => 'Gespeichert.'];
    $own = !$db->inTransaction() && $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM gc_privacy WHERE vrc_id = ? AND k = ?')->execute([$id, $field]);
        $db->prepare('INSERT INTO gc_privacy (vrc_id, k, v, ver, at) VALUES (?, ?, ?, ?, ?)')->execute([$id, $field, $value, $ver, time()]);
        $db->prepare('INSERT INTO gc_privacy_log (vrc_id, k, v, ver, at) VALUES (?, ?, ?, ?, ?)')->execute([$id, $field, $value, $ver, time()]);
        if ($own) $db->commit();
    } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
    require_once __DIR__ . '/gchooks.php';
    gch_fire('privacy', $id, $field, $old, $value);   // z. B. Widerruf → betroffene Einträge löschen
    return ['privacy' => gp_get($id), 'msg' => 'Gespeichert.'];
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
/**
 * Zwei Kennungen derselben Person zusammenführen (GhostID → VRChat-ID): hat nur eine Seite einen Zweck je gesetzt, gilt dieser; haben beide,
 * gewinnt die strengere Einstellung. Ein Widerruf bleibt als eigene Zeile stehen und gewinnt damit immer.
 */
function gp_merge(string $from, string $to): void {
    $from = strtolower($from); $to = strtolower($to);
    if ($from === $to) return;
    $db = gp_db(); $src = gp_rows($from); $dst = gp_rows($to);
    $own = !$db->inTransaction() && $db->beginTransaction();
    try {
        foreach ($src as $k => $r) {
            if (!isset(GP_FIELDS[$k])) continue;
            $take = isset($dst[$k]) ? gp_rank($k, $r) < gp_rank($k, $dst[$k])
                : ($k !== 'log_days' || gp_rank($k, $r) <= gp_rank($k, null));   // nie gesetzt = 90 Tage: ein längerer Zeitraum wandert nicht mit
            if (!$take) continue;
            $db->prepare('DELETE FROM gc_privacy WHERE vrc_id = ? AND k = ?')->execute([$to, $k]);
            $db->prepare('UPDATE gc_privacy SET vrc_id = ? WHERE vrc_id = ? AND k = ?')->execute([$to, $from, $k]);
        }
        $db->prepare('DELETE FROM gc_privacy WHERE vrc_id = ?')->execute([$from]);
        $db->prepare('UPDATE gc_privacy_log SET vrc_id = ? WHERE vrc_id = ?')->execute([$to, $from]);
        if ($own) $db->commit();
    } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
}

/** Aufgabe „gccare“: Nachweise nach einem Jahr löschen (die geltende Einstellung samt Fassung und Zeitpunkt bleibt) */
function gp_care(): int {
    $st = gp_db()->prepare('DELETE FROM gc_privacy_log WHERE at < ?'); $st->execute([time() - GP_LOG_KEEP]);
    return $st->rowCount();
}

// ---------------------------------------------------------------- Datenexport (nur eigene Zeilen)

function gp_in(PDO $db, string $sql, array $ids): array {
    $st = $db->prepare(str_replace('(?)', '(' . implode(', ', array_fill(0, count($ids), '?')) . ')', $sql));
    $args = [];
    for ($i = substr_count($sql, '(?)'); $i > 0; $i--) $args = array_merge($args, array_values($ids));
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gp_export(array $ids): array {
    $db = gp_db();
    return ['settings' => gp_in($db, 'SELECT vrc_id, k, v, ver, at FROM gc_privacy WHERE vrc_id IN (?) ORDER BY vrc_id, k', $ids),
        'consent_log' => gp_in($db, 'SELECT vrc_id, k, v, ver, at FROM gc_privacy_log WHERE vrc_id IN (?) ORDER BY id', $ids)];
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
