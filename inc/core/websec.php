<?php
/**
 * 9.4 Sicherheit für alle Seiten (zentral, damit keine Seite einzeln angepasst werden muss):
 *  - Sicherheits-Header als Rückfall in PHP (nginx/Apache setzen dieselben auf dem Root-Server, siehe server/ghostnode-root.sh):
 *    nosniff, Referrer-Policy, Einbetten nur von der eigenen Seite (frame-ancestors + X-Frame-Options), Permissions-Policy,
 *    eine durchgesetzte Grund-CSP (object-src/base-uri/frame-ancestors) und eine vollständige CSP zunächst nur als „Report-Only“,
 *    HSTS (mit Subdomains) nur über HTTPS. Seiten mit eigener, strengerer CSP überschreiben die Grund-CSP mit header().
 *  - CSRF-Token: an die Sitzung gebunden (HMAC über die Sitzungs-ID mit einem Schlüssel aus data/keys, wechselt bei jeder Anmeldung).
 *    Jedes <form method="post"> bekommt automatisch ein verstecktes Feld „_csrf“, jede Seite ein <meta name="csrf-token"> und
 *    assets/js/csrf.js, das fetch()/XMLHttpRequest an die eigene Seite den Kopf „X-CSRF-Token“ mitgibt und auch per Skript
 *    erzeugte Formulare ergänzt. Geprüft wird in same_origin_request()/guard_post() (inc/core/auth.php).
 * Ansatz (synchronizer token + Origin-Prüfung) nach den OWASP-Empfehlungen zu CSRF; eigene Umsetzung.
 */

const WEBSEC_CSP_BASE = "frame-ancestors 'self'; base-uri 'self'; object-src 'none'";
const WEBSEC_CSP_REPORT = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
    . "img-src 'self' data: blob: https:; media-src 'self' https: blob:; font-src 'self' data: https://fonts.gstatic.com; connect-src 'self' https: wss:; "
    . "frame-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com https://open.spotify.com https://player.twitch.tv https://www.google.com https://discord.com; "
    . "worker-src 'self' blob:; manifest-src 'self'; form-action 'self' https:; frame-ancestors 'self'; base-uri 'self'; object-src 'none'";

function websec_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}
/** Header-Liste (auch für Tests) */
function websec_header_list(bool $https): array {
    $h = [
        'X-Content-Type-Options: nosniff',
        'Referrer-Policy: strict-origin-when-cross-origin',
        'X-Frame-Options: SAMEORIGIN',
        'Permissions-Policy: camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()',
        'Content-Security-Policy: ' . WEBSEC_CSP_BASE,
        'Content-Security-Policy-Report-Only: ' . WEBSEC_CSP_REPORT,
        'Cross-Origin-Opener-Policy: same-origin-allow-popups',
    ];
    if ($https) $h[] = 'Strict-Transport-Security: max-age=31536000' . (getenv('GN_HSTS_SUB') === '0' ? '' : '; includeSubDomains');   // GN_HSTS_SUB=0: nur Hauptdomain
    return $h;
}
function websec_headers(): void {
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    foreach (websec_header_list(websec_https()) as $h) header($h);
}

/** 9.4: Name des Sitzungs-Cookies – über HTTPS mit „__Host-“-Präfix (nur Secure, Pfad /, keine Domain → keine Subdomain kann es setzen) */
function auth_cookie_name(): string { return websec_https() ? '__Host-GHOSTNODE' : 'GHOSTNODE'; }
function auth_has_cookie(): bool { return isset($_COOKIE[auth_cookie_name()]); }

// ---------- CSRF ----------
/** Token zu einer Sitzungs-ID (leer ohne Sitzung) */
function csrf_token_for(string $sid): string {
    if ($sid === '') return '';
    require_once __DIR__ . '/crypto.php';
    return rtrim(strtr(base64_encode(hash_hmac('sha256', 'csrf-v1|' . $sid, crypto_key('csrf'), true)), '+/', '-_'), '=');
}
/** Token der laufenden Sitzung ('' ohne Sitzung) */
function csrf_token(): string {
    $sid = (string)session_id();   // bleibt auch nach session_write_close() erhalten
    $n = auth_cookie_name();
    if ($sid === '' && isset($_COOKIE[$n]) && is_string($_COOKIE[$n])) $sid = (string)$_COOKIE[$n];   // Seite ohne Sitzungsstart
    return preg_match('/^[A-Za-z0-9,-]{16,256}$/', $sid) ? csrf_token_for($sid) : '';
}
/** mitgeschicktes Token: Formularfeld „_csrf“ oder Kopf „X-CSRF-Token“ */
function csrf_given(): string { return (string)($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''); }
function csrf_valid(): bool {
    $t = csrf_token(); $g = csrf_given();
    return $t !== '' && $g !== '' && hash_equals($t, $g);
}
function csrf_field(): string { $t = csrf_token(); return $t === '' ? '' : '<input type="hidden" name="_csrf" value="' . htmlspecialchars($t, ENT_QUOTES) . '">'; }

/** Ausgabe-Filter: Token in alle POST-Formulare, Meta-Tag + Skript in den Kopf (nur HTML, nur mit Sitzung) */
function csrf_inject(string $buf, ?string $token = null): string {
    $token = $token ?? csrf_token();
    if ($token === '' || $buf === '') return $buf;
    foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0 && stripos($h, 'text/html') === false) return $buf;
    $lead = ltrim(substr($buf, 0, 200));
    if ($lead === '' || $lead[0] !== '<') return $buf;   // JSON/Text ohne Content-Type nie anfassen
    $tok = htmlspecialchars($token, ENT_QUOTES);
    $field = '<input type="hidden" name="_csrf" value="' . $tok . '">';
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $buf = (string)preg_replace_callback('/<form\b[^>]*>/i', static function ($m) use ($field, $host) {
        if (!preg_match('/\bmethod\s*=\s*["\']?post\b/i', $m[0])) return $m[0];
        // nie an fremde Ziele (action mit anderem Host)
        if (preg_match('/\baction\s*=\s*["\']?\s*((?:https?:)?\/\/[^"\'\s>]+)/i', $m[0], $a)) {
            $ah = strtolower((string)parse_url((strpos($a[1], '//') === 0 ? 'https:' : '') . html_entity_decode($a[1]), PHP_URL_HOST));
            $ap = parse_url((strpos($a[1], '//') === 0 ? 'https:' : '') . html_entity_decode($a[1]), PHP_URL_PORT);
            if ($ah . ($ap ? ':' . $ap : '') !== $host) return $m[0];
        }
        return $m[0] . $field;
    }, $buf);
    if (stripos($buf, 'name="csrf-token"') === false) {
        $meta = '<meta name="csrf-token" content="' . $tok . '"><script src="assets/js/csrf.js"></script>';
        if (preg_match('/<head\b[^>]*>/i', $buf, $m, PREG_OFFSET_CAPTURE)) $buf = substr($buf, 0, $m[0][1] + strlen($m[0][0])) . $meta . substr($buf, $m[0][1] + strlen($m[0][0]));
    }
    return $buf;
}
function websec_start(): void {
    if (PHP_SAPI === 'cli' || isset($GLOBALS['__websec'])) return;
    $GLOBALS['__websec'] = true;
    websec_headers();
    ob_start(static function (string $buf, int $phase) {
        try { if (function_exists('vo_bar_inject')) $buf = vo_bar_inject($buf); } catch (Throwable $e) { /* Seite nie verlieren */ }   // „Ansicht als Rolle“: Ausgang auf jeder Seite
        try { return csrf_inject($buf); } catch (Throwable $e) { return $buf; }
    });
}
