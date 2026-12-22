<?php
/**
 * Admin-Zentrale 9.3 – „📰 Newsletter“ (Recht newsletter.manage) und „🤝 Kollab-Suche“ (Recht collab.moderate).
 *  Newsletter: Ausgabe schreiben (Markdown-lite), Vorschau (genau wie die Mail, im abgeschotteten iframe), Testmail an die eigene
 *  Konto-Adresse, Versand starten/anhalten (verschickt in Teilen über die Aufgabe „newsletter“), Versand-Protokoll, Einstellungen.
 *  Kollab-Suche: Warteschlange gemeldeter bzw. vom Wortfilter angehaltener Gesuche – ausblenden, freigeben, Meldungen erledigen, löschen.
 * Logik: inc/modules/newsletter.php, inc/modules/collab.php.
 */
require_once __DIR__ . '/../modules/newsletter.php';
require_once __DIR__ . '/../modules/collab.php';
require_once __DIR__ . '/../core/tasks.php';

const CM_ADMIN_TABS = ['newsletter' => ['📰', 'Newsletter', 'newsletter.manage'], 'collab' => ['🤝', 'Kollab-Suche', 'collab.moderate']];
const NEWS_ADMIN_ACTIONS = ['news_save', 'news_preview', 'news_test', 'news_queue', 'news_pause', 'news_resume', 'news_delete', 'news_settings', 'news_new'];
const CB_ADMIN_ACTIONS = ['cb_mod'];

function admin_community_post(string $act, array $in): string {
    $me = current_user() ?? [];
    try {
        switch ($act) {
            case 'news_new': unset($_SESSION['news_issue'], $_SESSION['news_preview']); return '';
            case 'news_save': case 'news_preview':
                $id = news_issue_save($in, $me);
                $_SESSION['news_issue'] = $id; $_SESSION['news_preview'] = $act === 'news_preview';
                return $act === 'news_preview' ? 'Entwurf gespeichert – Vorschau unten.' : 'Entwurf gespeichert.';
            case 'news_test':
                $id = news_issue_save($in, $me); $_SESSION['news_issue'] = $id;
                return news_issue_test($id, $me);
            case 'news_queue':
                if (empty($in['confirm'])) throw new NewsError('Bitte bestätigen, dass die Ausgabe an alle bestätigten Adressen gehen soll.');
                $n = news_issue_queue((int)($in['id'] ?? 0), $me);
                unset($_SESSION['news_issue'], $_SESSION['news_preview']);
                return 'Versand gestartet: ' . $n . ' Empfänger. Die Aufgabe „Newsletter-Versand“ schickt in Teilen (' . news_cfg()['batch'] . ' je Lauf, höchstens ' . news_cfg()['per_hour'] . ' je Stunde).';
            case 'news_pause': case 'news_resume':
                news_issue_pause((int)($in['id'] ?? 0), $act === 'news_pause', $me);
                return $act === 'news_pause' ? 'Versand angehalten.' : 'Versand läuft weiter.';
            case 'news_delete':
                news_issue_delete((int)($in['id'] ?? 0), $me);
                unset($_SESSION['news_issue'], $_SESSION['news_preview']);
                return 'Entwurf gelöscht.';
            case 'news_settings':
                news_cfg_save($in);
                audit('Newsletter: Einstellungen gespeichert');
                return 'Einstellungen gespeichert.';
            case 'cb_mod':
                $do = (string)($in['do'] ?? '');
                if (!in_array($do, ['hide', 'unhide', 'dismiss', 'delete'], true)) throw new CbError('Unbekannte Aktion.');
                return cb_mod((int)($in['id'] ?? 0), $do, (string)($in['note'] ?? ''));
        }
    } catch (NewsError | CbError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

function cm_form(string $act, string $tab, string $extra = ''): string {
    return '<form method="POST" action="admin.php"><input type="hidden" name="tab" value="' . e($tab) . '"><input type="hidden" name="action" value="' . e($act) . '">' . $extra;
}

function admin_community_view(string $tab): void {
    echo '<style>.cm-tbl{width:100%;border-collapse:collapse;font-size:.85rem}.cm-tbl th,.cm-tbl td{border-bottom:1px solid var(--border-color);padding:6px;text-align:left;vertical-align:top}'
        . '.cm-tbl th{color:var(--text-muted);font-size:.75rem}.cm-scroll{overflow-x:auto}.cm-row{margin:8px 0}.cm-row label{display:block;font-size:.8rem;margin-bottom:3px;color:var(--text-muted)}'
        . '.cm-row input[type=text],.cm-row input[type=email],.cm-row input[type=number],.cm-row textarea{width:100%;box-sizing:border-box;min-height:32px}.cm-row textarea{font-family:var(--font-mono,monospace);font-size:.85rem;line-height:1.5}'
        . '.cm-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;align-items:center}.cm-actions form{margin:0}.cm-check{display:flex;gap:8px;align-items:flex-start;min-height:28px;margin:8px 0}'
        . '.cm-prev{width:100%;min-height:420px;border:1px solid var(--border-color);border-radius:8px;background:#f4f6f8}.cm-help code{font-size:.8rem}.cm-st{font-size:.75rem;padding:1px 7px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}'
        . '.cm-rep{margin:4px 0;font-size:.85rem}.cm-text{white-space:pre-wrap;overflow-wrap:anywhere;max-height:220px;overflow:auto;font-size:.85rem;line-height:1.5}</style>';
    if ($tab === 'collab') { admin_collab_view(); return; }
    $c = news_cfg(); $n = news_counts();
    if (isset($_GET['edit'])) { $_SESSION['news_issue'] = (int)$_GET['edit']; $_SESSION['news_preview'] = false; }
    $cur = isset($_SESSION['news_issue']) ? news_issue((int)$_SESSION['news_issue']) : null;
    if ($cur && $cur['status'] !== 'draft') $cur = null;
    $issues = news_issues(30);
    $conf = task_conf('newsletter');
    echo '<div class="kpis"><div class="kpi"><span class="k">Bestätigt</span><span class="v">' . $n['active'] . '</span></div><div class="kpi"><span class="k">Wartet auf Bestätigung</span><span class="v">' . $n['pending'] . '</span></div>'
        . '<div class="kpi"><span class="k">Im Versand</span><span class="v">' . count(array_filter($issues, fn($i) => in_array($i['status'], ['sending', 'paused'], true))) . '</span></div>'
        . '<div class="kpi"><span class="k">Aufgabe</span><span class="v small">' . ($conf['on'] ? 'an · alle ' . (int)$conf['every'] . ' min' : 'aus') . '</span></div></div>';
    echo '<div class="grid2">';
    // ---- Editor
    echo '<div class="panel sz-l"><div class="panel-title"><span>// ' . gn_img('ghostpad', 22) . ' ' . ($cur ? 'Entwurf #' . (int)$cur['id'] : 'Neue Ausgabe') . '</span></div>'
        . cm_form('news_save', 'newsletter', '<input type="hidden" name="id" value="' . ($cur ? (int)$cur['id'] : 0) . '">')
        . '<div class="cm-row"><label for="nl-subj">Betreff</label><input type="text" id="nl-subj" name="subject" maxlength="150" required value="' . e($cur['subject'] ?? '') . '"></div>'
        . '<div class="cm-row"><label for="nl-body">Text (Markdown-lite)</label><textarea id="nl-body" name="body" rows="14" maxlength="20000" required>' . e($cur['body'] ?? '') . '</textarea></div>'
        . '<p class="muted small cm-help">Erlaubt: <code># Überschrift</code>, <code>## Unterüberschrift</code>, <code>**fett**</code>, <code>*kursiv*</code>, <code>[Text](https://…)</code>, <code>- Liste</code>, <code>---</code>. Alles andere wird als Text gezeigt. Keine Bilder, kein Tracking; Abmelde-Link und Archiv-Link hängt die Webseite selbst an.</p>'
        . '<div class="cm-actions"><button class="btn">Entwurf speichern</button><button class="btn" name="action" value="news_preview">Vorschau</button><button class="btn" name="action" value="news_test" title="An die E-Mail-Adresse deines Kontos">Testmail an mich</button></div></form>';
    if ($cur) {
        echo '<div class="cm-actions">' . cm_form('news_queue', 'newsletter', '<input type="hidden" name="id" value="' . (int)$cur['id'] . '">')
            . '<label class="cm-check"><input type="checkbox" name="confirm" value="1" required> An alle ' . $n['active'] . ' bestätigten Adressen senden</label><button class="btn btn-gold">Versand starten</button></form>'
            . cm_form('news_delete', 'newsletter', '<input type="hidden" name="id" value="' . (int)$cur['id'] . '">') . '<button class="btn">Entwurf löschen</button></form>'
            . cm_form('news_new', 'newsletter') . '<button class="btn">＋ Neue Ausgabe</button></form></div>';
    }
    echo '</div>';
    // ---- Einstellungen
    echo '<div class="panel sz-s"><div class="panel-title"><span>// ' . gn_img('einstellungen', 22) . ' Einstellungen</span></div>' . cm_form('news_settings', 'newsletter')
        . '<label class="cm-check"><input type="checkbox" name="news_guests" value="1"' . ($c['guests'] ? ' checked' : '') . '> Gäste dürfen sich mit E-Mail anmelden (immer mit Bestätigungslink)</label>'
        . '<div class="cm-row"><label for="nl-from">Absender-Adresse (leer = noreply@' . e((string)parse_url(news_site(), PHP_URL_HOST)) . ')</label><input type="email" id="nl-from" name="news_from" maxlength="190" value="' . e($c['from']) . '"></div>'
        . '<div class="cm-row"><label for="nl-fn">Absender-Name</label><input type="text" id="nl-fn" name="news_from_name" maxlength="60" value="' . e($c['from_name']) . '"></div>'
        . '<div class="cm-row"><label for="nl-b">Mails je Aufgabenlauf</label><input type="number" id="nl-b" name="news_batch" min="1" max="500" value="' . $c['batch'] . '"></div>'
        . '<div class="cm-row"><label for="nl-h">Höchstens je Stunde</label><input type="number" id="nl-h" name="news_per_hour" min="1" max="5000" value="' . $c['per_hour'] . '"></div>'
        . '<button class="btn">Speichern</button></form><p class="muted small">Versand über <code>mail()</code> des Servers (wie die Status-Meldungen). Takt der Aufgabe unter System → Aufgaben; mit echtem Cron: <code>php cron.php --task=newsletter</code>.</p></div>';
    // ---- Vorschau
    if ($cur && !empty($_SESSION['news_preview'])) {
        [, $html] = news_render($cur, news_site() . '/newsletter.php?u=…');
        echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('transparenz', 22) . ' Vorschau – so sieht die Mail aus</span></div><iframe class="cm-prev" title="Vorschau der Newsletter-Mail" sandbox="" srcdoc="' . e($html) . '"></iframe></div>';
    }
    // ---- Ausgaben
    $st = ['draft' => 'Entwurf', 'sending' => 'wird versendet', 'paused' => 'angehalten', 'sent' => 'versendet'];
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('seiten', 22) . ' Ausgaben</span></div><div class="cm-scroll"><table class="cm-tbl"><tr><th>Betreff</th><th>Status</th><th>Fortschritt</th><th></th></tr>';
    if (!$issues) echo '<tr><td colspan="4" class="muted">Noch keine Ausgaben.</td></tr>';
    foreach ($issues as $i) {
        $act = '';
        if ($i['status'] === 'draft') $act = '<a class="btn btn-sm" href="admin.php?tab=newsletter&amp;edit=' . (int)$i['id'] . '">Bearbeiten</a>';
        if ($i['status'] === 'sending') $act = cm_form('news_pause', 'newsletter', '<input type="hidden" name="id" value="' . (int)$i['id'] . '">') . '<button class="btn btn-sm">Anhalten</button></form>';
        if ($i['status'] === 'paused') $act = cm_form('news_resume', 'newsletter', '<input type="hidden" name="id" value="' . (int)$i['id'] . '">') . '<button class="btn btn-sm">▶ Fortsetzen</button></form>';
        echo '<tr><td>' . e($i['subject']) . '<br><span class="muted small">#' . (int)$i['id'] . ' · ' . e(date('d.m.Y H:i', (int)$i['created'])) . '</span></td><td><span class="cm-st">' . e($st[$i['status']] ?? $i['status']) . '</span></td>'
            . '<td>' . ($i['status'] === 'draft' ? '–' : (int)$i['sent'] . ' / ' . (int)$i['total'] . ((int)$i['failed'] ? ' · ' . (int)$i['failed'] . ' Fehler' : '')) . '</td><td>' . $act . '</td></tr>';
    }
    echo '</table></div></div>';
    // ---- Protokoll
    echo '<div class="panel sz-m"><div class="panel-title"><span>// ' . gn_img('changelog', 22) . ' Versand-Protokoll</span></div><div class="cm-scroll"><table class="cm-tbl"><tr><th>Zeit</th><th>Ausgabe</th><th>Wer</th><th>Was</th></tr>';
    $log = news_log_list(60);
    if (!$log) echo '<tr><td colspan="4" class="muted">Noch nichts.</td></tr>';
    foreach ($log as $l) echo '<tr><td>' . e(date('d.m. H:i', (int)$l['ts'])) . '</td><td>' . ((int)$l['issue_id'] ? '#' . (int)$l['issue_id'] : '–') . '</td><td>' . e($l['actor']) . '</td><td>' . e($l['action']) . ($l['detail'] !== '' ? '<br><span class="muted small">' . e($l['detail']) . '</span>' : '') . '</td></tr>';
    echo '</table></div></div></div>';
}

function admin_collab_view(): void {
    $q = cb_mod_queue();
    $db = cb_db();
    $open = (int)$db->query("SELECT COUNT(*) FROM collab_posts WHERE status = 'open' AND expires > " . time())->fetchColumn();
    echo '<div class="kpis"><div class="kpi"><span class="k">Offene Gesuche</span><span class="v">' . $open . '</span></div><div class="kpi"><span class="k">Zu prüfen</span><span class="v"' . ($q ? ' style="color:var(--accent-gold)"' : '') . '>' . count($q) . '</span></div>'
        . '<div class="kpi"><span class="k">Ablauf</span><span class="v small">' . CB_DAYS . ' Tage</span></div><div class="kpi"><span class="k">Seite</span><span class="v small"><a href="collab.php">collab.php ↗</a></span></div></div>';
    echo '<div class="grid2">';
    if (!$q) echo '<div class="panel sz-xl"><div class="panel-title"><span>// ' . gn_img('v-checkliste', 22) . ' Warteschlange</span></div><p class="muted">Nichts zu prüfen. Gesuche landen hier, wenn jemand sie meldet (ab ' . CB_AUTOHIDE . ' Meldungen automatisch ausgeblendet) oder der Wortfilter der Community (System → Einstellungen) anschlägt.</p></div>';
    $stl = ['open' => 'offen', 'review' => 'wartet auf Prüfung', 'hidden' => 'ausgeblendet', 'closed' => 'geschlossen', 'expired' => 'abgelaufen'];
    foreach ($q as $p) {
        $btn = fn($do, $label, $cls = '') => cm_form('cb_mod', 'collab', '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="note" value="">') . '<button class="btn btn-sm ' . $cls . '">' . $label . '</button></form>';
        echo '<div class="panel sz-m"><div class="panel-title"><span>// #' . (int)$p['id'] . ' · ' . e($stl[$p['raw_status']] ?? $p['raw_status']) . '</span></div>'
            . '<b>' . e($p['title']) . '</b><div class="muted small">von ' . e($p['author']) . ' · ' . e(implode(', ', array_map(fn($r) => CB_ROLES[$r] ?? $r, $p['roles']))) . '</div>'
            . '<div class="cm-text">' . e($p['descr']) . '</div>';
        foreach ($p['reports'] as $r) echo '<div class="cm-rep">🚩 <b>' . e(CB_REPORT[$r['reason']] ?? $r['reason']) . '</b>' . ($r['note'] !== '' ? ' – ' . e($r['note']) : '') . ' <span class="muted small">' . e(date('d.m.Y', (int)$r['created'])) . '</span></div>';
        echo '<div class="cm-actions">' . cm_form('cb_mod', 'collab', '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input type="hidden" name="do" value="hide">')
            . '<input type="text" name="note" maxlength="300" placeholder="Hinweis an die Person (optional)" aria-label="Hinweis an die Person" style="min-height:32px"> <button class="btn btn-sm btn-gold">Ausblenden</button></form>'
            . ($p['raw_status'] !== 'open' ? $btn('unhide', 'Freigeben') : $btn('dismiss', 'Meldungen erledigen')) . $btn('delete', 'Löschen') . '</div></div>';
    }
    echo '</div>';
}
