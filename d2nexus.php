<?php
declare(strict_types=1);
/**
 * D2 Nexus: Destiny-2-Zentrale – Wochen-Reset, Rotation, Xûr, Bungie-News, Download der D2-Nexus-App und (seit der Fusion mit der
 * früheren Hüter-Zentrale) die Link-Datenbank „Tools & Guides“ (Builds, Creator, Datenbanken). Seitenleiste links wie im Furry Hub.
 * <title>D2 Nexus</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/d2.php';
require_once __DIR__ . '/inc/modules/hub.php';
require_once __DIR__ . '/inc/modules/linkcheck.php';

// Bereich „Tools & Guides“: Daten und gespeicherte Änderungen der früheren Seite 3hueter-Zentrale.php
// (Hub-Datei bleibt 3hueter-Zentrale.php → data/json/links_3hueter-Zentrale.json bleibt unverändert; Bearbeiten nur mit Recht links.edit wie bisher)
if (!defined('D2HUB_EMBED')) define('D2HUB_EMBED', true);
$toolCats = (function () { return include __DIR__ . '/3hueter-Zentrale.php'; })();
if (!is_array($toolCats)) $toolCats = [];
hub_handle_post(__DIR__ . '/3hueter-Zentrale.php', $toolCats, 'd2nexus.php');

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    guard_post('system.manage');
    $k = trim((string)($_POST['d2_key'] ?? ''));
    if (($_POST['action'] ?? '') === 'd2_key') {
        if ($k !== '' && !preg_match('/^[a-f0-9]{32}$/i', $k)) $msg = 'Der API-Key hat 32 Zeichen (0-9, a-f).';
        else { set_setting('d2_bungie_key', $k); audit('D2 Nexus: Bungie-API-Key ' . ($k === '' ? 'entfernt' : 'gespeichert'), '', 'security'); @unlink(d2_cache_dir() . '/overview.json'); $msg = $k === '' ? '✔ Key entfernt.' : 'Key gespeichert.'; }
    }
    if (($_POST['action'] ?? '') === 'd2_oauth') {
        $id = trim((string)($_POST['d2_cid'] ?? '')); $sec = trim((string)($_POST['d2_csec'] ?? ''));
        if ($id !== '' && !preg_match('/^\d{1,10}$/', $id)) $msg = 'Die Client-ID ist eine Zahl.';
        elseif ($sec !== '' && strlen($sec) < 16) $msg = 'Das Client-Secret ist zu kurz.';
        else {
            set_setting('d2_client_id', $id);
            if ($sec !== '' || !empty($_POST['d2_csec_del'])) set_setting('d2_client_secret', $sec);
            audit('D2 Nexus: Bungie-OAuth geändert', 'Client-ID ' . ($id ?: '–'), 'security');
            $msg = 'Anmelde-Einstellungen gespeichert.';
        }
    }
    if (($_POST['action'] ?? '') === 'd2_admins') {
        $ids = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string)($_POST['d2_admins'] ?? ''))), fn($x) => preg_match('/^\d{1,20}$/', $x))));
        set_setting('d2_admins', implode(',', $ids));
        audit('D2 Nexus: Chat-Admins geändert', count($ids) . ' Admin(s)', 'security');
        $msg = '' . count($ids) . ' Chat-Admin(s) gespeichert.';
    }
    if (($_POST['action'] ?? '') === 'd2_refresh') { d2_overview(true); $msg = 'Neu geladen.'; }
}

$ov = d2_overview();
$rel = d2_release();
$reset = d2_next_reset();
$img = fn(string $p) => $p === '' ? '' : (str_starts_with($p, 'http') ? $p : 'https://www.bungie.net' . $p);
$until = function (int $ts): string { $s = max(0, $ts - time()); $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60); return ($d ? $d . ' T ' : '') . $h . ' h ' . $m . ' min'; };
$asset = function (?array $rel, string $suffix) { foreach ($rel['assets'] ?? [] as $a) if (str_ends_with($a['name'], $suffix)) return $a; return null; };
$size = fn(int $b) => number_format($b / 1048576, 1, ',', '.') . ' MB';
// Xûr ist von Freitag 17:00 UTC bis zum Reset am Dienstag da
$xurNext = $reset - 4 * 86400;

// Sichtbare Kategorien der Link-Datenbank (Besucher sehen keine leeren oder ausgeblendeten) und Einträge der Seitenleiste
$visCats = [];
foreach ($toolCats as $catName => $tools) if (is_array($tools) && hub_category_visible((string)$catName, $tools)) $visCats[$catName] = $tools;
$hasLive = ($ov['error'] ?? '') !== 'nokey';
$sideApp = [['top', '🏠', 'Übersicht'], ['download', '⬇️', 'App-Download'], ['overview', '⏱️', 'Reset & Xûr']];
if (!empty($ov['xur']['items'])) $sideApp[] = ['xur', '🛒', 'Xûrs Angebot'];
if ($hasLive) { $sideApp[] = ['week', '📅', 'Diese Woche']; $sideApp[] = ['news', '📰', 'Neuigkeiten']; }
$sideTools = [['tools', '🧰', 'Alle Tools']];
$n = 0; foreach ($visCats as $catName => $_) $sideTools[] = ['tools-' . $n++, '🔗', (string)$catName];
$side = ['app' => ['🎮', 'D2 Nexus', $sideApp], 'tools' => ['📚', 'Hüter-Zentrale', $sideTools]];
if (can('system.manage')) $side['admin'] = ['⚙️', 'Verwaltung', [['admin', '🔑', 'Bungie-Schlüssel & Anmeldung']]];
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>D2 Nexus · GhostNode</title>
<meta name="description" content="D2 Nexus – Destiny 2: Wochen-Reset, Xûr, die D2-Nexus-App für Windows und Linux sowie Builds, Guides und Tools der Hüter-Zentrale.">
<?php echo emoji_favicon(); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/format.css">
<link rel="stylesheet" href="assets/css/hub-admin.css">
<link rel="stylesheet" href="assets/css/hubside.css?v=<?= filemtime(__DIR__ . '/assets/css/hubside.css') ?>">
<link rel="stylesheet" href="assets/css/d2nexus.css?v=<?= filemtime(__DIR__ . '/assets/css/d2nexus.css') ?>">
</head><body class="d2 hs-page">
<?php auth_corner(); ?>
<div class="wrapper d2-wrap hs-wrap">
<div class="hs-shell" id="hsShell" data-hs-anchors>
  <aside class="hs-side" aria-label="D2 Nexus Navigation">
    <button type="button" class="hs-side-toggle" id="hsToggle" aria-expanded="false" aria-controls="hsTabs"><span aria-hidden="true"><?php echo gn_ui('menue'); ?></span> <b data-hs-now>Menü</b></button>
    <nav class="hs-tabs" id="hsTabs" aria-label="Bereiche">
      <?php foreach ($side as $gk => [$gi, $gl, $items]): ?>
      <div class="hs-sgroup" role="group" aria-labelledby="hsSg-<?= e($gk) ?>">
        <div class="hs-shead" id="hsSg-<?= e($gk) ?>"><span aria-hidden="true"><?= gn_sym((string)$gi) ?></span><?= e($gl) ?></div>
        <?php foreach ($items as [$id, $ic, $l]): ?><a href="#<?= e($id) ?>"><span aria-hidden="true"><?= gn_sym((string)$ic) ?></span><b><?= e($l) ?></b></a><?php endforeach; ?>
      </div>
      <?php endforeach; ?>
    </nav>
  </aside>
  <div class="hs-main">

<?php hub_flash(); ?>
<?php if ($msg): ?><p class="muted" role="status"><?= e($msg) ?></p><?php endif; ?>

<div class="d2-hero" id="top">
  <img src="assets/img/d2nexus.png" alt="" width="84" height="84">
  <div class="grow">
    <h1>D2 NEXUS</h1>
    <div class="muted">Destiny-2-Begleiter von GhostNode: Inventar &amp; Tresor, Loadouts, Rüstungs-Optimierer, Woche, Triumphe, Sammlungen, Händler, Clan und Statistik – direkt über die offizielle Bungie-API, Schlüssel bleiben auf deinem PC. Dazu die Hüter-Zentrale mit Builds, Guides und Tools.</div>
  </div>
  <div id="download">
    <?php if ($rel): $setup = $asset($rel, '-Setup.exe'); $port = $asset($rel, '-portable.exe'); $app = $asset($rel, '.AppImage'); ?>
      <div class="muted">Version <b><?= e($rel['v']) ?></b> vom <?= e(date('d.m.Y', strtotime($rel['date']) ?: time())) ?></div>
      <div class="d2-btns">
        <?php if ($setup): ?><a class="btn btn-gold" href="<?= e($setup['url']) ?>">Windows-Installer (<?= e($size($setup['size'])) ?>)</a><?php endif; ?>
        <?php if ($port): ?><a class="btn" href="<?= e($port['url']) ?>">portabel</a><?php endif; ?>
        <?php if ($app): ?><a class="btn" href="<?= e($app['url']) ?>">Linux / Steam Deck</a><?php endif; ?>
        <a class="btn" href="<?= e($rel['url']) ?>" target="_blank" rel="noopener noreferrer">alle Dateien</a>
      </div>
    <?php else: ?><div class="muted">Der erste Download erscheint hier, sobald GitHub ihn gebaut hat.</div><?php endif; ?>
  </div>
</div>

<section id="overview" class="d2-sec">
<div class="d2-grid nx-masonry">
  <div class="d2-card sz-s"><div class="bd"><div class="sec" style="margin-top:0">// Wochen-Reset</div><div class="cd"><?= e($until($reset)) ?></div><div class="muted"><?= e(['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int)date('w', $reset)] . ', ' . date('d.m. H:i', $reset)) ?> Uhr (Dienstag 17:00 UTC)</div></div></div>
  <div class="d2-card sz-s"><div class="bd"><div class="sec" style="margin-top:0">// Xûr</div>
    <?php if (!empty($ov['xur']['items'])): ?><div class="cd" style="color:#38d5e6">ist da</div><div class="muted">bis zum Reset · <?= e($until($reset)) ?></div>
    <?php elseif (time() < $xurNext): ?><div class="cd"><?= e($until($xurNext)) ?></div><div class="muted">bis Xûr kommt (Freitag 17:00 UTC)</div>
    <?php else: ?><div class="muted">Gerade keine Angaben.</div><?php endif; ?></div></div>
  <div class="d2-card sz-m"><div class="bd"><div class="sec" style="margin-top:0">// Was die App kann</div>
    <div class="feat" style="grid-template-columns:1fr 1fr"><div>Inventar &amp; Tresor</div><div>Loadouts</div><div>Optimierer</div><div>Triumphe &amp; Titel</div><div>Händler &amp; Xûr</div><div>Clan &amp; Freunde</div></div></div></div>
</div>
</section>

<?php if (!$hasLive): ?>
  <p class="muted" style="margin-top:18px">Live-Daten (Rotation, Xûr, News) erscheinen, sobald ein Bungie-API-Key hinterlegt ist.</p>
<?php else: ?>
  <?php if (!empty($ov['xur']['items'])): ?>
  <section id="xur" class="d2-sec">
  <div class="sec">// Xûrs Angebot</div>
  <div class="d2-card"><div class="bd" style="columns:2 300px">
    <?php foreach ($ov['xur']['items'] as $it): ?><div class="xi" style="break-inside:avoid"><img src="<?= e($img($it['icon'])) ?>" alt="" loading="lazy" class="<?= $it['exotic'] ? 'ex' : '' ?>"><div style="flex:1"><b><?= e($it['name']) ?></b><div class="muted"><?= e($it['type']) ?></div></div><div class="muted" style="text-align:right"><?= e(implode(' · ', $it['costs'])) ?></div></div><?php endforeach; ?>
  </div></div>
  </section>
  <?php endif; ?>

  <section id="week" class="d2-sec">
  <div class="sec">// Diese Woche</div>
  <?php if (!empty($ov['milestones_error'])): ?><p class="muted"><?= e($ov['milestones_error']) ?></p><?php endif; ?>
  <div class="d2-grid nx-masonry">
    <?php foreach ($ov['milestones'] ?? [] as $m): ?>
      <div class="d2-card sz-s"><div class="im" style="background-image:url('<?= e($img($m['image'])) ?>')"><b><?= e($m['name']) ?></b></div>
        <div class="bd"><?php if ($m['activities']): ?><?= implode('<br>', array_map(fn($a) => '• ' . e($a), array_slice($m['activities'], 0, 5))) ?><?php else: ?><span class="muted"><?= e(mb_substr($m['desc'], 0, 140)) ?></span><?php endif; ?></div></div>
    <?php endforeach; ?>
  </div>
  </section>

  <section id="news" class="d2-sec">
  <div class="sec">// Neuigkeiten von Bungie</div>
  <div class="d2-grid nx-masonry">
    <?php foreach ($ov['news'] ?? [] as $n): ?>
      <a class="d2-card sz-s" href="<?= e($n['link']) ?>" target="_blank" rel="noopener noreferrer" style="text-decoration:none;color:inherit"><div class="im" style="background-image:url('<?= e($img($n['image'])) ?>')"></div>
        <div class="bd"><b><?= e($n['title']) ?></b><div class="muted"><?= e(date('d.m.Y', strtotime($n['date']) ?: time())) ?></div><div><?= e(mb_substr($n['desc'], 0, 160)) ?></div></div></a>
    <?php endforeach; ?>
  </div>
  <p class="muted" style="margin-top:12px">Stand: <?= e(date('d.m.Y H:i', (int)($ov['at'] ?? time()))) ?> · wird alle 15 Minuten aktualisiert.</p>
  </section>
<?php endif; ?>

<!-- Hüter-Zentrale (früher 3hueter-Zentrale.php): Tools, Creator, Datenbanken, Guides -->
<section id="tools" class="d2-sec d2-tools">
  <div class="sec">// Hüter-Zentrale – Tools, Creator &amp; Guides</div>
  <div class="d2-toolbar">
    <input type="search" id="searchInput" placeholder="Tool, YouTuber oder Datenbank suchen …" autocomplete="off" aria-label="Links durchsuchen">
    <?php if (can('links.edit')): ?><span style="flex:1"></span><button type="button" class="hub-btn hub-btn-main" data-hub-open="link">＋ Link hinzufügen</button><button type="button" class="hub-btn" data-hub-open="category">＋ Kategorie</button><?php endif; ?>
  </div>
  <div id="contentWrapper" class="d2-links">
    <?php if (!$visCats && can('links.edit')): ?><div class="hub-empty">Noch keine Kategorien – <button type="button" data-hub-open="category">erste Kategorie anlegen</button></div><?php endif; ?>
    <?php $ci = 0; $catTotal = count($toolCats); foreach ($visCats as $catName => $tools): $cat_index = array_search($catName, array_keys($toolCats), true); ?>
      <div class="category-section" id="tools-<?= $ci++ ?>">
        <div class="category-title hub-editable"><span><?= e((string)$catName) ?></span><?php hub_category_actions((string)$catName, (int)$cat_index, $catTotal); ?></div>
        <div class="d2-grid nx-masonry">
          <?php if (!$tools && can('links.edit')): ?><div class="hub-empty sz-xl">Noch keine Links – <button type="button" data-hub-open="link" data-category="<?= e((string)$catName) ?>">jetzt hinzufügen</button></div><?php endif; ?>
          <?php
            // 4-Spalten-Raster ohne Lücke rechts: Rest der letzten Reihe füllen (1 → XL, 2 → M+M, 3 → S+S+M)
            $vis = array_keys(array_filter($tools, fn($t) => is_array($t) && !empty($t['url']) && nsfw_visible($t, (string)$catName)));
            $rest = count($vis) % 4; $fill = [];
            if ($rest === 1) $fill = [end($vis) => 'sz-xl'];
            elseif ($rest === 2) $fill = [$vis[count($vis) - 2] => 'sz-m', $vis[count($vis) - 1] => 'sz-m'];
            elseif ($rest === 3) $fill = [$vis[count($vis) - 1] => 'sz-m'];
            foreach ($vis as $i): $tool = $tools[$i]; ?>
            <div class="card-wrap <?= $fill[$i] ?? 'sz-s' ?>">
              <a href="<?= e($tool['url']) ?>" class="card" target="_blank" rel="noopener noreferrer">
                <div class="icon-wrapper"><?= gn_sym((string)($tool['icon'] ?? 'link')) ?></div>
                <div class="info">
                  <div class="title"><?= e((string)$tool['title']) ?> <?= hub_nsfw_badge($tool, (string)$catName) ?> <?= link_badge($tool['url']) ?></div>
                  <?php if (($tool['desc'] ?? '') !== ''): ?><div class="desc"><?= format_inline($tool['desc'], ['links' => false]) ?></div><?php endif; ?>
                </div>
              </a>
              <?php hub_link_actions((string)$catName, (int)$i, $tool); ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<?php if (can('system.manage')): ?>
<section id="admin" class="d2-sec">
<div class="d2-grid nx-masonry">
  <div class="sec sz-xl">// Admin: Bungie-API-Key für diese Seite</div>
  <div class="d2-card sz-xl"><div class="bd">
    <p class="muted">Nur für die öffentlichen Daten hier (Woche, Xûr, News). Key anlegen auf bungie.net/en/Application (Typ „Not Applicable“ reicht). Alternativ als Umgebungsvariable <code>GN_BUNGIE_KEY</code>.
      Status: <?= d2_key() !== '' ? '<b style="color:#4ade80">eingetragen</b>' . (getenv('GN_BUNGIE_KEY') ? ' (aus der Umgebung)' : '') : '<b>fehlt</b>' ?></p>
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="action" value="d2_key"><input name="d2_key" type="password" placeholder="32 Zeichen (leer = entfernen)" autocomplete="off" style="flex:1;min-width:240px"><button class="btn">Speichern</button></form>
    <form method="post" style="margin-top:8px"><input type="hidden" name="action" value="d2_refresh"><button class="btn">⟳ Jetzt neu laden</button></form>
  </div></div>
  <div class="sec sz-xl">// Admin: Anmeldung der D2-Nexus-App (eingebaute Bungie-App)</div>
  <div class="d2-card sz-xl"><div class="bd">
    <p class="muted">Damit sich Nutzer in D2 Nexus nur noch anmelden müssen, tauscht dieser Server den Anmelde-Code mit dem Client-Secret ein (<code>d2auth.php</code>). Bungie-App: Typ <b>Confidential</b> (empfohlen, ~90 Tage angemeldet; „Public“ geht ohne Secret, dann stündlich neu anmelden), Redirect-URL <code>https://<?= e($_SERVER['HTTP_HOST'] ?? 'ghostnode-labs.dev') ?>/d2-callback</code>.
      Am besten per SSH: <code>ghostnode-root.sh secrets</code> → GN_BUNGIE_KEY, GN_BUNGIE_CLIENT_ID, GN_BUNGIE_CLIENT_SECRET. Sonst hier:</p>
    <p class="muted">Status: <?= d2_oauth() ? '<b style="color:#4ade80">eingerichtet</b>' . (d2_oauth()['secret'] === '' ? ' (ohne Secret – Typ „Public“)' : '') . (getenv('GN_BUNGIE_CLIENT_SECRET') ? ' (aus der Umgebung)' : '') : '<b>fehlt:</b> ' . e(implode(', ', d2_oauth_missing())) ?></p>
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="action" value="d2_oauth">
      <input name="d2_cid" placeholder="OAuth client_id" value="<?= e(setting('d2_client_id', '')) ?>" autocomplete="off" style="width:180px">
      <input name="d2_csec" type="password" placeholder="<?= setting('d2_client_secret', '') !== '' ? '•••••• (leer = behalten)' : 'OAuth client_secret' ?>" autocomplete="off" style="flex:1;min-width:240px">
      <label class="muted"><input type="checkbox" name="d2_csec_del" value="1"> Secret löschen</label><button class="btn">Speichern</button></form>
  </div></div>
  <div class="sec sz-xl">// Admin: Admin-Panel in der App (Chat-Moderation)</div>
  <div class="d2-card sz-xl"><div class="bd">
    <p class="muted">Diese Bungie-Konten sehen in D2 Nexus das Plugin „Admin-Panel“: Chat moderieren (Nachrichten löschen, Nutzer sperren), Nutzer & Statistik, Ankündigungen. Bungie-ID = die Zahl in deinem bungie.net-Profil-Link (<code>…/Profile/254/<b>12345678</b></code>). Mehrere mit Komma trennen.</p>
    <form method="post" style="display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="action" value="d2_admins">
      <input name="d2_admins" value="<?= e(str_replace(',', ', ', setting('d2_admins', ''))) ?>" placeholder="z. B. 12345678, 23456789" style="flex:1;min-width:240px" autocomplete="off"><button class="btn">Speichern</button></form>
  </div></div>
</div>
</section>
<?php endif; ?>
<p class="muted" style="margin-top:24px">D2 Nexus ist nicht mit Bungie verbunden oder von Bungie unterstützt. Destiny ist eine Marke von Bungie, Inc. Die verlinkten Tools und Creator gehören ihren jeweiligen Betreibern.</p>
  </div><!-- /hs-main -->
</div><!-- /hs-shell -->
</div>
<?php hub_dialogs($toolCats, false); ?>
<script src="assets/js/hub-search.js"></script>
<script src="assets/js/hubside.js?v=<?= filemtime(__DIR__ . '/assets/js/hubside.js') ?>"></script>
</body></html>
