<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎬 GhostMovie – Film-, Serien- und Anime-Portal (Etappe P1a „Fundament“): eigenes Datenbank-Modul „movie“, Einstellungen, Zwischenspeicher-Pflege,
 * Attribution. Katalog, Kalender und Konto folgen in P1b–P1d (docs/ghostmovie-plan.md).
 *
 *  - Datenbank: eigenes Modul „movie“ (SQLite-Datei data/db/movie_*.sqlite bzw. MySQL-Tabellen mit Präfix mv_). Nur hinzufügend, Version über PRAGMA user_version.
 *  - Daten: TMDB (nur lesend, nur der SERVER ruft ab – inc/modules/ghostmovie_tmdb.php); Besucher kontaktieren TMDB nie.
 *  - Harte Grenzen aus den TMDB-Bedingungen: nichtkommerziell, nichts länger als 6 Monate zwischenspeichern (bei uns höchstens 150 Tage), Logo + Disclaimer.
 *  - 18+ ist in P1 fest gesperrt (MV_ADULT_ENABLED = false, nicht per Einstellung umschaltbar): keine Tabellen, keine Spalten, keine Routen.
 * Studiert (nur Ideen, nichts kopiert): TMDB API Reference und API-Nutzungsbedingungen (Stand 2026-12-18); eigene Umsetzung nach dem Muster von GhostGames.
 */
require_once __DIR__ . '/../core/pages.php';      // setting(), auth, Datenbank
require_once __DIR__ . '/../core/netguard.php';

/** 18+ (TMDB-Feld „adult“ und ein eigener Bereich) ist in P1 fest gesperrt – kein Schalter, keine Einstellung, kein Hinweis im HTML. */
const MV_ADULT_ENABLED = false;
const MV_UA = 'GhostNodeMovie/1.0 (https://ghostnode-labs.dev)';   // bewusst ohne E-Mail-Adresse
/** Harte Obergrenze für alles, was von TMDB stammt (Bedingungen: höchstens 6 Monate) – bei uns 150 Tage, 30 Tage Reserve */
const MV_HARD_MAX_SECONDS = 150 * 86400;
/** Suchanfragen werden nur kurz gehalten (keine Suchhistorie) */
const MV_SEARCH_KEEP_SECONDS = 86400;
const MV_MEDIA_TYPES = ['movie', 'tv'];
/** Ziel des Links zu TMDB (Attribution) */
const MV_TMDB_HOME = 'https://www.themoviedb.org/';

// ---------------------------------------------------------------- Datenbank

function mv_db(): Db { return db_get('movie'); }

/** Tabellen anlegen (nur hinzufügend; Version über PRAGMA user_version → schema_versions bei MySQL). Katalog-/Kalender-/Konto-Tabellen folgen in P1b–P1d. */
function mv_migrate(PDO $db): void {
    $v = (int)$db->query('PRAGMA user_version')->fetchColumn();
    if ($v < 1) mv_migrate_v1($db);
    // v2 = P1b (Katalog), v3 = P1c (Kalender), v4 = P1d (Bibliothek) – jede Etappe legt nur eigene Tabellen mit IF NOT EXISTS an
    if ($v < 2) mv_migrate_v2($db);
    if ($v < 3) mv_migrate_v3($db);
    if ($v < 4) { require_once __DIR__ . '/ghostmovie_lib.php'; mv_migrate_v4($db); }
}
/** Version 1 (P1a): Antwort-Zwischenspeicher, Abruf-Statistik, Lauf-Protokoll */
function mv_migrate_v1(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS cache (
            k TEXT NOT NULL PRIMARY KEY,
            kind TEXT NOT NULL DEFAULT '',
            mtype TEXT NOT NULL DEFAULT '',
            scope TEXT NOT NULL DEFAULT 'sfw',
            body TEXT NOT NULL,
            fetched INTEGER NOT NULL DEFAULT 0,
            expires INTEGER NOT NULL DEFAULT 0,
            stale_until INTEGER NOT NULL DEFAULT 0,
            hits INTEGER NOT NULL DEFAULT 0,
            size INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_mv_cache_expires ON cache (expires);
        CREATE INDEX IF NOT EXISTS idx_mv_cache_kind ON cache (kind, fetched);
        CREATE TABLE IF NOT EXISTS api_stats (
            hour INTEGER NOT NULL PRIMARY KEY,
            req INTEGER NOT NULL DEFAULT 0, ok INTEGER NOT NULL DEFAULT 0, err INTEGER NOT NULL DEFAULT 0, r429 INTEGER NOT NULL DEFAULT 0, cache_hits INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS sync_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT '',
            started INTEGER NOT NULL DEFAULT 0, finished INTEGER NOT NULL DEFAULT 0,
            n_req INTEGER NOT NULL DEFAULT 0, n_items INTEGER NOT NULL DEFAULT 0, n_429 INTEGER NOT NULL DEFAULT 0,
            note TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_mv_jobs_kind ON sync_jobs (kind, started);
    ");
    $db->exec('PRAGMA user_version = 1');
}

/**
 * Version 2 (P1b Katalog): schlanker Titel-Index (Listen, Klassifizierung), manuelle Anime-Korrekturen, Anbieter + Verfügbarkeit, Zähler für den Bild-Proxy.
 * Bewusst ohne 18+-Spalte: Titel mit „adult“ werden nie gespeichert. Nur hinzufügend; Anzeige-Texte kommen aus dem Zwischenspeicher, nicht aus diesen Tabellen.
 */
/* Schlüsselspalten sind absichtlich TEXT: die Übersetzung für MySQL macht daraus passend lange VARCHAR (VARCHAR(n) in Schlüsseln verträgt sie nicht). */
function mv_migrate_v2(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS media (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            mtype TEXT NOT NULL,
            tmdb_id INTEGER NOT NULL,
            title TEXT NOT NULL DEFAULT '',
            title_orig TEXT NOT NULL DEFAULT '',
            year INTEGER NOT NULL DEFAULT 0,
            poster TEXT NOT NULL DEFAULT '',
            backdrop TEXT NOT NULL DEFAULT '',
            popularity REAL NOT NULL DEFAULT 0,
            vote REAL NOT NULL DEFAULT 0,
            votes INTEGER NOT NULL DEFAULT 0,
            lang_orig TEXT NOT NULL DEFAULT '',
            genres TEXT NOT NULL DEFAULT '',
            countries TEXT NOT NULL DEFAULT '',
            cls TEXT NOT NULL DEFAULT '',
            cls_src TEXT NOT NULL DEFAULT 'auto',
            status TEXT NOT NULL DEFAULT '',
            first_date TEXT NOT NULL DEFAULT '',
            fetched INTEGER NOT NULL DEFAULT 0,
            UNIQUE (mtype, tmdb_id)
        );
        CREATE INDEX IF NOT EXISTS idx_mv_media_cls ON media (cls, first_date);
        CREATE INDEX IF NOT EXISTS idx_mv_media_type ON media (mtype, first_date);
        CREATE INDEX IF NOT EXISTS idx_mv_media_fetched ON media (fetched);
        CREATE INDEX IF NOT EXISTS idx_mv_media_pop ON media (popularity);
        CREATE TABLE IF NOT EXISTS class_override (
            mtype TEXT NOT NULL,
            tmdb_id INTEGER NOT NULL,
            cls TEXT NOT NULL DEFAULT '',
            by_uid INTEGER NOT NULL DEFAULT 0,
            created INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (mtype, tmdb_id)
        );
        CREATE TABLE IF NOT EXISTS providers (
            provider_id INTEGER NOT NULL,
            region TEXT NOT NULL,
            name TEXT NOT NULL DEFAULT '',
            logo TEXT NOT NULL DEFAULT '',
            priority INTEGER NOT NULL DEFAULT 0,
            fetched INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (provider_id, region)
        );
        CREATE TABLE IF NOT EXISTS availability (
            mtype TEXT NOT NULL,
            tmdb_id INTEGER NOT NULL,
            region TEXT NOT NULL,
            ptype TEXT NOT NULL,
            provider_id INTEGER NOT NULL,
            priority INTEGER NOT NULL DEFAULT 0,
            first_seen INTEGER NOT NULL DEFAULT 0,
            fetched INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (mtype, tmdb_id, region, ptype, provider_id)
        );
        CREATE INDEX IF NOT EXISTS idx_mv_avail_provider ON availability (provider_id, region, ptype);
        CREATE TABLE IF NOT EXISTS rate_hits (
            k TEXT NOT NULL,
            bucket INTEGER NOT NULL,
            n INTEGER NOT NULL DEFAULT 0,
            ts INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (k, bucket)
        );
    ");
    $db->exec('PRAGMA user_version = 2');
}

/** Version 3 (P1c): nur eigene Tabellen, nur CREATE … IF NOT EXISTS – läuft auch, wenn v2 (P1b) von einem anderen Zweig kommt. */
function mv_migrate_v3(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS release_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            mtype TEXT NOT NULL DEFAULT '',
            tmdb_id INTEGER NOT NULL DEFAULT 0,
            season INTEGER NOT NULL DEFAULT 0,
            episode INTEGER NOT NULL DEFAULT 0,
            rtype INTEGER NOT NULL DEFAULT 0,
            rdate TEXT NOT NULL DEFAULT '',
            prev_date TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'announced',
            all_day INTEGER NOT NULL DEFAULT 1,
            at_utc INTEGER NULL,
            rregion TEXT NOT NULL DEFAULT '',
            regions TEXT NOT NULL DEFAULT '',
            title TEXT NOT NULL DEFAULT '',
            sub TEXT NOT NULL DEFAULT '',
            genres TEXT NOT NULL DEFAULT '',
            lang TEXT NOT NULL DEFAULT '',
            country TEXT NOT NULL DEFAULT '',
            is_anime INTEGER NOT NULL DEFAULT 0,
            poster TEXT NOT NULL DEFAULT '',
            first_seen INTEGER NOT NULL DEFAULT 0,
            updated INTEGER NOT NULL DEFAULT 0,
            last_seen INTEGER NOT NULL DEFAULT 0,
            moved_at INTEGER NOT NULL DEFAULT 0,
            UNIQUE (mtype, tmdb_id, season, episode, rtype)
        );
        CREATE INDEX IF NOT EXISTS idx_mv_re_date ON release_events (rdate);
        CREATE INDEX IF NOT EXISTS idx_mv_re_anime ON release_events (is_anime, rdate);
        CREATE INDEX IF NOT EXISTS idx_mv_re_seen ON release_events (last_seen);
    ");
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 3) $db->exec('PRAGMA user_version = 3');
}

// ---------------------------------------------------------------- Einstellungen

/** Hauptschalter (Admin-Karte); Standard an. Ohne Schlüssel zeigt die Seite „Datenquelle nicht eingerichtet“. */
function mv_enabled(): bool { return setting('movie_enabled', '1') !== '0'; }
/** Grund für eine Pause (leer = läuft): Wartung oder Not-Aus. Lesen aus dem Zwischenspeicher bleibt möglich. */
function mv_pause_reason(): string {
    if (setting('maintenance', '0') === '1' && function_exists('maintenance_window_active') && maintenance_window_active()) return 'Wartung – neue Abrufe sind gerade pausiert.';
    return '';
}

// ---------------------------------------------------------------- Pflege des Zwischenspeichers

/** Zeilen und Größe je Art (für die Admin-Karte) */
function mv_cache_stats(): array {
    $db = mv_db();
    $rows = $db->query('SELECT kind, COUNT(*) AS n, COALESCE(SUM(size), 0) AS bytes, MIN(fetched) AS oldest FROM cache GROUP BY kind ORDER BY kind')->fetchAll(PDO::FETCH_ASSOC);
    $total = 0; $bytes = 0; $oldest = 0;
    foreach ($rows as $r) { $total += (int)$r['n']; $bytes += (int)$r['bytes']; if ($r['oldest'] !== null && ($oldest === 0 || (int)$r['oldest'] < $oldest)) $oldest = (int)$r['oldest']; }
    return ['kinds' => $rows, 'entries' => $total, 'bytes' => $bytes, 'oldest' => $oldest];
}
/** Alles löschen, was älter als die harte Grenze ist, alte Suchanfragen und abgelaufene Reste → Anzahl gelöschter Zeilen. $now nur für Tests. */
function mv_purge(?int $now = null): int {
    $now = $now ?? time();
    $db = mv_db();
    $n = 0;
    $st = $db->prepare('DELETE FROM cache WHERE fetched < ?'); $st->execute([$now - MV_HARD_MAX_SECONDS]); $n += $st->rowCount();
    $st = $db->prepare("DELETE FROM cache WHERE kind = 'search' AND fetched < ?"); $st->execute([$now - MV_SEARCH_KEEP_SECONDS]); $n += $st->rowCount();
    $st = $db->prepare('DELETE FROM cache WHERE stale_until < ?'); $st->execute([$now]); $n += $st->rowCount();
    $st = $db->prepare('DELETE FROM api_stats WHERE hour < ?'); $st->execute([intdiv($now, 3600) - 24 * 14]);
    require_once __DIR__ . '/ghostmovie_cat.php';
    $n += mv_cat_purge($now);   // P1b: Titel-Index, Anbieter, Verfügbarkeit, Zähler, Bild-Ablage
    foreach ((array)@glob(DATA_DIR . '/cache/movie/lock-*') as $f) if (is_file($f) && !is_link($f) && (int)@filemtime($f) < $now - 86400) @unlink($f);   // Sperrdateien der Abrufe
    return $n;
}
/** Zwischenspeicher leeren (alles oder eine Art); die Datei-Sperren im Cache-Ordner räumt der Lauf mit auf. */
function mv_cache_clear(string $kind = ''): int {
    $db = mv_db();
    if ($kind === '') { $st = $db->prepare('DELETE FROM cache'); $st->execute([]); }
    else { $st = $db->prepare('DELETE FROM cache WHERE kind = ?'); $st->execute([$kind]); }
    return $st->rowCount();
}
/** Abruf-Statistik der letzten 24 Stunden */
function mv_api_stats_24h(?int $now = null): array {
    $now = $now ?? time();
    $st = mv_db()->prepare('SELECT COALESCE(SUM(req),0) AS req, COALESCE(SUM(ok),0) AS ok, COALESCE(SUM(err),0) AS err, COALESCE(SUM(r429),0) AS r429, COALESCE(SUM(cache_hits),0) AS hits FROM api_stats WHERE hour >= ?');
    $st->execute([intdiv($now, 3600) - 23]);
    return array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: ['req' => 0, 'ok' => 0, 'err' => 0, 'r429' => 0, 'hits' => 0]);
}
/** Eintrag im Lauf-Protokoll → Zeilennummer */
function mv_job_start(string $kind, ?int $now = null): int {
    $db = mv_db();
    $db->prepare("INSERT INTO sync_jobs (kind, status, started) VALUES (?, 'running', ?)")->execute([substr($kind, 0, 16), $now ?? time()]);
    return (int)$db->lastInsertId();
}
function mv_job_end(int $id, string $status, int $items = 0, string $note = '', ?int $now = null): void {
    mv_db()->prepare('UPDATE sync_jobs SET status = ?, finished = ?, n_items = ?, note = ? WHERE id = ?')->execute([substr($status, 0, 10), $now ?? time(), $items, mb_substr($note, 0, 300), $id]);
}
/** Letzter Lauf je Art (für Admin/Status) */
function mv_last_jobs(int $limit = 5): array {
    $st = mv_db()->prepare('SELECT * FROM sync_jobs ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)));
    $st->execute([]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Attribution (Pflicht laut TMDB-Bedingungen)

/** Disclaimer-Wortlaut – Vorschlag; die offizielle Fassung klärt die Besitzerin vor dem Release (Plan §2.9, Frage 11). */
const MV_DISCLAIMER_DE = 'Dieses Produkt nutzt die TMDB-API, wird aber von TMDB weder unterstützt noch zertifiziert.';
const MV_DISCLAIMER_EN = 'This product uses the TMDB API but is not endorsed or certified by TMDB.';

/**
 * Fußzeile mit TMDB-Hinweis. Die offizielle Logo-Datei bindet erst die Besitzerin ein (sie lädt sie von der TMDB-Brand-Seite) – bis dahin steht hier
 * ein Text-Platzhalter, kleiner und unauffälliger als das GhostNode-Branding.
 */
function mv_attribution_html(): string {
    return '<footer class="mv-attr" aria-label="Quellenangabe">'
        . '<a class="mv-attr-logo" href="' . e(MV_TMDB_HOME) . '" target="_blank" rel="noopener noreferrer"><span class="mv-logo-ph" data-no-i18n>TMDB</span><span class="sr-only"> – themoviedb.org (Logo folgt)</span></a>'
        . '<p class="mv-attr-text">' . e(MV_DISCLAIMER_DE) . ' <span lang="en" data-no-i18n>' . e(MV_DISCLAIMER_EN) . '</span></p>'
        . '<p class="mv-attr-text">Film- und Seriendaten: <a href="' . e(MV_TMDB_HOME) . '" target="_blank" rel="noopener noreferrer"><span data-no-i18n>TMDB</span></a>. '
        . 'Alle Abrufe macht nur unser Server – deine IP-Adresse und deine Kontodaten gehen nie an TMDB.</p></footer>';
}
