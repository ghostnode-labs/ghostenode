<?php
/**
 * Admin-Zentrale 9.4 (Teil 2) – „📈 Statistik“ (Recht stats.view) und „📚 Hilfe-Wiki“ (Recht help.edit).
 *  Statistik:  zusammengefasste Zahlen, Zeitraum-Filter, eigene SVG-Diagramme mit Datentabelle, CSV-Export (admin.php?tab=stats&export=1).
 *  Hilfe-Wiki: Artikel je Sprache schreiben, Versionen vergleichen/wiederherstellen, Kategorien, Import der Offline-Hilfe der App (hochgeladene Dateien).
 * Logik: inc/modules/stats.php, inc/modules/hilfe.php. Aktionen → Rechte in W94B_ADMIN_ACTIONS (admin.php prüft sie vor dem Ausführen).
 */
require_once __DIR__ . '/../modules/stats.php';
require_once __DIR__ . '/../modules/hilfe.php';

const W94B_ADMIN_TABS = ['stats' => ['📈', 'Statistik', 'stats.view'], 'help' => ['📚', 'Hilfe-Wiki', 'help.edit']];
const W94B_ADMIN_ACTIONS = ['hw_save' => 'help.edit', 'hw_restore' => 'help.edit', 'hw_delete' => 'help.edit', 'hw_delete_lang' => 'help.edit', 'hw_cat_save' => 'help.edit', 'hw_cat_delete' => 'help.edit', 'hw_import' => 'help.edit'];

function admin_w94b_post(string $act, array $in): string {
    $me = current_user() ?? [];
    $uid = (int)($me['id'] ?? 0);
    try {
        switch ($act) {
            case 'hw_save': [$id, $rev] = hw_save($in, $uid); return 'Gespeichert (Version ' . $rev . ').';
            case 'hw_restore': [, $rev] = hw_restore((int)($in['rev_id'] ?? 0), $uid); return 'Version wiederhergestellt – als neue Version ' . $rev . '.';
            case 'hw_delete': hw_delete((int)($in['id'] ?? 0)); return 'Artikel gelöscht.';
            case 'hw_delete_lang':
                hw_delete_lang((int)($in['id'] ?? 0), hw_lang((string)($in['lang'] ?? ''), ''));
                return 'Sprachfassung gelöscht.';
            case 'hw_cat_save': hw_cat_save((string)($in['slug'] ?? ''), (string)($in['icon'] ?? ''), (int)($in['sort'] ?? 0), (array)($in['titles'] ?? [])); return 'Kategorie gespeichert.';
            case 'hw_cat_delete': hw_cat_delete(hw_slug((string)($in['slug'] ?? ''))); return 'Kategorie gelöscht (die Artikel bleiben, ohne Kategorie).';
            case 'hw_import':
                $files = []; $f = $_FILES['files'] ?? null;
                if ($f && is_array($f['name'] ?? null)) {
                    foreach ($f['name'] as $i => $name) {
                        if (($f['error'][$i] ?? 4) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'][$i])) continue;
                        $path = (string)(($f['full_path'][$i] ?? '') !== '' ? $f['full_path'][$i] : $name);
                        $files[$path] = (string)@file_get_contents((string)$f['tmp_name'][$i], false, null, 0, HW_IMPORT_MAX_BYTES + 1);
                    }
                }
                if (!$files) throw new HwError('Keine Dateien empfangen (PHP erlaubt meist höchstens 20 Dateien je Upload – dann in zwei Durchgängen).');
                $r = hw_import($files, $uid);
                audit('Hilfe-Wiki-Import', $r['cats'] . ' Kategorien, ' . $r['texts'] . ' Texte');
                return 'Import: ' . $r['cats'] . ' Kategorien, ' . $r['texts'] . ' Texte neu oder geändert, ' . $r['unchanged'] . ' unverändert'
                    . ($r['skipped'] ? ', übersprungen: ' . implode(', ', array_slice($r['skipped'], 0, 6)) : '') . ($r['notes'] ? '. Hinweise: ' . implode('; ', array_slice($r['notes'], 0, 4)) : '') . '.';
        }
    } catch (HwError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function w94b_form(string $act, string $tab, string $back = '', string $extra = ''): string {
    return '<form method="POST" action="admin.php"' . (strpos($extra, 'multipart') !== false ? ' enctype="multipart/form-data"' : '') . '><input type="hidden" name="tab" value="' . e($tab) . '"><input type="hidden" name="action" value="' . e($act) . '">'
        . ($back !== '' ? '<input type="hidden" name="back_q" value="' . e($back) . '">' : '');
}
function w94b_css(): void {
    echo '<style>.panel .btn-sm,.w9-actions .btn,.st-filter .btn{min-height:28px;display:inline-flex;align-items:center;box-sizing:border-box}.w9-tbl{width:100%;border-collapse:collapse;font-size:.85rem}.w9-tbl th,.w9-tbl td{border-bottom:1px solid var(--border-color);padding:6px;text-align:left;vertical-align:top}'
        . '.w9-tbl th{color:var(--text-muted);font-size:.8rem}.w9-scroll{overflow-x:auto}.w9-row{margin:8px 0}.w9-row label{display:block;font-size:.8rem;margin-bottom:3px;color:var(--text-muted)}'
        . '.w9-row input[type=text],.w9-row input[type=number],.w9-row input[type=date],.w9-row textarea,.w9-row select{width:100%;box-sizing:border-box;min-height:32px}.w9-row textarea{font-size:.85rem;line-height:1.5}'
        . '.w9-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;align-items:center}.w9-actions form{margin:0}.w9-check{display:flex;gap:8px;align-items:flex-start;min-height:28px;margin:8px 0}'
        . '.w9-st{font-size:.8rem;padding:1px 7px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}'
        . '.st-fig{margin:10px 0 0}.st-svg{display:block;width:100%;height:150px;border:1px solid var(--border-color);border-radius:6px;background:rgba(127,127,127,.05)}'
        . '.st-axis{display:flex;justify-content:space-between;gap:8px;font-size:.8rem;color:var(--text-muted);margin-top:4px;flex-wrap:wrap}'
        . '.st-bars{list-style:none;margin:8px 0 0;padding:0;display:grid;gap:6px}.st-bars li{display:grid;grid-template-columns:minmax(90px,30%) minmax(0,1fr) auto;gap:8px;align-items:center;font-size:.85rem}'
        . '.st-bl{overflow-wrap:anywhere}.st-bt{height:10px;background:rgba(127,127,127,.18);border-radius:5px;overflow:hidden}.st-bt i{display:block;height:100%;background:var(--accent-cyan)}'
        . '.st-det{margin-top:8px;font-size:.85rem}.st-det summary{cursor:pointer;min-height:28px;display:flex;align-items:center}.st-filter{display:flex;flex-wrap:wrap;gap:8px;align-items:end}'
        . '.st-filter label{display:flex;flex-direction:column;gap:3px;font-size:.8rem;color:var(--text-muted)}.st-note{font-size:.8rem;color:var(--text-muted);margin:6px 0 0}'
        . '.hw-diff{font-family:var(--font-mono,monospace);font-size:.8rem;border:1px solid var(--border-color);border-radius:6px;overflow:auto;max-height:420px}.hw-diff div{padding:1px 8px;white-space:pre-wrap;overflow-wrap:anywhere}'
        . '.hw-add{background:rgba(74,222,128,.14)}.hw-del{background:rgba(248,113,113,.16)}.hw-sign{display:inline-block;width:1.2em;color:var(--text-muted)}.sr{position:absolute;left:-9999px}'
        . '.hw-prev{max-height:340px;overflow:auto;border:1px solid var(--border-color);border-radius:6px;padding:8px 12px;line-height:1.55}</style>';
}

function admin_w94b_view(string $tab): void {
    w94b_css();
    if ($tab === 'stats') { admin_stats_view(); return; }
    admin_help_view();
}

// ======================= Statistik =======================
function admin_stats_export(): void {
    if (!can('stats.view')) { http_response_code(403); exit('Kein Zugriff.'); }
    [$from, $to] = stc_range($_GET);
    $d = stc_collect($from, $to, can('nsfw.view'));
    audit('Statistik-Export', $from . ' bis ' . $to);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="statistik-' . $from . '_' . $to . '.csv"');
    header('Cache-Control: no-store');
    echo stc_csv($d);
}

function admin_stats_view(): void {
    [$from, $to] = stc_range($_GET);
    $d = stc_collect($from, $to, can('nsfw.view'));
    $nf = fn($n) => number_format((int)$n, 0, ',', '.');
    $df = fn(string $d) => date('d.m.Y', strtotime($d . ' 12:00'));
    $days = (int)round((strtotime($to . ' 12:00') - strtotime($from . ' 12:00')) / 86400) + 1;
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('statistik', 22) . ' Statistik-Center</span></div>'
        . '<p class="st-note" style="margin:0 0 10px">Nur zusammengefasste Zahlen – keine Einzelpersonen, keine IP-Adressen, kein Besucher-Tracking. Zeitraum: <b>' . e($df($from)) . ' – ' . e($df($to)) . '</b> (' . $days . ' Tage).</p>'
        . '<form method="GET" action="admin.php" class="st-filter" aria-label="Zeitraum"><input type="hidden" name="tab" value="stats">'
        . '<label>Von<input type="date" name="from" value="' . e($from) . '" max="' . e(date('Y-m-d')) . '"></label><label>Bis<input type="date" name="to" value="' . e($to) . '" max="' . e(date('Y-m-d')) . '"></label>'
        . '<button class="btn btn-sm">Anwenden</button>';
    foreach ([7 => '7 Tage', 30 => '30 Tage', 90 => '90 Tage', 365 => '1 Jahr'] as $n => $l) echo '<a class="btn btn-sm" href="admin.php?tab=stats&amp;days=' . $n . '">' . e($l) . '</a>';
    echo '<span style="flex:1"></span><a class="btn btn-sm" href="admin.php?' . e(http_build_query(['tab' => 'stats', 'export' => 1, 'from' => $from, 'to' => $to])) . '">CSV</a></form>';
    if ($d['errors']) echo '<p class="st-note" role="status">Nicht verfügbar: ' . e(implode(', ', $d['errors'])) . '.</p>';
    echo '</div><div class="grid2">';

    // ---- Konten
    if ($u = $d['users']) {
        $vals = array_column($u['series'], 'total'); $new = array_column($u['series'], 'new');
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('freunde', 22) . ' Registrierte Konten</span></div><div class="kpis"><div class="kpi"><span class="k">Gesamt</span><span class="v">' . $nf($u['total']) . '</span></div><div class="kpi"><span class="k">Neu im Zeitraum</span><span class="v">' . $nf($u['new']) . '</span></div></div>'
            . '<figure class="st-fig">' . stc_svg_line($vals, 'Registrierte Konten im Zeitverlauf: von ' . $nf($vals[0] ?? 0) . ' auf ' . $nf(end($vals) ?: 0)) . '<div class="st-axis"><span>' . e($df($from)) . '</span><span>max. ' . $nf(max($vals ?: [0])) . '</span><span>' . e($df($to)) . '</span></div></figure>'
            . stc_details('Tabelle: Konten je Tag', ['Tag', 'Neu', 'Gesamt'], array_map(fn($r) => [$df($r['day']), $nf($r['new']), $nf($r['total'])], $u['series'])) . '</div>';
    }
    // ---- Aktiv
    if ($a = $d['active']) {
        $vals = array_column($a['series'], 'day_n');
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('status', 22) . ' Aktive Konten</span></div><div class="kpis"><div class="kpi"><span class="k">Heute</span><span class="v">' . $nf($a['today']) . '</span></div><div class="kpi"><span class="k">Letzte 7 Tage</span><span class="v">' . $nf($a['week']) . '</span></div></div>'
            . '<figure class="st-fig">' . stc_svg_line($vals, 'Aktive Konten je Tag', 'var(--accent-gold)') . '<div class="st-axis"><span>' . e($df($from)) . '</span><span>max. ' . $nf(max(array_filter($vals, fn($v) => $v !== null) ?: [0])) . '</span><span>' . e($df($to)) . '</span></div></figure>'
            . '<p class="st-note">Gezählt wird aus Sitzungen und letztem Login, als Tageszahl festgehalten (' . $a['days_with_data'] . ' von ' . count($a['series']) . ' Tagen mit Wert; Lücken = vor dem Statistik-Center).</p>'
            . stc_details('Tabelle: aktive Konten', ['Tag', 'am Tag', '7 Tage'], array_map(fn($r) => [$df($r['day']), $r['day_n'] === null ? '–' : $nf($r['day_n']), $r['week_n'] === null ? '–' : $nf($r['week_n'])], $a['series'])) . '</div>';
    }
    // ---- Downloads
    if ($dl = $d['downloads']) {
        $rows = array_map(fn($r) => [$r['project'] . ' ' . $r['version'], $r['downloads']], array_slice($dl, 0, 15));
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('downloads', 22) . ' Downloads je Version</span></div>' . stc_bars($rows, 'Downloads je Version')
            . '<p class="st-note">Aus den zwischengespeicherten GitHub-Release-Daten (kumuliert seit Veröffentlichung, unabhängig vom Zeitraum) – es wird nichts neu abgerufen.</p>'
            . stc_details('Tabelle: Downloads', ['Version', 'Datum', 'Downloads'], array_map(fn($r) => [$r['project'] . ' ' . $r['version'], $r['date'] !== '' ? $df($r['date']) : '–', $nf($r['downloads'])], $dl)) . '</div>';
    } else echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('downloads', 22) . ' Downloads je Version</span></div><p class="st-note">Noch keine zwischengespeicherten Release-Daten (öffne Changelog oder Downloads einmal).</p></div>';
    // ---- Marktplatz
    if ($m = $d['market']) {
        $rows = array_map(fn($r) => [$r['kind'] . ' (' . $nf($r['live']) . ' freigegeben)', $r['installs']], $m['kinds']);
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('marktplatz', 22) . ' Marktplatz</span></div><div class="kpis"><div class="kpi"><span class="k">Einträge</span><span class="v">' . $nf($m['items']) . '</span></div><div class="kpi"><span class="k">Installationen</span><span class="v">' . $nf($m['installs']) . '</span></div><div class="kpi"><span class="k">Neu im Zeitraum</span><span class="v">' . $nf($m['new']) . '</span></div></div>'
            . stc_bars($rows ?: [['–', 0]], 'Installationen je Art')
            . stc_details('Tabelle: Marktplatz', ['Art', 'Einträge', 'freigegeben', 'wartet', 'Installationen'], array_map(fn($r) => [$r['kind'], $nf($r['items']), $nf($r['live']), $nf($r['pending']), $nf($r['installs'])], $m['kinds'])) . '</div>';
    }
    // ---- Rückmeldungen
    if ($f = $d['feedback']) {
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('feedback', 22) . ' Rückmeldungen nach Status</span></div><div class="kpis"><div class="kpi"><span class="k">Gesamt</span><span class="v">' . $nf($f['total']) . '</span></div><div class="kpi"><span class="k">Neu im Zeitraum</span><span class="v">' . $nf($f['new']) . '</span></div></div>'
            . stc_bars(array_map(fn($r) => [$r['label'], $r['n']], $f['by_status']), 'Rückmeldungen nach Status')
            . stc_details('Tabelle: Rückmeldungen', ['Status', 'Anzahl'], array_map(fn($r) => [$r['label'], $nf($r['n'])], $f['by_status'])) . '</div>';
    }
    // ---- Community
    if ($c = $d['community']) {
        $rows = [['Nexus-Konten', $c['accounts']], ['Beiträge (ohne 18+)', $c['posts']], ['Clubs (ohne 18+)', $c['clubs']], ['Club-Mitgliedschaften', $c['club_members']], ['Club-Termine im Zeitraum', $c['events']]];
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('domains', 22) . ' Community &amp; Clubs</span></div><div class="kpis"><div class="kpi"><span class="k">Neue Nexus-Konten</span><span class="v">' . $nf($c['accounts_new']) . '</span></div><div class="kpi"><span class="k">Neue Beiträge</span><span class="v">' . $nf($c['posts_new']) . '</span></div></div>'
            . stc_bars($rows, 'Community in Zahlen')
            . stc_details('Tabelle: Community', ['Bereich', 'Anzahl'], array_map(fn($r) => [$r[0], $nf($r[1])], $rows)) . '</div>';
    }
    // ---- API
    if ($p = $d['api']) {
        $rows = [['Schlüssel gesamt', $p['keys']], ['im Zeitraum benutzt', $p['used_in_range']], ['nie benutzt', $p['never_used']], ['Aufrufe (gesamt)', $p['calls']]];
        echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('konnektor', 22) . ' API-Schlüssel</span></div>' . stc_bars($rows, 'API-Schlüssel in Zahlen')
            . '<p class="st-note">Nur Anzahlen – welche Person welchen Schlüssel nutzt, steht hier nicht.</p>'
            . stc_details('Tabelle: API', ['Zahl', 'Wert'], array_map(fn($r) => [$r[0], $nf($r[1])], $rows)) . '</div>';
    }
    // ---- 18+ (eine Gesamtzahl, nur mit dem 18+-Recht)
    if ($d['adult_total'] !== null) echo '<div class="panel sz-s"><div class="panel-title"><span>// 18+ ***</span></div><div class="kpis"><div class="kpi"><span class="k">Verified 18+ (Gesamt)</span><span class="v">' . $nf($d['adult_total']) . '</span></div></div><p class="st-note">Nur diese eine Zahl, nur mit dem Recht „NSFW-Inhalte immer sehen“; keine Verläufe, keine Aufteilung.</p></div>';
    echo '</div>';
}
/** Datentabelle als Rückfall für jedes Diagramm */
function stc_details(string $summary, array $head, array $rows): string {
    $h = '<details class="st-det"><summary>' . e($summary) . '</summary><div class="w9-scroll" style="max-height:300px;overflow:auto"><table class="w9-tbl"><thead><tr>' . implode('', array_map(fn($c) => '<th scope="col">' . e($c) . '</th>', $head)) . '</tr></thead><tbody>';
    foreach ($rows as $r) $h .= '<tr>' . implode('', array_map(fn($c) => '<td>' . e((string)$c) . '</td>', $r)) . '</tr>';
    return $h . '</tbody></table></div></details>';
}

// ======================= Hilfe-Wiki =======================
function admin_help_view(): void {
    $cats = hw_cats('de');
    $slug = hw_slug((string)($_GET['a'] ?? ''));
    $new = !empty($_GET['new']);
    $lang = hw_lang((string)($_GET['l'] ?? 'de'));
    $list = hw_list('de', true);
    echo '<div class="grid2">';
    // ---- Liste
    $langs = array_keys(HW_LANGS);
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('hilfe', 22) . ' Hilfe-Artikel</span></div><div class="w9-actions" style="margin:0 0 8px"><a class="btn btn-sm btn-gold" href="admin.php?tab=help&amp;new=1">＋ Neuer Artikel</a><a class="btn btn-sm" href="hilfe.php" target="_blank" rel="noopener">Wiki ansehen ↗</a></div>'
        . '<div class="w9-scroll"><table class="w9-tbl"><thead><tr><th scope="col">Kennung</th><th scope="col">Titel</th><th scope="col">Kategorie</th><th scope="col">Sprachen</th><th scope="col">Stand</th></tr></thead><tbody>';
    if (!$list) echo '<tr><td colspan="5" class="muted">Noch keine Artikel – lege einen an oder importiere die Hilfe der App (unten).</td></tr>';
    $catTitle = array_column($cats, 'title', 'slug');
    foreach ($list as $a) {
        echo '<tr><td><a href="admin.php?tab=help&amp;a=' . e($a['slug']) . '&amp;l=' . e($a['langs'][0] ?? 'de') . '">' . e($a['slug']) . '</a></td><td>' . e($a['title']) . ($a['hidden'] ? ' <span class="w9-st">versteckt</span>' : '') . '</td><td>' . e($catTitle[$a['cat']] ?? '–') . '</td><td>';
        foreach ($langs as $l) echo in_array($l, $a['langs'], true) ? '<a class="w9-st" style="margin-right:4px" href="admin.php?tab=help&amp;a=' . e($a['slug']) . '&amp;l=' . $l . '">' . strtoupper($l) . '</a>' : '<span class="w9-st" style="margin-right:4px;opacity:.55" title="fehlt">' . strtoupper($l) . ' –</span>';
        $t = hw_get($a['slug'], 'de', true);
        echo '</td><td>' . ($t ? e(date('d.m.Y', (int)$t['text']['updated'])) : '') . '</td></tr>';
    }
    echo '</tbody></table></div></div>';

    // ---- Bearbeiten
    if ($new || $slug !== '') {
        $a = $slug !== '' ? hw_article_row($slug) : null;
        $texts = $a ? hw_texts((int)$a['id']) : [];
        $cur = $texts[$lang] ?? null;
        $v = $cur ?: ['title' => '', 'summary' => '', 'keywords' => '', 'body' => '', 'rev' => 0];
        $back = 'a=' . ($slug !== '' ? $slug : '') . '&l=' . $lang;
        echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('ghostpad', 22) . ' ' . ($a ? 'Artikel „' . e($a['slug']) . '“ – ' . e(HW_LANGS[$lang]) : 'Neuer Artikel') . '</span></div>';
        if ($a) { echo '<div class="w9-actions" style="margin:0 0 8px">'; foreach (HW_LANGS as $l => $n) echo '<a class="btn btn-sm' . ($l === $lang ? ' btn-gold' : '') . '" href="admin.php?tab=help&amp;a=' . e($a['slug']) . '&amp;l=' . $l . '">' . e($n) . (isset($texts[$l]) ? '' : ' (neu)') . '</a>'; echo '<a class="btn btn-sm" href="hilfe.php?a=' . e($a['slug']) . '&amp;l=' . $lang . '" target="_blank" rel="noopener">Ansehen ↗</a></div>'; }
        echo w94b_form('hw_save', 'help', $back)
            . '<div class="w9-row"><label>Kennung (Adresse, a–z 0–9 -)' . '<input type="text" name="slug" maxlength="60" required value="' . e($a['slug'] ?? '') . '"' . ($a ? ' readonly' : '') . ' pattern="[a-z0-9-]+"></label></div>'
            . '<div class="w9-row"><label>Sprache<select name="lang">' . implode('', array_map(fn($k, $n) => '<option value="' . $k . '"' . ($k === $lang ? ' selected' : '') . '>' . e($n) . '</option>', array_keys(HW_LANGS), HW_LANGS)) . '</select></label></div>'
            . '<div class="w9-row"><label>Titel<input type="text" name="title" maxlength="120" required value="' . e($v['title']) . '"></label></div>'
            . '<div class="w9-row"><label>Zusammenfassung (eine Zeile)<input type="text" name="summary" maxlength="300" value="' . e($v['summary']) . '"></label></div>'
            . '<div class="w9-row"><label>Stichwörter (für die Suche, mit Leerzeichen)<input type="text" name="keywords" maxlength="400" value="' . e($v['keywords']) . '"></label></div>'
            . '<div class="w9-row"><label>Text (kleines Markdown: ## Überschrift, - Liste, **fett**, *kursiv*, `Code`, [Text](https://…), Verweis auf Artikel: [[kennung]] oder [[kennung|Text]]; höchstens ' . HW_MAX_BODY . ' Zeichen)<textarea name="body" rows="16" maxlength="' . (HW_MAX_BODY * 2) . '">' . e($v['body']) . '</textarea></label></div>'
            . '<div class="w9-row"><label>Kategorie<select name="cat"><option value="">– keine –</option>' . implode('', array_map(fn($c) => '<option value="' . e($c['slug']) . '"' . (($a['cat'] ?? '') === $c['slug'] ? ' selected' : '') . '>' . e($c['icon'] . ' ' . $c['title']) . '</option>', $cats)) . '</select></label></div>'
            . '<div class="w9-row"><label>Symbol (Emoji)<input type="text" name="icon" maxlength="8" value="' . e($a['icon'] ?? '') . '"></label></div>'
            . '<div class="w9-row"><label>Reihenfolge (kleiner = weiter oben)<input type="number" name="sort" min="0" max="9999" value="' . (int)($a['sort'] ?? 100) . '"></label></div>'
            . '<label class="w9-check"><input type="checkbox" name="hidden" value="1"' . (!empty($a['hidden']) ? ' checked' : '') . '> versteckt (nur mit diesem Recht sichtbar)</label>'
            . '<div class="w9-row"><label>Notiz zur Änderung (optional)<input type="text" name="note" maxlength="120"></label></div>'
            . '<div class="w9-actions"><button class="btn btn-gold">Speichern</button></div></form>';
        if ($a) {
            echo '<div class="w9-actions">' . w94b_form('hw_delete_lang', 'help', $back) . '<input type="hidden" name="id" value="' . (int)$a['id'] . '"><input type="hidden" name="lang" value="' . e($lang) . '"><button class="btn btn-sm" onclick="return confirm(\'Diese Sprachfassung löschen?\')"' . ($cur ? '' : ' disabled') . '>Sprachfassung löschen</button></form>'
                . w94b_form('hw_delete', 'help') . '<input type="hidden" name="id" value="' . (int)$a['id'] . '"><button class="btn btn-sm btn-danger" onclick="return confirm(\'Den ganzen Artikel mit allen Sprachen und Versionen löschen?\')">Artikel löschen</button></form></div>';
        }
        if ($cur) echo '<h3 style="margin:16px 0 6px;font-size:.9rem">Vorschau</h3><div class="hw-prev" data-no-i18n>' . hw_md((string)$cur['body'], $lang) . '</div>';
        // ---- Versionen
        if ($a && $cur) {
            $revs = hw_revs((int)$a['id'], $lang);
            echo '<h3 style="margin:16px 0 6px;font-size:.9rem">Versionen (' . count($revs) . ')</h3><div class="w9-scroll"><table class="w9-tbl"><thead><tr><th scope="col">Version</th><th scope="col">Datum</th><th scope="col">Titel</th><th scope="col">Notiz</th><th scope="col"></th></tr></thead><tbody>';
            foreach ($revs as $r) {
                echo '<tr><td>' . (int)$r['rev'] . ((int)$r['rev'] === (int)$cur['rev'] ? ' <span class="w9-st">aktuell</span>' : '') . '</td><td>' . e(date('d.m.Y H:i', (int)$r['saved'])) . '</td><td>' . e($r['title']) . '</td><td>' . e($r['note']) . '</td><td>';
                if ((int)$r['rev'] !== (int)$cur['rev']) echo '<a class="btn btn-sm" href="admin.php?tab=help&amp;a=' . e($a['slug']) . '&amp;l=' . e($lang) . '&amp;diff=' . (int)$r['id'] . '#diff">Vergleichen</a> ' . w94b_form('hw_restore', 'help', $back) . '<input type="hidden" name="rev_id" value="' . (int)$r['id'] . '"><button class="btn btn-sm">Wiederherstellen</button></form>';
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
            if (isset($_GET['diff']) && ($dr = hw_rev((int)$_GET['diff'])) && (int)$dr['article_id'] === (int)$a['id'] && $dr['lang'] === $lang) {
                echo '<h3 id="diff" style="margin:16px 0 6px;font-size:.9rem">Unterschied: Version ' . (int)$dr['rev'] . ' → aktuell (' . (int)$cur['rev'] . ')</h3><p class="st-note">Rot = nur in Version ' . (int)$dr['rev'] . ', grün = nur in der aktuellen Fassung.</p>'
                    . hw_diff_html(hw_diff((string)$dr['title'] . "\n" . $dr['body'], (string)$cur['title'] . "\n" . $cur['body']));
            }
        }
        echo '</div>';
    }

    // ---- Kategorien
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('seiten', 22) . ' Kategorien</span></div>';
    foreach ($cats as $c) {
        echo w94b_form('hw_cat_save', 'help') . '<fieldset style="border:1px solid var(--border-color);border-radius:6px;margin:0 0 8px;padding:8px"><legend>' . gn_sym((string)$c['icon']) . ' ' . e($c['slug']) . '</legend><input type="hidden" name="slug" value="' . e($c['slug']) . '">'
            . '<div class="w9-row"><label>Symbol<input type="text" name="icon" maxlength="8" value="' . e($c['icon']) . '"></label></div><div class="w9-row"><label>Reihenfolge<input type="number" name="sort" min="0" max="999" value="' . (int)$c['sort'] . '"></label></div>';
        foreach (HW_LANGS as $l => $n) echo '<div class="w9-row"><label>Titel ' . e($n) . '<input type="text" name="titles[' . $l . ']" maxlength="60" value="' . e($c['titles'][$l] ?? '') . '"></label></div>';
        echo '<div class="w9-actions"><button class="btn btn-sm">Speichern</button></form>' . w94b_form('hw_cat_delete', 'help') . '<input type="hidden" name="slug" value="' . e($c['slug']) . '"><button class="btn btn-sm" onclick="return confirm(\'Kategorie löschen? Die Artikel bleiben.\')">Löschen</button></form></div></fieldset>';
    }
    echo '<h3 style="font-size:.9rem;margin:10px 0 4px">Neue Kategorie</h3>' . w94b_form('hw_cat_save', 'help')
        . '<div class="w9-row"><label>Kennung<input type="text" name="slug" maxlength="60" required pattern="[a-z0-9-]+"></label></div><div class="w9-row"><label>Symbol<input type="text" name="icon" maxlength="8"></label></div><div class="w9-row"><label>Reihenfolge<input type="number" name="sort" min="0" max="999" value="100"></label></div>';
    foreach (HW_LANGS as $l => $n) echo '<div class="w9-row"><label>Titel ' . e($n) . '<input type="text" name="titles[' . $l . ']" maxlength="60"></label></div>';
    echo '<div class="w9-actions"><button class="btn btn-sm btn-gold">＋ Anlegen</button></div></form></div>';

    // ---- Import
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('ghostdrop', 22) . ' Import aus der App-Hilfe</span></div>'
        . '<p class="st-note" style="margin:0 0 8px">Lade die Dateien der Offline-Hilfe der App hoch: <code>index.json</code> und die Ordner <code>de/</code>, <code>en/</code> (… <code>fr/</code>, <code>ja/</code>) mit den <code>.md</code>-Dateien – am einfachsten den Ordner <code>renderer/help</code> wählen. Gelesen werden nur die hochgeladenen Dateien. Vorhandene Artikel werden nur bei geändertem Text aktualisiert (neue Version, Rückgängig über „Wiederherstellen“). 18+-Details werden entfernt. PHP erlaubt meist höchstens 20 Dateien je Upload – dann in zwei Durchgängen (erst <code>index.json</code> + eine Sprache, dann die nächste).</p>'
        . w94b_form('hw_import', 'help', '', 'multipart')
        . '<div class="w9-row"><label>Ordner wählen<input type="file" name="files[]" multiple webkitdirectory></label></div><div class="w9-row"><label>… oder einzelne Dateien<input type="file" name="files[]" multiple accept=".md,.json"></label></div>'
        . '<div class="w9-actions"><button class="btn btn-sm btn-gold">Importieren</button></div></form></div>';
    echo '</div>';
}
