<?php
/**
 * Admin-Zentrale – Bereich „🎙 Sprachräume“ (Voice 2.0, Recht voice.admin; Administratoren haben es immer).
 * Alles einstellbar: Kanäle (anlegen, umbenennen, sortieren, archivieren, löschen), wer was sieht/spricht/moderiert, 18+,
 * Schalter „automatisch je Club / VRChat-Gruppe / Rolle“, Panik-Standard, Server-Einstellungen, Admin-Sichten, Tokens, Protokoll.
 * Gäste ohne GhostID sind immer aus. Geheimnisse erscheinen hier nie (nur „vorhanden / fehlt“). Logik: inc/modules/voice.php.
 */
require_once __DIR__ . '/../modules/voice.php';

const VO_ADMIN_TABS = ['voice' => ['🎙', 'Sprachräume', 'voice.admin']];
const VO_ADMIN_ACTIONS = ['vo_settings_save', 'vo_channel_save', 'vo_channel_delete', 'vo_auto_run', 'vo_tokens_cleanup', 'vo_tokens_revoke', 'vo_web_save'];

function admin_voice_post(string $act, array $in): string {
    vo_schema();
    switch ($act) {
        case 'vo_settings_save': {
            $host = strtolower(trim((string)($in['host'] ?? '')));
            if ($host !== '' && !preg_match('/^[a-z0-9.\-]{1,253}$/', $host)) throw new InvalidArgumentException('Server-Adresse: nur der Hostname, z. B. voice.example.org');
            $port = (int)($in['port'] ?? 64738);
            if ($port < 1 || $port > 65535) throw new InvalidArgumentException('Port: 1–65535.');
            $ips = implode(',', array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($in['sync_ips'] ?? '')) ?: []), fn($x) => $x === '*' || filter_var($x, FILTER_VALIDATE_IP))));
            vo_set([
                'enabled' => !empty($in['enabled']) ? '1' : '0', 'host' => $host, 'port' => (string)$port,
                'panic_default' => ($in['panic_default'] ?? '') === 'disconnect' ? 'disconnect' : 'mute',
                'auto_club' => !empty($in['auto_club']) ? '1' : '0', 'auto_vrcgroup' => !empty($in['auto_vrcgroup']) ? '1' : '0', 'auto_role' => !empty($in['auto_role']) ? '1' : '0',
                'vrcgroup_min' => (string)max(1, min(1000, (int)($in['vrcgroup_min'] ?? 2))),
                'welcome' => mb_substr(trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', '', (string)($in['welcome'] ?? '')) ?? ''), 0, 1000),
                'bandwidth' => (string)max(8000, min(320000, (int)($in['bandwidth'] ?? 72000))), 'max_users' => (string)max(1, min(5000, (int)($in['max_users'] ?? 100))),
                'token_rate' => (string)max(1, min(120, (int)($in['token_rate'] ?? 10))), 'sync_ips' => $ips,
                'foreign_clients' => in_array($in['foreign_clients'] ?? '', ['none', 'members'], true) ? $in['foreign_clients'] : 'admin',
            ]);
            vo_auto_sync();
            vo_audit((int)(current_user()['id'] ?? 0), 'settings', 'Einstellungen gespeichert');
            audit('Sprachräume: Einstellungen gespeichert', '', 'security');
            return 'Einstellungen gespeichert.';
        }
        case 'vo_channel_save': {
            $id = vo_channel_save($in);
            vo_audit((int)(current_user()['id'] ?? 0), 'channel', 'Kanal #' . $id . ' gespeichert');
            audit('Sprachräume: Kanal gespeichert', '#' . $id . ' ' . vo_name_clean((string)($in['name'] ?? ''), 60));
            return 'Kanal gespeichert.';
        }
        case 'vo_channel_delete': {
            $c = vo_channel((int)($in['id'] ?? 0));
            if (!$c) throw new InvalidArgumentException('Kanal nicht gefunden.');
            if (trim((string)($in['confirm'] ?? '')) !== $c['name']) throw new InvalidArgumentException('Zum Löschen bitte den Namen „' . $c['name'] . '“ eintippen.');
            vo_channel_delete($c['id']);
            vo_audit((int)(current_user()['id'] ?? 0), 'channel_delete', 'Kanal #' . $c['id'] . ' gelöscht');
            audit('Sprachräume: Kanal gelöscht', '#' . $c['id'] . ' ' . $c['name'], 'warn');
            return 'Kanal gelöscht.';
        }
        case 'vo_auto_run': {
            $n = vo_auto_sync();
            return 'Automatische Kanäle abgeglichen: ' . $n['neu'] . ' neu, ' . $n['geändert'] . ' geändert, ' . $n['archiviert'] . ' archiviert.';
        }
        case 'vo_tokens_cleanup': {
            $n = vo_tokens_cleanup(0);
            return $n . ' abgelaufene Tokens gelöscht.';
        }
        case 'vo_web_save': {   // GhostVoice Web: Schalter + Standardkanal (inc/modules/voiceweb.php); nie ein 18+-Kanal
            $want = max(0, (int)($in['voiceweb_channel'] ?? 0));
            if ($want > 0) {
                $all = vo_channels_all(false);
                $c = $all[$want] ?? null;
                if (!$c) throw new InvalidArgumentException('Kanal nicht gefunden (oder archiviert).');
                if (vo_is_adult($c, $all)) throw new InvalidArgumentException('18+-Kanäle sind im Browser nie erlaubt.');
            }
            $on = !empty($in['voiceweb_enabled']) ? '1' : '0';
            set_setting('voiceweb_enabled', $on);
            set_setting('voiceweb_channel', (string)$want);
            vo_audit((int)(current_user()['id'] ?? 0), 'web_settings', 'Sprachraum im Browser: ' . ($on === '1' ? 'an' : 'aus') . ', Standardkanal #' . $want);
            audit('Sprachräume: Sprachraum im Browser gespeichert', ($on === '1' ? 'an' : 'aus') . ', Kanal #' . $want, 'security');
            return 'Einstellung für den Sprachraum im Browser gespeichert.';
        }
        case 'vo_tokens_revoke': {
            $n = vo_tokens_revoke_open();
            vo_audit((int)(current_user()['id'] ?? 0), 'revoke', $n . ' offene Tokens widerrufen');
            audit('Sprachräume: offene Tokens widerrufen', (string)$n, 'security');
            return $n . ' offene Tokens widerrufen.';
        }
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function vo_form(string $act, array $hidden = [], string $attrs = ''): string {
    $h = '<form method="POST"' . $attrs . '><input type="hidden" name="tab" value="voice"><input type="hidden" name="action" value="' . e($act) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return $h;
}
function vo_chip(string $txt, string $cls = ''): string { return '<span class="vo-chip' . ($cls !== '' ? ' ' . $cls : '') . '">' . $txt . '</span>'; }
function vo_check(string $name, bool $on, string $label, string $hint = '', bool $disabled = false): string {
    $id = 'vo-' . $name;
    return '<label class="vo-check" for="' . e($id) . '"><input type="checkbox" id="' . e($id) . '" name="' . e($name) . '" value="1"' . ($on ? ' checked' : '') . ($disabled ? ' disabled aria-disabled="true"' : '') . '>'
        . '<span><b>' . e($label) . '</b>' . ($hint !== '' ? '<small>' . e($hint) . '</small>' : '') . '</span></label>';
}

/** Formular für einen Kanal (neu oder bearbeiten) */
function vo_channel_form(?array $c, array $all): string {
    $id = $c ? (int)$c['id'] : 0;
    $p = 'vo-c' . $id . '-';
    $h = vo_form('vo_channel_save', ['id' => $id], ' class="vo-cform"');
    $h .= '<div class="vo-row"><label for="' . $p . 'name">Name</label><input id="' . $p . 'name" type="text" name="name" maxlength="60" required value="' . e($c['name'] ?? '') . '"></div>';
    if (!$c) {
        $h .= '<div class="vo-row"><label for="' . $p . 'kind">Art</label><select id="' . $p . 'kind" name="kind">';
        foreach (['manual', 'public', 'adult'] as $k) $h .= '<option value="' . $k . '">' . e(VO_KINDS[$k]) . '</option>';
        $h .= '</select></div>';
    }
    $h .= '<div class="vo-row"><label for="' . $p . 'parent">Liegt in</label><select id="' . $p . 'parent" name="parent"><option value="0">(oberste Ebene)</option>';
    foreach ($all as $o) if ($o['id'] !== $id) $h .= '<option value="' . $o['id'] . '"' . ((int)($c['parent'] ?? 0) === $o['id'] ? ' selected' : '') . '>' . e($o['name']) . '</option>';
    $h .= '</select></div>';
    foreach (['see' => ['Sehen & betreten', 'leer = alle Konten (gn_user)'], 'speak' => ['Sprechen', 'leer = wie „Sehen“'], 'moderate' => ['Moderieren', 'zusätzlich immer gn_admin, gn_mod']] as $k => [$l, $hint]) {
        $h .= '<div class="vo-row"><label for="' . $p . $k . '">' . e($l) . ' <small>' . e($hint) . '</small></label><input id="' . $p . $k . '" type="text" name="' . $k . '" list="vo-groups" autocomplete="off" spellcheck="false" placeholder="gn_user, gn_role_3 …" value="' . e(implode(', ', $c[$k] ?? [])) . '"></div>';
    }
    $h .= '<div class="vo-row vo-row2"><div><label for="' . $p . 'position">Reihenfolge</label><input id="' . $p . 'position" type="number" name="position" min="-1000" max="1000" value="' . (int)($c['position'] ?? 0) . '"></div>'
        . '<div><label for="' . $p . 'descr">Beschreibung</label><input id="' . $p . 'descr" type="text" name="descr" maxlength="200" value="' . e($c['descr'] ?? '') . '"></div></div>';
    $h .= '<div class="vo-checks">' . vo_check('adult', !empty($c['adult']) || ($c['kind'] ?? '') === 'adult', '18+', 'nur Verified 18+ mit NSFW-Freigabe (gilt auch für Admins), am Server neutral benannt', ($c['kind'] ?? '') === 'adult')
        . ($c ? vo_check('archived', !empty($c['archived']), 'Archiviert', 'unsichtbar, nur gn_admin kommt hinein') : '') . '</div>';
    $h .= '<button class="btn btn-sm btn-gold">' . ($c ? 'Speichern' : '＋ Kanal anlegen') . '</button></form>';
    return $h;
}

function admin_voice_view(): void {
    vo_schema();
    try { vo_auto_maybe(); } catch (Throwable $e) { /* Anzeige trotzdem */ }
    $s = vo_settings();
    $all = vo_channels_all();
    $stats = vo_token_stats();
    $labels = vo_group_labels();
    $me = current_user();
    $src = fn($w) => ($x = vo_secret_source($w)) === 'env' ? vo_chip('Server-Secret (Umgebung)', 'ok') : ($x === 'file' ? vo_chip('Schlüsseldatei', 'ok') : vo_chip('fehlt', 'bad'));
    $ready = vo_secret('auth') !== '' && vo_host() !== '' && vo_on('enabled');
    echo '<style>.vo-grid p{line-height:1.55}.vo-grid .kv b{overflow-wrap:anywhere;text-align:right}'
        . '.vo-chip{display:inline-block;padding:2px 8px;font-size:.75rem;border:1px solid rgba(56,213,230,.35);border-radius:999px;margin:0 4px 2px 0;color:var(--text,#dce6f2)}'
        . '.vo-chip.ok{border-color:#4ade8088;color:#4ade80}.vo-chip.bad{border-color:#ff5d7388;color:#ff8a9a}.vo-chip.adult{border-color:#ff5d7388;color:#ff8a9a}'
        . '.vo-check{display:flex;gap:10px;align-items:flex-start;margin:8px 0;min-height:28px;cursor:pointer}.vo-check input{width:20px;height:20px;margin-top:2px;flex:none}'
        . '.vo-check small{display:block;color:#8696ab;font-size:.75rem;line-height:1.4}.vo-row{margin:8px 0}.vo-row label{display:block;font-size:.8rem;margin-bottom:3px}'
        . '.vo-row label small{color:#8696ab;font-size:.75rem}.vo-row input,.vo-row select,.vo-row textarea{width:100%;box-sizing:border-box;min-height:32px}'
        . '.vo-row2{display:grid;grid-template-columns:120px minmax(0,1fr);gap:10px}.vo-tbl{width:100%;border-collapse:collapse;font-size:.85rem}'
        . '.vo-tbl th,.vo-tbl td{border-bottom:1px solid rgba(56,213,230,.15);padding:6px 6px;text-align:left;vertical-align:top}.vo-tbl th{color:#8696ab;font-size:.75rem;font-weight:600}'
        . '.vo-tbl details summary{cursor:pointer;min-height:28px;display:flex;align-items:center}.vo-tbl .mono{font-family:var(--font-mono,monospace);font-size:.78rem;overflow-wrap:anywhere}'
        . '.vo-scroll{overflow-x:auto}.vo-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px}.vo-actions form{margin:0}.vo-del{display:flex;gap:6px;flex-wrap:wrap;margin-top:8px}'
        . '.vo-arch td{opacity:.75}@media(max-width:700px){.vo-row2{grid-template-columns:1fr}}</style>';
    echo '<datalist id="vo-groups">';
    foreach ($labels as $g => $l) echo '<option value="' . e($g) . '">' . e($l) . '</option>';
    echo '</datalist>';
    echo '<div class="grid2 vo-grid">';

    // ---- Status
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('ghostvoice', 22) . ' Status</span></div>'
        . '<div class="kv"><span class="muted">Sprachräume</span><b>' . ($ready ? vo_chip('bereit', 'ok') : vo_chip(vo_on('enabled') ? 'nicht eingerichtet' : 'aus', 'bad')) . '</b></div>'
        . '<div class="kv"><span class="muted">Server</span><b class="mono">' . e(vo_host() !== '' ? vo_host() . ':' . vo_port() : '–') . '</b></div>'
        . '<div class="kv"><span class="muted">Token-Schlüssel</span><b>' . $src('auth') . '</b></div>'
        . '<div class="kv"><span class="muted">Abgleich-Schlüssel</span><b>' . $src('sync') . '</b></div>'
        . '<div class="kv"><span class="muted">Letzter Abgleich</span><b>' . ((int)$s['last_sync'] ? e(date('d.m.Y H:i', (int)$s['last_sync'])) : 'noch nie') . '</b></div>'
        . '<div class="kv"><span class="muted">Gäste ohne Konto</span><b>' . vo_chip('immer aus', 'ok') . '</b></div>'
        . '<p class="muted small">Schlüssel nur als Umgebungsvariablen <code>GN_VOICE_AUTH_SECRET</code> / <code>GN_VOICE_SYNC_SECRET</code> (je mindestens 32 Zeichen, verschieden) oder in <code>data/keys/voice.json</code> – nie in Git oder in der Datenbank.'
        . ' <code>GN_VOICE_HOST</code> hat Vorrang vor der Adresse unten. Verbindung verschlüsselt, <b>nicht Ende-zu-Ende</b>.</p></div>';

    // ---- Einstellungen
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('einstellungen', 22) . ' Einstellungen</span></div>' . vo_form('vo_settings_save')
        . vo_check('enabled', vo_on('enabled'), 'Sprachräume eingeschaltet', 'aus = keine neuen Sprach-Tokens')
        . '<div class="vo-row vo-row2"><div><label for="vo-port">Port</label><input id="vo-port" type="number" name="port" min="1" max="65535" value="' . vo_port() . '"></div>'
        . '<div><label for="vo-host">Server-Adresse (Host)</label><input id="vo-host" type="text" name="host" maxlength="253" placeholder="voice.example.org" value="' . e($s['host']) . '"' . (getenv('GN_VOICE_HOST') ? ' disabled title="aus GN_VOICE_HOST"' : '') . '></div></div>'
        . '<div class="vo-row"><label for="vo-panic">Panik-Standard für neue Nutzer <small>Panik tut nie weniger als „stumm“</small></label><select id="vo-panic" name="panic_default">';
    foreach (VO_PANIC as $k => $l) echo '<option value="' . $k . '"' . (vo_panic_default() === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    echo '</select></div>'
        . '<b class="small">Automatische Kanäle</b>'
        . vo_check('auto_club', vo_on('auto_club'), 'je Club ein Kanal', 'nur Club-Mitglieder sehen ihn; 18+-Clubs → 18+-Kanal')
        . vo_check('auto_vrcgroup', vo_on('auto_vrcgroup'), 'je VRChat-Gruppe ein Kanal', 'aus dem Zwischenspeicher der Mitgliedschaften (Aufgabe „Sprachräume“)')
        . '<div class="vo-row"><label for="vo-vgmin">VRChat-Gruppe braucht mindestens … GhostIDs</label><input id="vo-vgmin" type="number" name="vrcgroup_min" min="1" max="1000" value="' . (int)$s['vrcgroup_min'] . '"></div>'
        . vo_check('auto_role', vo_on('auto_role'), 'je Webseiten-Rolle ein Kanal', 'nur Mitglieder der Rolle sehen ihn (ohne Administrator-Rolle)')
        . '<p class="muted small">Ausschalten oder ein verschwundener Club/Gruppe/Rolle archiviert den Kanal – gelöscht wird nur von Hand.</p>'
        . '<b class="small">Server</b>'
        . '<div class="vo-row"><label for="vo-welcome">Willkommenstext</label><textarea id="vo-welcome" name="welcome" rows="2" maxlength="1000">' . e($s['welcome']) . '</textarea></div>'
        . '<div class="vo-row vo-row2"><div><label for="vo-max">Max. Nutzer</label><input id="vo-max" type="number" name="max_users" min="1" max="5000" value="' . (int)$s['max_users'] . '"></div>'
        . '<div><label for="vo-bw">Bandbreite je Person (Bit/s)</label><input id="vo-bw" type="number" name="bandwidth" min="8000" max="320000" step="1000" value="' . (int)$s['bandwidth'] . '"></div></div>'
        . '<div class="vo-row"><label for="vo-foreign">Andere Mumble-Programme <small>„alle Mitglieder“ erst einschalten, wenn die Sprach-Moderation läuft. Wirkt nach höchstens einer Minute; 18+-Räume bleiben dort immer zu.</small></label><select id="vo-foreign" name="foreign_clients">'
        . '<option value="admin"' . (!in_array($s['foreign_clients'], ['none', 'members'], true) ? ' selected' : '') . '>nur Voice-Admins</option><option value="members"' . ($s['foreign_clients'] === 'members' ? ' selected' : '') . '>alle Mitglieder (GhostCommunity)</option><option value="none"' . ($s['foreign_clients'] === 'none' ? ' selected' : '') . '>niemand (nur VRC Nexus und Browser)</option></select></div>'
        . '<div class="vo-row vo-row2"><div><label for="vo-rate">Tokens je Minute</label><input id="vo-rate" type="number" name="token_rate" min="1" max="120" value="' . (int)$s['token_rate'] . '"></div>'
        . '<div><label for="vo-ips">Abgleich erlaubt von <small>IP-Adressen, * = alle; eigener Host immer</small></label><input id="vo-ips" type="text" name="sync_ips" value="' . e($s['sync_ips']) . '"></div></div>'
        . vo_check('guests', false, 'Gäste ohne GhostID', 'immer aus (Entscheidung der Besitzerin) – nicht einstellbar', true)
        . '<button class="btn btn-gold" style="margin-top:8px">Speichern</button></form></div>';

    // ---- GhostVoice Web (Browser)
    require_once __DIR__ . '/../modules/voiceweb.php';
    $wsel = (int)setting('voiceweb_channel', '0');
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('domains', 22) . ' Sprachraum im Browser</span></div>' . vo_form('vo_web_save')
        . '<div class="kv"><span class="muted">Brücke</span><b>' . (vw_ready() ? vo_chip('eingerichtet', 'ok') : vo_chip('nicht eingerichtet', 'bad')) . '</b></div>'
        . vo_check('voiceweb_enabled', vw_enabled(), 'Sprachraum im Browser eingeschaltet', 'aus = keine neuen Browser-Zugänge; Verbundene werden binnen Sekunden getrennt')
        . '<div class="vo-row"><label for="vo-vwch">Standardkanal <small>wird vorgewählt; leer = „GhostNode“</small></label><select id="vo-vwch" name="voiceweb_channel"><option value="0">(allgemeiner Kanal „GhostNode“)</option>';
    foreach ($all as $c) if (!$c['archived'] && !vo_is_adult($c, $all)) echo '<option value="' . (int)$c['id'] . '"' . ($wsel === (int)$c['id'] ? ' selected' : '') . '>' . e($c['name']) . '</option>';
    echo '</select></div><p class="muted small">18+-Kanäle sind hier nie wählbar. Wer welchen Kanal sieht, bestimmen weiter die Kanal-Rechte; das Mikrofon geht nur im Browser-Tab dieser Person.</p>'
        . '<button class="btn btn-gold">Speichern</button></form></div>';

    // ---- Admin-Sichten
    $view = (string)($_GET['vview'] ?? 'all');
    $prev = null; $perr = '';
    try { $prev = $me ? vo_channels_for($me, $view) : null; } catch (Throwable $e) { $perr = $e instanceof WaError || $e instanceof InvalidArgumentException ? $e->getMessage() : 'Vorschau nicht möglich.'; }
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('transparenz', 22) . ' Ansicht als …</span></div>'
        . '<form method="GET"><input type="hidden" name="tab" value="voice"><div class="vo-row"><label for="vo-view">Sicht</label><select id="vo-view" name="vview">';
    $opts = ['all' => 'alle Kanäle (Admin)', 'self' => 'meine eigenen Rechte', 'member' => 'normales Mitglied'];
    foreach (site_db()->query('SELECT id, name FROM roles ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) $opts['role:' . (int)$r['id']] = 'Rolle „' . $r['name'] . '“';
    foreach ($all as $c) { if ($c['kind'] === 'club' && ctype_digit($c['ref'])) $opts['club:' . $c['ref']] = 'Mitglied im Club „' . $c['name'] . '“'; if ($c['kind'] === 'vrcgroup') $opts['vrcgroup:' . $c['ref']] = 'VRChat-Gruppe „' . $c['name'] . '“'; }
    foreach ($opts as $k => $l) echo '<option value="' . e($k) . '"' . ($k === $view ? ' selected' : '') . '>' . e($l) . '</option>';
    echo '</select></div><button class="btn btn-sm">Anzeigen</button></form>';
    if ($perr !== '') echo '<p class="muted">' . e($perr) . '</p>';
    elseif ($prev) {
        echo '<p class="muted small">' . count($prev['channels']) . ' Kanäle sichtbar' . ($prev['adult_allowed'] ? '' : ' · ausgeblendet (deine 18+-Freigabe fehlt – die Regel gilt auch für Admins)') . '</p><ul class="small" style="margin:4px 0 0 18px;line-height:1.6">';
        foreach (array_slice($prev['channels'], 0, 60) as $c) echo '<li>' . e($c['name']) . ($c['adult'] ? ' ' . vo_chip('18+', 'adult') : '') . ($c['can_speak'] ? '' : ' <span class="muted">(nur hören)</span>') . '</li>';
        echo '</ul>';
    }
    echo '</div>';

    // ---- Kanäle
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('seiten', 22) . ' Kanäle</span><span class="muted small">' . count($all) . ' insgesamt · Mumble-ID −1 = am Server noch nicht angelegt</span></div>'
        . '<div class="vo-scroll"><table class="vo-tbl"><thead><tr><th>Kanal</th><th>Art</th><th>Sehen</th><th>Sprechen</th><th>Moderieren</th><th>Mumble</th><th></th></tr></thead><tbody>';
    foreach ($all as $c) {
        $chips = fn(array $l, string $empty) => $l ? implode('', array_map(fn($g) => '<span class="vo-chip mono" title="' . e($labels[$g] ?? '') . '">' . e($g) . '</span>', $l)) : '<span class="muted small">' . e($empty) . '</span>';
        $depth = 0; for ($p = $c['parent']; $p && $depth < 8; $depth++) $p = $all[$p]['parent'] ?? 0;
        echo '<tr class="' . ($c['archived'] ? 'vo-arch' : '') . '"><td>' . str_repeat('↳ ', $depth) . '<b>' . e($c['name']) . '</b>' . ($c['adult'] || vo_is_adult($c, $all) ? ' ' . vo_chip('18+', 'adult') : '')
            . ($c['archived'] ? ' ' . vo_chip('archiviert') : '') . ($c['custom'] ? ' ' . vo_chip('angepasst') : '') . '</td>'
            . '<td>' . e(VO_KINDS[$c['kind']] ?? $c['kind']) . ($c['auto'] ? ' <span class="muted small">auto</span>' : '') . '</td>'
            . '<td>' . $chips($c['see'], 'alle Konten') . '</td><td>' . $chips($c['speak'], 'wie Sehen') . '</td><td>' . $chips($c['moderate'], 'gn_admin, gn_mod') . '</td>'
            . '<td class="mono">' . (int)$c['mumble_id'] . ' · <span title="Name am Server">' . e(vo_server_name($c, $all)) . '</span></td>'
            . '<td><details><summary>Bearbeiten</summary>' . vo_channel_form($c, $all);
        if (!$c['auto'] || $c['archived']) {
            echo vo_form('vo_channel_delete', ['id' => $c['id']], ' class="vo-del"') . '<input type="text" name="confirm" placeholder="Name zum Löschen" aria-label="Name zum Löschen eintippen" autocomplete="off" required><button class="btn btn-sm btn-danger">Löschen</button></form>';
        }
        echo '</details></td></tr>';
    }
    if (!$all) echo '<tr><td colspan="7" class="muted">Noch keine Kanäle.</td></tr>';
    echo '</tbody></table></div><div class="vo-actions">' . vo_form('vo_auto_run') . '<button class="btn btn-sm">↻ Automatische Kanäle jetzt abgleichen</button></form></div></div>';

    // ---- Neuer Kanal
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ＋ Neuer Kanal</span></div>' . vo_channel_form(null, $all)
        . '<p class="muted small">Gruppen: <code>gn_user</code> alle Konten, <code>gn_role_&lt;ID&gt;</code> Rolle, <code>gn_club_&lt;ID&gt;</code> Club (<code>…_mod</code> Leitung), <code>gn_vrcg_…</code> VRChat-Gruppe, <code>gn_v18</code> 18+. Vorschläge erscheinen beim Tippen.</p></div>';

    // ---- Tokens
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('passwort', 22) . ' Sprach-Tokens</span><span class="muted small">120 s gültig, einmalig, nur als Prüfsumme gespeichert</span></div>'
        . '<div class="kv"><span class="muted">offen</span><b>' . $stats['open'] . '</b></div><div class="kv"><span class="muted">eingelöst</span><b>' . $stats['used'] . '</b></div><div class="kv"><span class="muted">abgelaufen</span><b>' . $stats['expired'] . '</b></div>'
        . '<div class="vo-scroll"><table class="vo-tbl"><thead><tr><th>Konto</th><th>Ausgestellt</th><th>Gültig bis</th><th>Status</th></tr></thead><tbody>';
    foreach (vo_tokens_recent(15) as $t) {
        $st = (int)$t['used'] ? 'eingelöst' : ((int)$t['expires'] < time() ? 'abgelaufen' : 'offen');
        echo '<tr><td>' . e((string)($t['username'] ?? ('#' . $t['user_id']))) . '</td><td>' . e(date('d.m. H:i:s', (int)$t['created'])) . '</td><td>' . e(date('H:i:s', (int)$t['expires'])) . '</td><td>' . $st . '</td></tr>';
    }
    echo '</tbody></table></div><div class="vo-actions">' . vo_form('vo_tokens_cleanup') . '<button class="btn btn-sm">Abgelaufene löschen</button></form>'
        . vo_form('vo_tokens_revoke', [], ' onsubmit="return confirm(\'Alle offenen Sprach-Tokens widerrufen?\')"') . '<button class="btn btn-sm btn-danger">Offene widerrufen</button></form></div>'
        . '<p class="muted small">Aufräumen läuft automatisch über die Aufgabe „Sprachräume“ (Admin → System → Aufgaben bzw. <code>php cron.php --task=voice</code>).</p></div>';

    // ---- Protokoll
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('changelog', 22) . ' Protokoll</span><span class="muted small">90 Tage</span></div><div class="vo-scroll"><table class="vo-tbl"><thead><tr><th>Zeit</th><th>Konto</th><th>Aktion</th><th>Details</th></tr></thead><tbody>';
    foreach (vo_audit_recent(25) as $a) {
        echo '<tr><td>' . e(date('d.m. H:i', (int)$a['at'])) . '</td><td>' . e((int)$a['user_id'] ? (string)($a['username'] ?? '#' . $a['user_id']) : 'System') . '</td><td class="mono">' . e($a['action']) . '</td><td>' . e($a['detail']) . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    echo '</div>';
}
