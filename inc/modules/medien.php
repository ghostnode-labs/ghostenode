<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien (medien.php, Besitzerin 2026-12-07) – eigene Umsetzung. Die frühere 18+-Galerie ist jetzt eine allgemeine Medien-Seite mit
 * Schalter SFW / NSFW. Hier liegen die Tore, der Modus je Konto und die serverseitige SFW-Absicherung.
 *
 * Tore (bei JEDER Anfrage serverseitig, nie nur im Browser):
 *  - NSFW-Modus nur, wenn JETZT alles erfüllt ist: angemeldet, Recht nsfw.browse, Verified 18+ (botsso_verified18), Panik aus
 *    (nx_panic_on), einmalige Altersbestätigung (nsfw_age_<uid>) UND gespeicherter Modus „nsfw“ (media_mode_<uid>, Standard „sfw“).
 *    Fehlt eins davon, gilt SFW – der gespeicherte Modus wird dann ignoriert (Panik schaltet sofort um).
 *  - Gäste und Konten ohne diese Tore: nur SFW, kein Schalter, kein Hinweis auf einen 18+-Modus.
 *  - media.browse: Favoriten, gespeicherte Suchen (Zusatzfunktionen für Angemeldete). Stöbern im SFW-Modus geht auch ohne Anmeldung.
 *
 * SFW-Absicherung: nur die Quellen aus MEDIEN_SFW_SOURCES, angefragt mit der strengsten jugendfreien Stufe der Quelle (nsfw_search
 * mit „general“), danach JEDER Beitrag noch einmal geprüft (medien_sfw_ok): Rohbewertung der Quelle („rr“) muss genau ein erlaubter
 * Wert sein – fehlt sie, wird verworfen; alle Bild-/Video-Adressen nur von festen SFW-Rechnern; feste Sperrliste + Blacklist.
 * SFW-Beiträge tragen eine Server-Signatur (sig), Favoriten im SFW-Modus nimmt der Server nur mit gültiger Signatur an. Der Bild-Proxy
 * nimmt im SFW-Modus nur SFW-signierte Adressen (nsfw_proxy_sig(…, true)) von SFW-Rechnern an.
 */
require_once __DIR__ . '/nsfw.php';
require_once __DIR__ . '/medien_video.php';   // optionale Video-Quellen YouTube/Twitch (US-Anbieter, Vorgabe aus)
require_once __DIR__ . '/quellbild.php';      // eigenes Bild je Quelle
require_once __DIR__ . '/medien_sfav.php';    // favorisierte Suchen und Begriffe (beide Ansichten)

/**
 * SFW-Quellen: id => [Name, Symbol, Hinweis, erlaubte Rohbewertungen (rr)]. Nicht dabei (lassen sich nicht sicher als SFW filtern):
 * Rule34, Yande.re, Konachan.com, e621 (dafür e926), Iwara, RedGIFs, Pixiv.
 */
const MEDIEN_SFW_SOURCES = [
    'e926'        => ['e926', '🐾', 'Furry-Kunst – nur als sicher bewertete Bilder', ['s']],
    'danbooru'    => ['Danbooru', '🎨', 'Anime-Kunst, nur Bewertung „general“; ohne Konto höchstens 2 Tags je Suche', ['g']],
    'gelbooru'    => ['Gelbooru', '📚', 'Anime-Kunst, nur Bewertung „general“', ['general']],
    'konachannet' => ['Konachan.net', '🌌', 'Anime-Wallpaper, nur sichere Bilder', ['s']],
    'waifuim'     => ['waifu.im', '💮', 'Zufallsbilder nach Kategorie', ['sfw']],
    'waifupics'   => ['waifu.pics', '💕', 'Zufallsbilder und Reaktions-GIFs nach Kategorie', ['sfw']],
    'reddit'      => ['Reddit', '👽', 'Deine Subreddits – nur Beiträge ohne Warnkennzeichen', ['sfw']],
    'x'           => ['X', '𝕏', 'Deine X-Konten und Hashtags – nur Beiträge ohne Warnhinweis', ['sfw']],
];
/** Kategorien der Zufallsquellen im SFW-Modus (ohne Grenzfälle) */
const MEDIEN_SFW_CATS = [
    'waifuim'   => ['waifu', 'maid', 'uniform', 'selfies', 'marin-kitagawa', 'raiden-shogun', 'mori-calliope'],
    'waifupics' => ['waifu', 'neko', 'shinobu', 'megumin', 'hug', 'cuddle', 'pat', 'smile', 'wave', 'highfive', 'happy', 'wink', 'dance', 'awoo', 'smug', 'nom', 'poke', 'cry', 'blush'],
];
/** Rechner, von denen im SFW-Modus Bilder/Videos kommen dürfen: Domain samt Unterdomains … */
const MEDIEN_SFW_HOST_SUFFIX = ['e926.net', 'donmai.us', 'gelbooru.com', 'konachan.net', 'waifu.im', 'waifu.pics'];
/** … und genau diese Rechner (e926 liefert Dateien teils vom gemeinsamen e621-Speicher; Reddit/X: Bilder + Videos) */
const MEDIEN_SFW_HOST_EXACT = ['static1.e621.net', 'i.redd.it', 'preview.redd.it', 'external-preview.redd.it', 'v.redd.it', 'i.imgur.com', 'pbs.twimg.com', 'video.twimg.com'];
/** Rate-Limit je IP und Minute (nw_rate_over): Gäste / Angemeldete */
const MEDIEN_RATE = ['search' => [30, 120], 'img' => [240, 1200], 'yt' => [30, 120]];

// ---------------------------------------------------------------- Tore & Modus

/** Darf diese Person JETZT in den NSFW-Modus? (Recht nsfw.browse + Verified 18+ + Panik aus) – ohne Altersbestätigung/gespeicherten Modus */
function medien_nsfw_allowed(?array $u): bool {
    if ($u === null || empty($u['id'])) return false;
    require_once __DIR__ . '/nexusacct.php';
    if (nx_panic_on()) return false;
    if (!in_array('nsfw.browse', (array)($u['permissions'] ?? []), true)) return false;
    require_once __DIR__ . '/botsso.php';
    return botsso_verified18($u);
}

/** gespeicherter Modus eines Kontos ('sfw' | 'nsfw'), Standard SFW */
function medien_mode_stored(int $uid): string {
    return $uid > 0 && setting('media_mode_' . $uid, 'sfw') === 'nsfw' ? 'nsfw' : 'sfw';
}
function medien_mode_set(int $uid, string $mode): void {
    if ($uid <= 0) return;
    set_setting('media_mode_' . $uid, $mode === 'nsfw' ? 'nsfw' : 'sfw');
}

/**
 * Lage dieser Anfrage: uid, member (media.browse), nsfw_ok (Tore ohne Alter), age (bestätigt), mode (wirksam: 'sfw' | 'nsfw').
 * mode = 'nsfw' NUR, wenn nsfw_ok && age && gespeichert 'nsfw'.
 */
function medien_gate(?array $u): array {
    $uid = (int)($u['id'] ?? 0);
    $ok = medien_nsfw_allowed($u);
    $age = $uid > 0 && setting('nsfw_age_' . $uid, '') !== '';
    $G = ['uid' => $uid, 'member' => $uid > 0 && in_array('media.browse', (array)($u['permissions'] ?? []), true), 'nsfw_ok' => $ok, 'age' => $ok && $age,
            'mode' => $ok && $age && medien_mode_stored($uid) === 'nsfw' ? 'nsfw' : 'sfw'];
    // Besitzerin (2026-12-20): nur im NSFW-Modus (also mit allen Toren oben); „free“ = ihre Ansicht ohne Inhaltsfilter (Minderjährigenschutz bleibt)
    $G['owner'] = $G['mode'] === 'nsfw' && medien_is_owner($u);
    $G['free'] = $G['owner'] && !medien_owner_filter_on($uid);
    $G['cfg_admin'] = $G['mode'] === 'nsfw' && medien_nsfw_cfg_admin($u);
    return $G;
}

/**
 * Darf die Einstellungen der NSFW-Galerie ändern, die für ALLE gelten (Galerie-Blacklist, Bilder-Proxy, Standard-Quelle, API-Schlüssel der Anbieter)?
 * Nur die Besitzerin oder RootAdmin (roles_is_owner/roles_is_superuser: nie „Ansicht als Rolle“, GhostVPN-Wand gilt). Ein eigenes Recht dafür gibt es
 * (noch) nicht; „settings.nsfw“ ist der NSFW-Schalter für Besucher, „adult.moderate“ steht noch nicht im Code (Prüfung 2026-12-20).
 */
function medien_nsfw_cfg_admin(?array $u): bool {
    if ($u === null || empty($u['id']) || !empty($u['preview'])) return false;
    return roles_is_owner($u) || roles_is_superuser($u);
}

// ---------------------------------------------------------------- Besitzerin: Ansicht ohne Inhaltsfilter (2026-12-20)

/**
 * Echtes Konto der Besitzerin (acc18_is_owner: auth_account, aktiv, nie „Ansicht als Rolle“; RootAdmin allein reicht nie). Nur über die
 * Sitzung von medien.php – Bot, Web-API und App-Token laufen nie durch medien_gate(). Not-Aus: medien_nsfw_allowed() ist dann schon false.
 */
function medien_is_owner(?array $u): bool {
    if ($u === null || empty($u['id'])) return false;
    require_once __DIR__ . '/age18acc.php';
    return acc18_is_owner($u);
}
/** Filter der Besitzerin an? Standard: aus ('0'). Gespeichert je Konto (media_owner_filter_<uid>). */
function medien_owner_filter_on(int $uid): bool {
    return $uid > 0 && setting('media_owner_filter_' . $uid, '0') === '1';
}
function medien_owner_filter_set(int $uid, bool $on): void {
    if ($uid > 0) set_setting('media_owner_filter_' . $uid, $on ? '1' : '0');
}

/** Rate-Limit je IP (bestehende Bremse nw_rate_over: Datei je gehashter IP, je Minute, alte Dateien werden aufgeräumt) */
function medien_rate_over(string $kind, bool $guest): bool {
    require_once __DIR__ . '/nexuswarn.php';
    [$g, $m] = MEDIEN_RATE[$kind] ?? [30, 120];
    return nw_rate_over('medien-' . $kind . '|' . client_ip(), $guest ? $g : $m);
}

/**
 * Suche für Gäste, Ergebnis 5 Minuten gemerkt (schont die Quellen; für alle Gäste gleich, nur SFW, keine persönlichen Angaben). Der Suchbegriff
 * steht nur als Prüfsumme im Dateinamen. Quelle ausgeschaltet oder Sperrliste geändert = sofort wirksam (Teil des Schlüssels). Nie gemerkt:
 * Fehler, leere Ergebnisse, „zufällig“. Höchstens MEDIEN_GAST_MAX Dateien.
 */
const MEDIEN_GAST_TTL = 300;
const MEDIEN_GAST_MAX = 500;
function medien_gast_search(string $p, string $q, string $order, int $page, int $limit, string $cursor, ?callable $load = null): array {
    $src = medien_sfw_sources(0);
    if (!isset($src[$p])) throw new NsfwError('Unbekannte Quelle.');
    if (!mb_check_encoding($q . $cursor, 'UTF-8')) throw new NsfwError('Ungültige Suche.');
    // gleiche Bedeutung = gleicher Schlüssel (Grenzen wie in medien_sfw_search)
    $video = isset(MEDIEN_VIDEO_SOURCES[$p]);
    $order = !$video && in_array($order, ['new', 'score', 'favs', 'random'], true) ? $order : 'new';
    [$page, $limit, $cursor] = $video ? [min(2, max(1, $page)), 40, ''] : [max(1, min(50, $page)), max(1, min(40, $limit)), mb_substr($cursor, 0, 4000)];
    $q = trim((string)preg_replace('/\s+/u', ' ', $q));
    $load ??= fn() => medien_sfw_search(0, $p, $q, $order, $page, $limit, $cursor);
    if ($order === 'random' || isset(MEDIEN_SFW_CATS[$p])) return $load();   // Kategorie-Quellen liefern immer Zufallsbilder
    $stand = [nsfw_blacklist(), array_keys($src), !empty(nsfw_cfg()['proxy']), nsfw_proxy_secret()];
    $dir = DATA_DIR . '/cache/medien-gast';
    $f = $dir . '/' . hash('sha256', json_encode([$p, $q, $order, $page, $limit, $cursor, hash('sha256', serialize($stand))], JSON_THROW_ON_ERROR)) . '.json';
    if (is_file($f) && time() - (int)@filemtime($f) < MEDIEN_GAST_TTL && is_array($j = json_decode((string)@file_get_contents($f), true))) return $j;
    $r = $load();
    if (empty($r['posts'])) return $r;
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $files = glob($dir . '/*') ?: [];
    if (count($files) >= MEDIEN_GAST_MAX || random_int(1, 40) === 1) foreach ($files as $k => $old) if (time() - (int)@filemtime($old) > MEDIEN_GAST_TTL) { @unlink($old); unset($files[$k]); }
    if (count($files) >= MEDIEN_GAST_MAX) return $r;
    $tmp = $f . '.' . bin2hex(random_bytes(4));
    if (($s = json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false && @file_put_contents($tmp, $s) !== false) @rename($tmp, $f);
    return $r;
}

// ---------------------------------------------------------------- SFW-Prüfung

function medien_sfw_host_ok(string $host): bool {
    $host = strtolower(trim($host));
    if ($host === '' || !preg_match('/^[a-z0-9.-]+$/', $host)) return false;
    if (in_array($host, MEDIEN_SFW_HOST_EXACT, true)) return true;
    foreach (MEDIEN_VIDEO_THUMB_HOSTS as $vp => $hs) if (in_array($host, $hs, true) && medien_video_on($vp)) return true;   // Vorschaubilder YouTube/Twitch nur, wenn die Quelle an ist
    foreach (MEDIEN_SFW_HOST_SUFFIX as $h) if ($host === $h || substr($host, -strlen($h) - 1) === '.' . $h) return true;
    return false;
}
function medien_sfw_url_ok(string $u): bool {
    return strlen($u) <= 2000 && preg_match('#^https://#i', $u) === 1 && preg_match('/["\'<>\s\\\\]/', $u) === 0 && medien_sfw_host_ok((string)parse_url($u, PHP_URL_HOST));
}

/** Welche SFW-Quellen gibt es für diese Person? id => Ansicht (Name, Symbol, Hinweis, Kategorien) */
function medien_sfw_sources(int $uid): array {
    $out = [];
    foreach (MEDIEN_SFW_SOURCES as $id => [$name, $icon, $hint]) {
        if (!isset(NSFW_PROVIDERS[$id])) continue;
        if (in_array($id, NSFW_SOCIAL_SOURCES, true) && ($uid <= 0 || !nsfw_provider_on($id))) continue;   // Reddit/X: nur mit eigener Liste und wie bisher freigegeben
        if ($id === 'gelbooru' && nsfw_key('gelbooru')['key'] === '') continue;                              // ohne Schlüssel der Webseite geht Gelbooru nicht
        $out[$id] = ['name' => $name, 'icon' => $icon, 'hint' => $hint, 'cats' => MEDIEN_SFW_CATS[$id] ?? null, 'img' => quellbild_url($id)];
    }
    foreach (MEDIEN_VIDEO_SOURCES as $id => [$name, $icon, $hint]) {
        if (!medien_video_on($id)) continue;
        $out[$id] = ['name' => $name, 'icon' => $icon, 'hint' => $hint, 'cats' => null, 'us' => true, 'video' => true, 'list' => medien_video_list($id), 'img' => quellbild_url($id)];
    }
    return $out;
}

/** Ist dieser Beitrag sicher SFW? Rohbewertung muss ausdrücklich passen (fehlt ⇒ nein), alle Adressen nur von SFW-Rechnern. */
function medien_sfw_ok(array $p): bool {
    $vp = (string)($p['provider'] ?? '');
    if (isset(MEDIEN_VIDEO_SOURCES[$vp])) {   // YouTube/Twitch: nur wenn an, geprüfte ID, Vorschaubild vom festen Rechner, keine Medienliste
        if (!medien_video_on($vp) || ($p['rating'] ?? '') !== 's' || ($p['rr'] ?? null) !== 'sfw' || !empty($p['media']) || !empty($p['video'])) return false;
        if (!preg_match($vp === 'youtube' ? MEDIEN_YT_VID : MEDIEN_TW_LOGIN, (string)($p['id'] ?? '')) || !medien_video_title_ok((string)($p['title'] ?? ''))) return false;
        if (!medien_video_title_ok((string)(((array)($p['artists'] ?? []))[0] ?? '')) || ($vp === 'twitch' && !medien_video_title_ok((string)$p['id']))) return false;   // Kanal-/Streamer-Name
        foreach (['url', 'sample', 'preview'] as $k) if (!medien_video_thumb_ok($vp, (string)($p[$k] ?? ''))) return false;
        return ($p['page'] ?? '') === ($vp === 'youtube' ? 'https://www.youtube.com/watch?v=' : 'https://www.twitch.tv/') . $p['id'];
    }
    $src = MEDIEN_SFW_SOURCES[$vp] ?? null;
    if ($src === null || ($p['rating'] ?? '') !== 's') return false;
    if (!is_string($p['rr'] ?? null) || !in_array($p['rr'], $src[3], true)) return false;
    if (!is_array($p['tags'] ?? null) || !nsfw_allowed($p, 'safe')) return false;
    if (!empty($p['rg'])) return false;   // RedGIFs-Link in einem Reddit-Beitrag
    foreach (['url', 'sample', 'preview'] as $k) if (!medien_sfw_url_ok((string)($p[$k] ?? ''))) return false;
    foreach ((array)($p['media'] ?? []) as $m) {
        if (!is_array($m)) return false;
        foreach (['src', 'poster', 'sd', 'hls'] as $k) if (($m[$k] ?? '') !== '' && !medien_sfw_url_ok((string)$m[$k])) return false;
    }
    return true;
}

/** Server-Signatur eines SFW-Beitrags (über die Felder, die angezeigt/geladen werden) */
function medien_sfw_sig(array $p): string {
    $media = array_map(fn($m) => is_array($m) ? [(string)($m['t'] ?? ''), (string)($m['src'] ?? ''), (string)($m['poster'] ?? ''), (string)($m['sd'] ?? ''), (string)($m['hls'] ?? '')] : [], array_values((array)($p['media'] ?? [])));
    $c = json_encode([(string)($p['provider'] ?? ''), (string)($p['id'] ?? ''), (string)($p['url'] ?? ''), (string)($p['sample'] ?? ''), (string)($p['preview'] ?? ''),
                      (string)($p['page'] ?? ''), (string)($p['rr'] ?? ''), (string)($p['rating'] ?? ''), $media], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!empty($p['unrated'])) $c .= '|unrated';   // „unbekannte Altersfreigabe“ ist mitsigniert: weder wegzulassen noch hinzuzufügen (ohne Merkmal: Signatur wie bisher)
    return substr(hash_hmac('sha256', 'medien-sfw-v1|' . $c, nsfw_proxy_secret()), 0, 32);
}

/** Antwort einer Quelle → nur geprüfte SFW-Beiträge (Ansicht mit SFW-Proxy-Adressen + Signatur) */
function medien_sfw_filter(array $posts, array $favKeys = []): array {
    $out = [];
    foreach ($posts as $p) {
        if (!is_array($p) || !medien_sfw_ok($p)) continue;
        unset($p['rg']);
        $p['sig'] = medien_sfw_sig($p);
        $v = nsfw_view($p, true);
        if (isset(MEDIEN_VIDEO_SOURCES[$p['provider']])) foreach (['preview', 'sample', 'url'] as $k) $v['v_' . $k] = $v['x_' . $k];   // YouTube/Twitch: Vorschau nur über den eigenen Server
        $out[] = $v + ['fav' => isset($favKeys[$p['key']])];
    }
    return $out;
}

/** Suche im SFW-Modus. → ['posts', 'more', 'hidden', 'notes', 'cursor'] */
function medien_sfw_search(int $uid, string $p, string $q, string $order, int $page, int $limit, string $cursor = '', array $favKeys = []): array {
    if (!isset(medien_sfw_sources($uid)[$p])) throw new NsfwError('Unbekannte Quelle.');
    if (isset(MEDIEN_SFW_CATS[$p])) {
        $q = trim($q) === '' ? MEDIEN_SFW_CATS[$p][0] : nsfw_norm_tag($q);
        if (!in_array($q, MEDIEN_SFW_CATS[$p], true)) throw new NsfwError('Diese Kategorie gibt es hier nicht. Möglich: ' . implode(', ', MEDIEN_SFW_CATS[$p]));
    }
    if (isset(MEDIEN_VIDEO_SOURCES[$p])) {
        if ($uid <= 0 && $p === 'youtube' && trim($q) !== '' && !preg_match('/^(UC[A-Za-z0-9_-]{22}|@[A-Za-z0-9._-]{3,30})$/', trim($q))) throw new NsfwError('Die freie YouTube-Suche gibt es angemeldet (Tageskontingent) – ohne Anmeldung: empfohlene Kanäle oder @kanal.');
        $raw = $page > 1 ? [] : medien_video_search($p, $q, $uid);
        $posts = medien_sfw_filter($raw, $favKeys);
        return ['posts' => $posts, 'more' => false, 'hidden' => count($raw) - count($posts), 'notes' => [], 'cursor' => ''];
    }
    $order = in_array($order, ['new', 'score', 'favs', 'random'], true) ? $order : 'new';
    $r = nsfw_search($p, $q, 'general', $order, max(1, min(50, $page)), max(1, min(40, $limit)), mb_substr($cursor, 0, 4000), '');
    $posts = medien_sfw_filter($r['posts'], $favKeys);
    return ['posts' => $posts, 'more' => (bool)$r['more'], 'hidden' => (int)$r['hidden'] + count($r['posts']) - count($posts), 'notes' => array_values(array_map('strval', (array)($r['notes'] ?? []))),
            'cursor' => (string)($r['cursor'] ?? '')];
}

/** Beitrag aus dem Browser im SFW-Modus: nur mit gültiger Server-Signatur und bestandener SFW-Prüfung */
function medien_sfw_post_from_input(string $json): array {
    $raw = json_decode($json, true);
    if (!is_array($raw) || !is_string($raw['sig'] ?? null) || !hash_equals(medien_sfw_sig($raw), $raw['sig'])) throw new NsfwError('Ungültiger Beitrag.');
    $vp = (string)($raw['provider'] ?? '');
    if (!isset(MEDIEN_SFW_SOURCES[$vp]) && !isset(MEDIEN_VIDEO_SOURCES[$vp])) throw new NsfwError('Ungültiger Beitrag.');
    if (isset(MEDIEN_VIDEO_SOURCES[$vp])) {
        $p = medien_video_post_from_input($raw);
        if (!empty($raw['unrated'])) $p['unrated'] = true;   // nur aus gültig signierten Eingaben (oben geprüft)
        if (!medien_sfw_ok($p)) throw new NsfwError('Ungültiger Beitrag.');
        return ['mode' => 'sfw', 'sig' => medien_sfw_sig($p)] + $p;
    }
    $p = nsfw_post_from_input($json);
    $p['rr'] = (string)($raw['rr'] ?? '');
    $p['rating'] = (string)($raw['rating'] ?? '');
    if (!medien_sfw_ok($p)) throw new NsfwError('Ungültiger Beitrag.');
    $p['mode'] = 'sfw';
    $p['sig'] = medien_sfw_sig($p);
    return $p;
}

// ---------------------------------------------------------------- Favoriten & gespeicherte Suchen je Modus

/** Modus eines gespeicherten Eintrags – Bestand ohne Angabe zählt als NSFW (nie im SFW-Modus) */
function medien_entry_mode(array $e): string { return ($e['mode'] ?? '') === 'sfw' ? 'sfw' : 'nsfw'; }

/** Einträge mit unbekannter Altersfreigabe („unrated“): nur für das echte Besitzerinnen-Konto (yt_unknown_ok) – ohne Konto-Angabe nie */
function medien_unrated_ok(?array $me): bool {
    if ($me === null) return false;
    require_once __DIR__ . '/medien_yt.php';
    return yt_unknown_ok($me);
}
/** SFW-Favoriten: nur Einträge mit Modus SFW, die die Prüfung (Signatur + SFW) jetzt noch bestehen; „unrated“ nur mit $me = Besitzerin */
function medien_sfw_favs(int $uid, ?array $me = null): array {
    $out = [];
    foreach (nsfw_favs($uid) as $f) {
        if (!is_array($f) || medien_entry_mode($f) !== 'sfw' || !is_string($f['sig'] ?? null) || !hash_equals(medien_sfw_sig($f), $f['sig']) || !medien_sfw_ok($f)) continue;
        if (in_array($f['provider'], NSFW_SOCIAL_SOURCES, true) && !nsfw_provider_on($f['provider'])) continue;
        if (!empty($f['unrated']) && !((int)($me['id'] ?? 0) === $uid && medien_unrated_ok($me))) continue;
        $out[] = $f;
    }
    return $out;
}
function medien_sfw_fav_toggle(int $uid, array $p, ?array $me = null): bool {
    $l = nsfw_favs($uid);
    $had = false;
    foreach ($l as $i => $f) if (is_array($f) && ($f['key'] ?? '') === $p['key'] && medien_entry_mode($f) === 'sfw') { unset($l[$i]); $had = true; }
    if (!$had && !empty($p['unrated']) && !((int)($me['id'] ?? 0) === $uid && medien_unrated_ok($me))) throw new NsfwError('Dieser Beitrag ist gesperrt.');   // auch bei fremdem JSON
    if (!$had) array_unshift($l, $p + ['added' => time()]);
    nsfw_favs_save($uid, array_values($l));
    return !$had;
}
function medien_sfw_saved(int $uid): array {
    return array_values(array_filter(nsfw_saved($uid), fn($s) => is_array($s) && medien_entry_mode($s) === 'sfw' && (isset(MEDIEN_SFW_SOURCES[$s['provider'] ?? '']) || isset(MEDIEN_VIDEO_SOURCES[$s['provider'] ?? '']))));
}
function medien_sfw_saved_add(int $uid, string $provider, string $q, string $name, string $order): array {
    if ((!isset(MEDIEN_SFW_SOURCES[$provider]) && !isset(MEDIEN_VIDEO_SOURCES[$provider])) || in_array($provider, NSFW_SOCIAL_SOURCES, true)) throw new NsfwError('Diese Quelle lässt sich nicht als gespeicherte Suche ablegen.');
    $raw = $q;
    $q = isset(MEDIEN_VIDEO_SOURCES[$provider]) ? mb_substr(trim($q), 0, 100) : implode(' ', nsfw_parse_tags($q));
    $item = ['id' => bin2hex(random_bytes(5)), 'name' => msf_name($name, $q, $raw), 'provider' => $provider, 'q' => $q, 'rating' => 'safe',
             'order' => in_array($order, ['new', 'score', 'favs', 'random'], true) ? $order : 'new', 'mode' => 'sfw'];
    $l = nsfw_saved($uid);
    array_unshift($l, $item);
    nsfw_saved_save($uid, $l);
    return medien_sfw_saved($uid);
}
function medien_sfw_saved_delete(int $uid, string $id): array {
    nsfw_saved_save($uid, array_values(array_filter(nsfw_saved($uid), fn($s) => !(is_array($s) && ($s['id'] ?? '') === $id && medien_entry_mode($s) === 'sfw'))));
    return medien_sfw_saved($uid);
}

// ---------------------------------------------------------------- CSP

/** CSP der Seite: SFW ⇒ Bilder/Videos nur von den SFW-Rechnern; NSFW ⇒ wie die bisherige Galerie (media-src genau erlaubte Rechner) */
function medien_csp(string $mode): string {
    if ($mode === 'nsfw') {
        $mh = ["'self'", 'blob:'];
        foreach (['e621.net', 'e926.net', 'donmai.us', 'gelbooru.com', 'rule34.xxx', 'iwara.tv'] as $h) { $mh[] = 'https://' . $h; $mh[] = 'https://*.' . $h; }
        require_once __DIR__ . '/nsfwsocial.php';
        foreach (nsfw_social_media_hosts() as $h) $mh[] = 'https://' . $h;
        return WEBSEC_CSP_BASE . '; media-src ' . implode(' ', array_unique($mh));
    }
    $h = [];
    foreach (MEDIEN_SFW_HOST_SUFFIX as $x) { $h[] = 'https://' . $x; $h[] = 'https://*.' . $x; }
    foreach (MEDIEN_SFW_HOST_EXACT as $x) $h[] = 'https://' . $x;
    $hs = implode(' ', $h);
    $fr = [];   // Einbettungen (Zwei-Klick) nur von genau diesen Rechnern und nur, wenn die Quelle an ist – sonst gar keine Rahmen
    foreach (MEDIEN_VIDEO_FRAME as $vp => $fh) if (medien_video_on($vp)) $fr[] = $fh;
    return WEBSEC_CSP_BASE . "; img-src 'self' data: blob: " . $hs . "; media-src 'self' blob: " . $hs . '; frame-src ' . ($fr ? implode(' ', $fr) : "'none'");
}

// ---------------------------------------------------------------- Schalter

/**
 * Schalter SFW / NSFW – NUR für Personen, die JETZT alle Tore erfüllen (sonst leer: kein Schalter, kein Hinweis). Ein echtes Formular
 * (GET medien.php?modus=…) mit role="switch": geht mit Tastatur (Enter/Leertaste), ohne Skript, Fokus sichtbar, Trefferfläche ≥ 44px.
 */
function medien_switch_html(array $G): string {
    if (empty($G['nsfw_ok'])) return '';
    $on = ($G['mode'] ?? 'sfw') === 'nsfw';
    return '<form class="md-mode" method="get" action="medien.php"><input type="hidden" name="modus" value="' . ($on ? 'sfw' : 'nsfw') . '">'
        . '<button type="submit" class="md-switch" role="switch" aria-checked="' . ($on ? 'true' : 'false') . '" aria-label="NSFW-Modus" title="' . ($on ? 'Zurück zu SFW' : 'Zu NSFW wechseln') . '">'
        . '<span class="md-sw-opt' . ($on ? '' : ' on') . '" aria-hidden="true">SFW</span><span class="md-sw-opt' . ($on ? ' on' : '') . '" aria-hidden="true">NSFW</span></button></form>';
}

// ---------------------------------------------------------------- Seitenleisten (beide Modi, assets/css/medien-leisten.css)

/**
 * Linke Leiste: Schalter SFW/NSFW, Bereiche (data-tab, Logik in medien.js / nsfw.js) und die Quellen, die der Server dieser Person ohnehin liefert.
 * $tabs = [id => Name]; $quellen = [id => ['name' => …, 'needs_key' => bool]]; $navId = id der Bereichs-Leiste.
 */
function medien_leiste_links(string $switch, string $navId, array $tabs, array $quellen): string {
    $h = '<aside class="mdl-left hs-side" aria-label="Bereiche und Quellen">' . ($switch !== '' ? '<div class="mdl-switch">' . $switch . '</div>' : '')
        . '<button type="button" class="hs-side-toggle mdl-toggle" data-for="left" aria-expanded="false" aria-controls="mdlLeft"><b>Bereiche &amp; Quellen</b></button>'
        . '<div class="mdl-body" id="mdlLeft"><nav class="hs-tabs" id="' . e($navId) . '" aria-label="Bereiche">';
    foreach ($tabs as $id => $name) $h .= '<button type="button" data-tab="' . e($id) . '"' . ($id === 'start' ? ' class="on" aria-pressed="true"' : ' aria-pressed="false"') . '>' . e($name) . '</button>';
    $h .= '</nav><div class="hs-sgroup mdl-src"><div class="hs-shead" id="mdlSrcT">Quellen</div><nav class="hs-tabs" aria-labelledby="mdlSrcT">';
    foreach ($quellen as $id => $q) $h .= '<button type="button" data-quelle="' . e((string)$id) . '">' . quellbild((string)$id, 22) . '<b data-no-i18n>' . e($q['name']) . '</b>'
        . (!empty($q['needs_key']) ? '<small>Schlüssel nötig</small>' : '') . '</button>';
    return $h . '</nav></div></div></aside>';
}

/** Rechte Leiste (Download und Werkzeuge). Ohne Inhalt: '' – dann gibt es keine Leiste. */
/**
 * Gemeinsamer Kasten „Auswahl“ der rechten Leiste – Inhalt nur mit mindestens einer erlaubten Aktion ($laden, $senden). $video: fertiger Kasten
 * eines weiteren Werkzeugs, kommt eingeklappt mit hinein (ohne Auswahl bleibt er, wie er ist). Inhalt füllt assets/js/medien-auswahl.js.
 */
function medien_auswahl_html(bool $laden, bool $senden, string $video = ''): string {
    if (!$laden && !$senden) return $video;
    $was = $laden && $senden ? 'herunterladen oder senden' : ($laden ? 'herunterladen' : 'senden');
    return '<section class="mdl-box mdw-box" id="mdwBox" aria-labelledby="mdwT" data-leer="Hak Bilder an, dann kannst du sie ' . $was . '.">'
        . '<h2 id="mdwT">' . ($senden ? 'Auswahl &amp; Senden' : 'Auswahl &amp; Download') . '</h2><div id="mdwKopf"></div><div id="mdwAktionen"></div>'
        . '<p class="mdw-msg" id="mdwMsg" role="status" aria-live="polite"></p>'
        . '<div class="mdw-zuletzt" id="mdwZuletzt" hidden><h3>Letzte Aktionen</h3><div id="mdwStand"></div><ul id="mdwListe"></ul></div><div class="mdw-links" id="mdwLinks"></div>'
        . ($video !== '' ? '<details class="mdw-video"><summary>Video per Link laden</summary>' . $video . '</details>' : '') . '</section>';
}
/** Stylesheet und Skript dazu – vor den Skripten der Aktionen einbinden */
function medien_auswahl_assets(): string {
    return '<link rel="stylesheet" href="assets/css/medien-auswahl.css"><script src="assets/js/medien-auswahl.js"></script>';
}

function medien_leiste_rechts(string $titel, string $inhalt): string {
    if ($inhalt === '') return '';
    return '<aside class="mdl-right hs-side" aria-label="' . e($titel) . '"><button type="button" class="hs-side-toggle mdl-toggle" data-for="right" aria-expanded="false" aria-controls="mdlRight"><b>' . e($titel) . '</b></button>'
        . '<div class="mdl-body" id="mdlRight">' . $inhalt . '</div></aside>';
}
