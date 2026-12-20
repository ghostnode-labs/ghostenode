<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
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
t(roles_is_superuser($u($R)) && vpn_wall_blocks($u($R)) && vpn_wall_reason($u($R)) !== '', 'Pflicht ohne VPN: RootAdmin bleibt RootAdmin, aber die Zentrale ist gesperrt (2026-12-19: sperren statt herabstufen)');
$perm = roles_user_permissions($R);
t(str_contains(vpn_banner($u($R)), 'Nur über GhostVPN'), 'Hinweis „nur über GhostVPN“');
$web($R, '10.77.0.130'); t(!vpn_wall_blocks($u($R)) && vpn_banner($u($R)) === '', 'Pflicht über das eigene Gerät: frei');
$web($R, '10.77.0.2'); t(vpn_wall_blocks($u($R)), 'Pflicht über das Gerät eines ANDEREN Kontos → gesperrt');
$web($R, $PUBLIC, '/oauth.php'); t(!vpn_wall_blocks($u($R)), 'oauth.php (Anmeldung bei Diensten, z. B. GhostServers) → Wand gilt nicht');
$web($M, $PUBLIC); t(!vpn_wall_blocks($u($R)), 'Wand gilt nur für die angemeldete Person selbst (andere Konten unberührt)');
unset($GLOBALS['__vpn_web']); $_SESSION['auth']['uid'] = $R; $_SERVER['SCRIPT_NAME'] = '/admin.php';
t(!vpn_wall_blocks($u($R)), 'Konsole/Cron (CLI ohne Web) → Wand gilt nie');
$web($O, $PUBLIC); t(!vpn_wall_blocks($u($O)) && roles_rank($u($O)) === PHP_INT_MAX && vpn_banner($u($O)) === '', 'Besitzerin: nie ausgesperrt (Pflicht, ohne VPN)');
// Nachweis „über nginx“ fehlt am Server (alter Stand): Hinweis „ghostnode update“ für Besitzerin/RootAdmin, normale Anmeldung bleibt, Gerät zählt nicht
$saveF = (string)file_get_contents(VPN_FRONT_FILE); @unlink(VPN_FRONT_FILE); vpn_front_secret(true);
$web($O, $PUBLIC); t(str_contains(vpn_banner($u($O)), 'ghostnode update') && roles_is_superuser($u($O)), 'Geheimnis fehlt: Besitzerin sieht „ghostnode update ausführen“, bleibt Besitzerin');
$web($R, '10.77.0.130'); t(str_contains(vpn_banner($u($R)), 'ghostnode update') && str_contains(vpn_banner($u($R)), 'ghostnode vpn wand aus') && vpn_wall_blocks($u($R)), 'Geheimnis fehlt: RootAdmin über sein Gerät zählt nicht (Pflicht), Hinweis „ghostnode update“ + Konsolen-Ausweg „wand aus“');
$web($O, $PUBLIC); t(!str_contains(vpn_banner($u($O)), 'wand aus'), 'Besitzerin: kein Sperr-Hinweis (sie ist nie ausgesperrt)');
t(str_contains(sv_vpn_card(['permissions' => ['system.manage']] + $u($O)), 'ghostnode update'), 'Karte „GhostVPN“: Weg über nginx fehlt → „ghostnode update“');
$web($M, $PUBLIC); t(vpn_banner($u($M)) === '', 'Hinweis nie für normale Mitglieder');
file_put_contents(VPN_FRONT_FILE, $saveF); vpn_front_secret(true);
$web($R, '10.77.0.130'); t(roles_is_superuser($u($R)) && vpn_banner($u($R)) === '' && str_contains(sv_vpn_card(['permissions' => ['system.manage']] + $u($O)), 'Nachweis eingerichtet'), 'Geheimnis wieder da: RootAdmin über sein Gerät, Karte „Nachweis eingerichtet“');
$web($O, $PUBLIC);
$web($SA, '10.77.0.2'); $rankVpn = roles_rank($u($SA));
$web($SA, $PUBLIC); $rankNo = roles_rank($u($SA));
t($superRole && $rankVpn === (int)$superRole['position'] && $rankNo === $rankVpn && vpn_wall_blocks($u($SA)), 'SuperAdmin: Rang bleibt (nie herabgestuft), ohne VPN ist die Zentrale gesperrt');
set_setting('vpn_modus', 'aus'); t(roles_is_superuser(['id' => $R] + $u($R)) && roles_rank($u($SA)) === $rankVpn, 'Modus „aus“: keine Wand');
set_setting('vpn_modus', 'pflicht');
// Notfall-Zeit läuft ab → Wand wieder an (protokolliert)
$GLOBALS['__vpn_now'] = time(); set_setting('vpn_wand_bis', (string)(time() + 3600));
$web($R, $PUBLIC); t(vpn_mode_effective() === 'hinweis' && roles_is_superuser($u($R)), 'Wand aus bis …: wirkt wie Hinweis');
$a0 = $audits('GhostVPN: Wand automatisch wieder an');
$GLOBALS['__vpn_now'] = time() + 3601;
t(vpn_mode_effective() === 'pflicht' && setting('vpn_wand_bis', '') === '0' && vpn_wall_blocks($u($R)) && $audits('GhostVPN: Wand automatisch wieder an') === $a0 + 1, 'nach Ablauf geht die Wand von selbst wieder an (Audit)');
unset($GLOBALS['__vpn_now']);

// ---------- 2026-12-19: GhostVPN ersetzt die Login-2FA nicht mehr (#115 entfällt) – keine erneute Abfrage, nur 2FA-Anmeldung ----------
set_setting('vpn_modus', 'hinweis');
$web($SA, '10.77.0.2'); auth_start_session($u($SA)); current_user(true); test_2fa_off();
t(!sv_stepup_ok($u($SA)) && !twofa_fresh_ok($u($SA)) && throws(fn() => sv_stepup($u($SA), $PW, ''), '/neu anmelden/') && empty($_SESSION['sv_stepup']),
  'Passwort + eigenes GhostVPN-Gerät ohne 2FA-Anmeldung → gesperrt (kein Ersatz für 2FA)');
$fields = sv_stepup_fields($u($SA), 'admingeraete');
t(!str_contains($fields, 'name="password"') && !str_contains($fields, 'name="code"') && !str_contains($fields, 'GhostVPN-Gerät ersetzt'), 'Felder: kein Passwort-/Code-Feld, kein VPN-Ersatz – nur Hinweis');
test_2fa_session((int)$SA);
t(sv_stepup_ok($u($SA)) && admin_roles_ctx()['stepup'] && sv_stepup_fields($u($SA)) === '', 'mit 2FA-Anmeldung: Zentrale, SuperAdmin-Vergabe ohne erneute Abfrage');
$at($PUBLIC); t(sv_stepup_ok($u($SA)), '… auch ohne VPN (Wand Standard aus)');
$web($R, '10.77.0.130'); auth_start_session($u($R)); current_user(true); test_2fa_off();
t(throws(fn() => sv_su_check('superuser_del', 'irgendwer', $u($R), null), '/neu anmelden/'), 'RootAdmin ernennen/entfernen ohne 2FA-Anmeldung → abgelehnt (auch über das eigene Gerät)');
test_2fa_session((int)($R));
t(!throws(fn() => sv_su_check('superuser_del', 'irgendwer', $u($R), null), '/neu anmelden|Zwei-Faktor/'), 'RootAdmin ernennen/entfernen: 2FA-Anmeldung reicht');
t(!throws(fn() => bk_need_stepup()) && !throws(fn() => dst_request_check('mastodon zahlen', null, $u($R)), '/neu anmelden|Zwei-Faktor/'), 'Cloud-Zugänge und Dienste: 2FA-Anmeldung reicht');
// 🔞-Räume nach Not-Aus freigeben: Besitzerin/RootAdmin mit 2FA-Anmeldung – kein eigenes GhostVPN-Gerät mehr nötig
$web($O, $PUBLIC); auth_start_session($u($O)); current_user(true); test_2fa_off();
t(throws(fn() => admin_chat18_post($u($O), ['op' => 'freigeben']), '/neu anmelden/'), '🔞-Freigabe: Besitzerin ohne 2FA-Anmeldung → abgelehnt (auch über VPN unnötig)');
// ---------- 18+/18++: 2FA-Anmeldung (keine erneute Abfrage, kein VPN-Ersatz) ----------
$web($O, '10.77.0.3'); auth_start_session($u($O)); current_user(true); test_2fa_off();
t(throws(fn() => adult_stepup_require($u($O), ['password' => $PW], '18++'), '/neu anmelden/') && empty($_SESSION['sv_stepup']), '18+-Prüfung: Passwort + eigenes Gerät ohne 2FA-Anmeldung → abgelehnt');
test_2fa_session((int)$O);
t(!throws(fn() => adult_stepup_require($u($O), [], '18++')), '18+-Prüfung: 2FA-Anmeldung der Besitzerin genügt');
$fresh = (string)file_get_contents(__DIR__ . '/../../inc/modules/age18acc.php');
t(substr_count($fresh, 'function adult_stepup_require') === 1 && str_contains((string)file_get_contents(__DIR__ . '/../../inc/modules/adultpp.php'), 'adult_stepup_require(') && str_contains((string)file_get_contents(__DIR__ . '/../../inc/admin/nexus_tabs.php'), 'adult_stepup_require('),
  'EINE Prüfung für alle 18+/18++-Vergaben (keine Parallel-Logik)');

// ---------- Entzug ----------
$web($SA, '10.77.0.2'); auth_start_session($u($SA)); current_user(true); test_2fa_off();
t(throws(fn() => vpn_revoke($u($SA), 'owner-handy'), '/Fremde Geräte/'), 'fremdes Gerät entziehen → nur die Besitzerin');
t(throws(fn() => vpn_revoke($u($SA), 'sa-handy'), '/ohne zweiten Faktor|Zwei-Faktor/'), 'eigenes Gerät entziehen ohne Bestätigung → abgelehnt');
$web($O, '10.77.0.3'); auth_start_session($u($O)); current_user(true); test_2fa_off();
t(throws(fn() => vpn_revoke($u($O), 'sa-handy'), '/neu anmelden/') && vpn_own_peer($u($SA)) === null, 'Gerät eines anderen Kontos entziehen (Besitzerin): ohne 2FA-Anmeldung abgelehnt (auch über VPN)');
$web($SA, '10.77.0.2'); auth_start_session($u($SA)); current_user(true); test_2fa_session((int)$SA);
$mails = []; $GLOBALS['__vpn_mail'] = function ($to, $s, $txt) use (&$mails) { $mails[] = [$to, $s, $txt]; return true; };
$m = vpn_revoke($u($SA), 'sa-handy');
t(str_contains($m, 'entzogen') && vpn_own_peer($u($SA)) === null && is_file(VPN_SPOOL . '/sa-handy.entzug') && in_array($P_SA, vpn_revoked_pubs(), true), 'Entzug wirkt sofort (Webseite) + Anstoß für den Root-Abgleich');
t(count($mails) === 1 && $mails[0][0] === 'besitzerin@example.test', 'Entzug: Mail an die Besitzerin');

// ---------- Schalter (nur Besitzerin, echte 2FA, Pflicht nur über das eigene Gerät) ----------
set_setting('vpn_modus', 'hinweis');
$web($R, '10.77.0.130'); test_2fa_session((int)($R));
t(throws(fn() => vpn_set_mode(['preview' => 1] + $u($R), 'aus'), '/nur die Besitzerin/') && vpn_mode() === 'hinweis', 'Schalter: RootAdmin in „Ansicht als Rolle“ → abgelehnt');
t(str_contains(vpn_set_mode($u($R), 'aus'), 'Aus') || vpn_mode() === 'aus', '👑 Hauptregel 2026-12-19: RootAdmin (2FA-Anmeldung, eigenes Gerät) bedient den Schalter');
vpn_console_mode('hinweis');
$web($O, $PUBLIC); auth_start_session($u($O)); current_user(true); test_2fa_off();
t(throws(fn() => vpn_set_mode($u($O), 'aus'), '/neu anmelden/'), 'Schalter: Besitzerin ohne 2FA-Anmeldung → abgelehnt');
test_2fa_session((int)($O));
t(throws(fn() => vpn_set_mode($u($O), 'pflicht'), '/eigenes GhostVPN-Gerät/') && vpn_mode() === 'hinweis', '„Pflicht“ ohne eigenes Gerät → abgelehnt (niemand sperrt sich aus)');
$at('10.77.0.3');
t(str_contains(vpn_set_mode($u($O), 'pflicht', 12), 'Pflicht') && vpn_mode() === 'pflicht' && vpn_wand_hours() === 12, 'Besitzerin über ihr Gerät + echte 2FA → Pflicht (Notfall-Dauer 12 h)');
t(throws(fn() => vpn_set_mode($u($O), 'pflicht', 999)), 'Notfall-Dauer > 168 h → abgelehnt');
$at($PUBLIC); t(throws(fn() => vpn_set_mode($u($O), 'hinweis'), '/3FA/') && vpn_mode() === 'pflicht', 'Wand senken ohne VPN → nur über den Notfall-Login (3FA)');
test_2fa_off();
$at('10.77.0.3'); t(throws(fn() => vpn_set_mode($u($O), 'hinweis'), '/neu anmelden/') && vpn_mode() === 'pflicht', 'Schalter senken ohne 2FA-Anmeldung (auch über das eigene Gerät) → abgelehnt');
vpn_console_mode('aus');
t(throws(fn() => vpn_set_mode($u($O), 'hinweis', 48), '/neu anmelden/') && vpn_mode() === 'aus', 'Schalter: Notfall-Dauer verlängern ohne 2FA-Anmeldung → abgelehnt');
test_2fa_session((int)$O);
t(str_contains(vpn_set_mode($u($O), 'hinweis'), 'Hinweis') && vpn_mode() === 'hinweis', 'Schutz erhöhen (aus → Hinweis) mit 2FA-Anmeldung');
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
$web($R, $PUBLIC); t(vpn_wall_blocks($u($R)), 'Wand wieder an → RootAdmin ohne VPN: Zentrale wieder gesperrt');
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
$web($O, '10.77.0.3'); auth_start_session($u($O)); current_user(true); test_2fa_session((int)($O));
$h = sv_vpn_card(current_user(true));
t(str_contains($h, '🛡 GhostVPN') && str_contains($h, 'sv_vpn_modus') && str_contains($h, 'owner-handy') && str_contains($h, 'root-pc') && str_contains($h, 'VPN-Wand ausschalten (3FA)') && str_contains($h, 'YubiKey Bio') && str_contains($h, 'sz-m'),
  'Karte (Besitzerin): Schalter, alle Geräte, Notfall-Login, Empfehlung YubiKey Bio/Passkey, Raster sz-m');
t(!preg_match('/PrivateKey|PresharedKey|' . preg_quote($P_O, '/') . '/', $h), 'Karte: keine Schlüssel');
$web($R, '10.77.0.130'); auth_start_session($u($R)); current_user(true); test_2fa_off();
$h = sv_vpn_card(current_user(true));
t(str_contains($h, 'root-pc') && !str_contains($h, 'owner-handy') && !str_contains($h, 'sv_vpn_modus') && !str_contains($h, 'sv_vpn_notfall'), 'Karte (RootAdmin): nur eigene Geräte, kein Schalter, kein Notfall');
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($adm, 'VPN_ADMIN_ACTIONS') && str_contains((string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php'), 'sv_vpn_card(current_user())'), 'Karte im Bereich Server, Aktionen in admin.php (guard_post)');
t(throws(fn() => admin_vpn_post('sv_vpn_modus', ['modus' => 'aus'])) && vpn_mode() === 'pflicht', 'Aktion über die Zentrale als RootAdmin → abgelehnt');

unset($GLOBALS['__vpn_web'], $GLOBALS['__vpn_mail']);
array_map('unlink', glob($tmp . '/spool/*') ?: []);
echo "\n" . ($n - $fails) . "/$n Tests ok ($engine)\n";
exit($fails ? 1 : 0);
