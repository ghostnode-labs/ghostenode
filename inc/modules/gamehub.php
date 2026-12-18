<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 GhostGames – eigene Spiele-Datenbank (Wikidata, CC0), Neuerscheinungen, Gratis-Spiele, News, Cheats & Codes (Community) und Merkliste.
 *
 *  - Datenbank: eigenes Modul „gamehub“ (SQLite-Datei data/db/gamehub_*.sqlite bzw. MySQL-Tabellen mit Präfix gh_). Nur hinzufügend; der
 *    Import (inc/modules/gamehub_data.php, CLI tools/gamehub-import.php) schreibt per Upsert und markiert verschwundene Einträge nur als „deleted“.
 *  - Spieldaten: Wikidata (CC0) – Angabe auf der Seite. Bilder: Standard keine externen Bilder (Platzhalter aus Farbe + Initialen); optional
 *    holt der SERVER ein Titelbild (Upload der Moderation, GOG, Steam oder Wikimedia Commons – je mit eigenem Schalter) einmal und liefert es selbst aus (Besucher kontaktieren Steam nie).
 *  - Cheats & Codes: nur Einzelspieler/Offline, nur Text (keine Links, keine Downloads), jede Einreichung wird geprüft (gamehub.moderate).
 *  - Kein 18+-Inhalt, keine NSFW-Flags: der GhostGames kennt kein 18+-Tor und liest nichts aus den NSFW-Modulen.
 * Studiert (nur Ideen, nichts kopiert): Wikidata-Dokumentation zu P31/Q7889 und SPARQL-Endpunkt, GamerPower-API-Beschreibung.
 */
require_once __DIR__ . '/gnmedia.php';       // gm_* (Formular-Schlüssel, Bremse, Namen) + Site-Datenbank
require_once __DIR__ . '/../core/netguard.php';
require_once __DIR__ . '/gamehub_cover.php';   // Titelbild-Quellen (Upload, GOG, Commons)

const GH_UA = 'GhostNodeGameHub/1.0 (https://ghostnode-labs.dev)';   // bewusst ohne E-Mail-Adresse
const GH_PAGE_SIZE = 24;
const GH_MAX_Q = 80;                       // Länge der Suche
const GH_CHEAT_KINDS = ['code' => 'Cheatcode', 'konsole' => 'Konsolenbefehl', 'tipp' => 'Tipp / Geheimnis'];
const GH_CHEAT_TITLE_MAX = 100;
const GH_CHEAT_BODY_MAX = 2000;
const GH_CHEAT_PER_DAY = 10;               // Einreichungen je Konto in 24 Stunden (auch abgelehnte zählen)
const GH_REPORT_LIMIT = 3;                 // ab so vielen Meldungen geht ein freigegebener Eintrag zurück in die Warteschlange
const GH_WATCH_MAX = 500;
/** Rollen der Verknüpfungen Spiel ↔ Begriff */
const GH_ROLES = ['platform' => 'Plattform', 'genre' => 'Genre', 'developer' => 'Entwickler', 'publisher' => 'Publisher', 'mode' => 'Spielmodus', 'usk' => 'Altersfreigabe (USK)'];
/** Wikidata-Eigenschaft je Rolle */
const GH_PROPS = ['platform' => 'P400', 'genre' => 'P136', 'developer' => 'P178', 'publisher' => 'P123', 'mode' => 'P404', 'usk' => 'P914'];
/** Art des Begriffs je Rolle (Entwickler und Publisher teilen sich „company“) */
const GH_KIND_OF_ROLE = ['platform' => 'platform', 'genre' => 'genre', 'developer' => 'company', 'publisher' => 'company', 'mode' => 'mode', 'usk' => 'usk'];
/** Wikidata: Einzelspieler- und Mehrspieler-Videospiel (Schnellweg; sonst entscheidet der Name des Begriffs) */
const GH_Q_SOLO = 208850;
const GH_Q_MULTI = 6895044;

class GhError extends RuntimeException {}
/** Eingabe-/Regelfehler, der dem Nutzer gezeigt wird */
class GhRule extends InvalidArgumentException {}

// ---------------------------------------------------------------- Datenbank

function gh_db(): Db { return db_get('gamehub'); }

/** Tabellen anlegen (nur hinzufügend; Versionsnummer über PRAGMA user_version → schema_versions bei MySQL) */
function gh_migrate(PDO $db): void {
    $v = (int)$db->query('PRAGMA user_version')->fetchColumn();
    if ($v >= 3) return;
    if ($v < 1) gh_migrate_v1($db);
    if ($v < 2) gh_migrate_v2($db);
    gh_migrate_v3($db);
}
/** Version 3 (Titelbilder): Spalte games.img_wd = Dateiname des freien Bildes auf Wikimedia Commons (Wikidata P18/P154) – nur hinzufügend, idempotent */
function gh_migrate_v3(PDO $db): void {
    if (!in_array('img_wd', db_columns($db, 'games'), true)) $db->exec("ALTER TABLE games ADD COLUMN img_wd TEXT NOT NULL DEFAULT ''");
    $db->exec('PRAGMA user_version = 3');
}
/** Version 1: Spiele, News, Cheats, Merkliste */
function gh_migrate_v1(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS games (
            qid INTEGER PRIMARY KEY,
            title TEXT NOT NULL DEFAULT '', title_de TEXT NOT NULL DEFAULT '', title_en TEXT NOT NULL DEFAULT '',
            norm TEXT NOT NULL DEFAULT '', n_de TEXT NOT NULL DEFAULT '', n_en TEXT NOT NULL DEFAULT '', tsort TEXT NOT NULL DEFAULT '',
            rel_date INTEGER NOT NULL DEFAULT 0, rel_prec INTEGER NOT NULL DEFAULT 0, rel_year INTEGER NOT NULL DEFAULT 0,
            steam_id TEXT NOT NULL DEFAULT '', gog_id TEXT NOT NULL DEFAULT '', pcgw_id TEXT NOT NULL DEFAULT '', website TEXT NOT NULL DEFAULT '',
            solo INTEGER NOT NULL DEFAULT 0, multi INTEGER NOT NULL DEFAULT 0,
            deleted INTEGER NOT NULL DEFAULT 0, seen INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, wd_mod INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_gh_games_date ON games (rel_date);
        CREATE INDEX IF NOT EXISTS idx_gh_games_year ON games (rel_year);
        CREATE INDEX IF NOT EXISTS idx_gh_games_nen ON games (n_en);
        CREATE INDEX IF NOT EXISTS idx_gh_games_nde ON games (n_de);
        CREATE INDEX IF NOT EXISTS idx_gh_games_seen ON games (seen);
        CREATE INDEX IF NOT EXISTS idx_gh_games_tsort ON games (tsort);
        CREATE TABLE IF NOT EXISTS terms (
            id INTEGER PRIMARY KEY, kind TEXT NOT NULL DEFAULT '', name_de TEXT NOT NULL DEFAULT '', name_en TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS game_terms (
            game INTEGER NOT NULL, role TEXT NOT NULL, term INTEGER NOT NULL, PRIMARY KEY (game, role, term)
        );
        CREATE INDEX IF NOT EXISTS idx_gh_gt_term ON game_terms (term, role);
        CREATE TABLE IF NOT EXISTS imports (
            id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL DEFAULT 'full', status TEXT NOT NULL DEFAULT 'running',
            started INTEGER NOT NULL DEFAULT 0, finished INTEGER NOT NULL DEFAULT 0, n_games INTEGER NOT NULL DEFAULT 0, n_blocks INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS news (
            id INTEGER PRIMARY KEY AUTOINCREMENT, feed TEXT NOT NULL DEFAULT '', source TEXT NOT NULL DEFAULT '', lang TEXT NOT NULL DEFAULT 'de',
            title TEXT NOT NULL DEFAULT '', summary TEXT NOT NULL DEFAULT '', url TEXT NOT NULL UNIQUE, published INTEGER NOT NULL DEFAULT 0, fetched INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_gh_news_pub ON news (published);
        CREATE TABLE IF NOT EXISTS news_games (news INTEGER NOT NULL, game INTEGER NOT NULL, PRIMARY KEY (news, game));
        CREATE INDEX IF NOT EXISTS idx_gh_ng_game ON news_games (game);
        CREATE TABLE IF NOT EXISTS cheats (
            id INTEGER PRIMARY KEY AUTOINCREMENT, game INTEGER NOT NULL, platform TEXT NOT NULL DEFAULT '', kind TEXT NOT NULL DEFAULT 'code',
            title TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '', version TEXT NOT NULL DEFAULT '', author INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'pending', created INTEGER NOT NULL DEFAULT 0, reviewed_by INTEGER NOT NULL DEFAULT 0, reviewed INTEGER NOT NULL DEFAULT 0,
            note TEXT NOT NULL DEFAULT '', reports INTEGER NOT NULL DEFAULT 0, v_yes INTEGER NOT NULL DEFAULT 0, v_no INTEGER NOT NULL DEFAULT 0,
            import_id INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_gh_cheats_import ON cheats (import_id);
        CREATE TABLE IF NOT EXISTS cheat_imports (
            id INTEGER PRIMARY KEY AUTOINCREMENT, uid INTEGER NOT NULL DEFAULT 0, source TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0,
            n_new INTEGER NOT NULL DEFAULT 0, n_dup INTEGER NOT NULL DEFAULT 0, n_rejected INTEGER NOT NULL DEFAULT 0, approved INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'active'
        );
        CREATE INDEX IF NOT EXISTS idx_gh_cheats_game ON cheats (game, status);
        CREATE INDEX IF NOT EXISTS idx_gh_cheats_status ON cheats (status, created);
        CREATE INDEX IF NOT EXISTS idx_gh_cheats_author ON cheats (author, created);
        CREATE TABLE IF NOT EXISTS cheat_votes (cheat INTEGER NOT NULL, uid INTEGER NOT NULL, vote INTEGER NOT NULL DEFAULT 1, created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (cheat, uid));
        CREATE TABLE IF NOT EXISTS cheat_reports (cheat INTEGER NOT NULL, uid INTEGER NOT NULL, reason TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (cheat, uid));
        CREATE TABLE IF NOT EXISTS watch (uid INTEGER NOT NULL, game INTEGER NOT NULL, created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (uid, game));
        CREATE INDEX IF NOT EXISTS idx_gh_watch_game ON watch (game);
        PRAGMA user_version = 1;
    ");
}
/**
 * Version 2 (Phase 2, interaktive Spielkarten) – nur hinzufügend, nichts wird geändert oder gelöscht:
 *  maps (Bildkarte je Spiel; Bilddatei liegt in data/uploads/gamehub/maps/), map_cats (Kategorien je Karte: Name, Farbe, Symbol),
 *  map_markers (x/y in Bildpunkten, Titel, Beschreibung als Klartext, Spoiler-Flag, Prüfstatus), map_found (Fortschritt je Konto), map_imports (JSON-Importe).
 */
function gh_migrate_v2(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS maps (
            id INTEGER PRIMARY KEY AUTOINCREMENT, game INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', file TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '',
            w INTEGER NOT NULL DEFAULT 0, h INTEGER NOT NULL DEFAULT 0, size INTEGER NOT NULL DEFAULT 0, source TEXT NOT NULL DEFAULT '', rights INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'pending', author INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0,
            reviewed_by INTEGER NOT NULL DEFAULT 0, reviewed INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_gh_maps_game ON maps (game, status);
        CREATE INDEX IF NOT EXISTS idx_gh_maps_status ON maps (status, created);
        CREATE INDEX IF NOT EXISTS idx_gh_maps_author ON maps (author, created);
        CREATE TABLE IF NOT EXISTS map_cats (
            id INTEGER PRIMARY KEY AUTOINCREMENT, map INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', color TEXT NOT NULL DEFAULT '#3aa0ff', icon TEXT NOT NULL DEFAULT '', sort INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_gh_mcats_map ON map_cats (map);
        CREATE TABLE IF NOT EXISTS map_markers (
            id INTEGER PRIMARY KEY AUTOINCREMENT, map INTEGER NOT NULL, cat INTEGER NOT NULL DEFAULT 0, title TEXT NOT NULL DEFAULT '', body TEXT NOT NULL DEFAULT '',
            x INTEGER NOT NULL DEFAULT 0, y INTEGER NOT NULL DEFAULT 0, spoiler INTEGER NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'pending', author INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0,
            reviewed_by INTEGER NOT NULL DEFAULT 0, reviewed INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '', import_id INTEGER NOT NULL DEFAULT 0
        );
        CREATE INDEX IF NOT EXISTS idx_gh_mm_map ON map_markers (map, status);
        CREATE INDEX IF NOT EXISTS idx_gh_mm_status ON map_markers (status, created);
        CREATE INDEX IF NOT EXISTS idx_gh_mm_author ON map_markers (author, created);
        CREATE INDEX IF NOT EXISTS idx_gh_mm_import ON map_markers (import_id);
        CREATE TABLE IF NOT EXISTS map_found (uid INTEGER NOT NULL, marker INTEGER NOT NULL, created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (uid, marker));
        CREATE INDEX IF NOT EXISTS idx_gh_mf_marker ON map_found (marker);
        CREATE TABLE IF NOT EXISTS map_imports (
            id INTEGER PRIMARY KEY AUTOINCREMENT, uid INTEGER NOT NULL DEFAULT 0, map INTEGER NOT NULL DEFAULT 0, source TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0,
            n_new INTEGER NOT NULL DEFAULT 0, n_dup INTEGER NOT NULL DEFAULT 0, n_rejected INTEGER NOT NULL DEFAULT 0, approved INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'active'
        );
        PRAGMA user_version = 2;
    ");
}

// ---------------------------------------------------------------- Einstellungen

const GH_FEEDS_MAX = 12;
/** Vorgaben (Besitzerin kann sie ändern). GameStar: antwortete beim Test aus der Cloud-Umgebung mit einer Cloudflare-Sperrseite – vom Server aus ungeprüft. */
const GH_FEEDS_DEFAULT = [
    ['key' => 'gamestar', 'name' => 'GameStar', 'url' => 'https://www.gamestar.de/news/rss/news.rss', 'lang' => 'de', 'enabled' => true],
    ['key' => 'pcgames', 'name' => 'PC Games', 'url' => 'https://www.pcgames.de/feed.cfm?menu_alias=home', 'lang' => 'de', 'enabled' => true],
    ['key' => 'gol', 'name' => 'GamingOnLinux', 'url' => 'https://www.gamingonlinux.com/article_rss.php', 'lang' => 'en', 'enabled' => true],
];

/** Feed-Liste prüfen und normalisieren; wirft GhRule */
function gh_feeds_validate(array $in): array {
    $out = []; $seen = [];
    foreach ($in as $r) {
        if (!is_array($r)) throw new GhRule('Ungültiger Eintrag.');
        $url = trim((string)($r['url'] ?? ''));
        $name = gm_line((string)($r['name'] ?? ''), 40);
        if ($url === '' && $name === '') continue;
        if (!preg_match('#^https://[A-Za-z0-9]([A-Za-z0-9.-]{0,120})(:\d{2,5})?(/[^\s<>"\'\\\\]{0,300})?$#', $url) || strlen($url) > 400) throw new GhRule('Feed-Adresse „' . mb_substr($url, 0, 60) . '“ ungültig (nur https://, ohne Leerzeichen).');
        if ($name === '') throw new GhRule('Bitte jedem Feed einen Namen geben.');
        $lang = strtolower(trim((string)($r['lang'] ?? 'de')));
        if (!in_array($lang, ['de', 'en', 'fr', 'ja'], true)) $lang = 'de';
        $key = substr(hash('sha256', $url), 0, 10);
        if (isset($seen[$key])) throw new GhRule('Der Feed „' . $name . '“ steht doppelt in der Liste.');
        $seen[$key] = 1;
        $out[] = ['key' => $key, 'name' => $name, 'url' => $url, 'lang' => $lang, 'enabled' => !isset($r['enabled']) || (!empty($r['enabled']) && $r['enabled'] !== '0')];
    }
    if (count($out) > GH_FEEDS_MAX) throw new GhRule('Höchstens ' . GH_FEEDS_MAX . ' Feeds.');
    return $out;
}
function gh_feeds_all(): array {
    $j = json_decode(setting('gh_feeds', ''), true);
    if (!is_array($j)) $j = GH_FEEDS_DEFAULT;
    try { return gh_feeds_validate($j); } catch (GhRule $e) { return gh_feeds_validate(GH_FEEDS_DEFAULT); }
}
function gh_feeds_save(array $in): array {
    $l = gh_feeds_validate($in);
    set_setting('gh_feeds', json_encode($l, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return $l;
}
function gh_covers_on(): bool { return setting('gh_steam_covers', '0') === '1'; }
function gh_gog_covers_on(): bool { return setting('gh_gog_covers', '0') === '1'; }
function gh_commons_covers_on(): bool { return setting('gh_commons_covers', '0') === '1'; }
function gh_giveaways_on(): bool { return setting('gh_giveaways', '1') === '1'; }

/** Warum darf gerade niemand mitmachen (Cheat einreichen, bewerten, melden)? '' = darf. Panik und Wartung wie bei den anderen Mitmach-Funktionen. */
function gh_pause_reason(): string {
    if (setting('discord_nsfw_off', '') === '1') return 'Not-Aus ist an – neue Beiträge und Bewertungen sind gerade gesperrt. Lesen bleibt möglich.';
    if (setting('maintenance', '0') === '1' && maintenance_window_active()) return 'Wartung – neue Beiträge und Bewertungen sind gerade gesperrt.';
    return '';
}
function gh_is_moderator(?array $u): bool { return $u !== null && empty($u['preview']) && gm_can($u, 'gamehub.moderate'); }

// ---------------------------------------------------------------- Normalisieren

/** Suchform eines Titels: klein, ohne Akzente/Sonderzeichen, Wörter mit einem Leerzeichen getrennt (Buchstaben und Ziffern aller Schriften bleiben) */
function gh_norm(string $s): string {
    if (class_exists('Normalizer')) { $c = Normalizer::normalize($s, Normalizer::FORM_C); if (is_string($c)) $s = $c; }   // „A“ + Trema → „Ä“ (damit die Akzent-Entfernung unten greift)
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = strtr($s, ['ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'đ' => 'd', 'ł' => 'l', 'ð' => 'd', 'þ' => 'th']);
    // Akzente nur bei lateinischen Buchstaben entfernen (Kana-Dakuten u. Ä. gehören zum Zeichen und bleiben)
    $s = (string)preg_replace_callback('/[\x{00C0}-\x{024F}\x{1E00}-\x{1EFF}]+/u', function ($m) {
        if (class_exists('Normalizer')) { $d = Normalizer::normalize($m[0], Normalizer::FORM_D); return (string)preg_replace('/\p{Mn}+/u', '', is_string($d) ? $d : $m[0]); }
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $m[0]);
        return is_string($t) ? $t : $m[0];
    }, $s);
    $s = (string)preg_replace('/[^\p{L}\p{N}\p{Mn}\p{Mc}]+/u', ' ', $s);
    return trim((string)preg_replace('/\s+/', ' ', $s));
}
function gh_qid_label(int $q): string { return 'Q' . $q; }
function gh_qid_parse($v): int {
    if (is_string($v) && preg_match('/^Q([1-9]\d{0,10})$/', $v, $m)) return (int)$m[1];
    return 0;
}
/** Datum aus Wikidata (xsd:dateTime) → [YYYYMMDD, Genauigkeit (9 Jahr, 11 Tag), Jahr]; unplausibel → [0, 0, 0]. 1. Januar gilt als „nur Jahr“ (Näherung ohne Genauigkeits-Abfrage). */
function gh_parse_date(string $iso): array {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T/', $iso, $m)) return [0, 0, 0];
    [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    if ($y < 1940 || $y > 2100 || !checkdate($mo, $d, $y)) return [0, 0, 0];
    $prec = ($mo === 1 && $d === 1) ? 9 : 11;
    return [$y * 10000 + $mo * 100 + $d, $prec, $y];
}
function gh_date_label(array $g): string {
    $d = (int)($g['rel_date'] ?? 0);
    if ($d <= 0) return 'unbekannt';
    $y = intdiv($d, 10000); $m = intdiv($d % 10000, 100); $t = $d % 100;
    return (int)($g['rel_prec'] ?? 0) === 9 ? (string)$y : sprintf('%02d.%02d.%04d', $t, $m, $y);
}

// ---------------------------------------------------------------- Lesen: Suche, Details, Kalender

function gh_term_name(array $r): string { return (string)($r['name_de'] !== '' ? $r['name_de'] : $r['name_en']); }

/** Filter bereinigen (alles begrenzt, nur Zahlen/Wörter) */
function gh_filter(array $in): array {
    $q = gm_line((string)($in['q'] ?? ''), GH_MAX_Q);
    $year = (int)($in['year'] ?? 0);
    return [
        'q' => $q,
        'platform' => max(0, min(9999999999, (int)($in['platform'] ?? 0))),
        'genre' => max(0, min(9999999999, (int)($in['genre'] ?? 0))),
        'year' => ($year >= 1940 && $year <= 2100) ? $year : 0,
        'solo' => in_array((string)($in['solo'] ?? ''), ['1', '0'], true) ? (string)$in['solo'] : '',
        'sort' => in_array((string)($in['sort'] ?? ''), ['rel', 'new', 'old', 'az'], true) ? (string)$in['sort'] : 'rel',
        'page' => max(1, min(5000, (int)($in['page'] ?? 1))),
    ];
}

/** Suche mit Filtern → ['rows', 'total', 'page', 'pages', 'f'] – nur Prepared Statements, höchstens 5 Suchwörter */
function gh_search(array $in, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $f = gh_filter($in);
    $where = ['g.deleted = 0']; $args = [];
    $words = array_slice(array_values(array_filter(explode(' ', gh_norm($f['q'])), fn($w) => $w !== '')), 0, 5);
    foreach ($words as $w) { $where[] = 'g.norm LIKE ?'; $args[] = '%' . $w . '%'; }
    if ($f['q'] !== '' && !$words) $where[] = '1 = 0';   // nur Sonderzeichen eingegeben → keine Treffer statt „alles“
    foreach (['platform', 'genre'] as $role) if ($f[$role] > 0) { $where[] = 'EXISTS (SELECT 1 FROM game_terms gt WHERE gt.game = g.qid AND gt.role = ? AND gt.term = ?)'; $args[] = $role; $args[] = $f[$role]; }
    if ($f['year'] > 0) { $where[] = 'g.rel_year = ?'; $args[] = $f['year']; }
    if ($f['solo'] === '1') $where[] = 'g.solo = 1';
    elseif ($f['solo'] === '0') $where[] = 'g.multi = 1 AND g.solo = 0';
    $w = implode(' AND ', $where);
    $st = $db->prepare("SELECT COUNT(*) FROM games g WHERE $w"); $st->execute($args);
    $total = (int)$st->fetchColumn();
    $pages = max(1, (int)ceil($total / GH_PAGE_SIZE));
    $page = min($f['page'], $pages);
    $nq = implode(' ', $words);
    $order = ['new' => 'g.rel_date DESC, g.qid DESC', 'old' => 'CASE WHEN g.rel_date = 0 THEN 1 ELSE 0 END, g.rel_date ASC, g.qid ASC', 'az' => 'g.tsort ASC, g.qid ASC'][$f['sort']] ?? null;
    $oargs = [];
    if ($order === null) {   // Relevanz: genau getroffen, Anfang getroffen, Steam-Eintrag vorhanden, neuere zuerst
        $order = 'CASE WHEN g.n_en = ? OR g.n_de = ? THEN 0 WHEN g.n_en LIKE ? OR g.n_de LIKE ? THEN 1 ELSE 2 END, CASE WHEN g.steam_id <> \'\' THEN 0 ELSE 1 END, g.rel_date DESC, g.qid DESC';
        $oargs = [$nq, $nq, $nq . '%', $nq . '%'];
    }
    $st = $db->prepare("SELECT g.* FROM games g WHERE $w ORDER BY $order LIMIT " . GH_PAGE_SIZE . ' OFFSET ' . (($page - 1) * GH_PAGE_SIZE));
    $st->execute(array_merge($args, $oargs));
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $f['page'] = $page;
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'f' => $f];
}

/** Plattformen (je Spiel bis zu $max) für eine Liste von Spielen → [qid => [Name, …]] */
function gh_platforms_for(array $qids, int $max = 3, ?Db $db = null): array {
    $qids = array_values(array_unique(array_filter(array_map('intval', $qids))));
    if (!$qids) return [];
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT gt.game, t.name_de, t.name_en FROM game_terms gt JOIN terms t ON t.id = gt.term WHERE gt.role = \'platform\' AND gt.game IN (' . implode(',', array_fill(0, count($qids), '?')) . ') ORDER BY gt.game, t.id');
    $st->execute($qids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $n = gh_term_name($r); if ($n !== '' && count($out[(int)$r['game']] ?? []) < $max) $out[(int)$r['game']][] = $n; }
    return $out;
}

function gh_game(int $qid, ?Db $db = null): ?array {
    if ($qid <= 0) return null;
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT * FROM games WHERE qid = ? AND deleted = 0');
    $st->execute([$qid]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) return null;
    $g['terms'] = array_fill_keys(array_keys(GH_ROLES), []);
    $st = $db->prepare('SELECT gt.role, t.id, t.name_de, t.name_en FROM game_terms gt JOIN terms t ON t.id = gt.term WHERE gt.game = ? ORDER BY gt.role, t.id');
    $st->execute([$qid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $n = gh_term_name($r); if ($n !== '' && isset($g['terms'][$r['role']])) $g['terms'][$r['role']][(int)$r['id']] = $n; }
    return $g;
}
/** Nur Mehrspieler laut Wikidata? (Hinweis beim Einreichen von Cheats) */
function gh_multi_only(array $g): bool { return (int)$g['multi'] === 1 && (int)$g['solo'] === 0; }

/** Links eines Spiels – alles geprüft; PCGamingWiki nur als Link (deren Inhalte sind NC-lizenziert und werden nicht übernommen) */
function gh_links(array $g): array {
    $l = [];
    $w = (string)$g['website'];
    if ($w !== '' && preg_match('#^https://[^\s<>"\'\\\\]{3,300}$#', $w) && filter_var($w, FILTER_VALIDATE_URL)) $l[] = ['🌐', 'Offizielle Webseite', $w];
    if (preg_match('/^\d{1,10}$/', (string)$g['steam_id'])) $l[] = ['🎮', 'Steam-Store', 'https://store.steampowered.com/app/' . $g['steam_id'] . '/'];
    if (preg_match('/^[a-z0-9_]{1,80}$/', (string)$g['gog_id'])) $l[] = ['🕹', 'GOG', 'https://www.gog.com/game/' . $g['gog_id']];
    if (preg_match('/^[^\s<>"\'\\\\{}|^`]{1,120}$/u', (string)$g['pcgw_id'])) $l[] = ['📖', 'PCGamingWiki (Link, Inhalte dort)', 'https://www.pcgamingwiki.com/wiki/' . rawurlencode((string)$g['pcgw_id'])];
    return $l;
}

/** Kalender: Spiele mit genauem Datum von [heute − $past] bis [heute + $future] → ['upcoming' => [...], 'recent' => [...]] */
function gh_calendar(int $past = 30, int $future = 60, ?int $now = null, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $now = $now ?? time();
    $ymd = fn(int $ts) => (int)date('Ymd', $ts);
    $today = $ymd($now);
    $q = function (string $cond, array $a, string $ord) use ($db) {
        $st = $db->prepare("SELECT qid, title, rel_date, rel_prec FROM games WHERE deleted = 0 AND rel_prec = 11 AND $cond ORDER BY rel_date $ord, qid $ord LIMIT 60");
        $st->execute($a);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    };
    return ['upcoming' => $q('rel_date >= ? AND rel_date <= ?', [$today, $ymd($now + $future * 86400)], 'ASC'), 'recent' => $q('rel_date < ? AND rel_date >= ?', [$today, $ymd($now - $past * 86400)], 'DESC')];
}

/** Auswahllisten (Plattformen/Genres nach Häufigkeit, Jahre) – 1 Stunde zwischengespeichert */
function gh_facets(?Db $db = null, bool $fresh = false): array {
    $f = DATA_DIR . '/cache/gamehub_facets.json';
    if (!$fresh && is_file($f) && time() - filemtime($f) < 3600 && ($j = json_decode((string)file_get_contents($f), true)) && is_array($j)) return $j;
    $db = $db ?: gh_db();
    $top = function (string $role) use ($db) {
        $st = $db->prepare('SELECT t.id, t.name_de, t.name_en, COUNT(*) AS n FROM game_terms gt JOIN terms t ON t.id = gt.term WHERE gt.role = ? GROUP BY t.id, t.name_de, t.name_en ORDER BY n DESC, t.id LIMIT 60');
        $st->execute([$role]);
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (gh_term_name($r) !== '') $o[] = ['id' => (int)$r['id'], 'name' => gh_term_name($r), 'n' => (int)$r['n']];
        usort($o, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return $o;
    };
    $y = $db->query('SELECT MIN(rel_year) AS a, MAX(rel_year) AS b FROM games WHERE rel_year > 0 AND deleted = 0')->fetch(PDO::FETCH_ASSOC) ?: ['a' => 0, 'b' => 0];
    $out = ['platform' => $top('platform'), 'genre' => $top('genre'), 'year_min' => (int)$y['a'], 'year_max' => (int)$y['b'], 'built' => time()];
    @mkdir(DATA_DIR . '/cache', 0755, true);
    @file_put_contents($f, json_encode($out, JSON_UNESCAPED_UNICODE), LOCK_EX);
    return $out;
}
function gh_stats(?Db $db = null): array {
    $db = $db ?: gh_db();
    $one = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
    return ['games' => $one('SELECT COUNT(*) FROM games WHERE deleted = 0'), 'deleted' => $one('SELECT COUNT(*) FROM games WHERE deleted = 1'), 'terms' => $one('SELECT COUNT(*) FROM terms'),
        'news' => $one('SELECT COUNT(*) FROM news'), 'cheats' => $one("SELECT COUNT(*) FROM cheats WHERE status = 'approved'"), 'pending' => $one("SELECT COUNT(*) FROM cheats WHERE status = 'pending'"),
        'maps' => $one("SELECT COUNT(*) FROM maps WHERE status = 'approved'"), 'markers' => $one("SELECT COUNT(*) FROM map_markers WHERE status = 'approved'"),
        'maps_pending' => $one("SELECT COUNT(*) FROM maps WHERE status = 'pending'"), 'markers_pending' => $one("SELECT COUNT(*) FROM map_markers WHERE status = 'pending'")];
}

// ---------------------------------------------------------------- News lesen

function gh_news_latest(int $n = 8, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT * FROM news ORDER BY published DESC, id DESC LIMIT ' . max(1, min(100, $n)));
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_news_for_game(int $qid, int $n = 6, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT n.* FROM news n JOIN news_games ng ON ng.news = n.id WHERE ng.game = ? ORDER BY n.published DESC, n.id DESC LIMIT ' . max(1, min(50, $n)));
    $st->execute([$qid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Nur http(s)-Adressen ohne Leer-/Steuerzeichen als Link zulassen */
function gh_safe_url(string $u): string {
    $u = trim($u);
    return (strlen($u) <= 600 && preg_match('#^https?://[^\s<>"\'\\\\\x00-\x1F]+$#i', $u) && filter_var($u, FILTER_VALIDATE_URL)) ? $u : '';
}

// ---------------------------------------------------------------- Merkliste

function gh_watching(int $uid, int $qid, ?Db $db = null): bool {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT 1 FROM watch WHERE uid = ? AND game = ?'); $st->execute([$uid, $qid]);
    return (bool)$st->fetchColumn();
}
/** Merken/Entmerken → true = jetzt gemerkt */
function gh_watch_toggle(?array $u, int $qid, ?Db $db = null): bool {
    $u = gm_require_user($u);
    $db = $db ?: gh_db();
    if (!gh_game($qid, $db)) throw new GhRule('Spiel nicht gefunden.');
    gm_rate('ghwatch', (int)$u['id'], 30);
    $uid = (int)$u['id'];
    if (gh_watching($uid, $qid, $db)) { $db->prepare('DELETE FROM watch WHERE uid = ? AND game = ?')->execute([$uid, $qid]); return false; }
    $st = $db->prepare('SELECT COUNT(*) FROM watch WHERE uid = ?'); $st->execute([$uid]);
    if ((int)$st->fetchColumn() >= GH_WATCH_MAX) throw new GhRule('Die Merkliste ist voll (höchstens ' . GH_WATCH_MAX . ' Spiele).');
    $db->prepare('INSERT OR IGNORE INTO watch (uid, game, created) VALUES (?, ?, ?)')->execute([$uid, $qid, time()]);
    return true;
}
function gh_watch_list(int $uid, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT g.qid, g.title, g.rel_date, g.rel_prec FROM watch w JOIN games g ON g.qid = w.game WHERE w.uid = ? AND g.deleted = 0 ORDER BY CASE WHEN g.rel_date = 0 THEN 1 ELSE 0 END, g.rel_date DESC LIMIT ' . GH_WATCH_MAX);
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** Merkliste: kommende Termine (ab heute) und News zu gemerkten Spielen */
function gh_watch_overview(int $uid, ?int $now = null, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $today = (int)date('Ymd', $now ?? time());
    $list = gh_watch_list($uid, $db);
    $up = array_values(array_filter($list, fn($g) => (int)$g['rel_date'] >= $today && (int)$g['rel_prec'] === 11));
    usort($up, fn($a, $b) => (int)$a['rel_date'] <=> (int)$b['rel_date']);
    $st = $db->prepare('SELECT DISTINCT n.* FROM news n JOIN news_games ng ON ng.news = n.id JOIN watch w ON w.game = ng.game WHERE w.uid = ? ORDER BY n.published DESC, n.id DESC LIMIT 8');
    $st->execute([$uid]);
    return ['list' => $list, 'upcoming' => array_slice($up, 0, 8), 'news' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

// ---------------------------------------------------------------- Cheats & Codes

/** Die festen Regeln (stehen auch im Einreich-Formular) */
const GH_CHEAT_RULES = [
    'Nur Einzelspieler bzw. Offline: Cheatcodes, Konsolenbefehle, Tipps und Geheimnisse.',
    'Verboten: Cheats für Online- oder Mehrspieler-Modi, Umgehung von Anti-Cheat, Hacks oder Mods für Online-Spiele.',
    'Verboten: Downloads, Trainer, Programme (EXE), Links jeder Art sowie Kauf- oder Gold-Seiten.',
    'Nur Text – keine Links und keine Bilder. Jeder Beitrag wird vor der Veröffentlichung von der Moderation geprüft.',
];
/** Wörter/Muster, die nie in einen Beitrag gehören (Download-, Online-Cheat- und Handels-Angebote) */
const GH_CHEAT_BANNED = '/\b(trainer|aimbot|wallhack|triggerbot|spoofer|hwid|injector|inject(?:ion)?|bypass|undetected|anti-?cheat|easy ?anti|battleye|vac ban|unban|download|herunterladen|exe|dll|msi|apk|zip|rar|7z|torrent|crack(?:ed)?|keygen|serial key|gold kaufen|kaufen|verkaufen|buy|sell|shop|boosting?|elo|rank boost|coins? kaufen|hack tool|generator)\b/iu';

/** Enthält der (kleingeschriebene, einzeilige) Text eine Web-/Mailadresse, einen Link oder eine Einladung? */
function gh_text_has_link(string $flat): bool {
    $tld = 'com|net|org|de|eu|io|gg|tv|ru|cn|xyz|info|biz|me|co|to|ly|cc|app|dev|top|site|online|shop|store|link|click|club|live|pro|vip|fun|ws|su|ua|fr|uk|us|ch|at|nl|pl|it|es|jp|kr|br';
    return (bool)preg_match('~(?:[a-z][a-z0-9+.-]{1,12}:/?/|\bwww\.|//[a-z0-9]|\]\(|\bhxxp|\bdiscord\.gg|\bt\.me/|@[a-z0-9_]+\.(?:' . $tld . ')\b|\b[a-z0-9][a-z0-9-]*(?:\.[a-z0-9-]+)*\.(?:' . $tld . ')(?:/|\b))~iu', $flat);
}

/** Text eines Beitrags prüfen: Länge, keine Adressen/Links, keine verbotenen Begriffe → bereinigter Text; wirft GhRule */
function gh_cheat_text(string $s, int $min, int $max, string $what, bool $multiline): string
{
    $s = $multiline ? gm_text($s, $max + 1) : gm_line($s, $max + 1);
    if (mb_strlen($s) < $min) throw new GhRule($what . ' ist zu kurz (mindestens ' . $min . ' Zeichen).');
    if (mb_strlen($s) > $max) throw new GhRule($what . ' ist zu lang (höchstens ' . $max . ' Zeichen).');
    $flat = mb_strtolower((string)preg_replace('/\s+/u', ' ', $s));
    if (gh_text_has_link($flat))
        throw new GhRule($what . ': Links und Webadressen sind nicht erlaubt – bitte nur den Text selbst.');
    if (preg_match(GH_CHEAT_BANNED, $flat)) throw new GhRule($what . ' enthält einen Begriff, der gegen die Regeln verstößt (keine Downloads, Trainer, Online-/Anti-Cheat-Umgehung, Kauf- oder Handelsangebote).');
    return $s;
}

function gh_cheat(int $id, ?Db $db = null): ?array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT c.*, g.title AS game_title FROM cheats c LEFT JOIN games g ON g.qid = c.game WHERE c.id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** Cheat einreichen (angemeldet, Regeln, Bremse, Tageslimit) → ID. Landet immer als „pending“. */
function gh_cheat_submit(?array $u, int $qid, array $in, ?Db $db = null): int {
    $u = gm_require_user($u);
    if (($why = gh_pause_reason()) !== '') throw new GhRule($why);
    $db = $db ?: gh_db();
    $g = gh_game($qid, $db);
    if (!$g) throw new GhRule('Spiel nicht gefunden.');
    if (empty($in['offline'])) throw new GhRule('Bitte bestätigen, dass der Beitrag nur für den Einzelspieler-/Offline-Modus gilt.');
    $kind = (string)($in['kind'] ?? '');
    if (!isset(GH_CHEAT_KINDS[$kind])) throw new GhRule('Bitte die Art des Beitrags wählen.');
    $title = gh_cheat_text((string)($in['title'] ?? ''), 3, GH_CHEAT_TITLE_MAX, 'Der Titel', false);
    $body = gh_cheat_text((string)($in['body'] ?? ''), 3, GH_CHEAT_BODY_MAX, 'Der Text', true);
    $platform = gm_line((string)($in['platform'] ?? ''), 40);
    $version = gm_line((string)($in['version'] ?? ''), 40);
    foreach (['Die Plattform' => $platform, 'Die Version' => $version] as $k => $v) if ($v !== '') gh_cheat_text($v, 1, 40, $k, false);   // gleiche Regeln (keine Adressen, keine verbotenen Begriffe)
    $uid = (int)$u['id'];
    gm_rate('ghcheat', $uid, 3);
    $st = $db->prepare('SELECT COUNT(*) FROM cheats WHERE author = ? AND created > ?'); $st->execute([$uid, time() - 86400]);
    if ((int)$st->fetchColumn() >= GH_CHEAT_PER_DAY) throw new GhRule('Heute schon ' . GH_CHEAT_PER_DAY . ' Beiträge eingereicht – bitte morgen weiter.');
    $st = $db->prepare('SELECT 1 FROM cheats WHERE author = ? AND game = ? AND title = ? AND body = ?'); $st->execute([$uid, $qid, $title, $body]);
    if ($st->fetchColumn()) throw new GhRule('Diesen Beitrag hast du schon eingereicht.');
    $db->prepare('INSERT INTO cheats (game, platform, kind, title, body, version, author, status, created) VALUES (?, ?, ?, ?, ?, ?, ?, \'pending\', ?)')
       ->execute([$qid, $platform, $kind, $title, $body, $version, $uid, time()]);
    $id = (int)$db->lastInsertId();
    audit('GhostGames: Beitrag eingereicht', '#' . $id . ' · ' . gh_qid_label($qid) . ' · ' . GH_CHEAT_KINDS[$kind], 'info', $u);
    return $id;
}

/** Freigeben oder ablehnen (nur Moderation) */
function gh_cheat_moderate(?array $u, int $id, string $decision, string $note = '', ?Db $db = null): void {
    $u = gm_require_user($u);
    if (!gh_is_moderator($u)) {
        audit('Aktion verweigert', 'Fehlendes Recht: gamehub.moderate (GhostGames)', 'warn', $u);
        throw new GhRule('Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS['gamehub.moderate'][0] ?? 'gamehub.moderate') . '“.');
    }
    if (!in_array($decision, ['approve', 'reject'], true)) throw new GhRule('Unbekannte Entscheidung.');
    $db = $db ?: gh_db();
    $c = gh_cheat($id, $db);
    if (!$c) throw new GhRule('Beitrag nicht gefunden.');
    $note = gm_line($note, 300);
    if ($decision === 'reject' && mb_strlen($note) < 3) throw new GhRule('Bitte kurz den Grund der Ablehnung angeben.');
    if ($decision === 'approve') {   // vor der Freigabe noch einmal gegen die Regeln prüfen (Regeln können strenger geworden sein)
        try { gh_cheat_text((string)$c['title'], 1, GH_CHEAT_TITLE_MAX, 'Der Titel', false); gh_cheat_text((string)$c['body'], 1, GH_CHEAT_BODY_MAX, 'Der Text', true); }
        catch (GhRule $e) { throw new GhRule('Kann nicht freigegeben werden: ' . $e->getMessage()); }
    }
    $db->prepare('UPDATE cheats SET status = ?, reviewed_by = ?, reviewed = ?, note = ?, reports = 0 WHERE id = ?')
       ->execute([$decision === 'approve' ? 'approved' : 'rejected', (int)$u['id'], time(), $note, $id]);
    $db->prepare('DELETE FROM cheat_reports WHERE cheat = ?')->execute([$id]);   // Meldungen sind mit der Entscheidung erledigt (der Verlauf steht im Protokoll)
    audit('GhostGames: Beitrag ' . ($decision === 'approve' ? 'freigegeben' : 'abgelehnt'), '#' . $id . ' · ' . gh_qid_label((int)$c['game']) . ($note !== '' ? ' · ' . $note : ''), $decision === 'approve' ? 'info' : 'warn', $u);
}

/** Meldung eines freigegebenen Beitrags; ab GH_REPORT_LIMIT Meldungen geht er automatisch zurück in die Warteschlange */
function gh_cheat_report(?array $u, int $id, string $reason, ?Db $db = null): void {
    $u = gm_require_user($u);
    if (($why = gh_pause_reason()) !== '') throw new GhRule($why);
    $db = $db ?: gh_db();
    $c = gh_cheat($id, $db);
    if (!$c || $c['status'] !== 'approved') throw new GhRule('Beitrag nicht gefunden.');
    if ((int)$c['author'] === (int)$u['id']) throw new GhRule('Eigene Beiträge kannst du nicht melden – du kannst sie der Moderation nennen.');
    $reason = gm_line($reason, 300);
    if (mb_strlen($reason) < 3) throw new GhRule('Bitte kurz den Grund angeben.');
    gm_rate('ghreport', (int)$u['id'], 5);
    $ins = $db->prepare('INSERT OR IGNORE INTO cheat_reports (cheat, uid, reason, created) VALUES (?, ?, ?, ?)');
    $ins->execute([$id, (int)$u['id'], $reason, time()]);
    if ($ins->rowCount() < 1) return;   // dieselbe Person hat schon gemeldet – zählt und wird protokolliert nur einmal
    $st = $db->prepare('SELECT COUNT(*) FROM cheat_reports WHERE cheat = ?'); $st->execute([$id]);
    $n = (int)$st->fetchColumn();
    $db->prepare('UPDATE cheats SET reports = ? WHERE id = ?')->execute([$n, $id]);
    audit('GhostGames: Beitrag gemeldet', '#' . $id . ' · ' . $reason, 'warn', $u);
    if ($n >= GH_REPORT_LIMIT) {
        $db->prepare("UPDATE cheats SET status = 'pending', note = ? WHERE id = ? AND status = 'approved'")->execute(['Automatisch zurück in die Prüfung (' . $n . ' Meldungen)', $id]);
        audit('GhostGames: Beitrag zurück in die Warteschlange', '#' . $id . ' (' . $n . ' Meldungen)', 'warn', $u);
    }
}

/** „Funktioniert“ / „funktioniert nicht“ – eine Stimme je Konto, nicht für eigene Beiträge */
function gh_cheat_vote(?array $u, int $id, bool $works, ?Db $db = null): void {
    $u = gm_require_user($u);
    if (($why = gh_pause_reason()) !== '') throw new GhRule($why);
    $db = $db ?: gh_db();
    $c = gh_cheat($id, $db);
    if (!$c || $c['status'] !== 'approved') throw new GhRule('Beitrag nicht gefunden.');
    if ((int)$c['author'] === (int)$u['id']) throw new GhRule('Für eigene Beiträge kannst du nicht abstimmen.');
    gm_rate('ghvote', (int)$u['id'], 20);
    $db->prepare('INSERT INTO cheat_votes (cheat, uid, vote, created) VALUES (?, ?, ?, ?) ON CONFLICT(cheat, uid) DO UPDATE SET vote = excluded.vote, created = excluded.created')
       ->execute([$id, (int)$u['id'], $works ? 1 : 0, time()]);
    $st = $db->prepare('SELECT SUM(CASE WHEN vote = 1 THEN 1 ELSE 0 END) AS y, SUM(CASE WHEN vote = 0 THEN 1 ELSE 0 END) AS n FROM cheat_votes WHERE cheat = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['y' => 0, 'n' => 0];
    $db->prepare('UPDATE cheats SET v_yes = ?, v_no = ? WHERE id = ?')->execute([(int)$r['y'], (int)$r['n'], $id]);
}
function gh_cheat_my_vote(int $uid, int $id, ?Db $db = null): ?bool {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT vote FROM cheat_votes WHERE cheat = ? AND uid = ?'); $st->execute([$id, $uid]);
    $v = $st->fetchColumn();
    return $v === false ? null : ((int)$v === 1);
}
/** Öffentlich sichtbar: nur „approved“ */
function gh_cheats_for_game(int $qid, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT * FROM cheats WHERE game = ? AND status = 'approved' ORDER BY (v_yes - v_no) DESC, id DESC LIMIT 100");
    $st->execute([$qid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_cheats_latest(int $n = 6, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT c.id, c.game, c.title, c.kind, c.created, g.title AS game_title FROM cheats c JOIN games g ON g.qid = c.game WHERE c.status = 'approved' AND g.deleted = 0 ORDER BY c.reviewed DESC, c.id DESC LIMIT " . max(1, min(50, $n)));
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_cheat_queue(?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare("SELECT c.*, g.title AS game_title FROM cheats c LEFT JOIN games g ON g.qid = c.game WHERE c.status = 'pending' ORDER BY c.created ASC LIMIT 200");
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_cheats_mine(int $uid, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT c.*, g.title AS game_title FROM cheats c LEFT JOIN games g ON g.qid = c.game WHERE c.author = ? ORDER BY c.id DESC LIMIT 50');
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gh_cheat_reports_of(int $id, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $st = $db->prepare('SELECT * FROM cheat_reports WHERE cheat = ? ORDER BY created DESC LIMIT 20'); $st->execute([$id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Datenschutz: Export und Löschen (Konto)

/** Alle eigenen Game-Hub-Daten eines Kontos (Datenexport „Meine Daten“) */
function gh_export_user(int $uid, ?Db $db = null): array {
    $db = $db ?: gh_db();
    $q = function (string $sql) use ($db, $uid) { $st = $db->prepare($sql); $st->execute([$uid]); return $st->fetchAll(PDO::FETCH_ASSOC); };
    require_once __DIR__ . '/gamehub_maps.php';
    return [
        'maps' => gh_maps_export_user($uid, $db),   // Karten, Marker, Fortschritts-Häkchen (Phase 2)
        'watchlist' => $q('SELECT w.game AS wikidata_id, g.title, w.created FROM watch w LEFT JOIN games g ON g.qid = w.game WHERE w.uid = ? ORDER BY w.created'),
        'cheats' => $q('SELECT id, game AS wikidata_id, platform, kind, title, body, version, status, created, note FROM cheats WHERE author = ? ORDER BY id'),
        'votes' => $q('SELECT cheat, vote, created FROM cheat_votes WHERE uid = ? ORDER BY created'),
        'reports' => $q('SELECT cheat, reason, created FROM cheat_reports WHERE uid = ? ORDER BY created'),
    ];
}
/** Konto gelöscht: Merkliste, Stimmen und Meldungen weg; wartende/abgelehnte Beiträge weg; freigegebene bleiben ohne Namen (Konto 0 = „Gelöschtes Konto“) */
function gh_delete_user(int $uid, ?Db $db = null): void {
    if ($uid <= 0) return;
    $db = $db ?: gh_db();
    require_once __DIR__ . '/gamehub_maps.php';
    gh_maps_delete_user($uid, $db);
    $st = $db->prepare('SELECT DISTINCT cheat FROM cheat_votes WHERE uid = ?'); $st->execute([$uid]); $voted = $st->fetchAll(PDO::FETCH_COLUMN);
    $st = $db->prepare('SELECT DISTINCT cheat FROM cheat_reports WHERE uid = ?'); $st->execute([$uid]); $reported = $st->fetchAll(PDO::FETCH_COLUMN);
    foreach (['DELETE FROM watch WHERE uid = ?', 'DELETE FROM cheat_votes WHERE uid = ?', 'DELETE FROM cheat_reports WHERE uid = ?',
              "DELETE FROM cheats WHERE author = ? AND status <> 'approved'", 'UPDATE cheats SET author = 0 WHERE author = ?'] as $sql) $db->prepare($sql)->execute([$uid]);
    foreach ($voted as $id) {   // Zähler neu berechnen (die Stimmen dieses Kontos zählen nicht mehr)
        $st = $db->prepare('SELECT SUM(CASE WHEN vote = 1 THEN 1 ELSE 0 END) AS y, SUM(CASE WHEN vote = 0 THEN 1 ELSE 0 END) AS n FROM cheat_votes WHERE cheat = ?'); $st->execute([(int)$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $db->prepare('UPDATE cheats SET v_yes = ?, v_no = ? WHERE id = ?')->execute([(int)($r['y'] ?? 0), (int)($r['n'] ?? 0), (int)$id]);
    }
    foreach ($reported as $id) {
        $st = $db->prepare('SELECT COUNT(*) FROM cheat_reports WHERE cheat = ?'); $st->execute([(int)$id]);
        $db->prepare('UPDATE cheats SET reports = ? WHERE id = ?')->execute([(int)$st->fetchColumn(), (int)$id]);
    }
}

// ---------------------------------------------------------------- Bilder: Platzhalter und optionale Steam-Titelbilder (Server holt, Besucher nie)

/** Initialen (bis 2 Zeichen) aus dem Titel */
function gh_initials(string $title): string {
    $w = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $title) ?: [], fn($x) => $x !== ''));
    if (!$w) return '?';
    $a = mb_strtoupper(mb_substr($w[0], 0, 1));
    return count($w) > 1 ? $a . mb_strtoupper(mb_substr($w[1], 0, 1)) : $a . mb_strtolower(mb_substr($w[0], 1, 1));
}
function gh_hue(int $qid): int { return $qid % 12; }
/** Platzhalter als HTML (Farbe über die Klasse gh-h0…gh-h11 – keine Inline-Stile); das <img> nur, wenn irgendeine Bildquelle in Frage kommt, die Initialen bleiben als Rückfall darunter */
function gh_cover_html(array $g, string $cls = ''): string {
    $q = (int)$g['qid'];
    $img = gh_cover_possible($g)
        ? '<img src="gamehub.php?cover=' . $q . '" alt="" loading="lazy" decoding="async" width="460" height="215">' : '';
    return '<div class="gh-cover gh-h' . gh_hue($q) . ($cls !== '' ? ' ' . e($cls) : '') . '" aria-hidden="true"><span data-no-i18n>' . e(gh_initials((string)$g['title'])) . '</span>' . $img . '</div>';
}
function gh_cover_dir(): string {
    $d = DATA_DIR . '/uploads/gamehub/covers';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    $h = dirname($d) . '/.htaccess';
    if (!is_file($h)) @file_put_contents($h, "Require all denied\n");
    return $d;
}
/** Platzhalter als SVG (wenn kein Bild vorliegt) */
function gh_cover_svg(array $g): string {
    $hues = [190, 215, 250, 280, 320, 350, 20, 45, 90, 140, 165, 200];
    $h = $hues[gh_hue((int)$g['qid'])];
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 460 215" width="460" height="215"><defs><linearGradient id="a" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="hsl(' . $h . ',45%,24%)"/><stop offset="1" stop-color="hsl(' . (($h + 40) % 360) . ',50%,13%)"/></linearGradient></defs>'
        . '<rect width="460" height="215" fill="url(#a)"/><text x="230" y="125" text-anchor="middle" font-family="sans-serif" font-size="72" font-weight="700" fill="#fff" fill-opacity=".85">' . e(gh_initials((string)$g['title'])) . '</text></svg>';
}
/** Steam-Titelbild holen (unverändertes Verhalten): JPEG 100–1200 × 50–700, höchstens 1 MB; false = Fehlschlag (wird 7 Tage nicht wiederholt) */
function gh_cover_fetch_steam(string $app, string $f): bool {
    $r = net_fetch('https://cdn.akamai.steamstatic.com/steam/apps/' . $app . '/header.jpg', ['max' => 1048576, 'timeout' => 10, 'redirects' => 0, 'agent' => GH_UA,
        'headers' => ['Accept: image/jpeg'], 'host_ok' => fn($h) => $h === 'cdn.akamai.steamstatic.com']);
    $ok = (int)$r['code'] === 200 && $r['type'] === 'image/jpeg' && strlen((string)$r['body']) > 500;
    if ($ok) { $info = @getimagesizefromstring((string)$r['body']); $ok = $info && $info[2] === IMAGETYPE_JPEG && $info[0] >= 100 && $info[0] <= 1200 && $info[1] >= 50 && $info[1] <= 700; }
    if (!$ok) return false;
    @file_put_contents($f, $r['body'], LOCK_EX);
    return true;
}
/**
 * Titelbild ausliefern, erste Quelle gewinnt: 1. Upload der Moderation (eigener Server), 2. GOG, 3. Steam, 4. Wikimedia Commons (GOG/Steam/Commons nur mit eigenem Schalter,
 * der Server holt jedes Bild einmal und liefert es selbst aus), 5. Platzhalter-SVG. Der Besucher spricht immer nur mit dieser Seite.
 * Höchstens 40 neue Abrufe je Stunde (alle Quellen zusammen); Fehlschläge werden 7 Tage (vorübergehende Fehler: 1 Stunde) nicht wiederholt.
 * @return array [Content-Type, Inhalt, Cache-Sekunden]
 */
function gh_cover_response(int $qid, ?Db $db = null): array {
    $g = gh_game($qid, $db);
    if (!$g) return ['image/svg+xml', gh_cover_svg(['qid' => $qid, 'title' => '?']), 60];
    $svg = ['image/svg+xml', gh_cover_svg($g), 3600];
    if (gh_cover_up_exists($qid)) return ['image/jpeg', (string)file_get_contents(gh_cover_up_file($qid)), 3600];
    $dir = gh_cover_dir();   // legt Ordner und .htaccess an
    foreach (gh_cover_sources($g) as $s) {
        if (is_file($s['file'])) return ['image/jpeg', (string)file_get_contents($s['file']), 86400 * 7];
        if (gh_cover_none_active($s['none'])) continue;
        if ($s['kind'] === 'steam') {
            if (!gh_cover_budget_take()) return $svg;
            if (gh_cover_fetch_steam($s['id'], $s['file'])) return ['image/jpeg', (string)file_get_contents($s['file']), 86400 * 7];
            @file_put_contents($s['none'], (string)time());
            continue;
        }
        [$jpg, $err] = $s['kind'] === 'gog' ? gh_cover_fetch_gog($s['id']) : gh_cover_fetch_commons($s['id']);
        if ($err === 'budget') return $svg;
        if ($jpg !== null && gh_cover_write($s['file'], $jpg)) return ['image/jpeg', $jpg, 86400 * 7];
        gh_cover_none_set($s['none'], $err === 'transient' ? 3600 : 7 * 86400);
    }
    return $svg;
}
