<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien (medien.php, Besitzerin 2026-12-07): Tore SFW/NSFW, SFW-Filter je Quelle, Gäste, Bild-Proxy, Favoriten-Trennung, Weiterleitung nsfw.php.
 * Startet die Webseite im eingebauten PHP-Server (127.0.0.1, freier Port); alle Bilder-Quellen sind Mocks ($GLOBALS['__net_http']
 * im Router, Antworten aus diesem Test) – kein Netz, keine echten Konten. NIE gegen die echte Datenbank laufen lassen.
 *   php tools/tests/medien_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/medien_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmd-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require $root . '/inc/modules/medien.php';
require_once $root . '/inc/modules/nsfwsocial.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
/** Einstellung frisch aus der Datenbank (setting() merkt sich Werte je Prozess; der Webserver schreibt nebenher) */
function dbset(string $k): string { $s = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $s->execute([$k]); $v = $s->fetchColumn(); $s->closeCursor(); return $v === false ? '' : (string)$v; }
$modeOf = fn(int $uid) => dbset('media_mode_' . $uid) === 'nsfw' ? 'nsfw' : 'sfw';
$tag = bin2hex(random_bytes(3));

// ---- Migration 13: media.browse für die Standardrolle und alle Rollen mit nsfw.browse
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 13 && isset(PERMISSIONS['media.browse']) && isset(ROLE_PERM_TITLES['media.browse']), 'Migration 13 + Recht media.browse (' . $engine . ')');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MDold' . $tag]); $old18 = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$old18, 'nsfw.browse']);
site_media_seed($db); site_media_seed($db);   // idempotent
$has = function (int $rid, string $p) use ($db) { $s = $db->prepare('SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission = ?'); $s->execute([$rid, $p]); return (int)$s->fetchColumn(); };
$mit = (int)$db->query("SELECT id FROM roles WHERE name = 'Mitglied' AND is_system = 0 ORDER BY id LIMIT 1")->fetchColumn();
t($has($old18, 'media.browse') === 1 && ($mit === 0 || $has($mit, 'media.browse') === 1), 'Migration 13: Rolle mit nsfw.browse und Standardrolle bekommen media.browse (genau einmal)');

// ---- Konten: A = 18+ (nsfw.browse + media.browse + Verified 18+), M = Mitglied (media.browse), X = ohne Rechte, U = 18+-Recht ohne Verified
$mk = function (array $perms) use ($db, $tag) { static $i = 0; $i++; $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MD' . $i . $tag]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]); return $r; };
$rA = $mk(['nsfw.browse', 'media.browse']); $rM = $mk(['media.browse']); $rX = $mk([]); $rU = $mk(['nsfw.browse', 'media.browse']);
$A = auth_create('mda' . $tag, 'Test-Passwort-123!', $rA, 'Anna');
$M = auth_create('mdm' . $tag, 'Test-Passwort-123!', $rM, 'Mia');
$X = auth_create('mdx' . $tag, 'Test-Passwort-123!', $rX, 'Xaver');
$U = auth_create('mdu' . $tag, 'Test-Passwort-123!', $rU, 'Uwe');
$va = 'usr_' . substr(md5('a' . $tag), 0, 8) . '-1111-2222-3333-444444444444';
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$A]);
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$A, $va, 'VRa', '', time()]);
nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$va, 'VRa', time(), time(), time(), time() + 86400]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
set_setting('discord_nsfw_off', '');
$verified = fn(bool $on) => nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = ? WHERE vrc_id = ?')->execute([$on ? 1 : 0, $va]);

// ---- Tor-Matrix (in-process): Recht × Verified × Panik × Alter × gespeicherter Modus → NSFW nur, wenn ALLES stimmt
$uA = user_load($A); $uM = user_load($M); $uU = user_load($U);
$cases = [];
foreach ([true, false] as $perm) foreach ([true, false] as $ver) foreach ([false, true] as $panic) foreach ([true, false] as $age) foreach (['nsfw', 'sfw'] as $stored) {
    $u = $perm ? $uA : $uM;
    $verified($ver); set_setting('discord_nsfw_off', $panic ? '1' : '');
    set_setting('nsfw_age_' . $u['id'], $age ? date('c') : ''); set_setting('media_mode_' . $u['id'], $stored);
    $g = medien_gate($u);
    $want = $perm && $ver && !$panic && $age && $stored === 'nsfw';
    $cases[] = ($g['mode'] === 'nsfw') === $want && $g['nsfw_ok'] === ($perm && $ver && !$panic);
}
t(!in_array(false, $cases, true) && count($cases) === 32, 'Tor-Matrix (32 Fälle): NSFW nur mit Recht + Verified 18+ + Panik aus + Altersbestätigung + Modus NSFW; Schalter nur mit den drei Toren');
$verified(true); set_setting('discord_nsfw_off', ''); set_setting('nsfw_age_' . $A, ''); set_setting('media_mode_' . $A, 'sfw');
set_setting('nsfw_age_' . $M, ''); set_setting('media_mode_' . $M, 'nsfw');
t(medien_gate(null)['mode'] === 'sfw' && !medien_gate(null)['nsfw_ok'] && !medien_gate(null)['member'], 'Gast: SFW, kein Schalter, keine Mitgliedsfunktionen');
t(medien_gate($uU)['nsfw_ok'] === false && medien_gate($uM)['mode'] === 'sfw', 'Recht ohne Verified 18+: kein Schalter; Mitglied mit gespeichertem „nsfw“ bleibt SFW');
set_setting('media_mode_' . $M, 'sfw');
t(medien_switch_html(medien_gate($uM)) === '' && medien_switch_html(medien_gate(null)) === '' && str_contains(medien_switch_html(medien_gate($uA)), 'role="switch"'), 'Schalter-HTML nur für Berechtigte');

// ---- SFW-Prüfung je Quelle (Mock-Antworten)
$IMG = 'https://static1.e926.net/data/';
$mock = [
    'e926.net/posts.json' => json_encode(['posts' => [
        ['id' => 1, 'rating' => 's', 'file' => ['url' => $IMG . '1.png', 'ext' => 'png'], 'preview' => ['url' => $IMG . 'p1.png'], 'sample' => ['url' => $IMG . 's1.png'], 'tags' => ['general' => ['fox']]],
        ['id' => 2, 'rating' => 'q', 'file' => ['url' => $IMG . '2.png', 'ext' => 'png'], 'tags' => ['general' => ['fox']]],
        ['id' => 3, 'rating' => 'e', 'file' => ['url' => $IMG . '3.png', 'ext' => 'png'], 'tags' => ['general' => ['fox']]],
        ['id' => 4, 'file' => ['url' => $IMG . '4.png', 'ext' => 'png'], 'tags' => ['general' => ['fox']]],
        ['id' => 5, 'rating' => 's', 'file' => ['url' => 'https://evil.example/5.png', 'ext' => 'png'], 'tags' => ['general' => ['fox']]],
        ['id' => 6, 'rating' => 's', 'file' => ['url' => $IMG . '6.png', 'ext' => 'png'], 'tags' => ['general' => ['fox', 'loli']]]]]),
    'danbooru.donmai.us/posts.json' => json_encode([
        ['id' => 11, 'rating' => 'g', 'file_url' => 'https://cdn.donmai.us/original/11.jpg', 'tag_string' => 'cat'],
        ['id' => 12, 'rating' => 's', 'file_url' => 'https://cdn.donmai.us/original/12.jpg', 'tag_string' => 'cat'],
        ['id' => 13, 'rating' => 'q', 'file_url' => 'https://cdn.donmai.us/original/13.jpg', 'tag_string' => 'cat'],
        ['id' => 14, 'rating' => 'e', 'file_url' => 'https://cdn.donmai.us/original/14.jpg', 'tag_string' => 'cat'],
        ['id' => 15, 'file_url' => 'https://cdn.donmai.us/original/15.jpg', 'tag_string' => 'cat']]),
    'konachan.net/post.json' => json_encode([
        ['id' => 21, 'rating' => 's', 'file_url' => 'https://konachan.net/image/21.jpg', 'tags' => 'sky'],
        ['id' => 22, 'rating' => 'q', 'file_url' => 'https://konachan.net/image/22.jpg', 'tags' => 'sky'],
        ['id' => 23, 'file_url' => 'https://konachan.net/image/23.jpg', 'tags' => 'sky']]),
    'api.waifu.im/search' => json_encode(['images' => [
        ['image_id' => 31, 'url' => 'https://cdn.waifu.im/31.jpg', 'is_nsfw' => false, 'tags' => [['name' => 'maid']]],
        ['image_id' => 32, 'url' => 'https://cdn.waifu.im/32.jpg', 'is_nsfw' => true, 'tags' => [['name' => 'maid']]],
        ['image_id' => 33, 'url' => 'https://cdn.waifu.im/33.jpg', 'tags' => [['name' => 'maid']]]]]),
    'api.waifu.pics/many/sfw/hug' => json_encode(['files' => ['https://i.waifu.pics/41.gif']]),
    'id.twitch.tv/oauth2/token' => json_encode(['access_token' => 'tok' . str_repeat('t', 20), 'expires_in' => 3600, 'token_type' => 'bearer']),
    'api.twitch.tv/helix/search/channels' => json_encode(['data' => array_map(fn($l) => ['broadcaster_login' => $l, 'is_live' => true], ['alpha', 'beta', 'gamma', 'delta', 'eps'])]),
    'api.twitch.tv/helix/streams' => json_encode(['data' => [
        ['user_login' => 'alpha', 'user_name' => 'Alpha', 'type' => 'live', 'is_mature' => false, 'title' => 'Pixel-Art', 'game_name' => 'Art', 'thumbnail_url' => 'https://static-cdn.jtvnw.net/previews-ttv/live_user_alpha-{width}x{height}.jpg'],
        ['user_login' => 'beta', 'type' => 'live', 'is_mature' => true, 'title' => 'x', 'thumbnail_url' => 'https://static-cdn.jtvnw.net/previews-ttv/live_user_beta-{width}x{height}.jpg'],
        ['user_login' => 'gamma', 'type' => 'live', 'title' => 'x', 'thumbnail_url' => 'https://static-cdn.jtvnw.net/previews-ttv/live_user_gamma-{width}x{height}.jpg'],
        ['user_login' => 'delta', 'type' => 'live', 'is_mature' => false, 'content_classification_labels' => ['SexualThemes'], 'title' => 'x', 'thumbnail_url' => 'https://static-cdn.jtvnw.net/previews-ttv/live_user_delta-{width}x{height}.jpg'],
        ['user_login' => 'eps', 'type' => '', 'is_mature' => false, 'title' => 'x', 'thumbnail_url' => 'https://static-cdn.jtvnw.net/previews-ttv/live_user_eps-{width}x{height}.jpg']]]),
    'e621.net/posts.json' => json_encode(['posts' => [['id' => 51, 'rating' => 'e', 'file' => ['url' => 'https://static1.e621.net/data/51.png', 'ext' => 'png'], 'tags' => ['general' => ['wolf']]]]]),
];
file_put_contents($tmp . '/mock.json', json_encode($mock));
file_put_contents($tmp . '/mock.php', '<?php $GLOBALS["__net_resolve"] = fn($h) => ["93.184.216.34"];'
    . ' $GLOBALS["__net_http"] = function ($m, $url, $ip, $hd, $b) { $d = ' . var_export($tmp, true) . '; file_put_contents($d . "/net.log", $url . "\n", FILE_APPEND);'
    . ' $mk = json_decode(file_get_contents($d . "/mock.json"), true); $hp = preg_replace("#^https://#", "", explode("?", $url)[0]);'
    . ' if (isset($mk[$hp])) return ["code" => 200, "headers" => ["content-type" => "application/json"], "body" => $mk[$hp], "error" => ""];'
    . ' if (preg_match("#\\.(png|jpg|gif)$#", $hp)) return ["code" => 200, "headers" => ["content-type" => "image/png"], "body" => base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=="), "error" => ""];'
    . ' return ["code" => 404, "headers" => [], "body" => "", "error" => ""]; };');
// GhostSocial API (YouTube) als Mock: Antworten je Pfad; Twitch-Zugang aus einer Wegwerf-Datei (Format wie /etc/ghostnode/twitch.env)
$TWS = 'S3cr3t' . str_repeat('x', 20); $TWI = 'Cl1ent' . str_repeat('y', 20);
file_put_contents($tmp . '/twitch.env', "GN_TWITCH_CLIENT_ID='$TWI'\nGN_TWITCH_CLIENT_SECRET='$TWS'\n");
file_put_contents($tmp . '/sa.env', "GN_SOCIALAPI_URL='http://127.0.0.1:9999'\nGN_SOCIALAPI_KEY='" . str_repeat('k', 48) . "'\n");
$yt = fn($id, $nsfw, $known, $thumb = null) => array_filter(['id' => $id, 'title' => 'Video ' . $id, 'author' => ['name' => 'Kanal'], 'nsfw' => $nsfw, 'platform' => ['nsfw_known' => $known, 'live' => 'none'],
    'media' => [['type' => 'video', 'url' => 'https://www.youtube.com/watch?v=' . $id, 'preview' => $thumb ?? 'https://i.ytimg.com/vi/' . $id . '/hq.jpg']]], fn($v) => $v !== null);
file_put_contents($tmp . '/sa.json', json_encode(['/v1/youtube/search' => ['ok' => true, 'items' => [$yt('aaaaaaaaaa1', false, true), $yt('bbbbbbbbbb2', true, true), $yt('ccccccccc03', false, false), $yt('ddddddddd04', null, true), $yt('eeeeeeeee05', false, true, 'https://evil.example/x.jpg')]],
    '/v1/youtube/feed/@kanal' => ['ok' => true, 'items' => [$yt('fffffffff06', false, true)]]]));
file_put_contents($tmp . '/mock.php', (string)file_get_contents($tmp . '/mock.php') . ' putenv("GN_TWITCH_ENV=' . $tmp . '/twitch.env"); putenv("GN_SOCIALAPI_ENV=' . $tmp . '/sa.env"); putenv("GN_SOCIALAPI_URL"); putenv("GN_SOCIALAPI_KEY"); putenv("GN_TWITCH_CLIENT_ID"); putenv("GN_TWITCH_CLIENT_SECRET");'
    . ' $GLOBALS["__sa_transport"] = function ($url, $h, $b) { $d = ' . var_export($tmp, true) . '; file_put_contents($d . "/sa.log", $url . "\n", FILE_APPEND); $m = json_decode(file_get_contents($d . "/sa.json"), true);'
    . ' $p = rawurldecode((string)parse_url($url, PHP_URL_PATH)); return isset($m[$p]) ? [200, json_encode($m[$p])] : [404, "{}"]; };');
require $tmp . '/mock.php';
require_once $root . '/inc/modules/socialapi.php'; sa_cfg(true);   // Zugang neu lesen (Wegwerf-Datei)
$ids = fn(array $r) => array_column($r['posts'], 'id');
$r = medien_sfw_search(0, 'e926', 'fox', 'new', 1, 40);
t($ids($r) === ['1'] && str_contains(urldecode((string)file_get_contents($tmp . '/net.log')), 'rating:s'), 'e926: nur rating s; q/e/ohne Bewertung/fremder Rechner/Sperr-Tag verworfen');
t(str_starts_with($r['posts'][0]['x_preview'], 'medien.php?img=') && str_contains($r['posts'][0]['x_preview'], '&m=sfw') && strlen($r['posts'][0]['sig']) === 32, 'SFW-Beiträge: SFW-signierte Proxy-Adressen + Server-Signatur');
@unlink($tmp . '/net.log');
$r = medien_sfw_search(0, 'danbooru', 'cat', 'new', 1, 40);
t($ids($r) === ['11'] && str_contains(urldecode((string)file_get_contents($tmp . '/net.log')), 'rating:g') && !str_contains(urldecode((string)file_get_contents($tmp . '/net.log')), 'rating:g,s'), 'Danbooru: Anfrage rating:g, nur „general“ – sensitive/q/e/ohne verworfen');
t($ids(medien_sfw_search(0, 'konachannet', 'sky', 'new', 1, 40)) === ['21'], 'Konachan.net: nur s');
t($ids(medien_sfw_search(0, 'waifuim', 'maid', 'new', 1, 40)) === ['31'], 'waifu.im: nur is_nsfw=false (true/fehlend verworfen)');
t(count(medien_sfw_search(0, 'waifupics', 'hug', 'new', 1, 40)['posts']) === 1, 'waifu.pics: sfw-Endpunkt');
$bad = 0; foreach (['rule34', 'yandere', 'konachan', 'e621', 'iwara', 'redgifs', 'pixiv'] as $p) { try { medien_sfw_search(0, $p, '', 'new', 1, 10); } catch (NsfwError $e) { $bad++; } }
t($bad === 7, 'NSFW-Quellen (Rule34, Yande.re, Konachan.com, e621, Iwara, RedGIFs, Pixiv) im SFW-Modus abgelehnt');
try { medien_sfw_search(0, 'waifupics', 'blowjob', 'new', 1, 10); $ok = false; } catch (NsfwError $e) { $ok = true; }
t($ok, 'waifu.pics: 18+-Kategorie im SFW-Modus abgelehnt');
t(nsfw_social_rr(['nsfw' => false, 'over_18' => false]) === 'sfw' && nsfw_social_rr(['over_18' => true]) === 'nsfw' && nsfw_social_rr(['nsfw' => false, 'platform' => ['subreddit_over18' => true]]) === 'nsfw'
  && nsfw_social_rr(['possibly_sensitive' => true]) === 'nsfw' && nsfw_social_rr([]) === '', 'Reddit/X: over_18/possibly_sensitive/18+-Subreddit ⇒ NSFW, fehlende Angabe ⇒ keine (= verwerfen)');
$rp = ['provider' => 'reddit', 'id' => 'abc', 'rating' => 's', 'rr' => 'sfw', 'tags' => ['aww'], 'url' => 'https://i.redd.it/a.jpg', 'sample' => 'https://i.redd.it/a.jpg', 'preview' => 'https://preview.redd.it/a.jpg', 'media' => []];
t(medien_sfw_ok($rp) && !medien_sfw_ok(['rr' => 'nsfw'] + $rp) && !medien_sfw_ok(['rr' => ''] + $rp) && !medien_sfw_ok(['rating' => 'e'] + $rp) && !medien_sfw_ok(['rg' => 'abc'] + $rp)
  && !medien_sfw_ok(['media' => [['t' => 'video', 'src' => 'https://media.redgifs.com/x.mp4']]] + $rp), 'Endprüfung: Kennzeichen, Bewertung, RedGIFs-Links und fremde Medien-Rechner werden verworfen');
$xp = ['provider' => 'x', 'id' => '12345', 'rating' => 's', 'rr' => nsfw_social_rr(['possibly_sensitive' => true]), 'tags' => [], 'url' => 'https://pbs.twimg.com/a.jpg', 'sample' => 'https://pbs.twimg.com/a.jpg', 'preview' => 'https://pbs.twimg.com/a.jpg'];
t(!medien_sfw_ok($xp) && medien_sfw_ok(['rr' => 'sfw'] + $xp), 'X: possibly_sensitive=true verworfen, false erlaubt');

// ---- Favoriten-Trennung (in-process)
set_setting('nsfw_favs_' . $A, json_encode([['key' => 'e621:51', 'provider' => 'e621', 'id' => '51', 'url' => 'https://static1.e621.net/data/51.png', 'sample' => 'https://static1.e621.net/data/51.png', 'preview' => 'https://static1.e621.net/data/51.png', 'rating' => 'e', 'tags' => ['wolf']],
    ['key' => 'e926:9', 'provider' => 'e926', 'id' => '9', 'url' => $IMG . '9.png', 'sample' => $IMG . '9.png', 'preview' => $IMG . '9.png', 'rating' => 's', 'rr' => 's', 'tags' => ['fox']]]));   // Bestand ohne Modus = NSFW
set_setting('nsfw_saved_' . $A, json_encode([['id' => 'old1', 'name' => 'alt', 'provider' => 'e621', 'q' => 'wolf', 'rating' => 'nsfw', 'order' => 'new']]));
t(medien_sfw_favs($A) === [] && medien_sfw_saved($A) === [], 'Bestand (ohne Modus) zählt als NSFW: im SFW-Modus nie angezeigt/gezählt');
$sp = medien_sfw_search($A, 'e926', 'fox', 'new', 1, 40)['posts'][0];
$p = medien_sfw_post_from_input(json_encode($sp));
medien_sfw_fav_toggle($A, $p);
t(count(medien_sfw_favs($A)) === 1 && count(nsfw_favs($A)) === 3 && medien_sfw_favs($A)[0]['mode'] === 'sfw', 'SFW-Favorit gespeichert (Modus sfw), NSFW-Bestand bleibt unberührt');
try { medien_sfw_post_from_input(json_encode(['url' => 'https://static1.e621.net/data/51.png', 'rating' => 'e'] + $sp)); $ok = false; } catch (NsfwError $e) { $ok = true; }
try { medien_sfw_post_from_input(json_encode(['provider' => 'e621', 'rr' => 's', 'sig' => 'x'] + $sp)); $ok2 = false; } catch (NsfwError $e) { $ok2 = true; }
t($ok && $ok2, 'gefälschter Beitrag (geänderte Adresse/Bewertung, falsche Signatur) als SFW-Favorit abgelehnt');
medien_sfw_saved_add($A, 'e926', 'fox', 'Füchse', 'new');
t(count(medien_sfw_saved($A)) === 1 && count(nsfw_saved($A)) === 2, 'gespeicherte Suchen: SFW getrennt vom NSFW-Bestand');
try { medien_sfw_saved_add($A, 'rule34', 'x', 'x', 'new'); $ok = false; } catch (NsfwError $e) { $ok = true; }
t($ok, 'gespeicherte Suche mit NSFW-Quelle im SFW-Modus abgelehnt');

// ---- Video-Quellen YouTube/Twitch (US-Anbieter): Vorgabe aus, SFW-Filter, Schlüssel nie in der Ausgabe
t(!medien_video_on('youtube') && !medien_video_on('twitch') && !isset(medien_sfw_sources($A)['youtube']) && str_contains(medien_csp('sfw'), "frame-src 'none'"), 'YouTube/Twitch: Vorgabe AUS (keine Quelle, CSP ohne Rahmen)');
set_setting('media_youtube_on', '1'); set_setting('media_twitch_on', '1');
t(medien_video_on('youtube') && medien_video_on('twitch') && str_contains(medien_csp('sfw'), 'frame-src https://www.youtube-nocookie.com https://player.twitch.tv') && !str_contains(medien_csp('sfw'), 'i.ytimg.com'), 'eingeschaltet: Quelle da, frame-src genau YouTube-nocookie + Twitch-Player, Vorschau-Rechner nicht im img-src (nur Proxy)');
$r = medien_sfw_search($A, 'twitch', 'kunst', 'new', 1, 40);
t(array_column($r['posts'], 'id') === ['alpha'] && $r['posts'][0]['v_preview'] === $r['posts'][0]['x_preview'] && str_starts_with($r['posts'][0]['x_preview'], 'medien.php?img='), 'Twitch: nur is_mature=false + live + ohne 18+-Kennzeichen (is_mature fehlt/true, SexualThemes, offline verworfen); Vorschau nur über den Proxy');
$net = (string)@file_get_contents($tmp . '/net.log');
t(str_contains($net, 'api.twitch.tv/helix/streams?user_login=alpha&user_login=beta') && !str_contains(json_encode($r), $TWS) && !str_contains(json_encode($r), $TWI) && !str_contains(json_encode($r), 'tok' . str_repeat('t', 20)), 'Twitch: Streams je Name abgefragt; Client-ID/-Secret/Token nie in der Antwort');
t(!str_contains((string)@file_get_contents(DATA_DIR . '/medien/twitch_token.bin'), 'tok' . str_repeat('t', 20)), 'Twitch: App-Token nur verschlüsselt abgelegt');
$r = medien_sfw_search($A, 'youtube', 'katzen', 'new', 1, 40);
t(array_column($r['posts'], 'id') === ['aaaaaaaaaa1'] && $r['hidden'] === 0 && str_contains((string)file_get_contents($tmp . '/sa.log'), '/v1/youtube/search?q=katzen'), 'YouTube: nur Videos ohne Altersbeschränkung mit bekannter Angabe (ytAgeRestricted/unbekannt/fehlend/fremdes Vorschaubild verworfen)');
t(array_column(medien_sfw_search(0, 'youtube', '@kanal', 'new', 1, 40)['posts'], 'id') === ['fffffffff06'], 'YouTube: Kanal-Liste (@kanal) auch für Gäste');
try { medien_sfw_search(0, 'youtube', 'katzen', 'new', 1, 40); $ok = false; } catch (NsfwError $e) { $ok = true; }
t($ok, 'YouTube: freie Suche (Tageskontingent) nur angemeldet');
$vy = medien_sfw_search($A, 'youtube', 'katzen', 'new', 1, 40)['posts'][0];
$vp = medien_sfw_post_from_input(json_encode($vy));
try { medien_sfw_post_from_input(json_encode(['id' => 'bbbbbbbbbb2'] + $vy)); $ok = false; } catch (NsfwError $e) { $ok = true; }
t($vp['provider'] === 'youtube' && $vp['mode'] === 'sfw' && $ok, 'YouTube-Favorit: nur mit Server-Signatur (geänderte ID abgelehnt)');
$th = 'https://i.ytimg.com/vi/aaaaaaaaaa1/hq.jpg';
t(medien_sfw_host_ok('i.ytimg.com') && medien_sfw_host_ok('static-cdn.jtvnw.net'), 'Bild-Proxy: Vorschau-Rechner nur bei eingeschalteter Quelle');
set_setting('media_youtube_on', '0');
t(!medien_sfw_host_ok('i.ytimg.com') && !medien_sfw_ok($vp), 'YouTube aus: Vorschau-Rechner und Favoriten sofort gesperrt');
set_setting('media_youtube_on', '1');
try { medien_video_list_parse('youtube', 'https://evil.example'); $ok = false; } catch (NsfwError $e) { $ok = true; }
t($ok && medien_video_list_parse('twitch', '@Alpha beta') === ['alpha', 'beta'], 'empfohlene Listen werden geprüft');

// ---- CSP
$c = medien_csp('sfw');
t(str_contains($c, "img-src 'self' data: blob: https://e926.net") && str_contains($c, 'media-src') && !str_contains($c, 'rule34') && !str_contains($c, 'redgifs') && !str_contains($c, 'iwara') && !str_contains($c, 'https:;') && !preg_match('/src[^;]* https: /', $c), 'CSP im SFW-Modus: nur SFW-Rechner');
t(str_contains(medien_csp('nsfw'), 'rule34.xxx'), 'CSP im NSFW-Modus wie bisher');

// ---- Webseite (eingebauter Server)
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export($tmp . '/superusers', true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' require ' . var_export($tmp . '/mock.php', true) . ';'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (!in_array($u, ["/medien.php", "/nsfw.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1);');
touch($tmp . '/superusers');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, bool $origin = true): array {
    global $port;
    $hdr = $origin ? ['Origin: http://127.0.0.1:' . $port] : [];
    $hdr[] = 'Accept: application/json, text/html';
    if ($post !== null) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '']);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (int $u) use ($tmp) { $jar = $tmp . '/jar_' . $u; req('/__testlogin/' . $u, $jar); return $jar; };
$data = fn(string $b) => preg_match('#<script type="application/json" id="mdData">(.*?)</script>#s', $b, $m) ? (array)json_decode($m[1], true) : [];
/** kein 18+-Wort/-Element im HTML (für Gäste und Nicht-Berechtigte) */
$clean = fn(string $b) => !preg_match('/nsfw|18\+|🔞|explizit|erwachsen|adult|rule34|redgifs|iwara|role="switch"|nsData/i', $b);
try {
    $jA = $login($A); $jM = $login($M); $jX = $login($X); $jU = $login($U);
    // Gast
    $r = req('/medien.php'); $D = $data($r['body']);
    t($r['code'] === 200 && isset($D['sources']['e926']) && !isset($D['sources']['rule34']) && $D['guest'] === true && $D['member'] === false, 'Gast: Seite erreichbar, nur SFW-Quellen');
    t($clean($r['body']), 'Gast: kein 18+-Wort/-Element im HTML');
    // Bilder der Quellen: Gäste sehen nur die Motive ihrer SFW-Quellen
    $nurNsfw = array_values(array_diff(QUELLBILD_MOTIVE, array_map('quellbild_name', array_keys(MEDIEN_SFW_SOURCES + MEDIEN_VIDEO_SOURCES))));
    t(!array_filter($D['sources'], fn($s) => !preg_match('#^assets/img/pages/q-[a-z]+\.svg\?v=\d+$#', (string)($s['img'] ?? ''))) && str_contains($r['body'], 'pages/q-wappen.svg')
        && !array_filter($nurNsfw, fn($m) => str_contains($r['body'], $m)), 'Gast: jede Quelle mit eigenem Bild, kein Motiv einer 18+-Quelle im HTML');
    t(str_contains($r['body'], '<meta name="robots" content="index, follow">') && str_contains(req('/medien.php?modus=sfw')['body'], 'noindex'), 'SEO: Startansicht für Gäste indexierbar, sonst noindex');
    t(!str_contains($r['body'], 'data-tab="favs"') && !str_contains($r['body'], 'id="mdSave"'), 'Gast: keine Favoriten/gespeicherten Suchen');
    preg_match('/^Content-Security-Policy: (.*)$/mi', $r['head'], $m); $csp = trim($m[1] ?? '');
    t(str_contains($csp, 'img-src') && !str_contains($csp, 'rule34') && str_contains($csp, "frame-ancestors 'self'"), 'Gast: CSP nur mit SFW-Rechnern');
    $x = req('/medien.php', '', ['act' => 'search', 'provider' => 'e926', 'q' => 'fox']); $j = json_decode($x['body'], true);
    t($x['code'] === 200 && array_column($j['posts'] ?? [], 'id') === ['1'], 'Gast: SFW-Suche geht (gefiltert)');
    $x = req('/medien.php', '', ['act' => 'search', 'provider' => 'e926', 'q' => 'fox'], false);
    t($x['code'] === 403, 'Gast: Suche ohne eigene Herkunft abgelehnt');
    $x = req('/medien.php', '', ['act' => 'search', 'provider' => 'rule34', 'q' => '']);
    t($x['code'] === 400 && !str_contains($x['body'], '"posts"'), 'Gast: NSFW-Quelle abgelehnt');
    foreach (['favs', 'fav_toggle', 'saved', 'saved_add', 'mode_set', 'age_ok'] as $a) { $x = req('/medien.php', '', ['act' => $a, 'mode' => 'nsfw', 'confirm' => 1]); if ($x['code'] !== 401) break; }
    t($x['code'] === 401 && str_contains($x['body'], 'anmelden'), 'Gast: Favoriten/Gespeichert/Modus ohne Anmeldung → 401');
    $img = $IMG . '1.png';
    $x = req('/medien.php?img=' . rawurlencode($img) . '&s=' . nsfw_proxy_sig($img, true) . '&m=sfw');
    t($x['code'] === 200 && str_contains($x['head'], 'image/png'), 'Bild-Proxy: SFW-signiertes Bild von SFW-Rechner für Gäste');
    $e = 'https://static1.e621.net/data/51.png';
    t(req('/medien.php?img=' . rawurlencode($e) . '&s=' . nsfw_proxy_sig($e))['code'] === 403, 'Bild-Proxy: 18+-Signatur im SFW-Modus abgelehnt');
    $ev = 'https://evil.example/x.png';
    t(req('/medien.php?img=' . rawurlencode($ev) . '&s=' . nsfw_proxy_sig($ev, true) . '&m=sfw')['code'] === 403 && req('/medien.php?img=' . rawurlencode($img) . '&s=abc&m=sfw')['code'] === 403
      && req('/medien.php?img=' . rawurlencode('https://rule34.xxx/a.png') . '&s=' . nsfw_proxy_sig('https://rule34.xxx/a.png', true))['code'] === 403, 'Bild-Proxy: fremde Rechner, unsignierte Adressen und NSFW-Rechner abgelehnt');
    // nsfw.php leitet weiter
    $x = req('/nsfw.php');
    t($x['code'] === 403 && str_contains($x['body'], 'Ab hier 18+') && !preg_match('/<img|<video|<script|e621|NSFW-/i', $x['body']), 'nsfw.php (Gast) → Seite „403 · 18+“ ohne Inhalt');
    set_setting('discord_nsfw_off', '1'); $x = req('/nsfw.php'); $r = req('/medien.php?modus=nsfw'); set_setting('discord_nsfw_off', '');
    t($x['code'] === 302 && preg_match('/^Location: medien\.php\r?$/mi', $x['head']) && $r['code'] === 200 && $clean($r['body']), 'Not-Aus: nsfw.php (Gast) → medien.php (SFW), ?modus=nsfw bleibt SFW, kein 18+-Wort');
    $x = req('/nsfw.php?img=' . rawurlencode($img) . '&s=abc');
    t($x['code'] === 307 && preg_match('/^Location: medien\.php\?img=/mi', $x['head']), 'nsfw.php?img=… → 307 nach medien.php (Signatur prüft dort)');
    // Angemeldete ohne Tore
    foreach ([[$jM, 'Mitglied'], [$jX, 'ohne Rechte'], [$jU, '18+-Recht ohne Verified']] as [$jar, $who]) {
        $r = req('/medien.php?modus=nsfw', $jar);
        t($r['code'] === 403 && str_contains($r['body'], 'Ab hier 18+') && !preg_match('/<img|<video|e621|NSFW-/i', $r['body']), $who . ': ?modus=nsfw → Seite „403 · 18+“ ohne Inhalt');
        $r = req('/medien.php', $jar);
        t($r['code'] === 200 && $clean($r['body']) && isset($data($r['body'])['sources']['e926']), $who . ': Medien-Seite bleibt SFW, kein 18+-Wort/-Element');
        $x = req('/medien.php', $jar, ['act' => 'mode_set', 'mode' => 'nsfw', 'confirm' => 1]);
        t($x['code'] === 400 && !str_contains($x['body'], '18') && $modeOf($jar === $jM ? $M : ($jar === $jX ? $X : $U)) === 'sfw', $who . ': Wechsel zu NSFW abgelehnt (ohne Hinweis)');
        t(req('/nsfw.php', $jar)['code'] === 403, $who . ': nsfw.php → Seite „403 · 18+“');
    }
    $r = req('/medien.php', $jM); $D = $data($r['body']);
    t($D['member'] === true && str_contains($r['body'], 'data-tab="favs"'), 'Mitglied (media.browse): Favoriten und gespeicherte Suchen');
    t(req('/medien.php', $jX, ['act' => 'favs'])['code'] === 400, 'ohne media.browse: Favoriten-API abgelehnt');
    $x = req('/medien.php', $jM, ['act' => 'search', 'provider' => 'e926', 'q' => 'fox']); $p1 = json_decode($x['body'], true)['posts'][0] ?? [];
    $x = req('/medien.php', $jM, ['act' => 'fav_toggle', 'post' => json_encode($p1)]);
    t($x['code'] === 200 && json_decode($x['body'], true)['fav'] === true && count(json_decode(req('/medien.php', $jM, ['act' => 'favs'])['body'], true)['posts']) === 1, 'Mitglied: SFW-Favorit speichern und lesen');
    $x = req('/medien.php', $jM, ['act' => 'fav_toggle', 'post' => json_encode(['url' => $e, 'sample' => $e, 'preview' => $e] + $p1)]);
    t($x['code'] === 400, 'Mitglied: gefälschter Favorit (fremde Adresse) abgelehnt');
    // 18+-Konto: Schalter, Altersbestätigung, NSFW-Modus, Panik
    $r = req('/medien.php', $jA);
    t(str_contains($r['body'], 'role="switch"') && str_contains($r['body'], 'aria-checked="false"') && !str_contains($r['body'], 'nsData'), '18+-Konto: Schalter sichtbar, Start im SFW-Modus (Standard)');
    $r = req('/medien.php?modus=nsfw', $jA);
    t(str_contains($r['body'], 'id="ageForm"') && $modeOf($A) === 'sfw', 'erster Wechsel zu NSFW verlangt die Altersbestätigung');
    $x = req('/medien.php', $jA, ['act' => 'mode_set', 'mode' => 'nsfw']);
    t($x['code'] === 400 && $modeOf($A) === 'sfw', 'ohne Häkchen kein Wechsel');
    $x = req('/medien.php', $jA, ['act' => 'mode_set', 'mode' => 'nsfw', 'confirm' => 1]);
    t($x['code'] === 200 && $modeOf($A) === 'nsfw' && dbset('nsfw_age_' . $A) !== '', 'mit Bestätigung: Modus NSFW gespeichert' . ($x['code'] !== 200 ? ' – ' . $x['code'] . ' ' . substr($x['body'], 0, 300) : ''));
    $r = req('/medien.php', $jA);
    preg_match('/^Content-Security-Policy: (.*)$/mi', $r['head'], $m);
    t(str_contains($r['body'], 'id="nsData"') && str_contains($r['body'], 'aria-checked="true"') && str_contains($m[1] ?? '', 'rule34.xxx') && !str_contains($r['body'], '<script>window.NS'), 'NSFW-Modus: Galerie (Daten ohne Inline-Skript), CSP wie bisher');
    preg_match('#<script type="application/json" id="nsData">(.*?)</script>#s', $r['body'], $m); $prov = (array)(json_decode($m[1] ?? '', true)['providers'] ?? []);
    $soll = []; foreach (array_keys($prov) as $id) $soll[$id] = quellbild_url($id);
    t($prov && array_map(fn($p) => (string)($p['img'] ?? ''), $prov) === $soll && !in_array('medien', array_map('quellbild_name', array_keys($prov)), true)
        && substr_count($r['body'], 'data-bild-auswahl') >= 2 && str_contains($r['body'], 'assets/js/bild-auswahl.js') && str_contains($r['body'], 'pages/q-raster.svg'), 'NSFW-Modus: jede Quelle mit eigenem Bild, Auswahlfeld eingebunden');
    $x = req('/medien.php', $jA, ['act' => 'search', 'provider' => 'e621', 'q' => 'wolf', 'rating' => 'nsfw']); $j = json_decode($x['body'], true);
    t($x['code'] === 200 && ($j['posts'][0]['id'] ?? '') === '51', 'NSFW-Modus: NSFW-Quelle erlaubt');
    $x = req('/medien.php?img=' . rawurlencode($e) . '&s=' . nsfw_proxy_sig($e), $jA);
    t($x['code'] === 200, 'NSFW-Modus: 18+-Bild-Proxy erlaubt');
    $x = req('/nsfw.php', $jA);
    t($x['code'] === 302 && preg_match('/^Location: medien\.php\?modus=nsfw\r?$/mi', $x['head']), 'nsfw.php (alle Tore) → medien.php?modus=nsfw');
    $fav = json_decode(req('/medien.php', $jA, ['act' => 'favs'])['body'], true);
    t(count($fav['posts'] ?? []) === 3, 'NSFW-Modus: alle Favoriten (Bestand + SFW)');
    // Panik: sofort SFW, Schalter weg, NSFW-Aktionen/Proxy abgelehnt
    set_setting('discord_nsfw_off', '1');
    $r = req('/medien.php', $jA);
    t($r['code'] === 200 && $clean($r['body']) && $modeOf($A) === 'nsfw', 'Panik: Seite sofort SFW ohne Schalter und ohne 18+-Element (gespeicherter Modus ignoriert)');
    $x = req('/medien.php', $jA, ['act' => 'search', 'provider' => 'e621', 'q' => 'wolf', 'rating' => 'nsfw']);
    t($x['code'] === 400 && !str_contains($x['body'], '"posts"'), 'Panik: NSFW-Suche abgelehnt');
    t(req('/medien.php?img=' . rawurlencode($e) . '&s=' . nsfw_proxy_sig($e), $jA)['code'] === 403, 'Panik: 18+-Bild-Proxy abgelehnt');
    $fav = json_decode(req('/medien.php', $jA, ['act' => 'favs'])['body'], true);
    t(count($fav['posts'] ?? []) === 1 && ($fav['posts'][0]['provider'] ?? '') === 'e926', 'Panik: nur SFW-Favoriten, NSFW-Bestand weder angezeigt noch gezählt');
    t(req('/medien.php', $jA, ['act' => 'mode_set', 'mode' => 'nsfw', 'confirm' => 1])['code'] === 400 && !preg_match('/modus=nsfw/', req('/nsfw.php', $jA)['head']), 'Panik: kein Wechsel zu NSFW, nsfw.php → SFW');
    set_setting('discord_nsfw_off', '');
    $verified(false);
    t($clean(req('/medien.php', $jA)['body']), 'Verified 18+ weg: sofort SFW ohne Schalter');
    $verified(true);
    // YouTube/Twitch auf der Seite: Zwei-Klick (kein Rahmen, kein Fremd-Rechner im ersten HTML), Kennzeichnung US-Anbieter, Schlüssel nie im HTML
    $r = req('/medien.php'); $D = $data($r['body']);
    t(isset($D['sources']['youtube'], $D['sources']['twitch']) && str_contains($D['sources']['youtube']['hint'], 'US-Anbieter') && !preg_match('/<iframe|youtube-nocookie|player\.twitch|ytimg|jtvnw|googleapis/i', $r['body'])
      && !str_contains($r['body'], $TWS) && !str_contains($r['body'], $TWI), 'Video-Quellen: Kennzeichnung „US-Anbieter“, kein Rahmen/Fremd-Rechner und kein Schlüssel im ersten HTML');
    preg_match('/^Content-Security-Policy: (.*)$/mi', $r['head'], $m);
    t(str_contains($m[1] ?? '', 'frame-src https://www.youtube-nocookie.com https://player.twitch.tv'), 'CSP: frame-src nur für die eingeschalteten Quellen');
    $x = req('/medien.php', '', ['act' => 'search', 'provider' => 'twitch', 'q' => 'kunst']); $j = json_decode($x['body'], true);
    t($x['code'] === 200 && array_column($j['posts'] ?? [], 'id') === ['alpha'] && !str_contains($x['body'], $TWS) && !array_filter(array_map(fn($k) => !str_starts_with((string)($j['posts'][0]['v_' . $k] ?? ''), 'medien.php?img='), ['preview', 'sample', 'url'])), 'Gast: Twitch-Suche gefiltert, Vorschau nur über den Proxy, Schlüssel nie in der Antwort');
    $tv = 'https://static-cdn.jtvnw.net/previews-ttv/live_user_alpha-640x360.jpg';
    t(req('/medien.php?img=' . rawurlencode($tv) . '&s=' . nsfw_proxy_sig($tv, true) . '&m=sfw')['code'] === 200, 'Bild-Proxy: Twitch-Vorschau (SFW-signiert) geht');
    t(req('/medien.php', $jM, ['act' => 'video_cfg', 'youtube_on' => 1])['code'] === 400 && dbset('media_twitch_on') === '1', 'Video-Schalter nur mit Recht „System“');
    // Rate-Limit für Gäste (30 Suchen je Minute)
    $codes = [];
    for ($i = 0; $i < 32; $i++) $codes[] = req('/medien.php', '', ['act' => 'search', 'provider' => 'e926', 'q' => 'fox'])['code'];
    t(in_array(429, $codes, true), 'Rate-Limit: Gäste werden nach zu vielen Suchen gebremst (429)');
} finally {
    proc_terminate($proc); proc_close($proc);
    if (!getenv('MD_KEEP')) rmrf($tmp); else echo "tmp: $tmp\n";
}
echo ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
