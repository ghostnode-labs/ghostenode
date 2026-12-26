<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – „🔗 GhostLinks“ (inc/modules/ghostlinks.php): Meldungen, Link/Konto sperren, Ziele neuer Konten freigeben,
 * Regeln (Vorschau für neue Konten, Grenzen, Sperrliste). Alles nur mit ghostlinks.manage UND Zwei-Faktor-Anmeldung, protokolliert.
 */
require_once __DIR__ . '/../modules/ghostlinks.php';

const GL_ADMIN_TABS = ['ghostlinks' => ['🔗', 'GhostLinks', 'ghostlinks.manage']];
const GL_ADMIN_ACTIONS = ['gl_mod' => 'ghostlinks.manage', 'gl_settings' => 'ghostlinks.manage'];

function admin_gl_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    try {
        gl_need_manage($me);
        if (!twofa_session_2fa($me)) throw new GlError('GhostLinks moderieren geht nur mit einer Anmeldung mit Zwei-Faktor.');
        if ($act === 'gl_settings') return gl_settings_save($me, $in);
        if ($act === 'gl_mod') return gl_mod($me, (string)($in['what'] ?? ''), (string)($in['ref'] ?? ''), (string)($in['reason'] ?? ''));
    } catch (GlError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_gl_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $form = fn(string $act) => '<form method="POST" action="admin.php?tab=ghostlinks" class="gla-f"><input type="hidden" name="tab" value="ghostlinks"><input type="hidden" name="action" value="' . $act . '">';
    $btn = fn(string $what, string $ref, string $label) => $form('gl_mod') . '<input type="hidden" name="what" value="' . $what . '"><input type="hidden" name="ref" value="' . $h($ref) . '"><button class="btn btn-sm">' . $h($label) . '</button></form>';
    echo '<style>.gla-f{margin:0;display:flex;flex-wrap:wrap;gap:6px;align-items:center}.gla-f input[type=text],.gla-f input[type=number],.gla-f textarea{min-height:32px}.gla-f textarea{width:100%}'
        . '.gla-row{padding:10px 0;border-bottom:1px solid var(--border-color)}.gla-row p{margin:0 0 4px;overflow-wrap:anywhere}.gla-acts{display:flex;flex-wrap:wrap;gap:8px}'
        . '@media (pointer:coarse){.gla-f .btn,.gla-f input[type=text],.gla-f input[type=number]{min-height:44px}}</style><div class="grid">';
    $reports = gl_open_reports(); $gate = gl_adult_ok(current_user());
    echo '<div class="panel sz-l"><div class="panel-title"><span>// Meldungen (' . count($reports) . ')</span></div>';
    if (!$reports) echo '<p>Keine offenen Meldungen.</p>';
    foreach ($reports as $r) {
        echo '<div class="gla-row"><p><b data-no-i18n>' . $h($r['code']) . '</b> · ' . $h(GL_REASONS[$r['reason']] ?? $r['reason']) . ' · ' . date('d.m.Y H:i', (int)$r['created']) . ' · Konto <span data-no-i18n>' . $h($r['username']) . '</span></p>'
            // Ziele von Links mit Altersprüfung nie hier ausschreiben (Zentrale ist nicht der 18+-Bereich)
            . '<p data-no-i18n>' . ((int)$r['adult'] ? 'Ziel nicht angezeigt (Altersprüfung)' : $h($r['target'])) . '</p>'
            . ((int)$r['l_updated'] > (int)$r['created'] ? '<p><b>Seit der Meldung geändert</b> – das frühere Ziel steht im Protokoll („GhostLinks: Ziel geändert“).</p>' : '')
            . ($r['note'] === '' ? '' : (gl_hidden($r, $gate) ? '<p>Text der Meldung nicht angezeigt.</p>' : '<p data-no-i18n>„' . $h($r['note']) . '“</p>'))
            . '<div class="gla-acts">' . $btn('block', $r['code'], (int)$r['blocked'] ? 'Gesperrt lassen' : 'Sperren') . $btn('user', $r['code'], 'Alle Links des Kontos sperren') . $btn('dismiss', $r['code'], 'Meldung erledigt') . '</div></div>';
    }
    echo '</div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Link bearbeiten</span></div>' . $form('gl_mod')
        . '<label>Kürzel oder Adresse<br><input type="text" name="ref" required maxlength="200"></label><label>Aktion<br><select name="what"><option value="block">Sperren</option><option value="unblock">Freigeben</option><option value="approve">Ziel freigeben (ohne Vorschau)</option><option value="user">Alle Links des Kontos sperren</option><option value="delete">Löschen</option></select></label>'
        . '<label>Grund<br><input type="text" name="reason" maxlength="200"></label><button class="btn">Ausführen</button></form></div>';
    $on = setting('ghostlinks_new', GL_DEFAULTS['ghostlinks_new']) === '1';
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Regeln</span></div>' . $form('gl_settings')
        . '<label><input type="checkbox" name="new" value="1"' . ($on ? ' checked' : '') . '> Neue Konten: fremde Ziele zeigen erst die Vorschau</label>'
        . '<label><input type="checkbox" name="favicon" value="1"' . (setting('ghostlinks_favicon', GL_DEFAULTS['ghostlinks_favicon']) === '1' ? ' checked' : '') . '> Symbole (Favicons) der Ziel-Webseiten holen und anzeigen</label>'
        . '<label>Neu sind Konten bis Tag<br><input type="number" name="newdays" min="1" max="365" value="' . gl_setting_int('ghostlinks_newdays') . '"></label>'
        . '<label>Neue Links je Person und Tag<br><input type="number" name="day" min="1" max="10000" value="' . gl_setting_int('ghostlinks_day') . '"></label>'
        . '<label>Links je Person höchstens<br><input type="number" name="max" min="1" max="100000" value="' . gl_setting_int('ghostlinks_max') . '"></label>'
        . '<label style="width:100%">Sperrliste: je Zeile eine Domain (mit Unterdomains) oder ein Muster mit *<br><textarea name="blocklist" rows="6" data-no-i18n>' . $h(setting('ghostlinks_blocklist', '')) . '</textarea></label>'
        . '<button class="btn">Speichern</button></form></div>';
    $st = site_db();
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Stand</span></div><p>Links: ' . (int)$st->query('SELECT COUNT(*) FROM gl_links')->fetchColumn() . ' · gesperrt: ' . (int)$st->query('SELECT COUNT(*) FROM gl_links WHERE blocked = 1')->fetchColumn()
        . '</p><p>Kurz-Domain: ' . (gl_host() !== '' ? '<span data-no-i18n>' . $h(gl_host()) . '</span>' : 'keine – auf dem Server: <code>ghostnode links einrichten --domain=…</code>') . '</p></div></div>';
}
