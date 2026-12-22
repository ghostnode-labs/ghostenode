<?php
/**
 * Admin-Zentrale – Bereich „⭐ VIP-Listen“ (Recht vip.manage, standardmäßig nur Administratoren):
 * Listen je Welt, Einträge (Gruppe, Notiz, Ablauf), Ko-fi-Webhook, Gist-Spiegel. Logik: inc/modules/vip.php.
 */
require_once __DIR__ . '/../modules/vip.php';

const VIP_ADMIN_TABS = ['vip' => ['⭐', 'VIP-Listen', 'vip.manage']];
const VIP_ADMIN_ACTIONS = ['vip_list_save', 'vip_list_delete', 'vip_entry_save', 'vip_entry_delete', 'vip_entry_approve', 'vip_kofi_settings', 'vip_gist_settings', 'vip_gist_sync', 'vip_list_move', 'vip_list_sort', 'vip_entry_move', 'vip_kofi_test', 'vip_kofi_import', 'vip_kofi_log_clear', 'vip_kofi_assign', 'vip_kofi_map_delete', 'vip_style_save', 'vip_style_delete', 'vip_board_bg', 'vip_kr_assign', 'vip_kr_dismiss', 'vip_kr_settings', 'vip_kr_run'];

function admin_vip_post(string $act, array $in): string {
    vip_schema();
    switch ($act) {
        // 💖 Ko-fi → Rolle „Supporter“ (inc/modules/kofirole.php): Zuordnen/Einstellungen = Rechte-Vergabe → nur Besitzerin/RootAdmin (prüft das Modul)
        case 'vip_kr_assign':
        case 'vip_kr_dismiss':
        case 'vip_kr_settings':
        case 'vip_kr_run':
            require_once __DIR__ . '/../modules/kofirole.php';
            $_SESSION['vip_list'] = 'settings';
            $me = current_user() ?? [];
            if ($act === 'vip_kr_assign') return kr_assign($me, (int)($in['id'] ?? 0), (string)($in['user'] ?? ''));
            if ($act === 'vip_kr_dismiss') return kr_dismiss($me, (int)($in['id'] ?? 0));
            if ($act === 'vip_kr_settings') return kr_settings_save($me, $in);
            kr_need_assign($me, 'Ko-fi-Supporter abgleichen');
            return 'Ko-fi-Supporter abgeglichen: ' . kr_task() . '.';
        case 'vip_list_save':
            $id = vip_list_save($in);
            $_SESSION['vip_list'] = $id;
            audit('VIP-Liste gespeichert', (string)(vip_list($id)['slug'] ?? $id));
            return 'Liste gespeichert.';
        case 'vip_list_delete':
            $l = vip_list((int)($in['id'] ?? 0));
            if (!$l) throw new InvalidArgumentException('Liste nicht gefunden.');
            if (($in['confirm'] ?? '') !== $l['slug']) throw new InvalidArgumentException('Zum Löschen bitte die Kurzadresse „' . $l['slug'] . '“ eintippen.');
            vip_list_delete((int)$l['id']);
            unset($_SESSION['vip_list']);
            audit('VIP-Liste gelöscht', $l['slug'], 'warn');
            return 'Liste gelöscht.';
        case 'vip_entry_save':
            $lid = (int)($in['list'] ?? 0);
            $_SESSION['vip_list'] = $lid;
            $old = (int)($in['id'] ?? 0) > 0 ? vip_entry((int)$in['id']) : null;
            if ($old && (int)$old['list_id'] !== $lid) throw new InvalidArgumentException('Eintrag gehört zu einer anderen Liste.');
            vip_entry_save($lid, ['id' => (int)($in['id'] ?? 0), 'name' => (string)($in['name'] ?? ''), 'grp' => (string)($in['grp'] ?? ''), 'note' => (string)($in['note'] ?? ''),
                'expires' => vip_parse_date((string)($in['expires'] ?? '')), 'status' => $old ? (string)$old['status'] : 'ok', 'source' => $old ? (string)$old['source'] : 'admin']);
            audit('VIP-Eintrag gespeichert', vip_clean_name((string)($in['name'] ?? '')));
            // Ko-fi-Zuordnung merken: Ko-fi-Eintrag umbenannt, oder von Hand angelegt mit Notiz „Ko-fi: Name“
            $learned = ($old && vip_kofi_learn_rename($old, (string)($in['name'] ?? ''))) || (!$old && vip_kofi_learn_note((string)($in['note'] ?? ''), (string)($in['name'] ?? '')));
            if ($learned) audit('VIP-Listen: Ko-fi-Zuordnung gemerkt', vip_clean_name((string)($in['name'] ?? '')));
            return ($old ? 'Eintrag gespeichert.' : 'Eintrag hinzugefügt.') . ($learned ? ' Ko-fi-Zuordnung gemerkt – spätere Zahlungen landen unter diesem Namen.' : '');
        case 'vip_list_move':
            vip_list_move((int)($in['id'] ?? 0), (int)($in['dir'] ?? 1));
            $_SESSION['vip_list'] = (int)($in['id'] ?? 0);
            return 'Reihenfolge der Reiter geändert.';
        case 'vip_list_sort':
            $l = vip_list((int)($in['id'] ?? 0));
            if (!$l) throw new InvalidArgumentException('Liste nicht gefunden.');
            $sort = (string)($in['sort'] ?? '');
            if (!isset(VIP_SORTS[$sort])) throw new InvalidArgumentException('Unbekannte Sortierung.');
            vip_list_save(['id' => (int)$l['id'], 'slug' => $l['slug'], 'title' => $l['title'], 'world' => $l['world'], 'grp' => $l['grp'], 'kofi' => (int)$l['kofi'], 'gist' => (int)$l['gist'], 'sort' => $sort]);
            $_SESSION['vip_list'] = (int)$l['id'];
            return 'Sortierung: ' . VIP_SORTS[$sort] . '.';
        case 'vip_entry_move':
            $en = vip_entry((int)($in['id'] ?? 0));
            if (!$en) throw new InvalidArgumentException('Eintrag nicht gefunden.');
            vip_entry_move((int)$en['id'], (int)($in['dir'] ?? 1));
            $_SESSION['vip_list'] = (int)$en['list_id'];
            return 'Reihenfolge geändert.';
        case 'vip_kofi_test':
            $_SESSION['vip_list'] = 'settings';
            if ($p = vip_kofi_problems()) throw new InvalidArgumentException(implode(' ', $p));
            [$ok, $txt] = vip_kofi_selftest();
            if (!$ok) throw new InvalidArgumentException($txt);
            return $txt;
        case 'vip_kofi_log_clear':
            $_SESSION['vip_list'] = 'settings';
            set_setting('vip_kofi_log', '[]');
            return 'Protokoll geleert.';
        case 'vip_kofi_assign':
            $_SESSION['vip_list'] = 'settings';
            $log = vip_kofi_log_list();
            $x = $log[(int)($in['idx'] ?? -1)] ?? null;
            if (!is_array($x) || (int)($x['t'] ?? 0) !== (int)($in['t'] ?? 0) || (string)($x['k'] ?? '') === '') throw new InvalidArgumentException('Zustellung nicht mehr im Protokoll – bitte neu laden.');
            $n = vip_kofi_assign((string)$x['k'], (string)($x['f'] ?? $x['n'] ?? ''), (string)($in['vrc'] ?? ''));
            audit('VIP-Listen: Ko-fi-Name zugeordnet', vip_clean_name((string)($in['vrc'] ?? '')));
            return 'Zugeordnet: spätere Zahlungen dieses Unterstützers landen unter „' . vip_clean_name((string)($in['vrc'] ?? '')) . '“.' . ($n ? ' ' . $n . ' vorhandener Eintrag umbenannt.' : '');
        case 'vip_kofi_map_delete':
            $_SESSION['vip_list'] = 'settings';
            $k = (string)($in['key'] ?? '');
            if (!preg_match('/^(?:e:[0-9a-f]{64}|n:.{1,64})$/su', $k)) throw new InvalidArgumentException('Zuordnung nicht gefunden.');
            vip_kofi_map_delete($k);
            audit('VIP-Listen: Ko-fi-Zuordnung gelöscht', '');
            return 'Zuordnung gelöscht.';
        case 'vip_kofi_import':
            $_SESSION['vip_list'] = 'settings';
            $csv = (string)($in['csv'] ?? '');
            $f = $_FILES['csvfile'] ?? null;
            if (is_array($f) && ($f['error'] ?? 4) === UPLOAD_ERR_OK && is_uploaded_file((string)$f['tmp_name'])) {
                if ((int)$f['size'] > 2 * 1024 * 1024) throw new InvalidArgumentException('Die CSV ist zu groß (max. 2 MB).');
                $csv = (string)file_get_contents((string)$f['tmp_name']);
            }
            if (trim($csv) === '') throw new InvalidArgumentException('Bitte eine CSV-Datei wählen oder den Inhalt einfügen.');
            $r = vip_kofi_import_csv($csv, (int)($in['list'] ?? 0));
            audit('VIP-Listen: Ko-fi-Import', $r['added'] . ' neu, ' . $r['updated'] . ' verlängert');
            return 'Ko-fi-Import: ' . $r['added'] . ' neu, ' . $r['updated'] . ' verlängert, ' . $r['skipped'] . ' übersprungen (abgelaufen oder schon aktuell).';
        case 'vip_entry_delete':
        case 'vip_entry_approve':
            $en = vip_entry((int)($in['id'] ?? 0));
            if (!$en) throw new InvalidArgumentException('Eintrag nicht gefunden.');
            $_SESSION['vip_list'] = (int)$en['list_id'];
            if ($act === 'vip_entry_delete') { vip_entry_delete((int)$en['id']); audit('VIP-Eintrag entfernt', $en['name']); return 'Eintrag entfernt.'; }
            vip_entry_approve((int)$en['id']); audit('VIP-Eintrag freigegeben', $en['name']);
            return 'Eintrag freigegeben.';
        case 'vip_kofi_settings':
            // Wer den Verification Token setzt, kann Zustellungen fälschen und sich so die Rolle „Supporter“ geben → nur Besitzerin/RootAdmin
            $tokChange = !empty($in['token_clear']) || trim((string)($in['token'] ?? '')) !== '';
            if ($tokChange) { require_once __DIR__ . '/../modules/kofirole.php'; $_SESSION['vip_list'] = 'settings'; kr_need_assign(current_user(), 'Ko-fi-Verification-Token ändern'); }
            set_setting('vip_kofi_review', !empty($in['review']) ? '1' : '0');
            set_setting('vip_kofi_group', vip_clean_grp((string)($in['group'] ?? ''), 'KOFI'));
            set_setting('vip_kofi_sub_days', (string)max(1, min(400, (int)($in['sub_days'] ?? 35))));
            set_setting('vip_kofi_don_days', (string)max(0, min(3650, (int)($in['don_days'] ?? 0))));
            set_setting('vip_kofi_types', implode(',', array_values(array_intersect(VIP_KOFI_TYPES, (array)($in['types'] ?? [])))));
            $lid = (int)($in['list'] ?? 0);
            if ($lid > 0 && vip_list($lid)) { set_setting('vip_kofi_list', (string)$lid); vip_db()->prepare('UPDATE vip_lists SET kofi = CASE WHEN id = ? THEN 1 ELSE 0 END')->execute([$lid]); }
            elseif ($lid === 0) { set_setting('vip_kofi_list', ''); vip_db()->exec('UPDATE vip_lists SET kofi = 0'); }
            if (!empty($in['token_clear'])) vip_secret_set('kofi', '');
            elseif (trim((string)($in['token'] ?? '')) !== '') vip_secret_set('kofi', (string)$in['token']);
            if ($tokChange) audit('Ko-fi: Verification Token ' . (!empty($in['token_clear']) ? 'gelöscht' : 'geändert'), 'Webhook-Token der Ko-fi-Zustellungen (vergibt die Rolle „Supporter“)', 'security');
            $_SESSION['vip_list'] = 'settings';
            audit('VIP-Listen: Ko-fi-Einstellungen gespeichert', '', 'security');
            return 'Ko-fi-Einstellungen gespeichert.';
        case 'vip_gist_settings':
            set_setting('vip_gist_on', !empty($in['on']) ? '1' : '0');
            $gid = trim((string)($in['gist_id'] ?? ''));
            if ($gid !== setting('vip_gist_id', '')) {
                if ($gid !== '' && !preg_match('/^[0-9a-f]{20,40}$/i', $gid)) throw new InvalidArgumentException('Gist-ID: die lange Kennung aus der Gist-Adresse (0–9, a–f).');
                set_setting('vip_gist_id', $gid); set_setting('vip_gist_hash', ''); set_setting('vip_gist_files', '[]');
                if ($gid === '') set_setting('vip_gist_owner', '');
            }
            $own = trim((string)($in['gist_owner'] ?? ''));
            if ($own !== '' && preg_match('/^[A-Za-z0-9-]{1,39}$/', $own)) set_setting('vip_gist_owner', $own);
            if (!empty($in['token_clear'])) vip_secret_set('gist', '');
            elseif (trim((string)($in['token'] ?? '')) !== '') vip_secret_set('gist', (string)$in['token']);
            $u = rtrim(trim((string)($in['public_url'] ?? '')), '/');
            if ($u !== '' && !preg_match('#^https://[^\s/]+(/[^\s]*)?$#i', $u)) throw new InvalidArgumentException('Öffentliche Adresse: z. B. https://ghostnode-labs.dev');
            set_setting('vip_public_url', $u);
            $_SESSION['vip_list'] = 'settings';
            audit('VIP-Listen: Gist-Einstellungen gespeichert', '', 'security');
            return 'Gist-Einstellungen gespeichert.';
        case 'vip_style_save':
            $lid = (int)($in['list'] ?? 0);
            $_SESSION['vip_list'] = $lid;
            $want = vip_hex((string)($in['color'] ?? ''));
            $st = vip_style_save($lid, ['grp' => (string)($in['grp'] ?? ''), 'color' => (string)($in['color'] ?? ''), 'text' => (string)($in['text'] ?? ''), 'anim' => (string)($in['anim'] ?? 'none'), 'fix' => !empty($in['fix'])]);
            audit('VIP-Abzeichen gespeichert', vip_clean_grp((string)($in['grp'] ?? ''), '') . ' ' . $st['color'] . ' ' . $st['anim']);
            return 'Abzeichen gespeichert' . ($want !== '' && $want !== $st['color'] ? ' – Farbe für genug Kontrast auf ' . $st['color'] . ' angepasst.' : '.');
        case 'vip_style_delete':
            $lid = (int)($in['list'] ?? 0);
            $_SESSION['vip_list'] = $lid;
            vip_style_delete($lid, (string)($in['grp'] ?? ''));
            return 'Abzeichen entfernt (Standard der Tafel).';
        case 'vip_board_bg':
            $lid = (int)($in['list'] ?? 0);
            $_SESSION['vip_list'] = $lid;
            vip_list_bg_set($lid, (string)($in['bg'] ?? ''));
            $low = array_filter(vip_styles($lid), fn($x) => vip_contrast($x['color'], vip_board_bg(vip_list($lid))) < VIP_MIN_CONTRAST);
            return 'Tafel-Hintergrund gespeichert.' . ($low ? ' Zu wenig Kontrast jetzt bei: ' . implode(', ', array_keys($low)) . ' – bitte dort neu speichern.' : '');
        case 'vip_gist_sync':
            $_SESSION['vip_list'] = 'settings';
            try { return vip_gist_sync(true); }
            catch (RuntimeException $e) { throw new InvalidArgumentException($e->getMessage()); }
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

/** Darf das aktuelle Konto den Ko-fi-Token sehen/ändern? (Besitzerin/RootAdmin – inc/modules/kofirole.php) */
function vip_tok_can(): bool { require_once __DIR__ . '/../modules/kofirole.php'; return kr_can_assign(current_user()); }
/** kleines Formular mit Aktion (+ versteckte Felder) */
function vip_form(string $act, array $hidden = [], string $attrs = ''): string {
    $h = '<form method="POST"' . $attrs . '><input type="hidden" name="tab" value="vip"><input type="hidden" name="action" value="' . e($act) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return $h;
}
/** Adresse mit Kopier-Knopf */
function vip_copy_field(string $id, string $value, string $label, string $hint = ''): string {
    return '<div class="vip-link"><div class="vip-link-h"><b>' . $label . '</b>' . ($hint !== '' ? '<small>' . $hint . '</small>' : '') . '</div>'
        . '<div class="vip-link-row"><input type="text" readonly id="' . e($id) . '" value="' . e($value) . '">'
        . '<button type="button" class="btn btn-sm" data-copy="#' . e($id) . '">⧉ Kopieren</button></div></div>';
}
/** kleines Abzeichen */
function vip_chip(string $txt, string $cls = ''): string { return '<span class="vip-chip' . ($cls !== '' ? ' ' . $cls : '') . '">' . $txt . '</span>'; }


function admin_vip_view(): void {
    vip_schema();
    $lists = vip_lists();
    // gewählter Reiter: Listen-ID oder „settings“ (über ?list=…, sonst zuletzt benutzt)
    $want = isset($_GET['list']) ? (string)$_GET['list'] : (string)($_SESSION['vip_list'] ?? '');
    if (isset($_GET['list'])) $_SESSION['vip_list'] = $want === 'settings' ? 'settings' : (int)$want;
    $settings = $want === 'settings';
    $cur = null;
    if (!$settings) {
        foreach ($lists as $l) if ((int)$l['id'] === (int)$want) $cur = $l;
        if (!$cur && $lists) $cur = $lists[0];
    }
    $base = vip_base_url();
    $kc = vip_kofi_cfg();
    $gist_on = setting('vip_gist_on', '0') === '1';
    $gist_tok = vip_secret_source('gist');
    $kofi_tok = vip_secret_source('kofi');
    $pending = array_sum(array_map(fn($l) => (int)$l['pending'], $lists));
    $src = fn($s) => $s === 'env' ? vip_chip('Server-Secret', 'ok') : ($s === 'admin' ? vip_chip('verschlüsselt gespeichert', 'ok') : vip_chip('fehlt', 'bad'));

    echo '<div class="kpis vip-kpis"><div class="kpi"><span class="k">Listen</span><span class="v">' . count($lists) . '</span></div>'
        . '<div class="kpi"><span class="k">Aktive Einträge</span><span class="v">' . array_sum(array_map(fn($l) => (int)$l['n'], $lists)) . '</span></div>'
        . '<div class="kpi"><span class="k">Warten auf Prüfung</span><span class="v"' . ($pending ? ' style="color:var(--accent-gold)"' : '') . '>' . $pending . '</span></div>'
        . '<div class="kpi"><span class="k">Ko-fi · Gist</span><span class="v small">' . ($kc['list'] && $kofi_tok ? 'an' : 'aus') . ' · ' . ($gist_on ? ($gist_tok ? 'an' : 'ohne Token') : 'aus') . '</span></div></div>';

    // ---------- Reiter: je Liste einer, dann Einstellungen, dann „Neue Liste“ (Popup) ----------
    echo '<nav class="vip-tabs" aria-label="VIP-Listen">';
    foreach ($lists as $l) {
        $on = $cur && (int)$cur['id'] === (int)$l['id'];
        echo '<a class="vip-tab' . ($on ? ' active' : '') . '" href="admin.php?tab=vip&amp;list=' . (int)$l['id'] . '"' . ($on ? ' aria-current="page"' : '') . '>'
            . '<span class="vt-t">' . e($l['title']) . '</span>' . ($l['world'] !== '' ? '<span class="vt-w">' . e($l['world']) . '</span>' : '')
            . '<span class="vt-n" title="aktive Einträge">' . (int)$l['n'] . '</span>' . ((int)$l['pending'] ? '<span class="vt-p" title="warten auf Prüfung">' . (int)$l['pending'] . '</span>' : '')
            . ((int)$l['kofi'] ? '<span title="empfängt Ko-fi">' . gn_ui('herz') . '</span>' : '') . '</a>';
    }
    echo '<span class="vip-tabs-gap"></span>'
        . '<a class="vip-tab vip-tab-set' . ($settings ? ' active' : '') . '" href="admin.php?tab=vip&amp;list=settings"' . ($settings ? ' aria-current="page"' : '') . '>Einstellungen <small>Ko-fi · Gist</small></a>'
        . '<button type="button" class="vip-tab vip-tab-new" data-open="#vipNewModal">＋ Neue Liste</button></nav>';

    // ---------- Popup „Neue Liste“ ----------
    echo '<div class="modal-overlay" id="vipNewModal" role="dialog" aria-modal="true" aria-labelledby="vipNewTitle">'
        . vip_form('vip_list_save', [], ' class="modal-box vip-modal"') . '<button type="button" class="modal-close" data-close aria-label="Schließen">&times;</button>'
        . '<div class="panel-title"><span id="vipNewTitle">// ' . gn_img('gc-folge', 22) . ' Neue Liste</span></div>'
        . '<p class="muted small">Jede Liste bekommt eine eigene Adresse für die Welt. Einträge fügst du danach im Reiter der Liste hinzu.</p>'
        . '<label class="field">Name *</label><input type="text" name="title" maxlength="80" required placeholder="z. B. VIP oder Ko-fi-Unterstützer">'
        . '<div class="f2"><div><label class="field">Kurzadresse</label><input type="text" name="slug" maxlength="40" pattern="[a-z0-9-]*" placeholder="leer = aus dem Namen"></div>'
        . '<div><label class="field">Standardgruppe</label><input type="text" name="grp" value="VIP" maxlength="20"></div></div>'
        . '<label class="field">Welt (nur zur Übersicht)</label><input type="text" name="world" maxlength="80" placeholder="z. B. Sylvan Club">'
        . '<label class="check"><input type="checkbox" name="gist" value="1" checked> ins Gist spiegeln</label>'
        . '<label class="check"><input type="checkbox" name="kofi" value="1"> neue Ko-fi-Unterstützer landen in dieser Liste</label>'
        . '<div class="vip-actions"><button type="button" class="btn" data-close>Abbrechen</button><button class="btn btn-gold">＋ Liste anlegen</button></div></form></div>';

    if ($settings) { vip_settings_view($lists, $kc, $base, $gist_on, $gist_tok, $kofi_tok, $src); return; }

    if (!$cur) {
        echo '<div class="panel vip-empty"><div class="vip-empty-i">' . gn_ui('stern') . '</div><h3>Noch keine VIP-Liste</h3>'
            . '<p class="muted">Lege eine Liste an, trage Namen ein und kopiere die Adresse in die VIP-Tafel oder eine Keypad-Rolle in Unity.</p>'
            . '<button type="button" class="btn btn-gold" data-open="#vipNewModal">＋ Erste Liste anlegen</button></div>';
        return;
    }

    // ---------- Kopf der gewählten Liste ----------
    $id = (int)$cur['id'];
    $rows = vip_entries($id);
    $direct = $base . '/vip.php?l=' . rawurlencode($cur['slug']);
    $raw = (int)$cur['gist'] ? vip_gist_raw_url($cur['slug'] . '.txt') : '';
    $expired = count(array_filter($rows, fn($r) => (int)$r['expires'] > 0 && (int)$r['expires'] <= time()));
    echo '<div class="panel vip-hero"><div class="vip-hero-i">' . gn_ui('stern') . '</div><div class="vip-hero-b"><h2>' . e($cur['title']) . '</h2>'
        . '<div class="vip-chips">' . vip_chip('/' . e($cur['slug'])) . ($cur['world'] !== '' ? vip_chip(e($cur['world'])) : '') . vip_chip('Gruppe ' . e($cur['grp']))
        . ((int)$cur['kofi'] ? vip_chip('empfängt Ko-fi', 'pink') : '') . ((int)$cur['gist'] ? vip_chip('im Gist', 'ok') : vip_chip('nicht im Gist')) . '</div></div>'
        . '<div class="vip-stats"><div><b>' . (int)$cur['n'] . '</b><small>aktiv</small></div><div' . ((int)$cur['pending'] ? ' class="warn"' : '') . '><b>' . (int)$cur['pending'] . '</b><small>warten</small></div>'
        . '<div' . ($expired ? ' class="bad"' : '') . '><b>' . $expired . '</b><small>abgelaufen</small></div></div>'
        . (count($lists) > 1 ? '<div class="vip-move" title="Reiter verschieben">' . vip_form('vip_list_move', ['id' => $id, 'dir' => -1]) . '<button class="btn btn-sm" aria-label="Reiter nach links">◀</button></form>'
            . vip_form('vip_list_move', ['id' => $id, 'dir' => 1]) . '<button class="btn btn-sm" aria-label="Reiter nach rechts">▶</button></form></div>' : '') . '</div>';

    // ---------- Einträge (volle Breite) ----------
    $sort = isset(VIP_SORTS[$cur['sort'] ?? '']) ? (string)$cur['sort'] : 'group';
    $manual = $sort === 'manual';
    $sel = vip_form('vip_list_sort', ['id' => $id], ' class="vip-sort"') . '<label for="vipSort">↕ Sortierung</label><select id="vipSort" name="sort" onchange="this.form.submit()">';
    foreach (VIP_SORTS as $k => $lbl) $sel .= '<option value="' . e($k) . '"' . ($k === $sort ? ' selected' : '') . '>' . e($lbl) . '</option>';
    $sel .= '</select><noscript><button class="btn btn-sm">OK</button></noscript></form>';
    echo '<div class="panel vip-entries"><div class="panel-title"><span>// ' . gn_img('freunde', 22) . ' Einträge (' . count($rows) . ')</span>' . $sel
        . ($rows ? '<input type="search" class="vip-search" data-vip-filter="#vipTbl" placeholder="Suchen …" aria-label="Einträge durchsuchen">' : '') . '</div>'
        . '<p class="muted small">Anzeigename genau wie in VRChat (Groß/Klein und Leerzeichen am Rand sind egal). Ablauf leer = dauerhaft. Abgelaufene und ungeprüfte Einträge erscheinen nicht in der Welt. Notizen bleiben intern. '
        . 'Die Sortierung gilt auch für die Tafel in der Welt' . ($manual ? ' – Reihenfolge mit ▲ ▼ ändern (⤒ ⤓ = ganz nach oben/unten)' : '; ▲ ▼ schaltet auf „Eigene Reihenfolge“ um') . '.</p>'
        . '<div class="tbl-wrap"><table class="tbl vip-tbl" id="vipTbl"><thead><tr><th>Anzeigename</th><th>Gruppe</th><th>Notiz (intern)</th><th>läuft ab</th><th>Status</th><th></th></tr></thead><tbody>'
        . '<tr class="vip-addrow"><td><input form="vipnew" type="text" name="name" maxlength="64" placeholder="＋ VRChat-Anzeigename" required></td>'
        . '<td><input form="vipnew" type="text" name="grp" value="' . e($cur['grp']) . '" maxlength="20" class="vip-grp"></td>'
        . '<td><input form="vipnew" type="text" name="note" maxlength="200" placeholder="z. B. Event-Helferin"></td>'
        . '<td><input form="vipnew" type="date" name="expires"></td><td></td><td>' . vip_form('vip_entry_save', ['list' => $id], ' id="vipnew"') . '<button class="btn btn-sm btn-gold">＋ Hinzufügen</button></form></td></tr>';
    foreach ($rows as $r) {
        $fid = 'vipe' . (int)$r['id'];
        $exp = (int)$r['expires'] > 0 && (int)$r['expires'] <= time();
        $state = $r['status'] === 'pending' ? vip_chip('wartet', 'warn') : ($exp ? vip_chip('abgelaufen', 'bad') : vip_chip('● aktiv', 'ok'));
        echo '<tr data-q="' . e(mb_strtolower($r['name'] . ' ' . $r['grp'] . ' ' . $r['note'])) . '"><td><input form="' . $fid . '" type="text" name="name" value="' . e($r['name']) . '" maxlength="64" required></td>'
            . '<td><input form="' . $fid . '" type="text" name="grp" value="' . e($r['grp']) . '" maxlength="20" class="vip-grp"></td>'
            . '<td><input form="' . $fid . '" type="text" name="note" value="' . e($r['note']) . '" maxlength="200"></td>'
            . '<td><input form="' . $fid . '" type="date" name="expires" value="' . ((int)$r['expires'] ? e(date('Y-m-d', (int)$r['expires'])) : '') . '"></td>'
            . '<td>' . $state . ($r['source'] === 'kofi' ? ' ' . vip_chip('💖', 'pink') : '') . '</td><td class="vip-act">'
            . '<span class="vip-ord">' . ($manual ? vip_form('vip_entry_move', ['id' => (int)$r['id'], 'dir' => -2]) . '<button class="btn btn-sm" title="ganz nach oben">⤒</button></form>' : '')
            . vip_form('vip_entry_move', ['id' => (int)$r['id'], 'dir' => -1]) . '<button class="btn btn-sm" title="nach oben">▲</button></form>'
            . vip_form('vip_entry_move', ['id' => (int)$r['id'], 'dir' => 1]) . '<button class="btn btn-sm" title="nach unten">▼</button></form>'
            . ($manual ? vip_form('vip_entry_move', ['id' => (int)$r['id'], 'dir' => 2]) . '<button class="btn btn-sm" title="ganz nach unten">⤓</button></form>' : '') . '</span>'
            . vip_form('vip_entry_save', ['list' => $id, 'id' => (int)$r['id']], ' id="' . $fid . '"') . '<button class="btn btn-sm" title="Speichern">' . gn_ui('speichern') . '</button></form>'
            . ($r['status'] === 'pending' ? vip_form('vip_entry_approve', ['id' => (int)$r['id']]) . '<button class="btn btn-sm btn-gold">Freigeben</button></form>' : '')
            . vip_form('vip_entry_delete', ['id' => (int)$r['id']], ' onsubmit="return confirm(\'Eintrag entfernen?\')"') . '<button class="btn btn-sm" title="Entfernen">' . gn_ui('loeschen') . '</button></form></td></tr>';
    }
    echo '</tbody></table></div>' . (!$rows ? '<p class="muted small vip-none">Noch keine Einträge – oben den ersten Namen eintragen.</p>' : '') . '</div>';

    // ---------- 9.3: Abzeichen & Animationen (mit Vorschau der Tafel) ----------
    vip_styles_view($cur, $rows);

    // ---------- Links + Bearbeiten (Masonry) ----------
    echo '<div class="grid2"><div class="panel"><div class="panel-title"><span>// ' . gn_img('linksammlung', 22) . ' Links für Unity</span></div>'
        . '<p class="muted small">In der VIP-Tafel (NexusVipBoard) gehören die Adressen ins Feld „Urls“. Für eine Keypad-Rolle reicht die Namensliste.</p>';
    if ($raw !== '') echo vip_copy_field('vipr' . $id, $raw, 'URL 1 · Gist', 'vertrauenswürdig, klappt ohne „Untrusted URLs“');
    echo vip_copy_field('vipd' . $id, $direct, ($raw !== '' ? 'URL 2' : 'URL') . ' · direkt', 'nur mit „Allow Untrusted URLs“')
        . vip_copy_field('vipn' . $id, $raw !== '' ? vip_gist_raw_url($cur['slug'] . '.names.txt') : $direct . '&fmt=names', 'Nur Namen', 'z. B. „Url“ einer Keypad-Rolle')
        . '<textarea id="vipt' . $id . '" readonly hidden>' . e(vip_text($cur)) . '</textarea>'
        . '<div class="vip-actions"><button type="button" class="btn btn-sm" data-copy="#vipt' . $id . '">⧉ Text kopieren (für ein Gist von Hand)</button>'
        . '<a class="btn btn-sm" href="' . e($direct) . '" target="_blank" rel="noopener">↗ Vorschau</a></div></div>';

    echo vip_form('vip_list_save', ['id' => $id], ' class="panel"') . '<div class="panel-title"><span>// ' . gn_img('ghostpad', 22) . ' Liste bearbeiten</span></div>'
        . '<label class="field">Name</label><input type="text" name="title" value="' . e($cur['title']) . '" maxlength="80" required>'
        . '<div class="f2"><div><label class="field">Kurzadresse</label><input type="text" name="slug" value="' . e($cur['slug']) . '" maxlength="40" pattern="[a-z0-9-]+" required title="Ändert die Adresse in der Welt"></div>'
        . '<div><label class="field">Standardgruppe</label><input type="text" name="grp" value="' . e($cur['grp']) . '" maxlength="20"></div></div>'
        . '<label class="field">Welt</label><input type="text" name="world" value="' . e($cur['world']) . '" maxlength="80">'
        . '<label class="check"><input type="checkbox" name="gist" value="1"' . ((int)$cur['gist'] ? ' checked' : '') . '> ins Gist spiegeln</label>'
        . '<label class="check"><input type="checkbox" name="kofi" value="1"' . ((int)$cur['kofi'] ? ' checked' : '') . '> empfängt Ko-fi-Unterstützer</label>'
        . '<div class="vip-actions"><button class="btn btn-gold">Speichern</button></div></form>';

    echo vip_form('vip_list_delete', ['id' => $id], ' class="panel vip-danger"') . '<div class="panel-title"><span>// ' . gn_img('loeschen', 22) . ' Liste löschen</span></div>'
        . '<p class="muted small">Löscht die Liste mit allen Einträgen. Die Adresse in der Welt liefert danach „nicht gefunden“.</p>'
        . '<label class="field">Zur Bestätigung „' . e($cur['slug']) . '“ eintippen</label><input type="text" name="confirm" autocomplete="off">'
        . '<div class="vip-actions"><button class="btn btn-danger">Endgültig löschen</button></div></form></div>';
}

/** Reiter „Einstellungen“: Ko-fi-Webhook und Gist-Spiegel */
function vip_settings_view(array $lists, array $kc, string $base, bool $gist_on, string $gist_tok, string $kofi_tok, callable $src): void {
    $kofi_url = $base . '/kofi.php';
    echo '<div class="grid2">' . vip_form('vip_kofi_settings', [], ' class="panel" autocomplete="off"') . '<div class="panel-title"><span>// ' . gn_img('unterstuetzen', 22) . ' Ko-fi-Webhook</span>' . $src($kofi_tok) . '</div>'
        . vip_copy_field('vipkofi', $kofi_url, 'Webhook-Adresse', 'Ko-fi → Einstellungen → API/Webhooks → „Webhook URL“, danach „Send Test“')
        . '<p class="muted small">Verification Token am besten als Server-Secret <code>GN_KOFI_TOKEN</code> (<code>ghostnode secrets</code>); sonst hier eintragen – wird verschlüsselt gespeichert und nie angezeigt.</p>'
        . (vip_tok_can()
            ? '<label class="field">Verification Token (leer = behalten)</label><input type="password" name="token" autocomplete="new-password"' . ($kofi_tok === 'env' ? ' disabled placeholder="kommt vom Server"' : '') . '>'
              . ($kofi_tok === 'admin' ? '<label class="check"><input type="checkbox" name="token_clear" value="1"> gespeicherten Token löschen</label>' : '')
            : '<p class="muted small">Den Verification Token ändern nur die Besitzerin und RootAdmin (damit lässt sich die Rolle „Supporter“ vergeben).</p>')
        . '<div class="f2"><div><label class="field">Neue Unterstützer landen in</label><select name="list"><option value="0">– keine Liste (Ko-fi aus) –</option>';
    foreach ($lists as $l) echo '<option value="' . (int)$l['id'] . '"' . ($kc['list'] === (int)$l['id'] ? ' selected' : '') . '>' . e($l['title']) . ' (' . e($l['slug']) . ')</option>';
    echo '</select></div><div><label class="field">Gruppe für neue Einträge</label><input type="text" name="group" value="' . e($kc['grp']) . '" maxlength="20"></div>'
        . '<div><label class="field">Abo: jede Zahlung verlängert um … Tage</label><input type="number" name="sub_days" min="1" max="400" value="' . $kc['sub_days'] . '"></div>'
        . '<div><label class="field">Einmalig: sichtbar für … Tage (0 = dauerhaft)</label><input type="number" name="don_days" min="0" max="3650" value="' . $kc['don_days'] . '"></div></div>'
        . '<label class="field">Diese Arten übernehmen</label><div class="vip-checks">';
    foreach (VIP_KOFI_TYPES as $t) echo '<label class="check"><input type="checkbox" name="types[]" value="' . e($t) . '"' . (in_array($t, $kc['types'], true) ? ' checked' : '') . '> ' . e($t) . '</label>';
    $probs = vip_kofi_problems();
    echo '</div><label class="check"><input type="checkbox" name="review" value="1"' . ($kc['review'] ? ' checked' : '') . '> erst prüfen (neue Einträge warten auf „Freigeben“)</label>'
        . ($probs ? '<div class="vip-warnbox"><b>' . gn_ui('warnung') . ' Ko-fi kommt so noch nicht an:</b><ul><li>' . implode('</li><li>', array_map('e', $probs)) . '</li></ul></div>' : '')
        . '<p class="muted small">Name: steht in der Ko-fi-Nachricht z. B. <code>vrc: DeinName</code>, wird dieser genommen, sonst der Ko-fi-Name. Gespeichert werden nur Name, Art/Stufe und Datum – keine E-Mail, kein Betrag, keine Nachricht. '
        . 'Private Unterstützungen warten immer auf Prüfung. Doppelte Zustellungen werden erkannt.</p>'
        . '<div class="vip-actions"><button class="btn" form="vipKofiTest" title="schickt eine Test-Zustellung übers Internet an kofi.php">Verbindung testen</button><button class="btn btn-gold">Speichern</button></div></form>';

    $gid = setting('vip_gist_id', '');
    echo vip_form('vip_gist_settings', [], ' class="panel" autocomplete="off"') . '<div class="panel-title"><span>// ' . gn_img('linksammlung', 22) . ' Gist-Spiegel</span>' . $src($gist_tok) . '</div>'
        . '<p class="muted small">VRChat lädt Texte aus <code>gist.githubusercontent.com</code> ohne „Untrusted URLs“ – darum spiegelt die Webseite die Listen in ein geheimes Gist. '
        . 'Token: GitHub → Settings → Developer settings → Personal access token, nur Recht „Gists: Read and write“; am besten als Server-Secret <code>GN_GIST_TOKEN</code>.</p>'
        . '<label class="check"><input type="checkbox" name="on" value="1"' . ($gist_on ? ' checked' : '') . '> Gist-Spiegel an (bei Änderungen höchstens 1× pro Minute, sonst alle 15 min per Aufgabenplaner)</label>'
        . '<label class="field">Gist-Token (leer = behalten)</label><input type="password" name="token" autocomplete="new-password"' . ($gist_tok === 'env' ? ' disabled placeholder="kommt vom Server"' : '') . '>'
        . ($gist_tok === 'admin' ? '<label class="check"><input type="checkbox" name="token_clear" value="1"> gespeicherten Token löschen</label>' : '')
        . '<div class="f2"><div><label class="field">Vorhandenes Gist (ID)</label><input type="text" name="gist_id" value="' . e($gid) . '" maxlength="40" placeholder="leer = automatisch anlegen"></div>'
        . '<div><label class="field">GitHub-Benutzer des Gists</label><input type="text" name="gist_owner" value="' . e(setting('vip_gist_owner', '')) . '" maxlength="39" placeholder="wird erkannt"></div></div>'
        . '<label class="field">Öffentliche Adresse der Webseite (leer = automatisch)</label><input type="url" name="public_url" value="' . e(setting('vip_public_url', '')) . '" placeholder="https://ghostnode-labs.dev">'
        . '<div class="vip-sync"><span>Letzter Abgleich: <b>' . e(setting('vip_gist_result', '–') ?: '–') . '</b></span>' . (setting('vip_gist_dirty', '0') === '1' ? vip_chip('Änderungen warten', 'warn') : '') . '</div>'
        . ($gist_tok === '' ? '<p class="muted small">Ohne Token: Gist von Hand auf gist.github.com anlegen, je Liste den Text mit „⧉ Text kopieren“ (im Reiter der Liste) einfügen und die „Raw“-Adresse (ohne Commit-Kennung) in Unity eintragen.</p>' : '')
        . '<div class="vip-actions"><button class="btn btn-gold">Speichern</button>'
        . ($gist_on && $gist_tok !== '' ? '<button class="btn" form="vipSync">Jetzt abgleichen</button>' : '') . '</div></form>';

    vip_kr_view();

    // ---------- Wartet auf Prüfung + Zuordnungen ----------
    $pend = vip_kofi_pending();
    echo '<div class="panel' . ($pend ? ' vip-pending' : '') . '"><div class="panel-title"><span>// ' . gn_img('countdown', 22) . ' Wartet auf Prüfung (' . count($pend) . ')</span></div>';
    if (!$pend) echo '<p class="muted small">Nichts offen. Private Ko-fi-Unterstützungen (und alle neuen, wenn „erst prüfen“ an ist) erscheinen hier, bis du sie freigibst – vorher sind sie in der Welt unsichtbar.</p>';
    else {
        echo '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Name</th><th>Liste</th><th>Notiz</th><th></th></tr></thead><tbody>';
        foreach ($pend as $r) echo '<tr><td>' . e((string)$r['name']) . '</td><td>' . e((string)$r['list_title']) . '</td><td class="muted small">' . e((string)$r['note']) . '</td><td class="vip-act">'
            . vip_form('vip_entry_approve', ['id' => (int)$r['id']]) . '<button class="btn btn-sm btn-gold">Freigeben</button></form>'
            . vip_form('vip_entry_delete', ['id' => (int)$r['id']], ' onsubmit="return confirm(\'Eintrag entfernen?\')"') . '<button class="btn btn-sm" title="Entfernen">' . gn_ui('loeschen') . '</button></form></td></tr>';
        echo '</tbody></table></div>';
    }
    echo '</div>';
    $maps = vip_kofi_map_list();
    echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('linksammlung', 22) . ' Ko-fi-Zuordnungen (' . count($maps) . ')</span></div>'
        . '<p class="muted small">Ko-fi-Name → VRChat-Name. Entsteht, wenn du einen Ko-fi-Eintrag in der Liste umbenennst, von Hand einen Eintrag mit der Notiz „Ko-fi: Name“ anlegst oder im Protokoll „Name zuordnen“ drückst. '
        . 'Spätere Zahlungen derselben Person landen dann unter dem VRChat-Namen (ein „vrc: Name“ in der Nachricht hat Vorrang). Gemerkt wird nur ein Hash der E-Mail, nie die Adresse selbst.</p>';
    if ($maps) {
        echo '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Ko-fi-Name</th><th>VRChat-Name</th><th>erkannt an</th><th></th></tr></thead><tbody>';
        foreach ($maps as $m) echo '<tr><td>' . e((string)$m['kofi_name']) . '</td><td>' . e((string)$m['vrc_name']) . '</td><td class="muted small">' . (str_starts_with((string)$m['mkey'], 'e:') ? 'E-Mail (Hash)' : 'Ko-fi-Name') . '</td><td>'
            . vip_form('vip_kofi_map_delete', ['key' => (string)$m['mkey']], ' onsubmit="return confirm(\'Zuordnung löschen?\')"') . '<button class="btn btn-sm" title="Zuordnung löschen">Löschen</button></form></td></tr>';
        echo '</tbody></table></div>';
    } else echo '<p class="muted small">Noch keine Zuordnungen.</p>';
    echo '</div>';

    // ---------- Protokoll + Import ----------
    $log = vip_kofi_log_list();
    echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('changelog', 22) . ' Letzte Ko-fi-Zustellungen</span>'
        . ($log ? vip_form('vip_kofi_log_clear', [], ' style="margin-left:auto"') . '<button class="btn btn-sm">Leeren</button></form>' : '') . '</div>';
    if (!$log) echo '<p class="muted small">Noch keine Zustellung angekommen. Dann erreicht Ko-fi die Webhook-Adresse nicht: Adresse in Ko-fi prüfen (genau wie oben, mit https), '
        . 'dort „Send Test“ drücken und hier neu laden. „Verbindung testen“ prüft, ob die Adresse von außen erreichbar ist.</p>';
    else {
        echo '<div class="tbl-wrap"><table class="tbl vip-log"><thead><tr><th>Zeit</th><th>Ergebnis</th><th>Art</th><th>Name</th><th>Was tun?</th></tr></thead><tbody>';
        foreach ($log as $i => $x) {
            [$txt, $lvl, $hint] = vip_kofi_status($x);
            $assign = '';
            if ((string)($x['k'] ?? '') !== '' && ($x['s'] ?? '') !== 'msg') {
                $assign = vip_form('vip_kofi_assign', ['idx' => $i, 't' => (int)($x['t'] ?? 0)], ' class="vip-assign"')
                    . '<input type="text" name="vrc" maxlength="64" required placeholder="VRChat-Name" aria-label="VRChat-Name zuordnen" value="' . (($x['s'] ?? '') === 'map' ? e((string)($x['n'] ?? '')) : '') . '">'
                    . '<button class="btn btn-sm" title="merkt: dieser Ko-fi-Unterstützer = dieser VRChat-Name">Name zuordnen</button></form>';
            }
            echo '<tr><td>' . e(date('d.m. H:i:s', (int)($x['t'] ?? 0))) . '</td><td>' . vip_chip(e($txt), $lvl) . ' <span class="muted small">(' . (int)($x['c'] ?? 0) . ')</span></td>'
                . '<td>' . e((string)($x['y'] ?? '')) . '</td><td>' . e((string)($x['n'] ?? '')) . (($x['s'] ?? '') === 'map' ? ' ' . vip_chip('gemerkt', 'ok') : '') . '</td>'
                . '<td>' . ($hint !== '' ? '<span class="muted small">' . e($hint) . '</span>' : '') . $assign . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>' . vip_form('vip_kofi_import', [], ' class="panel" enctype="multipart/form-data"') . '<div class="panel-title"><span>// ' . gn_img('eingang', 22) . ' Frühere Unterstützer importieren</span></div>'
        . '<p class="muted small">Der Webhook meldet nur neue Zahlungen. Ältere holst du so: Ko-fi → Payments/Transactions → „Export CSV“ und hier hochladen. '
        . 'Erkannt werden die Spalten Name (From), Art (Type), Datum und Nachricht (<code>vrc: Name</code>). Ablauf wie oben eingestellt, ab dem Zahlungsdatum; Abgelaufenes wird übersprungen. Gespeichert werden nur Name, Art und Datum.</p>'
        . '<label class="field">Ko-fi-CSV</label><input type="file" name="csvfile" accept=".csv,text/csv">'
        . '<label class="field">… oder Inhalt einfügen</label><textarea name="csv" rows="4" placeholder="DateTime (UTC),From,Message,…"></textarea>'
        . '<label class="field">In diese Liste</label><select name="list">';
    foreach ($lists as $l) echo '<option value="' . (int)$l['id'] . '"' . ($kc['list'] === (int)$l['id'] ? ' selected' : '') . '>' . e($l['title']) . ' (' . e($l['slug']) . ')</option>';
    echo '</select><div class="vip-actions"><button class="btn btn-gold">Importieren</button></div></form></div>';
    if ($gist_on && $gist_tok !== '') echo vip_form('vip_gist_sync', [], ' id="vipSync" hidden') . '</form>';
    echo vip_form('vip_kofi_test', [], ' id="vipKofiTest" hidden') . '</form>';
}

/** 9.3: Abzeichen-Farben je Gruppe, Animation, Tafel-Hintergrund + Vorschau (respektiert „weniger Bewegung“) */
function vip_styles_view(array $cur, array $rows): void {
    $id = (int)$cur['id'];
    $bg = vip_board_bg($cur);
    $styles = vip_styles($id);
    $groups = vip_groups($id);
    $fg = vip_auto_text($bg);
    $ratio = fn($a, $b) => number_format(vip_contrast($a, $b), 1, ',', '') . ':1';
    echo '<div class="panel vip-styles"><div class="panel-title"><span>// ' . gn_img('creator', 22) . ' Abzeichen &amp; Animationen</span>'
        . vip_form('vip_board_bg', ['list' => $id], ' class="vip-bgform"') . '<label for="vipBg' . $id . '">Tafel-Hintergrund</label><input type="color" id="vipBg' . $id . '" name="bg" value="' . e($bg) . '" data-vip-bg>'
        . '<button class="btn btn-sm">Speichern</button></form></div>'
        . '<p class="muted small">Jede Gruppe bekommt eine Abzeichen-Farbe (mindestens 4,5:1 Kontrast zum Hintergrund der Tafel) und optional eine Animation. Die Schrift im Abzeichen wählt die Webseite automatisch (Schwarz oder Weiß), '
        . 'außer du gibst eine eigene mit genug Kontrast an. Die Tafel in Unity liest das aus Kommentarzeilen <code>#@style …</code> bzw. aus <code>&amp;fmt=json</code> – ältere Tafeln ignorieren sie.</p>'
        . '<div class="vip-styles-cols"><div class="tbl-wrap"><table class="tbl vip-stbl"><thead><tr><th>Gruppe</th><th>Farbe</th><th>Schrift</th><th>Animation</th><th>Kontrast</th><th></th></tr></thead><tbody>';
    foreach ($groups as $g) {
        $s = $styles[$g] ?? null;
        $fid = 'vips' . $id . '_' . preg_replace('/[^A-Za-z0-9_-]/', '', $g);
        $c = $s['color'] ?? vip_fix_contrast('#38d5e6', $bg);
        echo '<tr data-vip-style="' . e($g) . '"><th scope="row">' . e($g) . ($s ? '' : ' <small class="muted">(Standard)</small>') . '</th>'
            . '<td><input form="' . $fid . '" type="color" name="color" value="' . e($c) . '" aria-label="Abzeichen-Farbe ' . e($g) . '"></td>'
            . '<td><input form="' . $fid . '" type="text" name="text" value="' . e($s && $s['text'] !== vip_auto_text($s['color']) ? $s['text'] : '') . '" placeholder="auto" maxlength="7" size="9" aria-label="Schriftfarbe im Abzeichen ' . e($g) . ' (leer = automatisch)"></td>'
            . '<td><select form="' . $fid . '" name="anim" aria-label="Animation ' . e($g) . '">';
        foreach (VIP_ANIMS as $k => $lbl) echo '<option value="' . e($k) . '"' . (($s['anim'] ?? 'none') === $k ? ' selected' : '') . '>' . e($lbl) . '</option>';
        $ok = vip_contrast($c, $bg) >= VIP_MIN_CONTRAST;
        echo '</select></td><td><span class="vip-chip ' . ($ok ? 'ok' : 'bad') . '" data-vip-ratio>' . ($ok ? '✔ ' : '✖ ') . $ratio($c, $bg) . '</span></td><td class="vip-act">'
            . vip_form('vip_style_save', ['list' => $id, 'grp' => $g], ' id="' . $fid . '"') . '<label class="check vip-fix"><input type="checkbox" name="fix" value="1" checked> anpassen</label><button class="btn btn-sm btn-gold">Speichern</button></form>'
            . ($s ? vip_form('vip_style_delete', ['list' => $id, 'grp' => $g]) . '<button class="btn btn-sm" title="Abzeichen entfernen" aria-label="Abzeichen ' . e($g) . ' entfernen">' . gn_ui('loeschen') . '</button></form>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div>';
    // Vorschau: so ungefähr sieht die Tafel aus
    $sample = [];
    foreach ($rows as $r) if ($r['status'] === 'ok' && count($sample[$r['grp']] ?? []) < 3) $sample[$r['grp']][] = $r['name'];
    echo '<figure class="vip-board" data-vip-board style="--vb-bg:' . e($bg) . ';--vb-fg:' . e($fg) . '" aria-label="Vorschau der VIP-Tafel"><figcaption>Vorschau · ' . e($cur['title']) . '</figcaption><ul>';
    foreach ($groups as $g) {
        $s = $styles[$g] ?? ['color' => vip_fix_contrast('#38d5e6', $bg), 'text' => '', 'anim' => 'none'];
        $tx = $s['text'] !== '' ? $s['text'] : vip_auto_text($s['color']);
        foreach ($sample[$g] ?? ['Beispielname'] as $nm)
            echo '<li data-vip-prev="' . e($g) . '"><span class="vip-badge vb-' . e($s['anim']) . '" style="--vb-c:' . e($s['color']) . ';--vb-t:' . e($tx) . '">' . e($g) . '</span><span class="vb-name">' . e($nm) . '</span></li>';
    }
    echo '</ul><p class="vb-note">Animationen ruhen, wenn dein System „Bewegung reduzieren“ eingestellt hat.</p></figure></div></div>';
}

/** 💖 Ko-fi → Dank-Abzeichen „Supporter“ (ohne Vorteile): Einstellungen, „wartet auf Verknüpfung“, Mitglieder, Shop-Bestellungen (ohne E-Mail, ohne Adressen) */
function vip_kr_view(?array $me = null): void {
    require_once __DIR__ . '/../modules/kofirole.php';
    $me = $me ?? current_user() ?? [];
    $can = kr_can_assign($me);
    $role = kr_role(); $rwhy = kr_role_why($role);
    $open = kr_pending_list('offen');
    $link = array_values(array_filter($open, fn($p) => in_array($p['reason'], ['link', 'pruefen'], true)));
    $pan = array_values(array_filter($open, fn($p) => $p['reason'] === 'panik'));
    $d = fn(int $t) => $t > 0 ? date('d.m.Y', $t) : '–';
    echo '<div class="panel' . ($link ? ' vip-pending' : '') . '"><div class="panel-title"><span>// ' . gn_img('unterstuetzen', 22) . ' Dank-Abzeichen „Supporter“ über Ko-fi (freiwilliger Beitrag, ohne Gegenleistung)</span>'
        . (kr_on() ? vip_chip('an', 'ok') : vip_chip('aus')) . '</div>'
        . '<p class="muted small">Spende ab ' . e(kr_eur(kr_min_cents())) . ' = 1 Monat Dank-Rolle „' . e((string)($role['name'] ?? 'Supporter')) . '“, ohne Gegenleistung (freiwilliger Beitrag zu den Serverkosten – keine Rechte, kein Gameserver, kein Speicher). '
        . 'Ko-fi-Art „Donation“ (alte „Subscription“-Zahlungen zählen wie eine Spende, die Stufe ist egal). Die Rolle läuft ' . kr_days() . ' Tage nach der letzten Spende ab; mehrere Spenden addieren sich nicht. '
        . 'Nur Euro wird automatisch gewertet – andere Währungen werden nie umgerechnet und landen als „Betrag unklar“ unten zur Prüfung. Unter dem Mindestbetrag: keine Rolle, nur ein Dank im Protokoll. Zugeordnet wird nur sicher: Verknüpfungs-Code aus „Mein Bereich → Ko-fi“ in der Ko-fi-Nachricht, '
        . 'eine früher verknüpfte Ko-fi-E-Mail (nur als Prüfsumme gespeichert) oder von Hand hier – nie über Namen oder Konto-/Newsletter-E-Mails. Fehlt der Zeitstempel oder ist er älter als 40 Tage, wartet die Zahlung auf Prüfung. '
        . 'Besitzerin und Admins bekommen nur einen Vermerk; während des Not-Aus wird vorgemerkt. Entzogen wird nur die Rolle, die Ko-fi selbst vergeben hat.</p>'
        . ($rwhy !== '' ? '<div class="vip-warnbox"><b>' . gn_ui('warnung') . ' Es wird keine Rolle vergeben:</b> ' . e($rwhy) . '</div>' : '')
        . ($role && $rwhy === '' ? '<p>' . vip_chip('Nur Dank-Abzeichen', 'ok') . ' <span class="muted small">Freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung: die Rolle gibt keine Rechte und keinen Gameserver/Speicher. Beides gibt es nur auf Antrag (Admin → Anträge).</span></p>' : '')
        . ($pan ? '<p>' . vip_chip(count($pan) . ' wegen Not-Aus vorgemerkt', 'warn') . ' <span class="muted small">werden beim nächsten Abgleich nach dem Not-Aus angewendet.</span></p>' : '');
    if ($can) echo vip_form('vip_kr_settings', [], ' class="f2" autocomplete="off"')
        . '<div><label class="check"><input type="checkbox" name="on" value="1"' . (kr_on() ? ' checked' : '') . '> Rolle automatisch vergeben</label></div>'
        . '<div><label class="field" for="krmin">Mindestbetrag (€) für 1 Monat Dank-Rolle</label><input type="text" id="krmin" name="min" maxlength="10" inputmode="decimal" pattern="[0-9]{1,4}([.,][0-9]{1,2})?" value="' . e(number_format(kr_min_cents() / 100, 2, ',', '')) . '"></div>'
        . '<div class="vip-actions"><button class="btn btn-sm btn-gold">Speichern</button></div></form>'
        . vip_form('vip_kr_run') . '<button class="btn btn-sm" title="Abgelaufene entziehen, Vorgemerkte anwenden (sonst täglich)">Jetzt abgleichen</button></form>';
    else echo '<p class="muted small">Zuordnen und Einstellungen: nur die Besitzerin und RootAdmin (Rechte-Vergabe).</p>';
    echo '<h4>Wartet auf Verknüpfung oder Prüfung (' . count($link) . ')</h4>';
    if (!$can) {   // Ko-fi-Namen, Konten und Shop nur für Besitzerin/RootAdmin
        echo '<p class="muted small">' . ($link ? count($link) . ' offen – ' : '') . 'Einzelheiten sehen nur die Besitzerin und RootAdmin.</p></div>';
        return;
    }
    if (!$link) echo '<p class="muted small">Nichts offen.</p>';
    else {
        echo '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Zahlung</th><th>Ko-fi-Name</th><th>Art</th><th>Hinweis</th><th>Konto zuordnen</th></tr></thead><tbody>';
        foreach ($link as $p) {
            echo '<tr><td>' . e($d((int)$p['paid'])) . '</td><td data-no-i18n>' . e((string)$p['kofi_name']) . '</td><td>' . e((string)$p['tier']) . '</td><td class="muted small">'
                . e((string)$p['hint'] !== '' ? (string)$p['hint'] : 'keine sichere Zuordnung') . ((string)$p['mkey'] !== '' ? ' · E-Mail wird nach dem Zuordnen gemerkt (Prüfsumme)' : '') . '</td><td class="vip-act">';
            if ($can) echo vip_form('vip_kr_assign', ['id' => (int)$p['id']], ' class="vip-assign"')
                . '<input type="text" name="user" maxlength="64" required placeholder="@benutzername oder #ID" aria-label="Konto für Ko-fi-Eintrag ' . (int)$p['id'] . '"' . ((int)$p['user_id'] > 0 ? ' value="#' . (int)$p['user_id'] . '"' : '') . '>'
                . '<button class="btn btn-sm btn-gold">' . ($p['reason'] === 'pruefen' ? 'Freigeben' : 'Zuordnen') . '</button></form>'
                . vip_form('vip_kr_dismiss', ['id' => (int)$p['id']], ' data-confirm="Eintrag verwerfen?"') . '<button class="btn btn-sm" title="Verwerfen">' . gn_ui('loeschen') . '</button></form>';
            else echo '<span class="muted small">nur Besitzerin/RootAdmin</span>';
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    $mem = kr_members();
    echo '<h4>Ko-fi-Supporter (' . count(array_filter($mem, fn($m) => $m['state'] === 'aktiv')) . ' aktiv)</h4>';
    if (!$mem) echo '<p class="muted small">Noch niemand.</p>';
    else {
        $stl = ['aktiv' => ['aktiv', 'ok'], 'vermerk' => ['nur Vermerk', 'warn'], 'abgelaufen' => ['abgelaufen', '']];
        echo '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Konto</th><th>Stand</th><th>bis</th><th>Herkunft</th><th>verknüpft über</th></tr></thead><tbody>';
        foreach (array_slice($mem, 0, 100) as $m) echo '<tr><td>' . ($m['username'] !== null ? '@' . e((string)$m['username']) : '#' . (int)$m['user_id']) . '</td><td>'
            . vip_chip(e($stl[$m['state']][0] ?? $m['state']), $stl[$m['state']][1] ?? '') . ((string)$m['note'] !== '' ? ' <span class="muted small">' . e((string)$m['note']) . '</span>' : '') . '</td><td>' . e($d((int)$m['expires'])) . '</td>'
            . '<td class="muted small">' . ($m['origin'] === 'hand' ? 'Rolle war schon da – bleibt' : 'von Ko-fi vergeben') . '</td><td class="muted small">' . e((string)$m['via']) . '</td></tr>';
        echo '</tbody></table></div>';
    }
    echo '</div>';
    $shop = kr_shop_list(50);
    echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('korb', 22) . ' Ko-fi-Shop (' . count($shop) . ')</span></div>'
        . '<p class="muted small">Shop-Bestellungen zählen nicht als Unterstützung in der VIP-Liste. Gespeichert: Zeit, Ko-fi-Name, Artikel und Betrag – keine Adresse, keine E-Mail; nach ' . KR_KEEP_SHOP_DAYS . ' Tagen gelöscht.</p>';
    if ($shop) {
        echo '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Zeit</th><th>Ko-fi-Name</th><th>Artikel</th><th>Betrag</th></tr></thead><tbody>';
        foreach ($shop as $o) echo '<tr><td>' . e(date('d.m.Y H:i', (int)$o['ts'])) . '</td><td data-no-i18n>' . e((string)$o['kofi_name']) . '</td><td data-no-i18n>' . e((string)$o['items']) . '</td><td>'
            . e(trim((string)$o['amount'] . ' ' . (string)$o['currency'])) . '</td></tr>';
        echo '</tbody></table></div>';
    } else echo '<p class="muted small">Noch keine Bestellung.</p>';
    echo '</div>';
}
