<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLinks – Scanner: Antworten von Open Food Facts und den Schwester-Datenbanken aufbereiten (nur Lesen). Eigene Umsetzung.
 * Felder nach https://openfoodfacts.github.io/openfoodfacts-server/api/ (gelesen 2026-12-30): „…_100g“/„…_serving“ sind bei
 * Massen in Gramm normiert (Energie kJ bzw. kcal, Alkohol % vol); „…_prepared_…“ gilt für das zubereitete Produkt.
 */

const GL_ART_TAG = '/^[a-z]{2}:[\p{L}\p{N}-]{2,100}$/uD';
/** abgefragte Felder (Bildadressen bleiben serverseitig, siehe gl_article_img.php) */
const GL_ART_OFF_FIELDS = 'code,product_type,product_name,product_name_de,generic_name,generic_name_de,brands,quantity,categories_tags,categories_tags_de,compared_to_category,'
    . 'ingredients_text,ingredients_text_de,ingredients_n,unknown_ingredients_n,ingredients_analysis_tags,ingredients_sweeteners_n,ingredients_non_nutritive_sweeteners_n,'
    . 'allergens_tags,allergens_tags_de,traces_tags,traces_tags_de,additives_tags,additives_tags_de,labels_tags,labels_tags_de,nutriscore_grade,nova_group,ecoscore_grade,nutrient_levels,'
    . 'nutrition_data_per,serving_size,nutriments,origins,origins_tags_de,manufacturing_places,packaging_tags_de,packaging_text,packaging_text_de,packaging_recycling_tags_de,'
    . 'countries_tags_de,stores,periods_after_opening,completeness,last_modified_t,image_front_url,image_ingredients_url,image_nutrition_url';

/** Nährstoffe: Kennung bei OFF → [Bezeichnung, Einheit der Anzeige, Haupttabelle]. _100g ist bei mg/µg in Gramm angegeben. */
const GL_ART_NUTRIENTS = [
    'energy-kj' => ['Energie', 'kJ', 1], 'energy-kcal' => ['Energie', 'kcal', 1], 'fat' => ['Fett', 'g', 1], 'saturated-fat' => ['davon gesättigte Fettsäuren', 'g', 1],
    'monounsaturated-fat' => ['Einfach ungesättigte Fettsäuren', 'g', 0], 'polyunsaturated-fat' => ['Mehrfach ungesättigte Fettsäuren', 'g', 0],
    'omega-3-fat' => ['Omega-3-Fettsäuren', 'g', 0], 'omega-6-fat' => ['Omega-6-Fettsäuren', 'g', 0], 'omega-9-fat' => ['Omega-9-Fettsäuren', 'g', 0],
    'trans-fat' => ['Transfettsäuren', 'g', 0], 'cholesterol' => ['Cholesterin', 'mg', 0],
    'carbohydrates' => ['Kohlenhydrate', 'g', 1], 'sugars' => ['davon Zucker', 'g', 1], 'added-sugars' => ['Zugesetzter Zucker', 'g', 0],
    'sucrose' => ['Saccharose', 'g', 0], 'glucose' => ['Glukose', 'g', 0], 'fructose' => ['Fruktose', 'g', 0], 'lactose' => ['Laktose', 'g', 0], 'maltose' => ['Maltose', 'g', 0],
    'maltodextrins' => ['Maltodextrin', 'g', 0], 'starch' => ['Stärke (Nährstoff)', 'g', 0], 'polyols' => ['Mehrwertige Alkohole', 'g', 0], 'erythritol' => ['Erythrit', 'g', 0],
    'fiber' => ['Ballaststoffe', 'g', 1], 'soluble-fiber' => ['Lösliche Ballaststoffe', 'g', 0], 'insoluble-fiber' => ['Unlösliche Ballaststoffe', 'g', 0],
    'proteins' => ['Eiweiß', 'g', 1], 'casein' => ['Kasein', 'g', 0], 'serum-proteins' => ['Molkenprotein', 'g', 0],
    'salt' => ['Salz', 'g', 1], 'added-salt' => ['Zugesetztes Salz', 'g', 0], 'sodium' => ['Natrium', 'mg', 0], 'alcohol' => ['Alkohol', '% vol', 0],
    'vitamin-a' => ['Vitamin A', 'µg', 0], 'beta-carotene' => ['Beta-Carotin', 'µg', 0], 'vitamin-d' => ['Vitamin D', 'µg', 0], 'vitamin-e' => ['Vitamin E', 'mg', 0],
    'vitamin-k' => ['Vitamin K', 'µg', 0], 'vitamin-c' => ['Vitamin C', 'mg', 0], 'vitamin-b1' => ['Vitamin B1 (Thiamin)', 'mg', 0], 'vitamin-b2' => ['Vitamin B2 (Riboflavin)', 'mg', 0],
    'vitamin-pp' => ['Vitamin B3 (Niacin)', 'mg', 0], 'pantothenic-acid' => ['Pantothensäure (B5)', 'mg', 0], 'vitamin-b6' => ['Vitamin B6', 'mg', 0],
    'biotin' => ['Biotin', 'µg', 0], 'vitamin-b9' => ['Folsäure (B9)', 'µg', 0], 'folates' => ['Folat', 'µg', 0], 'vitamin-b12' => ['Vitamin B12', 'µg', 0],
    'potassium' => ['Kalium', 'mg', 0], 'chloride' => ['Chlorid', 'mg', 0], 'calcium' => ['Calcium', 'mg', 0], 'phosphorus' => ['Phosphor', 'mg', 0],
    'magnesium' => ['Magnesium', 'mg', 0], 'iron' => ['Eisen', 'mg', 0], 'zinc' => ['Zink', 'mg', 0], 'copper' => ['Kupfer', 'mg', 0], 'manganese' => ['Mangan', 'mg', 0],
    'fluoride' => ['Fluorid', 'mg', 0], 'selenium' => ['Selen', 'µg', 0], 'chromium' => ['Chrom', 'µg', 0], 'molybdenum' => ['Molybdän', 'µg', 0], 'iodine' => ['Jod', 'µg', 0],
    'bicarbonate' => ['Hydrogencarbonat', 'mg', 0], 'silica' => ['Kieselsäure', 'mg', 0], 'caffeine' => ['Koffein', 'mg', 0], 'taurine' => ['Taurin', 'mg', 0],
    'inositol' => ['Inositol', 'mg', 0], 'carnitine' => ['Carnitin', 'mg', 0], 'cocoa' => ['Kakao', '%', 0],
    'fruits-vegetables-nuts' => ['Obst, Gemüse, Nüsse', '%', 0], 'fruits-vegetables-legumes' => ['Obst, Gemüse, Hülsenfrüchte', '%', 0],
];

/** übliche Verpackungsformen, Materialien und Entsorgungswege (OFF liefert sie oft englisch) → Deutsch */
const GL_ART_PACK = [
    'bag' => 'Beutel', 'bottle' => 'Flasche', 'box' => 'Schachtel', 'can' => 'Dose', 'canister' => 'Dose', 'cap' => 'Verschluss', 'bottle cap' => 'Flaschenverschluss', 'capsule' => 'Kapsel', 'card' => 'Karte',
    'container' => 'Behälter', 'cup' => 'Becher', 'film' => 'Folie', 'jar' => 'Glasgefäß', 'label' => 'Etikett', 'lid' => 'Deckel', 'net' => 'Netz', 'pot' => 'Becher', 'pouch' => 'Standbeutel', 'seal' => 'Siegelfolie',
    'sleeve' => 'Banderole', 'tray' => 'Schale', 'tube' => 'Tube', 'wrapper' => 'Umhüllung', 'packet' => 'Päckchen', 'sachet' => 'Portionsbeutel', 'straw' => 'Trinkhalm', 'cork' => 'Korken', 'spoon' => 'Löffel', 'backing' => 'Trägerfolie',
    'brick' => 'Getränkekarton', 'tetra pak' => 'Getränkekarton',
    'glass' => 'Glas', 'clear glass' => 'Weißglas', 'green glass' => 'Grünglas', 'brown glass' => 'Braunglas', 'coloured glass' => 'Buntglas', 'colored glass' => 'Buntglas',
    'plastic' => 'Kunststoff', 'pet 1 polyethylene terephthalate' => 'PET', 'pet polyethylene terephthalate' => 'PET', 'hdpe 2 high density polyethylene' => 'HDPE', 'ldpe 4 low density polyethylene' => 'LDPE', 'pp 5 polypropylene' => 'PP', 'ps 6 polystyrene' => 'Polystyrol',
    'paper' => 'Papier', 'cardboard' => 'Karton', 'paperboard' => 'Karton', 'corrugated cardboard' => 'Wellpappe', 'non corrugated cardboard' => 'Vollpappe', 'paper or cardboard' => 'Papier oder Karton',
    'metal' => 'Metall', 'aluminium' => 'Aluminium', 'aluminum' => 'Aluminium', 'heavy aluminium' => 'Aluminium', 'light aluminium' => 'dünnes Aluminium', 'steel' => 'Stahl', 'tinplate' => 'Weißblech', 'wood' => 'Holz', 'composite material' => 'Verbundmaterial', 'cork material' => 'Kork',
    'recycle' => 'recyceln', 'recycle in glass bin' => 'in den Altglascontainer', 'recycle in sorting bin' => 'in die Wertstofftonne', 'discard' => 'in den Restmüll', 'discard in trash bin' => 'in den Restmüll', 'throw away' => 'in den Restmüll',
    'reuse' => 'wiederverwenden', 'return to store' => 'im Laden zurückgeben', 'return to the store' => 'im Laden zurückgeben', 'deposit' => 'Pfand', 'compost' => 'kompostieren', 'recycle in paper bin' => 'ins Altpapier',
];
/** ein Teil einer Verpackungsangabe → [Text, bekannt] */
function gl_art_pack_word(string $s): array {
    $k = trim(mb_strtolower(str_replace(['-', '_'], ' ', (string)preg_replace('/^\s*[a-z]{2}:/', '', $s))));
    return isset(GL_ART_PACK[$k]) ? [GL_ART_PACK[$k], true] : [trim($s), false];
}
/** „jar: clear glass (recycle in glass bin)“ → Form, Material, Entsorgung; gleiche Form+Material nur einmal */
function gl_art_packaging(array $tags): array {
    $out = [];
    foreach ($tags as $t) {
        $t = trim((string)preg_replace('/^\s*[a-z]{2}:/', '', $t));
        $form = $t; $material = ''; $way = '';
        if (preg_match('/^([^:()]+?)\s*(?::\s*([^()]*?))?\s*(?:\(([^()]*)\))?$/uD', $t, $m)) [$form, $material, $way] = [$m[1], $m[2] ?? '', $m[3] ?? ''];
        $f = gl_art_pack_word($form);
        $mat = $material !== '' ? gl_art_pack_word($material) : null;
        $key = mb_strtolower($f[0] . '|' . ($mat[0] ?? ''));
        $out[$key] ??= ['f' => $f, 'm' => $mat, 'w' => []];
        if ($way !== '') { $w = gl_art_pack_word($way); if (!in_array($w, $out[$key]['w'], true)) $out[$key]['w'][] = $w; }
    }
    // „recyceln“ neben einem genauen Weg ist überflüssig
    foreach ($out as &$e) if (count($e['w']) > 1) $e['w'] = array_values(array_filter($e['w'], fn($w) => $w[0] !== 'recyceln'));
    return array_values($out);
}
/** Zahl im erlaubten Bereich oder null */
function gl_art_num($v, float $max = 100000): ?float {
    return (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) && (float)$v >= 0 && (float)$v < $max ? (float)$v : null;
}
function gl_art_nutrition(array $n): array {
    $rows = [];
    foreach (GL_ART_NUTRIENTS as $key => [$label, $unit, $main]) {
        $factor = $unit === 'mg' ? 1000 : ($unit === 'µg' ? 1000000 : 1);
        $row = [];
        foreach (['a' => '_100g', 'b' => '_serving', 'c' => '_prepared_100g', 'd' => '_prepared_serving'] as $col => $suffix) {
            $v = gl_art_num($n[$key . $suffix] ?? null);
            if ($v !== null) $row[$col] = round($v * $factor, 3);
        }
        if ($row) $rows[] = ['l' => $label, 'u' => $unit, 'm' => $main] + $row;
    }
    return $rows;
}
/** erlaubte Bildadresse bei den vier Anbietern (sonst '') */
function gl_art_img_url($v): string {
    if (!is_string($v) || strlen($v) > 300) return '';
    return preg_match('#^https://images\.(openfoodfacts|openbeautyfacts|openpetfoodfacts|openproductsfacts)\.org/images/products/[A-Za-z0-9/_.-]+\.(jpe?g|png|webp)$#D', $v) && !str_contains($v, '..') ? $v : '';
}
/** Schlagworte „de:…“, „en:…“ → saubere Liste ohne Doppelte */
function gl_art_tags(array $p, string $de, string $plain = '', int $n = 30): array {
    $v = $p[$de] ?? null;
    if (!is_array($v) || !$v) $v = $plain !== '' ? ($p[$plain] ?? []) : [];
    return array_values(array_unique(gl_art_list($v, $n)));
}
/** E-Nummern mit Name, wenn der Anbieter einen liefert: „E330 – Citronensäure“ */
function gl_art_additives(array $p): array {
    $ids = is_array($p['additives_tags'] ?? null) ? array_values($p['additives_tags']) : [];
    $names = is_array($p['additives_tags_de'] ?? null) ? array_values($p['additives_tags_de']) : [];
    $out = [];
    foreach (array_slice($ids, 0, 40) as $i => $id) {
        if (!is_string($id) || !preg_match('/^en:e(\d{3,4}[a-z]{0,4})$/D', $id, $m)) continue;
        $e = 'E' . $m[1];
        $name = count($names) === count($ids) ? gl_art_text($names[$i] ?? '', 80) : '';
        $name = trim((string)preg_replace('/^(?:[a-z]{2}:)?\s*e\s?\d{3,4}[a-z]{0,4}\s*(?:[-–:]\s*)?/i', '', $name));
        $out[] = $name !== '' ? $e . ' – ' . $name : $e;
    }
    return array_values(array_unique($out));
}
/** Antwort von Open Food Facts → Angaben für die Anzeige (null = Antwort unbrauchbar) */
function gl_art_parse_off(array $j): ?array {
    $p = $j['product'] ?? null;
    if ((int)(is_scalar($j['status'] ?? null) ? $j['status'] : 0) !== 1 || !is_array($p)) return null;
    $first = function (int $max, string ...$keys) use ($p): string { foreach ($keys as $k) { $v = gl_art_text($p[$k] ?? '', $max); if ($v !== '') return $v; } return ''; };
    $score = strtolower($first(20, 'nutriscore_grade'));
    $eco = strtolower($first(20, 'ecoscore_grade'));
    $type = is_string($p['product_type'] ?? null) ? $p['product_type'] : 'food';
    $type = in_array($type, ['food', 'beauty', 'petfood', 'product'], true) ? $type : 'food';
    // schlecht erkannter Zutatentext: alles, was daraus abgeleitet ist, ist keine Aussage
    $total = (int)(gl_art_num($p['ingredients_n'] ?? null) ?? 0);
    $unknown = (int)(gl_art_num($p['unknown_ingredients_n'] ?? null) ?? 0);
    $bad = $total >= 3 && $unknown / $total >= 0.6;
    $analysis = [];
    foreach (!$bad && is_array($p['ingredients_analysis_tags'] ?? null) ? $p['ingredients_analysis_tags'] : [] as $t)
        if (in_array($t, ['en:vegan', 'en:non-vegan', 'en:maybe-vegan', 'en:vegetarian', 'en:non-vegetarian', 'en:maybe-vegetarian', 'en:palm-oil-free', 'en:palm-oil', 'en:may-contain-palm-oil'], true)) $analysis[] = substr($t, 3);
    $nova = (int)(gl_art_num($p['nova_group'] ?? null) ?? 0);
    $levels = [];
    $nl = is_array($p['nutrient_levels'] ?? null) ? $p['nutrient_levels'] : [];
    foreach (['fat', 'saturated-fat', 'sugars', 'salt'] as $k) if (in_array($nl[$k] ?? null, ['low', 'moderate', 'high'], true)) $levels[] = [$k, $nl[$k]];
    $cats = is_array($p['categories_tags'] ?? null) ? array_values(array_filter($p['categories_tags'], fn($c) => is_string($c) && preg_match(GL_ART_TAG, $c))) : [];
    $compared = $p['compared_to_category'] ?? null;
    $category = is_string($compared) && preg_match(GL_ART_TAG, $compared) ? $compared : ($cats ? $cats[count($cats) - 1] : '');
    // nächsthöhere Kategorie: steht in der Rangfolge direkt davor (für „Ähnliche“, wenn die genaue nichts Besseres hat)
    $at = array_search($category, $cats, true);
    $upper = $at ? $cats[$at - 1] : '';
    $packaging = gl_art_tags($p, 'packaging_tags_de', '', 15);
    $recycling = $first(800, 'packaging_text_de') ?: ($packaging ? '' : $first(800, 'packaging_text'));
    if ($recycling === '' && !$packaging) $recycling = implode(', ', array_map(fn($t) => gl_art_pack_word($t)[0], gl_art_tags($p, 'packaging_recycling_tags_de', '', 10)));
    $pao = preg_match('/(\d{1,3})\s*(?:-\s*)?m\b/i', $first(30, 'periods_after_opening'), $m) ? (int)$m[1] : 0;
    $done = gl_art_num($p['completeness'] ?? null, 1.11);
    $mod = (int)(gl_art_num($p['last_modified_t'] ?? null, 9999999999) ?? 0);
    $img = [];
    foreach (['front' => 'image_front_url', 'ingredients' => 'image_ingredients_url', 'nutrition' => 'image_nutrition_url'] as $k => $f) if (($u = gl_art_img_url($p[$f] ?? null)) !== '') $img[$k] = $u;
    $stores = array_values(array_filter(array_map(fn($s) => gl_art_text($s, 80), explode(',', $first(400, 'stores'))), 'strlen'));
    return [
        'type' => $type,
        'name' => $first(200, 'product_name_de', 'product_name', 'generic_name_de'),
        'generic' => $first(200, 'generic_name_de', 'generic_name'),
        'brand' => $first(200, 'brands'),
        'quantity' => $first(80, 'quantity'),
        'categories' => array_slice(gl_art_list($p['categories_tags_de'] ?? [], 40), -4),
        'category' => $category, 'category_up' => $upper,
        'ingredients' => $first(3000, 'ingredients_text_de', 'ingredients_text'),
        'unreadable' => $bad,
        'allergens' => gl_art_tags($p, 'allergens_tags_de', 'allergens_tags'),
        'traces' => gl_art_tags($p, 'traces_tags_de', 'traces_tags'),
        'labels' => gl_art_tags($p, 'labels_tags_de', 'labels_tags'),
        'analysis' => $analysis,
        'additives' => $bad ? [] : gl_art_additives($p),
        'sweeteners' => $bad ? 0 : (int)max(gl_art_num($p['ingredients_sweeteners_n'] ?? null, 100) ?? 0, gl_art_num($p['ingredients_non_nutritive_sweeteners_n'] ?? null, 100) ?? 0),
        'nova' => !$bad && $nova >= 1 && $nova <= 4 ? $nova : 0,
        'nutriscore' => preg_match('/^[a-e]$/D', $score) ? $score : '',
        'ecoscore' => preg_match('/^(a-plus|[a-f])$/D', $eco) ? $eco : '',
        'levels' => $levels,
        'per' => ($p['nutrition_data_per'] ?? '') === '100ml' ? '100ml' : '100g',
        'serving' => $first(80, 'serving_size'),
        'nutrition' => gl_art_nutrition(is_array($p['nutriments'] ?? null) ? $p['nutriments'] : []),
        'origins' => $first(300, 'origins') ?: implode(', ', gl_art_tags($p, 'origins_tags_de')),
        'made_in' => $first(300, 'manufacturing_places'),
        'packaging' => gl_art_packaging($packaging),
        'recycling' => $recycling,
        'countries' => gl_art_tags($p, 'countries_tags_de', '', 30),
        'stores' => implode(', ', array_slice($stores, 0, 15)),
        'pao' => $pao,
        'completeness' => $done === null ? null : (int)round(min(1, $done) * 100),
        'modified' => $mod,
        'img' => $img,
    ];
}
/** Treffer einer Suche → kurze Liste; nur Nummern, die auch nachgeschlagen werden können */
function gl_art_parse_hits(array $j, int $max = 20): ?array {
    if (!is_array($j['hits'] ?? null)) return null;
    $out = [];
    foreach ($j['hits'] as $p) {
        if (!is_array($p)) continue;
        $code = is_string($p['code'] ?? null) || is_int($p['code'] ?? null) ? (string)$p['code'] : '';
        if (preg_match('/^\d{12}$/D', $code)) $code = '0' . $code;
        if (!gl_art_valid('product', $code) || isset($out[$code])) continue;
        $name = gl_art_text($p['product_name_de'] ?? '') ?: gl_art_text($p['product_name'] ?? '');
        if ($name === '') continue;
        $score = strtolower(gl_art_text($p['nutriscore_grade'] ?? '', 20));
        // Marken kommen als Liste „xx:name“, oft klein geschrieben
        $brand = implode(', ', array_map(fn($b) => $b === mb_strtolower($b) ? mb_convert_case($b, MB_CASE_TITLE, 'UTF-8') : $b, gl_art_list($p['brands'] ?? [], 3)));
        $out[$code] = ['number' => $code, 'name' => $name, 'brand' => mb_substr($brand, 0, 80), 'quantity' => gl_art_text($p['quantity'] ?? '', 40),
            'nutriscore' => preg_match('/^[a-e]$/D', $score) ? $score : ''];
        if (count($out) >= $max) break;
    }
    return array_values($out);
}
