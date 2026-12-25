<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }
$many = count($con['people']) > 1;
$send = implode("\n", array_map(function ($t) use ($pname) { return $pname($t['from']) . ' → ' . $pname($t['to']) . ': ' . con_money($t['cents']); }, $r['transfers']));
$bal = function (int $v) { return $v > 0 ? 'bekommt ' . con_money($v) : ($v < 0 ? 'schuldet ' . con_money(-$v) : 'ausgeglichen'); };
?>
<div class="cn-grid nx-masonry">
    <div class="panel sz-m">
        <h2 class="panel-title">Mitreisende</h2>
        <?php foreach ($con['people'] as $p): $pid = $p['id']; ?>
            <div class="cn-person">
                <span class="cn-avatar" aria-hidden="true" data-no-i18n><?php echo e(mb_strtoupper(mb_substr($p['name'], 0, 1))); ?></span>
                <div><b data-no-i18n><?php echo e($p['name']); ?></b><?php echo !empty($p['me']) && $p['name'] !== 'Ich' ? ' <span class="muted small">(ich)</span>' : ''; ?>
                    <small>Anteil <?php echo con_money($r['share'][$pid] ?? 0); ?> · bezahlt <?php echo con_money($r['paid_by'][$pid] ?? 0); ?></small>
                    <small class="<?php echo ($r['balance'][$pid] ?? 0) < 0 ? 'neg' : ''; ?>"><?php echo e($bal($r['balance'][$pid] ?? 0)); ?></small></div>
                <span class="cn-sacts">
                    <form method="POST" class="inl" data-prompt="Neuer Name:" data-prompt-field="name" data-prompt-value="<?php echo e($p['name']); ?>"><?php echo con_hidden('person_save', $con, ['id' => $pid, 'tab' => 'group', 'name' => '']); ?><button class="ic" title="Umbenennen" aria-label="Umbenennen"><?php echo gn_ui('bearbeiten'); ?></button></form>
                    <?php if (empty($p['me'])) echo con_btn('person_delete', $cf + ['id' => $pid, 'tab' => 'group'], gn_ui('kreuz'), 'Entfernen', 'ic danger', 'Person entfernen? Ausgaben, die sie bezahlt hat, zählen dann für mich.'); ?>
                </span>
            </div>
        <?php endforeach; ?>
        <form method="POST" class="cn-row cn-addperson">
            <?php echo con_hidden('person_save', $con, ['tab' => 'group']); ?>
            <label class="field cn-f">Name<input type="text" name="name" maxlength="40" required placeholder="z. B. Fuchs Felix"></label>
            <button class="btn btn-sm">Person hinzufügen</button>
        </form>
    </div>

    <div class="panel sz-m">
        <h2 class="panel-title">Wer schuldet wem?</h2>
        <?php if (!$many): ?><p class="cn-empty">Füge Mitreisende hinzu, um Kosten zu teilen.</p>
        <?php elseif (!$r['transfers']): ?><p class="cn-empty">Alles ausgeglichen – niemand schuldet jemandem etwas.</p>
        <?php else: foreach ($r['transfers'] as $t): ?>
            <div class="cn-transfer">
                <p><b data-no-i18n><?php echo e($pname($t['from'])); ?> → <?php echo e($pname($t['to'])); ?></b><em><?php echo con_money($t['cents']); ?></em></p>
                <form method="POST" class="cn-row">
                    <?php echo con_hidden('settle_add', $con, ['from' => $t['from'], 'to' => $t['to'], 'tab' => 'group']); ?>
                    <label class="field cn-f">Betrag<input type="text" name="amount" inputmode="decimal" value="<?php echo e(con_input($t['cents'])); ?>"></label>
                    <label class="field cn-f">Datum<input type="date" name="date" value="<?php echo e($today); ?>"></label>
                    <button class="btn btn-sm"><?php echo gn_ui('haken'); ?> Erledigt</button>
                </form>
            </div>
        <?php endforeach; endif; ?>
        <p class="muted small">Nur wirklich Bezahltes zählt, auch Teilzahlungen. Geplantes und offene Buchungen nicht. Pfand bleibt außen vor.</p>
        <?php if ($send !== ''): ?>
            <label class="field cn-f">Text zum Verschicken (nur Namen und Beträge)<textarea readonly rows="<?php echo min(8, count($r['transfers']) + 1); ?>" id="settleText" data-no-i18n><?php echo e($send); ?></textarea></label>
            <button type="button" class="btn btn-sm" data-copy="#settleText"><?php echo gn_ui('kopieren'); ?> Kopieren</button>
        <?php endif; ?>
    </div>

    <?php if ($many): ?>
    <div class="panel sz-m">
        <h2 class="panel-title">Nach allen offenen Zahlungen (Vorschau)</h2>
        <?php if (!$r['transfers_after']): ?><p class="cn-empty">Dann wäre alles ausgeglichen.</p>
        <?php else: foreach ($r['transfers_after'] as $t): ?><div class="cn-line"><b data-no-i18n><?php echo e($pname($t['from'])); ?> → <?php echo e($pname($t['to'])); ?></b><span><?php echo con_money($t['cents']); ?></span></div><?php endforeach; endif; ?>
        <h3 class="cn-h3">Kosten pro Person</h3>
        <?php $mxs = max(1, max($r['share'])); foreach ($con['people'] as $p) echo con_hbar('<span data-no-i18n>' . e($p['name']) . '</span>', $r['share'][$p['id']] ?? 0, $mxs, '<b>' . con_money($r['share'][$p['id']] ?? 0) . '</b>'); ?>
    </div>
    <div class="panel sz-m">
        <h2 class="panel-title">Verlauf</h2>
        <?php if (!$con['settlements']): ?><p class="cn-empty">Noch keine Ausgleichszahlung eingetragen.</p><?php endif; ?>
        <?php foreach (array_reverse($con['settlements']) as $s): ?>
            <div class="cn-line"><span><?php echo e($de($s['date'])); ?></span><b data-no-i18n><?php echo e($pname($s['from'])); ?> → <?php echo e($pname($s['to'])); ?></b><span><?php echo con_money((int)$s['cents']); ?></span>
                <?php echo con_btn('settle_del', $cf + ['id' => $s['id'], 'tab' => 'group'], gn_ui('kreuz'), 'Löschen', 'ic danger', 'Ausgleich aus dem Verlauf löschen?'); ?></div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
