<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien: optionale Video-Quellen YouTube (Google) und Twitch (Amazon) – eigene Umsetzung (Besitzerin 2026-12-07).
 * CLOUD-Act-Regel (CLAUDE.md): beides sind US-Anbieter → nur optional, Vorgabe AUS (Schalter je Quelle in der Verwaltung,
 * Einstellungen media_youtube_on / media_twitch_on), in der Oberfläche als „US-Anbieter“ gekennzeichnet, nie für Kernfunktionen nötig.
 *
 * YouTube: über die eigene GhostSocial API (Schlüssel YOUTUBE_API_KEY nur im Dienst, Zwischenspeicher + Tagesbudget dort;
 *          Suche mit safeSearch=strict, Altersbeschränkung aus videos.list → platform.nsfw_known). Hier zusätzlich: nur Beiträge mit
 *          nsfw_known === true UND nsfw === false; fehlt die Angabe ⇒ verwerfen. Ohne GhostSocial API/Schlüssel ist die Quelle aus.
 * Twitch:  Helix-API (dev.twitch.tv/docs/api: search/channels, streams) mit App-Token (Client-Credentials). Client-ID/-Secret NUR aus
 *          der Umgebung bzw. /etc/ghostnode/twitch.env (GN_TWITCH_CLIENT_ID / GN_TWITCH_CLIENT_SECRET), nie in HTML/JS/Log/DB; das
 *          App-Token liegt verschlüsselt (crypto_encrypt) in data/medien/. Nur Live-Streams mit is_mature === false und ohne
 *          Inhaltskennzeichen für Erwachsene; fehlt is_mature ⇒ verwerfen. Ergebnisse 3 Minuten zwischengespeichert (data/medien/).
 * Vorschaubilder laden NUR über den SFW-Bild-Proxy (der Browser spricht vor dem Klick nie mit Google/Twitch); eingebettet wird erst nach
 * dem Klick auf „Von YouTube/Twitch laden“ (Zwei-Klick, youtube-nocookie.com bzw. player.twitch.tv mit parent=<eigene Domain>).
 * Im NSFW-Modus gibt es diese Quellen nicht (dort ändert sich nichts – keine 18+-Inhalte von YouTube/Twitch).
 */
require_once __DIR__ . '/nsfw.php';

const MEDIEN_VIDEO_SOURCES = [
    'youtube' => ['YouTube', '▶️', 'Videos – US-Anbieter (Google), optional; eingebettet wird erst nach deinem Klick', ['sfw']],
    'twitch'  => ['Twitch', '🟣', 'Live-Streams – US-Anbieter (Amazon), optional; eingebettet wird erst nach deinem Klick', ['sfw']],
];
/** Vorschaubild-Rechner (nur über den Proxy, nie direkt im Browser) */
const MEDIEN_VIDEO_THUMB_HOSTS = ['youtube' => ['i.ytimg.com'], 'twitch' => ['static-cdn.jtvnw.net']];
/** Einbettung nach dem Klick (CSP frame-src nur, wenn die Quelle an ist) */
const MEDIEN_VIDEO_FRAME = ['youtube' => 'https://www.youtube-nocookie.com', 'twitch' => 'https://player.twitch.tv'];
const MEDIEN_TWITCH_ENV_FILE = '/etc/ghostnode/twitch.env';
/** Twitch-Inhaltskennzeichen, die im SFW-Modus nie gezeigt werden */
const MEDIEN_TWITCH_CCL_BLOCK = ['sexualthemes', 'maturegame', 'violentgraphic', 'drugsintoxication', 'gambling'];
const MEDIEN_YT_VID = '/^[A-Za-z0-9_-]{11}$/';
const MEDIEN_TW_LOGIN = '/^[a-z0-9_]{3,25}$/';
const MEDIEN_YT_CH = '/^UC[A-Za-z0-9_-]{22}\z/';

// ---------------------------------------------------------------- Einstellungen

function medien_twitch_cfg(): array {
    $v = ['GN_TWITCH_CLIENT_ID' => (string)getenv('GN_TWITCH_CLIENT_ID'), 'GN_TWITCH_CLIENT_SECRET' => (string)getenv('GN_TWITCH_CLIENT_SECRET')];
    $f = (string)(getenv('GN_TWITCH_ENV') ?: MEDIEN_TWITCH_ENV_FILE);
    if (($v['GN_TWITCH_CLIENT_ID'] === '' || $v['GN_TWITCH_CLIENT_SECRET'] === '') && @is_readable($f)) {
        foreach ((array)@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {   // NAME='wert' – gelesen, nie ausgeführt
            if (preg_match("/^(GN_TWITCH_CLIENT_(?:ID|SECRET))='([^']*)'$/", (string)$line, $m)) $v[$m[1]] = $m[2];
        }
    }
    $ok = fn(string $s) => preg_match('/^[A-Za-z0-9]{10,64}$/', $s) ? $s : '';
    return ['id' => $ok($v['GN_TWITCH_CLIENT_ID']), 'secret' => $ok($v['GN_TWITCH_CLIENT_SECRET'])];
}
/** eingerichtet (Schlüssel/Dienst da)? */
function medien_video_ready(string $p): bool {
    if ($p === 'youtube') { require_once __DIR__ . '/socialapi.php'; return sa_ready(); }
    if ($p === 'twitch') { $c = medien_twitch_cfg(); return $c['id'] !== '' && $c['secret'] !== ''; }
    return false;
}
/** an = von der Verwaltung eingeschaltet (Vorgabe AUS) UND eingerichtet */
function medien_video_on(string $p): bool {
    return isset(MEDIEN_VIDEO_SOURCES[$p]) && setting('media_' . $p . '_on', '0') === '1' && medien_video_ready($p);
}
/** Empfohlene Kanäle/Streamer (von der Verwaltung gepflegt) */
function medien_video_list(string $p): array {
    $l = json_decode(setting('media_' . $p . '_list', '[]'), true);
    return array_values(array_filter(is_array($l) ? $l : [], 'is_string'));
}
/** Liste aus einem Textfeld prüfen: YouTube UC…/@handle, Twitch Login – höchstens 20; ungültig ⇒ Fehler */
function medien_video_list_parse(string $p, string $text): array {
    $out = [];
    foreach (preg_split('/[\s,]+/u', trim($text)) ?: [] as $x) {
        if ($x === '') continue;
        if ($p === 'youtube' && !preg_match('/^(UC[A-Za-z0-9_-]{22}|@[A-Za-z0-9._-]{3,30})$/', $x)) throw new NsfwError('Ungültiger YouTube-Kanal: ' . mb_substr($x, 0, 40) . ' (UC… oder @handle)');
        if ($p === 'twitch') { $x = strtolower(ltrim($x, '@')); if (!preg_match(MEDIEN_TW_LOGIN, $x)) throw new NsfwError('Ungültiger Twitch-Name: ' . mb_substr($x, 0, 40)); }
        if (!in_array($x, $out, true)) $out[] = $x;
    }
    if (count($out) > 20) throw new NsfwError('Höchstens 20 Einträge je Liste.');
    return $out;
}
function medien_video_cfg_save(array $in): void {
    foreach (array_keys(MEDIEN_VIDEO_SOURCES) as $p) {
        $list = medien_video_list_parse($p, (string)($in[$p . '_list'] ?? ''));
        set_setting('media_' . $p . '_on', !empty($in[$p . '_on']) ? '1' : '0');
        set_setting('media_' . $p . '_list', json_encode($list));
    }
    audit('Medien: Video-Quellen eingestellt', 'YouTube ' . (setting('media_youtube_on') === '1' ? 'an' : 'aus') . ', Twitch ' . (setting('media_twitch_on') === '1' ? 'an' : 'aus'));
}

// ---------------------------------------------------------------- Zwischenspeicher (data/medien, gesperrt)

function medien_cache_dir(): string {
    $d = DATA_DIR . '/medien';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    return $d;
}
function medien_cache_get(string $key, int $ttl) {
    $f = medien_cache_dir() . '/c_' . hash('sha256', $key) . '.json';
    if (!is_file($f) || time() - (int)@filemtime($f) > $ttl) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : null;
}
function medien_cache_set(string $key, array $v): void {
    $f = medien_cache_dir() . '/c_' . hash('sha256', $key) . '.json';
    $t = $f . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($t, json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) @rename($t, $f);
    if (mt_rand(1, 200) === 1) foreach (glob(medien_cache_dir() . '/c_*.json') ?: [] as $x) if (time() - (int)@filemtime($x) > 21600) @unlink($x);   // längste Gültigkeit: SponsorBlock 6 h
}

// ---------------------------------------------------------------- Beitrag im Galerie-Format

function medien_video_post(string $p, string $id, string $title, string $thumb, string $author, string $created, array $extra = []): array {
    $page = $p === 'youtube' ? 'https://www.youtube.com/watch?v=' . $id : 'https://www.twitch.tv/' . $id;
    return ['key' => $p . ':' . $id, 'provider' => $p, 'id' => $id, 'url' => $thumb, 'sample' => $thumb, 'preview' => $thumb, 'ext' => 'jpg', 'video' => false, 'w' => 0, 'h' => 0,
            'rating' => 's', 'rr' => 'sfw', 'score' => 0, 'favs' => 0, 'tags' => [], 'artists' => $author !== '' ? [mb_substr($author, 0, 80)] : [], 'sources' => [], 'page' => $page,
            'title' => mb_substr($title, 0, 200), 'created' => $created] + $extra;
}
/** Titel gegen die feste Sperrliste (Wörter) */
function medien_video_title_ok(string $t): bool {
    if (nsfw_minor_defr($t)) return false;
    foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($t)) ?: [] as $w) if (in_array($w, NSFW_FORCED_BLACKLIST, true)) return false;
    return true;
}
function medien_video_thumb_ok(string $p, string $u): bool {
    return strlen($u) <= 1000 && preg_match('#^https://([a-z0-9.-]+)/[^"\'<>\s\\\\]*$#i', $u, $m) === 1 && in_array(strtolower($m[1]), MEDIEN_VIDEO_THUMB_HOSTS[$p] ?? [], true);
}

// ---------------------------------------------------------------- YouTube (über die GhostSocial API)

/**
 * Ein Beitrag der GhostSocial API → geprüfte Grundfelder oder null. Die Altersfreigabe wird hier NICHT entschieden, sondern mitgegeben
 * (nsfw: true|false|null, known: nur true, wenn die Quelle sie ausdrücklich kennt) – so lässt sie sich je Betrachter prüfen.
 */
function medien_youtube_raw($it): ?array {
    if (!is_array($it)) return null;
    $id = (string)($it['id'] ?? '');
    if (!preg_match(MEDIEN_YT_VID, $id)) return null;
    $thumb = preg_replace('#^https://i[1-9]\.ytimg\.com/#', 'https://i.ytimg.com/', (string)($it['media'][0]['preview'] ?? ''));   // Kanal-Feed: i1…i4 sind derselbe Speicher
    if (!medien_video_thumb_ok('youtube', $thumb)) return null;
    $title = (string)($it['title'] ?? '');
    if (!medien_video_title_ok($title)) return null;
    $author = (string)($it['author']['name'] ?? '');
    if (!medien_video_title_ok($author)) return null;   // Kanalname ungekürzt gegen die Sperrliste
    $ch = (string)($it['author']['id'] ?? '');
    $short = $it['platform']['short'] ?? null;
    return ['id' => $id, 'title' => mb_substr($title, 0, 200), 'thumb' => $thumb, 'author' => mb_substr($author, 0, 80),
        'channel' => preg_match(MEDIEN_YT_CH, $ch) ? $ch : '', 'created' => mb_substr((string)($it['created_at'] ?? ''), 0, 40), 'live' => ($it['platform']['live'] ?? '') === 'live',
        'short' => is_bool($short) ? $short : null, 'nsfw' => array_key_exists('nsfw', $it) && is_bool($it['nsfw']) ? $it['nsfw'] : null, 'known' => ($it['platform']['nsfw_known'] ?? null) === true];
}
/** Darf dieser Eintrag im SFW-Modus gezeigt werden? Unbekannte Altersfreigabe ⇒ nein – außer $unknown (nur das echte Besitzerinnen-Konto, Abos). */
function medien_youtube_age_ok(array $r, bool $unknown = false): bool {
    if (($r['nsfw'] ?? null) === true) return false;
    if (($r['known'] ?? null) === true && ($r['nsfw'] ?? null) === false) return true;
    return $unknown;
}
function medien_youtube_post(array $r): array {
    return medien_video_post('youtube', $r['id'], $r['title'], $r['thumb'], $r['author'], $r['created'], ['live' => (bool)$r['live'], 'channel' => $r['channel'], 'short' => $r['short']]);
}

/** Antwort-Beiträge der GhostSocial API → nur sicher jugendfreie Videos */
function medien_youtube_items(array $items): array {
    $out = [];
    foreach ($items as $it) if (($r = medien_youtube_raw($it)) !== null && medien_youtube_age_ok($r)) $out[] = medien_youtube_post($r);
    return $out;
}
/** $uid: 0 = Gast (alle Gäste teilen sich eine Tagesgrenze für Kanal-Abrufe) */
function medien_youtube_search(string $q, int $uid = 0): array {
    require_once __DIR__ . '/socialapi.php';
    $q = trim(mb_substr($q, 0, 100));
    $one = function (string $path, array $qs): array {
        [$code, $j] = sa_call($path, $qs, ['timeout' => 15]);
        if ($code === 429 && ($j['error']['code'] ?? '') === 'budget_exhausted') throw new NsfwError('YouTube: Tageskontingent aufgebraucht – bitte morgen wieder.');
        if ($code === 429) throw new NsfwError('YouTube bremst gerade – bitte in einer Minute noch einmal.');
        if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) throw new NsfwError('YouTube ist gerade nicht erreichbar.');
        return medien_youtube_items($j['items']);
    };
    if ($q === '') {   // empfohlene Kanäle (spart das Such-Kontingent)
        $all = [];
        foreach (array_slice(medien_video_list('youtube'), 0, 4) as $ch) { try { $all = array_merge($all, $one('/v1/youtube/feed/' . rawurlencode($ch), ['limit' => 12])); } catch (NsfwError $e) { continue; } }
        if (!$all && !medien_video_list('youtube')) throw new NsfwError('Suchbegriff eingeben – oder einen Kanal mit @name.');
        usort($all, fn($a, $b) => strcmp((string)$b['created'], (string)$a['created']));
        return $all;
    }
    if (str_starts_with($q, '@') && !medien_video_title_ok($q)) throw new NsfwError('Diese Suche ist gesperrt.');
    if (preg_match('/^(UC[A-Za-z0-9_-]{22}|@[A-Za-z0-9._-]{3,30})$/', $q)) {   // Kanal: zählt wie eine Abo-Nachladung, damit das Suchfeld die Tagesgrenzen nicht umgeht
        require_once __DIR__ . '/medien_yt.php';
        $key = 'yt-kanal|' . ($q[0] === '@' ? strtolower($q) : $q);
        if (($hit = medien_cache_get($key, 900)) !== null) return $hit;
        if (($g = yt_quota($uid, 1)) !== '') throw new NsfwError($g === 'konto' && $uid > 0 ? 'Für heute sind deine Kanal-Abrufe aufgebraucht – bitte morgen wieder.' : 'Für heute ist die gemeinsame Grenze für Kanal-Abrufe erreicht – bitte morgen wieder.');
        $out = $one('/v1/youtube/feed/' . rawurlencode($q), ['limit' => YT_LIMIT]);
        medien_cache_set($key, $out);
        return $out;
    }
    if (nsfw_social_words_blocked_q($q)) throw new NsfwError('Diese Suche ist gesperrt.');
    return $one('/v1/youtube/search', ['q' => $q, 'limit' => 25]);
}
/** Suchwörter gegen die feste Sperrliste */
function nsfw_social_words_blocked_q(string $q): bool { return !medien_video_title_ok($q); }

// ---------------------------------------------------------------- Twitch (Helix)

function medien_twitch_token(bool $fresh = false): string {
    require_once __DIR__ . '/../core/crypto.php';
    $f = medien_cache_dir() . '/twitch_token.bin';
    if (!$fresh && is_file($f)) {
        $j = json_decode((string)crypto_decrypt('twitch', (string)@file_get_contents($f)), true);
        if (is_array($j) && ($j['exp'] ?? 0) > time() + 60 && is_string($j['t'] ?? null)) return $j['t'];
    }
    $c = medien_twitch_cfg();
    if ($c['id'] === '' || $c['secret'] === '') throw new NsfwError('Twitch ist nicht eingerichtet.');
    require_once __DIR__ . '/../core/netguard.php';
    $r = net_fetch('https://id.twitch.tv/oauth2/token', ['method' => 'POST', 'headers' => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        'body' => http_build_query(['client_id' => $c['id'], 'client_secret' => $c['secret'], 'grant_type' => 'client_credentials']), 'timeout' => 10, 'redirects' => 0, 'max' => 65536]);
    $j = json_decode((string)$r['body'], true);
    $t = is_array($j) ? (string)($j['access_token'] ?? '') : '';
    if ((int)$r['code'] !== 200 || !preg_match('/^[A-Za-z0-9]{10,100}$/', $t)) throw new NsfwError('Twitch ist gerade nicht erreichbar.');   // Antwort nie protokollieren (Geheimnis)
    $tf = $f . '.' . bin2hex(random_bytes(4));
    try {
        if (@file_put_contents($tf, crypto_encrypt('twitch', json_encode(['t' => $t, 'exp' => time() + max(60, min(86400 * 30, (int)($j['expires_in'] ?? 3600)))]))) !== false) { @chmod($tf, 0600); @rename($tf, $f); }
    } catch (CryptoUnavailable $e) { error_log('medien: Twitch-Token nicht gespeichert – ' . $e->getMessage()); }   // nur Zwischenspeicher
    return $t;
}
function medien_twitch_get(string $path, array $qs): array {
    require_once __DIR__ . '/../core/netguard.php';
    $url = 'https://api.twitch.tv/helix/' . $path . '?' . preg_replace('/%5B\d+%5D=/', '=', http_build_query($qs));   // user_login=a&user_login=b
    for ($try = 0; $try < 2; $try++) {
        $r = net_fetch($url, ['headers' => ['Client-Id: ' . medien_twitch_cfg()['id'], 'Authorization: Bearer ' . medien_twitch_token($try > 0), 'Accept: application/json'], 'timeout' => 10, 'redirects' => 0, 'max' => 2 * 1048576]);
        if ((int)$r['code'] === 401 && $try === 0) continue;
        if ((int)$r['code'] === 429) throw new NsfwError('Twitch bremst gerade – bitte kurz warten.');
        $j = json_decode((string)$r['body'], true);
        if ((int)$r['code'] !== 200 || !is_array($j) || !is_array($j['data'] ?? null)) throw new NsfwError('Twitch ist gerade nicht erreichbar.');
        return $j['data'];
    }
    throw new NsfwError('Twitch ist gerade nicht erreichbar.');
}
/** Helix-Streams → nur sicher jugendfreie Live-Streams (is_mature === false, keine Kennzeichen für Erwachsene) */
function medien_twitch_items(array $streams): array {
    $out = [];
    foreach ($streams as $s) {
        if (!is_array($s) || ($s['type'] ?? '') !== 'live') continue;
        if (!array_key_exists('is_mature', $s) || $s['is_mature'] !== false) continue;   // fehlt ⇒ verwerfen
        foreach ((array)($s['content_classification_labels'] ?? []) as $l) if (in_array(strtolower((string)(is_array($l) ? ($l['id'] ?? '') : $l)), MEDIEN_TWITCH_CCL_BLOCK, true)) continue 2;
        $login = strtolower((string)($s['user_login'] ?? ''));
        if (!preg_match(MEDIEN_TW_LOGIN, $login)) continue;
        $thumb = str_replace(['{width}', '{height}'], ['640', '360'], (string)($s['thumbnail_url'] ?? ''));
        if (!medien_video_thumb_ok('twitch', $thumb)) continue;
        $title = (string)($s['title'] ?? '');
        if (!medien_video_title_ok($title) || !medien_video_title_ok((string)($s['game_name'] ?? ''))) continue;
        if (!medien_video_title_ok($login) || !medien_video_title_ok((string)($s['user_name'] ?? ''))) continue;
        $out[] = medien_video_post('twitch', $login, $title, $thumb, (string)($s['user_name'] ?? $login), (string)($s['started_at'] ?? ''), ['live' => true, 'game' => mb_substr((string)($s['game_name'] ?? ''), 0, 80)]);
    }
    return $out;
}
function medien_twitch_search(string $q): array {
    $q = trim(mb_substr($q, 0, 100));
    $key = 'tw|' . mb_strtolower($q);
    if (($hit = medien_cache_get($key, 180)) !== null) return $hit;
    if ($q === '') {
        $logins = medien_video_list('twitch');
        if (!$logins) throw new NsfwError('Suchbegriff eingeben – oder einen Kanal mit @name.');
    } elseif ($q[0] === '@') {
        $l = strtolower(substr($q, 1));
        if (!preg_match(MEDIEN_TW_LOGIN, $l)) throw new NsfwError('Ungültiger Twitch-Name.');
        $logins = [$l];
    } else {
        if (nsfw_social_words_blocked_q($q)) throw new NsfwError('Diese Suche ist gesperrt.');
        $logins = [];
        foreach (medien_twitch_get('search/channels', ['query' => $q, 'live_only' => 'true', 'first' => 40]) as $c) {
            $l = strtolower((string)($c['broadcaster_login'] ?? ''));
            if (preg_match(MEDIEN_TW_LOGIN, $l)) $logins[] = $l;
        }
    }
    $logins = array_slice(array_values(array_unique($logins)), 0, 100);
    $out = $logins ? medien_twitch_items(medien_twitch_get('streams', ['user_login' => $logins, 'first' => 100])) : [];
    medien_cache_set($key, $out);
    return $out;
}

// ---------------------------------------------------------------- gemeinsam

function medien_video_search(string $p, string $q, int $uid = 0): array {
    if (!medien_video_on($p)) throw new NsfwError('Unbekannte Quelle.');
    return $p === 'youtube' ? medien_youtube_search($q, $uid) : medien_twitch_search($q);
}
/** gespeicherter/eingegebener Video-Beitrag neu aufbauen (nur geprüfte Felder) */
function medien_video_post_from_input(array $raw): array {
    $p = (string)($raw['provider'] ?? '');
    $id = (string)($raw['id'] ?? '');
    if (!medien_video_on($p) || !preg_match($p === 'youtube' ? MEDIEN_YT_VID : MEDIEN_TW_LOGIN, $id) || !medien_video_thumb_ok($p, (string)($raw['url'] ?? ''))) throw new NsfwError('Ungültiger Beitrag.');
    $title = trim((string)($raw['title'] ?? ''));
    if (!medien_video_title_ok($title)) throw new NsfwError('Dieser Beitrag ist gesperrt.');
    $author = (string)(((array)($raw['artists'] ?? []))[0] ?? '');
    if (!medien_video_title_ok($author)) throw new NsfwError('Dieser Beitrag ist gesperrt.');
    $extra = $p === 'youtube' && is_string($raw['channel'] ?? null) && preg_match(MEDIEN_YT_CH, $raw['channel']) ? ['channel' => $raw['channel']] : [];
    return medien_video_post($p, $id, $title, (string)$raw['url'], $author, mb_substr((string)($raw['created'] ?? ''), 0, 40), $extra);
}
