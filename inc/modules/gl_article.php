<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLinks – Scanner: Artikel nachschlagen und suchen (nur auf Klick, links.php POST action=article…). Eigene Umsetzung.
 *  - ISBN und Buchsuche: SRU-Schnittstelle der Deutschen Nationalbibliothek (ohne Schlüssel, Metadaten CC0), gl_article_dnb.php.
 *  - EAN/UPC: Open Food Facts und die Schwester-Datenbanken (Beauty, Pet Food, Products) – ohne Schlüssel, ODbL, gl_article_off.php.
 *    Grenzen laut https://openfoodfacts.github.io/openfoodfacts-server/api/ (gelesen 2026-12-30): 15 Produktabrufe und
 *    10 Suchen je Minute und IP, keine Suche beim Tippen. „product_type=all“ leitet auf die Datenbank weiter, die die Nummer
 *    führt – nur zwischen den vier festen Hosts.
 *  - Suche nach Name: die dokumentierte Volltextsuche /cgi/search.pl (v2/v3 haben keine); „ähnliche mit besserem Nutri-Score“
 *    über /api/v2/search (ersatzweise /cgi/search.pl, falls diese ohne Anmeldung abweist).
 *  - Der Server fragt ab (die IP der Nutzer geht nicht an Dritte): nur feste Hosts, Eingaben streng geprüft, Zeit-/Größengrenze.
 *  - Zwischenspeicher nur je Nummer bzw. Prüfsumme des Suchbegriffs (nie wer gefragt hat), Protokoll gibt es keines.
 *    Produktbilder holt ebenfalls nur unser Server (gl_article_img.php). Nur Lesen – nichts wird eingetragen oder geändert.
 */
require_once __DIR__ . '/../core/netguard.php';
require_once __DIR__ . '/ghostlinks.php';
require_once __DIR__ . '/gl_article_off.php';
require_once __DIR__ . '/gl_article_dnb.php';
require_once __DIR__ . '/gl_article_img.php';

const GL_ART_HOSTS = ['off' => ['world.openfoodfacts.org', 'world.openbeautyfacts.org', 'world.openpetfoodfacts.org', 'world.openproductsfacts.org'], 'dnb' => ['services.dnb.de']];
const GL_ART_FOUND = 30 * 86400;
const GL_ART_MISSING = 86400;
const GL_ART_SEARCH_TTL = 86400;
const GL_ART_CACHE_MAX = 4000;
/** Aufbau der gespeicherten Angaben – ältere Einträge werden neu geholt */
const GL_ART_VER = 4;
const GL_ART_TERM_MIN = 3;
const GL_ART_TERM_MAX = 80;
/** Abrufe je Minute (feste Fenster): je Konto/IP und gesamt – gesamt bleibt auch über die Fenstergrenze unter den Grenzen der Anbieter */
const GL_ART_ASK_USER = 30;
const GL_ART_FETCH_USER = 6;
const GL_ART_FETCH_ALL = ['off' => 7, 'dnb' => 20];
/** Suchen je Minute: je Person, und bei Open Food Facts insgesamt (Anbieter: 10 – auch über die Fenstergrenze darunter) */
const GL_ART_SEARCH_USER = 4;
const GL_ART_SEARCH_ALL = 4;

/** GS1-Prüfziffer */
function gl_art_check_ok(string $n): bool {
    if (!preg_match('/^\d{8,14}$/D', $n)) return false;
    $sum = 0;
    for ($i = strlen($n) - 2, $w = 3; $i >= 0; $i--, $w = 4 - $w) $sum += $w * (int)$n[$i];
    return (10 - $sum % 10) % 10 === (int)substr($n, -1);
}
/** nur, was wirklich nachgeschlagen wird */
function gl_art_valid(string $kind, string $number): bool {
    if ($kind === 'isbn') return preg_match('/^97[89]\d{10}$/D', $number) === 1 && !str_starts_with($number, '9790') && gl_art_check_ok($number);
    return $kind === 'product' && preg_match('/^(\d{8}|\d{13})$/D', $number) === 1 && !preg_match('/^97[789]\d{10}$/D', $number) && gl_art_check_ok($number);
}
/** fremder Text → eine saubere Zeile mit Höchstlänge */
function gl_art_text($v, int $max = 200): string {
    if (!is_string($v) && !is_int($v) && !is_float($v)) return '';
    // manche Angaben kommen HTML-kodiert („&quot;“) – erst dekodieren, dann säubern; ausgegeben wird immer nur als Text
    $v = mb_scrub(html_entity_decode(mb_scrub((string)$v, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8');
    $v = (string)preg_replace('/[\x{00}-\x{1f}\x{7f}-\x{9f}\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{feff}]+/u', ' ', $v);
    return mb_substr(trim((string)preg_replace('/\s+/u', ' ', $v)), 0, $max);
}
function gl_art_list($v, int $n = 30): array {
    $out = [];
    foreach (is_array($v) ? $v : [] as $x) {
        $t = gl_art_text(is_string($x) ? preg_replace('/^[a-z]{2}:/', '', $x) : '', 80);
        if ($t !== '') $out[] = $t;
        if (count($out) >= $n) break;
    }
    return $out;
}
/** ein Abruf bei einem der festen Server */
function gl_art_get(string $src, string $url, int $max = 1048576): array {
    return net_fetch($url, ['schemes' => ['https'], 'ports' => [443], 'redirects' => 2, 'max' => $max, 'timeout' => 10, 'connect' => 5, 'deadline' => microtime(true) + 12,
        'host_ok' => fn(string $h): bool => in_array($h, GL_ART_HOSTS[$src], true), 'agent' => 'GhostNode (+' . gl_site() . ')']);
}
function gl_art_dnb_url(string $query, int $n): string {
    return 'https://services.dnb.de/sru/dnb?version=1.1&operation=searchRetrieve&query=' . rawurlencode($query) . '&recordSchema=MARC21-xml&maximumRecords=' . $n;
}
/** ein Abruf beim Anbieter → ['found' => bool, 'data' => ?] oder null (Fehler, nicht speichern) */
function gl_art_fetch(string $kind, string $number): ?array {
    $src = $kind === 'isbn' ? 'dnb' : 'off';
    $url = $src === 'dnb' ? gl_art_dnb_url('num=' . $number, 10)
        : 'https://world.openfoodfacts.org/api/v2/product/' . $number . '?product_type=all&lc=de&fields=' . GL_ART_OFF_FIELDS;
    $r = gl_art_get($src, $url);
    $code = (int)$r['code'];
    if ($src === 'dnb') {
        $b = $code === 200 ? gl_art_parse_dnb((string)$r['body']) : null;
        return $b === null ? null : ['found' => $b !== [], 'data' => $b ?: null];
    }
    $j = json_decode((string)$r['body'], true);
    if (!is_array($j)) return null;
    if ($code === 200 && ($d = gl_art_parse_off($j)) !== null) return ['found' => true, 'data' => $d];
    return ($code === 200 || $code === 404) && ($j['status'] ?? null) === 0 ? ['found' => false, 'data' => null] : null;
}
// ---------- Zwischenspeicher (Dateien, nur Nummer → Angaben) ----------
function gl_art_cache_dir(): string { return DATA_DIR . '/cache/gl_article'; }
function gl_art_cache_get(string $kind, string $number, int $now): ?array {
    $f = gl_art_cache_dir() . '/' . $kind . '_' . $number . '.cache';
    $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return gl_art_cache_ok($j, $now) ? $j : null;
}
/** Eintrag im heutigen Aufbau und nicht abgelaufen? */
function gl_art_cache_ok($j, int $now): bool {
    if (!is_array($j) || !isset($j['found'], $j['at']) || ($j['v'] ?? 0) !== GL_ART_VER) return false;
    return $now - (int)$j['at'] < (isset($j['ttl']) ? (int)$j['ttl'] : ($j['found'] ? GL_ART_FOUND : GL_ART_MISSING));
}
function gl_art_cache_put(string $kind, string $number, array $res, int $now): void {
    $dir = gl_art_cache_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return;
    $f = $dir . '/' . $kind . '_' . $number . '.cache'; $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, json_encode($res + ['at' => $now, 'v' => GL_ART_VER], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) === false || !@rename($tmp, $f)) { @unlink($tmp); return; }
    if (random_int(1, 50) === 1) gl_art_cache_trim($now);
}
/** Abgelaufenes weg (nicht gefunden und Suchen 1 Tag, gefunden 30 Tage; Unlesbares und alter Aufbau sofort), danach die ältesten, bis die Höchstzahl passt */
function gl_art_cache_trim(int $now, int $max = GL_ART_CACHE_MAX): void {
    $files = [];
    foreach (glob(gl_art_cache_dir() . '/*') ?: [] as $f) {
        $j = str_ends_with($f, '.cache') ? json_decode((string)@file_get_contents($f), true) : null;
        if (str_ends_with($f, '.tmp') && $now - (int)@filemtime($f) < 3600) continue;   // wird gerade geschrieben
        if (!gl_art_cache_ok($j, $now)) @unlink($f);
        else $files[$f] = (int)$j['at'];
    }
    if (count($files) <= $max) return;
    asort($files);
    foreach (array_slice(array_keys($files), 0, count($files) - $max) as $f) @unlink($f);
}
function gl_art_who(?array $me, string $ip): string { return !empty($me['id']) ? 'u' . (int)$me['id'] : gl_ip_key($ip); }
function gl_art_busy(): array { return ['ok' => false, 'error' => 'Gerade sind zu viele Anfragen unterwegs – bitte in einer Minute noch einmal.', 'status' => 429]; }
function gl_art_down(): array { return ['ok' => false, 'error' => 'Der Anbieter antwortet gerade nicht. Bitte später noch einmal versuchen.', 'status' => 502]; }
/** Angaben für den Browser: Bildadressen bleiben hier, er erfährt nur, welche Bilder es gibt */
function gl_art_public(string $kind, ?array $data): ?array {
    if ($data === null || $kind !== 'product') return $data;
    $data['images'] = array_keys(is_array($data['img'] ?? null) ? $data['img'] : []);
    unset($data['img']);
    return $data;
}
/** → ['ok' => true, 'found' => bool, 'data' => ?] oder ['ok' => false, 'error' => Meldung, 'status' => HTTP] */
function gl_art_lookup(string $kind, string $number, ?array $me, string $ip, ?int $now = null): array {
    $now = $now ?? time();
    if (!gl_art_valid($kind, $number)) return ['ok' => false, 'error' => 'Diese Nummer kann nicht nachgeschlagen werden.', 'status' => 400];
    require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over: Zähler je Minute, Schlüssel nur als Prüfsumme
    $who = gl_art_who($me, $ip);
    if (nw_rate_over('gl-art-ask|' . $who, GL_ART_ASK_USER)) return gl_art_busy();
    if (($c = gl_art_cache_get($kind, $number, $now)) !== null) return ['ok' => true, 'found' => (bool)$c['found'], 'data' => gl_art_public($kind, $c['data'] ?? null)];
    $src = $kind === 'isbn' ? 'dnb' : 'off';
    if (nw_rate_over('gl-art-get|' . $who, GL_ART_FETCH_USER) || nw_rate_over('gl-art-all|' . $src, GL_ART_FETCH_ALL[$src])) return gl_art_busy();
    $res = gl_art_fetch($kind, $number);
    if ($res === null) return gl_art_down();
    gl_art_cache_put($kind, $number, $res, $now);
    return ['ok' => true, 'found' => $res['found'], 'data' => gl_art_public($kind, $res['data'])];
}

// ---------- Suche nach Name/Titel und ähnliche Produkte ----------
/** Schlüssel im Zwischenspeicher: nur eine Prüfsumme mit Server-Schlüssel, nie der Begriff */
function gl_art_key(string $s): string {
    require_once __DIR__ . '/../core/crypto.php';
    return substr(hash_hmac('sha256', $s, crypto_key('gl-search')), 0, 40);
}
/** Bremse vor jedem Abruf einer Suche (true = zu viel) */
function gl_art_search_over(string $src, string $who): bool {
    if (nw_rate_over('gl-art-search|' . $who, GL_ART_SEARCH_USER)) return true;
    return nw_rate_over('gl-art-all|' . ($src === 'off' ? 'off-search' : 'dnb'), $src === 'off' ? GL_ART_SEARCH_ALL : GL_ART_FETCH_ALL['dnb']);
}
/** Volltextsuche bzw. Kategorie bei Open Food Facts über /cgi/search.pl → Treffer oder null */
function gl_art_off_search(array $query, int $max): ?array {
    $r = gl_art_get('off', 'https://world.openfoodfacts.org/cgi/search.pl?' . http_build_query($query + ['action' => 'process', 'json' => 1, 'lc' => 'de',
        'page_size' => $max, 'fields' => 'code,product_name,product_name_de,brands,quantity,nutriscore_grade'], '', '&', PHP_QUERY_RFC3986), 2097152);
    $j = (int)$r['code'] === 200 ? json_decode((string)$r['body'], true) : null;
    return is_array($j) ? gl_art_parse_hits($j, $max) : null;
}
function gl_art_dnb_search(string $cql): ?array {
    $r = gl_art_get('dnb', gl_art_dnb_url($cql, 60), 3145728);
    return (int)$r['code'] === 200 ? gl_art_parse_dnb_list((string)$r['body']) : null;
}
/** Suche nach Name (Produkt) bzw. Titel/Autor (Buch), höchstens 20 Treffer; der Begriff wird weder protokolliert noch gespeichert */
function gl_art_search(string $kind, string $term, ?array $me, string $ip, ?int $now = null): array {
    $now = $now ?? time();
    $bad = fn(string $m) => ['ok' => false, 'error' => $m, 'status' => 400];
    if (!in_array($kind, ['product', 'book'], true) || !mb_check_encoding($term, 'UTF-8')) return $bad('Danach kann nicht gesucht werden.');
    $term = gl_art_text_plain($term);
    $len = mb_strlen($term);
    if ($len < GL_ART_TERM_MIN || $len > GL_ART_TERM_MAX) return $bad('Bitte 3 bis 80 Zeichen eingeben.');
    $cql = $kind === 'book' ? gl_art_cql($term) : '';
    if ($kind === 'book' && $cql === '') return $bad('Danach kann nicht gesucht werden.');
    require_once __DIR__ . '/nexuswarn.php';
    $who = gl_art_who($me, $ip);
    if (nw_rate_over('gl-art-ask|' . $who, GL_ART_ASK_USER)) return gl_art_busy();
    $ck = 'q' . $kind; $key = gl_art_key($kind . '|' . mb_strtolower($term));
    if (($c = gl_art_cache_get($ck, $key, $now)) !== null) return ['ok' => true, 'hits' => (array)($c['data'] ?? [])];
    if (gl_art_search_over($kind === 'book' ? 'dnb' : 'off', $who)) return gl_art_busy();
    if ($kind === 'book') {
        // erst nur deutschsprachige („spr“ = Sprachencode, im Explain der Schnittstelle dokumentiert); sind es wenige, alle Sprachen dazu
        $books = gl_art_dnb_search($cql . ' and spr=ger');
        if ($books === null || count(gl_art_book_hits($books)) < 10) {
            $more = gl_art_search_over('dnb', $who) ? null : gl_art_dnb_search($cql);
            if ($more !== null) $books = array_merge($books ?? [], $more);
        }
        $hits = $books === null ? null : gl_art_book_hits($books);
    } else $hits = gl_art_off_search(['search_terms' => $term, 'search_simple' => 1], 20);
    if ($hits === null) return gl_art_down();
    gl_art_cache_put($ck, $key, ['found' => $hits !== [], 'data' => $hits, 'ttl' => GL_ART_SEARCH_TTL], $now);
    return ['ok' => true, 'hits' => $hits];
}
/** In Deutschland verkaufte Produkte derselben Vergleichskategorie mit besserem Nutri-Score (nur zu einem schon nachgeschlagenen Produkt) */
function gl_art_similar(string $number, ?array $me, string $ip, ?int $now = null): array {
    $now = $now ?? time();
    if (!gl_art_valid('product', $number)) return ['ok' => false, 'error' => 'Diese Nummer kann nicht nachgeschlagen werden.', 'status' => 400];
    require_once __DIR__ . '/nexuswarn.php';
    $who = gl_art_who($me, $ip);
    if (nw_rate_over('gl-art-ask|' . $who, GL_ART_ASK_USER)) return gl_art_busy();
    $d = gl_art_cache_get('product', $number, $now)['data'] ?? null;
    $cat = is_string($d['category'] ?? null) ? $d['category'] : ''; $grade = is_string($d['nutriscore'] ?? null) ? $d['nutriscore'] : '';
    if ($cat === '' || !in_array($grade, ['b', 'c', 'd', 'e'], true)) return ['ok' => false, 'error' => 'Dafür fehlen Kategorie oder Nutri-Score – bitte erst nachschlagen.', 'status' => 400];
    $better = array_slice(['a', 'b', 'c', 'd'], 0, ord($grade) - ord('a'));
    $up = is_string($d['category_up'] ?? null) ? $d['category_up'] : '';
    $out = [];
    foreach (array_filter([$cat, $up], 'strlen') as $c) {   // nichts Besseres in der genauen Kategorie: eine Stufe höher
        $hits = gl_art_similar_in($c, $grade, $better, $who, $now);
        if (isset($hits['error'])) return $hits;
        $out = array_slice(array_values(array_filter($hits, fn($x) => $x['number'] !== $number)), 0, 20);
        if ($out !== []) break;
    }
    return ['ok' => true, 'hits' => $out];
}
/** Treffer einer Kategorie mit besserem Nutri-Score (1 Tag gemerkt) oder Fehlermeldung */
function gl_art_similar_in(string $cat, string $grade, array $better, string $who, int $now): array {
    $key = gl_art_key('similar-de|' . $cat . '|' . $grade);
    $hits = gl_art_cache_get('qsim', $key, $now)['data'] ?? null;
    if ($hits === null) {
        if (gl_art_search_over('off', $who)) return gl_art_busy();
        $r = gl_art_get('off', 'https://world.openfoodfacts.org/api/v2/search?' . http_build_query(['categories_tags' => $cat, 'nutrition_grades_tags' => implode('|', $better), 'countries_tags' => 'en:germany',
            'sort_by' => 'unique_scans_n', 'page_size' => 25, 'lc' => 'de', 'fields' => 'code,product_name,product_name_de,brands,quantity,nutriscore_grade'], '', '&', PHP_QUERY_RFC3986), 2097152);
        $j = (int)$r['code'] === 200 ? json_decode((string)$r['body'], true) : null;
        $hits = is_array($j) ? gl_art_parse_hits($j, 25) : null;
        if ($hits === null) {   // zweiter Weg zählt wie eine eigene Suche
            if (gl_art_search_over('off', $who)) return gl_art_busy();
            $hits = gl_art_off_search(['tagtype_0' => 'categories', 'tag_contains_0' => 'contains', 'tag_0' => $cat,
                'tagtype_1' => 'countries', 'tag_contains_1' => 'contains', 'tag_1' => 'en:germany', 'sort_by' => 'unique_scans_n'], 100);
        }
        if ($hits === null) return gl_art_down();
        $hits = array_values(array_filter($hits, fn($x) => in_array($x['nutriscore'], $better, true)));
        usort($hits, fn($a, $b) => $a['nutriscore'] <=> $b['nutriscore']);
        $hits = array_slice($hits, 0, 25);
        gl_art_cache_put('qsim', $key, ['found' => $hits !== [], 'data' => $hits, 'ttl' => GL_ART_SEARCH_TTL], $now);
    }
    return $hits;
}
/** Suchbegriff: eine Zeile ohne Steuerzeichen (ohne HTML-Dekodierung – er kommt vom Nutzer) */
function gl_art_text_plain(string $s): string {
    return trim((string)preg_replace('/[\s\x{00}-\x{1f}\x{7f}-\x{9f}\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{feff}]+/u', ' ', $s));
}
/** POST-Antwort für links.php (action article, article_search, article_similar, article_img): nur von der eigenen Seite, dann Ende */
function gl_article_endpoint(?array $me): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!same_origin_request()) { http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Bitte die Seite neu laden und noch einmal versuchen.'], JSON_UNESCAPED_UNICODE); exit; }
    $p = fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // der Abruf darf andere Seiten nicht blockieren
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $r = match ($p('action')) {
        'article_search' => gl_art_search($p('kind'), $p('q'), $me, $ip),
        'article_similar' => gl_art_similar($p('number'), $me, $ip),
        'article_img' => gl_art_image($p('number'), $p('kind'), $me, $ip),
        default => gl_art_lookup($p('kind'), $p('number'), $me, $ip),
    };
    if ($r['ok'] && $p('action') === 'article_img') {
        header('Content-Type: ' . $r['type']);
        header('Content-Length: ' . strlen($r['body']));
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cross-Origin-Resource-Policy: same-origin');
        echo $r['body'];
        exit;
    }
    if (!$r['ok']) http_response_code($r['status']);
    unset($r['status']);
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
