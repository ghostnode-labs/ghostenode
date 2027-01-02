<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: Quelle „𝕏 X“ über die GhostSocial API (Anbieter „fxtwitter“: api.fxtwitter.com, MIT-Projekt FxEmbed eines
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
 *
 * Nitter (2026-12-07, Auftrag der Besitzerin – GRAUZONE, NUR FÜR SIE): Konten und Hashtags zusätzlich über Nitter-RSS fremder Instanzen
 * (Anbieter „nitter“ im Dienst, server/socialapi/lib/providers/nitter.js; docs/social-api.md 3.2b). Inoffiziell, X-Nutzungsbedingungen
 * berührt, unzuverlässig. Nur wenn ALLES gilt: Besitzerin (RootAdmin-Sitzung) mit ihrem Schlüssel, kein Not-Aus, Dienst meldet „nitter“ an
 * (Instanzen gesetzt, Freigabe besitzerin) UND 18+-Abruf (NSFW-Modus mit Inhalt ≠ „sicher“): RSS kennzeichnet sensible Inhalte nicht – im
 * SFW-Modus der Medien-Seite (Bewertung „general“) und bei „sicher“ wird Nitter nie gefragt (fehlende Angabe → verwerfen). Nie für andere
 * Konten, nie Bot/Discord/API (der Dienst nimmt dafür nur den Besitzerin-Schlüssel der Webseite an). Reihenfolge wählt die Besitzerin
 * („first“: nitter = Nitter zuerst – Vorgabe, greift nur mit Instanzen –, api = bisherige Wege zuerst); fällt die erste Quelle aus, kommt die
 * zweite. Cursor-Schlüssel mit „!“ davor gehören zu Nitter.
 */
require_once __DIR__ . '/nsfwsocial.php';

const NSFW_X_MAX = 25;
const NSFW_X_MIX = 8;   // „alle gemischt“: höchstens so viele Konten je Abruf
const NSFW_X_SETUP = 'X kommt über die GhostSocial API (FxTwitter – Grauzone). Auf dem Server als root: „ghostnode socialapi install“ und „ghostnode socialapi fxtwitter an“ (für alle: „… fxtwitter alle“).';
const NSFW_X_TAGS_MAX = 10;
const NSFW_X_QUERY_MAX = 480;   // Länge der ODER-Abfrage (X erlaubt 512; Rest für has:media -is:retweet lang:xx)
const NSFW_X_LANGS = ['' => 'alle Sprachen', 'de' => 'Deutsch', 'en' => 'Englisch', 'ja' => 'Japanisch', 'fr' => 'Französisch', 'es' => 'Spanisch'];
const NSFW_X_NITTER_QUERY_MAX = 190;   // Nitter erlaubt in der Suche höchstens 200 Zeichen (Rest für „ lang:xx“)
const NSFW_X_NITTER_NOTICE = 'X über Nitter: Grauzone – nur für dich. Inoffiziell über fremde Nitter-Instanzen (berührt die X-Nutzungsbedingungen); unzuverlässig – Instanzen kommen und gehen. Nur im NSFW-Modus: RSS kennzeichnet sensible Inhalte nicht.';
const NSFW_X_NITTER_SETUP = 'Nitter: auf dem Server als root „ghostnode nitter install“ (eigene Instanz, nur für dich) und „ghostnode nitter konto“ (X-Zweitkonto) – oder fremde Instanzen: „ghostnode socialapi nitter instanzen a.example,b.example“ und „ghostnode socialapi nitter besitzerin“.';
/** Gründe vom Dienst (error.reason / error.public, feste Wörter) → Text für die Besitzerin – nie für andere (Grauzonen-Details) */
const NSFW_X_NITTER_REASONS = [
    'local_no_sessions' => 'eigene Instanz ohne X-Konto – auf dem Server: „ghostnode nitter konto“',
    'local_rate_limited' => 'eigene Instanz: X bremst das hinterlegte Konto gerade – später erneut (oder zweites Konto: „ghostnode nitter konto“)',
    'local_offline' => 'eigene Instanz antwortet nicht – „ghostnode nitter status“',
    'local_error' => 'eigene Instanz liefert kein RSS – „ghostnode nitter status“',
    'public_blocked' => 'fremde Instanzen blockieren/zurückgestellt',
    'all_paused' => 'alle Instanzen gerade zurückgestellt – in ein paar Minuten erneut',
];
const NSFW_X_FIRST = ['nitter' => 'Nitter (Grauzone) zuerst – nur wenn Instanzen gesetzt', 'api' => 'Bisherige Wege zuerst (Konten: FxTwitter, Hashtags: offizielle X-API)'];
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
function nsfw_x_tag_blocked(string $t, array $block, ?array $list = null): bool {
    if (nsfw_social_blocked([], [$t], $block, $list) || nsfw_social_minor([], [], [$t])) return true;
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
    $first = is_string($c['first'] ?? null) && isset(NSFW_X_FIRST[$c['first']]) ? $c['first'] : 'nitter';
    return ['accounts' => array_slice(array_values($acc), 0, NSFW_X_MAX), 'block' => array_slice($block, 0, 200), 'tags' => $tags, 'lang' => $lang, 'first' => $first];
}

/** Liste speichern (CSRF/Recht prüft nsfw.php vorher). Ungültige Namen/Hashtags ⇒ nichts gespeichert. $tags/$lang null = unverändert. */
function nsfw_x_cfg_save(int $uid, string $json, string $block, ?string $tags = null, ?string $lang = null, ?string $first = null): array {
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
    $fi = $old['first'];
    if ($first !== null) {   // Reihenfolge der Quellen: nur die Besitzerin (Nitter gibt es nur für sie)
        if (!nsfw_social_owner()) throw new NsfwError('Nur die Besitzerin wählt die Reihenfolge der X-Quellen.');
        if (!isset(NSFW_X_FIRST[$first])) throw new NsfwError('Ungültige Reihenfolge.');
        $fi = $first;
    }
    set_setting('nsfw_x_' . $uid, json_encode(['accounts' => array_values($acc), 'block' => $words, 'tags' => $tl, 'lang' => $lg, 'first' => $fi], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    audit('NSFW-Galerie: X-Konten gespeichert', count($acc) . ' Konten, ' . count($tl) . ' Hashtags, ' . count($words) . ' Sperrwörter');
    return nsfw_x_cfg($uid);
}

/** Beitrag der GhostSocial API → Galerie-Format; null = verwerfen ($blocked = true bei Sperrliste) */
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
    $full = trim((string)($it['description'] ?? '')); $text = mb_substr($full, 0, 500);
    $alts = array_map(fn($x) => is_array($x) ? (string)($x['alt'] ?? '') : '', array_values((array)($it['media'] ?? [])));
    preg_match_all('/[#＃]([\p{L}\p{N}_]+)/u', $full . ' ' . implode(' ', $alts), $found);
    if (array_filter($alts, fn($a) => mb_strlen($a) >= 3995) || nsfw_social_minor(array_merge([$full, (string)($it['author']['name'] ?? '')], $alts), [$handle], $found[1] ?? [])) { $blocked = true; return null; }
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
        $n = $k !== '' && $k[0] === '!' ? '!' : '';   // „!“ = Cursor von Nitter
        $k = substr($k, strlen($n));
        if ($k === '') continue;
        $ok = $k === '#' || ($k[0] === '#' ? nsfw_x_tag(substr($k, 1)) === substr($k, 1) : nsfw_x_name($k) !== '');
        if ($ok && is_string($v) && preg_match('/^[A-Za-z0-9_=-]{1,200}$/', $v)) $out[$n . ($k[0] === '#' ? $k : strtolower($k))] = $v;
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

/**
 * Nitter (Grauzone) für diese Anfrage? NUR Besitzerin mit ihrem Schlüssel, kein Not-Aus, Dienst meldet „nitter“ mit Freigabe besitzerin
 * (also Instanzen gesetzt) – und nur für 18+-Abrufe ($adult): im SFW-Modus und bei „sicher“ nie (RSS hat kein Sensibel-Kennzeichen).
 */
function nsfw_x_nitter_ready(): bool {
    if (!nsfw_social_owner() || nsfw_social_panic() || !sa_ready() || sa_cfg()['owner'] === '') return false;
    return nsfw_social_sa_access('nitter') === 'besitzerin';
}
function nsfw_x_nitter_on(bool $adult): bool { return $adult && nsfw_x_nitter_ready(); }
/** Abruf über Nitter: immer mit 18+ und dem Besitzerin-Schlüssel (sa_call prüft die RootAdmin-Sitzung selbst noch einmal) */
function nsfw_x_nitter_call(string $path, array $query): array {
    if (!nsfw_x_nitter_on(true)) return [403, ['ok' => false, 'error' => ['code' => 'forbidden']]];
    return sa_call($path, $query + ['adult' => 1], ['owner' => true, 'timeout' => 25]);
}
/** Fehler einer Nitter-Abfrage als Text für die Besitzerin: mit Grund vom Dienst (eigene Instanz / fremde Instanzen), sonst wie alle Quellen */
function nsfw_x_nitter_err(int $code, array $j): string {
    $e = is_array($j['error'] ?? null) ? $j['error'] : [];
    $why = [];
    foreach (['reason', 'public'] as $k) {
        $r = is_string($e[$k] ?? null) ? $e[$k] : '';
        if (isset(NSFW_X_NITTER_REASONS[$r]) && !in_array(NSFW_X_NITTER_REASONS[$r], $why, true)) $why[] = NSFW_X_NITTER_REASONS[$r];
    }
    if ($why && nsfw_social_owner()) return 'Nitter: ' . implode('; ', $why) . '.';
    return nsfw_social_err('X (Nitter)', $code, $j, NSFW_X_NITTER_SETUP);
}
/** Instanzen + Status aus dem Dienst (nur Rechnernamen, Zustand, Zeiten, Fehlercode) – nur für die Besitzerin, sonst [] */
function nsfw_x_nitter_status(): array {
    if (!nsfw_social_owner()) return [];
    $pr = nsfw_social_rows()['nitter'] ?? null;
    $out = [];
    foreach (is_array($pr) ? array_slice((array)($pr['instances'] ?? []), 0, 10) : [] as $i) {
        $local = is_array($i) && !empty($i['local']);   // eigene Instanz: genau 127.0.0.1:<Port>
        if (!is_array($i) || !is_string($i['host'] ?? null) || !preg_match($local ? '/^127\.0\.0\.1:[1-9][0-9]{3,4}$/' : '/^[a-z0-9.-]{4,253}$/', $i['host'])) continue;
        $t = fn($k) => is_string($i[$k] ?? null) && preg_match('/^[0-9T:.\-Z]{0,30}$/', $i[$k]) ? $i[$k] : '';
        $out[] = ['host' => $i['host'], 'local' => $local, 'state' => in_array($i['state'] ?? '', ['ok', 'fehler', 'zurueckgestellt', 'unbekannt'], true) ? $i['state'] : 'unbekannt',
                  'last_ok' => $t('last_ok'), 'last_fail' => $t('last_fail'), 'error' => preg_replace('/[^a-z0-9_]/', '', (string)($i['error'] ?? '')),
                  'retry_after' => max(0, min(86400, (int)($i['retry_after'] ?? 0)))];
    }
    return $out;
}

/** Hashtags für eine Abfrage: Sperrlisten raus (vor jedem Abruf – kostet nichts), dann so viele, wie in eine Abfrage passen → [tags, notes] */
function nsfw_x_tags_fit(array $tags, array $block, int $max = NSFW_X_QUERY_MAX): array {
    $ok = []; $notes = []; $len = 0;
    foreach ($tags as $t) {
        if (nsfw_x_tag_blocked($t, $block)) { $notes[] = '#' . $t . ' steht auf einer Sperrliste – übersprungen.'; continue; }
        $add = intdiv(strlen((string)mb_convert_encoding('#' . $t, 'UTF-16LE', 'UTF-8')), 2) + ($ok ? 4 : 0) + (count($ok) === 1 ? 2 : 0);   // Länge wie bei X (UTF-16), „ OR “ und Klammern
        if ($len + $add > $max) { $notes[] = '#' . $t . ' passt nicht mehr in eine Abfrage – übersprungen.'; continue; }
        $ok[] = $t; $len += $add;
    }
    return [$ok, $notes];
}

/** Suche für nsfw_search(): $q = Konto, „#hashtag“ aus der eigenen Liste oder leer = alle gemischt → ['posts', 'more', 'hidden', 'notes', 'cursor', 'why'] */
function nsfw_x_search(array $P, string $q, string $rating, int $page, int $limit, string $cursor = '', ?int $uid = null): array {
    $none = ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => ''];
    if (!nsfw_social_on('x')) throw new NsfwError('Unbekannte Bilder-Quelle.');
    if (nsfw_social_panic()) return $none;
    $cfg = nsfw_x_cfg($uid ?? nsfw_uid());
    $owner = nsfw_social_owner();
    $adult = $rating !== 'safe';
    $nit = nsfw_x_nitter_on($adult && $rating !== 'general');   // Nitter (Grauzone): nur Besitzerin, nur NSFW-Modus mit 18+-Abruf („general“ = SFW-Modus der Medien-Seite)
    $nFirst = $nit && $cfg['first'] === 'nitter';
    $fxOk = nsfw_x_acc_on() && nsfw_social_ready('x');      // Konten über FxTwitter
    $apiOk = nsfw_x_tags_on();                             // Hashtags über die offizielle X-API
    $nitHint = $owner && !$nit && nsfw_x_nitter_ready() ? ' (Nitter gibt es nur im NSFW-Inhalt – RSS kennzeichnet nichts.)' : '';
    $q = trim($q);
    $acc = []; $tags = []; $ntags = []; $tagKey = ''; $notes = [];
    if ($q !== '' && $q[0] === '#') {   // ein Hashtag aus der eigenen Liste
        $t = nsfw_x_tag($q);
        if ($t === '') throw new NsfwError('Ungültiger Hashtag.');
        if (!in_array($t, $cfg['tags'], true)) throw new NsfwError('#' . $t . ' steht nicht in deiner Liste – unter Einstellungen → X hinzufügen.');
        if (nsfw_x_tag_blocked($t, $cfg['block'])) throw new NsfwError('#' . $t . ' steht auf einer Sperrliste.');
        if (!$apiOk && !$nit) throw new NsfwError(($owner ? NSFW_X_TAGS_SETUP : 'Hashtags bei X sind gerade nicht freigegeben.') . $nitHint);
        $tags = $apiOk ? [$t] : []; $ntags = $nit ? [$t] : []; $tagKey = '#' . $t;
    } elseif ($q !== '') {              // ein Konto aus der eigenen Liste
        $n = nsfw_x_name($q);
        if ($n === '') throw new NsfwError('Ungültiger X-Name.');
        $acc = array_values(array_filter($cfg['accounts'], fn($a) => strcasecmp($a['name'], $n) === 0));
        if (!$acc) throw new NsfwError('@' . $n . ' steht nicht in deiner Liste – unter Einstellungen → X hinzufügen.');
        if (!nsfw_x_acc_on() && !$nit) throw new NsfwError('X-Konten sind gerade nur für die Besitzerin freigegeben – Hashtags gehen weiter.');
        if (!$fxOk && !$nit) throw new NsfwError(($owner ? NSFW_X_SETUP : 'X ist gerade nicht erreichbar.') . $nitHint);
    } else {                            // alle gemischt: Konten (FxTwitter/Nitter) + alle Hashtags in einer Abfrage (X-API/Nitter)
        if (!$cfg['accounts'] && !$cfg['tags']) throw new NsfwError('Noch keine X-Konten oder Hashtags – unter Einstellungen → X hinzufügen.');
        if ($cfg['accounts'] && (nsfw_x_acc_on() || $nit)) {
            if ($fxOk || $nit) $acc = array_slice($cfg['accounts'], 0, NSFW_X_MIX);
            elseif ($page === 1) $notes[] = 'Konten: ' . ($owner ? NSFW_X_SETUP : 'X ist gerade nicht erreichbar.');
        }
        if ($cfg['tags']) {
            if ($apiOk || $nit) {
                [$tags, $skip] = nsfw_x_tags_fit($cfg['tags'], $cfg['block']);
                [$ntags, $nskip] = $nit ? nsfw_x_tags_fit($cfg['tags'], $cfg['block'], NSFW_X_NITTER_QUERY_MAX) : [[], []];
                if (!$apiOk) $tags = [];
                if ($page === 1) $notes = array_merge($notes, $nFirst || !$apiOk ? $nskip : $skip);
                $tagKey = '#';
            } elseif ($page === 1) $notes[] = 'Hashtags: ' . ($owner ? NSFW_X_TAGS_SETUP : 'bei X gerade nicht freigegeben.');
        }
        if (!$acc && !$tags && !$ntags) {
            if ($cfg['accounts'] && !nsfw_x_acc_on() && !$cfg['tags']) throw new NsfwError('X-Konten sind gerade nur für die Besitzerin freigegeben.');
            if ($page > 1) return $none;
            throw new NsfwError(implode(' · ', array_slice($notes, 0, 3)) ?: 'X ist gerade nicht erreichbar.');
        }
    }
    $prev = $page > 1 ? nsfw_x_cursor_unpack($cursor) : [];
    if ($page > 1 && !$prev) return $none;
    $all = []; $next = []; $errors = []; $hidden = 0; $units = 0; $why = [];   // $why: warum Nitter nichts lieferte (nur Besitzerin)
    $take = function (array $items) use (&$all, &$hidden, $P, $cfg, $adult, $rating, $nit) {
        foreach ($items as $it) {
            if (!is_array($it)) continue;
            if (!$adult && !empty($it['nsfw'])) continue;   // doppelt gesichert (der Dienst filtert ohne adult=1 selbst)
            if (!$nit && is_array($it['platform'] ?? null) && ($it['platform']['via'] ?? '') === 'nitter') continue;   // Nitter-Beiträge nie außerhalb des NSFW-Abrufs der Besitzerin
            $p = nsfw_x_post($it, $P, $cfg['block'], $blocked);
            if ($p === null) { if ($blocked) $hidden++; continue; }
            if (!nsfw_allowed($p, $rating)) { $hidden++; continue; }
            $all[$p['key']] = $p;
        }
    };
    /**
     * Eine Einheit (ein Konto bzw. die Hashtag-Abfrage) aus den Kandidaten in Reihenfolge: Seite 1 → erste, die antwortet; weitere Seiten →
     * nur die Quelle, deren Cursor vorliegt („!“ = Nitter). $cands: [[nitter?, Bezeichnung, fn(?cursor) → [code, json], Einrichtungs-Hinweis]]
     */
    $unit = function (string $key, string $label, array $cands) use (&$units, &$errors, &$next, &$why, $prev, $page, $take) {
        $cur = null;
        if ($page > 1) {
            $pick = [];
            foreach ($cands as $c) { $k = ($c[0] ? '!' : '') . $key; if (isset($prev[$k])) { $pick = [$c]; $cur = $prev[$k]; break; } }
            if (!$pick) return;   // diese Einheit ist schon zu Ende
            $cands = $pick;
        }
        if (!$cands) return;
        $units++;
        $errs = [];
        foreach ($cands as [$isN, $src, $fn, $setup]) {
            [$code, $j] = $fn($cur);
            if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) {
                $e = $isN ? nsfw_x_nitter_err($code, $j) : nsfw_social_err($src, $code, $j, $setup);
                if ($isN && !in_array($label . ' – ' . $e, $why, true)) $why[] = $label . ' – ' . $e;
                $errs[] = $e; continue;
            }
            if ($isN && $j['items'] === [] && $page === 1) $why[] = $label . ' – Nitter antwortet, aber ohne Beiträge.';
            $c = (string)($j['cursor'] ?? '');
            if ($c !== '' && preg_match('/^[A-Za-z0-9_=-]{1,200}$/', $c) && ($j['items'] ?? []) !== []) $next[($isN ? '!' : '') . $key] = $c;
            $take($j['items']);
            return;
        }
        $errors[] = $label . ': ' . implode(' / ', $errs);
    };
    $ord = fn(?array $official, ?array $nitter) => array_values(array_filter($nFirst ? [$nitter, $official] : [$official, $nitter]));
    foreach ($acc as $a) {
        $key = strtolower($a['name']); $type = $a['media_only'] ? 'media' : 'statuses';
        $fx = $fxOk ? [false, 'X', fn(?string $cur) => nsfw_social_call('x', '/v1/fxtwitter/feed/' . rawurlencode($a['name']), ['type' => $type, 'limit' => 40] + ($cur !== null ? ['cursor' => $cur] : []), $adult), NSFW_X_SETUP] : null;
        $nt = $nit ? [true, 'X (Nitter)', fn(?string $cur) => nsfw_x_nitter_call('/v1/nitter/feed/' . rawurlencode($a['name']), ['type' => $type] + ($cur !== null ? ['cursor' => $cur] : [])), NSFW_X_NITTER_SETUP] : null;
        $unit($key, '@' . $a['name'], $ord($fx, $nt));
    }
    if ($tags || $ntags) {   // Hashtags: eine Abfrage (X-API kostet – Budget im Dienst; Nitter: Grauzone)
        $api = $tags ? [false, 'X', fn(?string $cur) => nsfw_social_call('x', '/v1/x/search', ['type' => 'hashtags', 'q' => implode(' ', $tags), 'limit' => 25] + ($cfg['lang'] !== '' ? ['source' => $cfg['lang']] : []) + ($cur !== null ? ['cursor' => $cur] : []), $adult), NSFW_X_TAGS_SETUP] : null;
        $nt = $ntags ? [true, 'X (Nitter)', fn(?string $cur) => nsfw_x_nitter_call('/v1/nitter/search', ['type' => 'hashtags', 'q' => implode(' ', $ntags)] + ($cfg['lang'] !== '' ? ['source' => $cfg['lang']] : []) + ($cur !== null ? ['cursor' => $cur] : [])), NSFW_X_NITTER_SETUP] : null;
        $unit($tagKey, $tagKey === '#' ? 'Hashtags' : $tagKey, $ord($api, $nt));
    }
    if ($errors && !$all && count($errors) === $units) throw new NsfwError($units === 1 ? substr($errors[0], strpos($errors[0], ': ') + 2) : implode(' · ', array_slice($errors, 0, 3)));
    $all = array_values($all);
    usort($all, fn($a, $b) => strcmp((string)$b['created'], (string)$a['created']));
    return ['posts' => $all, 'more' => $next !== [], 'hidden' => $hidden, 'notes' => $page === 1 ? array_merge($notes, $errors) : [], 'cursor' => nsfw_x_cursor_pack($next),
            'why' => $owner && $page === 1 ? array_slice($why, 0, 4) : []];   // „Nichts gefunden“: welche Quelle, welcher Grund – nur die Besitzerin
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
    if ($owner && is_array(nsfw_social_rows()['nitter'] ?? null) && !nsfw_social_panic()) {   // Nitter (Grauzone): nur die Besitzerin sieht es überhaupt
        $ready = nsfw_x_nitter_ready();
        $out['nitter'] = ['ready' => $ready, 'notice' => NSFW_X_NITTER_NOTICE, 'setup' => NSFW_X_NITTER_SETUP, 'first' => $c['first'], 'firsts' => NSFW_X_FIRST,
                          'instances' => nsfw_x_nitter_status()];
        if ($ready) { $out['tags_on'] = true; $out['tags_hint'] = ''; }   // Hashtags gehen dann auch ohne X-API (im NSFW-Inhalt)
    }
    return $out;
}
