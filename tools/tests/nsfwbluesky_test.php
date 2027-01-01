<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 18+-Galerie-Quelle „GhostSky 18+“ (Bluesky; Besitzerin oder Einzelrecht medien.ghostsky18 + volles 18+-Tor) über die GhostSocial API – nur Attrappen ($GLOBALS['__sa_transport'] bzw.
 * ein nachgebildeter Dienst und die Seite medien.php auf 127.0.0.1), kein Netz, keine echten Konten.
 *   php tools/tests/nsfwbluesky_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nsfwbluesky_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$tmp = sys_get_temp_dir() . '/gnbs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nsfw.php';
require_once $root . '/inc/modules/nsfwbluesky.php';
require_once $root . '/inc/modules/medien.php';
require_once $root . '/inc/modules/medien_ablage.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/core/userperms.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp . '/data');
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
set_setting('discord_nsfw_off', '');
set_setting('nsfw_cfg', '{}');
$err = function (callable $f) { try { $f(); } catch (NsfwError $e) { return $e->getMessage(); } return ''; };

putenv('GN_SOCIALAPI_URL'); putenv('GN_SOCIALAPI_KEY'); putenv('GN_SOCIALAPI_OWNER_KEY');
$W = str_repeat('w', 64); $O = str_repeat('o', 64);
$env = $tmp . '/socialapi-web.env';
file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\n");
putenv('GN_SOCIALAPI_ENV=' . $env); sa_cfg(true);

$did = 'did:plc:abcdefghijklmnopqrstuvwx';
$img = fn(string $r) => ['type' => 'image', 'url' => 'https://cdn.bsky.app/img/feed_fullsize/plain/' . $did . '/' . $r . '@jpeg', 'preview' => 'https://cdn.bsky.app/img/feed_thumbnail/plain/' . $did . '/' . $r . '@jpeg', 'width' => 800, 'height' => 600, 'alt' => 'Ein Fuchs'];
$vid = ['type' => 'video', 'url' => 'https://video.bsky.app/watch/x/playlist.m3u8', 'hls' => 'https://video.bsky.app/watch/x/playlist.m3u8', 'preview' => 'https://video.bsky.app/watch/x/thumbnail.jpg', 'alt' => ''];
$post = fn(string $r, array $x = []) => array_merge(['provider' => 'bluesky', 'id' => $did . '/' . $r, 'url' => 'https://bsky.app/profile/anna.bsky.social/post/' . $r,
    'author' => ['id' => $did, 'handle' => 'anna.bsky.social', 'name' => 'Anna'], 'description' => 'Hallo #furryart', 'media' => [$img($r)], 'statistics' => ['likes' => 3, 'shares' => 1],
    'nsfw' => false, 'created_at' => '2026-12-05T13:14:46.000Z', 'tags' => ['furryart']], $x);
$calls = []; $replies = []; $reply = [200, ['ok' => true, 'items' => [], 'cursor' => '']];
$GLOBALS['__sa_transport'] = function (string $url, array $headers, ?string $body) use (&$calls, &$reply, &$replies) {
    $calls[] = [$url, $headers];
    $path = rawurldecode((string)parse_url($url, PHP_URL_PATH));
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    $r = $replies[$path . '|' . ($q['q'] ?? '')] ?? $replies[$path] ?? $reply;
    return [$r[0], json_encode($r[1])];
};
$qs = function (string $url) { parse_str((string)parse_url($url, PHP_URL_QUERY), $q); return $q; };
$path = fn(string $url) => rawurldecode((string)parse_url($url, PHP_URL_PATH));
$ok = fn(array $items, string $cursor = '') => [200, ['ok' => true, 'items' => $items, 'cursor' => $cursor]];
$search = fn(string $q, string $rating = 'all', int $page = 1, string $cursor = '') => nsfw_search('bluesky', $q, $rating, 'new', $page, 40, $cursor);

// ---- Konten: Besitzerin ($A), Mitglied ohne Verified ($M), Verified ohne Recht ($B), Recht + Tor ($F), Recht ohne Verified ($S), RootAdmin ($R)
$tag = bin2hex(random_bytes(3));
$mkrole = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]);
    return $r;
};
$role = $mkrole('NSP', ['nsfw.browse', 'media.browse']);
$A = auth_owner_id() ?: auth_create('nspa' . $tag, 'Test-Passwort-123!', 1, 'Anna');
$M = auth_create('nspm' . $tag, 'Test-Passwort-123!', $mkrole('NSM', ['media.browse']), 'Mia');
$B = auth_create('nspb' . $tag, 'Test-Passwort-123!', $role, 'Ben');
$F = auth_create('nspf' . $tag, 'Test-Passwort-123!', $role, 'Frieda');
$S = auth_create('nsps' . $tag, 'Test-Passwort-123!', $role, 'Sina');
$R = auth_create('nspr' . $tag, 'Test-Passwort-123!', 1, 'Root');
$Q = auth_create('nspq' . $tag, 'Test-Passwort-123!', $mkrole('NSQ', ['nsfw.browse', 'media.browse', NSFW_BSKY_PERM]), 'Quinn');   // „Recht“ über eine Rolle
file_put_contents($tmp . '/superusers', 'nspr' . $tag . "\n" . user_load($A)['username'] . "\n");
$vids = [];
$verify = function (int $u) use (&$vids, $tag) {
    $v = $vids[$u] = 'usr_' . substr(md5($u . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$u]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$u, $v, 'VR' . $u, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$v]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$v, 'VR' . $u, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$v]);
    set_setting('nsfw_age_' . $u, date('c'));
    set_setting('media_mode_' . $u, 'nsfw');   // Medien: Modus NSFW gewählt (Standard wäre SFW)
};
foreach ([$A, $B, $F, $R, $Q] as $u) $verify($u);
foreach ([$A, $F, $S, $R, $Q] as $u) test_2fa_account($u);
// jeder Abschnitt beginnt mit leerer Bremse (außer im Brems-Test selbst)
$bremse0 = function () { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $x) @unlink($x); };
$as = function (int $u) use ($bremse0) { if (empty($GLOBALS['__bremse_zaehlt'])) $bremse0(); $_SESSION = []; if ($u) test_2fa_login($u); current_user(true); };
$web = ['via' => 'web'];
$as($A);
$uid = nsfw_uid();
t($uid === $A && nsfw_bsky_access() === 'owner', 'Besitzerin: echtes Konto erkannt');

// ---- Quelle: Besitzerin oder Einzelrecht, nur NSFW
$P = NSFW_PROVIDERS['bluesky'];
t($P[3] === 'bluesky' && $P[4] === true && $P[5] === false && in_array('bluesky', NSFW_SOCIAL_SOURCES, true) && in_array('bluesky', NSFW_SOCIAL_OWNER_ONLY, true), 'Quelle vorhanden: nur NSFW, GhostSocial-Quelle, nur Besitzerin');
t(!isset(MEDIEN_SFW_SOURCES['bluesky']) && !isset(medien_sfw_sources(1)['bluesky']), 'SFW-Modus: Quelle gibt es nicht');
t(NSFW_SOCIAL_IMG_HOSTS['bluesky'] === ['cdn.bsky.app', 'video.bsky.app'] && NSFW_SOCIAL_VIDEO_HOSTS['bluesky'] === ['video.bsky.app'] && in_array('video.bsky.app', NSFW_SOCIAL_HLS_HOSTS, true), 'erlaubte Rechner genau cdn.bsky.app und video.bsky.app');
foreach (['aus', 'besitzerin', 'alle'] as $acc) {
    $GLOBALS['__sa_access'] = ['bluesky' => $acc];
    $as($B); $GLOBALS['__sa_superuser'] = false; $GLOBALS['__nsfw_gate18'] = true;
    t(!nsfw_social_on('bluesky') && !nsfw_provider_on('bluesky') && !in_array('video.bsky.app', nsfw_social_media_hosts(), true) && !nsfw_host_allowed('cdn.bsky.app'), 'andere mit 18+-Tor: nie sichtbar, kein Rechner in CSP/Proxy (Freigabe „' . $acc . '“)');
    $as($A); $GLOBALS['__sa_superuser'] = true;
    t(nsfw_social_on('bluesky') && in_array('video.bsky.app', nsfw_social_media_hosts(), true), 'Besitzerin: sichtbar (Freigabe „' . $acc . '“)');
}
$as($B); $GLOBALS['__sa_superuser'] = false; $GLOBALS['__sa_access'] = ['bluesky' => 'alle']; $calls = [];
t($err(fn() => $search('#fox')) === 'Unbekannte Bilder-Quelle.' && $err(fn() => nsfw_bsky_cfg_save($uid, '#fox', '')) === 'Unbekannte Aktion.' && !$calls, 'andere: Suche und Speichern abgelehnt, kein Abruf');
$as($A); $GLOBALS['__sa_superuser'] = true;
set_setting('discord_nsfw_off', '1');
t(!nsfw_social_on('bluesky') && $err(fn() => $search('#fox')) === 'Unbekannte Bilder-Quelle.' && !nsfw_host_allowed('cdn.bsky.app') && !$calls, 'Not-Aus: Quelle zu, auch für die Besitzerin');
set_setting('discord_nsfw_off', '');
t($err(fn() => $search('#fox', 'safe')) === 'GhostSky 18+ hat keine jugendfreien Inhalte.' && $err(fn() => $search('#fox', 'general')) !== '' && !$calls, '„sicher“/SFW: keine Suche');

// ---- Konto erkennen
foreach (['@Anna.bsky.social' => 'anna.bsky.social', 'anna.bsky.social' => 'anna.bsky.social', '@anna' => 'anna.bsky.social', 'https://bsky.app/profile/anna.bsky.social' => 'anna.bsky.social',
    'bsky.app/profile/anna.example.org/post/3abc' => 'anna.example.org', 'https://bsky.app/profile/' . $did => $did, '@art.example.org' => 'art.example.org',
    'fuchs' => '', 'node.js' => '', '#fox' => '', 'https://evil.example/profile/x' => '', '@a b' => ''] as $in => $want) t(nsfw_bsky_account($in) === $want, 'Konto „' . $in . '“ → „' . $want . '“');

// ---- Hashtag, Text, Konto
$replies = ['/v1/bluesky/search' => $ok([$post('1'), $post('2', ['nsfw' => true, 'media' => [$vid], 'created_at' => '2026-12-04T00:00:00Z']),
    $post('3', ['media' => [['type' => 'image', 'url' => 'https://evil.example/a.jpg', 'preview' => 'https://evil.example/a.jpg']]]), $post('4', ['media' => []])], 'c1')];
$calls = [];
$r = $search('#FurryArt  #fox');
$c = $calls[0]; $q = $qs($c[0]);
t($path($c[0]) === '/v1/bluesky/search' && $q['q'] === '#furryart #fox' && $q['type'] === 'media' && $q['adult'] === '1' && in_array('Authorization: Bearer ' . $O, $c[1], true), 'Hashtags: eine Suche mit allen, Art „media“, Besitzerin-Schlüssel');
$by = array_column($r['posts'], null, 'key');
t(count($r['posts']) === 2 && $by['bluesky:' . $did . '/1']['rating'] === 'q' && $by['bluesky:' . $did . '/2']['rating'] === 'e', 'nur Bild/Video von erlaubten Rechnern; Kennzeichnung → e, sonst q');
$v = $by['bluesky:' . $did . '/2'];
t($v['media'][0]['t'] === 'video' && ($v['media'][0]['hls'] ?? '') === $vid['url'] && $v['preview'] === $vid['preview'] && $v['page'] === 'https://bsky.app/profile/anna.bsky.social/post/2' && $v['acct'] === 'anna.bsky.social' && $v['tags'] === ['furryart'], 'Video als HLS, Vorschaubild, Beitrags-Adresse, Konto, Hashtags');
t($r['more'] === true && $r['cursor'] !== '', 'weitere Seite über Cursor');
$calls = []; $r2 = $search('#FurryArt #fox', 'all', 2, $r['cursor']);
t(count($calls) === 1 && $qs($calls[0][0])['cursor'] === 'c1', 'Seite 2 mit dem Cursor des Dienstes');
$calls = [];
t($search('#anderes', 'all', 2, $r['cursor'])['posts'] === [] && $search('#fox', 'all', 2, 'kaputt!')['posts'] === [] && !$calls, 'fremder/kaputter Cursor: kein Abruf');
t(array_column($search('#furryart', 'explicit')['posts'], 'id') === [$did . '/2'], '„explizit“: nur gekennzeichnete');
$calls = []; $search('roter fuchs');
t($qs($calls[0][0])['q'] === 'roter fuchs' && $path($calls[0][0]) === '/v1/bluesky/search', 'freier Text');
$replies['/v1/bluesky/feed/anna.bsky.social'] = $ok([$post('5')], '2026-11-30T00:00:00Z');
$calls = []; $r = $search('@anna');
t($path($calls[0][0]) === '/v1/bluesky/feed/anna.bsky.social' && $qs($calls[0][0])['type'] === 'media' && count($r['posts']) === 1, 'Konto: Beiträge mit Medien');
$calls = []; $search('https://bsky.app/profile/' . $did);
t($path($calls[0][0]) === '/v1/bluesky/feed/' . $did, 'Profil-Adresse mit did');

// ---- leer = eigene Liste
$replies = [];
t(str_contains($err(fn() => $search('')), 'Einstellungen → GhostSky 18+'), 'leere Liste: Hinweis');
$c = nsfw_bsky_cfg_save($uid, "#Fox\n@anna.bsky.social, #fox\nhttps://bsky.app/profile/ben.bsky.social", "werbung\nSpoiler");
t($c === ['tags' => ['fox'], 'accounts' => ['anna.bsky.social', 'ben.bsky.social'], 'block' => ['werbung', 'spoiler']], 'Liste gespeichert (geprüft, ohne Doppelte)');
foreach (['blabla', '#a-b', '#loli', '@lolifan.bsky.social', '#cutelolis'] as $bad) t($err(fn() => nsfw_bsky_cfg_save($uid, '#ok ' . $bad, '')) !== '' && nsfw_bsky_cfg($uid)['tags'] === ['fox'], 'Eintrag „' . $bad . '“ abgelehnt, nichts gespeichert');
t($err(fn() => nsfw_bsky_cfg_save($uid, implode(' ', array_map(fn($i) => '#t' . $i, range(1, NSFW_BSKY_TAGS_MAX + 1))), '')) !== '' && $err(fn() => nsfw_bsky_cfg_save($uid, implode(' ', array_map(fn($i) => '@k' . $i, range(1, NSFW_BSKY_ACC_MAX + 1))), '')) !== '', 'Grenzen der Liste');
t(nsfw_bsky_view($uid)['chips'] === ['#fox', '@anna.bsky.social', '@ben.bsky.social'] && str_contains(nsfw_bsky_ui($uid)['open'], 'Auf Bluesky öffnen'), 'Angaben für die Seite');
$replies = ['/v1/bluesky/search|#fox' => $ok([$post('6', ['created_at' => '2026-12-01T00:00:00Z'])], 's1'), '/v1/bluesky/feed/anna.bsky.social' => $ok([$post('7', ['created_at' => '2026-12-03T00:00:00Z']), $post('6')], 'f1'),
    '/v1/bluesky/feed/ben.bsky.social' => [502, ['ok' => false, 'error' => ['code' => 'upstream_error']]]];
$calls = []; $r = $search('');
t(count($calls) === 3 && array_column($r['posts'], 'id') === [$did . '/6', $did . '/7'] && $r['more'] && count($r['notes']) === 1 && str_starts_with($r['notes'][0], '@ben.bsky.social: '), 'gemischt: nach Zeit, doppelte nur einmal, Ausfall als Hinweis');
$replies['/v1/bluesky/feed/anna.bsky.social'] = [429, ['ok' => false, 'error' => ['code' => 'rate_limited']]];
$calls = []; $r2 = $search('', 'all', 2, $r['cursor']);
t(count($calls) === 2 && $r2['more'] && count(nsfw_bsky_cursor_unpack($r2['cursor'])) === 2, 'Seite 2: nur Quellen mit Cursor; gebremste Quelle behält ihre Stelle');

// ---- Suche verweigert (403)
$replies = ['/v1/bluesky/search' => [502, ['ok' => false, 'error' => ['code' => 'provider_refused', 'upstream' => 403]]]];
$m = $err(fn() => $search('#fox'));
t($m === NSFW_BSKY_REFUSED && str_contains($m, '403') && str_contains($m, 'ohne Anmeldung'), '403: verständliche Meldung');

// ---- Minderjährigenschutz (auch Besitzerin ohne Filter)
$GLOBALS['__nsfw_owner_free'] = true;
nsfw_cfg_save(['blacklist' => ['gore']] + nsfw_cfg());
$bad = [
    'Text' => $post('b1', ['description' => 'so ein loli']),
    'Text deutsch' => $post('b2', ['description' => 'Bild von einem Schulmädchen']),
    'Alt-Text' => $post('b3', ['media' => [['alt' => 'a child'] + $img('b3')]]),
    'Hashtag (Feld)' => $post('b4', ['tags' => ['shota']]),
    'Hashtag (Text, zusammengeklebt)' => $post('b5', ['description' => 'neu #cutelolis', 'tags' => []]),
    'Handle' => $post('b6', ['author' => ['handle' => 'loli-art.bsky.social', 'name' => 'A']]),
    'Anzeigename' => $post('b7', ['author' => ['handle' => 'x.bsky.social', 'name' => 'underage fan']]),
    'japanisch' => $post('b8', ['description' => 'ロリ イラスト']),
    'eigenes Sperrwort' => $post('b9', ['description' => 'Werbung hier']),
];
foreach ($bad as $label => $it) {
    $replies = ['/v1/bluesky/search' => $ok([$it, $post('gut')])];
    $r = $search('fuchs');
    t(array_column($r['posts'], 'id') === [$did . '/gut'] && $r['hidden'] === 1, 'gesperrt: ' . $label);
}
$calls = [];
foreach (['loli', '#loli', '#fox #shota', 'little child', '@lolifan.bsky.social', 'ロリ', '#cutelolis', 'werbung'] as $s) t($err(fn() => $search($s)) === 'Diese Suche ist gesperrt.', 'gesperrte Suche „' . $s . '“');
t(!$calls, 'gesperrte Suchen: kein Abruf');
$GLOBALS['__nsfw_owner_free'] = false;
$replies = ['/v1/bluesky/search' => $ok([$post('k', ['description' => 'viel gore'])])];
t($search('fuchs')['posts'] === [], 'mit Filter: eigene Blacklist wirkt wie bei den anderen Quellen');
nsfw_cfg_save(['blacklist' => []] + nsfw_cfg());

// ---- nie Favorit/Discord; Speichern nur Bilder (kein HLS)
$replies = ['/v1/bluesky/search' => $ok([$post('1'), $post('2', ['media' => [$vid]])])];
$r = $search('fuchs'); $by = array_column($r['posts'], null, 'id');
t($err(fn() => nsfw_post_from_input(json_encode($by[$did . '/1']))) === 'Ungültiger Beitrag.', 'nie Favorit (auch nicht Besitzerin)');
t($err(fn() => nsfw_discord_payload($by[$did . '/1'])) !== '', 'nie nach Discord');
t(count(ma_files($by[$did . '/1'])) === 1 && ma_files($by[$did . '/2']) === [], 'Speichern: Bild ja, HLS-Video (und dessen Vorschaubild) nicht');

// ---- Startansicht
require_once $root . '/inc/modules/nsfwstart.php';
$h = nsfw_start_render(['bluesky' => array_merge(['name' => 'GhostSky 18+', 'hint' => 'h'], nsfw_bsky_ui($uid))], ['owner' => true, 'favs' => [], 'saved' => []]);
t(str_contains($h, 'data-open="bluesky"') && str_contains($h, 'data-quick="bluesky" data-q="#fox"') && str_contains($h, 'nur du + Freigeschaltete · US') && str_contains($h, 'nur du und Freigeschaltete'), 'Start: Kachel und Schnellstarts aus der eigenen Liste');

// ================= Seite (medien.php) gegen einen nachgebildeten Dienst =================
// ---------------------------------------------------------------- Minderjährigenschutz: alle Felder, auch zusammengesetzt (Prüfung 2027-01-01)
$Pb = nsfw_provider('bluesky'); $Px = nsfw_provider('x'); $d0 = 'did:plc:abcdefghijklmnopqrstuvwx';
$zu = function (array $d = [], string $alt = 'Ein Fuchs', bool $x = false) use ($Pb, $Px, $d0): bool {
    $it = array_replace($x ? ['id' => '123456', 'url' => 'https://x.com/anna/status/123456', 'author' => ['handle' => 'anna', 'name' => 'Anna']]
        : ['id' => $d0 . '/1', 'url' => 'https://bsky.app/profile/anna.bsky.social/post/1', 'author' => ['handle' => 'anna.bsky.social', 'name' => 'Anna']],
        ['description' => 'Hallo', 'tags' => [], 'nsfw' => true, 'created_at' => '', 'media' => [['type' => 'image', 'url' => $m = $x ? 'https://pbs.twimg.com/a' : 'https://cdn.bsky.app/a', 'preview' => $m, 'alt' => $alt]]], $d);
    $p = $x ? nsfw_x_post($it, $Px, [], $b) : nsfw_bsky_post($it, $Pb, [], $b);
    return $p === null || !nsfw_allowed($p, 'all');
};
foreach ([false, true] as $x) {
    $w = $x ? 'X' : 'Bluesky'; $auf = [];
    foreach (['babyfur', 'cubfur', 'furrycub', 'cubporn', 'kidfur', 'cubanthro', 'cubanal', 'cuberotica', 'falconcub', 'twincub', 'boyskid', 'furryсub', 'ｆｕｒｒｙｃｕｂ', 'furrycüb', 'k1dfur', 'americanteen', 'littlegirl', 'little_girl', 'cunny', 'cubs', 'highschool', 'niña', 'девочка', 'сub', 'ageplay'] as $v) { if (!$zu(['tags' => [$v]], '', $x)) $auf[] = "#$v"; if (!$zu(['description' => "neu #$v"], '', $x)) $auf[] = "Text #$v"; }
    foreach (['cunny', 'cubs', 'kiddo', 'babies', 'babyfur', 'teenfox', 'kidfox', 'littlegirl', 'cubanthro', 'falconcub', 'pupskid'] as $v) if (!$zu(['author' => ['handle' => $x ? $v : $v . '.bsky.social', 'name' => 'A']], '', $x)) $auf[] = "@$v";
    foreach (['a little girl', 'cubs', 'cunny', 'сhild', 'с u b', 'c-u-b', 'niña', 'девочка'] as $v) { if (!$zu(['description' => $v], '', $x)) $auf[] = "Text $v"; if (!$zu([], $v, $x)) $auf[] = "Alt $v"; if (!$zu(['author' => ['handle' => 'anna', 'name' => $v]], '', $x)) $auf[] = "Name $v"; }
    t($auf === [], "$w: gesperrt in Hashtag, Text, Alt-Text, Name und Handle" . ($auf ? ' – offen: ' . implode(', ', $auf) : ''));
    $fehl = [];
    foreach (['incubus', 'succubus', 'femboy', 'scuba', 'cubism', 'cube', 'cuban', 'skidmark', 'kidney', 'furryart', 'wolf', 'aged_up'] as $v) if ($zu(['tags' => [$v]], '', $x)) $fehl[] = "#$v";
    foreach (['New fox art! Commissions (open) | DM me', '🔞 minors dni', 'No minors allowed', 'Мой волк'] as $v) if ($zu(['description' => $v], '', $x)) $fehl[] = $v;
    t($fehl === [], "$w: Harmloses bleibt" . ($fehl ? ' – gesperrt: ' . implode(', ', $fehl) : ''));
}
t($zu(['tags' => array_merge(array_map(fn($i) => "t$i", range(1, 30)), ['cunny'])]), 'auch der 31. Hashtag wird geprüft');
t($zu([], str_repeat('x ', 300) . 'child') && $zu([], str_repeat('x', NSFW_BSKY_ALT_MAX)) && !$zu([], str_repeat('x ', 600)), 'langer Alt-Text: ganz geprüft, abgeschnittener gesperrt');
$auf = []; foreach (['#cubfur', '#cunny', 'cunny', 'little girl', '#highschool', '@cunny', 'сhild'] as $v) if ($err(fn() => nsfw_search('bluesky', $v, 'all', 'new', 1, 40, '')) !== 'Diese Suche ist gesperrt.') $auf[] = $v;
t($auf === [], 'gesperrte Suchen gehen nie hinaus ' . implode(', ', $auf));
t($err(fn() => nsfw_bsky_cfg_save(1, '#cunny', '')) !== '' && $err(fn() => nsfw_bsky_cfg_save(1, '@cunny', '')) !== '', '… und lassen sich nicht merken');

// ---- höchstens 6 Einträge je Seite, der Rest beim Weiterblättern
$alt0 = setting('nsfw_bsky_' . nsfw_uid(), '{}'); $tr = $GLOBALS['__sa_transport']; $seen = [];
set_setting('nsfw_bsky_' . nsfw_uid(), json_encode(['tags' => ['fa', 'fb', 'fc', 'fd', 'fe', 'ff', 'fg', 'fh'], 'accounts' => [], 'block' => []]));
$GLOBALS['__sa_transport'] = function ($u, $h, $b) use (&$seen) { $seen[] = $u; return [200, json_encode(['ok' => true, 'items' => [], 'cursor' => 'c1'])]; };
$r1 = nsfw_search('bluesky', '', 'all', 'new', 1, 40, ''); $n1 = count($seen);
$r2 = nsfw_search('bluesky', '', 'all', 'new', 2, 40, $r1['cursor']); $z2 = array_slice($seen, $n1);
t($n1 === 6 && $r1['more'] && count($z2) === 6 && str_contains($z2[0], 'fg') && str_contains($z2[1], 'fh') && !str_contains($z2[0], 'cursor=') && str_contains($z2[2], 'cursor=c1'), 'gemischte Liste: 6 je Seite, Übrige zuerst');
$GLOBALS['__sa_transport'] = function ($u, $h, $b) use (&$seen) { $seen[] = $u; return [200, json_encode(['ok' => true, 'items' => [], 'cursor' => 'c1'])]; };
$cur = ''; $zahl = []; for ($i = 1; $i <= 8; $i++) { $n0 = count($seen); $cur = nsfw_search('bluesky', '', 'all', 'new', $i, 40, $cur)['cursor']; foreach (array_slice($seen, $n0) as $u) $zahl[$qs($u)['q']] = ($zahl[$qs($u)['q']] ?? 0) + 1; }
t(count($zahl) === 8 && max($zahl) - min($zahl) <= 1, 'reihum: jeder Eintrag kommt gleich oft dran ' . json_encode($zahl));
$GLOBALS['__sa_transport'] = $tr; set_setting('nsfw_bsky_' . nsfw_uid(), $alt0);

unset($GLOBALS['__sa_superuser'], $GLOBALS['__nsfw_gate18']);

// ================= Einzelrecht medien.ghostsky18 (echte Sitzungen, echtes 18+-Tor, keine Haken) =================
$GLOBALS['__sa_access'] = ['bluesky' => 'alle'];
$P0 = NSFW_BSKY_PERM;
t($P0 === 'medien.ghostsky18' && isset(PERMISSIONS[$P0], PERMISSION_META[$P0], ROLE_PERM_TITLES[$P0]) && in_array($P0, ROLE_SINGLE_ONLY_PERMS, true) && in_array($P0, ROLE_GREY_PERMS, true)
    && in_array($P0, ROLE_OWNER_GRANT_PERMS, true) && !in_array($P0, UPERM_PLAIN, true) && uperm_needs_2fa($P0) && !preg_match('/GhostSky|18\+-Quelle/u', ROLE_PERM_TITLES[$P0]), 'Recht: nur einzeln, nur Besitzerin, 2FA, neutraler Titel');
t(!roles_can_grant(user_load($R), $P0) && roles_can_grant(user_load($A), $P0) && !uperm_visible(user_load($R), $P0) && uperm_visible(user_load($A), $P0), 'nur die Besitzerin sieht und vergibt es');
t(!in_array($P0, user_load($R)['permissions'], true) && !in_array($P0, user_load($Q)['permissions'], true), 'RootAdmin und Rolle mit Eintrag haben es nicht');
$msg = ''; try { uperm_grant(user_load($R), $F, $P0, null, '', $web); } catch (RoleDenied $e) { $msg = $e->getMessage(); }
t($msg !== '' && !in_array($P0, uperm_active($F), true), 'RootAdmin kann nicht freigeben');
foreach ([$F, $S] as $x) uperm_grant(user_load($A), $x, 'grauzone.gruppe', null, '', $web);   // Grauzone: für andere nur mit Grauzonen-Gruppe
uperm_grant(user_load($A), $F, $P0, null, '', $web);
uperm_grant(user_load($A), $S, $P0, null, '', $web);

$offen = function (): array {   // alle Wege zur Quelle für die angemeldete Person
    global $search, $err, $calls;
    $calls = [];
    $u = nsfw_uid();
    $w = ['on' => nsfw_social_on('bluesky'), 'provider' => nsfw_provider_on('bluesky'), 'host' => nsfw_host_allowed('cdn.bsky.app'), 'csp' => in_array('video.bsky.app', nsfw_social_media_hosts(), true),
          'ready' => nsfw_social_ready('bluesky'), 'suche' => $err(fn() => $search('#fox')) !== 'Unbekannte Bilder-Quelle.', 'speichern' => $err(fn() => nsfw_bsky_cfg_save($u, '#fox', '')) !== 'Unbekannte Aktion.',
          'abruf' => nsfw_social_call('bluesky', '/v1/bluesky/search', ['q' => 'x'], true)[0] !== 403];
    $w['netz'] = count($calls) > 0;
    return array_keys(array_filter($w));
};
$alles = ['on', 'provider', 'host', 'csp', 'ready', 'suche', 'speichern', 'abruf', 'netz'];
$replies = ['/v1/bluesky/search' => $ok([$post('1')], 'c1')];
foreach (['Gast' => 0, 'Mitglied' => $M, 'Verified 18+ ohne Recht' => $B, 'RootAdmin ohne Recht' => $R, 'Recht nur über Rolle' => $Q, 'Recht ohne Verified 18+' => $S] as $wer => $id) {
    $as($id); $o = $offen();
    t($o === [], $wer . ': nichts' . ($o ? ' – offen: ' . implode(', ', $o) : ''));
}
foreach ([$A => 'Besitzerin', $F => 'Recht + 18+-Tor'] as $id => $wer) { $as($id); $o = $offen(); t($o === $alles, $wer . ': alles offen' . ($o === $alles ? '' : ' – nur: ' . implode(', ', $o))); }
$as($A); test_2fa_off(); $_SESSION['auth']['preview'] = $role; current_user(true);
t($offen() === [], '„Ansicht als Rolle“ (auch der Besitzerin): nichts');
$as($F); $_SESSION['auth']['preview'] = $role; current_user(true);
t($offen() === [], '„Ansicht als Rolle“ mit Recht: nichts');
$as($F); test_2fa_off(); current_user(true);
t($offen() === [], 'Anmeldung ohne 2FA: nichts');

// Abrufe der Freigeschalteten: Schlüssel bleibt auf dem Server, nur die Bluesky-Pfade
$as($F); $calls = []; $r = $search('#fox');
t(count($r['posts']) === 1 && in_array('Authorization: Bearer ' . $W, $calls[0][1], true) && !str_contains(json_encode($calls), $O) && !str_contains(json_encode($r), $W), 'Freigeschaltete: Suche über den Dienst mit dem normalen Schlüssel – nie der Besitzerin-Schlüssel');
$GLOBALS['__sa_access'] = ['bluesky' => 'besitzerin']; $readyF = nsfw_social_ready('bluesky'); $as($A); $readyA = nsfw_social_ready('bluesky'); $as($F); $GLOBALS['__sa_access'] = ['bluesky' => 'alle'];
t(!$readyF && $readyA, 'Dienst-Freigabe „besitzerin“: bereit nur für die Besitzerin');
$calls = [];
t(nsfw_social_call('bluesky', '/v1/pixiv/search', [], true)[0] === 403 && !$calls, 'über diese Quelle kein anderer Anbieter-Pfad');
t(!nsfw_social_on('pixiv') && !nsfw_provider_on('pixiv') && !nsfw_host_allowed('i.pximg.net') && $err(fn() => nsfw_search('pixiv', 'fox', 'all', 'new', 1, 40, '')) === 'Unbekannte Bilder-Quelle.'
    && !nsfw_social_owner(), 'andere Besitzerin-Quelle (Pixiv) bleibt zu');
t($err(fn() => nsfw_post_from_input(json_encode($r['posts'][0]))) === 'Ungültiger Beitrag.' && !ma_allowed(current_user()), 'Freigeschaltete: kein Favorit, kein Speichern');
require_once $root . '/inc/modules/medien_webhook.php';
t(!mwh_may(current_user()) && !isset(MWH_SOURCES['bluesky']), 'das Recht öffnet keine Webhooks');
$v = nsfw_bsky_view($F); $ui = nsfw_bsky_ui($F);
t($v['owner'] === false && !str_contains(json_encode([$v, $ui]), 'ghostnode') && !isset($ui['hint']), 'Freigeschaltete: keine Server-Hinweise, kein „nur du“');
$h = nsfw_start_render(['bluesky' => ['name' => 'GhostSky 18+', 'hint' => 'h'] + $ui], ['owner' => false, 'favs' => [], 'saved' => []]);
t(str_contains($h, 'freigeschaltet · US') && !str_contains($h, 'nur du'), 'Start: Abzeichen für Freigeschaltete');

// Getrennte Listen und Sperrwörter, keine Vermischung
$as($A); nsfw_bsky_cfg_save($A, '#wolf', 'dachs');
$as($F); nsfw_bsky_cfg_save($F, '#otter', 'biber');
t(nsfw_bsky_cfg($A) === ['tags' => ['wolf'], 'accounts' => [], 'block' => ['dachs']] && nsfw_bsky_cfg($F) === ['tags' => ['otter'], 'accounts' => [], 'block' => ['biber']], 'jede Person hat ihre eigene Liste');
$replies = ['/v1/bluesky/search' => $ok([$post('bi', ['description' => 'ein biber']), $post('da', ['description' => 'ein dachs'])])];
$calls = []; $rf = $search(''); $qf = $qs($calls[0][0])['q'];
$as($A); $calls = []; $ra = $search(''); $qa = $qs($calls[0][0])['q'];
t($qf === '#otter' && $qa === '#wolf' && array_column($rf['posts'], 'id') === [$did . '/da'] && array_column($ra['posts'], 'id') === [$did . '/bi'], 'gleiche Antwort, je Person eigene Sperrwörter und eigene Suche');
$as($F); nsfw_bsky_cfg_save($F, '#otter', 'biber');
$z = $db->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
t($z && !preg_match('/bluesky|ghostsky|nspf/i', implode(' ', array_map('strval', $z))), 'Protokoll: neutrale Zeile ohne Konto und Quelle');

// Minderjährigenschutz auch hier, auch wenn jemand „Filter aus“ setzen könnte
$GLOBALS['__nsfw_owner_free'] = true;
$replies = ['/v1/bluesky/search' => $ok([$post('m', ['description' => 'so ein loli']), $post('gut')])];
t(array_column($search('fuchs')['posts'], 'id') === [$did . '/gut'] && $err(fn() => $search('loli')) === 'Diese Suche ist gesperrt.', 'Freigeschaltete: Minderjährigen-Filter immer aktiv');
$GLOBALS['__nsfw_owner_free'] = false;

// Tor und Recht mitten in der Nutzung
$replies = ['/v1/bluesky/search' => $ok([$post('1')], 'c1')];
$weg = function (string $wer, callable $zu, callable $auf) use (&$replies, &$calls, $search, $err, $offen, $alles, $as, $F) {
    $as($F); $r = $search('#fox'); $zu(); $calls = [];
    $p2 = $err(fn() => $search('#fox', 'all', 2, $r['cursor'])); $o = $offen();
    t($p2 === 'Unbekannte Bilder-Quelle.' && $o === [], $wer . ': sofort nichts, auch beim Weiterblättern' . ($o ? ' – offen: ' . implode(', ', $o) : ''));
    $auf(); $as($F); t($offen() === $alles, $wer . ' aufgehoben: wieder offen');
};
$weg('Not-Aus', fn() => set_setting('discord_nsfw_off', '1'), fn() => set_setting('discord_nsfw_off', ''));
$weg('Ein-Klick-Privat', fn() => set_setting('nx_priv_' . $vids[$F], '{"on":true}'), fn() => set_setting('nx_priv_' . $vids[$F], ''));
$weg('NSFW-Schalter aus', fn() => nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vids[$F]]), fn() => nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vids[$F]]));
$weg('Altersbestätigung fehlt', fn() => set_setting('nsfw_age_' . $F, ''), fn() => set_setting('nsfw_age_' . $F, date('c')));
$weg('befristet abgelaufen', fn() => $db->prepare('UPDATE user_permissions SET expires = ? WHERE user_id = ? AND permission = ?')->execute([time() - 1, $F, $P0]),
    fn() => $db->prepare('UPDATE user_permissions SET expires = ? WHERE user_id = ? AND permission = ?')->execute([time() + 3600, $F, $P0]));
$weg('entzogen', fn() => $db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?')->execute([$F, $P0]), fn() => uperm_grant(user_load($A), $F, $P0, null, '', $web));
// Entzug WÄHREND der Abrufe: nichts mehr ausliefern, keine weiteren Abrufe
$as($F); $tr = $GLOBALS['__sa_transport']; $nr = 0;
nsfw_bsky_cfg_save($F, '#fa #fb', '');
$GLOBALS['__sa_transport'] = function ($u, $h, $b) use (&$nr, $db, $F, $P0, $post) { $nr++; $db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?')->execute([$F, $P0]); return [200, json_encode(['ok' => true, 'items' => [$post('z')], 'cursor' => 'c'])]; };
$r = null; $e = $err(function () use ($search, &$r) { $r = $search(''); });
t($nr === 1 && ($r === null || $r['posts'] === []), 'entzogen während der Abrufe: nur der erste Abruf, nichts ausgeliefert');
$GLOBALS['__sa_transport'] = $tr;
uperm_grant(user_load($A), $F, $P0, null, '', $web);

// Bremse: je Konto und für alle Freigeschalteten zusammen (die Besitzerin nie)
$replies = [];
$G2 = auth_create('nspg' . $tag, 'Test-Passwort-123!', $role, 'Gina'); $verify($G2); test_2fa_account($G2);
foreach (['grauzone.gruppe', $P0] as $x) uperm_grant(user_load($A), $G2, $x, null, '', $web);
$code = function (int $n) { $c = []; for ($i = 0; $i < $n; $i++) $c[] = nsfw_social_call('bluesky', '/v1/bluesky/search', ['q' => 'x'], true); return $c; };
$frisch = function () { if ((int)date('s') > 45) sleep(61 - (int)date('s')); foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $x) @unlink($x); };   // nicht über die Minutengrenze zählen
$GLOBALS['__bremse_zaehlt'] = true; $frisch();
$as($F); $calls = []; $cf = $code(NSFW_BSKY_RATE + 3); $codes = array_column($cf, 0);
t(NSFW_BSKY_RATE === 10 && count($calls) === NSFW_BSKY_RATE && array_slice($codes, NSFW_BSKY_RATE) === [429, 429, 429] && !in_array(429, array_slice($codes, 0, NSFW_BSKY_RATE), true), 'je Konto 10 je Minute; Gebremstes geht nicht hinaus');
t(nsfw_bsky_err($cf[NSFW_BSKY_RATE][0], $cf[NSFW_BSKY_RATE][1]) === 'Gerade sehr viele Abrufe – bitte in einer Minute noch einmal.', 'freundliche, neutrale Meldung');
$as($G2); $calls = []; $codes = array_column($code(5), 0);
t(NSFW_BSKY_RATE_ALLE === 12 && count($calls) === NSFW_BSKY_RATE_ALLE - NSFW_BSKY_RATE && $codes === [$codes[0], $codes[0], 429, 429, 429] && $codes[0] !== 429, 'alle Freigeschalteten zusammen 12 je Minute');
$as($A); $calls = []; $ca = array_column($code(30), 0);
t(!in_array(429, $ca, true) && count($calls) === 30, 'Besitzerin: nicht mitgebremst');
$frisch();
$as($A); $code(20); $as($F); $calls = []; $code(1);
t(count($calls) === 1, 'Abrufe der Besitzerin zählen nicht gegen die gemeinsame Grenze');
$GLOBALS['__bremse_zaehlt'] = false; $frisch();

// Konto-Löschung nimmt Liste und Recht mit
t(str_contains((string)file_get_contents($root . '/inc/modules/konto_loeschen.php'), "'nsfw_bsky_'"), 'Konto-Löschung entfernt die Liste');
$as(0); unset($GLOBALS['__sa_access'], $GLOBALS['__sa_transport']);
set_setting('nsfw_bsky_' . $A, '{}'); set_setting('nsfw_bsky_' . $F, '{}');
foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $x) @unlink($x);

$sock = stream_socket_server('tcp://127.0.0.1:0'); $saPort = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$items = [$post('w1')];
file_put_contents($tmp . '/sa.php', '<?php $d = ' . var_export($tmp, true) . '; file_put_contents($d . "/sa.log", $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND); header("Content-Type: application/json");'
    . ' $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if ($p === "/v1/providers") { echo json_encode(["ok" => true, "providers" => [["id" => "bluesky", "enabled" => true, "grey" => false]]]); exit; }'
    . ' if ($p === "/v1/bluesky/search") { echo ' . var_export(json_encode(['ok' => true, 'items' => $items, 'cursor' => '']), true) . '; exit; }'
    . ' http_response_code(404); echo json_encode(["ok" => false]);');
file_put_contents($tmp . '/socialapi-web.env', "GN_SOCIALAPI_URL='http://127.0.0.1:$saPort'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\n");

// ---- Webseite
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export($tmp . '/superusers', true) . '); putenv("GN_SOCIALAPI_ENV=" . ' . var_export($tmp . '/socialapi-web.env', true) . ');'
    . ' putenv("GN_SOCIALAPI_URL"); putenv("GN_SOCIALAPI_KEY"); putenv("GN_SOCIALAPI_OWNER_KEY");'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (strpos($u, "/__preview/") === 0) { require "inc/core/pages.php"; current_user(); $_SESSION["auth"]["preview"] = (int)substr($u, 11); echo "ok"; exit; }'
    . ' if (!in_array($u, ["/medien.php", "/nsfw.php", "/datenschutz.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$pa = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $saPort, $tmp . '/sa.php'], [1 => ['file', $tmp . '/sa-srv.log', 'a'], 2 => ['file', $tmp . '/sa-srv.log', 'a']], $pp);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3']);
for ($i = 0; $i < 50 && (!@fsockopen('127.0.0.1', $port) || !@fsockopen('127.0.0.1', $saPort)); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null): array {
    global $port;
    $hdr = ['Origin: http://127.0.0.1:' . $port];
    if ($post !== null) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '']);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (int $u) use ($tmp) { $jar = $tmp . '/jar_' . $u; req('/__testlogin/' . $u, $jar); return $jar; };
$ns = function (string $body): array { return preg_match('#<script type="application/json" id="nsData">(.*?)</script>#s', $body, $m) ? (array)json_decode($m[1], true) : []; };
$log = fn() => is_file($tmp . '/sa.log') ? (string)file_get_contents($tmp . '/sa.log') : '';
$trace = '/bluesky|bsky|ghostsky|q-drachen/i';
$act = fn(string $jar, array $p) => req('/medien.php', $jar, $p);
try {
    $ja = $login($A); $jb = $login($B); $jf = $login($F); $jr = $login($R);
    $r = req('/medien.php', $ja); $N = $ns($r['body']);
    t($r['code'] === 200 && isset($N['providers']['bluesky']) && str_contains($r['body'], 'id="bskyCard"') && str_contains($r['body'], 'data-open="bluesky"') && str_contains($r['body'], 'q-drachen.svg'), 'Seite Besitzerin: Quelle, Kachel, Karte, eigenes Bild (' . $engine . ')');
    t(($N['providers']['bluesky']['nofav'] ?? false) === true && $N['providers']['bluesky']['sfw'] === false && in_array('bluesky', (array)$N['social'], true) && preg_match('/^Content-Security-Policy:.*https:\/\/video\.bsky\.app/mi', $r['head']) === 1, 'Seite Besitzerin: Bedien-Angaben und CSP');
    $x = $act($ja, ['act' => 'bsky_save', 'list' => "#furryart", 'block' => '']); $j = json_decode($x['body'], true);
    t($x['code'] === 200 && ($j['chips'] ?? []) === ['#furryart'], 'Seite Besitzerin: Liste speichern');
    $x = $act($ja, ['act' => 'search', 'provider' => 'bluesky', 'q' => '', 'rating' => 'nsfw', 'page' => 1]); $j = json_decode($x['body'], true);
    t($x['code'] === 200 && ($j['posts'][0]['acct'] ?? '') === 'anna.bsky.social', 'Seite Besitzerin: gemischte Suche');
    $x = $act($ja, ['act' => 'saved_add', 'provider' => 'bluesky', 'q' => 'fox', 'name' => 'x']);
    t($x['code'] === 400, 'keine gespeicherte Suche');
    $x = $act($ja, ['act' => 'fav_toggle', 'post' => json_encode($j['posts'][0])]);
    t($x['code'] === 400, 'kein Favorit');
    // SFW-Modus der Besitzerin
    $r = req('/medien.php?modus=sfw', $ja);
    t($r['code'] === 200 && !preg_match($trace, $r['body']), 'SFW-Modus: keine Spur');
    req('/medien.php?modus=nsfw', $ja);
    // Mitglied mit Verified 18+
    $r = req('/medien.php', $jb);
    t($r['code'] === 200 && str_contains($r['body'], 'nsData') && !preg_match($trace, $r['body'] . $r['head']), 'Mitglied (Verified 18+): keine Spur in HTML, Daten und Kopfzeilen');
    $x = $act($jb, ['act' => 'search', 'provider' => 'bluesky', 'q' => 'fox', 'rating' => 'nsfw', 'page' => 1]);
    t($x['code'] === 400 && str_contains($x['body'], 'Unbekannte Bilder-Quelle') && !preg_match($trace, $x['body']), 'Mitglied: Suche wie unbekannte Quelle');
    $x = $act($jb, ['act' => 'bsky_save', 'list' => '#x', 'block' => '']);
    t($x['code'] === 400 && str_contains($x['body'], 'Unbekannte Aktion') && setting('nsfw_bsky_' . $B, '') === '', 'Mitglied: Speichern wie unbekannte Aktion');
    // RootAdmin ohne Recht
    $r = req('/medien.php', $jr); $x = $act($jr, ['act' => 'search', 'provider' => 'bluesky', 'q' => 'fox', 'rating' => 'nsfw', 'page' => 1]);
    t($r['code'] === 200 && str_contains($r['body'], 'nsData') && !preg_match($trace, $r['body'] . $r['head']) && $x['code'] === 400 && str_contains($x['body'], 'Unbekannte Bilder-Quelle') && !preg_match($trace, $x['body']), 'RootAdmin ohne Recht: keine Spur, keine Suche');
    // Freigeschaltete Person
    $bremse0();
    $r = req('/medien.php', $jf); $N = $ns($r['body']);
    t($r['code'] === 200 && ($N['providers']['bluesky']['name'] ?? '') === 'GhostSky 18+' && str_contains($r['body'], 'id="bskyCard"') && !str_contains($r['body'], 'nur du und Freigeschaltete') && !isset($N['providers']['pixiv']) && !str_contains($r['body'], $O), 'Freigeschaltete: GhostSky 18+ sichtbar, Pixiv nicht, kein Schlüssel');
    $x = $act($jf, ['act' => 'bsky_save', 'list' => '#furryart', 'block' => '']); $x2 = $act($jf, ['act' => 'search', 'provider' => 'bluesky', 'q' => '', 'rating' => 'nsfw', 'page' => 1]); $j = json_decode($x2['body'], true);
    t($x['code'] === 200 && $x2['code'] === 200 && ($j['posts'][0]['acct'] ?? '') === 'anna.bsky.social' && !isset($j['posts'][0]['dl']) && !isset($j['posts'][0]['wh']), 'Freigeschaltete: Liste und Suche, keine Belege zum Speichern/Senden');
    $x = $act($jf, ['act' => 'saved_add', 'provider' => 'bluesky', 'q' => 'fox', 'name' => 'x']); $y = $act($jf, ['act' => 'fav_toggle', 'post' => json_encode($j['posts'][0])]);
    t($x['code'] === 400 && !str_contains($x['body'], 'Pixiv') && $y['code'] === 400, 'Freigeschaltete: keine gespeicherte Suche, kein Favorit');
    $x = $act($jf, ['act' => 'diag', 'provider' => 'pixiv']);
    t(!str_contains($x['body'], '"count":1') && str_contains($x['body'], 'Unbekannte Bilder-Quelle'), 'Freigeschaltete: Fehlersuche öffnet Pixiv nicht');
    $d = req('/datenschutz.php', $jf);
    t($d['code'] === 200 && str_contains($d['body'], 'GhostSky 18+') && str_contains($d['body'], 'viewing Bluesky'), 'Datenschutz mit Recht: Abschnitt (deutsch und englisch)');
    $db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?')->execute([$F, NSFW_BSKY_PERM]);
    $r = req('/medien.php', $jf); $x = $act($jf, ['act' => 'search', 'provider' => 'bluesky', 'q' => 'fox', 'rating' => 'nsfw', 'page' => 2]); $y = $act($jf, ['act' => 'bsky_save', 'list' => '#x', 'block' => '']);
    $u = 'https://cdn.bsky.app/img/feed_thumbnail/plain/' . $did . '/w1@jpeg'; $z = req('/medien.php?img=' . rawurlencode($u) . '&s=' . rawurlencode(nsfw_proxy_sig($u)), $jf);
    t(!preg_match($trace, $r['body'] . $r['head']) && $x['code'] === 400 && !str_contains($x['body'], '"posts"') && $y['code'] === 400 && $z['code'] === 403, 'entzogen: Seite ohne Spur, Weiterblättern, Speichern und Bild-Proxy zu');
    // Datenschutzseite: die Zeile nur für Berechtigte
    t(str_contains(req('/datenschutz.php', $ja)['body'], 'GhostSky 18+'), 'Datenschutz Besitzerin: Abschnitt');
    foreach (['Gast' => '', 'ohne Recht' => $jb, 'RootAdmin' => $jr, 'Recht entzogen' => $jf] as $wer => $jar) { $d = req('/datenschutz.php', $jar); t($d['code'] === 200 && !str_contains($d['body'], 'GhostSky 18+') && !str_contains($d['body'], 'viewing Bluesky'), 'Datenschutz (' . $wer . '): nichts'); }
    // Gast
    $r = req('/medien.php?modus=nsfw', '');
    t(!preg_match($trace, $r['body'] . $r['head']), 'Gast: keine Spur');
    // Not-Aus
    set_setting('discord_nsfw_off', '1');
    $r = req('/medien.php', $ja); $x = $act($ja, ['act' => 'search', 'provider' => 'bluesky', 'q' => 'fox', 'rating' => 'nsfw', 'page' => 1]);
    t(!preg_match($trace, $r['body']) && $x['code'] === 400 && !str_contains($x['body'], '"posts"'), 'Not-Aus: Seite ohne Quelle, keine Suche');
    set_setting('discord_nsfw_off', '');
    // RootAdmin in „Ansicht als Rolle“
    req('/__preview/' . $role, $ja);
    $r = req('/medien.php', $ja); $x = $act($ja, ['act' => 'search', 'provider' => 'bluesky', 'q' => 'fox', 'rating' => 'nsfw', 'page' => 1]);
    t(!preg_match($trace, $r['body'] . $r['head']) && $x['code'] >= 300 && !str_contains($x['body'], '"posts"'), 'RootAdmin-Vorschau: keine Spur, keine Suche');
} finally {
    proc_terminate($proc); proc_close($proc); proc_terminate($pa); proc_close($pa);
    rmrf($tmp);
}
echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
ob_end_flush();
exit($fails ? 1 : 0);
