<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.8: Galerie-Seite (seit „Medien“: medien.php im NSFW-Modus) mit den GhostSocial-API-Quellen (Reddit, RedGIFs, X) – wer sieht was?
 * Startet zwei eingebaute PHP-Server auf 127.0.0.1 (freie Ports): die Webseite und eine nachgebildete GhostSocial API (gibt nur
 * Test-Antworten, protokolliert, welcher Schlüssel benutzt wurde). Testkonten: A = Besitzerin (RootAdmin), B = normales Konto mit
 * Verified 18+. Kein Netz, keine echten Konten. NIE gegen die echte Datenbank laufen lassen.
 *   php tools/tests/nsfw_social_page_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nsfw_social_page_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['NSP' . $tag]); $role = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$role, 'nsfw.browse']);
$A = auth_create('nspa' . $tag, 'Test-Passwort-123!', $role, 'Anna');
$B = auth_create('nspb' . $tag, 'Test-Passwort-123!', $role, 'Ben');
foreach ([[$A, 'a'], [$B, 'b']] as [$u, $k]) {
    $v = 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$u]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$u, $v, 'VR' . $k, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$v]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$v, 'VR' . $k, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$v]);
    set_setting('nsfw_age_' . $u, date('c'));
    set_setting('media_mode_' . $u, 'nsfw');   // Medien: Modus NSFW gewählt (Standard wäre SFW)
}
set_setting('discord_nsfw_off', '');
set_setting('nsfw_x_' . $B, json_encode(['accounts' => [['name' => 'esa', 'media_only' => true]], 'block' => []]));
file_put_contents($tmp . '/superusers', 'nspa' . $tag . "\n");
$W = str_repeat('w', 64); $O = str_repeat('o', 64);

// ---- nachgebildete GhostSocial API
$sock = stream_socket_server('tcp://127.0.0.1:0'); $saPort = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
file_put_contents($tmp . '/access.json', json_encode(['arcticshift' => 'besitzerin', 'redgifs' => 'alle', 'fxtwitter' => 'besitzerin', 'pixiv' => 'besitzerin', 'x' => 'besitzerin']));
file_put_contents($tmp . '/sa.php', '<?php $d = ' . var_export($tmp, true) . '; $a = json_decode(file_get_contents($d . "/access.json"), true); $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' $k = preg_match("/^Bearer (\\\\w+)$/", $_SERVER["HTTP_AUTHORIZATION"] ?? "", $m) ? $m[1] : ""; $who = $k === ' . var_export($O, true) . ' ? "owner" : ($k === ' . var_export($W, true) . ' ? "web" : "?");'
    . ' file_put_contents($d . "/sa.log", $who . " " . $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND); header("Content-Type: application/json");'
    . ' if ($p === "/v1/providers") { $l = []; foreach ($a as $id => $acc) $l[] = ["id" => $id, "enabled" => $acc !== "aus", "grey" => $id !== "redgifs" && $id !== "x", "access" => $acc] + ($id === "x" ? ["budget" => ["used" => 17, "limit" => 321]] : []); echo json_encode(["ok" => true, "providers" => $l]); exit; }'
    . ' if ($p === "/v1/redgifs/search") { echo json_encode(["ok" => true, "cursor" => "", "items" => [["id" => "alphabeta", "url" => "https://www.redgifs.com/watch/alphabeta", "author" => ["handle" => "anna_x"], "description" => "Tanz", "nsfw" => true, "tags" => ["Dance"],'
    . ' "media" => [["type" => "video", "url" => "https://media.redgifs.com/alphabeta.mp4", "preview" => "https://media.redgifs.com/alphabeta-poster.jpg"]]]]]); exit; }'
    . ' if ($p === "/v1/pixiv/search") { echo json_encode(["ok" => true, "cursor" => "", "items" => [["id" => "42", "url" => "https://www.pixiv.net/artworks/42", "title" => "Fuchs", "author" => ["id" => "7", "name" => "K"], "nsfw" => true, "tags" => ["fox"],'
    . ' "platform" => ["x_restrict" => 1, "pages" => 1], "media" => [["type" => "image", "url" => "https://i.pximg.net/img-master/img/2026/01/01/00/00/00/42_p0_master1200.jpg", "preview" => "https://i.pximg.net/c/250x250_80_a2/img-master/img/2026/01/01/00/00/00/42_p0_square1200.jpg"]]]]]); exit; }'
    . ' if ($p === "/v1/x/search") { echo json_encode(["ok" => true, "cursor" => "", "items" => []]); exit; }'
    . ' if (strpos($p, "/v1/fxtwitter/feed/") === 0) { echo json_encode(["ok" => true, "cursor" => "", "items" => []]); exit; }'
    . ' http_response_code(404); echo json_encode(["ok" => false, "error" => ["code" => "not_found"]]);');
file_put_contents($tmp . '/socialapi-web.env', "GN_SOCIALAPI_URL='http://127.0.0.1:$saPort'\nGN_SOCIALAPI_KEY='$W'\nGN_SOCIALAPI_OWNER_KEY='$O'\n");

// ---- Webseite
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export($tmp . '/superusers', true) . '); putenv("GN_SOCIALAPI_ENV=" . ' . var_export($tmp . '/socialapi-web.env', true) . ');'
    . ' putenv("GN_SOCIALAPI_URL"); putenv("GN_SOCIALAPI_KEY"); putenv("GN_SOCIALAPI_OWNER_KEY");'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (!in_array($u, ["/medien.php", "/nsfw.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1);');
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
try {
    $ja = $login($A); $jb = $login($B);
    // Besitzerin: alle drei Quellen, Listen-Karten für Reddit und X, CSP für Medien
    $r = req('/medien.php', $ja); $N = $ns($r['body']);
    t($r['code'] === 200 && isset($N['providers']['reddit'], $N['providers']['redgifs'], $N['providers']['x']), 'Besitzerin sieht Reddit, RedGIFs und X (' . $engine . ')');
    t(is_array($N['reddit']) && is_array($N['x']) && is_array($N['redgifs']) && str_contains($r['body'], 'id="redditCard"') && str_contains($r['body'], 'id="xCard"'), 'Besitzerin: Einstellungen für Subreddits und X-Konten');
    t(str_contains($r['body'], 'id="xBudget"') && str_contains($r['body'], '17 von 321') && ($N['x']['budget'] ?? null) === ['used' => 17, 'limit' => 321] && ($N['x']['tags_on'] ?? false) === true, 'Besitzerin: X-Tagesbudget sichtbar (nur sie), Hashtags an');
    t(str_contains($r['body'], 'ghostnode socialapi fxtwitter besitzerin|alle') && str_contains($r['body'], 'ghostnode socialapi x besitzerin|alle') && str_contains($r['body'], 'id="xTag"'), 'Besitzerin: Hinweis auf die Freigabe-Befehle (Konten und Hashtags), Hashtag-Feld');
    preg_match('/^Content-Security-Policy: (.*)$/mi', $r['head'], $m); $csp = trim($m[1] ?? '');
    t(str_contains($csp, "frame-ancestors 'self'") && str_contains($csp, "media-src 'self' blob: ") && str_contains($csp, 'https://v.redd.it') && str_contains($csp, 'https://media.redgifs.com') && str_contains($csp, 'https://video.twimg.com') && !str_contains($csp, 'https://*.redd.it') && !str_contains($csp, 'https:;') && !preg_match('/media-src[^;]* https: /', $csp), 'CSP: media-src nur mit genau erlaubten Rechnern – ' . $csp);
    // 🏠 Start: erster Reiter, Pixiv-Kachel mit Grauzone, Editor nur für die Besitzerin; Pixiv-Hinweis in den Einstellungen
    t(isset($N['providers']['pixiv']) && is_array($N['pixiv']) && str_contains($r['body'], 'data-tab="start" class="on"') && str_contains($r['body'], '<section data-pane="search" hidden>'), 'Besitzerin: Start ist der erste Reiter, Pixiv sichtbar');
    t(str_contains($r['body'], 'data-open="pixiv"') && str_contains($r['body'], 'Grauzone · nur du') && str_contains($r['body'], 'id="nlEditor"') && str_contains($r['body'], 'id="pixivCard"') && str_contains($r['body'], 'Pixiv: Grauzone – nur für dich.'), 'Besitzerin: Pixiv-Kachel, Hinweis-Karte, Texte bearbeiten');
    file_put_contents($tmp . '/sa.log', '');
    $x = req('/medien.php', $ja, ['act' => 'search', 'provider' => 'pixiv', 'q' => 'fox', 'rating' => 'nsfw', 'order' => 'new', 'page' => 1]); $j = json_decode($x['body'], true);
    t($x['code'] === 200 && ($j['posts'][0]['id'] ?? '') === '42' && str_starts_with((string)($j['posts'][0]['v_preview'] ?? ''), 'medien.php?img=') && str_contains($log(), 'owner /v1/pixiv/search?') && !str_contains($log(), 'web /v1/pixiv'), 'Besitzerin: Pixiv-Suche mit dem Besitzerin-Schlüssel, Bilder über den Proxy');
    $x = req('/medien.php', $ja, ['act' => 'start_texts_check', 'json' => json_encode(['de' => ['hero_title' => '<b>Neu</b>']])]); $j = json_decode($x['body'], true);
    t($x['code'] === 200 && ($j['preview']['de']['hero_title'] ?? '') === 'Neu' && setting('nsfw_start_texts', '') === '', 'Texte: Vorschau bereinigt, nichts gespeichert');
    $x = req('/medien.php', $ja, ['act' => 'start_texts_save', 'json' => json_encode(['de' => ['quatsch' => 'x']])]);
    t($x['code'] === 400 && str_contains($x['body'], 'unbekannter Schlüssel'), 'Texte: unbekannter Schlüssel abgelehnt');
    $x = req('/medien.php', $ja, ['act' => 'start_texts_save', 'json' => json_encode(['de' => ['hero_title' => 'Meine <i>Galerie</i>', 'panic_notice' => 'Pause.'], 'en' => ['hero_title' => 'My gallery']])]);
    $rr = req('/medien.php', $ja);
    t($x['code'] === 200 && str_contains($rr['body'], 'Meine Galerie') && str_contains($rr['body'], 'My gallery') && !str_contains($rr['body'], '<i>Galerie'), 'Texte: Besitzerin speichert, Seite zeigt sie maskiert (de + en)');
    t($N['hls'] === 'assets/vendor/hls.js-1.7.4/hls.min.js' && !str_contains($r['body'], 'hls.min.js"></script>'), 'hls.js nur als Adresse für das Nachladen bei Bedarf');
    // normales Konto mit Verified 18+: nur RedGIFs (alle); Reddit/X sind besitzerin
    $r = req('/medien.php', $jb); $N = $ns($r['body']);
    t($r['code'] === 200 && isset($N['providers']['redgifs']) && !isset($N['providers']['reddit']) && !isset($N['providers']['x']) && $N['reddit'] === null && $N['x'] === null && !str_contains($r['body'], 'id="xCard"'), 'normales 18+-Konto: RedGIFs ja; Reddit und X (besitzerin) unsichtbar');
    t(!isset($N['providers']['pixiv']) && $N['pixiv'] === null && !str_contains($r['body'], 'data-open="pixiv"') && !str_contains($r['body'], 'pixivCard') && !str_contains($r['body'], 'nlEditor') && str_contains($r['body'], 'data-open="redgifs"') && str_contains($r['body'], 'data-tab="start" class="on"'), 'normales 18+-Konto: Startansicht ohne Pixiv und ohne Editor');
    set_setting('nsfw_age_' . $B, ''); $x = req('/medien.php', $jb); $x2 = req('/medien.php?modus=nsfw', $jb);
    t($x['code'] === 200 && !str_contains($x['body'], 'nsData') && !str_contains($x['body'], 'nlGrid') && !str_contains($x['body'], 'data-open')
      && $x2['code'] === 200 && str_contains($x2['body'], 'id="ageForm"') && !str_contains($x2['body'], 'nlGrid') && !str_contains($x2['body'], 'data-open'), 'ohne Altersbestätigung: keine Startansicht (SFW bzw. Altersbestätigung)');
    set_setting('nsfw_age_' . $B, date('c'));
    $vb = 'usr_' . substr(md5('b' . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vb]); $x = req('/medien.php', $jb); $x2 = req('/medien.php', $jb, ['act' => 'search', 'provider' => 'redgifs', 'q' => 'dance', 'rating' => 'nsfw', 'page' => 1]);
    t($x['code'] === 200 && !str_contains($x['body'], 'nlGrid') && !str_contains($x['body'], 'nsData') && !str_contains($x['body'], 'role="switch"') && $x2['code'] === 400 && !str_contains($x2['body'], '"posts"'), 'ohne Verified 18+ (NSFW-Schalter aus): keine Startansicht, kein Schalter, keine 18+-Suche');
    nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vb]);
    $x = req('/medien.php', $jb, ['act' => 'start_texts_save', 'json' => json_encode(['de' => ['hero_title' => 'Hack']])]);
    t($x['code'] === 400 && !str_contains((string)setting('nsfw_start_texts', ''), 'Hack'), 'normales Konto: Texte speichern abgelehnt');
    $x = req('/medien.php', $jb, ['act' => 'search', 'provider' => 'pixiv', 'q' => 'fox', 'rating' => 'nsfw', 'page' => 1]);
    t($x['code'] === 400 && str_contains($x['body'], 'Unbekannte Bilder-Quelle'), 'normales Konto: Pixiv-Suche abgelehnt');
    file_put_contents($tmp . '/sa.log', '');
    $r = req('/medien.php', $jb, ['act' => 'search', 'provider' => 'redgifs', 'q' => 'dance', 'rating' => 'nsfw', 'order' => 'random', 'page' => 1]);
    $j = json_decode($r['body'], true);
    t($r['code'] === 200 && ($j['posts'][0]['media'][0]['src'] ?? '') === 'https://media.redgifs.com/alphabeta.mp4', 'normales Konto: RedGIFs-Suche liefert direkt abspielbare Medien');
    t(str_contains($log(), 'web /v1/redgifs/search?') && !str_contains($log(), 'owner '), 'normales Konto: nur der normale Schlüssel – nie der Besitzerin-Schlüssel');
    $r = req('/medien.php', $jb, ['act' => 'search', 'provider' => 'x', 'q' => '', 'rating' => 'nsfw', 'page' => 1]);
    t($r['code'] === 400 && str_contains($r['body'], 'Unbekannte Bilder-Quelle'), 'normales Konto: X (besitzerin) abgelehnt');
    $r = req('/medien.php', $jb, ['act' => 'x_save', 'accounts' => '[{"name":"NASA"}]', 'block' => '']);
    t($r['code'] === 400, 'normales Konto: X-Liste speichern abgelehnt (besitzerin)');
    // Freigabe X auf „alle“: normales Konto sieht X mit eigener Liste
    file_put_contents($tmp . '/access.json', json_encode(['arcticshift' => 'alle', 'redgifs' => 'alle', 'fxtwitter' => 'alle', 'x' => 'alle']));
    $r = req('/medien.php', $jb); $N = $ns($r['body']);
    t(isset($N['providers']['x'], $N['providers']['reddit']) && ($N['x']['accounts'][0]['name'] ?? '') === 'esa' && ($N['x']['owner'] ?? true) === false && !str_contains($r['body'], 'ghostnode socialapi'), '„alle“: normales Konto sieht Reddit und X mit eigener Liste, ohne Server-Befehle');
    file_put_contents($tmp . '/sa.log', '');
    $r = req('/medien.php', $jb, ['act' => 'search', 'provider' => 'x', 'q' => '', 'rating' => 'nsfw', 'page' => 1]);
    t($r['code'] === 200 && str_contains($log(), 'web /v1/fxtwitter/feed/esa?') && !str_contains($log(), 'owner '), '„alle“: X über den normalen Schlüssel');
    t(!str_contains($r['body'], '321') && !str_contains(req('/medien.php', $jb)['body'], 'xBudget') && !array_key_exists('budget', $ns(req('/medien.php', $jb)['body'])['x'] ?? []), '„alle“: Tagesbudget der X-API nie für andere');
    $x = req('/medien.php', $jb, ['act' => 'x_save', 'accounts' => '[{"name":"esa"}]', 'block' => '', 'tags' => '#Fuchs', 'lang' => 'de']);
    file_put_contents($tmp . '/sa.log', '');
    $r = req('/medien.php', $jb, ['act' => 'search', 'provider' => 'x', 'q' => '#fuchs', 'rating' => 'nsfw', 'page' => 1]);
    t($x['code'] === 200 && $r['code'] === 200 && str_contains($log(), 'web /v1/x/search?type=hashtags&q=fuchs&limit=25&source=de&adult=1') && !str_contains($log(), 'owner '), '„alle“: Hashtags speichern und suchen über den normalen Schlüssel');
    $r = req('/medien.php', $jb, ['act' => 'saved_add', 'provider' => 'redgifs', 'q' => 'dance', 'name' => 'x']);
    t($r['code'] === 400, 'keine gespeicherte Suche für GhostSocial-API-Quellen');
    // Not-Aus: nichts mehr (Seite selbst zu)
    set_setting('discord_nsfw_off', '1');
    $r = req('/medien.php', $jb); $ra = req('/medien.php', $ja);
    t($r['code'] === 200 && $ra['code'] === 200 && !preg_match('/nsData|window\.NS|data-open|nlGrid|role="switch"|18\+|🔞/', $r['body'] . $ra['body']) && str_contains($r['body'], 'id="mdData"'), 'Not-Aus: Medien sofort SFW – ohne Schalter, ohne 18+-Element (für alle, auch die Besitzerin)');
    $x = req('/medien.php', $ja, ['act' => 'search', 'provider' => 'e621', 'q' => '', 'rating' => 'nsfw', 'page' => 1]);
    $x2 = req('/medien.php', $ja, ['act' => 'search', 'provider' => 'redgifs', 'q' => 'dance', 'rating' => 'nsfw', 'page' => 1]);
    t($x['code'] === 400 && !str_contains($x['body'], 'posts') && $x2['code'] === 400 && !str_contains($x2['body'], 'posts'), 'Not-Aus: keine 18+-Aktion');
    set_setting('discord_nsfw_off', '');
} finally {
    proc_terminate($proc); proc_close($proc); proc_terminate($pa); proc_close($pa);
    if (!getenv("NSP_KEEP")) rmrf($tmp); else echo "tmp: $tmp\n";
}
echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
