<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }
[$pd, $pa] = $r['pack'];
$groups = [];
foreach ($con['packing'] as $p) $groups[$p['group']][] = $p;
?>
<div class="cn-packsum"><span><span>Hinreise</span> <b id="packCount" data-no-i18n><?php echo $pd . ' / ' . $pa; ?></b></span><span><span>Rückreise</span> <b id="packCountBack" data-no-i18n><?php echo $r['pack_back'] . ' / ' . $pa; ?></b></span></div>
<div class="tb">
    <form method="POST" class="inl cn-tplform">
        <?php echo con_hidden('pack_template', $con, ['tab' => 'pack']); ?>
        <?php foreach (CON_ARTS[$con['art']]['pack'] as $g): ?><label class="chip"><input type="checkbox" name="groups[]" value="<?php echo e($g); ?>"<?php echo $g !== 'Fursuit' ? ' checked' : ''; ?>> <span><?php echo e($g); ?></span></label><?php endforeach; ?>
        <button class="btn btn-sm">Aus Vorlage</button>
    </form>
    <?php echo con_btn('pack_reset', $cf + ['tab' => 'pack', 'dir' => 'go'], 'Haken Hinreise weg') . con_btn('pack_reset', $cf + ['tab' => 'pack', 'dir' => 'back'], 'Haken Rückreise weg')
        . con_btn('pack_clear', $cf + ['tab' => 'pack'], 'Gepacktes entfernen', '', 'btn btn-sm', 'Alle Punkte mit Haken auf der Hinreise löschen?'); ?>
</div>
<div class="cn-grid nx-masonry cn-packs">
    <?php foreach ($groups as $g => $items): ?>
        <div class="panel sz-s cn-pack">
            <h2 class="panel-title"><?php echo e($g); ?></h2>
            <div class="cn-packhead" aria-hidden="true"><span>Hinfahrt</span><span>Rückfahrt</span></div>
            <?php foreach ($items as $p): ?>
                <div class="cn-packrow<?php echo !empty($p['done']) ? ' done' : ''; ?>">
                    <?php foreach (['go' => 'done', 'back' => 'done_back'] as $dir => $key): ?>
                        <form method="POST" class="inl cn-packtoggle"><?php echo con_hidden('pack_toggle', $con, ['id' => $p['id'], 'dir' => $dir, 'tab' => 'pack']); ?>
                            <button class="cn-check<?php echo !empty($p[$key]) ? ' on' : ''; ?>" aria-pressed="<?php echo !empty($p[$key]) ? 'true' : 'false'; ?>" aria-label="<?php echo $dir === 'go' ? 'Hinreise gepackt' : 'Rückreise gepackt'; ?>"><?php echo gn_ui('haken'); ?></button></form>
                    <?php endforeach; ?>
                    <span class="cn-packtext"><span data-no-i18n><?php echo format_inline($p['text']); ?></span><?php echo (int)$p['qty'] > 1 ? ' <b class="cn-qty" data-no-i18n>× ' . (int)$p['qty'] . '</b>' : ''; ?></span>
                    <form method="POST" class="inl" data-prompt="Menge:" data-prompt-field="qty" data-prompt-value="<?php echo (int)$p['qty']; ?>"><?php echo con_hidden('pack_qty', $con, ['id' => $p['id'], 'tab' => 'pack', 'qty' => '']); ?><button class="ic" aria-label="Menge ändern" title="Menge ändern"><?php echo gn_ui('bearbeiten'); ?></button></form>
                    <?php echo con_btn('pack_delete', $cf + ['id' => $p['id'], 'tab' => 'pack'], gn_ui('kreuz'), 'Löschen', 'ic danger'); ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</div>
<?php if (!$groups): ?><p class="empty-msg">Noch leer – Gruppen auswählen und „Aus Vorlage“ klicken oder eigene Punkte eintragen.</p><?php endif; ?>
<div class="cn-grid nx-masonry">
    <form method="POST" class="panel sz-m">
        <?php echo con_hidden('pack_add', $con, ['tab' => 'pack']); ?>
        <h2 class="panel-title">Eigene Punkte</h2>
        <div class="cn-row"><label class="field cn-f">Gruppe<input type="text" name="group" list="packGroups" placeholder="z. B. Fursuit" maxlength="40"></label><label class="field cn-f">Menge<input type="number" name="qty" min="1" max="99" value="1"></label></div>
        <datalist id="packGroups"><?php foreach (array_unique(array_merge(array_keys($groups), array_keys(CON_PACK_TEMPLATE))) as $g): ?><option value="<?php echo e($g); ?>"><?php endforeach; ?></datalist>
        <label class="field cn-f">Was muss mit? (mehrere Zeilen = mehrere Punkte)<textarea name="text" rows="2" required></textarea></label>
        <button class="btn btn-sm">Hinzufügen</button>
    </form>
    <div class="panel sz-m">
        <h2 class="panel-title">Eigene Vorlagen</h2>
        <?php foreach ($data['pack_templates'] as $t): ?>
            <div class="cn-line"><b data-no-i18n><?php echo e($t['name']); ?></b><span><?php echo count($t['items']); ?> Punkte</span>
                <?php echo con_btn('pack_template', $cf + ['tpl' => $t['id'], 'tab' => 'pack'], 'Übernehmen') . con_btn('pack_tpl_del', $cf + ['id' => $t['id'], 'tab' => 'pack'], gn_ui('kreuz'), 'Vorlage löschen', 'ic danger', 'Vorlage löschen?'); ?></div>
        <?php endforeach; ?>
        <form method="POST" class="cn-row">
            <?php echo con_hidden('pack_tpl_save', $con, ['tab' => 'pack']); ?>
            <label class="field cn-f">Jetzige Liste als Vorlage speichern<input type="text" name="name" maxlength="60" required placeholder="Name der Vorlage"></label>
            <button class="btn btn-sm">Speichern</button>
        </form>
    </div>
</div>
