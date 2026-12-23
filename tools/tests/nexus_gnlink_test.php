<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für „Mit GhostID verbinden“ (Besitzerin 2026-12-11): Nexus-Konto nur noch über die GhostID (act=link_gn,
 * Bearer gno_ der eingebauten App), Bio-Prüfung abgeschaltet (410), eine GhostID je VRChat-Konto (vrc_save_account),
 * Altbestand mit doppelten Verbindungen (Liste + „Verbindung lösen“ nur Besitzerin/RootAdmin mit Step-up), nie 18+ über link_gn.
 * Nur Attrappen: Wegwerf-Ordner, Test-Konten, Test-Token – keine echten Konten, kein Netz außer 127.0.0.1.
 *   php tools/tests/nexus_gnlink_test.php            (SQLite)
 *   php my.php tools/tests/nexus_gnlink_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/webauthn.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/oauth.php';
require_once $root . '/inc/modules/webapi.php';
require_once $root . '/inc/admin/nexus_tabs.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rl_reset(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nx = nx_db(); $vdb = vrc_db();
if (db_is_mysql()) { foreach (['nexus_accounts', 'nexus_devices', 'nexus_codes'] as $tb) $nx->exec('DELETE FROM ' . $tb); $vdb->exec('DELETE FROM accounts'); }
acc_schema(); wa_schema(); oa_schema();
set_setting('discord_nsfw_off', '');
$one = function (PDO $d, string $sql, array $p = []) { $s = $d->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$tag = bin2hex(random_bytes(3));
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, 0, 12);
$V = ['ann' => $vid('a'), 'bob' => $vid('b'), 'cat' => $vid('c'), 'dup' => $vid('d'), 'ban' => $vid('e'), 'adult' => $vid('f')];
$PW = 'Test-Passwort-123!';
// VRChat-Attrappe (eigene Sitzung, GET /auth/user): Datei, damit auch der Test-Server sie sieht. Wert "auth" = Sitzung abgelaufen, "net" = Netzfehler
$vrc = [];
$saveVrc = function () use (&$vrc, $tmp) { file_put_contents($tmp . '/vrc.json', json_encode($vrc)); };
$GLOBALS['__nx_vrc_mock'] = function (string $who, string $path) use (&$vrc) {
    $v = $vrc[$who . $path] ?? 'auth';
    if ($v === 'auth') throw new VrcAuthError('abgelaufen');
    if ($v === 'net') throw new RuntimeException('Netzfehler');
    return $v;
};
$roleU = (int)$db->query('SELECT id FROM roles WHERE is_system = 0 ORDER BY id LIMIT 1')->fetchColumn() ?: 2;
$owner = auth_account(); if (!$owner) { auth_create('glown' . $tag, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$U = [];
foreach (['ann', 'bob', 'cat', 'novrc', 'dup1', 'dup2', 'ban', 'adult', 'off', 'adm', 'sup'] as $k) $U[$k] = auth_create('gl' . $k . $tag, $PW, in_array($k, ['adm', 'sup'], true) ? 1 : $roleU);
file_put_contents(SV_SUPERUSERS_FILE, 'gl' . 'sup' . $tag . "\n");

// ---------- 3: eine GhostID je VRChat-Konto ----------
vrc_save_account($U['ann'], ['id' => $V['ann'], 'displayName' => 'Ann'], ['auth' => 'test']);
vrc_save_account($U['ann'], ['id' => $V['ann'], 'displayName' => 'Ann neu'], ['auth' => 'test2']);
t(vrc_account($U['ann'])['display_name'] === 'Ann neu', 'vrc_save_account: dasselbe Konto darf sich neu verbinden (' . $engine . ')');
t(throws(fn() => vrc_save_account($U['bob'], ['id' => $V['ann'], 'displayName' => 'Fremd'], ['auth' => 'x']), '/schon mit einer anderen GhostID/'), 'vrc_save_account: VRChat-ID an einem anderen Konto → deutsche Ablehnung');
t(throws(fn() => vrc_save_account($U['bob'], ['id' => strtoupper($V['ann']), 'displayName' => 'Fremd'], ['auth' => 'x']), '/Pro VRChat-Konto/'), 'vrc_save_account: auch bei anderer Groß-/Kleinschreibung');
t(vrc_account($U['bob']) === null && vrc_account($U['ann'])['display_name'] === 'Ann neu' && vrc_users_for($V['ann']) === [$U['ann']], 'nichts überschrieben, nichts angelegt');
vrc_save_account($U['bob'], ['id' => $V['bob'], 'displayName' => 'Bob'], ['auth' => 'x']);
vrc_save_account($U['bob'], ['id' => $V['cat'], 'displayName' => 'Bob2'], ['auth' => 'x']);   // eigenes Konto wechseln geht
t(vrc_users_for($V['bob']) === [] && vrc_users_for($V['cat']) === [$U['bob']], 'Wechsel auf ein anderes, freies VRChat-Konto geht');
vrc_save_account($U['bob'], ['id' => $V['bob'], 'displayName' => 'Bob'], ['auth' => 'x']);
foreach (['cat', 'ban', 'adult'] as $k) vrc_save_account($U[$k], ['id' => $V[$k], 'displayName' => ucfirst($k)], ['auth' => 'x']);
vrc_save_account($U['off'], ['id' => $vid('9'), 'displayName' => 'Off'], ['auth' => 'x']);
// Altbestand: dieselbe ID an zwei Konten (vor der Regel entstanden) – direkt in die Tabelle
vrc_save_account($U['dup1'], ['id' => $V['dup'], 'displayName' => 'Dup'], ['auth' => 'x']);
$vdb->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, avatar, cookies, me_json, connected_at) VALUES (?, ?, ?, \'\', ?, \'{}\', ?)')->execute([$U['dup2'], strtoupper($V['dup']), 'Dup alt', vrc_encrypt(['auth' => 'y']), time() - 86400]);
$d = vrc_duplicates();
t(count($d) === 1 && ($d[$V['dup']] ?? []) === [$U['dup1'], $U['dup2']], 'vrc_duplicates: Altbestand mit doppelter ID erkannt (Groß/klein egal)');
t(throws(fn() => vrc_save_account($U['dup1'], ['id' => $V['dup'], 'displayName' => 'Dup'], ['auth' => 'x']), '/anderen GhostID/'), 'bei Altbestand-Doppelten: auch erneutes Speichern abgelehnt, nichts überschrieben');

// ---------- Test-Token (wie oa_token sie anlegt) ----------
$app = oa_app_by_client(OA_APPS_CLIENT);
$db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created) VALUES (0, ?, ?, \'\', ?, \'\', ?)')->execute(['Fremde App', 'gnc_' . bin2hex(random_bytes(12)), '["https://x.example/cb"]', time()]);
$other = (int)$db->lastInsertId();
$mkkey = function (int $uid, string $prefix, string $scopes, ?int $appId) use ($db) {
    $k = $prefix . bin2hex(random_bytes(20));
    $db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$uid, 'Test', substr($k, 0, 10), hash('sha256', $k), $scopes, time()]);
    $kid = (int)$db->lastInsertId();
    if ($appId) $db->prepare('INSERT INTO oauth_grants (user_id, app_id, key_id, scopes, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $appId, $kid, $scopes, time()]);
    return $k;
};
$K = [];
foreach (['ann', 'bob', 'novrc', 'dup1', 'ban', 'adult', 'off'] as $k) $K[$k] = $mkkey($U[$k], 'gno_', 'read,admin', (int)$app['id']);
$K['revoked'] = $mkkey($U['ann'], 'gno_', 'read', (int)$app['id']); oa_revoke_token($K['revoked']);
$K['foreign'] = $mkkey($U['ann'], 'gno_', 'read', $other);
$K['gnk'] = $mkkey($U['ann'], 'gnk_', 'read', null);
$K['noread'] = $mkkey($U['ann'], 'gno_', 'community', (int)$app['id']);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['off']]);
nx_account_ensure($V['ban'], 'Ban', 'Test'); $nx->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$V['ban']]);
nx_account_ensure($V['adult'], 'Adult', 'Test');
$nx->prepare("UPDATE nexus_accounts SET age_status = '18+', age_checked = ?, age_until = ?, age_src = 'web' WHERE vrc_id = ?")->execute([time(), time() + 30 * 86400, $V['adult']]);
$adultBefore = nx_account($V['adult']);
$tokOld = nx_device_token($V['adult'], 'Alt-Gerät');   // schon ausgegebenes Geräte-Token (früher über die Bio verbunden)
t(in_array('gn_uid', db_columns($nx, 'nexus_devices'), true) && (int)$one($nx, 'SELECT gn_uid FROM nexus_devices WHERE token_hash = ?', [hash('sha256', $tokOld)]) === 0, 'Migration 24: Spalte gn_uid (alte Geräte 0)');
foreach (['ann', 'bob', 'dup1', 'ban', 'adult', 'off'] as $k) $vrc['self:' . $U[$k] . '/auth/user'] = ['id' => $k === 'off' ? $vid('9') : ($k === 'dup1' ? $V['dup'] : $V[$k])];
$saveVrc();

// ---------- HTTP ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__nx_vrc_mock"] = function ($who, $path) { $m = json_decode(file_get_contents(' . var_export($tmp . '/vrc.json', true) . '), true); $v = $m[$who . $path] ?? "auth"; if ($v === "auth") throw new VrcAuthError("abgelaufen"); if ($v === "net") throw new RuntimeException("Netzfehler"); return $v; };'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if (ltrim($u, "/") !== "nexusacct.php") { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/nexusacct.php"; require "nexusacct.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $q, array $body, ?string $bearer = null): array {
    global $port;
    rl_reset();
    $ch = curl_init('http://127.0.0.1:' . $port . '/nexusacct.php?' . $q);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $bearer !== null ? ['Authorization: Bearer ' . $bearer] : [])]);
    $raw = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'json' => json_decode($raw, true) ?: [], 'raw' => $raw];
}
$link = fn(?string $bearer, string $vrc, string $dev = 'Test-PC') => req('act=link_gn', ['vrc_id' => $vrc, 'device' => $dev], $bearer);
$devs = fn(string $v) => (int)$one($nx, 'SELECT COUNT(*) FROM nexus_devices WHERE vrc_id = ?', [$v]);
try {
    // ok
    $r = $link($K['ann'], $V['ann'], 'Ann-PC');
    t($r['code'] === 200 && preg_match('/^[0-9a-f]{64}$/', (string)($r['json']['token'] ?? '')) && ($r['json']['account']['vrc_id'] ?? '') === $V['ann'], 'link_gn: gno_ der App + passende VRChat-ID → Geräte-Token + Konto');
    t(empty($r['json']['account']['verified18']) && empty($r['json']['account']['nsfw_on']) && !nx_verified18(nx_account($V['ann'])), 'link_gn vergibt kein 18+');
    $tokAnn = (string)($r['json']['token'] ?? '');
    t(nx_auth($tokAnn)['vrc_id'] === $V['ann'] && $devs($V['ann']) === 1 && nx_account($V['ann'])['display_name'] === 'Ann neu', 'Token gültig, Name aus dem verbundenen VRChat-Konto, ein Gerät');
    t((int)$one($db, "SELECT COUNT(*) FROM audit_log WHERE action = 'Nexus: Gerät verbunden (GhostNode)' AND user_id = ?", [$U['ann']]) === 1, 'Audit-Eintrag beim Benutzer des Tokens');
    t(!str_contains((string)$one($db, "SELECT detail FROM audit_log WHERE action = 'Nexus: Gerät verbunden (GhostNode)' ORDER BY id DESC LIMIT 1"), 'gno_'), 'Token steht nicht im Protokoll');
    $r = $link($K['ann'], strtoupper($V['ann']), 'Ann-Laptop');
    t($r['code'] === 200 && $devs($V['ann']) === 2, 'Abgleich ohne Rücksicht auf Groß-/Kleinschreibung; zweites Gerät');
    // falsche VRChat-ID
    $r = $link($K['ann'], $V['bob']);
    t($r['code'] === 409 && !isset($r['json']['token']) && !empty($r['json']['mismatch']) && str_contains((string)$r['json']['error'], $V['bob']) && str_contains((string)$r['json']['error'], $V['ann']) && str_contains((string)$r['json']['error'], 'Ann neu'),
      'falsche vrc_id → 409, Meldung nennt beide Konten, kein Token');
    t(nx_account($V['bob']) === null && $devs($V['bob']) === 0, 'fremde ID: kein Konto, kein Gerät angelegt');
    $r = $link($K['ann'], 'usr_kaputt');
    t($r['code'] === 409 && !isset($r['json']['token']), 'ungültige vrc_id → kein Token');
    // kein VRChat verbunden
    $r = $link($K['novrc'], $V['cat']);
    t($r['code'] === 409 && !empty($r['json']['need_vrc']) && ($r['json']['url'] ?? '') === 'nexus.php' && str_contains((string)$r['json']['error'], 'Dashboard → VRC Nexus → mit VRChat anmelden') && !isset($r['json']['token']), 'kein VRChat-Konto verbunden → Hinweis mit Link');
    // Token-Fälle
    $r = $link(null, $V['ann']);
    t($r['code'] === 401 && !empty($r['json']['gn_login']) && !isset($r['json']['token']), 'ohne Token → 401 (gn_login)');
    $r = $link($K['revoked'], $V['ann']);
    t($r['code'] === 401 && !empty($r['json']['gn_login']) && !isset($r['json']['token']), 'widerrufenes Token → 401');
    $r = $link('gno_' . str_repeat('0', 40), $V['ann']);
    t($r['code'] === 401 && !isset($r['json']['token']), 'unbekanntes Token → 401');
    $r = $link('gno_kaputt', $V['ann']);
    t($r['code'] === 401 && !isset($r['json']['token']), 'kaputtes Token → 401');
    $r = $link($K['foreign'], $V['ann']);
    t($r['code'] === 403 && !isset($r['json']['token']) && str_contains((string)$r['json']['error'], 'fremden App'), 'Token einer fremden OAuth-App → 403');
    $r = $link($K['gnk'], $V['ann']);
    t($r['code'] === 403 && !isset($r['json']['token']), 'eigener API-Schlüssel (gnk_) → 403');
    $r = $link($K['noread'], $V['ann']);
    t($r['code'] === 403 && !isset($r['json']['token']) && str_contains((string)$r['json']['error'], '„Lesen“'), 'Token ohne Recht „read“ → 403');
    $r = $link($K['off'], $vid('9'));
    t($r['code'] === 403 && !isset($r['json']['token']), 'gesperrtes GhostID → 403');
    t($devs($V['ann']) === 2, 'keiner der Fehlversuche hat ein Gerät angelegt');
    t((int)$one($nx, 'SELECT COUNT(*) FROM nexus_devices WHERE vrc_id = ? AND gn_uid = ?', [$V['ann'], $U['ann']]) === 2, 'link_gn merkt die GhostID am Gerät (gn_uid)');
    // M1: VRChat-Sitzung wird live geprüft
    $vrc['self:' . $U['ann'] . '/auth/user'] = 'auth'; $saveVrc();
    $r = $link($K['ann'], $V['ann']);
    t($r['code'] === 409 && !empty($r['json']['need_vrc']) && str_contains((string)$r['json']['error'], 'neu mit VRChat an') && !isset($r['json']['token']), 'abgelaufene VRChat-Sitzung → 409 „neu mit VRChat anmelden“, kein Token');
    $vrc['self:' . $U['ann'] . '/auth/user'] = ['id' => $V['bob']]; $saveVrc();
    $r = $link($K['ann'], $V['ann']);
    t($r['code'] === 409 && !empty($r['json']['need_vrc']) && !isset($r['json']['token']), 'Sitzung gehört zu einer anderen VRChat-ID → 409, kein Token');
    $vrc['self:' . $U['ann'] . '/auth/user'] = 'net'; $saveVrc();
    $r = $link($K['ann'], $V['ann']);
    t($r['code'] === 503 && !isset($r['json']['token']), 'VRChat nicht erreichbar → 503, kein Token');
    t($devs($V['ann']) === 2, 'ohne gültige Sitzung kein weiteres Gerät');
    $vrc['self:' . $U['ann'] . '/auth/user'] = ['id' => strtoupper($V['ann'])]; $saveVrc();
    // gesperrtes Nexus-Konto
    $r = $link($K['ban'], $V['ban']);
    t($r['code'] === 403 && !isset($r['json']['token']) && str_contains((string)$r['json']['error'], 'gesperrt') && $devs($V['ban']) === 0, 'gesperrtes Nexus-Konto → 403, kein Token');
    // Doppelte
    $r = $link($K['dup1'], $V['dup']);
    t($r['code'] === 409 && !empty($r['json']['ambiguous']) && !isset($r['json']['token']) && nx_account($V['dup']) === null, 'VRChat-ID an mehreren GhostIDs → 409, kein Konto, kein Token');
    // bestehende Freigabe bleibt unverändert, altes Geräte-Token bleibt gültig
    $r = $link($K['adult'], $V['adult']);
    $after = nx_account($V['adult']);
    t($r['code'] === 200 && !empty($r['json']['account']['verified18']) && $after['age_until'] == $adultBefore['age_until'] && $after['age_src'] === 'web' && (int)$after['nsfw_on'] === 0, 'bestehende 18+-Freigabe bleibt wie sie war (nichts neu vergeben, NSFW bleibt aus)');
    t(nx_auth($tokOld)['vrc_id'] === $V['adult'], 'schon ausgegebene Geräte-Tokens bleiben gültig');
    $r = req('a=me', ['token' => $tokOld]);
    t($r['code'] === 200 && ($r['json']['account']['vrc_id'] ?? '') === $V['adult'], 'HTTP a=me mit altem Geräte-Token geht');
    // alte Wege → 410
    foreach ([['act=link_start', []], ['act=link_finish', ['code' => 'GN-AAAAAA']], ['a=code', []], ['a=verify', []]] as [$q, $b]) {
        $r = req($q, ['vrc_id' => $V['cat'], 'device' => 'x'] + $b);
        t($r['code'] === 410 && !empty($r['json']['update_required']) && str_contains((string)$r['json']['error'], 'Mit GhostID verbinden') && !isset($r['json']['token']), $q . ' → 410 mit deutschem Hinweis');
    }
    t((int)$one($nx, 'SELECT COUNT(*) FROM nexus_codes WHERE vrc_id = ?', [$V['cat']]) === 0, 'alte Wege legen keine Codes mehr an');
    // Bremse je Konto
    $codes = [];
    for ($i = 0; $i < 8; $i++) {   // ohne rl_reset zwischen den Versuchen
        $ch = curl_init('http://127.0.0.1:' . $port . '/nexusacct.php?act=link_gn');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['vrc_id' => $V['bob'], 'device' => 'x']), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $K['bob']]]);
        curl_exec($ch); $codes[] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    }
    t(in_array(429, $codes, true) && $codes[0] === 200, 'Bremse: zu viele Versuche → 429 (' . implode(',', $codes) . ')');
} finally {
    proc_terminate($proc);
}

// ---------- Verwaltung: Doppelte lösen ----------
$uOwner = user_load((int)$owner['id']); $uAdm = user_load($U['adm']); $uSup = user_load($U['sup']);
$html = admin_nexus_dup_panel($uAdm);
t(str_contains($html, $V['dup']) && str_contains($html, 'gldup1' . $tag) && !str_contains($html, 'nx_vrc_unlink') && str_contains($html, 'nur die Besitzerin und RootAdmin'), 'Liste der Doppelten: für normale Admins sichtbar, ohne Knopf');
$html = admin_nexus_dup_panel($uOwner);
t(str_contains($html, 'nx_vrc_unlink') && !str_contains($html, 'name="password"'), 'Besitzerin: Knopf „Verbindung lösen“ ohne Passwort-/2FA-Felder (2026-12-19)');
t(throws(fn() => admin_nexus_post('nx_vrc_unlink', ['vrc_id' => $V['dup'], 'user_id' => $U['dup2']]), '/Besitzerin oder RootAdmin/') && count(vrc_users_for($V['dup'])) === 2, 'ohne Anmeldung / normaler Admin: abgelehnt');
t(throws(fn() => admin_nexus_vrc_unlink($uAdm, ['vrc_id' => $V['dup'], 'user_id' => $U['dup2']]), '/Besitzerin oder RootAdmin/'), 'weiterer Administrator: abgelehnt');
t(throws(fn() => admin_nexus_vrc_unlink($uOwner + ['preview' => ['role' => 'x']], ['vrc_id' => $V['dup'], 'user_id' => $U['dup2']]), '/Besitzerin oder RootAdmin/'), '„Ansicht als Rolle“: abgelehnt');
t(throws(fn() => admin_nexus_vrc_unlink($uOwner, ['vrc_id' => $V['dup'], 'user_id' => $U['dup2']]), '/ohne zweiten Faktor|Zwei-Faktor/') && count(vrc_users_for($V['dup'])) === 2, 'Besitzerin ohne 2FA-Anmeldung: abgelehnt');
t(throws(fn() => admin_nexus_vrc_unlink($uOwner, ['vrc_id' => $V['ann'], 'user_id' => $U['ann']]), '/nicht mehr\) doppelt/') && vrc_account($U['ann']) !== null, 'nicht doppelte ID: nichts gelöst');
require_once $root . '/inc/modules/gcprivacy.php';
gp_put($U['dup2'], $V['dup'], 'log_on', '1');   // GhostCommunity-Einwilligung aus der Zeit vor der Doppel-Verbindung
test_2fa_session((int)(int)$uSup['id']);
$msg = admin_nexus_vrc_unlink($uSup, ['vrc_id' => $V['dup'], 'user_id' => $U['dup2']]);
t(str_contains($msg, 'gelöst') && vrc_users_for($V['dup']) === [$U['dup1']] && vrc_account($U['dup1']) !== null && vrc_duplicates() === [], 'RootAdmin mit 2FA-Anmeldung: Verbindung gelöst, die andere bleibt');
t(!array_filter(gp_account_rows($U['dup2']), fn($r) => $r['k'] === 'log_on'), 'Verbindung gelöst → Einwilligung des gelösten Kontos sofort beendet (gp_settle)');
t((int)$one($db, "SELECT COUNT(*) FROM audit_log WHERE action = 'Nexus: doppelte VRChat-Verbindung gelöst' AND level = 'security'") === 1 && (int)$one($db, "SELECT COUNT(*) FROM audit_log WHERE action = 'Nexus: VRChat-Verbindung lösen abgelehnt'") >= 2, 'Audit: gelöst + abgelehnte Versuche');
t(admin_nexus_dup_panel($uOwner) === '', 'keine Doppelten mehr → keine Liste');
t(throws(fn() => admin_nexus_vrc_unlink($uSup, ['vrc_id' => $V['dup'], 'user_id' => $U['dup1']]), '/nicht mehr\) doppelt/') && vrc_account($U['dup1']) !== null, 'letzte Verbindung lässt sich hier nicht lösen');
// danach klappt „Mit GhostID verbinden“ (in-process, gleiche Prüfung)
rl_reset();
$krow = $db->prepare('SELECT * FROM api_keys WHERE key_hash = ?'); $krow->execute([hash('sha256', $K['dup1'])]); $krow = $krow->fetch(PDO::FETCH_ASSOC); $krow['scopes'] = explode(',', (string)$krow['scopes']);
$r = nx_link_gn([$krow, user_load($U['dup1'])], $V['dup'], 'PC');
t((bool)preg_match('/^[0-9a-f]{64}$/', $r['token']) && !$r['account']['verified18'], 'nach dem Lösen: Verbinden geht');
t(throws(fn() => nx_link_gn(null, $V['dup']), '/GhostID anmelden/'), 'nx_link_gn ohne Schlüssel → Fehler');

// ---------- M2: Widerruf der über GhostID verbundenen Geräte ----------
$tokAnnGn = nx_device_token($V['ann'], 'GN', $U['ann']); $tokAnnOld = nx_device_token($V['ann'], 'Alt');
t(nx_auth($tokAnnGn)['vrc_id'] === $V['ann'], 'GN-Gerät gültig, solange Konto aktiv und verbunden');
vrc_disconnect($U['ann'], false);
t(throws(fn() => nx_auth($tokAnnGn), '/Nicht angemeldet/') && nx_auth($tokAnnOld)['vrc_id'] === $V['ann'] && (int)$one($nx, 'SELECT COUNT(*) FROM nexus_devices WHERE gn_uid = ?', [$U['ann']]) === 0, 'VRChat selbst getrennt → GN-Geräte widerrufen, alte Geräte (gn_uid 0) bleiben');
// Prüfung beim Benutzen: Konto gesperrt (egal über welche Stelle) → Gerät weg
vrc_save_account($U['ann'], ['id' => $V['ann'], 'displayName' => 'Ann'], ['auth' => 'x']);
$t1 = nx_device_token($V['ann'], 'GN', $U['ann']);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['ann']]);
t(throws(fn() => nx_auth($t1), '/Nicht angemeldet/') && (int)$one($nx, 'SELECT COUNT(*) FROM nexus_devices WHERE token_hash = ?', [hash('sha256', $t1)]) === 0, 'GhostID gesperrt → GN-Gerät beim nächsten Aufruf ungültig und gelöscht');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$U['ann']]);
$t2 = nx_device_token($V['ann'], 'GN', $U['ann']);
t(vrc_nexus_revoke_gn($U['ann']) === 1 && throws(fn() => nx_auth($t2)) && nx_auth($tokAnnOld)['vrc_id'] === $V['ann'], 'vrc_nexus_revoke_gn (Sperren/Löschen/Bann): nur GN-Geräte des Kontos');
// Wechsel auf ein anderes VRChat-Konto → GN-Geräte des alten widerrufen
$t3 = nx_device_token($V['ann'], 'GN', $U['ann']);
vrc_save_account($U['ann'], ['id' => $vid('7'), 'displayName' => 'Ann2'], ['auth' => 'x']);
t(throws(fn() => nx_auth($t3)), 'VRChat-Konto gewechselt → GN-Geräte des alten widerrufen');
vrc_save_account($U['ann'], ['id' => $V['ann'], 'displayName' => 'Ann'], ['auth' => 'x']);
// Sperren über die Web-API / Bann rufen den Widerruf auf (Quelltext-Prüfung der Stellen)
foreach (['admin.php' => 2, 'inc/modules/webapi.php' => 1, 'inc/modules/bans.php' => 1] as $f => $min)
    t(substr_count((string)file_get_contents($root . '/' . $f), 'vrc_nexus_revoke_gn(') >= $min, $f . ': Sperren widerruft GN-Geräte');
// Löschen: der gemeinsame Weg entfernt alle Geräte-Zeilen dieses Kontos
t(str_contains((string)file_get_contents($root . '/inc/modules/konto_loeschen.php'), "['u', 'gn_uid', null]"), 'Konto löschen entfernt GN-Geräte');
// Lösen einer Doppelten widerruft die GN-Geräte des gelösten Kontos (G2: nur genau diese Zeile)
$vdb->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, avatar, cookies, me_json, connected_at) VALUES (?, ?, ?, \'\', ?, \'{}\', ?)')->execute([$U['dup2'], $V['dup'], 'Dup alt', vrc_encrypt(['auth' => 'y']), time()]);
$tD1 = nx_device_token($V['dup'], 'GN1', $U['dup1']); $tD2 = nx_device_token($V['dup'], 'GN2', $U['dup2']);
admin_nexus_vrc_unlink($uSup, ['vrc_id' => $V['dup'], 'user_id' => $U['dup2']]);
t(throws(fn() => nx_auth($tD2)) && nx_auth($tD1)['vrc_id'] === $V['dup'], 'Verbindung gelöst → nur die GN-Geräte des gelösten Kontos widerrufen');
$vdb->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, avatar, cookies, me_json, connected_at) VALUES (?, ?, ?, \'\', ?, \'{}\', ?)')->execute([$U['dup2'], $V['dup'], 'Dup alt', vrc_encrypt(['auth' => 'y']), time()]);
$vdb->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$vid('6'), $U['dup2']]);   // Zeile hat sich inzwischen geändert
t(throws(fn() => admin_nexus_vrc_unlink($uSup, ['vrc_id' => $V['dup'], 'user_id' => $U['dup2']]), '/nicht mehr\) doppelt|geändert/') && vrc_account($U['dup2'])['vrc_id'] === $vid('6'), 'G2: fremde/inzwischen geänderte Zeile wird nicht gelöscht');

// ---------- G1: gleichzeitiges Speichern ----------
$GLOBALS['__vrc_save_race'] = function (string $v) use ($vdb, $U, $vid) { $vdb->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, avatar, cookies, me_json, connected_at) VALUES (?, ?, \'R\', \'\', ?, \'{}\', ?)')->execute([$U['novrc'], $v, vrc_encrypt([]), time()]); };
$before = vrc_account($U['cat']);
t(throws(fn() => vrc_save_account($U['cat'], ['id' => $vid('5'), 'displayName' => 'Neu'], ['auth' => 'z']), '/anderen GhostID/'), 'Rennen: anderes Konto speichert dieselbe ID gleichzeitig → Ablehnung');
$after = vrc_account($U['cat']);
t($after['vrc_id'] === $before['vrc_id'] && $after['display_name'] === $before['display_name'] && $after['cookies'] === $before['cookies'], 'Rennen: eigene Zeile auf den alten Stand zurückgesetzt');
$vdb->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$U['novrc']]);
t(throws(fn() => vrc_save_account($U['adm'], ['id' => $vid('4'), 'displayName' => 'Neu'], ['auth' => 'z'])) && vrc_account($U['adm']) === null && vrc_users_for($vid('4')) === [$U['novrc']], 'Rennen ohne vorherige Verbindung: eigene Zeile entfernt, nur die andere bleibt');
unset($GLOBALS['__vrc_save_race']);
// Nachprüfung (mittel): abgelaufene VRChat-Sitzung der Webseite (Zeile weg) meldet Geräte nicht ab – ein ANDERES Konto an der ID schon
$vX = $vid('e'); $vdb->prepare('DELETE FROM accounts WHERE user_id IN (?, ?)')->execute([$U['cat'], $U['ban']]);
t(nx_gn_device_ok($U['cat'], $vX) && nx_gn_device_ok(0, $vX), 'Gerät bleibt gültig, wenn die VRChat-Verbindung nur abgelaufen ist (ID an keinem Konto)');
vrc_save_account($U['ban'], ['id' => $vX, 'displayName' => 'Andere'], ['auth' => 'x']);
t(!nx_gn_device_ok($U['cat'], $vX) && nx_gn_device_ok($U['ban'], $vX), 'Gerät ungültig, sobald die VRChat-ID an einem anderen Konto hängt');
$GLOBALS['__vrc_save_race'] = 'phpinfo';
t(!throws(fn() => vrc_save_account($U['ban'], ['id' => $vX, 'displayName' => 'Andere'], ['auth' => 'x'])), 'Test-Haken: nur Closure, kein Funktionsname');
unset($GLOBALS['__vrc_save_race']);

echo ($fails ? "✖ $fails von $n fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
if ($fails) echo @file_get_contents($tmp . '/srv.log');
exit($fails ? 1 : 0);
