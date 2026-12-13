<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 🔞 GhostStrip Chat (inc/modules/chat18.php, chat18.php, tools/matrix-oidc.php strip-*, Karte in inc/admin/darkroom_card.php):
 * Tor (Darkroom-Prüfung + Zwei-Faktor + Recht chat.access), Zustimmung (Opt-in nur mit Tor, Widerruf immer), Plan für den Abgleich
 * (nur zugestimmt + Tor; Moderation nur mit Recht chat18.moderate + Tor), Not-Aus → Sperre bis zur Freigabe der Besitzerin, Bericht des
 * Root-Scripts, Ausschluss für Brücken/Bots, Verwaltung nur durch die Besitzerin. Nur Testdaten – kein echtes Synapse, keine echten Konten.
 *   php tools/tests/chat18_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/chat18_test.php (MySQL/MariaDB-Testdatenbank)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnc18-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/chat18.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/oidc.php';
require_once $root . '/inc/modules/matrix.php';
require_once $root . '/inc/modules/chat18.php';
require_once $root . '/inc/admin/darkroom_card.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('darkroom_sperre', 'hart');
foreach (['chat18_lock', 'chat18_serial'] as $k) set_setting($k, '0');
ch18_schema();
$db->exec('DELETE FROM chat18_optin'); $db->exec('DELETE FROM chat18_rooms');

// ---------- Recht ----------
t(isset(PERMISSIONS[CH18_PERM_MOD], ROLE_PERM_TITLES[CH18_PERM_MOD]) && in_array(CH18_PERM_MOD, ROLE_NSFW_PERMS, true) && in_array(CH18_PERM_MOD, ROLE_OWNER_GRANT_PERMS, true)
    && !in_array(CH18_PERM_MOD, role_permissions(1, true), true), 'Recht chat18.moderate: Kurztitel, nie über „Verified 18+“, nur die Besitzerin vergibt, nicht in der Systemrolle (' . $engine . ')');
t(!preg_match('/18|nsfw/i', PERMISSIONS['chat.access'][0]), 'Recht chat.access bleibt ohne 18+-Bezug (GhostChat allgemein jugendfrei)');

// ---------- Konten ----------
$OWN = auth_create('c18own' . $tag, 'Test-Passwort-123!', 1, 'Besitzerin');
$owner = roles_owner_id();
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['C18T' . bin2hex(random_bytes(4))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$mkv = function (int $uid, bool $on = true) use ($tag) {
    $va = 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, ?, 0)")
        ->execute([$va, 'VR' . $uid, time(), time(), time(), time() + 86400, $on ? 1 : 0]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
    return $va;
};
$TOTP = 'JBSWY3DPEHPK3PXP';   // nur Testwert
$R = $mkrole(['darkroom.access', 'chat.access']);
$RM = $mkrole(['darkroom.access', 'chat.access', CH18_PERM_MOD]);
$RNC = $mkrole(['darkroom.access']);                    // ohne chat.access
$mk = function (string $n, int $role, bool $v18 = true, bool $tfa = true) use ($tag, $mkv, $db, $TOTP) {
    $id = auth_create('c18' . $n . $tag, 'Test-Passwort-123!', $role, $n);
    if ($v18) $mkv($id);
    if ($tfa) $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $id]);
    return $id;
};
$A = $mk('anna', $R); $M = $mk('mona', $RM); $NC = $mk('nico', $RNC); $NV = $mk('nora', $R, false); $NT = $mk('tim', $R, true, false); $B = $mk('bea', $R);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$B, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$B, time()]);
$why = fn(int $id) => ch18_deny_reason(user_load($id));

// ---------- Tor ----------
t($why($A) === '' && $why($M) === '', 'Tor: Verified 18+ + NSFW + Zwei-Faktor + darkroom.access (hart) + chat.access → ja');
t($why($NC) === 'chat', 'Tor: ohne chat.access → nein');
t($why($NV) === 'alter', 'Tor: ohne Verified 18+ → nein');
t($why($NT) === 'zweifaktor', 'Tor: ohne Zwei-Faktor → nein');
t($why($B) === 'gebannt', 'Tor: gebannt → nein');
t(ch18_deny_reason(null) === 'login', 'Tor: nicht angemeldet → nein');
$O = user_load($owner); $mkv($owner); $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $owner]);
t($why($owner) === 'recht', 'Tor: Besitzerin/Admin ohne Darkroom-Recht (Sperre hart) → nein (Systemrolle gibt es nie von selbst)');
$RX = $mkrole(['chat.access']); $X = $mk('xaver', $RX);
t($why($X) === 'recht', 'Sperre hart: ohne darkroom.access → nein');
set_setting('darkroom_sperre', 'weich'); t($why($X) === '', 'Sperre weich: ohne darkroom.access, Verified 18+ + Zwei-Faktor bleiben Pflicht → ja'); set_setting('darkroom_sperre', 'hart');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$mkv($A, false)]);
t($why($A) === 'alter', 'Tor: NSFW-Schalter aus → nein'); $mkv($A);

// ---------- Zustimmung (Sitzung) ----------
$sess = function (int $uid, array $factors = ['password', 'totp']) use ($db) {
    $wsid = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, ?, ?, 0)')->execute([$wsid, $uid, '127.0.0.1', 'test']);
    $_SESSION = ['auth' => ['uid' => $uid, 'sid' => $wsid, 'version' => 1, 'last' => time(), 'factors' => $factors, 'rec' => false]];
};
$sess($A, ['password']);
t(throws(fn() => ch18_optin_set(user_load($A), true)) && ch18_optin_time($A) === 0, 'Zustimmen: diese Anmeldung ohne zweiten Faktor → abgelehnt');
$sess($NC);
t(throws(fn() => ch18_optin_set(user_load($NC), true), '/GhostChat/') && ch18_optin_time($NC) === 0, 'Zustimmen ohne chat.access → abgelehnt');
$sess($A); $msg = ch18_optin_set(user_load($A), true);
t(ch18_optin_time($A) > 0 && str_contains($msg, 'innerhalb einer Minute'), 'Zustimmen mit Tor + Zwei-Faktor-Anmeldung → gespeichert');
$sess($M); ch18_optin_set(user_load($M), true);
$p = user_load($A); $p['preview'] = 1; t(throws(fn() => ch18_optin_set($p, false)), 'nicht während „Ansicht als Rolle“');
$aud = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE '🔞 GhostStrip Chat:%'")->fetchColumn();
t($aud >= 3, 'Zustimmungen/Ablehnungen stehen im Audit-Log');

// ---------- Plan ----------
$plan = ch18_plan();
t($plan['v'] === 1 && $plan['ok'] === true && $plan['lock'] === false && $plan['members'] === [(string)$A, (string)$M] && $plan['mods'] === [(string)$M], 'Plan: nur zugestimmt + Tor; Moderation nur mit Recht + Tor');
t(in_array((string)$A, $plan['fresh'], true), 'Plan: frisch zugestimmt → „fresh“ (erneut einladen)');
t($plan['space'] === false && $plan['rooms'] === [], 'Plan: ohne Wunsch kein Space');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$mkv($A, false)]);
t(ch18_plan()['members'] === [(string)$M], 'Plan: Verified 18+/NSFW weg → nicht mehr Mitglied (Abgleich entfernt)'); $mkv($A);
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['', $M]);
$pl = ch18_plan(); t(!in_array((string)$M, $pl['members'], true) && $pl['mods'] === [], 'Plan: Moderator ohne Zwei-Faktor → weder Mitglied noch Moderation (zurückgestuft)');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $M]);
$sess($A); ch18_optin_set(user_load($A), false);
t(ch18_optin_time($A) === 0 && ch18_plan()['members'] === [(string)$M], 'Widerrufen → keine Einladung mehr');
// Widerruf geht immer – auch ohne Tor
$sess($NV); t(str_contains(ch18_optin_set(user_load($NV), false), 'Geräten'), 'Widerrufen geht ohne 18+; Hinweis: geladene Nachrichten bleiben auf Geräten');
$sess($A); ch18_optin_set(user_load($A), true);

// ---------- Räume (Wunsch) + Bericht ----------
$k = ch18_room_wish($O, 'Plaudern');
t((bool)preg_match('/^w[0-9a-f]{8}$/', $k) && count(ch18_rooms()) === 2 && ch18_plan()['space'] === true && ch18_plan()['rooms'][0]['name'] === 'Plaudern', 'Raum-Wunsch: Schlüssel, Space mit angefragt, im Plan');
t(throws(fn() => ch18_room_wish($O, 'X<script>')) && throws(fn() => ch18_room_wish($O, '')) && throws(fn() => ch18_room_wish($O, 'plaudern')), 'Raum-Name: < >, leer, doppelt → abgelehnt');
$rep = ['v' => 1, 'lock' => false, 'invited' => 4, 'kicked' => 1, 'promoted' => 1, 'demoted' => 0, 'fixed' => 0, 'ohne_konto' => [(string)$A, 'x;y'], 'fehler' => [],
    'space' => ['id' => '!sp:site.test', 'ok' => true], 'rooms' => [['key' => $k, 'id' => '!rm:site.test', 'name' => 'Plaudern', 'ok' => true], ['key' => 'r0000abcd', 'id' => '!cli:site.test', 'name' => 'Spät', 'ok' => false],
    ['key' => '../x', 'id' => '!bad:site.test', 'name' => 'böse'], ['key' => 'r00001111', 'id' => 'kein-raum', 'name' => 'böse']], 'notaus' => false];
t(ch18_report($rep) === 3, 'Bericht: gültige Räume übernommen (auch von der Kommandozeile), ungültige verworfen');
$rows = []; foreach (ch18_rooms() as $r) $rows[$r['rkey']] = $r;
t($rows['space']['room_id'] === '!sp:site.test' && $rows[$k]['status'] === 'aktiv' && $rows['r0000abcd']['status'] === 'unsicher' && !isset($rows['r00001111']), 'Bericht: Raum-IDs + Zustand (unsicher) gespeichert');
t(ch18_status()['ohne_konto'] === [(string)$A] && ch18_plan()['space_id'] === '!sp:site.test', 'Bericht: „noch kein GhostChat-Konto“ gemerkt; Space-ID im Plan (Wiederherstellung)');
t(throws(fn() => ch18_report(['v' => 2])), 'Bericht mit falscher Version → abgelehnt');

// ---------- Brücken/Bots ----------
t(!ch18_bridge_allowed('!rm:site.test') && !ch18_bridge_allowed('!sp:site.test') && !mx_bridge_allowed('!cli:site.test'), 'Brücken/Bots: 🔞-Räume und Space gesperrt (mx_bridge_allowed)');
t(ch18_bridge_allowed('!anders:site.test') && mx_bridge_allowed('!anders:site.test'), 'Brücken/Bots: andere Räume erlaubt');
t(!mx_bridge_allowed('kein raum') && !mx_bridge_allowed(''), 'Brücken/Bots: ungültige ID → gesperrt (fail closed)');

// ---------- Not-Aus ----------
set_setting('discord_nsfw_off', '1');
$pl = ch18_plan();
t($pl['lock'] === true && $pl['panik'] === true && $pl['members'] === [] && $pl['mods'] === [] && ch18_locked(), 'Not-Aus → Plan gesperrt, keine Mitglieder, keine Moderation');
t(throws(fn() => ch18_unlock($O), '/Not-Aus/') && ch18_locked(), 'Freigeben während Not-Aus → abgelehnt');
$sess($M); t(throws(fn() => ch18_optin_set(user_load($M), true)), 'Zustimmen während Not-Aus → abgelehnt');
set_setting('discord_nsfw_off', '');
t(ch18_plan()['lock'] === true && ch18_plan()['members'] === [], 'Not-Aus vorbei → bleibt gesperrt (bis die Besitzerin freigibt)');
$s0 = ch18_serial(); ch18_unlock($O);
t(!ch18_locked() && ch18_serial() === $s0 + 1 && ch18_plan()['members'] === [(string)$A, (string)$M], 'Freigabe → neue Nummer (für das Root-Script), wieder Mitglieder');
ch18_report(['v' => 1, 'notaus' => true, 'rooms' => []]);
t(ch18_locked() && ch18_plan()['lock'] === true, 'Bericht „Not-Aus vom Server“ (Darkroom/Rückfall) → Sperre');
ch18_unlock($O);
set_setting('chat18_lock', 'kaputt'); t(ch18_locked(), 'unbekannter Sperr-Wert → gesperrt (fail closed)'); set_setting('chat18_lock', '0');

// ---------- Verwaltung nur durch die Besitzerin ----------
$cnt = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = '🔞 GhostStrip Chat: Verwaltung abgelehnt'")->fetchColumn();
t(throws(fn() => admin_chat18_post(user_load($M), ['op' => 'raum', 'name' => 'Neu']), '/nur die Besitzerin/') && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = '🔞 GhostStrip Chat: Verwaltung abgelehnt'")->fetchColumn() === $cnt + 1,
    'Verwaltung durch andere → abgelehnt + Audit');
t(throws(fn() => admin_chat18_post(user_load($owner), ['op' => 'raum', 'name' => 'Neu']), '/Passwort und 2FA/'), 'Besitzerin: nur mit Passwort + 2FA');
t(sv_chat18_card(user_load($M), true) === '' && sv_chat18_card(user_load($owner), false) === '' && str_contains(sv_chat18_card(user_load($owner), true), 'GhostStrip Chat'), 'Karte nur für die Besitzerin und nur mit GhostChat');
t(isset(DR_ADMIN_ACTIONS['sv_ch18']), 'Aktion sv_ch18 bekannt (admin.php prüft Herkunft + Formular-Schlüssel)');

// ---------- Dateien ----------
$pg = (string)file_get_contents($root . '/chat18.php');
t(str_contains($pg, 'guard_post()') && str_contains($pg, 'ch18_deny_reason($me, true)') && str_contains($pg, 'csrf_field()') && str_contains($pg, 'noindex') && str_contains($pg, 'bleiben dort'),
    'chat18.php: POST mit Formular-Schlüssel, Tor mit dieser Anmeldung, noindex, Hinweis „geladene Nachrichten bleiben“');
t((bool)preg_match('/if \(\$why === \'\'\) \{\s*try \{ \$rooms = ch18_rooms\(\)/', $pg), 'chat18.php: Räume/Space nur mit Zugang');
t(in_array('chat18.php', PAGE_IGNORE, true), 'chat18.php erscheint in keinem Menü/Index');
$tool = (string)file_get_contents($root . '/tools/matrix-oidc.php');
t(str_contains($tool, "'strip-plan'") && str_contains($tool, "'strip-melden'") && str_contains($tool, 'stream_get_contents(STDIN, 262144)'), 'tools/matrix-oidc.php: strip-plan / strip-melden (begrenzt)');
$out = shell_exec('php ' . escapeshellarg($root . '/tools/matrix-oidc.php') . ' 2>&1; echo "rc=$?"');
t(str_contains((string)$out, 'strip-plan') && str_contains((string)$out, 'rc=2'), 'Werkzeug ohne Befehl → Hilfe, Abbruch');

rmrf($tmp);
echo "\nchat18_test ($engine): $n Tests, $fails Fehler\n";
exit($fails ? 1 : 0);
