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
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !isset($_POST['gcweb']) && !isset($_POST['gcfury']) && !isset($_POST['gcpriv'])) {
    guard_post('community.use');   // angemeldet, eigene Herkunft + CSRF-Token, Recht – sonst Abbruch
    // Code für ein Mumble-Programm: dort moderiert das Konto mit seinen Sprach-Rechten außerhalb der Webseite → deren 2FA-Regel gilt schon hier
    if (($_POST['act'] ?? '') === 'voiceext_code') foreach (['voice.admin', 'voice.moderate'] as $p) if (can($p)) guard_post($p);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $me = current_user();
    session_write_close();
    require_once __DIR__ . '/inc/modules/ghostid.php';
    require_once __DIR__ . '/inc/modules/gchooks.php';
    $code = 200;
    try {
        $in = $_POST; unset($in['_files']); if ($_FILES) $in['_files'] = $_FILES;   // Datei-Uploads (z. B. Chiffretext) für die Module
        [$bucket, $perMin] = GC_RATE[gch_prefix((string)($_POST['act'] ?? ''))] ?? ['gc', 240];
        if (nw_rate_over($bucket . '|' . (int)$me['id'], $perMin)) { $code = 429; throw new GidError('Zu viele Anfragen – kurz warten.'); }
        if ((string)($_POST['act'] ?? '') === 'voiceweb_token') {   // 🎙 Sprachraum (Test): Einmal-Token für die Brücke (inc/modules/voiceweb.php)
            require_once __DIR__ . '/inc/modules/voiceweb.php';
            $out = vw_issue($me, (int)($_POST['channel'] ?? 0));
        } elseif ((string)($_POST['act'] ?? '') === 'voiceext_code') {   // 🎙 Code für ein Mumble-Programm (inc/modules/voiceext.php); Antwort no-store, der Code wird nirgends gespeichert
            require_once __DIR__ . '/inc/modules/voiceext.php';
            $out = vx_issue($me);
        } elseif ((string)($_POST['act'] ?? '') === 'voiceweb_channels') {   // Kanalbaum zur Auswahl (nur freigegebene Kanäle, nie 18+)
            require_once __DIR__ . '/inc/modules/voiceweb.php';
            $out = vw_channels($me);
        } else $out = gid_action($me, (string)($_POST['act'] ?? ''), $in);
    } catch (WaError $e) {
        $out = ['error' => $e->getMessage()]; $code = $e->status;
    } catch (NcError | NxError $e) {
        $out = ['error' => gid_msg($e->getMessage())]; if ($code === 200) $code = 400;
    } catch (Throwable $e) {
        error_log('community.php: ' . $e->getMessage());
        $out = ['error' => 'Serverfehler.']; $code = 500;
    }
    http_response_code($code);
    if (isset($out['__bin'])) { gch_send_bin((array)$out['__bin']); exit; }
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
// Furry (Ansicht „Furry“): Fursona speichern, Sichtbarkeit, Ref-Sheet (GhostDrop) – Formular-POST wie gcweb: guard_post() (angemeldet, Herkunft + CSRF),
// Konto nur aus der Sitzung, Recht community.use, gid_who() lehnt Gesperrte ab (inc/modules/furry.php, nie 18+).
$fyErr = ''; $fyIn = null;
const GC_FY_MSG = ['saved' => 'Fursona gespeichert.', 'vis' => 'Sichtbarkeit gespeichert.', 'ref' => 'Ref-Sheet gespeichert.', 'refdel' => 'Ref-Sheet entfernt.'];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['gcfury'])) {
    guard_post();
    $_GET['v'] = 'furry';
    try {
        require_once __DIR__ . '/inc/modules/furry.php';
        if (!$me || !can('community.use')) throw new FyDenied('Dafür fehlt dir das Recht „GhostCommunity“.');
        if (nw_rate_over('gcfury|' . (int)$me['id'], 30)) throw new FyError('Zu viele Anfragen – kurz warten.');
        gid_who($me);   // Sperren, Dienst-Konten, Recht
        $do = (string)$_POST['gcfury']; $code = '';
        if ($do === 'save') { fy_save($me, ['name' => $_POST['name'] ?? '', 'species' => $_POST['species'] ?? '', 'bio' => $_POST['bio'] ?? '', 'vis' => $_POST['vis'] ?? 'private',
                'colors' => [$_POST['c1'] ?? '', $_POST['c2'] ?? '', $_POST['c3'] ?? '']]); $code = 'saved'; }
        elseif ($do === 'vis') { fy_set_vis((int)$me['id'], (string)($_POST['vis'] ?? '')); $code = 'vis'; }
        elseif ($do === 'ref') { fy_ref_upload($me, is_array($_FILES['ref'] ?? null) ? $_FILES['ref'] : [], client_ip(), !empty($_POST['sfw'])); $code = 'ref'; }
        elseif ($do === 'refdel') { fy_ref_remove($me); $code = 'refdel'; }
        else throw new FyError('Unbekannte Aktion.');
        header('Location: community.php?v=furry&fm=' . $code . '#fursona', true, 303); exit;
    } catch (FyDenied | FyError | GidError $e) { $fyErr = $e->getMessage(); $fyIn = $_POST;
    } catch (Throwable $e) { error_log('community.php furry: ' . $e->getMessage()); $fyErr = 'Speichern fehlgeschlagen.'; $fyIn = $_POST; }
}
// Einwilligungen widerrufen – auch gesperrt oder ohne Recht „community.use“ (gcprivacy.php, gp_revoke_all); Konto nur aus der Sitzung
$gpErr = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['gcpriv'])) {
    guard_post();
    try {
        require_once __DIR__ . '/inc/modules/gcprivacy.php';
        gp_revoke_all((array)$me);
        header('Location: community.php?gpr=1', true, 303); exit;
    } catch (NcError $e) { $gpErr = $e->getMessage();
    } catch (Throwable $e) { error_log('community.php revoke: ' . $e->getMessage()); $gpErr = 'Speichern fehlgeschlagen.'; }
}
require_once __DIR__ . '/inc/modules/gchooks.php';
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
// Nach Inaktivität gesperrt: Hinweis mit Link nur für Berechtigte (inc/modules/auszeit18.php az18_reopen_due) – sonst steht nichts im HTML
$reopen = false;
if ($me) { try { require_once __DIR__ . '/inc/modules/auszeit18.php'; $reopen = az18_reopen_due($me); } catch (Throwable $e) { $reopen = false; } }
if ($reopen) header('Cache-Control: no-store, private');
if ($view === 'furry') { header('Cache-Control: no-store, private'); header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer'); }   // Suchanfragen und Fursona-Daten nie zwischenspeichern
$self = 'community.php';
$json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$direct = json_encode(gc_direct_data(), $json);
$stage = fn(string $t) => str_starts_with($t, 'Etappe') ? 'kommt in ' . $t : 'geplant';
$vwReady = false;
if ($canUse && $view === 'voice') { try { require_once __DIR__ . '/inc/modules/voiceweb.php'; $vwReady = vw_ready(); } catch (Throwable $e) { $vwReady = false; } }
$gcView = $canUse && $view !== '' && gch_view_file($view) !== '';   // eigene Ansicht eines Pakets (inc/views/gc/<id>.php) statt der Standardkarte
$gcHead = !$gcView || gch_view_head($view);                       // deren Kopfzeilen; gescheitert → Hinweis statt Ansicht, keine Skripte
$isApp = $cur && ($cur['kind'] === 'app' || $gcView);
// Schalter nicht erreichbar (gesperrt, ohne Recht), aber noch Einwilligungen erteilt → Karte zum Widerrufen
$gpOpen = [];
if ($me) {   // auch in „Ansicht als Rolle“: widerrufen geht immer
    try {
        require_once __DIR__ . '/inc/modules/gcprivacy.php';
        if (($gpOpen = gp_open((int)$me['id'])) && $canUse) { try { gid_viewer($me); $gpOpen = []; } catch (GidError $e) { /* gesperrt */ } }
    } catch (Throwable $e) { error_log('community.php consents: ' . get_class($e)); }
}
$title = $cur ? $cur['label'] . ' · ' . GC_NAME : GC_NAME;
$szOf = fn($s) => 'sz-' . (in_array($s, ['s', 'm', 'l', 'xl'], true) ? $s : 'm');
$next = $view === '' ? '' : '?v=' . rawurlencode($view);
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($title) ?> · GhostNode</title>
<meta name="description" content="<?= e(GC_NAME) ?> – Profil, Freunde, Clubs, Events und die Communities Furry und LGBTQIA+ an einem Ort, mit deiner GhostID.">
<?php echo wolf_favicon(); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/format.css">
<link rel="stylesheet" href="assets/css/hubside.css?v=<?= filemtime(__DIR__ . '/assets/css/hubside.css') ?>">
<link rel="stylesheet" href="assets/css/ghostcommunity.css?v=<?= filemtime(__DIR__ . "/assets/css/ghostcommunity.css") ?>">
<?php if ($gcView) foreach (gch_styles($view) as $gcCss => $gcMt): ?><link rel="stylesheet" href="<?= e($gcCss) ?>?v=<?= $gcMt ?>">
<?php endforeach; ?>
</head><body class="gc hs-page" data-gc-app="<?= $canUse ? '1' : '0' ?>" data-gc-view="<?= e($view) ?>"<?= $me && !empty($me['preview']) ? ' data-gc-preview="1"' : '' ?>>
<?php auth_corner(); ?>
<div class="wrapper gc-wrap hs-wrap">
<div class="hs-shell" id="hsShell">
  <aside class="hs-side" aria-label="<?= e(GC_NAME) ?> Navigation" data-gc-items="<?= e($direct) ?>">
    <button type="button" class="hs-side-toggle" id="hsToggle" aria-expanded="false" aria-controls="hsTabs"><span aria-hidden="true"><?php echo gn_ui('menue'); ?></span> <b>Menü</b></button>
    <nav class="hs-tabs" id="hsTabs" aria-label="Bereiche">
      <div class="gc-direct" role="search">
        <label for="gcQ">Direkt-Zugriff <kbd>Strg</kbd>+<kbd>D</kbd></label>
        <input type="search" id="gcQ" placeholder="Menüpunkt suchen …" autocomplete="off" spellcheck="false" aria-controls="gcRes" aria-keyshortcuts="Control+D">
        <ul id="gcRes" class="gc-res" aria-label="Treffer" hidden></ul>
        <p class="gc-hint" id="gcHint" role="status" aria-live="polite"></p>
      </div>
      <a href="<?= e(gc_url()) ?>" data-gc-id=""<?= $view === '' ? ' aria-current="page"' : '' ?>><span aria-hidden="true"><?= gn_wolf_img(20) ?></span><b>Übersicht</b></a>
      <?php foreach ($menu as $gk => [$gi, $gl, $items]): ?>
      <div class="hs-sgroup" role="group" aria-labelledby="hsSg-<?= e($gk) ?>">
        <div class="hs-shead" id="hsSg-<?= e($gk) ?>"><span aria-hidden="true"><?= gn_icon_html($gi, 'gcg:' . $gk, 20) ?></span><?= e($gl) ?></div>
        <?php foreach ($items as [$id, $ic, $l, $t, $kind, $d, $perm]): ?>
        <a href="<?= e(gc_url($id)) ?>" data-gc-id="<?= e($id) ?>"<?= $id === $view ? ' aria-current="page"' : '' ?>><span aria-hidden="true"><?= gn_icon_html($ic, 'gc:' . $id, 20) ?></span><b><?= e($l) ?></b><?php if ($kind === 'soon'): ?><small class="gc-tag">bald</small><?php endif; ?></a>
        <?php endforeach; ?>
      </div>
      <?php endforeach; ?>
    </nav>
  </aside>
  <main class="hs-main" id="gcMain">
    <?php if (!$cur): ?>
    <div class="gc-hero" id="top">
      <span class="gc-logo"><?= gn_wolf_img(72) ?></span>
      <div class="grow">
        <h1><?= e(GC_NAME) ?></h1>
        <p class="muted">Profil, Freunde, Clubs und Events an einem Ort – mit deiner GhostID, dazu Platz für Furry und LGBTQIA+. Wähle links oder hier einen Bereich.</p>
      </div>
    </div>
    <?php else: ?>
    <div class="gc-hero gc-hero-sm" id="top">
      <span class="gc-logo" aria-hidden="true"><?= gn_img(gn_img_key('gc:' . $cur['id']) ?? 'seite', 56, '', '', false) ?></span>
      <div class="grow">
        <p class="gc-crumb"><a href="<?= e(gc_url()) ?>">← <?= e(GC_NAME) ?></a> · <?= e($cur['group']) ?></p>
        <h1><?= e($cur['label']) ?></h1>
        <p class="muted"><?= e($cur['desc']) ?></p>
      </div>
    </div>
    <?php endif; ?>

    <?php if (!$me): ?>
    <div class="gc-note" role="status"><b>Du bist nicht angemeldet.</b> Persönliche Bereiche (Profil, Freunde, Clubs …) öffnen sich nach dem Login mit deiner GhostID. <a class="btn btn-gold" href="admin.php?next=<?= e(urlencode($self . $next)) ?>">Anmelden</a></div>
    <?php elseif (!$canUse): ?>
    <div class="gc-note" role="status"><b>Für <?= e(GC_NAME) ?> fehlt dir noch das Recht.</b> Furry, LGBTQIA+ und die Hinweise kannst du trotzdem nutzen; frag bei der Verwaltung nach dem Recht „GhostCommunity“.</div>
    <?php elseif ($linked && !$cur): ?>
    <div class="gc-note gc-ok" role="status"><b>Deine GhostID ist mit der App VRC Nexus verbunden.</b> Profil, Folgen, Gemerkt und Clubs sind hier dieselben wie in der App.</div>
    <?php endif; ?>
    <?php if ($reopen): ?>
    <div class="gc-note" role="status"><b>Nach Inaktivität gesperrt.</b> Wieder öffnen geht mit deinem Passwort. <a class="btn" href="auszeit18.php">Wieder öffnen</a></div>
    <?php endif; ?>
    <?php // R6b: der öffentliche Beitragsstrom lebt in GhostSocials; hier nur ein Link auf den eigenen Dienst (kein Fremd-Embed, kein Tracking). Alte Beiträge bleiben lesbar.
    $socUrl = '';
    if ($view === '' || in_array($view, ['following', 'saved'], true)) { try { require_once __DIR__ . '/inc/core/sitenav.php'; $socUrl = (string)(sitenav_service_urls()['social'] ?? ''); } catch (Throwable $e) { $socUrl = ''; } }
    if ($socUrl !== ''): ?>
    <div class="gc-note" role="note"><b><?= gn_wolf_img(22) ?> Kurze Beiträge und Fotos schreibst du jetzt in GhostSocials.</b> Der öffentliche Beitragsstrom der Community lebt dort im Fediverse – mit deiner GhostID, ohne neues Konto. Alte Beiträge hier bleiben lesbar.
      <a class="btn btn-gold" href="<?= e($socUrl) ?>" rel="noopener">Zu GhostSocials</a></div>
    <?php endif; ?>
    <?php if ($gpErr !== ''): ?><div class="gc-note" role="alert"><?= e($gpErr) ?></div><?php endif; ?>
    <?php if (isset($_GET['gpr']) && $me && !$gpOpen): ?><div class="gc-note gc-ok" role="status">Deine Einwilligungen sind widerrufen.</div><?php endif; ?>
    <?php if ($gpOpen): ?>
    <form class="gc-note" id="gcRevoke" method="post" action="community.php"><?= csrf_field() ?>
      <p><b>Deine Einwilligungen in GhostCommunity gelten noch.</b> Du kannst sie jederzeit widerrufen, auch ohne Zugang zu den Bereichen:</p>
      <ul><?php foreach ($gpOpen as $gpK): ?><li><?= e(GP_LABELS[$gpK]) ?></li><?php endforeach; ?></ul>
      <button class="btn btn-gold" name="gcpriv" value="off">Alle widerrufen</button></form>
    <?php endif; ?>
    <p class="gc-live" id="gcLive" role="status" aria-live="polite"></p>

    <?php if (!$cur): ?>
    <?php foreach ($menu as $gk => [$gi, $gl, $items]): $sizes = gc_tile_sizes(count($items)); ?>
    <section class="gc-sec" id="g-<?= e($gk) ?>" aria-labelledby="gh-<?= e($gk) ?>">
      <h2 class="sec" id="gh-<?= e($gk) ?>"><span aria-hidden="true"><?= gn_icon_html($gi, 'gcg:' . $gk, 24) ?></span> <?= e($gl) ?></h2>
      <div class="gc-grid nx-masonry">
        <?php foreach ($items as $n => [$id, $ic, $l, $t, $kind, $d, $perm]): ?>
        <a class="gc-card <?= $szOf($sizes[$n]) ?><?= $kind === 'soon' ? ' gc-soon' : '' ?>" href="<?= e(gc_url($id)) ?>"><div class="bd"><h3><span aria-hidden="true"><?= gn_icon_html($ic, 'gc:' . $id, 24) ?></span> <?= e($l) ?></h3><p class="muted"><?= e($d) ?></p>
          <p class="gc-go"><?php if ($kind === 'soon'): ?><span class="gc-badge"><?= e($stage($t)) ?></span><?php elseif (($kind === 'app' || $perm === 'login') && !$canUse): ?><?= $me ? 'Recht nötig' : 'Anmeldung nötig' ?> →<?php else: ?>Öffnen →<?php endif; ?></p></div></a>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endforeach; ?>

    <?php else: $id = $cur['id']; $ic = gn_img(gn_img_key('gc:' . $cur['id']) ?? 'seite', 24); $l = $cur['label']; $d = $cur['desc']; $sz = 'sz-xl'; ?>
    <section class="gc-sec gc-view" aria-label="<?= e($l) ?>">
      <div class="gc-grid nx-masonry">
        <?php if ($gcView): echo $gcHead ? gch_view($id, ['id' => $id, 'ic' => $ic, 'l' => $l, 'd' => $d, 'me' => $me]) : gch_view_error(); ?>
        <?php elseif ($cur['kind'] === 'soon'): ?>
          <div class="gc-card gc-soon sz-xl" id="s-<?= e($id) ?>"><div class="bd"><h3><span aria-hidden="true"><?= str_starts_with((string)$ic, "<") ? $ic : gn_sym((string)$ic) ?></span> <?= e($l) ?></h3><p class="muted"><?= e($d) ?></p><p><span class="gc-badge"><?= e($stage($cur['to'])) ?></span></p><p class="muted">Dieser Bereich ist noch in Arbeit und wird hier freigeschaltet, sobald er fertig ist.</p></div></div>
        <?php elseif ($cur['kind'] === 'app'): ?>
          <?php if ($id === 'profile'): ?>
          <div class="gc-card gc-appcard sz-xl" id="a-profile" tabindex="-1" aria-labelledby="ah-profile"><div class="bd">
            <h3 id="ah-profile"><span aria-hidden="true"><?= gn_emoji_img('👤', 22) ?></span> Community-Profil</h3>
            <p class="muted">Dein <?= e(GC_PROFILE) ?> mit der GhostID – das sehen andere in der Community und in der App.</p>
            <?php if ($canUse): ?>
            <div class="gc-pane" data-pane="profile" aria-busy="true"><p class="muted">Lädt …</p></div>
            <?php else: ?>
            <p class="gc-go"><?= $me ? 'Recht „GhostCommunity“ nötig' : 'Anmeldung mit GhostID nötig' ?></p>
            <?php endif; ?>
          </div></div>
          <?= $xBlock ?>
          <div class="gc-card gc-webprofile sz-xl" id="webprofile" tabindex="-1" aria-labelledby="ah-web"><div class="bd">
            <h3 id="ah-web"><span aria-hidden="true"><?= gn_emoji_img('🌐', 22) ?></span> Profilseite der Webseite</h3>
            <p class="muted">Deine freiwillige, öffentliche Profilseite auf GhostNode (dieselbe wie unter „Mein Bereich → Öffentliches Profil“) – hier ansehen und bearbeiten. Das ist eine eigene Seite mit eigenen Angaben, getrennt vom Community-Profil.</p>
            <?php if (!$me): ?>
            <p class="gc-go">Anmeldung nötig</p>
            <?php else:
                require_once __DIR__ . '/inc/modules/me.php';
                $wp = me_get((int)$me['id']); ?>
              <?php if (($_GET['saved'] ?? '') === '1' && $webErr === ''): ?><p class="gc-ok-msg" role="status">✓ Profil gespeichert.</p><?php endif; ?>
              <?php if ($webErr !== ''): ?><p class="gc-err" role="alert"><?= gn_ui('warnung') ?> <?= e($webErr) ?></p><?php endif; ?>
              <p class="gc-name"><?php if ($wp['public'] && $wp['slug'] !== ''): ?><b>Öffentlich</b> unter <a href="u/<?= e(rawurlencode($wp['slug'])) ?>" target="_blank" rel="noopener">/u/<?= e($wp['slug']) ?></a><?php else: ?><b>Nicht öffentlich</b> – niemand sieht ein Profil.<?php endif; ?></p>
              <?php if (trim((string)($wp['d']['bio'] ?? '')) !== ''): ?><p class="gc-bio"><?= e((string)$wp['d']['bio']) ?></p><?php endif; ?>
              <?= me_profile_form((int)$me['id'], ['gcweb' => 'profile'], $webIn, ' action="community.php?v=profile#webprofile"', true) ?>
            <?php endif; ?>
          </div></div>
          <?php else: ?>
          <div class="gc-card gc-appcard sz-xl" id="a-<?= e($id) ?>" tabindex="-1" aria-labelledby="ah-<?= e($id) ?>"><div class="bd">
            <h3 id="ah-<?= e($id) ?>"><span aria-hidden="true"><?= str_starts_with((string)$ic, "<") ? $ic : gn_sym((string)$ic) ?></span> <?= e($l) ?></h3>
            <p class="muted"><?= e($d) ?></p>
            <?php if ($canUse): ?>
            <div class="gc-pane" data-pane="<?= e($id) ?>" aria-busy="true"><p class="muted">Lädt …</p></div>
            <?php else: ?>
            <p class="gc-go"><?= $me ? 'Recht „GhostCommunity“ nötig' : 'Anmeldung mit GhostID nötig' ?></p>
            <?php endif; ?>
          </div></div>
          <?php endif; ?>
        <?php elseif ($id === 'lgbtq'): ?>
          <div class="gc-card sz-xl" id="lgbtqia" tabindex="-1" aria-labelledby="lgbtqiaH"><div class="bd">
            <h3 id="lgbtqiaH"><span aria-hidden="true"><?= gn_img('gc-regenbogen', 22) ?></span> LGBTQIA+ – Safe Space</h3>
            <p>Hier gilt: Du bist willkommen, so wie du bist. Niemand muss etwas über sich verraten – Angaben zu Identität oder Pronomen sind immer freiwillig und werden später pro Feld nur so weit gezeigt, wie du es wählst.</p>
            <ul class="gc-list">
              <li>Kein Outing: Persönliches anderer wird nicht ohne deren Einverständnis weitergegeben.</li>
              <li>Kein Hass, keine Abwertung – gegen queere Menschen genauso wenig wie gegen andere.</li>
              <li>Etwas Unangenehmes gesehen? Melden oder blockieren – Meldungen mit dem Grund „Hass gegen queere oder Furry-Menschen“ stehen bei der Moderation ganz oben.</li>
              <li>Clubs können sich als <b>Safe Space</b> kennzeichnen (Filter in der <a href="<?= e(gc_url('clubs')) ?>&amp;safe=1">Club-Liste</a>), Termine als <b>Pride</b> (Filter im <a href="<?= e(gc_url('calendar')) ?>&amp;pride=1">Event-Kalender</a>).</li>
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
        <?php elseif ($id === 'furry'): /* GhostCommunity Furry (inc/modules/furry.php) – Fursona, Suche, Clubs, Cons; jugendfrei, nie 18+ */
            $fyOwn = null; $fyRes = null; $fyClubs = []; $fyCons = []; $fyWho = null; $fyShown = ''; $fyOther = null;
            $fyLinks = []; $fyQ = ['q' => '', 'species' => '', 'color' => ''];
            require_once __DIR__ . '/inc/modules/furry.php';   // Konstanten (FY_VIS, FY_SEARCH_MAX …) auch für Gäste
            if ($canUse) {
                try {
                    require_once __DIR__ . '/inc/modules/furry.php';
                    $fyWho = gid_who($me);
                    $fyOwn = fy_own((int)$me['id']);
                    $fyClubs = fy_clubs($fyWho); $fyCons = fy_cons($fyWho);
                    if (isset($_GET['fs'])) {
                        foreach ($fyQ as $k => $_) $fyQ[$k] = mb_substr(trim((string)($_GET[$k] ?? '')), 0, 40);
                        try { $fyRes = fy_search($fyWho, $fyQ); } catch (FyError $e) { $fyErr = $fyErr !== '' ? $fyErr : $e->getMessage(); }
                    }
                } catch (Throwable $e) { error_log('community.php furry view: ' . $e->getMessage()); if ($fyErr === '') $fyErr = 'Furry lässt sich gerade nicht laden.'; }
                try { require_once __DIR__ . '/inc/modules/furry.php'; $fyLinks = fy_con_links(); } catch (Throwable $e) { $fyLinks = []; }
            }
            $fyF = fn(string $k, string $d = '') => e((string)(is_array($fyIn) ? ($fyIn[$k] ?? $d) : $d));
            $fyCol = fn(int $i) => (is_array($fyIn) ? (string)($fyIn['c' . ($i + 1)] ?? '') : (string)($fyOwn['colors'][$i] ?? '')) ?: ['#c9722d', '#f3e2c7', '#38d5e6'][$i];
            $fyVis = is_array($fyIn) ? (string)($fyIn['vis'] ?? 'private') : (string)($fyOwn['vis'] ?? 'private');
            $fySw = function (string $hex): string { return preg_match('/^#[0-9a-f]{6}$/i', $hex) ? '<svg class="fy-sw" width="18" height="18" viewBox="0 0 18 18" role="img" aria-label="Farbe ' . e($hex) . '"><rect width="18" height="18" rx="4" fill="' . e($hex) . '" stroke="currentColor" stroke-opacity=".4"/></svg>' : ''; }; ?>
          <div class="gc-card sz-xl" id="fursona" tabindex="-1" aria-labelledby="fursonaH"><div class="bd">
            <h3 id="fursonaH"><span aria-hidden="true"><?= gn_img('fuchs', 22) ?></span> Meine Fursona</h3>
            <p class="muted">Dieselbe Fursona wie im Furry Hub – hier legst du fest, wer sie in GhostCommunity sieht. Standard ist „nur ich“. Im Furry Hub bleibt deine Fursona dort sichtbar, wo du sie schon veröffentlicht hast. Alles hier ist jugendfrei.</p>
            <?php if (isset(GC_FY_MSG[$_GET['fm'] ?? '']) && $fyErr === ''): ?><p class="gc-ok-msg" role="status">✓ <?= e(GC_FY_MSG[$_GET['fm']]) ?></p><?php endif; ?>
            <?php if ($fyErr !== ''): ?><p class="gc-err" role="alert"><?= gn_ui('warnung') ?> <?= e($fyErr) ?></p><?php endif; ?>
            <?php if (!$canUse): ?>
            <p class="gc-go"><?= $me ? 'Recht „GhostCommunity“ nötig' : 'Anmeldung mit GhostID nötig' ?></p>
            <?php else: ?>
            <form method="post" action="community.php?v=furry#fursona" class="gc-form fy-form">
              <input type="hidden" name="gcfury" value="save">
              <label for="fyName">Name der Fursona</label>
              <input id="fyName" name="name" maxlength="40" required value="<?= $fyF('name', (string)($fyOwn['name'] ?? '')) ?>">
              <label for="fySpecies">Art (z. B. Fuchs, Wolf, Drache)</label>
              <input id="fySpecies" name="species" maxlength="40" value="<?= $fyF('species', (string)($fyOwn['species'] ?? '')) ?>">
              <label for="fyBio">Kurzbeschreibung</label>
              <textarea id="fyBio" name="bio" rows="3" maxlength="500"><?= $fyF('bio', (string)($fyOwn['bio'] ?? '')) ?></textarea>
              <fieldset class="fy-cols"><legend>Farben</legend>
                <label for="fyC1">Hauptfarbe</label><input type="color" id="fyC1" name="c1" value="<?= e($fyCol(0)) ?>">
                <label for="fyC2">Zweitfarbe</label><input type="color" id="fyC2" name="c2" value="<?= e($fyCol(1)) ?>">
                <label for="fyC3">Akzent</label><input type="color" id="fyC3" name="c3" value="<?= e($fyCol(2)) ?>">
              </fieldset>
              <label for="fyVis">Wer sieht sie in GhostCommunity?</label>
              <select id="fyVis" name="vis">
                <?php foreach (FY_VIS as $vk => $vl): ?><option value="<?= e($vk) ?>"<?= $vk === $fyVis ? ' selected' : '' ?>><?= e($vl) ?></option><?php endforeach; ?>
              </select>
              <p class="muted">Nur bei „Alle angemeldeten Nutzer“ taucht deine Fursona in der Suche auf. Pronomen und andere persönliche Angaben zeigt die Suche nie.</p>
              <div class="gc-row"><button class="btn btn-gold" type="submit">Speichern</button></div>
            </form>
            <?php if ($fyOwn): ?>
            <h4>Ref-Sheet</h4>
            <?php if ($fyOwn['ref'] !== ''): ?><p><img class="gc-img" src="<?= e($fyOwn['ref']) ?>" alt="Ref-Sheet von <?= e($fyOwn['name']) ?>" loading="lazy"></p>
            <form method="post" action="community.php?v=furry#fursona" class="gc-row"><input type="hidden" name="gcfury" value="refdel"><button class="btn" type="submit">Ref-Sheet entfernen</button></form>
            <?php elseif ($fyOwn['has_ref']): ?><p class="muted">Dein Ref-Sheet ist gerade nicht erreichbar (gesperrt, abgelaufen oder der Upload-Dienst ist aus).</p><?php endif; ?>
            <form method="post" action="community.php?v=furry#fursona" enctype="multipart/form-data" class="gc-form fy-form">
              <input type="hidden" name="gcfury" value="ref">
              <label for="fyRef">Neues Ref-Sheet (PNG, JPEG, WebP oder GIF, höchstens 5 MB) – wird bei GhostDrop gespeichert</label>
              <input type="file" id="fyRef" name="ref" accept="image/png,image/jpeg,image/webp,image/gif" required>
              <label class="fy-check"><input type="checkbox" name="sfw" value="1" required> Das Bild ist jugendfrei (keine 18+-Inhalte).</label>
              <div class="gc-row"><button class="btn" type="submit">Hochladen</button></div>
            </form>
            <?php else: ?><p class="muted">Speichere zuerst deine Fursona, dann kannst du ein Ref-Sheet hochladen.</p><?php endif; ?>
            <?php endif; ?>
          </div></div>

          <div class="gc-card sz-xl" id="fursuche" tabindex="-1" aria-labelledby="fursucheH"><div class="bd">
            <h3 id="fursucheH"><span aria-hidden="true"><?= gn_emoji_img('🔍', 22) ?></span> Fursona-Suche</h3>
            <p class="muted">Findet nur Fursonas, deren Besitzer „Alle angemeldeten Nutzer“ gewählt haben. Höchstens <?= (int)FY_SEARCH_MAX ?> Treffer, <?= (int)FY_SEARCH_PER_MIN ?> Suchen pro Minute.</p>
            <?php if (!$canUse): ?>
            <p class="gc-go"><?= $me ? 'Recht „GhostCommunity“ nötig' : 'Anmeldung mit GhostID nötig' ?></p>
            <?php else: ?>
            <form method="get" action="community.php#fursuche" class="gc-form fy-form" role="search">
              <input type="hidden" name="v" value="furry"><input type="hidden" name="fs" value="1">
              <label for="fsQ">Name</label><input id="fsQ" name="q" maxlength="40" value="<?= e($fyQ['q']) ?>" autocomplete="off">
              <label for="fsS">Art</label><input id="fsS" name="species" maxlength="40" value="<?= e($fyQ['species']) ?>" autocomplete="off">
              <label for="fsC">Farbe (Wort wie „rot“, „blau“, „grau“ oder #rrggbb)</label><input id="fsC" name="color" maxlength="20" value="<?= e($fyQ['color']) ?>" list="fsCw" autocomplete="off">
              <datalist id="fsCw"><?php foreach (FY_COLOR_WORDS as $cw): ?><option value="<?= e($cw) ?>"><?php endforeach; ?></datalist>
              <div class="gc-row"><button class="btn btn-gold" type="submit">Suchen</button></div>
            </form>
            <?php if ($fyRes !== null): ?>
            <p class="muted" role="status"><?= count($fyRes['items']) ?> Treffer<?= count($fyRes['items']) >= (int)FY_SEARCH_MAX ? ' (mehr Treffer: Suche eingrenzen)' : '' ?></p>
            <ul class="gc-clubs fy-hits">
              <?php foreach ($fyRes['items'] as $h): ?>
              <li><p class="gc-name"><b><?= e($h['name']) ?></b><?= $h['species'] !== '' ? ' · ' . e($h['species']) : '' ?> <span class="muted">von <a href="community.php?v=profile&amp;id=<?= e(rawurlencode(nx_cid_out($h['id']))) ?>"><?= e($h['owner']) ?></a></span></p>
                <p class="fy-sws"><?php foreach ($h['colors'] as $hc): ?><?= $fySw($hc) ?><?php endforeach; ?><span class="muted"> <?= e(implode(', ', $h['words'])) ?></span></p>
                <?php if ($h['bio'] !== ''): ?><p class="muted"><?= e($h['bio']) ?></p><?php endif; ?></li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php endif; ?>
          </div></div>

          <div class="gc-card sz-m" id="furclubs" tabindex="-1" aria-labelledby="furclubsH"><div class="bd">
            <h3 id="furclubsH"><span aria-hidden="true"><?= gn_emoji_img('🐾', 22) ?></span> Furry-Clubs</h3>
            <?php if (!$canUse): ?><p class="gc-go"><?= $me ? 'Recht „GhostCommunity“ nötig' : 'Anmeldung mit GhostID nötig' ?></p>
            <?php elseif (!$fyClubs): ?><p class="muted">Noch kein Club mit dem Thema „Furry“. Lege unter <a href="community.php?v=clubs">Clubs</a> einen an und wähle das Thema „Furry“.</p>
            <?php else: ?><ul class="gc-clubs"><?php foreach ($fyClubs as $c): ?>
              <li><p class="gc-name"><b><?= e($c['name']) ?></b> <span class="muted">· <?= (int)$c['members'] ?> Mitglieder<?= $c['upcoming'] ? ' · ' . (int)$c['upcoming'] . ' Termine' : '' ?></span></p><?php if ($c['descr'] !== ''): ?><p class="muted"><?= e(mb_substr($c['descr'], 0, 140)) ?></p><?php endif; ?></li>
            <?php endforeach; ?></ul><p class="muted"><a href="community.php?v=clubs">Alle Clubs ansehen und beitreten →</a></p><?php endif; ?>
          </div></div>

          <div class="gc-card sz-m" id="furcons" tabindex="-1" aria-labelledby="furconsH"><div class="bd">
            <h3 id="furconsH"><span aria-hidden="true"><?= gn_emoji_img('🎪', 22) ?></span> Nächste Cons</h3>
            <?php if (!$canUse): ?><p class="gc-go"><?= $me ? 'Recht „GhostCommunity“ nötig' : 'Anmeldung mit GhostID nötig' ?></p>
            <?php else: ?>
              <?php if ($fyCons): ?><ul class="gc-events"><?php foreach (array_slice($fyCons, 0, 8) as $ev): ?>
                <li><p class="gc-name"><b><?= e($ev['title']) ?></b> <span class="muted">· <?= e(date('d.m.Y H:i', (int)$ev['starts'])) ?><?= !empty($ev['club']) ? ' · ' . e($ev['club']['name']) : '' ?></span></p><?php if ($ev['place'] !== ''): ?><p class="muted"><?= gn_ui('ort') ?> <?= e($ev['place']) ?></p><?php endif; ?></li>
              <?php endforeach; ?></ul><p class="muted"><a href="community.php?v=calendar">Im Event-Kalender ansehen →</a></p>
              <?php else: ?><p class="muted">Noch keine Con-Termine im Kalender. Clubs können Events mit dem Tag „Con“ eintragen.</p><?php endif; ?>
              <?php if ($fyLinks): ?><details><summary>Con-Links aus dem Furry Hub</summary><ul class="gc-plinks"><?php foreach (array_slice($fyLinks, 0, 12) as $l): ?>
                <li><a href="<?= e($l['url']) ?>" target="_blank" rel="noopener noreferrer"><?= gn_sym((string)$l['icon']) ?> <?= e($l['title']) ?><span class="gc-ext" aria-hidden="true"> ↗</span></a></li>
              <?php endforeach; ?></ul></details><?php endif; ?>
            <?php endif; ?>
          </div></div>

          <a class="gc-card sz-xl" href="furhub.php"><div class="bd"><h3><span aria-hidden="true"><?= gn_emoji_img('🐾', 22) ?></span> Furry Hub öffnen</h3><p class="muted">Fursona-Baukasten, Spiele, Fluffogotchi, Cons und Community-Links.</p><p class="gc-go">Öffnen →</p></div></a>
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
            <h3 id="vwH"><span aria-hidden="true"><?= gn_emoji_img('🎙', 22) ?></span> Sprachraum (Test)</h3>
            <p class="muted">GhostVoice im Browser – Kanal wählbar, Push-to-Talk. Verbindung verschlüsselt (TLS), nicht Ende-zu-Ende. Das Mikrofon wird erst beim ersten Sprechen angefragt.</p>
            <?php if (!$vwReady): ?>
            <p class="gc-go">Noch nicht eingerichtet (Server: <code>ghostnode voice web install</code>).</p>
            <?php else: ?>
            <div class="vw-chan"><label for="vwChan">Kanal</label><select id="vwChan" aria-describedby="vwState"><option value="0">Standardkanal</option></select></div>
            <div class="vw-bar" role="group" aria-label="Sprachraum steuern">
              <button type="button" class="btn btn-gold" id="vwConnect">Verbinden</button>
              <button type="button" class="btn vw-ptt" id="vwPtt" aria-pressed="false" aria-keyshortcuts="Space" disabled>Gedrückt halten zum Sprechen</button>
              <button type="button" class="btn" id="vwMute" aria-pressed="false" aria-keyshortcuts="M" disabled>Mikro: an</button>
              <button type="button" class="btn" id="vwDeaf" aria-pressed="false" aria-keyshortcuts="D" disabled>Lautsprecher: an</button>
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
<?php endif; if ($canUse && $view !== '' && $gcHead): foreach (gch_scripts($view) as $gcJs => $gcMt): ?><script src="<?= e($gcJs) ?>?v=<?= $gcMt ?>"></script>
<?php endforeach; endif; if ($canUse && $isApp): ?><?php if ($view === 'rooms'): ?><script src="assets/js/community-rooms.js?v=<?= filemtime(__DIR__ . '/assets/js/community-rooms.js') ?>"></script><?php endif; endif; ?>
<?php if ($canUse && $vwReady && $view === 'voice'): ?><script src="assets/js/voiceweb.js?v=<?= filemtime(__DIR__ . '/assets/js/voiceweb.js') ?>"></script><?php endif; ?>
</body></html>
