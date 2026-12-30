<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔗 GhostLinks – eigene Kurzlinks mit QR-Code (links.php, l.php, Zentrale → GhostLinks). Eigene Umsetzung.
 *
 *  - Rechte: ghostlinks.create (eigene Links; kommt nie von selbst über Systemrollen – nur Besitzerin/RootAdmin, einzeln oder je Rolle),
 *    ghostlinks.manage (Moderation in der Zentrale, nur mit 2FA-Anmeldung).
 *  - Kurz-Domain (z. B. gnlabs.de): richtet „ghostnode links einrichten“ ein (Modul 81-links.sh); PHP kennt sie aus GN_LINKS_HOST.
 *    Ohne Kurz-Domain laufen die Links unter <Webseite>/l/<kürzel>.
 *  - Ziele werden nur geprüft, NIE abgerufen (kein SSRF); vom Host kommt nur das Symbol (inc/modules/gl_favicon.php). Statistik: nur Zähler je Tag und Geräteart – keine IP, kein Cookie,
 *    keine Browser-Kennung, kein Referrer. 18+-Ziele: nur neutrale Seite, weiter erst nach dem Tor auf der Hauptdomain.
 */
require_once __DIR__ . '/../core/site.php';
require_once __DIR__ . '/../core/netguard.php';

class GlError extends RuntimeException {}

const GL_ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';   // ohne 0, 1, l, o
const GL_RAND_LEN = 7;
const GL_HOLD_DAYS = 90;
const GL_MAX_URL = 2000;
const GL_MAX_MARKS = 20;
const GL_DEFAULTS = ['ghostlinks_day' => '30', 'ghostlinks_max' => '500', 'ghostlinks_new' => '1', 'ghostlinks_newdays' => '14', 'ghostlinks_blocklist' => '', 'ghostlinks_favicon' => '1'];
/** nie als eigenes Kürzel (auch in Verwechslungs-Schreibweise, gl_skeleton) */
const GL_RESERVED = ['admin', 'administrator', 'api', 'www', 'mail', 'login', 'logout', 'anmelden', 'register', 'konto', 'passwort', 'password', 'support', 'security',
    'sicherheit', 'help', 'hilfe', 'status', 'impressum', 'datenschutz', 'privacy', 'melden', 'report', 'abuse', 'ghost', 'ghostnode', 'ghostlinks', 'ghostid', 'gnlabs',
    'root', 'system', 'assets', 'static', 'robots', 'favicon', 'sitemap', 'well-known', 'index', 'qr', 'paypal', 'bank', 'verify', 'verifizieren'];
/** feste Wörter der Kurz-Domain → Seite der Webseite (gnlabs.de/home, auch mit .php). Ein eigener Kurzlink gleichen Namens geht vor. */
const GL_SEITEN = ['index' => '', 'home' => '', 'start' => '', 'startseite' => '', 'ghostnode' => '', 'links' => 'links.php', 'ghostlinks' => 'links.php', 'qr' => 'links.php',
    'login' => 'admin.php', 'anmelden' => 'admin.php', 'dashboard' => 'dashboard.php', 'downloads' => 'downloads.php', 'download' => 'downloads.php', 'changelog' => 'changelog.php',
    'roadmap' => 'Roadmap.php', 'status' => 'status.php', 'community' => 'community.php', 'events' => 'events.php', 'kalender' => 'calendar.php', 'calendar' => 'calendar.php',
    'wiki' => 'wiki.php', 'hilfe' => 'hilfe.php', 'help' => 'hilfe.php', 'medien' => 'medien.php', 'media' => 'medien.php', 'ghostmedia' => 'medien.php', 'ghostbot' => 'ghostbot.php',
    'market' => 'market.php', 'marktplatz' => 'market.php', 'linkcheck' => 'linkcheck.php', 'melden' => 'l.php?melden=1', 'regeln' => 'regeln.php', 'impressum' => 'impressum.php', 'datenschutz' => 'datenschutz.php',
    'privacy' => 'datenschutz.php', 'transparenz' => 'transparenz.php', 'infrastruktur' => 'infrastruktur.php', 'lizenzen' => 'lizenzen.php'];
/** bewusst nur ein kleiner Kern – Meldungen und Moderation fangen den Rest */
const GL_BADWORDS = ['nazi', 'hitler', 'heil', 'nigger', 'nigga', 'faggot', 'hurensohn', 'fotze', 'kinderporn', 'childporn', 'loli', 'shota', 'cub-porn'];
/** andere Kurzlink-Dienste (Ketten verschleiern das Ziel) – Unterdomains zählen mit */
const GL_SHORTENERS = ['bit.ly', 'bitly.com', 't.co', 'tinyurl.com', 'goo.gl', 'is.gd', 'v.gd', 'ow.ly', 'buff.ly', 'rb.gy', 'cutt.ly', 'shorturl.at', 'tiny.cc', 'rebrand.ly',
    't.ly', 'bl.ink', 'short.io', 'shorte.st', 'adf.ly', 'x.co', 's.id', 'lnkd.in', 'trib.al', 'soo.gd', 'qr.ae', 'qrco.de', 'shorturl.com', 'urlz.fr', 'kurzelinks.de', 'n9.cl', 'tiny.one'];
/** eigene 18+-Seiten: Kurzlinks darauf werden automatisch wie 18+ behandelt */
const GL_ADULT_PAGES = ['g18.php', 'g18api.php', 'g18live.php', 'nsfw.php', 'strip.php', 'stripapi.php', 'chat18.php', 'darkroom-gate.php', 'alter18.php', 'daten18.php', 'regeln18.php', 'auszeit18.php'];
const GL_ADULT_SUBS = ['darkroom', 'strip'];
const GL_REASONS = ['phishing' => 'Betrug oder Phishing', 'malware' => 'Schadsoftware', 'illegal' => 'Rechtswidriger Inhalt', 'spam' => 'Spam', 'jugend' => 'Nicht jugendfrei ohne Schutz', 'other' => 'Etwas anderes'];

// ---------------------------------------------------------------- Adressen

function gl_env(string $k): string { $v = (string)($_SERVER[$k] ?? ''); return $v !== '' ? $v : (string)getenv($k); }
function gl_hostname_ok(string $h): bool { return (bool)preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{2,59})$/', $h); }
/** Kurz-Domain ('' = keine) */
function gl_host(): string { $h = strtolower(gl_env('GN_LINKS_HOST')); return gl_hostname_ok($h) ? $h : ''; }
/** Aufruf kommt über den vhost der Kurz-Domain (setzt nur nginx) */
function gl_short_request(): bool { return (string)($_SERVER['GN_LINKS_SHORT'] ?? '') === '1' && gl_host() !== ''; }
/** Adresse der Webseite ohne / am Ende */
function gl_site(): string {
    $s = rtrim(gl_env('GN_LINKS_SITE'), '/');
    if ($s !== '' && preg_match('#^https://[a-z0-9.\-]+(:\d{1,5})?$#i', $s)) return $s;
    $main = strtolower((string)(json_decode(setting('domains_cfg', ''), true)['main'] ?? ''));
    if ($main !== '' && gl_hostname_ok($main)) return 'https://' . $main;
    require_once __DIR__ . '/../core/accounts.php';
    return rtrim(acc_base_url(), '/');
}
function gl_site_host(): string { return strtolower((string)parse_url(gl_site(), PHP_URL_HOST)); }
function gl_short_url(string $code): string { $h = gl_host(); return $h !== '' ? 'https://' . $h . '/' . $code : gl_site() . '/l/' . $code; }

/** festes Wort → volle Adresse auf der Webseite, null = keins */
function gl_seite(string $wort): ?string { $w = strtolower($wort); return isset(GL_SEITEN[$w]) ? gl_site() . '/' . GL_SEITEN[$w] : null; }

// ---------------------------------------------------------------- Kürzel

/** Verwechslungen: Trennzeichen weg, Ziffern wie Buchstaben */
function gl_skeleton(string $c): string { return str_replace('l', 'i', strtr(str_replace(['-', '_'], '', strtolower($c)), '01345', 'oieas')); }
function gl_code_format(string $c): bool { return (bool)preg_match('/^[a-z0-9][a-z0-9_-]{2,39}$/D', $c); }
function gl_code_reserved(string $c): bool {
    $s = gl_skeleton($c);
    foreach ([...GL_RESERVED, ...array_keys(GL_SEITEN)] as $w) if ($s === gl_skeleton($w)) return true;
    foreach (GL_BADWORDS as $w) if (str_contains($s, gl_skeleton($w))) return true;
    return false;
}
/** frei = weder vergeben noch nach dem Löschen gesperrt */
function gl_code_free(string $c, ?int $now = null): bool {
    $st = site_db()->prepare('SELECT 1 FROM gl_links WHERE code = ?'); $st->execute([$c]); $used = (bool)$st->fetchColumn(); $st->closeCursor();
    if ($used) return false;
    $st = site_db()->prepare('SELECT 1 FROM gl_held WHERE code = ? AND bis > ?'); $st->execute([$c, $now ?? time()]); $held = (bool)$st->fetchColumn(); $st->closeCursor();
    return !$held;
}
function gl_random_code(int $len = GL_RAND_LEN): string {
    for ($try = 0; $try < 50; $try++) {
        $c = '';
        for ($i = 0; $i < $len; $i++) $c .= GL_ALPHABET[random_int(0, strlen(GL_ALPHABET) - 1)];
        if (!gl_code_reserved($c) && gl_code_free($c)) return $c;
    }
    throw new GlError('Es ließ sich kein freies Kürzel erzeugen.');
}

// ---------------------------------------------------------------- Ziel prüfen (nur Text, nie ein Abruf)

/**
 * Prüft ein Ziel und baut es aus den geprüften Teilen neu zusammen (Host als Punycode, keine Steuer-/Leerzeichen, nie Benutzer:Passwort).
 * @return array{url:string,host:string,adult:bool}
 */
function gl_target_check(string $raw): array {
    $raw = trim($raw);
    if ($raw === '') throw new GlError('Bitte ein Ziel angeben.');
    if (strlen($raw) > GL_MAX_URL) throw new GlError('Die Adresse ist zu lang (höchstens ' . GL_MAX_URL . ' Zeichen).');
    if (!mb_check_encoding($raw, 'UTF-8') || preg_match('/[\x00-\x20\x7f\\\\<>"`{}|^]|[\x{80}-\x{9f}\x{a0}\x{2028}\x{2029}\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}\x{feff}]/u', $raw))
        throw new GlError('Die Adresse enthält Leerzeichen oder unerlaubte Zeichen.');
    if (!preg_match('#^(https?)://([^/?\#]*)([^?\#]*)(\?[^\#]*)?(\#.*)?$#i', $raw, $m)) throw new GlError('Nur Adressen mit http:// oder https:// sind möglich.');
    [, $scheme, $auth, $path] = $m; $query = $m[4] ?? ''; $frag = $m[5] ?? '';
    $scheme = strtolower($scheme);
    if ($auth === '') throw new GlError('In der Adresse fehlt der Rechnername.');
    if (str_contains($auth, '@')) throw new GlError('Adressen mit Benutzername oder Passwort sind nicht erlaubt.');
    if (str_contains($auth, '%')) throw new GlError('Der Rechnername darf nicht %-kodiert sein.');
    $port = '';
    if ($auth[0] === '[') {
        if (!preg_match('/^\[([0-9a-fA-F:.]+)\](?::(\d{1,5}))?$/', $auth, $a)) throw new GlError('Ungültige Adresse.');
        $port = $a[2] ?? '';
        $bin = @inet_pton($a[1]);
        if ($bin === false || strlen($bin) !== 16 || !net_ip_public($a[1]) || substr($bin, 0, 12) === "\0\0\0\0\0\0\0\0\0\0\xff\xff" || substr($bin, 0, 12) === str_repeat("\0", 12))
            throw new GlError('Private oder interne Ziele sind nicht erlaubt.');
        $host = '[' . inet_ntop($bin) . ']';
    } else {
        if (!preg_match('/^([^:]+)(?::(\d*))?$/u', $auth, $a)) throw new GlError('Ungültige Adresse.');
        $host = $a[1]; $port = $a[2] ?? '';
        if (preg_match('/[^\x20-\x7e]/', $host)) {
            if (!function_exists('idn_to_ascii')) throw new GlError('Adressen mit Sonderzeichen bitte als Punycode (xn--…) angeben.');
            $host = (string)idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES, INTL_IDNA_VARIANT_UTS46);
            if ($host === '') throw new GlError('Ungültiger Rechnername.');
        }
        $host = strtolower(rtrim($host, '.'));
        if ($host === '' || !preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/', $host) || strlen($host) > 253) throw new GlError('Ungültiger Rechnername.');
        $labels = explode('.', $host);
        if (preg_match('/^(\d+|0x[0-9a-f]*)$/', end($labels))) {
            // sieht wie eine IP-Adresse aus: nur die übliche Schreibweise, nur öffentlich (dezimal/hex/oktal sind Tarnungen)
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) throw new GlError('Ungültige IP-Adresse.');
            if (!net_ip_public($host)) throw new GlError('Private oder interne Ziele sind nicht erlaubt.');
        } else {
            if (count($labels) < 2) throw new GlError('Private oder interne Ziele sind nicht erlaubt.');
            if (preg_match('/(^|\.)(localhost|localdomain|local|internal|intranet|lan|home|home\.arpa|corp|private|test|invalid|example|arpa|onion|i2p)$/', $host)
                || preg_match('/(^|\.)(nip\.io|sslip\.io|xip\.io|localtest\.me|lvh\.me|traefik\.me)$/', $host)) throw new GlError('Private oder interne Ziele sind nicht erlaubt.');
            foreach ($labels as $l) if (strlen($l) > 63 || $l[0] === '-' || substr($l, -1) === '-') throw new GlError('Ungültiger Rechnername.');
        }
    }
    if ($port !== '') { if ((int)$port < 1 || (int)$port > 65535) throw new GlError('Ungültiger Port.'); $port = ':' . (int)$port; }
    $enc = fn(string $s) => preg_replace_callback('/[^\x21-\x7e]+/', fn($x) => rawurlencode($x[0]), $s);
    $url = $scheme . '://' . $host . $port . $enc($path) . $enc($query) . $enc($frag);
    if (strlen($url) > GL_MAX_URL) throw new GlError('Die Adresse ist zu lang (höchstens ' . GL_MAX_URL . ' Zeichen).');
    $short = gl_host();
    foreach (GL_SHORTENERS as $s) if (gl_host_under($host, $s)) throw new GlError('Andere Kurzlink-Dienste sind als Ziel nicht erlaubt.');
    if ($short !== '' && gl_host_under($host, $short)) throw new GlError('Ein Kurzlink kann nicht auf GhostLinks selbst zeigen.');
    $norm = gl_norm_path($path);
    if (gl_own_base($host) === $host && preg_match('#(^|/)(l\.php$|l\.php/|l/)#i', $norm)) throw new GlError('Ein Kurzlink kann nicht auf GhostLinks selbst zeigen.');
    if (gl_blocked_target($url, $host)) throw new GlError('Dieses Ziel steht auf der Sperrliste.');
    return ['url' => $url, 'host' => $host, 'adult' => gl_own_adult($host, $norm, $query)];
}
function gl_host_under(string $host, string $base): bool { return $host === $base || str_ends_with($host, '.' . $base); }
/** eigene Adressen der Webseite: Haupt- und Neben-Domains (Zentrale → Domains), Zweit-Domain des Servers – je mit und ohne www */
function gl_own_hosts(): array {
    $c = json_decode(setting('domains_cfg', ''), true); $c = is_array($c) ? $c : [];
    $out = [];
    foreach ([gl_site_host(), gl_env('GN_ALT_DOMAIN'), $c['main'] ?? '', ...array_map(fn($d) => is_array($d) ? ($d['host'] ?? '') : '', (array)($c['domains'] ?? []))] as $h) {
        $h = preg_replace('/^www\./', '', strtolower((string)$h));
        if ($h !== '') { $out[$h] = true; $out['www.' . $h] = true; }
    }
    return array_keys($out);
}
/** $host selbst = eigene Adresse, die eigene Domain darüber = Unterdomain, '' = fremd */
function gl_own_base(string $host): string {
    $own = gl_own_hosts();
    if (in_array($host, $own, true)) return $host;
    foreach ($own as $o) if (str_ends_with($host, '.' . $o)) return $o;
    return '';
}
/** Pfad so, wie der Server ihn liest: dekodiert, ohne //, /./ und /../ */
function gl_norm_path(string $path): string {
    $out = [];
    foreach (explode('/', str_replace('\\', '/', rawurldecode($path))) as $s) { if ($s === '' || $s === '.') continue; if ($s === '..') { array_pop($out); continue; } $out[] = $s; }
    return strtolower(implode('/', $out));
}
function gl_own_adult(string $host, string $norm, string $query): bool {
    $base = gl_own_base($host);
    if ($base === '') return false;
    if ($base !== $host) { foreach (GL_ADULT_SUBS as $s) if (gl_host_under($host, $s . '.' . $base)) return true; return false; }
    $first = explode('/', $norm);
    foreach ($first as $seg) if (in_array($seg, GL_ADULT_PAGES, true)) return true;
    return in_array('medien.php', $first, true) && stripos(rawurldecode($query), 'nsfw') !== false;
}
/** Sperrliste der Zentrale: je Zeile eine Domain (samt Unterdomains) oder ein Muster mit * über die ganze Adresse */
function gl_blocklist(): array {
    return array_values(array_filter(array_map(fn($l) => strtolower(trim($l)), preg_split('/\R/', setting('ghostlinks_blocklist', GL_DEFAULTS['ghostlinks_blocklist'])) ?: []), fn($l) => $l !== '' && $l[0] !== '#'));
}
/** Eintrag so ablegen, dass er wirkt: ganze Adresse → Domain bzw. Muster (mit Pfad), Umlaute → Punycode */
function gl_block_rule(string $l): string {
    $l = strtolower(trim($l));
    if ($l === '' || $l[0] === '#') return $l;
    if (str_contains($l, '*')) return preg_replace('/\*{2,}/', '*', $l);
    if (!preg_match('~^(?:[a-z][a-z0-9+.-]*://)?([^/?#:]+)(?::\d+)?([/?#].*)?$~u', $l, $m)) return $l;
    $host = trim($m[1], '.');
    if (preg_match('/[^\x20-\x7e]/', $host) && function_exists('idn_to_ascii')) $host = (string)idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) ?: $host;
    $path = $m[2] ?? '';
    return $path === '' || $path === '/' ? $host : '*://' . $host . $path . '*';
}
function gl_blocked_target(string $url, string $host): bool {
    foreach (gl_blocklist() as $rule) {
        if (str_contains($rule, '*')) { if (preg_match('#^' . str_replace('\*', '.*', preg_quote($rule, '#')) . '$#i', $url)) return true; }
        elseif (gl_host_under($host, rtrim($rule, '.'))) return true;
    }
    return false;
}

// ---------------------------------------------------------------- Rechte

function gl_has(?array $u, string $perm): bool { return $u !== null && !empty($u['id']) && in_array($perm, (array)($u['permissions'] ?? []), true); }
/** ohne Grenzen (Mengen, Neu-Konto-Vorschau): Besitzerin, RootAdmin, Moderation */
function gl_unlimited(array $u): bool { return roles_is_owner($u) || roles_is_superuser($u) || gl_has($u, 'ghostlinks.manage'); }
/**
 * Das zentrale 18+-Tor (v18_allowed: Verified 18+, NSFW an, kein Not-Aus/Ein-Klick-Privat, 18+-Auszeit, nur-Team-Sperre, nie „Ansicht als Rolle“) –
 * für alle anderen steht nichts davon im HTML. Bewusst OHNE das Recht nsfw.browse: das gehört zur Galerie; für einzelne 18+-Links gilt wie auf der
 * Linkseite (nsfw_links_gate_ok) nur das Tor, und eigene 18+-Seiten prüfen hinter dem Link ihre Rechte selbst.
 */
function gl_adult_ok(?array $u): bool {
    if (!$u) return false;
    try { require_once __DIR__ . '/botsso.php'; return botsso_verified18($u); } catch (Throwable $e) { return false; }
}
/** Einzelheiten (Ziel, Titel, Notiz) dieses Links gerade nicht zeigen – auch nicht der eigenen Person, z. B. bei Ein-Klick-Privat oder Not-Aus */
function gl_hidden(array $r, bool $gate): bool { return (int)$r['adult'] === 1 && !$gate; }
function gl_setting_int(string $k): int { return max(0, (int)setting($k, GL_DEFAULTS[$k])); }

// ---------------------------------------------------------------- Anlegen / Ändern

function gl_marks_clean(string $s): string {
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtolower($s)) ?: [] as $m) {
        if ($m === '') continue;
        if (!preg_match('/^[a-z0-9_-]{1,20}$/D', $m)) throw new GlError('Aushang-Kennungen: 1–20 Zeichen a–z, 0–9, - und _.');
        $out[$m] = true;
    }
    if (count($out) > GL_MAX_MARKS) throw new GlError('Höchstens ' . GL_MAX_MARKS . ' Aushang-Kennungen je Link.');
    return implode(',', array_keys($out));
}
function gl_ts(string $s): int {
    $s = trim($s);
    if ($s === '') return 0;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2})?$/', $s)) throw new GlError('Ungültiges Ablaufdatum.');
    $t = strtotime(strlen($s) === 10 ? $s . ' 23:59:59' : $s);
    if ($t === false) throw new GlError('Ungültiges Ablaufdatum.');
    return $t;
}
/** gemeinsame Felder aus dem Formular */
function gl_fields(array $u, array $in, ?array $old): array {
    $t = gl_target_check((string)($in['target'] ?? ''));
    $exp = gl_ts((string)($in['expires'] ?? ''));
    if ($exp !== 0 && $exp <= time() && (!$old || $exp !== (int)$old['expires'])) throw new GlError('Das Ablaufdatum liegt in der Vergangenheit.');
    $max = max(0, min(1000000000, (int)($in['max_hits'] ?? 0)));
    $adult = $t['adult'] || ($old && (int)$old['adult'] === 1 && !gl_adult_ok($u)) || (gl_adult_ok($u) && !empty($in['adult']));
    $pw = (string)($in['password'] ?? '');
    $hash = $old['pass_hash'] ?? '';
    if (!empty($in['password_off'])) $hash = '';
    elseif ($pw !== '') {
        if (mb_strlen($pw) < 4 || strlen($pw) > 72) throw new GlError('Passwort: 4 bis 72 Zeichen.');
        $hash = password_hash($pw, PASSWORD_DEFAULT);
    }
    return ['target' => $t['url'], 'host' => $t['host'], 'title' => mb_substr(trim((string)($in['title'] ?? '')), 0, 100), 'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 500),
        'expires' => $exp, 'max_hits' => $max, 'adult' => $adult ? 1 : 0, 'pass_hash' => $hash, 'marks' => gl_marks_clean((string)($in['marks'] ?? ''))];
}
/** neue Konten: fremde Ziele zeigen erst die Vorschau (Einstellung, Zentrale) – beim Speichern festgehalten, ob das Ziel frei ist */
function gl_approved_for(array $u, string $host): int {
    if (gl_unlimited($u)) return 1;
    $own = preg_replace('/^www\./', '', gl_site_host());
    return $own !== '' && ($host === $own || $host === 'www.' . $own) ? 1 : 0;
}

function gl_create(array $u, array $in, ?int $now = null): array {
    $now = $now ?? time();
    if (!gl_has($u, 'ghostlinks.create')) throw new GlError('Dafür fehlt das Recht „GhostLinks“.');
    $uid = (int)$u['id']; $db = site_db();
    if (!gl_unlimited($u)) {
        $st = $db->prepare('SELECT COUNT(*) FROM gl_links WHERE user_id = ?'); $st->execute([$uid]);
        if ((int)$st->fetchColumn() >= gl_setting_int('ghostlinks_max')) throw new GlError('Höchstzahl an Links erreicht (' . gl_setting_int('ghostlinks_max') . ') – bitte alte löschen.');
        $st = $db->prepare('SELECT n FROM gl_quota WHERE user_id = ? AND day = ?'); $st->execute([$uid, date('Y-m-d', $now)]);
        if ((int)$st->fetchColumn() >= gl_setting_int('ghostlinks_day')) throw new GlError('Tagesgrenze erreicht (' . gl_setting_int('ghostlinks_day') . ' neue Links) – morgen wieder.');
    }
    $f = gl_fields($u, $in, null);
    $code = strtolower(trim((string)($in['code'] ?? '')));
    if ($code === '') $code = gl_random_code();
    else {
        if (!gl_code_format($code)) throw new GlError('Kürzel: 3–40 Zeichen a–z, 0–9, - und _ (erstes Zeichen Buchstabe oder Ziffer).');
        if (gl_code_reserved($code) && !gl_unlimited($u)) throw new GlError('Dieses Kürzel ist reserviert.');
        if (!gl_code_free($code, $now)) throw new GlError('Dieses Kürzel ist vergeben oder noch gesperrt.');
    }
    try {
        $db->prepare('INSERT INTO gl_links (code, user_id, target, title, note, created, updated, expires, max_hits, hits, pass_hash, active, adult, blocked, block_reason, approved, marks)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 1, ?, 0, ?, ?, ?)')
           ->execute([$code, $uid, $f['target'], $f['title'], $f['note'], $now, $now, $f['expires'], $f['max_hits'], $f['pass_hash'], $f['adult'], '', gl_approved_for($u, $f['host']), $f['marks']]);
    } catch (PDOException $e) { throw new GlError('Dieses Kürzel ist vergeben.'); }
    $db->prepare('INSERT INTO gl_quota (user_id, day, n) VALUES (?, ?, 1) ON CONFLICT(user_id, day) DO UPDATE SET n = n + 1')->execute([$uid, date('Y-m-d', $now)]);
    $db->prepare('DELETE FROM gl_quota WHERE user_id = ? AND day < ?')->execute([$uid, date('Y-m-d', $now - 2 * 86400)]);
    gl_audit('GhostLinks: angelegt', $code . ($f['adult'] ? '' : ' → ' . $f['target']), 'info', $u);
    return gl_find($code);
}
/** eigener Link (oder GlError – fremde sind wie nicht vorhanden) */
function gl_own(array $u, int $id): array {
    $st = site_db()->prepare('SELECT * FROM gl_links WHERE id = ? AND user_id = ?'); $st->execute([$id, (int)$u['id']]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$r) throw new GlError('Diesen Link gibt es nicht.');
    return $r;
}
function gl_update(array $u, int $id, array $in): void {
    if (!gl_has($u, 'ghostlinks.create')) throw new GlError('Dafür fehlt das Recht „GhostLinks“.');
    $old = gl_own($u, $id);
    if (gl_hidden($old, gl_adult_ok($u))) throw new GlError('Dieser Link lässt sich gerade nicht bearbeiten.');
    $f = gl_fields($u, $in, $old);
    $changed = $f['target'] !== $old['target'];
    $approved = $changed ? gl_approved_for($u, $f['host']) : (int)$old['approved'];
    site_db()->prepare('UPDATE gl_links SET target = ?, title = ?, note = ?, updated = ?, expires = ?, max_hits = ?, pass_hash = ?, adult = ?, approved = ?, marks = ?, active = ? WHERE id = ? AND user_id = ?')
        ->execute([$f['target'], $f['title'], $f['note'], time(), $f['expires'], $f['max_hits'], $f['pass_hash'], $f['adult'], $approved, $f['marks'], empty($in['active']) ? 0 : 1, $id, (int)$u['id']]);
    if ($changed) gl_audit('GhostLinks: Ziel geändert', $old['code'] . ($f['adult'] || (int)$old['adult'] ? '' : ': ' . $old['target'] . ' → ' . $f['target']), 'info', $u);
}
function gl_toggle(array $u, int $id): bool {
    if (!gl_has($u, 'ghostlinks.create')) throw new GlError('Dafür fehlt das Recht „GhostLinks“.');
    $r = gl_own($u, $id);
    $on = (int)$r['active'] ? 0 : 1;
    site_db()->prepare('UPDATE gl_links SET active = ?, updated = ? WHERE id = ?')->execute([$on, time(), $id]);
    return (bool)$on;
}
/** Zeile samt Zählern weg, Kürzel bleibt 90 Tage gesperrt */
function gl_remove_row(array $r, ?int $now = null): void {
    $db = site_db(); $now = $now ?? time();
    foreach (['gl_days', 'gl_marks', 'gl_reports'] as $t) $db->prepare('DELETE FROM ' . $t . ' WHERE link_id = ?')->execute([(int)$r['id']]);
    $db->prepare('DELETE FROM gl_links WHERE id = ?')->execute([(int)$r['id']]);
    $db->prepare('INSERT OR REPLACE INTO gl_held (code, bis) VALUES (?, ?)')->execute([$r['code'], $now + GL_HOLD_DAYS * 86400]);
    $db->prepare('DELETE FROM gl_held WHERE bis <= ?')->execute([$now]);
}
function gl_delete(array $u, int $id): string {
    $r = gl_own($u, $id);   // Löschen geht auch ohne Recht (eigene Daten)
    if ((int)$r['blocked']) throw new GlError('Gesperrte Links kann nur die Moderation löschen.');
    gl_remove_row($r);
    gl_audit('GhostLinks: gelöscht', $r['code'], 'info', $u);
    return (string)$r['code'];
}
function gl_list(int $uid): array {
    $st = site_db()->prepare('SELECT * FROM gl_links WHERE user_id = ? ORDER BY created DESC, id DESC'); $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Aufruf

/** EINE indexierte Abfrage (samt Stand des Kontos) */
function gl_find(string $code): ?array {
    if (!gl_code_format($code)) return null;
    $st = site_db()->prepare('SELECT l.*, u.active AS u_active, u.expires_at AS u_expires, u.created_at AS u_created FROM gl_links l JOIN users u ON u.id = l.user_id WHERE l.code = ?');
    $st->execute([$code]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** '' = leitet weiter, sonst 'unknown' | 'gone' | 'blocked' */
function gl_state(?array $r, ?int $now = null): string {
    $now = $now ?? time();
    if (!$r) return 'unknown';
    if ((int)$r['blocked'] || !(int)($r['u_active'] ?? 1)) return 'blocked';
    if (!empty($r['u_expires']) && strtotime((string)$r['u_expires']) < $now) return 'blocked';   // Konto auf Zeit abgelaufen
    if (!(int)$r['active']) return 'unknown';
    if ((int)$r['expires'] && (int)$r['expires'] <= $now) return 'gone';
    if ((int)$r['max_hits'] && (int)$r['hits'] >= (int)$r['max_hits']) return 'gone';
    if (gl_blocked_target((string)$r['target'], strtolower((string)parse_url((string)$r['target'], PHP_URL_HOST)))) return 'blocked';
    return '';
}
/** gelöschtes Kürzel (noch gesperrt)? – nur für unbekannte Aufrufe */
function gl_held(string $code): bool {
    if (!gl_code_format($code)) return false;
    $st = site_db()->prepare('SELECT 1 FROM gl_held WHERE code = ? AND bis > ?'); $st->execute([$code, time()]); $h = (bool)$st->fetchColumn(); $st->closeCursor();
    return $h;
}
/** neues Konto + fremdes, nicht freigegebenes Ziel → erst die Vorschau-Seite */
function gl_needs_preview(array $r, ?int $now = null): bool {
    if ((int)$r['approved'] || setting('ghostlinks_new', GL_DEFAULTS['ghostlinks_new']) !== '1') return false;
    $created = strtotime((string)($r['u_created'] ?? ''));
    return $created === false || ($now ?? time()) - $created < gl_setting_int('ghostlinks_newdays') * 86400;
}
/** Geräteart aus der Browser-Kennung – die Kennung selbst wird nie gespeichert. 'b' Bot, 'm' Handy, 'd' Desktop */
function gl_ua_kind(string $ua): string {
    if ($ua === '' || preg_match('/bot|crawl|spider|slurp|preview|externalhit|curl|wget|python|httpclient|headless|monitor|whatsapp|telegram|discord|mastodon|pleroma|pixelfed|synapse/i', $ua)) return 'b';
    return preg_match('/Mobi|Android|iPhone|iPad|iPod/i', $ua) ? 'm' : 'd';
}
/**
 * Aufruf zählen. false = Höchstzahl erreicht (atomar, auch bei gleichzeitigen Aufrufen). Bots zählen nur in der Tages-Statistik,
 * nie gegen die Höchstzahl (l.php leitet sie bei begrenzten Links nicht weiter).
 */
function gl_count(array $r, string $kind, string $mark = '', ?int $now = null): bool {
    $db = site_db(); $id = (int)$r['id'];
    if ($kind !== 'b') {
        $st = $db->prepare('UPDATE gl_links SET hits = hits + 1 WHERE id = ? AND (max_hits = 0 OR hits < max_hits)'); $st->execute([$id]);
        if ($st->rowCount() !== 1) return false;
    }
    try {
        $db->prepare('INSERT INTO gl_days (link_id, day, kind, n) VALUES (?, ?, ?, 1) ON CONFLICT(link_id, day, kind) DO UPDATE SET n = n + 1')->execute([$id, date('Y-m-d', $now ?? time()), $kind]);
        if ($mark !== '' && $kind !== 'b' && in_array($mark, explode(',', (string)$r['marks']), true))
            $db->prepare('INSERT INTO gl_marks (link_id, mark, n) VALUES (?, ?, 1) ON CONFLICT(link_id, mark) DO UPDATE SET n = n + 1')->execute([$id, $mark]);
    } catch (Throwable $e) { error_log('gl_count: ' . $e->getMessage()); }   // Zähler darf das Weiterleiten nie aufhalten
    return true;
}
/** Zähler der letzten $days Tage: ['d' => n, 'm' => n, 'b' => n, 'marks' => [mark => n]] */
function gl_stats(array $ids, int $days = 30): array {
    $out = [];
    foreach ($ids as $id) $out[(int)$id] = ['d' => 0, 'm' => 0, 'b' => 0, 'marks' => []];
    if (!$out) return $out;
    $in = implode(',', array_fill(0, count($out), '?'));
    $st = site_db()->prepare("SELECT link_id, kind, SUM(n) AS n FROM gl_days WHERE link_id IN ($in) AND day >= ? GROUP BY link_id, kind");
    $st->execute([...array_keys($out), date('Y-m-d', time() - ($days - 1) * 86400)]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $out[(int)$x['link_id']][$x['kind']] = (int)$x['n'];
    $st = site_db()->prepare("SELECT link_id, mark, n FROM gl_marks WHERE link_id IN ($in)"); $st->execute(array_keys($out));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $out[(int)$x['link_id']]['marks'][$x['mark']] = (int)$x['n'];
    return $out;
}

// ---------------------------------------------------------------- Melden (ohne Konto, ohne gespeicherte IP)

/** Schlüssel für die Bremse: IPv4 ganz, IPv6 nur das /64-Netz */
function gl_ip_key(string $ip): string {
    $b = @inet_pton($ip);
    return is_string($b) && strlen($b) === 16 && substr($b, 0, 12) !== "\0\0\0\0\0\0\0\0\0\0\xff\xff" ? bin2hex(substr($b, 0, 8)) . '::/64' : $ip;
}
function gl_report(string $code, string $reason, string $note, string $ip, ?int $now = null): string {
    $now = $now ?? time();
    $ok = 'Danke – die Meldung ist bei der Moderation.';
    if (!isset(GL_REASONS[$reason])) throw new GlError('Bitte einen Grund wählen.');
    require_once __DIR__ . '/nexuswarn.php';
    if (nw_rate_over('gl-rep|' . $ip, 5) || nw_rate_over('gl-rep-all', 60)) throw new GlError('Zu viele Meldungen in kurzer Zeit – bitte kurz warten.');
    $r = gl_find(strtolower(trim($code)));
    if (!$r) return $ok;   // gleiche Antwort: kein Abfragen, welche Kürzel es gibt
    $db = site_db();
    $st = $db->prepare("SELECT COUNT(*) FROM gl_reports WHERE link_id = ? AND status = 'open'"); $st->execute([(int)$r['id']]);
    if ((int)$st->fetchColumn() >= 20) return $ok;
    $db->prepare("INSERT INTO gl_reports (link_id, code, reason, note, created, status, handled_by, handled_at) VALUES (?, ?, ?, ?, ?, 'open', 0, 0)")
       ->execute([(int)$r['id'], $r['code'], $reason, mb_substr(trim(str_replace("\r", '', $note)), 0, 500), $now]);
    // kein Eintrag im Protokoll: der trüge IP-Adresse und Browser-Kennung der meldenden Person – die Meldung selbst ist der Nachweis
    return $ok;
}

// ---------------------------------------------------------------- Moderation

function gl_need_manage(array $me): void {
    if (!gl_has($me, 'ghostlinks.manage') || !empty($me['preview'])) throw new GlError('Dafür fehlt das Recht „GhostLinks moderieren“.');
}
function gl_mod_link(string $ref): array {
    $ref = strtolower(trim($ref));
    if (preg_match('#(?:^|/)([a-z0-9][a-z0-9_-]{2,39})\+?/?$#', $ref, $m)) $ref = $m[1];
    $r = gl_find($ref);
    if (!$r) throw new GlError('Diesen Link gibt es nicht.');
    return $r;
}
/** Rang: niemand moderiert Links von Besitzerin/RootAdmin oder höher gestellten Konten; bei gleichem Rang keine von anderen Moderierenden (und keine eigenen) */
function gl_rank_why(array $me, int $uid): string {
    if (roles_is_owner($me)) return '';
    $t = user_load($uid);
    if (!$t) return '';
    if ($uid === (int)$me['id']) return 'Eigene Links moderiert jemand anderes.';
    $a = roles_rank($me); $b = roles_rank($t);
    return roles_is_owner($t) || roles_is_superuser($t) || $b > $a || ($b === $a && gl_has($t, 'ghostlinks.manage')) ? 'Dieser Link gehört einem Konto, das im Rang gleich oder über dir steht.' : '';
}
const GL_REPORT_KEEP = 180 * 86400;   // erledigte Meldungen danach löschen
function gl_close_reports(int $link, int $by): void {
    site_db()->prepare("DELETE FROM gl_reports WHERE status = 'done' AND handled_at < ?")->execute([time() - GL_REPORT_KEEP]);
    site_db()->prepare("UPDATE gl_reports SET status = 'done', handled_by = ?, handled_at = ? WHERE link_id = ? AND status = 'open'")->execute([$by, time(), $link]);
}
/** @param string $what block | unblock | approve | delete | dismiss | user */
function gl_mod(array $me, string $what, string $ref, string $reason = ''): string {
    gl_need_manage($me);
    $r = gl_mod_link($ref);
    if (($no = gl_rank_why($me, (int)$r['user_id'])) !== '') throw new GlError($no);
    $db = site_db(); $id = (int)$r['id']; $reason = mb_substr(trim($reason), 0, 200);
    switch ($what) {
        case 'block':
            $db->prepare('UPDATE gl_links SET blocked = 1, block_reason = ? WHERE id = ?')->execute([$reason, $id]);
            gl_close_reports($id, (int)$me['id']); $msg = 'Link ' . $r['code'] . ' gesperrt.'; break;
        case 'unblock':
            $db->prepare("UPDATE gl_links SET blocked = 0, block_reason = '' WHERE id = ?")->execute([$id]); $msg = 'Link ' . $r['code'] . ' freigegeben.'; break;
        case 'approve':
            // nur für das hier gelesene Ziel (die Rückmeldung nennt es) – nie für ein gerade ausgetauschtes
            $st = $db->prepare('UPDATE gl_links SET approved = 1 WHERE id = ? AND target = ?'); $st->execute([$id, $r['target']]);
            $msg = 'Ziel von ' . $r['code'] . ((int)$r['adult'] ? '' : ' (' . $r['target'] . ')') . ' leitet jetzt ohne Vorschau weiter.'; break;
        case 'dismiss':
            gl_close_reports($id, (int)$me['id']); $msg = 'Meldungen zu ' . $r['code'] . ' erledigt.'; break;
        case 'delete':
            gl_remove_row($r); $msg = 'Link ' . $r['code'] . ' gelöscht (Kürzel 90 Tage gesperrt).'; break;
        case 'user':
            $st = $db->prepare('UPDATE gl_links SET blocked = 1, block_reason = ? WHERE user_id = ? AND blocked = 0'); $st->execute([$reason, (int)$r['user_id']]);
            $n = $st->rowCount();
            $db->prepare("UPDATE gl_reports SET status = 'done', handled_by = ?, handled_at = ? WHERE status = 'open' AND link_id IN (SELECT id FROM gl_links WHERE user_id = ?)")->execute([(int)$me['id'], time(), (int)$r['user_id']]);
            $msg = 'Alle Links dieses Kontos gesperrt (' . $n . ').'; break;
        default: throw new GlError('Unbekannte Aktion.');
    }
    gl_audit('GhostLinks: Moderation', $what . ' ' . $r['code'] . ' · Konto #' . (int)$r['user_id'] . ($reason !== '' ? ' · ' . $reason : ''), 'warn', $me);
    return $msg;
}
function gl_settings_save(array $me, array $in): string {
    gl_need_manage($me);
    set_setting('ghostlinks_new', empty($in['new']) ? '0' : '1');
    set_setting('ghostlinks_favicon', empty($in['favicon']) ? '0' : '1');
    set_setting('ghostlinks_newdays', (string)max(1, min(365, (int)($in['newdays'] ?? 14))));
    set_setting('ghostlinks_day', (string)max(1, min(10000, (int)($in['day'] ?? 30))));
    set_setting('ghostlinks_max', (string)max(1, min(100000, (int)($in['max'] ?? 500))));
    $lines = [];
    foreach (preg_split('/\R/', (string)($in['blocklist'] ?? '')) ?: [] as $l) { $l = gl_block_rule($l); if ($l !== '') $lines[$l] = true; if (count($lines) >= 2000) break; }
    set_setting('ghostlinks_blocklist', implode("\n", array_keys($lines)));
    gl_audit('GhostLinks: Einstellungen', 'Vorschau für neue Konten ' . (empty($in['new']) ? 'aus' : 'an') . ' · Sperrliste ' . count($lines) . ' Einträge', 'info', $me);
    return 'Einstellungen gespeichert.';
}
function gl_open_reports(): array {
    return site_db()->query("SELECT r.*, l.target, l.updated AS l_updated, l.blocked, l.approved, l.user_id, l.adult, u.username FROM gl_reports r JOIN gl_links l ON l.id = r.link_id JOIN users u ON u.id = l.user_id
                             WHERE r.status = 'open' ORDER BY r.created DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
}
function gl_open_count(): int { return (int)site_db()->query("SELECT COUNT(*) FROM gl_reports WHERE status = 'open'")->fetchColumn(); }

// ---------------------------------------------------------------- Konto

function gl_export_user(int $uid): array {
    $rows = gl_list($uid); $stats = gl_stats(array_column($rows, 'id'), 3650);
    $gate = gl_adult_ok(user_load($uid));   // wie in me_export: 18+-Einzelheiten nur bei offenem Tor
    foreach ($rows as &$x) if (gl_hidden($x, $gate)) { $x['target'] = 'weiterer Link (Einzelheiten auf Anfrage)'; $x['title'] = $x['note'] = ''; }
    unset($x);
    return array_map(fn($r) => ['kuerzel' => $r['code'], 'ziel' => $r['target'], 'titel' => $r['title'], 'notiz' => $r['note'], 'angelegt' => date('c', (int)$r['created']),
        'ablauf' => (int)$r['expires'] ? date('c', (int)$r['expires']) : null, 'aufrufe' => (int)$r['hits'], 'gesperrt' => (bool)$r['blocked'], 'zaehler' => $stats[(int)$r['id']] ?? null], $rows);
}
function gl_delete_user(int $uid): void {
    foreach (gl_list($uid) as $r) gl_remove_row($r);
    site_db()->prepare('DELETE FROM gl_quota WHERE user_id = ?')->execute([$uid]);
}
function gl_audit(string $action, string $detail, string $level, array $user): void {
    if (function_exists('audit')) audit($action, $detail, $level, $user);
}
