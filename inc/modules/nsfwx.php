<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: Quelle „𝕏 X“ über die GhostNode Social API (Anbieter „fxtwitter“: api.fxtwitter.com, MIT-Projekt FxEmbed eines
 * Dritten – GRAUZONE). Freigabe (inc/modules/nsfwsocial.php): Vorgabe „besitzerin“ = nur du; „… fxtwitter alle“ = jedes Konto,
 * das durch das 18+-Tor der Galerie kommt (normaler Schlüssel der Webseite). Nie für den Bot, nie nach Discord, keine gespeicherten Suchen.
 * Je Konto eine eigene Liste von X-Konten (wie die Subreddit-Liste), „alle gemischt“ oder ein Konto; Fotos (pbs.twimg.com) und
 * Videos/GIFs (video.twimg.com, mp4 + HLS) direkt von X in den Browser. Seiten über den Cursor von FxTwitter.
 * Keine Suche über FxTwitter (abgeschaltet). Not-Aus ⇒ nichts. Sperrlisten auf Text und Kontoname.
 *
 * Hashtags (9.8, „X mit Hashtags statt nur Konten“): über die OFFIZIELLE X-API v2 (Anbieter „x“ im Dienst: tweets/search/recent,
 * App-Bearer-Token, kostet je Beitrag, hartes Tagesbudget im Dienst). Eigene Liste je Konto (höchstens 10, ^[\p{L}\p{N}_]{1,60}$),
 * optional eine Sprache. Nur, wenn der Dienst „x“ als eingerichtet meldet und seine Freigabe die Person zulässt (Besitzerin: besitzerin|alle;
 * andere: alle + 18+-Tor). Hashtags auf einer Sperrliste werden vor jedem Abruf verworfen (kostet nichts). „alle gemischt“ mischt Konten
 * (FxTwitter) und eine ODER-Abfrage über alle Hashtags (X-API) nach Zeit, Cursor je Quelle. Das Tagesbudget sieht nur die Besitzerin.
 */
require_once __DIR__ . '/nsfwsocial.php';

const NSFW_X_MAX = 25;
const NSFW_X_MIX = 8;   // „alle gemischt“: höchstens so viele Konten je Abruf
const NSFW_X_SETUP = 'X kommt über die GhostNode Social API (FxTwitter – Grauzone). Auf dem Server als root: „ghostnode socialapi install“ und „ghostnode socialapi fxtwitter an“ (für alle: „… fxtwitter alle“).';
const NSFW_X_TAGS_MAX = 10;
const NSFW_X_QUERY_MAX = 480;   // Länge der ODER-Abfrage (X erlaubt 512; Rest für has:media -is:retweet lang:xx)
const NSFW_X_LANGS = ['' => 'alle Sprachen', 'de' => 'Deutsch', 'en' => 'Englisch', 'ja' => 'Japanisch', 'fr' => 'Französisch', 'es' => 'Spanisch'];
const NSFW_X_TAGS_SETUP = 'Hashtags brauchen die offizielle X-API (X-API-Token nötig, kostenpflichtig, Budget einstellbar). Auf dem Server als root: „ghostnode socialapi zugang“ (X-Bearer-Token und Tagesbudget) und „ghostnode socialapi x besitzerin“ (für alle: „… x alle“).';

function nsfw_x_name(string $s): string {
    $s = trim(preg_replace('#^(https://(www\.)?(x|twitter)\.com/)?@?#i', '', trim($s)), '/');
    return preg_match('/^[A-Za-z0-9_]{1,15}$/', $s) ? $s : '';
}
/** Hashtag prüfen: „#Fuchs“ → „fuchs“; ungültig ⇒ '' */
function nsfw_x_tag(string $s): string {
    $s = mb_strtolower(ltrim(trim($s), '#'));
    return preg_match('/^[\p{L}\p{N}_]{1,60}$/u', $s) === 1 ? $s : '';
}
/**
 * Steht ein Hashtag auf einer Sperrliste (feste + eigene Blacklist + X-Sperrwörter)? Hashtags kleben Wörter zusammen („#lolifox“) –
 * darum gelten die festen Begriffe gegen Minderjährige (ab 4 Zeichen) hier auch als Teil des Hashtags (im Zweifel gesperrt).
 */
function nsfw_x_tag_blocked(string $t, array $block): bool {
    if (nsfw_social_blocked([], [$t], $block)) return true;
    foreach (NSFW_FORCED_BLACKLIST as $b) {
        $b = str_replace('_', '', $b);
        if (strlen($b) >= 4 && strpos($b, '(') === false && mb_strpos($t, $b) !== false) return true;
    }
    return false;
}
function nsfw_x_page_ok(string $u): bool {
    return strlen($u) <= 200 && preg_match('#^https://x\.com/(?:[A-Za-z0-9_]{1,15}|i)/status/[0-9]{5,25}$#', $u) === 1;
}

/** ['accounts' => [['name' => …, 'media_only' => bool], …], 'block' => [...], 'tags' => ['fuchs', …], 'lang' => ''|'de'|…] */
function nsfw_x_cfg(int $uid): array {
    $c = json_decode(setting('nsfw_x_' . $uid, '{}'), true);
    $c = is_array($c) ? $c : [];
    $acc = [];
    foreach ((array)($c['accounts'] ?? []) as $a) {
        $n = is_array($a) ? nsfw_x_name((string)($a['name'] ?? '')) : '';
        if ($n === '' || isset($acc[strtolower($n)])) continue;
        $acc[strtolower($n)] = ['name' => $n, 'media_only' => !array_key_exists('media_only', $a) || !empty($a['media_only'])];
    }
    $block = array_values(array_filter(array_map(fn($w) => nsfw_norm_tag((string)$w), (array)($c['block'] ?? [])), 'strlen'));
    $tags = array_slice(array_values(array_unique(array_filter(array_map(fn($t) => nsfw_x_tag((string)$t), (array)($c['tags'] ?? [])), 'strlen'))), 0, NSFW_X_TAGS_MAX);
    $lang = is_string($c['lang'] ?? null) && isset(NSFW_X_LANGS[$c['lang']]) ? $c['lang'] : '';
    return ['accounts' => array_slice(array_values($acc), 0, NSFW_X_MAX), 'block' => array_slice($block, 0, 200), 'tags' => $tags, 'lang' => $lang];
}

/** Liste speichern (CSRF/Recht prüft nsfw.php vorher). Ungültige Namen/Hashtags ⇒ nichts gespeichert. $tags/$lang null = unverändert. */
function nsfw_x_cfg_save(int $uid, string $json, string $block, ?string $tags = null, ?string $lang = null): array {
    if (!nsfw_social_on('x')) throw new NsfwError('Unbekannte Bilder-Quelle.');
    $in = json_decode($json, true);
    if (!is_array($in)) throw new NsfwError('Ungültige Konten-Liste.');
    if (count($in) > NSFW_X_MAX) throw new NsfwError('Höchstens ' . NSFW_X_MAX . ' X-Konten.');
    $acc = [];
    foreach ($in as $a) {
        $raw = is_array($a) ? (string)($a['name'] ?? '') : '';
        $n = nsfw_x_name($raw);
        if ($n === '') throw new NsfwError('Ungültiger X-Name: „' . mb_substr($raw, 0, 40) . '“ (1–15 Zeichen: Buchstaben, Ziffern, _).');
        if (isset($acc[strtolower($n)])) continue;
        $acc[strtolower($n)] = ['name' => $n, 'media_only' => !empty($a['media_only'])];
    }
    $words = array_slice(array_values(array_unique(array_filter(array_map(fn($w) => nsfw_norm_tag(trim($w)), preg_split('/[\n,]+/u', $block) ?: []), 'strlen'))), 0, 200);
    $old = nsfw_x_cfg($uid);
    $tl = $old['tags'];
    if ($tags !== null) {
        $tl = [];
        foreach (preg_split('/[\s,]+/u', $tags, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $raw) {
            $t = nsfw_x_tag($raw);
            if ($t === '') throw new NsfwError('Ungültiger Hashtag: „' . mb_substr($raw, 0, 40) . '“ (1–60 Zeichen: Buchstaben, Ziffern, _).');
            if (nsfw_x_tag_blocked($t, $words)) throw new NsfwError('#' . $t . ' steht auf einer Sperrliste.');
            if (!in_array($t, $tl, true)) $tl[] = $t;
        }
        if (count($tl) > NSFW_X_TAGS_MAX) throw new NsfwError('Höchstens ' . NSFW_X_TAGS_MAX . ' Hashtags.');
    }
    $lg = $lang === null ? $old['lang'] : (isset(NSFW_X_LANGS[$lang]) ? $lang : '');
    if ($lang !== null && !isset(NSFW_X_LANGS[$lang])) throw new NsfwError('Ungültige Sprache.');
    set_setting('nsfw_x_' . $uid, json_encode(['accounts' => array_values($acc), 'block' => $words, 'tags' => $tl, 'lang' => $lg], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    audit('NSFW-Galerie: X-Konten gespeichert', count($acc) . ' Konten, ' . count($tl) . ' Hashtags, ' . count($words) . ' Sperrwörter');
    return nsfw_x_cfg($uid);
}

/** Beitrag der Social API → Galerie-Format; null = verwerfen ($blocked = true bei Sperrliste) */
function nsfw_x_post(array $it, array $P, array $block, ?bool &$blocked = null): ?array {
    $blocked = false;
    $id = (string)($it['id'] ?? '');
    $page = (string)($it['url'] ?? '');
    if (!preg_match('/^[0-9]{5,25}$/', $id) || !nsfw_x_page_ok($page)) return null;
    $media = nsfw_social_media('x', (array)($it['media'] ?? []), 4);
    $m = $media[0] ?? null;
    if (!$m) return null;   // reine Text-Beiträge gehören nicht in die Galerie
    $thumb = $m['poster'] !== '' ? $m['poster'] : ($m['t'] === 'image' ? $m['src'] : '');
    if ($thumb === '' || !nsfw_social_img_ok('x', $thumb)) return null;
    $handle = ltrim((string)($it['author']['handle'] ?? ''), '@');
    $handle = preg_match('/^[A-Za-z0-9_]{1,15}$/', $handle) ? $handle : '';
    $text = mb_substr(trim((string)($it['description'] ?? '')), 0, 500);
    $ptags = array_values(array_filter(array_map(fn($t) => is_string($t) ? nsfw_x_tag($t) : '', array_slice((array)($it['tags'] ?? []), 0, 60)), 'strlen'));   // Hashtags des Beitrags (X-API)
    if (nsfw_social_blocked([$text], array_merge(array_filter([strtolower($handle)], 'strlen'), $ptags), $block)) { $blocked = true; return null; }
    foreach ($ptags as $t) if (nsfw_x_tag_blocked($t, $block)) { $blocked = true; return null; }
    $img = $m['t'] === 'image' ? $m['src'] : $thumb;
    $post = nsfw_post('x', $id, $img, $img, $thumb, $m['t'] === 'image' ? 'jpg' : 'mp4', (int)$m['w'], (int)$m['h'], !empty($it['nsfw']) ? 'e' : 's',
        (int)($it['statistics']['likes'] ?? 0), (int)($it['statistics']['shares'] ?? 0), $handle !== '' ? ['@' . strtolower($handle)] : [], $handle !== '' ? [$handle] : [], [], $P, (string)($it['created_at'] ?? ''));
    $post['video'] = false;
    $post['media'] = $media;
    $post['title'] = mb_substr($text, 0, 200);
    $post['page'] = $page;
    $post['acct'] = $handle;
    $post['rr'] = nsfw_social_rr($it);   // Medien (SFW): possibly_sensitive/nsfw
    return $post;
}

/** Cursor „alle gemischt“: Quelle → Cursor, als base64url(JSON) – geprüft beim Lesen. Quelle = Konto (klein), „#“ (alle Hashtags) oder „#tag“. */
function nsfw_x_cursor_pack(array $c): string { return $c ? rtrim(strtr(base64_encode(json_encode($c, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=') : ''; }
function nsfw_x_cursor_unpack(string $s): array {
    if ($s === '' || strlen($s) > 4000 || !preg_match('/^[A-Za-z0-9_-]+$/', $s)) return [];
    $j = json_decode((string)base64_decode(strtr($s, '-_', '+/')), true);
    $out = [];
    foreach (is_array($j) ? $j : [] as $k => $v) {
        $k = (string)$k;
        $ok = $k === '#' || ($k[0] === '#' ? nsfw_x_tag(substr($k, 1)) === substr($k, 1) : nsfw_x_name($k) !== '');
        if ($ok && is_string($v) && preg_match('/^[A-Za-z0-9_=-]{1,200}$/', $v)) $out[$k[0] === '#' ? $k : strtolower($k)] = $v;
    }
    return $out;
}

/** Konten (FxTwitter) für diese Person? Besitzerin immer, andere nur bei Freigabe „alle“ von FxTwitter (das 18+-Tor prüft nsfw_social_on) */
function nsfw_x_acc_on(): bool {
    return nsfw_social_on('x') && (nsfw_social_owner() || nsfw_social_access('x') === 'alle');
}
/**
 * Hashtags (offizielle X-API, Anbieter „x“) für diese Person: Dienst meldet „x“ eingerichtet (Token + Budget) und die Freigabe passt –
 * Besitzerin: besitzerin|alle (besitzerin nur mit ihrem Schlüssel); alle anderen: alle + 18+-Tor (in nsfw_social_on). Not-Aus ⇒ nie.
 */
function nsfw_x_tags_on(): bool {
    if (!nsfw_social_on('x') || !sa_ready()) return false;
    $a = nsfw_social_sa_access('x');
    if (nsfw_social_owner()) return $a === 'alle' || ($a === 'besitzerin' && sa_cfg()['owner'] !== '');
    return $a === 'alle';
}
/** Tagesbudget der X-API aus dem Dienststatus – nur für die Besitzerin, sonst null */
function nsfw_x_budget(): ?array {
    if (!nsfw_social_owner()) return null;
    $b = nsfw_social_rows()['x']['budget'] ?? null;
    return is_array($b) && isset($b['used'], $b['limit']) ? ['used' => max(0, (int)$b['used']), 'limit' => max(0, (int)$b['limit'])] : null;
}

/** Hashtags für eine Abfrage: Sperrlisten raus (vor jedem Abruf – kostet nichts), dann so viele, wie in eine Abfrage passen → [tags, notes] */
function nsfw_x_tags_fit(array $tags, array $block): array {
    $ok = []; $notes = []; $len = 0;
    foreach ($tags as $t) {
        if (nsfw_x_tag_blocked($t, $block)) { $notes[] = '#' . $t . ' steht auf einer Sperrliste – übersprungen.'; continue; }
        $add = intdiv(strlen((string)mb_convert_encoding('#' . $t, 'UTF-16LE', 'UTF-8')), 2) + ($ok ? 4 : 0) + (count($ok) === 1 ? 2 : 0);   // Länge wie bei X (UTF-16), „ OR “ und Klammern
        if ($len + $add > NSFW_X_QUERY_MAX) { $notes[] = '#' . $t . ' passt nicht mehr in eine Abfrage – übersprungen.'; continue; }
        $ok[] = $t; $len += $add;
    }
    return [$ok, $notes];
}

/** Suche für nsfw_search(): $q = Konto, „#hashtag“ aus der eigenen Liste oder leer = alle gemischt → ['posts', 'more', 'hidden', 'notes', 'cursor'] */
function nsfw_x_search(array $P, string $q, string $rating, int $page, int $limit, string $cursor = '', ?int $uid = null): array {
    $none = ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => ''];
    if (!nsfw_social_on('x')) throw new NsfwError('Unbekannte Bilder-Quelle.');
    if (nsfw_social_panic()) return $none;
    $cfg = nsfw_x_cfg($uid ?? nsfw_uid());
    $owner = nsfw_social_owner();
    $q = trim($q);
    $acc = []; $tags = []; $tagKey = ''; $notes = [];
    if ($q !== '' && $q[0] === '#') {   // ein Hashtag aus der eigenen Liste
        $t = nsfw_x_tag($q);
        if ($t === '') throw new NsfwError('Ungültiger Hashtag.');
        if (!in_array($t, $cfg['tags'], true)) throw new NsfwError('#' . $t . ' steht nicht in deiner Liste – unter ⚙ Einstellungen → X hinzufügen.');
        if (nsfw_x_tag_blocked($t, $cfg['block'])) throw new NsfwError('#' . $t . ' steht auf einer Sperrliste.');
        if (!nsfw_x_tags_on()) throw new NsfwError($owner ? NSFW_X_TAGS_SETUP : 'Hashtags bei X sind gerade nicht freigegeben.');
        $tags = [$t]; $tagKey = '#' . $t;
    } elseif ($q !== '') {              // ein Konto aus der eigenen Liste
        $n = nsfw_x_name($q);
        if ($n === '') throw new NsfwError('Ungültiger X-Name.');
        $acc = array_values(array_filter($cfg['accounts'], fn($a) => strcasecmp($a['name'], $n) === 0));
        if (!$acc) throw new NsfwError('@' . $n . ' steht nicht in deiner Liste – unter ⚙ Einstellungen → X hinzufügen.');
        if (!nsfw_x_acc_on()) throw new NsfwError('X-Konten sind gerade nur für die Besitzerin freigegeben – Hashtags gehen weiter.');
        if (!nsfw_social_ready('x')) throw new NsfwError($owner ? NSFW_X_SETUP : 'X ist gerade nicht erreichbar.');
    } else {                            // alle gemischt: Konten (FxTwitter) + alle Hashtags in einer Abfrage (X-API)
        if (!$cfg['accounts'] && !$cfg['tags']) throw new NsfwError('Noch keine X-Konten oder Hashtags – unter ⚙ Einstellungen → X hinzufügen.');
        if ($cfg['accounts'] && nsfw_x_acc_on()) {
            if (nsfw_social_ready('x')) $acc = array_slice($cfg['accounts'], 0, NSFW_X_MIX);
            elseif ($page === 1) $notes[] = 'Konten: ' . ($owner ? NSFW_X_SETUP : 'X ist gerade nicht erreichbar.');
        }
        if ($cfg['tags']) {
            if (nsfw_x_tags_on()) { [$tags, $skip] = nsfw_x_tags_fit($cfg['tags'], $cfg['block']); if ($page === 1) $notes = array_merge($notes, $skip); $tagKey = '#'; }
            elseif ($page === 1) $notes[] = 'Hashtags: ' . ($owner ? NSFW_X_TAGS_SETUP : 'bei X gerade nicht freigegeben.');
        }
        if (!$acc && !$tags) {
            if ($cfg['accounts'] && !nsfw_x_acc_on() && !$cfg['tags']) throw new NsfwError('X-Konten sind gerade nur für die Besitzerin freigegeben.');
            if ($page > 1) return $none;
            throw new NsfwError(implode(' · ', array_slice($notes, 0, 3)) ?: 'X ist gerade nicht erreichbar.');
        }
    }
    $adult = $rating !== 'safe';
    $prev = $page > 1 ? nsfw_x_cursor_unpack($cursor) : [];
    if ($page > 1 && !$prev) return $none;
    $all = []; $next = []; $errors = []; $hidden = 0; $calls = 0;
    $take = function (array $items) use (&$all, &$hidden, $P, $cfg, $adult, $rating) {
        foreach ($items as $it) {
            if (!is_array($it)) continue;
            if (!$adult && !empty($it['nsfw'])) continue;   // doppelt gesichert (der Dienst filtert ohne adult=1 selbst)
            $p = nsfw_x_post($it, $P, $cfg['block'], $blocked);
            if ($p === null) { if ($blocked) $hidden++; continue; }
            if (!nsfw_allowed($p, $rating)) { $hidden++; continue; }
            $all[$p['key']] = $p;
        }
    };
    foreach ($acc as $a) {
        $key = strtolower($a['name']);
        if ($page > 1 && !isset($prev[$key])) continue;   // dieses Konto ist schon zu Ende
        $qs = ['type' => $a['media_only'] ? 'media' : 'statuses', 'limit' => 40] + ($page > 1 ? ['cursor' => $prev[$key]] : []);
        $calls++;
        [$code, $j] = nsfw_social_call('x', '/v1/fxtwitter/feed/' . rawurlencode($a['name']), $qs, $adult);
        if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) { $errors[] = '@' . $a['name'] . ': ' . nsfw_social_err('X', $code, $j, NSFW_X_SETUP); continue; }
        $c = (string)($j['cursor'] ?? '');
        if ($c !== '' && preg_match('/^[A-Za-z0-9_=-]{1,200}$/', $c) && ($j['items'] ?? []) !== []) $next[$key] = $c;
        $take($j['items']);
    }
    if ($tags && !($page > 1 && !isset($prev[$tagKey]))) {   // Hashtags: eine Abfrage (X-API, kostet – Budget im Dienst)
        $qs = ['type' => 'hashtags', 'q' => implode(' ', $tags), 'limit' => 25] + ($cfg['lang'] !== '' ? ['source' => $cfg['lang']] : []) + ($page > 1 ? ['cursor' => $prev[$tagKey]] : []);
        $calls++;
        [$code, $j] = nsfw_social_call('x', '/v1/x/search', $qs, $adult);
        $label = $tagKey === '#' ? 'Hashtags' : $tagKey;
        if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) $errors[] = $label . ': ' . nsfw_social_err('X', $code, $j, NSFW_X_TAGS_SETUP);
        else {
            $c = (string)($j['cursor'] ?? '');
            if ($c !== '' && preg_match('/^[A-Za-z0-9_=-]{1,200}$/', $c) && ($j['items'] ?? []) !== []) $next[$tagKey] = $c;
            $take($j['items']);
        }
    }
    if ($errors && !$all && count($errors) === $calls) throw new NsfwError($calls === 1 ? substr($errors[0], strpos($errors[0], ': ') + 2) : implode(' · ', array_slice($errors, 0, 3)));
    $all = array_values($all);
    usort($all, fn($a, $b) => strcmp((string)$b['created'], (string)$a['created']));
    return ['posts' => $all, 'more' => $next !== [], 'hidden' => $hidden, 'notes' => $page === 1 ? array_merge($notes, $errors) : [], 'cursor' => nsfw_x_cursor_pack($next)];
}

/** Für die Seite (window.NS.x) – nur aufrufen, wenn die Quelle für diese Person an ist. Budget nur für die Besitzerin. */
function nsfw_x_view(int $uid): array {
    $c = nsfw_x_cfg($uid);
    $owner = nsfw_social_owner();
    $tagsOn = nsfw_x_tags_on();
    $out = ['ready' => nsfw_social_ready('x'), 'hint' => $owner ? NSFW_X_SETUP : 'X ist gerade nicht erreichbar.', 'owner' => $owner, 'accounts' => $c['accounts'], 'block' => $c['block'],
            'acc_on' => nsfw_x_acc_on(), 'tags' => $c['tags'], 'lang' => $c['lang'], 'langs' => NSFW_X_LANGS, 'tags_on' => $tagsOn,
            'tags_hint' => $tagsOn ? '' : ($owner ? NSFW_X_TAGS_SETUP : 'Hashtags bei X sind gerade nicht freigegeben.')];
    if ($owner) $out['budget'] = nsfw_x_budget();
    return $out;
}
