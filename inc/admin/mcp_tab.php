<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → „🧠 MCP-Zugänge“ (System & Sicherheit, NUR RootAdmins): Tokens für KI-Clients (Claude, Claude Desktop/Code, andere MCP-Clients),
 * die über https://mcp.<domain>/mcp den Obsidian-Vault der Besitzerin lesen und schreiben (server/mcpvault/, „ghostnode mcp install“).
 * Ausstellen nur mit erneuter Bestätigung (Passwort + 2FA, sv_stepup – gilt einige Minuten); das Token erscheint genau einmal.
 * Der Dienst speichert nur den SHA-256; die Webseite speichert gar nichts davon (nur das Protokoll „MCP: Token …“).
 */
require_once __DIR__ . '/../modules/mcpvault.php';
require_once __DIR__ . '/../modules/mcpconn.php';   // 🔌 Claude-Konnektoren (eigener Autorisierungsserver für /mcp/…)

const MCP_ADMIN_TABS = ['mcp' => ['🧠', 'MCP-Zugänge', 'admin.access']];
const MCP_ADMIN_ACTIONS = ['mcp_issue' => 'admin.access', 'mcp_revoke' => 'admin.access',
    // 🔌 Claude-Konnektoren (/mcp/social|server|medien|aktionen|mail, inc/modules/mcpconn.php) – ebenfalls nur RootAdmin
    'mcp_cc_client_del' => 'admin.access', 'mcp_cc_conn_del' => 'admin.access', 'mcp_cc_revoke_all' => 'admin.access', 'mcp_cc_settings' => 'admin.access'];

/** Bereich nur für RootAdmin sichtbar (admin.php nimmt ihn sonst gar nicht in die Liste auf) */
function mcp_tab_visible(): bool {
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/server_tab.php';
    $u = current_user();
    return $u !== null && sv_is_superuser($u);
}

function admin_mcp_post(string $act, array $in): string {
    $me = current_user();
    if (!$me || !empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    if (!sv_is_superuser($me)) throw new InvalidArgumentException('Nur RootAdmins verwalten MCP-Zugänge.');
    if (strpos($act, 'mcp_cc_') === 0) return admin_mcc_post($act, $in, $me);
    if (!mcp_ready()) throw new InvalidArgumentException('Der MCP-Server ist nicht eingerichtet (auf dem Server: ghostnode mcp install).');
    if ($act === 'mcp_issue') {
        $name = trim((string)($in['name'] ?? ''));
        if (!preg_match(MCP_NAME_RE, $name)) throw new InvalidArgumentException('Name: 1–40 Zeichen (Buchstaben, Ziffern, Leerzeichen, . _ - ( )).');
        if (!sv_stepup_ok($me)) sv_stepup($me, (string)($in['password'] ?? ''), (string)($in['code'] ?? ''), !empty($in['wa_ok']));   // wirft bei Fehler
        $write = empty($in['readonly']);
        [$code, $j] = mcp_admin_call('POST', 'tokens', ['name' => $name, 'write' => $write, 'by' => '@' . $me['username']]);
        if ($code !== 200 || empty($j['ok']) || !preg_match('/^gnmcp_[A-Za-z0-9_-]{40,64}$/', (string)($j['token'] ?? ''))) {
            throw new InvalidArgumentException('Ausstellen fehlgeschlagen: ' . ($code === 0 ? 'MCP-Server nicht erreichbar' : (string)($j['message'] ?? $j['error'] ?? ('HTTP ' . $code))));
        }
        $id = (string)($j['entry']['id'] ?? '');
        audit('MCP: Token ausgestellt', $name . ' (' . ($write ? 'lesen + schreiben' : 'nur lesen') . ', ' . $id . ')', 'security', $me);
        $_SESSION['mcp_new'] = ['token' => (string)$j['token'], 'name' => $name, 'write' => $write, 'id' => $id, 'uid' => (int)$me['id'], 'until' => time() + 600];
        return 'Token für „' . $name . '“ ausgestellt – unten einmalig sichtbar.';
    }
    if ($act === 'mcp_revoke') {
        $id = (string)($in['id'] ?? '');
        if (!preg_match('/^t_[0-9a-f]{12}$/', $id)) throw new InvalidArgumentException('Unbekanntes Token.');
        [$code, $j] = mcp_admin_call('POST', 'tokens/revoke', ['id' => $id, 'by' => '@' . $me['username']]);
        if ($code !== 200 || empty($j['ok'])) throw new InvalidArgumentException('Sperren fehlgeschlagen: ' . ($code === 0 ? 'MCP-Server nicht erreichbar' : (string)($j['message'] ?? $j['error'] ?? ('HTTP ' . $code))));
        audit('MCP: Token gesperrt', (string)($j['entry']['name'] ?? '') . ' (' . $id . ')', 'security', $me);
        return 'Token gesperrt – Verbindungen damit enden sofort.';
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_mcp_view(): void {
    $me = current_user();
    if (!$me) return;
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $dt = fn($t) => (int)$t > 0 ? date('d.m.Y H:i', (int)$t) : '–';
    $url = mcp_public_url();
    echo '<style>.mcp-f{display:flex;flex-direction:column;gap:10px;margin:0}.mcp-f label{display:flex;flex-direction:column;gap:4px;font-size:.85rem;color:var(--text-muted)}'
        . '.mcp-f input:not([type=checkbox]){min-height:36px;box-sizing:border-box;width:100%}.mcp-f .btn{min-height:36px}.mcp-f label.mcp-cb{flex-direction:row;align-items:center;gap:8px;color:var(--text-main,inherit);min-height:28px}'
        . '.mcp-inline{display:flex;gap:6px;flex-wrap:wrap;margin:0}.mcp-tbl{width:100%;border-collapse:collapse;font-size:.88rem}.mcp-tbl th,.mcp-tbl td{text-align:left;padding:8px 6px;border-bottom:1px solid var(--border-color);vertical-align:top}'
        . '.mcp-tbl th{color:var(--text-muted);font-weight:600}.mcp-scroll{overflow-x:auto}.mcp-st{font-size:.78rem;padding:2px 8px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}'
        . '.mcp-st.aktiv,.mcp-st.ok{color:var(--accent-green,#50fa7b)}.mcp-st.gesperrt{color:var(--text-muted)}.mcp-st.fehler{color:var(--accent-red,#ff6b81)}'
        . '.mcp-code{display:block;font-family:var(--font-mono,monospace);font-size:.82rem;padding:8px 10px;margin:6px 0;background:rgba(0,0,0,.25);border:1px solid rgba(56,213,230,.18);overflow-wrap:anywhere;white-space:pre-wrap;user-select:all}'
        . '.mcp-tok{font-size:1rem}.mcp-grid p{line-height:1.55}.mcp-grid ol{margin:6px 0 0 18px;line-height:1.6;font-size:.88rem}'
        . '@media (pointer:coarse){.mcp-f input:not([type=checkbox]),.mcp-f .btn,.mcp-inline .btn,.mcp-f label.mcp-cb{min-height:44px}}</style>';
    echo '<div class="grid mcp-grid">';
    if (!sv_is_superuser($me)) {
        echo '<div class="panel sz-m"><div class="panel-title"><span>// MCP-Zugänge</span></div><p>Diesen Bereich verwalten nur RootAdmins.</p></div></div>';
        return;
    }
    admin_mcc_view($me, $form = fn(string $act) => '<form method="POST" action="admin.php?tab=mcp" class="mcp-f"><input type="hidden" name="tab" value="mcp"><input type="hidden" name="action" value="' . $h($act) . '">', $h, $dt);
    if (!mcp_ready()) {
        echo '<div class="panel sz-l"><div class="panel-title"><span>// 🧠 MCP-Server ist nicht eingerichtet</span></div>'
            . '<p>Der MCP-Server macht den Obsidian-Vault für KI-Clients erreichbar (Claude, Claude Desktop/Code und andere). Auf dem Server als root:</p>'
            . '<code class="mcp-code">ghostnode mcp install</code><code class="mcp-code">ghostnode mcp deploykey</code>'
            . '<ol><li>DNS: A-Eintrag <b>mcp</b> auf die Adresse des Servers (oder Wildcard „*“).</li><li><code>ghostnode mcp install</code> (Dienst, Zertifikat, nginx).</li>'
            . '<li>Den öffentlichen Deploy-Key bei GitHub im Vault-Repo eintragen (Settings → Deploy keys, „Allow write access“).</li><li>Hier ein Token ausstellen.</li></ol>'
            . '<p class="muted small">Ausführlich: server/ROOTSERVER.md → „MCP-Server für den Obsidian-Vault“.</p></div></div>';
        return;
    }
    $new = $_SESSION['mcp_new'] ?? null;
    unset($_SESSION['mcp_new']);
    if (is_array($new) && (int)($new['uid'] ?? 0) === (int)$me['id'] && (int)$new['until'] > time()) {
        echo '<div class="panel sz-xl" role="status"><div class="panel-title"><span>// Neues Token für „' . $h($new['name']) . '“</span><span class="muted small">' . ($new['write'] ? 'lesen + schreiben' : 'nur lesen') . '</span></div>'
            . '<p>Jetzt kopieren und im KI-Client ins Feld für das Token eintragen. <b>Es wird nur dieses eine Mal angezeigt</b> – GhostNode speichert nur eine Prüfsumme.</p>'
            . '<code class="mcp-code mcp-tok">' . $h($new['token']) . '</code><p class="muted small">ID: <code>' . $h($new['id']) . '</code> · Adresse: <code>' . $h($url) . '</code></p></div>';
    }
    [$sc, $st] = mcp_admin_call('GET', 'status');
    [, $tl] = mcp_admin_call('GET', 'tokens');
    [, $au] = mcp_admin_call('GET', 'audit?limit=30');
    $form = fn(string $act) => '<form method="POST" action="admin.php?tab=mcp" class="mcp-f"><input type="hidden" name="tab" value="mcp"><input type="hidden" name="action" value="' . $h($act) . '">';

    // Zugang ausstellen
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Zugang ausstellen</span></div>' . $form('mcp_issue')
        . '<label>Name des Clients<input type="text" name="name" required maxlength="40" placeholder="z. B. claude-desktop" autocomplete="off"></label>'
        . '<label class="mcp-cb"><input type="checkbox" name="readonly" value="1"> Nur lesen (suchen, lesen, Verlauf – keine Änderungen)</label>'
        . (sv_stepup_ok($me) ? '<p class="muted small">✓ Bestätigt (gilt noch einige Minuten).</p>' : '<div><p class="muted small">Zur Sicherheit Passwort und 2FA erneut bestätigen:</p><div class="mcp-inline">' . sv_stepup_fields($me) . '</div></div>')
        . '<button class="btn btn-gold">🧠 Token ausstellen</button></form>'
        . '<p class="muted small">Ein Token je Client – so lässt sich jeder einzeln sperren. Auch auf dem Server: <code>ghostnode mcp token neu NAME [--nur-lesen]</code>.</p></div>';

    // Verbinden
    echo '<div class="panel sz-m"><div class="panel-title"><span>// So verbindest du einen Client</span></div>'
        . '<p><b>Claude (Konnektor hinzufügen):</b> Name <code>ghostnode-vault</code>, Adresse <code>' . $h($url) . '</code>, das Token ins Feld für das Token.</p>'
        . '<p><b>Claude Code:</b></p><code class="mcp-code">claude mcp add --transport http ghostnode-vault ' . $h($url) . ' --header "Authorization: Bearer DEIN_TOKEN"</code>'
        . '<p><b>Clients mit Konfigurationsdatei</b> (z. B. Claude Desktop, über den Adapter mcp-remote):</p>'
        . '<code class="mcp-code">' . $h(json_encode(['mcpServers' => ['ghostnode-vault' => ['command' => 'npx', 'args' => ['-y', 'mcp-remote', $url, '--header', 'Authorization:${GN_MCP_TOKEN}'],
            'env' => ['GN_MCP_TOKEN' => 'Bearer DEIN_TOKEN']]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</code>'
        . '<p class="muted small">Das Token gehört nie in einen Chat, ein Repo oder einen Screenshot. Verloren? Hier sperren und ein neues ausstellen.</p></div>';

    // Zugänge
    $rows = (array)($tl['tokens'] ?? []);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Zugänge</span><span class="muted small">' . count(array_filter($rows, fn($t) => empty($t['revoked']))) . ' aktiv</span></div>';
    if (!$rows) echo '<p class="muted">Noch keine Tokens.</p>';
    else {
        echo '<div class="mcp-scroll"><table class="mcp-tbl"><thead><tr><th scope="col">Client</th><th scope="col">Rechte</th><th scope="col">Ausgestellt</th><th scope="col">Zuletzt benutzt</th><th scope="col">Zustand</th><th scope="col">Aktion</th></tr></thead><tbody>';
        foreach ($rows as $t) {
            $id = (string)($t['id'] ?? ''); if (!preg_match('/^t_[0-9a-f]{12}$/', $id)) continue;
            $rev = !empty($t['revoked']); $w = in_array('write', (array)($t['scopes'] ?? []), true);
            echo '<tr><td>' . $h($t['name'] ?? '') . '<br><code class="small">' . $h($id) . '</code></td><td>' . ($w ? 'lesen + schreiben' : 'nur lesen') . '</td>'
                . '<td>' . $h($dt($t['created'] ?? 0)) . '<br><span class="muted small">' . $h($t['created_by'] ?? '') . '</span></td><td>' . $h($dt($t['last_used'] ?? 0)) . '</td>'
                . '<td><span class="mcp-st ' . ($rev ? 'gesperrt">Gesperrt' : 'aktiv">Aktiv') . '</span>' . ($rev ? '<br><span class="muted small">' . $h($dt($t['revoked'])) . ' ' . $h($t['revoked_by'] ?? '') . '</span>' : '') . '</td><td>'
                . ($rev ? '' : $form('mcp_revoke') . '<input type="hidden" name="id" value="' . $h($id) . '"><button class="btn btn-sm btn-danger" aria-label="Token „' . $h($t['name'] ?? '') . '“ sperren">Sperren</button></form>')
                . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';

    // Stand + letzte Änderungen
    $v = (array)($st['vault'] ?? []);
    echo '<div class="panel sz-s"><div class="panel-title"><span>// Stand</span></div>';
    if ($sc !== 200) echo '<p><span class="mcp-st fehler">nicht erreichbar</span></p><p class="muted small">Auf dem Server: <code>ghostnode mcp status</code></p>';
    else echo '<p>Vault: ' . (!empty($v['ready']) ? '<span class="mcp-st ok">bereit</span> <code>' . $h($v['head'] ?? '') . '</code>' : '<span class="mcp-st fehler">noch nicht geholt</span>') . '</p>'
        . (!empty($v['last_error']) ? '<p class="muted small">Letzter Fehler: ' . $h($v['last_error']) . '</p>' : '')
        . '<p class="muted small">Sitzungen: ' . (int)($st['sessions'] ?? 0) . ' · geschützt (nur lesen): ' . $h(implode(', ', (array)($st['protected'] ?? [])) ?: '–') . ' · Version ' . $h($st['version'] ?? '') . '</p>';
    echo '</div>';
    $ents = (array)($au['entries'] ?? []);
    echo '<div class="panel sz-l"><div class="panel-title"><span>// Letzte Änderungen</span><span class="muted small">jede Änderung ist ein Git-Commit</span></div>';
    if (!$ents) echo '<p class="muted">Noch keine Änderungen.</p>';
    else {
        echo '<div class="mcp-scroll"><table class="mcp-tbl"><thead><tr><th scope="col">Zeit</th><th scope="col">Client</th><th scope="col">Aktion</th><th scope="col">Notiz</th><th scope="col">Ergebnis</th></tr></thead><tbody>';
        foreach (array_slice($ents, 0, 30) as $e) {
            $ok = !empty($e['ok']);
            echo '<tr><td>' . $h(date('d.m. H:i', (int)strtotime((string)($e['t'] ?? '')))) . '</td><td>' . $h($e['client'] ?? '') . '</td><td><code class="small">' . $h($e['tool'] ?? '') . '</code></td>'
                . '<td>' . $h(mb_substr((string)($e['path'] ?? $e['name'] ?? ''), 0, 80)) . '</td><td><span class="mcp-st ' . ($ok ? 'ok">ok' : 'fehler">' . $h($e['code'] ?? 'Fehler')) . '</span>'
                . (!empty($e['commit']) ? ' <code class="small">' . $h(substr((string)$e['commit'], 0, 7)) . '</code>' : '') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div></div>';
}

// ======================================================================= 🔌 Claude-Konnektoren (nur RootAdmins)

function admin_mcc_post(string $act, array $in, array $me): string {
    switch ($act) {
        case 'mcp_cc_client_del':
            if (!mcc_client_delete((int)($in['id'] ?? 0), $me)) throw new InvalidArgumentException('Diesen Client gibt es nicht (mehr).');
            return 'Client gelöscht – alle seine Zugriffe sind widerrufen.';
        case 'mcp_cc_conn_del':
            $uid = (int)($in['uid'] ?? 0); $tag = (string)($in['tag'] ?? '');
            if ($uid <= 0 || !preg_match('/^[0-9a-f]{8}$/', $tag)) throw new InvalidArgumentException('Unbekannte Verbindung.');
            return mcc_revoke_user($uid, $tag, $me) ? 'Verbindung getrennt.' : 'Nichts zu trennen.';
        case 'mcp_cc_revoke_all':
            if (($in['confirm'] ?? '') !== 'ALLE') throw new InvalidArgumentException('Zur Bestätigung „ALLE“ eintippen.');
            $n = mcc_revoke_all($me);
            return 'Alle Claude-Zugriffe widerrufen (' . $n . ' Token).';
        case 'mcp_cc_settings':
            return mcc_settings_save((string)($in['redirects'] ?? ''), (string)($in['origins'] ?? ''), $me);
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function admin_mcc_view(array $me, callable $form, callable $h, callable $dt): void {
    $clients = mcc_clients(); $conns = mcc_connections(0);
    $base = mcc_base();
    echo '<div class="panel sz-m"><div class="panel-title"><span>// 🔌 Claude-Konnektoren</span><span class="muted small">' . count($conns) . ' Verbindung(en)</span></div>'
        . '<p>Eigene Dienste direkt in Claude: <b>Einstellungen → Konnektoren → „Eigenen Konnektor hinzufügen“</b>, Adresse eintragen, verbinden, hier anmelden (mit Zwei-Faktor) und erlauben.</p><ul class="small">';
    foreach (MCC_ENDPOINTS as $ep => $e) echo '<li>' . $h($e[0] . ' ' . $e[1]) . ': <code class="small">' . $h($base . '/mcp/' . $ep) . '</code>' . ($e[2] !== '' ? ' <span class="muted">(Recht ' . $h($e[2]) . (in_array($ep, MCC_OWNER_ONLY, true) ? ', nur Besitzerin' : '') . ')</span>' : ' <span class="muted">(angemeldet)</span>') . '</li>';
    echo '</ul><p class="muted small">🛠 <b>Server-Aktionen</b>: lesen (Prüfung, Dienste, Speicher, Protokolle aus fester Liste, Speedboost-/Mastodon-Stand) sofort; Backup, Dienst-Neustart, Wartung an/aus, <code>ghostnode update</code> und Mastodon-Quelle nur als Freigabe-Anfrage, die die Besitzerin in der Admin-App bestätigt (der Server prüft die Geräte-Signatur selbst). Kein freier Befehl. <a href="api.php#claude-aktionen">Mehr</a></p>'
        . '<p class="muted small">📬 <b>GhostMail</b>: jedes Konto mit Recht <code>mail.mcp</code> und eigenem Postfach liest nur sein eigenes Postfach und legt höchstens Entwürfe in „Drafts“ an – Claude sendet nie, das Admin-Postfach ist ausgeschlossen. <a href="api.php#claude-mail">Mehr</a></p>'
        . '<p class="muted small">Kein Token zum Kopieren nötig – Claude meldet sich über OAuth an. Not-Aus schaltet alle Endpunkte ab. Jeder Aufruf steht im Protokoll („Claude-Konnektor: …“).</p>'
        . $form('mcp_cc_revoke_all') . '<label>Zur Bestätigung „ALLE“ eintippen<input type="text" name="confirm" autocomplete="off" required pattern="ALLE"></label><button class="btn btn-danger">Alle Claude-Zugriffe widerrufen</button></form></div>';
    // Erlaubt-Listen
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Rückleitungen & Herkunft</span></div>' . $form('mcp_cc_settings')
        . '<label>Erlaubte Rückleitungen (eine je Zeile; Loopback ohne Port = jeder Port, für Claude Code)<textarea name="redirects" rows="4">' . $h(implode("\n", mcc_redirect_allowlist())) . '</textarea></label>'
        . '<label>Erlaubte Browser-Herkunft (Origin) der MCP-Endpunkte<textarea name="origins" rows="3">' . $h(implode("\n", mcc_origin_allowlist())) . '</textarea></label>'
        . '<button class="btn btn-gold">Speichern</button></form><p class="muted small">Standard laut Claude-Doku: <code>https://claude.ai/api/mcp/auth_callback</code>, <code>http://localhost/callback</code>, <code>http://127.0.0.1/callback</code>.</p></div>';
    // Verbindungen
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Aktive Verbindungen</span></div>';
    if (!$conns) echo '<p class="muted">Keine.</p>';
    else {
        echo '<div class="mcp-scroll"><table class="mcp-tbl"><thead><tr><th scope="col">Client</th><th scope="col">Konto</th><th scope="col">Endpunkt</th><th scope="col">Freigaben</th><th scope="col">Seit</th><th scope="col">Zuletzt</th><th scope="col">Aktion</th></tr></thead><tbody>';
        foreach ($conns as $c) {
            $u = user_load($c['user_id']);
            echo '<tr><td>' . $h($c['client_name']) . '</td><td>' . $h($u ? '@' . $u['username'] : '#' . $c['user_id']) . '</td><td><code class="small">/mcp/' . $h($c['endpoint']) . '</code></td><td>' . $h($c['scopes']) . '</td>'
                . '<td>' . $h($dt($c['since'])) . '</td><td>' . $h($dt($c['last_used'])) . '</td><td>' . $form('mcp_cc_conn_del') . '<input type="hidden" name="uid" value="' . (int)$c['user_id'] . '"><input type="hidden" name="tag" value="' . $h($c['tag']) . '">'
                . '<button class="btn btn-sm btn-danger" aria-label="Verbindung von ' . $h($c['client_name']) . ' trennen">Trennen</button></form></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';
    // Clients
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// Registrierte Clients</span><span class="muted small">' . count($clients) . ' (nie benutzte verschwinden nach 30 Tagen)</span></div>';
    if (!$clients) echo '<p class="muted">Noch keine.</p>';
    else {
        echo '<div class="mcp-scroll"><table class="mcp-tbl"><thead><tr><th scope="col">Name (vom Client)</th><th scope="col">Rückleitung</th><th scope="col">Registriert</th><th scope="col">Zuletzt</th><th scope="col">Aktiv</th><th scope="col">Aktion</th></tr></thead><tbody>';
        foreach ($clients as $c) {
            echo '<tr><td>' . $h($c['name']) . '<br><code class="small">' . $h($c['client_id']) . '</code></td><td>' . $h(implode(', ', array_map(fn($r) => (string)parse_url((string)$r, PHP_URL_HOST), $c['redirects']))) . '</td>'
                . '<td>' . $h($dt($c['created'])) . '</td><td>' . $h($dt($c['last_used'])) . '</td><td>' . (int)$c['active'] . '</td><td>' . $form('mcp_cc_client_del') . '<input type="hidden" name="id" value="' . (int)$c['id'] . '">'
                . '<button class="btn btn-sm btn-danger" aria-label="Client ' . $h($c['name']) . ' löschen">Löschen</button></form></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</div>';
}
