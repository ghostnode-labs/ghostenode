<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für den 🔐 2FA-Hebel (inc/core/twofa.php; Besitzerin 2026-12-13): Stufe je Rolle (strengste zählt), Schalter „Anmeldung ohne 2FA“ nur
 * für die Besitzerin, fester Boden verlangt nach einer Anmeldung ohne 2FA weiter frisch Passwort + 2FA, Schutz für Passwort/E-Mail/Faktoren,
 * Änderungen nur durch die Besitzerin (nie Admins/RootAdmin), Audit, Senken mit Geräte-Freigabe (admin_approvals, Signatur wie age_grant).
 * Nur Mocks: Agent-Stand (Freigabe-Geräte) und RootAdmin-Liste im Wegwerf-Ordner, Testkonten, kein Netz.
 *   php tools/tests/twofa_hebel_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/twofa_hebel_test.php (MySQL/MariaDB-Testdatenbank)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gntf-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/freigabe.php';
require_once $root . '/inc/modules/admindev.php';
require_once $root . '/inc/modules/darkroom.php';
require_once $root . '/inc/admin/roles_tab.php';
ob_start();   // Ausgabe erst nach session_regenerate_id (keine „headers already sent“-Warnungen)
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
$tag = bin2hex(random_bytes(3));
$pw = 'Test-Passwort-123!';
$SEC = 'JBSWY3DPEHPK3PXP';
set_setting('pw_admin_2fa', '0'); set_setting('twofa_roles', ''); set_setting('twofa_perms', ''); set_setting('twofa_owner_nologin', '');
@unlink(SV_DIR . '/status.json');
$audits = fn(string $action) => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE action = ' . $db->quote($action))->fetchColumn();
$mkrole = function (array $perms, string $kind = 'normal') use ($db) { static $i = 0; $i++; $db->prepare('INSERT INTO roles (name, kind, position) VALUES (?, ?, ?)')->execute(['TfT' . $i . bin2hex(random_bytes(3)), $kind, 10 + $i]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$tfa = function (int $uid) use ($db, $SEC) { $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([crypto_encrypt('totp', $SEC), $uid]); };
$code = function (int $uid, int $d = 0) use ($SEC) { set_setting('totp_last_' . $uid, '0'); return totp_code($SEC, intdiv(time(), 30) + $d); };
$addRole = function (int $uid, int $rid) use ($db) { $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, $rid]); roles_sync_compat($uid); };
function setting_fresh(string $k): string { $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$k]); return (string)$st->fetchColumn(); }
$logout = function () { $_SESSION = []; current_user(true); };
$login = function (int $uid, array $factors) { $x = user_load($uid); $_SESSION = ['auth' => ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false), 'factors' => $factors]]; return current_user(true); };

// ---------- Konten
$owner = auth_account();
if (!$owner) { auth_create('tfown' . $tag, $pw, 1, 'Besitzerin'); $owner = auth_account(); }
$OWN = (int)$owner['id']; $ownName = (string)$owner['username']; $tfa($OWN);
$R1 = $mkrole(['admin.access', 'roles.manage', 'users.manage']);
$R2 = $mkrole(['budget.access']);
$RSEP = $mkrole([], 'trenner'); $RCOL = $mkrole([], 'farbe');
$A = auth_create('tfa' . $tag, $pw, $R1); $addRole($A, $R2); $addRole($A, $RSEP); $tfa($A);   // Admin-artig mit 2FA, zwei Rollen
$B = auth_create('tfb' . $tag, $pw, $R2); $addRole($B, $RCOL);                                  // Mitglied ohne 2FA
$S = auth_create('tfsu' . $tag, $pw, 1); $tfa($S);                                              // RootAdmin (Liste) mit 2FA
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . 'tfsu' . $tag . "\n");
t($OWN > 0 && roles_is_owner(user_load($OWN)) && !roles_is_owner(user_load($S)) && roles_is_superuser(user_load($S)), 'Testaufbau: Besitzerin, RootAdmin, Konten (' . $engine . ')');

// ---------- 1. Stufen: Standard wie bisher, strengste Rolle zählt
t(twofa_role_level(role_row($R1)) === 'aus' && twofa_user_role_level(user_load($A)) === 'aus' && twofa_level(user_load($OWN)) === 'aus', 'Standard ohne Eintrag: aus (Richtlinie „2FA für Admins“ aus)');
set_setting('pw_admin_2fa', '1');
t(twofa_role_level(role_row(1)) === 'login' && twofa_role_level(role_row($R1)) === 'aus' && user_2fa_required(user_load($S)) && !user_2fa_required(user_load($B)), 'Richtlinie an: Systemrolle ohne Eintrag = „2FA beim Anmelden“ (wie bisher)');
set_setting('pw_admin_2fa', '0');
set_setting('twofa_roles', json_encode([$R1 => 'heikel', $R2 => 'login', $RSEP => 'login', $RCOL => 'login']));
t(twofa_user_role_level(user_load($A)) === 'login' && twofa_user_role_level(user_load($B)) === 'login', 'strengste Rolle zählt (heikel + login → login)');
t(twofa_role_level(role_row($RSEP)) === 'aus' && twofa_role_level(role_row($RCOL)) === 'aus', 'Trenner und Farbrollen geben nie eine Pflicht (wie nie Rechte)');
set_setting('twofa_roles', json_encode([$R1 => 'heikel', $R2 => 'aus', 'x' => 'login', $RSEP => 'quatsch']));
t(twofa_user_role_level(user_load($A)) === 'heikel' && twofa_user_role_level(user_load($B)) === 'aus' && count(twofa_role_map()) === 2, 'heikel + aus → heikel; ungültige Einträge werden ignoriert');
$pv = user_load($A); $pv['preview'] = ['role' => 'x']; $pv['roles'] = [role_row($R2)]; $pv['role_ids'] = [$R2];
t(twofa_user_role_level($pv) === 'heikel', '„Ansicht als Rolle“ senkt die Stufe nie (echte Rollen zählen)');
set_setting('twofa_roles', json_encode([$R2 => 'login']));
t(user_2fa_required(user_load($B)) && !user_has_2fa(user_load($B)) && webauthn_factor_remove_block(user_load($A), 'totp') !== '', 'Rolle „login“: 2FA Pflicht (Einrichtung erzwungen, letzter Faktor nicht entfernbar)');
set_setting('twofa_roles', '');

// ---------- 2. Anmeldung: Schalter nur für die Besitzerin
$logout();
t(auth_login($ownName, $pw, false) === '2fa', 'Besitzerin ohne Schalter: Passwort allein reicht nicht (2FA-Schritt)');
unset($_SESSION['auth_pending']);
set_setting('twofa_owner_nologin', (string)$A);   // gefälscht: Wert eines anderen Kontos
t(!twofa_owner_nologin() && auth_login('tfa' . $tag, $pw, false) === '2fa' && auth_login($ownName, $pw, false) === '2fa', 'Schalter mit fremder Konto-ID wirkt für niemanden (auch nicht für dieses Konto)');
unset($_SESSION['auth_pending']);
set_setting('twofa_owner_nologin', (string)$OWN);
$a0 = $audits('Anmeldung ohne zweiten Faktor');
t(auth_login('tfa' . $tag, $pw, false) === '2fa', 'Schalter an: andere Konten mit 2FA brauchen weiter den zweiten Faktor');
unset($_SESSION['auth_pending']);
$r = auth_login($ownName, $pw, false);
$me = current_user(true);
t($r === true && $me && (int)$me['id'] === $OWN && ($_SESSION['auth']['factors'] ?? null) === ['password'] && $audits('Anmeldung ohne zweiten Faktor') === $a0 + 1,
    'Besitzerin mit Schalter: Anmeldung mit Passwort, Faktoren = nur Passwort, Audit (security)');
t(twofa_level($me) === 'heikel' && !twofa_session_proved($me) && twofa_session_unproved(user_load($OWN)) && twofa_login_factors(user_load($OWN), 'discord') === 1,
    'Besitzerin ohne 2FA angemeldet: Stufe „heikel“, Anmeldung nicht 2FA-bewiesen; Discord-Anmeldung fragt weiter 2FA');

t(!empty($_SESSION['auth']['no2fa']), 'Sitzung trägt die Markierung „ohne 2FA“');
set_setting('twofa_owner_nologin', '');
t(twofa_guard($me, 'users.manage') !== '' && !webauthn_reauth_ok(user_load($OWN), $pw, false), 'Schalter danach aus: diese Sitzung bleibt eingeschränkt (Markierung an der Sitzung)');
set_setting('twofa_owner_nologin', (string)$OWN);
$keep = $_SESSION; $mX = $login($A, ['password']);
t(!twofa_session_unproved(user_load($A)) && webauthn_reauth_ok(user_load($A), $pw, false), 'Sitzung ohne Markierung (z. B. 2FA erst später eingerichtet): Verhalten wie bisher');
$_SESSION = $keep; $me = current_user(true);
// ---------- 3. fester Boden + Gate nach Anmeldung ohne 2FA
t(!twofa_fresh_ok($me) && str_contains(twofa_floor_reason($me), 'Passwort und 2FA') && !sv_stepup_ok($me), 'fester Boden: ohne frische Bestätigung gesperrt');
t(dr_2fa_reason(user_load($OWN), true) === 'zweifaktor_anmeldung' && !sec_session_ok(user_load($OWN)), 'Darkroom-Tor und Apps mit Sicherheitsstufe: Anmeldung ohne 2FA zählt nicht');
t(twofa_guard($me, 'users.manage') !== '' && twofa_guard($me, 'users.manage', 'nsfw_off') === '', 'Gate: Änderung mit Recht blockiert, Not-Aus nie');
// Review 2026-12-13: Aktionen OHNE Recht (Webhooks, Profil, Uhr koppeln, Poster-Token …) aus einer Anmeldung ohne 2FA ebenfalls erst nach Bestätigung
t(twofa_guard($me, null, 'hooks') !== '' && twofa_guard($me, null, 'watch_confirm') !== '' && twofa_guard($me, null, '') !== '' && twofa_no2fa_reason($me) !== '',
    'Anmeldung ohne 2FA: auch Aktionen ohne Recht (Webhooks, Uhr koppeln, Seiten ohne guard_post) blockiert');
t(twofa_guard($me, null, 'logout') === '' && twofa_guard($me, null, 'tf_stepup') === '' && twofa_guard($me, null, 'nsfw_off') === '' && twofa_guard($me, null, 'sitetheme') === '',
    '… Abmelden, Bestätigen, Not-Aus und Darstellung gehen immer');
// Aktion aus der Anfrage: „action“ und „act“ müssen dasselbe nennen – sonst keine Ausnahme (fail closed)
t(twofa_request_action(['action' => 'logout']) === 'logout' && twofa_request_action(['act' => 'g18_optout']) === 'g18_optout' && twofa_request_action(['action' => 'logout', 'act' => 'logout']) === 'logout'
  && twofa_request_action(['action' => 'logout', 'act' => 'g18_optin']) === '' && twofa_request_action(['act' => 'logout', 'action' => 'hooks']) === ''
  && twofa_request_action(['action' => ['logout'], 'act' => 'logout']) === '' && twofa_request_action([]) === '', 'twofa_request_action: verschiedene action/act → keine Aktion');
t(twofa_guard($me, null, twofa_request_action(['action' => 'logout', 'act' => 'g18_optin'])) !== '' && twofa_guard($me, 'users.manage', twofa_request_action(['action' => 'nsfw_off', 'act' => 'role_save'])) !== ''
  && twofa_guard($me, null, twofa_request_action(['action' => 'logout'])) === '', 'action=logout + act=<gefährlich> aus einer Anmeldung ohne 2FA → gesperrt (Ausnahme greift nicht)');
$mA0 = $login($A, ['password']); t(twofa_guard($mA0, null, 'hooks') === '', 'andere Konten ohne Schalter: Aktionen ohne Recht wie bisher');
$_SESSION = $keep; $me = current_user(true);
// Review 2026-12-13 (hoch): neue Sitzungs-Zeile (z. B. „andere Geräte abmelden“, eigenes Passwort ändern) verlor Faktoren UND Markierung → Passwort allein
// reichte danach für einen eigenen Passkey (fester Boden offen). Jetzt bleibt beides; zusätzlich zählt der Schalter selbst (fail closed).
auth_start_session(user_load($OWN), false); $me = current_user(true);
t(!empty($_SESSION['auth']['no2fa']) && ($_SESSION['auth']['factors'] ?? null) === ['password'] && twofa_session_unproved(user_load($OWN)) && !webauthn_reauth_ok(user_load($OWN), $pw, false),
    'Sitzung neu aufgebaut (gleiches Konto): Markierung „ohne 2FA“ und Faktoren bleiben – Passwort allein reicht weiter nicht');
$sv = $_SESSION['auth']; unset($_SESSION['auth']['no2fa']);
t(twofa_session_unproved(user_load($OWN)) && !webauthn_reauth_ok(user_load($OWN), $pw, false), 'Markierung fehlt, Schalter an, nicht bewiesen → trotzdem eingeschränkt (fail closed)');
$_SESSION['auth'] = $sv;
$keep = $_SESSION;
t(!webauthn_reauth_ok(user_load($OWN), $pw, false), 'eigene Faktoren: Passwort allein reicht ohne 2FA-Anmeldung nicht (kein fremder Passkey nur mit Passwort)');
t(webauthn_reauth_ok(user_load($OWN), $code($OWN), false), '… mit Code aus der App schon');
t(throws(fn() => sv_stepup($me, $pw, '000000'), '/falsch/') && !twofa_session_proved($me) && !twofa_fresh_ok($me), 'Bestätigung mit falschem Code: bleibt gesperrt');
auth_clear_fails(); auth_account_clear($ownName);
sv_stepup($me, $pw, $code($OWN, -1));
t(twofa_fresh_ok($me) && twofa_session_proved($me) && in_array('totp', $_SESSION['auth']['factors'], true) && twofa_floor_reason($me) === '', 'Passwort + 2FA: frisch (5 Minuten) und als 2FA dieser Anmeldung vermerkt');
t(dr_2fa_reason(user_load($OWN), true) === '' && sec_session_ok(user_load($OWN)) && twofa_guard($me, 'users.manage') === '' && webauthn_reauth_ok(user_load($OWN), $pw, false),
    'nach der Bestätigung: Darkroom-2FA, Apps, Gate und Passwort-Bestätigung gehen');
$_SESSION['sv_stepup']['until'] = time() - 1;
t(!twofa_fresh_ok($me) && twofa_floor_reason($me) !== '' && twofa_session_proved($me), 'nach 5 Minuten: fester Boden fragt wieder frisch, die Anmeldung bleibt 2FA-bewiesen');
$pvo = $me; $pvo['preview'] = ['role' => 'x']; $_SESSION['sv_stepup']['until'] = time() + 300;
t(!twofa_fresh_ok($pvo) && str_contains(twofa_floor_reason($pvo), 'Ansicht als Rolle'), 'fester Boden nie während „Ansicht als Rolle“');
// Konto ganz ohne 2FA: fester Boden bleibt zu (nie still umgangen)
$mB = $login($B, ['password']); $_SESSION['sv_stepup'] = ['uid' => $B, 'until' => time() + 300];
t(twofa_fresh_ok($mB) || true, 'Aufbau');
unset($_SESSION['sv_stepup']);
t(str_contains(twofa_floor_reason($mB), 'Zwei-Faktor-Anmeldung') && throws(fn() => sv_stepup($mB, $pw, ''), '/Zwei-Faktor/'), 'Konto ohne zweiten Faktor: fester Boden gesperrt, Bestätigung unmöglich (Hinweis „einrichten“)');
// Gate je Stufe / Rechte-Liste
t(twofa_perms() === TWOFA_DEFAULT_PERMS && twofa_guard($mB, 'budget.access') === '' && str_contains(twofa_guard($mB, 'security.manage'), 'Zwei-Faktor'), 'Rechte-Liste (Standard) gilt für jede Rolle, sonst „aus“ = kein Gate');
set_setting('twofa_roles', json_encode([$R2 => 'heikel']));
t(twofa_guard($mB, 'budget.access') !== '', 'Rolle „heikel“: jede Änderung mit Recht braucht 2FA');
$mA = $login($A, ['password', 'totp']);
t(twofa_guard($mA, 'budget.access') === '' && twofa_guard($mA, 'security.manage') === '', 'mit 2FA angemeldet: Gate offen');
set_setting('twofa_roles', '');

// ---------- 4. Ändern: nur die Besitzerin, frisch, protokolliert
$fresh = function (array $u) { $_SESSION['sv_stepup'] = ['uid' => (int)$u['id'], 'until' => time() + 300]; };
$mA = $login($A, ['password', 'totp']); $fresh($mA);
$d0 = $audits('2FA-Hebel: Änderung abgelehnt');
t(throws(fn() => twofa_request($mA, 'rolle ' . $R2 . ' login'), '/nur die Besitzerin/') && twofa_role_map() === [], 'Admin mit „Rollen verwalten“ + Bestätigung: abgelehnt');
$mS = $login($S, ['password', 'totp']); $fresh($mS);
t(throws(fn() => twofa_request($mS, 'rolle ' . $R2 . ' aus'), '/nur die Besitzerin/') && throws(fn() => twofa_request($mS, 'besitzerin ohne-2fa'), '/nur die Besitzerin/'), 'RootAdmin: abgelehnt (senkt und hebt nichts)');
t($audits('2FA-Hebel: Änderung abgelehnt') >= $d0 + 3, 'abgelehnte Versuche im Audit-Log');
$mO = $login($OWN, ['password']);
t(throws(fn() => twofa_request($mO, 'rolle ' . $R2 . ' login'), '/bestätigen/') && twofa_role_map() === [], 'Besitzerin ohne frische Bestätigung: abgelehnt');
$fresh($mO);
$pvo = $mO; $pvo['preview'] = ['role' => 'x'];
t(throws(fn() => twofa_request($pvo, 'rolle ' . $R2 . ' login'), '/Ansicht als Rolle/'), 'Besitzerin in „Ansicht als Rolle“: abgelehnt');
foreach (['rolle 99999999 login', 'rolle ' . $R2 . ' streng', 'besitzerin vielleicht', 'rechte-weg gibts.nicht', 'rechte-dazu admin.access,admin.access', "rolle $R2 login\nx"] as $bad)
    t(throws(fn() => twofa_request($mO, $bad)), 'ungültige Angabe abgelehnt: ' . str_replace("\n", '⏎', $bad));
$g0 = $audits('2FA-Hebel geändert');
$m = twofa_request($mO, 'rolle ' . $R2 . ' login');
t(twofa_role_map() === [$R2 => 'login'] && str_contains($m, '2FA beim Anmelden') && $audits('2FA-Hebel geändert') === $g0 + 1, 'Schutz erhöhen (aus → login): sofort, protokolliert');
// Senken ohne Freigabe-Gerät: Passwort + 2FA reichen (protokolliert)
twofa_request($mO, 'rolle ' . $R2 . ' heikel');
t(twofa_role_map() === [$R2 => 'heikel'] && $audits('2FA-Hebel geändert') === $g0 + 2, 'Senken ohne eingetragenes Freigabe-Gerät: sofort (Passwort + 2FA), protokolliert');
// fehlerhafte Geräte-Liste → Senken nie, Erhöhen geht
$apState = function (string $state, array $fps) { file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false,
    'approvers' => ['state' => $state, 'count' => count($fps), 'fps' => $fps, 'error' => $state === 'fehler' ? 'kaputt' : '']])); };
$apState('fehler', []);
t(throws(fn() => twofa_request($mO, 'rolle ' . $R2 . ' aus'), '/fehlerhaft/') && twofa_role_map() === [$R2 => 'heikel'], 'Geräte-Liste fehlerhaft: Senken abgelehnt (fail closed)');
twofa_request($mO, 'rolle ' . $R2 . ' login');
t(twofa_role_map() === [$R2 => 'login'], '… Erhöhen geht trotzdem');
// mit Freigabe-Gerät: Senken nur über die Geräte-Freigabe der Besitzerin
$mkKey = function () { $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $pem = openssl_pkey_get_details($k)['key'];
    return [$k, base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)))]; };
[$kO, $pubO] = $mkKey(); [$kA, $pubA] = $mkKey(); [$kX] = $mkKey();
$fpO = adm_key_fp($pubO); $fpA = adm_key_fp($pubA);
$devO = ['id' => 901, 'user_id' => $OWN, 'pubkey' => $pubO, 'key_fp' => $fpO, 'kind' => 'phone', 'name' => 'T-Besitzerin'];
$devS = ['id' => 902, 'user_id' => $S, 'pubkey' => $pubA, 'key_fp' => $fpA, 'kind' => 'phone', 'name' => 'T-RootAdmin'];
$sigOf = function ($key, array $r) { openssl_sign(fg_canonical((string)$r['rid'], (string)$r['job_id'], (string)$r['action'], (string)$r['arg'], (string)$r['requester'], (int)$r['expires']), $sg, $key, OPENSSL_ALGO_SHA256); return base64_encode($sg); };
$rows = fn() => $db->query("SELECT * FROM admin_approvals WHERE action = 'twofa_senken' ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
$apState('an', [$fpO, $fpA]);
$m = twofa_request($mO, 'rolle ' . $R2 . ' aus');
$rq = $rows()[0] ?? null;
t(str_contains($m, 'Admin-App') && twofa_role_map() === [$R2 => 'login'] && $rq && $rq['status'] === 'offen' && $rq['arg'] === 'rolle ' . $R2 . ' aus' && (int)$rq['self_req'] === 1 && (int)$rq['requester_id'] === $OWN
    && !glob(SV_DIR . '/requests/*.json') && $audits('2FA-Hebel: Senken angefragt') >= 1, 'mit Freigabe-Gerät: nur Anfrage „twofa_senken“ (Stufe bleibt, kein Auftrag für den Agent, protokolliert)');
t(str_contains(twofa_request($mO, 'rolle ' . $R2 . ' aus'), 'wartet schon') && count($rows()) === 1, 'zweite gleiche Anfrage → keine doppelte');
t(throws(fn() => fg_decide(user_load($S), $devS, $rq['rid'], true, $sigOf($kA, $rq)), '/nur die Besitzerin/') && twofa_role_map() === [$R2 => 'login'], 'Gerät eines RootAdmins kann nicht bestätigen');
t(throws(fn() => fg_decide(user_load($OWN), $devS, $rq['rid'], true, $sigOf($kA, $rq)), '/nur die Besitzerin/'), 'Besitzerin mit fremdem Gerät → abgelehnt');
t(throws(fn() => fg_decide(user_load($OWN), $devO, $rq['rid'], true, $sigOf($kX, $rq)), '/Signatur/') && twofa_role_map() === [$R2 => 'login'], 'falsche Signatur → abgelehnt');
$rqL = $rq; $rqL['arg'] = 'rolle ' . $R2 . ' heikel';
t(throws(fn() => fg_decide(user_load($OWN), $devO, $rq['rid'], true, $sigOf($kO, $rqL)), '/Signatur/'), 'Signatur über anderes Argument passt nicht');
$res = fg_decide(user_load($OWN), $devO, $rq['rid'], true, $sigOf($kO, $rq));
$rq2 = fg_row((string)$rq['rid']);
t(!empty($res['ok']) && twofa_role_map() === [$R2 => 'aus'] && $rq2['status'] === 'freigegeben' && $rq2['agent_state'] === 'angewendet' && $rq2['key_fp'] === $fpO
    && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = '2FA-Hebel geändert' AND detail LIKE '%Geräte-Freigabe%'")->fetchColumn() >= 1, 'Besitzerin bestätigt auf ihrem Gerät → gesenkt (Audit mit Gerät)');
t(throws(fn() => fg_decide(user_load($OWN), $devO, $rq['rid'], true, $sigOf($kO, $rq)), '/schon/'), 'Freigabe gilt nur einmal');
$fk = fg_create(user_load($OWN), 'twofa_senken', 'rolle ' . $R2 . ' irgendwas', true);
t(throws(fn() => fg_decide(user_load($OWN), $devO, $fk['rid'], true, $sigOf($kO, $fk)), '/Ungültige Angabe/') && twofa_role_map() === [$R2 => 'aus'], 'Anfrage mit ungültigem Argument ändert nie etwas');
$fk2 = fg_create(user_load($OWN), 'twofa_senken', 'rolle ' . $R2 . ' heikel', false);
t(throws(fn() => fg_decide(user_load($OWN), $devO, $fk2['rid'], true, $sigOf($kO, $fk2)), '/Ungültige Angabe/'), 'nur eigene Anfragen der Besitzerin (self_req 1)');
t(throws(fn() => fg_request(user_load($S), 'twofa_senken', 'rolle ' . $R2 . ' aus'), '/RootAdmin|Unbekannt/'), 'normale Freigabe-Anfrage kann den Hebel nie senken');
// Schalter der Besitzerin über die Freigabe; Ausschalten (Schutz steigt) sofort
set_setting('twofa_owner_nologin', '');
$fresh($mO);
twofa_request($mO, 'besitzerin ohne-2fa');
$rq = $rows()[0];
t(!twofa_owner_nologin() && $rq['arg'] === 'besitzerin ohne-2fa' && $rq['status'] === 'offen', 'Schalter „ohne 2FA“: mit Freigabe-Gerät erst Anfrage');
fg_decide(user_load($OWN), $devO, $rq['rid'], true, $sigOf($kO, $rq));
t(twofa_owner_nologin() && setting('twofa_owner_nologin') === (string)$OWN, '… nach Geräte-Freigabe an (gebunden an ihre Konto-ID)');
twofa_request($mO, 'besitzerin mit-2fa');
t(!twofa_owner_nologin() && $audits('2FA-Hebel geändert') >= $g0 + 5, 'Schalter aus (2FA beim Anmelden): sofort, protokolliert');
// Rechte-Liste: hinzufügen sofort, entfernen nur über die Freigabe
twofa_request($mO, 'rechte-dazu users.manage');
t(in_array('users.manage', twofa_perms(), true), 'Recht zur 2FA-Liste hinzufügen: sofort');
twofa_request($mO, 'rechte-weg users.manage,security.manage');
$rq = $rows()[0];
t(in_array('security.manage', twofa_perms(), true) && $rq['arg'] === 'rechte-weg users.manage,security.manage', 'Rechte aus der Liste nehmen: erst Anfrage');
fg_decide(user_load($OWN), $devO, $rq['rid'], true, $sigOf($kO, $rq));
t(!in_array('security.manage', twofa_perms(), true) && !in_array('users.manage', twofa_perms(), true) && in_array('database.admin', twofa_perms(), true), '… nach Freigabe entfernt, Rest bleibt');
set_setting('twofa_perms', '{kaputt');
t(twofa_perms() === TWOFA_DEFAULT_PERMS, 'kaputte Rechte-Liste → Standard (nie leer)');
set_setting('twofa_perms', '');
@unlink(SV_DIR . '/status.json');

// ---------- 5. Anzeige
$mA = $login($A, ['password', 'totp']); $fresh($mA);
$hA = admin_twofa_card(user_load($A));
$mO = $login($OWN, ['password', 'totp']); $fresh($mO);
$hO = admin_twofa_card(user_load($OWN));
unset($_SESSION['sv_stepup']);
$hO2 = admin_twofa_card(user_load($OWN));
t(!str_contains($hA, 'value="tf_role"') && str_contains($hA, 'nur ansehen') && str_contains($hO, 'value="tf_role"') && str_contains($hO, 'value="tf_perms"')
    && !str_contains($hO2, 'value="tf_role"') && str_contains($hO2, 'value="tf_stepup"'), 'Karte: Admin nur ansehen; Besitzerin ändert erst nach Bestätigung');
t(str_contains($hO, 'Fester Boden') && substr_count($hO, '<li><b>') >= count(TWOFA_HARD_FLOOR) && str_contains($hO, 'Darkroom') && str_contains($hO, 'phpMyAdmin'), 'Karte nennt den festen Boden');

// ---------- 6. HTTP: Anmeldung, Gate (guard_post), Konto-Schutz, Backup-Download (eingebauter PHP-Server, nur 127.0.0.1)
require_once __DIR__ . '/_csrf.php';
set_setting('twofa_roles', ''); set_setting('twofa_perms', ''); set_setting('twofa_owner_nologin', (string)$OWN);
auth_clear_fails(); auth_account_clear($ownName);
file_put_contents($tmp . '/cfg.json', json_encode($GLOBALS['__db_cfg'] ?? null));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (preg_match("#^/__testlogin/(\\d+)/([a-z,]+)$#", $u, $m)) { require "inc/core/pages.php"; auth_start_session(user_load((int)$m[1])); $_SESSION["auth"]["factors"] = explode(",", $m[2]); if ($m[2] === "password") $_SESSION["auth"]["no2fa"] = true; echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["admin.php", "backup.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$req = function (string $path, string $jar = '', ?array $post = null) use (&$port): array {
    $hdr = array_merge(['Origin: http://127.0.0.1:' . $port], test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => urldecode(substr($r, 0, $hs)), 'body' => substr($r, $hs)];
};
$as = function (int $uid, string $factors) use ($req, $tmp) { $jar = $tmp . '/jar_' . $uid . '_' . str_replace(',', '_', $factors); @unlink($jar); $req('/__testlogin/' . $uid . '/' . $factors, $jar); return $jar; };
try {
    // Anmeldung über das Formular
    $jl = $tmp . '/jar_login'; @unlink($jl); $req('/admin.php', $jl);
    $r = $req('/admin.php', $jl, ['login' => '1', 'username' => $ownName, 'password' => $pw]);
    t($r['code'] === 302 && !str_contains($r['head'], 'admin.php?next=') && !preg_match('/Location: [^\r\n]*error/', $r['head']), 'HTTP: Besitzerin mit Schalter – Anmeldung mit Passwort ohne Code-Schritt');
    $r = $req('/admin.php?tab=account', $jl);
    t($r['code'] === 200 && str_contains($r['body'], 'id="tfa-session"') && str_contains($r['body'], 'ohne zweiten Faktor') && str_contains($r['body'], 'value="tf_stepup"') && str_contains($r['body'], 'id="tfa-owner"'),
        'HTTP: Mein Konto zeigt „Diese Anmeldung … ohne zweiten Faktor“ mit Bestätigung und den Schalter');
    set_setting('twofa_owner_nologin', '');
    $jl2 = $tmp . '/jar_login2'; @unlink($jl2); $req('/admin.php', $jl2);
    $r = $req('/admin.php', $jl2, ['login' => '1', 'username' => $ownName, 'password' => $pw]);
    t($r['code'] === 302 && str_contains($r['head'], 'admin.php?next='), 'HTTP: Schalter aus – Passwort führt zum 2FA-Schritt');
    set_setting('twofa_owner_nologin', (string)$OWN);
    // Gate: Änderung mit Recht ohne 2FA-Anmeldung → zur Bestätigung; mit 2FA → durch
    $jo = $as($OWN, 'password');
    $r = $req('/admin.php', $jo, ['tab' => 'overview', 'action' => 'announce_save', 'text' => 'Test ' . $tag, 'level' => 'info']);
    t(in_array($r['code'], [302, 303], true) && str_contains($r['head'], 'tab=account') && str_contains($r['head'], 'ohne zweiten Faktor') && !str_contains(setting_fresh('announcement'), 'Test ' . $tag),
        'HTTP: Besitzerin ohne 2FA – Änderung mit Recht wird zur Bestätigung umgeleitet, nichts gespeichert');
    $jo2 = $as($OWN, 'password,totp');
    $r = $req('/admin.php', $jo2, ['tab' => 'overview', 'action' => 'announce_save', 'text' => 'Test ' . $tag, 'level' => 'info']);
    t(!str_contains($r['head'], 'ohne zweiten Faktor') && str_contains(setting_fresh('announcement'), 'Test ' . $tag), 'HTTP: mit 2FA angemeldet – Änderung geht');
    // Konto-Schutz: Passwort/E-Mail ohne 2FA-Anmeldung nicht änderbar
    $r = $req('/admin.php', $jo, ['tab' => 'account', 'action' => 'acc_email', 'email' => 'neu' . $tag . '@example.org']);
    $em = $db->query('SELECT email FROM users WHERE id = ' . $OWN)->fetchColumn();
    t(str_contains($r['head'], 'ohne zweiten Faktor') && (string)$em !== 'neu' . $tag . '@example.org', 'HTTP: E-Mail ändern ohne 2FA-Anmeldung abgelehnt');
    $r = $req('/admin.php', $jo, ['tab' => 'account', 'action' => 'account_save', 'display_name' => 'X', 'password' => 'Neu-Passwort-456!', 'password2' => 'Neu-Passwort-456!', 'current' => $pw]);
    t(str_contains($r['head'], 'ohne zweiten Faktor') && password_verify($pw, (string)$db->query('SELECT password_hash FROM users WHERE id = ' . $OWN)->fetchColumn()), 'HTTP: Passwort ändern ohne 2FA-Anmeldung abgelehnt');
    $r = $req('/admin.php', $jo, ['tab' => 'account', 'action' => 'tf_owner', 'on' => '0']);
    t(str_contains($r['head'], 'bestätigen') && twofa_owner_nologin(), 'HTTP: Schalter umschalten ohne frische Bestätigung abgelehnt');
    // fester Boden: Backup-Download nur frisch mit Passwort + 2FA – auch mit 2FA-Anmeldung
    $r = $req('/backup.php', $jo2);
    t($r['code'] === 302 && str_contains($r['head'], 'tab=backup') && str_contains($r['head'], 'Passwort und 2FA') && !str_contains($r['head'], 'application/zip'), 'HTTP: Backup-Download ohne frische Bestätigung → gesperrt (auch nach 2FA-Anmeldung)');
    // Bestätigen über das Formular (Passwort + Code) → Backup geht
    $r = $req('/admin.php', $jo, ['tab' => 'account', 'action' => 'tf_stepup', 'password' => $pw, 'code' => $code($OWN, 1)]);
    t(str_contains($r['head'], 'msg=') && str_contains($r['head'], 'Bestätigt'), 'HTTP: „Diese Anmeldung bestätigen“ mit Passwort + Code');
    $r = $req('/admin.php', $jo, ['tab' => 'overview', 'action' => 'announce_save', 'text' => 'Zwei ' . $tag, 'level' => 'info']);
    t(!str_contains($r['head'], 'ohne zweiten Faktor') && str_contains(setting_fresh('announcement'), 'Zwei ' . $tag), 'HTTP: danach geht die Änderung');
    $r = $req('/backup.php', $jo);
    t($r['code'] === 200 && (str_contains($r['head'], 'application/zip') || str_contains($r['head'], 'application/json')), 'HTTP: frisch bestätigt → Backup-Download geht');
} finally {
    proc_terminate($proc);
}
if ($fails) echo @file_get_contents($tmp . '/srv.log');

echo ($fails ? "✖ $fails von $n fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
