<?php
/**
 * 9.3 Tutorial-Bereich mit Videos und Schritten.
 * <title>Tutorials</title>
 *   tutorials.php                       veröffentlichte Tutorials (Kategorie, Schwierigkeit, Suche, Sortierung) + eigene + Prüf-Warteschlange
 *   tutorials.php?t=<kurzadresse>       ein Tutorial (Schritte, Bilder, Videos erst nach Klick, „hat geholfen“)
 *   tutorials.php?edit=<id> | ?new=1    Schreiben (tutorials.write, eigene) / Prüfen (tutorials.review)
 * Logik: inc/modules/tutorials.php. Videos nur YouTube (youtube-nocookie.com) oder Vimeo – vorher keine Verbindung zu Fremdservern.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/tutorials.php';
c93_schema();

$me = current_user();
$back = fn(string $fallback): string => gm_back('tutorials.php', $fallback);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    gm_guard_post();
    $act = (string)($_POST['action'] ?? '');
    $to = 'tutorials.php';
    try {
        $t = isset($_POST['tid']) ? tu_get((int)$_POST['tid']) : null;
        if (isset($_POST['tid']) && (!$t || !tu_can_view($me, $t))) throw new InvalidArgumentException('Tutorial nicht gefunden.');
        $edit = fn() => 'tutorials.php?edit=' . (int)$t['id'];
        switch ($act) {
            case 'tu_save':
                $id = tu_save($me, ['id' => (int)($t['id'] ?? 0)] + $_POST);
                gm_flash($t ? 'Gespeichert.' : 'Tutorial angelegt – jetzt die Schritte hinzufügen.');
                $to = 'tutorials.php?edit=' . $id . ($t ? '' : '#neuer-schritt');
                break;
            case 'step_save':
                if (!$t) throw new InvalidArgumentException('Tutorial nicht gefunden.');
                $sid = tu_step_save($me, $t, $_POST, $_FILES['image'] ?? null);
                gm_flash('Schritt gespeichert.' . (!gm_can($me, 'tutorials.review') && $t['status'] === 'published' ? ' Das Tutorial wird erneut geprüft.' : ''));
                $to = $edit() . '#s' . $sid;
                break;
            case 'step_delete':
                if (!$t) throw new InvalidArgumentException('Tutorial nicht gefunden.');
                tu_step_delete($me, $t, (int)($_POST['step'] ?? 0));
                gm_flash('Schritt gelöscht.');
                $to = $edit() . '#schritte';
                break;
            case 'step_move':
                if (!$t) throw new InvalidArgumentException('Tutorial nicht gefunden.');
                tu_step_move($me, $t, (int)($_POST['step'] ?? 0), (int)($_POST['dir'] ?? 1));
                $to = $edit() . '#s' . (int)($_POST['step'] ?? 0);
                break;
            case 'tu_submit':
                if (!$t) throw new InvalidArgumentException('Tutorial nicht gefunden.');
                tu_submit($me, $t);
                gm_flash('Eingereicht – die Redaktion prüft dein Tutorial.');
                $to = $edit();
                break;
            case 'tu_review':
                if (!$t) throw new InvalidArgumentException('Tutorial nicht gefunden.');
                tu_review($me, $t, (string)($_POST['decision'] ?? ''), (string)($_POST['note'] ?? ''));
                gm_flash(['publish' => 'Veröffentlicht.', 'reject' => 'Zur Überarbeitung zurückgegeben.', 'unpublish' => 'Zurückgezogen.'][(string)($_POST['decision'] ?? '')] ?? 'Gespeichert.');
                $to = $back('tutorials.php');
                break;
            case 'tu_delete':
                if (!$t) throw new InvalidArgumentException('Tutorial nicht gefunden.');
                if (($_POST['confirm'] ?? '') !== 'LÖSCHEN') throw new InvalidArgumentException('Zum Löschen bitte „LÖSCHEN“ eintippen.');
                tu_delete($me, $t);
                gm_flash('Tutorial gelöscht.');
                break;
            case 'feedback':
                if (!$t) throw new InvalidArgumentException('Tutorial nicht gefunden.');
                tu_feedback($me, $t, ($_POST['helpful'] ?? '') === '1');
                gm_flash('Danke für deine Rückmeldung!');
                $to = 'tutorials.php?t=' . rawurlencode($t['slug']) . '#feedback';
                break;
            case 'report':
                gm_report($me, 'tutorial', (int)($_POST['ref'] ?? 0), (string)($_POST['reason'] ?? ''));
                gm_flash('Danke – die Redaktion schaut sich das an.');
                $to = $back('tutorials.php');
                break;
            default: throw new InvalidArgumentException('Unbekannte Aktion.');
        }
    } catch (InvalidArgumentException $e) {
        gm_flash($e->getMessage(), true);
        $to = $back('tutorials.php');
    } catch (Throwable $e) {
        error_log('tutorials: ' . $e->getMessage());
        gm_flash('Interner Fehler – bitte später erneut versuchen.', true);
    }
    gm_redirect($to);
}

$canWrite = gm_can($me, 'tutorials.write');
$canReview = gm_can($me, 'tutorials.review');
$stChip = function (array $t): string { [$i, $l] = TU_STATUS[$t['status']] ?? ['', $t['status']]; $cls = ['published' => ' on', 'review' => ' gold', 'rejected' => ' bad'][$t['status']] ?? ''; return '<span class="cm-chip' . $cls . '">' . gn_sym((string)$i) . ' ' . e($l) . '</span>'; };
$meta = fn(array $t): string => '<div class="cm-meta"><span>' . gn_dot(['leicht' => 'ok', 'mittel' => 'warn', 'schwer' => 'bad'][$t['difficulty']] ?? 'off', 'Schwierigkeit') . ' ' . e(TU_DIFF[$t['difficulty']] ?? $t['difficulty']) . '</span><span>' . e($t['category']) . '</span><span>von <span data-no-i18n>' . e(gm_user_name((int)$t['author_id'])) . '</span></span>'
    . ($t['status'] === 'published' ? '<span>' . gn_ui('auge') . ' ' . (int)$t['views'] . '</span><span>👍 ' . (int)$t['helpful_yes'] . '</span>' : '') . '</div>';
$reviewForm = function (array $t, string $backTo) {
    $h = '<div class="cm-form">';
    if ($t['status'] !== 'published') $h .= gm_form('tu_review', ['tid' => (int)$t['id'], 'decision' => 'publish', 'back' => $backTo]) . '<button class="btn btn-gold">Veröffentlichen</button></form>';
    $h .= gm_form('tu_review', ['tid' => (int)$t['id'], 'decision' => $t['status'] === 'published' ? 'unpublish' : 'reject', 'back' => $backTo], ' class="cm-row"')
        . '<input name="note" maxlength="500" ' . ($t['status'] === 'published' ? '' : 'required ') . 'placeholder="Hinweis für die Autorin/den Autor" aria-label="Hinweis" style="flex:1 1 220px">'
        . '<button class="btn btn-sm btn-danger">' . ($t['status'] === 'published' ? 'Zurückziehen' : '↩ Zur Überarbeitung') . '</button></form></div>';
    return $h;
};

// ---------- Schreiben / Bearbeiten ----------
if (isset($_GET['edit']) || isset($_GET['new'])) {
    if (!$me) { header('Location: admin.php?next=' . urlencode('tutorials.php?' . (isset($_GET['new']) ? 'new=1' : 'edit=' . (int)$_GET['edit']))); exit; }
    $t = isset($_GET['edit']) ? tu_get((int)$_GET['edit']) : null;
    if ($t ? !tu_can_edit($me, $t) : !$canWrite) render_notice_page(403, '⛔', 'Kein Zugriff', 'Dafür fehlt deiner Rolle das Recht „' . PERMISSIONS['tutorials.write'][0] . '“.');
    $d = $t ?? ['id' => 0, 'title' => '', 'summary' => '', 'category' => tu_categories()[0], 'difficulty' => 'leicht', 'status' => 'draft', 'review_note' => ''];
    gm_page_head($t ? 'Tutorial bearbeiten' : 'Neues Tutorial', '📘');
    echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><div class="cm-eyebrow">Tutorials</div><h1>' . ($t ? '<span data-no-i18n>' . e($t['title']) . '</span>' : '＋ Neues Tutorial') . '</h1>'
        . '<div class="cm-row">' . ($t ? $stChip($t) : '') . '<span class="cm-sp"></span><a class="btn btn-sm" href="tutorials.php">← Alle Tutorials</a>' . ($t ? '<a class="btn btn-sm" href="tutorials.php?t=' . e(rawurlencode($t['slug'])) . '">Vorschau</a>' : '') . '</div>'
        . ($t && $t['status'] === 'rejected' && $t['review_note'] !== '' ? '<p class="gm-flash err" style="margin:12px 0 0">Hinweis der Redaktion: ' . e($t['review_note']) . '</p>' : '')
        . ($t && !$canReview && $t['status'] === 'published' ? '<p class="cm-hint" style="margin-top:10px">Änderungen an einem veröffentlichten Tutorial gehen erneut in die Prüfung – bis dahin ist es nicht öffentlich.</p>' : '') . '</section>';
    echo '<section class="cm-card sz-m">' . gm_form('tu_save', $t ? ['tid' => (int)$t['id']] : [], ' class="cm-form"') . '<h2>Angaben</h2>'
        . '<label class="field" for="t-title">Titel</label><input id="t-title" name="title" maxlength="100" required value="' . e($d['title']) . '">'
        . '<label class="field" for="t-sum">Kurzbeschreibung</label><textarea id="t-sum" name="summary" rows="2" maxlength="300">' . e($d['summary']) . '</textarea>'
        . '<div class="cm-f2"><div><label class="field" for="t-cat">Kategorie</label><select id="t-cat" name="category">';
    foreach (tu_categories() as $cat) echo '<option' . ($d['category'] === $cat ? ' selected' : '') . '>' . e($cat) . '</option>';
    echo '</select></div><div><label class="field" for="t-diff">Schwierigkeit</label><select id="t-diff" name="difficulty">';
    foreach (TU_DIFF as $k => $l) echo '<option value="' . e($k) . '"' . ($d['difficulty'] === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    echo '</select></div></div><div class="cm-row"><button class="btn' . ($t ? '' : ' btn-gold') . '">' . ($t ? 'Speichern' : 'Anlegen') . '</button></div></form></section>';
    if ($t) {
        $steps = tu_steps((int)$t['id']);
        // Einreichen / Prüfen
        echo '<section class="cm-card sz-m"><h2>Veröffentlichen</h2>';
        if (in_array($t['status'], ['draft', 'rejected'], true)) echo '<p class="cm-hint">Wenn alle Schritte fertig sind: zur Prüfung einreichen. Die Redaktion prüft Inhalt, Bilder und Videos (keine 18+-Inhalte, keine fremden Werke).</p>'
            . gm_form('tu_submit', ['tid' => (int)$t['id']]) . '<button class="btn btn-gold"' . ($steps ? '' : ' disabled') . '>Zur Prüfung einreichen</button></form>' . ($steps ? '' : '<p class="cm-hint">Erst einen Schritt anlegen.</p>');
        elseif ($t['status'] === 'review') echo '<p class="cm-empty">Wartet auf die Prüfung durch die Redaktion.</p>';
        else echo '<p class="cm-empty">Veröffentlicht am ' . e(date('d.m.Y', (int)$t['published'])) . '.</p>';
        if ($canReview) echo '<h3 style="margin-top:14px">Redaktion</h3>' . $reviewForm($t, 'tutorials.php?edit=' . (int)$t['id']);
        echo '<details style="margin-top:14px"><summary class="small">Tutorial löschen</summary>' . gm_form('tu_delete', ['tid' => (int)$t['id']], ' class="cm-row" data-confirm="Tutorial mit allen Schritten und Bildern endgültig löschen?"')
            . '<input name="confirm" autocomplete="off" placeholder="LÖSCHEN eintippen" aria-label="LÖSCHEN eintippen" style="max-width:200px"><button class="btn btn-sm btn-danger">Löschen</button></form></details></section>';
        // Schritte
        echo '<section class="cm-card sz-xl" id="schritte"><h2>Schritte (' . count($steps) . ')</h2>';
        if (!$steps) echo '<p class="cm-empty">Noch keine Schritte.</p>';
        echo '<div class="cm-form">';
        foreach ($steps as $i => $s) {
            $vid = $s['video'] !== '' ? (str_starts_with($s['video'], 'youtube:') ? 'https://www.youtube.com/watch?v=' . substr($s['video'], 8) : 'https://vimeo.com/' . substr($s['video'], 6)) : '';
            echo '<details class="cm-editstep" id="s' . (int)$s['id'] . '"' . (($_GET['open'] ?? '') === (string)$s['id'] ? ' open' : '') . '><summary><span class="cm-chip">' . ($i + 1) . '</span> <span data-no-i18n>' . e($s['title'] !== '' ? $s['title'] : gm_plain($s['body'], 60)) . '</span>'
                . ($s['image'] !== '' ? ' <span class="cm-chip">' . gn_ui('bild') . '</span>' : '') . ($s['video'] !== '' ? ' <span class="cm-chip">▶</span>' : '') . '</summary>'
                . gm_form('step_save', ['tid' => (int)$t['id'], 'step' => (int)$s['id']], ' class="cm-form" style="margin-top:10px"', true)
                . '<label class="field" for="st' . (int)$s['id'] . '">Titel</label><input id="st' . (int)$s['id'] . '" name="title" maxlength="100" value="' . e($s['title']) . '">'
                . '<label class="field" for="sb' . (int)$s['id'] . '">Text</label><textarea id="sb' . (int)$s['id'] . '" name="body" rows="5" maxlength="8000">' . e($s['body']) . '</textarea>'
                . '<div class="cm-f2"><div><label class="field" for="si' . (int)$s['id'] . '">Bild ersetzen (PNG/JPG/WebP)</label><input id="si' . (int)$s['id'] . '" type="file" name="image" accept="image/png,image/jpeg,image/webp">'
                . ($s['image'] !== '' ? '<div class="cm-row" style="margin-top:6px">' . gm_img_tag((string)$s['image'], 'Bild zu Schritt ' . ($i + 1), 'cm-thumb') . '<label class="cm-check"><input type="checkbox" name="image_remove" value="1"> Bild entfernen</label></div>' : '') . '</div>'
                . '<div><label class="field" for="sv' . (int)$s['id'] . '">Video (YouTube- oder Vimeo-Link, optional)</label><input id="sv' . (int)$s['id'] . '" name="video" maxlength="300" value="' . e($vid) . '" placeholder="https://www.youtube.com/watch?v=…"></div></div>'
                . '<div class="cm-row"><button class="btn">Schritt speichern</button></div></form>'
                . '<div class="cm-row" style="margin-top:8px">' . gm_form('step_move', ['tid' => (int)$t['id'], 'step' => (int)$s['id'], 'dir' => -1]) . '<button class="btn btn-sm"' . ($i === 0 ? ' disabled' : '') . ' aria-label="Schritt nach oben">↑ Nach oben</button></form>'
                . gm_form('step_move', ['tid' => (int)$t['id'], 'step' => (int)$s['id'], 'dir' => 1]) . '<button class="btn btn-sm"' . ($i === count($steps) - 1 ? ' disabled' : '') . ' aria-label="Schritt nach unten">↓ Nach unten</button></form>'
                . '<span class="cm-sp"></span>' . gm_form('step_delete', ['tid' => (int)$t['id'], 'step' => (int)$s['id']], ' data-confirm="Diesen Schritt löschen?"') . '<button class="btn btn-sm btn-danger">Schritt löschen</button></form></div></details>';
        }
        echo '</div></section>';
        echo '<section class="cm-card sz-xl" id="neuer-schritt">' . gm_form('step_save', ['tid' => (int)$t['id']], ' class="cm-form"', true) . '<h2>＋ Schritt ' . (count($steps) + 1) . ' hinzufügen</h2>'
            . '<label class="field" for="ns-t">Titel</label><input id="ns-t" name="title" maxlength="100">'
            . '<label class="field" for="ns-b">Text</label><textarea id="ns-b" name="body" rows="5" maxlength="8000"></textarea>'
            . '<p class="cm-hint">Formatierung: **fett**, *kursiv*, `Code`, Listen mit „- “ oder „1. “, Links als [Text](https://…). HTML wird als Text angezeigt.</p>'
            . '<div class="cm-f2"><div><label class="field" for="ns-i">Bild (optional, PNG/JPG/WebP, max. 3 MB)</label><input id="ns-i" type="file" name="image" accept="image/png,image/jpeg,image/webp"></div>'
            . '<div><label class="field" for="ns-v">Video (optional, YouTube oder Vimeo)</label><input id="ns-v" name="video" maxlength="300" placeholder="https://youtu.be/…"></div></div>'
            . '<p class="cm-hint">Videos werden erst geladen, wenn jemand auf „Video laden“ klickt (YouTube über youtube-nocookie.com, Vimeo mit „Do Not Track“).</p>'
            . '<div class="cm-row"><button class="btn">Schritt hinzufügen</button></div></form></section>';
    }
    echo '</div>';
    gm_page_foot();
    exit;
}

// ---------- Ein Tutorial ----------
if (isset($_GET['t'])) {
    $t = tu_by_slug((string)$_GET['t']);
    if (!$t || !tu_can_view($me, $t)) { http_response_code(404); render_notice_page(404, '🔍', 'Nicht gefunden', 'Dieses Tutorial gibt es nicht oder es ist (noch) nicht veröffentlicht.'); }
    tu_count_view($me, $t);
    $steps = tu_steps((int)$t['id']);
    $self = 'tutorials.php?t=' . rawurlencode($t['slug']);
    gm_page_head($t['title'], '📘', $t['summary']);
    echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><div class="cm-eyebrow">Tutorial · ' . e($t['category']) . '</div><h1 data-no-i18n>' . e($t['title']) . '</h1>'
        . ($t['summary'] !== '' ? '<p class="cm-lead" data-no-i18n>' . e($t['summary']) . '</p>' : '') . '<div class="cm-row" style="margin-top:10px">' . ($t['status'] !== 'published' ? $stChip($t) : '') . $meta($t)
        . '<span class="cm-sp"></span><a class="btn btn-sm" href="tutorials.php">← Alle</a>' . (tu_can_edit($me, $t) ? '<a class="btn btn-sm" href="tutorials.php?edit=' . (int)$t['id'] . '">Bearbeiten</a>' : '') . '</div></section>';
    if ($t['status'] !== 'published' && $canReview) echo '<section class="cm-card sz-xl"><h2>Prüfung</h2><p class="cm-hint">Vorschau – nur für Autor:in und Redaktion sichtbar. Bitte Text, Bilder und Videos prüfen (keine 18+-Inhalte, keine fremden Werke).</p>' . $reviewForm($t, $self) . '</section>';
    echo '<section class="cm-card sz-xl"><h2>Schritte</h2>';
    if (!$steps) echo '<p class="cm-empty">Noch keine Schritte.</p>';
    else {
        echo '<ol class="cm-steps">';
        foreach ($steps as $i => $s) echo '<li class="cm-step" id="schritt-' . ($i + 1) . '"><h3 data-no-i18n>' . e($s['title'] !== '' ? $s['title'] : 'Schritt ' . ($i + 1)) . '</h3>'
            . ($s['body'] !== '' ? '<div class="cm-fmt" data-no-i18n>' . gm_format((string)$s['body']) . '</div>' : '')
            . gm_img_tag((string)$s['image'], 'Bild zu Schritt ' . ($i + 1) . ($s['title'] !== '' ? ': ' . $s['title'] : ''), 'cm-img tall')
            . gm_video_html((string)$s['video'], 'Video zu Schritt ' . ($i + 1)) . '</li>';
        echo '</ol>';
    }
    echo '</section>';
    if ($t['status'] === 'published') {
        $mine = $me ? tu_my_feedback($me, (int)$t['id']) : null;
        echo '<section class="cm-card sz-m" id="feedback"><h2>Hat dir das geholfen?</h2>';
        if (!$me) echo '<p class="cm-empty"><a href="admin.php?next=' . e(rawurlencode($self)) . '">Anmelden</a>, um eine Rückmeldung zu geben.</p>';
        elseif ((int)$t['author_id'] === (int)$me['id']) echo '<p class="cm-empty">Das ist dein Tutorial – Rückmeldungen geben die anderen.</p>';
        else echo '<div class="cm-help">' . gm_form('feedback', ['tid' => (int)$t['id'], 'helpful' => 1]) . '<button class="btn" aria-pressed="' . ($mine === true ? 'true' : 'false') . '">Ja, hat geholfen</button></form>'
            . gm_form('feedback', ['tid' => (int)$t['id'], 'helpful' => 0]) . '<button class="btn" aria-pressed="' . ($mine === false ? 'true' : 'false') . '">Eher nicht</button></form></div>';
        echo '<p class="cm-hint" style="margin-top:8px">' . (int)$t['helpful_yes'] . ' fanden es hilfreich, ' . (int)$t['helpful_no'] . ' eher nicht.</p></section>';
        echo '<section class="cm-card sz-m"><h2>Mehr</h2><p class="cm-hint">Veröffentlicht am ' . e(date('d.m.Y', (int)$t['published'])) . ((int)$t['updated'] > (int)$t['published'] + 3600 ? ', zuletzt geändert am ' . e(date('d.m.Y', (int)$t['updated'])) : '') . '.</p>'
            . '<div class="cm-row"><a class="btn btn-sm" href="tutorials.php?cat=' . e(rawurlencode($t['category'])) . '">Mehr aus „' . e($t['category']) . '“</a></div>'
            . ($me && (int)$t['author_id'] !== (int)$me['id'] ? gm_report_form('tutorial', (int)$t['id'], $self) : '') . '</section>';
    }
    echo '</div>';
    gm_page_foot();
    exit;
}

// ---------- Übersicht ----------
$f = ['cat' => (string)($_GET['cat'] ?? ''), 'diff' => (string)($_GET['diff'] ?? ''), 'q' => (string)($_GET['q'] ?? ''), 'sort' => (string)($_GET['sort'] ?? 'new')];
if (!in_array($f['cat'], tu_categories(), true)) $f['cat'] = '';
$list = tu_list($f);
gm_page_head('Tutorials', '📘', 'Schritt-für-Schritt-Anleitungen der GhostNode-Community mit Bildern und Videos.');
echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><div class="cm-eyebrow">Community</div><h1>Tutorials</h1>'
    . '<p class="cm-lead">Anleitungen Schritt für Schritt – für VRChat-Welten, Avatare, Unity, VRC Nexus und mehr. Jedes Tutorial wird vor der Veröffentlichung von der Redaktion geprüft. Videos laden erst nach deinem Klick.</p>'
    . '<form method="GET" class="cm-row" style="margin-top:12px" role="search"><input type="search" name="q" value="' . e($f['q']) . '" placeholder="Tutorials durchsuchen …" aria-label="Tutorials durchsuchen" style="flex:1 1 220px;width:auto">'
    . '<select name="cat" aria-label="Kategorie" style="width:auto"><option value="">Alle Kategorien</option>';
foreach (tu_categories() as $cat) echo '<option' . ($f['cat'] === $cat ? ' selected' : '') . '>' . e($cat) . '</option>';
echo '</select><select name="diff" aria-label="Schwierigkeit" style="width:auto"><option value="">Jede Schwierigkeit</option>';
foreach (TU_DIFF as $k => $l) echo '<option value="' . e($k) . '"' . ($f['diff'] === $k ? ' selected' : '') . '>' . e($l) . '</option>';
echo '</select><select name="sort" aria-label="Sortierung" style="width:auto">';
foreach (['new' => 'Neueste', 'helpful' => 'Hilfreichste', 'views' => 'Meistgesehen'] as $k => $l) echo '<option value="' . $k . '"' . ($f['sort'] === $k ? ' selected' : '') . '>' . $l . '</option>';
echo '</select><button class="btn">Filtern</button>' . ($canWrite ? '<a class="btn btn-gold" href="tutorials.php?new=1">＋ Tutorial schreiben</a>' : '') . '</form></section>';

if ($canReview && ($q = tu_queue())) {
    echo '<section class="cm-card sz-xl"><h2>Zur Prüfung (' . count($q) . ')</h2><div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th>Tutorial</th><th>Eingereicht</th><th></th></tr></thead><tbody>';
    foreach ($q as $t) echo '<tr><td><b data-no-i18n>' . e($t['title']) . '</b><br><span class="small muted">von ' . e(gm_user_name((int)$t['author_id'])) . ' · ' . e($t['category']) . '</span></td><td class="small">' . e(date('d.m.Y H:i', (int)$t['updated'])) . '</td>'
        . '<td><a class="btn btn-sm" href="tutorials.php?t=' . e(rawurlencode($t['slug'])) . '">Prüfen</a></td></tr>';
    echo '</tbody></table></div></section>';
}
if ($me && $canWrite && ($mine = tu_mine((int)$me['id']))) {
    echo '<section class="cm-card sz-xl"><h2>Meine Tutorials</h2><div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th>Tutorial</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($mine as $t) echo '<tr><td data-no-i18n>' . e($t['title']) . '</td><td>' . $stChip($t) . ($t['status'] === 'rejected' && $t['review_note'] !== '' ? '<br><span class="small muted">' . e($t['review_note']) . '</span>' : '') . '</td>'
        . '<td><a class="btn btn-sm" href="tutorials.php?edit=' . (int)$t['id'] . '">Bearbeiten</a></td></tr>';
    echo '</tbody></table></div></section>';
}
if (!$list) echo '<section class="cm-card sz-xl"><p class="cm-empty">' . ($f['q'] !== '' || $f['cat'] !== '' || $f['diff'] !== '' ? 'Keine Tutorials für diese Auswahl.' : 'Noch keine Tutorials veröffentlicht.') . '</p></section>';
$cards = [];
foreach ($list as $t) {
    $cover = tu_cover((int)$t['id']);
    $cards[] = '<article class="cm-tile">' . ($cover !== '' ? gm_img_tag($cover, '', 'cm-img') : '') . '<a class="cm-title" href="tutorials.php?t=' . e(rawurlencode($t['slug'])) . '"><h3 data-no-i18n>' . e($t['title']) . '</h3></a>'
        . ($t['summary'] !== '' ? '<p class="small muted" style="margin:0" data-no-i18n>' . e(gm_plain($t['summary'], 160)) . '</p>' : '') . $meta($t) . '</article>';
}
foreach (gm_fill(array_fill(0, count($cards), 1)) as $i => $x) echo '<section class="cm-card ' . gm_sz($x) . '">' . $cards[$i] . '</section>';
echo '</div>';
gm_page_foot();
