<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Schnellstart: „Was kostet mich die Con?“ – „Ausrechnen“ (POST) rechnet nur, ohne zu speichern, erst „Übernehmen“ speichert. */
if (!defined('CON_FILE')) { http_response_code(404); exit; }
$sugg = con_suggestions($data);
$q = $estimate_q ?? [];
$def = ['name' => $con['name'], 'start' => $con['start'], 'end' => $con['end'], 'persons' => (string)max(1, count($con['people'])), 'per_room' => (string)min(2, max(1, count($con['people']))),
        'nights' => (string)($d['nights'] ?: 3), 'travel_mode' => 'bahn', 'buffer' => (string)($con['buffer_pct'] ?: 10), 'consumption' => '6,5'];
foreach ($sugg as $k => $s) $def[$k] = con_input($s['cents']);
$val = function (string $k) use ($q, $def) { return is_string($q[$k] ?? null) ? $q[$k] : ($def[$k] ?? ''); };
$hint = function (string $k) use ($sugg) { return isset($sugg[$k]) ? '<small class="cn-hint"><span>Vorschlag ' . con_money($sugg[$k]['cents']) . ' aus</span> <span data-no-i18n>' . e($sugg[$k]['from']) . '</span></small>' : ''; };
$est = $estimate_q !== null ? con_estimate(con_estimate_input($q)) : null;
$num = function (string $k, string $label, string $hintKey = '', string $mode = 'decimal') use ($val, $hint) {
    echo '<label class="field cn-f">' . e($label) . '<input type="text" name="' . e($k) . '" inputmode="' . $mode . '" value="' . e($val($k)) . '">' . ($hintKey !== '' ? $hint($hintKey) : '') . '</label>';
};
?>
<div class="cn-grid nx-masonry">
    <form method="POST" action="planer.php?c=<?php echo e(urlencode($con['id'])); ?>#start" class="panel sz-m" id="estForm">
        <?php echo con_hidden('estimate', $con, ['tab' => 'start']); ?>
        <h2 class="panel-title">Was kostet mich die Con?</h2>
        <label class="field cn-f">Con (aus der Liste oder frei)<input type="text" name="name" list="conNames" maxlength="80" value="<?php echo e($val('name')); ?>"></label>
        <datalist id="conNames"><?php foreach (con_known_names($data) as $n): ?><option value="<?php echo e($n); ?>"><?php endforeach; ?></datalist>
        <div class="cn-row">
            <label class="field cn-f">Beginn<input type="date" name="start" value="<?php echo e($val('start')); ?>"></label>
            <label class="field cn-f">Ende<input type="date" name="end" value="<?php echo e($val('end')); ?>"></label>
            <?php $num('nights', 'Nächte (ohne Daten)', '', 'numeric'); ?>
        </div>
        <div class="cn-row"><?php $num('persons', 'Personen', '', 'numeric'); $num('per_room', 'Personen je Zimmer', '', 'numeric'); $num('room_night', 'Zimmerpreis je Nacht (€)', 'room_night'); ?></div>
        <div class="cn-row">
            <label class="field cn-f">Anreise<select name="travel_mode"><?php echo con_options(['bahn' => 'Bahn', 'flug' => 'Flug', 'auto' => 'Auto'], $val('travel_mode')); ?></select></label>
            <?php $num('travel_price', 'Bahn/Flug je Person, hin und zurück (€)', 'travel_price'); ?>
        </div>
        <div class="cn-row"><?php $num('km', 'Auto: km einfach', '', 'numeric'); $num('consumption', 'Verbrauch l/100 km'); $num('fuel', 'Preis je Liter (€)'); $num('extra', 'Maut, Parken (€)'); ?></div>
        <div class="cn-row"><?php $num('ticket', 'Ticket je Person (€)', 'ticket'); $num('food_day', 'Essen je Person und Tag (€)', 'food_day'); ?></div>
        <div class="cn-row"><?php $num('den', 'Dealers-Den-Limit (€)', 'den'); $num('buffer', 'Puffer (%)', '', 'numeric'); ?></div>
        <button class="btn btn-sm">Ausrechnen</button>
    </form>

    <div class="panel sz-m" id="estResult" aria-live="polite">
        <h2 class="panel-title">Ergebnis</h2>
        <?php if (!$est): ?><p class="cn-empty">Werte eintragen – die Summe erscheint sofort.</p>
        <?php elseif (!$est['rows']): ?><p class="cn-empty">Noch keine Kosten eingetragen.</p>
        <?php else: ?>
            <p class="cn-hero-label">Mein Anteil insgesamt</p>
            <p class="cn-hero-value" data-est-total><?php echo con_money($est['my']); ?></p>
            <dl class="cn-dl">
                <dt>Je Tag (<?php echo e(con_days_text((int)$est['in']['days'])); ?>)</dt><dd><?php echo con_money($est['per_day']); ?></dd>
                <?php if ($est['in']['persons'] > 1): ?><dt>Gruppe gesamt (<?php echo (int)$est['in']['persons']; ?> Personen)</dt><dd><?php echo con_money($est['group']); ?></dd><dt>Je Person</dt><dd><?php echo con_money($est['per_person']); ?></dd><?php endif; ?>
                <?php foreach ($est['rows'] as $row): ?><dt><?php echo e($row['title']); ?></dt><dd><?php echo con_money($row['mine']); ?></dd><?php endforeach; ?>
                <dt>Puffer <?php echo (int)$est['in']['buffer']; ?> %</dt><dd><?php echo con_money($est['buffer']); ?></dd>
            </dl>
            <form method="POST">
                <?php echo con_hidden('estimate_apply', $con, ['tab' => 'overview']);
                foreach (['name', 'start', 'end', 'nights', 'persons', 'per_room', 'room_night', 'travel_mode', 'travel_price', 'km', 'consumption', 'fuel', 'extra', 'ticket', 'food_day', 'den', 'buffer'] as $k) echo '<input type="hidden" name="' . $k . '" value="' . e($val($k)) . '">'; ?>
                <label class="field cn-f">Übernehmen in<select name="target">
                    <option value="">Neue Con anlegen</option>
                    <?php foreach ($data['plans'] as $x): ?><option value="<?php echo e($x['id']); ?>"<?php echo $x['name'] === $est['in']['name'] ? ' selected' : ''; ?> data-no-i18n><?php echo e($x['name']); ?></option><?php endforeach; ?>
                </select></label>
                <button class="btn btn-sm">Als geplante Ausgaben übernehmen</button>
                <p class="muted small">Gebucht wird nur mein Anteil, als „geplant“.</p>
            </form>
        <?php endif; ?>
    </div>
</div>
