<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🛡 #115 „Generell wo 2FA im Admin ist, soll via VPN übersprungen werden“ (Besitzerin 2026-12-18) – EINE Stelle vpn_2fa_peer() in
 * inc/modules/ghostvpn.php, verwendet von sv_stepup/sv_stepup_ok/sv_stepup_fields (inc/admin/server_tab.php) und twofa_fresh_ok/twofa_floor_reason
 * (inc/core/twofa.php). Eigener Peer → Code übersprungen (Passwort bleibt); fremder/entzogener Peer, fremde IP, CLI, Kopf-Spoofing → nie;
 * Ausnahmen 2FA-Einstellungen + GhostVPN senken + RootAdmin/SuperAdmin vergeben/entziehen (Besitzerin 2026-12-19) → echte 2FA; 🔞-Räume nach Not-Aus nur die Besitzerin über ihr Gerät; Audit. Nur Attrappen.
 *   php tools/tests/vpn2fa_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/vpn2fa_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnv2f-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
define('VPN_JSON_TRUST_TEST', 1);
define('VPN_SPOOL', $tmp . '/spool');
define('VPN_FRONT_FILE', $tmp . '/front.key');   // Nachweis „über nginx“ (Attrappe wie vom Root-Script)
$FRONT = bin2hex(random_bytes(32)); file_put_contents(VPN_FRONT_FILE, $FRONT . "\n");
$PUBLIC = '203.0.113.88';
$_SERVER['REMOTE_ADDR'] = $PUBLIC;
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/roles_tab.php';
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
set_setting('discord_nsfw_off', ''); set_setting('vpn_modus', 'hinweis');

// ---------- Konten + Peers ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('v2fown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $O]);
$R = auth_create('v2froot' . $sfx, $PW, 1, 'RootAdmin');
$R2 = auth_create('v2fzwei' . $sfx, $PW, 1, 'RootAdmin 2');
foreach ([$O, $R, $R2] as $id) totp_enable($id, $SECRET);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($O)['username'] . "\n" . user_load($R)['username'] . "\n" . user_load($R2)['username'] . "\n");
$pub = fn(string $c) => substr(base64_encode(str_repeat($c, 32)), 0, 42) . 'A=';
$P_R = $pub('r'); $P_R2 = $pub('s'); $P_O = $pub('o'); $P_X = $pub('x');
file_put_contents(VPN_JSON, json_encode(['v' => 1, 'installed' => true, 'time' => time(), 'port' => 51820, 'endpoint' => 'site.test:51820', 'peers' => [
    ['name' => 'root-pc', 'konto_id' => $R, 'konto' => 'r', 'ip4' => '10.77.0.20', 'ip6' => '', 'profil' => 'split', 'pub' => $P_R, 'created' => time(), 'handshake' => time()],
    ['name' => 'zwei-pc', 'konto_id' => $R2, 'konto' => 'r2', 'ip4' => '10.77.0.21', 'ip6' => '', 'profil' => 'split', 'pub' => $P_R2, 'created' => time(), 'handshake' => time()],
    ['name' => 'owner-pc', 'konto_id' => $O, 'konto' => 'o', 'ip4' => '10.77.0.22', 'ip6' => '', 'profil' => 'split', 'pub' => $P_O, 'created' => time(), 'handshake' => time()],
    ['name' => 'alt-pc', 'konto_id' => $R, 'konto' => 'r', 'ip4' => '10.77.0.23', 'ip6' => '', 'profil' => 'split', 'pub' => $P_X, 'created' => time(), 'handshake' => 0],
]]));
vpn_state(true);
$db->prepare('INSERT INTO vpn_entzug (pub, name, konto_id, by_uid, ts) VALUES (?, ?, ?, ?, ?)')->execute([$P_X, 'alt-pc', $R, $O, time()]);   // entzogen
$GLOBALS['__vpn_nomemo'] = 1;
$u = fn(int $id) => user_load($id);
$web = function (int $uid, string $ip) use ($FRONT) { $GLOBALS['__vpn_web'] = 1; $_SESSION['auth']['uid'] = $uid; foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $k) unset($_SERVER[$k]); $_SERVER['REMOTE_ADDR'] = $ip;
    $_SERVER['HTTP_X_REAL_IP'] = $ip; $_SERVER['HTTP_X_GN_FRONT'] = $FRONT; };   // wie hinter nginx (X-Real-IP + Nachweis X-GN-Front)
$reset = function () { unset($_SESSION['sv_stepup']); site_db()->exec('DELETE FROM login_attempts'); };

// ---------- EINE Stelle ----------
$web($R, '10.77.0.20');
t(vpn_counts_as_2fa($u($R)) && vpn_2fa_peer($u($R))['name'] === 'root-pc', 'eigener aktiver Peer → zählt als zweiter Faktor (' . $engine . ')');
t(!vpn_counts_as_2fa($u($R), '2fa') && !vpn_counts_as_2fa($u($R), 'vpn') && !vpn_counts_as_2fa($u($R), true), 'Ausnahmen (2FA-Einstellungen, GhostVPN; true) → nie');
$web($R, '10.77.0.21'); t(!vpn_counts_as_2fa($u($R)), 'fremder Peer (anderes Konto) → nie');
$web($R, '10.77.0.23'); t(!vpn_counts_as_2fa($u($R)), 'widerrufener Peer → nie');
$web($R, '10.77.0.99'); t(!vpn_counts_as_2fa($u($R)), 'IP im VPN-Bereich ohne Peer → nie');
$web($R, $PUBLIC); t(!vpn_counts_as_2fa($u($R)), 'IP außerhalb des Bereichs → nie');
$web($R, $PUBLIC); $_SERVER['HTTP_X_FORWARDED_FOR'] = '10.77.0.20'; t(!vpn_counts_as_2fa($u($R)), 'X-Forwarded-For mit VPN-Adresse → nie (nur REMOTE_ADDR)');
$web($R, '10.77.0.20'); $_SERVER['HTTP_X_REAL_IP'] = '198.51.100.1'; t(!vpn_counts_as_2fa($u($R)), 'abweichender X-Real-IP → nie');
$web($R, '10.77.0.20'); unset($_SERVER['HTTP_X_GN_FRONT']); t(!vpn_counts_as_2fa($u($R)) && !sv_stepup_ok($u($R)), 'Apache direkt (ohne Nachweis X-GN-Front von nginx), X-Forwarded-For/X-Real-IP passend gesetzt → nie');
$web($R, '10.77.0.20'); $_SERVER['HTTP_X_GN_FRONT'] = str_repeat('f', 64); t(!vpn_counts_as_2fa($u($R)), 'falscher Nachweis → nie');
$web($R, '10.77.0.20'); unset($GLOBALS['__vpn_web']); t(!vpn_counts_as_2fa($u($R)), 'CLI-Kontext → nie');

// ---------- Step-up: eigener Peer überspringt den Code, Passwort bleibt ----------
$web($R, '10.77.0.20'); auth_start_session($u($R)); current_user(true); $reset();
$a0 = $audits('2FA via GhostVPN-Gerät root-pc ersetzt');
t(throws(fn() => sv_stepup($u($R), '', '')) && empty($_SESSION['sv_stepup']), 'über VPN ohne Passwort → abgelehnt (Passwort bleibt Pflicht)');
$m = sv_stepup($u($R), $PW, '');
t(str_contains($m, 'GhostVPN') && ($_SESSION['sv_stepup']['kind'] ?? '') === 'vpn' && sv_stepup_ok($u($R)) && twofa_fresh_ok($u($R)), 'eigener Peer + Passwort → übersprungen (Zentrale + fester Boden)');
t($audits('2FA via GhostVPN-Gerät root-pc ersetzt') === $a0 + 1, 'Audit „2FA via GhostVPN-Gerät root-pc ersetzt“');
t(!sv_stepup_ok($u($R), '2fa') && !twofa_fresh_ok($u($R), '2fa') && !sv_stepup_ok($u($R), 'vpn'), 'Bestätigung über VPN gilt nicht für die Ausnahmen');
$web($R, '10.77.0.21'); t(!sv_stepup_ok($u($R)) && !twofa_fresh_ok($u($R)), 'gleiche Sitzung, Anfrage über fremden Peer → gilt nicht mehr');
$web($R, '10.77.0.20');
$f = sv_stepup_fields($u($R));
t(str_contains($f, '🛡 GhostVPN-Gerät ersetzt den 2FA-Code') && !str_contains($f, 'name="code"') && str_contains($f, 'name="password"'), 'Formular: Hinweis statt Code-Feld, Passwort bleibt');
$f2 = sv_stepup_fields($u($R), '2fa');
t(!str_contains($f2, 'ersetzt den 2FA-Code') && str_contains($f2, 'name="code"'), 'Formular in den Ausnahmen: Code-Feld');
$reset(); $web($R, '10.77.0.21');
t(throws(fn() => sv_stepup($u($R), $PW, '')) && empty($_SESSION['sv_stepup']), 'Step-up über fremden Peer → abgelehnt');
$reset(); $web($R, '10.77.0.23');
t(throws(fn() => sv_stepup($u($R), $PW, '')) && empty($_SESSION['sv_stepup']), 'Step-up über widerrufenen Peer → abgelehnt');
// Review #115: Widerruf NACH der Bestätigung, IPv4-gemappte Adressen, „Ansicht als Rolle“, inaktives Konto
$reset(); $web($R, '10.77.0.20'); sv_stepup($u($R), $PW, ''); t(sv_stepup_ok($u($R)), '(Bestätigung über eigenes Gerät, Testaufbau)');
$web($R, '::ffff:10.77.0.20'); t(sv_stepup_ok($u($R)) && vpn_counts_as_2fa($u($R)), 'IPv4-gemappte Adresse des eigenen Peers → zählt (gleiches Gerät)');
$web($R, '::ffff:10.77.0.21'); t(!sv_stepup_ok($u($R)) && !vpn_counts_as_2fa($u($R)), 'IPv4-gemappte Adresse eines fremden Peers → nie');
$web($R, '10.77.0.20');
t(!vpn_counts_as_2fa(['preview' => 1] + $u($R)) && !sv_stepup_ok(['preview' => 1] + $u($R)), '„Ansicht als Rolle“ → nie');
t(!vpn_counts_as_2fa(['active' => 0] + $u($R)), 'inaktives Konto → nie');
$db->prepare('INSERT INTO vpn_entzug (pub, name, konto_id, by_uid, ts) VALUES (?, ?, ?, ?, ?)')->execute([$P_R, 'root-pc', $R, $O, time()]);
t(!sv_stepup_ok($u($R)) && !twofa_fresh_ok($u($R)), 'Peer nach der Bestätigung entzogen → Bestätigung sofort ungültig');
$db->prepare('DELETE FROM vpn_entzug WHERE pub = ?')->execute([$P_R]);
t(sv_stepup_ok($u($R)), '(Entzug zurückgenommen → wieder gültig: die Prüfung läuft je Anfrage, Testaufbau)');
$reset(); $web($R, '10.77.0.20');
t(throws(fn() => sv_stepup($u($R), $PW, '', false, '2fa')) && throws(fn() => sv_stepup($u($R), $PW, '', false, 'vpn')) && empty($_SESSION['sv_stepup']), 'Ausnahmen: Passwort + VPN reicht nicht (echte 2FA)');

// ---------- Ausnahme (a): 2FA-Einstellungen ----------
$reset(); $web($O, '10.77.0.22'); auth_start_session($u($O)); current_user(true);
sv_stepup($u($O), $PW, '');
t(($_SESSION['sv_stepup']['kind'] ?? '') === 'vpn' && throws(fn() => twofa_request($u($O), 'besitzerin mit-2fa'), '/2FA/'), '(a) 2FA-Hebel (Besitzerin über VPN) → echte 2FA nötig');
$card = admin_twofa_card($u($O));
t(str_contains($card, 'gesperrt – erst bestätigen') && str_contains($card, 'name="code"'), '(a) Karte „2FA-Hebel“: Bestätigung über VPN zählt nicht als „bestätigt“ (Code-Feld bleibt)');
t(str_contains($adm = (string)file_get_contents(__DIR__ . '/../../admin.php'), "\$tf_fresh = twofa_fresh_ok(\$me, '2fa');"), '(a) „Mein Konto → Zwei-Faktor“: Frische nur mit echter 2FA');
$_SESSION['sv_stepup'] = ['uid' => $O, 'until' => time() + 300, 'kind' => 'mfa'];
t(!throws(fn() => twofa_request($u($O), 'besitzerin mit-2fa')), '(a) 2FA-Hebel mit echter 2FA → geht');
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($adm, "\$tf_scope = in_array((string)(\$_POST['tf_scope'] ?? ''), ['backup', 'pma'], true) ? (string)\$_POST['tf_scope'] : '2fa';"), '(a) „Diese Anmeldung mit 2FA bestätigen“ bleibt echte 2FA (nur Backup/phpMyAdmin über VPN)');

// ---------- Ausnahme (b): GhostVPN senken / fremde Peers ----------
$_SESSION['sv_stepup'] = ['uid' => $O, 'until' => time() + 300, 'kind' => 'vpn', 'peer' => $P_O];
set_setting('vpn_modus', 'hinweis');
t(throws(fn() => vpn_set_mode($u($O), 'aus'), '/echter 2FA/') && vpn_mode() === 'hinweis', '(b) Modus herunterstufen über VPN → echte 2FA nötig');
t(throws(fn() => vpn_revoke($u($O), 'zwei-pc'), '/echter 2FA/') && vpn_peers_of($R2) !== [], '(b) Peer eines anderen Kontos entziehen über VPN → echte 2FA nötig');
// Prüfung E6 (Opus): vpn_peers_of / vpn_revoked_pubs fail closed
t(vpn_counts_as_2fa($u($O)) && count(vpn_peers_of($R)) === 1 && vpn_peers_of($R)[0]['name'] === 'root-pc' && vpn_peers_of(0) === [], 'vpn_peers_of: nur eigene, nicht entzogene Geräte (Konto-ID)');
$db->exec('ALTER TABLE vpn_entzug RENAME TO vpn_entzug_weg');
t(vpn_peers_of($R) === [] && vpn_peers_of($O) === [] && throws(fn() => vpn_revoked_pubs(), '/nicht lesbar/'), 'Entzugsliste nicht lesbar → kein Gerät zählt, Root-Abgleich bekommt Fehler statt „nichts entzogen“');
t(!vpn_counts_as_2fa($u($O)), 'Entzugsliste nicht lesbar → GhostVPN ersetzt keine 2FA (eigenes Gerät der Besitzerin)');
$db->exec('ALTER TABLE vpn_entzug_weg RENAME TO vpn_entzug');
t(vpn_counts_as_2fa($u($O)) && vpn_peers_of($R) !== [] && vpn_revoked_pubs() === [$P_X], 'Entzugsliste wieder lesbar → wie vorher');
$keepJ = (string)file_get_contents(VPN_JSON);
file_put_contents(VPN_JSON, '{kaputt'); vpn_state(true); t(vpn_peers_of($R) === [], 'vpn.json kaputt → []');
file_put_contents(VPN_JSON, json_encode(['installed' => false] + json_decode($keepJ, true))); vpn_state(true); t(vpn_peers_of($R) === [], 'GhostVPN abgebaut (installed = false) → []');
file_put_contents(VPN_JSON, $keepJ); vpn_state(true);
t(str_contains(vpn_set_mode($u($O), 'pflicht'), 'Pflicht') && vpn_mode() === 'pflicht', '(b) Schutz erhöhen über das eigene Gerät → geht');
set_setting('vpn_modus', 'hinweis');

// ---------- überspringbar: früher „echte 2FA“-Stellen ----------
$reset(); $web($R, '10.77.0.20'); auth_start_session($u($R)); current_user(true); sv_stepup($u($R), $PW, '');
t(twofa_floor_reason($u($R), 'pma') === '' && twofa_floor_reason($u($R), 'backup') === '', 'fester Boden phpMyAdmin/Backups: GhostVPN ersetzt den Code');

// ---------- Ausnahme (c): RootAdmin/SuperAdmin vergeben/entziehen – Besitzerin 2026-12-19: „2FA bleibt Pflicht – via Terminal frei“ ----------
t(vpn_2fa_excepted('rootadmin') && vpn_2fa_excepted('superadmin') && !vpn_counts_as_2fa($u($R), 'rootadmin') && !vpn_counts_as_2fa($u($R), 'superadmin'), '(c) rootadmin/superadmin stehen in VPN_2FA_AUSNAHMEN');
t(throws(fn() => sv_su_check('superuser_del', 'gibtsnicht', $u($R), null), '/GhostVPN ersetzt die 2FA hier nicht/'), '(c) RootAdmin entfernen: allgemeine Bestätigung über VPN reicht nicht');
$web($O, '10.77.0.22'); auth_start_session($u($O)); current_user(true); $reset(); sv_stepup($u($O), $PW, '');
t(($_SESSION['sv_stepup']['kind'] ?? '') === 'vpn' && sv_stepup_ok($u($O)) && !admin_roles_ctx()['stepup'], '(c) SuperAdmin (Besitzerin über eigenes VPN): allgemeine Bestätigung zählt nicht');
$reset();
t(throws(fn() => sv_stepup($u($O), $PW, '', false, 'superadmin'), '/GhostVPN ersetzt die 2FA hier nicht/') && empty($_SESSION['sv_stepup']), '(c) SuperAdmin: Passwort + eigenes VPN ohne Code → abgelehnt (klare Meldung)');
$reset();
t(throws(fn() => sv_stepup($u($O), $PW, '', false, 'rootadmin'), '/GhostVPN ersetzt die 2FA hier nicht/') && empty($_SESSION['sv_stepup']), '(c) RootAdmin: Passwort + eigenes VPN ohne Code → abgelehnt');
$ff = sv_stepup_fields($u($O), 'superadmin'); $fr = sv_stepup_fields($u($O), 'rootadmin');
t(!str_contains($ff . $fr, 'GhostVPN-Gerät ersetzt') && str_contains($ff, 'name="code"') && str_contains($fr, 'name="code"'), '(c) Formulare RootAdmin/SuperAdmin über VPN: Code-Feld, kein VPN-Hinweis');
$reset(); $step = intdiv(time(), 30);
$m = sv_stepup($u($O), $PW, totp_code($SECRET, $step), false, 'superadmin');
t(($_SESSION['sv_stepup']['kind'] ?? '') === 'mfa' && admin_roles_ctx()['stepup'] && sv_stepup_ok($u($O), 'rootadmin'), '(c) echte 2FA (Code) über VPN → SuperAdmin/RootAdmin freigeschaltet');
$web($R, '10.77.0.20'); auth_start_session($u($R)); current_user(true); $reset();
sv_stepup($u($R), $PW, totp_code($SECRET, $step + 1), false, 'rootadmin');
t(($_SESSION['sv_stepup']['kind'] ?? '') === 'mfa' && !throws(fn() => sv_su_check('superuser_del', 'gibtsnicht', $u($R), null), '/Passwort und 2FA/'), '(c) RootAdmin entfernen mit echter 2FA → Bestätigung genügt');
$reset(); $web($R, $PUBLIC); set_setting('totp_last_' . $R, '0'); sv_stepup($u($R), $PW, totp_code($SECRET, $step - 1), false, 'rootadmin');
t(!throws(fn() => sv_su_check('superuser_del', 'gibtsnicht', $u($R), null), '/Passwort und 2FA/'), '(c) ohne VPN mit echter 2FA → genügt (unverändert)');
$reset();

// ---------- 🔞-Räume nach Not-Aus freigeben ----------
require_once __DIR__ . '/../../inc/modules/chat18.php'; ch18_schema();
ch18_lock_set('Test', $u($O));
$reset(); $web($R, '10.77.0.20'); auth_start_session($u($R)); current_user(true); sv_stepup($u($R), $PW, '');
t(throws(fn() => admin_chat18_post($u($R), ['op' => 'freigeben']), '/nur die Besitzerin/') && ch18_locked(), 'RootAdmin über eigenes VPN → nicht erlaubt');
$reset(); $web($O, $PUBLIC); auth_start_session($u($O)); current_user(true); $_SESSION['sv_stepup'] = ['uid' => $O, 'until' => time() + 300, 'kind' => 'mfa'];
t(throws(fn() => admin_chat18_post($u($O), ['op' => 'freigeben', 'password' => $PW]), '/GhostVPN-Gerät/') && ch18_locked(), 'Besitzerin ohne VPN (auch mit echter 2FA) → nicht erlaubt');
$web($O, '10.77.0.20'); t(throws(fn() => admin_chat18_post($u($O), ['op' => 'freigeben']), '/GhostVPN-Gerät/') && ch18_locked(), 'Besitzerin über fremdes Gerät → nicht erlaubt');
set_setting('discord_nsfw_off', '1'); $web($O, '10.77.0.22');
t(throws(fn() => admin_chat18_post($u($O), ['op' => 'freigeben']), '/Not-Aus/') && ch18_locked(), 'Not-Aus noch an → nicht erlaubt (auch über ihr Gerät)');
set_setting('discord_nsfw_off', '');
$reset(); $a1 = $audits('2FA via GhostVPN-Gerät owner-pc ersetzt');
$m = admin_chat18_post($u($O), ['op' => 'freigeben']);
t(str_contains($m, 'aufgehoben') && !ch18_locked() && empty($_SESSION['sv_stepup']) && $audits('2FA via GhostVPN-Gerät owner-pc ersetzt') === $a1 + 1, 'Besitzerin über ihr eigenes Gerät → frei ohne weitere Abfrage (Audit)');

unset($GLOBALS['__vpn_web'], $GLOBALS['__vpn_nomemo']);
echo "\n" . ($n - $fails) . "/$n Tests ok ($engine)\n";
exit($fails ? 1 : 0);
