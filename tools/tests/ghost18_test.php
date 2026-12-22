<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 Ghost18 E0 (inc/modules/ghost18.php, g18.php, Migration 20) – Grundlage der Testmatrix aus dem Plan (privates Repo admintools: docs/ghost18/).
 * EIN Tor g18_gate: nicht angemeldet, Vorschau, gesperrt, abgelaufen, gebannt, Dienst-/Bot-Konto, Wartung, Not-Aus (alle außer der Besitzerin),
 * ohne Recht ghost18.use, ohne Verified 18+, Ein-Klick-Privat, ohne 2FA UND ohne eigenes GhostVPN-Gerät, ohne Sitzung (API/Bot) → gesperrt;
 * Opt-in nötig (mit Volljährigkeit), Einwilligung je Funktion, Ausschalten/Widerruf gehen immer; Recht nur durch die Besitzerin, nie Gast/„Verified 18+“;
 * Anzeigename nur hinter dem Tor; Kopfzeilen/CSP; Texte der Besitzerin (Grok-JSON); Service-Worker-Ausschluss. Nur Attrappen.
 * E1: Übersicht/Zentrale nur mit Tor, Fremd-Bereiche nur bei offenem eigenen Tor (auch bei Not-Aus für die Besitzerin nie umgangen), Text-Gruppen.
 *   php tools/tests/ghost18_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/ghost18_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gng18-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true); define('VPN_FRONT_FILE', $tmp . '/front.key'); $FRONT = bin2hex(random_bytes(32)); file_put_contents(VPN_FRONT_FILE, $FRONT . "\n");   // Nachweis „über nginx“ (X-GN-Front) wie vom Root-Script
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true); mkdir($tmp . '/spool', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
define('VPN_JSON_TRUST_TEST', 1);
define('VPN_SPOOL', $tmp . '/spool');
$PUBLIC = '203.0.113.50';
$_SERVER['REMOTE_ADDR'] = $PUBLIC;
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/webauthn.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/ghostvpn.php';
require_once $root . '/inc/modules/ghost18.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting(G18_TEXT_SETTING, '');
$GLOBALS['__vpn_nomemo'] = 1;

// ---------- Migration 20 ----------
t(SITE_SCHEMA_VERSION >= 20 && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 20, 'Migration 20 gelaufen (' . $engine . ')');
t(!array_diff(['g18_optin', 'g18_consent'], db_tables($db)) && !array_diff(['user_id', 'adult_ok', 'on_at', 'updated'], db_columns($db, 'g18_optin'))
  && !array_diff(['user_id', 'feature', 'device', 'at'], db_columns($db, 'g18_consent')), 'Tabellen g18_optin + g18_consent mit allen Spalten');
$db->exec('DELETE FROM g18_consent'); $db->exec('DELETE FROM g18_optin');   // gleiche MySQL-Testdatenbank: frühere Läufe zählen nicht
$db->prepare('INSERT INTO g18_consent (user_id, feature, device, at) VALUES (?, ?, ?, ?)')->execute([999999, 'toys', 'web', 1]);
t(throws(fn() => $db->prepare('INSERT INTO g18_consent (user_id, feature, device, at) VALUES (?, ?, ?, ?)')->execute([999999, 'toys', 'web', 2])), 'Primärschlüssel (Konto, Funktion, Gerät) verhindert Doppel');
$db->exec('DELETE FROM g18_consent');

// ---------- Recht ghost18.use ----------
t(isset(PERMISSIONS[G18_PERM], ROLE_PERM_TITLES[G18_PERM]) && in_array(G18_PERM, ROLE_NSFW_PERMS, true) && in_array(G18_PERM, ROLE_OWNER_GRANT_PERMS, true)
  && str_contains(PERMISSIONS[G18_PERM][0], 'reicht nie'), 'Recht ghost18.use: Kurztitel, 18+-Recht, nur die Besitzerin vergibt, „allein reicht nie“');
t(!in_array(G18_PERM, role_permissions(1, true), true), 'Systemrolle (Admin) hat ghost18.use nie von selbst');
t(!in_array(G18_PERM, ROLE_GUEST_SAFE_PERMS, true) && !isset(roles_access_perms()[G18_PERM]), 'nie Gast-Recht, nie im Reiter „Zugang“');
// EIN Tresor: Recht „dauerhaft offen“ (Besitzerin 2026-12-19)
t(G18V_PERM_DAUER === 'ghost18.vault_dauerauf' && isset(PERMISSIONS[G18V_PERM_DAUER], ROLE_PERM_TITLES[G18V_PERM_DAUER]) && in_array(G18V_PERM_DAUER, ROLE_NSFW_PERMS, true)
  && in_array(G18V_PERM_DAUER, ROLE_OWNER_GRANT_PERMS, true) && !in_array(G18V_PERM_DAUER, role_permissions(1, true), true) && !in_array(G18V_PERM_DAUER, ROLE_GUEST_SAFE_PERMS, true)
  && !isset(roles_access_perms()[G18V_PERM_DAUER]), 'Recht ghost18.vault_dauerauf: Katalog + Kurztitel, 18+-Recht, nur die Besitzerin vergibt, nie Systemrolle/Gast/Zugang');
$guest = roles_guest_row();
if ($guest) {
    $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([(int)$guest['id'], G18_PERM]);
    t(!in_array(G18_PERM, roles_guest_permissions(true), true), 'Gast-Rolle: auch ein eingetragenes ghost18.use wirkt nie');
    $db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([(int)$guest['id'], G18_PERM]); roles_guest_permissions(true);
}

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $TOTP = 'JBSWY3DPEHPK3PXP';   // nur Testwerte
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('g18own' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $owner]);
$ADM = auth_create('g18adm' . $tag, $PW, 1, 'Admin');
$uOwn = user_load($owner); $uAdm = user_load($ADM);
t($owner > 0 && $owner !== $ADM && acc18_is_owner($uOwn) && !acc18_is_owner($uAdm), 'Testaufbau: Besitzerin + Admin-Konto');
$mkrole = function (array $perms) use ($db) { static $i = 0; $i++; $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['G18T' . $i . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$RT = $mkrole(['media.browse']);
t(throws(fn() => roles_set_perms($uAdm, $RT, ['media.browse', G18_PERM]), '/nur die Besitzerin/') && !in_array(G18_PERM, role_permissions($RT), true), 'Admin kann ghost18.use keiner Rolle geben');
roles_set_perms($uOwn, $RT, ['media.browse', G18_PERM]);
t(in_array(G18_PERM, role_permissions($RT), true), 'Besitzerin vergibt ghost18.use');
$v18 = role_by_slug('verified18');
if ($v18) t(throws(fn() => roles_set_perms($uOwn, (int)$v18['id'], [G18_PERM])), 'Rolle „Verified 18+“ kann ghost18.use nie geben');

$R = $mkrole([G18_PERM]); $RX = $mkrole(['media.browse']);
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
$totp = fn(int $uid) => $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $uid]);
$A = auth_create('g18a' . $tag, $PW, $R, 'Anna');    $vaA = $mkv($A); $totp($A);    // alles erfüllt
$N = auth_create('g18n' . $tag, $PW, $R, 'Nora');    $totp($N);                     // Recht, kein Verified 18+
$X = auth_create('g18x' . $tag, $PW, $RX, 'Xaver');  $mkv($X); $totp($X);           // Verified 18+, kein Recht
$S = auth_create('g18s' . $tag, $PW, $R, 'Sven');    $mkv($S); $totp($S);           // Dienst-Konto (Kennzeichen)
$BOT = auth_create('g18bot' . $tag, $PW, $R, 'Helfer Bot'); $mkv($BOT); $totp($BOT); // Bot am Namen
$V = auth_create('g18v' . $tag, $PW, $R, 'Vera');    $mkv($V);                      // kein 2FA, aber eigenes GhostVPN-Gerät
$W = auth_create('g18w' . $tag, $PW, $R, 'Wim');     $mkv($W);                      // kein 2FA, kein GhostVPN
$B = auth_create('g18b' . $tag, $PW, $R, 'Bea');     $mkv($B); $totp($B);
$I = auth_create('g18i' . $tag, $PW, $R, 'Ida');     $mkv($I); $totp($I);
$E = auth_create('g18e' . $tag, $PW, $R, 'Emil');    $mkv($E); $totp($E);
$mkv($owner); $totp($owner); $mkv($ADM); $totp($ADM);
acc18_service_col(); $db->prepare('UPDATE users SET service_account = 1 WHERE id = ?')->execute([$S]);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$I]);
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 3600), $E]);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$B, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$B, time()]);
// GhostVPN: Veras Gerät 10.77.0.2 (an ihr Konto gebunden)
$pub = fn(string $c) => substr(base64_encode(str_repeat($c, 32)), 0, 42) . 'A=';
file_put_contents(VPN_JSON, json_encode(['v' => 1, 'installed' => true, 'time' => time(), 'port' => 51820, 'endpoint' => 'site.test:51820', 'peers' => [
    ['name' => 'vera-handy', 'konto_id' => $V, 'konto' => 'vera', 'ip4' => '10.77.0.2', 'ip6' => 'fd47:6e76:706e::2', 'profil' => 'split', 'pub' => $pub('a'), 'created' => time(), 'handshake' => time()],
    ['name' => 'wim-pc', 'konto_id' => $A, 'konto' => 'anna', 'ip4' => '10.77.0.3', 'pub' => $pub('b'), 'created' => time(), 'handshake' => 0]]]));
vpn_state(true);

// Sitzung der Webseite simulieren: Konto, Faktoren dieser Anmeldung, Sitzungs-ID
$as = function (int $uid, array $factors = ['totp'], bool $sid = true) { $_SESSION['auth'] = ['uid' => $uid, 'factors' => $factors] + ($sid ? ['sid' => 'sid' . $uid] : []); };
$gate = function (int $uid, array $factors = ['totp']) use ($as) { $as($uid, $factors); return g18_gate_base(user_load($uid)); };

// ---------- Tor (ohne Opt-in) ----------
t(g18_gate(null) === 'login' && g18_gate_base(null) === 'login', 'nicht angemeldet → login');
t($gate($A) === '', 'alles erfüllt (Recht + Verified 18+ + NSFW + 2FA dieser Anmeldung + Sitzung) → Konto-Tor offen');
t($gate($N) === 'alter', 'Recht ohne Verified 18+ → gesperrt');
t($gate($X) === 'recht', 'Verified 18+ ohne Recht → gesperrt');
t($gate($ADM) === 'recht', 'Admin (Systemrolle) mit Verified 18+ ohne Recht → gesperrt');
t($gate($S) === 'dienst', 'Dienst-Konto (Kennzeichen) → gesperrt');
t($gate($BOT) === 'dienst', 'Bot-Konto (Name) → gesperrt');
t($gate($B) === 'gebannt', 'gebannt → gesperrt');
t($gate($I) === 'gesperrt', 'gesperrt (inaktiv) → gesperrt');
t($gate($E) === 'abgelaufen', 'abgelaufen → gesperrt');
$as($A); $pv = user_load($A); $pv['preview'] = 5;
t(g18_gate_base($pv) === 'vorschau', '„Ansicht als Rolle“ → gesperrt');
$as($A, ['totp'], false);
t(g18_gate_base(user_load($A)) === 'login', 'ohne Sitzung der Webseite (API-Schlüssel, Bot, CLI) → gesperrt');
$as($ADM); t(g18_gate_base(user_load($A)) !== '', 'Sitzung eines anderen Kontos zählt nie');
t(in_array($gate($A, []), ['sicherheit', 'zweifaktor_anmeldung'], true), 'Anmeldung ohne zweiten Faktor (2FA eingerichtet) → gesperrt');
// ohne 2FA und ohne GhostVPN / mit eigenem GhostVPN-Gerät
$at = function (string $ip, array $h = []) { foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $k) unset($_SERVER[$k]); $_SERVER['REMOTE_ADDR'] = $ip; $_SERVER['HTTP_X_REAL_IP'] = $ip; $_SERVER['HTTP_X_GN_FRONT'] = $GLOBALS['FRONT']; foreach ($h as $k => $v) $_SERVER[$k] = $v; };   // wie hinter nginx
$at($PUBLIC);
t($gate($W, []) === 'zweifaktor', 'ohne 2FA und ohne GhostVPN → gesperrt (zweifaktor)');
t($gate($V, []) === 'zweifaktor', 'ohne 2FA, GhostVPN-Konto, aber Anfrage aus dem Internet → gesperrt');
$at('10.77.0.2');
t($gate($V, []) === '', 'ohne 2FA, Anfrage über das EIGENE GhostVPN-Gerät → zweiter Faktor erfüllt');
t($gate($W, []) === 'zweifaktor', 'fremdes GhostVPN-Gerät zählt nie für ein anderes Konto');
$at($PUBLIC, ['HTTP_X_FORWARDED_FOR' => '10.77.0.2']);
t($gate($V, []) === 'zweifaktor', 'X-Forwarded-For mit VPN-Adresse zählt nie (nur REMOTE_ADDR)');
$at('10.77.0.2'); $db->prepare('INSERT INTO vpn_entzug (pub, name, konto_id, by_uid, ts) VALUES (?, ?, ?, ?, ?)')->execute([$pub('a'), 'vera-handy', $V, $owner, time()]);
t($gate($V, []) === 'zweifaktor', 'entzogenes GhostVPN-Gerät zählt nicht mehr');
$db->exec('DELETE FROM vpn_entzug'); $at($PUBLIC);
$db->prepare("UPDATE users SET sec_level = '2fa' WHERE id = ?")->execute([$V]); $at('10.77.0.2');
t($gate($V, []) === 'sicherheit', 'ausdrücklich gewählte Sicherheitsstufe 2FA: GhostVPN ersetzt die echten Faktoren nicht');
$db->prepare("UPDATE users SET sec_level = '' WHERE id = ?")->execute([$V]); $at($PUBLIC);
// Wartung, Not-Aus, Privat, NSFW aus
set_setting('maintenance', '1');
t($gate($A) === 'wartung' && $gate($owner) === 'wartung', 'Wartung → gesperrt (auch die Besitzerin)');
set_setting('maintenance', '0');
set_setting('discord_nsfw_off', '1');
t($gate($A) === 'panik', 'Not-Aus → gesperrt');
t($gate($owner) === '', 'Not-Aus: die Besitzerin bleibt drin (Klarstellung Besitzerin/Lead 2026-12-18)');
$as($owner); $pvo = user_load($owner); $pvo['preview'] = 5;
t(g18_gate_base($pvo) === 'vorschau', 'Not-Aus + Besitzerin in „Ansicht als Rolle“ → gesperrt');
set_setting('discord_nsfw_off', '');
t($gate($owner) === '', 'Besitzerin: Recht implizit, aber Verified 18+ + 2FA geprüft');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['', $owner]);
t($gate($owner, []) === 'zweifaktor', 'Besitzerin ohne 2FA/GhostVPN → gesperrt');
$totp($owner);
set_setting('nx_priv_' . strtolower($vaA), json_encode(['on' => true]));
t($gate($A) === 'alter', 'Ein-Klick-Privat → gesperrt');
set_setting('nx_priv_' . strtolower($vaA), '');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vaA]);
t($gate($A) === 'alter', 'eigener NSFW-Schalter aus → gesperrt');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vaA]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'manual', age_manual_until = ?, age_manual_by = '' WHERE vrc_id = ?")->execute([time() + 86400, $vaA]);
t($gate($A) === 'alter', 'manuelle Freigabe ohne „by“ → gesperrt');
nx_db()->prepare("UPDATE nexus_accounts SET age_manual_until = ?, age_manual_by = 'Besitzerin' WHERE vrc_id = ?")->execute([time() + 86400, $vaA]);
t($gate($A) === '', 'manuelle Freigabe (gültig, mit „by“) → offen');
nx_db()->prepare("UPDATE nexus_accounts SET age_manual_until = ? WHERE vrc_id = ?")->execute([time() - 10, $vaA]);
t($gate($A) === 'alter', 'manuelle Freigabe abgelaufen → gesperrt');
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vaA]);
$db->prepare('UPDATE users SET must_change_pw = 1 WHERE id = ?')->execute([$A]);
t($gate($A) === 'passwort', 'Passwortwechsel fällig → gesperrt');
$db->prepare('UPDATE users SET must_change_pw = 0 WHERE id = ?')->execute([$A]);
// 👑 RootAdmin (sv_superusers) hat durch den Status ALLE Rechte, auch ghost18.use – das Recht allein öffnet trotzdem nie (Verified 18+, 2FA/VPN, Not-Aus)
$SU = auth_create('g18su' . $tag, $PW, $RX, 'Sui');  $totp($SU);                    // RootAdmin ohne Verified 18+
$SV = auth_create('g18sv' . $tag, $PW, $RX, 'Svea'); $mkv($SV);                     // RootAdmin mit Verified 18+, ohne 2FA
file_put_contents(SV_SUPERUSERS_FILE, "# Liste (Test)\ng18su$tag\ng18sv$tag\n");
$as($SU);
t(roles_is_superuser(user_load($SU)) && in_array(G18_PERM, (array)user_load($SU)['permissions'], true), 'Testaufbau: RootAdmin hat ghost18.use durch den Status');
t(in_array(G18V_PERM_DAUER, (array)user_load($SU)['permissions'], true) && g18v_dauer_allowed(user_load($SU)) === false, 'RootAdmin hat ghost18.vault_dauerauf durch den Status – wirkt aber nur hinter dem vollen Tor');
t($gate($SU) === 'alter', 'RootAdmin ohne Verified 18+ → gesperrt (Recht allein reicht nie)');
t($gate($SV, []) === 'zweifaktor', 'RootAdmin mit Verified 18+, aber ohne 2FA/eigenes GhostVPN-Gerät → gesperrt');
$totp($SV);
t($gate($SV) === '', 'RootAdmin mit Verified 18+ und 2FA dieser Anmeldung → Konto-Tor offen');
set_setting('discord_nsfw_off', '1');
t($gate($SV) === 'panik', 'Not-Aus: RootAdmin ist nicht die Besitzerin → gesperrt');
set_setting('discord_nsfw_off', '');
unlink(SV_SUPERUSERS_FILE);

// ---------- Opt-in ----------
$as($A); $uA = user_load($A);
t(g18_gate($uA) === 'optin', 'ohne Opt-in → gesperrt (optin), Standard aus');
t(throws(fn() => g18_optin_set($uA, true, false), '/volljährig/') && !g18_optin_on($A), 'Einschalten ohne Volljährigkeits-Bestätigung → abgelehnt');
g18_optin_set($uA, true, true);
t(g18_optin_on($A) && g18_gate($uA) === '', 'Einschalten mit Bestätigung → Tor offen');
$as($N); t(throws(fn() => g18_optin_set(user_load($N), true, true), '/Verified 18\+/') && !g18_optin_on($N), 'Einschalten ohne Verified 18+ → abgelehnt');
$as($X); t(throws(fn() => g18_optin_set(user_load($X), true, true)) && !g18_optin_on($X), 'Einschalten ohne Recht → abgelehnt');
set_setting('discord_nsfw_off', '1'); $as($A);
t(g18_gate($uA) === 'panik', 'Not-Aus schlägt den Opt-in (gesperrt)');
set_setting('discord_nsfw_off', '');

// ---------- Einwilligungen ----------
t(g18_feature_reason($uA, 'overview') === '' && g18_feature_reason($uA, 'zentrale') === '' && g18_feature_reason($uA, 'sicherheit') === '', 'Übersicht/Zentrale/Sicherheit ohne Einwilligung');
t(g18_feature_reason($uA, 'toys') === 'einwilligung', 'Funktion ohne Einwilligung → gesperrt');
t(g18_feature_reason($uA, 'gibtsnicht') === 'unbekannt', 'unbekannter Bereich → gesperrt');
g18_consent_set($uA, 'toys', true);
t(g18_feature_reason($uA, 'toys') === '' && g18_feature_reason($uA, 'remote') === 'einwilligung', 'Einwilligung wirkt nur für die eine Funktion');
t(array_keys(g18_consent_list($A)) === ['toys'], 'Liste der Einwilligungen');
t(throws(fn() => g18_consent_set($uA, 'zentrale', true)), 'für Sicherheits-Bereiche gibt es keine Einwilligung');
set_setting('discord_nsfw_off', '1');
t(g18_feature_reason($uA, 'toys') === 'panik' && throws(fn() => g18_consent_set($uA, 'remote', true)), 'Not-Aus: trotz Einwilligung gesperrt, neue Einwilligung abgelehnt');
g18_consent_set($uA, 'toys', false);
t(!g18_consent_has($A, 'toys'), 'Widerruf geht auch bei Not-Aus (Schutz steigt)');
set_setting('discord_nsfw_off', '');
g18_consent_set($uA, 'toys', true); g18_consent_set($uA, 'fantasie', true);
$as($N); t(throws(fn() => g18_consent_set(user_load($N), 'toys', true)) && !g18_consent_has($N, 'toys'), 'Einwilligung ohne Tor → abgelehnt');
$as($A);
g18_optin_set($uA, false);
t(!g18_optin_on($A) && g18_consent_list($A) === [] && g18_gate($uA) === 'optin', 'Ausschalten löscht Opt-in UND alle Einwilligungen');
$as($N); g18_optin_set(user_load($N), false);
t(!g18_optin_on($N), 'Ausschalten geht immer (auch ohne Tor)');
$as($A); g18_optin_set($uA, true, true);

// ---------- ohne Recht: verborgene Seite (nicht gefunden), außer es gibt noch etwas zurückzunehmen ----------
$hid = (string)file_get_contents($root . '/inc/modules/ghost18.php'); $gp = (string)file_get_contents($root . '/g18.php');
t(str_contains($hid, "render_notice_page(404, '', 'Nicht gefunden', 'Diese Seite gibt es hier nicht.')") && substr_count($gp, 'g18_hidden_exit($me, $why, $box);') === 2, 'ohne Recht: g18.php antwortet wie eine verborgene Seite (404)');

// ---------- Anzeigename nur hinter dem Tor, Kopfzeilen, kein Inline-Code ----------
$neutral = '';
foreach (['login', 'vorschau', 'gesperrt', 'abgelaufen', 'gebannt', 'dienst', 'wartung', 'panik', 'recht', 'alter', 'passwort', 'sicherheit', 'zweifaktor', 'zweifaktor_anmeldung', 'optin', 'einwilligung', 'fehler', 'xyz'] as $w) {
    $neutral .= g18_render_neutral($w, true) . g18_reason_text($w);
}
$neutral .= g18_render_optin('Hinweis');
t(!str_contains($neutral, G18_DISPLAY) && str_contains($neutral, '18+ ***'), 'neutrale Seiten + Opt-in: nie der Anzeigename, nur „18+ ***“/Ghost18');
$as($N);
$shellN = g18_render_shell(['me' => user_load($N), 's' => 'overview']);
t(!str_contains($shellN, G18_DISPLAY), 'Seite hinter dem Tor ohne Tor (fail closed) → neutral, kein Anzeigename');
$as($A);
$shell = g18_render_shell(['me' => $uA, 's' => 'overview', 'consents' => g18_consent_list($A)]);
t(str_contains($shell, G18_DISPLAY) && str_contains($shell, 'hs-side') && str_contains($shell, 'sz-xl') && str_contains($shell, 'Ein-Klick-Privat'), 'hinter dem Tor: Anzeigename, Seitenleiste, 4er-Raster, Ein-Klick-Privat');
t(str_contains($shell, '[[Platzhalter: intro') && str_contains($shell, G18_TEXT_CORE['footer']['de']), 'Fließtexte als sichtbare Platzhalter, Schutzsatz vom Code');
t(!str_contains($shell, 'Texte bearbeiten'), 'Editor-Link nur für die Besitzerin');
$toys = g18_render_shell(['me' => $uA, 's' => 'remote']);
t(str_contains($toys, 'Allem zustimmen') && str_contains($toys, 'Einwilligung nötig') && str_contains($toys, '[[Platzhalter: consent_remote') && str_contains($toys, '[[Platzhalter: consent_toys')
  && substr_count($toys, 'name="f[]"') === count(g18_consent_features()) && str_contains($toys, 'name="s" value="remote"'), 'Funktion ohne jede Einwilligung → EINE Seite mit allen Funktionen, zurück zur Funktion');

// ---------- Einwilligungen auf EINER Seite (Besitzerin 2026-12-19) ----------
$feat = g18_consent_features();
$cp = g18_render_shell(['me' => $uA, 's' => G18_CONSENT_PAGE]);
$allTexts = !array_filter($feat, fn($f) => !str_contains($cp, '[[Platzhalter: consent_' . $f));
t(count($feat) === 14 && substr_count($cp, 'name="f[]"') === 14 && substr_count($cp, '" checked>') === 0 && str_contains($cp, 'name="all" value="1"') && str_contains($cp, 'Auswahl bestätigen') && $allTexts && substr_count($cp, '>Allem zustimmen</button>') === 1
  && str_contains($cp, 'value="g18_consent_all"') && str_contains($cp, '[[Platzhalter: consent_intro') && !preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $cp), 'Seite: alle 14 Funktionen untereinander, je ein Satz, nichts vorausgewählt (Planet49), Knöpfe „Allem zustimmen“ (all=1) und „Auswahl bestätigen“');
$saved = g18_consent_set_many($uA, ['remote', 'toys', 'profil', 'grenzen', 'gibtsnicht', ['x'], 'remote']);
t($saved === ['toys', 'remote', 'profil'] && array_keys(g18_consent_list($A)) === ['profil', 'remote', 'toys'], 'speichert GENAU die gewählten (unbekannte/ohne Einwilligung/doppelt ignoriert)');
t(!g18_consent_has($A, 'lust') && !g18_consent_has($A, 'fantasie') && g18_consent_set_many($uA, []) === [] && count(g18_consent_list($A)) === 3, 'Abgewählte bleiben ohne Einwilligung; nichts gewählt → nichts geändert, nichts widerrufen');
$cp2 = g18_render_shell(['me' => $uA, 's' => G18_CONSENT_PAGE]);
t(substr_count($cp2, 'name="f[]"') === 11 && !str_contains($cp2, 'value="toys"') && str_contains($cp2, 'Bereits erteilt'), 'danach: nur noch offene Funktionen in der Liste, erteilte genannt');
$single = g18_render_shell(['me' => $uA, 's' => 'lust']);
t(str_contains($single, 'value="g18_consent"') && str_contains($single, 'Einwilligen') && !str_contains($single, 'name="f[]"') && str_contains($single, 's=einwilligungen&amp;back=lust'), 'Rückfall: einzelne Karte für nicht zugestimmte Funktion + Weg zur Sammel-Seite');
$ovc = g18_render_shell(['me' => $uA, 's' => 'overview', 'consents' => g18_consent_list($A)]);
t(str_contains($ovc, 'href="g18.php?s=einwilligungen"') && substr_count($ovc, 'value="g18_revoke"') === 3, 'Übersicht: Weg zur Sammel-Seite, Widerruf weiter einzeln');
g18_consent_set($uA, 'remote', false);
t(!g18_consent_has($A, 'remote') && g18_consent_has($A, 'toys') && g18_consent_has($A, 'profil'), 'Widerruf einzeln (nur diese Funktion)');
$pvc = $uA; $pvc['preview'] = 5;
$as($N);
t(throws(fn() => g18_consent_set_many(user_load($N), ['toys'])) && !g18_consent_has($N, 'toys') && throws(fn() => g18_consent_set_many($pvc, ['lust'])) && throws(fn() => g18_consent_set_many(null, ['toys'])), 'ohne Tor / Vorschau / nicht angemeldet → nichts gespeichert');
$as($A);
set_setting('discord_nsfw_off', '1');
t(throws(fn() => g18_consent_set_many($uA, ['lust'])) && !g18_consent_has($A, 'lust'), 'Not-Aus: Sammel-Einwilligung abgelehnt');
set_setting('discord_nsfw_off', '');
$g18src = (string)file_get_contents($root . '/g18.php');
t(str_contains($g18src, "case 'g18_consent_all':") && str_contains($g18src, '$done = g18_consent_set_many($me, ') && str_contains($g18src, "\$back = 'g18.php?s=' . G18_CONSENT_PAGE;")
  && !in_array('g18_consent_all', TWOFA_NO2FA_FREE, true), 'g18.php: Sammel-Einwilligung über g18_consent_set_many, nach dem Einschalten zur Sammel-Seite; nie ohne 2FA');
$db->prepare('DELETE FROM g18_consent WHERE user_id = ?')->execute([$A]);   // Ausgangslage der folgenden Tests (keine Einwilligung)
$all = $neutral . $shell . $toys;
t(!preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $all) && !preg_match('/\son[a-z]+\s*=/i', $all), 'kein Inline-Skript, keine on…-Attribute (strenge CSP)');
t(str_contains($shell, 'data-no-sitenav') && str_contains($shell, 'noindex'), 'kein Menü-Einschub mit Inline-Code, Meta-Robots noindex');
$hl = implode("\n", g18_header_list());
preg_match("/script-src ([^;]+)/", G18_CSP, $sm);
t(str_contains($hl, 'Cache-Control: no-store') && str_contains($hl, 'X-Robots-Tag: noindex, nofollow') && str_contains($hl, 'Referrer-Policy: same-origin') && !str_contains($hl, 'no-referrer')
  && trim($sm[1] ?? '') === "'self'" && str_contains(G18_CSP, "frame-ancestors 'none'") && str_contains(G18_CSP, "object-src 'none'"), 'Kopfzeilen: no-store, noindex, kein Referrer nach außen (same-origin, sonst Origin: null bei Formularen), CSP ohne Inline-Skripte');

// ---------- Texte der Besitzerin ----------
$p = g18_text_parse('{"de":{"intro":"<b>Hallo</b> Welt","nope":"x","title":"' . str_repeat('a', 90) . '"},"xx":{}}');
t(($p['texts']['de']['intro'] ?? '') === 'Hallo Welt' && count($p['errors']) === 3, 'JSON-Prüfung: HTML raus, unbekannter Schlüssel/Sprache und zu lang abgelehnt');
t(g18_text_parse('kein json')['errors'] !== [], 'kaputtes JSON → Fehler');
t(throws(fn() => g18_text_save($uA, [], ['de' => ['intro' => 'x']]), '/Besitzerin/'), 'nur die Besitzerin speichert Texte');
$as($owner); $uO = user_load($owner);
g18_optin_set($uO, true, true);
test_2fa_off();
t(throws(fn() => g18_text_save($uO, [], ['de' => ['intro' => 'x']]), '/ohne zweiten Faktor|Sicherheitsstufe|Anmeldung/'), 'Besitzerin ohne 2FA-Anmeldung → abgelehnt');
$as($owner);   // der Fehlversuch (auth_register_fail …) verändert die simulierte Sitzung – für den nächsten Schritt neu setzen
test_2fa_session((int)($owner));
g18_text_save($uO, [], g18_text_parse('{"de":{"intro":"Willkommen.","footer":"Achtsam bleiben."},"en":{"intro":"Welcome."}}')['texts']);
$st = g18_text_stored();
t(($st['de']['intro'] ?? '') === 'Willkommen.' && ($st['en']['intro'] ?? '') === 'Welcome.' && g18_text('title', 'de', $st) === g18_text_placeholder('title', 'de'), 'Besitzerin speichert (frische Bestätigung); fehlende bleiben Platzhalter');
$shellO = g18_render_shell(['me' => $uO, 's' => 'overview', 'owner' => true]);
t(str_contains($shellO, 'Willkommen.') && str_contains($shellO, 'Achtsam bleiben. <strong class="g18-core">') && str_contains($shellO, 'Texte bearbeiten'), 'gespeicherte Texte erscheinen, Schutzsatz bleibt dran, Editor-Link für die Besitzerin');
$ed = g18_render_shell(['me' => $uO, 's' => 'texte', 'owner' => true, 'preview' => g18_text_parse('{"de":{"intro":"<i>Vorschau</i>"}}') + ['json' => '{}']]);
t(str_contains($ed, 'Auftrag für Grok') && str_contains($ed, '<td>Vorschau</td>') && !str_contains($ed, '<i>Vorschau'), 'Editor: Vorschau maskiert, Grok-Auftrag');
t(!str_contains(g18_render_shell(['me' => $uA, 's' => 'texte', 'owner' => false]), 'Auftrag für Grok'), 'Editor nie für andere');
set_setting(G18_TEXT_SETTING, '');
$prompt = g18_text_prompt();
$missing = array_filter(array_keys(G18_TEXT_KEYS), fn($k) => !str_contains($prompt, '- ' . $k . ' ('));
t(!$missing && str_contains($prompt, 'Minderjährige') && str_contains($prompt, 'never minors') && str_contains($prompt, 'Einwilligung') && str_contains($prompt, 'consent')
  && str_contains($prompt, '{"de": {') && str_contains($prompt, '"en": {') && str_contains($prompt, 'Write natural English'),
  'Grok-Auftrag im Code (g18_text_prompt): DE + EN, alle Schlüssel, harte Grenzen, JSON-Form');
t(!is_file($root . '/docs/ghost18-grok-prompt.md') && !is_file($root . '/docs/ghost18-plan.md') && !is_file($root . '/docs/regeln18-grok-prompt.md'), 'interne 🔞-Pläne/Grok-Aufträge nicht im öffentlichen Repo');

// ---------- E1: Übersicht & 18+-Zentrale ----------
require_once $root . '/inc/modules/strip.php';
require_once $root . '/inc/modules/chat18.php';
require_once $root . '/inc/modules/oauth.php'; oa_schema();
set_setting('darkroom_sperre', ''); set_setting(STRIP_ON_SETTING, ''); set_setting('chat18_lock', '0'); set_setting('darkroom_oidc_client', ''); sitenav_service_urls(true);
$noInline = fn(string $h) => !preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $h) && !preg_match('/\son[a-z]+\s*=/i', $h);
$areaLinks = ['href="medien.php"', 'href="strip.php"', 'href="chat18.php"', 'darkroom.site.test'];
$hasAny = fn(string $h) => array_values(array_filter($areaLinks, fn($l) => str_contains($h, $l)));
$as($A); $uA = user_load($A);
$ov = g18_render_shell(['me' => $uA, 's' => 'overview', 'consents' => g18_consent_list($A)]);
t(str_contains($ov, G18_DISPLAY) && str_contains($ov, 'Schnellwege') && str_contains($ov, 'Privat & Not-Aus') && str_contains($ov, 'Not-Aus: aus')
  && str_contains($ov, 'Ein-Klick-Privat: aus') && str_contains($ov, 'Zwei-Faktor dieser Anmeldung') && str_contains($ov, 'g18.php?s=zentrale') && str_contains($ov, 'Verified 18+'),
  'Übersicht hinter dem Tor: Status (Opt-in, Verified 18+, zweiter Faktor, Einwilligungen), Privat & Not-Aus, Schnellwege');
t(str_contains($ov, '[[Platzhalter: status_hint') && str_contains($ov, '[[Platzhalter: private_hint') && str_contains($ov, G18_TEXT_CORE['private_hint']['de']), 'Übersicht: neue Grok-Platzhalter + Schutzsatz Ein-Klick-Privat vom Code');
t((bool)preg_match('#<form method="post" action="daten18.php" class="g18-inline"><input type="hidden" name="action" value="a94_private_on"><button type="submit" class="btn g18-panic">#', $ov),
  'Ein-Klick-Privat ist ein echter Ein-Klick (POST an daten18.php, CSRF über das Formular) – die eine hervorgehobene Aktion');
t($hasAny($ov) === [] && g18_more_areas($uA) === [], 'ohne Recht/Tor der anderen Bereiche: weder Medien, GhostStrip, Darkroom noch Chat verlinkt');
t(str_contains($ov, 'href="regeln18.php"') && g18_rules_open($uA), 'Regeln 18+ verlinkt, weil deren Tor (Verified 18+) offen ist');
$as($N); $uN = user_load($N);
$ovN = g18_render_shell(['me' => $uN, 's' => 'overview']) . g18_render_shell(['me' => $uN, 's' => 'zentrale']);
t(!str_contains($ovN, 'Schnellwege') && !str_contains($ovN, 'Privat & Not-Aus') && !str_contains($ovN, G18_DISPLAY) && g18_more_areas($uN) === [] && g18_more_areas(null) === [],
  'Übersicht/Zentrale ohne Tor → neutral, keine Bereiche (fail closed)');
$as($A);
$ze = g18_render_shell(['me' => $uA, 's' => 'zentrale']);
t(str_contains($ze, '[[Platzhalter: zentrale_intro') && str_contains($ze, G18_TEXT_CORE['zentrale_intro']['de']) && str_contains($ze, '[[Platzhalter: zentrale_empty')
  && str_contains($ze, 'href="daten18.php"') && str_contains($ze, 'href="regeln18.php"') && !str_contains($ze, 'data-g18-area=') && !str_contains($ze, 'Mehr 18+'),
  'Zentrale ohne offene Fremd-Tore: Regeln, Daten, Hinweis – keine weiteren Bereiche, keine Gruppe „Mehr 18+“');
// Rechte der anderen Bereiche geben: nsfw.browse (Medien), darkroom.access (Darkroom/GhostStrip/Chat), chat.access (Chat)
foreach (['nsfw.browse', 'media.browse', 'darkroom.access', 'chat.access'] as $pp) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$R, $pp]);
$uA = user_load($A);
$m = g18_more_areas($uA);
t(array_keys($m) === ['medien', 'chat'] && $m['medien'][2] === 'medien.php' && $m['chat'][2] === 'chat18.php' && str_contains($m['chat'][3], 'Noch nicht zugestimmt'),
  'Medien (medien_gate) und Chat (ch18_deny_reason mit dieser Anmeldung) erscheinen, sobald deren eigene Tore offen sind; GhostStrip/Darkroom nicht eingerichtet → nein');
set_setting('chat18_lock', '1');
t(!isset(g18_more_areas($uA)['chat']), 'Chat-Sperre (nach Not-Aus, nur die Besitzerin gibt frei) → Chat nicht gezeigt');
set_setting('chat18_lock', '0');
$as($A, []);
t(!isset(g18_more_areas(user_load($A))['chat']) && g18_gate(user_load($A)) !== '', 'Anmeldung ohne zweiten Faktor: Ghost18 selbst zu, also auch nichts verlinkt');
$as($A);
// Darkroom eingerichtet (OIDC-App) + GhostStrip an (Schlüssel, NSFW-Modus) → beide erscheinen
$cid = 'gnc_' . bin2hex(random_bytes(12));
$db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, redirects, homepage, created) VALUES (0, ?, ?, ?, ?, ?)')->execute(['Darkroom', $cid, json_encode(['https://darkroom.site.test/auth/callback']), 'https://darkroom.site.test/', time()]);
set_setting('darkroom_oidc_client', $cid); sitenav_service_urls(true);
$drc = $tmp . '/darkroom-tor.env'; file_put_contents($drc, "DR_HOST='darkroom.site.test'\nDR_SITE='https://site.test'\nDR_KEY='" . str_repeat('Ab3', 22) . "'\n"); chmod($drc, 0640); putenv('GN_DARKROOM_CONF=' . $drc); dr_conf(true);
$sc = $tmp . '/strip.env'; file_put_contents($sc, "STRIP_WEB_KEY='" . str_repeat('Wk7', 22) . "'\nSTRIP_BOT_KEY='" . str_repeat('Bk9', 24) . "'\n"); chmod($sc, 0640); putenv('GN_STRIP_CONF=' . $sc); strip_conf(true);
set_setting(STRIP_ON_SETTING, '1');
t(!isset(g18_more_areas($uA)['strip']) && isset(g18_more_areas($uA)['darkroom']), 'GhostStrip-Beiträge erst im NSFW-Modus der Medien (strip_viewer_reason) – Darkroom-Link schon (dr_link_url + dr_issue_reason)');
set_setting('nsfw_age_' . $A, (string)time()); set_setting('media_mode_' . $A, 'nsfw');
$m = g18_more_areas($uA);
t(array_keys($m) === ['medien', 'strip', 'darkroom', 'chat'] && $m['darkroom'][2] === 'https://darkroom.site.test/' && $m['medien'][3] === 'NSFW-Modus an'
  && $m['strip'][3] === 'Deine Beiträge: nicht freigegeben', 'alle vier Fremd-Tore offen → alle vier Bereiche, Zustand nur über die eigene Person');
$ze = g18_render_shell(['me' => $uA, 's' => 'zentrale']);
preg_match_all('/<section class="panel (sz-[smlx]+) g18-area"/', $ze, $zm);
t(str_contains($ze, 'data-g18-area="medien"') && str_contains($ze, 'data-g18-area="strip"') && str_contains($ze, 'data-g18-area="darkroom"') && str_contains($ze, 'data-g18-area="chat"')
  && !str_contains($ze, '[[Platzhalter: zentrale_empty') && $zm[1] === ['sz-s', 'sz-s', 'sz-s', 'sz-s', 'sz-m', 'sz-m'], 'Zentrale: sechs Karten im 4er-Raster ohne Lücke (S S S S | M M)');
t(preg_match('#<div class="hs-sgroup" role="group" aria-labelledby="g18g-more">.*?href="medien.php".*?href="strip.php".*?href="https://darkroom.site.test/".*?href="chat18.php".*?</div>#s', $ze) === 1,
  'Seitenleiste: Gruppe „Mehr 18+“ mit Medien, GhostStrip, Darkroom, Chat (nur hinter dem Tor)');
t($noInline($ov . $ze), 'Übersicht/Zentrale: kein Inline-Skript, keine on…-Attribute');
t(g18_fill_sizes(1) === ['sz-xl'] && g18_fill_sizes(2) === ['sz-m', 'sz-m'] && g18_fill_sizes(3) === ['sz-s', 'sz-s', 'sz-m'] && g18_fill_sizes(5) === ['sz-s', 'sz-s', 'sz-s', 'sz-s', 'sz-xl'],
  'Kartengrößen füllen die Reihe rechts (keine Lücken)');
// eigenes Tor eines Bereichs fällt → sofort weg; Ein-Klick-Privat / NSFW aus schließt alles
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$R, 'nsfw.browse']); $uA = user_load($A);
$m = g18_more_areas($uA);
t(!isset($m['medien']) && !isset($m['strip']) && isset($m['darkroom'], $m['chat']), 'Recht nsfw.browse weg → Medien und GhostStrip-Beiträge weg, Rest bleibt');
// Not-Aus: Besitzerin bleibt drin, sieht aber keinen Fremd-Bereich (deren Tore schließen bei Not-Aus für alle) – alle anderen draußen
set_setting('discord_nsfw_off', '1');
t(g18_more_areas($uA) === [] && !str_contains(g18_render_shell(['me' => $uA, 's' => 'overview']), G18_DISPLAY), 'Not-Aus: andere draußen (neutral, keine Bereiche)');
$as($owner); $uO = user_load($owner);
$ovO = g18_render_shell(['me' => $uO, 's' => 'overview', 'owner' => true, 'panic' => true]);
$zeO = g18_render_shell(['me' => $uO, 's' => 'zentrale', 'owner' => true, 'panic' => true]);
t(g18_gate($uO) === '' && str_contains($ovO, G18_DISPLAY) && str_contains($ovO, 'Not-Aus: an') && str_contains($ovO, 'nur du (Besitzerin) bist noch drin'),
  'Not-Aus: Besitzerin drin, Übersicht zeigt „Not-Aus: an“');
t(g18_more_areas($uO) === [] && $hasAny($ovO . $zeO) === [] && !str_contains($ovO . $zeO, 'href="regeln18.php"') && !g18_rules_open($uO),
  'Not-Aus: auch für die Besitzerin keine Fremd-Tore umgangen (Medien, GhostStrip, Darkroom, Chat, Regeln zu)');
set_setting('discord_nsfw_off', '');
t(!str_contains(g18_render_shell(['me' => $uA, 's' => 'texte', 'owner' => true]), 'Auftrag für Grok'), 'Editor auch mit falsch gesetztem owner-Kennzeichen nie für andere');
// aufräumen
foreach (['media.browse', 'darkroom.access', 'chat.access'] as $pp) $db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$R, $pp]);
set_setting(STRIP_ON_SETTING, ''); set_setting('darkroom_oidc_client', ''); sitenav_service_urls(true); set_setting('nsfw_age_' . $A, ''); set_setting('media_mode_' . $A, '');
$db->prepare('DELETE FROM oauth_apps WHERE client_id = ?')->execute([$cid]);
$as($A); $uA = user_load($A);

// ---------- E1: Texte je Seite (Schlüssel-Gruppen) ----------
$grpKeys = []; foreach (array_keys(G18_TEXT_GROUPS) as $g) $grpKeys = array_merge($grpKeys, g18_text_group_keys($g));
$badGrp = array_filter(G18_TEXT_KEYS, fn($d) => !isset(G18_TEXT_GROUPS[$d[3] ?? '']) || !isset(G18_TEXT_MAX[$d[0]]));
t(!$badGrp && count($grpKeys) === count(G18_TEXT_KEYS) && !array_diff(array_keys(G18_TEXT_KEYS), $grpKeys) && g18_text_group_keys('xyz') === array_keys(G18_TEXT_KEYS),
  'jeder Text-Schlüssel gehört zu genau einer Seite (Gruppe); unbekannte Gruppe = alle');
$pz = g18_text_prompt('zentrale');
t(str_contains($pz, '- zentrale_intro (') && str_contains($pz, '- zentrale_chat (') && !str_contains($pz, '- title (') && !str_contains($pz, '- consent_toys (')
  && str_contains($pz, 'never minors') && str_contains($pz, 'Minderjährige') && str_contains($pz, '{"de": {"zentrale_title": "…", "zentrale_intro": "…", …}, "en": {')
  && str_contains($pz, 'Diesmal nur die Seite „18+-Zentrale“') && str_contains($pz, 'nie Inhalte anderer Personen'), 'Grok-Auftrag für eine Seite: nur deren Schlüssel, harte Grenzen bleiben, JSON-Form');
$pa = g18_text_prompt();
t(substr_count($pa, "\n## ") === count(G18_TEXT_GROUPS) && str_contains($pa, '- zentrale_intro (') && str_contains($pa, '- title ('), 'Grok-Auftrag für alle Seiten: je Seite eine Überschrift');
$as($owner); $uO = user_load($owner);
$edz = g18_render_shell(['me' => $uO, 's' => 'texte', 'owner' => true, 'g' => 'zentrale']);
t(str_contains($edz, 'Diesmal nur die Seite') && str_contains($edz, 'href="g18.php?s=texte&amp;g=zentrale" aria-current="page"') && str_contains($edz, '<input type="hidden" name="g" value="zentrale">')
  && !str_contains($edz, '<code>consent_toys</code>') && str_contains($edz, '<code>zentrale_intro</code>') && $noInline($edz), 'Editor je Seite: Reiter, Auftrag und Stand nur dieser Seite');
$edx = g18_render_shell(['me' => $uO, 's' => 'texte', 'owner' => true, 'g' => '"><script>x</script>']);
t(!str_contains($edx, '<script>x') && str_contains($edx, '<input type="hidden" name="g" value="">'), 'Editor: unbekannte Seite → alle (keine Ausgabe der Eingabe)');
test_2fa_session((int)($owner));
g18_text_save($uO, [], g18_text_parse('{"de":{"zentrale_intro":"Hier geht es weiter."},"en":{"zentrale_intro":"Continue here."}}')['texts']);
$zt = g18_render_shell(['me' => $uO, 's' => 'zentrale', 'owner' => true]);
t(str_contains($zt, 'Hier geht es weiter. <strong class="g18-core">' . e(G18_TEXT_CORE['zentrale_intro']['de'])) && str_contains($zt, 'Continue here.'), 'gespeicherter Zentrale-Text erscheint, Schutzsatz bleibt dran');
set_setting(G18_TEXT_SETTING, '');   // Sitzung bleibt bei der Besitzerin (wie nach dem Abschnitt „Texte der Besitzerin“)

// ---------- Textfassung „de Sexuel“ (Besitzerin 2026-12-19) ----------
$lockedMissing = array_filter(array_keys(G18_TEXT_KEYS), fn($k) => (str_starts_with($k, 'consent_') || isset(G18_TEXT_CORE[$k])) && !in_array($k, G18_TEXT_SEX_LOCKED, true));
$lockedUnknown = array_diff(G18_TEXT_SEX_LOCKED, array_keys(G18_TEXT_KEYS));
t(!$lockedMissing && !$lockedUnknown && G18_TEXT_LANGS === ['de', 'en', 'sex'] && G18_TLANG_LABEL === 'de Sexuel',
  'feste Liste der Sicherheitstexte: jede Einwilligung und jeder Schutzsatz-Schlüssel steht darin, nur bekannte Schlüssel' . ($lockedMissing ? ': ' . implode(', ', $lockedMissing) : ''));
$mustLock = ['consent_intro', 'consent_toys', 'consent_remote', 'footer', 'private_hint', 'toys_stop_hint', 'remote_recv_hint', 'remote_app_hint', 'remote_grant_hint', 'peers_hint', 'fields_hint', 'vault_intro', 'vault_manage', 'vault_limits', 'vault_block', 'kinks_vis_hint', 'zentrale_data'];
t(!array_filter($mustLock, 'g18_text_sex_ok') && !array_filter(G18_TEXT_SEX_LOCKED, 'g18_text_sex_ok') && g18_text_sex_ok('intro') && g18_text_sex_ok('title') && g18_text_sex_ok('toys_hint_spiel') && !g18_text_sex_ok('gibtsnicht'),
  'Panik/Not-Aus, Ein-Klick-Privat, ALLES STOPPEN, Einwilligungen, Grenzen, Tresor: in „de Sexuel“ nie überschreibbar; Fließtexte schon');
$ps = g18_text_parse('{"sex":{"intro":"<b>Na</b> du?","consent_toys":"x","footer":"y","toys_stop_hint":"z","vault_intro":"w"}}');
t(($ps['texts']['sex'] ?? []) === ['intro' => 'Na du?'] && count($ps['errors']) === 4 && str_contains(implode(' ', $ps['errors']), 'sex.consent_toys: Sicherheitstext'),
  'JSON mit „sex“: HTML raus, Sicherheitstexte abgelehnt (mit Grund)');
t(str_contains(implode(' ', g18_text_parse('{"xx":{}}')['errors']), 'erlaubt: de, en, sex'), 'unbekannte Fassung → Fehler nennt de, en, sex');
$as($owner); $uO = user_load($owner);
test_2fa_session((int)($owner));
g18_text_save($uO, [], ['de' => ['intro' => 'Normale Begrüßung.', 'consent_toys' => 'Normale Einwilligung.'], 'sex' => ['intro' => 'Freche Begrüßung.', 'quick_hint' => 'Freche Schnellwege.', 'consent_toys' => 'FRECH-EINWILLIGUNG', 'footer' => 'FRECH-FUSS']]);
$raw = json_decode((string)setting(G18_TEXT_SETTING, ''), true);
t(($raw['sex'] ?? []) === ['intro' => 'Freche Begrüßung.', 'quick_hint' => 'Freche Schnellwege.'], 'Speichern: gesperrte Schlüssel kommen in „sex“ nie in den Speicher (auch nicht am Parser vorbei)');
$raw['sex']['toys_stop_hint'] = 'FRECH-STOPP'; set_setting(G18_TEXT_SETTING, json_encode($raw, JSON_UNESCAPED_UNICODE));
$st = g18_text_stored();
t(!isset($st['sex']['toys_stop_hint']) && g18_text('toys_stop_hint', 'sex', $st) === g18_text('toys_stop_hint', 'de', $st) && g18_text('intro', 'sex', $st) === 'Freche Begrüßung.'
  && g18_text('consent_toys', 'sex', $st) === 'Normale Einwilligung.' && g18_text('title', 'sex', $st) === g18_text_placeholder('title', 'de') && g18_text('overview_hint', 'sex', $st) === g18_text('overview_hint', 'de', $st),
  'Lesen: gesperrte Schlüssel auch aus dem Speicher ignoriert; fehlt „sex“, gilt die normale deutsche Fassung');
$as($A); $uA = user_load($A);
user_pref_delete($A, G18_TLANG_PREF);
$sh0 = g18_render_shell(['me' => $uA, 's' => 'overview', 'consents' => g18_consent_list($A)]);
t(str_contains($sh0, 'Normale Begrüßung.') && !str_contains($sh0, 'Freche Begrüßung.') && str_contains($sh0, 'id="g18Tlang"') && str_contains($sh0, 'data-on="0"') && str_contains($sh0, 'data-label="de Sexuel"')
  && str_contains($sh0, 'name="act" value="g18_tlang"') && $noInline($sh0), 'Standard bleibt Deutsch; Wahl „de Sexuel“ als Formular nur hinter dem Tor (ohne Inline-Code)');
t(g18_tlang_set($uA, 'sex') === 'sex' && user_pref($A, G18_TLANG_PREF) === 'sex' && g18_tlang_get($A) === 'sex', 'Wahl je Person serverseitig gemerkt (user_kv)');
$sh1 = g18_render_shell(['me' => $uA, 's' => 'overview', 'consents' => g18_consent_list($A)]);
t(str_contains($sh1, '<span lang="de" class="g18-t" data-g18-lang="de" data-no-i18n>Freche Begrüßung.') && !str_contains($sh1, 'Normale Begrüßung.') && str_contains($sh1, 'data-on="1"')
  && str_contains($sh1, G18_TEXT_CORE['footer']['de']) && str_contains($sh1, G18_TEXT_CORE['private_hint']['de']) && !str_contains($sh1, 'FRECH-'),
  '„de Sexuel“: freche Fassung in der deutschen Spanne, Schutzsätze unverändert, Sicherheitstexte normal');
$ct1 = g18_render_shell(['me' => $uA, 's' => G18_CONSENT_PAGE]);
t(!str_contains($ct1, 'FRECH-') && str_contains($ct1, G18_TEXT_CORE['consent_intro']['de']), '„de Sexuel“: Einwilligungs-Seite bleibt die klare deutsche Fassung');
$en1 = g18_render_shell(['me' => $uA, 's' => 'overview']);
t(str_contains($en1, 'data-g18-lang="en"') && substr_count($en1, 'data-g18-lang="sex"') === 0, 'keine eigene Spanne „sex“ – Englisch bleibt wie es ist');
$neu = g18_render_neutral('optin', true) . g18_render_optin('x') . g18_render_neutral('panik', true);
t(!str_contains($neu, 'Sexuel') && !str_contains($neu, 'g18Tlang') && g18_text_style() === 'sex', 'neutrale Seiten (ohne Tor): kein Eintrag „de Sexuel“');
$pub = [];
foreach (array_merge(glob($root . '/assets/js/*.js') ?: [], glob($root . '/assets/i18n/*.tsv') ?: [], [$root . '/README.md']) as $f) if (is_file($f) && preg_match('/de Sexuel|G18_TLANG|g18_tlang/i', (string)file_get_contents($f))) $pub[] = substr($f, strlen($root) + 1);
t($pub === [], '„de Sexuel“ nie in öffentlichen Skripten, site-dict.js oder assets/i18n' . ($pub ? ': ' . implode(', ', $pub) : ''));
$as($N); $uN = user_load($N);
t(throws(fn() => g18_tlang_set($uN, 'sex')) && user_pref($N, G18_TLANG_PREF) === '' && g18_tlang_set($uN, 'de') === 'de', 'ohne Tor: „de Sexuel“ nicht wählbar, zurück auf Deutsch geht immer');
$as($A);
t(g18_tlang_set($uA, 'de') === 'de' && user_pref($A, G18_TLANG_PREF) === '' && g18_tlang_set($uA, 'sex') === 'sex', 'zurück auf normales Deutsch löscht die Wahl');
g18_optin_set($uA, false);
t(user_pref($A, G18_TLANG_PREF) === '' && isset(a94_g18_sources()['g18_tlang']), 'Ausschalten setzt die Fassung zurück; Export/Löschen (daten18.php) kennt sie');
g18_optin_set($uA, true, true); user_pref_set($A, G18_TLANG_PREF, 'sex'); g18_delete_user($A);
t(user_pref($A, G18_TLANG_PREF) === '', 'Konto löschen entfernt die gewählte Fassung');
g18_optin_set($uA, true, true);
$pS = g18_text_prompt_sex();
$lockedIn = array_filter(G18_TEXT_SEX_LOCKED, fn($k) => str_contains($pS, '- ' . $k . ' ('));
$openMissing = array_filter(array_keys(G18_TEXT_KEYS), fn($k) => g18_text_sex_ok($k) && !str_contains($pS, '- ' . $k . ' ('));
t(!$lockedIn && !$openMissing && str_contains($pS, '{"sex": {') && !str_contains($pS, '"en": {') && str_contains($pS, 'Minderjährige') && str_contains($pS, 'Einwilligung')
  && str_contains($pS, 'Tiere') && str_contains($pS, 'Gewalt') && str_contains($pS, 'Keine Links, kein HTML') && str_contains($pS, 'frech, versaut') && str_contains($pS, 'Safeword'),
  'Grok-Auftrag „de Sexuel“: nur überschreibbare Schlüssel, harte Grenzen, JSON {"sex": …}' . ($lockedIn ? ': gesperrt drin ' . implode(', ', $lockedIn) : ''));
t(g18_text_prompt_sex('fern') === '' && !array_filter(g18_text_group_keys('fern'), 'g18_text_sex_ok'), 'Fernsteuerung: alle Texte gesperrt (Grenzen, Freigaben, Partner-Links) – kein Auftrag „de Sexuel“');
t(g18_text_prompt_sex('consent') === '' && !str_contains(g18_text_prompt_sex('overview'), '- private_hint (') && str_contains(g18_text_prompt_sex('overview'), '- intro ('), 'Auftrag „de Sexuel“ je Seite; Seite nur mit Sicherheitstexten → kein Auftrag');
$as($owner); $uO = user_load($owner);
$edS = g18_render_shell(['me' => $uO, 's' => 'texte', 'owner' => true, 'preview' => g18_text_parse('{"sex":{"intro":"<i>frech</i>"}}') + ['json' => '{}']]);
t(str_contains($edS, 'id="g18PromptSex"') && str_contains($edS, 'data-g18-copy="g18PromptSex"') && str_contains($edS, '<td>frech</td>') && !str_contains($edS, '<i>frech') && str_contains($edS, 'normal (Sicherheitstext)') && $noInline($edS),
  'Editor: Auftrag „de Sexuel“ wählbar, Vorschau mit dritter Spalte (maskiert), Sicherheitstexte als gesperrt markiert');
$edC = g18_render_shell(['me' => $uO, 's' => 'texte', 'owner' => true, 'g' => 'consent']);
t(!str_contains($edC, 'id="g18PromptSex"') && str_contains($edC, 'nur Sicherheitstexte'), 'Editor Seite „Einwilligungen“: kein Auftrag „de Sexuel“');
user_pref_delete($owner, G18_TLANG_PREF); user_pref_delete($A, G18_TLANG_PREF); set_setting(G18_TEXT_SETTING, ''); g18_text_style('de');

// ---------- Quellen: Anzeigename, Ausschlüsse, Service-Worker ----------
$allowed = ['inc/modules/ghost18.php', 'tools/tests/ghost18_test.php', 'CHANGELOG-NSFW.md'];
$hits = [];
$files = array_merge(glob($root . '/*.php'), glob($root . '/inc/*/*.php'), glob($root . '/assets/js/*.js'), glob($root . '/assets/i18n/*.tsv'), glob($root . '/tools/*.php'), glob($root . '/server/*.sh') ?: [], [$root . '/README.md', $root . '/sw.js', $root . '/nexus-sw.js']);
foreach ($files as $f) { $rel = substr($f, strlen($root) + 1); if (!in_array($rel, $allowed, true) && is_file($f) && str_contains((string)file_get_contents($f), G18_DISPLAY)) $hits[] = $rel; }
t($hits === [], 'Anzeigename steht nur in inc/modules/ghost18.php (Konstante) – nirgends sonst im Code/README' . ($hits ? ': ' . implode(', ', $hits) : ''));
$g18page = (string)file_get_contents($root . '/g18.php');
t(str_contains($g18page, 'g18_headers()') && str_contains($g18page, 'guard_post()') && str_contains($g18page, 'g18_gate('), 'g18.php: Kopfzeilen, CSRF/Herkunft, das eine Tor');
$leak = [];
foreach (['search.php', 'api.php', 'botapi.php', 'feed.php', 'inc/modules/feed.php', 'inc/modules/webapi.php', 'inc/modules/activitypub.php', 'inc/modules/mcpconn.php', 'inc/modules/socialapi.php', 'inc/modules/landing.php', 'index.php'] as $f)
    if (is_file($root . '/' . $f) && preg_match('/g18|ghost18/i', (string)file_get_contents($root . '/' . $f))) $leak[] = $f;
t($leak === [], 'keine Ghost18-Referenz in Suche, Feeds, Web-/Bot-API, Föderation, Konnektor, Startseite' . ($leak ? ': ' . implode(', ', $leak) : ''));
$ht = (string)file_get_contents($root . '/.htaccess');
t(preg_match('/<FilesMatch "([^"]*ghost18[^"]*)">\s*Require all denied/', $ht, $hm) === 1 && preg_match('/' . $hm[1] . '/', 'ghost18-plan.md') && preg_match('/' . $hm[1] . '/', 'ghost18-grok-prompt.md')
  && preg_match('/' . $hm[1] . '/', 'regeln18-grok-prompt.md') && !preg_match('/' . $hm[1] . '/', 'social-api.md'), '.htaccess: interne 🔞-Pläne/Grok-Aufträge in docs/ nie über die Webseite');
// ---------- Wörterbuch: Texte hinter dem Tor nie im öffentlichen site-dict.js ----------
$pubDict = (string)file_get_contents($root . '/assets/js/site-dict.js');
$forbidden = [G18_DISPLAY, 'Arousal', 'Fantasien', 'Fantasies', 'Fantasmes', 'Paar-Profil', 'Couple profile', '18+-Zentrale', 'Spielereien', 'Spielzeug',
    'Vertrauen & Fürsorge', 'Sicherheit & Fürsorge', 'Einwilligung nötig', 'Auftrag für Grok', 'Kink',
    'Mehr 18+', 'Privat & Not-Aus', 'Schnellwege', 'GhostStrip-Beiträge', 'Medien (NSFW)', 'Einlass über das Darkroom-Tor'];
$found = array_values(array_filter($forbidden, fn($w) => stripos($pubDict, $w) !== false));
t($found === [], 'site-dict.js (öffentlich) ohne verratende 🔞-Begriffe' . ($found ? ': ' . implode(', ', $found) : ''));
$pubTsv = ''; foreach (glob($root . '/assets/i18n/*.tsv') as $f) $pubTsv .= (string)file_get_contents($f);
$gd = g18_dict();
$inPub = array_values(array_filter(array_keys($gd['en']), fn($de) => str_contains($pubTsv, "\n" . $de . "\t")));
t(isset($gd['en']['Lust'], $gd['fr']['Fantasien'], $gd['ja']['Paar-Profil']) && count($gd['en']) >= 30 && $inPub === [],
  'Ghost18-Wörterbuch in inc/data/ghost18.tsv (unter inc/ gesperrt), keine Zeile zusätzlich in assets/i18n' . ($inPub ? ': ' . implode(', ', $inPub) : ''));
$inDict = array_values(array_filter(array_keys($gd['en']), fn($de) => str_contains($pubDict, json_encode($de, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ':')));
t($inDict === [], 'kein Wort des Ghost18-Wörterbuchs (auch nicht die neuen der Übersicht/Zentrale) in site-dict.js' . ($inDict ? ': ' . implode(', ', $inDict) : ''));
t(isset($gd['en']['Mehr 18+'], $gd['fr']['Schnellwege'], $gd['ja']['Privat & Not-Aus'], $gd['en']['GhostStrip-Beiträge']), 'neue Texte der Übersicht/Zentrale im Ghost18-Wörterbuch (hinter dem Tor)');
$js = g18_dict_js();
t(str_contains($js, 'window.SiteDict') && str_contains($js, '"Lust":"Arousal"') && !str_contains($js, '</'), 'g18_dict_js mischt in window.SiteDict ein (ohne „</“)');
$neutralH = g18_render_neutral('recht'); $optinH = g18_render_optin();
$shellD = g18_render_shell(['me' => $uO, 's' => 'overview', 'owner' => true]);
t(str_contains($shellD, 'g18-core') && !str_contains($neutralH, 'g18.php?dict') && !str_contains($optinH, 'g18.php?dict') && str_contains($shellD, '<script src="g18.php?dict=1&amp;v=')
  && strpos($shellD, 'g18.php?dict') < strpos($shellD, '</head>') && ($g18src = (string)file_get_contents($root . '/inc/modules/ghost18.php')) !== ''
  && str_contains($g18src, "strpos(\$i18n, '<script src=\"assets/js/site-i18n.js')") && str_contains($g18src, 'substr($i18n, 0, $p) . $own . substr($i18n, $p)'), 'Wörterbuch-Skript nur auf Seiten hinter dem Tor, im Kopf nach site-dict.js und vor site-i18n.js (Reihenfolge im Browser: ghost18feed_test.php)');
t((bool)preg_match("/if \(isset\(\\\$_GET\['dict'\]\)\) \{\s*header\('Content-Type: application\/javascript; charset=utf-8'\);\s*if \(!\\\$me \|\| g18_gate\(\\\$me\) !== ''\) \{ http_response_code\(403\);/", $g18page),
  'g18.php?dict=1: nur mit bestandenem Tor, sonst 403 ohne Inhalt');
t(in_array('g18.php', PAGE_IGNORE, true) && in_array('g18.php', SUPPORT_NEVER, true), 'g18.php nie im Seitenregister/Menü, keine Support-Einblendung');
t(in_array('g18_optout', TWOFA_NO2FA_FREE, true) && in_array('g18_revoke', TWOFA_NO2FA_FREE, true) && !in_array('g18_optin', TWOFA_NO2FA_FREE, true), 'Ausschalten/Widerrufen auch aus einer Anmeldung ohne 2FA, Einschalten nie');
// Ein-Klick-Privat (daten18.php) erhöht nur den Schutz → auch aus einer Anmeldung ohne 2FA (Schalter der Besitzerin); „Privat aus“ und alles Lockernde nie
$_SESSION['auth'] = ['uid' => $A, 'factors' => ['password'], 'sid' => 'sid' . $A, 'no2fa' => 1]; $uNo = user_load($A);
t(session_status() === PHP_SESSION_ACTIVE && twofa_session_unproved($uNo) && A94_PRIVATE_ON_ACT === 'a94_private_on' && in_array(A94_PRIVATE_ON_ACT, TWOFA_NO2FA_FREE, true)
  && twofa_guard($uNo, null, A94_PRIVATE_ON_ACT) === '' && twofa_guard($uNo, null, 'g18_optout') === ''
  && twofa_guard($uNo, null, 'private_off') !== '' && twofa_guard($uNo, null, 'private_on') !== '' && twofa_guard($uNo, null, 'g18_optin') !== '' && twofa_guard($uNo, null, 'g18_consent') !== ''
  && twofa_guard($uNo, null, 'export') !== '' && twofa_guard($uNo, null, 'delete') !== '' && !in_array('private_off', TWOFA_NO2FA_FREE, true),
  'Anmeldung ohne 2FA: Ein-Klick-Privat an geht (nur Schutz), Privat aus / Export / Löschen / Einschalten / Einwilligen nie');
t(twofa_request_action(['action' => A94_PRIVATE_ON_ACT, 'act' => 'private_off']) === '' && twofa_guard($uNo, null, twofa_request_action(['action' => A94_PRIVATE_ON_ACT, 'act' => 'private_off'])) !== '',
  'zwei verschiedene Aktionsfelder → keine Ausnahme (nicht „unterschmuggelbar“)');
$as($A);
$sw = (string)file_get_contents($root . '/sw.js');
t((bool)preg_match('#if \(/\\\\/g18\[\^/\]\*\$/\.test\(u\.pathname\)\) return;#', $sw) && strpos($sw, 'g18') < strpos($sw, "r.mode === 'navigate'") && !str_contains((string)file_get_contents($root . '/nexus-sw.js'), "addEventListener('fetch'"),
  'Service-Worker: g18* nie abgefangen/zwischengespeichert (vor dem Offline-Ersatz), nexus-sw.js ohne fetch');

@array_map('unlink', glob($tmp . '/sess_*') ?: []);
echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN" : "Alle $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
