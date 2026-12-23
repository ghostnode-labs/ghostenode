<?php
/**
 * 9.3 Fehlerseiten: ein gemeinsamer Renderer für 400, 401, 403, 404, 405, 408, 410, 413, 429, 500, 502, 503 (Wartung) und 504.
 *  - render_error_page($code, …)  dynamische Seite (mit Menü bei 4xx, richtiger Statuscode, noindex, Fehler-ID bei 5xx)
 *  - error_page_html($code, …)    reines HTML (auch für die statischen Rückfallseiten errors/*.html, die ohne PHP auskommen müssen)
 *  - errors.php?c=CODE            Seite für ErrorDocument (.htaccess) und zur Vorschau
 * Eigene Gestaltung: ruhig, GhostNode (dunkel, Cyan/Gold) und Thema „Warm“; 403 bewusst ernst/„böse“ in Rot. Keine 18+-Inhalte.
 * Es werden nie Pfade, SQL, Stack-Traces oder andere Interna ausgegeben – nur eine zufällige Fehler-ID, die ins PHP-Fehlerprotokoll geschrieben wird.
 */

/** code => [Titel, Text, Ton (cyan|gold|red), Symbol] */
const ERROR_PAGES = [
    400 => ['Ungültige Anfrage', 'Die Anfrage war unvollständig oder fehlerhaft. Lade die Seite neu oder starte von der Startseite.', 'cyan', 'block'],
    401 => ['Anmeldung nötig', 'Diese Seite ist nur nach der Anmeldung zugänglich.', 'gold', 'key'],
    403 => ['Zutritt verweigert', 'Dieser Bereich wird bewacht. Für dich ist hier kein Durchgang vorgesehen.', 'red', 'lock'],
    404 => ['Seite nicht gefunden', 'Diese Seite gibt es nicht (mehr). Vielleicht hat sich der Link geändert – oder ein Geist hat ihn mitgenommen.', 'gold', 'ghost'],
    405 => ['Methode nicht erlaubt', 'Diese Adresse versteht die Art der Anfrage nicht. Öffne die Seite ganz normal über einen Link.', 'cyan', 'block'],
    408 => ['Zeitüberschreitung', 'Die Anfrage hat zu lange gedauert und wurde abgebrochen. Bitte versuche es noch einmal.', 'cyan', 'clock'],
    410 => ['Dauerhaft entfernt', 'Diese Seite wurde bewusst entfernt und kommt nicht wieder.', 'gold', 'ghostx'],
    413 => ['Datei oder Anfrage zu groß', 'Das Gesendete ist größer als erlaubt. Wähle eine kleinere Datei oder kürze den Inhalt.', 'cyan', 'box'],
    429 => ['Zu viele Anfragen', 'Du warst gerade sehr schnell unterwegs. Warte einen Moment, dann geht es weiter.', 'cyan', 'hourglass'],
    500 => ['Interner Fehler', 'Hier ist etwas schiefgelaufen – nicht deine Schuld. Wir kümmern uns darum. Bitte versuche es gleich noch einmal.', 'gold', 'node'],
    502 => ['Server nicht erreichbar', 'Ein Teil der Webseite antwortet gerade nicht richtig. Meist ist das nach wenigen Minuten wieder vorbei.', 'gold', 'link'],
    503 => ['Gerade nicht verfügbar', 'Die Webseite ist kurz nicht erreichbar oder wird gewartet. Bitte versuche es in ein paar Minuten noch einmal.', 'cyan', 'gear'],
    504 => ['Server antwortet nicht', 'Die Antwort hat zu lange gedauert. Bitte versuche es in einer Minute noch einmal.', 'gold', 'clock'],
];
/** Erklärungen der Besitzerin (Wortlaut), je Code – Hauptsatz der Seite und Liste „Alle Fehlercodes erklärt“ */
const ERROR_EXPLAIN = [
    400 => 'Die Anfrage an die Webseite war fehlerhaft (z. B. durch einen defekten Link oder veraltete Cookies).',
    401 => 'Du bist nicht angemeldet oder hast keine Berechtigung, die Seite zu sehen.',
    403 => 'Die Seite existiert, aber dir wird der Zugriff verweigert (z. B. durch falsche Rechte, eine Firewall oder Ländersperre).',
    404 => 'Der Klassiker. Die Seite gibt es unter dieser Adresse nicht (mehr) oder es ist ein Tippfehler in der URL.',
    408 => 'Die Verbindung war zu langsam; der Server hat aufgehört, auf deinen Browser zu warten.',
    429 => 'Du (oder jemand in deinem Netzwerk) hast die Seite zu oft in kurzer Zeit aufgerufen und wurdest vorübergehend gebremst.',
    500 => 'Die Webseite selbst hat ein technisches Problem. Da kannst du nichts tun, außer später noch einmal zu schauen.',
    502 => 'Ein Vermittlungsserver hat keine brauchbare Antwort vom Hauptserver der Webseite bekommen.',
    503 => 'Die Seite ist überlastet oder wird gerade gewartet.',
    504 => 'Ein Server im Hintergrund hat zu lange gebraucht, um zu antworten.',
];
const ERROR_NAMES_EN = [400 => 'Bad Request', 401 => 'Unauthorized', 403 => 'Forbidden', 404 => 'Not Found', 408 => 'Request Timeout', 429 => 'Too Many Requests', 500 => 'Internal Server Error', 502 => 'Bad Gateway', 503 => 'Service Unavailable', 504 => 'Gateway Timeout'];
/** Seitenbild als Tab-Symbol (in der Seite eingebettet – die Fehlerseite braucht keine weiteren Dateien) */
function error_favicon(int $code): string {
    $svg = (string)@file_get_contents(dirname(__DIR__, 2) . '/assets/img/pages/' . ($code >= 500 || $code === 429 ? 'warn' : 'stopp') . '.svg');
    return $svg === '' ? '' : '<link rel="icon" href="data:image/svg+xml,' . rawurlencode(trim($svg)) . '">';
}

/** Kurze Fehler-ID, rein zufällig (nicht aus Geheimnissen abgeleitet): GN-1A2B3C4D */
function error_request_id(): string {
    return 'GN-' . strtoupper(bin2hex(random_bytes(4)));
}

/** Pfad (ohne Query) für die Anzeige/das Protokoll: Steuerzeichen raus, gekürzt */
function error_clean_path(string $uri): string {
    $p = (string)parse_url($uri, PHP_URL_PATH);
    $p = (string)preg_replace('/[\x00-\x1f\x7f]+/u', '', $p);
    return mb_strlen($p) > 120 ? mb_substr($p, 0, 120) . '…' : $p;
}

/** Symbole (eigene Zeichnungen, viewBox 0 0 120 120) */
function error_icon_svg(string $k): string {
    $s = [
        'ghost' => '<path class="fl" d="M30 100V52a30 30 0 0 1 60 0v48l-10-8-10 8-10-8-10 8-10-8z"/><circle class="ey" cx="48" cy="58" r="5"/><circle class="ey" cx="72" cy="58" r="5"/><ellipse class="ey" cx="60" cy="75" rx="4" ry="5"/><path class="st" d="M92 22c0-8 14-8 14 0 0 6-7 6-7 12M99 42v2"/>',
        'ghostx' => '<path class="fl" d="M30 100V52a30 30 0 0 1 60 0v48l-10-8-10 8-10-8-10 8-10-8z"/><path class="st2" d="M42 52l12 12M54 52L42 64M66 52l12 12M78 52L66 64"/><path class="st2" d="M52 78q8-6 16 0"/>',
        'lock' => '<path class="fl2" d="M31 54l-8-18 17 12zM89 54l8-18-17 12z"/><path class="st3" d="M40 56V40a20 20 0 0 1 40 0v16"/><rect class="fl" x="26" y="54" width="68" height="52" rx="9"/><path class="st2" d="M38 68l20 9M82 68L62 77"/><ellipse class="eye" cx="60" cy="90" rx="15" ry="7"/><ellipse class="pup" cx="60" cy="90" rx="3" ry="7"/>',
        'key' => '<circle class="st3" cx="40" cy="60" r="18"/><circle class="ey" cx="40" cy="60" r="5"/><path class="st3" d="M58 60h44M90 60v14M102 60v10"/>',
        'clock' => '<circle class="st3" cx="60" cy="60" r="40"/><path class="st3" d="M60 34v28l18 12"/><path class="st" d="M60 12v6M108 60h-6M60 108v-6M12 60h6"/>',
        'hourglass' => '<path class="st3" d="M36 16h48M36 104h48M40 16c0 28 20 30 20 44s-20 16-20 44M80 16c0 28-20 30-20 44s20 16 20 44"/><path class="fl" d="M48 92c4-8 20-8 24 0z"/>',
        'node' => '<path class="st3" d="M60 12l40 23v50l-40 23-40-23V35z"/><path class="st2" d="M68 12L56 46l16 14-14 46"/><circle class="ey" cx="60" cy="60" r="6"/>',
        'gear' => '<circle class="st4" cx="60" cy="60" r="34" stroke-dasharray="9.3 9.3"/><circle class="st3" cx="60" cy="60" r="26"/><circle class="st3" cx="60" cy="60" r="9"/>',
        'block' => '<circle class="st3" cx="60" cy="60" r="40"/><path class="st3" d="M32 88L88 32"/>',
        'link' => '<rect class="st3" x="8" y="46" width="42" height="28" rx="14"/><rect class="st3" x="70" y="46" width="42" height="28" rx="14"/><path class="st" d="M56 36l-4-10M64 84l4 10M58 60h4"/>',
        'box' => '<path class="st3" d="M20 44l40-20 40 20v44l-40 20-40-20z"/><path class="st" d="M20 44l40 20 40-20M60 64v44"/>',
    ];
    return '<svg class="ge-svg ge-i-' . $k . '" viewBox="0 0 120 120" role="img" aria-hidden="true" focusable="false">' . ($s[$k] ?? $s['block']) . '</svg>';
}

function error_css(): string {
    return <<<'CSS'
:root{--e-bg:#040609;--e-card:#0a1018;--e-line:#26394d;--e-text:#e6edf5;--e-muted:#8da0b6;--e-cyan:#38d5e6;--e-gold:#f3c262;--e-red:#ff6b6b;--e-btn:#f3c262;--e-btn-t:#040609;--e-glow:.35;color-scheme:dark}
:root[data-site-theme="warm"]{--e-bg:#faf9f5;--e-card:#e8e6dc;--e-line:#b0aea5;--e-text:#141413;--e-muted:#56544d;--e-cyan:#2d5a87;--e-gold:#8f3e1f;--e-red:#9b1c1c;--e-btn:#d97757;--e-btn-t:#141413;--e-glow:0;color-scheme:light}
html{background:var(--e-bg)}
body.gn-eb::before{display:none!important}   /* Raster-Hintergrund der HUD-Seiten stört die Schrift und die Tasten */
body.gn-eb{margin:0;min-height:100vh;background:var(--e-bg);color:var(--e-text);font:16px/1.6 "Segoe UI",system-ui,-apple-system,Roboto,Arial,sans-serif;display:flex;flex-direction:column}
:root[data-site-theme="warm"] body.gn-eb{font-family:Lora,Georgia,serif}
main.gn-err{flex:1;display:flex;align-items:center;justify-content:center;padding:clamp(24px,6vh,72px) 16px;box-sizing:border-box;width:100%}
.ge-card{position:relative;overflow:hidden;box-sizing:border-box;width:100%;max-width:720px;background:var(--e-card);border:1px solid var(--e-line);border-radius:14px;padding:clamp(24px,5vw,48px);text-align:center;box-shadow:0 14px 44px rgba(0,0,0,.28)}
.tone-cyan{--a:var(--e-cyan)}.tone-gold{--a:var(--e-gold)}.tone-red{--a:var(--e-red)}
.ge-card::before{content:"";position:absolute;inset:0 0 auto 0;height:3px;background:var(--a)}
.ge-art{width:clamp(96px,22vw,132px);margin:0 auto 6px}
.ge-svg{width:100%;height:auto;display:block;overflow:visible}
.ge-svg .st,.ge-svg .st2,.ge-svg .st3,.ge-svg .st4{fill:none;stroke:var(--a);stroke-linecap:round;stroke-linejoin:round}
.ge-svg .st{stroke-width:4}.ge-svg .st2{stroke-width:5}.ge-svg .st3{stroke-width:6}.ge-svg .st4{stroke-width:14;stroke-linecap:butt}
.ge-svg .fl{fill:var(--e-text);fill-opacity:.1;stroke:var(--a);stroke-width:5;stroke-linejoin:round}
.ge-svg .fl2{fill:var(--a)}.ge-svg .ey{fill:var(--a)}
.ge-svg .eye{fill:var(--a);filter:drop-shadow(0 0 6px var(--a))}.ge-svg .pup{fill:var(--e-card)}
.ge-kicker{margin:6px 0 0;font:700 .75rem/1.4 ui-monospace,SFMono-Regular,Consolas,monospace;letter-spacing:.28em;text-transform:uppercase;color:var(--a)}
.ge-code{position:relative;margin:0;font:800 clamp(5rem,22vw,9.5rem)/1 "Segoe UI",system-ui,Arial,sans-serif;letter-spacing:.02em;color:var(--a);text-shadow:0 0 32px color-mix(in srgb,var(--a) calc(var(--e-glow)*130%),transparent)}
:root[data-site-theme="warm"] .ge-code{font-family:Poppins,Arial,sans-serif}
h1.ge-h{text-transform:none;text-shadow:none;margin:4px 0 10px;font-size:clamp(1.35rem,4.5vw,1.9rem);font-weight:700;line-height:1.25;color:var(--e-text);letter-spacing:.01em}
:root[data-site-theme="warm"] h1.ge-h{font-family:Poppins,Arial,sans-serif}
.ge-text,.ge-detail,.ge-hint{margin:0 auto 10px;max-width:56ch;color:var(--e-muted);font-size:1rem}
.ge-detail{color:var(--e-text)}
.ge-hint{font-size:.875rem}
.ge-path{display:inline-block;max-width:100%;overflow-wrap:anywhere;font:.8125rem/1.5 ui-monospace,SFMono-Regular,Consolas,monospace;color:var(--e-muted);background:rgba(128,128,128,.14);border-radius:6px;padding:2px 8px}
.ge-actions{display:flex;flex-wrap:wrap;gap:10px;justify-content:center;margin-top:20px}
.ge-btn{display:inline-flex;align-items:center;justify-content:center;min-height:44px;min-width:44px;padding:0 20px;box-sizing:border-box;border-radius:10px;border:1px solid var(--e-line);background:transparent;color:var(--e-text);font-size:.9375rem;font-weight:600;line-height:1;font-family:inherit;text-decoration:none;cursor:pointer}
.ge-btn:hover{border-color:var(--a);color:var(--a)}
.ge-btn.pri{background:var(--e-btn);border-color:var(--e-btn);color:var(--e-btn-t)}
.ge-btn.pri:hover{filter:brightness(1.08);color:var(--e-btn-t)}
.ge-btn:focus-visible{outline:3px solid var(--e-gold);outline-offset:3px}
.ge-meta{margin:22px 0 0;font-size:.8125rem;color:var(--e-muted)}
.ge-meta code{font:700 .875rem ui-monospace,SFMono-Regular,Consolas,monospace;color:var(--e-text);background:rgba(128,128,128,.16);border-radius:6px;padding:2px 8px;user-select:all}
.ge-meta a{color:var(--a)}
/* 403: streng und „böse“ – roter Rand, Rasterlinien, flackernder Schriftzug */
.is-403 .ge-card{border-color:var(--e-red);box-shadow:0 0 0 1px color-mix(in srgb,var(--e-red) 40%,transparent),0 0 60px color-mix(in srgb,var(--e-red) calc(var(--e-glow)*130%),transparent)}
.is-403 .ge-card::after{content:"";position:absolute;inset:0;pointer-events:none;background:repeating-linear-gradient(0deg,transparent 0 3px,rgba(255,60,60,.05) 3px 4px)}
.is-403 .ge-kicker{letter-spacing:.34em}
.ge-all{margin:22px auto 0;max-width:56ch;text-align:left;border:1px solid var(--e-line);border-radius:10px;padding:0 14px}
.ge-all summary{cursor:pointer;min-height:44px;display:flex;align-items:center;font-weight:600;font-size:.9375rem;color:var(--e-text)}
.ge-all summary:focus-visible{outline:3px solid var(--e-gold);outline-offset:3px}
.ge-all ul{margin:0 0 12px;padding:0;list-style:none;font-size:.875rem;color:var(--e-muted)}
.ge-all li{margin:0 0 8px}.ge-all li b{color:var(--e-text)}.ge-all li.cur b{color:var(--a)}
.is-403 .ge-code::before,.is-403 .ge-code::after{content:attr(data-t);position:absolute;left:0;right:0;top:0;opacity:.0}
.is-403 .ge-svg .eye{animation:ge-eye 3.2s ease-in-out infinite}
.is-403 .ge-code{animation:ge-flick 5s steps(1,end) infinite}
.is-403 .ge-code::before{color:var(--e-cyan);clip-path:inset(0 0 55% 0);animation:ge-gl1 5s steps(1,end) infinite}
.is-403 .ge-code::after{color:#ff2d55;clip-path:inset(55% 0 0 0);animation:ge-gl2 5s steps(1,end) infinite}
.is-404 .ge-svg{animation:ge-float 4s ease-in-out infinite}
@keyframes ge-eye{0%,100%{filter:drop-shadow(0 0 3px var(--a))}50%{filter:drop-shadow(0 0 12px var(--a))}}
@keyframes ge-float{0%,100%{transform:translateY(0)}50%{transform:translateY(-8px)}}
@keyframes ge-flick{0%,92%,100%{opacity:1}93%{opacity:.75}94%{opacity:1}96%{opacity:.8}}
@keyframes ge-gl1{0%,91%,100%{opacity:0;transform:none}92%{opacity:.8;transform:translate(-4px,1px)}95%{opacity:.8;transform:translate(3px,-1px)}97%{opacity:0}}
@keyframes ge-gl2{0%,93%,100%{opacity:0;transform:none}94%{opacity:.8;transform:translate(4px,-1px)}96%{opacity:.8;transform:translate(-3px,1px)}98%{opacity:0}}
@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation:none!important;transition:none!important}.is-403 .ge-code::before,.is-403 .ge-code::after{display:none}}
@media (prefers-contrast:more){.ge-card{border-width:2px}.ge-text,.ge-hint,.ge-meta{color:var(--e-text)}}
@media (prefers-reduced-transparency:reduce){.is-403 .ge-card::after{display:none}}
CSS;
}

/**
 * Reines HTML einer Fehlerseite.
 * $o: text (eigener Hinweistext), title (nur bei Wartung), maintenance, id (Fehler-ID), login (Anmelden zeigen), path (nur 404/410),
 *     static (kein PHP/keine externen Dateien, absolute Links), base (Pfad-Präfix), next (Rücksprung nach Anmeldung), retry (Sekunden)
 */
function error_page_html(int $code, array $o = []): string {
    if (!isset(ERROR_PAGES[$code])) $code = 500;
    [$title, $text, $tone, $icon] = ERROR_PAGES[$code];
    $maint = !empty($o['maintenance']);
    if ($maint) { $title = 'Wartungsarbeiten'; $icon = 'gear'; $text = 'Wir arbeiten gerade an GhostNode. Wir sind gleich wieder da.'; }
    if (isset(ERROR_EXPLAIN[$code]) && !$maint) $text = ERROR_EXPLAIN[$code];
    $detail = isset($o['text']) && trim((string)$o['text']) !== '' ? (string)$o['text'] : '';
    $static = !empty($o['static']);
    $base = $static ? '' : rtrim((string)($o['base'] ?? ''), '/');
    $id = (string)($o['id'] ?? '');
    $five = $code >= 500;
    $retry = (int)($o['retry'] ?? 0);
    $h = static fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $fav = error_favicon($code);
    $o_ = '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><meta name="robots" content="noindex,nofollow">'
        . '<title>' . $code . ' · ' . $h($title) . ' · GhostNode</title>' . $fav;
    if (!$static && !$five) $o_ .= '<link rel="stylesheet" href="' . $h($base) . '/assets/css/hud.css">';
    $o_ .= '<style>' . error_css() . '</style>'
        . ($static ? '' : '<script>try{if(localStorage.getItem("gnSiteTheme")==="warm")document.documentElement.setAttribute("data-site-theme","warm")}catch(e){}</script>') . '</head>'
        . '<body class="gn-eb is-' . $code . '"' . ($five || $static ? ' data-no-sitenav' : '') . '>' . (!$static && function_exists('vo_bar_html') ? vo_bar_html() : '')   // Sperr-Hinweis/Wartung: „Ansicht als Rolle“ beenden
        . '<main class="gn-err tone-' . $tone . '" id="main"><div class="ge-card">'
        . '<div class="ge-art">' . error_icon_svg($icon) . '</div>'
        . '<p class="ge-kicker">System // ' . $code . '</p><p class="ge-code" data-t="' . $code . '" aria-hidden="true">' . $code . '</p>'
        . '<h1 class="ge-h">' . $h($title) . '</h1>'
        . ($maint ? '' : '<p class="ge-text">' . $h($text) . '</p>')
        . ($maint ? '<p class="ge-text">' . $h($text) . '</p>' : '')
        . ($detail !== '' ? '<p class="ge-detail">' . nl2br($h($detail), false) . '</p>' : '');
    if (!empty($o['path']) && ($code === 404 || $code === 410)) $o_ .= '<p class="ge-hint"><span>Angefragte Adresse:</span> <span class="ge-path">' . $h($o['path']) . '</span></p>';
    if ($code === 503 && !$maint) $o_ .= '<p class="ge-hint">Wartung – bitte später wieder vorbeischauen.</p>';
    if ($retry > 0 && ($code === 429 || $maint)) $o_ .= '<p class="ge-hint">' . ($retry >= 120 ? 'Bitte versuche es in einigen Minuten noch einmal.' : 'Bitte versuche es in etwa einer Minute noch einmal.') . '</p>';
    // Aktionen: genau eine hervorgehobene
    $login = !empty($o['login']);
    $nx = (string)($o['next'] ?? '');
    $acts = [];
    if ($login) $acts[] = ['<a class="ge-btn pri" href="' . $h($base) . '/admin.php' . ($nx !== '' ? '?next=' . rawurlencode($nx) : '') . '">Anmelden</a>', 'login'];
    $reload = $five || $code === 408 || $code === 429 || $maint;
    if ($reload) $acts[] = ['<a class="ge-btn' . ($login ? '' : ' pri') . '" href="" data-reload>Neu laden</a>', 'reload'];
    $acts[] = ['<a class="ge-btn' . (!$login && !$reload ? ' pri' : '') . '" href="' . $h($base) . '/index.php">Zur Startseite</a>', 'home'];
    if (!$static) $acts[] = ['<a class="ge-btn" href="#" data-back hidden>Zurück</a>', 'back'];
    if ($code === 404 || $code === 410) $acts[] = ['<a class="ge-btn" href="' . $h($base) . '/search.php">Suchen</a>', 'search'];
    if ($five && $code !== 503) $acts[] = ['<a class="ge-btn" href="' . $h($base) . '/status.php">Status der Dienste</a>', 'status'];
    $o_ .= '<div class="ge-actions">' . implode('', array_column($acts, 0)) . '</div>';
    if ($id !== '') $o_ .= '<p class="ge-meta"><span>Fehler-ID</span> <code>' . $h($id) . '</code><br><span>Nenne uns diese ID, wenn du dich meldest – so finden wir den Eintrag sofort.</span></p>';
    $o_ .= error_all_codes_html($code, $h) . '</div></main>';
    if ($static) return $o_ . '</body></html>';   // statische Seiten: kein Skript (Neu laden = Link auf dieselbe Adresse)
    $o_ .= '<script>(function(){var d=document;d.querySelectorAll("[data-reload]").forEach(function(a){a.addEventListener("click",function(e){e.preventDefault();location.reload()})});'
        . 'if(history.length>1)d.querySelectorAll("[data-back]").forEach(function(a){a.hidden=false;a.addEventListener("click",function(e){e.preventDefault();history.back()})});'
        . 'd.querySelectorAll(\'a[href^="#"]\').forEach(function(a){var h=a.getAttribute("href");if(h.length>1)a.setAttribute("href",location.pathname+location.search+h)})})()</script></body></html>';
    return $o_;
}

/** Aufklappbare Übersicht „Alle Fehlercodes erklärt“ (ohne Skript, <details>) */
function error_all_codes_html(int $cur, callable $h): string {
    $r = '<details class="ge-all"><summary>Alle Fehlercodes erklärt</summary><ul>';
    foreach (ERROR_EXPLAIN as $c => $t) $r .= '<li' . ($c === $cur ? ' class="cur"' : '') . '><b>' . $c . ' – ' . $h(ERROR_NAMES_EN[$c]) . ':</b> ' . $h($t) . '</li>';
    return $r . '</ul></details>';
}

/** Wünscht der Aufrufer JSON statt HTML? (Schnittstellen, fetch mit Accept: application/json) */
function error_wants_json(): bool {
    $acc = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
    if (stripos($acc, 'text/html') === false && stripos($acc, 'application/json') !== false) return true;
    if (isset($_GET['api'])) return true;
    foreach (headers_list() as $hd) if (stripos($hd, 'content-type:') === 0 && stripos($hd, 'json') !== false) return true;
    return false;
}

/** Protokoll für den Admin: ID + Statuscode + Methode + Pfad (ohne Query/Tokens) */
function error_log_event(int $code, string $id, string $why = ''): void {
    error_log('[gn-error] id=' . $id . ' code=' . $code . ' ' . preg_replace('/[^A-Z]/', '', (string)($_SERVER['REQUEST_METHOD'] ?? '')) . ' '
        . error_clean_path((string)($_SERVER['REQUEST_URI'] ?? '')) . ($why !== '' ? ' ' . $why : ''));
}

/**
 * Fehlerseite ausgeben und beenden. $text = eigener Hinweis (z. B. fehlendes Recht), $o siehe error_page_html().
 * 5xx bekommen eine Fehler-ID (und einen Protokolleintrag), außer bei Wartung.
 */
function render_error_page(int $code, string $text = '', array $o = []): void {
    if (!isset(ERROR_PAGES[$code])) $code = 500;
    $maint = !empty($o['maintenance']);
    if ($text !== '') $o['text'] = $text;
    if ($code >= 500 && !$maint && empty($o['id'])) {
        $o['id'] = error_request_id();
        if (!empty($o['log'])) error_log_event($code, $o['id'], (string)$o['log']);
    }
    while (ob_get_level() > 0 && $code >= 500) @ob_end_clean();   // halbe Ausgabe der Seite verwerfen
    if (!headers_sent()) {
        http_response_code($code);
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        if ($code === 405) header('Allow: GET, HEAD, POST');
        if ($code === 429) header('Retry-After: 60');
        if ($code === 503) header('Retry-After: ' . max(60, (int)($o['retry'] ?? 300)));
    }
    if ($code === 429) $o['retry'] = 60;
    if ($code === 503) $o['retry'] = max(60, (int)($o['retry'] ?? 300));
    if (error_wants_json()) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        $r = ['error' => $maint ? 'Wartungsarbeiten' : ERROR_PAGES[$code][0], 'code' => $code];
        if (!empty($o['id'])) $r['id'] = $o['id'];
        echo json_encode($r, JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!headers_sent()) header('Content-Type: text/html; charset=utf-8');
    $o['base'] = $o['base'] ?? rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    if (!array_key_exists('login', $o) && ($code === 401 || $code === 403)) {
        try { $o['login'] = function_exists('is_logged_in') && !is_logged_in(); } catch (Throwable $e) { $o['login'] = false; }
    }
    if (!isset($o['next'])) $o['next'] = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php')) . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
    if (($code === 404 || $code === 410) && !isset($o['path'])) $o['path'] = error_clean_path((string)($_SERVER['REDIRECT_URL'] ?? $_SERVER['REQUEST_URI'] ?? ''));
    echo error_page_html($code, $o);
    exit;
}

/** Unbehandelte Fehler → saubere 500er-Seite mit Fehler-ID (Einzelheiten nur im PHP-Fehlerprotokoll) */
function errors_install_handlers(): void {
    if (PHP_SAPI === 'cli' || defined('GN_NO_ERROR_PAGES') || isset($GLOBALS['__gn_err_handlers'])) return;
    $GLOBALS['__gn_err_handlers'] = true;
    set_exception_handler(static function (Throwable $e): void {
        $id = error_request_id();
        error_log('[gn-error] id=' . $id . ' uncaught ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        if (headers_sent()) { echo ' '; return; }
        render_error_page(500, '', ['id' => $id]);
    });
    register_shutdown_function(static function (): void {
        $l = error_get_last();
        if (!$l || !in_array($l['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) || headers_sent()) return;
        $id = error_request_id();
        error_log('[gn-error] id=' . $id . ' fatal ' . $l['message'] . ' in ' . $l['file'] . ':' . $l['line']);
        render_error_page(500, '', ['id' => $id]);
    });
}
