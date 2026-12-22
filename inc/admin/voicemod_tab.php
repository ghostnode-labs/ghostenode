<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale – „🔇 Sprach-Moderation“ (Menügruppe Moderation; Recht voice.moderate oder voice.admin).
 * Karten: Verbunden (XL), Sprach-Sperren (M), letzte Aktionen (M). Logik und Regeln: inc/modules/voicemod.php.
 */
require_once __DIR__ . '/../modules/voicemod.php';
require_once __DIR__ . '/../modules/nexuscomm.php';

const VM_ADMIN_TABS = ['voicemod' => ['🔇', 'Sprach-Moderation', VM_PERMS]];
const VM_ADMIN_ACTIONS = ['vm_do'];
const VM_CLIENT_LABELS = ['app' => 'VRC Nexus', 'web' => 'Browser', 'mumble' => 'Mumble-Programm'];

function admin_voicemod_post(string $act, array $in): string {
    $me = current_user();
    if (!$me || !twofa_admin_ok($me)) throw new InvalidArgumentException(empty($me['preview']) ? twofa_admin_reason($me) : 'Nicht während „Ansicht als Rolle“.');
    try { return vm_act($me, $in); }
    catch (InvalidArgumentException $e) { throw $e; }
    catch (Throwable $e) {
        error_log('voicemod: ' . get_class($e) . ' ' . $e->getMessage());
        throw new InvalidArgumentException('Das hat nicht geklappt – bitte später noch einmal.');
    }
}

function vm_name(array $r, string $display = 'display_name', string $user = 'username'): string {
    $n = trim((string)($r[$display] ?? '')) ?: (string)($r[$user] ?? '');
    return $n !== '' ? '<span data-no-i18n>' . e($n) . '</span>' : '<span class="muted">gelöschtes Konto</span>';
}
function vm_form_open(int $uid, string $cls = 'vm-form'): string {
    return '<form method="POST" action="admin.php?tab=voicemod" class="' . $cls . '"><input type="hidden" name="tab" value="voicemod"><input type="hidden" name="action" value="vm_do"><input type="hidden" name="uid" value="' . $uid . '">';
}
function vm_button(string $op, bool $primary = false): string {
    return '<button class="btn btn-sm' . ($primary ? ' btn-gold' : ($op === 'lock' || $op === 'kick' ? ' btn-danger' : '')) . '" name="op" value="' . $op . '">' . e(VM_OPS[$op]) . '</button>';
}

/** Eine verbundene Person mit ihren Aktionen */
function vm_person(array $me, array $sight, array $u, array $p, int $moveFor = 0): string {
    $uid = (int)$u['id'];
    $name = vm_name($u);
    $ch = $p['channel_id'] ? e((string)($sight['all'][$p['channel_id']]['name'] ?? '')) : 'Eingangsbereich';
    $h = '<li class="vm-person" id="vm-' . $uid . '"><div class="vm-head"><b>' . $name . '</b> <span class="vm-chip">' . $ch . '</span>'
        . (vm_is_adult($sight, $p['channel_id']) ? ' <span class="vm-chip bad">18+</span>' : '')
        . ' <span class="vm-chip">' . e(VM_CLIENT_LABELS[$p['client']] ?? $p['client']) . '</span>'
        . ($p['muted'] ? ' <span class="vm-chip bad">stumm</span>' : '') . ($p['deaf'] ? ' <span class="vm-chip bad">hört nichts</span>' : '')
        . ' <span class="muted vm-since">seit ' . e(date(date('Ymd', $p['since']) === date('Ymd') ? 'H:i' : 'd.m. H:i', $p['since'])) . '</span></div>';
    if (!empty($me['preview'])) return $h . '</li>';
    if (!vm_can_target($me, $uid)) return $h . '<p class="muted vm-note">' . ($uid === (int)$me['id'] ? 'Das bist du.' : 'Keine Aktionen: Besitzerin oder gleich hohe bzw. höhere Rolle.') . '</p></li>';
    // Zielkanäle brauchen die Rechte der Person (viele Abfragen) → nur für die, bei der „Verschieben …“ gewählt wurde (&move=<Konto>)
    $open = $moveFor === $uid && $p['client'] !== 'web';
    $moves = $open ? vm_move_targets($sight, $uid, $p['channel_id'], $p['client']) : [];
    $h .= '<details' . ($open ? ' open' : '') . '><summary>Aktionen<span class="vm-sr"> für ' . $name . '</span></summary>' . vm_form_open($uid)
        . '<label>Grund (Pflicht, 3–200 Zeichen)<input type="text" name="reason" minlength="3" maxlength="200" required autocomplete="off"></label>'
        . '<p class="muted vm-note">Beim Hinauswerfen und Sperren sieht die Person den Grund. Bei „Nachricht“ ist er die Nachricht. „Stumm“ gilt nur bis zum Neuverbinden – länger wirkt nur die Sprach-Sperre.</p>'
        . '<div class="vm-row">' . vm_button($p['muted'] ? 'unmute' : 'mute', true) . vm_button($p['muted'] ? 'mute' : 'unmute') . vm_button('text') . vm_button('kick') . '</div>';
    if ($moves) {
        $h .= '<div class="vm-row"><label>Zielkanal<select name="channel">';
        foreach ($moves as $id => $label) $h .= '<option value="' . $id . '">' . e($label) . '</option>';
        $h .= '</select></label>' . vm_button('move') . '</div>';
    } elseif ($p['client'] === 'web') $h .= '<p class="muted vm-note">Verschieben geht im Browser nicht.</p>';
    elseif ($open) $h .= '<p class="muted vm-note">Kein Kanal, in den verschoben werden kann.</p>';
    else $h .= '<div class="vm-row"><a class="btn btn-sm" href="admin.php?tab=voicemod&amp;move=' . $uid . '#vm-' . $uid . '">↪ Verschieben …<span class="vm-sr">: ' . $name . '</span></a></div>';
    $h .= '<div class="vm-row"><label>Dauer der Sperre<select name="duration">';
    foreach (VM_DURATIONS as $k => [, $label]) $h .= '<option value="' . $k . '">' . e($label) . '</option>';
    return $h . '</select></label>' . vm_button('lock') . '</div></form></details></li>';
}

function admin_voicemod_view(): void {
    $me = current_user();
    echo '<style>.vm-list{list-style:none;margin:0;padding:0}.vm-list>li{padding:10px 0;border-bottom:1px solid var(--border-color)}.vm-head{display:flex;flex-wrap:wrap;gap:6px;align-items:center;overflow-wrap:anywhere}'
        . '.vm-chip{display:inline-block;padding:2px 8px;font-size:.75rem;border:1px solid rgba(56,213,230,.35);border-radius:999px}.vm-chip.bad{border-color:#ff5d7388;color:#ff8a9a}'
        . '.vm-since,.vm-note{font-size:.8rem}.vm-note{margin:4px 0}.vm-list summary{cursor:pointer;line-height:32px;width:max-content;max-width:100%}'
        . '.vm-form{display:flex;flex-direction:column;gap:8px;margin:6px 0 0;min-width:0}.vm-form label{display:flex;flex-direction:column;gap:4px;font-size:.8rem;min-width:0}.vm-row label{flex:1 1 200px}'
        . '.vm-form input[type=text],.vm-form select{width:100%;box-sizing:border-box;min-height:36px}.vm-row{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end}.vm-row .btn{min-height:36px;display:inline-flex;align-items:center}.vm-list>li{scroll-margin-top:80px}'
        . '.vm-reason{overflow-wrap:anywhere;margin:4px 0;font-size:.88rem}.vm-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}'
        . '@media (pointer:coarse){.vm-form input[type=text],.vm-form select,.vm-row .btn{min-height:44px}.vm-list summary{line-height:44px}}</style>';
    echo '<div class="grid2">';
    if (!$me || !vm_may($me) || !twofa_session_2fa($me)) {
        echo '<div class="panel sz-xl"><p>' . e($me && vm_may($me) ? twofa_admin_reason($me) : 'Keine Berechtigung.') . '</p></div></div>';
        return;
    }
    try {
        $sight = vm_sight($me);
        $present = vm_present($sight);
        $users = [];
        gv_person_forget();
        foreach (array_keys($present) as $uid) if ($u = user_load($uid)) $users[$uid] = $u;
        uasort($users, fn($a, $b) => [(string)($sight['all'][$present[(int)$a['id']]['channel_id']]['name'] ?? ''), mb_strtolower(user_label($a))] <=> [(string)($sight['all'][$present[(int)$b['id']]['channel_id']]['name'] ?? ''), mb_strtolower(user_label($b))]);

        $locks = vm_locks($sight);
        // Alle Konten aller gezeigten Personen in einem Zug auflösen statt je Person (gilt für Verbundene und Sperren)
        gv_person_prime(array_merge(array_keys($users), array_map(fn($l) => (int)$l['user_id'], $locks)));
        $GLOBALS['__gv_users'] = $users;   // schon geladen

        echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('ghostvoice', 22) . ' Verbunden (' . count($users) . ')</span><a class="btn btn-sm" href="admin.php?tab=voicemod">↻ Aktualisieren</a></div>';
        if (!empty($me['preview'])) echo '<p class="muted vm-note">„Ansicht als Rolle“: nur ansehen, keine Aktionen.</p>';
        if (!gv_live_fresh()) echo '<p class="vm-note" role="status">' . gn_ui('warnung') . ' Der Sprachdienst meldet sich gerade nicht – Anwesende fehlen, Befehle verfallen nach einer Minute. Sprach-Sperren gelten trotzdem.</p>';
        if (!$users) echo '<p class="muted">Gerade ist niemand in deinen Kanälen verbunden.</p>';
        else {
            echo '<ul class="vm-list">';
            nc_person_cached(function () use ($users, $me, $sight, $present) {
                nc_person_prime(array_map(fn($u) => 'gn_' . $u, array_keys($users)));   // Kennungen aller Gezeigten in einem Zug
                $move = (int)($_GET['move'] ?? 0);
                foreach ($users as $uid => $u) echo vm_person($me, $sight, $u, $present[$uid], $move);
            });
            echo '</ul>';
        }
        echo '</div>';

        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('sicherheit', 22) . ' Sprach-Sperren</span></div>';
        if (!$locks) echo '<p class="muted">Keine aktiven Sperren.</p>';
        else {
            echo '<ul class="vm-list">';
            foreach ($locks as $l) {
                $uid = (int)$l['user_id'];
                echo '<li><div class="vm-head"><b>' . vm_name($l) . '</b> <span class="vm-chip bad">' . ((int)$l['until'] ? 'bis ' . e(date('d.m.Y H:i', (int)$l['until'])) : 'bis Aufhebung') . '</span></div>'
                    . '<p class="vm-reason" data-no-i18n>' . e($l['reason']) . '</p><span class="muted vm-since">seit ' . e(date('d.m.Y H:i', (int)$l['created'])) . '</span>';
                if (empty($me['preview']) && vm_can_target($me, $uid)) echo '<details><summary>Aufheben<span class="vm-sr">: ' . vm_name($l) . '</span></summary>' . vm_form_open($uid)
                    . '<label>Grund (Pflicht, 3–200 Zeichen)<input type="text" name="reason" minlength="3" maxlength="200" required autocomplete="off"></label><div class="vm-row">' . vm_button('unlock') . '</div></form></details>';
                echo '</li>';
            }
            echo '</ul>';
        }
        echo '</div>';

        $recent = vm_recent($sight);
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('changelog', 22) . ' Letzte Aktionen</span></div>';
        if (!$recent) echo '<p class="muted">Noch keine Aktionen.</p>';
        else {
            echo '<ul class="vm-list">';
            foreach ($recent as $r) {
                $res = VM_RESULTS[$r['result']] ?? '';
                $state = match ($r['state']) {
                    'new' => 'wartet auf den Sprachdienst', 'sent' => 'wird ausgeführt', 'done' => 'ausgeführt',
                    'expired' => 'nicht ausgeführt – der Sprachdienst hat den Befehl nicht rechtzeitig abgeholt',
                    default => 'fehlgeschlagen' . ($res !== '' ? ': ' . $res : ''),
                };
                $to = $r['action'] === 'move' ? ' → ' . e((string)($sight['all'][(int)$r['channel_id']]['name'] ?? '')) : '';
                echo '<li><div class="vm-head"><b>' . e(VM_OPS[$r['action']] ?? $r['action']) . '</b> ' . vm_name($r) . $to . '</div><p class="vm-reason" data-no-i18n>' . e($r['reason']) . '</p>'
                    . '<span class="muted vm-since">' . e(date('d.m. H:i', (int)$r['created'])) . ' · von ' . vm_name($r, 'by_display', 'by_username') . '</span><div class="vm-since">' . e($state) . '</div></li>';
            }
            echo '</ul>';
        }
        echo '</div>';
    } catch (Throwable $e) {
        error_log('voicemod: ' . get_class($e) . ' ' . $e->getMessage());
        echo '<div class="panel sz-xl"><p>Die Sprach-Moderation ist gerade nicht verfügbar – bitte später noch einmal.</p></div>';
    } finally { gv_person_forget(); }
    echo '</div>';
}
