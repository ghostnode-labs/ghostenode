<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLinks – Scanner: Antworten der SRU-Schnittstelle der Deutschen Nationalbibliothek (MARC21-xml, Metadaten CC0). Eigene Umsetzung.
 * Doku: https://www.dnb.de/DE/Professionell/Metadatendienste/Datenbezug/SRU/sru_node.html (gelesen 2026-12-30);
 * Feldnummern nach MARC 21 Bibliographic (https://www.loc.gov/marc/bibliographic/).
 */
const GL_ART_MARC = 'http://www.loc.gov/MARC21/slim';
/** ISO 639-2 (B- und T-Kennung) → Deutsch; unbekannte Kennungen werden nicht gezeigt */
const GL_ART_LANG = [
    'ger' => 'Deutsch', 'deu' => 'Deutsch', 'gsw' => 'Schweizerdeutsch', 'nds' => 'Niederdeutsch', 'yid' => 'Jiddisch', 'eng' => 'Englisch',
    'fre' => 'Französisch', 'fra' => 'Französisch', 'spa' => 'Spanisch', 'ita' => 'Italienisch', 'por' => 'Portugiesisch', 'dut' => 'Niederländisch',
    'nld' => 'Niederländisch', 'fry' => 'Friesisch', 'afr' => 'Afrikaans', 'swe' => 'Schwedisch', 'dan' => 'Dänisch', 'nor' => 'Norwegisch',
    'nob' => 'Norwegisch', 'nno' => 'Norwegisch', 'ice' => 'Isländisch', 'isl' => 'Isländisch', 'fin' => 'Finnisch', 'est' => 'Estnisch', 'lav' => 'Lettisch',
    'lit' => 'Litauisch', 'pol' => 'Polnisch', 'cze' => 'Tschechisch', 'ces' => 'Tschechisch', 'slo' => 'Slowakisch', 'slk' => 'Slowakisch',
    'slv' => 'Slowenisch', 'hrv' => 'Kroatisch', 'srp' => 'Serbisch', 'bos' => 'Bosnisch', 'mac' => 'Mazedonisch', 'mkd' => 'Mazedonisch', 'bul' => 'Bulgarisch',
    'rum' => 'Rumänisch', 'ron' => 'Rumänisch', 'hun' => 'Ungarisch', 'alb' => 'Albanisch', 'sqi' => 'Albanisch', 'gre' => 'Griechisch', 'ell' => 'Griechisch',
    'grc' => 'Altgriechisch', 'lat' => 'Latein', 'rus' => 'Russisch', 'ukr' => 'Ukrainisch', 'bel' => 'Belarussisch', 'tur' => 'Türkisch',
    'aze' => 'Aserbaidschanisch', 'geo' => 'Georgisch', 'kat' => 'Georgisch', 'arm' => 'Armenisch', 'hye' => 'Armenisch', 'heb' => 'Hebräisch',
    'ara' => 'Arabisch', 'per' => 'Persisch', 'fas' => 'Persisch', 'kur' => 'Kurdisch', 'urd' => 'Urdu', 'hin' => 'Hindi', 'ben' => 'Bengalisch',
    'tam' => 'Tamil', 'pan' => 'Panjabi', 'san' => 'Sanskrit', 'chi' => 'Chinesisch', 'zho' => 'Chinesisch', 'jpn' => 'Japanisch', 'kor' => 'Koreanisch',
    'vie' => 'Vietnamesisch', 'tha' => 'Thailändisch', 'ind' => 'Indonesisch', 'may' => 'Malaiisch', 'msa' => 'Malaiisch', 'mon' => 'Mongolisch',
    'swa' => 'Suaheli', 'amh' => 'Amharisch', 'baq' => 'Baskisch', 'eus' => 'Baskisch', 'cat' => 'Katalanisch', 'glg' => 'Galicisch', 'wel' => 'Walisisch',
    'cym' => 'Walisisch', 'gle' => 'Irisch', 'gla' => 'Schottisch-Gälisch', 'mlt' => 'Maltesisch', 'ltz' => 'Luxemburgisch', 'rom' => 'Romani',
    'epo' => 'Esperanto', 'kaz' => 'Kasachisch', 'uzb' => 'Usbekisch', 'tgl' => 'Tagalog',
];

/** SRU-Antwort sicher laden: nur UTF-8, ohne DTD und ohne Netzzugriff (null = unbrauchbar) */
function gl_art_dnb_dom(string $xml): ?DOMDocument {
    // nur UTF-8 (in anderen Kodierungen sähe die Textprüfung eine DTD nicht)
    if ($xml === '' || str_contains($xml, "\0") || !mb_check_encoding($xml, 'UTF-8') || !class_exists('DOMDocument')) return null;
    if (preg_match('/^(?:\xEF\xBB\xBF)?<\?xml[^>]*\bencoding\s*=\s*["\'](?!utf-8["\'])/i', $xml)) return null;
    if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) return null;
    $d = new DOMDocument();
    $old = libxml_use_internal_errors(true);
    $ok = $d->loadXML($xml, LIBXML_NONET);
    libxml_clear_errors(); libxml_use_internal_errors($old);
    return $ok && $d->doctype === null ? $d : null;
}
/** Text aus einem Katalogfeld: Nichtsortierzeichen weg, zusammengesetzte Umlaute */
function gl_art_marc_text(string $s, int $max = 300): string {
    $s = str_replace(["\u{0098}", "\u{009c}"], '', mb_scrub($s, 'UTF-8'));
    if (class_exists('Normalizer')) $s = Normalizer::normalize($s, Normalizer::FORM_C) ?: $s;
    return gl_art_text($s, $max);
}
/** Verweise nur auf die Server der DNB, immer https */
function gl_art_dnb_link(string $url): string {
    $url = (string)preg_replace('#^http://#i', 'https://', trim($url));
    return strlen($url) <= 300 && preg_match('#^https://(d-nb\.info|deposit\.dnb\.de)/[A-Za-z0-9/_.,:;=&?%~+-]+$#D', $url) ? $url : '';
}
/** ein MARC-Datensatz → Buch (null = ohne Titel) */
function gl_art_marc_record(DOMElement $rec): ?array {
    $f = []; $ctl = [];
    foreach ($rec->childNodes as $el) {
        if (!$el instanceof DOMElement) continue;
        if ($el->localName === 'controlfield') $ctl[$el->getAttribute('tag')] = $el->textContent;
        if ($el->localName !== 'datafield') continue;
        $sub = [];
        foreach ($el->childNodes as $s) if ($s instanceof DOMElement && $s->localName === 'subfield') $sub[$s->getAttribute('code')][] = $s->textContent;
        $f[$el->getAttribute('tag')][] = ['i1' => $el->getAttribute('ind1'), 'i2' => $el->getAttribute('ind2'), 's' => $sub];
    }
    $one = fn(array $d, string $c, int $max = 300): string => gl_art_marc_text($d['s'][$c][0] ?? '', $max);
    $all = function (string $tag, string $c, int $max = 120) use ($f): array {
        $out = [];
        foreach ($f[$tag] ?? [] as $d) foreach ($d['s'][$c] ?? [] as $v) if (($t = gl_art_marc_text($v, $max)) !== '') $out[] = $t;
        return array_values(array_unique($out));
    };
    $t = $f['245'][0] ?? null;
    if (!$t) return null;
    $title = $one($t, 'a');
    foreach (['n', 'p', 'b'] as $c) if (($x = $one($t, $c)) !== '') $title .= ($c === 'b' ? ' : ' : '. ') . $x;
    if ($title === '') return null;
    // Personen: Verfasser getrennt von den übrigen Mitwirkenden
    $authors = []; $others = [];
    foreach (['100', '700', '110', '710'] as $tag) foreach ($f[$tag] ?? [] as $d) {
        $name = $one($d, 'a', 120);
        if ($name === '') continue;
        $role = $one($d, '4', 10); $word = $one($d, 'e', 40);
        if ($role === 'aut' || (($tag === '100' || $tag === '110') && $role === '')) $authors[] = $name;
        else $others[] = $word !== '' ? $name . ' (' . $word . ')' : $name;
    }
    if (!$authors) $authors = array_splice($others, 0, 4);
    $pub = null;
    foreach ($f['264'] ?? [] as $d) if ($d['i2'] === '1') { $pub = $d; break; }
    $pub = $pub ?? ($f['264'][0] ?? $f['260'][0] ?? null);
    preg_match('/\d{4}/', $pub ? $one($pub, 'c', 20) : '', $year);
    $series = [];
    foreach ($f['490'] ?? [] as $d) if (($n = $one($d, 'a', 150)) !== '') $series[] = ($v = $one($d, 'v', 30)) !== '' ? $n . ' (' . $v . ')' : $n;
    $codes = $all('041', 'a', 3) ?: [substr($ctl['008'] ?? '', 35, 3)];
    $lang = array_values(array_unique(array_filter(array_map(fn($c) => GL_ART_LANG[$c] ?? '', $codes), 'strlen')));
    $from = array_values(array_filter(array_map(fn($c) => GL_ART_LANG[$c] ?? '', $all('041', 'h', 3)), 'strlen'));
    $subjects = [];
    foreach (['689', '650', '651', '655', '653', '600', '610'] as $tag) foreach ($all($tag, 'a', 80) as $s) if ($s[0] !== '(') $subjects[] = $s;   // „(Produktform)…“, „(VLB-WN)…“ sind keine Schlagwörter
    $ddc = [];
    foreach ($all('082', 'a', 20) as $v) if (preg_match('/^(\d{3}(\.\d+)?|B|K|S)$/D', $v)) $ddc[] = $v;
    $links = [];
    foreach ($f['856'] ?? [] as $d) {
        $url = gl_art_dnb_link((string)($d['s']['u'][0] ?? ''));
        $label = $one($d, '3', 40);
        if ($url !== '' && in_array($label, ['Inhaltsverzeichnis', 'Inhaltstext', 'Verlagsangaben', 'Rezension', 'Ausführliche Beschreibung', 'Klappentext'], true) && !isset($links[$label])) $links[$label] = ['label' => $label, 'url' => $url];
    }
    $isbns = [];
    foreach ($all('020', 'a', 30) as $v) { $v = (string)preg_replace('/[^0-9Xx]/', '', $v); if (strlen($v) === 13) $isbns[] = $v; }
    $editions = [];
    foreach ($all('776', 'z', 30) as $v) { $v = (string)preg_replace('/[^0-9X]/i', '', $v); if (strlen($v) === 13 && !in_array($v, $isbns, true)) $editions[] = $v; }
    $ismn = '';
    foreach ($f['024'] ?? [] as $d) if ($d['i1'] === '2' && ($v = $one($d, 'a', 30)) !== '') $ismn = $v;
    $issn = $all('022', 'a', 12)[0] ?? '';
    $id = trim((string)($ctl['001'] ?? ''));
    return [
        'title' => mb_substr($title, 0, 300), 'author' => implode('; ', array_slice(array_unique($authors), 0, 4)), 'contributors' => array_slice(array_values(array_unique($others)), 0, 6),
        'publisher' => $pub ? $one($pub, 'b', 150) : '', 'place' => $pub ? $one($pub, 'a', 80) : '', 'year' => $year[0] ?? '',
        'edition' => isset($f['250']) ? $one($f['250'][0], 'a', 80) : '', 'series' => array_slice($series, 0, 3),
        'extent' => isset($f['300']) ? $one($f['300'][0], 'a', 80) : '', 'language' => implode(', ', array_slice($lang, 0, 4)), 'translated_from' => implode(', ', array_slice($from, 0, 3)),
        'subjects' => array_slice(array_values(array_unique($subjects)), 0, 15), 'ddc' => array_slice($ddc, 0, 4),
        'description' => isset($f['520']) ? $one($f['520'][0], 'a', 1500) : '', 'links' => array_values($links),
        'isbn' => $isbns[0] ?? '', 'editions' => array_slice(array_values(array_unique($editions)), 0, 6),
        'issn' => preg_match('/^\d{4}-\d{3}[\dX]$/D', $issn) ? $issn : '', 'ismn' => preg_match('/^(979-0|M)[0-9 -]{8,16}$/D', $ismn) || preg_match('/^9790\d{9}$/D', $ismn) ? $ismn : '',
        'id' => preg_match('/^[0-9X-]{5,15}$/D', $id) ? $id : '',
        'online' => str_starts_with((string)($ctl['007'] ?? ''), 'cr'),
        'german' => array_intersect($codes, ['ger', 'deu']) !== [],
    ];
}
/** SRU-Antwort → Bücher, gedruckte Ausgaben vor Netz-Ausgaben ([] = nichts gefunden, null = Antwort unbrauchbar) */
function gl_art_parse_dnb_list(string $xml): ?array {
    if (($d = gl_art_dnb_dom($xml)) === null) return null;
    $count = $d->getElementsByTagNameNS('http://www.loc.gov/zing/srw/', 'numberOfRecords')->item(0);
    if (!$count) return null;
    if ((int)$count->textContent === 0) return [];
    $books = [];
    foreach ($d->getElementsByTagNameNS(GL_ART_MARC, 'record') as $rec) if (($b = gl_art_marc_record($rec)) !== null) $books[] = $b;
    if (!$books) return null;
    usort($books, fn($a, $b) => $a['online'] <=> $b['online']);
    return $books;
}
/** Buch zu einer ISBN ([] = nichts gefunden, null = Antwort unbrauchbar) */
function gl_art_parse_dnb(string $xml): ?array {
    $l = gl_art_parse_dnb_list($xml);
    return $l === null ? null : ($l[0] ?? []);
}
/** Suchbegriff → CQL: nur Buchstaben und Ziffern kommen durch, jedes Wort steht in Anführungszeichen – nichts kann die Abfrage verändern ('' = nichts zu suchen) */
function gl_art_cql(string $term): string {
    $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_scrub($term, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $parts = array_map(fn($w) => '(tit="' . $w . '" or per="' . $w . '")', array_slice($words, 0, 8));
    return $parts ? implode(' and ', $parts) . ' and mat=books' : '';
}
/** Treffer einer Titel-/Autorensuche: deutschsprachige zuerst, darin gedruckt vor online, dann die neuesten; je Werk und Jahr einmal */
function gl_art_book_hits(array $books, int $max = 20): array {
    usort($books, fn($a, $b) => [!$a['german'], $a['online'], (int)$b['year']] <=> [!$b['german'], $b['online'], (int)$a['year']]);
    $out = [];
    foreach ($books as $b) {
        $k = mb_strtolower($b['title'] . '|' . $b['author'] . '|' . $b['year'] . '|' . $b['edition']);
        if (!isset($out[$k])) $out[$k] = $b;
        if (count($out) >= $max) break;
    }
    return array_values($out);
}
