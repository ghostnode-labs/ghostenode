<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }

tpl_modal_open('quickModal', 'Ausgabe eintragen', 'exp_save', false, '520px'); ?>
    <input type="hidden" name="con" value="<?php echo e($con['id']); ?>"><input type="hidden" name="quick" value="1"><input type="hidden" name="status" value="paid"><input type="hidden" name="tab" value="overview"><input type="hidden" name="payer" value="<?php echo e($r['me']); ?>">
    <label class="field cn-f cn-big">Betrag<input type="text" name="amount" inputmode="decimal" required autocomplete="off" placeholder="0,00"></label>
    <fieldset class="cn-catpick"><legend>Kategorie</legend>
        <?php $first = true; foreach ($cats as $k => [$ic, $n]): ?><label><input type="radio" name="category" value="<?php echo $k; ?>"<?php echo $first ? ' checked' : ''; ?>><span><?php echo gn_ui($ic); ?> <span><?php echo e($n); ?></span></span></label><?php $first = false; endforeach; ?>
    </fieldset>
    <label class="field cn-f">Wofür? (leer = Kategorie)<input type="text" name="title" maxlength="120"></label>
    <?php if ($con['currency'] !== 'EUR' || $con['rates']): $qc = array_unique(array_merge(['EUR', $con['currency']], array_keys($con['rates']))); ?>
        <label class="field cn-f">Währung<select name="currency" data-no-i18n><?php echo con_options(array_combine($qc, $qc), $d['phase'] === 'running' ? $con['currency'] : 'EUR'); ?></select></label>
    <?php else: ?><input type="hidden" name="currency" value="EUR"><?php endif; ?>
    <?php if (count($con['people']) > 1): ?><label class="cn-chk"><input type="checkbox" name="share_all" value="1"> Mit allen teilen</label><?php endif; ?>
    <p class="muted small">Wird als heute bezahlt eingetragen.</p>
    <p><button type="button" class="btn btn-sm" data-then="expModal">Mit allen Details …</button></p>
<?php tpl_modal_close();

tpl_modal_open('expModal', 'Neue Ausgabe', 'exp_save', false, '640px'); ?>
    <input type="hidden" name="con" value="<?php echo e($con['id']); ?>"><input type="hidden" name="id" value=""><input type="hidden" name="tab" value="expenses">
    <?php con_expense_fields($con, null, $r); ?>
<?php tpl_modal_close();

tpl_modal_open('conModal', 'Plan bearbeiten', 'con_save', false, '640px'); ?>
    <input type="hidden" name="id" value=""><input type="hidden" name="con" value="<?php echo e($con['id']); ?>">
    <div class="cn-row">
        <label class="field cn-f cn-narrow">Zeichen<input type="text" name="icon" maxlength="8"></label>
        <label class="field cn-f">Name<input type="text" name="name" maxlength="80" required placeholder="z. B. Eurofurence 30"></label>
        <label class="field cn-f">Status<select name="status"><?php echo con_options(CON_STATUS, 'planned'); ?></select></label>
    </div>
    <div class="cn-row">
        <label class="field cn-f">Beginn<input type="date" name="start"></label>
        <label class="field cn-f">Ende<input type="date" name="end"></label>
        <label class="field cn-f">Mein Budget (€)<input type="text" name="budget" inputmode="decimal" placeholder="500"></label>
    </div>
    <div class="cn-row">
        <label class="field cn-f">Stadt<input type="text" name="city" maxlength="80"></label>
        <label class="field cn-f">Veranstaltungsort<input type="text" name="venue" maxlength="120"></label>
    </div>
    <label class="field cn-f">Webseite<input type="text" name="website" maxlength="300" placeholder="https://…" inputmode="url"></label>
    <label class="field cn-f">Hotel / Unterkunft<input type="text" name="hotel" maxlength="200"></label>
    <div class="cn-row">
        <label class="field cn-f">Währung vor Ort<select name="currency" data-no-i18n data-rates="<?php echo e(json_encode((object)$con['rates'])); ?>"><?php foreach (CON_CURRENCIES as $k => $s) echo '<option value="' . $k . '">' . $k . ' (' . e($s) . ')</option>'; ?></select></label>
        <label class="field cn-f">Kurs: 1 Fremdwährung = … €<input type="text" name="fx_rate" inputmode="decimal" placeholder="z. B. 0,92"></label>
        <label class="field cn-f">Puffer (%)<input type="number" name="buffer_pct" min="0" max="100"></label>
    </div>
<?php tpl_modal_close();

tpl_modal_open('budgetModal', 'Budget je Kategorie', 'budget_save'); ?>
    <input type="hidden" name="con" value="<?php echo e($con['id']); ?>">
    <p class="muted small">Optional: Wie viel möchte ich pro Bereich ausgeben? Die Übersicht zeigt dann, wo ich drüber liege.</p>
    <div class="cn-cbgrid">
        <?php foreach (CON_CATS as $k => [$ic, $n]): ?>
            <label class="field cn-f"><span><?php echo gn_ui($ic) . ' <span>' . e($n) . '</span>'; ?></span><input type="text" name="cb[<?php echo $k; ?>]" inputmode="decimal" value="<?php echo isset($con['cat_budgets'][$k]) ? e(number_format((float)$con['cat_budgets'][$k], 2, ',', '')) : ''; ?>" placeholder="–"></label>
        <?php endforeach; ?>
    </div>
<?php tpl_modal_close();

tpl_modal_open('schedModal', 'Programmpunkt', 'sched_save'); ?>
    <input type="hidden" name="id" value=""><input type="hidden" name="con" value="<?php echo e($con['id']); ?>">
    <label class="field cn-f">Titel<input type="text" name="title" maxlength="120" required placeholder="z. B. Fursuit Parade, Dealers Den öffnet, Abreise"></label>
    <div class="cn-row">
        <label class="field cn-f">Datum<input type="date" name="date" required></label>
        <label class="field cn-f">Beginn um<input type="time" name="time"></label>
        <label class="field cn-f">Ende um<input type="time" name="end"></label>
    </div>
    <label class="field cn-f">Ort / Raum<input type="text" name="place" maxlength="80"></label>
    <label class="field cn-f">Adresse<input type="text" name="address" maxlength="200"></label>
    <div class="cn-row">
        <label class="field cn-f">Buchungsnummer<input type="text" name="ref" maxlength="60"></label>
        <label class="field cn-f">Link<input type="text" name="link" maxlength="500" inputmode="url"></label>
    </div>
    <label class="field cn-f">Notiz<textarea name="note" rows="3" data-format="text"></textarea></label>
    <label class="cn-chk"><input type="checkbox" name="fav" value="1"> Favorit (will ich auf keinen Fall verpassen)</label>
<?php tpl_modal_close();

tpl_modal_open('wishModal', 'Wunsch', 'wish_save'); ?>
    <input type="hidden" name="id" value=""><input type="hidden" name="con" value="<?php echo e($con['id']); ?>">
    <label class="field cn-f">Was?<input type="text" name="title" maxlength="120" required placeholder="z. B. Badge von …, Plüschi, Print"></label>
    <div class="cn-row">
        <label class="field cn-f">Künstler*in / Stand<input type="text" name="shop" maxlength="80"></label>
        <label class="field cn-f">Preis ca. (€)<input type="text" name="price" inputmode="decimal"></label>
    </div>
    <div class="cn-row">
        <label class="field cn-f">Wichtigkeit<select name="prio"><option value="1">Muss haben</option><option value="2">Wäre toll</option><option value="3">Vielleicht</option></select></label>
        <label class="field cn-f">Kategorie<select name="cat"><?php foreach (['merch', 'art', 'suit', 'other'] as $k): ?><option value="<?php echo $k; ?>"><?php echo e(CON_CATS[$k][1]); ?></option><?php endforeach; ?></select></label>
    </div>
    <label class="field cn-f">Link (Shop, Galerie)<input type="text" name="link" maxlength="500" inputmode="url"></label>
    <label class="field cn-f">Notiz<input type="text" name="note" maxlength="300" data-format="inline"></label>
<?php tpl_modal_close();

tpl_modal_open('taskModal', 'Aufgabe', 'task_save'); ?>
    <input type="hidden" name="id" value=""><input type="hidden" name="con" value="<?php echo e($con['id']); ?>"><input type="hidden" name="tab" value="tasks">
    <label class="field cn-f">Aufgabe<input type="text" name="title" maxlength="150" required></label>
    <div class="cn-row">
        <label class="field cn-f">Fällig am<input type="date" name="due"></label>
        <label class="field cn-f">Zuständig<input type="text" name="who" maxlength="60"></label>
        <label class="field cn-f">Wiederholung<select name="repeat"><?php echo con_options(CON_REPEAT, ''); ?></select></label>
    </div>
    <label class="field cn-f">Notiz<input type="text" name="note" maxlength="300"></label>
<?php tpl_modal_close();

tpl_modal_open('importModal', 'JSON importieren', 'import_preview', true); ?>
    <input type="hidden" name="con" value="<?php echo e($con['id']); ?>">
    <label class="field cn-f">Datei (höchstens 2 MB)<input type="file" name="file" accept=".json,application/json" required></label>
    <p class="muted small">Zuerst kommt eine Vorschau. Vorhandene Pläne werden nie überschrieben.</p>
<?php tpl_modal_close('Vorschau anzeigen');
