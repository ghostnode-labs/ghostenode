<?php
declare(strict_types=1);
/**
 * 🧩 Avatar-Basen & ⭐ Meine Favoriten
 * <title>Avatar-Basen</title>
 *   avatarbasen.php                  Community-Datenbank: Suche + Filter (Kategorie, Plattform, Preis, Features, Shop), auch für Gäste
 *   avatarbasen.php?id=N             Eintrag ansehen (Fakten, Features, Lizenzhinweis, Link zum Shop, melden)
 *   avatarbasen.php?creator=Name     alle Einträge eines Creators/Shops
 *   avatarbasen.php?fav=1[&list=N]   Meine Favoriten (angemeldet): Links einfügen, Listen, Summen, Preis aktualisieren, JSON
 *   avatarbasen.php?s=<ID>           öffentlich geteilte Liste (nur die Einträge, keine Kontodaten)
 *   avatarbasen.php?mod=1            Moderation (Recht avatarbases.moderate) inkl. JSON-Import/-Export der Datenbank
 *   avatarbasen.php?img=<ID>         lokal gespeichertes Produktbild
 * Logik und Regeln: inc/modules/avatarbasen.php.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/avatarbasen.php';

if (isset($_GET['img'])) ab_img_serve((string)$_GET['img']);

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
$mod = $uid > 0 && can('avatarbases.moderate');
$flash = function (string $k, string $v) { if (session_status() !== PHP_SESSION_ACTIVE) @session_start(); if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['ab_flash'] = [$k, $v]; };
/** lange Abrufe: Sitzung vorher freigeben (sonst blockieren alle anderen Seiten dieser Person); Rückmeldung öffnet sie wieder */
$release = function () { if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); };
$upload = function (int $max): string { return isset($_FILES['file']) && is_uploaded_file((string)($_FILES['file']['tmp_name'] ?? '')) ? (string)file_get_contents((string)$_FILES['file']['tmp_name'], false, null, 0, $max + 1) : ab_s($_POST['json'] ?? ''); };
$back = function (string $q) { header('Location: avatarbasen.php' . ($q !== '' ? '?' . $q : '')); exit; };

// JSON-Downloads
if (isset($_GET['export'])) {
    $what = (string)$_GET['export'];
    if ($what === 'fav' && $uid) $data = ab_fav_export($uid);
    elseif ($what === 'db' && $mod) $data = ab_db_export();
    else { http_response_code($uid ? 403 : 401); exit('Nicht erlaubt.'); }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . ($what === 'fav' ? 'ghostnode-favoriten' : 'ghostnode-avatarbasen') . '-' . date('Y-m-d') . '.json"');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();   // angemeldet + gleiche Herkunft (CSRF)
    $act = ab_s($_POST['action'] ?? '');
    $lid = (int)($_POST['list'] ?? 0); $fid = (int)($_POST['fid'] ?? 0); $bid = (int)($_POST['bid'] ?? 0);
    $favq = 'fav=1' . ($lid ? '&list=' . $lid : '');
    try {
        if (in_array($act, ['mod', 'mod_edit', 'db_import', 'db_import_undo'], true) && !$mod) {
            audit('Aktion verweigert', 'Fehlendes Recht: avatarbases.moderate auf avatarbasen.php', 'warn');
            http_response_code(403); exit('Dafür fehlt das Recht „avatarbases.moderate“.');
        }
        switch ($act) {
            case 'fav_add':
                ab_fav_add($uid, $lid, ab_s($_POST['url'] ?? ''), $_POST);
                $flash('ok', 'Gespeichert – Daten von der öffentlichen Shop-Seite übernommen.'); $back($favq);
            case 'fav_bulk':
                $release();
                $r = ab_bulk_add($uid, $lid, ab_s($_POST['urls'] ?? ''), $_POST);
                $bad = array_filter($r['results'], fn($x) => !$x[1]);
                $flash($bad ? 'err' : 'ok', $r['ok'] . ' von ' . count($r['results']) . ' Links gespeichert.' . ($bad ? ' Nicht übernommen: ' . implode(' · ', array_map(fn($x) => mb_strimwidth($x[0], 0, 60, '…') . ' (' . $x[2] . ')', array_slice($bad, 0, 8))) : ''));
                $back($favq);
            case 'fav_update': ab_fav_update($uid, $fid, $_POST); $flash('ok', 'Gespeichert.'); $back('fav=1&list=' . (int)($_POST['list_id'] ?? $lid));
            case 'fav_delete': ab_fav_delete($uid, $fid); $flash('ok', 'Entfernt.'); $back($favq);
            case 'fav_refresh': $flash('ok', ab_fav_refresh($uid, $fid)); $back($favq);
            case 'fav_seen': ab_fav_seen($uid, $fid); $back($favq);
            case 'fav_suggest': ab_suggest($uid, $fid); $flash('ok', 'Danke! Der Vorschlag wird von der Moderation geprüft.'); $back($favq);
            case 'list_create': $lid = ab_list_create($uid, ab_s($_POST['name'] ?? '')); $flash('ok', 'Liste angelegt.'); $back('fav=1&list=' . $lid);
            case 'list_rename': ab_list_rename($uid, $lid, ab_s($_POST['name'] ?? '')); $flash('ok', 'Umbenannt.'); $back($favq);
            case 'list_delete': ab_list_delete($uid, $lid); $flash('ok', 'Liste gelöscht.'); $back('fav=1');
            case 'list_share': $on = ($_POST['on'] ?? '') === '1'; ab_list_share($uid, $lid, $on); $flash('ok', $on ? 'Liste ist jetzt per Link sichtbar (nur die Einträge, keine Kontodaten).' : 'Liste ist wieder privat – der alte Link funktioniert nicht mehr.'); $back($favq);
            case 'fav_import':
                if (isset($_POST['confirm'])) {
                    $tok = ab_s($_POST['tok'] ?? '');
                    $pend = ab_pending_get($uid, 'fav', $tok);
                    if (!$pend) throw new AbError('Die Vorschau ist abgelaufen – bitte die Datei noch einmal hochladen.');
                    ab_pending_drop($tok);
                    $release();
                    $r = ab_fav_import($uid, $pend[0], false);
                    $flash($r['failed'] || $r['later'] ? 'err' : 'ok', $r['added'] . ' Favoriten importiert' . ($r['failed'] ? ' – nicht übernommen: ' . implode(' · ', array_slice($r['failed'], 0, 6)) : '.')
                        . ($r['later'] ? ' ' . $r['later'] . ' Einträge wegen Zeitlimit nicht geschafft – bitte später erneut importieren (Dubletten werden übersprungen).' : '') . ' (rückgängig machbar)');
                    $back('fav=1&io=1');
                }
                $json = $upload(1048576);
                $r = ab_fav_import($uid, $json, true);
                $_SESSION['ab_tok_fav'] = ab_pending_put($uid, 'fav', $json, $r);
                $back('fav=1&io=1');
            case 'fav_import_undo': $flash('ok', ab_fav_import_undo($uid, (int)($_POST['iid'] ?? 0)) . ' Einträge entfernt.'); $back('fav=1&io=1');
            case 'report': $flash('ok', ab_report($uid, $bid, ab_s($_POST['reason'] ?? ''), ab_s($_POST['note'] ?? ''))); $back('id=' . $bid);
            case 'mod': $flash('ok', ab_mod($bid, ab_s($_POST['do'] ?? ''), ab_s($_POST['note'] ?? ''))); $back('mod=1');
            case 'mod_edit': ab_mod_edit($bid, $_POST); $flash('ok', 'Gespeichert.'); $back('mod=1');
            case 'db_import':
                if (isset($_POST['confirm'])) {
                    $tok = ab_s($_POST['tok'] ?? '');
                    $pend = ab_pending_get($uid, 'db', $tok);
                    if (!$pend) throw new AbError('Die Vorschau ist abgelaufen – bitte die Datei noch einmal hochladen.');
                    ab_pending_drop($tok);
                    $r = ab_db_import($uid, $pend[0], false);
                    $flash('ok', $r['new'] . ' Einträge importiert (Import #' . $r['import_id'] . ', rückgängig machbar).'); $back('mod=1');
                }
                $json = $upload(2097152);
                $r = ab_db_import($uid, $json, true);
                $_SESSION['ab_tok_db'] = ab_pending_put($uid, 'db', $json, $r);
                $back('mod=1');
            case 'db_import_undo': $flash('ok', ab_db_import_undo((int)($_POST['iid'] ?? 0)) . ' Einträge entfernt.'); $back('mod=1');
        }
        throw new AbError('Unbekannte Aktion.');
    } catch (AbError $e) {
        $flash('err', $e->getMessage());
        if ($act === 'fav_add' || $act === 'fav_bulk') $_SESSION['ab_form'] = ['url' => ab_s($_POST['url'] ?? ''), 'urls' => ab_s($_POST['urls'] ?? '')];
        $back(in_array($act, ['report'], true) ? 'id=' . $bid : (str_starts_with($act, 'mod') || str_starts_with($act, 'db_') ? 'mod=1' : ($act === 'fav_import' || $act === 'fav_import_undo' ? 'fav=1&io=1' : $favq)));
    }
}

$msg = $_SESSION['ab_flash'] ?? null; unset($_SESSION['ab_flash']);
$old = $_SESSION['ab_form'] ?? []; unset($_SESSION['ab_form']);
$view = isset($_GET['s']) ? 'share' : (isset($_GET['id']) ? 'one' : (isset($_GET['fav']) ? 'fav' : (isset($_GET['mod']) ? 'mod' : 'list')));
if ($view === 'fav' && !$uid) { header('Location: admin.php?next=' . urlencode('avatarbasen.php?fav=1')); exit; }
if ($view === 'mod' && !$mod) { render_notice_page($uid ? 403 : 401, '⛔', 'Keine Berechtigung', 'Die Moderation der Avatar-Basen braucht das Recht „avatarbases.moderate“.', !$uid); }
$frozen = ab_frozen();
$features = ab_features_all();

// ---------- Bausteine ----------
$img = function (array $p, string $cls = 'ab-img') {
    $id = (string)($p['image'] ?? '');
    return ab_img_id_ok($id) ? '<img class="' . $cls . '" src="avatarbasen.php?img=' . e($id) . '" alt="" loading="lazy" decoding="async">' : '<div class="' . $cls . ' ab-noimg" aria-hidden="true">' . gn_ui('puzzle') . '</div>';
};
$badges = function (array $r) use ($features) {
    $o = '<div class="ab-chips">';
    foreach (ab_list_of((string)($r['categories'] ?? ''), AB_CATS) as $c) $o .= '<span class="ab-chip">' . e(AB_CATS[$c]) . '</span>';
    $pf = (string)($r['platform'] ?? 'unbekannt');
    if ($pf !== 'unbekannt') $o .= '<span class="ab-chip ab-chip-pf">' . e(AB_PLATFORMS[$pf] ?? $pf) . '</span>';
    return $o . '</div>';
};
$storeName = fn(string $s) => AB_STORES[$s]['label'] ?? 'Shop';
$csv = fn(string $s) => array_values(array_filter(explode(',', $s)));
$checks = function (string $name, array $opts, array $sel) {
    $o = '';
    foreach ($opts as $k => $l) $o .= '<label class="ab-check"><input type="checkbox" name="' . $name . '[]" value="' . e($k) . '"' . (in_array($k, $sel, true) ? ' checked' : '') . '> ' . e($l) . '</label>';
    return $o;
};
$select = function (string $name, array $opts, string $cur, string $empty = '') {
    $o = '<select name="' . $name . '">' . ($empty !== '' ? '<option value="">' . e($empty) . '</option>' : '');
    foreach ($opts as $k => $l) $o .= '<option value="' . e($k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . e($l) . '</option>';
    return $o . '</select>';
};
$stars = fn(int $n) => $n > 0 ? '<span class="ab-stars" aria-label="' . $n . ' von 5 Sternen">' . str_repeat('★', $n) . '<span class="ab-stars-off">' . str_repeat('★', 5 - $n) . '</span></span>' : '';
$notice = '<p class="ab-muted ab-src">Produktdaten stammen von der öffentlichen Shop-Seite (Jinxxy, Gumroad, Booth) bzw. aus Community-Vorschlägen – Preise ohne Gewähr. '
    . 'Gumroad (US-Anbieter, CLOUD Act) und Jinxxy sind ausländische Anbieter: beim Abruf fragt <b>unser Server</b> dort an, nicht dein Browser. Bilder werden bei uns zwischengespeichert.</p>';

header('Referrer-Policy: strict-origin-when-cross-origin');
if ($view === 'fav' || $view === 'mod') header('Cache-Control: no-store');
$title = 'Avatar-Basen';
$one = null; $share = null;
if ($view === 'one') { $one = ab_base_view((int)$_GET['id'], $uid, $mod); if (!$one) http_response_code(404); else $title = (string)$one['name'] . ' · Avatar-Basen'; }
if ($view === 'share') { $share = ab_shared((string)$_GET['s']); if (!$share) http_response_code(404); else $title = (string)$share['name'] . ' · Geteilte Liste'; }
if ($view === 'fav') $title = 'Meine Favoriten · Avatar-Basen';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo e($title); ?> · GhostNode</title>
<meta name="description" content="Avatar-Basen für VRChat finden (Furry, Kemono, Mensch und mehr) und eigene Favoriten von Jinxxy, Gumroad und Booth sammeln.">
<?php if ($view === 'share' || $view === 'fav' || $view === 'mod'): ?><meta name="robots" content="noindex"><?php endif; ?>
<?php echo emoji_favicon('marktplatz'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/avatarbasen.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/avatarbasen.css'); ?>">
<script src="assets/js/avatarbasen.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/avatarbasen.js'); ?>" defer></script>
</head><body class="ab">
<main class="wrapper ab-wrap" id="main">
<div class="ab-grid nx-masonry">
<?php if ($msg): ?><div class="ab-card sz-xl ab-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $msg[0] === 'err' ? '⚠ ' : '✓ '; ?><?php echo e($msg[1]); ?></div><?php endif; ?>
<?php if ($frozen !== '' && in_array($view, ['fav', 'mod'], true)): ?><div class="ab-card sz-xl ab-msg err" role="status"><?= gn_ui('pause') ?> <?php echo e($frozen); ?></div><?php endif; ?>

<?php if ($view === 'list'):
    $f = ['q' => (string)($_GET['q'] ?? ''), 'cat' => (string)($_GET['cat'] ?? ''), 'platform' => (string)($_GET['platform'] ?? ''), 'store' => (string)($_GET['store'] ?? ''),
          'price' => (string)($_GET['price'] ?? ''), 'features' => array_map('strval', (array)($_GET['features'] ?? [])), 'creator' => (string)($_GET['creator'] ?? ''), 'sort' => (string)($_GET['sort'] ?? '')];
    $items = ab_db_list($f); ?>
<section class="ab-card sz-xl">
    <div class="ab-row"><div><h1>Avatar-Basen</h1>
    <p class="ab-muted ab-m0">Avatar-Basen für VRChat – Furry, Kemono, Mensch, Roboter, Fantasy und mehr. Gesammelt aus Vorschlägen der Community, geprüft von der Moderation. Jugendfrei.</p></div>
    <span class="sp"></span>
    <?php if ($mod): ?><a class="btn" href="avatarbasen.php?mod=1">Moderation</a><?php endif; ?>
    <a class="btn btn-gold" href="<?php echo $uid ? 'avatarbasen.php?fav=1' : 'admin.php?next=' . e(urlencode('avatarbasen.php?fav=1')); ?>">Meine Favoriten</a></div>
</section>
<form class="ab-card sz-xl ab-filter" method="GET" action="avatarbasen.php" role="search" aria-label="Avatar-Basen filtern">
    <label>Suche<input type="search" name="q" maxlength="60" value="<?php echo e($f['q']); ?>" placeholder="Name, Creator, Tag …"></label>
    <label>Kategorie<?php echo $select('cat', AB_CATS, $f['cat'], 'alle'); ?></label>
    <label>Plattform<?php echo $select('platform', ['pc' => 'PC', 'quest' => 'Quest'], $f['platform'], 'egal'); ?></label>
    <label>Preis<?php echo $select('price', ['free' => 'kostenlos', '10' => 'bis 10', '25' => 'bis 25', '50' => 'bis 50', '100' => 'bis 100'], $f['price'], 'egal'); ?></label>
    <label>Shop<?php echo $select('store', array_map(fn($s) => $s['label'], AB_STORES) + [AB_STORE_OTHER => 'Andere'], $f['store'], 'alle'); ?></label>
    <label>Sortierung<?php echo $select('sort', ['name' => 'Name', 'price' => 'Preis aufsteigend'], $f['sort'], 'neueste zuerst'); ?></label>
    <details class="ab-det ab-wide"><summary>Features</summary><div class="ab-checks"><?php echo $checks('features', $features, $f['features']); ?></div></details>
    <?php if ($f['creator'] !== ''): ?><input type="hidden" name="creator" value="<?php echo e($f['creator']); ?>"><p class="ab-wide ab-m0">Creator/Shop: <b data-no-i18n><?php echo e($f['creator']); ?></b> · <a href="avatarbasen.php">alle anzeigen</a></p><?php endif; ?>
    <div class="ab-wide"><button class="btn">Filtern</button></div>
</form>
<?php if (!$items): ?><section class="ab-card sz-xl"><p class="ab-muted ab-m0">Keine passenden Einträge. Kennst du eine gute Basis? Speichere sie in deinen Favoriten und schlage sie von dort vor.</p></section><?php endif; ?>
<?php foreach ($items as $b): ?>
<article class="ab-card sz-s ab-item">
    <a class="ab-imglink" href="avatarbasen.php?id=<?php echo (int)$b['id']; ?>" tabindex="-1" aria-hidden="true"><?php echo $img($b); ?></a>
    <h2><a href="avatarbasen.php?id=<?php echo (int)$b['id']; ?>" data-no-i18n><?php echo e($b['name']); ?></a></h2>
    <p class="ab-muted ab-m0"><span data-no-i18n><?php echo e($b['creator_name'] ?: $storeName((string)$b['store'])); ?></span> · <?php echo e($storeName((string)$b['store'])); ?></p>
    <p class="ab-price"><?php echo e(ab_money($b['price_cents'], (string)$b['currency'])); ?></p>
    <?php echo $badges($b); ?>
</article>
<?php endforeach; ?>
<section class="ab-card sz-xl"><?php echo $notice; ?></section>

<?php elseif ($view === 'one'): ?>
<?php if (!$one): ?>
<section class="ab-card sz-xl"><h1>Nicht gefunden</h1><p class="ab-muted">Den Eintrag gibt es nicht (mehr) oder er wird gerade geprüft.</p><a class="btn" href="avatarbasen.php">← Alle Avatar-Basen</a></section>
<?php else: $bid = (int)$one['id']; $ft = ab_list_of((string)$one['features'], $features); ?>
<article class="ab-card sz-l">
    <div class="ab-row"><a class="btn btn-sm" href="avatarbasen.php">← Alle Avatar-Basen</a><span class="sp"></span><?php if ($one['status'] !== 'approved'): ?><span class="ab-st"><?php echo e(AB_STATUS[$one['status']] ?? $one['status']); ?></span><?php endif; ?></div>
    <div class="ab-detail"><?php echo $img($one, 'ab-img ab-img-big'); ?>
    <div><h1 data-no-i18n><?php echo e($one['name']); ?></h1>
    <p class="ab-muted">von <a href="avatarbasen.php?creator=<?php echo e(rawurlencode((string)$one['creator_name'])); ?>" data-no-i18n><?php echo e($one['creator_name'] ?: '–'); ?></a> · <?php echo e($storeName((string)$one['store'])); ?></p>
    <p class="ab-price"><?php echo e(ab_money($one['price_cents'], (string)$one['currency'])); ?></p>
    <?php echo $badges($one); ?>
    <p><a class="btn btn-gold" href="<?php echo e(safe_url((string)$one['url'])); ?>" target="_blank" rel="noopener noreferrer nofollow">Im Store ansehen ↗</a></p>
    <p class="ab-muted ab-small">Externer Shop – Kauf und Lizenz laufen dort, nicht bei GhostNode.</p></div></div>
    <?php if ((string)$one['description'] !== ''): ?><p class="ab-text" data-no-i18n><?php echo e($one['description']); ?></p><?php endif; ?>
</article>
<section class="ab-card sz-s"><h2>Fakten</h2><dl class="ab-dl">
    <dt>Plattform</dt><dd><?php echo e(AB_PLATFORMS[$one['platform']] ?? 'unbekannt'); ?></dd>
    <dt>Performance PC</dt><dd><?php echo e(AB_PERF[$one['perf_pc']] ?? '–'); ?></dd>
    <dt>Performance Quest</dt><dd><?php echo e(AB_PERF[$one['perf_quest']] ?? '–'); ?></dd>
    <dt>SDK</dt><dd>VRChat SDK 3</dd>
    <dt>Lizenz</dt><dd data-no-i18n><?php echo e($one['license_note'] ?: 'siehe Shop'); ?></dd>
    <dt>Stand</dt><dd><?php echo $one['fetched'] ? e(date('d.m.Y', $one['fetched'])) : '–'; ?></dd>
</dl>
<?php if ($ft): ?><h2>Features</h2><ul class="ab-feat"><?php foreach ($ft as $k) echo '<li>' . gn_ui('ok') . ' ' . e($features[$k]) . '</li>'; ?></ul><?php endif; ?>
<?php $tg = $csv((string)$one['tags']); if ($tg): ?><h2>Tags</h2><div class="ab-chips"><?php foreach ($tg as $t) echo '<a class="ab-chip" href="avatarbasen.php?q=' . e(rawurlencode($t)) . '" data-no-i18n>#' . e($t) . '</a>'; ?></div><?php endif; ?>
</section>
<?php if ($uid && $one['status'] === 'approved'): ?>
<section class="ab-card sz-l"><h2>Melden</h2>
<?php if (!empty($one['reported'])): ?><p class="ab-muted ab-m0">Du hast diesen Eintrag gemeldet – danke.</p>
<?php else: ?><details class="ab-det"><summary>Stimmt etwas nicht?</summary>
    <form method="POST" class="ab-form"><input type="hidden" name="action" value="report"><input type="hidden" name="bid" value="<?php echo $bid; ?>">
        <label>Grund<?php echo $select('reason', AB_REPORT, 'wrong'); ?></label>
        <label>Hinweis (optional)<input type="text" name="note" maxlength="300"></label>
        <div class="ab-wide"><button class="btn btn-sm">Melden</button></div></form></details><?php endif; ?>
</section>
<section class="ab-card sz-s"><h2>Merken</h2><p class="ab-muted">In deinen Favoriten speichern:</p>
    <form method="POST" action="avatarbasen.php"><input type="hidden" name="action" value="fav_add"><input type="hidden" name="url" value="<?php echo e($one['url']); ?>"><input type="hidden" name="list" value="<?php echo (int)(ab_lists($uid)[0]['id'] ?? 0); ?>">
    <?php foreach (ab_list_of((string)$one['categories'], AB_CATS) as $c) echo '<input type="hidden" name="categories[]" value="' . e($c) . '">'; ?>
    <button class="btn"<?php echo (string)$one['store'] === AB_STORE_OTHER ? ' disabled' : ''; ?>>Zu meinen Favoriten</button></form></section>
<?php endif; ?>
<?php endif; ?>

<?php elseif ($view === 'share'): ?>
<?php if (!$share): ?>
<section class="ab-card sz-xl"><h1>Liste nicht gefunden</h1><p class="ab-muted">Diese Liste ist privat oder der Link ist nicht mehr gültig.</p></section>
<?php else: ?>
<section class="ab-card sz-xl"><h1 data-no-i18n><?= gn_ui('stern') ?> <?php echo e($share['name']); ?></h1>
    <p class="ab-muted ab-m0">Geteilte Favoritenliste · <?php echo count($share['items']); ?> Einträge<?php foreach ($share['totals']['sums'] as $c => $s) echo ' · ' . e(ab_money($s, $c === '?' ? '' : $c)); ?></p></section>
<?php foreach ($share['items'] as $it): ?>
<article class="ab-card sz-s ab-item"><?php echo $img($it); ?>
    <h2 data-no-i18n><?php echo e($it['name']); ?></h2>
    <p class="ab-muted ab-m0"><span data-no-i18n><?php echo e($it['creator_name']); ?></span> · <?php echo e($storeName((string)$it['store'])); ?> · <?php echo e(AB_STATES[$it['state']] ?? ''); ?></p>
    <p class="ab-price"><?php echo e(ab_money($it['price_cents'], (string)$it['currency'])); ?> <?php echo $stars((int)$it['rating']); ?></p>
    <?php echo $badges($it); ?>
    <?php if ((string)$it['note'] !== ''): ?><p class="ab-text ab-small" data-no-i18n><?php echo e($it['note']); ?></p><?php endif; ?>
    <a class="btn btn-sm" href="<?php echo e(safe_url((string)$it['url'])); ?>" target="_blank" rel="noopener noreferrer nofollow">Im Store ansehen ↗</a>
</article>
<?php endforeach; ?>
<section class="ab-card sz-xl"><?php echo $notice; ?></section>
<?php endif; ?>

<?php elseif ($view === 'fav'):
    $lists = ab_lists($uid);
    $cur = $lists[0];
    foreach ($lists as $l) if ($l['id'] === (int)($_GET['list'] ?? 0)) $cur = $l;
    $lid = $cur['id'];
    $ff = ['q' => (string)($_GET['q'] ?? ''), 'state' => (string)($_GET['state'] ?? ''), 'cat' => (string)($_GET['cat'] ?? ''), 'platform' => (string)($_GET['platform'] ?? ''), 'sort' => (string)($_GET['sort'] ?? '')];
    $items = ab_list_items($lid, $ff);
    $tot = ab_totals($items);
    $io = isset($_GET['io']);
    $pvTok = (string)($_SESSION['ab_tok_fav'] ?? ''); unset($_SESSION['ab_tok_fav']);
    $pend = $pvTok !== '' ? ab_pending_get($uid, 'fav', $pvTok) : null; $pv = $pend[1] ?? null; ?>
<section class="ab-card sz-xl">
    <div class="ab-row"><div><h1>Meine Favoriten</h1>
    <p class="ab-muted ab-m0">Produkt-Links von Jinxxy, Gumroad oder Booth einfügen – Name, Bild, Preis und Beschreibung kommen automatisch dazu. Deine Listen sind privat, außer du teilst sie per Link.</p></div>
    <span class="sp"></span><a class="btn" href="avatarbasen.php">Community-Datenbank</a><a class="btn" href="avatarbasen.php?fav=1&amp;io=1">⇅ JSON</a></div>
</section>
<nav class="ab-card sz-s" aria-label="Meine Listen"><h2>Listen</h2>
    <ul class="ab-lists"><?php foreach ($lists as $l): ?><li><a href="avatarbasen.php?fav=1&amp;list=<?php echo $l['id']; ?>"<?php echo $l['id'] === $lid && !$io ? ' aria-current="page"' : ''; ?>><span data-no-i18n><?php echo e($l['name']); ?></span> <span class="ab-muted">(<?php echo $l['count']; ?>)</span><?php echo $l['share_id'] ? ' 🔗' : ''; ?></a></li><?php endforeach; ?></ul>
    <form method="POST" class="ab-inline"><input type="hidden" name="action" value="list_create"><label class="ab-sr" for="ab-newlist">Neue Liste</label><input id="ab-newlist" type="text" name="name" maxlength="40" placeholder="Neue Liste, z. B. Ideen" required><button class="btn btn-sm">＋</button></form>
</nav>
<?php if ($io): ?>
<section class="ab-card sz-l"><h2>⇅ JSON-Import / -Export deiner Listen</h2>
    <p><a class="btn" href="avatarbasen.php?export=fav">Alle Listen exportieren (<?php echo e(AB_FAV_FORMAT); ?>)</a></p>
    <form method="POST" enctype="multipart/form-data" class="ab-form"><input type="hidden" name="action" value="fav_import">
        <label class="ab-wide">JSON-Datei (max. 1 MB, höchstens <?php echo AB_BULK_MAX; ?> Einträge je Import)<input type="file" name="file" accept="application/json,.json"></label>
        <label class="ab-wide">… oder JSON einfügen<textarea name="json" rows="5" spellcheck="false"></textarea></label>
        <div class="ab-wide"><button class="btn">Vorschau</button></div></form>
    <?php if ($pv): ?><div class="ab-preview" role="status"><h3>Vorschau</h3><ul>
        <?php foreach ($pv['lists'] as $x) echo '<li><span data-no-i18n>' . e($x['name']) . '</span>: ' . (int)$x['items'] . ' neue Einträge' . ($x['new_list'] ? ' (neue Liste)' : '') . '</li>'; ?>
        <li><?php echo (int)$pv['dups']; ?> schon vorhanden (übersprungen)</li>
        <?php foreach (array_slice($pv['invalid'], 0, 10) as $iv) echo '<li class="ab-bad">' . gn_ui('kreuz') . ' ' . e($iv) . '</li>'; ?></ul>
        <form method="POST"><input type="hidden" name="action" value="fav_import"><input type="hidden" name="confirm" value="1"><input type="hidden" name="tok" value="<?php echo e($pvTok); ?>"><button class="btn btn-gold"<?php echo $frozen ? ' disabled' : ''; ?>>Jetzt importieren</button></form></div><?php endif; ?>
    <h3>Letzte Importe</h3><ul class="ab-imports"><?php foreach (ab_imports_of($uid) as $im): ?><li><?php echo e(date('d.m.Y H:i', (int)$im['ts'])); ?> · <?php echo $im['kind'] === 'json' ? 'JSON' : 'Sammel-Links'; ?> · <?php echo (int)$im['n_new']; ?> neu
        <?php if (!$im['undone']): ?><form method="POST" class="ab-inline" data-confirm="Diesen Import rückgängig machen? Die damit angelegten Einträge werden entfernt."><input type="hidden" name="action" value="fav_import_undo"><input type="hidden" name="iid" value="<?php echo (int)$im['id']; ?>"><button class="btn btn-sm">↶ Rückgängig</button></form><?php else: ?><span class="ab-muted">rückgängig gemacht</span><?php endif; ?></li><?php endforeach; ?></ul>
</section>
<?php else: ?>
<section class="ab-card sz-l"><h2>＋ Link speichern in „<span data-no-i18n><?php echo e($cur['name']); ?></span>“</h2>
    <form method="POST" class="ab-form"><input type="hidden" name="action" value="fav_add"><input type="hidden" name="list" value="<?php echo $lid; ?>">
        <label class="ab-wide">Produkt-Link (jinxxy.com, gumroad.com, booth.pm)<input type="url" name="url" required maxlength="500" value="<?php echo e($old['url'] ?? ''); ?>" placeholder="https://jinxxy.com/creator/produkt" inputmode="url" autocomplete="off"></label>
        <label>Status<?php echo $select('state', AB_STATES, 'wish'); ?></label>
        <label>Plattform<?php echo $select('platform', AB_PLATFORMS, 'unbekannt'); ?></label>
        <fieldset class="ab-wide ab-checks"><legend>Kategorie</legend><?php echo $checks('categories', AB_CATS, []); ?></fieldset>
        <div class="ab-wide"><button class="btn btn-gold"<?php echo $frozen ? ' disabled' : ''; ?>>Speichern</button></div>
    </form>
    <details class="ab-det"><summary>Mehrere Links auf einmal (eine pro Zeile, höchstens <?php echo AB_BULK_MAX; ?>)</summary>
        <form method="POST" class="ab-form"><input type="hidden" name="action" value="fav_bulk"><input type="hidden" name="list" value="<?php echo $lid; ?>">
            <label class="ab-wide">Links<textarea name="urls" rows="6" spellcheck="false" placeholder="https://…"><?php echo e($old['urls'] ?? ''); ?></textarea></label>
            <div class="ab-wide"><button class="btn"<?php echo $frozen ? ' disabled' : ''; ?>>Alle speichern</button></div></form></details>
    <?php echo $notice; ?>
</section>
<section class="ab-card sz-xl ab-listhead">
    <div class="ab-row"><h2 class="ab-m0" data-no-i18n><?php echo e($cur['name']); ?></h2><span class="ab-muted"><?php echo count($items); ?> Einträge</span>
    <span class="ab-total">Summe: <?php echo $tot['sums'] ? implode(' + ', array_map(fn($c, $s) => e(ab_money($s, $c === '?' ? '' : $c)), array_keys($tot['sums']), $tot['sums'])) : '–'; ?><?php echo $tot['unknown'] ? ' <span class="ab-muted">(' . $tot['unknown'] . ' ohne Preis)</span>' : ''; ?></span><span class="sp"></span></div>
    <form method="GET" class="ab-filter" role="search" aria-label="Liste filtern"><input type="hidden" name="fav" value="1"><input type="hidden" name="list" value="<?php echo $lid; ?>">
        <label>Suche<input type="search" name="q" maxlength="60" value="<?php echo e($ff['q']); ?>"></label>
        <label>Status<?php echo $select('state', AB_STATES, $ff['state'], 'alle'); ?></label>
        <label>Kategorie<?php echo $select('cat', AB_CATS, $ff['cat'], 'alle'); ?></label>
        <label>Plattform<?php echo $select('platform', ['pc' => 'PC', 'quest' => 'Quest'], $ff['platform'], 'egal'); ?></label>
        <label>Sortierung<?php echo $select('sort', ['name' => 'Name', 'price' => 'Preis aufsteigend', 'price_desc' => 'Preis absteigend', 'rating' => 'Sterne'], $ff['sort'], 'zuletzt gespeichert'); ?></label>
        <div><button class="btn">Filtern</button></div></form>
    <details class="ab-det"><summary>Liste verwalten: umbenennen, teilen, löschen</summary><div class="ab-row ab-manage">
        <form method="POST" class="ab-inline"><input type="hidden" name="action" value="list_rename"><input type="hidden" name="list" value="<?php echo $lid; ?>"><label class="ab-sr" for="ab-rn">Name</label><input id="ab-rn" type="text" name="name" maxlength="40" value="<?php echo e($cur['name']); ?>" required><button class="btn btn-sm">Umbenennen</button></form>
        <?php if ($cur['share_id']): $link = (websec_https() ? 'https' : 'http') . '://' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/avatarbasen.php'))), '/') . '/avatarbasen.php?s=' . $cur['share_id']; ?>
            <span class="ab-share"><label class="ab-sr" for="ab-sl">Link zum Teilen</label><input id="ab-sl" type="text" readonly value="<?php echo e($link); ?>" data-abs-link><button type="button" class="btn btn-sm" data-copy="#ab-sl">Link kopieren</button></span>
            <form method="POST" class="ab-inline"><input type="hidden" name="action" value="list_share"><input type="hidden" name="list" value="<?php echo $lid; ?>"><input type="hidden" name="on" value="0"><button class="btn btn-sm">Wieder privat</button></form>
        <?php else: ?>
            <form method="POST" class="ab-inline" data-confirm="Liste per Link teilen? Wer den Link kennt, sieht die Einträge (mit Notizen) – nie deinen Namen oder andere Kontodaten."><input type="hidden" name="action" value="list_share"><input type="hidden" name="list" value="<?php echo $lid; ?>"><input type="hidden" name="on" value="1"><button class="btn btn-sm">Öffentlich teilen</button></form>
        <?php endif; ?>
        <form method="POST" class="ab-inline" data-confirm="Liste mit allen Einträgen löschen?"><input type="hidden" name="action" value="list_delete"><input type="hidden" name="list" value="<?php echo $lid; ?>"><button class="btn btn-sm ab-danger">Liste löschen</button></form>
    </div></details>
</section>
<?php if (!$items): ?><section class="ab-card sz-xl"><p class="ab-muted ab-m0">Noch nichts in dieser Liste – füge oben einen Link ein.</p></section><?php endif; ?>
<?php foreach ($items as $it): $fid = (int)$it['id']; ?>
<?php if ($it['blocked']): ?>
<article class="ab-card sz-m ab-fav"><p class="ab-change"><?= gn_ui('warnung') ?> Dieser Eintrag ist nicht mehr verfügbar – der Shop oder unsere Prüfung kennzeichnet das Produkt als 18+. Name und Bild werden deshalb nicht mehr angezeigt.</p>
    <form method="POST" class="ab-inline" data-confirm="Aus der Liste entfernen?"><input type="hidden" name="action" value="fav_delete"><input type="hidden" name="list" value="<?php echo $lid; ?>"><input type="hidden" name="fid" value="<?php echo $fid; ?>"><button class="btn btn-sm ab-danger">Entfernen</button></form>
</article>
<?php continue; endif; ?>
<article class="ab-card sz-m ab-fav">
    <div class="ab-favtop"><?php echo $img($it, 'ab-img ab-img-sm'); ?>
    <div class="ab-favinfo"><h3 data-no-i18n><?php echo e($it['name']); ?></h3>
    <p class="ab-muted ab-m0"><span data-no-i18n><?php echo e($it['creator_name']); ?></span> · <?php echo e($storeName((string)$it['store'])); ?> · <?php echo e(AB_STATES[$it['state']] ?? ''); ?></p>
    <p class="ab-price"><?php echo e(ab_money($it['price_cents'], (string)$it['currency'])); ?> <?php echo $stars((int)$it['rating']); ?></p>
    <?php if ($it['cheaper'] || $it['pricier']): ?><p class="ab-change<?php echo $it['cheaper'] ? ' ab-good' : ''; ?>"><?php echo $it['cheaper'] ? 'günstiger geworden: ' : 'teurer geworden: '; ?><?php echo e(ab_money($it['seen_price_cents'], (string)$it['currency'])); ?> → <?php echo e(ab_money($it['price_cents'], (string)$it['currency'])); ?>
        <form method="POST" class="ab-inline"><input type="hidden" name="action" value="fav_seen"><input type="hidden" name="list" value="<?php echo $lid; ?>"><input type="hidden" name="fid" value="<?php echo $fid; ?>"><button class="btn btn-sm">OK</button></form></p><?php endif; ?>
    <?php if (!$it['fetch_ok']): ?><p class="ab-change"><?= gn_ui('warnung') ?> Letzter Abruf fehlgeschlagen: <?php echo e($it['fetch_error']); ?></p><?php endif; ?>
    <?php echo $badges($it); ?></div></div>
    <?php if ((string)$it['note'] !== ''): ?><p class="ab-text ab-small" data-no-i18n><?php echo e($it['note']); ?></p><?php endif; ?>
    <div class="ab-row ab-actions">
        <a class="btn btn-sm" href="<?php echo e(safe_url((string)$it['url'])); ?>" target="_blank" rel="noopener noreferrer nofollow">Im Store ↗</a>
        <form method="POST" class="ab-inline"><input type="hidden" name="action" value="fav_refresh"><input type="hidden" name="list" value="<?php echo $lid; ?>"><input type="hidden" name="fid" value="<?php echo $fid; ?>"><button class="btn btn-sm" title="Stand: <?php echo e(date('d.m.Y H:i', (int)$it['fetched'])); ?>"<?php echo $frozen ? ' disabled' : ''; ?>>↻ Preis aktualisieren</button></form>
        <form method="POST" class="ab-inline"><input type="hidden" name="action" value="fav_suggest"><input type="hidden" name="list" value="<?php echo $lid; ?>"><input type="hidden" name="fid" value="<?php echo $fid; ?>"><button class="btn btn-sm"<?php echo $frozen || $it['blocked'] ? ' disabled' : ''; ?>>Für die Community-Datenbank vorschlagen</button></form>
        <form method="POST" class="ab-inline" data-confirm="Aus der Liste entfernen?"><input type="hidden" name="action" value="fav_delete"><input type="hidden" name="list" value="<?php echo $lid; ?>"><input type="hidden" name="fid" value="<?php echo $fid; ?>"><button class="btn btn-sm ab-danger">Entfernen</button></form>
    </div>
    <details class="ab-det"><summary>Bearbeiten: Notiz, Kategorie, Plattform, Features, Tags, Sterne</summary>
        <form method="POST" class="ab-form"><input type="hidden" name="action" value="fav_update"><input type="hidden" name="list" value="<?php echo $lid; ?>"><input type="hidden" name="fid" value="<?php echo $fid; ?>">
            <label class="ab-wide">Eigene Notiz<textarea name="note" rows="3" maxlength="1000"><?php echo e($it['note']); ?></textarea></label>
            <label>Status<?php echo $select('state', AB_STATES, (string)$it['state']); ?></label>
            <label>Plattform<?php echo $select('platform', AB_PLATFORMS, (string)$it['platform']); ?></label>
            <label>Sterne<?php echo $select('rating', ['0' => 'keine', '1' => '★', '2' => '★★', '3' => '★★★', '4' => '★★★★', '5' => '★★★★★'], (string)$it['rating']); ?></label>
            <label>Liste<?php echo $select('list_id', array_column($lists, 'name', 'id'), (string)$lid); ?></label>
            <fieldset class="ab-wide ab-checks"><legend>Kategorie</legend><?php echo $checks('categories', AB_CATS, $csv((string)$it['categories'])); ?></fieldset>
            <fieldset class="ab-wide ab-checks"><legend>Features</legend><?php echo $checks('features', $features, $csv((string)$it['features'])); ?></fieldset>
            <label class="ab-wide">Tags (mit Komma getrennt)<input type="text" name="tags" maxlength="300" value="<?php echo e(str_replace(',', ', ', (string)$it['tags'])); ?>"></label>
            <div class="ab-wide"><button class="btn">Speichern</button></div></form></details>
</article>
<?php endforeach; ?>
<?php endif; ?>

<?php elseif ($view === 'mod'):
    $queue = ab_mod_queue();
    $pvTok = (string)($_SESSION['ab_tok_db'] ?? ''); unset($_SESSION['ab_tok_db']);
    $pend = $pvTok !== '' ? ab_pending_get($uid, 'db', $pvTok) : null; $pv = $pend[1] ?? null; ?>
<section class="ab-card sz-xl"><div class="ab-row"><div><h1>Avatar-Basen: Moderation</h1><p class="ab-muted ab-m0"><?php echo count($queue); ?> Einträge zu prüfen (neue Vorschläge und gemeldete Einträge). Jede Entscheidung wird protokolliert.</p></div>
    <span class="sp"></span><a class="btn" href="avatarbasen.php">← Datenbank</a></div></section>
<?php foreach ($queue as $b): $bid = (int)$b['id']; ?>
<article class="ab-card sz-m ab-fav">
    <div class="ab-favtop"><?php echo $img($b, 'ab-img ab-img-sm'); ?><div class="ab-favinfo">
    <h3 data-no-i18n><?php echo e($b['name']); ?></h3>
    <p class="ab-muted ab-m0"><span data-no-i18n><?php echo e($b['creator_name']); ?></span> · <?php echo e($storeName((string)$b['store'])); ?> · <?php echo e(AB_STATUS[$b['status']] ?? $b['status']); ?> · <?php echo (int)$b['reports']; ?> Meldungen</p>
    <p class="ab-price"><?php echo e(ab_money($b['price_cents'], (string)$b['currency'])); ?></p>
    <?php echo $badges($b); ?>
    <p class="ab-m0"><a href="<?php echo e(safe_url((string)$b['url'])); ?>" target="_blank" rel="noopener noreferrer nofollow" data-no-i18n><?php echo e(mb_strimwidth((string)$b['url'], 0, 70, '…')); ?></a></p></div></div>
    <?php if ((string)$b['description'] !== ''): ?><p class="ab-text ab-small" data-no-i18n><?php echo e(mb_strimwidth((string)$b['description'], 0, 400, ' …')); ?></p><?php endif; ?>
    <?php foreach ($b['report_list'] as $r) echo '<p class="ab-change">' . gn_ui('flagge') . ' ' . e(AB_REPORT[$r['reason']] ?? $r['reason']) . ((string)$r['note'] !== '' ? ': <span data-no-i18n>' . e($r['note']) . '</span>' : '') . '</p>'; ?>
    <form method="POST" class="ab-form"><input type="hidden" name="action" value="mod"><input type="hidden" name="bid" value="<?php echo $bid; ?>">
        <label class="ab-wide">Notiz (optional, sichtbar für die Moderation)<input type="text" name="note" maxlength="300"></label>
        <div class="ab-wide ab-row"><button class="btn btn-gold" name="do" value="approve"<?php echo $b['blocked'] ? ' disabled' : ''; ?>>Freigeben</button><button class="btn" name="do" value="reject">Ablehnen</button><button class="btn" name="do" value="hide">Ausblenden</button><?php if ($b['reports']): ?><button class="btn" name="do" value="dismiss">Meldungen erledigt</button><?php endif; ?><button class="btn ab-danger" name="do" value="delete">Löschen</button></div></form>
    <details class="ab-det"><summary>Angaben bearbeiten</summary>
        <form method="POST" class="ab-form"><input type="hidden" name="action" value="mod_edit"><input type="hidden" name="bid" value="<?php echo $bid; ?>">
            <label>Plattform<?php echo $select('platform', AB_PLATFORMS, (string)$b['platform']); ?></label>
            <label>Performance PC<?php echo $select('perf_pc', AB_PERF, (string)$b['perf_pc'], '–'); ?></label>
            <label>Performance Quest<?php echo $select('perf_quest', AB_PERF, (string)$b['perf_quest'], '–'); ?></label>
            <label>Lizenzhinweis<input type="text" name="license_note" maxlength="200" value="<?php echo e($b['license_note']); ?>" placeholder="z. B. nur persönlich, kein Reupload"></label>
            <fieldset class="ab-wide ab-checks"><legend>Kategorie</legend><?php echo $checks('categories', AB_CATS, $csv((string)$b['categories'])); ?></fieldset>
            <fieldset class="ab-wide ab-checks"><legend>Features</legend><?php echo $checks('features', $features, $csv((string)$b['features'])); ?></fieldset>
            <label class="ab-wide">Tags<input type="text" name="tags" maxlength="300" value="<?php echo e(str_replace(',', ', ', (string)$b['tags'])); ?>"></label>
            <div class="ab-wide"><button class="btn">Speichern</button></div></form></details>
</article>
<?php endforeach; ?>
<section class="ab-card sz-xl"><h2>⇅ JSON-Import / -Export der Community-Datenbank</h2>
    <p><a class="btn" href="avatarbasen.php?export=db">Freigegebene Einträge exportieren (<?php echo e(AB_DB_FORMAT); ?>)</a> <span class="ab-muted">Format: docs/avatarbasen-json.md</span></p>
    <form method="POST" enctype="multipart/form-data" class="ab-form"><input type="hidden" name="action" value="db_import">
        <label class="ab-wide">JSON-Datei (max. 2 MB)<input type="file" name="file" accept="application/json,.json"></label>
        <label class="ab-wide">… oder JSON einfügen<textarea name="json" rows="5" spellcheck="false"></textarea></label>
        <div class="ab-wide"><button class="btn">Trockenlauf / Vorschau</button></div></form>
    <?php if ($pv): ?><div class="ab-preview" role="status"><h3>Vorschau: <?php echo (int)$pv['new']; ?> neue Einträge, <?php echo count($pv['skipped']); ?> übersprungen</h3><ul>
        <?php foreach (array_slice($pv['names'], 0, 20) as $nm) echo '<li data-no-i18n>' . e($nm) . '</li>'; foreach (array_slice($pv['skipped'], 0, 20) as $s) echo '<li class="ab-bad">' . gn_ui('kreuz') . ' ' . e($s) . '</li>'; ?></ul>
        <?php if ($pv['new']): ?><form method="POST"><input type="hidden" name="action" value="db_import"><input type="hidden" name="confirm" value="1"><input type="hidden" name="tok" value="<?php echo e($pvTok); ?>"><button class="btn btn-gold">Jetzt importieren</button></form><?php endif; ?></div><?php endif; ?>
    <h3>Letzte Importe</h3><ul class="ab-imports"><?php $st = ab_db()->query("SELECT * FROM ab_imports WHERE kind = 'db' ORDER BY id DESC LIMIT 10"); foreach ($st->fetchAll() as $im): ?><li>#<?php echo (int)$im['id']; ?> · <?php echo e(date('d.m.Y H:i', (int)$im['ts'])); ?> · <?php echo (int)$im['n_new']; ?> neu
        <?php if (!$im['undone']): ?><form method="POST" class="ab-inline" data-confirm="Import rückgängig machen? Alle damit angelegten Einträge werden gelöscht."><input type="hidden" name="action" value="db_import_undo"><input type="hidden" name="iid" value="<?php echo (int)$im['id']; ?>"><button class="btn btn-sm">↶ Rückgängig</button></form><?php else: ?><span class="ab-muted">rückgängig gemacht</span><?php endif; ?></li><?php endforeach; ?></ul>
</section>
<?php endif; ?>
</div>
</main>
</body></html>
