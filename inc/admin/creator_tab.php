<?php
/**
 * Admin-Zentrale – Bereich „🎨 Creator“ (9.3, Recht creator.moderate; Administratoren haben es immer).
 * Einstellungen (Bereiche an/aus, wer Creator ist, Grenzen), offene Meldungen, Creator-Seiten, Aufträge im Board, Sperren fürs Board.
 * Alle Aktionen laufen über guard_post (Herkunft + Recht) und landen im Protokoll. Logik: inc/modules/creator.php.
 */
require_once __DIR__ . '/../modules/creator.php';

/** 9.9: der Reiter ist für beide Rechte sichtbar; Moderation (creator.moderate) und Verifizierung (creator.verify) sind getrennt */
const CR_ADMIN_TABS = ['creator' => ['🎨', 'Creator', ['creator.moderate', 'creator.verify']]];
const CR_ADMIN_ACTIONS = ['cr_settings', 'cr_report', 'cr_mod', 'cr_ban'];
/** 9.9: Verifizierungs-Entscheidungen – eigenes Recht (admin.php: perm_for) */
const CR_VERIFY_ACTIONS = ['cr_verify'];

function admin_creator_post(string $act, array $in): string {
    cr_schema();
    $me = current_user();
    $by = (string)($me['username'] ?? '?');
    switch ($act) {
        case 'cr_settings':
            cr_settings_save($in);
            audit('Creator: Einstellungen gespeichert', 'wer: ' . cr_cfg('who') . ', Board: ' . cr_cfg('board'), 'warn');
            return 'Einstellungen gespeichert.';
        case 'cr_report': {
            $do = (string)($in['do'] ?? '');
            cr_report_resolve((int)($in['id'] ?? 0), $do, $by);
            audit('Creator: Meldung ' . ($do === 'remove' ? 'umgesetzt (Inhalt entfernt)' : 'verworfen'), '#' . (int)($in['id'] ?? 0), $do === 'remove' ? 'warn' : 'info');
            return $do === 'remove' ? 'Inhalt entfernt, Meldung erledigt.' : 'Meldung verworfen.';
        }
        case 'cr_mod': {
            $kind = (string)($in['kind'] ?? '');
            $on = !empty($in['remove']);
            if (!isset(CR_REPORT_KINDS[$kind])) throw new InvalidArgumentException('Unbekannter Inhalt.');
            cr_mod_set($kind, (int)($in['ref'] ?? 0), $on);
            audit('Creator: ' . CR_REPORT_KINDS[$kind] . ($on ? ' ausgeblendet' : ' wiederhergestellt'), '#' . (int)($in['ref'] ?? 0), 'warn');
            return CR_REPORT_KINDS[$kind] . ($on ? ' ausgeblendet.' : ' wiederhergestellt.');
        }
        case 'cr_verify': {
            $do = (string)($in['do'] ?? '');
            cv_decide((array)$me, (int)($in['user'] ?? 0), $do, (string)($in['reason'] ?? ''));
            return ['approve' => 'Verifizierung freigegeben.', 'reject' => 'Antrag abgelehnt.', 'revoke' => 'Verifizierung entzogen.'][$do] ?? 'Erledigt.';
        }
        case 'cr_ban': {
            $uid = (int)($in['user'] ?? 0);
            $u = $uid ? user_load($uid) : null;
            if (!$u) throw new InvalidArgumentException('Benutzer nicht gefunden.');
            if (!empty($u['role_is_system']) && empty($me['role_is_system'])) throw new InvalidArgumentException('Administratoren kann nur ein Administrator sperren.');
            $on = !empty($in['ban']);
            cr_ban_set($uid, $on);
            audit('Creator: Konto ' . ($on ? 'gesperrt' : 'entsperrt'), user_label($u), 'warn');
            return 'Konto ' . user_label($u) . ($on ? ' für den Creator-Bereich gesperrt.' : ' entsperrt.');
        }
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function cr_admin_form(string $act, array $hidden = [], string $attrs = ''): string {
    $h = '<form method="POST"' . $attrs . '><input type="hidden" name="tab" value="creator"><input type="hidden" name="action" value="' . e($act) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return $h;
}

/** 9.9: Panel „Verifizierung“ (Anträge prüfen, Abzeichen entziehen) */
function admin_creator_verify_panel(): void {
    $req = cv_list('requested'); $ok = cv_list('verified');
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('v-checkliste', 22) . ' Verifizierung – Anträge (' . count($req) . ')</span></div>';
    if (!$req) echo '<p class="muted">Keine offenen Anträge.</p>';
    else {
        echo '<div class="cr-gna-scroll"><table class="cr-gna-tbl"><thead><tr><th>Creator</th><th>Begründung / Nachweis</th><th>Seit</th><th>Entscheidung</th></tr></thead><tbody>';
        foreach ($req as $r) {
            $slug = preg_match(ME_SLUG_RE, (string)$r['slug']) ? (string)$r['slug'] : '';
            echo '<tr><td>' . ($slug !== '' ? '<a href="' . e(cr_url($slug)) . '" target="_blank" rel="noopener">' . e($r['name']) . '</a>' : e($r['name'])) . '</td><td>' . nl2br(e($r['note'])) . '</td><td>' . e(date('d.m.Y', (int)$r['requested'])) . '</td>'
                . '<td><div class="cr-gna-act">' . cr_admin_form('cr_verify', ['user' => (int)$r['user_id'], 'do' => 'approve']) . '<button class="btn btn-sm btn-gold">Freigeben</button></form>'
                . cr_admin_form('cr_verify', ['user' => (int)$r['user_id'], 'do' => 'reject']) . '<input type="text" name="reason" maxlength="300" placeholder="Begründung (Pflicht)" aria-label="Begründung der Ablehnung" required><button class="btn btn-sm btn-red">Ablehnen</button></form></div></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<h3 style="margin-top:18px">Verifizierte Creator (' . count($ok) . ')</h3>';
    if (!$ok) echo '<p class="muted">Noch niemand.</p>';
    else {
        echo '<div class="cr-gna-scroll"><table class="cr-gna-tbl"><thead><tr><th>Creator</th><th>Freigegeben von</th><th>Entziehen</th></tr></thead><tbody>';
        foreach ($ok as $r) echo '<tr><td>' . e($r['name']) . '</td><td>' . e((string)$r['decided_by']) . ', ' . e(date('d.m.Y', (int)$r['decided_at'])) . '</td><td>'
            . cr_admin_form('cr_verify', ['user' => (int)$r['user_id'], 'do' => 'revoke']) . '<input type="text" name="reason" maxlength="300" placeholder="Begründung (Pflicht)" aria-label="Begründung des Entzugs" required><button class="btn btn-sm btn-red">Entziehen</button></form></td></tr>';
        echo '</tbody></table></div>';
    }
    echo '<p class="muted small">Jede Entscheidung steht im Protokoll. Eigene Anträge entscheidet jemand anderes.</p></div>';
}

function admin_creator_view(): void {
    cr_schema();
    $o = cr_admin_overview();
    $chk = fn(string $k, string $label, string $hint = '') => '<label class="cr-gna-check"><input type="checkbox" name="' . $k . '" value="1"' . (cr_cfg($k) === '1' ? ' checked' : '') . '><span><b>' . e($label) . '</b>' . ($hint !== '' ? '<small>' . e($hint) . '</small>' : '') . '</span></label>';
    $num = fn(string $k, string $label) => '<label class="cr-gna-row"><span>' . e($label) . '</span><input type="number" name="' . $k . '" min="' . CR_LIMITS[$k][0] . '" max="' . CR_LIMITS[$k][1] . '" value="' . cr_int($k) . '"></label>';
    echo '<style>.cr-gna-check{display:flex;gap:10px;align-items:flex-start;margin:8px 0;min-height:28px;cursor:pointer}.cr-gna-check input{width:20px;height:20px;flex:none;margin-top:2px}'
        . '.cr-gna-check small{display:block;color:var(--text-muted);font-size:.75rem}.cr-gna-row{display:block;margin:8px 0}.cr-gna-row span{display:block;font-size:.8rem;margin-bottom:3px}.cr-gna-row input,.cr-gna-row select{width:100%;box-sizing:border-box;min-height:32px}'
        . '.cr-gna-two{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:0 12px}@media(max-width:700px){.cr-gna-two{grid-template-columns:1fr}}'
        . '.cr-gna-tbl{width:100%;border-collapse:collapse;font-size:.85rem}.cr-gna-tbl th,.cr-gna-tbl td{border-bottom:1px solid rgba(56,213,230,.15);padding:6px;text-align:left;vertical-align:top}.cr-gna-tbl th{color:var(--text-muted);font-size:.75rem;white-space:nowrap}'
        . '.cr-gna-tbl td{overflow-wrap:break-word;hyphens:auto}.cr-gna-act{display:flex;flex-wrap:wrap;gap:6px}.cr-gna-act form{margin:0}.cr-gna-scroll{overflow-x:auto}</style>';
    $verifyOnly = can('creator.verify') && !can('creator.moderate');   // nur Verifizierung: Moderations-Panels bleiben weg (der Reiter ist für beide Rechte offen)
    echo '<div class="grid2">';
    if (can('creator.verify')) admin_creator_verify_panel();
    if ($verifyOnly) { echo '</div>'; return; }
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('creator', 22) . ' Überblick</span></div>'
        . '<div class="kv"><span class="muted">Bereich</span><b>' . (cr_on() ? 'an' : 'aus') . '</b></div>'
        . '<div class="kv"><span class="muted">Öffentliche Seiten</span><b>' . $o['pages'] . '</b></div><div class="kv"><span class="muted">Ausgeblendet</span><b>' . $o['hidden'] . '</b></div>'
        . '<div class="kv"><span class="muted">Portfolio-Bilder</span><b>' . $o['items'] . '</b></div><div class="kv"><span class="muted">Offene Aufträge</span><b>' . $o['requests'] . '</b></div>'
        . '<div class="kv"><span class="muted">Auf Wartelisten</span><b>' . $o['waiting'] . '</b></div><div class="kv"><span class="muted">Offene Meldungen</span><b>' . $o['reports'] . '</b></div>'
        . '<p class="muted small"><a href="creator.php">Verzeichnis</a> · <a href="creatorboard.php">Auftrags-Board</a>. Creator ist, wer das Recht <code>creator.page</code> hat (Rollen & Rechte).</p></div>';

    echo '<div class="panel sz-l"><div class="panel-title"><span>// ' . gn_img('einstellungen', 22) . ' Einstellungen</span></div>' . cr_admin_form('cr_settings')
        . '<div class="cr-gna-two"><div>' . $chk('on', 'Creator-Bereich eingeschaltet', 'aus = keine Creator-Seiten, kein Board') . $chk('portfolio', 'Portfolio (Bilder)') . $chk('wait', 'Wartelisten')
        . $chk('links', 'Shop-Links', 'nur https, Klicks über Weiterleitung gezählt') . $chk('stats', 'Statistik', 'Tageszähler ohne IP-Adressen') . $chk('board', 'Auftrags-Board')
        . '<label class="cr-gna-row"><span>Wer bekommt eine Creator-Seite?</span><select name="who">';
    foreach (['perm' => 'nur Rollen mit dem Recht „creator.page“', 'perm_tag' => 'Recht „creator.page“ oder Nexus-Tag „Creator“', 'all' => 'alle angemeldeten Konten'] as $k => $l)
        echo '<option value="' . $k . '"' . (cr_cfg('who') === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    echo '</select></label></div><div>'
        . $num('max_items', 'Bilder je Creator') . $num('max_mb', 'MB je Bild') . $num('uploads_day', 'Uploads je Tag') . $num('max_links', 'Shop-Links je Creator')
        . $num('wait_max', 'Plätze je Warteliste') . $num('joins_day', 'Wartelisten-Beitritte je Konto und Tag') . '</div></div>'
        . '<div class="cr-gna-two">' . $num('req_day', 'Neue Aufträge je Konto und Tag') . $num('req_open', 'Offene Aufträge je Konto') . $num('offers_day', 'Angebote je Creator und Tag')
        . $num('reports_day', 'Meldungen je Konto und Tag') . $num('req_days', 'Aufträge sichtbar (Tage)') . '</div>'
        . '<p class="muted small">Keine 18+-Inhalte im Creator-Bereich (auch nicht für Verified 18+). Bilder werden immer neu kodiert, SVG ist nie erlaubt.</p><button class="btn btn-gold">Speichern</button></form></div>';

    // ---- Meldungen
    $rep = cr_reports('open');
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ⚑ Offene Meldungen (' . count($rep) . ')</span></div>';
    if (!$rep) echo '<p class="muted">Keine offenen Meldungen.</p>';
    else {
        echo '<div class="cr-gna-scroll"><table class="cr-gna-tbl"><thead><tr><th>Wann</th><th>Was</th><th>Inhalt</th><th>Grund</th><th>Von</th><th>Aktion</th></tr></thead><tbody>';
        foreach ($rep as $r) {
            $owner = (int)$r['owner'] ? user_load((int)$r['owner']) : null;
            $link = match ((string)$r['kind']) { 'request' => 'creatorboard.php?r=' . (int)$r['ref'], 'offer' => '', 'item' => 'creator.php?img=' . (int)$r['ref'] . '&s=f', 'page' => ($s = $owner ? cr_slug((int)$owner['id']) : '') !== '' ? cr_url($s) : '', default => '' };
            echo '<tr><td>' . e(date('d.m.Y H:i', (int)$r['created'])) . '</td><td>' . e(CR_REPORT_KINDS[$r['kind']] ?? $r['kind']) . ((int)$r['same'] > 1 ? ' <b>×' . (int)$r['same'] . '</b>' : '') . '</td>'
                . '<td>' . ($link !== '' ? '<a href="' . e($link) . '" target="_blank" rel="noopener">' . e(mb_substr((string)$r['preview'], 0, 160)) . '</a>' : e(mb_substr((string)$r['preview'], 0, 160))) . ($owner ? '<br><small class="muted">von ' . e(user_label($owner)) . '</small>' : '') . '</td>'
                . '<td>' . e(CR_REPORT_REASONS[$r['reason']] ?? $r['reason']) . ($r['detail'] !== '' ? '<br><small>' . e($r['detail']) . '</small>' : '') . '</td><td>' . e($r['reporter_name']) . '</td>'
                . '<td><div class="cr-gna-act">' . cr_admin_form('cr_report', ['id' => $r['id'], 'do' => 'remove']) . '<button class="btn btn-sm btn-red">Inhalt entfernen</button></form>'
                . cr_admin_form('cr_report', ['id' => $r['id'], 'do' => 'dismiss']) . '<button class="btn btn-sm">Verwerfen</button></form>'
                . ($owner && !cr_banned((int)$owner['id']) ? cr_admin_form('cr_ban', ['user' => (int)$owner['id'], 'ban' => 1]) . '<button class="btn btn-sm" title="Kann keine Creator-Seite mehr führen, nichts mehr einstellen, anbieten oder melden">Konto sperren</button></form>' : '')
                . '</div></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';

    // ---- Creator-Seiten
    $pages = cr_admin_pages();
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('creator', 22) . ' Creator-Seiten (' . count($pages) . ')</span></div>';
    if (!$pages) echo '<p class="muted">Noch keine Creator-Seiten.</p>';
    else {
        echo '<div class="cr-gna-scroll"><table class="cr-gna-tbl"><thead><tr><th>Creator</th><th>Status</th><th>Bilder</th><th>Aktion</th></tr></thead><tbody>';
        foreach ($pages as $p) {
            $uid = (int)$p['user_id'];
            $slug = preg_match(ME_SLUG_RE, (string)$p['slug']) ? (string)$p['slug'] : '';
            echo '<tr><td>' . ($slug !== '' ? '<a href="' . e(cr_url($slug)) . '" target="_blank" rel="noopener">' . e($p['name']) . '</a>' : e($p['name'])) . '<br><small class="muted">' . e(mb_substr((string)$p['headline'], 0, 80)) . '</small></td>'
                . '<td>' . ((int)$p['hidden'] ? 'ausgeblendet' : ((int)$p['enabled'] ? 'öffentlich' : 'Entwurf')) . (cr_banned($uid) ? '<br><b>gesperrt</b>' : '') . '</td><td>' . (int)$p['items'] . '</td>'
                . '<td><div class="cr-gna-act">' . cr_admin_form('cr_mod', ['kind' => 'page', 'ref' => $uid, 'remove' => (int)$p['hidden'] ? 0 : 1]) . '<button class="btn btn-sm' . ((int)$p['hidden'] ? '' : ' btn-red') . '">' . ((int)$p['hidden'] ? 'Wieder zeigen' : 'Ausblenden') . '</button></form>'
                . cr_admin_form('cr_ban', ['user' => $uid, 'ban' => cr_banned($uid) ? 0 : 1]) . '<button class="btn btn-sm">' . (cr_banned($uid) ? 'Entsperren' : 'Sperren') . '</button></form></div></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';

    // ---- Aufträge
    $reqs = cr_admin_requests();
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('auftraege', 22) . ' Neueste Aufträge</span></div>';
    if (!$reqs) echo '<p class="muted">Noch keine Aufträge.</p>';
    else {
        echo '<div class="cr-gna-scroll"><table class="cr-gna-tbl"><thead><tr><th>Auftrag</th><th>Von</th><th>Status</th><th>Aktion</th></tr></thead><tbody>';
        foreach ($reqs as $r) {
            echo '<tr><td><a href="creatorboard.php?r=' . $r['id'] . '" target="_blank" rel="noopener">' . e(mb_substr($r['title'], 0, 80)) . '</a><br><small class="muted">' . e(date('d.m.Y', $r['created'])) . '</small></td><td>' . e($r['name']) . (cr_banned($r['user_id']) ? '<br><b>gesperrt</b>' : '') . '</td>'
                . '<td>' . e(['open' => 'offen', 'closed' => 'geschlossen', 'removed' => 'entfernt'][$r['status']] ?? $r['status']) . '</td>'
                . '<td><div class="cr-gna-act">' . cr_admin_form('cr_mod', ['kind' => 'request', 'ref' => $r['id'], 'remove' => $r['status'] === 'removed' ? 0 : 1]) . '<button class="btn btn-sm' . ($r['status'] === 'removed' ? '' : ' btn-red') . '">' . ($r['status'] === 'removed' ? 'Wiederherstellen' : 'Entfernen') . '</button></form>'
                . cr_admin_form('cr_ban', ['user' => $r['user_id'], 'ban' => cr_banned($r['user_id']) ? 0 : 1]) . '<button class="btn btn-sm">' . (cr_banned($r['user_id']) ? 'Entsperren' : 'Sperren') . '</button></form></div></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';

    // ---- Ausgeblendete Bilder & entfernte Angebote (wiederherstellen)
    $hid = cr_admin_hidden();
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('datenschutz', 22) . ' Ausgeblendet (' . (count($hid['items']) + count($hid['offers'])) . ')</span></div>';
    if (!$hid['items'] && !$hid['offers']) echo '<p class="muted">Nichts ausgeblendet.</p>';
    else {
        echo '<div class="cr-gna-scroll"><table class="cr-gna-tbl"><thead><tr><th>Was</th><th>Inhalt</th><th>Von</th><th>Aktion</th></tr></thead><tbody>';
        foreach ($hid['items'] as $i) echo '<tr><td>Portfolio-Bild</td><td><a href="creator.php?img=' . (int)$i['id'] . '&amp;s=f" target="_blank" rel="noopener">' . e($i['title'] !== '' ? mb_substr((string)$i['title'], 0, 80) : 'Bild #' . (int)$i['id']) . '</a></td><td>' . e($i['name']) . '</td>'
            . '<td>' . cr_admin_form('cr_mod', ['kind' => 'item', 'ref' => (int)$i['id'], 'remove' => 0]) . '<button class="btn btn-sm">Wieder zeigen</button></form></td></tr>';
        foreach ($hid['offers'] as $o) echo '<tr><td>Angebot</td><td><a href="creatorboard.php?r=' . (int)$o['request_id'] . '" target="_blank" rel="noopener">' . e(mb_substr((string)$o['message'], 0, 120)) . '</a></td><td>' . e($o['name']) . '</td>'
            . '<td>' . cr_admin_form('cr_mod', ['kind' => 'offer', 'ref' => (int)$o['id'], 'remove' => 0]) . '<button class="btn btn-sm">Wiederherstellen</button></form></td></tr>';
        echo '</tbody></table></div>';
    }
    echo '</div></div>';
}
