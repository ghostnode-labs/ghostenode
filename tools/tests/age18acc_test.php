<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Verified 18+ manuell am Webseiten-Konto OHNE Nexus/VRChat (inc/modules/age18acc.php) – EINE 18+-Quelle (botsso_verified18 → v18_allowed).
 * Nur Besitzerin (nie Admin, RootAdmin, Vorschau, Bot/API/Admin-App), Passwort + 2FA (adult_stepup_require), Nachweis-Notiz, höchstens 90 Tage,
 * Ablauf, Entzug, Not-Aus, Rolle „verified18“ automatisch, Bot-/System-Konten nie, später verbundenes Nexus-Konto, Geräte-Freigabe,
 * Anzeige „(* bis …)“ nur in der Zentrale, Vergabe direkt im Reiter Mitglieder der Rolle.
 *   php tools/tests/age18acc_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/age18acc_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnacc18-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.63';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
require_once __DIR__ . '/../../inc/admin/nexus_tabs.php';
require_once __DIR__ . '/../../inc/admin/roles_tab.php';
require_once __DIR__ . '/../../inc/modules/botsso.php';
require_once __DIR__ . '/../../inc/modules/voice.php';
require_once __DIR__ . '/../../inc/modules/darkroom.php';
require_once __DIR__ . '/../../inc/modules/adultpp.php';
require_once __DIR__ . '/../../inc/modules/me.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nx = nx_db();
acc_schema(); fg_schema();
set_setting('discord_nsfw_off', '');
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$ev = fn(string $a) => (int)$one('SELECT COUNT(*) FROM event_log WHERE action = ? AND nsfw = 1', [$a]);
$status = function (string $state, array $fps) { file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false,
    'approvers' => ['state' => $state, 'count' => count($fps), 'fps' => $fps, 'error' => $state === 'fehler' ? 'kaputt' : '']])); };
$status('aus', []);
t(in_array('age_manual_acc', db_tables($db), true) && !array_diff(['user_id', 'status', 'valid_until', 'granted_by', 'note', 'nsfw_on'], db_columns($db, 'age_manual_acc')), 'Migration 16: age_manual_acc (' . $engine . ')');

$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('acown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $O]);
$A2 = auth_create('acadm' . $sfx, $PW, 1, 'Zweit-Admin');
$S = auth_create('acsup' . $sfx, $PW, 1, 'RootAdmin');
foreach ([$O, $A2, $S] as $id) totp_enable($id, $SECRET);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($O)['username'] . "\n" . user_load($S)['username'] . "\n");
$K = auth_create('ackim' . $sfx, $PW, 2);   // Konto ohne Nexus/VRChat
$L = auth_create('aclea' . $sfx, $PW, 2);   // zweites Konto ohne Nexus
$M = auth_create('acmem' . $sfx, $PW, 2);   // normales Mitglied
$B = auth_create('ghnbot' . $sfx, $PW, 2, 'GhostNode Bot');   // Dienst-Konto des Bots
$B2 = auth_create('svc' . $sfx, $PW, 2, 'Dienst'); $db->prepare("UPDATE users SET password_hash = '' WHERE id = ?")->execute([$B2]);   // Konto ohne Passwort
$uO = user_load($O); $uA2 = user_load($A2); $uS = user_load($S); $uK = fn() => user_load($K);
$ok = ['note' => 'Persönlich bekannt seit Jahren, Alter sicher', 'confirm' => '1', 'days' => '30'];
$v18role = role_by_slug('verified18');
$hasRole = fn(int $uid) => $v18role && in_array((int)$v18role['id'], array_map(fn($r) => (int)$r['id'], roles_user_rows($uid)), true);
t((bool)$v18role && !vrc_account($K) && !botsso_verified18($uK()) && !v18_valid_uid($K), 'Ausgangslage: Konto ohne Nexus, kein Verified 18+');
t(acc18_excluded(user_load($B)) && acc18_excluded(user_load($B2)) && !acc18_excluded($uK()) && !acc18_excluded(user_load($M)) && acc18_excluded(null), 'Bot-/Dienst-Konten werden erkannt, normale Konten nicht');
$cids = array_map(fn($u) => (int)$u['id'], acc18_candidates());
t(in_array($K, $cids, true) && !in_array($B, $cids, true) && !in_array($B2, $cids, true) && !in_array($O, $cids, true), 'Auswahl: ohne Bot, Dienst-Konto und Besitzerin');

// ---------- nur die Besitzerin ----------
$ref = $ev('Konto: 18+ manuell vergeben abgelehnt');
test_2fa_session((int)($A2));
t(throws(fn() => acc18_grant($uA2, ['uid' => $K] + $ok), '/Nur die Besitzerin/') && !acc18_row($K), 'Admin (mit Step-up) → abgelehnt');
test_2fa_session((int)($O));   // RootAdmin ohne eigene Sitzung (Bot/API/Admin-App)
t(throws(fn() => acc18_grant($uS, ['uid' => $K] + $ok), '/Nur die Besitzerin/') && !acc18_row($K), 'RootAdmin ohne eigene 2FA-Sitzung → abgelehnt');
test_2fa_session((int)($S));
t(acc18_is_owner($uS) && !adult_mod_ok($uS), 'RootAdmin ohne eigenes Verified 18+: zählt als Besitzerin, aber 18+-Verwaltung wirkt nicht');
t(throws(fn() => acc18_grant($uS, ['uid' => $S] + $ok), '/nie sich selbst/') && !acc18_row($S), 'RootAdmin vergibt sich selbst kein Verified 18+');
acc18_apply($S, 30, 'Persönlich bekannt (Test)', 'Besitzerin (Test)');   // RootAdmin braucht für 18+-Verwaltung selbst Verified 18+ (Review 2026-12-19)
t(acc18_is_owner($uS) && nx_age_is_owner($uS) && rz_is_owner($uS) && adult_mod_ok($uS), '👑 Hauptregel 2026-12-19: RootAdmin in eigener 2FA-Sitzung zählt wie die Besitzerin');
t(throws(fn() => acc18_grant($uO + ['preview' => ['role' => 'x']], ['uid' => $K] + $ok), '/Nur die Besitzerin/'), 'Besitzerin in „Ansicht als Rolle“ → abgelehnt');
t(throws(fn() => acc18_grant(null, ['uid' => $K] + $ok), '/Nur die Besitzerin/'), 'ohne Anmeldung (Bot/API) → abgelehnt');
auth_start_session($uA2); current_user(true);
t(throws(fn() => admin_nexus_post('nx_age_grant_acc', ['uid' => $K] + $ok), '/Nur die Besitzerin/') && !acc18_row($K), 'Zentrale-Aktion als Admin → abgelehnt');
test_2fa_off();
t($ev('Konto: 18+ manuell vergeben abgelehnt') - $ref === 6, 'abgelehnte Versuche im 18+-Protokoll (inkl. Selbstvergabe)');
$routes = '';
foreach (['botapi.php', 'inc/modules/botapi.php', 'adminapi.php', 'api.php', 'inc/modules/webapi.php', 'client.php', 'nexusacct.php'] as $f) $routes .= (string)@file_get_contents(__DIR__ . '/../../' . $f);
t($routes !== '' && strpos($routes, 'acc18_grant') === false && strpos($routes, 'acc18_apply') === false && strpos($routes, 'nx_age_grant_acc') === false, 'Bot, Web-API, Admin-App, Client: kein Weg zur Vergabe');
t(!array_filter(array_keys(ADM_ENDPOINTS), fn($k) => preg_match('/acc18|age|18/i', $k)), 'Admin-App: keine Route');
$uSys = $uA2; $uSys['permissions'][] = 'system.manage';
t(throws(fn() => fg_request($uSys, 'age_grant_acc', 'u' . $K . ' 30 0123456789abcdef')), 'age_grant_acc ist kein Server-Auftrag');

// ---------- Besitzerin: Step-up, Pflichtfelder, 90 Tage, Bots ----------
auth_start_session($uO); current_user(true); test_2fa_off();
t(throws(fn() => acc18_grant($uO, ['uid' => $K] + $ok), '/ohne zweiten Faktor/') && !acc18_row($K), 'ohne 2FA-Anmeldung → abgelehnt');
test_2fa_session($O);
foreach ([['days' => '184'], ['days' => '0'], ['days' => 'x'], ['note' => 'kurz'], ['confirm' => '']] as $bad)
    t(throws(fn() => acc18_grant($uO, ['uid' => $K] + $bad + $ok)) && !acc18_row($K), 'Pflichtfelder/Grenze: ' . json_encode($bad) . ' → abgelehnt');
t(throws(fn() => acc18_grant($uO, ['uid' => $O] + $ok), '/braucht keine/'), 'Besitzerin selbst → nicht nötig');
$m = acc18_grant($uO, ['uid' => $K] + $ok);   // 2026-12-19: keine Passwort-/Code-Felder mehr
$r = acc18_row($K);
t(strpos($m, 'freigegeben bis') !== false && $r['status'] === 'aktiv' && (int)$r['valid_until'] <= time() + 30 * 86400 + 5 && (int)$r['nsfw_on'] === 0 && strpos($r['granted_by'], 'Besitzerin') === 0 && sv_stepup_ok($uO), 'Besitzerin mit 2FA-Anmeldung → eingetragen (NSFW aus)');
t(throws(fn() => acc18_grant($uO, ['uid' => $B] + $ok), '/nie Verified/') && throws(fn() => acc18_grant($uO, ['uid' => $B2] + $ok), '/nie Verified/') && !acc18_row($B) && !acc18_row($B2), 'Bot-/Dienst-Konto: serverseitig nie Verified 18+ (auch mit frischer Bestätigung)');
t($ev('Konto: 18+ manuell vergeben (Besitzerin)') === 1 && (int)$one('SELECT COUNT(*) FROM audit_log WHERE detail LIKE ?', ['%' . $ok['note'] . '%']) === 0, 'Protokoll nur 18+-markiert');
t(v18_valid_uid($K) && !botsso_verified18($uK()), 'gültig, aber NSFW aus → 18+-Inhalte noch zu');
t(acc18_set_nsfw($uK(), true) === 'NSFW eingeschaltet.' && botsso_verified18($uK()) && botsso_nsfw18(array_merge($uK(), ['permissions' => ['nsfw.browse']])), 'NSFW selbst an → botsso_verified18 (EINE Quelle) erlaubt');
t(throws(fn() => acc18_set_nsfw(user_load($M), true)), 'NSFW an ohne Freigabe → abgelehnt');
t($hasRole($K), 'Rolle „verified18“ automatisch gesetzt');
$vo = vo_vrc_part($K);
t($vo['v18'] === true && $vo['vrc_id'] === '', 'GhostVoice erkennt die Konto-Freigabe');
t(dr_deny_reason($uK()) !== 'alter', 'Darkroom-Tor: Verified 18+ zählt (übrige Regeln unverändert)');
t(pp_v18_valid($K), '18++-Voraussetzung erfüllt (gleiche Quelle)');

// ---------- Not-Aus ----------
set_setting('discord_nsfw_off', '1');
t(!botsso_verified18($uK()) && botsso_verified18($uK(), true) && !vo_vrc_part($K)['v18'], 'Not-Aus sperrt überall (nur „Panik aufheben“/Abgleich ignoriert ihn)');
set_setting('discord_nsfw_off', '');

// ---------- Anzeige ----------
t(v18_admin_label($K) === 'Verified 18+ (* bis ' . date('d.m.Y', (int)$r['valid_until']) . ')', 'Zentrale: „Verified 18+ (* bis …)“');
$card = me_age_card($K, ['linked' => false], 'age');
t(strpos($card, '<span class="ok">Verified 18+</span>') !== false && strpos($card, '(*') === false && strpos($card, 'manuell') === false, 'Mein Bereich: wie normales Verified 18+ (kein Stern, kein „manuell“)');
$_GET = ['age_grant_user' => (string)$L]; test_2fa_session((int)($O));
ob_start(); admin_nexus_view('nx_accounts'); $h = ob_get_clean();
t(strpos($h, 'nx_age_grant_acc') !== false && strpos($h, 'Verified 18+ (* bis') !== false, 'Zentrale (Besitzerin): Formular für Konto ohne Nexus + Liste mit Stern');
$_GET = ['tab' => 'roles', 'role' => (string)$v18role['id'], 'rt' => 'members'];
ob_start(); admin_roles_view(current_user(true)); $h = ob_get_clean();
t(strpos($h, 'value="nx_age_grant_acc"') !== false && strpos($h, 'value="nx_age_revoke_acc"') !== false && strpos($h, 'GhostNode Bot') === false && strpos($h, 'ackim' . $sfx) !== false,
    'Rolle „Verified 18+“ → Mitglieder: Vergabe direkt dort, Mitglied mit Entziehen, Bot nie in der Auswahl');
auth_start_session($uA2); current_user(true);
$_GET = ['age_grant_user' => (string)$L];
ob_start(); admin_nexus_view('nx_accounts'); $h = ob_get_clean();
t(strpos($h, 'nx_age_grant_acc') === false, 'Zentrale (Admin): kein Vergabe-Formular');
auth_start_session($uO); current_user(true); $_GET = [];
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(strpos($adm, "acc18_is_owner(\$me) && (int)\$dd['id'] !== (int)\$me['id']") !== false, 'Benutzer-Ansicht: Knopf „＋ 18+ manuell freigeben…“ nur für die Besitzerin');

// ---------- Ablauf ----------
$GLOBALS['__acc18_now'] = time() + 31 * 86400;
t(!v18_valid_uid($K) && !botsso_verified18($uK()) && acc18_row($K)['status'] === 'abgelaufen', 'nach Ablauf überall sofort aus');
unset($GLOBALS['__acc18_now']);
t(!botsso_verified18($uK()), 'abgelaufen bleibt aus');
roles_sync_managed($K);
t(!$hasRole($K), 'Rolle „verified18“ nach Ablauf entzogen');

// ---------- Neu vergeben, Entzug ----------
test_2fa_session((int)($O));
acc18_grant($uO, ['uid' => $K, 'days' => '90'] + $ok);
t((int)acc18_row($K)['nsfw_on'] === 0 && v18_valid_uid($K), 'nach Lücke neu vergeben: NSFW wieder aus (Person schaltet selbst)');
acc18_set_nsfw($uK(), true);
pp_grant($uO, ['uid' => $K] + $ok);
t(pp_active($K) && $hasRole($K), '18++ auf Konto-Freigabe, Rolle wieder da');
t(throws(fn() => acc18_revoke(user_load($M), $K), '/Recht/') && v18_valid_uid($K), 'Mitglied kann nicht entziehen');
t(acc18_revoke($uA2, $K, 'Test') === 'Freigabe entzogen.' && !v18_valid_uid($K) && !botsso_verified18($uK()) && !$hasRole($K) && !pp_active($K) && pp_row($K)['status'] === 'beendet',
    'Admin mit nexus.age entzieht (Schutz steigt) → sofort aus, Rolle weg, 18++ endet');

// ---------- später Nexus-Konto ----------
acc18_grant($uO, ['uid' => $L] + $ok);
$vL = 'usr_abababab-1111-2222-3333-' . substr('abababababab' . $sfx, 0, 12);
$nx->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'L', ?, ?, '', 0, 0, 0, 0)")->execute([$vL, time(), time()]);
vrc_save_account($L, ['id' => $vL, 'displayName' => 'L'], ['auth' => 'x']);
acc18_set_nsfw(user_load($L), true);
t(v18_valid_uid($L) && botsso_verified18(user_load($L)), 'Nexus-Konto ohne 18+: Konto-Freigabe gilt weiter');
$nx->prepare("UPDATE nexus_accounts SET age_src = 'web', age_until = ?, age_status = '18+', nsfw_on = 0 WHERE vrc_id = ?")->execute([time() + 90 * 86400, $vL]);
t(v18_valid_uid($L) && !botsso_verified18(user_load($L)), 'Nexus-Verifizierung vorhanden → deren NSFW-Schalter gilt (aktuelle Quelle)');
$nx->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$vL]);
t(!v18_valid_uid($L) && !botsso_verified18(user_load($L)), 'gesperrtes Nexus-Konto sperrt auch die Konto-Freigabe (fail closed)');
t(throws(fn() => acc18_grant($uO, ['uid' => $L] + $ok), '/gesperrt/'), 'Vergabe an Konto mit gesperrtem Nexus-Konto → abgelehnt');

// ---------- Geräte-Freigabe ----------
$Q = auth_create('acque' . $sfx, $PW, 2);
$status('an', [str_repeat('ab', 32)]);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($S)['username'] . "\n");   // Besitzerin ohne RootAdmin-Status: Geräte-Freigabe bleibt
$m = acc18_grant($uO, ['uid' => $Q] + $ok);
$row = $db->query("SELECT * FROM admin_approvals WHERE action = 'age_grant_acc' ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC);
t(strpos($m, 'Admin-App') !== false && $row && (int)$row['self_req'] === 1 && $row['arg'] === acc18_fg_arg($Q, 30, $ok['note']) && !acc18_row($Q), 'Freigabe-Geräte eingetragen → Anfrage „age_grant_acc“, noch nicht eingetragen');
$status('fehler', []);
t(throws(fn() => acc18_grant($uO, ['uid' => $Q] + $ok), '/fehlerhaft/') && !acc18_row($Q), 'Liste der Freigabe-Geräte fehlerhaft → gesperrt');
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($O)['username'] . "\n" . user_load($S)['username'] . "\n");
$status('an', [str_repeat('ab', 32)]);
$Q2 = auth_create('acqr' . $sfx, $PW, 2);
$m = acc18_grant($uO, ['uid' => $Q2] + $ok);
t(acc18_active($Q2) && strpos($m, 'freigegeben bis') !== false, '👑 Besitzerin/RootAdmin (eigene 2FA-Sitzung): ohne Geräte-Freigabe eingetragen, protokolliert');
acc18_delete_user($Q2);
$status('aus', []);
acc18_delete_user($Q);
t(!acc18_row($Q), 'Konto gelöscht → Freigabe weg');

// ---------- Sicherheitsprüfung 2026-12-18: Konto-Zustand, Dienst-Kennzeichen, nx_public ----------
t(in_array('service_account', db_columns($db, 'users'), true), 'Migration 17: users.service_account (' . $engine . ')');
test_2fa_session((int)($O));
$W = auth_create('acwen' . $sfx, $PW, 2);
acc18_grant($uO, ['uid' => $W] + $ok); acc18_set_nsfw(user_load($W), true);
t(v18_valid_uid($W) && botsso_verified18(user_load($W)), 'Ausgangslage W: Konto-Freigabe + NSFW an');
$db->prepare("INSERT INTO bans (user_id, label, state, created) VALUES (?, 'T', 'active', ?)")->execute([$W, time()]);
$bid = (int)$db->lastInsertId();
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$bid, (string)$W, time()]);
t(!v18_valid_uid($W) && !botsso_verified18(user_load($W)) && !vo_vrc_part($W)['v18'], 'Bann der Webseite sperrt die Konto-Freigabe sofort (vorher offen)');
$db->prepare("UPDATE bans SET state = 'ended' WHERE id = ?")->execute([$bid]);
t(botsso_verified18(user_load($W)), 'Bann beendet → wieder offen (Freigabe bleibt)');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$W]);
t(!v18_valid_uid($W) && !botsso_verified18(['id' => $W]), 'deaktiviertes Konto → aus (auch wenn nur die ID übergeben wird)');
$db->prepare("UPDATE users SET active = 1, expires_at = '2000-01-01 00:00:00' WHERE id = ?")->execute([$W]);
t(!v18_valid_uid($W) && !botsso_verified18(user_load($W)), 'abgelaufenes Konto → aus');
$db->prepare('UPDATE users SET expires_at = NULL WHERE id = ?')->execute([$W]);
t(botsso_verified18(user_load($W)), 'Konto wieder gültig → offen');
// Dienst-/Bot-Kennzeichen: nur die Besitzerin, beendet die Freigabe, wirkt auf beide Wege
pp_grant($uO, ['uid' => $W] + $ok);
t(pp_active($W), '18++ für W vor dem Kennzeichen');
foreach ([$uA2, $uS, $uO + ['preview' => ['role' => 'x']], null] as $who)
    t(throws(fn() => acc18_set_service($who, $W, true), '/Nur die Besitzerin/') && !acc18_service_flag($W), 'Kennzeichen setzen: ' . ($who['username'] ?? 'ohne Anmeldung') . (empty($who['preview']) ? '' : ' (Vorschau)') . ' → abgelehnt');
t(throws(fn() => acc18_set_service($uO, $O, true)), 'Besitzerin kennzeichnet sich nicht selbst');
auth_start_session($uO); current_user(true);
t(strpos(admin_nexus_post('nx_acc_service', ['uid' => $W, 'on' => '1']), 'Dienst-/Bot-Konto') !== false && acc18_service_flag($W), 'Besitzerin kennzeichnet W (Zentrale-Aktion)');
t(acc18_row($W)['status'] === 'entzogen' && !v18_valid_uid($W) && !botsso_verified18(user_load($W)) && !pp_active($W) && !$hasRole($W), 'Kennzeichen → Konto-Freigabe entzogen, 18++ endet, Rolle weg');
t(acc18_excluded(user_load($W)) && !in_array($W, array_map(fn($u) => (int)$u['id'], acc18_candidates()), true), 'gekennzeichnet → nicht in der Auswahl');
t(throws(fn() => acc18_grant($uO, ['uid' => $W] + $ok), '/nie Verified/') && acc18_row($W)['status'] === 'entzogen', 'gekennzeichnet → Vergabe serverseitig abgelehnt (auch mit Step-up)');
t(throws(fn() => pp_grant($uO, ['uid' => $W] + $ok)), 'gekennzeichnet → 18++ abgelehnt');
$X = auth_create('acxen' . $sfx, $PW, 2);
$vX = 'usr_cdcdcdcd-1111-2222-3333-' . substr('cdcdcdcdcdcd' . $sfx, 0, 12);
$nx->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned, age_src) VALUES (?, 'X', ?, ?, '18+', ?, ?, 1, 0, 'web')")->execute([$vX, time(), time(), time(), time() + 30 * 86400]);
vrc_save_account($X, ['id' => $vX, 'displayName' => 'X'], ['auth' => 'x']);
t(v18_valid_uid($X) && botsso_verified18(user_load($X)), 'X: Nexus-Verified 18+ (Weg 1) offen');
acc18_set_service($uO, $X, true);
t(!v18_valid_uid($X) && !botsso_verified18(user_load($X)), 'Kennzeichen sperrt auch Weg 1 (Nexus)');
t(strpos(acc18_set_service($uO, $X, false), 'entfernt') !== false && botsso_verified18(user_load($X)), 'Kennzeichen entfernt → Weg 1 wieder offen');
$pub = nx_public(nx_account($vX));
t(array_key_exists('age_status', $pub) && array_key_exists('age_checked', $pub) && $pub['age_until'] > time() && $pub['age_manual'] === false && $pub['verified18'] === true, 'nx_public: age_status/age_checked/age_until wieder da (vorher von einem Kommentar verschluckt)');
$a = file_get_contents(__DIR__ . '/../../admin.php');
t(strpos($a, "'nx_acc_service' => 'admin.access'") !== false && strpos($a, 'value="nx_acc_service"') !== false, 'Zentrale: Aktion + Knopf für das Dienst-Kennzeichen');
test_2fa_off();

// ---------- 👑 Besitzerin 2026-12-20: „Ich zähle auch ohne Verify18+ als Verified 18+“ ----------
$db->prepare('DELETE FROM age_manual_acc WHERE user_id = ?')->execute([$O]);
$Z = auth_create('acnull' . $sfx, $PW, 2);   // anderes Konto ohne jeden Datensatz
t(v18_valid_uid($O) && !acc18_row($O) && !v18_valid_uid($Z), 'Besitzerin ohne Datensatz = Verified 18+; anderes Konto ohne Datensatz = nicht');
t(!v18_valid_uid($S) || acc18_row($S) !== null, 'RootAdmin bekommt das nie automatisch (nur mit eigener Freigabe)');
t(!v18_allowed($uO) && acc18_self_state($O) !== null && acc18_self_state($O)['until'] === 0 && !acc18_self_state($O)['nsfw'], 'ihr NSFW-Schalter gilt weiter: aus → keine 18+-Inhalte (Mein Bereich: ohne Ablauf)');
acc18_set_nsfw($uO, true);
t(v18_allowed($uO) && !acc18_active($O) && botsso_verified18($uO), 'NSFW selbst eingeschaltet → 18+-Inhalte; zählt nie als Freigabe (acc18_active bleibt aus)');
t(!v18_allowed($uO + ['preview' => ['role' => 'x']]), '„Ansicht als Rolle“ → nicht');
set_setting('discord_nsfw_off', '1');
t(!v18_allowed($uO) && v18_allowed($uO, true), 'Not-Aus wirkt wie bisher (nur mit ausdrücklicher Ausnahme)');
set_setting('discord_nsfw_off', '');
acc18_set_nsfw($uO, false);
t(!v18_allowed($uO) && v18_valid_uid($O), 'NSFW wieder aus → keine Inhalte, Verified 18+ bleibt');
t(throws(fn() => acc18_set_nsfw($u = user_load($Z), true), '/Verified 18\+/'), 'andere ohne Freigabe können NSFW nicht einschalten');
$db->prepare('DELETE FROM age_manual_acc WHERE user_id = ?')->execute([$O]);

echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
