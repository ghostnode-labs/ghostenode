<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → System → 🐞 Debug (Besitzerin 2026-12-20): eigene Seite für die debug.*-Rechte – auch ohne roles.manage/system.manage nutzbar.
 * Jede Aktion prüft ihr EIGENES Recht (dbg_can in inc/modules/debugtools.php); gesehen wird jeder Abschnitt nur mit seinem Recht.
 * Nie Geheimnisse, Umgebungswerte, Tokens, E-Mail-Adressen (alles maskiert) und nichts wird gesendet.
 */
require_once __DIR__ . '/../core/roles.php';

const DEBUG_ADMIN_ACTIONS = ['dbg_panel' => 'debug.panel', 'dbg_cache' => 'debug.cache_clear'];
/** Reiter „Debug“ im Menü: sichtbar mit irgendeinem debug.*-Recht (admin.php prüft die Liste „eines von“) */
const DEBUG_ADMIN_TABS = ['debug' => ['🐞', 'Debug', DEBUG_PERMS]];

function admin_debug_post(string $act, array $in): string {
    $me = current_user();
    if (!$me) throw new InvalidArgumentException('Bitte anmelden.');
    $_POST['tab'] = 'debug';
    switch ($act) {
        case 'dbg_panel': return dbg_panel_set($me, !empty($in['on']));
        case 'dbg_cache': return 'Zwischenspeicher geleert: ' . dbg_cache_clear($me, !empty($in['confirm'])) . ' Dateien.';
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_debug_view(array $me): void {
    $h = '<div class="gna-grid nx-masonry">';
    $any = false; foreach (DEBUG_PERMS as $dp) if (dbg_can($me, $dp)) $any = true;
    if (!$any) { echo '<section class="panel sz-xl"><p class="muted">Dafür fehlt jedes Debug-Recht.</p></section></div>'; return; }
    $f = fn(string $act, string $inner, array $hid = []) => '<form method="POST" action="admin.php?tab=debug" class="rl-form"><input type="hidden" name="tab" value="debug"><input type="hidden" name="action" value="' . e($act) . '">'
        . implode('', array_map(fn($k, $v) => '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">', array_keys($hid), $hid)) . $inner . '</form>';
    if (dbg_can($me, 'debug.panel')) {
        $on = dbg_panel_on();
        $h .= '<section class="panel sz-m" id="dbg-panel"><div class="panel-title"><span>// ' . gn_img('debug', 22) . ' Debug-Leiste</span><span class="muted small">' . ($on ? 'an' : 'aus') . '</span></div>'
            . '<p class="muted small">Kleine Pille unten links auf jeder Seite: Renderzeit, DB-Abfragen, Rollen, Anzahl Rechte. Standard aus; gilt nur für diese Sitzung.</p>'
            . $f('dbg_panel', '<button class="btn btn-sm' . ($on ? '' : ' btn-gold') . '">' . ($on ? 'Ausschalten' : 'Einschalten') . '</button>', ['on' => $on ? 0 : 1]) . '</section>';
    }
    if (dbg_can($me, 'debug.flags')) {
        $h .= '<section class="panel sz-m" id="dbg-flags"><div class="panel-title"><span>// ' . gn_img('flagge', 22) . ' Schalter (nur lesen)</span></div><ul>';
        foreach (dbg_flags($me) as [$n, $v]) $h .= '<li><b>' . e($n) . '</b>: ' . e($v) . '</li>';
        $h .= '</ul></section>';
    }
    if (dbg_can($me, 'debug.perm_explain')) {
        $pk = (string)($_GET['why'] ?? '');
        $h .= '<section class="panel sz-m" id="dbg-why"><div class="panel-title"><span>// ' . gn_img('suche', 22) . ' Warum erlaubt/verboten?</span></div><form method="GET" action="admin.php" class="rl-form"><input type="hidden" name="tab" value="debug">'
            . '<label class="field" for="dbgWhy">Recht</label><select id="dbgWhy" name="why">';
        foreach (PERMISSIONS as $k => $_p) { if (in_array($k, ROLE_NSFW_PERMS, true) || !uperm_visible($me, $k)) continue; $h .= '<option value="' . e($k) . '"' . ($k === $pk ? ' selected' : '') . '>' . e((ROLE_PERM_TITLES[$k] ?? $k) . ' (' . $k . ')') . '</option>'; }
        $h .= '</select><button class="btn btn-sm">Erklären</button></form>';
        if ($pk !== '' && isset(PERMISSIONS[$pk]) && !in_array($pk, ROLE_NSFW_PERMS, true) && uperm_visible($me, $pk)) $h .= '<p class="rl-note">' . e(dbg_perm_explain($me, $me, $pk)) . '</p>';
        $h .= '</section>';
    }
    if (dbg_can($me, 'debug.mail_preview')) {
        $h .= '<section class="panel sz-l" id="dbg-mail"><div class="panel-title"><span>// ' . gn_img('ghostmail', 22) . ' Mail-Vorschau</span></div><p>';
        foreach (dbg_mail_kinds() as $mk => $ml) $h .= '<a class="btn btn-sm" href="admin.php?tab=debug&amp;dbgmail=' . e($mk) . '#dbg-mail">' . e($ml) . '</a> ';
        $mk = (string)($_GET['dbgmail'] ?? '');
        if ($mk !== '' && isset(dbg_mail_kinds()[$mk])) { $m = dbg_mail_preview($me, $mk); $h .= '</p><pre class="rl-note" style="white-space:pre-wrap">An: ' . e($m['to']) . "\nBetreff: " . e($m['subject']) . "\n\n" . e($m['body']) . '</pre><p class="muted small">Nur Vorschau – es wurde nichts gesendet.'; }
        $h .= '</p></section>';
    }
    if (dbg_can($me, 'debug.preview_any')) {
        $h .= '<section class="panel sz-l" id="dbg-preview"><div class="panel-title"><span>// ' . gn_img('rollen', 22) . ' Ansicht als Rolle</span></div><p class="muted small">Jede normale Rolle (nicht Gast, nicht Systemrollen, nicht Besitzerin/RootAdmin); du zählst dort nie als RootAdmin.</p><p>';
        foreach (roles_all() as $r) {
            if (roles_preview_why($me, $r) !== '') continue;
            $h .= $f('preview_start', '<button class="btn btn-sm">' . e(($r['icon'] ?? '') . ' ' . $r['name']) . '</button>', ['id' => (int)$r['id']]);
        }
        $h .= '</p></section>';
    }
    if (dbg_can($me, 'debug.log_view')) $h .= '<section class="panel sz-xl" id="dbg-log"><div class="panel-title"><span>// ' . gn_img('changelog', 22) . ' PHP-Fehlerprotokoll (letzte 200 Zeilen, maskiert)</span></div><pre class="rl-note" style="max-height:320px;overflow:auto;white-space:pre-wrap">' . e(implode("\n", dbg_log_view($me)) ?: 'leer') . '</pre></section>';
    if (dbg_can($me, 'debug.cache_clear')) $h .= '<section class="panel sz-m" id="dbg-cache"><div class="panel-title"><span>// ' . gn_img('besen', 22) . ' Zwischenspeicher</span></div>'
        . $f('dbg_cache', '<label class="rl-radio"><input type="checkbox" name="confirm" value="1" required> Zwischenspeicher wirklich leeren</label><button class="btn btn-sm">Leeren</button>') . '</section>';
    echo $h . '</div>';
}
