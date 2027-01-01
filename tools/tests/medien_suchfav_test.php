<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien: favorisierte Suchen und Suchbegriffe (inc/modules/medien_sfav.php): Rechte, CSRF, Trennung SFW/NSFW, entzogene Quelle, Grenzen,
 * gesperrte Begriffe, private Quellen, nie in Automatik/Bot, Kontolöschung/Export, lesbare Namen gespeicherter Suchen.
 * Wegwerf-Datenbank, eingebauter PHP-Server, kein Netz, keine Konten. NIE gegen die echte Datenbank laufen lassen.
 *   php tools/tests/medien_suchfav_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsf-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require $root . '/inc/modules/medien.php';
require $root . '/inc/modules/konto_loeschen.php';
require $root . '/inc/modules/adult94.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function setting_cache_reset_test(): void { $s = &setting_cache(); $s = null; }
function dbset(string $k): string { $s = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $s->execute([$k]); $v = $s->fetchColumn(); $s->closeCursor(); return $v === false ? '' : (string)$v; }
$db = site_db();
$tag = bin2hex(random_bytes(3));

// ---------- Konten: O = Besitzerin, A = 18+ (ohne Besitzerin-Quellen), M = Mitglied, X = ohne Rechte
$mk = function (array $perms) use ($db, $tag) { static $i = 0; $i++; $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['SF' . $i . $tag]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]); return $r; };
$O = auth_owner_id() ?: auth_create('sfo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$A = auth_create('sfa' . $tag, 'Test-Passwort-123!', $mk(['nsfw.browse', 'media.browse']), 'Anna');
$M = auth_create('sfm' . $tag, 'Test-Passwort-123!', $mk(['media.browse']), 'Mia');
$X = auth_create('sfx' . $tag, 'Test-Passwort-123!', $mk([]), 'Xaver');
$verify = function (int $uid) {
    $v = 'usr_' . substr(md5('v' . $uid), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $v, 'V', '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$v]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'V', ?, ?, '18+', ?, ?, 1, 0)")->execute([$v, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$v]);
    set_setting('nsfw_age_' . $uid, date('c'));
};
$verify($O); $verify($A);
// Video-Quelle „eingerichtet“ (Wegwerf-Zugang, kein Netz)
file_put_contents($tmp . '/sa.env', "GN_SOCIALAPI_URL='http://127.0.0.1:9999'\nGN_SOCIALAPI_KEY='" . str_repeat('k', 48) . "'\n");
putenv('GN_SOCIALAPI_ENV=' . $tmp . '/sa.env'); putenv('GN_SOCIALAPI_URL'); putenv('GN_SOCIALAPI_KEY');
set_setting('discord_nsfw_off', ''); set_setting('media_youtube_on', '1'); set_setting('nsfw_iwara_erlaubt', '1');

// ---------- lesbare Namen gespeicherter Suchen (alter, mitten im Begriff abgeschnittener Eintrag)
$lang = 'loona_(helluva_boss) queen_bee-lzebub_(helluva_boss) vortex_(helluva_boss)';
$alt = mb_substr($lang, 0, 60);
t(str_ends_with($alt, 'vortex_') && msf_name_auto($alt, $lang) && msf_label(['name' => $alt, 'q' => $lang]) !== $alt, 'alter abgeschnittener Name gilt als automatisch');
t(msf_name_auto('', $lang) && msf_name_auto(mb_strtoupper($lang), $lang) && msf_name_auto('Rule34', '', 'Rule34') && !msf_name_auto('Meine Füchse', $lang) && !msf_name_auto('loona', $lang), 'eigene Namen bleiben eigene Namen');
$cut = msf_cut($lang);
t(mb_strlen($cut) <= 60 && $cut === 'loona_(helluva_boss) queen_bee-lzebub_(helluva_boss)' && msf_name('', $lang, $lang) === $cut && msf_name($lang, $lang, $lang) === $cut && msf_name('Mein Name', $lang, $lang) === 'Mein Name', 'neue Namen an der Begriffsgrenze gekürzt');
t(msf_label(['name' => $alt, 'q' => 'fox_girl solo']) !== 'fox_girl solo' && msf_label(['name' => '', 'q' => 'red_fox solo']) === 'red fox solo' && msf_label(['name' => '', 'q' => '']) === 'neueste', 'Beschriftung ohne Unterstriche');

// ---------- feste Sperrlisten
$gesperrt = ['loli', 'l0li', 'shota', 'teen', '#teen', '#SchulMädchen', 'child', '@lolicon', 'cute_loli', 'r/loli', 'kindergarten', 'fox loli', 'little girl'];
t(!array_filter($gesperrt, fn($x) => !msf_blocked($x)), 'gesperrte Begriffe erkannt: ' . implode(', ', array_filter($gesperrt, fn($x) => !msf_blocked($x))));
t(!msf_blocked('fox solo -feral') && !msf_blocked('') && !msf_blocked('@name.bsky.social #furryart'), 'harmlose Suchen gehen');

// ---------- Webserver
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export($tmp . '/superusers', true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' putenv("GN_SOCIALAPI_ENV=' . $tmp . '/sa.env"); putenv("GN_SOCIALAPI_URL"); putenv("GN_SOCIALAPI_KEY");'
    . ' $GLOBALS["__net_http"] = fn() => ["code" => 404, "headers" => [], "body" => "", "error" => ""];'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if ($u !== "/medien.php") { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1);');
file_put_contents($tmp . '/superusers', user_load($O)['username'] . "\n");
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '5']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, bool $csrf = true): array {
    global $port;
    $hdr = ['Origin: http://127.0.0.1:' . $port, 'Accept: application/json, text/html'];
    if ($post !== null && $csrf) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '']);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $r, 'j' => (array)json_decode($r, true)];
}
$login = function (int $u) use ($tmp) { $jar = $tmp . '/jar_' . $u; req('/__testlogin/' . $u, $jar); return $jar; };
$data = fn(string $b, string $id) => preg_match('#<script type="application/json" id="' . $id . '">(.*?)</script>#s', $b, $m) ? (array)json_decode($m[1], true) : [];
$post = fn(string $jar, string $act, array $f = []) => req('/medien.php', $jar, ['act' => $act] + $f);
$search = fn(string $jar, string $p, string $q = '', array $f = []) => $post($jar, 'sfav_toggle', ['provider' => $p, 'q' => $q, 'order' => 'new'] + $f);
$qs = fn(array $r) => array_column($r['j']['sfav']['s'] ?? [], 'q');
$ts = fn(array $r) => array_column($r['j']['sfav']['t'] ?? [], 'term');
try {
    $jO = $login($O); $jA = $login($A); $jM = $login($M); $jX = $login($X);

    // Rechte und CSRF
    $r = req('/medien.php', '', ['act' => 'sfav_toggle', 'provider' => 'e926']);
    t($r['code'] === 401, 'Gast: nicht möglich (' . $r['code'] . ')');
    $g = req('/medien.php'); $D = $data($g['body'], 'mdData');
    t(!isset($D['sfav']) && !str_contains($g['body'], 'data-sfentry'), 'Gast: keine Favoriten-Daten (kein Stern)');
    $r = $search($jX, 'e926', 'fox');
    t($r['code'] === 400 && !isset($r['j']['sfav']) && !isset($data(req('/medien.php', $jX)['body'], 'mdData')['sfav']), 'ohne Recht „Medien“: abgelehnt, keine Daten');
    $r = req('/medien.php', $jM, ['act' => 'sfav_toggle', 'provider' => 'e926', 'q' => 'fox'], false);
    t($r['code'] === 403 && dbset('nsfw_sfav_' . $M) === '', 'ohne CSRF-Zeichen abgelehnt, nichts gespeichert');

    // Merken und Entfernen (SFW)
    $r = $search($jM, 'e926', '  Fox   SOLO ');
    t($r['code'] === 200 && $qs($r) === ['fox solo'] && in_array('e926', $r['j']['sfav']['ok'], true), 'Suche gemerkt (normalisiert)');
    t($qs($search($jM, 'e926', 'fox, solo')) === [], 'nochmal klicken entfernt (gleiche Suche in anderer Schreibweise)');
    $r = $search($jM, 'e926', '');
    t($qs($r) === [''], 'leere Suche („neueste“) ist erlaubt');
    $search($jM, 'youtube', 'Katzen Video');
    $r = $search($jM, 'e926', 'wolf');
    t($qs($r) === ['', 'Katzen Video', 'wolf'], 'Reihenfolge; Video-Quelle behält ihre Schreibweise');
    $id = $r['j']['sfav']['s'][2]['id'];
    t($qs($post($jM, 'sfav_move', ['typ' => 's', 'id' => $id, 'dir' => -1])) === ['', 'wolf', 'Katzen Video'], 'umordnen');
    t($qs($post($jM, 'sfav_delete', ['typ' => 's', 'id' => $id])) === ['', 'Katzen Video'], 'entfernen');
    $r = $post($jM, 'sfav_term', ['term' => 'Red Fox']);
    t($ts($r) === ['red_fox'] && $ts($post($jM, 'sfav_term', ['term' => 'solo'])) === ['red_fox', 'solo'], 'Begriffe gemerkt');
    t($ts($post($jM, 'sfav_term', ['term' => 'red_fox'])) === ['solo'], 'Begriff nochmal → entfernt');

    // private / fremde Quellen
    foreach (['eigen', 'tg', 'strip', 'rule34', 'e621', 'quatsch'] as $p) { $r = $search($jM, $p, 'fox'); if ($r['code'] !== 400 || ($r['j']['error'] ?? '') !== 'Unbekannte Quelle.') t(false, 'SFW: Quelle ' . $p . ' nicht abgelehnt'); }
    t(true, 'SFW: private und 18+-Quellen wie unbekannte abgelehnt');

    // gesperrt
    foreach (['loli', 'l0li', '#teen'] as $x) { $r = $post($jM, 'sfav_term', ['term' => $x]); if ($r['code'] !== 400 || ($r['j']['error'] ?? '') !== 'Dieser Begriff ist gesperrt.') t(false, 'Begriff ' . $x . ' nicht abgelehnt: ' . $r['body']); }
    $r = $search($jM, 'e926', 'fox loli'); $r2 = $search($jM, 'youtube', 'Schulmädchen');
    t($r['code'] === 400 && $r2['code'] === 400 && !str_contains(dbset('nsfw_sfav_' . $M), 'loli'), 'gesperrte Begriffe und Suchen lassen sich nicht merken');
    t($post($jM, 'sfav_term', ['term' => str_repeat('a', 61)])['code'] === 400 && $post($jM, 'sfav_term', ['term' => '  '])['code'] === 400, 'zu langer oder leerer Begriff abgelehnt');

    // entzogene Quelle: nicht geliefert, bleibt gespeichert
    set_setting('media_youtube_on', '0');
    $r = $post($jM, 'sfav_list');
    t($qs($r) === [''] && str_contains(dbset('nsfw_sfav_' . $M), 'Katzen Video'), 'abgeschaltete Quelle: nicht geliefert, bleibt gespeichert');
    set_setting('media_youtube_on', '1');
    t($qs($post($jM, 'sfav_list')) === ['', 'Katzen Video'], 'wieder an: wieder da');

    // NSFW-Ansicht und Trennung
    set_setting('media_mode_' . $A, 'sfw');
    $search($jA, 'e926', 'hellsuche'); $post($jA, 'sfav_term', ['term' => 'hellbegriff']);
    set_setting('media_mode_' . $A, 'nsfw');
    $r = $search($jA, 'e621', 'nsfwsuche', ['rating' => 'explicit']);
    t($r['code'] === 200 && $qs($r) === ['nsfwsuche'] && $ts($r) === [] && $r['j']['sfav']['s'][0]['rating'] === 'explicit', 'NSFW: eigene Liste ohne SFW-Einträge, Inhalt gemerkt');
    $post($jA, 'sfav_term', ['term' => 'nsfwbegriff']);
    $r = $search($jA, 'iwara', 'mmd dance', ['rating' => 'nsfw']);
    t(in_array('mmd dance', $qs($r), true), 'NSFW: weitere Quelle gemerkt');
    $b = req('/medien.php', $jA)['body']; $D = $data($b, 'nsData');
    t(array_column($D['sfav']['s'] ?? [], 'q') === ['nsfwsuche', 'mmd dance'] && array_column($D['sfav']['t'], 'term') === ['nsfwbegriff'] && !str_contains($b, 'hellsuche') && !str_contains($b, 'hellbegriff'), 'NSFW-Seite: nur NSFW-Einträge');
    set_setting('nsfw_iwara_erlaubt', '0');
    $r = $post($jA, 'sfav_list');
    t($qs($r) === ['nsfwsuche'] && str_contains(dbset('nsfw_sfav_' . $A), 'mmd dance') && !in_array('iwara', $r['j']['sfav']['ok'], true), 'NSFW: entzogene Quelle still nicht geliefert, bleibt gespeichert');
    t($search($jA, 'iwara', 'x')['code'] === 400 && $search($jA, 'reddit', 'x')['code'] === 400, 'NSFW: nicht erlaubte Quelle lässt sich nicht merken');
    foreach (['eigen', 'strip', 'tg'] as $p) if ($search($jA, $p, 'fox')['code'] !== 400) t(false, 'NSFW: private Quelle ' . $p . ' nicht abgelehnt');
    t($post($jA, 'sfav_term', ['term' => 'shota'])['code'] === 400 && $search($jA, 'rule34', 'loli')['code'] === 400, 'NSFW: Sperrlisten gelten');

    set_setting('media_mode_' . $A, 'sfw');
    $r = $post($jA, 'sfav_list'); $b = req('/medien.php', $jA)['body'];
    t($qs($r) === ['hellsuche'] && $ts($r) === ['hellbegriff'] && !str_contains($r['body'], 'nsfw') && !str_contains($r['body'], 'mmd'), 'SFW-JSON: kein NSFW-Eintrag');
    t(str_contains($b, 'hellsuche') && !str_contains($b, 'nsfwsuche') && !str_contains($b, 'nsfwbegriff') && !str_contains($b, 'mmd dance'), 'SFW-HTML: kein NSFW-Eintrag');
    $nsfwId = json_decode(dbset('nsfw_sfav_' . $A), true)['s'][1]['id'];
    $post($jA, 'sfav_delete', ['typ' => 's', 'id' => $nsfwId]);
    t(str_contains(dbset('nsfw_sfav_' . $A), 'nsfwsuche'), 'aus der SFW-Ansicht lässt sich kein NSFW-Eintrag löschen');

    // Besitzerin: auch die Quellen, die sich nicht als gespeicherte Suche ablegen lassen
    set_setting('media_mode_' . $O, 'nsfw');
    foreach (['reddit' => 'furry', 'x' => '@nasa', 'redgifs' => 'fox', 'pixiv' => '風景', 'bluesky' => '#furryart'] as $p => $q) $last = $search($jO, $p, $q, ['rating' => 'nsfw', 'kind' => $p === 'redgifs' ? 'images' : '']);
    t(count($qs($last)) === 5 && $last['j']['sfav']['s'][2]['kind'] === 'images', 'Besitzerin: Reddit, X, RedGIFs, Pixiv, Bluesky merkbar (Art bleibt): ' . $last['body']);
    t(dbset('nsfw_saved_' . $O) === '' && nsfw_saved($O) === [], 'nichts davon steht in den gespeicherten Suchen (Automatik/Bot)');

    // Automatik/Bot lesen den Schlüssel nie
    $wer = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if (str_ends_with($rel, '.php') && !preg_match('#^(tools|data|\.claude)/#', $rel) && preg_match('/nsfw_sfav_|msf_load|msf_view/', (string)file_get_contents($f->getPathname()))) $wer[] = $rel;
    }
    sort($wer);
    t($wer === ['inc/modules/adult94.php', 'inc/modules/konto_loeschen.php', 'inc/modules/medien_nsfw.php', 'inc/modules/medien_sfav.php', 'medien.php'], 'Speicher nur in Medien-Seite, Löschung und Export benutzt: ' . implode(', ', $wer));

    // Grenzen je Ansicht
    $voll = ['s' => [], 't' => []];
    for ($i = 0; $i < 60; $i++) $voll['s'][] = ['id' => 'a' . $i, 'mode' => 'sfw', 'provider' => 'e926', 'q' => 'q' . $i, 'order' => 'new'];
    for ($i = 0; $i < 120; $i++) $voll['t'][] = ['id' => 'b' . $i, 'mode' => 'sfw', 'term' => 't' . $i];
    set_setting('nsfw_sfav_' . $A, json_encode($voll));
    $r = $search($jA, 'e926', 'eins zuviel'); $r2 = $post($jA, 'sfav_term', ['term' => 'zuviel']);
    t($r['code'] === 400 && $r2['code'] === 400 && str_contains($r['j']['error'], '60') && str_contains($r2['j']['error'], '120'), 'Grenzen 60 Suchen und 120 Begriffe');
    t($search($jA, 'e926', 'q3')['code'] === 200, 'entfernen geht auch bei voller Liste');
    set_setting('media_mode_' . $A, 'nsfw');
    t($search($jA, 'e621', 'platz')['code'] === 200 && $post($jA, 'sfav_term', ['term' => 'platz'])['code'] === 200, 'die andere Ansicht zählt für sich (verrät keine Anzahl)');

    // gespeicherte Suche ohne eigenen Namen
    $r = $post($jA, 'saved_add', ['provider' => 'e621', 'q' => $lang, 'name' => $lang, 'rating' => 'explicit', 'order' => 'score']);
    t(($r['j']['items'][0]['name'] ?? '') === $cut && $r['j']['items'][0]['q'] === $lang, '„Suche merken“: Name an der Begriffsgrenze, Suchtext unverändert');
    set_setting('media_mode_' . $M, 'sfw');
    $r = $post($jM, 'saved_add', ['provider' => 'e926', 'q' => $lang, 'name' => $lang, 'order' => 'new']);
    t(($r['j']['items'][0]['name'] ?? '') === $cut, 'SFW ebenso');

    // M1: die Filter-Beschriftungen stehen in keiner öffentlichen Datei, nur hinter dem Tor
    $oeffentlich = [];
    foreach (glob($root . '/assets/js/*.js') as $f) foreach (['Nur NSFW', 'Nur sicher (SFW)', 'Fragwürdig', 'Explizit'] as $w) if (str_contains((string)file_get_contents($f), $w)) $oeffentlich[] = basename($f) . ': ' . $w;
    t($oeffentlich === [], 'Filter-Beschriftungen weder im Wörterbuch noch in öffentlichen Skripten ' . implode(', ', $oeffentlich));
    set_setting('media_mode_' . $A, 'nsfw');
    $D = $data(req('/medien.php', $jA)['body'], 'nsData');
    t(($D['ratingLabels']['nsfw'] ?? '') === 'Nur NSFW' && ($D['rt']['e'] ?? '') === 'Explizit', 'NSFW-Seite bekommt sie hinter dem Tor');

    // S1: parallele Änderungen verlieren nichts
    set_setting('nsfw_sfav_' . $A, '');
    require_once __DIR__ . '/_csrf.php';
    $hdr = array_merge(['Origin: http://127.0.0.1:' . $port, 'Accept: application/json'], test_csrf_hdr($jA));
    $fehlt = 0;
    for ($runde = 0; $runde < 25; $runde++) {
        $mh = curl_multi_init(); $hs = [];
        for ($k = 0; $k < 4; $k++) {
            $ch = curl_init('http://127.0.0.1:' . $port . '/medien.php');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '', CURLOPT_COOKIEFILE => $jA,
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['act' => 'sfav_term', 'term' => 'p' . $runde . 'x' . $k])]);
            curl_multi_add_handle($mh, $ch); $hs[] = $ch;
        }
        do { curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 0.1); } while ($run);
        foreach ($hs as $ch) { if (curl_getinfo($ch, CURLINFO_HTTP_CODE) !== 200) $fehlt++; curl_multi_remove_handle($mh, $ch); }
        curl_multi_close($mh);
    }
    $da = count(json_decode(dbset('nsfw_sfav_' . $A), true)['t'] ?? []);
    t($fehlt === 0 && $da === 100, '100 parallele Begriffe (je 4 gleichzeitig): alle gespeichert (' . $da . ', Fehler ' . $fehlt . ')');

    // S2: nur Sichtbares zählt, still höchstens das Dreifache
    $voll = ['s' => [], 't' => []];
    for ($i = 0; $i < 180; $i++) $voll['s'][] = ['id' => 'h' . $i, 'mode' => 'nsfw', 'provider' => 'iwara', 'q' => 'v' . $i, 'order' => 'new'];
    set_setting('nsfw_sfav_' . $A, json_encode($voll));
    $r = $search($jA, 'e621', 'neu dabei');
    $st = json_decode(dbset('nsfw_sfav_' . $A), true)['s'];
    t($r['code'] === 200 && $qs($r) === ['neu dabei'] && count($st) === 180 && $st[0]['id'] === 'h1', 'entzogene Quelle füllt die Grenze nicht; der älteste ausgeblendete Eintrag fällt weg');

    // S3: beschädigte Einträge werden nicht ausgeliefert
    set_setting('nsfw_sfav_' . $A, json_encode(['s' => [['id' => 'k1', 'mode' => 'nsfw', 'provider' => 'e621'], ['id' => 'k2', 'mode' => 'nsfw', 'provider' => 'e621', 'q' => 'heil', 'order' => ['x']], 'quatsch'],
        't' => [['id' => 'k3', 'mode' => 'nsfw'], ['id' => 'k4', 'mode' => 'nsfw', 'term' => ['a']], ['id' => 'k5', 'mode' => 'nsfw', 'term' => 'gut']]]));
    $r = $post($jA, 'sfav_list');
    t($qs($r) === ['heil'] && $r['j']['sfav']['s'][0]['order'] === '' && $ts($r) === ['gut'], 'kaputte Einträge fallen still weg');

    // K1, K3, K4
    $r = $post($jA, 'sfav_toggle', ['provider' => 'e621', 'q' => ['x']]); $r2 = $post($jA, 'sfav_term', ['term' => "a\xff"]);
    t($r['code'] === 400 && $r2['code'] === 400 && ($r['j']['error'] ?? '') === 'Ungültige Eingabe.', 'Listen und ungültiges UTF-8 werden abgelehnt');
    t($search($jA, 'e621', 'little', ['folder' => 'girl'])['code'] === 400, 'Suche und Ordner werden beim Speichern zusammen geprüft');
    set_setting('nsfw_sfav_' . $O, '');
    $w = 'a b c d e f g h i j k l';
    $search($jO, 'bluesky', $w . ' eins'); $r = $search($jO, 'bluesky', $w . ' zwei');
    t(count($qs($r)) === 2, 'Freitext: lange Suchen mit gleichem Anfang bleiben zwei');

    // S4: Zählung und leerer Speicher
    set_setting('nsfw_sfav_' . $A, '');
    $post($jA, 'sfav_term', ['term' => 'eins']); $post($jA, 'sfav_term', ['term' => 'zwei']); $search($jA, 'e621', 'drei');
    setting_cache_reset_test();
    t((a94_counts($A, '')['nsfw_sfav'] ?? 0) === 3, 'daten18: Anzahl der Such-Favoriten');
    $post($jA, 'sfav_term', ['term' => 'eins']); $post($jA, 'sfav_term', ['term' => 'zwei']); $search($jA, 'e621', 'drei');
    setting_cache_reset_test();
    t(dbset('nsfw_sfav_' . $A) === '' && !isset(a94_counts($A, '')['nsfw_sfav']) && str_contains((string)file_get_contents($root . '/daten18.php'), "'nsfw_sfav' => 'Such-Favoriten'"), 'leere Listen werden als leer gespeichert und nicht gezählt');
    $post($jA, 'sfav_term', ['term' => 'rest']);
    setting_cache_reset_test();

    // Export und Kontolöschung
    $exp = a94_collect($A, '');
    t(isset($exp['data']['nsfw_sfav']['s']) && in_array('nsfw_sfav_' . $A, a94_site_keys($A), true), 'Datenexport enthält die Favoriten');
    $fehl = konto_loeschen(user_load($M));
    t($fehl === [] && dbset('nsfw_sfav_' . $M) === '' && dbset('nsfw_sfav_' . $A) !== '', 'Kontolöschung entfernt sie (nur beim gelöschten Konto)');
} finally {
    proc_terminate($proc); proc_close($proc);
    if ($fails) echo substr((string)@file_get_contents($tmp . '/srv.log'), -3000);
    rmrf($tmp);
}
echo $fails ? "$fails von $n fehlgeschlagen\n" : "$n/$n bestanden\n";
exit($fails ? 1 : 0);
