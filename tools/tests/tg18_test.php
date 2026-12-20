<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 *** GhostBot auf Telegram (Details CHANGELOG-NSFW.md) – nur Testdaten, keine echten Konten, kein Netz.
 *  - botapi „telegram.verify18“ mit der echten Verknüpfung aus „Login mit Telegram“ (tg_links, ghostid_by_telegram)
 *  - 18+-Gruppen nur mit Einladung (inc/modules/telegram18.php, Migration 27): Freischaltung (Lebenszyklus), Entscheidungs-Matrix für
 *    Beitrittsanfragen (botapi „telegram.join18“), Abgleich (botapi „telegram.members18“), Ablauf, Not-Aus, Bann, Ausnahme der Besitzerin
 *    (nur Zeitablauf), CSRF/Tor in g18.php, Karte nur hinter dem Tor, keine Telegram-ID in der Ausgabe.
 *   php tools/tests/tg18_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/tg18_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gntg18-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18.php';
const T_SECRET = 'test-secret-0123456789-abcdefghijklmnopq';
putenv('GN_BOT_SSO_SECRET=' . T_SECRET);
putenv('GN_BOT_SSO_URL=https://bot.example');
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/botapi.php';
require_once $root . '/inc/modules/telegram18.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting(T18_GROUPS_SETTING, '');
$GLOBALS['__vpn_nomemo'] = 1;
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$call = function (string $a, array $d = []) {
    $body = json_encode($d + ['a' => $a, 'ts' => time(), 'n' => bin2hex(random_bytes(16))]);
    return botapi_handle($body, botapi_sign($body, T_SECRET));
};
$pushed = [];
$GLOBALS['botlink_transport'] = function (string $url, string $body, array $h) use (&$pushed) { $pushed[] = json_decode($body, true)['a'] ?? ''; return [200, '{"ok":true}']; };

// ---------- Migration 27 ----------
t(SITE_SCHEMA_VERSION >= 27 && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 27 && in_array('t18_unlock', db_tables($db), true)
  && !array_diff(['user_id', 'valid_until', 'hours', 'created', 'ended'], db_columns($db, 't18_unlock')), 'Migration 27: t18_unlock (' . $engine . ')');
$db->exec('DELETE FROM t18_unlock');

// ---------- Konten ----------
$tag = bin2hex(random_bytes(3)); $PW = 'Test-Passwort-123!'; $TOTP = 'JBSWY3DPEHPK3PXP';
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('t18own' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$db->prepare('UPDATE users SET active = 1, expires_at = NULL WHERE id = ?')->execute([$owner]);
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['T18R' . $tag]); $R = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$R, G18_PERM]);
$did = '75' . substr(str_pad((string)random_int(0, PHP_INT_MAX), 16, '0'), 0, 16);
$A = auth_create('t18a' . $tag, $PW, $R, 'Anna');   // alles erfüllt
$B = auth_create('t18b' . $tag, $PW, $R, 'Ben');    // nicht Verified 18+
$C = auth_create('t18c' . $tag, $PW, $R, 'Carl');   // wird gebannt
$D = auth_create('t18d' . $tag, $PW, $R, 'Dora');   // ohne Telegram
$db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$did, $A]);
foreach ([$A, $B, $C, $D, $owner] as $u) $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $u]);
$grant = function (int $uid) use ($db) {
    $db->prepare('DELETE FROM age_manual_acc WHERE user_id = ?')->execute([$uid]);
    $db->prepare("INSERT INTO age_manual_acc (user_id, status, valid_until, granted_at, granted_by, note, nsfw_on) VALUES (?, 'aktiv', ?, ?, 'Test', 'Testdaten', 1)")->execute([$uid, time() + 86400 * 30, time()]);
};
foreach ([$A, $C, $D, $owner] as $u) $grant($u);
$db->prepare('DELETE FROM g18_optin WHERE user_id IN (?, ?, ?, ?, ?)')->execute([$A, $B, $C, $D, $owner]);
foreach ([$A, $B, $C, $D, $owner] as $u) $db->prepare('INSERT INTO g18_optin (user_id, adult_ok, on_at, updated) VALUES (?, 1, ?, ?)')->execute([$u, time(), time()]);
$TA = random_int(100000, 999999999); $TB = $TA + 1; $TC = $TA + 2; $TO = $TA + 3; $TX = $TA + 4;
$db->prepare('DELETE FROM tg_links WHERE user_id IN (?, ?, ?, ?, ?) OR tg_id IN (?, ?, ?, ?, ?)')->execute([$A, $B, $C, $D, $owner, $TA, $TB, $TC, $TO, $TX]);
foreach ([[$TA, $A, 'anna_tg'], [$TB, $B, ''], [$TC, $C, ''], [$TO, $owner, '']] as [$tg, $u, $un])
    $db->prepare('INSERT INTO tg_links (tg_id, user_id, username, name, linked) VALUES (?, ?, ?, ?, ?)')->execute([(string)$tg, $u, $un, 'TG ' . $u, time()]);
$as = function (int $uid) { $_SESSION['auth'] = ['uid' => $uid, 'factors' => ['totp'], 'sid' => 'sid' . $uid]; return user_load($uid); };
$uA = $as($A);
t(g18_gate($uA) === '' && acc18_is_owner(user_load($owner)) && !acc18_is_owner($uA), 'Testaufbau: Anna besteht das 18+-Tor, Besitzerin erkannt');

// ---------- telegram.verify18 (echte Verknüpfung) ----------
$NO = ['verified' => false, 'linked' => false];
t($call('telegram.verify18', ['tg_id' => $TX])[1] === $NO, 'verify18: nicht verknüpft → nein');
foreach (['-5', '0', 'abc', '12345678901234567890', '1.5'] as $bad) if ($call('telegram.verify18', ['tg_id' => $bad])[1] !== $NO) t(false, 'verify18: ungültige ID ' . $bad);
t($call('telegram.verify18', ['tg_id' => ['x']])[1] === $NO && $call('telegram.verify18')[1] === $NO, 'verify18: ungültige/fehlende ID → nein');
$ev = (int)$one('SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND action = ?', ['GhostBot Telegram: 18+-Prüfung']);
t($call('telegram.verify18', ['tg_id' => (string)$TA])[1] === ['verified' => true, 'linked' => true, 'discord_id' => $did], 'verify18: Verified 18+ → ja (mit Discord-ID für Ampel/Safeword)');
t((int)$one('SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND action = ?', ['GhostBot Telegram: 18+-Prüfung']) === $ev + 1, 'verify18: Protokoll nur im 18+-Protokoll (nsfw = 1)');
t($call('telegram.verify18', ['tg_id' => $TB])[1] === ['verified' => false, 'linked' => true], 'verify18: verknüpft, nicht Verified 18+ → nein');
set_setting('discord_nsfw_off', '1');
t($call('telegram.verify18', ['tg_id' => $TA])[1] === $NO, 'verify18: Not-Aus → nein');
set_setting('discord_nsfw_off', '');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]);
t($call('telegram.verify18', ['tg_id' => $TA])[1] === $NO, 'verify18: inaktives Konto → nein');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]);
$body = json_encode(['a' => 'telegram.verify18', 'tg_id' => $TA, 'ts' => time(), 'n' => bin2hex(random_bytes(16))]);
t(botapi_handle($body, str_repeat('A', 43))[0] === 403, 'ohne gültige Signatur → 403');
t(!in_array('telegram.link', BOTAPI_SERVICE, true) && in_array('telegram.join18', BOTAPI_SERVICE, true) && in_array('telegram.members18', BOTAPI_SERVICE, true), 'Aktionen: join18 + members18, keine eigene Verknüpfung');

// ---------- Gruppen aus der Umgebung ----------
$G1 = '-1001234567890'; $G2 = '-1009876543210';
putenv('GN_BOT_TELEGRAM_CHATS18=');
t(t18_chat_ids() === [] && !t18_chat_allowed($G1), 'ohne GN_BOT_TELEGRAM_CHATS18 → keine Gruppe (fail closed)');
putenv('GN_BOT_TELEGRAM_CHATS18=' . $G1 . ', @Erwachsene ,kaputt!, ' . $G2);
t(t18_chat_ids() === [$G1, '@erwachsene', $G2], 'Gruppen-IDs aus der Umgebung (Zahl oder @Name, Ungültiges ignoriert)');
t(t18_chat_allowed($G1) && t18_chat_allowed('-1005', 'Erwachsene') && !t18_chat_allowed('-1005') && !t18_chat_allowed('abc'), 'chat_allowed: ID oder @Name');

// ---------- Freischaltung: Lebenszyklus ----------
$now = time();
t(t18_left($A) === 0, 'ohne Freischaltung: 0');
t(throws(fn() => t18_unlock_start($uA, 5)), 'nur angebotene Zeiten (1, 3, 6, 12, 24 h)');
$until = t18_unlock_start($uA, 3, $now);
t($until === $now + 3 * 3600 && t18_left($A, $now) === 3 * 3600 && (int)$one('SELECT hours FROM t18_unlock WHERE user_id = ?', [$A]) === 3, 'Freischaltung 3 h (Standard)');
t((int)$one('SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND action = ?', ['Ghost18: Telegram 18+: freigeschaltet']) >= 1, 'Freischaltung im 18+-Protokoll');
t(t18_left($A, $now + 3 * 3600 + 1) === 0, 'nach Ablauf: 0');
t18_unlock_start($uA, 1, $now);
t(t18_left($A, $now) === 3600 && (int)$one('SELECT COUNT(*) FROM t18_unlock WHERE user_id = ?', [$A]) === 1, 'erneut freischalten ersetzt (eine Zeile je Konto)');
t(!throws(fn() => t18_unlock_start($uA, 1, $now)) && t18_left($A, $now) === 3600 && (int)$one('SELECT COUNT(*) FROM t18_unlock WHERE user_id = ?', [$A]) === 1, 'doppelt geklickt (gleiche Werte, gleiche Sekunde): kein Fehler, eine Zeile');
$pushed = [];
t(t18_unlock_end($uA) && t18_left($A, $now) === 0 && in_array('tg18_sync', $pushed, true), '„Jetzt beenden“: Freischaltung vorbei, Bot sofort benachrichtigt');
t(!t18_unlock_end($uA), 'zweites Beenden: nichts zu tun');
// Tor nötig
$uB = $as($B);
t(throws(fn() => t18_unlock_start($uB, 3)) && t18_left($B) === 0, 'ohne bestandenes Tor (nicht Verified 18+) → keine Freischaltung');
$uD = $as($D);
t(throws(fn() => t18_unlock_start($uD, 3), '/Telegram/') && t18_left($D) === 0, 'ohne verknüpftes Telegram → keine Freischaltung');
$_SESSION['auth'] = ['uid' => $A, 'factors' => ['totp']];   // ohne Sitzung der Webseite (API/Bot/CLI)
t(throws(fn() => t18_unlock_start(user_load($A), 3)) && t18_left($A) === 0, 'ohne Sitzung der Webseite → keine Freischaltung');
$_SESSION['auth'] = ['uid' => $A, 'factors' => [], 'sid' => 'sid' . $A];   // Anmeldung ohne zweiten Faktor
t(throws(fn() => t18_unlock_start(user_load($A), 3)), 'Anmeldung ohne zweiten Faktor → keine Freischaltung');
$uO = $as($owner);
set_setting('discord_nsfw_off', '1');
t(throws(fn() => t18_unlock_start($uO, 3)) && t18_left($owner) === 0, 'Not-Aus: keine Freischaltung (auch nicht die Besitzerin)');
set_setting('discord_nsfw_off', '');
putenv('GN_BOT_TELEGRAM_CHATS18=');
$uA = $as($A);
t(throws(fn() => t18_unlock_start($uA, 3), '/Gruppen/'), 'ohne eingerichtete Gruppen → keine Freischaltung');
putenv('GN_BOT_TELEGRAM_CHATS18=' . $G1 . ',' . $G2);

// ---------- Entscheidungs-Matrix: Beitrittsanfrage (telegram.join18) ----------
$join = fn($tg, $chat = null) => $call('telegram.join18', ['tg_id' => (string)$tg, 'chat_id' => $chat ?? $G1])[1];
$uA = $as($A); t18_unlock_start($uA, 3);
$uC = $as($C); t18_unlock_start($uC, 3);
$r = $join($TA);
t($r['approve'] === true && $r['reason'] === '', 'Beitritt: verknüpft + Verified 18+ + Freischaltung → annehmen');
t((int)$one('SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND action = ?', ['Ghost18: Telegram 18+: Beitrittsanfrage angenommen']) >= 1, 'Beitritt im 18+-Protokoll');
t($join($TA, '-1005')['reason'] === 'gruppe' && $join($TA, '-1005')['approve'] === false, 'Beitritt: fremde Gruppe → ablehnen');
t($join($TX)['reason'] === 'nicht_verknuepft', 'Beitritt: nicht verknüpft → ablehnen');
t($join($TB)['reason'] === 'alter', 'Beitritt: nicht Verified 18+ → ablehnen');
$r = $join($TO);
t($r['approve'] === false && $r['reason'] === 'freischaltung' && str_contains($r['text'], 'Webseite'), 'Beitritt: Besitzerin ohne Freischaltung → ablehnen (Beitritt braucht immer eine Freischaltung)');
foreach (['0', '-3', 'x', ''] as $bad) if ($call('telegram.join18', ['tg_id' => $bad, 'chat_id' => $G1])[1]['approve'] !== false) t(false, 'Beitritt: ungültige ID ' . $bad);
t($call('telegram.join18', ['tg_id' => (string)$TA, 'chat_id' => 'abc'])[1]['approve'] === false, 'Beitritt: ungültige Chat-ID → ablehnen');
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$C, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$C, time()]);
t($join($TC)['reason'] === 'gebannt', 'Beitritt: gebannt → ablehnen (trotz Freischaltung)');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]);
t($join($TA)['approve'] === false, 'Beitritt: gesperrtes Konto → ablehnen');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]);
$db->prepare('UPDATE age_manual_acc SET nsfw_on = 0 WHERE user_id = ?')->execute([$A]);
t($join($TA)['reason'] === 'alter', 'Beitritt: NSFW aus → ablehnen');
$db->prepare('UPDATE age_manual_acc SET nsfw_on = 1 WHERE user_id = ?')->execute([$A]);
$db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$A]);
t($join($TA)['reason'] === 'optin', 'Beitritt: Ghost18 aus → ablehnen');
$db->prepare('INSERT INTO g18_optin (user_id, adult_ok, on_at, updated) VALUES (?, 1, ?, ?)')->execute([$A, time(), time()]);
set_setting('discord_nsfw_off', '1');
t($join($TA) === ['approve' => false, 'reason' => 'panik'], 'Beitritt: Not-Aus → ablehnen');
set_setting('discord_nsfw_off', '');
$GLOBALS['__t18_now'] = time() + 4 * 3600;
t($join($TA)['reason'] === 'freischaltung', 'Beitritt: Freischaltung abgelaufen → ablehnen');
unset($GLOBALS['__t18_now']);
t($join($TA)['approve'] === true, 'Beitritt: wieder in der Zeit → annehmen');

// ---------- Abgleich (telegram.members18) ----------
$mem = fn(array $ids) => $call('telegram.members18', ['ids' => $ids]);
$r = $mem([(string)$TA, (string)$TB, (string)$TC, (string)$TO, (string)$TX, 'kaputt', '-1']);
t($r[0] === 200 && $r[1]['keep'] === [(string)$TA, (string)$TO] && $r[1]['panic'] === false, 'Abgleich: bleiben dürfen nur Anna (Freischaltung) und die Besitzerin (Ausnahme Zeitablauf)');
$GLOBALS['__t18_now'] = time() + 4 * 3600;
t($mem([(string)$TA, (string)$TO])[1]['keep'] === [(string)$TO], 'Abgleich: Zeit abgelaufen → Anna raus, Besitzerin bleibt (Ausnahme nur für den Zeitablauf)');
unset($GLOBALS['__t18_now']);
$db->prepare('UPDATE age_manual_acc SET status = ? WHERE user_id = ?')->execute(['entzogen', $owner]);
t($mem([(string)$TO])[1]['keep'] === [(string)$TO], 'Abgleich: Besitzerin zählt auch ohne Prüfdatensatz als Verified 18+ (Besitzerin 2026-12-20) → bleibt');
$grant($owner);
set_setting('discord_nsfw_off', '1');
t($mem([(string)$TA, (string)$TO])[1] === ['keep' => [], 'panic' => true], 'Abgleich: Not-Aus → niemand bleibt (auch nicht die Besitzerin)');
set_setting('discord_nsfw_off', '');
// Wartung: Beitritt abgelehnt, Abgleich 503 (Bot behält alle), Not-Aus hat Vorrang
$uA = $as($A); t18_unlock_start($uA, 3);
set_setting('maintenance', '1'); set_setting('maintenance_from', ''); set_setting('maintenance_until', '');
$jw = $join($TA);
t($jw['approve'] === false && $jw['reason'] === 'wartung' && $jw['text'] !== '' && !preg_match('/18|erwachsen/i', $jw['text']), 'Wartung: Beitritt abgelehnt, neutraler Text');
t($mem([(string)$TA, (string)$TO])[0] === 503, 'Wartung: Abgleich → HTTP 503 (Bot entfernt niemanden)');
set_setting('discord_nsfw_off', '1');
t($mem([(string)$TA])[1] === ['keep' => [], 'panic' => true] && $join($TA)['reason'] === 'panik', 'Not-Aus + Wartung: Not-Aus gewinnt (keep leer, Beitritt panik)');
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
t($join($TA)['approve'] === true && $mem([(string)$TA])[0] === 200, 'Wartung aus: wieder normal');
t18_unlock_end($uA);
t($mem([(string)$TA])[1]['keep'] === [], 'Abgleich: nach „Jetzt beenden“ → raus');
$big = array_map('strval', range(1, 500));
t(count(t18_member_keep($big)['remove']) <= T18_MAX_IDS, 'Abgleich: höchstens ' . T18_MAX_IDS . ' IDs je Abfrage');

// ---------- Gruppen einrichten (Besitzerin/RootAdmin) ----------
$uA = $as($A);
t(throws(fn() => t18_groups_set($uA, ['name' => [$G1 => 'X']]), '/Besitzerin/'), 'Gruppen einrichten: nicht für normale Konten');
$uO = $as($owner);
t(throws(fn() => t18_groups_set($uO, ['link' => [$G1 => 'https://evil.example/+abc']])), 'Einladungs-Link nur https://t.me/+…');
t(throws(fn() => t18_groups_set($uO, ['link' => [$G1 => 'https://t.me/joinchat/AbCdEfGh1234']]), '/t\.me\/\+/'), 'Einladungs-Link: joinchat/ wird abgelehnt');
t18_groups_set($uO, ['name' => [$G1 => 'Lounge <b>', $G2 => ''], 'link' => [$G1 => 'https://t.me/+AbCdEfGh1234']]);
$g = t18_groups();
t($g[0] === [$G1, 'Lounge b', 'https://t.me/+AbCdEfGh1234'] && $g[1][1] === 'Gruppe 2' && $g[1][2] === '', 'Gruppen: Namen/Links der Besitzerin, IDs nur aus der Umgebung');

// ---------- Karte (nur hinter dem Tor) + g18.php ----------
$uA = $as($A);
$card = t18_zentrale_card($uA, []);
t(str_contains($card, 'id="g18tg"') && str_contains($card, 'name="hours"') && str_contains($card, '<option value="3" selected>') && str_contains($card, 'g18_tg_unlock')
  && str_contains($card, 'Lounge b') && !str_contains($card, 't.me/+AbCdEfGh1234'), 'Karte: Dauer-Auswahl (Standard 3 h), Gruppen, Link erst mit Freischaltung');
t(!str_contains($card, (string)$TA) && str_contains($card, '@anna_tg') && str_contains($card, 'Datenschutz') && !str_contains($card, 'Gruppen einrichten'), 'Karte: Telegram-ID nie sichtbar, Datenschutz-Hinweis, keine Einrichtung für normale Konten');
t18_unlock_start($uA, 6);
$card = t18_zentrale_card($uA, []);
t(str_contains($card, 'g18_tg_end') && str_contains($card, 'Freigeschaltet bis') && str_contains($card, 't.me/+AbCdEfGh1234') && !preg_match('/<script/i', $card), 'Karte: Restzeit, „Jetzt beenden“, Einladungs-Link (ohne Inline-Skript)');
$uD = $as($D);
t(str_contains(t18_zentrale_card($uD, []), 'auth-telegram.php?go=link') || !tgl_ready(), 'Karte: ohne Verknüpfung Hinweis zum Verknüpfen');
$uO = $as($owner);
t(str_contains(t18_zentrale_card($uO, []), 'g18_tg_groups'), 'Karte: Einrichtung nur für die Besitzerin');
$z = g18_zentrale_html($uA, [], [], false);
t(str_contains($z, 'id="g18tg"'), '18+-Zentrale enthält die Karte');
$src = (string)file_get_contents($root . '/g18.php');
$pg = strpos($src, 'guard_post()'); $pa = strpos($src, "case 'g18_tg_unlock'");
t($pg !== false && $pa !== false && $pg < $pa && str_contains($src, "case 'g18_tg_end'") && str_contains($src, "case 'g18_tg_groups'"), 'g18.php: Aktionen erst nach guard_post (angemeldet + CSRF + Herkunft)');
$_POST = ['_csrf' => 'falsch']; t(!csrf_valid(), 'CSRF: falsches Token wird abgelehnt'); $_POST = [];
foreach (['search.php', 'feed.php', 'index.php', 'botapi.php', 'inc/modules/botapi.php', 'assets/js/site-dict.js'] as $f)
    if (is_file($root . '/' . $f) && preg_match('/Telegram 18\+|g18_tg_|t18_zentrale/', (string)file_get_contents($root . '/' . $f))) t(false, 'öffentliche Datei verrät die Karte: ' . $f);
$pub = ''; foreach (glob($root . '/assets/i18n/*.tsv') as $f) $pub .= (string)file_get_contents($f);
t(!str_contains($pub, "\nTelegram 18+\t") && isset(g18_dict()['en']['Telegram 18+']), 'Texte der Karte nur im Ghost18-Wörterbuch (inc/data/ghost18.tsv)');
// Ausschalten von Ghost18 beendet die Freischaltung
$uA = $as($A);
t(t18_left($A) > 0, 'vor dem Ausschalten: freigeschaltet');
g18_optin_set($uA, false); t18_unlock_end($uA, 'Ghost18 ausgeschaltet');
t(t18_left($A) === 0 && str_contains($src, "t18_unlock_end(\$me, 'Ghost18 ausgeschaltet')"), 'Ghost18 ausschalten beendet die Freischaltung');

// Telegram unter „Mein Konto“ trennen: Freischaltung endet, Bot wird sofort abgeglichen, Mitgliedschaft fällt weg
$db->prepare('UPDATE t18_unlock SET valid_until = ?, ended = 0 WHERE user_id = ?')->execute([time() + 3600, $C]);
t(t18_left($C) > 0, 'vor dem Trennen: freigeschaltet');
$pushed = [];
tgl_unlink(user_load($C)); t18_on_unlink(user_load($C));
t(t18_left($C) === 0 && in_array('tg18_sync', $pushed, true) && t18_person_reason((int)$TC, false)[0] === 'nicht_verknuepft', 'Telegram getrennt: Freischaltung beendet, Bot sofort abgeglichen, alte Telegram-ID fällt raus');
$pushed = []; t18_on_unlink(user_load($C));
t(in_array('tg18_sync', $pushed, true), 'Telegram getrennt ohne Freischaltung: Bot trotzdem sofort abgeglichen');
t(str_contains((string)file_get_contents($root . '/admin.php'), 't18_on_unlink('), 'admin.php: Trennen ruft t18_on_unlink');

echo "\n$n Tests ($engine), $fails Fehler\n";
@exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
