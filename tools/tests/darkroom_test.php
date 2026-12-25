<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für das 🔞 Darkroom-Tor (inc/modules/darkroom.php, darkroom-gate.php, tools/darkroom-tor.php, tools/darkroom-oidc.php):
 * Recht darkroom.access (nur die Besitzerin vergibt, nie über „Verified 18+“), Entscheidungs-Matrix (nicht angemeldet, ohne Recht, ohne
 * Verified 18+, Not-Aus, Wartung, Ein-Klick-Privat, gesperrt, gebannt, abgelaufen, Vorschau → nein; alles erfüllt → ja; Admins ohne
 * Verified 18+ → nein), Rücksprung-Prüfung (kein offener Redirect), Einlass-Ticket (einmalig, ≤ 60 s, Host, Signatur, Schlüssel),
 * Tor-Sitzung (Cookie-Flags, Leerlauf, Höchstdauer, Not-Aus sofort, Neu-Prüfung schneidet Recht/18+/Bann/Abmelden ab), fail closed ohne
 * oder mit unsicherer Einstellung, OIDC-App „darkroom“ + Listen für den Abgleich. Nur Testdaten – kein echtes Pixelfed, keine echten Konten.
 *   php tools/tests/darkroom_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/darkroom_test.php (MySQL/MariaDB-Testdatenbank)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndr-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);   // Stand des Root-Agents (Freigabe-Geräte) nur im Wegwerf-Ordner
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');   // 👑 RootAdmin-Liste (Wegwerf-Datei; fehlt zuerst = niemand)
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/darkroom-gate.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/oidc.php';
require_once $root . '/inc/modules/darkroom.php';
require_once $root . '/inc/core/accounts.php';
test_2fa_boot($tmp);

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('oidc_require_2fa', '0');
if (db_is_mysql()) {
    foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} }
    set_setting('darkroom_oidc_client', '');
}

// ---------- Einstellung (Schlüssel nur in der Datei, 0640) ----------
$KEY = str_repeat('Ab3', 22);   // 66 Zeichen, nur Testwert
$conf = $tmp . '/darkroom-tor.env';
$writeConf = function (string $body, int $mode = 0640) use ($conf) { file_put_contents($conf, $body); chmod($conf, $mode); dr_conf(true); };
putenv('GN_DARKROOM_CONF=' . $conf);
$good = "DR_HOST='darkroom.site.test'\nDR_SITE='https://site.test'\nDR_KEY='$KEY'\n";
$writeConf($good);
$C = dr_conf(true);
t($C !== null && $C['host'] === 'darkroom.site.test' && $C['site'] === 'https://site.test' && $C['key'] === $KEY, 'Einstellung gelesen (' . $engine . ')');
$writeConf($good, 0644); t(dr_conf() === null, 'fail closed: Schlüssel-Datei für Andere lesbar → Tor geschlossen');
$writeConf("DR_HOST='darkroom.site.test'\nDR_SITE='https://site.test'\nDR_KEY='kurz'\n"); t(dr_conf() === null, 'fail closed: zu kurzer Schlüssel → Tor geschlossen');
$writeConf("DR_HOST='darkroom.site.test'\nDR_SITE='http://site.test'\nDR_KEY='$KEY'\n"); t(dr_conf() === null, 'fail closed: Webseite ohne https → Tor geschlossen');
$writeConf("DR_HOST='site.test'\nDR_SITE='https://site.test'\nDR_KEY='$KEY'\n"); t(dr_conf() === null, 'fail closed: Darkroom-Host = Webseite → abgelehnt');
unlink($conf); dr_conf(true);
[$code] = dr_tor('pruefen', ['HTTP_HOST' => 'darkroom.site.test'], [], []);
t($code === 503 && dr_conf() === null, 'fail closed: ohne Einstellung lässt das Tor niemanden durch (503)');
$writeConf($good);

// ---------- Recht darkroom.access ----------
t(isset(PERMISSIONS['darkroom.access']) && isset(ROLE_PERM_TITLES['darkroom.access']) && in_array('darkroom.access', ROLE_NSFW_PERMS, true) && in_array('darkroom.access', ROLE_OWNER_GRANT_PERMS, true),
    'Recht darkroom.access: mit Kurztitel, 18+-Recht (nie über „Verified 18+“), nur die Besitzerin vergibt es');
t(str_contains(PERMISSIONS['darkroom.access'][0], 'Verified 18+') && str_contains(PERMISSIONS['darkroom.access'][0], 'reicht nie'), 'Beschreibung: Recht allein reicht nie, Verified 18+ nötig');
// Test-Rollen (DrT…) früherer Läufe auf derselben MySQL-Testdatenbank zählen nicht
t((int)$db->query("SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE rp.permission = 'darkroom.access' AND r.name NOT LIKE 'DrT%'")->fetchColumn() === 0, 'konservativ: keine Rolle bekommt darkroom.access von selbst');

$OWN = auth_create('drown' . $tag, 'Test-Passwort-123!', 1, 'Besitzerin');
$owner = roles_owner_id();
$ADM = auth_create('dradm' . $tag, 'Test-Passwort-123!', 1, 'Admin');
$mkrole = function (array $perms) use ($db) { static $i = 0; $i++; $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['DrT' . $i . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$uOwn = user_load($owner); $uAdm = user_load($ADM);
t($owner > 0 && $owner !== $ADM && roles_is_owner($uOwn) && !roles_is_owner($uAdm), 'Testaufbau: Besitzerin + weiteres Admin-Konto');
$RT = $mkrole(['media.browse']);
t(throws(fn() => roles_set_perms($uAdm, $RT, ['media.browse', 'darkroom.access']), '/nur die Besitzerin/') && !in_array('darkroom.access', role_permissions($RT), true),
    'Admin (nicht Besitzerin) kann darkroom.access keiner Rolle geben');
roles_set_perms($uOwn, $RT, ['media.browse', 'darkroom.access']);
t(in_array('darkroom.access', role_permissions($RT), true), 'Besitzerin vergibt darkroom.access');
$dup = roles_duplicate($uAdm, $RT);
t(!in_array('darkroom.access', role_permissions($dup), true) && in_array('media.browse', role_permissions($dup), true), '„Rolle kopieren“ durch Admin übernimmt darkroom.access nicht');
roles_set_perms($uAdm, $RT, ['media.browse']);
t(!in_array('darkroom.access', role_permissions($RT), true), 'Entziehen darf auch ein Admin (macht den Zugang nur enger)');
$v18 = role_by_slug('verified18');
if ($v18) t(throws(fn() => roles_set_perms($uOwn, (int)$v18['id'], ['darkroom.access'])), 'Rolle „Verified 18+“ kann darkroom.access nie geben – auch nicht durch die Besitzerin');

// ---------- Konten ----------
$R = $mkrole(['darkroom.access']);
$RX = $mkrole(['media.browse']);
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
$A = auth_create('dra' . $tag, 'Test-Passwort-123!', $R, 'Anna');   $vaA = $mkv($A);
$N = auth_create('drn' . $tag, 'Test-Passwort-123!', $R, 'Nora');   // Recht, aber kein Verified 18+
$X = auth_create('drx' . $tag, 'Test-Passwort-123!', $RX, 'Xaver'); $mkv($X);   // Verified 18+, aber kein Recht
$B = auth_create('drb' . $tag, 'Test-Passwort-123!', $R, 'Bea');    $mkv($B);
$I = auth_create('dri' . $tag, 'Test-Passwort-123!', $R, 'Ida');    $mkv($I);
$E = auth_create('dre' . $tag, 'Test-Passwort-123!', $R, 'Emil');   $mkv($E);
$TOTP = 'JBSWY3DPEHPK3PXP';   // nur Testwert
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $A]);   // Darkroom: Zwei-Faktor ist immer Pflicht
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$I]);
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 3600), $E]);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$B, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$B, time()]);
$nsfw = fn(bool $on) => nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = ? WHERE vrc_id = ?')->execute([$on ? 1 : 0, $vaA]);

// ---------- Entscheidungs-Matrix ----------
$why = fn(int $id, bool $sync = false) => dr_deny_reason(user_load($id), $sync);
t($why($A) === '', 'alles erfüllt (Recht + Verified 18+ + NSFW an, kein Not-Aus) → Zugang');
t(dr_deny_reason(null) === 'login', 'nicht angemeldet → nein');
t($why($N) === 'alter', 'Recht ohne Verified 18+ → nein');
t($why($X) === 'recht', 'Verified 18+ ohne Recht → nein');
t($why($B) === 'gebannt', 'gebannt → nein');
t($why($I) === 'gesperrt', 'gesperrt (inaktiv) → nein');
t($why($E) === 'abgelaufen', 'abgelaufen → nein');
t($why($ADM) === 'recht' && $why($owner) === 'recht', 'Systemrolle (Admin, auch die Besitzerin) gibt darkroom.access nie von selbst → nein');
// Prüfer 2026-12-12: Systemrollen hatten „alle Rechte“ inkl. darkroom.access – jede/r Admin mit Verified 18+ kam ohne die Besitzerin hinein
$mkv($ADM); $mkv($owner);
t(!in_array('darkroom.access', user_load($ADM)['permissions'], true) && !in_array('darkroom.access', role_permissions(1, true), true) && !in_array('darkroom.access', roles_user_permissions($ADM), true),
    'Admin (Systemrolle) hat darkroom.access nicht – auch nicht über role_permissions/roles_user_permissions');
t($why($ADM) === 'recht', 'Admin MIT Verified 18+ ohne Darkroom-Rolle der Besitzerin → nein');
t(throws(fn() => roles_assign(user_load($ADM), $ADM, $R), '/nur die Besitzerin/') && $why($ADM) === 'recht', 'Admin kann sich die Darkroom-Rolle der Besitzerin nicht selbst geben');
t(throws(fn() => roles_assign(user_load($ADM), $X, $R), '/nur die Besitzerin/') && $why($X) === 'recht', 'Admin kann die Darkroom-Rolle keinem anderen Konto geben');
t(roles_assign_why(user_load($ADM), ['id' => 0, 'username' => ''], role_row($R)) !== '', 'Admin: keine neuen Konten/Einladungen mit der Darkroom-Rolle');
// Einladung eines Admins mit einer Rolle, der die Besitzerin ERST SPÄTER darkroom.access gibt → gilt nicht mehr; Einladung der Besitzerin schon
$RI = $mkrole(['media.browse']);
$invAdm = invite_new($RI, 5, 7, '', (string)$uAdm['username']); $invOwn = invite_new($RI, 5, 7, '', (string)$uOwn['username']);
$invOk = invite_find($invAdm) !== null && invite_find($invOwn) !== null;
roles_set_perms($uOwn, $RI, ['media.browse', 'darkroom.access']);
t($invOk && invite_find($invAdm) === null && invite_find($invOwn) !== null, 'Einladung eines Admins: Rolle bekommt später darkroom.access → Einladung ungültig (nur Einladungen der Besitzerin gelten)');
roles_assign(user_load($owner), $owner, $R);
t($why($owner) === '' && in_array('darkroom.access', user_load($owner)['permissions'], true), 'Besitzerin gibt sich die Darkroom-Rolle → Zugang (mit Verified 18+)');
roles_remove(user_load($owner), $owner, $R);
set_setting('reg_role', (string)$R); t(acc_reg_role() === null, 'Registrierung: Standardrolle mit darkroom.access gilt nie (neue Konten nie automatisch im Darkroom)'); set_setting('reg_role', '0');
$ddup = $mkrole(['media.browse']); [, $skipped] = roles_copy_perms($uAdm, $ddup, 1);
t(!in_array('darkroom.access', role_permissions($ddup), true), '„Rechte kopieren von Admin“ übernimmt darkroom.access nicht');
$nsfw(false); t($why($A) === 'alter', 'NSFW-Schalter aus → nein'); $nsfw(true);
set_setting('nx_priv_' . strtolower($vaA), json_encode(['on' => true])); t($why($A) === 'alter', 'Ein-Klick-Privat an → nein'); set_setting('nx_priv_' . strtolower($vaA), '');
set_setting('discord_nsfw_off', '1'); t($why($A) === 'panik' && $why($A, true) === '', 'Not-Aus → nein (der Abgleich ignoriert ihn: die Wache sperrt die ganze Instanz)'); set_setting('discord_nsfw_off', '');
set_setting('maintenance', '1'); t($why($A) === 'wartung' && $why($A, true) === '', 'Wartung der Webseite → nein'); set_setting('maintenance', '0');
$pv = user_load($A); $pv['preview'] = 1; t(dr_deny_reason($pv) === 'vorschau', '„Ansicht als Rolle“ → nein');
$all = true; foreach (['login', 'recht', 'alter', 'panik', 'wartung', 'gesperrt', 'gebannt', 'abgelaufen', 'sicherheit', 'aus', 'fehler'] as $k) if (dr_reason_text($k) === 'Kein Zugang.') $all = false;
t($all, 'jeder Grund hat eine deutsche Erklärung');

// ---------- 👑 RootAdmin: immer alle Rechte (Besitzerin, 2026-12-13) – das Tor prüft trotzdem jede Person ----------
$suList = fn(array $names) => file_put_contents(SV_SUPERUSERS_FILE, "# Liste (Test)\n" . implode("\n", $names) . "\n");
$SU = auth_create('drsu' . $tag, 'Test-Passwort-123!', $RX, 'Sue');   $mkv($SU);   // normale Rolle, Verified 18+ mit NSFW an
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $SU]);
$SN = auth_create('drsn' . $tag, 'Test-Passwort-123!', $RX, 'Sven');   // RootAdmin ohne Verified 18+
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $SN]);
$SA = auth_create('drsa' . $tag, 'Test-Passwort-123!', 1, 'Sam');      // RootAdmin mit Admin-Systemrolle (wie im Betrieb)
$allPerms = array_values(array_diff(array_keys(PERMISSIONS), ROLE_OWNER_TOGGLE_PERMS, ROLE_GREY_PERMS));   // 💬 chat.create: nie automatisch über RootAdmin (Besitzerin 2026-12-14)
$hasAll = fn(array $p) => !array_diff($allPerms, $p);
t(!file_exists(SV_SUPERUSERS_FILE) && !roles_is_superuser(user_load($SU)) && $why($SU) === 'recht', 'ohne RootAdmin-Liste: kein RootAdmin, kein Darkroom-Recht');
$suList(['@DRSU' . strtoupper($tag), 'drsn' . $tag, 'drsa' . $tag]);
$uSU = user_load($SU);
t(roles_is_superuser($uSU) && $hasAll($uSU['permissions']) && in_array('darkroom.access', $uSU['permissions'], true) && !in_array('chat.create', $uSU['permissions'], true), 'RootAdmin hat ALLE Rechte inkl. darkroom.access, nur nicht chat.create – ohne passende Rolle (Name ohne „@“/Groß-Klein)');
t($hasAll(roles_user_permissions($SU)) && $hasAll(wa_permissions(['id' => $SU])) && in_array('darkroom.access', roles_perms_of([], ['username' => 'drsu' . $tag])[0], true),
    'gleiche Auflösung ohne Sitzung (roles_user_permissions, Web-API, roles_perms_of mit Konto)');
t(roles_perms_of([], ['username' => 'niemand' . $tag])[0] === [] && roles_perms_of(roles_user_rows($SU))[0] !== $uSU['permissions'], 'ohne Konto/nicht auf der Liste: nur die Rechte der Rollen');
t($why($SU) === '' && in_array((string)$SU, oidc_darkroom_allowed_subs(), true), 'RootAdmin mit eigenem Verified 18+ → Darkroom-Zugang (auch im Abgleich)');
t(!in_array('darkroom.access', user_load($ADM)['permissions'], true) && $why($ADM) === 'recht' && !roles_is_superuser(user_load($ADM)), 'normaler Admin (Systemrolle, kein RootAdmin) bekommt darkroom.access weiterhin NICHT');
t(in_array('darkroom.access', user_load($SN)['permissions'], true) && $why($SN) === 'alter' && dr_issue_reason(user_load($SN)) === 'alter', 'RootAdmin OHNE Verified 18+ → kein Zugang (das Recht allein öffnet nie)');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$mkv($SU, false)]);
t($why($SU) === 'alter', 'RootAdmin mit eigenem NSFW-Schalter aus → kein Zugang'); $mkv($SU);
$db->prepare("UPDATE users SET totp_secret = '' WHERE id = ?")->execute([$SU]);
t(dr_2fa_reason(user_load($SU)) === 'zweifaktor' && !oidc_user_allowed(['req_perm' => 'darkroom.access'], user_load($SU)), 'RootAdmin ohne Zwei-Faktor → kein Zugang (Tor/OIDC)');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $SU]);
set_setting('discord_nsfw_off', '1'); t($why($SU) === 'panik', 'RootAdmin bei Not-Aus → kein Zugang'); set_setting('discord_nsfw_off', '');
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$SU, time(), time()]);
$suBan = (int)$db->lastInsertId();
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$suBan, (string)$SU, time()]);
t($why($SU) === 'gebannt', 'RootAdmin gebannt → kein Zugang');
$db->prepare('DELETE FROM ban_links WHERE ban_id = ?')->execute([$suBan]); $db->prepare('DELETE FROM bans WHERE id = ?')->execute([$suBan]);
t($why($SU) === '', 'Bann aufgehoben → wieder Zugang');
$pv = user_load($SU); $pv['preview'] = 1; t(!roles_is_superuser($pv) && dr_deny_reason($pv) === 'vorschau', '„Ansicht als Rolle“: kein RootAdmin-Status');
// Weitergeben: nie – Vergabe an Rollen/Personen bleibt Besitzerin-only
$uSA = user_load($SA); $RS = $mkrole(['media.browse']);
t(roles_is_superuser($uSA) && in_array('darkroom.access', $uSA['permissions'], true) && !roles_can_grant($uSA, 'darkroom.access') && roles_can_grant($uSA, 'media.browse'), 'RootAdmin: Schalter „🔞 Darkroom“ in Rollen gesperrt (nur Besitzerin)');
t(throws(fn() => roles_set_perms($uSA, $RS, ['media.browse', 'darkroom.access']), '/nur die Besitzerin/') && !in_array('darkroom.access', role_permissions($RS), true), 'RootAdmin kann darkroom.access keiner Rolle geben');
t(throws(fn() => roles_assign($uSA, $X, $R), '/nur die Besitzerin/') && $why($X) === 'recht', 'RootAdmin kann die Darkroom-Rolle keinem anderen Konto geben');
t(!in_array('darkroom.access', role_permissions(roles_duplicate($uSA, $R)), true), 'RootAdmin: „Rolle kopieren“ übernimmt darkroom.access nicht');
$cp = $mkrole([]); roles_copy_perms($uSA, $cp, $R); t(!in_array('darkroom.access', role_permissions($cp), true), 'RootAdmin: „Rechte kopieren“ übernimmt darkroom.access nicht');
t(roles_can_grant(user_load($owner), 'darkroom.access'), 'Besitzerin vergibt darkroom.access weiterhin');
// Entzug wirkt sofort (nächste Anfrage / Neu-Prüfung der Tor-Sitzung)
$suWs = bin2hex(random_bytes(16));
$db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute([$suWs, $SU, '127.0.0.1', 'test']);
$suSv = (int)user_load($SU)['session_version'];
t(dr_revalidate($SU, $suWs, $suSv) === '', 'Tor-Sitzung des RootAdmins gültig');
$suList(['drsn' . $tag, 'drsa' . $tag]);
t(!roles_is_superuser(user_load($SU)) && !in_array('darkroom.access', user_load($SU)['permissions'], true) && $why($SU) === 'recht' && dr_revalidate($SU, $suWs, $suSv) === 'recht'
    && !in_array((string)$SU, oidc_darkroom_allowed_subs(), true), 'RootAdmin-Status entzogen → Rechte sofort weg, Tor-Sitzung endet bei der Neu-Prüfung');
// fail closed: Liste nicht lesbar → keine Extra-Rechte
unlink(SV_SUPERUSERS_FILE); mkdir(SV_SUPERUSERS_FILE);
t(sv_superusers() === [] && !roles_is_superuser(user_load($SN)) && !in_array('darkroom.access', user_load($SN)['permissions'], true) && !in_array('darkroom.access', user_load($SA)['permissions'], true),
    'fail closed: Liste nicht lesbar (Ordner statt Datei) → keine RootAdmin-Rechte');
rmdir(SV_SUPERUSERS_FILE); $suList(['drsn' . $tag]);
if (function_exists('posix_geteuid') && posix_geteuid() !== 0) { chmod(SV_SUPERUSERS_FILE, 0); t(!roles_is_superuser(user_load($SN)) && !in_array('darkroom.access', user_load($SN)['permissions'], true), 'fail closed: Liste ohne Leserecht → keine RootAdmin-Rechte'); chmod(SV_SUPERUSERS_FILE, 0644); }
unlink(SV_SUPERUSERS_FILE);
t(!roles_is_superuser(user_load($SN)) && !in_array('darkroom.access', user_load($SN)['permissions'], true), 'Liste fehlt → keine RootAdmin-Rechte');
// Namens-Kollisionen: wer einen Namen von der Liste „beerbt“, wird nie RootAdmin (Besitzerin, 2026-12-13 – Prüfung)
$UE = auth_create('Ärsu' . $tag, 'Test-Passwort-123!', $RX);   // Konto vor dem Eintrag (Name gehört ihm)
$suList(['drsn' . $tag, 'Ärsu' . $tag, 'weg' . $tag]);   // „weg…“: RootAdmin-Konto gelöscht/umbenannt – Name bleibt auf der Liste
t(roles_su_name_blocked('WEG' . $tag) && roles_su_name_blocked('@weg' . $tag) && roles_su_name_blocked(' weg' . $tag . ' ') && !roles_su_name_blocked('weg2' . $tag), 'Name von der Liste gesperrt (Groß/Klein, „@“, Leerzeichen)');
t(throws(fn() => auth_create('Weg' . $tag, 'Test-Passwort-123!', $RX), '/gibt es schon/') && auth_validate('weg' . $tag, 'Test-Passwort-123!x', 'Test-Passwort-123!x') !== ''
  && !roles_su_holders('weg' . $tag), 'neues Konto mit RootAdmin-Namen: abgelehnt (auth_create = jeder Weg, auth_validate = Einrichtung/Einladung/Registrierung)');
$fr = acc_free_username('weg' . $tag); t($fr !== 'weg' . $tag && !roles_su_name_blocked($fr), 'Discord-Anmeldung weicht dem RootAdmin-Namen aus (' . $fr . ')');
t(roles_su_name_blocked('weg' . $tag, $X) && !roles_su_name_blocked('DRSN' . $tag, $SN) && roles_su_name_blocked('drsn' . $tag, $X), 'Umbenennen auf einen RootAdmin-Namen: nur das Konto, das ihn schon hat');
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, 'roles_su_name_blocked($username, $uid)'), 'admin.php: Benutzer anlegen/umbenennen prüft die RootAdmin-Liste');
t(roles_is_superuser(user_load($UE)) && !roles_su_name_blocked('ärsu' . $tag, $UE), 'RootAdmin mit Umlaut im Namen erkannt');
// Altlast/anderer Weg: zweites Konto, das sich nur in Groß/Klein eines Umlauts unterscheidet (SQLite-NOCASE trennt das) → fail closed
$dup = 0; try { $db->prepare('INSERT INTO users (username, display_name, password_hash, role_id) VALUES (?, ?, ?, ?)')->execute(['ärsu' . $tag, 'x', 'x', $RX]); $dup = (int)$db->lastInsertId(); } catch (Throwable $e) { $dup = 0; }
if ($dup) {
    t(!roles_is_superuser(user_load($dup)) && !roles_is_superuser(user_load($UE)) && !in_array('darkroom.access', user_load($dup)['permissions'], true), 'Namens-Doppelgänger (ä/Ä): niemand ist RootAdmin (fail closed)');
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$dup]);
} else t(true, 'Namens-Doppelgänger (ä/Ä): Datenbank lässt ihn gar nicht zu');
t(roles_is_superuser(user_load($UE)), 'Doppelgänger weg → der echte RootAdmin wieder erkannt');
t(!roles_is_superuser(['id' => $X, 'username' => 'Ärsu' . $tag]), 'Konto-ID passt nicht zum Namen → kein RootAdmin');
unlink(SV_SUPERUSERS_FILE);
t(!roles_su_name_blocked('weg' . $tag), 'ohne Liste: Name frei');

// ---------- Rücksprung: nur Pfade dieses Hosts ----------
$rcases = ['/' => '/', '/p/anna/12?x=1#a' => '/p/anna/12?x=1#a', '//evil.example/x' => '/', '/\\evil.example' => '/', 'https://evil.example/' => '/', 'evil' => '/',
    "/a\nb" => '/', '/a b' => '/', '/_gn_tor/einlass?t=x' => '/', '//_gn_tor/abmelden' => '/', '' => '/', '/' . str_repeat('a', 2100) => '/', '/storage/m/1.jpg' => '/storage/m/1.jpg'];
$ok = true; foreach ($rcases as $in => $want) if (dr_clean_return((string)$in) !== $want) { $ok = false; echo "   Rücksprung $in → " . dr_clean_return((string)$in) . "\n"; }
t($ok, 'Rücksprung: nur Pfade auf darkroom.<domain>, nie //fremd, \\fremd, http(s)://, Steuerzeichen, Tor-Pfade');

// ---------- Ausstellen (Webseite) ----------
$BR = dr_b64u(random_bytes(32)); $BH = dr_bind_hash($BR); $BC = [DR_BIND_COOKIE => $BR];   // Bindungs-Cookie dieses „Browsers“
$wsid = bin2hex(random_bytes(16));
$db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute([$wsid, $A, '127.0.0.1', 'test']);
$_SESSION = ['auth' => ['uid' => $A, 'sid' => $wsid, 'version' => 1, 'last' => time(), 'factors' => ['password', 'totp'], 'rec' => false]];
t(dr_issue_reason(user_load($A)) === '', 'Ausstellen: angemeldet, Sicherheitsstufe erfüllt, alles erfüllt → ja');
$mc = user_load($A); $mc['must_change_pw'] = 1; t(dr_issue_reason($mc) === 'passwort', 'Ausstellen: Passwortwechsel fällig → nein');
// Zwei-Faktor IMMER Pflicht (Leitung 2026-12-12) – auch wenn die Webseite ihn für Apps nicht verlangt (oidc_require_2fa = 0)
$set2fa = fn(string $v) => $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$v, $A]);
$set2fa(''); t(setting('oidc_require_2fa', '0') === '0' && dr_issue_reason(user_load($A)) === 'zweifaktor', 'Ausstellen: Konto ohne Zwei-Faktor → nein (auch ohne oidc_require_2fa)');
t(str_contains(dr_reason_text('zweifaktor'), 'Mein Konto → Zwei-Faktor') && DR_2FA_SETUP === 'admin.php?tab=account#tfa', 'Meldung nennt die Einrichtung, Link zur Zwei-Faktor-Einrichtung');
$set2fa($TOTP);
$_SESSION['auth']['factors'] = ['password']; t(in_array(dr_issue_reason(user_load($A)), ['sicherheit', 'zweifaktor_anmeldung'], true), 'Ausstellen: Konto hat 2FA, aber DIESE Anmeldung nur mit Passwort → nein');
unset($_SESSION['auth']['factors']); t(dr_issue_reason(user_load($A)) === 'zweifaktor_anmeldung', 'Ausstellen: alte Sitzung ohne Angabe der Faktoren → nein');
$_SESSION['auth']['factors'] = ['password']; $_SESSION['auth']['rec'] = true; t(dr_issue_reason(user_load($A)) === '', 'Ausstellen: Wiederherstellungscode zählt als zweiter Faktor');
$_SESSION['auth']['factors'] = ['passkey']; $_SESSION['auth']['rec'] = false; t(dr_issue_reason(user_load($A)) === '', 'Ausstellen: Passkey-Anmeldung → ja');
$_SESSION['auth']['factors'] = ['password', 'totp'];
$gsv = (int)user_load($A)['session_version'];
$set2fa(''); t(dr_revalidate($A, $wsid, $gsv) === 'zweifaktor', 'Neu-Prüfung: Zwei-Faktor entfernt → Tor-Sitzung endet'); $set2fa($TOTP);
t(dr_revalidate($A, $wsid, $gsv) === '', 'Neu-Prüfung mit Zwei-Faktor → gültig');
t(dr_issue_reason(user_load($N)) === 'alter', 'Ausstellen: ohne Verified 18+ → nein');
t(throws(fn() => dr_ticket_issue(user_load($A), '', '/', $C, $BH)), 'Ticket nur mit Sitzung der Webseite');

// ---------- Ticket: einmalig, ≤ 60 s, Host, Signatur, Schlüssel, Browser-Bindung ----------
$now = time();
$tok = dr_ticket_issue(user_load($A), $wsid, '/p/anna', $C, $BH, $now);
$pl = json_decode(dr_b64u_dec(explode('.', $tok)[0]), true);
t((bool)preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/', $tok) && is_array($pl) && array_keys($pl) === ['v', 'n', 'h', 'e', 'b'] && $pl['b'] === $BH && !str_contains($tok, $wsid) && !str_contains($tok, $BR),
    'Ticket: nur Nonce/Host/Ablauf/Bindungs-Hash + Signatur – keine Konto-Nummer, keine Sitzung, nie der Cookie-Wert im Link');
t(throws(fn() => dr_ticket_issue(user_load($A), $wsid, '/', $C, '')) && throws(fn() => dr_ticket_issue(user_load($A), $wsid, '/', $C, 'kurz')), 'Ticket nur mit Browser-Bindung');
$tokB = dr_ticket_issue(user_load($A), $wsid, '/', $C, $BH, $now);
$BR2 = dr_b64u(random_bytes(32));
t(dr_ticket_redeem($tokB, 'darkroom.site.test', $C, $BR2, $now) === null && dr_ticket_redeem($tokB, 'darkroom.site.test', $C, '', $now) === null && dr_ticket_redeem($tokB, 'darkroom.site.test', $C, $BH, $now) === null,
    'Browser-Bindung: anderer Browser, kein Cookie oder nur der Hash statt des Cookies → nein');
t(dr_ticket_redeem($tokB, 'darkroom.site.test', $C, $BR, $now) !== null, '… der eigene Browser löst dasselbe Ticket danach noch ein (fremder Versuch verbrennt es nicht)');
[$pB, ] = explode('.', $tokB); $dB = json_decode(dr_b64u_dec($pB), true);
$forgeB = function (array $d) use ($C) { $p = dr_b64u(json_encode($d)); return $p . '.' . dr_sign($p, $C['key']); };
$tokB2 = dr_ticket_issue(user_load($A), $wsid, '/', $C, $BH, $now); [$pB2, ] = explode('.', $tokB2); $dB2 = json_decode(dr_b64u_dec($pB2), true); unset($dB2['b']);
t(dr_ticket_redeem($forgeB($dB2), 'darkroom.site.test', $C, $BR, $now) === null, 'Ticket ohne Bindung (selbst gültig signiert) → nein');
$tk = dr_ticket_redeem($tok, 'darkroom.site.test', $C, $BR, $now + 5);
t($tk !== null && (int)$tk['user_id'] === $A && $tk['wsid'] === $wsid && $tk['ret'] === '/p/anna', 'Ticket einlösbar (Konto, Sitzung, Rücksprung aus der Datenbank)');
t(dr_ticket_redeem($tok, 'darkroom.site.test', $C, $BR, $now + 6) === null, 'Ticket nur einmal (zweites Einlösen → nein)');
$tok2 = dr_ticket_issue(user_load($A), $wsid, '/', $C, $BH, $now);
t(dr_ticket_redeem($tok2, 'darkroom.site.test', $C, $BR, $now + DR_TICKET_TTL + 1) === null, 'Ticket nach 60 s abgelaufen → nein');
$tok3 = dr_ticket_issue(user_load($A), $wsid, '/', $C, $BH, $now);
t(dr_ticket_redeem($tok3, 'site.test', $C, $BR, $now) === null && dr_ticket_redeem($tok3, 'evil.example', $C, $BR, $now) === null, 'falscher Host der Anfrage → nein');
t(dr_ticket_redeem($tok3, 'darkroom.site.test', ['key' => str_repeat('Zz9', 22)] + $C, $BR, $now) === null, 'falscher Schlüssel → nein');
[$p3, $s3] = explode('.', $tok3);
$d3 = json_decode(dr_b64u_dec($p3), true);
$forge = function (array $d) use ($C) { $p = dr_b64u(json_encode($d)); return $p . '.' . dr_sign($p, $C['key']); };
t(dr_ticket_redeem(dr_b64u(json_encode(['e' => $d3['e'] + 1000] + $d3)) . '.' . $s3, 'darkroom.site.test', $C, $BR, $now) === null, 'veränderter Inhalt (alte Signatur) → nein');
t(dr_ticket_redeem($p3 . '.' . strrev($s3), 'darkroom.site.test', $C, $BR, $now) === null, 'veränderte Signatur → nein');
t(dr_ticket_redeem($forge(['h' => 'other.site.test'] + $d3), 'other.site.test', ['host' => 'other.site.test'] + $C, $BR, $now) === null, 'Ticket für einen anderen Host (Datenbank-Eintrag) → nein');
t(dr_ticket_redeem($forge(['n' => bin2hex(random_bytes(16))] + $d3), 'darkroom.site.test', $C, $BR, $now) === null, 'gültig signiert, aber unbekannte Nonce → nein');
t(dr_ticket_redeem($forge(['e' => $now + 3600] + $d3), 'darkroom.site.test', $C, $BR, $now) === null, 'Ablauf weiter als 60 s in der Zukunft → nein');
t(dr_ticket_redeem($tok3, 'darkroom.site.test', $C, $BR, $now) !== null, 'nach allen Fehlversuchen: das echte Ticket geht noch genau einmal');

// ---------- Tor (darkroom.<domain>) ----------
$srv = fn(string $m = 'GET', string $uri = '/') => ['HTTP_HOST' => 'darkroom.site.test', 'REQUEST_METHOD' => $m, 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '127.0.0.' . random_int(2, 250)];
$hdr = function (array $hs, string $name): string { foreach ($hs as $h) if (stripos($h, $name . ':') === 0) return trim(substr($h, strlen($name) + 1)); return ''; };
[$c1, $h1] = dr_tor('start', $srv('GET', '/p/anna?x=1'), [], []);
$bc = $hdr($h1, 'Set-Cookie'); preg_match('/^__Host-gn-darkroom-bind=([A-Za-z0-9_-]{43}); Max-Age=600; Path=\/; Secure; HttpOnly; SameSite=Lax$/', $bc, $bm);
t($c1 === 302 && !empty($bm[1]) && $hdr($h1, 'Location') === 'https://site.test/darkroom-gate.php?r=' . rawurlencode('/p/anna?x=1') . '&b=' . dr_bind_hash($bm[1]),
    'ohne Sitzung: GET → Bindungs-Cookie (__Host-, HttpOnly, Secure, Lax, 10 min) + Webseite mit Rücksprung und NUR dem Hash');
[$c1, $h1] = dr_tor('start', $srv('GET', '/'), $BC, []);
t($hdr($h1, 'Location') === 'https://site.test/darkroom-gate.php?b=' . $BH && str_contains($hdr($h1, 'Set-Cookie'), '=' . $BR . ';'), 'vorhandenes Bindungs-Cookie wird weiter genutzt (mehrere Tabs)');
[$c1, $h1] = dr_tor('start', $srv('GET', '//evil.example/'), [], []);
t($c1 === 302 && str_starts_with($hdr($h1, 'Location'), 'https://site.test/darkroom-gate.php?b='), 'Rücksprung //fremd → nur „/“');
[$c1] = dr_tor('start', $srv('POST', '/api/v1/statuses'), [], []); t($c1 === 401, 'ohne Sitzung: POST/API → 401 (keine Weiterleitung)');
[$c1] = dr_tor('pruefen', ['HTTP_HOST' => 'evil.example'] + $srv(), [], []); t($c1 === 403, 'fremder Host → 403');
[$c1] = dr_tor('pruefen', $srv(), [], []); t($c1 === 401, 'ohne Cookie → 401');
[$c1] = dr_tor('pruefen', $srv(), [DR_COOKIE => str_repeat('A', 43)], []); t($c1 === 401, 'erfundenes Cookie → 401');
[$c1] = dr_tor('quatsch', $srv(), [], []); t($c1 === 404, 'unbekannte Aktion → 404');
// Einlass
$now = time();
$tok = dr_ticket_issue(user_load($A), $wsid, '/p/anna', $C, $BH, $now);
[$c1] = dr_tor('einlass', $srv('POST'), $BC, ['t' => $tok], $now); t($c1 === 405, 'Einlass nur mit GET');
[$c1, $h1] = dr_tor('einlass', $srv(), [DR_BIND_COOKIE => dr_b64u(random_bytes(32))], ['t' => $tok], $now);
t($c1 === 403 && $hdr($h1, 'Set-Cookie') === '', 'Einlass-Link in einem anderen Browser (anderes Bindungs-Cookie) → 403, kein Cookie');
[$c1] = dr_tor('einlass', $srv(), [], ['t' => $tok], $now); t($c1 === 403, 'Einlass-Link ohne Bindungs-Cookie (weitergegebener Link) → 403');
[$c1, $h1] = dr_tor('einlass', $srv(), $BC, ['t' => $tok], $now);
$sc = $hdr($h1, 'Set-Cookie');
t($c1 === 303 && $hdr($h1, 'Location') === '/p/anna', 'Einlass → 303 auf den Rücksprung (Pfad dieses Hosts)');
t(in_array('Set-Cookie: ' . DR_BIND_COOKIE . '=x; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax', $h1, true), 'Einlass löscht das Bindungs-Cookie');
t((bool)preg_match('/^__Host-gn-darkroom=[A-Za-z0-9_-]{43}; Max-Age=43200; Path=\/; Secure; HttpOnly; SameSite=Lax$/', $sc) && stripos($sc, 'domain=') === false,
    'Cookie: __Host-, HttpOnly, Secure, SameSite=Lax, Pfad /, ohne Domain, höchstens 12 h');
t($hdr($h1, 'Referrer-Policy') === 'no-referrer' && $hdr($h1, 'Cache-Control') === 'no-store', 'Einlass: kein Referer (Ticket im Link), nicht zwischenspeichern');
$cookie = substr($sc, strlen(DR_COOKIE) + 1, 43);
$inDb = (int)$db->query('SELECT COUNT(*) FROM dr_sessions WHERE id = ' . $db->quote($cookie))->fetchColumn();
t($inDb === 0 && (int)$db->query('SELECT COUNT(*) FROM dr_sessions WHERE id = ' . $db->quote(hash('sha256', $cookie)))->fetchColumn() === 1, 'in der Datenbank nur der SHA-256-Wert des Cookies');
[$c1] = dr_tor('einlass', $srv(), $BC, ['t' => $tok], $now); t($c1 === 403, 'Einlass-Link zweimal → 403 (Wiederholung abgewehrt)');
$ck = [DR_COOKIE => $cookie];
[$c1] = dr_tor('pruefen', $srv(), $ck, [], $now + 10); t($c1 === 204, 'gültige Sitzung → durch (204)');
// Leerlauf + Höchstdauer
$sess = function () use ($A, $wsid, $C, $srv, $hdr, $BH, $BC) { $t0 = time(); $tk = dr_ticket_issue(user_load($A), $wsid, '/', $C, $BH, $t0); [, $h] = dr_tor('einlass', $srv(), $BC, ['t' => $tk], $t0);
    return [DR_COOKIE => substr($hdr($h, 'Set-Cookie'), strlen(DR_COOKIE) + 1, 43)]; };
$s2 = $sess(); [$c1] = dr_tor('pruefen', $srv(), $s2, [], time() + DR_IDLE + 5); t($c1 === 401, 'Leerlauf > 15 min → 401');
[$c1] = dr_tor('pruefen', $srv(), $s2, [], time()); t($c1 === 401, '… und die Sitzung ist gelöscht');
$s3 = $sess(); $t0 = time(); $alive = true;
for ($k = 1; $k * 600 < DR_MAX; $k++)   // „<“: die Sitzung kann eine Sekunde vor $t0 begonnen haben
    { [$c1] = dr_tor('pruefen', $srv(), $s3, [], $t0 + $k * 600); if ($c1 !== 204) $alive = false; }
[$c2] = dr_tor('pruefen', $srv(), $s3, [], $t0 + DR_MAX + 60);
t($alive && $c2 === 401, 'gleitend aktiv bis 12 h, danach immer neu über die Webseite (Höchstdauer)');
// Not-Aus: sofort (ohne Warten auf die Neu-Prüfung), alle Sitzungen weg
$s4 = $sess(); $s5 = $sess();
set_setting('discord_nsfw_off', '1');
[$c1] = dr_tor('pruefen', $srv(), $s4, [], time() + 1);
set_setting('discord_nsfw_off', '');
[$c2] = dr_tor('pruefen', $srv(), $s5, [], time() + 2);
t($c1 === 401 && $c2 === 401 && (int)$db->query('SELECT COUNT(*) FROM dr_sessions')->fetchColumn() === 0, 'Not-Aus → sofort 401, alle Tor-Sitzungen gelöscht (auch nach dem Not-Aus nicht wieder gültig)');
set_setting('maintenance', '1'); $s6 = $sess();
t($s6[DR_COOKIE] === '', 'Wartung → kein Einlass'); set_setting('maintenance', '0');
$s6 = $sess(); set_setting('maintenance', '1'); [$c1] = dr_tor('pruefen', $srv(), $s6, [], time() + 1); set_setting('maintenance', '0');
t($c1 === 401, 'Wartung → sofort 401');
// Neu-Prüfung schneidet ab (spätestens nach DR_RECHECK s)
$cut = function (callable $break, callable $fix, string $name) use ($sess, $srv) {
    $s = $sess(); $t0 = time();
    [$a] = dr_tor('pruefen', $srv(), $s, [], $t0 + 5);
    $break();
    [$b] = dr_tor('pruefen', $srv(), $s, [], $t0 + 10);              // vor der Neu-Prüfung: noch drin (höchstens 2 min)
    [$c] = dr_tor('pruefen', $srv(), $s, [], $t0 + DR_RECHECK + 11);  // Neu-Prüfung: raus
    $fix();
    [$d] = dr_tor('pruefen', $srv(), $s, [], $t0 + DR_RECHECK + 12);  // Sitzung bleibt weg
    t($a === 204 && $b === 204 && $c === 401 && $d === 401, $name . ' → spätestens nach ' . DR_RECHECK . ' s kein Zugang, Sitzung gelöscht');
};
$cut(fn() => $db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$R, 'darkroom.access']),
     fn() => $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$R, 'darkroom.access']), 'Recht entzogen');
$cut(fn() => nx_db()->prepare("UPDATE nexus_accounts SET age_until = ? WHERE vrc_id = ?")->execute([time() - 10, $vaA]),
     fn() => nx_db()->prepare("UPDATE nexus_accounts SET age_until = ? WHERE vrc_id = ?")->execute([time() + 86400, $vaA]), 'Verified 18+ abgelaufen');
$bid = 0;
$cut(function () use ($db, $A, &$bid) { $db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$A, time(), time()]);
        $bid = (int)$db->lastInsertId(); $db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$bid, (string)$A, time()]); },
     function () use ($db, &$bid) { $db->prepare('DELETE FROM ban_links WHERE ban_id = ?')->execute([$bid]); $db->prepare('DELETE FROM bans WHERE id = ?')->execute([$bid]); }, 'Bann');
$cut(fn() => $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]), fn() => $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]), 'Konto gesperrt');
$cut(fn() => $db->prepare('DELETE FROM user_sessions WHERE id = ?')->execute([$wsid]),
     fn() => $db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute([$wsid, $A, '127.0.0.1', 'test']), 'Sitzung der Webseite beendet (Admin/anderes Gerät)');
$cut(fn() => $db->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$A]), fn() => null, 'session_version erhöht (Passwortwechsel)');
// Abmelden auf der Webseite / überall abmelden → sofort
$s7 = $sess(); dr_revoke_ws($wsid); [$c1] = dr_tor('pruefen', $srv(), $s7, [], time() + 1); t($c1 === 401, 'Abmelden auf der Webseite beendet die Tor-Sitzung sofort');
$s8 = $sess(); user_bump_sessions($A);
[$c1] = dr_tor('pruefen', $srv(), $s8, [], time() + 1); t($c1 === 401, '„überall abmelden“/Passwortwechsel beendet Tor-Sitzungen sofort');
$db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute([$wsid, $A, '127.0.0.1', 'test']);
// Einlass prüft sofort voll (nicht erst nach 2 min)
$tk = dr_ticket_issue(user_load($A), $wsid, '/', $C, $BH);
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$R, 'darkroom.access']);
[$c1, $h1] = dr_tor('einlass', $srv(), $BC, ['t' => $tk]);
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$R, 'darkroom.access']);
t($c1 === 403 && $hdr($h1, 'Set-Cookie') === '', 'Recht zwischen Ausstellen und Einlösen entzogen → kein Einlass, kein Cookie');
// Abmelden im Darkroom
$s9 = $sess(); $k9 = dr_logout_token($s9[DR_COOKIE], $C);
[$c1, $h1, $b1] = dr_tor('abmelden', $srv(), $s9, []);
[$c2] = dr_tor('pruefen', $srv(), $s9, [], time() + 1);
t($c1 === 200 && $hdr($h1, 'Set-Cookie') === '' && str_contains($b1, '<form method="post" action="/_gn_tor/abmelden?k=' . $k9 . '"') && !str_contains($b1, '<script') && $c2 === 204,
    'Abmelden per GET (Link/Bild fremder Seiten, Pixelfed-Abmeldung): nur Bestätigungsseite, Sitzung bleibt');
t(str_contains($hdr($h1, 'Content-Security-Policy'), "form-action 'self' " . $C['site'] . ";"),
    'Abmelde-Seite: form-action erlaubt die Weiterleitung zur Webseite (Browser prüfen form-action auch für die 303-Weiterleitung)');
$post = fn(array $extra) => array_merge($srv('POST'), $extra);
[$c1] = dr_tor('abmelden', $post([]), $s9, ['k' => $k9]); [$c2] = dr_tor('pruefen', $srv(), $s9, [], time() + 1);
t($c1 === 403 && $c2 === 204, 'POST ohne Origin/Sec-Fetch-Site → 403, Sitzung bleibt');
[$c1] = dr_tor('abmelden', $post(['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site']), $s9, ['k' => $k9]);
t($c1 === 403, 'POST von fremder Seite → 403');
[$c1] = dr_tor('abmelden', $post(['HTTP_ORIGIN' => 'https://site.test', 'HTTP_SEC_FETCH_SITE' => 'same-site']), $s9, ['k' => $k9]);
t($c1 === 403, 'POST von der Webseite selbst (same-site, nicht same-origin) → 403');
[$c1] = dr_tor('abmelden', $post(['HTTP_ORIGIN' => 'https://darkroom.site.test']), $s9, ['k' => dr_logout_token(str_repeat('A', 43), $C)]);
[$c2] = dr_tor('pruefen', $srv(), $s9, [], time() + 1);
t($c1 === 403 && $c2 === 204, 'POST mit Schlüssel einer anderen Sitzung → 403');
[$c1] = dr_tor('abmelden', $srv('PUT'), $s9, ['k' => $k9]); t($c1 === 405, 'Abmelden: andere Methoden → 405');
[$c1, $h1] = dr_tor('abmelden', $post(['HTTP_ORIGIN' => 'https://darkroom.site.test', 'HTTP_SEC_FETCH_SITE' => 'same-origin']), $s9, ['k' => $k9]);
[$c2] = dr_tor('pruefen', $srv(), $s9, [], time() + 1);
t($c1 === 303 && str_contains($hdr($h1, 'Set-Cookie'), 'Max-Age=0') && $hdr($h1, 'Location') === 'https://site.test/' && $c2 === 401, 'Abmelden im Darkroom (POST, gleiche Herkunft, Schlüssel): Sitzung + Cookie weg, zurück zur Webseite');
$s10 = $sess(); [$c1] = dr_tor('abmelden', $post(['HTTP_SEC_FETCH_SITE' => 'same-origin']), $s10, ['k' => dr_logout_token($s10[DR_COOKIE], $C)]);
[$c2] = dr_tor('pruefen', $srv(), $s10, [], time() + 1); t($c1 === 303 && $c2 === 401, 'ohne Origin, aber Sec-Fetch-Site same-origin + Schlüssel → abgemeldet');
[$c1, $h1] = dr_tor('abmelden', $srv(), [], []); t($c1 === 303 && str_contains($hdr($h1, 'Set-Cookie'), 'Max-Age=0'), 'ohne Sitzung: nur Cookie wegräumen');
// Webseiten-Sitzung von selbst abgelaufen (ohne Abmelden; Zeile steht noch) → Tor-Sitzung endet bei der Neu-Prüfung
$age = function (string $mod, int $rem) use ($db, $wsid) { $db->prepare("UPDATE user_sessions SET remember = ?, last_seen = datetime('now','localtime','$mod') WHERE id = ?")->execute([$rem, $wsid]); };
$age('-11 hours', 0); t(dr_ws_alive($wsid, $A), 'Webseiten-Sitzung 11 h ohne Aktivität (Grenze 12 h) → gilt noch');
$age('-13 hours', 0); t(!dr_ws_alive($wsid, $A), 'Webseiten-Sitzung 13 h ohne Aktivität → abgelaufen, auch wenn die Zeile noch steht');
$age('-13 hours', 1); t(dr_ws_alive($wsid, $A), '… mit „angemeldet bleiben“ (30 Tage) → gilt noch');
$age('-31 days', 1); t(!dr_ws_alive($wsid, $A), '„angemeldet bleiben“ nach 31 Tagen → abgelaufen');
$age('-1 seconds', 0); $s11 = $sess(); $age('-13 hours', 0);
[$c1] = dr_tor('pruefen', $srv(), $s11, [], time() + DR_RECHECK + 1); t($c1 === 401, 'Neu-Prüfung (2 min): abgelaufene Webseiten-Sitzung beendet die Tor-Sitzung');
[$c1] = dr_tor('pruefen', $srv(), $s11, [], time() + 1); t($c1 === 401, '… und sie ist gelöscht');
$age('-1 seconds', 0);
// Schlüssel nie in der Datenbank
// Aufräumen (Aufgabe „Aufräumen“): nur Abgelaufenes, gültige Sitzungen bleiben
$tn = time();
$db->prepare('INSERT INTO dr_tickets (nonce, user_id, wsid, ret, host, expires) VALUES (?, ?, ?, ?, ?, ?)')->execute([str_repeat('c', 32), $A, $wsid, '/', 'darkroom.site.test', $tn - 10]);
$db->prepare('INSERT INTO dr_sessions (id, user_id, wsid, sv, created, seen, checked) VALUES (?, ?, ?, 0, ?, ?, ?)')->execute([str_repeat('d', 64), $A, $wsid, $tn - 100, $tn - DR_IDLE - 10, $tn - 100]);
$db->prepare('INSERT INTO dr_sessions (id, user_id, wsid, sv, created, seen, checked) VALUES (?, ?, ?, 0, ?, ?, ?)')->execute([str_repeat('e', 64), $A, $wsid, $tn - DR_MAX - 10, $tn, $tn]);
$db->prepare('INSERT INTO dr_sessions (id, user_id, wsid, sv, created, seen, checked) VALUES (?, ?, ?, 0, ?, ?, ?)')->execute([str_repeat('f', 64), $A, $wsid, $tn - 100, $tn - 5, $tn - 5]);
$cnt = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
$nc = dr_cleanup($tn);
t($nc >= 3 && $cnt("SELECT COUNT(*) FROM dr_tickets WHERE nonce = '" . str_repeat('c', 32) . "'") === 0
    && $cnt("SELECT COUNT(*) FROM dr_sessions WHERE id IN ('" . str_repeat('d', 64) . "', '" . str_repeat('e', 64) . "')") === 0
    && $cnt("SELECT COUNT(*) FROM dr_sessions WHERE id = '" . str_repeat('f', 64) . "'") === 1, 'Aufräumen: abgelaufene Tickets, Leerlauf- und Höchstdauer-Sitzungen weg, gültige bleiben');
$db->exec("DELETE FROM dr_sessions WHERE id = '" . str_repeat('f', 64) . "'");
t(str_contains((string)file_get_contents($root . '/inc/core/tasks.php'), 'dr_cleanup()'), 'Aufräumen hängt an der Aufgabe „🧹 Aufräumen“ (tasks.php)');
$dump = json_encode([$db->query('SELECT * FROM dr_tickets')->fetchAll(), $db->query('SELECT * FROM dr_sessions')->fetchAll(), $db->query("SELECT * FROM settings WHERE key LIKE 'dr%' OR key LIKE 'darkroom%'")->fetchAll()]);
t(!str_contains((string)$dump, $KEY), 'Tor-Schlüssel steht nie in der Datenbank');

// ---------- OIDC-App „darkroom“ (zweite Schicht in Pixelfed) ----------
$red = 'https://darkroom.site.test/auth/oidc/callback';
$c1 = oidc_darkroom_client($red); $c2 = oidc_darkroom_client($red);
$app = oa_app_by_client($c1['client_id']);
t($c1['created'] && !$c2['created'] && $c2['secret'] === '' && $app['req_perm'] === 'darkroom.access' && $app['redirects'] === [$red] && (int)$app['user_id'] === 0 && oidc_first_party($app),
    'OIDC-App darkroom: einmal angelegt, Recht darkroom.access, genau eine Weiterleitung, eigene Dienst-App');
$pxf = oidc_pixelfed_client('https://pixel.site.test/auth/oidc/callback');
t($pxf['client_id'] !== $c1['client_id'] && !oidc_user_allowed(oa_app_by_client($pxf['client_id']), user_load($A)), 'getrennt von der SFW-App „pixelfed“ (darkroom.access öffnet pixel nicht)');
t(oidc_user_allowed($app, user_load($A)) && !oidc_user_allowed($app, user_load($N)) && !oidc_user_allowed($app, user_load($X)) && !oidc_user_allowed($app, user_load($ADM)),
    'OIDC-Anmeldung: nur mit Recht UND Verified 18+ (Admin ohne Verified 18+ → nein)');
set_setting('discord_nsfw_off', '1'); t(!oidc_user_allowed($app, user_load($A)), 'OIDC-Anmeldung während Not-Aus → nein'); set_setting('discord_nsfw_off', '');
$set2fa(''); t(setting('oidc_require_2fa', '0') === '0' && !oidc_user_allowed($app, user_load($A)), 'OIDC-Anmeldung Darkroom ohne Zwei-Faktor → nein (auch ohne oidc_require_2fa)'); $set2fa($TOTP);
$oa = (string)file_get_contents($root . '/oauth.php');
t(str_contains($oa, "dr_2fa_reason(user_load((int)\$u['id']) ?: \$u, true)"), 'oauth.php: Darkroom verlangt, dass DIESE Anmeldung mit zweitem Faktor lief');
$subs = oidc_darkroom_allowed_subs(); $blk = oidc_darkroom_blocked_subs();
t(in_array((string)$A, $subs, true) && !array_intersect([(string)$N, (string)$X, (string)$B, (string)$I, (string)$E], $subs), 'Abgleich: erlaubt nur Recht + Verified 18+');
t(!array_diff([(string)$N, (string)$B, (string)$I, (string)$E], $blk) && !in_array((string)$A, $blk, true) && !in_array((string)$X, $blk, true),
    'Abgleich: sofort gesperrt = ohne Verified 18+, gebannt, gesperrt, abgelaufen (ohne Recht nur mit Grenze je Lauf)');
set_setting('discord_nsfw_off', '1'); t(in_array((string)$A, oidc_darkroom_allowed_subs(), true), 'Abgleich während Not-Aus sperrt keine Konten (die Wache schließt die Instanz)'); set_setting('discord_nsfw_off', '');
// ---------- Eintrag „🔞 Darkroom“ (Menü + 18+-Startseite): nur mit derselben Prüfung wie das Tor, sonst gar nicht im HTML ----------
require_once $root . '/inc/modules/medien_nsfw.php';
sitenav_service_urls(true);
$PL = auth_create('drp' . $tag, 'Test-Passwort-123!', $RX, 'Paul');                       // normales Konto
$Z = auth_create('drz' . $tag, 'Test-Passwort-123!', $R, 'Zoe'); $mkv($Z, false);         // Recht + Verified, aber eigener NSFW-Schalter aus
$durl = sitenav_service_urls()['darkroom'];
$vis = function (?int $uid) { $u = $uid ? user_load($uid) : null; $nav = sitenav_model($u); $in = false;
    foreach ($nav['groups'] as [, , , $items]) foreach ($items as $i) if (($i['key'] ?? '') === '@darkroom') $in = true;
    return [dr_link_url($u), $in, medien_darkroom_html($u)]; };
t($durl === 'https://darkroom.site.test/', 'Darkroom eingerichtet (Adresse aus der OIDC-App)');
[$l, $in, $h] = $vis($A);
t($l === $durl && $in && str_contains($h, 'href="https://darkroom.site.test/"') && str_contains($h, '18+ Darkroom öffnen'), 'Recht + Verified 18+: Eintrag im Menü und auf der 18+-Startseite');
foreach (['Gast' => null, 'normales Konto' => $PL, 'Verified ohne Recht' => $X, 'Recht ohne Verified' => $N, 'NSFW-Schalter des Kontos aus' => $Z, 'gebannt' => $B, 'Admin ohne Recht' => $ADM] as $who => $uid) {
    [$l, $in, $h] = $vis($uid);
    t($l === '' && !$in && $h === '', "$who: kein Darkroom-Eintrag (weder Menü noch 18+-Startseite)");
}
set_setting('discord_nsfw_off', '1'); [$l, $in, $h] = $vis($A); set_setting('discord_nsfw_off', '');
t($l === '' && !$in && $h === '', 'Panik/Not-Aus an: Eintrag weg (auch mit Recht + Verified 18+)');
set_setting('maintenance', '1'); [$l] = $vis($A); set_setting('maintenance', '0'); t($l === '', 'Wartung: Eintrag weg');
$sv = setting('darkroom_oidc_client', ''); set_setting('darkroom_oidc_client', ''); sitenav_service_urls(true); [$l, $in, $h] = $vis($A); set_setting('darkroom_oidc_client', $sv); sitenav_service_urls(true);
t($l === '' && !$in && $h === '', 'Darkroom nicht eingerichtet: kein Eintrag');
$px = (string)file_get_contents($root . '/server/module/66-pixelfed.sh');
t(preg_match("/^PXF_RULES='(.*)'$/m", $px, $mm) === 1 && str_contains($mm[1], 'Für verifizierte Erwachsene gibt es einen eigenen, geschützten Bereich über die GhostID.') && stripos($mm[1], 'darkroom') === false,
    'Pixelfed (jugendfrei): nur der allgemeine Hinweis in Regel 1 – kein Name, kein Link');
t(oidc_darkroom_client_remove() && setting('darkroom_oidc_client', '') === '', 'OIDC-App entfernbar');
// RootAdmin → Darkroom-Admin (#62, tools/sso-admin.php subs --dienst=darkroom): nur mit darkroom.access UND Verified 18+ (gleiche Prüfung wie der Abgleich)
$argv0 = $argv[0] ?? ''; require_once $root . '/tools/sso-admin.php';
$nm = fn(int $id) => (string)user_load($id)['username'];
$su = ssoa_subs(implode("\n", [$nm($A), $nm($N), $nm($X), $nm($B), $nm($ADM), 'gibtsnicht']), 'darkroom');
t(array_values($su) === [(string)$A], 'RootAdmin → Darkroom-Admin nur mit darkroom.access + Verified 18+ (ohne 18+, ohne Recht, gebannt, Admin ohne Recht: nein)');
set_setting('discord_nsfw_off', '1'); t(array_values(ssoa_subs($nm($A), 'darkroom')) === [(string)$A], 'Not-Aus entzieht keine Admin-Rechte (die Wache schließt die Instanz)'); set_setting('discord_nsfw_off', '');
t(ssoa_subs($nm($A), 'pixelfed') === [] && SSOA_NAMES['darkroom'] === 'Darkroom' && SSOA_NAMES['pixelfed'] === 'Pixelfed', 'Pixelfed verlangt pixelfed.access (darkroom.access reicht dort nicht); Namen fürs Protokoll');
// 💬 RootAdmin → Synapse-Admin (Besitzerin 2026-12-13, Entscheidung „A“): chat.access UND Darkroom-Tor (dr_deny_reason) UND Zwei-Faktor – sonst nie
t(OIDC_SERVICE_APPS['matrix'][2] === 'chat.access', 'GhostChat: Recht chat.access');
$RC = $mkrole(['chat.access', 'darkroom.access']); $RCX = $mkrole(['chat.access']);
$MA = auth_create('drma' . $tag, 'Test-Passwort-123!', $RC, 'Mara'); $mkv($MA);                       // alles erfüllt
$MN = auth_create('drmn' . $tag, 'Test-Passwort-123!', $RC, 'Mino'); $mkv($MN);                       // ohne Zwei-Faktor
$MV = auth_create('drmv' . $tag, 'Test-Passwort-123!', $RC, 'Mavi');                                    // ohne Verified 18+
$MR = auth_create('drmr' . $tag, 'Test-Passwort-123!', $RCX, 'Mats'); $mkv($MR);                       // ohne darkroom.access (Sperre hart)
$MB = auth_create('drmb' . $tag, 'Test-Passwort-123!', $RC, 'Mila'); $mkv($MB);                        // gebannt
$MZ = auth_create('drmz' . $tag, 'Test-Passwort-123!', $RC, 'Moni'); $mkv($MZ, false);                 // Verified 18+, eigener NSFW-Schalter aus
foreach ([$MA, $MV, $MR, $MB, $MZ] as $id) $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $id]);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$MB, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$MB, time()]);
set_setting('darkroom_sperre', 'hart');
$msu = ssoa_subs(implode("\n", [$nm($MA), $nm($MN), $nm($MV), $nm($MR), $nm($MB), $nm($MZ), $nm($A), $nm($ADM)]), 'matrix');
t(array_values($msu) === [(string)$MA], 'GhostChat-Admin („A“): nur RootAdmins mit chat.access + Verified 18+ + Zwei-Faktor (+ darkroom.access bei Sperre hart) – ohne 2FA, ohne 18+, NSFW-Schalter aus, gebannt, ohne chat.access: nie');
set_setting('discord_nsfw_off', '1'); t(array_values(ssoa_subs($nm($MA), 'matrix')) === [(string)$MA], 'GhostChat-Admin: Not-Aus allein entzieht nicht (GhostChat ist dann ohnehin zu)'); set_setting('discord_nsfw_off', '');
set_setting('darkroom_sperre', 'weich'); t(array_values(ssoa_subs($nm($MR) . "\n" . $nm($MN), 'matrix')) === [(string)$MR], 'GhostChat-Admin bei Sperre weich: ohne darkroom.access ja, ohne Zwei-Faktor weiter nein'); set_setting('darkroom_sperre', 'hart');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['', $MA]); t(ssoa_subs($nm($MA), 'matrix') === [], 'GhostChat-Admin: Zwei-Faktor abgeschaltet → beim nächsten Abgleich kein Admin mehr');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $MA]);

// ---------- 🔞 Sperre hart|weich (Besitzerin 2026-12-13) ----------
// hart (Standard) = Recht darkroom.access nötig; weich = ohne Recht – Verified 18+ (eigener NSFW-Schalter), Zwei-Faktor, Bann, Not-Aus gelten IMMER
set_setting('darkroom_sperre', '');
t(dr_sperre() === 'hart' && dr_perm_needed(), 'Sperre: ohne Einstellung „hart“ (Standard = bisheriges Verhalten)');
set_setting('darkroom_sperre', 'WEICH'); t(dr_sperre() === 'hart', 'Sperre: unbekannter Wert → „hart“ (fail closed)');
t(throws(fn() => dr_sperre_set('offen', null, 'Test'), '/hart.*weich/') && dr_sperre() === 'hart', 'Sperre: nur hart|weich');
set_setting('darkroom_sperre', 'hart');
$setSperre = function (string $m) use ($uOwn) { dr_sperre_set($m, $uOwn, 'Test'); sitenav_service_urls(true); };
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $X]);   // Xaver: Verified 18+, Zwei-Faktor, OHNE Recht
$NT = auth_create('drnt' . $tag, 'Test-Passwort-123!', $RX, 'Nils'); $mkv($NT);         // Verified 18+, ohne Recht, OHNE Zwei-Faktor
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $N]);   // Nora: Recht, Zwei-Faktor, aber kein Verified 18+
$c1 = oidc_darkroom_client($red); $app = oa_app_by_client($c1['client_id']); sitenav_service_urls(true);
// hart: ohne Recht → nein (Tor, OIDC, Link, Abgleich, Admin)
t($why($X) === 'recht' && !oidc_user_allowed($app, user_load($X)) && dr_link_url(user_load($X)) === '' && !in_array((string)$X, oidc_darkroom_allowed_subs(), true)
    && ssoa_subs($nm($X), 'darkroom') === [], 'hart: Verified 18+ ohne Recht → kein Einlass, keine OIDC-Anmeldung, kein Link, nicht im Abgleich, nie Admin');
$setSperre('weich');
$au = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Darkroom: Sperre hart → weich' AND level = 'security'")->fetchColumn();
t(dr_sperre() === 'weich' && setting('darkroom_sperre', '') === 'weich' && $au >= 1, 'Umschalten hart → weich gespeichert + Audit-Log (security)');
t($why($X) === '' && $why($X, true) === '', 'weich: Verified 18+ ohne Recht → Einlass (Tor + Abgleich)');
t($why($N) === 'alter' && $why($PL) === 'alter' && $why($Z) === 'alter', 'weich: ohne Verified 18+ (oder eigener NSFW-Schalter aus) → nein – Verified 18+ fällt nie weg');
t($why($B) === 'gebannt' && $why($I) === 'gesperrt' && $why($E) === 'abgelaufen', 'weich: gebannt/gesperrt/abgelaufen → nein');
set_setting('discord_nsfw_off', '1'); t($why($X) === 'panik', 'weich: Not-Aus → nein'); set_setting('discord_nsfw_off', '');
set_setting('maintenance', '1'); t($why($X) === 'wartung', 'weich: Wartung → nein'); set_setting('maintenance', '0');
$pvx = user_load($X); $pvx['preview'] = 1; t(dr_deny_reason($pvx) === 'vorschau', 'weich: „Ansicht als Rolle“ → nein');
// Zwei-Faktor bleibt Pflicht (Ausstellen + OIDC + Neu-Prüfung)
t(dr_2fa_reason(user_load($NT)) === 'zweifaktor' && !oidc_user_allowed($app, user_load($NT)), 'weich: ohne Zwei-Faktor → keine OIDC-Anmeldung, kein Einlass (Zwei-Faktor fehlt)');
$wsx = bin2hex(random_bytes(16));
$db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute([$wsx, $X, '127.0.0.1', 'test']);
$saveS = $_SESSION;
$_SESSION = ['auth' => ['uid' => $X, 'sid' => $wsx, 'version' => 1, 'last' => time(), 'factors' => ['password', 'totp'], 'rec' => false]];
t(dr_issue_reason(user_load($X)) === '', 'weich: Ausstellen für Verified 18+ ohne Recht mit Zwei-Faktor-Anmeldung → ja');
$_SESSION['auth']['factors'] = ['password']; t(dr_issue_reason(user_load($X)) !== '', 'weich: Anmeldung ohne zweiten Faktor → kein Ticket');
$_SESSION = $saveS;
t(dr_revalidate($NT, '', null) !== '', 'weich: Neu-Prüfung ohne Zwei-Faktor/Sitzung → raus');
// OIDC (App „darkroom“) – gleiche Prüfung wie das Tor
t(oidc_user_allowed($app, user_load($X)) && !oidc_user_allowed($app, user_load($N)) && !oidc_user_allowed($app, user_load($B)) && !oidc_user_allowed($app, user_load($PL)),
    'weich: OIDC nur mit Verified 18+ + Zwei-Faktor (ohne Recht ja; ohne 18+, gebannt, normales Konto: nein)');
t(!oidc_user_allowed(oa_app_by_client($pxf['client_id']), user_load($X)), 'weich gilt nur für den Darkroom – die SFW-App „pixelfed“ verlangt weiter pixelfed.access');
// Link (Menü + 18+-Startseite)
[$l, $in, $h] = $vis($X); t($l === $durl && $in && $h !== '', 'weich: Link für Verified 18+ ohne Recht (Menü + 18+-Startseite)');
foreach (['Gast' => null, 'normales Konto' => $PL, 'Recht ohne Verified' => $N, 'NSFW-Schalter aus' => $Z, 'gebannt' => $B] as $who => $uid) { [$l, $in, $h] = $vis($uid); t($l === '' && !$in && $h === '', "weich, $who: kein Darkroom-Link"); }
// Abgleich + Admin
t(in_array((string)$X, oidc_darkroom_allowed_subs(), true) && !in_array((string)$N, oidc_darkroom_allowed_subs(), true) && in_array((string)$N, oidc_darkroom_blocked_subs(), true),
    'weich: Abgleich erlaubt Verified 18+ ohne Recht; ohne 18+ sofort gesperrt');
t(array_values(ssoa_subs($nm($X) . "\n" . $nm($N) . "\n" . $nm($B), 'darkroom')) === [(string)$X], 'weich: Darkroom-Admin nur RootAdmins mit Verified 18+ (ohne 18+/gebannt nie)');
// Tor-Sitzungen beim Umschalten
$svX = dr_user_sv($X); $svA = dr_user_sv($A);
$ckX = [DR_COOKIE => dr_session_create($X, $wsx, (int)$svX)]; $ckA = [DR_COOKIE => dr_session_create($A, $wsid, (int)$svA)];
[$c1] = dr_tor('pruefen', $srv(), $ckX, [], time() + 1); [$c2] = dr_tor('pruefen', $srv(), $ckA, [], time() + 1);
t($c1 === 204 && $c2 === 204, 'weich: Tor-Sitzung ohne Recht (Xaver) und mit Recht (Anna) gültig');
$setSperre('hart');
[$c1] = dr_tor('pruefen', $srv(), $ckX, [], time() + 2); [$c2] = dr_tor('pruefen', $srv(), $ckA, [], time() + 2);
[$c3] = dr_tor('pruefen', $srv(), $ckX, [], time() + 3);
t($c1 === 401 && $c3 === 401 && $c2 === 204, 'weich → hart: Sitzung ohne Recht endet bei der nächsten Anfrage (ohne 2 min Wartezeit), mit Recht bleibt');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Darkroom: Sperre weich → hart'")->fetchColumn() >= 1, 'weich → hart im Audit-Log');
$setSperre('weich');
[$c2] = dr_tor('pruefen', $srv(), $ckA, [], time() + 4); t($c2 === 204, 'hart → weich beendet keine Sitzung');
// Zentrale: nur die Besitzerin (gleiche Prüfung wie die manuelle 18+-Vergabe) + Passwort/2FA
require_once $root . '/inc/admin/darkroom_card.php';
$saveS = $_SESSION;
t(throws(fn() => admin_darkroom_sperre_post(user_load($ADM), ['sperre' => 'hart']), '/nur die Besitzerin/') && dr_sperre() === 'weich', 'Zentrale: Admin (nicht Besitzerin) kann die Sperre nicht umschalten');
$pvo = user_load($owner); $pvo['preview'] = 1;
t(throws(fn() => admin_darkroom_sperre_post($pvo, ['sperre' => 'hart']), '/nur die Besitzerin/') && dr_sperre() === 'weich', 'Zentrale: Besitzerin in „Ansicht als Rolle“ → abgelehnt');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Darkroom: Sperre umschalten abgelehnt'")->fetchColumn() >= 2, 'abgelehnte Versuche im Audit-Log');
$_SESSION = [];
t(throws(fn() => admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'hart']), '/ohne zweiten Faktor|Zwei-Faktor/') && dr_sperre() === 'weich', 'Zentrale: Besitzerin ohne 2FA-Anmeldung → abgelehnt');
test_2fa_session((int)($owner));
t(throws(fn() => admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'zu'])) && dr_sperre() === 'weich', 'Zentrale: ungültiger Wert → abgelehnt');
$msg = admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'hart']);
t(dr_sperre() === 'hart' && str_contains($msg, 'hart'), 'Zentrale: Besitzerin (bestätigt) schaltet auf hart – sofort, ohne Geräte-Freigabe (Schutz steigt)');
// hart → weich (Schutz sinkt): zusätzlich Geräte-Freigabe der Besitzerin (Leitung 2026-12-13, Muster age_grant)
require_once $root . '/inc/modules/admindev.php';
$apState = function (string $state, array $fps) { file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false,
    'approvers' => ['state' => $state, 'count' => count($fps), 'fps' => $fps, 'error' => $state === 'fehler' ? 'kaputt' : '']])); };
$drRows = fn() => $db->query("SELECT * FROM admin_approvals WHERE action = 'darkroom_weich' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
@unlink(SV_DIR . '/status.json');
t(throws(fn() => admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'weich']), '/Gerät/') && dr_sperre() === 'hart' && !$drRows(),
    'hart → weich ohne eingetragenes Freigabe-Gerät → abgelehnt (bleibt hart, keine Anfrage) – nur root im Terminal');
$apState('fehler', []);
t(throws(fn() => admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'weich']), '/fehlerhaft/') && dr_sperre() === 'hart', 'hart → weich mit fehlerhafter Geräte-Liste → abgelehnt (fail closed)');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Darkroom: Sperre weich abgelehnt' AND level = 'security'")->fetchColumn() >= 2, 'abgelehnte „weich“-Versuche im Audit-Log');
$mkKey = function () { $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $pem = openssl_pkey_get_details($k)['key'];
    return [$k, base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)))]; };
[$kO, $pubO] = $mkKey(); [$kA, $pubA] = $mkKey(); [$kX, $pubX] = $mkKey();
$fpO = adm_key_fp($pubO); $fpA = adm_key_fp($pubA);
$devO = ['id' => 901, 'user_id' => $owner, 'pubkey' => $pubO, 'key_fp' => $fpO, 'kind' => 'phone', 'name' => 'T-Besitzerin'];
$devA = ['id' => 902, 'user_id' => $ADM, 'pubkey' => $pubA, 'key_fp' => $fpA, 'kind' => 'phone', 'name' => 'T-Admin'];
$sigOf = function ($key, array $r) { openssl_sign(fg_canonical((string)$r['rid'], (string)$r['job_id'], (string)$r['action'], (string)$r['arg'], (string)$r['requester'], (int)$r['expires']), $sg, $key, OPENSSL_ALGO_SHA256); return base64_encode($sg); };
$apState('an', [$fpO, $fpA]);
$msg = admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'weich']);
$rq = $drRows()[0] ?? null;
t(str_contains($msg, 'Admin-App') && dr_sperre() === 'hart' && $rq && $rq['status'] === 'offen' && $rq['arg'] === 'weich' && (int)$rq['self_req'] === 1 && (int)$rq['requester_id'] === $owner
    && !glob(SV_DIR . '/requests/*.json'), 'hart → weich mit Freigabe-Gerät → nur Anfrage „darkroom_weich“ (noch hart, kein Auftrag für den Agent)');
t(str_contains(admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'weich']), 'wartet schon') && count($drRows()) === 1, 'zweite Anfrage → keine doppelte');
$uoP = user_load($owner); $uoP['permissions'][] = 'system.manage';
t(str_contains(sv_darkroom_card($uoP, null), 'Anfrage „weich“'), 'Zentrale zeigt die offene Anfrage');
t(throws(fn() => fg_decide(user_load($ADM), $devA, $rq['rid'], true, $sigOf($kA, $rq)), '/nur die Besitzerin/') && dr_sperre() === 'hart', 'Gerät eines anderen Admins kann „weich“ nicht bestätigen');
t(throws(fn() => fg_decide(user_load($owner), $devA, $rq['rid'], true, $sigOf($kA, $rq)), '/nur die Besitzerin/') && dr_sperre() === 'hart', 'Besitzerin mit fremdem Gerät → abgelehnt');
t(throws(fn() => fg_decide(user_load($owner), $devO, $rq['rid'], true, $sigOf($kX, $rq)), '/Signatur/') && dr_sperre() === 'hart', 'falsche Signatur → abgelehnt, bleibt hart');
$apState('an', [$fpA]);
t(throws(fn() => fg_decide(user_load($owner), $devO, $rq['rid'], true, $sigOf($kO, $rq)), '/nicht als Freigabe-Gerät/') && dr_sperre() === 'hart', 'Gerät nicht in der Liste von root → abgelehnt');
$apState('an', [$fpO, $fpA]);
$rqH = $rq; $rqH['arg'] = 'hart';
t(throws(fn() => fg_decide(user_load($owner), $devO, $rq['rid'], true, $sigOf($kO, $rqH)), '/Signatur/') && dr_sperre() === 'hart', 'Signatur über anderes Argument passt nicht');
$res = fg_decide(user_load($owner), $devO, $rq['rid'], true, $sigOf($kO, $rq));
$rq2 = $db->query("SELECT * FROM admin_approvals WHERE rid = '" . $rq['rid'] . "'")->fetch(PDO::FETCH_ASSOC);
t(!empty($res['ok']) && dr_sperre() === 'weich' && $rq2['status'] === 'freigegeben' && $rq2['agent_state'] === 'angewendet' && $rq2['key_fp'] === $fpO
    && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Darkroom: Sperre hart → weich' AND detail LIKE '%Geräte-Freigabe%'")->fetchColumn() >= 1,
    'Besitzerin bestätigt auf ihrem Gerät → weich (Audit mit Gerät)');
t(throws(fn() => fg_decide(user_load($owner), $devO, $rq['rid'], true, $sigOf($kO, $rq)), '/schon/'), 'Freigabe gilt nur einmal');
admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'hart']);
admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'weich']); $rq3 = $drRows()[0];
admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'hart']);
$rq3b = $db->query("SELECT status FROM admin_approvals WHERE rid = '" . $rq3['rid'] . "'")->fetchColumn();
t(dr_sperre() === 'hart' && $rq3b === 'abgelehnt' && throws(fn() => fg_decide(user_load($owner), $devO, $rq3['rid'], true, $sigOf($kO, $rq3)), '/schon/') && dr_sperre() === 'hart',
    'auf hart schalten bricht offene „weich“-Anfragen ab – spätere Bestätigung wirkt nicht');
$fake = fg_create(user_load($owner), FG_DR_ACTION, 'offen', true);
t(throws(fn() => fg_decide(user_load($owner), $devO, $fake['rid'], true, $sigOf($kO, $fake)), '/Ungültige Angabe/') && dr_sperre() === 'hart', 'Anfrage mit anderem Argument als „weich“ schaltet nie');
t(throws(fn() => fg_request(user_load($ADM) + ['permissions' => ['system.manage']], FG_DR_ACTION, 'weich'), '/Unbekannter Auftrag|RootAdmin/'), 'kein anderer Weg: normale Freigabe-Anfrage „darkroom_weich“ → abgelehnt');
$ownApp = fn(int $uid) => array_column(array_filter(fg_open(), fn($r) => (string)$r['action'] !== FG_DR_ACTION || $uid === adm_owner_id()), 'action');
admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'weich']);
t(in_array(FG_DR_ACTION, $ownApp($owner), true) && !in_array(FG_DR_ACTION, $ownApp($ADM), true) && str_contains((string)file_get_contents($root . '/inc/modules/admindev.php'), '[FG_AGE_ACTION, FG_DR_ACTION'),
    'Admin-App: „weich“-Anfrage sieht nur die Besitzerin');
admin_darkroom_sperre_post(user_load($owner), ['sperre' => 'hart']);
@unlink(SV_DIR . '/status.json');
$_SESSION = $saveS;
// Registrierung: „offen“ nur bei Sperre weich (hart → wirkt als „pruefung“, Wunsch bleibt); ohne Mail immer aus
$rm = ['aus|hart|1' => 'aus', 'aus|weich|1' => 'aus', 'pruefung|hart|1' => 'pruefung', 'pruefung|weich|1' => 'pruefung', 'offen|weich|1' => 'offen', 'offen|hart|1' => 'pruefung',
       'offen|weich|0' => 'aus', 'pruefung|hart|0' => 'aus', 'quatsch|weich|1' => 'aus'];
$okr = true; foreach ($rm as $k => $w) { [$a1, $a2, $a3] = explode('|', $k); if (dr_reg_effective($a1, $a2, $a3 === '1') !== $w) { $okr = false; echo "   $k → " . dr_reg_effective($a1, $a2, $a3 === '1') . "\n"; } }
t($okr, 'Registrierung wirksam: offen nur bei weich (hart → pruefung), aus bleibt aus, ohne Mailversand aus');
$uo = user_load($owner); $uo['permissions'][] = 'system.manage';
$cardH = sv_darkroom_card($uo, ['reg' => 'offen', 'reg_mail' => true]);
t(str_contains($cardH, 'hart – nur mit Recht') && str_contains($cardH, 'mit Prüfung') && str_contains($cardH, 'gespeichert: offen') && str_contains($cardH, 'sv_dr_sperre') && str_contains($cardH, 'auf „weich“'),
    'Zentrale (hart, gespeichert offen): wirksam „mit Prüfung“, Hinweis + Schalter für die Besitzerin');
$setSperre('weich');
$cardH = sv_darkroom_card($uo, ['reg' => 'offen', 'reg_mail' => true]);
t(str_contains($cardH, 'weich – ohne Recht') && str_contains($cardH, 'offen (jede Person') && !str_contains($cardH, 'gespeichert:'), 'Zentrale (weich, offen): Registrierung offen wirksam');
$ua = user_load($ADM); $ua['permissions'][] = 'system.manage'; $cardA = sv_darkroom_card($ua, ['reg' => 'aus', 'reg_mail' => false]);
t($cardA !== '' && !str_contains($cardA, 'sv_dr_sperre') && str_contains($cardA, 'nur die Besitzerin'), 'Zentrale: andere Admins sehen die Sperre, aber keinen Schalter');
t(sv_darkroom_card(user_load($PL), null) === '', 'Zentrale: ohne system.manage keine Karte');
$setSperre('hart');
t($why($X) === 'recht' && dr_link_url(user_load($X)) === '', 'zurück auf hart: wieder nur mit Recht');
oidc_darkroom_client_remove(); sitenav_service_urls(true);

// ---------- Dateien ----------
$drt = (string)file_get_contents($root . '/tools/darkroom-oidc.php');
t((bool)preg_match("/cmd === 'remove'.*?dr_revoke_all\(\);\s*dr_sperre_set\('hart'/s", $drt), 'remove setzt die Sperre zurück auf „hart“ (Neu-Einrichtung = Standard)');
$gate = (string)file_get_contents($root . '/darkroom-gate.php');
t(str_contains($gate, 'HTTP_SEC_FETCH_SITE') && str_contains($gate, 'guard_post()') && str_contains($gate, 'csrf_field()') && str_contains($gate, "Referrer-Policy: same-origin")
    && str_contains($gate, 'dr_issue_reason($me)') && str_contains($gate, 'if (!dr_bind_ok($bind))') && str_contains($gate, 'dr_ticket_issue($me, current_session_id(), $ret, $c, $bind)') && str_contains($gate, "'/_gn_tor/einlass?t='"), 'darkroom-gate.php: CSRF-Schutz (Sec-Fetch-Site/Bestätigung), kein Referer, Prüfung vor dem Ticket');
t(in_array('darkroom-gate.php', PAGE_IGNORE, true), 'darkroom-gate.php erscheint in keinem Menü/Index');
$tor = (string)file_get_contents($root . '/tools/darkroom-tor.php');
t(str_contains($tor, "\$_SERVER['GN_DARKROOM_TOR']") && str_contains($tor, "http_response_code(404)") && str_contains($tor, "'pruefen' ? 403"), 'Tor-Script: nur mit Wert von nginx, Fehler → 403 (fail closed)');
$out = shell_exec('php ' . escapeshellarg($root . '/tools/darkroom-tor.php') . ' 2>&1; echo "rc=$?"');
t(str_contains((string)$out, 'rc=2'), 'Tor-Script auf der Kommandozeile → Abbruch');

rmrf($tmp);
echo "\ndarkroom_test ($engine): $n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
