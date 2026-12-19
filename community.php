<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity (Arbeitsname, Konstante GC_NAME): die Community-Funktionen der App im Browser – mit der GhostID, ohne VRChat.
 * Seitenleiste wie in der App (hubside.css), Inhalt im 4-Spalten-Raster. Bereiche der Art „app“ (GhostProfile, Folge ich, Gemerkt,
 * Freunde, Blockiert, Clubs, Event-Kalender) laufen über POST act=<Aktion> an diese Seite (inc/modules/ghostid.php, gid_action):
 * angemeldet, CSRF wie überall (guard_post), Recht „community.use“, Identität nur aus der Sitzung (docs/ghostid-zugang.md).
 * 18+ ist bewusst nicht Teil dieser Seite: der Weg setzt _nsfw immer auf false. Plan: docs/ghostcommunity-plan.md.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/community.php';

// ---------- Schnittstelle für assets/js/community-app.js ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post('community.use');   // angemeldet, eigene Herkunft + CSRF-Token, Recht – sonst Abbruch
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $me = current_user();
    session_write_close();
    require_once __DIR__ . '/inc/modules/ghostid.php';
    $code = 200;
    try {
        if (nw_rate_over('gc|' . (int)$me['id'], 240)) { $code = 429; throw new GidError('Zu viele Anfragen – kurz warten.'); }
        if ((string)($_POST['act'] ?? '') === 'voiceweb_token') {   // 🎙 Sprachraum (Test): Einmal-Token für die Brücke (inc/modules/voiceweb.php)
            require_once __DIR__ . '/inc/modules/voiceweb.php';
            $out = vw_issue($me, (int)($_POST['channel'] ?? 0));
        } elseif ((string)($_POST['act'] ?? '') === 'voiceweb_channels') {   // Kanalbaum zur Auswahl (nur freigegebene Kanäle, nie 18+)
            require_once __DIR__ . '/inc/modules/voiceweb.php';
            $out = vw_channels($me);
        } else $out = gid_action($me, (string)($_POST['act'] ?? ''), $_POST);
    } catch (WaError $e) {
        $out = ['error' => $e->getMessage()]; $code = $e->status;
    } catch (NcError | NxError $e) {
        $out = ['error' => gid_msg($e->getMessage())]; if ($code === 200) $code = 400;
    } catch (Throwable $e) {
        error_log('community.php: ' . $e->getMessage());
        $out = ['error' => 'Serverfehler.']; $code = 500;
    }
    http_response_code($code);
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}
// Bilder der Community (nur SFW – gid_viewer setzt _nsfw immer auf false, nc_media_get prüft das)
if (isset($_GET['cmedia'])) {
    session_write_close();
    require_once __DIR__ . '/inc/modules/ghostid.php';
    try { [$mime, $bin] = nc_media_get(gid_viewer(current_user()), (string)$_GET['cmedia']); }   // nur lesen: GET legt nichts an und führt nichts zusammen
    catch (Throwable $e) { http_response_code(404); exit; }
    header('Content-Type: ' . $mime); header('Cache-Control: private, max-age=86400'); header('X-Content-Type-Options: nosniff');
    echo $bin; exit;
}

$me = current_user();
$menu = gc_menu();
// 🎙 Sprachraum (Test): Mikrofon nur auf dieser Seite und nur für sie selbst (Apache-Ausnahme in server/module/04-web.sh bzw. 74-voiceweb.sh)
header('Permissions-Policy: camera=(), microphone=(self), geolocation=(), usb=(), payment=(), browsing-topics=()');
$canUse = $me && can('community.use');
$linked = false;
if ($canUse) { try { require_once __DIR__ . '/inc/modules/ghostid.php'; $linked = gid_linked_vid((int)$me['id']) !== ''; } catch (Throwable $e) { $linked = false; } }
$self = 'community.php';
$json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$direct = json_encode(gc_direct_data(), $json);
$stage = fn(string $t) => str_starts_with($t, 'Etappe') ? 'kommt in ' . $t : 'geplant';
$vwReady = false;
if ($canUse) { try { require_once __DIR__ . '/inc/modules/voiceweb.php'; $vwReady = vw_ready(); } catch (Throwable $e) { $vwReady = false; } }
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e(GC_NAME) ?> · GhostNode</title>
<meta name="description" content="<?= e(GC_NAME) ?> – Profil, Freunde, Clubs, Events und die Communities Furry und LGBTQIA+ an einem Ort, mit deiner GhostID.">
<?php echo emoji_favicon('🫂'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/format.css">
<link rel="stylesheet" href="assets/css/hubside.css?v=<?= filemtime(__DIR__ . '/assets/css/hubside.css') ?>">
<link rel="stylesheet" href="assets/css/ghostcommunity.css?v=<?= filemtime(__DIR__ . "/assets/css/ghostcommunity.css") ?>">
</head><body class="gc hs-page" data-gc-app="<?= $canUse ? '1' : '0' ?>">
<?php auth_corner(); ?>
<div class="wrapper gc-wrap hs-wrap">
<div class="hs-shell" id="hsShell">
  <aside class="hs-side" aria-label="<?= e(GC_NAME) ?> Navigation" data-gc-items="<?= e($direct) ?>">
    <button type="button" class="hs-side-toggle" id="hsToggle" aria-expanded="false" aria-controls="hsTabs"><span aria-hidden="true">☰</span> <b>Menü</b></button>
    <nav class="hs-tabs" id="hsTabs" aria-label="Bereiche">
      <div class="gc-direct" role="search">
        <label for="gcQ">Direkt-Zugriff <kbd>Strg</kbd>+<kbd>D</kbd></label>
        <input type="search" id="gcQ" placeholder="Menüpunkt suchen …" autocomplete="off" spellcheck="false" aria-controls="gcRes" aria-keyshortcuts="Control+D">
        <ul id="gcRes" class="gc-res" aria-label="Treffer" hidden></ul>
        <p class="gc-hint" id="gcHint" role="status" aria-live="polite"></p>
      </div>
      <?php foreach ($menu as $gk => [$gi, $gl, $items]): ?>
      <div class="hs-sgroup" role="group" aria-labelledby="hsSg-<?= e($gk) ?>">
        <div class="hs-shead" id="hsSg-<?= e($gk) ?>"><span aria-hidden="true"><?= $gi ?></span><?= e($gl) ?></div>
        <?php foreach ($items as [$id, $ic, $l, $t, $kind, $d, $perm]): $href = $kind === 'soon' ? '#s-' . $id : $t; ?>
        <a href="<?= e($href) ?>" data-gc-id="<?= e($id) ?>"><span aria-hidden="true"><?= $ic ?></span><b><?= e($l) ?></b><?php if ($kind === 'soon'): ?><small class="gc-tag">bald</small><?php endif; ?></a>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
    </nav>
  </aside>
  <div class="hs-main">
    <div class="gc-hero" id="top">
      <span class="gc-logo" aria-hidden="true">🫂</span>
      <div class="grow">
        <h1><?= e(GC_NAME) ?></h1>
        <p class="muted">Profil, Freunde, Clubs und Events an einem Ort – mit deiner GhostID, dazu Platz für Furry und LGBTQIA+. Chat und Sprache folgen Schritt für Schritt.</p>
      </div>
    </div>

    <?php if (!$me): ?>
    <div class="gc-note" role="status"><b>Du bist nicht angemeldet.</b> Persönliche Bereiche (Profil, Freunde, Clubs …) öffnen sich nach dem Login mit deiner GhostID. <a class="btn btn-gold" href="admin.php?next=<?= e(urlencode($self)) ?>">🔒 Anmelden</a></div>
    <?php elseif (!$canUse): ?>
    <div class="gc-note" role="status"><b>Für <?= e(GC_NAME) ?> fehlt dir noch das Recht.</b> Furry, LGBTQIA+ und die Hinweise unten kannst du trotzdem nutzen; frag bei der Verwaltung nach dem Recht „GhostCommunity“.</div>
    <?php elseif ($linked): ?>
    <div class="gc-note gc-ok" role="status"><b>Deine GhostID ist mit der App VRC Nexus verbunden.</b> Profil, Folgen, Gemerkt und Clubs sind hier dieselben wie in der App.</div>
    <?php endif; ?>
    <p class="gc-live" id="gcLive" role="status" aria-live="polite"></p>

    <?php foreach ($menu as $gk => [$gi, $gl, $items]): ?>
    <section class="gc-sec" id="g-<?= e($gk) ?>" aria-labelledby="gh-<?= e($gk) ?>">
      <h2 class="sec" id="gh-<?= e($gk) ?>"><span aria-hidden="true"><?= $gi ?></span> <?= e($gl) ?></h2>
      <div class="gc-grid nx-masonry">
        <?php foreach ($items as [$id, $ic, $l, $t, $kind, $d, $perm, $size]): $sz = 'sz-' . (in_array($size, ['s', 'm', 'l', 'xl'], true) ? $size : 'm'); ?>
          <?php if ($id === 'lgbtq') { $lgSz = $sz; continue; } ?>
          <?php if ($kind === 'soon'): ?>
          <div class="gc-card gc-soon <?= $sz ?>" id="s-<?= e($id) ?>"><div class="bd"><h3><span aria-hidden="true"><?= $ic ?></span> <?= e($l) ?></h3><p class="muted"><?= e($d) ?></p><p><span class="gc-badge"><?= e($stage($t)) ?></span></p></div></div>
          <?php elseif ($kind === 'app'): ?>
          <div class="gc-card gc-appcard <?= $sz ?>" id="a-<?= e($id) ?>" tabindex="-1" aria-labelledby="ah-<?= e($id) ?>"><div class="bd">
            <h3 id="ah-<?= e($id) ?>"><span aria-hidden="true"><?= $ic ?></span> <?= e($l) ?></h3>
            <p class="muted"><?= e($d) ?></p>
            <?php if ($canUse): ?>
            <div class="gc-pane" data-pane="<?= e($id) ?>" aria-busy="true"><p class="muted">Lädt …</p></div>
            <?php else: ?>
            <p class="gc-go"><?= $me ? '🔒 Recht „GhostCommunity“ nötig' : '🔒 Anmeldung mit GhostID nötig' ?></p>
            <?php endif; ?>
          </div></div>
          <?php else: ?>
          <a class="gc-card <?= $sz ?>" href="<?= e($t) ?>"><div class="bd"><h3><span aria-hidden="true"><?= $ic ?></span> <?= e($l) ?></h3><p class="muted"><?= e($d) ?></p><p class="gc-go"><?= $perm === 'login' && !$me ? '🔒 Anmeldung nötig' : 'Öffnen' ?> →</p></div></a>
          <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($gk === 'austausch' && $canUse): ?>
          <div class="gc-card sz-xl gc-vw" id="voiceweb" tabindex="-1" aria-labelledby="vwH" data-vw="<?= $vwReady ? '1' : '0' ?>"><div class="bd">
            <h3 id="vwH"><span aria-hidden="true">🎙</span> Sprachraum (Test)</h3>
            <p class="muted">GhostVoice im Browser – Kanal wählbar, Push-to-Talk. Verbindung verschlüsselt (TLS), nicht Ende-zu-Ende. Das Mikrofon wird erst beim ersten Sprechen angefragt.</p>
            <?php if (!$vwReady): ?>
            <p class="gc-go">Noch nicht eingerichtet (Server: <code>ghostnode voice web install</code>).</p>
            <?php else: ?>
            <div class="vw-chan"><label for="vwChan">Kanal</label><select id="vwChan" aria-describedby="vwState"><option value="0">Standardkanal</option></select></div>
            <div class="vw-bar" role="group" aria-label="Sprachraum steuern">
              <button type="button" class="btn btn-gold" id="vwConnect">Verbinden</button>
              <button type="button" class="btn vw-ptt" id="vwPtt" aria-pressed="false" aria-keyshortcuts="Space" disabled>🎤 Gedrückt halten zum Sprechen</button>
              <button type="button" class="btn" id="vwMute" aria-pressed="false" aria-keyshortcuts="M" disabled>🎙 Mikro: an</button>
              <button type="button" class="btn" id="vwDeaf" aria-pressed="false" aria-keyshortcuts="D" disabled>🔈 Lautsprecher: an</button>
              <button type="button" class="btn" id="vwLeave" disabled>Trennen</button>
            </div>
            <p class="vw-state" id="vwState" role="status" aria-live="polite">Nicht verbunden.</p>
            <ul class="vw-users" id="vwUsers" aria-label="Personen im Kanal"></ul>
            <?php endif; ?>
          </div></div>
        <?php endif; ?>
        <?php if ($gk === 'communities'): ?>
          <a class="gc-card <?= e($lgSz ?? 'sz-m') ?>" href="#lgbtqia"><div class="bd"><h3><span aria-hidden="true">🏳️‍🌈</span> LGBTQIA+</h3><p class="muted">Safe Space, Hilfe- und Beratungslinks.</p><p class="gc-go">Zum Bereich →</p></div></a>
          <div class="gc-card sz-xl" id="lgbtqia" tabindex="-1" aria-labelledby="lgbtqiaH"><div class="bd">
            <h3 id="lgbtqiaH"><span aria-hidden="true">🏳️‍🌈</span> LGBTQIA+ – Safe Space</h3>
            <p>Hier gilt: Du bist willkommen, so wie du bist. Niemand muss etwas über sich verraten – Angaben zu Identität oder Pronomen sind immer freiwillig und werden später pro Feld nur so weit gezeigt, wie du es wählst.</p>
            <ul class="gc-list">
              <li>Kein Outing: Persönliches anderer wird nicht ohne deren Einverständnis weitergegeben.</li>
              <li>Kein Hass, keine Abwertung – gegen queere Menschen genauso wenig wie gegen andere.</li>
              <li>Etwas Unangenehmes gesehen? Melden oder blockieren; Meldungen werden ernst genommen.</li>
              <li>Safe-Space-Clubs, Räume und Pride-Termine im Kalender kommen in späteren Etappen.</li>
            </ul>
            <p class="muted">Dieser Bereich speichert in Etappe 1 nichts über dich. Sensible Angaben (Art. 9 DSGVO) gibt es später nur mit ausdrücklicher Einwilligung und jederzeitiger Löschung.</p>
            <h4>Hilfe und Beratung</h4>
            <p class="muted">Öffentliche Stellen in Deutschland und Europa. Die Links führen auf fremde Seiten; wir setzen kein Tracking ein. Im Notfall: Notruf 112.</p>
            <ul class="gc-links">
              <?php foreach (gc_help_links() as [$n, $desc, $url, $reg]): ?>
              <li><a href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer"><b><?= e($n) ?></b> <span class="gc-reg"><?= e($reg) ?></span><span class="gc-ext" aria-hidden="true"> ↗</span></a><span class="muted"><?= e($desc) ?></span></li>
              <?php endforeach; ?>
            </ul>
          </div></div>
        <?php endif; ?>
      </div>
    </section>
    <?php endforeach; ?>
  </div>
</div>
</div>
<script src="assets/js/community.js?v=<?= filemtime(__DIR__ . '/assets/js/community.js') ?>"></script>
<?php if ($canUse): ?><script src="assets/js/community-app.js?v=<?= filemtime(__DIR__ . '/assets/js/community-app.js') ?>"></script>
<script src="assets/js/community-rooms.js?v=<?= filemtime(__DIR__ . '/assets/js/community-rooms.js') ?>"></script><?php endif; ?>
<?php if ($canUse && $vwReady): ?><script src="assets/js/voiceweb.js?v=<?= filemtime(__DIR__ . '/assets/js/voiceweb.js') ?>"></script><?php endif; ?>
</body></html>
