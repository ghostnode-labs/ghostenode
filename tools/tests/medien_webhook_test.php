<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia-Webhooks (inc/modules/medien_webhook.php): Einzelrecht, Liste, geheime Adresse, SFW/18+-Trennung, Minderjährigenschutz,
 * Senden (Attrappe statt Discord und Bilder-Seiten, nie echte Adressen oder Netz), Bremse, 429/404/Weiterleitung, Abbrechen, Not-Aus,
 * Entzug, Seite, Export, Kontolöschung.
 *   php tools/tests/medien_webhook_test.php   ·   php tools/ci/my.php tools/tests/medien_webhook_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnwh-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
touch(SV_SUPERUSERS_FILE);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/medien_webhook.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/adult94.php';
require_once $root . '/inc/modules/botlink.php';
require_once $root . '/inc/core/viewonly.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp);
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (NsfwError | RoleDenied $e) { return $e->getMessage() ?: 'Fehler'; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 44 && !array_diff(['mwh_hooks', 'mwh_jobs', 'mwh_items', 'mwh_log'], db_tables($db)), 'Migration 44: Tabellen (' . $engine . ')');

function mwh_prepare_fails(array $pl, array $u): bool { try { mwh_prepare($pl, $u, true); return false; } catch (MwhSkip $e) { return true; } }

// ---------- Konten: O Besitzerin, F Freundin (Recht), H ohne Recht, SU RootAdmin ohne Einzelrecht
$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('who' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['WH' . $tag]); $r18 = (int)$db->lastInsertId();
foreach (['nsfw.browse', 'media.browse'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r18, $p]);
$F = auth_create('whf' . $tag, 'Test-Passwort-123!', $r18, 'Frieda');
$H = auth_create('whh' . $tag, 'Test-Passwort-123!', $r18, 'Hans');
$SU = auth_create('whsu' . $tag, 'Test-Passwort-123!', 1, 'Root');
file_put_contents(SV_SUPERUSERS_FILE, "whsu$tag\n");
test_2fa_account($oid); test_2fa_account($SU);
$web = ['via' => 'web'];
$u = fn(int $id) => user_load($id);
$vids = [];
$verify = function (int $uid) use (&$vids) {
    $vid = 'usr_' . substr(md5('wh' . $uid), 0, 8) . '-1111-2222-3333-444444444444';
    $vids[$uid] = $vid;
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $vid, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$vid]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, 'VR' . $uid, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
    set_setting('nsfw_age_' . $uid, date('c'));
};
foreach ([$oid, $F, $H, $SU] as $id) $verify($id);
set_setting('discord_nsfw_off', '');

// ---------- Rechte
$P = MWH_PERM;
t(isset(PERMISSIONS[$P]) && in_array($P, ROLE_SINGLE_ONLY_PERMS, true) && in_array($P, ROLE_GREY_PERMS, true) && in_array($P, ROLE_OWNER_GRANT_PERMS, true) && in_array($P, UPERM_PLAIN, true) && isset(ROLE_PERM_TITLES[$P], PERMISSION_META[$P]), 'Recht in allen Listen');
t((int)$db->query("SELECT COUNT(*) FROM role_permissions WHERE permission = '$P'")->fetchColumn() === 0 && !in_array($P, role_permissions(1, true), true), 'keine Rolle, auch nicht Admin');
t(!in_array($P, $u($SU)['permissions'], true) && !roles_can_grant($u($SU), $P) && !uperm_visible($u($SU), $P) && err(fn() => uperm_grant($u($SU), $F, $P, null, '', $web)) !== '', 'RootAdmin: hat, sieht und vergibt es nicht');
t(mwh_may($u($oid)) && !mwh_may($u($SU)) && !mwh_may($u($F)) && !mwh_may(null), 'Besitzerin ja; RootAdmin, Freundin ohne Recht, Gast nein');
uperm_grant($u($oid), $F, 'grauzone.gruppe', null, '', $web);   // Grauzone: für andere nur mit Grauzonen-Gruppe
uperm_grant($u($oid), $F, $P, null, 'Test', $web);
t(mwh_may($u($F)) && !mwh_may($u($H)), 'einzeln vergeben: nur dieses Konto');
$pv = $u($oid); $pv['preview'] = ['role' => 'Mitglied'];
$pf = $u($F); $pf['preview'] = ['role' => 'Mitglied'];
t(!mwh_may($pv) && !mwh_may($pf), '„Ansicht als Rolle“: nie');
$vo = true; foreach (['wh_list', 'wh_save', 'wh_send', 'wh_test', 'wh_status', 'wh_delete', 'wh_log'] as $a) $vo = $vo && !vo_allowed('medien.php', $a, ['act' => $a], []);
t($vo, '„Ansicht als Rolle“: keine Aktion (kein Senden, keine Liste)');

// ---------- Adressen
$tok = str_repeat('Ab1_-x', 11);
$z = mwh_ziel();
$ok = true;
foreach (["https://discord.com/api/webhooks/123456789012345678/$tok", "https://discordapp.com/api/v10/webhooks/123456789012345678/$tok", "https://ptb.discord.com/api/webhooks/123456789012345678/$tok?thread_id=223456789012345678",
    "https://canary.discord.com/api/webhooks/123456789012345678/$tok"] as $x) $ok = $ok && $z->parse($x) !== null;
t($ok, 'gültige Discord-Adressen');
foreach (['', "http://discord.com/api/webhooks/123456789012345678/$tok", "https://discord.com.evil.example/api/webhooks/123456789012345678/$tok", "https://evil.example/api/webhooks/123456789012345678/$tok",
    "https://discord.com:444/api/webhooks/123456789012345678/$tok", "https://a@discord.com/api/webhooks/123456789012345678/$tok", "https://discord.com/api/webhooks/123456789012345678/$tok#x",
    "https://discord.com/api/webhooks/123456789012345678/$tok?wait=true", "https://discord.com/api/webhooks/123456789012345678/$tok/slack", "https://discord.com/api/webhooks/1/$tok",
    "https://discord.com/api/webhooks/123456789012345678/kurz", "https://discord.com/api/channels/123456789012345678/messages", "https://discord.com/api/webhooks/123456789012345678/$tok\n",
    "https://discord.com@evil.example/api/webhooks/123456789012345678/$tok", "https://discord.com/api/webhooks/123456789012345678/$tok?thread_id=1"] as $x)
    t($z->parse($x) === null || $x === "https://discord.com/api/webhooks/123456789012345678/$tok\n", 'abgelehnt: ' . json_encode(substr($x, 0, 60)));

// ---------- Attrappe (Discord + Bilder-Seiten), nie Netz
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$png = (function () { $i = imagecreatetruecolor(40, 30); imagefill($i, 0, 0, imagecolorallocate($i, 10, 200, 30)); ob_start(); imagepng($i); return (string)ob_get_clean(); })();
$jpg = (function () {
    $i = imagecreatetruecolor(40, 30); ob_start(); imagejpeg($i, null, 90); $j = (string)ob_get_clean();
    $exif = "Exif\0\0GPSORTSMARKER";   // EXIF-Abschnitt mit erkennbarem Inhalt direkt nach dem Start
    return substr($j, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($j, 2);
})();
$S = 'https://static1.e621.net/data/';
$posts = [
    'e926:1' => ['rating' => 's', 'tags' => ['wolf'], 'ext' => 'png'], 'e926:2' => ['rating' => 's', 'tags' => ['fox'], 'ext' => 'jpg'],
    'e926:3' => ['rating' => 's', 'tags' => ['cub', 'wolf'], 'ext' => 'png'], 'e926:4' => ['rating' => 's', 'tags' => ['wolf'], 'ext' => 'png', 'url' => 'https://evil.example/x.png'],
    'e621:5' => ['rating' => 'e', 'tags' => ['wolf'], 'ext' => 'png'], 'e621:6' => ['rating' => 'e', 'tags' => ['young'], 'ext' => 'png'],
    'e926:7' => ['rating' => '', 'tags' => ['wolf'], 'ext' => 'png'], 'e926:8' => ['rating' => 's', 'tags' => ['bear'], 'ext' => 'png'],
];
$img = ['png' => $png, 'jpg' => $jpg];
$sent = []; $discord = ['get' => null, 'post' => null]; $seen = [];
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $hd, string $b) use (&$posts, &$sent, &$discord, &$seen, $img, $S) {
    $seen[] = $m . ' ' . $url;
    $host = (string)parse_url($url, PHP_URL_HOST);
    if (str_ends_with($host, 'discord.com') || str_ends_with($host, 'discordapp.com')) {
        if ($m === 'GET') {
            if ($discord['get'] !== null) return ($discord['get'])($url);
            return ['code' => 200, 'headers' => [], 'body' => json_encode(['channel_id' => '900000000000004321', 'guild_id' => '800000000000000001'])];
        }
        $sent[] = ['url' => $url, 'headers' => $hd, 'body' => $b];
        if ($discord['post'] !== null) return ($discord['post'])($url);
        return ['code' => 200, 'headers' => [], 'body' => '{}'];
    }
    if (str_contains($url, '/posts.json')) {
        $p = str_contains($host, 'e926') ? 'e926' : 'e621';
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $list = [];
        if (preg_match('/(?:^| )id:(\d+)/', (string)($q['tags'] ?? ''), $mm) && isset($posts[$p . ':' . $mm[1]])) {
            $x = $posts[$p . ':' . $mm[1]];
            $u = $x['url'] ?? $S . $mm[1] . '.' . $x['ext'];
            $list[] = ['id' => (int)$mm[1], 'rating' => $x['rating'], 'tags' => $x['tags'], 'flags' => ['deleted' => false], 'stats' => ['score' => ['total' => 1], 'fav_count' => 0], 'sources' => [],
                'files' => ['meta' => ['ext' => $x['ext']], 'original' => ['url' => $u, 'width' => 40, 'height' => 30], 'sample' => ['jpg' => $S . 's' . $mm[1] . '.jpg'], 'preview' => ['jpg' => $S . 'p' . $mm[1] . '.jpg'], 'video' => ['has' => false]]];
        }
        return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode($list)];
    }
    if (str_starts_with($url, $S) && preg_match('/\.(png|jpg)$/', $url, $mm)) return ['code' => 200, 'headers' => ['content-type' => 'image/' . $mm[1]], 'body' => $img[$mm[1]]];
    return ['code' => 404, 'headers' => [], 'body' => ''];
};
$clock = time(); $GLOBALS['__mwh_now'] = $clock;
$tick = function (int $s = 61) use (&$clock) { $clock += $s; $GLOBALS['__mwh_now'] = $clock; };

// ---------- Liste
$np = function () { site_db()->exec("DELETE FROM mwh_rate WHERE k LIKE 'p%'"); };   // Begrenzung für Speichern/Testen zurücksetzen
$uF = $u($F);
$tokS = str_repeat('GeheimSFW_', 7); $tokN = str_repeat('GeheimNSFW', 7); $tokN2 = str_repeat('GeheimZwei', 7);
$urlS = "https://discord.com/api/webhooks/111111111111111111/$tokS"; $urlN = "https://discord.com/api/webhooks/222222222222222222/$tokN";
$np();
t(err(fn() => mwh_save($uF, ['name' => 'X', 'url' => 'https://evil.example/api/webhooks/1/x', 'bereich' => 'sfw'], true)) !== '', 'falscher Host beim Speichern abgelehnt');
$np();
t(err(fn() => mwh_save($uF, ['name' => 'N', 'url' => $urlN, 'bereich' => 'nsfw', 'aktiv' => 1], true)) !== '', '18+-Webhook ohne Pflicht-Haken abgelehnt');
$np();
t(err(fn() => mwh_save($uF, ['name' => 'N', 'url' => $urlN, 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], false)) !== '', 'Tor zu: 18+-Bereich nicht anlegbar');
$np();
mwh_save($uF, ['name' => 'Allgemein', 'url' => $urlS, 'bereich' => 'sfw', 'aktiv' => 1, 'absender' => 'Bilderbote'], true);
$np();
mwh_save($uF, ['name' => 'Zauberwald', 'url' => $urlN, 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], true);
$rows = mwh_rows($F);
$hS = (int)$rows[0]['id']; $hN = (int)$rows[1]['id'];
t(count($rows) === 2 && !str_contains(json_encode($rows), 'Geheim') && str_starts_with($rows[0]['adresse'], 'gcm:') && $rows[0]['ende'] === '4321', 'Adresse verschlüsselt, nur die letzten 4 Zeichen der Kanal-Kennung');
t(!str_contains(json_encode(mwh_list($F, true)), 'Geheim') && !str_contains(json_encode(mwh_list($F, true)), 'gcm:') && mwh_list($F, true)[0]['maske'] === '…4321', 'Anzeige ohne Adresse');
t(count(mwh_list($F, false)) === 1 && !str_contains(json_encode(mwh_list($F, false)), 'Zauberwald'), 'Tor zu: 18+-Eintrag nicht in der Liste');
$np();
t(err(fn() => mwh_delete($uF, $hN, false)) === 'Unbekannter Webhook.' && err(fn() => mwh_test($uF, $hN, false)) === 'Unbekannter Webhook.'
    && err(fn() => mwh_save($uF, ['id' => $hN, 'name' => 'x', 'bereich' => 'sfw'], false)) === 'Unbekannter Webhook.', 'Tor zu: 18+-Eintrag wie nicht vorhanden');
$uO = $u($oid);
$np();
t(err(fn() => mwh_save($uO, ['id' => $hS, 'name' => 'x', 'bereich' => 'sfw'], true)) === 'Unbekannter Webhook.' && err(fn() => mwh_delete($uO, $hS, true)) === 'Unbekannter Webhook.'
    && err(fn() => mwh_test($uO, $hS, true)) === 'Unbekannter Webhook.' && count(mwh_rows($F)) === 2, 'fremde Webhook-Nummer (auch für die Besitzerin)');
$np();
mwh_save($uF, ['id' => $hS, 'name' => 'Allgemein 2', 'bereich' => 'sfw', 'aktiv' => 1, 'absender' => 'Bilderbote'], false);
t(mwh_rows($F)[0]['name'] === 'Allgemein 2' && mwh_target(mwh_rows($F)[0])['url'] === $urlS, 'Bearbeiten ohne Adresse behält sie');
$np();
t(err(fn() => mwh_save($uF, ['name' => 'x', 'url' => $urlS, 'bereich' => 'sfw', 'absender' => 'Discord Bot'], true)) !== '', 'verbotener Absendername');
mwh_move($F, $hN, -1, true);
t((int)mwh_list($F, true)[0]['id'] === $hN, 'Reihenfolge ändern'); mwh_move($F, $hN, 1, true);
$np();
for ($i = count(mwh_rows($F)); $i < MWH_MAX; $i++) { $tick(); mwh_save($uF, ['name' => 'f' . $i, 'url' => 'https://discord.com/api/webhooks/' . (400000000000000000 + $i) . '/' . $tokS, 'bereich' => 'sfw', 'aktiv' => 1], true); }
$tick(700);
$np();
t(err(fn() => mwh_save($uF, ['name' => 'zuviel', 'url' => 'https://discord.com/api/webhooks/499999999999999999/' . $tokS, 'bereich' => 'sfw'], true)) !== '' && count(mwh_rows($F)) === MWH_MAX, 'höchstens 50');
$db->prepare("DELETE FROM mwh_hooks WHERE user_id = ? AND name LIKE 'f%'")->execute([$F]);
$sent = [];
$np();
$r = mwh_test($uF, $hS, false);
t(!$r['bad'] && count($sent) === 1 && str_contains($sent[0]['body'], 'Testnachricht') && str_contains($sent[0]['body'], '"allowed_mentions":{"parse":[]}') && in_array('Content-Type: application/json', $sent[0]['headers'], true), 'Testnachricht: nur Text, ohne Erwähnungen');

// ---------- Belege
$mk = fn(string $p, int $id, string $rr) => ['key' => $p . ':' . $id, 'provider' => $p, 'id' => (string)$id, 'url' => $S . $id . '.png', 'sample' => $S . 's' . $id . '.jpg', 'preview' => $S . 'p' . $id . '.jpg', 'ext' => 'png', 'video' => false,
    'rating' => $rr === 's' ? 's' : 'e', 'rr' => $rr, 'tags' => ['wolf'], 'artists' => [], 'page' => '', 'title' => ''];
$beleg = fn(string $p, int $id, int $uid, string $rr = 's', bool $trusted = true) => mwh_issue($mk($p, $id, $rr), $uid, $trusted)['wh'] ?? '';
$T1 = $beleg('e926', 1, $F); $T2 = $beleg('e926', 2, $F); $T5 = $beleg('e621', 5, $F, 'e'); $T7 = $beleg('e926', 7, $F, '', true);
t($T1 !== '' && mwh_verify($T1, $F)['s'] === 1 && mwh_verify($T5, $F)['s'] === 0 && mwh_verify($T7, $F)['s'] === 0, 'Beleg: SFW nur bei bestandener SFW-Prüfung; unbekannte Einstufung zählt als 18+');
t(mwh_issue($mk('e926', 1, 's'), $F, false)['whs'] === 0 && mwh_issue($mk('reddit', 1, 's'), $F, true) === null && mwh_issue(['video' => true] + $mk('e926', 1, 's'), $F, true) === null
    && mwh_issue($mk('strip', 1, 's'), $F, true) === null && mwh_issue($mk('youtube', 1, 's'), $F, true) === null && mwh_issue($mk('waifuim', 1, 's'), $F, false) === null, 'keine Belege für GhostStrip/YouTube/Reddit/Videos; ungeprüfte Angaben nie SFW');
[$b64, $sig] = explode('.', $T1);
$forged = rtrim(strtr(base64_encode(json_encode(['b' => $F, 'z' => $clock, 'q' => 'e926', 'i' => '1', 's' => 1])), '+/', '-_'), '=') . '.' . $sig;
t(mwh_verify($T1, $oid) === null && mwh_verify($forged . 'x', $F) === null && mwh_verify('https://evil.example/a.png', $F) === null, 'fremder, gefälschter oder freier Beleg abgelehnt');
$send = fn(array $tk, array $hk, array $x = [], bool $open = true) => mwh_enqueue($u($F), ['tokens' => json_encode($tk), 'hooks' => json_encode($hk), 'quelle' => 1] + $x, $open);
t(err(fn() => $send(['https://evil.example/a.png'], [$hS])) !== '', 'manipulierte Bild-Adresse: abgelehnt');
t(str_contains(err(fn() => $send([$T5], [$hS])), 'SFW') && str_contains(err(fn() => $send([$T1, $T5], [$hS, $hN])), 'SFW') && str_contains(err(fn() => $send([$T7], [$hS])), 'SFW'), '18+ und unbekannt an SFW-Webhook abgelehnt');
t(err(fn() => $send([$T5], [$hN], [], false)) === 'Unbekannter Webhook.' && err(fn() => $send([$T1], [999999])) === 'Unbekannter Webhook.', 'Tor zu bzw. fremde Nummer beim Senden');
t(err(fn() => $send([$T1], [$hS], ['text' => str_repeat('a', 1501)])) !== '' && (int)$db->query('SELECT COUNT(*) FROM mwh_items')->fetchColumn() === 0, 'Text höchstens 1500; nichts eingereiht');

// ---------- Senden
$sent = []; $tick();
$r = $send([$T1, $T2], [$hS, $hN], ['text' => 'Hallo @everyone', 'spoiler' => 1]);
mwh_run($F);
$J = mwh_jobs($F, true)[0];
t($J['status'] === 'fertig' && $J['gesendet'] === 4 && $J['fehler'] === 0 && count($sent) === 2, 'SFW an SFW- und 18+-Webhook: 2 Nachrichten, 4 Bilder');
$b = $sent[0]['body'];
t(str_contains($sent[0]['url'], '?wait=true') && str_contains($b, 'name="payload_json"') && str_contains($b, 'filename="SPOILER_e926_1.webp"') && str_contains($b, 'name="files[1]"')
    && str_contains($b, '"allowed_mentions":{"parse":[]}') && str_contains($b, '"username":"Bilderbote"') && str_contains($b, 'Hallo @everyone') && str_contains($b, 'Quelle: <https://e926.net/posts/1>'), 'Datei-Upload mit Spoiler, Absender, Text, Quelle, Erwähnungen aus');
t(!str_contains($b, 'GPSORTSMARKER') && !str_contains($b, $S) && str_contains($b, 'RIFF'), 'Metadaten entfernt, kein Hotlink, echte Bilddaten');
t((int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE daten <> ''")->fetchColumn() === 0, 'erledigte Einträge ohne Belegdaten');
$sent = []; $tick();
$send([$T5], [$hN]); mwh_run($F);
t(count($sent) === 1 && mwh_jobs($F, true)[0]['gesendet'] === 1 && str_contains($sent[0]['url'], '222222222222222222'), '18+-Bild nur an den 18+-Webhook');
t(count(mwh_jobs($F, false)) === 0 && count(mwh_log_view($F, false)) === 1 && !str_contains(json_encode(mwh_log_view($F, false)), 'Zauberwald') && count(mwh_log_view($F, true)) === 3, 'Verlauf und Aufträge: 18+ nur bei offenem Tor');

// Ziel nachträglich auf 18+ gestellt: sein Name steht nicht in der SFW-Ansicht des alten SFW-Auftrags
$np();
mwh_save($uF, ['name' => 'Wechselziel', 'url' => "https://discord.com/api/webhooks/666666666666666666/$tokS", 'bereich' => 'sfw', 'aktiv' => 1], true);
$hW = (int)$db->query("SELECT id FROM mwh_hooks WHERE name = 'Wechselziel'")->fetchColumn();
$job = $send([$T1], [$hW])['job'];
$vorher = str_contains(json_encode(mwh_jobs($F, false)), 'Wechselziel');
$np();
mwh_save($uF, ['id' => $hW, 'name' => 'Wechselziel', 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], true);
$J = mwh_jobs($F, false);
t($vorher && ($J[0]['id'] ?? 0) === $job && !str_contains(json_encode($J), 'Wechselziel') && str_contains(json_encode(mwh_jobs($F, true)), 'Wechselziel'), 'später auf 18+ gestelltes Ziel: Name nicht in der SFW-Ansicht');
foreach (['mwh_items WHERE job_id' => $job, 'mwh_jobs WHERE id' => $job, 'mwh_hooks WHERE id' => $hW] as $w => $v) $db->exec("DELETE FROM $w = $v");

// ---------- erneute Prüfung beim Senden
$sent = []; $tick();
$send([$beleg('e926', 8, $F)], [$hS]); $posts['e926:8']['rating'] = 'e'; mwh_run($F);
t($sent === [] && mwh_jobs($F, true)[0]['fehler'] === 1, 'Einstufung beim Senden frisch: nicht mehr SFW → nicht an SFW-Webhook');
$posts['e926:8']['rating'] = 's';
foreach (['e926:3 SFW-Ziel' => [$beleg('e926', 3, $F), $hS], 'e621:6 18+-Ziel' => [$beleg('e621', 6, $F, 'e'), $hN]] as $k => [$tk, $hk]) {
    $sent = []; $tick(); $send([$tk], [$hk]); mwh_run($F);
    t($sent === [] && mwh_jobs($F, true)[0]['fehler'] === 1, 'Minderjährigenschutz (' . $k . ')');
}
$own = $u($oid);
$np();
mwh_save($own, ['name' => 'O18', 'url' => "https://discord.com/api/webhooks/333333333333333333/$tokN2", 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], true);
$hO = (int)mwh_rows($oid)[0]['id'];
$sent = []; $tick(); $GLOBALS['__nsfw_owner_free'] = true; set_setting('media_owner_filter_' . $oid, '0');
mwh_enqueue($own, ['tokens' => json_encode([$beleg('e621', 6, $oid, 'e')]), 'hooks' => json_encode([$hO])], true); mwh_run($oid);
t($sent === [] && mwh_jobs($oid, true)[0]['fehler'] === 1 && $GLOBALS['__nsfw_owner_free'] === true, 'Minderjährigenschutz gilt auch für die Besitzerin ohne Inhaltsfilter');
unset($GLOBALS['__nsfw_owner_free']);
$sent = []; $tick(); $send([$beleg('e926', 4, $F)], [$hN]); mwh_run($F);
t($sent === [] && mwh_jobs($F, true)[0]['fehler'] === 1 && !array_filter($seen, fn($x) => str_contains($x, 'evil.example')), 'fremder Bild-Rechner der Quelle wird nie abgerufen');

// ---------- Größe
$big = mwh_image($png);
t($big['mime'] === 'image/webp' && err(fn() => null) === '', 'Bild neu kodiert (WebP)');
$m = ''; try { mwh_image('<svg xmlns="http://www.w3.org/2000/svg"/>'); } catch (MwhSkip $e) { $m = $e->getMessage(); }
t($m !== '', 'keine Bilddatei: abgelehnt (echte Typprüfung)');
$gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff" . "!\xfe\x0bGPSKOMMENTAR\x00" . ",\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
$gif = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff" . "!\xfe\x0cGPSKOMMENTAR\x00" . ",\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
$g = mwh_image($gif);
t($g['ext'] === 'gif' && !str_contains($g['data'], 'GPSKOMMENTAR'), 'GIF ohne Kommentare');
$webp = 'RIFF' . pack('V', 4 + 18 + 14) . 'WEBP' . 'VP8X' . pack('V', 10) . "\x0e" . str_repeat("\0", 9) . 'EXIF' . pack('V', 6) . 'ORTGPS';
t(!str_contains((string)mwh_webp_strip($webp), 'ORTGPS') && mwh_webp_strip('RIFFxxxx') === null, 'bewegtes WebP: EXIF-Abschnitt entfernt');

// ---------- echter Weg: SFW-Suche → Beleg; Favoriten; zu groß
$raw = medien_sfw_filter([$mk('e926', 1, 's')]);
$an = mwh_annotate($raw, $F, true);
t(($an[0]['whs'] ?? 0) === 1 && ($an[0]['wh'] ?? '') !== '', 'SFW-Suchtreffer bekommt einen SFW-Beleg');
$fav = $mk('e926', 1, 's'); $fav['sig'] = medien_sfw_sig($fav);
t(mwh_annotate([$fav], $F, false)[0]['whs'] === 1 && mwh_annotate([$mk('e926', 1, 's')], $F, false)[0]['whs'] === 0
    && !isset(mwh_annotate([['provider' => 'waifupics', 'id' => 'abc', 'url' => 'https://i.waifu.pics/a.png', 'ext' => 'png'] ], $F, false)[0]['wh']), 'Favoriten: SFW nur mit Signatur; Quellen ohne Abfrage gar nicht');
$sent = []; $tick();
$discord['post'] = function () use (&$sent) { return substr_count($sent[count($sent) - 1]['body'], 'filename="') > 1 ? ['code' => 413, 'headers' => [], 'body' => ''] : ['code' => 200, 'headers' => [], 'body' => '{}']; };
$send([$T1, $T2], [$hS]); mwh_run($F);
t(count($sent) === 3 && mwh_jobs($F, true)[0]['gesendet'] === 2, '413 bei mehreren Dateien: einzeln erneut');
$discord['post'] = null;
$big = imagecreatetruecolor(2600, 2600);
for ($y = 0; $y < 2600; $y++) for ($x = 0; $x < 2600; $x++) imagesetpixel($big, $x, $y, mt_rand(0, 0xffffff));
ob_start(); imagepng($big, null, 1); $noise = (string)ob_get_clean(); imagedestroy($big);
$sm = mwh_image($noise);
t(strlen($noise) > MWH_FILE && strlen($sm['data']) <= MWH_FILE, 'über 10 MB: verkleinert (' . round(strlen($noise) / 1048576) . ' → ' . round(strlen($sm['data']) / 1048576, 1) . ' MB)');
unset($noise, $sm);

// ---------- Bremse, 429, 404, Weiterleitung
$sent = []; $tick();
for ($i = 0; $i < 7; $i++) $send([$T1], [$hS]);
mwh_run($F);
t(count($sent) === 5, 'höchstens 5 Nachrichten in 5 Sekunden je Webhook (' . count($sent) . ')');
$tick(6); mwh_run($F);
t(count($sent) === 7, 'danach weiter');
$h = mwh_row($F, $hS, true); mwh_rate_set('w' . $h['wid'], array_map(fn($i) => $clock - 59 + $i, range(0, 29)), 0);
t(mwh_wait_until($h) > $clock, 'höchstens 30 je Minute');
$sent = []; $tick();
$discord['post'] = fn() => ['code' => 429, 'headers' => ['retry-after' => '30'], 'body' => '{"retry_after":30}'];
$send([$T1], [$hS]); mwh_run($F); mwh_run($F);
t(count($sent) === 1 && mwh_jobs($F, true)[0]['offen'] === 1 && mwh_rate('w' . mwh_row($F, $hS, true)['wid'])['sperre'] >= $clock + 30, '429: Retry-After beachtet, kein zweiter Versuch davor');
$discord['post'] = null; $tick(31); mwh_run($F);
t(count($sent) === 2 && mwh_jobs($F, true)[0]['gesendet'] === 1, 'nach der Wartezeit gesendet');
$sent = []; $tick(); $seen = [];
$discord['post'] = fn() => ['code' => 302, 'headers' => ['location' => 'https://evil.example/steal'], 'body' => ''];
$send([$T1], [$hS]); mwh_run($F);
t(count($sent) === 1 && !array_filter($seen, fn($x) => str_contains($x, 'evil.example')) && mwh_jobs($F, true)[0]['fehler'] === 1, 'Weiterleitung wird nie verfolgt');
$sent = []; $tick();
$discord['post'] = fn() => ['code' => 404, 'headers' => [], 'body' => '{"message":"Unknown Webhook"}'];
$send([$T1, $T2], [$hS]); $send([$T1], [$hS]); mwh_run($F);
$h = mwh_row($F, $hS, true);
t(count($sent) === 1 && (int)$h['aktiv'] === 0 && str_contains($h['fehler'], 'ausgeschaltet') && mwh_jobs($F, true)[0]['offen'] === 0 && mwh_jobs($F, true)[1]['offen'] === 0, '404: Webhook aus, Wartendes beendet, Grund sichtbar');
t(err(fn() => $send([$T1], [$hS])) !== '', 'ausgeschaltet: kein Senden');
$discord['post'] = null;
$np();
mwh_save($uF, ['id' => $hS, 'name' => 'Allgemein 2', 'bereich' => 'sfw', 'aktiv' => 1], true);

// ---------- Alterskennzeichnung über den GhostBot
set_setting('botsso_url', 'https://bot.example.org'); set_setting('botsso_secret', crypto_encrypt('botsso', str_repeat('k', 48)));
$bot = ['channels' => [['id' => '900000000000004321', 'name' => 'x', 'nsfw' => false]]]; $asked = [];
$GLOBALS['botlink_transport'] = function (string $url, string $body) use (&$bot, &$asked) { $asked[] = json_decode($body, true); return [200, json_encode($bot)]; };
$sent = []; $tick(); $send([$T1], [$hN]); mwh_run($F);
t($sent === [] && $asked && $asked[0]['a'] === 'channels' && $asked[0]['guild'] === '800000000000000001' && str_contains(mwh_row($F, $hN, true)['fehler'], 'nicht altersbeschränkt'), 'Bot meldet „nicht altersbeschränkt“: abgelehnt');
$np();
t(err(fn() => mwh_test($uF, $hN, true)) !== '' && $sent === [], 'auch die Testnachricht');
$bot['channels'][0]['nsfw'] = true; $tick();
t((int)mwh_row($F, $hN, true)['alter_ok'] === 0, '„nicht altersbeschränkt“ löscht die Bestätigung');
$np(); mwh_save($uF, ['id' => $hN, 'name' => 'Zauberwald', 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], true);
$send([$T1], [$hN]); mwh_run($F);
t(count($sent) === 1 && mwh_jobs($F, true)[0]['hinweis'] === '', 'altersbeschränkt: gesendet');
$bot['channels'] = []; $sent = []; $tick(); $send([$T1], [$hN]); mwh_run($F);
t(count($sent) === 1 && str_contains(mwh_jobs($F, true)[0]['hinweis'], 'nicht prüfbar'), 'Bot nicht auf dem Server: erlaubt mit Hinweis „nicht prüfbar“');
$asked = []; $sent = []; $tick(); $send([$T1], [$hS]); mwh_run($F);
t($asked === [] && count($sent) === 1, 'SFW-Ziel: keine Bot-Frage');

// ---- Bestätigung bei „nicht prüfbar“: einmal beim Anlegen, mit Zeitpunkt gespeichert
$at = fn(int $id) => (int)mwh_row($F, $id, true)['alter_ok'];
$first = $at($hN);
t($first > 0 && $at($hS) === 0, 'Bestätigung mit Zeitpunkt gespeichert (nur 18+-Ziel)');
$np();
$tick(); mwh_save($uF, ['id' => $hN, 'name' => 'Zauberwald', 'bereich' => 'nsfw', 'aktiv' => 1], true);
t($at($hN) === $first, 'Umbenennen verlangt sie nicht erneut');
$db->prepare('UPDATE mwh_hooks SET alter_ok = 0 WHERE id = ?')->execute([$hN]);
$bot['channels'] = []; $sent = []; $tick(); $send([$T1], [$hN]); mwh_run($F);
t($sent === [] && mwh_jobs($F, true)[0]['offen'] === 0 && str_contains(mwh_jobs($F, true)[0]['grund'], 'bestätigen'), 'nicht prüfbar ohne gespeicherte Bestätigung: nicht gesendet');
$np();
t(str_contains(err(fn() => mwh_test($uF, $hN, true)), 'bestätigen') && $sent === [], 'auch keine Testnachricht');
$np();
t(err(fn() => mwh_save($uF, ['id' => $hN, 'name' => 'Zauberwald', 'bereich' => 'nsfw', 'aktiv' => 1], true)) !== '' && $at($hN) === 0, 'Bearbeiten ohne Haken abgelehnt');
$np();
$tick(); mwh_save($uF, ['id' => $hN, 'name' => 'Zauberwald', 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], true);
$sent = []; $send([$T1], [$hN]); mwh_run($F);
t($at($hN) === $clock && count($sent) === 1, 'mit Bestätigung: gesendet');
$bot['channels'] = [['id' => '900000000000004321', 'name' => 'x', 'nsfw' => false]];
$n0 = count(mwh_rows($F));
$np();
t(err(fn() => mwh_save($uF, ['name' => 'Offen', 'url' => "https://discord.com/api/webhooks/666666666666666666/$tokN", 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], true)) === 'Der Kanal ist nicht altersbeschränkt.' && count(mwh_rows($F)) === $n0, 'prüfbar und nicht altersbeschränkt: Anlegen abgelehnt');
$np();
t(err(fn() => mwh_save($uF, ['id' => $hS, 'name' => 'Allgemein 2', 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], true)) !== '' && mwh_row($F, $hS, true)['bereich'] === 'sfw', 'auch beim Wechsel auf den 18+-Bereich');
$sent = []; $tick(); $send([$T1], [$hN]); mwh_run($F);
t($sent === [], 'und später beim Senden, trotz Bestätigung');
$bot['channels'] = [];
$np(); mwh_save($uF, ['id' => $hN, 'name' => 'Zauberwald', 'bereich' => 'nsfw', 'aktiv' => 1, 'alter_ok' => 1], true);

// ---------- Abbrechen, Not-Aus, Entzug, Tor, Tagesgrenze
$sent = []; $tick();
$job = $send([$T1], [$hS])['job'];
mwh_cancel($oid, $job);
t((int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE status = 'neu'")->fetchColumn() === 1, 'fremder Auftrag lässt sich nicht abbrechen');
mwh_cancel($F, $job); mwh_run($F);
t($sent === [] && mwh_jobs($F, true)[0]['status'] === 'abgebrochen' && mwh_jobs($F, true)[0]['abbruch'] === 1, 'Abbrechen: nichts gesendet');
$sent = []; $tick(); $send([$T1], [$hS]);
set_setting('discord_nsfw_off', '1'); mwh_run($F);
t($sent === [] && mwh_jobs($F, true)[0]['offen'] === 0 && str_contains(mwh_jobs($F, true)[0]['grund'], 'Not-Aus'), 'Not-Aus während der Warteschlange: nichts geht raus');
$np();
t(err(fn() => $send([$T1], [$hS])) !== '' && err(fn() => mwh_test($uF, $hS, false)) !== '', 'Not-Aus: auch nichts Neues');
set_setting('discord_nsfw_off', ''); $tick(); $send([$T1], [$hS]);
botlink_nsfw_set(false, $u($oid));
t((int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE status = 'neu'")->fetchColumn() === 0, 'Not-Aus verwirft Wartendes sofort (bleibt verworfen)');
set_setting('discord_nsfw_off', '');
$sent = []; $tick(); $send([$T1], [$hN]); nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vids[$F]]); mwh_run($F);
t($sent === [] && (int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE status = 'neu'")->fetchColumn() === 0, 'Tor zu (NSFW aus): 18+-Wartendes beendet');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vids[$F]]);
$tick(); $send([$T1], [$hS]); uperm_revoke($u($oid), $F, $P, $web);
t((int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE status = 'neu'")->fetchColumn() === 0, 'Entzug: Wartendes sofort beendet');
uperm_grant($u($oid), $F, $P, null, '', $web);
$tick(); $send([$T1], [$hS]); $db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?')->execute([$F, $P]); $sent = []; mwh_run(null);
t($sent === [] && (int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE status = 'neu'")->fetchColumn() === 0, 'Recht weg (auch ohne Zentrale): die Aufgabe sendet nichts');
uperm_grant($u($oid), $F, $P, null, '', $web);
$tick(); $send([$T1], [$hS]); uperm_revoke($u($oid), $F, 'grauzone.gruppe', $web);
t(!mwh_may(user_load($F)) && (int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE status = 'neu'")->fetchColumn() === 0, 'Austritt aus der Grauzonen-Gruppe: Wartendes sofort beendet');
uperm_grant($u($oid), $F, 'grauzone.gruppe', null, '', $web);
t(mwh_may(user_load($F)), 'wieder in der Gruppe: wieder offen');
$tick(90000);
$T1 = $beleg('e926', 1, $F);
$ins = $db->prepare("INSERT INTO mwh_items (job_id, user_id, hook_id, nsfw, anlauf, daten, status, created) VALUES (0, ?, 0, 0, 1, '', 'gesendet', ?)");
for ($i = 0; $i < MWH_DAY - 1; $i++) $ins->execute([$F, $clock]);
t(err(fn() => $send([$T1], [$hS, $hN])) !== '' && err(fn() => $send([$T1], [$hS])) === '', 'höchstens 300 Bilder am Tag');
t(err(fn() => $send(array_fill(0, MWH_SELECT + 1, $T1), [$hS])) !== '', 'höchstens ' . MWH_SELECT . ' je Auftrag');
mwh_stop_user($F); $db->exec('DELETE FROM mwh_items WHERE hook_id = 0');

// ---------- eigene Dateien (Storage Box) – nur mit lokalem sftp-server, ohne Netz
require_once $root . '/inc/modules/medien_box.php';
$server = '';
foreach (['/usr/lib/openssh/sftp-server', '/usr/libexec/openssh/sftp-server'] as $x) if (is_executable($x)) $server = $x;
if ($server === '') echo "SKIP: kein lokaler sftp-server\n";
else {
    $GLOBALS['__ma_belegt'] = $tmp . '/belegt.json'; file_put_contents($tmp . '/belegt.json', '{"users":{}}');
    mbx_cfg_save(['host' => 'u111111-sub2.your-storagebox.de', 'user' => 'u111111-sub2', 'password' => 'attrappe', 'cap_mb' => 500]);
    $box = $tmp . '/box'; mkdir($box);
    $GLOBALS['__ma_sftp_cwd'] = $box;
    $c = mbx_cfg(); $c['known'] = '[u111111-sub2.your-storagebox.de]:23 ssh-ed25519 AAAA'; mbx_cfg_store($c);
    $GLOBALS['__ma_sftp_direct'] = $server . ' -R';
    mbx_test();
    file_put_contents($box . '/Urlaubsfoto.jpg', $jpg);
    mbx_index();
    $id = (string)$db->query('SELECT id FROM medien_box LIMIT 1')->fetchColumn();
    $row = mbx_item($id);
    set_setting('media_mode_' . $oid, 'sfw');
    $an = $row ? mwh_annotate([mbx_post($row)], $oid, true)[0] : [];
    t($row !== null && ($an['whs'] ?? 1) === 0 && ($an['wh'] ?? '') !== '', 'Datei aus der eigenen Ablage: Beleg, immer 18+');
    $np();
    mwh_save($own, ['name' => 'OSfw', 'url' => $urlS, 'bereich' => 'sfw', 'aktiv' => 1], true);
    $osfw = (int)mwh_rows($oid)[1]['id'];
    t(err(fn() => mwh_enqueue($own, ['tokens' => json_encode([$an['wh']]), 'hooks' => json_encode([$osfw])], true)) !== '', 'eigene Datei nie an SFW-Webhook');
    $sent = []; $tick(); $r = mwh_enqueue($own, ['tokens' => json_encode([$an['wh']]), 'hooks' => json_encode([$hO])], true); mwh_run($oid);
    t($sent === [] && isset($r['bestaetigen']), 'eigene Datei: ohne Bestätigung geht nichts raus');
    mbx_thumbs([mbx_item($id)]);   // die Vorschau, die der Dialog zeigt
    mwh_confirm($own, $r['bestaetigen']['job'], $r['bestaetigen']['code'], true, true); mwh_run($oid);
    t(count($sent) === 1 && str_contains($sent[0]['body'], 'filename="bild-') && !str_contains($sent[0]['body'], 'Urlaubsfoto') && !str_contains($sent[0]['body'], 'GPSORTSMARKER'), 'eigene Datei gesendet: ohne Dateiname und ohne Aufnahmedaten');
    $uf = $u($F);
    t(mwh_prepare_fails(['q' => 'eigen', 'i' => $id], $uf), 'ohne Recht auf die Ablage: nicht sendbar');
    mwh_delete($own, $osfw, true);
    unset($GLOBALS['__ma_sftp_direct'], $GLOBALS['__ma_sftp_cwd']);
}

// ---------- mehr als zehn Bilder: mehrere Nachrichten (10/10/3), Stand mit Ziel, Grund beim Abbrechen, eigene Quelle
for ($i = 101; $i <= 123; $i++) $posts['e926:' . $i] = ['rating' => 's', 'tags' => ['wolf'], 'ext' => 'png'];
$db->exec('DELETE FROM mwh_items'); $db->exec('DELETE FROM mwh_jobs'); $db->exec('DELETE FROM mwh_rate');
$many = array_map(fn($i) => $beleg('e926', $i, $F), range(101, 123));
$tick(); $sent = []; $send($many, [$hS]);
for ($i = 0; $i < 3; $i++) { $tick(10); mwh_run($F); }
t(array_map(fn($x) => substr_count($x['body'], 'name="files['), $sent) === [10, 10, 3], '23 Bilder gehen in 3 Nachrichten (10/10/3)');
$j = mwh_jobs($F, true)[0];
t($j['bilder'] === 23 && $j['gesendet'] === 23 && $j['status'] === 'fertig' && $j['ziele'] === [(string)mwh_row($F, $hS, true)['name']] && $j['am'] > 0 && $j['alter'] >= 0, 'Stand nennt Anzahl, Ziel und Zeit');
$tick(); $sent = []; $send([$T1], [$hS]); $j = mwh_jobs($F, true)[0]; mwh_cancel($F, $j['id']); $j = mwh_jobs($F, true)[0];
t($sent === [] && $j['status'] === 'abgebrochen' && $j['grund'] === 'Von dir abgebrochen.', 'Abbrechen nennt den Grund');

// ---------- Aufgabe
require_once $root . '/inc/core/tasks.php';
$tick(); $sent = []; $send([$T1], [$hS]);
t(isset(TASKS['medienversand']) && str_contains(task_run('medienversand'), 'bearbeitet') && count($sent) === 1, 'Aufgabe „medienversand“ arbeitet die Warteschlange ab');

// ---------- Protokolle: nie Adresse, 18+ nur im 18+-Protokoll
$dump = function (string $rx) use ($db) { $o = []; foreach (db_tables($db) as $tb) if (preg_match($rx, $tb)) $o[$tb] = $db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC); return json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); };
$all = $dump('/./');
t(!str_contains($all, 'Geheim'), 'Adresse steht in keiner Tabelle (Protokolle, Fehler, Warteschlange)');
$aud = json_encode($db->query('SELECT username, action, detail FROM audit_log')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
t(!str_contains($aud, 'Allgemein') && !str_contains($aud, 'Zauberwald') && !str_contains($aud, 'O18') && str_contains($aud, 'GhostMedia: Aktion'), 'allgemeines Protokoll: nur neutral');

// ---------- Export
$ex = json_encode(me_export($u($F)), JSON_UNESCAPED_UNICODE);
t(str_contains($ex, 'medien_webhooks') && str_contains($ex, 'Allgemein 2') && !str_contains($ex, 'Zauberwald') && !str_contains($ex, 'Geheim') && !str_contains($ex, 'gcm:'), 'Datenexport: ohne Adresse, ohne 18+-Teil');
$a = json_encode(a94_collect($F, $vids[$F]), JSON_UNESCAPED_UNICODE);
t(str_contains($a, 'Zauberwald') && !str_contains($a, 'gcm:') && !str_contains($a, 'Geheim'), '18+-Export hinter dem Tor: Einträge ohne Adresse');
t(!preg_match('/altersbeschränkt|Erwachsene|NSFW/u', (string)file_get_contents($root . '/assets/js/medien-webhook.js')), 'öffentliches Skript ohne 18+-Texte');
$h = mwh_assets_html(user_load($oid), false);
t(str_contains($h, '"proMsg":10,') && str_contains($h, '"selMax":100,') && !str_contains($h, 'pickMax') && MWH_PER_MSG === 10, 'Sende-Fenster kennt Bilder je Nachricht; keine eigene Zehner-Grenze der Häkchen');
$dict = (string)file_get_contents($root . '/assets/js/site-dict.js');
$mine = mwh_i18n(true)['en'];
$publicTsv = '';
foreach (glob($root . '/assets/i18n/*.tsv') as $f) $publicTsv .= file_get_contents($f);
$leak = array_values(array_filter(array_keys($mine), fn($k) => str_contains($dict, json_encode($k, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ':')));
t(count($mine) > 40 && $leak === [] && !str_contains($publicTsv, 'Meine Webhooks') && !str_contains($dict, 'Meine Webhooks') && !str_contains($dict, 'An Webhook senden') && !str_contains($dict, 'Webhooks verwalten'),
    'nichts davon im öffentlichen Wörterbuch' . ($leak ? ': ' . implode(' | ', $leak) : ''));
t(isset($mine['An Webhook senden']) && isset($mine['Der Kanal ist nicht altersbeschränkt – nicht gesendet.']) && !isset(mwh_i18n(false)['en']['Der Kanal ist nicht altersbeschränkt – nicht gesendet.']) && isset(mwh_i18n(false)['en']['An Webhook senden']), 'eigene Übersetzungen, 18+-Teil nur bei offenem Tor');
t(!str_contains((string)file_get_contents($root . '/inc/data/ghost18.tsv'), 'Webhook'), 'auch nicht im 18+-Wörterbuch für alle mit Tor');
foreach (['nsfw.js', 'medien.js', 'medien-leisten.js', 'medien-ablage.js', 'medien-box.js', 'medien-auswahl.js'] as $js) if (preg_match('/webhook|mwh/i', (string)file_get_contents($root . '/assets/js/' . $js))) t(false, $js . ' verrät die Funktion');

// ---------- Seite über den eingebauten Server (mit derselben Attrappe im Server-Prozess)
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__net_resolve"] = fn($h) => ["93.184.216.34"]; $GLOBALS["__net_http"] = fn() => ["code" => 200, "headers" => [], "body" => json_encode(["channel_id" => "900000000000009999", "guild_id" => "800000000000000001"])];'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (!in_array($u, ["/medien.php", "/datenschutz.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($k = 0; $k < 50 && !@fsockopen('127.0.0.1', $port); $k++) usleep(100000);
function req(string $path, string $jar = '', $post = null, bool $csrf = true): array {
    global $port;
    $hdr = ['Origin: http://127.0.0.1:' . $port, 'Accept: application/json, text/html'];
    if ($post !== null && $csrf) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '']);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch);
    if ($post === null && $r === '') $r = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $r];
}
$login = function (int $id) use ($tmp) { $jar = $tmp . '/jar_' . $id; req('/__testlogin/' . $id, $jar); return $jar; };
$strip = fn(string $h) => (string)preg_replace('/[A-Za-z0-9_-]{43}(?![A-Za-z0-9_-])/', '', $h);
$marks = '/mwh|webhook|media\.webhook|Zauberwald/i';
try {
    $jF = $login($F); $jH = $login($H); $jS = $login($SU);
    set_setting('media_mode_' . $F, 'sfw');
    $f = $strip(req('/medien.php', $jF)['body']);
    t(str_contains($f, 'id="mdwBox"') && str_contains($f, 'id="mwhCard"') && !str_contains($f, 'mdaData') && str_contains($f, 'dann kannst du sie senden.') && str_contains($f, 'US-Anbieter'), 'mit Recht: Kasten und Karte, US-Hinweis');
    t(!str_contains($f, 'Zauberwald') && !str_contains($f, '<option value="nsfw">') && !str_contains($f, 'alter_ok') && !preg_match('/altersbeschränkt/u', $f) && !str_contains($f, 'Geheim') && !str_contains($f, 'gcm:'),
        'SFW-Modus: keine Spur vom 18+-Teil (kein Name, keine Anzahl, kein Text), keine Adresse');
    set_setting('media_mode_' . $F, 'nsfw');
    $f = $strip(req('/medien.php', $jF)['body']);
    t(str_contains($f, 'Zauberwald') && str_contains($f, '<option value="nsfw">') && str_contains($f, 'alter_ok') && !str_contains($f, 'Geheim') && !str_contains($f, 'gcm:'), '18+-Modus: beide Bereiche, weiter ohne Adresse');
    nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vids[$F]]);
    $f = $strip(req('/medien.php', $jF)['body']);
    t(!str_contains($f, 'Zauberwald') && !str_contains($f, 'alter_ok'), 'Tor zu (NSFW aus): nichts davon');
    nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vids[$F]]);
    foreach (['sfw', 'nsfw'] as $mode) foreach ([['ohne Recht', $jH, $H], ['RootAdmin ohne Einzelrecht', $jS, $SU], ['Gast', '', 0]] as [$who, $jar, $id]) {
        if ($id) set_setting('media_mode_' . $id, $mode); elseif ($mode === 'nsfw') continue;
        $r = req('/medien.php', $jar); $h = $strip($r['body']);
        t($r['code'] === 200 && strlen($h) > 2000 && !preg_match($marks, $h, $hit), "$who ($mode): nichts davon im HTML" . (isset($hit[0]) ? ' – ' . $hit[0] : ''));
        foreach (['wh_list', 'wh_save', 'wh_send', 'wh_status', 'wh_delete'] as $act) {
            $x = req('/medien.php', $jar, ['act' => $act, 'id' => $hS, 'name' => 'x', 'url' => $urlS]); $y = req('/medien.php', $jar, ['act' => 'gibt_es_nicht']);
            if (!($x['code'] === $y['code'] && $x['body'] === $y['body'])) { t(false, "$who ($mode): $act wie unbekannt – " . substr($x['body'], 0, 120)); continue 2; }
        }
        t(true, "$who ($mode): alle Aktionen wie eine unbekannte");
    }
    set_setting('media_mode_' . $F, 'sfw');
    // Datenschutz: nur angemeldet mit Recht oder mit noch gespeicherten Einträgen
    $ds = fn(string $jar) => req('/datenschutz.php', $jar);
    $says = fn(array $r) => str_contains($r['body'], 'an eigene Webhooks') || str_contains($r['body'], 'your own webhooks');
    foreach (['Gast' => '', 'ohne Recht' => $jH, 'RootAdmin ohne Einzelrecht' => $jS] as $who => $jar) { $r = $ds($jar); t($r['code'] === 200 && strlen($r['body']) > 5000 && !$says($r), "Datenschutz, $who: nichts davon"); }
    $r = $ds($jF);
    t($says($r) && str_contains($r['body'], 'an eigene Webhooks') && str_contains($r['body'], 'your own webhooks'), 'Datenschutz, mit Recht: beschrieben (deutsch und englisch)');
    uperm_revoke($u($oid), $F, $P, $web); $jF = $login($F);
    t(count(mwh_rows($F)) > 0 && $says($ds($jF)), 'Recht entzogen, Einträge noch da: weiter beschrieben');
    uperm_grant($u($oid), $F, $P, null, '', $web); $jF = $login($F);
    $x = req('/medien.php', $jF, ['act' => 'wh_save', 'name' => 'csrf', 'url' => $urlS, 'bereich' => 'sfw'], false);
    t($x['code'] === 403 && !str_contains(json_encode(mwh_rows($F)), 'csrf'), 'CSRF: ohne Token abgelehnt');
    $x = req('/medien.php', $jF, ['act' => 'wh_save', 'name' => 'per Seite', 'url' => 'https://discord.com/api/webhooks/555555555555555555/' . $tokS, 'bereich' => 'sfw', 'aktiv' => 1]);
    t($x['code'] === 200 && str_contains($x['body'], 'per Seite') && !str_contains($x['body'], 'Geheim') && !str_contains($x['body'], 'Zauberwald'), 'anlegen über die Seite, Antwort ohne Adresse und ohne 18+');
    $x = req('/medien.php', $jF, ['act' => 'wh_save', 'name' => 'n', 'url' => $urlN, 'bereich' => 'nsfw', 'alter_ok' => 1]);
    t($x['code'] === 400 && !str_contains($x['body'], 'Geheim'), 'SFW-Seite kann keinen 18+-Webhook anlegen; Fehlertext ohne Adresse');
    $x = req('/medien.php', $jF, ['act' => 'wh_send', 'tokens' => json_encode([$S . '1.png']), 'hooks' => json_encode([$hS])]);
    t($x['code'] === 400, 'freie Bild-Adresse vom Browser abgelehnt');
} finally {
    proc_terminate($proc);
}
t(!str_contains((string)@file_get_contents($tmp . '/srv.log'), 'Geheim') && !preg_match('/PHP (Warning|Fatal|Notice|Deprecated|Parse)/', (string)@file_get_contents($tmp . '/srv.log')), 'Server-Protokoll ohne Adresse und ohne PHP-Meldungen');

// ---------- Kontolöschung
t(count(mwh_rows($F)) > 0 && (int)$db->query("SELECT COUNT(*) FROM mwh_log WHERE user_id = $F")->fetchColumn() > 0, 'vor der Löschung: Einträge da');
konto_loeschen($u($F));
$left = 0; foreach (['mwh_hooks', 'mwh_jobs', 'mwh_items', 'mwh_log'] as $tb) $left += (int)$db->query("SELECT COUNT(*) FROM $tb WHERE user_id = $F")->fetchColumn();
t($left === 0 && count(mwh_rows($oid)) === 1, 'Kontolöschung: alles weg, anderes Konto bleibt');

rmrf($tmp);
echo "\n" . ($fails ? "$fails von $n FEHLGESCHLAGEN" : "Alle $n bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
