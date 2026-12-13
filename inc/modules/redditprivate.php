<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * „Reddit (privat)“ in Nexus Pulse – NUR für die Besitzerin der Webseite (page_is_site_owner()), alles serverseitig.
 * Die GhostSocial API (inc/modules/socialapi.php) wird mit dem Besitzerin-Schlüssel (Recht `grauzone`) gefragt; der Schlüssel erreicht nie den Browser.
 * Wege des Dienstes: /v1/reddit/bulk (Liste), /single (zufälliger Beitrag je channel=web-owner), /autocomplete (Subreddit-Vorschläge) – docs/social-api.md 4.3a.
 * 18+: nur mit Verified 18+ und NSFW an (nx_nsfw_allowed über das Nexus-Konto) und ohne Not-Aus der Seite (botlink_nsfw_on); sonst immer nsfw=0.
 * Alle anderen Besucher: 404, nichts im Menü, nichts im HTML (rp_visible()).
 */
require_once __DIR__ . '/socialapi.php';

/** Sichtbar/erreichbar nur für die Besitzerin (Test-Haken: $GLOBALS['__rp_owner']) */
function rp_visible(): bool {
    if (isset($GLOBALS['__rp_owner'])) return (bool)$GLOBALS['__rp_owner'];
    return function_exists('page_is_site_owner') && page_is_site_owner();
}

/** 18+ erlaubt? Verified 18+ und NSFW an (Nexus-Konto) und kein Not-Aus – das bestehende Tor, hier nur abgefragt (Test-Haken: $GLOBALS['__rp_nsfw']) */
function rp_nsfw_ok(int $uid): bool {
    if (isset($GLOBALS['__rp_nsfw'])) return (bool)$GLOBALS['__rp_nsfw'];
    try {
        if (!function_exists('botlink_nsfw_on')) require_once __DIR__ . '/botlink.php';
        if (!botlink_nsfw_on()) return false;
        require_once __DIR__ . '/nexusweb.php';
        return !empty(nxweb_who($uid)['_nsfw']);
    } catch (Throwable $e) { return false; }
}

class RpError extends RuntimeException {}

/** Fehler des Dienstes → deutscher Text */
function rp_error_text(int $code, array $j): string {
    $c = (string)($j['error']['code'] ?? '');
    if ($code === 0) return 'Die GhostSocial API ist nicht erreichbar oder nicht eingerichtet (ghostnode socialapi install).';
    if ($code === 503 || $c === 'provider_not_configured') return 'Keine Quelle eingerichtet – ghostnode socialapi zugang (RedditAPIs, reddit-direkt oder offizieller Zugang).';
    if ($code === 429 || $c === 'budget_exhausted' || $c === 'rate_limited') return 'Das Tageskontingent ist aufgebraucht oder die Quelle bremst gerade – später noch einmal versuchen.';
    if ($code === 403) return $c === 'grauzone_only' ? 'Dieser Zugang darf die Grauzonen-Quelle nicht nutzen.' : 'Der Dienst verweigert den Zugriff (403).';
    if ($code === 404) return 'Subreddit nicht gefunden (oder privat).';
    if ($code === 400) return 'Eingabe ungültig.';
    return 'Der Dienst meldet einen Fehler (' . $code . ').';
}

function rp_sub(string $s): string {
    $s = preg_replace('#^(?:https?://(?:www\.|old\.)?reddit\.com)?/?r/#i', '', trim($s));
    if (!preg_match('/^[A-Za-z0-9_]{2,21}$/', (string)$s)) throw new RpError('Bitte einen gültigen Subreddit-Namen angeben (2–21 Zeichen, Buchstaben, Zahlen, _).');
    return (string)$s;
}
function rp_sort(string $s): string { $s = strtolower($s); $s = ['neu' => 'new', 'beliebt' => 'hot'][$s] ?? $s; return in_array($s, ['new', 'hot', 'top'], true) ? $s : 'hot'; }

/** Ein Beitrag aus der Antwort des Dienstes, bereinigt für den Browser (nur https, gekürzt) */
function rp_post(array $p): ?array {
    $https = fn($u) => preg_match('#^https://[^\s"<>]{4,600}$#', (string)$u) ? (string)$u : '';
    $url = $https($p['url'] ?? '');
    if (!preg_match('#^https://(?:www\.|old\.)?reddit\.com/r/[A-Za-z0-9_]+/comments/#', $url)) return null;
    $media = [];
    foreach (array_slice((array)($p['media'] ?? []), 0, 12) as $m) {
        if (!is_array($m) || !in_array($m['type'] ?? '', ['image', 'gif', 'video', 'link'], true)) continue;
        $u = $https($m['url'] ?? ''); $pv = $https($m['preview'] ?? '');
        if ($u === '' && $pv === '') continue;
        $media[] = ['type' => $m['type'], 'url' => $u, 'preview' => $pv];
    }
    return ['id' => preg_replace('/[^a-z0-9_:]/i', '', (string)($p['id'] ?? '')), 'title' => mb_substr((string)($p['title'] ?? ''), 0, 300), 'url' => $url,
        'author' => mb_substr((string)($p['author']['handle'] ?? ''), 0, 60), 'text' => mb_substr(trim((string)($p['description'] ?? '')), 0, 500),
        'score' => isset($p['statistics']['likes']) ? (int)$p['statistics']['likes'] : null, 'comments' => isset($p['statistics']['comments']) ? (int)$p['statistics']['comments'] : null,
        'ts' => (int)(strtotime((string)($p['created_at'] ?? '')) ?: 0), 'nsfw' => !empty($p['nsfw']), 'media' => $media];
}

/** Aufruf mit dem Besitzerin-Schlüssel; wirft RpError mit deutschem Text */
function rp_call(string $path, array $q): array {
    [$code, $j] = sa_call($path, $q, ['owner' => true, 'timeout' => 20]);
    if ($code !== 200 || empty($j['ok'])) throw new RpError(rp_error_text($code, $j));
    return $j;
}

/** Aktionen rp_auto | rp_list | rp_random → Antwortfeld; $uid = Webseiten-Benutzer (für die 18+-Prüfung). Nicht-Besitzerin: RpError('404'). */
function rp_action(int $uid, string $act, array $in): array {
    if (!rp_visible()) throw new RpError('404');
    $nsfw = rp_nsfw_ok($uid) ? 1 : 0;
    if ($act === 'rp_auto') {
        $q = trim((string)($in['q'] ?? ''));
        if (mb_strlen($q) < 2) return ['items' => [], 'nsfw' => (bool)$nsfw];
        $j = rp_call('/v1/reddit/autocomplete', ['q' => mb_substr($q, 0, 40), 'nsfw' => $nsfw]);
        $o = [];
        foreach (array_slice((array)($j['items'] ?? []), 0, 10) as $s) {
            if (!is_array($s) || !preg_match('/^[A-Za-z0-9_]{2,21}$/', (string)($s['value'] ?? ''))) continue;
            if (!$nsfw && !empty($s['nsfw'])) continue;
            $o[] = ['value' => $s['value'], 'label' => mb_substr((string)($s['label'] ?? $s['value']), 0, 80), 'nsfw' => !empty($s['nsfw']), 'followers' => isset($s['followers']) ? (int)$s['followers'] : null];
        }
        return ['items' => $o, 'nsfw' => (bool)$nsfw];
    }
    if ($act !== 'rp_list' && $act !== 'rp_random') throw new RpError('Unbekannte Aktion.');
    $sub = rp_sub((string)($in['sub'] ?? '')); $sort = rp_sort((string)($in['sort'] ?? 'hot'));
    $q = ['nsfw' => $nsfw];
    if ($sort === 'top') $q['t'] = in_array((string)($in['t'] ?? ''), ['day', 'week', 'month', 'year', 'all'], true) ? (string)$in['t'] : 'week';
    if ($act === 'rp_list') {
        $j = rp_call('/v1/reddit/bulk/' . rawurlencode($sub) . '/' . $sort, $q + ['limit' => 30]);
        $items = array_values(array_filter(array_map(fn($p) => is_array($p) ? rp_post($p) : null, (array)($j['items'] ?? []))));
        if (!$nsfw) $items = array_values(array_filter($items, fn($p) => !$p['nsfw']));   // doppelt gesichert
        return ['items' => array_slice($items, 0, 30), 'nsfw' => (bool)$nsfw, 'sub' => $sub, 'sort' => $sort];
    }
    $j = rp_call('/v1/reddit/single/' . rawurlencode($sub) . '/' . $sort, $q + ['channel' => 'web-owner']);
    $p = is_array($j['item'] ?? null) ? rp_post($j['item']) : null;
    if ($p && !$nsfw && $p['nsfw']) $p = null;
    return ['item' => $p, 'cycle_reset' => !empty($j['cycle_reset']), 'nsfw' => (bool)$nsfw, 'sub' => $sub, 'sort' => $sort];
}
