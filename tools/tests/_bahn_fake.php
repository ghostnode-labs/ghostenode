<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test-Hilfe (nur Tests): Attrappe für Transitous – Antworten aus tools/tests/bahn_fixtures (gekürzte echte Antworten), Zeiten auf „morgen“
 * verschoben. Es geht nichts ins Netz. $GLOBALS['BAHN_FAKE'] steuert Fehlerfälle: code, headers, raw.
 */
$GLOBALS['BAHN_FAKE'] = ['code' => 200, 'headers' => [], 'raw' => null, 'log' => []];
$GLOBALS['__net_resolve'] = fn(string $h) => $h === 'api.transitous.org' ? ['93.184.216.34'] : ['127.0.0.1'];
$GLOBALS['__net_http'] = function (string $method, string $url, string $ip, array $headers, string $body): array {
    $f = &$GLOBALS['BAHN_FAKE'];
    $f['log'][] = [$method, $url, $headers];
    if ($f['raw'] !== null) return ['code' => $f['code'], 'headers' => $f['headers'], 'body' => $f['raw']];
    if ($f['code'] !== 200) return ['code' => $f['code'], 'headers' => $f['headers'], 'body' => '{"error":"x"}'];
    $map = ['/api/v1/geocode' => 'halte', '/api/v6/plan' => 'plan', '/api/v6/trip' => 'fahrt', '/api/v6/stoptimes' => 'tafel'];
    $name = $map[(string)parse_url($url, PHP_URL_PATH)] ?? null;
    if (!$name) return ['code' => 404, 'headers' => [], 'body' => ''];
    $data = (string)file_get_contents(__DIR__ . '/bahn_fixtures/' . $name . '.json');
    if ($name === 'halte') {   // passende Namen zuerst, wie bei der echten Suche
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $list = json_decode($data, true);
        $word = (string)strtok(mb_strtolower((string)($q['text'] ?? '')), ' ');
        usort($list, fn($a, $b) => (int)!str_contains(mb_strtolower($a['name']), $word) <=> (int)!str_contains(mb_strtolower($b['name']), $word));
        $data = json_encode($list, JSON_UNESCAPED_UNICODE);
    }
    return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => $data];
};
