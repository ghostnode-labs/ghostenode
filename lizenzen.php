<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
// 📜 Quellen & Lizenzen – öffentlich, ohne Anmeldung. Liste: inc/data/third-party.json (gleich mit docs/third-party.md).
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/hilfe.php';
require_once __DIR__ . '/inc/modules/lizenzen.php';
auth_require_setup();

// 18+-Tor wie bei hilfe.php; der Kopf steht für ALLE gleich, damit er nichts verrät (Antwort hängt vom Cookie ab).
header('Cache-Control: private, no-store');
header('Vary: Cookie');
$adultOk = empty($GLOBALS['__gn_wartung_pflicht']) && hw18_viewer_ok(current_user());   // Wartung: 18+ ist überall zu
$groups = lz_grouped(lz_visible(lz_load(), $adultOk));
$total = array_sum(array_map('count', $groups));
$repo = 'https://github.com/ghostnode-labs/ghostenode';
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Quellen &amp; Lizenzen · GhostNode</title>
<?= emoji_favicon('changelog') ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.lz-page { padding-block: 24px 60px; line-height: 1.55; overflow-wrap: anywhere; }
.lz-page h1 { font-size: clamp(1.6rem, 3vw, 2.25rem); }
.lz-page h2 { font-size: 1.2rem; margin: 0; }
.lz-page p { margin: .5rem 0 0; max-width: 76ch; }
/* sr-only */
.lz-page .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; border: 0; }
.lz-bar { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; margin-top: 18px; }
.lz-bar input { min-height: 44px; padding: 0 12px; min-width: min(100%, 280px); background: var(--panel-bg); color: inherit; border: 1px solid var(--border-color); border-radius: 8px; font: inherit; }
.lz-chips { display: flex; flex-wrap: wrap; gap: 8px; }
.lz-chips button { min-height: 44px; padding: 0 14px; border-radius: 999px; border: 1px solid var(--border-color); background: var(--panel-bg); color: inherit; font: inherit; cursor: pointer; }
.lz-chips button[aria-pressed="true"] { border-color: var(--accent-cyan); color: var(--accent-cyan); }
.lz-chips button:focus-visible, .lz-bar input:focus-visible, .lz-card a:focus-visible, .lz-card summary:focus-visible { outline: 2px solid var(--accent-cyan); outline-offset: 2px; }
.lz-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-top: 20px; }
.lz-group { margin-top: 28px; }
.lz-grid > section { background: var(--panel-bg); border: 1px solid var(--border-color); border-radius: 10px; padding: 18px; }
.lz-grid .sz-m { grid-column: span 2; }
.lz-grid .sz-xl { grid-column: 1 / -1; }
.lz-grid [hidden] { display: none; }
.lz-card h3 { font-size: 1.05rem; margin: 0; color: var(--accent-cyan); }
.lz-badge { display: inline-block; margin-top: 8px; padding: 2px 10px; border: 1px solid var(--accent-gold, var(--accent-cyan)); border-radius: 999px; font-size: .8125rem; font-family: var(--mono, ui-monospace, monospace); }
.lz-meta { margin: .5rem 0 0; font-size: .875rem; color: var(--text-muted, #8696ab); }
.lz-card a { color: var(--accent-cyan); text-decoration: underline; text-underline-offset: 3px; }
.lz-link { display: inline-flex; align-items: center; min-height: 44px; }
.lz-card details { margin-top: 8px; font-size: .875rem; }
.lz-card summary { cursor: pointer; min-height: 44px; display: flex; align-items: center; gap: 6px; }
.lz-card summary::before { content: "▸"; }
.lz-card details[open] > summary::before { content: "▾"; }
.lz-empty { color: var(--text-muted, #8696ab); }
@media (max-width: 1100px) { .lz-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 600px) { .lz-grid { grid-template-columns: minmax(0, 1fr); } .lz-grid .sz-m { grid-column: 1 / -1; } }
</style>
</head>
<body>
<main id="main" class="wrapper lz-page">
    <h1>Quellen &amp; Lizenzen</h1>
    <p>GhostNode steht unter der <strong>AGPL-3.0-only</strong>; den <a href="<?= e($repo) ?>" rel="noopener" target="_blank">Quellcode</a> findest du öffentlich. Alles, was wir von anderen übernehmen, steht hier mit Herkunft und Lizenz – nichts davon geben wir als eigene Arbeit aus.</p>
    <div class="lz-bar" id="lz-bar" hidden>
        <label for="lz-q" class="sr-only">Liste durchsuchen</label>
        <input id="lz-q" type="search" placeholder="Name, Lizenz oder Quelle suchen" autocomplete="off">
        <div class="lz-chips" role="group" aria-label="Art filtern">
            <button type="button" data-kind="" aria-pressed="true">Alle (<?= (int)$total ?>)</button>
            <?php foreach (LZ_KINDS as $k => [$ico, $title]): if (!$groups[$k] && $k !== 'code') continue; ?>
            <button type="button" data-kind="<?= e($k) ?>" aria-pressed="false"><?= gn_sym((string)$ico) . ' ' . e($title) ?></button>
            <?php endforeach; ?>
        </div>
    </div>
    <div id="lz-grid">
        <?php foreach (LZ_KINDS as $k => [$ico, $title, $intro]): $list = $groups[$k]; if (!$list && $k !== 'code') continue; ?>
        <div class="lz-group" data-kind="<?= e($k) ?>">
        <h2><?= gn_sym((string)$ico) . ' ' . e($title) ?></h2>
        <p><?= e($intro) ?></p>
        <?php if (!$list): ?><p class="lz-empty">Noch keine Einträge – kommt mit GhostCommunity (Teile aus Mastodon und Pixelfed, AGPL-3.0).</p><?php endif; ?>
        <div class="lz-grid nx-masonry">
        <?php foreach ($list as $e):
            $src = lz_url((string)($e['source_url'] ?? ''));
            $hay = mb_strtolower(lz_public_text($e) . ' ' . ($e['where'] ?? ''));
            $note = trim((string)($e['note'] ?? ''));
            $lnote = trim((string)($e['licence_note'] ?? '')); ?>
        <section class="<?= count($list) === 1 ? 'sz-xl' : 'sz-m' ?> lz-card" data-kind="<?= e($k) ?>" data-hay="<?= gn_klar(e($hay)) ?>">
            <h3 translate="no"><?= gn_klar(e((string)$e['name'])) ?></h3>
            <span class="lz-badge" translate="no"><?= e((string)($e['licence'] ?? '')) ?></span>
            <p class="lz-meta"><?php
                $bits = [];
                if (!empty($e['version'])) $bits[] = 'Version ' . $e['version'];
                if (!empty($e['copyright'])) $bits[] = '© ' . $e['copyright'];
                if (!empty($e['date'])) $bits[] = 'Stand ' . $e['date'];
                echo gn_klar(e(implode(' · ', $bits))); ?></p>
            <p class="lz-meta"><span>Genutzt für / in:</span> <span data-no-i18n lang="de"><?= gn_klar(e((string)($e['where'] ?? ''))) ?></span></p>
            <?php if ($src !== ''): ?><a class="lz-link" href="<?= e($src) ?>" rel="noopener noreferrer" target="_blank">Quelle ↗</a><?php endif; ?>
            <?php if ($note !== '' || $lnote !== ''): ?>
            <details><summary>Einzelheiten</summary>
                <?php if ($note !== ''): ?><p><?= gn_klar(e($note)) ?></p><?php endif; ?>
                <?php if ($lnote !== ''): ?><p><strong>Lizenz:</strong> <?= gn_klar(e($lnote)) ?></p><?php endif; ?>
            </details>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
        </div>
        </div>
        <?php endforeach; ?>
    </div>
    <p class="lz-meta"><a class="lz-link" href="transparenz.php">Transparenz</a> · <a class="lz-link" href="datenschutz.php">Datenschutz</a></p>
</main>
<script src="assets/js/lizenzen.js" defer></script>
<?= site_i18n_tags() ?>
</body>
</html>
