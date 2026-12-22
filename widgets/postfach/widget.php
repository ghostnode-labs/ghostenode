<?php
// 9.6: 📬 Postfach – ungelesene Mails von Diensten (Gameserver-Panel, Mastodon …) an die interne Adresse; nur die eigenen
return [
    'name' => 'Postfach',
    'icon' => '📬',
    'description' => 'Neue Mails von Diensten wie dem Gameserver-Panel und Mastodon an deine interne Adresse – mit „Alle gelesen“.',
    'version' => '1.0',
    'author' => 'GHOST NODE',
    'size' => 's',
    'login' => true,
    'group' => 'personal',
    'refresh' => 300,
    'settings' => [
        'limit' => ['label' => 'Einträge', 'type' => 'number', 'default' => 5, 'min' => 3, 'max' => 15],
    ],
    'render' => function (WidgetCtx $w): string {
        $u = current_user();
        if (!$u) return '<div class="wg-empty">Bitte anmelden.</div>';
        require_once APP_ROOT . '/inc/modules/inbox.php';
        $uid = (int)$u['id'];
        $c = inbox_counts($uid);
        $h = '<div class="nf-head"><span>' . ($c['unread'] ? '<b class="nf-new">' . $c['unread'] . ' ungelesen</b>' : 'Nichts Neues') . '</span>'
            . ($c['unread'] ? '<button type="button" class="wg-link" data-wg-action="seen">✓ Alle gelesen</button>' : '') . '</div><ul class="gx-list">';
        foreach (inbox_list($uid, (int)$w->cfg['limit']) as $r) {
            $from = $r['from_name'] !== '' ? $r['from_name'] : ($r['from_addr'] !== '' ? $r['from_addr'] : 'Unbekannt');
            $h .= '<li class="gx-row' . ($r['read_at'] === null ? ' is-new' : '') . '"><span class="gx-ic">' . gn_ui('brief') . '</span><span class="gx-main"><a href="postfach.php?id=' . (int)$r['id'] . '" data-no-i18n>'
                . e($r['subject'] !== '' ? $r['subject'] : '(ohne Betreff)') . '</a><small data-no-i18n>' . e($from) . ' · ' . date('d.m. H:i', (int)$r['received']) . '</small></span></li>';
        }
        if (!$c['n']) $h .= '<li class="wg-empty">Keine Nachrichten. Deine Adresse: <code data-no-i18n>' . e(inbox_user_address($u)) . '</code></li>';
        return $h . '</ul><a class="wg-more" href="postfach.php">Zum Postfach →</a>';
    },
    'action' => function (WidgetCtx $w, string $op, array $in): ?string {
        $u = current_user();
        if (!$u) throw new RuntimeException('Bitte anmelden.');
        require_once APP_ROOT . '/inc/modules/inbox.php';
        if ($op === 'seen') { inbox_mark_all((int)$u['id']); return 'Als gelesen markiert.'; }
        return null;
    },
];
