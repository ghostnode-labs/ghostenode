<?php
/**
 * Nexus Pulse – Reddit über die offizielle API (Reddit sperrt anonyme RSS/JSON-Abrufe mit 403/404).
 * <title>Nexus Pulse</title>
 *
 * App (JSON):
 *   POST nexuspulse.php?a=feed     {"sub":"VRChat"|"VRchatERP","sort":"new|hot|top","token"?}  → {"items":[…]}
 *   POST nexuspulse.php?a=comments {"sub":…,"id":"abc123","token"?}                           → {"items":[…]}
 *   POST nexuspulse.php?a=subs    {"token"?}                                                 → {"subs":[{"key","name","adult"}]}  (9.6: Liste aus der Zentrale; 18+-Einträge nur für freigeschaltete Konten)
 * "sub" ist der Schlüssel (klein geschrieben) oder der Name; „VRChat“/„VRchatERP“ gehen weiter. 18+-Subreddits (z. B. r/VRchatERP) nur mit Nexus-Konto-Token, Verified 18+ und NSFW an.
 * Öffentlicher RSS-Ausgang (9.6, für Discord): GET nexuspulse.php?rss=<schluessel> – nur eingeschaltete, NICHT-18+-Subreddits (18+ → 404), aus dem 10-Minuten-Zwischenspeicher.
 * Zugang: Umgebungsvariablen REDDIT_CLIENT_ID und REDDIT_CLIENT_SECRET (Reddit → prefs/apps, Typ „script“ oder „web app“),
 * optional REDDIT_USER_AGENT. Antworten werden 10 Minuten zwischengespeichert.
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/nexusacct.php';
require_once __DIR__ . '/inc/modules/nexuspulse.php';

require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/nexusacct.php';
require_once __DIR__ . '/inc/modules/nexuspulse.php';

/** 9.6: RSS-Ausgang. Ergebnis: [HTTP-Code, Inhalt, Content-Type] – testbar ohne Header */
function np_rss_response(string $key): array {
    $e = preg_match('/^[a-z0-9_]{2,21}$/', $key) ? np_sub($key) : null;
    if (!$e || $e['adult']) return [404, 'Nicht gefunden.', 'text/plain; charset=utf-8'];   // 18+ nie öffentlich, auch nicht abgeschaltete/unbekannte verraten
    // 9.6 (Besitzerin, 2026-12-04): Open RSS verbietet die Weitergabe der Feeds – öffentlicher Ausgang nur mit offiziellem Reddit-Zugang
    // oder wenn die Besitzerin ihn nach schriftlicher Erlaubnis ausdrücklich freigibt (Einstellung np_rss_public = 1)
    if (!np_reddit_api() && setting('np_rss_public', '0') !== '1') return [503, 'Der öffentliche RSS-Ausgang ist abgeschaltet, bis ein offizieller Reddit-Zugang eingerichtet ist.', 'text/plain; charset=utf-8'];
    try { $items = np_feed($e['key'], 'new'); } catch (Throwable $ex) { return [502, 'Reddit gerade nicht erreichbar.', 'text/plain; charset=utf-8']; }
    if (!function_exists('mk_base_url')) require_once __DIR__ . '/inc/modules/market.php';
    $self = (function_exists('mk_base_url') ? rtrim(mk_base_url(), '/') : '') . '/nexuspulse.php?rss=' . $e['key'];
    return [200, np_rss_xml($e, $items, $self), 'application/rss+xml; charset=utf-8'];
}

if (PHP_SAPI !== 'cli' && isset($_GET['rss'])) {
    header('X-Content-Type-Options: nosniff');
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) { http_response_code(405); header('Allow: GET, HEAD'); exit; }
    if (nw_rate_over('pulse-rss|' . client_ip(), 120)) { http_response_code(429); header('Retry-After: 60'); echo 'Zu viele Anfragen.'; exit; }
    [$code, $xml, $ct] = np_rss_response(strtolower((string)$_GET['rss']));
    http_response_code($code); header('Content-Type: ' . $ct);
    header('Cache-Control: ' . ($code === 200 ? 'public, max-age=600' : 'no-store'));
    if ($code === 200) {
        $etag = '"' . md5($xml) . '"'; header('ETag: ' . $etag); header('Last-Modified: ' . gmdate('D, d M Y H:i:s', time() - (time() % 600)) . ' GMT');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') echo $xml;
    exit;
}
if (PHP_SAPI === 'cli') return;   // von Tests eingebunden: nur Funktionen

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$out = function (array $o, int $code = 200) { http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') $out(['error' => 'Nur POST.'], 405);
if (nw_rate_over('pulse|' . client_ip(), 60)) $out(['error' => 'Zu viele Anfragen – kurz warten.'], 429);

try {
    $a = (string)($_GET['a'] ?? '');
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 4000), true) ?: [];
    $adultOk = function () use ($in, $out): bool {   // 18+ nur mit Nexus-Konto (Verified 18+ und NSFW an)
        try { $acc = nx_auth((string)($in['token'] ?? '')); } catch (Throwable $e) { return false; }
        return nx_nsfw_allowed($acc);
    };
    if ($a === 'subs') {
        $ok = !empty($in['token']) && $adultOk();
        $out(['subs' => array_map(fn($s) => ['key' => $s['key'], 'name' => $s['name'], 'adult' => $s['adult']], np_subs($ok))]);
    }
    $e = np_sub((string)($in['sub'] ?? 'vrchat'));
    if (!$e) $out(['error' => 'Unbekannter Subreddit.'], 400);
    if ($e['adult']) {
        try { $acc = nx_auth((string)($in['token'] ?? '')); } catch (Throwable $ex) { $out(['error' => 'Nur mit Nexus-Konto.'], 401); }
        if (!nx_nsfw_allowed($acc)) $out(['error' => 'Nicht freigeschaltet.'], 403);
    }
    if ($a === 'feed') {
        $own = false;   // Besitzerin nur über das geprüfte Nexus-Konto, nie über Angaben im Anfragetext
        if (!empty($in['token'])) { try { $own = np_owner_account(nx_auth((string)$in['token'])); } catch (Throwable $ex) { $own = false; } }
        $out(['items' => np_feed($e['key'], (string)($in['sort'] ?? 'new'), $own), 'via' => 'ghostnode']);
    }
    if ($a === 'comments') $out(['items' => np_comments($e['key'], (string)($in['id'] ?? ''))]);
    $out(['error' => 'Unbekannte Aktion.'], 400);
} catch (RuntimeException $e) {
    $out(['error' => $e->getMessage() === 'reddit_not_configured' ? 'Reddit ist auf der GhostNode-Webseite noch nicht eingerichtet.' : $e->getMessage()], $e->getMessage() === 'reddit_not_configured' ? 503 : 502);
}
