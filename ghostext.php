<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🧩 GhostExtensions – Integrations-Manager für GhostChat (inc/modules/ghostext.php, Plan docs/ghostextensions-plan.md). Drei Teile:
 *   ?api=<pfad>   REST-Schnittstelle für Element (Rewrite /_matrix/integrations/v1/* → hier): register, account, account/logout, terms
 *                 + eigene Endpunkte der Oberfläche gx/info, gx/widget, gx/removed (Bearer-Token, keine Cookies)
 *   ?v=w&k=…      Widget-Seite (im Raum eingebettet): zeigt GhostPad-Dokument / GhostCloud-Ordner; der Link steht im „#“-Teil
 *   sonst         Oberfläche im Element-Fenster (Iframe von chat.<domain>): Erweiterungen hinzufügen/entfernen über postMessage
 * Einbetten nur aus https://chat.<domain> (frame-ancestors); keine Anmeldung der Webseite nötig.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/ghostext.php';

$chat = '';
try { $chat = gx_chat_origin(); } catch (Throwable $e) { $chat = ''; }
header_remove('X-Frame-Options');   // ersetzt durch frame-ancestors (nur chat.<domain>)
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header_remove('Content-Security-Policy-Report-Only');

if (isset($_GET['api'])) {
    header('Content-Security-Policy: default-src \'none\'; frame-ancestors \'none\'');
    $h = ['authorization' => (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''), 'origin' => (string)($_SERVER['HTTP_ORIGIN'] ?? '')];
    $q = $_GET; unset($q['api']);
    // Pfad: bei /_matrix/integrations/v1/… aus der echten Adresse (ein „api=“ in der Abfrage kann ihn nicht umbiegen), sonst ?api= (eigene Oberfläche)
    $ru = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    $path = str_starts_with($ru, '/_matrix/integrations/v1') ? substr($ru, strlen('/_matrix/integrations/v1')) : (is_string($_GET['api']) ? $_GET['api'] : '');
    [$st, $hdr, $out] = gx_api((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), is_string($path) ? $path : '', $q, (string)file_get_contents('php://input', false, null, 0, 16384), $h);
    http_response_code($st);
    foreach ($hdr as $k => $v) header($k . ': ' . $v);
    if ($st === 204) exit;
    header('Content-Type: application/json');
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$fa = $chat !== '' ? $chat : "'none'";
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$css = '<link rel="stylesheet" href="assets/css/tokens.css"><link rel="stylesheet" href="assets/css/components.css"><link rel="stylesheet" href="assets/css/hig.css">'
    . '<link rel="stylesheet" href="assets/css/masonry.css"><link rel="stylesheet" href="assets/css/ghostext.css">';
$theme = ($_GET['theme'] ?? '') === 'light' ? 'light' : 'dark';

if (($_GET['v'] ?? '') === 'w') {
    // ---------- Widget-Seite ----------
    $kind = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
    $room = is_string($_GET['room'] ?? null) ? $_GET['room'] : '';
    $why = '';
    try { $why = gx_widget_page_reason($kind, $room); } catch (Throwable $ex) { $why = 'Interner Fehler.'; }
    $host = $why === '' ? gx_service_host(GX_KINDS[$kind][2]) : '';
    $frame = $why === '' && $kind === 'pad' ? 'https://' . $host : "'none'";
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; frame-src $frame; base-uri 'none'; form-action 'none'; frame-ancestors $fa");
    header('Content-Type: text/html; charset=utf-8');
    ?><!doctype html>
<html lang="de" data-gx-theme="<?= $e($theme) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GhostExtensions · Widget</title><?= $css ?></head>
<body class="gx gx-w" data-no-sitenav>
<main id="main" class="gx-wmain" data-gx-widget="<?= $why === '' ? $e($kind) : '' ?>" data-gx-host="<?= $e($host) ?>">
<?php if ($why !== ''): ?>
  <div class="gn-empty"><span class="gn-empty-i" aria-hidden="true">🧩</span><b>Nicht verfügbar</b><span><?= $e($why) ?></span></div>
<?php else: ?>
  <div class="gx-wbar"><span class="gx-wtitle" id="gx-title"><?= $e(GX_KINDS[$kind][0] . ' ' . GX_KINDS[$kind][1]) ?></span>
    <a class="gn-btn gn-btn-primary gn-btn-sm" id="gx-open" href="#" target="_blank" rel="noopener noreferrer" hidden>↗ In neuem Tab öffnen</a></div>
  <p class="gx-wmsg" id="gx-msg" role="status">Lädt …</p>
  <div class="gx-wframe" id="gx-frame"></div>
<?php endif; ?>
</main>
<script src="assets/js/ghostext.js" defer></script>
</body></html>
<?php
    exit;
}

// ---------- Oberfläche im Element-Fenster ----------
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors $fa");
header('Content-Type: text/html; charset=utf-8');
$why = '';
try { $why = gx_pause_reason(); } catch (Throwable $ex) { $why = 'Interner Fehler.'; }
?><!doctype html>
<html lang="de" data-gx-theme="<?= $e($theme) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GhostExtensions</title><?= $css ?></head>
<body class="gx" data-no-sitenav>
<main id="main" class="gx-main" data-gx-ui="1" data-gx-chat="<?= $e($chat) ?>">
  <header class="gx-head"><h1>🧩 GhostExtensions</h1><p class="gx-sub" id="gx-room">Matrix-Erweiterungsdienst von GhostNode für GhostChat – Erweiterungen für diesen Raum, keine Daten an Dritte.</p></header>
  <p class="gx-status" id="gx-status" role="status" aria-live="polite"><?= $why !== '' ? $e($why) : 'Verbinde …' ?></p>
  <div class="grid gx-grid" id="gx-cards" <?= $why !== '' ? 'hidden' : '' ?>>
    <section class="gn-card sz-m" id="gx-add" aria-labelledby="gx-add-h" hidden>
      <h2 class="gn-card-h" id="gx-add-h">Widget hinzufügen</h2>
      <form id="gx-form" novalidate>
        <div class="gn-field"><label for="gx-kind">Art</label><select class="gn-input" id="gx-kind" name="kind"></select></div>
        <p class="gx-hint" id="gx-hint"></p>
        <div class="gn-field"><label for="gx-url">Link</label><input class="gn-input" id="gx-url" name="url" type="url" inputmode="url" autocomplete="off" required maxlength="1000" placeholder="https://…"></div>
        <div class="gn-field"><label for="gx-title">Titel (optional)</label><input class="gn-input" id="gx-title" name="title" type="text" maxlength="60" autocomplete="off"></div>
        <p class="gx-note">Hinweis: Widgets sind auch in verschlüsselten Räumen <b>nicht</b> Ende-zu-Ende-verschlüsselt – alle im Raum sehen den Link.</p>
        <button class="gn-btn gn-btn-primary" type="submit" id="gx-submit">Hinzufügen</button>
      </form>
    </section>
    <section class="gn-card sz-m" id="gx-list" aria-labelledby="gx-list-h" hidden>
      <h2 class="gn-card-h" id="gx-list-h">Widgets von GhostExtensions in diesem Raum</h2>
      <ul class="gx-items" id="gx-items"></ul>
      <p class="gx-empty" id="gx-none">Noch keine.</p>
    </section>
    <section class="gn-card sz-xl" aria-labelledby="gx-soon-h">
      <h2 class="gn-card-h" id="gx-soon-h">Bald</h2>
      <p>⏳ Countdown/Event aus dem GhostCommunity-Kalender · 🔗 Link-Widget (nur eigene Seiten) · 📣 Ankündigungs- und 👋 Willkommens-Bot · Brücken-Schalter · Sticker</p>
    </section>
  </div>
</main>
<script src="assets/js/masonry.js" defer></script>
<script src="assets/js/ghostext.js" defer></script>
</body></html>
