<?php
/**
 * Admin-Zentrale – Bereich „🏆 Community-Inhalte“ (9.3): Wettbewerbe & Game-Jams, Showcase, Tutorials.
 * Sichtbar mit einem der Rechte contests.manage, showcase.edit, tutorials.review; jede Karte und jede Aktion prüft ihr eigenes Recht.
 * Moderation einzelner Wettbewerbe (Einreichungen disqualifizieren, Stimmen ungültig machen) liegt auf contests.php?edit=<id>.
 */
require_once __DIR__ . '/../modules/showcase.php';

const C93_ADMIN_TABS = ['community' => ['🏆', 'Community-Inhalte', ['contests.manage', 'showcase.edit', 'tutorials.review']]];
/** Aktion => nötiges Recht (Meldungen: je nach Art, siehe admin_c93_post) */
const C93_ADMIN_ACTIONS = ['c93_ct_settings' => 'contests.manage', 'c93_tu_settings' => 'tutorials.review', 'c93_sc_settings' => 'showcase.edit', 'c93_report_done' => ''];
const C93_REPORT_PERM = ['entry' => 'contests.manage', 'tutorial' => 'tutorials.review', 'showcase' => 'showcase.edit'];

function admin_c93_post(string $act, array $in): string {
    c93_schema();
    if (!isset(C93_ADMIN_ACTIONS[$act])) throw new InvalidArgumentException('Unbekannte Aktion.');
    $need = C93_ADMIN_ACTIONS[$act];
    if ($act === 'c93_report_done') {
        $st = c93_db()->prepare('SELECT * FROM gm_reports WHERE id = ?');
        $st->execute([(int)($in['id'] ?? 0)]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new InvalidArgumentException('Meldung nicht gefunden.');
        $need = C93_REPORT_PERM[$r['kind']] ?? 'contests.manage';
    }
    if (!can($need)) {
        audit('Aktion verweigert', 'Fehlendes Recht: ' . $need . ' für ' . $act, 'warn');
        throw new InvalidArgumentException('Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS[$need][0] ?? $need) . '“.');
    }
    switch ($act) {
        case 'c93_ct_settings':
            set_setting('ct_min_age_vote', (string)max(0, min(365, (int)($in['min_vote'] ?? 7))));
            set_setting('ct_min_age_submit', (string)max(0, min(365, (int)($in['min_submit'] ?? 1))));
            set_setting('gm_img_per_day', (string)max(1, min(500, (int)($in['img_day'] ?? 40))));
            audit('Wettbewerbe: Einstellungen gespeichert', 'Abstimmen ab ' . setting('ct_min_age_vote') . ' Tagen, Einreichen ab ' . setting('ct_min_age_submit') . ' Tagen, Bilder/Tag ' . setting('gm_img_per_day'));
            return 'Einstellungen gespeichert.';
        case 'c93_tu_settings':
            $cats = [];
            foreach (preg_split('/\r?\n/', (string)($in['categories'] ?? '')) as $c) { $c = gm_line($c, 40); if ($c !== '' && !in_array($c, $cats, true)) $cats[] = $c; }
            if (!$cats) throw new InvalidArgumentException('Bitte mindestens eine Kategorie angeben.');
            if (count($cats) > 30) throw new InvalidArgumentException('Höchstens 30 Kategorien.');
            set_setting('tu_categories', implode("\n", $cats));
            audit('Tutorials: Kategorien gespeichert', implode(', ', $cats));
            return 'Kategorien gespeichert.';
        case 'c93_sc_settings':
            set_setting('sc_suggest', !empty($in['suggest']) ? '1' : '0');
            audit('Showcase: Vorschläge ' . (setting('sc_suggest') === '1' ? 'an' : 'aus'));
            return 'Gespeichert.';
        case 'c93_report_done':
            gm_report_done((int)$in['id']);
            audit('Meldung erledigt', '#' . (int)$in['id']);
            return 'Meldung als erledigt markiert.';
    }
    return '';
}

function c93_form(string $act, array $hidden = [], string $attrs = ''): string {
    $h = '<form method="POST"' . $attrs . '><input type="hidden" name="tab" value="community"><input type="hidden" name="action" value="' . e($act) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    return $h;
}

/** Link zum gemeldeten Inhalt */
function c93_report_target(array $r): array {
    if ($r['kind'] === 'entry') { $en = ct_entry((int)$r['ref']); $c = $en ? ct_contest((int)$en['contest_id']) : null;
        return $en && $c ? [$en['title'] . ' (' . $c['title'] . ')', 'contests.php?edit=' . (int)$c['id']] : ['gelöscht', '']; }
    if ($r['kind'] === 'tutorial') { $t = tu_get((int)$r['ref']); return $t ? [$t['title'], 'tutorials.php?t=' . rawurlencode($t['slug'])] : ['gelöscht', '']; }
    $it = sc_item((int)$r['ref']);
    return $it ? [$it['title'] . ' (' . $it['week'] . ')', 'showcase.php?w=' . $it['week'] . '#h' . (int)$it['id']] : ['gelöscht', ''];
}

function admin_c93_view(): void {
    c93_schema();
    $db = c93_db();
    $kpi = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
    $reports = array_values(array_filter(gm_reports_open(), fn($r) => can(C93_REPORT_PERM[$r['kind']] ?? 'contests.manage')));
    echo '<div class="kpis"><div class="kpi"><span class="k">Wettbewerbe</span><span class="v">' . $kpi('SELECT COUNT(*) FROM ct_contests') . '</span></div>'
        . '<div class="kpi"><span class="k">Einreichungen</span><span class="v">' . $kpi("SELECT COUNT(*) FROM ct_entries WHERE status = 'ok'") . '</span></div>'
        . '<div class="kpi"><span class="k">Tutorials (veröffentlicht)</span><span class="v">' . $kpi("SELECT COUNT(*) FROM tu_tutorials WHERE status = 'published'") . '</span></div>'
        . '<div class="kpi"><span class="k">Offene Meldungen</span><span class="v"' . ($reports ? ' style="color:var(--accent-gold)"' : '') . '>' . count($reports) . '</span></div></div>';

    echo '<div class="panel"><div class="panel-title"><span>// ⚑ Meldungen</span></div>';
    if (!$reports) echo '<p class="muted small">Keine offenen Meldungen.</p>';
    else {
        echo '<table class="tbl"><tr><th>Inhalt</th><th>Grund</th><th>Von</th><th></th></tr>';
        foreach ($reports as $r) {
            [$label, $href] = c93_report_target($r);
            echo '<tr><td>' . e(GM_REPORT_KINDS[$r['kind']] ?? $r['kind']) . ': ' . ($href !== '' ? '<a href="' . e($href) . '">' . e($label) . '</a>' : e($label)) . '</td><td>' . e($r['reason']) . '</td>'
                . '<td class="small">' . e(gm_user_name((int)$r['user_id'])) . '<br>' . e(date('d.m.Y H:i', (int)$r['created'])) . '</td><td>' . c93_form('c93_report_done', ['id' => (int)$r['id']]) . '<button class="btn btn-sm">Erledigt</button></form></td></tr>';
        }
        echo '</table>';
    }
    echo '</div><div class="grid2">';

    if (can('contests.manage')) {
        echo c93_form('c93_ct_settings', [], ' class="panel"') . '<div class="panel-title"><span>// ' . gn_img('wettbewerbe', 22) . ' Wettbewerbe: Schutz vor Missbrauch</span></div>'
            . '<div class="f2"><div><label class="field">Abstimmen ab Kontoalter (Tage)</label><input type="number" name="min_vote" min="0" max="365" value="' . ct_min_age('vote') . '"></div>'
            . '<div><label class="field">Einreichen ab Kontoalter (Tage)</label><input type="number" name="min_submit" min="0" max="365" value="' . ct_min_age('submit') . '"></div>'
            . '<div><label class="field">Bilder je Konto und Tag (alle Bereiche)</label><input type="number" name="img_day" min="1" max="500" value="' . (int)setting('gm_img_per_day', '40') . '"></div></div>'
            . '<p class="muted small">Dazu fest: höchstens 30 Abstimm- und 6 Einreich-Vorgänge je Minute und Konto, keine Stimmen für eigene Einreichungen, Stimmen bis zum Ende geheim (auch hier). '
            . 'Auffällige Abstimmende (neues Konto, gleiche IP-Kennung) zeigt die Moderation des Wettbewerbs; dort lassen sich Stimmen ungültig machen und Einreichungen disqualifizieren.</p>'
            . '<button class="btn btn-gold">Speichern</button></form>';
        $list = ct_list(current_user());
        echo '<div class="panel"><div class="panel-title"><span>// Alle Wettbewerbe</span><a class="btn btn-sm" href="contests.php?new=1">＋ Neu</a></div>';
        if (!$list) echo '<p class="muted small">Noch keine Wettbewerbe.</p>';
        else { echo '<table class="tbl"><tr><th>Wettbewerb</th><th>Phase</th><th>Einr. / Abst.</th><th></th></tr>';
            foreach ($list as $c) echo '<tr><td>' . e($c['title']) . '<br><span class="small muted">' . e(CT_STATUS[$c['status']] ?? $c['status']) . ' · bis ' . e(date('d.m.Y', (int)$c['vote_end'])) . '</span></td><td>' . e(CT_PHASES[ct_phase($c)][1]) . '</td>'
                . '<td>' . (int)$c['n_entries'] . ' / ' . ct_voter_count((int)$c['id']) . '</td><td><a class="btn btn-sm" href="contests.php?edit=' . (int)$c['id'] . '">Moderieren</a></td></tr>';
            echo '</table>'; }
        echo '</div>';
    }
    if (can('tutorials.review')) {
        echo c93_form('c93_tu_settings', [], ' class="panel"') . '<div class="panel-title"><span>// ' . gn_img('tutorials', 22) . ' Tutorials: Kategorien</span></div>'
            . '<label class="field">Eine Kategorie je Zeile</label><textarea name="categories" rows="7" maxlength="1500">' . e(implode("\n", tu_categories())) . '</textarea>'
            . '<p class="muted small">Umbenennen ändert bestehende Tutorials nicht – deren Kategorie bleibt sichtbar, bis sie neu gespeichert werden.</p><button class="btn btn-gold">Speichern</button></form>';
        $q = tu_queue();
        echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('suche', 22) . ' Zur Prüfung (' . count($q) . ')</span><a class="btn btn-sm" href="tutorials.php">Tutorials öffnen</a></div>';
        if (!$q) echo '<p class="muted small">Nichts zu prüfen.</p>';
        else { echo '<table class="tbl"><tr><th>Tutorial</th><th>Von</th><th></th></tr>';
            foreach ($q as $t) echo '<tr><td>' . e($t['title']) . '<br><span class="small muted">' . e($t['category']) . ' · ' . e(date('d.m.Y H:i', (int)$t['updated'])) . '</span></td><td>' . e(gm_user_name((int)$t['author_id'])) . '</td>'
                . '<td><a class="btn btn-sm" href="tutorials.php?t=' . e(rawurlencode($t['slug'])) . '">Prüfen</a></td></tr>';
            echo '</table>'; }
        echo '</div>';
    }
    if (can('showcase.edit')) {
        echo c93_form('c93_sc_settings', [], ' class="panel"') . '<div class="panel-title"><span>// ' . gn_img('showcase', 22) . ' Showcase</span><a class="btn btn-sm" href="showcase.php">Showcase öffnen</a></div>'
            . '<label class="check"><input type="checkbox" name="suggest" value="1"' . (setting('sc_suggest', '1') === '1' ? ' checked' : '') . '> Vorschläge anzeigen (Gewinner beendeter Wettbewerbe, hilfreichste/meistgesehene Tutorials, beliebte Plugins)</label>'
            . '<p class="muted small">Die Auswahl je Woche bleibt immer bei der Redaktion – Vorschläge werden nie automatisch veröffentlicht.</p><button class="btn btn-gold">Speichern</button></form>';
    }
    echo '</div>';
}
