<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: Quelle „Reddit“ über die GhostNode Social API (docs/social-api.md, Dienst server/socialapi/).
 * Die Beiträge kommen über den Reddit-Webcache des Dienstes (GET /v1/reddit/bulk/<subreddit>/<sort>) – ohne offizielle Reddit-API
 * ist das Arctic Shift (Archiv eines Dritten, GRAUZONE). Darum wie Iwara: NUR für die Besitzerin (Superuser-Sitzung), nur mit dem
 * Besitzerin-Schlüssel der Social API (sa_call(..., ['owner' => true]) prüft die Sitzung selbst noch einmal), nie für andere Konten,
 * nie für den Bot, nie nach Discord, kein gemeinsamer Zwischenspeicher auf der Webseite (zwischengespeichert wird nur im Dienst,
 * der Grauzonen-Listen nur an Schlüssel mit Recht „grauzone“ gibt).
 * Medien: nur Vorschaubild + Link zu reddit.com (Bilder nur von den Reddit-/Imgur-Bildservern, sonst wird der Beitrag weggelassen);
 * Videos werden nie geladen. Not-Aus (nx_panic_on) ⇒ keine Beiträge. Feste Sperrliste + eigene Blacklist + Reddit-Sperrwörter gelten
 * für Titel, Text, Flair und Subreddit.
 * Aufbau der Antwort: eigenes Format der Social API (server/socialapi/lib/model.js, SocialPost) – kein fremder Code.
 */
require_once __DIR__ . '/socialapi.php';

/** Bildserver, von denen Vorschaubilder genommen werden (genau diese Namen, keine Unterdomänen) */
const NSFW_REDDIT_HOSTS = ['i.redd.it', 'preview.redd.it', 'external-preview.redd.it', 'i.imgur.com'];
const NSFW_REDDIT_SORTS = ['new' => 'neu', 'hot' => 'hot', 'top' => 'top'];
const NSFW_REDDIT_MAX_SUBS = 25;
const NSFW_REDDIT_MIX_SUBS = 12;   // „alle gemischt“: höchstens so viele Subreddits je Abruf (Arctic Shift: 1 Abruf je Sekunde)
const NSFW_REDDIT_SETUP_HINT = 'Reddit kommt über die GhostNode Social API. Auf dem Server als root einrichten: „ghostnode socialapi install“ und danach „ghostnode socialapi arcticshift an“.';

/** Besitzerin? Superuser-Sitzung wie bei Iwara/sa_owner_ok(); Test-Haken $GLOBALS['__sa_superuser']. Ohne Sitzung (CLI, Bot) nie. */
function nsfw_reddit_owner(): bool {
    if (isset($GLOBALS['__sa_superuser'])) return (bool)$GLOBALS['__sa_superuser'];
    if (!function_exists('current_user')) return false;
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/../admin/server_tab.php';
    $u = current_user();
    return $u !== null && sv_is_superuser($u);
}

/** Dienst eingerichtet UND Besitzerin-Schlüssel vorhanden */
function nsfw_reddit_ready(): bool {
    return sa_ready() && sa_cfg()['owner'] !== '';
}

function nsfw_reddit_panic(): bool {
    if (!function_exists('nx_panic_on')) require_once __DIR__ . '/nexusacct.php';
    return nx_panic_on();
}

/** nur https, nur die Bildserver oben, keine Zeichen, die in HTML/CSS ausbrechen könnten */
function nsfw_reddit_url_ok(string $u): bool {
    if (strlen($u) > 2000 || preg_match('/["\'<>\s\\\\`]/', $u) !== 0) return false;
    $p = parse_url($u);
    if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])) return false;
    return in_array(strtolower((string)($p['host'] ?? '')), NSFW_REDDIT_HOSTS, true);
}
/** Link zum Beitrag auf reddit.com */
function nsfw_reddit_page_ok(string $u): bool {
    return strlen($u) <= 400 && preg_match('#^https://www\.reddit\.com/r/[A-Za-z0-9_]{2,21}/comments/[a-z0-9]{1,12}/[A-Za-z0-9_%-]*/?$#', $u) === 1;
}

function nsfw_reddit_sub_name(string $s): string {
    $s = trim(preg_replace('#^/?r/#i', '', trim($s)));
    return preg_match('/^[A-Za-z0-9_]{2,21}$/', $s) ? $s : '';
}

// ---------- Einstellungen (je Benutzer, nur Besitzerin) ----------

/** ['subs' => [['name' => …, 'sort' => new|hot|top, 'nsfw_only' => bool], …], 'block' => [Wörter/Flairs]] */
function nsfw_reddit_cfg(int $uid): array {
    $c = json_decode(setting('nsfw_reddit_' . $uid, '{}'), true);
    $c = is_array($c) ? $c : [];
    $subs = [];
    foreach ((array)($c['subs'] ?? []) as $s) {
        $n = is_array($s) ? nsfw_reddit_sub_name((string)($s['name'] ?? '')) : '';
        if ($n === '' || isset($subs[strtolower($n)])) continue;
        $subs[strtolower($n)] = ['name' => $n, 'sort' => isset(NSFW_REDDIT_SORTS[$s['sort'] ?? '']) ? $s['sort'] : 'new', 'nsfw_only' => !empty($s['nsfw_only'])];
    }
    $block = array_values(array_filter(array_map(fn($w) => nsfw_norm_tag((string)$w), (array)($c['block'] ?? [])), 'strlen'));
    return ['subs' => array_slice(array_values($subs), 0, NSFW_REDDIT_MAX_SUBS), 'block' => array_slice($block, 0, 200)];
}

/**
 * Einstellungen aus dem Formular prüfen und speichern. $subs = JSON-Feld [{name, sort, nsfw_only}], $block = Text.
 * Ungültige Namen werden abgelehnt (nichts gespeichert). Nur die Besitzerin; CSRF/Recht prüft nsfw.php (guard_post) vorher.
 */
function nsfw_reddit_cfg_save(int $uid, string $subsJson, string $block): array {
    if (!nsfw_reddit_owner()) throw new NsfwError('Unbekannte Bilder-Quelle.');
    $in = json_decode($subsJson, true);
    if (!is_array($in)) throw new NsfwError('Ungültige Subreddit-Liste.');
    if (count($in) > NSFW_REDDIT_MAX_SUBS) throw new NsfwError('Höchstens ' . NSFW_REDDIT_MAX_SUBS . ' Subreddits.');
    $subs = [];
    foreach ($in as $s) {
        $raw = is_array($s) ? (string)($s['name'] ?? '') : '';
        $n = nsfw_reddit_sub_name($raw);
        if ($n === '') throw new NsfwError('Ungültiger Subreddit-Name: „' . mb_substr($raw, 0, 40) . '“ (2–21 Zeichen: Buchstaben, Ziffern, _).');
        if (isset($subs[strtolower($n)])) continue;
        $sort = (string)($s['sort'] ?? 'new');
        if (!isset(NSFW_REDDIT_SORTS[$sort])) throw new NsfwError('Ungültige Sortierung für r/' . $n . '.');
        $subs[strtolower($n)] = ['name' => $n, 'sort' => $sort, 'nsfw_only' => !empty($s['nsfw_only'])];
    }
    $words = array_slice(array_values(array_unique(array_filter(array_map(fn($w) => nsfw_norm_tag(trim($w)), preg_split('/[\n,]+/u', $block) ?: []), 'strlen'))), 0, 200);
    $c = ['subs' => array_values($subs), 'block' => $words];
    set_setting('nsfw_reddit_' . $uid, json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    audit('NSFW-Galerie: Reddit-Einstellungen gespeichert', count($subs) . ' Subreddits, ' . count($words) . ' Sperrwörter');
    return nsfw_reddit_cfg($uid);
}

// ---------- Abruf ----------

/** Fehler der Social API → ruhige deutsche Meldung */
function nsfw_reddit_err(int $code, array $j): string {
    $c = (string)($j['error']['code'] ?? '');
    if ($code === 0) return 'Die Social API antwortet gerade nicht (Dienst läuft? „ghostnode socialapi status“).';
    if ($c === 'adult_paused') return '18+ ist in der Social API gerade abgeschaltet (Not-Aus oder SOCIALAPI_ADULT=0) – jugendfreie Beiträge gehen mit „nur sicher (SFW)“.';
    if ($c === 'grauzone_only') return 'Der Besitzerin-Schlüssel der Social API darf die Grauzone nicht nutzen – „ghostnode socialapi install“ erneut ausführen.';
    if ($c === 'adult_scope') return 'Der Besitzerin-Schlüssel der Social API darf keine 18+-Inhalte abrufen – „ghostnode socialapi install“ erneut ausführen.';
    if ($c === 'provider_not_configured') return 'Keine Reddit-Quelle in der Social API eingeschaltet – als root „ghostnode socialapi arcticshift an“.';
    if ($c === 'not_found' || $code === 404) return 'Dieses Subreddit gibt es nicht (oder es ist gesperrt).';
    if ($code === 429 || in_array($c, ['rate_limited', 'upstream_budget', 'provider_paused'], true)) return 'Die Reddit-Quelle bremst gerade – bitte kurz warten.';
    if ($code === 401) return 'Die Social API kennt den Schlüssel der Webseite nicht – „ghostnode socialapi install“ erneut ausführen.';
    return 'Die Reddit-Quelle meldet Fehler ' . $code . ($c !== '' ? ' (' . preg_replace('/[^a-z_]/', '', $c) . ')' : '') . '.';
}

/** Eine Liste (bis 100 Beiträge) eines Subreddits; [Beiträge der API, Hinweis]. Wirft NsfwError mit ruhiger Meldung. */
function nsfw_reddit_fetch(string $sub, string $sort, bool $adult): array {
    $q = ['limit' => 100] + ($adult ? ['nsfw' => 1] : []);
    [$code, $j] = sa_call('/v1/reddit/bulk/' . rawurlencode($sub) . '/' . $sort, $q, ['owner' => true, 'timeout' => 25]);
    $note = '';
    if ($code === 400 && $sort !== 'new') {   // hot/top kann Arctic Shift nicht (nur Datum) – dann „neu“ statt gar nichts
        [$code, $j] = sa_call('/v1/reddit/bulk/' . rawurlencode($sub) . '/new', $q, ['owner' => true, 'timeout' => 25]);
        $note = 'r/' . $sub . ': „' . $sort . '“ gibt es ohne offizielle Reddit-API nicht – gezeigt wird „neu“.';
    }
    if ($code !== 200 || empty($j['ok']) || !isset($j['items']) || !is_array($j['items'])) throw new NsfwError(nsfw_reddit_err($code, $j));
    return [$j['items'], $note];
}

/** Wörter für die Sperrlisten (Titel, Text, Flair) */
function nsfw_reddit_words(string $s): array {
    return array_values(array_filter(preg_split('/[^\p{L}\p{N}_]+/u', mb_strtolower($s)) ?: [], 'strlen'));
}

/** Beitrag der Social API → Galerie-Format (nsfw_post); null = verwerfen (kaputt, ohne erlaubtes Bild, gesperrt – dann $blocked = true) */
function nsfw_reddit_post(array $it, array $P, array $block, ?bool &$blocked = null): ?array {
    $blocked = false;
    $id = (string)($it['id'] ?? '');
    $page = (string)($it['url'] ?? '');
    if (!preg_match('/^[a-z0-9]{1,12}$/', $id) || !nsfw_reddit_page_ok($page)) return null;
    $img = ''; $prev = ''; $w = 0; $h = 0;
    foreach ((array)($it['media'] ?? []) as $m) {
        if (!is_array($m)) continue;
        $u = html_entity_decode((string)($m['url'] ?? ''), ENT_QUOTES | ENT_HTML5);
        $pv = html_entity_decode((string)($m['preview'] ?? ''), ENT_QUOTES | ENT_HTML5);
        $full = ($m['type'] ?? '') === 'image' && nsfw_reddit_url_ok($u) ? $u : '';   // Videos/GIF-Videos: nur das Standbild
        $pv = nsfw_reddit_url_ok($pv) ? $pv : $full;
        if ($pv === '') continue;
        $img = $full !== '' ? $full : $pv; $prev = $pv;
        $w = (int)($m['width'] ?? 0); $h = (int)($m['height'] ?? 0);
        break;
    }
    if ($img === '') return null;
    $sub = nsfw_reddit_sub_name((string)($it['source'] ?? '')) ?: (preg_match('#/r/([A-Za-z0-9_]+)/#', $page, $mm) ? $mm[1] : '');
    $flair = mb_substr(trim((string)($it['platform']['flair'] ?? '')), 0, 64);
    $title = mb_substr(trim((string)($it['title'] ?? '')), 0, 300);
    // Sperrlisten: fest (Minderjährige) + eigene Blacklist + Reddit-Sperrwörter – auf Titel, Text, Flair, Subreddit
    $words = array_merge(nsfw_reddit_words($title), nsfw_reddit_words(mb_substr((string)($it['description'] ?? ''), 0, 4000)), nsfw_reddit_words($flair));
    $whole = array_filter([nsfw_norm_tag($flair), strtolower($sub)], 'strlen');
    $bl = array_merge(nsfw_blacklist(), $block);
    foreach ($bl as $b) {
        if ($b === '') continue;
        if (in_array($b, $whole, true) || in_array($b, $words, true)
            || (strpos($b, '_') !== false && strpos('_' . implode('_', $words) . '_', '_' . $b . '_') !== false)) { $blocked = true; return null; }   // auch mehrteilige Einträge („big_word“)
    }
    $author = (string)($it['author']['handle'] ?? '');
    $post = nsfw_post('reddit', $id, $img, $img, $prev, strtolower(pathinfo((string)parse_url($img, PHP_URL_PATH), PATHINFO_EXTENSION)), $w, $h,
        !empty($it['nsfw']) ? 'e' : 's', (int)($it['statistics']['likes'] ?? 0), (int)($it['statistics']['comments'] ?? 0),
        array_merge([strtolower($sub)], $flair !== '' ? [$flair] : []), preg_match('/^[A-Za-z0-9_-]{3,20}$/', $author) ? [$author] : [], [], $P, (string)($it['created_at'] ?? ''));
    $post['video'] = false;   // nie abspielen – nur Vorschaubild + Link
    $post['page'] = $page;
    $post['title'] = $title;
    $post['sub'] = $sub;
    return $post;
}

/**
 * Suche für nsfw_search(): $q = Subreddit aus der eigenen Liste oder leer = alle gemischt (neueste zuerst). Seiten werden aus den
 * Listen des Dienstes geschnitten (je Subreddit bis 100 Beiträge). → ['posts', 'more', 'hidden', 'notes']
 */
function nsfw_reddit_search(array $P, string $q, string $rating, int $page, int $limit, ?int $uid = null): array {
    if (!nsfw_reddit_owner()) throw new NsfwError('Unbekannte Bilder-Quelle.');
    if (nsfw_reddit_panic()) return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => []];   // Not-Aus: nichts
    if (!nsfw_reddit_ready()) throw new NsfwError(NSFW_REDDIT_SETUP_HINT);
    $cfg = nsfw_reddit_cfg($uid ?? nsfw_uid());
    $q = trim($q);
    if ($q !== '') {
        $n = nsfw_reddit_sub_name($q);
        if ($n === '') throw new NsfwError('Ungültiger Subreddit-Name.');
        $subs = array_values(array_filter($cfg['subs'], fn($s) => strcasecmp($s['name'], $n) === 0));
        if (!$subs) throw new NsfwError('r/' . $n . ' steht nicht in deiner Liste – unter ⚙ Einstellungen → Reddit hinzufügen.');
    } else {
        $subs = array_slice($cfg['subs'], 0, NSFW_REDDIT_MIX_SUBS);
        if (!$subs) throw new NsfwError('Noch keine Subreddits – unter ⚙ Einstellungen → Reddit hinzufügen.');
    }
    $adult = $rating !== 'safe';
    $all = []; $notes = []; $errors = []; $hidden = 0;
    foreach ($subs as $s) {
        try { [$items, $note] = nsfw_reddit_fetch($s['name'], $s['sort'], $adult); }
        catch (NsfwError $e) { $errors[] = 'r/' . $s['name'] . ': ' . $e->getMessage(); continue; }
        if ($note !== '') $notes[] = $note;
        foreach ($items as $it) {
            if (!is_array($it)) continue;
            if (!$adult && !empty($it['nsfw'])) continue;   // doppelt gesichert (der Dienst filtert ohne nsfw=1 selbst)
            if ($s['nsfw_only'] && empty($it['nsfw'])) continue;
            $p = nsfw_reddit_post($it, $P, $cfg['block'], $blocked);
            if ($p === null) { if ($blocked) $hidden++; continue; }
            if (!nsfw_allowed($p, $rating)) { $hidden++; continue; }
            $all[$p['key']] = $p;
        }
    }
    if ($errors && !$all && count($errors) === count($subs)) throw new NsfwError(count($subs) === 1 ? substr($errors[0], strpos($errors[0], ': ') + 2) : implode(' · ', array_slice($errors, 0, 3)));
    $all = array_values($all);
    if (count($subs) > 1) usort($all, fn($a, $b) => strcmp((string)$b['created'], (string)$a['created']));
    $limit = max(1, min(100, $limit));
    $page = max(1, min(500, $page));
    return ['posts' => array_slice($all, ($page - 1) * $limit, $limit), 'more' => count($all) > $page * $limit, 'hidden' => $page === 1 ? $hidden : 0,
            'notes' => $page === 1 ? array_merge($notes, $errors) : []];
}

/** Für die Seite (window.NS.reddit) – nur für die Besitzerin aufrufen */
function nsfw_reddit_view(int $uid): array {
    $c = nsfw_reddit_cfg($uid);
    return ['ready' => nsfw_reddit_ready(), 'hint' => NSFW_REDDIT_SETUP_HINT, 'subs' => $c['subs'], 'block' => $c['block'], 'sorts' => NSFW_REDDIT_SORTS];
}
