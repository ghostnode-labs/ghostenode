<?php
/**
 * Tests für die Gameserver-Anbindung (Pelican-Panel): OIDC-Anmeldung mit der GhostID, Panel-App (idempotent), Recht panel.access,
 * Widget „🎮 Gameserver“ (verschlüsselter Schlüssel je Konto, Client-API-Weiterleitung, Start/Stopp nur per POST + gleiche Herkunft + Anmeldung),
 * Admin-Karte. Nur Testdaten und ein Mock-Panel – kein echtes Panel, keine echten Konten.
 *   php tools/tests/pelican_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/pelican_test.php          (dieselben Tests gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpel-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
putenv('PEL_ALLOW_LOCAL=1');
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/core/widgets.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/modules/pelican.php';
require __DIR__ . '/../../inc/admin/pelican_card.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function b64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) { foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} } set_setting('pelican_oidc_client', ''); }

// ---------- Recht ----------
t(isset(PERMISSIONS['panel.access']) && in_array('panel.access', role_permissions(1, true), true), 'Recht panel.access existiert, Administratoren (Systemrolle) haben es');
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['PelT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$UA = auth_create('pel' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['panel.access']), 'Panel-Nutzerin');
$UB = auth_create('nop' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole([]), 'Ohne Recht');
$UC = auth_create('pec' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['panel.access']), 'Zweite');
require_once __DIR__ . '/../../inc/core/accounts.php';
acc_schema();
try { $db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['anna@example.org', $UA]); } catch (Throwable $e) {}
// SSO ins Panel verlangt Zwei-Faktor auf der Webseite – Test-Konten mit Recht bekommen ein Test-Geheimnis
foreach ([$UA, $UC] as $uid) $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['JBSWY3DPEHPK3PXP', $uid]);

// ---------- Migration + Panel-App (idempotent) ----------
oidc_schema();
t(in_array('oidc', db_columns($db, 'oauth_codes'), true) && in_array('req_perm', db_columns($db, 'oauth_apps'), true), 'Migration: oauth_codes.oidc + oauth_apps.req_perm (' . $engine . ')');
$red = 'https://panel.site.test/auth/oauth/callback/ghostnode';
$c1 = oidc_pelican_client($red);
$c2 = oidc_pelican_client($red);
$cnt = (int)$db->query("SELECT COUNT(*) FROM oauth_apps WHERE name = " . $db->quote(OIDC_PELICAN_NAME))->fetchColumn();
t($c1['created'] && preg_match('/^gns_[0-9a-f]{48}$/', $c1['secret']) && !$c2['created'] && $c2['secret'] === '' && $c2['client_id'] === $c1['client_id'] && $cnt === 1, 'Panel-App: einmal angelegt, zweiter Lauf ändert nichts (kein neues Geheimnis)');
$app = oa_app_by_client($c1['client_id']);
t($app && $app['req_perm'] === 'panel.access' && (int)$app['user_id'] === 0 && !$app['public'] && $app['secret_hash'] === hash('sha256', $c1['secret']) && $app['redirects'] === [$red], 'Panel-App: vertraulich, Geheimnis nur als Hash, Recht panel.access, eine Weiterleitung');
t(throws(fn() => oidc_pelican_client('http://panel.site.test/cb')) && throws(fn() => oidc_pelican_client($red, false, 'gibts.nicht')), 'Panel-App: nur https, nur bekannte Rechte');

// ---------- OIDC-Ablauf (Funktionen) ----------
$verifier = str_repeat('v', 50);
$chal = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$q = ['client_id' => $c1['client_id'], 'redirect_uri' => $red, 'response_type' => 'code', 'scope' => 'openid email profile', 'state' => 'st', 'nonce' => 'n0nce-Abc', 'code_challenge' => $chal, 'code_challenge_method' => 'S256'];
$req = oa_check_request($q);
t($req[1] === [] && $req[5] === ['s' => ['openid', 'profile', 'email'], 'n' => 'n0nce-Abc'], 'authorize: OIDC erkannt, keine API-Rechte (nur Identität)');
t(throws(fn() => oa_check_request(['nonce' => "x\ny"] + $q), '/nonce/'), 'authorize: ungültige nonce abgelehnt');
$ua = user_load($UA); $ub = user_load($UB);
t(oidc_user_allowed($app, $ua) && !oidc_user_allowed($app, $ub) && !oidc_user_allowed($app, null), 'Recht: nur Konten mit panel.access dürfen sich anmelden');
t(oidc_user_allowed($app, ['totp_secret' => ''] + $ua), 'Panel-SSO: ohne Zwei-Faktor erlaubt (Standard, Besitzerin 2026-11-30)');
set_setting('oidc_require_2fa', '1'); t(!oidc_user_allowed($app, ['totp_secret' => ''] + $ua), 'Panel-SSO mit oidc_require_2fa=1: ohne Zwei-Faktor keine Anmeldung'); set_setting('oidc_require_2fa', '0');
$login = function (int $uid, string $secret) use ($app, $req, $red, $verifier, $c1) {
    $code = oa_issue_code($app, $uid, $req[1], $red, $req[4], $req[5]);
    return oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'client_id' => $c1['client_id'], 'client_secret' => $secret, 'code_verifier' => $verifier]);
};
$tok = $login($UA, $c1['secret']);
[$h64, $p64, $s64] = explode('.', $tok['id_token'] ?? '..');
$hd = json_decode(b64ud($h64), true); $pl = json_decode(b64ud($p64), true);
$jwk = oidc_jwks()['keys'][0];
// öffentlichen Schlüssel aus dem JWK zusammenbauen (wie ein OIDC-Client) und die Unterschrift prüfen
$der = function (string $n, string $e): string {
    $int = fn(string $b) => "\x02" . (function ($l) { return $l < 128 ? chr($l) : ($l < 256 ? "\x81" . chr($l) : "\x82" . pack('n', $l)); })(strlen($b = (ord($b[0]) > 127 ? "\0" . $b : $b))) . $b;
    $len = fn(int $l) => $l < 128 ? chr($l) : ($l < 256 ? "\x81" . chr($l) : "\x82" . pack('n', $l));
    $seq = fn(string $c) => "\x30" . $len(strlen($c)) . $c;
    $rsa = $seq($int($n) . $int($e));
    $bit = "\x03" . $len(strlen($rsa) + 1) . "\0" . $rsa;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($seq($seq("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00") . $bit)), 64, "\n") . "-----END PUBLIC KEY-----\n";
};
$pub = $der(b64ud($jwk['n']), b64ud($jwk['e']));
t(($hd['alg'] ?? '') === 'RS256' && ($hd['kid'] ?? '') === $jwk['kid'] && openssl_verify($h64 . '.' . $p64, b64ud($s64), $pub, OPENSSL_ALGO_SHA256) === 1, 'id_token: RS256, Unterschrift mit dem JWKS-Schlüssel gültig');
t(($pl['iss'] ?? '') === 'https://site.test' && ($pl['aud'] ?? '') === $c1['client_id'] && ($pl['sub'] ?? '') === (string)$UA && ($pl['nonce'] ?? '') === 'n0nce-Abc'
    && ($pl['email'] ?? '') === 'anna@example.org' && ($pl['nickname'] ?? '') === $ua['username'] && $pl['exp'] - $pl['iat'] === OIDC_TTL, 'id_token: iss, aud, sub (stabile Konto-ID), nonce, email, nickname, Ablauf');
t(($tok['expires_in'] ?? 0) === OIDC_TTL && preg_match('/^gno_/', $tok['access_token']) && $tok['scope'] === 'openid profile email', 'Token-Antwort: expires_in + Scopes für OIDC-Bibliotheken');
$k = $db->prepare('SELECT scopes FROM api_keys WHERE key_hash = ?'); $k->execute([hash('sha256', $tok['access_token'])]);
$ks = $k->fetchColumn(); $k->closeCursor();   // Cursor schließen (SQLite: sonst alter Lesestand für spätere Prüfungen)
t($ks === '', 'Zugriffs-Token der Anmeldung hat keine API-Rechte');
$tok2 = $login($UA, $c1['secret']);
$g = $db->prepare('SELECT COUNT(*) FROM oauth_grants WHERE user_id = ? AND app_id = ?'); $g->execute([$UA, (int)$app['id']]);
$gc = (int)$g->fetchColumn(); $g->closeCursor();
t($gc === 1 && $tok2['access_token'] !== $tok['access_token'], 'erneute Anmeldung: altes Token ersetzt (keine Sammlung)');
t(throws(fn() => $login($UB, $c1['secret']), '/Recht/'), 'Token: Konto ohne panel.access bekommt keins');
t(throws(fn() => $login($UA, 'gns_' . str_repeat('0', 48)), '/Geheimnis/'), 'Token: falsches Geheimnis abgelehnt');
$um = user_load($UC);
$code = oa_issue_code($app, $UC, $req[1], $red, $req[4], $req[5]);
$pc = json_decode(b64ud(explode('.', oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'client_id' => $c1['client_id'], 'client_secret' => $c1['secret'], 'code_verifier' => $verifier])['id_token'])[1]), true);
t(($pc['email'] ?? '') === 'u' . $UC . '@post.site.test', 'ohne E-Mail im Profil: interne Postfach-Adresse u<ID>@post.<domain> (statt .invalid)');
$rot = oidc_pelican_client($red, true);
t($rot['client_id'] === $c1['client_id'] && $rot['secret'] !== '' && $rot['secret'] !== $c1['secret'] && throws(fn() => $login($UA, $c1['secret']), '/Geheimnis/') && isset($login($UA, $rot['secret'])['id_token']), '--rotate: neues Geheimnis, altes ungültig');
$d = oidc_discovery();
t(strpos($d['authorization_endpoint'], '?') === false && strpos($d['token_endpoint'], '?') === false && strpos($d['userinfo_endpoint'], '?') === false && $d['jwks_uri'] === 'https://site.test/oauth/jwks' && in_array('S256', $d['code_challenge_methods_supported'], true), 'Metadaten: Endpunkte ohne „?“ (OIDC-Bibliotheken hängen Parameter an), PKCE S256');
$ht = (string)file_get_contents(__DIR__ . '/../../.htaccess');
t(str_contains($ht, 'RewriteRule ^\.well-known/openid-configuration$ oauth.php?r=oidc') && str_contains($ht, 'oauth/(authorize|token|userinfo|revoke|jwks)$ oauth.php?r=$1'), '.htaccess: Rewrite für /.well-known/openid-configuration und /oauth/*');
// normale OAuth-Apps unverändert
[$napp, $nsec] = oa_app_create($UA, 'Normale App', 'https://app.example/cb', true);
$nreq = oa_check_request(['client_id' => $napp['client_id'], 'redirect_uri' => 'https://app.example/cb', 'scope' => 'read']);
$ntok = oa_token(['grant_type' => 'authorization_code', 'code' => oa_issue_code($napp, $UB, $nreq[1], 'https://app.example/cb', ''), 'redirect_uri' => 'https://app.example/cb', 'client_id' => $napp['client_id'], 'client_secret' => $nsec]);
t($nreq[1] === ['read'] && $nreq[5] === null && !isset($ntok['id_token']) && $ntok['scope'] === 'read', 'normale OAuth-App: unverändert (read, kein id_token, kein Recht nötig)');

// ---------- Schlüssel je Konto (verschlüsselt) ----------
$KEY_A = 'pacc_' . str_repeat('A', 11) . str_repeat('a', 32);
$KEY_C = 'pacc_' . str_repeat('C', 11) . str_repeat('c', 32);
pel_key_set($UA, $KEY_A); pel_key_set($UC, $KEY_C);
$raw = user_pref($UA, 'pelican_key');
t(pel_key_get($UA) === $KEY_A && strpos($raw, 'gcm:') === 0 && !str_contains($raw, $KEY_A) && !str_contains($raw, 'aaaaaaaa'), 'API-Schlüssel: verschlüsselt gespeichert (AES-GCM), Klartext nicht in der Datenbank');
t(pel_key_get($UB) === '' && pel_key_get($UC) === $KEY_C, 'API-Schlüssel: je Konto getrennt (fremder Schlüssel nie sichtbar)');
t(throws(fn() => pel_key_set($UA, 'papp_' . str_repeat('x', 43)), '/pacc_/') && throws(fn() => pel_key_set($UA, 'hallo')), 'API-Schlüssel: Anwendungs-Schlüssel und Unsinn abgelehnt');

// ---------- Client-API mit Mock ----------
set_setting('pelican_url', 'https://panel.site.test');
$calls = [];
$GLOBALS['pel_http_mock'] = function ($m, $url, $key, $body) use (&$calls) {
    $calls[] = [$m, $url, $key, $body];
    if (str_ends_with($url, '/api/client?per_page=12')) return [200, ['data' => [['attributes' => ['identifier' => 'abcd1234', 'name' => 'Minecraft <b>', 'node' => 'ghostnode', 'limits' => ['memory' => 4096], 'is_suspended' => false, 'is_installing' => false]],
        ['attributes' => ['identifier' => '../etc/x', 'name' => 'böse']]]]];
    if (str_ends_with($url, '/resources')) return [200, ['attributes' => ['current_state' => 'running', 'resources' => ['cpu_absolute' => 12.34, 'memory_bytes' => 1073741824, 'uptime' => 60000]]]];
    if (str_ends_with($url, '/power')) return [204, null];
    return [404, null];
};
$list = pel_servers($KEY_A);
t(count($list) === 1 && $list[0]['id'] === 'abcd1234' && $list[0]['state'] === 'running' && $list[0]['cpu'] === 12.3 && $list[0]['mem'] === 1073741824 && $list[0]['mem_limit'] === 4294967296, 'Client-API: Server mit Status/CPU/RAM, ungültige Kennungen verworfen');
t(!array_filter($calls, fn($c) => $c[2] !== $KEY_A || strpos($c[1], 'https://panel.site.test/api/client') !== 0), 'Client-API: nur die eigene Panel-Adresse, nur der eigene Schlüssel');
$calls = [];
pel_power($KEY_A, 'abcd1234', 'restart');
t($calls === [['POST', 'https://panel.site.test/api/client/servers/abcd1234/power', $KEY_A, ['signal' => 'restart']]], 'Power: POST /power mit signal');
t(throws(fn() => pel_power($KEY_A, 'abcd1234', 'kill')) && throws(fn() => pel_power($KEY_A, '../x', 'start')), 'Power: „kill“ und fremde Pfade abgelehnt');
$GLOBALS['pel_http_mock'] = fn() => [401, null];
t(throws(fn() => pel_servers($KEY_A), '/ungültig oder wurde im Panel widerrufen/'), 'Client-API: 401 → klare Meldung');
unset($GLOBALS['pel_http_mock']);
set_setting('pelican_url', 'http://panel.site.test');
t(pel_url() === '' && pel_clean_url('https://panel.site.test/') === 'https://panel.site.test' && pel_clean_url('https://u:p@x.test') === '' && pel_clean_url('javascript:alert(1)') === '', 'Panel-Adresse: nur https (ohne Zugangsdaten)');

// ---------- Admin-Karte ----------
$html = sv_pelican_card(['installed' => true, 'url' => 'https://panel.site.test', 'panel_version' => 'v1.0.0-rc.4', 'wings_version' => 'v1.0.0-rc.3<script>', 'queue' => true, 'wings' => false, 'wings_config' => false, 'fpm' => true, 'php' => '8.4', 'db' => 'mariadb', 'sso' => true, 'updated' => time()]);
t(str_contains($html, 'href="https://panel.site.test"') && str_contains($html, 'Panel öffnen') && str_contains($html, 'v1.0.0-rc.4') && !str_contains($html, '<script>') && str_contains($html, 'wartet auf Node-Konfiguration'), 'Admin-Karte: Versionen, Dienste, Link, maskiert');
t(str_contains($html, 'Neue Port-Zuweisung (Allocation)') && str_contains($html, '<b>STOPPEN</b>') && str_contains($html, '<b>STARTEN</b>'), 'Admin-Karte: Hinweis zu neuen Port-Zuweisungen (stoppen + starten)');
t(sv_pelican_card(null) === '' && sv_pelican_card(['installed' => false]) === '' && !str_contains(sv_pelican_card(['installed' => true, 'url' => 'javascript:x']), 'href='), 'Admin-Karte: unsichtbar ohne Panel, kein Link mit fremdem Schema');

// ---------- Widget über HTTP: nur POST + gleiche Herkunft + Anmeldung + Recht ----------
$wuid = 'gs' . bin2hex(random_bytes(4));
set_setting('widgets_layout', json_encode([['uid' => $wuid, 'type' => 'gameserver', 'size' => 'm', 'cfg' => []]]));
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$log = $tmp . '/mockpel.log';
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' $u = $_SERVER["REQUEST_URI"];'
    . ' if (strpos($u, "/__mockpel/") === 0) { file_put_contents(' . var_export($log, true) . ', $_SERVER["REQUEST_METHOD"] . " " . substr(parse_url($u, PHP_URL_PATH), 10) . " " . ($_SERVER["HTTP_AUTHORIZATION"] ?? "") . " " . file_get_contents("php://input") . "\n", FILE_APPEND); header("Content-Type: application/json");'
    . '   if (str_ends_with(parse_url($u, PHP_URL_PATH), "/power")) { http_response_code(204); exit; }'
    . '   if (str_contains($u, "/resources")) { echo json_encode(["attributes" => ["current_state" => "offline", "resources" => ["cpu_absolute" => 0, "memory_bytes" => 0]]]); exit; }'
    . '   echo json_encode(["data" => [["attributes" => ["identifier" => "abcd1234", "name" => "Valheim", "node" => "n1", "limits" => ["memory" => 2048]]]]]); exit; }'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (strpos($u, "/widgets.php") === 0) { $_SERVER["SCRIPT_NAME"] = "/widgets.php"; require "widgets.php"; exit; }'
    . ' if (strpos($u, "/oauth.php") === 0) { $_SERVER["SCRIPT_NAME"] = "/oauth.php"; require "oauth.php"; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
set_setting('pelican_url', 'http://127.0.0.1:' . $port . '/__mockpel');
$env = array_merge(getenv(), ['PEL_ALLOW_LOCAL' => '1', 'PHP_CLI_SERVER_WORKERS' => '4']);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$jar = fn(int $uid) => (function ($j) use ($uid) { req('/__testlogin/' . $uid, $j); return $j; })($tmp . '/jar_' . $uid);
$same = ['Origin: http://127.0.0.1:' . $port];
$powers = fn() => count(array_filter(explode("\n", (string)@file_get_contents($log)), fn($l) => str_starts_with($l, 'POST ')));
$act = ['act' => 'action', 'uid' => $wuid, 'op' => 'power', 'id' => 'abcd1234', 'signal' => 'start'];
try {
    $r = req('/widgets.php', '', $act, $same);
    t($powers() === 0 && empty($r['json']['html']), 'Power ohne Anmeldung: abgelehnt, nichts gesendet');
    $ja = $jar($UA);
    $r = req('/widgets.php?' . http_build_query($act), $ja);
    t($powers() === 0 && str_contains((string)($r['json']['error'] ?? $r['body']), 'POST'), 'Power per GET: abgelehnt');
    $r = req('/widgets.php', $ja, $act, ['Origin: https://boese.example']);
    t($r['code'] === 403 && $powers() === 0, 'Power von fremder Herkunft: 403, nichts gesendet');
    $jb = $jar($UB);
    $r = req('/widgets.php', $jb, $act, $same);
    t($powers() === 0 && !str_contains($r['body'], 'gesendet'), 'Power ohne Recht panel.access: abgelehnt');
    $r = req('/widgets.php', $ja, $act, $same);
    $l = (string)@file_get_contents($log);
    t($powers() === 1 && str_contains($l, 'POST /api/client/servers/abcd1234/power Bearer ' . $KEY_A . ' {"signal":"start"}') && str_contains((string)($r['json']['msg'] ?? ''), 'Start gesendet'), 'Power angemeldet + gleiche Herkunft + Recht: an das Panel mit dem eigenen Schlüssel');
    t(str_contains((string)($r['json']['html'] ?? ''), 'Valheim') && !str_contains((string)($r['json']['html'] ?? ''), $KEY_A), 'Widget zeigt Server, nie den Schlüssel');
    $jc = $jar($UC);
    req('/widgets.php', $jc, ['act' => 'action', 'uid' => $wuid, 'op' => 'power', 'id' => 'abcd1234', 'signal' => 'stop'], $same);
    t(str_contains((string)@file_get_contents($log), 'Bearer ' . $KEY_C . ' {"signal":"stop"}'), 'zweites Konto: eigener Schlüssel (nie der von Konto A)');
    $r = req('/widgets.php', $ja, ['act' => 'action', 'uid' => $wuid, 'op' => 'key_delete'], $same);
    t(pel_key_get($UA) === '' && str_contains((string)($r['json']['html'] ?? ''), 'pacc_'), 'Schlüssel entfernen → Eingabeformular');
    $r = req('/widgets.php', $ja, ['act' => 'action', 'uid' => $wuid, 'op' => 'key_save', 'key' => $KEY_A], $same);
    t(pel_key_get($UA) === $KEY_A && !str_contains($r['body'], $KEY_A), 'Schlüssel speichern: Antwort enthält ihn nicht');
    $r = req('/oauth.php?r=oidc');
    t(($r['json']['issuer'] ?? '') === 'http://127.0.0.1:' . $port && ($r['json']['jwks_uri'] ?? '') === 'http://127.0.0.1:' . $port . '/oauth/jwks', 'oauth.php?r=oidc: Metadaten');
    $r = req('/oauth.php?r=jwks');
    t(($r['json']['keys'][0]['kid'] ?? '') === $jwk['kid'] && !isset($r['json']['keys'][0]['d']), 'oauth.php?r=jwks: nur öffentlicher Schlüssel');
    $r = req('/oauth.php?' . http_build_query(['r' => 'authorize'] + $q), $jb);
    t(str_contains($r['body'], 'fehlt die Freigabe') && !str_contains($r['body'], 'name="do" value="allow"'), 'Zustimmungs-Seite: ohne panel.access keine Anmeldung');
    $r = req('/oauth.php?' . http_build_query(['r' => 'authorize'] + $q), $ja);
    t($r['code'] === 302 && str_contains($r['head'], 'Location: ' . $red . '?code=') && !str_contains($r['body'], 'value="allow"'), 'SSO: mit Recht ohne Zustimmungs-Seite sofort zurück ins Panel (eigene Dienst-App)');
    $r = req('/oauth.php?' . http_build_query(['r' => 'authorize', 'prompt' => 'consent'] + $q), $ja);
    t(str_contains($r['body'], 'value="allow"') && str_contains($r['body'], 'E-Mail-Adresse'), 'Zustimmungs-Seite (prompt=consent): mit Recht, E-Mail wird genannt');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
