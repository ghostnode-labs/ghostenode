<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 18+-Galerie: Quelle „𝕏 X“ über die GhostNode Social API (Anbieter „fxtwitter“: api.fxtwitter.com, MIT-Projekt FxEmbed eines
 * Dritten – GRAUZONE). Freigabe (inc/modules/nsfwsocial.php): Vorgabe „besitzerin“ = nur du; „… fxtwitter alle“ = jedes Konto,
 * das durch das 18+-Tor der Galerie kommt (normaler Schlüssel der Webseite). Nie für den Bot, nie nach Discord, keine gespeicherten Suchen.
 * Je Konto eine eigene Liste von X-Konten (wie die Subreddit-Liste), „alle gemischt“ oder ein Konto; Fotos (pbs.twimg.com) und
 * Videos/GIFs (video.twimg.com, mp4 + HLS) direkt von X in den Browser. Seiten über den Cursor von FxTwitter.
 * Keine Suche (FxTwitter hat sie abgeschaltet). Not-Aus ⇒ nichts. Sperrlisten auf Text und Kontoname.
 */
require_once __DIR__ . '/nsfwsocial.php';

const NSFW_X_MAX = 25;
const NSFW_X_MIX = 8;   // „alle gemischt“: höchstens so viele Konten je Abruf
const NSFW_X_SETUP = 'X kommt über die GhostNode Social API (FxTwitter – Grauzone). Auf dem Server als root: „ghostnode socialapi install“ und „ghostnode socialapi fxtwitter an“ (für alle: „… fxtwitter alle“).';

function nsfw_x_name(string $s): string {
    $s = trim(preg_replace('#^(https://(www\.)?(x|twitter)\.com/)?@?#i', '', trim($s)), '/');
    return preg_match('/^[A-Za-z0-9_]{1,15}$/', $s) ? $s : '';
}
function nsfw_x_page_ok(string $u): bool {
    return strlen($u) <= 200 && preg_match('#^https://x\.com/(?:[A-Za-z0-9_]{1,15}|i)/status/[0-9]{5,25}$#', $u) === 1;
}

/** ['accounts' => [['name' => …, 'media_only' => bool], …], 'block' => [...]] */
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
    return ['accounts' => array_slice(array_values($acc), 0, NSFW_X_MAX), 'block' => array_slice($block, 0, 200)];
}

/** Liste speichern (CSRF/Recht prüft nsfw.php vorher). Ungültige Namen ⇒ nichts gespeichert. */
function nsfw_x_cfg_save(int $uid, string $json, string $block): array {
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
    set_setting('nsfw_x_' . $uid, json_encode(['accounts' => array_values($acc), 'block' => $words], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    audit('NSFW-Galerie: X-Konten gespeichert', count($acc) . ' Konten, ' . count($words) . ' Sperrwörter');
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
    if (nsfw_social_blocked([$text], array_filter([strtolower($handle)], 'strlen'), $block)) { $blocked = true; return null; }
    $img = $m['t'] === 'image' ? $m['src'] : $thumb;
    $post = nsfw_post('x', $id, $img, $img, $thumb, $m['t'] === 'image' ? 'jpg' : 'mp4', (int)$m['w'], (int)$m['h'], !empty($it['nsfw']) ? 'e' : 's',
        (int)($it['statistics']['likes'] ?? 0), (int)($it['statistics']['shares'] ?? 0), $handle !== '' ? ['@' . strtolower($handle)] : [], $handle !== '' ? [$handle] : [], [], $P, (string)($it['created_at'] ?? ''));
    $post['video'] = false;
    $post['media'] = $media;
    $post['title'] = mb_substr($text, 0, 200);
    $post['page'] = $page;
    $post['acct'] = $handle;
    return $post;
}

/** Cursor „alle gemischt“: Konto → Cursor, als base64url(JSON) – geprüft beim Lesen */
function nsfw_x_cursor_pack(array $c): string { return $c ? rtrim(strtr(base64_encode(json_encode($c)), '+/', '-_'), '=') : ''; }
function nsfw_x_cursor_unpack(string $s): array {
    if ($s === '' || strlen($s) > 4000 || !preg_match('/^[A-Za-z0-9_-]+$/', $s)) return [];
    $j = json_decode((string)base64_decode(strtr($s, '-_', '+/')), true);
    $out = [];
    foreach (is_array($j) ? $j : [] as $k => $v) if (nsfw_x_name((string)$k) !== '' && is_string($v) && preg_match('/^[A-Za-z0-9_=-]{1,200}$/', $v)) $out[strtolower((string)$k)] = $v;
    return $out;
}

/** Suche für nsfw_search(): $q = Konto aus der eigenen Liste oder leer = alle gemischt → ['posts', 'more', 'hidden', 'notes', 'cursor'] */
function nsfw_x_search(array $P, string $q, string $rating, int $page, int $limit, string $cursor = '', ?int $uid = null): array {
    if (!nsfw_social_on('x')) throw new NsfwError('Unbekannte Bilder-Quelle.');
    if (nsfw_social_panic()) return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => ''];
    if (!nsfw_social_ready('x')) throw new NsfwError(nsfw_social_owner() ? NSFW_X_SETUP : 'X ist gerade nicht erreichbar.');
    $cfg = nsfw_x_cfg($uid ?? nsfw_uid());
    $q = trim($q);
    if ($q !== '') {
        $n = nsfw_x_name($q);
        if ($n === '') throw new NsfwError('Ungültiger X-Name.');
        $acc = array_values(array_filter($cfg['accounts'], fn($a) => strcasecmp($a['name'], $n) === 0));
        if (!$acc) throw new NsfwError('@' . $n . ' steht nicht in deiner Liste – unter ⚙ Einstellungen → X hinzufügen.');
    } else {
        $acc = array_slice($cfg['accounts'], 0, NSFW_X_MIX);
        if (!$acc) throw new NsfwError('Noch keine X-Konten – unter ⚙ Einstellungen → X hinzufügen.');
    }
    $adult = $rating !== 'safe';
    $prev = $page > 1 ? nsfw_x_cursor_unpack($cursor) : [];
    if ($page > 1 && !$prev) return ['posts' => [], 'more' => false, 'hidden' => 0, 'notes' => [], 'cursor' => ''];
    $all = []; $next = []; $errors = []; $hidden = 0;
    foreach ($acc as $a) {
        $key = strtolower($a['name']);
        if ($page > 1 && !isset($prev[$key])) continue;   // dieses Konto ist schon zu Ende
        $qs = ['type' => $a['media_only'] ? 'media' : 'statuses', 'limit' => 40] + ($page > 1 ? ['cursor' => $prev[$key]] : []);
        [$code, $j] = nsfw_social_call('x', '/v1/fxtwitter/feed/' . rawurlencode($a['name']), $qs, $adult);
        if ($code !== 200 || empty($j['ok']) || !is_array($j['items'] ?? null)) { $errors[] = '@' . $a['name'] . ': ' . nsfw_social_err('X', $code, $j, NSFW_X_SETUP); continue; }
        $c = (string)($j['cursor'] ?? '');
        if ($c !== '' && preg_match('/^[A-Za-z0-9_=-]{1,200}$/', $c) && ($j['items'] ?? []) !== []) $next[$key] = $c;
        foreach ($j['items'] as $it) {
            if (!is_array($it)) continue;
            if (!$adult && !empty($it['nsfw'])) continue;   // doppelt gesichert (der Dienst filtert ohne adult=1 selbst)
            $p = nsfw_x_post($it, $P, $cfg['block'], $blocked);
            if ($p === null) { if ($blocked) $hidden++; continue; }
            if (!nsfw_allowed($p, $rating)) { $hidden++; continue; }
            $all[$p['key']] = $p;
        }
    }
    if ($errors && !$all && count($errors) === count($acc)) throw new NsfwError(count($acc) === 1 ? substr($errors[0], strpos($errors[0], ': ') + 2) : implode(' · ', array_slice($errors, 0, 3)));
    $all = array_values($all);
    usort($all, fn($a, $b) => strcmp((string)$b['created'], (string)$a['created']));
    return ['posts' => $all, 'more' => $next !== [], 'hidden' => $hidden, 'notes' => $page === 1 ? $errors : [], 'cursor' => nsfw_x_cursor_pack($next)];
}

/** Für die Seite (window.NS.x) – nur aufrufen, wenn die Quelle für diese Person an ist */
function nsfw_x_view(int $uid): array {
    $c = nsfw_x_cfg($uid);
    $owner = nsfw_social_owner();
    return ['ready' => nsfw_social_ready('x'), 'hint' => $owner ? NSFW_X_SETUP : 'X ist gerade nicht erreichbar.', 'owner' => $owner, 'accounts' => $c['accounts'], 'block' => $c['block']];
}
