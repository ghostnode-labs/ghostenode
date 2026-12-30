<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Testhilfe: Attrappen der Artikel-Anbieter (nie ein echter Abruf). $GLOBALS['__gl_art_calls'] zählt die Adressen mit. */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
function gl_art_fake_off(string $number): array {
    $img = 'https://images.openfoodfacts.org/images/products/400/638/133/3931/';
    return ['code' => $number, 'status' => 1, 'product' => ['code' => $number, 'product_type' => 'food', 'product_name' => 'Test Spread', 'product_name_de' => 'Test-Aufstrich <img src=x onerror=alert(1)>',
        'generic_name_de' => 'Nuss-Nougat-Creme &quot;Test&quot;', 'brands' => 'Testmarke', 'quantity' => '500 g', 'categories_tags' => ['en:spreads', 'en:hazelnut-spreads'],
        'categories_tags_de' => ['Brotaufstriche', 'en:Hazelnut spreads'], 'ingredients_text_de' => 'Zucker, Palmöl, HASELNÜSSE 13 %', 'ingredients_n' => 8, 'unknown_ingredients_n' => 1,
        'ingredients_analysis_tags' => ['en:palm-oil', 'en:non-vegan', 'en:vegetarian'], 'additives_tags' => ['en:e322'], 'additives_tags_de' => ['E322 - Lecithine'],
        'allergens_tags_de' => ['Milch', 'Schalenfrüchte'], 'traces_tags_de' => [], 'labels_tags_de' => ['Glutenfrei'], 'nutriscore_grade' => 'e', 'nova_group' => 4, 'ecoscore_grade' => 'd',
        'nutrient_levels' => ['fat' => 'high', 'sugars' => 'high', 'salt' => 'low'], 'nutrition_data_per' => '100g', 'serving_size' => '15 g',
        'nutriments' => ['energy-kj_100g' => 2252, 'energy-kcal_100g' => 539, 'energy-kcal_serving' => 81, 'fat_100g' => 30.9, 'saturated-fat_100g' => 10.6, 'carbohydrates_100g' => 57.5, 'sugars_100g' => 56.3,
            'proteins_100g' => 6.3, 'salt_100g' => 0.107, 'calcium_100g' => 0.12, 'vitamin-d_100g' => 0.0000025, 'caffeine_100g' => 0.032, 'alcohol_100g' => 1.2, 'sugars_prepared_100g' => 5],
        'origins' => 'EU und Nicht-EU', 'manufacturing_places' => 'Deutschland', 'packaging_tags_de' => ['en:jar: clear glass (recycle in glass bin)', 'en:jar: clear glass (recycle)', 'en:lid: plastic (recycle in sorting bin)', 'en:zz-thing: unobtainium'], 'compared_to_category' => 'en:cocoa-spreads', 'packaging_text_de' => 'Glas in den Altglascontainer.',
        'countries_tags_de' => ['Deutschland', 'Österreich'], 'stores' => 'Testmarkt,Beispielladen', 'completeness' => 0.675, 'last_modified_t' => 1780758133,
        'image_front_url' => $img . 'front_de.1.400.jpg', 'image_ingredients_url' => $img . 'ingredients_de.2.400.jpg', 'image_nutrition_url' => $img . 'nutrition_de.3.400.jpg']];
}
/** wie 4260644048943: schlecht erkannter Zutatentext, HTML-kodierte Zeichen */
function gl_art_fake_unreadable(string $number): array {
    return ['code' => $number, 'status' => 1, 'product' => ['code' => $number, 'product_type' => 'food', 'product_name' => 'Sirup &quot;Vegan&quot; &amp; mehr',
        'ingredients_text' => 'More DE: Durchschliche Kepro &quot;Une syrup', 'ingredients_n' => 8, 'unknown_ingredients_n' => 8, 'ingredients_analysis_tags' => ['en:palm-oil-free', 'en:vegan', 'en:vegetarian'],
        'additives_tags' => ['en:e330'], 'nova_group' => 4, 'ingredients_sweeteners_n' => 2, 'allergens_tags_de' => [], 'labels_tags_de' => ['Vegan']]];
}
function gl_art_fake_marc(string $title, string $isbn, string $idn, bool $online = false, string $lang = 'ger', string $year = '2016'): string {
    $df = function (string $tag, array $subs, string $i1 = ' ', string $i2 = ' '): string {
        $x = '<datafield tag="' . $tag . '" ind1="' . $i1 . '" ind2="' . $i2 . '">';
        foreach ($subs as [$c, $v]) $x .= '<subfield code="' . $c . '">' . htmlspecialchars($v, ENT_XML1) . '</subfield>';
        return $x . '</datafield>';
    };
    return '<record><recordSchema>MARC21-xml</recordSchema><recordData><record xmlns="http://www.loc.gov/MARC21/slim" type="Bibliographic"><leader>00000nam a2200000uc 4500</leader>'
        . '<controlfield tag="001">' . $idn . '</controlfield><controlfield tag="007">' . ($online ? 'cr||||||||||||' : 'tu') . '</controlfield><controlfield tag="008">160723s2016    gw |||||o|||| 00||||ger  </controlfield>'
        . $df('020', [['a', $isbn]]) . $df('041', [['a', $lang], ['h', 'fre']]) . $df('082', [['a', '830'], ['a', 'B']], '7', '4')
        . $df('100', [['a', 'Schenk, Sylvie'], ['4', 'aut']], '1') . $df('245', [['a', $title], ['b', 'Roman']], '1', '0') . $df('250', [['a', '1. Auflage']])
        . $df('264', [['a', 'München'], ['b', 'Hanser, Carl'], ['c', $year]], ' ', '1') . $df('300', [['a', '160 Seiten']]) . $df('490', [['a', 'Testreihe'], ['v', '7']], '0')
        . $df('520', [['a', 'Ein Buch &amp; seine Geschichte.']]) . $df('653', [['a', '(VLB-WN)1111']]) . $df('689', [['a', 'Frankreich']], '0', '0') . $df('700', [['a', 'Muster, Erika'], ['e', 'Übersetzer'], ['4', 'trl']], '1')
        . $df('776', [['z', '9783446254206']], '0', '8') . $df('856', [['3', 'Inhaltstext'], ['u', 'http://deposit.dnb.de/cgi-bin/dokserv?id=abc&prov=M']], '4', '2') . $df('856', [['3', 'Inhaltstext'], ['u', 'https://evil.example/x']], '4', '2')
        . '</record></recordData></record>';
}
function gl_art_fake_dnb(bool $found, string $title = 'Schnell, dein Leben'): string {
    $recs = $found ? gl_art_fake_marc($title, '9783446254190', '1107954711', true) . gl_art_fake_marc($title, '9783446254190', '1100000001') : '';
    return '<?xml version="1.0" encoding="UTF-8"?><searchRetrieveResponse xmlns="http://www.loc.gov/zing/srw/"><version>1.1</version><numberOfRecords>' . ($found ? 2 : 0) . '</numberOfRecords><records>' . $recs . '</records></searchRetrieveResponse>';
}
function gl_art_fake_jpeg(): string {
    $im = imagecreatetruecolor(120, 180); imagefill($im, 0, 0, imagecolorallocate($im, 200, 120, 40));
    ob_start(); imagejpeg($im); return (string)ob_get_clean();
}
function gl_art_fake_hits(): array {
    return ['count' => 3, 'products' => [
        ['code' => '4006381333931', 'product_name' => 'Test-Aufstrich', 'brands' => 'Testmarke', 'quantity' => '500 g', 'nutriscore_grade' => 'e'],
        ['code' => '96385074', 'product_name_de' => 'Zweiter &quot;Aufstrich&quot;', 'brands' => 'Andere', 'nutriscore_grade' => 'b'],
        ['code' => 'abc', 'product_name' => 'kaputt'], 'nix']];
}
$GLOBALS['__net_resolve'] = fn(string $h): array => ['93.184.216.34'];
$GLOBALS['__net_http'] = function (string $method, string $url, string $ip, array $headers, string $body): array {
    $GLOBALS['__gl_art_calls'][] = $url;
    $json = fn(array $j, int $code = 200): array => ['code' => $code, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode($j)];
    if (str_starts_with($url, 'https://services.dnb.de/sru/dnb?')) return ['code' => 200, 'headers' => ['content-type' => 'text/xml'], 'body' => gl_art_fake_dnb(str_contains($url, '9783446254190') || str_contains($url, 'tit%3D'))];
    if (str_starts_with($url, 'https://images.openfoodfacts.org/')) return ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => gl_art_fake_jpeg()];
    if (str_starts_with($url, 'https://world.openfoodfacts.org/cgi/search.pl?') || str_starts_with($url, 'https://world.openfoodfacts.org/api/v2/search?')) return $json(gl_art_fake_hits());
    if (preg_match('#^https://world\.openfoodfacts\.org/api/v2/product/(\d+)\?#', $url, $m)) {
        if ($m[1] === '4006381333931') return $json(gl_art_fake_off($m[1]));
        if ($m[1] === '4260644048943') return $json(gl_art_fake_unreadable($m[1]));
        return $json(['code' => $m[1], 'status' => 0, 'status_verbose' => 'product not found'], 404);
    }
    return ['code' => 500, 'headers' => [], 'body' => ''];
};
