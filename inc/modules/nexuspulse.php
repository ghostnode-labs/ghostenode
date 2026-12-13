<?php
/**
 * Nexus Pulse – gemeinsame Funktionen (App-Schnittstelle nexuspulse.php und Nexus Web):
 * Reddit über die offizielle API (Umgebungsvariablen REDDIT_CLIENT_ID / REDDIT_CLIENT_SECRET, optional REDDIT_USER_AGENT)
 * und VRChat-News von Steam. Antworten werden 10 Minuten zwischengespeichert.
 * 9.6 (Besitzerin): ohne Reddit-Schlüssel über Open RSS (openrss.org, gemeinnütziger Dienst: kostenlos für nicht kommerzielle Nutzung,
 * Abfragen sparsam – hier höchstens alle 10 Minuten je Subreddit). Neue Feeds brauchen dort einen kostenlosen Token
 * (per E-Mail von openrss.org) → Umgebungsvariable OPENRSS_TOKEN. Nur Beiträge, keine Kommentare (die gibt es nur über die API).
 */
const NP_TTL = 600;
const NP_SUBS_MAX = 12;
/** 9.6: Standardliste (wie bisher fest eingebaut) – Besitzerin kann sie in der Zentrale ändern (Einstellung np_subs) */
const NP_SUBS_DEFAULT = [['key' => 'vrchat', 'name' => 'VRChat', 'adult' => false, 'enabled' => true], ['key' => 'vrchaterp', 'name' => 'VRchatERP', 'adult' => true, 'enabled' => true]];

/** Liste prüfen und normalisieren ({key, name, adult, enabled}); wirft InvalidArgumentException bei ungültigen Namen/Doppelten */
function np_subs_validate(array $in): array {
    $out = []; $seen = [];
    foreach ($in as $r) {
        if (!is_array($r)) throw new InvalidArgumentException('Ungültiger Eintrag.');
        $name = trim((string)($r['name'] ?? ''));
        if ($name === '') continue;
        if (!preg_match('/^[A-Za-z0-9_]{2,21}$/', $name)) throw new InvalidArgumentException('Ungültiger Subreddit-Name „' . mb_substr($name, 0, 30) . '“ (2–21 Zeichen: Buchstaben, Ziffern, _).');
        $key = strtolower($name);
        if (isset($seen[$key])) throw new InvalidArgumentException('Subreddit „' . $name . '“ steht doppelt in der Liste.');
        $seen[$key] = true;
        $out[] = ['key' => $key, 'name' => $name, 'adult' => !empty($r['adult']) && $r['adult'] !== '0', 'enabled' => !isset($r['enabled']) || (!empty($r['enabled']) && $r['enabled'] !== '0')];
    }
    if (count($out) > NP_SUBS_MAX) throw new InvalidArgumentException('Höchstens ' . NP_SUBS_MAX . ' Subreddits.');
    return $out;
}
/** Alle konfigurierten Subreddits (auch abgeschaltete); ohne/mit kaputter Einstellung die Standardliste */
function np_subs_all(): array {
    $j = json_decode(setting('np_subs', ''), true);
    if (!is_array($j)) return NP_SUBS_DEFAULT;
    try { return np_subs_validate($j); } catch (InvalidArgumentException $e) { return NP_SUBS_DEFAULT; }
}
function np_subs_save(array $in): array {
    $l = np_subs_validate($in);
    set_setting('np_subs', json_encode($l, JSON_UNESCAPED_UNICODE));
    return $l;
}
/** Eingeschaltete Subreddits; 18+-Einträge nur mit $adultOk (Nexus-Konto, Verified 18+, NSFW an – vom Aufrufer geprüft) */
function np_subs(bool $adultOk = false): array {
    return array_values(array_filter(np_subs_all(), fn($s) => $s['enabled'] && ($adultOk || !$s['adult'])));
}
/** Ein eingeschalteter Subreddit nach Schlüssel (ohne 18+-Prüfung!) oder null */
function np_sub(string $key): ?array {
    $key = strtolower($key);
    foreach (np_subs_all() as $s) if ($s['key'] === $key && $s['enabled']) return $s;
    return null;
}

function np_cfg(): array {
    return ['id' => (string)getenv('REDDIT_CLIENT_ID'), 'secret' => (string)getenv('REDDIT_CLIENT_SECRET'),
            'ua' => (string)(getenv('REDDIT_USER_AGENT') ?: 'web:dev.ghostnode-labs.nexus-pulse:1.0 (by GhostNode)')];
}
function np_http(string $url, array $opt = []): array {
    $c = np_cfg();
    $ch = curl_init($url);
    $h = ['User-Agent: ' . $c['ua'], 'Accept: application/json'];
    if (!empty($opt['bearer'])) $h[] = 'Authorization: Bearer ' . $opt['bearer'];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $h, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
    if (isset($opt['post'])) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($opt['post'])); curl_setopt($ch, CURLOPT_USERPWD, $c['id'] . ':' . $c['secret']); }
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, json_decode((string)$raw, true)];
}
/** App-Token (client_credentials), zwischengespeichert bis kurz vor Ablauf */
function np_token(): string {
    $c = np_cfg();
    if ($c['id'] === '' || $c['secret'] === '') throw new RuntimeException('reddit_not_configured');
    $t = json_decode(setting('np_reddit_tok', '{}'), true) ?: [];
    if (!empty($t['tok']) && (int)($t['exp'] ?? 0) > time() + 60) return (string)$t['tok'];
    [$code, $j] = np_http('https://www.reddit.com/api/v1/access_token', ['post' => ['grant_type' => 'client_credentials']]);
    if ($code !== 200 || empty($j['access_token'])) throw new RuntimeException('Reddit-Anmeldung fehlgeschlagen (' . $code . ').');
    set_setting('np_reddit_tok', json_encode(['tok' => $j['access_token'], 'exp' => time() + (int)($j['expires_in'] ?? 3600)]));
    return (string)$j['access_token'];
}
function np_cached(string $key, callable $fn): array {
    $dir = DATA_DIR . '/cache'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $f = $dir . '/pulse_' . preg_replace('/[^a-z0-9_]/', '', strtolower($key)) . '.json';
    if (is_file($f) && time() - filemtime($f) < NP_TTL) { $j = json_decode((string)file_get_contents($f), true); if (is_array($j)) return $j; }
    $v = $fn();
    @file_put_contents($f, json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    return $v;
}
function np_reddit_api(): bool { $c = np_cfg(); return $c['id'] !== '' && $c['secret'] !== ''; }
const NP_OPENRSS = 'https://openrss.org/feed/www.reddit.com/r/';
/** Reddit über Open RSS (RSS 2.0 oder Atom) → dieselben Einträge wie np_post */
function np_openrss(string $sub, string $src, ?string $xml = null): array {
    if ($xml === null) {
        $tok = (string)getenv('OPENRSS_TOKEN');
        $url = NP_OPENRSS . rawurlencode($sub) . ($tok !== '' ? '?token=' . rawurlencode($tok) : '');
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_MAXFILESIZE => 4 * 1048576,
            CURLOPT_HTTPHEADER => ['User-Agent: GhostNodePulse/1.0 (+https://ghostnode-labs.dev)', 'Accept: application/rss+xml, application/atom+xml, application/xml;q=0.9']]);
        $xml = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code !== 200 || stripos(ltrim($xml), '<!doctype html') === 0) throw new RuntimeException($code === 503 || stripos($xml, 'token') !== false
            ? 'Open RSS braucht für diesen Feed einen Token (kostenlos auf openrss.org anfordern, dann OPENRSS_TOKEN auf dem Server eintragen).'
            : 'Open RSS antwortet mit HTTP ' . $code . '.');
    }
    $prev = libxml_use_internal_errors(true);
    $x = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA);
    libxml_use_internal_errors($prev);
    if ($x === false || stripos($xml, '<!ENTITY') !== false) throw new RuntimeException('Open RSS: Feed unlesbar.');
    $items = isset($x->channel->item) ? $x->channel->item : ($x->entry ?? []);
    $o = [];
    foreach ($items as $it) {
        $link = (string)($it->link['href'] ?? '') ?: trim((string)$it->link);
        if (!preg_match('#^https://(www\.|old\.)?reddit\.com/r/[A-Za-z0-9_]+/comments/([a-z0-9]{1,12})/#i', $link, $m)) continue;
        $html = (string)($it->description ?? '') ?: (string)($it->content ?? '');
        $dc = $it->children('http://purl.org/dc/elements/1.1/');
        $author = trim((string)($dc->creator ?? '') ?: (string)($it->author->name ?? '') ?: (string)($it->author ?? ''));
        $img = '';
        $media = $it->children('http://search.yahoo.com/mrss/');
        if (isset($media->content)) $img = np_https((string)$media->content->attributes()->url);
        if ($img === '' && isset($media->thumbnail)) $img = np_https((string)$media->thumbnail->attributes()->url);
        if ($img === '' && isset($it->enclosure) && str_starts_with((string)$it->enclosure['type'], 'image/')) $img = np_https((string)$it->enclosure['url']);
        if ($img === '' && preg_match('#<img[^>]+src="(https://[^"]+)"#i', $html, $im)) $img = np_https($im[1]);
        $ts = strtotime((string)($it->pubDate ?? '') ?: (string)($it->published ?? '') ?: (string)($it->updated ?? '')) ?: 0;
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace(['#<(script|style)\b[^>]*>.*?</\1>#is', '#<(br|p|div)[^>]*>#i'], ['', ' '], $html)), ENT_QUOTES)));
        $o[] = ['id' => 'reddit:t3_' . strtolower($m[2]), 'src' => $src, 'kind' => $src, 'title' => mb_substr(trim((string)$it->title), 0, 300),
            'url' => 'https://www.reddit.com/r/' . $sub . '/comments/' . strtolower($m[2]) . '/', 'author' => mb_substr(preg_replace('#^/?u/#', '', $author), 0, 60), 'ts' => $ts,
            'text' => mb_substr($text, 0, 400), 'img' => $img, 'comments' => 0, 'nsfw' => $src === 'erp'];
        if (count($o) >= 30) break;
    }
    return $o;
}
function np_https(?string $u): string { $u = html_entity_decode((string)$u, ENT_QUOTES); return preg_match('#^https://[^\s"<>]{4,600}$#', $u) ? $u : ''; }
function np_post(array $d, string $src): array {
    $img = '';
    if (!empty($d['preview']['images'][0]['resolutions'])) { $r = $d['preview']['images'][0]['resolutions']; $img = np_https(($r[min(2, count($r) - 1)] ?? [])['url'] ?? ''); }
    if ($img === '' && preg_match('#^https://#', (string)($d['thumbnail'] ?? ''))) $img = np_https($d['thumbnail']);
    return ['id' => 'reddit:t3_' . preg_replace('/[^a-z0-9]/', '', (string)$d['id']), 'src' => $src, 'kind' => $src, 'title' => mb_substr((string)($d['title'] ?? ''), 0, 300),
        'url' => 'https://www.reddit.com' . (string)($d['permalink'] ?? ''), 'author' => mb_substr((string)($d['author'] ?? ''), 0, 60), 'ts' => (int)($d['created_utc'] ?? 0),
        'text' => mb_substr(trim((string)($d['selftext'] ?? '')), 0, 400), 'img' => $img, 'comments' => 1, 'nsfw' => !empty($d['over_18'])];
}

/** Reddit-Beiträge eines Subreddits aus der Liste ($subKey = Schlüssel; die 18+-Prüfung macht der Aufrufer) */
function np_feed(string $subKey, string $sort, bool $owner = false): array {
    $e = np_sub($subKey);
    if (!$e) throw new RuntimeException('Unbekannter Subreddit.');
    $sub = $e['name']; $src = $e['adult'] ? 'erp' : 'reddit'; $ck = $sub . ($e['adult'] ? '_a' : '');   // 18+-Kennzeichen im Cache-Schlüssel: Umschalten mischt nichts
    $sort = in_array($sort, ['hot', 'top'], true) ? $sort : 'new';
    $add = fn(array $o) => array_map(fn($x) => $x + ['sub' => $sub], $o);
    // $owner = die Besitzerin (vom Server geprüft, nie vom Client): Grauzonen-Wege der GhostSocial API, eigener Zwischenspeicher; bei Fehler weiter wie für alle
    $soc = $owner ? np_social_feed($e, $sort, true) : null;
    if ($soc === null) $soc = np_social_feed($e, $sort);   // GhostSocial API (falls eingerichtet und der Weg für alle erlaubt ist) – sonst weiter wie bisher
    if ($soc !== null) return $add($soc);
    if ($owner) {
        try { return np_feed_plain($e, $sort, $ck, $sub, $src, $add); }
        catch (RuntimeException $ex) { throw new RuntimeException('Reddit gerade nicht erreichbar – für alle braucht es einen offiziellen Reddit-Zugang; die Besitzerin nutzt die eigenen Quellen (GhostSocial API, Besitzerin-Schlüssel prüfen).'); }
    }
    return np_feed_plain($e, $sort, $ck, $sub, $src, $add);
}
/** Der bisherige Weg für alle: offizielle Reddit-API, ohne Schlüssel Open RSS */
function np_feed_plain(array $e, string $sort, string $ck, string $sub, string $src, callable $add): array {
    if (!np_reddit_api()) return $add(np_cached($ck . '_openrss', fn() => np_openrss($sub, $src)));   // 9.6: ohne Schlüssel – nur „neu“
    return $add(np_cached($ck . '_' . $sort, function () use ($sub, $sort, $src) {
        [$code, $j] = np_http('https://oauth.reddit.com/r/' . $sub . '/' . $sort . '?limit=30&raw_json=1' . ($sort === 'top' ? '&t=week' : ''), ['bearer' => np_token()]);
        if ($code !== 200 || !isset($j['data']['children'])) throw new RuntimeException('Reddit antwortet mit HTTP ' . $code . '.');
        $o = [];
        foreach ($j['data']['children'] as $c) if (($c['kind'] ?? '') === 't3') $o[] = np_post($c['data'], $src);
        return $o;
    }));
}
/**
 * Reddit über die GhostSocial API (docs/social-api.md) – wahlweise: nur wenn der Dienst eingerichtet ist und die Einstellung
 * np_socialapi nicht '0' ist. Ergebnis im selben Format wie np_post(); null = nicht nutzbar → der Aufrufer nimmt den bisherigen Weg.
 * Normal mit dem Schlüssel der Webseite: das Ergebnis landet im gemeinsamen 10-Minuten-Speicher, Grauzonen-Wege des Dienstes dürfen dort nie hineingeraten.
 * Nur mit $owner = true (Besitzerin, vom Server geprüft: np_owner_*) der Besitzerin-Schlüssel – dann eigener Speicher (Suffix _owner), nie der gemeinsame. 18+ (adult=1) nur für als 18+ markierte Subreddits – ob die Person
 * das sehen darf, hat wie bisher der Aufrufer geprüft.
 */
function np_social_feed(array $e, string $sort, bool $owner = false): ?array {
    if (!function_exists('sa_ready')) require_once __DIR__ . '/socialapi.php';
    if (!sa_ready() || setting('np_socialapi', '1') === '0') return null;
    $sub = $e['name']; $src = $e['adult'] ? 'erp' : 'reddit';
    $down = DATA_DIR . '/cache/pulse_social_down_' . preg_replace('/[^a-z0-9_]/', '', strtolower($sub)) . ($e['adult'] ? '_a' : '') . ($owner ? '_owner' : '');
    if (is_file($down) && time() - filemtime($down) < 60) return null;   // gerade nicht nutzbar: eine Minute nicht erneut fragen
    try {
        return np_cached($sub . ($e['adult'] ? '_a' : '') . '_social_' . $sort . ($owner ? '_owner' : ''), function () use ($sub, $sort, $src, $e, $owner) {
            [$code, $j] = sa_call('/v1/reddit/feed/' . rawurlencode($sub), ['sort' => $sort, 'limit' => 30] + ($e['adult'] ? ['adult' => 1] : []), $owner ? ['owner' => true, 'owner_verified' => true] : []);
            if ($code !== 200 || empty($j['ok']) || !isset($j['items']) || !is_array($j['items'])) throw new RuntimeException('social_unavailable');
            $o = [];
            foreach ($j['items'] as $p) {
                if (!is_array($p) || !preg_match('/^[a-z0-9]{1,12}$/', (string)($p['id'] ?? ''))) continue;
                $url = np_https((string)($p['url'] ?? ''));
                if (!preg_match('#^https://www\.reddit\.com/r/[A-Za-z0-9_]+/comments/#', $url)) continue;
                if (!$e['adult'] && !empty($p['nsfw'])) continue;   // doppelt gesichert: der Dienst filtert ohne adult=1 schon selbst
                $img = '';
                foreach ((array)($p['media'] ?? []) as $m) {
                    if (!is_array($m)) continue;
                    $img = in_array($m['type'] ?? '', ['image', 'gif'], true) ? np_https((string)($m['url'] ?? '')) : np_https((string)($m['preview'] ?? ''));
                    if ($img !== '') break;
                }
                $o[] = ['id' => 'reddit:t3_' . $p['id'], 'src' => $src, 'kind' => $src, 'title' => mb_substr((string)($p['title'] ?? ''), 0, 300), 'url' => $url,
                    'author' => mb_substr((string)($p['author']['handle'] ?? ''), 0, 60), 'ts' => (int)(strtotime((string)($p['created_at'] ?? '')) ?: 0),
                    'text' => mb_substr(trim((string)($p['description'] ?? '')), 0, 400), 'img' => $img, 'comments' => np_reddit_api() ? 1 : 0, 'nsfw' => !empty($p['nsfw'])];
                if (count($o) >= 30) break;
            }
            return $o;
        });
    } catch (RuntimeException $ex) { @touch($down); return null; }
}
function np_comments(string $subKey, string $id): array {
    $e = np_sub($subKey);
    if (!$e) throw new RuntimeException('Unbekannter Subreddit.');
    $sub = $e['name'];
    $id = preg_replace('/[^a-z0-9]/', '', strtolower($id));
    if ($id === '' || strlen($id) > 12) throw new RuntimeException('Ungültiger Beitrag.');
    if (!np_reddit_api()) throw new RuntimeException('Kommentare gibt es nur mit Reddit-Schlüssel – öffne den Beitrag auf Reddit.');
    return np_cached($sub . '_c_' . $id, function () use ($sub, $id) {
        [$code, $j] = np_http('https://oauth.reddit.com/r/' . $sub . '/comments/' . $id . '?limit=40&depth=1&raw_json=1', ['bearer' => np_token()]);
        if ($code !== 200 || !isset($j[1]['data']['children'])) throw new RuntimeException('Reddit antwortet mit HTTP ' . $code . '.');
        $o = [];
        foreach ($j[1]['data']['children'] as $c) {
            if (($c['kind'] ?? '') !== 't1') continue;
            $d = $c['data'];
            $o[] = ['author' => mb_substr((string)($d['author'] ?? ''), 0, 60), 'ts' => (int)($d['created_utc'] ?? 0), 'text' => mb_substr((string)($d['body'] ?? ''), 0, 1500), 'url' => 'https://www.reddit.com' . (string)($d['permalink'] ?? '')];
            if (count($o) >= 40) break;
        }
        return $o;
    });
}
/** Offizielle VRChat-News (Steam, App 438100) mit Kategorie */
function np_kind(string $t): string {
    if (preg_match('/security|sicherheit|scam|phishing|exploit|malware|vulnerab|account (theft|safety)/i', $t)) return 'security';
    if (preg_match('/dev(eloper)? update|dev blog/i', $t)) return 'dev';
    if (preg_match('/creator|economy|marketplace|vrchat\+|credits|store/i', $t)) return 'creator';
    if (preg_match('/patch|release|hotfix|build \d|^\d{4}\.\d|open beta|update \d/i', $t)) return 'patch';
    return 'news';
}
function np_steam(): array {
    return np_cached('steam_vrchat', function () {
        $ch = curl_init('https://api.steampowered.com/ISteamNews/GetNewsForApp/v2/?appid=438100&count=30&maxlength=1200&format=json');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['User-Agent: ' . np_cfg()['ua']]]);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $j = json_decode((string)$raw, true);
        if ($code !== 200 || !isset($j['appnews']['newsitems'])) throw new RuntimeException('Steam antwortet mit HTTP ' . $code . '.');
        $o = [];
        foreach ($j['appnews']['newsitems'] as $n) {
            $raw = (string)($n['contents'] ?? '');
            preg_match('/\[img\](.*?)\[\/img\]/i', $raw, $m);
            $img = str_replace('{STEAM_CLAN_IMAGE}', 'https://clan.akamai.steamstatic.com/images', (string)($m[1] ?? ''));
            $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace(['/\[img\].*?\[\/img\]/is', '/\[\/?[a-z0-9*]+(=[^\]]*)?\]/i'], ' ', $raw)), ENT_QUOTES)));
            $url = np_https((string)($n['url'] ?? ''));
            if ($url === '') continue;
            $o[] = ['id' => 'steam:' . preg_replace('/[^0-9]/', '', (string)($n['gid'] ?? '')), 'src' => 'vrchat', 'kind' => np_kind((string)($n['title'] ?? '')), 'title' => mb_substr(trim(strip_tags((string)($n['title'] ?? ''))), 0, 200),
                'url' => $url, 'author' => mb_substr((string)($n['author'] ?? 'VRChat') ?: 'VRChat', 0, 60), 'ts' => (int)($n['date'] ?? 0), 'text' => mb_substr($text, 0, 400), 'img' => np_https($img), 'comments' => 0];
        }
        return $o;
    });
}

/** 9.6: RSS 2.0 aus Beiträgen (für Discord u. a.). Nur https-Bilder, nur Beiträge ohne 18+-Kennzeichen; alles XML-escaped. */
function np_rss_xml(array $e, array $items, string $selfUrl): string {
    $x = fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $strip = fn($v) => preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$v);   // in XML 1.0 verbotene Steuerzeichen
    $o = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:media="http://search.yahoo.com/mrss/" xmlns:atom="http://www.w3.org/2005/Atom"><channel>'
        . '<title>' . $x('r/' . $e['name'] . ' · Nexus Pulse') . '</title><link>' . $x('https://www.reddit.com/r/' . $e['name'] . '/') . '</link>'
        . '<description>' . $x('Neue Beiträge aus r/' . $e['name'] . ' (GhostNode Nexus Pulse, alle 10 Minuten aktualisiert)') . '</description><language>en</language><ttl>10</ttl>'
        . '<atom:link href="' . $x($selfUrl) . '" rel="self" type="application/rss+xml"/>';
    $n = 0;
    foreach ($items as $it) {
        if (!empty($it['nsfw'])) continue;
        $url = (string)($it['url'] ?? '');
        if (!preg_match('#^https://(www\.)?reddit\.com/r/[A-Za-z0-9_]+/comments/#', $url)) continue;
        $o .= '<item><title>' . $x($strip($it['title'] ?? '')) . '</title><link>' . $x($url) . '</link><guid isPermaLink="false">' . $x($strip($it['id'] ?? $url)) . '</guid>';
        if (!empty($it['ts'])) $o .= '<pubDate>' . gmdate('D, d M Y H:i:s', (int)$it['ts']) . ' GMT</pubDate>';
        if (($it['author'] ?? '') !== '') $o .= '<author>' . $x('noreply@reddit.invalid (u/' . $strip($it['author']) . ')') . '</author>';
        $o .= '<description>' . $x($strip($it['text'] ?? '')) . '</description>';
        $img = np_https((string)($it['img'] ?? ''));
        if ($img !== '') $o .= '<enclosure url="' . $x($img) . '" length="0" type="image/jpeg"/><media:thumbnail url="' . $x($img) . '"/>';
        $o .= '</item>';
        if (++$n >= 30) break;
    }
    return $o . '</channel></rss>' . "\n";
}

/** Ist diese Webseiten-Sitzung (Benutzer-ID) die Besitzerin? Test-Haken: $GLOBALS['__np_owner'] */
function np_owner_uid(int $uid): bool {
    if (isset($GLOBALS['__np_owner'])) return (bool)$GLOBALS['__np_owner'];
    return $uid > 0 && function_exists('page_is_site_owner') && page_is_site_owner(['id' => $uid]);
}
/**
 * Ist dieses (bereits per Token geprüfte) Nexus-Konto das der Besitzerin? Verknüpfung: das mit der Webseite verbundene VRChat-Konto
 * (vrc_db accounts.vrc_id → user_id) gehört dem Webseiten-Benutzer, der die Besitzerin ist. Nie aus Client-Angaben ableiten.
 */
function np_owner_account(array $acc): bool {
    if (isset($GLOBALS['__np_owner'])) return (bool)$GLOBALS['__np_owner'];
    $vid = strtolower((string)($acc['vrc_id'] ?? ''));
    if ($vid === '' || !function_exists('vrc_db') || !function_exists('page_is_site_owner')) return false;
    try {
        $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE lower(vrc_id) = ?');
        $st->execute([$vid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) if (page_is_site_owner(['id' => (int)$u])) return true;
    } catch (Throwable $e) { }
    return false;
}
