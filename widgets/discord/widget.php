<?php
// Discord-Server auf einen Blick (10.x: über den GhostNode-Bot, 5 Min. zwischengespeichert); Klick öffnet das Discord-Dashboard
require_once dirname(__DIR__, 2) . '/inc/modules/botlink.php';
return [
    'name' => 'Discord-Server',
    'icon' => '🤖',
    'description' => 'Mitglieder, gerade online, Boosts und das nächste Server-Event deines Discord-Servers (über den Bot).',
    'version' => '1.0',
    'author' => 'GHOST NODE',
    'size' => 's',
    'permission' => 'discord.manage',
    'refresh' => 600,
    'render' => function (WidgetCtx $w): string {
        if (!botlink_ready()) return '<div class="wg-empty">Der GhostNode-Bot ist noch nicht mit der Webseite verbunden. <a href="botdash.php">Einrichten →</a></div>';
        $s = $w->state();
        if (($s['t'] ?? 0) < time() - 300) {
            try { $g = botlink_call('guild_info', preg_match('/^\d{15,22}$/', setting('discord_guild', '')) ? ['guild' => setting('discord_guild', '')] : []); }
            catch (Throwable $e) {
                if (empty($s['name'])) return '<div class="wg-empty">' . e($e instanceof BotLinkError ? $e->getMessage() : 'Der GhostNode-Bot ist gerade nicht erreichbar.') . '</div>';
                $g = null;   // alten Stand weiter zeigen
            }
            if ($g) {
                $s = ['t' => time(), 'name' => mb_substr((string)($g['name'] ?? ''), 0, 100), 'icon' => preg_match('#^https://cdn\.discordapp\.com/#', (string)($g['icon'] ?? '')) ? (string)$g['icon'] : '', 'members' => (int)($g['members'] ?? 0), 'online' => (int)($g['online'] ?? 0),
                      'boosts' => (int)($g['boosts'] ?? 0), 'tier' => (int)($g['tier'] ?? 0), 'event' => !empty($g['event']['name']) ? ['name' => mb_substr((string)$g['event']['name'], 0, 100), 'ts' => (int)$g['event']['ts'], 'users' => (int)($g['event']['users'] ?? 0)] : null];
                $w->save_state($s);
            }
        }
        $h = '<a href="discord.php" class="dw"><div class="dw-top">' . ($s['icon'] ? '<img src="' . e($s['icon']) . '" alt="" referrerpolicy="no-referrer">' : '<span class="dw-noic">' . gn_ui('maske') . '</span>') . '<b>' . e($s['name']) . '</b></div>'
           . '<div class="dw-kpi"><div><b>' . number_format($s['members'], 0, ',', '.') . '</b><small>Mitglieder</small></div><div><b class="on">' . number_format($s['online'], 0, ',', '.') . '</b><small>online</small></div><div><b>' . $s['boosts'] . '</b><small>Boosts · Stufe ' . $s['tier'] . '</small></div></div>';
        if ($s['event']) $h .= '<div class="dw-ev">📅 <b>' . e($s['event']['name']) . '</b><small>' . e(date('d.m. H:i', $s['event']['ts'])) . ' · ' . $s['event']['users'] . '</small></div>';
        return $h . '</a>';
    },
];
