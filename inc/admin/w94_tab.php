<?php
/**
 * Admin-Zentrale 9.4 – „💡 Rückmeldungen“ (Recht feedback.manage) und „🗄 Archiv“ (Recht archive.manage).
 *  Rückmeldungen: Warteschlange der Ideen/Fehler, Status setzen (neu, geprüft, geplant, erledigt, abgelehnt), antworten, Duplikate zusammenführen,
 *                 ausblenden/freigeben, löschen. Screenshots öffnen nur hier und für die meldende Person.
 *  Archiv:        Versionshinweise der Webseite und Ankündigungen schreiben (die Programm-Versionen kommen aus den GitHub-Releases).
 * Logik: inc/modules/feedback.php, inc/modules/archive.php. Aktionen → Rechte in W94_ADMIN_ACTIONS (admin.php prüft sie vor dem Ausführen).
 */
require_once __DIR__ . '/../modules/feedback.php';
require_once __DIR__ . '/../modules/archive.php';

const W94_ADMIN_TABS = ['feedback' => ['💡', 'Rückmeldungen', 'feedback.manage'], 'archive' => ['🗄', 'Archiv', 'archive.manage']];
const W94_ADMIN_ACTIONS = ['fb_status' => 'feedback.manage', 'fb_reply' => 'feedback.manage', 'fb_merge' => 'feedback.manage', 'fb_unmerge' => 'feedback.manage', 'fb_mod' => 'feedback.manage',
    'ar_save' => 'archive.manage', 'ar_delete' => 'archive.manage'];

function admin_w94_post(string $act, array $in): string {
    $me = current_user() ?? [];
    try {
        switch ($act) {
            case 'fb_status': return fb_set_status((int)($in['id'] ?? 0), (string)($in['status'] ?? ''), $me);
            case 'fb_reply':
                $m = fb_reply((int)($in['id'] ?? 0), (string)($in['text'] ?? ''), $me);
                if (!empty($in['status']) && isset(FB_STATUS[(string)$in['status']])) fb_set_status((int)$in['id'], (string)$in['status'], $me);
                return $m;
            case 'fb_merge': return fb_merge((int)($in['id'] ?? 0), (int)($in['target'] ?? 0), $me);
            case 'fb_unmerge': return fb_unmerge((int)($in['id'] ?? 0), $me);
            case 'fb_mod': return fb_moderate((int)($in['id'] ?? 0), (string)($in['do'] ?? ''), $me);
            case 'ar_save':
                [$id, $hint] = ar_note_save($in, $me, (int)($in['id'] ?? 0));
                return 'Eintrag #' . $id . ' gespeichert.' . ($hint !== '' ? ' ' . $hint : '');
            case 'ar_delete': ar_note_delete((int)($in['id'] ?? 0)); return 'Eintrag gelöscht.';
        }
    } catch (FbError | ArError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function w94_form(string $act, string $tab, string $extra = ''): string {
    return '<form method="POST" action="admin.php"><input type="hidden" name="tab" value="' . e($tab) . '"><input type="hidden" name="action" value="' . e($act) . '">' . $extra;
}

function admin_w94_view(string $tab): void {
    echo '<style>.w9-tbl{width:100%;border-collapse:collapse;font-size:.85rem}.w9-tbl th,.w9-tbl td{border-bottom:1px solid var(--border-color);padding:6px;text-align:left;vertical-align:top}'
        . '.w9-tbl th{color:var(--text-muted);font-size:.75rem}.w9-scroll{overflow-x:auto}.w9-row{margin:8px 0}.w9-row label{display:block;font-size:.8rem;margin-bottom:3px;color:var(--text-muted)}'
        . '.w9-row input[type=text],.w9-row input[type=number],.w9-row input[type=date],.w9-row textarea,.w9-row select{width:100%;box-sizing:border-box;min-height:32px}.w9-row textarea{font-size:.85rem;line-height:1.5}'
        . '.w9-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;align-items:center}.w9-actions form{margin:0}.w9-check{display:flex;gap:8px;align-items:flex-start;min-height:28px;margin:8px 0}'
        . '.w9-st{font-size:.75rem;padding:1px 7px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}.w9-text{white-space:pre-wrap;overflow-wrap:anywhere;max-height:260px;overflow:auto;font-size:.88rem;line-height:1.5}'
        . '.w9-actions select,.w9-actions input[type=search]{width:auto;min-width:150px}.w9-reply{border-left:3px solid var(--accent-cyan);padding:4px 0 4px 10px;margin:8px 0;font-size:.85rem}.w9-shot{max-width:100%;height:auto;border:1px solid var(--border-color);border-radius:6px}</style>';
    if ($tab === 'archive') { admin_w94_archive(); return; }
    admin_w94_feedback();
}

function admin_w94_feedback(): void {
    $c = fb_counts();
    $f = ['kind' => (string)($_GET['kind'] ?? ''), 'product' => (string)($_GET['product'] ?? ''), 'status' => (string)($_GET['status'] ?? ''), 'q' => trim((string)($_GET['q'] ?? '')), 'hold' => !empty($_GET['hold']) ? 1 : 0, 'team' => 1, 'sort' => 'new'];
    $me = current_user(); $uid = (int)($me['id'] ?? 0);
    $list = fb_list($f, $uid, true, 150);
    $sel = isset($_GET['id']) ? fb_view((int)$_GET['id'], $uid, true) : null;
    $stl = FB_STATUS;
    echo '<div class="kpis"><div class="kpi"><span class="k">Neu</span><span class="v"' . ($c['new'] ? ' style="color:var(--accent-gold)"' : '') . '>' . $c['new'] . '</span></div><div class="kpi"><span class="k">Zu prüfen (Wortfilter)</span><span class="v">' . $c['held'] . '</span></div>'
        . '<div class="kpi"><span class="k">Offen</span><span class="v">' . $c['open'] . '</span></div><div class="kpi"><span class="k">Ideen / Fehler</span><span class="v small">' . $c['ideas'] . ' / ' . $c['bugs'] . '</span></div>'
        . '<div class="kpi"><span class="k">Seite</span><span class="v small"><a href="feedback.php">feedback.php ↗</a></span></div></div>';
    echo '<div class="grid2">';
    // ---- Filter + Liste
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('eingang', 22) . ' Warteschlange</span></div><form method="GET" action="admin.php" class="w9-actions"><input type="hidden" name="tab" value="feedback">'
        . '<select name="kind" aria-label="Art"><option value="">alle Arten</option>' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ($f['kind'] === $k ? ' selected' : '') . '>' . e($l) . '</option>', array_keys(FB_KINDS), FB_KINDS)) . '</select>'
        . '<select name="product" aria-label="Produkt"><option value="">alle Produkte</option>' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ($f['product'] === $k ? ' selected' : '') . '>' . e($l) . '</option>', array_keys(FB_PRODUCTS), FB_PRODUCTS)) . '</select>'
        . '<select name="status" aria-label="Status"><option value="">alle Stände</option>' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ($f['status'] === $k ? ' selected' : '') . '>' . e($l) . '</option>', array_keys($stl), $stl)) . '</select>'
        . '<input type="search" name="q" value="' . e($f['q']) . '" maxlength="60" placeholder="Suche" aria-label="Suche" style="min-height:32px">'
        . '<label class="w9-check" style="margin:0"><input type="checkbox" name="hold" value="1"' . ($f['hold'] ? ' checked' : '') . '> nur zurückgehaltene/ausgeblendete</label><button class="btn btn-sm">Filtern</button></form>'
        . '<div class="w9-scroll"><table class="w9-tbl"><tr><th>#</th><th>Art</th><th>Produkt</th><th>Titel</th><th>Stimmen</th><th>Status</th><th>Datum</th></tr>';
    if (!$list) echo '<tr><td colspan="7" class="muted">Nichts gefunden.</td></tr>';
    foreach ($list as $x) {
        echo '<tr><td><a href="admin.php?tab=feedback&amp;id=' . (int)$x['id'] . '">#' . (int)$x['id'] . '</a></td><td>' . e(FB_KINDS[$x['kind']] ?? '') . '</td><td>' . e(FB_PRODUCTS[$x['product']] ?? '') . '</td>'
            . '<td>' . e($x['title']) . ($x['hold'] ? ' <span class="w9-st" style="color:var(--accent-gold)">' . e(FB_HOLD[$x['hold']]) . '</span>' : '') . ($x['merged_into'] ? ' <span class="muted small">→ #' . (int)$x['merged_into'] . '</span>' : '') . '</td>'
            . '<td>' . (int)$x['votes'] . '</td><td><span class="w9-st">' . e($stl[$x['status']] ?? $x['status']) . '</span></td><td>' . e(date('d.m.Y', $x['created'])) . '</td></tr>';
    }
    echo '</table></div></div>';
    // ---- Ausgewählte Meldung
    if ($sel) {
        $id = (int)$sel['id'];
        echo '<div class="panel sz-l"><div class="panel-title"><span>// ' . e(FB_KINDS[$sel['kind']] ?? '') . ' #' . $id . ' · ' . e(FB_PRODUCTS[$sel['product']] ?? '') . '</span></div>'
            . '<b>' . e($sel['title']) . '</b><div class="muted small">von ' . e($sel['author']) . ' · ' . e(date('d.m.Y H:i', $sel['created'])) . ($sel['app_version'] !== '' ? ' · Version ' . e($sel['app_version']) : '') . ' · ' . (int)$sel['votes'] . ' Stimmen</div>'
            . '<div class="w9-text">' . e($sel['body']) . '</div>'
            . ($sel['has_shot'] ? '<p><a href="feedback.php?shot=' . $id . '" target="_blank" rel="noopener"><img class="w9-shot" src="feedback.php?shot=' . $id . '" alt="Screenshot der Meldung" loading="lazy" style="max-height:320px"></a></p>' : '');
        foreach ($sel['replies'] as $r) echo '<div class="w9-reply"><span class="muted small">' . e(date('d.m.Y H:i', $r['created'])) . '</span><br>' . nl2br(e($r['body'])) . '</div>';
        echo w94_form('fb_reply', 'feedback', '<input type="hidden" name="id" value="' . $id . '">')
            . '<div class="w9-row"><label for="fb-r">Antwort an die Person (öffentlich sichtbar, wo die Meldung sichtbar ist)</label><textarea id="fb-r" name="text" rows="4" maxlength="2000" required></textarea></div>'
            . '<div class="w9-actions"><select name="status" aria-label="Status dazu setzen"><option value="">Status unverändert</option>' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '">' . e($l) . '</option>', array_keys($stl), $stl)) . '</select><button class="btn btn-gold">Antworten</button></div></form>';
        echo '</div>';
        echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('einstellungen', 22) . ' Bearbeiten</span></div>'
            . w94_form('fb_status', 'feedback', '<input type="hidden" name="id" value="' . $id . '">') . '<div class="w9-row"><label for="fb-s">Status</label><select id="fb-s" name="status">' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ($sel['status'] === $k ? ' selected' : '') . '>' . e($l) . '</option>', array_keys($stl), $stl)) . '</select></div><button class="btn btn-sm">Status setzen</button></form>'
            . w94_form('fb_merge', 'feedback', '<input type="hidden" name="id" value="' . $id . '">') . '<div class="w9-row"><label for="fb-m">Duplikat von # (Ziel)</label><input type="number" id="fb-m" name="target" min="1" required></div><button class="btn btn-sm">Zusammenführen</button></form>'
            . ($sel['merged_into'] ? w94_form('fb_unmerge', 'feedback', '<input type="hidden" name="id" value="' . $id . '">') . '<button class="btn btn-sm" style="margin-top:8px">Zusammenführung lösen</button></form>' : '')
            . '<div class="w9-actions">' . w94_form('fb_mod', 'feedback', '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="do" value="' . ($sel['hold'] ? 'unhide' : 'hide') . '">') . '<button class="btn btn-sm">' . ($sel['hold'] ? 'Freigeben' : 'Ausblenden') . '</button></form>'
            . w94_form('fb_mod', 'feedback', '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="do" value="delete">') . '<button class="btn btn-sm" onclick="return confirm(\'Meldung endgültig löschen?\')">Löschen</button></form></div></div>';
    }
    echo '</div>';
}

function admin_w94_archive(): void {
    $notes = ar_notes_all();
    $cur = isset($_GET['edit']) ? ar_note((int)$_GET['edit']) : null;
    $prod = $cur['product'] ?? 'web';
    echo '<div class="kpis"><div class="kpi"><span class="k">Eigene Einträge</span><span class="v">' . count($notes) . '</span></div><div class="kpi"><span class="k">Quellen</span><span class="v small">GitHub-Releases + diese Einträge</span></div>'
        . '<div class="kpi"><span class="k">Seite</span><span class="v small"><a href="archiv.php">archiv.php ↗</a></span></div></div>';
    echo '<div class="grid2"><div class="panel sz-l"><div class="panel-title"><span>// ' . gn_img('ghostpad', 22) . ' ' . ($cur ? 'Eintrag #' . (int)$cur['id'] : 'Neuer Eintrag') . '</span></div>'
        . w94_form('ar_save', 'archive', '<input type="hidden" name="id" value="' . ($cur ? (int)$cur['id'] : 0) . '">')
        . '<div class="w9-row"><label for="ar-p">Art</label><select id="ar-p" name="product"><option value="web"' . ($prod === 'web' ? ' selected' : '') . '>Webseite (Versionshinweis)</option><option value="news"' . ($prod === 'news' ? ' selected' : '') . '>Ankündigung</option></select></div>'
        . '<div class="w9-row"><label for="ar-t">Titel</label><input type="text" id="ar-t" name="title" minlength="4" maxlength="140" required value="' . e($cur['title'] ?? '') . '"></div>'
        . '<div class="w9-row"><label for="ar-d">Datum</label><input type="date" id="ar-d" name="date" required value="' . e($cur ? date('Y-m-d', (int)$cur['ts']) : date('Y-m-d')) . '"></div>'
        . '<div class="w9-row"><label for="ar-b">Text (Markdown-lite: <code>### Überschrift</code>, <code>- Liste</code>, <code>**fett**</code>, <code>`Code`</code>, <code>[Text](https://…)</code>)</label><textarea id="ar-b" name="body" rows="12" minlength="10" maxlength="20000" required>' . e($cur['body'] ?? '') . '</textarea></div>'
        . '<p class="muted small">Details zu 🔞-Funktionen gehören nicht hierher – Zeilen mit 🔞 werden beim Speichern zu „🔞 ***“.</p>'
        . '<label class="w9-check"><input type="checkbox" name="published" value="1"' . (!$cur || (int)$cur['published'] ? ' checked' : '') . '> Veröffentlicht (sonst Entwurf)</label>'
        . '<div class="w9-actions"><button class="btn btn-gold">Speichern</button>' . ($cur ? '<a class="btn" href="admin.php?tab=archive">＋ Neuer Eintrag</a>' : '') . '</div></form></div>';
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('m-quellen', 22) . ' Hinweis</span></div><p class="muted small">Versionen von VRC Nexus, D2 Nexus und Discord-Bot kommen automatisch aus den GitHub-Releases (Zwischenspeicher 30 Minuten) – sie werden hier nicht doppelt gepflegt. '
        . 'Eigene Einträge sind für Webseiten-Neuerungen und Ankündigungen gedacht. Jeder Eintrag hat einen Dauerlink <code>archiv.php?p=web&amp;v=&lt;kürzel&gt;</code>.</p></div>';
    echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('seiten', 22) . ' Eigene Einträge</span></div><div class="w9-scroll"><table class="w9-tbl"><tr><th>Datum</th><th>Art</th><th>Titel</th><th>Dauerlink</th><th>Status</th><th></th></tr>';
    if (!$notes) echo '<tr><td colspan="6" class="muted">Noch keine eigenen Einträge.</td></tr>';
    foreach ($notes as $n) {
        $link = 'archiv.php?p=' . rawurlencode($n['product']) . '&v=' . rawurlencode($n['slug']);
        echo '<tr><td>' . e(date('d.m.Y', (int)$n['ts'])) . '</td><td>' . e(AR_PRODUCTS[$n['product']][1] ?? $n['product']) . '</td><td>' . e($n['title']) . '</td><td><a href="' . e($link) . '">' . e($n['slug']) . '</a></td>'
            . '<td>' . ((int)$n['published'] ? 'veröffentlicht' : 'Entwurf') . '</td><td><div class="w9-actions" style="margin:0"><a class="btn btn-sm" href="admin.php?tab=archive&amp;edit=' . (int)$n['id'] . '">Bearbeiten</a>'
            . w94_form('ar_delete', 'archive', '<input type="hidden" name="id" value="' . (int)$n['id'] . '">') . '<button class="btn btn-sm" title="Löschen" aria-label="Löschen" onclick="return confirm(\'Eintrag löschen?\')">' . gn_ui('loeschen') . '</button></form></div></td></tr>';
    }
    echo '</table></div></div></div>';
}
