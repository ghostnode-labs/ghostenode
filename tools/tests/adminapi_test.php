<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die GhostNode Admin-App auf der Webseite (inc/modules/admindev.php, adminapi.php, inc/admin/admindev_tab.php, tools/admin-devices.php):
 * Migration 11, Ausstellen nur durch RootAdmin (Besitzerin geschützt, nur Konten mit Admin-Recht + 2FA), Einmal-Code (einmal verwendbar, 10 Minuten),
 * Signatur (gültig / falsch / Wiederholung / Uhrzeit), Freigaben des Geräts UND Recht der Person, RootAdmin-Aufträge, Widerruf bei Bann und
 * Rechte-Entzug, Panik mit Uhren-Freigabe, kein 18+ nach außen, Audit „über Admin-App (Gerät …)“, Grenzen gegen Missbrauch.
 * Nur Attrappen: eigene Testschlüssel, kein Bot, kein Server-Agent (Wegwerf-Ordner), keine echten Konten.
 *   php tools/tests/adminapi_test.php           (SQLite)
 *   php my.php tools/tests/adminapi_test.php    (gleiche Tests gegen ein lokales Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnadm-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/adminapi.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
require_once __DIR__ . '/../../inc/admin/admindev_tab.php';

session_save_path($tmp); session_name('GNADMTEST'); session_start(); ob_start();   // Sitzung vor jeder Ausgabe (Ansicht der Zentrale); Ausgabe gepuffert
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$root = dirname(__DIR__, 2);
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$err = function (callable $f, int $code = 0, string $part = '') { try { $f(); return false; } catch (AdmError $e) { return ($code === 0 || $e->http === $code) && ($part === '' || mb_stripos($e->getMessage(), $part) !== false); } catch (Throwable $e) { return false; } };

// ---------- Migration 11, Einbindung ----------
$cols = fn($t) => db_columns($db, $t);
t(!array_diff(['pub_id', 'user_id', 'name', 'kind', 'scopes', 'pubkey', 'key_fp', 'expires', 'last_used', 'revoked'], $cols('admin_devices'))
    && !array_diff(['code_hash', 'device_id', 'expires', 'used'], $cols('admin_pair_codes')) && !array_diff(['device_id', 'nonce', 'ts'], $cols('admin_nonces'))
    && !array_diff(['k', 'win', 'n'], $cols('admin_api_rate')) && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 11, 'Migration 11: admin_devices, admin_pair_codes, admin_nonces, admin_api_rate (' . $engine . ')');
$adm = (string)file_get_contents($root . '/admin.php'); $nav = (string)file_get_contents($root . '/inc/admin/nav.php');
t(strpos($adm, 'ADMDEV_ADMIN_ACTIONS') !== false && strpos($adm, "adm_sweep('Rechte geändert')") !== false && strpos($adm, 'admin_admindev_view()') !== false
    && (bool)preg_match("/'system'.*'admindev'/", $nav), 'Zentrale: Bereich 📱 Admin-Geräte unter „System & Sicherheit“, Aktionen + Abgleich nach Rechte-Änderungen');
t(strpos((string)file_get_contents($root . '/inc/modules/bans.php'), "adm_revoke_user(\$uid, 'Bann')") !== false, 'bans.php: Bann sperrt Admin-Geräte sofort');
t(in_array('adminapi.php', SITENAV_SKIP, true) && strpos((string)file_get_contents($root . '/adminapi.php'), 'adm_handle(') !== false, 'adminapi.php: ohne Seiten-Menü, nur adm_handle');

// ---------- Konten ----------
$PW = 'Test-Passwort-123!';
$sfx = bin2hex(random_bytes(2));
$mkrole = function (array $perms) use ($db, $sfx) { $db->prepare('INSERT INTO roles (name, is_system) VALUES (?, 0)')->execute(['AD' . $sfx . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$owner = auth_create('own' . $sfx, $PW, 1, 'Besitzerin');
$rAll = $mkrole(['admin.access', 'system.manage', 'bans.manage', 'audit.view']);
$rRead = $mkrole(['admin.access']);
$rNone = $mkrole([]);
$super = auth_create('sup' . $sfx, $PW, $rAll);
$adm2 = auth_create('adm' . $sfx, $PW, $rAll);
$reader = auth_create('rd' . $sfx, $PW, $rRead);
$plain = auth_create('pl' . $sfx, $PW, $rNone);
$no2fa = auth_create('nf' . $sfx, $PW, $rRead);
foreach ([$owner, $super, $adm2, $reader, $plain] as $id) $db->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$id]);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n@sup$sfx\nown$sfx\n");
t(adm_owner_id() === $owner && adm_is_superuser(user_load($super)) && !adm_is_superuser(user_load($adm2)), 'RootAdmin aus der Server-Liste, Besitzerin erkannt');

// ---------- Ausstellen ----------
t($err(fn() => adm_issue(user_load($adm2), $reader, ['kind' => 'watch']), 403, 'RootAdmin'), 'Ausstellen: Admin ohne RootAdmin → 403');
t($err(fn() => adm_issue(user_load($super), $plain, []), 400, 'Admin-Recht'), 'Ausstellen: Konto ohne admin.access → abgelehnt');
t($err(fn() => adm_issue(user_load($super), $no2fa, []), 400, 'Zwei-Faktor'), 'Ausstellen: Konto ohne 2FA → abgelehnt');
t($err(fn() => adm_issue(user_load($super), $owner, []), 403, 'Besitzerin'), 'Ausstellen: RootAdmin für die Besitzerin → 403 (Besitzer-Schutz)');
$iw = adm_issue(user_load($super), $adm2, ['kind' => 'watch', 'name' => 'Uhr von adm', 'scopes' => ['read', 'panic', 'confirm', 'dangerous']]);
t((bool)preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $iw['shown']) && $iw['device']['kind'] === 'watch' && adm_scopes_parse($iw['device']['scopes']) === ['read', 'panic', 'confirm']
    && strpos($iw['uri'], 'gnadmin://pair?v=1&code=') === 0 && (int)$iw['pair_expires'] - time() <= 600, 'Uhr: Code 12 Zeichen, QR-Inhalt, „dangerous“ ohne ausdrückliche Uhren-Freigabe entfernt');
t((int)$one('SELECT COUNT(*) FROM admin_pair_codes WHERE code_hash = ?', [$iw['code']]) === 0 && (int)$one('SELECT COUNT(*) FROM admin_pair_codes WHERE code_hash = ?', [adm_code_hash($iw['code'])]) === 1, 'Code nur als Hash gespeichert');
$ip = adm_issue(user_load($super), $adm2, ['kind' => 'phone', 'name' => 'Handy adm']);
t(adm_scopes_parse($ip['device']['scopes']) === array_keys(ADM_SCOPES), 'Handy: Vorgabe = alle Freigaben (begrenzt durch die Rechte der Person)');
$iwd = adm_issue(user_load($super), $adm2, ['kind' => 'watch', 'scopes' => ['read', 'manage', 'dangerous'], 'watch_dangerous' => true]);
t(adm_scopes_parse($iwd['device']['scopes']) === ['read', 'manage', 'dangerous'], 'Uhr: „dangerous“ nur mit ausdrücklicher Freigabe des RootAdmins');
$io = adm_issue(null, $owner, ['kind' => 'phone']);
t($io['device']['created_name'] === 'root (Server)', 'root (Server) darf auch für die Besitzerin ausstellen');
t($one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Admin-App: Gerät ausgestellt'") >= 3, 'Ausstellen steht im Audit-Log');

// ---------- Schlüssel + Anmelden ----------
$mkkey = function () { $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $pem = openssl_pkey_get_details($k)['key'];
    return [$k, base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)))]; };
[$kW, $pubW] = $mkkey(); [$kP, $pubP] = $mkkey(); [$kD, $pubD] = $mkkey(); [$kO, $pubO] = $mkkey();
$rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$pubRsa = base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($rsa)['key'])));
$k384 = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
$pub384 = base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($k384)['key'])));
t(adm_pubkey_pem($pubW) !== null && adm_pubkey_pem($pubRsa) === null && adm_pubkey_pem($pub384) === null && adm_pubkey_pem('nicht base64!') === null, 'Schlüssel: nur ECDSA P-256 (SPKI) – RSA, P-384, Unsinn abgelehnt');

$api = function (string $method, string $a, $body = null, array $extraGet = [], array $o = []) {
    $get = ['v' => '1', 'a' => $a] + $extraGet;
    $raw = $body === null ? '' : (is_string($body) ? $body : json_encode($body));
    return adm_handle(['method' => $method, 'uri' => '/adminapi.php?' . http_build_query($get), 'body' => $raw, 'get' => $get, 'headers' => $o['headers'] ?? [], 'https' => $o['https'] ?? true]);
};
$pair = fn(string $code, string $pub, string $kind, string $name = 'Testgerät') => $api('POST', 'pair', ['code' => $code, 'pubkey' => $pub, 'device_name' => $name, 'kind' => $kind]);
[$c, $j] = $pair($iw['shown'], $pubW, 'phone');
t($c === 409, 'Anmelden: falsche Art (Code für Uhr, App meldet Handy) → 409');
[$c, $j] = $pair($iw['shown'], $pubRsa, 'watch');
t($c === 400 && isset($j['error']), 'Anmelden: RSA-Schlüssel → 400');
[$c, $j] = $pair(strtolower(str_replace('-', ' ', $iw['shown'])), $pubW, 'watch', 'Meine Uhr');
$devW = (string)($j['device_id'] ?? '');
t($c === 200 && preg_match('/^gnd_[0-9a-f]{24}$/', $devW) && $j['scopes'] === ['read', 'panic', 'confirm'] && $j['kind'] === 'watch' && $j['name'] === 'Uhr von adm' && $j['account'] === 'adm' . $sfx,
    'Anmelden: Code (auch klein/mit Leerzeichen) → Gerät, Freigaben, Name aus der Zentrale');
[$c, $j] = $pair($iw['shown'], $pubD, 'watch');
t($c === 403 && strpos(json_encode($j), 'device_id') === false, 'Einmal-Code: zweites Einlösen → 403');
[$c, $j] = $pair($ip['shown'], $pubW, 'phone');
t($c === 409, 'Gleicher Schlüssel zweimal → abgelehnt (Code bleibt gültig)');
[$c, $j] = $pair($ip['shown'], $pubP, 'phone'); $devP = (string)($j['device_id'] ?? '');
t($c === 200 && $devP !== '' && $devP !== $devW, 'Handy angemeldet');
$GLOBALS['__adm_now'] = time() + ADM_PAIR_TTL + 1;
[$c, $j] = $pair($iwd['shown'], $pubD, 'watch');
unset($GLOBALS['__adm_now']);
t($c === 403, 'Einmal-Code nach 10 Minuten abgelaufen → 403');
[$c] = $pair($io['shown'], $pubO, 'phone'); $devO = adm_device_by_pub((string)$io['device']['pub_id']);
t($c === 200 && (int)$devO['paired'] > 0, 'Gerät der Besitzerin angemeldet');

// ---------- Signatur ----------
$signed = function (string $dev, $key, string $method, string $a, $body = null, array $get = [], array $o = []) {
    $get = ['v' => '1', 'a' => $a] + $get;
    $uri = '/adminapi.php?' . http_build_query($get);
    $raw = $body === null ? '' : json_encode($body);
    $ts = (string)($o['ts'] ?? time()); $nonce = $o['nonce'] ?? bin2hex(random_bytes(16));
    openssl_sign(adm_sig_text($o['sign_method'] ?? $method, $o['sign_uri'] ?? $uri, $ts, $nonce, $o['sign_body'] ?? $raw), $sig, $key, OPENSSL_ALGO_SHA256);
    $h = ['X-GN-Device' => $dev, 'X-GN-Ts' => $ts, 'X-GN-Nonce' => $nonce, 'X-GN-Sig' => base64_encode($sig)];
    return adm_handle(['method' => $method, 'uri' => $uri, 'body' => $raw, 'get' => $get, 'headers' => $h, 'https' => $o['https'] ?? true]);
};
[$c, $j] = $signed($devW, $kW, 'GET', 'overview');
t($c === 200 && array_key_exists('panic', $j) && array_key_exists('maintenance', $j) && isset($j['open']), 'Signatur gültig → Übersicht');
t(adm_sig_text('get', '/x?a=1', '1', 'ab', '') === "gn-admin-v1\nGET\n/x?a=1\n1\nab\ne3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855", 'Signatur-Text: Präfix, Methode groß, Pfad, ts, nonce, SHA-256 des Inhalts');
[$c] = $signed($devW, $kP, 'GET', 'overview');
t($c === 401, 'Signatur mit fremdem Schlüssel → 401');
[$c] = $signed($devW, $kW, 'GET', 'overview', null, [], ['sign_uri' => '/adminapi.php?v=1&a=logs']);
t($c === 401, 'Signatur über anderen Pfad → 401');
[$c] = $signed($devP, $kP, 'POST', 'maintenance', ['on' => true], [], ['sign_body' => json_encode(['on' => false])]);
t($c === 401 && setting('maintenance', '0') === '0', 'Inhalt verändert → 401, nichts geschaltet');
$nonce = bin2hex(random_bytes(16));
[$c1] = $signed($devW, $kW, 'GET', 'overview', null, [], ['nonce' => $nonce]);
[$c2] = $signed($devW, $kW, 'GET', 'overview', null, [], ['nonce' => $nonce]);
t($c1 === 200 && $c2 === 401, 'Wiederholung (gleicher Zufallswert) → 401');
[$c, $j] = $signed($devW, $kW, 'GET', 'overview', null, [], ['ts' => time() - 121]);
t($c === 401 && strpos($j['error'], 'Uhrzeit') !== false, 'Uhrzeit 121 s daneben → 401 mit Hinweis');
[$c] = $signed($devW, $kW, 'GET', 'overview', null, [], ['ts' => time() + 110]);
t($c === 200, 'Uhrzeit 110 s daneben → noch ok');
[$c] = $signed($devW, $kW, 'GET', 'overview', null, [], ['nonce' => 'kurz']);
t($c === 401, 'Zufallswert nicht 32 hex → 401');
[$c, $j] = $signed('gnd_' . str_repeat('0', 24), $kW, 'GET', 'overview');
t($c === 401 && $j['error'] === 'Nicht angemeldet oder Signatur ungültig.', 'Unbekanntes Gerät → 401 (gleiche Meldung)');
[$c] = $signed($devW, $kW, 'GET', 'overview', null, [], ['https' => false]);
t($c === 403, 'Ohne HTTPS → 403');
[$c] = adm_handle(['method' => 'GET', 'uri' => '/adminapi.php?a=overview', 'get' => ['a' => 'overview'], 'https' => true]);
t($c === 400, 'Ohne v=1 → 400');
[$c] = $signed($devW, $kW, 'POST', 'overview', []);
t($c === 405, 'Falsche Methode → 405');
[$c] = $signed($devW, $kW, 'GET', 'gibtsnicht');
t($c === 404, 'Unbekannter Endpunkt → 404');
t((int)adm_device_by_pub($devW)['last_used'] > 0, 'zuletzt benutzt wird gemerkt');

// ---------- Freigabe UND Recht ----------
[$c, $j] = $signed($devW, $kW, 'POST', 'ban', ['who' => 'pl' . $sfx, 'reason' => 'Spam im Chat', 'kind' => 'perm']);
t($c === 403 && strpos($j['error'], 'Freigabe') !== false && !ban_user_banned($plain), 'Uhr ohne „dangerous“: Bann → 403 (Freigabe), nichts passiert');
[$c, $j] = $signed($devW, $kW, 'POST', 'maintenance', ['on' => true]);
t($c === 403 && setting('maintenance', '0') === '0', 'Uhr ohne „manage“: Wartungsmodus → 403');
[$c, $j] = $signed($devW, $kW, 'POST', 'panic', ['on' => true]);
t($c === 200 && $j['panic'] === true && setting('discord_nsfw_off', '') === '1', 'Panik über die Uhr (Freigabe „panic“ reicht) → 18+-Not-Aus an');
t((int)$one("SELECT COUNT(*) FROM admin_audit WHERE action LIKE '%18+: Panik – 18+ überall aus%' AND detail LIKE ?", ['%über Admin-App (Gerät „Uhr von adm“ #' . (int)adm_device_by_pub($devW)['id'] . ')%']) === 1, 'Audit-Log: „über Admin-App (Gerät …)“ beim Panik-Schalter');
[$c, $j] = $signed($devW, $kW, 'POST', 'panic', ['on' => false]);
t($c === 403 && setting('discord_nsfw_off', '') === '1', 'Panik aus nur mit discord.manage + Verified 18+ → 403, bleibt an');
[$c, $j] = $signed($devW, $kW, 'POST', 'panic', ['on' => 'ja']);
t($c === 400, 'Panik: „on“ muss true/false sein');
[$c, $j] = $signed($devP, $kP, 'POST', 'backup_run', []);
t($c === 403 && strpos($j['error'], 'RootAdmin') !== false && !glob(SV_DIR . '/requests/*.json'), 'Backup über Handy eines Nicht-RootAdmins → 403');
[$c, $j] = $signed($devP, $kP, 'POST', 'maintenance', ['on' => true]);
t($c === 200 && setting('maintenance', '0') === '1', 'Handy (manage + system.manage): Wartungsmodus an');
[$c] = $signed($devP, $kP, 'POST', 'maintenance', ['on' => false]);
t($c === 200 && setting('maintenance', '0') === '0', 'Wartungsmodus aus');
// Person ohne Recht, Gerät mit allen Freigaben
$ir = adm_issue(user_load($super), $reader, ['kind' => 'phone']); [$kR, $pubR] = $mkkey();
[, $j] = $pair($ir['shown'], $pubR, 'phone'); $devR = (string)$j['device_id'];
[$c, $j] = $signed($devR, $kR, 'GET', 'bans');
t($c === 403 && strpos($j['error'], 'bans.manage') !== false, 'Handy mit allen Freigaben, Person ohne bans.manage → 403 (nie mehr als die Person)');
[$c, $j] = $signed($devR, $kR, 'GET', 'logs');
t($c === 403, 'Logs ohne audit.view → 403');
[$c, $j] = $signed($devR, $kR, 'GET', 'devices');
t($c === 200 && count($j['devices']) === 1 && $j['devices'][0]['current'] === true && empty($j['all']), 'Geräte: nur eigene');

// ---------- Bann über die App ----------
[$c, $j] = $signed($devP, $kP, 'POST', 'ban', ['who' => 'pl' . $sfx, 'reason' => 'Spam im Chat', 'kind' => 'temp', 'preset' => '24h', 'category' => 'spam']);
$bid = (int)($j['ban_id'] ?? 0);
t($c === 200 && $bid > 0 && ban_user_banned($plain), 'Handy: zeitliche Sperre gesetzt (bans.php)');
t((int)$one("SELECT COUNT(*) FROM admin_audit WHERE area = 'bann' AND detail LIKE ?", ['%über Admin-App (Gerät „Handy adm“%']) >= 1, 'Bann im Audit-Log mit Gerät');
[$c, $j] = $signed($devP, $kP, 'POST', 'ban_extend', ['ban' => $bid, 'preset' => '7d']);
t($c === 200 && strpos($j['message'], 'verlängert') !== false, 'Sperre verlängert');
[$c, $j] = $signed($devP, $kP, 'POST', 'ban_extend', ['ban' => $bid]);
t($c === 400, 'Verlängern ohne Angabe → 400');
[$c, $j] = $signed($devP, $kP, 'GET', 'bans');
t($c === 200 && $j['bans'][0]['id'] === $bid && !array_key_exists('note', $j['bans'][0]) && $j['bans'][0]['links'][0]['label'] === '@pl' . $sfx, 'Bann-Liste: ohne interne Notizen, Konten als @Name');
[$c, $j] = $signed($devP, $kP, 'POST', 'ban', ['who' => 'own' . $sfx, 'reason' => 'Test Besitzerin', 'kind' => 'perm']);
t($c === 400 && strpos($j['error'], 'Besitzerin') !== false, 'Besitzerin kann auch über die App nicht gebannt werden');
[$c, $j] = $signed($devP, $kP, 'POST', 'unban', ['ban' => $bid, 'why' => 'Irrtum']);
t($c === 200 && !ban_user_banned($plain), 'Bann aufgehoben');
t((int)$one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Admin-App: Aktion abgelehnt'") >= 3, 'abgelehnte Aktionen stehen im Audit-Log');

// ---------- RootAdmin: Server-Aufträge ----------
$is = adm_issue(user_load($super), $super, ['kind' => 'phone']); [$kS, $pubS] = $mkkey();
[, $j] = $pair($is['shown'], $pubS, 'phone'); $devS = (string)$j['device_id'];
[$c, $j] = $signed($devS, $kS, 'POST', 'backup_run', []);
$req = array_map(fn($f) => json_decode((string)file_get_contents($f), true), glob(SV_DIR . '/requests/*.json'));
t($c === 200 && count($req) === 1 && $req[0]['action'] === 'backup' && $req[0]['by'] === 'sup' . $sfx, 'RootAdmin: Backup-Auftrag für den Agent (by = Person)');
[$c, $j] = $signed($devS, $kS, 'POST', 'firewall_open', ['ports' => '25565', 'proto' => 'tcp', 'comment' => 'Minecraft']);
$req = array_values(array_filter(array_map(fn($f) => json_decode((string)file_get_contents($f), true), glob(SV_DIR . '/requests/*.json')), fn($r) => $r['action'] === 'fw_open'));
t($c === 200 && count($req) === 1 && $req[0]['arg'] === '25565/tcp - Minecraft', 'Firewall öffnen → Auftrag fw_open');
[$c, $j] = $signed($devS, $kS, 'POST', 'firewall_open', ['ports' => '22', 'proto' => 'tcp']);
t($c === 400 && strpos($j['error'], 'geschützt') !== false, 'Geschützter Port (SSH) → 400');
[$c, $j] = $signed($devS, $kS, 'POST', 'firewall_close', ['port' => '443', 'proto' => 'tcp']);
t($c === 400, 'Geschützten Port schließen → 400');
[$c, $j] = $signed($devS, $kS, 'POST', 'firewall_close', ['port' => '25565', 'proto' => 'tcp']);
t($c === 200, 'Firewall schließen → Auftrag');
set_setting('server_stepup', '1');
[$c, $j] = $signed($devS, $kS, 'POST', 'firewall_close', ['port' => '25566', 'proto' => 'tcp']);
set_setting('server_stepup', '0');
t($c === 400 && strpos($j['error'], 'Zentrale') !== false, 'Zusatz-Bestätigung an → Firewall nur in der Zentrale');
[$c, $j] = $signed($devS, $kS, 'GET', 'devices', null, ['all' => '1']);
t($c === 200 && $j['all'] === true && count($j['devices']) >= 6, 'RootAdmin: alle Geräte');

// ---------- Geräte sperren ----------
[$c, $j] = $signed($devR, $kR, 'POST', 'device_revoke', ['device' => $devP]);
t($c === 403 && adm_device_state(adm_device_by_pub($devP)) === 'aktiv', 'Fremdes Gerät sperren ohne RootAdmin → 403');
[$c, $j] = $signed($devS, $kS, 'POST', 'device_revoke', ['device' => (string)$io['device']['pub_id']]);
t($c === 403 && strpos($j['error'], 'Besitzerin') !== false, 'Gerät der Besitzerin sperrt nur sie selbst');
t($err(fn() => adm_revoke(user_load($adm2), $devS), 403), 'adm_revoke: fremdes Gerät ohne RootAdmin → 403');

// ---------- Widerruf bei Bann ----------
[$c, $j] = $signed($devS, $kS, 'POST', 'ban', ['who' => 'adm' . $sfx, 'reason' => 'Test: Admin gebannt', 'kind' => 'perm']);
$bid2 = (int)($j['ban_id'] ?? 0);
t($c === 200 && adm_device_state(adm_device_by_pub($devW)) === 'gesperrt' && adm_device_state(adm_device_by_pub($devP)) === 'gesperrt'
    && adm_device_by_pub($devW)['revoke_reason'] === 'Bann', 'Bann der Person → alle ihre Geräte sofort gesperrt');
[$c] = $signed($devW, $kW, 'POST', 'panic', ['on' => true]);
t($c === 401, 'Gesperrte Uhr → 401');
t(adm_device_state(adm_device_by_pub($iwd['device']['pub_id'])) === 'gesperrt', 'auch nie angemeldete Geräte der Person gesperrt (Code wertlos)');
ban_lift(user_load($super), $bid2, 'Test beendet');
[$c] = $signed($devW, $kW, 'GET', 'overview');
t($c === 401, 'Aufheben des Banns entsperrt Geräte NICHT (neu ausstellen)');

// ---------- Widerruf bei Rechte-Entzug ----------
$db->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission = 'admin.access'")->execute([$rRead]);
[$c] = $signed($devR, $kR, 'GET', 'devices');
t($c === 401 && adm_device_by_pub($devR)['revoke_reason'] === 'Admin-Recht entzogen', 'Admin-Recht entzogen → nächster Aufruf 401, Gerät gesperrt');
$db->prepare("INSERT INTO role_permissions (role_id, permission) VALUES (?, 'admin.access')")->execute([$rRead]);
$ir2 = adm_issue(user_load($super), $reader, ['kind' => 'watch']); [$kR2, $pubR2] = $mkkey(); $pair($ir2['shown'], $pubR2, 'watch');
$db->prepare("UPDATE users SET role_id = ? WHERE id = ?")->execute([$rNone, $reader]);
t(adm_sweep('Test') >= 1 && adm_device_state(adm_device_by_pub((string)$ir2['device']['pub_id'])) === 'gesperrt', 'Rolle geändert → Abgleich (adm_sweep) sperrt die Geräte');

// ---------- 18+ nie nach außen ----------
log_event('nsfw', '🔞 Galerie geheimesbild geöffnet', ['actor' => 'x', 'detail' => 'geheimesbild', 'level' => 'warn']);
log_event('system', 'NSFW-Schalter geheimesdetail', ['actor' => 'x', 'detail' => 'geheimesdetail']);
log_admin('nsfw', '🔞 Freigabe geheimesaudit', ['actor' => 'x', 'detail' => 'geheimesaudit']);
[$c, $j] = $signed($devS, $kS, 'GET', 'logs', null, ['stream' => 'event', 'limit' => '100']);
$js = json_encode($j, JSON_UNESCAPED_UNICODE);
t($c === 200 && strpos($js, 'geheimes') === false && substr_count($js, '🔞 ***') >= 2, 'Ereignis-Log: 🔞 nur als „🔞 ***“, kein Inhalt');
[$c, $j] = $signed($devS, $kS, 'GET', 'logs', null, ['stream' => 'audit', 'area' => 'nsfw']);
$js = json_encode($j, JSON_UNESCAPED_UNICODE);
t($c === 200 && count($j['entries']) >= 1 && strpos($js, 'geheimesaudit') === false && $j['entries'][0]['action'] === '🔞 ***', 'Audit-Log, Bereich 18+: nur „🔞 ***“');
[$c, $j] = $signed($devS, $kS, 'GET', 'overview');
t($c === 200 && strpos(json_encode($j, JSON_UNESCAPED_UNICODE), 'geheimes') === false && isset($j['recent_audit']), 'Übersicht: letzte Audit-Einträge ohne 18+-Inhalt');
[$c, $j] = $signed($devS, $kS, 'POST', 'ban', ['who' => 'nf' . $sfx, 'reason' => 'Verstoß im 18+-Bereich geheimesbann', 'kind' => 'perm']);
[, $j] = $signed($devS, $kS, 'GET', 'bans');
t(strpos(json_encode($j, JSON_UNESCAPED_UNICODE), 'geheimesbann') === false && $j['bans'][0]['reason'] === '🔞 ***', 'Bann-Liste: 18+-Grund nur „🔞 ***“');
[$c, $j] = $signed($devS, $kS, 'GET', 'logs', null, ['level' => 'warn', 'limit' => '100']);
t($c === 200 && !array_filter($j['entries'], fn($e) => $e['level'] === 'info'), 'Logs: Stufe = Mindest-Stufe');
$since = time() + 5;
[, $j] = $signed($devS, $kS, 'GET', 'logs', null, ['since' => (string)$since]);
t($j['entries'] === [], 'Logs: since filtert');

// ---------- Übersicht mit Agent-Status ----------
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time() - 30, 'host' => 'gn', 'cpus' => 4, 'load' => [2.0, 1.0, 0.5], 'mem' => ['total' => 8000, 'avail' => 2000],
    'disks' => [['mount' => '/', 'labels' => ['System'], 'total' => 1000, 'used' => 250, 'free' => 750]], 'net' => ['rx' => 100, 'tx' => 50, 'rx_bps' => 10, 'tx_bps' => 5],
    'services' => [['name' => 'nginx', 'active' => true], ['name' => 'mariadb', 'active' => false]],
    'backups' => [['name' => 'ghostnode-2026-12-04.tar', 'size' => 123, 'time' => time() - 3600]],
    'cloud' => ['configured' => true, 'targets' => [['name' => 'box', 'type' => 'sftp', 'enabled' => true, 'last' => ['rc' => 0, 'time' => time() - 3000], 'ok_time' => time() - 3000]]]]));
[$c, $j] = $signed($devS, $kS, 'GET', 'overview');
t($c === 200 && $j['server']['cpu']['pct'] === 50.0 && $j['server']['ram']['pct'] === 75.0 && $j['server']['disk'][0]['pct'] === 25.0 && $j['server']['net']['rx_bps'] === 10
    && $j['server']['services'][1]['active'] === false && count($j['backups']) === 2 && $j['backups'][1]['name'] === 'box' && $j['backups'][1]['ok'] === true, 'Übersicht: CPU/RAM/Platte/Netz, Dienste, letztes Backup je Ziel');
t(isset($j['bans']['active']) && $j['superuser'] === true, 'Übersicht: Banne mit Aufmerksamkeit, RootAdmin-Kennzeichen');
[$c, $j] = $signed((string)$io['device']['pub_id'], $kO, 'GET', 'overview');
t($c === 200 && is_array($j['open']) && isset($j['server'], $j['bans'], $j['recent_audit']), 'Übersicht der Besitzerin (alle Rechte, alle Meldungs-Quellen geladen)');

// ---------- Grenzen gegen Missbrauch ----------
$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
$codes = [];
for ($i = 0; $i < 12; $i++) { [$c] = $pair('AAAA-BBBB-CCCC', $pubD, 'phone'); $codes[] = $c; }
t($codes[0] === 403 && end($codes) === 429, 'Viele falsche Einmal-Codes von einer IP → 429');
$_SERVER['REMOTE_ADDR'] = '198.51.100.10';
for ($i = 0; $i < 22; $i++) { [$c] = $signed($devS, $kP, 'GET', 'overview'); }
[$c] = $signed($devS, $kS, 'GET', 'overview');
t($c === 429, 'Viele ungültige Signaturen von einer IP → danach 429, auch mit gültiger');
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';

// ---------- Zentrale (Bereich) ----------
$tab = (string)file_get_contents($root . '/inc/admin/admindev_tab.php');
t(strpos($tab, 'if (!adm_is_superuser($me))') !== false && strpos($tab, 'sv_stepup($me') !== false && strpos($tab, 'data-qr=') !== false && strpos($tab, 'sz-') !== false,
    'Bereich: ausstellen nur RootAdmins mit erneuter 2FA, QR über qr.js, 4er-Raster');
$render = function (int $uid) { auth_start_session(user_load($uid)); current_user(true); ob_start(); try { admin_admindev_view(); } catch (Throwable $e) { echo 'EXC ' . $e->getMessage(); } return (string)ob_get_clean(); };
$hS = $render($super); $hA = $render($adm2);
t(strpos($hS, 'Gerät hinzufügen') !== false && strpos($hS, 'Alle Admin-Geräte') !== false && strpos($hS, 'name="password"') === false && strpos($hS, 'EXC') === false, 'Ansicht RootAdmin: ausstellen (ohne erneute Passwort-/2FA-Abfrage, 2026-12-19) + alle Geräte');
t(strpos($hA, 'Gerät hinzufügen') === false && strpos($hA, 'Meine Admin-Geräte') !== false && strpos($hA, 'nur RootAdmins') !== false && strpos($hA, 'EXC') === false, 'Ansicht Admin: nur eigene Geräte, kein Ausstellen');
auth_start_session(user_load($adm2)); current_user(true);
t((function () use ($reader) { try { admin_admindev_post('adm_issue', ['who' => '#' . $reader]); return false; } catch (InvalidArgumentException $e) { return strpos($e->getMessage(), 'RootAdmin') !== false; } })(), 'Zentrale: Ausstellen als Nicht-RootAdmin abgelehnt');
auth_start_session(user_load($super)); current_user(true); test_2fa_off();
t((function () use ($owner) { try { admin_admindev_post('adm_issue', ['who' => '#' . $owner, 'password' => 'falsch', 'code' => '000000']); return false; } catch (InvalidArgumentException $e) { return true; } })()
    && !isset($_SESSION['adm_new']), 'Zentrale: Ausstellen ohne gültige 2FA-Bestätigung abgelehnt');
t(count(adm_devices($super)) === 1 && count(adm_devices(0)) >= 7, 'Geräte-Listen: eigene / alle');

@array_map('unlink', glob(SV_DIR . '/requests/*') ?: []);
echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
