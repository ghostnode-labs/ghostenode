<?php
declare(strict_types=1);
/**
 * 9.4 Hilfe-Wiki: Hilfe-Artikel in Deutsch, Englisch, Französisch und Japanisch (Rückfall auf andere Sprachen mit Hinweis).
 * <title>Hilfe-Wiki</title>
 *   hilfe.php                      Anleitungen, Übersicht nach Kategorien, Suche
 *   hilfe.php?seite=<name>         Mitglieder-Anleitung auf Deutsch
 *   hilfe.php?q=…                  Suche (alle Wörter)
 *   hilfe.php?a=<kennung>&l=de|en|fr|ja   Artikel; ?l= wählt die Sprache (sonst Browser-Sprache, nichts wird gespeichert)
 * Bearbeiten: Admin → 📚 Hilfe-Wiki (Recht help.edit). Logik, Markdown und Import: inc/modules/hilfe.php.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/hilfe.php';

$lang = hw_pick_lang(isset($_GET['l']) ? (string)$_GET['l'] : null, (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
$detail = isset($_GET['seite']);
$q = !$detail && is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$slug = !$detail && is_string($_GET['a'] ?? null) ? hw_slug($_GET['a']) : '';
$guides = $slug === '' && $q === '' ? hw_guides() : [];
$guide = is_string($_GET['seite'] ?? null) ? ($guides[$_GET['seite']] ?? null) : null;
// 🔞 Anleitung mit gekennzeichnetem 18+-Block: Block nur für Personen, die das zentrale 18+-Tor bestehen (botsso_verified18 → v18_allowed:
// Verified 18+ auch manuell, NSFW an, kein Not-Aus, kein Ein-Klick-Privat). Nie in einem geteilten Zwischenspeicher (no-store) – der Kopf steht
// bei JEDER Anleitung, damit er nicht verrät, welche einen 18+-Block hat. Während „Ansicht als Rolle“ nie (wie das Ghost18-Tor).
$guideHtml = '';
if ($detail) { header('Cache-Control: private, no-store'); header('Vary: Cookie'); }
if ($guide) {
    $adult = false;
    if (!empty($guide['has18'])) {
        $adult = hw18_viewer_ok(current_user());
    }
    $guideHtml = hw_md_guide($adult ? (hw_guide_raw((string)$_GET['seite']) ?? '') : $guide['body'], $adult);
}
$canEdit = function_exists('can') && can('help.edit');
$cats = hw_cats($lang);
$art = $slug !== '' ? hw_get($slug, $lang, $canEdit) : null;
$known = $art ? hw_known($lang) : [];
$results = $q !== '' && !$art ? hw_search($q, $lang) : null;
$all = ($detail || $art || $results !== null) ? [] : hw_list($lang);
$self = fn(array $p = []) => 'hilfe.php' . ($p ? '?' . http_build_query($p + ['l' => $lang]) : '?l=' . $lang);
if (($detail && !$guide) || ($slug !== '' && !$art)) http_response_code(404);
$title = $guide['title'] ?? $art['text']['title'] ?? 'Hilfe-Wiki';
?><!doctype html><html lang="<?php echo e($art ? $art['lang'] : $lang); ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo e($title); ?> · Hilfe-Wiki · GhostNode</title>
<meta name="description" content="<?php echo e($guide['summary'] ?? ($art ? ($art['text']['summary'] ?: 'Hilfe-Artikel') : 'Hilfe zu VRC Nexus und GhostNode – mehrsprachig, mit Suche und Kategorien.')); ?>">
<?php echo emoji_favicon('hilfe'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.hw{padding:0;display:block}
.hw-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.hw-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.hw-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.hw-grid{grid-template-columns:minmax(0,1fr)}}
.hw-grid>.sz-s{grid-column:span 1}.hw-grid>.sz-m{grid-column:span 2}.hw-grid>.sz-l{grid-column:span 3}.hw-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.hw-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.hw-grid>*{grid-column:1 / -1 !important}}
.hw-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
a.hw-card{display:block;color:inherit;text-decoration:none;overflow-wrap:anywhere}
a.hw-card:hover,a.hw-card:focus-visible{border-color:var(--accent-cyan)}
.hw-card h1{margin:0 0 6px;font-size:1.5rem;overflow-wrap:anywhere}.hw-card h2.hw-ct{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px}
.hw-card .btn{min-height:28px;display:inline-flex;align-items:center;box-sizing:border-box}
.hw-muted{color:var(--text-muted);font-size:.85rem}
.hw-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}.hw-row .sp{flex:1}
.hw-lang{display:flex;flex-wrap:wrap;gap:6px}.hw-lang a{display:inline-flex;align-items:center;min-height:32px;padding:0 12px;border:1px solid var(--border-color);border-radius:6px;text-decoration:none;color:var(--text-muted)}
.hw-lang a[aria-current=true]{border-color:var(--accent-cyan);color:var(--accent-cyan)}.hw-lang a.off{border-style:dashed}
.hw-search{display:flex;gap:8px;flex-wrap:wrap}.hw-search input[type=search]{flex:1 1 220px;min-height:36px;box-sizing:border-box}
.hw-list{list-style:none;margin:0;padding:0;display:grid;gap:8px}
.hw-list a{display:block;padding:8px 10px;border:1px solid var(--border-color);border-radius:6px;text-decoration:none;min-height:28px}
.hw-list a:hover,.hw-list a:focus-visible{border-color:var(--accent-cyan)}.hw-list b{display:block}.hw-list span{color:var(--text-muted);font-size:.85rem}
.hw-body{line-height:1.65;overflow-wrap:anywhere}.hw-body h2,.hw-body h3,.hw-body h4{color:var(--accent-gold);margin:1.4em 0 .4em}.hw-body p{margin:.6em 0}
.hw-body pre{overflow-x:auto;padding:10px 12px;border:1px solid var(--border-color);border-radius:6px;background:rgba(0,0,0,.18)}.hw-body code{font-family:var(--font-mono,monospace);font-size:.9em}
.hw-body blockquote{margin:.8em 0;padding:4px 0 4px 12px;border-left:3px solid var(--accent-cyan);color:var(--text-muted)}
.hw-body a{color:var(--accent-cyan)}.hw-body a.hw-missing{color:var(--text-muted);text-decoration:line-through}
.hw-note{border:1px dashed var(--accent-gold);padding:10px 12px;margin:10px 0;font-size:.9rem}
.hw-body .hw-18{border:2px solid var(--accent-red);border-radius:8px;padding:2px 16px 10px;margin:1.2em 0}.hw-body .hw-18 .hw-18-h{color:var(--accent-red);margin:.7em 0 .4em}
.hw-toc{list-style:none;margin:0;padding:0;font-size:.9rem;display:grid;gap:4px}
</style></head><body class="hw">
<main class="wrapper hw-wrap" id="main">
<div class="hw-grid nx-masonry">
<section class="hw-card sz-xl">
    <div class="hw-row"><div><h1><a href="<?php echo e($self()); ?>" style="color:inherit;text-decoration:none">Hilfe-Wiki</a></h1>
    <p class="hw-muted" style="margin:0">Anleitungen zu VRC Nexus und GhostNode – in Deutsch, Englisch, Français und 日本語. Fehlt ein Artikel in deiner Sprache, zeigen wir die nächste Fassung und sagen es dazu.</p></div>
    <span class="sp"></span>
    <?php if (!$detail): ?><nav class="hw-lang" aria-label="Sprache" data-no-i18n><?php foreach (HW_LANGS as $k => $name) {
        $has = !$art || in_array($k, $art['langs'], true);
        $href = $art ? $self(['a' => $art['article']['slug']] ) : $self($q !== '' ? ['q' => $q] : []);
        $href = preg_replace('/([?&])l=[a-z]{2}/', '${1}l=' . $k, $href);
        echo '<a href="' . e($href) . '" lang="' . $k . '" hreflang="' . $k . '"' . (($art ? $art['lang'] : $lang) === $k && !($art && $art['fallback']) ? ' aria-current="true"' : '') . ($has ? '' : ' class="off" title="Noch nicht in dieser Sprache"') . '>' . e($name) . '</a>';
    } ?></nav><?php endif; ?></div>
    <form class="hw-search" method="GET" action="hilfe.php" role="search" style="margin-top:12px"><input type="hidden" name="l" value="<?php echo e($lang); ?>"><input type="search" name="q" value="<?php echo e($q); ?>" maxlength="80" placeholder="Hilfe durchsuchen …" aria-label="Hilfe durchsuchen"><button class="btn">Suchen</button></form>
</section>

<?php if ($detail): ?>
<article class="hw-card sz-xl">
    <a class="btn" href="<?php echo e($self()); ?>#anleitungen">Alle Anleitungen</a>
    <?php if ($guide): ?>
    <div lang="de" data-no-i18n>
        <h2><?php echo e($guide['title']); ?></h2>
        <p class="hw-muted"><?php echo e($guide['summary']); ?></p>
        <div class="hw-body"><?php echo $guideHtml; ?></div>
    </div>
    <?php else: ?><h2>Anleitung nicht gefunden</h2><?php endif; ?>
</article>
<?php elseif ($slug !== '' && !$art): ?>
<section class="hw-card sz-xl"><h2 class="hw-ct">Artikel nicht gefunden</h2><p class="hw-muted">Diesen Hilfe-Artikel gibt es nicht (mehr).</p><a class="btn" href="<?php echo e($self()); ?>">← Alle Artikel</a></section>

<?php elseif ($art): $t = $art['text']; $cat = null; foreach ($cats as $c) if ($c['slug'] === $art['article']['cat']) $cat = $c; ?>
<article class="hw-card sz-l">
    <div class="hw-row" style="margin-bottom:6px"><a class="btn btn-sm" href="<?php echo e($self()); ?>">← Alle Artikel</a><?php if ($cat): ?><span class="hw-muted"><?php echo gn_sym((string)$cat['icon']) . ' ' . e($cat['title']); ?></span><?php endif; ?><span class="sp"></span>
        <?php if ($canEdit): ?><a class="btn btn-sm" href="admin.php?tab=help&amp;a=<?php echo e($art['article']['slug']); ?>&amp;l=<?php echo e($art['lang']); ?>">✎ Bearbeiten</a><?php endif; ?></div>
    <h1 data-no-i18n><?php echo e(($art['article']['icon'] !== '' ? $art['article']['icon'] . ' ' : '') . $t['title']); ?></h1>
    <?php if (!empty($art['article']['hidden'])): ?><div class="hw-note">Dieser Artikel ist versteckt – nur du siehst ihn (Recht „Hilfe-Wiki bearbeiten“).</div><?php endif; ?>
    <?php if ($art['fallback']): ?><div class="hw-note" role="status">Dieser Artikel gibt es noch nicht auf <b><?php echo e(HW_LANGS[$lang]); ?></b> – hier die Fassung auf <b><?php echo e(HW_LANGS[$art['lang']]); ?></b>.</div><?php endif; ?>
    <?php if ($t['summary'] !== ''): ?><p class="hw-muted" data-no-i18n><?php echo e($t['summary']); ?></p><?php endif; ?>
    <div class="hw-body" data-no-i18n lang="<?php echo e($art['lang']); ?>"><?php echo hw_md((string)$t['body'], $art['lang'], $known); ?></div>
</article>
<section class="hw-card sz-s"><h2 class="hw-ct">Zuletzt geändert</h2><p class="hw-muted" style="margin:0"><?php echo e(date('d.m.Y', (int)$t['updated'])); ?> · Version <?php echo (int)$t['rev']; ?></p>
    <h2 class="hw-ct" style="margin-top:14px">Sprachen</h2><ul class="hw-toc"><?php foreach (HW_LANGS as $k => $name): if (!in_array($k, $art['langs'], true)) continue; ?><li><a href="hilfe.php?a=<?php echo e($art['article']['slug']); ?>&amp;l=<?php echo e($k); ?>" lang="<?php echo e($k); ?>"><?php echo e($name); ?></a></li><?php endforeach; ?></ul></section>

<?php elseif ($results !== null): ?>
<section class="hw-card sz-xl"><h2 class="hw-ct"><?= gn_ui('suchen') ?> <?php echo count($results); ?> Treffer für „<?php echo e($q); ?>“</h2>
<?php if (!$results): ?><p class="hw-muted">Nichts gefunden. Probier andere Wörter oder stöbere in den <a href="<?php echo e($self()); ?>">Kategorien</a>.</p><?php else: ?>
<ul class="hw-list"><?php foreach ($results as $r): ?><li><a href="hilfe.php?a=<?php echo e($r['slug']); ?>&amp;l=<?php echo e($lang); ?>"><b data-no-i18n><?php echo e(($r['icon'] !== '' ? $r['icon'] . ' ' : '') . $r['title']); ?></b><span data-no-i18n><?php echo e($r['snippet']); ?><?php echo $r['fallback'] ? ' · (' . e(HW_LANGS[$r['lang']]) . ')' : ''; ?></span></a></li><?php endforeach; ?></ul><?php endif; ?></section>

<?php else:
    require_once __DIR__ . '/inc/modules/landing.php';
    $byCat = [];
    foreach ($all as $a) $byCat[$a['cat']][] = $a;
    ?>
<?php if ($guides): ?>
<h2 class="sz-xl" id="anleitungen">Anleitungen für Mitglieder (Deutsch)</h2>
<?php foreach ($guides as $name => $entry): ?>
<a class="hw-card sz-s" lang="de" data-no-i18n href="hilfe.php?seite=<?php echo rawurlencode((string)$name); ?>">
    <h3><?php echo e($entry['title']); ?></h3>
    <span class="hw-muted"><?php echo e($entry['summary']); ?></span>
</a>
<?php endforeach; endif; ?>
<section class="hw-card sz-xl" id="bedeutung"><h2 class="hw-ct">◈ <?php echo e(GN_MEANING_TITLE); ?></h2>
    <?php foreach (GN_MEANING as [$mi, $mw, $mt]): ?><p class="hw-muted" style="margin:6px 0"><?php echo e($mt); ?></p><?php endforeach; ?></section>
<?php
    if (!$all && (!$guides || $canEdit)): ?><section class="hw-card sz-xl"><p class="hw-muted" style="margin:0">Hier gibt es noch keine Hilfe-Artikel.<?php if ($canEdit): ?> <a href="admin.php?tab=help">Im Admin anlegen oder importieren</a>.<?php endif; ?></p></section><?php endif;
    $order = array_merge(array_map(fn($c) => $c['slug'], $cats), isset($byCat['']) ? [''] : []);
    foreach ($order as $cs): if (empty($byCat[$cs])) continue; $c = null; foreach ($cats as $x) if ($x['slug'] === $cs) $c = $x; ?>
<section class="hw-card sz-m"><h2 class="hw-ct"><?php echo e($c ? $c['icon'] . ' ' . $c['title'] : 'Weitere Artikel'); ?></h2>
    <ul class="hw-list"><?php foreach ($byCat[$cs] as $a): ?><li><a href="hilfe.php?a=<?php echo e($a['slug']); ?>&amp;l=<?php echo e($lang); ?>"><b data-no-i18n><?php echo e(($a['icon'] !== '' ? $a['icon'] . ' ' : '') . $a['title']); ?></b><span data-no-i18n><?php echo e($a['summary']); ?><?php echo $a['fallback'] ? ' · (' . e(HW_LANGS[$a['lang']]) . ')' : ''; ?></span></a></li><?php endforeach; ?></ul></section>
<?php endforeach; endif; ?>
</div>
</main></body></html>
