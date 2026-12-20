<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: botapi „telegram.verify18“ für GhostBot auf Telegram (🔞 ***, Details CHANGELOG-NSFW.md).
 * Die Verknüpfung Telegram ↔ GhostID kommt aus „Login mit Telegram“ (ghostid_by_telegram, Branch work/tg-login). Hier: fehlt die Funktion
 * → fail closed; sonst nur aktive Konten, Verified 18+ nur über botsso_verified18, Not-Aus, Protokoll nur im 18+-Protokoll. Nur Testdaten.
 *   php tools/tests/tg18_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/tg18_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gntg18-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
const T_SECRET = 'test-secret-0123456789-abcdefghijklmnopq';
putenv('GN_BOT_SSO_SECRET=' . T_SECRET);
putenv('GN_BOT_SSO_URL=https://bot.example');
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/botapi.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
set_setting('discord_nsfw_off', '');
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$call = function (string $a, array $d = []) {
    $body = json_encode($d + ['a' => $a, 'ts' => time(), 'n' => bin2hex(random_bytes(16))]);
    return botapi_handle($body, botapi_sign($body, T_SECRET));
};
$NO = ['verified' => false, 'linked' => false];
$sfx = bin2hex(random_bytes(3)); $PW = 'Test-Passwort-123!';
$did = '75' . substr(str_pad((string)random_int(0, PHP_INT_MAX), 16, '0'), 0, 16);
$A = auth_create('tga' . $sfx, $PW, 2, 'Anna');
$B = auth_create('tgb' . $sfx, $PW, 2, 'Ben');
$db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute([$did, $A]);
$TA = random_int(100000, 999999999); $TB = random_int(1000000000, 1999999999); $TX = random_int(2000000000, 2999999999);

// ---------- ohne „Login mit Telegram“ (Funktion fehlt) → nie ----------
$real = function_exists('ghostid_by_telegram');
if (!$real) t($call('telegram.verify18', ['tg_id' => $TA])[1] === $NO, 'verify18: ghostid_by_telegram fehlt → nein (fail closed)');

// Platzhalter für die Verknüpfung (nur im Test, nur wenn die echte Funktion fehlt)
$GLOBALS['tg_links'] = [];
if (!$real) { function ghostid_by_telegram(int $tg): ?array { if (($GLOBALS['tg_throw'] ?? false)) throw new RuntimeException('kaputt'); $id = $GLOBALS['tg_links'][$tg] ?? 0; return $id ? user_load($id) : null; } }
else { echo "Hinweis: echte ghostid_by_telegram vorhanden – Platzhalter-Fälle übersprungen\n"; echo "\n$n Tests ($engine), $fails Fehler\n"; exit($fails ? 1 : 0); }
$GLOBALS['tg_links'] = [$TA => $A, $TB => $B];

t($call('telegram.verify18', ['tg_id' => $TX])[1] === $NO, 'verify18: nicht verknüpft → nein');
foreach (['-5', '0', 'abc', '12345678901234567890', '1.5'] as $bad) if ($call('telegram.verify18', ['tg_id' => $bad])[1] !== $NO) t(false, 'ungültige ID ' . $bad);
t($call('telegram.verify18', ['tg_id' => ['x']])[1] === $NO && $call('telegram.verify18')[1] === $NO, 'verify18: ungültige/fehlende ID → nein');
t($call('telegram.verify18', ['tg_id' => $TA])[1] === ['verified' => false, 'linked' => true], 'verify18: verknüpft, aber nicht Verified 18+ → nein');

$db->prepare("INSERT INTO age_manual_acc (user_id, status, valid_until, granted_at, granted_by, note, nsfw_on) VALUES (?, 'aktiv', ?, ?, 'Test', 'Testdaten', 1)")->execute([$A, time() + 86400, time()]);
$ev = (int)$one('SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND action = ?', ['GhostBot Telegram: 18+-Prüfung']);
$r = $call('telegram.verify18', ['tg_id' => (string)$TA]);
t(botsso_verified18(user_load($A)) && $r[1] === ['verified' => true, 'linked' => true, 'discord_id' => $did], 'verify18: Verified 18+ → ja (mit Discord-ID für Ampel/Safeword)');
t((int)$one('SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND action = ?', ['GhostBot Telegram: 18+-Prüfung']) === $ev + 1, 'Protokoll nur im 18+-Protokoll (nsfw = 1)');
t($call('telegram.verify18', ['tg_id' => $TB])[1] === ['verified' => false, 'linked' => true], 'verify18: anderes Konto (nicht Verified 18+) → nein');

set_setting('discord_nsfw_off', '1');
t($call('telegram.verify18', ['tg_id' => $TA])[1] === $NO, 'verify18: Not-Aus → nein');
set_setting('discord_nsfw_off', '');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]);
t($call('telegram.verify18', ['tg_id' => $TA])[1] === $NO, 'verify18: inaktives Konto → nein');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]);
$db->prepare('UPDATE age_manual_acc SET nsfw_on = 0 WHERE user_id = ?')->execute([$A]);
t($call('telegram.verify18', ['tg_id' => $TA])[1] === ['verified' => false, 'linked' => true], 'verify18: NSFW aus → nein');
$db->prepare('UPDATE age_manual_acc SET nsfw_on = 1 WHERE user_id = ?')->execute([$A]);
$db->prepare('UPDATE users SET discord_id = ? WHERE id = ?')->execute(['', $A]);
t($call('telegram.verify18', ['tg_id' => $TA])[1] === ['verified' => true, 'linked' => true], 'verify18: ohne Discord-Verknüpfung keine Discord-ID');
$GLOBALS['tg_throw'] = true;
t($call('telegram.verify18', ['tg_id' => $TA])[1] === $NO, 'verify18: Fehler in der Verknüpfung → nein');
$GLOBALS['tg_throw'] = false;
$r = $call('telegram.verify18', ['tg_id' => $TA], );
t($r[0] === 200, 'Antwort HTTP 200');
$body = json_encode(['a' => 'telegram.verify18', 'tg_id' => $TA, 'ts' => time(), 'n' => bin2hex(random_bytes(16))]);
t(botapi_handle($body, str_repeat('A', 43))[0] === 403, 'ohne gültige Signatur → 403');
t(!in_array('telegram.link', BOTAPI_SERVICE, true), 'keine eigene Verknüpfungs-Aktion (kommt aus „Login mit Telegram“)');

echo "\n$n Tests ($engine), $fails Fehler\n";
@exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
