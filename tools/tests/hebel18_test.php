<?php
require_once __DIR__ . '/_2fa.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 18+-Sperre – ein Hebel, drei Stufen (inc/modules/hebel18.php, inc/admin/hebel18_card.php).
 * Standard = Stufe 2 (unverändert); Stufe 1 „Nur noch Team“ (v18_allowed/botsso_verified18, nx_nsfw_allowed, g18_gate_base, Bot-/Telegram-Prüfung der Webseite,
 * Rolle verified18); Stufe 3 „Offen mit Warnung“ (Warnseite ohne 18+-Inhalt, noindex, nicht in Suche/Wörterbuch; öffnet NIE Inhalte für Unverifizierte);
 * Not-Aus gewinnt vor jeder Stufe; Umschalten nur Besitzerin/RootAdmin (serverseitig), Stufe 3 nur mit Haken, Protokoll alt → neu. Nur Attrappen.
 *   php tools/tests/hebel18_test.php                   (SQLite)
 *   php tools/ci/my.php tools/tests/hebel18_test.php   (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnhb18-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
const T_SECRET = 'test-secret-0123456789-abcdefghijklmnopq';
putenv('GN_BOT_SSO_SECRET=' . T_SECRET);
putenv('GN_BOT_SSO_URL=https://bot.example');
$_SERVER['REMOTE_ADDR'] = '203.0.113.64';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/modules/botsso.php';
require_once __DIR__ . '/../../inc/modules/botapi.php';
require_once __DIR__ . '/../../inc/modules/ghost18.php';
require_once __DIR__ . '/../../inc/modules/hebel18.php';
require_once __DIR__ . '/../../inc/admin/hebel18_card.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$db = site_db(); $nx = nx_db();
acc_schema();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
$db->prepare('DELETE FROM settings WHERE key = ?')->execute([HB18_KEY]);
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$ev = fn(string $a, string $detail = '') => (int)$one('SELECT COUNT(*) FROM event_log WHERE action = ? AND nsfw = 1' . ($detail !== '' ? ' AND detail LIKE ?' : ''), $detail !== '' ? [$a, '%' . $detail . '%'] : [$a]);

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('hbown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $O]);
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['HB' . bin2hex(random_bytes(4))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$R_MEM = $mkrole(['media.browse']);                  // normale Mitglieder-Rolle
$R_TEAM = $mkrole(['bans.manage']);                  // Team: Moderations-/Zentrale-Recht
$R_MOD = $mkrole(['voice.moderate']);                // Team: „.moderate“
$R_NSFWM = $mkrole(['nsfw.browse']);                 // 18+-Galerie-Recht allein macht kein Team
$M = auth_create('hbmem' . $sfx, $PW, $R_MEM, 'Mitglied');
$T = auth_create('hbtea' . $sfx, $PW, $R_TEAM, 'Team');
$T2 = auth_create('hbmod' . $sfx, $PW, $R_MOD, 'Moderation');
$G = auth_create('hbgal' . $sfx, $PW, $R_NSFWM, 'Galerie');
$U = auth_create('hbunv' . $sfx, $PW, $R_TEAM, 'Team ohne Alter');
$A2 = auth_create('hbadm' . $sfx, $PW, 1, 'Zweit-Admin');   // normaler Admin (Systemrolle) – nicht RootAdmin
$S = auth_create('hbsup' . $sfx, $PW, $R_MEM, 'RootAdmin');
foreach ([$O, $A2, $S] as $id) totp_enable($id, $SECRET);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($O)['username'] . "\n" . user_load($S)['username'] . "\n");
$verify = function (int $uid) use ($db) { acc18_apply($uid, 30, 'Persönlich bekannt, Alter sicher (Test)', 'Besitzerin (Test)'); $db->prepare('UPDATE age_manual_acc SET nsfw_on = 1 WHERE user_id = ?')->execute([$uid]); };
foreach ([$M, $T, $T2, $G, $S, $A2] as $id) $verify($id);   // $U bleibt unverifiziert
$db->prepare("DELETE FROM age_manual_acc WHERE user_id = ?")->execute([$O]);   // Besitzerin: Verified 18+ ohne Datensatz, nur NSFW-Schalter
$db->prepare("INSERT INTO age_manual_acc (user_id, status, valid_until, granted_at, granted_by, note, nsfw_on) VALUES (?, 'abgelaufen', ?, ?, 'x', 'x', 1)")->execute([$O, time() - 10, time() - 100]);
$ux = fn(int $id) => user_load($id);
$allowed = fn(int $id) => botsso_verified18($ux($id));
$roleV = role_by_slug('verified18');

// ---------- Standard: Stufe 2 ----------
t(hb18_stage() === 2 && hb18_label() === '🔞 18+ verifiziert', 'Einstellung fehlt → Stufe 2 (Standard)');
t($allowed($M) && $allowed($T) && $allowed($G) && $allowed($O) && !$allowed($U), 'Stufe 2: wie bisher – Verified 18+ genügt (Mitglied, Team, Besitzerin); ohne Alter nicht');
set_setting(HB18_KEY, 'quatsch'); t(hb18_stage() === 2, 'unbekannter Wert → Stufe 2'); set_setting(HB18_KEY, '');
t(hb18_warn_applies(null) && hb18_warn_applies($ux($U)) && !hb18_warn_applies($ux($M)), 'Stufe 2: Seite „403 · 18+“ für Gäste und Ungeprüfte, nie für Geprüfte');
t(!str_contains(hb18_warn_html(null, 'g18.php'), 'signup=1') && str_contains(hb18_warn_html(null, 'g18.php'), 'admin.php?next=g18.php'), 'Stufe 2: Gast bekommt „Anmelden“, keine Registrierung');

// ---------- Team-Erkennung ----------
t(hb18_team_uid($O) && hb18_team_uid($S) && hb18_team_uid($T) && hb18_team_uid($T2) && hb18_team_uid($A2) && !hb18_team_uid($M) && !hb18_team_uid($G) && !hb18_team_uid(0) && !hb18_team_uid(99999999),
    'Team = Besitzerin, RootAdmin, Admin, Team-/„.moderate“-Recht; Mitglied und 18+-Galerie-Recht allein nicht');
t(!hb18_team_uid($T, $ux($T) + ['preview' => ['role' => 'x']]) && !hb18_team_uid($O, ['id' => $O, 'preview' => ['role' => 'x']]), '„Ansicht als Rolle“ zählt nie als Team');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$T2]); t(!hb18_team_uid($T2), 'gesperrtes Konto → kein Team'); $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$T2]);

// ---------- Stufe 1: Nur noch Team ----------
set_setting(HB18_KEY, '1');
t(hb18_stage() === 1, 'Stufe 1 gesetzt');
t(!$allowed($M) && !$allowed($G) && !v18_allowed($ux($M)) && !v18_allowed(['id' => $M]) && !v18_allowed(['id' => $M], true), 'Stufe 1: verifiziertes Nicht-Team-Konto → kein 18+ (auch Verwaltungs-/Abgleichsprüfung)');
t($allowed($T) && $allowed($T2) && $allowed($S) && $allowed($A2), 'Stufe 1: verifiziertes Team (Recht/Moderation/RootAdmin/Admin) → 18+ wie gewohnt');
$db->prepare("UPDATE age_manual_acc SET status = 'aktiv', valid_until = ? WHERE user_id = ?")->execute([time() + 86400, $O]);
t($allowed($O), 'Stufe 1: Besitzerin (Verified 18+ ohne Prüfdatensatz, NSFW an) → 18+');
t(!$allowed($U), 'Stufe 1: Team ohne Verified 18+ → trotzdem kein 18+ (das normale Tor bleibt Pflicht)');
t(!v18_allowed($ux($T) + ['preview' => ['role' => 'x']]), 'Stufe 1: „Ansicht als Rolle“ → kein 18+');
t(!botsso_nsfw18(array_replace($ux($M), ['permissions' => ['nsfw.browse']])) && botsso_nsfw18(array_replace($ux($T), ['permissions' => array_merge(roles_user_permissions($T), ['nsfw.browse'])])) && !in_array('nsfw18', botsso_ticket_perms(array_replace($ux($M), ['permissions' => array_merge(roles_user_permissions($M), ['nsfw.browse'])])), true),
    'Stufe 1: Bot-Ticket-Recht „nsfw18“ nur für Team');
// Ghost18-Tor
t(g18_gate_base($ux($M)) === 'team' && g18_gate_base($ux($G)) === 'team' && g18_gate_base($ux($T)) !== 'team' && g18_gate_base($ux($O)) !== 'team' && g18_gate_base($ux($S)) !== 'team', 'Stufe 1: g18_gate_base → „team“ für Nicht-Team, nie für Team/Besitzerin/RootAdmin');
t(str_contains(g18_reason_text('team'), 'Team') && g18_reason_text('team') !== 'Kein Zugang.', 'Grund „team“ hat einen neutralen Text');
// Nexus-Konten (App-Endpunkte): gn_<Nr.> und VRChat-Verbindung
$nxacc = function (string $vid) use ($nx) {
    $nx->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$vid]);
    $nx->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned, age_src) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0, 'web')")->execute([$vid, 'X', time(), time(), time(), time() + 86400]);
    return nx_account($vid);
};
$aM = $nxacc('gn_' . $M); $aT = $nxacc('gn_' . $T);
$vidM = 'usr_' . substr(md5('m' . $sfx), 0, 8) . '-1111-2222-3333-444444444444'; $vidT = 'usr_' . substr(md5('t' . $sfx), 0, 8) . '-1111-2222-3333-444444444444'; $vidN = 'usr_' . substr(md5('n' . $sfx), 0, 8) . '-1111-2222-3333-444444444444';
foreach ([[$M, $vidM], [$T, $vidT]] as [$uid, $v]) { vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]); vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $v, 'V' . $uid, '', time()]); }
$bM = $nxacc($vidM); $bT = $nxacc($vidT); $bN = $nxacc($vidN);   // $bN: Nexus-Konto ohne Webseiten-Konto (nur App)
set_setting(HB18_KEY, '2');
t(nx_nsfw_allowed($aM) && nx_nsfw_allowed($aT) && nx_nsfw_allowed($bM) && nx_nsfw_allowed($bT) && nx_nsfw_allowed($bN), 'Stufe 2: alle verifizierten Nexus-Konten (gn_, VRChat, nur App) → 18+');
set_setting(HB18_KEY, '1');
t(!nx_nsfw_allowed($aM) && !nx_nsfw_allowed($bM) && nx_nsfw_allowed($aT) && nx_nsfw_allowed($bT), 'Stufe 1: Nexus-Konto → nur wenn das verbundene Webseiten-Konto Team ist');
t(!nx_nsfw_allowed($bN) && !hb18_nexus_ok(['vrc_id' => '']) && !hb18_nexus_ok(['vrc_id' => 'gn_99999999']), 'Stufe 1: App-Konto ohne Webseiten-Konto / leer / unbekannt → nein (fail closed)');
// Bot-/Telegram-Prüfung der Webseite (siteapi → node_discord adult.js): „verify18“
$did = fn() => '81' . substr(str_pad((string)random_int(0, PHP_INT_MAX), 16, '0'), 0, 16);
$DM = $did(); $DT = $did();
$db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$DM, $M]); $db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$DT, $T]);
$call = function (string $a, array $d = []) { $body = json_encode($d + ['a' => $a, 'ts' => time(), 'n' => bin2hex(random_bytes(16))]); return botapi_handle($body, botapi_sign($body, T_SECRET)); };
set_setting('botapi_nonces', '{}');
set_setting(HB18_KEY, '2'); $r2 = $call('verify18', ['ids' => [$DM, $DT]]);
set_setting(HB18_KEY, '1'); $r1 = $call('verify18', ['ids' => [$DM, $DT]]);
t(is_array($r2[1]['verified'] ?? null) && in_array($DM, $r2[1]['verified'], true) && in_array($DT, $r2[1]['verified'], true), 'Bot „verify18“ Stufe 2: Mitglied + Team verifiziert');
t(is_array($r1[1]['verified'] ?? null) && !in_array($DM, $r1[1]['verified'], true) && in_array($DT, $r1[1]['verified'], true), 'Bot „verify18“ Stufe 1: Nicht-Team → nicht verifiziert (Discord-/Telegram-18+ folgt der Webseite), Team ja');
// Rolle verified18 (GhostChat-🔞-Räume über den Abgleich)
$st = roles_managed_state($M); $stT = roles_managed_state($T);
t(($st['verified18'] ?? null) === false && ($stT['verified18'] ?? null) === true, 'Stufe 1: Rolle „verified18“ (Soll-Stand) nur für Team – Chat-Abgleich folgt');
set_setting(HB18_KEY, '2'); t((roles_managed_state($M)['verified18'] ?? null) === true, 'zurück auf Stufe 2: Rolle wieder Soll');
// NSFW-Links (Link-Hubs, Suche): immer nur hinter dem 18+-Tor (v18_allowed); Stufe 1 → zusätzlich nur Team; show_nsfw öffnet nie etwas für Gäste
$lnk = ['url' => 'https://x.example', 'nsfw' => true]; $sfwl = ['url' => 'https://y.example'];
set_setting('show_nsfw', '1');
$asUser = function (int $id) { test_2fa_session($id); return current_user(true); };
$asUser($M); set_setting(HB18_KEY, '2'); $v2 = nsfw_visible($lnk);
set_setting(HB18_KEY, '1'); $v1M = nsfw_visible($lnk); $v1Ms = nsfw_visible($sfwl) && nsfw_visible(['url' => 'https://z.example'], 'Adult 18+') === false;
$asUser($T); $v1T = nsfw_visible($lnk);
unset($_SESSION['auth']); current_user(true); $v1G = nsfw_visible($lnk); set_setting(HB18_KEY, '2'); $v2G = nsfw_visible($lnk);
set_setting('show_nsfw', '0');
t($v2 && !$v2G && !$v1M && $v1Ms && $v1T && !$v1G, 'NSFW-Links: Stufe 2 nur Verified (Gast trotz show_nsfw nicht); Stufe 1 nur Team (Mitglied/Gast nicht, auch nicht per Kategorie), SFW-Links bleiben');
// Not-Aus gewinnt
set_setting(HB18_KEY, '1'); set_setting('discord_nsfw_off', '1');
t(!$allowed($T) && !hb18_warn_applies(null), 'Not-Aus: auch Team ohne 18+ (Stufe 1)');
set_setting(HB18_KEY, '3');
t(!$allowed($T) && !$allowed($M) && !hb18_warn_applies(null) && !hb18_warn_applies($ux($U)), 'Not-Aus + Stufe 3: kein 18+ UND keine Warnseite (alles wie bisher zu)');
set_setting('discord_nsfw_off', '');

// ---------- Stufe 3: Offen mit Warnung ----------
set_setting(HB18_KEY, '3');
t($allowed($M) && $allowed($T) && !$allowed($U), 'Stufe 3 öffnet NICHTS: wer geprüft ist, hat 18+ wie bisher; Ungeprüfte weiter nicht');
t(!v18_allowed(['id' => $U]) && !v18_allowed(['id' => 0]), 'Stufe 3: Ungeprüfte/anonym: v18_allowed bleibt false');
t(hb18_warn_applies(null) && hb18_warn_applies($ux($U)) && !hb18_warn_applies($ux($M)) && !hb18_warn_applies($ux($O)) && !hb18_warn_applies($ux($T) + ['preview' => ['role' => 'x']]), 'Stufe 3: Warnseite für Gäste + Unverifizierte; nicht für Verifizierte, nicht in der Vorschau');
$hGuest = hb18_warn_html(null, 'g18.php'); $hHostile = hb18_warn_html(null, 'g18.php?s=toys&x=<script>'); $hUser = hb18_warn_html($ux($U), 'regeln18.php');
t(str_contains($hGuest, 'Ab hier 18+ – Zugang nur nach Altersprüfung') && str_contains($hGuest, 'Konto anlegen + Alter prüfen') && str_contains($hGuest, '>Anmelden<') && str_contains($hGuest, '>Zurück<'), 'Warnseite (Gast): Hinweis + Konto anlegen + Alter prüfen + Anmelden + Zurück');
t(str_contains($hUser, 'Alter prüfen') && !str_contains($hUser, 'Konto anlegen') && !str_contains($hUser, '>Anmelden<') && str_contains($hUser, '>Zurück<'), 'Warnseite (angemeldet): Alter prüfen + Zurück, keine Registrierung');
t(str_contains($hGuest, 'name="robots" content="noindex, nofollow, noarchive"') && !str_contains($hGuest, '<script') && !str_contains($hHostile, 'toys') && !str_contains($hHostile, '<script') && str_contains($hGuest, 'next=g18.php"'), 'Warnseite: noindex, kein Skript, nichts aus der Anfrage gespiegelt (nur Dateiname im Rücksprung)');
$bad = ['nsfw', 'ghost18', 'darkroom', 'strip', 'toy', 'kink', 'fetisch', 'porn', 'sex', 'tresor', 'ghostchat', 'e621', '<img', '<video', 'og:'];
$hits = array_filter($bad, fn($w) => stripos($hGuest . $hUser, $w) !== false);
t(!$hits, 'Warnseite enthält keinen 18+-Inhalt/-Titel/-Bild/-Vorschau (' . implode(',', $hits) . ')');
foreach (['assets/js/site-dict.js', 'assets/i18n/site.tsv', 'search.php', 'feed.php', 'fed.php', 'ap.php', 'api.php'] as $f) {
    $c = (string)@file_get_contents(__DIR__ . '/../../' . $f);
    if ($c === '') continue;
    t(!str_contains($c, 'Ab hier 18+') && !str_contains($c, 'hb18_') && !preg_match('/^[^\/\n].*\b(g18\.php|regeln18\.php|daten18\.php)/m', $c), 'Warnseite/18+-Adressen stehen nicht in ' . $f);
}
$ref = hb18_warn_html(null, '../../etc/passwd'); t(str_contains($ref, 'next=index.php"'), 'Rücksprung nur ein einfacher Dateiname (sonst index.php)');

// ---------- Umschalten ----------
set_setting(HB18_KEY, '');
$before = $ev('18+-Sperre geändert');
test_2fa_session($O);
t(hb18_can_switch($ux($O)) && !hb18_can_switch($ux($M)) && !hb18_can_switch($ux($T)) && !hb18_can_switch($ux($A2)) && !hb18_can_switch(null) && !hb18_can_switch($ux($O) + ['preview' => ['role' => 'x']]),
    'Umschalten darf nur die Besitzerin – nie Mitglied, Team, normaler Admin, anonym, „Ansicht als Rolle“');
t(throws(fn() => hb18_set($ux($M), 1, false), '/nur die Besitzerin und RootAdmins/') && throws(fn() => hb18_set($ux($T), 3, true)) && throws(fn() => hb18_set($ux($A2), 1, true)) && throws(fn() => hb18_set(null, 1, true)) && hb18_stage() === 2, 'Nicht-Besitzerin/RootAdmin → abgelehnt, nichts geändert');
t(throws(fn() => admin_hb18_post($ux($M), ['stage' => '1'])) && hb18_stage() === 2, 'Karten-Handler lehnt Nicht-Besitzerin ab');
test_2fa_off();
t(throws(fn() => hb18_set($ux($O), 1, false)) && hb18_stage() === 2 && $ev('18+-Sperre ändern abgelehnt', 'ohne 2FA') >= 1, 'Besitzerin ohne 2FA-Anmeldung → abgelehnt (wie alle 18+-Verwaltungsaktionen), protokolliert');
test_2fa_session($O);
set_setting('task_roles_last', (string)time());
$msg = hb18_set($ux($O), 1, false);
t(setting('task_roles_last') === '0', 'Umschalten macht den Rollen-Abgleich (Verified 18+) sofort fällig');
t(hb18_stage() === 1 && str_contains($msg, 'Nur noch Team') && setting(HB18_KEY) === '1', 'Besitzerin → Stufe 1 (ohne Haken)');
t(throws(fn() => hb18_set($ux($O), 3, false), '/Haken/') && hb18_stage() === 1, 'Stufe 3 ohne Bestätigung → abgelehnt (serverseitig)');
t(throws(fn() => admin_hb18_post($ux($O), ['stage' => '3'])) && hb18_stage() === 1, 'Stufe 3 ohne Haken über den Karten-Handler → abgelehnt');
t(throws(fn() => hb18_set($ux($O), 4, true), '/Unbekannte/') && throws(fn() => hb18_set($ux($O), 0, true)) && hb18_stage() === 1, 'unbekannte Stufe → abgelehnt');
hb18_set($ux($O), 3, true); t(hb18_stage() === 3, 'Besitzerin → Stufe 3 mit Haken');
admin_hb18_post($ux($O), ['stage' => '2']); t(hb18_stage() === 2, 'Besitzerin → Stufe 2 über den Karten-Handler');
t(str_contains(hb18_set($ux($O), 2, false), 'schon'), 'gleiche Stufe → freundliche Meldung');
t($ev('18+-Sperre geändert') - $before === 3 && $ev('18+-Sperre geändert', 'Stufe 2 → 1') >= 1 && $ev('18+-Sperre geändert', 'Stufe 1 → 3') >= 1 && $ev('18+-Sperre geändert', 'Stufe 3 → 2') >= 1, '18+-Protokoll: jede Änderung mit alt → neu');
t($ev('18+-Sperre ändern abgelehnt') >= 6, '18+-Protokoll: abgelehnte Versuche (Nicht-Berechtigte, Stufe 3 ohne Haken)');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE detail LIKE '%Stufe 2 → 3%' OR detail LIKE '%Stufe 1 → 3%'") === 0, 'allgemeines Audit-Log enthält keine 18+-Einzelheiten');
// RootAdmin: nur mit eigener 2FA-Sitzung und eigenem Verified 18+
test_2fa_session($S);
t(hb18_can_switch($ux($S)), 'RootAdmin in eigener 2FA-Sitzung mit Verified 18+ darf umschalten');
unset($_SESSION['auth']); current_user(true);
t(!hb18_can_switch($ux($S)) && throws(fn() => hb18_set($ux($S), 1, true)) && hb18_stage() === 2, 'RootAdmin ohne eigene Sitzung (Bot/API/App) → abgelehnt');
test_2fa_session($S); $db->prepare('DELETE FROM age_manual_acc WHERE user_id = ?')->execute([$S]);
t(!hb18_can_switch($ux($S)), 'RootAdmin ohne eigenes Verified 18+ → abgelehnt');
$verify($S);
// Karte
test_2fa_session($O);
$card = sv_hebel18_card($ux($O));
t(str_contains($card, 'name="stage"') && str_contains($card, 'value="1"') && str_contains($card, 'value="2" checked') && str_contains($card, 'value="3"') && str_contains($card, 'role="radiogroup"') && str_contains($card, HB18_CONFIRM3)
  && str_contains($card, 'Gäste sehen an 18+-Adressen eine Warnseite mit Registrierung + Altersprüfung – keine Inhalte (Jugendschutz)'), 'Karte: drei Radios (Standard gewählt), Haken-Text, Beschreibung Stufe 3');
t(sv_hebel18_card($ux($M)) === '' && sv_hebel18_card($ux($T)) === '' && sv_hebel18_card(null) === '' && sv_hebel18_card($ux($O) + ['preview' => ['role' => 'x']]) === '', 'Karte: für alle anderen nichts im HTML');
t(HB18_ADMIN_ACTIONS === ['sv_hb18' => 'system.manage'], 'Karten-Aktion an system.manage gebunden (Handler prüft zusätzlich)');
$ov = adm_overview($ux($O) + ['permissions' => ['admin.access']]);
t(!isset($ov['adult_stage']) || $ov['adult_stage'] === 2, 'Zentrale-Übersicht zeigt die Stufe nur für RootAdmin/Besitzerin');

// ---------- HTTP (lokaler Test-Server): die echten 18+-Adressen je Stufe ----------
require_once __DIR__ . '/_csrf.php';
$root = realpath(__DIR__ . '/../..');
$cfg = $tmp . '/cfg.json'; file_put_contents($cfg, json_encode($GLOBALS['__db_cfg'] ?? null));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($cfg, true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($u, 13))); $_SESSION["auth"]["factors"] = ["password"]; echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["g18.php", "regeln18.php", "daten18.php", "nsfw.php", "strip.php", "chat18.php", "medien.php", "index.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$HO = 'http://localhost:' . $port;
$req = function (string $path, string $jar, string $method = 'GET') use ($HO, $port): array {
    $ch = curl_init($HO . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1'],
        CURLOPT_HTTPHEADER => ['Sec-Fetch-Mode: navigate', 'Sec-Fetch-Dest: document', 'Accept: text/html'], CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($method === 'HEAD') curl_setopt($ch, CURLOPT_NOBODY, true); elseif ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, 'x=1');
    $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $c, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
};
$isWarn = fn(array $r) => $r['code'] === 403 && str_contains($r['body'], 'Ab hier 18+ – Zugang nur nach Altersprüfung') && stripos($r['head'], 'X-Robots-Tag: noindex') !== false && stripos($r['head'], 'no-store') !== false;
try {
    $jg = $tmp . '/jar_g'; $jm = $tmp . '/jar_m'; $ju = $tmp . '/jar_u'; $jt = $tmp . '/jar_t';
    foreach ([[$jm, $M], [$ju, $U], [$jt, $T]] as [$j, $id]) { @unlink($j); $req('/__testlogin/' . $id, $j); }
    @unlink($jg);
    $pages = ['/g18.php', '/g18.php?s=toys', '/regeln18.php', '/daten18.php', '/nsfw.php', '/strip.php', '/strip.php?p=0123456789abcdef01234567', '/chat18.php', '/medien.php?modus=nsfw'];
    set_setting(HB18_KEY, '2'); set_setting('discord_nsfw_off', '');
    $ok2 = true; foreach ($pages as $pg) { $r = $req($pg, $jg); if (!$isWarn($r) || str_contains($r['body'], 'signup=1') || preg_match('/toys|Spielzeug|Tresor|Kink|Darkroom|GhostStrip|NSFW|<script|<img|<video/i', str_replace('next=nsfw.php', '', $r['body']))) { $ok2 = false; echo "   Gast $pg → " . $r['code'] . "\n"; } }
    t($ok2, 'HTTP Stufe 2: Gast sieht an jeder 18+-Adresse die Seite „403 · 18+“ ohne Inhalt, Dienstnamen oder Registrierung');
    $ok2 = true; foreach (['/g18.php', '/regeln18.php', '/nsfw.php', '/strip.php', '/chat18.php', '/medien.php?modus=nsfw'] as $pg) { $r = $req($pg, $ju); if (!$isWarn($r) || !str_contains($r['body'], 'me.php#age')) { $ok2 = false; echo "   ungeprüft $pg → " . $r['code'] . "\n"; } }
    t($ok2, 'HTTP Stufe 2: angemeldet ohne Altersprüfung → Seite „403 · 18+“ mit „Alter prüfen“');
    $r = $req('/medien.php', $jg); t($r['code'] === 200 && !$isWarn($r), 'HTTP Stufe 2: normale Medien-Seite für Gäste unverändert');
    $r = $req('/medien.php?box=abc', $jg); t(!$isWarn($r) && !str_contains($r['body'], 'Ab hier 18+'), 'HTTP Stufe 2: Datei-Abruf ohne Recht bleibt ohne 18+-Hinweis');
    $r = $req('/medien.php?modus=nsfw', $jm); t(!$isWarn($r), 'HTTP Stufe 2: geprüft → nie die Seite „403 · 18+“');
    $r = $req('/g18.php', $jg); t(str_contains($r['body'], 'admin.php?next=g18.php'), 'HTTP Stufe 2: von dort zur Anmeldung und zurück');
    $r = $req('/regeln18.php', $jm); t($r['code'] === 200 && !$isWarn($r), 'HTTP Stufe 2: verifiziertes Mitglied → Regeln 18+ (unverändert)');
    $r = $req('/regeln18.php', $ju); t($isWarn($r), 'HTTP Stufe 2: Regeln 18+ für Ungeprüfte → Seite „403 · 18+“');
    // Formulare, HEAD und Datei-/Kombi-Parameter: nie die Seite
    $ok2 = true; foreach ($pages as $pg) foreach (['POST', 'HEAD'] as $mt) foreach ([$jg, $ju] as $j) { $r = $req($pg, $j, $mt); if (str_contains($r['body'], 'Ab hier 18+') || ($j === $jg && $mt === 'HEAD' && $r['code'] === 403)) { $ok2 = false; echo "   $mt $pg → " . $r['code'] . "\n"; } }
    t($ok2, 'HTTP Stufe 2: POST und HEAD bekommen nie die Seite');
    $ok2 = true; foreach (['/medien.php?modus[]=nsfw', '/medien.php?modus=NSFW', '/medien.php?modus=nsfw&img=abc&s=x', '/medien.php?modus=nsfw&img[]=a', '/medien.php?modus=nsfw&box=abc', '/g18.php?dict=1', '/g18.php?gwm=abc', '/strip.php?m=abc&p=0123456789abcdef01234567', '/nsfw.php?img=abc&s=x'] as $pg)
        foreach ([$jg, $ju] as $j) { $r = $req($pg, $j); if (preg_match('/18\+|🔞|NSFW/u', strip_tags($r['body']))) { $ok2 = false; echo "   $pg → " . $r['code'] . "\n"; } }
    t($ok2, 'HTTP Stufe 2: Bild-, Datei- und Kombi-Parameter bleiben ohne 18+-Hinweis');
    // Zurücknehmen geht auch ohne gültige Altersprüfung; Bann, NSFW aus, Ein-Klick-Privat, abgelaufen
    $db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$U]);
    $db->prepare('INSERT INTO g18_optin (user_id, adult_ok, on_at, updated) VALUES (?, 1, ?, ?)')->execute([$U, time(), time()]);
    $r = $req('/g18.php', $ju); t($r['code'] === 403 && !$isWarn($r) && str_contains($r['body'], 'value="g18_optout"'), 'HTTP Stufe 2: eingeschaltet, Altersprüfung fehlt → „ausschalten“ bleibt erreichbar');
    $db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$U]);
    foreach (['chat18', 'strip', 'adult94', 'bans'] as $mod) require_once __DIR__ . '/../../inc/modules/' . $mod . '.php';
    ch18_schema(); $db->prepare('INSERT INTO chat18_optin (user_id, created) VALUES (?, ?)')->execute([$U, time()]);
    $r = $req('/chat18.php', $ju); t(!$isWarn($r) && str_contains($r['body'], 'Zustimmung widerrufen'), 'HTTP Stufe 2: Zustimmung zu den Räumen bleibt ohne Altersprüfung widerrufbar');
    $db->prepare('DELETE FROM chat18_optin WHERE user_id = ?')->execute([$U]);
    strip_schema(); $db->prepare('INSERT INTO strip_optin (user_id, uname, created) VALUES (?, ?, ?)')->execute([$U, (string)user_load($U)['username'], time()]);
    $r = $req('/strip.php', $ju); t(!$isWarn($r) && str_contains($r['body'], STRIP_OPTOUT_ACT), 'HTTP Stufe 2: Freigabe bleibt ohne Altersprüfung zurücknehmbar');
    $db->prepare('DELETE FROM strip_optin WHERE user_id = ?')->execute([$U]);
    $r = $req('/g18.php', $ju); $r2 = $req('/chat18.php', $ju); $r3 = $req('/strip.php', $ju); t($isWarn($r) && $isWarn($r2) && $isWarn($r3), 'HTTP Stufe 2: nichts mehr zurückzunehmen → Seite „403 · 18+“');
    // geprüft mit NSFW aus / Ein-Klick-Privat → nie die Seite; Prüfung abgelaufen → Seite; Vorschau, Dienst-Konto und Bann → nie
    $db->prepare('UPDATE age_manual_acc SET nsfw_on = 0 WHERE user_id = ?')->execute([$G]); t(!$allowed($G) && !hb18_warn_applies($ux($G)), 'Stufe 2: geprüft, NSFW aus → keine Seite');
    $db->prepare('UPDATE age_manual_acc SET nsfw_on = 1 WHERE user_id = ?')->execute([$G]);
    a94_private_person($G, true, 'web'); t(!$allowed($G) && !hb18_warn_applies($ux($G)), 'Stufe 2: geprüft, Ein-Klick-Privat → keine Seite'); a94_private_person($G, false, 'web');
    $old = (int)$one('SELECT valid_until FROM age_manual_acc WHERE user_id = ?', [$G]);
    $db->prepare('UPDATE age_manual_acc SET valid_until = ? WHERE user_id = ?')->execute([time() - 5, $G]); t(hb18_warn_applies($ux($G)), 'Stufe 2: Prüfung abgelaufen → Seite „403 · 18+“');
    $db->prepare("UPDATE age_manual_acc SET status = 'aktiv', valid_until = ?, nsfw_on = 1 WHERE user_id = ?")->execute([$old, $G]);
    t(!hb18_warn_applies($ux($O)) && !hb18_warn_applies($ux($U) + ['preview' => ['role' => 'x']]), 'Stufe 2: Besitzerin und „Ansicht als Rolle“ → keine Seite');
    $db->prepare('UPDATE users SET service_account = 1 WHERE id = ?')->execute([$U]); t(!hb18_warn_applies($ux($U)), 'Stufe 2: Dienst-Konto → keine Seite'); $db->prepare('UPDATE users SET service_account = 0 WHERE id = ?')->execute([$U]);
    $db->prepare("INSERT INTO bans (user_id, label, category, reason, note, kind, start_at, end_at, perm_since, state, created_by, created_name, created, updated) VALUES (?, 'x', 'other', 'Test', '', 'perm', ?, 0, ?, 'active', ?, 'x', ?, ?)")->execute([$U, time(), time(), $O, time(), time()]);
    $bid = (int)$db->lastInsertId(); $db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$bid, (string)$U, time()]);
    t(ban_user_banned($U) && !hb18_warn_applies($ux($U)), 'Stufe 2: gebanntes Konto → keine Seite'); $db->prepare('DELETE FROM ban_links WHERE ban_id = ?')->execute([$bid]); $db->prepare('DELETE FROM bans WHERE id = ?')->execute([$bid]);
    t(hb18_warn_applies($ux($U)), 'Stufe 2: Bann aufgehoben → wieder die Seite');

    set_setting(HB18_KEY, '3');
    $all = true; foreach ($pages as $pg) { $r = $req($pg, $jg); if (!$isWarn($r)) { $all = false; echo "   Gast $pg → " . $r['code'] . "\n"; } }
    t($all, 'HTTP Stufe 3: Gast bekommt an allen 18+-Adressen (g18, g18?s=…, Regeln, Daten, nsfw, GhostStrip, 🔞-Räume) die Warnseite (403, noindex, no-store)');
    $r = $req('/g18.php?s=toys', $jg);
    t($isWarn($r) && !preg_match('/toys|Spielzeug|Tresor|Kink|Darkroom|GhostStrip|NSFW|<script|<img|<video/i', $r['body']), 'HTTP Stufe 3: Warnseite ohne 18+-Titel/Inhalt/Skript/Bild, spiegelt die Anfrage nicht');
    $all = true; foreach (['/g18.php', '/regeln18.php', '/nsfw.php'] as $pg) { $r = $req($pg, $ju); if (!$isWarn($r) || !str_contains($r['body'], 'me.php#age') || str_contains($r['body'], 'signup=1')) $all = false; }
    t($all, 'HTTP Stufe 3: angemeldet ohne Altersprüfung → Warnseite mit „Alter prüfen“ (Mein Bereich), ohne Registrierung');
    $r = $req('/regeln18.php', $jm); t($r['code'] === 200 && !$isWarn($r) && !str_contains($r['body'], 'Ab hier 18+'), 'HTTP Stufe 3: verifiziertes Mitglied → Inhalt wie bisher, keine Warnseite');
    $r = $req('/nsfw.php', $jm); t($r['code'] === 302 && !$isWarn($r), 'HTTP Stufe 3: verifiziert → nsfw.php leitet wie bisher weiter');
    $r = $req('/g18.php', $jm); t(!$isWarn($r) && !str_contains($r['body'], 'Ab hier 18+'), 'HTTP Stufe 3: verifiziert → g18.php ohne Warnseite (eigenes Tor entscheidet)');
    set_setting('discord_nsfw_off', '1');
    $all = true; foreach ($pages as $pg) { $r = $req($pg, $jg); if ($isWarn($r)) $all = false; $r = $req($pg, $ju); if ($isWarn($r)) $all = false; }
    t($all, 'HTTP Stufe 3 + Not-Aus: nirgends eine Warnseite (Not-Aus gewinnt, alles wie bisher zu)');
    set_setting('discord_nsfw_off', '');

    set_setting(HB18_KEY, '1');
    $r = $req('/regeln18.php', $jm); t($r['code'] === 403 && !$isWarn($r) && !str_contains($r['body'], 'Community-Regeln 18+'), 'HTTP Stufe 1: verifiziertes Nicht-Team → kein Inhalt');
    $r = $req('/regeln18.php', $jt); t($r['code'] === 200 && str_contains($r['body'], 'Community-Regeln 18+'), 'HTTP Stufe 1: verifiziertes Team → Inhalt');
    $r = $req('/g18.php', $jm); t($r['code'] === 404 && !str_contains($r['body'], 'nur für das Team') && !$isWarn($r), 'HTTP Stufe 1: g18.php für Nicht-Team ohne das Recht → nicht gefunden, ohne Hinweis');
    $r = $req('/g18.php', $jg); t(!$isWarn($r) && $r['code'] === 302, 'HTTP Stufe 1: Gast → wie bisher (keine Warnseite)');
} finally { if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); } }

set_setting(HB18_KEY, '2');
echo "\n$n Tests, $fails Fehler (" . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
exit($fails ? 1 : 0);
