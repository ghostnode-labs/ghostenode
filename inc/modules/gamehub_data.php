<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 GhostGames – Datenquellen (nur serverseitig, nie im Browser der Besuchenden):
 *   1. Wikidata (CC0) per SPARQL: erst alle Spiele-IDs mit Änderungsdatum auflisten, dann in Blöcken (VALUES) Einzelheiten holen.
 *      Beim zweiten Lauf werden nur neue oder geänderte Spiele neu geladen. Verschwundene Einträge werden nur als „deleted“ markiert.
 *   2. News: RSS/Atom-Feeds (nur Titel, Kurztext, Link, Datum – nie der Volltext), sicher geparst, mit Titel-Zuordnung zu Spielen.
 *   3. Gratis-Spiele: GamerPower-API (1 Stunde zwischengespeichert; Quelle wird auf der Seite genannt).
 * Alle Abrufe laufen über net_fetch() (SSRF-Schutz, Größen-/Zeitgrenzen). Tests: $GLOBALS['__net_http'] + $GLOBALS['__net_resolve'] (inc/core/netguard.php),
 * $GLOBALS['__gh_nosleep'] = true schaltet die Pausen aus. Studiert (nur Ideen): Wikidata Query Service – User-Agent-Richtlinie, VALUES-Abfragen, schema:dateModified.
 */
require_once __DIR__ . '/gamehub.php';

const GH_WD_ENDPOINT = 'https://query.wikidata.org/sparql';
const GH_GP_URL = 'https://www.gamerpower.com/api/giveaways?type=game';
const GH_ENUM_PAGE = 40000;     // IDs je Listen-Abfrage
const GH_BATCH = 500;           // Spiele je Detail-Abfrage
const GH_LABEL_BATCH = 300;
const GH_NEWS_KEEP_DAYS = 180;
const GH_NEWS_KEEP_MIN = 300;
const GH_NEWS_MAX_ITEMS = 60;   // je Feed und Abruf
const GH_FEED_MAX_BYTES = 4194304;

function gh_sleep(float $s): void { if ($s > 0 && empty($GLOBALS['__gh_nosleep'])) usleep((int)($s * 1000000)); }

// ---------------------------------------------------------------- Wikidata

/** Eine SPARQL-Abfrage (POST) → Ergebniszeilen. Wiederholt bei 429/5xx/Netzfehlern (3 Wiederholungen, Wartezeit wächst, Retry-After wird beachtet). */
function gh_sparql(string $query, int $tries = 4): array {
    $last = '';
    for ($i = 0; $i < $tries; $i++) {
        if ($i > 0) gh_sleep(min(120, 5 * (3 ** ($i - 1))));
        $r = net_fetch(GH_WD_ENDPOINT, ['method' => 'POST', 'body' => http_build_query(['query' => $query, 'format' => 'json']), 'timeout' => 90, 'connect' => 10, 'max' => 33554432, 'redirects' => 0, 'agent' => GH_UA,
            'headers' => ['Accept: application/sparql-results+json', 'Content-Type: application/x-www-form-urlencoded']]);
        $code = (int)$r['code'];
        if ($code === 200) {
            $j = json_decode((string)$r['body'], true);
            if (is_array($j) && isset($j['results']['bindings']) && is_array($j['results']['bindings'])) return $j['results']['bindings'];
            $last = 'Antwort ist kein SPARQL-JSON'; continue;
        }
        if ($code === 429) { $wait = (int)($r['headers']['retry-after'] ?? 30); gh_sleep(max(1, min(120, $wait))); $last = 'HTTP 429 (zu viele Abfragen)'; continue; }
        if ($code >= 500 || $code === 0) { $last = $code === 0 ? ('Netzfehler: ' . ($r['error'] ?? '')) : 'HTTP ' . $code; continue; }
        throw new GhError('Wikidata: HTTP ' . $code . ' – ' . mb_substr(trim((string)preg_replace('/\s+/', ' ', strip_tags((string)$r['body']))), 0, 160));
    }
    throw new GhError('Wikidata antwortet nicht: ' . $last);
}
function gh_wd_val(array $row, string $k): string { return isset($row[$k]['value']) && is_string($row[$k]['value']) ? $row[$k]['value'] : ''; }
function gh_wd_qid(string $uri): int { return preg_match('~/entity/Q([1-9]\d{0,10})$~', $uri, $m) ? (int)$m[1] : 0; }
/** VALUES-Liste (nur Zahlen – keine Eingabe von außen im Abfragetext) */
function gh_wd_values(array $ids): string { return implode(' ', array_map(fn($q) => 'wd:Q' . (int)$q, $ids)); }

/** Alle Spiele (Instanz von Videospiel) mit Änderungsdatum → [qid => Zeitstempel] (in Seiten, stabil nach ?g sortiert) */
function gh_wd_enumerate(int $page = GH_ENUM_PAGE, int $limit = 0): array {
    $out = [];
    for ($off = 0; ; $off += $page) {
        $rows = gh_sparql('SELECT ?g ?m WHERE { ?g wdt:P31 wd:Q7889 ; schema:dateModified ?m } ORDER BY ?g LIMIT ' . (int)$page . ' OFFSET ' . (int)$off);
        foreach ($rows as $r) {
            $q = gh_wd_qid(gh_wd_val($r, 'g'));
            if ($q > 0) $out[$q] = (int)strtotime(gh_wd_val($r, 'm'));
        }
        if (count($rows) < $page || ($limit > 0 && count($out) >= $limit)) break;
        gh_sleep(1.5);
    }
    ksort($out);
    return $limit > 0 ? array_slice($out, 0, $limit, true) : $out;
}
/** Grunddaten eines Blocks → [qid => [de, en, date, steam, gog, pcgw, site, img]] (img = Wikidata P18/P154: Bild bzw. Logo auf Wikimedia Commons) */
function gh_wd_main(array $ids): array {
    $q = 'SELECT ?g (MIN(?d) AS ?date) (SAMPLE(?lde) AS ?de) (SAMPLE(?len) AS ?en) (SAMPLE(?steam) AS ?steam) (SAMPLE(?gog) AS ?gog) (SAMPLE(?pcgw) AS ?pcgw) (SAMPLE(?site) AS ?site) (SAMPLE(?img) AS ?img) WHERE { VALUES ?g { ' . gh_wd_values($ids) . ' } '
        . 'OPTIONAL { ?g wdt:P577 ?d } OPTIONAL { ?g rdfs:label ?lde . FILTER(LANG(?lde) = "de") } OPTIONAL { ?g rdfs:label ?len . FILTER(LANG(?len) = "en") } '
        . 'OPTIONAL { ?g wdt:P1733 ?steam } OPTIONAL { ?g wdt:P2725 ?gog } OPTIONAL { ?g wdt:P6337 ?pcgw } OPTIONAL { ?g wdt:P856 ?site } OPTIONAL { ?g wdt:P18 ?i18 } OPTIONAL { ?g wdt:P154 ?i154 } BIND(COALESCE(?i18, ?i154) AS ?img) } GROUP BY ?g';
    $out = [];
    foreach (gh_sparql($q) as $r) {
        $id = gh_wd_qid(gh_wd_val($r, 'g'));
        if ($id > 0) $out[$id] = ['de' => gh_wd_val($r, 'de'), 'en' => gh_wd_val($r, 'en'), 'date' => gh_wd_val($r, 'date'), 'steam' => gh_wd_val($r, 'steam'), 'gog' => gh_wd_val($r, 'gog'),
            'pcgw' => gh_wd_val($r, 'pcgw'), 'site' => gh_wd_val($r, 'site'), 'img' => gh_wd_val($r, 'img')];
    }
    return $out;
}
/** Verknüpfungen eines Blocks → [qid => [rolle => [termId, …]]] */
function gh_wd_rel(array $ids): array {
    $parts = [];
    foreach (GH_PROPS as $role => $p) $parts[] = '{ ?g wdt:' . $p . ' ?v . BIND("' . $role . '" AS ?r) }';
    $out = [];
    foreach (gh_sparql('SELECT DISTINCT ?g ?r ?v WHERE { VALUES ?g { ' . gh_wd_values($ids) . ' } ' . implode(' UNION ', $parts) . ' }') as $r) {
        $g = gh_wd_qid(gh_wd_val($r, 'g')); $t = gh_wd_qid(gh_wd_val($r, 'v')); $role = gh_wd_val($r, 'r');
        if ($g > 0 && $t > 0 && isset(GH_PROPS[$role])) $out[$g][$role][$t] = $t;
    }
    return $out;
}
/** Namen (de/en) von Begriffen → [id => [de, en]] */
function gh_wd_labels(array $ids): array {
    $out = [];
    foreach (array_chunk(array_values(array_unique($ids)), GH_LABEL_BATCH) as $chunk) {
        foreach (gh_sparql('SELECT ?t ?l WHERE { VALUES ?t { ' . gh_wd_values($chunk) . ' } ?t rdfs:label ?l . FILTER(LANG(?l) IN ("de", "en")) }') as $r) {
            $t = gh_wd_qid(gh_wd_val($r, 't')); $lang = (string)($r['l']['xml:lang'] ?? '');
            if ($t > 0 && ($lang === 'de' || $lang === 'en')) $out[$t][$lang] = mb_substr(gm_line(gh_wd_val($r, 'l'), 120), 0, 120);
        }
        gh_sleep(0.5);
    }
    return $out;
}
/** Einzel-/Mehrspieler-Kennzeichen aus den Spielmodus-Begriffen: Schnellweg über die Wikidata-Nummern, sonst über den Namen */
function gh_mode_flags(array $modeIds, array $names): array {
    $solo = 0; $multi = 0;
    foreach ($modeIds as $id) {
        $n = mb_strtolower(($names[$id]['en'] ?? '') . ' ' . ($names[$id]['de'] ?? ''));
        if ($id === GH_Q_SOLO || preg_match('/single.?player|einzelspieler/u', $n)) $solo = 1;
        if ($id === GH_Q_MULTI || preg_match('/multi.?player|mehrspieler|co-?op|koop|massively|\bmmo|two.?player|zwei.?spieler|hot.?seat|player versus player|\bpvp\b|local area network|online game|online-spiel/u', $n)) $multi = 1;
    }
    return [$solo, $multi];
}

/** Wikidata „adult video game“ (Q3362070): der GhostGames zeigt keine 18+-Spiele – solche Spiele werden beim Import übersprungen */
const GH_ADULT_GENRE_IDS = [3362070];
/** Hat das Spiel ein 18+-Genre (Nummer oder Name des Begriffs, de/en)? Dann kommt es nie in die Datenbank (nur ein unsichtbarer Platzhalter). */
function gh_adult_genre(array $genreIds, array $names): bool {
    foreach ($genreIds as $id) {
        if (in_array((int)$id, GH_ADULT_GENRE_IDS, true)) return true;
        $n = mb_strtolower(($names[$id]['en'] ?? '') . ' ' . ($names[$id]['de'] ?? ''));
        if (preg_match('/\b(adult|erotic|eroge|hentai|porn\w*|nsfw)\b|erwachsene|erotik|pornogra|\bsex(?:ual)?\b/u', $n)) return true;
    }
    return false;
}

/** Ein Block: laden (3 Abfragen) und in EINER Transaktion schreiben. Wirft GhError, ohne etwas zu verändern. @return int geschriebene Spiele */
function gh_import_batch(array $ids, array $mods, int $runId, ?Db $db = null): int {
    $db = $db ?: gh_db();
    $main = gh_wd_main($ids);
    $rel = gh_wd_rel($ids);
    $need = [];
    foreach ($rel as $g => $roles) foreach ($roles as $role => $ts) foreach ($ts as $t) $need[$t] = GH_KIND_OF_ROLE[$role];
    // nur Begriffe nachladen, die fehlen oder älter als 90 Tage sind
    $have = [];
    foreach (array_chunk(array_keys($need), 500) as $chunk) {
        $st = $db->prepare('SELECT id FROM terms WHERE updated > ? AND id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $st->execute(array_merge([time() - 90 * 86400], $chunk));
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $have[(int)$id] = 1;
    }
    $labels = gh_wd_labels(array_values(array_diff(array_keys($need), array_keys($have))));
    $now = time(); $n = 0;
    $db->beginTransaction();
    try {
        $tu = $db->prepare('INSERT INTO terms (id, kind, name_de, name_en, updated) VALUES (?, ?, ?, ?, ?) ON CONFLICT(id) DO UPDATE SET kind = excluded.kind, name_de = excluded.name_de, name_en = excluded.name_en, updated = excluded.updated');
        foreach ($labels as $id => $l) $tu->execute([$id, $need[$id] ?? '', $l['de'] ?? '', $l['en'] ?? '', $now]);
        foreach (array_diff(array_keys($need), array_keys($have), array_keys($labels)) as $id) $tu->execute([$id, $need[$id], '', '', $now]);   // ohne Namen: bleibt unsichtbar, wird später erneut versucht
        $names = [];
        $nameIds = array_unique(array_merge(...array_map(fn($r) => array_merge(array_values($r['mode'] ?? []), array_values($r['genre'] ?? [])), $rel ?: [[]])));
        foreach (array_chunk(array_values($nameIds), 500) as $chunk) {
            $st = $db->prepare('SELECT id, name_de, name_en FROM terms WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')'); $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $names[(int)$r['id']] = ['de' => (string)$r['name_de'], 'en' => (string)$r['name_en']];
        }
        $gu = $db->prepare('INSERT INTO games (qid, title, title_de, title_en, norm, n_de, n_en, tsort, rel_date, rel_prec, rel_year, steam_id, gog_id, pcgw_id, website, img_wd, solo, multi, deleted, seen, updated, wd_mod)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)
            ON CONFLICT(qid) DO UPDATE SET title = excluded.title, title_de = excluded.title_de, title_en = excluded.title_en, norm = excluded.norm, n_de = excluded.n_de, n_en = excluded.n_en, tsort = excluded.tsort,
                rel_date = excluded.rel_date, rel_prec = excluded.rel_prec, rel_year = excluded.rel_year, steam_id = excluded.steam_id, gog_id = excluded.gog_id, pcgw_id = excluded.pcgw_id,
                website = excluded.website, img_wd = excluded.img_wd, solo = excluded.solo, multi = excluded.multi, deleted = 0, seen = excluded.seen, updated = excluded.updated, wd_mod = excluded.wd_mod');
        $su = $db->prepare('INSERT INTO games (qid, deleted, seen, updated, wd_mod) VALUES (?, 2, ?, ?, ?) ON CONFLICT(qid) DO UPDATE SET deleted = 2, seen = excluded.seen, updated = excluded.updated, wd_mod = excluded.wd_mod');
        $gd = $db->prepare('DELETE FROM game_terms WHERE game = ?');
        $gi = $db->prepare('INSERT OR IGNORE INTO game_terms (game, role, term) VALUES (?, ?, ?)');
        foreach ($ids as $q) {
            $m = $main[$q] ?? null;
            if (!$m) continue;
            $de = mb_substr(gm_line($m['de'], 250), 0, 250); $en = mb_substr(gm_line($m['en'], 250), 0, 250);
            $title = $de !== '' ? $de : $en;
            // ohne Namen nicht anzeigbar bzw. 18+-Genre (kein 18+ im GhostGames): nur ein unsichtbarer Platzhalter (deleted = 2), damit der nächste Lauf ihn nicht jedes Mal neu lädt
            if ($title === '' || preg_match('/^Q\d+$/', $title) || gh_adult_genre(array_values($rel[$q]['genre'] ?? []), $names)) {
                $su->execute([$q, $runId, $now, (int)($mods[$q] ?? 0)]);
                $gd->execute([$q]);
                continue;
            }
            [$rd, $rp, $ry] = gh_parse_date($m['date']);
            $steam = preg_match('/^\d{1,10}$/', $m['steam']) ? $m['steam'] : '';
            $gog = preg_match('/^[a-z0-9_]{1,80}$/', $m['gog']) ? $m['gog'] : '';
            $pcgw = (mb_strlen($m['pcgw']) <= 120 && preg_match('/^[^\s<>"\'\\\\{}|^`]+$/u', $m['pcgw'])) ? $m['pcgw'] : '';
            $site = gh_safe_url($m['site']); if (strlen($site) > 300) $site = '';
            [$solo, $multi] = gh_mode_flags(array_values($rel[$q]['mode'] ?? []), $names);
            $nde = gh_norm($de); $nen = gh_norm($en);
            $norm = trim($nen . ($nde !== '' && $nde !== $nen ? ' ' . $nde : ''));
            $gu->execute([$q, $title, $de, $en, $norm, $nde, $nen, gh_norm($title), $rd, $rp, $ry, $steam, $gog, $pcgw, $site, gh_wd_commons_file($m['img']), $solo, $multi, $runId, $now, (int)($mods[$q] ?? 0)]);
            $gd->execute([$q]);
            foreach ($rel[$q] ?? [] as $role => $ts) foreach ($ts as $t) $gi->execute([$q, $role, $t]);
            $n++;
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw new GhError('Block konnte nicht geschrieben werden: ' . $e->getMessage());
    }
    return $n;
}

/** Sperre gegen parallele Läufe (Datei-Sperre; fällt von selbst weg, wenn der Prozess endet) */
function gh_lock(string $name = 'import') {
    $dir = DATA_DIR . '/cache'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $h = @fopen($dir . '/gamehub-' . $name . '.lock', 'c');
    if (!$h || !flock($h, LOCK_EX | LOCK_NB)) { if ($h) fclose($h); return null; }
    return $h;
}
function gh_import_status(?Db $db = null): array {
    $db = $db ?: gh_db();
    $last = $db->query('SELECT * FROM imports ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: null;
    $ok = $db->query("SELECT * FROM imports WHERE status = 'ok' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
    return ['last' => $last, 'last_ok' => $ok, 'stats' => gh_stats($db)];
}

/**
 * Voll-Import. Optionen: limit (nur die ersten N IDs – Probelauf, markiert nichts als gelöscht), force (alles neu laden), batch, page, pause (Sekunden), progress (callable(string)).
 * @return array ['status' => ok|partial|error, 'games', 'blocks', 'failed', 'note']
 */
function gh_import_run(array $opt = [], ?Db $db = null): array {
    @set_time_limit(0);
    $db = $db ?: gh_db();
    $say = is_callable($opt['progress'] ?? null) ? $opt['progress'] : function (string $s) {};
    $lock = gh_lock('import');
    if (!$lock) return ['status' => 'error', 'games' => 0, 'blocks' => 0, 'failed' => 0, 'note' => 'Ein Import läuft schon.'];
    $limit = max(0, (int)($opt['limit'] ?? 0)); $batch = max(1, min(1000, (int)($opt['batch'] ?? GH_BATCH))); $pause = (float)($opt['pause'] ?? 1.0);
    $db->prepare("INSERT INTO imports (kind, status, started) VALUES (?, 'running', ?)")->execute([$limit > 0 ? 'probe' : 'full', time()]);
    $iid = (int)$db->lastInsertId();   // fortlaufende Lauf-Nummer: damit „gesehen“ auch bei zwei Läufen in derselben Sekunde stimmt
    $fin = function (string $status, int $games, int $blocks, string $note) use ($db, $iid, $lock): array {
        $db->prepare('UPDATE imports SET status = ?, finished = ?, n_games = ?, n_blocks = ?, note = ? WHERE id = ?')->execute([$status, time(), $games, $blocks, mb_substr($note, 0, 400), $iid]);
        @flock($lock, LOCK_UN); @fclose($lock);
        return ['status' => $status, 'games' => $games, 'blocks' => $blocks, 'failed' => 0, 'note' => $note];
    };
    try {
        $say('Liste aller Spiele bei Wikidata …');
        $mods = gh_wd_enumerate((int)($opt['page'] ?? GH_ENUM_PAGE), $limit);
    } catch (GhError $e) { return $fin('error', 0, 0, 'Liste nicht abrufbar: ' . $e->getMessage()); }
    if (!$mods) return $fin('error', 0, 0, 'Wikidata lieferte keine Spiele.');
    $say(count($mods) . ' Spiele gefunden.');
    $known = [];
    foreach ($db->query('SELECT qid, wd_mod FROM games')->fetchAll(PDO::FETCH_NUM) as $r) $known[(int)$r[0]] = (int)$r[1];
    $todo = []; $same = [];
    foreach ($mods as $q => $m) { if (empty($opt['force']) && isset($known[$q]) && $known[$q] === $m && $m > 0) $same[] = $q; else $todo[] = $q; }
    foreach (array_chunk($same, 500) as $chunk) {   // unveränderte Spiele nur als „gesehen“ markieren (holt gelöschte zurück)
        $db->prepare('UPDATE games SET seen = ?, deleted = CASE WHEN deleted = 2 THEN 2 ELSE 0 END WHERE qid IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')')->execute(array_merge([$iid], $chunk));
    }
    $say(count($todo) . ' neu oder geändert, ' . count($same) . ' unverändert.');
    $games = 0; $blocks = 0; $failed = 0; $errs = [];
    $upd = $db->prepare('UPDATE imports SET n_games = ?, n_blocks = ?, note = ? WHERE id = ?');
    foreach (array_chunk($todo, $batch) as $i => $chunk) {
        try { $games += gh_import_batch($chunk, $mods, $iid, $db); $blocks++; }
        catch (GhError $e) { $failed++; $errs[] = $e->getMessage(); $say('Block ' . ($i + 1) . ' fehlgeschlagen: ' . $e->getMessage()); }
        if ($i % 5 === 0) { $upd->execute([$games, $blocks, 'läuft … ' . $games . ' von ' . count($todo), $iid]); $say(($i + 1) . '/' . (int)ceil(count($todo) / $batch) . ' Blöcke'); }
        gh_sleep($pause);
    }
    $note = count($mods) . ' bei Wikidata, ' . count($todo) . ' geladen, ' . count($same) . ' unverändert' . ($failed ? ', ' . $failed . ' Blöcke fehlgeschlagen (' . mb_substr($errs[0], 0, 120) . ')' : '');
    $status = $failed ? 'partial' : 'ok';
    // verschwundene Einträge markieren – nur nach vollständigem Lauf und wenn die Liste nicht auffällig kleiner ist als der Bestand
    if (!$failed && $limit === 0) {
        $prev = (int)$db->query('SELECT COUNT(*) FROM games WHERE deleted = 0')->fetchColumn();
        $seen = (int)$db->query('SELECT COUNT(*) FROM games WHERE seen >= ' . $iid . ' AND deleted = 0')->fetchColumn();
        if ($prev >= 1000 && $seen < $prev * 0.5) { $status = 'partial'; $note .= ' – Löschmarkierung übersprungen (Liste auffällig klein)'; }
        else { $st = $db->prepare('UPDATE games SET deleted = 1 WHERE seen < ? AND deleted = 0'); $st->execute([$iid]); $note .= ', ' . (int)$st->rowCount() . ' als entfernt markiert'; }
    }
    @unlink(DATA_DIR . '/cache/gamehub_facets.json');
    set_setting('gh_import_req', '');
    $r = $fin($status, $games, $blocks, $note);
    $r['failed'] = $failed;
    return $r;
}

/** Wunsch aus der Zentrale („Import starten“): wird von der geplanten Aufgabe (alle 5 Minuten) erledigt */
function gh_import_request(?array $u): void {
    if (!$u || !empty($u['preview']) || !gm_can($u, 'system.manage')) throw new GhRule('Dafür fehlt das Recht „System“.');
    if (gh_import_running()) throw new GhRule('Ein Import läuft gerade.');
    set_setting('gh_import_req', (string)time());
    audit('GhostGames: Import angefordert', 'der Server startet ihn innerhalb von 5 Minuten', 'info', $u);
}
function gh_import_running(): bool {
    $l = gh_lock('import');
    if (!$l) return true;
    @flock($l, LOCK_UN); @fclose($l);
    return false;
}

// ---------------------------------------------------------------- News (RSS/Atom)

/** Reiner Text aus HTML: Tags weg, Entitäten aufgelöst, Leerraum zusammengefasst, gekürzt */
function gh_plain(string $html, int $max): string {
    $t = (string)preg_replace('~<(script|style)\b.*?</\1>~is', ' ', $html);
    $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = gm_line($t, 4000);
    return mb_strlen($t) > $max ? rtrim(mb_substr($t, 0, $max - 1)) . '…' : $t;
}
/** Feed (RSS 2.0 oder Atom) sicher lesen → [[title, summary, url, published], …]. Wirft GhError bei unlesbarem/gefährlichem XML. */
function gh_news_parse(string $xml, ?int $now = null): array {
    $now = $now ?? time();
    if (strlen($xml) > GH_FEED_MAX_BYTES) throw new GhError('Feed zu groß.');
    if (preg_match('/<!ENTITY/i', $xml)) throw new GhError('Feed enthält Entity-Definitionen (abgelehnt).');
    $prev = libxml_use_internal_errors(true);
    $x = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOWARNING | LIBXML_NOERROR);   // kein LIBXML_NOENT, kein DTD-Laden → keine externen/inneren Entities
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    if ($x === false || $x === null) throw new GhError('Feed unlesbar.');
    $items = isset($x->channel->item) ? $x->channel->item : (isset($x->entry) ? $x->entry : (isset($x->item) ? $x->item : []));
    $out = [];
    foreach ($items as $it) {
        if (count($out) >= GH_NEWS_MAX_ITEMS) break;
        $title = gh_plain((string)$it->title, 200);
        $url = '';
        if (isset($it->link)) {
            foreach ($it->link as $l) { $h = (string)($l['href'] ?? ''); $rel = (string)($l['rel'] ?? 'alternate'); if ($h !== '' && $rel === 'alternate') { $url = $h; break; } }
            if ($url === '') $url = trim((string)$it->link);
        }
        $url = gh_safe_url($url);
        if ($title === '' || $url === '') continue;
        $dc = $it->children('http://purl.org/dc/elements/1.1/');
        $body = (string)($it->description ?? '');
        if ($body === '') $body = (string)($it->summary ?? '');
        if ($body === '') $body = (string)($it->content ?? '');
        $ts = (int)strtotime((string)($it->pubDate ?? '') ?: (string)($it->published ?? '') ?: (string)($it->updated ?? '') ?: (string)($dc->date ?? ''));
        if ($ts <= 0 || $ts > $now + 86400) $ts = $now;
        $out[] = ['title' => $title, 'summary' => gh_plain($body, 300), 'url' => $url, 'published' => $ts];
    }
    return $out;
}
/** Titel → eindeutig zuordenbare Spiele (nur ausreichend lange, nur Titel mit genau einem Treffer) */
function gh_news_title_games(string $title, ?Db $db = null): array {
    $words = array_values(array_filter(explode(' ', gh_norm($title)), fn($w) => $w !== ''));
    if (count($words) < 1) return [];
    $words = array_slice($words, 0, 14);
    $cand = [];
    for ($i = 0; $i < count($words); $i++) for ($len = 1; $len <= 6 && $i + $len <= count($words); $len++) {
        $s = implode(' ', array_slice($words, $i, $len));
        if (mb_strlen($s) >= 8 || ($len >= 2 && mb_strlen($s) >= 6)) $cand[$s] = $len;
    }
    if (!$cand) return [];
    $cand = array_slice($cand, 0, 60, true);
    $db = $db ?: gh_db();
    $keys = array_keys($cand); $ph = implode(',', array_fill(0, count($keys), '?'));
    $st = $db->prepare("SELECT qid, n_en, n_de FROM games WHERE deleted = 0 AND (n_en IN ($ph) OR n_de IN ($ph))");
    $st->execute(array_merge($keys, $keys));
    $by = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) foreach ([$r['n_en'], $r['n_de']] as $n) if (isset($cand[$n])) $by[$n][(int)$r['qid']] = 1;
    $hits = [];
    foreach ($by as $n => $q) if (count($q) === 1) $hits[array_key_first($q)] = max($hits[array_key_first($q)] ?? 0, mb_strlen($n));
    arsort($hits);
    return array_slice(array_keys($hits), 0, 3);
}
/** Neue News einem Spiel zuordnen */
function gh_news_match(array $newsIds, ?Db $db = null): int {
    $db = $db ?: gh_db(); $n = 0;
    $ins = $db->prepare('INSERT OR IGNORE INTO news_games (news, game) VALUES (?, ?)');
    foreach ($newsIds as $id) {
        $st = $db->prepare('SELECT title FROM news WHERE id = ?'); $st->execute([(int)$id]);
        $t = $st->fetchColumn();
        if ($t === false) continue;
        foreach (gh_news_title_games((string)$t, $db) as $q) { $ins->execute([(int)$id, $q]); $n++; }
    }
    return $n;
}
/** Alle eingeschalteten Feeds abrufen → ['feeds' => [key => ['ok' => bool, 'n' => neue, 'error' => …]], 'new' => Anzahl] */
function gh_news_refresh(?int $now = null, ?Db $db = null): array {
    $db = $db ?: gh_db(); $now = $now ?? time();
    $state = json_decode(setting('gh_feed_state', ''), true); if (!is_array($state)) $state = [];
    $res = ['feeds' => [], 'new' => 0];
    $ins = $db->prepare('INSERT OR IGNORE INTO news (feed, source, lang, title, summary, url, published, fetched) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $newIds = [];
    foreach (gh_feeds_all() as $f) {
        if (!$f['enabled']) continue;
        $r = net_fetch($f['url'], ['max' => GH_FEED_MAX_BYTES, 'timeout' => 15, 'connect' => 8, 'redirects' => 3, 'agent' => GH_UA, 'schemes' => ['https'],
            'headers' => ['Accept: application/rss+xml, application/atom+xml, application/xml;q=0.9, text/xml;q=0.8']]);
        $st = ['at' => $now, 'ok' => false, 'n' => 0, 'error' => ''];
        if ((int)$r['code'] !== 200) $st['error'] = (int)$r['code'] === 0 ? mb_substr((string)$r['error'], 0, 120) : 'HTTP ' . (int)$r['code'];
        else {
            try {
                $items = gh_news_parse((string)$r['body'], $now);
                foreach ($items as $it) {
                    $ins->execute([$f['key'], $f['name'], $f['lang'], $it['title'], $it['summary'], $it['url'], $it['published'], $now]);
                    if ($ins->rowCount() > 0) { $newIds[] = (int)$db->lastInsertId(); $st['n']++; }
                }
                $st['ok'] = true;
            } catch (GhError $e) { $st['error'] = $e->getMessage(); }
        }
        $state[$f['key']] = $st + ['last_ok' => $st['ok'] ? $now : (int)($state[$f['key']]['last_ok'] ?? 0)];
        $res['feeds'][$f['key']] = $st; $res['new'] += $st['n'];
        gh_sleep(0.5);
    }
    set_setting('gh_feed_state', json_encode($state, JSON_UNESCAPED_UNICODE));
    if ($newIds) gh_news_match($newIds, $db);
    // aufräumen: älter als 180 Tage, aber mindestens die neuesten 300 behalten
    $cut = $db->prepare('SELECT published FROM news ORDER BY published DESC LIMIT 1 OFFSET ' . (GH_NEWS_KEEP_MIN - 1)); $cut->execute();
    $c = $cut->fetchColumn();
    if ($c !== false) {
        $db->prepare('DELETE FROM news WHERE published < ?')->execute([min((int)$c, $now - GH_NEWS_KEEP_DAYS * 86400)]);
        $db->exec('DELETE FROM news_games WHERE news NOT IN (SELECT id FROM news)');
    }
    return $res;
}

// ---------------------------------------------------------------- Gratis-Spiele (GamerPower)

/** Filter der Seite → Suchwörter in der Plattform-Angabe der Quelle */
const GH_GP_PLATFORMS = ['pc' => ['PC', ['pc']], 'steam' => ['Steam', ['steam']], 'epic' => ['Epic Games', ['epic']], 'gog' => ['GOG', ['gog']], 'ubisoft' => ['Ubisoft', ['ubisoft']],
    'itch' => ['itch.io', ['itch']], 'playstation' => ['PlayStation', ['playstation', 'ps4', 'ps5']], 'xbox' => ['Xbox', ['xbox']], 'switch' => ['Nintendo Switch', ['switch', 'nintendo']],
    'mobile' => ['Android / iOS', ['android', 'ios']]];
function gh_gp_cache_file(): string { return DATA_DIR . '/cache/gamehub_giveaways.json'; }
/** Antwort der API prüfen und auf die benötigten Felder beschränken (nur Spiele, nur aktive, nur Links auf gamerpower.com) */
function gh_gp_parse(string $json, ?int $now = null): array {
    $now = $now ?? time();
    $j = json_decode($json, true);
    if (!is_array($j)) throw new GhError('GamerPower: Antwort unlesbar.');
    $out = [];
    foreach ($j as $r) {
        if (!is_array($r) || strtolower((string)($r['type'] ?? '')) !== 'game' || strtolower((string)($r['status'] ?? 'active')) !== 'active') continue;
        $url = '';
        foreach (['open_giveaway_url', 'open_giveaway', 'gamerpower_url'] as $k) {
            $u = gh_safe_url((string)($r[$k] ?? ''));
            if ($u !== '' && preg_match('~^https://(www\.)?gamerpower\.com/~i', $u)) { $url = $u; break; }
        }
        $title = gm_line((string)($r['title'] ?? ''), 120);
        if ($title === '' || $url === '') continue;
        $end = (string)($r['end_date'] ?? '');
        $endTs = preg_match('/^\d{4}-\d{2}-\d{2}/', $end) ? (int)strtotime($end) : 0;
        if ($endTs > 0 && $endTs < $now) continue;
        $out[] = ['id' => (int)($r['id'] ?? 0), 'title' => $title, 'worth' => gm_line((string)($r['worth'] ?? ''), 20), 'platforms' => gm_line((string)($r['platforms'] ?? ''), 80), 'end' => $endTs, 'url' => $url];
        if (count($out) >= 200) break;
    }
    return $out;
}
/** Gratis-Spiele (höchstens 1 Stunde alt; bei Fehler der alte Stand). Ausgeschaltet → leer. @return array ['items', 'fetched', 'stale', 'error', 'on'] */
function gh_giveaways(string $platform = '', bool $force = false, ?int $now = null): array {
    $now = $now ?? time();
    $res = ['items' => [], 'fetched' => 0, 'stale' => false, 'error' => '', 'on' => gh_giveaways_on()];
    if (!$res['on']) return $res;
    $f = gh_gp_cache_file();
    $c = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
    if (is_array($c) && isset($c['items']) && !$force && $now - (int)($c['fetched'] ?? 0) < 3600) { $res['items'] = $c['items']; $res['fetched'] = (int)$c['fetched']; }
    else {
        $r = net_fetch(GH_GP_URL, ['max' => 2097152, 'timeout' => 15, 'connect' => 8, 'redirects' => 2, 'agent' => GH_UA, 'schemes' => ['https'], 'headers' => ['Accept: application/json'],
            'host_ok' => fn($h) => $h === 'www.gamerpower.com' || $h === 'gamerpower.com']);
        try {
            if ((int)$r['code'] !== 200) throw new GhError((int)$r['code'] === 0 ? (string)$r['error'] : 'HTTP ' . (int)$r['code']);
            $items = gh_gp_parse((string)$r['body'], $now);
            @mkdir(DATA_DIR . '/cache', 0755, true);
            @file_put_contents($f, json_encode(['fetched' => $now, 'items' => $items], JSON_UNESCAPED_UNICODE), LOCK_EX);
            $res['items'] = $items; $res['fetched'] = $now;
        } catch (GhError $e) {
            $res['error'] = mb_substr($e->getMessage(), 0, 160);
            if (is_array($c) && isset($c['items'])) { $res['items'] = $c['items']; $res['fetched'] = (int)($c['fetched'] ?? 0); $res['stale'] = true; }
        }
    }
    if (isset(GH_GP_PLATFORMS[$platform])) {
        $words = GH_GP_PLATFORMS[$platform][1];
        $res['items'] = array_values(array_filter($res['items'], function ($i) use ($words) { $p = mb_strtolower((string)$i['platforms']); foreach ($words as $w) if (str_contains($p, $w)) return true; return false; }));
    }
    return $res;
}
