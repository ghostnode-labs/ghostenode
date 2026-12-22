<?php
require_once __DIR__ . '/system_pages.php';   // Rücksprung auf die richtige Seite (zs_tab_fields)
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „🎮 Panel-Grenzen je Rolle“ (Gameserver-Panel Pelican, Plugin „User Creatable Servers“).
 * Einstellen (Werte je Stufe, Rollen-Zuordnung, manuelle Panel-Konten) dürfen nur RootAdmins mit system.manage; gespeichert wird die
 * Einstellung „pel_limits“ (inc/modules/pellimits.php), übernommen wird sie vom Root-Agent (ghostnode pelican grenzen, jede Minute
 * bei Änderung). Anzeige des letzten Abgleichs aus /var/lib/ghostnode/pellimits.json (schreibt nur root).
 */
require_once __DIR__ . '/../modules/pellimits.php';

const PLIM_ADMIN_ACTIONS = ['plim_save' => 'system.manage'];

function admin_plim_post(string $act, array $in): string {
    if ($act !== 'plim_save') throw new InvalidArgumentException('Unbekannte Aktion.');
    $u = current_user();
    if (!$u || !empty($u['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    if (!function_exists('sv_is_superuser') || !sv_is_superuser($u)) throw new InvalidArgumentException('Nur RootAdmins können die Panel-Grenzen ändern (ghostnode rootadmin @name).');
    return plim_save(plim_form_input($in), $u);
}

/** Formularfelder → Eingabe für plim_validate (Häkchen „manuell“ der bekannten Konten + freie Liste) */
function plim_form_input(array $in): array {
    $tiers = [];
    foreach (array_keys(PLIM_TIERS) as $k) {
        $t = is_array($in['plim'][$k] ?? null) ? $in['plim'][$k] : [];
        $tiers[$k] = ['roles' => (string)($t['roles'] ?? ''), 'unlimited' => !empty($t['unlimited']), 'create' => !empty($t['create']), 'servers' => (string)($t['servers'] ?? '0'),
            'cpu' => (string)($t['cpu'] ?? '0'), 'ram_gb' => (string)($t['ram_gb'] ?? '0'), 'disk_gb' => (string)($t['disk_gb'] ?? '0')];
    }
    $man = is_array($in['plim_manual'] ?? null) ? array_map('strval', $in['plim_manual']) : [];
    $extra = preg_split('/[\s,;]+/', trim((string)($in['plim_manual_extra'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return ['tiers' => $tiers, 'manual' => array_merge($man, $extra)];
}

function sv_plim_card(?array $pel, ?array $st = null, bool $super = false, ?int $now = null): string {
    if (!$pel || empty($pel['installed'])) return '';
    $now = $now ?? time();
    $cfg = plim_config();
    $row = fn(string $k, string $v, string $cls = '') => '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
    $dis = $super ? '' : ' disabled';
    $h = '<style>.sv-plim{grid-column:span 2;min-width:0}@media (max-width:760px){.sv-plim{grid-column:auto}}'
        . '.sv-plim input[type=number]{width:6.5em;min-height:28px}.sv-plim input[type=text]{width:100%;min-width:9em;min-height:28px}.sv-plim .sv-t th{text-align:left;color:var(--text-muted);font-size:.78rem;padding:4px}'
        . '.sv-plim-scroll{overflow-x:auto}.sv-plim-scroll .sv-t{min-width:680px}.sv-plim label{display:inline-flex;gap:6px;align-items:center;min-height:28px}</style>'
        . '<div class="panel sv-plim sz-l"><div class="panel-title"><span>// ' . gn_img('ghostservers', 22) . ' Panel-Grenzen je Rolle</span>';
    if (!$st) $h .= '<span class="sv-warn">● noch kein Abgleich</span>';
    elseif (empty($st['plugin'])) $h .= '<span class="sv-warn">● Plugin fehlt</span>';
    else $h .= '<span class="' . (empty($st['errors']) ? 'sv-ok' : 'sv-bad') . '">' . (empty($st['errors']) ? '● abgeglichen' : '● Fehler') . '</span>';
    $h .= '</div><p class="muted small">Wie viel jede Person im Panel selbst anlegen darf (Summe über ihre Server) – Plugin „User Creatable Servers“. '
        . '0 = unbegrenzt (nur bei „Anlegen erlaubt“). Bei mehreren passenden Stufen gilt die höchste; RootAdmin sind immer „GhostNode Admin“. '
        . 'Wer das Recht „' . e(plim_perm()) . '“ verliert oder gesperrt wird, dessen Server werden im Panel <b>gesperrt</b> (nie gelöscht) und beim Zurückgeben wieder freigegeben.</p>';

    $h .= '<form method="POST">' . zs_tab_fields() . '<input type="hidden" name="action" value="plim_save">'
        . '<div class="sv-plim-scroll"><table class="sv-t"><thead><tr><th scope="col">Stufe</th><th scope="col">Rollen (Komma)</th><th scope="col">Unbegrenzt</th><th scope="col">Anlegen erlaubt</th><th scope="col">Server</th><th scope="col">CPU %</th><th scope="col">RAM GB</th><th scope="col">Platte GB</th></tr></thead><tbody>';
    foreach (PLIM_TIERS as $k => $label) {
        $t = $cfg['tiers'][$k]; $n = 'plim[' . $k . ']';
        $num = fn(string $f) => '<input type="number" min="0" max="' . PLIM_MAX[$f] . '" step="1" name="' . $n . '[' . $f . ']" value="' . (int)$t[$f] . '" aria-label="' . e($label . ': ' . $f) . '"' . $dis . '>';
        $grant = in_array($k, PLIM_GRANT_TIERS, true);
        $h .= '<tr><th scope="row">' . e($label) . '</th>'
            . '<td>' . ($grant ? '<span class="muted small">hängt am genehmigten Antrag (Admin → Anträge), nicht an Rollen' . ($k === 'supporter' ? ' – Bestand' : ($k === 'redakteure' ? ' – nur ausdrücklich per „Stufe setzen“ oder Bestand' : ($k === 'genehmigt' ? ' – jede Genehmigung' : ''))) . '</span>'
                : '<input type="text" maxlength="400" name="' . $n . '[roles]" value="' . e(implode(', ', $t['roles'])) . '" aria-label="' . e($label . ': Rollen') . '"' . $dis . '>')
            . ($k === 'mitglied' ? '<div class="muted small">+ alle anderen mit Panel-Recht: Panel nutzen und eingeladene Server bedienen, aber keine eigenen anlegen</div>' : ($k === 'admin' ? '<div class="muted small">+ RootAdmin</div>' : '')) . '</td>'
            . '<td><label><input type="checkbox" name="' . $n . '[unlimited]" value="1"' . (!empty($t['unlimited']) ? ' checked' : '') . $dis . '> ja</label></td>'
            . '<td>' . ($k === 'admin' ? '<span class="muted small">immer</span>' : '<label><input type="checkbox" name="' . $n . '[create]" value="1"' . (!empty($t['create']) ? ' checked' : '') . $dis . ' aria-label="' . e($label . ': darf eigene Server anlegen') . '"> ja</label>') . '</td>'
            . '<td>' . $num('servers') . '</td><td>' . $num('cpu') . '</td><td>' . $num('ram_gb') . '</td><td>' . $num('disk_gb') . '</td></tr>';
    }
    $h .= '</tbody></table></div>';

    // Panel-Konten aus dem letzten Abgleich: Stufe, Server, „manuell“ (der Abgleich fasst diese Konten nie an)
    $users = array_values(array_filter((array)($st['users'] ?? []), 'is_array'));
    $known = [];
    $h .= '<div class="panel-title" style="margin-top:14px"><span>// Panel-Konten (mit GhostID verknüpft)</span></div>';
    if ($users) {
        $h .= '<div class="sv-plim-scroll"><table class="sv-t"><thead><tr><th scope="col">Panel-Konto</th><th scope="col">Webseite</th><th scope="col">Stufe</th><th scope="col">Server</th><th scope="col">Manuell</th></tr></thead><tbody>';
        foreach (array_slice($users, 0, 300) as $u) {
            $id = (int)($u['id'] ?? 0); if ($id <= 0) continue;
            $known[$id] = true;
            $sub = (string)($u['sub'] ?? '');
            $web = preg_match('/^\d{1,12}$/', $sub) ? user_load((int)$sub) : null;
            $tier = (string)($u['tier'] ?? '');
            $man = in_array($id, $cfg['manual'], true);
            $state = $tier === '' ? '<span class="sv-bad">kein Panel-Recht · Server gesperrt</span>' : e(PLIM_TIERS[$tier] ?? $tier);
            $srv = (int)($u['servers'] ?? 0) . (!empty($u['over']) ? ' <span class="sv-warn">' . gn_ui('warnung') . ' mehr als erlaubt</span>' : '') . (!empty($u['suspended']) ? ' · ' . (int)$u['suspended'] . ' gesperrt' : '');
            $h .= '<tr><td>#' . $id . ' ' . e(mb_substr((string)($u['username'] ?? ''), 0, 60)) . '</td><td>' . ($web ? '@' . e((string)$web['username']) : '–') . '</td><td>' . ($man ? '<span class="muted">manuell</span>' : $state) . '</td><td>' . $srv . '</td>'
                . '<td><label><input type="checkbox" name="plim_manual[]" value="' . $id . '"' . ($man ? ' checked' : '') . $dis . '> manuell</label></td></tr>';
        }
        $h .= '</tbody></table></div>';
    } else {
        $h .= '<p class="muted small">Noch keine Liste vom Server – sie erscheint nach dem ersten Abgleich (<code>ghostnode pelican grenzen sync</code>).</p>';
    }
    $extra = array_values(array_filter($cfg['manual'], fn($i) => !isset($known[$i])));
    $h .= '<p style="margin:8px 0 0"><label for="plimExtra" class="small">Weitere manuelle Panel-Benutzer-Nummern</label><input type="text" id="plimExtra" name="plim_manual_extra" maxlength="2000" value="' . e(implode(', ', $extra)) . '"' . $dis . '></p>'
        . '<p class="muted small">„Manuell“: Grenzen und Sperren dieses Panel-Kontos stellst du im Panel selbst ein – der Abgleich ändert dort nichts.</p>'
        . '<p style="margin:10px 0 0">' . ($super ? '<button class="btn btn-sm btn-gold">Grenzen speichern</button>' : '<button class="btn btn-sm" disabled title="Nur RootAdmins (ghostnode rootadmin @name)">Grenzen speichern</button>') . '</p></form>';

    if ($st) {
        $over = array_values(array_filter($users, fn($u) => !empty($u['over'])));
        $h .= '<div style="margin-top:12px">'
            . $row('Letzter Abgleich', !empty($st['updated']) ? e(date('d.m.Y H:i', (int)$st['updated'])) : '–')
            . $row('Plugin „User Creatable Servers“', !empty($st['plugin']) ? 'installiert' : 'nicht installiert – nur Sperren aktiv', !empty($st['plugin']) ? 'sv-ok' : 'sv-warn')
            . $row('Von uns gesperrte Server', e((string)(int)($st['suspended_total'] ?? 0)))
            . $row('Mehr Server als erlaubt', e((string)count($over)), $over ? 'sv-warn' : '')
            . '</div>';
        foreach (array_slice((array)($st['errors'] ?? []), 0, 5) as $err) $h .= '<p class="sv-bad small">' . e(mb_substr((string)$err, 0, 300)) . '</p>';
        if ($now - (int)($st['updated'] ?? 0) > 7200) $h .= '<p class="sv-warn small">' . gn_ui('warnung') . ' Der letzte Abgleich ist über 2 Stunden alt – läuft der Agent?</p>';
    }
    return $h . '<p class="muted small">Sofort abgleichen (auf dem Server): <code>ghostnode pelican grenzen sync</code> · Stand: <code>ghostnode pelican grenzen status</code></p></div>';
}
