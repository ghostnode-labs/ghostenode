<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → 👥 Benutzer & Rechte → 🛡️ Rollen: Rollen-Editor im Stil von Discord (Besitzerin, 2026-12-05), eigenes GhostNode-Design.
 * Links die Rollen in Rangfolge (Ziehen & Ablegen oder ↑/↓), rechts „Rolle bearbeiten“ mit den Reitern Anzeige, Berechtigungen,
 * Verknüpfungen und Mitglieder. Alle Regeln prüft inc/core/roles.php – hier nur Formulare und Darstellung (keine Inline-Skripte:
 * assets/js/roles.js, assets/css/roles.css). Dazu die Rollen-Chips im Bereich „Benutzer“ (Aktionen user_role_add/_remove).
 */
require_once __DIR__ . '/../core/roles.php';

const ROLES_ADMIN_ACTIONS = ['rl_create' => 'roles.manage', 'rl_save' => 'roles.manage', 'rl_delete' => 'roles.manage', 'rl_dup' => 'roles.manage',
    'rl_copyperms' => 'roles.manage', 'rl_reorder' => 'roles.manage', 'rl_move' => 'roles.manage', 'rl_member_add' => 'roles.manage',
    'rl_member_remove' => 'roles.manage', 'rl_settings' => 'roles.manage', 'rl_access' => 'roles.manage', 'rl_stepup' => 'roles.manage', 'rl_preview' => 'roles.manage', 'rl_pseudo_save' => 'roles.manage', 'rl_dbg_adult' => 'roles.manage', 'rl_pseudo_perms' => 'roles.manage',
    'user_role_add' => 'roles.manage', 'user_role_remove' => 'roles.manage', 'up_add' => 'roles.manage', 'up_remove' => 'roles.manage', 'tf_role' => 'roles.manage', 'tf_perms' => 'roles.manage', 'tf_idle' => 'roles.manage', 'tf_lock' => 'roles.manage'];

/** Kontext für SuperAdmin: nur Zentrale (Web) und mit frischer Bestätigung (Passwort + 2FA, sv_stepup_ok aus server_tab.php) */
function admin_roles_ctx(): array { return ['via' => 'web', 'stepup' => function_exists('sv_stepup_ok') && sv_stepup_ok(null, 'superadmin')]; }   // 🛡 Besitzerin 2026-12-19: immer echte 2FA (GhostVPN zählt hier nicht; Terminal: ghostnode superadmin)

function admin_roles_post(string $act, array $in): string {
    $me = current_user();
    if (!$me) throw new InvalidArgumentException('Bitte anmelden.');
    $rid = (int)($in['id'] ?? 0);
    $back = function (int $id, string $rt = '') { $_POST['back_q'] = 'role=' . $id . ($rt !== '' ? '&rt=' . $rt : ''); };
    switch ($act) {
        case 'rl_create':
            $id = roles_create($me, ['name' => (string)($in['name'] ?? '') ?: 'Neue Rolle', 'color' => (string)($in['color'] ?? '#8fb8ff'), 'kind' => (string)($in['kind'] ?? 'normal')]);
            $back($id);
            return 'Rolle angelegt – jetzt Name, Farbe und Rechte festlegen.';
        case 'rl_save':
            $back($rid, preg_replace('/[^a-z]/', '', (string)($in['rt'] ?? '')));
            $r = role_row($rid);
            if (!$r) throw new InvalidArgumentException('Rolle nicht gefunden.');
            $msg = roles_update($me, $rid, ['name' => (string)($in['name'] ?? $r['name']), 'color' => (string)($in['color'] ?? $r['color']), 'icon' => (string)($in['icon'] ?? ''),
                'hoist' => !empty($in['hoist']), 'mentionable' => !empty($in['mentionable']), 'description' => (string)($in['description'] ?? $r['description']),
                'kind' => (string)($in['kind'] ?? role_kind($r))]);
            $r = role_row($rid);
            if (!empty($in['perms_present']) && !(int)$r['is_system'] && in_array(role_kind($r), ['normal', 'verwaltet', 'gast'], true)
                && (role_kind($r) !== 'verwaltet' || roles_is_owner($me))) {
                // Dienst-Rechte stehen im Reiter „🔑 Zugang“ (eigenes Formular) – hier bleiben sie, wie sie gespeichert sind
                $acc = array_keys(roles_access_perms());
                $want = array_merge(array_diff(array_map('strval', (array)($in['perms'] ?? [])), $acc), array_intersect(roles_raw_perms($rid), $acc));
                $n = roles_set_perms($me, $rid, array_values(array_unique($want)));
                $msg .= ' ' . $n . ' Rechte.';
            }
            return $msg;
        case 'rl_pseudo_save':   // 👑/🗝️ feste Ränge: nur Optik
            $pk = preg_replace('/[^a-z]/', '', (string)($in['rank'] ?? '')); $_POST['back_q'] = 'role=' . $pk;
            return roles_pseudo_save($me, $pk, $in);
        case 'rl_pseudo_perms':   // immer abgelehnt
            $pk = preg_replace('/[^a-z]/', '', (string)($in['rank'] ?? '')); $_POST['back_q'] = 'role=' . $pk;
            roles_pseudo_set_perms($me, $pk, (array)($in['perms'] ?? [])); return '';
        case 'rl_dbg_adult':   // 🐞 „18+ für Gast (nur Debug)“: Einschalten nur nach Warnung + „Verstanden“ (serverseitig erzwungen)
            $_POST['back_q'] = 'role=' . $rid;
            return roles_guest_adult_debug_set($me, !empty($in['on']), !empty($in['confirm']));
        case 'rl_access':   // 🔑 Reiter „Zugang“: nur Dienst-Rechte (inc/core/roles.php roles_set_access)
            $back($rid, 'access');
            $n = roles_set_access($me, $rid, (array)($in['perms'] ?? []));
            return 'Zugang gespeichert: ' . $n . ' Dienst-Rechte an.';
        case 'rl_delete':
            if (($in['confirm'] ?? '') !== '1') throw new InvalidArgumentException('Bitte das Löschen bestätigen.');
            return roles_delete($me, $rid);
        case 'rl_dup':
            $id = roles_duplicate($me, $rid); $back($id);
            return 'Rolle kopiert.';
        case 'rl_copyperms':
            $back($rid, 'perms');
            [$n, $skip] = roles_copy_perms($me, $rid, (int)($in['src'] ?? 0));
            return 'Rechte übernommen: ' . $n . ($skip ? ' · ' . $skip . ' übersprungen (hast du selbst nicht)' : '') . '.';
        case 'rl_reorder':
            $back($rid);
            $n = roles_reorder($me, array_map('intval', (array)($in['ids'] ?? [])));
            return $n ? 'Reihenfolge gespeichert.' : 'Reihenfolge unverändert.';
        case 'rl_move':
            $back((int)($in['sel'] ?? $rid));
            return roles_move($me, $rid, (int)($in['dir'] ?? 1)) ? 'Rolle verschoben.' : 'Rolle steht schon am Rand.';
        case 'rl_member_add':
            $back($rid, 'members');
            return roles_assign($me, (int)($in['user'] ?? 0), $rid, admin_roles_ctx());
        case 'rl_member_remove':
            $back($rid, 'members');
            return roles_remove($me, (int)($in['user'] ?? 0), $rid, admin_roles_ctx());
        case 'user_role_add':
            return roles_assign($me, (int)($in['user'] ?? 0), $rid, admin_roles_ctx());
        case 'user_role_remove':
            return roles_remove($me, (int)($in['user'] ?? 0), $rid, admin_roles_ctx());
        case 'up_add':      // einzelnes Recht geben (inc/core/userperms.php prüft alle Regeln)
            return uperm_grant($me, (int)($in['user'] ?? 0), (string)($in['perm'] ?? ''), uperm_until((string)($in['until'] ?? ''), (string)($in['date'] ?? '')), (string)($in['note'] ?? ''), ['via' => 'web']);
        case 'up_remove':
            return uperm_revoke($me, (int)($in['user'] ?? 0), (string)($in['perm'] ?? ''), ['via' => 'web']);
        case 'rl_settings':
            if (!roles_actor_all($me) || !empty($me['preview'])) throw new InvalidArgumentException('Diese Einstellung ändern nur Admins.');
            set_setting('roles_self_color', !empty($in['self_color']) ? '1' : '0');
            audit('Rollen-Einstellung', 'Farbrollen selbst wählen: ' . (!empty($in['self_color']) ? 'an' : 'aus'), 'info', $me);
            return 'Gespeichert.';
        case 'rl_stepup':
            $back($rid, 'members');
            if (!roles_is_owner($me)) throw new InvalidArgumentException('Nur die Besitzerin bestätigt für SuperAdmin.');
            return sv_stepup($me, (string)($in['password'] ?? ''), (string)($in['code'] ?? ''), !empty($in['wa_ok']), 'superadmin');   // 🛡 Besitzerin 2026-12-19: echte 2FA Pflicht – GhostVPN ersetzt den Code hier nie
        case 'tf_role':   // 🔐 2FA-Hebel je Rolle – nur die Besitzerin, frisch bestätigt; Senken mit Geräte-Freigabe (inc/core/twofa.php)
            $_POST['back_q'] = 'role=' . $rid;
            return twofa_request($me, 'rolle ' . $rid . ' ' . preg_replace('/[^a-z]/', '', (string)($in['mode'] ?? '')));
        case 'tf_perms':   // 🔐 Rechte-Liste: Hinzufügen sofort, Entfernen = Schutz sinkt (eigene Anfrage)
            $_POST['back_q'] = 'twofa=1';
            $want = array_values(array_intersect(array_keys(PERMISSIONS), array_map('strval', (array)($in['perms'] ?? []))));
            $cur = twofa_perms();
            $add = array_values(array_diff($want, $cur)); $del = array_values(array_diff($cur, $want));
            if (!$add && !$del) return 'Rechte-Liste unverändert.';
            $out = [];
            if ($add) $out[] = twofa_request($me, 'rechte-dazu ' . implode(',', $add));
            if ($del) $out[] = twofa_request($me, 'rechte-weg ' . implode(',', $del));
            return implode(' ', $out);
        case 'tf_idle':   // 🔒 Sperre nach Leerlauf (Minuten; länger = Schutz sinkt)
            $_POST['back_q'] = 'twofa=1';
            return twofa_request($me, 'leerlauf ' . (int)($in['min'] ?? 0));
        case 'tf_lock':   // 🔒 Bereich der Sperre: ganze Seite (Schutz steigt) oder nur Admin-Zentrale (Schutz sinkt → Geräte-Freigabe)
            $_POST['back_q'] = 'twofa=1';
            return twofa_request($me, 'sperre ' . (($in['scope'] ?? '') === 'seite' ? 'seite' : 'zentrale'));
        case 'rl_preview':
            $r = role_row($rid);
            if (!$r) throw new InvalidArgumentException('Rolle nicht gefunden.');
            if (($why = roles_preview_why($me, $r)) !== '') { if (role_kind($r) === 'gast') throw new InvalidArgumentException($why); roles_deny($me, 'Ansicht als „' . $r['name'] . '“', $why); }
            $_SESSION['auth']['preview'] = $rid;
            audit('Ansicht als Rolle', $r['name'], 'info', $me);
            header('Location: dashboard.php');
            exit;
    }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

// ---------------------------------------------------------------- Darstellung

function rl_form(string $act, string $inner, array $hidden = [], string $cls = '', string $extra = ''): string {
    $h = '<form method="POST" action="admin.php?tab=roles" class="' . e($cls) . '"' . $extra . '><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="' . e($act) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return $h . $inner . '</form>';
}

/** Rollen-Chips eines Kontos (Bereich „Benutzer“): höchste zuerst, × entfernen, ＋ nur vergebbare Rollen */
function admin_roles_chips(array $me, array $target, array $rows, bool $manage): string {
    $h = '<div class="rl-chips" role="list" aria-label="Rollen von ' . e(user_label($target)) . '">';
    if ((int)$target['id'] === roles_owner_id()) $h .= '<span class="rl-badge rl-owner" role="listitem" title="Besitzerin der Webseite (keine Rolle)"><span aria-hidden="true">' . gn_ui('krone') . '</span> Besitzerin</span>';
    // RootAdmin (Server-Liste, nicht die Rolle „SuperAdmin“): gleiches Chip-Muster wie die Rollen, ohne ×
    if (function_exists('sv_is_superuser') && sv_is_superuser($target)) $h .= '<span class="rl-chip rl-chip-root" role="listitem" style="--rc: #5ec8ff;" title="RootAdmin – Server-Admin in allen Diensten (ghostnode rootadmin)"><span class="rl-dot" aria-hidden="true"></span><span aria-hidden="true">' . gn_ui('schluessel') . '</span><span>RootAdmin</span></span>';
    $def = roles_default_id();
    foreach ($rows as $r) {
        $k = role_kind($r);
        if ($k === 'trenner') continue;
        [$c] = roles_color_fix((string)$r['color']);
        $rm = $manage && $k !== 'verwaltet' && !((int)$target['id'] === roles_owner_id() && (int)$r['is_system']) && (int)$r['id'] !== $def && roles_manage_why($me, $r) === '' && ((int)$target['id'] === (int)$me['id'] || roles_user_why($me, $target) === '');
        $h .= '<span class="rl-chip" role="listitem" style="--rc: ' . e($c) . ';"' . ($k === 'verwaltet' ? ' title="Automatisch verwaltet"' : '') . '><span class="rl-dot" aria-hidden="true"></span>'
            . ($r['icon'] !== '' ? '<span aria-hidden="true">' . gn_sym((string)$r['icon']) . '</span>' : '') . '<span data-no-i18n>' . e($r['name']) . '</span>'
            . ($rm ? '<form method="POST" action="admin.php?tab=users"><input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="user_role_remove"><input type="hidden" name="user" value="' . (int)$target['id'] . '"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="rl-chip-x" aria-label="Rolle ' . e($r['name']) . ' entfernen" title="Entfernen">×</button></form>' : '')
            . '</span>';
    }
    if ($manage && empty($me['preview'])) {
        $opts = roles_assignable_for($me, $target, admin_roles_ctx());
        if ($opts) {
            $h .= '<details class="rl-add"><summary class="rl-add-btn" aria-label="Rolle hinzufügen" title="Rolle hinzufügen">＋</summary><div class="rl-pop" role="menu">';
            foreach ($opts as $r) {
                [$c] = roles_color_fix((string)$r['color']);
                $h .= '<form method="POST" action="admin.php?tab=users"><input type="hidden" name="tab" value="users"><input type="hidden" name="action" value="user_role_add"><input type="hidden" name="user" value="' . (int)$target['id'] . '"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
                    . '<button role="menuitem" data-no-i18n style="--rc: ' . e($c) . ';"><span class="rl-dot" aria-hidden="true"></span>' . ($r['icon'] !== '' ? '<span aria-hidden="true">' . gn_sym((string)$r['icon']) . '</span>' : '') . e($r['name']) . '</button></form>';
            }
            $h .= '</div></details>';
        }
    }
    return $h . '</div>';
}

/** Welche Rollen geben diesem Konto welches Recht? Recht => [Rollenname, …] (ohne Einzelrechte und ohne RootAdmin-Status) */
function admin_uperm_via(array $rows): array {
    $out = [];
    foreach ($rows as $r) {
        foreach (roles_perms_of([$r])[0] as $p) $out[$p][] = (string)$r['name'];   // ohne Konto = nur diese eine Rolle
    }
    return $out;
}

/**
 * Abschnitt „Einzelne Rechte“ beim Benutzer (Zentrale → Benutzer). Nur Darstellung – jede Regel prüft inc/core/userperms.php beim Absenden
 * noch einmal. Ohne Skripte bedienbar; assets/js/roles.js filtert nur die Auswahl.
 */
function admin_uperm_section(array $me, array $target): string {
    if (!can('roles.manage')) return '';   // Notiz und Vergebende sieht nur, wer Rollen verwalten darf – nicht jede Person mit der Benutzerliste
    $uid = (int)$target['id'];
    $all = uperm_rows($uid);
    $rows = array_values(array_filter($all, fn($r) => uperm_visible($me, (string)$r['permission'])));
    // unsichtbare Grauzonen-Rechte zählen auch nicht mit – sonst verriete die Zahl, dass es sie gibt
    $all = array_values(array_filter($all, fn($r) => uperm_visible($me, (string)$r['permission']) || !in_array((string)$r['permission'], roles_secret_perms(), true)));
    $hid = count($all) - count($rows);
    $via = admin_uperm_via((array)($target['roles'] ?? roles_user_rows($uid)));
    $manage = empty($me['preview']);
    $ctx = ['via' => 'web'];
    $hidden = '<input type="hidden" name="tab" value="users"><input type="hidden" name="back_user" value="' . $uid . '"><input type="hidden" name="user" value="' . $uid . '">';
    $title = fn(string $p) => ROLE_PERM_TITLES[$p] ?? $p;
    $h = '<section class="panel sz-xl up-card" id="einzelrechte" aria-labelledby="upTitle"><div class="panel-title"><span id="upTitle">// Einzelne Rechte (' . count($all) . ')</span></div>';
    $h .= '<p class="rl-note">Zusätzlich zu den Rollen dieses Kontos. Einzelne Rechte geben nur dazu, nehmen nie etwas weg und ändern den Rang nicht.</p>';
    if (roles_is_real_owner($target) || roles_is_superuser($target)) $h .= '<p class="rl-note">Dieses Konto hat ohnehin alle Rechte.</p>';
    if ($hid) $h .= '<p class="muted small"><span>Weitere Rechte, die du nicht verwalten kannst:</span> <b>' . $hid . '</b></p>';
    if (!$all) $h .= '<p class="muted small">Keine einzelnen Rechte.</p>';
    // Grauzone: eigener Block nur für die Besitzerin – alle anderen sehen davon nichts (uperm_visible)
    $grau = roles_is_real_owner($me);
    $greyRows = array_values(array_filter($rows, fn($r) => in_array((string)$r['permission'], ROLE_GREY_PERMS, true)));
    usort($greyRows, fn($a, $b) => array_search($a['permission'], ROLE_GREY_PERMS, true) <=> array_search($b['permission'], ROLE_GREY_PERMS, true));
    $plainRows = array_values(array_filter($rows, fn($r) => !in_array((string)$r['permission'], ROLE_GREY_PERMS, true)));
    $member = in_array(ROLE_GREY_GROUP, array_column($rows, 'permission'), true);
    $has2fa = uperm_has_2fa($uid);
    $list = function (array $rows) use ($me, $target, $via, $manage, $ctx, $hidden, $title, $has2fa, $member): string {
        $h = '<ul class="up-list">';
        foreach ($rows as $r) {
            $p = (string)$r['permission'];
            $by = (string)($r['granter_name'] ?: $r['granter'] ?: 'gelöschtes Konto');
            $h .= '<li><div class="up-main"><b>' . e($title($p)) . '</b><small>' . e(PERMISSIONS[$p][0]) . '</small>'
                . '<small class="up-meta">von <span data-no-i18n>' . e($by) . '</span> · seit ' . e(date('d.m.Y H:i', (int)$r['created'])) . ' · '
                . ($r['expires'] === null ? 'unbefristet' : 'bis ' . e(date('d.m.Y H:i', (int)$r['expires']))) . '</small>'
                . (uperm_needs_2fa($p) && !$has2fa ? '<small class="up-why">Wirkt erst, wenn das Konto Zwei-Faktor eingerichtet hat.</small>' : '')
                . ($p !== ROLE_GREY_GROUP && in_array($p, ROLE_GREY_PERMS, true) && !$member && !roles_is_real_owner($target) ? '<small class="up-why">wirkt erst mit Grauzonen-Gruppe</small>' : '')
                . ($r['note'] !== '' ? '<small class="up-note" data-no-i18n>' . e($r['note']) . '</small>' : '')
                . (isset($via[$p]) ? '<small class="up-via">auch über Rolle <span data-no-i18n>' . e(implode(', ', $via[$p])) . '</span></small>' : '') . '</div>';
            $why = $manage ? uperm_base_why($me, $target, $p, $ctx) : '';
            if ($manage && $why === '') $h .= '<form method="POST" action="admin.php?tab=users" data-confirm="Einzelnes Recht entfernen?">' . $hidden . '<input type="hidden" name="action" value="up_remove"><input type="hidden" name="perm" value="' . e($p) . '"><button class="btn btn-sm" aria-label="' . e($title($p)) . ' entfernen">Entfernen</button></form>';
            elseif ($manage) $h .= '<small class="up-why">' . e($why) . '</small>';
            $h .= '</li>';
        }
        return $h . '</ul>';
    };
    if ($plainRows) $h .= $list($plainRows);
    // Grauzonen-Rechte stehen nicht im allgemeinen Protokoll – ihr Verlauf nur für die Besitzerin
    if (roles_is_real_owner($me) && ($log = array_slice(array_values(array_filter(uperm_grey_log(), fn($x) => ($x['wen'] ?? '') === '@' . $target['username'])), 0, 20))) {
        $h .= '<details class="up-add"><summary class="btn btn-sm">Verlauf (nur für dich)</summary><ul class="up-list">';
        foreach ($log as $x) $h .= '<li><div class="up-main"><b>' . e((string)$x['was']) . '</b><small data-no-i18n>' . e(date('d.m.Y H:i', (int)$x['at']) . ' · ' . $x['von'] . ' · ' . $x['detail']) . '</small></div></li>';
        $h .= '</ul></details>';
    }
    // hinzufügen: nur wenn für dieses Konto überhaupt erlaubt (ein harmloses Recht als Probe für die Konto-Regeln)
    $blocked = '';
    if ($manage) {
        if ($uid === (int)$me['id'] && !roles_is_owner($me)) $blocked = 'Die eigenen Rechte ändert man nicht selbst.';
        elseif ($uid !== (int)$me['id']) $blocked = roles_user_why($me, $target);
    }
    if ($blocked !== '') $h .= '<p class="rl-note">' . e($blocked) . '</p>';
    // hinzufügen: ein Formular für die übrigen Rechte, eines für die Grauzone (nur Besitzerin)
    $addForm = function (bool $grey) use ($me, $target, $rows, $via, $ctx, $hidden, $title): string {
        $h = '';
        $have = array_flip(array_column($rows, 'permission'));
        $groups = [];
        foreach (PERMISSIONS as $p => [$label]) if (uperm_grantable($p) && uperm_visible($me, $p) && in_array($p, ROLE_GREY_PERMS, true) === $grey) $groups[$grey ? 'grau' : perm_meta($p)[0]][$p] = $label;
        if ($grey) uksort($groups['grau'], fn($a, $b) => array_search($a, ROLE_GREY_PERMS, true) <=> array_search($b, ROLE_GREY_PERMS, true));
        $h .= '<details class="up-add"><summary class="btn btn-sm">' . ($grey ? 'Grauzonen-Recht hinzufügen' : 'Recht hinzufügen') . '</summary><form method="POST" action="admin.php?tab=users" class="up-form">' . $hidden . '<input type="hidden" name="action" value="up_add">';
        $h .= '<div class="up-opts"><label>Ablauf<select name="until">';
        foreach (UPERM_UNTIL as $k => $l) $h .= '<option value="' . e((string)$k) . '">' . e($l) . '</option>';
        $h .= '</select></label><label>Datum (bei „bis zum Datum“)<input type="date" name="date" min="' . e(date('Y-m-d')) . '"></label>'
            . '<label class="up-grow">Notiz (sieht auch die Person in ihrem Datenexport)<input type="text" name="note" maxlength="' . UPERM_NOTE_MAX . '"></label></div>';
        if (!$grey) $h .= '<label class="rl-search"><span class="sr-only">Berechtigungen suchen</span><input type="search" placeholder="Berechtigungen suchen …" data-up-search aria-label="Berechtigungen suchen"></label>';
        foreach ($grey ? ['grau' => 'Grauzone'] : PERMISSION_CATEGORIES as $g => $glabel) {
            if (empty($groups[$g])) continue;
            $h .= '<details class="rl-pg up-pg"' . ($grey ? ' open' : '') . '><summary class="rl-pg-h"><h3>' . e($glabel) . '</h3></summary>';
            foreach ($groups[$g] as $p => $label) {
                $why = isset($have[$p]) ? 'schon einzeln vergeben' : (isset($via[$p]) ? '' : uperm_base_why($me, $target, $p, $ctx));
                $role = isset($via[$p]) ? implode(', ', $via[$p]) : '';
                $off = $why !== '' || $role !== '';
                $limit = $off ? null : uperm_actor_limit($me, $p);
                $pid = 'up_' . str_replace('.', '_', $p);
                $h .= '<label class="up-perm' . ($off ? ' is-off' : '') . '" for="' . $pid . '" data-q="' . e(mb_strtolower($title($p) . ' ' . $label . ' ' . $p)) . '">'
                    . '<input type="radio" id="' . $pid . '" name="perm" value="' . e($p) . '" required' . ($off ? ' disabled' : '') . '>'
                    . '<span class="rl-ptext"><b>' . e($title($p)) . '</b><small>' . e($label) . '</small>'
                    . ($role !== '' ? '<small class="up-via">über Rolle <span data-no-i18n>' . e($role) . '</span></small>' : '')
                    . ($why !== '' ? '<small class="up-why">' . e($why) . '</small>' : '')
                    . ($limit !== null ? '<small class="up-why">Höchstens bis ' . e(date('d.m.Y H:i', $limit)) . ' – so lange hast du es selbst.</small>' : '') . '</span></label>';
            }
            $h .= '</details>';
        }
        $h .= '<button class="btn btn-sm btn-gold">Recht geben</button></form></details>';
        return $h;
    };
    if ($grau) {
        $h .= '<div class="up-grau"><h3>Grauzone</h3><p class="rl-note">Nur du siehst diesen Block. Für andere wirkt ein Grauzonen-Werkzeug nur als Einzelrecht UND mit der Grauzonen-Gruppe. '
            . 'Austritt oder Ablauf der Gruppe schaltet alle Werkzeuge sofort ab; die Rechte bleiben gespeichert und gelten wieder, sobald die Person zurück in der Gruppe ist.</p>';
        if (roles_is_real_owner($target)) $h .= '<p class="rl-note">Du brauchst weder Gruppe noch Einzelrecht.</p>';
        else $h .= '<p class="' . ($member ? 'rl-note' : 'rl-note up-why') . '">' . ($member ? 'Mitglied der Grauzonen-Gruppe.' : 'Nicht in der Grauzonen-Gruppe.') . '</p>';
        if ($greyRows) $h .= $list($greyRows);
        if ($manage && $blocked === '') $h .= $addForm(true);
        if ($waiting = uperm_grey_waiting()) {
            $h .= '<details class="up-add"><summary class="btn btn-sm">Freigaben ohne Gruppe (' . count($waiting) . ')</summary><p class="rl-note">Diese Werkzeuge wirken derzeit nicht.</p><ul class="up-list">';
            foreach ($waiting as $wid => $ps) {
                $w = user_load((int)$wid);
                if ($w) $h .= '<li><div class="up-main"><a href="admin.php?tab=users&amp;user=' . (int)$wid . '#einzelrechte" data-no-i18n>@' . e($w['username']) . '</a><small>' . e(implode(', ', array_map($title, $ps))) . '</small></div></li>';
            }
            $h .= '</ul></details>';
        }
        $h .= '</div>';
    }
    if ($blocked === '' && $manage) $h .= $addForm(false);
    $h .= '<details class="up-help"><summary>Hilfe: einzelne Rechte</summary><ul>'
        . '<li>Für Ausnahmen: eine Person braucht ein Recht, ohne dass alle mit ihrer Rolle es bekommen sollen.</li>'
        . '<li>Vergeben kann, wer Rollen verwalten darf – nur Rechte, die man selbst hat, nur an Konten unter dem eigenen Rang und nie an sich selbst.</li>'
        . '<li>Mit Ablauf endet das Recht von selbst zum genannten Zeitpunkt. Entfernen wirkt sofort, die Person muss sich dann neu anmelden.</li>'
        . '<li>Verwaltungs-Rechte verlangen eine Zwei-Faktor-Anmeldung, auch wenn nur ein einzelnes Recht vergeben ist.</li>'
        . (uperm_visible($me, 'nsfw.view') ? '<li>18+-Rechte wirken nur zusätzlich zur Altersprüfung; „Verified 18+“ lässt sich hier nicht vergeben.</li>' : '')
        . '<li>Rechte für Datenbank und Backup-Download nur Personen geben, denen du dauerhaft vertraust: Wer die Datenbank ändern kann, kann auch einen Ablauf umgehen.</li>'
        . '<li>In „Ansicht als Rolle“ zählen einzelne Rechte nicht. Jede Änderung steht im Protokoll.</li></ul></details>';
    return $h . '</section>';
}

/** Rollen-Seite (eine XL-Karte mit zwei Bereichen) */
function admin_roles_view(array $me): void {
    $roles = roles_all();
    $counts = roles_member_counts();
    $selP = isset(ROLE_PSEUDO[(string)($_GET['role'] ?? '')]) && empty($me['preview']) ? (string)$_GET['role'] : '';
    $sel = (int)($_GET['role'] ?? 0);
    $cur = null; foreach ($roles as $r) if ((int)$r['id'] === $sel) $cur = $r;
    $rt = in_array($_GET['rt'] ?? '', ['display', 'perms', 'access', 'links', 'members'], true) ? (string)$_GET['rt'] : 'display';
    $rank = roles_rank($me);
    $def = roles_default_id();
    $owner = roles_is_owner($me);

    echo '<div class="gna-grid nx-masonry"><section class="panel sz-xl rl-card" aria-label="Rollen bearbeiten">';
    echo '<div class="rl-split' . ($cur || $selP !== '' ? ' has-sel' : '') . '">';

    // ---------- links: Liste
    echo '<div class="rl-list" aria-label="Rollen in Rangfolge">';
    echo '<div class="rl-list-head"><a class="btn btn-sm" href="admin.php?tab=users">← Zurück</a>'
        . rl_form('rl_create', '<button class="btn btn-sm">＋ Rolle erstellen</button>') . '</div>';
    echo '<label class="rl-search"><span class="sr-only">Rollen suchen</span><input type="search" placeholder="Rollen suchen …" data-rl-filter="#rlRoles" aria-label="Rollen suchen"></label>';
    echo '<p class="rl-hint muted small">Höher = mehr Macht. Du kannst nur Rollen unter deiner höchsten Rolle ändern' . ($owner ? ' – als Besitzerin stehst du über allen' : '') . '.</p>';
    echo '<form method="POST" action="admin.php?tab=roles" id="rlOrder" hidden><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="rl_reorder"><input type="hidden" name="id" value="' . (int)$sel . '"></form>';
    echo '<ol class="rl-roles" id="rlRoles">';
    foreach (ROLE_PSEUDO as $pk => $_d) {   // 👑 Besitzerin und 🗝️ RootAdmin: feste Ränge ganz oben (nur Optik)
        [$pn, $pc, $pi] = roles_pseudo_style($pk);
        echo '<li class="rl-item' . ($selP === $pk ? ' is-sel' : '') . '" data-id="' . e($pk) . '" data-q="' . e(mb_strtolower($pn)) . '" style="--rc: ' . e($pc) . ';"><span class="rl-grip" aria-hidden="true"></span>'
            . '<a class="rl-link" href="admin.php?tab=roles&amp;role=' . $pk . '"' . ($selP === $pk ? ' aria-current="true"' : '') . '><span class="rl-dot" aria-hidden="true"></span><span class="rl-ic" aria-hidden="true">' . gn_sym((string)$pi) . '</span><span data-no-i18n>' . e($pn) . '</span>'
            . '<span class="rl-cnt" title="Mitglieder">' . count(roles_pseudo_members($pk)) . '</span><span class="rl-tag" title="Fester Rang – nur Optik änderbar">fest</span></a></li>';
    }
    foreach ($roles as $r) {
        $k = role_kind($r); $id = (int)$r['id'];
        $can = roles_manage_why($me, $r) === '';
        $mov = $can && !role_is_fixed($r) && !role_is_super($r);
        [$c] = roles_color_fix((string)$r['color']);
        $lock = !$can ? '<span class="rl-lock" title="Über deinem Rang – nur ansehen" aria-label="gesperrt">' . gn_ui('schloss') . '</span>' : '';
        $label = $k === 'trenner' ? '<span class="rl-sep-t" data-no-i18n>' . e($r['name']) . '</span>' : '<span class="rl-dot" aria-hidden="true"></span>' . ($r['icon'] !== '' ? '<span class="rl-ic" aria-hidden="true">' . gn_sym((string)$r['icon']) . '</span>' : '') . '<span class="rl-nm" data-no-i18n>' . e($r['name']) . '</span>';
        echo '<li class="rl-item' . ($k === 'trenner' ? ' rl-sep' : '') . ($id === $sel ? ' is-sel' : '') . '" data-id="' . $id . '" data-q="' . e(mb_strtolower($r['name'])) . '"' . ($mov ? ' draggable="true" data-movable="1"' : '') . ' style="--rc: ' . e($c) . ';">'
            . '<span class="rl-grip" aria-hidden="true">' . ($mov ? '⠿' : '') . '</span>'
            . '<a class="rl-link" href="admin.php?tab=roles&amp;role=' . $id . '"' . ($id === $sel ? ' aria-current="true"' : '') . '>' . $label
            . ($k !== 'trenner' ? '<span class="rl-cnt" title="Mitglieder">' . ($counts[$id] ?? 0) . '</span>' : '') . $lock
            . ($k === 'verwaltet' ? '<span class="rl-tag" title="Automatisch verwaltet">' . gn_ui('zahnrad') . '</span>' : '') . ($id === $def ? '<span class="rl-tag" title="Standardrolle">Standard</span>' : '') . ($k === 'gast' ? '<span class="rl-tag" title="Besucher ohne Konto">ohne Konto</span>' : '') . '</a>';
        if ($mov) echo '<span class="rl-mv">'
            . rl_form('rl_move', '<button class="rl-mvb" aria-label="' . e($r['name']) . ' nach oben" title="Nach oben">↑</button>', ['id' => $id, 'dir' => -1, 'sel' => $sel])
            . rl_form('rl_move', '<button class="rl-mvb" aria-label="' . e($r['name']) . ' nach unten" title="Nach unten">↓</button>', ['id' => $id, 'dir' => 1, 'sel' => $sel]) . '</span>';
        echo '</li>';
    }
    echo '</ol>';
    if (roles_actor_all($me)) echo rl_form('rl_settings', '<label class="rl-switch"><input type="checkbox" role="switch" name="self_color" value="1"' . (roles_self_color_on() ? ' checked' : '') . '><span class="rl-sw" aria-hidden="true"></span><span>Mitglieder dürfen eine Farbrolle im Profil selbst wählen</span></label><button class="btn btn-sm">Speichern</button>', [], 'rl-settings');
    echo '</div>';

    // ---------- rechts: Bearbeiten
    echo '<div class="rl-detail">';
    if ($selP !== '') {
        admin_roles_pseudo_detail($me, $selP);
    } elseif (!$cur) {
        echo '<div class="rl-empty"><p class="rl-empty-ic" aria-hidden="true">' . gn_ui('schild') . '</p><p>Wähle links eine Rolle aus, um sie zu bearbeiten.</p><p class="muted small">Mehrere Rollen je Konto: Rechte zählen zusammen, Farbe und Rang kommen von der höchsten Rolle.</p></div>';
    } else {
        admin_roles_detail($me, $cur, $roles, $counts, $rt, $owner, $def);
    }
    echo '</div></div></section>';
    echo admin_twofa_card($me);
    echo '</div>';
}

/**
 * 🔐 Karte „2FA-Hebel“ (inc/core/twofa.php): Stufe je Rolle, Rechte-Liste, fester Boden. Ändern nur die Besitzerin (frisch bestätigt);
 * alle anderen sehen den Stand nur an.
 */
function admin_twofa_card(array $me): string {
    $owner = roles_is_owner($me);
    $fresh = $owner && twofa_fresh_ok($me);   // 🔐 2026-12-19: 2FA-Anmeldung genügt (keine erneute Abfrage)
    $ro = !$owner || !$fresh;
    $h = '<section class="panel sz-xl tf-card" id="twofa" aria-labelledby="tfTitle"><div class="panel-title"><span id="tfTitle">// ' . gn_img('sicherheit', 22) . ' 2FA-Hebel</span>'
        . '<span class="muted small">' . ($owner ? ($fresh ? '● 2FA-Anmeldung' : '● gesperrt – mit 2FA neu anmelden') : 'nur ansehen – stellt nur die Besitzerin bzw. RootAdmin') . '</span></div>';
    $h .= '<p class="rl-note">Je Rolle, wie streng Zwei-Faktor gilt. Für ein Konto zählt die <b>strengste</b> seiner Rollen. Wer 2FA eingerichtet hat, wird beim Anmelden weiter danach gefragt.</p><ul class="tf-modes">';
    foreach (TWOFA_MODES as $mk => [$ml, $md]) $h .= '<li><b>' . e($ml) . '</b> – ' . e($md) . '</li>';
    $h .= '</ul>';
    if ($owner && !$fresh) {
        $h .= '<p class="rl-note tf-step">' . sv_stepup_fields($me) . '</p>';   // 🔐 2026-12-19: nur Hinweis, kein Passwort-/Code-Formular
    }
    $map = twofa_role_map();
    $h .= '<div class="tf-table" role="table" aria-label="2FA-Pflicht je Rolle"><div class="tf-row tf-head" role="row"><span role="columnheader">Rolle</span><span role="columnheader">2FA-Pflicht</span></div>';
    foreach (roles_all() as $r) {
        $k = role_kind($r);
        if ($k === 'trenner' || $k === 'farbe' || $k === 'gast') continue;   // 👤 Gast hat kein Konto – keine Anmeldung, keine 2FA
        $id = (int)$r['id']; $lv = twofa_role_level($r);
        [$c] = roles_color_fix((string)$r['color']);
        $h .= '<div class="tf-row" role="row"><span role="cell" class="tf-rn" style="--rc: ' . e($c) . ';"><span class="rl-dot" aria-hidden="true"></span><span data-no-i18n>' . e($r['name']) . '</span>'
            . (isset($map[$id]) ? '' : ' <small class="muted">(Standard)</small>') . '</span><span role="cell">';
        if ($ro) $h .= '<b>' . e(TWOFA_MODES[$lv][0]) . '</b>';
        else {
            $h .= '<form method="POST" action="admin.php?tab=roles#twofa" class="tf-f"><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="tf_role"><input type="hidden" name="id" value="' . $id . '">'
                . '<label class="sr-only" for="tf' . $id . '">2FA-Pflicht für ' . e($r['name']) . '</label><select id="tf' . $id . '" name="mode">';
            foreach (TWOFA_MODES as $mk => [$ml]) $h .= '<option value="' . e($mk) . '"' . ($mk === $lv ? ' selected' : '') . '>' . e($ml) . '</option>';
            $h .= '</select><button class="btn btn-sm">Speichern</button></form>';
        }
        $h .= '</span></div>';
    }
    $h .= '</div>';
    // Rechte-Liste
    $tp = array_values(array_filter(twofa_perms(), fn($p) => uperm_visible($me, $p)));
    $h .= '<h3 class="tf-h">Rechte, die immer 2FA brauchen</h3><p class="rl-note">Änderungen mit diesen Rechten gehen nur mit einer Anmeldung, die einen zweiten Faktor bewiesen hat – egal welche Rolle.</p>';
    if ($ro) {
        $h .= '<ul class="tf-perms">' . ($tp ? implode('', array_map(fn($p) => '<li>' . e(ROLE_PERM_TITLES[$p] ?? $p) . ' <code>' . e($p) . '</code></li>', $tp)) : '<li class="muted">keine</li>') . '</ul>';
    } else {
        $h .= '<form method="POST" action="admin.php?tab=roles#twofa" class="tf-pf"><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="tf_perms"><div class="tf-perms-grid">';
        foreach (PERMISSIONS as $pk => [$pl]) {
            if (in_array($pk, roles_single_only(), true)) continue;
            $pid = 'tfp_' . str_replace('.', '_', $pk);
            $h .= '<label class="tf-pc" for="' . $pid . '"><input type="checkbox" id="' . $pid . '" name="perms[]" value="' . e($pk) . '"' . (in_array($pk, $tp, true) ? ' checked' : '') . '> <span>' . e(ROLE_PERM_TITLES[$pk] ?? $pk) . '</span></label>';
        }
        $h .= '</div><button class="btn btn-sm">Rechte-Liste speichern</button></form>';
    }
    // 🔒 Sperre nach Leerlauf (inc/core/twofa_lock.php): sperrt statt abzumelden; Passkey-Stufe: danach neue Bestätigung mit UV
    $idle = twofa_pk_idle(); $site = twofa_lock_site();
    $h .= '<h3 class="tf-h">' . gn_img('sicherheit', 22) . ' Sperre nach Leerlauf (kein Abmelden)</h3><p class="rl-note">Für die Besitzerin, Konten mit Admin-Zugang und die Stufe „Nur Passkey/Schlüssel“: nach dieser Zeit ohne Aktivität wird die Sitzung <b>gesperrt</b> – die Seite bleibt mit allen Eingaben stehen. Entsperren mit Passkey/Windows Hello oder (wenn die Stufe es erlaubt) Passwort + Code. Abmelden und der Not-Aus gehen immer.</p>';
    if ($ro) $h .= '<p class="rl-note"><b>' . $idle . ' Minuten</b> · ' . ($site ? 'ganze angemeldete Seite' : 'nur Admin-Zentrale') . '</p>';
    else {
        $h .= '<form method="POST" action="admin.php?tab=roles#twofa" class="tf-f"><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="tf_idle"><label class="sr-only" for="tfIdle">Minuten</label><select id="tfIdle" name="min">';
        foreach ([5, 10, 15, 30, 45, 60, 90, 120] as $mi) $h .= '<option value="' . $mi . '"' . ($mi === $idle ? ' selected' : '') . '>' . $mi . ' Minuten ohne Aktivität</option>';
        $h .= '</select><button class="btn btn-sm">Speichern</button></form>';
        $h .= '<form method="POST" action="admin.php?tab=roles#twofa" class="tf-f"><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="tf_lock"><label class="sr-only" for="tfLock">Bereich</label><select id="tfLock" name="scope">'
            . '<option value="zentrale"' . ($site ? '' : ' selected') . '>nur Admin-Zentrale</option><option value="seite"' . ($site ? ' selected' : '') . '>ganze angemeldete Seite</option></select><button class="btn btn-sm">Speichern</button></form>';
    }
    $h .= '<p class="rl-note">„Nur Passkey/Schlüssel“ einschalten geht für eine eigene Rolle nur mit mindestens einem eingetragenen Passkey (besser zwei). Notfall nur als root: <code>ghostnode login 2fa-hebel-zuruecksetzen</code>.</p>';
    $h .= '<p class="rl-note">Schutz <b>senken</b> (niedrigere Stufe, Recht aus der Liste nehmen) braucht zusätzlich die Freigabe auf deinem Gerät (Admin-App), sobald ein Freigabe-Gerät eingetragen ist. Erhöhen gilt sofort. Alles steht im Audit-Log.</p>';
    // fester Boden
    $h .= '<h3 class="tf-h">' . gn_img('baukasten', 22) . ' Fester Boden – kein Hebel senkt ihn</h3><p class="rl-note">Hier gilt immer eine frische Bestätigung mit Passwort und zweitem Faktor (Code oder Passkey) – auch nach einer Anmeldung ohne 2FA. Auf Stufe „Nur Passkey/Schlüssel“ zählt dabei nur ein Passkey mit PIN/Biometrie, kein App-Code. Ohne eingerichteten zweiten Faktor bleiben diese Bereiche im Web gesperrt.</p><ul class="tf-floor">';
    foreach (TWOFA_HARD_FLOOR as $fl => $where) $h .= '<li><b>' . e($fl) . '</b><small>' . e($where) . '</small></li>';
    return $h . '</ul></section>';
}

/**
 * 🔐 Passkey-Tor der Admin-Zentrale (Stufe „passkey“): eigene, schlichte Seite. $kind = 'gate' (bestätigen) | 'setup' (erst Passkey einrichten).
 * Bestätigen: assets/js/webauthn.js (data-wa-prove) → webauthn.php?a=stepup_* fordert hier userVerification = required und vermerkt die
 * Bestätigung (twofa_pk_mark); „Weiter“ lädt die Zentrale neu.
 */
function admin_twofa_gate_page(array $me, string $kind): void {
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    $av = sec_available(user_load((int)$me['id']) ?: $me);
    $v = fn(string $f) => (int)@filemtime(APP_ROOT . '/' . $f);
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex, nofollow">'
        . '<title>Admin-Zentrale – ' . e(['setup2fa' => '2FA einrichten', 'relogin' => 'neu anmelden', 'vpn' => 'GhostVPN'][$kind] ?? 'Passkey bestätigen') . '</title><link rel="stylesheet" href="assets/css/hig.css?v=' . $v('assets/css/hig.css') . '"><link rel="stylesheet" href="assets/css/admin.css?v=' . $v('assets/css/admin.css') . '">'
        . '<link rel="stylesheet" href="assets/css/roles.css?v=' . $v('assets/css/roles.css') . '"></head><body class="tf-gate-body"><main class="tf-gate" aria-labelledby="tfgT"><div class="panel">'
        . '<div class="panel-title"><span id="tfgT">// ' . gn_img('sicherheit', 22) . ' Admin-Zentrale</span><span class="muted small">' . e(user_label($me)) . '</span></div>';
    if ($kind === 'setup2fa') {
        echo '<p>Die Zentrale öffnet sich nur mit einer <b>Zwei-Faktor-Anmeldung</b> (Besitzerin 2026-12-19). Dein Konto hat noch keinen zweiten Faktor.</p>'
            . '<p>Richte unter „Mein Konto“ eine Authenticator-App, einen Passkey oder einen Sicherheitsschlüssel ein – danach fragt die Zentrale nichts mehr extra ab.</p>'
            . '<p class="tf-gate-act"><a class="btn btn-gold" href="admin.php?tab=account#tfa">2FA einrichten</a></p>';
    } elseif ($kind === 'relogin') {
        echo '<p>Diese Anmeldung lief <b>ohne zweiten Faktor</b>. Die Zentrale öffnet sich nur mit einer Zwei-Faktor-Anmeldung – bitte abmelden und mit 2FA (Code, Passkey oder Sicherheitsschlüssel) neu anmelden.</p>';
        if (twofa_level(user_load((int)$me['id']) ?: $me) === 'passkey') echo '<p class="muted small">Ein Notfall-Code (Wiederherstellungscode) öffnet die Zentrale auf dieser Stufe nicht. Passkey verloren? Ein Admin kann die Zwei-Faktor-Anmeldung zurücksetzen; die Besitzerin nutzt auf dem Server <code>ghostnode login 2fa-hebel-zuruecksetzen</code>.</p>';
    } elseif ($kind === 'vpn') {
        echo '<p>Für dich gilt gerade die <b>GhostVPN-Pflicht</b>: die Zentrale öffnet sich nur über dein eigenes GhostVPN-Gerät. Verbinde es und lade die Seite neu.</p>'
            . '<p class="muted small">' . e(function_exists('vpn_wall_why') ? vpn_wall_why($me) : '') . '</p>';
    } elseif ($kind === 'setup') {
        echo '<p>Für dein Konto gilt die 2FA-Stufe <b>„Nur Passkey/Schlüssel“</b>: die Admin-Zentrale öffnet sich nur mit einem Passkey oder Sicherheitsschlüssel mit PIN oder Biometrie (z. B. Windows Hello).</p>'
            . '<p>Du hast noch keinen eingetragen. Richte ihn unter „Mein Konto“ ein – <b>am besten zwei</b> (z. B. Windows Hello und einen Stick), falls einer verloren geht.</p>'
            . '<p class="tf-gate-act"><a class="btn btn-gold" href="admin.php?tab=account#passkeys">Passkey einrichten</a></p>';
    } else {
        echo '<p>Bitte mit deinem <b>Passkey oder Sicherheitsschlüssel</b> bestätigen – mit PIN, Fingerabdruck oder Gesicht (z. B. Windows Hello). Code aus der App und Passwort allein reichen hier nicht.</p>'
            . '<p class="muted small">Ein Notfall-Code (Wiederherstellungscode) öffnet die Zentrale auf dieser Stufe nicht.</p>'
            . '<form method="GET" action="admin.php" class="tf-gate-act">';
        foreach (['tab', 'user', 'role'] as $k) if (isset($_GET[$k]) && is_scalar($_GET[$k])) echo '<input type="hidden" name="' . $k . '" value="' . e(mb_substr((string)$_GET[$k], 0, 60)) . '">';
        foreach (['passkey' => 'Mit Passkey bestätigen', 'key' => 'Mit Sicherheitsschlüssel bestätigen'] as $c => $l)
            if ($av[$c]) echo '<button type="button" class="btn" data-wa-need data-wa-prove="' . $c . '" hidden>' . e($l) . '</button> ';
        echo '<button class="btn btn-gold">Weiter zur Zentrale</button><p class="wa-status" data-wa-status role="status" aria-live="polite" hidden></p></form>'
            . '<p class="muted small" data-wa-unsupported hidden>Dieser Browser kann keine Passkeys – bitte einen aktuellen Browser nutzen.</p>'
            . '<p class="muted small">Gilt, bis die Sitzung nach ' . twofa_pk_idle() . ' Minuten ohne Aktivität gesperrt wird. Passkey verloren? Nur als root auf dem Server: <code>ghostnode login 2fa-hebel-zuruecksetzen</code>.</p>';
    }
    echo '<form method="POST" action="admin.php" class="tf-gate-out"><input type="hidden" name="action" value="logout"><button class="btn btn-sm">Abmelden</button></form>'
        . '</div></main><script src="assets/js/webauthn.js?v=' . $v('assets/js/webauthn.js') . '"></script></body></html>';
}

function admin_roles_detail(array $me, array $r, array $roles, array $counts, string $rt, bool $owner, int $def): void {
    $id = (int)$r['id']; $k = role_kind($r);
    $why = roles_manage_why($me, $r);
    $ro = $why !== '';
    $sys = (int)$r['is_system'] === 1;
    [$c, $fixed] = roles_color_fix((string)$r['color']);
    $n = $counts[$id] ?? 0;
    echo '<div class="rl-dhead"><a class="btn btn-sm rl-back" href="admin.php?tab=roles">← Rollen</a><h2 id="rlTitle">Rolle bearbeiten – <span style="--rc: ' . e($c) . ';" class="rl-hname" data-no-i18n>' . e($r['name']) . '</span></h2>';
    // „…“-Menü
    if (!$ro || $k !== 'trenner') {
        echo '<details class="rl-menu"><summary class="btn btn-sm" aria-label="Weitere Aktionen" title="Weitere Aktionen">…</summary><div class="rl-pop" role="menu">';
        if (!$ro && !$sys && $k !== 'verwaltet' && $k !== 'gast') echo rl_form('rl_dup', '<button role="menuitem">⧉ Duplizieren</button>', ['id' => $id]);
        if (!$ro && !$sys && in_array($k, ['normal', 'verwaltet', 'gast'], true) && ($k !== 'verwaltet' || $owner)) {
            $opt = '';
            foreach ($roles as $o) if ((int)$o['id'] !== $id && role_kind($o) !== 'trenner' && role_kind($o) !== 'farbe') $opt .= '<option value="' . (int)$o['id'] . '">' . e($o['name']) . '</option>';
            echo rl_form('rl_copyperms', '<label class="rl-mi">Rechte kopieren von … <select name="src" aria-label="Quell-Rolle">' . $opt . '</select></label><button role="menuitem">Übernehmen</button>', ['id' => $id], 'rl-copy');
        }
        if ($k !== 'gast' && (in_array($id, $me['role_ids'] ?? [], true) || !$ro)) echo rl_form('rl_preview', '<button role="menuitem">Ansicht als diese Rolle</button>', ['id' => $id]);
        if (!$ro && !$sys && $id !== $def && $k !== 'verwaltet' && $k !== 'gast')
            echo rl_form('rl_delete', '<label class="rl-mi rl-danger-l"><input type="checkbox" name="confirm" value="1" required> Wirklich löschen</label><button role="menuitem" class="rl-danger">Löschen</button>', ['id' => $id], 'rl-del', ' data-confirm="Rolle „' . e($r['name']) . '“ löschen?"');
        echo '</div></details>';
    }
    echo '<a class="btn btn-sm rl-close" href="admin.php?tab=roles&amp;role=0" data-rl-close aria-label="Schließen (Esc)" title="Schließen (Esc)">✕</a></div>';

    if ($k === 'gast') echo '<div class="rl-banner" role="note">Diese Rolle gilt für Besucher <b>ohne Konto</b> (nicht angemeldet). Sie hat keine Mitglieder, lässt sich keinem Konto geben und bekommt nur Rechte zum Ansehen – nie schreiben oder erstellen, nie Verwaltung, nie 18+. Gast-Zugang ist keine Registrierung: die stellst du je Dienst gesondert ein.</div>';
    if ($k !== 'trenner' && $k !== 'farbe' && $k !== 'gast') echo '<p class="rl-note tf-inline">2FA-Pflicht: <b>' . e(TWOFA_MODES[twofa_role_level($r)][0]) . '</b> · <a href="admin.php?tab=roles&amp;role=' . $id . '#twofa">2FA-Hebel</a></p>';
    if ($k === 'verwaltet') echo '<div class="rl-banner" role="note">Diese Rolle wird durch <b>' . e(ROLE_MANAGED[(string)$r['slug']][0] ?? 'eine Integration') . '</b> verwaltet – '
        . ((string)$r['slug'] === 'verified18' ? 'sie wird automatisch vergeben und entzogen – manuell nur durch die Besitzerin und RootAdmins über die manuelle 18+-Freigabe (auch für Konten ohne Nexus). Sie gibt selbst nie Zugang zum 18+-Bereich.' : 'sie wird automatisch vergeben und entzogen und lässt sich nicht von Hand zuweisen.') . '</div>';
    if ($ro) echo '<div class="rl-banner rl-banner-lock" role="note">' . gn_ui('schloss') . ' ' . e($why) . ' Du kannst sie nur ansehen.</div>';
    if (role_is_super($r)) echo '<div class="rl-banner rl-banner-gold" role="note">Geschützte Rolle: alle Rechte der Webseite, steht direkt unter der Besitzerin. Vergeben und entziehen nur die Besitzerin – mit Passwort + 2FA, nie über App, API oder Bot. Die Rolle „SuperAdmin“ ist nicht dasselbe wie ein RootAdmin des Servers (Liste per „ghostnode rootadmin“).</div>';

    $tabs = ['display' => 'Anzeige', 'perms' => 'Berechtigungen', 'access' => 'Zugang', 'links' => 'Verknüpfungen', 'members' => 'Mitglieder verwalten (' . $n . ')'];
    if ($k === 'trenner') unset($tabs['perms'], $tabs['access'], $tabs['members']);
    if ($k === 'farbe') unset($tabs['perms'], $tabs['access']);
    if ($k === 'gast') unset($tabs['members'], $tabs['links']);
    if (!isset($tabs[$rt])) $rt = 'display';
    echo '<div class="rl-tabs" role="tablist" aria-labelledby="rlTitle">';
    foreach ($tabs as $tk => $tl) echo '<a class="rl-tab" role="tab" id="rlt-' . $tk . '" href="admin.php?tab=roles&amp;role=' . $id . '&amp;rt=' . $tk . '" aria-controls="rlp-' . $tk . '" aria-selected="' . ($tk === $rt ? 'true' : 'false') . '" data-rl-tab="' . $tk . '"' . ($tk === $rt ? '' : ' tabindex="-1"') . '>' . e($tl) . '</a>';
    echo '</div>';

    // ---------- Formular (Anzeige + Berechtigungen; eine Speicherleiste)
    $dis = $ro ? ' disabled' : '';
    echo '<form method="POST" action="admin.php?tab=roles" id="rlForm" class="rl-form" data-rl-form><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="rl_save"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="rt" value="' . e($rt) . '" data-rl-rt>';
    // Anzeige
    echo '<div class="rl-pane" role="tabpanel" id="rlp-display" aria-labelledby="rlt-display"' . ($rt === 'display' ? '' : ' hidden') . '>';
    echo '<div class="rl-fields">';
    echo '<label class="field" for="rlName">Rollenname *</label><input id="rlName" name="name" maxlength="40" required value="' . e($r['name']) . '"' . ($dis ?: (($sys && !role_is_super($r)) || $k === 'gast' ? ' readonly' : '')) . '>';
    echo '<label class="field" for="rlColor">Rollenfarbe</label><div class="rl-colors"><input type="color" id="rlColor" name="color" value="' . e($c) . '" data-rl-color' . $dis . '>';
    foreach (['#38d5e6', '#f3c262', '#b9a2fb', '#7fd4a8', '#f9a8c9', '#f5b36b', '#8fb8ff', '#ff8a8a', '#a3d977', '#8696ab'] as $p)
        echo '<button type="button" class="rl-preset" style="--rc: ' . $p . ';" data-rl-preset="' . $p . '" aria-label="Farbe ' . $p . '" title="' . $p . '"' . $dis . '></button>';
    echo '</div><div class="rl-contrast" data-rl-contrast aria-live="polite"><span class="rl-prev" style="--rc: ' . e($c) . ';"><span class="rl-dot" aria-hidden="true"></span><b>' . e($r['name']) . '</b> · Beispieltext</span> <span class="rl-ratio">Kontrast ' . number_format(roles_contrast($c), 1, ',', '') . ':1</span>'
        . ($fixed ? ' <span class="rl-warn">' . gn_ui('warnung') . ' gespeicherte Farbe war zu dunkel – wird aufgehellt angezeigt</span>' : '') . '<span class="rl-warn" data-rl-warn hidden>' . gn_ui('warnung') . ' Zu wenig Kontrast – wird beim Speichern automatisch aufgehellt.</span></div>';
    echo '<label class="field" for="rlIcon">Rollensymbol (Emoji)</label><input id="rlIcon" name="icon" maxlength="8" value="' . e($r['icon']) . '" placeholder="optional" class="rl-icon-in"' . $dis . '>';
    echo '<label class="field" for="rlDesc">Beschreibung</label><input id="rlDesc" name="description" maxlength="200" value="' . e($r['description']) . '"' . $dis . '>';
    echo '<label class="rl-switch"><input type="checkbox" role="switch" name="hoist" value="1"' . ((int)$r['hoist'] ? ' checked' : '') . $dis . '><span class="rl-sw" aria-hidden="true"></span><span><b>Mitglieder getrennt anzeigen</b><small>Eigene Gruppe in Mitglieder- und Online-Listen.</small></span></label>';
    echo '<label class="rl-switch"><input type="checkbox" role="switch" name="mentionable" value="1"' . ((int)$r['mentionable'] ? ' checked' : '') . $dis . '><span class="rl-sw" aria-hidden="true"></span><span><b>Erwähnbar</b><small>Darf mit @Rolle erwähnt werden (gespeichert für Stellen mit Erwähnungen).</small></span></label>';
    echo '<fieldset class="rl-kind"><legend class="field">Art</legend>';
    $kindLock = $ro || role_is_fixed($r) || $k === 'verwaltet';
    foreach (['normal' => 'Normal – gibt Rechte', 'trenner' => 'Trenner – Zwischenzeile ohne Rechte', 'farbe' => 'Farbrolle – nur Farbe, keine Rechte'] + ($k === 'verwaltet' ? ['verwaltet' => 'Verwaltet – durch eine Integration'] : []) + ($k === 'gast' ? ['gast' => 'Gast – Besucher ohne Konto, nur ansehen'] : []) as $kk => $kl)
        echo '<label class="rl-radio"><input type="radio" name="kind" value="' . $kk . '"' . ($kk === $k ? ' checked' : '') . ($kindLock ? ' disabled' : '') . '> ' . e($kl) . '</label>';
    if ($kindLock) echo '<input type="hidden" name="kind" value="' . e($k) . '">';
    echo '</fieldset></div></div>';
    // Berechtigungen
    if (isset($tabs['perms'])) {
        $rp = role_permissions($id, $sys);
        $rolePerms = uperm_role_perms($me);
        $permEdit = !$ro && !$sys && ($k !== 'verwaltet' || $owner);
        $accKeys = roles_access_perms();
        echo '<div class="rl-pane" role="tabpanel" id="rlp-perms" aria-labelledby="rlt-perms"' . ($rt === 'perms' ? '' : ' hidden') . '>';
        if ($permEdit) echo '<input type="hidden" name="perms_present" value="1">';
        if ($sys) echo '<p class="rl-note">Systemrolle – hat immer alle Rechte (außer „18+ Darkroom“: das gibt nur die Besitzerin über eine eigene Rolle). RootAdmins (Server-Liste, nicht die Rolle „SuperAdmin“) haben immer alle Rechte – auch ohne Rolle.</p>';
        elseif ($k === 'verwaltet' && !$owner) echo '<p class="rl-note">Rechte verwalteter Rollen setzt nur die Besitzerin (Standard: keine).</p>';
        if ($k === 'gast') echo '<p class="rl-note">' . (roles_is_owner($me)
            ? 'Du kannst Gästen alles außer 18+ geben – wirksam wird für Besucher ohne Konto aber nur die Ansehen-Liste; alles andere wirkt erst mit Konto.'
            : 'Für Gäste stehen nur Rechte zum Ansehen zur Wahl (sichere Liste). Alles andere braucht ein Konto.') . '</p>';
        echo '<p class="rl-note">Dienste wie GhostChat, GhostPictures, GhostSocials, GhostCloud oder GhostServers stellst du im Reiter <a href="admin.php?tab=roles&amp;role=' . $id . '&amp;rt=access">Zugang</a> ein.</p>';
        echo '<label class="rl-search"><span class="sr-only">Berechtigungen suchen</span><input type="search" placeholder="Berechtigungen suchen …" data-rl-psearch aria-label="Berechtigungen suchen"></label>';
        $groups = []; foreach (PERMISSIONS as $pk => [$label, $g0]) { $g = perm_meta($pk)[0]; if (isset($accKeys[$pk]) || !uperm_visible($me, $pk) || in_array($pk, roles_single_only(), true)) continue;   // 18+-Rechte: nur für Personen, die sie haben oder vergeben können (gesetzte bleiben beim Speichern erhalten)
           
            if ($k === 'gast' && !roles_guest_hard_stop($pk) && !roles_guest_perm_ok($me, $pk)) { if (in_array($pk, $rp, true)) echo '<input type="hidden" name="perms[]" value="' . e($pk) . '">'; continue; }   // nicht schaltbar für dich: gespeichert → bleibt
            $groups[$g][$pk] = $label; }
        $first = true;
        foreach (PERMISSION_CATEGORIES as $g => $glabel) {
            if (empty($groups[$g])) continue;
            $perms = $groups[$g];
            $gid = 'rlg-' . $g;
            $onN = count(array_filter(array_keys($perms), fn($x) => in_array($x, $rp, true)));
            echo '<details class="rl-pg" aria-labelledby="' . $gid . '"' . ($first ? ' open' : '') . '><summary class="rl-pg-h"><h3 id="' . $gid . '">' . e($glabel) . '</h3><span class="rl-pg-n" data-rl-n="' . count($perms) . '">' . $onN . ' von ' . count($perms) . ' an</span></summary>' . ($permEdit ? '<div class="rl-pg-b"><button type="button" class="btn btn-sm" data-rl-clear>Berechtigungen löschen</button></div>' : '');
            $first = false;
            foreach ($perms as $pk => $label) {
                $has = in_array($pk, $rp, true);
                if ($k === 'gast' && roles_guest_hard_stop($pk)) {   // 🔞 harte Grenze: nie für Gäste (keine Altersprüfung) – auch nicht für RootAdmin
                    echo '<div class="rl-perm rl-perm-info" data-q="' . e(mb_strtolower((ROLE_PERM_TITLES[$pk] ?? $pk) . ' ' . $label . ' ' . $pk)) . '"><span class="rl-ptext"><b>' . rl_pe($pk, ROLE_PERM_TITLES[$pk] ?? $pk) . e(ROLE_PERM_TITLES[$pk] ?? $pk) . '</b><small>' . e($label) . '</small><small class="rl-info">' . (strpos($pk, 'debug.') === 0 ? 'nie für Gäste – Debug nur für Konten' : '18+ nie für Gäste – Altersprüfung nötig') . '</small></span></div>';
                    continue;
                }
                $nsfwLock = (string)$r['slug'] === 'verified18' && in_array($pk, ROLE_NSFW_PERMS, true);
                $grant = roles_can_grant($me, $pk);
                $temp = $grant && !roles_actor_all($me) && $pk !== ROLE_VPN_PFLICHT && !in_array($pk, $rolePerms, true);   // nur befristet einzeln → nie in eine Rolle
                $single = in_array($pk, ROLE_SINGLE_ONLY_PERMS, true);   // 🔴 nur einzeln je Konto
                $off = !$permEdit || !$grant || $temp || $nsfwLock || $single;
                $tip = !$permEdit ? '' : ($single ? 'Nur einzeln je Konto (Benutzer → Einzelne Rechte).' : ($nsfwLock ? '„Verified 18+“ gibt nie 18+-Rechte.' : ($temp ? 'Dieses Recht hast du selbst nur befristet – in eine Rolle kommt es nicht.' : (!$grant ? (in_array($pk, roles_owner_add_perms(), true) ? 'Dieses Recht vergibt nur die Besitzerin.' : 'Dieses Recht hast du selbst nicht – du kannst es nicht vergeben.') : ''))));
                $pid = 'rlp_' . str_replace('.', '_', $pk);
                echo '<div class="rl-perm" data-q="' . e(mb_strtolower((ROLE_PERM_TITLES[$pk] ?? $pk) . ' ' . $label . ' ' . $pk)) . '"' . ($tip !== '' ? ' title="' . e($tip) . '"' : '') . '>'
                    . '<label class="rl-switch rl-pswitch" for="' . $pid . '"><span class="rl-ptext"><b>' . rl_pe($pk, ROLE_PERM_TITLES[$pk] ?? $pk) . e(ROLE_PERM_TITLES[$pk] ?? $pk) . '</b><small id="' . $pid . '_d">' . e($label) . '</small>' . ($tip !== '' ? '<small class="rl-why">' . e($tip) . '</small>' : '') . '</span>'
                    . '<input type="checkbox" role="switch" id="' . $pid . '" name="perms[]" value="' . e($pk) . '"' . ($has ? ' checked' : '') . ($off ? ' disabled' : '') . ' aria-describedby="' . $pid . '_d"><span class="rl-sw" aria-hidden="true"></span></label>';
                // gesperrte, aber gesetzte Rechte bleiben erhalten (der Server behält Rechte, die man nicht hat, ohnehin)
                echo '</div>';
            }
            echo '</details>';
        }
        echo '</div>';
    }
    if (!$ro) echo '<div class="rl-bar" data-rl-bar role="region" aria-label="Ungespeicherte Änderungen"><span>Achtung – du hast ungespeicherte Änderungen!</span><span class="rl-bar-b"><button type="reset" class="btn btn-sm">Zurücksetzen</button><button class="btn btn-sm btn-gold">Änderungen speichern</button></span></div>';
    echo '</form>';
    if ($k === 'gast' && $rt === 'perms' && roles_is_owner($me) && empty($me['preview'])) echo admin_roles_dbg_adult($me, $id);

    if (isset($tabs['access'])) admin_roles_access_pane($me, $r, $roles, $rt === 'access', $ro, $owner);

    // Verknüpfungen
    echo '<div class="rl-pane" role="tabpanel" id="rlp-links" aria-labelledby="rlt-links"' . ($rt === 'links' ? '' : ' hidden') . '>';
    echo '<div class="rl-linkcard"><h3>Integration</h3><p>' . ($k === 'verwaltet' ? 'Verwaltet durch <b>' . e(ROLE_MANAGED[(string)$r['slug']][0] ?? '?') . '</b> – Abgleich beim Login und stündlich (Aufgabe „Verwaltete Rollen“).' : 'Diese Rolle wird von Hand vergeben – keine Integration.') . '</p></div>';
    echo '<div class="rl-linkcard"><h3>Discord-Bot</h3><p class="muted">Rollen-Abgleich mit Discord-Servern kommt später (die Bot-Schnittstelle kennt noch keine Rollen-Zuordnung).</p></div>';
    echo '<div class="rl-linkcard"><h3>Seiten</h3><p class="muted">Seiten mit Zugriff „bestimmte Rollen“ lassen sich im Index freigeben – jede der Rollen eines Kontos zählt.</p></div>';
    echo '</div>';

    // Mitglieder
    if (isset($tabs['members'])) {
        echo '<div class="rl-pane" role="tabpanel" id="rlp-members" aria-labelledby="rlt-members"' . ($rt === 'members' ? '' : ' hidden') . '>';
        $mem = roles_members($id);
        $ctx = admin_roles_ctx();
        if ((string)$r['slug'] === 'verified18' && $owner) {
            // Besitzerin, 2026-12-18: Vergabe direkt hier (kein Umweg über den Nexus-Bereich) – am Webseiten-Konto (inc/modules/age18acc.php, nx_age_grant_acc):
            // Notiz, höchstens 90 Tage, Passwort + 2FA; danach setzt der Abgleich die verwaltete Rolle. Bot-/System-/Gast-Konten stehen nie in der Auswahl.
            require_once __DIR__ . '/../modules/age18acc.php';
            if (!function_exists('fg_approvers')) require_once __DIR__ . '/../modules/freigabe.php';
            $cand = acc18_candidates();
            $gst = fg_approvers()['state'];
            echo '<details class="rl-addm rl-age"' . (($_POST['action'] ?? '') === 'nx_age_grant_acc' ? ' open' : '') . '><summary class="btn btn-sm">＋ 18+ manuell freigeben…</summary>';
            if (!$cand) echo '<p class="muted small">Kein Konto zur Auswahl (alle haben schon Verified 18+ oder sind Bot-/System-Konten).</p>';
            elseif ($gst === 'fehler') echo '<p class="red small">Die Liste der Freigabe-Geräte ist fehlerhaft – manuelle Freigaben sind gesperrt.</p>';
            else echo '<form method="POST" class="rl-ageform"><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="nx_age_grant_acc">'
                . '<label for="rlAgeU">Konto</label><select id="rlAgeU" name="uid" required>' . implode('', array_map(fn($u) => '<option value="' . (int)$u['id'] . '">' . e(user_label($u) . ' (@' . $u['username'] . ')') . '</option>', $cand)) . '</select>'
                . '<label for="rlAgeN">Wie geprüft? (Pflicht, wird protokolliert)</label><input type="text" id="rlAgeN" name="note" required minlength="10" maxlength="300" placeholder="z. B. persönlich bekannt seit … (nichts speichern)"><small class="muted" style="display:block">Bitte keine Daten aus Ausweisen eintragen (Name, Geburtsdatum, Ausweisnummer).</small>'
                . '<label for="rlAgeD">Gültig (Tage, höchstens ' . NX_MANUAL_MAX_DAYS . ')</label><input type="number" id="rlAgeD" name="days" min="1" max="' . NX_MANUAL_MAX_DAYS . '" step="1" value="30" required>'
                . '<label class="rl-chk"><input type="checkbox" name="confirm" value="1" required> nachweislich volljährig</label>'
                . (($ctx['stepup'] ?? false) || (function_exists('sv_stepup_ok') && sv_stepup_ok($me)) ? '' : '<div class="rl-step">' . sv_stepup_fields($me) . '</div>')
                . '<button class="btn btn-sm">Freigeben</button>' . ($gst === 'an' ? ' <span class="muted small">danach in der Admin-App bestätigen</span>' : '') . '</form>';
            echo '</details>';
        }
        if (role_is_super($r) && $owner && !$ctx['stepup']) {
            echo rl_form('rl_stepup', '<p class="rl-note">SuperAdmin vergeben oder entziehen geht nur aus einer Anmeldung mit 2FA (keine erneute Abfrage). Ohne 2FA nur als root im Terminal: <code>ghostnode superadmin</code></p>' . sv_stepup_fields($me, 'superadmin') . '', ['id' => $id], 'rl-stepup');
        }
        if ($k !== 'verwaltet' && !$ro && ($k !== 'normal' || true)) {
            $cands = [];
            $have = array_flip(array_map(fn($m) => (int)$m['id'], $mem));
            foreach (site_db()->query('SELECT id FROM users ORDER BY username LIMIT 400')->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                if (isset($have[(int)$uid])) continue;
                $t = user_load((int)$uid);
                if ($t && roles_assign_why($me, $t, $r, $ctx) === '') $cands[] = $t;
            }
            if ($cands) {
                echo rl_form('rl_member_add', '<label class="sr-only" for="rlAddU">Mitglied hinzufügen</label><select id="rlAddU" name="user">' . implode('', array_map(fn($t) => '<option value="' . (int)$t['id'] . '">' . e(user_label($t) . ' (@' . $t['username'] . ')') . '</option>', $cands)) . '</select><button class="btn btn-sm">＋ Mitglied hinzufügen</button>', ['id' => $id], 'rl-addm');
            } elseif (!role_is_super($r) || $ctx['stepup']) echo '<p class="muted small">Niemand, dem du diese Rolle geben kannst.</p>';
        }
        echo '<label class="rl-search"><span class="sr-only">Mitglieder suchen</span><input type="search" placeholder="Mitglieder suchen …" data-rl-filter="#rlMembers" aria-label="Mitglieder suchen"></label>';
        echo '<ul class="rl-members" id="rlMembers">';
        $isV18 = (string)$r['slug'] === 'verified18';
        foreach ($mem as $m) {
            $t = user_load((int)$m['id']);
            if (!$t) continue;
            $btn = '';
            if ($isV18 && can('nexus.age') && empty($me['preview'])) {
                $vrc = function_exists('me_vrc') ? me_vrc((int)$m['id']) : [];
                if (function_exists('acc18_active') && acc18_active((int)$m['id'])) $btn = '<form method="POST" data-confirm="18+-Freigabe entziehen?"><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="nx_age_revoke_acc"><input type="hidden" name="uid" value="' . (int)$m['id'] . '"><button class="btn btn-sm">18+ entziehen</button></form>';
                elseif ($vrc) $btn = '<form method="POST" action="admin.php?tab=nx_accounts" data-confirm="18+-Freigabe entziehen?"><input type="hidden" name="tab" value="nx_accounts"><input type="hidden" name="action" value="nx_age_revoke"><input type="hidden" name="vrc_id" value="' . e($vrc['id']) . '"><button class="btn btn-sm" aria-label="18+ von ' . e(user_label($t)) . ' entziehen">18+ entziehen</button></form>';
            } elseif ($k !== 'verwaltet' && !$ro && (int)$m['id'] !== 0) {
                $okU = (int)$t['id'] === (int)$me['id'] || roles_user_why($me, $t) === '';
                if ($okU && $id !== $def) $btn = rl_form('rl_member_remove', '<button class="btn btn-sm" aria-label="' . e(user_label($t)) . ' entfernen" title="Aus der Rolle entfernen">✕</button>', ['id' => $id, 'user' => (int)$m['id']]);
            }
            echo '<li data-q="' . e(mb_strtolower($t['username'] . ' ' . $t['display_name'])) . '"><span class="rl-mn"><b>' . e(user_label($t)) . '</b><small>@' . e($t['username']) . ($m['active'] ? '' : ' · deaktiviert') . '</small></span>' . $btn . '</li>';
        }
        if (!$mem) echo '<li class="muted small">Noch keine Mitglieder.</li>';
        echo '</ul></div>';
    }
}

/**
 * 🔑 Reiter „Zugang“ (Besitzerin, 2026-12-14): Dienst-Rechte dieser Rolle (eigenes Formular rl_access) und darunter je Dienst, welche Rollen ihn
 * schon haben – von Gast bis RootAdmin. 18+-Rechte erscheinen hier nie (roles_access_perms). Gast: nur Rechte der sicheren Liste schaltbar
 * (heute keines – alle Dienste brauchen ein Konto). Systemrollen: alle Dienste an, nur „Räume erstellen“ schaltet die Besitzerin.
 */
function admin_roles_access_pane(array $me, array $r, array $roles, bool $show, bool $ro, bool $owner): void {
    $id = (int)$r['id']; $k = role_kind($r); $sys = (int)$r['is_system'] === 1;
    $acc = roles_access_perms();
    $have = $sys ? role_permissions($id, true) : roles_raw_perms($id);
    $edit = !$ro && ($k !== 'verwaltet' || $owner) && (!$sys || $owner);
    // wer hat welchen Dienst? (Rollen der Art normal/verwaltet/gast; Systemrollen über role_permissions)
    $who = [];
    foreach ($roles as $o) {
        $ok = role_kind($o);
        if ($ok === 'trenner' || $ok === 'farbe') continue;
        $op = (int)$o['is_system'] ? role_permissions((int)$o['id'], true) : roles_raw_perms((int)$o['id']);
        if ($ok === 'gast') $op = array_filter($op, fn($p) => !roles_guest_hard_stop($p));
        foreach ($op as $p) if (isset($acc[$p])) $who[$p][] = $o;
    }
    echo '<div class="rl-pane" role="tabpanel" id="rlp-access" aria-labelledby="rlt-access"' . ($show ? '' : ' hidden') . '>';
    echo '<p class="rl-note">Welche Dienste Konten mit dieser Rolle nutzen dürfen. Neue Dienst-Rechte sind für Gast und Mitglied aus, bis du sie anschaltest. 18+-Bereiche stehen nie hier.</p>';
    if ($sys) echo '<p class="rl-note">Systemrolle – hat alle Dienste. Nur „Räume erstellen“ kommt nie automatisch' . ($owner ? ' – du schaltest es hier an oder aus.' : ' – das schaltet nur die Besitzerin.') . '</p>';
    if ($k === 'gast') echo '<p class="rl-note">Alle Dienste brauchen ein Konto – ' . (roles_is_owner($me) ? 'du kannst sie hier trotzdem setzen (wirken erst mit Konto).' : 'für Gäste ist hier nichts schaltbar.') . ' Ob sich jemand neu registrieren darf, stellst du je Dienst gesondert ein.</p>';
    if ($k === 'gast' && ($ga = acc_reg_auto_perms())) echo '<p class="rl-note rl-info" role="note">' . gn_ui('info') . ' Registrierung per E-Mail/Passwort ist automatisch an, weil Gäste Dienste nutzen dürfen: ' . e(implode(', ', array_map(fn($p) => ROLE_PERM_TITLES[$p] ?? $p, $ga))) . '</p>';
    echo '<form method="POST" action="admin.php?tab=roles" class="rl-form rl-acc"><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="rl_access"><input type="hidden" name="id" value="' . $id . '">';
    $rolePerms = uperm_role_perms($me);
    echo '<section class="rl-pg" aria-labelledby="rlAccH"><div class="rl-pg-h"><h3 id="rlAccH">Dienste</h3></div>';
    foreach ($acc as $pk => [$title, $desc]) {
        $on = in_array($pk, $have, true);
        $toggle = in_array($pk, ROLE_OWNER_TOGGLE_PERMS, true);
        $why = '';
        $gInfo = '';
        if ($k === 'gast' && !roles_guest_perm_ok($me, $pk)) $why = 'Braucht ein Konto – für Gäste nicht möglich.';
        elseif ($k === 'gast' && !in_array($pk, ROLE_GUEST_SAFE_PERMS, true)) {
            $dr = role_row(roles_default_id());
            $mailP = strpos($pk, 'mail.') === 0 || strpos($pk, 'webmail') !== false;
            $gInfo = $mailP ? 'Gäste haben kein Konto – Mail-Rechte öffnen keine Registrierung.'
                : 'Gäste haben kein Konto – dieses Recht öffnet nur die Registrierung. Neue Konten bekommen die Standardrolle (' . ($dr['name'] ?? '–') . ')'
                . ($dr && !in_array($pk, role_permissions((int)$dr['id'], (bool)(int)$dr['is_system']), true) ? ' Die Standardrolle hat dieses Recht nicht' : '');
        }
        elseif ($sys && !$toggle) $why = 'Systemrollen haben diesen Dienst immer.';
        elseif (!roles_can_grant($me, $pk)) $why = in_array($pk, ROLE_ROOT_GRANT_PERMS, true) ? 'Dieses Recht vergibt und entzieht nur RootAdmin.' : ($toggle || in_array($pk, ROLE_OWNER_GRANT_PERMS, true) ? 'Dieses Recht schaltet nur die Besitzerin.' : 'Dieses Recht hast du selbst nicht – du kannst es nicht vergeben.');
        elseif (!roles_actor_all($me) && !in_array($pk, $rolePerms, true)) $why = 'Dieses Recht hast du selbst nur befristet – in eine Rolle kommt es nicht.';
        $off = !$edit || $why !== '';
        $pid = 'rla_' . str_replace('.', '_', $pk);
        $names = array_map(fn($o) => $o['name'] . ((int)$o['is_system'] ? ' (System)' : ''), $who[$pk] ?? []);
        $names[] = $toggle ? 'Besitzerin (immer) · RootAdmin: nur über eine Rolle' : 'Besitzerin · RootAdmin (immer)';
        echo '<div class="rl-perm"' . ($why !== '' && $edit ? ' title="' . e($why) . '"' : '') . '><label class="rl-switch rl-pswitch" for="' . $pid . '"><span class="rl-ptext"><b>' . rl_pe($pk, $title) . e($title) . '</b><small id="' . $pid . '_d">' . e($desc) . ' · <code>' . e($pk) . '</code></small>'
            . '<small class="rl-who">An bei: <span data-no-i18n>' . e(implode(', ', $names)) . '</span></small>' . ($why !== '' && $edit ? '<small class="rl-why">' . e($why) . '</small>' : '') . ($gInfo !== '' ? '<small class="rl-info">' . e($gInfo) . '</small>' : '') . ($why !== '' && $edit && ($wl = dbg_why_line($me, $pk)) !== '' ? '<small class="rl-info">' . gn_ui('suchen') . ' ' . e($wl) . '</small>' : '') . '</span>'
            . '<input type="checkbox" role="switch" id="' . $pid . '" name="perms[]" value="' . e($pk) . '"' . ($on ? ' checked' : '') . ($off ? ' disabled' : '') . ' aria-describedby="' . $pid . '_d"><span class="rl-sw" aria-hidden="true"></span></label></div>';
        // gesperrte, aber gesetzte Rechte bleiben erhalten (roles_set_perms behält Rechte, die man nicht vergeben darf)
        if ($on && $off && !$sys) echo '<input type="hidden" name="perms[]" value="' . e($pk) . '">';
    }
    echo '</section>';
    if ($edit && ($k !== 'gast' || roles_is_owner($me) || array_intersect(array_keys($acc), ROLE_GUEST_SAFE_PERMS))) echo '<div class="rl-acc-bar"><button class="btn btn-sm">Zugang speichern</button></div>';
    echo '</form></div>';
}


/** 👑/🗝️ fester Rang: Optik bearbeiten (wenn erlaubt), alle Rechte als „an“ und gesperrt, Mitglieder nur Anzeige */
function admin_roles_pseudo_detail(array $me, string $key): void {
    [$n, $c, $ic] = roles_pseudo_style($key);
    $why = roles_pseudo_edit_why($me, $key); $edit = $why === '';
    echo '<div class="rl-dhead"><a class="btn btn-sm rl-back" href="admin.php?tab=roles">← Rollen</a><h2 id="rlTitle">Fester Rang – <span style="--rc: ' . e($c) . ';" class="rl-hname" data-no-i18n><span aria-hidden="true">' . e($ic) . '</span> ' . e($n) . '</span></h2></div>';
    echo '<p class="rl-banner" role="note">' . ($key === 'owner' ? 'Die Besitzerin steht über allem: ' : 'RootAdmin kommt vom Server (<code>ghostnode rootadmin</code>): ')
        . 'Alle Rechte – fest, nicht änderbar. Mitglieder werden nie hier vergeben. Nur die Optik (Name, Farbe, Symbol) ist änderbar.</p>';
    echo '<form method="POST" action="admin.php?tab=roles" class="rl-form"><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="rl_pseudo_save"><input type="hidden" name="rank" value="' . e($key) . '">';
    $dis = $edit ? '' : ' disabled';
    echo '<label class="field" for="rpN">Name</label><input id="rpN" name="name" maxlength="40" required value="' . e($n) . '"' . $dis . '>';
    echo '<label class="field" for="rpC">Farbe</label><input id="rpC" type="color" name="color" value="' . e($c) . '"' . $dis . '>';
    echo '<label class="field" for="rpI">Symbol (Emoji)</label><input id="rpI" name="icon" maxlength="8" value="' . e($ic) . '"' . $dis . '>';
    echo $edit ? '<div class="rl-acc-bar"><button class="btn btn-sm btn-gold">Optik speichern</button></div>' : '<p class="rl-note">' . gn_ui('schloss') . ' ' . e($why) . '</p>';
    echo '</form>';
    echo '<h3 class="tf-h">Mitglieder (nur Anzeige)</h3><ul class="rl-members">';
    foreach (roles_pseudo_members($key) as $m) echo '<li><span data-no-i18n>' . e($m) . '</span></li>';
    echo '</ul><h3 class="tf-h">Berechtigungen</h3><p class="rl-note rl-info" role="note">Alle Rechte – fest, nicht änderbar</p>';
    $groups = []; foreach (PERMISSIONS as $pk => [$label]) if (uperm_visible($me, $pk) && !in_array($pk, roles_single_only(), true)) $groups[perm_meta($pk)[0]][$pk] = $label;
    $first = true;
    foreach (PERMISSION_CATEGORIES as $g => $gl) {
        if (empty($groups[$g])) continue;
        echo '<details class="rl-pg"' . ($first ? ' open' : '') . '><summary class="rl-pg-h"><h3>' . e($gl) . '</h3><span class="rl-pg-n">' . count($groups[$g]) . ' von ' . count($groups[$g]) . ' an</span></summary>'; $first = false;
        foreach ($groups[$g] as $pk => $label) echo '<div class="rl-perm"><label class="rl-switch rl-pswitch"><span class="rl-ptext"><b>' . rl_pe($pk, ROLE_PERM_TITLES[$pk] ?? $pk) . e(ROLE_PERM_TITLES[$pk] ?? $pk) . '</b></span><input type="checkbox" role="switch" checked disabled aria-label="' . e(ROLE_PERM_TITLES[$pk] ?? $pk) . ' – fest an"><span class="rl-sw" aria-hidden="true"></span></label></div>';
        echo '</details>';
    }
}


/** 🐞 „18+ für Gast (nur Debug)“ – ein Schalter, Einschalten in zwei Schritten (Warnung + „Verstanden“, serverseitig geprüft). Nur Besitzerin/RootAdmin. */
function admin_roles_dbg_adult(array $me, int $rid): string {
    $on = roles_guest_adult_debug_on();
    $h = '<section class="rl-pg rl-dbg" aria-labelledby="rlDbgH"><div class="rl-pg-h"><h3 id="rlDbgH">' . gn_img('debug', 22) . ' 18+ für Gast (nur Debug)</h3><span class="rl-pg-n">' . ($on ? 'an bis ' . e(date('H:i', roles_guest_adult_debug_until())) : 'aus') . '</span></div>';
    $h .= '<p class="rl-note rl-info" role="note">Wirkt nur in deiner Vorschau – echte Gäste sehen nie 18+ (Jugendschutz)</p>';
    if ($on) {
        $h .= rl_form('rl_dbg_adult', '<button class="btn btn-sm">Ausschalten</button>', ['id' => $rid, 'on' => 0]);
    } else {
        $h .= '<form method="POST" action="admin.php?tab=roles" class="rl-form"><input type="hidden" name="tab" value="roles"><input type="hidden" name="action" value="rl_dbg_adult"><input type="hidden" name="id" value="' . $rid . '"><input type="hidden" name="on" value="1">'
            . '<p class="rl-banner" role="note">' . e(DEBUG_ADULT_WARNING) . '</p>'
            . '<label class="rl-radio"><input type="checkbox" name="confirm" value="1" data-rl-need="#rlDbgGo" required> Verstanden</label>'
            . '<button class="btn btn-sm btn-gold" id="rlDbgGo" disabled>Einschalten</button></form>';
    }
    return $h . '</section>';
}

/** Emoji vor dem Namen (aria-hidden) – leer, wenn der Titel schon mit einem Emoji beginnt (kein Doppel) */
function rl_pe(string $pk, string $title): string {
    if (preg_match('/^[\x{1F000}-\x{1FFFF}\x{2190}-\x{2BFF}\x{FE0F}]/u', $title)) return '';
    return '<span class="rl-pe" aria-hidden="true">' . e(perm_meta($pk)[1]) . '</span> ';
}
