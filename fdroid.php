<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 9.6 📦 F-Droid: eigene Paketquelle für die GhostNode-Android-Apps – einmal in der F-Droid-App hinzufügen (QR-Code), Updates kommen automatisch.
 * Liest nur, was „ghostnode fdroid update“ auf dem Server veröffentlicht hat (inc/modules/fdroid.php); öffentlich, ohne Anmeldung.
 * <title>F-Droid</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/fdroid.php';
require_once __DIR__ . '/inc/modules/releases.php';
require_once __DIR__ . '/inc/modules/speicher.php';   // 🗄 Paketquelle auf dem Zusatzspeicher: ruhiger Hinweis, wenn er gerade nicht erreichbar ist

$fd = fd_info();
$fdDown = speicher_bereich_down('fdroid');
$date = fn(int $t) => $t > 0 ? date('d.m.Y H:i', $t) : '–';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>F-Droid · GhostNode</title>
<meta name="description" content="Eigene F-Droid-Paketquelle von GhostNode: VRC Nexus, Nexus Watch, Zifferblatt und Nexus Pet mit automatischen Updates.">
<?php echo emoji_favicon('📦'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.fdr-eyebrow{color:var(--accent-cyan);font-size:.75rem;letter-spacing:3px;font-weight:700}
.fdr-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin-top:16px}
.fdr-grid>.panel{margin:0}.fdr-grid .sz-s{grid-column:span 1}.fdr-grid .sz-m{grid-column:span 2}.fdr-grid .sz-l{grid-column:span 3}.fdr-grid .sz-xl{grid-column:1/-1}
@media (max-width:1100px){.fdr-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.fdr-grid .sz-l{grid-column:1/-1}.fdr-grid .sz-s{grid-column:span 1}}
@media (max-width:640px){.fdr-grid{grid-template-columns:minmax(0,1fr)}.fdr-grid>.panel{grid-column:1/-1!important}}
.fdr-url{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.fdr-url code{font-size:.85rem;word-break:break-all;background:rgba(255,255,255,.05);padding:8px 10px;border-radius:6px;flex:1;min-width:0}
.fdr-fp{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:.8rem;line-height:1.7;word-break:break-word;background:rgba(255,255,255,.05);padding:8px 10px;border-radius:6px}
.fdr-qr{display:flex;flex-direction:column;align-items:center;gap:10px}.fdr-qr canvas{width:100%;max-width:240px;height:auto;background:#fff;padding:10px;border-radius:8px;image-rendering:pixelated}
.fdr-steps{margin:0;padding-left:1.3em;line-height:1.7}.fdr-note{color:var(--text-muted);font-size:.85rem;line-height:1.5;margin:8px 0 0}
.fdr-apps{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));gap:10px}
.fdr-apps li{border:1px solid var(--border-color);border-radius:8px;padding:10px 12px;display:flex;flex-direction:column;gap:4px}
.fdr-apps b{color:var(--accent-gold)}.fdr-apps small{color:var(--text-muted);font-size:.78rem}.fdr-tag{display:inline-block;font-size:.75rem;border:1px solid var(--border-color);border-radius:10px;padding:1px 8px;margin-right:4px;color:var(--text-muted)}
.fdr-empty{border:1px solid var(--accent-gold);color:var(--text-main,#e2e8f0);padding:14px 16px;border-radius:8px}
</style></head><body>
<div class="wrapper fdr-wrap">
    <div class="nav-bar"><a href="index.php" class="nav-back">&larr; GHOST NODE</a><div class="nav-tabs"><a href="downloads.php" class="nav-tab">⬇ Downloads</a><a href="market.php" class="nav-tab">⭐ Marktplatz</a></div></div>
    <header><div class="fdr-eyebrow">GHOST NODE // F-DROID</div><h1>📦 F-Droid-Paketquelle</h1>
        <p class="fdr-note">Alle GhostNode-Android-Apps in der F-Droid-App: einmal hinzufügen, danach kommen Updates automatisch.</p></header>
<?php if ($fdDown): ?>
    <div class="fdr-grid"><section class="panel sz-xl" aria-labelledby="fd-down"><div class="panel-title"><span id="fd-down">// Zusatzspeicher nicht erreichbar</span></div>
        <p class="fdr-empty" role="status">Die Paketquelle liegt auf unserem Zusatzspeicher, der gerade nicht erreichbar ist. Der Server verbindet ihn automatisch neu – bitte in ein paar Minuten noch einmal versuchen. Die Apps gibt es weiterhin direkt als APK.</p>
        <p style="margin:12px 0 0"><a class="btn btn-gold" href="downloads.php">⬇ Zu den Downloads</a></p></section></div>
<?php elseif (!$fd['published']): ?>
    <div class="fdr-grid"><section class="panel sz-xl" aria-labelledby="fd-none"><div class="panel-title"><span id="fd-none">// Noch nicht eingerichtet</span></div>
        <p class="fdr-empty" id="fdEmpty">Die Paketquelle ist gerade nicht verfügbar. Die Apps gibt es weiterhin direkt als APK.</p>
        <p style="margin:12px 0 0"><a class="btn btn-gold" href="downloads.php">⬇ Zu den Downloads</a></p></section></div>
<?php else: ?>
    <div class="fdr-grid" id="fdGrid">
        <section class="panel sz-l" aria-labelledby="fd-add"><div class="panel-title"><span id="fd-add">// Paketquelle hinzufügen</span></div>
            <ol class="fdr-steps">
                <li>F-Droid öffnen (oder „Droid-ify“, „Neo Store“).</li>
                <li>Einstellungen → Paketquellen → <b>+</b></li>
                <li>QR-Code scannen – oder die Adresse unten einfügen.</li>
                <li>Prüfen, dass der Fingerabdruck übereinstimmt, dann „Hinzufügen“.</li>
            </ol>
            <div class="fdr-url" style="margin-top:12px"><code id="fdUrl" data-no-i18n><?= e($fd['add_url']) ?></code>
                <button type="button" class="btn btn-gold" data-fd-copy="<?= e($fd['add_url']) ?>">📋 Adresse kopieren</button></div>
            <p class="fdr-note">Auf dem Handy direkt: <a href="<?= e($fd['add_url']) ?>" rel="nofollow">Paketquelle in F-Droid öffnen</a></p>
        </section>
        <section class="panel sz-s fdr-qr" aria-labelledby="fd-qrt"><div class="panel-title" style="width:100%"><span id="fd-qrt">// QR-Code</span></div>
            <canvas id="fdQr" width="240" height="240" data-qr="<?= e($fd['add_url']) ?>" role="img" aria-label="QR-Code mit der Adresse der Paketquelle"></canvas>
            <p class="fdr-note">Mit F-Droid scannen</p></section>
        <section class="panel sz-m" aria-labelledby="fd-fpt"><div class="panel-title"><span id="fd-fpt">// Fingerabdruck (SHA-256)</span></div>
            <div class="fdr-fp" id="fdFp" data-no-i18n><?= e(fd_fp_pretty($fd['fingerprint'])) ?></div>
            <p class="fdr-note">Damit prüft F-Droid, dass jedes Update wirklich von diesem Server signiert wurde. Der Schlüssel liegt nur auf dem GhostNode-Server.</p></section>
        <section class="panel sz-m" aria-labelledby="fd-howt"><div class="panel-title"><span id="fd-howt">// So funktioniert es</span></div>
            <p class="fdr-note">Es sind dieselben APK-Dateien wie auf GitHub. Der Server prüft jede Datei (Größe, SHA-256 und – wenn vorhanden – die Signatur) und hält die letzten drei Versionen je App bereit.</p>
            <p class="fdr-note">Stand: <?= e($date($fd['updated'])) ?> · täglich aktualisiert · <a href="downloads.php">Direkt-Downloads</a></p></section>
        <section class="panel sz-xl" aria-labelledby="fd-appst"><div class="panel-title"><span id="fd-appst">// Apps in der Paketquelle</span><span class="fdr-note" style="margin:0"><?= count($fd['apps']) ?></span></div>
            <?php if (!$fd['apps']): ?><p class="fdr-note">Noch keine Apps veröffentlicht.</p><?php else: ?>
            <ul class="fdr-apps" id="fdApps"><?php foreach ($fd['apps'] as $a): ?>
                <li data-app="<?= e($a['id']) ?>"><b><?= e($a['name']) ?></b>
                    <span>Version <b data-no-i18n><?= e($a['version']) ?></b><?= $a['size'] > 0 ? ' · ' . e(rel_size($a['size'])) : '' ?></span>
                    <?php if ($a['summary'] !== ''): ?><small><?= e($a['summary']) ?></small><?php endif; ?>
                    <small data-no-i18n><?= e($a['id']) ?></small>
                    <?php if ($a['anti']): ?><span><?php foreach (fd_anti_labels($a['anti']) as $l): ?><span class="fdr-tag"><?= e($l) ?></span><?php endforeach; ?></span><?php endif; ?></li>
            <?php endforeach; ?></ul><?php endif; ?>
            <p class="fdr-note">Hinweise wie „nicht freier Netzdienst“ zeigt auch F-Droid an. 🔞 *** gibt es in VRC Nexus nur nach Altersprüfung.</p></section>
    </div>
<?php endif; ?>
</div>
<script src="assets/js/qr.js"></script>
<script src="assets/js/fdroid.js"></script>
</body></html>
