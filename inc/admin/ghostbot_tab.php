<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🤖 Reiter „GhostBot-Plattformen“ der Zentrale (Recht discord.manage = Bot-Verwaltung): Telegram-Erlaubt-Liste pflegen
 * (nur Zahlen-IDs, Name/Notiz, Audit) und die Matrix-Angaben ansehen (nur lesen). Rechte-Prüfung zusätzlich in inc/modules/ghostbot.php.
 */
require_once __DIR__ . '/../modules/ghostbot.php';

const GB_ADMIN_TABS = ['ghostbot' => ['🤖', 'GhostBot-Plattformen', GHOSTBOT_PERMISSION]];
const GB_ADMIN_ACTIONS = ['ghostbot_tg_add' => GHOSTBOT_PERMISSION, 'ghostbot_tg_remove' => GHOSTBOT_PERMISSION, 'ghostbot_tg_bot' => GHOSTBOT_PERMISSION];

function admin_gb_post(string $act, array $in): string {
    $s = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    return match ($act) {
        'ghostbot_tg_add' => ghostbot_tg_add($s('chat_id'), $s('name'), $s('note')),
        'ghostbot_tg_remove' => ghostbot_tg_remove($s('chat_id')),
        'ghostbot_tg_bot' => ghostbot_tg_bot_save($s('bot')),
        default => throw new InvalidArgumentException('Unbekannte Aktion.'),
    };
}

function admin_gb_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $mx = ghostbot_matrix_info(); $list = ghostbot_tg_list();
    echo '<style>.gb-f{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:0 0 10px}.gb-f label{display:flex;flex-direction:column;gap:4px;font-size:.8125rem;color:var(--text-muted)}'
        . '.gb-f input{min-height:36px;box-sizing:border-box}.gb-f .btn{min-height:36px}.gb-tbl{width:100%;border-collapse:collapse;font-size:.875rem}.gb-tbl th,.gb-tbl td{text-align:left;padding:7px 6px;border-bottom:1px solid var(--border-color);vertical-align:top;overflow-wrap:anywhere}'
        . '@media (pointer:coarse){.gb-f input,.gb-f .btn{min-height:44px}}</style>';
    echo '<div class="grid">';
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('ghostbot', 22) . ' Telegram – freigegebene Gruppen (' . count($list) . ')</span><a class="small" href="ghostbot.php" target="_blank" rel="noopener">Seite ansehen ↗</a></div>'
        . '<p class="small">GhostBot arbeitet in Telegram <b>nur in Gruppen auf dieser Liste</b>; ist sie leer, in keiner. Die Chat-ID ist eine Zahl (Gruppen meist mit „-“, z. B. <code>-1001234567890</code>) – sie steht in der Telegram-Gruppeninfo oder zeigt der Bot nach dem Einladen.</p>';
    if (!$list) echo '<p class="muted" role="status">Noch keine Gruppe freigegeben.</p>';
    else {
        echo '<div style="overflow-x:auto"><table class="gb-tbl"><thead><tr><th>Chat-ID</th><th>Name</th><th>Notiz</th><th></th></tr></thead><tbody>';
        foreach ($list as $id => $m) {
            echo '<tr><td><code>' . $h($id) . '</code></td><td>' . $h($m['name'] ?: '–') . '</td><td>' . $h($m['note'] ?: '–') . '</td><td>'
                . '<form method="POST" action="admin.php?tab=ghostbot" style="margin:0" onsubmit="return confirm(\'Gruppe ' . $h($id) . ' wirklich entfernen?\')">' . csrf_field()
                . '<input type="hidden" name="tab" value="ghostbot"><input type="hidden" name="action" value="ghostbot_tg_remove"><input type="hidden" name="chat_id" value="' . $h($id) . '">'
                . '<button class="btn btn-sm" aria-label="Gruppe ' . $h($id) . ' entfernen">Entfernen</button></form></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<h3 style="margin:16px 0 8px;font-size:.95rem">Gruppe freigeben</h3><form method="POST" action="admin.php?tab=ghostbot" class="gb-f">' . csrf_field()
        . '<input type="hidden" name="tab" value="ghostbot"><input type="hidden" name="action" value="ghostbot_tg_add">'
        . '<label>Chat-ID<input name="chat_id" required pattern="-?[0-9]{1,20}" inputmode="numeric" maxlength="21" placeholder="-1001234567890"></label>'
        . '<label>Name<input name="name" maxlength="60" placeholder="z. B. Stammtisch"></label>'
        . '<label>Notiz<input name="note" maxlength="200" size="30" placeholder="wer hat es freigegeben, warum"></label><button class="btn">Freigeben</button></form>'
        . '<p class="small muted">Dieselbe ID noch einmal eintragen ändert Name und Notiz. Alles wird im Audit-Log festgehalten.</p></div>';

    echo '<div class="panel sz-m"><div class="panel-title"><span>// Telegram-Bot</span></div><form method="POST" action="admin.php?tab=ghostbot" class="gb-f">' . csrf_field()
        . '<input type="hidden" name="tab" value="ghostbot"><input type="hidden" name="action" value="ghostbot_tg_bot">'
        . '<label>Bot-Name (ohne @, wird auf der Seite angezeigt)<input name="bot" value="' . $h(ghostbot_telegram_bot()) . '" maxlength="33" placeholder="GhostBotName_bot"></label><button class="btn">Speichern</button></form>'
        . '<p class="small muted">Das Bot-Token bleibt auf dem Server des Bots – nie hier.</p></div>';

    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('ghostchat', 22) . ' GhostChat (Matrix) – nur lesen</span></div>';
    if (!$mx['configured']) echo '<p class="muted">Matrix ist auf dieser Webseite nicht eingerichtet (Einstellung matrix_host fehlt).</p>';
    else echo '<ul class="small" style="line-height:1.7;margin:0;padding-left:18px"><li>Homeserver: <code>' . $h($mx['host']) . '</code></li><li>Föderation: ' . ($mx['federation'] ? 'an' : 'aus') . '</li><li>Bot-Konto: <code>' . $h($mx['bot']) . '</code></li>'
        . '<li>Räume: nie 18+-Räume, nie Räume auf der Ausschluss-Liste (Prüfung <code>matrix.room_allowed</code>)</li></ul>';
    echo '<p class="small muted">Geändert wird Matrix im Reiter „GhostChat“.</p></div></div>';
}
