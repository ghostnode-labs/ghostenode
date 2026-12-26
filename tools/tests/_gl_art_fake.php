<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Testhilfe: Attrappen der Artikel-Anbieter (nie ein echter Abruf). $GLOBALS['__gl_art_calls'] zählt die Adressen mit. */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
function gl_art_fake_off(string $number): array {
    return ['code' => $number, 'status' => 1, 'product' => ['code' => $number, 'product_type' => 'food', 'product_name' => 'Test Spread', 'product_name_de' => 'Test-Aufstrich <img src=x onerror=alert(1)>',
        'brands' => 'Testmarke', 'quantity' => '500 g', 'categories_tags_de' => ['Brotaufstriche', 'en:Hazelnut spreads'], 'ingredients_text_de' => 'Zucker, Palmöl, HASELNÜSSE 13 %',
        'allergens_tags_de' => ['Milch', 'Schalenfrüchte'], 'traces_tags_de' => [], 'nutriscore_grade' => 'e', 'nutrition_data_per' => '100g',
        'nutriments' => ['energy-kj_100g' => 2252, 'energy-kcal_100g' => 539, 'fat_100g' => 30.9, 'saturated-fat_100g' => 10.6, 'carbohydrates_100g' => 57.5, 'sugars_100g' => 56.3, 'proteins_100g' => 6.3, 'salt_100g' => 0.107]]];
}
function gl_art_fake_dnb(bool $found): string {
    $rec = '<record><recordData><dc xmlns:dnb="http://d-nb.de/standards/dnbterms" xmlns="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dc:title>Schnell, dein Leben : Roman / Sylvie Schenk</dc:title><dc:creator>Schenk, Sylvie [Verfasser]</dc:creator><dc:publisher>München : Hanser</dc:publisher><dc:date>2016</dc:date>'
        . '<dc:identifier xsi:type="dnb:IDN">1107954711</dc:identifier></dc></recordData></record>';
    return '<?xml version="1.0" encoding="UTF-8"?><searchRetrieveResponse xmlns="http://www.loc.gov/zing/srw/"><version>1.1</version><numberOfRecords>' . ($found ? 1 : 0) . '</numberOfRecords><records>' . ($found ? $rec : '') . '</records></searchRetrieveResponse>';
}
$GLOBALS['__net_resolve'] = fn(string $h): array => ['93.184.216.34'];
$GLOBALS['__net_http'] = function (string $method, string $url, string $ip, array $headers, string $body): array {
    $GLOBALS['__gl_art_calls'][] = $url;
    if (str_starts_with($url, 'https://services.dnb.de/sru/dnb?')) return ['code' => 200, 'headers' => ['content-type' => 'text/xml'], 'body' => gl_art_fake_dnb(str_contains($url, '9783446254190'))];
    if (preg_match('#^https://world\.openfoodfacts\.org/api/v2/product/(\d+)\?#', $url, $m)) {
        if ($m[1] === '4006381333931') return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode(gl_art_fake_off($m[1]))];
        return ['code' => 404, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode(['code' => $m[1], 'status' => 0, 'status_verbose' => 'product not found'])];
    }
    return ['code' => 500, 'headers' => [], 'body' => ''];
};
