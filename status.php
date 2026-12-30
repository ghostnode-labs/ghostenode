<?php
/**
 * 🩺 Status aller GhostNode-Dienste (8.1, 9.6) – öffentlich, ohne Anmeldung.
 *   status.php                 Seite (90-Tage-Verlauf je Dienst, Hinweise, Störungen)
 *   status.php?format=json     JSON (für App, Bot, eigene Monitore; CORS offen) – ?api=1 bleibt als alter Name
 * Geprüft von der Aufgabe „status“ (Admin → System → Aufgaben, alle 15 min). Hinweise schreibt die Verwaltung (Admin → Status-Hinweise).
 * Öffentlich: nur Name, Zustand, Antwortzeit, Verfügbarkeit und kurze Standardtexte – nie Rechner-Namen, Ports oder Fehlertexte.
 * <title>Status</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/modules/status.php';
require_once __DIR__ . '/inc/core/support.php';   // Karte „Unser Hoster“
require_once __DIR__ . '/inc/modules/providerstatus.php';   // Karte „Provider: MC-HOST24“

$sum = st_summary();
if (isset($_GET['api']) || ($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('Access-Control-Allow-Origin: *');
    $sum['provider'] = provstatus_summary();   // nur Zusammenfassung, aus dem 5-Minuten-Zwischenspeicher
    echo json_encode($sum, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
$fmtUp = fn($v) => $v === null ? '–' : rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',') . ' %';
$dur = function (int $s): string { if ($s < 3600) return max(1, (int)round($s / 60)) . ' min'; if ($s < 86400) return floor($s / 3600) . ' h ' . floor($s % 3600 / 60) . ' min'; return floor($s / 86400) . ' Tage'; };
$total = count($sum['services']);
// Gesamtzustand: ok / degraded (langsam) / partial (Teilausfall) / major (alles gestört)
$level = !$total ? 'none' : ($sum['down'] >= $total ? 'major' : ($sum['down'] > 0 ? 'partial' : ($sum['degraded'] > 0 ? 'degraded' : 'ok')));
$banner = [
    'none' => ['bad', '⏳', 'Noch keine Messung – die Prüfung läuft alle 15 Minuten.'],
    'ok' => ['ok', '✅', 'Alle Dienste laufen.'],
    'degraded' => ['warn', '🐢', 'Einzelne Dienste antworten langsamer als sonst.'],
    'partial' => ['bad', '⚠️', 'Teilausfall: ' . $sum['down'] . ' von ' . $total . ' Diensten gestört.'],
    'major' => ['bad', '🛑', 'Größere Störung: Alle Dienste sind gestört.'],
][$level];
$stateTxt = ['up' => 'läuft', 'degraded' => 'langsam', 'down' => 'gestört'];
$stateIcon = ['up' => '●', 'degraded' => '▲', 'down' => '■'];   // Form zusätzlich zur Farbe
$names = []; foreach ($sum['services'] as $s) $names[$s['id']] = $s['name'];
$endDay = DateTime::createFromFormat('Ymd', (string)$sum['days_end']) ?: new DateTime('today');
$dayLabel = ['-1' => 'keine Messung', '0' => 'alles in Ordnung', '1' => 'zeitweise gestört oder langsam', '2' => 'länger gestört'];
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>STATUS · GHOST NODE</title>
<?php // Tab-Zeichen: Zustand in Farbe und Form (Kreis mit Haken = in Ordnung, Dreieck = Störung), ohne Emoji
echo '<link rel="icon" href="data:image/svg+xml,' . ($level === 'ok'
    ? '<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 32 32%22><circle cx=%2216%22 cy=%2216%22 r=%2214%22 fill=%22%2334d399%22/><path d=%22M9 17l5 5 9-11%22 fill=%22none%22 stroke=%22%23062018%22 stroke-width=%224%22/></svg>'
    : '<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 32 32%22><path d=%22M16 2l15 27H1z%22 fill=%22%23f59e0b%22/><path d=%22M16 11v9M16 23v3%22 stroke=%22%23201400%22 stroke-width=%224%22/></svg>') . '">' . favicon_watch(); ?>
<meta http-equiv="refresh" content="120">
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/providerstatus.css">
<style>
body.st{padding:0;display:block}
.st-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.st-eyebrow{color:var(--accent-cyan);font-size:.75rem;letter-spacing:3px;font-weight:700}
.st-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin-top:16px}
@media (max-width:979px){.st-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.st-grid{grid-template-columns:minmax(0,1fr)}}
.st-grid>.sz-s{grid-column:span 1}.st-grid>.sz-m{grid-column:span 2}.st-grid>.sz-l{grid-column:span 3}.st-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.st-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.st-grid>*{grid-column:1 / -1 !important}}
.st-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:16px 18px;min-width:0;box-sizing:border-box}
.st-card h2{margin:0 0 10px;font-size:.85rem;letter-spacing:2px;color:var(--accent-cyan);text-transform:uppercase}
.st-banner{display:flex;gap:10px;align-items:center;font-weight:700;font-size:1.1rem;border-width:2px}
.st-banner.ok{border-color:var(--accent-green)}.st-banner.warn{border-color:var(--accent-gold)}.st-banner.bad{border-color:var(--accent-red)}
.st-banner small{font-weight:400;color:var(--text-muted)}
.st-row{display:flex;gap:8px 12px;align-items:baseline;flex-wrap:wrap}.st-row b{flex:1 1 12em;min-width:0;overflow-wrap:anywhere}
.st-meta{color:var(--text-muted);font-size:.8rem}
.st-state{font-size:.8rem;font-weight:700}.st-state.up{color:var(--accent-green)}.st-state.degraded{color:var(--accent-gold)}.st-state.down{color:var(--accent-red)}
.st-bars{display:flex;gap:2px;height:30px;margin-top:10px;align-items:stretch}
.st-bars i{flex:1 1 0;min-width:0;background:var(--accent-green);border-radius:2px}.st-bars i.d1{background:var(--accent-gold)}.st-bars i.d2{background:var(--accent-red)}.st-bars i.e{background:var(--border-color);opacity:.6}
.st-bars i.d1,.st-bars i.d2{background-image:repeating-linear-gradient(135deg,rgba(0,0,0,.35) 0 2px,transparent 2px 5px)}   /* Muster zusätzlich zur Farbe */
.st-legend{display:flex;justify-content:space-between;font-size:.75rem;color:var(--text-muted);margin-top:4px}
.st-key{display:flex;flex-wrap:wrap;gap:6px 16px;font-size:.75rem;color:var(--text-muted);margin:0;padding:0;list-style:none}
.st-key i{display:inline-block;width:10px;height:10px;border-radius:2px;vertical-align:-1px;margin-right:5px}
.st-note,.st-inc{border-left:4px solid var(--accent-gold);padding:6px 12px;margin:8px 0}.st-note.resolved,.st-inc.done{border-color:var(--accent-green)}.st-inc{border-color:var(--accent-red)}
.st-note p{margin:4px 0 0;white-space:pre-line}
.st-card a{color:var(--accent-cyan);text-decoration:underline;text-underline-offset:3px}
.st-foot{color:var(--text-muted);font-size:.8rem}
@media (prefers-reduced-motion:no-preference){.st-bars i{transition:opacity .2s}}
</style>
</head>
<body class="st">
<div class="wrapper st-wrap">
    <div class="nav-bar"><a href="index.php" class="nav-back">&larr; GHOST NODE</a><div class="nav-tabs"><a href="changelog.php" class="nav-tab">Changelog</a><a href="Roadmap.php" class="nav-tab">Roadmap</a></div></div>
    <header><div class="st-eyebrow">GHOST NODE // STATUS</div><h1>Status</h1></header>
    <main class="st-grid">
        <section class="st-card sz-xl st-banner <?= $banner[0] ?>" role="status"><span aria-hidden="true"><?= gn_sym((string)($banner[1])) ?></span><span><?= e($banner[2]) ?><?= $sum['stale'] ? ' <small>(letzte Messung älter als 1 Stunde)</small>' : '' ?></span></section>
        <?php if ($sum['notes']): ?>
        <section class="st-card sz-xl" aria-labelledby="st-h-notes"><h2 id="st-h-notes">Hinweise</h2>
            <?php foreach ($sum['notes'] as $n): ?>
            <div class="st-note <?= $n['state'] === 'resolved' ? 'resolved' : '' ?>"><b><?= e($n['title']) ?></b>
                <span class="st-meta"> · <span><?= e(ST_NOTE_STATES[$n['state']] ?? '') ?></span> · <?= date('d.m.Y H:i', $n['created']) ?><?= $n['svc'] !== '' && isset($names[$n['svc']]) ? ' · ' . e($names[$n['svc']]) : '' ?></span>
                <?php if ($n['body'] !== ''): ?><p><?= e($n['body']) ?></p><?php endif; ?></div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
        <?php foreach ($sum['services'] as $s): $days = array_pad($s['days'], -ST_DAYS_KEEP, -1); $n = count($days); ?>
        <section class="st-card sz-m" aria-label="<?= e($s['name']) ?>">
            <div class="st-row"><b><?= ($s['id'] === 'mastodon' ? gn_wolf_img(20) : (gn_img_key($s['name']) !== null ? gn_icon_html($s['icon'], $s['name'], 20) : gn_emoji_img($s['icon'], 20))) . ' ' . e($s['name']) ?></b>
                <span class="st-state <?= e($s['state']) ?>"><span aria-hidden="true"><?= gn_sym((string)($stateIcon[$s['state']] ?? '')) ?></span> <?= $stateTxt[$s['state']] ?? '' ?></span></div>
            <div class="st-meta"><?= $s['state'] === 'down' && $s['msg'] !== '' ? e($s['msg']) . ' · ' : '' ?><?= $s['ms'] ? (int)$s['ms'] . ' ms · ' : '' ?><span>24 h</span> <b><?= $fmtUp($s['up24']) ?></b> · <span>7 Tage</span> <b><?= $fmtUp($s['up7']) ?></b> · <span>90 Tage</span> <b><?= $fmtUp($s['up90']) ?></b></div>
            <div class="st-bars" role="img" aria-label="Verlauf der letzten 90 Tage · <?= e($s['name']) ?> · Verfügbarkeit <?= $fmtUp($s['up90']) ?>"><?php foreach ($days as $i => $v): $d = (clone $endDay)->modify('-' . ($n - 1 - $i) . ' day'); ?><i class="<?= $v < 0 ? 'e' : ($v ? 'd' . (int)$v : '') ?>" title="<?= $d->format('d.m.Y') ?>: <?= $dayLabel[(string)(int)$v] ?? '' ?>"></i><?php endforeach; ?></div>
            <div class="st-legend"><span>vor 90 Tagen</span><span>heute</span></div>
        </section>
        <?php endforeach; ?>
        <?php if ($total): ?>
        <section class="st-card sz-xl" aria-labelledby="st-h-key"><h2 id="st-h-key">Legende</h2>
            <ul class="st-key"><li><i style="background:var(--accent-green)"></i>alles in Ordnung</li><li><i style="background:var(--accent-gold)"></i>zeitweise gestört oder langsam</li><li><i style="background:var(--accent-red)"></i>länger gestört</li><li><i style="background:var(--border-color)"></i>keine Messung</li></ul></section>
        <section class="st-card sz-xl" aria-labelledby="st-h-inc"><h2 id="st-h-inc">Störungen</h2>
            <?php if (!$sum['incidents']): ?><p class="st-meta">Keine Störungen aufgezeichnet.</p><?php endif; ?>
            <?php foreach ($sum['incidents'] as $i): ?>
            <div class="st-inc<?= $i['end'] ? ' done' : '' ?>"><b><?= e($i['name']) ?></b> · <?= date('d.m.Y H:i', (int)$i['start']) ?> – <?= $i['end'] ? date('H:i', (int)$i['end']) . ' (' . $dur((int)$i['end'] - (int)$i['start']) . ')' : '<b>läuft noch</b>' ?></div>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>
        <?php $sup = support_cfg(); ?>
        <section class="st-card sz-s" aria-labelledby="st-h-host"><h2 id="st-h-host">Unser Hoster</h2>
            <p class="st-meta" style="margin:0 0 8px"><span aria-hidden="true"><?= gn_ui('monitor') ?></span> <a href="infrastruktur.php">Gehostet bei MC-HOST24</a></p>
            <?php if ($sup['aff']): ?><p class="st-meta" style="margin:0 0 8px"><a href="<?= e($sup['aff_url']) ?>" target="_blank" rel="noopener sponsored" title="<?= e(SUPPORT_AFF_NOTE) ?>">Affiliate-Link</a> (gekennzeichnet)</p><?php endif; ?>
            <?php if ($sup['tip']): ?><p class="st-meta" style="margin:0"><a href="<?= e($sup['donate']) ?>" target="_blank" rel="noopener noreferrer">Serverkosten direkt unterstützen</a></p><?php endif; ?>
        </section>
        <?php echo provstatus_card_html(); ?>
        <p class="st-foot sz-xl">Letzte Messung: <?= $sum['checked'] ? date('d.m.Y H:i', $sum['checked']) : '–' ?> · Seite lädt alle 2 Minuten neu · JSON: <a href="status.php?format=json">status.php?format=json</a></p>
    </main>
</div>
<?php echo site_i18n_tags(); ?>
</body>
</html>
