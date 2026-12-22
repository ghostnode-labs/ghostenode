<?php
declare(strict_types=1);
/**
 * 9.3 Auftrags-Board für Avatare, Welten und Kunst: Angemeldete stellen Anfragen ein (Kategorie, Budget als Text, Beschreibung, Frist),
 * Creator bieten an. Angebote sehen nur die fragende Person, die anbietende Person und die Moderation. Fragende schließen ihre Anfrage selbst.
 * <title>Auftrags-Board</title>
 *   creatorboard.php               offene Aufträge (&cat=avatar|world|art|asset|other)
 *   creatorboard.php?r=<id>        ein Auftrag mit Angeboten
 *   creatorboard.php?mine=1        meine Aufträge (auch geschlossene)
 * Nur angemeldet (Seitenregister: „users“). Rate-Limits, Meldungen und Entfernen durch die Moderation: inc/modules/creator.php. Keine Zahlungen, keine 18+-Inhalte.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/creator.php';
cr_schema();
$me = current_user();
if (!$me) { header('Location: admin.php?next=' . urlencode('creatorboard.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : ''))); exit; }
guard_post();
$uid = (int)$me['id'];
$isCreator = cr_is_creator($me);
$isMod = cr_is_mod($me);

function crb_back(string $url, string $msg = '', string $err = ''): never { $_SESSION['cr_flash'] = [$msg, $err]; header('Location: ' . $url, true, 303); exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string)($_POST['action'] ?? '');
    $rid = (int)($_POST['r'] ?? 0);
    $back = $rid ? 'creatorboard.php?r=' . $rid : 'creatorboard.php';
    try {
        if (!cr_csrf_ok((string)($_POST['cr_t'] ?? ''))) throw new CrError('Formular abgelaufen – bitte die Seite neu laden und noch einmal versuchen.');
        switch ($act) {
            case 'req_add': $id = cr_req_create($me, $_POST); crb_back('creatorboard.php?r=' . $id, 'Auftrag eingestellt.');
            case 'req_close': cr_req_close($me, $rid, true); crb_back($back, 'Auftrag geschlossen.');
            case 'req_open': cr_req_close($me, $rid, false); crb_back($back, 'Auftrag wieder geöffnet.');
            case 'offer': cr_offer_save($me, $rid, (string)($_POST['message'] ?? '')); crb_back($back . '#offers', 'Angebot gespeichert – die fragende Person sieht es jetzt.');
            case 'offer_withdraw': cr_offer_withdraw($me, $rid); crb_back($back, 'Angebot zurückgezogen.');
            case 'report': cr_report($me, (string)($_POST['kind'] ?? ''), (int)($_POST['ref'] ?? 0), (string)($_POST['reason'] ?? ''), (string)($_POST['detail'] ?? '')); crb_back($back, 'Danke – die Moderation schaut sich das an.');
        }
        throw new CrError('Unbekannte Aktion.');
    } catch (CrError $e) { crb_back($back, '', $e->getMessage()); }
    catch (Throwable $e) { error_log('creatorboard.php: ' . $e->getMessage()); crb_back($back, '', 'Das hat nicht geklappt – bitte später noch einmal.'); }
}
[$flash, $ferr] = $_SESSION['cr_flash'] ?? ['', ''];
unset($_SESSION['cr_flash']);
header('X-Robots-Tag: noindex, nofollow');
$form = function (string $action, array $hidden = [], string $attrs = ''): string {
    $h = '<form method="POST" action="creatorboard.php"' . $attrs . '>' . cr_csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return $h;
};
$report = function (string $kind, int $ref, int $rid) use ($form): string {
    $h = '<details class="cr-report"><summary>⚑ Melden</summary>' . $form('report', ['kind' => $kind, 'ref' => $ref, 'r' => $rid]) . '<label>Grund <select name="reason">';
    foreach (CR_REPORT_REASONS as $k => $l) $h .= '<option value="' . $k . '">' . e($l) . '</option>';
    return $h . '</select></label><label>Hinweis (optional) <textarea name="detail" rows="2" maxlength="500"></textarea></label><button class="btn btn-sm">Meldung senden</button></form></details>';
};
$chip = fn(string $txt, string $cls = '') => '<span class="cr-chip' . ($cls !== '' ? ' ' . $cls : '') . '">' . $txt . '</span>';
$fill = function (array $cards): string {
    for ($i = count($cards) - 1; $i >= 0 && array_sum(array_column($cards, 0)) % 4; $i--) if ($cards[$i][0] === 1) $cards[$i][0] = 2;
    $sum = array_sum(array_column($cards, 0));
    if ($cards && $sum % 4) $cards[count($cards) - 1][0] = min(4, $cards[count($cards) - 1][0] + 4 - $sum % 4);
    $h = ''; foreach ($cards as $c) $h .= '<section class="cr-card sz-' . ['', 's', 'm', 'l', 'xl'][$c[0]] . '">' . $c[1] . '</section>';
    return $h;
};
$status = fn(array $r) => $r['status'] === 'removed' ? $chip('entfernt (Moderation)', 'bad') : ($r['status'] === 'closed' ? $chip('geschlossen', 'off') : ($r['expired'] ? $chip('Frist abgelaufen', 'off') : $chip('offen', 'ok')));
$mode = isset($_GET['r']) ? 'one' : (isset($_GET['mine']) ? 'mine' : 'list');
$cat = (string)($_GET['cat'] ?? '');
if (!isset(CR_CATS[$cat])) $cat = '';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Auftrags-Board · GhostNode</title><meta name="robots" content="noindex, nofollow">
<?php echo emoji_favicon('auftraege'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.crb{padding:0;display:block}
.cr-wrap{box-sizing:border-box;width:100%;padding-top:30px;padding-bottom:60px}
.cr-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.cr-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.cr-grid{grid-template-columns:minmax(0,1fr)}}
.cr-grid>.sz-s{grid-column:span 1}.cr-grid>.sz-m{grid-column:span 2}.cr-grid>.sz-l{grid-column:span 3}.cr-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.cr-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.cr-grid>*{grid-column:1 / -1 !important}}
.cr-card{border:1px solid var(--border-color);background:var(--panel-bg);padding:18px 20px;min-width:0;border-radius:10px}
.cr-card h1{margin:0;overflow-wrap:anywhere}.cr-card h2{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px}
.cr-chip{display:inline-flex;align-items:center;min-height:24px;padding:2px 10px;margin:4px 6px 0 0;font-size:.8rem;border:1px solid var(--border-color);border-radius:999px;color:var(--text-main)}
.cr-chip.ok{border-color:var(--accent-green);color:var(--accent-green)}.cr-chip.off{color:var(--text-muted)}.cr-chip.bad{border-color:var(--accent-red);color:var(--accent-red)}
.cr-text{white-space:pre-wrap;line-height:1.55;margin:0;overflow-wrap:anywhere}
.muted{color:var(--text-muted);font-size:.85rem}
.cr-ok{border-color:var(--accent-green)}.cr-bad{border-color:var(--accent-red)}
.cr-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0}
.cr-f{display:block;margin:10px 0}.cr-f>span{display:block;font-size:.85rem;color:var(--text-muted);margin-bottom:4px}
.cr-f input,.cr-f select,.cr-f textarea,.cr-report select,.cr-report textarea{width:100%;box-sizing:border-box;min-height:36px}
.cr-two{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}@media (max-width:519px){.cr-two{grid-template-columns:1fr}}
.cr-filter{display:flex;flex-wrap:wrap;gap:6px;margin:12px 0 0}
.cr-filter a{display:inline-flex;align-items:center;min-height:32px;padding:4px 12px;border:1px solid var(--border-color);border-radius:999px;text-decoration:none;color:var(--text-main);font-size:.85rem}
.cr-filter a[aria-current]{border-color:var(--accent-cyan);color:var(--accent-cyan);font-weight:600}
.cr-req{display:block;text-decoration:none;color:inherit}.cr-req b{display:block;overflow-wrap:anywhere}
.cr-req p{margin:6px 0 0;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.cr-report{margin-top:10px}.cr-report summary{cursor:pointer;min-height:28px;display:inline-flex;align-items:center;color:var(--text-muted);font-size:.85rem}
.cr-report form{margin-top:8px}.cr-report label{display:block;margin:6px 0;font-size:.85rem}
.cr-list{list-style:none;margin:0;padding:0}.cr-list li{padding:12px 0;border-bottom:1px solid rgba(134,150,171,.25)}.cr-list li:last-child{border-bottom:0}
.cr-hint{font-size:.8rem;color:var(--text-muted);margin:8px 0 0}
dl.cr-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 14px;margin:10px 0}.cr-dl dt{color:var(--text-muted);font-size:.85rem}.cr-dl dd{margin:0;overflow-wrap:anywhere}
</style></head><body class="crb">
<main class="wrapper cr-wrap" id="main">
<?php if ($flash): ?><div class="cr-card cr-ok" role="status" style="margin-bottom:14px">✓ <?php echo e($flash); ?></div><?php endif; ?>
<?php if ($ferr): ?><div class="cr-card cr-bad" role="alert" style="margin-bottom:14px"><?= gn_ui('warnung') ?> <?php echo e($ferr); ?></div><?php endif; ?>
<div class="cr-grid nx-masonry">
<?php
$catOpts = function (string $sel = '') { $o = '<option value="">– bitte wählen –</option>'; foreach (CR_CATS as $k => $l) $o .= '<option value="' . $k . '"' . ($k === $sel ? ' selected' : '') . '>' . e($l) . '</option>'; return $o; };
$cardOf = function (array $r) use ($status) {
    return '<a class="cr-req" href="creatorboard.php?r=' . $r['id'] . '"><b class="user-content">' . e($r['title']) . '</b>'
        . '<span>' . e(CR_CATS[$r['category']] ?? '') . '</span> ' . $status($r)
        . ($r['budget'] !== '' ? '<span class="cr-chip">💶 <span class="user-content">' . e($r['budget']) . '</span></span>' : '')
        . ($r['deadline'] !== '' ? '<span class="cr-chip">⏰ bis ' . e(date('d.m.Y', strtotime($r['deadline']))) . '</span>' : '')
        . '<p class="muted user-content">' . e($r['descr']) . '</p>'
        . '<small class="muted"><span data-no-i18n>' . e($r['name']) . '</span> · ' . e(date('d.m.Y', $r['created'])) . ' · ' . ((int)$r['offers'] === 1 ? '1 Angebot' : (int)$r['offers'] . ' Angebote') . '</small></a>';
};
$head = '<h1>Auftrags-Board</h1><p class="muted" style="margin:8px 0 0">Auftrags-Board für Avatare, Welten und Kunst: Beschreibe, was du suchst – Creator melden sich mit einem Angebot. Bezahlt wird nie über GhostNode, sondern direkt beim Creator; GhostNode nimmt keine Provision. Nur jugendfreie Aufträge.</p>'
    . '<div class="cr-row" style="margin-top:12px"><a class="btn" href="creatorboard.php">Offene Aufträge</a><a class="btn" href="creatorboard.php?mine=1">Meine Aufträge</a><a class="btn" href="creator.php">Creator</a>' . ($isCreator ? '<a class="btn" href="creator.php?studio=1">Creator-Studio</a>' : '') . '</div>';
if (!cr_on('board')) {
    echo $fill([[4, $head], [4, '<p class="muted">Das Auftrags-Board ist gerade ausgeschaltet.</p>']]);
} elseif ($mode === 'one') {
    $r = cr_req((int)$_GET['r']);
    if (!$r || ($r['status'] === 'removed' && !$isMod && $r['user_id'] !== $uid)) { http_response_code(404); echo $fill([[4, $head], [4, '<h2>Auftrag nicht gefunden</h2><p class="muted">Diesen Auftrag gibt es nicht (mehr).</p>']]); }
    else {
        $own = $r['user_id'] === $uid;
        $removed = $r['status'] === 'removed';
        $c = '<h1 class="user-content" style="font-size:1.4rem">' . e($removed && !$isMod ? '(entfernt)' : $r['title']) . '</h1><div>' . $status($r) . '</div>'
            . '<dl class="cr-dl"><dt>Kategorie</dt><dd>' . e(CR_CATS[$r['category']] ?? '') . '</dd><dt>Budget</dt><dd class="user-content">' . e($r['budget'] !== '' ? $r['budget'] : '–') . '</dd>'
            . '<dt>Frist</dt><dd>' . e($r['deadline'] !== '' ? date('d.m.Y', strtotime($r['deadline'])) : 'keine') . '</dd><dt>Von</dt><dd data-no-i18n>' . e($r['name']) . '</dd><dt>Eingestellt</dt><dd>' . e(date('d.m.Y H:i', $r['created'])) . '</dd></dl>'
            . ($removed && !$isMod ? '<p class="muted">Dieser Auftrag wurde von der Moderation entfernt.</p>' : '<p class="cr-text user-content">' . e($r['descr']) . '</p>');
        if ($own && !$removed) $c .= '<div class="cr-row">' . ($r['status'] === 'open' ? $form('req_close', ['r' => $r['id']], ' data-confirm="Auftrag schließen? Es kommen dann keine neuen Angebote mehr."') . '<button class="btn">Auftrag schließen</button></form>'
            : $form('req_open', ['r' => $r['id']]) . '<button class="btn">Wieder öffnen</button></form>') . '</div>';
        elseif (!$own) $c .= $report('request', $r['id'], $r['id']);
        $offers = cr_offers($r, $me);
        $o = '<h2 id="offers">Angebote (' . (int)$r['offers'] . ')</h2>';
        if ($own || $isMod) {
            if (!$offers) $o .= '<p class="muted">Noch keine Angebote.</p>';
            else {
                $o .= '<ul class="cr-list">';
                foreach ($offers as $of) $o .= '<li><b data-no-i18n>' . e($of['name']) . '</b>' . ($of['status'] === 'removed' ? ' ' . $chip('entfernt', 'bad') : '') . ' <small class="muted">' . e(date('d.m.Y', (int)$of['created'])) . '</small>'
                    . '<p class="cr-text user-content" style="margin:6px 0">' . e($of['message']) . '</p>'
                    . ($of['page'] !== '' ? '<a class="btn btn-sm" href="' . e(cr_url($of['page'])) . '">Creator-Seite ansehen</a>' : '')
                    . ($own ? $report('offer', $of['id'], $r['id']) : '') . '</li>';
                $o .= '</ul><p class="cr-hint">Meldet euch direkt über die Creator-Seite oder die dort verlinkten Shops. Zahlt nie im Voraus an Unbekannte ohne Absicherung.</p>';
            }
        } else {
            $o .= '<p class="muted">Angebote sieht nur die Person, die den Auftrag eingestellt hat.</p>';
            $mine = $offers[0] ?? null;
            if ($mine) $o .= '<p><b>Dein Angebot:</b></p><p class="cr-text user-content">' . e($mine['message']) . '</p>';
            if ($isCreator && $r['status'] === 'open' && !$r['expired'] && !cr_banned($uid)) {
                $o .= $form('offer', ['r' => $r['id']]) . '<label class="cr-f"><span>' . ($mine ? 'Angebot ändern' : 'Dein Angebot (Preis, Zeitrahmen, Beispiele)') . '</span><textarea name="message" rows="4" maxlength="1000" required minlength="10">' . e($mine['message'] ?? '') . '</textarea></label>'
                    . '<button class="btn btn-gold">' . ($mine ? 'Angebot speichern' : 'Angebot senden') . '</button></form>';
                if ($mine) $o .= $form('offer_withdraw', ['r' => $r['id']], ' data-confirm="Angebot zurückziehen?"') . '<button class="btn btn-sm">Angebot zurückziehen</button></form>';
            } elseif (!$isCreator) $o .= '<p class="cr-hint">Angebote können nur Creator abgeben.</p>';
        }
        echo $fill([[4, $head], [2, $c], [2, $o]]);
    }
} else {
    $list = $mode === 'mine' ? cr_req_list('', 200, $uid) : cr_req_list($cat);
    $filter = '';
    if ($mode === 'list') {
        $filter = '<nav class="cr-filter" aria-label="Nach Kategorie filtern"><a href="creatorboard.php"' . ($cat === '' ? ' aria-current="true"' : '') . '>Alle</a>';
        foreach (CR_CATS as $k => $l) $filter .= '<a href="creatorboard.php?cat=' . $k . '"' . ($cat === $k ? ' aria-current="true"' : '') . '>' . e($l) . '</a>';
        $filter .= '</nav>';
    }
    $cards = [[4, $head . $filter]];
    if (!cr_banned($uid)) $cards[] = [2, $form('req_add') . '<h2>＋ Neuer Auftrag</h2>'
        . '<div class="cr-two"><label class="cr-f"><span>Kategorie</span><select name="category" required>' . $catOpts() . '</select></label><label class="cr-f"><span>Budget (Text, z. B. „bis 80 €“)</span><input type="text" name="budget" maxlength="80"></label></div>'
        . '<label class="cr-f"><span>Titel</span><input type="text" name="title" maxlength="100" required minlength="4"></label>'
        . '<label class="cr-f"><span>Beschreibung (was, Stil, Plattform PC/Quest, Beispiele)</span><textarea name="descr" rows="5" maxlength="2000" required minlength="20"></textarea></label>'
        . '<label class="cr-f"><span>Frist (optional)</span><input type="date" name="deadline" min="' . date('Y-m-d') . '" max="' . date('Y-m-d', strtotime('+2 years')) . '"></label>'
        . '<p class="cr-hint">Höchstens ' . cr_int('req_day') . ' neue Aufträge am Tag. Keine Kontaktdaten Dritter, keine 18+-Inhalte.</p><button class="btn btn-gold">Auftrag einstellen</button></form>'];
    else $cards[] = [2, '<p class="muted">Dein Konto ist für den Creator-Bereich gesperrt.</p>'];
    if (!$list) $cards[] = [2, '<p class="muted">' . ($mode === 'mine' ? 'Du hast noch keine Aufträge eingestellt.' : 'Gerade keine offenen Aufträge' . ($cat !== '' ? ' in dieser Kategorie' : '') . '.') . '</p>'];
    foreach ($list as $r) $cards[] = [2, $cardOf($r)];
    echo $fill($cards);
}
?>
</div>
</main>
<script>document.addEventListener('submit', function (e) { var m = e.target.getAttribute('data-confirm'); if (m && !confirm(m)) e.preventDefault(); });</script>
</body></html>
