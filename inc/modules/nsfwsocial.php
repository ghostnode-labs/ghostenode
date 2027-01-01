<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: gemeinsame Regeln für die Quellen über die GhostSocial API (Reddit, RedGIFs, X) – eigene Umsetzung.
 *
 * Freigabe je Quelle kommt aus dem Dienst (GET /v1/providers → access: aus | besitzerin | alle; gesetzt mit
 * „ghostnode socialapi <quelle> an|aus|besitzerin|alle“). Die Webseite prüft zusätzlich selbst:
 *   - Not-Aus (nx_panic_on) ⇒ keine dieser Quellen, für niemanden.
 *   - Besitzerin (RootAdmin-Sitzung) ⇒ Quelle sichtbar (auch ohne Dienst – dann mit Einrichtungs-Hinweis).
 *     Ausnahme GhostSky 18+ (Anbieter Bluesky): nur das echte Konto der Besitzerin oder das Einzelrecht + volles 18+-Tor (nsfw_bsky_access).
 *   - alle anderen ⇒ nur bei access = „alle“ UND dem 18+-Tor der Galerie: angemeldet, Recht nsfw.browse, Verified 18+
 *     (botsso_verified18 – schließt den Not-Aus ein) und bestätigtes Alter. Ohne Sitzung (Bot, Cron, CLI) nie.
 * Schlüssel: die Besitzerin nutzt den Besitzerin-Schlüssel (sa_call prüft die Sitzung selbst noch einmal), alle anderen IMMER
 * den normalen Schlüssel der Webseite (read, adult). Die Webseite hat für diese Quellen keinen eigenen Zwischenspeicher –
 * zwischengespeichert wird nur im Dienst, dort mit der Freigabe im Schlüssel (Ergebnisse aus „besitzerin“ nie unter „alle“).
 * Medien laden nie über diesen Server: nur Adressen genau erlaubter Rechner (https), abgespielt direkt vom Anbieter im Browser
 * (referrerpolicy no-referrer); der vorhandene Bild-Proxy gilt nur für Vorschaubilder.
 */
require_once __DIR__ . '/socialapi.php';

/** Galerie-Quelle → Anbieter im Dienst, dessen Freigabe gilt */
const NSFW_SOCIAL_SA = ['reddit' => 'arcticshift', 'redgifs' => 'redgifs', 'x' => 'fxtwitter', 'pixiv' => 'pixiv', 'bluesky' => 'bluesky'];
/** unabhängig von der Freigabe im Dienst nie für alle: Pixiv nur die Besitzerin; Bluesky (GhostSky 18+) nur die Besitzerin oder per Einzelrecht (nsfw_bsky_access) */
const NSFW_SOCIAL_OWNER_ONLY = ['pixiv', 'bluesky'];

/** Erlaubte Rechner je Quelle (genau diese Namen, nur https) – Bilder (Vorschau/Proxy) und Videos/GIFs (Abspielen im Browser) */
const NSFW_SOCIAL_IMG_HOSTS = [
    'reddit'  => ['i.redd.it', 'preview.redd.it', 'external-preview.redd.it', 'i.imgur.com'],
    'redgifs' => ['media.redgifs.com'],
    'x'       => ['pbs.twimg.com'],
    'pixiv'   => ['i.pximg.net'],   // nur über den Bild-Proxy (Referer), nie direkt
    'bluesky' => ['cdn.bsky.app', 'video.bsky.app'],   // video.bsky.app: nur die Vorschaubilder der Videos
];
const NSFW_SOCIAL_VIDEO_HOSTS = [
    'reddit'  => ['v.redd.it', 'preview.redd.it', 'i.imgur.com', 'media.redgifs.com'],   // media.redgifs.com: RedGIFs-Links in Reddit-Beiträgen
    'redgifs' => ['media.redgifs.com'],
    'x'       => ['video.twimg.com'],
    'pixiv'   => [],                // keine Videos (Ugoira: nur erstes Bild + Link)
    'bluesky' => ['video.bsky.app'],   // immer HLS-Listen
];
/** HLS-Listen (mit Ton) nur von diesen Rechnern */
const NSFW_SOCIAL_HLS_HOSTS = ['v.redd.it', 'video.twimg.com', 'video.bsky.app'];

function nsfw_social_is(string $p): bool { return isset(NSFW_SOCIAL_SA[$p]); }

/**
 * Medien (SFW-Modus): Rohkennzeichen eines Beitrags der GhostSocial API → 'sfw' | 'nsfw' | '' (keine Angabe). Gelesen werden die Felder
 * nsfw (Dienst), over_18 (Reddit), possibly_sensitive (X) – direkt und unter „platform“ – sowie die 18+-Kennzeichen des Subreddits
 * (subreddit_over18, over18). 'sfw' nur, wenn mindestens eine Angabe da ist und ALLE vorhandenen ausdrücklich „nein“ sagen.
 */
function nsfw_social_rr(array $it): string {
    $seen = false;
    foreach ([$it, is_array($it['platform'] ?? null) ? $it['platform'] : []] as $src) {
        foreach (['nsfw', 'over_18', 'over18', 'possibly_sensitive', 'subreddit_over18', 'sensitive'] as $k) {
            if (!array_key_exists($k, $src)) continue;
            $seen = true;
            if ($src[$k] !== false && $src[$k] !== 0 && $src[$k] !== '0' && $src[$k] !== 'false') return 'nsfw';
        }
    }
    return $seen ? 'sfw' : '';
}

function nsfw_social_panic(): bool {
    if (!function_exists('nx_panic_on')) require_once __DIR__ . '/nexusacct.php';
    return nx_panic_on();
}

/** Besitzerin? RootAdmin-Sitzung (Test-Haken $GLOBALS['__sa_superuser']). Ohne Sitzung (CLI, Bot) nie. */
function nsfw_social_owner(): bool {
    if (isset($GLOBALS['__sa_superuser'])) return (bool)$GLOBALS['__sa_superuser'];
    if (!function_exists('current_user')) return false;
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/../admin/server_tab.php';
    $u = current_user();
    return $u !== null && sv_is_superuser($u);
}

/** 18+-Tor der Galerie für alle anderen (Test-Haken $GLOBALS['__nsfw_gate18']) */
function nsfw_social_gate18(): bool {
    if (isset($GLOBALS['__nsfw_gate18'])) return (bool)$GLOBALS['__nsfw_gate18'] && !nsfw_social_panic();
    if (!function_exists('current_user')) return false;
    $u = current_user();
    if ($u === null || empty($u['id'])) return false;
    require_once __DIR__ . '/botsso.php';
    return botsso_nsfw18($u) && setting('nsfw_age_' . (int)$u['id'], '') !== '';   // Recht nsfw.browse + Verified 18+ (inkl. Not-Aus) + Alter bestätigt
}

/** 🔞 Einzelrecht für die Quelle GhostSky 18+ (nur die Besitzerin vergibt es, nie über eine Rolle, nie von selbst für RootAdmins) */
const NSFW_BSKY_PERM = 'medien.ghostsky18';
/**
 * Abrufe beim Dienst je Minute: je freigeschaltetem Konto und für alle Freigeschalteten zusammen (die Besitzerin ist ausgenommen).
 * Ein Abruf sind bis zu 3 bei Bluesky, der Dienst erlaubt dort 60 je Minute für alle (auch SFW-Suchen) – darum bleibt Luft.
 */
const NSFW_BSKY_RATE = 10;
const NSFW_BSKY_RATE_ALLE = 12;

/**
 * Darf die angemeldete Person GhostSky 18+ JETZT? 'owner' = echtes Konto der Besitzerin, 'frei' = Einzelrecht UND volles 18+-Tor
 * (nsfw.browse, Verified 18+, NSFW an, kein Not-Aus/Ein-Klick-Privat/Auszeit, Alter bestätigt), '' = nicht. Nie „Ansicht als Rolle“,
 * ein RootAdmin-Status allein reicht nicht. Das Recht wird bei jedem Aufruf frisch aus der Datenbank gelesen; jeder Fehler = ''.
 */
function nsfw_bsky_access(): string {
    try {
        if (nsfw_social_panic() || !function_exists('current_user')) return '';
        $u = current_user();
        if (!$u || empty($u['id']) || !empty($u['preview']) || empty($u['active']) || user_expired($u)) return '';
        require_once __DIR__ . '/age18acc.php';
        if (acc18_is_real_owner($u)) return 'owner';
        require_once __DIR__ . '/botsso.php';
        // Sitzung (2FA-Beweis, nie aus einer Rolle) UND Datenbank jetzt (Entzug/Ablauf wirkt mitten im Aufruf)
        if (!in_array(NSFW_BSKY_PERM, (array)($u['permissions'] ?? []), true) || !in_array(NSFW_BSKY_PERM, uperm_effective((int)$u['id']), true)) return '';
        return botsso_nsfw18($u) && setting('nsfw_age_' . (int)$u['id'], '') !== '' ? 'frei' : '';
    } catch (Throwable $e) { error_log('nsfw_bsky_access: ' . get_class($e)); return ''; }
}

/**
 * Zeilen aus GET /v1/providers je Anbieter im Dienst (id → enabled, access, budget …) – einmal je Anfrage gelesen (normaler Schlüssel,
 * nur Status, keine Inhalte). Test-Haken: $GLOBALS['__sa_rows'][<anbieter>]; ist nur der ältere Haken __sa_access gesetzt, gibt es keine Zeilen.
 */
function nsfw_social_rows(): array {
    if (isset($GLOBALS['__sa_rows']) && is_array($GLOBALS['__sa_rows'])) return $GLOBALS['__sa_rows'];
    if (isset($GLOBALS['__sa_access'])) return [];
    static $list = null;
    if ($list === null) {
        $list = [];
        if (sa_ready()) {
            [$code, $j] = sa_call('/v1/providers', [], ['timeout' => 4]);
            if ($code === 200 && !empty($j['ok'])) foreach ((array)($j['providers'] ?? []) as $pr) if (is_array($pr) && is_string($pr['id'] ?? null)) $list[$pr['id']] = $pr;
        }
    }
    return $list;
}
/** Freigabe eines Anbieters im Dienst (nach seiner id dort): 'aus' | 'besitzerin' | 'alle' | '' (Dienst fehlt / Anbieter unbekannt) */
function nsfw_social_sa_access(string $sa): string {
    $pr = nsfw_social_rows()[$sa] ?? null;
    if (!is_array($pr)) return '';
    if (empty($pr['enabled'])) return 'aus';
    return in_array($pr['access'] ?? '', ['aus', 'besitzerin', 'alle'], true) ? $pr['access'] : (!empty($pr['grey']) ? 'besitzerin' : 'alle');
}

/**
 * Freigabe einer Quelle im Dienst: 'aus' | 'besitzerin' | 'alle' | '' (Dienst nicht eingerichtet/nicht erreichbar).
 * Test-Haken $GLOBALS['__sa_access'][<galerie-quelle>].
 */
function nsfw_social_access(string $p): string {
    if (isset($GLOBALS['__sa_access']) && is_array($GLOBALS['__sa_access'])) return (string)($GLOBALS['__sa_access'][$p] ?? '');
    return nsfw_social_sa_access(NSFW_SOCIAL_SA[$p] ?? '');
}

/** Ist die Quelle für die aktuelle Person an? (Not-Aus ⇒ nie; Besitzerin ⇒ immer; sonst nur „alle“ + 18+-Tor)
 *  X: an, wenn FxTwitter (Konten) ODER die offizielle X-API (Hashtags, Anbieter „x“) für alle freigegeben ist – was davon geht, prüft nsfwx.php. */
function nsfw_social_on(string $p): bool {
    if (!nsfw_social_is($p) || nsfw_social_panic()) return false;
    if ($p === 'bluesky') return nsfw_bsky_access() !== '';   // GhostSky 18+: eigene Regel, nie über den RootAdmin-Status
    if (nsfw_social_owner()) return true;
    if (in_array($p, NSFW_SOCIAL_OWNER_ONLY, true)) return false;   // nie für andere – unabhängig von der Freigabe im Dienst
    return (nsfw_social_access($p) === 'alle' || ($p === 'x' && nsfw_social_sa_access('x') === 'alle')) && nsfw_social_gate18();
}

/** Dienst bereit für diese Person: Besitzerin braucht ihren Schlüssel (oder Freigabe „alle“), alle anderen „alle“ */
function nsfw_social_ready(string $p): bool {
    if (!sa_ready()) return false;
    // GhostSky 18+: der Besitzerin-Schlüssel zählt nur für sie selbst, Freigeschaltete brauchen die Freigabe „alle“ im Dienst
    if ($p === 'bluesky') { $a = nsfw_bsky_access(); return $a !== '' && (($a === 'owner' && sa_cfg()['owner'] !== '') || nsfw_social_access($p) === 'alle'); }
    if (nsfw_social_owner()) return sa_cfg()['owner'] !== '' || nsfw_social_access($p) === 'alle';
    return nsfw_social_access($p) === 'alle';
}

/**
 * Abruf für eine Galerie-Quelle: Besitzerin ⇒ Besitzerin-Schlüssel (sofern vorhanden), alle anderen ⇒ normaler Schlüssel.
 * 18+ ($adult) nur hier gesetzt – die Aufrufer haben das Tor (nsfw_social_on) vorher geprüft.
 */
function nsfw_social_call(string $p, string $path, array $query, bool $adult, int $timeout = 20): array {
    if (!nsfw_social_on($p)) return [403, ['ok' => false, 'error' => ['code' => 'forbidden']]];
    if ($adult) $query['adult'] = 1;
    if ($p === 'bluesky') {
        // nur die festen Bluesky-Pfade dieser Quelle; der Besitzerin-Schlüssel gehört allein ihr, Freigeschaltete laufen über den normalen
        if (!str_starts_with($path, '/v1/bluesky/')) return [403, ['ok' => false, 'error' => ['code' => 'forbidden']]];
        if (nsfw_bsky_access() !== 'owner') {
            require_once __DIR__ . '/nexuswarn.php';
            // erst das eigene Maß: wer darüber ist, zählt nicht auch noch gegen alle
            if (nw_rate_over('ghostsky18|' . (int)(current_user()['id'] ?? 0), NSFW_BSKY_RATE) || nw_rate_over('ghostsky18|alle', NSFW_BSKY_RATE_ALLE)) return [429, ['ok' => false, 'error' => ['code' => 'local_limit']]];
            return sa_call($path, $query, ['timeout' => $timeout]);
        }
        return sa_call($path, $query, sa_cfg()['owner'] !== '' ? ['owner' => true, 'owner_verified' => true, 'timeout' => $timeout] : ['timeout' => $timeout]);
    }
    $owner = nsfw_social_owner() && sa_cfg()['owner'] !== '';
    return sa_call($path, $query, $owner ? ['owner' => true, 'timeout' => $timeout] : ['timeout' => $timeout]);
}

/** nur https, genau einer der Rechner, keine Zeichen, die aus HTML/CSS/JSON ausbrechen könnten, kein Benutzer/Port */
function nsfw_social_url_ok(string $u, array $hosts): bool {
    if ($u === '' || strlen($u) > 2000 || preg_match('/["\'<>\s\\\\`]/', $u) !== 0) return false;
    $p = parse_url($u);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return false;
    return in_array(strtolower((string)($p['host'] ?? '')), $hosts, true);
}
function nsfw_social_img_ok(string $p, string $u): bool { return nsfw_social_url_ok($u, NSFW_SOCIAL_IMG_HOSTS[$p] ?? []); }
function nsfw_social_video_ok(string $p, string $u): bool { return nsfw_social_url_ok($u, NSFW_SOCIAL_VIDEO_HOSTS[$p] ?? []); }
function nsfw_social_hls_ok(string $u): bool {
    return nsfw_social_url_ok($u, NSFW_SOCIAL_HLS_HOSTS) && preg_match('#\.m3u8$#', (string)parse_url($u, PHP_URL_PATH)) === 1;
}

/** alle Rechner für die CSP der Galerie (media-src) – genau diese, kein Platzhalter; Rechner nur der Besitzerin-Quellen stehen bei niemand anderem */
function nsfw_social_media_hosts(): array {
    $h = NSFW_SOCIAL_HLS_HOSTS;
    foreach (NSFW_SOCIAL_VIDEO_HOSTS as $l) $h = array_merge($h, $l);
    foreach (NSFW_SOCIAL_OWNER_ONLY as $p) if (!nsfw_social_on($p)) $h = array_diff($h, NSFW_SOCIAL_VIDEO_HOSTS[$p] ?? []);
    return array_values(array_unique($h));
}

/** RedGIFs-ID aus einem Link (redgifs.com/watch/<id>, /ifr/<id>, i.redgifs.com/i/<id>.jpg) oder '' */
function nsfw_redgifs_id_of(string $u): string {
    return preg_match('#^https://(?:www\.|v3\.)?redgifs\.com/(?:watch|ifr)/([A-Za-z]{3,80})(?:[/?\#].*)?$#', $u, $m) || preg_match('#^https://i\.redgifs\.com/i/([A-Za-z]{3,80})\.[a-z]{3,4}$#', $u, $m) ? strtolower($m[1]) : '';
}

/** Wörter für die Sperrlisten */
function nsfw_social_words(string $s): array {
    return array_values(array_filter(preg_split('/[^\p{L}\p{N}_]+/u', mb_strtolower($s)) ?: [], 'strlen'));
}
/**
 * Sperrlisten (fest: Minderjährige + eigene Blacklist + $extra der Person) auf Texte (Titel, Beschreibung) und ganze Werte
 * (Schlagwörter, Flair, Subreddit, Konto). Mehrteilige Einträge („big_word“) passen auch auf Wortfolgen im Text.
 */
function nsfw_social_blocked(array $texts, array $whole, array $extra = [], ?array $list = null): bool {   // $list: eigene Sperrliste statt nsfw_blacklist() (RedGIFs: nur die harte Liste)
    $words = [];
    foreach ($texts as $t) $words = array_merge($words, nsfw_social_words(mb_substr((string)$t, 0, 4000)));
    $w = array_values(array_filter(array_map(fn($x) => nsfw_norm_tag((string)$x), $whole), 'strlen'));
    foreach ($w as $x) $words = array_merge($words, nsfw_social_words(str_replace('_', ' ', $x)));   // auch Teile von Schlagwörtern („cute_loli“)
    if (nsfw_minor_defr(implode("\n", array_merge(array_map(fn($t) => mb_substr((string)$t, 0, 4000), array_values($texts)), $w)))) return true;   // deutsch/französisch (nsfw.php)
    $joined = '_' . implode('_', $words) . '_';
    foreach (array_merge($list ?? nsfw_blacklist(), $extra) as $b) {
        if ($b === '') continue;
        if (in_array($b, $w, true) || in_array($b, $words, true) || (strpos($b, '_') !== false && strpos($joined, '_' . $b . '_') !== false)) return true;
    }
    return false;
}

/** „cub“/„kid“ als Wortteil in Hashtags und Namen */
const NSFW_SOCIAL_TEIL_RX = '/cub|kid|(?:little|small|lil)(?:girl|boy)/';
/** ganze harmlose Wörter, vorher entfernt (nie einzelne Nachbarbuchstaben als Ausnahme: „cubanthro“, „falconcub“ bleiben gesperrt) */
const NSFW_SOCIAL_TEIL_OK = '/incub(?:us|i|at)|succub(?:us|i)|concubin|scuba|acubens|cubi(?:c|sm|st)|cube[sd]?$|cuban?$|kidney|kidnap|kidding|(?<![a-z])skid/';
/** Schutz-Hinweise („minors dni“, „no minors“) sind kein Treffer – nur für die zusätzliche Wortprüfung, die übrigen Listen sehen den ganzen Text */
const NSFW_SOCIAL_HINWEIS_RX = '/(?<![\p{L}\p{N}])(?:no minors(?: allowed)?|minors? (?:dni|do not interact|don[\x27’]?t interact|(?:will be |get )?blocked))(?![\p{L}\p{N}])/iu';
const NSFW_BSKY_SETUP = 'Bluesky kommt über die GhostSocial API. Auf dem Server als root: „ghostnode socialapi install“ bzw. „ghostnode update“.';
const NSFW_BSKY_REFUSED = 'Bluesky lehnt die Suche ohne Anmeldung gerade ab (HTTP 403). Konten („@name“) gehen meist weiter – die Suche bitte später noch einmal versuchen.';
/** Wort klein, ohne Trenner, Akzente und Ersatzschrift (Vollbreite, kyrillisch/griechisch …); zweite Fassung mit Ziffern als Buchstaben */
function nsfw_social_glatt(string $t): array {
    if (class_exists('Normalizer')) $t = Normalizer::normalize($t, Normalizer::FORM_KD) ?: $t;
    $t = strtr(strtr(mb_strtolower((string)preg_replace('/\p{M}+/u', '', $t)), NSFW_MINOR_LATIN), NSFW_MINOR_LOOKALIKE);
    $t = (string)preg_replace('/[\s_.\-]+/u', '', $t);
    return array_unique([$t, strtr($t, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't']), strtr($t, ['0' => 'o', '1' => 'l', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't'])]);
}
/**
 * Zusätzliche Minderjährigen-Prüfung für Beiträge aus sozialen Netzen (X, Bluesky), gilt für alle, auch die Besitzerin: nsfw_minor_term auf jeden
 * Text, Hashtag und Handle, dazu „cub“/„kid“/„littlegirl“ als Wortteil in Hashtags und Handles. Nicht prüfbar → true.
 */
function nsfw_social_minor(array $texts, array $names, array $tags): bool {
    foreach ($names as $h) $tags[] = strtr((string)preg_replace('/\.bsky\.social$/iD', '', (string)$h), '.-', '  ');
    foreach ($tags as $t) {
        if (!mb_check_encoding((string)$t, 'UTF-8') || nsfw_minor_term((string)$t, false, true)) return true;
        foreach (nsfw_social_glatt((string)$t) as $k) {
            if (preg_match(NSFW_SOCIAL_TEIL_RX, (string)preg_replace(NSFW_SOCIAL_TEIL_OK, ' ', $k)) !== 0) return true;
            $k = (string)preg_replace('/(?:eigh|nine|velve|^can)teen/', ' ', $k);   // kein „teen“
            foreach (NSFW_FORCED_BLACKLIST as $b) if (strlen($b = str_replace('_', '', $b)) >= 4 && !str_contains($b, '(') && str_contains($k, $b)) return true;   // auch mitten im Wort
        }
    }
    foreach ($texts as $t) {
        $x = preg_replace(NSFW_SOCIAL_HINWEIS_RX, ' ', (string)$t);
        if (!is_string($x) || nsfw_minor_term($x, false, true)) return true;
        $y = strtr(mb_strtolower($x), NSFW_MINOR_LOOKALIKE);   // fremde Buchstaben zwischen lateinischen, auch einzeln geschrieben („с u b“)
        if ($y !== $x && preg_match('/[a-z]/i', $x) && nsfw_minor_term($y, false, true)) return true;
    }
    return false;
}

/** Medienliste eines Beitrags der GhostSocial API → geprüfte Liste für den Browser [['t' => image|video|gif, 'src', 'poster', 'hls'?, 'sd'?, 'audio'?, 'w', 'h', 'alt']] */
function nsfw_social_media(string $p, array $list, int $max = 20): array {
    $out = [];
    foreach ($list as $m) {
        if (!is_array($m) || count($out) >= $max) continue;
        $t = (string)($m['type'] ?? '');
        $u = html_entity_decode((string)($m['url'] ?? ''), ENT_QUOTES | ENT_HTML5);
        $pv = html_entity_decode((string)($m['preview'] ?? ''), ENT_QUOTES | ENT_HTML5);
        $pv = nsfw_social_img_ok($p, $pv) ? $pv : '';
        $row = ['w' => max(0, (int)($m['width'] ?? 0)), 'h' => max(0, (int)($m['height'] ?? 0)), 'alt' => mb_substr(trim((string)($m['alt'] ?? '')), 0, 300)];
        if ($t === 'image') {
            if (!nsfw_social_img_ok($p, $u)) continue;
            $out[] = ['t' => 'image', 'src' => $u, 'poster' => $pv !== '' ? $pv : $u] + $row;
        } elseif ($t === 'video' || $t === 'gif') {
            if (!nsfw_social_video_ok($p, $u)) {
                if ($t === 'gif' && nsfw_social_img_ok($p, $u)) $out[] = ['t' => 'image', 'src' => $u, 'poster' => $pv !== '' ? $pv : $u] + $row;   // echtes GIF ohne mp4: als Bild
                continue;
            }
            $v = ['t' => $t, 'src' => $u, 'poster' => $pv] + $row;
            $h = html_entity_decode((string)($m['hls'] ?? ''), ENT_QUOTES | ENT_HTML5);
            if ($t === 'video' && nsfw_social_hls_ok($h)) $v['hls'] = $h;
            $sd = html_entity_decode((string)($m['sd'] ?? ''), ENT_QUOTES | ENT_HTML5);
            if ($sd !== '' && nsfw_social_video_ok($p, $sd)) $v['sd'] = $sd;
            if (isset($m['audio']) && is_bool($m['audio'])) $v['audio'] = $m['audio'];
            if (isset($m['duration']) && is_numeric($m['duration'])) $v['dur'] = max(0, min(86400, (int)round((float)$m['duration'])));
            $out[] = $v;
        }
    }
    return $out;
}

/** Medienliste aus dem Browser (Favoriten) erneut prüfen – nur erlaubte Rechner, sonst verworfen */
function nsfw_social_media_input(string $p, $list): array {
    $in = [];
    foreach (is_array($list) ? array_slice($list, 0, 20) : [] as $m) {
        if (!is_array($m)) continue;
        $in[] = ['type' => (string)($m['t'] ?? ''), 'url' => (string)($m['src'] ?? ''), 'preview' => (string)($m['poster'] ?? ''), 'hls' => (string)($m['hls'] ?? ''), 'sd' => (string)($m['sd'] ?? ''),
                 'audio' => isset($m['audio']) ? (bool)$m['audio'] : null, 'duration' => $m['dur'] ?? null, 'width' => $m['w'] ?? 0, 'height' => $m['h'] ?? 0, 'alt' => $m['alt'] ?? ''];
    }
    return nsfw_social_media($p, $in);
}

/** Fehler der GhostSocial API → ruhige deutsche Meldung (Quelle im Text) */
function nsfw_social_err(string $label, int $code, array $j, string $setup): string {
    $c = (string)($j['error']['code'] ?? '');
    if ($code === 0) return 'Die GhostSocial API antwortet gerade nicht' . (nsfw_social_owner() ? ' (Dienst läuft? „ghostnode socialapi status“).' : ' – bitte später erneut.');
    if ($c === 'adult_paused') return '18+ ist in der GhostSocial API gerade abgeschaltet (Not-Aus).';
    if ($c === 'grauzone_only') return nsfw_social_owner() ? 'Der Besitzerin-Schlüssel der GhostSocial API darf die Grauzone nicht nutzen – „ghostnode socialapi install“ erneut ausführen.' : $label . ' ist gerade nur für die Besitzerin freigegeben.';
    if ($c === 'adult_required') return 'Das ist ein 18+-Inhalt – bitte „Inhalt“ umstellen.';
    if ($c === 'adult_scope') return nsfw_social_owner() ? 'Der Schlüssel der GhostSocial API darf keine 18+-Inhalte abrufen – „ghostnode socialapi install“ erneut ausführen.' : $label . ' ist gerade nicht verfügbar.';
    if ($c === 'provider_not_configured') return nsfw_social_owner() ? $setup : $label . ' ist gerade abgeschaltet.';
    if ($c === 'not_found' || $code === 404) return 'Bei ' . $label . ' nicht gefunden.';
    if ($code === 410) return 'Bei ' . $label . ' nicht (mehr) öffentlich.';
    if ($c === 'budget_exhausted') return 'Das Tagesbudget für ' . $label . ' ist für heute aufgebraucht – morgen geht es weiter.';
    if ($code === 429 || in_array($c, ['rate_limited', 'upstream_budget', 'provider_paused'], true)) return $label . ' bremst gerade – bitte kurz warten.';
    if ($code === 401) return nsfw_social_owner() ? 'Die GhostSocial API kennt den Schlüssel der Webseite nicht – „ghostnode socialapi install“ erneut ausführen.' : $label . ' ist gerade nicht verfügbar.';
    $why = (string)($j['error']['reason'] ?? '');
    if ($c === 'provider_refused' && $why === 'r_adult_or_login') return $label . ' zeigt die R-18-Rangliste nicht: Login abgelaufen, oder in den Pixiv-Einstellungen ist „R-18-Werke anzeigen“ aus.' . (nsfw_social_owner() ? ' Login erneuern: „ghostnode socialapi pixiv zugang“.' : '');
    if ($c === 'provider_refused' && $why === 'login') return $label . ' lehnt den Login ab.' . (nsfw_social_owner() ? ' Erneuern: „ghostnode socialapi pixiv zugang“.' : '');
    if ($why === 'bad_shape') return $label . ' antwortet anders als erwartet – bitte später noch einmal.';
    if ($c === 'forbidden') return 'Unbekannte Bilder-Quelle.';
    return $label . ' meldet Fehler ' . $code . ($c !== '' ? ' (' . preg_replace('/[^a-z_]/', '', $c) . ')' : '') . '.';
}
