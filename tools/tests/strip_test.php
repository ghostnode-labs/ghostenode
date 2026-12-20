<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die geschlossene 🔞 GhostStrip-API (inc/modules/strip.php, strip.php, stripapi.php, tools/darkroom-oidc.php strip-liste,
 * Karte in der Zentrale): Freigabe (Standard aus, nur mit Darkroom-Tor inkl. Zwei-Faktor, Zurücknehmen immer, wirkt sofort), nur Beiträge aus
 * dem Root-Export (öffentlich) und nur von Konten mit Freigabe + Darkroom-Zugang, Schlüssel/Bereich je Verbraucher (web, bot) – alle anderen
 * (Web-API, Claude-Konnektor, Social-API, Bot-SSO/botapi, Apps, öffentlich) abgelehnt, Tore der Betrachter (NSFW + Darkroom + 2FA), Not-Aus/
 * Wartung/aus → nichts, Bild-Proxy nur für freigegebene Dateien, keine Darkroom-Adressen, Zähler, Besitzerin-Schalter.
 * Nur Testdaten – kein echtes Pixelfed, keine echten Konten.
 *   php tools/tests/strip_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/strip_test.php (MySQL/MariaDB-Testdatenbank)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnstrip-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/strip.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/strip.php';
require_once $root . '/inc/modules/botapi.php';
require_once $root . '/inc/core/accounts.php';
test_2fa_boot($tmp);

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting(STRIP_ON_SETTING, ''); set_setting(STRIP_PREVIEW_SETTING, ''); set_setting('darkroom_sperre', '');
if (db_is_mysql()) { foreach (['strip_optin', 'strip_stats'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} } }

// ---------- Einstellungen: Darkroom-Tor + GhostStrip-Schlüssel (nur Wegwerf-Dateien) ----------
$drc = $tmp . '/darkroom-tor.env';
file_put_contents($drc, "DR_HOST='darkroom.site.test'\nDR_SITE='https://site.test'\nDR_KEY='" . str_repeat('Ab3', 22) . "'\n"); chmod($drc, 0640);
putenv('GN_DARKROOM_CONF=' . $drc); dr_conf(true);
$WK = str_repeat('Wk7', 22); $BK = str_repeat('Bk9', 24);   // nur Testwerte
$sc = $tmp . '/strip.env';
$writeSc = function (string $body, int $mode = 0640) use ($sc) { file_put_contents($sc, $body); chmod($sc, $mode); strip_conf(true); };
putenv('GN_STRIP_CONF=' . $sc);
$good = "STRIP_WEB_KEY='$WK'\nSTRIP_BOT_KEY='$BK'\n";
$writeSc($good); t(strip_conf() === ['web' => $WK, 'bot' => $BK], 'Schlüssel gelesen (' . $engine . ')');
$writeSc($good, 0644); t(strip_conf() === null, 'fail closed: Schlüssel-Datei für Andere lesbar → aus');
$writeSc("STRIP_WEB_KEY='$WK'\nSTRIP_BOT_KEY='$WK'\n"); t(strip_conf() === null, 'fail closed: gleicher Schlüssel für beide Verbraucher → aus');
$writeSc("STRIP_WEB_KEY='kurz'\nSTRIP_BOT_KEY='$BK'\n"); t(strip_conf() === null, 'fail closed: zu kurzer Schlüssel → aus');
unlink($sc); strip_conf(true); t(strip_conf() === null, 'ohne Datei → aus');
$writeSc($good);
$SD = $tmp . '/strip'; mkdir($SD . '/m', 0750, true); putenv('GN_STRIP_DIR=' . $SD);

// ---------- Konten ----------
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GsT' . bin2hex(random_bytes(4))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
auth_create('gsown' . $tag, 'Test-Passwort-123!', 1, 'Besitzerin');
$owner = roles_owner_id();
$ADM = auth_create('gsadm' . $tag, 'Test-Passwort-123!', 1, 'Admin');
$R = $mkrole(['darkroom.access', 'nsfw.browse', 'media.browse']);
$RX = $mkrole(['nsfw.browse', 'media.browse']);   // ohne Darkroom-Recht
$mkv = function (int $uid, bool $on = true) use ($tag) {
    $va = 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, ?, 0)")
        ->execute([$va, 'VR' . $uid, time(), time(), time(), time() + 86400, $on ? 1 : 0]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
    return $va;
};
$TOTP = 'JBSWY3DPEHPK3PXP';   // nur Testwert
$mk = function (string $name, int $role, bool $v18 = true, bool $tfa = true, string $discord = '') use ($tag, $db, $mkv, $TOTP) {
    $id = auth_create($name . $tag, 'Test-Passwort-123!', $role, ucfirst($name));
    if ($v18) $mkv($id);
    if ($tfa) $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $id]);
    if ($discord !== '') $db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$discord, $id]);
    set_setting('nsfw_age_' . $id, date('c')); set_setting('media_mode_' . $id, 'nsfw');
    return $id;
};
$dA = (string)(100000000000000000 + random_int(1, 99999999)); $dB = (string)((int)$dA + 1); $dX = (string)((int)$dA + 2); $dN = (string)((int)$dA + 3);
acc_schema();
$A = $mk('gsa', $R, true, true, $dA);        // alles erfüllt
$B = $mk('gsb', $R, true, true, $dB);        // erfüllt, aber ohne Freigabe
$X = $mk('gsx', $RX, true, true, $dX);       // ohne Darkroom-Recht
$N = $mk('gsn', $R, true, false, $dN);       // ohne Zwei-Faktor
$session = function (int $uid, array $factors = ['password', 'totp']) use ($db) {
    $wsid = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute([$wsid, $uid, '127.0.0.1', 'test']);
    $_SESSION = ['auth' => ['uid' => $uid, 'sid' => $wsid, 'version' => 1, 'last' => time(), 'factors' => $factors, 'rec' => false]];
};

// ---------- aus (Standard) ----------
t(setting(STRIP_ON_SETTING, '0') !== '1' && strip_off_reason() === 'aus', 'GhostStrip ist standardmäßig AUS');
$session($A);
t(strip_viewer_reason(user_load($A)) === 'aus' && medien_strip_html(user_load($A)) === '', 'aus: kein Abschnitt auf der NSFW-Seite');
t(throws(fn() => strip_optin_set(user_load($A), true), '/ausgeschaltet/') && !strip_optin_on($A), 'aus: Freigabe kann nicht erteilt werden');
set_setting(STRIP_ON_SETTING, '1');
t(strip_off_reason() === '', 'an: GhostStrip offen');

// ---------- Freigabe (Standard aus, nur mit Tor, Zurücknehmen immer) ----------
t(!strip_optin_on($A) && !strip_optin_on($B) && strip_optin_ids() === [], 'Freigabe ist für jedes Konto standardmäßig aus');
$session($A, ['password']);
t(throws(fn() => strip_optin_set(user_load($A), true), '/zweiten Faktor|Sicherheitsstufe|Faktoren/') && !strip_optin_on($A), 'Freigabe nur mit Zwei-Faktor DIESER Anmeldung (wie das Darkroom-Tor)');
$session($X);
t(throws(fn() => strip_optin_set(user_load($X), true), '/Recht/') && !strip_optin_on($X), 'ohne Darkroom-Recht (Sperre hart) keine Freigabe');
$session($N);
t(throws(fn() => strip_optin_set(user_load($N), true), '/Zwei-Faktor/') && !strip_optin_on($N), 'Konto ohne Zwei-Faktor: keine Freigabe');
$pv = user_load($A); $pv['preview'] = 1; t(throws(fn() => strip_optin_set($pv, true)) && !strip_optin_on($A), '„Ansicht als Rolle“: keine Freigabe');
$session($A);
t(strip_optin_set(user_load($A), true) === true && strip_optin_on($A) && strip_optin_set(user_load($A), true) === false, 'Freigabe mit vollem Tor erteilt (einmal)');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostStrip: Freigabe erteilt'")->fetchColumn() >= 1, 'Freigabe im Audit-Log');

// ---------- Index des Root-Exports ----------
$now = time();
$img = "\xff\xd8\xff\xe0JFIFtest";
$f1 = str_repeat('a', 32) . '.jpg'; $f2 = str_repeat('b', 32) . '.jpg'; $f3 = str_repeat('c', 32) . '.png';
file_put_contents("$SD/m/$f1", $img); file_put_contents("$SD/m/$f2", $img . 'B'); file_put_contents("$SD/m/$f3", "\x89PNG\r\n\x1a\nx");
$post = fn(string $id, int $sub, string $user, string $f, string $cap = '', int $age = 10, string $mime = 'image/jpeg') =>
    ['id' => $id, 'sub' => (string)$sub, 'user' => $user, 'name' => ucfirst($user), 'caption' => $cap, 'at' => $now - $age, 'media' => [['f' => $f, 'mime' => $mime, 'w' => 10, 'h' => 10, 'alt' => '']]];
$PA = str_repeat('1', 24); $PB = str_repeat('2', 24);
$ix = function (array $posts, ?int $t = null, int $mode = 0640) use ($SD, $now) { $f = "$SD/index.json"; file_put_contents($f, json_encode(['v' => 1, 't' => $t ?? $now, 'aus' => '', 'posts' => $posts])); chmod($f, $mode); };
$ix([$post($PA, $A, 'anna', $f1, 'Neu! https://darkroom.site.test/p/anna/123 und darkroom.site.test/storage/m/x.jpg'), $post($PB, $B, 'bea', $f2),
     ['id' => 'xx', 'sub' => (string)$A, 'user' => 'anna', 'at' => $now, 'media' => []],                                         // ungültig
     $post(str_repeat('3', 24), $A, 'anna', '../../etc/passwd'),                                                                // ungültiger Dateiname
     $post(str_repeat('4', 24), $A, 'anna', $f3, '', 20, 'image/svg+xml')]);                                                    // falscher Typ
$vis = strip_visible_posts();
t(count($vis) === 1 && $vis[0]['id'] === $PA, 'nur Beiträge von Konten mit Freigabe; ungültige Einträge (Name, Pfad, Typ) fallen weg');
t(!str_contains(json_encode($vis), 'darkroom.site.test') && str_contains($vis[0]['caption'], '[Link entfernt]'), 'keine Darkroom-Adressen im Bildtext (entfernt)');
t(!array_diff(array_keys($vis[0]), ['id', 'sub', 'user', 'name', 'caption', 'at', 'media']), 'nur Name, Benutzername, Bildtext, Zeit, Bilder – keine weiteren Kontodaten');
$ix([$post($PA, $A, 'anna', $f1)], $now - STRIP_MAX_AGE - 5); t(strip_visible_posts() === [] && strip_index()['why'] === 'veraltet', 'Index älter als 10 min → nichts (Export ausgefallen)');
$ix([$post($PA, $A, 'anna', $f1)], null, 0644); t(strip_visible_posts() === [] && strip_index()['why'] === 'unsicher', 'Index für Andere lesbar → nichts');
@unlink("$SD/index.json"); symlink($tmp . '/fremd.json', "$SD/index.json"); file_put_contents($tmp . '/fremd.json', json_encode(['v' => 1, 't' => $now, 'posts' => [$post($PA, $A, 'anna', $f1)]]));
t(strip_visible_posts() === [], 'Index als Symlink → nichts'); unlink("$SD/index.json");
$ix([$post($PA, $A, 'anna', $f1), $post($PB, $B, 'bea', $f2)]);

// ---------- Verbraucher + Schlüssel ----------
$c = strip_conf();
t(strip_auth('web', 'strip', $WK) && strip_auth('bot', 'strip', $BK), 'web und bot je mit eigenem Schlüssel, Bereich „strip“');
t(!strip_auth('web', 'strip', $BK) && !strip_auth('bot', 'strip', $WK), 'Schlüssel vertauscht → abgelehnt');
$okAll = true;
foreach (['app', 'apps', 'api', 'webapi', 'mcp', 'mcpconn', 'claude', 'socialapi', 'ghostsocial', 'public', 'nexus', 'watch', ''] as $who) foreach ([$WK, $BK] as $k) if (strip_auth($who, 'strip', $k)) $okAll = false;
t($okAll, 'jeder andere Verbraucher (Apps, Web-API, Claude-Konnektor/mcpconn, Social-API, öffentlich …) abgelehnt – auch mit gültigem Schlüssel');
t(!strip_auth('web', 'read', $WK) && !strip_auth('bot', 'adult', $BK) && !strip_auth('bot', '', $BK), 'anderer Bereich (read, adult, leer) → abgelehnt');
require_once $root . '/inc/modules/webapi.php';
$waKey = wa_create($A, 'Test', ['read']);
$mccTok = 'gnmat_' . str_repeat('A', 43);
$botapiKey = hash_hmac('sha256', 'botapi-v1', str_repeat('s', 40));
$refused = true;
foreach (['web', 'bot'] as $who) foreach ([$waKey, $mccTok, $botapiKey, 'Bearer ' . $BK, '', str_repeat('x', 64)] as $k) if (strip_auth($who, 'strip', $k)) $refused = false;
t($refused, 'fremde Schlüssel (Web-API-Schlüssel, Claude-Konnektor-Token, botapi-Schlüssel, Unsinn) → abgelehnt');
t(throws(fn() => strip_api('mcpconn', 'strip', $WK)) && throws(fn() => strip_api('socialapi', 'strip', $BK)) && throws(fn() => strip_api('web', 'strip', $waKey)), 'strip_api: fremder Verbraucher/Schlüssel → Fehler 403, keine Daten');
$r = strip_api('web', 'strip', $WK); t(count($r['posts']) === 1 && $r['posts'][0]['id'] === $PA, 'web: freigegebene Beiträge');
t(strip_stats(1)['web'] >= 1, 'Abruf gezählt (je Tag + Verbraucher, ohne Personen)');

// ---------- Zurücknehmen wirkt sofort; Zugang des Kontos live geprüft ----------
strip_optin_set(user_load($A), false);
t(!strip_optin_on($A) && strip_api('web', 'strip', $WK)['posts'] === [], 'Freigabe zurückgenommen → beim nächsten Abruf weg');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostStrip: Freigabe zurückgenommen'")->fetchColumn() >= 1, 'Zurücknehmen im Audit-Log');
$session($A); strip_optin_set(user_load($A), true);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$A, time(), time()]);
$banId = (int)$db->lastInsertId(); $db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$banId, (string)$A, time()]);
t(strip_api('web', 'strip', $WK)['posts'] === [], 'Konto gebannt → Beiträge weg (trotz Freigabe)');
$db->prepare("UPDATE bans SET state = 'lifted' WHERE id = ?")->execute([$banId]); $db->prepare('DELETE FROM ban_links WHERE ban_id = ?')->execute([$banId]);
t(count(strip_api('web', 'strip', $WK)['posts']) === 1, 'Bann aufgehoben → wieder sichtbar');
$va = $mkv($A, false); t(strip_api('web', 'strip', $WK)['posts'] === [], 'Verified 18+/NSFW-Schalter weg → Beiträge weg'); $mkv($A, true);
$prevOff = function (string $k, string $v, string $why) use ($WK) { set_setting($k, $v); $r = strip_api('web', 'strip', $WK); return $r['posts'] === [] && $r['why'] === $why && strip_off_reason() === $why; };
t($prevOff('discord_nsfw_off', '1', 'panik'), 'Not-Aus der Webseite → nichts'); set_setting('discord_nsfw_off', '');
t($prevOff('maintenance', '1', 'wartung'), 'Wartung → nichts'); set_setting('maintenance', '0');
t($prevOff(STRIP_ON_SETTING, '0', 'aus'), 'GhostStrip aus → nichts'); set_setting(STRIP_ON_SETTING, '1');
putenv('GN_DARKROOM_CONF=' . $tmp . '/fehlt'); dr_conf(true); t(strip_off_reason() === 'darkroom' && strip_api('web', 'strip', $WK)['posts'] === [], 'Darkroom nicht eingerichtet → nichts');
putenv('GN_DARKROOM_CONF=' . $drc); dr_conf(true);

// ---------- Export-Liste (Root) ----------
$ex = strip_export_subs(); t($ex['on'] === true && $ex['subs'] === [(string)$A], 'Export-Liste: nur Konten mit Freigabe + Darkroom-Zugang');
set_setting('discord_nsfw_off', '1'); $ex = strip_export_subs(); t($ex['on'] === false && $ex['subs'] === [], 'Export-Liste bei Not-Aus: aus, leer'); set_setting('discord_nsfw_off', '');
$out = shell_exec('cd ' . escapeshellarg($root) . ' && GN_STRIP_CONF=' . escapeshellarg($sc) . ' GN_DARKROOM_CONF=' . escapeshellarg($drc) . ' php tools/darkroom-oidc.php strip-liste 2>/dev/null');
$j = json_decode((string)$out, true);
t(is_array($j) && ($j['v'] ?? 0) === 1 && ($j['ok'] ?? false) === true && is_bool($j['on'] ?? null) && is_array($j['subs'] ?? null), 'tools/darkroom-oidc.php strip-liste: JSON für das Root-Script');

// ---------- Betrachter auf der Webseite: NSFW-Tor UND Darkroom-Tor inkl. Zwei-Faktor ----------
$session($A);
t(strip_viewer_reason(user_load($A)) === '', 'Betrachter mit allen Toren → darf sehen');
t(strip_viewer_reason(null) === 'login', 'nicht angemeldet → nein');
set_setting('media_mode_' . $A, 'sfw'); t(strip_viewer_reason(user_load($A)) === 'nsfw' && medien_strip_html(user_load($A)) === '', 'SFW-Modus der Medien → nein (nichts im HTML)'); set_setting('media_mode_' . $A, 'nsfw');
set_setting('nsfw_age_' . $A, ''); t(strip_viewer_reason(user_load($A)) === 'nsfw', 'Alter nicht bestätigt → nein'); set_setting('nsfw_age_' . $A, date('c'));
$session($A, ['password']); t(in_array(strip_viewer_reason(user_load($A)), ['zweifaktor_anmeldung', 'sicherheit'], true), 'Anmeldung ohne zweiten Faktor → nein (wie das Darkroom-Tor)');
$session($X); t(strip_viewer_reason(user_load($X)) === 'recht', 'ohne Darkroom-Recht (Sperre hart) → nein');
$session($N); t(strip_viewer_reason(user_load($N)) === 'zweifaktor', 'Konto ohne Zwei-Faktor → nein');
$session($A);
$html = medien_strip_html(user_load($A));
t(str_contains($html, 'strip.php?m=' . $f1) && str_contains($html, 'GhostStrip') && !str_contains($html, 'darkroom.site.test') && str_contains($html, 'Freigabe zurücknehmen'),
    'NSFW-Seite: Abschnitt mit Bildern nur über strip.php, ohne Darkroom-Adressen, mit Freigabe-Schalter');
t(str_contains($html, 'sz-xl') && str_contains($html, 'method="post" action="strip.php"'), 'Abschnitt im 4-Spalten-Raster (sz-xl), Formular mit CSRF');

// ---------- Bild-Proxy: nur freigegebene Dateien ----------
$posts = strip_web_posts(['id' => $PA]);
t(($m = strip_media_file($posts, $f1)) !== null && $m['mime'] === 'image/jpeg', 'Bild eines freigegebenen Beitrags → ja');
t(strip_media_file($posts, $f2) === null && strip_media_file(strip_web_posts(['id' => $PB]), $f2) === null, 'Bild eines Beitrags ohne Freigabe → nein');
t(strip_media_file($posts, '../index.json') === null && strip_media_file($posts, str_repeat('a', 32) . '.php') === null, 'fremde Dateinamen/Pfade → nein');
$proxy = (string)file_get_contents($root . '/strip.php');
t(str_contains($proxy, "header('Cache-Control: no-store')") && str_contains($proxy, '$why === \'\' ? strip_web_posts(') && str_contains($proxy, 'strip_media_file($posts')
    && str_contains($proxy, "X-Content-Type-Options: nosniff") && str_contains($proxy, 'guard_post()'), 'strip.php: Tor vor jedem Bild, kein Zwischenspeicher, nosniff, POST nur mit CSRF');
t(in_array('strip.php', PAGE_IGNORE, true) && in_array('stripapi.php', PAGE_IGNORE, true) && in_array('strip.php', SUPPORT_NEVER, true), 'strip.php/stripapi.php in keinem Menü/Index, nie im Support');

// ---------- Bot-Schnittstelle (stripapi.php) ----------
t(strip_sign('{"a":"feed"}', str_repeat('K', 64)) === 'HC13Um9Ap_t1LJE7aoMFwLni6hYPSFjFY1tjXJbJU7c', 'Signatur = fester Prüfwert (gleich wie im Bot: node_discord test/strip.test.js)');
$req = function (array $d, ?string $key = null, ?int $now = null) use ($BK) {
    $raw = json_encode($d + ['ts' => $now ?? time(), 'n' => bin2hex(random_bytes(16))]);
    return [$raw, strip_sign($raw, $key ?? $BK)];
};
[$raw, $sig] = $req(['a' => 'feed', 'discord' => $dA, 'limit' => 5]);
[$code, $o] = strip_bot_handle($raw, $sig);
t($code === 200 && $o['allowed'] === true && count($o['posts']) === 1 && $o['posts'][0]['url'] === 'https://site.test/strip.php?p=' . $PA && $o['preview'] === false, 'Bot: freigegebene Beiträge mit Link auf die Seite mit Tor (Vorschau aus)');
t(!str_contains($raw . json_encode($o), 'darkroom.site.test') && !isset($o['posts'][0]['sub']) && !str_contains(json_encode($o), $f1), 'Bot: keine Darkroom-Adresse, keine Konto-ID, keine Dateinamen');
[$code] = strip_bot_handle($raw, $sig); t($code === 403, 'Bot: gleiche Anfrage noch einmal → abgelehnt (Einmal-Nummer)');
[$raw, $sig] = $req(['a' => 'feed', 'discord' => $dA], $WK); [$code] = strip_bot_handle($raw, $sig); t($code === 403, 'Bot: mit Web-Schlüssel signiert → abgelehnt');
[$raw] = $req(['a' => 'feed', 'discord' => $dA]); [$code] = strip_bot_handle($raw, botapi_sign($raw, str_repeat('s', 40))); t($code === 403, 'Bot: mit botapi-Schlüssel (Bot-SSO) signiert → abgelehnt');
[$raw, $sig] = $req(['a' => 'feed', 'discord' => $dA], null, time() - 500); [$code] = strip_bot_handle($raw, $sig); t($code === 403, 'Bot: alter Zeitstempel → abgelehnt');
[$raw, $sig] = $req(['a' => 'liste', 'discord' => $dA]); [$code] = strip_bot_handle($raw, $sig); t($code === 400, 'Bot: unbekannte Aktion → abgelehnt');
[$code] = strip_bot_handle('', ''); t($code === 400 || $code === 403, 'Bot: ohne Signatur → abgelehnt');
$bot = function (string $did) use ($req) { [$raw, $sig] = $req(['a' => 'feed', 'discord' => $did]); return strip_bot_handle($raw, $sig)[1]; };
t(($o = $bot($dB))['allowed'] === true && $o['posts'] && true, 'Bot: andere verifizierte Person sieht freigegebene Beiträge');
t(($o = $bot($dX))['allowed'] === false && $o['why'] === 'recht' && $o['posts'] === [], 'Bot: Person ohne Darkroom-Recht → nichts');
t(($o = $bot($dN))['allowed'] === false && $o['why'] === 'zweifaktor', 'Bot: Konto ohne Zwei-Faktor → nichts');
t(($o = $bot('123456789012345678'))['allowed'] === false && $o['why'] === 'konto', 'Bot: Discord-Konto ohne GhostID → nichts');
$mkv($B, false); t(($o = $bot($dB))['allowed'] === false && $o['why'] === 'nsfw', 'Bot: ohne Verified 18+/NSFW → nichts'); $mkv($B, true);
set_setting('discord_nsfw_off', '1'); $o = $bot($dA); t($o['on'] === false && $o['posts'] === [] && !isset($o['b64']), 'Bot: Not-Aus → nichts'); set_setting('discord_nsfw_off', '');
set_setting('maintenance', '1'); $o = $bot($dA); t($o['on'] === false && $o['posts'] === [], 'Bot: Wartung → nichts'); set_setting('maintenance', '0');
$med = function (string $id, int $i = 0) use ($req, $dA) { [$raw, $sig] = $req(['a' => 'media', 'discord' => $dA, 'id' => $id, 'i' => $i]); return strip_bot_handle($raw, $sig)[1]; };
t(!isset($med($PA)['b64']) && $med($PA)['preview'] === false, 'Bot-Bild: ohne Erlaubnis der Besitzerin nie (Vorschau aus = nur Links)');
set_setting(STRIP_PREVIEW_SETTING, '1');
$o = $med($PA); t(isset($o['b64']) && base64_decode($o['b64']) === $img && $o['mime'] === 'image/jpeg' && $o['name'] === 'ghoststrip.jpg', 'Bot-Bild mit Erlaubnis: Inhalt, neutraler Dateiname');
t(!isset($med($PB)['b64']) && !isset($med(str_repeat('9', 24))['b64']), 'Bot-Bild: Beitrag ohne Freigabe/unbekannt → nichts');
set_setting(STRIP_PREVIEW_SETTING, '');
t(strip_stats(1)['bot'] >= 1, 'Bot-Abrufe gezählt');
$ep = (string)file_get_contents($root . '/stripapi.php');
t(str_contains($ep, 'strip_bot_endpoint()') && !str_contains($ep, 'botapi_endpoint'), 'stripapi.php: eigener Einstieg (nicht botapi)');

// ---------- getrennt von Web-API, Claude-Konnektor, Social-API, Apps ----------
// Geprüft wird echter Code (Aufrufe, Konstanten, Einstiege, Schlüssel) – Kommentare dürfen GhostStrip erwähnen (z. B. „18+ überall aus … GhostStrip“).
$codeOnly = function (string $f): string {
    $src = (string)file_get_contents($f);
    if (str_ends_with($f, '.php')) {
        $o = '';
        foreach (token_get_all($src) as $tk) $o .= is_array($tk) ? (in_array($tk[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $tk[1]) : $tk;
        return $o;
    }
    // JS: Kommentare außerhalb von Zeichenketten entfernen
    return (string)preg_replace_callback('~("(?:\\\\.|[^"\\\\\n])*"|\'(?:\\\\.|[^\'\\\\\n])*\'|`(?:\\\\.|[^`\\\\])*`)|/\*.*?\*/|//[^\n]*~s', fn($m) => isset($m[1]) && $m[1] !== '' ? $m[1] : ' ', $src);
};
$phpRx = '/\b(?:strip_(?:api|auth|conf|optin|viewer|bot|web|index|visible|export|media|discord|gallery|query|hashtags|card|sign|count|stats|schema|off_reason|preview|reason_text|post_ok|clean_text|dir|text_blocked|block_words)\w*|medien_strip_html)\s*\(/i';
$phpRx2 = '/\bSTRIP_[A-Z_]+\b|stripapi|strip\.php|modules\/strip\b|ghostnode-strip|strip\.env|GN_STRIP/';
$jsRx = '/stripapi|strip\.php|ghostnode-strip|STRIP_(WEB|BOT)_KEY|GN_STRIP|strip_optin|strip\.env/i';
t(preg_match($phpRx, $codeOnly($root . '/inc/modules/medien_nsfw.php')) === 1 && preg_match($phpRx, 'strip_tags($x); stripslashes($y);') === 0, 'Prüfung GhostStrip-Trennung erkennt echte Aufrufe (und nicht strip_tags)');
$cmt = $tmp . '/kommentar.php'; file_put_contents($cmt, "<?php\n// GhostStrip strip_api( strip.php\n/** strip_web_posts( */\n\$x = 1;\n");
$cd = $tmp . '/code.php'; file_put_contents($cd, "<?php\n\$p = strip_web_posts(['limit' => 1]);\n");
$cjs = $tmp . '/c.js'; file_put_contents($cjs, "// stripapi.php\nconst u = 'https://x.test/a'; /* strip.php */\n");
$cjs2 = $tmp . '/d.js'; file_put_contents($cjs2, "const u = 'https://x.test/stripapi.php'; // ok\n");
t(!preg_match($phpRx, $codeOnly($cmt)) && !preg_match($phpRx2, $codeOnly($cmt)) && preg_match($phpRx, $codeOnly($cd)) && !preg_match($jsRx, $codeOnly($cjs)) && preg_match($jsRx, $codeOnly($cjs2)),
  'Trennungs-Prüfung: Kommentare zählen nicht, Code schon (PHP + JS)');
$sep = true;
$apiFiles = ['api.php', 'adminapi.php', 'g18api.php', 'client.php', 'toyrelay.php', 'mcpconn.php', 'botapi.php', 'nexusacct.php', 'twitchext.php', 'kofi.php',
             'inc/modules/webapi.php', 'inc/modules/webapi_docs.php', 'inc/modules/mcpconn.php', 'inc/modules/mcpconn_tools.php', 'inc/modules/mcpconn_aktionen.php', 'inc/modules/mcpconn_mail.php',
             'inc/modules/mcp_http.php', 'inc/modules/mcpvault.php', 'inc/modules/socialapi.php', 'inc/modules/botapi.php', 'inc/modules/siteapi.php', 'inc/modules/nexus_client.php', 'inc/modules/nexusacct.php'];
$checked = 0;
foreach ($apiFiles as $f) {
    if (!is_file($root . '/' . $f)) continue;
    $checked++;
    $c = $codeOnly($root . '/' . $f);
    if (preg_match($phpRx, $c) || preg_match($phpRx2, $c)) { $sep = false; echo "   $f greift auf GhostStrip zu\n"; }
}
foreach (glob($root . '/server/socialapi/{app.js,lib/*.js,lib/*/*.js}', GLOB_BRACE) ?: [] as $f) {
    $checked++;
    // Sperrlisten-Einträge (darkroom/ghoststrip als gesperrter Rechner) sind gewollt – gesucht sind Zugriffe (Einstieg, Schlüssel, Ordner)
    if (preg_match($jsRx, $codeOnly($f))) { $sep = false; echo "   $f greift auf GhostStrip zu\n"; }
}
t($checked >= 15, 'Trennungs-Prüfung hat die API-/App-/MCP-Dateien wirklich gelesen (' . $checked . ')');
t($sep, 'GhostStrip ist weder in der Web-API, im Claude-Konnektor (mcpconn), in botapi/siteapi, den App-Schnittstellen noch in der GhostSocial-API');

// ---------- Zentrale: Schalter der Besitzerin ----------
require_once $root . '/inc/admin/darkroom_card.php';
set_setting(STRIP_ON_SETTING, '0');
$_SESSION = [];
t(throws(fn() => admin_darkroom_strip_post(user_load($ADM), ['was' => 'strip', 'an' => '1']), '/Besitzerin/') && setting(STRIP_ON_SETTING) === '0', 'Admin (nicht Besitzerin) kann GhostStrip nicht einschalten');
t(throws(fn() => admin_darkroom_strip_post(user_load($owner), ['was' => 'strip', 'an' => '1']), '/ohne zweiten Faktor|Zwei-Faktor/') && setting(STRIP_ON_SETTING) === '0', 'Besitzerin ohne 2FA-Anmeldung → nicht eingeschaltet');
test_2fa_session((int)($owner));
admin_darkroom_strip_post(user_load($owner), ['was' => 'strip', 'an' => '1']); t(setting(STRIP_ON_SETTING) === '1', 'Besitzerin (bestätigt) schaltet GhostStrip ein');
t(throws(fn() => admin_darkroom_strip_post(user_load($ADM), ['was' => 'vorschau', 'an' => '1']), '/Besitzerin/') && !strip_preview_allowed(), 'Vorschau in Discord erlauben: nur die Besitzerin');
$_SESSION = [];
admin_darkroom_strip_post(user_load($ADM), ['was' => 'strip', 'an' => '0']); t(setting(STRIP_ON_SETTING) === '0', 'Ausschalten darf jede Person mit Zugang zur Karte (Schutz steigt)');
t(throws(fn() => admin_darkroom_strip_post(user_load($owner), ['was' => 'sperre', 'an' => '1'])), 'unbekannte Einstellung → abgelehnt');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'GhostStrip: %'")->fetchColumn() >= 5, 'Schalter und Versuche im Audit-Log');
t(isset(DR_ADMIN_ACTIONS['sv_dr_strip']) && str_contains((string)file_get_contents($root . '/inc/admin/server_tab.php'), "admin_darkroom_strip_post(current_user(), \$in)"), 'Aktion in der Zentrale verdrahtet (Recht system.manage + Prüfung der Besitzerin)');
$uo = user_load($owner); $uo['permissions'][] = 'system.manage';
$card = sv_darkroom_card($uo, ['reg' => 'aus', 'reg_mail' => false]);
echo $card === '' ? "   Karte leer\n" : ''; t(str_contains($card, 'GhostStrip') && str_contains($card, 'sv_dr_strip') && str_contains($card, 'CLOUD Act') && str_contains($card, 'Abrufe'), 'Karte: Schalter, Hinweis US-Anbieter, Zähler');

// ---------- Review 2026-12-13: Einschalten mit Geräte-Freigabe der Besitzerin (sobald ein Gerät eingetragen ist) ----------
require_once $root . '/inc/modules/admindev.php';
$apState = function (string $state, array $fps) { file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false,
    'approvers' => ['state' => $state, 'count' => count($fps), 'fps' => $fps, 'error' => $state === 'fehler' ? 'kaputt' : '']])); };
$gsRows = fn() => $db->query("SELECT * FROM admin_approvals WHERE action = 'strip_an' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$mkKey = function () { $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $pem = openssl_pkey_get_details($k)['key'];
    return [$k, base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)))]; };
[$kO, $pubO] = $mkKey(); [$kA, $pubA] = $mkKey();
$fpO = adm_key_fp($pubO); $fpA = adm_key_fp($pubA);
$devO = ['id' => 911, 'user_id' => $owner, 'pubkey' => $pubO, 'key_fp' => $fpO, 'kind' => 'phone', 'name' => 'T-Besitzerin'];
$devA = ['id' => 912, 'user_id' => $ADM, 'pubkey' => $pubA, 'key_fp' => $fpA, 'kind' => 'phone', 'name' => 'T-Admin'];
$sigOf = function ($key, array $r) { openssl_sign(fg_canonical((string)$r['rid'], (string)$r['job_id'], (string)$r['action'], (string)$r['arg'], (string)$r['requester'], (int)$r['expires']), $sg, $key, OPENSSL_ALGO_SHA256); return base64_encode($sg); };
set_setting(STRIP_ON_SETTING, '0'); set_setting(STRIP_PREVIEW_SETTING, '0');
test_2fa_session((int)($owner));
$apState('fehler', []);
t(throws(fn() => admin_darkroom_strip_post(user_load($owner), ['was' => 'strip', 'an' => '1']), '/fehlerhaft/') && setting(STRIP_ON_SETTING) === '0', 'Einschalten bei fehlerhafter Geräte-Liste → abgelehnt (fail closed)');
$apState('an', [$fpO, $fpA]);
$msg = admin_darkroom_strip_post(user_load($owner), ['was' => 'strip', 'an' => '1']); $rq = $gsRows()[0] ?? null;
t(str_contains($msg, 'Admin-App') && setting(STRIP_ON_SETTING) === '0' && $rq && $rq['arg'] === 'strip' && (int)$rq['self_req'] === 1 && !glob(SV_DIR . '/requests/*.json'),
    'mit Freigabe-Gerät: Einschalten nur als Anfrage „strip_an“ (noch aus, kein Auftrag für den Agent)');
t(throws(fn() => fg_decide(user_load($ADM), $devA, $rq['rid'], true, $sigOf($kA, $rq)), '/nur die Besitzerin/') && setting(STRIP_ON_SETTING) === '0', 'Gerät eines Admins kann GhostStrip nicht freischalten');
$rqX = $rq; $rqX['arg'] = 'vorschau';
t(throws(fn() => fg_decide(user_load($owner), $devO, $rq['rid'], true, $sigOf($kO, $rqX)), '/Signatur/') && setting(STRIP_ON_SETTING) === '0', 'Signatur über anderes Argument passt nicht');
$res = fg_decide(user_load($owner), $devO, $rq['rid'], true, $sigOf($kO, $rq));
t(!empty($res['ok']) && setting(STRIP_ON_SETTING) === '1' && !strip_preview_allowed(), 'Besitzerin bestätigt auf ihrem Gerät → GhostStrip an (Vorschau bleibt aus)');
admin_darkroom_strip_post(user_load($owner), ['was' => 'vorschau', 'an' => '1']); $rqV = $gsRows()[0];
admin_darkroom_strip_post(user_load($ADM), ['was' => 'vorschau', 'an' => '0']);
t(!strip_preview_allowed() && $db->query("SELECT status FROM admin_approvals WHERE rid = '" . $rqV['rid'] . "'")->fetchColumn() === 'abgelehnt'
    && throws(fn() => fg_decide(user_load($owner), $devO, $rqV['rid'], true, $sigOf($kO, $rqV)), '/schon/') && !strip_preview_allowed(), 'Ausschalten bricht offene Anfrage ab – spätere Bestätigung wirkt nicht');
$fake = fg_create(user_load($owner), FG_STRIP_ACTION, 'alles', true);
t(throws(fn() => fg_decide(user_load($owner), $devO, $fake['rid'], true, $sigOf($kO, $fake)), '/Ungültige Angabe/') && !strip_preview_allowed(), 'Anfrage mit fremdem Argument schaltet nie');
t((bool)preg_match('/FG_DR_ACTION, FG_STRIP_ACTION[,\]]/', (string)file_get_contents($root . '/inc/modules/admindev.php')), 'Admin-App: „strip_an“-Anfragen sieht nur die Besitzerin');
@unlink(SV_DIR . '/status.json'); $_SESSION = [];
set_setting(STRIP_ON_SETTING, '1');

// ---------- Review 2026-12-13: Anmeldung ohne zweiten Faktor (2FA-Hebel, Markierung „no2fa“) zählt nie ----------
$session($A); $_SESSION['auth']['no2fa'] = true; $_SESSION['auth']['factors'] = ['password'];
$ua = user_load($A);
t(in_array(strip_viewer_reason($ua), ['zweifaktor_anmeldung', 'sicherheit'], true) && medien_strip_html($ua) === '', 'no2fa-Anmeldung: kein GhostStrip (Seite, Abschnitt)');
t(throws(fn() => strip_optin_set(user_load($A), true)), 'no2fa-Anmeldung: keine Freigabe erteilen');
$session($A); $_SESSION['auth']['no2fa'] = true;   // Markierung bleibt, auch wenn Faktoren (fälschlich) dabei stünden → ohne aktive, bewiesene Sitzung nie
$__s = $_SESSION; session_write_close(); $_SESSION = $__s;   // ohne aktive Sitzung prüfen
t(strip_viewer_2fa_reason($ua) === 'zweifaktor_anmeldung', 'no2fa-Markierung ohne bewiesene Sitzung → nein (doppelt geprüft)');
session_start(); $_SESSION = $__s;
t(in_array(STRIP_OPTOUT_ACT, TWOFA_NO2FA_FREE, true) && !in_array('optin', TWOFA_NO2FA_FREE, true) && twofa_no2fa_reason(null, STRIP_OPTOUT_ACT) === ''
    && str_contains(strip_optin_form_html($A), 'value="' . STRIP_OPTOUT_ACT . '"'), 'Zurücknehmen geht auch aus einer no2fa-Anmeldung (Schutz steigt); Erteilen nicht');
$session($A);

// ---------- Review 2026-12-13: Freigabe an Konto-ID UND Namen gebunden; gelöschte Konten verlieren sie ----------
t(strip_optin_on($A) && (string)$db->query("SELECT uname FROM strip_optin WHERE user_id = $A")->fetchColumn() === 'gsa' . $tag, 'Freigabe speichert den Benutzernamen');
$db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['gsa' . $tag . 'neu', $A]);
t(!strip_optin_on($A) && !in_array($A, strip_optin_ids(), true) && strip_api('web', 'strip', $WK)['posts'] === [] && !in_array((string)$A, strip_export_subs()['subs'], true),
    'anderer Name unter derselben ID (z. B. wiederverwendete ID) → Freigabe gilt nicht');
$db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['gsa' . $tag, $A]);
t(strip_optin_on($A) && count(strip_api('web', 'strip', $WK)['posts']) === 1, 'Name wieder passend → Freigabe gilt');
$db->prepare('INSERT INTO strip_optin (user_id, created, uname) VALUES (?, ?, ?)')->execute([987654321, time(), 'weg']);
strip_export_subs();
t((int)$db->query('SELECT COUNT(*) FROM strip_optin WHERE user_id = 987654321')->fetchColumn() === 0, 'Export entfernt Freigaben gelöschter Konten');
$db->prepare("UPDATE strip_optin SET uname = '' WHERE user_id = ?")->execute([$A]);
t(!strip_optin_on($A), 'alte Zeile ohne Namen → gilt nicht (neu erteilen)');
t(strip_optin_set(user_load($A), true) === true && strip_optin_on($A), 'neu erteilen ersetzt die alte Zeile');

// ---------- Review 2026-12-13: Bildtexte – Darkroom-Adressen in jeder Schreibweise, Erwähnungen anderer Konten ----------
$H = 'darkroom.site.test';
$cases = ['siehe https://darkroom.site.test/p/1' => false, 'DARKROOM.SITE.TEST/x' => false, 'darkroom%2esite%2etest/a' => false, 'darkroom[.]site[.]test' => false,
    'darkroom(.)site(.)test' => false, 'darkroom。site。test' => false, 'darkroom．site．test/p' => false, 'www.darkroom.site.test' => false, 'darkroom.site.test' => false,
    "darkroom.\u{200b}site.test" => false, 'darkroom [dot] site [dot] test' => false];
$okH = true; foreach ($cases as $in => $_) { $o = strip_clean_text($in, 500, $H); if (preg_match('~darkroom.{0,8}site~iu', $o)) { $okH = false; echo "   bleibt: $in → $o\n"; } }
t($okH, 'Darkroom-Adresse in jeder Schreibweise entfernt (Schema, Großschreibung, %2e, [.], (.), 。, ．, Nullbreite, [dot])');
t(strip_clean_text('mysite.test und site.test bleiben', 200, $H) === 'mysite.test und site.test bleiben', 'andere Adressen bleiben');
$o = strip_clean_text('mit @bea und @carl@darkroom.site.test, ich @anna, Mail a@b.de', 300, $H, 'anna');
t(!str_contains($o, 'bea') && !str_contains($o, 'carl') && str_contains($o, '@anna') && str_contains($o, 'a@b.de'), 'Erwähnungen anderer Konten unkenntlich (die haben nicht freigegeben), eigener Name + E-Mail-Text bleiben');

// ---------- 2026-12-19: GhostStrip als eigene Quelle in den NSFW-Medien (Suche, Blättern, Lightbox) ----------
require_once $root . '/inc/modules/medien_nsfw.php';
$session($A); set_setting(STRIP_ON_SETTING, '1');
$fd = str_repeat('d', 32) . '.webp'; file_put_contents("$SD/m/$fd", "RIFF\0\0\0\0WEBPVP8 ");
$gp = fn(string $id, int $sub, string $user, string $cap, int $age, array $fs = []) => ['id' => $id, 'sub' => (string)$sub, 'user' => $user, 'name' => ucfirst($user), 'caption' => $cap, 'at' => $now - $age,
    'media' => array_map(fn($f) => ['f' => $f, 'mime' => str_ends_with($f, '.webp') ? 'image/webp' : 'image/jpeg', 'w' => 10, 'h' => 20, 'alt' => 'Alt ' . $user], $fs ?: [$f1])];
$G1 = str_repeat('a1', 12); $G2 = str_repeat('a2', 12); $G3 = str_repeat('a3', 12); $G4 = str_repeat('a4', 12); $G5 = str_repeat('a5', 12); $GB = str_repeat('b1', 12); $GT = str_repeat('a6', 12);
$ix([$gp($G1, $A, 'anna', 'Abendlicht #Latex #fox', 5, [$f1, $fd]), $gp($G2, $A, 'anna', 'Morgen im Studio #fox', 30), $gp($G3, $A, 'anna', 'Zweites Bild', 30),
     $gp($G4, $A, 'anna', 'gleiche Zeit #studio', 30), $gp($G5, $A, 'anna', 'alt', 60), $gp($GB, $B, 'bea', 'Bea #fox', 10), $gp($GT, $A, 'anna', 'gesperrt #teen', 40)]);
$uA = user_load($A);
// Quelle erscheint nur mit vollem Tor
$src = strip_gallery_source($uA);
t(is_array($src) && $src['name'] === 'GhostStrip' && $src['icon'] === '🔞' && $src['nsfw'] === true && $src['sfw'] === false && empty($src['needs_key']), 'Quelle „🔞 GhostStrip“ mit allen Toren vorhanden');
t(!isset(NSFW_PROVIDERS[STRIP_GALLERY_ID]) && !in_array(STRIP_GALLERY_ID, NSFW_SOCIAL_SOURCES, true), 'GhostStrip steht NICHT in NSFW_PROVIDERS (nie Bot/Automatik/Discord/SFW-Medien)');
$r = strip_gallery_search($uA, '', '', 40);
$ids = array_column($r['posts'], 'id');
t($ids === [$G1, $G2, $G3, $G4, $G5] && $r['hidden'] === 0 && $r['more'] === false && $r['cursor'] === '', 'Feed: nur freigegebene Beiträge, neueste zuerst; Bea ohne Freigabe fehlt; #teen (feste Sperrliste) gar nicht geliefert');
t(strip_web_posts(['id' => $GT]) === [] && array_search($GT, array_column(strip_web_posts(['limit' => 50]), 'id'), true) === false, 'feste Sperrliste gilt für alle Wege (Bereich der NSFW-Seite, strip.php, Bild-Proxy) – nicht nur die Galerie-Quelle');
$c0 = nsfw_cfg(); $c1 = $c0; $c1['blacklist'] = ['latex']; nsfw_cfg_save($c1);
$rl = strip_gallery_search($uA, '');
t(array_column($rl['posts'], 'id') === [$G2, $G3, $G4, $G5] && $rl['hidden'] === 1, 'eigene Sperrliste der Galerie (#Latex) → ausgeblendet und gezählt');
nsfw_cfg_save($c0);
$p0 = $r['posts'][0];
t($p0['provider'] === 'strip' && $p0['key'] === 'strip:' . $G1 && $p0['v_preview'] === 'strip.php?m=' . $f1 . '&p=' . $G1 && $p0['x_url'] === $p0['url'] && count($p0['media']) === 2
  && $p0['media'][1]['src'] === 'strip.php?m=' . $fd . '&p=' . $G1 && $p0['media'][1]['t'] === 'image' && $p0['tags'] === ['latex', 'fox'] && $p0['acct'] === 'anna' && $p0['page'] === 'strip.php?p=' . $G1 && $p0['fav'] === false,
  'Beitrag im Galerie-Format: alle Bilder nur über strip.php (Tor), Hashtags als Tags, Link auf die GhostStrip-Seite');
$allUrls = []; array_walk_recursive($r, function ($v, $k) use (&$allUrls) { if (is_string($v) && preg_match('#^(https?:)?//#', $v)) $allUrls[] = $v; });
t(array_filter($allUrls, fn($x) => !str_starts_with($x, 'https://darkroom.site.test/')) === [] && array_column($r['posts'], 'dr') === array_fill(0, 5, '')
  && !isset($p0['sub']) && !str_contains(json_encode($r), '"sub"'), 'keine fremden Rechner, keine Konto-IDs; Darkroom nur als Profil-Link der Person');
// Suche: Text, #Hashtag, @Konto, Ausschluss
// „Im Darkroom öffnen“: nur wenn der Darkroom-Link für diese Person erscheint (dr_link_url) – dann das Profil der Person
require_once $root . '/inc/modules/oauth.php'; oa_schema();
$cidG = 'gnc_' . bin2hex(random_bytes(12)); $db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, redirects, homepage, created) VALUES (0, ?, ?, ?, ?, ?)')->execute(['Darkroom', $cidG, json_encode(['https://darkroom.site.test/auth/callback']), 'https://darkroom.site.test/', time()]);
set_setting('darkroom_oidc_client', $cidG); sitenav_service_urls(true);
$rd = strip_gallery_search($uA, '#fox');
t(dr_link_url($uA) === 'https://darkroom.site.test/' && array_column($rd['posts'], 'dr') === ['https://darkroom.site.test/anna', 'https://darkroom.site.test/anna'], 'Darkroom eingerichtet → „Im Darkroom öffnen“ = Profil der Person (Index kennt keine Beitrags-Adressen)');
$sid = fn(string $q) => array_column(strip_gallery_search($uA, $q)['posts'], 'id');
t($sid('#fox') === [$G1, $G2] && $sid('studio') === [$G2, $G4] && $sid('#studio') === [$G4] && $sid('studio -#fox') === [$G4], 'Suche: #Hashtag, Text (Bildtext), Ausschluss');
t($sid('@anna') === [$G1, $G2, $G3, $G4, $G5] && $sid('@bea') === [] && $sid('#FOX') === [$G1, $G2] && $sid('alt anna') === [$G1, $G2, $G3, $G4, $G5], 'Suche: @Konto (nur mit Freigabe), Groß/Klein egal, Bildbeschreibung zählt');
t(throws(fn() => strip_gallery_search($uA, 'teen'), '/gesperrt/') && throws(fn() => strip_gallery_search($uA, '#loli'), '/gesperrt/'), 'Suche nach gesperrten Begriffen (feste Sperrliste) → abgelehnt');
// Blättern: Cursor = Zeit.ID – auch bei gleicher Zeit nichts doppelt/verloren
$a = strip_gallery_search($uA, '', '', 2); $b = strip_gallery_search($uA, '', $a['cursor'], 2); $c = strip_gallery_search($uA, '', $b['cursor'], 2);
t($a['more'] && $b['more'] && !$c['more'] && array_merge(array_column($a['posts'], 'id'), array_column($b['posts'], 'id'), array_column($c['posts'], 'id')) === [$G1, $G2, $G3, $G4, $G5]
  && preg_match('/^\d+\.[0-9a-f]{24}$/', $a['cursor']), 'Blättern: lückenlos, ohne Doppelte (gleiche Zeitstempel)');
t(array_column(strip_gallery_search($uA, '', ($now - 30) . '.' . str_repeat('f', 24), 10)['posts'], 'id') === [$G5], 'Blättern: letzter Beitrag inzwischen weg → weiter nach Zeit');
t(strip_gallery_search($uA, '', 'Unsinn', 2)['posts'][0]['id'] === $G1, 'ungültiger Cursor → von vorn');
// andere Person mit Freigabe; Zurücknehmen und Sperren wirken sofort
$session($B); strip_optin_set(user_load($B), true); $session($A);
t($sid('@bea') === [$GB] && in_array($GB, $sid(''), true), 'Freigabe einer weiteren Person → ihre Beiträge erscheinen');
$session($B); strip_optin_set(user_load($B), false); $session($A);
t($sid('@bea') === [] && !in_array($GB, $sid(''), true), 'Freigabe zurückgenommen → sofort weg');
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$A, time(), time()]);
$banG = (int)$db->lastInsertId(); $db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$banG, (string)$A, time()]);
$session($B); $sB = strip_gallery_search(user_load($B), ''); $session($A);
t(($sB['posts'] ?? null) === [], 'Konto der Beiträge gesperrt/gebannt → sofort keine Beiträge mehr');
$db->prepare("UPDATE bans SET state = 'lifted' WHERE id = ?")->execute([$banG]); $db->prepare('DELETE FROM ban_links WHERE ban_id = ?')->execute([$banG]);
// ohne Tor: Quelle gar nicht vorhanden
$none = function (?array $u) { return strip_gallery_source($u) === null && strip_gallery_search($u, '') === null && strip_gallery_search($u, '#fox', '', 5) === null; };
t($none(null), 'Gast/abgemeldet → keine Quelle, keine Daten');
set_setting('media_mode_' . $A, 'sfw'); t($none(user_load($A)), 'SFW-Modus → keine Quelle'); set_setting('media_mode_' . $A, 'nsfw');
set_setting('nsfw_age_' . $A, ''); t($none(user_load($A)), 'Alter nicht bestätigt → keine Quelle'); set_setting('nsfw_age_' . $A, date('c'));
$session($A, ['password']); t($none(user_load($A)), 'Anmeldung ohne zweiten Faktor → keine Quelle');
$session($A); $_SESSION['auth']['no2fa'] = true; $_SESSION['auth']['factors'] = ['password']; t($none(user_load($A)), 'no2fa-Anmeldung (2FA-Hebel) → keine Quelle');
$session($X); t($none(user_load($X)), 'ohne Darkroom-Recht (Darkroom-Tor) → keine Quelle');
$session($N); t($none(user_load($N)), 'Konto ohne Zwei-Faktor → keine Quelle');
$session($A); $pv = user_load($A); $pv['preview'] = 1; t($none($pv), '„Ansicht als Rolle“ → keine Quelle');
$mkv($A, false); t($none(user_load($A)), 'Verified 18+/NSFW-Schalter weg → keine Quelle'); $mkv($A, true);
foreach ([['discord_nsfw_off', '1', '', 'Not-Aus (Panik)'], ['maintenance', '1', '0', 'Wartung'], [STRIP_ON_SETTING, '0', '1', 'GhostStrip aus']] as [$k, $v, $back, $lbl]) {
    set_setting($k, $v); t($none(user_load($A)), $lbl . ' → keine Quelle, keine Daten (sofort)'); set_setting($k, $back);
}
t(strip_gallery_source(user_load($A)) !== null, 'alle Tore wieder erfüllt → Quelle wieder da');
// Weiche in den NSFW-Medien: ohne Tor wie eine unbekannte Quelle (verrät nichts), nie gespeicherte Suche/Favorit/Discord
$G = ['mode' => 'nsfw', 'uid' => $A];
$err = function (array $in, string $act = 'search') use ($G) { try { medien_nsfw_api($G, $act, $in); return ''; } catch (NsfwError $e) { return $e->getMessage(); } };
$e1 = $err(['provider' => 'strip', 'q' => '']); $e2 = $err(['provider' => 'gibtsnicht', 'q' => '']);
t($e1 === 'Unbekannte Bilder-Quelle.' && $e1 === $e2, 'Aktion „search“ ohne Tor (hier ohne Anmeldung) → gleiche Meldung wie jede unbekannte Quelle');
t($err(['provider' => 'strip', 'name' => 'x', 'q' => ''], 'saved_add') === 'Unbekannte Bilder-Quelle.', 'GhostStrip lässt sich nie als gespeicherte Suche (Automatik/Bot) ablegen');
t(throws(fn() => nsfw_post_from_input(json_encode($p0)), '/Ungültiger Beitrag/'), 'GhostStrip-Beiträge nie als Favorit/Discord-Beitrag (nsfw_post_from_input lehnt ab)');
$mn = (string)file_get_contents($root . '/inc/modules/medien_nsfw.php');
t(str_contains($mn, '$gs = strip_gallery_source(current_user());') && str_contains($mn, 'strip_gallery_search(current_user(),') && str_contains($mn, "|| \$id === STRIP_GALLERY_ID) continue;")
  && str_contains($mn, "\$cfg['default'] === STRIP_GALLERY_ID"), 'Seite/Aktion: Quelle nur über das Tor, nie Standard-Quelle');
$js = (string)file_get_contents($root . '/assets/js/nsfw.js');
t(str_contains($js, "const isStrip = id => id === 'strip'") && str_contains($js, "filter(([id]) => id !== 'strip')") && str_contains($js, '🔞 Im Darkroom öffnen') && str_contains($js, '!isStrip(p.provider) ?')
  && str_contains($js, 'GhostStrip-Suchen lassen sich nicht speichern'), 'JS: Lightbox mit „Im Darkroom öffnen“, ohne Favorit/Discord, nicht speicherbar, nicht in der Favoriten-Auswahl');
$noLeak = true;
foreach (['api.php', 'mcpconn.php', 'inc/modules/webapi.php', 'inc/modules/mcpconn.php', 'inc/modules/mcpconn_tools.php', 'inc/modules/botapi.php', 'inc/modules/siteapi.php', 'client.php', 'nexusacct.php', 'inc/modules/nsfw.php', 'inc/modules/discord.php'] as $f)
    if (is_file($root . '/' . $f) && preg_match('/strip_gallery|STRIP_GALLERY_ID/', (string)file_get_contents($root . '/' . $f))) { $noLeak = false; echo "   $f nennt die GhostStrip-Quelle\n"; }
t($noLeak, 'GhostStrip-Quelle nur in den NSFW-Medien – nicht in Web-API, Claude-Konnektor, botapi/siteapi, Apps, Bilder-APIs, Discord');
t(nsfw_start_badge('strip') === ['Darkroom · mit 2FA', 'own'], 'Startkachel: Abzeichen „Darkroom · mit 2FA“');
$bt = strip_api('bot', STRIP_SCOPE, $BK, ['limit' => 50]);
t(count($bt['posts']) === 5 && !in_array($GT, array_column($bt['posts'], 'id'), true), 'Bot-Feed: keine Suche über den Bot-Weg; feste Sperrliste gilt auch dort (#teen fehlt)');
// Sperrliste auch gegen Umgehung (Review 2026-12-19): Wortteile, Unterstrich, Groß/Klein, Vollbreite, Bildtext ohne #, Bildbeschreibung, Name
$K = fn(int $i) => sprintf('c%023x', $i);
$ix([$gp($K(1), $A, 'anna', 'ok und erlaubt #fox', 5), $gp($K(2), $A, 'anna', 'neu #Teen_Girl', 6), $gp($K(3), $A, 'anna', 'TEEN ohne Raute', 7), $gp($K(4), $A, 'anna', "\u{FF54}\u{FF45}\u{FF45}\u{FF4E} vollbreit", 8),
     $gp($K(5), $A, 'anna', '#TeenLoli', 9), $gp($K(6), $A, 'anna', 'zwei #female_child', 10), $gp($K(7), $A, 'anna', 'eighteen und canteen sind ok', 11)]);
$ixw = json_decode((string)file_get_contents("$SD/index.json"), true); $ixw['posts'][] = $gp($K(8), $A, 'anna', 'nur Bild', 12); $ixw['posts'][7]['media'][0]['alt'] = 'a child';
$ixw['posts'][] = $gp($K(9), $A, 'anna', 'Name', 13); $ixw['posts'][8]['name'] = 'Schoolgirls'; file_put_contents("$SD/index.json", json_encode($ixw)); chmod("$SD/index.json", 0640);
$rb = strip_gallery_search($uA, '');
t(array_column($rb['posts'], 'id') === [$K(1), $K(7)] && count(strip_api('bot', STRIP_SCOPE, $BK, ['limit' => 50])['posts']) === 2, 'Sperrliste: #Teen_Girl, Text ohne #, Vollbreite, Wortteil (#TeenLoli), Wortfolge (#female_child), Bildbeschreibung, Name → ausgeblendet; „eighteen“/„canteen“ bleiben');
t(throws(fn() => strip_gallery_search($uA, 'teen.'), '/gesperrt/') && throws(fn() => strip_gallery_search($uA, "\u{FF54}\u{FF45}\u{FF45}\u{FF4E}"), '/gesperrt/') && throws(fn() => strip_gallery_search($uA, '#Teen_Girl'), '/gesperrt/')
  && throws(fn() => strip_gallery_search($uA, 'lolis'), '/gesperrt/') && throws(fn() => strip_gallery_search($uA, 'female-child'), '/gesperrt/') && !throws(fn() => strip_gallery_search($uA, 'eighteen -teen'), '/gesperrt/'),
  'Suche: gesperrte Begriffe auch mit Satzzeichen, Vollbreite, Unterstrich, Wortteil, Bindestrich gesperrt – Ausschluss „-teen“ erlaubt');
t(strip_gallery_search($uA, '%') ['posts'] === [] && strip_gallery_search($uA, '_')['posts'] === [] && count(strip_gallery_search($uA, str_repeat('(a+)+', 60))['posts']) === 0, 'Suche: Platzhalter/Regex-Zeichen wirken nur als Text (keine SQL/LIKE/Regex)');
$db->prepare('DELETE FROM oauth_apps WHERE client_id = ?')->execute([$cidG]); set_setting('darkroom_oidc_client', '');

rmrf($tmp);
echo "\nstrip_test ($engine): $n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
