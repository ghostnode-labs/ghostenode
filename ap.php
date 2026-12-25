<?php
/**
 * 9.2 Fediverse / ActivityPub – ein Einstiegspunkt, Router über ?r= (Rewrite-Regeln in .htaccess):
 *   /.well-known/webfinger        → ap.php?r=webfinger&resource=acct:<adresse>@<host>
 *   /.well-known/nodeinfo         → ap.php?r=nodeinfo-links      /ap/nodeinfo/2.1 → ap.php?r=nodeinfo
 *   /ap/u/<adresse>               → ap.php?r=actor&n=…           (outbox, followers, following, inbox)
 *   /ap/inbox                     → ap.php?r=inbox               (geteilte Inbox, POST)
 *   /ap/p/<id>                    → ap.php?r=note&id=…           /ap/a/create-<id> → ap.php?r=activity&id=…
 *   /ap/m/<bild>                  → ap.php?r=media&id=…          (nur SFW-Bilder föderierter Beiträge)
 * Alles Weitere (Regeln, Prüfungen, Zustellung) steht in inc/modules/activitypub.php.
 * <title>ActivityPub</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/activitypub.php';

header('X-Content-Type-Options: nosniff');
$r = (string)($_GET['r'] ?? '');
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$ip = client_ip();

function ap_out(int $code, ?array $data = null, string $type = 'application/activity+json; charset=utf-8', string $cache = 'public, max-age=300'): void {
    http_response_code($code);
    header('Content-Type: ' . $type);
    header('Cache-Control: ' . ($code === 200 ? $cache : 'no-store'));
    header('Vary: Accept');
    if ($data !== null) echo ap_json($data);
    exit;
}
/** Wünscht der Abrufer JSON (ActivityStreams)? Sonst Weiterleitung auf die HTML-Seite */
function ap_wants_json(): bool {
    $a = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    return strpos($a, 'application/activity+json') !== false || (strpos($a, 'application/ld+json') !== false && strpos($a, 'activitystreams') !== false) || strpos($a, 'application/json') !== false;
}
function ap_headers_lc(): array {
    $h = [];
    foreach ($_SERVER as $k => $v) if (strpos($k, 'HTTP_') === 0) $h[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
    if (isset($_SERVER['CONTENT_TYPE'])) $h['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
    if (isset($_SERVER['CONTENT_LENGTH'])) $h['content-length'] = (string)$_SERVER['CONTENT_LENGTH'];
    return $h;
}
/** „Authorized fetch“ (Admin-Schalter): Sammlungen und Beiträge nur mit gültiger Signatur (Actor + WebFinger bleiben offen, sonst findet niemand unseren Schlüssel) */
function ap_need_signed_get(): void {
    if (!ap_authfetch()) return;
    $h = ap_headers_lc();
    $sig = ap_sig_parse((string)($h['signature'] ?? ''));
    $keyId = (string)($sig['keyid'] ?? '');
    $owner = $keyId !== '' ? (ap_key_for($keyId)['owner'] ?? '') : '';
    $v = $owner !== '' ? ap_verify('GET', (string)($_SERVER['REQUEST_URI'] ?? '/'), $h, '', $owner, false) : ['ok' => false];
    if (!$v['ok'] || ap_blocked($owner)) ap_out(401, ['error' => 'Signatur nötig']);
}

try {
    ap_schema();
    if ($r === 'inbox') {
        header('Cache-Control: no-store');
        $body = (string)file_get_contents('php://input', false, null, 0, AP_MAX_BODY + 1);
        $slug = isset($_GET['n']) ? strtolower((string)$_GET['n']) : null;
        if ($slug !== null && !preg_match(ME_SLUG_RE, $slug)) { http_response_code(404); exit; }
        [$code] = ap_inbox($method, (string)($_SERVER['REQUEST_URI'] ?? '/'), ap_headers_lc(), $body, $slug, $ip);
        http_response_code($code);
        exit;
    }
    if (!in_array($method, ['GET', 'HEAD'], true)) { header('Allow: GET, HEAD'); ap_out(405, ['error' => 'Nur GET.']); }
    if (nw_rate_over('apget|' . $ip, 60)) ap_out(429, ['error' => 'Zu viele Anfragen.']);
    // R6b: auch bei ausgeschaltetem ActivityPub antwortet die Alt-Antwort umgezogener Actors (nur WebFinger + Actor, siehe inc/modules/apmove.php)
    if (!ap_enabled() && !in_array($r, ['webfinger', 'actor'], true)) ap_out(404, ['error' => 'Nicht gefunden.']);

    switch ($r) {
        case 'webfinger': {
            header('Access-Control-Allow-Origin: *');
            $wf = ap_webfinger((string)($_GET['resource'] ?? ''));
            if (!$wf && ($ws = ap_webfinger_slug((string)($_GET['resource'] ?? ''))) && ($lg = apm_legacy($ws)) && $lg['state'] === 'moved' && !$lg['live']) ap_out(410, ['error' => 'Umgezogen und nicht mehr erreichbar.'], 'application/jrd+json; charset=utf-8');   // Alt-Antwort abgelaufen
            if (!$wf) ap_out(404, ['error' => 'Nicht gefunden.'], 'application/jrd+json; charset=utf-8');
            ap_out(200, $wf, 'application/jrd+json; charset=utf-8');
        }
        case 'nodeinfo-links':
            header('Access-Control-Allow-Origin: *');
            ap_out(200, ['links' => [['rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.1', 'href' => ap_base() . '/ap/nodeinfo/2.1']]], 'application/json; charset=utf-8');
        case 'nodeinfo':
            header('Access-Control-Allow-Origin: *');
            ap_out(200, ap_nodeinfo(), 'application/json; profile="http://nodeinfo.diaspora.software/ns/schema/2.1#"; charset=utf-8');
        case 'actor': case 'outbox': case 'followers': case 'following': {
            $slug = strtolower((string)($_GET['n'] ?? ''));
            $loc = preg_match(ME_SLUG_RE, $slug) ? ap_local($slug) : null;
            if (!$loc && ($lg = apm_legacy($slug))) {   // R6b: umgezogen → nur der Actor mit movedTo; Sammlungen und alles nach Ablauf: 410
                if ($r !== 'actor' || !$lg['live']) ap_out(410, ['error' => 'Umgezogen.']);
                if (!ap_wants_json()) { header('Cache-Control: no-store'); header('Location: ' . $lg['target'], true, 302); exit; }
                ap_out(200, apm_legacy_doc($lg));
            }
            if (!$loc) ap_out(ap_enabled() && preg_match(ME_SLUG_RE, $slug) && ap_was_live($slug) ? 410 : 404, ['error' => 'Nicht gefunden.']);   // ausgeschaltet: alles 404 (nur die Alt-Antwort oben antwortet)
            if ($r === 'actor' && !ap_wants_json()) { header('Cache-Control: no-store'); header('Location: ' . me_profile_url($loc['slug']), true, 302); exit; }
            if ($r !== 'actor') ap_need_signed_get();
            $doc = $r === 'actor' ? ap_actor_doc($loc) : ($r === 'outbox' ? ap_outbox($loc, isset($_GET['page']) ? (string)$_GET['page'] : null) : ($r === 'followers' ? ap_followers_doc($loc) : ap_following_doc($loc)));
            if ($r === 'actor') $doc['@context'] = AP_CONTEXT;
            ap_out(200, $doc);
        }
        case 'note': case 'activity': {
            $raw = (string)($_GET['id'] ?? '');
            $id = $r === 'note' ? (ctype_digit($raw) ? (int)$raw : 0) : (preg_match('/^create-(\d{1,12})$/', $raw, $m) ? (int)$m[1] : 0);
            $hit = $id ? ap_note_lookup($id) : null;
            if (!$hit) ap_out(404, ['error' => 'Nicht gefunden.']);
            [$p, $loc] = $hit;
            if (!ap_wants_json()) { header('Cache-Control: no-store'); header('Location: ' . me_profile_url($loc['slug']), true, 302); exit; }
            ap_need_signed_get();
            $note = ap_note($p, $loc['slug']);
            ap_out(200, ['@context' => AP_CONTEXT[0]] + ($r === 'note' ? $note : ap_create_of($note)));
        }
        case 'media': {
            ap_need_signed_get();
            $hit = ap_media_lookup((string)($_GET['id'] ?? ''));
            if (!$hit || !isset(['image/jpeg' => 1, 'image/png' => 1, 'image/webp' => 1, 'image/gif' => 1][$hit[0]])) ap_out(404, ['error' => 'Nicht gefunden.']);
            header('Content-Type: ' . $hit[0]);
            header('Cache-Control: no-store');   // nach dem Löschen nirgends zwischengespeichert
            header('Cross-Origin-Resource-Policy: cross-origin');
            header("Content-Security-Policy: default-src 'none'; sandbox");
            header('Content-Length: ' . filesize($hit[1]));
            readfile($hit[1]);
            exit;
        }
    }
    ap_out(404, ['error' => 'Nicht gefunden.']);
} catch (Throwable $e) {
    error_log('ap.php: ' . $e->getMessage());
    ap_out(500, ['error' => 'Serverfehler.']);
}
