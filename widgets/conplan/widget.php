<?php
// Der Haupt-Plan aus dem GhostPlaner: große Aussage der Übersicht, offene Zahlungen, Packliste
require_once dirname(__DIR__, 2) . '/inc/modules/conplan.php';
require_once dirname(__DIR__, 2) . '/inc/modules/conplan/access.php';
return [
    'name' => 'GhostPlaner',
    'icon' => '🎪',
    'description' => 'Dein Haupt-Plan aus dem GhostPlaner: was noch zu zahlen ist bzw. heute noch geht, offene Zahlungen und Packliste.',
    'version' => '1.2',
    'author' => 'GHOST NODE',
    'size' => 's',
    'permission' => 'planer.use',
    'login' => true,
    'render' => function (WidgetCtx $w): string {
        $uid = con_access();
        if (!$uid) return '<div class="wg-empty">Keine eigenen Daten in dieser Ansicht.</div>';
        try { $data = con_load($uid); } catch (ConStoreError $e) { return '<div class="wg-empty">' . e($e->getMessage()) . '</div>'; }
        $i = con_index($data, (string)$data['active']);
        $c = $i === null ? null : $data['plans'][$i];
        if (!$c) return '<div class="wg-empty">Noch kein Plan. <a href="planer.php">GhostPlaner →</a></div>';
        $r = con_calc($c);
        $d = $r['days'];
        $head = con_headline($c, $r);
        $when = $d['phase'] === 'before' ? 'in ' . $d['until'] . ($d['until'] === 1 ? ' Tag' : ' Tagen') : ($d['phase'] === 'running' ? 'Tag ' . $d['day_no'] : '');
        $h = '<a href="planer.php" class="cw"><div class="cw-top"><span class="cw-ic">' . gn_sym((string)$c['icon']) . '</span><div><b class="cw-name" data-no-i18n>' . e($c['name']) . '</b>' . ($when !== '' ? '<small>' . e($when) . '</small>' : '') . '</div></div>'
           . '<div class="cw-head' . ($head['over'] ? ' over' : '') . '"><small>' . e($head['label']) . '</small>' . ($head['value'] !== null ? '<b class="cw-big">' . e(con_money($head['value'])) . '</b>' : '') . '<small>' . e($head['sub']) . '</small></div>';
        if ($r['budget'] > 0) $h .= '<div class="cw-row"><span>Budget</span><b>' . e(con_money($r['my'])) . ' / ' . e(con_money($r['budget'])) . '</b></div><div class="cw-bar"><i style="width:' . min(100, round($r['ratio'])) . '%" class="' . ($r['ratio'] > 100 ? 'over' : ($r['ratio'] > 85 ? 'warn' : '')) . '"></i></div>';
        if ($r['dues']) $h .= '<div class="cw-row warn">' . gn_ui('sanduhr') . ' <span>' . count($r['dues']) . ' offene Zahlung(en)</span>' . ($r['dues'][0]['due'] ? ' · <span>nächste ' . e(date('d.m.', strtotime($r['dues'][0]['due']))) . '</span>' : '') . '</div>';
        if ($c['packing']) $h .= '<div class="cw-row"><span>Packliste</span><b>' . $r['pack'][0] . ' / ' . $r['pack'][1] . '</b></div>';
        return $h . '</a>';
    },
];
