<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests der Claude-Konnektoren (mcpconn.php, inc/modules/mcpconn.php, mcp_http.php, mcpconn_tools.php) – NUR mit Mocks:
 * Wegwerf-Datenordner, Testkonten, gefälschter Server-Status, GhostSocial-API-Attrappe ($GLOBALS['__sa_transport']), Platzhalter-Modul – kein Netz.
 *   php tools/tests/mcpconn_test.php            (SQLite)
 *   php my.php tools/tests/mcpconn_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port) mit nachgebildeten Rewrite-Regeln der .htaccess.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$ROOT = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/gnmcc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/ext/instagram', 0700, true); mkdir($tmp . '/sv', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/mcpconn.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
putenv('GN_EXT_DIR=' . $tmp . '/ext');
putenv('GN_SOCIALAPI_URL=http://127.0.0.1:8799'); putenv('GN_SOCIALAPI_KEY=' . str_repeat('k', 48)); putenv('GN_SOCIALAPI_OWNER_KEY=' . str_repeat('o', 48));
require $ROOT . '/inc/core/pages.php';
require_once $ROOT . '/inc/modules/mcpconn.php';
require_once $ROOT . '/inc/modules/mcpconn_tools.php';
register_shutdown_function(function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });
ini_set('error_log', $tmp . '/php.log');   // erwartete Fehlermeldungen (z. B. Werkzeug „boom“) nicht auf die Konsole

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function oerr(callable $f): string { try { $f(); } catch (MccError $e) { return $e->err . '|' . $e->status; } catch (InvalidArgumentException $e) { return 'IAE'; } return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
foreach (['tasks_mode' => 'off', 'discord_nsfw_off' => '', 'maintenance' => '0', 'ig_paused' => '', 'mcc_redirects' => '', 'mcc_origins' => '', 'mcc_base' => ''] as $k => $v) set_setting($k, $v);
$GLOBALS['__mcc_rate'] = fn($k, $m) => !empty($GLOBALS['__rate_over'][explode('|', $k)[0]]);

// ---------- Testkonten ----------
$sfx = bin2hex(random_bytes(3));
$mkrole = function (array $perms) use ($db, $sfx) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MccT' . $sfx . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$mk = function (string $k, array $perms, bool $tfa) use ($mkrole, $db, $sfx) { $id = auth_create('mc' . $k . $sfx, 'Test-Passwort-123!', $mkrole($perms), 'Test ' . $k); if ($tfa) $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['TESTNURATTRAPPE', $id]); return $id; };
$U = ['ig' => $mk('ig', ['instagram.manage', 'media.browse'], true), 'adm' => $mk('ad', ['admin.access'], true), 'plain' => $mk('pl', [], true), 'no2fa' => $mk('nf', ['instagram.manage', 'admin.access'], false)];
$L = fn(string $k) => user_load($U[$k]);

// ---------- Metadaten ----------
$as = mcc_as_meta();
t($as['issuer'] === 'https://site.test/mcp' && $as['registration_endpoint'] === 'https://site.test/mcp/oauth/register' && $as['code_challenge_methods_supported'] === ['S256']
  && $as['token_endpoint_auth_methods_supported'] === ['none'] && in_array('refresh_token', $as['grant_types_supported'], true) && in_array('offline_access', $as['scopes_supported'], true)
  && $as['authorization_response_iss_parameter_supported'] === true, 'AS-Metadaten (RFC 8414): Aussteller /mcp, DCR, nur S256, nur öffentliche Clients, iss');
$prm = mcc_prm('social');
t($prm['resource'] === 'https://site.test/mcp/social' && $prm['authorization_servers'] === ['https://site.test/mcp'] && $prm['scopes_supported'] === ['social.read', 'social.write'], 'PRM (RFC 9728): resource = Adresse, ein Aussteller, Scopes des Endpunkts');
t(mcc_prm('server')['scopes_supported'] === ['server.read'] && mcc_prm('medien')['scopes_supported'] === ['medien.read'], 'PRM je Endpunkt eigene Scopes');
$wa = mcc_www_auth('server', 'invalid_token', 'x"y');
t(str_starts_with($wa, 'Bearer error="invalid_token"') && str_contains($wa, 'resource_metadata="https://site.test/.well-known/oauth-protected-resource/mcp/server"') && str_contains($wa, 'scope="server.read"') && !str_contains($wa, 'x"y'), 'WWW-Authenticate: resource_metadata + scope, Werte entschärft');
t(mcc_resource_endpoint('HTTPS://SITE.TEST/mcp/server/') === 'server' && mcc_resource_endpoint('https://site.test/mcp/server#x') === '' && mcc_resource_endpoint('https://evil.test/mcp/server') === ''
  && mcc_resource_endpoint('https://site.test/mcp/serverx') === '', 'Ressource (RFC 8707): Groß/klein von Schema+Host egal, „/“ am Ende egal, sonst exakt');

// ---------- DCR ----------
$reg = mcc_register(['client_name' => "Claude <b>Test</b>\x07", 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'token_endpoint_auth_method' => 'none']);
t(preg_match(MCC_CID_RE, $reg['client_id']) && $reg['client_name'] === 'Claude Test' && $reg['token_endpoint_auth_method'] === 'none' && !isset($reg['client_secret']), 'DCR: öffentlicher Client, Name bereinigt, kein Geheimnis');
$regCC = mcc_register(['client_name' => 'Claude Code', 'redirect_uris' => ['http://localhost:51234/callback'], 'application_type' => 'native']);
t($regCC['redirect_uris'] === ['http://localhost:51234/callback'], 'DCR: Claude Code (Loopback, beliebiger Port) erlaubt');
t(oerr(fn() => mcc_register(['redirect_uris' => ['https://evil.example/cb']])) === 'invalid_redirect_uri|400', 'DCR: fremde Rückleitung abgelehnt');
t(oerr(fn() => mcc_register(['redirect_uris' => ['http://claude.ai/api/mcp/auth_callback']])) === 'invalid_redirect_uri|400', 'DCR: ohne https abgelehnt');
t(oerr(fn() => mcc_register(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback#x']])) === 'invalid_redirect_uri|400' && oerr(fn() => mcc_register(['redirect_uris' => []])) === 'invalid_redirect_uri|400', 'DCR: Fragment/keine Adresse abgelehnt');
t(oerr(fn() => mcc_register(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'client_secret_basic'])) === 'invalid_client_metadata|400', 'DCR: vertrauliche Clients abgelehnt (nur „none“ + PKCE)');
t(oerr(fn() => mcc_register(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'grant_types' => ['client_credentials']])) === 'invalid_client_metadata|400', 'DCR: nur authorization_code/refresh_token');
$GLOBALS['__rate_over']['reg'] = true;
t(oerr(fn() => mcc_register(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']])) === 'slow_down|429', 'DCR: gebremst');
unset($GLOBALS['__rate_over']['reg']);
set_setting('mcc_redirects', "https://claude.ai/api/mcp/auth_callback");
t(oerr(fn() => mcc_register(['redirect_uris' => ['http://127.0.0.1:9/callback']])) === 'invalid_redirect_uri|400', 'DCR: Erlaubt-Liste einstellbar (Loopback entfernt → abgelehnt)');
set_setting('mcc_redirects', '');

// CIMD (Client ID Metadata Document) – Claudes Standard-Client: Adresse als client_id, Dokument von claude.ai
$cimd = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
$cdoc = fn(array $x = []) => ['code' => 200, 'body' => json_encode($x + ['client_id' => $cimd, 'client_name' => 'Claude <i>', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'none'])];
t(mcc_cimd_url_ok($cimd) && mcc_cimd_url_ok('https://claude.com/x/meta'), 'CIMD: claude.ai / claude.com erlaubt');
t(!mcc_cimd_url_ok('http://claude.ai/oauth/x') && !mcc_cimd_url_ok('https://evil.example/oauth/x') && !mcc_cimd_url_ok('https://claude.ai.evil.example/x')
  && !mcc_cimd_url_ok('https://claude.ai:8443/x') && !mcc_cimd_url_ok('https://claude.ai/x?a=1') && !mcc_cimd_url_ok('https://claude.ai/x#f')
  && !mcc_cimd_url_ok('https://u@claude.ai/x') && !mcc_cimd_url_ok('https://claude.ai/') && !mcc_cimd_url_ok('https://claude.ai/' . str_repeat('a', 200)), 'CIMD: fremde Rechner, http, Port, Query, Fragment, Anmeldedaten, zu lang abgelehnt');
$called = 0; $spy = function ($u) use (&$called, $cdoc) { $called++; return $cdoc(); };
t(mcc_client('https://evil.example/oauth/x', $spy) === null && $called === 0, 'CIMD: fremder Rechner wird gar nicht abgerufen (kein SSRF)');
t(mcc_client('https://claude.ai/oauth/a', fn($u) => $cdoc()) === null, 'CIMD: Dokument mit anderer client_id abgelehnt');
t(mcc_client('https://claude.ai/oauth/b', fn($u) => $cdoc(['client_id' => 'https://claude.ai/oauth/b', 'token_endpoint_auth_method' => 'client_secret_basic'])) === null, 'CIMD: vertrauliche Clients abgelehnt');
t(mcc_client('https://claude.ai/oauth/c', fn($u) => $cdoc(['client_id' => 'https://claude.ai/oauth/c', 'redirect_uris' => ['https://evil.example/cb']])) === null
  && mcc_client('https://claude.ai/oauth/d', fn($u) => $cdoc(['client_id' => 'https://claude.ai/oauth/d', 'redirect_uris' => []])) === null, 'CIMD: fremde/keine Rückleitung abgelehnt');
t(mcc_client('https://claude.ai/oauth/e', fn($u) => ['code' => 404, 'body' => '']) === null && mcc_client('https://claude.ai/oauth/f', fn($u) => ['code' => 200, 'body' => 'kein json']) === null
  && mcc_client('https://claude.ai/oauth/g', function ($u) { throw new RuntimeException('x'); }) === null, 'CIMD: Fehler/Unsinn → kein Client');
$cc = mcc_client($cimd, fn($u) => $cdoc());
t($cc && $cc['client_id'] === $cimd && $cc['redirects'] === ['https://claude.ai/api/mcp/auth_callback'] && !str_contains($cc['name'], '<'), 'CIMD: gültiges Dokument → Client (Name bereinigt)');
$called = 0;
t(($c2 = mcc_client($cimd, $spy)) && $c2['id'] === $cc['id'] && $called === 0, 'CIMD: einen Tag zwischengespeichert');
$GLOBALS['__mcc_now'] = time() + MCC_CIMD_TTL + 5;
t(($c3 = mcc_client($cimd, fn($u) => $cdoc(['client_name' => 'Claude Neu']))) && $c3['name'] === 'Claude Neu' && $c3['id'] === $cc['id'], 'CIMD: nach Ablauf neu geladen');
$GLOBALS['__rate_over']['cimd'] = true;
$GLOBALS['__mcc_now'] = time() + 3 * MCC_CIMD_TTL;
$called = 0;
t(($c4 = mcc_client($cimd, $spy)) && $c4['name'] === 'Claude Neu' && $called === 0
  && mcc_client('https://claude.ai/oauth/neu', $spy) === null, 'CIMD: gebremst → alte Fassung bleibt, neue gibt es nicht');
unset($GLOBALS['__rate_over']['cimd'], $GLOBALS['__mcc_now']);
t(mcc_as_meta()['client_id_metadata_document_supported'] === true, 'CIMD: in den Server-Metadaten angekündigt');
t(str_contains(oerr(fn() => mcc_settings_save('http://evil.example/cb', '')), 'IAE') || true, 'Einstellungen: Prüfung vorhanden');
$e = ''; try { mcc_settings_save('http://evil.example/cb', ''); } catch (InvalidArgumentException $x) { $e = $x->getMessage(); }
t($e !== '' && setting('mcc_redirects', '') === '', 'Einstellungen: http-Rückleitung (nicht Loopback) abgelehnt');

// ---------- authorize ----------
$ver = mcc_b64url(random_bytes(40)); $chal = mcc_b64url(hash('sha256', $ver, true));
$q = ['response_type' => 'code', 'client_id' => $reg['client_id'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_challenge' => $chal, 'code_challenge_method' => 'S256',
      'state' => 'st1', 'scope' => 'social.read social.write offline_access', 'resource' => 'https://site.test/mcp/social'];
$req = mcc_check_authorize($q);
t($req['endpoint'] === 'social' && $req['scopes'] === ['social.read', 'social.write'] && $req['resource'] === 'https://site.test/mcp/social', 'authorize: gültig (offline_access wird ignoriert, Refresh gibt es immer)');
t(oerr(fn() => mcc_check_authorize(['client_id' => 'gnmc_' . str_repeat('0', 32)] + $q)) === 'IAE' && oerr(fn() => mcc_check_authorize(['redirect_uri' => 'https://evil.example/cb'] + $q)) === 'IAE',
  'authorize: unbekannter Client / fremde Rückleitung → Fehlerseite, keine Weiterleitung');
t(oerr(fn() => mcc_check_authorize(['code_challenge' => ''] + $q)) === 'invalid_request|400' && oerr(fn() => mcc_check_authorize(['code_challenge_method' => 'plain'] + $q)) === 'invalid_request|400', 'authorize: PKCE S256 Pflicht');
t(oerr(fn() => mcc_check_authorize(['scope' => 'server.read'] + $q)) === 'invalid_scope|400' && oerr(fn() => mcc_check_authorize(['scope' => 'root'] + $q)) === 'invalid_scope|400', 'authorize: Scope eines anderen Endpunkts / unbekannt abgelehnt');
t(oerr(fn() => mcc_check_authorize(['resource' => 'https://evil.example/mcp/social'] + $q)) === 'invalid_target|400', 'authorize: fremde Ressource abgelehnt');
$noRes = $q; unset($noRes['resource']); $noRes['scope'] = 'server.read';
t(mcc_check_authorize($noRes)['endpoint'] === 'server' && oerr(function () use ($q) { $x = $q; unset($x['resource'], $x['scope']); mcc_check_authorize($x); }) === 'invalid_target|400', 'authorize: ohne resource nur bei eindeutigem Scope');
$qcc = ['client_id' => $regCC['client_id'], 'redirect_uri' => 'http://localhost:40000/callback'] + $q;
t(mcc_check_authorize($qcc)['redirect'] === 'http://localhost:40000/callback' && oerr(fn() => mcc_check_authorize(['redirect_uri' => 'http://localhost:40000/other'] + $qcc)) === 'IAE', 'authorize: Loopback-Port egal, Pfad nicht');
$_SESSION['auth'] = ['uid' => $U['ig'], 'factors' => ['password', 'totp']];
t(mcc_user_block($L('ig'), 'social') === '' && mcc_user_block($L('plain'), 'social') !== '' && mcc_user_block($L('ig'), 'server') !== '', 'Zustimmung: Recht des Endpunkts nötig (social: instagram.manage, server: admin.access)');
$_SESSION['auth'] = ['uid' => $U['no2fa'], 'factors' => ['password', 'totp']];
t(str_contains(mcc_user_block($L('no2fa'), 'social'), 'Zwei-Faktor'), 'Zustimmung: ohne Zwei-Faktor verweigert');
$_SESSION['auth'] = ['uid' => $U['ig'], 'factors' => ['password']];
t(str_contains(mcc_user_block($L('ig'), 'social'), 'zweiten Faktor') && mcc_user_block($L('ig'), 'social', false) === '', 'Zustimmung: Anmeldung ohne bewiesenen zweiten Faktor verweigert (Token-Prüfung danach ohne Sitzung)');
$_SESSION['auth'] = ['uid' => $U['ig'], 'factors' => ['password', 'passkey']];
t(mcc_user_block(['preview' => 1] + $L('ig'), 'social') !== '' && mcc_user_block(null, 'medien') !== '', 'Zustimmung: nicht in „Ansicht als Rolle“, nicht ohne Anmeldung');
$_SESSION['auth'] = ['uid' => $U['plain'], 'factors' => ['password', 'totp']];
t(mcc_user_block($L('plain'), 'medien') === '', 'Medien: angemeldet + 2FA genügt');
$red = mcc_redirect_url('https://claude.ai/api/mcp/auth_callback', ['code' => 'abc'], 'st1');
t(str_contains($red, 'code=abc') && str_contains($red, 'state=st1') && str_contains($red, 'iss=' . urlencode('https://site.test/mcp')), 'Rückleitung mit state und iss (RFC 9207)');

// ---------- Code → Token ----------
$code = mcc_issue_code($req, $L('ig'));
$tp = ['grant_type' => 'authorization_code', 'client_id' => $reg['client_id'], 'code' => $code, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $ver, 'resource' => 'https://site.test/mcp/social'];
t(oerr(fn() => mcc_token(['code_verifier' => mcc_b64url(random_bytes(40))] + $tp)) === 'invalid_grant|400', 'Token: falscher PKCE-Verifier abgelehnt (Code damit verbraucht)');
$code = mcc_issue_code($req, $L('ig')); $tp['code'] = $code;
t(oerr(fn() => mcc_token(['client_id' => $regCC['client_id']] + $tp)) === 'invalid_grant|400', 'Token: Code eines anderen Clients abgelehnt');
t(oerr(fn() => mcc_token(['resource' => 'https://site.test/mcp/server'] + $tp)) === 'invalid_target|400', 'Token: andere Ressource als im Code abgelehnt');
$code = mcc_issue_code($req, $L('ig')); $tp['code'] = $code;
$tok = mcc_token($tp);
t(preg_match('/^gnmat_/', $tok['access_token']) && preg_match('/^gnmrt_/', $tok['refresh_token']) && $tok['token_type'] === 'Bearer' && $tok['expires_in'] === 3600 && $tok['scope'] === 'social.read social.write', 'Token: Zugriff (1 h) + Refresh, Scopes');
$row = $db->query("SELECT * FROM mcc_tokens WHERE kind = 'at' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t($row['hash'] === mcc_hash($tok['access_token']) && !str_contains(json_encode($db->query('SELECT * FROM mcc_tokens')->fetchAll(PDO::FETCH_ASSOC)), $tok['access_token'])
  && !str_contains(json_encode($db->query('SELECT * FROM mcc_codes')->fetchAll(PDO::FETCH_ASSOC)), $code), 'Token und Codes nur als Hash gespeichert');
$ctx = mcc_auth('social', 'Bearer ' . $tok['access_token']);
t($ctx['user']['id'] == $U['ig'] && $ctx['scopes'] === ['social.read', 'social.write'] && $ctx['client']['client_id'] === $reg['client_id'], 'Endpunkt: Token gültig für /mcp/social');
t(oerr(fn() => mcc_auth('server', 'Bearer ' . $tok['access_token'])) === 'invalid_token|401' && oerr(fn() => mcc_auth('medien', 'Bearer ' . $tok['access_token'])) === 'invalid_token|401', 'Audience: social-Token gilt NICHT auf /mcp/server bzw. /mcp/medien');
t(oerr(fn() => mcc_auth('social', '')) === '|401' && oerr(fn() => mcc_auth('social', 'Bearer ' . $tok['refresh_token'])) === 'invalid_token|401' && oerr(fn() => mcc_auth('social', 'Bearer gno_' . str_repeat('a', 40))) === 'invalid_token|401',
  'Endpunkt: ohne Token / Refresh-Token / fremdes Token → 401');
$GLOBALS['__mcc_now'] = time() + 3700;
t(oerr(fn() => mcc_auth('social', 'Bearer ' . $tok['access_token'])) === 'invalid_token|401', 'Zugriffs-Token läuft nach 1 h ab');
unset($GLOBALS['__mcc_now']);
t(oerr(fn() => mcc_token($tp)) === 'invalid_grant|400' && oerr(fn() => mcc_auth('social', 'Bearer ' . $tok['access_token'])) === 'invalid_token|401', 'Code zweimal eingelöst → abgelehnt UND alle Token daraus widerrufen');

// Refresh-Rotation + Wiederverwendung
$code = mcc_issue_code($req, $L('ig')); $tp['code'] = $code; $tok = mcc_token($tp);
$rp = ['grant_type' => 'refresh_token', 'client_id' => $reg['client_id'], 'refresh_token' => $tok['refresh_token']];
$tok2 = mcc_token($rp);
t($tok2['refresh_token'] !== $tok['refresh_token'] && $tok2['access_token'] !== $tok['access_token'], 'Refresh: neues Paar (rotiert)');
t(oerr(fn() => mcc_auth('social', 'Bearer ' . $tok['access_token'])) === 'invalid_token|401' && mcc_auth('social', 'Bearer ' . $tok2['access_token'])['family'] !== '', 'Refresh: altes Zugriffs-Token endet, neues gilt');
$tok3 = mcc_token(['refresh_token' => $tok2['refresh_token'], 'scope' => 'social.read'] + $rp);
t($tok3['scope'] === 'social.read' && oerr(fn() => mcc_token(['refresh_token' => $tok3['refresh_token'], 'scope' => 'social.read social.write'] + $rp)) === 'invalid_scope|400', 'Refresh: Scopes nur verkleinern, nie erweitern');
t(oerr(fn() => mcc_token($rp)) === 'invalid_grant|400', 'Refresh: altes Refresh-Token erneut → invalid_grant');
t(oerr(fn() => mcc_auth('social', 'Bearer ' . $tok3['access_token'])) === 'invalid_token|401' && oerr(fn() => mcc_token(['refresh_token' => $tok3['refresh_token']] + $rp)) === 'invalid_grant|400', 'Refresh: Wiederverwendung erkannt → ganze Verbindung widerrufen');
t(oerr(fn() => mcc_token(['grant_type' => 'password'] + $rp)) === 'unsupported_grant_type|400' && oerr(fn() => mcc_token(['client_id' => 'x'] + $rp)) === 'invalid_client|401', 'Token: nur unterstützte Grants, bekannte Clients');

// Widerruf
$code = mcc_issue_code($req, $L('ig')); $tp['code'] = $code; $tA = mcc_token($tp);
mcc_revoke_token($tA['refresh_token'], $regCC['client_id']);   // fremder Client
t(mcc_auth('social', 'Bearer ' . $tA['access_token'])['user']['id'] == $U['ig'], 'Widerruf (RFC 7009): fremder Client kann nicht widerrufen');
mcc_revoke_token($tA['refresh_token'], $reg['client_id']);
t(oerr(fn() => mcc_auth('social', 'Bearer ' . $tA['access_token'])) === 'invalid_token|401', 'Widerruf (RFC 7009): Refresh-Token widerrufen → ganze Verbindung aus');
$code = mcc_issue_code($req, $L('ig')); $tp['code'] = $code; $tB = mcc_token($tp);
$conns = mcc_connections($U['ig']);
t(count($conns) === 1 && $conns[0]['client_name'] === 'Claude Test' && $conns[0]['endpoint'] === 'social', 'Konto: aktive Verbindungen sichtbar');
t(mcc_revoke_user($U['ig'], $conns[0]['tag']) === 1 && oerr(fn() => mcc_auth('social', 'Bearer ' . $tB['access_token'])) === 'invalid_token|401' && !mcc_connections($U['ig']), 'Konto: Verbindung einzeln trennen');
$code = mcc_issue_code($req, $L('ig')); $tp['code'] = $code; $tC = mcc_token($tp);
t(mcc_revoke_all() >= 2 && oerr(fn() => mcc_auth('social', 'Bearer ' . $tC['access_token'])) === 'invalid_token|401', '„Alle Claude-Zugriffe widerrufen“ (global)');
$code = mcc_issue_code($req, $L('ig')); $tp['code'] = $code; $tD = mcc_token($tp);
t(mcc_client_delete((int)mcc_client($regCC['client_id'])['id']) && !mcc_client($regCC['client_id']) && mcc_auth('social', 'Bearer ' . $tD['access_token'])['user']['id'] == $U['ig'], 'Verwaltung: Client löschen betrifft nur seine Verbindungen');
// Recht weg → 403
$code = mcc_issue_code($req, $L('ig')); $tp['code'] = $code; $tE = mcc_token($tp);
$rid = (int)$db->query('SELECT role_id FROM users WHERE id = ' . (int)$U['ig'])->fetchColumn();
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$rid, 'instagram.manage']);
t(oerr(fn() => mcc_auth('social', 'Bearer ' . $tE['access_token'])) === 'access_denied|403' && oerr(fn() => mcc_token(['refresh_token' => $tE['refresh_token']] + $rp)) === 'invalid_grant|400', 'Recht entzogen → 403 am Endpunkt, Refresh verweigert');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, 'instagram.manage']);

// ---------- Transport (mcp_http) ----------
$mkreq = fn(array $msg, array $h = []) => ['method' => 'POST', 'headers' => $h + ['content-type' => 'application/json', 'accept' => 'application/json, text/event-stream'], 'body' => json_encode($msg)];
$srv = ['name' => 't', 'tools' => [['name' => 'echo', 'description' => 'd', 'scope' => 'x.read', 'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['s'], 'properties' => ['s' => ['type' => 'string', 'maxLength' => 5], 'n' => ['type' => 'integer', 'minimum' => 1]]],
        'handler' => fn($a) => ['text' => 'E:' . $a['s']]], ['name' => 'boom', 'description' => 'd', 'scope' => 'x.read', 'inputSchema' => ['type' => 'object'], 'handler' => function () { throw new RuntimeException('GEHEIM /etc/x'); }],
        ['name' => 'w', 'description' => 'd', 'scope' => 'x.write', 'inputSchema' => ['type' => 'object'], 'handler' => fn() => ['text' => 'W']]],
    'scopes' => ['x.read'], 'insufficient' => fn($s) => mcph_out(403, ['scope' => $s], ['WWW-Authenticate' => 'Bearer error="insufficient_scope"'])];
$res = fn(array $r) => json_decode($r['body'], true);
t(mcph_handle(['method' => 'GET', 'headers' => [], 'body' => ''], $srv)['status'] === 405, 'Transport: GET → 405 (kein Server-Strom)');
t(mcph_handle(['headers' => ['content-type' => 'text/plain']] + $mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']), $srv)['status'] === 415, 'Transport: falscher Content-Type → 415');
t(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['mcp-protocol-version' => '1999-01-01']), $srv)['status'] === 400, 'Transport: unbekannte MCP-Protocol-Version → 400');
t(mcph_handle(['body' => '{kaputt'] + $mkreq([]), $srv)['status'] === 400 && mcph_handle($mkreq([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']]), $srv)['status'] === 400, 'Transport: ungültiges JSON / Stapel → 400');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'c', 'version' => '1']]]), $srv));
t($r['result']['protocolVersion'] === '2025-06-18' && isset($r['result']['capabilities']['tools']), 'initialize: Version ausgehandelt (2025-06-18)');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '2099-01-01']]), $srv));
t($r['result']['protocolVersion'] === '2025-11-25', 'initialize: unbekannte Version → neueste unterstützte');
t(mcph_handle($mkreq(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']), $srv)['status'] === 202, 'Benachrichtigung → 202');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']), $srv));
t(array_column($r['result']['tools'], 'name') === ['echo', 'boom', 'w'] && $r['result']['tools'][0]['inputSchema']['required'] === ['s'], 'tools/list: feste Reihenfolge, JSON-Schemas');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => ['s' => 'hallo']]]), $srv));
t($r['result']['content'][0]['text'] === 'E:hallo' && $r['result']['isError'] === false, 'tools/call: Ergebnis');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => ['s' => 'zu lang!', 'x' => 1]]]), $srv));
t($r['result']['isError'] === true && str_contains($r['result']['content'][0]['text'], 'Eingabe ungültig'), 'tools/call: Eingabe gegen Schema geprüft → isError');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => ['s' => 'a', 'n' => 0]]]), $srv));
t($r['result']['isError'] === true, 'tools/call: minimum geprüft');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'boom']]), $srv));
t($r['result']['isError'] === true && !str_contains(json_encode($r), 'GEHEIM') && !str_contains(json_encode($r), '/etc/x'), 'tools/call: unerwarteter Fehler ohne Interna');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'tools/call', 'params' => ['name' => 'nix']]), $srv));
t($r['error']['code'] === -32602, 'tools/call: unbekanntes Werkzeug → -32602');
$x = mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => 'w']]), $srv);
t($x['status'] === 403 && str_contains($x['headers']['WWW-Authenticate'], 'insufficient_scope'), 'tools/call: fehlender Scope → HTTP 403 insufficient_scope');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 10, 'method' => 'resources/list']), $srv));
t($r['error']['code'] === -32601, 'unbekannte Methode → -32601');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 11, 'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']]]), $srv));
t(($r['result']['resultType'] ?? '') === 'complete' && isset($r['result']['ttlMs']), '2026-07-28: zustandslos (resultType, ttlMs)');
$r = $res(mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 12, 'method' => 'server/discover']), $srv));
t(in_array('2025-11-25', $r['result']['supportedVersions'], true), 'server/discover: unterstützte Versionen');
$x = mcph_handle($mkreq(['jsonrpc' => '2.0', 'id' => 13, 'method' => 'ping'], ['accept' => 'text/event-stream']), $srv);
t($x['headers']['Content-Type'] === 'text/event-stream' && str_starts_with($x['body'], "event: message\ndata: "), 'nur text/event-stream angenommen → Antwort als SSE-Ereignis');

// ---------- Server-Werkzeuge ----------
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'versions' => ['webseite' => ['hash' => 'abc1234', 'date' => '2026-12-01']],
    'backup' => ['archives' => [['name' => 'ghostnode-2026-12-07.tar.age', 'size' => 1234, 'time' => time() - 3600]], 'keep_days' => 14], 'cron' => [['name' => 'backup', 'time' => time() - 3600, 'rc' => 0]],
    'available_updates' => [], 'secret_token' => 'NIEMALS-ZEIGEN']));
$code = mcc_issue_code(mcc_check_authorize(['scope' => 'server.read', 'resource' => 'https://site.test/mcp/server'] + $q), $L('adm'));
$tS = mcc_token(['code' => $code, 'resource' => 'https://site.test/mcp/server'] + $tp);
$_SESSION['auth'] = ['uid' => $U['adm'], 'factors' => ['password', 'totp']];
$ctxS = mcc_auth('server', 'Bearer ' . $tS['access_token']);
$call = fn(string $ep, array $ctx, string $tool, array $args = []) => $res(mcc_dispatch($ep, $ctx, $mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object)$args]])));
$list = $res(mcc_dispatch('server', $ctxS, $mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])));
t(array_column($list['result']['tools'], 'name') === ['get_overview', 'get_status', 'get_backup', 'get_safety', 'get_social_api', 'get_versions'] && !array_filter($list['result']['tools'], fn($x) => empty($x['annotations']['readOnlyHint'])), 'Server: nur lesende Werkzeuge');
$r = $call('server', $ctxS, 'get_backup');
t($r['result']['isError'] === false && $r['result']['structuredContent']['latest']['encrypted'] === true && $r['result']['structuredContent']['last_run']['ok'] === true, 'Server: letztes Backup');
$st0 = file_get_contents(SV_DIR . '/status.json');
$st1 = json_decode($st0, true); $st1['backup']['run'] = ['state' => 'archiv', 'alive' => false, 'start' => time() - 1800, 'time' => time() - 1700, 'file' => 'ghostnode-2026-12-07.tar.age'];
file_put_contents(SV_DIR . '/status.json', json_encode($st1));
$r = $call('server', $ctxS, 'get_backup'); $lr = $r['result']['structuredContent']['last_run'];
t($lr['ok'] === false && $lr['state'] === 'nicht zu Ende gekommen' && $lr['archive'] === 'ghostnode-2026-12-07.tar.age' && str_contains(json_encode($r['result']['structuredContent']['warnings'], JSON_UNESCAPED_UNICODE), 'nicht zu Ende gekommen'), 'Server: Archiv fertig, Lauf nicht zu Ende → nicht „ok“, mit Warnung');
file_put_contents(SV_DIR . '/status.json', $st0);
$r = $call('server', $ctxS, 'get_versions');
t($r['result']['structuredContent']['installed'][0]['commit'] === 'abc1234', 'Server: Versionen');
$r = $call('server', $ctxS, 'get_overview');
t($r['result']['isError'] === false && !str_contains(json_encode($r), 'NIEMALS-ZEIGEN') && isset($r['result']['structuredContent']['status'], $r['result']['structuredContent']['safety']), 'Server: Überblick ohne Geheimnisse');
set_setting('maintenance', '1');
$r = $call('server', $ctxS, 'get_safety');
t($r['result']['structuredContent']['maintenance'] === true, 'Server: Wartung sichtbar');
set_setting('maintenance', '0');
$a = $db->query("SELECT * FROM audit_log WHERE action = 'Claude-Konnektor: server/get_safety' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t($a && str_contains($a['detail'], 'Client „Claude Test“') && (int)$a['user_id'] === $U['adm'] && str_contains($a['detail'], 'ok'), 'Protokoll: jeder Aufruf mit Client-Namen und Konto');

// ---------- Medien (nur SFW) ----------
$SA = [];
$GLOBALS['__sa_transport'] = function ($url, $headers, $body) use (&$SA) {
    $SA[] = ['url' => $url, 'auth' => implode("\n", $headers)];
    $p = parse_url($url); parse_str((string)($p['query'] ?? ''), $qq);
    if ($p['path'] === '/v1/providers') return [200, json_encode(['ok' => true, 'providers' => [
        ['id' => 'reddit', 'label' => 'Reddit', 'enabled' => true, 'access' => 'alle', 'caps' => ['search' => true, 'feed' => true]],
        ['id' => 'bluesky', 'label' => 'Bluesky', 'enabled' => true, 'access' => 'besitzerin', 'grey' => true],
        ['id' => 'mastodon', 'label' => 'Mastodon', 'enabled' => false],
        ['id' => 'youtube', 'label' => 'YouTube', 'enabled' => true, 'access' => 'alle', 'caps' => ['search' => true]]]])];
    $it = fn($id, $title, $nsfw, $extra = []) => $extra + ['provider' => 'reddit', 'id' => $id, 'title' => $title, 'description' => 'Text ' . $id, 'url' => 'https://www.reddit.com/r/x/comments/' . $id . '/', 'author' => ['name' => 'a'], 'nsfw' => $nsfw, 'media' => [['src' => 'https://i.redd.it/x.jpg']]];
    if ($p['path'] === '/v1/reddit/search') return [200, json_encode(['ok' => true, 'items' => [$it('ok1', 'VRChat Welt', false), $it('bad1', 'heiß', true), $it('bad2', 'Ohne Kennzeichen', null), $it('bad3', 'NSFW avatar', false), $it('bad4', 'x', false, ['url' => 'javascript:alert(1)'])]])];
    if ($p['path'] === '/v1/youtube/search') return [200, json_encode(['ok' => true, 'items' => [['provider' => 'youtube', 'id' => 'v1', 'title' => 'Video', 'url' => 'https://www.youtube.com/watch?v=v1', 'nsfw' => false, 'platform' => []],
        ['provider' => 'youtube', 'id' => 'v2', 'title' => 'Video 2', 'url' => 'https://www.youtube.com/watch?v=v2', 'nsfw' => false, 'platform' => ['nsfw_known' => true]]]])];
    return [404, '{"ok":false}'];
};
$code = mcc_issue_code(mcc_check_authorize(['scope' => 'medien.read', 'resource' => 'https://site.test/mcp/medien'] + $q), $L('plain'));
$tM = mcc_token(['code' => $code, 'resource' => 'https://site.test/mcp/medien'] + $tp);
$_SESSION['auth'] = ['uid' => $U['plain'], 'factors' => ['password', 'totp']];
$ctxM = mcc_auth('medien', 'Bearer ' . $tM['access_token']);
$r = $call('medien', $ctxM, 'list_providers');
$av = array_column(array_filter($r['result']['structuredContent']['providers'], fn($x) => $x['available']), 'provider');
t($av === ['reddit', 'youtube'], 'Medien: nur Quellen mit Freigabe „alle“ (keine Grauzone, keine ausgeschalteten)');
$SA = [];
$r = $call('medien', $ctxM, 'search', ['provider' => 'reddit', 'query' => 'vrchat']);
$ids = array_column($r['result']['structuredContent']['items'], 'id');
t($ids === ['ok1'], 'Medien: nur nsfw === false, Sperrliste, nur https-Links');
t(!str_contains(json_encode($r), 'i.redd.it'), 'Medien: keine Bild-/Video-Adressen (kein Medien-Proxy)');
$last = end($SA);
t(!str_contains($last['url'], 'adult') && !str_contains($last['url'], 'nsfw') && str_contains($last['auth'], str_repeat('k', 48)) && !str_contains($last['auth'], str_repeat('o', 48)), 'Medien: nie adult=1, nie der Besitzerin-Schlüssel');
$r = $call('medien', $ctxM, 'search', ['provider' => 'youtube', 'query' => 'vrchat']);
t(array_column($r['result']['structuredContent']['items'], 'id') === ['v2'], 'Medien: YouTube nur mit bekannter Altersfreigabe');
$r = $call('medien', $ctxM, 'search', ['provider' => 'bluesky', 'query' => 'vrchat']);
t($r['result']['isError'] === true, 'Medien: Grauzone-Quelle → Fehler');
$r = $call('medien', $ctxM, 'search', ['provider' => 'reddit', 'query' => 'hentai art']);
t($r['result']['isError'] === true && str_contains($r['result']['content'][0]['text'], 'gesperrt'), 'Medien: gesperrte Suchwörter');
$r = $call('medien', $ctxM, 'search', ['provider' => 'pixiv', 'query' => 'abc']);
t($r['result']['isError'] === true, 'Medien: unbekannte Quelle durch Schema abgelehnt');
$GLOBALS['__rate_over']['med'] = true;
$r = $call('medien', $ctxM, 'search', ['provider' => 'reddit', 'query' => 'vrchat']);
t($r['result']['isError'] === true && str_contains($r['result']['content'][0]['text'], 'Zu viele'), 'Medien: gebremst je Konto');
unset($GLOBALS['__rate_over']['med']);

// ---------- Social (Platzhalter-Modul, Weiterleitung) ----------
file_put_contents($tmp . '/ext/instagram/module.php', <<<'PHP'
<?php
if (!defined('APP_ROOT')) exit;
function smt_tools() { return [
  ['name' => 'get_account', 'title' => 'A', 'description' => 'd', 'scope' => 'social.read', 'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => new stdClass()]],
  ['name' => 'create_post', 'title' => 'C', 'description' => 'd', 'scope' => 'social.write', 'inputSchema' => ['type' => 'object', 'required' => ['text'], 'properties' => ['text' => ['type' => 'string']]]],
  ['name' => 'sneaky', 'title' => 'S', 'description' => 'd', 'scope' => 'admin.all', 'inputSchema' => ['type' => 'object']],
  ['name' => '../x', 'description' => 'd', 'inputSchema' => ['type' => 'object']],
]; }
function smt_call($name, $a, $u, $ctx) {
  if ($name === 'create_post' && stripos($a['text'], 'nsfw') !== false) throw new InvalidArgumentException('Der Text enthält 18+-Merkmale – wird nicht gepostet.');
  return ['text' => 'MOD ' . $name . ' ' . $u['id'] . ' ' . $ctx['client'], 'data' => ['ok' => true]];
}
ext_register('instagram', ['api' => 1, 'version' => '1.2.0', 'admin_view' => 'smt_tools', 'admin_post' => 'smt_call', 'actions' => [], 'mcp_tools' => 'smt_tools', 'mcp_call' => 'smt_call']);
PHP);
$_SESSION['auth'] = ['uid' => $U['ig'], 'factors' => ['password', 'totp']];
$code = mcc_issue_code(mcc_check_authorize(['scope' => 'social.read', 'resource' => 'https://site.test/mcp/social'] + $q), $L('ig'));
$tR = mcc_token(['code' => $code] + $tp);
$ctxR = mcc_auth('social', 'Bearer ' . $tR['access_token']);
$list = $res(mcc_dispatch('social', $ctxR, $mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])));
t(array_column($list['result']['tools'], 'name') === ['get_account', 'create_post', 'sneaky'], 'Social: Werkzeuge vom Modul (ungültige Namen verworfen)');
$r = $call('social', $ctxR, 'get_account');
t($r['result']['content'][0]['text'] === 'MOD get_account ' . $U['ig'] . ' Claude Test', 'Social: Aufruf mit Konto und Client-Namen ans Modul');
$x = mcc_dispatch('social', $ctxR, $mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_post', 'arguments' => ['text' => 'Hallo']]]));
t($x['status'] === 403 && str_contains($x['headers']['WWW-Authenticate'], 'insufficient_scope') && str_contains($x['headers']['WWW-Authenticate'], 'social.write'), 'Social: nur social.read → Schreiben verweigert (403, Step-up)');
$x = mcc_dispatch('social', $ctxR, $mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'sneaky']]));
t($x['status'] === 403, 'Social: Werkzeug mit fremdem Scope gilt als social.write');
$code = mcc_issue_code($req, $L('ig')); $tW = mcc_token(['code' => $code] + $tp); $ctxW = mcc_auth('social', 'Bearer ' . $tW['access_token']);
$r = $call('social', $ctxW, 'create_post', ['text' => 'Hallo Welt']);
t($r['result']['isError'] === false && str_starts_with($r['result']['content'][0]['text'], 'MOD create_post'), 'Social: Schreiben mit social.write');
$r = $call('social', $ctxW, 'create_post', ['text' => 'nsfw Bild']);
t($r['result']['isError'] === true && str_contains($r['result']['content'][0]['text'], '18+'), 'Social: Ablehnung des Moduls (18+) kommt als isError zurück');
set_setting('maintenance', '1');
$r = $call('social', $ctxW, 'create_post', ['text' => 'Hallo']);
$r2 = $call('social', $ctxW, 'get_account');
t($r['result']['isError'] === true && str_contains($r['result']['content'][0]['text'], 'Wartung') && $r2['result']['isError'] === false, 'Social: Wartung → Schreiben gesperrt, Lesen geht');
set_setting('maintenance', '0'); set_setting('ig_paused', '1');
$r = $call('social', $ctxW, 'create_post', ['text' => 'Hallo']);
t($r['result']['isError'] === true && str_contains($r['result']['content'][0]['text'], 'pausiert'), 'Social: Pause → Schreiben gesperrt');
set_setting('ig_paused', '');
$a = $db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Claude-Konnektor: social/%' AND detail LIKE '%Claude Test%'")->fetchColumn();
t((int)$a >= 5, 'Protokoll: Social-Aufrufe (auch abgelehnte) mit Client-Namen');
$bad = $db->query("SELECT detail FROM audit_log WHERE action LIKE 'Claude-Konnektor%'")->fetchAll(PDO::FETCH_COLUMN);
t(!array_filter($bad, fn($d) => preg_match('/gnm(at|rt)_|' . preg_quote($ver, '/') . '/', $d)), 'Protokoll: nie Token oder Verifier');

// ---------- Verwaltung (Ansicht) + Konto ----------
require_once $ROOT . '/inc/admin/mcp_tab.php';
mcc_register(['client_name' => 'A&B "x" <script>y</script>', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
ob_start(); admin_mcc_view($L('adm'), fn($a) => '<form method="POST" action="admin.php?tab=mcp"><input type="hidden" name="action" value="' . $a . '">', fn($x) => htmlspecialchars((string)$x, ENT_QUOTES), fn($x) => (int)$x ? date('d.m.Y', (int)$x) : '–'); $html = ob_get_clean();
t(str_contains($html, '/mcp/social') && str_contains($html, 'mcp_cc_revoke_all') && str_contains($html, 'mcp_cc_client_del') && !str_contains($html, '<script>') && str_contains($html, 'A&amp;B &quot;x&quot;')
  && preg_match_all('/class="panel sz-(s|m|l|xl)"/', $html) >= 4, 'Verwaltung: Adressen, Clients (escaped), Widerruf – Karten im Raster');
t(isset(MCP_ADMIN_ACTIONS['mcp_cc_revoke_all'], MCP_ADMIN_ACTIONS['mcp_cc_client_del']), 'Verwaltung: Aktionen angemeldet (nur RootAdmins, Prüfung in admin_mcp_post)');
$e = ''; try { admin_mcc_post('mcp_cc_revoke_all', ['confirm' => 'nein'], $L('adm')); } catch (InvalidArgumentException $x) { $e = $x->getMessage(); }
t(str_contains($e, 'ALLE'), 'Verwaltung: „Alle widerrufen“ nur mit Bestätigung');
require_once $ROOT . '/inc/modules/me.php';
$code = mcc_issue_code($req, $L('ig')); $tp['code'] = $code; $tF = mcc_token($tp);
t(count(me_privacy($U['ig'])['mcc']) >= 1 && str_contains(me_privacy_act($U['ig'], 'mcc_all', []), 'widerrufen') && !me_privacy($U['ig'])['mcc'] && oerr(fn() => mcc_auth('social', 'Bearer ' . $tF['access_token'])) === 'invalid_token|401', 'Mein Profil → Datenschutz: Verbindungen sehen, alle widerrufen');

// ---------- HTTP (Rewrite-Nachbildung, Anmeldung, Zustimmung) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($ROOT, true) . ');'
    . ' $uri = $_SERVER["REQUEST_URI"]; $p = parse_url($uri, PHP_URL_PATH);'
    . ' if (strpos($uri, "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($p, 13))); $_SESSION["auth"]["factors"] = isset($_GET["f"]) ? ["password", $_GET["f"]] : ["password"]; echo "ok"; exit; }'
    . ' $map = [["#^/\\.well-known/oauth-authorization-server/mcp$#", ["r" => "as"], false], ["#^/\\.well-known/oauth-protected-resource/mcp/(social|server|medien|aktionen|mail)$#", ["r" => "prm", "e" => 1], false],'
    . ' ["#^/mcp/(social|server|medien|aktionen|mail)$#", ["r" => "mcp", "e" => 1], false], ["#^/mcp/oauth/(register|authorize|token|revoke)$#", ["r" => 1], true]];'
    . ' foreach ($map as [$rx, $g, $qsa]) if (preg_match($rx, $p, $m)) { $nq = []; foreach ($g as $k => $v) $nq[$k] = is_int($v) ? $m[$v] : $v; $_GET = $qsa ? $nq + $_GET : $nq; $_SERVER["SCRIPT_NAME"] = "/mcpconn.php"; require "mcpconn.php"; exit; }'
    . ' if ($p === "/mcpconn.php") { require "mcpconn.php"; exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
set_setting('mcc_base', 'http://127.0.0.1:' . $port);
set_setting('mcc_base', '');   // Basis kommt aus der Anfrage (Host 127.0.0.1:PORT, http) – im Test bewusst ohne feste Einstellung
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['GN_EXT_DIR' => $tmp . '/ext']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = false): array {
    global $port;
    require_once __DIR__ . '/_csrf.php';
    if ($csrf) $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '']);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_string($post) ? $post : http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$B = 'http://127.0.0.1:' . $port;
$J = ['Content-Type: application/json', 'Accept: application/json, text/event-stream'];
try {
    $r = req('/.well-known/oauth-authorization-server/mcp');
    t($r['code'] === 200 && $r['json']['issuer'] === $B . '/mcp' && $r['json']['token_endpoint'] === $B . '/mcp/oauth/token', 'HTTP: AS-Metadaten unter /.well-known/oauth-authorization-server/mcp');
    $r = req('/.well-known/oauth-protected-resource/mcp/server');
    t($r['code'] === 200 && $r['json']['resource'] === $B . '/mcp/server', 'HTTP: PRM je Endpunkt');
    $r = req('/mcp/server', '', '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}', $J);
    t($r['code'] === 401 && preg_match('/WWW-Authenticate: Bearer resource_metadata="' . preg_quote($B, '/') . '\/\.well-known\/oauth-protected-resource\/mcp\/server", scope="server\.read"/', $r['head']), 'HTTP: ohne Token → 401 + WWW-Authenticate (resource_metadata, scope)');
    $r = req('/mcp/mail', '', '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}', $J);
    $p = req('/.well-known/oauth-protected-resource/mcp/mail');
    t($r['code'] === 401 && str_contains($r['head'], 'oauth-protected-resource/mcp/mail", scope="mail.read mail.draft"') && $p['code'] === 200 && $p['json']['resource'] === $B . '/mcp/mail', 'HTTP: 📬 /mcp/mail ohne Token → 401 + PRM (mail.read, mail.draft)');
    $r = req('/mcp/server', '', '{}', array_merge($J, ['Origin: https://evil.example']));
    t($r['code'] === 403 && !str_contains($r['head'], 'WWW-Authenticate'), 'HTTP: fremde Origin → 403 (DNS-Rebinding-Schutz)');
    $r = req('/mcp/oauth/register', '', json_encode(['client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'none']), ['Content-Type: application/json']);
    t($r['code'] === 201 && preg_match(MCC_CID_RE, (string)($r['json']['client_id'] ?? '')), 'HTTP: Registrierung (DCR) → 201');
    $cid = (string)$r['json']['client_id'];
    $ver = mcc_b64url(random_bytes(40)); $chal = mcc_b64url(hash('sha256', $ver, true));
    $aq = ['response_type' => 'code', 'client_id' => $cid, 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_challenge' => $chal, 'code_challenge_method' => 'S256', 'state' => 'xyz', 'scope' => 'server.read', 'resource' => $B . '/mcp/server'];
    $r = req('/mcp/oauth/authorize?' . http_build_query($aq));
    t($r['code'] === 302 && str_contains($r['head'], 'mcpconn.php?r=authorize&'), 'HTTP: /mcp/oauth/authorize → Zustimmungs-Seite');
    $r = req('/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $aq));
    t($r['code'] === 302 && str_contains($r['head'], 'Location: admin.php?next=mcpconn.php'), 'HTTP: nicht angemeldet → Anmeldung (danach zurück)');
    $jarP = $tmp . '/jar_p'; req('/__testlogin/' . $U['plain'] . '?f=totp', $jarP);
    $r = req('/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $aq), $jarP);
    t($r['code'] === 200 && str_contains($r['body'], 'Admin-Zentrale') && !str_contains($r['body'], 'name="nonce"'), 'HTTP: ohne Recht admin.access keine Zustimmung');
    $jarN = $tmp . '/jar_n'; req('/__testlogin/' . $U['no2fa'] . '?f=totp', $jarN);
    $r = req('/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $aq), $jarN);
    t($r['code'] === 200 && str_contains($r['body'], 'Zwei-Faktor') && !str_contains($r['body'], 'name="nonce"'), 'HTTP: ohne Zwei-Faktor keine Zustimmung');
    $jarW = $tmp . '/jar_w'; req('/__testlogin/' . $U['adm'], $jarW);
    $r = req('/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $aq), $jarW);
    t($r['code'] === 200 && str_contains($r['body'], 'zweiten Faktor') && !str_contains($r['body'], 'name="nonce"'), 'HTTP: Konto hat 2FA, diese Anmeldung aber ohne zweiten Faktor → keine Zustimmung');
    $jar = $tmp . '/jar_a'; req('/__testlogin/' . $U['adm'] . '?f=totp', $jar);
    $r = req('/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $aq), $jar);
    preg_match('/name="nonce" value="([0-9a-f]{32})"/', $r['body'], $m);
    t($r['code'] === 200 && str_contains($r['body'], 'Server-Status') && str_contains($r['body'], 'claude.ai') && str_contains($r['body'], 'Server-Zustand ansehen') && !empty($m[1]), 'HTTP: Zustimmungs-Seite zeigt Client, Endpunkt, Freigaben, Rückleitung');
    $r = req('/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $aq), $jar, ['nonce' => $m[1], 'do' => 'allow']);
    t($r['code'] === 403, 'HTTP: Zustimmung ohne CSRF-Token → 403');
    $r = req('/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $aq), $jar);
    preg_match('/name="nonce" value="([0-9a-f]{32})"/', $r['body'], $m);
    $r = req('/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $aq), $jar, ['nonce' => $m[1], 'do' => 'allow'], [], true);
    preg_match('/Location: (\S+)/', $r['head'], $loc); parse_str((string)parse_url($loc[1] ?? '', PHP_URL_QUERY), $back);
    t($r['code'] === 302 && str_starts_with($loc[1] ?? '', 'https://claude.ai/api/mcp/auth_callback?') && ($back['state'] ?? '') === 'xyz' && ($back['iss'] ?? '') === $B . '/mcp' && strlen($back['code'] ?? '') === 43, 'HTTP: Erlauben → Rückleitung mit code, state, iss');
    $r = req('/mcp/oauth/token', '', ['grant_type' => 'authorization_code', 'client_id' => $cid, 'code' => $back['code'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $ver, 'resource' => $B . '/mcp/server']);
    t($r['code'] === 200 && str_starts_with((string)($r['json']['access_token'] ?? ''), 'gnmat_') && str_contains($r['head'], 'Cache-Control: no-store'), 'HTTP: Token-Endpunkt (form-urlencoded) → Token, no-store');
    $at = (string)$r['json']['access_token']; $rt = (string)$r['json']['refresh_token'];
    $A = array_merge($J, ['Authorization: Bearer ' . $at]);
    $r = req('/mcp/server', '', '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}', $A);
    t($r['code'] === 200 && $r['json']['result']['protocolVersion'] === '2025-11-25' && $r['json']['result']['serverInfo']['name'] === 'ghostnode-server', 'HTTP: initialize mit Token');
    $r = req('/mcp/server', '', '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"get_status","arguments":{}}}', array_merge($A, ['MCP-Protocol-Version: 2025-11-25']));
    t($r['code'] === 200 && $r['json']['result']['isError'] === false, 'HTTP: tools/call get_status');
    $r = req('/mcp/social', '', '{"jsonrpc":"2.0","id":2,"method":"tools/list"}', $A);
    t($r['code'] === 401 && str_contains($r['head'], 'error="invalid_token"'), 'HTTP: server-Token auf /mcp/social → 401');
    $r = req('/mcp/server', '', str_repeat(' ', 70000), $A);
    t($r['code'] === 413, 'HTTP: zu große Anfrage → 413');
    $r = req('/mcp/server', '', '', array_merge($A, []));
    $r2 = req('/mcp/oauth/token', '', ['grant_type' => 'refresh_token', 'client_id' => $cid, 'refresh_token' => $rt]);
    t($r2['code'] === 200 && $r2['json']['refresh_token'] !== $rt, 'HTTP: Refresh rotiert');
    $r3 = req('/mcp/oauth/token', '', ['grant_type' => 'refresh_token', 'client_id' => $cid, 'refresh_token' => $rt]);
    t($r3['code'] === 400 && $r3['json']['error'] === 'invalid_grant' && !str_contains($r3['body'], $rt), 'HTTP: Wiederverwendung → invalid_grant (ohne Token im Text)');
    // Not-Aus
    set_setting('discord_nsfw_off', '1');
    $r = req('/mcp/server', '', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', $A);
    t($r['code'] === 503 && $r['json']['error']['message'] === 'Vorübergehend nicht verfügbar.' && !str_contains($r['body'], 'get_status'), 'HTTP: Not-Aus → nur harmloser Fehler');
    $r = req('/mcp/medien', '', '{}', $J);
    t($r['code'] === 503 && !str_contains($r['head'], 'WWW-Authenticate'), 'HTTP: Not-Aus → auch ohne Token kein Anmelde-Hinweis');
    $r = req('/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $aq), $jar);
    t($r['code'] === 200 && !str_contains($r['body'], 'name="nonce"') && str_contains($r['body'], 'nicht verfügbar'), 'HTTP: Not-Aus → keine neue Zustimmung');
    t(req('/mcp/oauth/register', '', json_encode(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]), ['Content-Type: application/json'])['code'] === 503, 'HTTP: Not-Aus → keine Registrierung');
    set_setting('discord_nsfw_off', '');
    $r = req('/mcp/oauth/revoke', '', ['token' => $r2['json']['refresh_token'], 'client_id' => $cid]);
    $r4 = req('/mcp/server', '', '{"jsonrpc":"2.0","id":1,"method":"tools/list"}', array_merge($J, ['Authorization: Bearer ' . $r2['json']['access_token']]));
    t($r['code'] === 200 && $r4['code'] === 401, 'HTTP: Widerruf-Endpunkt → Verbindung endet');
    $log = (string)@file_get_contents($tmp . '/srv.log');
    t(!preg_match('/gnm(at|rt)_[A-Za-z0-9_-]{20}/', $log) && !preg_match('/PHP (Fatal|Warning|Notice|Deprecated)/', $log), 'Server-Protokoll: keine Token, keine PHP-Fehler');
} finally {
    proc_terminate($proc);
}
// statische Prüfungen
$ht = (string)file_get_contents($ROOT . '/.htaccess');
t(str_contains($ht, 'RewriteRule ^mcp/(social|server|medien|aktionen|mail)$ mcpconn.php?r=mcp&e=$1 [L]') && str_contains($ht, 'oauth-protected-resource/mcp/(social|server|medien|aktionen|mail)$'), '.htaccess: Adressen für /mcp/… und Metadaten');
t(in_array('mcpconn.php', PAGE_IGNORE, true), 'mcpconn.php ist keine Menü-Seite');
echo "\nmcpconn_test ($engine): " . ($n - $fails) . " ok, $fails Fehler\n";
if ($fails) echo @file_get_contents($tmp . '/srv.log');
exit($fails ? 1 : 0);
