<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Con-Rechner: alle Änderungen. con_do() arbeitet auf den Daten innerhalb von con_transaction() – dort gesperrt und atomar.
 * Fehlerhafte Eingaben werfen InvalidArgumentException; dann wird nichts gespeichert.
 */
require_once __DIR__ . '/estimate.php';

function con_in(array $p, string $k, int $max = 200): string { return mb_substr(trim(is_string($p[$k] ?? '') ? (string)($p[$k] ?? '') : ''), 0, $max); }
function con_in_date(array $p, string $k): string { return con_date(con_in($p, $k, 10)); }
function con_in_time(array $p, string $k): string { $v = con_in($p, $k, 5); return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : ''; }
function con_in_url(array $p, string $k, int $max = 500): string {
    $u = con_in($p, $k, $max);
    if ($u !== '' && !preg_match('#^https?://#i', $u)) $u = 'https://' . $u;
    return safe_url($u) === '#' ? '' : $u;
}
/** Geldbetrag > 0 (Cent), mit Obergrenze */
function con_in_cents(array $p, string $k, bool $zero = false): int {
    $c = con_parse_cents($p[$k] ?? '');
    if ($c < 0 || (!$zero && $c === 0)) throw new InvalidArgumentException('Bitte einen Betrag über 0 eingeben.');
    if ($c > CON_MAX_CENTS) throw new InvalidArgumentException('Der Betrag ist zu groß (höchstens 1.000.000).');
    return $c;
}
function con_in_currency(array $p, string $k = 'currency'): string { $v = con_in($p, $k, 3); return isset(CON_CURRENCIES[$v]) ? $v : 'EUR'; }
function con_in_rate(array $p, string $k): string {
    $raw = con_in($p, $k, 20);
    if ($raw === '') return '';
    $r = con_rate_str($raw);
    if ($r === '') throw new InvalidArgumentException('Der Kurs muss eine Zahl über 0 und höchstens 100 sein.');
    return $r;
}

/** Bezahlte Ausgaben ohne eigenen Kurs auf den jetzigen Vorgabe-Kurs festschreiben – vor jeder Kurs-Änderung */
function con_freeze_rates(array &$con): void {
    foreach ($con['expenses'] as &$e) {
        if ($e['currency'] === 'EUR') continue;
        $m = con_rate_for($con, $e['currency']);
        if ($m === null) continue;
        $r = con_rate_str($m / 1000000);
        if ($e['status'] === 'paid' && con_rate_str($e['rate']) === '') { $e['rate'] = $r; $e['rate_auto'] = true; }
        foreach ($e['payments'] as &$p) if (con_rate_str($p['rate'] ?? '') === '') $p['rate'] = con_rate_str($e['rate']) ?: $r;
        unset($p);
    }
    unset($e);
}

/** Aus dem Formular eine Ausgabe bauen; $old = bisherige Ausgabe beim Bearbeiten */
function con_exp_from_post(array $con, array $p, ?array $old): array {
    $pids = array_column($con['people'], 'id');
    $quick = !empty($p['quick']);
    $category = isset(CON_CATS[$p['category'] ?? '']) ? $p['category'] : 'other';
    $title = con_in($p, 'title', 120);
    if ($title === '' && $quick) $title = CON_CATS[$category][1];
    if ($title === '') throw new InvalidArgumentException('Bitte eine Bezeichnung eingeben.');
    $per = isset(CON_PER[$p['per'] ?? '']) ? (string)($p['per'] ?? '') : '';
    $qty = 0; $unit = 0;
    if ($per !== '') {
        $qty = (int)con_in($p, 'qty', 6);
        if ($qty < 1) { $d = con_days($con); $qty = $per === 'night' ? $d['nights'] : $d['days']; }
        if ($qty < 1 || $qty > 366) throw new InvalidArgumentException('Bitte die Anzahl der Nächte bzw. Tage angeben.');
        $unit = con_in_cents($p, 'unit');
        $cents = $unit * $qty;
        if ($cents > CON_MAX_CENTS) throw new InvalidArgumentException('Der Betrag ist zu groß (höchstens 1.000.000).');
    } else $cents = con_in_cents($p, 'amount');
    $currency = con_in_currency($p);
    $status = isset(CON_EXP_STATUS[$p['status'] ?? '']) ? $p['status'] : 'paid';
    $mode = isset(CON_SPLIT_MODES[$p['split_mode'] ?? '']) ? $p['split_mode'] : 'equal';
    $split = array_values(array_intersect($pids, (array)($p['split'] ?? [])));
    $values = [];
    if ($mode !== 'equal') {
        foreach ($pids as $pid) {
            $raw = trim((string)(($p['split_val'][$pid] ?? '')));
            if ($raw === '') continue;
            if ($mode === 'shares') $v = (int)round((float)str_replace(',', '.', $raw) * 100);
            elseif ($mode === 'percent') $v = (int)round((float)str_replace(['%', ','], ['', '.'], $raw) * 100);
            else $v = con_parse_cents($raw);
            if ($v < 0 || $v > CON_MAX_CENTS) throw new InvalidArgumentException('Ungültiger Anteil bei der Aufteilung.');
            if ($v > 0) $values[$pid] = $v;
        }
        if (!$values) throw new InvalidArgumentException('Bitte Anteile eintragen.');
        if ($mode === 'percent' && array_sum($values) !== 10000) throw new InvalidArgumentException('Die Prozente müssen zusammen 100 ergeben.');
        if ($mode === 'fixed' && array_sum($values) !== $cents) throw new InvalidArgumentException('Die festen Beträge müssen zusammen den Gesamtbetrag ergeben.');
        $split = array_keys($values);
    }
    if (count($split) === count($pids)) $split = [];
    if ($quick) $split = !empty($p['share_all']) ? [] : [($con['_me'] ?? 'me')];
    $paidBefore = $old ? array_sum(array_column($old['payments'], 'cents')) : 0;
    if ($old && $old['payments'] && $currency !== $old['currency']) throw new InvalidArgumentException('Erst die Teilzahlungen löschen, dann die Währung ändern.');
    if ($paidBefore > $cents) throw new InvalidArgumentException('Es ist schon mehr bezahlt worden als der neue Betrag.');
    if ($status === 'planned' && $paidBefore > 0) throw new InvalidArgumentException('Es gibt schon Teilzahlungen – bitte erst löschen.');
    if ($status !== 'paid' && $paidBefore > 0 && $paidBefore >= $cents) throw new InvalidArgumentException('Es ist schon alles gezahlt – bitte erst die Zahlungen löschen.');
    $rate = $currency === 'EUR' ? '' : con_in_rate($p, 'rate');
    $auto = false;
    if ($status !== 'paid' && $old && !empty($old['rate_auto']) && $rate === $old['rate']) $rate = '';   // Kurs vom Zahltag gilt nicht für Offenes
    if ($rate === '' && $old && $currency === $old['currency'] && !empty($old['rate_auto']) && $status === 'paid') { $rate = $old['rate']; $auto = true; }
    if ($rate === '' && $status === 'paid' && $currency !== 'EUR' && ($m = con_rate_for($con, $currency)) !== null) { $rate = con_rate_str($m / 1000000); $auto = true; }
    $e = ['title' => $title, 'amount' => $cents / 100, 'cents' => $cents, 'currency' => $currency, 'category' => $category, 'status' => $status,
          'date' => con_in_date($p, 'date') ?: con_today(), 'due' => con_in_date($p, 'due'), 'method' => isset(CON_METHODS[con_in($p, 'method', 20)]) ? con_in($p, 'method', 20) : '',
          'payer' => in_array($p['payer'] ?? '', $pids, true) ? $p['payer'] : ($con['_me'] ?? 'me'), 'split' => $split, 'split_mode' => $mode, 'split_values' => $values,
          'docs' => mb_substr((string)($p['docs'] ?? ''), 0, 4000), 'rate' => $rate, 'rate_auto' => $auto, 'cancel_until' => con_in_date($p, 'cancel_until'),
          'deposit' => !empty($p['deposit']), 'returned' => con_in_date($p, 'returned'), 'per' => $per, 'qty' => $qty, 'unit_cents' => $unit];
    $e['plan_cents'] = $status !== 'paid' ? $cents : (int)($old['plan_cents'] ?? 0);
    return $e;
}

/** Fahrten einer übergebenen Reise als neutrale Reiseabschnitte (Fußwege bleiben weg) */
function con_segments_from_reise(array $reise): array {
    $out = [];
    foreach (array_slice((array)($reise['abschnitte'] ?? []), 0, 30) as $a) {
        if (!is_array($a) || ($a['art'] ?? '') !== 'fahrt') continue;
        $gl = [];
        foreach (['ab' => 'ab Gleis ', 'an' => 'an Gleis '] as $k => $label) { $g = (string)($a[$k]['gleis_soll'] ?? ''); if ($g !== '') $gl[] = $label . $g; }
        $out[] = ['id' => con_id('g'), 'mode' => mb_substr(trim((string)($a['verkehrsmittel'] ?? '') . ' ' . (string)($a['linie'] ?? '')), 0, 60),
            'from' => mb_substr((string)($a['ab']['halt']['name'] ?? ''), 0, 120), 'to' => mb_substr((string)($a['an']['halt']['name'] ?? ''), 0, 120),
            'dep' => mb_substr((string)($a['ab']['soll'] ?? ''), 0, 25), 'arr' => mb_substr((string)($a['an']['soll'] ?? ''), 0, 25), 'ref' => '', 'note' => implode(', ', $gl)];
    }
    return $out;
}

/** Ausgabe in den Papierkorb (für „Rückgängig“); hält die letzten 50 */
function con_trash_expense(array &$con, int $i): string {
    $e = $con['expenses'][$i];
    con_freeze_split($e, array_column($con['people'], 'id'));
    array_splice($con['expenses'], $i, 1);
    $con['trash'][] = ['item' => $e, 'pos' => $i, 'at' => time()];
    $con['trash'] = array_slice($con['trash'], -50);
    return $e['id'];
}

/** Listen nur dort, wo ein Formular welche schickt; kein ungültiges UTF-8 – sonst sauber ablehnen */
function con_check_input(array $p): void {
    $bad = new InvalidArgumentException('Ungültige Eingabe.');
    foreach ($p as $k => $v) {
        if ($k === '_reise') continue;   // von planer.php gesetzt, Signatur geprüft
        if (is_array($v) && !in_array($k, ['split', 'split_val', 'rates', 'cb', 'groups'], true)) throw $bad;
        foreach ((array)$v as $x) if (is_array($x) || (is_string($x) && !mb_check_encoding($x, 'UTF-8'))) throw $bad;
    }
}

/** „Für alle“ geteilte Ausgabe auf die jetzigen Personen festschreiben */
function con_freeze_split(array &$e, array $pids): void {
    if (!$e['split'] && $e['split_mode'] === 'equal') $e['split'] = $pids;
}

/** Eine Person aus einer Ausgabe nehmen (auch im Papierkorb) */
function con_drop_person(array &$e, string $id, string $me): void {
    if ($e['payer'] === $id) $e['payer'] = $me;
    if (in_array($id, $e['split'], true)) { $e['split'] = array_values(array_diff($e['split'], [$id])); if (!$e['split']) $e['split'] = [$me]; }
    if (isset($e['split_values'][$id])) {
        if ($e['split_mode'] !== 'shares') $e['split_values'][$me] = (int)($e['split_values'][$me] ?? 0) + (int)$e['split_values'][$id];
        unset($e['split_values'][$id]);
        if ($e['split_mode'] !== 'equal') $e['split'] = array_keys($e['split_values']) ?: [$me];
    }
}

/**
 * @return array ['msg'=>…, 'tab'=>…, 'cid'=>…, 'undo'=>['action'=>…,'id'=>…]]
 */
function con_do(array &$data, string $cid, array $p, int $uid = 0): array {
    con_check_input($p);
    $act = con_in($p, 'action', 40);
    $id = con_in($p, 'id', 60);
    $tab = preg_replace('/\W/', '', con_in($p, 'tab', 30)) ?: 'overview';
    $out = ['msg' => '', 'tab' => $tab, 'cid' => $cid, 'undo' => null];
    $ci = con_index($data, $cid);
    if (($act === 'con_save' && $id === '') || $act === 'plan_new' || ($act === 'segment_add' && $cid === '')) $ci = null;
    elseif ($ci === null && !in_array($act, ['con_undelete', 'estimate_apply', 'import_apply', 'segment_add', 'trash_empty'], true)) throw new InvalidArgumentException('Diesen Plan gibt es nicht mehr.');
    if ($ci !== null) {
        $con = &$data['plans'][$ci];
        $pids = array_column($con['people'], 'id');
        $me = 'me';
        foreach ($con['people'] as $x) if (!empty($x['me'])) $me = $x['id'];
        $con['_me'] = $me;
    }
    switch ($act) {
        // ----- Pläne -----
        case 'plan_new':
            $art = isset(CON_ARTS[$p['art'] ?? '']) ? $p['art'] : 'con';
            $start = con_in_date($p, 'start'); $end = con_in_date($p, 'end');
            if ($start && $end && $end < $start) throw new InvalidArgumentException('Das Ende liegt vor dem Beginn.');
            $new = con_blank(['art' => $art, 'name' => con_in($p, 'name', 80) ?: CON_ARTS[$art]['name'], 'icon' => CON_ARTS[$art]['icon'], 'start' => $start, 'end' => $end]);
            if (!empty($p['template'])) {
                foreach (CON_ARTS[$art]['pack'] as $g) if ($g !== 'Fursuit') foreach (CON_PACK_TEMPLATE[$g] as $t) $new['packing'][] = ['id' => con_id('p'), 'group' => $g, 'text' => $t, 'done' => false, 'done_back' => false, 'qty' => 1];
                foreach (CON_ARTS[$art]['tasks'] as $t) $new['tasks'][] = ['id' => con_id('t'), 'title' => $t, 'due' => '', 'who' => '', 'repeat' => '', 'done' => false, 'done_at' => '', 'note' => ''];
            }
            $data['plans'][] = $new;
            $data['active'] = $out['cid'] = $new['id'];
            $out['msg'] = 'Plan angelegt.';
            $tab = 'overview';
            break;
        case 'con_archive':
            $con['archived'] = empty($con['archived']);
            $out['msg'] = $con['archived'] ? 'Plan archiviert.' : 'Plan aus dem Archiv geholt.';
            break;

        // ----- Reiseabschnitte (Übergabe aus GhostPlaner – Bahn, Format ghostnode.reise, docs/reise-format.md) -----
        case 'segment_add':
            $reise = $p['_reise'] ?? null;   // nur von planer.php gesetzt, nachdem die Signatur geprüft wurde
            if (!is_array($reise) || ($reise['format'] ?? '') !== 'ghostnode.reise') throw new InvalidArgumentException('Diese Reise kann nicht gelesen werden.');
            $segments = con_segments_from_reise($reise);
            if (!$segments) throw new InvalidArgumentException('Diese Reise kann nicht gelesen werden.');
            if ($ci === null) {
                $new = con_blank(['art' => 'reise', 'name' => mb_substr('Reise nach ' . (string)($reise['nach']['name'] ?? ''), 0, 80), 'icon' => CON_ARTS['reise']['icon'],
                                  'start' => con_date(substr($segments[0]['dep'], 0, 10)), 'end' => con_date(substr($segments[count($segments) - 1]['arr'], 0, 10))]);
                $new['segments'] = $segments;
                $data['plans'][] = $new;
                $data['active'] = $out['cid'] = $new['id'];
            } else {
                $con['segments'] = array_merge($con['segments'], $segments);
                usort($con['segments'], function ($a, $b) { return strcmp($a['dep'], $b['dep']); });
            }
            $out['msg'] = 'Verbindung in den Plan übernommen.';
            $tab = 'bahn';
            break;
        case 'segment_save':
            $i = con_item_index($con['segments'], $id);
            if ($i !== null) { $con['segments'][$i]['ref'] = con_in($p, 'ref', 60); $con['segments'][$i]['note'] = con_in($p, 'note', 300); }
            $tab = 'bahn';
            break;
        case 'segment_delete':
            $i = con_item_index($con['segments'], $id);
            if ($i !== null) array_splice($con['segments'], $i, 1);
            $tab = 'bahn';
            break;

        // ----- Aufgaben -----
        case 'task_save':
            $title = con_in($p, 'title', 150);
            if ($title === '') throw new InvalidArgumentException('Bitte eine Aufgabe eintragen.');
            $t = ['title' => $title, 'due' => con_in_date($p, 'due'), 'who' => con_in($p, 'who', 60), 'repeat' => isset(CON_REPEAT[$p['repeat'] ?? '']) ? (string)($p['repeat'] ?? '') : '', 'note' => con_in($p, 'note', 300)];
            if ($t['repeat'] !== '' && $t['due'] === '') $t['due'] = con_today();
            if ($id === '') $con['tasks'][] = $t + ['id' => con_id('t'), 'done' => false, 'done_at' => ''];
            else { $i = con_item_index($con['tasks'], $id); if ($i === null) throw new InvalidArgumentException('Aufgabe nicht gefunden.'); $con['tasks'][$i] = $t + $con['tasks'][$i]; }
            $tab = 'tasks';
            break;
        case 'task_toggle':
            $i = con_item_index($con['tasks'], $id);
            if ($i !== null) {
                $t = &$con['tasks'][$i];
                if (!$t['done'] && $t['repeat'] !== '') { $t['done_at'] = con_today(); $t['due'] = con_next_due($t['due'], $t['repeat']); $out['msg'] = 'Erledigt – die nächste Fälligkeit steht schon drin.'; }
                else { $t['done'] = !$t['done']; $t['done_at'] = $t['done'] ? con_today() : ''; }
                unset($t);
            }
            $tab = $tab === 'overview' ? 'overview' : 'tasks';
            break;
        case 'task_delete':
            $i = con_item_index($con['tasks'], $id);
            if ($i !== null) array_splice($con['tasks'], $i, 1);
            $tab = 'tasks';
            break;
        case 'task_template':
            $have = array_map(function ($x) { return mb_strtolower($x['title']); }, $con['tasks']);
            $n = 0;
            foreach (CON_ARTS[$con['art']]['tasks'] as $t) if (!in_array(mb_strtolower($t), $have, true)) { $con['tasks'][] = ['id' => con_id('t'), 'title' => $t, 'due' => '', 'who' => '', 'repeat' => '', 'done' => false, 'done_at' => '', 'note' => '']; $n++; }
            $out['msg'] = $n . ' Aufgaben aus der Vorlage übernommen.';
            $tab = 'tasks';
            break;

        // ----- Plan bearbeiten -----
        case 'con_save':
            $f = ['name' => con_in($p, 'name', 80) ?: 'Unbenannte Con', 'icon' => mb_substr(con_in($p, 'icon', 8), 0, 4) ?: '🎪', 'start' => con_in_date($p, 'start'), 'end' => con_in_date($p, 'end'),
                  'city' => con_in($p, 'city', 80), 'venue' => con_in($p, 'venue', 120), 'hotel' => con_in($p, 'hotel', 200), 'website' => con_in_url($p, 'website', 300),
                  'budget' => max(0, min(CON_MAX_CENTS, con_parse_cents($p['budget'] ?? ''))) / 100, 'currency' => con_in_currency($p),
                  'status' => isset(CON_STATUS[$p['status'] ?? '']) ? $p['status'] : 'planned', 'buffer_pct' => max(0, min(100, (int)con_in($p, 'buffer_pct', 3)))];
            if ($f['end'] && $f['start'] && $f['end'] < $f['start']) throw new InvalidArgumentException('Das Ende liegt vor dem Beginn.');
            $rate = $f['currency'] === 'EUR' ? '' : con_in_rate($p, 'fx_rate');
            $f['fx_rate'] = $rate !== '' ? (float)$rate : 1.0;
            if ($id === '') {
                $new = con_blank($f + ['art' => isset(CON_ARTS[$p['art'] ?? '']) ? $p['art'] : 'con']);
                if ($rate !== '') $new['rates'] = [$f['currency'] => $rate];
                $data['plans'][] = $new;
                $data['active'] = $out['cid'] = $new['id'];
                $out['msg'] = 'Con angelegt.';
            } else {
                if (($con['rates'][$f['currency']] ?? '') !== $rate) con_freeze_rates($con);
                $con = $f + $con;
                if ($f['currency'] !== 'EUR') { if ($rate !== '') $con['rates'][$f['currency']] = $rate; else unset($con['rates'][$f['currency']]); }
                $out['msg'] = 'Gespeichert.';
            }
            break;
        case 'con_main':
            $out['msg'] = 'Dieser Plan ist jetzt der Haupt-Plan (Dashboard und Widget).';
            break;
        case 'con_status':
            if (isset(CON_STATUS[$p['status'] ?? ''])) $con['status'] = $p['status'];
            break;
        case 'rates_save':
            con_freeze_rates($con);
            foreach (array_keys(CON_CURRENCIES) as $cur) {
                if ($cur === 'EUR' || !array_key_exists($cur, (array)($p['rates'] ?? []))) continue;
                $r = con_in_rate($p['rates'], $cur);
                if ($r === '') unset($con['rates'][$cur]); else $con['rates'][$cur] = $r;
                if ($cur === $con['currency'] && $r !== '') $con['fx_rate'] = (float)$r;
            }
            $out['msg'] = 'Kurse gespeichert. Bereits bezahlte Ausgaben bleiben unverändert.';
            break;
        case 'con_duplicate':
            $copy = $con; unset($copy['_me']);
            $copy['id'] = con_id();
            if (preg_match('/\b(20\d{2})\b/', $copy['name'], $m)) $copy['name'] = str_replace($m[1], (string)($m[1] + 1), $copy['name']);
            elseif (preg_match('/^(.*?)(\d{1,3})$/', $copy['name'], $m)) $copy['name'] = $m[1] . ((int)$m[2] + 1);
            else $copy['name'] .= ' (Kopie)';
            if (con_date($copy['start']) !== '') {
                $nights = con_date($copy['end']) !== '' ? con_diff_days($copy['start'], $copy['end']) : null;
                $copy['start'] = con_add_year($copy['start']);
                $copy['end'] = $nights === null ? '' : con_add_days($copy['start'], max(0, $nights));
            }
            $copy['status'] = 'planned';
            $copy['created'] = time();
            $copy['archived'] = false;
            $copy['segments'] = [];
            $copy['tasks'] = array_map(function ($t) { return ['done' => false, 'done_at' => '', 'due' => '', 'id' => con_id('t')] + $t; }, $con['tasks']);
            $copy['expenses'] = array_map(function ($e) {
                return ['id' => con_id('e'), 'status' => 'planned', 'due' => '', 'date' => '', 'docs' => '', 'payments' => [], 'cancel_until' => '', 'returned' => '',
                        'rate' => '', 'rate_auto' => false, 'plan_cents' => (int)$e['cents']] + $e;
            }, $con['expenses']);
            $copy['schedule'] = []; $copy['wishlist'] = []; $copy['settlements'] = []; $copy['trash'] = [];
            $copy['packing'] = array_map(function ($x) { return ['done' => false, 'done_back' => false, 'id' => con_id('p')] + $x; }, $con['packing']);
            unset($copy['cal_id'], $copy['archived_from'], $copy['budget_entry']);
            $data['plans'][] = $copy;
            $data['active'] = $out['cid'] = $copy['id'];
            $out['msg'] = 'Als Vorlage kopiert – alle Ausgaben stehen auf „geplant“.';
            $tab = 'overview';
            break;
        case 'con_delete':
            $gone = $con; unset($gone['_me'], $con);
            array_splice($data['plans'], $ci, 1);
            $data['trash_plans'][] = ['item' => $gone, 'at' => time()];
            $data['trash_plans'] = array_slice($data['trash_plans'], -10);
            $data['active'] = $out['cid'] = $data['plans'][0]['id'] ?? '';
            $out['msg'] = 'Plan gelöscht.';
            $out['undo'] = ['action' => 'con_undelete', 'id' => $gone['id']];
            $ci = null;
            break;
        case 'con_undelete':
            foreach ($data['trash_plans'] as $k => $t) if (($t['item']['id'] ?? '') === $id) {
                $back = $t['item'];
                if (con_index($data, $id) !== null) $back['id'] = con_id();   // Nummer inzwischen belegt (z. B. durch Import)
                $data['plans'][] = $back;
                array_splice($data['trash_plans'], $k, 1);
                $data['active'] = $out['cid'] = $back['id'];
                $out['msg'] = 'Plan wiederhergestellt.';
                break 2;
            }
            throw new InvalidArgumentException('Nichts wiederherzustellen.');

        case 'trash_empty':
            $data['trash_plans'] = [];
            foreach ($data['plans'] as &$x) $x['trash'] = [];
            unset($x);
            if (isset($con)) $con['trash'] = [];
            $out['msg'] = 'Papierkorb geleert.';
            break;

        // ----- Ausgaben -----
        case 'exp_save':
            $i = $id === '' ? null : con_item_index($con['expenses'], $id);
            if ($id !== '' && $i === null) throw new InvalidArgumentException('Ausgabe nicht gefunden – vielleicht wurde sie gerade gelöscht.');
            $e = con_exp_from_post($con, $p, $i === null ? null : $con['expenses'][$i]);
            if ($i === null) { $con['expenses'][] = $e + con_exp_fill(['id' => con_id('e')]); $out['msg'] = 'Ausgabe hinzugefügt.'; }
            else { $con['expenses'][$i] = $e + $con['expenses'][$i]; $out['msg'] = 'Ausgabe gespeichert.'; }
            if (empty($p['tab'])) $tab = 'expenses';
            break;
        case 'exp_status':
            $i = con_item_index($con['expenses'], $id);
            if ($i === null || !isset(CON_EXP_STATUS[$p['status'] ?? ''])) break;
            $e = &$con['expenses'][$i];
            $st = $p['status'];
            if ($st === 'paid') { if ($e['currency'] !== 'EUR' && con_rate_str($e['rate']) === '' && ($m = con_rate_for($con, $e['currency'])) !== null) { $e['rate'] = con_rate_str($m / 1000000); $e['rate_auto'] = true; } }
            elseif (!empty($e['rate_auto'])) { $e['rate'] = ''; $e['rate_auto'] = false; }
            if ($st !== 'paid' && $e['cents'] > 0 && array_sum(array_column($e['payments'], 'cents')) >= $e['cents']) throw new InvalidArgumentException('Es ist schon alles gezahlt – bitte erst die Zahlungen löschen.');
            if ($st === 'planned' && $e['payments']) throw new InvalidArgumentException('Es gibt schon Teilzahlungen – bitte erst löschen.');
            if ($st !== 'paid' && !$e['plan_cents']) $e['plan_cents'] = $e['cents'];
            $e['status'] = $st;
            unset($e);
            $out['tab'] = $tab = $tab === 'overview' ? 'overview' : 'expenses';
            break;
        case 'exp_payment':
            $i = con_item_index($con['expenses'], $id);
            if ($i === null) throw new InvalidArgumentException('Ausgabe nicht gefunden.');
            $e = &$con['expenses'][$i];
            if ($e['status'] === 'paid') throw new InvalidArgumentException('Diese Ausgabe ist schon vollständig bezahlt.');
            $c = con_in_cents($p, 'amount');
            $rest = $e['cents'] - con_paid_cents($e);
            if ($c > $rest) throw new InvalidArgumentException('Das ist mehr, als noch offen ist.');
            $rate = $e['currency'] === 'EUR' ? '' : (con_in_rate($p, 'rate') ?: con_rate_str($e['rate']));
            if ($rate === '' && $e['currency'] !== 'EUR' && ($m = con_rate_for($con, $e['currency'])) !== null) $rate = con_rate_str($m / 1000000);
            $e['payments'][] = ['id' => con_id('z'), 'cents' => $c, 'date' => con_in_date($p, 'date') ?: con_today(), 'rate' => $rate];
            $e['status'] = 'open';
            if ($c === $rest) { $e['status'] = 'paid'; if ($rate !== '' && con_rate_str($e['rate']) === '') { $e['rate'] = $rate; $e['rate_auto'] = true; } }
            $out['msg'] = 'Zahlung eingetragen.';
            unset($e);
            break;
        case 'exp_payment_del':
            $i = con_item_index($con['expenses'], $id);
            if ($i === null) break;
            $e = &$con['expenses'][$i];
            $j = con_item_index($e['payments'], con_in($p, 'pid', 60));
            if ($j !== null) {
                array_splice($e['payments'], $j, 1);
                if ($e['status'] === 'paid') { $e['status'] = 'open'; if ($e['rate_auto']) { $e['rate'] = ''; $e['rate_auto'] = false; } }
                $out['msg'] = 'Zahlung gelöscht.';
            }
            unset($e);
            break;
        case 'exp_returned':
            $i = con_item_index($con['expenses'], $id);
            if ($i !== null) $con['expenses'][$i]['returned'] = $con['expenses'][$i]['returned'] === '' ? con_today() : '';
            break;
        case 'exp_dup':
            $i = con_item_index($con['expenses'], $id);
            if ($i !== null) { $c = $con['expenses'][$i]; $c['id'] = con_id('e'); $c['title'] .= ' (Kopie)'; $c['payments'] = []; if ($c['status'] === 'open') $c['plan_cents'] = $c['cents']; array_splice($con['expenses'], $i + 1, 0, [$c]); }
            break;
        case 'exp_delete':
            $i = con_item_index($con['expenses'], $id);
            if ($i !== null) { $eid = con_trash_expense($con, $i); $out['msg'] = 'Ausgabe gelöscht.'; $out['undo'] = ['action' => 'exp_undelete', 'id' => $eid]; }
            break;
        case 'exp_undelete':
            foreach ($con['trash'] as $k => $t) if (($t['item']['id'] ?? '') === $id) {
                array_splice($con['expenses'], max(0, min((int)$t['pos'], count($con['expenses']))), 0, [$t['item']]);
                array_splice($con['trash'], $k, 1);
                $out['msg'] = 'Ausgabe wiederhergestellt.';
                break 2;
            }
            throw new InvalidArgumentException('Nichts wiederherzustellen.');
        case 'budget_save':
            $con['cat_budgets'] = [];
            foreach (CON_CATS as $k => $_) { $v = con_parse_cents($p['cb'][$k] ?? ''); if ($v > 0 && $v <= CON_MAX_CENTS) $con['cat_budgets'][$k] = $v / 100; }
            $out['msg'] = 'Kategorie-Budgets gespeichert.';
            break;

        // ----- Personen & Ausgleich -----
        case 'person_save':
            $name = con_in($p, 'name', 40);
            if ($name === '') throw new InvalidArgumentException('Bitte einen Namen eingeben.');
            if ($id === '') {
                if (count($con['people']) >= 50) throw new InvalidArgumentException('Zu viele Personen.');
                // Bisherige Ausgaben „für alle“ bleiben bei den bisherigen Personen – die neue Person zahlt nicht rückwirkend mit
                foreach ($con['expenses'] as &$e) if (!$e['split']) $e['split'] = $pids;
                unset($e);
                foreach ($con['trash'] as &$t) con_freeze_split($t['item'], $pids);
                unset($t);
                $con['people'][] = ['id' => con_id('u'), 'name' => $name, 'me' => false];
            } else { $i = con_item_index($con['people'], $id); if ($i !== null) $con['people'][$i]['name'] = $name; }
            $tab = 'group';
            break;
        case 'person_delete':
            $i = con_item_index($con['people'], $id);
            if ($i === null || !empty($con['people'][$i]['me'])) throw new InvalidArgumentException('Dich selbst kannst du nicht entfernen.');
            foreach ($con['settlements'] as $s) if ($s['from'] === $id || $s['to'] === $id) throw new InvalidArgumentException('Zu dieser Person gibt es Ausgleichszahlungen – bitte erst im Verlauf löschen.');
            array_splice($con['people'], $i, 1);
            foreach ($con['expenses'] as &$e) con_drop_person($e, $id, $me);
            unset($e);
            foreach ($con['trash'] as &$t) con_drop_person($t['item'], $id, $me);
            unset($t);
            $tab = 'group';
            $out['msg'] = 'Person entfernt – ihre Ausgaben zählen jetzt für dich.';
            break;
        case 'settle_add':
            $from = con_in($p, 'from', 60); $to = con_in($p, 'to', 60);
            if (!in_array($from, $pids, true) || !in_array($to, $pids, true) || $from === $to) throw new InvalidArgumentException('Bitte zwei verschiedene Personen wählen.');
            $con['settlements'][] = ['id' => con_id('x'), 'from' => $from, 'to' => $to, 'cents' => con_in_cents($p, 'amount'), 'date' => con_in_date($p, 'date') ?: con_today(), 'note' => con_in($p, 'note', 200)];
            $tab = 'group';
            $out['msg'] = 'Ausgleich eingetragen.';
            break;
        case 'settle_del':
            $i = con_item_index($con['settlements'], $id);
            if ($i !== null) array_splice($con['settlements'], $i, 1);
            $tab = 'group';
            break;

        // ----- Wunschliste -----
        case 'wish_save':
            $title = con_in($p, 'title', 120);
            if ($title === '') throw new InvalidArgumentException('Bitte eingeben, was du dir wünschst.');
            $w = ['title' => $title, 'shop' => con_in($p, 'shop', 80), 'price' => max(0, min(CON_MAX_CENTS, con_parse_cents($p['price'] ?? ''))) / 100, 'prio' => max(1, min(3, (int)($p['prio'] ?? 2))),
                  'cat' => in_array($p['cat'] ?? '', ['merch', 'art', 'suit', 'other'], true) ? $p['cat'] : 'merch', 'link' => con_in_url($p, 'link'), 'note' => con_in($p, 'note', 300)];
            if ($id === '') $con['wishlist'][] = $w + ['id' => con_id('w'), 'bought' => false];
            else { $i = con_item_index($con['wishlist'], $id); if ($i !== null) $con['wishlist'][$i] = $w + $con['wishlist'][$i]; }
            $tab = 'wish';
            break;
        case 'wish_buy':
            $i = con_item_index($con['wishlist'], $id);
            if ($i === null) break;
            $w = &$con['wishlist'][$i];
            if (!empty($w['bought'])) break;
            $cents = con_in($p, 'price', 20) !== '' ? con_parse_cents($p['price']) : (int)round((float)$w['price'] * 100);
            $w['bought'] = true;
            if ($cents > 0 && $cents <= CON_MAX_CENTS) {
                $w['expense'] = con_id('e');
                $con['expenses'][] = con_exp_fill(['id' => $w['expense'], 'title' => $w['title'] . ($w['shop'] ? ' (' . $w['shop'] . ')' : ''), 'amount' => $cents / 100, 'cents' => $cents, 'category' => $w['cat'],
                    'status' => 'paid', 'date' => con_today(), 'payer' => $me, 'split' => [$me], 'docs' => $w['note']]);
                $out['msg'] = 'Gekauft! Als Ausgabe eingetragen.';
            } else $out['msg'] = 'Gekauft!';
            unset($w);
            $tab = 'wish';
            break;
        case 'wish_unbuy':
            $i = con_item_index($con['wishlist'], $id);
            if ($i === null) break;
            if (!empty($con['wishlist'][$i]['expense']) && ($j = con_item_index($con['expenses'], $con['wishlist'][$i]['expense'])) !== null) con_trash_expense($con, $j);
            $con['wishlist'][$i]['bought'] = false;
            unset($con['wishlist'][$i]['expense']);
            $tab = 'wish';
            break;
        case 'wish_delete':
            $i = con_item_index($con['wishlist'], $id);
            if ($i !== null) array_splice($con['wishlist'], $i, 1);
            $tab = 'wish';
            break;

        // ----- Zeitplan -----
        case 'sched_save':
            $title = con_in($p, 'title', 120);
            if ($title === '' || !con_in_date($p, 'date')) throw new InvalidArgumentException('Bitte Titel und Datum angeben.');
            $s = ['address' => con_in($p, 'address', 200), 'ref' => con_in($p, 'ref', 60), 'link' => con_in_url($p, 'link'),
                  'date' => con_in_date($p, 'date'), 'time' => con_in_time($p, 'time'), 'end' => con_in_time($p, 'end'), 'title' => $title, 'place' => con_in($p, 'place', 80), 'note' => mb_substr((string)($p['note'] ?? ''), 0, 1000), 'fav' => !empty($p['fav'])];
            if ($id === '') $con['schedule'][] = $s + ['id' => con_id('s')];
            else { $i = con_item_index($con['schedule'], $id); if ($i !== null) $con['schedule'][$i] = $s + $con['schedule'][$i]; }
            $tab = 'schedule';
            break;
        case 'sched_fav':
            $i = con_item_index($con['schedule'], $id);
            if ($i !== null) $con['schedule'][$i]['fav'] = empty($con['schedule'][$i]['fav']);
            $tab = 'schedule';
            break;
        case 'sched_delete':
            $i = con_item_index($con['schedule'], $id);
            if ($i !== null) array_splice($con['schedule'], $i, 1);
            $tab = 'schedule';
            break;

        // ----- Packliste -----
        case 'pack_add':
            $group = con_in($p, 'group', 40) ?: 'Sonstiges';
            $qty = max(1, min(99, (int)($p['qty'] ?? 1)));
            foreach (preg_split('/\r?\n/', (string)($p['text'] ?? '')) as $line) {
                $line = mb_substr(trim($line), 0, 150);
                if ($line !== '' && count($con['packing']) < 500) $con['packing'][] = ['id' => con_id('p'), 'group' => $group, 'text' => $line, 'done' => false, 'done_back' => false, 'qty' => $qty];
            }
            $tab = 'pack';
            break;
        case 'pack_qty':
            $i = con_item_index($con['packing'], $id);
            if ($i !== null) $con['packing'][$i]['qty'] = max(1, min(99, (int)($p['qty'] ?? 1)));
            $tab = 'pack';
            break;
        case 'pack_template':
            $have = array_map(function ($x) { return mb_strtolower($x['text']); }, $con['packing']);
            $src = [];
            $tplId = con_in($p, 'tpl', 40);
            if ($tplId !== '') {
                foreach ($data['pack_templates'] as $t) if ($t['id'] === $tplId) foreach ($t['items'] as $it) $src[] = [$it['group'], $it['text'], $it['qty']];
                if (!$src) throw new InvalidArgumentException('Vorlage nicht gefunden.');
            } else foreach (array_intersect(array_keys(CON_PACK_TEMPLATE), (array)($p['groups'] ?? [])) as $g) foreach (CON_PACK_TEMPLATE[$g] as $t) $src[] = [$g, $t, 1];
            $n = 0;
            foreach ($src as [$g, $t, $q]) {
                if (in_array(mb_strtolower($t), $have, true)) continue;
                $con['packing'][] = ['id' => con_id('p'), 'group' => $g, 'text' => $t, 'done' => false, 'done_back' => false, 'qty' => $q];
                $have[] = mb_strtolower($t);
                $n++;
            }
            $out['msg'] = $n . ' Punkte aus der Vorlage übernommen.';
            $tab = 'pack';
            break;
        case 'pack_tpl_save':
            $name = con_in($p, 'name', 60);
            if ($name === '') throw new InvalidArgumentException('Bitte einen Namen für die Vorlage eingeben.');
            if (!$con['packing']) throw new InvalidArgumentException('Die Packliste ist leer.');
            if (count($data['pack_templates']) >= 20) throw new InvalidArgumentException('Höchstens 20 Vorlagen.');
            $data['pack_templates'][] = ['id' => con_id('t'), 'name' => $name, 'items' => array_map(function ($x) { return ['group' => $x['group'], 'text' => $x['text'], 'qty' => (int)$x['qty']]; }, $con['packing'])];
            $out['msg'] = 'Vorlage gespeichert.';
            $tab = 'pack';
            break;
        case 'pack_tpl_del':
            $data['pack_templates'] = array_values(array_filter($data['pack_templates'], function ($t) use ($id) { return $t['id'] !== $id; }));
            $tab = 'pack';
            break;
        case 'pack_toggle':
            $i = con_item_index($con['packing'], $id);
            $k = ($p['dir'] ?? '') === 'back' ? 'done_back' : 'done';
            if ($i !== null) $con['packing'][$i][$k] = isset($p['on']) ? !empty($p['on']) : empty($con['packing'][$i][$k]);
            $tab = 'pack';
            break;
        case 'pack_delete':
            $i = con_item_index($con['packing'], $id);
            if ($i !== null) array_splice($con['packing'], $i, 1);
            $tab = 'pack';
            break;
        case 'pack_reset':
            $k = ($p['dir'] ?? '') === 'back' ? 'done_back' : 'done';
            foreach ($con['packing'] as &$x) $x[$k] = false;
            unset($x);
            $tab = 'pack';
            break;
        case 'pack_clear':
            $con['packing'] = array_values(array_filter($con['packing'], function ($x) { return empty($x['done']); }));
            $tab = 'pack';
            break;

        // ----- Notizen -----
        case 'notes_save':
            $con['notes'] = mb_substr((string)($p['notes'] ?? ''), 0, 50000);
            $con['hotel'] = con_in($p, 'hotel', 200);
            $out['msg'] = 'Notizen gespeichert.';
            $tab = 'notes';
            break;

        // ----- Schnellstart & Import -----
        case 'estimate_apply':
            $res = con_estimate_apply($data, $cid, $p);
            $out['cid'] = $res; $data['active'] = $res;
            $out['msg'] = 'Schätzung als geplante Ausgaben übernommen.';
            $tab = 'overview';
            break;
        case 'import_apply':
            require_once __DIR__ . '/io.php';
            $n = con_import_merge($data, con_import_parse(con_payload_decode(con_in($p, 'payload', 15000000))));
            $out['msg'] = $n . ' Plan/Pläne importiert. Vorhandenes wurde nicht verändert.';
            $out['cid'] = $data['active'];
            $tab = 'overview';
            break;

        // ----- Anbindungen -----
        case 'countdown':
            if (!con_may('countdown')) throw new InvalidArgumentException('Dafür fehlt dir das Recht „Countdowns bearbeiten“.');
            if (!$con['start']) throw new InvalidArgumentException('Bitte zuerst ein Startdatum eintragen.');
            require_once __DIR__ . '/../countdown.php';
            $cd = load_countdowns();
            $evId = 'plan_u' . $uid . '_' . $con['id'];
            foreach ($cd['events'] as $x) if ($x['id'] === 'con_' . $con['id'] && page_is_site_owner()) $evId = $x['id'];
            $ev = ['id' => $evId, 'title' => $con['name'], 'date' => $con['start'] . 'T10:00', 'icon' => $con['icon'], 'repeat' => 'none',
                   'note' => trim($con['city'] . ($con['venue'] ? ' – ' . $con['venue'] : '')), 'link' => $con['website'], 'featured' => false, 'created' => date('Y-m-d\TH:i')];
            $found = false;
            foreach ($cd['events'] as &$x) if ($x['id'] === $ev['id']) { $x = array_merge($x, array_diff_key($ev, ['created' => 1, 'featured' => 1])); $found = true; }
            unset($x);
            if (!$found) $cd['events'][] = $ev;
            save_json(COUNTDOWN_FILE, $cd);
            $out['msg'] = $found ? 'Countdown aktualisiert.' : 'Countdown angelegt – zu sehen auf der Countdown-Seite und im Kalender.';
            break;
        case 'calendar':
            if (!con_may('calendar')) throw new InvalidArgumentException('Dafür fehlt dir das Recht „Kalender-Termine bearbeiten“.');
            if (!$con['start']) throw new InvalidArgumentException('Bitte zuerst ein Startdatum eintragen.');
            require_once __DIR__ . '/../calendar.php';
            $ev = cal_event_from_post(['title' => $con['icon'] . ' ' . $con['name'], 'all_day' => 1, 'start_date' => $con['start'], 'end_date' => $con['end'] ?: $con['start'],
                                       'location' => trim($con['venue'] . ', ' . $con['city'], ', '), 'url' => $con['website'], 'private' => 1,
                                       'description' => 'Aus dem GhostPlaner']);   // die Unterkunft bleibt im Planer
            if (!empty($con['cal_id']) && cal_get((int)$con['cal_id'])) { cal_update((int)$con['cal_id'], $ev); $out['msg'] = 'Kalendertermin aktualisiert.'; }
            else { $con['cal_id'] = cal_insert($ev); $out['msg'] = 'Als (privater) Termin in den Kalender eingetragen.'; }
            break;
        case 'to_budget':
            if (!con_may('budget')) throw new InvalidArgumentException('Dafür fehlt dir das Recht „Budget“.');
            require_once __DIR__ . '/budgetlink.php';
            $out['msg'] = con_to_budget($con);
            break;
        default:
            throw new InvalidArgumentException('Unbekannte Aktion.');
    }
    if ($ci !== null) {
        unset($con['_me'], $con);
        // die zuletzt bearbeitete Con ist die Haupt-Con (Dashboard/Widget)
        if (!in_array($act, ['con_delete', 'con_undelete', 'con_save', 'con_duplicate', 'estimate_apply', 'import_apply', 'plan_new', 'con_archive', 'segment_add'], true)) $data['active'] = $cid;
    }
    $out['tab'] = $tab;
    return $out;
}
