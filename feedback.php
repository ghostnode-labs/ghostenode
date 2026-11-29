<?php
declare(strict_types=1);
/**
 * 9.4 Rückmelde-Center für Ideen und Fehler.
 * <title>Rückmelde-Center</title>
 *   feedback.php                Ideen der Community (Gäste lesbar): Filter nach Produkt/Status/Suche, Sortierung nach Stimmen oder neu
 *   feedback.php?id=N           Meldung ansehen: Status, Antworten des Teams, abstimmen (Ideen), eigene bearbeiten/löschen
 *   feedback.php?new=1          Idee oder Fehler melden (angemeldet; optional Screenshot)
 *   feedback.php?mine=1         eigene Meldungen (Ideen und Fehler) mit Stand
 *   feedback.php?shot=N         Screenshot (nur meldende Person und Team)
 * Logik, Regeln und Datenschutz: inc/modules/feedback.php. Warteschlange: Admin → 💡 Rückmeldungen (Recht feedback.manage).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/feedback.php';

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
$team = $uid > 0 && can('feedback.manage');
$flash = function (string $k = '', string $v = '') { if ($k !== '' && session_status() === PHP_SESSION_ACTIVE) $_SESSION['fb_flash'] = [$k, $v]; };
$back = function (string $q) { header('Location: feedback.php' . ($q !== '' ? '?' . $q : '')); exit; };

// ---- Screenshot ausliefern (nur Eigentümer:in und Team; nie als Seite ausführbar)
if (isset($_GET['shot'])) {
    $it = fb_row((int)$_GET['shot']);
    $ok = $it && $uid > 0 && ($team || (int)$it['user_id'] === $uid);
    $img = $ok ? fb_shot_read($it) : null;
    if (!$img) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('nicht gefunden'); }
    header('Content-Type: ' . $img[1]); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, max-age=300');
    header("Content-Security-Policy: default-src 'none'; sandbox"); header('Content-Length: ' . strlen($img[0]));
    echo $img[0]; exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();   // angemeldet + gleiche Herkunft
    $act = (string)($_POST['action'] ?? ''); $id = (int)($_POST['id'] ?? 0);
    try {
        switch ($act) {
            case 'save':
                $id = fb_create($uid, $_POST, $_FILES['shot'] ?? null);
                $it = fb_row($id);
                $flash('ok', ((int)($it['hold'] ?? 0) === 1 ? 'Danke! Deine Meldung wird kurz vom Team geprüft, bevor andere sie sehen.' : 'Danke – deine Meldung ist angekommen.') . ' Hier siehst du den Stand.');
                $back('id=' . $id);
            case 'update': fb_update($uid, $id, $_POST); $flash('ok', 'Gespeichert.'); $back('id=' . $id);
            case 'delete': fb_delete_own($uid, $id); $flash('ok', 'Meldung gelöscht.'); $back('mine=1');
            case 'vote':
                [$on, $n] = fb_vote($uid, $id);
                $flash('ok', $on ? 'Deine Stimme zählt – danke! (' . $n . ' insgesamt)' : 'Stimme zurückgenommen.');
                $ret = (string)($_POST['ret'] ?? '');
                $back($ret === 'list' ? http_build_query(array_filter(['product' => (string)($_POST['product'] ?? ''), 'status' => (string)($_POST['status'] ?? ''), 'q' => (string)($_POST['q'] ?? ''), 'sort' => (string)($_POST['sort'] ?? '')])) . '#i' . $id : 'id=' . $id);
        }
        throw new FbError('Unbekannte Aktion.');
    } catch (FbError $e) {
        $flash('err', $e->getMessage());
        $_SESSION['fb_form'] = $act === 'save' || $act === 'update' ? array_intersect_key($_POST, array_flip(['kind', 'product', 'title', 'body', 'app_version'])) : [];
        $back($act === 'save' ? 'new=1' : ($act === 'update' ? 'id=' . $id . '&edit=1' : ($id > 0 ? 'id=' . $id : '')));
    }
}

$msg = $_SESSION['fb_flash'] ?? null; unset($_SESSION['fb_flash']);
$old = $_SESSION['fb_form'] ?? []; unset($_SESSION['fb_form']);
$view = isset($_GET['id']) ? 'one' : (isset($_GET['new']) ? 'form' : (isset($_GET['mine']) ? 'mine' : 'list'));
if (in_array($view, ['form', 'mine'], true) && !$uid) { header('Location: admin.php?next=' . urlencode('feedback.php?' . ($view === 'mine' ? 'mine=1' : 'new=1'))); exit; }
$f = ['product' => (string)($_GET['product'] ?? ''), 'status' => (string)($_GET['status'] ?? ''), 'q' => trim((string)($_GET['q'] ?? '')), 'sort' => (string)($_GET['sort'] ?? ''), 'kind' => (string)($_GET['kind'] ?? '')];
$it = null; $edit = false;
if ($view === 'one') {
    $it = fb_view((int)$_GET['id'], $uid, $team);
    if (!$it) http_response_code(404);
    $edit = $it && !empty($_GET['edit']) && $it['own'] && $it['status'] === 'new' && !$it['merged_into'];
}
$items = $view === 'list' ? fb_list(array_merge($f, ['kind' => 'idea']), $uid, false) : ($view === 'mine' ? fb_list(['mine' => 1], $uid, $team) : []);
$stLabel = fn(string $s) => '<span class="fb-st fb-st-' . e($s) . '">' . e(FB_STATUS[$s] ?? $s) . '</span>';
$kindLabel = fn(string $k) => e(FB_KINDS[$k] ?? $k);
$voteForm = function (array $x, string $ret) use ($uid, $f): string {
    if ($x['kind'] !== 'idea') return '';
    $lbl = '<b>' . (int)$x['votes'] . '</b> ' . ((int)$x['votes'] === 1 ? 'Stimme' : 'Stimmen');
    if (!$uid) return '<span class="fb-votes" title="Zum Abstimmen anmelden">▲ ' . $lbl . '</span>';
    if ($x['own'] || $x['merged_into'] || in_array($x['status'], ['done', 'rejected'], true)) return '<span class="fb-votes">▲ ' . $lbl . '</span>';
    return '<form method="POST" action="feedback.php" class="fb-vote"><input type="hidden" name="action" value="vote"><input type="hidden" name="id" value="' . (int)$x['id'] . '"><input type="hidden" name="ret" value="' . e($ret) . '">'
        . '<input type="hidden" name="product" value="' . e($f['product']) . '"><input type="hidden" name="status" value="' . e($f['status']) . '"><input type="hidden" name="q" value="' . e($f['q']) . '"><input type="hidden" name="sort" value="' . e($f['sort']) . '">'
        . '<button class="btn btn-sm' . (!empty($x['voted']) ? ' on' : '') . '" aria-pressed="' . (!empty($x['voted']) ? 'true' : 'false') . '" title="' . (!empty($x['voted']) ? 'Stimme zurücknehmen' : 'Diese Idee unterstützen') . '">▲ ' . $lbl . '</button></form>';
};
header('Referrer-Policy: strict-origin-when-cross-origin');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $it ? e($it['title']) . ' · ' : ''; ?>Rückmelde-Center · GhostNode</title>
<meta name="description" content="Ideen und Fehler für VRC Nexus, D2 Nexus, den Discord-Bot und die Webseite melden, Ideen unterstützen und den Stand verfolgen.">
<?php echo emoji_favicon('💡'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.fb{padding:0;display:block}
.fb-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.fb-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.fb-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.fb-grid{grid-template-columns:minmax(0,1fr)}}
.fb-grid>.sz-s{grid-column:span 1}.fb-grid>.sz-m{grid-column:span 2}.fb-grid>.sz-l{grid-column:span 3}.fb-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.fb-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.fb-grid>*{grid-column:1 / -1 !important}}
.fb-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.fb-card h1{margin:0 0 6px;font-size:1.5rem;overflow-wrap:anywhere}.fb-card h2{margin:0 0 8px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px;overflow-wrap:anywhere}
.fb-card h2 a{color:inherit;text-decoration:none}.fb-card h2 a:hover,.fb-card h2 a:focus-visible{text-decoration:underline}
.fb-muted{color:var(--text-muted);font-size:.85rem}
.fb-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}.fb-row .sp{flex:1}
.fb-tag{font-size:.78rem;padding:2px 8px;border:1px solid currentColor;border-radius:6px;white-space:nowrap;color:var(--accent-cyan)}
.fb-st{font-size:.78rem;padding:2px 8px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}
.fb-st-new{color:var(--text-muted)}.fb-st-checked{color:var(--accent-cyan)}.fb-st-planned{color:var(--accent-gold)}.fb-st-done{color:var(--accent-green)}.fb-st-rejected{color:var(--accent-red)}
.fb-text{white-space:pre-wrap;line-height:1.55;margin:0;overflow-wrap:anywhere}
.fb-votes{display:inline-flex;align-items:center;min-height:28px;color:var(--text-muted);font-size:.85rem}
.fb-vote{margin:0}.fb-vote .btn.on{border-color:var(--accent-gold);color:var(--accent-gold)}
.fb-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 16px}.fb-form .wide{grid-column:1 / -1}
@media (max-width:640px){.fb-form{grid-template-columns:minmax(0,1fr)}}
.fb-form label,.fb-filter label{display:flex;flex-direction:column;gap:5px;font-size:.85rem;color:var(--text-muted);min-width:0}
.fb-form input[type=text],.fb-form textarea,.fb-form select,.fb-filter input,.fb-filter select{width:100%;box-sizing:border-box;min-height:36px}
.fb-filter{display:grid;grid-template-columns:repeat(3,minmax(0,1fr)) minmax(0,1fr) auto;gap:10px;align-items:end}
@media (max-width:979px){.fb-filter{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.fb-filter{grid-template-columns:minmax(0,1fr)}}
.fb-msg{padding:12px 16px;border:1px solid var(--accent-green)}.fb-msg.err{border-color:var(--accent-red)}
.fb-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:6px 12px;margin:0;font-size:.9rem}.fb-dl dt{color:var(--text-muted)}.fb-dl dd{margin:0;overflow-wrap:anywhere}
.fb-reply{border-left:3px solid var(--accent-cyan);padding:6px 0 6px 12px;margin:10px 0}
.fb-shot{max-width:100%;height:auto;border:1px solid var(--border-color);border-radius:6px;display:block;margin-top:12px}
.fb-note{border:1px dashed var(--accent-gold);padding:10px 12px;margin:10px 0;font-size:.9rem}
</style></head><body class="fb">
<main class="wrapper fb-wrap" id="main">
<div class="fb-grid nx-masonry">
<?php if ($msg): ?><div class="fb-card sz-xl fb-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $msg[0] === 'err' ? '⚠ ' : '✓ '; ?><?php echo e($msg[1]); ?></div><?php endif; ?>

<?php if ($view === 'list' || $view === 'mine'): ?>
<section class="fb-card sz-xl">
    <div class="fb-row"><div><h1>💡 Rückmelde-Center</h1>
    <p class="fb-muted" style="margin:0">Sag uns, was besser werden soll: <b>Ideen</b> für neue Funktionen und <b>Fehler</b>, die dir aufgefallen sind – für VRC Nexus, D2 Nexus, den Discord-Bot und die Webseite. Ideen kannst du unterstützen; du siehst, wie es mit deiner Meldung weitergeht.</p></div>
    <span class="sp"></span>
    <?php if ($view === 'mine'): ?><a class="btn" href="feedback.php">← Ideen der Community</a><?php elseif ($uid): ?><a class="btn" href="feedback.php?mine=1">Meine Meldungen</a><?php endif; ?>
    <a class="btn btn-gold" href="<?php echo $uid ? 'feedback.php?new=1' : 'admin.php?next=' . e(urlencode('feedback.php?new=1')); ?>">＋ Melden</a></div>
</section>
<?php if ($view === 'list'): ?>
<form class="fb-card sz-xl fb-filter" method="GET" action="feedback.php" role="search" aria-label="Ideen filtern">
    <label>Produkt<select name="product"><option value="">alle</option><?php foreach (FB_PRODUCTS as $k => $l) echo '<option value="' . $k . '"' . ($f['product'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
    <label>Stand<select name="status"><option value="">alle</option><?php foreach (FB_STATUS as $k => $l) echo '<option value="' . $k . '"' . ($f['status'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
    <label>Suche<input type="search" name="q" maxlength="60" value="<?php echo e($f['q']); ?>" placeholder="z. B. Widget, Uhr …"></label>
    <label>Sortierung<select name="sort"><option value="">meiste Stimmen</option><option value="new"<?php echo $f['sort'] === 'new' ? ' selected' : ''; ?>>neueste zuerst</option></select></label>
    <button class="btn">Filtern</button>
</form>
<?php endif; ?>
<?php if (!$items): ?><section class="fb-card sz-xl"><p class="fb-muted" style="margin:0"><?php echo $view === 'mine' ? 'Du hast noch nichts gemeldet.' : 'Hier ist noch nichts – vielleicht hast du die erste Idee?'; ?></p></section><?php endif; ?>
<?php foreach ($items as $x): ?>
<article class="fb-card sz-m" id="i<?php echo (int)$x['id']; ?>">
    <div class="fb-row" style="margin-bottom:8px"><span class="fb-tag"><?php echo $kindLabel($x['kind']); ?></span><span class="fb-muted"><?php echo e(FB_PRODUCTS[$x['product']] ?? ''); ?></span><span class="sp"></span><?php echo $stLabel($x['status']); ?></div>
    <h2><a href="feedback.php?id=<?php echo (int)$x['id']; ?>" data-no-i18n><?php echo e($x['title']); ?></a></h2>
    <p class="fb-text fb-muted" style="margin-bottom:10px" data-no-i18n><?php echo e(mb_strimwidth($x['body'], 0, 200, ' …')); ?></p>
    <div class="fb-row"><?php echo $voteForm($x, 'list'); ?><?php if ($x['hold']): ?><span class="fb-tag" style="color:var(--accent-gold)"><?php echo e(FB_HOLD[$x['hold']]); ?></span><?php endif; ?><?php if ($x['merged_into']): ?><span class="fb-muted">zusammengeführt mit #<?php echo (int)$x['merged_into']; ?></span><?php endif; ?><span class="sp"></span><span class="fb-muted"><?php echo e(date('d.m.Y', $x['created'])); ?></span></div>
</article>
<?php endforeach; ?>

<?php elseif ($view === 'form'): $v = $old + ['kind' => (string)($_GET['kind'] ?? 'idea'), 'product' => '', 'title' => '', 'body' => '', 'app_version' => '']; ?>
<form class="fb-card sz-xl" method="POST" action="feedback.php" enctype="multipart/form-data">
    <input type="hidden" name="action" value="save"><input type="hidden" name="MAX_FILE_SIZE" value="3145728">
    <div class="fb-row" style="margin-bottom:12px"><h1 style="margin:0">＋ Neue Meldung</h1><span class="sp"></span><a class="btn" href="feedback.php">Abbrechen</a></div>
    <div class="fb-form">
        <label>Art<select name="kind" required><?php foreach (FB_KINDS as $k => $l) echo '<option value="' . $k . '"' . ($v['kind'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
        <label>Produkt / Bereich<select name="product" required><option value="">bitte wählen …</option><?php foreach (FB_PRODUCTS as $k => $l) echo '<option value="' . $k . '"' . ($v['product'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
        <label class="wide">Titel (5–100 Zeichen)<input type="text" name="title" minlength="5" maxlength="100" required value="<?php echo e($v['title']); ?>" placeholder="z. B. Widget für den Wetterbericht"></label>
        <label class="wide">Beschreibung (mindestens 20 Zeichen) – bei Fehlern: Was ist passiert, was hast du erwartet, wie kann man es nachstellen?<textarea name="body" rows="8" minlength="20" maxlength="3000" required><?php echo e($v['body']); ?></textarea></label>
        <label>App-Version (optional, z. B. 11.2.0)<input type="text" name="app_version" maxlength="24" value="<?php echo e($v['app_version']); ?>" autocomplete="off"></label>
        <label>Screenshot (optional, PNG/JPG/WebP/GIF, bis 3 MB)<input type="file" name="shot" accept="image/png,image/jpeg,image/webp,image/gif"></label>
    </div>
    <p class="fb-muted">Bitte keine Passwörter, Schlüssel oder privaten Daten in Text und Screenshot. Fehlermeldungen und Screenshots sehen nur du und das Team; <b>Ideen</b> sind öffentlich lesbar (ohne deinen Namen). Keine 18+-Inhalte. Alles lässt sich unter „Mein Bereich → Datenschutz“ exportieren und löschen.</p>
    <button class="btn btn-gold">🚀 Absenden</button>
</form>

<?php elseif (!$it): ?>
<section class="fb-card sz-xl"><h1>🔍 Meldung nicht gefunden</h1><p class="fb-muted">Die Meldung gibt es nicht (mehr), wird gerade geprüft oder ist nicht öffentlich.</p><a class="btn" href="feedback.php">← Alle Ideen</a></section>

<?php elseif ($edit): $v = $old + ['product' => $it['product'], 'title' => $it['title'], 'body' => $it['body'], 'app_version' => $it['app_version']]; ?>
<form class="fb-card sz-xl" method="POST" action="feedback.php">
    <input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?php echo (int)$it['id']; ?>">
    <div class="fb-row" style="margin-bottom:12px"><h1 style="margin:0">✏ Meldung bearbeiten</h1><span class="sp"></span><a class="btn" href="feedback.php?id=<?php echo (int)$it['id']; ?>">Abbrechen</a></div>
    <div class="fb-form">
        <label>Produkt / Bereich<select name="product"><?php foreach (FB_PRODUCTS as $k => $l) echo '<option value="' . $k . '"' . ($v['product'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
        <label>App-Version<input type="text" name="app_version" maxlength="24" value="<?php echo e($v['app_version']); ?>"></label>
        <label class="wide">Titel<input type="text" name="title" minlength="5" maxlength="100" required value="<?php echo e($v['title']); ?>"></label>
        <label class="wide">Beschreibung<textarea name="body" rows="8" minlength="20" maxlength="3000" required><?php echo e($v['body']); ?></textarea></label>
    </div>
    <button class="btn btn-gold" style="margin-top:12px">💾 Speichern</button>
</form>

<?php else: $iid = (int)$it['id']; ?>
<article class="fb-card sz-l">
    <div class="fb-row" style="margin-bottom:6px"><a class="btn btn-sm" href="<?php echo $it['own'] && $it['kind'] === 'bug' ? 'feedback.php?mine=1' : 'feedback.php'; ?>">← zurück</a><span class="fb-tag"><?php echo $kindLabel($it['kind']); ?></span><span class="sp"></span><?php echo $stLabel($it['status']); ?></div>
    <h1 data-no-i18n><?php echo e($it['title']); ?></h1>
    <?php if ($it['hold']): ?><div class="fb-note"><?php echo $it['hold'] === 1 ? 'Diese Meldung wird vom Team geprüft und ist für andere noch nicht sichtbar.' : 'Diese Meldung wurde vom Team ausgeblendet.'; ?></div><?php endif; ?>
    <?php if ($it['merged_into']): ?><div class="fb-note">Zusammengeführt mit <?php echo !empty($it['merged_visible']) ? '<a href="feedback.php?id=' . (int)$it['merged_into'] . '">#' . (int)$it['merged_into'] . ' <span data-no-i18n>' . e($it['merged_title']) . '</span></a>' : '#' . (int)$it['merged_into']; ?> – dort geht es weiter, die Stimmen sind mitgewandert.</div><?php endif; ?>
    <p class="fb-text" data-no-i18n><?php echo e($it['body']); ?></p>
    <?php if ($it['has_shot']): ?><a href="feedback.php?shot=<?php echo $iid; ?>" target="_blank" rel="noopener"><img class="fb-shot" src="feedback.php?shot=<?php echo $iid; ?>" alt="Screenshot zur Meldung" loading="lazy"></a><?php endif; ?>
</article>
<section class="fb-card sz-s"><h2>Stand</h2><dl class="fb-dl">
    <dt>Produkt</dt><dd><?php echo e(FB_PRODUCTS[$it['product']] ?? ''); ?></dd>
    <?php if ($it['app_version'] !== ''): ?><dt>Version</dt><dd data-no-i18n><?php echo e($it['app_version']); ?></dd><?php endif; ?>
    <dt>Status</dt><dd><?php echo $stLabel($it['status']); ?></dd>
    <dt>Gemeldet</dt><dd><?php echo e(date('d.m.Y', $it['created'])); ?></dd>
    <?php if ($it['author'] !== ''): ?><dt>Von</dt><dd data-no-i18n><?php echo e($it['author']); ?></dd><?php endif; ?>
    <?php if ($it['merged_count']): ?><dt>Duplikate</dt><dd><?php echo (int)$it['merged_count']; ?> zusammengeführt</dd><?php endif; ?></dl>
    <?php if ($it['kind'] === 'idea'): ?><div style="margin-top:12px"><?php echo $voteForm($it + ['voted' => $it['voted']], 'one'); ?></div><?php endif; ?>
    <?php if (!$uid && $it['kind'] === 'idea'): ?><p class="fb-muted"><a href="admin.php?next=<?php echo e(urlencode('feedback.php?id=' . $iid)); ?>">Anmelden</a>, um abzustimmen.</p><?php endif; ?>
    <?php if ($it['own']): ?><div class="fb-row" style="margin-top:12px;flex-direction:column;align-items:stretch">
        <?php if ($it['status'] === 'new' && !$it['merged_into']): ?><a class="btn" href="feedback.php?id=<?php echo $iid; ?>&amp;edit=1">✏ Bearbeiten</a><?php endif; ?>
        <form method="POST" action="feedback.php" onsubmit="return confirm('Meldung mit Antworten und Screenshot löschen?')"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?php echo $iid; ?>"><button class="btn" style="width:100%">🗑 Löschen</button></form>
    </div><?php endif; ?>
    <?php if ($team): ?><p class="fb-muted" style="margin-top:12px"><a href="admin.php?tab=feedback&amp;id=<?php echo $iid; ?>">Im Admin bearbeiten →</a></p><?php endif; ?>
</section>
<section class="fb-card sz-xl"><h2>💬 Antworten des Teams</h2>
    <?php if (!$it['replies']): ?><p class="fb-muted" style="margin:0">Noch keine Antwort – sobald das Team etwas schreibt, steht es hier.</p><?php endif; ?>
    <?php foreach ($it['replies'] as $r): ?><div class="fb-reply"><div class="fb-muted">GhostNode-Team · <?php echo e(date('d.m.Y H:i', $r['created'])); ?></div><p class="fb-text" data-no-i18n><?php echo e($r['body']); ?></p></div><?php endforeach; ?>
</section>
<?php endif; ?>
</div>
</main>
</body></html>
