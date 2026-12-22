<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → 🥽 Nexus & Apps: „👥 VRChat-Gruppe“ (Stand, Anmelden, Kriterien, Schalter, Events, Ankündigungen) und
 * „🛡 Gruppen-Moderation“ (Anfragen, Mitglieder, Banne, Gruppen-Protokoll). Logik: inc/modules/vrcgruppe.php. Eigene Umsetzung.
 *
 * Sehen: alle mit admin.access (nur lesen). Bedienen (anmelden, abmelden, Einstellungen, Event-Freigaben): NUR die Besitzerin
 * mit frischer Bestätigung (Passwort + 2FA, 5 Minuten). Moderation: Besitzerin oder vrcgroup.moderate; bannen nur vrcgroup.ban.
 * Kein Inline-Skript: Rückfragen über form[data-confirm] (assets/js/roles.js), Passkey-Bestätigung über webauthn.js.
 */
require_once __DIR__ . '/../modules/vrcgruppe.php';

const VG_ADMIN_TABS = ['vrcgruppe' => ['👥', 'VRChat-Gruppe', 'admin.access'], 'vrcg_mod' => ['🛡', 'Gruppen-Moderation', [VG_PERM_MOD, VG_PERM_BAN]]];
/** Aktionen → Recht für admin.php ($perm_for); Besitzerin/Step-up/Ban-Recht prüft das Modul selbst noch einmal */
const VG_ADMIN_ACTIONS = ['vg_reauth' => 'admin.access', 'vg_login' => 'admin.access', 'vg_2fa' => 'admin.access', 'vg_logout' => 'admin.access', 'vg_conf' => 'admin.access',
                          'vg_optin' => 'admin.access', 'vg_run' => 'admin.access', 'vg_mod' => VG_PERM_MOD, 'vg_ban' => VG_PERM_BAN, 'vg_mod_refresh' => VG_PERM_MOD];

function admin_vg_post(string $act, #[\SensitiveParameter] array $in): string {
    $u = current_user();
    try {
        switch ($act) {
            case 'vg_reauth':
                vg_web_only($u);
                if (!vg_is_owner($u)) throw new VgError('Nur die Besitzerin bedient das Gruppenkonto.');
                sv_stepup($u, (string)($in['password'] ?? ''), (string)($in['code'] ?? ''), !empty($in['wa_ok']));
                return 'Diese Anmeldung ist mit 2FA bestätigt.';
            case 'vg_login':
                $r = vg_login($u, (string)($in['vrc_user'] ?? ''), (string)($in['vrc_pass'] ?? ''));
                return isset($r['need2fa']) ? 'VRChat verlangt einen zweiten Faktor – bitte den Code eingeben.' : (string)$r['done'];
            case 'vg_2fa':    return (string)vg_login_2fa($u, (string)($in['type'] ?? 'totp'), (string)($in['code'] ?? ''))['done'];
            case 'vg_logout': return vg_logout($u);
            case 'vg_conf':   return vg_conf_save($u, $in);
            case 'vg_optin':  return vg_event_optin($u, (string)($in['src'] ?? ''), (int)($in['id'] ?? 0), ($in['on'] ?? '') === '1');
            case 'vg_run':
                vg_need_owner($u, 'einen Lauf von Hand starten');
                foreach (array_keys(VG_FEATURES) as $f) vg_state_set(['run_' . $f => 0]);
                vg_state_set(['run_dcsync' => 0]);
                return 'Lauf: ' . vg_task();
            case 'vg_mod': case 'vg_ban':
                $a = (string)($in['do'] ?? '');
                if (($act === 'vg_ban') !== in_array($a, ['ban', 'unban'], true)) throw new VgError('Unbekannte Aktion.');
                return vg_mod_action($u, $a, trim((string)($in['target'] ?? '')), (string)($in['tok'] ?? ''));
            case 'vg_mod_refresh': return vg_mod_refresh($u);
        }
    } catch (RuntimeException $e) { throw new InvalidArgumentException($e->getMessage()); }   // VgError, VRChat nicht erreichbar …
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function vg_h_kv(string $k, string $v, string $cls = ''): string {
    return '<div class="kv"><span class="muted">' . e($k) . '</span><b' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '>' . e($v !== '' ? $v : '–') . '</b></div>';
}
function vg_h_form(string $tab, string $act, string $inner, string $confirm = '', string $cls = ''): string {
    return '<form method="POST"' . ($cls !== '' ? ' class="' . $cls . '"' : '') . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . '>'
        . '<input type="hidden" name="tab" value="' . e($tab) . '"><input type="hidden" name="action" value="' . e($act) . '">' . $inner . '</form>';
}
function vg_h_time(int $t): string { return $t > 0 ? date('d.m.Y H:i', $t) : '–'; }

const VG_CSS = '<style>.vg-grid p{line-height:1.55}.vg-grid .vg-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0}.vg-grid .vg-row input[type=text],'
    . '.vg-grid .vg-row input[type=password],.vg-grid .vg-row input[type=number],.vg-grid .vg-row select{min-height:32px}.vg-grid fieldset{border:1px solid rgba(56,213,230,.18);padding:8px 12px;margin:10px 0}'
    . '.vg-grid legend{padding:0 6px;font-size:.85rem}.vg-grid label.vg-chk{display:flex;flex-direction:row;align-items:center;gap:8px;margin:6px 0;min-height:28px}'
    . '.vg-grid label.vg-chk input{width:auto;min-height:0}.vg-grid .vg-scroll{overflow-x:auto}.vg-grid .vg-why{font-size:.8rem;line-height:1.4}.vg-grid td form{display:inline-flex;gap:6px;margin:0 4px 0 0;align-items:center}'
    . '.vg-grid .kv b{overflow-wrap:anywhere;text-align:right}</style>';

/** Bereich „👥 VRChat-Gruppe“ – für alle mit admin.access; Formulare nur für die Besitzerin */
function admin_vg_view(?array $me = null): void {
    $me = $me ?? current_user();
    $owner = vg_is_owner($me) && empty($me['preview']);
    $ok = $owner && vg_stepup_ok($me);
    $c = vg_conf(); $a = vg_account(); $s = vg_state(); $b = vg_budget(); $why = vg_pause_reason();
    echo VG_CSS . '<div class="grid2 vg-grid">';

    if ($a && $a['status'] === 'expired') echo '<div class="panel sz-xl" role="alert"><div class="panel-title"><span>// ' . gn_img('warn', 22) . ' Sitzung abgelaufen</span></div><p>Die VRChat-Sitzung des Gruppenkontos ist seit '
        . e(vg_h_time((int)($s['expired_at'] ?? 0))) . ' abgelaufen. Alle Funktionen sind pausiert, bis die Besitzerin sich hier neu anmeldet.</p></div>';

    // ---- Stand
    $g = $a['group'] ?? [];
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('freunde', 22) . ' Gruppenkonto</span><span class="muted small">' . ($why === null ? '● aktiv' : 'pausiert') . '</span></div>'
        . vg_h_kv('Konto', $a ? $a['display_name'] . ' (' . $a['vrc_id'] . ')' : 'nicht angemeldet')
        . vg_h_kv('Angemeldet seit', $a ? vg_h_time((int)$a['connected_at']) : '')
        . vg_h_kv('Gruppe', $c['group_id'] !== '' ? (($g['name'] ?? '') !== '' ? $g['name'] . ' · ' : '') . $c['group_id'] : 'keine')
        . vg_h_kv('Art der Gruppe', $c['adult_group'] ? '18+ (ausdrücklich eingestellt)' : 'jugendfrei (Standard)')
        . vg_h_kv('Rechte des Kontos in der Gruppe', implode(', ', (array)($g['perms'] ?? [])))
        . vg_h_kv('Zustand', $why ?? 'bereit')
        . vg_h_kv('API-Budget (diese Stunde)', $b['used'] . ' / ' . $b['max'])
        . vg_h_kv('Letzter Lauf', vg_h_time((int)($s['last_run'] ?? 0)));
    foreach (VG_FEATURES + ['dcsync' => ['🔁', 'Discord × VRChat']] as $f => [$ic, $name]) {
        $on = !empty($c['features'][$f]);
        $t = $on ? vg_h_time((int)($s['run_' . $f] ?? 0)) . ' · ' . ((string)($s['err_' . $f] ?? '') !== '' ? $s['err_' . $f] : (string)($s['res_' . $f] ?? '')) : 'aus';
        echo vg_h_kv($ic . ' ' . $name, $t);
    }
    if (!empty($c['features']['dcsync'])) {   // 9.9: verknüpfte Discord-Server und offene Rollen-Aufträge
        try { require_once APP_ROOT . '/inc/modules/dcsync.php'; $ov = dcs_overview();
            echo vg_h_kv('Verknüpfte Discord-Server', count(array_filter($ov['guilds'], fn($g) => $g['enabled'])) . ' an / ' . count($ov['guilds']) . ' · Aufträge offen ' . (int)($ov['queue']['open'] ?? 0) . ', erledigt ' . (int)($ov['queue']['done'] ?? 0) . ', verworfen ' . (int)($ov['queue']['dropped'] ?? 0));
        } catch (Throwable $e) { echo vg_h_kv('Verknüpfte Discord-Server', '–'); }
    }
    echo '</div>';

    // ---- Anmelden (nur Besitzerin)
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('sicherheit', 22) . ' Anmelden</span><span class="muted small">nur Besitzerin</span></div>';
    if (!$owner) echo '<p class="muted small">Nur ansehen. An- und abmelden, Kriterien und Schalter ändert nur die Besitzerin (mit Passwort + 2FA) – nie über Admin-App, API oder Bot.</p>';
    elseif (!$ok) echo '<p class="muted small">Änderungen am Gruppenkonto gehen nur aus einer Anmeldung mit 2FA (keine erneute Abfrage).</p>'
        . vg_h_form('vrcgruppe', 'vg_reauth', '<div class="vg-row">' . (function_exists('sv_stepup_fields') ? sv_stepup_fields($me) : '') . '</div>');
    else {
        $p = $_SESSION['vg_pending'] ?? null;
        if (is_array($p) && (int)($p['until'] ?? 0) > vg_now()) {
            $opt = ''; foreach ((array)$p['types'] as $t) $opt .= '<option value="' . e($t) . '">' . e(['totp' => 'Authenticator-App', 'otp' => 'Wiederherstellungscode', 'emailOtp' => 'Code aus der E-Mail'][$t] ?? $t) . '</option>';
            echo vg_h_form('vrcgruppe', 'vg_2fa', '<label class="field" for="vg-code">Zweiter Faktor des Gruppenkontos</label><div class="vg-row"><select name="type" aria-label="Art des Codes">' . $opt . '</select>'
                . '<input id="vg-code" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required style="width:9em"> <button class="btn btn-sm btn-gold">Anmelden</button></div>');
        } else {
            echo vg_h_form('vrcgruppe', 'vg_login', '<p class="small">Zugangsdaten des <b>zweiten</b> VRChat-Kontos (nicht dein Hauptkonto). Das Passwort geht einmal an VRChat und wird nie gespeichert – nur das Sitzungs-Cookie, verschlüsselt.</p>'
                . '<label class="field" for="vg-user">Benutzername oder E-Mail</label><input id="vg-user" type="text" name="vrc_user" autocomplete="username" required maxlength="120">'
                . '<label class="field" for="vg-pass">Passwort</label><input id="vg-pass" type="password" name="vrc_pass" autocomplete="current-password" required maxlength="200">'
                . '<div class="vg-row"><button class="btn btn-gold">' . ($a ? 'Neu anmelden' : 'Anmelden') . '</button></div>');
        }
        if ($a) echo vg_h_form('vrcgruppe', 'vg_logout', '<div class="vg-row"><button class="btn btn-sm btn-danger">Abmelden</button></div>', 'Gruppenkonto abmelden? Alle Funktionen pausieren danach.');
    }
    echo '</div>';

    // ---- Hinweis
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('warn', 22) . ' Hinweis</span></div><p class="small">Die VRChat-API ist <b>inoffiziell</b>. GhostNode fragt selten ab (Mindestabstände, Budget je Stunde, Pause bei „zu vielen Anfragen“) und nutzt dafür nur ein <b>zweites Konto</b>.'
        . ' VRChat kann dieses zweite Konto trotzdem einschränken – dein Hauptkonto und der Besitz der Gruppe sind davon nicht betroffen.</p>'
        . '<p class="small">Die Gruppe gehört weiter deinem Hauptkonto; das Gruppenkonto bekommt dort nur eine Rolle mit den nötigen Rechten.</p></div>';

    // ---- Einstellungen
    $dis = $ok ? '' : ' disabled';
    $chk = fn(string $n, bool $on, string $label) => '<label class="vg-chk"><input type="checkbox" name="' . e($n) . '" value="1"' . ($on ? ' checked' : '') . $dis . '> ' . $label . '</label>';
    $num = fn(string $n, int $v, int $min, int $max, string $label) => '<label class="vg-chk">' . $label . ' <input type="number" name="' . e($n) . '" value="' . $v . '" min="' . $min . '" max="' . $max . '" style="width:6em"' . $dis . '></label>';
    $trust = ''; foreach (VG_TRUST as $k => [, $n]) $trust .= '<option value="' . e($k) . '"' . ($c['criteria']['min_trust'] === $k ? ' selected' : '') . '>' . e($k === '' ? 'egal' : 'mindestens ' . $n) . '</option>';
    $src = ''; foreach (VG_POST_SOURCES as $k => $n) $src .= '<label class="vg-chk"><input type="checkbox" name="p_src[]" value="' . e($k) . '"' . (in_array($k, $c['posts']['sources'], true) ? ' checked' : '') . $dis . '> ' . e($n) . '</label>';
    $form = '<label class="field" for="vg-gid">VRChat-Gruppen-ID</label><input id="vg-gid" type="text" name="group_id" value="' . e($c['group_id']) . '" placeholder="grp_…" pattern="grp_[0-9a-f\-]{36}" spellcheck="false"' . $dis . '>'
        . $chk('enabled', $c['enabled'], '<b>Gruppenkonto eingeschaltet</b> (Hauptschalter)')
        . '<fieldset><legend>Beitrittsanfragen</legend>' . $chk('f_requests', $c['features']['requests'], 'Anfragen abrufen und bewerten')
        . $chk('f_auto_accept', $c['features']['auto_accept'], 'Eindeutige Treffer automatisch annehmen (nie automatisch ablehnen)')
        . $num('every_requests', (int)$c['every']['requests'], 10, 1440, 'alle (Minuten, mind. 10)')
        . '<p class="small muted">Immer Pflicht: verknüpfte GhostID (aktiv), nicht auf Bann- oder Warnliste.</p>'
        . '<label class="vg-chk">Vertrauensstufe <select name="min_trust"' . $dis . '>' . $trust . '</select></label>'
        . $num('min_age_days', (int)$c['criteria']['min_age_days'], 0, 3650, 'VRChat-Konto mindestens (Tage, 0 = egal)') . '</fieldset>'
        . '<fieldset><legend>Events</legend>' . $chk('f_events', $c['features']['events'], 'Freigegebene Termine in den Gruppenkalender übernehmen (Zeiten und Absagen werden gespiegelt, Textänderungen erst nach neuer Freigabe; ausschalten löscht übertragene Events)')
        . $num('every_events', (int)$c['every']['events'], 15, 1440, 'alle (Minuten, mind. 15)')
        . '<label class="vg-chk">Sichtbar für <select name="ev_access"' . $dis . '><option value="group"' . ($c['events']['access'] === 'group' ? ' selected' : '') . '>nur Gruppe</option><option value="public"' . ($c['events']['access'] === 'public' ? ' selected' : '') . '>öffentlich</option></select></label></fieldset>'
        . '<fieldset><legend>Ankündigungen</legend>' . $chk('f_posts', $c['features']['posts'], 'Neue Einträge als Gruppen-Beitrag senden (nie 18+)') . $src
        . $num('p_max', (int)$c['posts']['max_day'], 1, VG_POST_MAX_DAY, 'höchstens je 24 Std. (1–' . VG_POST_MAX_DAY . ')')
        . $num('every_posts', (int)$c['every']['posts'], 30, 1440, 'alle (Minuten, mind. 30)') . '</fieldset>'
        . '<fieldset><legend>Discord × VRChat</legend>' . $chk('f_dcsync', $c['features']['dcsync'], 'Discord-Server dürfen mit dieser Gruppe abgleichen (Mitgliedschaft und Gruppenrollen verknüpfter Personen lesen, Discord-Rollen setzt der Bot)')
        . $chk('f_dcsync_write', $c['features']['dcsync_write'], 'Auch Discord → VRChat: Gruppenrollen ohne Moderationsrechte vergeben/entfernen (Gruppenkonto braucht „group-roles-assign“)')
        . '<label class="field" for="vg-dcg">Erlaubte Discord-Server (IDs, durch Komma oder Zeilen getrennt)</label><textarea id="vg-dcg" name="dc_guilds" rows="2" spellcheck="false" placeholder="leer = nur der Server der Webseite (' . e((string)setting('discord_guild', '–')) . ')"' . $dis . '>' . e(implode("\n", (array)($c['dc_guilds'] ?? []))) . '</textarea>'
        . '<p class="small muted">Nur auf diesen Servern laufen Gruppen-Abgleich, Supporter-Rolle und der Warnlisten-Hinweis beim Beitritt.</p>'
        . '<p class="small muted">Nur Personen mit GhostID, verknüpftem Discord UND VRChat, die es nicht abgeschaltet haben. Nie Kicken/Bannen, nie Rollen mit Moderationsrechten, nie 18+. Einrichten im Bot-Dashboard (Reiter „Nexus & VRChat“) mit Recht „' . VG_PERM_MOD . '“ – Einschalten erst nach Probelauf.</p></fieldset>'
        . '<fieldset><legend>Allgemein</legend>' . $num('budget', (int)$c['budget'], 5, VG_BUDGET_MAX, 'API-Aufrufe je Stunde höchstens')
        . $chk('notify_push', $c['notify_push'], 'Bei abgelaufener Sitzung zusätzlich Push an mein Gerät (falls eingerichtet)')
        . $chk('adult_group', $c['adult_group'], 'Diese Gruppe ist eine 18+-Gruppe (dann nur mit „Verified 18+“ automatisch annehmen)')
        . '<label class="vg-chk">Bestätigung für 18+ <input type="text" name="adult_confirm" value="' . ($c['adult_group'] ? '18+' : '') . '" placeholder="18+ eintippen" style="width:8em" autocomplete="off"' . $dis . '></label>'
        . '<p class="small muted">Standard: jugendfrei – dann wird 18+ nie betrachtet. Bei Not-Aus und Wartung pausiert alles.</p></fieldset>'
        . ($ok ? '<div class="vg-row"><button class="btn btn-gold">Speichern</button></div>' : '<p class="muted small">Ändern nur durch die Besitzerin nach Bestätigung.</p>');
    echo '<div class="panel sz-l"><div class="panel-title"><span>// ' . gn_img('einstellungen', 22) . ' Kriterien & Schalter</span></div>' . ($ok ? vg_h_form('vrcgruppe', 'vg_conf', $form) : '<div>' . $form . '</div>') . '</div>';

    // ---- Läufe
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('countdown', 22) . ' Läufe</span></div><p class="small">Läuft mit der Aufgabe „VRChat-Gruppenkonto“ (cron.php, alle 5 min) mit Sperre. Mindestabstände: Anfragen 10 min, Events 15 min, Ankündigungen 30 min.</p>'
        . ($ok && $why === null ? vg_h_form('vrcgruppe', 'vg_run', '<button class="btn btn-sm">Jetzt einmal laufen lassen</button>') : '') . '</div>';

    // ---- Anfragen (Überblick)
    $rows = vg_request_rows('pending');
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('eingang', 22) . ' Offene Beitrittsanfragen</span><span class="muted small">' . count($rows) . '</span></div>';
    if (!$rows) echo '<p class="muted small">Keine offenen Anfragen (oder noch nicht abgerufen).</p>';
    else {
        echo '<div class="vg-scroll"><table class="tbl"><tr><th>Name</th><th>VRChat-ID</th><th>Seit</th><th>Bewertung</th></tr>';
        foreach ($rows as $r) echo '<tr><td>' . e($r['display_name']) . '</td><td class="mono small">' . e($r['vrc_user']) . '</td><td>' . e(vg_h_time((int)$r['requested_at'])) . '</td><td>'
            . ($r['verdict'] === 'accept' ? '<span class="bdg ok">eindeutig</span>' : '<span class="bdg warn">von Hand</span>') . '<div class="vg-why">' . e(implode(' · ', (array)json_decode((string)$r['reasons'], true))) . '</div></td></tr>';
        echo '</table></div>';
    }
    if (vg_can_moderate($me)) echo '<p class="small"><a href="admin.php?tab=vrcg_mod">Zur Gruppen-Moderation</a></p>';
    echo '</div>';

    // ---- Events
    $map = []; foreach (vg_event_rows() as $r) $map[$r['src'] . ':' . $r['src_id']] = $r;
    echo '<div class="panel sz-l"><div class="panel-title"><span>// ' . gn_img('kalender', 22) . ' Events → VRChat-Gruppenkalender</span></div><p class="small muted">Nur öffentliche, jugendfreie Termine (Kalender ohne Serien und Abos, öffentliche Clubs ohne 18+). Standard: aus – jedes Event einzeln freigeben.</p>';
    $cand = vg_event_candidates(30);
    if (!$cand) echo '<p class="muted small">Keine passenden kommenden Termine.</p>';
    else {
        echo '<div class="vg-scroll"><table class="tbl"><tr><th>Termin</th><th>Beginn</th><th>Quelle</th><th>In VRChat-Gruppe posten</th></tr>';
        foreach ($cand as $ev) {
            $r = $map[$ev['src'] . ':' . $ev['id']] ?? null; $on = $r && (int)$r['optin'] === 1;
            $st = $r ? ['synced' => 'übertragen', 'deleted' => 'gelöscht', 'error' => $r['error'], 'past' => 'vorbei', 'new' => 'wartet', 'review' => 'Text geändert – bitte neu freigeben'][$r['state']] ?? $r['state'] : '';
            $optin = fn(bool $to, string $label, string $cls) => vg_h_form('vrcgruppe', 'vg_optin', '<input type="hidden" name="src" value="' . e($ev['src']) . '"><input type="hidden" name="id" value="' . (int)$ev['id'] . '"><input type="hidden" name="on" value="' . ($to ? '1' : '0') . '">'
                . '<button class="btn btn-sm' . $cls . '">' . $label . '</button>');
            $btn = $ok ? ($on && $r['state'] === 'review' ? $optin(true, 'Neu freigeben', ' btn-gold') : '') . $optin(!$on, $on ? 'Zurückziehen' : 'Freigeben', $on ? '' : ' btn-gold') : ($on ? 'an' : 'aus');
            echo '<tr><td>' . e($ev['title']) . '</td><td>' . e(vg_h_time((int)$ev['start'])) . '</td><td>' . ($ev['src'] === 'cal' ? 'Kalender' : 'Club') . '</td><td>' . $btn . ' <span class="small">' . e($st) . '</span></td></tr>';
        }
        echo '</table></div>';
    }
    echo '</div>';

    // ---- Ankündigungen
    $posts = vg_post_rows(15);
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('socialbot', 22) . ' Ankündigungen</span><span class="muted small">' . vg_posts_sent_24h() . ' / ' . (int)$c['posts']['max_day'] . ' in 24 Std.</span></div>';
    if (!$posts) echo '<p class="muted small">Noch nichts. Beim ersten Lauf einer Quelle werden vorhandene Einträge nur gemerkt, nicht gepostet.</p>';
    else {
        echo '<div class="vg-scroll"><table class="tbl"><tr><th>Eintrag</th><th>Stand</th></tr>';
        foreach ($posts as $p) echo '<tr><td>' . e($p['title']) . '<div class="vg-why muted">' . e(VG_POST_SOURCES[$p['src']] ?? $p['src']) . '</div></td><td>'
            . e(['seen' => 'gemerkt (alt)', 'queued' => 'in der Warteschlange', 'sent' => 'gesendet ' . vg_h_time((int)$p['sent_at']), 'skipped' => 'übersprungen (18+)', 'sending' => 'Zustellung unklar – in VRChat prüfen', 'gone' => 'nicht mehr vorhanden', 'error' => 'aufgegeben'][$p['state']] ?? $p['state'])
            . ($p['error'] !== '' ? '<div class="vg-why">' . gn_ui('kreuz') . ' ' . e($p['error']) . '</div>' : '') . '</td></tr>';
        echo '</table></div>';
    }
    echo '</div></div>';
}

/** Bereich „🛡 Gruppen-Moderation“ (vrcgroup.moderate / vrcgroup.ban) */
function admin_vg_mod_view(?array $me = null): void {
    $me = $me ?? current_user();
    $mod = vg_can_moderate($me); $ban = vg_can_ban($me); $why = vg_pause_reason();
    $cache = vg_mod_cache();
    echo VG_CSS . '<div class="grid2 vg-grid">';
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('moderation', 22) . ' Moderation über das Gruppenkonto</span><span class="muted small">' . ($why === null ? '● bereit' : e($why)) . '</span></div>'
        . '<p class="small">Jede Aktion läuft über das GhostNode-Gruppenkonto, wird vorher bestätigt und mit deinem Namen im Audit-Log vermerkt. Geschützt: Gruppenkonto, Gruppenbesitzer, das Hauptkonto der Besitzerin und Teammitglieder mit Gruppen-Rechten. Entfernen nur aus der geladenen Mitgliederliste.'
        . ($ban ? '' : ' Bannen/Entbannen nur mit dem Recht „' . e(VG_PERM_BAN) . '“.') . '</p>'
        . ($mod && $why === null ? vg_h_form('vrcg_mod', 'vg_mod_refresh', '<button class="btn btn-sm">Mitglieder, Banne & Protokoll neu laden</button> <span class="muted small">Stand: ' . e(vg_h_time((int)($cache['ts'] ?? 0))) . '</span>', '', 'vg-row') : '')
        . '</div>';
    $act = function (string $do, string $target, string $label, string $cls) use ($why, $me): string {
        if ($why !== null) return '';
        if ($do === 'accept' && ($b = vg_accept_block($target)) !== null) return '<span class="small muted">' . e($b) . '</span> ';
        if (in_array($do, ['kick', 'ban', 'reject'], true) && ($p = vg_protected_why($target)) !== null) return '<span class="small muted">geschützt (' . e($p) . ')</span> ';
        $tab = in_array($do, ['ban', 'unban'], true) ? 'vg_ban' : 'vg_mod';
        return vg_h_form('vrcg_mod', $tab, '<input type="hidden" name="do" value="' . e($do) . '"><input type="hidden" name="target" value="' . e($target) . '"><input type="hidden" name="tok" value="' . e(vg_mod_token($me, $do, $target)) . '">'
            . '<button class="btn btn-sm ' . $cls . '">' . e($label) . '</button>', $label . ': ' . $target . ' – wirklich?');
    };
    // Anfragen
    $rows = vg_request_rows('pending');
    echo '<div class="panel sz-l"><div class="panel-title"><span>// ' . gn_img('eingang', 22) . ' Beitrittsanfragen</span><span class="muted small">' . count($rows) . '</span></div>';
    if (!$rows) echo '<p class="muted small">Keine offenen Anfragen.</p>';
    else {
        echo '<div class="vg-scroll"><table class="tbl"><tr><th>Name</th><th>Bewertung</th><th>Entscheiden</th></tr>';
        foreach ($rows as $r) echo '<tr><td>' . e($r['display_name']) . '<div class="vg-why mono">' . e($r['vrc_user']) . '</div></td><td><div class="vg-why">' . e(implode(' · ', (array)json_decode((string)$r['reasons'], true))) . '</div></td><td>'
            . ($mod ? $act('accept', $r['vrc_user'], 'Annehmen', 'btn-gold') . $act('reject', $r['vrc_user'], 'Ablehnen', 'btn-danger') : '') . ($ban ? $act('ban', $r['vrc_user'], 'Bannen', 'btn-danger') : '') . '</td></tr>';
        echo '</table></div>';
    }
    echo '</div>';
    // Banne
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('bann', 22) . ' Banne</span><span class="muted small">' . count((array)($cache['bans'] ?? [])) . '</span></div>';
    foreach ((array)($cache['bans'] ?? []) as $m) echo '<div class="kv"><span>' . e($m['name'] !== '' ? $m['name'] : $m['id']) . '</span>' . ($ban ? $act('unban', $m['id'], 'Entbannen', '') : '') . '</div>';
    if (!($cache['bans'] ?? [])) echo '<p class="muted small">Keine (oder noch nicht geladen).</p>';
    echo '</div>';
    // Mitglieder
    echo '<div class="panel sz-l"><div class="panel-title"><span>// ' . gn_img('freunde', 22) . ' Mitglieder</span><span class="muted small">die ersten ' . count((array)($cache['members'] ?? [])) . '</span></div>';
    if (!($cache['members'] ?? [])) echo '<p class="muted small">Noch nicht geladen.</p>';
    else {
        echo '<div class="vg-scroll"><table class="tbl"><tr><th>Name</th><th>Dabei seit</th><th></th></tr>';
        foreach ($cache['members'] as $m) echo '<tr><td>' . e($m['name']) . '<div class="vg-why mono">' . e($m['id']) . '</div></td><td>' . e($m['joined'] !== '' ? date('d.m.Y', (int)strtotime($m['joined'])) : '–') . '</td><td>'
            . ($mod ? $act('kick', $m['id'], 'Entfernen', '') : '') . ($ban ? $act('ban', $m['id'], 'Bannen', 'btn-danger') : '') . '</td></tr>';
        echo '</table></div>';
    }
    echo '</div>';
    // Gruppen-Protokoll
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('changelog', 22) . ' Gruppen-Protokoll (VRChat)</span></div>';
    if (($cache['audit_err'] ?? '') !== '') echo '<p class="muted small">Nicht verfügbar: ' . e($cache['audit_err']) . '</p>';
    foreach ((array)($cache['audit'] ?? []) as $l) echo '<div class="vg-why"><b>' . e($l['actor']) . '</b> · ' . e($l['type']) . '<br>' . e($l['text']) . '</div><hr>';
    if (!($cache['audit'] ?? []) && ($cache['audit_err'] ?? '') === '') echo '<p class="muted small">Noch nicht geladen.</p>';
    echo '</div></div>';
}
