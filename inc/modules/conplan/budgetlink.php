<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Con ins Budget übernehmen: genau ein Posten je Con im laufenden Monat (Kategorie „Cons & Events“), verlinkt zum Con-Rechner.
 * budget.php bleibt unverändert; ein erneuter Klick aktualisiert denselben Posten (Feld „con_id“).
 */
require_once __DIR__ . '/../budget.php';

function con_to_budget(array &$con): string {
    $r = con_calc($con);
    $cents = $r['my'] - $r['my_planned'];
    if ($cents <= 0) throw new InvalidArgumentException('Es gibt noch nichts Gebuchtes oder Bezahltes, das ins Budget passt.');
    $raw = con_read_raw(BUDGET_DATA_FILE);
    $b = $raw === null ? ['month_name' => german_month_year(), 'entries' => []] : json_decode($raw, true);
    if (!is_array($b)) throw new InvalidArgumentException('Die Budget-Daten sind nicht lesbar – nichts geändert.');
    $b['entries'] = $b['entries'] ?? [];
    foreach (json_glob(BUDGET_ARCHIVE_DIR . '*.json') as $f) foreach ((array)(load_json($f, [])['entries'] ?? []) as $e) {
        if (($e['con_id'] ?? '') === $con['id']) throw new InvalidArgumentException('Diese Con steht schon in einem archivierten Budget-Monat.');
    }
    $entry = ['section' => 'other', 'title' => 'Con: ' . $con['name'], 'amount' => $cents / 100, 'category' => 'Cons & Events', 'status' => $r['my_open'] > 0 ? 'Offen' : 'Bezahlt',
              'docs' => 'conplan.php?c=' . rawurlencode($con['id']), 'con_id' => $con['id']];
    foreach ($b['entries'] as &$e) if (($e['con_id'] ?? '') === $con['id']) { $e = $entry + $e; save_json(BUDGET_DATA_FILE, $b); return 'Budget-Posten aktualisiert.'; }
    unset($e);
    $b['entries'][] = $entry + ['id' => uniqid(), 'date' => date('d.m.Y H:i')];
    save_json(BUDGET_DATA_FILE, $b);
    return 'Als ein Posten ins Budget übernommen.';
}
