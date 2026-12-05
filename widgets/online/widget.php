<?php
// 9.0: Wer ist gerade angemeldet und aktiv? (Sitzungen der letzten Minuten)
return [
    'name' => 'Wer ist online',
    'icon' => '🟢',
    'description' => 'Konten, die in den letzten Minuten auf der Webseite aktiv waren – mit Rolle und letzter Aktivität.',
    'version' => '1.0',
    'author' => 'GHOST NODE',
    'size' => 's',
    'permission' => 'users.view',
    'refresh' => 120,
    'settings' => [
        'minutes' => ['label' => 'Aktiv in den letzten … Minuten', 'type' => 'number', 'default' => 15, 'min' => 2, 'max' => 240],
    ],
    'render' => function (WidgetCtx $w): string {
        $min = (int)$w->cfg['minutes'];
        $st = site_db()->prepare('SELECT u.id, u.username, u.display_name, r.name AS role_name, r.color AS role_color, MAX(s.last_seen) AS seen, COUNT(*) AS n
                                  FROM user_sessions s JOIN users u ON u.id = s.user_id JOIN roles r ON r.id = u.role_id
                                  WHERE s.last_seen >= ? GROUP BY u.id, u.username, u.display_name, r.name, r.color ORDER BY seen DESC LIMIT 30');
        $st->execute([date('Y-m-d H:i:s', time() - $min * 60)]);
        $rows = $st->fetchAll();
        // Rollen wie bei Discord: Gruppen nach der höchsten Rolle mit „getrennt anzeigen“ (Rangfolge), Farbe + Abzeichen der Rollen
        $rr = roles_rows_for(array_column($rows, 'id'));
        $groups = [];
        foreach ($rows as $r) {
            $g = roles_hoist_group($rr[(int)$r['id']] ?? []);
            $k = $g ? (int)$g['id'] : 0;
            $groups[$k] ??= ['pos' => $g ? (int)$g['position'] : -1, 'name' => $g ? (string)$g['name'] : 'Online', 'rows' => []];
            $groups[$k]['rows'][] = $r;
        }
        uasort($groups, fn($a, $b) => $b['pos'] <=> $a['pos']);
        $h = '<div class="gx-big ok">' . count($rows) . ' online</div><ul class="gx-list">';
        foreach ($groups as $gr) {
            if (count($groups) > 1) $h .= '<li class="on-grp" role="presentation"><small>' . e(mb_strtoupper($gr['name'])) . ' — ' . count($gr['rows']) . '</small></li>';
            foreach ($gr['rows'] as $r) {
                $ago = max(0, intdiv(time() - (int)strtotime((string)$r['seen']), 60));
                $mine = $rr[(int)$r['id']] ?? [];
                $col = roles_color_fix(roles_display_color($mine, (string)$r['role_color']))[0];
                $h .= '<li class="gx-row"><span class="on-av" style="--rc:' . e($col) . '">' . e(mb_strtoupper(mb_substr($r['display_name'] ?: $r['username'], 0, 1))) . '</span><span class="gx-main"><b style="color:' . e($col) . '">' . e($r['display_name'] ?: $r['username']) . '</b>'
                    . roles_badges_html($mine, 2, (int)$r['id']) . '<small>' . ($ago ? 'vor ' . $ago . ' min' : 'gerade') . ((int)$r['n'] > 1 ? ' · ' . (int)$r['n'] . ' Geräte' : '') . '</small></span></li>';
            }
        }
        if (!$rows) $h .= '<li class="wg-empty">Gerade niemand aktiv.</li>';
        return roles_badges_css() . $h . '</ul>' . (can('sessions.manage') ? '<a class="wg-more" href="admin.php?tab=sessions">Sitzungen verwalten →</a>' : '');
    },
];
