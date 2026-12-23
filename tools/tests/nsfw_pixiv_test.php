<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 18+-Galerie-Quelle „🅿 Pixiv“ (Grauzone, nur Besitzerin) über die GhostSocial API – nur Mocks
 * ($GLOBALS['__sa_transport'], '__sa_superuser', '__nsfw_gate18', '__sa_access', '__net_http', '__net_resolve'), kein Netz, keine echten Konten.
 *   php tools/tests/nsfw_pixiv_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nsfw_pixiv_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$tmp = sys_get_temp_dir() . '/gnpx-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/nsfw.php';
require __DIR__ . '/../../inc/modules/nsfwpixiv.php';
require __DIR__ . '/../../inc/modules/nexusacct.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
site_db();
set_setting('discord_nsfw_off', '');
set_setting('nsfw_cfg', '{}');
$err = function (callable $f) { try { $f(); } catch (NsfwError $e) { return $e->getMessage(); } return ''; };

putenv('GN_SOCIALAPI_URL'); putenv('GN_SOCIALAPI_KEY'); putenv('GN_SOCIALAPI_OWNER_KEY');
$W = str_repeat('w', 64); $O = str_repeat('o', 64);
$env = $tmp . '/socialapi-web.env';
file_put_contents($env, "GN_SOCIALAPI_URL='http://127.0.0.1:18094'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\n");
putenv('GN_SOCIALAPI_ENV=' . $env); sa_cfg(true);

$img = fn(string $id, int $p = 0) => 'https://i.pximg.net/img-master/img/2026/12/05/22/14/46/' . $id . '_p' . $p . '_master1200.jpg';
$thumb = fn(string $id) => 'https://i.pximg.net/c/250x250_80_a2/img-master/img/2026/12/05/22/14/46/' . $id . '_p0_square1200.jpg';
$art = fn(string $id, array $x = []) => array_replace_recursive(['provider' => 'pixiv', 'id' => $id, 'url' => 'https://www.pixiv.net/artworks/' . $id, 'title' => 'Titel ' . $id, 'description' => '',
    'author' => ['id' => '77', 'handle' => '77', 'name' => 'Künstlerin', 'url' => 'https://www.pixiv.net/users/77'],
    'media' => [['type' => 'image', 'url' => $img($id), 'preview' => $thumb($id), 'width' => 800, 'height' => 1200, 'alt' => '']],
    'statistics' => ['likes' => 3], 'nsfw' => false, 'created_at' => '2026-12-05T13:14:46.000Z', 'tags' => ['風景', 'fox'], 'platform' => ['kind' => 'illust', 'x_restrict' => 0, 'sl' => 2, 'pages' => 1, 'ai' => false]], $x);
$calls = []; $replies = []; $reply = [200, ['ok' => true, 'items' => [], 'cursor' => '']];
$GLOBALS['__sa_transport'] = function (string $url, array $headers, ?string $body) use (&$calls, &$reply, &$replies) {
    $calls[] = [$url, $headers];
    $r = $replies[(string)parse_url($url, PHP_URL_PATH)] ?? $reply;
    return [$r[0], json_encode($r[1])];
};
$keyOf = fn(array $c) => in_array('Authorization: Bearer ' . $O, $c[1], true) ? 'owner' : (in_array('Authorization: Bearer ' . $W, $c[1], true) ? 'web' : '?');
$qs = function (string $url) { parse_str((string)parse_url($url, PHP_URL_QUERY), $q); return $q; };

t(isset(NSFW_PROVIDERS['pixiv']) && NSFW_PROVIDERS['pixiv'][3] === 'pixiv' && in_array('pixiv', NSFW_SOCIAL_SOURCES, true), 'Quelle „Pixiv“ vorhanden und als GhostSocial-API-Quelle markiert (nie Bot/Discord/gespeicherte Suchen)');
t(NSFW_SOCIAL_IMG_HOSTS['pixiv'] === ['i.pximg.net'] && NSFW_SOCIAL_VIDEO_HOSTS['pixiv'] === [], 'Pixiv: nur Bilder von i.pximg.net, keine Videos');

// ---- nur Besitzerin – unabhängig von der Freigabe im Dienst; Not-Aus ⇒ nichts
foreach (['aus', 'besitzerin', 'alle'] as $acc) {
    $GLOBALS['__sa_access'] = ['pixiv' => $acc];
    $GLOBALS['__sa_superuser'] = false; $GLOBALS['__nsfw_gate18'] = true;
    t(!nsfw_social_on('pixiv') && !nsfw_provider_on('pixiv'), 'andere mit 18+-Tor: Pixiv nie sichtbar (Freigabe „' . $acc . '“)');
    $GLOBALS['__sa_superuser'] = true;
    t(nsfw_social_on('pixiv'), 'Besitzerin: Pixiv sichtbar (Freigabe „' . $acc . '“)');
}
$GLOBALS['__sa_superuser'] = false; $GLOBALS['__sa_access'] = ['pixiv' => 'alle'];
t($err(fn() => nsfw_search('pixiv', 'fox')) === 'Unbekannte Bilder-Quelle.' && !$calls, 'andere: Suche abgelehnt, kein Abruf');
t(!nsfw_host_allowed('i.pximg.net'), 'andere: Bild-Proxy lehnt i.pximg.net ab');
$GLOBALS['__sa_superuser'] = true;
t(nsfw_host_allowed('i.pximg.net') && !nsfw_host_allowed('s.pximg.net') && !nsfw_host_allowed('pximg.net.evil.example'), 'Besitzerin: Bild-Proxy nur für i.pximg.net');
set_setting('discord_nsfw_off', '1');
t(!nsfw_social_on('pixiv') && !nsfw_host_allowed('i.pximg.net'), 'Not-Aus: Pixiv aus, auch für die Besitzerin');
set_setting('discord_nsfw_off', '');

// ---- nicht eingerichtet: Hinweis mit den Befehlen
$GLOBALS['__sa_access'] = ['pixiv' => 'aus'];
$m = $err(fn() => nsfw_search('pixiv', 'fox'));
t(str_contains($m, 'ghostnode socialapi pixiv zugang') && str_contains($m, 'ghostnode socialapi pixiv besitzerin') && !$calls, 'nicht eingerichtet: Einrichtungs-Hinweis, kein Abruf');
$v = nsfw_pixiv_view();
t(!$v['ready'] && $v['notice'] === 'Pixiv: Grauzone – nur für dich. Pixiv verbietet automatisches Abrufen; genutzt wird dein Pixiv-Login (Zweitkonto empfohlen). Pixiv kann das Konto sperren. Bilder laufen über deinen Server.', 'Hinweis-Text wie vorgegeben');
$GLOBALS['__sa_access'] = ['pixiv' => 'besitzerin'];
t(nsfw_pixiv_view()['ready'], 'eingerichtet: bereit');

// ---- Suche: Zuordnung, Bewertung, Sperrlisten
$replies = ['/v1/pixiv/search' => [200, ['ok' => true, 'cursor' => '2', 'note' => 'Pixiv: „beliebt“ braucht Premium – neueste zuerst.', 'items' => [
    $art('1'),
    $art('2', ['nsfw' => true, 'platform' => ['x_restrict' => 1, 'sl' => 6, 'pages' => 4]]),
    $art('3', ['nsfw' => true, 'platform' => ['x_restrict' => 2, 'sl' => 6, 'ai' => true]]),
    $art('4', ['tags' => ['loli', 'fox']]),
    $art('5', ['tags' => ['ロリ巨乳']]),
    $art('6', ['title' => 'Mein 幼女 Bild']),
    $art('7', ['media' => [['type' => 'image', 'url' => 'https://evil.example/a.jpg', 'preview' => 'https://evil.example/a.jpg']]]),
    $art('8', ['tags' => ['gore']]),
    $art('9', ['platform' => ['sl' => 4]]),
]]]];
nsfw_cfg_save(['blacklist' => ['gore']] + nsfw_cfg());
$calls = [];
$r = nsfw_search('pixiv', 'fox -ai', 'all', 'score', 1, 40);
$c = $calls[0]; $q = $qs($c[0]);
t($keyOf($c) === 'owner' && str_contains($c[0], '/v1/pixiv/search?') && $q['q'] === 'fox -ai' && $q['type'] === 'all' && $q['sort'] === 'popular_d' && $q['adult'] === '1' && $q['cursor'] === '1', 'Suche: Besitzerin-Schlüssel, Schlagwörter, Modus, beliebt, 18+ ausdrücklich');
$ids = array_column($r['posts'], 'id');
t($ids === ['1', '2', '3', '9'], 'Sperrlisten: feste Liste, japanisches Teilwort (Schlagwort und Titel), eigene Blacklist; fremder Bild-Rechner verworfen – ' . implode(',', $ids));
t($r['hidden'] === 4, 'ausgeblendet gezählt (4)');
$by = array_column($r['posts'], null, 'id');
t($by['1']['rating'] === 's' && $by['2']['rating'] === 'e' && $by['3']['rating'] === 'e' && $by['9']['rating'] === 'q', 'x_restrict 0/1/2 und sl ≥ 4 → s/e/e/q');
t(in_array('r-18g', $by['3']['tags'], true) && in_array('ai_generated', $by['3']['tags'], true), 'R-18G und KI als Schlagwort (für die Blacklist)');
t($by['2']['pages'] === 4 && $by['2']['acct'] === '77' && $by['2']['artists'] === ['künstlerin'] && $by['2']['page'] === 'https://www.pixiv.net/artworks/2', 'Seitenzahl, Konto-Nummer, Künstlerin, Werk-Adresse');
t($r['more'] === true && $r['cursor'] === '2' && $r['notes'] === ['Pixiv: „beliebt“ braucht Premium – neueste zuerst.'], 'weitere Seite und Hinweis des Dienstes');
$vw = nsfw_view($by['2']);
t(str_starts_with($vw['v_preview'], 'medien.php?img=') && $vw['v_preview'] === $vw['x_preview'] && str_starts_with($vw['pmedia'][0]['src'], 'medien.php?img=') && $vw['media'][0]['src'] === $img('2'), 'Anzeige immer über den Bild-Proxy (pmedia), Rohadressen bleiben für Favoriten');
$r = nsfw_search('pixiv', 'fox', 'explicit', 'new', 2, 40);
$q = $qs(end($calls)[0]);
t($q['type'] === 'r18' && $q['sort'] === 'date_d' && $q['cursor'] === '2' && array_column($r['posts'], 'id') === ['2', '3'], 'explizit → Modus r18, neueste, Seite 2; nur e');
nsfw_search('pixiv', 'fox', 'safe', 'new', 1, 40);
$q = $qs(end($calls)[0]);
t($q['type'] === 'safe' && !isset($q['adult']), 'sicher → Modus safe, ohne 18+');
$before = count($calls);
foreach (['loli', 'ロリ', 'fox 幼女', 'JK fox', '-fox'] as $bad) t($err(fn() => nsfw_search('pixiv', $bad, 'nsfw')) !== '', 'gesperrte Suche „' . $bad . '“ geht nicht raus');
t(count($calls) === $before, 'gesperrte Suchen: kein Abruf');

// ---- Rangliste, Werke einer Person, ein Werk
nsfw_search('pixiv', '', 'nsfw', 'new', 1, 40); t(str_contains(end($calls)[0], '/v1/pixiv/feed/ranking-daily_r18?'), 'leer + NSFW → R-18-Tagesrangliste');
nsfw_search('pixiv', '', 'explicit', 'favs', 1, 40); t(str_contains(end($calls)[0], '/v1/pixiv/feed/ranking-weekly_r18?'), 'leer + meiste Favoriten → R-18-Wochenrangliste (kein Monat für R-18)');
nsfw_search('pixiv', '', 'safe', 'favs', 1, 40); t(str_contains(end($calls)[0], '/v1/pixiv/feed/ranking-monthly?'), 'leer + sicher → Monatsrangliste');
$replies['/v1/pixiv/feed/77'] = [200, ['ok' => true, 'cursor' => '24', 'items' => [$art('11')]]];
$r = nsfw_search('pixiv', '@77', 'all', 'new', 1, 40);
t(str_contains(end($calls)[0], '/v1/pixiv/feed/77?') && $r['cursor'] === '24', '„@Nummer“ → Werke der Person, Fortsetzung über den Cursor');
nsfw_search('pixiv', 'https://www.pixiv.net/en/users/77', 'all', 'new', 2, 40, '24'); t($qs(end($calls)[0])['cursor'] === '24', 'Nutzer-Adresse, Seite 2 mit Cursor');
$replies['/v1/pixiv/post/12'] = [200, ['ok' => true, 'item' => $art('12', ['media' => [['type' => 'image', 'url' => $img('12', 0), 'preview' => $thumb('12')], ['type' => 'image', 'url' => $img('12', 1), 'preview' => $thumb('12')]], 'platform' => ['pages' => 2]])]];
$r = nsfw_search('pixiv', 'https://www.pixiv.net/artworks/12', 'all', 'new', 1, 40);
t(array_column($r['posts'], 'id') === ['12'] && count($r['posts'][0]['media']) === 2, 'Werk-Adresse → ein Werk mit allen Seiten');
$pg = nsfw_pixiv_pages('12');
t(count($pg['media']) === 2 && str_starts_with($pg['media'][1]['src'], 'medien.php?img=') && str_contains(urldecode($pg['media'][1]['src']), $img('12', 1)), 'Seiten nachladen: über den Bild-Proxy');
t($err(fn() => nsfw_pixiv_pages('abc')) !== '', 'Seiten: ungültige Nummer abgelehnt');

// ---- Seiten ganz holen, leere Seiten nachladen, „Inhalt“ ist keine Sperrliste
$save = $replies;
$pages = []; $asked = [];
$sa = $GLOBALS['__sa_transport'];
$GLOBALS['__sa_transport'] = function (string $url, array $headers, ?string $body) use (&$pages, &$asked, $qs) {
    $q = $qs($url); $asked[] = [(int)$q['cursor'], (int)$q['limit']];
    $r = $pages[(int)$q['cursor']] ?? [200, ['ok' => true, 'items' => [], 'cursor' => '']];
    return [$r[0], json_encode($r[1])];
};
$bad = fn(int $a) => array_map(fn($i) => $art((string)$i, ['tags' => ['ロリ']]), range($a, $a + 4));
$good = fn(int $a) => array_map(fn($i) => $art((string)$i), range($a, $a + 9));
$pages = [1 => [200, ['ok' => true, 'items' => $bad(100), 'cursor' => '2']], 2 => [200, ['ok' => true, 'items' => $good(200), 'cursor' => '3']], 3 => [200, ['ok' => true, 'items' => $good(300), 'cursor' => '']]];
$r = nsfw_search('pixiv', 'fox', 'all', 'new', 1, 40);
t($asked === [[1, 60], [2, 60]] && count($r['posts']) === 10 && $r['hidden'] === 5 && $r['cursor'] === '3', 'leer gefilterte Seite: nächste wird nachgeladen, Gesperrtes bleibt draußen und gezählt, ganze Seiten (60)');
$asked = []; $r = nsfw_search('pixiv', 'fox', 'all', 'new', 2, 40, $r['cursor']);
t($asked === [[3, 60]] && $r['posts'][0]['id'] === '300' && !$r['more'], 'weiter über den Cursor – keine Seite doppelt');
foreach ([1, 2, 3, 4] as $i) $pages[$i] = [200, ['ok' => true, 'items' => $bad($i * 100), 'cursor' => (string)($i + 1)]];
$asked = []; $r = nsfw_search('pixiv', 'fox', 'all', 'new', 1, 40);
t(count($asked) === 3 && $r['posts'] === [] && $r['hidden'] === 15 && $r['cursor'] === '4', 'nur Gesperrtes: höchstens zwei Seiten nachladen, nichts davon wird gezeigt');
$pages = [1 => [200, ['ok' => true, 'items' => [$art('500')], 'cursor' => '2']], 2 => [502, ['ok' => false]]];
$asked = []; $r = nsfw_search('pixiv', 'fox', 'all', 'new', 1, 40);
t(count($r['posts']) === 1 && $r['cursor'] === '2', 'Fehler beim Nachladen: vorhandene Treffer bleiben');
$pages = [1 => [200, ['ok' => true, 'items' => [$art('600'), $art('601', ['platform' => ['sl' => 4]]), $art('601', ['platform' => ['sl' => 4]]), $art('602', ['title' => '幼女'])], 'cursor' => '']]];
$r = nsfw_search('pixiv', 'fox', 'questionable', 'new', 1, 40);
t(array_column($r['posts'], 'id') === ['601'] && $r['hidden'] === 1 && $r['notes'] === ['1 Werk passt nicht zur Auswahl „Inhalt“.'], 'andere Bewertung zählt nicht als Blacklist, doppelte Werke nur einmal');
$asked = []; $r = nsfw_search('pixiv', '', 'questionable', 'new', 1, 40);
t($asked === [] && $r['posts'] === [] && !$r['more'] && count($r['notes']) === 1, 'Rangliste „Fragwürdig“: Hinweis statt leerer Abrufe');
$pages = [1 => [200, ['ok' => true, 'items' => [$art('700'), $art('701')], 'cursor' => '2']], 2 => [200, ['ok' => true, 'items' => [$art('700', ['tags' => ['ロリ']])], 'cursor' => '']]];
$r = nsfw_search('pixiv', 'fox', 'all', 'new', 1, 40);
t(array_column($r['posts'], 'id') === ['701'] && $r['hidden'] === 1, 'gesperrte zweite Fassung nimmt das Werk ganz heraus');
$pages = [10 => [200, ['ok' => true, 'items' => [$art('710')], 'cursor' => '11']]];
$asked = []; $r = nsfw_search('pixiv', '', 'all', 'new', 10, 40, '10');
t(count($asked) === 1 && !$r['more'] && $r['cursor'] === '', 'Rangliste endet bei Seite 10');
$pages = [1 => [200, ['ok' => true, 'items' => [$art('720')], 'cursor' => '2']], 2 => [403, ['ok' => false, 'error' => ['code' => 'adult_paused']]]];
$r = nsfw_search('pixiv', 'fox', 'all', 'new', 1, 40);
t($r['posts'] === [] && !$r['more'], 'Not-Aus im Dienst während des Nachladens: nichts ausliefern');
$pages = [1 => [200, ['ok' => true, 'items' => [$art('730')], 'cursor' => '2']]]; $inner = $GLOBALS['__sa_transport'];
$GLOBALS['__sa_transport'] = function (string $url, array $headers, ?string $body) use ($inner) {
    $x = $inner($url, $headers, $body);
    set_setting('discord_nsfw_off', '1'); $c = &setting_cache(); if (is_array($c)) $c['discord_nsfw_off'] = '';   // andere Anfrage drückt den Not-Aus, hier noch der alte Stand
    return $x;
};
$asked = []; $r = nsfw_search('pixiv', 'fox', 'all', 'new', 1, 40);
t($r['posts'] === [] && !$r['more'] && count($asked) === 1, 'Not-Aus während der Suche: nichts ausliefern, nicht weiterladen');
set_setting('discord_nsfw_off', '');

// ---- Begriffe zu Minderjährigen in allen Schreibweisen
foreach (['ﾛﾘ', 'ﾛﾘｺﾝ', 'ＪＫ', 'ＪＳ', 'ｊｃ', 'ロ・リ', 'ロ リ', "ロ\u{200b}リ", 'ろり', 'しょた', 'ろりこん', '女子校生', 'メスガキ', '未成年', '高校生', '中学', '小学', '幼い', '萝莉', '蘿莉', '正太', '로리', '쇼타', 'teenage', 'Loli', 'LOLI', 'ゴスロリ',
    'ろりっこ', 'ろりばばあ', 'ろりぷに', 'ろりな絵', 'かわいいろり', '俺のろり', '兄とろり', 'ろリ', 'ロり', 'おねしょた', 'しょたっこ', 'めすがき', 'ようじょ', '高校', '女学生', 'つるぺた', '合法ロリ', '合法ろり'] as $w)
    t(nsfw_pixiv_blocked([], [$w]) && nsfw_pixiv_blocked([$w], []), 'gesperrt: ' . $w);
foreach (['ﾛﾘ', '未成年', 'loli'] as $w) t(nsfw_pixiv_blocked([], [], ['Text mit ' . $w . ' darin']), 'gesperrt in der Beschreibung: ' . $w);
t(nsfw_pixiv_blocked([], [], ["jk\u{200b}fox"]) && nsfw_pixiv_blocked(['Ｋjk'], []), 'Angleichen macht nie etwas wieder erlaubt');
foreach (['ろり', 'おねしょた', '正太'] as $w) t(nsfw_minor_term($w), 'auch in der gemeinsamen Prüfung: ' . $w);
foreach (['とろり', 'ころり', 'いろり', 'しょたい', 'ようじょう', '正太郎', '風景', 'fox girl', 'big breasts', '人妻', '熟女', 'お姉さん', 'ケモノ', '巨乳', 'hatsune miku'] as $w) t(!nsfw_pixiv_blocked([$w], [$w], [$w]), 'nicht gesperrt: ' . $w);
$GLOBALS['__sa_transport'] = $sa; $replies = $save;
$replies['/v1/pixiv/feed/ranking-daily_r18'] = [502, ['ok' => false, 'error' => ['code' => 'provider_refused', 'reason' => 'r_adult_or_login']]];
$m = $err(fn() => nsfw_search('pixiv', '', 'nsfw', 'new', 1, 40));
t(str_contains($m, 'R-18-Rangliste') && str_contains($m, 'ghostnode socialapi pixiv zugang') && !str_contains($m, '502'), 'R-18-Rangliste verweigert: verständlicher Hinweis statt „Fehler 502“');
$replies = $save;

// ---- Favoriten: Rohadressen geprüft, fremde Rechner/Seiten abgelehnt
$p = $by['1'];
$fav = nsfw_post_from_input(json_encode($p));
t($fav['provider'] === 'pixiv' && $fav['url'] === $img('1') && $fav['pages'] === 1, 'Favorit: Pixiv-Beitrag angenommen');
t($err(fn() => nsfw_post_from_input(json_encode(['url' => 'https://evil.example/x.jpg'] + $p))) !== '', 'Favorit: fremder Bild-Rechner abgelehnt');
t($err(fn() => nsfw_post_from_input(json_encode(['page' => 'https://evil.example/artworks/1'] + $p))) !== '', 'Favorit: fremde Seite abgelehnt');
t($err(fn() => nsfw_post_from_input(json_encode(['media' => [['t' => 'video', 'src' => $img('1')]]] + $p))) !== '', 'Favorit: Video bei Pixiv abgelehnt');
t($err(fn() => nsfw_post_from_input(json_encode(['title' => 'ショタ'] + $p))) !== '', 'Favorit: japanische Sperrbegriffe gelten auch hier');
$GLOBALS['__sa_superuser'] = false;
t($err(fn() => nsfw_post_from_input(json_encode($p))) !== '', 'Favorit: für andere abgelehnt');
$GLOBALS['__sa_superuser'] = true;

// ---- Bild-Proxy: Referer von pixiv.net, ohne Login, keine Weiterleitung, Größengrenze
$GLOBALS['__net_resolve'] = fn($h) => ['203.0.114.10'];
$seen = [];
$GLOBALS['__net_http'] = function ($method, $url, $ip, $headers, $body) use (&$seen) {
    $seen[] = [$url, $headers];
    if (str_contains($url, 'redirect')) return ['code' => 302, 'headers' => ['location' => 'https://evil.example/x.jpg'], 'body' => ''];
    if (str_contains($url, 'big')) return ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => str_repeat('x', 15 * 1024 * 1024 + 1)];
    return ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => "\xFF\xD8\xFFjpeg"];
};
[$data, $mime, $code, $e] = nsfw_fetch_image($img('1'));
$h = implode("\n", $seen[0][1]);
t($e === '' && $mime === 'image/jpeg' && str_contains($h, 'Referer: https://www.pixiv.net/') && stripos($h, 'cookie') === false && stripos($h, 'PHPSESSID') === false, 'Proxy: Referer gesetzt, nie ein Login/Cookie');
$seen = [];
[, , , $e] = nsfw_fetch_image('https://i.pximg.net/img-master/redirect.jpg');
t($e !== '' && count($seen) === 1, 'Proxy: keine Weiterleitung (auch nicht zu anderen Rechnern)');
[, , , $e] = nsfw_fetch_image('https://i.pximg.net/img-master/big.jpg');
t($e !== '', 'Proxy: höchstens 15 MB je Bild');
$seen = [];
[, , , $e] = nsfw_fetch_image('https://s.pximg.net/common/x.png');
t($e !== '' && !$seen, 'Proxy: s.pximg.net (und alles andere) wird nicht geladen');
unset($GLOBALS['__net_http'], $GLOBALS['__net_resolve']);

// ---- Vorschläge mit Sperrliste
$replies['/v1/pixiv/autocomplete'] = [200, ['ok' => true, 'items' => [['value' => '風景'], ['value' => 'ロリ'], ['value' => 'loli'], ['value' => 'fox girl']]]];
t(array_column(nsfw_autocomplete('pixiv', 'fo'), 'tag') === ['風景', 'fox girl'], 'Vorschläge ohne gesperrte Begriffe');

// ---- Webseite gibt nie Pixiv an Bot/Discord/gespeicherte Suchen (Quelltext-Prüfung)
require_once __DIR__ . '/_medien_src.php';
$page = medien_src();
t(str_contains($page, "in_array(\$in['provider'] ?? '', NSFW_SOCIAL_SOURCES, true)) throw") && str_contains($page, "if (in_array(\$p['provider'], NSFW_SOCIAL_SOURCES, true)) throw"), 'gespeicherte Suchen und Discord sperren alle GhostSocial-API-Quellen (inkl. Pixiv)');

echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
ob_end_flush();
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
