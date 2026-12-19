<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 Ghost18 E0 (inc/modules/ghost18.php, g18.php, Migration 20) – Grundlage der Testmatrix aus dem Plan (privates Repo admintools: docs/ghost18/).
 * EIN Tor g18_gate: nicht angemeldet, Vorschau, gesperrt, abgelaufen, gebannt, Dienst-/Bot-Konto, Wartung, Not-Aus (alle außer der Besitzerin),
 * ohne Recht ghost18.use, ohne Verified 18+, Ein-Klick-Privat, ohne 2FA UND ohne eigenes GhostVPN-Gerät, ohne Sitzung (API/Bot) → gesperrt;
 * Opt-in nötig (mit Volljährigkeit), Einwilligung je Funktion, Ausschalten/Widerruf gehen immer; Recht nur durch die Besitzerin, nie Gast/„Verified 18+“;
 * Anzeigename nur hinter dem Tor; Kopfzeilen/CSP; Texte der Besitzerin (Grok-JSON); Service-Worker-Ausschluss. Nur Attrappen.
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

// ---------- Anzeigename nur hinter dem Tor, Kopfzeilen, kein Inline-Code ----------
$neutral = '';
foreach (['login', 'vorschau', 'gesperrt', 'abgelaufen', 'gebannt', 'dienst', 'wartung', 'panik', 'recht', 'alter', 'passwort', 'sicherheit', 'zweifaktor', 'zweifaktor_anmeldung', 'optin', 'einwilligung', 'fehler', 'xyz'] as $w) {
    $neutral .= g18_render_neutral($w, true) . g18_reason_text($w);
}
$neutral .= g18_render_optin('Hinweis');
t(!str_contains($neutral, G18_DISPLAY) && str_contains($neutral, '🔞 ***'), 'neutrale Seiten + Opt-in: nie der Anzeigename, nur „🔞 ***“/Ghost18');
$as($N);
$shellN = g18_render_shell(['me' => user_load($N), 's' => 'overview']);
t(!str_contains($shellN, G18_DISPLAY), 'Seite hinter dem Tor ohne Tor (fail closed) → neutral, kein Anzeigename');
$as($A);
$shell = g18_render_shell(['me' => $uA, 's' => 'overview', 'consents' => g18_consent_list($A)]);
t(str_contains($shell, G18_DISPLAY) && str_contains($shell, 'hs-side') && str_contains($shell, 'sz-xl') && str_contains($shell, 'Ein-Klick-Privat'), 'hinter dem Tor: Anzeigename, Seitenleiste, 4er-Raster, Ein-Klick-Privat');
t(str_contains($shell, '[[Platzhalter: intro') && str_contains($shell, G18_TEXT_CORE['footer']['de']), 'Fließtexte als sichtbare Platzhalter, Schutzsatz vom Code');
t(!str_contains($shell, 'Texte bearbeiten'), 'Editor-Link nur für die Besitzerin');
$toys = g18_render_shell(['me' => $uA, 's' => 'remote']);
t(str_contains($toys, 'Einwilligen') && str_contains($toys, '[[Platzhalter: consent_remote'), 'Funktion ohne Einwilligung → Einwilligungs-Karte');
$all = $neutral . $shell . $toys;
t(!preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $all) && !preg_match('/\son[a-z]+\s*=/i', $all), 'kein Inline-Skript, keine on…-Attribute (strenge CSP)');
t(str_contains($shell, 'data-no-sitenav') && str_contains($shell, 'noindex'), 'kein Menü-Einschub mit Inline-Code, Meta-Robots noindex');
$hl = implode("\n", g18_header_list());
preg_match("/script-src ([^;]+)/", G18_CSP, $sm);
t(str_contains($hl, 'Cache-Control: no-store') && str_contains($hl, 'X-Robots-Tag: noindex, nofollow') && str_contains($hl, 'Referrer-Policy: no-referrer')
  && trim($sm[1] ?? '') === "'self'" && str_contains(G18_CSP, "frame-ancestors 'none'") && str_contains(G18_CSP, "object-src 'none'"), 'Kopfzeilen: no-store, noindex, kein Referrer, CSP ohne Inline-Skripte');

// ---------- Texte der Besitzerin ----------
$p = g18_text_parse('{"de":{"intro":"<b>Hallo</b> Welt","nope":"x","title":"' . str_repeat('a', 90) . '"},"xx":{}}');
t(($p['texts']['de']['intro'] ?? '') === 'Hallo Welt' && count($p['errors']) === 3, 'JSON-Prüfung: HTML raus, unbekannter Schlüssel/Sprache und zu lang abgelehnt');
t(g18_text_parse('kein json')['errors'] !== [], 'kaputtes JSON → Fehler');
t(throws(fn() => g18_text_save($uA, [], ['de' => ['intro' => 'x']]), '/Besitzerin/'), 'nur die Besitzerin speichert Texte');
$as($owner); $uO = user_load($owner);
g18_optin_set($uO, true, true);
unset($_SESSION['sv_stepup']);
t(throws(fn() => g18_text_save($uO, ['password' => ''], ['de' => ['intro' => 'x']]), '/Passwort und 2FA bestätigen/'), 'Besitzerin ohne Passwort + 2FA → abgelehnt');
t(throws(fn() => g18_text_save($uO, ['password' => 'falsch', 'code' => '000000'], ['de' => ['intro' => 'x']]), '/falsch/'), 'Besitzerin mit falschem Passwort → abgelehnt');
$as($owner);   // der Fehlversuch (auth_register_fail …) verändert die simulierte Sitzung – für den nächsten Schritt neu setzen
$_SESSION["sv_stepup"] = ["uid" => $owner, "until" => time() + 300, "kind" => "mfa"];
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
$forbidden = [G18_DISPLAY, 'Lust & PCS', 'Arousal', 'Fantasien', 'Fantasies', 'Fantasmes', 'Paar-Profil', 'Couple profile', '18+-Zentrale', 'Spielereien', 'Spielzeug',
    'Vertrauen & Fürsorge', 'Sicherheit & Fürsorge', 'Einwilligung nötig', 'Auftrag für Grok', 'Kink'];
$found = array_values(array_filter($forbidden, fn($w) => stripos($pubDict, $w) !== false));
t($found === [], 'site-dict.js (öffentlich) ohne verratende 🔞-Begriffe' . ($found ? ': ' . implode(', ', $found) : ''));
$pubTsv = ''; foreach (glob($root . '/assets/i18n/*.tsv') as $f) $pubTsv .= (string)file_get_contents($f);
$gd = g18_dict();
$inPub = array_values(array_filter(array_keys($gd['en']), fn($de) => str_contains($pubTsv, "\n" . $de . "\t")));
t(isset($gd['en']['Lust & PCS'], $gd['fr']['Fantasien'], $gd['ja']['Paar-Profil']) && count($gd['en']) >= 30 && $inPub === [],
  'Ghost18-Wörterbuch in inc/data/ghost18.tsv (unter inc/ gesperrt), keine Zeile zusätzlich in assets/i18n' . ($inPub ? ': ' . implode(', ', $inPub) : ''));
$js = g18_dict_js();
t(str_contains($js, 'window.SiteDict') && str_contains($js, '"Lust & PCS":"Arousal & PCS"') && !str_contains($js, '</'), 'g18_dict_js mischt in window.SiteDict ein (ohne „</“)');
$neutralH = g18_render_neutral('recht'); $optinH = g18_render_optin();
$shellD = g18_render_shell(['me' => $uO, 's' => 'overview', 'owner' => true]);
t(str_contains($shellD, 'g18-core') && !str_contains($neutralH, 'g18.php?dict') && !str_contains($optinH, 'g18.php?dict') && str_contains($shellD, '<script src="g18.php?dict=1&amp;v=')
  && strpos($shellD, 'g18.php?dict') < strpos($shellD, '</head>') && ($g18src = (string)file_get_contents($root . '/inc/modules/ghost18.php')) !== ''
  && strpos($g18src, "if (\$dict) \$h .= '<script src=\"g18.php?dict=1") > strpos($g18src, '$h .= site_i18n_tags();'), 'Wörterbuch-Skript nur auf Seiten hinter dem Tor, im Kopf nach site-dict.js');
t((bool)preg_match("/if \(isset\(\\\$_GET\['dict'\]\)\) \{\s*header\('Content-Type: application\/javascript; charset=utf-8'\);\s*if \(!\\\$me \|\| g18_gate\(\\\$me\) !== ''\) \{ http_response_code\(403\);/", $g18page),
  'g18.php?dict=1: nur mit bestandenem Tor, sonst 403 ohne Inhalt');
t(in_array('g18.php', PAGE_IGNORE, true) && in_array('g18.php', SUPPORT_NEVER, true), 'g18.php nie im Seitenregister/Menü, keine Support-Einblendung');
t(in_array('g18_optout', TWOFA_NO2FA_FREE, true) && in_array('g18_revoke', TWOFA_NO2FA_FREE, true) && !in_array('g18_optin', TWOFA_NO2FA_FREE, true), 'Ausschalten/Widerrufen auch aus einer Anmeldung ohne 2FA, Einschalten nie');
$sw = (string)file_get_contents($root . '/sw.js');
t((bool)preg_match('#if \(/\\\\/g18\[\^/\]\*\$/\.test\(u\.pathname\)\) return;#', $sw) && strpos($sw, 'g18') < strpos($sw, "r.mode === 'navigate'") && !str_contains((string)file_get_contents($root . '/nexus-sw.js'), "addEventListener('fetch'"),
  'Service-Worker: g18* nie abgefangen/zwischengespeichert (vor dem Offline-Ersatz), nexus-sw.js ohne fetch');

@array_map('unlink', glob($tmp . '/sess_*') ?: []);
echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN" : "Alle $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
