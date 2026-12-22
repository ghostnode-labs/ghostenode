<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → „🔞 18++“ (NUR die Besitzerin – für alle anderen unsichtbar; die Aktionen lehnen zusätzlich ab und protokollieren) und
 * „📨 Team-Tickets“ (allgemeine Tickets: Besitzerin oder Recht feedback.manage). Logik: inc/modules/adultpp.php.
 * 🔞 18++: offene Anträge (annehmen = Vergabe mit Passwort + 2FA, Nachweis-Notiz, Ablauf; ablehnen mit optionaler Begründung),
 * aktive Stufen („18++ bis TT.MM.JJJJ“ – diese Anzeige gibt es nur hier), direkte Vergabe, Entziehen, Texte bearbeiten → JSON (mit
 * Vorschau) und der fertige Grok-Auftrag. Kein Inline-Skript: Rückfragen über form[data-confirm] (assets/js/roles.js).
 */
require_once __DIR__ . '/../modules/adultpp.php';

const PP_ADMIN_TABS = ['pp18' => ['🔞', '18++', 'admin.access']];
require_once __DIR__ . '/../core/pageicons.php';
gn_img_register('tab:pp18', 'z4');
const TT_ADMIN_TABS = ['tickets' => ['📨', 'Team-Tickets', TT_PERM]];
/** Aktionen → Recht für admin.php ($perm_for); dass es die Besitzerin ist bzw. das Ticket-Recht passt, prüft das Modul selbst */
const PP_ADMIN_ACTIONS = ['pp_accept' => 'admin.access', 'pp_reject' => 'admin.access', 'pp_grant' => 'admin.access', 'pp_revoke' => 'admin.access', 'pp_texts' => 'admin.access', 'tt_decide' => TT_PERM];

function pp_tab_visible(?array $me = null): bool { return pp_is_owner($me ?? current_user()); }

function admin_pp_post(string $act, #[\SensitiveParameter] array $in, ?array $me = null): string {
    $me = $me ?? current_user();
    try {
        switch ($act) {
            case 'pp_accept': return pp_ticket_accept($me, (int)($in['id'] ?? 0), $in);
            case 'pp_reject': return tt_decide($me, (int)($in['id'] ?? 0), 'abgelehnt', (string)($in['answer'] ?? ''));
            case 'pp_grant':
                $who = trim((string)($in['user'] ?? ''));
                $u = preg_match('/^#?(\d{1,10})$/', $who, $m) ? user_load((int)$m[1]) : ($who !== '' ? pp_user_by_name(ltrim($who, '@')) : null);
                return pp_grant($me, ['uid' => $u ? (int)$u['id'] : 0] + $in);
            case 'pp_revoke': return pp_revoke($me, (int)($in['uid'] ?? 0), (string)($in['why'] ?? ''));
            case 'pp_texts':
                if (!pp_is_owner($me)) { pp_refuse($me, 0, 'Texte: nicht die Besitzerin'); throw new PpError('Nur die Besitzerin bearbeitet die 18++-Texte.'); }
                if ((string)($in['do'] ?? '') === 'save') return pp_texts_save($me, (string)($in['json'] ?? ''));
                $p = pp_texts_parse((string)($in['json'] ?? ''));
                $GLOBALS['pp_preview'] = ['json' => (string)($in['json'] ?? ''), 'p' => $p];
                if ($p['errors']) throw new PpError('Vorschau: ' . count($p['errors']) . ' Fehler – ' . implode(' · ', array_slice($p['errors'], 0, 5)));
                return 'Vorschau geprüft – nichts gespeichert. Unten ansehen, dann „Speichern“.';
            case 'tt_decide': return tt_decide($me, (int)($in['id'] ?? 0), (string)($in['status'] ?? ''), (string)($in['answer'] ?? ''));
        }
    } catch (PpError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}
function pp_user_by_name(string $name): ?array {
    $st = site_db()->prepare('SELECT id FROM users WHERE username = ? COLLATE NOCASE'); $st->execute([$name]);
    $id = (int)$st->fetchColumn(); $st->closeCursor();
    return $id ? user_load($id) : null;
}

function pp_h_form(string $tab, string $act, string $inner, string $confirm = ''): string {
    return '<form method="POST"' . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '><input type="hidden" name="tab" value="' . e($tab) . '"><input type="hidden" name="action" value="' . e($act) . '">' . $inner . '</form>';
}
function pp_h_user(int $uid): string { $u = user_load($uid); return e($u ? '@' . $u['username'] : 'Konto #' . $uid); }
/** Felder einer Vergabe (Notiz, Ablauf, Häkchen, ggf. Passwort + 2FA) */
function pp_h_grant_fields(array $me, string $idp): string {
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
    $days = ''; foreach ([183, 90, 60, 30, 14, 7] as $d) $days .= '<option value="' . $d . '"' . ($d === 30 ? ' selected' : '') . '>' . $d . ' Tage</option>';
    return '<label for="' . $idp . '-note">Nachweis-Notiz (wird protokolliert, nichts Persönliches speichern)</label><input type="text" id="' . $idp . '-note" name="note" required minlength="10" maxlength="' . PP_NOTE_MAX . '" placeholder="z. B. persönlich bekannt, Gespräch am …"><small class="muted" style="display:block">Bitte keine Daten aus Ausweisen eintragen (Name, Geburtsdatum, Ausweisnummer).</small>'
        . '<div class="pp-row"><label for="' . $idp . '-days">Ablauf (Pflicht)</label><select id="' . $idp . '-days" name="days">' . $days . '</select></div>'
        . '<label class="pp-chk"><input type="checkbox" name="confirm" value="1" required> Ich habe Person, Verified 18+ und die Regeln geprüft.</label>'
        . (sv_stepup_ok($me) ? '' : '<div class="pp-row">' . sv_stepup_fields($me) . '</div>');
}

const PP_CSS = '<style>.pp-grid .pp-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0}.pp-grid label.pp-chk{display:flex;gap:8px;align-items:flex-start;margin:8px 0;min-height:28px}'
    . '.pp-grid label.pp-chk input{width:auto;min-height:0;margin-top:3px}.pp-grid textarea{width:100%;box-sizing:border-box;min-height:64px}.pp-grid .tbl-wrap{overflow-x:auto}.pp-grid .pp-body{white-space:pre-wrap;overflow-wrap:anywhere;max-width:60ch}'
    . '.pp-grid pre{white-space:pre-wrap;overflow-wrap:anywhere;font-size:.8rem;max-height:320px;overflow:auto}.pp-grid details summary{cursor:pointer;min-height:28px}.pp-grid .pp-ph{color:var(--text-muted);font-style:italic}</style>';

/** 🔞 18++ – nur die Besitzerin */
function admin_pp_view(?array $me = null): void {
    $me = $me ?? current_user();
    echo PP_CSS . '<div class="grid2 pp-grid">';
    if (!pp_is_owner($me)) { echo '<div class="panel sz-xl"><div class="panel-title"><span>// 18++</span></div><p>' . e(PP_OWNER_ONLY) . '</p></div></div>'; return; }
    if (nx_panic_on()) echo '<div class="panel sz-xl" role="alert"><div class="panel-title"><span>// ' . gn_img('stopp', 22) . ' Not-Aus (Panik) ist an</span></div><p>18++ ist für alle außer dir gesperrt, neue Anträge sind zu und es wird nichts vergeben. Ablehnen und Entziehen gehen weiter.</p></div>';
    try { pp_cron(); } catch (Throwable $e) { /* Anzeige trotzdem */ }

    // ---- offene Anträge
    $open = tt_admin_list($me, 'pp', true);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('countdown', 22) . ' Offene 18++-Anträge</span><span class="muted small">' . count($open) . '</span></div>';
    if (!$open) echo '<p class="muted">✓ Nichts offen.</p>';
    foreach ($open as $r) {
        $id = (int)$r['id']; $uid = (int)$r['user_id'];
        $v18 = pp_v18_label($uid);
        echo '<details class="pp-item"><summary>Antrag #' . $id . ' · ' . pp_h_user($uid) . ' · ' . e(date('d.m.Y H:i', (int)$r['created'])) . ' · ' . ($v18 !== '' ? e($v18) : '<span class="red">kein gültiges Verified 18+</span>')
            . ((string)$r['status'] === 'wartet' ? ' · wartet auf Geräte-Freigabe' : '') . '</summary>'
            . '<p class="pp-body">' . e((string)$r['body']) . '</p><p class="muted small">Regeln bestätigt (Fassung ' . (int)$r['rules_ok'] . ').</p>';
        if ((string)$r['status'] === 'offen')
            echo pp_h_form('pp18', 'pp_accept', '<input type="hidden" name="id" value="' . $id . '">' . pp_h_grant_fields($me, 'ppa' . $id) . '<button class="btn btn-gold">Annehmen = 18++ vergeben</button>', '18++ für dieses Konto vergeben?');
        echo pp_h_form('pp18', 'pp_reject', '<input type="hidden" name="id" value="' . $id . '"><label for="ppr' . $id . '">Begründung (optional – die Person sieht sie hinter dem 18+-Tor)</label><textarea id="ppr' . $id . '" name="answer" maxlength="900"></textarea><button class="btn btn-danger">Ablehnen</button>', 'Antrag ablehnen?')
            . '</details>';
    }
    echo '</div>';

    // ---- aktive 18++
    $act = pp_list_active();
    echo '<div class="panel sz-m"><div class="panel-title"><span>// Aktive 18++</span><span class="muted small">' . count($act) . '</span></div>';
    if (!$act) echo '<p class="muted">Niemand außer dir.</p>';
    else {
        echo '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Konto</th><th>Stufe</th><th>Verified 18+</th><th></th></tr></thead><tbody>';
        foreach ($act as $r) {
            $uid = (int)$r['user_id'];
            echo '<tr><td>' . pp_h_user($uid) . '</td><td><span title="' . e('von ' . $r['granted_by'] . ' · ' . $r['note']) . '">18++ bis ' . e(date('d.m.Y', (int)$r['valid_until'])) . '</span></td><td>' . e(pp_v18_label($uid)) . '</td><td>'
                . pp_h_form('pp18', 'pp_revoke', '<input type="hidden" name="uid" value="' . $uid . '"><input type="hidden" name="why" value="von der Besitzerin entzogen"><button class="btn btn-sm">Entziehen</button>', '18++ entziehen?') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<p class="muted small">Endet Verified 18+, endet 18++ sofort (und kommt mit einer neuen Bestätigung nicht von selbst zurück). Höchstens ' . PP_MAX_DAYS . ' Tage, danach neu vergeben.</p></div>';

    // ---- direkt vergeben
    if (!function_exists('fg_approvers')) require_once __DIR__ . '/../modules/freigabe.php';
    $gstate = fg_approvers()['state'];
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ＋ 18++ direkt vergeben</span><span class="muted small">nur du</span></div>'
        . '<p class="muted small">Voraussetzung: gültiges Verified 18+. Passwort + 2FA, Nachweis-Notiz und Ablauf sind Pflicht; alles steht im 18+-Protokoll.'
        . ($gstate === 'an' ? ' Freigabe-Geräte sind eingetragen: du bestätigst zusätzlich in der Admin-App.' : ($gstate === 'fehler' ? ' <b class="red">Die Liste der Freigabe-Geräte ist fehlerhaft – Vergabe gesperrt.</b>' : '')) . '</p>'
        . pp_h_form('pp18', 'pp_grant', '<label for="ppg-user">Konto (Benutzername oder #Nummer)</label><input type="text" id="ppg-user" name="user" required maxlength="80" autocomplete="off">' . pp_h_grant_fields($me, 'ppg') . '<button class="btn btn-gold">18++ vergeben</button>', '18++ vergeben?')
        . '</div>';

    // ---- zuletzt entschieden
    $done = tt_admin_list($me, 'pp', false, 20);
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('audit', 22) . ' Zuletzt entschieden</span></div>';
    if (!$done) echo '<p class="muted">Noch nichts.</p>';
    else { echo '<ul class="small">'; foreach ($done as $r) echo '<li>#' . (int)$r['id'] . ' · ' . pp_h_user((int)$r['user_id']) . ' · ' . e(TT_STATES[(string)$r['status']] ?? (string)$r['status']) . ' · ' . e(date('d.m.Y', (int)($r['decided_at'] ?: $r['updated']))) . '</li>'; echo '</ul>'; }
    echo '</div>';

    // ---- Texte
    $stored = pp_texts_stored();
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('ghostpad', 22) . ' Texte der 18++-Antragsseite</span><span class="muted small">nur du · Deutsch + Englisch</span></div><div class="tbl-wrap"><table class="tbl"><thead><tr><th>Schlüssel</th><th>Deutsch</th><th>Englisch</th></tr></thead><tbody>';
    foreach (PP_TEXT_KEYS as $k => $_) {
        $cell = fn(string $l) => isset($stored[$l][$k]) ? '<span class="pp-body">' . e(pp_text($k, $l, $stored)) . '</span>' : '<span class="pp-ph">' . e(pp_text($k, $l, $stored)) . '</span>';
        echo '<tr><td><code data-no-i18n>' . e($k) . '</code></td><td>' . $cell('de') . '</td><td>' . $cell('en') . '</td></tr>';
    }
    echo '</tbody></table></div><p class="muted small">Der Schutzsatz zu Einvernehmlichkeit, Minderjährigen und Not-Aus wird bei „pp_rules“ und „pp_confirm“ immer vom Code angehängt.</p>';
    $pv = $GLOBALS['pp_preview'] ?? null;
    if ($pv && !$pv['p']['errors']) {
        echo '<h4>Vorschau (noch nicht gespeichert)</h4><div class="tbl-wrap"><table class="tbl"><tbody>';
        foreach (PP_TEXT_LANGS as $l) foreach ((array)($pv['p']['texts'][$l] ?? []) as $k => $v) echo '<tr><td><code data-no-i18n>' . e($l . '.' . $k) . '</code></td><td class="pp-body">' . e($v) . '</td></tr>';
        echo '</tbody></table></div>';
    }
    echo '<details' . ($pv ? ' open' : '') . '><summary class="btn btn-sm">' . gn_img('ghostpad', 22) . ' Texte bearbeiten → JSON einfügen</summary>'
        . pp_h_form('pp18', 'pp_texts', '<label for="pp-json">JSON {"de": {…}, "en": {…}} – nur bekannte Schlüssel, nur Text (HTML wird entfernt)</label><textarea id="pp-json" name="json" rows="10" maxlength="50000" spellcheck="false" data-no-i18n>' . e($pv['json'] ?? '') . '</textarea>'
            . '<div class="pp-row"><button class="btn btn-sm" name="do" value="preview">Prüfen &amp; Vorschau</button><button class="btn btn-sm btn-gold" name="do" value="save">Speichern</button></div>')
        . '</details>';
    $gp = pp_grok_prompt();
    echo '<details><summary class="btn btn-sm">Grok-Auftrag (DE + EN) anzeigen</summary><p class="muted small">Kopieren, bei Grok einfügen, die JSON-Antwort oben einfügen.</p><pre data-no-i18n>' . e($gp['de']) . '</pre><pre data-no-i18n>' . e($gp['en']) . '</pre></details>';
    echo '</div></div>';
}

/** 📨 Team-Tickets (Allgemein) – Besitzerin oder feedback.manage. 18++-Anträge stehen nur im Reiter „🔞 18++“ der Besitzerin. */
function admin_tt_view(?array $me = null): void {
    $me = $me ?? current_user();
    echo PP_CSS . '<div class="grid2 pp-grid">';
    if (!tt_can_manage($me, 'allgemein')) { echo '<div class="panel sz-xl"><p>Dafür fehlt das Recht.</p></div></div>'; return; }
    $open = tt_admin_list($me, 'allgemein', true);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('antrag', 22) . ' Offene Tickets (Allgemein)</span><span class="muted small">' . count($open) . '</span></div>'
        . '<p class="muted small">Speicher- und Gameserver-Anträge stehen unter „Anträge“.</p>';
    if (!$open) echo '<p class="muted">✓ Nichts offen.</p>';
    foreach ($open as $r) {
        $id = (int)$r['id'];
        echo '<details class="pp-item"><summary>#' . $id . ' · ' . e((string)$r['subject']) . ' · ' . pp_h_user((int)$r['user_id']) . ' · ' . e(date('d.m.Y H:i', (int)$r['created'])) . '</summary>'
            . '<p class="pp-body">' . e((string)$r['body']) . '</p>'
            . pp_h_form('tickets', 'tt_decide', '<input type="hidden" name="id" value="' . $id . '"><label for="tta' . $id . '">Antwort (sieht die Person)</label><textarea id="tta' . $id . '" name="answer" maxlength="900"></textarea>'
                . '<div class="pp-row"><button class="btn btn-sm btn-gold" name="status" value="erledigt">Erledigt</button><button class="btn btn-sm btn-danger" name="status" value="abgelehnt">Ablehnen</button></div>')
            . '</details>';
    }
    echo '</div>';
    $done = tt_admin_list($me, 'allgemein', false, 30);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('audit', 22) . ' Zuletzt bearbeitet</span></div>';
    if (!$done) echo '<p class="muted">Noch nichts.</p>';
    else { echo '<ul class="small">'; foreach ($done as $r) echo '<li>#' . (int)$r['id'] . ' · ' . e((string)$r['subject']) . ' · ' . pp_h_user((int)$r['user_id']) . ' · ' . e(TT_STATES[(string)$r['status']] ?? (string)$r['status']) . '</li>'; echo '</ul>'; }
    echo '</div></div>';
}
