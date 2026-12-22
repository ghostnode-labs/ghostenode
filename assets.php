<?php
/**
 * 📦 Asset-Sammlung (9.3): Creator listen Assets (Avatare, Welten, Modelle, Texturen, Shader, Audio …) mit Link zum Download/Shop
 * und PFLICHT-Lizenzangabe. Die Webseite hostet keine großen Dateien – nur ein kleines Vorschaubild (neu kodiert, ohne Metadaten).
 *   assets.php                       Liste mit Filter nach Lizenz, Kategorie und Suche (GET: licence, cat, q, author)
 *   assets.php?img=<id>              Vorschaubild (nur freigegebene Assets; Eigentümer/Prüfer auch wartende)
 *   assets.php?go=<id>               weiter zum Download/Shop des Assets (zählt Klicks)
 *   POST assets.php?api=save|delete  (angemeldet, gleiche Herkunft) eintragen/ändern/löschen
 * Logik und Tabellen: inc/modules/market2.php (mkt_assets). Prüfen/Meldungen: Admin → 🧩 Marktplatz (Recht market.manage).
 */
require_once __DIR__ . '/inc/modules/market2.php';
auth_require_setup();
$me = current_user();
$manage = $me && can('market.manage');

if (isset($_GET['img'])) {
    $a = mkt_asset((int)$_GET['img']);
    $ok = $a && $a['preview'] !== '' && (mkt_asset_public($a) || ($me && ($a['owner'] === (int)$me['id'] || $manage)));
    $f = $ok ? mkt_asset_dir() . '/' . basename($a['preview']) : '';
    if (!$ok || !is_file($f)) { http_response_code(404); exit('Nicht gefunden.'); }
    header('Content-Type: ' . (str_ends_with($f, '.png') ? 'image/png' : 'image/jpeg'));
    header('Content-Length: ' . filesize($f));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=86400');
    header("Content-Security-Policy: default-src 'none'");
    readfile($f);
    exit;
}
if (isset($_GET['go'])) {
    $a = mkt_asset((int)$_GET['go']);
    if (!$a || !mkt_asset_public($a)) { http_response_code(404); exit('Nicht gefunden.'); }
    if (!nw_rate_over('mkt-go|' . client_ip(), 60)) mkt_db()->prepare('UPDATE mkt_assets SET clicks = clicks + 1 WHERE id = ?')->execute([$a['id']]);
    header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen „Origin: null“ → guard_post lehnt ab; nach außen geht weiterhin nichts
    header('Location: ' . $a['url'], true, 302);
    exit;
}
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $out = function ($d, int $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new InvalidArgumentException('Nur per POST.');
        if (!is_logged_in()) throw new InvalidArgumentException('Bitte anmelden.');
        if (!same_origin_request()) throw new InvalidArgumentException('Anfrage abgelehnt (fremde Herkunft).');
        switch ((string)$_GET['api']) {
            case 'save':
                $img = null;
                $f = $_FILES['preview'] ?? null;
                if (is_array($f) && ($f['error'] ?? 4) !== UPLOAD_ERR_NO_FILE) {
                    if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) throw new InvalidArgumentException('Vorschaubild konnte nicht hochgeladen werden (max. 500 KB).');
                    if ((int)$f['size'] > MKT_ASSET_IMG_MAX) throw new InvalidArgumentException('Vorschaubild zu groß (max. 500 KB).');
                    $img = (string)file_get_contents((string)$f['tmp_name']);
                }
                $r = mkt_asset_save($me, $_POST, $img);
                $out(['msg' => $r['status'] === 'approved' ? 'Asset ist veröffentlicht.' : 'Asset ist eingetragen und wartet auf Prüfung.', 'id' => $r['id']]);
            case 'free': mkt_asset_make_free($me, (int)($_POST['id'] ?? 0)); $out(['msg' => 'Als kostenloser Eintrag weitergeführt.']);
            case 'delete': mkt_asset_delete((int)($_POST['id'] ?? 0), $me); $out(['msg' => 'Gelöscht.']);
            case 'rate':
                $r = mkt_rate($me, 'asset', (string)(int)($_POST['ref'] ?? 0), (int)($_POST['stars'] ?? 0));
                $out(['msg' => 'Danke für deine Bewertung!', 'rating' => $r]);
            case 'report':
                mkt_report($me, 'asset', (string)(int)($_POST['ref'] ?? 0), (string)($_POST['reason'] ?? ''), (string)($_POST['detail'] ?? ''));
                $out(['msg' => 'Danke – die Meldung ist bei der Moderation.']);
        }
        throw new InvalidArgumentException('Unbekannte Aktion.');
    } catch (Throwable $e) {
        if (!($e instanceof InvalidArgumentException)) error_log('Asset-Sammlung: ' . $e->getMessage());
        $out(['error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Interner Fehler.'], $e instanceof InvalidArgumentException ? 400 : 500);
    }
}

$cfg = mkt_cfg();
$lic = isset(MKT_LICENCES[$_GET['licence'] ?? '']) ? (string)$_GET['licence'] : '';
$cat = isset(MKT_ASSET_CATS[$_GET['cat'] ?? '']) ? (string)$_GET['cat'] : '';
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
$authorId = max(0, (int)($_GET['author'] ?? 0));
$list = mkt_assets(['licence' => $lic, 'category' => $cat, 'q' => $q, 'owner' => $authorId]);
$author = $authorId ? mkt_author($authorId) : null;
$rat = mkt_ratings_all()['asset'] ?? [];
$myStars = $me ? (mkt_my_ratings((int)$me['id'])['asset'] ?? []) : [];
$mine = $me ? mkt_assets(['status' => '', 'owner' => (int)$me['id'], 'with_hidden' => true]) : [];
$edit = null;
if ($me && isset($_GET['edit'])) { $edit = mkt_asset((int)$_GET['edit']); if ($edit && $edit['owner'] !== (int)$me['id'] && !$manage) $edit = null; }
$v = fn(string $k, string $d = '') => e((string)($edit[$k] ?? $d));
$host = fn(string $u) => preg_replace('/^www\./', '', strtolower((string)parse_url($u, PHP_URL_HOST)));
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>ASSET-SAMMLUNG · GHOST NODE</title>
<meta name="description" content="Assets für VRChat-Creator – Avatare, Welten, Modelle, Texturen, Shader, Audio – mit klarer Lizenz-Angabe und Link zum Download oder Shop.">
<?php echo emoji_favicon('assets'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.as-wrap { padding-top: 20px; padding-bottom: 60px; }
.as-eyebrow { color: var(--accent-cyan); font-size: .75rem; letter-spacing: 3px; font-weight: 700; }
.as-wrap h1 { margin: 6px 0; font-size: clamp(1.5rem, 3vw, 2.2rem); letter-spacing: 2px; }
.as-lead { color: var(--text-muted); max-width: 80ch; line-height: 1.55; margin: 6px 0 14px; }
.as-filter { display: flex; gap: 8px; flex-wrap: wrap; margin: 0 0 16px; align-items: center; }
.as-filter input { flex: 1 1 240px; width: auto; } .as-filter select { flex: 0 1 220px; width: auto; }
.as-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.as-grid > .sz-s { grid-column: span 1; } .as-grid > .sz-m { grid-column: span 2; } .as-grid > .sz-l { grid-column: span 3; } .as-grid > .sz-xl { grid-column: 1 / -1; }
@media (max-width: 1100px) { .as-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .as-grid > .sz-l, .as-grid > .sz-xl, .as-grid > .sz-m { grid-column: 1 / -1; } }
@media (max-width: 640px) { .as-grid { grid-template-columns: minmax(0, 1fr); } .as-grid > [class*="sz-"] { grid-column: 1 / -1; } }
.as-card { min-width: 0; margin: 0; background: var(--panel-bg); border: 1px solid var(--border-color); border-radius: 10px; padding: 16px; display: flex; flex-direction: column; gap: 9px; }
.as-card:hover, .as-card:focus-within { border-color: rgba(56, 213, 230, .55); }
.as-card h3 { margin: 0; font-size: 1.02rem; overflow-wrap: anywhere; }
.as-card h2 { margin: 0 0 4px; font-size: 1rem; letter-spacing: 1px; color: var(--accent-cyan); }
.as-card p { margin: 0; color: #c3ccd8; font-size: .88rem; line-height: 1.5; overflow-wrap: anywhere; }
.as-card a { color: var(--accent-cyan); }
.as-img { width: 100%; height: auto; flex: none; aspect-ratio: 16 / 10; object-fit: cover; border-radius: 6px; background: rgba(0, 0, 0, .3); display: block; }
.as-noimg { width: 100%; flex: none; aspect-ratio: 16 / 10; border-radius: 6px; background: rgba(255, 255, 255, .04); display: flex; align-items: center; justify-content: center; font-size: 2.4rem; }
.as-sub { color: var(--text-muted); font-size: .8rem; line-height: 1.45; }
.as-lic { border: 1px solid #4ade80; border-radius: 8px; padding: 8px 10px; font-size: .8rem; line-height: 1.45; color: #c3ccd8; }
.as-lic b { color: #4ade80; }
.as-lic.nc, .as-lic.own { border-color: var(--accent-gold); } .as-lic.nc b, .as-lic.own b { color: var(--accent-gold); }
.as-lic.view { border-color: #ff8a8a; } .as-lic.view b { color: #ff8a8a; }
.as-lic pre { white-space: pre-wrap; font-family: inherit; margin: 6px 0 0; max-height: 200px; overflow: auto; }
.as-lic summary { cursor: pointer; color: var(--accent-cyan); display: flex; align-items: center; }
.as-meta { display: flex; gap: 10px; flex-wrap: wrap; font-size: .78rem; color: var(--text-muted); align-items: center; }
.as-stars { color: var(--accent-gold); }
.as-actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: auto; }
.as-actions .btn { padding: 7px 12px; font-size: .75rem; letter-spacing: 1px; }
.as-chip { font-size: .75rem; padding: 2px 8px; border: 1px solid var(--border-color); color: #c3ccd8; border-radius: 999px; }
.as-chips { display: flex; gap: 5px; flex-wrap: wrap; }
.as-more summary { cursor: pointer; color: var(--accent-cyan); font-size: .82rem; display: flex; align-items: center; }
.as-rate { display: flex; gap: 4px; flex-wrap: wrap; margin-top: 6px; }
.as-rate button { min-width: 32px; min-height: 32px; background: transparent; border: 1px solid var(--border-color); color: var(--accent-gold); cursor: pointer; font-size: 1rem; border-radius: 6px; }
.as-rate button[aria-pressed="true"] { background: rgba(243, 194, 98, .16); border-color: var(--accent-gold); }
.as-report { display: grid; gap: 6px; margin-top: 8px; }
.as-report select, .as-report input { font-size: .82rem; padding: 7px 10px; }
.as-form { display: grid; gap: 10px; }
.as-form label { font-size: .82rem; color: #c3ccd8; display: grid; gap: 4px; }
.as-form .row { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px; }
.as-note { color: var(--text-muted); font-size: .82rem; line-height: 1.5; margin: 0; }
.as-sec { margin: 34px 0 12px; font-size: 1rem; letter-spacing: 2px; color: var(--accent-cyan); border-bottom: 1px solid var(--border-color); padding-bottom: 6px; }
.as-tbl { width: 100%; border-collapse: collapse; font-size: .85rem; }
.as-tbl td, .as-tbl th { border-bottom: 1px solid var(--border-color); padding: 8px; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
.as-tbl th { color: var(--text-muted); font-size: .78rem; text-transform: uppercase; letter-spacing: 1px; }
@media (max-width: 640px) { .as-tbl thead { display: none; } .as-tbl tr, .as-tbl td { display: block; } .as-tbl tr { border-bottom: 1px solid var(--border-color); padding: 6px 0; } .as-tbl td { border: 0; padding: 3px 0; } }
.as-empty { color: var(--text-muted); grid-column: 1 / -1; }
.as-toast { position: fixed; bottom: 18px; left: 50%; transform: translateX(-50%); background: #0a1018; border: 1px solid var(--accent-cyan); color: var(--text-main); padding: 10px 16px; z-index: 50; border-radius: 8px; max-width: min(90vw, 560px); }
.as-licbox[hidden] { display: none; }
.as-author { border: 1px solid var(--accent-gold); border-radius: 10px; padding: 12px 16px; margin: 0 0 14px; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }
</style>
</head>
<body>
<?php auth_corner(); ?>
<main class="wrapper as-wrap" id="main">
    <div class="nav-bar"><a href="market.php" class="nav-back">&larr; ZUM MARKTPLATZ</a><div class="nav-tabs"><a href="market.php" class="nav-tab">Marktplatz</a><a href="dev.php" class="nav-tab">Entwickler</a><?php if ($manage): ?><a href="admin.php?tab=market" class="nav-tab">Prüfung</a><?php endif; ?></div></div>
    <header>
        <div class="as-eyebrow">CREATOR // ASSET-SAMMLUNG</div>
        <h1>Asset-Sammlung</h1>
        <p class="as-lead">Assets von Creatorn für Creator – mit klarer Lizenz auf jeder Karte. GhostNode verlinkt nur: Download oder Kauf läuft beim Anbieter. Bitte lies die Lizenz, bevor du ein Asset nutzt, und prüfe sie beim Anbieter – maßgeblich ist, was dort steht.</p>
    </header>
    <?php if ($author): ?><div class="as-author"><b>Assets von <?= e($author['name'] !== '' ? $author['name'] : 'Unbekannt') ?></b><?php if ($author['profile'] !== ''): ?> <a class="btn btn-sm" href="<?= e($author['profile']) ?>">Profil ansehen</a><?php endif; ?> <a class="btn btn-sm" href="market.php?author=<?= (int)$authorId ?>">Im Marktplatz</a> <a class="btn btn-sm" href="assets.php">Alle Assets</a></div><?php endif; ?>
    <?php if (!$cfg['assets_on']): ?><p class="as-note">Die Asset-Sammlung ist gerade ausgeschaltet.</p><?php endif; ?>

    <form class="as-filter" method="get" action="assets.php" role="search">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Assets durchsuchen …" aria-label="Assets durchsuchen">
        <select name="licence" aria-label="Lizenz" data-auto><option value="">Alle Lizenzen</option><?php foreach (MKT_LICENCES as $k => [$l]): ?><option value="<?= e($k) ?>"<?= $lic === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select name="cat" aria-label="Kategorie" data-auto><option value="">Alle Kategorien</option><?php foreach (MKT_ASSET_CATS as $k => $l): ?><option value="<?= e($k) ?>"<?= $cat === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <?php if ($authorId): ?><input type="hidden" name="author" value="<?= (int)$authorId ?>"><?php endif; ?>
        <button class="btn">Filtern</button>
    </form>

    <div class="as-grid">
    <?php if (!$list): ?><p class="as-empty">Keine Assets gefunden.<?= $me && $cfg['assets_on'] ? ' Trag unten das erste ein!' : '' ?></p><?php endif; ?>
    <?php foreach ($list as $a): [$ln, $lt, $lu] = MKT_LICENCES[$a['licence']] ?? MKT_LICENCES['view-only']; $r = $rat[(string)$a['id']] ?? [0, 0]; $own = $me && $a['owner'] === (int)$me['id'];
        $lcls = $a['licence'] === 'view-only' ? 'view' : ($a['licence'] === 'own' ? 'own' : ($a['licence'] === 'cc-by-nc-4.0' ? 'nc' : '')); $au = mkt_author($a['owner']); ?>
        <article class="as-card sz-s" id="asset-<?= (int)$a['id'] ?>">
            <?php if ($a['preview'] !== ''): ?><img class="as-img" src="assets.php?img=<?= (int)$a['id'] ?>&amp;v=<?= (int)$a['updated'] ?>" alt="Vorschau: <?= e($a['title']) ?>" loading="lazy" width="640" height="400"><?php else: ?><div class="as-noimg" aria-hidden="true"><?= e(mb_substr(MKT_ASSET_CATS[$a['category']] ?? '📦', 0, 1)) ?></div><?php endif; ?>
            <h3><?= e($a['title']) ?></h3>
            <div class="as-sub"><?= e(MKT_ASSET_CATS[$a['category']] ?? '') ?> · von <a href="assets.php?author=<?= (int)$a['owner'] ?>"><?= e($a['author'] !== '' ? $a['author'] : ($au['name'] !== '' ? $au['name'] : 'Unbekannt')) ?></a></div>
            <?php if ($a['description'] !== ''): ?><p><?= nl2br(e($a['description'])) ?></p><?php endif; ?>
            <div class="as-lic <?= $lcls ?>" role="note" aria-label="Lizenz"><b>Lizenz: <?= e($ln) ?></b><br><?= e($lt) ?>
                <?php if ($lu !== ''): ?><br><a href="<?= e($lu) ?>" target="_blank" rel="noopener">Lizenztext lesen ↗</a><?php endif; ?>
                <?php if ($a['licence'] === 'own' && $a['licence_text'] !== ''): ?><details><summary>Bedingungen der Urheberin/des Urhebers</summary><pre><?= e($a['licence_text']) ?></pre></details><?php endif; ?></div>
            <?php if ($a['tags']): ?><div class="as-chips"><?php foreach ($a['tags'] as $t): ?><a class="as-chip" href="assets.php?q=<?= e(rawurlencode($t)) ?>">#<?= e($t) ?></a><?php endforeach; ?></div><?php endif; ?>
            <div class="as-meta"><?= $r[1] ? '<span class="as-stars" title="' . e(str_replace('.', ',', (string)$r[0])) . ' von 5">★ ' . e(str_replace('.', ',', (string)$r[0])) . ' (' . (int)$r[1] . ')</span>' : '<span>noch keine Bewertung</span>' ?><span>↗ <?= (int)$a['clicks'] ?></span><span><?= gn_ui('kalender') ?> <?= date('d.m.Y', $a['updated']) ?></span><span><?= gn_ui('link') ?> <?= e($host($a['url'])) ?></span></div>
            <div class="as-actions"><a class="btn" href="assets.php?go=<?= (int)$a['id'] ?>" target="_blank" rel="noopener nofollow ugc">↗ Zum Download / Shop</a><?php if ($own || $manage): ?><a class="btn" href="assets.php?edit=<?= (int)$a['id'] ?>#eintragen">Bearbeiten</a><?php endif; ?></div>
            <?php if ($me && !$own): $ms = (int)($myStars[(string)$a['id']] ?? 0); ?>
            <details class="as-more"><summary>★ Bewerten · ⚑ Melden</summary>
                <div class="as-rate" role="group" aria-label="Bewerten"><?php for ($s = 1; $s <= 5; $s++): ?><button type="button" data-rate="<?= $s ?>" data-ref="<?= (int)$a['id'] ?>" aria-pressed="<?= $ms === $s ? 'true' : 'false' ?>" aria-label="<?= $s ?> von 5 Sternen"><?= $s <= $ms ? '★' : '☆' ?></button><?php endfor; ?></div>
                <form class="as-report" data-ref="<?= (int)$a['id'] ?>">
                    <select name="reason" aria-label="Grund der Meldung" required><option value="">Grund wählen …</option><?php foreach (MKT_REPORT_REASONS as $rk => $rl): ?><option value="<?= e($rk) ?>"><?= e($rl) ?></option><?php endforeach; ?></select>
                    <input name="detail" maxlength="1000" placeholder="Was ist los? (optional)" aria-label="Details zur Meldung">
                    <button class="btn btn-sm btn-danger">⚑ Melden</button>
                </form>
            </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    </div>

    <?php if ($me && $cfg['assets_on']): ?>
    <h2 class="as-sec" id="eintragen"><?= $edit ? 'Asset bearbeiten' : '＋ Asset eintragen' ?></h2>
    <div class="as-grid">
        <section class="as-card sz-l">
            <form class="as-form" id="asForm" enctype="multipart/form-data">
                <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>
                <div class="row">
                    <label>Titel * <input name="title" maxlength="80" required value="<?= $v('title') ?>"></label>
                    <label>Kategorie * <select name="category" required><option value="">bitte wählen …</option><?php foreach (MKT_ASSET_CATS as $k => $l): ?><option value="<?= e($k) ?>"<?= ($edit['category'] ?? '') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
                </div>
                <label>Link zum Download oder Shop (https) * <input name="url" type="url" maxlength="300" required placeholder="https://…" value="<?= $v('url') ?>"></label>
                <label>Beschreibung <textarea name="description" rows="4" maxlength="1000"><?= $v('description') ?></textarea></label>
                <div class="row">
                    <label>Lizenz * <select name="licence" id="asLic" required><option value="">bitte wählen …</option><?php foreach (MKT_LICENCES as $k => [$l]): ?><option value="<?= e($k) ?>"<?= ($edit['licence'] ?? '') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
                    <label>Urheber/in (wie genannt werden soll) <input name="author" maxlength="60" value="<?= $v('author') ?>"></label>
                    <label>Tags <input name="tags" maxlength="200" placeholder="z. B. lowpoly, quest" value="<?= e(implode(', ', $edit['tags'] ?? [])) ?>"></label>
                </div>
                <?php $canSell = $me && (can('market.sell') || $manage); ?>
                <?php if ($canSell): ?><label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="for_sale" value="1"<?= !empty($edit['for_sale']) ? ' checked' : '' ?>> Verkaufs-Angebot (der Link führt zu einem bezahlten Produkt / Shop)</label><?php endif; ?>
                <p class="as-note" id="asLicHint" aria-live="polite"></p>
                <label class="as-licbox" id="asLicText"<?= ($edit['licence'] ?? '') === 'own' ? '' : ' hidden' ?>>Deine Lizenzbedingungen * <textarea name="licence_text" rows="5" maxlength="4000"><?= $v('licence_text') ?></textarea></label>
                <label>Vorschaubild (optional, PNG/JPG/WebP/GIF, max. 500 KB – wird verkleinert) <input type="file" name="preview" accept="image/png,image/jpeg,image/webp,image/gif"></label>
                <?php if ($edit && $edit['preview'] !== ''): ?><label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="remove_img" value="1"> Vorschaubild entfernen</label><?php endif; ?>
                <p class="as-note">Nur eigene Assets oder solche, die du teilen darfst. Keine 18+-Inhalte. <?= $manage || !$cfg['assets_review'] ? 'Dein Eintrag erscheint sofort.' : 'Neue und geänderte Einträge erscheinen nach der Prüfung.' ?></p>
                <div class="as-actions"><button class="btn btn-gold"><?= $edit ? 'Speichern' : 'Eintragen' ?></button><?php if ($edit): ?><a class="btn" href="assets.php">Abbrechen</a><?php endif; ?></div>
            </form>
        </section>
        <section class="as-card sz-s">
            <h2>Lizenzen kurz erklärt</h2>
            <?php foreach (MKT_LICENCES as $k => [$l, $t, $u]): ?><p><b><?= e($l) ?>:</b> <?= e($t) ?><?php if ($u !== ''): ?> <a href="<?= e($u) ?>" target="_blank" rel="noopener">↗</a><?php endif; ?></p><?php endforeach; ?>
            <p class="as-note">Keine Rechtsberatung – im Zweifel gilt der Lizenztext beim Anbieter.</p>
        </section>
        <?php if ($mine || ($me && !$canSell)): ?>
        <section class="as-card sz-xl">
            <h2>Meine Assets</h2>
            <?php if ($me): require_once __DIR__ . '/inc/modules/marktverkauf.php'; ?><p class="as-note"><?= e(msl_hint((int)$me['id'], (bool)$canSell)) ?></p><?php endif; ?>
            <table class="as-tbl"><thead><tr><th>Asset</th><th>Lizenz</th><th>Status</th><th></th></tr></thead><tbody>
            <?php foreach ($mine as $a): ?>
                <tr><td><?= e($a['title']) ?></td><td><?= e(MKT_LICENCES[$a['licence']][0] ?? $a['licence']) ?></td><td><?= e(MKT_STATUS[$a['status']] ?? $a['status']) ?><?= $a['for_sale'] ? ' · Verkauf' : '' ?><?= $a['sell_hidden'] ? '<br><small class="muted">ausgeblendet – das Verkaufsrecht fehlt gerade; nichts ist gelöscht, es kommt mit dem Recht zurück.</small>' : '' ?><?= $a['note'] !== '' ? '<br><small class="muted">' . e($a['note']) . '</small>' : '' ?></td>
                    <td><a class="btn btn-sm" href="assets.php?edit=<?= (int)$a['id'] ?>#eintragen" title="Bearbeiten" aria-label="Bearbeiten"><?= gn_ui('bearbeiten') ?></a> <?php if ($a['for_sale'] && !$canSell): ?><button type="button" class="btn btn-sm" data-free="<?= (int)$a['id'] ?>">Als kostenlos weiterführen</button> <?php endif; ?><button type="button" class="btn btn-sm btn-danger" data-del="<?= (int)$a['id'] ?>" aria-label="<?= e($a['title']) ?> löschen">Löschen</button></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </section>
        <?php endif; ?>
    </div>
    <?php elseif (!$me): ?><p class="as-note" style="margin-top:30px">Eigene Assets eintragen, bewerten oder melden? <a href="admin.php?next=assets.php">Anmelden</a>.</p><?php endif; ?>
</main>
<script>
(() => {
    const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
    const toast = m => { const t = document.createElement('div'); t.className = 'as-toast'; t.setAttribute('role', 'status'); t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 4000); };
    const post = (act, fd) => fetch('assets.php?api=' + act, { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json()).then(d => { if (d.error) throw new Error(d.error); return d; });
    $$('select[data-auto]').forEach(s => s.addEventListener('change', () => s.form.submit()));
    const HINTS = <?= json_encode(array_map(fn($l) => $l[1], MKT_LICENCES), JSON_UNESCAPED_UNICODE) ?>;
    const lic = $('#asLic');
    if (lic) { const upd = () => { $('#asLicText').hidden = lic.value !== 'own'; $('#asLicHint').textContent = HINTS[lic.value] || ''; }; lic.addEventListener('change', upd); upd(); }
    const f = $('#asForm');
    if (f) f.addEventListener('submit', e => { e.preventDefault(); const b = f.querySelector('.btn-gold'); b.disabled = true;
        post('save', new FormData(f)).then(d => { toast(d.msg); setTimeout(() => { location.href = 'assets.php#asset-' + d.id; location.reload(); }, 1200); }).catch(er => toast('' + er.message)).finally(() => { b.disabled = false; }); });
    document.addEventListener('click', e => {
        const r = e.target.closest('[data-rate]'), d = e.target.closest('[data-del]'), fr = e.target.closest('[data-free]');
        if (fr) { if (!confirm('Das Angebot wird ein kostenloser Eintrag ohne Verkauf und ist danach wieder sichtbar. Fortfahren?')) return; const fd = new FormData(); fd.append('id', fr.dataset.free); post('free', fd).then(x => { toast(x.msg); setTimeout(() => location.reload(), 800); }).catch(er => toast('' + er.message)); return; }
        if (r) { const fd = new FormData(); fd.append('ref', r.dataset.ref); fd.append('stars', r.dataset.rate);
            post('rate', fd).then(x => { toast(x.msg); $$('[data-rate]', r.parentElement).forEach(b => { const s = +b.dataset.rate; b.textContent = s <= +r.dataset.rate ? '★' : '☆'; b.setAttribute('aria-pressed', s === +r.dataset.rate ? 'true' : 'false'); }); }).catch(er => toast('' + er.message)); }
        if (d) { if (!confirm('Asset wirklich löschen?')) return; const fd = new FormData(); fd.append('id', d.dataset.del); post('delete', fd).then(x => { toast(x.msg); setTimeout(() => location.reload(), 800); }).catch(er => toast('' + er.message)); }
    });
    $$('.as-report').forEach(fm => fm.addEventListener('submit', e => { e.preventDefault(); const fd = new FormData(fm); fd.append('ref', fm.dataset.ref);
        post('report', fd).then(x => { toast(x.msg); fm.reset(); fm.closest('details').open = false; }).catch(er => toast('' + er.message)); }));
})();
</script>
</body>
</html>
