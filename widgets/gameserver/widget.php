<?php
// 🎮 Gameserver (Pelican-Panel): eigene Server mit Status, CPU, RAM und Start/Stopp/Neustart über die Client-API des Panels.
// Der API-Schlüssel gehört dem Konto (verschlüsselt gespeichert, nie wieder angezeigt); das Panel entscheidet, was er darf.
require_once APP_ROOT . '/inc/modules/pelican.php';
return [
    'name' => 'Gameserver',
    'icon' => '🎮',
    'description' => 'Deine Spielserver im GhostNode-Panel (Pelican): Status, CPU, RAM, Start/Stopp/Neustart – mit deinem eigenen API-Schlüssel.',
    'version' => '1.0',
    'author' => 'GHOST NODE',
    'size' => 'm',
    'login' => true,
    'permission' => 'panel.access',
    'group' => 'system',
    'refresh' => 60,
    'settings' => [],
    'render' => function (WidgetCtx $w): string {
        $u = current_user();
        $base = pel_url();
        if ($base === '') return '<div class="wg-empty">Das Gameserver-Panel ist hier noch nicht eingerichtet (Server: <code>ghostnode pelican install</code>).</div>';
        $open = '<a class="gs-open" href="' . e($base) . '" target="_blank" rel="noopener">Panel öffnen ↗</a>';
        $key = pel_key_get((int)$u['id']);
        if ($key === '') {
            return '<p class="gs-help">Einmal einrichten: im Panel <b>Profil → API-Schlüssel</b> einen Schlüssel anlegen (beginnt mit <code>pacc_</code>) und hier einfügen. '
                . 'Er wird verschlüsselt gespeichert und nie wieder angezeigt – du siehst und schaltest nur deine eigenen Server.</p>'
                . '<form class="gs-key" data-wg-action="key_save" autocomplete="off"><label for="gs-key-' . e($w->uid) . '">Client-API-Schlüssel</label>'
                . '<input type="password" id="gs-key-' . e($w->uid) . '" name="key" maxlength="60" required spellcheck="false" autocomplete="off" placeholder="pacc_…">'
                . '<button class="btn btn-sm btn-gold">Speichern</button></form>' . $open;
        }
        try { $list = pel_servers($key); }
        catch (Throwable $e) {
            return '<p class="gs-err" role="alert">' . gn_ui('warnung') . ' ' . e($e->getMessage()) . '</p><div class="gs-foot">' . $open
                . '<button type="button" class="btn btn-sm" data-wg-action="key_delete" data-confirm="Gespeicherten API-Schlüssel entfernen?">Schlüssel entfernen</button></div>';
        }
        $h = '';
        if (!$list) $h .= '<div class="wg-empty">Keine Server für diesen Schlüssel. Server legt die Verwaltung im Panel an.</div>';
        else {
            $h .= '<ul class="gs-list">';
            foreach ($list as $s) {
                [$lbl, $cls] = pel_state_label($s['state']);
                $run = in_array($s['state'], ['running', 'starting'], true);
                $locked = in_array($s['state'], ['installing', 'suspended'], true);
                $h .= '<li class="gs-row"><div class="gs-main"><b>' . e($s['name']) . '</b><span class="gs-st gs-' . $cls . '"><i aria-hidden="true"></i>' . e($lbl) . '</span></div>'
                    . '<div class="gs-meta">CPU ' . ($s['cpu'] === null ? '–' : e(str_replace('.', ',', (string)$s['cpu'])) . ' %')
                    . ' · RAM ' . e(pel_bytes($s['mem'])) . ($s['mem_limit'] ? ' / ' . e(pel_bytes($s['mem_limit'])) : '') . ($s['node'] !== '' ? ' · ' . e($s['node']) : '') . '</div>';
                if (!$locked) {
                    $h .= '<div class="gs-act">';
                    if (!$run) $h .= '<button type="button" class="btn btn-sm" data-wg-action="power" data-id="' . e($s['id']) . '" data-signal="start">▶ Start</button>';
                    else $h .= '<button type="button" class="btn btn-sm" data-wg-action="power" data-id="' . e($s['id']) . '" data-signal="restart" data-confirm="' . e('„' . $s['name'] . '“ neu starten?') . '">↻ Neustart</button>'
                        . '<button type="button" class="btn btn-sm" data-wg-action="power" data-id="' . e($s['id']) . '" data-signal="stop" data-confirm="' . e('„' . $s['name'] . '“ stoppen? Spieler werden getrennt.') . '">■ Stopp</button>';
                    $h .= '</div>';
                }
                $h .= '</li>';
            }
            $h .= '</ul>';
        }
        return $h . '<div class="gs-foot">' . $open . '<button type="button" class="btn btn-sm" data-wg-action="key_delete" data-confirm="Gespeicherten API-Schlüssel entfernen? Das Widget zeigt dann nichts mehr an.">Schlüssel entfernen</button></div>';
    },
    'action' => function (WidgetCtx $w, string $op, array $in): ?string {
        // widgets.php: nur POST, angemeldet, gleiche Herkunft (guard_post); hier zusätzlich Recht + eigener Schlüssel
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new RuntimeException('Nur per POST.');
        $u = current_user();
        if (!$u) throw new RuntimeException('Bitte anmelden.');
        if (!can('panel.access')) throw new RuntimeException('Keine Berechtigung.');
        $uid = (int)$u['id'];
        if ($op === 'key_save') { pel_key_set($uid, (string)($in['key'] ?? '')); audit('Gameserver: API-Schlüssel gespeichert'); return 'Schlüssel gespeichert (verschlüsselt).'; }
        if ($op === 'key_delete') { pel_key_delete($uid); audit('Gameserver: API-Schlüssel entfernt'); return 'Schlüssel entfernt.'; }
        if ($op === 'power') {
            $key = pel_key_get($uid);
            if ($key === '') throw new RuntimeException('Zuerst einen API-Schlüssel eintragen.');
            $sig = (string)($in['signal'] ?? '');
            pel_power($key, (string)($in['id'] ?? ''), $sig);
            audit('Gameserver: ' . PEL_SIGNALS[$sig], (string)$in['id']);
            return PEL_SIGNALS[$sig] . ' gesendet – der Status aktualisiert sich gleich.';
        }
        throw new RuntimeException('Unbekannte Aktion.');
    },
];
