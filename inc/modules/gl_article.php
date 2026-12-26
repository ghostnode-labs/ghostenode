<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLinks – Scanner: Artikel nachschlagen (nur auf Klick, links.php POST action=article). Eigene Umsetzung.
 *  - ISBN: SRU-Schnittstelle der Deutschen Nationalbibliothek (ohne Schlüssel, Metadaten CC0),
 *    Doku: https://www.dnb.de/DE/Professionell/Metadatendienste/Datenbezug/SRU/sru_node.html (gelesen 2026-12-26).
 *  - EAN/UPC: Open Food Facts und die Schwester-Datenbanken (Beauty, Pet Food, Products) – ohne Schlüssel, ODbL;
 *    Doku/Grenzen: https://openfoodfacts.github.io/openfoodfacts-server/api/ (15 Produktabrufe je Minute und IP, gelesen 2026-12-26).
 *    „product_type=all“ leitet auf die Datenbank weiter, die die Nummer führt – nur zwischen den vier festen Hosts.
 *  - Der Server fragt ab (die IP der Nutzer geht nicht an Dritte): nur feste Hosts, Nummer streng geprüft, Zeit-/Größengrenze.
 *  - Zwischenspeicher nur je Nummer (nie wer gefragt hat), Protokoll gibt es keines. Produktbilder werden nicht geholt.
 */
require_once __DIR__ . '/../core/netguard.php';
require_once __DIR__ . '/ghostlinks.php';

const GL_ART_HOSTS = ['off' => ['world.openfoodfacts.org', 'world.openbeautyfacts.org', 'world.openpetfoodfacts.org', 'world.openproductsfacts.org'], 'dnb' => ['services.dnb.de']];
const GL_ART_FOUND = 30 * 86400;
const GL_ART_MISSING = 86400;
const GL_ART_CACHE_MAX = 4000;
/** Abrufe je Minute (feste Fenster): je Konto/IP und gesamt – gesamt bleibt auch über die Fenstergrenze unter den Grenzen der Anbieter */
const GL_ART_ASK_USER = 30;
const GL_ART_FETCH_USER = 6;
const GL_ART_FETCH_ALL = ['off' => 7, 'dnb' => 20];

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
    $v = mb_scrub((string)$v, 'UTF-8');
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
/** Antwort von Open Food Facts → Angaben für die Anzeige (null = Antwort unbrauchbar) */
function gl_art_parse_off(array $j): ?array {
    $p = $j['product'] ?? null;
    if ((int)($j['status'] ?? 0) !== 1 || !is_array($p)) return null;
    $first = function (string ...$keys) use ($p): string { foreach ($keys as $k) { $v = gl_art_text($p[$k] ?? '', $k === 'ingredients_text_de' || $k === 'ingredients_text' ? 3000 : 200); if ($v !== '') return $v; } return ''; };
    $cats = gl_art_list($p['categories_tags_de'] ?? [], 40);
    $nut = [];
    $n = is_array($p['nutriments'] ?? null) ? $p['nutriments'] : [];
    foreach (['energy_kj' => 'energy-kj', 'energy_kcal' => 'energy-kcal', 'fat' => 'fat', 'saturated' => 'saturated-fat', 'carbs' => 'carbohydrates', 'sugars' => 'sugars', 'fiber' => 'fiber', 'protein' => 'proteins', 'salt' => 'salt'] as $k => $src) {
        $v = $n[$src . '_100g'] ?? null;
        if (is_numeric($v) && (float)$v >= 0 && (float)$v < 100000) $nut[$k] = round((float)$v, 3);
    }
    $score = strtolower(gl_art_text($p['nutriscore_grade'] ?? '', 20));
    $type = is_string($p['product_type'] ?? null) ? $p['product_type'] : 'food';
    return [
        'type' => in_array($type, ['food', 'beauty', 'petfood', 'product'], true) ? $type : 'food',
        'name' => $first('product_name_de', 'product_name', 'generic_name_de'),
        'brand' => $first('brands'),
        'quantity' => $first('quantity'),
        'categories' => array_slice($cats, -4),
        'ingredients' => $first('ingredients_text_de', 'ingredients_text'),
        'allergens' => gl_art_list($p['allergens_tags_de'] ?? $p['allergens_tags'] ?? []),
        'traces' => gl_art_list($p['traces_tags_de'] ?? $p['traces_tags'] ?? []),
        'nutriscore' => preg_match('/^[a-e]$/', $score) ? $score : '',
        'per' => ($p['nutrition_data_per'] ?? '') === '100ml' ? '100ml' : '100g',
        'nutrition' => (object)$nut,
    ];
}
/** SRU-Antwort (oai_dc) → Buch, [] = nichts gefunden, null = Antwort unbrauchbar. Ohne DTD und ohne Netzzugriff. */
function gl_art_parse_dnb(string $xml): ?array {
    // nur UTF-8 (in anderen Kodierungen sähe die Textprüfung eine DTD nicht)
    if ($xml === '' || str_contains($xml, "\0") || !mb_check_encoding($xml, 'UTF-8') || !class_exists('DOMDocument')) return null;
    if (preg_match('/^(?:\xEF\xBB\xBF)?<\?xml[^>]*\bencoding\s*=\s*["\'](?!utf-8["\'])/i', $xml)) return null;
    if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) return null;
    $d = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    $ok = $d->loadXML($xml, LIBXML_NONET);
    libxml_clear_errors(); libxml_use_internal_errors($old);
    if (!$ok || $d->doctype !== null) return null;
    $count = $d->getElementsByTagNameNS('http://www.loc.gov/zing/srw/', 'numberOfRecords')->item(0);
    if (!$count) return null;
    if ((int)$count->textContent === 0) return [];
    $books = [];
    foreach ($d->getElementsByTagNameNS('http://www.openarchives.org/OAI/2.0/oai_dc/', 'dc') as $rec) {
        $all = fn(string $tag): array => array_values(array_filter(array_map(fn($e) => gl_art_text($e->textContent, 300), iterator_to_array($rec->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', $tag), false)), 'strlen'));
        $title = $all('title')[0] ?? '';
        if ($title === '') continue;
        $id = '';
        foreach ($rec->getElementsByTagNameNS('http://purl.org/dc/elements/1.1/', 'identifier') as $e)
            if (str_ends_with((string)$e->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'type'), 'IDN') && preg_match('/^[0-9X-]{5,15}$/D', trim($e->textContent))) $id = trim($e->textContent);
        $authors = array_map(fn($a) => trim((string)preg_replace('/\s*\[[^\]]*\]\s*$/u', '', $a)), $all('creator'));
        preg_match('/\d{4}/', $all('date')[0] ?? '', $year);
        $books[] = ['online' => in_array('Online-Ressource', $all('type'), true), 'data' => [
            'title' => trim(explode(' / ', $title)[0]), 'author' => implode('; ', array_slice($authors, 0, 4)),
            'publisher' => $all('publisher')[0] ?? '', 'year' => $year[0] ?? '', 'id' => $id]];
    }
    if (!$books) return null;
    usort($books, fn($a, $b) => $a['online'] <=> $b['online']);   // gedruckte Ausgabe vor der Netz-Ausgabe
    return $books[0]['data'];
}
/** ein Abruf beim Anbieter → ['found' => bool, 'data' => ?] oder null (Fehler, nicht speichern) */
function gl_art_fetch(string $kind, string $number): ?array {
    $src = $kind === 'isbn' ? 'dnb' : 'off';
    $url = $src === 'dnb'
        ? 'https://services.dnb.de/sru/dnb?version=1.1&operation=searchRetrieve&query=' . rawurlencode('num=' . $number) . '&recordSchema=oai_dc&maximumRecords=5'
        : 'https://world.openfoodfacts.org/api/v2/product/' . $number . '?product_type=all&lc=de&fields=code,product_type,product_name,product_name_de,generic_name_de,brands,quantity,categories_tags_de,'
            . 'ingredients_text,ingredients_text_de,allergens_tags,allergens_tags_de,traces_tags,traces_tags_de,nutriscore_grade,nutrition_data_per,nutriments';
    $r = net_fetch($url, ['schemes' => ['https'], 'ports' => [443], 'redirects' => 2, 'max' => 1048576, 'timeout' => 10, 'connect' => 5, 'deadline' => microtime(true) + 12,
        'host_ok' => fn(string $h): bool => in_array($h, GL_ART_HOSTS[$src], true), 'agent' => 'GhostNode (+' . gl_site() . ')']);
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
    if (!is_array($j) || !isset($j['found'], $j['at']) || $now - (int)$j['at'] >= ($j['found'] ? GL_ART_FOUND : GL_ART_MISSING)) return null;
    return $j;
}
function gl_art_cache_put(string $kind, string $number, array $res, int $now): void {
    $dir = gl_art_cache_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return;
    $f = $dir . '/' . $kind . '_' . $number . '.cache'; $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, json_encode($res + ['at' => $now], JSON_UNESCAPED_UNICODE)) === false || !@rename($tmp, $f)) { @unlink($tmp); return; }
    if (random_int(1, 50) === 1) gl_art_cache_trim($now);
}
/** Abgelaufenes weg (nicht gefunden 1 Tag, gefunden 30 Tage; Unlesbares sofort), danach die ältesten, bis die Höchstzahl passt */
function gl_art_cache_trim(int $now, int $max = GL_ART_CACHE_MAX): void {
    $files = [];
    foreach (glob(gl_art_cache_dir() . '/*') ?: [] as $f) {
        $j = str_ends_with($f, '.cache') ? json_decode((string)@file_get_contents($f), true) : null;
        if (str_ends_with($f, '.tmp') && $now - (int)@filemtime($f) < 3600) continue;   // wird gerade geschrieben
        if (!is_array($j) || !isset($j['found'], $j['at']) || $now - (int)$j['at'] >= ($j['found'] ? GL_ART_FOUND : GL_ART_MISSING)) @unlink($f);
        else $files[$f] = (int)$j['at'];
    }
    if (count($files) <= $max) return;
    asort($files);
    foreach (array_slice(array_keys($files), 0, count($files) - $max) as $f) @unlink($f);
}
/** → ['ok' => true, 'found' => bool, 'data' => ?] oder ['ok' => false, 'error' => Meldung, 'status' => HTTP] */
function gl_art_lookup(string $kind, string $number, ?array $me, string $ip, ?int $now = null): array {
    $now = $now ?? time();
    if (!gl_art_valid($kind, $number)) return ['ok' => false, 'error' => 'Diese Nummer kann nicht nachgeschlagen werden.', 'status' => 400];
    require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over: Zähler je Minute, Schlüssel nur als Prüfsumme
    $who = !empty($me['id']) ? 'u' . (int)$me['id'] : gl_ip_key($ip);
    $busy = ['ok' => false, 'error' => 'Gerade sind zu viele Anfragen unterwegs – bitte in einer Minute noch einmal.', 'status' => 429];
    if (nw_rate_over('gl-art-ask|' . $who, GL_ART_ASK_USER)) return $busy;
    if (($c = gl_art_cache_get($kind, $number, $now)) !== null) return ['ok' => true, 'found' => (bool)$c['found'], 'data' => $c['data'] ?? null];
    $src = $kind === 'isbn' ? 'dnb' : 'off';
    if (nw_rate_over('gl-art-get|' . $who, GL_ART_FETCH_USER) || nw_rate_over('gl-art-all|' . $src, GL_ART_FETCH_ALL[$src])) return $busy;
    $res = gl_art_fetch($kind, $number);
    if ($res === null) return ['ok' => false, 'error' => 'Der Anbieter antwortet gerade nicht. Bitte später noch einmal versuchen.', 'status' => 502];
    gl_art_cache_put($kind, $number, $res, $now);
    return ['ok' => true] + $res;
}
/** POST-Antwort für links.php: nur von der eigenen Seite, als JSON, dann Ende */
function gl_article_endpoint(?array $me): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!same_origin_request()) { http_response_code(403); echo json_encode(['ok' => false, 'error' => 'Bitte die Seite neu laden und noch einmal versuchen.'], JSON_UNESCAPED_UNICODE); exit; }
    $kind = is_string($_POST['kind'] ?? null) ? $_POST['kind'] : ''; $number = is_string($_POST['number'] ?? null) ? $_POST['number'] : '';
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // der Abruf darf andere Seiten nicht blockieren
    $r = gl_art_lookup($kind, $number, $me, (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if (!$r['ok']) http_response_code($r['status']);
    unset($r['status']);
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
