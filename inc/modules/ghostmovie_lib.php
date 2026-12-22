<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – Konto-Teil (Etappe P1d): Watchlist, Fortschritt je Episode, Einstellungen, private Kalender-Feeds (ICS), Export/Löschung.
 * Die GhostID ist das Webseiten-Konto. Alles hier gehört genau einem Konto (uid kommt IMMER aus der Sitzung, nie aus der Anfrage).
 *  - Tabellen (Modul „movie“, Migration v4, nur CREATE TABLE IF NOT EXISTS): watchlist, progress, user_prefs, feed_tokens.
 *    Keine lokalen Staffel-/Episoden-Tabellen: die Episodenliste kommt aus dem Zwischenspeicher (tv.detail / tv.season).
 *  - Keine Nutzerdaten an TMDB: Abrufe enthalten nur Titel-Nummern und Sprache, nie Konto, Liste oder IP.
 *  - Feed-Tokens: 48 Hex-Zeichen, nur der SHA-256-Hash liegt in der Datenbank, das Token wird einmal angezeigt; Widerruf wirkt sofort.
 *  - 18+ ist fest gesperrt (MV_ADULT_ENABLED = false): kein Feld, kein Schalter. Plan: docs/ghostmovie-plan.md §2.8.
 * Studiert (nur Ideen, nichts kopiert): RFC 5545 (iCalendar); die ICS-Hilfen ics_escape/ics_fold stammen aus unserem Kalender (inc/modules/calendar_ics.php).
 */
require_once __DIR__ . '/ghostmovie.php';
require_once __DIR__ . '/ghostmovie_tmdb.php';
require_once __DIR__ . '/ghostmovie_cal.php';   // Release-Typen (MV_CAL_RTYPES) für den privaten Feed
require_once __DIR__ . '/gnmedia.php';        // gm_rate, gm_guard_post, gm_flash, gm_require_user
require_once __DIR__ . '/calendar_ics.php';   // ics_escape, ics_fold

const MV_LIB_STATUS = ['planned' => 'Geplant', 'watching' => 'Schaue ich', 'done' => 'Gesehen', 'paused' => 'Pausiert', 'dropped' => 'Abgebrochen'];
const MV_LIB_MAX_WATCH = 5000;
const MV_LIB_MAX_PROGRESS = 20000;
const MV_LIB_MAX_TOKENS = 5;
const MV_LIB_PAGE = 24;
const MV_LIB_LANGS = ['de-DE' => 'Deutsch', 'en-US' => 'English', 'fr-FR' => 'Français', 'ja-JP' => '日本語'];
const MV_LIB_REGIONS = ['DE' => 'Deutschland', 'AT' => 'Österreich', 'CH' => 'Schweiz', 'US' => 'USA', 'GB' => 'Großbritannien', 'FR' => 'Frankreich', 'JP' => 'Japan', 'NL' => 'Niederlande', 'IT' => 'Italien', 'ES' => 'Spanien'];
const MV_URL_TYPE = ['film' => 'movie', 'serie' => 'tv'];

// ---------------------------------------------------------------- Datenbank (Migration v4)

/** Version 4 (P1d): Konto-Tabellen. Eigenständig (nur CREATE … IF NOT EXISTS), läuft unabhängig von v2/v3. */
function mv_migrate_v4(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS watchlist (
            uid INTEGER NOT NULL, mtype TEXT NOT NULL, tmdb_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'planned', favorite INTEGER NOT NULL DEFAULT 0, rating INTEGER NOT NULL DEFAULT 0,
            added INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (uid, mtype, tmdb_id)
        );
        CREATE INDEX IF NOT EXISTS idx_mv_wl_status ON watchlist (uid, status);
        CREATE INDEX IF NOT EXISTS idx_mv_wl_title ON watchlist (mtype, tmdb_id);
        CREATE TABLE IF NOT EXISTS progress (
            uid INTEGER NOT NULL, tmdb_id INTEGER NOT NULL, season INTEGER NOT NULL, episode INTEGER NOT NULL, seen INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (uid, tmdb_id, season, episode)
        );
        CREATE TABLE IF NOT EXISTS user_prefs (
            uid INTEGER NOT NULL PRIMARY KEY, lang TEXT NOT NULL DEFAULT 'de-DE', region TEXT NOT NULL DEFAULT 'DE', providers TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS feed_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT, uid INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT 'ics',
            hash TEXT NOT NULL UNIQUE, label TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, last_used INTEGER NOT NULL DEFAULT 0, revoked INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_mv_feed_uid ON feed_tokens (uid);
    ");
    $db->exec('PRAGMA user_version = 4');
}

// ---------------------------------------------------------------- Eingaben prüfen

function mv_lib_mtype($v): string {
    $v = is_string($v) ? $v : '';
    if (isset(MV_URL_TYPE[$v])) return MV_URL_TYPE[$v];   // film|serie (so steht es in der Adresse)
    if (in_array($v, MV_MEDIA_TYPES, true)) return $v;
    throw new InvalidArgumentException('Unbekannte Art (Film oder Serie).');
}
function mv_lib_id($v): int {
    if (!is_string($v) && !is_int($v)) throw new InvalidArgumentException('Ungültige Titel-Nummer.');
    $s = (string)$v;
    if (!preg_match('/^[1-9][0-9]{0,9}$/', $s) || (int)$s > 2147483647) throw new InvalidArgumentException('Ungültige Titel-Nummer.');
    return (int)$s;
}
function mv_lib_url_type(string $mtype): string { return $mtype === 'tv' ? 'serie' : 'film'; }
function mv_lib_title_url(string $mtype, int $id): string { require_once __DIR__ . '/ghostmovie_cat.php'; return mv_detail_url($mtype, $id); }   // P1b-Detailroute

/** Schreibende Aktionen: angemeldet, Konto aktiv, nicht in „Ansicht als Rolle“, GhostMovie an. Gibt die Konto-Nummer aus der SITZUNG zurück. */
function mv_lib_uid(?array $u): int {
    $u = gm_require_user($u);
    if (empty($u['active']) || user_expired($u)) throw new InvalidArgumentException('Dieses Konto ist gesperrt.');
    if (!mv_enabled()) throw new InvalidArgumentException('GhostMovie ist gerade ausgeschaltet.');
    return (int)$u['id'];
}

// ---------------------------------------------------------------- Watchlist

function mv_wl_count(int $uid): int {
    $st = mv_db()->prepare('SELECT COUNT(*) FROM watchlist WHERE uid = ?'); $st->execute([$uid]);
    return (int)$st->fetchColumn();
}
function mv_wl_get(int $uid, string $mtype, int $id): ?array {
    $st = mv_db()->prepare('SELECT * FROM watchlist WHERE uid = ? AND mtype = ? AND tmdb_id = ?'); $st->execute([$uid, $mtype, $id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}
/**
 * Eintrag anlegen oder ändern. $f: status (optional), favorite (0/1, optional), rating (0 = keine, 1–10, optional). Fehlende Felder bleiben unverändert.
 * Nur das eigene Konto ($uid aus der Sitzung); Obergrenze MV_LIB_MAX_WATCH.
 */
function mv_wl_set(int $uid, string $mtype, int $id, array $f, ?int $now = null): void {
    if ($uid <= 0) throw new InvalidArgumentException('Bitte zuerst anmelden.');
    mv_mtype($mtype); mv_id($id);
    $now = $now ?? time();
    if (isset($f['status']) && !isset(MV_LIB_STATUS[(string)$f['status']])) throw new InvalidArgumentException('Unbekannter Status.');
    if (isset($f['rating']) && !(is_int($f['rating']) && $f['rating'] >= 0 && $f['rating'] <= 10)) throw new InvalidArgumentException('Bewertung: 1 bis 10.');
    $cur = mv_wl_get($uid, $mtype, $id);
    $db = mv_db();
    if (!$cur) {
        if (mv_wl_count($uid) >= MV_LIB_MAX_WATCH) throw new InvalidArgumentException('Deine Liste ist voll (höchstens ' . MV_LIB_MAX_WATCH . ' Einträge).');
        $db->prepare('INSERT INTO watchlist (uid, mtype, tmdb_id, status, favorite, rating, added, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$uid, $mtype, $id, (string)($f['status'] ?? 'planned'), !empty($f['favorite']) ? 1 : 0, (int)($f['rating'] ?? 0), $now, $now]);
        return;
    }
    $db->prepare('UPDATE watchlist SET status = ?, favorite = ?, rating = ?, updated = ? WHERE uid = ? AND mtype = ? AND tmdb_id = ?')
       ->execute([(string)($f['status'] ?? $cur['status']), array_key_exists('favorite', $f) ? (!empty($f['favorite']) ? 1 : 0) : (int)$cur['favorite'],
                  (int)($f['rating'] ?? $cur['rating']), $now, $uid, $mtype, $id]);
}
/** Eintrag samt Fortschritt entfernen (nur eigene Zeilen) */
function mv_wl_remove(int $uid, string $mtype, int $id): void {
    if ($uid <= 0) return;
    $db = mv_db();
    $db->prepare('DELETE FROM watchlist WHERE uid = ? AND mtype = ? AND tmdb_id = ?')->execute([$uid, $mtype, $id]);
    if ($mtype === 'tv') $db->prepare('DELETE FROM progress WHERE uid = ? AND tmdb_id = ?')->execute([$uid, $id]);
}
/** Liste (nur eigene): $status '' = alle, 'fav' = Favoriten; Seite ab 1 → [Zeilen, Gesamtzahl] */
function mv_wl_list(int $uid, string $status = '', int $page = 1): array {
    $where = 'uid = ?'; $args = [$uid];
    if ($status === 'fav') $where .= ' AND favorite = 1';
    elseif (isset(MV_LIB_STATUS[$status])) { $where .= ' AND status = ?'; $args[] = $status; }
    $db = mv_db();
    $st = $db->prepare('SELECT COUNT(*) FROM watchlist WHERE ' . $where); $st->execute($args); $total = (int)$st->fetchColumn();
    $off = max(0, ($page - 1)) * MV_LIB_PAGE;
    $st = $db->prepare('SELECT * FROM watchlist WHERE ' . $where . ' ORDER BY updated DESC, tmdb_id DESC LIMIT ' . MV_LIB_PAGE . ' OFFSET ' . (int)$off);
    $st->execute($args);
    return [$st->fetchAll(PDO::FETCH_ASSOC), $total];
}
/** Zähler je Status für die Reiter */
function mv_wl_counts(int $uid): array {
    $out = ['' => 0, 'fav' => 0] + array_fill_keys(array_keys(MV_LIB_STATUS), 0);
    $st = mv_db()->prepare('SELECT status, COUNT(*) AS n, SUM(favorite) AS f FROM watchlist WHERE uid = ? GROUP BY status'); $st->execute([$uid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { if (isset($out[$r['status']])) $out[$r['status']] = (int)$r['n']; $out[''] += (int)$r['n']; $out['fav'] += (int)$r['f']; }
    return $out;
}

// ---------------------------------------------------------------- Fortschritt

function mv_prog_count(int $uid): int {
    $st = mv_db()->prepare('SELECT COUNT(*) FROM progress WHERE uid = ?'); $st->execute([$uid]);
    return (int)$st->fetchColumn();
}
/** Gesehene Folgen einer Serie → ['s:e' => true] */
function mv_prog_get(int $uid, int $id): array {
    $st = mv_db()->prepare('SELECT season, episode FROM progress WHERE uid = ? AND tmdb_id = ? AND seen = 1'); $st->execute([$uid, $id]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['season'] . ':' . (int)$r['episode']] = true;
    return $o;
}
/** Eine Folge als gesehen/nicht gesehen. Legt bei Bedarf den Watchlist-Eintrag („Schaue ich“) an. */
function mv_prog_set(int $uid, int $id, int $season, int $episode, bool $seen, ?int $now = null): void {
    mv_prog_many($uid, $id, $seen ? [[$season, $episode]] : [], $seen ? [] : [[$season, $episode]], $now);
}
/** Mehrere Folgen auf einmal setzen/löschen (Obergrenze je Konto) */
function mv_prog_many(int $uid, int $id, array $add, array $del = [], ?int $now = null): void {
    if ($uid <= 0) throw new InvalidArgumentException('Bitte zuerst anmelden.');
    mv_id($id);
    $ok = static fn($x) => is_array($x) && count($x) === 2 && is_int($x[0]) && is_int($x[1]) && $x[0] >= 0 && $x[0] <= 500 && $x[1] >= 1 && $x[1] <= 5000;
    foreach (array_merge($add, $del) as $x) if (!$ok($x)) throw new InvalidArgumentException('Ungültige Staffel oder Folge.');
    $db = mv_db();
    $have = mv_prog_get($uid, $id);
    $new = 0;
    foreach ($add as [$s, $e]) if (empty($have[$s . ':' . $e])) $new++;
    if ($new > 0 && mv_prog_count($uid) + $new > MV_LIB_MAX_PROGRESS) throw new InvalidArgumentException('Zu viele gespeicherte Folgen (höchstens ' . MV_LIB_MAX_PROGRESS . ').');
    if ($add && !mv_wl_get($uid, 'tv', $id)) mv_wl_set($uid, 'tv', $id, ['status' => 'watching'], $now);
    foreach ($add as [$s, $e]) {
        if (!empty($have[$s . ':' . $e])) continue;
        $db->prepare('DELETE FROM progress WHERE uid = ? AND tmdb_id = ? AND season = ? AND episode = ?')->execute([$uid, $id, $s, $e]);
        $db->prepare('INSERT INTO progress (uid, tmdb_id, season, episode, seen) VALUES (?, ?, ?, ?, 1)')->execute([$uid, $id, $s, $e]);
    }
    foreach ($del as [$s, $e]) $db->prepare('DELETE FROM progress WHERE uid = ? AND tmdb_id = ? AND season = ? AND episode = ?')->execute([$uid, $id, $s, $e]);
}
/** „Bis hierher gesehen“: alle Folgen vor und mit (Staffel, Folge) laut Staffelliste [Staffel => Folgenzahl] */
function mv_prog_upto(int $uid, int $id, int $season, int $episode, array $seasons): int {
    $add = [];
    foreach ($seasons as $sn => $count) {
        $sn = (int)$sn; $count = (int)$count;
        if ($sn < 1 || $sn > $season) continue;   // Specials (Staffel 0) zählen nicht mit
        $last = $sn === $season ? min($episode, $count) : $count;
        for ($e = 1; $e <= $last; $e++) $add[] = [$sn, $e];
    }
    if (!$add) throw new InvalidArgumentException('Diese Folge gibt es in der Staffelliste nicht.');
    mv_prog_many($uid, $id, $add);
    return count($add);
}

// ---------------------------------------------------------------- Einstellungen

function mv_prefs(int $uid): array {
    $st = mv_db()->prepare('SELECT lang, region, providers FROM user_prefs WHERE uid = ?'); $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['lang' => 'de-DE', 'region' => 'DE', 'providers' => ''];
    return ['lang' => isset(MV_LIB_LANGS[$r['lang']]) ? $r['lang'] : 'de-DE', 'region' => preg_match('/^[A-Z]{2}$/', (string)$r['region']) ? $r['region'] : 'DE',
            'providers' => array_values(array_filter(array_map('intval', explode(',', (string)$r['providers'])), fn($x) => $x > 0))];
}
function mv_prefs_save(int $uid, string $lang, string $region, array $providers, ?int $now = null): void {
    if ($uid <= 0) throw new InvalidArgumentException('Bitte zuerst anmelden.');
    if (!isset(MV_LIB_LANGS[$lang])) throw new InvalidArgumentException('Unbekannte Sprache.');
    if (!preg_match('/^[A-Z]{2}$/', $region)) throw new InvalidArgumentException('Unbekannte Region.');
    $p = [];
    foreach ($providers as $x) { if (!is_int($x) || $x < 1 || $x > 999999) throw new InvalidArgumentException('Ungültiger Anbieter.'); $p[$x] = $x; }
    if (count($p) > 30) throw new InvalidArgumentException('Höchstens 30 Anbieter.');
    $db = mv_db();
    $db->prepare('DELETE FROM user_prefs WHERE uid = ?')->execute([$uid]);
    $db->prepare('INSERT INTO user_prefs (uid, lang, region, providers, updated) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $lang, $region, implode(',', $p), $now ?? time()]);
}
/** Anbieter-Zahlen aus einem Textfeld („8, 337“) → Liste ganzer Zahlen */
function mv_lib_parse_ids(string $s): array {
    $o = [];
    foreach (preg_split('/[\s,;]+/', trim($s), -1, PREG_SPLIT_NO_EMPTY) as $x) { if (!preg_match('/^[0-9]{1,6}$/', $x) || (int)$x < 1) throw new InvalidArgumentException('Anbieter: nur Zahlen, durch Komma getrennt.'); $o[] = (int)$x; }
    return $o;
}

// ---------------------------------------------------------------- private Feeds (Tokens)

function mv_feed_hash(string $token): string { return hash('sha256', $token); }
/** Neues Token → [id, token]. Das Token steht nur in dieser Rückgabe; in der Datenbank liegt nur der Hash. */
function mv_feed_create(int $uid, string $label = '', ?int $now = null): array {
    if ($uid <= 0) throw new InvalidArgumentException('Bitte zuerst anmelden.');
    $db = mv_db();
    $st = $db->prepare('SELECT COUNT(*) FROM feed_tokens WHERE uid = ? AND revoked = 0'); $st->execute([$uid]);
    if ((int)$st->fetchColumn() >= MV_LIB_MAX_TOKENS) throw new InvalidArgumentException('Du hast schon ' . MV_LIB_MAX_TOKENS . ' aktive Feed-Adressen – widerrufe zuerst eine.');
    $label = trim((string)preg_replace('/[\x00-\x1f\x7f]/u', ' ', $label));
    $label = mb_substr($label, 0, 40);
    $token = bin2hex(random_bytes(24));
    $db->prepare('INSERT INTO feed_tokens (uid, kind, hash, label, created, last_used, revoked) VALUES (?, ?, ?, ?, ?, 0, 0)')->execute([$uid, 'ics', mv_feed_hash($token), $label, $now ?? time()]);
    return [(int)$db->lastInsertId(), $token];
}
function mv_feed_list(int $uid): array {
    $st = mv_db()->prepare('SELECT id, kind, label, created, last_used, revoked FROM feed_tokens WHERE uid = ? ORDER BY id DESC'); $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Widerruf (nur eigene Tokens): wirkt sofort – der nächste Abruf bekommt 404 */
function mv_feed_revoke(int $uid, int $id): bool {
    $st = mv_db()->prepare('UPDATE feed_tokens SET revoked = 1 WHERE id = ? AND uid = ? AND revoked = 0'); $st->execute([$id, $uid]);
    return $st->rowCount() > 0;
}
/** Token → Konto-Nummer oder 0 (unbekannt, widerrufen, falsches Format, gesperrtes/abgelaufenes Konto). Vergleich über hash_equals. */
function mv_feed_resolve(string $token, ?int $now = null): int {
    if (!preg_match('/^[0-9a-f]{48}$/', $token)) return 0;
    $h = mv_feed_hash($token);
    $st = mv_db()->prepare("SELECT id, uid, hash, last_used FROM feed_tokens WHERE hash = ? AND revoked = 0 AND kind = 'ics'"); $st->execute([$h]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || !hash_equals((string)$r['hash'], $h)) return 0;
    $u = user_load((int)$r['uid']);
    if (!$u || empty($u['active']) || user_expired($u)) return 0;
    $now = $now ?? time();
    if ($now - (int)$r['last_used'] > 300) mv_db()->prepare('UPDATE feed_tokens SET last_used = ? WHERE id = ?')->execute([$now, (int)$r['id']]);
    return (int)$r['uid'];
}

// ---------------------------------------------------------------- Titel-Anzeige (aus dem Zwischenspeicher, ohne Nutzerdaten an TMDB)

/**
 * Name und Jahr eines Titels. Zuerst nur aus dem Zwischenspeicher; $net = höchstens so viele Abrufe bei TMDB für Treffer ohne Eintrag
 * (der Abruf enthält nur Nummer und Sprache). Rückgabe: ['title','year','known'] – unbekannt → „Titel #N“ (bei TMDB nicht mehr vorhanden oder noch nicht geladen).
 */
function mv_lib_meta(string $mtype, int $id, string $lang = 'de-DE', int &$net = 0): array {
    $none = ['title' => 'Titel #' . $id, 'year' => '', 'known' => false, 'seasons' => []];
    try {
        require_once __DIR__ . '/ghostmovie_cat.php';
        if ($lang === MV_LANG) {
            // Standardsprache: derselbe Zwischenspeicher-Eintrag wie die Detailseite (P1b) – kein zweiter Abruf, Nutzer sehen dieselben Daten
            $k = mv_cache_key($mtype . '.detail', ['id' => $id], ['language' => MV_LANG, 'append_to_response' => MV_DETAIL_APPEND[$mtype], 'include_image_language' => 'de,en,null']);
            $row = mv_cache_row($k, time());
            $d = $row ? mv_cache_decode((string)$row['body']) : null;
            if (!is_array($d) && $net > 0) { $net--; $r = mv_detail($mtype, $id); $d = $r['ok'] ? (array)$r['data'] : null; }
            if (!is_array($d) || (string)($d['title'] ?? '') === '') return $none;
            $seasons = [];
            foreach ((array)($d['seasons'] ?? []) as $s) if (is_array($s) && (int)($s['n'] ?? 0) >= 1) $seasons[(int)$s['n']] = (int)($s['episodes'] ?? 0);
            return ['title' => mb_substr((string)$d['title'], 0, 200), 'year' => (int)($d['year'] ?? 0) > 0 ? (string)(int)$d['year'] : '', 'known' => true, 'seasons' => $seasons];
        }
        $route = $mtype === 'tv' ? 'tv.detail' : 'movie.detail';
        $k = mv_cache_key($route, ['id' => $id], ['language' => $lang]);
        $row = mv_cache_row($k, time());   // jeder Treffer innerhalb der harten Grenze (150 Tage) reicht für die Anzeige
        $d = $row ? mv_cache_decode((string)$row['body']) : null;
        if ($d === null && $net > 0) { $net--; $r = mv_tmdb_get($route, ['id' => $id], ['language' => $lang]); if ($r['ok']) $d = $r['data']; }
        if (!is_array($d)) return $none;
        $title = (string)($d['title'] ?? $d['name'] ?? '');
        if ($title === '') return $none;
        $date = (string)($d['release_date'] ?? $d['first_air_date'] ?? '');
        $seasons = [];
        foreach ((array)($d['seasons'] ?? []) as $s) if (is_array($s) && isset($s['season_number'], $s['episode_count']) && (int)$s['season_number'] >= 1) $seasons[(int)$s['season_number']] = (int)$s['episode_count'];
        return ['title' => mb_substr($title, 0, 200), 'year' => preg_match('/^(\d{4})/', $date, $m) ? $m[1] : '', 'known' => true, 'seasons' => $seasons];
    } catch (Throwable $e) { return $none; }
}
/** Folgen einer Staffel [[Nummer, Name], …] (aus dem Zwischenspeicher; höchstens ein Abruf) */
function mv_lib_episodes(int $id, int $season, string $lang = 'de-DE'): array {
    try {
        $r = mv_tmdb_get('tv.season', ['id' => $id, 'season' => $season], ['language' => $lang]);
        if (!$r['ok']) return [];
        $o = [];
        foreach ((array)($r['data']['episodes'] ?? []) as $e) if (is_array($e) && isset($e['episode_number']) && (int)$e['episode_number'] >= 1) $o[] = [(int)$e['episode_number'], mb_substr((string)($e['name'] ?? ''), 0, 160)];
        return array_slice($o, 0, 500);
    } catch (Throwable $e) { return []; }
}

// ---------------------------------------------------------------- ICS-Feed


/** Kalendertext der Release-Termine der eigenen Watchlist (ohne „gesehen/abgebrochen“). Release-Tabelle kommt aus P1c; fehlt sie, ist der Kalender leer. */
function mv_feed_ics(int $uid, ?int $now = null): string {
    $now = $now ?? time();
    $L = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//GhostNode//GhostMovie//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
          'X-WR-CALNAME:GhostMovie – meine Releases', 'REFRESH-INTERVAL;VALUE=DURATION:PT12H', 'X-PUBLISHED-TTL:PT12H'];
    $rows = [];
    try {
        $st = mv_db()->prepare("SELECT r.mtype, r.tmdb_id, r.season, r.episode, r.rtype, r.rregion, r.regions, r.rdate, r.title FROM release_events r JOIN watchlist w ON w.mtype = r.mtype AND w.tmdb_id = r.tmdb_id
            WHERE w.uid = ? AND w.status NOT IN ('done', 'dropped') AND r.rdate >= ? AND r.rdate <= ? AND r.status <> 'unknown' ORDER BY r.rdate, r.tmdb_id LIMIT 500");
        $st->execute([$uid, gmdate('Y-m-d', $now - 7 * 86400), gmdate('Y-m-d', $now + 400 * 86400)]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { $rows = []; }   // Tabelle fehlt (noch nicht migriert) → leerer Kalender
    $lang = mv_prefs($uid)['lang'];
    $net = 0; $names = [];
    foreach ($rows as $r) {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string)$r['rdate'], $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) continue;
        $key = $r['mtype'] . ':' . $r['tmdb_id'];
        $names[$key] = $names[$key] ?? mv_lib_meta((string)$r['mtype'], (int)$r['tmdb_id'], $lang, $net);
        $ep = (int)$r['episode'] > 0 ? ' S' . (int)$r['season'] . 'E' . (int)$r['episode'] : '';
        $rt = (int)$r['rtype']; $reg = (string)$r['rregion'];
        $name = $names[$key]['known'] ? $names[$key]['title'] : ((string)$r['title'] !== '' ? (string)$r['title'] : $names[$key]['title']);
        $sum = $name . $ep . ' – ' . (MV_CAL_RTYPES[$rt] ?? 'Release') . ($reg !== '' ? ' (' . $reg . ')' : '');
        $d0 = $m[1] . $m[2] . $m[3];
        $d1 = (new DateTimeImmutable($r['rdate']))->modify('+1 day')->format('Ymd');
        $uidp = 'mv-' . $r['mtype'] . '-' . (int)$r['tmdb_id'] . '-' . (int)$r['season'] . '-' . (int)$r['episode'] . '-' . $rt . '-' . ($reg !== '' ? preg_replace('/[^A-Z]/', '', $reg) : 'xx');
        array_push($L, 'BEGIN:VEVENT', 'UID:' . $uidp . '@ghostnode-labs.dev', 'DTSTAMP:' . gmdate('Ymd\THis\Z', $now), 'DTSTART;VALUE=DATE:' . $d0, 'DTEND;VALUE=DATE:' . $d1,
            'SUMMARY:' . ics_escape($sum), 'TRANSP:TRANSPARENT', 'END:VEVENT');
    }
    $L[] = 'END:VCALENDAR';
    return implode("\r\n", array_map('ics_fold', $L)) . "\r\n";
}
/** Abruf von ghostmovie.php?ics=<token>: immer gleiche 404-Antwort bei unbekannt/widerrufen, Bremse je IP, keine Cookies, nie im Cache */
function mv_feed_serve(string $token): void {
    header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
    if (nw_rate_over('mv-ics|' . client_ip(), 30)) { http_response_code(429); header('Retry-After: 60'); header('Content-Type: text/plain; charset=utf-8'); exit("Zu viele Anfragen.\n"); }
    $uid = mv_enabled() ? mv_feed_resolve($token) : 0;
    if ($uid <= 0) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit("Nicht gefunden.\n"); }
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="ghostmovie.ics"');
    echo mv_feed_ics($uid);
    exit;
}

// ---------------------------------------------------------------- Datenschutz-Center: Export und Löschung

/** Alle eigenen Daten (ohne Token-Hashes – die sind kein Inhalt) */
function mv_export_user(int $uid): array {
    $db = mv_db();
    $q = function (string $sql) use ($db, $uid) { $st = $db->prepare($sql); $st->execute([$uid]); return $st->fetchAll(PDO::FETCH_ASSOC); };
    return [
        'watchlist' => $q('SELECT mtype AS art, tmdb_id AS tmdb_nummer, status, favorite AS favorit, rating AS bewertung, added AS hinzugefuegt, updated AS geaendert FROM watchlist WHERE uid = ? ORDER BY added, tmdb_id'),
        'progress' => $q('SELECT tmdb_id AS tmdb_nummer, season AS staffel, episode AS folge FROM progress WHERE uid = ? AND seen = 1 ORDER BY tmdb_id, season, episode'),
        'settings' => $q('SELECT lang AS sprache, region, providers AS anbieter, updated AS geaendert FROM user_prefs WHERE uid = ?'),
        'feed_addresses' => $q('SELECT id, label AS name, created AS erstellt, last_used AS zuletzt_genutzt, revoked AS widerrufen FROM feed_tokens WHERE uid = ? ORDER BY id'),
        'note' => 'Die Feed-Adressen selbst werden nur beim Anlegen angezeigt und nicht gespeichert (nur ein Hash).',
    ];
}
/** Konto gelöscht: Liste, Fortschritt, Einstellungen und Feed-Tokens weg (Feed-Adressen enden sofort) */
function mv_delete_user(int $uid): void {
    if ($uid <= 0) return;
    $db = mv_db();
    foreach (['watchlist', 'progress', 'user_prefs', 'feed_tokens'] as $t) $db->prepare('DELETE FROM ' . $t . ' WHERE uid = ?')->execute([$uid]);
}

// ---------------------------------------------------------------- Anzeige

/** Kleine Karte für Detailseiten (P1b): Status/Favorit/Bewertung des angemeldeten Kontos, sonst Anmelde-Hinweis. */
function mv_lib_actions_html(?array $u, string $mtype, int $id, string $back = ''): string {
    if (!$u) return '<p class="mv-muted"><a href="admin.php?next=ghostmovie.php">Anmelden</a>, um den Titel zu merken.</p>';
    $cur = mv_wl_get((int)$u['id'], $mtype, $id);
    return mv_lib_item_form($mtype, $id, $cur, $back);
}
function mv_lib_item_form(string $mtype, int $id, ?array $cur, string $back = ''): string {
    $t = mv_lib_url_type($mtype);
    $h = '<form method="POST" action="ghostmovie.php" class="mv-form">' . gm_csrf_field() . '<input type="hidden" name="action" value="wl_set"><input type="hidden" name="t" value="' . e($t) . '"><input type="hidden" name="id" value="' . $id . '">'
       . ($back !== '' ? '<input type="hidden" name="back" value="' . e($back) . '">' : '')
       . '<label>Status <select name="status">';
    foreach (MV_LIB_STATUS as $k => $l) $h .= '<option value="' . e($k) . '"' . ($cur && $cur['status'] === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    $h .= '</select></label> <label><input type="checkbox" name="favorite" value="1"' . ($cur && (int)$cur['favorite'] ? ' checked' : '') . '> Favorit</label> <label>Meine Bewertung (privat) <select name="rating"><option value="0">–</option>';
    for ($i = 1; $i <= 10; $i++) $h .= '<option value="' . $i . '"' . ($cur && (int)$cur['rating'] === $i ? ' selected' : '') . '>' . $i . '</option>';
    $h .= '</select></label> <button class="btn btn-sm" type="submit">' . ($cur ? 'Speichern' : 'Merken') . '</button></form>';
    if ($cur) $h .= '<form method="POST" action="ghostmovie.php" class="mv-form">' . gm_csrf_field() . '<input type="hidden" name="action" value="wl_remove"><input type="hidden" name="t" value="' . e($t) . '"><input type="hidden" name="id" value="' . $id . '">'
        . ($back !== '' ? '<input type="hidden" name="back" value="' . e($back) . '">' : '') . '<button class="btn btn-sm btn-danger" type="submit">Von der Liste entfernen</button></form>';
    return $h;
}

// ---------------------------------------------------------------- POST-Aktionen (Seite ghostmovie.php)

/** Rücksprung nur zu eigenen GhostMovie-Adressen (nie eine fremde Adresse aus der Anfrage) */
function mv_lib_back(string $b): string {
    if (preg_match('~^ghostmovie\.php\?(v=detail&)?t=(film|serie)&id=[1-9][0-9]{0,9}$~', $b) || preg_match('~^ghostmovie\.php\?v=bibliothek(&s=[a-z]{1,10})?(&p=[0-9]{1,3})?(&t=(film|serie)&id=[1-9][0-9]{0,9}(&sn=[0-9]{1,3})?)?$~', $b)) return $b;
    return 'ghostmovie.php?v=bibliothek';
}
/** Eine Aktion ausführen → Rücksprung-Adresse. Wirft InvalidArgumentException mit einer Meldung für die Nutzerin. */
function mv_lib_post(?array $me, array $in): string {
    $uid = mv_lib_uid($me);   // aus der Sitzung – nie aus der Anfrage
    $act = (string)($in['action'] ?? '');
    $back = mv_lib_back((string)($in['back'] ?? ''));
    switch ($act) {
        case 'wl_set':
            gm_rate('mv-wl', $uid, 60);
            $mtype = mv_lib_mtype($in['t'] ?? ''); $id = mv_lib_id($in['id'] ?? '');
            $f = [];
            if (isset($in['status'])) $f['status'] = (string)$in['status'];
            $f['favorite'] = !empty($in['favorite']) ? 1 : 0;
            if (isset($in['rating'])) { if (!preg_match('/^(10|[0-9])$/', (string)$in['rating'])) throw new InvalidArgumentException('Bewertung: 1 bis 10.'); $f['rating'] = (int)$in['rating']; }
            mv_wl_set($uid, $mtype, $id, $f);
            gm_flash('Gespeichert.');
            return $back;
        case 'wl_remove':
            gm_rate('mv-wl', $uid, 60);
            mv_wl_remove($uid, mv_lib_mtype($in['t'] ?? ''), mv_lib_id($in['id'] ?? ''));
            gm_flash('Von deiner Liste entfernt.');
            return $back;
        case 'prog_set':
        case 'prog_upto':
            gm_rate('mv-prog', $uid, 120);
            $id = mv_lib_id($in['id'] ?? '');
            $s = mv_lib_id($in['season'] ?? ''); $e = mv_lib_id($in['episode'] ?? '');
            if ($act === 'prog_set') { mv_prog_set($uid, $id, $s, $e, !empty($in['seen'])); gm_flash(!empty($in['seen']) ? 'Folge als gesehen markiert.' : 'Markierung entfernt.'); }
            else {
                $net = 2;
                $seasons = mv_lib_meta('tv', $id, mv_prefs($uid)['lang'], $net)['seasons'];
                if (!$seasons) throw new InvalidArgumentException('Die Staffelliste ist gerade nicht verfügbar – bitte später erneut versuchen.');
                $n = mv_prog_upto($uid, $id, $s, $e, $seasons);
                gm_flash($n . ' Folgen als gesehen markiert.');
            }
            return $back;
        case 'prefs_save':
            gm_rate('mv-prefs', $uid, 20);
            mv_prefs_save($uid, (string)($in['lang'] ?? ''), strtoupper((string)($in['region'] ?? '')), mv_lib_parse_ids((string)($in['providers'] ?? '')));
            gm_flash('Einstellungen gespeichert.');
            return $back;
        case 'feed_new':
            gm_rate('mv-feed', $uid, 10);
            [, $token] = mv_feed_create($uid, (string)($in['label'] ?? ''));
            $_SESSION['mv_newtoken'] = $token;   // wird genau einmal angezeigt
            return 'ghostmovie.php?v=bibliothek#feed';
        case 'feed_revoke':
            gm_rate('mv-feed', $uid, 10);
            gm_flash(mv_feed_revoke($uid, mv_lib_id($in['id'] ?? '')) ? 'Feed-Adresse widerrufen – sie liefert ab sofort nichts mehr.' : 'Diese Feed-Adresse gibt es nicht (mehr).');
            return 'ghostmovie.php?v=bibliothek#feed';
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

// ---------------------------------------------------------------- Ansicht „Bibliothek“

/** Karten der Bibliothek (HTML-Text; alles ausgegeben über e()) */
function mv_lib_view(?array $me, array $q): string {
    if (!mv_enabled()) return '<section class="cm-card sz-xl"><h2>Gerade ausgeschaltet</h2><p class="cm-empty">GhostMovie ist im Moment ausgeschaltet.</p></section>';
    if (!$me) return '<section class="cm-card sz-xl"><div class="cm-eyebrow">Bibliothek</div><h1>' . gn_img('m-bibliothek', 32) . ' Bibliothek</h1><p class="cm-lead">Deine Merkliste, dein Fortschritt und dein privater Kalender-Feed gehören zu deinem GhostNode-Konto (GhostID).</p>'
        . '<p><a class="btn" href="admin.php?next=ghostmovie.php%3Fv%3Dbibliothek">Anmelden</a></p><p class="cm-empty">Ohne Konto kannst du Titel weiter ansehen – nur das Merken braucht ein Konto. Deine Liste ist privat.</p></section>';
    $uid = (int)$me['id'];
    $prefs = mv_prefs($uid);
    $s = (string)($q['s'] ?? '');
    if ($s !== 'fav' && !isset(MV_LIB_STATUS[$s])) $s = '';
    $p = max(1, min(500, (int)preg_replace('/\D/', '', (string)($q['p'] ?? '1'))));
    $o = '';
    // Fortschritt einer Serie (eigene Karte oben)
    $tv = 0;
    if (($q['t'] ?? '') === 'serie' && preg_match('/^[1-9][0-9]{0,9}$/', (string)($q['id'] ?? ''))) $tv = (int)$q['id'];
    if ($tv > 0 && mv_wl_get($uid, 'tv', $tv)) $o .= mv_lib_progress_card($uid, $tv, $prefs['lang'], $q);

    $counts = mv_wl_counts($uid);
    [$rows, $total] = mv_wl_list($uid, $s, $p);
    $o .= '<section class="cm-card sz-xl"><div class="cm-eyebrow">Privat – nur für dich sichtbar</div><h1>' . gn_img('m-bibliothek', 32) . ' Bibliothek</h1><nav class="mv-pills" aria-label="Status">';
    $tabs = ['' => 'Alle', 'fav' => '★ Favoriten'] + MV_LIB_STATUS;
    foreach ($tabs as $k => $l) $o .= '<a href="ghostmovie.php?v=bibliothek' . ($k !== '' ? '&amp;s=' . e($k) : '') . '"' . ($k === $s ? ' aria-current="page" class="active"' : '') . '>' . e($l) . ' <span class="mv-n">' . (int)($counts[$k] ?? 0) . '</span></a>';
    $o .= '</nav></section>';
    $net = 6;   // höchstens 6 Abrufe (nur Titel-Nummer + Sprache) pro Seitenaufruf, der Rest zeigt „Titel #N“ bis zum nächsten Mal
    if (!$rows) $o .= '<section class="cm-card sz-xl"><p class="cm-empty">' . ($counts[''] > 0 ? 'Hier ist nichts in dieser Auswahl.' : 'Noch nichts gemerkt. Öffne einen Film oder eine Serie und wähle „Merken“.') . '</p></section>';
    foreach ($rows as $r) {
        $mt = (string)$r['mtype']; $id = (int)$r['tmdb_id'];
        $m = mv_lib_meta($mt, $id, $prefs['lang'], $net);
        $back = 'ghostmovie.php?v=bibliothek' . ($s !== '' ? '&s=' . $s : '') . ($p > 1 ? '&p=' . $p : '');
        $o .= '<section class="cm-card sz-m mv-item"><h2><a href="' . e(mv_lib_title_url($mt, $id)) . '">' . e($m['title']) . '</a>' . ($m['year'] !== '' ? ' <span class="mv-n">(' . e($m['year']) . ')</span>' : '') . '</h2>'
            . '<p class="mv-muted">' . ($mt === 'tv' ? '📺 Serie' : '🎞️ Film') . ' · ' . e(MV_LIB_STATUS[$r['status']] ?? $r['status']) . ((int)$r['favorite'] ? ' · ★ Favorit' : '') . ((int)$r['rating'] > 0 ? ' · Bewertung ' . (int)$r['rating'] . '/10' : '') . (!$m['known'] ? ' · bei TMDB nicht (mehr) abrufbar' : '') . '</p>'
            . mv_lib_item_form($mt, $id, $r, $back)
            . ($mt === 'tv' ? '<p><a href="ghostmovie.php?v=bibliothek&amp;t=serie&amp;id=' . $id . '">Fortschritt je Folge →</a></p>' : '') . '</section>';
    }
    $pages = (int)ceil($total / MV_LIB_PAGE);
    if ($pages > 1) {
        $o .= '<section class="cm-card sz-xl"><nav class="mv-pills" aria-label="Seiten">';
        for ($i = 1; $i <= min($pages, 40); $i++) $o .= '<a href="ghostmovie.php?v=bibliothek' . ($s !== '' ? '&amp;s=' . e($s) : '') . '&amp;p=' . $i . '"' . ($i === $p ? ' aria-current="page" class="active"' : '') . '>' . $i . '</a>';
        $o .= '</nav></section>';
    }
    // per Nummer hinzufügen (der Katalog mit Suche folgt in P1b)
    $o .= '<section class="cm-card sz-m"><h2>Per TMDB-Nummer merken</h2><form method="POST" action="ghostmovie.php" class="mv-form">' . gm_csrf_field() . '<input type="hidden" name="action" value="wl_set">'
        . '<label>Art <select name="t"><option value="film">Film</option><option value="serie">Serie</option></select></label> <label>TMDB-Nummer <input name="id" inputmode="numeric" pattern="[0-9]{1,10}" maxlength="10" required></label>'
        . '<input type="hidden" name="status" value="planned"><button class="btn btn-sm" type="submit">Merken</button></form></section>';
    // Einstellungen
    $o .= '<section class="cm-card sz-m"><h2>Meine Einstellungen</h2><form method="POST" action="ghostmovie.php" class="mv-form">' . gm_csrf_field() . '<input type="hidden" name="action" value="prefs_save">'
        . '<label>Sprache <select name="lang">';
    foreach (MV_LIB_LANGS as $k => $l) $o .= '<option value="' . e($k) . '"' . ($k === $prefs['lang'] ? ' selected' : '') . '>' . e($l) . '</option>';
    $o .= '</select></label> <label>Region (Streaming, Termine) <select name="region">';
    foreach (MV_LIB_REGIONS as $k => $l) $o .= '<option value="' . e($k) . '"' . ($k === $prefs['region'] ? ' selected' : '') . '>' . e($l) . ' (' . e($k) . ')</option>';
    $o .= '</select></label> <label>Meine Anbieter (TMDB-Nummern, Komma) <input name="providers" maxlength="200" value="' . e(implode(', ', $prefs['providers'])) . '"></label>'
        . '<button class="btn btn-sm" type="submit">Speichern</button></form><p class="mv-muted">Diese Angaben bleiben bei uns – sie gehen nie an TMDB.</p></section>';
    // private Feeds
    $o .= '<section class="cm-card sz-xl" id="feed"><h2>📅 Privater Kalender-Feed</h2><p class="mv-muted">Release-Termine deiner Merkliste als Kalender-Abo (ICS) für Handy, Thunderbird oder GhostCloud. Die Adresse ist wie ein Passwort: nur du kennst sie, du kannst sie jederzeit widerrufen.</p>';
    $nt = $_SESSION['mv_newtoken'] ?? null; unset($_SESSION['mv_newtoken']);
    if (is_string($nt) && preg_match('/^[0-9a-f]{48}$/', $nt)) {
        $url = (function_exists('site_url') ? rtrim((string)site_url(), '/') : '') . '/ghostmovie.php?ics=' . $nt;
        $o .= '<div class="gm-flash" role="status"><b>Neue Feed-Adresse – wird nur jetzt angezeigt:</b><br><code class="mv-token">' . e($url) . '</code></div>';
    }
    $o .= '<form method="POST" action="ghostmovie.php" class="mv-form">' . gm_csrf_field() . '<input type="hidden" name="action" value="feed_new"><label>Name (z. B. „Handy“) <input name="label" maxlength="40"></label><button class="btn btn-sm" type="submit">Neue Feed-Adresse</button></form>';
    $feeds = mv_feed_list($uid);
    if ($feeds) {
        $o .= '<ul class="mv-list">';
        foreach ($feeds as $f) {
            $o .= '<li>' . e($f['label'] !== '' ? $f['label'] : 'Feed #' . $f['id']) . ' · angelegt ' . e(date('d.m.Y', (int)$f['created'])) . ((int)$f['last_used'] > 0 ? ' · zuletzt benutzt ' . e(date('d.m.Y', (int)$f['last_used'])) : ' · noch nie benutzt');
            if ((int)$f['revoked']) $o .= ' · <b>widerrufen</b>';
            else $o .= ' <form method="POST" action="ghostmovie.php" class="mv-inline">' . gm_csrf_field() . '<input type="hidden" name="action" value="feed_revoke"><input type="hidden" name="id" value="' . (int)$f['id'] . '"><button class="btn btn-sm btn-danger" type="submit">Widerrufen</button></form>';
            $o .= '</li>';
        }
        $o .= '</ul>';
    }
    $o .= '<p class="mv-muted">Datenexport und Löschung deiner GhostMovie-Daten findest du im Datenschutz-Center deines Kontos.</p></section>';
    return $o;
}

/** Folgenliste einer Serie mit Häkchen (Staffel per Adresse: &sn=N) */
function mv_lib_progress_card(int $uid, int $id, string $lang, array $q): string {
    $net = 2;
    $m = mv_lib_meta('tv', $id, $lang, $net);
    $seasons = $m['seasons'];
    $o = '<section class="cm-card sz-xl"><h2>Fortschritt: ' . e($m['title']) . '</h2>';
    if (!$seasons) return $o . '<p class="cm-empty">Die Staffelliste ist gerade nicht verfügbar (Datenquelle). Bitte später erneut versuchen.</p></section>';
    $sn = isset($q['sn']) && preg_match('/^[0-9]{1,3}$/', (string)$q['sn']) && isset($seasons[(int)$q['sn']]) ? (int)$q['sn'] : (int)array_key_first($seasons);
    $o .= '<nav class="mv-pills" aria-label="Staffeln">';
    foreach ($seasons as $n => $c) $o .= '<a href="ghostmovie.php?v=bibliothek&amp;t=serie&amp;id=' . $id . '&amp;sn=' . (int)$n . '"' . ($n === $sn ? ' aria-current="page" class="active"' : '') . '>Staffel ' . (int)$n . '</a>';
    $o .= '</nav>';
    $eps = mv_lib_episodes($id, $sn, $lang);
    if (!$eps) { for ($i = 1; $i <= (int)$seasons[$sn]; $i++) $eps[] = [$i, '']; }
    $seen = mv_prog_get($uid, $id);
    $back = 'ghostmovie.php?v=bibliothek&t=serie&id=' . $id . '&sn=' . $sn;
    $o .= '<ul class="mv-eps">';
    foreach ($eps as [$en, $name]) {
        $is = !empty($seen[$sn . ':' . $en]);
        $o .= '<li><form method="POST" action="ghostmovie.php" class="mv-inline">' . gm_csrf_field() . '<input type="hidden" name="action" value="prog_set"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="season" value="' . $sn . '"><input type="hidden" name="episode" value="' . (int)$en . '">'
            . '<input type="hidden" name="back" value="' . e($back) . '"><input type="hidden" name="seen" value="' . ($is ? '0' : '1') . '"><button class="btn btn-sm" type="submit" aria-pressed="' . ($is ? 'true' : 'false') . '">' . ($is ? '✔ gesehen' : '○ offen') . '</button></form> '
            . 'S' . $sn . 'E' . (int)$en . ($name !== '' ? ' – ' . e($name) : '')
            . ' <form method="POST" action="ghostmovie.php" class="mv-inline">' . gm_csrf_field() . '<input type="hidden" name="action" value="prog_upto"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="season" value="' . $sn . '"><input type="hidden" name="episode" value="' . (int)$en . '"><input type="hidden" name="back" value="' . e($back) . '"><button class="btn btn-sm" type="submit">bis hierher gesehen</button></form></li>';
    }
    $o .= '</ul></section>';
    return $o;
}
