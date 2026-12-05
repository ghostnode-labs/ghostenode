<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: Quelle „RedGIFs“ über die GhostNode Social API (Anbieter „redgifs“, server/socialapi/lib/providers/redgifs.js).
 * Offizielle API von RedGIFs mit vorläufigem Schlüssel – der Schlüssel bleibt im Dienst, nie im Browser.
 * Freigabe (inc/modules/nsfwsocial.php): Vorgabe „alle“ = jedes Konto, das durch das 18+-Tor der Galerie kommt; „besitzerin“ = nur du.
 * Nur 18+ (RedGIFs hat keine jugendfreien Inhalte). Not-Aus ⇒ nichts. Feste Sperrliste + Blacklist auf Beschreibung und Schlagwörter.
 * Abgespielt wird direkt von media.redgifs.com im Browser (ohne Referer – mit fremdem Referer lehnt das CDN ab), nie über diesen Server.
 * Suche: Text/Schlagwörter mit Sortierung (trending, top, top7, top28, latest), „@name“ = Beiträge eines Erstellers,
 * RedGIFs-Adresse oder „id:…“ = ein einzelnes GIF; Art: Videos/GIFs oder Bilder; Seiten über den Dienst.
 */
require_once __DIR__ . '/nsfwsocial.php';

const NSFW_REDGIFS_SORTS = ['trending' => '🔥 Trends', 'top' => '⭐ Top', 'top7' => 'Top Woche', 'top28' => 'Top Monat', 'latest' => '🆕 Neueste'];
const NSFW_REDGIFS_ORDER = ['new' => 'latest', 'score' => 'top', 'favs' => 'top28', 'random' => 'trending'];   // Sortierung der Galerie → RedGIFs
const NSFW_REDGIFS_DEFAULT_Q = 'furry';   // Start-Suche ohne Eingabe
const NSFW_REDGIFS_FURRY_TAGS = ['Furry', 'Yiff', 'Fursuit', 'Anthro', 'Furry Cosplay'];   // zuerst in der Tag-Auswahl
const NSFW_REDGIFS_SETUP = 'RedGIFs kommt über die GhostNode Social API. Auf dem Server als root: „ghostnode socialapi install“ und „ghostnode socialapi redgifs an“.';

function nsfw_redgifs_err(int $code, array $j): string { return nsfw_social_err('RedGIFs', $code, $j, NSFW_REDGIFS_SETUP); }

/** Suchtext gegen die feste Sperrliste (wie bei den Booru-Seiten: gesperrte Suchen gehen gar nicht erst raus) */
function nsfw_redgifs_query_ok(string $q): void {
    if (nsfw_social_blocked([str_replace('_', ' ', $q)], [], [], NSFW_HARD_BLACKLIST)) throw new NsfwError('Diese Suche ist gesperrt.');   // nur die harte Liste (siehe nsfw.php)
}

/** Beitrag der Social API → Galerie-Format; null = verwerfen ($blocked = true bei Sperrliste) */
function nsfw_redgifs_post(array $it, array $P, ?bool &$blocked = null): ?array {
    $blocked = false;
    $id = (string)($it['id'] ?? '');
    if (!preg_match('/^[a-z]{3,80}$/', $id)) return null;
    $media = nsfw_social_media('redgifs', (array)($it['media'] ?? []), 1);
    $m = $media[0] ?? null;
    if (!$m) return null;
    $thumb = $m['poster'] !== '' ? $m['poster'] : ($m['t'] === 'image' ? $m['src'] : '');
    if ($thumb === '' || !nsfw_social_img_ok('redgifs', $thumb)) return null;
    $tags = array_values(array_filter(array_map(fn($t) => nsfw_norm_tag((string)$t), (array)($it['tags'] ?? [])), 'strlen'));
    $desc = mb_substr(trim((string)($it['description'] ?? '')), 0, 300);
    $author = (string)($it['author']['handle'] ?? '');
    if (nsfw_social_blocked([$desc], array_merge($tags, [$author]), [], NSFW_HARD_BLACKLIST)) { $blocked = true; return null; }
    $img = $m['t'] === 'image' ? $m['src'] : $thumb;
    $post = nsfw_post('redgifs', $id, $img, $img, $thumb, $m['t'] === 'image' ? strtolower(pathinfo((string)parse_url($img, PHP_URL_PATH), PATHINFO_EXTENSION)) : 'mp4', (int)$m['w'], (int)$m['h'], 'e',
        (int)($it['statistics']['likes'] ?? 0), (int)($it['statistics']['views'] ?? 0), $tags, preg_match('/^[A-Za-z0-9_.-]{2,60}$/', $author) ? [$author] : [], [], $P, (string)($it['created_at'] ?? ''));
    $post['video'] = false;   // abgespielt über „media“ in der Lightbox
    $post['media'] = $media;
    $post['title'] = $desc;
    $post['duration'] = (int)($m['dur'] ?? 0);
    $post['page'] = 'https://www.redgifs.com/watch/' . $id;
    return $post;
}

/** Suche für nsfw_search() → ['posts', 'more', 'hidden', 'notes', 'cursor'] */
function nsfw_redgifs_search(array $P, string $q, string $rating, string $order, int $page, int $limit, string $kind = 'gifs'): array {
    if (!nsfw_social_on('redgifs')) throw new NsfwError('Unbekannte Bilder-Quelle.');
    if (nsfw_social_panic()) return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => []];
    if ($rating === 'safe') throw new NsfwError('RedGIFs hat keine jugendfreien Inhalte.');
    if (!nsfw_social_ready('redgifs')) throw new NsfwError(nsfw_social_owner() ? NSFW_REDGIFS_SETUP : 'RedGIFs ist gerade nicht erreichbar.');
    $q = trim($q);
    $sort = isset(NSFW_REDGIFS_SORTS[$order]) ? $order : (NSFW_REDGIFS_ORDER[$order] ?? 'trending');
    $kind = $kind === 'images' ? 'images' : 'gifs';
    $limit = max(1, min(80, $limit)); $page = max(1, min(1000, $page));
    if ($q === '') $q = NSFW_REDGIFS_DEFAULT_Q;   // Besitzerin 2026-12-05: ohne Suchbegriff Furry statt der allgemein beliebtesten Beiträge
    if ($sort === 'trending') $sort = 'top7';      // „trending“ liefert bei Suchen nur 1–2 Treffer (live geprüft 2026-12-05) → beliebt diese Woche
    $single = nsfw_redgifs_id_of($q) ?: (preg_match('/^id:([A-Za-z]{3,80})$/', $q, $mm) ? strtolower($mm[1]) : '');
    if ($single !== '') {
        if ($page > 1) return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => []];
        [$code, $j] = nsfw_social_call('redgifs', '/v1/redgifs/post/' . $single, [], true);
        if ($code !== 200 || empty($j['ok']) || !is_array($j['item'] ?? null)) throw new NsfwError(nsfw_redgifs_err($code, $j));
        $items = [$j['item']]; $cursor = '';
    } else {
        if (preg_match('/^@([A-Za-z0-9_.-]{2,60})$/', $q, $mm)) {
            $path = '/v1/redgifs/feed/' . rawurlencode($mm[1]);
            $qs = ['sort' => $sort === 'top' ? 'top' : 'latest', 'type' => $kind, 'limit' => $limit, 'cursor' => (string)$page];
        } else {
            if (mb_strlen($q) > 100) throw new NsfwError('Suchtext zu lang.');
            nsfw_redgifs_query_ok($q);
            $path = '/v1/redgifs/search';
            $qs = ['q' => $q, 'sort' => $sort, 'type' => $kind, 'limit' => $limit, 'cursor' => (string)$page];
        }
        [$code, $j] = nsfw_social_call('redgifs', $path, $qs, true);
        if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) throw new NsfwError(nsfw_redgifs_err($code, $j));
        $items = $j['items']; $cursor = (string)($j['cursor'] ?? '');
    }
    $posts = []; $hidden = 0;
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $p = nsfw_redgifs_post($it, $P, $blocked);
        if ($p === null) { if ($blocked) $hidden++; continue; }
        if (!nsfw_allowed($p, $rating)) { $hidden++; continue; }
        $posts[] = $p;
    }
    return ['posts' => $posts, 'more' => $cursor !== '', 'hidden' => $hidden, 'notes' => []];
}

/** Abspiel-Daten eines RedGIFs (auch für RedGIFs-Links in Reddit-Beiträgen): ['title', 'media' => [...], 'page'] */
function nsfw_redgifs_play(string $id): array {
    $id = strtolower($id);
    if (!preg_match('/^[a-z]{3,80}$/', $id)) throw new NsfwError('Ungültige RedGIFs-ID.');
    if (!nsfw_social_on('redgifs')) throw new NsfwError('RedGIFs ist für dich gerade nicht freigegeben – „Auf RedGIFs öffnen“ geht immer.');
    [$code, $j] = nsfw_social_call('redgifs', '/v1/redgifs/post/' . $id, [], true);
    if ($code !== 200 || empty($j['ok']) || !is_array($j['item'] ?? null)) throw new NsfwError(nsfw_redgifs_err($code, $j));
    $p = nsfw_redgifs_post($j['item'], nsfw_provider('redgifs'), $blocked);
    if ($p === null) throw new NsfwError($blocked ? 'Dieser Beitrag ist gesperrt.' : 'RedGIFs hat keine abspielbare Datei geliefert.');
    return ['title' => $p['title'], 'media' => $p['media'], 'page' => $p['page']];
}

/** Beliebte Schlagwörter (für die Auswahl über der Suche), Sperrliste angewandt */
function nsfw_redgifs_tags(int $n = 40): array {
    if (!nsfw_social_on('redgifs') || nsfw_social_panic()) return [];
    [$code, $j] = nsfw_social_call('redgifs', '/v1/redgifs/tags', ['limit' => 200], true, 10);
    if ($code !== 200 || empty($j['ok'])) return [];
    $out = array_map(fn($t) => ['tag' => $t, 'count' => 0], NSFW_REDGIFS_FURRY_TAGS);   // Furry zuerst (Besitzerin 2026-12-05)
    $seen = array_flip(array_map('mb_strtolower', NSFW_REDGIFS_FURRY_TAGS));
    foreach ((array)($j['items'] ?? []) as $t) {
        $v = is_array($t) ? trim((string)($t['value'] ?? '')) : '';
        if ($v === '' || mb_strlen($v) > 40 || nsfw_social_blocked([], [$v], [], NSFW_HARD_BLACKLIST)) continue;
        if (isset($seen[mb_strtolower($v)])) { foreach ($out as &$o) if (mb_strtolower($o['tag']) === mb_strtolower($v)) $o['count'] = (int)($t['followers'] ?? 0); unset($o); continue; }
        $out[] = ['tag' => $v, 'count' => (int)($t['followers'] ?? 0)];
        if (count($out) >= $n) break;
    }
    return $out;
}

/** Vorschläge für die Suche (nsfw_autocomplete) */
function nsfw_redgifs_autocomplete(string $term): array {
    if (!nsfw_social_on('redgifs') || nsfw_social_panic() || mb_strlen($term) < 2) return [];
    [$code, $j] = nsfw_social_call('redgifs', '/v1/redgifs/autocomplete', ['q' => mb_substr($term, 0, 60)], true, 8);
    if ($code !== 200 || empty($j['ok'])) return [];
    $out = [];
    foreach ((array)($j['items'] ?? []) as $t) {
        $v = is_array($t) ? trim((string)($t['value'] ?? '')) : '';
        if ($v !== '' && !nsfw_social_blocked([], [$v], [], NSFW_HARD_BLACKLIST)) $out[] = ['tag' => $v, 'count' => (int)($t['followers'] ?? 0), 'cat' => 0];
    }
    return array_slice($out, 0, 12);
}

/** Für die Seite (window.NS.redgifs) */
function nsfw_redgifs_view(): array {
    $owner = nsfw_social_owner();
    return ['ready' => nsfw_social_ready('redgifs'), 'hint' => $owner ? NSFW_REDGIFS_SETUP : 'RedGIFs ist gerade nicht erreichbar.', 'sorts' => NSFW_REDGIFS_SORTS, 'owner' => $owner];
}
