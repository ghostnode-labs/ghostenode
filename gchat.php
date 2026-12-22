<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5: Seite des verschlüsselten Browser-Chats – NUR auf der eigenen Chat-Adresse (gcc_host(), sonst 404).
 * Hier steht nur das sichere Gerüst (Kopf, Richtlinie, Skripte aus inc/data/gchat-files.txt); die Oberfläche baut assets/js/gchat-ui.js.
 * Ohne Sitzung → über die Hauptseite (inc/modules/gchat_tor.php). Der Teil nach „#“ (Kopplungs-Code) bleibt auf dieser Adresse
 * (assets/js/gchat-start.js merkt ihn und hängt ihn nach der Anmeldung wieder an).
 *   ?selftest=<32 hex>  Antwort für den Selbsttest der Zentrale (kein Zugang, keine Daten)
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/gchat_tor.php';

if (!gct_on_chat_host()) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Nicht gefunden.'); }
gct_send_headers();
$nonce = $_GET['selftest'] ?? null;
if (is_string($nonce) && preg_match('/^[0-9a-f]{32}$/D', $nonce)) { header('Content-Type: text/plain; charset=utf-8'); echo gct_selftest_answer($nonce); exit; }
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'GET' && $method !== 'HEAD') { http_response_code(405); header('Allow: GET, HEAD'); exit; }
ip_block_check();

/** Hinweisseite ohne Skripte; $link = Adresse des Knopfs */
function gch_note(int $code, string $title, string $text, string $link, string $label): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
        . '<title>' . e($title) . ' – GhostNode Chat</title><link rel="stylesheet" href="assets/css/gchat.css"></head><body><main class="gch-note"><h1>' . e($title) . '</h1><p>' . e($text) . '</p>'
        . '<a href="' . e($link) . '">' . e($label) . '</a></main></body></html>';
    exit;
}

if (!gcc_enabled()) gch_note(503, 'Chat', gct_reason_text('aus'), gct_site_url() . '/community.php', 'Zur Webseite');
$s = gcc_session();
$user = $s['user'];
if (!$user) {
    // gerade erst eingelassen und trotzdem ohne Sitzung (Cookies blockiert, Zugang sofort wieder weg): nicht im Kreis schicken
    if (isset($_GET['neu'])) gch_note(403, 'Kein Zugang', 'Die Anmeldung auf dieser Adresse hat nicht geklappt. Erlaube Cookies und öffne den Chat noch einmal über die Webseite.', gct_site_url() . '/community.php', 'Zur Webseite');
    $bind = (string)($_COOKIE[GCT_BIND_COOKIE] ?? '');
    if (!dr_bind_ok($bind)) $bind = dr_b64u(random_bytes(32));   // vorhandenes weiter nutzen (mehrere Tabs)
    header('Set-Cookie: ' . gct_bind_cookie_header($bind), false);
    // Keine HTTP-Weiterleitung: die nähme den Teil hinter „#“ (Kopplungs-Code) mit zur Hauptseite. Das Start-Skript merkt ihn hier und geht weiter.
    // Schon einmal angemeldet gewesen (Sitzung abgelaufen, gesperrt, abgemeldet): nie von selbst zur Hauptseite, nur auf Klick
    $ask = isset($_COOKIE[GCC_COOKIE]) && !isset($_GET['weiter']);
    $next = gct_site_url() . '/gchat-gate.php?b=' . gct_bind_hash($bind);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">'
        . '<title>Chat öffnen – GhostNode</title><link rel="stylesheet" href="assets/css/gchat.css"><script src="assets/js/gchat-start.js?v=' . (int)@filemtime(__DIR__ . '/assets/js/gchat-start.js') . '" defer></script>'
        . '</head><body><main class="gch-note">' . ($ask
            ? '<h1>Bitte neu anmelden</h1><p>Deine Anmeldung auf dieser Adresse ist beendet.</p><a id="gch-ask" href="gchat.php?weiter=1">Neu anmelden</a>'
            : '<h1>Chat wird geöffnet</h1><p>Kurz zur Anmeldung auf der Webseite.</p><a id="gch-go" href="' . e($next) . '">Weiter</a>') . '</main></body></html>';
    exit;
}
$why = gct_entry_reason($user);
if ($why !== '') gch_note(403, 'Kein Zugang', gct_reason_text($why), gct_site_url() . '/community.php', 'Zur Webseite');

$files = gct_files();
$v = fn(string $f) => e($f) . '?v=' . (int)@filemtime(__DIR__ . '/' . $f);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive">'
    . '<meta name="referrer" content="no-referrer"><meta name="csrf-token" content="' . e($s['csrf']) . '"><meta name="gchat-home" content="' . e(gct_site_url()) . '"><title>Chat – GhostNode</title>'
    . '<link rel="icon" type="image/png" sizes="32x32" href="assets/img/brand/wolf-32.png">';
foreach ($files['css'] as $f) if (is_file(__DIR__ . '/' . $f)) echo '<link rel="stylesheet" href="' . $v($f) . '">';
foreach ($files['js'] as $f) if (is_file(__DIR__ . '/' . $f)) echo '<script src="' . $v($f) . '" defer></script>';
echo '</head><body><main id="gchat" aria-live="polite"><div class="gch-note"><h1>Chat wird vorbereitet</h1><p>Die verschlüsselte Unterhaltung im Browser wird gerade gebaut.</p>'
    . '<a href="' . e(gct_site_url()) . '/community.php">Zur Webseite</a></div></main><noscript><p class="gch-note">Der Chat braucht JavaScript.</p></noscript></body></html>';
