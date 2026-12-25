<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Schnellstart „Was kostet mich die Con?“: eine Rechnung für Vorschau und Übernahme (Cent).
 * Eingaben (Geld als Text in EUR): name, start, end, nights, persons (Reisegruppe), per_room, room_night (Zimmer je Nacht),
 * travel_mode (bahn|flug|auto), travel_price (je Person, hin und zurück), km (einfach), consumption, fuel, extra, ticket, food_day, den, buffer.
 */

function con_estimate_input(array $p): array {
    $s = function (string $k, int $max = 80) use ($p) { return mb_substr(trim(is_string($p[$k] ?? '') ? (string)($p[$k] ?? '') : ''), 0, $max); };
    $int = function (string $k, int $min, int $max, int $def) use ($s) { $v = $s($k, 6); return $v === '' ? $def : max($min, min($max, (int)$v)); };
    $money = function (string $k) use ($s) { return max(0, min(CON_MAX_CENTS, con_parse_cents($s($k, 20)))); };
    $num = function (string $k, float $def) use ($s) { $v = $s($k, 12); return $v === '' ? $def : max(0, min(100000, (float)str_replace(',', '.', $v))); };
    $start = con_date($s('start', 10)); $end = con_date($s('end', 10));
    $nights = $start !== '' && $end !== '' && $end >= $start ? con_diff_days($start, $end) : $int('nights', 0, 60, 3);
    $persons = $int('persons', 1, 50, 1);
    return ['name' => $s('name'), 'start' => $start, 'end' => $end !== '' && $start !== '' && $end < $start ? '' : $end, 'nights' => min(60, $nights), 'days' => min(61, $nights + 1),
            'persons' => $persons, 'per_room' => max(1, min($int('per_room', 1, 10, 1), $persons)), 'room_night' => $money('room_night'),
            'travel_mode' => in_array($s('travel_mode', 8), ['bahn', 'flug', 'auto'], true) ? $s('travel_mode', 8) : 'bahn', 'travel_price' => $money('travel_price'),
            'km' => $num('km', 0), 'consumption' => $num('consumption', 6.5), 'fuel' => $money('fuel'), 'extra' => $money('extra'),
            'ticket' => $money('ticket'), 'food_day' => $money('food_day'), 'den' => $money('den'), 'buffer' => $int('buffer', 0, 100, 10)];
}

/** @return array ['rows'=>[…], 'sub'=>Cent, 'buffer'=>Cent, 'my'=>Cent, 'group'=>Cent, 'per_person'=>Cent, 'per_day'=>Cent, 'in'=>Eingaben] */
function con_estimate(array $in): array {
    $rows = [];
    $add = function (string $cat, string $title, int $mine, int $group, string $per = '', int $qty = 0, int $unit = 0) use (&$rows) {
        if ($mine > 0 || $group > 0) $rows[] = compact('cat', 'title', 'mine', 'group', 'per', 'qty', 'unit');
    };
    $n = $in['persons']; $pr = $in['per_room'];
    if ($in['room_night'] > 0 && $in['nights'] > 0) {
        $mine = intdiv($in['nights'] * $in['room_night'] + intdiv($pr, 2), $pr);
        $rooms = intdiv($n + $pr - 1, $pr);
        $title = 'Hotel (' . $in['nights'] . ' Nächte' . ($pr > 1 ? ', 1/' . $pr . ' Zimmer' : '') . ')';
        $add('hotel', $title, $mine, $in['nights'] * $in['room_night'] * $rooms, $pr === 1 ? 'night' : '', $pr === 1 ? $in['nights'] : 0, $pr === 1 ? $in['room_night'] : 0);
    }
    if ($in['travel_mode'] === 'auto') {
        $fuel = (int)round($in['km'] * 2 / 100 * $in['consumption'] * $in['fuel']);
        $total = $fuel + $in['extra'];
        $add('travel', 'Anreise Auto (' . (int)round($in['km'] * 2) . ' km)', intdiv($total + intdiv($n, 2), $n), $total);
    } else $add('travel', $in['travel_mode'] === 'flug' ? 'Flug hin und zurück' : 'Bahn hin und zurück', $in['travel_price'], $in['travel_price'] * $n);
    $add('ticket', 'Ticket', $in['ticket'], $in['ticket'] * $n);
    if ($in['food_day'] > 0) $add('food', 'Essen & Trinken', $in['food_day'] * $in['days'], $in['food_day'] * $in['days'] * $n, 'day', $in['days'], $in['food_day']);
    $add('merch', 'Dealers-Den-Limit', $in['den'], $in['den'] * $n);
    $sub = array_sum(array_column($rows, 'mine'));
    $gsub = array_sum(array_column($rows, 'group'));
    $buf = (int)round($sub * $in['buffer'] / 100);
    $my = $sub + $buf;
    $group = $gsub + (int)round($gsub * $in['buffer'] / 100);
    return ['rows' => $rows, 'sub' => $sub, 'buffer' => $buf, 'my' => $my, 'group' => $group, 'per_person' => intdiv($group + intdiv($n, 2), $n), 'per_day' => intdiv($my + intdiv($in['days'], 2), $in['days']), 'in' => $in];
}

/** Schätzung als geplante Ausgaben (mein Anteil) in eine bestehende oder neue Con; liefert deren ID */
function con_estimate_apply(array &$data, string $cid, array $p): string {
    $est = con_estimate(con_estimate_input($p));
    if (!$est['rows']) throw new InvalidArgumentException('Die Schätzung ist leer – bitte Kosten eintragen.');
    $in = $est['in'];
    $target = is_string($p['target'] ?? '') ? (string)($p['target'] ?? '') : '';
    $i = $target === '' ? null : con_index($data, $target);
    if ($i === null) {
        $data['plans'][] = con_blank(['art' => 'con', 'name' => $in['name'] ?: 'Neue Con', 'start' => $in['start'], 'end' => $in['end']]);
        $i = count($data['plans']) - 1;
    }
    $con = &$data['plans'][$i];
    if (!$con['start']) $con['start'] = $in['start'];
    if (!$con['end']) $con['end'] = $in['end'];
    $con['buffer_pct'] = $in['buffer'];
    $me = 'me';
    foreach ($con['people'] as $x) if (!empty($x['me'])) $me = $x['id'];
    foreach ($est['rows'] as $row) {
        if ($row['mine'] <= 0) continue;
        $per = $row['per'] !== '' && $row['unit'] * $row['qty'] === $row['mine'] ? $row['per'] : '';
        $con['expenses'][] = con_exp_fill(['id' => con_id('e'), 'title' => $row['title'], 'amount' => $row['mine'] / 100, 'cents' => $row['mine'], 'category' => $row['cat'], 'status' => 'planned',
            'date' => con_today(), 'payer' => $me, 'split' => [$me], 'plan_cents' => $row['mine'], 'per' => $per, 'qty' => $per ? $row['qty'] : 0, 'unit_cents' => $per ? $row['unit'] : 0]);
    }
    return $con['id'];
}

/** Werte aus früheren eigenen Cons als Vorschlag: ['room_night'=>['cents','from'], …] */
function con_suggestions(array $data): array {
    $cons = $data['plans'];
    usort($cons, function ($a, $b) { return [$b['start'] ?: '', $b['created']] <=> [$a['start'] ?: '', $a['created']]; });
    $out = [];
    foreach ($cons as $c) {
        $r = con_calc($c);
        $d = $r['days'];
        $my = $r['my_by_cat'];
        $vals = ['room_night' => $d['nights'] > 0 && !empty($my['hotel']) ? intdiv($my['hotel'], $d['nights']) : 0,
                 'ticket' => $my['ticket'] ?? 0, 'travel_price' => $my['travel'] ?? 0,
                 'food_day' => $d['days'] > 0 && !empty($my['food']) ? intdiv($my['food'], $d['days']) : 0,
                 'den' => ($my['merch'] ?? 0) + ($my['art'] ?? 0)];
        foreach ($vals as $k => $v) if ($v > 0 && !isset($out[$k])) $out[$k] = ['cents' => $v, 'from' => $c['name']];
    }
    return $out;
}

/** Namen für die Con-Auswahl: eigene Cons und die Conventions aus dem Furry Hub */
function con_known_names(array $data): array {
    $names = array_column($data['plans'], 'name');
    try {
        if (!defined('FURHUB_EMBED')) define('FURHUB_EMBED', true);
        $cats = (static function () { return include APP_ROOT . '/furry.php'; })();
        foreach (is_array($cats) ? $cats : [] as $cat => $links) {
            if (stripos((string)$cat, 'Convention') === false && stripos((string)$cat, 'Furcon') === false) continue;
            foreach ($links as $l) if (empty($l['nsfw']) && !empty($l['title'])) $names[] = trim((string)preg_replace('/\s*\([^)]*\)\s*$/u', '', (string)$l['title']));
        }
    } catch (Throwable $e) { /* Vorschläge sind nie Pflicht */ }
    return array_values(array_unique($names));
}
