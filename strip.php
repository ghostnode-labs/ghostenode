<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 GhostStrip (Darkroom-Beiträge mit Freigabe) – Ansicht für Besucher der Webseite. Logik: inc/modules/strip.php.
 *   GET ?m=<datei>&p=<id>  Bild-Proxy: nur mit vollem Tor (NSFW-Modus + Darkroom-Tor inkl. Zwei-Faktor), nur Dateien freigegebener Beiträge,
 *                          kein Zwischenspeicher (no-store) – Freigabe zurück, Not-Aus oder gelöschter Beitrag wirken sofort bzw. nach dem Export.
 *                          Blockierungen (beide Richtungen) gelten für Seite, Übersicht und Bild; jede Ablehnung hinter dem Tor ist dieselbe 404
 *   GET ?p=<id>            ein Beitrag (Ziel der Links aus Discord) – nur mit vollem Tor
 *   GET                    Übersicht; ohne Tor nur der Knopf „Freigabe zurücknehmen“ (falls an) – sonst nichts 18+
 *   POST act=optin|strip_optout  Freigabe an (nur mit Tor) / aus (immer, für sich selbst – auch aus einer Anmeldung ohne 2FA: TWOFA_NO2FA_FREE)
 *                          – CSRF + eigene Herkunft (guard_post)
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/core/brand.php';
require_once __DIR__ . '/inc/modules/strip.php';

ip_block_check();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow, noarchive, noimageindex');
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen/POST „Origin: null“ → Herkunftsprüfung lehnt ab; nach außen geht weiterhin nichts
auth_require_setup();
$me = current_user();
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// ---------------------------------------------------------------- Freigabe an/aus
if ($method === 'POST') {
    guard_post();   // angemeldet + CSRF + eigene Herkunft, sonst 403
    $act = (string)($_POST['act'] ?? '');
    $back = ($_POST['back'] ?? '') === 'strip' ? 'strip.php' : 'medien.php';
    if ($act === 'g18f_hint' && $me && strip_optin_on((int)$me['id'])) {   // Hinweis zur Freigabe gesehen – ohne eigene Freigabe eine unbekannte Aktion wie jede andere
        require_once __DIR__ . '/inc/modules/gwfeed.php';
        gwf_strip_hint_seen($me);
        header('Location: ' . $back, true, 303);
        exit;
    }
    try {
        if ($act !== 'optin' && $act !== STRIP_OPTOUT_ACT && $act !== 'optout') throw new StripError('Unbekannte Aktion.', 400);
        strip_optin_set($me, $act === 'optin');
        if ($act === 'optin' && ($_POST['hinweis'] ?? '') === '1' && setting('gwf_on', '0') === '1') {   // stand schon am Formular: nicht noch einmal fragen
            require_once __DIR__ . '/inc/modules/gwfeed.php';
            gwf_strip_hint_seen($me);
        }
        header('Location: ' . $back, true, 303);
    } catch (StripError $e) {
        render_notice_page($e->getCode() === 400 ? 400 : 403, '⛔', 'GhostStrip', $e->getMessage());
    }
    exit;
}
if ($method !== 'GET' && $method !== 'HEAD') { http_response_code(405); exit; }

$why = strip_viewer_reason($me);

// ---------------------------------------------------------------- Bild-Proxy
if (isset($_GET['m'])) {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    require_once __DIR__ . '/inc/modules/nexuswarn.php';
    if (nw_rate_over('strip-img|' . client_ip(), 600)) { http_response_code(429); header('Retry-After: 30'); exit; }
    $posts = $why === '' ? strip_web_posts(['id' => (string)($_GET['p'] ?? '')], $me) : [];
    $file = $posts ? strip_media_file($posts, (string)$_GET['m']) : null;
    if (!$file) { http_response_code($why === '' ? 404 : 403); header('Content-Type: text/plain; charset=utf-8'); exit; }
    header('Content-Type: ' . $file['mime']);
    header('Content-Length: ' . $file['size']);
    header('Content-Disposition: inline');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cross-Origin-Resource-Policy: same-origin');
    if ($method !== 'HEAD') readfile($file['path']);
    exit;
}

// ---------------------------------------------------------------- Seiten
if (!$me) { require_once __DIR__ . '/inc/modules/hebel18.php'; hb18_warn_exit($me, 'strip.php'); header('Location: admin.php?next=' . urlencode('strip.php' . (isset($_GET['p']) ? '?p=' . rawurlencode((string)$_GET['p']) : '')), true, 302); exit; }   // 🔞 Stufe 3: Gäste bekommen die Warnseite (kein Inhalt)
if ($why !== '') {
    if (!in_array($why, ['login', 'vorschau'], true)) audit('GhostStrip: Zugang verweigert', strip_reason_text($why), 'security', $me);
    if (strip_optin_on((int)$me['id'])) {   // eigene Freigabe zurücknehmen geht immer – sonst nichts 18+ ohne Tor
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
            . '<title>GhostStrip</title><link rel="stylesheet" href="assets/css/hud.css"></head><body><div class="wrapper"><div class="panel"><h1>' . gn_img(DR_IMG, 32) . ' GhostStrip</h1><p>'
            . e(strip_reason_text($why)) . '</p>' . strip_optin_form_html((int)$me['id'], 'strip') . '</div></div></body></html>';
        exit;
    }
    require_once __DIR__ . '/inc/modules/hebel18.php'; hb18_warn_exit($me, 'strip.php');   // ohne Altersprüfung: Seite „403 · 18+“
    render_notice_page(403, '⛔', 'Kein Zugang', strip_reason_text($why));
    exit;
}
$one = isset($_GET['p']) ? (string)$_GET['p'] : '';
$posts = $one !== '' ? (preg_match('/^[0-9a-f]{24}$/', $one) ? strip_web_posts(['id' => $one], $me) : []) : strip_web_posts(['limit' => 50], $me);
if ($one !== '' && !$posts) { render_notice_page(404, '🔞', 'GhostStrip', 'Diesen Beitrag gibt es nicht (mehr) – gelöscht oder nicht mehr freigegeben.'); exit; }
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="same-origin">
    <title>GhostStrip</title>
    <?php echo emoji_favicon('sicherheit'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/nsfw.css">
</head>
<body class="ns-body">
<?php auth_corner(); ?>
<div class="wrapper">
    <div class="nav-bar"><a href="medien.php" class="nav-back">&larr; ZU DEN MEDIEN</a></div>
    <header class="ns-head"><div><div class="hud-tag">Medien // NSFW</div><h1><?php echo gn_img(DR_IMG, 32); ?> GhostStrip</h1></div></header>
    <div class="nl-grid">
        <section class="panel sz-xl" aria-label="GhostStrip">
            <?php if ($one === ''): echo strip_optin_form_html((int)$me['id'], 'strip'); endif; ?>
            <?php if (!$posts): ?><div class="ns-empty">Noch keine freigegebenen Beiträge.</div>
            <?php elseif ($one !== ''): echo strip_card_html($posts[0], true);
            else: ?><div class="gs-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px"><?php foreach ($posts as $p) echo strip_card_html($p); ?></div><?php endif; ?>
        </section>
    </div>
</div>
</body>
</html>
