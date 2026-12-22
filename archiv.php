<?php
declare(strict_types=1);
/**
 * 9.4 Archiv aller Versionen und Ankündigungen.
 * <title>Archiv</title>
 *   archiv.php                          Liste aller Versionshinweise (VRC Nexus, D2 Nexus, Discord-Bot, Webseite) und Ankündigungen
 *   archiv.php?p=vrc&year=2026&q=OSC    Filter nach Produkt, Jahr und Suche (Seiten: &page=2)
 *   archiv.php?p=vrc&v=11.2.0           Dauerlink auf genau eine Version (bei Webseite/Ankündigungen: das Kürzel)
 * Quellen und 🔞-Regel: inc/modules/archive.php (öffentlich steht bei 🔞 immer nur „🔞 ***“). Eigene Einträge: Admin → 🗄 Archiv.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/archive.php';

$f = ['p' => (string)($_GET['p'] ?? ''), 'year' => (int)($_GET['year'] ?? 0), 'q' => trim((string)($_GET['q'] ?? ''))];
if ($f['p'] !== '' && !isset(AR_PRODUCTS[$f['p']])) $f['p'] = '';
$ver = (string)($_GET['v'] ?? '');
$one = null;
if ($ver !== '' && $f['p'] !== '') { $one = ar_find($f['p'], $ver); if (!$one) http_response_code(404); }
$view = $ver !== '' && $f['p'] !== '' ? 'one' : 'list';

$all = $view === 'list' ? ar_entries() : [];
$counts = [];
foreach ($all as $en) $counts[$en['p']] = ($counts[$en['p']] ?? 0) + 1;
$years = ar_years($all);
$items = $view === 'list' ? ar_filter($all, $f) : [];
$page = max(1, (int)($_GET['page'] ?? 1));
$pages = max(1, (int)ceil(count($items) / AR_PER_PAGE));
$page = min($page, $pages);
$shown = array_slice($items, ($page - 1) * AR_PER_PAGE, AR_PER_PAGE);
$qs = fn(array $o = []) => http_build_query(array_filter(array_merge(['p' => $f['p'], 'year' => $f['year'] ?: '', 'q' => $f['q']], $o), fn($v) => $v !== '' && $v !== null && $v !== 0));
$fmt = fn(int $ts) => $ts > 0 ? date('d.m.Y', $ts) : '';
$kind = function (string $name): string {
    if (str_contains($name, 'Watch')) return 'Wear OS';
    if (str_starts_with($name, 'Nexus-Pet')) return 'Nexus Pet';
    if (str_contains($name, 'Twitch-Extension')) return 'Twitch-Panel';
    if (str_ends_with($name, '.apk')) return 'Android';
    if (str_contains($name, 'Setup')) return 'Windows-Installer';
    if (str_contains($name, 'portable')) return 'Windows portable';
    if (str_contains($name, 'streamDeck')) return 'Stream Deck';
    return '' . $name;
};
header('Referrer-Policy: strict-origin-when-cross-origin');
$ttl = $one ? $one['title'] . ' (' . $one['label'] . ') · ' : '';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo e($ttl); ?>Archiv · GhostNode</title>
<meta name="description" content="<?php echo $one ? e(ar_excerpt($one['body'], 180)) : 'Alle Versionen und Ankündigungen von VRC Nexus, D2 Nexus, Discord-Bot und Webseite – mit Filter, Suche und Dauerlinks.'; ?>">
<?php echo emoji_favicon('speicher'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.ar{padding:0;display:block}
.ar-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.ar-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.ar-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.ar-grid{grid-template-columns:minmax(0,1fr)}}
.ar-grid>.sz-s{grid-column:span 1}.ar-grid>.sz-m{grid-column:span 2}.ar-grid>.sz-l{grid-column:span 3}.ar-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.ar-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.ar-grid>*{grid-column:1 / -1 !important}}
.ar-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.ar-card h1{margin:0 0 6px;font-size:1.5rem;overflow-wrap:anywhere}.ar-card h2{margin:0 0 8px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px;overflow-wrap:anywhere}
.ar-card h2 a{color:inherit;text-decoration:none}.ar-card h2 a:hover,.ar-card h2 a:focus-visible{text-decoration:underline}
.ar-muted{color:var(--text-muted);font-size:.85rem}
.ar-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}.ar-row .sp{flex:1}
.ar-chips{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0 0}
.ar-chip{display:inline-flex;align-items:center;min-height:32px;box-sizing:border-box;border:1px solid var(--border-color);padding:3px 12px;border-radius:999px;font-size:.85rem;color:var(--text-main);text-decoration:none}
.ar-chip:hover,.ar-chip:focus-visible{border-color:var(--accent-cyan);color:var(--accent-cyan)}
.ar-chip.on{border-color:var(--accent-cyan);background:rgba(56,213,230,.14)}
.ar-tag{font-size:.78rem;padding:2px 8px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}
.ar-tag.pre{color:var(--accent-gold)}.ar-tag.p{color:var(--accent-cyan)}
.ar-filter{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr) auto;gap:10px;align-items:end;margin-top:12px}
@media (max-width:640px){.ar-filter{grid-template-columns:minmax(0,1fr)}}
.ar-filter label{display:flex;flex-direction:column;gap:5px;font-size:.85rem;color:var(--text-muted);min-width:0}
.ar-filter input,.ar-filter select{width:100%;box-sizing:border-box;min-height:36px}
.ar-body{line-height:1.6;font-size:.95rem;overflow-wrap:anywhere}.ar-body ul{margin:6px 0;padding-left:20px}.ar-body li{margin:3px 0}.ar-body h4{margin:14px 0 4px;color:var(--accent-cyan)}
.ar-body code{background:rgba(56,213,230,.1);padding:0 4px}.ar-body a{color:var(--accent-cyan)}
.ar-ex{margin:0 0 10px;line-height:1.5;overflow-wrap:anywhere}
.ar-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:6px 12px;margin:0;font-size:.9rem}.ar-dl dt{color:var(--text-muted)}.ar-dl dd{margin:0;overflow-wrap:anywhere}
.ar-dls{display:flex;flex-direction:column;gap:6px;margin-top:10px}
.ar-dls a{display:inline-flex;align-items:center;min-height:32px;box-sizing:border-box;font-size:.85rem;border:1px solid var(--border-color);padding:3px 10px;color:var(--text-main);text-decoration:none}
.ar-dls a:hover,.ar-dls a:focus-visible{border-color:var(--accent-cyan);color:var(--accent-cyan)}
.ar-pager{display:flex;gap:10px;align-items:center;justify-content:center;flex-wrap:wrap}
.ar-perma{width:100%;box-sizing:border-box;min-height:34px;font-size:.8rem}
</style></head><body class="ar">
<main class="wrapper ar-wrap" id="main">
<div class="ar-grid nx-masonry">

<?php if ($view === 'list'): ?>
<section class="ar-card sz-xl">
    <h1>Archiv</h1>
    <p class="ar-muted" style="margin:0">Alle Versionen und Ankündigungen an einem Ort – <?php echo count($all); ?> Einträge aus VRC Nexus, D2 Nexus, Discord-Bot und Webseite. Jeder Eintrag hat einen Dauerlink. Details zu 🔞-Funktionen stehen hier nie (dort steht „🔞 ***“).</p>
    <nav class="ar-chips" aria-label="Produkt">
        <a class="ar-chip<?php echo $f['p'] === '' ? ' on' : ''; ?>" href="archiv.php?<?php echo e($qs(['p' => ''])); ?>"<?php echo $f['p'] === '' ? ' aria-current="true"' : ''; ?>>Alle <small>(<?php echo count($all); ?>)</small></a>
        <?php foreach (AR_PRODUCTS as $k => [$ic, $nm]): ?><a class="ar-chip<?php echo $f['p'] === $k ? ' on' : ''; ?>" href="archiv.php?<?php echo e($qs(['p' => $k, 'page' => ''])); ?>"<?php echo $f['p'] === $k ? ' aria-current="true"' : ''; ?>><?php echo gn_sym((string)$ic) . ' ' . e($nm); ?> <small>(<?php echo (int)($counts[$k] ?? 0); ?>)</small></a><?php endforeach; ?>
    </nav>
    <form class="ar-filter" method="GET" action="archiv.php" role="search" aria-label="Archiv durchsuchen">
        <input type="hidden" name="p" value="<?php echo e($f['p']); ?>">
        <label>Suche in Titel und Text<input type="search" name="q" maxlength="80" value="<?php echo e($f['q']); ?>" placeholder="z. B. OSC, Uhr, Marktplatz …"></label>
        <label>Jahr<select name="year"><option value="">alle Jahre</option><?php foreach ($years as $y) echo '<option value="' . $y . '"' . ($f['year'] === $y ? ' selected' : '') . '>' . $y . '</option>'; ?></select></label>
        <button class="btn">Filtern</button>
    </form>
</section>
<?php if (!$all): ?><section class="ar-card sz-xl"><p class="ar-muted" style="margin:0">Die Versionslisten sind gerade nicht erreichbar (GitHub). Bitte später noch einmal.</p></section>
<?php elseif (!$shown): ?><section class="ar-card sz-xl"><p class="ar-muted" style="margin:0">Nichts gefunden – Filter lockern?</p></section><?php endif; ?>
<?php foreach ($shown as $en): $pd = AR_PRODUCTS[$en['p']]; ?>
<article class="ar-card sz-m" id="<?php echo e($en['p'] . '-' . $en['v']); ?>">
    <div class="ar-row" style="margin-bottom:8px"><span class="ar-tag p"><?php echo $pd[0] . ' ' . e($pd[1]); ?></span><?php if (!in_array($en['kind'], ['web', 'announce'], true)): ?><span class="ar-muted" style="font-family:monospace"><?php echo e($en['label']); ?></span><?php endif; ?><?php if ($en['pre']): ?><span class="ar-tag pre">Vorabversion</span><?php endif; ?><span class="sp"></span><span class="ar-muted"><?php echo e($fmt($en['ts'])); ?></span></div>
    <h2><a href="<?php echo e(ar_link($en)); ?>" data-no-i18n><?php echo e($en['title']); ?></a></h2>
    <p class="ar-ex" data-no-i18n><?php echo e(ar_excerpt($en['body'])); ?></p>
    <a href="<?php echo e(ar_link($en)); ?>">Ganzen Eintrag lesen →</a>
</article>
<?php endforeach; ?>
<?php if ($pages > 1): ?><nav class="ar-card sz-xl ar-pager" aria-label="Seiten">
    <?php if ($page > 1): ?><a class="btn" href="archiv.php?<?php echo e($qs(['page' => $page - 1])); ?>">← Neuere</a><?php endif; ?>
    <span class="ar-muted">Seite <?php echo $page; ?> von <?php echo $pages; ?> · <?php echo count($items); ?> Treffer</span>
    <?php if ($page < $pages): ?><a class="btn" href="archiv.php?<?php echo e($qs(['page' => $page + 1])); ?>">Ältere →</a><?php endif; ?>
</nav><?php endif; ?>

<?php elseif (!$one): ?>
<section class="ar-card sz-xl"><h1>Eintrag nicht gefunden</h1><p class="ar-muted">Diese Version oder Ankündigung gibt es im Archiv nicht (mehr).</p><a class="btn" href="archiv.php">← Zum Archiv</a></section>

<?php else: [$ptitle, $html] = ar_render($one); $pd = AR_PRODUCTS[$one['p']]; $perma = (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'ghostnode-labs.dev')) . '/' . ar_link($one); ?>
<article class="ar-card sz-l">
    <div class="ar-row" style="margin-bottom:6px"><a class="btn btn-sm" href="archiv.php?p=<?php echo e($one['p']); ?>">← <?php echo e($pd[1]); ?></a><span class="sp"></span><?php if ($one['pre']): ?><span class="ar-tag pre">Vorabversion</span><?php endif; ?></div>
    <h1 data-no-i18n><?php echo gn_klar(e($ptitle)); ?></h1>
    <div class="ar-body" data-no-i18n><?php echo $html ? gn_klar($html) : '<p class="ar-muted">Keine Beschreibung.</p>'; ?></div>
</article>
<section class="ar-card sz-s"><h2>Details</h2>
    <dl class="ar-dl"><dt>Produkt</dt><dd><?php echo $pd[0] . ' ' . e($pd[1]); ?></dd>
    <?php if (!in_array($one['kind'], ['web', 'announce'], true)): ?><dt>Version</dt><dd data-no-i18n><?php echo e($one['label']); ?></dd><?php endif; ?>
    <dt>Datum</dt><dd><?php echo e($fmt($one['ts'])); ?></dd></dl>
    <label class="ar-muted" style="display:block;margin-top:12px">Dauerlink<input class="ar-perma" type="text" readonly value="<?php echo e($perma); ?>" onfocus="this.select()"></label>
    <?php if ($one['url'] !== '' || $one['assets']): ?><div class="ar-dls">
        <?php foreach ($one['assets'] as $a): if (!preg_match('#^https://github\.com/#', (string)$a['url'])) continue; ?><a href="<?php echo e($a['url']); ?>" rel="noopener"><?php echo e($kind((string)$a['name'])); ?> · <?php echo round(((int)$a['size']) / 1048576, 1); ?> MB</a><?php endforeach; ?>
        <?php if (preg_match('#^https://github\.com/#', $one['url'])): ?><a href="<?php echo e($one['url']); ?>" target="_blank" rel="noopener">GitHub ↗</a><?php endif; ?>
    </div><?php endif; ?>
</section>
<nav class="ar-card sz-xl ar-row" aria-label="Nachbarn">
    <?php if ($one['older']): ?><a class="btn" href="<?php echo e(ar_link($one['older'])); ?>">← <?php echo e($one['older']['kind'] === 'release' ? $one['older']['label'] : $one['older']['title']); ?></a><?php endif; ?>
    <span class="sp"></span><a class="btn" href="archiv.php">Zum Archiv</a><span class="sp"></span>
    <?php if ($one['newer']): ?><a class="btn" href="<?php echo e(ar_link($one['newer'])); ?>"><?php echo e($one['newer']['kind'] === 'release' ? $one['newer']['label'] : $one['newer']['title']); ?> →</a><?php endif; ?>
</nav>
<?php endif; ?>
</div>
</main>
</body></html>
