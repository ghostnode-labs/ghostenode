<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * ⌚ Fluffogotchi auf der Uhr (Nexus Watch, Wear OS) – Geräte-Anmeldung per Code und Abgleich der Spielstände. Eigene Umsetzung.
 *
 * Anmeldung (Geräte-Code, angelehnt an das bekannte „Device Authorization“-Muster, RFC 8628 – nur als Idee gelesen):
 *   1. Uhr: POST furhub.php?api=watch_pair_start {name}  → {code (8 Zeichen ohne 0/O/1/I), poll_id (32 Byte, base64url), expires, ttl, now}
 *   2. Konto: Zentrale → 👤 Mein Konto → „⌚ Uhr verbinden“ (admin.php?tab=account#uhr): Code eingeben, Gerätename sehen, bestätigen (CSRF).
 *   3. Uhr: POST furhub.php?api=watch_pair_poll {poll_id} (höchstens alle 3 s) → {status: wait} … bis einmalig {status: ok, token}.
 *   Gespeichert werden nur SHA-256-Werte (Code, poll_id, Token). Das Token gilt nur für die Haustier-Endpunkte (scope „pet“),
 *   180 Tage, rollierend bei Benutzung; jede Anfrage prüft Konto (aktiv, nicht abgelaufen, kein Bann), Panik-Schalter und Wartungsmodus.
 *   Bewusst ein eigenes, kleines Token-System statt client_tokens (VRC Nexus): jene Tokens öffnen die ganze Client-Schnittstelle
 *   (client.php, Recht vrcx.access); ein Uhr-Token darf nie mehr als das Haustier – getrennte Tabelle = keine Verwechslung möglich.
 *   Muster übernommen: Hash statt Klartext wie client_tokens (nexus_client.php), Einmal-Code/Ratenfenster wie admindev.php.
 *
 * Abgleich „was neuer ist, gewinnt“ – je Haustier (Slot), gleiche Regel in PHP (hier), JS (assets/js/fluffo-merge.js) und Java (Uhr, PetSync.java):
 *   - Jeder Slot hat „upd“ (ms, letzte Änderung); fehlt es, gilt „savedAt“ des Spielstands.
 *   - wp_merge(A, B): B gewinnt einen Slot nur, wenn er echt neuer ist (Gleichstand → A). Server: A = gespeichert, B = eingehend.
 *   - Slots nur auf einer Seite werden übernommen; gelöschte Slots stehen als Grabstein in „del“ {id: ms} und bleiben weg,
 *     solange sie danach nicht mehr geändert wurden. „active“ kommt vom insgesamt neueren Stand (savedAt).
 *   - Konflikt (= eine Seite verliert Änderungen, die die andere nie gesehen hat) über „bas“ (upd des zuletzt abgeglichenen Stands):
 *     B gewinnt und B.bas < A.upd → A war ein eigener Stand → Sicherung von A; A gewinnt und B.bas < B.upd < A.upd → Sicherung von B.
 *     Der Server legt verlorene Stände in pet_backup ab (eine Kopie je Slot); die Webseite bietet dann „Älteren Stand wiederherstellen“.
 */
require_once __DIR__ . '/furhub.php';

const WP_CODE_ALPHA = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // 32 Zeichen, ohne 0/O/1/I
const WP_PAIR_TTL = 600;                 // Code gilt 10 Minuten
const WP_TOKEN_TTL = 180 * 86400;        // Token 180 Tage, rollierend
const WP_POLL_MIN = 3;                   // Sekunden zwischen zwei Abfragen
const WP_MAX_BYTES = 262144;             // 256 KB je Spielstand
const WP_MAX_DEVICES = 10;
const WP_MAX_SLOTS = 6;
const WP_RATE_START = [5, 600];          // Start: 5 je 10 Minuten und IP
const WP_RATE_CODE = [10, 3600];         // Code-Eingabe: 10 Fehlversuche je Stunde und Konto
const WP_RATE_TOKEN = [30, 600];         // falsche Tokens: 30 je 10 Minuten und IP
const WP_FUTURE_MS = 300000;
const WP_RATE_SAVE = [120, 600];         // Speichern (Uhr + Browser zusammen): 120 je 10 Minuten und Konto
const WP_MAX_BACKUPS = 12;               // höchstens 12 Sicherungen je Konto (älteste fliegen raus)
/** nie als Slot-Kennung (JS-Prototyp-Namen) */
const WP_BAD_IDS = ['__proto__', 'constructor', 'prototype'];             // Zeitstempel mehr als 5 Minuten in der Zukunft → auf „jetzt“ setzen
/** Zeitfelder eines Slots, die bei Uhrzeit-Versatz umgerechnet werden (gleich in JS/Java) */
const WP_SHIFT_KEYS = ['upd', 'bas', 'last', 'hatchAt', 'nextPoop', 'born', 'created', 'diedAt'];

function wp_now(): int { return (int)($GLOBALS['__wp_now'] ?? time()); }
function wp_now_ms(): int { return isset($GLOBALS['__wp_now']) ? (int)$GLOBALS['__wp_now'] * 1000 : (int)floor(microtime(true) * 1000); }
function wpet_b64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }

// ---------------------------------------------------------------- Abgleich (reine Funktionen)

function wp_num($v): bool { return (is_int($v) || is_float($v)) && is_finite((float)$v); }
/** Zeitpunkt der letzten Änderung eines Slots (upd, sonst savedAt des Spielstands) */
function wp_eff($slot, $t) { return is_array($slot) && wp_num($slot['upd'] ?? null) ? $slot['upd'] : $t; }

/**
 * Zwei Spielstände zusammenführen. B gewinnt einen Slot nur, wenn er echt neuer ist.
 * → ['state' => Spielstand, 'conflicts' => [['id' => Slot, 'side' => 'a'|'b', 'slot' => verlorener Stand], …]]
 */
function wp_merge(?array $a, ?array $b): array {
    $a = is_array($a) ? $a : []; $b = is_array($b) ? $b : [];
    $ta = wp_num($a['savedAt'] ?? null) ? $a['savedAt'] : 0;
    $tb = wp_num($b['savedAt'] ?? null) ? $b['savedAt'] : 0;
    $sa = is_array($a['slots'] ?? null) ? $a['slots'] : []; $sb = is_array($b['slots'] ?? null) ? $b['slots'] : [];
    // Grabsteine: je Slot der spätere Zeitpunkt
    $del = [];
    foreach ([$a['del'] ?? [], $b['del'] ?? []] as $d) if (is_array($d)) foreach ($d as $id => $ts) if (!in_array((string)$id, WP_BAD_IDS, true) && wp_num($ts) && (!isset($del[(string)$id]) || $ts > $del[(string)$id])) $del[(string)$id] = $ts;
    $out = $tb > $ta ? $b : $a;   // unbekannte Felder vom neueren Stand
    $slots = []; $from = []; $conf = [];
    $ids = array_keys($sa); foreach (array_keys($sb) as $id) if (!array_key_exists($id, $sa)) $ids[] = $id;
    foreach ($ids as $id) {
        $id = (string)$id;
        if (in_array($id, WP_BAD_IDS, true)) continue;   // nie übernehmen (JS-Prototyp)
        $x = is_array($sa[$id] ?? null) ? $sa[$id] : null; $y = is_array($sb[$id] ?? null) ? $sb[$id] : null;
        if ($x === null && $y === null) continue;
        $ux = $x !== null ? wp_eff($x, $ta) : -1; $uy = $y !== null ? wp_eff($y, $tb) : -1;
        if ($x !== null && $y !== null) {
            $bas = wp_num($y['bas'] ?? null) ? $y['bas'] : -1;
            if ($uy > $ux) { $win = $y; $side = 'b'; if ($bas < $ux) $conf[] = ['id' => $id, 'side' => 'a', 'slot' => $x]; }
            else { $win = $x; $side = 'a'; if ($uy < $ux && $uy > $bas) $conf[] = ['id' => $id, 'side' => 'b', 'slot' => $y]; }
            $u = $side === 'a' ? $ux : $uy;
        } elseif ($x !== null) { $win = $x; $side = 'a'; $u = $ux; }
        else { $win = $y; $side = 'b'; $u = $uy; }
        if (isset($del[$id]) && $del[$id] >= $u) continue;   // gelöscht und danach nicht mehr geändert
        $slots[$id] = $win; $from[$id] = [$side, $u];
    }
    // höchstens 6 Spielstände: die zuletzt geänderten bleiben, der Rest wird gesichert
    if (count($slots) > WP_MAX_SLOTS) {
        $order = array_keys($slots);
        usort($order, function ($p, $q) use ($from) { return $from[$q][1] <=> $from[$p][1] ?: strcmp((string)$p, (string)$q); });
        foreach (array_slice($order, WP_MAX_SLOTS) as $id) { $conf[] = ['id' => (string)$id, 'side' => $from[$id][0], 'slot' => $slots[$id]]; unset($slots[$id]); }
    }
    // Grabsteine begrenzen (die 30 neuesten)
    if (count($del) > 30) { arsort($del); $del = array_slice($del, 0, 30, true); }
    $act = $tb > $ta ? ($b['active'] ?? null) : ($a['active'] ?? null);
    $oth = $tb > $ta ? ($a['active'] ?? null) : ($b['active'] ?? null);
    if (!is_string($act) || !isset($slots[$act])) $act = is_string($oth) && isset($slots[$oth]) ? $oth : (array_key_first($slots) ?? null);
    $out['v'] = 3; $out['slots'] = $slots; $out['active'] = $act; $out['savedAt'] = max($ta, $tb); $out['del'] = $del;
    return ['state' => $out, 'conflicts' => $conf];
}

/** Zeitfelder um $delta ms verschieben (Uhrzeit-Versatz der Uhr) */
function wp_shift(array $w, $delta): array {
    if (!$delta) return $w;
    if (wp_num($w['savedAt'] ?? null) && $w['savedAt'] > 0) $w['savedAt'] += $delta;
    if (is_array($w['del'] ?? null)) foreach ($w['del'] as $k => $v) if (wp_num($v)) $w['del'][$k] = $v + $delta;
    if (is_array($w['slots'] ?? null)) foreach ($w['slots'] as $id => $p) {
        if (!is_array($p)) continue;
        foreach (WP_SHIFT_KEYS as $k) if (wp_num($p[$k] ?? null) && $p[$k] > 0) $p[$k] += $delta;
        $w['slots'][$id] = $p;
    }
    return $w;
}

// ---------------------------------------------------------------- Prüfen & Speichern (Server)

function wp_id_ok(string $id): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) && !in_array($id, WP_BAD_IDS, true); }

/** Spielstand streng prüfen; wirft InvalidArgumentException. data:-Bilder werden entfernt. */
function wp_validate($w): array {
    if (!is_array($w) || array_is_list($w) && $w !== []) throw new InvalidArgumentException('Ungültiger Spielstand.');
    if (!isset($w['slots']) || !is_array($w['slots']) || (array_is_list($w['slots']) && $w['slots'] !== [])) throw new InvalidArgumentException('Spielstand ohne Haustiere.');
    if (count($w['slots']) > WP_MAX_SLOTS) throw new InvalidArgumentException('Maximal ' . WP_MAX_SLOTS . ' Spielstände.');
    foreach ($w['slots'] as $id => $p) {
        if (!wp_id_ok((string)$id)) throw new InvalidArgumentException('Ungültige Spielstand-Kennung.');
        if (!is_array($p) || (array_is_list($p) && $p !== [])) throw new InvalidArgumentException('Ungültiges Haustier.');
        if (isset($p['name']) && (!is_string($p['name']) || mb_strlen($p['name']) > 40)) throw new InvalidArgumentException('Ungültiger Name.');
        foreach (['upd', 'bas'] as $k) if (isset($p[$k]) && !wp_num($p[$k])) throw new InvalidArgumentException('Ungültige Zeitangabe.');
        foreach ((array)($p['images'] ?? []) as $k => $u) if (!is_string($u) || strncmp($u, 'data:', 5) === 0) unset($p['images'][$k]);   // Bilder nie als data:
        $w['slots'][$id] = $p;
    }
    if (isset($w['active']) && $w['active'] !== null && !is_string($w['active'])) throw new InvalidArgumentException('Ungültiger aktiver Spielstand.');
    if (isset($w['savedAt']) && !wp_num($w['savedAt'])) throw new InvalidArgumentException('Ungültige Zeitangabe.');
    if (isset($w['del'])) {
        if (!is_array($w['del'])) throw new InvalidArgumentException('Ungültige Löschliste.');
        foreach ($w['del'] as $k => $v) if (!wp_id_ok((string)$k) || !wp_num($v)) throw new InvalidArgumentException('Ungültige Löschliste.');
    }
    return $w;
}

/** Zeitstempel aus der Zukunft (falsche Uhrzeit) auf „jetzt“ ziehen – sonst gewänne so ein Stand für immer */
function wp_clamp_future(array $w, int $nowMs): array {
    $lim = $nowMs + WP_FUTURE_MS;
    if (wp_num($w['savedAt'] ?? null) && $w['savedAt'] > $lim) $w['savedAt'] = $nowMs;
    foreach ($w['slots'] ?? [] as $id => $p) if (is_array($p)) foreach (['upd', 'bas'] as $k) if (wp_num($p[$k] ?? null) && $p[$k] > $lim) $w['slots'][$id][$k] = $nowMs;
    foreach ($w['del'] ?? [] as $k => $v) if (wp_num($v) && $v > $lim) $w['del'][$k] = $nowMs;
    return $w;
}

/** gespeicherten Stand als Version 3 lesen (ältere v1/v2-Stände: ein Slot „legacy“) */
function wp_stored(int $uid): ?array {
    $r = fh_pet_get($uid);
    if (!$r || !is_array($r['state'])) return null;
    $s = $r['state'];
    if (!isset($s['slots']) || !is_array($s['slots'])) $s = ['v' => 3, 'active' => 'legacy', 'slots' => ['legacy' => $s], 'savedAt' => (int)$r['updated'] * 1000];
    if (!wp_num($s['savedAt'] ?? null)) $s['savedAt'] = (int)$r['updated'] * 1000;
    return $s;
}

/** JSON für die Datenbank: bekannte leere Objekte bleiben Objekte (wie fh_pet_save) */
function wp_encode(array $w): string {
    foreach ($w['slots'] ?? [] as $id => $p) if (is_array($p)) {
        foreach (['images', 'inv', 'stat', 'randomLook', 'cfg', 'fx'] as $k) if (isset($p[$k]) && is_array($p[$k])) $p[$k] = (object)$p[$k];
        $w['slots'][$id] = $p;
    }
    $w['slots'] = (object)($w['slots'] ?? []);
    $w['del'] = (object)($w['del'] ?? []);
    return json_encode($w, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

/** verlorenen Slot-Stand sichern (eine Kopie je Slot) */
function wp_backup(int $uid, string $slot, array $p, string $why): void {
    fh_db()->prepare('INSERT INTO pet_backup (user_id, slot, state, saved, why) VALUES (?, ?, ?, ?, ?) ON CONFLICT(user_id, slot) DO UPDATE SET state = excluded.state, saved = excluded.saved, why = excluded.why')
           ->execute([$uid, mb_substr($slot, 0, 40), json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION), wp_now(), mb_substr($why, 0, 40)]);
    // Obergrenze je Konto: die ältesten Sicherungen gehen (der Speicher wächst nie unbegrenzt)
    $st = fh_db()->prepare('SELECT slot FROM pet_backup WHERE user_id = ? ORDER BY saved DESC, slot ASC');
    $st->execute([$uid]);
    foreach (array_slice($st->fetchAll(PDO::FETCH_COLUMN), WP_MAX_BACKUPS) as $old) fh_db()->prepare('DELETE FROM pet_backup WHERE user_id = ? AND slot = ?')->execute([$uid, (string)$old]);
}
function wp_backup_count(int $uid): int {
    $st = fh_db()->prepare('SELECT COUNT(*) FROM pet_backup WHERE user_id = ?'); $st->execute([$uid]);
    return (int)$st->fetchColumn();
}

/** Lesen + Zusammenführen + Schreiben je Konto unter Sperre (MySQL/MariaDB GET_LOCK, SQLite BEGIN IMMEDIATE) – kein verlorenes Update */
function wp_locked(int $uid, callable $fn) {
    $db = fh_db();
    if (db_is_mysql()) {
        $lock = 'gn_pet_' . substr(sha1(($db->globalPrefix ?? '') . '|' . $uid), 0, 16);
        $st = $db->rawQuery("SELECT GET_LOCK('" . $lock . "', 10)"); $ok = (int)$st->fetchColumn() === 1; $st->closeCursor();
        if (!$ok) throw new InvalidArgumentException('Spielstand wird gerade gespeichert – bitte gleich erneut.');
        try {
            $db->beginTransaction();
            try { $r = $fn(); $db->commit(); return $r; } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        } finally { try { $db->rawQuery("SELECT RELEASE_LOCK('" . $lock . "')")->closeCursor(); } catch (Throwable $e) { /* egal */ } }
    }
    $db->rawExec('BEGIN IMMEDIATE');   // Schreibsperre der Datei vor dem Lesen
    try { $r = $fn(); $db->rawExec('COMMIT'); return $r; }
    catch (Throwable $e) { try { $db->rawExec('ROLLBACK'); } catch (Throwable $x) { /* schon zu */ } throw $e; }
}
/** Speichern erlaubt? (Ratenlimit je Konto, Uhr + Browser zusammen) */
function wp_save_allowed(int $uid): bool { return wp_rate('save|' . $uid, WP_RATE_SAVE); }

/** Konto deaktiviert/gebannt: alle Uhr-Tokens und offenen Anmeldungen sofort weg */
function wp_revoke_user(int $uid): int {
    if (!fh_db_present()) return 0;
    fh_db()->prepare('DELETE FROM watch_pairs WHERE user_id = ?')->execute([$uid]);
    return wp_revoke($uid);
}
/** Konto gelöscht: Uhren, Haustier-Stand und Sicherungen des Kontos löschen */
function wp_delete_user(int $uid): void {
    if (!fh_db_present()) return;
    wp_revoke_user($uid);
    foreach (['DELETE FROM pets WHERE user_id = ?', 'DELETE FROM pet_backup WHERE user_id = ?'] as $q) fh_db()->prepare($q)->execute([$uid]);
}
function wp_backups(int $uid): array {
    $st = fh_db()->prepare('SELECT slot, state, saved, why FROM pet_backup WHERE user_id = ? ORDER BY saved DESC');
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $p = json_decode((string)$r['state'], true);
        if (!is_array($p)) continue;
        $out[] = ['slot' => (string)$r['slot'], 'saved' => (int)$r['saved'], 'why' => (string)$r['why'], 'name' => (string)($p['name'] ?? ''), 'level' => (int)($p['level'] ?? 1), 'upd' => wp_num($p['upd'] ?? null) ? $p['upd'] : 0, 'pet' => $p];
    }
    return $out;
}

/**
 * Eingehenden Stand mit dem gespeicherten zusammenführen, verlorene Stände sichern, speichern. → gespeicherter Stand
 * Nach dem Speichern tragen alle Slots upd (fehlte es: savedAt) und bas = upd („so ist der Server-Stand“).
 */
function wp_sync(int $uid, array $incoming, string $who): array {
    $nowMs = wp_now_ms();
    $incoming = wp_clamp_future(wp_validate($incoming), $nowMs);
    foreach ($incoming['slots'] as $id => $p) $incoming['slots'][$id] = json_decode(json_encode(fh_pet_clean_slot($p, $uid)), true);   // nur eigene Bilder
    $json = wp_locked($uid, function () use ($uid, $incoming, $who, $nowMs) {
        $stored = wp_stored($uid);
        $m = wp_merge($stored, $incoming);
        foreach ($m['conflicts'] as $c) wp_backup($uid, $c['id'], $c['slot'], $c['side'] === 'a' ? 'Server-Stand (' . $who . ')' : 'Stand von ' . $who);
        $w = $m['state'];
        foreach ($w['slots'] as $id => $p) { $u = wp_eff($p, $w['savedAt']); $w['slots'][$id]['upd'] = $u; $w['slots'][$id]['bas'] = $u; }
        if (!$w['savedAt']) $w['savedAt'] = $nowMs;
        $json = wp_encode($w);
        if (strlen($json) > WP_MAX_BYTES) throw new InvalidArgumentException('Zu viele Daten.');
        fh_db()->prepare('INSERT INTO pets (user_id, state, updated) VALUES (?, ?, ?) ON CONFLICT(user_id) DO UPDATE SET state = excluded.state, updated = excluded.updated')
               ->execute([$uid, $json, wp_now()]);
        return $json;
    });
    return json_decode($json, true);
}

/** gesicherten Slot zurückholen: wird als neuester Stand dieses Slots gespeichert (der aktuelle wird dabei selbst gesichert) */
function wp_restore(int $uid, string $slot): array {
    return wp_locked($uid, fn() => wp_restore_in($uid, $slot));
}
function wp_restore_in(int $uid, string $slot): array {
    $st = fh_db()->prepare('SELECT state FROM pet_backup WHERE user_id = ? AND slot = ?');
    $st->execute([$uid, $slot]);
    $p = json_decode((string)$st->fetchColumn(), true);
    if (!is_array($p)) throw new InvalidArgumentException('Keine Sicherung für diesen Spielstand.');
    $cur = wp_stored($uid) ?? ['v' => 3, 'slots' => [], 'savedAt' => 0];
    $nowMs = wp_now_ms();
    if (is_array($cur['slots'][$slot] ?? null)) wp_backup($uid, $slot, $cur['slots'][$slot], 'vor Wiederherstellen');
    else unset($cur['del'][$slot]);
    $p['upd'] = $nowMs; $p['bas'] = $nowMs;
    $cur['slots'][$slot] = $p; $cur['savedAt'] = $nowMs;
    if (count($cur['slots']) > WP_MAX_SLOTS) throw new InvalidArgumentException('Alle ' . WP_MAX_SLOTS . ' Plätze belegt – erst einen Spielstand löschen.');
    if (is_array($cur['del'] ?? null)) unset($cur['del'][$slot]);
    fh_db()->prepare('INSERT INTO pets (user_id, state, updated) VALUES (?, ?, ?) ON CONFLICT(user_id) DO UPDATE SET state = excluded.state, updated = excluded.updated')
           ->execute([$uid, wp_encode($cur), wp_now()]);
    fh_db()->prepare('DELETE FROM pet_backup WHERE user_id = ? AND slot = ? AND why <> ?')->execute([$uid, $slot, 'vor Wiederherstellen']);
    audit('Fluffogotchi: älteren Stand wiederhergestellt', $slot, 'info');
    return json_decode(wp_encode($cur), true);
}

// ---------------------------------------------------------------- Grenzen

/** zählt einen Aufruf; false = Grenze überschritten ($count = false: nur nachsehen) */
function wp_rate(string $key, array $lim, bool $count = true): bool {
    [$max, $win] = $lim;
    $now = wp_now(); $w = intdiv($now, $win) * $win;
    $k = substr(hash('sha256', 'wp|' . $key), 0, 40);
    $db = fh_db();
    $st = $db->prepare('SELECT win, n FROM watch_rate WHERE k = ?'); $st->execute([$k]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    $n = ($r && (int)$r['win'] === $w) ? (int)$r['n'] : 0;
    if (!$count) return $n < $max;
    $n++;
    if ($r) $db->prepare('UPDATE watch_rate SET win = ?, n = ? WHERE k = ?')->execute([$w, $n, $k]);
    else $db->prepare('INSERT INTO watch_rate (k, win, n) VALUES (?, ?, ?)')->execute([$k, $w, $n]);
    if (random_int(1, 100) === 1) $db->prepare('DELETE FROM watch_rate WHERE win < ?')->execute([$now - 86400]);
    return $n <= $max;
}

// ---------------------------------------------------------------- Anmeldung

function wp_code_new(): string { $c = ''; for ($i = 0; $i < 8; $i++) $c .= WP_CODE_ALPHA[random_int(0, 31)]; return $c; }
function wp_code_norm(string $c): string { return strtoupper((string)preg_replace('/[\s-]+/', '', $c)); }
function wp_code_show(string $c): string { return substr($c, 0, 4) . '-' . substr($c, 4); }
function wp_hash(string $kind, string $v): string { return hash('sha256', 'gn-watchpet|' . $kind . '|' . $v); }
/** grobe Herkunft für die Bestätigung: IPv4 /24, IPv6 /48 (nie die ganze Adresse zeigen) */
function wp_ip_coarse(string $ip): string {
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { $p = explode('.', $ip); return $p[0] . '.' . $p[1] . '.' . $p[2] . '.0/24'; }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) { $b = inet_pton($ip); $h = str_split(bin2hex(substr($b, 0, 6)), 4); return implode(':', array_map(fn($x) => ltrim($x, '0') ?: '0', $h)) . '::/48'; }
    return 'unbekannt';
}
function wp_clean_name(string $n): string { $n = trim((string)preg_replace('/[\x00-\x1f\x7f<>]+/u', ' ', $n)); return mb_substr($n !== '' ? $n : 'Uhr', 0, 40); }

/** Konto darf (noch) eine Uhr benutzen? '' = ja, sonst Grund */
function wp_ineligible(?array $u): string {
    if (!$u) return 'Konto gibt es nicht mehr';
    if (empty($u['active'])) return 'Konto deaktiviert';
    if (user_expired($u)) return 'Konto abgelaufen';
    if (!function_exists('ban_user_banned')) require_once __DIR__ . '/bans.php';
    if (ban_user_banned((int)$u['id'])) return 'Konto gesperrt';
    return '';
}
/** Panik-Schalter oder Wartung → Haustier-Endpunkte ruhen ('' = alles normal) */
function wp_site_paused(): string {
    if (setting('discord_nsfw_off', '') === '1') return 'Not-Aus der Webseite ist aktiv – bitte später erneut versuchen.';
    if (setting('maintenance', '0') === '1' && maintenance_window_active()) return 'Wartungsarbeiten – bitte später erneut versuchen.';
    return '';
}

/** Schritt 1 (Uhr): Code anfordern */
function wp_pair_start(string $name, string $ip): array {
    if (!wp_rate('start|' . $ip, WP_RATE_START)) throw new WpError(429, 'Zu viele Versuche – bitte in ein paar Minuten erneut.');
    $now = wp_now();
    $db = fh_db();
    $db->prepare('DELETE FROM watch_pairs WHERE expires < ?')->execute([$now]);
    for ($i = 0; $i < 5; $i++) {
        $code = wp_code_new();
        $st = $db->prepare('SELECT COUNT(*) FROM watch_pairs WHERE code_hash = ?'); $st->execute([wp_hash('code', $code)]);
        if (!(int)$st->fetchColumn()) break;
    }
    $poll = wpet_b64u(random_bytes(32));
    $db->prepare('INSERT INTO watch_pairs (poll_hash, code_hash, name, ip, created, expires, user_id, last_poll) VALUES (?, ?, ?, ?, ?, ?, 0, 0)')
       ->execute([wp_hash('poll', $poll), wp_hash('code', $code), wp_clean_name($name), mb_substr($ip, 0, 64), $now, $now + WP_PAIR_TTL]);
    return ['code' => $code, 'poll_id' => $poll, 'expires' => $now + WP_PAIR_TTL, 'ttl' => WP_PAIR_TTL, 'url' => 'admin.php?tab=account#uhr'];
}

/** offene Anfrage zu einem Code (Konto-Seite) – zählt Fehlversuche je Konto */
function wp_pair_lookup(int $uid, string $code): array {
    if (!wp_rate('code|' . $uid, WP_RATE_CODE, false)) throw new InvalidArgumentException('Zu viele falsche Codes – bitte in einer Stunde erneut.');
    $code = wp_code_norm($code);
    $st = fh_db()->prepare('SELECT * FROM watch_pairs WHERE code_hash = ? AND user_id = 0 AND expires >= ?');
    $st->execute([wp_hash('code', $code), wp_now()]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || strlen($code) !== 8) { wp_rate('code|' . $uid, WP_RATE_CODE); throw new InvalidArgumentException('Code unbekannt oder abgelaufen – auf der Uhr einen neuen anfordern.'); }
    return ['name' => (string)$r['name'], 'created' => (int)$r['created'], 'expires' => (int)$r['expires'], 'code' => $code, 'from' => wp_ip_coarse((string)$r['ip'])];
}

/** Schritt 2 (Konto): bestätigen – der Code gilt danach nicht mehr */
function wp_pair_confirm(array $user, string $code): array {
    if ($why = wp_ineligible(user_load((int)$user['id']))) throw new InvalidArgumentException('Nicht möglich: ' . $why . '.');
    $info = wp_pair_lookup((int)$user['id'], $code);
    if (count(wp_devices((int)$user['id'])) >= WP_MAX_DEVICES) throw new InvalidArgumentException('Maximal ' . WP_MAX_DEVICES . ' Uhren – bitte erst eine trennen.');
    $st = fh_db()->prepare('UPDATE watch_pairs SET user_id = ? WHERE code_hash = ? AND user_id = 0 AND expires >= ?');
    $st->execute([(int)$user['id'], wp_hash('code', $info['code']), wp_now()]);
    if ($st->rowCount() !== 1) throw new InvalidArgumentException('Code unbekannt oder abgelaufen – auf der Uhr einen neuen anfordern.');
    audit('Uhr verbunden (Fluffogotchi)', '„' . $info['name'] . '“', 'security');
    return $info;
}

/** Schritt 3 (Uhr): nachfragen; liefert das Token genau einmal */
function wp_pair_poll(string $poll): array {
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $poll)) throw new WpError(400, 'Ungültige Anfrage.');
    $db = fh_db(); $now = wp_now();
    $h = wp_hash('poll', $poll);
    $st = $db->prepare('SELECT * FROM watch_pairs WHERE poll_hash = ?'); $st->execute([$h]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r) throw new WpError(404, 'Anmeldung unbekannt oder schon abgeschlossen – bitte neu starten.');
    if ((int)$r['expires'] < $now) { $db->prepare('DELETE FROM watch_pairs WHERE poll_hash = ?')->execute([$h]); throw new WpError(410, 'Code abgelaufen – bitte neu starten.'); }
    if ((int)$r['last_poll'] > $now - WP_POLL_MIN) throw new WpError(429, 'Bitte langsamer nachfragen.');
    $db->prepare('UPDATE watch_pairs SET last_poll = ? WHERE poll_hash = ?')->execute([$now, $h]);
    if (!(int)$r['user_id']) return ['status' => 'wait', 'expires' => (int)$r['expires']];
    $u = user_load((int)$r['user_id']);
    if ($why = wp_ineligible($u)) { $db->prepare('DELETE FROM watch_pairs WHERE poll_hash = ?')->execute([$h]); throw new WpError(403, 'Konto nicht verfügbar (' . $why . ').'); }
    $token = 'gnp_' . wpet_b64u(random_bytes(32));
    $db->beginTransaction();
    $del = $db->prepare('DELETE FROM watch_pairs WHERE poll_hash = ?'); $del->execute([$h]);
    if ($del->rowCount() !== 1) { $db->rollBack(); throw new WpError(404, 'Anmeldung schon abgeschlossen.'); }   // zwei gleichzeitige Abfragen: nur eine bekommt das Token
    $db->prepare("INSERT INTO watch_devices (user_id, name, token_hash, scope, created, last_used, expires) VALUES (?, ?, ?, 'pet', ?, ?, ?)")
       ->execute([(int)$u['id'], (string)$r['name'], hash('sha256', $token), $now, $now, $now + WP_TOKEN_TTL]);
    $db->commit();
    return ['status' => 'ok', 'token' => $token, 'user' => user_label($u), 'expires' => $now + WP_TOKEN_TTL];
}

/** Token prüfen → ['device' => Zeile, 'user' => Konto]; wirft WpError (401 ungültig, 503 Pause, 403 Konto) */
function wp_auth(string $token, string $ip): array {
    if (!wp_rate('tok|' . $ip, WP_RATE_TOKEN, false)) throw new WpError(429, 'Zu viele Fehlversuche – bitte 10 Minuten warten.');
    $row = null;
    if (preg_match('/^gnp_[A-Za-z0-9_-]{43}$/', $token)) {
        $h = hash('sha256', $token);
        $st = fh_db()->prepare("SELECT * FROM watch_devices WHERE token_hash = ? AND scope = 'pet'");
        $st->execute([$h]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
        if ($row && !hash_equals((string)$row['token_hash'], $h)) $row = null;   // zeitkonstanter Vergleich über den Hash
    }
    if ($row && (int)$row['expires'] < wp_now()) { fh_db()->prepare('DELETE FROM watch_devices WHERE id = ?')->execute([(int)$row['id']]); $row = null; }
    if (!$row) { wp_rate('tok|' . $ip, WP_RATE_TOKEN); throw new WpError(401, 'Uhr nicht (mehr) verbunden – bitte neu verbinden.'); }
    if ($p = wp_site_paused()) throw new WpError(503, $p);
    $u = user_load((int)$row['user_id']);
    if ($why = wp_ineligible($u)) throw new WpError(403, 'Konto nicht verfügbar (' . $why . ').');
    if ((int)$row['last_used'] < wp_now() - 60)   // rollierend, aber nicht bei jeder Anfrage schreiben
        fh_db()->prepare('UPDATE watch_devices SET last_used = ?, expires = ? WHERE id = ?')->execute([wp_now(), wp_now() + WP_TOKEN_TTL, (int)$row['id']]);
    return ['device' => $row, 'user' => $u];
}

function wp_devices(int $uid): array {
    $st = fh_db()->prepare('SELECT id, name, created, last_used, expires FROM watch_devices WHERE user_id = ? AND expires >= ? ORDER BY id');
    $st->execute([$uid, wp_now()]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'created' => (int)$r['created'], 'last_used' => (int)$r['last_used'], 'expires' => (int)$r['expires']], $st->fetchAll(PDO::FETCH_ASSOC));
}
/** Uhr trennen (0 = alle) → Anzahl */
function wp_revoke(int $uid, int $id = 0): int {
    $st = $id ? fh_db()->prepare('DELETE FROM watch_devices WHERE user_id = ? AND id = ?') : fh_db()->prepare('DELETE FROM watch_devices WHERE user_id = ?');
    $st->execute($id ? [$uid, $id] : [$uid]);
    return $st->rowCount();
}

final class WpError extends RuntimeException {
    public int $http;
    public function __construct(int $http, string $msg) { parent::__construct($msg); $this->http = $http; }
}

// ---------------------------------------------------------------- Schnittstelle für die Uhr (furhub.php?api=watch_*)

const WP_API = ['watch_pair_start', 'watch_pair_poll', 'watch_pet', 'watch_pet_save', 'watch_unpair'];

/** Token aus „Authorization: Bearer …“ (Ausweich-Kopf X-Watch-Token, falls der Hoster Authorization filtert) */
function wp_bearer(): string {
    $a = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $t = preg_match('/^Bearer\s+(\S+)$/i', trim($a), $m) ? $m[1] : '';
    return $t !== '' ? $t : trim((string)($_SERVER['HTTP_X_WATCH_TOKEN'] ?? ''));
}
/** JSON-Körper der Anfrage (höchstens WP_MAX_BYTES + Rand) */
function wp_body(?string $raw = null): array {
    $raw = $raw ?? (string)file_get_contents('php://input', false, null, 0, WP_MAX_BYTES + 4096);
    if (strlen($raw) > WP_MAX_BYTES + 2048) throw new WpError(413, 'Zu viele Daten.');
    if (trim($raw) === '') return [];
    try { $j = json_decode($raw, true, 64, JSON_THROW_ON_ERROR); } catch (Throwable $e) { throw new WpError(400, 'Ungültiges JSON.'); }
    if (!is_array($j)) throw new WpError(400, 'Ungültiges JSON.');
    return $j;
}

/** eine Anfrage beantworten → [HTTP-Code, Antwort]; $req = [api, method, ip, token, body] (für Tests ohne echte Anfrage) */
function wp_handle(array $req): array {
    $now = wp_now_ms();
    try {
        $api = (string)$req['api']; $post = strtoupper((string)$req['method']) === 'POST';
        if (!in_array($api, WP_API, true)) throw new WpError(404, 'Unbekannte Aktion.');
        if ($api !== 'watch_pet' && !$post) throw new WpError(405, 'Nur per POST.');
        $in = $post ? wp_body($req['body'] ?? null) : [];
        switch ($api) {
            case 'watch_pair_start':
                if ($p = wp_site_paused()) throw new WpError(503, $p);
                return [200, ['ok' => true, 'now' => $now] + wp_pair_start((string)($in['name'] ?? ''), (string)$req['ip'])];
            case 'watch_pair_poll':
                if ($p = wp_site_paused()) throw new WpError(503, $p);   // während Not-Aus/Wartung keine neuen Tokens
                return [200, ['ok' => true, 'now' => $now] + wp_pair_poll((string)($in['poll_id'] ?? ''))];
            case 'watch_unpair': {
                $a = wp_auth_soft((string)$req['token'], (string)$req['ip']);
                if ($a) { fh_db()->prepare('DELETE FROM watch_devices WHERE id = ?')->execute([(int)$a['id']]); }
                return [200, ['ok' => true, 'now' => $now]];
            }
            case 'watch_pet': {
                $a = wp_auth((string)$req['token'], (string)$req['ip']);
                $s = wp_stored((int)$a['user']['id']);
                return [200, ['ok' => true, 'state' => $s ? json_decode(wp_encode($s)) : null, 'savedAt' => $s['savedAt'] ?? 0, 'now' => $now]];
            }
            case 'watch_pet_save': {
                $a = wp_auth((string)$req['token'], (string)$req['ip']);
                if (!isset($in['state']) || !is_array($in['state'])) throw new WpError(400, 'Spielstand fehlt.');
                if (!wp_save_allowed((int)$a['user']['id'])) throw new WpError(429, 'Zu oft gespeichert – gleich noch einmal.');
                try { $s = wp_sync((int)$a['user']['id'], $in['state'], 'Uhr „' . $a['device']['name'] . '“'); }
                catch (InvalidArgumentException $e) { throw new WpError(400, $e->getMessage()); }
                return [200, ['ok' => true, 'state' => json_decode(wp_encode($s)), 'savedAt' => $s['savedAt'] ?? 0, 'now' => wp_now_ms()]];
            }
        }
        throw new WpError(404, 'Unbekannte Aktion.');
    } catch (WpError $e) {
        return [$e->http, ['error' => $e->getMessage(), 'now' => $now]];
    }
}
/** Trennen auf der Uhr: auch bei Panik/Wartung möglich, nur gültige Tokens (keine Konto-Prüfung nötig – es wird nur gelöscht) */
function wp_auth_soft(string $token, string $ip): ?array {
    if (!preg_match('/^gnp_[A-Za-z0-9_-]{43}$/', $token)) { wp_rate('tok|' . $ip, WP_RATE_TOKEN); throw new WpError(401, 'Uhr nicht verbunden.'); }
    $st = fh_db()->prepare('SELECT * FROM watch_devices WHERE token_hash = ?'); $st->execute([hash('sha256', $token)]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
    return $r;
}

/** Einstieg aus furhub.php – beantwortet und beendet */
function wp_api_main(string $api): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    try {
        [$code, $out] = wp_handle(['api' => $api, 'method' => (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), 'ip' => client_ip(), 'token' => wp_bearer()]);
    } catch (Throwable $e) { $code = 500; $out = ['error' => 'Da ist etwas schiefgelaufen.']; }
    http_response_code($code);
    if ($code === 503) header('Retry-After: 300');
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}
