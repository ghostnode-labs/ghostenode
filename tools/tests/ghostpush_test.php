<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPush: Rechte, feste neutrale Texte, Ruhezeit, Grenzen, Wiederholung, Entzug (Sperre, Abmelden, Löschung, Rechte), Export, ohne
 * Datenbank, Oberfläche. ntfy ist eine Attrappe (kein Netz).   php tools/tests/ghostpush_test.php   ·   php tools/ci/my.php tools/tests/ghostpush_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/ghostpush.php';
require $root . '/inc/modules/ghostpush_view.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp . '/data'); ob_start();
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = $d . '/' . $f; is_dir($p) && !is_link($p) ? rmrf($p) : @unlink($p); } @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: 'Fehler'; } }

// ---- ntfy-Attrappe
$NTFY = ['users' => [], 'sent' => [], 'log' => [], 'down' => false, 'fail' => []];
$GLOBALS['__gp_http'] = function (string $method, string $url, array $headers, string $body) use (&$NTFY): array {
    $NTFY['log'][] = [$method, $url, $headers, $body];
    if ($NTFY['down']) return [0, ''];
    $path = (string)parse_url($url, PHP_URL_PATH); $j = json_decode($body, true) ?: [];
    foreach ($NTFY['fail'] as $f) if ($f === $method . ' ' . $path) return [500, ''];
    if ($path === '/v1/users' && $method === 'POST') { $NTFY['users'][$j['username']] = ['pw' => $j['password'], 'grant' => null]; return [200, '{}']; }
    if ($path === '/v1/users/access') { $NTFY['users'][$j['username']]['grant'] = [$j['topic'], $j['permission']]; return [200, '{}']; }
    if ($path === '/v1/users' && $method === 'DELETE') { if (!isset($NTFY['users'][$j['username']])) return [400, '{"error":"user does not exist"}']; unset($NTFY['users'][$j['username']]); return [200, '{}']; }
    if ($path === '/v1/users' && $method === 'GET') return [200, json_encode(array_merge([['username' => 'gn-admin'], ['username' => 'gn-send']], array_map(fn($u) => ['username' => $u], array_keys($NTFY['users']))))];
    if ($path === '/' && $method === 'POST') { $NTFY['sent'][] = $j; return [200, '{}']; }
    return [404, ''];
};
$env = $tmp . '/ntfy.env';
$AT = 'tk_' . str_repeat('a', 29); $ST = 'tk_' . str_repeat('b', 29);
$writeEnv = function () use ($env, $AT, $ST) { file_put_contents($env, "PUSH_URL='https://push.site.test'\nPUSH_LOCAL='http://127.0.0.1:18140'\nPUSH_ADMIN_TOKEN='$AT'\nPUSH_SEND_TOKEN='$ST'\nPUSH_SITE='https://site.test'\n"); };

$db = site_db();
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 33 && !array_diff(['gp_devices', 'gp_queue', 'gp_throttle', 'gp_daily'], db_tables($db)), 'Migration 33 (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');

// ---- Konten
$tag = bin2hex(random_bytes(3));
$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('gpo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$mk = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]);
    return auth_create(strtolower($name) . $tag, 'Test-Passwort-123!', $r, $name);
};
$M = $mk('Mem', ['media.browse']);
$A = $mk('Adm', ['admin.access', 'system.manage', 'users.manage']);
$R = $mk('Rot', ['admin.access']);
$rootName = user_load($R)['username'];
file_put_contents(SV_SUPERUSERS_FILE, "@$rootName\n");
foreach ([$oid, $M, $A, $R] as $id) test_2fa_account($id);
$load = fn(int $id) => user_load($id);

// ---- nicht installiert: still
putenv('GN_PUSH_ENV=' . $tmp . '/fehlt.env');
t(!gpush_installed() && gpush_melden('backup_fehler') === 0 && gpush_flush() === 0 && gpush_tick() === ['installed' => false], 'ohne ntfy.env: nichts passiert');
t(str_contains(err(fn() => gpush_device_add($oid, 'x')), 'nicht eingerichtet'), 'ohne ntfy.env: kein Gerät');
ob_start(); gpush_me_view($load($oid), null); $h = ob_get_clean();
t(str_contains($h, 'ghostnode push install'), 'Besitzerin sieht den Einrichtungs-Hinweis');
ob_start(); gpush_me_view($load($M), null); $h = ob_get_clean();
t($h === '', 'Mitglied sieht nichts');
file_put_contents($env, "PUSH_URL='https://push.site.test'\nPUSH_LOCAL='http://evil.test:80'\nPUSH_ADMIN_TOKEN='$AT'\nPUSH_SEND_TOKEN='$ST'\n");
putenv('GN_PUSH_ENV=' . $env);
t(gpush_conf() === null, 'ntfy.env mit fremdem Ziel wird nicht benutzt (nur 127.0.0.1)');
$writeEnv();
t(gpush_installed(), 'ntfy.env gültig');

// ---- Rechte
t(gpush_may($load($oid)) && gpush_may($load($R)) && !gpush_may($load($A)) && !gpush_may($load($M)) && !gpush_may(null), 'nur Besitzerin und RootAdmin (Admin-Rechte reichen nicht)');
$pv = $load($oid); $pv['preview'] = ['role' => 'x'];
t(!gpush_may($pv), '„Ansicht als Rolle“: nie');
t(gpush_eligible($oid) && gpush_eligible($R) && !gpush_eligible($A) && !gpush_eligible($M), 'Empfänger: nur Besitzerin/RootAdmin');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['', $R]);
t(!gpush_eligible($R), 'ohne Zwei-Faktor nicht berechtigt');
test_2fa_account($R);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$R]);
t(!gpush_eligible($R), 'deaktiviertes Konto nicht berechtigt');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$R]);

// ---- Aktionen der Oberfläche: nur mit 2FA-Anmeldung, fremde Geräte unwirksam
test_2fa_session($oid); test_2fa_off();
t(str_contains(err(fn() => gpush_me_action($load($oid), ['do' => 'add', 'name' => 'Handy'])), 'Zwei-Faktor'), 'ohne 2FA-Anmeldung keine Änderung');
test_2fa_session($M);
t(str_contains(err(fn() => gpush_me_action($load($M), ['do' => 'add'])), 'Berechtigung'), 'Mitglied: abgelehnt');
test_2fa_session($oid);
$res = gpush_me_action($load($oid), ['do' => 'add', 'name' => 'Pixel <b>8</b>']);
$neu = $res['neu'];
t($neu && preg_match('/^gn_[0-9a-f]{32}$/', $neu['topic']) && preg_match('/^gn-geraet-[0-9a-f]{16}$/', $neu['user']) && strlen($neu['pass']) === 24 && $neu['server'] === 'https://push.site.test'
  && $neu['link'] === 'ntfy://push.site.test/' . $neu['topic'] && $neu['name'] === 'Pixel b8/b', 'Gerät angelegt: eigener Benutzer, Zufalls-Thema, einmal Zugangsdaten');
t(($NTFY['users'][$neu['user']]['grant'] ?? null) === [$neu['topic'], 'read-only'], 'ntfy: nur lesen auf genau das eigene Thema');
$dump = '';
foreach (['gp_devices', 'gp_queue', 'gp_throttle', 'audit_log', 'event_log', 'settings'] as $tb) $dump .= json_encode($db->query("SELECT * FROM $tb")->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dump, $neu['pass']) && !str_contains($dump, $neu['topic']) && !str_contains($dump, $AT) && !str_contains($dump, $ST), 'Passwort, Thema und Token stehen nirgends im Klartext (Datenbank, Protokolle)');
t(!str_contains((string)file_get_contents(gpush_cache_file()), $neu['topic']), 'Notfall-Datei: Thema verschlüsselt');
ob_start(); gpush_me_view($load($oid), $neu); $h = ob_get_clean();
t(str_contains($h, 'data-qr="ntfy://push.site.test/' . $neu['topic'] . '"') && str_contains($h, $neu['pass']) && !preg_match('/data-qr="[^"]*' . $neu['pass'] . '/', $h), 'Oberfläche: QR ohne Passwort, Passwort nur beim Anlegen');
t(!preg_match('/<script|\son[a-z]+=/i', $h) && str_contains($h, 'data-gp-copy') && str_contains($h, 'sz-xl') && substr_count($h, 'btn-gold') === 1, 'keine Inline-Skripte, Raster-Größen, eine Hauptaktion');
ob_start(); gpush_me_view($load($oid), null); $h = ob_get_clean();
t(!str_contains($h, $neu['pass']) && !str_contains($h, $neu['topic']) && str_contains($h, 'Pixel b8/b'), 'danach nie wieder Passwort oder Thema');
$ownId = (int)$db->query('SELECT id FROM gp_devices')->fetchColumn();
test_2fa_session($R);
$rootDev = gpush_me_action($load($R), ['do' => 'add', 'name' => 'Root-Handy'])['neu'];
gpush_me_action($load($R), ['do' => 'remove', 'id' => (string)$ownId]);
t(count(gpush_devices($oid)) === 1 && isset($NTFY['users'][$neu['user']]), 'fremde Geräte-Nummer ist wirkungslos');
$NTFY['fail'] = ['PUT /v1/users/access'];
$before = count($NTFY['users']);
t(err(fn() => gpush_device_add($oid, 'kaputt')) !== '' && count(gpush_devices($oid)) === 1 && count($NTFY['users']) === $before, 'Recht nicht setzbar: kein halbes Gerät');
$NTFY['fail'] = [];
for ($i = count(gpush_devices($oid)); $i < GPUSH_MAX_DEVICES; $i++) gpush_device_add($oid, 'n' . $i);
t(str_contains(err(fn() => gpush_device_add($oid, 'zu viel')), 'Höchstens'), 'höchstens ' . GPUSH_MAX_DEVICES . ' Geräte');
foreach (array_slice(gpush_devices($oid), 1) as $d) gpush_device_remove($oid, (int)$d['id']);
t(count(gpush_devices($oid)) === 1 && count($NTFY['users']) === 2, 'entfernen löscht auch den ntfy-Benutzer');

// ---- Texte
$bad = [];
foreach (GPUSH_ARTEN as $k => [$cat, $text, $urgent, $gap]) {
    if ($cat !== '' && !isset(GPUSH_CATS[$cat])) $bad[] = $k . ':Kategorie';
    if (preg_match('/18|nsfw|adult|darkroom|erotik|\d{3,}|@|https?:/i', str_replace(['85 %', '95 %'], '', $text)) || substr_count($text, '%s') > 1) $bad[] = $k . ':Text';
    if ($gap < 10) $bad[] = $k . ':Abstand';
}
t(!$bad, 'feste Arten: neutrale Texte, bekannte Kategorien ' . implode(' ', $bad));
t(gpush_text('dienst_aus', 'mastodon') === 'GhostSocials ist ausgefallen.' && gpush_text('dienst_aus', '<script>') === 'Ein Dienst ist ausgefallen.', 'Dienstname nur aus der Liste');
t(gpush_melden('frei_erfunden') === 0 && gpush_melden('dienst_aus', "x\n geheim") > 0 && !str_contains(json_encode($db->query('SELECT ref FROM gp_queue')->fetchAll()), 'geheim'), 'unbekannte Art nichts; freie Kennung wird verworfen');
$db->exec('DELETE FROM gp_queue'); $db->exec('DELETE FROM gp_throttle');

// ---- Senden
$T0 = strtotime('2027-03-10 12:00:00 Europe/Berlin');
$GLOBALS['__gp_now'] = $T0;
$NTFY['sent'] = [];
t(gpush_melden('backup_fehler') === 2, 'eine Meldung je Gerät (Besitzerin + RootAdmin)');
t(gpush_flush() === 2 && (int)$db->query('SELECT COUNT(*) FROM gp_queue')->fetchColumn() === 0, 'zugestellt, Warteschlange leer');
$m = $NTFY['sent'][0];
t($m['title'] === 'GhostNode' && $m['message'] === GPUSH_ARTEN['backup_fehler'][1] && $m['priority'] === 5 && $m['click'] === 'https://site.test/me.php?tab=push' && in_array($m['topic'], [$neu['topic'], $rootDev['topic']], true), 'neutraler Titel, fester Text, dringend, Klick auf die eigene Seite');
$lastHdr = end($NTFY['log'])[2];
t(in_array('Authorization: Bearer ' . $ST, $lastHdr, true), 'gesendet mit dem Sende-Token, nicht dem Verwaltungs-Token');
t(gpush_melden('backup_fehler') === 0, 'gleiche Art innerhalb des Mindestabstands: gedrosselt');
$GLOBALS['__gp_now'] = $T0 + 21601;
t(gpush_melden('backup_fehler') === 2, 'nach dem Abstand wieder');
gpush_flush();

// ---- Kategorien
gpush_prefs_save($R, ['cat_backup' => '1', 'cat_dienst' => '1', 'cat_platte' => '1', 'cat_login' => '1']);
$NTFY['sent'] = [];
t(gpush_melden('update_da') === 1, 'abgewählte Kategorie (Updates) kommt beim RootAdmin nicht an');
gpush_flush();
t(count($NTFY['sent']) === 1 && $NTFY['sent'][0]['topic'] === $neu['topic'] && $NTFY['sent'][0]['priority'] === 3, 'nur die Besitzerin, normale Stufe');

// ---- Ruhezeit
gpush_prefs_save($oid, ['cat_backup' => '1', 'cat_update' => '1', 'cat_dienst' => '1', 'cat_platte' => '1', 'cat_login' => '1', 'quiet_from' => '22:00', 'quiet_to' => '07:00']);
gpush_prefs_save($R, []);
$GLOBALS['__gp_now'] = strtotime('2027-03-11 23:30:00 Europe/Berlin');
$db->exec('DELETE FROM gp_throttle');
$NTFY['sent'] = [];
t(gpush_melden('platte_voll') === 1 && gpush_flush() === 0, 'Ruhezeit: nicht Dringendes wartet');
t((int)$db->query('SELECT not_before FROM gp_queue')->fetchColumn() === strtotime('2027-03-12 07:00:00 Europe/Berlin'), '… bis zum Ende der Ruhezeit (über Mitternacht)');
t(gpush_melden('platte_kritisch') === 1 && gpush_flush() === 1 && $NTFY['sent'][0]['priority'] === 5, 'Dringendes kommt auch in der Ruhezeit');
$GLOBALS['__gp_now'] = strtotime('2027-03-12 07:00:01 Europe/Berlin');
t(gpush_flush() === 1 && (int)$db->query('SELECT COUNT(*) FROM gp_queue')->fetchColumn() === 0, 'danach zugestellt');
gpush_prefs_save($oid, ['cat_backup' => '1', 'cat_update' => '1', 'cat_dienst' => '1', 'cat_platte' => '1', 'cat_login' => '1']);

// ---- Wiederholung, Aufgeben, Ablauf
$db->exec('DELETE FROM gp_throttle'); $NTFY['down'] = true; $NTFY['sent'] = [];
$GLOBALS['__gp_now'] = $T1 = strtotime('2027-03-13 12:00:00 Europe/Berlin');
gpush_melden('test', '', $oid);
t(gpush_flush() === 0 && (int)$db->query('SELECT tries FROM gp_queue')->fetchColumn() === 1, 'Dienst weg: bleibt, erster Fehlversuch');
t(gpush_flush() === 0 && (int)$db->query('SELECT tries FROM gp_queue')->fetchColumn() === 1, 'Wiederholung erst nach Wartezeit');
foreach (GPUSH_BACKOFF as $w) { $GLOBALS['__gp_now'] += $w + 1; gpush_flush(); }
t((int)$db->query('SELECT COUNT(*) FROM gp_queue')->fetchColumn() === 0 && (int)$db->query("SELECT fehler FROM gp_daily WHERE day = '" . date('Y-m-d', $GLOBALS['__gp_now']) . "'")->fetchColumn() >= 1, 'nach ' . count(GPUSH_BACKOFF) . ' Versuchen aufgegeben und gezählt');
$NTFY['down'] = false; $db->exec('DELETE FROM gp_throttle');
gpush_melden('test', '', $oid);
$GLOBALS['__gp_now'] += GPUSH_QUEUE_TTL + 1;
t(gpush_flush() === 0 && (int)$db->query('SELECT COUNT(*) FROM gp_queue')->fetchColumn() === 0, 'älter als 12 h: verworfen');

// ---- Obergrenzen
$db->exec('DELETE FROM gp_throttle'); $db->exec('DELETE FROM gp_queue');
$GLOBALS['__gp_now'] = strtotime('2027-03-20 00:00:00 Europe/Berlin'); $sum = 0;
for ($i = 0; $i < GPUSH_DAY_CAP + 10; $i++) { $GLOBALS['__gp_now'] += 86401 > 0 ? 901 : 0; $sum += gpush_melden('dienst_ok', 'bot', $oid); gpush_flush(); }
t($sum === GPUSH_DAY_CAP, "Tagesobergrenze je Person ($sum)");
$g = gpush_melden('platte_kritisch', '', $oid);
t($g === 1, 'Dringendes darf bis zur höheren Grenze');
$db->exec('DELETE FROM gp_queue'); $db->exec('DELETE FROM gp_throttle');
for ($i = 0; $i < GPUSH_QUEUE_MAX + 5; $i++) $db->prepare("INSERT INTO gp_queue (device_id, art, ref, created, not_before, tries, state) VALUES (?, 'test', '', ?, ?, 0, 'neu')")->execute([$ownId, gpush_now(), gpush_now() + 9999]);
gpush_melden('test', '', $oid);
t((int)$db->query("SELECT COUNT(*) FROM gp_queue WHERE device_id = $ownId")->fetchColumn() === GPUSH_QUEUE_MAX, 'Warteschlange je Gerät begrenzt');
$db->exec('DELETE FROM gp_queue'); $db->exec('DELETE FROM gp_throttle');

// ---- Entzug
$users = function () use (&$NTFY) { return array_keys($NTFY["users"]); };
user_bump_sessions($R);
t(!gpush_devices($R) && !in_array($rootDev['user'], $users(), true), 'alle Sitzungen beendet (Sperre/Bann): Zugang sofort weg');
$rootDev = gpush_device_add($R, 'Root 2');
file_put_contents(SV_SUPERUSERS_FILE, "\n");
gpush_melden('test');
gpush_flush();
$sentTopics = array_column($NTFY['sent'], 'topic');
t(!in_array($rootDev['topic'], $sentTopics, true), 'Recht entzogen: sofort keine Meldungen mehr');
t(gpush_reconcile() >= 1 && !gpush_devices($R) && !in_array($rootDev['user'], $users(), true), 'Abgleich entfernt den Zugang');
file_put_contents(SV_SUPERUSERS_FILE, "@$rootName\n");
$NTFY['users']['gn-geraet-0123456789abcdef'] = ['pw' => 'x', 'grant' => null];
gpush_reconcile();
t(!isset($NTFY['users']['gn-geraet-0123456789abcdef']) && in_array($neu['user'], $users(), true), 'verwaiste ntfy-Benutzer werden gelöscht, eigene bleiben');
$rootDev = gpush_device_add($R, 'Root 3');
$NTFY['down'] = true;
gpush_revoke_user($R);
t(!gpush_devices($R) && (string)$db->query("SELECT state FROM gp_devices WHERE user_id = $R")->fetchColumn() === 'weg' && gpush_melden('backup_alt') === 1, 'Dienst nicht erreichbar: sofort keine Meldungen, Zugang vorgemerkt');
$NTFY['down'] = false;
gpush_reconcile();
t(!(int)$db->query("SELECT COUNT(*) FROM gp_devices WHERE user_id = $R")->fetchColumn() && !in_array($rootDev['user'], $users(), true), '… und später gelöscht');
$db->exec('DELETE FROM gp_queue'); $db->exec('DELETE FROM gp_throttle');

// ---- Export und Kontolöschung
gpush_device_add($R, 'Export-Handy');
$ex = json_encode(me_export($load($R)));
t(str_contains($ex, 'Export-Handy') && !str_contains($ex, 'gn_') && !str_contains($ex, 'gn-geraet'), 'Export: Gerätename und Einstellungen, nie Zugangsdaten');
$rUser = (string)$db->query("SELECT ntfy_user FROM gp_devices WHERE user_id = $R")->fetchColumn();
gpush_prefs_save($R, ['cat_backup' => '1']);
konto_loeschen($load($R));
t(!(int)$db->query("SELECT COUNT(*) FROM gp_devices WHERE user_id = $R")->fetchColumn() && !(int)$db->query("SELECT COUNT(*) FROM gp_throttle WHERE user_id = $R")->fetchColumn()
  && !in_array($rUser, $users(), true) && setting('gp_prefs_' . $R, '') === '', 'Kontolöschung: Geräte, ntfy-Benutzer, Drossel und Einstellungen weg');

// ---- Warnwege der Webseite (nur anbinden)
require_once $root . '/inc/admin/backup_tab.php';
$db->exec('DELETE FROM gp_queue'); $db->exec('DELETE FROM gp_throttle'); set_setting('bk_watch_last', '["bad:x"]');
bk_watch(null, [], gpush_now());
t((int)$db->query("SELECT COUNT(*) FROM gp_queue WHERE art IN ('backup_fehler','backup_warnung','backup_ok')")->fetchColumn() >= 1, 'Backup-Wächter meldet an GhostPush');
$db->exec('DELETE FROM gp_queue'); $db->exec('DELETE FROM gp_throttle');
auth_push_warn();
t((int)$db->query("SELECT COUNT(*) FROM gp_queue WHERE art = 'login_angriff'")->fetchColumn() === 1, 'Login-Warnung');
require_once $root . '/inc/admin/versionen_card.php';
$db->exec('DELETE FROM gp_queue'); $db->exec('DELETE FROM gp_throttle');
ver_log_security(array_key_first(VER_CARD_TOOLS), '9.9.9');
t((int)$db->query("SELECT COUNT(*) FROM gp_queue WHERE art = 'update_da'")->fetchColumn() === 1, 'Sicherheitsupdate meldet an GhostPush');
require_once $root . '/inc/modules/status.php';
$db->exec('DELETE FROM gp_queue'); $db->exec('DELETE FROM gp_throttle');
st_task(fn($u) => [500, ''], fn() => null, fn() => true);
st_task(fn($u) => [200, '{"ok":true}'], fn() => null, fn() => true);
$arts = $db->query("SELECT art, ref FROM gp_queue ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
t(in_array('dienst_ok', array_column($arts, 'art'), true), 'Status-Seite: Wechsel wird gemeldet (' . count($arts) . ')');

// ---- ohne Datenbank
$db->exec('DELETE FROM gp_queue'); gpush_cache_write(); $NTFY['sent'] = [];
$n1 = gpush_melden_ohne_db('dienst_aus', 'datenbank');
t($n1 >= 1 && $NTFY['sent'][0]['message'] === 'Datenbank ist ausgefallen.' && gpush_melden_ohne_db('dienst_aus', 'datenbank') === 0, 'Datenbank weg: direkt zugestellt, höchstens alle 15 min');
t(gpush_melden_ohne_db('dienst_ok', 'bot') === 0 && gpush_melden_ohne_db('test', '') === 0, '… nur dringende Arten');

rmrf($tmp);
ob_end_flush();
echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
