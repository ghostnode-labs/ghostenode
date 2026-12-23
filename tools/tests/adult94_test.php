<?php
/**
 * Tests für die 9.4 🔞 18+-Zentrale der Webseite (inc/modules/adult94.php, daten18.php, regeln18.php, nexusacct.php?a=private) –
 * Ein-Klick-Privat (sperrt 18+ auf der Webseite, App übernimmt), verschlüsselter Export (gleiches Format wie die App), Löschen nur mit
 * Anmeldung + CSRF + Bestätigung, Regeln nur mit Verified 18+. Nur Testdaten, kein echtes Konto.
 *   php tools/tests/adult94_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/adult94_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gna94-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/adult94.php';
require_once $root . '/inc/modules/botsso.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
/** Einstellung frisch aus der Datenbank (der Server-Prozess schreibt, der Zwischenspeicher dieses Prozesses kennt das nicht) */
function fresh_setting(string $k): string { $c = &setting_cache(); foreach (site_db()->query('SELECT key, value FROM settings') as $r) $c[$r['key']] = $r['value']; if (!isset($c[$k])) return ''; return (string)$c[$k]; }
function q1(string $sql, array $a = []) { $st = nx_db()->prepare($sql); $st->execute($a); $v = $st->fetchColumn(); $st->closeCursor(); return $v; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['A94' . $tag]); $role = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$role, 'nsfw.browse']);
$A = auth_create('a94a' . $tag, 'Test-Passwort-123!', $role, 'Anna');
$B = auth_create('a94b' . $tag, 'Test-Passwort-123!', $role, 'Ben');
$vA = 'usr_' . substr(md5('a' . $tag), 0, 8) . '-1111-2222-3333-444444444444';
$vB = 'usr_' . substr(md5('b' . $tag), 0, 8) . '-1111-2222-3333-444444444444';
foreach ([[$A, $vA, 'AnnaVR'], [$B, $vB, 'BenVR']] as [$u, $v, $nm]) {
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$u]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$u, $v, $nm, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$v]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$v, $nm, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$v]);
}
$tokA = bin2hex(random_bytes(32));
nx_db()->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen) VALUES (?, ?, ?, ?, ?)')->execute([hash('sha256', $tokA), $vA, 'Test-PC', time(), time()]);
a94_schema();
// 18+-Testdaten von A (und eine fremde Zeile von B, die bleiben muss)
$now = time();
nx_db()->prepare("INSERT INTO toy_links (id, owner, partner, cap, created, expires) VALUES (?, ?, ?, 40, ?, ?)")->execute(['l1' . $tag, $vA, $vB, $now, $now + 3600]);
nx_db()->prepare("INSERT INTO toy_links (id, owner, partner, cap, created, expires) VALUES (?, ?, ?, 40, ?, ?)")->execute(['l2' . $tag, $vB, 'usr_00000000-9999-2222-3333-444444444444', $now, $now + 3600]);
nx_db()->prepare('INSERT INTO toy_log (link_id, owner, actor, ts, cmd) VALUES (?, ?, ?, ?, ?)')->execute(['l1' . $tag, $vA, $vB, $now, 'set']);
nx_db()->prepare("INSERT INTO adult_couples (a, b, name, created, updated) VALUES (?, ?, 'Geheimes Paar', ?, ?)")->execute([$vA, $vB, $now, $now]);
nx_db()->prepare("INSERT INTO adult_templates (kind, title, body, author, created, updated) VALUES ('scene', 'Meine Vorlage', '{}', ?, ?, ?)")->execute([$vA, $now, $now]);
$tplA = (int)q1('SELECT id FROM adult_templates WHERE author = ?', [$vA]);
nx_db()->prepare('INSERT INTO adult_tpl_votes (tpl_id, vrc_id, stars, created) VALUES (?, ?, 5, ?)')->execute([$tplA, $vB, $now]);
set_setting('nsfw_favs_' . $A, json_encode([['key' => 'e621:1']]));

// ---------- Ein-Klick-Privat ----------
$acc = nx_account($vA);
t(nx_nsfw_allowed($acc) && botsso_verified18(user_load($A)), 'A ist 18+-freigegeben (' . $engine . ')');
a94_private_set($vA, true, 'test');
$acc = nx_account($vA);
t(!nx_nsfw_allowed($acc) && !botsso_verified18(user_load($A)), 'privat → 18+ auf der Webseite aus (Galerie, Nexus Web, Partner-Abfragen)');
t(nx_public($acc)['private'] === true && nx_public($acc)['nsfw_on'] === true, 'App sieht „privat“ (NSFW-Schalter selbst bleibt)');
$accB = nx_account($vB);
t(nx_nsfw_allowed($accB), 'andere Konten unberührt');
a94_private_set($vA, false, 'test');
$acc = nx_account($vA);
t(nx_nsfw_allowed($acc), 'privat aus → wieder frei');
// Panik (Admin-App / Zentrale): 18+ überall aus – Webseite, Apps, Toy-Relay, Voice; Aufheben bleibt für 18+-Konten möglich
set_setting('discord_nsfw_off', '1');
$acc = nx_account($vA); $accB = nx_account($vB);
t(!nx_nsfw_allowed($acc) && !nx_nsfw_allowed($accB) && !botsso_verified18(user_load($A)) && nx_panic_on(), 'Panik → 18+ für alle aus (zentrale Prüfung)');
t(nx_nsfw_allowed($acc, true) && botsso_verified18(user_load($A), true), 'Panik aufheben: Prüfung ohne Panik möglich (nur dafür)');
t(nx_public($acc)['nsfw_on'] === false && nx_public($acc)['panic'] === true && !empty($acc['nsfw_on']), 'Panik: Apps bekommen nsfw_on=false + panic, der gespeicherte NSFW-Schalter bleibt');
set_setting('discord_nsfw_off', '');
$acc = nx_account($vA);
t(nx_nsfw_allowed($acc), 'Panik aus → wieder frei');
t(throws(fn() => a94_private_set('kaputt', true, 'x'), '/Ungültige/'), 'nur gültige VRChat-IDs');

// ---------- Export / Format ----------
$c = a94_collect($A, $vA);
t(isset($c['data']['toy_links'], $c['data']['toy_log'], $c['data']['adult_couples'], $c['data']['adult_templates'], $c['data']['adult_tpl_votes'], $c['data']['nsfw_favs']), 'Export enthält alle Bereiche ' . json_encode($c['areas']));
t(count($c['data']['toy_links']) === 1, 'nur eigene Verbindungen');
t(throws(fn() => a94_seal($c, 'kurz'), '/10 Zeichen/'), 'Export-Passwort mind. 10 Zeichen');
$bin = a94_seal($c, 'export-passwort-1');
t(substr($bin, 0, 4) === 'GN18' && !str_contains($bin, 'Geheimes Paar'), 'Datei verschlüsselt (GN18)');
t(a94_open($bin, 'export-passwort-1')['data']['adult_couples'][0]['name'] === 'Geheimes Paar', 'mit Passwort lesbar');
t(throws(fn() => a94_open($bin, 'falsches-pw-123'), '/Falsches Passwort/'), 'falsches Passwort');
// gleiches Format wie die App: Node kann die Datei öffnen (falls Node da ist)
$app = (string)(getenv('A94_APP') ?: realpath($root . '/../vrc_nexus/apps/vrc-nexus/backend/nsfwhub.js') ?: '');
if ($app !== '' && trim((string)shell_exec('command -v node')) !== '') {
    file_put_contents($tmp . '/x.gn18', $bin);
    $o = trim((string)shell_exec('node -e ' . escapeshellarg('const H=require(' . json_encode($app) . ');console.log(H.open(require("fs").readFileSync(' . json_encode($tmp . '/x.gn18') . '),"export-passwort-1").data.adult_couples[0].name)') . ' 2>&1'));
    t($o === 'Geheimes Paar', 'App (nsfwhub.js) öffnet den Webseiten-Export: ' . $o);
}

// ---------- HTTP ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["daten18.php", "regeln18.php", "nexusacct.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = true): array {
    global $port;
    if ($post !== null && $csrf && is_array($post)) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (int $u) use ($tmp) { $jar = $tmp . '/jar_' . $u; req('/__testlogin/' . $u, $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    // App: Ein-Klick-Privat über nexusacct.php?a=private
    $r = req('/nexusacct.php?a=private', '', json_encode(['token' => $tokA, 'on' => true]), ['Content-Type: application/json']);
    $j = json_decode($r['body'], true);
    t($r['code'] === 200 && ($j['account']['private'] ?? null) === true && fresh_setting('nx_priv_' . strtolower($vA)) !== '' && a94_private($vA), 'App schaltet privat (a=private) ' . $r['code']);
    // Gerät mit GhostID: alle Kennungen der Person (auch gn_<Konto>), aus nimmt sie zurück; Konto ohne VRChat: Knopf auf der Seite geht
    nx_db()->prepare('UPDATE nexus_devices SET gn_uid = ? WHERE vrc_id = ?')->execute([$A, $vA]);
    $r = req('/nexusacct.php?a=private', '', json_encode(['token' => $tokA, 'on' => true]), ['Content-Type: application/json']); fresh_setting('x');
    $x = a94_private($vA) && a94_private('gn_' . $A) && !a94_private('gn_' . $B);
    $r = req('/nexusacct.php?a=private', '', json_encode(['token' => $tokA, 'on' => false]), ['Content-Type: application/json']); fresh_setting('x');
    t($x && $r['code'] === 200 && !a94_private($vA) && !a94_private('gn_' . $A), 'App: privat an/aus an allen Kennungen der Person');
    nx_db()->prepare('UPDATE nexus_devices SET gn_uid = 0 WHERE vrc_id = ?')->execute([$vA]);
    $r = req('/nexusacct.php?a=private', '', json_encode(['token' => $tokA, 'on' => true]), ['Content-Type: application/json']); fresh_setting('x');
    $r = req('/nexusacct.php?a=me', '', json_encode(['token' => $tokA]), ['Content-Type: application/json']);
    t((json_decode($r['body'], true)['account']['private'] ?? null) === true, 'a=me meldet „privat“ an andere Geräte');
    $r = req('/nexusacct.php?a=private', '', json_encode(['token' => str_repeat('0', 64), 'on' => true]), ['Content-Type: application/json']);
    t($r['code'] === 401, 'ohne gültiges Konto-Token → 401');
    // Regeln: nur Verified 18+, nicht im Privat-Modus
    $ja = $login($A); $jb = $login($B);
    $r = req('/regeln18.php', $ja);
    t($r['code'] === 403 && !str_contains($r['body'], 'Einverständnis zuerst'), 'Regeln im Privat-Modus zu');
    $r = req('/regeln18.php', $jb);
    t($r['code'] === 200 && str_contains($r['body'], 'Einverständnis zuerst') && preg_match('/class="r18-card sz-(m|xl)/', $r['body']) && str_contains($r['body'], 'nx-masonry'), 'Regeln für Verified 18+ im 4er-Raster');
    $r = req('/regeln18.php');
    t($r['code'] === 403 && str_contains($r['body'], 'Ab hier 18+') && str_contains($r['body'], 'admin.php?next=regeln18.php') && !str_contains($r['body'], 'r18-card'), 'Regeln ohne Anmeldung → Seite „403 · 18+“ mit „Anmelden“, kein Inhalt');
    // Daten-Seite: Angaben zum getrennten 18+-Bilderdienst nur hinter dessen Tor
    require_once $root . '/inc/modules/oidc.php';
    $keepSperre = setting('darkroom_sperre', ''); $keepApp = setting('darkroom_oidc_client', '');
    $none = fn(array $r) => !preg_match('/darkroom|ghoststrip/i', $r['body']);
    $r = req('/daten18.php', $jb);
    t($r['code'] === 200 && $none($r), 'Daten-Seite ohne eingerichteten Dienst: nichts davon');
    oidc_darkroom_client('https://darkroom.site.test/auth/oidc/callback');
    set_setting('darkroom_sperre', 'hart');
    $r = req('/daten18.php', $jb);
    t($r['code'] === 200 && $none($r), 'Daten-Seite: Verified 18+ ohne Zugangsrecht (Sperre hart) → nichts im HTML');
    set_setting('darkroom_sperre', 'weich');
    $r = req('/daten18.php', $jb);
    t($r['code'] === 200 && str_contains($r['body'], 'id="darkroom" data-no-i18n') && str_contains($r['body'], 'Speicherdauer:') && str_contains($r['body'], 'Löschen:') && str_contains($r['body'], 'höchstens 60 Sekunden')
        && str_contains($r['body'], '15 Minuten') && str_contains($r['body'], '12 Stunden'), 'Daten-Seite hinter dem Tor: Daten, Zweck, Frist, Löschweg');
    set_setting('discord_nsfw_off', '1');
    $r = req('/daten18.php', $jb);
    t($none($r), 'Daten-Seite bei Not-Aus: nichts davon');
    set_setting('discord_nsfw_off', '');
    $r = req('/daten18.php', $ja);
    t($r['code'] === 200 && $none($r), 'Daten-Seite im Privat-Modus: nichts davon');
    $r = req('/daten18.php');
    t($none($r), 'Daten-Seite ohne Anmeldung: nichts davon');
    t(!str_contains((string)file_get_contents($root . '/assets/js/site-dict.js'), 'Darkroom: deine Daten'), 'Texte der Karte nicht im öffentlichen Wörterbuch');
    set_setting('darkroom_sperre', $keepSperre); set_setting('darkroom_oidc_client', $keepApp);
    // Daten-Seite: Privat beenden (POST + CSRF)
    $r = req('/daten18.php', $ja);
    t($r['code'] === 200 && str_contains($r['body'], 'Privat ist an') && str_contains($r['body'], 'Partner-Verbindungen') && !str_contains($r['body'], 'Geheimes Paar'), 'Daten-Seite: Status + Anzahlen, keine Inhalte');
    $r = req('/daten18.php', $ja, ['action' => 'private_off'], [], false);
    fresh_setting('x');
t($r['code'] === 403 && a94_private($vA), 'ohne CSRF-Token abgelehnt');
    $r = req('/daten18.php', $ja, ['action' => 'private_off'], $same);
    fresh_setting('x');
t($r['code'] === 200 && !a94_private($vA), 'Privat beendet (mit CSRF)');
    $r = req('/daten18.php', $ja, ['action' => A94_PRIVATE_ON_ACT], $same);
    fresh_setting('x');
t($r['code'] === 200 && a94_private($vA) && !a94_private($vB) && str_contains($r['body'], 'Privat ist an') && str_contains($r['body'], 'value="private_off"'), 'Ein-Klick-Privat an (a94_private_on, mit CSRF) – nur das eigene Konto');
    $r = req('/daten18.php', $ja, ['action' => 'private_off'], $same); fresh_setting('x');
    $r = req('/daten18.php', $ja, ['action' => 'private_on'], $same); fresh_setting('x');
t($r['code'] === 200 && a94_private($vA) && str_contains($r['body'], 'value="a94_private_on"') === false, 'alter Aktionsname private_on geht weiter (offene Seiten)');
    $r = req('/daten18.php', $ja, ['action' => 'private_off'], $same); fresh_setting('x');
    t(!a94_private($vA), 'wieder aus für die folgenden Tests');
    // Export über die Seite
    $r = req('/daten18.php', $ja, ['action' => 'export', 'pass' => 'seiten-passwort-1'], $same);
    t($r['code'] === 200 && str_contains($r['head'], 'attachment') && a94_open($r['body'], 'seiten-passwort-1')['vrc_id'] === strtolower($vA), 'Export-Datei über die Seite');
    // Löschen: nur mit Haken + LÖSCHEN
    $r = req('/daten18.php', $ja, ['action' => 'delete', 'confirm' => 'LÖSCHEN'], $same);
    t(str_contains($r['body'], 'Haken') && (int)q1('SELECT COUNT(*) FROM adult_couples WHERE a = ?', [$vA]) === 1, 'ohne Haken nichts gelöscht');
    $r = req('/daten18.php', $ja, ['action' => 'delete', 'sure' => '1', 'confirm' => 'ja'], $same);
    t((int)q1('SELECT COUNT(*) FROM toy_links WHERE owner = ?', [$vA]) === 1, 'falsches Wort → nichts gelöscht');
    $r = req('/daten18.php', $ja, ['action' => 'delete', 'sure' => '1', 'confirm' => 'löschen'], $same);
    t($r['code'] === 200 && str_contains($r['body'], 'Gelöscht'), 'gelöscht');
    t((int)q1('SELECT COUNT(*) FROM toy_links WHERE owner = ? OR partner = ?', [$vA, $vA]) === 0 && (int)q1('SELECT COUNT(*) FROM toy_log WHERE owner = ?', [$vA]) === 0
        && (int)q1('SELECT COUNT(*) FROM adult_couples WHERE a = ?', [$vA]) === 0 && (int)q1('SELECT COUNT(*) FROM adult_templates WHERE author = ?', [$vA]) === 0
        && (int)q1('SELECT COUNT(*) FROM adult_tpl_votes WHERE tpl_id = ?', [$tplA]) === 0 && fresh_setting('nsfw_favs_' . $A) === '', 'alle 18+-Daten von A weg');
    t((int)q1('SELECT COUNT(*) FROM toy_links WHERE id = ?', ['l2' . $tag]) === 1, 'Daten anderer bleiben');
    $a2 = nx_account($vA);
    t((int)$a2['nsfw_on'] === 0 && nx_verified18($a2), 'NSFW aus, Altersstatus bleibt');
    // Konto ganz ohne VRChat (Konto-Freigabe): Ein-Klick-Privat geht, „alles löschen“ schaltet auch diesen NSFW-Schalter aus
    $C = auth_create('a94c' . $tag, 'Test-Passwort-123!', $role, 'Cleo');
    $db->prepare("INSERT INTO age_manual_acc (user_id, status, valid_until, granted_at, granted_by, nsfw_on) VALUES (?, 'aktiv', ?, ?, 'Test', 1)")->execute([$C, time() + 86400, time()]);
    $jc = $login($C); $x = botsso_verified18(user_load($C));
    $r = req('/daten18.php', $jc, ['action' => A94_PRIVATE_ON_ACT], $same); fresh_setting('x');
    t($x && $r['code'] === 200 && str_contains($r['body'], 'Privat ist an') && a94_private('gn_' . $C) && !botsso_verified18(user_load($C)), 'ohne VRChat-Konto: Ein-Klick-Privat wirkt');
    $r = req('/daten18.php', $jc, ['action' => 'private_off'], $same); fresh_setting('x');
    t(!a94_private('gn_' . $C) && botsso_verified18(user_load($C)), '… und lässt sich selbst beenden');
    $r = req('/daten18.php', $jc, ['action' => 'delete', 'sure' => '1', 'confirm' => 'LÖSCHEN'], $same);
    t(str_contains($r['body'], 'Gelöscht') && !botsso_verified18(user_load($C)), 'alles gelöscht → NSFW-Schalter der Konto-Freigabe ist aus');
    // Seiten im Register ausgeblendet
    t(in_array('daten18.php', PAGE_IGNORE, true) && in_array('regeln18.php', PAGE_IGNORE, true), '18+-Seiten nie im öffentlichen Menü');
} finally {
    proc_terminate($proc);
    foreach ([$vA, $vB] as $v) { set_setting('nx_priv_' . $v, ''); nx_db()->prepare('DELETE FROM toy_links WHERE owner = ? OR partner = ?')->execute([$v, $v]); }
    if (getenv('KEEP_TMP')) echo "tmp: $tmp\n"; else rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
