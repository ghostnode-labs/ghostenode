<?php
// Die Haupt-Con aus dem Con-Rechner: große Aussage der Übersicht, offene Zahlungen, Packliste
require_once dirname(__DIR__, 2) . '/inc/modules/conplan.php';
require_once dirname(__DIR__, 2) . '/inc/modules/conplan/access.php';
return [
    'name' => 'Nächste Con',
    'icon' => '🎪',
    'description' => 'Die Haupt-Con aus dem Con-Rechner: was noch zu zahlen ist bzw. heute noch geht, offene Zahlungen und Packliste.',
    'version' => '1.1',
    'author' => 'GHOST NODE',
    'size' => 's',
    'permission' => 'con.access',
    'owner' => true,   // 9.6: private Seite der Besitzerin
    'render' => function (WidgetCtx $w): string {
        $uid = con_access();
        if (!$uid) return '<div class="wg-empty">Kein Zugriff.</div>';
        try { $data = con_load($uid); } catch (ConStoreError $e) { return '<div class="wg-empty">' . e($e->getMessage()) . '</div>'; }
        $c = $data['plans'][con_index($data, (string)$data['active'])] ?? null;
        if (!$c) return '<div class="wg-empty">Noch keine Con geplant. <a href="conplan.php">Con-Rechner →</a></div>';
        $r = con_calc($c);
        $d = $r['days'];
        $head = con_headline($c, $r);
        $when = $d['phase'] === 'before' ? 'in ' . $d['until'] . ' Tagen' : ($d['phase'] === 'running' ? 'Tag ' . $d['day_no'] : '');
        $h = '<a href="conplan.php" class="cw"><div class="cw-top"><span class="cw-ic">' . gn_sym((string)$c['icon']) . '</span><div><b class="cw-name" data-no-i18n>' . e($c['name']) . '</b>' . ($when !== '' ? '<small>' . e($when) . '</small>' : '') . '</div></div>'
           . '<div class="cw-head' . ($head['over'] ? ' over' : '') . '"><small>' . e($head['label']) . '</small>' . ($head['value'] !== null ? '<b class="cw-big">' . e(con_money($head['value'])) . '</b>' : '') . '<small>' . e($head['sub']) . '</small></div>';
        if ($r['budget'] > 0) $h .= '<div class="cw-row"><span>Budget</span><b>' . e(con_money($r['my'])) . ' / ' . e(con_money($r['budget'])) . '</b></div><div class="cw-bar"><i style="width:' . min(100, round($r['ratio'])) . '%" class="' . ($r['ratio'] > 100 ? 'over' : ($r['ratio'] > 85 ? 'warn' : '')) . '"></i></div>';
        if ($r['dues']) $h .= '<div class="cw-row warn">' . gn_ui('sanduhr') . ' <span>' . count($r['dues']) . ' offene Zahlung(en)</span>' . ($r['dues'][0]['due'] ? ' · <span>nächste ' . e(date('d.m.', strtotime($r['dues'][0]['due']))) . '</span>' : '') . '</div>';
        if ($c['packing']) $h .= '<div class="cw-row"><span>Packliste</span><b>' . $r['pack'][0] . ' / ' . $r['pack'][1] . '</b></div>';
        return $h . '</a>';
    },
];
