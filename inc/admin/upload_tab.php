<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – „📤 Upload“ (GhostDrop, inc/modules/upload.php):
 *  • Zahlen (Dateien, Speicher, gesperrt, offene Meldungen, letzte 24 Std., Konten) und Stand der Subdomain.
 *  • Einstellungen (Recht system.manage): Uploads pausieren, Größe je Datei, Kontingent (Standard + je Rolle), Tagesgrenze, automatisch
 *    sperren ab N Meldungen und höchstens M je Stunde, Mindest-Freiplatz und Gesamtgrenze des Speichers.
 *  • Warteschlange (Recht upload.moderate): gemeldete Dateien sperren (451), freigeben, löschen (410), Konto vom Hochladen ausschließen;
 *    Datei per ID/Adresse direkt sperren oder löschen; ausgeschlossene Konten wieder zulassen. Alles im Protokoll.
 */
require_once __DIR__ . '/../modules/upload.php';
require_once __DIR__ . '/../modules/gsantrag.php';

const UPL_ADMIN_TABS = ['uploads' => ['📤', 'Upload', ['upload.moderate', 'system.manage']]];
const UPL_ADMIN_ACTIONS = ['upl_settings' => 'system.manage', 'upl_block' => 'upload.moderate', 'upl_unblock' => 'upload.moderate', 'upl_delete' => 'upload.moderate',
    'upl_ban' => 'upload.moderate', 'upl_unban' => 'upload.moderate'];

/** ID aus „AbC123…“, „https://up.x/AbC….png“ oder „…/v/AbC…“ */
function upl_admin_id(string $s): string {
    $s = trim($s);
    if (preg_match('#(?:^|/)(?:v/|t/)?([0-9A-Za-z]{' . UPL_ID_LEN . '})(?:\.[a-z]{3,4})?/?$#', $s, $m)) return $m[1];
    return '';
}

function admin_upl_post(string $act, array $in, ?array $me = null): string {
    $me = $me ?? current_user() ?? [];
    $need = UPL_ADMIN_ACTIONS[$act] ?? null;   // Recht hier noch einmal prüfen (nicht nur in admin.php)
    if ($need === null || !in_array($need, (array)($me['permissions'] ?? []), true)) throw new InvalidArgumentException('Dafür fehlt das Recht „' . ($need ?? '?') . '“.');
    try {
        if ($act === 'upl_settings') return upl_settings_save($in, $me);
        if ($act === 'upl_ban') return upl_ban((int)($in['uid'] ?? 0), $me, (string)($in['reason'] ?? ''));
        if ($act === 'upl_unban') return upl_unban((int)($in['uid'] ?? 0), $me);
        $id = upl_admin_id((string)($in['id'] ?? ''));
        if ($id === '') throw new UplError('Keine gültige Upload-ID oder Adresse.');
        if ($act === 'upl_block') return upl_block($id, $me, (string)($in['reason'] ?? ''));
        if ($act === 'upl_unblock') return upl_unblock($id, $me);
        if ($act === 'upl_delete') { if (!upl_delete($id, 'mod', $me, mb_substr(trim((string)($in['reason'] ?? '')), 0, 200))) throw new UplError('Upload nicht gefunden.'); return 'Upload ' . $id . ' gelöscht – ausgeliefert wird jetzt 410.'; }
    } catch (UplError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_upl_view(): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $st = upl_stats(); $s = upl_settings(); $conf = upl_conf();
    $mod = can('upload.moderate'); $sys = can('system.manage');
    $f = fn(string $act) => '<form method="POST" action="admin.php?tab=uploads" class="upa-f"><input type="hidden" name="tab" value="uploads"><input type="hidden" name="action" value="' . $act . '">';
    echo '<style>.upa-f{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0}.upa-f input[type=text]{min-height:32px;min-width:180px;flex:1}.upa-f .btn{min-height:32px}'
        . '.upa-kv{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 12px;margin:0;font-size:.9rem}.upa-kv dt{color:var(--text-muted)}.upa-kv dd{margin:0;overflow-wrap:anywhere}'
        . '.upa-row{display:grid;grid-template-columns:88px minmax(0,1fr);gap:12px;padding:12px 0;border-bottom:1px solid var(--border-color)}.upa-row img,.upa-ph{width:88px;height:88px;object-fit:cover;border-radius:8px;background:#0b121b}'
        . '.upa-ph{display:flex;align-items:center;justify-content:center;color:var(--text-muted);font-weight:700;border:1px solid var(--border-color)}.upa-row ul{margin:4px 0 8px;padding-left:18px;font-size:.85rem}'
        . '.upa-acts{display:flex;flex-wrap:wrap;gap:8px}.upa-set{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 14px}.upa-set label{display:flex;flex-direction:column;gap:4px;font-size:.85rem;color:var(--text-muted)}'
        . '.upa-set label.chk{flex-direction:row;align-items:center;gap:8px;color:inherit;min-height:32px}.upa-set input[type=number]{min-height:32px}.upa-set .wide{grid-column:1/-1}'
        . '@media (max-width:640px){.upa-set{grid-template-columns:minmax(0,1fr)}}@media (pointer:coarse){.upa-f .btn,.upa-f input[type=text],.upa-set input[type=number]{min-height:44px}}</style>';
    echo '<div class="grid">';
    // Zahlen + Stand
    echo '<div class="panel sz-m"><div class="panel-title"><span>// GhostDrop</span></div><dl class="upa-kv">'
        . '<dt>Subdomain</dt><dd>' . ($conf['host'] !== '' ? '<a href="https://' . $h($conf['host']) . '/" target="_blank" rel="noopener">' . $h($conf['host']) . '</a> ● eingerichtet' : '<span class="sv-bad">nicht eingerichtet</span> – DNS-Eintrag <code>up</code> anlegen, dann <code>ghostnode update</code>') . '</dd>'
        . '<dt>Zustand</dt><dd>' . (upl_panic() ? 'Not-Aus – keine neuen Uploads' : ($s['paused'] ? 'pausiert' : (upl_maintenance() ? 'Wartung' : '● nimmt Uploads an'))) . '</dd>'
        . '<dt>Dateien</dt><dd>' . (int)$st['files'] . ' aktiv · ' . (int)$st['blocked'] . ' gesperrt · ' . (int)$st['deleted'] . ' gelöscht (410)</dd>'
        . '<dt>Speicher</dt><dd>' . $h(upl_human((int)$st['bytes'])) . ' von ' . (int)$st['users'] . ' Konto/Konten · Ordner <code>' . $h(UPL_DIR) . '</code></dd>'
        . '<dt>Letzte 24 Std.</dt><dd>' . (int)$st['day'] . ' Upload(s)</dd>'
        . '<dt>Meldungen</dt><dd>' . ((int)$st['reports'] ? '<b>' . (int)$st['reports'] . ' Datei(en) gemeldet</b>' : 'keine offenen') . ' · ' . (int)$st['bans'] . ' Konto/Konten ausgeschlossen</dd></dl></div>';
    // Einstellungen
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Einstellungen</span></div>';
    if ($sys) {
        $roles = site_db()->query("SELECT id, name, slug, is_system FROM roles WHERE kind <> 'trenner' ORDER BY position DESC, id")->fetchAll(PDO::FETCH_ASSOC);
        echo '<form method="POST" action="admin.php?tab=uploads" class="upa-set"><input type="hidden" name="tab" value="uploads"><input type="hidden" name="action" value="upl_settings">'
            . '<label class="chk"><input type="checkbox" name="paused" value="1"' . ($s['paused'] ? ' checked' : '') . '> Uploads pausieren</label>'
            . '<span></span>'
            . '<label>Größe je Datei (MB)<input type="number" name="max_mb" min="1" max="100" value="' . (int)$s['max_mb'] . '"></label>'
            . '<label>Kontingent je Konto (MB)<input type="number" name="quota_mb" min="0" max="1048576" value="' . (int)$s['quota_mb'] . '"></label>'
            . '<label>Uploads je Konto in 24 Std.<input type="number" name="day_limit" min="1" max="10000" value="' . (int)$s['day_limit'] . '"></label>'
            . '<label>Automatisch sperren ab Meldungen (0 = aus)<input type="number" name="auto_block" min="0" max="50" value="' . (int)$s['auto_block'] . '"></label>'
            . '<label>Höchstens automatische Sperren je Stunde<input type="number" name="auto_hour" min="0" max="1000" value="' . (int)$s['auto_hour'] . '"></label>'
            . '<label>Mindestens frei auf dem Speicher (MB)<input type="number" name="min_free_mb" min="0" max="1048576" value="' . (int)$s['min_free_mb'] . '"></label>'
            . '<label>Gesamtgrenze aller Uploads (GB, 0 = keine)<input type="number" name="total_gb" min="0" max="100000" value="' . (int)$s['total_gb'] . '"></label>'
            . '<details class="wide"><summary>Kontingent je Rolle (leer = Standard; es gilt der größte Wert der eigenen Rollen – „Supporter“ gibt nichts, mehr Speicher gibt es auf Antrag: ' . (int)gsa_upload_mb() . ' MB)</summary><div class="upa-set" style="margin-top:8px">';
        foreach ($roles as $r) {
            if ((string)$r['slug'] === 'supporter') continue;   // nur Dank-Abzeichen – mehr Kontingent gibt „Mehr Speicher“ auf Antrag (Zentrale → Anträge)
            $def = (int)$r['is_system'] ? UPL_QUOTA_ADMIN_MB : null;
            $v = $s['quota_roles'][(string)(int)$r['id']] ?? null;
            echo '<label>' . $h($r['name']) . ' (MB)<input type="number" name="role_quota[' . (int)$r['id'] . ']" min="0" max="1048576" value="' . ($v !== null ? (int)$v : '') . '" placeholder="' . ($def !== null ? $def . ' (Standard der Rolle)' : 'Standard') . '"></label>';
        }
        echo '</div></details><div class="wide"><button class="btn btn-gold">Speichern</button></div></form>';
    } else echo '<p class="muted small">Pause ' . ($s['paused'] ? 'an' : 'aus') . ' · ' . (int)$s['max_mb'] . ' MB je Datei · ' . (int)$s['quota_mb'] . ' MB je Konto. Ändern: Recht „System“.</p>';
    echo '<p class="muted small">Not-Aus und Wartung sperren neue Uploads automatisch; vorhandene Dateien bleiben erreichbar. Nur jugendfreie Inhalte. Nur PNG, JPEG, WebP und GIF.</p></div>';
    if (!$mod) { echo '</div>'; return; }
    // Warteschlange
    $open = upl_reports_open(100);
    $base = upl_configured() ? upl_base() : '';
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Gemeldete Dateien (' . count($open) . ')</span></div>';
    if ($cap = upl_auto_capped()) echo '<p class="sv-bad small" role="alert">' . gn_ui('warnung') . ' Grenze für automatische Sperren erreicht (' . $h(date('d.m.Y H:i', $cap)) . ') – gemeldete Dateien blieben online. Bitte die Meldungen prüfen; die Grenze steht in den Einstellungen.</p>';
    if (!$open) echo '<p class="muted">Keine offenen Meldungen.</p>';
    foreach ($open as $r) {
        $id = $r['id'];
        $img = $base !== '' && $r['thumb_ext'] !== '' && $r['status'] === 'active' ? '<img src="' . $h($base . '/t/' . $id . '.' . $r['thumb_ext']) . '" alt="Vorschau der gemeldeten Datei ' . $h($id) . '" width="88" height="88" loading="lazy">'
            : '<span class="upa-ph">' . ($r['status'] === 'blocked' ? '451' : $h(strtoupper($r['ext'] ?: '?'))) . '</span>';
        echo '<div class="upa-row">' . $img . '<div><b data-no-i18n>' . $h($id . '.' . $r['ext']) . '</b> <small class="muted">' . ($r['status'] === 'blocked' ? '⛔ gesperrt · ' : '') . 'von '
            . ($r['owner'] ? '@' . $h($r['username'] ?: '#' . $r['owner']) . ' (#' . (int)$r['owner'] . ')' : 'gelöschtem Konto') . ' · ' . count($r['reports']) . ' Meldung(en)</small>'
            . ($base !== '' && $r['status'] === 'active' ? ' · <a href="' . $h($base . '/v/' . $id) . '" target="_blank" rel="noopener noreferrer">ansehen</a>' : '') . '<ul>';
        foreach (array_slice($r['reports'], 0, 8) as $rp) echo '<li>' . $h($rp['reason']) . ($rp['note'] !== '' ? ' – „' . $h($rp['note']) . '“' : '') . ($rp['contact'] !== '' ? ' · Kontakt: <span data-no-i18n>' . $h($rp['contact']) . '</span>' : '') . ' <small class="muted">' . $h(date('d.m.Y H:i', $rp['created'])) . ($rp['by_user'] ? ' · angemeldet' : '') . '</small></li>';
        echo '</ul><div class="upa-acts">';
        if ($r['status'] !== 'blocked') echo $f('upl_block') . '<input type="hidden" name="id" value="' . $h($id) . '"><input type="text" name="reason" maxlength="300" placeholder="Grund (Protokoll, sieht die Person)" aria-label="Grund für die Sperre von ' . $h($id) . '"><button class="btn btn-danger">' . gn_ui('stopp') . ' Sperren (451)</button></form>';
        echo $f('upl_unblock') . '<input type="hidden" name="id" value="' . $h($id) . '"><button class="btn">✓ Freigeben</button></form>'
            . $f('upl_delete') . '<input type="hidden" name="id" value="' . $h($id) . '"><input type="hidden" name="reason" value="nach Meldung"><button class="btn btn-danger">Löschen (410)</button></form>';
        if ($r['owner']) echo $f('upl_ban') . '<input type="hidden" name="uid" value="' . (int)$r['owner'] . '"><input type="hidden" name="reason" value="nach Meldung zu ' . $h($id) . '"><button class="btn">Konto vom Hochladen ausschließen</button></form>';
        echo '</div></div></div>';
    }
    echo '</div>';
    // Direkt handeln
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Datei direkt sperren oder löschen</span></div>'
        . $f('upl_block') . '<input type="text" name="id" required placeholder="ID oder Adresse" aria-label="Upload-ID oder Adresse zum Sperren"><input type="text" name="reason" maxlength="300" placeholder="Grund" aria-label="Grund"><button class="btn btn-danger">' . gn_ui('stopp') . ' Sperren (451)</button></form><br>'
        . $f('upl_delete') . '<input type="text" name="id" required placeholder="ID oder Adresse" aria-label="Upload-ID oder Adresse zum Löschen"><input type="text" name="reason" maxlength="200" placeholder="Grund" aria-label="Grund"><button class="btn btn-danger">Löschen (410)</button></form><br>'
        . $f('upl_unblock') . '<input type="text" name="id" required placeholder="ID oder Adresse" aria-label="Upload-ID oder Adresse zum Freigeben"><button class="btn">✓ Freigeben</button></form>'
        . '<p class="muted small">451 = gesperrt (Datei liegt in der Quarantäne, Freigeben holt sie zurück). 410 = endgültig gelöscht.</p></div>';
    // ausgeschlossene Konten
    $bans = upl_bans();
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Vom Hochladen ausgeschlossen (' . count($bans) . ')</span></div>';
    if (!$bans) echo '<p class="muted">Niemand.</p>';
    foreach ($bans as $b) echo '<div class="upa-acts" style="align-items:center;margin-bottom:6px"><span>@' . $h($b['username'] ?: '#' . $b['user_id']) . ' <small class="muted">' . $h($b['reason']) . ' · ' . $h(date('d.m.Y', (int)$b['created'])) . '</small></span>'
        . $f('upl_unban') . '<input type="hidden" name="uid" value="' . (int)$b['user_id'] . '"><button class="btn btn-sm">Wieder zulassen</button></form></div>';
    echo $f('upl_ban') . '<input type="text" name="uid" inputmode="numeric" pattern="[0-9]+" required placeholder="Konto-Nummer" aria-label="Konto-Nummer"><input type="text" name="reason" maxlength="200" placeholder="Grund" aria-label="Grund"><button class="btn">Ausschließen</button></form></div>';
    echo '</div>';
}
