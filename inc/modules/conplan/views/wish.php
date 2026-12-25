<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }
$wl = $con['wishlist'];
usort($wl, function ($a, $b) { return [(int)!empty($a['bought']), $a['prio']] <=> [(int)!empty($b['bought']), $b['prio']]; });
$prio = [1 => ['feuer', 'Muss haben'], 2 => ['stern', 'Wäre toll'], 3 => ['chat', 'Vielleicht']];
?>
<div class="tb">
    <button type="button" class="btn btn-sm" data-open="wishModal" data-title="Neuer Wunsch" data-fill="<?php echo tpl_fill(['id' => '', 'prio' => '2', 'cat' => 'merch']); ?>"><?php echo gn_ui('plus'); ?> Wunsch</button>
    <span class="muted small"><span><?php echo $r['wish_count']; ?> Wünsche offen</span> · <b><?php echo con_money($r['wish_open']); ?></b> · <span>Rest-Budget danach</span> <b class="<?php echo $r['rest'] - $r['wish_open'] < 0 ? 'neg' : ''; ?>"><?php echo con_money($r['rest'] - $r['wish_open']); ?></b></span>
</div>
<div class="cn-wishes">
    <?php foreach ($wl as $w): $p = max(1, min(3, (int)$w['prio'])); ?>
        <div class="cn-wish panel<?php echo !empty($w['bought']) ? ' bought' : ''; ?>">
            <span class="cn-prio p<?php echo $p; ?>" title="<?php echo e($prio[$p][1]); ?>" role="img" aria-label="<?php echo e($prio[$p][1]); ?>"><?php echo gn_ui($prio[$p][0]); ?></span>
            <div><b data-no-i18n><?php echo e($w['title']); ?></b><small><?php echo gn_ui(CON_CATS[$w['cat']][0] ?? 'paket') . ($w['shop'] ? ' <span data-no-i18n>' . e($w['shop']) . '</span>' : ' <span>' . e(CON_CATS[$w['cat']][1] ?? '') . '</span>'); ?><?php if (!empty($w['link'])): ?> · <a href="<?php echo e($w['link']); ?>" target="_blank" rel="noopener noreferrer">Link ↗</a><?php endif; ?></small>
                <?php if (($w['note'] ?? '') !== ''): ?><small class="muted" data-no-i18n><?php echo format_inline($w['note']); ?></small><?php endif; ?></div>
            <b class="cn-amt"><?php echo (float)$w['price'] > 0 ? con_money((int)round((float)$w['price'] * 100)) : '–'; ?></b>
            <span class="cn-sacts">
                <?php if (empty($w['bought'])): ?>
                    <form method="POST" class="inl" data-prompt-empty="1" data-prompt="Tatsächlicher Preis in € (leer = geschätzter Preis, 0 = keine Ausgabe eintragen):" data-prompt-field="price" data-prompt-value="<?php echo e(number_format((float)$w['price'], 2, ',', '')); ?>">
                        <?php echo con_hidden('wish_buy', $con, ['id' => $w['id'], 'tab' => 'wish', 'price' => '']); ?><button class="btn btn-sm">Gekauft</button></form>
                <?php else: echo con_btn('wish_unbuy', $cf + ['id' => $w['id'], 'tab' => 'wish'], gn_ui('neu-laden'), 'Doch nicht gekauft (Ausgabe wird entfernt)', 'ic'); endif; ?>
                <button type="button" class="ic" title="Bearbeiten" aria-label="Bearbeiten" data-open="wishModal" data-title="Wunsch bearbeiten" data-fill="<?php echo tpl_fill(['id' => $w['id'], 'title' => $w['title'], 'shop' => $w['shop'], 'price' => number_format((float)$w['price'], 2, ',', ''), 'prio' => (string)$p, 'cat' => $w['cat'], 'link' => $w['link'], 'note' => $w['note']]); ?>"><?php echo gn_ui('bearbeiten'); ?></button>
                <?php echo con_btn('wish_delete', $cf + ['id' => $w['id'], 'tab' => 'wish'], gn_ui('kreuz'), 'Löschen', 'ic danger', 'Wunsch löschen?'); ?>
            </span>
        </div>
    <?php endforeach; ?>
</div>
<?php if (!$wl): ?><p class="empty-msg">Noch keine Wünsche – Art, Badges, Sticker, Plüschis … mit Preis eintragen und vor Ort abhaken.</p><?php endif; ?>
