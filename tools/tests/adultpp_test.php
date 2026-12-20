<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 Stufe „18++“ und Team-Tickets (inc/modules/adultpp.php, inc/admin/adultpp_tab.php, antrag.php, Geräte-Freigabe „pp_grant“).
 * Vergabe nur Besitzerin (nie Admin, RootAdmin, „Ansicht als Rolle“, Bot/API/Admin-App), Passwort + 2FA, Pflichtfelder, Ablauf,
 * Kopplung an Verified 18+, Not-Aus, Antrag nur mit Verified 18+, Team-Mail ohne Einzelheiten, Anzeige „18++ bis“ / „*“ nur in der Zentrale.
 * Nur Attrappen: Wegwerf-Ordner, eigene Testschlüssel, Mail-Attrappe – keine echten Konten.
 *   php tools/tests/adultpp_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/adultpp_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.62';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/admin/nexus_tabs.php';
require_once __DIR__ . '/../../inc/modules/botsso.php';
require_once __DIR__ . '/../../inc/modules/inbox.php';
require_once __DIR__ . '/../../inc/admin/adultpp_tab.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nx = nx_db();
acc_schema(); fg_schema();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
$one = function (PDO $d, string $sql, array $p = []) { $s = $d->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$ev = fn(string $a) => (int)$one($db, 'SELECT COUNT(*) FROM event_log WHERE action = ? AND nsfw = 1', [$a]);
$status = function (string $state, array $fps) { file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false,
    'approvers' => ['state' => $state, 'count' => count($fps), 'fps' => $fps, 'error' => $state === 'fehler' ? 'Freigabe-Ordner hat falsche Rechte' : '']])); };
$status('aus', []);

// ---------- Migration ----------
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 16 && in_array('adult_pp', db_tables($db), true) && in_array('team_tickets', db_tables($db), true)
    && !array_diff(['user_id', 'status', 'valid_until', 'granted_by', 'note', 'ticket_id', 'ended_at'], db_columns($db, 'adult_pp')), 'Migration 16: adult_pp + team_tickets (' . $engine . ')');

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('ppown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $O]);
$A2 = auth_create('ppadm' . $sfx, $PW, 1, 'Zweit-Admin');
$S = auth_create('ppsup' . $sfx, $PW, 1, 'RootAdmin');
foreach ([$O, $A2, $S] as $id) totp_enable($id, $SECRET);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($O)['username'] . "\n" . user_load($S)['username'] . "\n");
$hex = ['p' => 'a', 'q' => 'b', 'r' => 'c', 't' => 'd', 'w' => 'e', 'm' => 'f', 'x' => '1', 'y' => '2'];
$vid = fn(string $c) => 'usr_' . str_repeat($hex[$c], 8) . '-4444-5555-6666-' . substr(str_repeat($hex[$c], 12) . $sfx, 0, 12);
$U = []; $V = [];
$mk = function (string $k, string $src) use (&$U, &$V, $vid, $nx, $PW, $sfx, $hex) {
    $U[$k] = auth_create('pp' . $k . $sfx, $PW, 2);
    $V[$k] = $vid($k);
    $nx->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 1, 0)")->execute([$V[$k], strtoupper($k), time(), time()]);
    if ($src === 'web') $nx->prepare("UPDATE nexus_accounts SET age_src = 'web', age_until = ?, age_status = '18+' WHERE vrc_id = ?")->execute([time() + 200 * 86400, $V[$k]]);
    if ($src === 'manual') $nx->prepare("UPDATE nexus_accounts SET age_src = 'manual', age_until = ?, age_manual_until = ?, age_manual_by = 'Besitzerin (T)', age_status = 'manuell' WHERE vrc_id = ?")->execute([time() + 20 * 86400, time() + 20 * 86400, $V[$k]]);
    vrc_save_account($U[$k], ['id' => $V[$k], 'displayName' => strtoupper($k)], ['auth' => 'testcookie']);
};
foreach (['p' => 'web', 'q' => '', 'r' => 'web', 't' => 'web', 'w' => 'web', 'm' => 'manual', 'x' => 'web', 'y' => 'web'] as $k => $src) $mk($k, $src);
$u = fn(string $k) => user_load($U[$k]);
$uO = user_load($O); $uA2 = user_load($A2); $uS = user_load($S);
t(pp_is_owner($uO) && !pp_is_owner($uA2) && !pp_is_owner($uS) && sv_is_superuser($uS) && !pp_is_owner($uO + ['preview' => ['role' => 'x']]) && !pp_is_owner(null), 'Besitzerin = auth_account(); Admin, RootAdmin, Vorschau, ohne Anmeldung nicht');
t(pp_v18_valid($U['p']) && !pp_v18_valid($U['q']) && pp_v18_valid($U['m']), 'Verified 18+: web und manuell gültig, ohne nicht');
$ok = ['note' => 'Persönlich bekannt, Gespräch am 18.12.', 'confirm' => '1', 'days' => '30'];

// ---------- Vergabe: nur die Besitzerin ----------
$ref0 = $ev('18++ vergeben abgelehnt');
test_2fa_session((int)($A2));
t(throws(fn() => pp_grant($uA2, ['uid' => $U['p']] + $ok + ['password' => $PW]), '/Nur die Besitzerin/') && !pp_row($U['p']), 'weiterer Administrator (mit Passwort + 2FA) → abgelehnt');
test_2fa_session((int)($O));   // RootAdmin OHNE eigene Sitzung (wie Bot/API/Admin-App) – zählt nie wie die Besitzerin
t(throws(fn() => pp_grant($uS, ['uid' => $U['p']] + $ok), '/Nur die Besitzerin/') && !pp_row($U['p']), 'RootAdmin ohne eigene 2FA-Sitzung (Bot/API/App) → abgelehnt');
test_2fa_session((int)($S));
acc18_apply($S, 30, 'Persönlich bekannt (Test)', 'Besitzerin (Test)');   // RootAdmin braucht für 18+-Verwaltung selbst Verified 18+ (Review 2026-12-19)
t(pp_is_owner($uS) && adult_mod_ok($uS), '👑 Hauptregel 2026-12-19: RootAdmin in eigener 2FA-Sitzung zählt wie die Besitzerin (inkl. 🔞 18+-Moderator)');
test_2fa_off();
t(!pp_is_owner($uS), 'RootAdmin-Sitzung ohne 2FA-Anmeldung → nicht');
test_2fa_session((int)($O));
t(throws(fn() => pp_grant($uO + ['preview' => ['role' => 'Admin']], ['uid' => $U['p']] + $ok), '/Nur die Besitzerin/'), 'Besitzerin in „Ansicht als Rolle“ → abgelehnt');
t(throws(fn() => pp_grant(null, ['uid' => $U['p']] + $ok), '/Nur die Besitzerin/'), 'ohne Anmeldung (Bot/API/CLI) → abgelehnt');
t(throws(fn() => admin_pp_post('pp_grant', ['user' => '#' . $U['p']] + $ok, $uA2), '/Nur die Besitzerin/'), 'Zentrale-Aktion pp_grant als Admin → abgelehnt');
test_2fa_off();
t($ev('18++ vergeben abgelehnt') - $ref0 === 5 && (int)$one($db, 'SELECT COUNT(*) FROM audit_log WHERE detail LIKE ?', ['%#' . $U['p'] . '%']) === 0, 'abgelehnte Versuche: 18+-Protokoll, altes audit_log ohne Ziel');
t(!pp_tab_visible($uA2) && !pp_tab_visible($uS) && pp_tab_visible($uO), 'Reiter „🔞 18++“ nur für die Besitzerin');
t(!array_filter(array_keys(ADM_ENDPOINTS), fn($k) => preg_match('/^pp_|18|adult|age/i', $k)), 'Admin-App: keine Route für 18++');
$routes = '';
foreach (['botapi.php', 'inc/modules/botapi.php', 'adminapi.php', 'api.php', 'inc/modules/webapi.php', 'client.php', 'nexusacct.php', 'stripapi.php'] as $f) $routes .= (string)@file_get_contents(__DIR__ . '/../../' . $f);
t($routes !== '' && strpos($routes, 'pp_grant') === false && strpos($routes, 'pp_apply') === false && strpos($routes, 'adultpp') === false, 'Bot-/Web-API, Admin-App, Client: kein Weg zur 18++-Vergabe');
$uSys = $uA2; $uSys['permissions'][] = 'system.manage';
t(throws(fn() => fg_request($uSys, 'pp_grant', 'u' . $U['p'] . ' 30 0123456789abcdef')) && throws(fn() => sv_request('pp_grant', 'u1 30 x', '', $uS), '/Unbekannter/'), 'pp_grant ist kein Server-Auftrag');

// ---------- Besitzerin: Step-up und Pflichtfelder ----------
test_2fa_session($O); test_2fa_off();
t(throws(fn() => pp_grant($uO, ['uid' => $U['p']] + $ok), '/ohne zweiten Faktor/') && !pp_row($U['p']), 'Besitzerin ohne 2FA-Anmeldung → abgelehnt');
test_2fa_session($O);
foreach ([['note' => 'zu kurz'], ['note' => str_repeat('x', 301)], ['confirm' => ''], ['days' => ''], ['days' => '0'], ['days' => '184'], ['days' => 'abc'], ['note' => 'Bild data:image/png;base64,AAAA']] as $bad)
    t(throws(fn() => pp_grant($uO, ['uid' => $U['p']] + $bad + $ok)) && !pp_row($U['p']), 'Pflichtfelder: ' . mb_substr(json_encode($bad, JSON_UNESCAPED_UNICODE), 0, 40) . ' → abgelehnt');
t(throws(fn() => pp_grant($uO, ['uid' => $U['q']] + $ok), '/Verified 18\+/') && !pp_row($U['q']), 'ohne gültiges Verified 18+ → abgelehnt');
t(throws(fn() => pp_grant($uO, ['uid' => $O] + $ok), '/immer/'), 'an die Besitzerin selbst → nichts zu vergeben');
t(throws(fn() => pp_grant($uO, ['uid' => 999999] + $ok), '/gibt es nicht/'), 'unbekanntes Konto → abgelehnt');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['x']]);
t(throws(fn() => pp_grant($uO, ['uid' => $U['x']] + $ok), '/nicht aktiv/') && !pp_row($U['x']), 'inaktives Konto → abgelehnt');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$U['x']]);

$m = pp_grant($uO, ['uid' => $U['p']] + $ok);   // 2026-12-19: keine Passwort-/Code-Felder mehr – die 2FA-Anmeldung genügt
$r = pp_row($U['p']);
t(strpos($m, '18++') !== false && sv_stepup_ok($uO) && $r && $r['status'] === 'aktiv' && (int)$r['valid_until'] >= time() + 30 * 86400 - 5 && (int)$r['valid_until'] <= time() + 30 * 86400 + 5
    && strpos($r['granted_by'], 'Besitzerin') === 0 && $r['note'] === $ok['note'], 'Besitzerin mit 2FA-Anmeldung (ohne erneute Abfrage) → 18++ vergeben (bis, von, Notiz)');
t($ev('18++ vergeben (Besitzerin)') === 1 && (int)$one($db, 'SELECT COUNT(*) FROM audit_log WHERE detail LIKE ?', ['%' . $ok['note'] . '%']) === 0, 'Vergabe nur im 18+-markierten Protokoll');
t(adult_pp_deny_reason($u('p')) === '' && adult_pp_allowed($u('p')), 'Tor: 18++ + Verified 18+ + NSFW an → erlaubt');
$nx->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$V['p']]);
t(adult_pp_deny_reason($u('p')) === 'nsfw' && pp_row($U['p'])['status'] === 'aktiv', 'NSFW-Schalter aus → gesperrt, 18++ bleibt bestehen');
$nx->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$V['p']]);
t(adult_pp_deny_reason($uA2) === 'kein18pp' && adult_pp_deny_reason($uS) === 'kein18pp' && adult_pp_deny_reason($u('r')) === 'kein18pp', 'Admin, RootAdmin, Verified 18+ ohne 18++ → kein 18++');
t(adult_pp_deny_reason(null) === 'login' && adult_pp_deny_reason($u('p') + ['preview' => ['role' => 'x']]) === 'vorschau', 'ohne Anmeldung / Vorschau → gesperrt');
t(adult_pp_deny_reason($uO) === '' && pp_active($O), 'Besitzerin hat 18++ immer');

// ---------- Not-Aus, Wartung ----------
set_setting('discord_nsfw_off', '1');
t(adult_pp_deny_reason($u('p')) === 'panik' && adult_pp_deny_reason($uO) === '' && pp_row($U['p'])['status'] === 'aktiv', 'Not-Aus: alle gesperrt außer der Besitzerin; 18++ bleibt gespeichert');
t(throws(fn() => pp_grant($uO, ['uid' => $U['r']] + $ok), '/Not-Aus/') && !pp_row($U['r']), 'Not-Aus: keine Vergabe');
t(tt_pp_block($u('r')) !== '' && tt_pp_block($uO) === '' && throws(fn() => tt_create($u('r'), 'pp', ['body' => 'Ich möchte 18++ beantragen.', 'rules' => '1']), '/Not-Aus/'), 'Not-Aus: 18++-Anträge zu (Besitzerin sieht die Kategorie)');
set_setting('discord_nsfw_off', '');
set_setting('maintenance', '1');
t(adult_pp_deny_reason($u('p')) === 'wartung' && adult_pp_deny_reason($uO) === '', 'Wartung: gesperrt außer der Besitzerin');
set_setting('maintenance', '0');
t(adult_pp_deny_reason($u('p')) === '', 'nach Not-Aus/Wartung wieder erlaubt');

// ---------- Ablauf ----------
$GLOBALS['__pp_now'] = time() + 31 * 86400;
t(adult_pp_deny_reason($u('p')) === 'kein18pp' && pp_row($U['p'])['status'] === 'abgelaufen', 'nach dem Ablaufdatum → kein 18++ (Status „abgelaufen“)');
unset($GLOBALS['__pp_now']);
t(adult_pp_deny_reason($u('p')) === 'kein18pp', 'abgelaufen bleibt abgelaufen (keine Wiederkehr)');

// ---------- Kopplung an Verified 18+ ----------
foreach (['r', 't', 'w'] as $k) pp_grant($uO, ['uid' => $U[$k]] + $ok);
pp_grant($uO, ['uid' => $U['m'], 'days' => '90'] + $ok);
t(pp_active($U['r']) && pp_active($U['t']) && pp_active($U['w']) && pp_active($U['m']), 'vier Vergaben (auch auf manuelles Verified 18+)');
nx_age_revoke($V['r'], 'test');
t(!pp_active($U['r']) && pp_row($U['r'])['status'] === 'beendet', 'Verified 18+ entzogen → 18++ endet sofort');
$nx->prepare("UPDATE nexus_accounts SET age_src = 'web', age_until = ?, age_status = '18+' WHERE vrc_id = ?")->execute([time() + 90 * 86400, $V['r']]);
t(pp_v18_valid($U['r']) && !pp_active($U['r']) && adult_pp_deny_reason($u('r')) === 'kein18pp', 'neue 18+-Bestätigung bringt 18++ nicht zurück');
$nx->prepare('UPDATE nexus_accounts SET age_until = ? WHERE vrc_id = ?')->execute([time() - 10, $V['t']]);   // abgelaufen, ohne Aufräum-Aufgabe
t(adult_pp_deny_reason($u('t')) === 'alter' && pp_row($U['t'])['status'] === 'beendet', 'Verified 18+ abgelaufen → beim nächsten Zugriff beendet');
$nx->prepare('UPDATE nexus_accounts SET age_until = ? WHERE vrc_id = ?')->execute([time() + 90 * 86400, $V['t']]);
t(!pp_active($U['t']), '… und kommt danach nicht zurück');
$nx->prepare("UPDATE nexus_accounts SET age_until = 0, age_src = '' WHERE vrc_id = ?")->execute([$V['w']]);
t(pp_cron() >= 1 && pp_row($U['w'])['status'] === 'beendet', 'Aufgabe pp_cron beendet 18++ ohne gültiges Verified 18+');
nx_age_grant_apply($V['m'], 30, 'Verlängerung, persönlich bekannt', 'Besitzerin (T)');   // manuelles 18+ lief noch → durchgehend gültig
t(pp_active($U['m']) && pp_row($U['m'])['status'] === 'aktiv', 'Verlängerung eines noch gültigen Verified 18+ beendet 18++ nicht');
t(pp_v18_label($U['m']) === 'Verified 18+ (* bis ' . date('d.m.Y', time() + 30 * 86400) . ')' && strpos(pp_v18_label($U['p']), 'Verified 18+ bis') === 0, 'Zentrale: manuell = „Verified 18+ (* bis …)“, sonst „Verified 18+ bis …“');

// ---------- Geräte-Freigabe ----------
$mkkey = function () { $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $pem = openssl_pkey_get_details($k)['key'];
    return [$k, base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)))]; };
$api = function (string $method, string $a, $body = null) { $get = ['v' => '1', 'a' => $a]; return adm_handle(['method' => $method, 'uri' => '/adminapi.php?' . http_build_query($get), 'body' => $body === null ? '' : json_encode($body), 'get' => $get, 'headers' => [], 'https' => true]); };
$pair = function (array $iss, string $pub) use ($api) { [, $j] = $api('POST', 'pair', ['code' => $iss['shown'], 'pubkey' => $pub, 'device_name' => 'T', 'kind' => 'phone']); return (string)($j['device_id'] ?? ''); };
$signed = function (string $dev, $key, string $method, string $a, $body = null) {
    $get = ['v' => '1', 'a' => $a]; $uri = '/adminapi.php?' . http_build_query($get); $raw = $body === null ? '' : json_encode($body);
    $ts = (string)adm_now(); $nonce = bin2hex(random_bytes(16));
    openssl_sign(adm_sig_text($method, $uri, $ts, $nonce, $raw), $sig, $key, OPENSSL_ALGO_SHA256);
    return adm_handle(['method' => $method, 'uri' => $uri, 'body' => $raw, 'get' => $get, 'headers' => ['X-GN-Device' => $dev, 'X-GN-Ts' => $ts, 'X-GN-Nonce' => $nonce, 'X-GN-Sig' => base64_encode($sig)], 'https' => true]);
};
$sign = function ($key, string $text) { openssl_sign($text, $s, $key, OPENSSL_ALGO_SHA256); return base64_encode($s); };
[$kO, $pubO] = $mkkey(); [$kS, $pubS] = $mkkey();
$devO = $pair(adm_issue(null, $O, ['kind' => 'phone']), $pubO); $devS = $pair(adm_issue(null, $S, ['kind' => 'phone']), $pubS);
$status('an', [adm_key_fp($pubO), adm_key_fp($pubS)]);
// 👑 Hauptregel 2026-12-19: RootAdmin (eigene 2FA-Sitzung) braucht keine Geräte-Freigabe – direkt eingetragen, protokolliert
test_2fa_session($S);
$m = pp_grant($uS, ['uid' => $U['t']] + $ok);
t(pp_active($U['t']) && strpos((string)pp_row($U['t'])['granted_by'], 'RootAdmin') === 0 && $ev('18++ vergeben (Besitzerin)') >= 1, 'RootAdmin mit 2FA-Anmeldung: 18++ ohne Geräte-Freigabe vergeben, protokolliert');
// Besitzerin, die NICHT auf der RootAdmin-Liste steht: Geräte-Freigabe bleibt
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($S)['username'] . "\n");
test_2fa_session($O);
$m = pp_grant($uO, ['uid' => $U['x']] + $ok);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($O)['username'] . "\n" . user_load($S)['username'] . "\n");   // Admin-App-Geräte brauchen RootAdmin
$row = $db->query("SELECT * FROM admin_approvals WHERE action = 'pp_grant' ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC);
t(strpos($m, 'Admin-App') !== false && $row && $row['status'] === 'offen' && (int)$row['self_req'] === 1 && !pp_row($U['x']) && $row['arg'] === pp_fg_arg($U['x'], 30, $ok['note']) && !glob(SV_DIR . '/requests/*.json'),
    'Freigabe-Geräte eingetragen → Anfrage „pp_grant“, noch NICHT eingetragen, kein Auftrag für den Root-Agent');
t((int)$one($db, "SELECT COUNT(*) FROM event_log WHERE nsfw = 0 AND detail LIKE ?", ['%u' . $U['x'] . ' 30%']) === 0, 'Freigabe-Protokoll (nicht 18+-markiert) nennt das Konto nicht');
[$c, $j] = $signed($devS, $kS, 'GET', 'approvals');
t($c === 200 && !array_filter((array)$j['approvals'], fn($x) => $x['action'] === 'pp_grant'), 'Gerät eines RootAdmins sieht die Anfrage nicht');
$canon = fg_canonical($row['rid'], $row['job_id'], 'pp_grant', $row['arg'], $row['requester'], (int)$row['expires']);
[$c] = $signed($devS, $kS, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kS, $canon)]);
t($c === 403 && !pp_row($U['x']), 'RootAdmin bestätigt → 403');
[$c] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kO, str_replace(' 30 ', ' 90 ', $canon))]);
t($c === 400 && !pp_row($U['x']), 'veränderter Text → abgelehnt');
[$c] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kO, $canon)]);
$row2 = fg_row($row['rid']);
t($c === 200 && pp_active($U['x']) && $row2['agent_state'] === 'angewendet' && $row2['extra'] === '' && $ev('18++ vergeben (Besitzerin, Geräte-Freigabe)') === 1, 'gültige Signatur vom Gerät der Besitzerin → eingetragen');
$status('fehler', []);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($S)['username'] . "\n");   // Besitzerin ohne RootAdmin-Status
t(throws(fn() => pp_grant($uO, ['uid' => $U['r']] + $ok), '/fehlerhaft/') && !pp_active($U['r']), 'Liste der Freigabe-Geräte fehlerhaft → gesperrt');
$status('aus', []);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($O)['username'] . "\n" . user_load($S)['username'] . "\n");

// ---------- Tickets / Antrag ----------
set_setting('mail_domain', 'site.test');
$sent = [];
$tr = function (string $from, array $rcpts, string $raw) use (&$sent) { $sent[] = ['from' => $from, 'to' => $rcpts, 'raw' => $raw]; return [true, 'ok']; };
t(tt_pp_block($u('q')) !== '' && throws(fn() => tt_create($u('q'), 'pp', ['body' => 'Ich möchte 18++ beantragen.', 'rules' => '1'], null, $tr), '/Verified 18\+/') && !$sent, 'Antrag 18++ ohne Verified 18+ → abgelehnt, keine Mail');
t(throws(fn() => tt_create($u('r'), 'pp', ['body' => 'Ich möchte 18++ beantragen.'], null, $tr), '/Regeln/'), 'ohne Regel-Bestätigung → abgelehnt');
t(throws(fn() => tt_create($u('r'), 'pp', ['body' => 'kurz', 'rules' => '1'], null, $tr)), 'zu kurzer Text → abgelehnt');
t(throws(fn() => tt_create($u('r') + ['preview' => ['role' => 'x']], 'pp', ['body' => 'Ich möchte 18++ beantragen.', 'rules' => '1'], null, $tr)), 'Vorschau → abgelehnt');
t(throws(fn() => tt_create($u('p'), 'speicher', ['body' => 'mehr Speicher bitte'], null, $tr), '/Mein Bereich/'), 'Speicher/Gameserver: eigener Antragsweg (gsantrag)');
$res = tt_create($u('r'), 'pp', ['body' => 'Meine geheimen Vorlieben XYZ – bitte prüfen.', 'rules' => '1'], null, $tr);
$tk = $res['ticket'];
t($res['mailed'] && count($sent) === 1 && $sent[0]['to'] === ['team@site.test'] && $sent[0]['from'] === 'noreply@site.test', 'neuer 18++-Antrag → genau eine Mail an team@<Domain>');
$raw = quoted_printable_decode($sent[0]['raw']);
t(strpos($raw, 'Neuer 18++-Antrag, bitte in der Zentrale prüfen') !== false && strpos($raw, 'XYZ') === false && strpos($raw, (string)$u('r')['username']) === false && strpos($raw, (string)$uO['username']) === false,
    'Mail ohne Antragstext, ohne Namen, nie an die Besitzerin');
t(throws(fn() => tt_create($u('r'), 'pp', ['body' => 'Noch ein Antrag bitte.', 'rules' => '1'], null, $tr), '/offenen Antrag/'), 'zweiter offener Antrag → abgelehnt');
t(throws(fn() => tt_admin_list($uA2, 'pp'), '/Besitzerin/') && throws(fn() => tt_admin_list($uS, 'pp')) && count(tt_admin_list($uO, 'pp')) === 1, 'Antrag in der Zentrale nur für die Besitzerin');
ob_start(); admin_pp_view($uA2); $hA = ob_get_clean(); ob_start(); admin_tt_view($uA2); $hT = ob_get_clean();
t(strpos($hA . $hT, 'XYZ') === false && strpos($hA, 'pp_accept') === false, 'Ansicht als Admin: weder Antrag noch Formular (auch nicht unter Team-Tickets)');
t(throws(fn() => pp_ticket_accept($uA2, (int)$tk['id'], $ok), '/Besitzerin/') && throws(fn() => tt_decide($uA2, (int)$tk['id'], 'abgelehnt'), '/Besitzerin/') && tt_get((int)$tk['id'])['status'] === 'offen', 'Admin kann 18++-Antrag weder annehmen noch ablehnen');
test_2fa_off();
t(throws(fn() => pp_ticket_accept($uO, (int)$tk['id'], $ok), '/ohne zweiten Faktor/') && !pp_active($U['r']), 'Annehmen braucht eine 2FA-Anmeldung');
test_2fa_session((int)($O));   // Passwort + 2FA frisch bestätigt (Prüfung selbst oben getestet)
pp_ticket_accept($uO, (int)$tk['id'], $ok);
t(pp_active($U['r']) && tt_get((int)$tk['id'])['status'] === 'angenommen' && (int)pp_row($U['r'])['ticket_id'] === (int)$tk['id'], 'Annehmen = Vergabe, Antrag „angenommen“');
$inb = $db->prepare('SELECT subject, body_text FROM inbox_mail WHERE user_id = ? ORDER BY id DESC'); $inb->execute([$U['r']]); $im = $inb->fetch(PDO::FETCH_ASSOC); $inb->closeCursor();
t($im && strpos($im['subject'] . $im['body_text'], '18') === false && strpos($im['body_text'], 'antrag.php') !== false, 'Postfach der Person: neutrale Nachricht ohne 18+-Einzelheiten');
$tk2 = tt_create($u('y'), 'pp', ['body' => 'Bitte 18++ für mich prüfen.', 'rules' => '1'], null, $tr)['ticket'];
t(strpos(tt_decide($uO, (int)$tk2['id'], 'abgelehnt', 'Bitte erst die Regeln lesen.'), 'abgelehnt') !== false && tt_get((int)$tk2['id'])['status'] === 'abgelehnt' && !pp_active($U['y']), 'Ablehnen mit Begründung (Besitzerin, ohne Step-up)');
t(throws(fn() => tt_create($u('y'), 'pp', ['body' => 'Noch einmal bitte prüfen.', 'rules' => '1'], null, $tr), '/ab dem/'), 'nach Ablehnung: Wartezeit');
// allgemeine Tickets
$n0 = count($sent);
$g = tt_create($u('q'), 'allgemein', ['subject' => 'Frage zum Konto', 'body' => 'Wie ändere ich meinen Namen? Geheimtext ABC'], null, $tr);
$rawG = quoted_printable_decode($sent[count($sent) - 1]['raw']);
t(count($sent) === $n0 + 1 && $sent[count($sent) - 1]['to'] === ['team@site.test'] && strpos($rawG, 'Neues Ticket (Allgemein)') !== false && strpos($rawG, 'ABC') === false, 'allgemeines Ticket (ohne Verified 18+) → Mail an das Team ohne Inhalt');
t(tt_can_manage($uA2, 'allgemein') && !tt_can_manage($uA2, 'pp') && !tt_can_manage($u('q'), 'allgemein'), 'Team-Tickets: Admin (feedback.manage) ja, 18++ nein, Mitglied nein');
t(strpos(tt_decide($uA2, (int)$g['ticket']['id'], 'erledigt', 'Unter Mein Konto.'), 'erledigt') !== false && tt_get((int)$g['ticket']['id'])['answer'] === 'Unter Mein Konto.', 'Team beantwortet Ticket');
t(throws(fn() => tt_decide($u('q'), (int)$g['ticket']['id'], 'erledigt')), 'Mitglied kann nicht entscheiden');
set_setting('mail_domain', '');
$sentN = count($sent);
$g2 = tt_create($u('q'), 'allgemein', ['subject' => 'Noch eine Frage', 'body' => 'Mailserver aus – trotzdem gespeichert?'], null, $tr);
t($g2['ticket'] && !$g2['mailed'] && count($sent) === $sentN, 'Mailserver aus → Ticket gespeichert, keine Mail');
t(strpos(tt_cancel($u('q'), (int)$g2['ticket']['id']), 'Zurück') === 0 && throws(fn() => tt_cancel($u('p'), (int)$g['ticket']['id'])), 'eigenes offenes Ticket zurückziehen; fremdes/erledigtes nicht');

// ---------- Anzeige ----------
ob_start(); admin_pp_view($uO); $hO = ob_get_clean();
$rr = pp_row($U['r']);
t(strpos($hO, '18++ bis ' . date('d.m.Y', (int)$rr['valid_until'])) !== false && strpos($hO, 'Verified 18+ (* bis') !== false, 'Zentrale (Besitzerin): „18++ bis …“ und „Verified 18+ (* bis …)“');
$page = (string)file_get_contents(__DIR__ . '/../../antrag.php');
t(strpos($page, '18++ bis') === false && strpos($page, '(* bis') === false && strpos($page, 'tt_pp_block($me)') !== false, 'antrag.php: kein Datum/Stern; 18++-Reiter hinter dem Tor');
$reg = PAGE_DEFAULTS['antrag.php'] ?? null;
t($reg && strpos(json_encode($reg, JSON_UNESCAPED_UNICODE), '18') === false, 'Seitenregister: antrag.php ohne Hinweis auf 18++');

// ---------- Texte ----------
t(strpos(pp_text('pp_intro'), '[[Platzhalter: pp_intro') === 0 && strpos(pp_text('pp_rules'), 'Minderjährigen') !== false && strpos(pp_text('pp_confirm', 'en'), 'adult') !== false, 'Platzhalter sichtbar, Schutzsatz immer angehängt');
t(throws(fn() => pp_texts_save($uA2, '{"de":{"pp_intro":"x"}}'), '/Besitzerin/'), 'Texte: Admin → abgelehnt');
t(throws(fn() => pp_texts_save($uO, '{"de":{"unbekannt":"x"}}'), '/unbekannter/') && throws(fn() => pp_texts_save($uO, 'kein json')) && throws(fn() => pp_texts_save($uO, '{"xx":{}}')), 'Texte: unbekannte Schlüssel/Sprachen, kaputtes JSON → abgelehnt');
pp_texts_save($uO, json_encode(['de' => ['pp_intro' => '<b>Hallo</b> <script>alert(1)</script>Welt', 'pp_rules' => ['Regel eins', 'Regel zwei']], 'en' => ['pp_intro' => 'Hello']]));
t(pp_text('pp_intro') === 'Hallo alert(1)Welt' && strpos(pp_text('pp_rules'), "Regel eins\nRegel zwei\n") === 0 && strpos(pp_text('pp_rules'), 'Minderjährigen') !== false && pp_text('pp_intro', 'en') === 'Hello', 'Texte: HTML entfernt, Liste, Schutzsatz bleibt');
$gp = pp_grok_prompt();
t(strpos($gp['de'], 'pp_intro') !== false && strpos($gp['en'], 'pp_rejected') !== false && strpos($gp['de'], 'Minderjährigen') !== false && strpos($gp['en'], 'minors') !== false, 'Grok-Auftrag DE + EN mit allen Schlüsseln und harten Grenzen');

// ---------- Entziehen, Sperre, Löschen ----------
t(throws(fn() => pp_revoke($uA2, $U['r']), '/Besitzerin/') && pp_active($U['r']), 'Entziehen: Admin → abgelehnt');
t(pp_revoke($uO, $U['r'], 'Test') === '18++ entzogen.' && !pp_active($U['r']) && pp_row($U['r'])['status'] === 'entzogen', 'Besitzerin entzieht');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['x']]);
t(adult_pp_deny_reason($u('x')) === 'gesperrt', 'gesperrtes Konto → kein Zugang');
pp_delete_user($U['r']);
t(!pp_row($U['r']) && !tt_mine($U['r'], 'pp'), 'Konto gelöscht → 18++ und Tickets weg');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
