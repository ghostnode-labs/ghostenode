<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Con-Rechner: alle Berechnungen in ganzen Cent.
 * Fremdwährung: je Ausgabe festgeschriebener Kurs (Kurs am Zahltag), sonst der Vorgabe-Kurs der Con je Währung; fehlt beides,
 * wird die Ausgabe nicht mitgerechnet und als „Kurs fehlt“ gemeldet (nie stillschweigend mit 1 gerechnet).
 * Teilung: Größte-Reste-Verfahren; Restcent gehen zuerst an die zahlende Person, dann in Personen-Reihenfolge.
 */

// ---------- Geld & Kurse ----------

/** Eingabe „1.234,56“ / „12.5“ → Cent */
function con_parse_cents($raw): int { return (int)round(parse_amount($raw) * 100); }

/** Kurs „0,92“ → Text „0.92“ (max. 6 Nachkommastellen) oder '' wenn unbrauchbar */
function con_rate_str($raw): string {
    if (is_string($raw)) { $s = str_replace([' ', ','], ['', '.'], trim($raw)); if (!preg_match('/^\d{1,3}(\.\d{1,10})?$|^\.\d{1,10}$/', $s)) return ''; $f = (float)$s; }
    else $f = (float)$raw;
    if (!is_finite($f) || $f <= 0 || $f > 100 || round($f * 1000000) < 1) return '';
    return rtrim(rtrim(number_format($f, 6, '.', ''), '0'), '.');
}

function con_micro(string $rate): int { return (int)round((float)$rate * 1000000); }

/** Cent × Kurs (kaufmännisch gerundet) */
function con_fx(int $cents, int $micro): int {
    $sign = $cents < 0 ? -1 : 1;
    return $sign * intdiv(abs($cents) * $micro + 500000, 1000000);
}

/** Vorgabe-Kurs der Con für eine Währung (Millionstel) oder null */
function con_rate_for(array $con, string $cur): ?int {
    if ($cur === 'EUR') return 1000000;
    $r = con_rate_str($con['rates'][$cur] ?? '');
    return $r === '' ? null : con_micro($r);
}

/** Geld anzeigen (Cent → „1.234,56 €“) */
function con_money(int $cents): string { return number_format($cents / 100, 2, ',', '.') . ' €'; }

/** Betrag in der Währung der Ausgabe */
function con_money_cur(int $cents, string $cur): string {
    return $cur === 'EUR' ? con_money($cents) : number_format($cents / 100, 2, ',', '.') . ' ' . (CON_CURRENCIES[$cur] ?? $cur);
}

/** Cent → Eingabefeld „1234,56“ */
function con_input(int $cents): string { return number_format($cents / 100, 2, ',', ''); }

/** Bereits bezahlte Cent (Währung der Ausgabe) */
function con_paid_cents(array $e): int {
    if ($e['status'] === 'paid') return (int)$e['cents'];
    $s = 0;
    foreach ($e['payments'] as $p) $s += (int)($p['cents'] ?? 0);
    return max(0, min((int)$e['cents'], $s));
}

/**
 * EUR-Werte einer Ausgabe: ['total','paid','open'] in Cent oder null, wenn ein benötigter Kurs fehlt.
 */
function con_exp_eur(array $con, array $e): ?array {
    $total = (int)$e['cents'];
    $cur = (string)$e['currency'];
    $own = con_rate_str($e['rate'] ?? '');
    $base = $own !== '' ? con_micro($own) : con_rate_for($con, $cur);
    $paid = 0; $acc = 0;
    foreach ($e['payments'] as $p) {
        $c = max(0, min((int)($p['cents'] ?? 0), $total - $acc));
        if ($c === 0) continue;
        $pr = con_rate_str($p['rate'] ?? '');
        $m = $cur === 'EUR' ? 1000000 : ($pr !== '' ? con_micro($pr) : $base);
        if ($m === null) return null;
        $paid += con_fx($c, $m);
        $acc += $c;
    }
    $rest = $total - $acc;
    $restEur = 0;
    if ($rest !== 0) {
        $m = $cur === 'EUR' ? 1000000 : $base;
        if ($m === null) return null;
        $restEur = con_fx($rest, $m);
    }
    if ($e['status'] === 'paid') { $paid += $restEur; $restEur = 0; }
    return ['total' => $paid + $restEur, 'paid' => $paid, 'open' => $restEur];
}

// ---------- Teilung ----------

/** Wer teilt sich eine Ausgabe? (leer = alle) */
function con_split(array $con, array $e): array {
    $ids = array_column($con['people'], 'id');
    $split = array_values(array_intersect($ids, (array)($e['split'] ?? [])));
    return $split ?: $ids;
}

/** Gewichte je beteiligter Person */
function con_weights(array $con, array $e): array {
    $mode = isset(CON_SPLIT_MODES[$e['split_mode'] ?? '']) ? $e['split_mode'] : 'equal';
    $w = [];
    if ($mode !== 'equal') foreach ($con['people'] as $p) { $v = (int)($e['split_values'][$p['id']] ?? 0); if ($v > 0) $w[$p['id']] = $v; }
    if (!$w) foreach (con_split($con, $e) as $id) $w[$id] = 1;
    return $w;
}

/** $total Cent nach Gewichten verteilen; Summe der Anteile = $total (auch bei Resten) */
function con_distribute(int $total, array $weights, string $payer = ''): array {
    $sum = array_sum($weights);
    if (!$weights || $sum <= 0) return [];
    $sign = $total < 0 ? -1 : 1;
    $abs = abs($total);
    $out = []; $rem = []; $given = 0; $pos = 0;
    foreach ($weights as $id => $w) {
        $part = intdiv($abs, $sum) * $w;
        $tail = ($abs % $sum) * $w;
        $out[$id] = $part + intdiv($tail, $sum);
        $rem[] = [$tail % $sum, (string)$id === $payer ? 0 : 1, $pos++, $id];
        $given += $out[$id];
    }
    usort($rem, function ($a, $b) { return [$b[0], $a[1], $a[2]] <=> [$a[0], $b[1], $b[2]]; });
    for ($i = 0; $given < $abs; $i++, $given++) $out[$rem[$i % count($rem)][3]]++;
    foreach ($out as &$v) $v *= $sign;
    return $out;
}

// ---------- Daten & Phasen ----------

/** Y-m-d (gültiges Datum) oder '' – 2027-02-30 ist ungültig */
function con_date(string $s): string {
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $s : '';
}

function con_days_text(int $n): string { return $n . ($n === 1 ? ' Tag' : ' Tage'); }
function con_nights_text(int $n): string { return $n . ($n === 1 ? ' Nacht' : ' Nächte'); }

/** Ganze Tage zwischen zwei Daten (UTC, damit Sommerzeit nicht stört) */
function con_diff_days(string $from, string $to): int {
    $u = new DateTimeZone('UTC');
    return (int)(new DateTimeImmutable($from, $u))->diff(new DateTimeImmutable($to, $u))->format('%r%a');
}

function con_add_days(string $date, int $n): string {
    return (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify(($n < 0 ? '' : '+') . $n . ' days')->format('Y-m-d');
}

/** Ein Jahr weiter; 29.02. wird zum 28.02. (nicht zum 01.03.) */
function con_add_year(string $date, int $years = 1): string {
    if (con_date($date) === '') return '';
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    $y += $years;
    if (!checkdate($m, $d, $y)) $d = 28;
    return sprintf('%04d-%02d-%02d', $y, $m, $d);
}

function con_today(): string { return date('Y-m-d'); }

/** n Monate weiter; der Tag wird auf das Monatsende begrenzt (31.01. + 1 = 28./29.02.) */
function con_add_months(string $date, int $n): string {
    if (con_date($date) === '') return '';
    [$y, $m, $d] = array_map('intval', explode('-', $date));
    $first = (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), new DateTimeZone('UTC')))->modify('+' . $n . ' months');
    return $first->format('Y-m-') . sprintf('%02d', min($d, (int)$first->format('t')));
}

const CON_REPEAT = ['' => 'einmalig', 'day' => 'jeden Tag', 'week' => 'jede Woche', 'month' => 'jeden Monat', 'year' => 'jedes Jahr'];

/** Nächste Fälligkeit einer wiederkehrenden Aufgabe: immer nach $today */
function con_next_due(string $due, string $repeat, ?string $today = null): string {
    $today = $today ?: con_today();
    $due = con_date($due) ?: $today;
    $start = $due;
    for ($i = 1; $i < 5000; $i++) {
        if ($repeat === 'day') $next = con_add_days($start, $i);
        elseif ($repeat === 'week') $next = con_add_days($start, 7 * $i);
        elseif ($repeat === 'month') $next = con_add_months($start, $i);
        elseif ($repeat === 'year') $next = con_add_year($start, $i);
        else return $due;
        if ($next > $today && $next > $due) return $next;
    }
    return $due;
}

/** Aufgaben: offene zuerst, nach Fälligkeit (ohne Datum zuletzt) */
function con_tasks(array $con): array {
    $list = $con['tasks'] ?? [];
    usort($list, function ($a, $b) { return [(int)!empty($a['done']), $a['due'] === '' ? '9999' : $a['due'], $a['title']] <=> [(int)!empty($b['done']), $b['due'] === '' ? '9999' : $b['due'], $b['title']]; });
    return $list;
}

function con_days(array $con, ?string $today = null): array {
    $today = $today ?: con_today();
    $s = con_date((string)$con['start']);
    $e = con_date((string)$con['end']) ?: $s;
    $out = ['days' => 0, 'nights' => 0, 'until' => null, 'phase' => 'unknown', 'day_no' => 0, 'left' => 0];
    if ($s === '') return $out;
    if ($e < $s) $e = $s;
    $out['nights'] = con_diff_days($s, $e);
    $out['days'] = $out['nights'] + 1;
    $out['until'] = con_diff_days($today, $s);
    if ($today < $s) $out['phase'] = 'before';
    elseif ($today <= $e) { $out['phase'] = 'running'; $out['day_no'] = con_diff_days($s, $today) + 1; $out['left'] = con_diff_days($today, $e) + 1; }
    else $out['phase'] = 'after';
    return $out;
}

// ---------- Kennzahlen ----------

/** Alles, was die Seite braucht – Beträge in EUR-Cent */
function con_calc(array $con, ?string $today = null): array {
    $today = $today ?: con_today();
    $people = array_column($con['people'], null, 'id');
    $me = 'me';
    foreach ($con['people'] as $p) if (!empty($p['me'])) $me = $p['id'];
    $zero = array_fill_keys(array_keys($people), 0);
    $r = ['me' => $me, 'total' => 0, 'paid' => 0, 'open' => 0, 'planned' => 0, 'my' => 0, 'my_paid' => 0, 'my_open' => 0, 'my_planned' => 0,
          'by_cat' => [], 'my_by_cat' => [], 'actual_by_cat' => [], 'plan_by_cat' => [],
          'balance' => $zero, 'balance_after' => $zero, 'paid_by' => $zero, 'share' => $zero,
          'dues' => [], 'by_day' => [], 'missing' => [], 'deposit_open' => 0, 'deposit_total' => 0, 'spent_today' => 0];
    foreach ($con['expenses'] as $e) {
        $v = con_exp_eur($con, $e);
        if ($v === null) { $r['missing'][] = $e; continue; }
        if (!empty($e['deposit'])) {   // Pfand/Kaution kommt zurück: eigene Zahl, nie in Kosten oder Abrechnung
            $r['deposit_total'] += $v['total'];
            if (($e['returned'] ?? '') === '') $r['deposit_open'] += $v['total'];
            continue;
        }
        $st = $e['status'];
        $payer = isset($people[$e['payer']]) ? $e['payer'] : $me;
        $w = con_weights($con, $e);
        $sp = con_distribute($v['paid'], $w, $payer);
        $so = con_distribute($v['open'], $w, $payer);
        $plan = $st === 'planned' ? $v['open'] : 0;
        $booked = $st === 'planned' ? 0 : $v['open'];
        $r['total'] += $v['total'];
        $r['paid'] += $v['paid'];
        $r['open'] += $booked;
        $r['planned'] += $plan;
        $r['by_cat'][$e['category']] = ($r['by_cat'][$e['category']] ?? 0) + $v['total'];
        $r['balance'][$payer] += $v['paid'];
        $r['paid_by'][$payer] += $v['paid'];
        $r['balance_after'][$payer] += $v['paid'] + $booked;
        foreach ($w as $pid => $_) {
            $a = $sp[$pid] ?? 0; $b = $so[$pid] ?? 0;
            $r['share'][$pid] += $a + $b;
            $r['balance'][$pid] -= $a;
            $r['balance_after'][$pid] -= $a + ($st === 'planned' ? 0 : $b);
        }
        $mine = ($sp[$me] ?? 0) + ($so[$me] ?? 0);
        $r['my'] += $mine;
        $r['my_paid'] += $sp[$me] ?? 0;
        if ($st === 'planned') $r['my_planned'] += $so[$me] ?? 0; else $r['my_open'] += $so[$me] ?? 0;
        if (isset($w[$me])) {
            $r['my_by_cat'][$e['category']] = ($r['my_by_cat'][$e['category']] ?? 0) + $mine;
            $act = ($sp[$me] ?? 0) + ($st === 'planned' ? 0 : ($so[$me] ?? 0));
            if ($act) $r['actual_by_cat'][$e['category']] = ($r['actual_by_cat'][$e['category']] ?? 0) + $act;
            if ((int)$e['plan_cents'] > 0 && !empty($e['cents'])) {
                $pv = (int)round($v['total'] * (int)$e['plan_cents'] / (int)$e['cents']);
                $r['plan_by_cat'][$e['category']] = ($r['plan_by_cat'][$e['category']] ?? 0) + (con_distribute($pv, $w, $payer)[$me] ?? 0);
            }
        }
        if ($st !== 'planned' && $e['date'] !== '') $r['by_day'][$e['date']] = ($r['by_day'][$e['date']] ?? 0) + $v['total'];
        if ($st !== 'planned' && $e['date'] === $today && !in_array($e['category'], CON_FIXED_CATS, true)) $r['spent_today'] += $mine;
        if ($st === 'open') $r['dues'][] = $e + ['eur' => $v['open']];
    }
    // bereits geleistete Ausgleichszahlungen
    foreach ($con['settlements'] as $s) {
        if (!isset($people[$s['from']]) || !isset($people[$s['to']])) continue;
        foreach (['balance', 'balance_after'] as $k) { $r[$k][$s['from']] += (int)$s['cents']; $r[$k][$s['to']] -= (int)$s['cents']; }
    }
    usort($r['dues'], function ($a, $b) { return [$a['due'] === '' ? '9999' : $a['due']] <=> [$b['due'] === '' ? '9999' : $b['due']]; });
    arsort($r['by_cat']);
    ksort($r['by_day']);
    $r['transfers'] = con_settle($r['balance']);
    $r['transfers_after'] = con_settle($r['balance_after']);
    $d = con_days($con, $today);
    $r['days'] = $d;
    $r['budget'] = (int)round((float)$con['budget'] * 100);
    foreach ((array)$con['cat_budgets'] as $k => $v) if ((float)$v > 0 && isset(CON_CATS[$k])) $r['plan_by_cat'][$k] = (int)round((float)$v * 100);
    $r['plan_total'] = $r['budget'] > 0 ? $r['budget'] : array_sum($r['plan_by_cat']);
    $r['rest'] = $r['budget'] - $r['my'];
    $r['ratio'] = $r['budget'] > 0 ? $r['my'] / $r['budget'] * 100 : ($r['my'] > 0 ? 100 : 0);
    $r['buffer_pct'] = max(0, min(100, (int)$con['buffer_pct']));
    $r['forecast'] = $r['my'] + (int)round($r['my_planned'] * $r['buffer_pct'] / 100);
    // Was noch aufzubringen ist: mein Anteil an allem Unbezahlten plus das, was ich anderen schulde
    $r['need'] = $r['my'] - $r['my_paid'] + max(0, -$r['balance'][$me]);
    $months = $d['until'] !== null && $d['until'] > 0 ? max(1, $d['until'] / 30.4375) : null;
    $r['save_month'] = $months ? (int)ceil($r['need'] / $months) : null;
    $r['save_week'] = $months ? (int)ceil($r['need'] / max(1, $d['until'] / 7)) : null;
    // Tagesbudget vor Ort: Unverbrauchtes verteilt sich auf die restlichen Tage
    $r['daily'] = null; $r['left_today'] = null;
    if ($d['phase'] === 'running' && $r['budget'] > 0) {
        $committed = ($r['my_paid'] + $r['my_open']) - $r['spent_today'];
        $r['daily'] = intdiv(max(0, $r['budget'] - $committed), max(1, $d['left']));
        $r['left_today'] = $r['daily'] - $r['spent_today'];
    }
    $wish = array_filter($con['wishlist'], function ($w) { return empty($w['bought']); });
    $r['wish_open'] = array_sum(array_map(function ($w) { return (int)round((float)$w['price'] * 100); }, $wish));
    $r['wish_count'] = count($wish);
    $r['pack'] = [count(array_filter($con['packing'], function ($p) { return !empty($p['done']); })), count($con['packing'])];
    $r['pack_back'] = count(array_filter($con['packing'], function ($p) { return !empty($p['done_back']); }));
    return $r;
}

/** Ausgleichszahlungen: wenige Überweisungen, damit alle Salden 0 werden (Cent) */
function con_settle(array $balance): array {
    $cred = []; $debt = [];
    foreach ($balance as $id => $b) { if ($b > 0) $cred[$id] = $b; elseif ($b < 0) $debt[$id] = -$b; }
    arsort($cred);
    arsort($debt);
    $out = [];
    foreach ($debt as $d => $amount) {
        foreach ($cred as $c => $have) {
            if ($amount <= 0) break;
            if ($cred[$c] <= 0) continue;
            $pay = min($amount, $cred[$c]);
            $out[] = ['from' => (string)$d, 'to' => (string)$c, 'cents' => $pay];
            $amount -= $pay;
            $cred[$c] -= $pay;
        }
    }
    return $out;
}

/** Die eine große Aussage der Übersicht: ['label','value' (Cent|null),'sub','phase'] */
function con_headline(array $con, array $r): array {
    $d = $r['days'];
    if ($d['phase'] === 'running') {
        if ($r['left_today'] !== null) return ['label' => $r['left_today'] < 0 ? 'Heute drüber' : 'Heute noch', 'value' => abs($r['left_today']), 'over' => $r['left_today'] < 0,
            'sub' => 'Tagesbudget ' . con_money($r['daily']) . ' · ' . con_days_text((int)$d['left']) . ' übrig', 'phase' => 'running'];
        return ['label' => 'Heute ausgegeben', 'value' => $r['spent_today'], 'over' => false, 'sub' => 'Mit einem Budget gibt es ein Tagesbudget.', 'phase' => 'running'];
    }
    if ($d['phase'] === 'after' || $con['status'] === 'done') {
        $cost = $r['my_paid'] + $r['my_open'];
        $parts = [];
        if ($r['plan_total'] > 0) { $diff = $r['plan_total'] - $cost; $parts[] = ($diff >= 0 ? 'unter Plan ' : 'über Plan ') . con_money(abs($diff)); }
        $bal = $r['balance'][$r['me']] ?? 0;
        $parts[] = $bal === 0 ? 'Ausgleich erledigt' : ($bal < 0 ? 'du schuldest noch ' : 'du bekommst noch ') . con_money(abs($bal));
        return ['label' => 'Gekostet', 'value' => $cost, 'over' => $r['plan_total'] > 0 && $cost > $r['plan_total'], 'sub' => implode(' · ', $parts), 'phase' => 'after'];
    }
    if ($r['need'] <= 0) return ['label' => $r['my'] > 0 ? 'Alles bezahlt' : 'Noch nichts geplant', 'value' => $r['my'] > 0 ? 0 : null, 'over' => false,
        'sub' => $r['my'] > 0 ? 'Für diesen Plan ist nichts mehr offen.' : ($con['art'] === 'con' ? 'Der Schnellstart schätzt, was die Con kostet.' : 'Die erste Ausgabe eintragen, dann rechnet der Planer mit.'), 'phase' => 'before'];
    $label = 'Du brauchst noch';
    $sub = $d['until'] !== null && $d['until'] > 0 ? 'bis ' . date('d.m.Y', strtotime($con['start'])) . ($r['save_month'] ? ' · ' . con_money($r['save_month']) . '/Monat' : '') : 'für diesen Plan';
    return ['label' => $label, 'value' => $r['need'], 'over' => false, 'sub' => $sub, 'phase' => 'before'];
}

/** Nächste Schritte nach Dringlichkeit: [['date','kind','text','cents'?]] */
function con_next(array $con, array $r, ?string $today = null): array {
    $today = $today ?: con_today();
    $names = array_column($con['people'], 'name', 'id');
    $out = [];
    foreach ($r['dues'] as $e) $out[] = ['kind' => 'due', 'date' => $e['due'], 'id' => $e['id'], 'title' => $e['title'], 'cents' => $e['eur'], 'late' => $e['due'] !== '' && $e['due'] < $today];
    foreach ($con['expenses'] as $e) if ($e['cancel_until'] !== '' && $e['cancel_until'] >= $today) $out[] = ['kind' => 'cancel', 'date' => $e['cancel_until'], 'id' => $e['id'], 'title' => $e['title'], 'cents' => null, 'late' => false];
    $d = $r['days'];
    [$done, $all] = $r['pack'];
    if ($all && $done < $all && $d['phase'] === 'before' && $d['until'] <= 14) $out[] = ['kind' => 'pack', 'date' => con_date($con['start']) ? con_add_days($con['start'], -1) : '', 'id' => '', 'title' => '', 'cents' => null, 'late' => false, 'count' => $all - $done];
    foreach ($con['tasks'] ?? [] as $t) if (empty($t['done']) && $t['due'] !== '' && con_diff_days($today, $t['due']) <= 30) $out[] = ['kind' => 'task', 'date' => $t['due'], 'id' => $t['id'], 'title' => $t['title'], 'cents' => null, 'late' => $t['due'] < $today];
    foreach ($r['transfers'] as $t) $out[] = ['kind' => 'settle', 'date' => '', 'id' => '', 'title' => ($names[$t['from']] ?? '?') . ' → ' . ($names[$t['to']] ?? '?'), 'cents' => $t['cents'], 'late' => false];
    usort($out, function ($a, $b) { return [$a['late'] ? 0 : 1, $a['date'] === '' ? '9999' : $a['date']] <=> [$b['late'] ? 0 : 1, $b['date'] === '' ? '9999' : $b['date']]; });
    return $out;
}

/** Programmpunkte mit Beginn/Ende als Zeitpunkte (Ende vor Beginn = nach Mitternacht) und Überschneidungs-Kennzeichen */
function con_schedule(array $con): array {
    $list = [];
    foreach ($con['schedule'] as $s) {
        $s += ['date' => '', 'time' => '', 'end' => '', 'title' => '', 'place' => '', 'note' => '', 'fav' => false];
        $from = $s['date'] && $s['time'] ? $s['date'] . ' ' . $s['time'] : '';
        $to = '';
        if ($from !== '') {
            $to = $s['end'] !== '' ? ($s['end'] <= $s['time'] ? con_add_days($s['date'], 1) : $s['date']) . ' ' . $s['end'] : (new DateTimeImmutable($from, new DateTimeZone('UTC')))->modify('+1 hour')->format('Y-m-d H:i');
        }
        $list[] = $s + ['from' => $from, 'to' => $to, 'overlap' => false];
    }
    usort($list, function ($a, $b) { return [$a['date'], $a['time']] <=> [$b['date'], $b['time']]; });
    $n = count($list);
    for ($i = 0; $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++) {
        if ($list[$i]['from'] !== '' && $list[$j]['from'] !== '' && $list[$i]['from'] < $list[$j]['to'] && $list[$j]['from'] < $list[$i]['to']) { $list[$i]['overlap'] = true; $list[$j]['overlap'] = true; }
    }
    return $list;
}

/**
 * „Was wäre wenn“ (ohne zu speichern): $persons Personen mehr/weniger im Zimmer, $nights Nächte mehr/weniger.
 * Hotel (mein Anteil) wird je Nacht und Kopfzahl umgelegt, Essen je Tag, alles andere bleibt. Liefert ['my'=>Cent].
 */
function con_whatif(array $con, array $r, int $persons, int $nights): array {
    $d = $r['days'];
    $n = max(1, $d['nights']);
    $days = max(1, $d['days']);
    $people = 1;
    foreach ($con['expenses'] as $e) if ($e['category'] === 'hotel') $people = max($people, count(con_weights($con, $e)));
    if ($people === 1) $people = max(1, count($con['people']));
    $newPeople = max(1, $people + $persons);
    $newNights = max(0, $n + $nights);
    $hotel = $r['my_by_cat']['hotel'] ?? 0;
    $food = $r['my_by_cat']['food'] ?? 0;
    $hotelNew = intdiv($hotel * $newNights * $people + intdiv($n * $newPeople, 2), $n * $newPeople);
    $foodNew = intdiv($food * max(1, $days + $nights) + intdiv($days, 2), $days);
    return ['my' => $r['my'] - $hotel - $food + $hotelNew + $foodNew];
}
