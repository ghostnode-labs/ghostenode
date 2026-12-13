<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: Quelle „Reddit“ über die GhostSocial API (docs/social-api.md, Dienst server/socialapi/).
 * Die Beiträge kommen über den Reddit-Webcache des Dienstes (GET /v1/reddit/bulk/<subreddit>/<sort>) – ohne offizielle Reddit-API
 * ist das Arctic Shift (Archiv eines Dritten, GRAUZONE). Freigabe wie alle GhostSocial-API-Quellen (inc/modules/nsfwsocial.php):
 * „ghostnode socialapi arcticshift besitzerin“ (Vorgabe) = nur die Besitzerin mit ihrem Schlüssel; „… alle“ = jedes Konto, das durch
 * das 18+-Tor der Galerie kommt – immer mit dem normalen Schlüssel der Webseite. Nie für den Bot, nie nach Discord, nie als
 * gespeicherte Suche; kein Zwischenspeicher auf der Webseite. Einstellungen (Subreddits, Sperrwörter) je Konto.
 * Medien (9.8): Bilder, Galerien (blätterbar), GIFs als stumm laufendes mp4, Reddit-Videos mit Ton über HLS (hls.js) und mp4 als
 * Rückfall, RedGIFs-Links über den Anbieter „redgifs“ – alles nur von genau erlaubten Rechnern, direkt vom Anbieter in den Browser.
 * Not-Aus (nx_panic_on) ⇒ keine Beiträge. Feste Sperrliste + eigene Blacklist + Reddit-Sperrwörter gelten für Titel, Text, Flair und Subreddit.
 * Aufbau der Antwort: eigenes Format der GhostSocial API (server/socialapi/lib/model.js, SocialPost) – kein fremder Code.
 */
require_once __DIR__ . '/socialapi.php';
require_once __DIR__ . '/nsfwsocial.php';

/** Bildserver, von denen Vorschaubilder genommen werden (genau diese Namen, keine Unterdomänen) */
const NSFW_REDDIT_HOSTS = ['i.redd.it', 'preview.redd.it', 'external-preview.redd.it', 'i.imgur.com'];
const NSFW_REDDIT_SORTS = ['new' => 'neu', 'hot' => 'hot', 'top' => 'top'];
const NSFW_REDDIT_MAX_SUBS = 25;
const NSFW_REDDIT_MIX_SUBS = 12;   // „alle gemischt“: höchstens so viele Subreddits je Abruf (Arctic Shift: 1 Abruf je Sekunde)
const NSFW_REDDIT_SETUP_HINT = 'Reddit kommt über die GhostSocial API. Auf dem Server als root einrichten: „ghostnode socialapi install“ und danach „ghostnode socialapi arcticshift an“ (für alle: „… arcticshift alle“).';

/** Besitzerin? RootAdmin-Sitzung wie bei Iwara/sa_owner_ok(); Test-Haken $GLOBALS['__sa_superuser']. Ohne Sitzung (CLI, Bot) nie. */
function nsfw_reddit_owner(): bool { return nsfw_social_owner(); }

/** Dienst eingerichtet; Besitzerin mit ihrem Schlüssel (oder Freigabe „alle“), alle anderen nur bei „alle“ */
function nsfw_reddit_ready(): bool { return nsfw_social_ready('reddit'); }

function nsfw_reddit_panic(): bool { return nsfw_social_panic(); }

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
    if (!nsfw_social_on('reddit')) throw new NsfwError('Unbekannte Bilder-Quelle.');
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

/** Fehler der GhostSocial API → ruhige deutsche Meldung */
function nsfw_reddit_err(int $code, array $j): string {
    $c = (string)($j['error']['code'] ?? '');
    if ($c === 'provider_not_configured' && nsfw_social_owner()) return 'Keine Reddit-Quelle in der GhostSocial API eingeschaltet – als root „ghostnode socialapi arcticshift an“.';
    if ($c === 'not_found' || $code === 404) return 'Dieses Subreddit gibt es nicht (oder es ist gesperrt).';
    if ($code === 429 || in_array($c, ['rate_limited', 'upstream_budget', 'provider_paused'], true)) return 'Die Reddit-Quelle bremst gerade – bitte kurz warten.';
    if ($c === 'adult_paused') return '18+ ist in der GhostSocial API gerade abgeschaltet (Not-Aus oder SOCIALAPI_ADULT=0) – jugendfreie Beiträge gehen mit „nur sicher (SFW)“.';
    if ($code === 200) return 'Die Reddit-Quelle meldet Fehler 200.';
    return nsfw_social_err('Reddit', $code, $j, NSFW_REDDIT_SETUP_HINT);
}

/** Eine Liste (bis 100 Beiträge) eines Subreddits; [Beiträge der API, Hinweis]. Wirft NsfwError mit ruhiger Meldung. */
function nsfw_reddit_fetch(string $sub, string $sort, bool $adult): array {
    $q = ['limit' => 100] + ($adult ? ['nsfw' => 1] : []);
    [$code, $j] = nsfw_social_call('reddit', '/v1/reddit/bulk/' . rawurlencode($sub) . '/' . $sort, $q, false, 25);   // 18+ über „nsfw=1“ (Schreibweise des Webcache)
    $note = '';
    if ($code === 400 && $sort !== 'new') {   // hot/top kann Arctic Shift nicht (nur Datum) – dann „neu“ statt gar nichts
        [$code, $j] = nsfw_social_call('reddit', '/v1/reddit/bulk/' . rawurlencode($sub) . '/new', $q, false, 25);
        $note = 'r/' . $sub . ': „' . $sort . '“ gibt es ohne offizielle Reddit-API nicht – gezeigt wird „neu“.';
    }
    if ($code !== 200 || empty($j['ok']) || !isset($j['items']) || !is_array($j['items'])) throw new NsfwError(nsfw_reddit_err($code, $j));
    return [$j['items'], $note];
}

/** Wörter für die Sperrlisten (Titel, Text, Flair) */
function nsfw_reddit_words(string $s): array { return nsfw_social_words($s); }

/** Beitrag der GhostSocial API → Galerie-Format (nsfw_post); null = verwerfen (kaputt, ohne erlaubtes Bild, gesperrt – dann $blocked = true) */
function nsfw_reddit_post(array $it, array $P, array $block, ?bool &$blocked = null): ?array {
    $blocked = false;
    $id = (string)($it['id'] ?? '');
    $page = (string)($it['url'] ?? '');
    if (!preg_match('/^[a-z0-9]{1,12}$/', $id) || !nsfw_reddit_page_ok($page)) return null;
    $raw = array_values(array_filter((array)($it['media'] ?? []), 'is_array'));
    $media = nsfw_social_media('reddit', $raw);
    $rg = '';
    foreach ($raw as $m) {   // Link (z. B. RedGIFs): Vorschaubild + ggf. Reddits eigene Kurzfassung (v.redd.it) als Rückfall
        if (($m['type'] ?? '') !== 'link') continue;
        $lu = html_entity_decode((string)($m['url'] ?? ''), ENT_QUOTES | ENT_HTML5);
        $pv = html_entity_decode((string)($m['preview'] ?? ''), ENT_QUOTES | ENT_HTML5);
        $rg = nsfw_redgifs_id_of($lu);
        if (!nsfw_reddit_url_ok($pv)) break;
        $sd = html_entity_decode((string)($m['sd'] ?? ''), ENT_QUOTES | ENT_HTML5);
        $media[] = nsfw_social_video_ok('reddit', $sd) ? ['t' => 'video', 'src' => $sd, 'poster' => $pv, 'w' => 0, 'h' => 0, 'alt' => ''] : ['t' => 'image', 'src' => $pv, 'poster' => $pv, 'w' => 0, 'h' => 0, 'alt' => ''];
        break;
    }
    $first = $media[0] ?? null;
    $thumb = $first ? ($first['poster'] !== '' ? $first['poster'] : ($first['t'] === 'image' ? $first['src'] : '')) : '';
    if ($thumb === '' || !nsfw_reddit_url_ok($thumb)) return null;   // ohne erlaubtes Vorschaubild kein Platz im Raster
    $img = $first['t'] === 'image' && nsfw_reddit_url_ok($first['src']) ? $first['src'] : $thumb;
    $sub = nsfw_reddit_sub_name((string)($it['source'] ?? '')) ?: (preg_match('#/r/([A-Za-z0-9_]+)/#', $page, $mm) ? $mm[1] : '');
    $flair = mb_substr(trim((string)($it['platform']['flair'] ?? '')), 0, 64);
    $title = mb_substr(trim((string)($it['title'] ?? '')), 0, 300);
    // Sperrlisten: fest (Minderjährige) + eigene Blacklist + Reddit-Sperrwörter – auf Titel, Text, Flair, Subreddit
    if (nsfw_social_blocked([$title, (string)($it['description'] ?? ''), $flair], array_filter([$flair, strtolower($sub)], 'strlen'), $block)) { $blocked = true; return null; }
    $author = (string)($it['author']['handle'] ?? '');
    $post = nsfw_post('reddit', $id, $img, $img, $thumb, strtolower(pathinfo((string)parse_url($img, PHP_URL_PATH), PATHINFO_EXTENSION)), (int)($first['w'] ?? 0), (int)($first['h'] ?? 0),
        !empty($it['nsfw']) ? 'e' : 's', (int)($it['statistics']['likes'] ?? 0), (int)($it['statistics']['comments'] ?? 0),
        array_merge([strtolower($sub)], $flair !== '' ? [$flair] : []), preg_match('/^[A-Za-z0-9_-]{3,20}$/', $author) ? [$author] : [], [], $P, (string)($it['created_at'] ?? ''));
    $post['video'] = false;   // abgespielt wird über „media“ (Lightbox), nie über die alte Video-Adresse
    $post['media'] = $media;
    if ($rg !== '') $post['rg'] = $rg;
    $post['page'] = $page;
    $post['title'] = $title;
    $post['sub'] = $sub;
    $post['rr'] = nsfw_social_rr($it);   // Medien (SFW): over_18/nsfw des Beitrags und des Subreddits
    return $post;
}

/**
 * Suche für nsfw_search(): $q = Subreddit aus der eigenen Liste oder leer = alle gemischt (neueste zuerst). Seiten werden aus den
 * Listen des Dienstes geschnitten (je Subreddit bis 100 Beiträge). → ['posts', 'more', 'hidden', 'notes']
 */
function nsfw_reddit_search(array $P, string $q, string $rating, int $page, int $limit, ?int $uid = null): array {
    if (!nsfw_social_on('reddit')) throw new NsfwError('Unbekannte Bilder-Quelle.');
    if (nsfw_reddit_panic()) return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => []];   // Not-Aus: nichts
    if (!nsfw_reddit_ready()) throw new NsfwError(nsfw_social_owner() ? NSFW_REDDIT_SETUP_HINT : 'Reddit ist gerade nicht erreichbar.');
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

/** Für die Seite (window.NS.reddit) – nur aufrufen, wenn die Quelle für diese Person an ist (nsfw_provider_on) */
function nsfw_reddit_view(int $uid): array {
    $c = nsfw_reddit_cfg($uid);
    $owner = nsfw_social_owner();
    return ['ready' => nsfw_reddit_ready(), 'hint' => $owner ? NSFW_REDDIT_SETUP_HINT : 'Reddit ist gerade nicht erreichbar.', 'owner' => $owner, 'subs' => $c['subs'], 'block' => $c['block'], 'sorts' => NSFW_REDDIT_SORTS];
}
