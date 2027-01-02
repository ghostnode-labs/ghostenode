<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser, Etappe 1: verbinden und LESEN (ghostsky.php). Eigene Umsetzung; Aufrufe und Felder nach den Lexicons app.bsky.*
 * (nur nachgelesen). Abrufe und Token: inc/modules/atproto_client.php – hier nur Zugang, Filter und Darstellung.
 *
 *  - Zugang: gsw_may() – die EINE Stelle (heute nur das echte Konto der Besitzerin, Anmeldung mit 2FA).
 *  - Der Server baut alle Ausschnitte selbst (alles entwertet); der Browser schickt nur eigene Aktionsnamen und Kennungen (DID/rkey),
 *    nie eine NSID oder Adresse. Texte fremder Leute stehen in data-no-i18n.
 *  - Inhalte: !hide/!takedown und eigene Stumm-/Block-Angaben nie. Die feste Sperre zum Schutz Minderjähriger (searchblock.php) gilt für
 *    jeden Text, Namen und Tag, mit oder ohne Label, auch für Suchbegriffe und Trends. 18+-Labels nur mit vollem 18+-Tor UND eigenem
 *    Schalter (Standard aus), dann zusätzlich mit dem Filter wie bei nsfwbluesky. Weggelassenes wird nur neutral gezählt.
 */
require_once __DIR__ . '/atproto_client.php';
require_once __DIR__ . '/searchblock.php';   // sb_blocked(): feste Sperre zum Schutz Minderjähriger, für ALLES, immer
require_once __DIR__ . '/ghostsky_prefs.php';    // stumme Wörter, ausgeblendete Beiträge, Feeds
require_once __DIR__ . '/ghostsky_profile.php';  // Profil, Stummschalten, Blockieren, Melden
require_once __DIR__ . '/ghostsky_lists.php';    // Listen, Sperrlisten, Starterpakete
require_once __DIR__ . '/ghostsky_labels.php';   // Label-Dienste
require_once __DIR__ . '/ghostsky_live.php';     // Live-Status
require_once __DIR__ . '/../core/roles.php';
require_once __DIR__ . '/../core/twofa.php';
require_once __DIR__ . '/../core/uiicons.php';

/** Label-Werte, die nur hinter dem 18+-Tor erscheinen (Selbst-Labels und Moderation) */
const GSW_ADULT = ['porn', 'sexual', 'nudity', 'graphic-media', 'sexual-figurative', 'gore', 'corpse', 'nsfl', 'nsfw', 'adult'];
/** Label-Werte, die eingeklappt erscheinen */
const GSW_WARN = ['!warn', 'self-harm', 'sensitive', 'threat', 'intolerant', 'rude', 'extremist', 'violence', 'harassment', 'animal-cruelty'];
/** Stil und Skript: liegen in inc/ (vom Webserver gesperrt) und kommen nur über ghostsky.php?datei=… */
const GSW_DATEIEN = ['stil' => ['seite.css', 'text/css; charset=utf-8'], 'skript' => ['seite.js', 'text/javascript; charset=utf-8'],
    'schreiben' => ['schreiben.js', 'text/javascript; charset=utf-8'], 'medien' => ['medien.js', 'text/javascript; charset=utf-8'], 'ordnung' => ['ordnung.js', 'text/javascript; charset=utf-8']];
const GSW_CDN = ['cdn.bsky.app', 'video.bsky.app'];
const GSW_PAGE = 30;
// ---------------------------------------------------------------- Zugang
/** Darf diese Person GhostSky im Browser? Nur das echte Konto der Besitzerin mit 2FA in dieser Sitzung – nie Vorschau, API, Bot. */
function gsw_may(?array $u): bool {
    return $u !== null && !empty($u['id']) && empty($u['preview']) && empty($GLOBALS['__log_admin_ctx']) && empty($GLOBALS['__vg_via_api'])
        && roles_is_real_owner($u) && twofa_admin_ok($u);
}
/** Dieselbe Regel für Hintergrund-Läufe (GhostPush), ohne Sitzung: Konto aktiv, Besitzerin, Zwei-Faktor eingerichtet */
function gsw_may_bg(int $uid): bool {
    try {
        require_once __DIR__ . '/../core/webauthn.php';
        $u = user_load($uid);
        return $u !== null && !empty($u['active']) && !user_expired($u) && empty($u['service_account']) && roles_is_real_owner($u) && user_has_2fa($u);
    } catch (Throwable $e) { error_log('ghostsky (zugang): ' . get_class($e)); return false; }
}
function gsw_datei_stand(string $name): int { return (int)@filemtime(APP_ROOT . '/inc/data/ghostsky/' . GSW_DATEIEN[$name][0]); }
/** Aufrufer hat den Zugang schon geprüft; nur feste Namen */
function gsw_datei(mixed $name): void {
    while (ob_get_level() > 0 && @ob_end_clean());
    if (!is_string($name) || !isset(GSW_DATEIEN[$name])) { http_response_code(404); return; }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    [$datei, $typ] = GSW_DATEIEN[$name];
    header_remove('Pragma'); header_remove('Expires');
    header('Content-Type: ' . $typ);
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile(APP_ROOT . '/inc/data/ghostsky/' . $datei);
}
/** volles 18+-Tor offen? */
function gsw_adult_open(array $u): bool {
    try {
        require_once __DIR__ . '/age18acc.php';
        require_once __DIR__ . '/nsfwsocial.php';
        return !nsfw_social_panic() && v18_allowed($u);
    } catch (Throwable $e) { error_log('ghostsky (tor): ' . get_class($e)); return false; }
}
function gsw_adult_on(array $u): bool { return setting('gsw_adult_' . (int)$u['id'], '0') === '1' && gsw_adult_open($u); }
/** neutraler Eintrag im allgemeinen Protokoll (ohne Dienst) */
function gsw_log(array $u, string $level = 'security'): void { audit('Persönliche Einstellung geändert', '', $level, $u); }

/** gewähltes Konto (Nummer) oder 0 */
function gsw_account(int $uid): int {
    $list = atpc_accounts($uid);
    $sel = (int)setting('gsw_acc_' . $uid, '0');
    foreach ($list as $a) if ($a['id'] === $sel) return $sel;
    return $list ? $list[0]['id'] : 0;
}

/** alles, was beim Darstellen gebraucht wird */
function gsw_ctx(array $u, int $acc): array {
    $uid = (int)$u['id'];
    $adult = gsw_adult_on($u);
    $block = [];
    if ($adult) {   // Filter vor dem ersten Beitrag laden – schlägt das fehl, gibt es keine Ausgabe statt ungefiltert
        require_once __DIR__ . '/nsfw.php';
        require_once __DIR__ . '/nsfwbluesky.php';
        $block = nsfw_bsky_cfg($uid)['block'];
    }
    $badges = []; $labeler = '';
    try {
        require_once __DIR__ . '/ghostlabels.php';
        if ($c = lbl_conf()) { $labeler = $c['did']; foreach (lbl_defs() as $val => $d) $badges[$val] = (string)$d['name_de']; }
    } catch (Throwable $e) { error_log('ghostsky (abzeichen): ' . get_class($e)); }
    $translate = false;
    try { require_once __DIR__ . '/ghosttranslate.php'; $translate = gt_may($u) && gt_enabled(); } catch (Throwable $e) { error_log('ghostsky (übersetzen): ' . get_class($e)); }
    $row = atpc_load($uid, $acc);
    unset($GLOBALS['__gsla'][$uid . '_' . $acc]);   // Stand der Label-Dienste je Anfrage neu
    $mode = $row['state'] === 'ok' ? atpc_mode($uid, $acc) : ['write' => false, 'generic' => false];
    return ['user' => $u, 'write' => $mode['write'], 'generic' => $mode['generic'], 'mit' => $row['state'] === 'ok' && atpc_mit($uid, $acc), 'ord' => $row['state'] === 'ok' && atpc_ord($uid, $acc), 'handle' => (string)$row['handle'], 'uid' => $uid, 'acc' => $acc, 'me' => (string)$row['did'], 'adult' => $adult, 'block' => $block,
        'badges' => $badges, 'labeler' => $labeler, 'translate' => $translate, 'hidden' => 0];
}
function gsw_get(array $ctx, string $nsid, array $p = []): array {
    return atpc_xrpc($ctx['uid'], $ctx['acc'], $nsid, $p, $nsid === 'app.bsky.actor.getPreferences' || $nsid === 'app.bsky.labeler.getServices' ? $ctx['labeler'] : gsla_accept($ctx));
}

// ---------------------------------------------------------------- Prüfen
/** aktive Label-Werte aus Label-Listen (abgelaufene und zurückgenommene nicht) */
function gsw_labels(array ...$lists): array {
    $o = [];
    foreach ($lists as $l) foreach ($l as $x) {
        if (!is_array($x) || !is_string($x['val'] ?? null) || !empty($x['neg'])) continue;
        // unlesbares Ablaufdatum: das Label gilt weiter
        if (!empty($x['exp']) && ($t = strtotime(gsw_str($x['exp']))) !== false && $t < time()) continue;
        $o[strtolower($x['val'])] = true;
    }
    return array_keys($o);
}
function gsw_arr(mixed $v): array { return is_array($v) ? $v : []; }
function gsw_str(mixed $v): string { return is_string($v) ? $v : ''; }
/** selbst stummgeschaltet oder blockiert (in beide Richtungen) */
function gsw_viewer_hidden(array $actor): bool {
    $v = gsw_arr($actor['viewer'] ?? null);
    return !empty($v['muted']) || !empty($v['mutedByList']) || !empty($v['blockedBy']) || !empty($v['blocking']) || !empty($v['blockingByList']);
}
/** 'ok' · 'hide' (nie zeigen) · 'adult' (18+ aus) · 'minor' (Schutzfilter) */
function gsw_verdict(array $labels, array $texts, array $names, array $tags, array $ctx): string {
    if (array_intersect($labels, ['!hide', '!takedown'])) return 'hide';
    // Schutz Minderjähriger: immer, auch ohne jedes Label; Texte, Namen und Tags einzeln und Texte + Tags zusammen (sonst reicht es, sie aufzuteilen)
    $all = array_filter(array_merge($texts, $tags), fn($x) => trim((string)$x) !== '');
    foreach (array_merge($texts, $names, $tags, count($tags) > 1 ? [implode(' ', $tags)] : [], count($all) > 1 ? [implode("\n", $all)] : []) as $s) if (trim((string)$s) !== '' && sb_blocked((string)$s)) return 'minor';
    if (!array_intersect($labels, GSW_ADULT)) return 'ok';
    if (!$ctx['adult']) return 'adult';
    return nsfw_bsky_blocked(array_values(array_filter($texts, 'strlen')), array_values(array_filter($names, 'strlen')), array_values(array_filter($tags, 'strlen')), $ctx['block']) ? 'minor' : 'ok';
}
/** Konto (ProfileView*) */
function gsw_actor_verdict(array $a, array $ctx): string {
    if (gsw_viewer_hidden($a)) return 'hide';
    $v = gsw_verdict(gsla_labels($ctx, gsw_str($a['did'] ?? ''), gsw_arr($a['labels'] ?? null)), [gsw_str($a['displayName'] ?? ''), gsw_str($a['description'] ?? '')], [gsw_str($a['handle'] ?? '')], [], $ctx);
    return $v === 'ok' && gsla_rule($ctx, gsw_str($a['did'] ?? ''), gsw_arr($a['labels'] ?? null)) === 'hide' ? 'hide' : $v;
}
/** Texte der Anhänge eines Beitrags (ohne das Zitat – das prüft sich selbst) */
function gsw_embed_texts(array $e): array {
    $o = [];
    foreach (['images', 'items'] as $k) foreach (gsw_arr($e[$k] ?? null) as $i) $o[] = gsw_str(gsw_arr($i)['alt'] ?? '');
    $o[] = gsw_str($e['alt'] ?? '');
    $x = gsw_arr($e['external'] ?? null);
    array_push($o, gsw_str($x['title'] ?? ''), gsw_str($x['description'] ?? ''), gsw_str($x['uri'] ?? ''));
    if (is_array($e['media'] ?? null)) $o = array_merge($o, gsw_embed_texts($e['media']));
    return $o;
}
function gsw_record_tags(array $rec): array {
    $t = array_values(array_filter(gsw_arr($rec['tags'] ?? null), 'is_string'));
    foreach (gsw_arr($rec['facets'] ?? null) as $f) foreach (gsw_arr(gsw_arr($f)['features'] ?? null) as $x) if (is_string(gsw_arr($x)['tag'] ?? null)) $t[] = $x['tag'];
    return $t;
}
/** alle Labels eines Beitrags: am Beitrag, am Konto, selbst gesetzt; 18+-Labels der Dienste zählen als „porn“ */
function gsw_post_labels(array $p, array $ctx): array {
    $rec = gsw_arr($p['record'] ?? $p['value'] ?? null);
    $a = gsw_arr($p['author'] ?? null);
    $o = gsla_labels($ctx, gsw_str($a['did'] ?? ''), gsw_arr($p['labels'] ?? null), gsw_arr($a['labels'] ?? null));
    return array_merge($o, gsw_labels(gsw_arr(gsw_arr($rec['labels'] ?? null)['values'] ?? null)));
}
/** Labels für gsw_warn_wrap(): dazu „Warnen“ aus den Label-Diensten */
function gsw_post_warn(array $p, array $ctx): array { return array_merge(gsw_post_labels($p, $ctx), gsw_post_rule($p, $ctx) === 'warn' ? ['!warn'] : []); }
function gsw_warn_wrap(string $html, array $labels): string {
    return array_intersect($labels, GSW_WARN) ? '<details class="gsw-warn"><summary>Mit Warnhinweis – anzeigen</summary>' . $html . '</details>' : $html;
}
/** Beitrag (PostView) bzw. zitierter Eintrag (viewRecord, dann liegt der Text unter „value“) */
function gsw_post_verdict(array $p, array $ctx): string {
    $a = gsw_arr($p['author'] ?? null);
    if (gsw_viewer_hidden($a)) return 'hide';
    $rec = gsw_arr($p['record'] ?? $p['value'] ?? null);
    $labels = gsw_post_labels($p, $ctx);
    $embeds = gsw_arr($p['embed'] ?? null) ? [gsw_arr($p['embed'])] : array_filter(gsw_arr($p['embeds'] ?? null), 'is_array');
    $texts = [gsw_str($rec['text'] ?? ''), gsw_str($a['displayName'] ?? '')];
    foreach ($embeds as $e) $texts = array_merge($texts, gsw_embed_texts($e));
    $v = gsw_verdict($labels, $texts, [gsw_str($a['handle'] ?? '')], gsw_record_tags($rec), $ctx);
    return $v === 'ok' && gsw_post_rule($p, $ctx) === 'hide' ? 'hide' : $v;
}
/** Regel der abonnierten Label-Dienste zu einem Beitrag (Beitrag und Konto) */
function gsw_post_rule(array $p, array $ctx): string {
    $a = gsw_arr($p['author'] ?? null);
    return gsla_rule($ctx, gsw_str($a['did'] ?? ''), gsw_arr($p['labels'] ?? null), gsw_arr($a['labels'] ?? null));
}

// ---------------------------------------------------------------- Kennungen
/** at://did/sammlung/rkey → [did, sammlung, rkey] oder null */
function gsw_parts(string $uri): ?array {
    if (!preg_match('#^at://(did:[a-z0-9:.%-]{1,200})/([a-zA-Z0-9.-]{3,190})/([A-Za-z0-9._~:-]{1,512})$#D', $uri, $m)) return null;
    return [$m[1], $m[2], $m[3]];
}
/** data-Angaben für einen Verweis */
function gsw_ref(string $uri): string {
    $p = gsw_parts($uri);
    return $p ? ' data-did="' . e($p[0]) . '" data-rkey="' . e($p[2]) . '"' : '';
}
function gsw_uri_from(array $in, string $coll): string {
    $did = gsw_str($in['did'] ?? ''); $rkey = gsw_str($in['rkey'] ?? '');
    if (!atp_valid_did($did) || !preg_match('/^[A-Za-z0-9._~:-]{1,512}$/D', $rkey) || $rkey === '.' || $rkey === '..') throw new AtpcError('Unbekannte Aktion.');
    return 'at://' . $did . '/' . $coll . '/' . $rkey;
}
function gsw_actor_in(array $in): string {
    $a = gsw_str($in['actor'] ?? '');
    if (!atp_valid_did($a) && !atp_valid_handle($a)) throw new AtpcError('Unbekannte Aktion.');
    return $a;
}
function gsw_cursor(array $in): string {
    $c = gsw_str($in['cursor'] ?? '');
    if ($c !== '' && (strlen($c) > 1000 || !preg_match('/^[\x20-\x7e]+$/D', $c))) throw new AtpcError('Unbekannte Aktion.');
    return $c;
}

// ---------------------------------------------------------------- Bausteine
/** nur http/https, ohne Zugangsdaten, Steuer- und unsichtbare Zeichen (auch Schreibrichtung) */
function gsw_url_ok(string $u): bool {
    if (strlen($u) > 2000 || preg_match('#^https?://[^\x00-\x20\x7f"\'<>\\\\`]+$#Di', $u) !== 1 || preg_match('/[\p{C}\p{Z}]/u', $u) !== 0) return false;
    $p = parse_url($u);
    return is_array($p) && !empty($p['host']) && !isset($p['user']) && !isset($p['pass']);
}
/** Nennt der Linktext eine andere Domain als das Ziel? → der echte Rechner, sonst '' */
function gsw_fremder_host(string $text, string $url): string {
    $norm = fn(string $h) => preg_replace('/^www\./', '', strtolower($h));
    $host = (string)parse_url($url, PHP_URL_HOST);
    if (!preg_match_all('/(?:[\p{L}\p{N}_-]+\.)+\p{L}{2,}/u', (string)preg_replace(['#https?://#i', '#/\S*#u'], ['', ''], $text), $m)) return '';
    foreach ($m[0] as $d) if ($norm($d) !== $norm($host)) return $host;
    return '';
}
function gsw_link(string $url, string $inner, string $class = ''): string {
    if (!gsw_url_ok($url)) return $inner;
    return '<a' . ($class !== '' ? ' class="' . e($class) . '"' : '') . ' href="' . e($url) . '" target="_blank" rel="noopener noreferrer">' . $inner . '</a>';
}
/** Bild-/Video-Adresse nur von den Bluesky-Rechnern */
function gsw_cdn(mixed $u): string {
    $u = gsw_str($u);
    if ($u === '' || strlen($u) > 2000 || preg_match('/["\'<>\s\\\\`]/', $u)) return '';
    $p = parse_url($u);
    return is_array($p) && ($p['scheme'] ?? '') === 'https' && !isset($p['user']) && !isset($p['port']) && in_array($p['host'] ?? '', GSW_CDN, true) ? $u : '';
}
function gsw_go(string $act, string $attrs, string $inner, string $class = 'gsw-link', string $label = ''): string {
    return '<button type="button" class="' . e($class) . '" data-go="' . e($act) . '"' . $attrs . ($label !== '' ? ' aria-label="' . e($label) . '"' : '') . '>' . $inner . '</button>';
}
function gsw_plain(string $s): string { return nl2br(e($s), false); }
/** Text mit Facets. Die Positionen zählen UTF-8-BYTES – genau so schneidet PHP; ungültige oder überlappende Bereiche bleiben Text. */
function gsw_text(string $text, array $facets): string {
    $list = [];
    foreach ($facets as $f) {
        $i = gsw_arr(gsw_arr($f)['index'] ?? null);
        $a = $i['byteStart'] ?? null; $b = $i['byteEnd'] ?? null;
        if (is_int($a) && is_int($b) && $a >= 0 && $b > $a && $b <= strlen($text)) $list[] = [$a, $b, gsw_arr($f['features'] ?? null)];
    }
    usort($list, fn($x, $y) => $x[0] <=> $y[0]);
    $o = ''; $pos = 0;
    foreach ($list as [$a, $b, $features]) {
        if ($a < $pos) continue;
        $part = substr($text, $a, $b - $a);
        if (!mb_check_encoding($part, 'UTF-8') || !mb_check_encoding(substr($text, $pos, $a - $pos), 'UTF-8') || !mb_check_encoding(substr($text, $b), 'UTF-8')) continue;   // mitten im Zeichen
        $html = null;
        foreach ($features as $x) {
            $x = gsw_arr($x);
            $type = gsw_str($x['$type'] ?? '');
            if ($type === 'app.bsky.richtext.facet#link' && gsw_url_ok(gsw_str($x['uri'] ?? ''))) {
                $html = gsw_link($x['uri'], e($part));
                if (($h = gsw_fremder_host($part, $x['uri'])) !== '') $html .= ' <span class="gsw-host" data-no-i18n>(' . e($h) . ')</span>';
            }
            elseif ($type === 'app.bsky.richtext.facet#mention' && atp_valid_did(gsw_str($x['did'] ?? ''))) $html = gsw_go('profile', ' data-actor="' . e($x['did']) . '"', e($part));
            elseif ($type === 'app.bsky.richtext.facet#tag' && gsw_str($x['tag'] ?? '') !== '') $html = gsw_go('search', ' data-kind="posts" data-q="#' . e(mb_substr($x['tag'], 0, 60)) . '"', e($part));
            if ($html !== null) break;
        }
        if ($html === null) continue;
        $o .= gsw_plain(substr($text, $pos, $a - $pos)) . $html;
        $pos = $b;
    }
    return $o . gsw_plain(substr($text, $pos));
}
function gsw_time(string $iso): string {
    $t = strtotime($iso);
    return $t ? '<time datetime="' . e(date('c', $t)) . '">' . e(date('d.m.Y H:i', $t)) . '</time>' : '';
}
/** Abzeichen unseres eigenen Label-Dienstes */
function gsw_badges(array $ctx, array ...$lists): string {
    if ($ctx['labeler'] === '') return '';
    $o = [];
    foreach ($lists as $l) foreach ($l as $x) {
        if (!is_array($x) || ($x['src'] ?? '') !== $ctx['labeler'] || !empty($x['neg'])) continue;
        $val = gsw_str($x['val'] ?? '');
        if (isset($ctx['badges'][$val])) $o[$val] = '<span class="gsw-badge">' . e($ctx['badges'][$val]) . '</span>';
    }
    return implode('', $o);
}
function gsw_avatar(array $a, array $ctx, int $px = 44): string {
    $src = gsw_cdn($a['avatar'] ?? '');
    return $src !== '' ? '<img class="gsw-av" src="' . e($src) . '" width="' . $px . '" height="' . $px . '" alt="" loading="lazy" referrerpolicy="no-referrer">'
        : '<span class="gsw-av gsw-av-leer" aria-hidden="true">' . gn_ui('person') . '</span>';
}
/** Name + Handle als Knopf zum Profil */
function gsw_who(array $a): string {
    $did = gsw_str($a['did'] ?? '');
    $name = trim(gsw_str($a['displayName'] ?? ''));
    $h = gsw_str($a['handle'] ?? '');
    $inner = '<b data-no-i18n>' . e($name !== '' ? $name : $h) . '</b> <span class="gsw-handle" data-no-i18n>@' . e($h) . '</span>';
    return atp_valid_did($did) ? gsw_go('profile', ' data-actor="' . e($did) . '"', $inner, 'gsw-who') : '<span class="gsw-who">' . $inner . '</span>';
}
function gsw_note(string $text): string { return '<p class="gsw-note">' . e($text) . '</p>'; }

// ---------------------------------------------------------------- Anhänge
function gsw_images(array $items, array $ctx): string {
    $o = [];
    foreach (array_slice($items, 0, 10) as $i) {
        $i = gsw_arr($i);
        $thumb = gsw_cdn($i['thumb'] ?? $i['thumbnail'] ?? ''); $full = gsw_cdn($i['fullsize'] ?? '');
        $alt = gsw_str($i['alt'] ?? '');
        if ($thumb === '') { $o[] = '<span class="gsw-img gsw-img-leer">' . gn_ui('bild') . ' <span data-no-i18n>' . e($alt) . '</span></span>'; continue; }
        $o[] = '<button type="button" class="gsw-img" data-full="' . e($full ?: $thumb) . '" aria-label="' . e($alt !== '' ? $alt : 'Bild vergrößern') . '">'
            . '<img src="' . e($thumb) . '" alt="' . e($alt) . '" loading="lazy" referrerpolicy="no-referrer">' . ($alt !== '' ? '<span class="gsw-alt" aria-hidden="true">ALT</span>' : '') . '</button>';
    }
    return $o ? '<div class="gsw-imgs n' . min(4, count($o)) . '">' . implode('', $o) . '</div>' : '';
}
function gsw_video(array $e, array $ctx): string {
    $list = gsw_cdn($e['playlist'] ?? '');
    $alt = gsw_str($e['alt'] ?? '');
    if ($list === '' || !str_ends_with((string)parse_url($list, PHP_URL_PATH), '.m3u8')) return gsw_note('Video (nicht geladen)');
    $poster = gsw_cdn($e['thumbnail'] ?? '');
    return '<div class="gsw-video"><video controls preload="none" playsinline data-hls="' . e($list) . '"' . ($poster !== '' ? ' poster="' . e($poster) . '"' : '')
        . ($alt !== '' ? ' aria-label="' . e($alt) . '"' : '') . '></video><button type="button" class="btn btn-sm gsw-play">' . gn_ui('play') . ' <span>Video abspielen</span></button></div>';
}
function gsw_external(array $x, array $ctx): string {
    $url = gsw_str($x['uri'] ?? '');
    if (!gsw_url_ok($url)) return '';
    $thumb = gsw_cdn($x['thumb'] ?? '');
    return gsw_link($url, ($thumb !== '' ? '<img src="' . e($thumb) . '" alt="" loading="lazy" referrerpolicy="no-referrer">' : '')
        . '<span data-no-i18n><b>' . e(gsw_str($x['title'] ?? '') ?: $url) . '</b><small>' . e(mb_substr(gsw_str($x['description'] ?? ''), 0, 200)) . '</small><em>' . e((string)parse_url($url, PHP_URL_HOST)) . '</em></span>', 'gsw-card');
}
/** zitierter Eintrag: Beitrag, Feed, Liste, Starterpaket oder „nicht da“ */
function gsw_quote(array $r, array &$ctx): string {
    $type = gsw_str($r['$type'] ?? '');
    if (str_ends_with($type, '#viewNotFound') || str_ends_with($type, '#viewDetached')) return '<div class="gsw-quote">' . gsw_note('Zitierter Beitrag wurde gelöscht oder gelöst.') . '</div>';
    if (str_ends_with($type, '#viewBlocked')) return '<div class="gsw-quote">' . gsw_note('Zitierter Beitrag ist blockiert.') . '</div>';
    if (str_ends_with($type, '#generatorView')) return gsw_feed_row($r, $ctx);
    if (str_ends_with($type, '#listView')) return gsw_list_row($r, $ctx);
    if (str_ends_with($type, '#starterPackViewBasic')) {
        $rec = gsw_arr($r['record'] ?? null); $c = gsw_arr($r['creator'] ?? null);
        if (!gsl_pack_ok($r, $ctx)) {
            $ctx['hidden']++; return '<div class="gsw-quote">' . gsw_note('Starterpaket ausgeblendet.') . '</div>';
        }
        return '<div class="gsw-quote"><span>Starterpaket</span> <b data-no-i18n>' . e(gsw_str($rec['name'] ?? '')) . '</b></div>';
    }
    if (!str_ends_with($type, '#viewRecord')) return '';
    if (gsw_post_verdict($r, $ctx) !== 'ok' || gsp_muted($r, $ctx)) { $ctx['hidden']++; return '<div class="gsw-quote">' . gsw_note('Zitierter Beitrag ausgeblendet.') . '</div>'; }
    $a = gsw_arr($r['author'] ?? null); $v = gsw_arr($r['value'] ?? null);
    $media = '';
    foreach (gsw_arr($r['embeds'] ?? null) as $e) {
        $e = gsw_arr($e);
        if (str_starts_with(gsw_str($e['$type'] ?? ''), 'app.bsky.embed.record')) {   // Zitat im Zitat nicht weiter
            if (is_array($e['media'] ?? null)) $media .= gsw_embed($e['media'], $ctx);
            continue;
        }
        $media .= gsw_embed($e, $ctx);
    }
    return '<div class="gsw-quote"><header>' . gsw_avatar($a, $ctx, 24) . gsw_who($a) . '</header>' . gsw_warn_wrap('<div class="gsw-text" data-no-i18n>' . gsw_text(gsw_str($v['text'] ?? ''), gsw_arr($v['facets'] ?? null)) . '</div>' . $media,
            gsw_post_warn($r, $ctx))
        . gsw_go('thread', gsw_ref(gsw_str($r['uri'] ?? '')), 'Zitierten Beitrag öffnen') . '</div>';
}
function gsw_embed(array $e, array &$ctx): string {
    $t = gsw_str($e['$type'] ?? '');
    if ($t === 'app.bsky.embed.images#view') return gsw_images(gsw_arr($e['images'] ?? null), $ctx);
    if ($t === 'app.bsky.embed.gallery#view') return gsw_images(gsw_arr($e['items'] ?? null), $ctx);
    if ($t === 'app.bsky.embed.video#view') return gsw_video($e, $ctx);
    if ($t === 'app.bsky.embed.external#view') return gsw_external(gsw_arr($e['external'] ?? null), $ctx);
    if ($t === 'app.bsky.embed.record#view') return gsw_quote(gsw_arr($e['record'] ?? null), $ctx);
    if ($t === 'app.bsky.embed.recordWithMedia#view') return gsw_embed(gsw_arr($e['media'] ?? null), $ctx) . gsw_quote(gsw_arr(gsw_arr($e['record'] ?? null)['record'] ?? null), $ctx);
    return '';
}

// ---------------------------------------------------------------- Beitrag
/** Schalt-Knopf (gefällt mir …): $existing = eigener Datensatz bzw. 'ja'; $n = Zähler oder null */
function gsw_toggle(string $do, string $icon, string $name, string $ref, string $existing, ?int $n = null): string {
    $on = $existing !== '';
    $p = gsw_parts($existing);
    return '<button type="button" class="gsw-count gsw-do" data-do="' . e($do) . '"' . $ref . ' data-rec="' . e($p ? $p[2] : '') . '" aria-pressed="' . ($on ? 'true' : 'false') . '" aria-label="' . e($name) . '" title="' . e($name) . '">'
        . gn_ui($icon) . ($n !== null ? ' <span class="gsw-n">' . $n . '</span>' : '') . '</button>';
}
/** PostView → HTML; '' = weggelassen (gezählt). $o: reason (geteilt von), parent (Bezug), main */
function gsw_post(array $p, array &$ctx, array $o = []): string {
    $type = gsw_str($p['$type'] ?? '');
    if (!empty($p['notFound']) || str_ends_with($type, '#notFoundPost')) return '<article class="gsw-post gsw-weg">' . gsw_note('Dieser Beitrag wurde gelöscht oder ist nicht abrufbar.') . '</article>';
    if (!empty($p['blocked']) || str_ends_with($type, '#blockedPost')) return '<article class="gsw-post gsw-weg">' . gsw_note('Blockierter Beitrag.') . '</article>';
    $uri = gsw_str($p['uri'] ?? '');
    $a = gsw_arr($p['author'] ?? null);
    $parts = gsw_parts($uri);
    if (!$parts || !$a) return '';
    if (gsw_post_verdict($p, $ctx) !== 'ok' || gsp_muted($p, $ctx)) { $ctx['hidden']++; return ''; }
    $rec = gsw_arr($p['record'] ?? null);
    $head = '';
    if (!empty($o['reason'])) {
        $r = gsw_arr($o['reason']);
        $by = gsw_arr($r['by'] ?? null);
        if (str_ends_with(gsw_str($r['$type'] ?? ''), '#reasonRepost') && $by && gsw_actor_verdict($by, $ctx) === 'ok')
            $head = '<p class="gsw-reason">' . gn_ui('neu-laden') . ' <span>geteilt von</span> ' . gsw_who($by) . '</p>';
        elseif (str_ends_with(gsw_str($r['$type'] ?? ''), '#reasonPin')) $head = '<p class="gsw-reason">' . gn_ui('anheften') . ' <span>Angeheftet</span></p>';
    }
    if (!empty($o['parent'])) {
        $pa = gsw_arr(gsw_arr($o['parent'])['author'] ?? null);
        if ($pa && gsw_actor_verdict($pa, $ctx) === 'ok') $head .= '<p class="gsw-reason">' . gn_ui('chat') . ' <span>Antwort an</span> ' . gsw_who($pa) . '</p>';
    }
    $text = '<div class="gsw-text" data-no-i18n>' . gsw_text(gsw_str($rec['text'] ?? ''), gsw_arr($rec['facets'] ?? null)) . '</div>';
    $body = $text . (is_array($p['embed'] ?? null) ? gsw_embed($p['embed'], $ctx) : '');
    $body = gsw_warn_wrap($body, gsw_post_warn($p, $ctx));
    $ref = gsw_ref($uri);
    $count = fn(string $icon, string $name, int $n) => '<span class="gsw-count" title="' . e($name) . '">' . gn_ui($icon) . ' ' . $n . '<span class="gsw-sr">' . e($name) . '</span></span>';
    $text = fn(string $icon, string $name) => gn_ui($icon) . ' <span class="gsw-lbl">' . e($name) . '</span>';
    $viewer = gsw_arr($p['viewer'] ?? null);
    $replies = (int)($p['replyCount'] ?? 0); $shares = (int)($p['repostCount'] ?? 0) + (int)($p['quoteCount'] ?? 0); $likes = (int)($p['likeCount'] ?? 0);
    if (!$ctx['write']) $foot = $count('chat', 'Antworten', $replies) . $count('neu-laden', 'Geteilt', $shares) . $count('herz', 'Gefällt mir', $likes)
        . (!empty($viewer['bookmarked']) ? '<span class="gsw-count" title="Lesezeichen">' . gn_ui('lesezeichen') . '<span class="gsw-sr">Lesezeichen</span></span>' : '');
    else {
        $who = ' data-who="@' . e(gsw_str($a['handle'] ?? '')) . '" data-ref="' . e($parts[0] . '|' . $parts[2]) . '"';
        $foot = '<button type="button" class="gsw-count gsw-compose" data-kind="reply"' . $who . ' aria-label="Antworten" title="Antworten"' . (!empty($viewer['replyDisabled']) ? ' disabled' : '') . '>' . gn_ui('chat') . ' <span>' . $replies . '</span></button>'
            . gsw_toggle('repost', 'neu-laden', 'Teilen', $ref, gsw_str($viewer['repost'] ?? ''), $shares)
            . '<button type="button" class="gsw-count gsw-compose" data-kind="quote"' . $who . ' aria-label="Zitieren" title="Zitieren"' . (!empty($viewer['embeddingDisabled']) ? ' disabled' : '') . '>' . gn_ui('bearbeiten') . '</button>'
            . gsw_toggle('like', 'herz', 'Gefällt mir', $ref, gsw_str($viewer['like'] ?? ''), $likes)
            . gsw_toggle('bookmark', 'lesezeichen', 'Lesezeichen', $ref, !empty($viewer['bookmarked']) ? 'ja' : '')
            . gsp_post_menu($p, $ctx, $ref);   // Seltenes: Stummschalten, Ausblenden, Blockieren, Melden, Anheften, Löschen
    }
    $foot .= '<span class="gsw-acts">' . gsw_go('thread', $ref, $text('weiter', 'Öffnen'), 'gsw-act', 'Öffnen')
        . ($ctx['translate'] && trim(gsw_str($rec['text'] ?? '')) !== '' ? '<button type="button" class="gsw-act gsw-tr" aria-label="Übersetzen"' . $ref . '>' . $text('welt', 'Übersetzen') . '</button>' : '')
        . '<a class="gsw-act" aria-label="Bluesky" href="' . e('https://bsky.app/profile/' . rawurlencode($parts[0]) . '/post/' . rawurlencode($parts[2])) . '" target="_blank" rel="noopener noreferrer">' . $text('extern', 'Bluesky') . '</a></span>';
    $main = !empty($o['main']);
    return '<article class="gsw-post' . ($main ? ' gsw-main' : '') . '"' . ($main ? '' : ' data-open tabindex="0"' . $ref) . '>' . $head . '<header>' . gsw_avatar($a, $ctx) . '<div>' . gsw_who($a) . gsv_tag($a, $ctx) . gsw_badges($ctx, gsw_arr($a['labels'] ?? null), gsw_arr($p['labels'] ?? null))
        . '<div class="gsw-when">' . gsw_time(gsw_str($rec['createdAt'] ?? $p['indexedAt'] ?? '')) . '</div></div></header>' . $body . '<footer>' . $foot . '</footer><div class="gsw-trans" hidden></div></article>';
}
/** Einträge eines Feeds (FeedViewPost) */
function gsw_feed_items(array $feed, array &$ctx): string {
    $o = '';
    foreach ($feed as $f) {
        $f = gsw_arr($f);
        $parent = gsw_arr(gsw_arr($f['reply'] ?? null)['parent'] ?? null);
        $o .= gsw_post(gsw_arr($f['post'] ?? null), $ctx, ['reason' => $f['reason'] ?? null, 'parent' => $parent]);
    }
    return $o;
}
function gsw_posts(array $posts, array &$ctx): string {
    $o = '';
    foreach ($posts as $p) $o .= gsw_post(gsw_arr($p), $ctx);
    return $o;
}
/** Verlauf: Eltern (oben), Beitrag, Antworten eingerückt */
function gsw_thread(array $t, array &$ctx): string {
    $parents = [];
    for ($n = gsw_arr($t['parent'] ?? null), $i = 0; $n && $i < 20; $n = gsw_arr($n['parent'] ?? null), $i++) array_unshift($parents, $n);
    $o = '';
    foreach ($parents as $n) $o .= gsw_post(isset($n['post']) ? gsw_arr($n['post']) : $n, $ctx);
    $main = gsw_post(isset($t['post']) ? gsw_arr($t['post']) : $t, $ctx, ['main' => true]);
    if ($main === '') return $o . gsw_note('Dieser Beitrag ist ausgeblendet.');
    return $o . $main . gsw_replies(gsw_arr($t['replies'] ?? null), $ctx, 1);
}
function gsw_replies(array $replies, array &$ctx, int $depth): string {
    $o = '';
    foreach ($replies as $r) {
        $r = gsw_arr($r);
        $h = gsw_post(isset($r['post']) ? gsw_arr($r['post']) : $r, $ctx);
        if ($h === '') continue;   // samt Unter-Antworten
        $o .= $h . ($depth < 6 ? gsw_replies(gsw_arr($r['replies'] ?? null), $ctx, $depth + 1) : '');
    }
    return $o === '' ? '' : '<div class="gsw-replies">' . $o . '</div>';
}

// ---------------------------------------------------------------- Personen, Feeds, Listen
function gsw_actor_row(array $a, array &$ctx, string $extra = ''): string {
    if (gsw_actor_verdict($a, $ctx) !== 'ok') { $ctx['hidden']++; return ''; }
    $d = gsw_str($a['description'] ?? '');
    return '<article class="gsw-row">' . gsw_avatar($a, $ctx) . '<div>' . gsw_who($a) . gsw_badges($ctx, gsw_arr($a['labels'] ?? null)) . ($extra !== '' ? ' <span>' . e($extra) . '</span>' : '')
        . ($d !== '' ? gsw_actor_warn('<p data-no-i18n>' . e(mb_substr($d, 0, 200)) . '</p>', $a, $ctx) : '') . '</div></article>';
}
/** „Warnen“ auf Kontoebene: Text eingeklappt */
function gsw_actor_warn(string $html, array $a, array $ctx): string {
    $l = gsw_arr($a['labels'] ?? null);
    return gsw_warn_wrap($html, array_merge(gsw_labels($l), gsla_rule($ctx, gsw_str($a['did'] ?? ''), $l) === 'warn' ? ['!warn'] : []));
}
/** Feed-Generator bzw. Liste: Labels des Eintrags und des Erstellers */
function gsw_thing_ok(array $x, array &$ctx): bool {
    $c = gsw_arr($x['creator'] ?? null);
    $ok = !gsw_viewer_hidden($c) && gsw_verdict(gsla_labels($ctx, gsw_str($c['did'] ?? ''), gsw_arr($x['labels'] ?? null), gsw_arr($c['labels'] ?? null)),
        [gsw_str($x['displayName'] ?? $x['name'] ?? ''), gsw_str($x['description'] ?? '')], [gsw_str($c['handle'] ?? '')], [], $ctx) === 'ok'
        && gsla_rule($ctx, gsw_str($c['did'] ?? ''), gsw_arr($x['labels'] ?? null), gsw_arr($c['labels'] ?? null)) !== 'hide';
    if (!$ok) $ctx['hidden']++;
    return $ok;
}
function gsw_thing(array $x, array &$ctx, string $act, string $name): string {
    if (!gsw_thing_ok($x, $ctx) || !gsw_parts(gsw_str($x['uri'] ?? ''))) return '';
    $c = gsw_arr($x['creator'] ?? null);
    $av = gsw_cdn($x['avatar'] ?? '');
    return '<article class="gsw-row">' . ($av !== '' ? '<img class="gsw-av" src="' . e($av) . '" width="44" height="44" alt="" loading="lazy" referrerpolicy="no-referrer">' : '<span class="gsw-av gsw-av-leer" aria-hidden="true">' . gn_ui('liste') . '</span>')
        . '<div>' . gsw_go($act, gsw_ref(gsw_str($x['uri'])), '<b data-no-i18n>' . e($name) . '</b>', 'gsw-who') . ($c ? ' <span class="gsw-handle" data-no-i18n>@' . e(gsw_str($c['handle'] ?? '')) . '</span>' : '')
        . (gsw_str($x['description'] ?? '') !== '' ? '<p data-no-i18n>' . e(mb_substr($x['description'], 0, 200)) . '</p>' : '') . '</div></article>';
}
function gsw_feed_row(array $x, array &$ctx): string { return gsw_thing($x, $ctx, 'feed', gsw_str($x['displayName'] ?? '')); }
function gsw_list_row(array $x, array &$ctx): string { return gsw_thing($x, $ctx, 'list', gsw_str($x['name'] ?? '')); }

// ---------------------------------------------------------------- Ansichten
function gsw_tabs(array $tabs, string $label): string {
    $h = '<nav class="gsw-tabs" aria-label="' . e($label) . '">';
    foreach ($tabs as [$name, $act, $attrs, $on, $own]) $h .= '<button type="button" class="gsw-chip' . ($on ? ' on' : '') . '" data-go="' . e($act) . '"' . $attrs . ($on ? ' aria-current="page"' : '') . ($own ? ' data-no-i18n' : '') . '>' . e($name) . '</button>';
    return $h . '</nav>';
}
/** Rahmen: erste Seite als Karte, Folgeseiten nur die Einträge. $next: Angaben für „Mehr laden“ */
function gsw_result(string $title, string $head, string $items, array $ctx, ?array $next, string $cursor, string $leer = 'Nichts gefunden.'): array {
    if (($n = (int)$ctx['hidden']) > 0) {   // neutral: nur die Zahl, kein Grund
        $wort = in_array($title, ['Start', 'Beitrag', 'Feed', 'Lesezeichen'], true) || !empty($ctx['beitraege']) ? ($n === 1 ? 'Beitrag ausgeblendet' : 'Beiträge ausgeblendet') : ($n === 1 ? 'Eintrag ausgeblendet' : 'Einträge ausgeblendet');
        $items .= '<p class="gsw-note gsw-hidden"><b>' . $n . '</b> <span>' . $wort . '</span></p>';
    }
    $more = $next !== null && $cursor !== '' ? $next + ['cursor' => $cursor] : null;
    if ($items === '' && $more === null && $leer !== '') $items = gsw_note($leer);
    if (($hint = gsla_note($ctx)) !== '') $head .= gsw_note($hint);
    if (!empty($ctx['mutes']['failed'])) $head .= gsw_note('Stumme Wörter und ausgeblendete Beiträge sind gerade nicht abrufbar – sie werden hier nicht angewendet.');
    return ['ok' => true, 'title' => $title, 'head' => $head, 'items' => $items, 'next' => $more];
}

/** angeheftete Feeds, Listen und „Folge ich“ → Reiter, in der gespeicherten Reihenfolge: [art, adresse, name] */
function gsw_pinned(array $ctx): array {
    $items = [];
    foreach (gsp_saved_feeds($ctx) as $i) {
        if (empty($i['pinned'])) continue;
        $type = gsw_str($i['type'] ?? ''); $uri = gsw_str($i['value'] ?? '');
        if ($type === 'timeline') $items[] = ['following', ''];
        elseif (($type === 'feed' || $type === 'list') && gsw_parts($uri)) $items[] = [$type, $uri];
    }
    $feeds = array_slice(array_column(array_filter($items, fn($i) => $i[0] === 'feed'), 1), 0, 25);
    $lists = array_slice(array_column(array_filter($items, fn($i) => $i[0] === 'list'), 1), 0, 10);
    $names = [];
    $c = $ctx;
    if ($feeds) {
        $views = atpc_xrpc_list($ctx['uid'], $ctx['acc'], 'app.bsky.feed.getFeedGenerators', 'feeds', $feeds, 'feeds', gsla_accept($ctx));
        foreach ($views as $v) if (is_array($v) && gsw_thing_ok($v, $c) && gsw_parts(gsw_str($v['uri'] ?? ''))) $names[gsw_str($v['uri'])] = gsw_str($v['displayName'] ?? '');
    }
    foreach ($lists as $uri) {
        try { $l = gsw_arr(gsw_get($ctx, 'app.bsky.graph.getList', ['list' => $uri, 'limit' => 1])['list'] ?? null); }
        catch (AtpError $e) { if (!$e instanceof AtpcError || $e->why !== 'gone') throw $e; continue; }
        if (gsw_thing_ok($l, $c)) $names[$uri] = gsw_str($l['name'] ?? '');
    }
    $out = [];
    foreach ($items as [$type, $uri]) {
        if ($type === 'following') $out[] = ['following', '', 'Folge ich'];
        elseif (isset($names[$uri])) $out[] = [$type, $uri, $names[$uri]];
    }
    if (!in_array('following', array_column($out, 0), true)) array_unshift($out, ['following', '', 'Folge ich']);
    return $out;
}

function gsw_view_home(array $ctx, array $in): array {
    $src = gsw_str($in['src'] ?? '') ?: 'following';
    $cursor = gsw_cursor($in);
    $q = ['limit' => GSW_PAGE, 'cursor' => $cursor];
    $cur = '';
    if ($src === 'following') $j = gsw_get($ctx, 'app.bsky.feed.getTimeline', $q);
    elseif ($src === 'feed') $j = gsw_get($ctx, 'app.bsky.feed.getFeed', $q + ['feed' => $cur = gsw_uri_from($in, 'app.bsky.feed.generator')]);
    elseif ($src === 'list') $j = gsw_get($ctx, 'app.bsky.feed.getListFeed', $q + ['list' => $cur = gsw_uri_from($in, 'app.bsky.graph.list')]);
    else throw new AtpcError('Unbekannte Aktion.');
    $items = gsw_feed_items(gsw_arr($j['feed'] ?? null), $ctx);
    $head = '';
    if ($cursor === '') {
        $following = ['Folge ich', 'home', ' data-src="following"', $src === 'following', false];
        $tabs = [];
        try { foreach (gsw_pinned($ctx) as [$kind, $uri, $name]) $tabs[] = $kind === 'following' ? $following : [$name, 'home', ' data-src="' . $kind . '"' . gsw_ref($uri), $uri === $cur, true]; }
        catch (AtpError $e) { if ($e instanceof AtpcError && $e->why === 'expired') throw $e; $tabs = [$following]; $head .= gsw_note('Deine angehefteten Feeds sind gerade nicht abrufbar.'); }
        $head = gsw_tabs($tabs, 'Feeds') . $head;
    }
    $next = ['act' => 'home', 'src' => $src] + ($cur !== '' ? ['did' => $in['did'], 'rkey' => $in['rkey']] : []);
    return gsw_result('Start', $head, $items, $ctx, $next, gsw_str($j['cursor'] ?? ''), 'Hier ist noch nichts.');
}

function gsw_view_thread(array $ctx, array $in): array {
    $uri = gsw_uri_from($in, 'app.bsky.feed.post');
    $j = gsw_get($ctx, 'app.bsky.feed.getPostThread', ['uri' => $uri, 'depth' => 6, 'parentHeight' => 10]);
    $items = gsw_thread(gsw_arr($j['thread'] ?? null), $ctx);
    return gsw_result('Beitrag', '', $items, $ctx, null, '');
}

function gsw_view_profile(array $ctx, array $in): array {
    $actor = gsw_actor_in($in);
    $tab = gsw_str($in['tab'] ?? '') ?: 'posts';
    $cursor = gsw_cursor($in);
    $p = gsw_get($ctx, 'app.bsky.actor.getProfile', ['actor' => $actor]);
    $did = gsw_str($p['did'] ?? '');
    if (!atp_valid_did($did)) throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    $own = $did === $ctx['me'];
    $verdict = gsw_actor_verdict($p, $ctx);
    $v = gsw_arr($p['viewer'] ?? null);
    if (!empty($v['blocking']) || !empty($v['blockingByList'])) return gsw_result('Profil', gsw_note('Du hast dieses Konto blockiert.') . gsp_actor_actions($p, $ctx), '', $ctx, null, '', '');
    if (!empty($v['blockedBy'])) return gsw_result('Profil', gsw_note('Dieses Konto hat dich blockiert.') . gsp_actor_actions($p, $ctx), '', $ctx, null, '', '');
    // stummgeschaltet: das Profil selbst darf man ansehen (so wie bewusst aufgerufen), nur 18+/Schutz/!hide gelten
    if ($verdict === 'hide' && !array_intersect(gsw_labels(gsw_arr($p['labels'] ?? null)), ['!hide', '!takedown'])) {
        $q = $p; unset($q['viewer']); $verdict = gsw_actor_verdict($q, $ctx);
    }
    if ($verdict !== 'ok') return gsw_result('Profil', gsw_note('Dieses Profil ist ausgeblendet.') . ($own ? '' : gsp_actor_actions($p, $ctx)), '', $ctx, null, '', '');

    $tabs = ['posts' => 'Beiträge', 'replies' => 'Antworten', 'media' => 'Medien'] + ($own ? ['likes' => 'Gefällt mir'] : []) + ['feeds' => 'Feeds', 'lists' => 'Listen'];
    if (!isset($tabs[$tab])) throw new AtpcError('Unbekannte Aktion.');
    $q = ['actor' => $did, 'limit' => GSW_PAGE, 'cursor' => $cursor];
    $items = ''; $next = '';
    if (in_array($tab, ['posts', 'replies', 'media'], true)) {
        $filter = ['posts' => 'posts_and_author_threads', 'replies' => 'posts_with_replies', 'media' => 'posts_with_media'][$tab];
        $j = gsw_get($ctx, 'app.bsky.feed.getAuthorFeed', $q + ['filter' => $filter, 'includePins' => $tab === 'posts' ? 'true' : 'false']);
        $items = gsw_feed_items(gsw_arr($j['feed'] ?? null), $ctx);
    } elseif ($tab === 'likes') {
        $j = gsw_get($ctx, 'app.bsky.feed.getActorLikes', $q);
        $items = gsw_feed_items(gsw_arr($j['feed'] ?? null), $ctx);
    } elseif ($tab === 'feeds') {
        $j = gsw_get($ctx, 'app.bsky.feed.getActorFeeds', $q);
        foreach (gsw_arr($j['feeds'] ?? null) as $x) $items .= gsw_feed_row(gsw_arr($x), $ctx);
    } else {
        $j = gsw_get($ctx, 'app.bsky.graph.getLists', $q);
        foreach (gsw_arr($j['lists'] ?? null) as $x) $items .= gsw_list_row(gsw_arr($x), $ctx);
    }
    $head = '';
    if ($cursor === '') {
        $banner = gsw_cdn($p['banner'] ?? '');
        $head = '<div class="gsw-profile">' . ($banner !== '' ? '<img class="gsw-banner" src="' . e($banner) . '" alt="" referrerpolicy="no-referrer">' : '')
            . '<div class="gsw-phead">' . gsw_avatar($p, $ctx, 80) . '<div><h2 data-no-i18n>' . e(gsw_str($p['displayName'] ?? '') ?: gsw_str($p['handle'] ?? '')) . '</h2><p class="gsw-handle" data-no-i18n>@' . e(gsw_str($p['handle'] ?? '')) . '</p>'
            . gsw_badges($ctx, gsw_arr($p['labels'] ?? null)) . (!empty($v['following']) ? '<span class="gsw-tag">Du folgst</span>' : '') . (!empty($v['followedBy']) ? '<span class="gsw-tag">Folgt dir</span>' : '')
            . (!empty($v['muted']) || !empty($v['mutedByList']) ? '<span class="gsw-tag">Stummgeschaltet</span>' : '') . '</div></div>'
            . (gsw_str($p['description'] ?? '') !== '' ? gsw_actor_warn('<p class="gsw-bio" data-no-i18n>' . gsw_plain($p['description']) . '</p>', $p, $ctx) : '')
            . '<p class="gsw-stats"><span><b>' . (int)($p['followersCount'] ?? 0) . '</b> <span>Follower</span></span><span><b>' . (int)($p['followsCount'] ?? 0) . '</b> <span>folgt</span></span><span><b>' . (int)($p['postsCount'] ?? 0) . '</b> <span>Beiträge</span></span>'
            . ($ctx['write'] && !$own ? '<button type="button" class="btn btn-sm gsw-do gsw-follow" data-do="follow" data-actor="' . e($did) . '" data-rec="' . e(gsw_parts(gsw_str($v['following'] ?? ''))[2] ?? '') . '" aria-pressed="' . (!empty($v['following']) ? 'true' : 'false') . '"><span class="gsw-f-off">Folgen</span><span class="gsw-f-on">Entfolgen</span></button>' : '')
            . ($ctx['write'] && $own ? gsw_go('edit', '', gn_ui('bearbeiten') . ' <span>Profil bearbeiten</span>', 'btn btn-sm') . gsw_go('live', '', gn_ui('video') . ' <span>Live-Status</span>', 'btn btn-sm') : '')
            . gsw_link('https://bsky.app/profile/' . rawurlencode($did), gn_ui('extern') . ' <span>Bluesky</span>', 'btn btn-sm') . ($own ? '' : gsp_actor_menu($p, $ctx)) . '</p>'
            . gsv_card($p, $ctx) . ($own ? '' : gsn_bell_html($ctx, $p)) . '</div>';
        $t = [];
        foreach ($tabs as $k => $name) $t[] = [$name, 'profile', ' data-actor="' . e($did) . '" data-tab="' . $k . '"', $k === $tab, false];
        $head .= gsw_tabs($t, 'Profil');
    }
    return gsw_result('Profil', $head, $items, $ctx, ['act' => 'profile', 'actor' => $did, 'tab' => $tab], gsw_str($j['cursor'] ?? ''), 'Hier ist noch nichts.');
}

function gsw_view_search(array $ctx, array $in): array {
    $kind = gsw_str($in['kind'] ?? '') ?: 'posts';
    if (!in_array($kind, ['posts', 'people', 'feeds'], true)) throw new AtpcError('Unbekannte Aktion.');
    $q = trim(gsw_str($in['q'] ?? ''));
    if (mb_strlen($q) > 200 || !mb_check_encoding($q, 'UTF-8')) throw new AtpcError('Suche zu lang (höchstens 200 Zeichen).');
    $cursor = gsw_cursor($in);
    $sort = ($in['sort'] ?? '') === 'latest' ? 'latest' : 'top';
    $from = ltrim(trim(gsw_str($in['from'] ?? '')), '@');
    $lang = strtolower(trim(gsw_str($in['lang'] ?? '')));
    $since = gsw_str($in['since'] ?? ''); $until = gsw_str($in['until'] ?? '');
    if ($from !== '' && !atp_valid_did($from) && !atp_valid_handle($from)) throw new AtpcError('Bitte den Handle vollständig angeben, z. B. name.bsky.social.');
    if ($lang !== '' && !preg_match('/^[a-z]{2,3}$/D', $lang)) throw new AtpcError('Unbekannte Sprache.');
    foreach ([$since, $until] as $d) if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $d)) throw new AtpcError('Bitte ein gültiges Datum angeben.');

    // gesperrte Suchbegriffe verlassen den Server nie
    foreach ([$q, $from] as $s) if ($s !== '' && sb_blocked($s)) return gsw_result('Suche', gsw_note(SB_TITLE), '', $ctx, null, '', '');
    $head = '';
    if ($cursor === '') {
        $t = [];
        foreach (['posts' => 'Beiträge', 'people' => 'Personen', 'feeds' => 'Feeds'] as $k => $name) $t[] = [$name, 'search', ' data-kind="' . $k . '" data-q="' . e($q) . '"', $k === $kind, false];
        $opt = fn(string $v, string $n, string $cur) => '<option value="' . $v . '"' . ($v === $cur ? ' selected' : '') . '>' . $n . '</option>';
        $head = gsw_tabs($t, 'Suchart') . '<form class="gsw-search" data-search role="search"><input type="hidden" name="kind" value="' . e($kind) . '">'
            . '<label class="gsw-f gsw-q"><span>Suchbegriff</span><input type="search" name="q" maxlength="200" value="' . e($q) . '" autocomplete="off"></label>'
            . ($kind !== 'posts' ? '' : '<label class="gsw-f"><span>Sortierung</span><select name="sort">' . $opt('top', 'Top', $sort) . $opt('latest', 'Neueste', $sort) . '</select></label>'
                . '<label class="gsw-f"><span>Von (Handle)</span><input type="text" name="from" maxlength="253" value="' . e($from) . '" autocomplete="off"></label>'
                . '<label class="gsw-f"><span>Sprache (z. B. de)</span><input type="text" name="lang" maxlength="3" value="' . e($lang) . '" autocomplete="off"></label>'
                . '<label class="gsw-f"><span>Ab Datum</span><input type="date" name="since" value="' . e($since) . '"></label>'
                . '<label class="gsw-f"><span>Bis Datum</span><input type="date" name="until" value="' . e($until) . '"></label>')
            . '<button type="submit" class="btn btn-gold">' . gn_ui('suchen') . ' <span>Suchen</span></button></form>';
    }
    if ($q === '' && $kind !== 'feeds') return gsw_result('Suche', $head, '', $ctx, null, '', 'Gib einen Suchbegriff ein.');

    $items = '';
    $limit = GSW_PAGE;
    if ($kind === 'posts') {
        $ctx['beitraege'] = true;
        $j = gsw_get($ctx, 'app.bsky.feed.searchPosts', ['q' => $q, 'sort' => $sort, 'author' => $from, 'lang' => $lang,
            'since' => $since !== '' ? $since . 'T00:00:00Z' : '', 'until' => $until !== '' ? $until . 'T23:59:59Z' : '', 'limit' => $limit, 'cursor' => $cursor]);
        $items = gsw_posts(gsw_arr($j['posts'] ?? null), $ctx);
    } elseif ($kind === 'people') {
        $j = gsw_get($ctx, 'app.bsky.actor.searchActors', ['q' => $q, 'limit' => $limit, 'cursor' => $cursor]);
        foreach (gsw_arr($j['actors'] ?? null) as $a) $items .= gsw_actor_row(gsw_arr($a), $ctx);
    } else {
        $j = gsw_get($ctx, 'app.bsky.unspecced.getPopularFeedGenerators', ['query' => $q, 'limit' => $limit, 'cursor' => $cursor]);
        foreach (gsw_arr($j['feeds'] ?? null) as $f) $items .= gsw_feed_row(gsw_arr($f), $ctx);
    }
    $next = ['act' => 'search', 'kind' => $kind, 'q' => $q, 'sort' => $sort, 'from' => $from, 'lang' => $lang, 'since' => $since, 'until' => $until];
    return gsw_result('Suche', $head, $items, $ctx, $next, gsw_str($j['cursor'] ?? ''));
}

/** einzelner Feed (aus Suche, Profil, Zitat); Listen: ghostsky_lists.php */
function gsw_view_feed(array $ctx, array $in): array {
    $uri = gsw_uri_from($in, 'app.bsky.feed.generator');
    $cursor = gsw_cursor($in);
    $head = '';
    if ($cursor === '') {
        $info = gsw_arr(gsw_arr(gsw_get($ctx, 'app.bsky.feed.getFeedGenerators', ['feeds' => [$uri]])['feeds'] ?? null)[0] ?? null);
        $c = $ctx;
        if (!gsw_thing_ok($info, $c)) return gsw_result('Feed', gsw_note('Dieser Feed ist ausgeblendet.'), '', $ctx, null, '', '');
        $head = '<h2 data-no-i18n>' . e(gsw_str($info['displayName'] ?? '')) . '</h2>' . (gsw_str($info['description'] ?? '') !== '' ? '<p data-no-i18n>' . e($info['description']) . '</p>' : '')
            . gsp_feed_button($uri, $ctx);
    }
    $j = gsw_get($ctx, 'app.bsky.feed.getFeed', ['feed' => $uri, 'limit' => GSW_PAGE, 'cursor' => $cursor]);
    return gsw_result('Feed', $head, gsw_feed_items(gsw_arr($j['feed'] ?? null), $ctx), $ctx, ['act' => 'feed', 'did' => $in['did'], 'rkey' => $in['rkey']], gsw_str($j['cursor'] ?? ''), 'Hier ist noch nichts.');
}
function gsw_view_bookmarks(array $ctx, array $in): array {
    $cursor = gsw_cursor($in);
    $j = gsw_get($ctx, 'app.bsky.bookmark.getBookmarks', ['limit' => GSW_PAGE, 'cursor' => $cursor]);
    $items = '';
    foreach (gsw_arr($j['bookmarks'] ?? null) as $b) $items .= gsw_post(gsw_arr(gsw_arr($b)['item'] ?? null), $ctx);
    return gsw_result('Lesezeichen', $cursor === '' ? '<h2>Lesezeichen</h2>' : '', $items, $ctx, ['act' => 'bookmarks'], gsw_str($j['cursor'] ?? ''), 'Noch keine Lesezeichen.');
}
function gsw_view_trends(array $ctx): array {
    $j = gsw_get($ctx, 'app.bsky.unspecced.getTrendingTopics', ['limit' => 20]);
    $items = '';
    foreach (array_merge(gsw_arr($j['topics'] ?? null), gsw_arr($j['suggested'] ?? null)) as $t) {
        $t = gsw_arr($t);
        $name = gsw_str($t['displayName'] ?? '') ?: gsw_str($t['topic'] ?? '');
        if ($name === '') continue;
        if (gsw_verdict([], [$name, gsw_str($t['topic'] ?? ''), gsw_str($t['description'] ?? '')], [], [], $ctx) !== 'ok'
            || gsp_muted_text([$name, gsw_str($t['topic'] ?? ''), gsw_str($t['description'] ?? '')], [gsw_str($t['topic'] ?? '')], $ctx)) { $ctx['hidden']++; continue; }
        $items .= '<article class="gsw-row"><span class="gsw-av gsw-av-leer" aria-hidden="true">' . gn_ui('trend') . '</span><div>'
            . gsw_go('search', ' data-kind="posts" data-q="' . e(mb_substr(gsw_str($t['topic'] ?? '') ?: $name, 0, 200)) . '"', '<b data-no-i18n>' . e($name) . '</b>', 'gsw-who')
            . (gsw_str($t['description'] ?? '') !== '' ? '<p data-no-i18n>' . e(mb_substr($t['description'], 0, 200)) . '</p>' : '') . '</div></article>';
    }
    return gsw_result('Trends', '<h2>Trends</h2>', $items, $ctx, null, '');
}

/** „Übersetzen“ über GhostTranslate: nur der Text eines Beitrags, der auch angezeigt werden darf */
function gsw_translate(array $u, array $ctx, array $in): array {
    if (!$ctx['translate']) throw new AtpcError('Unbekannte Aktion.');
    $uri = gsw_uri_from($in, 'app.bsky.feed.post');
    $p = gsw_arr(gsw_arr(gsw_get($ctx, 'app.bsky.feed.getPosts', ['uris' => [$uri]])['posts'] ?? null)[0] ?? null);
    if (!$p || gsw_post_verdict($p, $ctx) !== 'ok') throw new AtpcError('Nicht gefunden – vielleicht gelöscht oder nicht erreichbar.', 'gone');
    $lang = strtolower(gsw_str($in['lang'] ?? 'de'));
    if (!preg_match('/^[a-z]{2}$/D', $lang)) $lang = 'de';
    try { $r = gt_translate($u, ['text' => gsw_str(gsw_arr($p['record'] ?? null)['text'] ?? ''), 'target' => gsw_translate_target($lang), 'source' => ''] + gsw_translate_weg($p, $ctx)); }
    catch (GtError $e) { throw new AtpcError($e->getMessage()); }
    return ['ok' => true, 'items' => '<p class="gsw-note">Übersetzung (GhostTranslate)</p><div class="gsw-text" data-no-i18n>' . gsw_plain((string)$r['text']) . '</div>'];
}
/** klar jugendfrei? Keine Labels (außer !no-unauthenticated) und keine eindeutigen 18+-Wörter */
function gsw_klar_sfw(array $p, array $ctx): bool {
    $rec = gsw_arr($p['record'] ?? null);
    $text = gsw_str($rec['text'] ?? '') . ' ' . implode(' ', gsw_record_tags($rec));
    return gsw_post_verdict($p, ['adult' => false] + $ctx) === 'ok' && !array_diff(gsw_post_labels($p, $ctx), ['!no-unauthenticated'])
        && !gsw_adult_words($text);
}
/** eindeutige 18+-Wörter bzw. Zeichen im Text */
function gsw_adult_words(string $text): bool { return preg_match('/🔞|18\s*\+|\+\s*18|nsfw|porn|sex|nude|nudes|nackt|kink|fetish|fetisch|yiff|murr/iu', $text) !== 0; }
/**
 * Anbieter und Zweck für GhostTranslate. Alles, was nicht klar jugendfrei ist: „privat“, nur eigener Server (nie DeepL). Sonst „lesen“ mit der
 * Weiche „auto“ – die gibt es erst mit gt_plan(); ohne sie geht auch hier nur der eigene Server.
 */
function gsw_translate_weg(array $p, array $ctx): array {
    $sfw = gsw_klar_sfw($p, $ctx);
    return ['zweck' => $sfw ? 'lesen' : 'privat', 'provider' => $sfw && function_exists('gt_plan') ? 'auto' : 'libre'];
}
/** Seitensprache → Sprachkürzel, das GhostTranslate kennt */
function gsw_translate_target(string $lang): string {
    if (defined('TR_LANGS')) foreach ([$lang, strtoupper($lang), $lang === 'en' ? 'EN-GB' : ''] as $k) if ($k !== '' && isset(TR_LANGS[$k])) return $k;
    return $lang;
}

/** Aktionen des Browsers (nur eigene Namen). Aufrufer hat gsw_may, Anmeldung und CSRF schon geprüft. */
function gsw_api(array $u, string $act, array $in): array {
    try {
        $acc = gsw_account((int)$u['id']);
        if (!$acc) return ['ok' => false, 'error' => 'Noch kein Konto verbunden.'];
        $ctx = gsw_ctx($u, $acc);
        require_once __DIR__ . '/ghostsky_notify.php';
        return match ($act) {
            'home' => gsw_view_home($ctx, $in), 'thread' => gsw_view_thread($ctx, $in), 'profile' => gsw_view_profile($ctx, $in),
            'me' => gsw_view_profile($ctx, ['actor' => $ctx['me']] + $in),
            'search' => gsw_view_search($ctx, $in), 'feed' => gsw_view_feed($ctx, $in), 'list' => gsl_view_list($ctx, $in), 'lists' => gsl_view_lists($ctx, $in),
            'pack' => gsl_view_pack($ctx, $in), 'packedit' => gsl_view_packedit($ctx, $in), 'listedit' => gsl_view_edit($ctx, $in), 'lists_for' => gsl_lists_for($ctx, $in),
            'open' => gsl_open($ctx, $in), 'live' => gsv_view($ctx),
            'bookmarks' => gsw_view_bookmarks($ctx, $in), 'notifications' => gsn_view($ctx, $in), 'badge' => gsn_badge($ctx), 'trends' => gsw_view_trends($ctx),
            'uebersetzen' => gsw_translate($u, $ctx, $in),
            'feeds' => gsp_view_feeds($ctx), 'order' => gsp_view_order($ctx, $in), 'edit' => gsp_view_edit($ctx),
            default => throw new AtpcError('Unbekannte Aktion.'),
        };
    } catch (AtpcError $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'why' => $e->why];
    } catch (AtpError $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log('ghostsky: ' . $act . ' ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
        return ['ok' => false, 'error' => 'Interner Fehler – bitte später erneut versuchen.'];
    }
}

/** Fenster „Neuer Beitrag“ (zwischen den Seitenleisten) – nur mit Schreib-Zustimmung */
function gsw_composer_html(array $ctx): string {
    $lists = '';
    try {
        foreach (gsw_arr(gsw_get($ctx, 'app.bsky.graph.getLists', ['actor' => $ctx['me'], 'limit' => 20])['lists'] ?? null) as $l) {
            $p = gsw_parts(gsw_str(gsw_arr($l)['uri'] ?? ''));
            $c = $ctx;
            if ($p && gsw_thing_ok(gsw_arr($l), $c)) $lists .= '<option value="list:' . e($p[0] . '|' . $p[2]) . '" data-no-i18n>' . e(gsw_str($l['name'] ?? '')) . '</option>';
        }
    } catch (AtpError $e) { /* Listen-Regel dann nicht wählbar */ }
    $labels = '';
    if (!gsw_write_own_server($ctx)) foreach (['sexual' => 'Anzüglich', 'nudity' => 'Nacktheit', 'porn' => 'Pornografie', 'graphic-media' => 'Drastische Bilder'] as $k => $n)
        $labels .= '<label class="gsw-check"><input type="checkbox" name="label" value="' . $k . '"> <span>' . $n . '</span></label>';
    // Sprachnamen in ihrer eigenen Sprache (data-no-i18n)
    $langs = '';
    foreach (['de' => 'Deutsch', 'en' => 'English', 'fr' => 'Français', 'ja' => '日本語', 'es' => 'Español', 'it' => 'Italiano', 'nl' => 'Nederlands', 'pl' => 'Polski',
        'pt' => 'Português', 'sv' => 'Svenska', 'da' => 'Dansk', 'cs' => 'Čeština', 'tr' => 'Türkçe', 'uk' => 'Українська', 'ru' => 'Русский', 'ko' => '한국어', 'zh' => '中文'] as $k => $n) $langs .= '<option value="' . $k . '" data-no-i18n>' . $n . '</option>';
    $langs .= '<option value="">Keine Angabe</option><option value="*">Andere …</option>';
    $act = fn(string $cls, string $icon, string $text) => '<button type="button" class="gsw-act ' . $cls . '">' . gn_ui($icon) . ' <span>' . $text . '</span></button>';
    $row = atpc_load($ctx['uid'], $ctx['acc']);
    return '<div class="gsw-dlg" id="gswCompose" hidden role="dialog" aria-modal="true" aria-labelledby="gswCT"><form class="gsw-box" id="gswForm" data-konto="' . (int)$ctx['acc'] . '" novalidate>'
        . '<h2 id="gswCT">Neuer Beitrag</h2><p class="gsw-note gsw-as"><span>Senden als</span> <b data-no-i18n>' . e((string)$row['handle'] !== '' ? '@' . $row['handle'] : (string)$row['did']) . '</b></p><p class="gsw-note" id="gswReplyLine" hidden><span>Antwort an</span> <b data-no-i18n></b></p><p class="gsw-note" id="gswQuoteLine" hidden><span>Zitat von</span> <b data-no-i18n></b></p>'
        . '<div id="gswParts"></div><template id="gswPartT"><fieldset class="gsw-part"><legend class="gsw-sr">Beitrag</legend>'
        . '<textarea rows="4" class="gsw-text" aria-label="Text" placeholder="Was gibt es Neues?"></textarea><p class="gsw-cnt" aria-live="polite">0 / 300</p>'
        . '<div class="gsw-tools"><label class="gsw-act">' . gn_ui('bild') . ' <span>Bilder</span><input type="file" class="gsw-in-img" accept="image/jpeg,image/png,image/webp,image/gif" multiple></label>'
        . '<label class="gsw-act">' . gn_ui('video') . ' <span>Video</span><input type="file" class="gsw-in-vid" accept="video/mp4"></label>' . $act('gsw-cardbtn', 'link', 'Linkkarte')
        . ($ctx['translate'] ? $act('gsw-suggest', 'welt', 'Übersetzen') : '') . $act('gsw-partdel', 'kreuz', 'Teil entfernen') . '</div>'
        . '<div class="gsw-cardrow" hidden><label class="gsw-f"><span>Adresse für die Linkkarte</span><input type="url" class="gsw-cardurl" maxlength="2000" placeholder="https://"></label><p class="gsw-cardinfo gsw-note" data-no-i18n></p></div>'
        . '<div class="gsw-prev"></div><div class="gsw-sugg" hidden><p class="gsw-note">Vorschlag – der Text oben bleibt, bis du ihn übernimmst.</p><p class="gsw-suggtext" data-no-i18n></p>' . $act('gsw-use', 'ok', 'Übernehmen') . '</div></fieldset></template>'
        . '<button type="button" class="gsw-act" id="gswAddPart">' . gn_ui('plus') . ' <span>Weiteren Teil anfügen</span></button>'
        . '<div class="gsw-opts"><label class="gsw-f"><span>Sprache</span><select id="gswLang">' . $langs . '</select></label>'
        . '<label class="gsw-f" hidden><span>Sprachkürzel (z. B. eo)</span><input type="text" id="gswLangMore" maxlength="3" autocomplete="off" autocapitalize="off" spellcheck="false"></label>'
        . '<label class="gsw-f"><span>Wer darf antworten?</span><select id="gswGate"><option value="all">Alle</option><option value="none">Niemand</option><option value="following">Wem ich folge</option><option value="follower">Meine Follower</option><option value="mention">Erwähnte</option>' . $lists . '</select></label>'
        . ($ctx['translate'] ? '<label class="gsw-f"><span>Übersetzen nach</span><select id="gswTarget"><option value="en">Englisch</option><option value="de">Deutsch</option><option value="fr">Französisch</option><option value="ja">Japanisch</option></select></label>' : '')
        . '</div><label class="gsw-check"><input type="checkbox" id="gswQuotes" checked> <span>Zitate erlauben</span></label>'
        . ($labels !== '' ? '<fieldset class="gsw-labels"><legend>Kennzeichnung (18+)</legend>' . $labels . '</fieldset>' : '')
        . '<p class="gsw-note" id="gswMsg2" role="status" aria-live="polite"></p>'
        . '<div class="gsw-send"><button type="submit" class="btn btn-gold" id="gswSend">Senden</button><button type="button" class="btn" id="gswClose">Schließen</button></div></form></div>';
}
function gsw_write_own_server(array $ctx): bool { require_once __DIR__ . '/ghostsky_write.php'; return gsw_own_server($ctx); }

/** Übersetzungen nur hier (inc/data/ghostsky_web.tsv), nicht im öffentlichen Wörterbuch */
function gsw_dict_html(): string {
    $out = ['en' => [], 'fr' => [], 'ja' => []];
    foreach (@file(APP_ROOT . '/inc/data/ghostsky_web.tsv', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || str_starts_with($line, '//')) continue;
        $c = array_map('trim', explode("\t", $line));
        if (count($c) === 4) { $out['en'][$c[0]] = $c[1]; $out['fr'][$c[0]] = $c[2]; $out['ja'][$c[0]] = $c[3]; }
    }
    // eigene Abzeichen von GhostLabels: ihr englischer Name kommt aus der Verwaltung dort
    try { require_once __DIR__ . '/ghostlabels.php'; if (lbl_conf()) foreach (lbl_own() as $d) if ($d['name_en'] !== '') foreach (['en', 'fr', 'ja'] as $l) $out[$l][$d['name_de']] ??= $d['name_en']; }
    catch (Throwable $e) { error_log('ghostsky (abzeichen): ' . get_class($e)); }
    return '<script type="application/json" class="gn-dict-extra">' . json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
        . '</script><script src="assets/js/dict-extra.js"></script>';
}

/** Zeile für die Datenschutzerklärung [Dienst, Daten, Zweck, Empfänger, Rechtsgrundlage, Speicherdauer] */
function gsw_datenschutz(): array {
    return ['GhostSky im Browser (ghostsky.php)',
        'Handle und Kennung (DID) der verbundenen Konten, Adresse ihres Servers, Zugriffs- und Erneuerungs-Token samt Schlüssel (verschlüsselt); abgerufene Beiträge nur kurz verschlüsselt zwischengespeichert; beim Laden von Bildern und Videos deine IP-Adresse und Browser-Kennung',
        'dein Bluesky- bzw. AT-Konto in GhostNode lesen; schreiben nur, wenn du es je Konto erlaubst: Beiträge (samt Bildern, Videos, Linkkarten), Antworten, Gefällt-mir, Teilen, Lesezeichen, Folgen, Stummschalten, Löschen eigener Beiträge; erlaubst du zusätzlich „Profil und Ordnung“: Profil (Name, Beschreibung, Pronomen, Webseite, Profil- und Titelbild, angehefteter Beitrag), Stummschalten und Blockieren von Konten (Blockieren ist im Netzwerk öffentlich), stumme Wörter, ausgeblendete Beiträge, angeheftete Feeds und abonnierte Label-Dienste samt deiner Wahl je Label (in den Einstellungen deines Kontos), Listen, Sperrlisten und Starterpakete samt Mitgliedern (bei Bluesky öffentlich), abonnierte Sperrlisten (Blockieren ist öffentlich), zu deinem Schutz die zuletzt bekannten abonnierten Label-Dienste samt deiner Wahl je Label (bei uns, bis du trennst), „Allen folgen“ nach Bestätigung (bei uns liegt dafür bis zu 2 Tage verschlüsselt, wem schon gefolgt wurde), den Live-Status (Adresse, Titel, Dauer; öffentlich) sowie Meldungen an die Bluesky-Moderation (Grund, dein Text, der gemeldete Beitrag bzw. das Konto; bei uns bleibt nur eine Prüfsumme gegen doppeltes Senden); keine Direktnachrichten. Die Einstellungen deines Kontos werden dafür gelesen und vollständig zurückgeschrieben; ein dort hinterlegtes Geburtsdatum speichern, zeigen oder protokollieren wir nicht. Entwürfe liegen verschlüsselt nur auf unserem Server. Bilder werden vor dem Senden neu kodiert (ohne Aufnahme- und Ortsangaben); bei Videos entfernt unser Server vorher die üblichen Begleitangaben in der Datei (Ort, Gerät, Aufnahmezeit, Namen) und Zusatzspuren (z. B. GPS-Aufzeichnungen). Bild und Ton selbst bleiben unverändert: Angaben, die manche Kameras in das Bild selbst schreiben (auch unsichtbar im Videostrom), bleiben erhalten – eine vollständige Entfernung ist nicht zugesichert. Mitteilungen: je Verbindung merken wir uns, bis wann du sie gesehen hast; nur wenn du „Mitteilungen erlaubst“, ändern wir auf deinen Klick den Gelesen-Stand, die Mitteilungs-Einstellungen und Beitrags-Abos bei deinem Konto. Schaltest du GhostPush für GhostSky ein (Standard aus), ruft unser Server deine Mitteilungen im Hintergrund höchstens alle 5 Minuten ab. Gespeichert werden dafür der Zeitpunkt des Einschaltens, die gewählten Arten und kurze Prüfsummen der bereits geprüften Einträge (höchstens 300); die Meldung nennt nur Art und Anzahl, nie Namen oder Inhalte',
        'eigener Server; dein PDS und die App-Ansicht von Bluesky (Bluesky Social, PBC, USA); Videos gehen zum Verarbeiten an den Video-Dienst video.bsky.app (USA); veröffentlichte Beiträge sind öffentlich und werden im Netzwerk verteilt; für Linkkarten ruft unser Server die genannte Seite ab; Bilder und Videos lädt dein Browser direkt von cdn.bsky.app und video.bsky.app (USA); „Übersetzen“ nur auf Klick über GhostTranslate',
        'Art. 6 Abs. 1 lit. b DSGVO (Verbinden auf eigenen Wunsch); Übermittlung in die USA: Art. 49 Abs. 1 lit. b DSGVO',
        'bis du die Verbindung trennst oder dein Konto löschst (dann wird sie widerrufen und gelöscht); Zwischenspeicher bei laufendem Aufgabenplaner höchstens 15 Minuten; Sende-Stände 2 Tage (danach nur noch die Einmal-Kennung ohne Inhalt, bis dein Konto gelöscht wird); Entwürfe bis du sie sendest oder löschst bzw. dein Konto löschst; Veröffentlichtes bleibt beim Server deines Kontos und im Netzwerk, bis du es löschst (Kopien anderer Stellen können bleiben)'];
}
/** Datenexport (Mein Bereich): nur Handle, Kennung und Datum */
function gsw_export(int $uid): array {
    require_once __DIR__ . '/ghostsky_write.php';
    require_once __DIR__ . '/ghostsky_notify.php';
    $o = array_map(fn($a) => ['handle' => $a['handle'], 'did' => $a['did'], 'verbunden' => date('c', $a['created'])] + gsn_export($uid, $a['id']), atpc_accounts($uid));
    if ($d = gsw_draft_export($uid)) $o['entwuerfe'] = $d;
    return $o;
}
