<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔗 GhostLinks – Aufruf eines Kurzlinks (inc/modules/ghostlinks.php). Eigene Umsetzung.
 *
 *   Kurz-Domain (vhost aus „ghostnode links einrichten“):  /kürzel   /kürzel+ (Vorschau)   /_melden   / (→ links.php)   /home, /index.php … (GL_SEITEN → Webseite)
 *   Hauptdomain:  l/kürzel · l.php?c=kürzel[&p=1]   und  l.php?w=kürzel – nur hier das Tor für Links mit Altersprüfung.
 *
 * Kurz-Domain: keine Sitzung, keine Cookies, keine anderen Seiten. Antworten immer noindex, no-store, ohne Referrer.
 */
require_once __DIR__ . '/inc/core/site.php';
require_once __DIR__ . '/inc/modules/ghostlinks.php';

$short = gl_short_request();
$q = fn(string $k) => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
$p = fn(string $k) => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
$h = fn($v) => e((string)$v);
$post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$head = ($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header_remove('Content-Security-Policy-Report-Only');
// form-action lässt http(s) zu: nach der Passwort-Eingabe folgt die Weiterleitung auf das fremde Ziel
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self' https: http:");
if ($short) header_remove('Strict-Transport-Security');   // setzt nginx dort selbst – ohne includeSubDomains

$site = gl_site();
$base = $short ? '' : rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/l.php'))), '/');
$css = $short ? '/gl.css' : $base . '/assets/css/ghostlinks-short.css';
$self = $short ? '/' : $base . '/l.php';

/** schlichte Seite ohne Menü, ohne Skripte */
$page = function (int $code, string $title, string $body) use ($css, $site, $h, $short): void {
    // Hauptdomain mit Anmeldung: Sitzung laden, damit „Ansicht als Rolle“ auch hier ihren Ausgang zeigt (Kurz-Domain: nie eine Sitzung)
    if (!$short && auth_has_cookie()) { require_once __DIR__ . '/inc/core/auth.php'; current_user(); }
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="de" data-no-sitenav><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
        . '<title>' . $h($title) . ' · GhostLinks</title><link rel="stylesheet" href="' . $h($css) . '"></head><body><main id="main">' . $body
        . '</main><footer><a href="' . $h($site) . '/">GhostNode</a><a href="' . $h($site) . '/impressum.php">Impressum</a><a href="' . $h($site) . '/datenschutz.php#ghostlinks">Datenschutz</a></footer></body></html>';
    exit;
};
$none = function (string $why) use ($page): void {
    $page($why === 'unknown' ? 404 : 410, 'Nicht verfügbar', '<h1>Dieser Link ist nicht verfügbar</h1><p>' . ($why === 'unknown' ? 'Unter dieser Adresse gibt es keinen Kurzlink.' : 'Er ist abgelaufen oder wurde entfernt.') . '</p>');
};

// ---------- Startseite / Melden ----------
$view = $short ? (string)($_SERVER['GN_LINKS_VIEW'] ?? '') : (isset($_GET['melden']) ? 'melden' : '');
$code = $short ? (string)($_SERVER['GN_LINKS_CODE'] ?? '') : ($q('w') !== '' ? $q('w') : $q('c'));
$preview = $short ? (string)($_SERVER['GN_LINKS_PLUS'] ?? '') === '+' : $q('p') === '1';
$code = strtolower($code);
// Symbol der Ziel-Webseite (nur aus dem Zwischenspeicher, zählt nicht als Aufruf)
if ($code !== '' && $q('icon') === '1') { require_once __DIR__ . '/inc/modules/gl_favicon.php'; gl_fav_send($code); }
$gate = !$short && $q('w') !== '';
// Formular „Melden“: „no-referrer“ ließe den Browser „Origin: null“ senden – die Herkunftsprüfung unten braucht die echte Adresse (nur an uns selbst)
if ($view === 'melden') header('Referrer-Policy: same-origin');

if ($view === 'melden') {
    $msg = ''; $ref = $post ? $p('code') : $q('code');
    if ($post) {
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && strtolower((string)parse_url($origin, PHP_URL_HOST)) !== strtolower((string)parse_url('https://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)))
            $page(403, 'Abgelehnt', '<h1>Anfrage abgelehnt</h1><p>Bitte das Formular auf dieser Seite benutzen.</p>');
        try {
            if ($p('website') !== '') $msg = 'Danke – die Meldung ist bei der Moderation.';   // Honigtopf
            else $msg = gl_report(preg_replace('#^.*/#', '', rtrim($ref, '+/ ')), $p('reason'), $p('note'), client_ip_of());
        } catch (GlError $e) { $page(429, 'Melden', '<h1>Melden</h1><p role="alert">' . $h($e->getMessage()) . '</p>'); }
        $page(200, 'Melden', '<h1>Meldung gesendet</h1><p role="status">' . $h($msg) . '</p>');
    }
    $opts = '';
    foreach (GL_REASONS as $k => $l) $opts .= '<label class="r"><input type="radio" name="reason" value="' . $h($k) . '" required> ' . $h($l) . '</label>';
    $page(200, 'Melden', '<h1>Link melden</h1><p>Ohne Konto. Gespeichert werden nur der Link, der Grund und dein Text.</p>'
        . '<form method="post" action="' . $h($short ? '/_melden' : $self . '?melden=1') . '"><label>Kurzlink oder Kürzel<input type="text" name="code" required maxlength="200" value="' . $h($ref) . '"></label>'
        . '<fieldset><legend>Grund</legend>' . $opts . '</fieldset><label>Was ist das Problem? (freiwillig)<textarea name="note" rows="4" maxlength="500"></textarea></label>'
        . '<label class="hp" aria-hidden="true">Webseite (leer lassen)<input type="text" name="website" tabindex="-1" autocomplete="off"></label><button type="submit">Meldung senden</button></form>');
}
// Kurz-Domain: „/“ → GhostLinks; feste Wörter → Webseite. „/wort.php“ meint immer die Seite, „/wort“ nur ohne eigenen Kurzlink
if ($short && ($code === '' || $view === 'seite')) {
    $to = $code === '' ? $site . '/links.php' : gl_seite($code);
    if ($to === null) $none('unknown');
    header('Location: ' . $to, true, 302);
    exit;
}
if ($code === '') {
    $page(200, 'GhostLinks', '<h1>GhostLinks</h1><p>Kurzlinks mit QR-Code – ein Dienst von GhostNode.</p><p>Für den Inhalt der verlinkten Seiten sind deren Betreiber verantwortlich, nicht GhostNode (ausgenommen Links, die GhostNode selbst setzt). Rechtswidrige Ziele bitte melden, wir sperren sie.</p><p><a class="btn" href="' . $h($site) . '/links.php">Zur Webseite</a> <a href="' . $h($short ? '/_melden' : $self . '?melden=1') . '">Link melden</a></p>');
}

// ---------- Kurzlink ----------
$mark = preg_match('/^[a-z0-9_-]{1,20}$/', $q('q')) ? $q('q') : '';
$r = gl_find($code);
if ($short && !$r && ($to = gl_seite($code)) !== null) { header('Location: ' . $to, true, 302); exit; }
$state = gl_state($r);
if ($state === 'unknown' && !$r && gl_held($code)) $state = 'gone';
if ($state !== '') $none($state);

$path = $short ? '/' . $code : $self . '?c=' . rawurlencode($code);
$join = fn(string $u, string $k) => $u . (str_contains($u, '?') ? '&' : '?') . $k;
$melden = $short ? '/_melden?code=' . rawurlencode($code) : $self . '?melden=1&code=' . rawurlencode($code);

// Links mit Altersprüfung: nirgends Ziel oder Hinweis – nur eine neutrale Seite; weiter erst auf der Hauptdomain hinter dem Tor
if ((int)$r['adult']) {
    $wurl = $site . '/l.php?w=' . rawurlencode($code) . ($preview ? '&p=1' : '') . ($mark !== '' ? '&q=' . rawurlencode($mark) : '');
    if (!$gate) $page(200, 'Weiter auf GhostNode', '<h1>Weiter auf GhostNode</h1><p>Dieser Link wird auf der GhostNode-Webseite geöffnet.</p><p><a class="btn" rel="noreferrer" href="' . $h($wurl) . '">Fortfahren</a> <a href="' . $h($melden) . '">Link melden</a></p>');
    require_once __DIR__ . '/inc/core/auth.php';
    $me = current_user();
    if (!$me) $page(200, 'Anmelden', '<h1>Bitte anmelden</h1><p>Um diesem Link zu folgen, melde dich auf GhostNode an.</p><p><a class="btn" href="' . $h($base . '/admin.php?next=' . urlencode('l.php?w=' . $code . ($preview ? '&p=1' : ''))) . '">Anmelden</a></p>');
    if (!gl_adult_ok($me)) $page(404, 'Nicht verfügbar', '<h1>Dieser Link ist nicht verfügbar</h1><p>Für dein Konto lässt er sich nicht öffnen.</p>');
    $path = $self . '?w=' . rawurlencode($code);
} elseif ($gate) {
    $path = $self . '?c=' . rawurlencode($code);
}
if ($mark !== '') $path = $join($path, 'q=' . rawurlencode($mark));

// Passwort (nie das Ziel zeigen, bevor es stimmt)
$pwOk = $r['pass_hash'] === '';
$pwErr = '';
if (!$pwOk && $post) {
    require_once __DIR__ . '/inc/modules/nexuswarn.php';
    if (nw_rate_over('gl-pw|' . client_ip_of(), 8) || nw_rate_over('gl-pwc|' . $code, 30)) { http_response_code(429); $pwErr = 'Zu viele Versuche – bitte eine Minute warten.'; }
    elseif (password_verify(substr($p('password'), 0, 72), $r['pass_hash'])) $pwOk = true;
    else $pwErr = 'Das Passwort stimmt nicht.';
}
if (!$pwOk) {
    $action = $preview ? ($short ? '/' . $code . '+' : $join($path, 'p=1')) : $path;
    $page($pwErr === '' ? 200 : (http_response_code() === 429 ? 429 : 403), 'Geschützter Link', '<h1>Geschützter Link</h1><p>Für diesen Link braucht es ein Passwort.</p>' . ($pwErr !== '' ? '<p role="alert">' . $h($pwErr) . '</p>' : '')
        . '<form method="post" action="' . $h($action) . '"><label>Passwort<input type="password" name="password" required maxlength="72" autocomplete="off"></label><button type="submit">Weiter</button></form><p><a href="' . $h($melden) . '">Link melden</a></p>');
}

$kind = gl_ua_kind((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
$limited = (int)$r['max_hits'] > 0;
$locked = $r['pass_hash'] !== '';
// Begrenzte Aufrufe: Bots und HEAD bekommen nie das Ziel (sonst ließe sich die Grenze umgehen)
if ($limited && ($kind === 'b' || $head)) { if (!$head) gl_count($r, 'b'); $page(200, 'Kurzlink', '<h1>Kurzlink</h1><p>Bitte mit einem Browser öffnen.</p>'); }
$isNew = gl_needs_preview($r);   // ohne Umgehung per Adresse: die Vorschau verlinkt direkt das Ziel
if ($preview && $limited) {
    $page(200, 'Vorschau', '<h1>Ziel erst beim Öffnen</h1><p>Dieser Link hat eine begrenzte Zahl von Aufrufen. Sein Ziel wird erst beim Öffnen gezeigt.</p>'
        . '<p>' . ($locked ? '' : '<a class="btn" rel="noreferrer" href="' . $h($path) . '">Öffnen</a> ') . '<a href="' . $h($melden) . '">Link melden</a></p>');
}
if ($preview || ($isNew && !($locked && $limited))) {
    // Wird das Ziel direkt verlinkt (Passwort bereits geprüft, begrenzter oder neuer Link), zählt schon das Anzeigen
    $direct = $locked || $limited || $isNew;
    if ($direct && !$head && !gl_count($r, $kind, $mark)) $none('gone');
    $weiter = '<a class="btn" rel="noreferrer noopener" href="' . $h($direct ? $r['target'] : $path) . '">Zum Ziel</a>';
    require_once __DIR__ . '/inc/modules/gl_favicon.php';
    if (gl_fav_target($r)) $weiter = '<img class="fav" src="' . $h($short ? '/' . $code . '?icon=1' : $self . '?c=' . rawurlencode($code) . '&icon=1') . '" alt="" width="32" height="32"> ' . $weiter;
    $page(200, 'Vorschau', '<h1>Wohin führt dieser Link?</h1><p class="url">' . $h($r['target']) . '</p>'
        . ($isNew ? '<p>Dieser Link ist neu und zeigt deshalb zuerst sein Ziel. Öffne ihn nur, wenn du ihn erwartet hast.</p>' : '')
        . '<p>' . $weiter . ' <a href="' . $h($melden) . '">Link melden</a></p>'
        . '<p>Für den Inhalt der verlinkten Seite ist deren Betreiber verantwortlich, nicht GhostNode (ausgenommen Links, die GhostNode selbst setzt).</p>');
}
if (!$head && !gl_count($r, $kind, $mark)) $none('gone');
header('Location: ' . $r['target'], true, $post ? 303 : 302);
exit;

/** Absender-Adresse nur für die Bremse (wird dort gehasht, nirgends gespeichert); IPv6 je /64 – ein Anschluss hat dort beliebig viele Adressen */
function client_ip_of(): string { return gl_ip_key((string)($_SERVER['REMOTE_ADDR'] ?? '?')); }
