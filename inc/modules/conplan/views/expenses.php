<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }
$foreign = [];
foreach ($con['expenses'] as $x) if ($x['currency'] !== 'EUR') $foreign[$x['currency']] = true;
if ($con['currency'] !== 'EUR') $foreign[$con['currency']] = true;
foreach ($con['rates'] as $k => $_) $foreign[$k] = true;
// Bearbeiten-Formular nur einmal: als Vorlage; ohne JavaScript über ?edit=<ID> für genau eine Ausgabe
$editId = is_string($_GET['edit'] ?? null) ? $_GET['edit'] : '';
// lange Listen in Stücken: die neuesten zuerst, ?n= zeigt mehr
$rows = array_reverse($con['expenses']);
usort($rows, function ($a, $b) { return strcmp($b['date'], $a['date']); });
$limit = is_string($_GET['n'] ?? null) && ctype_digit($_GET['n']) ? max(CON_PAGE_SIZE, (int)$_GET['n']) : CON_PAGE_SIZE;
$shown = array_slice($rows, 0, $limit);
if ($editId !== '' && !in_array($editId, array_column($shown, 'id'), true)) foreach ($rows as $x) if ($x['id'] === $editId) $shown[] = $x;
$moreUrl = 'planer.php?c=' . urlencode($con['id']) . '&n=';
?>
<?php if ($foreign): ?>
    <form method="POST" class="panel cn-rates">
        <?php echo con_hidden('rates_save', $con, ['tab' => 'expenses']); ?>
        <h2 class="panel-title">Kurse dieses Plans (1 Einheit = … €)</h2>
        <div class="cn-row">
            <?php foreach (array_keys($foreign) as $k): if (!isset(CON_CURRENCIES[$k]) || $k === 'EUR') continue; ?>
                <label class="field cn-f"><span data-no-i18n><?php echo e($k); ?></span><input type="text" name="rates[<?php echo e($k); ?>]" inputmode="decimal" data-fx="<?php echo e($k); ?>" value="<?php echo e(str_replace('.', ',', $con['rates'][$k] ?? '')); ?>" placeholder="Kurs fehlt"></label>
            <?php endforeach; ?>
        </div>
        <div class="cn-row cn-btns"><button class="btn btn-sm">Kurse speichern</button><button type="button" class="btn btn-sm" data-fxsuggest>Vorschlag der EZB holen</button></div>
        <p class="muted small" data-fxinfo aria-live="polite">Bezahlte Ausgaben behalten ihren Kurs vom Zahltag.</p>
    </form>
<?php endif; ?>
<div class="tb">
    <input type="search" class="tb-search" placeholder="Ausgaben durchsuchen …" data-filter="#expList > .cn-exp" aria-label="Ausgaben durchsuchen">
    <select id="expCat" aria-label="Kategorie"><option value="">Alle Kategorien</option><?php echo con_options(CON_CATS, '-'); ?></select>
    <select id="expStatus" aria-label="Status"><option value="">Jeder Status</option><?php echo con_options(CON_EXP_STATUS, '-'); ?></select>
    <select id="expSort" aria-label="Sortierung"><option value="date">Neueste zuerst</option><option value="amount">Teuerste zuerst</option><option value="cat">Nach Kategorie</option><option value="due">Nach Fälligkeit</option></select>
    <button type="button" class="btn btn-sm" data-open="expModal" data-title="Neue Ausgabe"><?php echo gn_ui('plus'); ?> Ausgabe mit allen Details</button>
</div>
<template id="expEditTpl">
    <form method="POST" class="cn-editform">
        <?php echo con_hidden('exp_save', $con, ['id' => '', 'tab' => 'expenses']); con_expense_fields($con, null, $r); ?>
        <button class="btn btn-sm">Änderungen speichern</button>
    </form>
</template>
<div class="cn-exps" id="expList">
    <?php foreach ($shown as $e): $eur = con_exp_eur($con, $e); $w = con_weights($con, $e); [$sic, $sname] = CON_EXP_STATUS[$e['status']]; $paidC = con_paid_cents($e);
        $mine = $eur ? (con_distribute($eur['total'], $w, (string)$e['payer'])[$r['me']] ?? 0) : 0; ?>
        <article class="cn-exp panel st-<?php echo e($e['status']); ?>" data-cat="<?php echo e($e['category']); ?>" data-status="<?php echo e($e['status']); ?>" data-amount="<?php echo $eur ? $eur['total'] : 0; ?>"
                 data-date="<?php echo e($e['date']); ?>" data-due="<?php echo e($e['due'] ?: '9999'); ?>" data-search="<?php echo e(mb_strtolower($e['title'] . ' ' . format_plain($e['docs']) . ' ' . CON_CATS[$e['category']][1])); ?>">
            <div class="cn-exp-top">
                <span class="cn-exp-ic" aria-hidden="true"><?php echo gn_ui(CON_CATS[$e['category']][0]); ?></span>
                <div class="cn-exp-main">
                    <b data-no-i18n><?php echo e($e['title']); ?></b>
                    <small><span><?php echo e(CON_CATS[$e['category']][1]); ?></span><?php echo $e['date'] ? ' · ' . e($de($e['date'])) : ''; ?><?php echo $e['method'] ? ' · <span>' . e(CON_METHODS[$e['method']] ?? '') . '</span>' : ''; ?>
                        <?php if ($e['per'] !== '' && $e['qty']): ?> · <span data-no-i18n><?php echo (int)$e['qty']; ?> × <?php echo e(con_money_cur((int)$e['unit_cents'], $e['currency'])); ?></span> <span><?php echo e(CON_PER[$e['per']]); ?></span><?php endif; ?></small>
                    <?php if (count($con['people']) > 1): ?><small><span data-no-i18n><?php echo e($pname($e['payer'])); ?> → <?php echo e(implode(', ', array_map($pname, array_keys($w)))); ?></span><?php echo $e['split_mode'] !== 'equal' ? ' · <span>' . e(CON_SPLIT_MODES[$e['split_mode']] ?? '') . '</span>' : ''; ?></small><?php endif; ?>
                    <?php if ($e['due'] && $e['status'] === 'open'): ?><small class="<?php echo $e['due'] < $today ? 'late' : ''; ?>"><?php echo $e['due'] < $today ? 'überfällig seit ' : 'fällig '; ?><?php echo e($de($e['due'])); ?></small><?php endif; ?>
                    <?php if ($e['cancel_until']): ?><small>kostenlos stornierbar bis <?php echo e($de($e['cancel_until'])); ?></small><?php endif; ?>
                    <?php if ($e['deposit']): ?><small><?php echo gn_ui('schloss'); ?> <span>Pfand/Kaution</span><?php echo $e['returned'] ? ' · <span>zurück am ' . e($de($e['returned'])) . '</span>' : ''; ?></small><?php endif; ?>
                    <?php if (trim($e['docs']) !== ''): ?><div class="fmt cn-docs" data-no-i18n><?php echo format_text($e['docs']); ?></div><?php endif; ?>
                </div>
                <div class="cn-exp-side">
                    <b class="cn-amt"><?php echo e(con_money_cur((int)$e['cents'], $e['currency'])); ?></b>
                    <?php if ($e['currency'] !== 'EUR'): ?><small<?php echo $eur ? '' : ' class="late"'; ?>><?php echo $eur ? '≈ ' . con_money($eur['total']) : 'Kurs fehlt'; ?></small><?php endif; ?>
                    <?php if (count($w) > 1 && !$e['deposit'] && $eur): ?><small>mein Anteil <?php echo con_money($mine); ?></small><?php endif; ?>
                    <span class="cn-st"><?php echo gn_ui($sic) . ' <span>' . e($sname) . '</span>'; ?></span>
                    <?php if ($e['status'] !== 'paid' && $paidC > 0): ?><small>Teilzahlung <?php echo e(con_money_cur($paidC, $e['currency'])); ?></small><?php endif; ?>
                </div>
            </div>
            <div class="cn-exp-acts">
                <?php if ($e['status'] !== 'paid') echo con_btn('exp_status', $cf + ['id' => $e['id'], 'status' => 'paid', 'tab' => 'expenses'], gn_ui('haken') . ' Bezahlt', 'Als bezahlt markieren');
                      else echo con_btn('exp_status', $cf + ['id' => $e['id'], 'status' => 'open', 'tab' => 'expenses'], gn_ui('sanduhr') . ' Wieder offen', 'Als offen markieren');
                      if ($e['deposit']) echo con_btn('exp_returned', $cf + ['id' => $e['id'], 'tab' => 'expenses'], gn_ui('neu-laden') . ($e['returned'] ? ' Noch nicht zurück' : ' Pfand zurück'));
                      echo con_btn('exp_dup', $cf + ['id' => $e['id'], 'tab' => 'expenses'], gn_ui('kopieren'), 'Kopieren', 'ic');
                      echo con_btn('exp_delete', $cf + ['id' => $e['id'], 'tab' => 'expenses'], gn_ui('loeschen'), 'Löschen', 'ic danger'); ?>
            </div>
            <?php if ($e['status'] !== 'paid' || $e['payments']): ?>
                <details class="cn-inline"><summary>Zahlungen</summary>
                    <ul class="cn-pays">
                        <?php foreach ($e['payments'] as $z): ?><li><span><?php echo e($de($z['date'] ?? '')); ?></span><b><?php echo e(con_money_cur((int)$z['cents'], $e['currency'])); ?></b><?php echo con_btn('exp_payment_del', $cf + ['id' => $e['id'], 'pid' => $z['id'], 'tab' => 'expenses'], gn_ui('kreuz'), 'Zahlung löschen', 'ic danger', 'Zahlung löschen?'); ?></li><?php endforeach; ?>
                    </ul>
                    <?php if ($e['status'] !== 'paid'): ?>
                        <form method="POST" class="cn-row">
                            <?php echo con_hidden('exp_payment', $con, ['id' => $e['id'], 'tab' => 'expenses']); ?>
                            <label class="field cn-f">Anzahlung / Teilzahlung<input type="text" name="amount" inputmode="decimal" required placeholder="<?php echo e(con_input($e['cents'] - $paidC)); ?>"></label>
                            <label class="field cn-f">Datum<input type="date" name="date" value="<?php echo e($today); ?>"></label>
                            <?php if ($e['currency'] !== 'EUR'): ?><label class="field cn-f">Kurs am Zahltag<input type="text" name="rate" inputmode="decimal" placeholder="<?php echo e(str_replace('.', ',', $con['rates'][$e['currency']] ?? '')); ?>"></label><?php endif; ?>
                            <button class="btn btn-sm">Zahlung eintragen</button>
                        </form>
                    <?php endif; ?>
                </details>
            <?php endif; ?>
            <details class="cn-inline cn-edit" data-id="<?php echo e($e['id']); ?>" data-values="<?php echo tpl_fill(con_expense_values($con, $e)); ?>"<?php echo $editId === $e['id'] ? ' open' : ''; ?>><summary><?php echo gn_ui('bearbeiten'); ?> <span>Bearbeiten</span></summary>
                <?php if ($editId === $e['id']): ?>
                    <form method="POST" class="cn-editform">
                        <?php echo con_hidden('exp_save', $con, ['id' => $e['id'], 'tab' => 'expenses']); con_expense_fields($con, $e, $r); ?>
                        <button class="btn btn-sm">Änderungen speichern</button>
                    </form>
                <?php else: ?>
                    <p class="cn-noscript"><a href="planer.php?c=<?php echo e(urlencode($con['id'])); ?>&amp;edit=<?php echo e(urlencode($e['id'])); ?>#expenses">Formular öffnen</a></p>
                <?php endif; ?>
            </details>
        </article>
    <?php endforeach; ?>
</div>
<?php if (count($shown) < count($rows)): ?>
    <div class="cn-row cn-btns" id="expMore" data-all="<?php echo e($moreUrl . count($rows)); ?>">
        <span class="muted small"><?php echo count($shown); ?> von <?php echo count($rows); ?> Ausgaben angezeigt</span>
        <a class="btn btn-sm" href="<?php echo e($moreUrl . ($limit + CON_PAGE_SIZE)); ?>#expenses">Mehr anzeigen</a>
        <a class="btn btn-sm" href="<?php echo e($moreUrl . count($rows)); ?>#expenses">Alle anzeigen</a>
    </div>
<?php endif; ?>
<div class="empty-msg" data-empty-for="#expList > .cn-exp"<?php echo $con['expenses'] ? ' hidden' : ''; ?>><?php echo $con['expenses'] ? 'Keine Ausgabe passt zum Filter.' : 'Noch keine Ausgaben erfasst.'; ?></div>
<div class="cn-sum" id="expSum"></div>
