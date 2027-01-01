<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale – „🔎 GhostSearch“ (inc/modules/ghostsearch.php): Ein/Aus für Freigeschaltete und Grenzen je Tag/Minute, Liste der Freigaben.
 * Sichtbar und änderbar NUR für die echte Besitzerin (kein RootAdmin, nie „Ansicht als Rolle“) – für alle anderen gibt es den Reiter nicht.
 */
require_once __DIR__ . '/../modules/ghostsearch.php';

const GS_ADMIN_TABS = ['ghostsearch' => ['🔎', 'GhostSearch', null]];
const GS_ADMIN_ACTIONS = ['gs_settings' => 'admin.access'];

function gs_tab_visible(?array $me): bool { return gs_is_owner($me); }

function admin_gs_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    if ($act !== 'gs_settings' || !gs_is_owner($me)) throw new InvalidArgumentException('Unbekannte Aktion.');
    return gs_settings_save($in, $me);
}

function admin_gs_view(?array $me = null): void {
    $me = $me ?? current_user();
    if (!gs_is_owner($me)) return;
    $names = [];
    foreach (uperm_holders(GS_PERM) as $id) { $u = user_load($id); if ($u) $names[] = '@' . $u['username'] . (in_array(GS_PERM, uperm_live($id), true) ? '' : ' (wirkt erst mit Grauzonen-Gruppe)'); }
    $c = gs_conf();
    echo '<style>.gsa-f{margin:0;display:flex;flex-direction:column;align-items:flex-start;gap:10px}.gsa-f input[type=number]{min-height:32px;max-width:220px}'
        . '@media (pointer:coarse){.gsa-f .btn,.gsa-f input[type=number]{min-height:44px}}</style><div class="gna-grid" data-no-i18n>';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Grenzen für Freigeschaltete</span></div>'
        . '<form method="POST" action="admin.php?tab=ghostsearch" class="gsa-f"><input type="hidden" name="tab" value="ghostsearch"><input type="hidden" name="action" value="gs_settings">'
        . '<label><input type="checkbox" name="on" value="1"' . (setting('ghostsearch_on', '1') === '1' ? ' checked' : '') . '> Freigeschaltete dürfen suchen</label>'
        . '<label>Suchen je Person und Tag<br><input type="number" name="day" min="0" max="100000" required value="' . gs_limit('day') . '"></label>'
        . '<label>Suchen je Person und Minute<br><input type="number" name="minute" min="0" max="1000" required value="' . gs_limit('minute') . '"></label>'
        . '<button class="btn">Speichern</button></form><p>Für dich gelten keine Grenzen.</p></div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Freigaben</span></div><p>' . ($names ? e(implode(', ', $names)) : 'Niemand außer dir.') . '</p>'
        . '<p>Freigeben oder entziehen: Benutzer → Einzelne Rechte → „GhostSearch“ plus „Grauzonen-Gruppe“ (nur du).</p></div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Dienst</span></div><p>' . ($c ? e('https://' . $c['host'] . '/') : 'Auf diesem Server nicht eingerichtet (ghostnode search install).') . '</p></div></div>';
}
