<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🛡 GhostVPN – Webseiten-Seite (inc/modules/ghostvpn.php, inc/admin/ghostvpn_card.php, Migration 18) – nur Attrappen, keine echten Schlüssel.
 * VPN-Erkennung nur aus REMOTE_ADDR (Kopf-Spoofing zählt nie), Bindung Peer↔Konto (fremder Peer zählt nicht), entzogene Peers, Wand aus/Hinweis/Pflicht
 * (RootAdmin/SuperAdmin herunter, Besitzerin nie, oauth.php/CLI nie), Step-up über GhostVPN (#115: im ganzen Admin inkl. festem Boden; Ausnahmen
 * 2FA-Einstellungen, GhostVPN senken und RootAdmin/SuperAdmin vergeben/entziehen bleiben echte 2FA; 🔞-Räume nach Not-Aus nur die Besitzerin über ihr Gerät),
 * 18+/18++-Step-up (adult_stepup_require) mit GhostVPN, Notfall-Login 3FA (alle drei Faktoren, nur Besitzerin, Rate-Limit, Notfallcode einmal,
 * Auto-Wiedereinschalten, Audit, Mail), Konsole (Modus, Wand, Notfallcode, Konto-Prüfung).
 *   php tools/tests/ghostvpn_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/ghostvpn_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvpn-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true); mkdir($tmp . '/spool', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
define('VPN_JSON_TRUST_TEST', 1);
define('VPN_SPOOL', $tmp . '/spool');
define('VPN_FRONT_FILE', $tmp . '/front.key');   // Nachweis „über nginx“ (wie vom Root-Script, Attrappe)
$FRONT = bin2hex(random_bytes(32)); file_put_contents(VPN_FRONT_FILE, $FRONT . "\n");
$PUBLIC = '203.0.113.77';
$_SERVER['REMOTE_ADDR'] = $PUBLIC;
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/roles_tab.php';
require_once __DIR__ . '/../../inc/modules/age18acc.php';
require_once __DIR__ . '/../../inc/admin/backup_tab.php';
require_once __DIR__ . '/../../inc/admin/darkroom_card.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$audits = fn(string $like) => (int)$one('SELECT COUNT(*) FROM audit_log WHERE action LIKE ?', [$like]);
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false, 'approvers' => ['state' => 'aus', 'count' => 0, 'fps' => [], 'error' => '']]));

t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 18 && !array_diff(['vpn_entzug', 'vpn_notfall', 'vpn_versuche'], db_tables($db))
  && !array_diff(['pub', 'name', 'konto_id', 'by_uid', 'ts'], db_columns($db, 'vpn_entzug')) && !array_diff(['hash', 'created', 'used_at'], db_columns($db, 'vpn_notfall')), 'Migration 18: Tabellen vpn_entzug, vpn_notfall, vpn_versuche (' . $engine . ')');

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('vpnown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare("UPDATE users SET password_hash = ?, active = 1, email = ? WHERE id = ?")->execute([password_hash($PW, PASSWORD_DEFAULT), 'besitzerin@example.test', $O]);
$R = auth_create('vpnroot' . $sfx, $PW, 1, 'RootAdmin');          // RootAdmin (Server-Liste)
$SA = auth_create('vpnsuper' . $sfx, $PW, 1, 'SuperAdmin');       // Rolle SuperAdmin
$M = auth_create('vpnmem' . $sfx, $PW, 2, 'Mitglied');
$N2 = auth_create('vpnno2fa' . $sfx, $PW, 1, 'Admin ohne 2FA');
foreach ([$O, $R, $SA, $M] as $id) totp_enable($id, $SECRET);
$superRole = role_by_slug('superadmin');
if ($superRole) { $db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$SA, (int)$superRole['id']]); roles_sync_compat($SA); }
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($O)['username'] . "\n" . user_load($R)['username'] . "\n");
t((bool)$superRole && roles_is_superuser(user_load($R)) && !roles_is_superuser(user_load($SA)), 'Ausgangslage: RootAdmin aus der Liste, SuperAdmin über die Rolle');

// ---------- Peer-Liste (wie vom Root-Script) ----------
$pub = fn(string $c) => substr(base64_encode(str_repeat($c, 32)), 0, 42) . 'A=';
$P_SA = $pub('a'); $P_R = $pub('b'); $P_O = $pub('c');
$json = ['v' => 1, 'installed' => true, 'time' => time(), 'port' => 51820, 'endpoint' => 'site.test:51820', 'peers' => [
    ['name' => 'sa-handy', 'konto_id' => $SA, 'konto' => 'vpnsuper', 'ip4' => '10.77.0.2', 'ip6' => 'fd47:6e76:706e::2', 'profil' => 'split', 'pub' => $P_SA, 'created' => time(), 'handshake' => time()],
    ['name' => 'root-pc', 'konto_id' => $R, 'konto' => 'vpnroot', 'ip4' => '10.77.0.130', 'ip6' => 'fd47:6e76:706e::82', 'profil' => 'voll', 'pub' => $P_R, 'created' => time(), 'handshake' => 0],
    ['name' => 'owner-handy', 'konto_id' => $O, 'konto' => 'besitzerin', 'ip4' => '10.77.0.3', 'ip6' => 'fd47:6e76:706e::3', 'profil' => 'split', 'pub' => $P_O, 'created' => time(), 'handshake' => 0],
    ['name' => 'Kaputt Name', 'konto_id' => $M, 'ip4' => '10.77.0.4', 'pub' => $pub('d')],                                 // ungültiger Name
    ['name' => 'fremdnetz', 'konto_id' => $M, 'ip4' => '192.168.1.5', 'pub' => $pub('e')],                                // außerhalb des Bereichs
    ['name' => 'ohnekonto', 'konto_id' => 0, 'ip4' => '10.77.0.5', 'pub' => $pub('f')],                                    // ohne Konto
    ['name' => 'schluessel', 'konto_id' => $M, 'ip4' => '10.77.0.6', 'pub' => 'nicht-base64', 'priv' => 'GEHEIM'],        // falscher Schlüssel
    ['name' => 'server-ip', 'konto_id' => $M, 'ip4' => '10.77.0.1', 'pub' => $pub('g')],                                // Adresse des Servers selbst
    ['name' => 'server-ip6', 'konto_id' => $M, 'ip4' => '10.77.0.7', 'ip6' => 'fd47:6e76:706e::1', 'pub' => $pub('h')],  // IPv6 des Servers selbst
]];
file_put_contents(VPN_JSON, json_encode($json));
$st = vpn_state(true);
t($st && $st['installed'] && count($st['peers']) === 3 && array_column($st['peers'], 'name') === ['sa-handy', 'root-pc', 'owner-handy'], 'vpn.json: nur gültige Peers (Name, Bereich, Konto, Schlüssel, nie die Server-Adresse)');
t(!str_contains(json_encode($st), 'GEHEIM'), 'unbekannte Felder (z. B. „priv“) werden nie übernommen');
$GLOBALS['__vpn_nomemo'] = 1;
// wie hinter nginx: X-Real-IP = Gegenstelle, X-GN-Front = Nachweis (einzelne Tests überschreiben/entfernen das über $h; Wert null = Kopf fehlt)
$at = function (string $ip, array $h = []) use ($FRONT) { foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_FORWARDED', 'HTTP_X_GN_FRONT'] as $k) unset($_SERVER[$k]);
    $_SERVER['REMOTE_ADDR'] = $ip; $_SERVER['HTTP_X_REAL_IP'] = $ip; $_SERVER['HTTP_X_GN_FRONT'] = $FRONT; foreach ($h as $k => $v) { if ($v === null) unset($_SERVER[$k]); else $_SERVER[$k] = $v; } };
$u = fn(int $id) => user_load($id);

// ---------- Adressen ----------
t(vpn_in_range('10.77.0.2') && vpn_in_range('fd47:6e76:706e::82') && vpn_in_range('::ffff:10.77.0.2') && !vpn_in_range('10.77.1.2') && !vpn_in_range('10.7.0.2') && !vpn_in_range('fd47:6e76:706f::2') && !vpn_in_range('x') && !vpn_in_range(''),
  'VPN-Bereich: 10.77.0.0/24 + fd47:6e76:706e::/64 (auch IPv4-gemappt), sonst nicht');

// ---------- Bindung Peer ↔ Konto ----------
$at('10.77.0.2');
t(($p = vpn_own_peer($u($SA))) && $p['name'] === 'sa-handy', 'eigener Peer (10.77.0.2) → erkannt');
t(vpn_own_peer($u($R)) === null, 'fremder Peer: Adresse gehört einem anderen Konto → zählt nicht');
$at('10.77.0.9'); t(vpn_own_peer($u($SA)) === null, 'VPN-Adresse ohne Peer → zählt nicht („irgendeine VPN-IP“ reicht nie)');
$at('fd47:6e76:706e:0:0:0:0:82'); t(($p = vpn_own_peer($u($R))) && $p['name'] === 'root-pc', 'IPv6 (nicht kanonisch geschrieben) → richtiger Peer');
$at('::ffff:10.77.0.130'); t(vpn_own_peer($u($R)) !== null, 'IPv4-gemappte Adresse → richtiger Peer');
// ---------- Kopf-Spoofing ----------
$spoof = ['HTTP_X_FORWARDED_FOR' => '10.77.0.2', 'HTTP_X_REAL_IP' => '10.77.0.2', 'HTTP_CLIENT_IP' => '10.77.0.2', 'HTTP_FORWARDED' => 'for=10.77.0.2'];
$at($PUBLIC, $spoof); t(vpn_own_peer($u($SA)) === null && vpn_request_ip() !== '10.77.0.2', 'X-Forwarded-For / X-Real-IP / Client-IP / Forwarded = VPN-Adresse → zählt NIE (nur REMOTE_ADDR)');
$at('127.0.0.1', $spoof); t(vpn_own_peer($u($SA)) === null, 'auch von 127.0.0.1 (Proxy ohne mod_remoteip) zählt kein Kopf');
// mod_remoteip geht über 127.0.0.1 hinweg: Anfrage vom Server selbst über nginx mit eigenem X-Forwarded-For → REMOTE_ADDR = VPN-Adresse, nginx' X-Real-IP = 127.0.0.1
$at('10.77.0.2', ['HTTP_X_REAL_IP' => '127.0.0.1']); t(vpn_own_peer($u($SA)) === null && vpn_request_ip() === '', 'vom Server selbst (X-Real-IP von nginx ≠ REMOTE_ADDR) → zählt nicht');
$at('10.77.0.2', ['HTTP_X_REAL_IP' => '10.77.0.2']); t(vpn_own_peer($u($SA)) !== null, 'hinter nginx: X-Real-IP = REMOTE_ADDR → eigener Peer');
$at('::ffff:10.77.0.2', ['HTTP_X_REAL_IP' => '10.77.0.2']); t(vpn_own_peer($u($SA)) !== null, 'X-Real-IP/REMOTE_ADDR in verschiedenen Schreibweisen derselben Adresse → zählt');
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/ghostvpn.php');
preg_match_all('/\$_SERVER\[.(HTTP_[A-Z_]+)/', $src, $hm);
t(array_values(array_unique($hm[1])) === ['HTTP_X_GN_FRONT', 'HTTP_X_REAL_IP'] && !str_contains($src, 'getallheaders') && !str_contains($src, 'HTTP_X_FORWARDED'), 'ghostvpn.php liest nur X-GN-Front (Nachweis) und X-Real-IP (nur zum Ablehnen), nie X-Forwarded-For');
// ---------- Nachweis „über nginx“ (Härtung 2026-12-18): Apache direkt auf 127.0.0.1:BACKEND_PORT mit gesetztem X-Forwarded-For + X-Real-IP ----------
$at('10.77.0.2', ['HTTP_X_GN_FRONT' => null]); t(vpn_own_peer($u($SA)) === null && vpn_request_ip() === '', 'Kopf X-GN-Front fehlt (Apache direkt angesprochen, X-Real-IP passt) → kein VPN');
$at('10.77.0.2', ['HTTP_X_GN_FRONT' => str_repeat('0', 64)]); t(vpn_own_peer($u($SA)) === null, 'falscher Nachweis → kein VPN');
$at('10.77.0.2', ['HTTP_X_GN_FRONT' => substr($FRONT, 0, 63)]); t(vpn_own_peer($u($SA)) === null, 'Nachweis abgeschnitten → kein VPN');
$at('10.77.0.2', ['HTTP_X_GN_FRONT' => strtoupper($FRONT)]); t(vpn_own_peer($u($SA)) === null, 'Nachweis in anderer Schreibweise → kein VPN');
$at('10.77.0.2', ['HTTP_X_GN_FRONT' => ['x']]); t(vpn_own_peer($u($SA)) === null, 'Nachweis kein Text → kein VPN');
$at('10.77.0.2', ['HTTP_X_REAL_IP' => null]); t(vpn_own_peer($u($SA)) === null, 'richtiger Nachweis, aber X-Real-IP fehlt → kein VPN');
$at('10.77.0.2'); t(($p = vpn_own_peer($u($SA))) && $p['name'] === 'sa-handy' && vpn_request_ip() === '10.77.0.2', 'richtiger Nachweis + X-Real-IP = REMOTE_ADDR → VPN (eigener Peer)');
$at($PUBLIC, ['HTTP_X_GN_FRONT' => null]); t(vpn_request_ip() === $PUBLIC, 'Adressen außerhalb des VPN-Bereichs bleiben unverändert (Nachweis nur für VPN nötig)');
$saveF = (string)file_get_contents(VPN_FRONT_FILE);
@unlink(VPN_FRONT_FILE); vpn_front_secret(true); $at('10.77.0.2', ['HTTP_X_GN_FRONT' => '']);
t(!vpn_front_ready() && vpn_own_peer($u($SA)) === null, 'Geheimnis fehlt am Server (alter Stand), Kopf leer → kein VPN (fail closed)');
$at('10.77.0.2', ['HTTP_X_GN_FRONT' => trim($saveF)]); t(vpn_own_peer($u($SA)) === null, 'Geheimnis fehlt am Server → auch mit „richtigem“ Kopf kein VPN');
file_put_contents(VPN_FRONT_FILE, "zu-kurz\n"); $at('10.77.0.2', ['HTTP_X_GN_FRONT' => 'zu-kurz']); t(!vpn_front_ready() && vpn_own_peer($u($SA)) === null, 'kaputtes Geheimnis (nicht 64 Hex) → kein VPN, auch wenn der Kopf gleich ist');
file_put_contents(VPN_FRONT_FILE, $saveF); vpn_front_secret(true);
$at('10.77.0.2'); t(vpn_front_ready() && vpn_own_peer($u($SA)) !== null, 'Geheimnis wieder da → VPN zählt wieder');
$j2 = $json; $j2['installed'] = false; file_put_contents(VPN_JSON, json_encode($j2)); vpn_state(true);
$at('10.77.0.2'); t(vpn_own_peer($u($SA)) === null, 'GhostVPN abgeschaltet (installed=false, Geräte-Dateien noch da) → kein Peer zählt');
file_put_contents(VPN_JSON, json_encode($json)); vpn_state(true);
// ---------- Datei vom Root-Server ----------
file_put_contents(VPN_JSON, '{kaputt'); t(vpn_state(true) === null, 'kaputte vpn.json → nichts zählt (fail closed)');
file_put_contents(VPN_JSON, json_encode(['v' => 2] + $json)); t(vpn_state(true) === null, 'unbekannte Version → nichts zählt');
file_put_contents(VPN_JSON, json_encode($json)); vpn_state(true);

// ---------- Wand ----------
$web = function (int $uid, string $ip, string $script = '/admin.php') use ($at) { $GLOBALS['__vpn_web'] = 1; $_SESSION['auth']['uid'] = $uid; $_SERVER['SCRIPT_NAME'] = $script; $at($ip); };
set_setting('vpn_modus', 'hinweis');
$web($R, $PUBLIC);
t(vpn_mode() === 'hinweis' && roles_is_superuser($u($R)), 'Standard „Hinweis“: RootAdmin ohne VPN bleibt RootAdmin');
t(str_contains(vpn_banner($u($R)), 'Hinweis'), 'Hinweis-Text für RootAdmin ohne VPN');
set_setting('vpn_modus', 'pflicht');
t(!roles_is_superuser($u($R)) && roles_is_superuser($u($R), true) && vpn_wall_reason($u($R)) !== '', 'Pflicht ohne VPN: RootAdmin → normaler Admin (Liste unverändert)');
$perm = roles_user_permissions($R);
t(str_contains(vpn_banner($u($R)), 'Nur über GhostVPN'), 'Hinweis „nur über GhostVPN“');
$web($R, '10.77.0.130'); t(roles_is_superuser($u($R)) && vpn_banner($u($R)) === '', 'Pflicht über das eigene Gerät: RootAdmin');
$web($R, '10.77.0.2'); t(!roles_is_superuser($u($R)), 'Pflicht über das Gerät eines ANDEREN Kontos → kein RootAdmin');
$web($R, $PUBLIC, '/oauth.php'); t(roles_is_superuser($u($R)), 'oauth.php (Anmeldung bei Diensten, z. B. GhostServers) → Wand gilt nicht');
$web($M, $PUBLIC); t(roles_is_superuser($u($R)), 'Wand gilt nur für die angemeldete Person selbst (andere Konten unberührt)');
unset($GLOBALS['__vpn_web']); $_SESSION['auth']['uid'] = $R; $_SERVER['SCRIPT_NAME'] = '/admin.php';
t(roles_is_superuser($u($R)), 'Konsole/Cron (CLI ohne Web) → Wand gilt nie');
$web($O, $PUBLIC); t(roles_is_superuser($u($O)) && roles_rank($u($O)) === PHP_INT_MAX && vpn_banner($u($O)) === '', 'Besitzerin: nie ausgesperrt (Pflicht, ohne VPN)');
// Nachweis „über nginx“ fehlt am Server (alter Stand): Hinweis „ghostnode update“ für Besitzerin/RootAdmin, normale Anmeldung bleibt, Gerät zählt nicht
$saveF = (string)file_get_contents(VPN_FRONT_FILE); @unlink(VPN_FRONT_FILE); vpn_front_secret(true);
$web($O, $PUBLIC); t(str_contains(vpn_banner($u($O)), 'ghostnode update') && roles_is_superuser($u($O)), 'Geheimnis fehlt: Besitzerin sieht „ghostnode update ausführen“, bleibt Besitzerin');
$web($R, '10.77.0.130'); t(str_contains(vpn_banner($u($R)), 'ghostnode update') && str_contains(vpn_banner($u($R)), 'ghostnode vpn wand aus') && !roles_is_superuser($u($R)), 'Geheimnis fehlt: RootAdmin über sein Gerät zählt nicht (Pflicht), Hinweis „ghostnode update“ + Konsolen-Ausweg „wand aus“');
$web($O, $PUBLIC); t(!str_contains(vpn_banner($u($O)), 'wand aus'), 'Besitzerin: kein Sperr-Hinweis (sie ist nie ausgesperrt)');
t(str_contains(sv_vpn_card(['permissions' => ['system.manage']] + $u($O)), 'ghostnode update'), 'Karte „GhostVPN“: Weg über nginx fehlt → „ghostnode update“');
$web($M, $PUBLIC); t(vpn_banner($u($M)) === '', 'Hinweis nie für normale Mitglieder');
file_put_contents(VPN_FRONT_FILE, $saveF); vpn_front_secret(true);
$web($R, '10.77.0.130'); t(roles_is_superuser($u($R)) && vpn_banner($u($R)) === '' && str_contains(sv_vpn_card(['permissions' => ['system.manage']] + $u($O)), 'Nachweis eingerichtet'), 'Geheimnis wieder da: RootAdmin über sein Gerät, Karte „Nachweis eingerichtet“');
$web($O, $PUBLIC);
$web($SA, '10.77.0.2'); $rankVpn = roles_rank($u($SA));
$web($SA, $PUBLIC); $rankNo = roles_rank($u($SA));
t($superRole && $rankVpn === (int)$superRole['position'] && $rankNo === roles_admin_position() && $rankNo < $rankVpn, 'SuperAdmin: mit VPN Rang SuperAdmin, ohne VPN Rang Admin');
t(roles_user_why($u($SA), $u($R)) !== '', 'SuperAdmin ohne VPN darf Admins nicht bearbeiten');
set_setting('vpn_modus', 'aus'); t(roles_is_superuser(['id' => $R] + $u($R)) && roles_rank($u($SA)) === $rankVpn, 'Modus „aus“: keine Wand');
set_setting('vpn_modus', 'pflicht');
// Notfall-Zeit läuft ab → Wand wieder an (protokolliert)
$GLOBALS['__vpn_now'] = time(); set_setting('vpn_wand_bis', (string)(time() + 3600));
$web($R, $PUBLIC); t(vpn_mode_effective() === 'hinweis' && roles_is_superuser($u($R)), 'Wand aus bis …: wirkt wie Hinweis');
$a0 = $audits('GhostVPN: Wand automatisch wieder an');
$GLOBALS['__vpn_now'] = time() + 3601;
t(vpn_mode_effective() === 'pflicht' && setting('vpn_wand_bis', '') === '0' && !roles_is_superuser($u($R)) && $audits('GhostVPN: Wand automatisch wieder an') === $a0 + 1, 'nach Ablauf geht die Wand von selbst wieder an (Audit)');
unset($GLOBALS['__vpn_now']);

// ---------- Step-up über GhostVPN ----------
set_setting('vpn_modus', 'hinweis');
$web($SA, '10.77.0.2'); unset($_SESSION['sv_stepup']);
$m = sv_stepup($u($SA), $PW, '');
t(str_contains($m, 'GhostVPN') && ($_SESSION['sv_stepup']['kind'] ?? '') === 'vpn' && sv_stepup_ok($u($SA)) && sv_stepup_ok($u($SA), 'zugaenge') && !sv_stepup_ok($u($SA), 'rootadmin') && !sv_stepup_ok($u($SA), 'superadmin') && !sv_stepup_ok($u($SA), '2fa') && !sv_stepup_ok($u($SA), 'vpn') && !sv_stepup_ok($u($SA), true),
  'Passwort + eigenes Gerät → Step-up (Art „vpn“): gilt im Admin, nicht in den Ausnahmen (2FA-Einstellungen, GhostVPN, RootAdmin/SuperAdmin; true = Ausnahme)');
t(twofa_fresh_ok($u($SA)) && twofa_floor_reason($u($SA)) === '' && !twofa_fresh_ok($u($SA), '2fa') && twofa_floor_reason($u($SA), '2fa') !== '', '#115 fester Boden (twofa_fresh_ok): GhostVPN zählt – außer beim 2FA-Hebel');
t(empty($_SESSION['auth']['factors']) || !in_array('totp', (array)$_SESSION['auth']['factors'], true), 'Login-2FA der Sitzung bleibt unverändert');
$at($PUBLIC); t(!sv_stepup_ok($u($SA)) && !twofa_fresh_ok($u($SA)), 'VPN verlassen → Bestätigung über GhostVPN gilt nicht mehr');
$at('10.77.0.2'); t(sv_stepup_ok($u($SA)), 'zurück über das Gerät → gilt wieder (innerhalb 5 Minuten)');
unset($GLOBALS['__vpn_web']); t(!sv_stepup_ok($u($SA)) && !vpn_counts_as_2fa($u($SA)), 'CLI-Kontext (root/Cron) → GhostVPN zählt nie'); $GLOBALS['__vpn_web'] = 1;
t(!vpn_counts_as_2fa($u($SA) + ['preview' => 1]) && !vpn_counts_as_2fa(['active' => 0] + $u($SA)), '„Ansicht als Rolle“ bzw. inaktives Konto → nie');
unset($_SESSION['sv_stepup']);
t(throws(fn() => sv_stepup($u($SA), 'falsch', '')) && empty($_SESSION['sv_stepup']), 'falsches Passwort über VPN → abgelehnt');
t(throws(fn() => sv_stepup($u($SA), $PW, '', false, '2fa')) && throws(fn() => sv_stepup($u($SA), $PW, '', false, 'vpn')) && throws(fn() => sv_stepup($u($SA), $PW, '', false, true)) && empty($_SESSION['sv_stepup']), 'Ausnahmen (2fa, vpn, true): VPN zählt nicht');
t(throws(fn() => sv_stepup($u($SA), $PW, '000000')) && empty($_SESSION['sv_stepup']), 'über VPN, aber falscher Code eingegeben → Fehlversuch (nie still übergangen)');
$at($PUBLIC); t(throws(fn() => sv_stepup($u($SA), $PW, '')) && empty($_SESSION['sv_stepup']), 'ohne VPN und ohne Code → abgelehnt');
$at('10.77.0.3'); t(throws(fn() => sv_stepup($u($SA), $PW, '')) && empty($_SESSION['sv_stepup']), 'über das Gerät der Besitzerin → abgelehnt (fremder Peer)');
$at($PUBLIC, $spoof); t(throws(fn() => sv_stepup($u($SA), $PW, '')) && empty($_SESSION['sv_stepup']), 'Kopf-Spoofing → abgelehnt');
$at('10.77.0.2'); site_db()->exec('DELETE FROM login_attempts');   // Fehlversuche der Prüfungen oben zurücksetzen (Bremse)
$a2 = $audits('2FA via GhostVPN-Gerät sa-handy ersetzt');
sv_stepup($u($SA), $PW, '', false, 'admingeraete');
t($audits('2FA via GhostVPN-Gerät sa-handy ersetzt') === $a2 + 1, 'Audit: „2FA via GhostVPN-Gerät sa-handy ersetzt“');
$fields = sv_stepup_fields($u($SA), 'admingeraete'); $fieldsMfa = sv_stepup_fields($u($SA), '2fa');
$fieldsRa = sv_stepup_fields($u($SA), 'rootadmin'); $fieldsSa = sv_stepup_fields($u($SA), 'superadmin');
t(str_contains($fields, '🛡 GhostVPN-Gerät ersetzt den 2FA-Code') && !str_contains($fields, 'name="code"') && str_contains($fields, 'name="password"')
  && !str_contains($fieldsMfa, 'GhostVPN-Gerät') && str_contains($fieldsMfa, ' required placeholder="2FA-Code"')
  && !str_contains($fieldsRa . $fieldsSa, 'GhostVPN-Gerät') && str_contains($fieldsRa, ' required placeholder="2FA-Code"') && str_contains($fieldsSa, ' required placeholder="2FA-Code"'),
  'Felder: über VPN Hinweis statt Code-Feld (Passwort bleibt); Ausnahmen (2FA, RootAdmin, SuperAdmin) verlangen den Code');
// Besitzerin 2026-12-19: „RootAdmin/SuperAdmin vergeben/entziehen: 2FA bleibt Pflicht – via Terminal frei“ – GhostVPN ersetzt die 2FA dort nie
auth_start_session($u($SA)); current_user(true); $_SESSION['sv_stepup'] = ['uid' => $SA, 'until' => time() + 300, 'kind' => 'vpn', 'peer' => $P_SA];
t(!admin_roles_ctx()['stepup'], 'SuperAdmin vergeben/entziehen: Bestätigung über GhostVPN reicht NICHT (echte 2FA Pflicht)');
$_SESSION['sv_stepup'] = ['uid' => $SA, 'until' => time() + 300, 'kind' => 'mfa'];
t(admin_roles_ctx()['stepup'], 'SuperAdmin vergeben/entziehen: echte 2FA reicht (auch über VPN)');
$web($R, '10.77.0.130'); auth_start_session($u($R)); current_user(true); $_SESSION['sv_stepup'] = ['uid' => $R, 'until' => time() + 300, 'kind' => 'vpn', 'peer' => $P_R];
t(throws(fn() => sv_su_check('superuser_del', 'irgendwer', $u($R), null), '/Passwort und 2FA/'), 'RootAdmin ernennen/entfernen: GhostVPN ersetzt den Code NICHT');
$_SESSION['sv_stepup'] = ['uid' => $R, 'until' => time() + 300, 'kind' => 'mfa'];
t(!throws(fn() => sv_su_check('superuser_del', 'irgendwer', $u($R), null), '/Passwort und 2FA/'), 'RootAdmin ernennen/entfernen: echte 2FA reicht');
$_SESSION['sv_stepup'] = ['uid' => $R, 'until' => time() + 300, 'kind' => 'vpn', 'peer' => $P_R];
t(throws(fn() => twofa_request($u($R), 'besitzerin mit-2fa')), '2FA-Einstellungen: GhostVPN zählt nicht');
t(!throws(fn() => bk_need_stepup()), 'fester Boden: Cloud-Zugänge – GhostVPN zählt (#115)');
t(!throws(fn() => dst_request_check('mastodon zahlen', null, $u($R)), '/Passwort und 2FA/'), 'fester Boden: Dienste – GhostVPN zählt (#115)');
$floorSrc = (string)file_get_contents(__DIR__ . '/../../inc/admin/admindev_tab.php');
t(str_contains($floorSrc, "if (!sv_stepup_ok(\$me, 'admingeraete')) sv_stepup("), 'Admin-Geräte ausstellen: Passwort + 2FA oder eigenes GhostVPN-Gerät (#115)');
$at('10.77.0.2'); t(!sv_stepup_ok($u($R)), 'Bestätigung über GhostVPN, Anfrage aber über ein fremdes Gerät → gilt nicht');
$at('10.77.0.130');
// 🔞-Räume nach Not-Aus freigeben: NUR die Besitzerin, NUR über ihr eigenes Gerät, dann ohne weitere Abfrage
t(throws(fn() => admin_chat18_post($u($R), ['op' => 'freigeben']), '/nur die Besitzerin/'), '🔞-Freigabe nach Not-Aus: RootAdmin über eigenes Gerät → abgelehnt');
$web($O, $PUBLIC); auth_start_session($u($O)); current_user(true); $_SESSION['sv_stepup'] = ['uid' => $O, 'until' => time() + 300, 'kind' => 'mfa'];
t(throws(fn() => admin_chat18_post($u($O), ['op' => 'freigeben', 'password' => $PW]), '/GhostVPN-Gerät/'), '🔞-Freigabe: Besitzerin ohne VPN → abgelehnt (auch mit Passwort + echter 2FA)');
$at('10.77.0.2'); t(throws(fn() => admin_chat18_post($u($O), ['op' => 'freigeben']), '/GhostVPN-Gerät/'), '🔞-Freigabe: Besitzerin über fremdes Gerät → abgelehnt');
$web($O, '10.77.0.3'); unset($_SESSION['sv_stepup']); $a3 = $audits('2FA via GhostVPN-Gerät owner-handy ersetzt');
t(is_string(admin_chat18_post($u($O), ['op' => 'freigeben'])) && $audits('2FA via GhostVPN-Gerät owner-handy ersetzt') === $a3 + 1 && empty($_SESSION['sv_stepup']),
  '🔞-Freigabe: Besitzerin über ihr eigenes Gerät → ohne weitere Abfrage (Audit)');
$web($R, '10.77.0.130'); auth_start_session($u($R)); current_user(true);
$_SESSION['sv_stepup'] = ['uid' => $R, 'until' => time() + 300, 'kind' => 'mfa'];
t(sv_stepup_ok($u($R), '2fa') && twofa_fresh_ok($u($R), '2fa'), 'echte 2FA (Art „mfa“) gilt überall');
$_SESSION['sv_stepup'] = ['uid' => $R, 'until' => time() + 300];
t(sv_stepup_ok($u($R), true), 'ältere Bestätigung ohne Art = echte 2FA');
$vsrc = (string)file_get_contents(__DIR__ . '/../../inc/modules/ghostvpn.php');
t(substr_count($vsrc, 'function vpn_2fa_peer(') === 1 && array_keys(VPN_2FA_AUSNAHMEN) === ['2fa', 'vpn', 'rootadmin', 'superadmin'], 'EINE Stelle (vpn_2fa_peer), Ausnahmen: 2FA-Einstellungen, GhostVPN, RootAdmin, SuperAdmin');

// ---------- 18+/18++: Passwort + 2FA ODER eigenes GhostVPN-Gerät ----------
$web($O, '10.77.0.3'); auth_start_session($u($O)); current_user(true); unset($_SESSION['sv_stepup']);
t(throws(fn() => adult_stepup_require($u($O), [], '18++'), '/GhostVPN-Gerät erkannt/'), '18+-Step-up über VPN: Passwort bleibt Pflicht');
t(throws(fn() => adult_stepup_require($u($O), ['password' => 'falsch'], '18++')), '18+-Step-up: falsches Passwort → abgelehnt');
adult_stepup_require($u($O), ['password' => $PW], '18++');
t(($_SESSION['sv_stepup']['kind'] ?? '') === 'vpn' && sv_stepup_ok($u($O)), '18+-Step-up: Passwort + eigenes GhostVPN-Gerät genügt');
unset($_SESSION['sv_stepup']); $at($PUBLIC);
t(throws(fn() => adult_stepup_require($u($O), ['password' => $PW], '18++')) && empty($_SESSION['sv_stepup']), '18+-Step-up ohne VPN: Passwort allein reicht nicht');
$at('10.77.0.2'); t(throws(fn() => adult_stepup_require($u($O), ['password' => $PW], '18++')), '18+-Step-up über das Gerät eines anderen Kontos → abgelehnt');
$fresh = (string)file_get_contents(__DIR__ . '/../../inc/modules/age18acc.php');
t(substr_count($fresh, 'function adult_stepup_require') === 1 && str_contains((string)file_get_contents(__DIR__ . '/../../inc/modules/adultpp.php'), 'adult_stepup_require(') && str_contains((string)file_get_contents(__DIR__ . '/../../inc/admin/nexus_tabs.php'), 'adult_stepup_require('),
  'EINE Step-up-Prüfung für alle 18+/18++-Vergaben (keine Parallel-Logik)');

// ---------- Entzug ----------
$web($SA, '10.77.0.2'); auth_start_session($u($SA)); current_user(true); unset($_SESSION['sv_stepup']);
t(throws(fn() => vpn_revoke($u($SA), 'owner-handy'), '/Fremde Geräte/'), 'fremdes Gerät entziehen → nur die Besitzerin');
t(throws(fn() => vpn_revoke($u($SA), 'sa-handy'), '/Passwort und 2FA/'), 'eigenes Gerät entziehen ohne Bestätigung → abgelehnt');
$web($O, '10.77.0.3'); auth_start_session($u($O)); current_user(true); $_SESSION['sv_stepup'] = ['uid' => $O, 'until' => time() + 300, 'kind' => 'vpn', 'peer' => $P_O];
t(throws(fn() => vpn_revoke($u($O), 'sa-handy'), '/echter 2FA/') && vpn_own_peer($u($SA)) === null, 'Gerät eines anderen Kontos entziehen (Besitzerin): Bestätigung über GhostVPN reicht nicht');
$web($SA, '10.77.0.2'); auth_start_session($u($SA)); current_user(true);
$_SESSION['sv_stepup'] = ['uid' => $SA, 'until' => time() + 300, 'kind' => 'vpn', 'peer' => $P_SA];   // #115: eigenes Gerät auch über GhostVPN
$mails = []; $GLOBALS['__vpn_mail'] = function ($to, $s, $txt) use (&$mails) { $mails[] = [$to, $s, $txt]; return true; };
$m = vpn_revoke($u($SA), 'sa-handy');
t(str_contains($m, 'entzogen') && vpn_own_peer($u($SA)) === null && is_file(VPN_SPOOL . '/sa-handy.entzug') && in_array($P_SA, vpn_revoked_pubs(), true), 'Entzug wirkt sofort (Webseite) + Anstoß für den Root-Abgleich');
t(count($mails) === 1 && $mails[0][0] === 'besitzerin@example.test', 'Entzug: Mail an die Besitzerin');

// ---------- Schalter (nur Besitzerin, echte 2FA, Pflicht nur über das eigene Gerät) ----------
set_setting('vpn_modus', 'hinweis');
$web($R, '10.77.0.130'); $_SESSION['sv_stepup'] = ['uid' => $R, 'until' => time() + 300, 'kind' => 'mfa'];
t(throws(fn() => vpn_set_mode($u($R), 'aus'), '/nur die Besitzerin/') && vpn_mode() === 'hinweis', 'Schalter: RootAdmin → abgelehnt');
$web($O, $PUBLIC); auth_start_session($u($O)); current_user(true); unset($_SESSION['sv_stepup']);
t(throws(fn() => vpn_set_mode($u($O), 'aus'), '/echter 2FA/'), 'Schalter: Besitzerin ohne echte 2FA → abgelehnt');
$_SESSION['sv_stepup'] = ['uid' => $O, 'until' => time() + 300, 'kind' => 'mfa'];
t(throws(fn() => vpn_set_mode($u($O), 'pflicht'), '/eigenes GhostVPN-Gerät/') && vpn_mode() === 'hinweis', '„Pflicht“ ohne eigenes Gerät → abgelehnt (niemand sperrt sich aus)');
$at('10.77.0.3');
t(str_contains(vpn_set_mode($u($O), 'pflicht', 12), 'Pflicht') && vpn_mode() === 'pflicht' && vpn_wand_hours() === 12, 'Besitzerin über ihr Gerät + echte 2FA → Pflicht (Notfall-Dauer 12 h)');
t(throws(fn() => vpn_set_mode($u($O), 'pflicht', 999)), 'Notfall-Dauer > 168 h → abgelehnt');
$at($PUBLIC); t(throws(fn() => vpn_set_mode($u($O), 'hinweis'), '/3FA/') && vpn_mode() === 'pflicht', 'Wand senken ohne VPN → nur über den Notfall-Login (3FA)');
$_SESSION['sv_stepup'] = ['uid' => $O, 'until' => time() + 300, 'kind' => 'vpn', 'peer' => $P_O];
$at('10.77.0.3'); t(throws(fn() => vpn_set_mode($u($O), 'hinweis'), '/echter 2FA/') && vpn_mode() === 'pflicht', 'Schalter senken: Bestätigung über GhostVPN reicht nicht');
vpn_console_mode('aus');
t(throws(fn() => vpn_set_mode($u($O), 'hinweis', 48), '/echter 2FA/') && vpn_mode() === 'aus', 'Schalter: Notfall-Dauer verlängern über GhostVPN → echte 2FA');
t(str_contains(vpn_set_mode($u($O), 'hinweis'), 'Hinweis') && vpn_mode() === 'hinweis', '#115 Schutz erhöhen (aus → Hinweis) über das eigene Gerät: GhostVPN reicht');
vpn_console_mode('pflicht');

// ---------- Notfall-Login (3FA) ----------
$mails = [];
$web($R, $PUBLIC); auth_start_session($u($R)); current_user(true);
$code = vpn_notfallcode_new('Test');
t(preg_match('/^[A-Z2-9]{5}(-[A-Z2-9]{5}){3}$/', $code) === 1 && (int)$one('SELECT COUNT(*) FROM vpn_notfall WHERE hash = ?', [hash('sha256', str_replace('-', '', $code))]) === 1
  && (int)$one('SELECT COUNT(*) FROM vpn_notfall WHERE hash = ? OR by_text = ?', [$code, $code]) === 0, 'Notfallcode: 20 Zeichen, nur als SHA-256 gespeichert');
t(count($mails) === 1 && !str_contains($mails[0][2], $code) && !str_contains($mails[0][2], str_replace('-', '', $code)), 'Notfallcode: Mail an die Besitzerin ohne den Code');
$code2 = vpn_notfallcode_new('Test');
t(!vpn_notfallcode_take($code) && vpn_notfallcode_active(), 'neuer Code macht den alten ungültig');
$step = intdiv(time(), 30);
$ok3 = fn(int $s) => ['password' => $PW, 'code' => totp_code($SECRET, $s), 'notfallcode' => $code2];
t(throws(fn() => vpn_notfall_off($u($R), $ok3($step)), '/nur die Besitzerin/'), 'Notfall-Login: RootAdmin → abgelehnt');
$web($O, $PUBLIC); auth_start_session($u($O)); current_user(true); $mails = [];
$f0 = (int)$one('SELECT COUNT(*) FROM vpn_versuche');
t(throws(fn() => vpn_notfall_off($u($O), ['password' => $PW, 'code' => totp_code($SECRET, $step - 1)]), '/Bestätigung fehlgeschlagen/'), 'ohne Notfallcode (nur Passwort + TOTP) → nein');
t(throws(fn() => vpn_notfall_off($u($O), ['password' => 'falsch'] + $ok3($step)), '/Bestätigung fehlgeschlagen/'), 'falsches Passwort → nein');
t(throws(fn() => vpn_notfall_off($u($O), ['code' => '000000'] + $ok3($step)), '/zu viele Fehlversuche/') && vpn_wand_until() === 0, '3. Fehlversuch (falscher TOTP-Code) → Sperre');
t(vpn_notfallcode_active(), 'Fehlversuche verbrauchen den Notfallcode nicht');
t(throws(fn() => vpn_notfall_off($u($O), $ok3($step)), '/Fehlversuche/') && vpn_wand_until() === 0, 'gesperrt: auch mit allen drei richtigen Faktoren nein (1 h)');
t((int)$one('SELECT COUNT(*) FROM vpn_versuche') - $f0 === 3 && count(array_filter($mails, fn($x) => str_contains($x[1], 'gesperrt'))) === 1, 'Versuche gezählt, Sperre per Mail gemeldet');
$GLOBALS['__vpn_now'] = time() + 3601;
t(vpn_rate_state()['locked_until'] === 0, 'nach 1 h wieder frei');
$mails = []; $a1 = $audits('GhostVPN: Wand per Notfall-Login (3FA) aus');
$m = vpn_notfall_off($u($O), $ok3($step));
t(str_contains($m, 'VPN-Wand aus bis') && vpn_wand_until() === $GLOBALS['__vpn_now'] + 12 * 3600 && vpn_mode() === 'pflicht' && vpn_mode_effective() === 'hinweis', 'Passwort + TOTP + Notfallcode → Wand aus (Modus bleibt Pflicht, 12 h)');
t($audits('GhostVPN: Wand per Notfall-Login (3FA) aus') === $a1 + 1 && count($mails) === 1 && str_contains($mails[0][1], 'Notfall'), 'Erfolg: Audit + Mail an die Besitzerin');
set_setting('vpn_wand_bis', '0');
t(throws(fn() => vpn_notfall_off($u($O), $ok3($step + 1)), '/Bestätigung fehlgeschlagen/') && vpn_wand_until() === 0, 'Notfallcode gilt nur einmal');
$web($R, $PUBLIC); t(!roles_is_superuser($u($R)), 'Wand wieder an → RootAdmin ohne VPN wieder normaler Admin');
unset($GLOBALS['__vpn_now']);
$web($O, $PUBLIC);
t(throws(fn() => vpn_wand_on($u($R))) && str_contains(vpn_wand_on($u($O)), 'wieder an'), 'Wand wieder an: nur die Besitzerin');
set_setting('vpn_modus', 'hinweis'); $code3 = vpn_notfallcode_new('Test');
t(throws(fn() => vpn_notfall_off($u($O), ['notfallcode' => $code3] + $ok3($step + 1)), '/nicht auf „Pflicht“/') && vpn_notfallcode_active(), 'Notfall-Login nur bei „Pflicht“ (Code bleibt)');
t(function_exists('vpn_third_factor') && str_contains($src, 'userVerification = required'), 'dritter Faktor an EINER Stelle (vorbereitet für Passkey/YubiKey mit UV)');

// ---------- Konsole ----------
$mails = [];
set_setting('vpn_modus', 'pflicht');
$until = vpn_console_wand_off(5);
t(vpn_wand_until() === $until && $until > time() + 5 * 3600 - 10 && count($mails) === 1 && $audits('GhostVPN: Wand über die Konsole aus') >= 1, 'Konsole: wand aus 5 → ohne Rückfrage, Audit + Mail');
vpn_console_mode('hinweis');
t(vpn_mode() === 'hinweis' && setting('vpn_wand_bis', '') === '0' && count($mails) === 2, 'Konsole: schutz hinweis → Audit + Mail');
t(throws(fn() => vpn_console_mode('kaputt')) && throws(fn() => vpn_console_wand_off(0)) && throws(fn() => vpn_console_wand_off(169)), 'Konsole: ungültige Werte → abgelehnt');
t(vpn_konto_for_peer(user_load($O)['username'])[2] === 'besitzerin' && vpn_konto_for_peer(user_load($R)['username'])[2] === 'rootadmin' && vpn_konto_for_peer('@' . user_load($SA)['username'])[2] === 'superadmin',
  'Konto-Prüfung: Besitzerin / RootAdmin / SuperAdmin');
t(throws(fn() => vpn_konto_for_peer(user_load($M)['username']), '/nur für die Besitzerin/') && throws(fn() => vpn_konto_for_peer(user_load($N2)['username']), '/2FA/') && throws(fn() => vpn_konto_for_peer('gibtsnicht' . $sfx)),
  'Konto-Prüfung: Mitglied, Konto ohne 2FA, unbekannt → abgelehnt');
$cli = shell_exec('php -l ' . escapeshellarg(__DIR__ . '/../../tools/vpn.php') . ' 2>&1');
$cliSrc = (string)file_get_contents(__DIR__ . '/../../tools/vpn.php');
t(str_contains((string)$cli, 'No syntax errors') && str_contains($cliSrc, "PHP_SAPI !== 'cli'"), 'tools/vpn.php: gültig, nur Kommandozeile');

// ---------- Karte ----------
set_setting('vpn_modus', 'pflicht');
$web($O, '10.77.0.3'); auth_start_session($u($O)); current_user(true); $_SESSION['sv_stepup'] = ['uid' => $O, 'until' => time() + 300, 'kind' => 'mfa'];
$h = sv_vpn_card(current_user(true));
t(str_contains($h, '🛡 GhostVPN') && str_contains($h, 'sv_vpn_modus') && str_contains($h, 'owner-handy') && str_contains($h, 'root-pc') && str_contains($h, 'VPN-Wand ausschalten (3FA)') && str_contains($h, 'YubiKey Bio') && str_contains($h, 'sz-m'),
  'Karte (Besitzerin): Schalter, alle Geräte, Notfall-Login, Empfehlung YubiKey Bio/Passkey, Raster sz-m');
t(!preg_match('/PrivateKey|PresharedKey|' . preg_quote($P_O, '/') . '/', $h), 'Karte: keine Schlüssel');
$web($R, '10.77.0.130'); auth_start_session($u($R)); current_user(true); unset($_SESSION['sv_stepup']);
$h = sv_vpn_card(current_user(true));
t(str_contains($h, 'root-pc') && !str_contains($h, 'owner-handy') && !str_contains($h, 'sv_vpn_modus') && !str_contains($h, 'sv_vpn_notfall'), 'Karte (RootAdmin): nur eigene Geräte, kein Schalter, kein Notfall');
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($adm, 'VPN_ADMIN_ACTIONS') && str_contains((string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php'), 'sv_vpn_card(current_user())'), 'Karte im Bereich Server, Aktionen in admin.php (guard_post)');
t(throws(fn() => admin_vpn_post('sv_vpn_modus', ['modus' => 'aus'])) && vpn_mode() === 'pflicht', 'Aktion über die Zentrale als RootAdmin → abgelehnt');

unset($GLOBALS['__vpn_web'], $GLOBALS['__vpn_mail']);
array_map('unlink', glob($tmp . '/spool/*') ?: []);
echo "\n" . ($n - $fails) . "/$n Tests ok ($engine)\n";
exit($fails ? 1 : 0);
