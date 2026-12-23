<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
require_once __DIR__ . '/lib/rootsrc.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 🔐 Freigabe-Anfragen (inc/modules/freigabe.php, sv_request/server_tab.php, adminapi a=approvals|approval_approve|approval_deny):
 * Tabelle (idempotent), Anfrage nur für normale Admins mit Recht „System“ und eingetragenem Freigabe-Gerät, nie RootAdmin-Aufträge,
 * Ablauf nach 10 Minuten, Freigabe „approve“ am Gerät, Signatur über den festen Text (eigener P-256-Testschlüssel, openssl), ablehnen/freigeben,
 * Auftragsdatei mit Freigabe, Gerät nicht auf dem Server eingetragen, RootAdmin-Aufträge von RootAdmins brauchen eine eigene Bestätigung,
 * sobald Freigabe-Geräte eingetragen sind; Ergebnis des Agents übernehmen; Protokoll.
 * Nur Attrappen: Agent-Ordner + Status in einem Wegwerf-Ordner, eigene Testschlüssel, keine echten Konten.
 *   php tools/tests/freigabe_test.php            (SQLite)
 *   php my.php tools/tests/freigabe_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnfg-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.60';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/adminapi.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/modules/admindev.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
set_setting('server_stepup', '0');
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$jobs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$status = function (string $state, array $fps, bool $otp = false) { file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => $otp, 'backup' => ['keep_days' => 14],
    'approvers' => ['state' => $state, 'count' => count($fps), 'fps' => $fps, 'error' => $state === 'fehler' ? 'Freigabe-Ordner hat falsche Rechte' : '']])); };

// ---------- Tabelle ----------
fg_schema();
t(in_array('admin_approvals', db_tables($db), true) && !array_diff(['rid', 'job_id', 'action', 'arg', 'requester', 'self_req', 'expires', 'status', 'key_fp', 'agent_state'], db_columns($db, 'admin_approvals')),
    'Tabelle admin_approvals angelegt (' . $engine . ')');
set_setting('fg_schema', '0');
t(!throws(function () { (new ReflectionFunction('fg_schema'))->invoke(); }), 'Anlegen ist idempotent (CREATE … IF NOT EXISTS)');

// ---------- Konten + Geräte ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(2));
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name, is_system) VALUES (?, 0)')->execute(['FG' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$owner = auth_account(); if (!$owner) { auth_create('fgown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$rSys = $mkrole(['admin.access', 'system.manage', 'audit.view']); $rRead = $mkrole(['admin.access']);
$S = auth_create('fgsup' . $sfx, $PW, $rSys); $A = auth_create('fgadm' . $sfx, $PW, $rSys); $R = auth_create('fgrd' . $sfx, $PW, $rRead);
foreach ([(int)$owner['id'], $S, $A, $R] as $id) $db->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$id]);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . $owner['username'] . "\nfgsup$sfx\n");
$uS = user_load($S); $uA = user_load($A); $uR = user_load($R);
t(sv_is_superuser($uS) && !sv_is_superuser($uA), 'RootAdmin aus der Server-Liste');

$mkkey = function () { $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $pem = openssl_pkey_get_details($k)['key'];
    return [$k, base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)))]; };
$api = function (string $method, string $a, $body = null) { $get = ['v' => '1', 'a' => $a]; return adm_handle(['method' => $method, 'uri' => '/adminapi.php?' . http_build_query($get), 'body' => $body === null ? '' : json_encode($body), 'get' => $get, 'headers' => [], 'https' => true]); };
$pair = function (array $iss, string $pub, string $kind) use ($api) { [, $j] = $api('POST', 'pair', ['code' => $iss['shown'], 'pubkey' => $pub, 'device_name' => 'T', 'kind' => $kind]); return (string)($j['device_id'] ?? ''); };
$signed = function (string $dev, $key, string $method, string $a, $body = null) {
    $get = ['v' => '1', 'a' => $a]; $uri = '/adminapi.php?' . http_build_query($get); $raw = $body === null ? '' : json_encode($body);
    $ts = (string)adm_now(); $nonce = bin2hex(random_bytes(16));
    openssl_sign(adm_sig_text($method, $uri, $ts, $nonce, $raw), $sig, $key, OPENSSL_ALGO_SHA256);
    return adm_handle(['method' => $method, 'uri' => $uri, 'body' => $raw, 'get' => $get, 'headers' => ['X-GN-Device' => $dev, 'X-GN-Ts' => $ts, 'X-GN-Nonce' => $nonce, 'X-GN-Sig' => base64_encode($sig)], 'https' => true]);
};
t(in_array('approve', ADM_WATCH_DEFAULT, true) && isset(ADM_SCOPES['approve']), 'Freigabe „approve“: neu, Vorgabe für Uhren (Handy: alle)');
[$kSP, $pubSP] = $mkkey(); [$kSW, $pubSW] = $mkkey(); [$kAP, $pubAP] = $mkkey(); [$kX, $pubX] = $mkkey(); [$kS2, $pubS2] = $mkkey();
$devSP = $pair(adm_issue(null, $S, ['kind' => 'phone']), $pubSP, 'phone');                                                  // RootAdmin, Handy (alle Freigaben)
$devSW = $pair(adm_issue(null, $S, ['kind' => 'watch', 'scopes' => ['read', 'panic', 'confirm']]), $pubSW, 'watch');        // RootAdmin, Uhr ohne „approve“
$devAP = $pair(adm_issue(null, $A, ['kind' => 'phone']), $pubAP, 'phone');                                                  // normaler Admin, Handy
$devS2 = $pair(adm_issue(null, $S, ['kind' => 'watch']), $pubS2, 'watch');                                                  // RootAdmin, Uhr (Vorgabe inkl. approve), nicht auf dem Server eingetragen
$fpSP = adm_key_fp($pubSP); $fpS2 = adm_key_fp($pubS2);
t($devSP !== '' && $devSW !== '' && $devAP !== '' && $devS2 !== '' && preg_match('/^[0-9a-f]{64}$/', $fpSP) && (string)adm_device_by_pub($devSP)['key_fp'] === $fpSP, 'Geräte gekoppelt, Fingerabdruck = SHA-256 des SPKI');
t(in_array('approve', adm_scopes_parse((string)adm_device_by_pub($devS2)['scopes']), true), 'Uhr ohne ausdrückliche Freigaben bekommt „approve“');

// ---------- Anfrage stellen ----------
$status('aus', []);
t(throws(fn() => fg_request($uA, 'restart:nginx'), '/kein Freigabe-Gerät/'), 'ohne eingetragenes Freigabe-Gerät: keine Anfrage');
t(!sv_can_act($uA), 'ohne Server-Code und ohne Freigabe-Gerät: normaler Admin nur Ansicht');
$status('an', [$fpSP]);
t(sv_can_act($uA) && fg_active(), 'mit Freigabe-Gerät: normaler Admin kann Aufträge anfragen');
t(throws(fn() => fg_request($uR, 'restart:nginx'), '/system\.manage/'), 'ohne Recht „System“ → abgelehnt');
t(throws(fn() => fg_request($uS, 'restart:nginx'), '/keine Freigabe/'), 'RootAdmin fragen normale Aufträge nicht an (brauchen keine)');
t(throws(fn() => fg_request($uA, 'ssh_key_del', 'SHA256:' . str_repeat('A', 43)), '/nur RootAdmins/'), 'RootAdmin-Auftrag (ssh_key_del) → für normale Admins nie anfragbar');
t(throws(fn() => fg_request($uA, 'backup_plan', 'tage=5'), '/nur RootAdmins/'), 'kürzere Aufbewahrung (su_only nach Argument) → nie anfragbar');
t(throws(fn() => fg_request($uA, 'rm -rf'), '/Unbekannter/') && throws(fn() => fg_request($uA, 'logs', 'nicht-da'), '/Ungültige/'), 'unbekannter Auftrag / ungültiges Argument → abgelehnt');
t(throws(fn() => fg_request($uA + ['preview' => 1], 'check'), '/Ansicht/'), '„Ansicht als Rolle“ → abgelehnt');
$t0 = time();
$m = fg_request($uA, 'restart:nginx');
$row = $db->query("SELECT * FROM admin_approvals WHERE action = 'restart:nginx'")->fetch(PDO::FETCH_ASSOC);
t(strpos($m, 'Freigabe angefragt') !== false && $row && $row['status'] === 'offen' && (int)$row['expires'] - (int)$row['created'] === 600 && (int)$row['self_req'] === 0
    && $row['requester'] === 'fgadm' . $sfx && preg_match('/^[0-9a-f]{16}$/', $row['rid']) && preg_match('/^[0-9a-f]{16}$/', $row['job_id']) && !$jobs(), 'Anfrage: offen, 10 Minuten, noch KEIN Auftrag an den Server');
t(strpos(fg_request($uA, 'restart:nginx'), 'wartet schon') !== false && (int)$one("SELECT COUNT(*) FROM admin_approvals WHERE action = 'restart:nginx'") === 1, 'gleiche Anfrage zweimal → keine zweite');
t((int)$one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Freigabe: angefragt'") === 1, 'Anfrage im Audit-Log');
auth_start_session($uA); current_user(true);
$m2 = admin_server_post('sv_do', ['do' => 'backup', 'fg' => '1']);
t(strpos($m2, 'Freigabe angefragt') !== false && (int)$one("SELECT COUNT(*) FROM admin_approvals WHERE action = 'backup' AND status = 'offen'") === 1, 'Zentrale: Knopf „🔐 Freigabe anfragen“ (sv_do + fg=1) legt eine Anfrage an');
t(throws(fn() => admin_server_post('sv_do', ['do' => 'update']), '/Server-Code/') && !$jobs(), 'Zentrale ohne fg und ohne eingerichteten Server-Code → abgelehnt (wie bisher)');

// ---------- Liste am Gerät ----------
[$c, $j] = $signed($devSP, $kSP, 'GET', 'approvals');
$it = null; foreach ((array)($j['approvals'] ?? []) as $x) if ($x['action'] === 'restart:nginx') $it = $x;
t($c === 200 && $it && $it['id'] === $row['rid'] && $it['job_id'] === $row['job_id'] && $it['requester'] === 'fgadm' . $sfx && $it['expires'] === (int)$row['expires']
    && strpos($it['label'], 'Neu starten') !== false && $it['self'] === false && $j['device_registered'] === true && $j['sig_prefix'] === 'gn-approve-v1', 'Liste (RootAdmin-Handy): alles zum Anzeigen und Signieren');
[$c, $j] = $signed($devSW, $kSW, 'GET', 'approvals');
t($c === 403 && strpos($j['error'], 'approve') !== false, 'Uhr ohne Freigabe „approve“ → 403');
[$c, $j] = $signed($devAP, $kAP, 'GET', 'approvals');
t($c === 403 && strpos($j['error'], 'RootAdmin') !== false, 'Gerät eines normalen Admins → 403 (nur RootAdmins)');
[$c, $j] = $signed($devSP, $kSP, 'GET', 'overview');
t($c === 200 && ($j['approvals_open'] ?? -1) === 2, 'Übersicht: Zahl offener Freigaben (Kachel „Freigaben (n)“)');

// ---------- Signatur + Entscheidung ----------
$canon = fg_canonical($row['rid'], $row['job_id'], 'restart:nginx', '', 'fgadm' . $sfx, (int)$row['expires']);
t($canon === "gn-approve-v1\n" . $row['rid'] . "\n" . $row['job_id'] . "\nrestart:nginx\n\nfgadm$sfx\n" . $row['expires'], 'Freigabe-Text: Präfix, Anfrage, Auftrag-ID, Auftrag, Argument, von, gültig bis');
$sign = function ($key, string $text) { openssl_sign($text, $s, $key, OPENSSL_ALGO_SHA256); return base64_encode($s); };
[$c, $j] = $signed($devSP, $kSP, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kX, $canon)]);
t($c === 400 && strpos($j['error'], 'Signatur') !== false && !$jobs() && fg_row($row['rid'])['status'] === 'offen', 'fremder Schlüssel → abgelehnt, nichts abgelegt');
[$c, $j] = $signed($devSP, $kSP, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kSP, str_replace('restart:nginx', 'restart:mariadb', $canon))]);
t($c === 400 && !$jobs(), 'signierter Text ≠ Anfrage (Auftrag verändert) → abgelehnt');
[$c, $j] = $signed($devSP, $kSP, 'POST', 'approval_approve', ['id' => $row['rid']]);
t($c === 400 && strpos($j['error'], 'sig') !== false, 'ohne Signatur → 400');
[$c, $j] = $signed($devS2, $kS2, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kS2, $canon)]);
t($c === 403 && strpos($j['error'], 'ghostnode freigabe geraet add') !== false && !$jobs() && fg_row($row['rid'])['status'] === 'offen', 'Gerät nicht auf dem Server eingetragen → 403 mit Befehl für root');
[$c, $j] = $signed($devSP, $kSP, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kSP, $canon)]);
$jb = $jobs();
t($c === 200 && $j['status'] === 'freigegeben' && count($jb) === 1 && $jb[0]['id'] === $row['job_id'] && $jb[0]['action'] === 'restart:nginx' && $jb[0]['by'] === 'fgadm' . $sfx
    && !isset($jb[0]['otp']) && $jb[0]['approval']['rid'] === $row['rid'] && $jb[0]['approval']['key'] === $fpSP && $jb[0]['approval']['exp'] === (int)$row['expires'], 'Freigabe: Auftrag mit Freigabe (Anfrage, Schlüssel, Signatur, gültig bis) für den Agent abgelegt');
t(openssl_verify($canon, base64_decode($jb[0]['approval']['sig']), adm_pubkey_pem($pubSP), OPENSSL_ALGO_SHA256) === 1, 'Signatur in der Auftragsdatei prüft gegen den Geräteschlüssel (wie im Agent)');
t(fg_row($row['rid'])['status'] === 'freigegeben' && fg_row($row['rid'])['key_fp'] === $fpSP && (int)$one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Freigabe: freigegeben'") === 1, 'Status freigegeben + Protokoll');
[$c, $j] = $signed($devSP, $kSP, 'POST', 'approval_approve', ['id' => $row['rid'], 'sig' => $sign($kSP, $canon)]);
t($c === 409 && count($jobs()) === 1, 'zweites Freigeben → 409, kein zweiter Auftrag');
$clear();
// Ablehnen
$rb = $db->query("SELECT * FROM admin_approvals WHERE action = 'backup'")->fetch(PDO::FETCH_ASSOC);
[$c, $j] = $signed($devSP, $kSP, 'POST', 'approval_deny', ['id' => $rb['rid']]);
t($c === 200 && $j['status'] === 'abgelehnt' && fg_row($rb['rid'])['status'] === 'abgelehnt' && !$jobs() && (int)$one("SELECT COUNT(*) FROM admin_audit WHERE action = 'Freigabe: abgelehnt'") === 1, 'Ablehnen: kein Auftrag, Protokoll');
[$c] = $signed($devSP, $kSP, 'POST', 'approval_deny', ['id' => 'ffffffffffffffff']);
t($c === 404, 'unbekannte Anfrage → 404');
// Ablauf
fg_request($uA, 'watchdog');
$rw = $db->query("SELECT * FROM admin_approvals WHERE action = 'watchdog'")->fetch(PDO::FETCH_ASSOC);
$GLOBALS['__adm_now'] = (int)$rw['expires'] + 1;
[$c, $j] = $signed($devSP, $kSP, 'GET', 'approvals');
$ids = array_column((array)($j['approvals'] ?? []), 'id');
t(!in_array($rw['rid'], $ids, true) && fg_row($rw['rid'])['status'] === 'abgelaufen', 'nach 10 Minuten: abgelaufen, nicht mehr in der Liste');
$cw = fg_canonical($rw['rid'], $rw['job_id'], 'watchdog', '', 'fgadm' . $sfx, (int)$rw['expires']);
[$c, $j] = $signed($devSP, $kSP, 'POST', 'approval_approve', ['id' => $rw['rid'], 'sig' => $sign($kSP, $cw)]);
unset($GLOBALS['__adm_now']);
t($c === 409 && !$jobs() && (int)$one("SELECT COUNT(*) FROM event_log WHERE action = 'Freigabe: abgelaufen'") >= 1, 'abgelaufene Anfrage freigeben → 409, Protokoll „abgelaufen“');
// Grenze offener Anfragen
foreach (['restart:apache2', 'restart:php-fpm', 'restart:cron', 'restart:fail2ban', 'restart:coturn'] as $x) { try { fg_request($uA, $x); } catch (Throwable $e) { /* Grenze */ } }
t(throws(fn() => fg_request($uA, 'restart:vsftpd'), '/offene Freigabe-Anfragen/'), 'höchstens 5 offene Anfragen je Person');
$db->exec("UPDATE admin_approvals SET status = 'abgelehnt' WHERE status = 'offen'");

// ---------- RootAdmin: kritische Aufträge brauchen eine eigene Bestätigung ----------
auth_start_session($uS); current_user(true); test_2fa_session((int)($S));
$fp43 = 'SHA256:' . str_repeat('B', 43);
$status('aus', []);
$m = sv_request('ssh_key_del', $fp43);
t(strpos($m, 'Auftrag angenommen') !== false && count($jobs()) === 1 && !isset($jobs()[0]['approval']), 'ohne Freigabe-Geräte: RootAdmin-Auftrag direkt (wie bisher)');
$clear();
$status('an', [$fpSP]);
$m = sv_request('ssh_key_del', $fp43);
$rs = $db->query("SELECT * FROM admin_approvals WHERE action = 'ssh_key_del' AND status = 'offen'")->fetch(PDO::FETCH_ASSOC);
t(strpos($m, 'Bestätige in der Admin-App') !== false && !$jobs() && $rs && (int)$rs['self_req'] === 1 && $rs['requester'] === 'fgsup' . $sfx, 'mit Freigabe-Geräten: RootAdmin-Auftrag → „Bestätige in der Admin-App“, noch kein Auftrag');
$m = sv_request('backup');
t(strpos($m, 'Auftrag angenommen') !== false && count($jobs()) === 1 && $jobs()[0]['action'] === 'backup', 'normale Aufträge bleiben für RootAdmin frei');
$clear();
$status('fehler', []);
t(strpos(sv_request('fw_open', '25565/tcp - Minecraft'), 'Bestätige') !== false && !$jobs(), 'Freigabe-Liste kaputt: RootAdmin-Auftrag trotzdem nur mit Bestätigung (Agent lehnt sonst ab)');
$status('an', [$fpSP]);
[$c, $j] = $signed($devSP, $kSP, 'GET', 'approvals');
$it = null; foreach ((array)($j['approvals'] ?? []) as $x) if ($x['action'] === 'ssh_key_del') $it = $x;
t($c === 200 && $it && $it['self'] === true && $it['arg'] === $fp43, 'eigene Bestätigung erscheint auf dem Gerät (self)');
[$c, $j] = $signed($devSP, $kSP, 'POST', 'approval_approve', ['id' => $rs['rid'], 'sig' => $sign($kSP, fg_canonical($rs['rid'], $rs['job_id'], 'ssh_key_del', $fp43, 'fgsup' . $sfx, (int)$rs['expires']))]);
$jb = $jobs();
t($c === 200 && count($jb) === 1 && $jb[0]['action'] === 'ssh_key_del' && $jb[0]['arg'] === $fp43 && $jb[0]['by'] === 'fgsup' . $sfx && $jb[0]['approval']['key'] === $fpSP, 'bestätigt: RootAdmin-Auftrag mit Freigabe abgelegt');
// Ergebnis des Agents übernehmen
file_put_contents(SV_DIR . '/results/' . $rs['job_id'] . '.json', json_encode(['id' => $rs['job_id'], 'action' => 'ssh_key_del', 'state' => 'ok', 'approval' => 'Freigabe von Gerät ' . substr($fpSP, 0, 16) . '…']));
file_put_contents(SV_DIR . '/results/' . $row['job_id'] . '.json', json_encode(['id' => $row['job_id'], 'action' => 'restart:nginx', 'state' => 'abgelehnt', 'out' => 'Signatur der Freigabe ungültig.']));
$sy = fg_sync();
t($sy === 2 && fg_row($rs['rid'])['agent_state'] === 'angenommen' && fg_row($row['rid'])['agent_state'] === 'abgelehnt' && fg_row($row['rid'])['agent_note'] === 'Signatur der Freigabe ungültig.'
    && (int)$one("SELECT COUNT(*) FROM event_log WHERE action = 'Freigabe: Server hat abgelehnt'") === 1 && fg_sync() === 0, 'Ergebnis des Agents (angenommen/abgelehnt + Grund) übernommen und protokolliert, nur einmal');
$clear();

// ---------- Zentrale ----------
auth_start_session($uA); current_user(true);
$h = sv_fg_card();
t(strpos($h, 'Deine Anfragen') !== false && strpos($h, '>abgelehnt</td>') !== false && strpos($h, 'Geräte der RootAdmin') === false, 'Karte (normaler Admin): eigene Anfragen mit Stand, keine Geräteliste');
auth_start_session($uS); current_user(true);
$h = sv_fg_card();
t(strpos($h, fg_fp_show($fpSP)) !== false && strpos($h, '>eingetragen</td>') !== false && strpos($h, 'ghostnode freigabe geraet add ' . $fpS2) !== false && strpos($h, fg_fp_show(adm_key_fp($pubSW))) === false,
    'Karte (RootAdmin): Fingerabdrücke in Vierergruppen, eingetragen/Befehl für root; Geräte ohne „approve“ fehlen');
$status('aus', []);
t(strpos(sv_fg_card(), 'Empfehlung') !== false, 'ohne Freigabe-Geräte: Empfehlung „ghostnode freigabe geraet add“');

// ---------- Quelltext ----------
$root = dirname(__DIR__, 2);
$sh = (string)root_src($root);
t(strpos($sh, "def approval_check(") !== false && strpos($sh, "'openssl', 'dgst', '-sha256', '-verify'") !== false && strpos($sh, "APPROVERS = '/etc/ghostnode/approvers'") !== false, 'Agent prüft die Signatur selbst (openssl, Liste von root)');
t(strpos(FG_SIG_PREFIX, 'gn-approve-v1') === 0 && strpos($sh, "'gn-approve-v1\\n%s\\n%s\\n%s\\n%s\\n%s\\n%d'") !== false, 'gleicher Freigabe-Text auf Webseite und im Agent');

@array_map('unlink', glob(SV_DIR . '/requests/*') ?: []);
echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
