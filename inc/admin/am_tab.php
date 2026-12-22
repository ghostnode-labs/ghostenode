<?php
/**
 * Admin-Zentrale 9.4 – „🤖 Auto-Moderation“ (Rechte automod.review / automod.manage) und „🏘 Community-Räume“ (Recht spaces.manage).
 *  Auto-Moderation: Prüf-Warteschlange des Bereichs „Webseite“ (Rückmeldungen, Profiltexte) mit Freigeben/Ablehnen und Einsprüchen,
 *                   Regeln der Webseite. Die Warteschlangen der Community-Räume liegen NUR in den Räumen (Datentrennung).
 *  Community-Räume: Dienst ein/aus, Grenzen, Liste der Räume (nur Eckdaten), sperren/entsperren mit Grund, Missbrauchs-Meldungen.
 * Logik: inc/modules/automod.php, inc/modules/spaces.php. Aktionen → Rechte in AM_ADMIN_ACTIONS (admin.php prüft sie vor dem Ausführen,
 * die Module prüfen zusätzlich selbst).
 */
require_once __DIR__ . '/../modules/spaces.php';

const AM_ADMIN_TABS = ['automod' => ['🤖', 'Auto-Moderation', ['automod.review', 'automod.manage']], 'spaces' => ['🏘', 'Community-Räume', 'spaces.manage']];
const AM_ADMIN_ACTIONS = ['amq_decide' => 'automod.review', 'amq_appeal' => 'automod.review', 'amq_rules' => 'automod.manage',
    'csp_service' => 'spaces.manage', 'csp_suspend' => 'spaces.manage', 'csp_report_done' => 'spaces.manage'];

function admin_am_post(string $act, array $in): string {
    $me = current_user() ?? [];
    try {
        switch ($act) {
            case 'amq_decide': case 'amq_appeal':
                $e = am_entry((int)($in['id'] ?? 0));
                if (!$e || (int)$e['scope_id'] !== 0) throw new AmError('Eintrag nicht gefunden.');   // hier nur der Bereich „Webseite“
                return $act === 'amq_decide' ? am_decide((int)$e['id'], $me, (string)($in['decision'] ?? ''), (string)($in['reason'] ?? ''))
                    : am_appeal_decide((int)$e['id'], $me, !empty($in['accept']), (string)($in['note'] ?? ''));
            case 'amq_rules':
                $c = am_config_save(0, $in, (int)($me['id'] ?? 0));
                audit('Auto-Moderation: Regeln der Webseite', ($c['enabled'] ? 'an' : 'aus') . ' · Links ' . $c['links_max'] . ' · Meldeschwelle ' . $c['reports_n']);
                return 'Regeln gespeichert.';
            case 'csp_service':
                set_setting('spaces_enabled', !empty($in['enabled']) ? '1' : '0');
                set_setting('spaces_max_per_user', (string)max(1, min(20, (int)($in['max_per_user'] ?? 2))));
                set_setting('spaces_min_age_days', (string)max(0, min(365, (int)($in['min_age_days'] ?? 3))));
                $c = cs_settings();
                audit('Community-Räume: Dienst', ($c['enabled'] ? 'an' : 'aus') . ' · ' . $c['max_per_user'] . ' je Konto · ab ' . $c['min_age_days'] . ' Tagen');
                return 'Gespeichert.';
            case 'csp_suspend': return cs_platform_suspend($me, (int)($in['id'] ?? 0), !empty($in['on']), (string)($in['reason'] ?? ''));
            case 'csp_report_done': return cs_platform_report_done($me, (int)($in['id'] ?? 0));
        }
    } catch (AmError | CsError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function am_admin_form(string $act, string $tab, array $hidden = []): string {
    $h = '<form method="POST" action="admin.php"><input type="hidden" name="tab" value="' . e($tab) . '"><input type="hidden" name="action" value="' . e($act) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    return $h;
}

function admin_am_view(string $tab): void {
    echo '<style>' . AM_UI_CSS . '.am-tbl{width:100%;border-collapse:collapse;font-size:.85rem}.am-tbl th,.am-tbl td{border-bottom:1px solid var(--border-color);padding:6px;text-align:left;vertical-align:top;overflow-wrap:anywhere}'
        . '.am-tbl th{color:var(--text-muted);font-size:.75rem}.am-scroll{overflow-x:auto}.am-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 8px}.am-tabs a{display:inline-flex;align-items:center;min-height:30px;padding:0 10px;border:1px solid var(--border-color);border-radius:8px;text-decoration:none}'
        . '.am-tabs a[aria-current=page]{border-color:var(--accent-gold);color:var(--accent-gold)}</style>';
    if ($tab === 'spaces') { admin_am_spaces(); return; }
    $me = current_user() ?? [];
    $cnt = am_counts(0, $me);
    echo '<div class="kpis"><div class="kpi"><span class="k">Offen</span><span class="v"' . ($cnt['open'] ? ' style="color:var(--accent-gold)"' : '') . '>' . $cnt['open'] . '</span></div>'
        . '<div class="kpi"><span class="k">Einsprüche</span><span class="v">' . $cnt['appeals'] . '</span></div><div class="kpi"><span class="k">Entschieden</span><span class="v">' . $cnt['done'] . '</span></div>'
        . '<div class="kpi"><span class="k">Bereich</span><span class="v small">Webseite (Rückmeldungen, Profiltexte)</span></div></div><div class="grid2">';
    $more = !am_mod18($me) && am_wait18(0);
    if (can('automod.review')) {
        $mode = in_array($_GET['q'] ?? '', ['appeals', 'done'], true) ? (string)$_GET['q'] : 'open';
        $rows = am_queue($me, 0, $mode);
        echo '<div class="panel sz-l"><div class="panel-title"><span>// ' . gn_img('moderation', 22) . ' Prüf-Warteschlange</span></div><nav class="am-tabs" aria-label="Filter">';
        foreach (['open' => 'Offen (' . $cnt['open'] . ')', 'appeals' => 'Einsprüche (' . $cnt['appeals'] . ')', 'done' => 'Entschieden'] as $k => $l)
            echo '<a href="admin.php?tab=automod' . ($k !== 'open' ? '&amp;q=' . $k : '') . '"' . ($mode === $k ? ' aria-current="page"' : '') . '>' . e($l) . '</a>';
        echo '</nav><p class="am-note">Freigeben macht den Inhalt sichtbar, Ablehnen lässt ihn verborgen (nichts wird gelöscht). Die Person sieht Grund und Stand unter „Moderations-Hinweise“ und kann einmal Einspruch einlegen; '
            . 'über Einsprüche entscheidet jemand anderes als die ablehnende Person (wenn es mehrere Prüfende gibt). Warteschlangen der Community-Räume sind nur in den Räumen selbst sichtbar.</p>';
        if ($more) echo '<p class="am-note">Weitere Einträge warten auf berechtigte Moderation</p>';
        echo am_ui_queue($rows, fn(string $act, int $id) => am_admin_form($act === 'am_decide' ? 'amq_decide' : 'amq_appeal', 'automod', ['id' => $id]), 'cs_name', $mode) . '</div>';
    }
    if (can('automod.manage')) {
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('ghostbot', 22) . ' Regeln der Webseite</span></div>' . am_admin_form('amq_rules', 'automod') . am_ui_config_fields(am_config(0), true)
            . '<button class="btn btn-gold" style="margin-top:10px">Speichern</button></form></div>';
    }
    echo '</div>';
}

function admin_am_spaces(): void {
    $me = current_user() ?? [];
    $c = cs_settings();
    $ov = cs_platform_overview($me);
    echo '<div class="kpis"><div class="kpi"><span class="k">Dienst</span><span class="v small">' . ($c['enabled'] ? 'eingeschaltet' : 'aus') . '</span></div><div class="kpi"><span class="k">Räume</span><span class="v">' . count($ov['spaces']) . '</span></div>'
        . '<div class="kpi"><span class="k">Gesperrt</span><span class="v">' . count(array_filter($ov['spaces'], fn($s) => $s['status'] !== 'active')) . '</span></div>'
        . '<div class="kpi"><span class="k">Offene Meldungen</span><span class="v"' . ($ov['reports'] ? ' style="color:var(--accent-gold)"' : '') . '>' . count($ov['reports']) . '</span></div>'
        . '<div class="kpi"><span class="k">Seite</span><span class="v small"><a href="spaces.php">spaces.php ↗</a></span></div></div><div class="grid2">';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('einstellungen', 22) . ' Dienst</span></div>' . am_admin_form('csp_service', 'spaces')
        . '<label class="am-check"><input type="checkbox" name="enabled" value="1"' . ($c['enabled'] ? ' checked' : '') . '> Neue Räume anlegen erlauben</label>'
        . '<label class="am-f"><span>Höchstens Räume je Konto</span><input type="number" name="max_per_user" min="1" max="20" value="' . $c['max_per_user'] . '"></label>'
        . '<label class="am-f"><span>Anlegen ab Kontoalter (Tage)</span><input type="number" name="min_age_days" min="0" max="365" value="' . $c['min_age_days'] . '"></label>'
        . '<p class="am-note">Vor dem Einschalten: Rahmen in <code>docs/tenants-framework.md</code> (Verantwortung, Datenschutz, Missbrauch) festlegen. Mit diesem Recht siehst du nur Eckdaten – Mitglieder, Pinnwand, Warteschlange und Protokoll eines Raums sieht nur dessen Team.</p>'
        . '<button class="btn btn-gold">Speichern</button></form></div>';
    echo '<div class="panel sz-l"><div class="panel-title"><span>// ⚑ Missbrauchs-Meldungen</span></div>';
    if (!$ov['reports']) echo '<p class="am-note">Keine offenen Meldungen.</p>';
    else { echo '<div class="am-scroll"><table class="am-tbl"><tr><th>Raum</th><th>Grund</th><th>Hinweis</th><th>Von / wann</th><th></th></tr>';
        foreach ($ov['reports'] as $r) echo '<tr><td><a href="spaces.php?s=' . e(rawurlencode((string)$r['slug'])) . '">' . e($r['space_name']) . '</a></td><td>' . e(CS_PLATFORM_REASONS[$r['reason']] ?? $r['reason']) . '</td><td>' . e($r['note']) . '</td>'
            . '<td class="small">' . e(cs_name((int)$r['user_id'])) . '<br>' . e(date('d.m.Y H:i', (int)$r['created'])) . '</td><td>' . am_admin_form('csp_report_done', 'spaces', ['id' => (int)$r['id']]) . '<button class="btn btn-sm">Erledigt</button></form></td></tr>';
        echo '</table></div>'; }
    echo '</div><div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('raeume', 22) . ' Räume</span></div><div class="am-scroll"><table class="am-tbl"><tr><th>Raum</th><th>Besitzer:in</th><th>Mitglieder</th><th>Beitritt / Sichtbarkeit</th><th>Seit</th><th>Status</th></tr>';
    if (!$ov['spaces']) echo '<tr><td colspan="6" class="am-note">Noch keine Räume.</td></tr>';
    foreach ($ov['spaces'] as $s) {
        $on = $s['status'] === 'active';
        echo '<tr><td><a href="spaces.php?s=' . e(rawurlencode((string)$s['slug'])) . '">' . e($s['name']) . '</a><br><span class="small muted">' . e($s['slug']) . '</span></td><td>' . e($s['owner']) . '</td><td>' . (int)$s['members'] . '</td>'
            . '<td class="small">' . e(CS_JOIN[$s['join_mode']] ?? '') . '<br>' . e(CS_VIS[$s['visibility']] ?? '') . '</td><td>' . e(date('d.m.Y', (int)$s['created'])) . '</td><td>'
            . am_admin_form('csp_suspend', 'spaces', ['id' => (int)$s['id'], 'on' => $on ? 1 : 0]) . '<div class="am-actions" style="margin:0">'
            . ($on ? '<input type="text" name="reason" minlength="3" maxlength="300" required placeholder="Grund (sieht die Besitzer:in)" aria-label="Grund der Sperre"><button class="btn btn-sm">Sperren</button>'
                   : '<span class="am-tag">gesperrt</span> <span class="small">' . e($s['suspend_reason']) . '</span><button class="btn btn-sm">Entsperren</button>') . '</div></form></td></tr>';
    }
    echo '</table></div></div></div>';
}
