<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Bausteine der Con-Rechner-Ansichten */

function con_options(array $list, string $sel, ?callable $label = null): string {
    $h = '';
    foreach ($list as $k => $v) $h .= '<option value="' . e($k) . '"' . ((string)$k === $sel ? ' selected' : '') . '>' . e($label ? $label($k, $v) : (is_array($v) ? $v[1] : $v)) . '</option>';
    return $h;
}

/** Kleines Ein-Knopf-Formular; $label ist fertiges HTML */
function con_btn(string $action, array $fields, string $label, string $title = '', string $class = 'btn btn-sm', string $confirm = ''): string {
    return tpl_button($action, $fields, $label, $title !== '' ? $title : trim(strip_tags($label)), $class, $confirm);
}

function con_hidden(string $action, array $con, array $more = []): string {
    $h = '<input type="hidden" name="action" value="' . e($action) . '"><input type="hidden" name="con" value="' . e($con['id']) . '">';
    foreach ($more as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    return $h;
}

/** Waagerechter Balken mit Beschriftung und Zahl (nie nur Farbe) */
function con_hbar(string $label, int $value, int $max, string $text, string $cls = '', int $mark = 0): string {
    $w = $max > 0 ? min(100, max(0, $value / $max * 100)) : 0;
    $h = '<div class="cn-hbar ' . e($cls) . '"><span class="cn-hbar-l">' . $label . '</span><span class="cn-hbar-v">' . $text . '</span><span class="cn-hbar-t" aria-hidden="true"><i style="width:' . round($w, 2) . '%"></i>';
    if ($mark > 0 && $max > 0) $h .= '<em style="left:' . round(min(100, $mark / $max * 100), 2) . '%"></em>';
    return $h . '</span></div>';
}

/** Werte einer Ausgabe für das Bearbeiten-Formular (wird erst beim Öffnen aus der Vorlage gebaut) */
function con_expense_values(array $con, array $e): array {
    $vals = [];
    foreach ($e['split_values'] as $pid => $v) $vals[$pid] = $e['split_mode'] === 'fixed' ? con_input((int)$v) : rtrim(rtrim(number_format($v / 100, 2, ',', ''), '0'), ',');
    return ['title' => $e['title'], 'amount' => con_input((int)$e['cents']), 'currency' => $e['currency'], 'category' => $e['category'], 'status' => $e['status'], 'date' => $e['date'], 'due' => $e['due'],
        'method' => $e['method'], 'payer' => $e['payer'], 'rate' => $e['rate_auto'] ? '' : str_replace('.', ',', $e['rate']), 'rate_ph' => $e['rate_auto'] ? str_replace('.', ',', $e['rate']) : '',
        'per' => $e['per'], 'qty' => $e['qty'] ?: '', 'unit' => $e['unit_cents'] ? con_input((int)$e['unit_cents']) : '', 'cancel_until' => $e['cancel_until'], 'returned' => $e['returned'],
        'deposit' => (bool)$e['deposit'], 'split_mode' => $e['split_mode'], 'split' => con_split($con, $e), 'split_val' => (object)$vals, 'docs' => $e['docs']];
}

/** Vollständiges Ausgaben-Formular (neu im Dialog, Bearbeiten direkt in der Liste) */
function con_expense_fields(array $con, ?array $e, array $r): void {
    $new = $e === null;
    $e = $e ?? con_exp_fill(['id' => 'new', 'status' => 'paid', 'currency' => 'EUR', 'payer' => $r['me'], 'date' => con_today(), 'amount' => 0]);
    $curList = array_keys(CON_CURRENCIES);
    $many = count($con['people']) > 1;
    $equalIds = con_split($con, $e);
    ?>
    <label class="field cn-f">Bezeichnung<input type="text" name="title" maxlength="120" required value="<?php echo e($e['title']); ?>"></label>
    <div class="cn-row">
        <label class="field cn-f">Betrag<input type="text" name="amount" inputmode="decimal" value="<?php echo $new ? '' : e(con_input($e['cents'])); ?>"></label>
        <label class="field cn-f">Währung<select name="currency" data-no-i18n><?php echo con_options(array_combine($curList, $curList), $e['currency']); ?></select></label>
        <label class="field cn-f">Kategorie<select name="category"><?php echo con_options(CON_CATS, $e['category']); ?></select></label>
    </div>
    <div class="cn-row">
        <label class="field cn-f">Status<select name="status"><?php echo con_options(CON_EXP_STATUS, $e['status']); ?></select></label>
        <label class="field cn-f">Datum<input type="date" name="date" value="<?php echo e($e['date']); ?>"></label>
        <label class="field cn-f">Fällig am<input type="date" name="due" value="<?php echo e($e['due']); ?>"></label>
    </div>
    <div class="cn-row">
        <label class="field cn-f">Zahlart<select name="method"><?php echo con_options(CON_METHODS, $e['method']); ?></select></label>
        <label class="field cn-f">Bezahlt von<select name="payer" data-no-i18n><?php echo con_options(array_column($con['people'], 'name', 'id'), $e['payer']); ?></select></label>
        <label class="field cn-f">Kurs am Zahltag (1 = … €)<input type="text" name="rate" inputmode="decimal" value="<?php echo e($e['rate_auto'] ? '' : str_replace('.', ',', $e['rate'])); ?>" placeholder="<?php echo e($e['rate_auto'] ? str_replace('.', ',', $e['rate']) : 'Con-Kurs'); ?>"></label>
    </div>
    <details class="cn-more"<?php echo $e['per'] !== '' || $e['cancel_until'] !== '' || $e['deposit'] ? ' open' : ''; ?>><summary>Wiederkehrend, Storno, Pfand</summary>
        <div class="cn-row">
            <label class="field cn-f">Wiederholung<select name="per"><?php echo con_options(CON_PER, $e['per']); ?></select></label>
            <label class="field cn-f">Anzahl (leer = Con-Dauer)<input type="number" name="qty" min="1" max="366" value="<?php echo $e['qty'] ?: ''; ?>"></label>
            <label class="field cn-f">Einzelpreis<input type="text" name="unit" inputmode="decimal" value="<?php echo $e['unit_cents'] ? e(con_input($e['unit_cents'])) : ''; ?>"></label>
        </div>
        <p class="muted small">Bei „je Nacht“ oder „je Tag“ gilt Anzahl × Einzelpreis, der Betrag oben wird dann berechnet.</p>
        <div class="cn-row">
            <label class="field cn-f">Kostenlos stornierbar bis<input type="date" name="cancel_until" value="<?php echo e($e['cancel_until']); ?>"></label>
            <label class="field cn-f">Pfand zurück am<input type="date" name="returned" value="<?php echo e($e['returned']); ?>"></label>
        </div>
        <label class="cn-chk"><input type="checkbox" name="deposit" value="1"<?php echo $e['deposit'] ? ' checked' : ''; ?>> Pfand oder Kaution (kommt zurück, zählt nicht zu den Kosten)</label>
    </details>
    <?php if ($many): ?>
        <fieldset class="cn-splitbox"><legend>Aufteilung</legend>
            <label class="field cn-f">Teilungsart<select name="split_mode" data-splitmode><?php echo con_options(CON_SPLIT_MODES, $e['split_mode']); ?></select></label>
            <?php foreach ($con['people'] as $p): $pid = $p['id'];
                $val = isset($e['split_values'][$pid]) ? ($e['split_mode'] === 'fixed' ? con_input($e['split_values'][$pid]) : rtrim(rtrim(number_format($e['split_values'][$pid] / 100, 2, ',', ''), '0'), ',')) : ''; ?>
                <div class="cn-splitrow"><label class="cn-chk"><input type="checkbox" name="split[]" value="<?php echo e($pid); ?>"<?php echo in_array($pid, $equalIds, true) ? ' checked' : ''; ?>> <span data-no-i18n><?php echo e($p['name']); ?></span></label>
                    <input type="text" name="split_val[<?php echo e($pid); ?>]" inputmode="decimal" class="cn-sv" value="<?php echo e($val); ?>" aria-label="Anteil" placeholder="Anteil"></div>
            <?php endforeach; ?>
            <p class="muted small">Gleich: Häkchen setzen. Anteile, feste Beträge und Prozent: Zahlen eintragen (leer = nicht beteiligt). Restcent gehen zuerst an die zahlende Person.</p>
        </fieldset>
    <?php endif; ?>
    <label class="field cn-f">Notiz / Buchungsnummer / Link<textarea name="docs" rows="2" data-format="text"><?php echo e($e['docs']); ?></textarea></label>
    <?php
}
