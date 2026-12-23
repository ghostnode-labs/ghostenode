<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die manuelle „Verified 18+“-Freigabe der Besitzerin (Entscheidung 2026-12-05):
 * nx_verified18 mit age_src = manual, nur die Besitzerin (nie andere Admins/RootAdmin, nie „Ansicht als Rolle“, nie Admin-App),
 * Passwort + 2FA, Pflichtfelder, Panik, Ablauf (nx_cron), Entziehen, VRChat-Bestätigung ersetzt manuell, Geräte-Freigabe
 * (Auftrag „age_grant“, Signatur über gn-approve-v1, Fingerabdruck in der Liste des Root-Agents), Protokolle.
 * Nur Attrappen: Wegwerf-Ordner, eigene Testschlüssel, VRChat-Mock – keine echten Konten.
 *   php tools/tests/age_manual_test.php            (SQLite)
 *   php my.php tools/tests/age_manual_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnage-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.61';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/admin/nexus_tabs.php';
require_once __DIR__ . '/../../inc/modules/botsso.php';
require_once __DIR__ . '/../../inc/modules/stats.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nx = nx_db();
acc_schema(); fg_schema();
set_setting('discord_nsfw_off', '');
$one = function (PDO $d, string $sql, array $p = []) { $s = $d->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$audits = fn(string $a) => (int)$one($db, 'SELECT COUNT(*) FROM event_log WHERE action = ? AND nsfw = 1', [$a]);   // Lead 2026-12-11: Einzelheiten nur im 18+-markierten Ereignis-Log
$oldlog = fn(string $a) => (int)$one($db, 'SELECT COUNT(*) FROM audit_log WHERE action = ? OR detail LIKE ?', [$a, '%' . $a . '%']);
$nwlogs = fn(string $a, string $target) => (int)$one(nw_db(), 'SELECT COUNT(*) FROM warn_log WHERE action = ? AND target = ?', [$a, $target]);
$status = function (string $state, array $fps) { file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false,
    'approvers' => ['state' => $state, 'count' => count($fps), 'fps' => $fps, 'error' => $state === 'fehler' ? 'Freigabe-Ordner hat falsche Rechte' : '']])); };
$status('aus', []);

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('agown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $O]);   // nur Test-Datenbank
$A2 = auth_create('agadm' . $sfx, $PW, 1, 'Zweit-Admin');   // weiterer Administrator (jüngeres Konto) – NICHT die Besitzerin
$S = auth_create('agsup' . $sfx, $PW, 1, 'RootAdmin');      // RootAdmin laut Server-Liste, aber nicht die Besitzerin
foreach ([$O, $A2, $S] as $id) totp_enable($id, $SECRET);
$uO = user_load($O); $uA2 = user_load($A2); $uS = user_load($S);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . $uO['username'] . "\n" . $uS['username'] . "\n");
t(nx_age_is_owner($uO) && !nx_age_is_owner($uA2) && !nx_age_is_owner($uS) && sv_is_superuser($uS), 'Besitzerin = auth_account(); weitere Admins/RootAdmin sind es nicht');
t(!nx_age_is_owner($uO + ['preview' => ['role' => 'x']]) && !nx_age_is_owner(null), '„Ansicht als Rolle“ / ohne Anmeldung → nicht die Besitzerin');

$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $sfx, 0, 12);
$V = ['ann' => $vid('a'), 'bob' => $vid('b'), 'ban' => $vid('c'), 'web' => $vid('d'), 'tam' => $vid('e')];
foreach ($V as $k => $v) $nx->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, ?)")
    ->execute([$v, ucfirst($k), time(), time(), $k === 'ban' ? 1 : 0]);
$nx->prepare("UPDATE nexus_accounts SET age_src = 'web', age_until = ?, age_status = '18+' WHERE vrc_id = ?")->execute([time() + 30 * 86400, $V['web']]);
$acc = fn(string $k) => nx_account($V[$k]);
$ok = ['note' => 'Ausweis per Video-Call am 05.12. gesehen', 'confirm' => '1', 'days' => '30'];
$stepup = function () use ($SECRET) { return totp_code($SECRET, intdiv(time(), 30)); };

// ---------- nx_verified18 ----------
$base = ['vrc_id' => $V['ann'], 'banned' => 0, 'age_until' => time() + 3600];
t(nx_verified18($base + ['age_src' => 'manual', 'age_manual_until' => time() + 3600, 'age_manual_by' => 'Besitzerin (X)']), 'manuell (age_src = manual, läuft noch, mit „von“) → Verified 18+');
t(!nx_verified18($base + ['age_src' => 'manual', 'age_manual_until' => time() - 1, 'age_manual_by' => 'B']), 'manuell abgelaufen (age_manual_until) → nicht');
t(!nx_verified18($base + ['age_src' => 'manual', 'age_manual_until' => time() + 3600, 'age_manual_by' => '']), 'manuell ohne „von“ → nicht');
t(!nx_verified18(['banned' => 1] + $base + ['age_src' => 'manual', 'age_manual_until' => time() + 3600, 'age_manual_by' => 'B']), 'manuell, aber gesperrt → nicht');
t(!nx_verified18($base + ['age_src' => '', 'age_manual_until' => time() + 3600, 'age_manual_by' => 'B']) && !nx_verified18($base + ['age_src' => 'app']), 'nur age_src web/manual zählt (alte Spalten allein nicht)');
t(nx_verified18($base + ['age_src' => 'web']), 'Weg „web“ unverändert');

// ---------- Nicht-Besitzerin: abgelehnt + protokolliert ----------
$ref0 = $audits('Nexus: 18+ manuell vergeben abgelehnt');
test_2fa_session((int)($A2));
t(throws(fn() => admin_nexus_age_grant($uA2, ['vrc_id' => $V['ann']] + $ok + ['password' => $PW]), '/Nur die Besitzerin/') && !nx_verified18($acc('ann')), 'weiterer Administrator (mit Passwort + 2FA) → abgelehnt');
unset($_SESSION['auth']); current_user(true);   // keine Sitzung (wie Bot/API/Admin-App)
t(throws(fn() => admin_nexus_age_grant($uS, ['vrc_id' => $V['ann']] + $ok), '/Nur die Besitzerin/') && !nx_verified18($acc('ann')), 'RootAdmin ohne eigene 2FA-Sitzung (Bot/API/App) → abgelehnt');
t(throws(fn() => admin_nexus_age_grant($uO + ['preview' => ['role' => 'Admin']], ['vrc_id' => $V['ann']] + $ok), '/Nur die Besitzerin/'), 'Besitzerin in „Ansicht als Rolle“ → abgelehnt');
t(throws(fn() => admin_nexus_age_grant(null, ['vrc_id' => $V['ann']] + $ok), '/Nur die Besitzerin/'), 'ohne Anmeldung (CLI/Bot) → abgelehnt');
t(throws(fn() => admin_nexus_post('nx_age_grant', ['vrc_id' => $V['ann']] + $ok), '/Nur die Besitzerin/'), 'admin_nexus_post ohne angemeldete Besitzerin → abgelehnt');
test_2fa_off();
t($audits('Nexus: 18+ manuell vergeben abgelehnt') - $ref0 === 5 && $nwlogs('Admin: Verified 18+ manuell vergeben abgelehnt', $V['ann']) === 5
    && (int)$one($db, "SELECT COUNT(*) FROM admin_audit WHERE action = 'Nexus: 18+ manuell vergeben abgelehnt'") >= 1, 'abgelehnte Versuche: Sicherheits-Audit + Nexus-Protokoll + Audit-Log');
t(!nx_verified18($acc('ann')) && (string)$acc('ann')['age_src'] === '', 'nichts eingetragen');

// ---------- Admin-App / API ----------
t(!array_filter(array_keys(ADM_ENDPOINTS), fn($k) => stripos($k, 'age') !== false || stripos($k, 'nx_') === 0), 'Admin-App: keine Route für 18+-Vergabe');
$get = ['v' => '1', 'a' => 'nx_age_grant'];
[$c] = adm_handle(['method' => 'POST', 'uri' => '/adminapi.php?' . http_build_query($get), 'body' => json_encode(['vrc_id' => $V['ann']] + $ok), 'get' => $get, 'headers' => [], 'https' => true]);
t($c >= 400 && !nx_verified18($acc('ann')), 'adminapi a=nx_age_grant → Fehler, nichts eingetragen');
$uSys = $uA2; $uSys['permissions'][] = 'system.manage';
t(throws(fn() => fg_request($uSys, 'age_grant', $V['ann'] . ' 30 0123456789abcdef')) && throws(fn() => sv_request('age_grant', $V['ann'] . ' 30 x', '', $uS), '/Unbekannter/'), 'age_grant ist kein Server-Auftrag (fg_request / sv_request lehnen ab)');

// ---------- Besitzerin: Passwort + 2FA, Pflichtfelder ----------
test_2fa_session($O); test_2fa_off();
t(throws(fn() => admin_nexus_age_grant($uO, ['vrc_id' => $V['ann']] + $ok), '/ohne zweiten Faktor/') && !nx_verified18($acc('ann')), 'Besitzerin ohne 2FA-Anmeldung → abgelehnt');
test_2fa_session($O);
foreach ([['note' => 'zu kurz'], ['note' => str_repeat('x', 301)], ['confirm' => ''], ['days' => '184'], ['days' => '0'], ['days' => 'abc'], ['days' => '12.5'], ['note' => 'Bild data:image/png;base64,AAAA']] as $bad)
    t(throws(fn() => admin_nexus_age_grant($uO, ['vrc_id' => $V['ann']] + $bad + $ok)) && !nx_verified18($acc('ann')), 'Pflichtfelder: ' . mb_substr(json_encode($bad, JSON_UNESCAPED_UNICODE), 0, 50) . ' → abgelehnt');
t(throws(fn() => admin_nexus_age_grant($uO, ['vrc_id' => 'usr_kaputt'] + $ok), '/Ungültige/'), 'ungültige VRChat-ID → abgelehnt');
t(throws(fn() => admin_nexus_age_grant($uO, ['vrc_id' => $vid('f')] + $ok), '/kein Nexus-Konto/'), 'ohne Nexus-Konto → abgelehnt');
t(throws(fn() => admin_nexus_age_grant($uO, ['vrc_id' => $V['ban']] + $ok), '/gesperrt/') && !nx_verified18($acc('ban')), 'gesperrtes Konto → abgelehnt');
t(throws(fn() => admin_nexus_age_grant($uO, ['vrc_id' => $V['web']] + $ok), '/schon über VRChat/') && $acc('web')['age_src'] === 'web', 'schon über VRChat bestätigt → keine manuelle Freigabe');

$m = admin_nexus_age_grant($uO, ['vrc_id' => strtoupper($V['ann'])] + $ok);   // 2026-12-19: keine Passwort-/Code-Felder mehr
$a = $acc('ann');
t(strpos($m, 'manuell freigegeben bis') !== false && sv_stepup_ok($uO), 'Besitzerin mit 2FA-Anmeldung → freigegeben (ohne erneute Abfrage)');
t($a['age_src'] === 'manual' && $a['age_status'] === 'manuell' && (int)$a['age_manual_until'] === (int)$a['age_until'] && (int)$a['age_until'] >= time() + 30 * 86400 - 5 && (int)$a['age_until'] <= time() + 30 * 86400
    && strpos($a['age_manual_by'], 'Besitzerin') === 0 && $a['age_manual_note'] === $ok['note'] && (int)$a['nsfw_on'] === 0, 'gespeichert: age_src manual, bis, von, Notiz, Status „manuell“, NSFW bleibt aus');
t(nx_verified18($a) && !nx_nsfw_allowed($a) && nx_public($a)['verified18'] && nx_public($a)['age_manual'] === false && !nx_public($a)['nsfw_on'], 'Verified 18+ zählt (Apps sehen es wie normales Verified 18+, Besitzerin 2026-12-18), NSFW schaltet die Person selbst ein');
t($audits('Nexus: 18+ manuell vergeben (Besitzerin)') === 1 && $nwlogs('Besitzerin: Verified 18+ manuell vergeben', $V['ann']) === 1
    && (int)$one($db, "SELECT COUNT(*) FROM admin_audit WHERE action = 'Nexus: 18+ manuell vergeben (Besitzerin)'") === 1, 'Vergabe: Sicherheits-Audit + Nexus-Protokoll + Audit-Log (wer, Ziel, Tage, Notiz)');
t(strpos((string)$one($db, "SELECT detail FROM event_log WHERE action = 'Nexus: 18+ manuell vergeben (Besitzerin)'"), '30 Tage') !== false
    && (string)$one($db, "SELECT target FROM event_log WHERE action = 'Nexus: 18+ manuell vergeben (Besitzerin)'") === $V['ann'], 'Ereignis-Log (18+-markiert) enthält Ziel, Tage und Notiz');
$stars = $db->query("SELECT detail, username, user_id FROM audit_log WHERE action = '🔞 ***'")->fetchAll(PDO::FETCH_ASSOC);
t($oldlog('Nexus: 18+ manuell vergeben (Besitzerin)') === 0 && $oldlog('Nexus: 18+ manuell vergeben abgelehnt') === 0 && (int)$one($db, 'SELECT COUNT(*) FROM audit_log WHERE detail LIKE ?', ['%' . $V['ann'] . '%']) === 0
    && count($stars) >= 6 && !array_filter($stars, fn($x) => $x['detail'] !== '' || $x['username'] !== '' || $x['user_id'] !== null), 'altes audit_log: nur „🔞 ***“ ohne VRChat-ID, Notiz oder Person');
$m90 = admin_nexus_age_grant($uO, ['vrc_id' => $V['bob'], 'days' => '183'] + $ok);
t(nx_verified18($acc('bob')) && (int)$acc('bob')['age_until'] <= time() + 183 * 86400 && (int)$acc('bob')['age_until'] >= time() + 183 * 86400 - 10 && NX_MANUAL_MAX_DAYS === 183, '183 Tage (halbes Jahr, Höchstwert, Besitzerin 2026-12-19) erlaubt');
t(stc_adult_total() >= 3, 'Statistik zählt manuelle Freigaben wie nx_verified18');

// ---------- Panik, Privat, Bot-Tor ----------
$nx->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$V['ann']]);
$a = $acc('ann');
t(nx_nsfw_allowed($a), 'manuell + NSFW an → 18+ erlaubt');
set_setting('discord_nsfw_off', '1');
t(!nx_nsfw_allowed($a) && !nx_public($a)['nsfw_on'], 'Panik schaltet auch manuelle Freigaben aus');
set_setting('discord_nsfw_off', '');
$Uann = auth_create('agann' . $sfx, $PW, 2);
vrc_save_account($Uann, ['id' => $V['ann'], 'displayName' => 'Ann'], ['auth' => 'testcookie']);
t(botsso_verified18(user_load($Uann)), 'Webseiten-/Bot-Tor (botsso_verified18) nimmt die manuelle Freigabe');
$st = nx_web_age_state($Uann);
t($st['verified'] && $st['manual'] && $st['until'] === (int)$a['age_until'], 'Profil (me.php#age): „18+ manuell freigegeben bis … (von der Besitzerin)“');
set_setting('nx_priv_' . $V['ann'], json_encode(['on' => true]));
t(!nx_nsfw_allowed($a), 'Ein-Klick-Privat gilt auch für manuelle Freigaben');
set_setting('nx_priv_' . $V['ann'], '');

// ---------- VRChat-Abgleich ----------
$vrc = [];
$GLOBALS['__nx_vrc_mock'] = function (string $who, string $path) use (&$vrc) {
    $k = (strpos($who, 'self:') === 0 ? $who : 'service') . $path;
    if (!isset($vrc[$k])) throw new NxError('VRChat-Profil nicht abrufbar: 404');
    return $vrc[$k];
};
$vrc['service/users/' . $V['ann']] = ['id' => $V['ann'], 'displayName' => 'Ann', 'ageVerificationStatus' => 'hidden'];
$vrc['self:' . $Uann . '/auth/user'] = ['id' => $V['ann']];   // eigene Sitzung lebt
t(nx_apply_age($V['ann'], nx_vrc_user($V['ann'])) && nx_verified18($acc('ann')), 'Admin-Abgleich ohne VRChat-18+ entzieht die manuelle Freigabe nicht');
$r = nx_web_verify18($Uann);
t(!$r['ok'] && strpos($r['msg'], 'manuelle Freigabe bleibt') !== false && nx_verified18($acc('ann')) && $acc('ann')['age_src'] === 'manual', 'eigener VRChat-Versuch ohne 18+ → manuelle Freigabe bleibt');
$nx->prepare('UPDATE nexus_accounts SET age_checked = 0 WHERE vrc_id = ?')->execute([$V['ann']]);
$vrc['service/users/' . $V['ann']]['ageVerificationStatus'] = '18+';
$r = nx_web_verify18($Uann);
$a = $acc('ann');
t($r['ok'] && $a['age_src'] === 'web' && (int)$a['age_manual_until'] === 0 && nx_verified18($a) && !nx_public($a)['age_manual'], 'Bestätigung über VRChat ersetzt die manuelle Freigabe (web)');

// ---------- Ablauf + Entziehen ----------
$nx->prepare('UPDATE nexus_accounts SET age_until = ?, age_manual_until = ?, nsfw_on = 1 WHERE vrc_id = ?')->execute([time() - 5, time() - 5, $V['bob']]);
t(!nx_verified18($acc('bob')), 'manuell abgelaufen → sofort nicht mehr Verified 18+');
nx_cron();
$b = $acc('bob');
t($b['age_status'] === 'abgelaufen (manuell)' && $b['age_src'] === '' && (int)$b['age_until'] === 0 && (int)$b['nsfw_on'] === 0 && (int)$b['age_manual_until'] === 0, 'nx_cron: Status „abgelaufen (manuell)“, NSFW aus (MySQL: Reihenfolge im SET)');
$nx->prepare("UPDATE nexus_accounts SET age_src = 'manual', age_until = ?, age_manual_until = ?, age_manual_by = 'Besitzerin (T)', age_status = 'manuell' WHERE vrc_id = ?")->execute([time() + 86400, time() - 5, $V['bob']]);
nx_cron();
t($acc('bob')['age_status'] === 'abgelaufen (manuell)' && !nx_verified18($acc('bob')), 'nx_cron: auch wenn nur age_manual_until abgelaufen ist');
admin_nexus_age_grant($uO, ['vrc_id' => $V['bob']] + $ok);
t(nx_verified18($acc('bob')), 'erneut vergeben');
admin_nexus_post('nx_age_revoke', ['vrc_id' => $V['bob']]);
$b = $acc('bob');
t(!nx_verified18($b) && $b['age_src'] === '' && (int)$b['age_manual_until'] === 0 && $b['age_manual_by'] === '' && $b['age_manual_note'] === '' && $b['age_status'] === 'entzogen (Admin)', 'Entziehen löscht die manuelle Freigabe vollständig');
t($audits('Nexus: 18+ entzogen') >= 1 && $oldlog('Nexus: 18+ entzogen') === 0 && (int)$one($db, 'SELECT COUNT(*) FROM audit_log WHERE detail LIKE ?', ['%' . $V['bob'] . '%']) === 0, 'Entziehen: Ereignis-Log ja, altes audit_log nur „🔞 ***“');

// ---------- Geräte-Freigabe (Freigabe-Geräte eingetragen) ----------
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
[$kO, $pubO] = $mkkey(); [$kS, $pubS] = $mkkey(); [$kO2, $pubO2] = $mkkey();
$devO = $pair(adm_issue(null, $O, ['kind' => 'phone']), $pubO); $devS = $pair(adm_issue(null, $S, ['kind' => 'phone']), $pubS); $devO2 = $pair(adm_issue(null, $O, ['kind' => 'phone']), $pubO2);
$fpO = adm_key_fp($pubO); $fpS = adm_key_fp($pubS);
t($devO !== '' && $devS !== '' && $devO2 !== '', 'Geräte gekoppelt (Besitzerin, RootAdmin)');
// Besitzerin OHNE RootAdmin-Status (sonst gilt die Hauptregel 2026-12-19: RootAdmin ohne Geräte-Freigabe) – die Geräte selbst bleiben RootAdmin
$gaOwn = function (array $in) use ($uO, $uS) { file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . $uS['username'] . "\n");
    try { return admin_nexus_age_grant($uO, $in); } finally { file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . $uO['username'] . "\n" . $uS['username'] . "\n"); } };
$status('an', [$fpO, $fpS]);
$m = $gaOwn(['vrc_id' => $V['tam']] + $ok);
$row = $db->query("SELECT * FROM admin_approvals WHERE action = 'age_grant' ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC);
t(strpos($m, 'Admin-App') !== false && $row && $row['status'] === 'offen' && (int)$row['self_req'] === 1 && (int)$row['requester_id'] === $O && !nx_verified18($acc('tam')),
    'Freigabe-Geräte eingetragen → Anfrage „age_grant“, noch NICHT eingetragen');
t($row['arg'] === fg_age_arg($V['tam'], 30, $ok['note']) && preg_match('/^usr_\S+ 30 [0-9a-f]{16}$/', $row['arg']) && !glob(SV_DIR . '/requests/*.json'), 'Argument: VRChat-ID, Tage, Notiz-Hash; kein Auftrag für den Root-Agent');
[$c, $j] = $signed($devS, $kS, 'GET', 'approvals');
t($c === 200 && !array_filter((array)$j['approvals'], fn($x) => $x['action'] === 'age_grant'), 'Liste am Gerät eines anderen RootAdmins: Anfrage nicht sichtbar');
[$c, $j] = $signed($devO, $kO, 'GET', 'approvals');
$it = null; foreach ((array)($j['approvals'] ?? []) as $x) if ($x['action'] === 'age_grant') $it = $x;
t($c === 200 && $it && $it['id'] === $row['rid'] && strpos($it['label'], '18+') !== false && $it['self'] === true, 'Liste am Gerät der Besitzerin: Anfrage mit Text zum Signieren');
$canon = fg_canonical($row['rid'], $row['job_id'], 'age_grant', $row['arg'], $row['requester'], (int)$row['expires']);
[$c, $j] = $signed($devS, $kS, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kS, $canon)]);
t($c === 403 && !nx_verified18($acc('tam')) && fg_row($row['rid'])['status'] === 'offen', 'RootAdmin (nicht Besitzerin) bestätigt → 403, nichts eingetragen');
[$c, $j] = $signed($devS, $kS, 'POST', 'approval_deny', ['id' => $row['rid']]);
t($c === 403 && fg_row($row['rid'])['status'] === 'offen', 'RootAdmin (nicht Besitzerin) lehnt ab → 403');
[$c, $j] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kO, str_replace(' 30 ', ' 90 ', $canon))]);
t($c === 400 && !nx_verified18($acc('tam')), 'Signatur über veränderten Text (90 statt 30 Tage) → abgelehnt');
[$c, $j] = $signed($devO2, $kO2, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kO2, $canon)]);
t($c === 403 && !nx_verified18($acc('tam')) && fg_row($row['rid'])['status'] === 'offen', 'Gerät der Besitzerin, aber nicht in der Liste des Root-Agents → 403');
[$c, $j] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kO, $canon)]);
$a = $acc('tam'); $row2 = fg_row($row['rid']);
t($c === 200 && nx_verified18($a) && $a['age_src'] === 'manual' && $row2['status'] === 'freigegeben' && $row2['agent_state'] === 'angewendet' && $row2['extra'] === '' && $row2['key_fp'] === $fpO,
    'gültige Signatur vom eingetragenen Gerät der Besitzerin → eingetragen, Notiz aus der Anfrage gelöscht');
t($audits('Nexus: 18+ manuell vergeben (Besitzerin, Geräte-Freigabe)') === 1 && $nwlogs('Besitzerin: Verified 18+ manuell vergeben (Geräte-Freigabe)', $V['tam']) === 1, 'Geräte-Freigabe protokolliert');
[$c] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kO, $canon)]);
t($c === 409, 'dieselbe Freigabe ein zweites Mal → 409');
t(fg_sync() >= 0 && fg_row($row['rid'])['agent_state'] === 'angewendet', 'fg_sync lässt angewendete 18+-Freigaben in Ruhe');
// manipulierte Notiz in der Datenbank passt nicht mehr zum signierten Hash
admin_nexus_post('nx_age_revoke', ['vrc_id' => $V['tam']]);
$gaOwn(['vrc_id' => $V['tam']] + $ok);
$row = $db->query("SELECT * FROM admin_approvals WHERE action = 'age_grant' AND status = 'offen' ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC);
$ex = json_decode($row['extra'], true); $ex['age']['days'] = 90; $ex['age']['note'] = 'andere Notiz, nachträglich geändert';
$db->prepare('UPDATE admin_approvals SET extra = ? WHERE id = ?')->execute([json_encode($ex), (int)$row['id']]);
$canon = fg_canonical($row['rid'], $row['job_id'], 'age_grant', $row['arg'], $row['requester'], (int)$row['expires']);
[$c, $j] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kO, $canon)]);
t($c === 409 && !nx_verified18($acc('tam')) && fg_row($row['rid'])['agent_state'] === 'Fehler', 'nachträglich veränderte Angaben → nicht eingetragen (Fehler vermerkt)');
// abgelaufene Anfrage
$gaOwn(['vrc_id' => $V['tam']] + $ok);
$row = $db->query("SELECT * FROM admin_approvals WHERE action = 'age_grant' AND status = 'offen' ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC);
$db->prepare('UPDATE admin_approvals SET expires = ? WHERE id = ?')->execute([time() - 1, (int)$row['id']]);
$canon = fg_canonical($row['rid'], $row['job_id'], 'age_grant', $row['arg'], $row['requester'], time() - 1);
[$c] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kO, $canon)]);
t($c === 409 && !nx_verified18($acc('tam')) && fg_row($row['rid'])['extra'] === '', 'abgelaufene Anfrage → nicht eingetragen, Angaben gelöscht');
// kaputte Liste → gesperrt
$status('fehler', []);
t(throws(fn() => $gaOwn(['vrc_id' => $V['tam']] + $ok), '/fehlerhaft/') && !nx_verified18($acc('tam')), 'Liste der Freigabe-Geräte fehlerhaft → manuelle Freigabe gesperrt');
// Nicht-Besitzerin auch hier abgelehnt
$status('an', [$fpO]);
test_2fa_session((int)($O));
t(throws(fn() => admin_nexus_age_grant($uS, ['vrc_id' => $V['tam']] + $ok), '/Nur die Besitzerin/') && !(int)$one($db, "SELECT COUNT(*) FROM admin_approvals WHERE action = 'age_grant' AND requester_id = ?", [$S]), 'RootAdmin ohne eigene Sitzung (Bot/API/App) stellt keine Geräte-Anfrage');
test_2fa_session((int)($S));
t(throws(fn() => admin_nexus_age_grant($uS, ['vrc_id' => $V['tam']] + $ok), '/Verified 18\+/') && !nx_verified18($acc('tam')), 'RootAdmin ohne eigenes Verified 18+ → manuelle Freigabe abgelehnt (harte Grenze)');
acc18_apply($S, 30, 'Persönlich bekannt (Test)', 'Besitzerin (Test)');   // Review 2026-12-19: 18+-Verwaltung nur mit eigenem Verified 18+
$mS = admin_nexus_age_grant($uS, ['vrc_id' => $V['tam']] + $ok);
t(strpos($mS, 'manuell freigegeben bis') !== false && nx_verified18($acc('tam')) && strpos((string)$acc('tam')['age_manual_by'], 'RootAdmin') === 0
    && !(int)$one($db, "SELECT COUNT(*) FROM admin_approvals WHERE action = 'age_grant' AND requester_id = ?", [$S]) && $audits('Nexus: 18+ manuell vergeben (Besitzerin)') >= 2,
    '👑 Hauptregel 2026-12-19: RootAdmin (eigene 2FA-Sitzung) vergibt Verified 18+ manuell – ohne Geräte-Freigabe, mit Notiz und Protokoll');
admin_nexus_post('nx_age_revoke', ['vrc_id' => $V['tam']]);
$status('aus', []);

// ---------- Oberfläche ----------
auth_start_session($uA2); current_user(true);
ob_start(); admin_nexus_view('nx_accounts'); $h = ob_get_clean();
t(strpos($h, 'Nur die Besitzerin und RootAdmins können 18+ manuell vergeben') !== false && strpos($h, 'nx_age_grant') === false, 'Zentrale (weiterer Admin): nur der Hinweis, kein Formular');
auth_start_session($uO); current_user(true); test_2fa_session((int)($O));
admin_nexus_age_grant($uO, ['vrc_id' => $V['tam']] + $ok);
ob_start(); admin_nexus_view('nx_accounts'); $h = ob_get_clean();
t(strpos($h, 'name="action" value="nx_age_grant"') !== false && strpos($h, 'nachweislich volljährig') !== false && strpos($h, 'max="183"') !== false && strpos($h, 'Wie geprüft?') !== false && strpos($h, 'persönlich sicher kennst') !== false, 'Zentrale (Besitzerin): Formular mit Hilfetext, Notiz, Haken, max. 183 Tage');
t(strpos($h, 'Verified 18+ (* bis ' . date('d.m.Y', (int)$acc('tam')['age_manual_until']) . ')') !== false && strpos($h, 'von Besitzerin') !== false, 'Konten-Liste (Zentrale): Abzeichen „Verified 18+ (* bis …)“ mit von/Notiz');
$me = (string)file_get_contents(__DIR__ . '/../../me.php') . (string)file_get_contents(__DIR__ . '/../../inc/modules/me.php');   // Karte: me_age_card()
t(strpos($me, '18+ manuell freigegeben bis') === false && strpos($me, '(von der Besitzerin)') === false, 'me.php#age zeigt eine manuelle Freigabe wie normales Verified 18+ (Stern nur in der Zentrale)');
$a18 = (string)file_get_contents(__DIR__ . '/../../alter18.php');
t(strpos($a18, 'manuell freigegeben') === false, 'alter18.php zeigt eine manuelle Freigabe wie normales Verified 18+');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
