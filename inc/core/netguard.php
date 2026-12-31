<?php
/**
 * 9.4 Gemeinsamer SSRF-Schutz für alle Abrufe fremder Adressen (Poster-Bildlinks, Feeds, Widgets, Link-Check, NSFW-Bilder …).
 * Ablauf je Sprung: Adresse prüfen (nur http/https, erlaubte Ports, keine Zugangsdaten in der URL), Host EINMAL auflösen
 * (A und AAAA), jede Adresse muss öffentlich sein (keine privaten, Loopback-, Link-Local-, CGNAT-, Doku-, Multicast- oder
 * reservierten Netze, IPv4-in-IPv6 mitgeprüft), die geprüfte IP wird für curl festgenagelt (CURLOPT_RESOLVE → kein DNS-Rebinding),
 * curl folgt selbst keiner Weiterleitung; jede Weiterleitung wird wieder von vorn geprüft (höchstens „redirects“ Sprünge).
 * Vorbild: der Abruf in inc/modules/activitypub.php (ap_target/ap_http) – hier verallgemeinert, eigene Umsetzung.
 * Test-Haken: $GLOBALS['__net_resolve'] = fn(host): array; $GLOBALS['__net_http'] = fn(method, url, ip, headers, body): array.
 */

class NetGuardError extends RuntimeException {}

const NET_BAD4 = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24',
    '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'];
const NET_BAD6 = ['::/128', '::1/128', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8'];
const NET_PORTS = [80, 443, 8080, 8443];

function net_in_cidr(string $bin, string $cidr): bool {
    [$net, $bits] = explode('/', $cidr); $nb = inet_pton($net); $bits = (int)$bits;
    if ($nb === false || strlen($nb) !== strlen($bin)) return false;
    $bytes = intdiv($bits, 8); $rest = $bits % 8;
    if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) return false;
    if ($rest === 0) return true;
    $mask = (0xff << (8 - $rest)) & 0xff;
    return (ord($bin[$bytes]) & $mask) === (ord($nb[$bytes]) & $mask);
}
/** öffentliche Unicast-Adresse? */
function net_ip_public(string $ip): bool {
    $bin = @inet_pton($ip);
    if ($bin === false) return false;
    if (strlen($bin) === 16) {
        if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return net_ip_public((string)inet_ntop(substr($bin, 12)));   // ::ffff:a.b.c.d
        foreach (NET_BAD6 as $c) if (net_in_cidr($bin, $c)) return false;
        return (ord($bin[0]) & 0xe0) === 0x20;   // nur 2000::/3
    }
    foreach (NET_BAD4 as $c) if (net_in_cidr($bin, $c)) return false;
    return true;
}
/** DNS einmal: alle A-/AAAA-Adressen */
function net_resolve(string $host): array {
    if (isset($GLOBALS['__net_resolve'])) return array_values((array)($GLOBALS['__net_resolve'])($host));
    $ips = (array)@gethostbynamel($host);
    foreach ((array)@dns_get_record($host, DNS_AAAA) as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
    return array_values(array_unique(array_filter($ips)));
}
/** Ziel prüfen → [scheme, host, port, ip]; wirft NetGuardError. $o['allow_local'] nur für Tests (z. B. PS_ALLOW_LOCAL=1). */
function net_target(string $url, array $o = []): array {
    if (strlen($url) > 2000) throw new NetGuardError('Adresse zu lang.');
    $p = parse_url($url);
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    if (!$p || !in_array($scheme, (array)($o['schemes'] ?? ['http', 'https']), true) || empty($p['host'])) throw new NetGuardError('Nur http(s)-Adressen sind erlaubt.');
    if (isset($p['user']) || isset($p['pass'])) throw new NetGuardError('Adressen mit Zugangsdaten sind nicht erlaubt.');
    $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
    if (!in_array($port, (array)($o['ports'] ?? NET_PORTS), true) && empty($o['allow_local'])) throw new NetGuardError('Dieser Port ist nicht erlaubt.');
    $host = strtolower(trim((string)$p['host'], '[]'));
    if (isset($o['host_ok']) && is_callable($o['host_ok']) && !($o['host_ok'])($host)) throw new NetGuardError('Dieses Ziel ist nicht erlaubt.');   // z. B. Freigabeliste, je Sprung
    if (filter_var($host, FILTER_VALIDATE_IP)) $ips = [$host];
    else {
        if (!preg_match('/^[a-z0-9_]([a-z0-9_-]{0,62}\.)*[a-z0-9-]{1,63}$/', $host)) throw new NetGuardError('Ungültiger Hostname.');
        if (empty($o['allow_local']) && (strpos($host, '.') === false || preg_match('/(^|\.)(localhost|local|internal|lan|home|arpa|invalid|onion)$/', $host))) throw new NetGuardError('Kein öffentlicher Host.');
        $ips = net_resolve($host);
    }
    if (!$ips) throw new NetGuardError('Host nicht auflösbar.');
    if (empty($o['allow_local'])) foreach ($ips as $ip) if (!net_ip_public((string)$ip)) throw new NetGuardError('Interne Adressen sind nicht erlaubt.');
    if (isset($o['ip_ok']) && is_callable($o['ip_ok'])) foreach ($ips as $ip) if (!($o['ip_ok'])((string)$ip)) throw new NetGuardError('Dieses Ziel ist nicht erlaubt.');   // z. B. die eigenen Adressen des Servers
    return [$scheme, $host, $port, (string)$ips[0]];
}
/** Kurzform: ist die Adresse ein erlaubtes, öffentliches Ziel? */
function net_url_ok(string $url, array $o = []): bool { try { net_target($url, $o); return true; } catch (NetGuardError $e) { return false; } }

/**
 * Sicherer Abruf → ['code', 'headers' (Kleinbuchstaben), 'body', 'error', 'url' (letztes Ziel), 'type'].
 * Optionen: method (GET|HEAD|POST), headers, body, max (Byte, Standard 5 MB), timeout (s), connect (s), redirects (Standard 3),
 * deadline (microtime, ab hier kein Abruf mehr; begrenzt die Zeit nach der Namensauflösung), agent, allow_local, ports, schemes, host_ok (fn(host): bool), ip_ok (fn(ip): bool) – beide gelten für jeden Sprung. Fehler stehen in 'error' (code 0), es wird nichts geworfen.
 */
function net_fetch(string $url, array $o = []): array {
    $method = strtoupper((string)($o['method'] ?? 'GET'));
    $max = (int)($o['max'] ?? 5242880);
    $hops = (int)($o['redirects'] ?? 3);
    for ($hop = 0; $hop <= $hops; $hop++) {
        try { [$scheme, $host, $port, $ip] = net_target($url, $o); }
        catch (NetGuardError $e) { return ['code' => 0, 'headers' => [], 'body' => '', 'error' => $e->getMessage(), 'url' => $url, 'type' => ''] + ($hop === 0 ? ['unsent' => true] : []); }
        if (isset($o['deadline'])) {   // Gesamtzeit samt Namensauflösung
            $left = (int)(((float)$o['deadline'] - microtime(true)) * 1000);
            if ($left < 200) return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Zeitüberschreitung.', 'url' => $url, 'type' => ''];
            if (defined('CURLOPT_TIMEOUT_MS')) $o['curl'] = [CURLOPT_TIMEOUT_MS => $left, CURLOPT_CONNECTTIMEOUT_MS => min($left, (int)($o['connect'] ?? 8) * 1000)] + (array)($o['curl'] ?? []);
        }
        $r = isset($GLOBALS['__net_http']) ? (array)($GLOBALS['__net_http'])($method, $url, $ip, (array)($o['headers'] ?? []), (string)($o['body'] ?? ''))
            : net_curl($method, $url, $host, $port, $ip, $o, $max);
        $r += ['code' => 0, 'headers' => [], 'body' => '', 'error' => ''];
        if (!empty($r['too_big']) || strlen((string)$r['body']) > $max) return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Antwort zu groß.', 'url' => $url, 'type' => ''];
        $code = (int)$r['code'];
        if (in_array($code, [301, 302, 303, 307, 308], true) && !empty($r['headers']['location'])) {
            $url = net_join($url, (string)$r['headers']['location']);
            if ($code === 303 || (($code === 301 || $code === 302) && $method === 'POST')) { $method = 'GET'; $o['body'] = ''; }
            continue;
        }
        if ($hop > 0) unset($r['unsent']);   // nach einer Weiterleitung ging die erste Anfrage schon raus
        $r['url'] = $url;
        $r['type'] = strtolower(trim(explode(';', (string)($r['headers']['content-type'] ?? ''))[0]));
        return $r;
    }
    return ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Zu viele Weiterleitungen.', 'url' => $url, 'type' => ''];
}
/** relative Weiterleitung auflösen */
function net_join(string $base, string $loc): string {
    $loc = trim($loc);
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $loc)) return $loc;
    $b = parse_url($base);
    $origin = ($b['scheme'] ?? 'https') . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
    if (strpos($loc, '//') === 0) return ($b['scheme'] ?? 'https') . ':' . $loc;
    if ($loc !== '' && $loc[0] === '/') return $origin . $loc;
    $dir = preg_replace('#/[^/]*$#', '/', (string)($b['path'] ?? '/'));
    return $origin . ($dir ?: '/') . $loc;
}
function net_curl(string $method, string $url, string $host, int $port, string $ip, array $o, int $max): array {
    if (!function_exists('curl_init')) return ['code' => 0, 'error' => 'Die PHP-Erweiterung cURL fehlt.'];
    $buf = ''; $hdr = [];
    $ch = curl_init($url);
    $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => (int)($o['timeout'] ?? 20), CURLOPT_CONNECTTIMEOUT => (int)($o['connect'] ?? 8), CURLOPT_NOSIGNAL => true,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip)],
        CURLOPT_USERAGENT => (string)($o['agent'] ?? 'GhostNode/1 (+https://ghostnode-labs.dev)'), CURLOPT_HTTPHEADER => (array)($o['headers'] ?? []), CURLOPT_ENCODING => '',
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdr) { if (preg_match('#^HTTP/#', $h)) $hdr = []; $p = strpos($h, ':'); if ($p !== false) $hdr[strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1)); return strlen($h); },
        CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf, $max) { $buf .= $d; return strlen($buf) > $max ? 0 : strlen($d); }];
    if ($method === 'HEAD') $opt[CURLOPT_NOBODY] = true;
    if (($o['body'] ?? '') !== '' && $method !== 'GET' && $method !== 'HEAD') $opt[CURLOPT_POSTFIELDS] = (string)$o['body'];
    if (isset($o['curl']) && is_array($o['curl'])) foreach ($o['curl'] as $k => $v) if (!in_array($k, [CURLOPT_FOLLOWLOCATION, CURLOPT_RESOLVE, CURLOPT_PROTOCOLS, CURLOPT_REDIR_PROTOCOLS, CURLOPT_URL], true)) $opt[$k] = $v;
    curl_setopt_array($ch, $opt);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $ok === false && strlen($buf) <= $max ? curl_error($ch) : '';
    // „unsent“: die Anfrage ging sicher nie raus (Name, Verbindung, TLS – oder Zeitüberschreitung, bevor ein Byte gesendet war)
    $no = $ok === false && $code === 0 && (in_array(curl_errno($ch), [5, 6, 7, 35, 51, 58, 59, 60, 77, 83, 90, 91], true) || (int)curl_getinfo($ch, CURLINFO_REQUEST_SIZE) === 0);
    curl_close($ch);
    if (strlen($buf) > $max) return ['code' => 0, 'headers' => $hdr, 'body' => '', 'error' => 'Antwort zu groß.', 'too_big' => true];
    return ['code' => $code, 'headers' => $hdr, 'body' => $buf, 'error' => $err] + ($no ? ['unsent' => true] : []);
}

/**
 * Mehrere Abrufe parallel (curl_multi) mit demselben Schutz wie net_fetch(): Ziel je Sprung prüfen, IP festnageln, Weiterleitungen
 * selbst und neu geprüft verfolgen. $reqs: key => ['url', 'headers' => [...]]. Optionen wie net_fetch (+ 'range').
 * → key => ['code', 'headers', 'body', 'error', 'url' (letztes Ziel), 'ms']
 */
function net_fetch_multi(array $reqs, array $o = []): array {
    $out = []; $t0 = []; $todo = [];
    foreach ($reqs as $k => $r) { $todo[$k] = ['url' => (string)$r['url'], 'headers' => (array)($r['headers'] ?? [])]; $t0[$k] = microtime(true); }
    $max = (int)($o['max'] ?? 8388608);
    $hops = (int)($o['redirects'] ?? 5);
    $parallel = max(1, (int)($o['parallel'] ?? 16));
    for ($round = 0; $round <= $hops && $todo; $round++) {
        $next = [];
        foreach (array_chunk($todo, $parallel, true) as $chunk) {
            $mh = !isset($GLOBALS['__net_http']) && function_exists('curl_multi_init') ? curl_multi_init() : null;
            $hs = []; $hdr = []; $buf = [];
            foreach ($chunk as $k => $r) {
                try { [, $host, $port, $ip] = net_target($r['url'], $o); }
                catch (NetGuardError $e) { $out[$k] = ['code' => 0, 'headers' => [], 'body' => '', 'error' => $e->getMessage(), 'url' => $r['url']]; continue; }
                if (isset($GLOBALS['__net_http'])) { $hs[$k] = (array)($GLOBALS['__net_http'])('GET', $r['url'], $ip, $r['headers'], '') + ['code' => 0, 'headers' => [], 'body' => '', 'error' => '']; continue; }
                if (!$mh) { $out[$k] = net_fetch($r['url'], $o + ['headers' => $r['headers']]); continue; }
                $hdr[$k] = []; $buf[$k] = '';
                $ch = curl_init($r['url']);
                $opt = [CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => (int)($o['connect'] ?? 8), CURLOPT_TIMEOUT => (int)($o['timeout'] ?? 12),
                    CURLOPT_NOSIGNAL => true, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => $r['headers'],
                    CURLOPT_USERAGENT => (string)($o['agent'] ?? 'GhostNode/1 (+https://ghostnode-labs.dev)'),
                    CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip)],
                    CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdr, $k) { if (preg_match('#^HTTP/#', $h)) $hdr[$k] = []; $p = strpos($h, ':'); if ($p !== false) $hdr[$k][strtolower(trim(substr($h, 0, $p)))] = trim(substr($h, $p + 1)); return strlen($h); },
                    CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf, $k, $max) { $buf[$k] .= $d; return strlen($buf[$k]) > $max ? 0 : strlen($d); }];
                if (!empty($o['range'])) $opt[CURLOPT_RANGE] = (string)$o['range'];
                curl_setopt_array($ch, $opt);
                curl_multi_add_handle($mh, $ch);
                $hs[$k] = $ch;
            }
            if ($mh && $hs) { do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 0.5); } while ($running && $st === CURLM_OK); }
            foreach ($hs as $k => $ch) {
                if (is_array($ch)) $res = $ch;
                else {
                    $res = ['code' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => $hdr[$k], 'body' => strlen($buf[$k]) > $max ? '' : $buf[$k], 'error' => strlen($buf[$k]) > $max ? 'Antwort zu groß.' : curl_error($ch)];
                    curl_multi_remove_handle($mh, $ch); curl_close($ch);
                }
                if (in_array((int)$res['code'], [301, 302, 303, 307, 308], true) && !empty($res['headers']['location'])) { $next[$k] = ['url' => net_join($chunk[$k]['url'], (string)$res['headers']['location']), 'headers' => $chunk[$k]['headers']]; continue; }
                $out[$k] = $res + ['url' => $chunk[$k]['url']];
            }
            if ($mh) curl_multi_close($mh);
        }
        $todo = $next;
    }
    foreach ($todo as $k => $r) $out[$k] = ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Zu viele Weiterleitungen.', 'url' => $r['url']];
    foreach ($out as $k => &$r) $r['ms'] = (int)round((microtime(true) - ($t0[$k] ?? microtime(true))) * 1000);
    return $out;
}
