<?php
declare(strict_types=1);
/**
 * 9.3 Creator-Seiten: Verzeichnis, öffentliche Seite (Portfolio, Aufträge, Warteliste, Shop-Links) und das eigene Creator-Studio mit Statistik.
 * <title>Creator</title>
 *   creator.php                    Verzeichnis aller öffentlichen Creator-Seiten
 *   creator.php?u=<adresse>        öffentliche Seite (gleiche Adresse wie das Profil /u/<adresse>); &cat=<kategorie> filtert das Portfolio
 *   creator.php?studio=1&tab=…     eigenes Creator-Studio (Seite, Portfolio, Links, Warteliste, Statistik) – nur Creator
 *   creator.php?img=<id>&s=t|f     Bild (Vorschau / groß) – nur sichtbare Bilder, immer neu kodiert, fester Bild-Typ
 *   creator.php?go=<id>            Shop-Link öffnen (zählt den Klick; nur gespeicherte Ziele – keine offene Weiterleitung)
 * Logik: inc/modules/creator.php. Alles SFW; keine Zahlungen, keine Provision.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/creator.php';
cr_schema();
$me = current_user();

// ---------- Bild ausliefern ----------
if (isset($_GET['img'])) {
    $it = cr_item((int)$_GET['img']);
    $thumb = ($_GET['s'] ?? 't') !== 'f';
    $f = $it && preg_match('/^[0-9a-f]{24}$/', (string)$it['file']) ? cr_img_dir() . '/' . $it['file'] . ($thumb ? '.t' : '.f') : '';
    while (ob_get_level()) ob_end_clean();
    if (!$it || !cr_item_visible($it, $me) || !is_file($f) || !in_array($it['mime'], ['image/webp', 'image/png', 'image/jpeg'], true)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Nicht gefunden.'); }
    $etag = '"' . $it['file'] . ($thumb ? 't' : 'f') . '"';
    header('Content-Type: ' . $it['mime']);
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Content-Disposition: inline; filename="creator-' . $it['id'] . ($it['mime'] === 'image/png' ? '.png' : '.webp') . '"');
    // nur öffentlich sichtbare Bilder dürfen in geteilte Caches; Entwürfe, ausgeblendete und Moderations-Ansichten nie
    header('Cache-Control: ' . (cr_item_visible($it, null) ? 'public, max-age=3600' : 'private, no-store'));
    header('ETag: ' . $etag);
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
    header('Content-Length: ' . filesize($f));
    readfile($f);
    exit;
}

// ---------- Shop-Link öffnen (Klick zählen) ----------
if (isset($_GET['go'])) {
    $l = cr_link((int)$_GET['go']);
    $page = $l ? cr_page($l['user_id']) : null;
    if (!$l || !cr_on('links') || !(cr_live($page) || ($me && (int)$me['id'] === $l['user_id'])) || !cr_link_ok((string)$l['url'])) { http_response_code(404); render_notice_page(404, '🔗', 'Link nicht gefunden', 'Diesen Link gibt es nicht (mehr).'); }
    cr_stat_hit($l['user_id'], 'click', $l['id'], $me);
    header('Cache-Control: no-store');
    header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen „Origin: null“ → guard_post lehnt ab; nach außen geht weiterhin nichts
    header('X-Robots-Tag: noindex, nofollow');
    header('Location: ' . $l['url'], true, 302);
    exit;
}

// ---------- Aufruf eines Portfolio-Bilds zählen (Großansicht, ohne Anmeldung) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'hit') {
    while (ob_get_level()) ob_end_clean();
    header('Cache-Control: no-store');
    if (!same_origin_request()) { http_response_code(403); exit; }
    $it = cr_item((int)($_POST['item'] ?? 0));
    if ($it && $it['hidden'] === 0 && cr_item_visible($it, null)) cr_stat_hit($it['user_id'], 'item', $it['id'], $me);
    http_response_code(204);
    exit;
}

guard_post();

/** Zurück zur Seite (PRG), Meldung über die Sitzung */
function cr_back(string $url, string $msg = '', string $err = ''): never {
    $_SESSION['cr_flash'] = [$msg, $err];
    header('Location: ' . $url, true, 303);
    exit;
}
$back = 'creator.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string)($_POST['action'] ?? '');
    if (!$me) { header('Location: admin.php?next=' . urlencode('creator.php'), true, 303); exit; }
    $uid = (int)$me['id'];
    $tab = preg_replace('/[^a-z]/', '', (string)($_POST['tab'] ?? 'page')) ?: 'page';
    $back = !empty($_POST['slug']) && preg_match(ME_SLUG_RE, (string)$_POST['slug']) && in_array($act, ['wait_join', 'wait_leave', 'report', 'review_save', 'review_del'], true)
        ? cr_url((string)$_POST['slug']) : 'creator.php?studio=1&tab=' . $tab;
    try {
        if (!cr_csrf_ok((string)($_POST['cr_t'] ?? ''))) throw new CrError('Formular abgelaufen – bitte die Seite neu laden und noch einmal versuchen.');
        $studio = ['page_save', 'item_add', 'item_save', 'item_move', 'item_del', 'link_add', 'link_del', 'link_move', 'wait_mark'];
        if (in_array($act, $studio, true) && !cr_is_creator($me)) throw new CrError('Dafür brauchst du Creator-Rechte.');
        switch ($act) {
            case 'page_save':
                $slug = strtolower(trim((string)($_POST['address'] ?? '')));
                if ($slug !== '' && $slug !== cr_slug($uid)) cr_slug_set($uid, $slug);
                $p = cr_page_save($uid, $_POST);
                if ($p['enabled'] && cr_slug($uid) === '') throw new CrError('Gespeichert – zum Veröffentlichen fehlt noch eine Adresse.');
                cr_back($back, 'Creator-Seite gespeichert.');
            case 'item_add': {
                $files = $_FILES['files'] ?? null;
                $ok = 0; $errs = [];
                if ($files && is_array($files['name'])) foreach ($files['name'] as $k => $n) {
                    if (($files['error'][$k] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
                    try { cr_item_add($uid, ['name' => $n, 'tmp_name' => $files['tmp_name'][$k], 'error' => $files['error'][$k], 'size' => $files['size'][$k]], ['category' => (string)($_POST['category'] ?? 'other'), 'title' => (string)($_POST['title'] ?? '')]); $ok++; }
                    catch (CrError $e) { $errs[] = '„' . mb_substr(basename((string)$n), 0, 60) . '“: ' . $e->getMessage(); }
                }
                if (!$ok && !$errs) throw new CrError('Bitte mindestens ein Bild auswählen.');
                cr_back($back, $ok ? $ok . ' Bild(er) hinzugefügt.' : '', implode(' · ', $errs));
            }
            case 'item_save': cr_item_update($uid, (int)($_POST['id'] ?? 0), $_POST); cr_back($back . '#it' . (int)($_POST['id'] ?? 0), 'Bild gespeichert.');
            case 'item_move': cr_item_move($uid, (int)($_POST['id'] ?? 0), (int)($_POST['dir'] ?? 1)); cr_back($back . '#it' . (int)($_POST['id'] ?? 0));
            case 'item_del': cr_item_delete($uid, (int)($_POST['id'] ?? 0)); cr_back($back, 'Bild gelöscht.');
            case 'link_add': cr_link_add($uid, $_POST); cr_back($back, 'Link hinzugefügt.');
            case 'link_del': cr_link_delete($uid, (int)($_POST['id'] ?? 0)); cr_back($back, 'Link entfernt.');
            case 'link_move': cr_link_move($uid, (int)($_POST['id'] ?? 0), (int)($_POST['dir'] ?? 1)); cr_back($back);
            case 'wait_mark': cr_wait_mark($uid, (int)($_POST['id'] ?? 0), (string)($_POST['status'] ?? '')); cr_back($back, ($_POST['status'] ?? '') === 'done' ? 'Als erledigt markiert.' : 'Von der Liste entfernt.');
            case 'wait_join': {
                $pr = cr_public((string)($_POST['slug'] ?? ''), $me);
                if (!$pr) throw new CrError('Creator nicht gefunden.');
                $pos = cr_wait_join($pr['uid'], $me, (string)($_POST['note'] ?? ''));
                cr_back($back . '#wait', 'Du stehst auf der Warteliste – Platz ' . $pos . '.');
            }
            case 'wait_leave': {
                $pr = cr_public((string)($_POST['slug'] ?? ''), $me);
                if ($pr) cr_wait_leave($pr['uid'], $uid);
                cr_back($back . '#wait', 'Du hast die Warteliste verlassen.');
            }
            case 'verify_request': cv_request($me, (string)($_POST['note'] ?? '')); cr_back($back, 'Antrag gesendet – die Moderation prüft ihn.');
            case 'verify_cancel': cv_cancel($me); cr_back($back, 'Antrag zurückgezogen.');
            case 'review_save': {
                $pr = cr_public((string)($_POST['slug'] ?? ''), $me);
                if (!$pr || !$pr['live']) throw new CrError('Creator nicht gefunden.');
                rvw_save($me, 'creator', (string)$pr['uid'], (int)($_POST['stars'] ?? 0), (string)($_POST['body'] ?? ''));
                cr_back($back . '#reviews', 'Danke für deine Bewertung!');
            }
            case 'review_del': {
                $pr = cr_public((string)($_POST['slug'] ?? ''), $me);
                if ($pr) rvw_delete_own($me, 'creator', (string)$pr['uid']);
                cr_back($back . '#reviews', 'Bewertung zurückgenommen.');
            }
            case 'report':
                cr_report($me, (string)($_POST['kind'] ?? ''), (int)($_POST['ref'] ?? 0), (string)($_POST['reason'] ?? ''), (string)($_POST['detail'] ?? ''));
                cr_back($back, 'Danke – die Moderation schaut sich das an.');
        }
        throw new CrError('Unbekannte Aktion.');
    } catch (CrError $e) {
        cr_back($back, '', $e->getMessage());
    } catch (Throwable $e) {
        error_log('creator.php: ' . $e->getMessage());
        cr_back($back, '', 'Das hat nicht geklappt – bitte später noch einmal.');
    }
}

[$flash, $ferr] = (session_status() === PHP_SESSION_ACTIVE ? $_SESSION['cr_flash'] ?? null : null) ?? ['', ''];
if (session_status() === PHP_SESSION_ACTIVE) unset($_SESSION['cr_flash']);
$mode = isset($_GET['studio']) ? 'studio' : (isset($_GET['u']) ? 'page' : 'dir');
$pr = null;
if ($mode === 'page') {
    $pr = cr_public((string)$_GET['u'], $me);
    if (!$pr) http_response_code(404);
    elseif ($pr['live']) cr_stat_hit($pr['uid'], 'view', 0, $me);
}
if ($mode === 'studio' && !$me) { header('Location: admin.php?next=' . urlencode('creator.php?studio=1')); exit; }
$isCreator = $me && cr_is_creator($me);
$title = $mode === 'page' ? ($pr ? $pr['name'] . ' · Creator' : 'Creator nicht gefunden') : ($mode === 'studio' ? 'Creator-Studio' : 'Creator');
$index = $mode === 'dir' || ($pr && $pr['live'] && !empty(me_get($pr['uid'])['d']['index']));
header('X-Robots-Tag: ' . ($index ? 'index, follow' : 'noindex, nofollow'));
header('Referrer-Policy: strict-origin-when-cross-origin');
$form = function (string $action, array $hidden = [], string $attrs = ''): string {
    $h = '<form method="POST" action="creator.php"' . $attrs . '>' . cr_csrf_field() . '<input type="hidden" name="action" value="' . e($action) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
    return $h;
};
$chip = fn(string $txt, string $cls = '') => '<span class="cr-chip' . ($cls !== '' ? ' ' . $cls : '') . '">' . $txt . '</span>';
/** Karten auffüllen, bis jede Reihe des 4er-Rasters voll ist (wie u.php) */
$fill = function (array $cards): string {
    for ($i = count($cards) - 1; $i >= 0 && array_sum(array_column($cards, 0)) % 4; $i--) if ($cards[$i][0] === 1) $cards[$i][0] = 2;
    $sum = array_sum(array_column($cards, 0));
    if ($cards && $sum % 4) $cards[count($cards) - 1][0] = min(4, $cards[count($cards) - 1][0] + 4 - $sum % 4);
    $h = '';
    foreach ($cards as $c) $h .= '<section class="cr-card sz-' . ['', 's', 'm', 'l', 'xl'][$c[0]] . '"' . ($c[2] ?? '') . '>' . $c[1] . '</section>';
    return $h;
};
$reportForm = function (string $kind, int $ref, string $slug = '') use ($form, $me): string {
    if (!$me) return '';
    $h = '<details class="cr-report"><summary>⚑ Melden</summary>' . $form('report', ['kind' => $kind, 'ref' => $ref, 'slug' => $slug, 'tab' => 'page'])
        . '<label>Grund <select name="reason">';
    foreach (CR_REPORT_REASONS as $k => $l) $h .= '<option value="' . $k . '">' . e($l) . '</option>';
    return $h . '</select></label><label>Hinweis (optional) <textarea name="detail" rows="2" maxlength="500"></textarea></label><button class="btn btn-sm">Meldung senden</button></form></details>';
};
// über /c/<adresse> aufgerufen: relative Pfade (CSS, Menü, Formulare) auf das Verzeichnis der Webseite beziehen (wie u.php)
$baseDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/creator.php'))), '/') . '/';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<base href="<?php echo e($baseDir); ?>">
<title><?php echo e($title); ?> · GhostNode</title>
<meta name="robots" content="<?php echo $index ? 'index, follow' : 'noindex, nofollow'; ?>">
<?php if ($pr && $pr['live']): ?><link rel="canonical" href="<?php echo e(cr_share_url($pr['slug'])); ?>"><?php if ($pr['page']['headline'] !== ''): ?><meta name="description" content="<?php echo e($pr['page']['headline']); ?>"><?php endif; endif; ?>
<?php echo emoji_favicon('creator'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.cr{padding:0;display:block}
.cr-wrap{box-sizing:border-box;width:100%;padding-top:30px;padding-bottom:60px}
.cr-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.cr-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.cr-grid{grid-template-columns:minmax(0,1fr)}}
.cr-grid>.sz-s{grid-column:span 1}.cr-grid>.sz-m{grid-column:span 2}.cr-grid>.sz-l{grid-column:span 3}.cr-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.cr-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.cr-grid>*{grid-column:1 / -1 !important}}
.cr-card{border:1px solid var(--border-color);background:var(--panel-bg);padding:18px 20px;min-width:0;border-radius:10px}
.cr-card h1{margin:0;overflow-wrap:anywhere}.cr-card h2{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px}
.cr-head{display:flex;gap:18px;align-items:center;flex-wrap:wrap}
.cr-av{flex:0 0 auto;width:76px;height:76px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:2rem;font-weight:800;background:linear-gradient(135deg,var(--accent-cyan),var(--accent-gold));color:#04060a}
.cr-chip{display:inline-flex;align-items:center;min-height:24px;padding:2px 10px;margin:4px 6px 0 0;font-size:.8rem;border:1px solid var(--border-color);border-radius:999px;color:var(--text-main)}
.cr-chip.ok{border-color:var(--accent-green);color:var(--accent-green)}.cr-chip.off{color:var(--text-muted)}.cr-chip.badge{border-color:var(--accent-purple);color:var(--accent-purple)}.cr-chip.cr-ok{border-color:var(--accent-green);color:var(--accent-green)}
.cr-stars{color:var(--accent-gold);letter-spacing:2px}.cr-revs li{margin:10px 0}
.cr-stars-in{border:0;margin:0 0 8px;padding:0;display:flex;flex-direction:row-reverse;justify-content:flex-end;gap:2px}.cr-stars-in legend{float:left;width:100%;font-size:.85rem;color:var(--text-muted);margin-bottom:4px}
.cr-stars-in input{position:absolute;opacity:0;width:1px;height:1px}.cr-stars-in label{display:inline-flex;align-items:center;justify-content:center;min-width:44px;min-height:44px;font-size:1.6rem;color:var(--text-muted);cursor:pointer}
.cr-stars-in input:checked~label,.cr-stars-in label:hover,.cr-stars-in label:hover~label{color:var(--accent-gold)}.cr-stars-in input:focus-visible+label{outline:2px solid var(--accent-cyan);outline-offset:2px}
.cr-text{white-space:pre-wrap;line-height:1.55;margin:0;overflow-wrap:anywhere}
.muted{color:var(--text-muted);font-size:.85rem}
.cr-ok{border-color:var(--accent-green)}.cr-bad{border-color:var(--accent-red);color:var(--text-main)}
.cr-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0}
.cr-f{display:block;margin:10px 0}.cr-f>span{display:block;font-size:.85rem;color:var(--text-muted);margin-bottom:4px}
.cr-f input[type=text],.cr-f input[type=url],.cr-f input[type=number],.cr-f input[type=date],.cr-f select,.cr-f textarea,.cr-report select,.cr-report textarea{width:100%;box-sizing:border-box;min-height:36px}
.cr-two{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}@media (max-width:519px){.cr-two{grid-template-columns:1fr}}
.cr-check{display:flex;gap:10px;align-items:flex-start;min-height:28px;margin:8px 0;cursor:pointer}.cr-check input{width:20px;height:20px;flex:none;margin-top:2px}
.cr-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:14px 0 18px}
.cr-tabs a{display:inline-flex;align-items:center;min-height:36px;padding:6px 12px;border:1px solid var(--border-color);border-radius:8px;color:var(--text-muted);text-decoration:none;font-size:.85rem}
.cr-tabs a[aria-current]{color:var(--accent-cyan);border-color:var(--accent-cyan)}
.cr-filter{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 12px}
.cr-filter a{display:inline-flex;align-items:center;min-height:32px;padding:4px 12px;border:1px solid var(--border-color);border-radius:999px;text-decoration:none;color:var(--text-main);font-size:.85rem}
.cr-filter a[aria-current]{border-color:var(--accent-cyan);color:var(--accent-cyan);font-weight:600}
.cr-gal{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:12px}
.cr-th{display:block;text-decoration:none;color:inherit;border:1px solid var(--border-color);border-radius:8px;overflow:hidden;background:var(--panel-bg)}
.cr-th img{display:block;width:100%;aspect-ratio:4/3;object-fit:cover}
.cr-th span{display:block;padding:6px 10px;font-size:.85rem;overflow-wrap:anywhere}.cr-th small{display:block;color:var(--text-muted);font-size:.75rem}
.cr-links a.cr-link{display:flex;align-items:center;gap:10px;min-height:44px;padding:6px 12px;margin:6px 0;border:1px solid var(--border-color);border-radius:8px;text-decoration:none;color:var(--text-main);overflow-wrap:anywhere}
.cr-links a.cr-link:hover,.cr-links a.cr-link:focus-visible{border-color:var(--accent-cyan)}
.cr-hint{font-size:.8rem;color:var(--text-muted);margin:8px 0 0}
.cr-report{margin-top:10px}.cr-report summary{cursor:pointer;min-height:28px;display:inline-flex;align-items:center;color:var(--text-muted);font-size:.85rem}
.cr-report form{margin-top:8px}.cr-report label{display:block;margin:6px 0;font-size:.85rem}
.cr-list{list-style:none;margin:0;padding:0}.cr-list li{padding:10px 0;border-bottom:1px solid rgba(134,150,171,.25)}.cr-list li:last-child{border-bottom:0}
.cr-it{display:grid;grid-template-columns:120px minmax(0,1fr);gap:14px;align-items:start}.cr-it img{width:120px;height:90px;object-fit:cover;border-radius:6px;border:1px solid var(--border-color)}
@media (max-width:519px){.cr-it{grid-template-columns:1fr}}
.cr-inline{display:inline}.cr-inline form{display:inline}
.cr-dir{display:flex;flex-direction:column;gap:8px;text-decoration:none;color:inherit;height:100%}
.cr-dir img{width:100%;aspect-ratio:16/9;object-fit:cover;border-radius:8px;border:1px solid var(--border-color)}
.cr-dir .ph{display:flex;align-items:center;justify-content:center;aspect-ratio:16/9;border-radius:8px;border:1px dashed var(--border-color);font-size:2rem}
.cr-kpis{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.cr-kpi{border:1px solid var(--border-color);border-radius:8px;padding:10px}.cr-kpi b{display:block;font-size:1.4rem}
.cr-fig{margin:0}.cr-plot{display:grid;grid-template-columns:auto minmax(0,1fr);gap:8px;align-items:stretch}.cr-y{display:flex;flex-direction:column;justify-content:space-between;font-size:.75rem;color:var(--text-muted);text-align:right}.cr-chart{width:100%;height:180px;display:block}.cr-bar{fill:var(--accent-cyan)}.cr-axis{stroke:var(--text-muted);stroke-width:1}.cr-x{display:flex;justify-content:space-between;gap:6px;margin:4px 0 0 28px;font-size:.75rem;color:var(--text-muted)}.cr-kpis.wide{grid-template-columns:repeat(4,minmax(0,1fr))}@media (max-width:700px){.cr-kpis.wide{grid-template-columns:repeat(2,minmax(0,1fr))}}
.cr-tbl{width:100%;border-collapse:collapse;font-size:.85rem}.cr-tbl th,.cr-tbl td{text-align:left;padding:4px 6px;border-bottom:1px solid rgba(134,150,171,.25)}
/* Großansicht: immer im Inhaltsrahmen (zwischen den Seitenrändern), unter dem Menü */
.cr-lb{position:fixed;inset:64px max(var(--gn-page-pad,20px),calc((100vw - var(--gn-page-w,1600px)) / 2 + var(--gn-page-pad,20px))) 16px;width:auto;height:auto;max-width:none;max-height:none;margin:0;padding:0;
  border:1px solid var(--border-color);border-radius:12px;background:var(--bg-color);color:var(--text-main);overflow:hidden}
.cr-lb::backdrop{background:rgba(0,0,0,.7)}
@media (max-width:519px){.cr-lb{inset:60px 8px 8px}}
.cr-lb-in{display:grid;grid-template-rows:auto minmax(0,1fr) auto;height:100%}
.cr-lb-bar{display:flex;gap:8px;align-items:center;justify-content:space-between;padding:8px 10px;border-bottom:1px solid var(--border-color)}
.cr-lb-bar b{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.cr-lb-img{display:flex;align-items:center;justify-content:center;min-height:0;padding:10px}.cr-lb-img img{max-width:100%;max-height:100%;object-fit:contain}
.cr-lb-cap{padding:8px 14px 12px;font-size:.9rem;max-height:30vh;overflow:auto}
.cr-lb button{min-width:44px;min-height:44px}
@media (prefers-reduced-transparency:reduce){.cr-lb::backdrop{background:#000}}
</style></head><body class="cr">
<main class="wrapper cr-wrap" id="main">
<?php if ($flash): ?><div class="cr-card cr-ok" role="status" style="margin-bottom:14px">✓ <?php echo e($flash); ?></div><?php endif; ?>
<?php if ($ferr): ?><div class="cr-card cr-bad" role="alert" style="margin-bottom:14px"><?= gn_ui('warnung') ?> <?php echo e($ferr); ?></div><?php endif; ?>
<?php
// =====================================================================================  Verzeichnis
if ($mode === 'dir'):
    $dir = cr_on() ? cr_directory() : [];
    $cards = [];
    $intro = '<h1>Creator</h1><p class="muted" style="margin:8px 0 0">Avatare, Welten, Kunst und Assets aus der Community – mit Portfolio, Auftragsstatus und Wartelisten. Käufe laufen direkt über die Shops der Creator – GhostNode nimmt keine Provision.</p>'
        . '<div class="cr-row" style="margin-top:12px">' . (cr_on('board') ? '<a class="btn btn-gold" href="creatorboard.php">Auftrags-Board</a>' : '') . ($isCreator ? '<a class="btn" href="creator.php?studio=1">Mein Creator-Studio</a>' : '') . '</div>';
    echo '<div class="cr-grid nx-masonry">' . $fill([[4, $intro]]);
    if (!cr_on()) echo '<section class="cr-card sz-xl"><p class="muted">Der Creator-Bereich ist gerade ausgeschaltet.</p></section>';
    elseif (!$dir) echo '<section class="cr-card sz-xl"><p class="muted">Noch keine öffentlichen Creator-Seiten.</p></section>';
    foreach ($dir as $d) $cards[] = [1, '<a class="cr-dir" href="' . e(cr_url($d['slug'])) . '">' . ($d['cover'] ? '<img src="creator.php?img=' . $d['cover'] . '&amp;s=t" alt="" loading="lazy">' : '<span class="ph" aria-hidden="true">' . gn_ui('farbe') . '</span>')
        . '<b data-no-i18n>' . e($d['name']) . '</b>' . cv_badge_html((int)$d['user_id']) . ($d['headline'] !== '' ? '<span class="muted user-content">' . e($d['headline']) . '</span>' : '')
        . '<span>' . ($d['comm_status'] === 'open' ? $chip('Aufträge offen', 'ok') : $chip('Aufträge geschlossen', 'off')) . ((int)$d['wait_open'] && cr_on('wait') ? $chip('Warteliste') : '') . '</span></a>'];
    if ($cards) echo $fill($cards);
    if ($me && cr_on('wait') && ($mw = cr_my_waits((int)$me['id']))) {
        $h = '<h2>Meine Wartelisten</h2><ul class="cr-list">';
        foreach ($mw as $w) $h .= '<li><a href="' . e(cr_url((string)$w['slug'])) . '#wait" data-no-i18n>' . e($w['name']) . '</a> – <span>Platz ' . (int)$w['pos'] . '</span></li>';
        echo $fill([[4, $h . '</ul>']]);
    }
    echo '</div>';

// =====================================================================================  Öffentliche Seite
elseif ($mode === 'page'):
    if (!$pr) { echo '<div class="cr-grid nx-masonry"><section class="cr-card sz-xl"><h1>Creator nicht gefunden</h1><p class="muted">Diese Adresse gibt es nicht oder die Creator-Seite ist nicht öffentlich.</p><p><a class="btn" href="creator.php">Alle Creator</a></p></section></div>'; }
    else {
        $p = $pr['page'];
        $cats = cr_cats($p);
        $cat = (string)($_GET['cat'] ?? '');
        if (!isset($cats[$cat])) $cat = '';
        $items = cr_on('portfolio') ? cr_items($pr['uid']) : [];
        $shown = $cat === '' ? $items : array_values(array_filter($items, fn($i) => $i['category'] === $cat));
        $links = cr_on('links') ? cr_links($pr['uid']) : [];
        $pos = $me && cr_on('wait') ? cr_wait_position($pr['uid'], (int)$me['id']) : 0;
        $open = $p['comm_status'] === 'open';
        echo '<div class="cr-grid nx-masonry">';
        if (!$pr['live']) echo '<section class="cr-card sz-xl cr-bad" role="status">' . ($p['hidden'] ? 'Diese Seite wurde von der Moderation ausgeblendet und ist nicht öffentlich.' : 'Vorschau – diese Seite ist noch nicht öffentlich.') . ($pr['own'] ? ' <a href="creator.php?studio=1">Im Creator-Studio bearbeiten</a>' : '') . '</section>';
        $head = '<div class="cr-head"><div class="cr-av" aria-hidden="true" data-no-i18n>' . e(mb_strtoupper(mb_substr($pr['name'], 0, 1))) . '</div><div style="min-width:0;flex:1">'
            . '<h1 data-no-i18n>' . e($pr['name']) . '</h1>' . $chip('Creator', 'badge') . ($pr['live'] ? cv_badge_html($pr['uid']) : '')
            . ($p['headline'] !== '' ? '<p class="user-content" style="margin:8px 0 0">' . e($p['headline']) . '</p>' : '')
            . '<div>' . ($open ? $chip('Aufträge offen', 'ok') : $chip('Aufträge geschlossen', 'off')) . ($p['comm_price'] !== '' ? $chip('💶 <span class="user-content">' . e($p['comm_price']) . '</span>') : '')
            . ($p['slots_total'] > 0 ? $chip($p['slots_free'] . ' von ' . $p['slots_total'] . ' Plätzen frei', $p['slots_free'] > 0 ? 'ok' : 'off') : '') . '</div></div>'
            . '<div class="cr-row">' . ($pr['own'] ? '<a class="btn" href="creator.php?studio=1">Bearbeiten</a>' : '') . (me_get($pr['uid'])['public'] ? '<a class="btn" href="u.php?n=' . e(rawurlencode($pr['slug'])) . '">Profil</a>' : '') . '<a class="btn" href="creator.php">Alle Creator</a></div></div>';
        $cards = [[4, $head]];
        if ($p['about'] !== '') $cards[] = [2, '<h2>Über mich</h2><p class="cr-text user-content">' . e($p['about']) . '</p>'];
        // Aufträge + Warteliste
        $c = '<h2 id="wait">Aufträge</h2><p style="margin:0 0 6px">' . ($open ? 'Ich nehme gerade Aufträge an.' : 'Gerade keine neuen Aufträge.') . '</p>'
            . ($p['comm_price'] !== '' ? '<p class="muted" style="margin:0 0 6px">Preisrahmen: <span class="user-content">' . e($p['comm_price']) . '</span></p>' : '')
            . ($p['slots_total'] > 0 ? '<p class="muted" style="margin:0 0 6px">Plätze: ' . $p['slots_free'] . ' von ' . $p['slots_total'] . ' frei</p>' : '')
            . ($p['comm_note'] !== '' ? '<p class="cr-text user-content">' . e($p['comm_note']) . '</p>' : '');
        if (cr_on('wait') && ($p['wait_open'] || $pos)) {
            $c .= '<h2 style="margin-top:14px">Warteliste</h2>';
            if (!$me) $c .= '<p class="muted">Zum Eintragen bitte <a href="admin.php?next=' . e(urlencode(cr_url($pr['slug']))) . '">anmelden</a>.</p>';
            elseif ($pr['own']) $c .= '<p class="muted">Deine Warteliste verwaltest du im <a href="creator.php?studio=1&amp;tab=wait">Creator-Studio</a>.</p>';
            elseif ($pos) $c .= '<p><b>Du bist auf Platz ' . $pos . '.</b></p>' . $form('wait_leave', ['slug' => $pr['slug']]) . '<button class="btn btn-sm">Warteliste verlassen</button></form>';
            elseif (!$pr['live']) $c .= '<p class="muted">Erst nach dem Veröffentlichen.</p>';
            else $c .= $form('wait_join', ['slug' => $pr['slug']]) . '<label class="cr-f"><span>Was wünschst du dir? (optional, sieht nur der Creator)</span><textarea name="note" rows="2" maxlength="300"></textarea></label><button class="btn btn-gold">Auf die Warteliste</button></form>';
        }
        $cards[] = [2, $c];
        if ($links) {
            $h = '<h2>Shops &amp; Unterstützen</h2><div class="cr-links">';
            foreach ($links as $l) { [$ic, $kl] = CR_LINK_KINDS[$l['kind']] ?? CR_LINK_KINDS['other'];
                $h .= '<a class="cr-link" href="creator.php?go=' . $l['id'] . '" target="_blank" rel="noopener noreferrer nofollow ugc"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span><span><b>' . e($l['label'] !== '' ? $l['label'] : $kl) . '</b><br><small class="muted">' . e((string)parse_url((string)$l['url'], PHP_URL_HOST)) . ' ↗</small></span></a>'; }
            $cards[] = [2, $h . '</div><p class="cr-hint">Käufe laufen direkt über die Shops der Creator – GhostNode nimmt keine Provision.</p>'];
        }
        // Portfolio
        if (cr_on('portfolio')) {
            $used = array_unique(array_column($items, 'category'));
            $h = '<h2 id="portfolio">Portfolio</h2>';
            if (count($used) > 1) {
                $h .= '<nav class="cr-filter" aria-label="Portfolio filtern"><a href="' . e(cr_url($pr['slug'])) . '#portfolio"' . ($cat === '' ? ' aria-current="true"' : '') . '>Alle (' . count($items) . ')</a>';
                foreach ($cats as $k => $l) if (in_array($k, $used, true)) $h .= '<a href="' . e(cr_url($pr['slug']) . '&cat=' . rawurlencode($k)) . '#portfolio"' . ($cat === $k ? ' aria-current="true"' : '') . '>' . e($l) . ' (' . count(array_filter($items, fn($i) => $i['category'] === $k)) . ')</a>';
                $h .= '</nav>';
            }
            if (!$shown) $h .= '<p class="muted">Noch keine Bilder.</p>';
            else {
                $h .= '<div class="cr-gal">';
                foreach ($shown as $i => $it) $h .= '<a class="cr-th" href="creator.php?img=' . $it['id'] . '&amp;s=f" data-i="' . $i . '" data-id="' . $it['id'] . '" data-title="' . e($it['title']) . '" data-descr="' . e($it['descr']) . '" data-cat="' . e($cats[$it['category']] ?? '') . '">'
                    . '<img src="creator.php?img=' . $it['id'] . '&amp;s=t" alt="' . e($it['title'] !== '' ? $it['title'] : 'Portfolio-Bild') . '" loading="lazy" width="320" height="240">'
                    . '<span class="user-content">' . e($it['title'] !== '' ? $it['title'] : ' ') . '<small>' . e($cats[$it['category']] ?? '') . '</small></span></a>';
                $h .= '</div>';
            }
            $cards[] = [4, $h];
        }
        // 9.9 Bewertungen & Erfahrungsberichte
        if ($pr['live']) {
            [$avg, $cnt] = rvw_summary('creator', (string)$pr['uid']);
            $h = '<h2 id="reviews">Bewertungen' . ($cnt ? ' (' . $cnt . ')' : '') . '</h2>'
                . ($cnt ? '<p style="margin:0 0 10px">' . rvw_stars_html($avg) . ' <b>' . e(number_format($avg, 1, ',', '')) . '</b> <span class="muted">von 5 · ' . $cnt . ' Bericht' . ($cnt === 1 ? '' : 'e') . '</span></p>' : '<p class="muted">Noch keine Bewertungen.</p>');
            $revs = rvw_list('creator', (string)$pr['uid'], 30);
            if ($revs) {
                $h .= '<ul class="cr-list cr-revs">';
                foreach ($revs as $rv) $h .= '<li>' . rvw_stars_html((float)$rv['stars']) . ' <b data-no-i18n>' . e($rv['name']) . '</b> <small class="muted">' . e(date('d.m.Y', $rv['created'])) . '</small>'
                    . ($rv['body'] !== '' ? '<p class="cr-text user-content" style="margin:4px 0 0">' . e($rv['body']) . '</p>' : '')
                    . ($me && (int)$me['id'] !== $rv['user_id'] ? $reportForm('review', $rv['id'], $pr['slug']) : '') . '</li>';
                $h .= '</ul>';
            }
            if (!$me) $h .= '<p class="muted">Zum Bewerten bitte <a href="admin.php?next=' . e(urlencode(cr_url($pr['slug']) . '#reviews')) . '">anmelden</a>.</p>';
            elseif ($pr['own']) $h .= '<p class="muted">Die eigene Seite kannst du nicht bewerten.</p>';
            elseif (cr_banned((int)$me['id'])) $h .= '<p class="muted">Dein Konto ist für den Creator-Bereich gesperrt.</p>';
            else {
                $mine = rvw_mine((int)$me['id'], 'creator', (string)$pr['uid']);
                if ($mine && $mine['status'] === 'removed') $h .= '<p class="cr-bad">Dein Bericht wurde von der Moderation entfernt.</p>';
                else {
                    $h .= $form('review_save', ['slug' => $pr['slug'], 'tab' => 'page']) . '<fieldset class="cr-stars-in"><legend>' . ($mine ? 'Deine Bewertung ändern' : 'Deine Bewertung') . '</legend>';
                    for ($i = 5; $i >= 1; $i--) $h .= '<input type="radio" name="stars" id="rs' . $i . '" value="' . $i . '" required' . ($mine && $mine['stars'] === $i ? ' checked' : '') . '><label for="rs' . $i . '" title="' . $i . ' Sterne"><span class="sr-only">' . $i . ' von 5 Sternen</span><span aria-hidden="true">★</span></label>';
                    $h .= '</fieldset><label class="cr-f"><span>Erfahrungsbericht (optional, mindestens ' . RVW_TEXT_MIN . ' Zeichen)</span><textarea name="body" rows="3" maxlength="' . RVW_TEXT_MAX . '">' . e($mine['body'] ?? '') . '</textarea></label>'
                        . '<button class="btn btn-gold">' . ($mine ? 'Speichern' : 'Bewertung abgeben') . '</button></form>';
                    if ($mine) $h .= $form('review_del', ['slug' => $pr['slug'], 'tab' => 'page'], ' class="cr-inline"') . '<button class="btn btn-sm">Meine Bewertung zurücknehmen</button></form>';
                }
            }
            $cards[] = [4, $h];
        }
        if ($me && !$pr['own']) $cards[] = [4, '<p class="muted" style="margin:0">Etwas stimmt nicht? Alle Inhalte hier müssen jugendfrei sein.</p>' . $reportForm('page', $pr['uid'], $pr['slug'])];
        echo $fill($cards) . '</div>';
        if ($shown): ?>
<dialog class="cr-lb" id="crLb" aria-labelledby="crLbT">
  <div class="cr-lb-in">
    <div class="cr-lb-bar"><button type="button" class="btn btn-sm" data-lb="prev" aria-label="Vorheriges Bild">‹</button><b id="crLbT" class="user-content"></b>
      <span><button type="button" class="btn btn-sm" data-lb="next" aria-label="Nächstes Bild">›</button> <button type="button" class="btn btn-sm" data-lb="close" aria-label="Schließen">✕</button></span></div>
    <div class="cr-lb-img"><img id="crLbI" alt=""></div>
    <div class="cr-lb-cap"><small class="muted" id="crLbC"></small><p class="cr-text user-content" id="crLbD"></p>
      <?php if ($me && !$pr['own']) { echo '<div id="crLbR">' . $reportForm('item', 0, $pr['slug']) . '</div>'; } ?></div>
  </div>
</dialog>
<script src="assets/js/creator.js" defer></script>
<?php endif;
    }

// =====================================================================================  Creator-Studio
else:
    $uid = (int)$me['id'];
    $TABS = ['page' => 'Seite & Aufträge'] + (cr_on('portfolio') ? ['portfolio' => 'Portfolio'] : []) + (cr_on('links') ? ['links' => 'Shop-Links'] : []) + (cr_on('wait') ? ['wait' => 'Warteliste'] : []) + (cr_on('stats') ? ['stats' => 'Statistik'] : []);
    $tab = (string)($_GET['tab'] ?? 'page');
    if (!isset($TABS[$tab])) $tab = 'page';
    echo '<h1 style="margin:0">Creator-Studio</h1>';
    if (!$isCreator) {
        echo '<div class="cr-grid nx-masonry" style="margin-top:16px">' . $fill([[4, '<h2>Noch keine Creator-Rechte</h2><p>' . (cr_on() ? (cr_banned($uid) ? 'Dein Konto ist für den Creator-Bereich gesperrt. Bei Fragen wende dich an die Moderation.'
            : 'Eine Creator-Seite bekommen Konten mit dem Recht „Creator-Seite“ (Rolle)' . (cr_cfg('who') === 'perm_tag' ? ' oder mit dem Nexus-Tag „🎨 Creator“ am verbundenen VRChat-Konto' : '') . '. Frag gern im Team nach.')
            : 'Der Creator-Bereich ist gerade ausgeschaltet.') . '</p><p><a class="btn" href="creator.php">Alle Creator</a>' . (cr_on('board') ? ' <a class="btn" href="creatorboard.php">Auftrags-Board</a>' : '') . '</p>']]) . '</div>';
    } else {
        $p = cr_page($uid);
        $slug = cr_slug($uid);
        $live = cr_live($p);
        echo '<p class="muted">' . ($live ? 'Öffentlich unter <a href="' . e(cr_url($slug)) . '">' . e(cr_share_url($slug)) . '</a>' : ($p['hidden'] ? 'Von der Moderation ausgeblendet.' : 'Noch nicht öffentlich – „Seite veröffentlichen“ anhaken und eine Adresse wählen.'))
            . ($slug !== '' ? ' · <a href="' . e(cr_url($slug)) . '">Vorschau</a>' : '') . '</p>';
        echo '<nav class="cr-tabs" aria-label="Bereiche">';
        foreach ($TABS as $k => $l) echo '<a href="creator.php?studio=1&amp;tab=' . $k . '"' . ($k === $tab ? ' aria-current="page"' : '') . '>' . e($l) . '</a>';
        echo '</nav><div class="cr-grid nx-masonry">';
        $cards = [];
        if ($tab === 'page') {
            $h = $form('page_save', ['tab' => 'page']) . '<h2>Deine Creator-Seite</h2>'
                . '<label class="cr-check"><input type="checkbox" name="enabled" value="1"' . ($p['enabled'] ? ' checked' : '') . '><span><b>Seite veröffentlichen</b><br><small class="muted">sichtbar für alle unter /c/&lt;adresse&gt; – nur jugendfreie Inhalte</small></span></label>'
                . '<label class="cr-f"><span>Adresse (wie beim Profil /u/&lt;adresse&gt;; 3–24 Zeichen a–z, 0–9, - und _)</span><input type="text" name="address" maxlength="24" pattern="[a-z0-9][a-z0-9_\-]{2,23}" value="' . e($slug) . '" autocomplete="off" spellcheck="false"></label>'
                . '<label class="cr-f"><span>Kurzbeschreibung</span><input type="text" name="headline" maxlength="120" value="' . e($p['headline']) . '" placeholder="z. B. Avatare & Kleidung für Quest und PC"></label>'
                . '<label class="cr-f"><span>Über mich</span><textarea name="about" rows="6" maxlength="3000">' . e($p['about']) . '</textarea></label>'
                . '<label class="cr-f"><span>Eigene Portfolio-Kategorien (kommagetrennt, höchstens 8)</span><input type="text" name="cats" maxlength="240" value="' . e(implode(', ', $p['custom'])) . '" placeholder="z. B. Kleidung, Shader"></label>';
            $c = '<h2>Aufträge</h2><fieldset style="border:0;padding:0;margin:0"><legend class="muted">Status</legend>'
                . '<label class="cr-check"><input type="radio" name="comm_status" value="open"' . ($p['comm_status'] === 'open' ? ' checked' : '') . '><span>Offen – ich nehme Aufträge an</span></label>'
                . '<label class="cr-check"><input type="radio" name="comm_status" value="closed"' . ($p['comm_status'] !== 'open' ? ' checked' : '') . '><span>Geschlossen</span></label></fieldset>'
                . '<label class="cr-f"><span>Preisrahmen (Text, z. B. „ab 40 €“ oder „30–120 USD“)</span><input type="text" name="comm_price" maxlength="80" value="' . e($p['comm_price']) . '"></label>'
                . '<div class="cr-two"><label class="cr-f"><span>Freie Plätze</span><input type="number" name="slots_free" min="0" max="99" value="' . $p['slots_free'] . '"></label>'
                . '<label class="cr-f"><span>Plätze gesamt (0 = nicht anzeigen)</span><input type="number" name="slots_total" min="0" max="99" value="' . $p['slots_total'] . '"></label></div>'
                . '<label class="cr-f"><span>Hinweis zu Aufträgen</span><textarea name="comm_note" rows="3" maxlength="300">' . e($p['comm_note']) . '</textarea></label>'
                . (cr_on('wait') ? '<label class="cr-check"><input type="checkbox" name="wait_open" value="1"' . ($p['wait_open'] ? ' checked' : '') . '><span><b>Warteliste offen</b><br><small class="muted">Angemeldete können sich eintragen und sehen ihren Platz</small></span></label>' : '<input type="hidden" name="wait_open" value="' . $p['wait_open'] . '">')
                . '<p class="cr-hint">Bezahlt wird nie über GhostNode – nur direkt bei dir. GhostNode nimmt keine Provision.</p><button class="btn btn-gold">Speichern</button></form>';
            // Ein Formular über zwei Karten geht nicht – beide Teile in einer XL-Karte, innen zweispaltig
            $cards[] = [4, '<div class="cr-two" style="gap:24px"><div>' . $h . '</div><div>' . $c . '</div></div>'];
            // 9.9 Verifizierung
            $v = cv_row($uid);
            $vh = '<h2>Verifizierung</h2><p class="muted">Ein Abzeichen auf deiner Seite zeigt, dass die Moderation geprüft hat, dass du zu deinen Shops und Arbeiten gehörst. Es lässt sich jederzeit entziehen.</p>';
            if ($v && $v['status'] === 'verified') $vh .= '<p>' . $chip('Verifizierter Creator', 'ok') . ' <small class="muted">seit ' . e(date('d.m.Y', $v['decided_at'])) . '</small></p>';
            elseif ($v && $v['status'] === 'requested') $vh .= '<p>Dein Antrag vom ' . e(date('d.m.Y', $v['requested'])) . ' wartet auf die Prüfung.</p>' . $form('verify_cancel', ['tab' => 'page']) . '<button class="btn btn-sm">Antrag zurückziehen</button></form>';
            elseif ($v && $v['status'] === 'revoked') $vh .= '<p class="cr-bad">' . gn_ui('stopp') . ' Die Verifizierung wurde entzogen' . ($v['reason'] !== '' ? ': <span class="user-content">' . e($v['reason']) . '</span>' : '') . '. Bei Fragen wende dich an die Moderation.</p>';
            else {
                if ($v && $v['status'] === 'rejected') $vh .= '<p class="cr-bad">Letzter Antrag abgelehnt' . ($v['reason'] !== '' ? ': <span class="user-content">' . e($v['reason']) . '</span>' : '') . '.</p>';
                if (!$p['created']) $vh .= '<p class="muted">Speichere zuerst deine Creator-Seite.</p>';
                else $vh .= $form('verify_request', ['tab' => 'page']) . '<label class="cr-f"><span>Woran erkennt dich die Moderation? (mindestens ' . CV_NOTE_MIN . ' Zeichen, z. B. Links zu deinen Shops oder Profilen)</span><textarea name="note" rows="3" maxlength="' . CV_NOTE_MAX . '" required></textarea></label><button class="btn btn-gold">Verifizierung beantragen</button></form>';
            }
            $cards[] = [4, $vh];
        } elseif ($tab === 'portfolio') {
            $items = cr_items($uid, '', true);
            $cats = cr_cats($p);
            $opts = function (string $sel) use ($cats) { $o = ''; foreach ($cats as $k => $l) $o .= '<option value="' . e($k) . '"' . ($k === $sel ? ' selected' : '') . '>' . e($l) . '</option>'; return $o; };
            $cards[] = [2, $form('item_add', ['tab' => 'portfolio'], ' enctype="multipart/form-data"') . '<h2>＋ Bilder hochladen</h2>'
                . '<label class="cr-f"><span>Bilder (PNG, JPG, WebP, GIF – max. ' . cr_int('max_mb') . ' MB je Bild; werden neu kodiert, Metadaten entfernt)</span><input type="file" name="files[]" accept="image/png,image/jpeg,image/webp,image/gif" multiple required></label>'
                . '<div class="cr-two"><label class="cr-f"><span>Kategorie</span><select name="category">' . $opts('other') . '</select></label><label class="cr-f"><span>Titel (optional)</span><input type="text" name="title" maxlength="100"></label></div>'
                . '<p class="cr-hint">' . count($items) . ' von ' . cr_int('max_items') . ' Bildern · nur jugendfreie Inhalte</p><button class="btn btn-gold">Hochladen</button></form>'];
            $cards[] = [2, '<h2>Tipps</h2><p class="muted">Das erste Bild ist das Titelbild im Verzeichnis. Reihenfolge mit ▲ ▼ ändern. Eigene Kategorien legst du unter „Seite &amp; Aufträge“ an. Besucher filtern nach Kategorie und öffnen Bilder groß.</p>'];
            $h = '<h2>Deine Bilder</h2>';
            if (!$items) $h .= '<p class="muted">Noch keine Bilder.</p>';
            else {
                $h .= '<ul class="cr-list">';
                $last = count($items) - 1;
                foreach ($items as $i => $it) {
                    $h .= '<li id="it' . $it['id'] . '"><div class="cr-it"><img src="creator.php?img=' . $it['id'] . '&amp;s=t" alt="" loading="lazy"><div>'
                        . ($it['hidden'] ? '<p class="cr-bad" style="margin:0 0 6px">' . gn_ui('warnung') . ' Von der Moderation ausgeblendet</p>' : '')
                        . $form('item_save', ['tab' => 'portfolio', 'id' => $it['id']]) . '<div class="cr-two"><label class="cr-f"><span>Titel</span><input type="text" name="title" maxlength="100" value="' . e($it['title']) . '"></label>'
                        . '<label class="cr-f"><span>Kategorie</span><select name="category">' . $opts($it['category']) . '</select></label></div>'
                        . '<label class="cr-f"><span>Beschreibung</span><textarea name="descr" rows="2" maxlength="500">' . e($it['descr']) . '</textarea></label><button class="btn btn-sm">Speichern</button></form>'
                        . '<div class="cr-row">'
                        . ($i > 0 ? $form('item_move', ['tab' => 'portfolio', 'id' => $it['id'], 'dir' => -1], ' class="cr-inline"') . '<button class="btn btn-sm" aria-label="Nach vorne">▲</button></form>' : '')
                        . ($i < $last ? $form('item_move', ['tab' => 'portfolio', 'id' => $it['id'], 'dir' => 1], ' class="cr-inline"') . '<button class="btn btn-sm" aria-label="Nach hinten">▼</button></form>' : '')
                        . $form('item_del', ['tab' => 'portfolio', 'id' => $it['id']], ' class="cr-inline" data-confirm="Dieses Bild wirklich löschen?"') . '<button class="btn btn-sm btn-red">Löschen</button></form>'
                        . '<span class="muted">' . (int)$it['w'] . '×' . (int)$it['h'] . '</span></div></div></div></li>';
                }
                $h .= '</ul>';
            }
            $cards[] = [4, $h];
        } elseif ($tab === 'links') {
            $links = cr_links($uid);
            $o = '<option value="">automatisch erkennen</option>';
            foreach (CR_LINK_KINDS as $k => [$ic, $l]) $o .= '<option value="' . $k . '">' . $ic . ' ' . e($l) . '</option>';
            $cards[] = [2, $form('link_add', ['tab' => 'links']) . '<h2>＋ Shop-Link</h2>'
                . '<label class="cr-f"><span>Adresse (nur https)</span><input type="url" name="url" maxlength="300" required placeholder="https://deinname.booth.pm" pattern="https://.+"></label>'
                . '<div class="cr-two"><label class="cr-f"><span>Art</span><select name="kind">' . $o . '</select></label><label class="cr-f"><span>Anzeigename (optional)</span><input type="text" name="label" maxlength="60"></label></div>'
                . '<p class="cr-hint">Booth, Gumroad, Ko-fi, Patreon, Jinxxy, eigene Webseite … Bezahlt wird nur dort – GhostNode nimmt keine Provision und wickelt keine Zahlungen ab.</p><button class="btn btn-gold">Hinzufügen</button></form>'];
            $h = '<h2>Deine Links (' . count($links) . ' von ' . cr_int('max_links') . ')</h2>';
            if (!$links) $h .= '<p class="muted">Noch keine Links.</p>';
            else {
                $h .= '<ul class="cr-list">';
                foreach ($links as $i => $l) {
                    [$ic, $kl] = CR_LINK_KINDS[$l['kind']] ?? CR_LINK_KINDS['other'];
                    $h .= '<li><b>' . gn_sym((string)$ic) . ' ' . e($l['label'] !== '' ? $l['label'] : $kl) . '</b><br><small class="muted" style="overflow-wrap:anywhere">' . e($l['url']) . '</small><div class="cr-row">'
                        . ($i > 0 ? $form('link_move', ['tab' => 'links', 'id' => $l['id'], 'dir' => -1], ' class="cr-inline"') . '<button class="btn btn-sm" aria-label="Nach oben">▲</button></form>' : '')
                        . ($i < count($links) - 1 ? $form('link_move', ['tab' => 'links', 'id' => $l['id'], 'dir' => 1], ' class="cr-inline"') . '<button class="btn btn-sm" aria-label="Nach unten">▼</button></form>' : '')
                        . $form('link_del', ['tab' => 'links', 'id' => $l['id']], ' class="cr-inline" data-confirm="Link entfernen?"') . '<button class="btn btn-sm btn-red">Entfernen</button></form></div></li>';
                }
                $h .= '</ul>';
            }
            $cards[] = [2, $h];
        } elseif ($tab === 'wait') {
            $list = cr_wait_list($uid);
            $done = cr_wait_list($uid, true);
            $h = '<h2>Warteliste (' . count($list) . ')</h2><p class="muted">' . ($p['wait_open'] ? 'Die Warteliste ist offen.' : 'Die Warteliste ist geschlossen – Eingetragene bleiben stehen.') . ' Notizen siehst nur du.</p>';
            if (!$list) $h .= '<p class="muted">Niemand wartet gerade.</p>';
            else {
                $h .= '<ol class="cr-list">';
                foreach ($list as $i => $w) $h .= '<li><b>' . ($i + 1) . '.</b> ' . ($w['slug'] && preg_match(ME_SLUG_RE, (string)$w['slug']) ? '<a href="u.php?n=' . e(rawurlencode((string)$w['slug'])) . '" data-no-i18n>' . e($w['name']) . '</a>' : '<span data-no-i18n>' . e($w['name']) . '</span>')
                    . ' <small class="muted">seit ' . e(date('d.m.Y', (int)$w['joined'])) . '</small>' . ($w['note'] !== '' ? '<p class="cr-text user-content" style="margin:4px 0">' . e($w['note']) . '</p>' : '')
                    . '<div class="cr-row">' . $form('wait_mark', ['tab' => 'wait', 'id' => $w['id'], 'status' => 'done'], ' class="cr-inline"') . '<button class="btn btn-sm">✓ Erledigt</button></form>'
                    . $form('wait_mark', ['tab' => 'wait', 'id' => $w['id'], 'status' => 'removed'], ' class="cr-inline" data-confirm="Von der Warteliste entfernen?"') . '<button class="btn btn-sm btn-red">Entfernen</button></form></div></li>';
                $h .= '</ol>';
            }
            $cards[] = [3, $h];
            $d = '<h2>✓ Erledigt</h2>';
            if (!$done) $d .= '<p class="muted">Noch nichts erledigt.</p>';
            else { $d .= '<ul class="cr-list">'; foreach ($done as $w) $d .= '<li><span data-no-i18n>' . e($w['name']) . '</span> <small class="muted">' . e(date('d.m.Y', (int)$w['updated'])) . '</small></li>'; $d .= '</ul>'; }
            $cards[] = [1, $d];
        } elseif ($tab === 'stats') {
            $s = cr_stats($uid, 30);
            $k = '<h2>Letzte 30 Tage</h2><div class="cr-kpis wide">';
            foreach (CR_METRICS as $m => $l) $k .= '<div class="cr-kpi"><b>' . $s[$m]['sum'] . '</b><span class="muted">' . e($l) . '</span></div>';
            $k .= '</div><p class="cr-hint">Ohne IP-Adressen: nur Tageszähler. Jede Person zählt höchstens einmal am Tag; Bots und deine eigenen Aufrufe zählen nicht.</p>';
            $tbl = '<details><summary class="muted" style="cursor:pointer;min-height:28px">Werte als Tabelle</summary><div style="overflow-x:auto"><table class="cr-tbl"><thead><tr><th scope="col">Tag</th>';
            foreach (CR_METRICS as $l) $tbl .= '<th scope="col">' . e($l) . '</th>';
            $tbl .= '</tr></thead><tbody>';
            foreach (array_reverse(array_keys($s['view']['days'])) as $day) { $tbl .= '<tr><td>' . e(date('d.m.', strtotime($day))) . '</td>'; foreach (array_keys(CR_METRICS) as $m) $tbl .= '<td>' . $s[$m]['days'][$day] . '</td>'; $tbl .= '</tr>'; }
            $tbl .= '</tbody></table></div></details>';
            $cards[] = [4, $k . '<h2 style="margin-top:16px">Seitenaufrufe je Tag</h2>' . cr_chart_svg($s['view']['days'], 'Seitenaufrufe je Tag') . $tbl];
            $items = []; foreach (cr_items($uid, '', true) as $it) $items[$it['id']] = $it;
            $t = '<h2>Meistgesehene Bilder</h2>';
            if (!$s['top']['item']) $t .= '<p class="muted">Noch keine Aufrufe.</p>';
            else { $t .= '<ol class="cr-list">'; foreach ($s['top']['item'] as $id => $n) $t .= '<li>' . e(isset($items[$id]) ? ($items[$id]['title'] !== '' ? $items[$id]['title'] : 'Bild #' . $id) : 'gelöscht') . ' – <b>' . $n . '</b></li>'; $t .= '</ol>'; }
            $cards[] = [2, $t];
            $ls = []; foreach (cr_links($uid) as $l) $ls[$l['id']] = $l;
            $t = '<h2>Link-Klicks</h2>';
            if (!$s['top']['click']) $t .= '<p class="muted">Noch keine Klicks.</p>';
            else { $t .= '<ol class="cr-list">'; foreach ($s['top']['click'] as $id => $n) $t .= '<li>' . e(isset($ls[$id]) ? ($ls[$id]['label'] !== '' ? $ls[$id]['label'] : (string)parse_url((string)$ls[$id]['url'], PHP_URL_HOST)) : 'gelöscht') . ' – <b>' . $n . '</b></li>'; $t .= '</ol>'; }
            $cards[] = [2, $t];
        }
        echo $fill($cards) . '</div>';
    }
endif; ?>
</main>
<script src="assets/js/creator.js" defer></script>
</body></html>
