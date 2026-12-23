<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: Quelle „🅿 Pixiv“ über die GhostSocial API (Anbieter „pixiv“, server/socialapi/lib/providers/pixiv.js).
 * GRAUZONE – NUR FÜR DIE BESITZERIN (Entscheidung 2026-12-05, „Weg A“): Pixiv verbietet automatisches Abrufen (Nutzungsbedingungen
 * Art. 14); genutzt wird ihr eigener Pixiv-Login (Zweitkonto empfohlen), der nur im Dienst liegt (/etc/ghostnode/socialapi-pixiv.env).
 *   - sichtbar nur für die Besitzerin (RootAdmin-Sitzung) – nie für andere, nie für den Bot, nie nach Discord, keine gespeicherten Suchen;
 *   - Not-Aus ⇒ nichts; die VOLLE Sperrliste (nsfw_blacklist(): feste Liste + eigene Blacklist) gilt, weil Pixiv gezeichnete Kunst ist,
 *     dazu japanische Begriffe für Minderjährige als Teilwort-Suche (NSFW_PIXIV_BLOCK_JA);
 *   - x_restrict 0/1/2 → Bewertung s (bzw. q bei sl ≥ 4) / e / e (R-18G zusätzlich mit Schlagwort „r-18g“, damit die Blacklist greift);
 *   - Bilder (i.pximg.net) brauchen den Referer von pixiv.net und laufen deshalb immer über den signierten Bild-Proxy dieser Webseite
 *     (nsfw_fetch_image setzt den Referer, nur dieser Rechner, ohne Login, ohne Weiterleitungen, höchstens 15 MB) – nie direkt.
 * Suche: Schlagwörter (mit -ausschließen), leer = Rangliste (Tag/Woche/Monat, 18+-Variante je nach „Inhalt“), „@<Nummer>“ oder
 * Pixiv-Nutzer-Adresse = Werke einer Person, „id:<Nummer>“ oder Pixiv-Werk-Adresse = ein Werk. Mehrseitige Werke: Seiten auf Wunsch.
 */
require_once __DIR__ . '/nsfwsocial.php';

const NSFW_PIXIV_SETUP = 'Pixiv kommt über die GhostSocial API mit deinem eigenen Pixiv-Login. Auf dem Server als root: „ghostnode socialapi pixiv zugang“ (Cookie PHPSESSID, unsichtbar) und „ghostnode socialapi pixiv besitzerin“.';
const NSFW_PIXIV_NOTICE = 'Pixiv: Grauzone – nur für dich. Pixiv verbietet automatisches Abrufen; genutzt wird dein Pixiv-Login (Zweitkonto empfohlen). Pixiv kann das Konto sperren. Bilder laufen über deinen Server.';
/** Japanische Begriffe für Minderjährige – als Teilwort gesucht (japanische Schlagwörter haben keine Leerzeichen). Im Zweifel sperren. */
const NSFW_PIXIV_BLOCK_JA = ['ロリ', 'ショタ', '幼女', '幼児', '幼稚園', '園児', '児童', '小学生', '中学生', '女子中学生', '男子中学生', '女子小学生', '女児', '男児',
                             '子供', '子ども', 'こども', '少女', '女子高生', '男子高校生', 'ペド', 'jk', 'js', 'jc'];
const NSFW_PIXIV_BATCH = 60;   // eine Pixiv-Seite (höchstens 60 Werke) immer ganz holen – sonst gehen die übrigen beim Weiterblättern verloren
const NSFW_PIXIV_REFILL = 2;   // bleibt nach dem Filtern fast nichts übrig: höchstens so viele weitere Seiten nachladen (Abstand hält der Dienst)
const NSFW_PIXIV_MIN = 8;
const NSFW_PIXIV_RANK = ['new' => 'daily', 'score' => 'weekly', 'favs' => 'monthly', 'random' => 'daily'];

function nsfw_pixiv_err(int $code, array $j): string { return nsfw_social_err('Pixiv', $code, $j, NSFW_PIXIV_SETUP); }

/** Teilwort-Sperre (japanisch) + volle Sperrliste auf Texte und Schlagwörter */
function nsfw_pixiv_blocked(array $texts, array $whole): bool {
    if (nsfw_social_blocked($texts, $whole)) return true;   // ohne eigene Liste ⇒ nsfw_blacklist(): feste Liste + Blacklist der Person
    foreach (array_merge($texts, $whole) as $t) {
        $t = mb_strtolower((string)$t);
        foreach (NSFW_PIXIV_BLOCK_JA as $b) {
            if (preg_match('/^[a-z]+$/', $b)) { if (preg_match('/(^|[^a-z])' . $b . '([^a-z]|$)/u', $t)) return true; }   // „jk“ nur als eigenes Wort
            elseif (mb_strpos($t, $b) !== false) return true;
        }
    }
    return false;
}

/** Suchtext prüfen (gesperrte Suchen gehen gar nicht erst raus) → Schlagwörter mit Leerzeichen */
function nsfw_pixiv_query(string $q): string {
    $tags = nsfw_parse_tags($q);   // feste Sperrliste, höchstens 12 Wörter
    $pos = array_values(array_filter($tags, fn($t) => $t[0] !== '-'));
    if (!$pos) throw new NsfwError('Bitte mindestens ein Schlagwort (ohne „-“).');
    if (nsfw_pixiv_blocked([implode(' ', array_map(fn($t) => str_replace('_', ' ', $t), $pos))], $pos)) throw new NsfwError('Diese Suche ist gesperrt.');
    return implode(' ', $tags);
}

/** Beitrag der GhostSocial API → Galerie-Format; null = verwerfen ($blocked = true bei Sperrliste) */
function nsfw_pixiv_post(array $it, array $P, ?bool &$blocked = null): ?array {
    $blocked = false;
    $id = (string)($it['id'] ?? '');
    if (!preg_match('/^[0-9]{1,12}$/', $id)) return null;
    $media = array_values(array_filter(nsfw_social_media('pixiv', (array)($it['media'] ?? []), 20), fn($m) => $m['t'] === 'image'));
    $m = $media[0] ?? null;
    if (!$m) return null;
    $pl = (array)($it['platform'] ?? []);
    $xr = (int)($pl['x_restrict'] ?? 0);
    $rating = $xr > 0 || !empty($it['nsfw']) ? 'e' : ((int)($pl['sl'] ?? 0) >= 4 ? 'q' : 's');
    $tags = array_map('strval', (array)($it['tags'] ?? []));
    if ($xr === 2) $tags[] = 'r-18g';
    if (!empty($pl['ai'])) $tags[] = 'ai_generated';
    if (($pl['kind'] ?? '') === 'ugoira') $tags[] = 'ugoira';
    $tags = array_values(array_filter(array_map(fn($t) => nsfw_norm_tag(mb_substr($t, 0, 64)), $tags), 'strlen'));
    $title = mb_substr(trim((string)($it['title'] ?? '')), 0, 200);
    $desc = mb_substr(trim((string)($it['description'] ?? '')), 0, 1000);
    $name = mb_substr(trim((string)($it['author']['name'] ?? '')), 0, 60);
    $uid = (string)($it['author']['id'] ?? '');
    $uid = preg_match('/^[0-9]{1,12}$/', $uid) ? $uid : '';
    if (nsfw_pixiv_blocked([$title, $desc, $name], $tags)) { $blocked = true; return null; }
    $thumb = $m['poster'] !== '' ? $m['poster'] : $m['src'];
    $post = nsfw_post('pixiv', $id, $m['src'], $m['src'], $thumb, 'jpg', (int)$m['w'], (int)$m['h'], $rating,
        (int)($it['statistics']['likes'] ?? 0), (int)($pl['bookmarks'] ?? 0), $tags, $name !== '' ? [$name] : [], [], $P, (string)($it['created_at'] ?? ''));
    $post['video'] = false;
    $post['media'] = $media;
    $post['title'] = $title;
    $post['acct'] = $uid;
    $post['pages'] = max(1, min(200, (int)($pl['pages'] ?? 1)));
    $post['page'] = 'https://www.pixiv.net/artworks/' . $id;
    return $post;
}

function nsfw_pixiv_page_ok(string $u): bool { return preg_match('#^https://www\.pixiv\.net/artworks/[0-9]{1,12}$#', $u) === 1; }

/** Suche für nsfw_search() → ['posts', 'more', 'hidden', 'notes', 'cursor'] */
function nsfw_pixiv_search(array $P, string $q, string $rating, string $order, int $page, int $limit, string $cursor = ''): array {
    if (!nsfw_social_on('pixiv')) throw new NsfwError('Unbekannte Bilder-Quelle.');
    if (nsfw_social_panic()) return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => ''];
    if (!nsfw_pixiv_ready()) throw new NsfwError(NSFW_PIXIV_SETUP);
    $q = trim($q);
    $adult = $rating !== 'safe';
    $r18 = in_array($rating, ['nsfw', 'explicit'], true);
    $limit = max(1, min(60, $limit)); $page = max(1, min(1000, $page));
    $pp = $page > 1 && preg_match('/^[1-9][0-9]{0,3}$/', $cursor) ? min(1000, (int)$cursor) : $page;   // Pixiv-Seite: nach dem Nachladen weiter als die Galerie-Seite
    $path = ''; $qs = [];
    $single = preg_match('#^(?:id:|https://(?:www\.)?pixiv\.net/(?:en/)?artworks/)([0-9]{1,12})/?$#', $q, $mm) ? $mm[1] : '';
    if ($single !== '') {
        if ($page > 1) return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => ''];
        [$code, $j] = nsfw_social_call('pixiv', '/v1/pixiv/post/' . $single, [], $adult);
        if ($code !== 200 || empty($j['ok']) || !is_array($j['item'] ?? null)) throw new NsfwError(nsfw_pixiv_err($code, $j));
        $items = [$j['item']]; $next = ''; $note = '';
    } else {
        if (preg_match('#^(?:@|https://(?:www\.)?pixiv\.net/(?:en/)?users/)([0-9]{1,12})/?$#', $q, $mm)) {
            $path = '/v1/pixiv/feed/' . $mm[1];
            $qs = ['limit' => min(48, $limit)] + ($page > 1 ? ['cursor' => preg_match('/^[0-9]{1,6}$/', $cursor) ? $cursor : ''] : []);
            if ($page > 1 && $qs['cursor'] === '') return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => ''];
        } elseif ($q === '') {
            $mode = NSFW_PIXIV_RANK[$order] ?? 'daily';
            if ($r18) $mode = ($mode === 'monthly' ? 'weekly' : $mode) . '_r18';   // eine Monats-Rangliste für R-18 gibt es nicht
            $path = '/v1/pixiv/feed/ranking-' . $mode;
            $qs = ['limit' => NSFW_PIXIV_BATCH, 'cursor' => (string)min(10, $pp)];
            if ($pp > 10) return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => ''];
        } else {
            if (mb_strlen($q) > 100) throw new NsfwError('Suchtext zu lang.');
            $path = '/v1/pixiv/search';
            $qs = ['q' => nsfw_pixiv_query($q), 'type' => $rating === 'all' ? 'all' : ($r18 ? 'r18' : 'safe'), 'sort' => in_array($order, ['score', 'favs'], true) ? 'popular_d' : 'date_d',
                   'limit' => NSFW_PIXIV_BATCH, 'cursor' => (string)$pp];
        }
        [$code, $j] = nsfw_social_call('pixiv', $path, $qs, $adult);
        if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) throw new NsfwError(nsfw_pixiv_err($code, $j));
        $items = $j['items']; $next = (string)($j['cursor'] ?? ''); $note = mb_substr((string)($j['note'] ?? ''), 0, 200);
    }
    $posts = []; $seen = []; $hidden = 0; $other = 0; $notes = $note !== '' ? [$note] : [];
    for ($i = 0; ; $i++) {
        foreach ($items as $it) {
            if (!is_array($it) || isset($seen['i' . (string)($it['id'] ?? '')])) continue;   // rückt Neues nach, liefert Pixiv dasselbe Werk auf zwei Seiten
            $seen['i' . (string)($it['id'] ?? '')] = true;
            $p = nsfw_pixiv_post($it, $P, $blocked);
            if ($p === null) { if ($blocked) $hidden++; continue; }
            if (!nsfw_allowed($p, 'all')) { $hidden++; continue; }
            if (!nsfw_allowed($p, $rating)) { $other++; continue; }   // nur andere Stufe als „Inhalt“ – keine Sperrliste
            $posts[] = $p;
        }
        if (count($posts) >= NSFW_PIXIV_MIN || $i >= NSFW_PIXIV_REFILL || $path === '' || !preg_match('/^[0-9]{1,6}$/', $next)) break;
        [$code, $j] = nsfw_social_call('pixiv', $path, ['cursor' => $next] + $qs, $adult);
        if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) break;   // Nachladen ist nur eine Zugabe: bisherige Treffer behalten, Cursor bleibt für „mehr“
        $items = $j['items']; $next = (string)($j['cursor'] ?? '');
    }
    if ($other) $notes[] = $other . ($other === 1 ? ' Werk passt' : ' Werke passen') . ' nicht zur Auswahl „Inhalt“.';
    $next = preg_match('/^[0-9]{1,6}$/', $next) ? $next : '';
    return ['posts' => $posts, 'more' => $next !== '', 'hidden' => $hidden, 'notes' => $notes, 'cursor' => $next];
}

/** Alle Seiten eines mehrseitigen Werks (Lightbox) → ['media' => [...] über den Bild-Proxy] */
function nsfw_pixiv_pages(string $id): array {
    if (!preg_match('/^[0-9]{1,12}$/', $id)) throw new NsfwError('Ungültige Pixiv-Nummer.');
    if (!nsfw_social_on('pixiv')) throw new NsfwError('Unbekannte Bilder-Quelle.');
    [$code, $j] = nsfw_social_call('pixiv', '/v1/pixiv/post/' . $id, [], true);
    if ($code !== 200 || empty($j['ok']) || !is_array($j['item'] ?? null)) throw new NsfwError(nsfw_pixiv_err($code, $j));
    $p = nsfw_pixiv_post($j['item'], nsfw_provider('pixiv'), $blocked);
    if ($p === null) throw new NsfwError($blocked ? 'Dieses Werk ist gesperrt.' : 'Pixiv hat keine Bilder geliefert.');
    return ['media' => nsfw_pixiv_proxied($p['media'])];
}

/** Medienliste → Adressen über den signierten Bild-Proxy (i.pximg.net lädt nur mit Referer von pixiv.net) */
function nsfw_pixiv_proxied(array $media): array {
    return array_map(function ($m) {
        $m['src'] = nsfw_proxy_url((string)$m['src']);
        $m['poster'] = (string)($m['poster'] ?? '') !== '' ? nsfw_proxy_url((string)$m['poster']) : '';
        return $m;
    }, $media);
}

/** Vorschläge für die Suche (nsfw_autocomplete) */
function nsfw_pixiv_autocomplete(string $term): array {
    if (!nsfw_social_on('pixiv') || nsfw_social_panic() || mb_strlen($term) < 2) return [];
    [$code, $j] = nsfw_social_call('pixiv', '/v1/pixiv/autocomplete', ['q' => mb_substr($term, 0, 60)], true, 8);
    if ($code !== 200 || empty($j['ok'])) return [];
    $out = [];
    foreach ((array)($j['items'] ?? []) as $t) {
        $v = is_array($t) ? trim((string)($t['value'] ?? '')) : '';
        if ($v === '' || mb_strlen($v) > 60 || nsfw_pixiv_blocked([], [$v])) continue;
        $out[] = ['tag' => $v, 'count' => 0, 'cat' => 0];
    }
    return array_slice($out, 0, 12);
}

/** Dienst bereit: Besitzerin-Schlüssel vorhanden und Pixiv im Dienst eingeschaltet (mit Login) */
function nsfw_pixiv_ready(): bool {
    return sa_ready() && sa_cfg()['owner'] !== '' && nsfw_social_access('pixiv') === 'besitzerin';
}

/** Für die Seite (window.NS.pixiv) – nur aufrufen, wenn die Quelle für diese Person an ist (= Besitzerin) */
function nsfw_pixiv_view(): array {
    return ['ready' => nsfw_pixiv_ready(), 'hint' => NSFW_PIXIV_SETUP, 'notice' => NSFW_PIXIV_NOTICE];
}
