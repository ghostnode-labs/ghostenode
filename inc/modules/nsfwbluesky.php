<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: Quelle „GhostSky 18+“ (Inhalte von Bluesky, nur ansehen) über die GhostSocial API (Anbieter „bluesky“, server/socialapi/lib/providers/bluesky.js: öffentliche
 * AppView ohne Anmeldung; Beitragssuche über app.bsky.feed.searchPosts). US-Anbieter (CLOUD Act) – steht im Hinweis der Quelle.
 *   - Für die Besitzerin und für Konten mit dem Einzelrecht medien.ghostsky18 + vollem 18+-Tor (nsfw_bsky_access), nur im NSFW-Modus;
 *     nie Favorit, gespeicherte Suche, Bot, Discord oder Automatik. Liste, Sperrwörter und Bremse je Konto.
 *   - Not-Aus ⇒ nichts. Minderjährigenschutz immer: Sperrlisten auf Text, Alt-Texte, Anzeigename, Handle und Hashtags (auch
 *     zusammengeklebt), dazu die japanischen Begriffe der Pixiv-Liste (viel gezeichnete Kunst).
 *   - Suche: „#a #b“ (alle müssen passen), „@handle“ / „name.bsky.social“ / Profil-Adresse = ein Konto, sonst freier Text,
 *     leer = gemischt aus der eigenen Liste „Meine Hashtags und Konten“ (Einstellung nsfw_bsky_<Konto>). Blättern über Cursor.
 *   - Gezeigt werden nur Beiträge mit Bild oder Video; Medien lädt der Browser direkt (cdn.bsky.app, video.bsky.app als HLS).
 *   - Bewertung nur zur Anzeige: von Bluesky als 18+ gekennzeichnet → e, sonst q (auch Beiträge ohne Kennzeichnung erscheinen).
 */
require_once __DIR__ . '/nsfwsocial.php';
require_once __DIR__ . '/nsfwx.php';       // nsfw_x_tag(), nsfw_x_tag_blocked()
require_once __DIR__ . '/nsfwpixiv.php';   // NSFW_PIXIV_BLOCK_JA / _RX

const NSFW_BSKY_TAGS_MAX = 8;
const NSFW_BSKY_ACC_MAX = 8;
const NSFW_BSKY_Q_MAX = 200;
const NSFW_BSKY_UNITS = 6;          // Einträge der Liste je Seite (je höchstens 3 Abrufe im Dienst), die übrigen folgen beim Weiterblättern
const NSFW_BSKY_ZEIT = 20;          // danach (Sekunden) keinen weiteren Eintrag mehr beginnen
const NSFW_BSKY_ALT_MAX = 4000;     // so lang liefert der Dienst Alt-Texte; Längeres ist nicht prüfbar

/** „@name“, „name.bsky.social“, bsky.app-Profiladresse oder did:plc → Konto (klein) bzw. ''; ein nacktes Wort ist Suchtext */
function nsfw_bsky_account(string $s): string {
    $s = trim($s);
    if (preg_match('#^(?:https?://)?bsky\.app/profile/([^/?\#\s]+)(?:[/?\#]\S*)?$#i', $s, $m)) $s = '@' . $m[1];
    $at = $s !== '' && $s[0] === '@';
    $h = strtolower($at ? substr($s, 1) : $s);
    if (preg_match('/^did:plc:[a-z2-7]{24}$/D', $h)) return $h;
    if ($at && preg_match('/^[a-z0-9-]{1,63}$/D', $h)) $h .= '.bsky.social';
    if (!$at && !str_ends_with($h, '.bsky.social')) return '';
    return strlen($h) <= 253 && preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/D', $h) ? $h : '';
}

/**
 * Gesperrt? $texts = Fließtext (Beitrag, Alt-Texte, Anzeigename, Suchwörter), $names = Handle, $tags = Hashtags ohne „#“.
 * Sperrlisten wie bei den anderen Quellen (fest + Blacklist der Person + eigene Sperrwörter), Hashtags auch als Wortteil.
 */
function nsfw_bsky_blocked(array $texts, array $names, array $tags, array $block, ?array $list = null): bool {   // $list: feste Liste statt nsfw_blacklist() (ohne Datenbank)
    if (nsfw_social_blocked($texts, array_merge($names, $tags), $block, $list)) return true;
    foreach ($tags as $t) if (nsfw_x_tag_blocked(mb_strtolower((string)$t), $block, $list)) return true;
    if (nsfw_social_minor($texts, $names, $tags)) return true;
    foreach ($names as $h) if (nsfw_x_tag_blocked(mb_strtolower(str_replace(['.', '-'], '', (string)preg_replace('/\.bsky\.social$/iD', '', (string)$h))), $block, $list)) return true;
    foreach (array_merge($texts, $names, $tags) as $t) {
        $n = nsfw_pixiv_norm((string)$t);
        if (!mb_check_encoding((string)$t, 'UTF-8') || preg_match(NSFW_PIXIV_BLOCK_RX, $n) !== 0) return true;
        foreach (NSFW_PIXIV_BLOCK_JA as $b) if (!preg_match('/^[a-z]+$/', $b) && mb_strpos($n, $b) !== false) return true;
    }
    return false;
}

/** ['tags' => ['fox', …], 'accounts' => ['name.bsky.social', …], 'block' => [...]] */
function nsfw_bsky_cfg(int $uid): array {
    $c = json_decode(setting('nsfw_bsky_' . $uid, '{}'), true);
    $c = is_array($c) ? $c : [];
    $tags = array_values(array_unique(array_filter(array_map(fn($t) => nsfw_x_tag((string)$t), (array)($c['tags'] ?? [])), 'strlen')));
    $acc = array_values(array_unique(array_filter(array_map(fn($a) => nsfw_bsky_account('@' . $a), (array)($c['accounts'] ?? [])), 'strlen')));
    $block = array_values(array_filter(array_map(fn($w) => nsfw_norm_tag((string)$w), (array)($c['block'] ?? [])), 'strlen'));
    return ['tags' => array_slice($tags, 0, NSFW_BSKY_TAGS_MAX), 'accounts' => array_slice($acc, 0, NSFW_BSKY_ACC_MAX), 'block' => array_slice($block, 0, 200)];
}
/** Liste als Einträge, wie man sie in die Suche tippt: „#fox“, „@name.bsky.social“ */
function nsfw_bsky_entries(array $c): array {
    return array_merge(array_map(fn($t) => '#' . $t, $c['tags']), array_map(fn($a) => '@' . $a, $c['accounts']));
}

/** Liste speichern (CSRF/Recht prüft medien.php vorher). Ein ungültiger oder gesperrter Eintrag ⇒ nichts gespeichert. */
function nsfw_bsky_cfg_save(int $uid, string $list, string $block): array {
    if (!nsfw_social_on('bluesky')) throw new NsfwError('Unbekannte Aktion.');
    $words = array_slice(array_values(array_unique(array_filter(array_map(fn($w) => nsfw_norm_tag(trim($w)), preg_split('/[\n,]+/u', $block) ?: []), 'strlen'))), 0, 200);
    $tags = []; $acc = [];
    foreach (preg_split('/[\s,]+/u', $list, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $raw) {
        $show = mb_substr($raw, 0, 60);
        if ($raw[0] === '#') {
            $t = nsfw_x_tag($raw);
            if ($t === '') throw new NsfwError('Ungültiger Hashtag: „' . $show . '“ (1–60 Zeichen: Buchstaben, Ziffern, _).');
            if (nsfw_bsky_blocked([], [], [$t], $words)) throw new NsfwError('#' . $t . ' steht auf einer Sperrliste.');
            $tags[$t] = $t;
        } else {
            $a = nsfw_bsky_account($raw);
            if ($a === '') throw new NsfwError('Unbekannter Eintrag: „' . $show . '“ (#hashtag, @handle oder Profil-Adresse).');
            if (nsfw_bsky_blocked([], [$a], [], $words)) throw new NsfwError('@' . $a . ' steht auf einer Sperrliste.');
            $acc[$a] = $a;
        }
    }
    if (count($tags) > NSFW_BSKY_TAGS_MAX) throw new NsfwError('Höchstens ' . NSFW_BSKY_TAGS_MAX . ' Hashtags.');
    if (count($acc) > NSFW_BSKY_ACC_MAX) throw new NsfwError('Höchstens ' . NSFW_BSKY_ACC_MAX . ' Konten.');
    set_setting('nsfw_bsky_' . $uid, json_encode(['tags' => array_values($tags), 'accounts' => array_values($acc), 'block' => $words], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if (nsfw_bsky_access() === 'owner') audit('NSFW-Galerie: Bluesky-Liste gespeichert', count($tags) . ' Hashtags, ' . count($acc) . ' Konten, ' . count($words) . ' Sperrwörter');
    else nsfw_bsky_audit_neutral();
    return nsfw_bsky_cfg($uid);
}

/** Freigeschaltete: im allgemeinen Protokoll nur eine neutrale Zeile ohne Konto, Quelle und IP (das Recht ist für andere unsichtbar) */
function nsfw_bsky_audit_neutral(): void {
    $keep = [$_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_USER_AGENT'] ?? null, $GLOBALS['__log_no_mirror'] ?? false];
    $_SERVER['REMOTE_ADDR'] = ''; $_SERVER['HTTP_USER_AGENT'] = ''; $GLOBALS['__log_no_mirror'] = true;
    try { audit('GhostMedia: Aktion', '', 'info', ['id' => null, 'username' => '']); }
    finally {
        foreach (['REMOTE_ADDR' => $keep[0], 'HTTP_USER_AGENT' => $keep[1]] as $k => $v) { if ($v === null) unset($_SERVER[$k]); else $_SERVER[$k] = $v; }
        $GLOBALS['__log_no_mirror'] = $keep[2];
    }
}

function nsfw_bsky_page_ok(string $u): bool {
    return strlen($u) <= 400 && preg_match('#^https://bsky\.app/profile/[A-Za-z0-9.:_-]{1,253}/post/[A-Za-z0-9._~-]{1,64}$#D', $u) === 1;
}

/** Beitrag der GhostSocial API → Galerie-Format; null = verwerfen ($blocked = true bei Sperrliste) */
function nsfw_bsky_post(array $it, array $P, array $block, ?bool &$blocked = null): ?array {
    $blocked = false;
    $id = (string)($it['id'] ?? '');
    $page = (string)($it['url'] ?? '');
    if (!preg_match('#^did:[a-z0-9:.-]{1,200}/[A-Za-z0-9._~-]{1,64}$#D', $id) || !nsfw_bsky_page_ok($page)) return null;
    $raw = array_values(array_filter((array)($it['media'] ?? []), 'is_array'));
    $media = nsfw_social_media('bluesky', $raw, 4);   // fremde Rechner fallen hier weg
    $m = $media[0] ?? null;
    if (!$m) return null;   // reine Text-Beiträge gehören nicht in die Galerie
    $thumb = $m['poster'] !== '' ? $m['poster'] : ($m['t'] === 'image' ? $m['src'] : '');
    if ($thumb === '' || !nsfw_social_img_ok('bluesky', $thumb)) return null;
    $handle = strtolower((string)($it['author']['handle'] ?? ''));
    $text = trim((string)($it['description'] ?? ''));
    $name = trim((string)($it['author']['name'] ?? ''));
    $alts = array_map(fn($x) => (string)($x['alt'] ?? ''), $raw);
    preg_match_all('/[#＃]([\p{L}\p{N}_]+)/u', $text . ' ' . implode(' ', $alts), $found);
    $all = array_values(array_filter(array_merge(array_map(fn($t) => is_string($t) ? $t : '', array_slice((array)($it['tags'] ?? []), 0, 60)), $found[1] ?? []), 'strlen'));
    $lang = array_filter($alts, fn($a) => mb_strlen($a) >= NSFW_BSKY_ALT_MAX - 5);   // abgeschnitten → nicht prüfbar
    if ($lang || nsfw_bsky_blocked(array_merge([$text, $name], $alts), [$handle], $all, $block)) { $blocked = true; return null; }
    $handle = nsfw_bsky_account('@' . $handle);
    if ($handle === 'handle.invalid') $handle = '';
    $tags = array_slice(array_values(array_unique(array_filter(array_map('nsfw_x_tag', $all), 'strlen'))), 0, 30);
    $img = $m['t'] === 'image' ? $m['src'] : $thumb;
    $post = nsfw_post('bluesky', $id, $img, $img, $thumb, $m['t'] === 'image' ? 'jpg' : 'mp4', (int)$m['w'], (int)$m['h'], !empty($it['nsfw']) ? 'e' : 'q',
        (int)($it['statistics']['likes'] ?? 0), (int)($it['statistics']['shares'] ?? 0), $tags, $handle !== '' ? [$handle] : [], [], $P, (string)($it['created_at'] ?? ''));
    $post['video'] = false;
    $post['media'] = $media;
    $post['title'] = mb_substr($text, 0, 200);
    $post['page'] = $page;
    $post['acct'] = $handle;
    $post['rr'] = 'nsfw';   // nie SFW
    return $post;
}

/** Cursor: Einheit (Konto bzw. Suche) → Cursor des Dienstes, als base64url(JSON); beim Lesen geprüft */
function nsfw_bsky_cursor_pack(array $c): string { return $c ? rtrim(strtr(base64_encode((string)json_encode($c)), '+/', '-_'), '=') : ''; }
function nsfw_bsky_cursor_unpack(string $s): array {
    if ($s === '' || strlen($s) > 4000 || !preg_match('/^[A-Za-z0-9_-]+$/D', $s)) return [];
    $j = json_decode((string)base64_decode(strtr($s, '-_', '+/')), true);
    return array_filter(is_array($j) ? $j : [], fn($v) => is_string($v) && preg_match('#^[A-Za-z0-9:._+/=-]{1,200}$#D', $v) === 1);
}

function nsfw_bsky_err(int $code, array $j): string {
    if (($j['error']['code'] ?? '') === 'provider_refused') return NSFW_BSKY_REFUSED;
    if (($j['error']['code'] ?? '') === 'local_limit') return 'Gerade sehr viele Abrufe – bitte in einer Minute noch einmal.';
    return nsfw_social_err('Bluesky', $code, $j, NSFW_BSKY_SETUP);
}

/** Suche für nsfw_search() → ['posts', 'more', 'hidden', 'notes', 'cursor'] */
function nsfw_bsky_search(array $P, string $q, string $rating, int $page, int $limit, string $cursor = '', ?int $uid = null): array {
    $none = ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => ''];
    if (!nsfw_social_on('bluesky')) throw new NsfwError('Unbekannte Bilder-Quelle.');
    if (nsfw_social_panic()) return $none;
    if ($rating === 'safe' || $rating === 'general') throw new NsfwError($P['name'] . ' hat keine jugendfreien Inhalte.');
    $cfg = nsfw_bsky_cfg($uid ?? nsfw_uid());
    $q = trim((string)preg_replace('/\s+/u', ' ', str_replace('＃', '#', $q)));
    if (mb_strlen($q) > NSFW_BSKY_Q_MAX) throw new NsfwError('Suche zu lang (höchstens ' . NSFW_BSKY_Q_MAX . ' Zeichen).');
    $units = []; $notes = [];   // Schlüssel → [Bezeichnung, Pfad, Abfrage]
    $account = function (string $a) use (&$units, $limit) {
        $units['a' . substr(md5($a), 0, 8)] = ['@' . $a, '/v1/bluesky/feed/' . rawurlencode($a), ['type' => 'media', 'limit' => min($limit, 50)]];
    };
    $search = function (string $s) use (&$units, $limit) {
        $units['s' . substr(md5($s), 0, 8)] = [$s, '/v1/bluesky/search', ['type' => 'media', 'q' => $s, 'limit' => min($limit, 50)]];
    };
    if ($q === '') {
        if (!$cfg['tags'] && !$cfg['accounts']) throw new NsfwError('Noch keine Hashtags oder Konten – unter Einstellungen → GhostSky 18+ hinzufügen.');
        foreach ($cfg['tags'] as $t) {
            if (nsfw_bsky_blocked([], [], [$t], $cfg['block'])) { $notes[] = '#' . $t . ' steht auf einer Sperrliste – übersprungen.'; continue; }
            $search('#' . $t);
        }
        foreach ($cfg['accounts'] as $a) {
            if (nsfw_bsky_blocked([], [$a], [], $cfg['block'])) { $notes[] = '@' . $a . ' steht auf einer Sperrliste – übersprungen.'; continue; }
            $account($a);
        }
        if (!$units) throw new NsfwError('Alle Einträge deiner Liste stehen auf einer Sperrliste.');
    } elseif (($a = nsfw_bsky_account($q)) !== '') {
        if (nsfw_bsky_blocked([], [$a], [], $cfg['block'])) throw new NsfwError('Diese Suche ist gesperrt.');
        $account($a);
    } else {
        if ($q[0] === '@') throw new NsfwError('Ungültiger Bluesky-Name.');
        $words = []; $tags = []; $send = [];
        foreach (explode(' ', $q) as $w) {
            if ($w[0] === '#') {
                $t = nsfw_x_tag($w);
                if ($t === '') throw new NsfwError('Ungültiger Hashtag.');
                $tags[] = $t; $send[] = '#' . $t;
            } else { $words[] = $w; $send[] = $w; }
        }
        if (count($tags) > 8) throw new NsfwError('Höchstens 8 Hashtags je Suche.');
        if (nsfw_bsky_blocked($words ? [implode(' ', $words)] : [], [], $tags, $cfg['block'])) throw new NsfwError('Diese Suche ist gesperrt.');
        $search(implode(' ', $send));
    }
    $prev = $page > 1 ? nsfw_bsky_cursor_unpack($cursor) : [];
    if ($page > 1) $units = array_intersect_key($units, $prev);
    if (!$units) return $none;
    $all = []; $next = []; $errors = []; $hidden = 0; $done = 0; $t0 = microtime(true);
    if ($prev) $units = array_replace(array_intersect_key($prev, $units), $units);   // reihum: Reihenfolge wie im Cursor
    $wartet = [];   // diesmal nicht drangekommen („-“ = noch nie): kommen auf der nächsten Seite zuerst
    foreach ($units as $key => [$label, $path, $query]) {
        if ($done >= NSFW_BSKY_UNITS || ($done && microtime(true) - $t0 > NSFW_BSKY_ZEIT)) { $wartet[$key] = $prev[$key] ?? '-'; continue; }
        $done++;
        if (isset($prev[$key]) && $prev[$key] !== '-') $query['cursor'] = $prev[$key];
        [$code, $j] = nsfw_social_call('bluesky', $path, $query, true, 20);
        if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) {
            $errors[$label] = nsfw_bsky_err($code, $j);
            if (($j['error']['code'] ?? '') === 'local_limit') { $wartet[$key] = $prev[$key] ?? '-'; continue; }   // eigene Bremse: auf der nächsten Seite noch einmal
            if (isset($prev[$key]) && ($code === 0 || $code === 429 || $code >= 500)) $next[$key] = $prev[$key];   // vorübergehend: diese Stelle bleibt erhalten
            continue;
        }
        $c = (string)($j['cursor'] ?? '');
        if ($c !== '' && preg_match('#^[A-Za-z0-9:._+/=-]{1,200}$#D', $c)) $next[$key] = $c;
        foreach ($j['items'] as $it) {
            if (!is_array($it)) continue;
            $p = nsfw_bsky_post($it, $P, $cfg['block'], $blocked);
            if ($p === null) { if ($blocked) $hidden++; continue; }
            if (!nsfw_allowed($p, $rating)) { $hidden++; continue; }
            $all[$p['key']] = $p;
        }
    }
    $next = $wartet + $next;
    if (!nsfw_social_on('bluesky')) return $none;   // Not-Aus, Entzug oder Tor zu während der Abrufe
    if ($errors && !$all && count($errors) === $done) throw new NsfwError(reset($errors));
    $all = array_values($all);
    usort($all, fn($a, $b) => strcmp((string)$b['created'], (string)$a['created']));
    if ($page === 1) foreach ($errors as $label => $e) $notes[] = $label . ': ' . $e;
    return ['posts' => $all, 'more' => $next !== [], 'hidden' => $hidden, 'notes' => $page === 1 ? array_slice($notes, 0, 4) : [], 'cursor' => nsfw_bsky_cursor_pack($next)];
}

/** Für die Einstellungs-Karte – nur aufrufen, wenn die Quelle für diese Person an ist */
function nsfw_bsky_view(int $uid): array {
    $c = nsfw_bsky_cfg($uid);
    $own = nsfw_bsky_access() === 'owner';
    return ['ready' => nsfw_social_ready('bluesky'), 'hint' => $own ? NSFW_BSKY_SETUP : 'Diese Quelle ist gerade nicht verfügbar.', 'owner' => $own, 'list' => implode("\n", nsfw_bsky_entries($c)), 'block' => implode("\n", $c['block']), 'chips' => nsfw_bsky_entries($c)];
}
/** Bedien-Angaben für die Quelle in der Seite (das Skript nennt die Quelle nicht selbst) */
function nsfw_bsky_ui(int $uid): array {
    return (nsfw_bsky_access() === 'owner' ? ['hint' => NSFW_PROVIDERS['bluesky'][6] . ' – nur du und Freigeschaltete'] : [])
        + ['chips' => nsfw_bsky_entries(nsfw_bsky_cfg($uid)), 'open' => 'Auf Bluesky öffnen', 'nofav' => true, 'latest' => true, 'hash' => true,
            'ph' => '#Hashtags · @handle · freier Text · leer = deine Liste gemischt'];
}
