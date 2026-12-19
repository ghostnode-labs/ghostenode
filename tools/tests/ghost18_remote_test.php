<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 Ghost18 E5 Fernsteuerung im Browser (inc/modules/ghost18remote.php, g18api.php act=r_*, g18live.php, g18.php?s=remote).
 * Tor + Einwilligung, Live-Anmeldung (kurzlebig, an Konto + Sitzung gebunden), Freigaben (Paar/Vertrauensliste, beidseitig Verified 18+ und
 * Opt-in, Sperren), Schlüssel-Prüfung, Widerruf von beiden Seiten (geht immer), Not-Aus, Ablauf, Opt-out, Export/Löschen, Seite + CSP,
 * App-Weg (nxp_toy_*) hinter dem Tor, Browser-Teil (node tools/tests/g18_remote_test.js). Nur Attrappen.
 *   php tools/tests/ghost18_remote_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/ghost18_remote_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gng18r-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true); mkdir($tmp . '/spool', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
define('VPN_JSON_TRUST_TEST', 1);
define('VPN_SPOOL', $tmp . '/spool');
define('VPN_FRONT_FILE', $tmp . '/front.key'); file_put_contents(VPN_FRONT_FILE, bin2hex(random_bytes(32)) . "\n");
$_SERVER['REMOTE_ADDR'] = '203.0.113.52';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/ghost18.php';
require_once $root . '/inc/modules/nexuscomm.php';
require_once $root . '/inc/modules/adult.php';
require_once $root . '/inc/modules/toybox.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
$GLOBALS['__vpn_nomemo'] = 1;
$GLOBALS['__g18r_live_log'] = [];
foreach (['g18_remote_grant', 'g18_remote_tok', 'g18_vault', 'g18_consent', 'g18_optin'] as $tb) $db->exec('DELETE FROM ' . $tb);

t(SITE_SCHEMA_VERSION >= 24 && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 24 && in_array('g18_remote_grant', db_tables($db), true) && in_array('g18_remote_tok', db_tables($db), true), 'Migration 24: g18_remote_grant, g18_remote_tok (' . $engine . ')');

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $TOTP = 'JBSWY3DPEHPK3PXP';   // nur Testwerte
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('g18rown' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $owner]);
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['G18R' . $tag]); $R = (int)$db->lastInsertId();
roles_set_perms(user_load($owner), $R, [G18_PERM]);
$mkv = function (int $uid) use ($tag) {
    $va = 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")
        ->execute([$va, 'VR' . $uid, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
    return $va;
};
$totp = fn(int $uid) => $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $uid]);
$A = auth_create('g18ra' . $tag, $PW, $R, 'Anna'); $vaA = $mkv($A); $totp($A);    // empfängt
$B = auth_create('g18rb' . $tag, $PW, $R, 'Ben');  $vaB = $mkv($B); $totp($B);    // steuert
$C = auth_create('g18rc' . $tag, $PW, $R, 'Cleo'); $vaC = $mkv($C); $totp($C);    // dritte Person
$N = auth_create('g18rn' . $tag, $PW, $R, 'Nora'); $totp($N);                     // kein Verified 18+
$mkv($owner); $totp($owner);
$as = function (int $uid) { $_SESSION['auth'] = ['uid' => $uid, 'factors' => ['totp'], 'sid' => 'sid' . $uid]; return user_load($uid); };
foreach ([$A, $B, $C, $N] as $u) { $db->prepare('DELETE FROM user_sessions WHERE id = ?')->execute(['sid' . $u]); $db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute(['sid' . $u, $u, '203.0.113.52', 'test']); }
$noInline = fn(string $h) => !preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $h) && !preg_match('/\son[a-z]+\s*=/i', $h);
$pub = function (): string {   // öffentlicher P-256-Schlüssel wie aus dem Browser (65 Byte unkomprimiert, Base64url)
    $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $d = openssl_pkey_get_details($k);
    $raw = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
};
$live = function () { $l = $GLOBALS['__g18r_live_log']; $GLOBALS['__g18r_live_log'] = []; return $l; };
$has = fn(array $log, int $uid, string $ev) => in_array([g18r_box($uid), $ev], $log, true);

// ---------- Tor + Einwilligung ----------
$uA = $as($A);
t(throws(fn() => g18r_token_issue($uA), '/aus|einschalten/i') && throws(fn() => g18r_state($uA)), 'ohne Opt-in: keine Live-Anmeldung, keine Liste');
g18_optin_set($uA, true, true);
t(throws(fn() => g18r_token_issue($uA), '/Einwilligung/') && throws(fn() => g18r_grant_create($uA, ['partner' => $vaB, 'basis' => 'paar', 'cap' => '30'])), 'ohne Einwilligung „Fernsteuerung“: nichts');
g18_consent_set($uA, 'remote', true);
$uN = $as($N);
t(throws(fn() => g18r_token_issue($uN), '/Verified 18\+/'), 'ohne Verified 18+: keine Live-Anmeldung');

// ---------- Live-Anmeldung ----------
$uA = $as($A);
$tk = g18r_token_issue($uA);
t(preg_match('/^[0-9a-f]{64}$/', $tk['token']) === 1 && $tk['ttl'] <= 300 && $tk['box'] === g18r_box($A) && $tk['live'] === 'wss://site.test/live/ws', 'Live-Anmeldung: 64 Hex, ≤ 5 min, eigene Kennung, Adresse der eigenen Domain');
$row = $db->query("SELECT * FROM g18_remote_tok WHERE user_id = $A")->fetch(PDO::FETCH_ASSOC);
t($row && $row['hash'] === hash('sha256', $tk['token']) && !str_contains(json_encode($row), $tk['token']) && $row['sid'] === hash('sha256', 'sid' . $A), 'gespeichert nur als Hash, an die Sitzung gebunden');
[$c, $j] = g18r_token_who($tk['token']);
t($c === 200 && $j['box'] === g18r_box($A) && $j['recv'] === true && $j['to'] === [] && array_keys($j) === ['box', 'recv', 'to'], 'Live-Prüfung: nur Kennung, Empfang, Ziele – keine Namen/IDs');
t(g18r_token_who('x')[0] === 401 && g18r_token_who(str_repeat('0', 64))[0] === 401, 'unbekannte Anmeldung → 401');
t(g18r_box($A) !== tb_hash($vaA) && g18r_box($A) !== g18r_box($B), 'Kennung: eigener Namensraum (nie gleich der App-Kennung)');
$db->prepare('DELETE FROM user_sessions WHERE id = ?')->execute(['sid' . $A]);
t(g18r_token_who($tk['token'])[0] === 401, 'Sitzung beendet (Abmelden) → Live-Anmeldung ungültig');
$db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute(['sid' . $A, $A, '203.0.113.52', 'test']);
$GLOBALS['__g18_now'] = time() + 301;
t(g18r_token_who($tk['token'])[0] === 401, 'nach 5 min abgelaufen');
unset($GLOBALS['__g18_now']);
set_setting('discord_nsfw_off', '1');
t(g18r_token_who($tk['token'])[0] === 403 && throws(fn() => g18r_token_issue($uA)), 'Not-Aus → Live-Prüfung 403, keine neue Anmeldung');
$uO = $as($owner); g18_optin_set($uO, true, true); g18_consent_set($uO, 'remote', true);
t(g18_gate($uO) === '' && throws(fn() => g18r_token_issue($uO), '/Not-Aus/'), 'Not-Aus gilt auch für die Besitzerin (Fernsteuerung)');
set_setting('discord_nsfw_off', '');
set_setting('maintenance', '1'); t(g18r_token_who($tk['token'])[0] === 403, 'Wartung → 403'); set_setting('maintenance', '0');

// ---------- Freigaben anlegen ----------
$uA = $as($A);
$mk = fn(array $in) => g18r_grant_create($uA, $in + ['basis' => 'paar', 'cap' => '30', 'minutes' => '60']);
t(throws(fn() => $mk(['partner' => 'usr_00000000-1111-2222-3333-444444444444']), '/nicht gefunden/'), 'unbekannte Person');
t(throws(fn() => $mk(['partner' => $vaA]), '/selbst/'), 'nicht sich selbst');
$neutral = '/kann gerade nicht freigegeben werden/';
t(throws(fn() => $mk(['partner' => $vaB, 'basis' => 'vertrauen', 'trust_ok' => '1']), $neutral), 'Gegenüber ohne Opt-in → neutrale Ablehnung');
$uB = $as($B); g18_optin_set($uB, true, true); $uA = $as($A);
$vaN = $mkv($N); nx_db()->prepare("UPDATE nexus_accounts SET age_status = '', age_src = '' WHERE vrc_id = ?")->execute([$vaN]);
t(throws(fn() => $mk(['partner' => $vaN, 'basis' => 'vertrauen', 'trust_ok' => '1']), $neutral), 'Gegenüber ohne Verified 18+ → gleiche neutrale Ablehnung');
// Prüfung E5: keine andere Meldung, die verrät, dass die Gegenseite das Tor besteht (Paar / fehlende Bestätigung kommen VOR der Konto-Prüfung)
$msg = function (callable $f) { try { $f(); } catch (Throwable $e) { return $e->getMessage(); } return ''; };
t($msg(fn() => $mk(['partner' => $vaN])) === $msg(fn() => $mk(['partner' => $vaB])) && str_contains($msg(fn() => $mk(['partner' => $vaN])), 'Paar-Profil'), 'kein Ausforschen: „Paar“ ohne Paar-Profil – gleiche Meldung mit und ohne Verified 18+ der Gegenseite');
t($msg(fn() => $mk(['partner' => $vaN, 'basis' => 'vertrauen'])) === $msg(fn() => $mk(['partner' => $vaB, 'basis' => 'vertrauen'])), 'kein Ausforschen: fehlende Bestätigung – gleiche Meldung mit und ohne Verified 18+ der Gegenseite');
t(throws(fn() => $mk(['partner' => $vaB]), '/Paar-Profil/'), 'Grund „Paar“ ohne bestätigtes Paar-Profil → abgelehnt');
t(throws(fn() => $mk(['partner' => $vaB, 'basis' => 'vertrauen']), '/Vertrauensliste/'), 'Grund „Vertrauensliste“ nur mit bewusster Bestätigung');
foreach ([['cap' => '0'], ['cap' => '101'], ['cap' => 'x'], ['minutes' => '3'], ['minutes' => '50000'], ['basis' => 'egal']] as $bad)
    t(throws(fn() => $mk($bad + ['partner' => $vaB, 'basis' => 'vertrauen', 'trust_ok' => '1'])), 'abgelehnt: ' . json_encode($bad));
ad_schema();
nx_db()->prepare("DELETE FROM adult_couples WHERE a = ? OR b = ?")->execute([$vaA, $vaA]);
nx_db()->prepare("INSERT INTO adult_couples (a, b, name, bio, looking, status, created, updated) VALUES (?, ?, 'P', '', '', 'pending', ?, ?)")->execute([$vaA, $vaB, time(), time()]);
t(throws(fn() => $mk(['partner' => $vaB]), '/Paar-Profil/'), 'Paar-Profil nur „pending“ → kein Paar');
nx_db()->prepare("UPDATE adult_couples SET status = 'active' WHERE a = ? AND b = ?")->execute([$vaA, $vaB]);
$live();
$g1 = $mk(['partner' => $vaB, 'cap' => '40'])['id'];
$gr = g18r_row($g1);
t($gr && $gr['status'] === 'offen' && (int)$gr['cap'] === 40 && (int)$gr['owner'] === $A && (int)$gr['partner'] === $B && $gr['pub'] === '' && (int)$gr['expires'] > time(), 'Freigabe (Paar) angelegt: offen, 40 %, Ablauf');
t($has($live(), $B, 'refresh'), 'Live-Dienst: Gegenüber prüft neu');
t(throws(fn() => $mk(['partner' => $vaB]), '/schon eine offene/'), 'eine offene Freigabe je Person');
$gid = gid_pub_of($C);
$uC = $as($C); g18_optin_set($uC, true, true); $uA = $as($A);
$g2 = $mk(['partner' => strtoupper($gid), 'basis' => 'vertrauen', 'trust_ok' => '1', 'minutes' => '0'])['id'];
t(g18r_row($g2)['basis'] === 'vertrauen' && (int)g18r_row($g2)['expires'] === 0, 'Freigabe über GhostID (Vertrauensliste, bis zum Widerruf)');

// ---------- Annehmen (Schlüssel) ----------
$uB = $as($B);
t(throws(fn() => g18r_grant_accept($uB, $g1, $pub()), '/Einwilligung/'), 'Annehmen nur mit eigener Einwilligung „Fernsteuerung“');
g18_consent_set($uB, 'remote', true);
foreach (['', 'abc', str_repeat('A', 87), rtrim(strtr(base64_encode("\x04" . str_repeat("\x01", 64)), '+/', '-_'), '='), rtrim(strtr(base64_encode("\x02" . random_bytes(64)), '+/', '-_'), '=')] as $bad)
    t(throws(fn() => g18r_grant_accept($uB, $g1, $bad), '/Schlüssel ungültig/'), 'ungültiger öffentlicher Schlüssel abgelehnt (' . strlen($bad) . ' Zeichen)');
$uC = $as($C); g18_consent_set($uC, 'remote', true);
t(throws(fn() => g18r_grant_accept($uC, $g1, $pub()), '/nicht gefunden/'), 'fremde Freigabe kann niemand anderes annehmen');
$uB = $as($B); $P1 = $pub(); $live();
$acc = g18r_grant_accept($uB, $g1, $P1);
$gr = g18r_row($g1);
t($gr['status'] === 'aktiv' && $gr['pub'] === $P1 && $acc['kid'] === substr(hash('sha256', base64_decode(strtr($P1, '-_', '+/') . '=')), 0, 16) && $gr['kid'] === $acc['kid'], 'angenommen: aktiv, öffentlicher Schlüssel + Fingerabdruck');
t($has($live(), $A, 'refresh'), 'Live-Dienst: Empfängerin lädt neu');
$sA = g18r_state($as($A));
$m = $sA['mine'][array_search($g1, array_column($sA['mine'], 'id'))];
t($m['pub'] === $P1 && $m['from'] === g18r_box($B) && $m['ready'] === true && $m['name'] === 'Ben' && !isset($m['to']), 'Empfängerin: Schlüssel + Kennung der steuernden Person, bereit');
$sB = g18r_state($as($B));
t(count($sB['ctl']) === 1 && $sB['ctl'][0]['to'] === g18r_box($A) && !isset($sB['ctl'][0]['pub']) && $sB['mine'] === [], 'Steuernder: nur Ziel-Kennung, kein fremder Schlüssel');
$tB = g18r_token_issue($as($B));
t(g18r_token_who($tB['token'])[1]['to'] === [g18r_box($A)], 'Live-Prüfung: Steuernder darf an die Empfängerin senden');
$P2 = $pub(); $live();
g18r_grant_accept($as($B), $g1, $P2);
$l = $live();
t(g18r_row($g1)['pub'] === $P2 && $has($l, $A, 'stop'), 'Schlüssel tauschen (neues Gerät): Empfängerin stoppt und lädt neu');

// ---------- Bedingungen fallen weg ----------
nx_db()->prepare("UPDATE adult_couples SET status = 'pending' WHERE a = ? AND b = ?")->execute([$vaA, $vaB]);
t(g18r_token_who($tB['token'])[1]['to'] === [] && g18r_state($as($A))['mine'][array_search($g1, array_column(g18r_state($as($A))['mine'], 'id'))]['ready'] === false, 'Paar-Profil nicht mehr bestätigt → nicht steuerbar (jede Prüfung neu)');
nx_db()->prepare("UPDATE adult_couples SET status = 'active' WHERE a = ? AND b = ?")->execute([$vaA, $vaB]);
nx_db()->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute([$vaA, $vaB, time()]);
t(g18r_token_who($tB['token'])[1]['to'] === [] && g18r_blocked($B, $A), 'blockiert (auch in Gegenrichtung) → nicht steuerbar');
t(throws(fn() => g18r_grant_create($as($A), ['partner' => $vaB, 'basis' => 'vertrauen', 'trust_ok' => '1', 'cap' => '30']), '/schon eine offene|kann gerade nicht/'), 'blockiert → keine neue Freigabe');
nx_db()->prepare('DELETE FROM chat_blocks WHERE owner = ?')->execute([$vaA]);
$uA = $as($A); g18_consent_set($uA, 'remote', false);
t(g18r_token_who($tB['token'])[1]['to'] === [], 'Einwilligung der Empfängerin weg → nicht steuerbar');
t(g18r_row($g1)['status'] === 'beendet' && g18r_row($g2)['status'] === 'beendet' && $has($live(), $A, 'stop'), 'Widerruf der Einwilligung beendet alle Freigaben + Stopp');
g18_consent_set($uA, 'remote', true);
t(g18r_token_who($tk['token'])[0] === 401, 'alte Live-Anmeldungen nach Widerruf gelöscht');

// ---------- Beenden (geht immer), Ablauf ----------
$uA = $as($A);
$g3 = g18r_grant_create($uA, ['partner' => $vaB, 'basis' => 'paar', 'cap' => '50', 'minutes' => '30'])['id'];
g18r_grant_accept($as($B), $g3, $pub());
set_setting('discord_nsfw_off', '1'); $live();
$e = g18r_grant_end($as($B), $g3);
t($e['status'] === 'beendet' && g18r_row($g3)['status'] === 'beendet' && (int)g18r_row($g3)['ended_by'] === $B && $has($live(), $A, 'stop'), 'Steuernder beendet – geht auch bei Not-Aus; Empfängerin stoppt');
set_setting('discord_nsfw_off', '');
t(throws(fn() => g18r_grant_end($as($C), $g3), '/nicht gefunden/') && throws(fn() => g18r_grant_end(null, $g3)), 'Beenden nur durch Beteiligte');
$g4 = g18r_grant_create($as($A), ['partner' => $vaB, 'basis' => 'paar', 'cap' => '50', 'minutes' => '30'])['id'];
g18r_grant_accept($as($B), $g4, $pub()); $live();
$GLOBALS['__g18_now'] = time() + 31 * 60;
$sx = g18r_state($as($A));
t($sx['mine'][array_search($g4, array_column($sx['mine'], 'id'))]['status'] === 'abgelaufen' && g18r_row($g4)['status'] === 'abgelaufen' && $has($live(), $A, 'stop'), 'abgelaufen → markiert, Empfängerin stoppt');
t(throws(fn() => g18r_grant_accept($as($B), $g4, $pub()), '/abgelaufen/'), 'abgelaufene Freigabe nicht mehr annehmbar');
unset($GLOBALS['__g18_now']);
$g5 = g18r_grant_create($as($A), ['partner' => $vaB, 'basis' => 'paar', 'cap' => '50', 'minutes' => '60'])['id'];
$r0 = g18r_rev($A); g18r_grant_accept($as($B), $g5, $pub());
t(g18r_rev($A) !== $r0, 'Stand ändert sich mit der Freigabe (Herzschlag lädt neu)');
$bt = g18t_beat($as($A), 'remote');
t($bt[0] === 200 && $bt[1]['rrev'] === g18r_rev($A) && $bt[1]['rmax'] === 30 && $bt[1]['consent']['remote'] === 1, 'Herzschlag der Seite Fernsteuerung: Stand + Fern-Höchststärke');
$uB = $as($B); $live();
g18_optin_set($uB, false);
t(g18r_row($g5)['status'] === 'beendet' && $has($live(), $A, 'stop'), 'Ausschalten (Opt-out) beendet die Freigaben – Empfängerin stoppt');

// ---------- Prüfung E5: Stand der Freigaben merkt auch Bann/Sperre der steuernden Person, Bremse für Freigabe-Versuche ----------
$uB = $as($B); g18_optin_set($uB, true, true); g18_consent_set($uB, 'remote', true);
$g8 = g18r_grant_create($as($A), ['partner' => $vaB, 'basis' => 'paar', 'cap' => '50', 'minutes' => '60'])['id'];
g18r_grant_accept($as($B), $g8, $pub());
$r1 = g18r_rev($A);
nx_db()->prepare('INSERT INTO chat_blocks (owner, blocked, reported, created) VALUES (?, ?, 0, ?)')->execute([$vaB, $vaA, time()]);
t(g18r_rev($A) !== $r1, 'Sperre durch die steuernde Person → Stand der Empfängerin ändert sich (Herzschlag lädt neu, ≤ 2 s)');
nx_db()->prepare('DELETE FROM chat_blocks WHERE owner = ?')->execute([$vaB]);
t(g18r_rev($A) === $r1, 'Sperre aufgehoben → Stand wie vorher');
nx_db()->prepare("UPDATE adult_couples SET status = 'pending' WHERE a = ? AND b = ?")->execute([$vaA, $vaB]);
t(g18r_rev($A) !== $r1, 'Paar-Profil aufgelöst → Stand der Empfängerin ändert sich');
nx_db()->prepare("UPDATE adult_couples SET status = 'active' WHERE a = ? AND b = ?")->execute([$vaA, $vaB]);
g18r_grant_end($as($A), $g8);
$uT = $as($C); $GLOBALS['__g18_now'] = time() + 7200;   // eigene Stunde für den Zähler
$tries = 0; for ($i = 0; $i < G18R_TRY_MAX; $i++) { try { g18r_grant_create($uT, ['partner' => $vaN, 'basis' => 'vertrauen', 'trust_ok' => '1', 'cap' => '30']); } catch (G18Error $e) { if (preg_match($neutral, $e->getMessage())) $tries++; } }
t($tries === G18R_TRY_MAX && throws(fn() => g18r_grant_create($uT, ['partner' => $vaN, 'basis' => 'vertrauen', 'trust_ok' => '1', 'cap' => '30']), '/Zu viele Freigabe-Versuche/'), 'Bremse: höchstens ' . G18R_TRY_MAX . ' Freigabe-Versuche je Stunde (auch abgelehnte zählen)');
g18r_cfg_set($uT, ['rmax' => '30']);
t(throws(fn() => g18r_grant_create($uT, ['partner' => $vaN, 'basis' => 'vertrauen', 'trust_ok' => '1', 'cap' => '30']), '/Zu viele Freigabe-Versuche/'), 'Bremse lässt sich nicht über die Fern-Höchststärke zurücksetzen');
$GLOBALS['__g18_now'] = time() + 3 * 3600;
t(throws(fn() => g18r_grant_create($uT, ['partner' => $vaN, 'basis' => 'vertrauen', 'trust_ok' => '1', 'cap' => '30']), $neutral), 'nächste Stunde: wieder möglich');
unset($GLOBALS['__g18_now']);

// ---------- Fern-Höchststärke ----------
$uA = $as($A);
foreach (['101', '-1', 'x', ''] as $bad) t(throws(fn() => g18r_cfg_set($uA, ['rmax' => $bad])), 'Fern-Höchststärke abgelehnt: ' . json_encode($bad));
g18r_cfg_set($uA, ['rmax' => '45']);
t(g18r_cfg($A)['rmax'] === 45 && g18r_cfg($B)['rmax'] === 30, 'Fern-Höchststärke je Konto');

// ---------- Seite ----------
$uA = $as($A); g18_consent_set($uA, 'remote', false);
$pc = g18_render_shell(['me' => $uA, 's' => 'remote']);
t(str_contains($pc, 'Einwilligung nötig') && str_contains($pc, 'data-g18t="stop"') && str_contains($pc, 'data-stoponly="1"') && !str_contains($pc, 'data-g18r="recv"') && $noInline($pc), 'ohne Einwilligung: Einwilligungs-Karte + ALLES STOPPEN');
g18_consent_set($uA, 'remote', true);
$p = g18_render_shell(['me' => $uA, 's' => 'remote']);
t(str_contains($p, 'data-g18r="recv"') && str_contains($p, 'data-g18r="red"') && str_contains($p, 'data-g18r="grantform"') && str_contains($p, 'id="g18Remote" data-box="' . g18r_box($A) . '" data-rmax="45"')
  && str_contains($p, 'data-live="wss://site.test/live/ws"') && str_contains($p, 'id="g18Toys" data-s="remote"') && str_contains($p, 'aria-keyshortcuts="Escape"'), 'Seite Fernsteuerung: Empfangen, Rot, Freigaben, Steuerleiste, Daten');
foreach (['g18-toys-core', 'g18-toys', 'g18-remote-core', 'g18-remote'] as $js) t(str_contains($p, 'assets/js/' . $js . '.js'), 'lädt ' . $js . '.js');
t($noInline($p) && str_contains($p, '[[Platzhalter: remote_hint') && str_contains($p, e(G18_TEXT_CORE['remote_recv_hint']['de'])) && !str_contains($p, 'g18-vault.js'), 'keine Inline-Skripte, Grok-Platzhalter, Schutzsatz; ohne Einwilligung „Vertrauen“ kein Tresor');
g18_consent_set($uA, 'vertrauen', true);
t(str_contains(g18_render_shell(['me' => $uA, 's' => 'remote']), 'data-g18v-kind="trust"'), 'mit Einwilligung „Vertrauen & Fürsorge“: Vertrauensliste für Vorschläge');
t(in_array(['steer', 'check', 'Darf Spielzeug steuern', 0], g18v_schema('trust')['items'], true), 'Vertrauensliste: Feld „darf steuern“');
t(!str_contains(g18_render_shell(['me' => $uA, 's' => 'overview']), 'g18-remote'), 'andere Seiten laden die Fernsteuerung nicht');
$csp = g18r_csp(g18t_cfg($A));
t(str_contains($csp, "connect-src 'self' wss://site.test ws://127.0.0.1:12345;") && str_contains($csp, "script-src 'self';") && !preg_match("/script-src[^;]*unsafe/", $csp), 'CSP: genau der Live-Dienst der eigenen Domain + Loopback-Brücke, keine Inline-Skripte');
putenv('GN_LIVE_PUBLIC=wss://live.example.test:8443/live/ws');
t(str_contains(g18r_csp(g18t_cfg($A)), "connect-src 'self' wss://live.example.test:8443 ") && g18r_live_url() === 'wss://live.example.test:8443/live/ws', 'GN_LIVE_PUBLIC als Adresse');
putenv('GN_LIVE_PUBLIC=javascript:alert(1)');
t(g18r_live_url() === 'wss://site.test/live/ws', 'ungültige GN_LIVE_PUBLIC wird ignoriert');
putenv('GN_LIVE_PUBLIC');
$g18p = (string)file_get_contents($root . '/g18.php');
t(str_contains($g18p, "=== 'remote' && !headers_sent()) header('Content-Security-Policy: ' . g18r_csp(") && strpos($g18p, 'g18r_csp(') > strpos($g18p, '$why = g18_gate($me);'), 'g18.php: CSP der Fernsteuerung erst nach dem Tor');
$api = (string)file_get_contents($root . '/g18api.php');
t(strpos($api, "case 'r_state'") > strpos($api, 'csrf_valid()') && str_contains($api, "'r_end' => g18r_grant_end(") && str_contains($api, "if (\$method !== 'POST') g18api_out(405"), 'g18api.php: Aktionen nach Anmeldung/CSRF, Änderungen nur per POST');
$gl = (string)file_get_contents($root . '/g18live.php');
t(strpos($gl, 'hash_equals(') < strpos($gl, 'g18r_token_who(') && strpos($gl, "g18live_out(['error' => 'Nur für den Live-Dienst.'], 403)") < strpos($gl, 'php://input') && !str_contains($gl, 'session_start'), 'g18live.php: gemeinsamer Schlüssel zuerst, ohne Sitzung');

// ---------- App-Weg (nxp_toy_*) hinter dem Tor ----------
$ap = g18r_app_state($as($A));
t(isset($ap['mine'], $ap['shared']) && $ap['me'] === $vaA, 'Partner-Links der App hinter dem Ghost18-Tor (gleiche Daten wie Nexus Web)');
t(g18r_app_state($as($C)) !== [] , 'App-Liste für weitere Konten mit Nexus');
t(throws(fn() => g18r_app_do($as($A), 'stop', ['target' => 'self']), '/nicht erreichbar|Fernsteuerung empfangen/'), 'Stopp an die eigene App: ehrliche Meldung, wenn sie nicht empfängt');
g18_consent_set($uA, 'remote', false);
t(throws(fn() => g18r_app_state($as($A)), '/Einwilligung/') && throws(fn() => g18r_app_do($as($A), 'pause', ['id' => str_repeat('a', 20)]), '/Einwilligung/'), 'App-Weg: ohne Einwilligung keine Liste, keine Änderung');
t(throws(fn() => g18r_app_do($as($A), 'stop', ['target' => 'self']), '/nicht erreichbar|Fernsteuerung empfangen/'), 'App-Weg: Stopp geht auch ohne Einwilligung');
g18_consent_set($uA, 'remote', true);

// ---------- Export / Löschen ----------
$g6 = g18r_grant_create($as($A), ['partner' => $gid, 'basis' => 'vertrauen', 'trust_ok' => '1', 'cap' => '20'])['id'];
g18r_grant_accept($as($C), $g6, $pub()); g18r_token_issue($as($A));
require_once $root . '/inc/modules/adult94.php';
$col = a94_collect($A, $vaA);
t(isset($col['data']['g18_remote_grant'], $col['data']['g18_remote'], $col['data']['g18_remote_tok']) && !str_contains(json_encode($col), '"pub"') && !str_contains(json_encode($col['data']['g18_remote_tok']), 'hash'), 'daten18.php-Export: Freigaben (ohne Schlüssel), Fern-Höchststärke, Anmeldungen (nur Zeiten)');
$live(); $del = a94_delete($A, $vaA, 'test'); $ld = $live();
t($has($ld, $A, 'stop') && $has($ld, $C, 'refresh') && $has($ld, $A, 'close'), 'daten18.php „alles löschen“: Empfängerin stoppt sofort, Gegenseite lädt neu, Live-Verbindungen zu');
t(($del['g18_remote_grant'] ?? 0) >= 1 && !g18r_row($g6) && user_pref($A, G18R_PREF) === '', 'daten18.php „alle 18+-Daten löschen“: Freigaben + Einstellungen weg');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vaA]);
$uA = $as($A); g18_optin_set($uA, true, true); g18_consent_set($uA, 'remote', true);
$g7 = g18r_grant_create($uA, ['partner' => $gid, 'basis' => 'vertrauen', 'trust_ok' => '1', 'cap' => '20'])['id'];
g18_delete_user($C);
t(!g18r_row($g7) && (int)$db->query("SELECT COUNT(*) FROM g18_remote_tok WHERE user_id = $C")->fetchColumn() === 0, 'Konto löschen entfernt Freigaben (beide Rollen) und Anmeldungen');

// ---------- Quellen / Wörterbuch ----------
$js = (string)file_get_contents($root . '/assets/js/g18-remote.js') . (string)file_get_contents($root . '/assets/js/g18-remote-core.js');
t(!str_contains($js, G18_DISPLAY) && !preg_match('/localStorage|sessionStorage|innerHTML|eval\(/', $js), 'Fernsteuerung (JS): kein Anzeigename, kein Web-Speicher, kein innerHTML');
t(substr_count($js, 'indexedDB') === 2 && str_contains($js, "generateKey(ALG, false, ['sign', 'verify'])"), 'privater Schlüssel nicht extrahierbar, nur IndexedDB (nur Schlüssel)');
$src = (string)file_get_contents($root . '/inc/modules/ghost18remote.php');
t(!str_contains($src, G18_DISPLAY) && !preg_match('#ws://#', $src), 'ghost18remote.php: kein Anzeigename, keine unverschlüsselte Live-Adresse');
$gd = g18_dict();
t(isset($gd['en']['Fernsteuerung empfangen'], $gd['fr']['Wer darf mich steuern'], $gd['ja']['Ich steuere'], $gd['en']['Rot (Safeword)']), 'neue Texte im Ghost18-Wörterbuch (hinter dem Tor)');
$pubDict = (string)file_get_contents($root . '/assets/js/site-dict.js');
t(stripos($pubDict, 'Wer darf mich steuern') === false && stripos($pubDict, 'Fern-Höchststärke') === false, 'site-dict.js (öffentlich) ohne Fernsteuer-Begriffe');
t(isset(G18_TEXT_GROUPS['fern']) && g18_text_group_keys('fern') === ['remote_hint', 'remote_recv_hint', 'remote_grant_hint', 'remote_ctl_hint', 'remote_app_hint'] && str_contains(g18_text_prompt('fern'), 'remote_grant_hint'), 'Grok-Gruppe „Fernsteuerung“ mit festen Schlüsseln');

// ---------- Browser-Teil (Node) ----------
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') echo "--   Node fehlt – tools/tests/g18_remote_test.js übersprungen\n";
else {
    exec(escapeshellarg($node) . ' ' . escapeshellarg($root . '/tools/tests/g18_remote_test.js') . ' 2>&1', $out, $rc);
    t($rc === 0, 'Browser-Teil (Node): Signatur, Wiederholung, Frische, Zähler, Höchststärken über G18Toys.command, Stopp, Totmann, Widerruf' . ($rc ? "\n" . implode("\n", array_slice($out, -8)) : ''));
}

@array_map('unlink', glob($tmp . '/sess_*') ?: []);
echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN" : "Alle $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
