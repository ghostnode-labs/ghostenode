<?php
/**
 * 9.3 Wettbewerbe und Game-Jams mit Abstimmung.
 * <title>Wettbewerbe & Game-Jams</title>
 *   contests.php                 Übersicht (laufend, demnächst, beendet)
 *   contests.php?c=<kurzadresse> Wettbewerb: Regeln, Zeitplan, Einreichen, Abstimmen, Ergebnis
 *   contests.php?edit=<id>|new=1 Anlegen/Bearbeiten + Moderation (contests.create für eigene, contests.manage für alle)
 * Logik: inc/modules/contests.php. Alle Änderungen per POST mit Herkunftsprüfung und Formular-Schlüssel.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/contests.php';
c93_schema();

$me = current_user();
$back = fn(string $fallback): string => gm_back('contests.php', $fallback);

// ---------- Änderungen ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    gm_guard_post();
    $act = (string)($_POST['action'] ?? '');
    $to = 'contests.php';
    try {
        $c = isset($_POST['contest']) ? ct_contest((int)$_POST['contest']) : null;
        if (isset($_POST['contest']) && (!$c || !ct_visible($me, $c))) throw new InvalidArgumentException('Wettbewerb nicht gefunden.');
        switch ($act) {
            case 'ct_save':
                $id = ct_contest_save($me, $_POST, $_FILES['image'] ?? null);
                gm_flash('Wettbewerb gespeichert.');
                $to = 'contests.php?edit=' . $id;
                break;
            case 'ct_delete':
                ct_contest_delete($me, (int)($_POST['id'] ?? 0), (string)($_POST['confirm'] ?? ''));
                gm_flash('Wettbewerb gelöscht.');
                break;
            case 'entry_save':
                if (!$c) throw new InvalidArgumentException('Wettbewerb nicht gefunden.');
                $eid = ct_entry_save($me, $c, $_POST, $_FILES['image'] ?? null);
                gm_flash((int)($_POST['id'] ?? 0) ? 'Einreichung gespeichert.' : 'Danke! Deine Einreichung ist dabei.');
                $to = 'contests.php?c=' . rawurlencode($c['slug']) . '#e' . $eid;
                break;
            case 'entry_withdraw':
                ct_entry_withdraw($me, (int)($_POST['id'] ?? 0));
                gm_flash('Einreichung zurückgezogen.');
                $to = $c ? 'contests.php?c=' . rawurlencode($c['slug']) : 'contests.php';
                break;
            case 'vote':
                if (!$c) throw new InvalidArgumentException('Wettbewerb nicht gefunden.');
                $sel = is_array($_POST['v'] ?? null) ? $_POST['v'] : [];
                foreach (ct_categories((int)$c['id']) as $cat) ct_vote($me, $c, (int)$cat['id'], is_array($sel[$cat['id']] ?? null) ? $sel[$cat['id']] : []);
                gm_flash('Deine Stimmen sind gespeichert. Bis zum Ende der Abstimmung kannst du sie noch ändern.');
                $to = 'contests.php?c=' . rawurlencode($c['slug']) . '#abstimmen';
                break;
            case 'entry_dq': case 'entry_ok':
                ct_entry_moderate($me, (int)($_POST['id'] ?? 0), $act === 'entry_dq', (string)($_POST['reason'] ?? ''));
                gm_flash($act === 'entry_dq' ? 'Einreichung disqualifiziert.' : 'Einreichung wieder zugelassen.');
                $to = $back('contests.php');
                break;
            case 'voter_void': case 'voter_ok':
                if (!$c) throw new InvalidArgumentException('Wettbewerb nicht gefunden.');
                $n = ct_voter_void($me, (int)$c['id'], (int)($_POST['voter'] ?? 0), $act === 'voter_void');
                gm_flash($n . ($act === 'voter_void' ? ' Stimmen ungültig gemacht.' : ' Stimmen wiederhergestellt.'));
                $to = $back('contests.php?edit=' . (int)$c['id']);
                break;
            case 'report':
                gm_report($me, 'entry', (int)($_POST['ref'] ?? 0), (string)($_POST['reason'] ?? ''));
                gm_flash('Danke – die Moderation schaut sich das an.');
                $to = $back('contests.php');
                break;
            default: throw new InvalidArgumentException('Unbekannte Aktion.');
        }
    } catch (InvalidArgumentException $e) {
        gm_flash($e->getMessage(), true);
        $to = $back('contests.php');
    } catch (Throwable $e) {
        error_log('contests: ' . $e->getMessage());
        gm_flash('Interner Fehler – bitte später erneut versuchen.', true);
    }
    gm_redirect($to);
}

$canCreate = gm_can($me, 'contests.create') || gm_can($me, 'contests.manage');
$phaseChip = function (array $c): string { [$i, $l] = CT_PHASES[ct_phase($c)]; $cls = ['submit' => ' on', 'vote' => ' gold', 'cancelled' => ' bad'][ct_phase($c)] ?? ''; return '<span class="cm-chip' . $cls . '">' . $i . ' ' . e($l) . '</span>'; };
$kindChip = fn(array $c) => '<span class="cm-chip">' . CT_KINDS[$c['kind']][0] . ' ' . e(CT_KINDS[$c['kind']][1]) . '</span>';
$links = function (array $en): string {
    $h = '';
    if ($en['link_world'] !== '') $h .= '<a class="btn btn-sm" href="' . e($en['link_world']) . '" target="_blank" rel="noopener noreferrer nofollow">🌍 Welt ↗</a>';
    if ($en['link_avatar'] !== '') $h .= '<a class="btn btn-sm" href="' . e($en['link_avatar']) . '" target="_blank" rel="noopener noreferrer nofollow">🧍 Avatar ↗</a>';
    if ($en['link_ext'] !== '') $h .= '<a class="btn btn-sm" href="' . e($en['link_ext']) . '" target="_blank" rel="noopener noreferrer nofollow ugc">🔗 Link ↗</a>';
    return $h !== '' ? '<div class="cm-row">' . $h . '</div>' : '';
};

// ---------- Bearbeiten / Anlegen ----------
if (isset($_GET['edit']) || isset($_GET['new'])) {
    $c = isset($_GET['edit']) ? ct_contest((int)$_GET['edit']) : null;
    if (!$me) { header('Location: admin.php?next=' . urlencode('contests.php' . (isset($_GET['new']) ? '?new=1' : '?edit=' . (int)$_GET['edit']))); exit; }
    if ($c ? !ct_can_edit($me, $c) : !$canCreate) render_notice_page(403, '⛔', 'Kein Zugriff', 'Dafür fehlt deiner Rolle das Recht „' . PERMISSIONS['contests.create'][0] . '“.');
    $d = $c ?? ['id' => 0, 'slug' => '', 'kind' => 'contest', 'title' => '', 'theme' => '', 'rules' => "- Nur eigene Werke\n- Keine 18+-Inhalte\n- Bild in guter Qualität", 'starts' => strtotime('tomorrow 18:00'),
        'sub_end' => strtotime('+15 days 18:00'), 'vote_end' => strtotime('+22 days 18:00'), 'max_entries' => 1, 'points' => 1, 'status' => 'draft', 'image' => ''];
    $cats = $c ? implode("\n", array_column(ct_categories((int)$c['id']), 'name')) : 'Gesamt';
    gm_page_head($c ? 'Wettbewerb bearbeiten' : 'Neuer Wettbewerb', '🏆');
    echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><div class="cm-eyebrow">Wettbewerbe &amp; Game-Jams</div><h1>' . ($c ? '✎ ' . e($c['title']) : '＋ Neuer Wettbewerb') . '</h1>'
        . '<div class="cm-row"><a class="btn btn-sm" href="contests.php">← Alle Wettbewerbe</a>' . ($c ? '<a class="btn btn-sm" href="contests.php?c=' . e(rawurlencode($c['slug'])) . '">Ansehen</a>' : '') . '</div></section>';
    echo '<section class="cm-card sz-l">' . gm_form('ct_save', ['id' => (int)$d['id']], ' class="cm-form"', true)
        . '<h2>Angaben</h2><div class="cm-f2"><div><label class="field" for="f-title">Titel</label><input id="f-title" name="title" maxlength="100" required value="' . e($d['title']) . '"></div>'
        . '<div><label class="field" for="f-kind">Art</label><select id="f-kind" name="kind">';
    foreach (CT_KINDS as $k => [$i, $l]) echo '<option value="' . e($k) . '"' . ($d['kind'] === $k ? ' selected' : '') . '>' . $i . ' ' . e($l) . '</option>';
    echo '</select></div></div><label class="field" for="f-theme">Thema</label><input id="f-theme" name="theme" maxlength="160" value="' . e($d['theme']) . '" placeholder="z. B. „Unterwasserwelten“">'
        . '<label class="field" for="f-rules">Regeln</label><textarea id="f-rules" name="rules" rows="6" maxlength="6000">' . e($d['rules']) . '</textarea>'
        . '<p class="cm-hint">Formatierung: **fett**, *kursiv*, `Code`, Listen mit „- “, Links als [Text](https://…).</p>'
        . '<div class="cm-f2"><div><label class="field" for="f-start">Beginn</label><input id="f-start" type="datetime-local" name="starts" required value="' . e(gm_dt_input((int)$d['starts'])) . '"></div>'
        . '<div><label class="field" for="f-sub">Einsendeschluss</label><input id="f-sub" type="datetime-local" name="sub_end" required value="' . e(gm_dt_input((int)$d['sub_end'])) . '"></div>'
        . '<div><label class="field" for="f-vote">Ende der Abstimmung</label><input id="f-vote" type="datetime-local" name="vote_end" required value="' . e(gm_dt_input((int)$d['vote_end'])) . '"></div></div>'
        . '<div class="cm-f2"><div><label class="field" for="f-cats">Kategorien (eine je Zeile)</label><textarea id="f-cats" name="categories" rows="3" maxlength="700">' . e($cats) . '</textarea></div>'
        . '<div><label class="field" for="f-max">Einreichungen je Konto</label><input id="f-max" type="number" name="max_entries" min="1" max="10" value="' . (int)$d['max_entries'] . '">'
        . '<label class="field" for="f-pts" style="margin-top:10px">Stimmen je Kategorie</label><input id="f-pts" type="number" name="points" min="1" max="5" value="' . (int)$d['points'] . '"></div></div>'
        . '<p class="cm-hint">1 Stimme = klassische Abstimmung. Mehr Stimmen: jede geht an eine andere Einreichung. Für eigene Einreichungen kann niemand stimmen; Stimmen bleiben bis zum Ende geheim.</p>'
        . '<div class="cm-f2"><div><label class="field" for="f-img">Titelbild (optional, PNG/JPG/WebP, max. 3 MB)</label><input id="f-img" type="file" name="image" accept="image/png,image/jpeg,image/webp"></div>'
        . '<div><label class="field" for="f-st">Status</label><select id="f-st" name="status">';
    foreach (CT_STATUS as $k => $l) echo '<option value="' . e($k) . '"' . ($d['status'] === $k ? ' selected' : '') . '>' . e($l) . '</option>';
    echo '</select></div></div><div class="cm-row"><button class="btn btn-gold">Speichern</button></div></form></section>';
    echo '<section class="cm-card sz-s"><h2>So läuft es</h2><ol class="small muted"><li>Als Entwurf anlegen und prüfen.</li><li>„Veröffentlicht“ wählen – ab Beginn können Angemeldete einreichen.</li>'
        . '<li>Nach dem Einsendeschluss wird abgestimmt (Konten ab ' . ct_min_age('vote') . ' Tagen).</li><li>Nach dem Ende erscheint das Ergebnis; Gleichstand = geteilter Platz.</li></ol>'
        . ($d['image'] !== '' ? gm_img_tag((string)$d['image'], 'Titelbild', 'cm-img') : '') . '</section>';
    if ($c) {
        // Moderation (Einreichungen + Abstimmende, ohne deren Wahl)
        $entries = ct_entries((int)$c['id'], true);
        echo '<section class="cm-card sz-m"><h2>Einreichungen (' . count($entries) . ')</h2>';
        if (!$entries) echo '<p class="cm-empty">Noch keine Einreichungen.</p>';
        else { echo '<div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th>Einreichung</th><th>Status</th><th></th></tr></thead><tbody>';
            foreach ($entries as $en) {
                echo '<tr><td><b>' . e($en['title']) . '</b><br><span class="small muted">von ' . e(gm_user_name((int)$en['user_id'])) . ' · ' . e(date('d.m.Y H:i', (int)$en['created'])) . '</span></td><td>'
                    . ($en['status'] === 'ok' ? '<span class="cm-chip on">gültig</span>' : '<span class="cm-chip bad">disqualifiziert</span><br><span class="small muted">' . e($en['dq_reason']) . '</span>') . '</td><td>';
                if ($en['status'] === 'ok') echo gm_form('entry_dq', ['id' => (int)$en['id'], 'back' => 'contests.php?edit=' . (int)$c['id']], ' class="cm-row"') . '<input name="reason" maxlength="300" required placeholder="Grund" aria-label="Grund der Disqualifikation" style="width:140px"><button class="btn btn-sm btn-danger">Disqualifizieren</button></form>';
                else echo gm_form('entry_ok', ['id' => (int)$en['id'], 'back' => 'contests.php?edit=' . (int)$c['id']]) . '<button class="btn btn-sm">Wieder zulassen</button></form>';
                echo '</td></tr>';
            }
            echo '</tbody></table></div>'; }
        echo '</section>';
        $voters = ct_voters((int)$c['id']);
        echo '<section class="cm-card sz-m"><h2>Abstimmende (' . count($voters) . ')</h2><p class="cm-hint">Wofür jemand gestimmt hat, bleibt geheim. Auffällig: sehr neue Konten oder gleiche IP-Kennung bei mehreren Konten.</p>';
        if (!$voters) echo '<p class="cm-empty">Noch niemand hat abgestimmt.</p>';
        else { echo '<div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th>Konto</th><th>Hinweise</th><th></th></tr></thead><tbody>';
            foreach ($voters as $v) {
                $flags = [];
                if ($v['days'] < 30) $flags[] = '<span class="cm-chip gold">Konto ' . (int)floor($v['days']) . ' Tage</span>';
                if ($v['shared_ip']) $flags[] = '<span class="cm-chip bad">IP auch bei ' . (int)$v['shared_ip'] . ' weiteren</span>';
                echo '<tr><td>' . e($v['name']) . '<br><span class="small muted">' . (int)$v['n'] . ' Stimmen</span></td><td>' . (implode(' ', $flags) ?: '<span class="small muted">–</span>') . '</td><td>'
                    . gm_form($v['void'] ? 'voter_ok' : 'voter_void', ['contest' => (int)$c['id'], 'voter' => $v['user_id'], 'back' => 'contests.php?edit=' . (int)$c['id']], $v['void'] ? '' : ' data-confirm="Alle Stimmen dieses Kontos in diesem Wettbewerb ungültig machen?"')
                    . '<button class="btn btn-sm' . ($v['void'] ? '' : ' btn-danger') . '">' . ($v['void'] ? 'Wiederherstellen' : 'Ungültig machen') . '</button></form></td></tr>';
            }
            echo '</tbody></table></div>'; }
        echo '</section>';
        if (gm_can($me, 'contests.manage')) echo '<section class="cm-card sz-xl">' . gm_form('ct_delete', ['id' => (int)$c['id']], ' class="cm-form" data-confirm="Wettbewerb mit allen Einreichungen und Stimmen endgültig löschen?"')
            . '<h2>Löschen</h2><p class="cm-hint">Löscht den Wettbewerb mit allen Einreichungen, Bildern und Stimmen. Zur Bestätigung die Kurzadresse „' . e($c['slug']) . '“ eintippen.</p>'
            . '<div class="cm-row"><input name="confirm" autocomplete="off" aria-label="Kurzadresse zur Bestätigung" style="max-width:260px"><button class="btn btn-danger">Endgültig löschen</button></div></form></section>';
    }
    echo '</div>';
    gm_page_foot();
    exit;
}

// ---------- Ein Wettbewerb ----------
if (isset($_GET['c'])) {
    $c = ct_contest_by_slug((string)$_GET['c']);
    if (!$c || !ct_visible($me, $c)) { http_response_code(404); render_notice_page(404, '🔍', 'Nicht gefunden', 'Diesen Wettbewerb gibt es nicht (mehr).'); }
    $phase = ct_phase($c);
    $cats = ct_categories((int)$c['id']);
    $entries = ct_entries((int)$c['id']);
    $uid = (int)($me['id'] ?? 0);
    $mine = $uid ? ct_user_entries((int)$c['id'], $uid) : [];
    $self = 'contests.php?c=' . rawurlencode($c['slug']);
    gm_page_head($c['title'], CT_KINDS[$c['kind']][0], gm_plain($c['theme'] !== '' ? $c['theme'] : $c['rules'], 160));
    echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><div class="cm-eyebrow">' . e(CT_KINDS[$c['kind']][1]) . '</div><h1 data-no-i18n>' . e($c['title']) . '</h1>'
        . ($c['theme'] !== '' ? '<p class="cm-lead">Thema: <b data-no-i18n>' . e($c['theme']) . '</b></p>' : '')
        . '<div class="cm-row" style="margin-top:10px">' . $phaseChip($c) . ($c['status'] === 'draft' ? '<span class="cm-chip bad">Entwurf</span>' : '') . '<span class="cm-chip">' . count($entries) . ' Einreichungen</span>'
        . '<span class="cm-sp"></span><a class="btn btn-sm" href="contests.php">← Alle</a>' . (ct_can_edit($me, $c) ? '<a class="btn btn-sm" href="contests.php?edit=' . (int)$c['id'] . '">✎ Bearbeiten</a>' : '') . '</div></section>';
    if ($c['image'] !== '') echo '<section class="cm-card sz-m">' . gm_img_tag((string)$c['image'], 'Titelbild: ' . $c['title'], 'cm-img tall', 'eager') . '</section>';
    echo '<section class="cm-card ' . ($c['image'] !== '' ? 'sz-m' : 'sz-l') . '"><h2>Regeln</h2><div class="cm-fmt">' . (gm_format((string)$c['rules']) ?: '<p class="muted">Keine besonderen Regeln.</p>') . '</div>'
        . '<p class="cm-hint">Immer gilt: nur eigene Werke, keine 18+-Inhalte, kein Spam. Verstöße führen zur Disqualifikation.</p></section>';
    echo '<section class="cm-card ' . ($c['image'] !== '' ? 'sz-xl' : 'sz-s') . '"><h2>Zeitplan</h2><dl class="small" style="margin:0"><dt class="muted">Beginn</dt><dd style="margin:0 0 6px">' . e(gm_dt((int)$c['starts'])) . '</dd>'
        . '<dt class="muted">Einsendeschluss</dt><dd style="margin:0 0 6px">' . e(gm_dt((int)$c['sub_end'])) . '</dd><dt class="muted">Ende der Abstimmung</dt><dd style="margin:0 0 6px">' . e(gm_dt((int)$c['vote_end'])) . '</dd>'
        . '<dt class="muted">Kategorien</dt><dd style="margin:0 0 6px">' . e(implode(', ', array_column($cats, 'name'))) . '</dd><dt class="muted">Stimmen je Kategorie</dt><dd style="margin:0">' . (int)$c['points'] . '</dd></dl></section>';

    // Einreichen
    if ($phase === 'submit' && $c['status'] === 'published') {
        $editId = (int)($_GET['entry'] ?? 0);
        $ed = null; foreach ($mine as $m) if ((int)$m['id'] === $editId && $m['status'] === 'ok') $ed = $m;
        echo '<section class="cm-card sz-xl" id="einreichen"><h2>' . ($ed ? '✎ Einreichung bearbeiten' : '📥 Einreichen') . '</h2>';
        if (!$me) echo '<p class="cm-empty">Zum Einreichen bitte <a href="admin.php?next=' . e(rawurlencode($self)) . '">anmelden</a>.</p>';
        elseif (!$ed && count($mine) >= (int)$c['max_entries']) echo '<p class="cm-empty">Du hast schon ' . count($mine) . ' von ' . (int)$c['max_entries'] . ' möglichen Einreichungen. Bearbeiten oder zurückziehen kannst du sie unten.</p>';
        elseif (gm_account_days($me) < ct_min_age('submit')) echo '<p class="cm-empty">Dein Konto ist noch zu neu – einreichen geht ab ' . ct_min_age('submit') . ' Tagen Kontoalter.</p>';
        else {
            $v = $ed ?? ['id' => 0, 'title' => '', 'description' => '', 'link_world' => '', 'link_avatar' => '', 'link_ext' => ''];
            echo gm_form('entry_save', ['contest' => (int)$c['id'], 'id' => (int)$v['id']], ' class="cm-form"', true)
                . '<div class="cm-f2"><div><label class="field" for="e-title">Titel</label><input id="e-title" name="title" maxlength="80" required value="' . e($v['title']) . '"></div>'
                . '<div><label class="field" for="e-img">Bild' . ($ed ? ' (leer = behalten)' : '') . ' – PNG, JPG oder WebP, max. 3 MB</label><input id="e-img" type="file" name="image" accept="image/png,image/jpeg,image/webp"' . ($ed ? '' : ' required') . '></div></div>'
                . '<label class="field" for="e-desc">Beschreibung</label><textarea id="e-desc" name="description" rows="4" maxlength="2000">' . e($v['description']) . '</textarea>'
                . '<div class="cm-f2"><div><label class="field" for="e-w">VRChat-Welt (optional)</label><input id="e-w" name="link_world" maxlength="200" value="' . e($v['link_world']) . '" placeholder="wrld_… oder Link"></div>'
                . '<div><label class="field" for="e-a">VRChat-Avatar (optional)</label><input id="e-a" name="link_avatar" maxlength="200" value="' . e($v['link_avatar']) . '" placeholder="avtr_… oder Link"></div>'
                . '<div><label class="field" for="e-x">Weiterer Link (optional, https)</label><input id="e-x" type="url" name="link_ext" maxlength="500" value="' . e($v['link_ext']) . '" placeholder="https://…"></div></div>'
                . ($ed ? '' : '<label class="cm-check"><input type="checkbox" name="rules_ok" value="1" required> <span>Das ist mein eigenes Werk, es enthält keine 18+-Inhalte und ich habe die Regeln gelesen.</span></label>')
                . '<div class="cm-row"><button class="btn btn-gold">' . ($ed ? 'Speichern' : 'Einreichen') . '</button>' . ($ed ? '<a class="btn btn-sm" href="' . e($self) . '#einreichen">Abbrechen</a>' : '') . '</div></form>';
        }
        echo '</section>';
    }

    // Abstimmen
    $denied = ct_vote_denied($me, $c);
    if ($phase === 'vote' && $c['status'] === 'published') {
        $my = $uid ? ct_my_votes((int)$c['id'], $uid) : [];
        // Reihenfolge je Konto gemischt (gegen Vorteile durch die Position), aber stabil
        $order = $entries;
        usort($order, fn($a, $b) => strcmp(hash('crc32b', $uid . '|' . $a['id']), hash('crc32b', $uid . '|' . $b['id'])));
        echo '<section class="cm-card sz-xl" id="abstimmen"><h2>🗳 Abstimmen</h2><p class="cm-hint">Je Kategorie ' . ((int)$c['points'] === 1 ? 'eine Stimme' : (int)$c['points'] . ' Stimmen, jede an eine andere Einreichung')
            . '. Ergebnisse und Zwischenstände sind bis ' . e(gm_dt((int)$c['vote_end'])) . ' geheim – auch für die Veranstalter. Bisher haben ' . ct_voter_count((int)$c['id']) . ' Konten abgestimmt.</p>';
        if ($denied) echo '<p class="cm-empty">' . e($denied) . ($me ? '' : ' <a href="admin.php?next=' . e(rawurlencode($self)) . '">Anmelden</a>') . '</p>';
        elseif (!$order) echo '<p class="cm-empty">Es gibt keine gültigen Einreichungen.</p>';
        else {
            echo gm_form('vote', ['contest' => (int)$c['id']], ' class="cm-form"');
            foreach ($cats as $cat) {
                echo '<fieldset class="cm-form" data-max="' . (int)$c['points'] . '" style="border:1px solid var(--border-color);border-radius:8px;padding:12px"><legend><b>' . e($cat['name']) . '</b> <span class="small muted">· noch <span data-left>' . (int)$c['points'] . '</span> frei</span></legend><div class="cm-f2">';
                foreach ($order as $en) {
                    $own = (int)$en['user_id'] === $uid;
                    echo '<label class="cm-vote"><input type="checkbox" name="v[' . (int)$cat['id'] . '][]" value="' . (int)$en['id'] . '"' . (in_array((int)$en['id'], $my[(int)$cat['id']] ?? [], true) ? ' checked' : '') . ($own ? ' disabled data-own' : '') . '>'
                        . '<span>' . e($en['title']) . ($own ? ' <small>(deine)</small>' : '') . '</span></label>';
                }
                echo '</div></fieldset>';
            }
            echo '<div class="cm-row"><button class="btn btn-gold">Stimmen speichern</button></div></form>';
        }
        echo '</section>';
    }

    // Ergebnis
    $res = ct_results($c);
    if ($res !== null) {
        $w = []; $html = [];
        foreach ($res as $r) {
            $h = '<h2>🏁 Ergebnis: ' . e($r['category']['name']) . '</h2>';
            if (!$r['rows']) $h .= '<p class="cm-empty">Keine gültigen Einreichungen.</p>';
            else { $h .= '<div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th>Platz</th><th>Einreichung</th><th>Punkte</th></tr></thead><tbody>';
                foreach ($r['rows'] as $row) $h .= '<tr><td><span class="cm-place' . ($row['place'] === 1 && $row['points'] > 0 ? ' p1' : '') . '">' . (int)$row['place'] . '</span>' . ($row['tie'] ? '<br><span class="small muted">geteilt</span>' : '') . '</td>'
                    . '<td><a href="#e' . (int)$row['entry']['id'] . '">' . e($row['entry']['title']) . '</a><br><span class="small muted">von ' . e(gm_user_name((int)$row['entry']['user_id'])) . '</span></td><td>' . (int)$row['points'] . '</td></tr>';
                $h .= '</tbody></table></div><p class="cm-hint">Gleichstand: gleicher Platz, der nächste Platz entfällt.</p>'; }
            $w[] = 2; $html[] = $h;
        }
        foreach (gm_fill($w) as $i => $x) echo '<section class="cm-card ' . gm_sz($x) . '">' . $html[$i] . '</section>';
    } elseif ($phase === 'done' && $c['status'] === 'published') echo '<section class="cm-card sz-xl"><p class="cm-empty">Das Ergebnis wird vorbereitet.</p></section>';
    echo '</div>';

    // Einreichungen (eigene zuerst sichtbar markiert)
    $show = $entries;
    if ($phase !== 'vote') foreach ($mine as $m) if ($m['status'] !== 'ok') $show[] = $m;   // eigene disqualifizierte sieht nur die Person selbst
    if ($phase === 'upcoming') $show = [];
    if ($show) {
        echo '<div class="cm-grid nx-masonry" aria-label="Einreichungen"><section class="cm-card sz-xl"><h2>Einreichungen</h2><p class="cm-hint">' . ($phase === 'vote' ? 'Die Reihenfolge ist für jede Person anders gemischt.' : 'In der Reihenfolge des Eingangs.') . '</p></section>';
        $cards = [];
        foreach ($show as $en) {
            $own = (int)$en['user_id'] === $uid;
            $h = '<article class="cm-tile" id="e' . (int)$en['id'] . '">' . gm_img_tag((string)$en['image'], $en['title'], 'cm-img') . '<h3 data-no-i18n>' . e($en['title']) . '</h3>'
                . '<div class="cm-meta"><span>von <span data-no-i18n>' . e(gm_user_name((int)$en['user_id'])) . '</span></span>' . ($own ? '<span class="cm-chip on">deine</span>' : '') . ($en['status'] !== 'ok' ? '<span class="cm-chip bad">disqualifiziert: ' . e($en['dq_reason']) . '</span>' : '') . '</div>'
                . ($en['description'] !== '' ? '<div class="cm-fmt small">' . gm_format((string)$en['description']) . '</div>' : '') . $links($en);
            if ($own && $phase === 'submit' && $en['status'] === 'ok') $h .= '<div class="cm-row"><a class="btn btn-sm" href="' . e($self) . '&amp;entry=' . (int)$en['id'] . '#einreichen">✎ Bearbeiten</a>'
                . gm_form('entry_withdraw', ['contest' => (int)$c['id'], 'id' => (int)$en['id']], ' data-confirm="Einreichung zurückziehen? Bild und Text werden gelöscht."') . '<button class="btn btn-sm btn-danger">Zurückziehen</button></form></div>';
            if ($me && !$own) $h .= gm_report_form('entry', (int)$en['id'], $self);
            $cards[] = $h . '</article>';
        }
        foreach (gm_fill(array_fill(0, count($cards), 1)) as $i => $x) echo '<section class="cm-card ' . gm_sz($x) . '">' . $cards[$i] . '</section>';
        echo '</div>';
    }
    gm_page_foot();
    exit;
}

// ---------- Übersicht ----------
$list = ct_list($me);
$filter = (string)($_GET['f'] ?? '');
$groups = ['open' => fn($c) => in_array(ct_phase($c), ['submit', 'vote', 'upcoming'], true), 'done' => fn($c) => in_array(ct_phase($c), ['done', 'cancelled'], true)];
if (isset($groups[$filter])) $list = array_values(array_filter($list, $groups[$filter]));
gm_page_head('Wettbewerbe & Game-Jams', '🏆', 'Wettbewerbe und Game-Jams der GhostNode-Community: einreichen, abstimmen, Ergebnisse.');
echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><div class="cm-eyebrow">Community</div><h1>🏆 Wettbewerbe &amp; Game-Jams</h1>'
    . '<p class="cm-lead">Zeig, was du baust: Welten, Avatare, Kunst und Spiele. Angemeldete reichen ihre Werke ein und stimmen danach ab – geheim bis zum Schluss, eigene Einreichungen zählen nicht.</p>'
    . '<div class="cm-row" style="margin-top:12px"><nav class="cm-tabs" aria-label="Filter"><a href="contests.php"' . ($filter === '' ? ' class="on" aria-current="page"' : '') . '>Alle</a><a href="contests.php?f=open"' . ($filter === 'open' ? ' class="on" aria-current="page"' : '') . '>Laufend &amp; demnächst</a><a href="contests.php?f=done"' . ($filter === 'done' ? ' class="on" aria-current="page"' : '') . '>Beendet</a></nav>'
    . '<span class="cm-sp"></span>' . ($canCreate ? '<a class="btn btn-gold" href="contests.php?new=1">＋ Wettbewerb anlegen</a>' : '') . '</div></section>';
if (!$list) echo '<section class="cm-card sz-xl"><p class="cm-empty">Gerade gibt es hier nichts. Schau bald wieder vorbei' . ($canCreate ? ' – oder leg den ersten Wettbewerb an.' : '.') . '</p></section>';
$cards = [];
foreach ($list as $c) {
    $ph = ct_phase($c);
    $when = ['upcoming' => 'Beginnt ' . gm_dt((int)$c['starts']), 'submit' => 'Einsendeschluss ' . gm_dt((int)$c['sub_end']), 'vote' => 'Abstimmung bis ' . gm_dt((int)$c['vote_end']), 'done' => 'Beendet ' . gm_dt((int)$c['vote_end']), 'cancelled' => 'Abgesagt'][$ph];
    $cards[] = '<article class="cm-tile">' . ($c['image'] !== '' ? gm_img_tag((string)$c['image'], '', 'cm-img') : '')
        . '<a class="cm-title" href="contests.php?c=' . e(rawurlencode($c['slug'])) . '"><h3 data-no-i18n>' . e($c['title']) . '</h3></a>'
        . '<div class="cm-row">' . $kindChip($c) . $phaseChip($c) . ($c['status'] === 'draft' ? '<span class="cm-chip bad">Entwurf</span>' : '') . '</div>'
        . ($c['theme'] !== '' ? '<p class="small" style="margin:0">Thema: <span data-no-i18n>' . e($c['theme']) . '</span></p>' : '')
        . '<div class="cm-meta"><span>' . e($when) . '</span><span>' . (int)$c['n_entries'] . ' Einreichungen</span></div></article>';
}
foreach (gm_fill(array_fill(0, count($cards), 1)) as $i => $x) echo '<section class="cm-card ' . gm_sz($x) . '">' . $cards[$i] . '</section>';
echo '</div>';
gm_page_foot();
