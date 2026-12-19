<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Web-API-Endpunkte des Xeneon-Edge-Widgets (inc/modules/webapi.php): GET admin/safety, POST admin/panic (nur EINschalten),
 * Scope „admin.panic“ (vergibt nur die Besitzerin mit Passwort + 2FA in der Zentrale), Rate-Limit, Audit ohne Schlüssel, CORS und Doku.
 * Nur Attrappen: Wegwerf-Ordner, eigene Testkonten, kein Bot (botlink nicht eingerichtet), kein Server-Agent.
 *   php tools/tests/webapi_panic_test.php            (SQLite)
 *   php tools/ci/my.php tools/tests/webapi_panic_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnwap-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.77'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/webauthn.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/webapi.php';
require_once $root . '/inc/modules/oauth.php';
require_once $root . '/inc/modules/webapi_docs.php';
require_once $root . '/inc/admin/admindev_tab.php';
require_once $root . '/inc/core/backup.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
acc_schema();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
foreach (['discord_nsfw_off' => '', 'maintenance' => '0', 'maintenance_from' => '', 'maintenance_until' => '', 'server_stepup' => '0'] as $k => $v) set_setting($k, $v);

// ---------- Konten + Schlüssel ----------
$PW = 'Test-Passwort-123!'; $SECRET = 'JBSWY3DPEHPK3PXP';
$sfx = bin2hex(random_bytes(2));
$mkrole = function (array $perms) use ($db, $sfx) { $db->prepare('INSERT INTO roles (name, is_system) VALUES (?, 0)')->execute(['WP' . $sfx . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$owner = auth_create('own' . $sfx, $PW, 1, 'Besitzerin');
$rAdm = $mkrole(['admin.access', 'system.manage']);
$rNone = $mkrole(['calendar.view']);
$adm = auth_create('adm' . $sfx, $PW, $rAdm);
$root2 = auth_create('rt' . $sfx, $PW, $rAdm);
$plain = auth_create('pl' . $sfx, $PW, $rNone);
$no2fa = auth_create('nf' . $sfx, $PW, $rAdm);
foreach ([$owner, $adm, $root2, $plain] as $id) totp_enable($id, $SECRET);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\nrt$sfx\n");
t(roles_is_owner(user_load($owner)) && !roles_is_owner(user_load($root2)) && sv_is_superuser(user_load($root2)), 'Besitzerin und RootAdmin erkannt');

$kAdm = wa_create($adm, 'Edge', ['read', 'admin']);
$kPlainAdm = wa_create($plain, 'Kein Admin', ['admin']);
$kNf = wa_create($no2fa, 'Ohne 2FA', ['admin']);
$kRead = wa_create($adm, 'Nur lesen', ['read']);
$kid = fn(string $k) => (int)$one('SELECT id FROM api_keys WHERE key_hash = ?', [hash('sha256', $k)]);
$scopesOf = fn(string $k) => explode(',', (string)$one('SELECT scopes FROM api_keys WHERE key_hash = ?', [hash('sha256', $k)]));

// ---------- Scope nie über normale Wege ----------
t(!isset(WA_SCOPES[WA_PANIC_SCOPE]), 'admin.panic steht nicht in WA_SCOPES (Formular, OAuth, OIDC bieten ihn nie an)');
$kTry = wa_create($adm, 'Versuch', ['admin', 'admin.panic']);
t(!in_array('admin.panic', $scopesOf($kTry), true) && in_array('admin', $scopesOf($kTry), true), 'wa_create filtert admin.panic heraus (api.php-Formular)');
t(array_values(array_intersect(array_keys(WA_SCOPES), preg_split('/[\s,+]+/', 'read admin.panic'))) === ['read'], 'OAuth-Scope-Liste kennt admin.panic nicht');
$db->prepare('DELETE FROM api_keys WHERE key_hash = ?')->execute([hash('sha256', $kTry)]);

// ---------- Aufruf-Hilfe (wie api.php) ----------
$call = function (string $method, string $path, ?string $key, ?string $body = null): array {
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_API_KEY']);
    if ($key !== null) $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $key;
    $GLOBALS['__wa_test_body'] = $body ?? '';
    try { $k = wa_auth(); return [200, wa_route($method, $path, $k)]; }
    catch (WaError $e) { return [$e->status, ['error' => $e->getMessage()]]; }
    finally { unset($GLOBALS['__wa_test_body']); }
};
$resetRate = function () { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); };

// ---------- GET admin/safety ----------
[$c, $j] = $call('GET', 'admin/safety', null);
t($c === 401, 'safety ohne Schlüssel → 401');
[$c, $j] = $call('GET', 'admin/safety', $kRead);
t($c === 403, 'safety ohne Scope „admin“ → 403');
[$c, $j] = $call('GET', 'admin/safety', $kPlainAdm);
t($c === 403 && str_contains($j['error'], 'admin.access'), 'safety: Konto ohne admin.access → 403');
[$c, $j] = $call('GET', 'admin/safety', $kAdm);
t($c === 200 && array_keys($j) === ['panic', 'maintenance', 'backup', 'can_panic'] && $j['panic'] === false && $j['maintenance'] === false
    && $j['backup'] === ['time' => null, 'ok' => false] && $j['can_panic'] === false, 'safety: Form stimmt, kein Backup → time null, ok false, can_panic false');
set_setting('maintenance', '1');
@mkdir(BACKUP_DIR, 0700, true);
$bf = BACKUP_DIR . '/auto_2026-12-18_031742_abcdef.zip'; file_put_contents($bf, 'x'); touch($bf, time() - 3600); clearstatcache();
[$c, $j] = $call('GET', 'admin/safety', $kAdm);
require_once $root . '/inc/modules/mcpconn_tools.php';
$mb = mccs_backup()['data'];
t($c === 200 && $j['maintenance'] === true && $j['backup']['time'] === date('c', time() - 3600) && $j['backup']['time'] === $mb['latest_web']['time'] && $j['backup']['ok'] === true,
    'safety: Wartung an und Backup-Zeit/ok wie get_backup (mccs_backup)');
touch($bf, time() - 9 * 86400); clearstatcache();
[$c, $j] = $call('GET', 'admin/safety', $kAdm);
t($j['backup']['ok'] === true && mccs_backup()['data']['level'] === 'warn', 'safety: altes Backup = Warnung, ok bleibt true (nur „Problem“ = false)');
set_setting('maintenance', '0');
t(mccs_safety()['data']['panic'] === $j['panic'] && mccs_safety()['data']['maintenance'] === false, 'safety: Werte aus mccs_safety (gleiche Quelle wie get_safety)');

// ---------- POST admin/panic ohne Scope ----------
$resetRate();
[$c, $j] = $call('POST', 'admin/panic', $kAdm, '{"on":true}');
t($c === 403 && str_contains($j['error'], 'admin.panic') && setting('discord_nsfw_off', '') !== '1', 'panic ohne Scope admin.panic → 403, Not-Aus bleibt aus');
[$c] = $call('POST', 'admin/panic', null, '{"on":true}');
t($c === 401, 'panic ohne Schlüssel → 401');

// ---------- Scope-Vergabe: nur Besitzerin mit Step-up ----------
$as = function (int $uid) { auth_start_session(user_load($uid)); current_user(true); test_2fa_off(); return current_user(); };
$auditN = fn(string $a) => (int)$one('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$a]);
$denied0 = $auditN('Web-API: Not-Aus-Recht vergeben abgelehnt');
$meA = $as($adm);
t(throws(fn() => wa_panic_grant($meA, $kid($kAdm), ['password' => $PW, 'code' => totp_code($SECRET, intdiv(time(), 30))]), '/nur die Besitzerin/'), 'Vergabe: Admin → verweigert');
$meR = $as($root2);
t(throws(fn() => wa_panic_grant($meR, $kid($kAdm), ['password' => $PW, 'code' => totp_code($SECRET, intdiv(time(), 30))]), '/nur die Besitzerin/'), 'Vergabe: RootAdmin → verweigert');
t(throws(fn() => admin_admindev_post('wa_panic_grant', ['key' => $kid($kAdm), 'password' => $PW]), '/nur die Besitzerin/'), 'Vergabe über die Zentrale als RootAdmin → verweigert');
// ohne Web-Sitzung der Besitzerin (Bot, API, MCP, Admin-App rufen mit eigenem Kontext): Sitzung gehört jemand anderem
t(throws(fn() => wa_panic_grant(user_load($owner), $kid($kAdm), ['password' => $PW, 'code' => totp_code($SECRET, intdiv(time(), 30))]), '/nur die Besitzerin/'), 'Vergabe ohne Sitzung der Besitzerin (Bot/API/MCP) → verweigert');
$prev = user_load($owner); $prev['preview'] = 1;
t(throws(fn() => wa_panic_grant($prev, $kid($kAdm), []), '/Ansicht als Rolle/'), 'Vergabe während „Ansicht als Rolle“ → verweigert');
t($auditN('Web-API: Not-Aus-Recht vergeben abgelehnt') >= $denied0 + 5 && !in_array('admin.panic', $scopesOf($kAdm), true), 'Verweigerungen im Audit-Log, Scope unverändert');
// API-Weg: ein Schlüssel kann sich das Recht nicht selbst geben (kein Endpunkt)
[$c] = $call('POST', 'admin/keys/panic', $kAdm, '{"id":1}');
t($c === 404, 'kein API-Endpunkt zum Vergeben');

$meO = $as($owner);
t(throws(fn() => wa_panic_grant($meO, $kid($kAdm), []), '/Passwort und 2FA/'), 'Besitzerin ohne Bestätigung → Passwort + 2FA verlangt');
t(throws(fn() => wa_panic_grant($meO, $kid($kAdm), ['password' => 'falsch', 'code' => totp_code($SECRET, intdiv(time(), 30))]), '/falsch/') && !in_array('admin.panic', $scopesOf($kAdm), true), 'Besitzerin mit falschem Passwort → abgelehnt');
t(throws(fn() => wa_panic_grant($meO, $kid($kRead), ['password' => $PW]), '/Admin/'), 'nur Schlüssel mit Scope „admin“');
t(throws(fn() => wa_panic_grant($meO, $kid($kPlainAdm), ['password' => $PW]), '/admin\.access/'), 'nur Konten mit admin.access');
t(throws(fn() => wa_panic_grant($meO, $kid($kNf), ['password' => $PW]), '/Zwei-Faktor/'), 'nur Konten mit 2FA');
$m = admin_admindev_post('wa_panic_grant', ['key' => $kid($kAdm), 'password' => $PW, 'code' => totp_code($SECRET, intdiv(time(), 30) + 1)]);
t(str_contains($m, 'vergeben') && in_array('admin.panic', $scopesOf($kAdm), true) && in_array('admin', $scopesOf($kAdm), true) && $auditN('Web-API: Not-Aus-Recht vergeben') === 1,
    'Besitzerin mit Passwort + 2FA (Zentrale) → Scope vergeben, auditiert');
t(str_contains(wa_panic_grant($meO, $kid($kAdm), []), 'schon'), 'zweite Vergabe: schon vorhanden (keine Doppel-Einträge)');
// Zentrale markiert den Schlüssel
ob_start(); admin_admindev_view(); $html = (string)ob_get_clean();
t(str_contains($html, '🛑 Not-Aus</span> Edge') && str_contains($html, 'Not-Aus-Recht vergeben') && str_contains($html, 'Schlüssel widerrufen'), 'Zentrale (Besitzerin): Schlüssel markiert, Vergabe + Widerruf sichtbar');
$as($adm); ob_start(); admin_admindev_view(); $htmlA = (string)ob_get_clean();
t(str_contains($htmlA, '🛑 Not-Aus</span> Edge') && !str_contains($htmlA, 'Not-Aus-Recht vergeben</button>'), 'Zentrale (Admin): markiert, aber keine Vergabe-Option');

// ---------- safety mit Scope ----------
[$c, $j] = $call('GET', 'admin/safety', $kAdm);
t($c === 200 && $j['can_panic'] === true && $j['panic'] === false, 'safety: can_panic true mit Scope admin.panic + admin.access');

// ---------- panic: Bodies ----------
$resetRate();
foreach (['{"on":false}' => 403, '{"on":"true"}' => 400, '{"on":1}' => 400, '{}' => 400, '' => 400, '[true]' => 400, '{"on":true,"x":1}' => 400, 'kaputt' => 400] as $b => $want) {
    $resetRate();
    [$c, $j] = $call('POST', 'admin/panic', $kAdm, $b);
    t($c === $want && setting('discord_nsfw_off', '') !== '1', 'panic Body ' . ($b === '' ? '(leer)' : $b) . ' → ' . $want . ', Not-Aus bleibt aus');
}
t($auditN('Web-API: Not-Aus aufheben abgelehnt') === 1, 'Versuch {"on":false} steht im Audit-Log');
[$c] = $call('GET', 'admin/panic', $kAdm);
t($c === 404, 'GET admin/panic → kein Endpunkt');

// ---------- panic: wirkt wie die Zentrale ----------
$resetRate();
$z0 = $auditN('18+: Panik – 18+ überall aus (Webseite, Apps, Bot)');
[$c, $j] = $call('POST', 'admin/panic', $kAdm, '{"on":true}');
t($c === 200 && $j['ok'] === true && $j['panic'] === true && $j['already'] === false && setting('discord_nsfw_off', '') === '1', 'panic {"on":true} → Not-Aus an');
t($auditN('18+: Panik – 18+ überall aus (Webseite, Apps, Bot)') === $z0 + 1, 'derselbe Weg wie Zentrale/Admin-App (botlink_nsfw_set, gleicher Audit-Eintrag)');
$row = $db->query("SELECT username, detail, ip, level FROM audit_log WHERE action = 'Web-API: Not-Aus eingeschaltet' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t($row && $row['username'] === 'adm' . $sfx && str_contains($row['detail'], 'Schlüssel #' . $kid($kAdm)) && str_contains($row['detail'], '203.0.113.77') && $row['ip'] === '203.0.113.77' && $row['level'] === 'security',
    'Audit: Schlüssel-Nummer, Konto, IP');
$all = implode("\n", array_map(fn($r) => $r['action'] . ' ' . $r['detail'] . ' ' . $r['agent'], $db->query('SELECT action, detail, agent FROM audit_log')->fetchAll(PDO::FETCH_ASSOC)));
t(!str_contains($all, $kAdm) && !str_contains($all, substr($kAdm, 4, 20)) && !str_contains($all, hash('sha256', $kAdm)), 'Audit enthält weder Schlüssel noch Hash');
[$c, $j] = $call('POST', 'admin/panic', $kAdm, '{"on":true}');
t($c === 200 && $j['already'] === true && $auditN('18+: Panik – 18+ überall aus (Webseite, Apps, Bot)') === $z0 + 1, 'idempotent: zweiter Aufruf ändert nichts, löst nichts erneut aus');
[$c, $j] = $call('GET', 'admin/safety', $kAdm);
t($j['panic'] === true, 'safety meldet panic true');
[$c] = $call('POST', 'admin/panic', $kAdm, '{"on":false}');
t($c === 403 && setting('discord_nsfw_off', '') === '1', 'Aufheben über die API nie (Not-Aus bleibt an)');

// ---------- Rate-Limit ----------
$resetRate();
$codes = [];
for ($i = 0; $i < WA_PANIC_RATE + 2; $i++) { [$c] = $call('POST', 'admin/panic', $kAdm, '{"on":true}'); $codes[] = $c; }
t(count(array_filter($codes, fn($x) => $x === 200)) === WA_PANIC_RATE && end($codes) === 429, 'Rate-Limit: ' . WA_PANIC_RATE . '/min je Schlüssel, danach 429');
$resetRate();

// ---------- Recht entzogen wirkt sofort ----------
set_setting('discord_nsfw_off', '');
$db->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission = 'admin.access'")->execute([$rAdm]);
[$c, $j] = $call('POST', 'admin/panic', $kAdm, '{"on":true}');
t($c === 403 && setting('discord_nsfw_off', '') !== '1', 'Konto verliert admin.access → panic 403');
$db->prepare("INSERT INTO role_permissions (role_id, permission) VALUES (?, 'admin.access')")->execute([$rAdm]);

// ---------- Doppelte Schlüssel: PHP nimmt den letzten Wert – „aufheben“ bleibt trotzdem unmöglich ----------
$resetRate();
[$c] = $call('POST', 'admin/panic', $kAdm, '{"on":true,"on":false}');
t($c === 403 && setting('discord_nsfw_off', '') !== '1', 'panic {"on":true,"on":false} → 403 (letzter Wert zählt), Not-Aus unverändert');
[$c] = $call('POST', 'admin/panic', $kAdm, '{"on":null}');
t($c === 400 && setting('discord_nsfw_off', '') !== '1', 'panic {"on":null} → 400');
[$c] = $call('POST', 'admin/panic', $kAdm, '{"on":[true]}');
t($c === 400 && setting('discord_nsfw_off', '') !== '1', 'panic {"on":[true]} → 400');
foreach (['post', 'PUT', 'PATCH', 'DELETE'] as $mth) { [$c] = $call($mth, 'admin/panic', $kAdm, '{"on":false}'); t($c === 404, 'Methode ' . $mth . ' admin/panic → 404'); }
t(setting('discord_nsfw_off', '') !== '1', 'keine andere Methode löst oder hebt etwas aus');

// ---------- bei jedem Aufruf neu geprüft: 2FA weg, Konto abgelaufen, Dienst-/Bot-Konto → sofort 403 ----------
$resetRate();
$sec0 = (string)$one('SELECT totp_secret FROM users WHERE id = ?', [$adm]);
$db->prepare("UPDATE users SET totp_secret = '' WHERE id = ?")->execute([$adm]);
[$c, $j] = $call('POST', 'admin/panic', $kAdm, '{"on":true}');
t($c === 403 && str_contains($j['error'], 'Zwei-Faktor') && setting('discord_nsfw_off', '') !== '1', 'Konto verliert 2FA → panic 403');
$db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$sec0, $adm]);
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60), $adm]);
[$c, $j] = $call('POST', 'admin/panic', $kAdm, '{"on":true}');
t($c === 403 && str_contains($j['error'], 'abgelaufen') && setting('discord_nsfw_off', '') !== '1', 'Konto abgelaufen → panic 403');
$db->prepare('UPDATE users SET expires_at = NULL WHERE id = ?')->execute([$adm]);
if (!in_array('service_account', db_columns($db, 'users'), true)) $db->exec('ALTER TABLE users ADD COLUMN service_account INTEGER NOT NULL DEFAULT 0');   // Migration 17 (main), hier additiv in der Wegwerf-DB
$db->prepare('UPDATE users SET service_account = 1 WHERE id = ?')->execute([$adm]);
[$c, $j] = $call('POST', 'admin/panic', $kAdm, '{"on":true}');
t($c === 403 && str_contains($j['error'], 'Dienst') && setting('discord_nsfw_off', '') !== '1', 'als Dienst-/Bot-Konto gekennzeichnet → panic 403');
t($auditN('Web-API: Not-Aus abgelehnt') >= 3, 'Ablehnungen im Audit-Log');
$db->prepare('UPDATE users SET service_account = 0 WHERE id = ?')->execute([$adm]);
$resetRate();

// ---------- Test-Hook nur unter PHP_SAPI === 'cli' (nicht cli-server / fpm-fcgi / cgi-fcgi) ----------
$wsrc = (string)file_get_contents($root . '/inc/modules/webapi.php');
t(substr_count($wsrc, "\$GLOBALS['__wa_test_body']") === 3 && str_contains($wsrc, "PHP_SAPI === 'cli' && isset(\$GLOBALS['__wa_test_body']) ? (string)\$GLOBALS['__wa_test_body'] :") && str_contains($wsrc, "PHP_SAPI === 'cli' && isset(\$GLOBALS['__wa_test_body'])"), 'Test-Hook nur mit strengem Vergleich PHP_SAPI === \'cli\'');
$srvDir = $tmp . '/srv'; mkdir($srvDir, 0700);
file_put_contents($srvDir . '/r.php', '<?php define("DATA_DIR", ' . var_export($tmp . '/data2', true) . '); @mkdir(DATA_DIR, 0700, true);'
    . ' require ' . var_export($root . '/inc/core/pages.php', true) . '; require ' . var_export($root . '/inc/modules/webapi.php', true) . ';'
    . ' $GLOBALS["__wa_test_body"] = json_encode(["tokens" => range(1, WA_PRESENCE_MAX + 1)]);'
    . ' try { $r = wa_route("POST", "presence/batch", null); echo PHP_SAPI, "|", count($r["items"]); } catch (WaError $e) { echo PHP_SAPI, "|HOOK"; }');
$port = 0; $sock = @stream_socket_server('tcp://127.0.0.1:0'); if ($sock) { $port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1); fclose($sock); }
$srvOut = '';
if ($port) {
    $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $srvDir], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pp);
    for ($i = 0; $i < 50 && $srvOut === ''; $i++) { usleep(100000); $srvOut = (string)@file_get_contents('http://127.0.0.1:' . $port . '/r.php', false, stream_context_create(['http' => ['method' => 'POST', 'content' => '', 'timeout' => 5, 'ignore_errors' => true]])); }
    proc_terminate($proc); proc_close($proc);
}
t($srvOut === 'cli-server|0', 'php -S (cli-server): Hook greift nicht, Body kommt nur aus php://input (' . $srvOut . ')');

// ---------- Entziehen / Widerrufen ----------
$meR = $as($root2);
t(throws(fn() => admin_admindev_post('wa_panic_delete', ['key' => $kid($kAdm)]), '/Besitzerin/') && in_array('admin.panic', $scopesOf($kAdm), true), 'Fremden Not-Aus-Schlüssel widerrufen als RootAdmin → verweigert');
$meA = $as($adm);
t(str_contains(admin_admindev_post('wa_panic_drop', ['key' => $kid($kAdm)]), 'entzogen') && !in_array('admin.panic', $scopesOf($kAdm), true) && in_array('admin', $scopesOf($kAdm), true), 'eigener Schlüssel: Recht entziehen');
[$c, $j] = $call('GET', 'admin/safety', $kAdm);
t($j['can_panic'] === false, 'nach Entzug: can_panic false');
$meO = $as($owner);
test_2fa_session((int)($owner));
wa_panic_grant($meO, $kid($kAdm), []);
t(str_contains(admin_admindev_post('wa_panic_delete', ['key' => $kid($kAdm)]), 'widerrufen') && $kid($kAdm) === 0, 'Besitzerin widerruft den ganzen Schlüssel');
[$c] = $call('POST', 'admin/panic', $kAdm, '{"on":true}');
t($c === 401, 'widerrufener Schlüssel → 401');

// ---------- Dienst-/Bot-Konto bekommt das Recht nie ----------
$svc = auth_create('svc' . $sfx, $PW, $rAdm);
totp_enable($svc, $SECRET);
$kSvc = wa_create($svc, 'Dienst', ['admin']);
$db->prepare('UPDATE users SET service_account = 1 WHERE id = ?')->execute([$svc]);
t(!in_array($kid($kSvc), array_map(fn($k) => (int)$k['id'], wa_panic_candidates()), true), 'Dienst-/Bot-Konto steht nicht in der Auswahl');
t(throws(fn() => wa_panic_grant($meO, $kid($kSvc), []), '/Dienst/') && !in_array('admin.panic', $scopesOf($kSvc), true), 'Vergabe an Dienst-/Bot-Konto → verweigert');
$db->prepare('UPDATE users SET service_account = 0 WHERE id = ?')->execute([$svc]);
t(in_array($kid($kSvc), array_map(fn($k) => (int)$k['id'], wa_panic_candidates()), true), 'ohne Kennzeichen wieder in der Auswahl');

// ---------- CORS + Doku ----------
$api = (string)file_get_contents($root . '/api.php');
t(str_contains($api, "Access-Control-Allow-Headers: Authorization, X-Api-Key, Content-Type") && str_contains($api, 'Access-Control-Allow-Methods: GET, POST, OPTIONS') && !str_contains($api, 'Access-Control-Allow-Credentials'),
    'CORS: Bearer + JSON-POST ohne Cookies erlaubt (wie vom Widget gebraucht)');
$ad = wad_admin_endpoints();
t(array_map(fn($e) => $e['m'] . ' ' . $e['p'], $ad) === ['GET admin/safety', 'POST admin/panic'] && !array_filter(wad_endpoints(), fn($e) => str_starts_with($e['p'], 'admin')), 'Doku: Admin-Endpunkte getrennt, nicht im öffentlichen Verzeichnis/Spielwiese');
t(str_contains($api, 'wad_admin_endpoints()') && str_contains($api, "in_array('admin.access'"), 'api.php zeigt die Admin-Doku nur Konten mit admin.access');

@array_map('unlink', glob(BACKUP_DIR . '/*') ?: []);
echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
