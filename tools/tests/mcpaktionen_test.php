<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für den Claude-Konnektor „🛠 Server-Aktionen“ (/mcp/aktionen: inc/modules/mcpconn_aktionen.php, Freigabe-Anfragen in inc/modules/freigabe.php,
 * Admin-App adminapi a=approvals|approval_approve|approval_deny). NUR Attrappen: Agent-Ordner + status.json in einem Wegwerf-Ordner, eigene
 * P-256-Testschlüssel, Testkonten – kein echter Root-Befehl, kein Netz.
 *   php tools/tests/mcpaktionen_test.php            (SQLite)
 *   php my.php tools/tests/mcpaktionen_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Geprüft: Endpunkt/Scopes/Recht, nur Besitzerin (auch nicht mit dem Recht, nie „Ansicht als Rolle“), feste Liste (unbekannte Werkzeuge, Dienste,
 * Protokolle und Einschleus-Versuche abgelehnt), Lesen ohne Freigabe, Ändern nur über eine Freigabe-Anfrage, die nur die Besitzerin auf IHREM
 * Gerät bestätigt, Auftragsdatei mit Geräte-Signatur und „via: claude“, Ablauf, Not-Aus, Wartung, Bremsen, Schwärzen, Kürzen, Protokoll.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$ROOT = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/gnmca-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.61'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/mcpconn.php';
require_once $ROOT . '/inc/core/pages.php';
require_once $ROOT . '/inc/core/accounts.php';
require_once $ROOT . '/inc/core/webauthn.php';
require_once $ROOT . '/inc/admin/server_tab.php';
require_once $ROOT . '/inc/modules/admindev.php';
require_once $ROOT . '/inc/modules/mcpconn.php';
require_once $ROOT . '/inc/modules/mcpconn_tools.php';
require_once $ROOT . '/inc/modules/mcpconn_aktionen.php';
register_shutdown_function(function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });
ini_set('error_log', $tmp . '/php.log');
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function oerr(callable $f): string { try { $f(); } catch (MccError $e) { return $e->err . '|' . $e->status; } return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
foreach (['tasks_mode' => 'off', 'discord_nsfw_off' => '', 'maintenance' => '0', 'maintenance_from' => '', 'maintenance_until' => '', 'server_stepup' => '0', 'mcc_redirects' => '', 'mcc_origins' => '', 'mcc_base' => ''] as $k => $v) set_setting($k, $v);
$GLOBALS['__mcc_rate'] = fn($k, $m) => !empty($GLOBALS['__rate_over'][explode('|', $k)[0]]);
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$jobs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[basename($f, '.json')] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$result = fn(string $id, array $d) => file_put_contents(SV_DIR . '/results/' . $id . '.json', json_encode($d + ['id' => $id]));

// ---------- Konten, Geräte, Status ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(2));
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name, is_system) VALUES (?, 0)')->execute(['MCA' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$owner = auth_account(); if (!$owner) { auth_create('mcaown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$rAll = $mkrole(['admin.access', 'system.manage', 'server.actions', 'audit.view']);
$S = auth_create('mcasup' . $sfx, $PW, $rAll);   // RootAdmin mit dem Recht server.actions – aber nicht die Besitzerin
foreach ([$O, $S] as $id) $db->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$id]);
file_put_contents(SV_SUPERUSERS_FILE, $owner['username'] . "\nmcasup$sfx\n");
$uO = user_load($O); $uS = user_load($S);
$mkkey = function () { $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); $pem = openssl_pkey_get_details($k)['key'];
    return [$k, base64_encode(base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)))]; };
$api = function (string $method, string $a, $body = null) { $get = ['v' => '1', 'a' => $a]; return adm_handle(['method' => $method, 'uri' => '/adminapi.php?' . http_build_query($get), 'body' => $body === null ? '' : json_encode($body), 'get' => $get, 'headers' => [], 'https' => true]); };
$pair = function (array $iss, string $pub) use ($api) { [, $j] = $api('POST', 'pair', ['code' => $iss['shown'], 'pubkey' => $pub, 'device_name' => 'T', 'kind' => 'phone']); return (string)($j['device_id'] ?? ''); };
$signed = function (string $dev, $key, string $method, string $a, $body = null) {
    $get = ['v' => '1', 'a' => $a]; $uri = '/adminapi.php?' . http_build_query($get); $raw = $body === null ? '' : json_encode($body);
    $ts = (string)adm_now(); $nonce = bin2hex(random_bytes(16));
    openssl_sign(adm_sig_text($method, $uri, $ts, $nonce, $raw), $sig, $key, OPENSSL_ALGO_SHA256);
    return adm_handle(['method' => $method, 'uri' => $uri, 'body' => $raw, 'get' => $get, 'headers' => ['X-GN-Device' => $dev, 'X-GN-Ts' => $ts, 'X-GN-Nonce' => $nonce, 'X-GN-Sig' => base64_encode($sig)], 'https' => true]);
};
$sign = function ($key, string $text) { openssl_sign($text, $s, $key, OPENSSL_ALGO_SHA256); return base64_encode($s); };
[$kO, $pubO] = $mkkey(); [$kS, $pubS] = $mkkey();
$devO = $pair(adm_issue(null, $O, ['kind' => 'phone']), $pubO); $devS = $pair(adm_issue(null, $S, ['kind' => 'phone']), $pubS);
$fpO = adm_key_fp($pubO); $fpS = adm_key_fp($pubS);
$status = function (string $appr = 'an', array $extra = []) use ($fpO, $fpS) {
    file_put_contents(SV_DIR . '/status.json', json_encode($extra + ['time' => time(), 'otp' => false, 'cpus' => 4, 'uptime' => 86400, 'load' => [0.5, 0.4, 0.3],
        'mem' => ['total' => 8 * 1073741824, 'avail' => 6 * 1073741824], 'swap' => ['total' => 0, 'free' => 0],
        'disks' => [['mount' => '/', 'labels' => ['System', 'Webseite'], 'total' => 100 * 1073741824, 'used' => 40 * 1073741824, 'free' => 60 * 1073741824]],
        'services' => [['name' => 'nginx', 'active' => true], ['name' => 'apache2', 'active' => true], ['name' => 'mariadb', 'active' => false], ['name' => 'ghostnode-mastodon', 'active' => true]],
        'secret_token' => 'NIEMALS-ZEIGEN', 'approvers' => ['state' => $appr, 'count' => $appr === 'an' ? 2 : 0, 'fps' => $appr === 'an' ? [$fpO, $fpS] : [], 'error' => '']]));
};
$status();
t($devO !== '' && $devS !== '' && sv_is_superuser($uO) && sv_is_superuser($uS), 'Testkonten + Geräte (Besitzerin, weiterer RootAdmin) (' . $engine . ')');

// ---------- Endpunkt, Scopes, Recht ----------
t(isset(MCC_ENDPOINTS['aktionen']) && MCC_ENDPOINTS['aktionen'][2] === 'server.actions' && MCC_ENDPOINTS['aktionen'][3] === ['aktionen.read', 'aktionen.write'] && in_array('aktionen', MCC_OWNER_ONLY, true),
  'Endpunkt /mcp/aktionen: Recht server.actions, Scopes aktionen.read/aktionen.write, nur Besitzerin');
t(isset(PERMISSIONS['server.actions'], ROLE_PERM_TITLES['server.actions']) && in_array('server.actions', role_permissions(1, true), true), 'Recht server.actions existiert (mit Kurztitel)');
t(mcc_prm('aktionen')['resource'] === 'https://site.test/mcp/aktionen' && mcc_prm('aktionen')['scopes_supported'] === ['aktionen.read', 'aktionen.write'], 'PRM für /mcp/aktionen');
t(mcc_user_block($uO, 'aktionen', false) === '', 'Besitzerin darf verbinden');
t(str_contains(mcc_user_block($uS, 'aktionen', false), 'nur die Besitzerin'), 'anderer RootAdmin MIT Recht server.actions → verweigert (nur Besitzerin)');
t(mcc_user_block(['preview' => 1] + $uO, 'aktionen', false) !== '', 'Besitzerin in „Ansicht als Rolle“ → verweigert');
$db->prepare("UPDATE users SET totp_secret = '' WHERE id = ?")->execute([$O]);
t(str_contains(mcc_user_block(user_load($O), 'aktionen', false), 'Zwei-Faktor'), 'ohne Zwei-Faktor → verweigert');
$db->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$O]);

$reg = mcc_register(['client_name' => 'Claude Test', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'token_endpoint_auth_method' => 'none']);
$ver = mcc_b64url(random_bytes(40)); $chal = mcc_b64url(hash('sha256', $ver, true));
$q = ['response_type' => 'code', 'client_id' => $reg['client_id'], 'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_challenge' => $chal, 'code_challenge_method' => 'S256', 'state' => 's', 'resource' => 'https://site.test/mcp/aktionen'];
$tokFor = function (array $u, string $scope) use ($q, $ver) {
    $req = mcc_check_authorize(['scope' => $scope] + $q);
    return mcc_token(['grant_type' => 'authorization_code', 'client_id' => $q['client_id'], 'code' => mcc_issue_code($req, $u), 'redirect_uri' => $q['redirect_uri'], 'code_verifier' => $ver, 'resource' => $q['resource']]);
};
$eS = oerr(fn() => $tokFor($uS, 'aktionen.read aktionen.write'));
t($eS !== '' && !(int)$one("SELECT COUNT(*) FROM mcc_tokens WHERE user_id = ? AND endpoint = 'aktionen' AND revoked = 0", [$S]), 'anderer RootAdmin bekommt kein Token für /mcp/aktionen (' . $eS . ')');
$tW = $tokFor($uO, 'aktionen.read aktionen.write'); $tR = $tokFor($uO, 'aktionen.read');
$ctxW = mcc_auth('aktionen', 'Bearer ' . $tW['access_token']); $ctxR = mcc_auth('aktionen', 'Bearer ' . $tR['access_token']);
t($ctxW['scopes'] === ['aktionen.read', 'aktionen.write'] && $ctxR['scopes'] === ['aktionen.read'], 'Besitzerin: Token mit Lese- bzw. Lese+Schreib-Freigabe');
t(oerr(fn() => mcc_auth('server', 'Bearer ' . $tW['access_token'])) === 'invalid_token|401', 'Audience: aktionen-Token gilt nicht auf /mcp/server');

$mkreq = fn(array $msg) => ['method' => 'POST', 'headers' => ['content-type' => 'application/json', 'accept' => 'application/json'], 'body' => json_encode($msg)];
$res = fn(array $r) => json_decode($r['body'], true);
$raw = fn(array $ctx, string $tool, $args = []) => mcc_dispatch('aktionen', $ctx, $mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object)$args]]));
$call = fn(array $ctx, string $tool, array $args = []) => $res($raw($ctx, $tool, $args));
$ok = fn(array $r) => ($r['result']['isError'] ?? true) === false;
$err = fn(array $r, string $needle = '') => ($r['result']['isError'] ?? false) === true && ($needle === '' || str_contains((string)$r['result']['content'][0]['text'], $needle));
$sc = fn(array $r) => (array)($r['result']['structuredContent'] ?? []);

$list = $res(mcc_dispatch('aktionen', $ctxW, $mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])));
$names = array_column($list['result']['tools'], 'name');
t($names === ['dienste', 'speicher', 'pruefung', 'protokoll', 'tempo_status', 'mastodon_status', 'mastodon_quelle_status', 'status_anfrage', 'backup_starten', 'dienst_neustarten', 'wartung', 'update_starten', 'update_freigeben', 'mastodon_quelle'],
  'Werkzeuge: feste Liste (kein freier Befehl)');
$byName = array_column($list['result']['tools'], null, 'name');
t(!array_filter(['dienste', 'speicher', 'pruefung', 'protokoll', 'status_anfrage'], fn($x) => empty($byName[$x]['annotations']['readOnlyHint']))
  && !array_filter(['backup_starten', 'dienst_neustarten', 'wartung', 'update_starten', 'update_freigeben', 'mastodon_quelle'], fn($x) => empty($byName[$x]['annotations']['destructiveHint'])), 'Hinweise: lesen = readOnly, ändern = destructive');
$r = $res(mcc_dispatch('aktionen', $ctxW, $mkreq(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'shell', 'arguments' => ['cmd' => 'id']]])));
t(($r['error']['code'] ?? 0) === -32602 && !$jobs(), 'unbekanntes Werkzeug „shell“ → abgelehnt, kein Auftrag');

// ---------- lesen direkt ----------
$r = $call($ctxW, 'dienste');
t($ok($r) && count($sc($r)['services']) === 4 && str_contains($r['result']['content'][0]['text'], '3 von 4') && !str_contains(json_encode($r), 'NIEMALS-ZEIGEN'), 'dienste: aus status.json, ohne fremde Felder');
$r = $call($ctxW, 'speicher');
t($ok($r) && $sc($r)['memory']['used_pct'] == 25 && $sc($r)['disks'][0]['used_pct'] == 40 && !str_contains(json_encode($r), 'NIEMALS-ZEIGEN'), 'speicher: RAM/Platten/Last zusammengefasst');
t(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', (string)$sc($r)['checked']) && date_default_timezone_get() === 'Europe/Berlin', 'Zeiten ISO 8601 in Europe/Berlin');

// ---------- lesen über den Agent ----------
$r = $call($ctxW, 'pruefung'); $idC = (string)$sc($r)['id'];
$jb = $jobs();
t($ok($r) && preg_match('/^[0-9a-f]{16}$/', $idC) && isset($jb[$idC]) && $jb[$idC]['action'] === 'check' && $jb[$idC]['arg'] === '' && $jb[$idC]['via'] === 'claude' && $jb[$idC]['by'] === $owner['username']
  && !isset($jb[$idC]['approval']) && !isset($jb[$idC]['otp']), 'pruefung: Auftrag „check“ mit via=claude, ohne Freigabe (nur lesen)');
t(substr(sprintf('%o', fileperms(SV_DIR . '/requests/' . $idC . '.json')), -3) === '660', 'Auftragsdatei 0660 (nicht für andere lesbar)');
$r = $call($ctxW, 'pruefung');
t($ok($r) && $sc($r)['id'] === $idC && !empty($sc($r)['existing']) && count($jobs()) === 1, 'gleicher Lese-Auftrag läuft schon → dieselbe Kennung');
$r = $call($ctxW, 'status_anfrage', ['id' => $idC]);
t($ok($r) && $sc($r)['status'] === 'wartet', 'status_anfrage: wartet (noch kein Ergebnis)');
$r = $call($ctxW, 'protokoll', ['dienst' => 'nginx', 'zeilen' => 5]); $idL = (string)$sc($r)['id'];
t($ok($r) && $jobs()[$idL]['action'] === 'logs' && $jobs()[$idL]['arg'] === 'nginx', 'protokoll: Auftrag „logs nginx“');
foreach (['nginx; rm -rf /', '../../etc/shadow', '/var/log/syslog', 'nginx ', 'NGINX', '$(id)', ''] as $bad) {
    $r = $call($ctxW, 'protokoll', ['dienst' => $bad]);
    t($err($r, 'Eingabe ungültig') && count($jobs()) === 2, 'protokoll: Einschleus-/freier Pfad abgelehnt: ' . json_encode($bad));
}
t($err($call($ctxW, 'protokoll', ['dienst' => 'nginx', 'zeilen' => 1000]), 'Eingabe ungültig') && $err($call($ctxW, 'protokoll', ['dienst' => 'nginx', 'pfad' => '/etc/passwd']), 'Eingabe ungültig')
  && $err($call($ctxW, 'pruefung', ['arg' => '--yes']), 'Eingabe ungültig') && count($jobs()) === 2, 'zu viele Zeilen / Zusatzfelder → abgelehnt');
t($err($call($ctxW, 'protokoll', ['dienst' => 'rspamd']), 'gibt es auf diesem Server nicht') && count($jobs()) === 2, 'Dienst aus der Liste, aber nicht auf dem Server → abgelehnt');
$r = $call($ctxW, 'tempo_status'); $idT = (string)$sc($r)['id'];
t($ok($r) && $jobs()[$idT]['action'] === 'tempo_status', 'tempo_status: Auftrag');
t($err($call($ctxW, 'mastodon_status'), 'Es laufen schon 3') && count($jobs()) === 3, 'höchstens 3 offene Lese-Aufträge je Konto');
// Ergebnisse
$chk = "\x1b[1m▶ Prüfung\x1b[0m\n  ✔ nginx läuft\n  ✖ MariaDB läuft nicht (password=hunter2geheim)\n  ⚠ Zertifikat läuft in 9 Tagen ab – Mail an admin@example.org\n  ✔ PHP\n"
    . "  ⚠ API_KEY=abcd1234efgh5678 gefunden\n  ✖ Token: Bearer abcdefghijklmnop0123456789\n✖ 2 Prüfung(en) fehlgeschlagen.\n";
$result($idC, ['action' => 'check', 'state' => 'Fehler', 'rc' => 2, 'started' => time() - 20, 'finished' => time() - 5, 'out' => $chk]);
$r = $call($ctxW, 'status_anfrage', ['id' => $idC]); $o = (string)($sc($r)['output'] ?? '');
t($ok($r) && $sc($r)['status'] === 'fehler' && $sc($r)['rc'] === 2 && $sc($r)['failed'] === 2 && $sc($r)['warnings'] === 2 && !str_contains($o, '✔ nginx') && str_contains($o, '✖ MariaDB läuft nicht'),
  'pruefung: nur ✖/⚠-Zeilen (+ Schluss), Zähler');
t(!str_contains(json_encode($r, JSON_UNESCAPED_UNICODE), 'hunter2geheim') && !str_contains(json_encode($r), 'admin@example.org') && !str_contains(json_encode($r), 'abcd1234efgh5678')
  && !str_contains(json_encode($r), 'abcdefghijklmnop0123456789') && !str_contains($o, "\x1b"), 'pruefung: Passwort, E-Mail, Umgebungswert, Bearer-Token und Farbcodes geschwärzt');
$lines = []; for ($i = 1; $i <= 80; $i++) $lines[] = 'Zeile ' . $i . ($i === 78 ? ' secret: s3cr3tW3rt' : '') . ($i === 79 ? ' ' . str_repeat('x', 5000) : '') . ($i === 80 ? ' Kontakt luna@ghostnode.test DB_PASSWORD=xyz12345' : '');
$result($idL, ['action' => 'logs', 'state' => 'ok', 'rc' => 0, 'out' => implode("\n", $lines)]);
$r = $call($ctxW, 'status_anfrage', ['id' => $idL]); $o = (string)$sc($r)['output'];
t($sc($r)['status'] === 'fertig' && count(explode("\n", $o)) === 5 && str_starts_with($o, 'Zeile 76') && $sc($r)['output_truncated'] === true, 'protokoll: nur die letzten N Zeilen, „gekürzt“ gemeldet');
t(!str_contains($o, 's3cr3tW3rt') && !str_contains($o, 'luna@ghostnode.test') && !str_contains($o, 'xyz12345') && mb_strlen($o) < 1000, 'protokoll: geschwärzt, überlange Zeile gekürzt');
$result($idT, ['action' => 'tempo_status', 'state' => 'läuft', 'started' => time()]);
t($sc($call($ctxW, 'status_anfrage', ['id' => $idT]))['status'] === 'laeuft', 'status_anfrage: läuft');
$result($idT, ['action' => 'tempo_status', 'state' => 'abgelehnt', 'rc' => 1, 'out' => 'Nur RootAdmins dürfen Server-Aufträge geben']);
$r = $call($ctxW, 'status_anfrage', ['id' => $idT]);
t($sc($r)['status'] === 'vom_server_abgelehnt' && str_contains($sc($r)['output'], 'RootAdmin'), 'status_anfrage: vom Server abgelehnt (mit Grund)');
t($err($call($ctxW, 'status_anfrage', ['id' => 'ffffffffffffffff']), 'nicht gefunden') && $err($call($ctxW, 'status_anfrage', ['id' => '../../x']), 'Eingabe ungültig'), 'status_anfrage: unbekannte/ungültige Kennung');
$db->prepare("INSERT INTO mcc_actions (job_id, rid, user_id, family, tool, action, arg, zeilen, created) VALUES ('abababababababab', '', ?, '', 'pruefung', 'check', '', 0, ?)")->execute([$S, time()]);
t($err($call($ctxW, 'status_anfrage', ['id' => 'abababababababab']), 'nicht gefunden'), 'status_anfrage: Aufträge anderer Konten nie sichtbar');
$db->prepare('UPDATE mcc_actions SET created = ? WHERE job_id = ?')->execute([time() - 2000, $idC]);
@unlink(SV_DIR . '/results/' . $idC . '.json');
t($sc($call($ctxW, 'status_anfrage', ['id' => $idC]))['status'] === 'abgelaufen', 'Lese-Auftrag ohne Ergebnis nach 15 Minuten: abgelaufen');
$clear();

// ---------- ändern: nur mit Freigabe ----------
$x = $raw($ctxR, 'backup_starten');
t($x['status'] === 403 && str_contains($x['headers']['WWW-Authenticate'], 'insufficient_scope') && str_contains($x['headers']['WWW-Authenticate'], 'aktionen.write') && !$jobs(), 'nur aktionen.read → Ändern verweigert (403, Step-up)');
$status('aus');
t($err($call($ctxW, 'backup_starten'), 'kein Freigabe-Gerät') && !$jobs(), 'ohne eingetragenes Freigabe-Gerät: keine Änderung über Claude');
$status('an');
$r = $call($ctxW, 'backup_starten'); $idB = (string)$sc($r)['id'];
$ap = $db->query("SELECT * FROM admin_approvals WHERE job_id = " . $db->quote($idB))->fetch(PDO::FETCH_ASSOC);
t($ok($r) && $sc($r)['status'] === 'wartet_auf_freigabe' && $ap && $ap['action'] === 'backup' && (int)$ap['self_req'] === FG_SELF_CLAUDE && $ap['requester'] === $owner['username'] && $ap['status'] === 'offen'
  && (int)$ap['expires'] - (int)$ap['created'] === 600 && !$jobs(), 'backup_starten: Freigabe-Anfrage (10 Minuten), noch KEIN Auftrag an den Server');
$r = $call($ctxW, 'backup_starten');
t($ok($r) && $sc($r)['id'] === $idB && !empty($sc($r)['existing']) && (int)$one("SELECT COUNT(*) FROM admin_approvals WHERE action = 'backup' AND status = 'offen'") === 1, 'gleiche Änderung zweimal → dieselbe Anfrage');
t($sc($call($ctxW, 'status_anfrage', ['id' => $idB]))['status'] === 'wartet_auf_freigabe', 'status_anfrage: wartet_auf_freigabe');
foreach ([['dienst_neustarten', ['dienst' => 'nginx && reboot']], ['dienst_neustarten', ['dienst' => 'sshd']], ['wartung', ['modus' => 'vielleicht']], ['mastodon_quelle', ['quelle' => 'https://evil.example/repo']],
          ['update_starten', ['force' => true]], ['backup_starten', ['ziel' => '/tmp']]] as [$tool, $args])
    t($err($call($ctxW, $tool, $args), 'Eingabe ungültig'), 'ändern: ungültige Eingabe abgelehnt: ' . $tool . ' ' . json_encode($args));
t($err($call($ctxW, 'dienst_neustarten', ['dienst' => 'rspamd']), 'gibt es auf diesem Server nicht'), 'Neustart nur für vorhandene Dienste');
t(!$jobs() && (int)$one("SELECT COUNT(*) FROM admin_approvals WHERE status = 'offen' AND self_req = ?", [FG_SELF_CLAUDE]) === 1, 'abgelehnte Eingaben legen nichts an');

// Admin-App: nur die Besitzerin sieht und entscheidet Claude-Anfragen
[$c, $j] = $signed($devS, $kS, 'GET', 'approvals');
t($c === 200 && !in_array($ap['rid'], array_column((array)$j['approvals'], 'id'), true), 'anderer RootAdmin sieht Claude-Anfragen nicht');
[$c, $j] = $signed($devO, $kO, 'GET', 'approvals');
$it = null; foreach ((array)$j['approvals'] as $y) if ($y['id'] === $ap['rid']) $it = $y;
t($c === 200 && $it && $it['via'] === 'claude' && $it['job_id'] === $idB && str_contains($it['label'], 'Backup'), 'Besitzerin sieht die Anfrage (via=claude)');
$canon = fg_canonical($ap['rid'], $ap['job_id'], 'backup', '', $owner['username'], (int)$ap['expires']);
[$c, $j] = $signed($devS, $kS, 'POST', 'approval_approve', ['id' => $ap['rid'], 'sig' => $sign($kS, $canon)]);
t($c === 403 && !$jobs() && fg_row($ap['rid'])['status'] === 'offen', 'anderer RootAdmin kann nicht freigeben (403), nichts abgelegt');
[$c, $j] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $ap['rid'], 'sig' => $sign($kS, $canon)]);
t($c === 400 && !$jobs(), 'Signatur mit fremdem Schlüssel → abgelehnt');
set_setting('discord_nsfw_off', '1');
[$c, $j] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $ap['rid'], 'sig' => $sign($kO, $canon)]);
t($c === 423 && !$jobs() && fg_row($ap['rid'])['status'] === 'offen', 'Not-Aus: Freigabe einer Claude-Anfrage verweigert');
$r = $call($ctxW, 'dienste');
t($err($r, 'Not-Aus'), 'Not-Aus: auch Lesen gesperrt (zusätzlich zur 503 des Endpunkts)');
set_setting('discord_nsfw_off', '');
[$c, $j] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $ap['rid'], 'sig' => $sign($kO, $canon)]);
$jb = $jobs();
t($c === 200 && isset($jb[$idB]) && $jb[$idB]['action'] === 'backup' && $jb[$idB]['by'] === $owner['username'] && $jb[$idB]['via'] === 'claude' && $jb[$idB]['approval']['key'] === $fpO
  && $jb[$idB]['approval']['rid'] === $ap['rid'] && openssl_verify($canon, base64_decode($jb[$idB]['approval']['sig']), adm_pubkey_pem($pubO), OPENSSL_ALGO_SHA256) === 1,
  'Besitzerin gibt frei: Auftrag mit Geräte-Signatur und via=claude für den Agent');
t($sc($call($ctxW, 'status_anfrage', ['id' => $idB]))['status'] === 'freigegeben', 'status_anfrage: freigegeben');
$result($idB, ['action' => 'backup', 'state' => 'ok', 'rc' => 0, 'out' => "Backup fertig: /var/backups/ghostnode/ghostnode-2026-12-07.tar.age\nGN_AGE_KEY=AGE-SECRET-KEY-1QQQ\n"]);
$r = $call($ctxW, 'status_anfrage', ['id' => $idB]);
t($sc($r)['status'] === 'fertig' && $sc($r)['rc'] === 0 && str_contains($sc($r)['output'], 'Backup fertig') && !str_contains(json_encode($r), 'AGE-SECRET-KEY'), 'status_anfrage: fertig, Ausgabe geschwärzt');
$clear();

// ablehnen
$r = $call($ctxW, 'dienst_neustarten', ['dienst' => 'nginx']); $idN = (string)$sc($r)['id'];
$apN = $db->query("SELECT * FROM admin_approvals WHERE job_id = " . $db->quote($idN))->fetch(PDO::FETCH_ASSOC);
t($ok($r) && $apN['action'] === 'restart:nginx' && $apN['arg'] === '', 'dienst_neustarten: Anfrage restart:nginx');
[$c] = $signed($devS, $kS, 'POST', 'approval_deny', ['id' => $apN['rid']]);
t($c === 403 && fg_row($apN['rid'])['status'] === 'offen', 'anderer RootAdmin kann auch nicht ablehnen');
[$c] = $signed($devO, $kO, 'POST', 'approval_deny', ['id' => $apN['rid']]);
t($c === 200 && $sc($call($ctxW, 'status_anfrage', ['id' => $idN]))['status'] === 'abgelehnt' && !$jobs(), 'Besitzerin lehnt ab → abgelehnt, kein Auftrag');
// Ablauf
$r = $call($ctxW, 'update_starten'); $idU = (string)$sc($r)['id'];
$apU = $db->query("SELECT * FROM admin_approvals WHERE job_id = " . $db->quote($idU))->fetch(PDO::FETCH_ASSOC);
$GLOBALS['__adm_now'] = (int)$apU['expires'] + 1;
t($sc($call($ctxW, 'status_anfrage', ['id' => $idU]))['status'] === 'abgelaufen', 'nach 10 Minuten ohne Entscheidung: abgelaufen');
[$c] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $apU['rid'], 'sig' => $sign($kO, fg_canonical($apU['rid'], $idU, 'update', '', $owner['username'], (int)$apU['expires']))]);
unset($GLOBALS['__adm_now']);
t($c === 409 && !$jobs(), 'abgelaufene Anfrage freigeben → 409, kein Auftrag');
// Mastodon-Quelle
$r = $call($ctxW, 'mastodon_quelle', ['quelle' => 'ghostnode']); $idM = (string)$sc($r)['id'];
$apM = $db->query("SELECT * FROM admin_approvals WHERE job_id = " . $db->quote($idM))->fetch(PDO::FETCH_ASSOC);
t($ok($r) && $apM['action'] === 'mstdn_quelle' && $apM['arg'] === 'ghostnode' && sv_superuser_only('mstdn_quelle', 'ghostnode') && !sv_superuser_only('mstdn_quelle', 'status'), 'mastodon_quelle: Anfrage mstdn_quelle ghostnode (RootAdmin-Auftrag)');
$db->exec("UPDATE admin_approvals SET status = 'abgelehnt' WHERE status = 'offen'");

// ---------- Wartung ----------
$r = $call($ctxW, 'wartung', ['modus' => 'aus']);
t($ok($r) && $sc($r)['status'] === 'unveraendert', 'Wartung aus, obwohl schon aus → nichts zu tun');
$r = $call($ctxW, 'wartung', ['modus' => 'an']); $idW = (string)$sc($r)['id'];
$apW = $db->query("SELECT * FROM admin_approvals WHERE job_id = " . $db->quote($idW))->fetch(PDO::FETCH_ASSOC);
t($ok($r) && $apW['action'] === FG_MAINT_ACTION && $apW['arg'] === 'an' && setting('maintenance', '0') === '0', 'wartung an: nur Anfrage, Wartung noch aus');
$r = $call($ctxW, 'backup_starten'); $idB2 = (string)$sc($r)['id'];
$apB2 = $db->query("SELECT * FROM admin_approvals WHERE job_id = " . $db->quote($idB2))->fetch(PDO::FETCH_ASSOC);
[$c, $j] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $apW['rid'], 'sig' => $sign($kO, fg_canonical($apW['rid'], $idW, FG_MAINT_ACTION, 'an', $owner['username'], (int)$apW['expires']))]);
t($c === 200 && setting('maintenance', '0') === '1' && site_settings()['maintenance'] && !$jobs() && fg_row($apW['rid'])['agent_state'] === 'angewendet', 'Freigabe „Wartung an“: Webseite setzt den Wartungsmodus selbst, kein Root-Auftrag');
t($sc($call($ctxW, 'status_anfrage', ['id' => $idW]))['status'] === 'fertig', 'status_anfrage: Wartung fertig');
t($err($call($ctxW, 'dienst_neustarten', ['dienst' => 'nginx']), 'Wartungsmodus ist aktiv') && $ok($call($ctxW, 'dienste')), 'Wartung: Änderungen gesperrt, Lesen geht');
[$c, $j] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $apB2['rid'], 'sig' => $sign($kO, fg_canonical($apB2['rid'], $idB2, 'backup', '', $owner['username'], (int)$apB2['expires']))]);
t($c === 423 && !$jobs(), 'Wartung: früher gestellte Änderung lässt sich nicht freigeben (423)');
$r = $call($ctxW, 'wartung', ['modus' => 'aus']); $idW2 = (string)$sc($r)['id'];
$apW2 = $db->query("SELECT * FROM admin_approvals WHERE job_id = " . $db->quote($idW2))->fetch(PDO::FETCH_ASSOC);
[$c] = $signed($devO, $kO, 'POST', 'approval_approve', ['id' => $apW2['rid'], 'sig' => $sign($kO, fg_canonical($apW2['rid'], $idW2, FG_MAINT_ACTION, 'aus', $owner['username'], (int)$apW2['expires']))]);
t($ok($r) && $c === 200 && setting('maintenance', '1') === '0', 'Wartung: „Wartung aus“ geht weiter (Anfrage + Freigabe)');
$db->exec("UPDATE admin_approvals SET status = 'abgelehnt' WHERE status = 'offen'");

// ---------- RootAdmin, Agent, Bremsen ----------
file_put_contents(SV_SUPERUSERS_FILE, "mcasup$sfx\n");
t($err($call($ctxW, 'pruefung'), 'RootAdmin') && $err($call($ctxW, 'backup_starten'), 'RootAdmin') && !$jobs(), 'Besitzerin ohne RootAdmin-Eintrag: keine Aufträge (Agent würde ablehnen)');
file_put_contents(SV_SUPERUSERS_FILE, $owner['username'] . "\nmcasup$sfx\n");
rename(SV_DIR . '/status.json', SV_DIR . '/status.off');
t($err($call($ctxW, 'dienste'), 'Kein Root-Agent'), 'ohne Root-Agent: verständlicher Fehler');
rename(SV_DIR . '/status.off', SV_DIR . '/status.json');
$GLOBALS['__rate_over']['akw'] = true;
t($err($call($ctxW, 'update_starten'), 'Zu viele') && !(int)$one("SELECT COUNT(*) FROM admin_approvals WHERE status = 'offen'"), 'Bremse für Änderungs-Anfragen je Konto');
unset($GLOBALS['__rate_over']['akw']); $GLOBALS['__rate_over']['akt'] = true;
t($err($call($ctxW, 'dienste'), 'Zu viele'), 'Bremse für alle Aufrufe je Konto');
unset($GLOBALS['__rate_over']['akt']);

// ---------- Protokoll ----------
$a = $db->query("SELECT * FROM audit_log WHERE action = 'Claude-Konnektor: aktionen/backup_starten' AND detail LIKE '%Anfrage%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t($a && (int)$a['user_id'] === $O && str_contains($a['detail'], 'Client „Claude Test“') && str_contains($a['detail'], 'ok') && str_contains($a['detail'], 'backup'), 'Protokoll: wer, welcher Client, welche Aktion, Ergebnis');
$a = $db->query("SELECT * FROM audit_log WHERE action = 'Claude-Konnektor: aktionen/protokoll' AND detail LIKE '%Fehler%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t((bool)$a, 'Protokoll: abgelehnte Aufrufe stehen auch drin');
t((int)$one("SELECT COUNT(*) FROM event_log WHERE action LIKE 'Freigabe: von Claude angefragt%'") >= 1, 'Freigabe-Protokoll: „von Claude angefragt“');

// ---------- Schwärzen (Einheit) ----------
$red = mcca_redact("password: hunter2x\nTOKEN=abc123\nkey=\"q1w2e3r4\"\nmail max.muster@example.com\nhttps://user:pw@host.example/x\nAuthorization: Bearer eyJhbGciOiJIUzI1NiJ9.abc\n"
    . "-----BEGIN PRIVATE KEY-----\nMIIBVQ\n-----END PRIVATE KEY-----\nhash a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6e7f8a9b0\n/var/lib/ghostnode/requests/abcdefabcdef.json ok\ngnmat_" . str_repeat('A', 43));
t(!preg_match('/hunter2x|abc123|q1w2e3r4|max\.muster|user:pw|eyJhbGci|MIIBVQ|a1b2c3d4e5f6a7b8c9d0|AAAAAAAAAAAAAAAAAAAA/', $red) && str_contains($red, '/var/lib/ghostnode/requests/'), 'mcca_redact: Passwörter, Umgebungswerte, E-Mail, URL-Zugang, Bearer, PEM, lange Schlüssel, eigene Tokens – Pfade bleiben');
[$cap, $cut] = mcca_cap(str_repeat("Zeile\n", 200));
t(count(explode("\n", $cap)) === MCCA_OUT_LINES && $cut, 'mcca_cap: höchstens 60 Zeilen');
[$cap, $cut] = mcca_cap(implode("\n", array_fill(0, 50, str_repeat('ä', 290))));
t(mb_strlen($cap) <= MCCA_OUT_CHARS && $cut, 'mcca_cap: höchstens ' . MCCA_OUT_CHARS . ' Zeichen');

// ---------- feste Listen (Webseite ↔ Agent) ----------
$agent = (string)file_get_contents($ROOT . '/server/libexec/ghostnode-agent.py');
preg_match("/^SERVICES = \[(.*)\]$/m", $agent, $m); $asvc = array_map(fn($x) => trim($x, " '"), explode(',', $m[1] ?? ''));
t(!array_diff(MCCA_SERVICES, SV_SERVICES) && !array_diff(MCCA_SERVICES, $asvc), 'Dienste-Liste ⊆ SV_SERVICES und ⊆ SERVICES im Agent');
t(str_contains($agent, '# >>> gn-claude-agent') && str_contains($agent, "CLAUDE_READ = {'check', 'logs', 'tempo_status', 'mstdn_status'}") && str_contains($agent, "CLAUDE_CHANGE = {'backup', 'update'}")
  && str_contains($agent, "if via is not None: ok, why, fgnote = ") && str_contains($agent, "ok, why = approval_check(appr, rid, act, arg, by)\n    return ok, why, (why if ok else '')\n# <<< gn-claude-agent"),
  'Agent: feste Claude-Liste, ändernde nur mit approval_check');
foreach (MCCA_READ_JOBS as $tool => [$act]) t(str_contains($agent, "'" . $act . "'"), 'Agent kennt Lese-Auftrag ' . $act);
$ht = (string)file_get_contents($ROOT . '/.htaccess');
t(str_contains($ht, 'RewriteRule ^mcp/(social|server|medien|aktionen|mail)$ mcpconn.php?r=mcp&e=$1 [L]') && str_contains($ht, 'oauth-protected-resource/mcp/(social|server|medien|aktionen|mail)$'), '.htaccess: /mcp/aktionen + Metadaten');
$apiDoc = (string)file_get_contents($ROOT . '/api.php');
t(str_contains($apiDoc, '/mcp/aktionen') && str_contains($apiDoc, 'status_anfrage') && str_contains($apiDoc, 'Claude kann nie selbst freigeben'), 'api.php#claude: Endpunkt und Aktionen dokumentiert');
t(!preg_match('/PHP (Fatal|Warning|Notice|Deprecated)/', (string)@file_get_contents($tmp . '/php.log')), 'keine PHP-Warnungen ' . mb_substr((string)@file_get_contents($tmp . '/php.log'), 0, 300));

echo "\nmcpaktionen_test ($engine): " . ($n - $fails) . " ok, $fails Fehler\n";
exit($fails ? 1 : 0);
