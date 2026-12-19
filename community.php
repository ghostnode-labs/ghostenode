<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity (Arbeitsname, Konstante GC_NAME): die Community-Funktionen der App im Browser – mit der GhostID, ohne VRChat.
 * Seitenleiste wie in der App (hubside.css), Inhalt im 4-Spalten-Raster. Bereiche der Art „app“ (GhostProfile, Folge ich, Gemerkt,
 * Freunde, Blockiert, Clubs, Event-Kalender) laufen über POST act=<Aktion> an diese Seite (inc/modules/ghostid.php, gid_action):
 * angemeldet, CSRF wie überall (guard_post), Recht „community.use“, Identität nur aus der Sitzung (docs/ghostid-zugang.md).
 * Kein OnePager: jeder Menüpunkt ist eine eigene Ansicht, community.php?v=<id> (serverseitig gerendert, nur Kennungen aus gc_menu(), sonst die
 * Übersicht); es ist immer nur EIN Bereich sichtbar, die Seitenleiste bleibt. Die Ansicht „GhostProfile“ zeigt zwei getrennte Profile: das
 * Community-Profil (GhostID, gid_action) und die Profilseite der Webseite (me.php?tab=profile; gleicher Baustein me_profile_form() und
 * me_profile_save(); Formular-POST mit gcweb=profile, guard_post() wie me.php, Konto nur aus der Sitzung).
 * 18+ ist bewusst nicht Teil dieser Seite: der Weg setzt _nsfw immer auf false. Plan: docs/ghostcommunity-plan.md.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/community.php';

// ---------- Schnittstelle für assets/js/community-app.js ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !isset($_POST['gcweb'])) {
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
// Profilseite der Webseite speichern (Formular der Ansicht „GhostProfile“): derselbe Weg wie me.php – guard_post() (angemeldet, Herkunft + CSRF),
// me_profile_save() mit denselben Feldern und Prüfungen; das Konto kommt nur aus der Sitzung, nie aus dem Formular.
$webErr = ''; $webIn = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['gcweb'])) {
    guard_post();
    require_once __DIR__ . '/inc/modules/me.php';
    try {
        me_profile_save((int)$me['id'], $_POST);
        header('Location: community.php?v=profile&saved=1', true, 303); exit;
    } catch (RuntimeException $e) { $webErr = $e->getMessage(); $webIn = $_POST;
    } catch (Throwable $e) { error_log('community.php web profile: ' . $e->getMessage()); $webErr = 'Speichern fehlgeschlagen.'; $webIn = $_POST; }
    $_GET['v'] = 'profile';
}
$menu = gc_menu();
$view = gc_view_id((string)($_GET['v'] ?? ''));
$cur = $view !== '' ? gc_item($view) : null;
// 🎙 Sprachraum (Test): Mikrofon nur auf dieser Seite und nur für sie selbst (Apache-Ausnahme in server/module/04-web.sh bzw. 74-voiceweb.sh)
header('Permissions-Policy: camera=(), microphone=(self), geolocation=(), usb=(), payment=(), browsing-topics=()');
$canUse = $me && can('community.use');
$linked = false;
if ($canUse) { try { require_once __DIR__ . '/inc/modules/ghostid.php'; $linked = gid_linked_vid((int)$me['id']) !== ''; } catch (Throwable $e) { $linked = false; } }
// 🔞 Ghost18Profil-Felder „Alle (nur Verified 18+)“ im fremden Community-Profil: nur serverseitig, nur wenn der Betrachter selbst das Tor besteht
// (inc/modules/ghost18share.php, g18s_community_block_html) – sonst steht nichts davon im HTML. Mit Block: nie zwischenspeichern.
$xBlock = '';
if ($canUse && $view === 'profile' && is_string($_GET['id'] ?? null) && trim($_GET['id']) !== '') {
    try { require_once __DIR__ . '/inc/modules/ghost18share.php'; $xBlock = g18s_community_block_html($me, strtolower(trim(substr($_GET['id'], 0, 80)))); } catch (Throwable $e) { $xBlock = ''; }
    if ($xBlock !== '') { header('Cache-Control: no-store, private'); header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer'); }
}
$self = 'community.php';
$json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$direct = json_encode(gc_direct_data(), $json);
$stage = fn(string $t) => str_starts_with($t, 'Etappe') ? 'kommt in ' . $t : 'geplant';
$vwReady = false;
if ($canUse && $view === 'voice') { try { require_once __DIR__ . '/inc/modules/voiceweb.php'; $vwReady = vw_ready(); } catch (Throwable $e) { $vwReady = false; } }
$isApp = $cur && $cur['kind'] === 'app';
$title = $cur ? $cur['label'] . ' · ' . GC_NAME : GC_NAME;
$szOf = fn($s) => 'sz-' . (in_array($s, ['s', 'm', 'l', 'xl'], true) ? $s : 'm');
$next = $view === '' ? '' : '?v=' . rawurlencode($view);
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($title) ?> · GhostNode</title>
<meta name="description" content="<?= e(GC_NAME) ?> – Profil, Freunde, Clubs, Events und die Communities Furry und LGBTQIA+ an einem Ort, mit deiner GhostID.">
<?php echo emoji_favicon('🫂'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/format.css">
<link rel="stylesheet" href="assets/css/hubside.css?v=<?= filemtime(__DIR__ . '/assets/css/hubside.css') ?>">
<link rel="stylesheet" href="assets/css/ghostcommunity.css?v=<?= filemtime(__DIR__ . "/assets/css/ghostcommunity.css") ?>">
</head><body class="gc hs-page" data-gc-app="<?= $canUse ? '1' : '0' ?>" data-gc-view="<?= e($view) ?>">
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
      <a href="<?= e(gc_url()) ?>" data-gc-id=""<?= $view === '' ? ' aria-current="page"' : '' ?>><span aria-hidden="true">🫂</span><b>Übersicht</b></a>
      <?php foreach ($menu as $gk => [$gi, $gl, $items]): ?>
      <div class="hs-sgroup" role="group" aria-labelledby="hsSg-<?= e($gk) ?>">
        <div class="hs-shead" id="hsSg-<?= e($gk) ?>"><span aria-hidden="true"><?= $gi ?></span><?= e($gl) ?></div>
        <?php foreach ($items as [$id, $ic, $l, $t, $kind, $d, $perm]): ?>
        <a href="<?= e(gc_url($id)) ?>" data-gc-id="<?= e($id) ?>"<?= $id === $view ? ' aria-current="page"' : '' ?>><span aria-hidden="true"><?= $ic ?></span><b><?= e($l) ?></b><?php if ($kind === 'soon'): ?><small class="gc-tag">bald</small><?php endif; ?></a>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
    </nav>
  </aside>
  <main class="hs-main" id="gcMain">
    <?php if (!$cur): ?>
    <div class="gc-hero" id="top">
      <span class="gc-logo" aria-hidden="true">🫂</span>
      <div class="grow">
        <h1><?= e(GC_NAME) ?></h1>
        <p class="muted">Profil, Freunde, Clubs und Events an einem Ort – mit deiner GhostID, dazu Platz für Furry und LGBTQIA+. Wähle links oder hier einen Bereich.</p>
      </div>
    </div>
    <?php else: ?>
    <div class="gc-hero gc-hero-sm" id="top">
      <span class="gc-logo" aria-hidden="true"><?= $cur['icon'] ?></span>
      <div class="grow">
        <p class="gc-crumb"><a href="<?= e(gc_url()) ?>">← <?= e(GC_NAME) ?></a> · <?= e($cur['group']) ?></p>
        <h1><?= e($cur['label']) ?></h1>
        <p class="muted"><?= e($cur['desc']) ?></p>
      </div>
    </div>
    <?php endif; ?>

    <?php if (!$me): ?>
    <div class="gc-note" role="status"><b>Du bist nicht angemeldet.</b> Persönliche Bereiche (Profil, Freunde, Clubs …) öffnen sich nach dem Login mit deiner GhostID. <a class="btn btn-gold" href="admin.php?next=<?= e(urlencode($self . $next)) ?>">🔒 Anmelden</a></div>
    <?php elseif (!$canUse): ?>
    <div class="gc-note" role="status"><b>Für <?= e(GC_NAME) ?> fehlt dir noch das Recht.</b> Furry, LGBTQIA+ und die Hinweise kannst du trotzdem nutzen; frag bei der Verwaltung nach dem Recht „GhostCommunity“.</div>
    <?php elseif ($linked && !$cur): ?>
    <div class="gc-note gc-ok" role="status"><b>Deine GhostID ist mit der App VRC Nexus verbunden.</b> Profil, Folgen, Gemerkt und Clubs sind hier dieselben wie in der App.</div>
    <?php endif; ?>
    <p class="gc-live" id="gcLive" role="status" aria-live="polite"></p>

    <?php if (!$cur): ?>
    <?php foreach ($menu as $gk => [$gi, $gl, $items]): $sizes = gc_tile_sizes(count($items)); ?>
    <section class="gc-sec" id="g-<?= e($gk) ?>" aria-labelledby="gh-<?= e($gk) ?>">
      <h2 class="sec" id="gh-<?= e($gk) ?>"><span aria-hidden="true"><?= $gi ?></span> <?= e($gl) ?></h2>
      <div class="gc-grid nx-masonry">
        <?php foreach ($items as $n => [$id, $ic, $l, $t, $kind, $d, $perm]): ?>
        <a class="gc-card <?= $szOf($sizes[$n]) ?><?= $kind === 'soon' ? ' gc-soon' : '' ?>" href="<?= e(gc_url($id)) ?>"><div class="bd"><h3><span aria-hidden="true"><?= $ic ?></span> <?= e($l) ?></h3><p class="muted"><?= e($d) ?></p>
          <p class="gc-go"><?php if ($kind === 'soon'): ?><span class="gc-badge"><?= e($stage($t)) ?></span><?php elseif (($kind === 'app' || $perm === 'login') && !$canUse): ?>🔒 <?= $me ? 'Recht nötig' : 'Anmeldung nötig' ?> →<?php else: ?>Öffnen →<?php endif; ?></p></div></a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endforeach; ?>

    <?php else: $id = $cur['id']; $ic = $cur['icon']; $l = $cur['label']; $d = $cur['desc']; $sz = 'sz-xl'; ?>
    <section class="gc-sec gc-view" aria-label="<?= e($l) ?>">
      <div class="gc-grid nx-masonry">
        <?php if ($cur['kind'] === 'soon'): ?>
          <div class="gc-card gc-soon sz-xl" id="s-<?= e($id) ?>"><div class="bd"><h3><span aria-hidden="true"><?= $ic ?></span> <?= e($l) ?></h3><p class="muted"><?= e($d) ?></p><p><span class="gc-badge"><?= e($stage($cur['to'])) ?></span></p><p class="muted">Dieser Bereich ist noch in Arbeit und wird hier freigeschaltet, sobald er fertig ist.</p></div></div>
        <?php elseif ($cur['kind'] === 'app'): ?>
          <?php if ($id === 'profile'): ?>
          <div class="gc-card gc-appcard sz-xl" id="a-profile" tabindex="-1" aria-labelledby="ah-profile"><div class="bd">
            <h3 id="ah-profile"><span aria-hidden="true">👤</span> Community-Profil</h3>
            <p class="muted">Dein <?= e(GC_PROFILE) ?> mit der GhostID – das sehen andere in der Community und in der App.</p>
            <?php if ($canUse): ?>
            <div class="gc-pane" data-pane="profile" aria-busy="true"><p class="muted">Lädt …</p></div>
            <?php else: ?>
            <p class="gc-go"><?= $me ? '🔒 Recht „GhostCommunity“ nötig' : '🔒 Anmeldung mit GhostID nötig' ?></p>
            <?php endif; ?>
          </div></div>
          <?= $xBlock ?>
          <div class="gc-card gc-webprofile sz-xl" id="webprofile" tabindex="-1" aria-labelledby="ah-web"><div class="bd">
            <h3 id="ah-web"><span aria-hidden="true">🌐</span> Profilseite der Webseite</h3>
            <p class="muted">Deine freiwillige, öffentliche Profilseite auf GhostNode (dieselbe wie unter „Mein Bereich → Öffentliches Profil“) – hier ansehen und bearbeiten. Das ist eine eigene Seite mit eigenen Angaben, getrennt vom Community-Profil.</p>
            <?php if (!$me): ?>
            <p class="gc-go">🔒 Anmeldung nötig</p>
            <?php else:
                require_once __DIR__ . '/inc/modules/me.php';
                $wp = me_get((int)$me['id']); ?>
              <?php if (($_GET['saved'] ?? '') === '1' && $webErr === ''): ?><p class="gc-ok-msg" role="status">✓ Profil gespeichert.</p><?php endif; ?>
              <?php if ($webErr !== ''): ?><p class="gc-err" role="alert">⚠ <?= e($webErr) ?></p><?php endif; ?>
              <p class="gc-name"><?php if ($wp['public'] && $wp['slug'] !== ''): ?><b>Öffentlich</b> unter <a href="u/<?= e(rawurlencode($wp['slug'])) ?>" target="_blank" rel="noopener">/u/<?= e($wp['slug']) ?></a><?php else: ?><b>Nicht öffentlich</b> – niemand sieht ein Profil.<?php endif; ?></p>
              <?php if (trim((string)($wp['d']['bio'] ?? '')) !== ''): ?><p class="gc-bio"><?= e((string)$wp['d']['bio']) ?></p><?php endif; ?>
              <?= me_profile_form((int)$me['id'], ['gcweb' => 'profile'], $webIn, ' action="community.php?v=profile#webprofile"', true) ?>
            <?php endif; ?>
          </div></div>
          <?php else: ?>
          <div class="gc-card gc-appcard sz-xl" id="a-<?= e($id) ?>" tabindex="-1" aria-labelledby="ah-<?= e($id) ?>"><div class="bd">
            <h3 id="ah-<?= e($id) ?>"><span aria-hidden="true"><?= $ic ?></span> <?= e($l) ?></h3>
            <p class="muted"><?= e($d) ?></p>
            <?php if ($canUse): ?>
            <div class="gc-pane" data-pane="<?= e($id) ?>" aria-busy="true"><p class="muted">Lädt …</p></div>
            <?php else: ?>
            <p class="gc-go"><?= $me ? '🔒 Recht „GhostCommunity“ nötig' : '🔒 Anmeldung mit GhostID nötig' ?></p>
            <?php endif; ?>
          </div></div>
          <?php endif; ?>
        <?php elseif ($id === 'lgbtq'): ?>
          <div class="gc-card sz-xl" id="lgbtqia" tabindex="-1" aria-labelledby="lgbtqiaH"><div class="bd">
            <h3 id="lgbtqiaH"><span aria-hidden="true">🏳️‍🌈</span> LGBTQIA+ – Safe Space</h3>
            <p>Hier gilt: Du bist willkommen, so wie du bist. Niemand muss etwas über sich verraten – Angaben zu Identität oder Pronomen sind immer freiwillig und werden später pro Feld nur so weit gezeigt, wie du es wählst.</p>
            <ul class="gc-list">
              <li>Kein Outing: Persönliches anderer wird nicht ohne deren Einverständnis weitergegeben.</li>
              <li>Kein Hass, keine Abwertung – gegen queere Menschen genauso wenig wie gegen andere.</li>
              <li>Etwas Unangenehmes gesehen? Melden oder blockieren – Meldungen mit dem Grund „Hass gegen queere oder Furry-Menschen“ stehen bei der Moderation ganz oben.</li>
              <li>Clubs können sich als <b>🏳️‍🌈 Safe Space</b> kennzeichnen (Filter in der <a href="<?= e(gc_url('clubs')) ?>&amp;safe=1">Club-Liste</a>), Termine als <b>Pride</b> (Filter im <a href="<?= e(gc_url('calendar')) ?>&amp;pride=1">Event-Kalender</a>).</li>
              <li>Freiwillige Angaben zu Pronomen und Identität: unten, nur mit deiner ausdrücklichen Einwilligung.</li>
            </ul>
            <?php if ($canUse): ?>
            <h4 id="queerH">Meine freiwilligen Angaben</h4>
            <div class="gc-pane" data-pane="queer" aria-busy="true" aria-labelledby="queerH"><p class="muted">Lädt …</p></div>
            <?php else: ?>
            <p class="muted">Freiwillige Angaben (Pronomen, Identität) gibt es nach der Anmeldung mit GhostID. Sie sind nie Pflicht und werden nur nach ausdrücklicher Einwilligung gespeichert (Art. 9 DSGVO).</p>
            <?php endif; ?>
            <h4>Hilfe und Beratung</h4>
            <p class="muted">Öffentliche Stellen in Deutschland und Europa. Die Links führen auf fremde Seiten; wir setzen kein Tracking ein. Im Notfall: Notruf 112.</p>
            <ul class="gc-links">
              <?php foreach (gc_help_links() as [$n, $desc, $url, $reg]): ?>
              <li><a href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer"><b><?= e($n) ?></b> <span class="gc-reg"><?= e($reg) ?></span><span class="gc-ext" aria-hidden="true"> ↗</span></a><span class="muted"><?= e($desc) ?></span></li>
              <?php endforeach; ?>
            </ul>
          </div></div>
        <?php else: /* reuse: vorhandene Seite – eigene Ansicht mit Einstiegen */ ?>
          <?php $links = $id === 'furry'
              ? [['🐾', 'Furry Hub öffnen', 'Fursona, Spiele, Cons und Fluffogotchi.', 'furhub.php'], ['🔗', 'Community-Links', 'Gruppen, Server und Seiten der Furry-Community.', 'furhub.php#community']]
              : [['🛡', 'Moderation öffnen', 'Beiträge und Meldungen der Community in VRC Nexus Web moderieren.', $cur['to']]]; ?>
          <?php foreach ($links as $k => [$li, $ll, $ld, $lh]): ?>
          <a class="gc-card <?= count($links) === 1 ? 'sz-xl' : 'sz-m' ?>" href="<?= e($lh) ?>"><div class="bd"><h3><span aria-hidden="true"><?= $li ?></span> <?= e($ll) ?></h3><p class="muted"><?= e($ld) ?></p><p class="gc-go">Öffnen →</p></div></a>
          <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($id === 'voice' && $canUse): ?>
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
      </div>
    </section>
    <?php endif; ?>
  </main>
</div>
</div>
<script src="assets/js/community.js?v=<?= filemtime(__DIR__ . '/assets/js/community.js') ?>"></script>
<?php if ($canUse && $isApp): ?><script src="assets/js/community-app.js?v=<?= filemtime(__DIR__ . '/assets/js/community-app.js') ?>"></script>
<?php if ($view === 'rooms'): ?><script src="assets/js/community-rooms.js?v=<?= filemtime(__DIR__ . '/assets/js/community-rooms.js') ?>"></script><?php endif; endif; ?>
<?php if ($canUse && $vwReady && $view === 'voice'): ?><script src="assets/js/voiceweb.js?v=<?= filemtime(__DIR__ . '/assets/js/voiceweb.js') ?>"></script><?php endif; ?>
</body></html>
