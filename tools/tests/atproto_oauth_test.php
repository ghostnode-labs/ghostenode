<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * AT-Protokoll-OAuth (inc/modules/atproto_oauth.php, inc/modules/ghostlabels.php Anmeldung): Ablauf und Angriffe – nur Attrappen.
 *   php tools/tests/atproto_oauth_test.php     php tools/ci/my.php tools/tests/atproto_oauth_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnatp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '203.0.113.91'; $_SERVER['HTTP_HOST'] = 'site-test.de';
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostlabels.php';
$GLOBALS['FAKE_FILE'] = $tmp . '/fake.json';
require __DIR__ . '/_lbl_fake.php';
ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$why = function (callable $f): string { try { $f(); return ''; } catch (AtpError | LblError $e) { return $e->getMessage() ?: '?'; } };
$set = function (array $cfg = []) { $GLOBALS['FAKE'] = $cfg; $GLOBALS['FAKE_CALLS'] = []; @unlink($GLOBALS['FAKE_FILE']); };
$calls = fn(string $needle) => count(array_filter($GLOBALS['FAKE_CALLS'], fn($c) => str_contains($c, $needle)));
set_setting('site_url', 'https://site-test.de');
$db = site_db();

// ---------- guter Ablauf ----------
$set();
$url = lbl_login_start('@' . strtoupper(FK_HANDLE), 'sitzung-1');
$par = fk_state()['par'];
t(str_starts_with($url, FK_AS . '/authorize?client_id=https%3A%2F%2Fsite-test.de%2Flabels-client.json&request_uri=urn'), 'Weiterleitung nur mit client_id und request_uri');
t($par['scope'] === 'atproto' && $par['code_challenge_method'] === 'S256' && $par['redirect_uri'] === 'https://site-test.de/labels.php?cb=1' && $par['login_hint'] === FK_HANDLE && $par['response_type'] === 'code', 'PAR: Umfang nur atproto, PKCE S256, Rücksprung');
t($calls('POST ' . FK_AS . '/par') === 2, 'DPoP-Nonce: genau eine Wiederholung bei PAR');
$dump = json_encode($db->query('SELECT * FROM lbl_state')->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dump, $par['state']) && !str_contains($dump, 'PRIVATE KEY') && str_contains($dump, 'gcm:'), 'state nur als Prüfsumme, Schlüssel und Verifier verschlüsselt');
$q = ['cb' => '1', 'state' => $par['state'], 'iss' => FK_AS, 'code' => 'CODE-OK'];
t($why(fn() => lbl_login_finish($q, 'andere-sitzung')) !== '' && (int)$db->query('SELECT COUNT(*) FROM lbl_state')->fetchColumn() === 1, 'fremde Sitzung: abgelehnt, state bleibt für die richtige');
t($why(fn() => lbl_login_finish($q, '')) !== '', 'ohne Sitzungswert abgelehnt');
$GLOBALS['FAKE_CALLS'] = [];
$r = lbl_login_finish($q, 'sitzung-1');
t($r === ['did' => FK_DID, 'handle' => FK_HANDLE], 'Anmeldung: DID und Handle');
t($calls('POST ' . FK_AS . '/token') === 2 && $calls(FK_PDS . '/.well-known/oauth-protected-resource') === 1, 'Token mit Nonce-Wiederholung, Anmeldeserver der DID danach erneut geprüft');
$all = '';
foreach (db_tables($db) as $tb) $all .= json_encode($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($all, 'GEHEIM-'), 'Token werden nirgends gespeichert');
t($why(fn() => lbl_login_finish($q, 'sitzung-1')) !== '', 'state ist einmalig (Wiederholung abgelehnt)');
t($why(fn() => lbl_login_finish(['state' => 'erfunden', 'iss' => FK_AS, 'code' => 'CODE-OK'], 'sitzung-1')) !== '', 'erfundener state abgelehnt');

/** frischer Ablauf, dann Verstellung, dann Rückkehr */
$finish = function (array $later = [], array $query = []) use ($set, $why): string {
    $set();
    lbl_login_start(FK_HANDLE, 's');
    $st = fk_state();
    $GLOBALS['FAKE'] = $later; $GLOBALS['FAKE_CALLS'] = [];
    $q = $query + ['state' => $st['par']['state'], 'iss' => FK_AS, 'code' => 'CODE-OK'];
    return $why(fn() => lbl_login_finish(array_filter($q, fn($v) => $v !== null), 's'));
};
t($finish() === '', 'Gegenprobe: ohne Verstellung klappt es');
t($finish([], ['iss' => 'https://boese.beispiel.de']) !== '' && $calls('/token') === 0, 'falscher iss: abgelehnt, kein Token-Abruf');
t($finish([], ['iss' => null]) !== '' && $calls('/token') === 0, 'fehlender iss: abgelehnt');
t($finish([], ['code' => null, 'error' => 'access_denied']) !== '' && $calls('/token') === 0, 'Abbruch beim Anmeldeserver');
t(str_contains($finish(['token' => ['sub' => 'did:plc:cccccccccccccccccccccccc']]), 'anderes Konto'), 'falscher sub abgelehnt');
t($finish(['token' => ['scope' => 'transition:generic']]) !== '', 'ohne Umfang atproto abgelehnt');
t($finish(['token' => ['token_type' => 'Bearer']]) !== '', 'ohne DPoP-Token abgelehnt');
// der Bluesky-Server der DID nennt inzwischen einen anderen Anmeldeserver (dessen Metadaten in Ordnung sind)
$fremd = 'https://fremd.beispiel.de';
$meta = ['issuer' => $fremd, 'authorization_endpoint' => "$fremd/a", 'token_endpoint' => "$fremd/t", 'pushed_authorization_request_endpoint' => "$fremd/p", 'response_types_supported' => ['code'],
    'grant_types_supported' => ['authorization_code'], 'code_challenge_methods_supported' => ['S256'], 'token_endpoint_auth_methods_supported' => ['none'], 'dpop_signing_alg_values_supported' => ['ES256'],
    'scopes_supported' => ['atproto'], 'authorization_response_iss_parameter_supported' => true, 'require_pushed_authorization_requests' => true, 'client_id_metadata_document_supported' => true];
$j = fn(array $d) => ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode($d)];
t(str_contains($finish(['http' => [FK_PDS . '/.well-known/oauth-protected-resource' => $j(['authorization_servers' => [$fremd]]), "$fremd/.well-known/oauth-authorization-server" => $j($meta)]]), 'gehört nicht'), 'Anmeldeserver gehört nicht (mehr) zur DID: abgelehnt');
$set();
lbl_login_start(FK_HANDLE, 's'); $st = fk_state()['par']['state'];
$db->exec('UPDATE lbl_state SET expires = 1');
t($why(fn() => lbl_login_finish(['state' => $st, 'iss' => FK_AS, 'code' => 'CODE-OK'], 's')) !== '', 'abgelaufener state');

// ---------- Auflösung und Anmeldeserver ----------
$start = function (array $cfg, string $input = FK_HANDLE) use ($set, $why): string { $set($cfg); return $why(fn() => lbl_login_start($input, 's')); };
t($start([], FK_DID) === '', 'Eingabe als DID (Handle wird gegengeprüft)');
t(str_contains($start(['handle' => 'mallory.beispiel.de']), 'passt nicht'), 'Handle steht nicht im DID-Dokument');
t($start(['handle' => 'mallory.beispiel.de'], FK_DID) !== '', 'DID mit Handle, der nicht zurückzeigt');
t($start(['doc_id' => 'did:plc:cccccccccccccccccccccccc']) !== '', 'DID-Dokument für anderes Konto');
t($start(['dns' => ['_atproto.' . FK_HANDLE => ['did=' . FK_DID, 'did=did:plc:cccccccccccccccccccccccc']]]) !== '', 'zwei verschiedene DNS-Einträge');
t($start(['dns' => [], 'http' => ['https://' . FK_HANDLE . '/.well-known/atproto-did' => ['code' => 200, 'headers' => [], 'body' => FK_DID . "\n"]]]) === '', 'Handle über .well-known');
$wk = 'https://' . FK_HANDLE . '/.well-known/atproto-did'; $to = fn(string $u) => ['code' => 301, 'headers' => ['location' => $u], 'body' => ''];
t($start(['dns' => [], 'http' => [$wk => $to('https://www.beispiel.de/did'), 'https://www.beispiel.de/did' => ['code' => 200, 'headers' => [], 'body' => FK_DID]]]) === '', 'Handle über .well-known mit Weiterleitung (laut Spezifikation erlaubt)');
foreach (['http://www.beispiel.de/did', 'https://www.beispiel.de:8443/did', 'https://intern.beispiel.de/did', 'https://[::1]/did', 'https://169.254.169.254/did'] as $u)
    t($start(['dns' => [], 'ips' => ['intern.beispiel.de' => ['10.0.0.8']], 'http' => [$wk => $to($u), $u => ['code' => 200, 'headers' => [], 'body' => FK_DID]]]) !== '' && $calls($u) === 0, 'SSRF: Weiterleitung des Handle-Nachweises nicht nach ' . $u);
t($start(['as_list' => [FK_AS, 'https://b.beispiel.de']]) !== '', 'mehrere Anmeldeserver abgelehnt');
t($start(['meta' => ['issuer' => 'https://fremd.beispiel.de']]) !== '', 'issuer passt nicht zur Adresse');
foreach (['code_challenge_methods_supported' => ['plain'], 'dpop_signing_alg_values_supported' => ['RS256'], 'require_pushed_authorization_requests' => false, 'authorization_response_iss_parameter_supported' => false, 'scopes_supported' => ['openid']] as $k => $v)
    t($start(['meta' => [$k => $v]]) !== '', 'Metadaten ungenügend: ' . $k);
foreach (['name', 'x.localhost', 'a.internal', '127.0.0.1', 'alice@beispiel.de', 'https://beispiel.de', 'did:web:beispiel.de%3A8443', 'did:plc:kurz', ''] as $bad)
    t($start([], $bad) !== '' && $GLOBALS['FAKE_CALLS'] === [], 'Eingabe abgelehnt ohne Abruf: ' . json_encode($bad));

// ---------- SSRF ----------
t($start(['ips' => [FK_HANDLE => ['127.0.0.1']], 'dns' => []]) !== '' && $GLOBALS['FAKE_CALLS'] === [], 'SSRF: Handle zeigt nach innen');
t($start(['ips' => ['pds.beispiel.de' => ['10.0.0.8']]]) !== '' && $calls(FK_PDS) === 0, 'SSRF: PDS im privaten Netz');
t($start(['ips' => ['auth.beispiel.de' => ['169.254.169.254']]]) !== '' && $calls(FK_AS) === 0, 'SSRF: Anmeldeserver im Link-Local-Netz');
t($start(['ips' => ['auth.beispiel.de' => ['93.184.216.34', '::1']]]) !== '', 'SSRF: eine von mehreren Adressen ist intern');
foreach (['http://pds.beispiel.de', 'https://pds.beispiel.de:8443', 'https://pds.beispiel.de/pfad', 'https://u:p@pds.beispiel.de', 'https://127.0.0.1'] as $pds) t($start(['pds' => $pds]) !== '', 'PDS-Adresse abgelehnt: ' . $pds);
t($start(['ips' => ['intern.beispiel.de' => ['192.168.0.5']], 'meta' => ['token_endpoint' => 'https://intern.beispiel.de/token']]) !== '', 'SSRF: Token-Adresse aus den Metadaten im privaten Netz');
t($start(['meta' => ['authorization_endpoint' => 'javascript:alert(1)']]) !== '', 'Weiterleitungsziel nur https');

// ---------- Weiterleitungen und Größe ----------
$red = ['code' => 302, 'headers' => ['location' => 'https://anders.beispiel.de/x'], 'body' => ''];
foreach ([ATP_PLC . '/' . FK_DID, FK_PDS . '/.well-known/oauth-protected-resource', FK_AS . '/.well-known/oauth-authorization-server', FK_AS . '/par'] as $u)
    t($start(['http' => [$u => $red]]) !== '' && $calls('anders.beispiel.de') === 0, 'Weiterleitung wird nicht verfolgt: ' . $u);
t($start(['http' => [ATP_PLC . '/' . FK_DID => ['code' => 200, 'headers' => [], 'body' => str_repeat(' ', ATP_MAX + 1) . '{}']]]) !== '', 'zu große Antwort abgelehnt');

echo $fails ? "$fails von $n fehlgeschlagen\n" : "Alle $n Tests bestanden\n";
exit($fails ? 1 : 0);
