<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien-Quelle „Telegram“: Rechte je Kontoart, „Ansicht als Rolle“, 18+-Tor, Not-Aus, Kanal-Stufen, Minderjährigenschutz, Ausliefern mit Range,
 * Fehlermeldungen, keine Spur ohne Recht (Seite, Aktionen, Datenschutz, öffentliche Skripte), nie in Favoriten/gespeicherten Suchen.
 * Speichern (Storage Box) und Webhooks nur für die Besitzerin: Belege, Stufe, Prüfung beim Ausführen (Attrappen für Box und Discord).
 * Gegen den echten Lese-Dienst mit Attrappen-Client (tools/tests/tgmedien/attrappe.py) – nie eine Verbindung zu Telegram.
 *   php tools/tests/medien_tg_test.php   ·   php tools/ci/my.php tools/tests/medien_tg_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gntg-' . bin2hex(random_bytes(3));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/medien_tg.php';
require_once $root . '/inc/modules/medien_nsfw.php';
require_once $root . '/inc/modules/medien_webhook.php';
require_once $root . '/inc/core/userperms.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp . '/data'); ob_start();
$fails = 0; $n = 0; $procs = [];
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = $d . '/' . $f; is_dir($p) && !is_link($p) ? rmrf($p) : @unlink($p); } @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (NsfwError | RoleDenied $e) { return $e->getMessage() ?: 'Fehler'; } }
register_shutdown_function(function () use ($tmp) { global $procs; foreach ($procs as $p) { proc_terminate($p); proc_close($p); } rmrf($tmp); });

// ---------------------------------------------------------------- Attrappen-Dienst
$sock = $tmp . '/api.sock'; $ctl = $tmp . '/steuer'; $plog = $tmp . '/abfragen';
file_put_contents($ctl, ''); file_put_contents($plog, '');
$py = proc_open(['python3', __DIR__ . '/tgmedien/attrappe.py', $sock, $ctl, $plog], [1 => ['pipe', 'w'], 2 => ['file', $tmp . '/py.log', 'a']], $pp);
if (!$py || trim((string)fgets($pp[1])) !== 'bereit') { echo "FAIL Attrappen-Dienst startet nicht\n" . @file_get_contents($tmp . '/py.log'); exit(1); }
$procs[] = $py;
$GLOBALS['__mtg_socket'] = $sock;
$calls = fn() => substr_count((string)file_get_contents($plog), "\n");
$control = function (string $s) use ($ctl) { file_put_contents($ctl, $s); };

// ---------------------------------------------------------------- Konten
$db = site_db();
$tag = bin2hex(random_bytes(3));
$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('tgo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]);
    return $r;
};
$rv = $role('TGV', ['nsfw.browse', 'media.browse']);
$V = auth_create('tgv' . $tag, 'Test-Passwort-123!', $rv, 'Vera');                               // Verified, ohne Recht
$F = auth_create('tgf' . $tag, 'Test-Passwort-123!', $rv, 'Frieda');                             // Verified, mit Einzelrecht
$S = auth_create('tgs' . $tag, 'Test-Passwort-123!', $role('TGS', ['media.browse']), 'Sina');     // nicht Verified, mit Einzelrecht
$R = auth_create('tgr' . $tag, 'Test-Passwort-123!', $role('TGR', ['nsfw.browse', 'media.browse', MTG_PERM]), 'Rolf');   // „Recht“ über eine Rolle
$A = auth_create('tga' . $tag, 'Test-Passwort-123!', 1, 'Adam');                                 // Admin (Systemrolle)
$SU = auth_create('tgsu' . $tag, 'Test-Passwort-123!', 1, 'Root');                               // RootAdmin
file_put_contents(SV_SUPERUSERS_FILE, "tgsu$tag\n");
foreach ([$oid, $F, $S, $A, $SU] as $id) test_2fa_account($id);
$vids = [];
$verify = function (int $uid) use (&$vids) {
    $vid = 'usr_' . substr(md5('tg' . $uid), 0, 8) . '-1111-2222-3333-444444444444';
    $vids[$uid] = $vid;
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $vid, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$vid]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, 'VR' . $uid, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
    set_setting('nsfw_age_' . $uid, date('c'));
    set_setting('media_mode_' . $uid, 'nsfw');
};
foreach ([$oid, $V, $F, $R, $A, $SU] as $id) $verify($id);
set_setting('discord_nsfw_off', '');
$u = fn(int $id) => user_load($id);
$G = fn(?array $x) => medien_gate($x);
$web = ['via' => 'web'];
$mode = fn(int $id, string $m) => set_setting('media_mode_' . $id, $m);

// ---------------------------------------------------------------- Recht
t(isset(PERMISSIONS[MTG_PERM], PERMISSION_META[MTG_PERM]) && in_array(MTG_PERM, ROLE_SINGLE_ONLY_PERMS, true) && in_array(MTG_PERM, ROLE_GREY_PERMS, true) && in_array(MTG_PERM, ROLE_OWNER_GRANT_PERMS, true)
    && !in_array(MTG_PERM, UPERM_PLAIN, true) && uperm_needs_2fa(MTG_PERM), 'Grauzonen-Recht: nur einzeln, nur Besitzerin, verlangt 2FA');
t(mtg_has_perm($u($oid)), 'Besitzerin hat es automatisch');
t(!mtg_has_perm($u($A)) && !mtg_has_perm($u($SU)) && !mtg_has_perm($u($R)) && !mtg_has_perm($u($V)) && !mtg_has_perm($u($F)) && !mtg_has_perm(null), 'Admin, RootAdmin, Rolle mit Eintrag, Mitglied, Gast: nicht');
t(!roles_can_grant($u($A), MTG_PERM) && !roles_can_grant($u($SU), MTG_PERM) && roles_can_grant($u($oid), MTG_PERM), 'vergeben nur durch die Besitzerin');
t(!uperm_visible($u($A), MTG_PERM) && !uperm_visible($u($SU), MTG_PERM) && uperm_visible($u($oid), MTG_PERM), 'für andere unsichtbar');
t(preg_match('/gibt es nicht/', err(fn() => uperm_grant($u($SU), $F, MTG_PERM, null, '', $web))) === 1, 'RootAdmin kann nicht freigeben (Antwort wie unbekanntes Recht)');
foreach ([$F, $S] as $x) uperm_grant($u($oid), $x, 'grauzone.gruppe', null, '', $web);   // Grauzone: für andere nur mit Grauzonen-Gruppe
uperm_grant($u($oid), $F, MTG_PERM, null, '', $web);
uperm_grant($u($oid), $S, MTG_PERM, null, '', $web);
t(mtg_has_perm($u($F)) && mtg_has_perm($u($S)), 'Einzelfreigabe wirkt');
$pv = $u($oid); $pv['preview'] = ['role' => 'Mitglied'];
t(!mtg_has_perm($pv) && mtg_scope($pv, $G($u($oid))) === '', '„Ansicht als Rolle“: nie');

// ---------------------------------------------------------------- Tor
$sc = fn(int $id) => mtg_scope($u($id), $G($u($id)));
t($sc($oid) === 'all' && $sc($F) === 'all' && $sc($S) === 'sfw' && $sc($V) === '' && $sc($A) === '' && $sc($SU) === '' && $sc($R) === '' && mtg_scope(null, $G(null)) === '',
    'NSFW-Modus mit Tor: alles; ohne Verified nur sfw; ohne Recht nichts');
t(mtg_scope($u($F), $G($u($oid))) === '', 'fremdes Tor-Ergebnis zählt nicht');
$mode($F, 'sfw');
t($sc($F) === 'sfw', 'SFW-Modus: nur sfw');
$mode($F, 'nsfw');
set_setting('discord_nsfw_off', '1');
t($sc($F) === '' && $sc($S) === '' && $sc($oid) === 'sfw', 'Not-Aus: Quelle zu; die Besitzerin behält nur den SFW-Teil');
set_setting('discord_nsfw_off', '');
set_setting('nx_priv_' . $vids[$F], '{"on":true}');
t($sc($F) === 'sfw', 'Ein-Klick-Privat: keine 18er-Kanäle');
set_setting('nx_priv_' . $vids[$F], '');

// ---------------------------------------------------------------- Kanäle und Beiträge
$names = fn(array $src) => array_column($src['lists'], 'name');
$mode($F, 'sfw');
$s = mtg_source($u($F), $G($u($F)));
t($s !== null && $names($s) === ['Fuchsbau', 'Kleine Gruppe'], 'SFW: nur sfw-Kanäle, unzulässiger Kanalname fehlt');
$mode($F, 'nsfw');
t($names(mtg_source($u($F), $G($u($F)))) === ['Nachtkanal'], 'NSFW: nur der 18er-Kanal');
t($names(mtg_source($u($oid), $G($u($oid)))) === ['Nachtkanal'], 'Minderjährigenschutz gilt auch für die Besitzerin (Kanalname)');
t(mtg_source($u($V), $G($u($V))) === null && mtg_source($u($SU), $G($u($SU))) === null, 'ohne Recht gibt es die Quelle nicht');
$search = fn(int $id, array $in = []) => mtg_search_api($u($id), $G($u($id)), $in);
$ids = fn(array $r) => array_column($r['posts'], 'id');
t(err(fn() => $search($F, ['folder' => 'c5'])) === 'Nicht gefunden.' && $ids($search($F)) === ['c6_21'], 'NSFW: sfw-Kanäle gibt es hier nicht, ohne Auswahl der erste 18er');
$mode($F, 'sfw'); $mode($oid, 'sfw');
foreach ([$oid, $F] as $who) {
    $r = $search($who, ['folder' => 'c5']);
    t($ids($r) === ['c5_9', 'c5_1'] && $r['hidden'] === 14 && !preg_match('/loli|shota|young|12yo/iu', json_encode(array_map(fn($p) => array_diff_key($p, ['dl' => 1, 'wh' => 1]), $r['posts']), JSON_UNESCAPED_UNICODE)),
        ($who === $oid ? 'Besitzerin' : 'Freigeschaltete') . ': Filter auf Beschriftung (Homoglyph), Hashtag, Dateiname, Album, Kanaltitel, Weiterleitung, Autor, @Name');
}
$r = $search($F, ['folder' => 'c5']);
$vp = $r['posts'][0];
t($vp['video'] && $vp['rating'] === 's' && $vp['priv'] && $vp['url'] === 'medien.php?tg=c5_9&k=v' && $vp['preview'] === 'medien.php?tg=c5_9&k=t' && $vp['page'] === '' && !isset($vp['wh']) && !isset($vp['dl']), 'Beitrag: eigene Adressen, keine Quelle, keine Belege');
t($ids($search($F, ['folder' => 'c5', 'q' => 'wald'])) === ['c5_1'] && $ids($search($F, ['folder' => 'c5', 'q' => '-wald'])) === ['c5_9'], 'Suchfeld filtert die geladenen Beiträge');
t($ids($search($F, ['folder' => 'g8'])) === ['g8_41'], 'kleine Gruppe: nur ihre Nachrichten');
$mode($F, 'nsfw'); $mode($oid, 'nsfw');
t($ids($search($F, ['folder' => 'c6'])) === ['c6_21'] && $search($F, ['folder' => 'c6'])['posts'][0]['rating'] === 'e', '18er-Kanal hinter dem Tor');
$mode($F, 'sfw');
$before = $calls();
t(err(fn() => $search($F, ['folder' => 'c6'])) === 'Nicht gefunden.' && err(fn() => $search($F, ['folder' => 'c7'])) === 'Nicht gefunden.' && err(fn() => $search($F, ['folder' => 'c99'])) === 'Nicht gefunden.'
    && err(fn() => $search($F, ['folder' => '../status'])) === 'Nicht gefunden.' && $calls() === $before, 'SFW: 18er, verbotener, unbekannter Kanal gibt es nicht – keine Abfrage');
t($search($V) === null && $search($SU) === null, 'ohne Recht: keine Antwort');

$pos = ['Mia ist 15', 'Mia ist 15.', 'mia is 12!', 'Lena ist 10, neu', 'sie heißt Mia und ist 17 aber', 'Mia ist 14 und lieb', "Mia is 13\nmehr", 'Mia ist 16 but', '#mia_ist_15', 'ＭＩＡ ｉｓｔ １５', 'f15', 'Mia f14', 'BMW F10', 'im 15 dm me', 'im15', 'she is15', 'she.is.15', 'she will be 15'];
$neg = ['Mia ist 18', 'Mia ist 9.', 'Folge 3 ist 15 Minuten lang', 'Mia ist 15 km weit', 'der Akku ist 15 % voll', 'Version is 15.2', 'Liste 15', 'Christ 15.', 'ist 150.', 'Windows 11 ist da', 'since 15', 'F-15', 'f18', 'f9', 'iphone 15 f', 'af15', 'Farbe #f15'];
$x = array_values(array_filter($pos, fn($s) => !mtg_blocked($s))); $y = array_values(array_filter($neg, 'mtg_blocked'));
t($x === [] && $y === [] && !nsfw_minor_defr('Mia ist 15'), 'nur hier: „ist/is 10–17“ ohne Personenwort' . ($x ? ' – offen: ' . implode(', ', $x) : '') . ($y ? ' – gesperrt: ' . implode(', ', $y) : ''));

// ---------------------------------------------------------------- Ausliefern
$serve = function (int $id, string $ref, string $k, string $range = '') use ($u, $G): array {
    $res = mtg_serve($u($id), $G($u($id)), $ref, $k, $range);
    $res['body'] = $res['fp'] ? (string)stream_get_contents($res['fp']) : '';
    if ($res['fp']) fclose($res['fp']);
    unset($res['platz']);   // Platz frei, wie am Ende einer Anfrage
    $res['h'] = implode("\n", $res['headers']);
    return $res;
};
$daten = ''; for ($i = 0; $i < 256; $i++) $daten .= chr($i); $daten = str_repeat($daten, 2735);
$x = $serve($F, 'c5_9', 'v');
t($x['status'] === 200 && str_contains($x['h'], 'Content-Type: video/mp4') && str_contains($x['h'], 'Cache-Control: private, no-store') && str_contains($x['h'], 'nosniff') && $x['body'] === substr($daten, 0, 700000), 'Datei ganz, private/no-store');
$x = $serve($F, 'c5_9', 'v', 'bytes=524000-524999');
t($x['status'] === 206 && str_contains($x['h'], 'Content-Range: bytes 524000-524999/700000') && $x['body'] === substr($daten, 524000, 1000), 'Range über die Stückgrenze');
$x = $serve($F, 'c5_9', 'v', 'bytes=999999-');
t($x['status'] === 416 && str_contains($x['h'], 'bytes */700000'), 'Range außerhalb: 416');
$x = $serve($F, 'c5_1', 't');
t($x['status'] === 200 && str_contains($x['h'], 'image/jpeg') && $x['body'] !== '', 'Vorschau');
$bad = [];
foreach (['c5_2', 'c5_3', 'c5_4', 'c5_5', 'c5_10', 'c5_11', 'c5_12', 'c5_13', 'c5_14', 'c5_15', 'c5_16', 'c5_17', 'c5_18', 'c7_31', 'c6_21', 'g8_50', 'g8_1', 'c5_999', 'c5_0', 'c5_9/../status', 'x5_1'] as $ref) foreach (['v', 't'] as $k) if ($serve($F, $ref, $k)['status'] !== 404) $bad[] = $ref . $k;
t($bad === [], 'gesperrt, verboten, 18er im SFW-Modus, fremde Nummern: 404 ' . implode(' ', $bad));
t($serve($oid, 'c5_2', 'v')['status'] === 404 && $serve($oid, 'c7_31', 'v')['status'] === 404, 'auch die Besitzerin sieht Gesperrtes nicht');
t($serve($V, 'c5_1', 'v')['status'] === 404 && $serve($SU, 'c5_1', 'v')['status'] === 404, 'ohne Recht: 404');
$mode($F, 'nsfw');
t($serve($F, 'c6_21', 'v')['status'] === 200, '18er-Datei hinter dem Tor');
t(mtg_still_may($F, 'all') && mtg_still_may($F, 'sfw'), 'laufender Abruf: gilt noch');
set_setting('discord_nsfw_off', '1');
t(!mtg_still_may($F, 'all') && !mtg_still_may($F, 'sfw') && $serve($F, 'c6_21', 'v')['status'] === 404, 'Not-Aus stoppt auch laufende Abrufe');
set_setting('discord_nsfw_off', '');

// ---------------------------------------------------------------- Entzug während des Wartens, gleichzeitige Abrufe
$emit = function (array $res, ?callable $still): array { ob_start(); ob_start(); mtg_emit($res, true, $still); ob_end_flush(); return [(string)ob_get_clean(), http_response_code()]; };
[$body, $code] = $emit(mtg_serve($u($F), $G($u($F)), 'c5_1', 't'), fn() => false);
t($body === '' && $code === 404, 'vor dem ersten Byte erneut geprüft: entzogen → 404, nichts');
[$body, $code] = $emit(mtg_serve($u($F), $G($u($F)), 'c5_1', 't'), fn() => true);
t($body !== '' && $code === 200, 'sonst wird ausgeliefert');
http_response_code(200);
$held = [];
for ($i = 0; $i < MTG_PLAETZE['kurz']; $i++) $held[] = mtg_ticket('kurz');
$x = $serve($F, 'c5_1', 't');
t($x['status'] === 503 && str_contains($x['h'], 'Retry-After: 2') && $serve($F, 'c5_9', 'v')['status'] === 200, 'alle Plätze belegt: sofort 503; Dateien haben eigene');
$at = microtime(true);
t(err(fn() => $search($F, ['folder' => 'c5'])) !== '' && microtime(true) - $at < 5, 'Liste: kurz warten, dann Absage');
foreach ($held as $h) fclose($h);
t($serve($F, 'c5_1', 't')['status'] === 200 && MTG_PLAETZE['kurz'] + MTG_PLAETZE['lang'] <= 12, 'Platz wieder frei; klein gegenüber dem Pool (24)');
$js = (string)file_get_contents($root . '/assets/js/medien.js') . (string)file_get_contents($root . '/assets/js/nsfw.js');
t(substr_count($js, "if (p.priv && kind === 'preview') return [p.v_preview];") === 2 && substr_count($js, "return later(el);") === 2 && substr_count($js, "'assets/img/box-none.svg'") >= 2 && is_file($root . '/assets/img/box-none.svg'), 'gescheiterte Vorschau: nie das Original, erneut versuchen, dann Platzhalter');

// ---------------------------------------------------------------- nie weitergeben
$post = json_encode(mtg_gallery_post(['id' => 9, 'mime' => 'video/mp4'], 'c5', 'Fuchsbau', 'sfw'));
t(err(fn() => medien_sfw_post_from_input($post)) !== '' && err(fn() => medien_sfw_saved_add($F, MTG_ID, '', 'x', 'new')) !== '', 'nie Favorit oder gespeicherte Suche (SFW)');
$Gn = $G($u($F));
$save = fn(string $p) => medien_nsfw_api($Gn, 'saved_add', ['provider' => $p, 'name' => 'x', 'q' => ''])['items'][0]['provider'];
t($save(MTG_ID) === $save('gibtsnicht') && $save(MTG_ID) === 'e621' && err(fn() => medien_nsfw_api($Gn, 'fav_toggle', ['post' => $post])) !== '', 'NSFW: gespeicherte Suche wie bei jedem unbekannten Namen, nie Favorit');
$leak = [];
foreach (['assets/js', 'assets/css'] as $dir) foreach (glob($root . '/' . $dir . '/*.{js,css}', GLOB_BRACE) as $f) if (preg_match('/telegram.{0,20}(kanal|medien)|medien_tg|medien\.php\?tg|[\'"]tg[\'"]|\bmtg[A-Z_]/i', (string)file_get_contents($f))) $leak[] = basename($f);
t($leak === [], 'öffentliche Skripte/Stile verraten nichts ' . implode(' ', $leak));
$users = [];
$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), fn($f) => !in_array($f->getFilename(), ['.git', '.claude', 'tools', 'data', 'node_modules'], true)));
foreach ($it as $f) if ($f->getExtension() === 'php' && preg_match('/medien_tg\.php|\bmtg_[a-z_]+\(/', (string)file_get_contents($f->getPathname()))) $users[] = str_replace($root . '/', '', $f->getPathname());
sort($users);
t($users === ['datenschutz.php', 'inc/modules/medien_ablage.php', 'inc/modules/medien_nsfw.php', 'inc/modules/medien_tg.php', 'inc/modules/medien_webhook.php', 'medien.php'], 'nur Galerie, Speichern, Webhooks und Datenschutzseite kennen die Quelle: ' . implode(' ', $users));

// ---------------------------------------------------------------- Seiten und Aktionen über den eingebauten Server
file_put_contents($tmp . '/cfg.json', json_encode($GLOBALS['__db_cfg'] ?? null));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__mtg_socket"] = ' . var_export($sock, true) . ';'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (strpos($u, "/__preview/") === 0) { require "inc/core/pages.php"; auth_session(); $_SESSION["auth"]["preview"] = (int)substr($u, 12); echo "ok"; exit; }'
    . ' if (!in_array($u, ["/medien.php", "/datenschutz.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1);');
$s0 = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($s0, false))[1]; fclose($s0);
$procs[] = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($k = 0; $k < 50 && !@fsockopen('127.0.0.1', $port); $k++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $extra = []): array {
    global $port;
    $hdr = array_merge(['Origin: http://127.0.0.1:' . $port, 'Accept: application/json, text/html'], $extra);
    if ($post !== null && $jar !== '') { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $head = '';
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '',
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$head) { $head .= $l; return strlen($l); }]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $r, 'head' => $head];
}
$login = function (int $id) use ($tmp) { $jar = $tmp . '/jar_' . $id; req('/__testlogin/' . $id, $jar); return $jar; };
$jF = $login($F); $jV = $login($V); $jS = $login($SU); $jS2 = $login($S);
$marks = '/telegram(?![^<"]{0,80}(Gruppe|Bot|Brücke|Kanal der))|medien_tg|medien\.telegram|papierflug|Fuchsbau|Nachtkanal|[?&]tg=|"tg"/i';
$specific = '/medien\.telegram|papierflug|Fuchsbau|Nachtkanal|[?&]tg=|"tg"|Telegram-Medien|data-quelle="tg"/i';
foreach (['sfw', 'nsfw'] as $m) {
    $mode($V, $m); $mode($SU, $m); $mode($F, $m);
    foreach ([['Gast', ''], ['ohne Recht', $jV], ['RootAdmin', $jS]] as [$who, $jar]) {
        $p = req('/medien.php', $jar);
        t($p['code'] === 200 && !preg_match($specific, $p['body']) && !preg_match('/>Telegram</', $p['body']), "Seite ($m, $who): keine Spur");
    }
    $p = req('/medien.php', $jF)['body'];
    t(str_contains($p, '"tg"') && str_contains($p, 'Fuchsbau') === ($m === 'sfw') && str_contains($p, 'data-quelle="tg"') && str_contains($p, 'Nachtkanal') === ($m === 'nsfw') && !str_contains($p, 'Loli Club'), "Seite ($m, mit Recht): Quelle mit passenden Kanälen");
    $p = req('/medien.php', $jF, ['act' => 'search', 'provider' => 'tg', 'folder' => $m === 'sfw' ? 'c5' : 'c6']);
    $j = json_decode($p['body'], true);
    t($p['code'] === 200 && array_column($j['posts'] ?? [], 'id') === ($m === 'sfw' ? ['c5_9', 'c5_1'] : ['c6_21']) && !preg_match('/"(wh|dl|dlt)":/', $p['body']), "Aktion ($m, mit Recht): Beiträge ohne Weitergabe-Belege");
    foreach ([['ohne Recht', $jV], ['RootAdmin', $jS]] as [$who, $jar]) {
        $a = req('/medien.php', $jar, ['act' => 'search', 'provider' => 'tg']);
        $b = req('/medien.php', $jar, ['act' => 'search', 'provider' => 'gibtsnicht']);
        t($a['code'] === $b['code'] && $a['body'] === $b['body'], "Aktion ($m, $who): wie eine unbekannte Quelle");
    }
}
$a = req('/medien.php', '', ['act' => 'search', 'provider' => 'tg']);
t(!str_contains($a['body'], 'c5_') && !preg_match($specific, $a['body']), 'Gast-Suche: nichts');
$p = req('/medien.php?tg=c5_9&k=v', $jF, null, ['Range: bytes=10-19']);
t($p['code'] === 206 && $p['body'] === substr($daten, 10, 10) && str_contains($p['head'], 'private, no-store') && str_contains($p['head'], 'Content-Range: bytes 10-19/700000'), 'Abruf über die Seite mit Range');
// ohne Recht antwortet ?tg=… exakt wie ein unbekannter Parameter (auch in „Ansicht als Rolle“)
$jP = $login($oid); req('/__preview/' . $rv, $jP);
$norm = fn(string $b) => (string)preg_replace(['/[A-Za-z0-9_-]{22,}/', '/nonce="[^"]*"/'], ['', ''], $b);
foreach (['sfw', 'nsfw'] as $m) {
    $mode($V, $m); $mode($SU, $m); $mode($oid, $m);
    foreach ([['Gast', ''], ['ohne Recht', $jV], ['RootAdmin', $jS], ['Vorschau', $jP]] as [$who, $jar]) {
        $p = req('/medien.php?tg=c5_9&k=v', $jar);
        $q = req('/medien.php?zz=x', $jar);
        t($p['code'] === $q['code'] && $norm($p['body']) === $norm($q['body']) && !str_contains($p['head'], 'video/mp4'), "Abruf ($m, $who): wie ein unbekannter Parameter ({$p['code']})");
    }
}
$mode($F, 'nsfw');
t(req('/medien.php?tg=c6_21&k=v', $jS2)['code'] === 404 && req('/medien.php?tg=c5_1&k=t', $jS2)['code'] === 200, 'ohne Verified: nur sfw');
t(req('/datenschutz.php', $jF)['body'] !== '' && str_contains(req('/datenschutz.php', $jF)['body'], 'GhostMedia: Telegram-Kanäle'), 'Datenschutzseite mit Recht: Zeile');
foreach ([['Gast', ''], ['ohne Recht', $jV], ['RootAdmin', $jS]] as [$who, $jar]) t(!str_contains(req('/datenschutz.php', $jar)['body'], 'Telegram-Kanäle'), "Datenschutzseite ($who): nichts");

// ---------------------------------------------------------------- Wartezeit, abgelaufene Sitzung, Dienst aus
$mode($F, 'sfw');
$control('flood');
$e = err(fn() => $search($F, ['folder' => 'c5']));
t(str_contains($e, 'Telegram verlangt eine Pause') && str_contains($e, 'Sekunden'), 'FloodWait verständlich: ' . $e);
$control('');
$before = $calls();
t(str_contains(err(fn() => $search($F, ['folder' => 'c5'])), 'Pause') && $calls() === $before && $serve($F, 'g8_9999', 'v')['status'] === 503, 'während der Pause keine Abfrage');
$control('neu'); mtg_json('/v1/status');
$control('sitzung');
t(str_contains(err(fn() => $search($F, ['folder' => 'c5'])), 'abgelaufen'), 'abgelaufene Sitzung: klare Meldung');
$a = req('/medien.php', $jV, ['act' => 'search', 'provider' => 'tg']);
t(!str_contains($a['body'], 'abgelaufen') && !str_contains($a['body'], 'Telegram'), '… nur für Berechtigte');
$control('neu'); mtg_json('/v1/status');
$control('haengt');
$at = microtime(true);
$a = $serve($F, 'c5_1', 't');
$first = microtime(true) - $at;
$at = microtime(true);
t($a['status'] === 503 && $first < 15.5 && count(mtg_channels('sfw')) === 2 && $serve($F, 'g8_41', 'v')['status'] === 503 && microtime(true) - $at < 2,
    'Telegram hängt: erste Anfrage höchstens ~15 s (' . round($first, 1) . '), Kanalliste und weitere sofort');
$control('');
$GLOBALS['__mtg_socket'] = $tmp . '/weg.sock';
t(mtg_source($u($F), $G($u($F))) === null && $search($F) === null && $serve($F, 'c5_1', 'v')['status'] === 503, 'Dienst aus: keine Quelle');
$GLOBALS['__mtg_socket'] = $sock;

// ---------------------------------------------------------------- Weitergabe: Speichern und Webhooks (nur die Besitzerin)
$control('neu'); mtg_json('/v1/status');
uperm_grant($u($oid), $F, MWH_PERM, null, '', $web);
$AUS = ['c5' => ['hash' => 1, 'titel' => 'Fuchsbau', 'stufe' => 'sfw'], 'c6' => ['hash' => 2, 'titel' => 'Nachtkanal', 'stufe' => '18'], 'g8' => ['hash' => 0, 'titel' => 'Kleine Gruppe', 'stufe' => 'sfw']];
$auswahl = function (array $aendern = [], array $weg = []) use ($ctl, $AUS) { file_put_contents($ctl . '.auswahl', json_encode(array_diff_key(array_replace_recursive($AUS, $aendern), array_flip($weg)))); };
// Änderung bei Telegram: gilt dort sofort, der Zwischenspeicher des Dienstes bleibt; $neubau = frischer Dienst (leerer Speicher)
$aenderung = function (array $a = []) use ($ctl) { file_put_contents($ctl . '.aenderung', json_encode($a ?: new stdClass())); };
$neubau = function () use ($control) { $control('neu'); mtg_json('/v1/status'); };
$jpeg = (function () { $i = imagecreatetruecolor(64, 48); imagefill($i, 0, 0, imagecolorallocate($i, 200, 90, 30)); ob_start(); imagejpeg($i, null, 90); $j = (string)ob_get_clean(); $exif = "Exif\0\0GPSORTSMARKER"; return str_pad(substr($j, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($j, 2), 90000, "\0"); })();
$mp4 = str_pad("\0\0\0\x18ftypisom\0\0\x02\0isomiso2", 700000, "\x07");
$inhalt = function (string $bild, string $video) use ($ctl) { file_put_contents($ctl . '.bild', $bild); file_put_contents($ctl . '.video', $video); };
$auswahl(); $aenderung(); $neubau(); $inhalt($jpeg, $mp4);
/** heiler Stand, Beiträge im Zwischenspeicher des Dienstes */
$warm = function () use ($aenderung, $neubau) { $aenderung(); $neubau(); foreach (['c5', 'c6'] as $c) mtg_json('/v1/kanaele/' . $c . '/beitraege?umfang=all&anzahl=40'); };

$holen = function (string $folder, string $m) use ($mode, $oid, $search): array { $mode($oid, $m); return array_column($search($oid, ['folder' => $folder])['posts'], null, 'id'); };
$s5 = $holen('c5', 'sfw'); $n5 = ['c5_1' => ['dl' => ['f' => [ma_issue_tg('c5_1', 'image/jpeg', false, 'nsfw', $oid)]]]]; $n6 = $holen('c6', 'nsfw');   // älterer Beleg aus der NSFW-Ansicht
$pl = fn(string $t) => ma_verify($t, $oid);
$T = fn(array $p) => $p['dl']['f'][0]['t'];
$a = $pl($T($s5['c5_1']));
t($a !== null && $a['q'] === 'tg' && $a['u'] === 'tg:c5_1' && $a['t'] === '' && $a['g'] === [] && $a['m'] === 'sfw' && $a['r'] === 's' && $s5['c5_1']['dl']['f'][0]['n'] === ma_tg_name('c5_1', 'jpg') && $s5['c5_1']['dl']['s'] === false,
    'Besitzerin: Speicher-Beleg nur mit Verweis, Konto, Zeit, Stufe');
$B1 = ma_tg_name('c5_1', 'jpg'); $V9 = ma_tg_name('c5_9', 'mp4');
t(preg_match('/^bild_[0-9a-f]{16}\.jpg$/D', $B1) === 1 && preg_match('/^video_[0-9a-f]{16}\.mp4$/D', $V9) === 1 && $B1 !== ma_tg_name('c6_1', 'jpg') && $B1 === ma_tg_name('c5_1', 'jpg') && !preg_match('/tg|c5_/', $B1 . $V9)
    && $s5['c5_9']['dl']['f'][0]['n'] === $V9, 'Dateiname neutral (ohne Quelle und Kanalnummer) und stabil');
t($pl($T($n5['c5_1']))['m'] === 'nsfw' && $pl($T($n6['c6_21']))['m'] === 'nsfw' && $pl($T($n6['c6_21']))['r'] === 'e', 'NSFW-Seite bzw. 18er-Kanal: 18+-Teil');
t(isset($s5['c5_1']['wh']) && $s5['c5_1']['whs'] === 1 && !isset($s5['c5_9']['wh']) && $n6['c6_21']['whs'] === 0 && !isset($s5['c5_1']['whx']), 'Webhook-Beleg nur für Bilder; Stufe 18 nie SFW');
$mode($F, 'sfw');
$fr = $search($F, ['folder' => 'c5'])['posts'];
t(mwh_may($u($F)) && $fr && !array_filter($fr, fn($p) => isset($p['dl']) || isset($p['wh'])), 'Freigeschaltete (auch mit Webhook-Recht): keine Belege');
$pv = $u($oid); $pv['preview'] = ['role' => 'Mitglied'];
t(mtg_search_api($pv, $G($u($oid)), ['folder' => 'c5']) === null && !ma_tg_add_ok($pv, $G($u($oid)), $a), '„Ansicht als Rolle“: weder Quelle noch Einreihen');
$mode($oid, 'nsfw');
t(err(fn() => mwh_enqueue($u($F), ['tokens' => json_encode([$s5['c5_1']['wh']]), 'hooks' => '[1]'], true)) !== '', 'fremder Webhook-Beleg: abgelehnt');

// Fälschungen
[$b64, $sig] = explode('.', $T($s5['c5_1']));
$forged = ma_b64(str_replace('c5_1', 'c6_21', (string)base64_decode(strtr($b64, '-_', '+/')))) . '.' . $sig;
t(ma_verify($forged, $oid) === null && ma_verify($T($s5['c5_1']), $F) === null && ma_verify(ma_sign(['z' => time() - MA_BELEG_TTL - 9] + $a), $oid, true) === null
    && ma_verify(ma_sign(['u' => 'https://static1.e621.net/x.jpg'] + $a), $oid) === null && ma_verify(ma_sign(['u' => 'tg:../status', 'i' => '../status'] + $a), $oid) === null
    && !ma_url_ok('tg:c5_1', 'nsfw', 'tg') && !ma_url_ok('/v1/status', 'sfw', 'tg'), 'gefälschter, fremder, veralteter Beleg und Adressen: ungültig; nie in den HTTP-Weg');
t(mwh_verify(mwh_sign(['b' => $oid, 'z' => time(), 'q' => 'tg', 'i' => '../x', 's' => 1]), $oid) === null && mwh_verify(mwh_sign(['b' => $oid, 'z' => time() - MWH_TOKEN_TTL - 9, 'q' => 'tg', 'i' => 'c5_1', 's' => 1]), $oid) === null
    && mwh_issue(['provider' => 'tg', 'id' => 'c5_1', 'ext' => 'jpg'], $oid, true) === null, 'Webhook-Beleg: kein fremder Verweis, nicht veraltet, nie über den allgemeinen Weg');

// ---- Speichern
$box = $tmp . '/box'; mkdir($box);
$onPut = null;
$GLOBALS['__ma_sftp'] = function (array $cmds, array $login, int $timeout) use ($box, &$onPut): array {
    $out = '';
    foreach ($cmds as $c) {
        $soft = $c[0] === '-'; $c = ltrim($c, '-');
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $c, $m); $a = array_map('stripcslashes', $m[1]); $v = explode(' ', $c)[0];
        $ok = true;
        if ($v === 'ls' && str_contains($c, '-1a')) $out .= implode("\n", scandir($box)) . "\n";
        elseif ($v === 'ls') { if (is_file("$box/{$a[0]}")) { clearstatcache(); $out .= '-rw-r--r--    1 0 0 ' . filesize("$box/{$a[0]}") . " Jan 1 00:00 {$a[0]}\n"; } else $ok = false; }
        elseif ($v === 'df') $out .= "        Size         Used        Avail       (root)    %Capacity\n  100000000 1 9000000 5 10%\n";
        elseif ($v === 'put') { $ok = copy($a[0], "$box/{$a[1]}"); if ($onPut) $onPut(); }
        elseif ($v === 'rename') $ok = !file_exists("$box/{$a[1]}") && rename("$box/{$a[0]}", "$box/{$a[1]}");
        elseif ($v === 'rm') $ok = @unlink("$box/{$a[0]}");
        if (!$ok && !$soft) return ['rc' => 1, 'out' => $out, 'err' => 'Failure'];
    }
    return ['rc' => 0, 'out' => $out, 'err' => ''];
};
$GLOBALS['__ma_sleep'] = fn() => 0;
$GLOBALS['__ma_local_free'] = 1e12;
$GLOBALS['__ma_belegt'] = $tmp . '/belegt.json';
ma_cfg_store(['uid' => roles_owner_id(), 'host' => 'u1-sub1.your-storagebox.de', 'user' => 'u1-sub1', 'pw' => crypto_encrypt('medien_ablage', 'x'), 'known' => 'x', 'ok' => 1]);
$Go = function (string $m) use ($mode, $oid, $u, $G) { $mode($oid, $m); return $G($u($oid)); };
$last = fn() => $db->query('SELECT * FROM medien_ablage ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$leeren = function () use ($db, $box) { $db->exec('DELETE FROM medien_ablage'); foreach (scandir($box) as $f) if ($f !== '.' && $f !== '..') unlink("$box/$f"); };
$rein = function (string $token, string $m = 'nsfw') use ($u, $oid, $Go, $leeren): array { $leeren(); return ma_add($u($oid), $Go($m), [$token]); };
$files = fn() => array_values(array_diff(scandir($box), ['.', '..']));

t($rein($T($n6['c6_21']), 'sfw')['abgelehnt'] === 1, '18er-Beleg auf der SFW-Seite: nicht eingereiht');
t($rein($T($s5['c5_9']), 'sfw')['neu'] === 1 && $last()['url'] === 'tg:c5_9' && $last()['quelle'] === 'tg', 'eingereiht: nur der Verweis');
ma_run();
t($last()['status'] === 'fertig' && $last()['name'] === $V9 && file_get_contents($box . '/' . $V9) === $mp4 && $files() === [$V9], 'Video ganz über den Dienst geholt und abgelegt');
$mode($oid, 'sfw');
t($holen('c5', 'sfw')['c5_9']['dl']['s'] === true && ma_add($u($oid), $Go('sfw'), [$T($s5['c5_9'])])['schon'] === 1, '„schon gespeichert“ und doppelt erkannt');
t(ma_log($oid, true, 'alle', 0)['liste'][0]['quelle'] === 'Telegram' && !str_contains(json_encode(ma_export($oid)), 'Fuchs'), 'Verlauf/Export: nur Verweis und Name, keine Inhalte');
$rein($T($s5['c5_1'])); file_put_contents($box . '/' . $B1, 'alt'); ma_run();
t($last()['status'] === 'da' && file_get_contents($box . '/' . $B1) === 'alt', 'vorhandene Datei: nie überschrieben');
$rein($T($n6['c6_21'])); ma_run();
t($last()['status'] === 'fertig' && $last()['modus'] === 'nsfw' && $last()['name'] === ma_tg_name('c6_21', 'jpg'), '18er-Bild im 18+-Teil');

$fehl = function (string $token, string $reason, string $name, string $m = 'nsfw') use ($rein, $last, $files) {
    $rein($token, $m); $GLOBALS['__vorher'](); ma_run(); $r = $last();
    t($r['status'] === 'fehler' && str_contains($r['fehler'], $reason) && $files() === [], $name . ' – ' . $r['status'] . ' ' . $r['fehler']);
};
$GLOBALS['__vorher'] = function () use ($auswahl) { $auswahl(['c5' => ['stufe' => '18']]); };
$fehl($T($s5['c5_1']), 'eingestuft', 'auf „18“ umgestuft: nichts in den SFW-Teil', 'sfw');
t($last()['modus'] === 'sfw', '… Eintrag bleibt SFW-Auftrag');
$auswahl();
$rein($T($n5['c5_1'])); $auswahl(['c5' => ['stufe' => '18']]); ma_run();
t($last()['status'] === 'fertig' && $last()['modus'] === 'nsfw', 'umgestuft, aber 18+-Auftrag: in den 18+-Teil');
$GLOBALS['__vorher'] = function () use ($auswahl) { $auswahl([], ['c5']); };
$fehl($T($s5['c5_1']), 'nicht mehr ausgewählt', 'Kanal abgewählt');
$auswahl();
$GLOBALS['__vorher'] = function () use ($warm, $aenderung) { $warm(); $aenderung(['weg' => [1]]); };
$fehl($T($s5['c5_1']), 'nicht (mehr) verfügbar', 'Beitrag gelöscht');
foreach (['Mia ist 15', 'she will be 15', 'kleine lоli'] as $txt) {
    $GLOBALS['__vorher'] = function () use ($warm, $aenderung, $txt) { $warm(); $aenderung(['text' => ['1' => $txt]]); };
    $fehl($T($s5['c5_1']), 'Gesperrt', 'Minderjährigen-Muster beim Ausführen (' . $txt . '), auch für die Besitzerin');
}
$aenderung(); $neubau();
// Drosselung bei der letzten Prüfung: warten, dann später – nie ungeprüft, nie endlos neu laden
$geschlafen = 0; $GLOBALS['__mtg_sleep'] = function (int $s) use (&$geschlafen) { $geschlafen += $s; };
$rein($T($s5['c5_1'])); $warm(); $onPut = fn() => $control('drossel'); ma_run();
t($last()['status'] === 'neu' && (int)$last()['versuche'] === 1 && $files() === [] && $geschlafen === 65 && str_contains(ma_cfg()['wait'], 'Zu viele'), 'Drosselung: gewartet, nichts abgelegt, zählt als Versuch (' . $last()['status'] . ' ' . $geschlafen . ')');
$control(''); ma_run(); ma_run();
t($last()['status'] === 'fehler' && $files() === [], '… nach 3 Versuchen Schluss');
$rein($T($s5['c5_1'])); $GLOBALS['__mtg_sleep'] = function () use ($control) { $control(''); }; ma_run(); $onPut = null;
t($last()['status'] === 'fertig' && $files() === [$B1], 'Drosselung vorbei während des Wartens: abgelegt');
$control(''); unset($GLOBALS['__mtg_sleep']); $leeren();
$rein($T($s5['c5_1']), 'sfw'); $inhalt($jpeg, $mp4); file_put_contents($ctl . '.beim_holen', json_encode(array_replace_recursive($AUS, ['c5' => ['stufe' => '18']]))); ma_run();
t($last()['status'] === 'fehler' && $files() === [], 'Umstufung während des Holens: nicht in den SFW-Teil');
$auswahl(); $warm();
// Bremse direkt nach dem Laden (Dienst plötzlich weg): zählt als Versuch, sonst würde endlos neu geladen
$rein($T($s5['c5_1']), 'sfw'); file_put_contents($ctl . '.socket_weg', ''); ma_run(); $weg = is_file($ctl . '.socket_weg'); rename($sock . '.weg', $sock);
t(!$weg && $last()['status'] === 'neu' && (int)$last()['versuche'] === 1 && $files() === [] && ma_cfg()['wait'] !== '', 'Bremse nach dem Laden zählt als Versuch (' . $last()['status'] . ' ' . $last()['versuche'] . ')');
$auswahl(); $neubau();
$rein($T($s5['c5_1'])); $inhalt(str_pad('<html>', 90000, 'x'), $mp4); ma_run();
t($last()['status'] !== 'fertig' && str_contains($last()['fehler'], 'Keine Bild') && $files() === [], 'falscher Inhalt (MIME): nichts abgelegt');
$rein($T($s5['c5_1'])); $inhalt(substr($jpeg, 0, 5000), $mp4); ma_run();
t($last()['status'] === 'neu' && (int)$last()['versuche'] === 1 && str_contains($last()['fehler'], 'unvollständig') && $files() === [], 'abgebrochene Übertragung: keine halbe Datei, neuer Versuch');
ma_run(); ma_run();
t($last()['status'] === 'fehler' && $files() === [], '… nach 3 Versuchen Fehler');
$inhalt($jpeg, $mp4);
$GLOBALS['__ma_net'] = ['max' => 1000];
$rein($T($s5['c5_1'])); ma_run(); unset($GLOBALS['__ma_net']);
t($last()['status'] === 'fehler' && str_contains($last()['fehler'], 'größer') && $files() === [], 'zu groß: abgelehnt');
$rein($T($s5['c5_1'])); $GLOBALS['__mtg_socket'] = $tmp . '/weg.sock'; ma_run(); $GLOBALS['__mtg_socket'] = $sock;
t($last()['status'] === 'neu' && (int)$last()['versuche'] === 0 && ma_cfg()['wait'] !== '', 'Dienst aus: wartet, zählt nicht');
$held = [mtg_ticket('holen'), mtg_ticket('holen')];
t(mtg_ticket('holen') === null && ($x = mtg_ticket('lang')) !== null, 'eigene Plätze fürs Holen – die Anzeige bleibt frei');
foreach ($held as $h) fclose($h); fclose($x);
$rein($T($n6['c6_21'])); set_setting('discord_nsfw_off', '1'); ma_run();
t($last()['status'] === 'neu' && $files() === [], 'Not-Aus: 18+-Auftrag wartet');
set_setting('discord_nsfw_off', '');
$rein($T($s5['c5_1']), 'sfw'); $onPut = fn() => $auswahl(['c5' => ['stufe' => '18']]); ma_run(); $onPut = null;
t($last()['status'] === 'fehler' && $files() === [], 'Umstufung während der Übertragung: Rest entfernt');
$auswahl();
$rein($T($s5['c5_1'])); $db->prepare('UPDATE medien_ablage SET user_id = ?')->execute([$F]); ma_run();
t($last()['status'] === 'fehler' && $files() === [], 'fremdes Konto am Auftrag: nichts');
$leeren();

// ---- Webhooks
$sent = [];
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $hd, string $b) use (&$sent) {
    if ($m === 'GET') return ['code' => 200, 'headers' => [], 'body' => json_encode(['channel_id' => '900000000000004321', 'guild_id' => '800000000000000001'])];
    $sent[] = $b;
    return ['code' => 200, 'headers' => [], 'body' => '{}'];
};
$tok = str_repeat('Ab1_-x', 11);
$mode($oid, 'nsfw');
mwh_save($u($oid), ['name' => 'Offen', 'url' => "https://discord.com/api/webhooks/111111111111111111/$tok", 'bereich' => 'sfw', 'aktiv' => 1], true);
mwh_save($u($oid), ['name' => 'Spät', 'url' => "https://discord.com/api/webhooks/222222222222222222/$tok", 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], true);
[$hS, $hN] = array_map(fn($r) => (int)$r['id'], mwh_rows($oid));
$neu = function () use ($db) { $db->exec('DELETE FROM mwh_rate'); $db->exec('DELETE FROM mwh_items'); $db->exec('DELETE FROM mwh_jobs'); };
$send = fn(array $tk, int $hk, bool $open = false) => mwh_enqueue($u($oid), ['tokens' => json_encode($tk), 'hooks' => json_encode([$hk]), 'quelle' => 1], $open);
$ok = fn(array $r, bool $open = false) => mwh_confirm($u($oid), $r['job'], $r['bestaetigen']['code'], true, $open);
$grund = fn() => (string)$db->query("SELECT fehler FROM mwh_items ORDER BY id DESC LIMIT 1")->fetchColumn();
$W1 = $s5['c5_1']['wh']; $W18 = $n6['c6_21']['wh'];

$neu(); $mode($oid, 'sfw'); $r = $send([$W1], $hS);
t(($r['bestaetigen']['text'] ?? '') === MWH_CONFIRM_KANAL && $r['bestaetigen']['dateien'] === [['id' => 'c5_1', 'name' => 'Bild 1', 'bild' => 'medien.php?tg=c5_1&k=t']], 'SFW: Bestätigung mit Vorschau verlangt');
mwh_run($oid);
t($sent === [], 'ohne Bestätigung wird nichts gesendet');
t(err(fn() => mwh_confirm($u($oid), $r['job'], $r['bestaetigen']['code'], false, false)) !== '' && err(fn() => mwh_confirm($u($F), $r['job'], $r['bestaetigen']['code'], true, true)) !== '', 'ohne Haken bzw. durch andere: abgelehnt');
$ok($r); mwh_run($oid);
$body = (string)($sent[0] ?? '');
t(count($sent) === 1 && preg_match('/filename="bild-[0-9a-f]{8}\.webp"/', $body) === 1 && !str_contains($body, 'GPSORTSMARKER') && !preg_match('/Fuchsbau|Hallo|#wald|c5_1|tg_|telegram|t\.me|Quelle:|Olga/i', $body),
    'gesendet: zufälliger Name, keine Metadaten, nichts über Kanal, Text, Konto oder Verweis');
t(mwh_sent_today($oid) === 1 && !preg_match('/c5_1|Fuchsbau/', json_encode([mwh_log_view($oid, true), mwh_grau()])), 'Verlauf und Protokoll ohne Verweis');
$sent = [];
t(str_contains(err(fn() => $send([$W18], $hS)), 'SFW') && err(fn() => $send([$W18], $hN, false)) === 'Unbekannter Webhook.', '18er-Kanal: nie an SFW, ohne Tor gar nicht');
$neu(); $mode($oid, 'nsfw'); $r = $send([$W18], $hN, true);
t($r['bestaetigen']['text'] === MWH_CONFIRM_KANAL18 && err(fn() => mwh_confirm($u($oid), $r['job'], $r['bestaetigen']['code'], true, false)) === 'Unbekannte Aktion.', '18+: Text nennt Erwachsene; Bestätigen nur bei offenem Tor');
$ok($r, true); mwh_run($oid);
t(count($sent) === 1, '18er-Bild an den 18+-Webhook');
$sent = []; $neu(); $r = $send([$W1], $hN, true); $ok($r, true); mwh_run($oid);
t(count($sent) === 1, 'sfw-Bild auch an den 18+-Webhook');

$sent = []; $neu(); $r = $send([$W1], $hS); $auswahl(['c5' => ['stufe' => '18']]);
t(str_contains(err(fn() => $ok($r)), 'eingestuft') && $sent === [], 'Umstufen zwischen Einreihen und Bestätigen: Auftrag endet');
$auswahl(); $neu(); $r = $send([$W1], $hS); $ok($r); $auswahl(['c5' => ['stufe' => '18']]); mwh_run($oid);
t($sent === [] && str_contains($grund(), 'eingestuft'), 'Umstufen zwischen Bestätigen und Senden: nichts an SFW');
$auswahl(); $neu(); $r = $send([$W1], $hS); $ok($r); $auswahl([], ['c5']); mwh_run($oid);
t($sent === [] && str_contains($grund(), 'nicht mehr ausgewählt'), 'abgewählt: übersprungen mit Grund');
$auswahl(); $warm(); $neu(); $r = $send([$W1], $hS); $ok($r); $aenderung(['weg' => [1]]); mwh_run($oid);
t($sent === [] && str_contains($grund(), 'verfügbar'), 'Beitrag weg: übersprungen');
$warm(); $neu(); $r = $send([$W1], $hS); $ok($r); $aenderung(['text' => ['1' => 'anderer Text']]); mwh_run($oid);
t($sent === [] && str_contains($grund(), 'geändert'), 'Beitrag nach der Bestätigung geändert: nichts');
$aenderung(['text' => ['1' => 'Mia ist 15']]); $neubau(); $neu();
t(err(fn() => $send([$W1], $hS)) !== '' && (int)$db->query('SELECT COUNT(*) FROM mwh_items')->fetchColumn() === 0, 'Minderjährigen-Muster: nicht einmal eingereiht');
$warm(); $neu(); $r = $send([$W1], $hS); $ok($r); $aenderung(['text' => ['1' => 'she will be 15']]); mwh_run($oid);
t($sent === [] && str_contains($grund(), 'Gesperrt'), '… und beim Senden gesperrt, auch wenn der Dienst noch den alten Stand gemerkt hat');
// Umstufung, während das Bild geholt wird: erst die letzte Prüfung direkt vor dem Senden sieht sie
$warm(); $neu(); $r = $send([$W1], $hS); $ok($r); file_put_contents($ctl . '.beim_holen', json_encode(array_replace_recursive($AUS, ['c5' => ['stufe' => '18']]))); mwh_run($oid);
t($sent === [] && !is_file($ctl . '.beim_holen') && str_contains($grund(), 'eingestuft'), 'Umstufung während des Holens: nichts an SFW');
$auswahl();
// nur der strenge Filter (mwh_kanal_ok) sperrt diesen Text – nicht der allgemeine der Quelle
$aenderung(['text' => ['1' => 'Hallo 7th grade']]); $neubau(); $mode($oid, 'sfw');
$p = $holen('c5', 'sfw')['c5_1'] ?? [];
t(!mtg_blocked('Hallo 7th grade') && !mwh_text_ok('Hallo 7th grade') && isset($p['dl']) && !isset($p['wh']), 'strenger Filter: kein Webhook-Beleg');
$neu();
t(err(fn() => $send([$W1], $hS)) === MWH_GONE && (int)$db->query('SELECT COUNT(*) FROM mwh_items')->fetchColumn() === 0, '… und kein Einreihen mit altem Beleg');
$aenderung(); $neubau(); $neu(); $r = $send([$W1], $hS); $ok($r); $inhalt(substr($jpeg, 0, 5000), $mp4); mwh_run($oid);
t($sent === [] && str_contains($grund(), 'unvollständig'), 'abgebrochene Übertragung: nichts gesendet');
$inhalt(str_pad('<html>', 90000, 'x'), $mp4); $neu(); $r = $send([$W1], $hS); $ok($r); mwh_run($oid);
t($sent === [] && str_contains($grund(), 'Keine Bild'), 'falscher MIME: nichts gesendet');
$inhalt($jpeg, $mp4); $neu();
t(str_contains(err(fn() => $send(array_map(fn($i) => mwh_issue_tg('c5_' . $i, true, $oid)['wh'], range(1, MWH_BOX_MAX + 1)), $hS)), 'Höchstens ' . MWH_BOX_MAX), 'höchstens ' . MWH_BOX_MAX . ' je Auftrag');
$neu(); $r = $send([$W1], $hS); $ok($r); set_setting('discord_nsfw_off', '1');
t(err(fn() => $send([$W1], $hS)) !== '', 'Not-Aus: kein Einreihen');
mwh_run($oid);
t($sent === [], 'Not-Aus: Wartendes wird nicht gesendet');
set_setting('discord_nsfw_off', '');

// Webhook wird während der letzten Prüfung ausgeschaltet: mwh_still danach ist die letzte Sicherung
$aus = $tmp . '/aus.php';
file_put_contents($aus, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $_SERVER["REMOTE_ADDR"] = "127.0.0.1";'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' require "inc/core/pages.php"; site_db()->exec("UPDATE mwh_hooks SET aktiv = 0 WHERE id = ' . $hS . '");');
$sent = []; $mode($oid, 'sfw'); $warm(); $neu(); $r = $send([$W1], $hS); $ok($r);
file_put_contents($ctl . '.beim_nachsehen', json_encode([PHP_BINARY, $aus])); mwh_run($oid);
t($sent === [] && !is_file($ctl . '.beim_nachsehen') && $grund() === 'Webhook ausgeschaltet.', 'während der letzten Prüfung ausgeschaltet: nichts gesendet (' . $grund() . ')');
$db->exec('UPDATE mwh_hooks SET aktiv = 1 WHERE id = ' . $hS);

// doppelte Sicherungen, jede für sich
$mode($oid, 'sfw');
$cur = mtg_current($oid, false, 'c5_1');
$why = ''; try { mwh_prepare(['q' => 'tg', 'i' => 'c5_1', 's' => 1, 'v' => mtg_version($cur['info'])], $u($oid), false, false); } catch (MwhSkip $e) { $why = $e->getMessage(); }
t($why === 'Ohne Bestätigung nicht gesendet.', 'Vorbereiten ohne Bestätigung: abgelehnt');
$neu();
t(err(fn() => mwh_enqueue($u($F), ['tokens' => json_encode([mwh_issue_tg('c5_1', true, $F)['wh']]), 'hooks' => json_encode([$hS])], true)) !== '', 'fremder Haken für andere: abgelehnt');
mwh_save($u($F), ['name' => 'F', 'url' => "https://discord.com/api/webhooks/333333333333333333/$tok", 'bereich' => 'sfw', 'aktiv' => 1], true);
$hF = (int)mwh_rows($F)[0]['id'];
t(err(fn() => mwh_enqueue($u($F), ['tokens' => json_encode([mwh_issue_tg('c5_1', true, $F)['wh']]), 'hooks' => json_encode([$hF])], true)) === 'Unbekannte Aktion.', 'Einreihen durch andere: wie eine unbekannte Aktion');
$why = ''; try { mtg_current($F, false, 'c5_1'); } catch (MtgSkip $e) { $why = $e->getMessage(); }
t($why === 'Nur das Konto der Besitzerin.', 'Prüfung beim Ausführen: nur die Besitzerin');
$v = mtg_version(['medium' => '1', 'stand' => 5] + $cur['info']);
t($v !== mtg_version(['medium' => '2', 'stand' => 5] + $cur['info']) && $v !== mtg_version(['medium' => '1', 'stand' => 6] + $cur['info']) && isset($cur['info']['medium'], $cur['info']['stand']), 'Fassung: auch Medien-Kennung und Bearbeitungszeit');
t(!empty(mtg_current($oid, false, 'c5_1', true)['info']['frisch']), 'frische Prüfung: vom Dienst bestätigt');

// neue Texte stehen nur im Datenblock der Besitzerin
$texte = [MWH_CONFIRM_KANAL, MWH_CONFIRM_KANAL18, MWH_CONFIRM_MIX, MTG_KANAL_WEG, MTG_WEG];
$jF2 = $login($F);
foreach (['sfw', 'nsfw'] as $m) {
    $mode($F, $m); $mode($oid, $m); $jO = $login($oid);
    $hf = req('/medien.php', $jF2)['body']; $ho = req('/medien.php', $jO)['body'];
    $da = fn(string $h) => array_values(array_filter($texte, fn($x) => str_contains($h, $x)));
    t(str_contains($hf, 'mwhData') && $da($hf) === [] && count($da($ho)) === ($m === 'nsfw' ? 5 : 3), "Texte zur Kanal-Weitergabe nur für die Besitzerin ($m)");
}

// über die Seite: Besitzerin mit Belegen
$jO = $login($oid); $mode($oid, 'sfw'); $aenderung(); $neubau();
$p = json_decode(req('/medien.php', $jO, ['act' => 'search', 'provider' => 'tg', 'folder' => 'c5'])['body'], true);
t(!empty($p['posts'][0]['dl']['f']) && !empty($p['posts'][1]['wh']), 'Aktion (Besitzerin): Beiträge mit Belegen');
$mode($oid, 'nsfw');
$p = json_decode(req('/medien.php', $jO, ['act' => 'search', 'provider' => 'tg', 'folder' => 'c6'])['body'], true);
t(!empty($p['posts'][0]['dl']['f']) && ($p['posts'][0]['whs'] ?? null) === 0, 'Aktion (Besitzerin, NSFW): Belege bleiben erhalten');

// ---------------------------------------------------------------- Entzug
uperm_revoke($u($oid), $F, MTG_PERM, $web);
t(!mtg_has_perm($u($F)) && !mtg_still_may($F, 'sfw'), 'Entzug wirkt sofort');

ob_end_flush();
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
