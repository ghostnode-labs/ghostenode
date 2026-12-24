<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSearch – zwei getrennte Teile:
 *  1. Die öffentliche Seite ghostsearch.php (gs_engines): Suchfeld mit Auswahl der Suchmaschine. Der Begriff geht kurz an unseren Server
 *     (nur zur Prüfung auf die feste Suchsperre), dann leitet er zur gewählten Suchmaschine weiter; nichts wird gespeichert oder protokolliert,
 *     kein Vorschlagsdienst.
 *  2. Die eigene Suche (SearXNG auf search.<domain>, server/module/85-search.sh): Grauzone, darum NUR die Besitzerin oder eine
 *     ausdrückliche Einzelfreigabe „search.use“ am Konto (inc/core/userperms.php) – nie aus einer Rolle, nie von selbst für RootAdmins.
 *     Für alle anderen steht davon nichts im HTML (gs_link_url). Quellen ohne sicheren Filter bekommt nur die Besitzerin (X-GN-Voll).
 *
 * Tor (tools/suche-tor.php, nginx auth_request vor JEDER Anfrage an search.<domain>; Muster inc/modules/darkroom.php, eigene Umsetzung):
 *   start   ohne gültige Tor-Sitzung → Bindungs-Cookie + 302 auf search-gate.php der Webseite (Rücksprung nur „/“ oder „/preferences“,
 *           NIE mit Abfrage-Teil – sonst stünde ein Suchbegriff im Protokoll der Webseite)
 *   einlass Ticket (HMAC, ≤ GS_TICKET_TTL, einmalig, an den Browser gebunden) → Sitzung __Host-gn-search
 *   pruefen jede Anfrage; suche zusätzlich Zähler für Tages- und Minutengrenze (Besitzerin ohne Grenze)
 * Entzug, Bann, Ablauf und Abmelden wirken spätestens nach GS_RECHECK Sekunden. Fail closed: jeder Fehler → kein Zugang.
 * Es wird nie ein Suchbegriff gelesen, gespeichert oder protokolliert.
 */
require_once __DIR__ . '/darkroom.php';   // dr_b64u, dr_b64u_dec, dr_bind_ok, dr_ws_alive, dr_user_sv, dr_banned, dr_page (wie die anderen Tore)
require_once __DIR__ . '/../core/userperms.php';

const GS_PERM = 'search.use';
const GS_TICKET_TTL = 60;
const GS_IDLE = 3600;      // Tor-Sitzung: 1 h ohne Anfrage → neu über die Webseite
const GS_MAX = 43200;      // spätestens nach 12 h
const GS_RECHECK = 45;     // volle Kontoprüfung (Recht, Bann, Ablauf, Abmeldung) spätestens nach 45 s – zugesagt: höchstens 1 Minute
const GS_SEEN_STEP = 30;
const GS_BIND_TTL = 600;
const GS_DAY_DEFAULT = 200;
const GS_MINUTE_DEFAULT = 10;
const GS_COOKIE = '__Host-gn-search';
const GS_BIND_COOKIE = '__Host-gn-search-bind';
const GS_SIG_CONTEXT = 'gn-search-tor-v1|';

// ---------------------------------------------------------------- Öffentliche Suchmaschinen-Auswahl

const GS_AREAS = ['web' => 'Web', 'images' => 'Bilder', 'videos' => 'Videos', 'maps' => 'Landkarten'];
const GS_DEFAULT_ENGINE = 'qwant';
/**
 * Suchmaschinen für alle (außerhalb der USA zuerst). Adressen (geprüft 2026-12-23): OpenSearch-Beschreibungen von qwant.com, ecosia.org,
 * mojeek.com, swisscows.com, duckduckgo.com und search.brave.com; docs.mojeek.com (safe=1); duckduckgo.com/duckduckgo-help-pages/
 * settings/params (kp=1); developers.google.com/maps/documentation/urls (Karten). safe=active (Google) und adlt=strict (Bing) sind die
 * üblichen Filter-Parameter. Keine Logos, nur Namen. areas: Bereich => [Adresse, Feldname, feste Parameter]
 */
function gs_engines(): array {
    return [
        'qwant' => ['name' => 'Qwant', 'where' => 'Frankreich', 'us' => false, 'filter' => '', 'areas' => [
            'web' => ['https://www.qwant.com/', 'q', []], 'images' => ['https://www.qwant.com/', 'q', ['t' => 'images']], 'videos' => ['https://www.qwant.com/', 'q', ['t' => 'videos']]]],
        'ecosia' => ['name' => 'Ecosia', 'where' => 'Deutschland', 'us' => false, 'filter' => '', 'areas' => [
            'web' => ['https://www.ecosia.org/search', 'q', []]]],
        'mojeek' => ['name' => 'Mojeek', 'where' => 'Großbritannien', 'us' => false, 'filter' => 'strenger Filter', 'areas' => [
            'web' => ['https://www.mojeek.com/search', 'q', ['safe' => '1']]]],
        'swisscows' => ['name' => 'Swisscows', 'where' => 'Schweiz', 'us' => false, 'filter' => 'familienfreundlich', 'areas' => [
            'web' => ['https://swisscows.com/web', 'query', []]]],
        'osm' => ['name' => 'OpenStreetMap', 'where' => 'Großbritannien', 'us' => false, 'filter' => '', 'areas' => [
            'maps' => ['https://www.openstreetmap.org/search', 'query', []]]],
        'google' => ['name' => 'Google', 'where' => 'USA', 'us' => true, 'filter' => 'strenger Filter', 'areas' => [
            'web' => ['https://www.google.com/search', 'q', ['safe' => 'active']],
            'images' => ['https://www.google.com/search', 'q', ['safe' => 'active', 'tbm' => 'isch']],
            'videos' => ['https://www.google.com/search', 'q', ['safe' => 'active', 'tbm' => 'vid']],
            'maps' => ['https://www.google.com/maps/search/', 'query', ['api' => '1']]]],
        'bing' => ['name' => 'Bing', 'where' => 'USA', 'us' => true, 'filter' => 'strenger Filter', 'areas' => [
            'web' => ['https://www.bing.com/search', 'q', ['adlt' => 'strict']],
            'images' => ['https://www.bing.com/images/search', 'q', ['adlt' => 'strict']],
            'videos' => ['https://www.bing.com/videos/search', 'q', ['adlt' => 'strict']],
            'maps' => ['https://www.bing.com/maps', 'q', []]]],
        'duckduckgo' => ['name' => 'DuckDuckGo', 'where' => 'USA', 'us' => true, 'filter' => 'strenger Filter', 'areas' => [
            'web' => ['https://duckduckgo.com/', 'q', ['kp' => '1']]]],
        'brave' => ['name' => 'Brave Search', 'where' => 'USA', 'us' => true, 'filter' => '', 'areas' => [
            'web' => ['https://search.brave.com/search', 'q', []], 'images' => ['https://search.brave.com/images', 'q', []], 'videos' => ['https://search.brave.com/videos', 'q', []]]],
    ];
}

/** Bereiche der eigenen Suche = Reiter ihrer Oberfläche */
const GS_OWN_AREAS = ['web' => 'category_general', 'images' => 'category_images', 'videos' => 'category_videos', 'maps' => 'category_map'];

/** Auswahl des Formulars: öffentliche Suchmaschinen, für Berechtigte ($own = Adresse aus gs_link_url) zuerst die eigene */
function gs_choices(string $own): array {
    $engines = gs_engines();
    if ($own !== '') $engines = ['own' => ['name' => 'GhostSearch – eigene Suche', 'where' => 'unser Server', 'us' => false, 'filter' => 'strenger Filter', 'areas' => GS_OWN_AREAS]] + $engines;
    return $engines;
}

/**
 * Was passiert mit dem abgeschickten Formular der öffentlichen Seite? → ['was' => 'nichts' | 'gesperrt' | 'weiter', 'code' => 303|307, 'url' => …, bei gesperrt 'stufe' => 'a'|'b'].
 * Zuerst die feste Suchsperre (inc/modules/searchblock.php, für alle). Der Begriff wird nirgends gespeichert; zur eigenen Suche geht er nur
 * im Inhalt der Anfrage (307), nie in der Adresse.
 */
function gs_public_target(array $post, string $own): array {
    require_once __DIR__ . '/searchblock.php';
    $q = is_string($post['q'] ?? null) ? trim($post['q']) : '';
    if ($q === '') return ['was' => 'nichts', 'code' => 200, 'url' => ''];
    $stufe = strlen($q) > 4000 ? 'b' : sb_level($q);
    if ($stufe !== '') return ['was' => 'gesperrt', 'code' => 200, 'url' => '', 'stufe' => $stufe];
    $engines = gs_choices($own);
    $default = $own !== '' ? 'own' : GS_DEFAULT_ENGINE;
    $k = is_string($post['engine'] ?? null) && isset($engines[$post['engine']]) ? $post['engine'] : $default;
    $area = is_string($post['area'] ?? null) && isset(GS_AREAS[$post['area']]) ? $post['area'] : 'web';
    if (!isset($engines[$k]['areas'][$area])) foreach ($engines as $other => $e) if (isset($e['areas'][$area])) { $k = $other; break; }
    if ($k === 'own') return ['was' => 'weiter', 'code' => 307, 'url' => $own . 'search?' . GS_OWN_AREAS[$area] . '=on'];
    [$url, $field, $params] = $engines[$k]['areas'][$area];
    return ['was' => 'weiter', 'code' => 303, 'url' => $url . '?' . http_build_query($params + [$field => $q], '', '&', PHP_QUERY_RFC3986)];
}

// ---------------------------------------------------------------- Zugang zur eigenen Suche

/** Test-Haken: GN_SEARCH_CONF (nur root bzw. Test setzt die Umgebung) */
function gs_conf_file(): string {
    $f = getenv('GN_SEARCH_CONF');
    return is_string($f) && $f !== '' ? $f : '/etc/ghostnode/search-tor.env';
}
/** GS_HOST, GS_SITE, GS_KEY aus search-tor.env; null = nicht eingerichtet oder unsicher → das Tor lässt niemanden durch */
function gs_conf(bool $fresh = false): ?array {
    static $cache = [];
    $f = gs_conf_file();
    if (!$fresh && array_key_exists($f, $cache)) return $cache[$f];
    clearstatcache(true, $f);
    if (!@is_file($f) || is_link($f) || !@is_readable($f)) return $cache[$f] = null;
    $mode = @fileperms($f);
    if ($mode === false || ($mode & 0007)) return $cache[$f] = null;
    $c = [];
    foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line) if (preg_match("/^(GS_[A-Z_]+)='([^'\\n]*)'$/", trim($line), $m)) $c[$m[1]] = $m[2];
    $host = strtolower($c['GS_HOST'] ?? '');
    $site = rtrim(strtolower($c['GS_SITE'] ?? ''), '/');
    $key = $c['GS_KEY'] ?? '';
    $ok = preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) && strlen($host) <= 200
        && preg_match('#^https://([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$#', $site) && $site !== 'https://' . $host
        && preg_match('/^[A-Za-z0-9]{48,256}$/', $key);
    return $cache[$f] = $ok ? ['host' => $host, 'site' => $site, 'key' => $key] : null;
}

/** die echte Besitzerin (Konto), nie in „Ansicht als Rolle“ – RootAdmins zählen hier NICHT (Entscheidung der Besitzerin) */
function gs_is_owner(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
    try { return (int)$u['id'] === auth_owner_id(); } catch (Throwable $e) { return false; }
}
/** Besitzerin oder gültige Einzelfreigabe – direkt aus der Tabelle (nie aus Rollen oder RootAdmin-Status) */
function gs_allowed(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
    return gs_is_owner($u) || in_array(GS_PERM, uperm_active((int)$u['id']), true);
}

/** Darf dieses Konto JETZT suchen? '' = ja, sonst Grund. Die Besitzerin sperrt nichts aus (außer fehlendem Login). */
function gs_deny_reason(?array $u): string {
    try {
        if (!$u || empty($u['id'])) return 'login';
        if (!empty($u['preview'])) return 'vorschau';
        if (isset($u['active']) && !(int)$u['active']) return 'gesperrt';
        if (user_expired($u)) return 'abgelaufen';
        if (!gs_allowed($u)) return 'recht';
        if (gs_is_owner($u)) return '';
        if (setting('ghostsearch_on', '1') !== '1') return 'aus';
        if (dr_banned((int)$u['id'])) return 'gebannt';
        if (setting('maintenance', '0') === '1') return 'wartung';
        require_once __DIR__ . '/ghostvpn.php';
        if (vpn_lockdown_on() && !roles_is_superuser($u)) return 'lockdown';
        return '';
    } catch (Throwable $e) {
        error_log('ghostsearch: Prüfung fehlgeschlagen – ' . get_class($e));
        return 'fehler';
    }
}

/** beim Ausstellen auf der Webseite: zusätzlich Passwortwechsel, Sicherheitsstufe dieser Anmeldung, gültige Sitzung */
function gs_issue_reason(?array $u): string {
    $r = gs_deny_reason($u);
    if ($r !== '') return $r;
    try {
        if (!empty($u['must_change_pw'])) return 'passwort';
        $full = user_load((int)$u['id']) ?: $u;
        if (function_exists('sec_session_ok') && !sec_session_ok($full)) return 'sicherheit';
        if (current_session_id() === '') return 'login';
        return '';
    } catch (Throwable $e) {
        error_log('ghostsearch: Prüfung fehlgeschlagen – ' . get_class($e));
        return 'fehler';
    }
}

/** Adresse der eigenen Suche für Seite und Menü: nur für Berechtigte und nur, wenn eingerichtet. Für alle anderen ''. */
function gs_link_url(?array $u): string {
    try {
        if (!gs_allowed($u)) return '';
        $c = gs_conf();
        if (!$c || gs_deny_reason($u) !== '') return '';
        return 'https://' . $c['host'] . '/';
    } catch (Throwable $e) {
        error_log('ghostsearch: Link-Prüfung fehlgeschlagen – ' . get_class($e));
        return '';
    }
}

// ---------------------------------------------------------------- Einstellungen und Zähler

function gs_limit(string $kind): int {
    $v = setting('ghostsearch_' . $kind, '');
    return preg_match('/^\d{1,6}$/', $v) ? (int)$v : ($kind === 'minute' ? GS_MINUTE_DEFAULT : GS_DAY_DEFAULT);
}
/** Einstellungen der Zentrale (nur Besitzerin – prüft der Aufrufer) */
function gs_settings_save(array $in, ?array $actor = null): string {
    $new = [];
    foreach (['day' => [0, 100000], 'minute' => [0, 1000]] as $k => [$min, $max]) {
        $v = trim((string)($in[$k] ?? ''));
        if (!preg_match('/^\d{1,6}$/', $v) || (int)$v < $min || (int)$v > $max) throw new InvalidArgumentException('Grenze: Zahl von ' . $min . ' bis ' . $max . '.');
        $new[$k] = (int)$v;
    }
    foreach ($new as $k => $v) set_setting('ghostsearch_' . $k, (string)$v);
    set_setting('ghostsearch_on', empty($in['on']) ? '0' : '1');
    gs_recheck_all();
    audit('GhostSearch: Einstellungen', 'je Tag ' . $new['day'] . ', je Minute ' . $new['minute'] . (empty($in['on']) ? ', für Freigeschaltete aus' : ', an'), 'security', $actor ?? current_user());
    return 'Gespeichert.';
}

function gs_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (setting('ghostsearch_schema', '0') !== '1' || !in_array('gs_usage', db_tables($db), true)) {
        $db->exec("CREATE TABLE IF NOT EXISTS gs_tickets (nonce TEXT PRIMARY KEY, user_id INTEGER NOT NULL, wsid TEXT NOT NULL DEFAULT '', ret TEXT NOT NULL DEFAULT '/',
            host TEXT NOT NULL DEFAULT '', expires INTEGER NOT NULL DEFAULT 0)");
        $db->exec("CREATE TABLE IF NOT EXISTS gs_sessions (id TEXT PRIMARY KEY, user_id INTEGER NOT NULL, wsid TEXT NOT NULL DEFAULT '', sv INTEGER NOT NULL DEFAULT 0,
            created INTEGER NOT NULL DEFAULT 0, seen INTEGER NOT NULL DEFAULT 0, checked INTEGER NOT NULL DEFAULT 0)");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_gs_sessions_user ON gs_sessions (user_id)');
        $db->exec("CREATE TABLE IF NOT EXISTS gs_usage (user_id INTEGER PRIMARY KEY, dk TEXT NOT NULL DEFAULT '', n INTEGER NOT NULL DEFAULT 0,
            mk INTEGER NOT NULL DEFAULT 0, mn INTEGER NOT NULL DEFAULT 0)");
        set_setting('ghostsearch_schema', '1');
    }
    $done = true;
}

/** eine Suche zählen → '' oder 'tag' | 'minute' (Grenze erreicht, nichts gezählt). Nur Zahlen, nie der Begriff. */
function gs_count(int $uid, ?int $now = null): string {
    $now = $now ?? time();
    gs_schema();
    $db = site_db();
    $day = (new DateTimeImmutable('@' . $now))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
    $min = intdiv($now, 60);
    $db->prepare('INSERT OR IGNORE INTO gs_usage (user_id, dk, n, mk, mn) VALUES (?, ?, 0, 0, 0)')->execute([$uid, $day]);
    // n vor dk und mn vor mk setzen: MariaDB wertet die Zuweisungen der Reihe nach aus; die Bedingung sieht immer die alten Werte
    $st = $db->prepare('UPDATE gs_usage SET n = CASE WHEN dk = ? THEN n + 1 ELSE 1 END, dk = ?, mn = CASE WHEN mk = ? THEN mn + 1 ELSE 1 END, mk = ?
        WHERE user_id = ? AND (CASE WHEN dk = ? THEN n ELSE 0 END) < ? AND (CASE WHEN mk = ? THEN mn ELSE 0 END) < ?');
    // Zahlen ausdrücklich als Zahlen binden: SQLite hielte sonst „n < '5'“ für immer wahr (Text steht über jeder Zahl)
    foreach ([$day, $day, $min, $min, $uid, $day, gs_limit('day'), $min, gs_limit('minute')] as $i => $v) $st->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $st->execute();
    if ($st->rowCount() === 1) return '';
    $r = $db->prepare('SELECT dk, n FROM gs_usage WHERE user_id = ?'); $r->execute([$uid]);
    $row = $r->fetch(PDO::FETCH_ASSOC); $r->closeCursor();
    return ($row && $row['dk'] === $day && (int)$row['n'] >= gs_limit('day')) || gs_limit('day') === 0 ? 'tag' : 'minute';
}

// ---------------------------------------------------------------- Ticket und Tor-Sitzung

function gs_sign(string $payload, string $key): string { return dr_b64u(hash_hmac('sha256', GS_SIG_CONTEXT . $payload, $key, true)); }
function gs_bind_hash(string $raw): string { return dr_b64u(hash('sha256', 'gn-search-bind|' . $raw, true)); }
function gs_bind_cookie_header(string $raw): string {
    return GS_BIND_COOKIE . '=' . ($raw === '' ? 'x; Max-Age=0' : $raw . '; Max-Age=' . GS_BIND_TTL) . '; Path=/; Secure; HttpOnly; SameSite=Lax';
}
function gs_cookie_header(string $raw): string {
    return GS_COOKIE . '=' . ($raw === '' ? 'x; Max-Age=0' : $raw . '; Max-Age=' . GS_MAX) . '; Path=/; Secure; HttpOnly; SameSite=Lax';
}
/** Rücksprung: nur die Startseite oder die Einstellungen – nie mit Abfrage-Teil (keine Suchbegriffe in Protokollen oder Datenbank) */
function gs_clean_return(string $r): string { return $r === '/preferences' ? '/preferences' : '/'; }

/** Ticket ausstellen (nur nach gs_issue_reason() === '') */
function gs_ticket_issue(array $u, string $wsid, string $ret, array $c, string $bind, ?int $now = null): string {
    $now = $now ?? time();
    if (!preg_match('/^[0-9a-f]{16,64}$/', $wsid)) throw new InvalidArgumentException('Keine gültige Sitzung der Webseite.');
    if (!dr_bind_ok($bind)) throw new InvalidArgumentException('Keine Browser-Bindung.');
    gs_schema();
    $db = site_db();
    if (random_int(1, 20) === 1) gs_cleanup($now);
    $nonce = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO gs_tickets (nonce, user_id, wsid, ret, host, expires) VALUES (?, ?, ?, ?, ?, ?)')
       ->execute([$nonce, (int)$u['id'], $wsid, gs_clean_return($ret), $c['host'], $now + GS_TICKET_TTL]);
    $p = dr_b64u(json_encode(['v' => 1, 'n' => $nonce, 'h' => $c['host'], 'e' => $now + GS_TICKET_TTL, 'b' => $bind], JSON_UNESCAPED_SLASHES));
    return $p . '.' . gs_sign($p, $c['key']);
}
/** Ticket prüfen und verbrauchen → Zeile oder null (genau ein DELETE gewinnt) */
function gs_ticket_redeem(string $tok, string $reqHost, array $c, string $bindRaw, ?int $now = null): ?array {
    $now = $now ?? time();
    if (!preg_match('/^([A-Za-z0-9_-]{20,400})\.([A-Za-z0-9_-]{43})$/', $tok, $m)) return null;
    if (!hash_equals(gs_sign($m[1], $c['key']), $m[2])) return null;
    $d = json_decode(dr_b64u_dec($m[1]), true);
    if (!is_array($d) || ($d['v'] ?? 0) !== 1 || !is_string($d['n'] ?? null) || !preg_match('/^[0-9a-f]{32}$/', $d['n'])) return null;
    if (!is_string($d['h'] ?? null) || !hash_equals($c['host'], $d['h']) || strtolower($reqHost) !== $c['host']) return null;
    $e = $d['e'] ?? null;
    if (!is_int($e) || $e < $now || $e > $now + GS_TICKET_TTL) return null;
    if (!is_string($d['b'] ?? null) || !dr_bind_ok($d['b']) || !dr_bind_ok($bindRaw) || !hash_equals($d['b'], gs_bind_hash($bindRaw))) return null;
    gs_schema();
    $db = site_db();
    $st = $db->prepare('SELECT user_id, wsid, ret, host, expires FROM gs_tickets WHERE nonce = ?'); $st->execute([$d['n']]);
    $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$row || (int)$row['expires'] < $now || !hash_equals($c['host'], (string)$row['host']) || (int)$row['user_id'] <= 0) return null;
    $del = $db->prepare('DELETE FROM gs_tickets WHERE nonce = ?'); $del->execute([$d['n']]);
    if ($del->rowCount() !== 1) return null;
    $row['ret'] = gs_clean_return((string)$row['ret']);
    return $row;
}

/** volle Prüfung des Kontos hinter einer Tor-Sitzung ('' = gültig) */
function gs_revalidate(int $uid, string $wsid, int $sv): string {
    try {
        $u = user_load($uid);
        if (!$u) return 'login';
        if ((int)$u['session_version'] !== $sv || !dr_ws_alive($wsid, $uid)) return 'abgemeldet';
        return gs_deny_reason($u);
    } catch (Throwable $e) {
        error_log('ghostsearch: Prüfung fehlgeschlagen – ' . get_class($e));
        return 'fehler';
    }
}
function gs_session_create(int $uid, string $wsid, int $sv, ?int $now = null): string {
    $now = $now ?? time();
    gs_schema();
    $raw = dr_b64u(random_bytes(32));
    site_db()->prepare('INSERT INTO gs_sessions (id, user_id, wsid, sv, created, seen, checked) VALUES (?, ?, ?, ?, ?, ?, ?)')
             ->execute([hash('sha256', $raw), $uid, $wsid, $sv, $now, $now, $now]);
    return $raw;
}
/** bei jeder Anfrage → [Grund ('' = durch), Konto-Nummer] */
function gs_session_check(string $raw, ?int $now = null): array {
    $now = $now ?? time();
    try {
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $raw)) return ['keine', 0];
        gs_schema();
        $db = site_db();
        $id = hash('sha256', $raw);
        $st = $db->prepare('SELECT user_id, wsid, sv, created, seen, checked FROM gs_sessions WHERE id = ?'); $st->execute([$id]);
        $s = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if (!$s) return ['keine', 0];
        $uid = (int)$s['user_id'];
        $kill = function (string $why) use ($db, $id, $uid): array { $db->prepare('DELETE FROM gs_sessions WHERE id = ?')->execute([$id]); return [$why, $uid]; };
        if ($now - (int)$s['created'] > GS_MAX || (int)$s['created'] > $now + 60) return $kill('ablauf');
        if ($now - (int)$s['seen'] > GS_IDLE) return $kill('leerlauf');
        if ($uid !== auth_owner_id() && setting('maintenance', '0') === '1') return ['wartung', $uid];
        if ($now - (int)$s['checked'] >= GS_RECHECK || (int)$s['checked'] > $now + 60) {
            $why = gs_revalidate($uid, (string)$s['wsid'], (int)$s['sv']);
            if ($why !== '') return $kill($why);
            $db->prepare('UPDATE gs_sessions SET checked = ?, seen = ? WHERE id = ?')->execute([$now, $now, $id]);
        } elseif ($now - (int)$s['seen'] >= GS_SEEN_STEP) {
            $db->prepare('UPDATE gs_sessions SET seen = ? WHERE id = ?')->execute([$now, $id]);
        }
        return ['', $uid];
    } catch (Throwable $e) {
        error_log('ghostsearch: Tor-Prüfung fehlgeschlagen – ' . get_class($e));
        return ['fehler', 0];
    }
}
/** Konto-Export (me_export): Zähler und Tor-Sitzungen (nur Zeiten) – Suchbegriffe gibt es nirgends */
function gs_export_user(int $uid): array {
    if (setting('ghostsearch_schema', '0') !== '1') return [];
    $db = site_db();
    $u = $db->prepare('SELECT dk, n, mk, mn FROM gs_usage WHERE user_id = ?'); $u->execute([$uid]);
    $row = $u->fetch(PDO::FETCH_ASSOC); $u->closeCursor();
    $s = $db->prepare('SELECT created, seen FROM gs_sessions WHERE user_id = ? ORDER BY created'); $s->execute([$uid]);
    $sessions = array_map(fn($r) => ['angemeldet' => date('c', (int)$r['created']), 'zuletzt' => date('c', (int)$r['seen'])], $s->fetchAll(PDO::FETCH_ASSOC));
    $out = [];
    if ($row) $out['zaehler'] = ['tag' => (string)$row['dk'], 'suchen_an_diesem_tag' => (int)$row['n'], 'letzte_minute' => (int)$row['mk'] > 0 ? date('c', (int)$row['mk'] * 60) : null, 'suchen_in_dieser_minute' => (int)$row['mn']];
    if ($sessions) $out['sitzungen'] = $sessions;
    return $out;
}
function gs_revoke_ws(string $wsid): void {
    if ($wsid === '' || setting('ghostsearch_schema', '0') !== '1') return;
    site_db()->prepare('DELETE FROM gs_sessions WHERE wsid = ?')->execute([$wsid]);
}
function gs_revoke_user(int $uid): void {
    if ($uid <= 0 || setting('ghostsearch_schema', '0') !== '1') return;
    site_db()->prepare('DELETE FROM gs_sessions WHERE user_id = ?')->execute([$uid]);
}
function gs_recheck_all(): void {
    if (setting('ghostsearch_schema', '0') === '1') site_db()->exec('UPDATE gs_sessions SET checked = 0');
}
/** Aufgabe „Aufräumen“: abgelaufene Tickets und Sitzungen, alte Zähler → Anzahl */
function gs_cleanup(?int $now = null): int {
    if (setting('ghostsearch_schema', '0') !== '1') return 0;
    $now = $now ?? time();
    $db = site_db();
    $a = $db->prepare('DELETE FROM gs_tickets WHERE expires < ?'); $a->execute([$now]);
    $b = $db->prepare('DELETE FROM gs_sessions WHERE created < ? OR seen < ? OR created > ?'); $b->execute([$now - GS_MAX, $now - GS_IDLE, $now + 60]);
    $c = $db->prepare('DELETE FROM gs_usage WHERE mk < ?'); $c->execute([intdiv($now, 60) - 2 * 1440]);
    return $a->rowCount() + $b->rowCount() + $c->rowCount();
}

// ---------------------------------------------------------------- Tor auf search.<domain> (tools/suche-tor.php)

/**
 * Eine Anfrage an das Tor → [Status, Köpfe, Inhalt]. $aktion kommt nur aus nginx (fastcgi_param GN_SEARCH_TOR):
 *   pruefen (auth_request, 204/401) · suche (auth_request auf /search: wie pruefen + Zähler, 204/401/403) · start · einlass · grenze
 * Die Adresse der Suche wird nie ausgewertet – nginx gibt dem Tor nur den Pfad ohne Abfrage-Teil mit.
 */
function gs_tor(string $aktion, array $srv, array $cookies, array $get, ?int $now = null): array {
    $base = ['Cache-Control: no-store', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex, nofollow, noarchive', 'X-Content-Type-Options: nosniff'];
    $text = 'Content-Type: text/plain; charset=utf-8';
    $html = 'Content-Type: text/html; charset=utf-8';
    $c = gs_conf();
    if (!$c) return [503, array_merge($base, [$text]), 'Nicht verfügbar.'];
    $host = strtolower((string)preg_replace('/:\d+$/', '', (string)($srv['HTTP_HOST'] ?? '')));
    if ($host !== $c['host']) return [403, $base, ''];
    $method = strtoupper((string)($srv['REQUEST_METHOD'] ?? 'GET'));
    switch ($aktion) {
        case 'pruefen':
        case 'suche':
            [$why, $uid] = gs_session_check((string)($cookies[GS_COOKIE] ?? ''), $now);
            if ($why !== '') return [401, $base, ''];
            $owner = $uid === auth_owner_id();
            if ($aktion === 'suche' && !$owner && gs_count($uid, $now) !== '') return [403, $base, ''];
            return [204, $owner ? array_merge($base, ['X-GN-Voll: 1']) : $base, ''];
        case 'grenze':
            return [429, array_merge($base, [$html]), dr_page('Grenze erreicht', 'Für heute bzw. diese Minute sind alle Suchen verbraucht. Bitte später noch einmal.', 'https://' . $c['host'] . '/', 'Zurück')];
        case 'start':
            if ($method !== 'GET' && $method !== 'HEAD')
                return [200, array_merge($base, [$html]), dr_page('Bitte anmelden', 'Deine Sitzung ist abgelaufen. Danach bitte noch einmal suchen.', 'https://' . $c['host'] . '/', 'Anmelden')];
            $r = gs_clean_return((string)($srv['GN_SEARCH_PATH'] ?? '/'));
            $bind = (string)($cookies[GS_BIND_COOKIE] ?? '');
            if (!dr_bind_ok($bind)) $bind = dr_b64u(random_bytes(32));
            $q = ($r === '/' ? '' : 'r=preferences&') . 'b=' . gs_bind_hash($bind);
            return [302, array_merge($base, ['Set-Cookie: ' . gs_bind_cookie_header($bind), 'Location: ' . $c['site'] . '/search-gate.php?' . $q]), ''];
        case 'einlass':
            if ($method !== 'GET') return [405, $base, ''];
            $t = gs_ticket_redeem((string)($get['t'] ?? ''), $host, $c, (string)($cookies[GS_BIND_COOKIE] ?? ''), $now);
            if (!$t) return [403, array_merge($base, [$html]), dr_page('Einlass ungültig', 'Der Einlass-Link ist abgelaufen, wurde schon benutzt oder gehört zu einem anderen Browser.', 'https://' . $c['host'] . '/', 'Neu öffnen')];
            $uid = (int)$t['user_id'];
            $sv = dr_user_sv($uid);
            $why = $sv === null ? 'login' : gs_revalidate($uid, (string)$t['wsid'], (int)$sv);
            if ($why !== '') return [404, array_merge($base, [$text]), 'Nicht gefunden.'];
            $raw = gs_session_create($uid, (string)$t['wsid'], (int)$sv, $now);
            return [303, array_merge($base, ['Set-Cookie: ' . gs_cookie_header($raw), 'Set-Cookie: ' . gs_bind_cookie_header(''), 'Location: ' . $t['ret']]), ''];
    }
    return [404, $base, ''];
}
