<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 18+-Galerie-Quelle „Reddit“ über die GhostSocial API (9.7) – nur Mocks ($GLOBALS['__sa_transport'],
 * $GLOBALS['__sa_superuser']), kein Netz, kein Reddit, kein Arctic Shift, keine echten Konten.
 *   php tools/tests/nsfw_reddit_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nsfw_reddit_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();   // Sitzungs-ID für den CSRF-Teil setzen können (keine „headers already sent“)
$tmp = sys_get_temp_dir() . '/gnrd-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nsfw.php';
require __DIR__ . '/../../inc/modules/nsfwreddit.php';
require __DIR__ . '/../../inc/modules/nexusacct.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();
$uid = 0;   // ohne Sitzung: nsfw_uid() = 0
set_setting('discord_nsfw_off', '');
set_setting('nsfw_reddit_0', '{}');
set_setting('nsfw_cfg', '{}');
$err = function (callable $f) { try { $f(); } catch (NsfwError $e) { return $e->getMessage(); } return ''; };
$cacheFiles = fn() => array_map('basename', glob(DATA_DIR . '/cache/*') ?: []);

putenv('GN_SOCIALAPI_URL'); putenv('GN_SOCIALAPI_KEY'); putenv('GN_SOCIALAPI_OWNER_KEY');
$calls = [];
$replies = [];   // Weg (ohne Abfrage) => [Code, Antwort]; sonst $reply
$reply = [200, ['ok' => true, 'items' => []]];
$GLOBALS['__sa_transport'] = function (string $url, array $headers, ?string $body) use (&$calls, &$reply, &$replies) {
    $calls[] = [$url, $headers];
    $path = (string)parse_url($url, PHP_URL_PATH);
    $r = $replies[$path] ?? $reply;
    return [$r[0], json_encode($r[1])];
};
$W = str_repeat('w', 64); $O = str_repeat('o', 64);

// ---- Zugang: nur die Besitzerin (RootAdmin-Sitzung), sonst unsichtbar – ohne Anfrage
putenv('GN_SOCIALAPI_ENV=' . $tmp . '/gibtsnicht.env'); sa_cfg(true);
$GLOBALS['__sa_superuser'] = false;
t(isset(NSFW_PROVIDERS['reddit']) && NSFW_PROVIDERS['reddit'][3] === 'reddit', 'Quelle „Reddit“ vorhanden');
t(!nsfw_provider_on('reddit') && nsfw_provider_on('e621'), 'andere Konten: Reddit aus, andere Quellen unberührt');
t($err(fn() => nsfw_search('reddit', '', 'nsfw')) === 'Unbekannte Bilder-Quelle.' && $calls === [], 'andere Konten: Suche abgelehnt, keine Anfrage an den Dienst');
t(!nsfw_host_allowed('i.redd.it') && !nsfw_host_allowed('preview.redd.it'), 'Bild-Proxy: Reddit-Bildserver für andere gesperrt');
t($err(fn() => nsfw_reddit_cfg_save($uid, '[{"name":"VRChat","sort":"new"}]', '')) === 'Unbekannte Bilder-Quelle.' && setting('nsfw_reddit_0', '') === '{}', 'andere Konten: Einstellungen speichern abgelehnt');
$fav = json_encode(['provider' => 'reddit', 'id' => 'abc123', 'url' => 'https://i.redd.it/abc123.jpg', 'sample' => 'https://i.redd.it/abc123.jpg', 'preview' => 'https://preview.redd.it/abc123.jpg?width=320&s=x',
    'page' => 'https://www.reddit.com/r/NsfwArt/comments/abc123/titel/', 'rating' => 'e', 'tags' => ['nsfwart']]);
t($err(fn() => nsfw_post_from_input($fav)) === 'Ungültiger Beitrag.', 'andere Konten: Reddit-Favorit abgelehnt');
unset($GLOBALS['__sa_superuser']);
t(!nsfw_provider_on('reddit') && !nsfw_reddit_owner(), 'ohne Sitzung (CLI/Bot): aus');
$GLOBALS['__nsfw_superuser'] = true;   // Iwara-Haken schaltet Reddit NICHT frei
t(!nsfw_provider_on('reddit'), 'Iwara-Freigabe gilt nicht für Reddit');
unset($GLOBALS['__nsfw_superuser']);

// ---- Besitzerin, GhostSocial API nicht eingerichtet: ruhiger Hinweis mit dem Root-Befehl
$GLOBALS['__sa_superuser'] = true;
t(nsfw_provider_on('reddit') && nsfw_host_allowed('i.redd.it') && !nsfw_host_allowed('i.redd.it.evil.example') && !nsfw_host_allowed('v.redd.it'), 'Besitzerin: an; Proxy nur für die Reddit-Bildserver');
t(!nsfw_reddit_ready() && nsfw_reddit_view($uid)['ready'] === false, 'nicht eingerichtet: Status „nicht bereit“');
$cfg = nsfw_reddit_cfg_save($uid, json_encode([['name' => 'NsfwArt', 'sort' => 'new', 'nsfw_only' => false]]), '');
$m = $err(fn() => nsfw_search('reddit', '', 'nsfw'));
t(strpos($m, 'ghostnode socialapi install') !== false && strpos($m, 'ghostnode socialapi arcticshift an') !== false && $calls === [], 'nicht eingerichtet: Hinweis „ghostnode socialapi install / arcticshift an“, keine Anfrage');

// ---- eingerichtet
$env = $tmp . '/socialapi-web.env';
file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\n");
putenv('GN_SOCIALAPI_ENV=' . $env); sa_cfg(true);
t(nsfw_reddit_ready(), 'eingerichtet: bereit');

// ---- Einstellungen: Prüfung der Namen, Sortierung, Sperrwörter
foreach (['../etc', 'a', str_repeat('x', 22), 'zwei worte', 'böse', '<x>', ''] as $bad) {
    $before = setting('nsfw_reddit_0', '');
    $m = $err(fn() => nsfw_reddit_cfg_save($uid, json_encode([['name' => 'VRChat'], ['name' => $bad]]), ''));
    t(strpos($m, 'Ungültiger Subreddit-Name') === 0 && setting('nsfw_reddit_0', '') === $before, 'ungültiger Name „' . $bad . '“ abgelehnt, nichts gespeichert');
}
t(strpos($err(fn() => nsfw_reddit_cfg_save($uid, '[{"name":"VRChat","sort":"rising"}]', '')), 'Ungültige Sortierung') === 0, 'unbekannte Sortierung abgelehnt');
t($err(fn() => nsfw_reddit_cfg_save($uid, 'kein json', '')) === 'Ungültige Subreddit-Liste.', 'kaputtes JSON abgelehnt');
t(strpos($err(fn() => nsfw_reddit_cfg_save($uid, json_encode(array_fill(0, 26, ['name' => 'abc'])), '')), 'Höchstens 25') === 0, 'höchstens 25 Subreddits');
$cfg = nsfw_reddit_cfg_save($uid, json_encode([['name' => 'r/NsfwArt', 'sort' => 'new'], ['name' => 'nsfwart', 'sort' => 'top'], ['name' => 'Second_Sub', 'sort' => 'hot', 'nsfw_only' => true]]), "Spoiler\nbad word, Meta");
t($cfg['subs'] === [['name' => 'NsfwArt', 'sort' => 'new', 'nsfw_only' => false], ['name' => 'Second_Sub', 'sort' => 'hot', 'nsfw_only' => true]], '„r/“ entfernt, doppelte (Groß/klein) einmal, Sortierung + „nur NSFW“ gespeichert');
t($cfg['block'] === ['spoiler', 'bad_word', 'meta'], 'Sperrwörter normalisiert (klein, Leerzeichen → _)');
$al = site_db()->query("SELECT action FROM audit_log WHERE action LIKE 'NSFW-Galerie: Reddit%'")->fetchAll(PDO::FETCH_COLUMN);
t(count($al) >= 1, 'Speichern landet im Audit-Log');
t(nsfw_reddit_cfg($uid) === $cfg && nsfw_reddit_view($uid)['subs'] === $cfg['subs'], 'gespeicherte Einstellungen werden wieder gelesen');

// ---- Abruf (Besitzerin): Besitzerin-Schlüssel, Webcache-Weg bulk, 18+ nur mit nsfw=1
$item = fn(string $id, array $x = []) => $x + ['provider' => 'reddit', 'id' => $id, 'url' => 'https://www.reddit.com/r/NsfwArt/comments/' . $id . '/titel/', 'author' => ['handle' => 'kuenstler_1'],
    'title' => 'Bild ' . $id, 'description' => '', 'media' => [['type' => 'image', 'url' => 'https://i.redd.it/' . $id . '.jpg', 'preview' => 'https://preview.redd.it/' . $id . '.jpg?width=320&amp;s=abc', 'width' => 800, 'height' => 600]],
    'statistics' => ['likes' => 42, 'comments' => 3], 'nsfw' => true, 'created_at' => '2026-12-01T10:00:00.000Z', 'source' => 'NsfwArt', 'platform' => ['flair' => 'OC']];
$reply = [200, ['ok' => true, 'items' => [
    $item('aaa001'),
    $item('vid001', ['media' => [['type' => 'video', 'url' => 'https://v.redd.it/x/DASH_720.mp4', 'preview' => 'https://preview.redd.it/vid001.jpg?s=1']]]),
    $item('vonly1', ['media' => [['type' => 'video', 'url' => 'https://v.redd.it/x/DASH_720.mp4', 'preview' => '']]]),
    $item('evil01', ['media' => [['type' => 'image', 'url' => 'https://evil.example/x.jpg', 'preview' => 'https://evil.example/p.jpg']]]),
    $item('http01', ['media' => [['type' => 'image', 'url' => 'http://i.redd.it/x.jpg', 'preview' => '']]]),
    $item('quot01', ['media' => [['type' => 'image', 'url' => 'https://i.redd.it/a"onerror=1.jpg', 'preview' => '']]]),
    $item('lnk001', ['url' => 'https://evil.example/r/NsfwArt/comments/lnk001/x/']),
    $item('BAD!!'),
    $item('loli01', ['title' => 'Loli Bild']),
    $item('blk001', ['title' => 'Ein Spoiler zum Film']),
    $item('blk002', ['platform' => ['flair' => 'Meta']]),
    $item('blk003', ['title' => 'a bad word here']),
    $item('txt001', ['media' => []]),
    $item('sfw001', ['nsfw' => false]),
    'kaputt',
]]];
$calls = [];
$r = nsfw_search('reddit', 'nsfwart', 'nsfw', 'new', 1, 40);
$ids = array_column($r['posts'], 'id');
t(count($calls) === 1 && $calls[0][0] === 'http://127.0.0.1:18094/v1/reddit/bulk/NsfwArt/new?limit=100&nsfw=1', 'Abruf: /v1/reddit/bulk/<Subreddit>/<Sortierung aus den Einstellungen>?nsfw=1');
t(in_array('Authorization: Bearer ' . $O, $calls[0][1], true) && !in_array('Authorization: Bearer ' . $W, $calls[0][1], true), 'mit dem Besitzerin-Schlüssel (nie dem der Webseite)');
t($ids === ['aaa001', 'vid001'], 'nur gültige Beiträge mit erlaubtem Bild (fremde/unsichere Hosts, nur Video, fremder Link, kaputte ID, ohne Bild, SFW bei „nur NSFW“ weg) – ' . implode(',', $ids));
t($r['hidden'] === 5, 'Sperrliste: fest (Titel „Loli“), Sperrwort im Titel, Flair, mehrteiliges Sperrwort, SFW-Bewertung → ausgeblendet (' . $r['hidden'] . ')');
$p = $r['posts'][0];
t($p['provider'] === 'reddit' && $p['url'] === 'https://i.redd.it/aaa001.jpg' && $p['preview'] === 'https://preview.redd.it/aaa001.jpg?width=320&s=abc', 'Bild + Vorschaubild (&amp; entschlüsselt)');
t($p['page'] === 'https://www.reddit.com/r/NsfwArt/comments/aaa001/titel/' && $p['video'] === false && $p['rating'] === 'e', 'Link zu reddit.com, kein Video, 18+-Bewertung');
t($p['title'] === 'Bild aaa001' && $p['artists'] === ['kuenstler_1'] && $p['tags'] === ['nsfwart', 'oc'] && $p['score'] === 42, 'Titel, Autor, Subreddit + Flair als Tags, Punkte');
t($r['posts'][1]['url'] === 'https://preview.redd.it/vid001.jpg?s=1' && $r['posts'][1]['video'] === false, 'Video → nur das Standbild (kein v.redd.it)');
$v = nsfw_view($p);
t(strpos($v['x_preview'], 'medien.php?img=') === 0, 'Bild-Proxy-Adresse wie bei den anderen Quellen');
foreach (['https://i.redd.it/a.jpg' => true, 'https://preview.redd.it/a.jpg?x=1&s=2' => true, 'https://external-preview.redd.it/a.png' => true, 'https://i.imgur.com/a.gif' => true,
          'https://v.redd.it/a.mp4' => false, 'http://i.redd.it/a.jpg' => false, 'https://i.redd.it.evil.example/a.jpg' => false, 'https://evil.example/i.redd.it/a.jpg' => false,
          'https://user@i.redd.it/a.jpg' => false, 'https://i.redd.it:8443/a.jpg' => false, 'https://i.redd.it/a b.jpg' => false, "https://i.redd.it/a'.jpg" => false, 'javascript:alert(1)' => false] as $u => $ok)
    t(nsfw_reddit_url_ok($u) === $ok, 'Bild-Allowlist: ' . $u . ' → ' . ($ok ? 'ja' : 'nein'));
t(nsfw_reddit_page_ok('https://www.reddit.com/r/NsfwArt/comments/abc123/titel/') && !nsfw_reddit_page_ok('https://www.reddit.com.evil.example/r/a/comments/abc/x/') && !nsfw_reddit_page_ok('https://www.reddit.com/r/a"b/comments/abc/x/'), 'Link-Prüfung reddit.com');

// ---- nur aus der eigenen Liste; ungültige Namen
$calls = [];
t($err(fn() => nsfw_search('reddit', '../etc', 'nsfw')) === 'Ungültiger Subreddit-Name.' && $calls === [], 'Suche: ungültiger Name abgelehnt, keine Anfrage');
t(strpos($err(fn() => nsfw_search('reddit', 'Fremdes', 'nsfw')), 'steht nicht in deiner Liste') !== false && $calls === [], 'Suche: Subreddit außerhalb der eigenen Liste abgelehnt');

// ---- „nur NSFW“ je Subreddit; hot/top → ohne offizielle API Rückfall auf „neu“ mit Hinweis
$replies = ['/v1/reddit/bulk/Second_Sub/hot' => [400, ['ok' => false, 'error' => ['code' => 'bad_request', 'message' => 'Sortierung nicht möglich']]]];
$reply = [200, ['ok' => true, 'items' => [$item('nn0001', ['nsfw' => false, 'source' => 'Second_Sub', 'url' => 'https://www.reddit.com/r/Second_Sub/comments/nn0001/x/']),
    $item('yy0001', ['source' => 'Second_Sub', 'url' => 'https://www.reddit.com/r/Second_Sub/comments/yy0001/x/'])]]];
$calls = [];
$r = nsfw_search('reddit', 'second_sub', 'all', 'new', 1, 40);
t(array_column($r['posts'], 'id') === ['yy0001'], '„nur NSFW-Posts“: jugendfreier Beitrag ausgeblendet (auch bei „alles“)');
t(count($calls) === 2 && strpos($calls[0][0], '/bulk/Second_Sub/hot?') !== false && strpos($calls[1][0], '/bulk/Second_Sub/new?') !== false && strpos($r['notes'][0] ?? '', '„hot“ gibt es ohne offizielle Reddit-API nicht') !== false, 'hot nicht möglich → „neu“ mit Hinweis');
$replies = [];

// ---- jugendfrei: kein nsfw=1, 18+ nie (auch wenn der Dienst es liefern würde)
$reply = [200, ['ok' => true, 'items' => [$item('s00001', ['nsfw' => false]), $item('e00001')]]];
$calls = [];
$r = nsfw_search('reddit', 'NsfwArt', 'safe', 'new', 1, 40);
t($calls[0][0] === 'http://127.0.0.1:18094/v1/reddit/bulk/NsfwArt/new?limit=100' && array_column($r['posts'], 'id') === ['s00001'], 'nur sicher (SFW): ohne nsfw=1, 18+-Beiträge verworfen');

// ---- alle gemischt + Seiten („mehr laden“)
$mk = function (string $sub, int $n, int $base) use ($item) { $o = []; for ($i = 0; $i < $n; $i++) $o[] = $item(sprintf('%s%04d', $sub === 'NsfwArt' ? 'a' : 'b', $i), ['source' => $sub, 'url' => 'https://www.reddit.com/r/' . $sub . '/comments/' . sprintf('%s%04d', $sub === 'NsfwArt' ? 'a' : 'b', $i) . '/x/', 'created_at' => gmdate('c', $base - $i * 120)]); return $o; };
$replies = ['/v1/reddit/bulk/NsfwArt/new' => [200, ['ok' => true, 'items' => $mk('NsfwArt', 60, 1764583200)]],
            '/v1/reddit/bulk/Second_Sub/hot' => [200, ['ok' => true, 'items' => $mk('Second_Sub', 40, 1764583200 - 60)]]];
$calls = [];
$r1 = nsfw_search('reddit', '', 'nsfw', 'new', 1, 40);
t(count($calls) === 2 && count($r1['posts']) === 40 && $r1['more'] === true, 'alle gemischt: beide Subreddits abgerufen, 40 je Seite, „mehr laden“');
t(array_column($r1['posts'], 'id')[0] === 'a0000' && array_column($r1['posts'], 'id')[1] === 'b0000' && array_column($r1['posts'], 'id')[2] === 'a0001', 'alle gemischt: nach Zeit gemischt (neueste zuerst)');
$r3 = nsfw_search('reddit', '', 'nsfw', 'new', 3, 40);
t(count($r3['posts']) === 20 && $r3['more'] === false && !array_intersect(array_column($r1['posts'], 'key'), array_column($r3['posts'], 'key')), 'Seite 3: Rest, keine Wiederholung, Ende');
$replies['/v1/reddit/bulk/Second_Sub/hot'] = [503, ['ok' => false, 'error' => ['code' => 'provider_paused']]];
$r = nsfw_search('reddit', '', 'nsfw', 'new', 1, 40);
t(count($r['posts']) === 40 && strpos(implode(' ', $r['notes']), 'r/Second_Sub: Die Reddit-Quelle bremst gerade') !== false, 'alle gemischt: ein Subreddit gestört → die anderen trotzdem, Hinweis');
$replies = [];

// ---- Fehler des Dienstes: ruhige Meldungen
foreach ([[403, 'grauzone_only', 'darf die Grauzone nicht nutzen'], [403, 'adult_paused', '18+ ist in der GhostSocial API gerade abgeschaltet'], [403, 'adult_scope', 'keine 18+-Inhalte'],
          [503, 'provider_not_configured', 'ghostnode socialapi arcticshift an'], [429, 'rate_limited', 'bremst gerade'], [0, '', 'antwortet gerade nicht'], [200, '', 'Fehler 200']] as [$c, $code, $want]) {
    $reply = $c === 0 ? [0, []] : [$c, $c === 200 ? ['ok' => true] : ['ok' => false, 'error' => ['code' => $code]]];
    $m = $err(fn() => nsfw_search('reddit', 'NsfwArt', 'nsfw', 'new', 1, 40));
    t(strpos($m, $want) !== false, 'Dienst ' . $c . '/' . ($code ?: '-') . ' → „' . $m . '“');
}

// ---- Not-Aus: nichts, keine Anfrage
$reply = [200, ['ok' => true, 'items' => [$item('aaa001')]]];
set_setting('discord_nsfw_off', '1');
$calls = [];
t($err(fn() => nsfw_search('reddit', 'NsfwArt', 'nsfw', 'new', 1, 40)) === 'Unbekannte Bilder-Quelle.' && $calls === [] && !nsfw_provider_on('reddit'), 'Not-Aus: Quelle aus (auch für die Besitzerin), keine Anfrage');
t($err(fn() => nsfw_search('reddit', '', 'safe', 'new', 1, 40)) === 'Unbekannte Bilder-Quelle.' && $calls === [], 'Not-Aus: auch jugendfrei nichts');
t(!nsfw_host_allowed('i.redd.it'), 'Not-Aus: Bild-Proxy für Reddit gesperrt');
set_setting('discord_nsfw_off', '');

// ---- kein gemeinsamer Zwischenspeicher auf der Webseite; andere bekommen danach nichts
$calls = [];
$r = nsfw_search('reddit', 'NsfwArt', 'nsfw', 'new', 1, 40);
t(count($r['posts']) === 1 && $cacheFiles() === [], 'nichts im Zwischenspeicher der Webseite (data/cache leer)');
$GLOBALS['__sa_superuser'] = false; $calls = [];
t($err(fn() => nsfw_search('reddit', 'NsfwArt', 'nsfw')) === 'Unbekannte Bilder-Quelle.' && $calls === [], 'danach als andere Person: nichts, keine Anfrage');
t(sa_call('/v1/reddit/bulk/NsfwArt/new', [], ['owner' => true]) === [0, []] && $calls === [], 'Besitzerin-Schlüssel ohne RootAdmin-Sitzung: nie benutzt');
$GLOBALS['__sa_superuser'] = true;

// ---- Favoriten / Discord / gespeicherte Suchen
$in = nsfw_post_from_input($fav);
t($in['provider'] === 'reddit' && $in['video'] === false && $in['sources'] === [], 'Besitzerin: Reddit-Favorit angenommen');
foreach (['url' => 'https://evil.example/x.jpg', 'preview' => 'https://v.redd.it/x.mp4', 'page' => 'https://evil.example/r/a/comments/abc/x/'] as $k => $bad) {
    $f = json_decode($fav, true); $f[$k] = $bad;
    t($err(fn() => nsfw_post_from_input(json_encode($f))) === 'Ungültiger Beitrag.', 'Favorit mit fremder Adresse (' . $k . ') abgelehnt');
}
$f = json_decode($fav, true); $f['tags'] = ['loli'];
t($err(fn() => nsfw_post_from_input(json_encode($f))) === 'Dieser Beitrag ist gesperrt.', 'Favorit mit Sperr-Tag abgelehnt');
t(strpos($err(fn() => nsfw_discord_payload($in)), 'nicht nach Discord') !== false, 'nie nach Discord (auch nicht für die Besitzerin)');

// ---- Seite: alle Reddit-Aktionen hinter guard_post (CSRF + Recht) und dem 18+-Tor; Bot/Automatik nie
require_once __DIR__ . '/_medien_src.php';
$src = medien_src();
t(medien_src_gated('reddit_save'), 'reddit_save nur nach Verified-18+-Tor und guard_post (CSRF, Recht nsfw.browse – Medien im NSFW-Modus)');
t(strpos($src, "(\$in['provider'] ?? '') === 'reddit') throw new NsfwError('Reddit-Subreddits") !== false, 'gespeicherte Suche (Automatik/Bot) für Reddit abgelehnt');
t(strpos($src, "\$reddit = isset(\$providers['reddit']) ? nsfw_reddit_view(\$uid) : null;") !== false, 'Liste/Status nur in die Seite, wenn die Quelle für diese Person an ist');
// CSRF-Mechanik selbst (wie bei jedem POST über guard_post): ohne/mit falschem Token abgelehnt, mit dem Token der Sitzung angenommen
$_SERVER['REQUEST_METHOD'] = 'POST';
session_id('rdtest' . bin2hex(random_bytes(8)));
$_POST = [];
t(!csrf_valid(), 'CSRF: ohne Token abgelehnt');
$_POST['_csrf'] = 'falsch';
t(!csrf_valid(), 'CSRF: falsches Token abgelehnt');
$_POST['_csrf'] = csrf_token();
t(csrf_token() !== '' && csrf_valid(), 'CSRF: Token der Sitzung angenommen');
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
t(!same_origin_request(), 'fremde Herkunft (Origin) abgelehnt');
unset($_SERVER['HTTP_ORIGIN']); $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET';


// ---- 9.8: Medien (Video mit HLS, GIF als mp4, Galerie, RedGIFs-Link), nur erlaubte Rechner
$reply = [200, ['ok' => true, 'items' => [
    $item('vhl001', ['media' => [['type' => 'video', 'url' => 'https://v.redd.it/abc/CMAF_720.mp4?source=fallback', 'hls' => 'https://v.redd.it/abc/HLSPlaylist.m3u8?a=1&amp;b=2', 'audio' => true, 'duration' => 18, 'preview' => 'https://preview.redd.it/v.jpg?s=1']]]),
    $item('gif001', ['media' => [['type' => 'gif', 'url' => 'https://preview.redd.it/x.gif?format=mp4&s=3', 'preview' => 'https://preview.redd.it/x.gif?width=320']]]),
    $item('gal001', ['media' => [['type' => 'image', 'url' => 'https://preview.redd.it/m1.jpg?s=1', 'preview' => 'https://preview.redd.it/m1.jpg?width=320', 'alt' => 'eins'], ['type' => 'gif', 'url' => 'https://preview.redd.it/m2.gif?format=mp4', 'preview' => 'https://i.redd.it/m2.gif'], ['type' => 'image', 'url' => 'https://evil.example/m3.jpg']]]),
    $item('rgl001', ['media' => [['type' => 'link', 'url' => 'https://www.redgifs.com/watch/alphabeta', 'preview' => 'https://external-preview.redd.it/rg.jpg', 'sd' => 'https://v.redd.it/rgv/DASH_480.mp4']]]),
    $item('evh001', ['media' => [['type' => 'video', 'url' => 'https://v.redd.it/a/x.mp4', 'hls' => 'https://evil.example/x.m3u8', 'preview' => 'https://preview.redd.it/e.jpg']]]),
    $item('evv001', ['media' => [['type' => 'video', 'url' => 'https://evil.example/a.mp4', 'preview' => 'https://preview.redd.it/e.jpg']]]),
]]];
$r = nsfw_search('reddit', 'NsfwArt', 'nsfw', 'new', 1, 40);
$by = array_column($r['posts'], null, 'id');
t(array_keys($by) === ['vhl001', 'gif001', 'gal001', 'rgl001', 'evh001'], 'Medien-Beiträge angenommen, fremder Video-Rechner verworfen – ' . implode(',', array_keys($by)));
$m = $by['vhl001']['media'][0];
t($m['t'] === 'video' && $m['src'] === 'https://v.redd.it/abc/CMAF_720.mp4?source=fallback' && $m['hls'] === 'https://v.redd.it/abc/HLSPlaylist.m3u8?a=1&b=2' && $m['audio'] === true && $m['dur'] === 18 && $by['vhl001']['preview'] === 'https://preview.redd.it/v.jpg?s=1', 'Reddit-Video: mp4 + HLS mit Ton, Standbild im Raster');
t($by['gif001']['media'][0]['t'] === 'gif' && $by['gif001']['media'][0]['src'] === 'https://preview.redd.it/x.gif?format=mp4&s=3', 'GIF als mp4 (stumm, Schleife)');
t(count($by['gal001']['media']) === 2 && $by['gal001']['media'][0]['alt'] === 'eins' && $by['gal001']['media'][1]['t'] === 'gif', 'Galerie: blätterbar, fremdes Bild weggelassen');
t(($by['rgl001']['rg'] ?? '') === 'alphabeta' && $by['rgl001']['media'][0]['t'] === 'video' && $by['rgl001']['media'][0]['src'] === 'https://v.redd.it/rgv/DASH_480.mp4', 'RedGIFs-Link: ID zum Auflösen + Reddits Kurzfassung als Rückfall');
t(!isset($by['evh001']['media'][0]['hls']), 'HLS von fremdem Rechner wird nicht übernommen');
foreach (['https://v.redd.it/a/HLSPlaylist.m3u8' => true, 'https://video.twimg.com/a/pl.m3u8?tag=1' => true, 'https://v.redd.it/a/x.mp4' => false, 'http://v.redd.it/a/p.m3u8' => false, 'https://v.redd.it.evil.example/p.m3u8' => false] as $u => $ok)
    t(nsfw_social_hls_ok($u) === $ok, 'HLS-Allowlist: ' . $u . ' → ' . ($ok ? 'ja' : 'nein'));
$fv = json_decode($fav, true); $fv['media'] = $by['vhl001']['media'];
t(nsfw_post_from_input(json_encode($fv))['media'][0]['hls'] === 'https://v.redd.it/abc/HLSPlaylist.m3u8?a=1&b=2', 'Favorit mit Medien: geprüft übernommen');
$fv['media'][0]['src'] = 'https://evil.example/x.mp4';
t($err(fn() => nsfw_post_from_input(json_encode($fv))) === 'Ungültiger Beitrag.', 'Favorit mit fremder Medien-Adresse abgelehnt');
$src = medien_src();
t(strpos($src, "return WEBSEC_CSP_BASE . '; media-src ' . implode(' ', array_unique(\$mh));") !== false && strpos($src, "header('Content-Security-Policy: ' . medien_csp(\$G['mode']));") !== false && strpos($src, "foreach (nsfw_social_media_hosts() as \$h) \$mh[] = 'https://' . \$h;") !== false, 'CSP: media-src der Galerie aus der Rechner-Liste');
$mh = nsfw_social_media_hosts(); sort($mh);
t($mh === ['i.imgur.com', 'media.redgifs.com', 'preview.redd.it', 'v.redd.it', 'video.twimg.com'], 'CSP-Rechner genau (RootAdmin ohne echtes Besitzerin-Konto: ohne GhostSky 18+): ' . implode(' ', $mh));
$GLOBALS['__sa_superuser'] = false; $mh = nsfw_social_media_hosts(); sort($mh); $GLOBALS['__sa_superuser'] = true;
t($mh === ['i.imgur.com', 'media.redgifs.com', 'preview.redd.it', 'v.redd.it', 'video.twimg.com'], 'CSP-Rechner genau (andere): ' . implode(' ', $mh));

// ---- 9.8: Freigabe je Quelle – besitzerin / alle × Besitzerin / andere (18+-Tor) × Not-Aus
$reply = [200, ['ok' => true, 'items' => [$item('aaa001')]]];
$GLOBALS['__sa_superuser'] = false; $GLOBALS['__nsfw_gate18'] = true;
foreach (['' => false, 'aus' => false, 'besitzerin' => false, 'alle' => true] as $acc => $on) {
    $GLOBALS['__sa_access'] = ['reddit' => $acc]; $calls = [];
    t(nsfw_provider_on('reddit') === $on && ($on || ($err(fn() => nsfw_search('reddit', 'NsfwArt', 'nsfw')) === 'Unbekannte Bilder-Quelle.' && $calls === [])), 'andere Konten bei „' . ($acc ?: 'Dienst fehlt') . '“: ' . ($on ? 'an' : 'aus, keine Anfrage'));
}
$GLOBALS['__sa_access'] = ['reddit' => 'alle'];
$cfgN = nsfw_reddit_cfg_save(77, json_encode([['name' => 'NsfwArt', 'sort' => 'new']]), '');
t($cfgN['subs'][0]['name'] === 'NsfwArt' && nsfw_reddit_cfg(0) !== $cfgN, '„alle“: eigene Subreddit-Liste je Konto');
$calls = [];
$r = nsfw_reddit_search(nsfw_provider('reddit'), '', 'nsfw', 1, 40, 77);
t(count($r['posts']) === 1 && in_array('Authorization: Bearer ' . $W, $calls[0][1], true) && !in_array('Authorization: Bearer ' . $O, $calls[0][1], true) && strpos($calls[0][0], 'nsfw=1') !== false, '„alle“: andere Konten nur mit dem normalen Schlüssel (18+ über nsfw=1)');
t(sa_call('/v1/reddit/bulk/NsfwArt/new', [], ['owner' => true]) === [0, []], '„alle“: Besitzerin-Schlüssel für andere nie');
$GLOBALS['__nsfw_gate18'] = false; $calls = [];
t(!nsfw_provider_on('reddit') && $err(fn() => nsfw_search('reddit', 'NsfwArt', 'nsfw')) === 'Unbekannte Bilder-Quelle.' && $calls === [], '„alle“ ohne 18+-Tor (Verified 18+/Alter): aus');
$GLOBALS['__nsfw_gate18'] = true; set_setting('discord_nsfw_off', '1'); $calls = [];
t(!nsfw_provider_on('reddit') && $calls === [], '„alle“ + Not-Aus: aus');
set_setting('discord_nsfw_off', '');
unset($GLOBALS['__nsfw_gate18']);
t(!nsfw_provider_on('reddit'), '„alle“ ohne Sitzung (Bot/CLI): aus');
$GLOBALS['__sa_superuser'] = true;
$GLOBALS['__sa_access'] = ['reddit' => 'aus'];
t(nsfw_provider_on('reddit'), 'Besitzerin: Quelle sichtbar (mit Hinweis), auch wenn im Dienst aus');
unset($GLOBALS['__sa_access']);
t($cacheFiles() === [], 'weiterhin nichts im Zwischenspeicher der Webseite');

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
