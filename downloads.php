<?php
declare(strict_types=1);
/**
 * 6.6 Download-Center: die neueste VRC-Nexus-Version je Gerät mit Größe, SHA-256-Prüfsumme (von GitHub) und Installationshilfe.
 * <title>Downloads</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/changelog.php';
require_once __DIR__ . '/inc/modules/releases.php';
require_once __DIR__ . '/inc/modules/fdroid.php';

$rel = array_values(array_filter(cl_fetch(), fn($r) => !$r['pre']));
$latest = $rel[0] ?? null;
$KINDS = [
    'setup'    => ['🪟', 'Windows – Installer', fn($n) => str_ends_with($n, '-Setup.exe'), 'Herunterladen, doppelklicken, fertig. Windows SmartScreen kann einmal fragen („Weitere Informationen → Trotzdem ausführen“) – die App ist nicht mit einem gekauften Zertifikat signiert. Updates kommen danach automatisch.'],
    'portable' => ['🧳', 'Windows – portable', fn($n) => str_ends_with($n, '-portable.exe'), 'Ohne Installation, z. B. vom USB-Stick. Daten liegen neben der Datei.'],
    'android'  => ['📱', 'Android', fn($n) => str_ends_with($n, '-android.apk'), 'APK auf dem Handy öffnen und „Aus dieser Quelle installieren“ erlauben. Danach aktualisiert sich die App selbst. Nicht die Wear-OS-Datei nehmen!'],
    'watch'    => ['⌚', 'Wear OS (Nexus Watch)', fn($n) => str_contains($n, 'Watch') && str_ends_with($n, '.apk'), 'Für die Uhr: per ADB installieren oder über die Handy-App (Werkzeuge → Nexus Watch). Braucht Wear OS 3 oder neuer.'],
    'pet'      => ['🐾', 'Nexus Pet (Android)', fn($n) => str_starts_with($n, 'Nexus-Pet') && str_ends_with($n, '.apk'), 'Eigene App: ein virtuelles Haustier – zieh deinen Geistling auf (füttern, spielen, putzen, Entwicklung in 13 Formen, Widget). Unabhängig von VRC Nexus; funktioniert ohne Konto und ohne Internet.'],
    'twitch'   => ['🟣', 'Twitch-Panel (Erweiterung)', fn($n) => str_contains($n, 'Twitch-Extension') && str_ends_with($n, '.zip'), 'Für Streamer: zeigt Zuschauern unter dem Stream Welt, Puls, Song, Ziel, Umfrage (mit Abstimmen), Befehle und Belohnungen. In der Twitch-Entwicklerkonsole hochladen – Anleitung im Repo (apps/twitch-extension).'],
    'deck'     => ['🎛', 'Stream-Deck-Plugin', fn($n) => str_ends_with($n, '.streamDeckPlugin'), 'Doppelklicken – die Stream-Deck-App installiert das Plugin. Liegt auch der Windows-App bei (Werkzeuge → Stream Deck).'],
];
$size = fn(int $b) => $b > 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : max(1, (int)round($b / 1024)) . ' KB';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Downloads · VRC Nexus</title>
<meta name="description" content="VRC Nexus herunterladen – Windows, Android, Wear OS, Stream Deck und Nexus Pet, mit Prüfsummen.">
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.dl{padding:0;display:block}.dl-wrap{box-sizing:border-box;max-width:980px;margin:0 auto;padding:20px 20px 60px}
.dl-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:14px}
.dl-card{border:1px solid var(--border-color);background:var(--panel-bg);padding:16px;clip-path:var(--cut-md);display:flex;flex-direction:column;gap:8px}
.dl-card :is(h2,h3){font-size:1.17em;margin:0;color:var(--accent-gold)}.dl-card p{margin:0;color:var(--text-muted);font-size:.85rem;line-height:1.45}
.sha{font-family:monospace;font-size:.75rem;word-break:break-all;background:rgba(255,255,255,.05);padding:6px;cursor:copy}
.muted{color:var(--text-muted);font-size:.85rem}
details{margin-top:18px}summary{cursor:pointer;color:var(--accent-cyan)}
pre{background:rgba(255,255,255,.05);padding:10px;overflow:auto;font-size:.8rem}
.dl-more{margin-top:28px}.dl-more h2{font-size:1rem;letter-spacing:2px;text-transform:uppercase;color:var(--accent-cyan);margin:0 0 10px}
.dl-files{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:6px}.dl-files li{display:flex;flex-direction:column;gap:3px}
.dl-sign{margin:14px 0 0;font-size:.85rem;color:var(--text-muted);line-height:1.5}.dl-sign a,.dl-foot a{color:var(--accent-cyan)}.dl-foot{margin-top:28px}
.dl-files a{word-break:break-all}.dl-ver{font-size:.8rem;color:var(--text-muted)}.dl-ver b{color:#fff}
</style></head><body class="dl"><div class="dl-wrap">
<h1 style="margin:0">Downloads</h1>
<?php if (!$latest): ?><p class="muted">Gerade keine Versionen erreichbar (GitHub). Bitte später erneut versuchen.</p><?php else: ?>
<p class="muted">Neueste Version: <b>VRC Nexus <?php echo e(cl_ver($latest['v'])); ?></b> vom <?php echo e(date('d.m.Y', strtotime($latest['date']) ?: time())); ?> · <a href="changelog.php">Was ist neu?</a> · <a href="<?php echo e($latest['url']); ?>" target="_blank" rel="noopener">auf GitHub</a></p>
<div class="dl-grid">
<?php foreach ($KINDS as $k => [$ic, $label, $match, $help]):
    $a = null; foreach ($latest['assets'] as $x) if ($match($x['name']) && ($k !== 'android' || (!str_contains($x['name'], 'Watch') && !str_starts_with($x['name'], 'Nexus-Pet')))) { $a = $x; break; }
    if (!$a) continue; ?>
<div class="dl-card"><h2><?php echo gn_sym((string)$ic) . ' ' . e($label); ?></h2><p><?php echo e($help); ?></p>
<a class="btn" href="<?php echo e($a['url']); ?>" rel="noopener"><?php echo e($a['name']); ?> · <?php echo $size((int)$a['size']); ?></a>
<?php if (!empty($a['sha256'])): ?><div class="sha" title="Klicken zum Kopieren" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.dataset.h)" data-h="<?php echo e($a['sha256']); ?>">SHA-256: <?php echo e($a['sha256']); ?></div>
<?php else: ?><p class="muted">Prüfsumme: auf der GitHub-Seite der Version.</p><?php endif; ?></div>
<?php endforeach; ?>
</div>
<p class="dl-sign">Windows-Dateien von VRC Nexus: <span data-no-i18n lang="en">Free code signing provided by <a href="https://about.signpath.io/" target="_blank" rel="noopener">SignPath.io</a>, certificate by <a href="https://signpath.org/" target="_blank" rel="noopener">SignPath Foundation</a></span> · <a href="https://github.com/ghostnode-labs/vrc_nexus/blob/claude/friendly-gates-kzgsll/CODE_SIGNING_POLICY.md" target="_blank" rel="noopener">Code-Signing-Richtlinie</a></p>
<details><summary>Prüfsumme selbst kontrollieren</summary>
<p class="muted">So siehst du, dass die Datei unverändert ist – das Ergebnis muss genau der Zeichenkette oben entsprechen.</p>
<pre>Windows (PowerShell):  Get-FileHash .\VRC-Nexus-<?php echo e($latest['v']); ?>-Setup.exe -Algorithm SHA256
macOS / Linux:         shasum -a 256 VRC-Nexus-<?php echo e($latest['v']); ?>-android.apk</pre></details>
<details><summary>Ältere Versionen</summary><p class="muted"><?php foreach (array_slice($rel, 1, 12) as $r) echo '<a href="' . e($r['url']) . '" target="_blank" rel="noopener">' . e(cl_ver($r['v'])) . '</a> · '; ?> <a href="changelog.php">alle im Changelog</a></p></details>
<?php endif; ?>
<?php $fdi = fd_info(); // 9.6: eigene F-Droid-Paketquelle (Updates automatisch über die F-Droid-App) ?>
<section class="dl-more" id="fdroid"><h2>F-Droid</h2><div class="dl-grid"><div class="dl-card"><h3>F-Droid-Paketquelle</h3>
<?php if ($fdi['published']): ?><p>Alle GhostNode-Android-Apps (VRC Nexus, Nexus Watch, Zifferblatt, Nexus Pet) über die F-Droid-App: einmal per QR-Code hinzufügen, Updates kommen automatisch.</p>
<a class="btn" href="fdroid.php">Paketquelle hinzufügen</a>
<?php else: ?><p>Die F-Droid-Paketquelle ist gerade nicht verfügbar – die APKs oben funktionieren wie gewohnt.</p><a class="muted" href="fdroid.php">Mehr zur F-Droid-Paketquelle →</a><?php endif; ?></div></div></section>
<?php // 9.0: weitere GhostNode-Projekte (D2 Nexus, Discord-Bot) – gleiche Quelle (GitHub-Releases), gleiche Prüfsummen
$more = rel_status(['d2', 'bot']);
$HELP = ['d2' => 'Destiny-2-Begleiter für Windows: Inventar, Loadouts, Wochen-Reset, Clan-Chat. Updates kommen nach der Installation automatisch.',
         'bot' => 'Der GhostNode-Discord-Bot zum Selbst-Hosten (Node.js ≥ 22, ohne weitere Pakete). Anleitung im Repository; auf dem Root-Server installiert ihn „ghostnode-root.sh bot“.'];
?>
<section class="dl-more" id="more"><h2>Weitere Projekte</h2><div class="dl-grid">
<?php foreach ($more as $id => $r): $files = array_values(array_filter($r['assets'], fn($a) => !preg_match('/\.(blockmap|yml|yaml)$/i', $a['name']))); ?>
<div class="dl-card"><h3><?php echo gn_sym((string)$r['icon']) . ' ' . e($r['name']); ?></h3><p><?php echo e($HELP[$id] ?? ''); ?></p>
<?php if ($r['v'] === ''): ?><p class="muted">Noch keine Version veröffentlicht – <a href="https://github.com/<?php echo e($r['repo']); ?>/releases" target="_blank" rel="noopener">GitHub</a>.</p>
<?php else: ?><div class="dl-ver">Version <b>v<?php echo e($r['v']); ?></b> · <?php echo e(date('d.m.Y', $r['date'])); ?> (<?php echo e(rel_ago($r['age'])); ?>) · <a href="<?php echo e($r['url']); ?>" target="_blank" rel="noopener">Release-Notizen</a></div>
<ul class="dl-files"><?php foreach (array_slice($files, 0, 6) as $a): ?><li><a class="btn btn-sm" href="<?php echo e($a['url']); ?>" rel="noopener"><?php echo e($a['name']); ?> · <?php echo e(rel_size((int)$a['size'])); ?></a>
<?php if ($a['sha256'] !== ''): ?><div class="sha" title="Klicken zum Kopieren" onclick="navigator.clipboard&&navigator.clipboard.writeText(this.dataset.h)" data-h="<?php echo e($a['sha256']); ?>">SHA-256: <?php echo e($a['sha256']); ?></div><?php endif; ?></li><?php endforeach; ?>
<?php if (!$files): ?><li class="muted">Keine Dateien am Release.</li><?php endif; ?></ul>
<a class="muted" href="<?php echo e($r['page']); ?>">Zur Projektseite →</a><?php endif; ?></div>
<?php endforeach; ?>
</div></section>
<p class="muted dl-foot"><a href="datenschutz.php">Datenschutz</a> – welche Daten die Apps und die Webseite verarbeiten. · <a href="impressum.php">Impressum</a></p>
</div></body></html>
