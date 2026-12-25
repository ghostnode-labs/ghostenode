<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }
$rows = [];
foreach ($data['plans'] as $x) $rows[] = ['c' => $x, 'r' => con_calc($x)];
usort($rows, function ($a, $b) { return [$a['c']['start'] ?: date('Y-m-d', (int)$a['c']['created'])] <=> [$b['c']['start'] ?: date('Y-m-d', (int)$b['c']['created'])]; });
$mx = 1;
foreach ($rows as $x) $mx = max($mx, $x['r']['my'], $x['r']['budget']);
$sum = array_sum(array_map(function ($x) { return $x['r']['my']; }, $rows));
$per = function (int $v, int $n) { return $n > 0 ? con_money(intdiv($v + intdiv($n, 2), $n)) : '–'; };
$dayRows = array_filter($rows, function ($x) { return $x['r']['my'] > 0 && $x['r']['days']['days'] > 0; });
$nightRows = array_filter($rows, function ($x) { return $x['r']['my'] > 0 && $x['r']['days']['nights'] > 0; });
$total = function (array $set, ?string $k = null) { return array_sum(array_map(function ($x) use ($k) { return $k ? $x['r']['days'][$k] : $x['r']['my']; }, $set)); };
?>
<div class="cn-grid nx-masonry">
    <div class="panel sz-s cn-kpi"><span>Pläne gesamt</span><b><?php echo count($rows); ?></b></div>
    <div class="panel sz-s cn-kpi"><span>Mein Anteil gesamt</span><b><?php echo con_money($sum); ?></b></div>
    <div class="panel sz-s cn-kpi"><span>Schnitt je Nacht</span><b><?php echo $per($total($nightRows), $total($nightRows, 'nights')); ?></b></div>
    <div class="panel sz-s cn-kpi"><span>Schnitt je Tag</span><b><?php echo $per($total($dayRows), $total($dayRows, 'days')); ?></b></div>
    <div class="panel sz-xl">
        <h2 class="panel-title">Kosten je Plan</h2>
        <?php foreach ($rows as $x): $c = $x['c']; $xr = $x['r'];
            echo con_hbar('<a href="planer.php?c=' . e(urlencode($c['id'])) . '" data-no-i18n>' . e($c['name']) . '</a>', $xr['my'], $mx, '<b>' . con_money($xr['my']) . '</b>' . ($xr['budget'] ? ' <small>von ' . con_money($xr['budget']) . ' Budget</small>' : ''), $xr['budget'] && $xr['my'] > $xr['budget'] ? 'over' : '', $xr['budget']);
        endforeach; ?>
    </div>
    <div class="panel sz-xl cn-scroll" tabindex="0" role="region" aria-label="Tabelle je Plan">
        <h2 class="panel-title">Je Plan, je Nacht, je Tag</h2>
        <table class="dt"><thead><tr><th>Plan</th><th>Datum</th><th class="t-money">Nächte</th><th class="t-money">Kosten</th><th class="t-money">Je Nacht</th><th class="t-money">Je Tag</th><th class="t-money">Budget-Rest</th></tr></thead><tbody>
            <?php foreach (array_reverse($rows) as $x): $c = $x['c']; $xr = $x['r']; ?>
                <tr><th scope="row" data-no-i18n><?php echo e($c['name']); ?></th><td><?php echo $c['start'] ? e($de($c['start'])) : '–'; ?></td><td class="t-money"><?php echo $xr['days']['nights'] ?: '–'; ?></td>
                    <td class="t-money"><?php echo con_money($xr['my']); ?></td><td class="t-money"><?php echo $per($xr['my'], $xr['days']['nights']); ?></td><td class="t-money"><?php echo $per($xr['my'], $xr['days']['days']); ?></td>
                    <td class="t-money <?php echo $xr['budget'] && $xr['rest'] < 0 ? 'neg' : ''; ?>"><?php echo $xr['budget'] ? con_money($xr['rest']) : '–'; ?></td></tr>
            <?php endforeach; ?>
        </tbody></table>
    </div>
    <div class="panel sz-xl cn-scroll" tabindex="0" role="region" aria-label="Tabelle je Kategorie">
        <h2 class="panel-title">Je Kategorie (mein Anteil)</h2>
        <table class="dt"><thead><tr><th>Kategorie</th><?php foreach ($rows as $x): ?><th class="t-money" data-no-i18n><?php echo e($x['c']['name']); ?></th><?php endforeach; ?></tr></thead><tbody>
            <?php foreach (CON_CATS as $k => [$ic, $n]): if (!array_filter($rows, function ($x) use ($k) { return !empty($x['r']['my_by_cat'][$k]); })) continue; ?>
                <tr><th scope="row"><?php echo gn_ui($ic) . ' <span>' . e($n) . '</span>'; ?></th><?php foreach ($rows as $x): ?><td class="t-money"><?php echo !empty($x['r']['my_by_cat'][$k]) ? con_money($x['r']['my_by_cat'][$k]) : '–'; ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
        </tbody></table>
    </div>
</div>
